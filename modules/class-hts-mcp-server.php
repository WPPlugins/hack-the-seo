<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS MCP Server — expose les 12 abilities en lecture seule à un agent.
 *
 * Les abilities de HTSFree_Abilities existent indépendamment de cette classe :
 * l'Abilities API est dans le cœur depuis WordPress 6.9. Mais le cœur
 * n'embarque AUCUN serveur MCP — sans serveur, les abilities ne sont joignables
 * par aucun agent. Cette classe fournit ce serveur, à partir de la
 * bibliothèque officielle `wordpress/mcp-adapter` embarquée dans vendor/.
 *
 * Motif repris de WooCommerce ( src/Internal/MCP/MCPAdapterProvider.php ).
 *
 * ⚠️ AUCUNE REQUÊTE SORTANTE : c'est l'agent qui appelle le site.
 *
 * @since 1.1.0
 */

class HTSFree_MCP_Server {

	/**
	 * ⚠️ GARDE DE VERSION — ne pas retirer, et ne pas la remplacer par un simple
	 * class_exists().
	 *
	 * `mcp-adapter` est en pré-1.0 : son API bouge d'une mineure à l'autre.
	 * WooCommerce 11.0.1 — la version courante de l'annuaire — embarque la
	 * bibliothèque en `0.1.0` via son vendor Composer, alors que la release
	 * officielle est `0.6.1` : SIX mineures d'écart. Si une extension a déjà
	 * chargé une copie trop ancienne, la nôtre ne se chargera pas ( une classe
	 * ne se redéclare pas ), et notre code tournerait contre une API qui n'est
	 * pas la sienne. On préfère ne PAS démarrer et le dire.
	 */
	const MIN_ADAPTER = '0.6.0';

	const SERVER_ID = 'hack-the-seo-mcp';

	/**
	 * ⚠️ `htsfree`, PAS `hts` — LA DÉCISION DU 02/09 A ÉTÉ RENVERSÉE LE 08/09.
	 *
	 * On avait d'abord aligné l'espace REST sur celui du payant, pour qu'un
	 * client qui passe au Pro garde exactement la même URL dans son client MCP.
	 * Deux faits ont fait pencher l'autre côté :
	 *
	 * 1. La revue wordpress.org a déjà imposé à cette extension, en 1.0.21, des
	 *    noms enregistrés « portant un préfixe de plus de trois caractères ».
	 *    `hts` en fait exactement trois. Un espace de noms REST est un nom
	 *    enregistré : le risque de retour de revue est réel, et il coûterait
	 *    des semaines.
	 * 2. Le bénéfice qu'on protégeait était mince. L'authentification du payant
	 *    n'accepte pas les mots de passe d'application : le client qui passait
	 *    au Pro obtenait un 401 au lieu d'un 404. Une erreur explicite plutôt
	 *    qu'une route évanouie, mais dans les deux cas sa connexion cassait.
	 *
	 * Le moment était le bon : la 1.1.0 n'a jamais été publiée, donc aucun
	 * utilisateur public n'était branché sur l'ancienne route. Après
	 * publication, ce changement aurait cassé de vraies installations.
	 */
	const ROUTE_NS = 'htsfree/v1';
	const ROUTE    = 'mcp';

	/**
	 * v1.1.18 : identifiant d'application des cles creees par l'ecran « Connexion IA ».
	 * Une telle cle n'ouvre QUE la route MCP (voir key_route_guard).
	 */
	const KEY_APP_ID = '6a0b36d7-2123-4bd2-896e-d1e732c941e8';

	/** Journal des appels d'agent : option locale, plafonnée, jamais autoloadée. */
	const OPT_LOG = 'htsfree_mcp_log';
	const LOG_MAX = 50;

	/** Dernier client connecté ( nom, version, compte, date ). */
	const OPT_CLIENT = 'htsfree_mcp_client';

	/** Au-delà, on ne dit plus « connecté » mais « dernière connexion ». */
	const FENETRE_ACTIF = 900;

	/** @var bool */
	private $booted = false;

	/**
	 * Accroche l'amorçage. Sans effet sous WordPress 6.9.
	 */
	public function init() {
		// v1.1.18 : la cle d'agent est cantonnee a la route MCP, quelle que soit la
		// version de WordPress (une cle creee sous 6.9 survit a un retour en arriere).
		add_action( 'wp_authenticate_application_password_errors', array( $this, 'key_outside_rest' ), 10, 3 );
		add_filter( 'rest_pre_dispatch', array( $this, 'key_route_guard' ), 5, 3 );
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		/*
		 * v1.1.18 : pas de serveur « par defaut » de la bibliotheque embarquee. Il ouvrait une
		 * seconde route (/mcp/mcp-adapter-default-server) et trois abilities generiques
		 * (mcp-adapter/*) que personne n'avait demandees, avec le MEME nom que celles de
		 * l'extension officielle MCP Adapter : conflit de route et d'abilities quand les deux
		 * sont installees. Seul notre serveur, et sa liste blanche, reste expose.
		 */
		add_filter( 'htsfree_mcp_adapter_create_default_server', '__return_false' );
		// L'adaptateur s'initialise lui-même sur rest_api_init (priorité 15),
		// ou sur init (priorité 20) sous WP-CLI. On passe donc AVANT.
		add_action( 'wp_ajax_htsfree_mcp_create_key', array( $this, 'ajax_create_key' ) );
		/*
		 * Qui est connecté ? La bibliothèque ne passe PAS le clientInfo au filtre
		 * de la poignée de main ( il n'a que le DTO de réponse et le serveur ).
		 * On le lit donc sur la requête elle-même, avant l'aiguillage : c'est le
		 * seul endroit où « Claude Code » est encore lisible. Sans ça l'écran ne
		 * pourrait dire que « un agent », ce qui n'aide personne.
		 */
		add_filter( 'rest_pre_dispatch', array( $this, 'capter_client' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'maybe_boot' ), 5 );
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ) {
			add_action( 'init', array( $this, 'maybe_boot' ), 5 );
		}
	}

	/**
	 * État de la bibliothèque effectivement chargeable.
	 *
	 * Trois issues : `ok`, `too_old` ( une autre extension a posé une copie
	 * antérieure à MIN_ADAPTER ), `missing` ( rien n'est chargeable ).
	 *
	 * @return array{state:string, version:?string, source:?string}
	 */
	public static function adapter_state() {
		$cls = 'HTSFree\\Vendor\\WP\\MCP\\Core\\McpAdapter';

		// 1. Déjà chargée ? ( autoload = false )
		if ( class_exists( $cls, false ) ) {
			return self::judge( constant( $cls . '::VERSION' ), self::source_of( $cls ) );
		}

		// 2. Personne : on propose la nôtre, en fin de pile d'autochargeurs
		//    pour ne pas voler la priorité à une extension tierce.
		if ( class_exists( 'HTSFree_MCP_Autoloader' ) ) {
			HTSFree_MCP_Autoloader::register();
		}
		if ( ! class_exists( $cls ) ) {
			return array(
				'state'   => 'missing',
				'version' => null,
				'source'  => null,
			);
		}
		return self::judge( constant( $cls . '::VERSION' ), self::source_of( $cls ) );
	}

	/**
	 * D'où vient la copie effectivement chargée.
	 *
	 * Le namespace étant cloisonné, ce devrait toujours être la nôtre — mais on
	 * le CONSTATE plutôt que de le supposer : c'est cette information qu'on
	 * affiche dans l'écran de santé si quelque chose cloche.
	 *
	 * @param string $cls Classe pleinement qualifiée.
	 * @return string 'bundled' ou 'other'.
	 */
	private static function source_of( $cls ) {
		if ( ! defined( 'HTSFREE_PATH' ) ) {
			return 'other';
		}
		try {
			$file = (string) ( new ReflectionClass( $cls ) )->getFileName();
		} catch ( ReflectionException $e ) {
			return 'other';
		}
		return 0 === strpos( $file, HTSFREE_PATH ) ? 'bundled' : 'other';
	}

	/**
	 * Compare une version chargée au minimum requis.
	 *
	 * @param string $version Version lue sur la classe.
	 * @param string $source  'bundled' ou 'other'.
	 * @return array
	 */
	private static function judge( $version, $source ) {
		$version = (string) $version;
		return array(
			'state'   => version_compare( $version, self::MIN_ADAPTER, '>=' ) ? 'ok' : 'too_old',
			'version' => $version,
			'source'  => $source,
		);
	}

	/**
	 * Démarre l'adaptateur si — et seulement si — la version en place convient.
	 */
	public function maybe_boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$state = self::adapter_state();
		if ( 'ok' !== $state['state'] ) {
			// On ne démarre pas, et on ne casse rien : les abilities restent
			// déclarées et utilisables par toute autre extension MCP du site.
			return;
		}

		\HTSFree\Vendor\WP\MCP\Core\McpAdapter::instance();
		add_action( 'htsfree_mcp_adapter_init', array( $this, 'create_server' ) );

		/*
		 * ⚠️ LE JOURNAL S'ACCROCHE AU TRANSPORT, JAMAIS AUX ABILITIES.
		 *
		 * Journaliser, c'est écrire. Si l'écriture se faisait à l'intérieur d'une
		 * ability, la promesse « lecture seule » deviendrait fausse et le banc qui
		 * photographie la base avant/après chaque appel la prendrait en défaut —
		 * à raison. Ici on est sur les filtres du transport MCP : les abilities
		 * restent pures, et seul un appel VENU D'UN AGENT laisse une trace.
		 */
		add_filter( 'htsfree_mcp_adapter_pre_tool_call', array( $this, 'chrono_depart' ), 10, 2 );
		add_filter( 'htsfree_mcp_adapter_tool_call_result', array( $this, 'journaliser' ), 10, 3 );
	}

	/**
	 * Garde de transport — première barrière, avant toute ability.
	 *
	 * Chaque ability porte déjà sa propre capacité ( manage_options ou
	 * edit_posts ). Celle-ci ferme la porte plus tôt : un visiteur anonyme ne
	 * doit même pas pouvoir énumérer la liste des outils.
	 *
	 * @return bool
	 */
	public function can_use_transport() {
		return is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	/**
	 * Crée le serveur, avec la LISTE BLANCHE explicite de nos 12 abilities.
	 *
	 * @param object $adapter Instance de l'adaptateur.
	 * @return void
	 */
	public function create_server( $adapter ) {
		// ⚠️ Le hook est le NÔTRE ( préfixé ), mais on vérifie tout de même que
		// l'instance reçue est bien de notre copie cloisonnée : on ne veut en
		// aucun cas déclarer notre serveur sur l'adaptateur d'une autre extension.
		if ( ! $adapter instanceof \HTSFree\Vendor\WP\MCP\Core\McpAdapter ) {
			return;
		}
		if ( ! class_exists( 'HTSFree_Abilities' ) ) {
			return;
		}
		// ⚠️ Liste BLANCHE nommée, jamais un filtre calculé : on expose
		// exactement ces identifiants, et rien d'autre du site.
		$tools = HTSFree_Abilities::exposed_ability_ids();
		if ( empty( $tools ) ) {
			return;
		}

		$adapter->create_server(
			self::SERVER_ID,
			self::ROUTE_NS,
			self::ROUTE,
			__( 'Hack The SEO', 'hack-the-seo' ),
			__( 'Read-only SEO data: AI crawler activity, page scores, cannibalization, redirects, llms.txt.', 'hack-the-seo' ),
			HTSFREE_VERSION,
			array( \HTSFree\Vendor\WP\MCP\Transport\HttpTransport::class ),
			\HTSFree\Vendor\WP\MCP\Infrastructure\ErrorHandling\NullMcpErrorHandler::class,
			\HTSFree\Vendor\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			$tools,
			array(),
			array(),
			array( $this, 'can_use_transport' )
		);
	}

	/**
	 * Crée une clé de connexion pour un agent, et rend les blocs prêts à coller.
	 *
	 * Le mot de passe d'application est une fonction du NOYAU WordPress : il vit
	 * dans la base du client, aucune inscription nulle part, aucune requête
	 * sortante. Il n'est affiché qu'une fois — WordPress ne le stocke qu'en
	 * haché.
	 *
	 * @return void
	 */
	public function ajax_create_key() {
		check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'hack-the-seo' ) ) );
		}
		if ( ! wp_is_application_passwords_available() ) {
			wp_send_json_error(
				array(
					'message' => __( 'WordPress only allows application passwords over HTTPS. Enable HTTPS on this site, then try again.', 'hack-the-seo' ),
				)
			);
		}
		$user = wp_get_current_user();
		$made = WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name'   => __( 'Hack The SEO — AI agent', 'hack-the-seo' ),
				'app_id' => self::KEY_APP_ID,
			)
		);
		if ( is_wp_error( $made ) ) {
			wp_send_json_error( array( 'message' => $made->get_error_message() ) );
		}

		$endpoint = rest_url( self::ROUTE_NS . '/' . self::ROUTE );
		// Le mot de passe est rendu avec des espaces par WordPress ; l'encodage
		// base64 les accepte, on ne les retire pas.
		$basic = base64_encode( $user->user_login . ':' . $made[0] );

		wp_send_json_success(
			array(
				'endpoint'     => $endpoint,
				// Pour l'extension Claude (onglet « Claude (application) ») : la valeur
				// exacte de l'en-tête, « Basic » compris, que le client colle telle quelle.
				'basic_header' => 'Basic ' . $basic,
				/*
				 * --scope user N'EST PAS COSMETIQUE. Sans lui, « claude mcp add »
				 * enregistre en portee « local » : le serveur n'existe que dans le
				 * dossier ou la commande a ete tapee. Lance ailleurs, Claude Code
				 * repond « No MCP servers configured » — sans erreur, sans indice.
				 * Pour un proprietaire de site qui ne saura pas relier les deux,
				 * c'est un echec indebuggable. La portee utilisateur vaut partout.
				 */
				'cli'      => sprintf(
					'claude mcp add --transport http --scope user hack-the-seo %s --header "Authorization: Basic %s"',
					$endpoint,
					$basic
				),
				/*
				 * CHATGPT PARLE TOML, PAS JSON. L'application de bureau partage sa
				 * configuration avec Codex : ~/.codex/config.toml. La cle documentee
				 * est « http_headers » — « Static HTTP headers included with each MCP
				 * HTTP request » (learn.chatgpt.com, releve le 11/09/2026). Notre
				 * en-tete Basic y passe donc, contrairement a chatgpt.com (web), qui
				 * n'accepte qu'OAuth, aucune authentification, ou un melange.
				 * Construit a la main : il n'existe pas d'encodeur TOML dans WordPress,
				 * et les deux seules valeurs interpolees sont une URL et du base64.
				 */
				'codex'    => sprintf(
					"[mcp_servers.hack-the-seo]\nurl = \"%s\"\nhttp_headers = { Authorization = \"Basic %s\" }",
					$endpoint,
					$basic
				),
				'desktop'  => wp_json_encode(
					array(
						'mcpServers' => array(
							'hack-the-seo' => array(
								'type'    => 'http',
								'url'     => $endpoint,
								'headers' => array( 'Authorization' => 'Basic ' . $basic ),
							),
						),
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
				),
			)
		);
	}

	/**
	 * v1.1.18 : ce mot de passe d'application est-il une cle d'agent de cet ecran ?
	 *
	 * Les cles creees avant la 1.1.18 n'ont pas d'identifiant d'application : on
	 * les reconnait a leur nom, qui commence par « Hack The SEO — » dans toutes
	 * les langues livrees.
	 *
	 * @param mixed $item Entree de WP_Application_Passwords.
	 * @return bool
	 */
	public static function is_agent_key( $item ) {
		if ( ! is_array( $item ) ) {
			return false;
		}
		if ( isset( $item['app_id'] ) && self::KEY_APP_ID === $item['app_id'] ) {
			return true;
		}
		return empty( $item['app_id'] ) && isset( $item['name'] ) && 0 === strpos( (string) $item['name'], 'Hack The SEO — ' );
	}

	/**
	 * v1.1.18 : une cle d'agent ne s'authentifie que sur l'API REST (jamais XML-RPC).
	 *
	 * @param WP_Error $error Erreurs d'authentification.
	 * @param WP_User  $user  Utilisateur.
	 * @param array    $item  Mot de passe d'application utilise.
	 * @return void
	 */
	public function key_outside_rest( $error, $user, $item ) {
		if ( $error instanceof WP_Error && self::is_agent_key( $item ) && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			$error->add( 'htsfree_mcp_key_scope', __( 'You are not allowed to do this.', 'hack-the-seo' ) );
		}
	}

	/**
	 * v1.1.18 : une cle d'agent n'ouvre que la route MCP.
	 *
	 * L'ecran promet « lecture seule » : sans cette garde, la cle etait un mot de
	 * passe d'application complet, valable sur toute l'API REST avec les droits de
	 * l'administrateur qui l'avait creee.
	 *
	 * @param mixed            $result  Court-circuit eventuel.
	 * @param \WP_REST_Server  $server  Serveur REST.
	 * @param \WP_REST_Request $request Requete.
	 * @return mixed
	 */
	public function key_route_guard( $result, $server = null, $request = null ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request || ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return $result;
		}
		$uuid = rest_get_authenticated_app_password();
		if ( ! $uuid || ! class_exists( 'WP_Application_Passwords' ) ) {
			return $result;
		}
		if ( ! self::is_agent_key( WP_Application_Passwords::get_user_application_password( get_current_user_id(), $uuid ) ) ) {
			return $result;
		}
		if ( '/' . self::ROUTE_NS . '/' . self::ROUTE === untrailingslashit( (string) $request->get_route() ) ) {
			return $result;
		}
		return new WP_Error( 'rest_forbidden', __( 'You are not allowed to do this.', 'hack-the-seo' ), array( 'status' => 403 ) );
	}

	/**
	 * Note quel client vient d'ouvrir une session.
	 *
	 * @param mixed            $resultat Court-circuit éventuel. On ne le modifie jamais.
	 * @param \WP_REST_Server  $serveur  Serveur REST.
	 * @param \WP_REST_Request $requete  Requête.
	 * @return mixed Le court-circuit reçu, inchangé.
	 */
	public function capter_client( $resultat, $serveur = null, $requete = null ) {
		if ( ! $requete instanceof WP_REST_Request ) {
			return $resultat;
		}
		// Garde bon marché : ce filtre tourne sur TOUTES les requêtes REST du site.
		if ( false === strpos( (string) $requete->get_route(), '/' . self::ROUTE_NS . '/' . self::ROUTE ) ) {
			return $resultat;
		}
		$corps = $requete->get_json_params();
		if ( ! is_array( $corps ) || ! isset( $corps['method'] ) || 'initialize' !== $corps['method'] ) {
			return $resultat;
		}
		$info = isset( $corps['params']['clientInfo'] ) && is_array( $corps['params']['clientInfo'] )
			? $corps['params']['clientInfo'] : array();
		$user = wp_get_current_user();

		update_option(
			self::OPT_CLIENT,
			array(
				'name'    => isset( $info['name'] ) ? sanitize_text_field( (string) $info['name'] ) : '',
				'version' => isset( $info['version'] ) ? sanitize_text_field( (string) $info['version'] ) : '',
				'user'    => ( $user && $user->exists() ) ? $user->user_login : '',
				'date'    => current_time( 'mysql' ),
				'gmt'     => time(),
			),
			false
		);

		return $resultat;
	}

	/**
	 * Qui est connecté, et depuis quand.
	 *
	 * @return array{name:string,version:string,user:string,date:string,actif:bool,depuis:int}|null
	 */
	public static function client() {
		$c = get_option( self::OPT_CLIENT, null );
		if ( ! is_array( $c ) || empty( $c['gmt'] ) ) {
			return null;
		}
		$depuis     = max( 0, time() - (int) $c['gmt'] );
		$c['depuis'] = $depuis;
		// « Connecté » veut dire « a ouvert une session récemment ». MCP est sans
		// état entre deux appels : il n'existe pas de connexion permanente à
		// interroger. On le dit donc en ces termes, pas en « en ligne ».
		$c['actif']  = $depuis <= self::FENETRE_ACTIF;
		return $c;
	}

	/** @var float Horodatage de départ du dernier appel d'outil. */
	private static $depart = 0.0;

	/**
	 * Note l'instant où l'appel commence, pour en mesurer la durée.
	 *
	 * @param mixed  $args      Arguments de l'outil.
	 * @param string $tool_name Nom de l'outil.
	 * @return mixed Les arguments, inchangés.
	 */
	public function chrono_depart( $args, $tool_name = '' ) {
		self::$depart = microtime( true );
		return $args;
	}

	/**
	 * Écrit une ligne de journal après chaque appel d'agent.
	 *
	 * Ce que l'on garde : la date, qui a appelé, quel outil, si ça a marché et
	 * combien de temps ça a pris. Rien d'autre — ni les arguments, ni le résultat.
	 * Un journal qui recopierait les réponses stockerait les données du site une
	 * seconde fois, pour rien.
	 *
	 * @param mixed  $result    Résultat de l'outil.
	 * @param mixed  $args      Arguments.
	 * @param string $tool_name Nom de l'outil.
	 * @return mixed Le résultat, inchangé.
	 */
	public function journaliser( $result, $args = null, $tool_name = '' ) {
		$ms = self::$depart ? (int) round( ( microtime( true ) - self::$depart ) * 1000 ) : 0;
		self::$depart = 0.0;

		$user = wp_get_current_user();
		$ligne = array(
			'date' => current_time( 'mysql' ),
			'user' => ( $user && $user->exists() ) ? $user->user_login : '',
			'tool' => (string) $tool_name,
			'ok'   => ! is_wp_error( $result ),
			'err'  => is_wp_error( $result ) ? (string) $result->get_error_code() : '',
			'ms'   => $ms,
		);

		$journal = get_option( self::OPT_LOG, array() );
		if ( ! is_array( $journal ) ) {
			$journal = array();
		}
		array_unshift( $journal, $ligne );
		// Plafond dur : un agent peut appeler en boucle, le journal ne doit pas
		// enfler indéfiniment dans wp_options.
		$journal = array_slice( $journal, 0, self::LOG_MAX );
		update_option( self::OPT_LOG, $journal, false );

		return $result;
	}

	/**
	 * Le journal, du plus récent au plus ancien.
	 *
	 * @return array
	 */
	public static function journal() {
		$j = get_option( self::OPT_LOG, array() );
		return is_array( $j ) ? $j : array();
	}

	/**
	 * Résumé lisible de l'état, pour l'écran de santé et l'ability site-health.
	 *
	 * @return array
	 */
	public static function status() {
		$state = self::adapter_state();
		$out   = array(
			'abilities_api'   => function_exists( 'wp_register_ability' ),
			'adapter_state'   => $state['state'],
			'adapter_version' => $state['version'],
			'adapter_source'  => $state['source'],
			'endpoint'        => null,
			'note'            => '',
		);
		if ( 'ok' === $state['state'] ) {
			$out['endpoint'] = rest_url( self::ROUTE_NS . '/' . self::ROUTE );
			return $out;
		}
		if ( 'too_old' === $state['state'] ) {
			$out['note'] = sprintf(
				/* translators: 1: loaded version, 2: required version. */
				__( 'Another plugin already loaded the MCP adapter in version %1$s; this plugin needs %2$s or newer, so its MCP server stays off. The abilities remain available to any other MCP plugin on this site.', 'hack-the-seo' ),
				$state['version'],
				self::MIN_ADAPTER
			);
			return $out;
		}
		$out['note'] = __( 'The MCP adapter could not be loaded. The abilities remain declared and usable by any other MCP plugin on this site.', 'hack-the-seo' );
		return $out;
	}
}

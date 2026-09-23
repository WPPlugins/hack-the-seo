<?php
/**
 * HTS Setup Checklist — carte « First steps » du tableau de bord (plugin GRATUIT).
 *
 * PORT DE LA CARTE DU PAYANT. Jusqu'ici le gratuit rendait une version amputée :
 * un sas d'un bouton avant l'assistant, puis au plus trois rappels non cochables
 * après. Ni liste, ni compteur, ni barre de progression, ni étape barrée. On ne
 * savait donc jamais ce qu'il restait à faire, ni combien.
 *
 * La carte rend désormais, comme celle du payant :
 *   - un titre et une phrase,
 *   - un compteur « N / M terminées » et un lien « Dismiss »,
 *   - une barre de progression,
 *   - une ligne par étape : pastille cochée ou vide, libellé BARRÉ quand c'est
 *     fait, une phrase d'explication tant que ça ne l'est pas, et un bouton
 *     d'action à droite.
 * La carte disparaît d'elle-même une fois toutes les étapes pertinentes faites.
 *
 * ⚠️ AUCUNE ÉTAPE NE POINTE VERS UNE FONCTION ABSENTE DU GRATUIT. Les étapes du
 * payant qui reposent sur le compte Hack The SEO, sur Google Search Console ou
 * sur le Cocon Commander sont volontairement ÉCARTÉES : le gratuit n'a ni compte,
 * ni connexion Search Console, et son écran « Content groups » est une vitrine,
 * pas un créateur de cocons. Un lien mort dans un parcours de premier lancement
 * est pire que pas d'étape du tout. Chaque étape restante est en plus gardée par
 * htsfree_partial_exists() : si l'écran n'est pas dans le build, l'étape n'existe
 * pas non plus.
 *
 * L'ancre data-hts-tour="setup" (bulle 5 de la visite guidée) est conservée.
 *
 * POINT D'ENTRÉE UNIQUE. Le bandeau de bienvenue (hack-the-seo.php) propose la
 * même action « Start setup » que cette carte. C'est LA CARTE qui garde le
 * bouton : self::est_visible() dit au bandeau si la carte va s'afficher sur
 * l'écran courant, pour qu'il se taise plutôt que de doubler l'invitation.
 *
 * 100 % local. Aucune donnée envoyée. Rendu par le tableau de bord via
 * HTSFree_Setup_Checklist::render() (admin/partials/dashboard.php). Aucune
 * nouvelle page de menu.
 *
 * Options lues / écrites (nettoyées par uninstall.php) :
 *   htsfree_setup_dismissed  (int timestamp) — carte masquée volontairement.
 *   hts_free_setup_manual    (array)         — étapes manuelles cochées. Le nom
 *     garde le PRÉFIXE HISTORIQUE parce que c'est celui qu'uninstall.php connaît
 *     (ligne 88) : le renommer créerait une option orpheline que la
 *     désinstallation ne ramasserait pas, et uninstall.php n'est pas dans le
 *     périmètre de ce chantier.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Setup_Checklist {

	const OPT_DISMISSED = 'htsfree_setup_dismissed';
	const OPT_MANUAL    = 'hts_free_setup_manual';
	const NONCE         = 'htsfree_setup';
	const PAGE          = 'hack-the-seo';

	/**
	 * Mémo de steps() pour la durée de la requête. La carte est interrogée
	 * jusqu'à trois fois par affichage (est_visible() depuis admin_notices,
	 * should_show(), puis render()) et chaque appel toucherait la base.
	 *
	 * @var array|null
	 */
	private static $steps_cache = null;

	public function init() {
		add_action( 'admin_init', array( $this, 'maybe_handle_action' ) );
	}

	/**
	 * Traite les liens d'action (masquer / cocher / décocher), gardés par
	 * capability ET nonce, puis redirige vers le tableau de bord pour qu'un
	 * rafraîchissement ne rejoue rien.
	 */
	public function maybe_handle_action() {
		if ( ! isset( $_GET['hts_setup'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['hts_setup'] ) );

		if ( 'dismiss' === $action ) {
			update_option( self::OPT_DISMISSED, time(), false );
		} elseif ( 0 === strpos( $action, 'done_' ) || 0 === strpos( $action, 'undo_' ) ) {
			$key    = substr( $action, 5 );
			$manual = (array) get_option( self::OPT_MANUAL, array() );
			if ( 0 === strpos( $action, 'done_' ) ) {
				$manual[ $key ] = 1;
			} else {
				unset( $manual[ $key ] );
			}
			update_option( self::OPT_MANUAL, $manual, false );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/* ─────────────────────────────────────────────────────────────
	 *  DÉTECTION D'ÉTAT
	 * ───────────────────────────────────────────────────────────── */

	private static function manual_done( $key ) {
		$manual = (array) get_option( self::OPT_MANUAL, array() );
		return ! empty( $manual[ $key ] );
	}

	/** Vrai si l'écran de ce slug est réellement livré dans ce build. */
	private static function screen_exists( $slug ) {
		return function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( $slug );
	}

	/** Vrai si l'assistant a été atteint jusqu'au bout (ou quitté par « I am done »). */
	private static function onboarding_done() {
		return (bool) get_option( 'htsfree_onboarding_completed' );
	}

	private static function is_indexable() {
		return '0' !== (string) get_option( 'blog_public', '1' );
	}

	private static function has_permalinks() {
		return (bool) get_option( 'permalink_structure' );
	}

	private static function competitor_active() {
		if ( ! class_exists( 'HTSFree_Compat' ) || ! method_exists( 'HTSFree_Compat', 'has_competing_plugin' ) ) {
			return false;
		}
		return (bool) HTSFree_Compat::has_competing_plugin();
	}

	/**
	 * Import repris depuis l'ancien plugin SEO. L'assistant écrit un rapport
	 * daté et pose l'état « completed » à la fin de la reprise en main
	 * (HTSFree_Migration_Wizard::ajax_apply_takeover).
	 */
	private static function migration_done() {
		if ( 'completed' === (string) get_option( 'htsfree_migration_state', '' ) ) {
			return true;
		}
		$report = get_option( 'htsfree_migration_report', array() );
		return is_array( $report ) && ! empty( $report );
	}

	/**
	 * Vrai si CE plugin sert réellement un /sitemap.xml. On interroge le module,
	 * qui sait aussi s'effacer devant un concurrent : sans lui, un site où Yoast
	 * tient le sitemap se verrait proposer une URL qui ne répond pas.
	 */
	private static function sitemap_served() {
		if ( '1' !== (string) get_option( 'htsfree_module_sitemap', '1' ) ) {
			return false;
		}
		if ( class_exists( 'HTSFree_Sitemap' ) && method_exists( 'HTSFree_Sitemap', 'htsfree_serves_sitemap' ) ) {
			return (bool) HTSFree_Sitemap::htsfree_serves_sitemap();
		}
		return true;
	}

	/**
	 * Le serveur MCP est-il réellement joignable ? L'écran « AI connection »
	 * existe toujours, mais l'Abilities API n'est entrée dans le cœur qu'en
	 * WordPress 6.9 : en dessous, rien à connecter, donc pas d'étape.
	 */
	private static function ai_connection_available() {
		if ( ! class_exists( 'HTSFree_MCP_Server' ) || ! method_exists( 'HTSFree_MCP_Server', 'status' ) ) {
			return false;
		}
		$status = (array) HTSFree_MCP_Server::status();
		return ! empty( $status['abilities_api'] ) && isset( $status['adapter_state'] ) && 'ok' === $status['adapter_state'];
	}

	/** Un client MCP a réellement appelé le site au moins une fois. */
	private static function ai_connection_done() {
		if ( ! class_exists( 'HTSFree_MCP_Server' ) || ! method_exists( 'HTSFree_MCP_Server', 'journal' ) ) {
			return false;
		}
		$journal = (array) HTSFree_MCP_Server::journal();
		return ! empty( $journal );
	}

	private static function organization_done() {
		$social = (array) get_option( 'htsfree_social_profiles', array() );
		foreach ( $social as $v ) {
			if ( '' !== trim( (string) $v ) ) {
				return true;
			}
		}
		return (bool) get_theme_mod( 'custom_logo' );
	}

	private static function author_done() {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return false;
		}
		$fields = array( 'job_title', 'works_for', 'linkedin_url', 'twitter_url' );
		if ( class_exists( 'HTSFree_Author_Schema_Migration' ) && method_exists( 'HTSFree_Author_Schema_Migration', 'get_field' ) ) {
			foreach ( $fields as $f ) {
				if ( '' !== trim( (string) HTSFree_Author_Schema_Migration::get_field( $uid, $f ) ) ) {
					return true;
				}
			}
		}
		return '' !== trim( (string) get_user_meta( $uid, 'description', true ) );
	}

	/* ─────────────────────────────────────────────────────────────
	 *  LES ÉTAPES
	 * ───────────────────────────────────────────────────────────── */

	/**
	 * Construit la liste des étapes PERTINENTES pour ce site.
	 *
	 * Chaque étape : key, title, desc, done (bool), manual (bool), cta_url,
	 * cta_label, et en option external (bool), note (string), primary (bool).
	 *
	 * Toute URL posée ici pointe vers un écran dont l'existence est vérifiée :
	 * soit un écran du cœur WordPress, soit un slug gardé par screen_exists().
	 *
	 * @return array
	 */
	public static function steps() {
		if ( null !== self::$steps_cache ) {
			return self::$steps_cache;
		}

		$steps = array();

		// 1. L'assistant de premier lancement. C'EST le point d'entrée unique :
		// le bandeau de bienvenue se tait quand cette carte s'affiche.
		if ( self::screen_exists( 'htsfree-onboarding' ) ) {
			$steps[] = array(
				'key'       => 'wizard',
				'title'     => __( 'Run the setup', 'hack-the-seo' ),
				'desc'      => __( 'A short guided form for the things this plugin cannot read from your site: indexing, import from your previous SEO plugin, and your details.', 'hack-the-seo' ),
				'done'      => self::onboarding_done(),
				'manual'    => false,
				'cta_url'   => admin_url( 'admin.php?page=htsfree-onboarding' ),
				'cta_label' => __( 'Start setup', 'hack-the-seo' ),
				'primary'   => true,
			);
		}

		// 2. Indexabilité — seulement si le site est actuellement caché des moteurs.
		if ( ! self::is_indexable() ) {
			$steps[] = array(
				'key'       => 'indexable',
				'title'     => __( 'Make your site visible to search engines', 'hack-the-seo' ),
				'desc'      => __( 'Your site currently asks search engines not to index it. Turn that off so your pages can rank.', 'hack-the-seo' ),
				'done'      => false,
				'manual'    => false,
				'cta_url'   => admin_url( 'options-reading.php' ),
				'cta_label' => __( 'Open reading settings', 'hack-the-seo' ),
			);
		}

		// 3. Permaliens — seulement si la structure est encore brute.
		if ( ! self::has_permalinks() ) {
			$steps[] = array(
				'key'       => 'permalinks',
				'title'     => __( 'Use readable permalinks', 'hack-the-seo' ),
				'desc'      => __( 'Raw permalinks such as ?p=123 hold your pages back. Pick a structure such as Post name.', 'hack-the-seo' ),
				'done'      => false,
				'manual'    => false,
				'cta_url'   => admin_url( 'options-permalink.php' ),
				'cta_label' => __( 'Choose a permalink structure', 'hack-the-seo' ),
			);
		}

		// 4. Import — seulement si un plugin SEO concurrent est encore actif ET
		// si l'assistant d'import est livré. Le libellé ne menace de RIEN :
		// depuis la 1.1.0 les deux extensions cohabitent, rien n'est perdu.
		if ( self::competitor_active() && self::screen_exists( 'htsfree-migration-wizard' ) ) {
			$name = ( class_exists( 'HTSFree_Compat' ) && method_exists( 'HTSFree_Compat', 'get_competing_name' ) )
				? (string) HTSFree_Compat::get_competing_name()
				: '';
			$steps[] = array(
				'key'    => 'import',
				'title'  => __( 'Bring over your existing SEO data', 'hack-the-seo' ),
				'desc'   => '' !== $name
					/* translators: %s: name of the other SEO plugin detected on the site. */
					? sprintf( __( '%s is still active. Import its meta titles, descriptions and redirects. It keeps running, it is not modified, and the import can be undone.', 'hack-the-seo' ), $name )
					: __( 'Import the meta titles, descriptions and redirects of your previous SEO plugin. It keeps running, it is not modified, and the import can be undone.', 'hack-the-seo' ),
				'done'      => self::migration_done(),
				'manual'    => false,
				'cta_url'   => admin_url( 'admin.php?page=htsfree-migration-wizard' ),
				'cta_label' => __( 'Open the import wizard', 'hack-the-seo' ),
			);
		}

		// 5. Schéma entreprise (Organization sameAs).
		//
		// ⚠️ LA PHRASE NE PROMET QUE CE QUE L'ÉCRAN D'ARRIVÉE SAIT FAIRE. Le
		// premier jet disait « Ajoutez votre logo et vos profils sociaux » : or
		// l'onglet SEO n'a AUCUN champ de logo (vérifié : zéro occurrence de
		// « logo » dans admin/partials/seo-settings.php). Le logo de
		// l'Organization vient de get_theme_mod( 'custom_logo' ), donc de
		// l'outil de personnalisation du thème (class-hts-schema-markup.php:745).
		// Envoyer un nouvel utilisateur chercher un réglage absent de l'écran
		// est le même défaut qu'un lien mort, en plus discret.
		if ( self::screen_exists( 'htsfree-seo-settings' ) ) {
			$steps[] = array(
				'key'       => 'organization',
				'title'     => __( 'Fill in your company details', 'hack-the-seo' ),
				'desc'      => __( 'Add your official social profiles. They feed your Organization schema (sameAs), so search engines and AI assistants recognize your brand.', 'hack-the-seo' ),
				'done'      => self::organization_done(),
				'manual'    => false,
				'cta_url'   => admin_url( 'admin.php?page=htsfree-seo-settings&stab=seo' ),
				'cta_label' => __( 'Open SEO settings', 'hack-the-seo' ),
			);
		}

		// 6. Fiche auteur (E-E-A-T) — PAR UTILISATEUR.
		$steps[] = array(
			'key'       => 'author',
			'title'     => __( 'Complete your author profile', 'hack-the-seo' ),
			'desc'      => __( 'Add your job title, your bio and your social links to your profile. They build the author (Person) schema behind E-E-A-T.', 'hack-the-seo' ),
			'done'      => self::author_done(),
			'manual'    => false,
			'cta_url'   => admin_url( 'profile.php' ),
			'cta_label' => __( 'Edit my profile', 'hack-the-seo' ),
		);

		// 7. Connexion d'un assistant IA — seulement quand le serveur MCP tourne
		// vraiment (Abilities API du coeur, WordPress 6.9 et plus).
		if ( self::screen_exists( 'htsfree-mcp' ) && self::ai_connection_available() ) {
			$steps[] = array(
				'key'       => 'ai_connection',
				'title'     => __( 'Connect an AI assistant to your site', 'hack-the-seo' ),
				'desc'      => __( 'Let an MCP client read what this plugin measures: AI crawler passages, scores, redirects and the health check. Read only, nothing is written.', 'hack-the-seo' ),
				'done'      => self::ai_connection_done(),
				'manual'    => false,
				'cta_url'   => admin_url( 'admin.php?page=htsfree-mcp' ),
				'cta_label' => __( 'Open AI connection', 'hack-the-seo' ),
			);
		}

		// 8. Sitemap dans Search Console — indétectable côté site : le gratuit
		// n'a AUCUNE connexion Search Console. L'étape est donc manuelle, avec
		// son lien « Mark as done », et n'apparaît que tant que le conseil est
		// vrai (un sitemap est réellement servi, et le site n'est pas masqué).
		if ( self::sitemap_served() && self::is_indexable() ) {
			$steps[] = array(
				'key'       => 'sitemap_gsc',
				'title'     => __( 'Submit your sitemap to Google Search Console', 'hack-the-seo' ),
				'desc'      => __( 'Add your sitemap in Search Console so Google discovers your pages faster.', 'hack-the-seo' ),
				'done'      => self::manual_done( 'sitemap_gsc' ),
				'manual'    => true,
				'cta_url'   => 'https://search.google.com/search-console',
				'cta_label' => __( 'Open Search Console', 'hack-the-seo' ),
				'external'  => true,
				'note'      => home_url( '/sitemap.xml' ),
			);
		}


		/*
		 * ⚠️ CE BLOC DOIT RESTER AVANT « self::$steps_cache = $steps; ».
		 *
		 * Il etait apres, et l'etape n'apparaissait JAMAIS : le premier appel
		 * mettait en cache la liste SANS elle, l'ajoutait a la valeur rendue, et
		 * tous les appels suivants servaient le cache. Or render() appelle steps()
		 * deux fois (une fois par should_show(), une fois pour la boucle) : la
		 * carte affichait donc toujours la liste d'avant. Aucune erreur, aucun
		 * avertissement, juste une etape absente.
		 *
		 * LE GUIDE. Derniere etape : c'est la seule qui ne configure rien, elle
		 * ne doit pas passer devant celles qui font marcher le site.
		 *
		 * ⚠️ AUCUNE CHAINE NEUVE ICI, et c'est voulu : les trois libelles
		 * existent deja dans le module de l'encart et sont traduits dans les
		 * cinq langues. Une etape neuve avec ses propres phrases aurait coute
		 * une passe de traduction complete pour dire exactement la meme chose.
		 *
		 * « manual » => true fait apparaitre le lien gris « Mark as done » a
		 * cote du bouton : c'est l'« ignorer » demande, et il existait deja.
		 *
		 * Le bouton dit « Recevoir le guide », pas « Telecharger » : rien ne se
		 * telecharge. L'adresse part, un mail de confirmation arrive, et le
		 * guide suit APRES le clic. Promettre un telechargement immediat serait
		 * le genre de petit mensonge qu'on passe cette version a retirer.
		 */
		if ( class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'etat_guide' ) ) {
			$etat_guide = HTSFree_Optin::etat_guide();
			/*
			 * L'ETAPE DISPARAIT DANS LES DEUX CAS, ET C'EST VOULU.
			 *
			 * 'never' : la personne a demande a ne plus voir la proposition.
			 * 'done'  : le guide a ete demande, l'offre n'a plus d'objet.
			 *
			 * Une liste de premiers pas barre normalement ce qui est fait, pour
			 * montrer le chemin parcouru. On fait l'inverse ICI parce que cette
			 * ligne n'est pas un premier pas : c'est une offre. Une offre servie
			 * puis laissee barree a demeure n'apprend plus rien et occupe une
			 * place dans une liste qui doit rester courte. Elle ferait meme
			 * survivre la carte entiere : should_show() la garde visible tant
			 * qu'une etape reste a faire, et la masque quand tout est fait — une
			 * offre barree ne compte pas, mais une offre EN ATTENTE, si.
			 */
			// v1.1.18 : « Mark as done » sur cette etape ecrivait l'option sans effet (done
			// force a false) : la carte ne disparaissait jamais. Marquee, l'offre sort de la liste.
			if ( ! in_array( $etat_guide, array( 'done', 'never' ), true ) && ! self::manual_done( 'guide' ) ) {
				$steps[] = array(
					'key'       => 'guide',
					'title'     => __( 'Do AI assistants quote your site?', 'hack-the-seo' ),
					'desc'      => __( 'The guide that shows what GPTBot and ClaudeBot pick up on your site, what they ignore, and the settings that change their answer.', 'hack-the-seo' ),
					// Toujours faux : l'etape n'est construite que si le guide n'a ete
					// ni demande ni refuse. Voir la garde juste au-dessus.
					'done'      => false,
					'manual'    => true,
					// Repli : sans <dialog>, le lien mene a l'ecran des reglages,
					// ou la meme section vit en permanence.
					'cta_url'   => admin_url( 'admin.php?page=htsfree-seo-settings' ),
					'cta_label' => __( 'Get the guide', 'hack-the-seo' ),
					'cta_attrs' => array( 'data-htsfree-optin-ouvrir' => '1' ),
					'primary'   => false,
				);
			}
		}

		self::$steps_cache = $steps;

		return $steps;
	}

	/**
	 * Compteur d'avancement.
	 *
	 * @return array { done, total }
	 */
	private static function progress() {
		$steps = self::steps();
		$done  = 0;
		foreach ( $steps as $s ) {
			if ( ! empty( $s['done'] ) ) {
				$done++;
			}
		}
		return array(
			'done'  => $done,
			'total' => count( $steps ),
		);
	}

	/**
	 * La carte a-t-elle quelque chose à dire ? Elle disparaît d'elle-même dès
	 * que toutes les étapes pertinentes sont validées, ou si elle a été masquée.
	 */
	public static function should_show() {
		if ( get_option( self::OPT_DISMISSED ) ) {
			return false;
		}
		foreach ( self::steps() as $s ) {
			if ( empty( $s['done'] ) ) {
				return true; // au moins une étape pertinente reste à faire
			}
		}
		return false;
	}

	/**
	 * LA CARTE VA-T-ELLE S'AFFICHER SUR L'ÉCRAN COURANT ?
	 *
	 * Méthode publique de coordination, destinée aux autres surfaces d'accueil
	 * (bandeau de bienvenue de hack-the-seo.php en particulier) : quand elle rend
	 * true, la carte porte déjà le bouton « Start setup », et toute autre
	 * invitation à la même action ferait DOUBLON sur le même écran.
	 *
	 * Trois conditions, dans cet ordre (la moins chère d'abord, pour qu'un appel
	 * depuis admin_notices ne touche pas la base sur les écrans étrangers) :
	 *   1. l'utilisateur peut voir la carte (manage_options) ;
	 *   2. l'écran courant est le tableau de bord Hack The SEO, seul endroit où
	 *      render() est appelé (admin/partials/dashboard.php) ;
	 *   3. la carte a quelque chose à dire (should_show()).
	 *
	 * Usage côté appelant, toujours avec un repli si la méthode n'existe pas :
	 *
	 *     if ( class_exists( 'HTSFree_Setup_Checklist' )
	 *         && method_exists( 'HTSFree_Setup_Checklist', 'est_visible' )
	 *         && HTSFree_Setup_Checklist::est_visible() ) {
	 *         return; // la carte parle, je me tais
	 *     }
	 *
	 * @return bool
	 */
	public static function est_visible() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id = ( $screen && isset( $screen->id ) ) ? (string) $screen->id : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture d'un simple identifiant d'écran, aucune écriture.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		$sur_le_dashboard = ( 'toplevel_page_' . self::PAGE === $screen_id ) || ( self::PAGE === $page );
		if ( ! $sur_le_dashboard ) {
			return false;
		}

		return self::should_show();
	}

	private static function action_url( $action ) {
		return wp_nonce_url( admin_url( 'admin.php?page=' . self::PAGE . '&hts_setup=' . $action ), self::NONCE );
	}

	/* ─────────────────────────────────────────────────────────────
	 *  RENDU
	 * ───────────────────────────────────────────────────────────── */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) || ! self::should_show() ) {
			return;
		}
		$steps = self::steps();
		$prog  = self::progress();
		$done  = (int) $prog['done'];
		$total = (int) $prog['total'];
		$pct   = $total > 0 ? (int) round( $done / $total * 100 ) : 0;
		?>
		<div class="hts-ds-card" data-hts-tour="setup" style="padding:22px 24px 10px;margin:0 0 20px">

			<?php // ── En-tête : titre + phrase à gauche, compteur + Dismiss à droite. ── ?>
			<div style="display:flex;align-items:baseline;justify-content:space-between;gap:8px 16px;flex-wrap:wrap">
				<div style="flex:1 1 260px;min-width:0">
					<div style="font-size:15px;font-weight:800;color:var(--hts-text);letter-spacing:-.01em;line-height:1.35"><?php esc_html_e( 'First steps', 'hack-the-seo' ); ?></div>
					<div style="font-size:12px;color:var(--hts-text-3);margin-top:3px;line-height:1.5;max-width:62ch"><?php esc_html_e( 'Set up the few things Hack The SEO cannot guess from your site. Takes about two minutes.', 'hack-the-seo' ); ?></div>
				</div>
				<div style="display:flex;align-items:baseline;gap:14px;flex-shrink:0;margin-left:auto">
					<span style="font-size:12px;font-weight:700;color:var(--hts-text-2);white-space:nowrap">
						<?php
						printf(
							/* translators: 1: number of completed steps, 2: total number of steps. */
							esc_html__( '%1$d of %2$d done', 'hack-the-seo' ),
							(int) $done,
							(int) $total
						);
						?>
					</span>
					<a href="<?php echo esc_url( self::action_url( 'dismiss' ) ); ?>" style="font-size:11.5px;font-weight:600;color:var(--hts-text-3);text-decoration:none;white-space:nowrap" title="<?php esc_attr_e( 'Hide this checklist', 'hack-the-seo' ); ?>"><?php esc_html_e( 'Dismiss', 'hack-the-seo' ); ?></a>
				</div>
			</div>

			<?php // ── Barre de progression. ── ?>
			<div style="height:6px;border-radius:3px;background:var(--hts-border-sub);overflow:hidden;margin:14px 0 2px">
				<div style="height:100%;border-radius:3px;background:linear-gradient(90deg,var(--hts-success),var(--hts-accent));width:<?php echo (int) $pct; ?>%"></div>
			</div>

			<?php // ── Une ligne par étape, séparées par un filet clair. ── ?>
			<?php foreach ( $steps as $i => $s ) : ?>
				<?php
				$is_done   = ! empty( $s['done'] );
				$is_first  = ( 0 === $i );
				$btn_class = empty( $s['primary'] ) ? 'hts-ds-btn hts-ds-btn--sm' : 'hts-ds-btn hts-ds-btn--primary hts-ds-btn--sm';
				?>
				<div style="display:flex;align-items:flex-start;gap:12px 14px;padding:15px 0;flex-wrap:wrap;<?php echo $is_first ? '' : 'border-top:1px solid var(--hts-border-sub)'; ?>">

					<?php // Pastille : cochée quand c'est fait, vide sinon. ?>
					<div style="width:22px;height:22px;border-radius:50%;flex-shrink:0;display:flex;align-items:center;justify-content:center;margin-top:-1px;<?php echo $is_done ? 'background:var(--hts-success-bg)' : 'background:var(--hts-surface);border:1.5px solid var(--hts-border)'; ?>">
						<?php if ( $is_done ) : ?>
							<svg width="12" height="12" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 13l4 4L19 7" stroke="var(--hts-success)" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>
						<?php endif; ?>
					</div>

					<div style="flex:1 1 240px;min-width:0">
						<div style="font-size:13.5px;font-weight:700;line-height:20px;color:var(--hts-text);<?php echo $is_done ? 'text-decoration:line-through;color:var(--hts-text-3)' : ''; ?>"><?php echo esc_html( $s['title'] ); ?></div>
						<?php if ( ! $is_done ) : ?>
							<div style="font-size:12px;color:var(--hts-text-3);margin-top:4px;line-height:1.5;max-width:62ch"><?php echo esc_html( $s['desc'] ); ?></div>
							<?php if ( ! empty( $s['note'] ) ) : ?>
								<div style="font-size:11px;margin-top:8px"><code style="background:var(--hts-surface);border:1px solid var(--hts-border-sub);padding:2px 7px;border-radius:5px;color:var(--hts-text-2)"><?php echo esc_html( $s['note'] ); ?></code></div>
							<?php endif; ?>
						<?php endif; ?>
					</div>

					<?php
					// Colonne d'action : collée à droite, centrée verticalement sur
					// la hauteur de la ligne.
					// ⚠️ HTSFree_DS::button() rend TOUJOURS un <button> : pour
					// naviguer, il faut un vrai <a>.
					?>
					<div style="display:flex;flex-direction:column;align-items:flex-end;gap:7px;flex-shrink:0;margin-left:auto;align-self:center">
						<?php if ( ! $is_done ) : ?>
							<?php
							// Attributs supplementaires, echappes un par un. Sert a
							// l'etape du guide, dont le bouton ouvre une boite de
							// dialogue au lieu de naviguer.
							$sup = '';
							if ( ! empty( $s['cta_attrs'] ) && is_array( $s['cta_attrs'] ) ) {
								foreach ( $s['cta_attrs'] as $sup_cle => $sup_val ) {
									$sup .= ' ' . esc_attr( $sup_cle ) . '="' . esc_attr( $sup_val ) . '"';
								}
							}
							?>
							<a class="<?php echo esc_attr( $btn_class ); ?>" href="<?php echo esc_url( $s['cta_url'] ); ?>"<?php echo empty( $s['external'] ) ? '' : ' target="_blank" rel="noopener"'; ?><?php echo $sup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chaque nom et chaque valeur passent par esc_attr() juste au-dessus. ?> style="white-space:nowrap;text-decoration:none"><?php echo esc_html( $s['cta_label'] ); ?></a>
							<?php if ( ! empty( $s['manual'] ) ) : ?>
								<a href="<?php echo esc_url( self::action_url( 'done_' . $s['key'] ) ); ?>" style="font-size:11.5px;font-weight:600;line-height:1.4;color:var(--hts-text-3);text-decoration:none;white-space:nowrap"><?php esc_html_e( 'Mark as done', 'hack-the-seo' ); ?></a>
							<?php endif; ?>
						<?php elseif ( ! empty( $s['manual'] ) ) : ?>
							<a href="<?php echo esc_url( self::action_url( 'undo_' . $s['key'] ) ); ?>" style="font-size:11.5px;font-weight:600;line-height:1.4;color:var(--hts-text-3);text-decoration:none;white-space:nowrap"><?php esc_html_e( 'Undo', 'hack-the-seo' ); ?></a>
						<?php endif; ?>
					</div>

				</div>
			<?php endforeach; ?>
		</div>
		<?php
		/*
		 * LA BOITE DE DIALOGUE DU GUIDE, une seule fois, a la suite de la carte.
		 * Gardee : si le module de l'encart n'est pas charge, l'etape ci-dessus
		 * n'existe pas non plus, et il n'y a rien a ouvrir.
		 */
		if ( class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'modale' ) ) {
			HTSFree_Optin::modale();
		}
	}
}

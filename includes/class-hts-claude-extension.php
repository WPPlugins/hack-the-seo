<?php
/**
 * v1.1.20 — L'extension Hack The SEO pour l'application Claude, fabriquée par le plugin.
 *
 * Le bouton de l'onglet « Claude (application) » (écran Connexion IA) télécharge un fichier
 * .mcpb : une archive ZIP que l'application Claude pour Mac et Windows installe quand on la
 * glisse dans Paramètres > Extensions (le double-clic ne l'ouvre pas toujours). Elle contient
 * trois fichiers :
 *   - manifest.json, construit ici, avec l'adresse du serveur MCP de CE site déjà remplie ;
 *   - server/index.js, le relais entre Claude et le serveur MCP (assets/claude-extension/) ;
 *   - icon.png.
 *
 * Pourquoi fabriquer le fichier ici plutôt que l'héberger : aucune archive dans le paquet
 * (les sources restent lisibles), une mise à jour de l'extension part avec celle du plugin,
 * et le client n'a plus qu'un champ à remplir dans Claude, la clé. La clé n'est JAMAIS
 * écrite dans le fichier : le client la colle lui-même.
 *
 * Aucun appel sortant : l'archive est assemblée en mémoire et envoyée au navigateur.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Claude_Extension {

	const ACTION = 'htsfree_claude_extension';

	/**
	 * Version de l'extension, distincte de celle du plugin. 1.1.0 : relais bilingue (30/10/2026).
	 * 1.2.0 (plugin 1.1.21) : un nom par site, voir self::site().
	 */
	const VERSION = '1.2.0';

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'telecharger' ) );
	}

	/** Adresse du bouton de téléchargement (avec nonce). */
	public static function url() {
		return wp_nonce_url( add_query_arg( 'action', self::ACTION, admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	public static function telecharger() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied', 'hack-the-seo' ) );
		}
		$dossier = HTSFREE_PATH . 'assets/claude-extension/';
		$relais  = file_get_contents( $dossier . 'index.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- fichier local du plugin, pas une adresse.
		$icone   = file_get_contents( $dossier . 'icon.png' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- idem.
		if ( false === $relais || false === $icone ) {
			wp_die( esc_html__( 'The extension files are missing from the plugin. Reinstall Hack The SEO.', 'hack-the-seo' ) );
		}
		$fr       = 0 === strpos( get_user_locale(), 'fr' );
		$manifest = wp_json_encode( self::manifest( $fr ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$archive  = self::zip(
			array(
				'manifest.json'   => $manifest,
				'server/index.js' => $relais,
				'icon.png'        => $icone,
			)
		);

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="hack-the-seo-claude.mcpb"' );
		// v1.1.24 : pas de Content-Length. Un hebergeur qui compresse toutes les reponses (gzip) envoie
		// moins d'octets que la taille annoncee : le navigateur attend la suite et le telechargement bloque.
		echo $archive; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- archive binaire telechargee, pas du HTML.
		exit;
	}

	/**
	 * Le manifest MCPB 0.3. Les textes de l'extension n'existent qu'en français et en anglais
	 * (le relais aussi, variable HTS_LANG) : l'administrateur francophone reçoit la version
	 * française, tous les autres l'anglaise.
	 *
	 * Ne pas renseigner compatibility.runtimes.node : sans lui, Claude fait tourner l'extension
	 * avec son propre Node, et le client n'a rien à installer.
	 *
	 * @param bool $fr Version française.
	 * @return array
	 */
	public static function manifest( $fr ) {
		$t = function ( $texte_fr, $texte_en ) use ( $fr ) {
			return $fr ? $texte_fr : $texte_en;
		};
		$outils = array(
			'hack-the-seo-site-global-score'     => $t( 'Note SEO de tout le site et les contenus les moins bien notés.', 'SEO score of the whole site, and the lowest-rated content.' ),
			'hack-the-seo-page-scores'           => $t( 'Note SEO d\'une page, de son titre et de sa description, avec les problèmes.', 'SEO score of a page, its title and its description, with the problems.' ),
			'hack-the-seo-page-geo-score'        => $t( 'Note d\'une page pour les moteurs d\'IA (GEO).', 'Score of a page for AI engines (GEO).' ),
			'hack-the-seo-cannibalization-pairs' => $t( 'Pages qui se font concurrence sur la même recherche.', 'Pages competing for the same search.' ),
			'hack-the-seo-ai-bots-summary'       => $t( 'Passages des robots d\'IA et des moteurs, robot par robot.', 'AI crawler and search engine visits, crawler by crawler.' ),
			'hack-the-seo-ai-bots-by-page'       => $t( 'Pages lues par les robots d\'IA, et celles qu\'aucun n\'a lues.', 'Pages read by AI crawlers, and the ones none has read.' ),
			'hack-the-seo-ai-bots-timeline'      => $t( 'Passages des robots d\'IA jour par jour.', 'AI crawler visits, day by day.' ),
			'hack-the-seo-redirects-list'        => $t( 'Redirections du site.', 'The site\'s redirects.' ),
			'hack-the-seo-notfound-log'          => $t( 'Adresses qui renvoient une erreur 404.', 'Addresses that return a 404 error.' ),
			'hack-the-seo-llmstxt-get'           => $t( 'Le fichier llms.txt servi aux IA.', 'The llms.txt file served to AI.' ),
			'hack-the-seo-page-markdown'         => $t( 'Une page telle que les IA la lisent.', 'A page as AI reads it.' ),
			'hack-the-seo-site-health'           => $t( 'Dernier bilan SEO du site : ce qui est réglé, ce qui manque.', 'Latest SEO check-up of the site: what is set, what is missing.' ),
			'hack-the-seo-titles-to-review'      => $t( 'Pages dont le titre ou la description Google peut gagner des clics.', 'Pages whose Google title or description can win more clicks.' ),
		);
		$liste = array();
		foreach ( $outils as $nom => $description ) {
			$liste[] = array(
				'name'        => $nom,
				'description' => $description,
			);
		}
		return array(
			'manifest_version' => '0.3',
			'name'             => self::nom_technique( self::site() ),
			'display_name'     => 'Hack The SEO (' . self::site() . ')',
			'version'          => self::VERSION,
			'description'      => $t(
				'Branchez Claude sur votre site WordPress : il lit vos notes SEO, les visites des robots d\'IA et les pages qui se font concurrence. Lecture seule.',
				'Connect Claude to your WordPress site: it reads your SEO scores, AI crawler visits and competing pages. Read-only.'
			),
			'long_description' => $t(
				"Cette extension relie l'application Claude à l'extension WordPress gratuite Hack The SEO. Claude lit les données de votre site et répond avec vos pages, vos notes et les actions à faire. Il ne peut rien publier, modifier ni supprimer. Vous coupez l'accès quand vous voulez en supprimant la clé dans votre profil WordPress.\n\nL'adresse de votre site est déjà remplie. Il ne reste que la clé : dans WordPress, Hack The SEO > Connexion IA, créez une clé de connexion et copiez-la.",
				"This extension links the Claude app to the free Hack The SEO WordPress plugin. Claude reads your site's data and answers with your pages, your scores and what to do. It cannot publish, change or delete anything. You cut access whenever you want by deleting the key in your WordPress profile.\n\nYour site's address is already filled in. Only the key is left: in WordPress, Hack The SEO > AI connection, create a connection key and copy it."
			),
			'author'           => array(
				'name' => 'Hack The SEO',
				'url'  => 'https://hacktheseo.com',
			),
			'homepage'         => 'https://hacktheseo.com',
			'support'          => 'https://wordpress.org/support/plugin/hack-the-seo/',
			'icon'             => 'icon.png',
			'server'           => array(
				'type'        => 'node',
				'entry_point' => 'server/index.js',
				'mcp_config'  => array(
					'command' => 'node',
					'args'    => array( '${__dirname}/server/index.js' ),
					'env'     => array(
						'HTS_SITE_URL' => '${user_config.site_url}',
						'HTS_KEY'      => '${user_config.key}',
						'HTS_LANG'     => $fr ? 'fr' : 'en',
					),
				),
			),
			'tools'            => $liste,
			'tools_generated'  => true,
			'user_config'      => array(
				'site_url' => array(
					'type'        => 'string',
					'title'       => $t( 'Adresse de connexion', 'Connection address' ),
					'description' => $t(
						'Déjà remplie pour votre site. Dans WordPress : Hack The SEO > Connexion IA, onglet Claude (application).',
						'Already filled in for your site. In WordPress: Hack The SEO > AI connection, Claude app tab.'
					),
					'default'     => rest_url( 'htsfree/v1/mcp' ),
					'required'    => true,
				),
				'key'      => array(
					'type'        => 'string',
					'title'       => $t( 'Clé de connexion', 'Connection key' ),
					'description' => $t(
						'Dans WordPress : Hack The SEO > Connexion IA, champ « Clé de connexion ». Copiez tout, « Basic » compris.',
						'In WordPress: Hack The SEO > AI connection, field "Connection key". Copy all of it, "Basic" included.'
					),
					'required'    => true,
					'sensitive'   => true,
				),
			),
			'compatibility'    => array(
				'platforms' => array( 'darwin', 'win32', 'linux' ),
			),
			'keywords'         => array( 'wordpress', 'seo', 'geo', 'hack the seo' ),
			'license'          => 'GPL-2.0-or-later',
		);
	}

	/**
	 * Le site, tel que le client le reconnaît dans Claude : « monsite.fr », « monsite.fr/blog ».
	 *
	 * Claude range une extension sous « auteur + name » du manifest. Avec un name fixe
	 * (« hack-the-seo » jusqu'à la 1.1.20), l'extension d'un deuxième site remplaçait celle du
	 * premier : Claude n'en gardait qu'une. Le nom du site dans le name les sépare.
	 *
	 * @return string
	 */
	public static function site() {
		$url  = wp_parse_url( home_url() );
		$site = isset( $url['host'] ) ? strtolower( $url['host'] ) : '';
		$site = preg_replace( '/^www\./', '', $site );
		if ( isset( $url['port'] ) ) {
			$site .= ':' . (int) $url['port'];
		}
		if ( ! empty( $url['path'] ) && '/' !== $url['path'] ) {
			$site .= '/' . trim( $url['path'], '/' );
		}
		return '' !== $site ? $site : 'WordPress';
	}

	/**
	 * Le name du manifest : « hack-the-seo-monsite-fr » (minuscules, chiffres et tirets).
	 *
	 * @param string $site Résultat de self::site().
	 * @return string
	 */
	public static function nom_technique( $site ) {
		$slug = trim( substr( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $site ) ), 0, 60 ), '-' );
		return '' !== $slug ? 'hack-the-seo-' . $slug : 'hack-the-seo';
	}

	/**
	 * Archive ZIP sans compression (méthode « stored »), assemblée en mémoire : ne dépend pas
	 * de l'extension PHP zip, absente chez certains hébergeurs.
	 *
	 * @param array $fichiers Chemin dans l'archive => contenu.
	 * @return string
	 */
	public static function zip( array $fichiers ) {
		// Date fixe (30/10/2026, 12:00) : deux téléchargements donnent la même archive.
		$heure   = ( 12 << 11 );
		$jour    = ( ( 2026 - 1980 ) << 9 ) | ( 10 << 5 ) | 30;
		$corps   = '';
		$central = '';
		foreach ( $fichiers as $nom => $contenu ) {
			$crc     = crc32( $contenu );
			$taille  = strlen( $contenu );
			$decal   = strlen( $corps );
			$entete  = pack( 'vvvvvVVVvv', 20, 0x0800, 0, $heure, $jour, $crc, $taille, $taille, strlen( $nom ), 0 );
			$corps  .= "PK\x03\x04" . $entete . $nom . $contenu;
			$central .= "PK\x01\x02" . pack( 'vvvvvvVVVvvvvvVV', 0x0314, 20, 0x0800, 0, $heure, $jour, $crc, $taille, $taille, strlen( $nom ), 0, 0, 0, 0, 0644 << 16, $decal ) . $nom;
		}
		$fin = "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, count( $fichiers ), count( $fichiers ), strlen( $central ), strlen( $corps ), 0 );
		return $corps . $central . $fin;
	}
}

HTSFree_Claude_Extension::init();

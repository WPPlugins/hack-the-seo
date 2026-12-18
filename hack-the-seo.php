<?php
/**
 * @wordpress-plugin
 * Plugin Name:       Hack The SEO
 * Plugin URI:        https://hacktheseo.com/wordpress-seo-plugin/
 * Description:       Complete technical SEO, computed locally: meta tags, JSON-LD schema, XML sitemap, redirects and 404 log, breadcrumbs, robots, canonical, llms.txt. No account required.
 * Version:           1.1.25
 * Author:            Hack The SEO
 * Author URI:        https://profiles.wordpress.org/hacktheseo/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hack-the-seo
 * Domain Path:       /languages
 * Requires PHP:      7.4
 * Requires at least: 5.9
 *
 * Hack The SEO (version gratuite) — plugin d'acquisition wordpress.org.
 * Conforme au CDC v2.1 : FR-1 (loader), FR-1bis (contrat du loader), FR-2 (garde
 * anti-collision), FR-3 (pas de build-flags).
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/* -------------------------------------------------------------------------
 * Exclusion mutuelle avec la version Pro (hacktheseo) : elle fournit les
 * mêmes classes (superset). Si le Pro est actif, le gratuit ne déclare RIEN
 * (sinon « Cannot redeclare »). get_option plutôt qu'is_plugin_active pour
 * rester léger côté front (pas d'include admin). Ce garde couvre le sens
 * « Pro déjà actif, quelqu'un (ré)active le gratuit » ; le sens inverse
 * (activation du Pro pendant que le gratuit est chargé) est traité CÔTÉ
 * PAYANT, qui désactive le gratuit à son activation — ici, trop tard.
 * ---------------------------------------------------------------------- */
$htsfree_active_plugins = (array) get_option( 'active_plugins', array() );
if ( is_multisite() ) {
	$htsfree_active_plugins = array_merge(
		$htsfree_active_plugins,
		array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) )
	);
}
if ( in_array( 'hacktheseo/hack-the-seo-light.php', $htsfree_active_plugins, true ) ) {
	unset( $htsfree_active_plugins );
	return; // Le Pro prend le relais : le gratuit s'efface entièrement.
}
unset( $htsfree_active_plugins );

/* -------------------------------------------------------------------------
 * FR-1 / FR-3 — Constantes. Aucun config/build-flags.php dans le free :
 * l'URL SaaS est une constante unique (logique prod, sans whitelist prep).
 * ---------------------------------------------------------------------- */
define( 'HTSFREE_VERSION', '1.1.25' );
define( 'HTSFREE_FILE', __FILE__ );
define( 'HTSFREE_PATH', plugin_dir_path( __FILE__ ) );
define( 'HTSFREE_URL', plugin_dir_url( __FILE__ ) );

if ( ! defined( 'HTSFREE_SAAS_URL' ) ) {
	define( 'HTSFREE_SAAS_URL', 'https://app.hacktheseo.com' );
}

/* =========================================================================
 * FR-1bis — VOLET « FONCTIONS GLOBALES PORTÉES PAR LE LOADER » (gap B3).
 *
 * Les modules extraits appellent ces helpers, souvent SANS garde
 * function_exists (vérifié sur v4.1.42 : hts_add_log ×114, hts_word_count ×11
 * dont schema-markup.php:1715 exécuté dans wp_head, hts_sql_post_types_in ×6,
 * hts_url_to_postid ×4). Le loader du free étant réécrit de zéro, leur absence
 * provoquerait un fatal front sur chaque page. Ils sont donc portés ici, à
 * l'identique de la source, sauf mention explicite.
 *
 * ⚠️ Ces déclarations vivent DANS une fonction, appelée par hts_free_boot()
 * APRÈS la garde FR-2 — jamais au niveau racine du fichier. Raison, vérifiée
 * par le test de cohabitation T6.2 : le plugin payant déclare hts_get_api_base_url()
 * (:2360), hts_get_api_key() (:2422) et hts_url_to_postid() (:2439) SANS garde
 * function_exists. Comme « hack-the-seo » se charge avant « hacktheseo » (ordre
 * alphabétique), des déclarations racine ici feraient planter le payant avec
 * « Cannot redeclare function » — le site entier. Le volet B3 (porter les
 * helpers) et la garde M1 (ne rien déclarer avant la garde) se contredisent :
 * cette indirection est ce qui réconcilie les deux.
 * ====================================================================== */

/**
 * Déclare les helpers globaux. Appelée uniquement depuis hts_free_boot(),
 * après vérification que le plugin payant n'est pas actif. Les fonctions
 * déclarées ici deviennent globales dès l'appel.
 */
function htsfree_declare_helpers() {

if ( ! function_exists( 'htsfree_inline_assets_handle' ) ) {
	/**
	 * Enregistre les deux poignées « sans fichier » qui portent le CSS et le JS
	 * en ligne de l'administration.
	 *
	 * wordpress.org demande que tout CSS/JS passe par les fonctions du cœur
	 * plutôt que par des balises écrites à la main. wp_register_style() et
	 * wp_register_script() acceptent une source à false : la poignée n'a alors
	 * aucun fichier, elle ne sert qu'à transporter du code en ligne. C'est le
	 * motif prévu pour exactement ce cas.
	 *
	 * Le JS est déclaré « in_footer » : les écrans le construisent pendant le
	 * rendu du corps de page, donc bien avant que le pied ne soit imprimé.
	 *
	 * @return void
	 */
	function htsfree_inline_assets_handle() {
		if ( ! wp_style_is( 'htsfree-inline', 'registered' ) ) {
			wp_register_style( 'htsfree-inline', false, array(), HTSFREE_VERSION );
			wp_enqueue_style( 'htsfree-inline' );
		}
		if ( ! wp_script_is( 'htsfree-inline', 'registered' ) ) {
			wp_register_script( 'htsfree-inline', false, array(), HTSFREE_VERSION, true );
			wp_enqueue_script( 'htsfree-inline' );
		}
	}
	add_action( 'admin_enqueue_scripts', 'htsfree_inline_assets_handle' );
	// Et côté public : un module qui sort du CSS sur le front doit trouver la
	// poignée DÉJÀ enfilée quand wp_head imprime les styles. L'enregistrer
	// seulement à la volée, depuis wp_head, arriverait trop tard : le CSS
	// partirait dans le pied de page et les visiteurs verraient la page
	// s'afficher non stylée avant de se corriger.
	add_action( 'wp_enqueue_scripts', 'htsfree_inline_assets_handle', 5 );
}

if ( ! function_exists( 'htsfree_inline_css' ) ) {
	/**
	 * Ajoute du CSS en ligne, via le cœur.
	 *
	 * @param string $css Feuille, sans balise style.
	 * @return void
	 */
	function htsfree_inline_css( $css ) {
		$css = trim( (string) $css );
		if ( '' === $css ) {
			return;
		}
		htsfree_inline_assets_handle();

		// Poignée préférée : celle du design system, pour ne produire qu'une
		// seule balise en sortie.
		$poignee = wp_style_is( 'htsfree-ds-tokens', 'enqueued' ) ? 'htsfree-ds-tokens' : 'htsfree-inline';

		// ⚠️ MAIS une poignée DÉJÀ IMPRIMÉE ne sera jamais reprise. Le cœur marque
		// chaque poignée sortie comme « done », et WP_Dependencies::all_deps()
		// fait « if ( in_array( $handle, $this->done ) ) continue; » : tout CSS
		// greffé après coup est avalé SANS ERREUR. Or les écrans construisent
		// leur CSS pendant le corps de page, donc bien après l'impression de
		// l'en-tête. Mesuré avant ce correctif : 5363 octets confiés par l'écran
		// Cannibalisation, 0 imprimé.
		// Dans ce cas on ouvre une poignée neuve, que print_late_styles() sortira.
		$styles = wp_styles();
		if ( $styles && in_array( $poignee, (array) $styles->done, true ) ) {
			static $tardives = 0;
			++$tardives;
			$poignee = 'htsfree-inline-late-' . $tardives;
			wp_register_style( $poignee, false, array(), HTSFREE_VERSION );
			wp_enqueue_style( $poignee );
		}

		wp_add_inline_style( $poignee, $css );
	}
}

if ( ! function_exists( 'htsfree_inline_js' ) ) {
	/**
	 * Ajoute du JavaScript en ligne, via le cœur.
	 *
	 * @param string $js Code, sans balise script.
	 * @return void
	 */
	function htsfree_inline_js( $js ) {
		$js = trim( (string) $js );
		if ( '' === $js ) {
			return;
		}
		htsfree_inline_assets_handle();

		// Même garde que pour le CSS. « htsfree-inline » est déclarée pour le pied de
		// page, donc elle n'est normalement pas encore sortie quand un écran se
		// rend ; mais un module qui parle depuis un crochet tardif tomberait dans
		// le même piège, et un script avalé en silence ne se voit pas.
		$poignee = 'htsfree-inline';
		$scripts = wp_scripts();
		if ( $scripts && in_array( $poignee, (array) $scripts->done, true ) ) {
			static $tardifs = 0;
			++$tardifs;
			$poignee = 'htsfree-inline-late-' . $tardifs;
			wp_register_script( $poignee, false, array(), HTSFREE_VERSION, true );
			wp_enqueue_script( $poignee );
		}

		wp_add_inline_script( $poignee, $js );
	}
}

if ( ! function_exists( 'htsfree_cache_dir' ) ) {
	/**
	 * Dossier de cache du plugin, DANS le dossier des téléversements.
	 *
	 * Le chemin était écrit en dur : WP_CONTENT_DIR . '/uploads/hts-cache/'.
	 * C'est faux dès que le site déplace ses téléversements (constante
	 * UPLOADS, filtre upload_dir, multisite qui range par blog) : on écrivait
	 * alors à côté, ou pas du tout. wp_upload_dir() donne le vrai chemin, et
	 * le sous-dossier porte le slug du plugin comme le demande l'annuaire.
	 *
	 * @param string $sub Sous-dossier optionnel, sans slash de tête.
	 * @return string Chemin absolu terminé par un slash, ou '' si indisponible.
	 */
	function htsfree_cache_dir( $sub = '' ) {
		$up = wp_upload_dir();
		if ( ! empty( $up['error'] ) || empty( $up['basedir'] ) ) {
			return '';
		}
		$dir = trailingslashit( $up['basedir'] ) . 'hack-the-seo/';
		if ( '' !== $sub ) {
			$dir .= trailingslashit( ltrim( $sub, '/' ) );
		}
		return $dir;
	}
}

if ( ! function_exists( 'htsfree_get_api_base_url' ) ) {
	/**
	 * URL de base du SaaS.
	 *
	 * FR-3 : le free n'a pas de build-flags — la constante fait foi et la
	 * lecture en base (whitelist prep du payant) est supprimée.
	 *
	 * @return string
	 */
	function htsfree_get_api_base_url() {
		if ( defined( 'HTS_FORCE_API_BASE_URL' ) ) {
			return rtrim( HTS_FORCE_API_BASE_URL, '/' );
		}
		return rtrim( HTSFREE_SAAS_URL, '/' );
	}
}

if ( ! function_exists( 'htsfree_get_api_key' ) ) {
	/**
	 * Clé du compte Hack The SEO (posée par la connexion au compte gratuit).
	 * Vide tant que l'utilisateur n'a pas connecté de compte : le plugin SEO
	 * fonctionne intégralement sans.
	 *
	 * @return string
	 */
	function htsfree_get_api_key() {
		if ( defined( 'HTS_API_KEY' ) && HTS_API_KEY ) {
			return HTS_API_KEY;
		}
		return get_option( 'hts_api_key', '' );
	}
}

if ( ! function_exists( 'htsfree_url_to_postid' ) ) {
	/**
	 * Résout une URL en ID de contenu, avec repli WooCommerce.
	 *
	 * url_to_postid() du cœur échoue sur certaines URL de produits
	 * (permaliens personnalisés, base boutique, slugs traduits) : on ajoute
	 * une recherche par slug en base.
	 *
	 * @param  string $url URL complète ou chemin.
	 * @return int         ID du contenu, ou 0.
	 */
	function htsfree_url_to_postid( $url ) {
		$post_id = url_to_postid( $url );
		if ( $post_id ) {
			return $post_id;
		}

		$post_id = url_to_postid( rtrim( $url, '/' ) );
		if ( $post_id ) {
			return $post_id;
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! $path ) {
			return 0;
		}

		$slug = basename( untrailingslashit( $path ) );
		if ( ! $slug || '/' === $slug ) {
			return 0;
		}

		global $wpdb;
		$post_types = array( 'post', 'page' );
		if ( class_exists( 'WooCommerce' ) ) {
			$post_types[] = 'product';
		}
		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$args         = array_merge( array( $slug ), $post_types );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read-only URL-to-ID lookup on the core posts table; the table name comes from $wpdb->posts and the IN() list is internally generated '%s' tokens, with every user value bound via $wpdb->prepare(). One-off per-request resolution, so row caching is not applicable.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type IN ($placeholders) AND post_status = 'publish' LIMIT 1",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $found ? (int) $found : 0;
	}
}

if ( ! function_exists( 'htsfree_get_seo_post_types' ) ) {
	/**
	 * Types de contenu suivis par le SEO : réglage sitemap de l'utilisateur,
	 * avec repli sur tous les types publics. Mis en cache par requête.
	 *
	 * @param  bool $names_only Slugs seuls (true) ou objets WP_Post_Type (false).
	 * @return array
	 */
	function htsfree_get_seo_post_types( $names_only = true ) {
		static $cache_names = null, $cache_objects = null;

		if ( $names_only && null !== $cache_names ) {
			return $cache_names;
		}
		if ( ! $names_only && null !== $cache_objects ) {
			return $cache_objects;
		}

		$sm_types = array();
		if ( class_exists( 'HTSFree_Sitemap' ) ) {
			$sm = HTSFree_Sitemap::get_settings();
			if ( ! empty( $sm['post_types'] ) && is_array( $sm['post_types'] ) ) {
				$sm_types = $sm['post_types'];
			}
		}

		$all_pts = get_post_types( array( 'public' => true ), 'objects' );
		unset( $all_pts['attachment'] );

		if ( empty( $sm_types ) ) {
			$sm_types = array_keys( $all_pts );
		} else {
			$sm_types = array_unique( array_merge( array( 'post', 'page' ), $sm_types ) );
			$sm_types = array_intersect( $sm_types, array_keys( $all_pts ) );
		}

		$sm_types = array_values( $sm_types );

		$cache_names   = $sm_types;
		$cache_objects = array();
		foreach ( $sm_types as $slug ) {
			if ( isset( $all_pts[ $slug ] ) ) {
				$cache_objects[ $slug ] = $all_pts[ $slug ];
			}
		}

		return $names_only ? $cache_names : $cache_objects;
	}
}

if ( ! function_exists( 'htsfree_sql_post_types_in' ) ) {
	/**
	 * Clause SQL IN(...) des types de contenu SEO, ex. "IN ('post','page')".
	 *
	 * @return string
	 */
	function htsfree_sql_post_types_in() {
		global $wpdb;
		$types = htsfree_get_seo_post_types();
		if ( empty( $types ) ) {
			$types = array( 'post', 'page' );
		}
		$escaped = array_map(
			function ( $t ) use ( $wpdb ) {
				return $wpdb->prepare( '%s', $t );
			},
			$types
		);
		return 'IN (' . implode( ',', $escaped ) . ')';
	}
}

if ( ! function_exists( 'htsfree_seo_post_types_list' ) ) {
	/**
	 * SEO post type slugs as a flat array, for building fully prepared
	 * IN ( %s, %s, ... ) clauses with $wpdb->prepare().
	 *
	 * @return string[] Never empty (falls back to post + page).
	 */
	function htsfree_seo_post_types_list() {
		$types = function_exists( 'htsfree_get_seo_post_types' ) ? htsfree_get_seo_post_types() : array();
		$types = array_values( array_filter( array_map( 'strval', (array) $types ) ) );
		return empty( $types ) ? array( 'post', 'page' ) : $types;
	}
}

if ( ! function_exists( 'htsfree_add_log' ) ) {
	/**
	 * Journal d'activité interne (option hts_activity_logs, plafonnée à 200
	 * entrées, autoload=false). Purgée par uninstall.php (FR-5).
	 *
	 * @param string $message Message.
	 * @param string $type    info|warn|error.
	 * @param string $source  Module émetteur.
	 */
	function htsfree_add_log( $message, $type = 'info', $source = 'sync' ) {
		$logs = get_option( 'htsfree_activity_logs' );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}

		array_unshift(
			$logs,
			array(
				'message' => sanitize_text_field( $message ),
				'type'    => $type,
				'source'  => $source,
				'time'    => current_time( 'Y-m-d H:i:s' ),
			)
		);

		$logs = array_slice( $logs, 0, 200 );
		update_option( 'htsfree_activity_logs', $logs, false );
	}
}

if ( ! function_exists( 'htsfree_get_logs' ) ) {
	/**
	 * @param  int $limit Nombre d'entrées.
	 * @return array
	 */
	function htsfree_get_logs( $limit = 20 ) {
		$logs = get_option( 'htsfree_activity_logs' );
		if ( ! is_array( $logs ) ) {
			return array();
		}
		return array_slice( $logs, 0, $limit );
	}
}

if ( ! function_exists( 'htsfree_debug_log' ) ) {
	/**
	 * Journal de débogage — n'écrit que si WP_DEBUG_LOG est actif.
	 *
	 * @param string $message Message.
	 * @param string $source  Module émetteur.
	 */
	function htsfree_debug_log( $message, $source = 'hts' ) {
		/* WP_DEBUG ne suffit PAS comme condition : ces traces sont un outil de
		 * developpement du plugin, pas un diagnostic pour l'utilisateur. Sous
		 * WP_DEBUG seul — ce que teste justement l'equipe de revue de
		 * wordpress.org — elles remplissaient le journal du site a chaque
		 * chargement de page. Il faut desormais poser HTSFREE_DEBUG dans
		 * wp-config.php pour les voir. */
		if ( defined( 'HTSFREE_DEBUG' ) && HTSFREE_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( '[HTS][%s] %s', $source, $message ) );
		}
	}
}

if ( ! function_exists( 'htsfree_word_count' ) ) {
	/**
	 * Comptage de mots tenant compte des accents (str_word_count() coupe sur
	 * les caractères accentués et sous-compte le français).
	 *
	 * @param  string $text Texte brut.
	 * @return int
	 */
	function htsfree_word_count( $text ) {
		if ( empty( $text ) ) {
			return 0;
		}
		return str_word_count( $text, 0, 'àâäéèêëïîôùûüÿçœæÀÂÄÉÈÊËÏÎÔÙÛÜŸÇŒÆ' );
	}
}

if ( ! function_exists( 'htsfree_is_utility_page' ) ) {
	/**
	 * v1.1.18 : page utilitaire (panier, commande, compte, mentions, confidentialite...)
	 * a ecarter des classements. Le code appelait hts_is_utility_page(), fonction du
	 * PAYANT, jamais definie dans le gratuit : ces pages n'etaient jamais filtrees.
	 *
	 * @param int $post_id ID du contenu.
	 * @return bool
	 */
	function htsfree_is_utility_page( $post_id ) {
		static $cache = array();
		$post_id = (int) $post_id;
		if ( isset( $cache[ $post_id ] ) ) {
			return $cache[ $post_id ];
		}
		$systeme = array( (int) get_option( 'wp_page_for_privacy_policy' ) );
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount', 'terms' ) as $wc_page ) {
				$systeme[] = (int) wc_get_page_id( $wc_page );
			}
		}
		if ( $post_id > 0 && in_array( $post_id, $systeme, true ) ) {
			return $cache[ $post_id ] = true;
		}
		$post = get_post( $post_id );
		$slugs = array( 'cgv', 'cgu', 'mentions-legales', 'privacy-policy', 'politique-de-confidentialite', 'cookie-policy', 'panier', 'cart', 'checkout', 'commande', 'mon-compte', 'my-account', 'login', 'register', 'rgpd', 'gdpr', 'terms' );
		return $cache[ $post_id ] = ( $post && in_array( $post->post_name, $slugs, true ) );
	}
}

if ( ! function_exists( 'htsfree_site_closed' ) ) {
	/**
	 * v1.1.18 : site ferme aux visiteurs par une extension de maintenance ou de
	 * lancement prochain. llms.txt, llms-full.txt et les pages .md suivent alors la
	 * meme regle que les pages du site. Qui peut modifier les contenus garde l'acces,
	 * comme ces extensions le font pour leurs apercus.
	 *
	 * Extensions reconnues : Maintenance (WebFactory), LightStart (WP Maintenance
	 * Mode), Under Construction, SeedProd, mode maintenance d'Elementor. Les autres
	 * passent par le filtre « htsfree_site_closed ».
	 *
	 * @param  bool $pour_tous v1.1.24 : true = ferme aux visiteurs anonymes, quel que soit l'utilisateur.
	 * @return bool
	 */
	function htsfree_site_closed( $pour_tous = false ) {
		static $ferme  = null;
		static $par_wc = false;
		if ( null === $ferme ) {
			$ferme = false;
			if ( defined( 'MTNC_FILE' ) ) {
				$o     = get_option( 'mtnc-options' );
				$ferme = is_array( $o ) && isset( $o['options']['status'] ) && '1' === (string) $o['options']['status'];
			}
			if ( ! $ferme && class_exists( 'WP_Maintenance_Mode' ) ) {
				$o     = get_option( 'wpmm_settings' );
				$ferme = is_array( $o ) && ! empty( $o['general']['status'] );
			}
			if ( ! $ferme && class_exists( 'UCP' ) ) {
				$o     = get_option( 'ucp_options' );
				$ferme = is_array( $o ) && ! empty( $o['status'] );
			}
			if ( ! $ferme && ( defined( 'SEEDPROD_VERSION' ) || defined( 'SEEDPROD_PRO_VERSION' ) ) ) {
				$o     = json_decode( (string) get_option( 'seedprod_settings', '' ), true );
				$ferme = is_array( $o ) && ( ! empty( $o['enable_coming_soon_mode'] ) || ! empty( $o['enable_maintenance_mode'] ) );
			}
			if ( ! $ferme && defined( 'ELEMENTOR_VERSION' ) ) {
				// Elementor n'active son mode qu'avec un modele de page choisi.
				$ferme = in_array( (string) get_option( 'elementor_maintenance_mode_mode', '' ), array( 'maintenance', 'coming_soon' ), true )
					&& (int) get_option( 'elementor_maintenance_mode_template_id', 0 ) > 0;
			}
			// v1.1.24 : site reserve aux personnes connectees ou ferme par une autre extension
			// courante (Force Login, Password Protected). Comme pour la maintenance, la requete
			// continue alors dans WordPress, et c'est l'extension qui decide.
			if ( ! $ferme && function_exists( 'v_forcelogin' ) ) {
				$hote    = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
				$chemin  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
				$adresse = ( is_ssl() ? 'https://' : 'http://' ) . $hote . $chemin;
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtres de Force Login, lus tels quels.
				$ferme = ! apply_filters( 'v_forcelogin_bypass', in_array( $adresse, (array) apply_filters( 'v_forcelogin_whitelist', array() ), true ), $adresse );
			}
			if ( ! $ferme && class_exists( 'Password_Protected' ) ) {
				$pp    = isset( $GLOBALS['Password_Protected'] ) ? $GLOBALS['Password_Protected'] : null;
				$ferme = ( is_object( $pp ) && method_exists( $pp, 'is_active' ) ) ? (bool) $pp->is_active() : (bool) get_option( 'password_protected_status' );
			}
			// Mode « Bientot disponible » de WooCommerce pour TOUT le site (boutique seule : voir
			// htsfree_store_coming_soon()), site prive de Members, Restricted Site Access, acces global
			// d'Ultimate Member reserve aux personnes connectees.
			if ( ! $ferme && defined( 'WC_VERSION' ) ) {
				$ferme  = 'yes' === (string) get_option( 'woocommerce_coming_soon', '' ) && 'yes' !== (string) get_option( 'woocommerce_store_pages_only', '' );
				$par_wc = $ferme;
			}
			if ( ! $ferme && function_exists( 'members_is_private_blog' ) ) {
				$ferme = (bool) members_is_private_blog();
			}
			if ( ! $ferme && class_exists( 'Restricted_Site_Access' ) ) {
				$ferme = 2 === (int) get_option( 'blog_public', 1 );
			}
			if ( ! $ferme && function_exists( 'UM' ) ) {
				$um    = get_option( 'um_options' );
				$ferme = is_array( $um ) && isset( $um['accessible'] ) && 2 === (int) $um['accessible'];
			}
			$ferme = (bool) apply_filters( 'htsfree_site_closed', $ferme );
		}
		// WooCommerce montre le site a cette requete (exclusion, lien de partage prive).
		if ( $ferme && $par_wc && ! $pour_tous && htsfree_wc_coming_soon_exclu() ) {
			return false;
		}
		return $ferme && ( $pour_tous || ! current_user_can( 'edit_posts' ) );
	}
}

if ( ! function_exists( 'htsfree_wc_coming_soon_exclu' ) ) {
	/**
	 * v1.1.24 — cette requete est-elle exclue du « Bientot disponible »
	 * de WooCommerce ? Memes exceptions que WooCommerce : le filtre woocommerce_coming_soon_exclude,
	 * puis le lien de partage prive (cle woocommerce_share_key dans l'adresse ou le temoin woo-share).
	 *
	 * @return bool
	 */
	function htsfree_wc_coming_soon_exclu() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtre de WooCommerce, lu tel quel.
		if ( apply_filters( 'woocommerce_coming_soon_exclude', false ) ) {
			return true;
		}
		if ( 'yes' !== (string) get_option( 'woocommerce_private_link', '' ) ) {
			return false;
		}
		$cle = (string) get_option( 'woocommerce_share_key', '' );
		if ( '' === $cle ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture d'une cle de partage, aucune action.
		$recu = isset( $_GET['woo-share'] ) ? sanitize_text_field( wp_unslash( $_GET['woo-share'] ) ) : ( isset( $_COOKIE['woo-share'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['woo-share'] ) ) : '' );
		return '' !== $recu && hash_equals( $cle, $recu );
	}
}

if ( ! function_exists( 'htsfree_store_coming_soon' ) ) {
	/**
	 * v1.1.24 — mode « Bientot disponible » de WooCommerce limite a la
	 * boutique (reglage par defaut d'une boutique neuve depuis WooCommerce 9.3) : le reste du site
	 * est public, les pages de la boutique ne le sont pas.
	 *
	 * @param WP_Post|null $post      null : le mode est-il actif ? Sinon : cette page est-elle cachee ?
	 * @param bool         $pour_tous true : sans tenir compte de l'utilisateur de la requete.
	 * @return bool
	 */
	function htsfree_store_coming_soon( $post = null, $pour_tous = false ) {
		if ( ! defined( 'WC_VERSION' ) || 'yes' !== (string) get_option( 'woocommerce_coming_soon', '' ) || 'yes' !== (string) get_option( 'woocommerce_store_pages_only', '' ) ) {
			return false;
		}
		if ( ! $pour_tous && ( current_user_can( 'edit_posts' ) || htsfree_wc_coming_soon_exclu() ) ) {
			return false;
		}
		if ( null === $post ) {
			return true;
		}
		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}
		if ( 'product' === $post->post_type ) {
			return true;
		}
		if ( 'page' !== $post->post_type || ! function_exists( 'wc_get_page_id' ) ) {
			return false;
		}
		$pages = array(
			'shop'        => wc_get_page_id( 'shop' ),
			'cart'        => wc_get_page_id( 'cart' ),
			'checkout'    => wc_get_page_id( 'checkout' ),
			'terms'       => function_exists( 'wc_terms_and_conditions_page_id' ) ? wc_terms_and_conditions_page_id() : 0,
			'coming_soon' => wc_get_page_id( 'coming_soon' ),
		);
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtre de WooCommerce, lu tel quel.
		$pages = (array) apply_filters( 'woocommerce_store_pages', $pages );
		return in_array( (int) $post->ID, array_map( 'intval', $pages ), true );
	}
}

if ( ! function_exists( 'htsfree_contenu_reserve' ) ) {
	/**
	 * v1.1.24 — ce contenu est-il reserve aux membres par une extension
	 * d'adhesion ?
	 *
	 * Paid Memberships Pro, MemberPress, Restrict Content (Pro) et WooCommerce Memberships. Le
	 * balisage, la description automatique et la page .md suivent la meme regle que la page.
	 * Reponse pour un visiteur ANONYME, quel que soit l'utilisateur de la requete. Les autres extensions se declarent
	 * par le filtre « htsfree_contenu_reserve ». Une erreur d'une extension ne casse jamais la page.
	 *
	 * @param WP_Post|int $post Contenu.
	 * @return bool
	 */
	function htsfree_contenu_reserve( $post ) {
		static $memo = array();
		$post = get_post( $post );
		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}
		// Reponse gardee le temps d'une page vue du site (lecture seule) ; jamais pendant une
		// ecriture (administration, AJAX, REST, cron), ou la restriction peut changer.
		$memo_ok = did_action( 'wp' ) && ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		if ( $memo_ok && isset( $memo[ $post->ID ] ) ) {
			return (bool) apply_filters( 'htsfree_contenu_reserve', $memo[ $post->ID ], $post );
		}
		$reserve = false;
		try {
			if ( function_exists( 'pmpro_has_membership_access' ) ) {
				$acces   = pmpro_has_membership_access( $post->ID, null, true );
				$reserve = is_array( $acces ) && ! empty( $acces[1] );
			}
			if ( ! $reserve && class_exists( 'MeprRule' ) && method_exists( 'MeprRule', 'get_rules' ) ) {
				$reserve = (bool) array_filter( (array) MeprRule::get_rules( $post ) );
			}
			if ( ! $reserve && function_exists( 'rcp_is_restricted_content' ) ) {
				$reserve = (bool) rcp_is_restricted_content( $post->ID );
			}
			if ( ! $reserve && function_exists( 'wc_memberships_is_post_content_restricted' ) ) {
				$reserve = (bool) wc_memberships_is_post_content_restricted( $post->ID );
			}
		} catch ( \Throwable $e ) {
			$reserve = false;
		}
		if ( $memo_ok ) {
			$memo[ $post->ID ] = $reserve;
		}
		return (bool) apply_filters( 'htsfree_contenu_reserve', $reserve, $post );
	}
}

if ( ! function_exists( 'htsfree_html_to_text' ) ) {
	/**
	 * v1.1.18 : HTML vers texte sur une ligne, sans coller les mots.
	 *
	 * wp_strip_all_tags() retire les balises sans rien mettre a leur place :
	 * « <h2>Pourquoi ?</h2><p>Un bois</p> » devenait « Pourquoi ?Un bois », et
	 * « <li>Huile</li><li>Vernis</li> » devenait « HuileVernis » (editeur
	 * classique, constructeurs de pages, tout contenu sans retour a la ligne entre
	 * les blocs). Une espace remplace chaque balise de BLOC ; les balises en ligne
	 * (strong, a, em) ne bougent pas, pour ne pas ecrire « l' arbre ».
	 *
	 * @param  string $html HTML.
	 * @return string Texte, espaces ramenees a une seule.
	 */
	function htsfree_html_to_text( $html ) {
		$html = preg_replace(
			'#<(?:/?(?:address|article|aside|blockquote|dd|details|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|summary|table|tbody|td|tfoot|th|thead|tr|ul)\b[^>]*|br\s*/?)>#i',
			' $0',
			(string) $html
		);
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $html ) ) );
	}
}

if ( ! function_exists( 'htsfree_get_stopwords' ) ) {
	/**
	 * Mots vides par langue. Vide = toutes langues fusionnées.
	 *
	 * @param  string $lang Code 2 lettres (fr, en, de, es, it, pt, nl).
	 * @return array
	 */
	function htsfree_get_stopwords( $lang = '' ) {
		$all = array(
			'fr' => array( 'le', 'la', 'les', 'de', 'du', 'des', 'un', 'une', 'et', 'en', 'à', 'au', 'aux', 'pour', 'par', 'sur', 'dans', 'avec', 'que', 'qui', 'ce', 'cette', 'ces', 'son', 'sa', 'ses', 'mon', 'ma', 'mes', 'nous', 'vous', 'ils', 'elles', 'on', 'est', 'sont', 'être', 'avoir', 'comment', 'pourquoi', 'quel', 'quelle', 'quels', 'quelles', 'tout', 'tous', 'très', 'ne', 'pas', 'ni', 'dont', 'où', 'ou', 'se' ),
			'en' => array( 'the', 'a', 'an', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for', 'of', 'with', 'by', 'from', 'is', 'are', 'was', 'were', 'be', 'been', 'being', 'have', 'has', 'had', 'do', 'does', 'did', 'will', 'would', 'could', 'should', 'may', 'might', 'can', 'this', 'that', 'these', 'those', 'it', 'its', 'how', 'what', 'why', 'which', 'who', 'you', 'my', 'your', 'we', 'our', 'if', 'no', 'not' ),
			'de' => array( 'der', 'die', 'das', 'ein', 'eine', 'einer', 'eines', 'und', 'oder', 'aber', 'in', 'im', 'an', 'am', 'auf', 'für', 'von', 'zu', 'mit', 'bei', 'nach', 'über', 'unter', 'vor', 'aus', 'um', 'als', 'wie', 'wenn', 'dass', 'den', 'dem', 'des', 'sich', 'ist', 'sind', 'war', 'hat', 'wird', 'kann', 'muss', 'soll', 'auch', 'nicht', 'noch', 'nur', 'sehr', 'schon' ),
			'es' => array( 'el', 'la', 'los', 'las', 'un', 'una', 'unos', 'unas', 'y', 'o', 'de', 'del', 'en', 'a', 'al', 'por', 'para', 'con', 'sin', 'que', 'como', 'más', 'pero', 'su', 'sus', 'se', 'es', 'son', 'está', 'ha', 'hay', 'fue', 'ser', 'estar', 'este', 'esta', 'estos', 'estas', 'ese', 'esa', 'todo', 'no', 'muy', 'también', 'ya' ),
			'it' => array( 'il', 'lo', 'la', 'i', 'gli', 'le', 'un', 'una', 'uno', 'e', 'o', 'di', 'del', 'della', 'dei', 'delle', 'in', 'a', 'al', 'alla', 'per', 'con', 'su', 'da', 'che', 'come', 'non', 'più', 'ma', 'anche', 'suo', 'sua', 'suoi', 'sue', 'si', 'è', 'sono', 'ha', 'questo', 'questa', 'questi', 'queste', 'tutto', 'molto', 'già' ),
			'pt' => array( 'o', 'a', 'os', 'as', 'um', 'uma', 'uns', 'umas', 'e', 'ou', 'de', 'do', 'da', 'dos', 'das', 'em', 'no', 'na', 'nos', 'nas', 'por', 'para', 'com', 'sem', 'que', 'como', 'mais', 'mas', 'seu', 'sua', 'seus', 'suas', 'se', 'é', 'são', 'está', 'foi', 'ser', 'estar', 'este', 'esta', 'estes', 'estas', 'todo', 'não', 'muito', 'também', 'já' ),
			'nl' => array( 'de', 'het', 'een', 'en', 'of', 'van', 'in', 'op', 'aan', 'met', 'voor', 'door', 'uit', 'bij', 'om', 'als', 'maar', 'ook', 'nog', 'wel', 'niet', 'zijn', 'is', 'was', 'wordt', 'heeft', 'kan', 'moet', 'zal', 'deze', 'dit', 'die', 'dat', 'ze', 'hij', 'zij', 'we', 'je', 'uw', 'meer', 'veel', 'zeer' ),
		);

		if ( $lang && isset( $all[ $lang ] ) ) {
			return $all[ $lang ];
		}

		$merged = array();
		foreach ( $all as $words ) {
			$merged = array_merge( $merged, $words );
		}
		return array_values( array_unique( $merged ) );
	}
}

if ( ! function_exists( 'htsfree_db_quota_note_error' ) ) {
	/**
	 * Arme le disjoncteur si la dernière erreur SQL est un dépassement de
	 * quota mutualisé. Dépendance de hts_db_quota_tripped().
	 *
	 * @return bool
	 */
	function htsfree_db_quota_note_error() {
		global $wpdb;
		if ( ! isset( $wpdb ) || empty( $wpdb->last_error ) ) {
			return false;
		}
		$err = $wpdb->last_error;
		if ( stripos( $err, 'max_questions' ) !== false
			|| stripos( $err, 'max_user_connections' ) !== false
			|| stripos( $err, 'max_connections' ) !== false
			|| stripos( $err, 'Too many connections' ) !== false ) {
			set_transient( 'htsfree_db_quota_tripped', time(), 15 * MINUTE_IN_SECONDS );
			htsfree_add_log( 'db_quota: disjoncteur armé (' . substr( $err, 0, 140 ) . ')', 'error', 'cron' );
			return true;
		}
		return false;
	}
}

if ( ! function_exists( 'htsfree_db_quota_tripped' ) ) {
	/**
	 * Disjoncteur « quota base de données dépassé » (mutualisé).
	 *
	 * @return bool
	 */
	function htsfree_db_quota_tripped() {
		htsfree_db_quota_note_error();
		return (bool) get_transient( 'htsfree_db_quota_tripped' );
	}
}

if ( ! function_exists( 'htsfree_is_shared_host' ) ) {
	/**
	 * Détecte un hébergement mutualisé (DB_HOST en .mysql.db, ou forçage
	 * manuel). En mutualisé, les crons restants sont espacés (FR-50 : GSC
	 * quarter_hour → hourly). Rapatriée de class-hts-cron-hooks.php, hors
	 * arbre extrait (gap B3).
	 *
	 * @return bool
	 */
	function htsfree_is_shared_host() {
		$opt = get_option( 'hts_shared_host_mode' );
		if ( '1' === $opt || 1 === $opt || true === $opt ) {
			return true;
		}
		if ( defined( 'DB_HOST' ) && is_string( DB_HOST ) && preg_match( '/\.mysql\.db$/i', DB_HOST ) ) {
			return true;
		}
		return false;
	}
}

}
// Fin de hts_free_declare_helpers().

/* =========================================================================
 * FR-2 — GARDE ANTI-COLLISION AVEC LE PLUGIN PAYANT (gap M1).
 *
 * Le plugin payant partage les noms de classes HTS_*. WordPress charge
 * active_plugins par ordre alphabétique : « hack-the-seo/ » passe AVANT
 * « hacktheseo/ » ('-' < 't'). Aucune classe ne doit donc être déclarée ou
 * requise au niveau racine de ce fichier : tout le boot vit dans un callback
 * plugins_loaded, exécuté APRÈS l'inclusion des deux mains. À cet instant,
 * HTS__VERSION (posée à l'inclusion du main payant) est fiable quel que soit
 * l'ordre de chargement.
 * ====================================================================== */

/**
 * Le plugin payant est-il actif sur ce site ?
 *
 * @return bool
 */
function htsfree_paid_is_active() {
	return defined( 'HTS__VERSION' );
}

/**
 * v1.1.20 — Appelle une fonction de WordPress plus récente que « Requires at least » (5.9),
 * seulement si elle existe : l'API Abilities (6.9) du serveur MCP, wp_prime_option_caches() (6.4).
 *
 * Chaque appelant vérifiait déjà function_exists(). Plugin Check 2.0 signale pourtant en ERROR
 * (« wp_function_not_compatible_with_requires_wp ») tout appel direct à une telle fonction : il
 * ne lit pas la garde. Ce relais garde exactement la même protection et retire les 16 erreurs,
 * sans relever le minimum à 6.9, ce qui fermerait le plugin aux sites en WordPress 5.9 à 6.8
 * (décision d'Eric du 29/10/2026).
 *
 * @param string $fonction Nom de la fonction de WordPress.
 * @param mixed  ...$args  Ses arguments.
 * @return mixed Ce que rend la fonction, ou null si elle n'existe pas.
 */
function htsfree_wp_recent( $fonction, ...$args ) {
	if ( ! function_exists( $fonction ) ) {
		return null;
	}
	return call_user_func_array( $fonction, $args );
}

/**
 * Le plugin payant est-il seulement PRÉSENT sur le disque (actif ou non) ?
 *
 * Utilisé par uninstall.php (FR-5 / gap M2) : les clés hts_* sont partagées
 * avec le payant, et defined() ne voit pas un payant installé mais inactif.
 *
 * @return bool
 */
function htsfree_paid_is_installed() {
	return file_exists( WP_PLUGIN_DIR . '/hacktheseo/hack-the-seo-light.php' );
}

/**
 * Boot du plugin. Priorité 5 : avant les modules qui s'accrochent à init.
 */
function htsfree_boot() {
	// Les catalogues embarqués vivent dans /languages. Sans cet appel, WordPress
	// ne regarde QUE wp-content/languages/plugins/, c'est-à-dire les seuls
	// paquets de translate.wordpress.org : WP_Textdomain_Registry n'ajoute le
	// dossier du plugin à sa liste de chemins que si un chemin personnalisé y a
	// été enregistré, et c'est load_plugin_textdomain() qui l'enregistre.
	//
	// Un paquet officiel, le jour où il existera, restera prioritaire : le
	// registre teste wp-content/languages/plugins/ AVANT le chemin
	// personnalisé, et s'arrête au premier fichier trouvé. Les .mo embarqués ne
	// sont donc qu'un repli, jamais un doublon en conflit.
	//
	// Appelé avant la garde ci-dessous : la notice affichée quand la version
	// payante est active doit être traduite elle aussi.
	// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- voir ci-dessus : sans cet appel, les catalogues embarqués ne chargent pas.
	load_plugin_textdomain( 'hack-the-seo', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

	if ( htsfree_paid_is_active() ) {
		add_action( 'admin_notices', 'htsfree_notice_paid_active' );
		return;
	}

	// Ordre impératif : les helpers d'abord (les modules les appellent souvent
	// sans garde), et seulement après la garde ci-dessus (voir FR-1bis / T6.2).
	htsfree_declare_helpers();
	htsfree_load_modules();

	if ( is_admin() ) {
		add_action( 'admin_menu', 'htsfree_admin_menu' );
		add_action( 'admin_enqueue_scripts', 'htsfree_admin_assets' );
		add_filter( 'plugin_action_links_' . plugin_basename( HTSFREE_FILE ), 'htsfree_action_links' );
	}
}

/**
 * Charge les tokens du Design System sur les écrans du plugin, et nulle part
 * ailleurs (wordpress.org interdit de peser sur l'admin des autres).
 *
 * Sans cet appel, HTS_DS::css() n'est jamais exécuté et TOUS les écrans
 * s'affichent sans tokens : le Design System est la seule feuille de style du
 * plugin.
 *
 * @param string $hook Écran courant.
 */
function htsfree_admin_assets( $hook ) {
	if ( false === strpos( (string) $hook, 'hack-the-seo' ) && false === strpos( (string) $hook, 'htsfree-' ) ) {
		return;
	}
	if ( class_exists( 'HTSFree_DS' ) && method_exists( 'HTSFree_DS', 'css' ) ) {
		HTSFree_DS::css();
	}
}
/*
 * La migration de prefixe tourne AVANT les modules (qui demarrent avec
 * htsfree_boot en priorite 5, et posent leurs valeurs par defaut des leur
 * init). A init:99, ou elle vivait, elle arrivait apres : la cle neuve etait
 * deja remplie par les defauts du module, la reprise etait sautee, et
 * l'ancienne cle effacee quand meme. Mesure : un client ayant mis ses
 * categories en noindex retrouvait les defauts du plugin, sans retour possible.
 * Elle n'a besoin que de $wpdb et de l'API d'options, disponibles ici.
 */

/**
 * Reecrit les etiquettes de code court HERITEES dans le contenu deja publie.
 *
 * Les codes courts ont ete renommes en 1.0.21 pour satisfaire la regle de
 * prefixe de wordpress.org (plus de trois caracteres). Un enregistrement en
 * alias remettrait justement le nom court dans le registre : c'est ce qu'ils
 * refusent. On reecrit donc l'etiquette dans le contenu, AVANT que WordPress ne
 * traite les codes courts (do_shortcode est sur the_content en priorite 11),
 * de sorte qu'un article publie avant la mise a jour continue de rendre son fil
 * d'Ariane ou son plan de site au lieu d'afficher « [hts_breadcrumbs] » en clair
 * au visiteur.
 *
 * @param string $contenu Contenu de l'article.
 * @return string
 */
function htsfree_reecrire_codes_courts_herites( $contenu ) {
	if ( ! is_string( $contenu ) || false === strpos( $contenu, '[hts_' ) ) {
		return $contenu;
	}
	$herites = array(
		'[hts_breadcrumbs' => '[htsfree_breadcrumbs',
		'[hts_sitemap'     => '[htsfree_sitemap',
	);
	foreach ( $herites as $ancien => $neuf ) {
		// On ne reecrit que si le code court neuf est reellement enregistre :
		// module eteint, l'etiquette doit rester inerte plutot que de devenir
		// une seconde etiquette morte.
		if ( shortcode_exists( ltrim( $neuf, '[' ) ) ) {
			$contenu = str_replace( $ancien, $neuf, $contenu );
		}
	}
	return $contenu;
}
add_filter( 'the_content', 'htsfree_reecrire_codes_courts_herites', 9 );

/**
 * v1.1.18 : charge en UNE requete les reglages lus a chaque page vue.
 *
 * Ces options ne sont pas chargees d'office par WordPress (ou n'existent pas
 * encore : valeur par defaut) ; chacune coutait sa propre requete SQL, une
 * trentaine par page sans cache objet. wp_prime_option_caches() (WordPress 6.4+)
 * les met en cache d'un coup, y compris les absentes. Avant 6.4 : rien ne change.
 */
function htsfree_prime_options() {
	if ( ! function_exists( 'wp_prime_option_caches' ) ) {
		return;
	}
	htsfree_wp_recent(
		'wp_prime_option_caches',
		array(
			'htsfree_prefixe_migre', 'htsfree_title_separator', 'htsfree_social_profiles', 'htsfree_rel_prev_next',
			'htsfree_hreflang', 'htsfree_robots_global', 'htsfree_robots_defaults_init_v', 'htsfree_canonical_settings',
			'htsfree_canonical_conflicts', 'htsfree_coexistence', 'htsfree_md_enabled', 'htsfree_ai_explore',
			'htsfree_module_sitemap', 'htsfree_sitemap_user_excluded_cpts', 'htsfree_sitemap_flush_needed',
			'htsfree_permalinks_flush_needed', 'htsfree_flush_needed', 'htsfree_strip_category_base',
			'htsfree_strip_tag_base', 'htsfree_woo_strip_category_base', 'htsfree_redirects_legacy_sweep_v',
			'htsfree_schema_auto_types', 'htsfree_schema_local_business', 'htsfree_schema_local_subtype',
			'htsfree_schema_organization_advanced', 'htsfree_schema_aggregate_rating',
			'htsfree_schema_special_announcement', 'hts_shared_host_mode',
		)
	);
}
add_action( 'plugins_loaded', 'htsfree_prime_options', 0 );
add_action( 'plugins_loaded', 'htsfree_migrer_prefixe_options', 1 );
add_action( 'plugins_loaded', 'htsfree_boot', 5 );

/**
 * Notice affichée quand la version complète est active : le free s'efface,
 * le payant a priorité (pattern Yoast free/premium). Dismissible.
 */
function htsfree_notice_paid_active() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	/* Ce bandeau se répétait sur CHAQUE écran de l'administration, indéfiniment.
	 * Quand la version complète est active, la version gratuite reste au repos et
	 * n'a aucun écran à elle : le seul endroit où ce message sert à quelque chose
	 * est la liste des extensions, là où on la désactive. */
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'plugins' !== $screen->id ) {
		return;
	}
	printf(
		'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
		esc_html__( 'The full version of Hack The SEO is active, so the free version stays idle to avoid duplicate output. You can deactivate it without losing any data.', 'hack-the-seo' )
	);
}

/* -------------------------------------------------------------------------
 * FR-1bis — Chargement des modules (arbre TR-1).
 * ---------------------------------------------------------------------- */

/**
 * Charge les substrats puis les modules. Aucun require au niveau racine :
 * cette fonction n'est appelée que depuis hts_free_boot() (FR-2).
 */
/**
 * Garde d'idempotence pour tout ce qui s'imprime dans `wp_head`.
 *
 * ⚠️ POURQUOI ELLE EXISTE. Mesuré le 03/09/2026 sur 15 pages / 29 de
 * groupe-hans.fr : `wp_head()` s'exécute DEUX FOIS ( thème enfant Blocksy qui
 * rend son header prématurément ). Sans garde, le plugin réémet son bloc autant
 * de fois que le hook tourne : 2 `<title>`, 2 canonical, 2 meta description,
 * 2 jeux Open Graph, et 2 blocs JSON-LD portant le MÊME `@id` — ce qui rend le
 * balisage invalide pour Google. Vérifié avec cache-buster : ce n'est pas le
 * cache, la duplication est bien réémise.
 *
 * L'origine est le thème, mais c'est à nous de ne pas nous répéter.
 *
 * @param string $cle Identifiant du bloc appelant.
 * @return bool Vrai la PREMIÈRE fois seulement.
 */
function htsfree_head_once( $cle ) {
	static $vus = array();
	if ( isset( $vus[ $cle ] ) ) {
		return false;
	}
	$vus[ $cle ] = true;
	return true;
}

function htsfree_load_modules() {
	$includes = array(
		'includes/class-hts-language.php',
		'includes/class-hts-jsonld-extractor.php',
		// Autochargeur PSR-4 des bibliotheques MCP embarquees (vendor/wp-mcp).
		'includes/class-hts-mcp-autoloader.php',
		// Point de passage unique des liens sortants et de leur attribution.
		'includes/class-hts-attribution.php',
		// v1.1.19 : recommander le plugin (e-mail, LinkedIn, lien), envoye par l'utilisateur lui-meme.
		'includes/class-hts-recommend.php',
	);

	$modules = array(
		// Substrats.
		'modules/class-hts-compat.php',
		'modules/class-hts-content-extractor.php',
		'modules/class-hts-builder-detector.php',
		'modules/class-hts-design-system.php',
		// Les 12 modules plumbing (FR-10 → FR-21).
		'modules/class-hts-meta-tags.php',
		'modules/class-hts-schema-markup.php',
		// Detecteur d'avis tiers : fournit une note (rating_value/review_count/
		// source) que schema-markup consomme comme UNE source d'AggregateRating.
		// 100% local, ne produit aucun JSON-LD par lui-meme.
		'modules/class-hts-reviews-detector.php',
		// Detecteur QAPage : fournit une structure question/reponse que
		// schema-markup consomme comme UNE source (point d'integration unique,
		// jamais un bloc separe). 100% local, ne s'auto-injecte pas.
		'modules/class-hts-qapage-detector.php',
		'modules/class-hts-sitemap.php',
		'modules/class-hts-breadcrumbs.php',
		'modules/class-hts-robots.php',
		'modules/class-hts-canonical.php',
		'modules/class-hts-redirects.php',
		'modules/class-hts-toc.php',
		'modules/class-hts-indexnow.php',
		// Pages Markdown pour agents (/{slug}.md + negociation Accept: text/markdown
		// + Link rel=alternate). 100% local, active par defaut (hts_free_md_enabled).
		'modules/class-hts-md-pages.php',
		'modules/class-hts-llmstxt.php',
		// v1.1.15 : boutons « Explorer avec l'IA » (bloc, shortcode, insertion
		// automatique desactivee par defaut). 100% local : de simples liens.
		'modules/class-hts-ai-explore.php',
		'modules/class-hts-permalinks.php',
		'modules/class-hts-author-schema.php',
		// Edition du Meta Title / Description sur les ecrans de categorie/tag
		// (le front lit deja _hts_meta_title / _hts_meta_description). 100% local.
		'modules/class-hts-term-meta.php',
		// Carte « Premieres etapes » du tableau de bord (auto-detectee, se masque
		// une fois validee). 100% local.
		'modules/class-hts-setup-checklist.php',
		// Relance d'avis contextuelle, 100% locale (aucune requete sortante).
		'modules/class-hts-growth.php',
		'modules/class-hts-optin.php',
		// v1.1.24 : partager ses chiffres de robots IA (liens et image dessinee dans le
		// navigateur). 100 % local, aucune requete sortante.
		'modules/class-hts-share.php',
		// Visite guidee du tableau de bord (spotlight natif, aucune lib externe).
		'modules/class-hts-tour.php',
		// Widget de l'accueil de wp-admin. Le plugin n'existait que dans son
		// propre menu : sans cette carte, un administrateur qui n'ouvre pas le
		// menu ne recroise jamais le produit. 100% local, aucune promotion.
		'modules/class-hts-dashboard-widget.php',
		// Analyse locale (P2) : scoring, cannibalisation, santé, bots IA, import.
		'modules/class-hts-freshness.php',
		'modules/class-hts-seo-panel.php',
		'modules/class-hts-meta-score.php',
		// v1.1.24 : mot-cle honnete, import de la Search Console envoye par l'administrateur,
		// liste des titres et descriptions a revoir. 100 % local, aucune requete sortante.
		'modules/class-hts-search-data.php',
		// v1.1.24 : carte « Nouveautes » du tableau de bord du plugin (liste fixe, embarquee).
		'modules/class-hts-nouveautes.php',
		'modules/class-hts-on-page-score.php',
		'modules/class-hts-global-score.php',
		'modules/class-hts-cannibalization.php',
		'modules/class-hts-health-check.php',
		'modules/class-hts-impact-tracker.php',
		'modules/class-hts-migration-wizard.php',
		// Rapport hebdomadaire par e-mail.
		'modules/class-hts-weekly-report.php',
		// Composeur de retour, entierement local (aucune requete sortante).
		'modules/class-hts-feedback.php',
		// Surface MCP en LECTURE SEULE (Abilities API, WP 6.9+). Sans effet
		// sous 6.9 : la classe ne declare rien. Aucune requete sortante.
		'modules/class-hts-abilities.php',
		// Serveur MCP : rend les abilities joignables par un agent. Garde de
		// version sur l'adaptateur — voir HTSFree_MCP_Server::MIN_ADAPTER.
		'modules/class-hts-mcp-server.php',

	);

	foreach ( array_merge( $includes, $modules ) as $rel ) {
		$path = HTSFREE_PATH . $rel;
		if ( file_exists( $path ) ) {
			require_once $path;
		}
	}
	// v1.1.19 : avant la desactivation, prevenir et donner les redirections (ecran Extensions).
	if ( is_admin() && file_exists( HTSFREE_PATH . 'includes/class-hts-desactivation.php' ) ) {
		require_once HTSFREE_PATH . 'includes/class-hts-desactivation.php';
	}
	// v1.1.20 : l'extension pour l'application Claude, fabriquee a la demande (ecran Connexion IA).
	if ( is_admin() && file_exists( HTSFREE_PATH . 'includes/class-hts-claude-extension.php' ) ) {
		require_once HTSFREE_PATH . 'includes/class-hts-claude-extension.php';
	}

	htsfree_init_modules();

	do_action( 'htsfree_modules_loaded' );
}

/**
 * Instancie les modules. Le require seul ne suffit pas : chaque module
 * accroche ses hooks depuis init() (pattern repris du monolithe, qui fait de
 * même sur plugins_loaded).
 *
 * Exceptions volontaires :
 * - HTS_Canonical  : son constructeur appelle init() lui-même.
 * - HTS_Permalinks : le fichier s'auto-initialise (get_instance() + hook init
 *                    en fin de fichier) — l'instancier ici le doublerait.
 */
function htsfree_init_modules() {
	if ( class_exists( 'HTSFree_Abilities' ) ) {
		( new HTSFree_Abilities() )->init();
	}
	if ( class_exists( 'HTSFree_MCP_Server' ) ) {
		( new HTSFree_MCP_Server() )->init();
	}
	if ( class_exists( 'HTSFree_Schema_Markup' ) ) {
		( new HTSFree_Schema_Markup() )->init();
	}
	if ( class_exists( 'HTSFree_Table_Of_Contents' ) ) {
		( new HTSFree_Table_Of_Contents() )->init();
	}
	if ( class_exists( 'HTSFree_Meta_Tags' ) ) {
		( new HTSFree_Meta_Tags() )->init();
	}
	if ( class_exists( 'HTSFree_Redirects' ) ) {
		( new HTSFree_Redirects() )->init();
	}
	if ( class_exists( 'HTSFree_Robots' ) ) {
		( new HTSFree_Robots() )->init();
	}
	if ( class_exists( 'HTSFree_Breadcrumbs' ) ) {
		( new HTSFree_Breadcrumbs() )->init();
	}
	if ( class_exists( 'HTSFree_Canonical' ) ) {
		new HTSFree_Canonical();
	}
	if ( class_exists( 'HTSFree_Sitemap' ) ) {
		( new HTSFree_Sitemap() )->init();
	}
	if ( class_exists( 'HTSFree_LLMs_Txt' ) ) {
		( new HTSFree_LLMs_Txt() )->init();
	}
	if ( class_exists( 'HTSFree_AI_Explore' ) ) {
		( new HTSFree_AI_Explore() )->init();
	}
	if ( class_exists( 'HTSFree_IndexNow' ) ) {
		( new HTSFree_IndexNow() )->init();
	}
	// Pages Markdown pour agents : hooks statiques (init/template_redirect/
	// send_headers) via init_hooks(). Feature locale, active par defaut.
	if ( class_exists( 'HTSFree_MD_Pages' ) && method_exists( 'HTSFree_MD_Pages', 'init_hooks' ) ) {
		HTSFree_MD_Pages::init_hooks();
	}
	// Invalidation du cache d'extraction de contenu (save_post/delete/trash/
	// Elementor). SANS cet appel, le cache de 7 jours n'est purge par PERSONNE :
	// apres modification d'un article, la meta description, le JSON-LD et les
	// scores continueraient de decrire l'ANCIEN contenu pendant une semaine.
	if ( class_exists( 'HTSFree_Content_Extractor' ) && method_exists( 'HTSFree_Content_Extractor', 'init_hooks' ) ) {
		HTSFree_Content_Extractor::init_hooks();
	}
	if ( class_exists( 'HTSFree_Author_Schema' ) ) {
		( new HTSFree_Author_Schema() )->init();
	}

	// Admin uniquement : edition des metas de terme + checklist de demarrage.
	if ( is_admin() ) {
		if ( class_exists( 'HTSFree_Term_Meta' ) ) {
			( new HTSFree_Term_Meta() )->init();
		}
		if ( class_exists( 'HTSFree_Setup_Checklist' ) ) {
			( new HTSFree_Setup_Checklist() )->init();
		}
		if ( class_exists( 'HTSFree_Growth' ) ) {
			( new HTSFree_Growth() )->init();
		}
		if ( class_exists( 'HTSFree_Optin' ) ) {
			( new HTSFree_Optin() )->crochets();
		}
		if ( class_exists( 'HTSFree_Tour' ) ) {
			( new HTSFree_Tour() )->init();
		}
		if ( class_exists( 'HTSFree_Dashboard_Widget' ) ) {
			( new HTSFree_Dashboard_Widget() )->init();
		}
		// Bandeau de cohabitation. Ecrit depuis longtemps, accroche seulement
		// maintenant : sans cet appel, la methode n'etait jamais invoquee.
		if ( class_exists( 'HTSFree_Compat' ) && method_exists( 'HTSFree_Compat', 'crochets' ) ) {
			HTSFree_Compat::crochets();
		}
	}

	// Detecteur d'avis tiers : pas d'init() ni de hook front (il est consomme a
	// la demande par HTS_Schema_Markup dans wp_head). On accroche seulement
	// l'invalidation de son cache au cycle de vie des commentaires et des
	// post_meta d'avis, pour que les notes en cache restent fraiches.
	if ( class_exists( 'HTSFree_Reviews_Detector' ) && method_exists( 'HTSFree_Reviews_Detector', 'register_cache_hooks' ) ) {
		HTSFree_Reviews_Detector::register_cache_hooks();
	}

	// v1.1.25 : titres et descriptions repris d'une autre extension (Yoast, Rank Math,
	// SEOPress, AIOSEO) : la copie suit l'original tant qu'elle n'est pas retouchee ici.
	// Accroche a chaque requete : ces extensions enregistrent aussi par l'API REST.
	if ( class_exists( 'HTSFree_Migration_Wizard' ) && method_exists( 'HTSFree_Migration_Wizard', 'suivre_les_sources' ) ) {
		HTSFree_Migration_Wizard::suivre_les_sources();
	}

	// Détection des robots IA : doit tourner en FRONT (hook template_redirect),
	// c'est le seul module d'analyse chargé sur les pages publiques.
	if ( class_exists( 'HTSFree_Impact_Tracker' ) ) {
		( new HTSFree_Impact_Tracker() )->init();
	}

	// Modules d'analyse : jamais sur une page publique (poids inutile sur
	// mutualisé). Même découpage que le plugin complet.
	//
	// Le beacon de visite (AJAX htsfree_track_visit, enregistré ci-dessus par
	// HTS_Impact_Tracker) est un simple compteur front qui n'a besoin d'aucun
	// module d'analyse. Or il passe par admin-ajax.php où is_admin() ET
	// wp_doing_ajax() valent true : il faut donc l'exclure de TOUTE la
	// disjonction, sans quoi chaque visite publique initialise les 8 modules
	// pour rien (un simple is_admin() ne l'exclurait pas).
	$is_beacon = wp_doing_ajax()
		&& isset( $_REQUEST['action'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		&& 'htsfree_track_visit' === sanitize_key( wp_unslash( $_REQUEST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	if ( ! $is_beacon && ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) ) {
		htsfree_init_analysis_modules();
	}

	// Invalidation du cache de sitemap sur changement de contenu.
	$invalidate = function () {
		$dir = function_exists( 'htsfree_cache_dir' ) ? htsfree_cache_dir( 'sitemaps' ) : '';
		if ( '' !== $dir && is_dir( $dir ) ) {
			foreach ( (array) glob( $dir . '*.xml' ) as $file ) {
				wp_delete_file( $file );
			}
		}
	};
	add_action( 'save_post', $invalidate, 99 );
	add_action( 'delete_post', $invalidate, 99 );
	add_action( 'woocommerce_product_save', $invalidate, 99 );
}

/**
 * Modules d'analyse locale : scoring, cannibalisation, santé, import.
 * Chargés uniquement en back-office / AJAX / cron.
 */
function htsfree_init_analysis_modules() {
	$modules = array(
		'HTSFree_Freshness',
		'HTSFree_SEO_Panel',
		'HTSFree_Global_Score',
		'HTSFree_Meta_Score',
		'HTSFree_On_Page_Score',
		'HTSFree_Cannibalization',
		'HTSFree_Health_Check',
		'HTSFree_Migration_Wizard',
		'HTSFree_Weekly_Report',
	);

	foreach ( $modules as $class ) {
		if ( class_exists( $class ) && method_exists( $class, 'init' ) ) {
			( new $class() )->init();
		}
	}
	// v1.1.24 : accroches statiques (envoi du fichier, cache de la liste, carte Nouveautes).
	if ( is_admin() && class_exists( 'HTSFree_Search_Data' ) ) {
		HTSFree_Search_Data::init();
	}
	if ( is_admin() && class_exists( 'HTSFree_Nouveautes' ) ) {
		HTSFree_Nouveautes::init();
	}
}

/* -------------------------------------------------------------------------
 * FR-1bis — Menus admin : un menu racine + 8 sous-pages, chacune mappée sur
 * un partial identifié. Toute page hors de cette liste = refus en revue.
 * ---------------------------------------------------------------------- */

/**
 * Déclare le menu et ses sous-pages. Une sous-page n'est enregistrée que si
 * son partial est présent dans le build.
 */
function htsfree_admin_menu() {
	add_menu_page(
		__( 'Hack The SEO', 'hack-the-seo' ),
		__( 'Hack The SEO', 'hack-the-seo' ),
		'manage_options',
		'hack-the-seo',
		'htsfree_render_dashboard',
		'dashicons-chart-line',
		58
	);

	// Menu aligné sur le plugin Pro (mêmes libellés et même ordre) pour une
	// expérience « deux gouttes d'eau ». Les entrées Pro purement SaaS
	// (Planification, Connexion IA, Radar, Debug) sont volontairement absentes.
	// v1.0.12 : Actions et Santé ne sont PLUS des items de menu (comme le Pro, où
	// Actions = onglet Inbox du cockpit et Santé = onglet du cockpit). Actions est
	// atteint depuis le bouton du Dashboard ; Santé depuis un onglet des Réglages.
	// Les deux restent enregistrés en pages cachées (atteignables par URL).
	$subpages = array(
		'hack-the-seo'               => array( __( 'Dashboard', 'hack-the-seo' ), 'htsfree_render_dashboard' ),
		// v1.1.24 : titres et descriptions a revoir (avec ou sans donnees de la Search Console).
		'htsfree-titles'                 => array( __( 'Titles & descriptions', 'hack-the-seo' ), 'htsfree_render_titles' ),
		'htsfree-redirections'           => array( __( 'Redirects', 'hack-the-seo' ), 'htsfree_render_redirections' ),
		'htsfree-visites-ia'             => array( __( 'Analytics', 'hack-the-seo' ), 'htsfree_render_visites_ia' ),
		'htsfree-cocoons'                => array( __( 'Content groups', 'hack-the-seo' ), 'htsfree_render_cocoons' ),
		'htsfree-cannibalization'        => array( __( 'Competing pages', 'hack-the-seo' ), 'htsfree_render_cannibalization' ),
		// Connexion IA : meme place que dans le Pro, juste avant les Reglages.
		'htsfree-mcp'                    => array( __( 'AI connection', 'hack-the-seo' ), 'htsfree_render_mcp' ),
		'htsfree-seo-settings'           => array( __( 'Settings', 'hack-the-seo' ), 'htsfree_render_seo_settings' ),
		// v1.1.25 (demande d'Eric du 16/12) : « Plans » ne donnait pas envie de cliquer. Le menu dit
		// maintenant ce que l'on y gagne. Le lien de l'ecran Extensions garde « Plans ».
		'htsfree-upgrade'                => array( _x( 'Automate my SEO', 'admin menu entry of the plans screen', 'hack-the-seo' ), 'htsfree_render_upgrade' ),
	);

	foreach ( $subpages as $slug => $def ) {
		list( $label, $callback ) = $def;
		// SEUL le partial décide : sa présence est la condition nécessaire ET
		// suffisante. Le callback existe toujours (il est déclaré plus bas dans
		// ce fichier) — le tester en « && » rendait la garde inopérante et
		// laissait s'enregistrer une sous-page dont le partial est absent, donc
		// un écran vide. Le callback est vérifié en « ou exclusif » de sécurité :
		// un partial livré sans son callback serait un lien mort symétrique.
		if ( ! htsfree_partial_exists( $slug ) || ! function_exists( $callback ) ) {
			continue;
		}
		add_submenu_page( 'hack-the-seo', $label, $label, 'manage_options', $slug, $callback );
	}

	// Pages whitelistées SANS entrée de menu permanente (FR-1bis) :
	// - le wizard d'import (FR-33/D9), atteint depuis l'onboarding et l'écran
	//   Redirections ;
	// - l'onboarding, affiché une fois au premier lancement ;
	// - l'écran de recouvrements (FR-9), affiché quand un plugin SEO
	//   concurrent est détecté, et atteignable depuis les Réglages SEO.
	/*
	 * L'ECRAN DE RECOUVREMENTS ENTRE DANS LE MENU quand un autre plugin SEO est
	 * actif, et seulement dans ce cas.
	 *
	 * Il etait cache, atteignable par un lien depuis les Reglages et depuis un
	 * bandeau. Resultat : le seul endroit ou l'on choisit QUI emet QUOI, module
	 * par module, etait invisible pour qui n'avait pas croise le bon lien. Or
	 * c'est precisement l'ecran qu'on cherche quand on installe cette extension
	 * a cote de Yoast, c'est-a-dire le cas d'entree principal du produit.
	 *
	 * Sans concurrent, l'entree n'apparait pas : elle ne servirait a rien et
	 * allongerait le menu pour tout le monde.
	 */
	$hts_free_cx_visible = class_exists( 'HTSFree_Compat' )
		&& method_exists( 'HTSFree_Compat', 'has_competing_plugin' )
		&& HTSFree_Compat::has_competing_plugin();

	if ( $hts_free_cx_visible && htsfree_partial_exists( 'htsfree-coexistence' ) && function_exists( 'htsfree_render_coexistence' ) ) {
		add_submenu_page(
			'hack-the-seo',
			__( 'Overlaps', 'hack-the-seo' ),
			__( 'Overlaps', 'hack-the-seo' ),
			'manage_options',
			'htsfree-coexistence',
			'htsfree_render_coexistence'
		);
	}

	$hidden = array(
		'htsfree-migration-wizard' => 'htsfree_render_migration_wizard',
		'htsfree-onboarding'       => 'htsfree_render_onboarding',
		// v1.0.12 : retirés du menu visible (cf. Pro : Actions = onglet Inbox,
		// Santé = onglet cockpit). Atteints depuis le Dashboard / les Réglages.
		'htsfree-audit'            => 'htsfree_render_audit',
		'htsfree-health'           => 'htsfree_render_health',
	);
	// Un seul enregistrement : l'ecran de recouvrements est soit dans le menu
	// (concurrent detecte, voir plus haut), soit cache. Jamais les deux.
	if ( ! $hts_free_cx_visible ) {
		$hidden['htsfree-coexistence'] = 'htsfree_render_coexistence';
	}

	foreach ( $hidden as $slug => $callback ) {
		if ( htsfree_partial_exists( $slug ) ) {
			// v1.1.24 : '' et non null (meme ecran cache) : null declenchait « Passing null » en PHP 8.1+ sous WordPress 6.9.
			$hts_hook = add_submenu_page( '', __( 'Hack The SEO', 'hack-the-seo' ), '', 'manage_options', $slug, $callback );
			// v1.1.18 : une page sans parent n'a pas de titre pour WordPress (onglet vide, et
			// « strip_tags(): Passing null » en PHP 8.1+ dans admin-header.php). On le pose.
			if ( $hts_hook ) {
				add_action( 'load-' . $hts_hook, 'htsfree_titre_page_cachee' );
			}
		}
	}
}

/**
 * v1.1.18 : titre d'une page d'administration cachee (voir htsfree_admin_menu()).
 *
 * @return void
 */
function htsfree_titre_page_cachee() {
	global $title;
	if ( empty( $title ) ) {
		$title = __( 'Hack The SEO', 'hack-the-seo' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- c'est precisement la variable que lit get_admin_page_title().
	}
}

/**
 * L'écran de premier lancement est-il encore à proposer ?
 */
function htsfree_bienvenue_a_proposer() {
	return (bool) get_option( 'htsfree_needs_onboarding' )
		&& ! get_option( 'htsfree_onboarding_completed' )
		&& htsfree_partial_exists( 'htsfree-onboarding' );
}

/**
 * Ferme le bandeau de bienvenue, définitivement.
 */
function htsfree_bienvenue_fermer() {
	if ( ! is_admin() || wp_doing_ajax() || ! isset( $_GET['htsfree_bienvenue'] ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	check_admin_referer( 'htsfree_bienvenue' );
	delete_option( 'htsfree_needs_onboarding' );
	wp_safe_redirect( remove_query_arg( array( 'htsfree_bienvenue', '_wpnonce' ) ) );
	exit;
}
add_action( 'admin_init', 'htsfree_bienvenue_fermer' );

/**
 * Bandeau de bienvenue après l'activation, À LA PLACE d'une redirection.
 *
 * POURQUOI PLUS DE REDIRECTION. Détourner l'administrateur vers un écran du
 * plugin est le motif de refus type de l'équipe de revue de wordpress.org. Et
 * le détournement était accroché à `admin_init`, pas à l'écran des extensions :
 * une activation en WP-CLI suivie d'un clic sur Articles envoyait l'utilisateur
 * ailleurs que là où il allait. Le bandeau donne le même accès guidé sans
 * jamais prendre la main.
 *
 * POURQUOI SEULEMENT DEUX ENDROITS. La revue de la 1.0.15 avait déjà demandé
 * que les bandeaux du plugin ne débordent pas sur les écrans des autres. Il
 * sort donc sur les écrans Hack The SEO et sur la liste des extensions, qui
 * est précisément la page où l'on se trouve juste après avoir activé.
 *
 * POURQUOI IL SE TAIT DEVANT LA CARTE. Sur le tableau de bord du plugin, la
 * carte « First steps » (HTSFree_Setup_Checklist) propose exactement la même
 * action, « Start setup », vers exactement la même page. Les deux empilés,
 * bandeau au-dessus et carte juste en dessous, se lisaient comme deux parcours
 * différents pour la même installation. La carte gagne : elle est dans le
 * contenu, à sa place, et elle sait d'elle-même quand se taire. Le bandeau
 * garde tout son sens PARTOUT AILLEURS, et d'abord sur la liste des
 * extensions, où personne n'a encore ouvert le menu du plugin.
 *
 * La garde est volontairement large : si la méthode n'est pas livrée par ce
 * build, la condition est fausse et le bandeau se comporte comme avant. Un
 * bandeau en trop est un défaut d'apparence, un premier lancement invisible
 * serait un défaut de fond.
 */
function htsfree_bandeau_bienvenue() {
	if ( ! current_user_can( 'manage_options' ) || ! htsfree_bienvenue_a_proposer() ) {
		return;
	}
	$hts_ecran = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	$hts_id    = $hts_ecran ? (string) $hts_ecran->id : '';
	$hts_ici   = ( false !== strpos( $hts_id, 'hack-the-seo' ) )
		|| ( false !== strpos( $hts_id, '_page_htsfree-' ) )
		|| ( 'plugins' === $hts_id );
	if ( ! $hts_ici ) {
		return;
	}

	/*
	 * UN SEUL APPEL À L'ACTION VISIBLE À LA FOIS, ET LE TABLEAU DE BORD
	 * APPARTIENT À LA CARTE.
	 *
	 * Premier étage : est_visible() dit « la carte parle ». Le bandeau se tait
	 * pour ne pas doubler l'invitation.
	 *
	 * Second étage : elle rend false. Cela NE VEUT PAS DIRE « à moi de
	 * parler ». Sur le tableau de bord, la carte se tait aussi quand
	 * l'utilisateur vient de cliquer « Dismiss », dont l'infobulle dit « Hide
	 * this checklist ». Sans cet étage, masquer la carte FAISAIT APPARAÎTRE le
	 * bandeau à sa place, en haut de la même page, avec le même bouton « Start
	 * setup » : on rendait à l'utilisateur, plus haut et en plus voyant,
	 * exactement ce qu'il venait de refuser.
	 *
	 * Le bandeau garde tout son rôle PARTOUT AILLEURS — liste des extensions
	 * d'abord, puis les autres écrans du plugin — là où aucune carte ne le
	 * relève, et il y garde son propre « No thanks ».
	 *
	 * Le tout est enfermé dans la garde de méthode : sur un build qui ne livre
	 * pas est_visible(), aucun des deux étages ne s'applique et le bandeau se
	 * comporte exactement comme avant. L'identifiant d'écran est celui du
	 * add_menu_page() de ce fichier (slug « hack-the-seo »).
	 */
	if ( class_exists( 'HTSFree_Setup_Checklist' )
		&& method_exists( 'HTSFree_Setup_Checklist', 'est_visible' ) ) {
		if ( HTSFree_Setup_Checklist::est_visible() ) {
			return;
		}
		if ( 'toplevel_page_hack-the-seo' === $hts_id ) {
			return;
		}
	}

	$hts_aller  = admin_url( 'admin.php?page=htsfree-onboarding' );
	$hts_fermer = wp_nonce_url(
		add_query_arg( 'htsfree_bienvenue', 'fermer' ),
		'htsfree_bienvenue'
	);
	?>
	<div class="notice notice-info">
		<p>
			<strong><?php esc_html_e( 'Hack The SEO is active.', 'hack-the-seo' ); ?></strong>
			<?php esc_html_e( 'A short setup walks through making your site indexable, importing from your previous SEO plugin and filling in your details. It takes about two minutes.', 'hack-the-seo' ); ?>
		</p>
		<p>
			<a href="<?php echo esc_url( $hts_aller ); ?>" class="button button-primary"><?php esc_html_e( 'Start setup', 'hack-the-seo' ); ?></a>
			<a href="<?php echo esc_url( $hts_fermer ); ?>" class="button"><?php esc_html_e( 'No thanks', 'hack-the-seo' ); ?></a>
		</p>
	</div>
	<?php
}
add_action( 'admin_notices', 'htsfree_bandeau_bienvenue' );

/**
 * Traite les écritures de l'assistant de premier lancement.
 *
 * ⚠️ POURQUOI ICI, ET PAS DANS LE PARTIAL. admin/partials/onboarding.php est le
 * callback de add_submenu_page : il tourne dans do_action( $page_hook ), à
 * wp-admin/admin.php:264, donc APRÈS le require de admin-header.php (ligne
 * 244). Mesuré sur cette installation : </head> est déjà sorti à l'octet
 * 52 852 et <div id="wpbody-content"> à l'octet 85 313 avant que le callback
 * ne démarre, avec output_buffering=4096. Un wp_safe_redirect() y est donc
 * ignoré et le exit() tronque la page : écran BLANC après enregistrement, et
 * un F5 rejoue le POST. Sur admin_init, rien n'est encore émis. Même motif que
 * HTS_Setup_Checklist::maybe_handle_action() (modules/class-hts-setup-checklist.php:41).
 *
 * Écrit : hts_onboarding_done, blog_public (masqué -> visible UNIQUEMENT),
 * permalink_structure, hts_home_title, hts_home_description,
 * hts_social_profiles. Aucune option nouvelle : toutes sont déjà écrites par
 * admin/partials/seo-settings.php ou par le cœur.
 */
function htsfree_onboarding_handle() {
	if ( ! is_admin() || wp_doing_ajax() ) {
		return;
	}
	// Garde de page : ce traitement n'existe que sur l'écran de l'assistant.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simple aiguillage ; le nonce est vérifié ci-dessous, avant la moindre écriture.
	$hts_onb_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'htsfree-onboarding' !== $hts_onb_page ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	/* ── Sortie de l'assistant : un clic, en bas de page, et on ne redemande
	 * plus jamais. Le lien était en haut à droite du bandeau et se lisait comme
	 * une action à accomplir ; il est désormais après le contenu. ── */
	if ( isset( $_GET['hts_onb_done'] ) ) {
		check_admin_referer( 'htsfree_onboarding_done' );
		update_option( 'htsfree_onboarding_completed', time(), false );
		// L'assistant est fait : le bandeau de bienvenue n'a plus lieu d'etre.
		delete_option( 'htsfree_needs_onboarding' );
		wp_safe_redirect( admin_url( 'admin.php?page=hack-the-seo' ) );
		exit;
	}

	if ( ! isset( $_POST['htsfree_onb_save'] ) ) {
		return;
	}
	check_admin_referer( 'htsfree_onb_save' );

	$hts_onb_applied = array();

	/* ── Visibilité moteurs. STRICTEMENT unidirectionnel : masqué -> visible.
	 * L'ancienne version ne comparait que la valeur postée à la valeur en base
	 * et acceptait donc un 0. Deux onglets ouverts, le site repassé en visible
	 * ailleurs, puis « Save and continue » sans rien toucher : le site était
	 * redésindexé en silence. L'état réel est désormais re-testé au moment du
	 * POST, et seul le sens qui OUVRE est accepté. ── */
	if ( isset( $_POST['hts_onb_blog_public'] ) && '0' === (string) get_option( 'blog_public', '1' ) ) {
		if ( '1' === sanitize_key( wp_unslash( $_POST['hts_onb_blog_public'] ) ) ) {
			update_option( 'blog_public', '1' );
			$hts_onb_applied['blog_public'] = true;
		}
	}

	/* ── Permaliens. Proposé seulement quand aucune URL lisible n'existe : il
	 * n'y a rien à casser. Le flush est DUR — flush_rules( false ) ne
	 * régénère que l'option rewrite_rules et n'écrit JAMAIS le bloc
	 * « # BEGIN WordPress » du .htaccess, ce qui mettait tout le site en 404
	 * sous Apache jusqu'à un passage manuel par Réglages > Permaliens. ── */
	if ( ! empty( $_POST['hts_onb_permalinks'] ) && '' === (string) get_option( 'permalink_structure', '' ) ) {
		global $wp_rewrite;
		if ( isset( $wp_rewrite ) && is_object( $wp_rewrite ) && htsfree_can_write_htaccess() ) {
			$wp_rewrite->set_permalink_structure( '/%postname%/' );
			$wp_rewrite->flush_rules( true );
			if ( class_exists( 'HTSFree_Permalinks' ) && method_exists( 'HTSFree_Permalinks', 'schedule_flush' ) ) {
				HTSFree_Permalinks::schedule_flush();
			}
			// Vérifié APRÈS écriture : le récap ne parle que du réel.
			if ( '' !== (string) get_option( 'permalink_structure', '' ) ) {
				$hts_onb_applied['permalinks'] = true;
			}
		}
	}

	/* ── Page d'accueil. Le SEUL réglage présent sur tous les sites : un
	 * WordPress neuf a déjà blog_public à 1 et de jolis permaliens, si bien
	 * que les deux blocs précédents n'y existent pas. Mêmes options et mêmes
	 * assainisseurs que admin/partials/seo-settings.php:242-243. ── */
	if ( isset( $_POST['htsfree_home_title'] ) || isset( $_POST['htsfree_home_description'] ) ) {
		$hts_onb_title = isset( $_POST['htsfree_home_title'] ) ? sanitize_text_field( wp_unslash( $_POST['htsfree_home_title'] ) ) : '';
		$hts_onb_desc  = isset( $_POST['htsfree_home_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['htsfree_home_description'] ) ) : '';

		// Même règle que pour les profils sociaux, et pour deux raisons.
		// 1. Un champ vide n'efface rien : un onglet resté ouvert ne doit pas
		//    écraser ce qu'un autre écran a enregistré entre-temps.
		// 2. Surtout : on n'écrit QUE ce qui diffère de la valeur en base. Sans
		//    ça, la simple présence du champ créerait l'option, et le wizard
		//    d'import ne reprendrait plus jamais le titre d'accueil du
		//    concurrent — il ne le migre que si l'option est encore vide.
		$hts_onb_title_old = (string) get_option( 'htsfree_home_title', '' );
		$hts_onb_desc_old  = (string) get_option( 'htsfree_home_description', '' );
		$hts_onb_home_hit  = false;
		if ( '' !== $hts_onb_title && $hts_onb_title !== $hts_onb_title_old ) {
			update_option( 'htsfree_home_title', $hts_onb_title );
			$hts_onb_home_hit = true;
		}
		if ( '' !== $hts_onb_desc && $hts_onb_desc !== $hts_onb_desc_old ) {
			update_option( 'htsfree_home_description', $hts_onb_desc );
			$hts_onb_home_hit = true;
		}
		// Le récapitulatif ne se déclenche que sur un changement RÉEL : afficher
		// « enregistré » alors que rien n'a bougé est un récap qui ment.
		if ( $hts_onb_home_hit ) {
			$hts_onb_applied['home'] = true;
		}
	}

	/* ── Profils sociaux. esc_url_raw, JAMAIS sanitize_text_field, qui
	 * supprimerait les séquences %XX d'une URL. Un champ VIDE n'écrase rien :
	 * un onglet resté ouvert sur cette étape ne peut plus effacer ce que le
	 * wizard d'import a écrit entre-temps, et on n'enregistre plus 8 chaînes
	 * vides sur un site qui n'a aucun profil. ── */
	$hts_onb_social_cur = (array) get_option( 'htsfree_social_profiles', array() );
	$hts_onb_social_new = $hts_onb_social_cur;
	foreach ( array( 'facebook', 'twitter', 'linkedin', 'youtube', 'instagram', 'tiktok', 'pinterest', 'github' ) as $hts_onb_sp ) {
		if ( ! isset( $_POST[ 'social_' . $hts_onb_sp ] ) ) {
			continue;
		}
		$hts_onb_url = esc_url_raw( wp_unslash( $_POST[ 'social_' . $hts_onb_sp ] ) );
		if ( '' === $hts_onb_url ) {
			continue;
		}
		$hts_onb_social_new[ $hts_onb_sp ] = $hts_onb_url;
	}
	if ( $hts_onb_social_new !== $hts_onb_social_cur ) {
		update_option( 'htsfree_social_profiles', $hts_onb_social_new );
		$hts_onb_applied['social'] = true;
	}

	// v1.1.19 : les deux cases de fin de formulaire. Une case COCHEE allume ; une
	// case decochee ne touche a rien (elle n'eteint pas un reglage fait ailleurs).
	if ( ! empty( $_POST['htsfree_onb_report'] ) && class_exists( 'HTSFree_Weekly_Report' ) && ! HTSFree_Weekly_Report::admin_abonne() ) {
		update_option( 'htsfree_wr_enabled', '1' );
		$hts_onb_applied['report'] = true;
	}
	if ( ! empty( $_POST['htsfree_onb_ai_buttons'] ) && class_exists( 'HTSFree_AI_Explore' ) && false === get_option( HTSFree_AI_Explore::OPTION ) ) {
		$hts_onb_aiexp         = HTSFree_AI_Explore::settings();
		$hts_onb_aiexp['auto'] = '1';
		update_option( HTSFree_AI_Explore::OPTION, $hts_onb_aiexp );
		$hts_onb_applied['ai_buttons'] = true;
	}
	// Troisieme case : les conseils GEO par e-mail. Un seul chemin d'inscription,
	// celui de l'encart du guide (consentement enregistre, double confirmation Klaviyo).
	if ( ! empty( $_POST['htsfree_onb_conseils'] ) && class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'inscrire_depuis_assistant' ) ) {
		$hts_onb_applied['conseils'] = HTSFree_Optin::inscrire_depuis_assistant( (string) wp_get_current_user()->user_email ) ? 'ok' : 'erreur';
	}

	// Récapitulatif stocké hors URL : il ne peut pas être forgé à la main.
	set_transient( 'htsfree_onb_applied_' . get_current_user_id(), $hts_onb_applied, 15 * MINUTE_IN_SECONDS );

	// L'accueil est acté ici, pas au rendu de l'étape finale : un rendu GET
	// n'est protégé par aucun nonce, et c'est le seul point d'écriture qui
	// était resté dans le partial après le passage du traitement sur
	// admin_init. Une fois posé, ce drapeau bascule la carte du tableau de
	// bord en mode « et ensuite » : l'utilisateur qui ferme l'onglet après
	// avoir enregistré ne se voit pas reproposer l'assistant.
	if ( ! get_option( 'htsfree_onboarding_completed' ) ) {
		update_option( 'htsfree_onboarding_completed', time(), false );
	}

	// Retour sur la MÊME page, ancré sur le récapitulatif. L'assistant n'a plus
	// d'étapes : renvoyer vers un numéro (hts_step=2 ou 3 selon qu'un plugin
	// concurrent était détecté) était précisément la troisième numérotation qui
	// rendait le parcours illisible. Le fragment n'est pas transmis au serveur :
	// c'est la présence du transient de récapitulatif qui fait rendre le bloc.
	wp_safe_redirect(
		add_query_arg( array( 'page' => 'htsfree-onboarding' ), admin_url( 'admin.php' ) ) . '#hts-onb-recap'
	);
	exit;
}
add_action( 'admin_init', 'htsfree_onboarding_handle' );

/**
 * Un flush DUR des règles de réécriture pourra-t-il aboutir ?
 *
 * flush_rules( true ) réécrit le bloc « # BEGIN WordPress » du .htaccess. Sous
 * Apache, si le fichier n'est pas inscriptible, l'écriture échoue EN SILENCE.
 * Sur nginx/IIS, got_mod_rewrite() est faux et il n'y a pas de .htaccess à
 * écrire : rien à vérifier, on répond vrai.
 *
 * @return bool
 */
function htsfree_can_write_htaccess() {
	foreach ( array( 'wp-admin/includes/misc.php', 'wp-admin/includes/file.php' ) as $hts_onb_inc ) {
		if ( file_exists( ABSPATH . $hts_onb_inc ) ) {
			require_once ABSPATH . $hts_onb_inc;
		}
	}
	if ( ! function_exists( 'got_mod_rewrite' ) || ! got_mod_rewrite() || ! function_exists( 'get_home_path' ) ) {
		return true;
	}
	$hts_onb_htaccess = get_home_path() . '.htaccess';
	return file_exists( $hts_onb_htaccess ) ? wp_is_writable( $hts_onb_htaccess ) : wp_is_writable( get_home_path() );
}

/**
 * Un partial d'écran est-il présent dans le build ?
 *
 * @param  string $slug Slug de la page.
 * @return bool
 */
function htsfree_partial_exists( $slug ) {
	$map = array(
		'hack-the-seo'         => 'dashboard.php',
		'htsfree-seo-settings'     => 'seo-settings.php',
		'htsfree-cannibalization'  => 'cannibalization.php',
		'htsfree-cocoons'          => 'cocoons.php',
		'htsfree-health'           => 'health.php',
		'htsfree-audit'            => 'audit.php',
		'htsfree-redirections'     => 'redirections.php',
		'htsfree-visites-ia'       => 'visites-ia.php',
		'htsfree-upgrade'          => 'upgrade.php',
		'htsfree-migration-wizard' => 'migration-wizard.php',
		'htsfree-onboarding'       => 'onboarding.php',
		'htsfree-coexistence'      => 'coexistence.php',
		'htsfree-mcp'              => 'mcp.php',
		'htsfree-titles'           => 'titles.php',
	);
	if ( ! isset( $map[ $slug ] ) ) {
		return false;
	}
	return file_exists( HTSFREE_PATH . 'admin/partials/' . $map[ $slug ] );
}

/**
 * Rend un partial d'écran, ou un message neutre s'il n'est pas encore livré.
 *
 * @param string $file Nom du fichier dans admin/partials/.
 */
function htsfree_render_partial( $file ) {
	// Helpers partagés (catalogue d'icônes IA, sparkline, logo Google) —
	// disponibles pour TOUS les partials d'écran.
	$helpers = HTSFREE_PATH . 'admin/partials/_helpers.php';
	if ( file_exists( $helpers ) ) {
		require_once $helpers;
	}
	$path = HTSFREE_PATH . 'admin/partials/' . $file;
	if ( file_exists( $path ) ) {
		require $path;
		return;
	}
	echo '<div class="wrap"><p>' . esc_html__( 'This screen is not available.', 'hack-the-seo' ) . '</p></div>';
}

function htsfree_render_titles() {
	htsfree_render_partial( 'titles.php' );
}
function htsfree_render_dashboard() {
	htsfree_render_partial( 'dashboard.php' );
}
function htsfree_render_seo_settings() {
	htsfree_render_partial( 'seo-settings.php' );
}
function htsfree_render_cannibalization() {
	htsfree_render_partial( 'cannibalization.php' );
}
function htsfree_render_cocoons() {
	htsfree_render_partial( 'cocoons.php' );
}
function htsfree_render_mcp() {
	htsfree_render_partial( 'mcp.php' );
}
function htsfree_render_health() {
	htsfree_render_partial( 'health.php' );
}
function htsfree_render_audit() {
	htsfree_render_partial( 'audit.php' );
}
function htsfree_render_redirections() {
	htsfree_render_partial( 'redirections.php' );
}
function htsfree_render_visites_ia() {
	htsfree_render_partial( 'visites-ia.php' );
}
function htsfree_render_migration_wizard() {
	htsfree_render_partial( 'migration-wizard.php' );
}
function htsfree_render_onboarding() {
	htsfree_render_partial( 'onboarding.php' );
}
function htsfree_render_coexistence() {
	htsfree_render_partial( 'coexistence.php' );
}
function htsfree_render_upgrade() {
	htsfree_render_partial( 'upgrade.php' );
}

/**
 * Liens d'action sur la page Plugins (gap m5 : ceux du payant sont morts en
 * free). Le lien « Passer à Pro » est confiné à cette ligne = conforme à la
 * guideline 11 de wordpress.org.
 *
 * @param  array $links Liens existants.
 * @return array
 */
function htsfree_action_links( $links ) {
	$own = array(
		'<a href="' . esc_url( admin_url( 'admin.php?page=htsfree-seo-settings' ) ) . '">' . esc_html__( 'Settings', 'hack-the-seo' ) . '</a>',
	);
	/*
	 * Le lien « Go Pro » passe par le point de passage unique. S'il manque, on
	 * n'ajoute PAS le lien : une URL sortante ecrite en dur ici echapperait a
	 * l'attribution et rendrait la mesure fausse sans que rien ne le signale.
	 */
	if ( class_exists( 'HTSFree_Attribution' ) ) {
		/*
		 * DESTINATION CORRIGEE. Cette URL pointait sur /upgrade, qui repond 404
		 * depuis toujours : le lien le plus vu du plugin — celui que WordPress
		 * affiche sur l'ecran Extensions, sans qu'on ait a ouvrir notre menu —
		 * envoyait 100 % de ses clics dans le vide. /pricing/ repond 200.
		 * Le slash final evite une redirection inutile a chaque clic.
		 */
		$own[] = '<a href="' . esc_url( HTSFree_Attribution::sortant(
			'https://hacktheseo.com/pricing/', 'plugin_row', 'action_link'
		) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Plans', 'hack-the-seo' ) . '</a>';
	}
	return array_merge( $own, $links );
}

/* -------------------------------------------------------------------------
 * FR-1bis — Cycle de vie (gap m8). Les hooks d'activation ne rejouent PAS à
 * la mise à jour : le flush et les migrations sont versionnés séparément.
 * ---------------------------------------------------------------------- */

/**
 * Activation. Ne fait rien si le payant est actif (garde FR-2) : ni dbDelta,
 * ni crons, pour ne pas dupliquer les siens.
 */
function htsfree_activate( $network_wide = false ) {
	if ( htsfree_paid_is_active() ) {
		return;
	}
	// v1.1.18 : activation pour tout un reseau = chaque site recoit ses reglages et ses
	// tables (auparavant, seul le site principal).
	if ( $network_wide && is_multisite() ) {
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $hts_blog ) {
			switch_to_blog( (int) $hts_blog );
			htsfree_activate_site();
			restore_current_blog();
		}
		return;
	}
	htsfree_activate_site();
}

/**
 * v1.1.18 : activation sur le site courant.
 *
 * @return void
 */
function htsfree_activate_site() {
	// v1.1.18 : la migration de prefixe passe AVANT la pose des defauts. Sinon une
	// reinstallation depuis une version 1.0.22 ou anterieure posait les defauts, puis la
	// migration sautait les cles deja presentes et supprimait les anciennes : description
	// d'accueil perdue, modules eteints, bienvenue reproposee.
	if ( function_exists( 'htsfree_migrer_prefixe_options' ) ) {
		htsfree_migrer_prefixe_options();
	}
	// autoload activé : hts_free_version est relu à CHAQUE requête front (init 99,
	// hts_free_maybe_upgrade). Non autoloadé, il coûterait 1 SELECT wp_options par
	// page vue sur les hébergements sans object cache — même raison que le seed
	// ci-dessous. Valeur et comportement inchangés.
	update_option( 'htsfree_version', HTSFREE_VERSION, true );
	// Le flush est différé : les CPT/règles ne sont pas encore enregistrés ici.
	update_option( 'htsfree_flush_needed', 1, false );

	/*
	 * DATE D'INSTALLATION. Le plugin ne savait pas depuis quand il tournait, ce
	 * qui rendait littéralement inécrivable toute règle de la forme « et au
	 * moins N jours après l'installation » — condition dont dépend la demande
	 * d'avis (voir HTSFree_Growth::T_MIN_DAYS).
	 *
	 * add_option et JAMAIS update_option : une désactivation/réactivation de
	 * dépannage est un geste courant, et elle ne doit pas remettre le compteur
	 * à zéro. Non autoloadé : lu seulement en administration.
	 */
	add_option( 'htsfree_installed_at', time(), '', false );

	// Défauts des réglages lus sur le chemin front. Sans ce seed, chaque option
	// absente et non-autoloadée coûte 1 SELECT wp_options par page vue sur les
	// hébergements sans object cache (cible mutualisée du gratuit). add_option
	// n'écrase JAMAIS une valeur existante → réactivation idempotente, choix de
	// l'utilisateur préservés. autoload activé : ces clés tiennent dans la
	// requête alloptions unique du boot. Chaque défaut est IDENTIQUE au défaut de
	// lecture du module correspondant — ne rien activer/désactiver au passage
	// (breadcrumbs et toc sont bien OFF par défaut).
	$hts_free_seed_defaults = array(
		'htsfree_module_meta_tags'      => '1',
		'htsfree_module_schema'         => '1',
		'htsfree_module_breadcrumbs'    => '0',
		'htsfree_module_robots'         => '1',
		'htsfree_module_canonical'      => '1',
		'htsfree_module_toc'            => '0',
		'htsfree_module_redirects'      => '1',
		'htsfree_module_impact_tracker' => '1',
		'htsfree_visits_tracking'       => '1',
		'htsfree_llmstxt_enabled'       => '1',
		'htsfree_indexnow_enabled'      => '0',
		'htsfree_llmstxt_mode'               => 'auto',
		'htsfree_home_description'           => '',
	);
	foreach ( $hts_free_seed_defaults as $hts_free_k => $hts_free_v ) {
		add_option( $hts_free_k, $hts_free_v, '', true );
	}

	// Tables de l'impact tracker (visites IA + crawls) dès l'activation. Le hook
	// d'activation tourne AUSSI en WP-CLI / hébergeur managé, où admin_init peut
	// ne jamais survenir avant le premier hit de bot IA : sans création ici, ces
	// hits partent dans un INSERT sur table absente et sont perdus en silence (la
	// visibilité IA 100 % locale est LE différenciateur du gratuit). Le self-heal
	// admin_init reste en filet. Les modules ne sont pas chargés dans ce hook
	// (plugins_loaded a déjà eu lieu) → require explicite, puis dbDelta idempotent.
	if ( ! class_exists( 'HTSFree_Impact_Tracker' ) ) {
		$hts_free_it = HTSFREE_PATH . 'modules/class-hts-impact-tracker.php';
		if ( file_exists( $hts_free_it ) ) {
			require_once $hts_free_it;
		}
	}
	if ( class_exists( 'HTSFree_Impact_Tracker' ) ) {
		( new HTSFree_Impact_Tracker() )->maybe_create_table();
	}

	// Premier lancement : proposer l'onboarding (et donc l'import depuis un autre
	// plugin SEO) une seule fois. Jamais ré-armé si l'onboarding a déjà été mené à
	// bien (hts_onboarding_done) : une désactivation/réactivation de dépannage —
	// geste courant — ne doit pas re-forcer l'écran d'accueil (parité payant).
	if ( ! get_option( 'htsfree_onboarding_completed' ) ) {
		add_option( 'htsfree_needs_onboarding', 1, '', false );
	}
}
register_activation_hook( __FILE__, 'htsfree_activate' );

/**
 * Désactivation : on retire les crons du plugin. Aucune donnée n'est
 * touchée (la suppression est le rôle d'uninstall.php, et elle est opt-in).
 *
 * Cohabitation : certains noms de crons sont PARTAGÉS avec la version
 * complète (hts_sitemap_cron, hts_redirects_cleanup,
 * hts_global_score_weekly_snapshot, hts_sitemap_first_generation). Si le
 * payant est actif, les déprogrammer ici couperait SES tâches planifiées
 * (sitemap plus rafraîchi, purge 404 stoppée, historique de score gelé).
 * Le test hts_free_paid_is_active() (defined 'HTS__VERSION') est fiable au
 * moment du hook de désactivation : les AUTRES plugins actifs — dont le
 * payant — sont déjà chargés dans la requête admin qui désactive celui-ci.
 * Seuls les crons purement free restent déprogrammés dans ce cas.
 */
function htsfree_deactivate( $network_wide = false ) {
	// v1.1.18 : desactivation pour tout un reseau = chaque site est nettoye (auparavant,
	// seul le site principal : ailleurs, les regles de reecriture restaient et /sitemap.xml
	// comme les URL .md servaient l'accueil en HTTP 200).
	if ( $network_wide && is_multisite() ) {
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $hts_blog ) {
			switch_to_blog( (int) $hts_blog );
			htsfree_deactivate_site();
			restore_current_blog();
		}
		return;
	}
	htsfree_deactivate_site();
}

/**
 * v1.1.18 : desactivation sur le site courant.
 *
 * Depuis le passage au prefixe htsfree_, aucun nom de cron n'est commun avec le
 * payant (qui garde ses hts_*) : tous les crons du gratuit sont retires.
 *
 * @return void
 */
function htsfree_deactivate_site() {
	foreach ( htsfree_cron_hooks() as $hook ) {
		$ts = wp_next_scheduled( $hook );
		while ( $ts ) {
			wp_unschedule_event( $ts, $hook );
			$ts = wp_next_scheduled( $hook );
		}
		wp_clear_scheduled_hook( $hook );
	}

	// Règles de réécriture : surtout PAS flush_rewrite_rules() ici. Le hook « init »
	// de CETTE requête a déjà empilé les règles du plugin (^sitemap\.xml, ^(.+)\.md)
	// dans $wp_rewrite ; un flush les graverait dans l'option 'rewrite_rules' alors
	// que le plugin ne sera plus chargé à la requête suivante — hts_sitemap /
	// hts_md_request ne seraient plus des query vars publiques, et /sitemap.xml
	// comme toute URL *.md serviraient la page d'accueil en HTTP 200, indéfiniment.
	// On supprime l'option : WordPress régénère les règles à la première requête
	// suivante, plugin déjà déchargé, donc sans ses règles.
	delete_option( 'rewrite_rules' );
}
register_deactivation_hook( __FILE__, 'htsfree_deactivate' );

/**
 * Liste EXHAUSTIVE des crons du plugin gratuit (FR-1bis).
 * Tout cron du payant absent de cette liste n'est pas enregistré par le free.
 * uninstall.php porte sa propre copie de cette liste.
 *
 * v1.0.0 — hors périmètre, donc absents : hts_gsc_proxy_sync (Search Console),
 * hts_mcp_prune_logs et hts_mcp_wellknown_guard (connecteur MCP),
 * hts_robots_physical_guard (robots.txt physique : le gratuit sert un
 * robots.txt virtuel et n'écrit rien sur le disque).
 *
 * @return array
 */
function htsfree_cron_hooks() {
	return array(
		'htsfree_crawls_rotate',                 // FR-28 — rotation/purge de wp_hts_crawls.
		'htsfree_redirects_cleanup',             // FR-16.
		'htsfree_sitemap_cron',                  // FR-12 — rafraîchissement du sitemap.
		'htsfree_sitemap_first_generation',      // FR-12 — génération unique après activation.
		'htsfree_global_score_weekly_snapshot',  // FR-25 — historique lu par le tableau de bord.
		'htsfree_weekly_report',                 // Rapport hebdomadaire par e-mail.
		'htsfree_llmstxt_refabriquer',           // v1.1.24 : llms.txt refabrique en arriere-plan.
	);
}

/**
 * Flush différé + migrations de version (m8). Les hooks d'activation ne
 * rejouant pas à l'update, la bascule de version est testée à chaque charge.
 */
/**
 * Renomme les cles d'option du plugin apres le passage au prefixe long.
 *
 * POURQUOI. wordpress.org exige un prefixe de plus de quatre caracteres, y
 * compris sur les donnees stockees (« The prefix "hts" is too short », revues
 * des 03/08, 05/08 et 14/08). Les 103 cles qui appartiennent au gratuit passent
 * de « hts_ » a « htsfree_ ». Une installation existante a ses reglages sous les
 * ANCIENS noms : sans cette reprise, l'utilisateur retrouverait un plugin vierge.
 *
 * CE QUI N'EST PAS TOUCHE, et pourquoi :
 *   - les post meta « _hts_* » : elles portent les donnees SEO par article et
 *     sont partagees avec la version payante ; leur scanner ne les signale pas ;
 *   - les 16 cles ECRITES par le payant et seulement lues ici (hts_api_key,
 *     hts_cocon_data, hts_module_gsc...) : les renommer casserait la detection ;
 *   - les quatre tables : leur scanner ne les compte pas, et un ALTER au
 *     chargement serait un risque sans contrepartie.
 *
 * Idempotente : n'ecrase jamais une cle neuve deja presente, et se desarme par
 * son propre verrou.
 */
/**
 * Autoload de la ligne d'options d'origine, pour le reporter a la cle renommee.
 *
 * @param string $nom Nom de l'option.
 * @return string 'yes' ou 'no', tels que les attend update_option().
 */
function htsfree_option_autoload( $nom ) {
	global $wpdb;
	$val = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $nom ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lecture unique d'une colonne que l'API d'options n'expose pas.
	/*
	 * Le vocabulaire de cette colonne a CHANGE en WordPress 6.6 : elle contenait
	 * « yes »/« no », elle contient desormais « on »/« off », plus « auto »,
	 * « auto-on » et « auto-off » quand c'est WordPress qui a tranche selon la
	 * taille. Comparer a « yes » tout court renvoyait donc « no » pour TOUTES
	 * les lignes sur un WordPress moderne : la migration desactivait l'autoload
	 * des 96 cles au lieu de le reporter, soit une requete SQL de plus par cle
	 * et par page. Mesure sur installation neuve : 46 cles rabattues a tort.
	 *
	 * On renvoie un booleen (accepte par update_option) plutot qu'une chaine, et
	 * null quand la ligne d'origine etait en « auto » : dans ce cas c'est a
	 * WordPress de trancher a nouveau pour la cle neuve, pas a nous de figer
	 * son arbitrage.
	 */
	if ( in_array( $val, array( 'yes', 'on', 'auto-on' ), true ) ) {
		return true;
	}
	if ( in_array( $val, array( 'no', 'off', 'auto-off' ), true ) ) {
		return false;
	}
	return null;
}

function htsfree_migrer_prefixe_options() {
	$hts_verrou = (string) get_option( 'htsfree_prefixe_migre', '' );
	if ( '' !== $hts_verrou ) {
		// v1.1.18 : une installation verrouillee AVANT la 1.1.18 alors que le payant etait
		// present n'a jamais rien recu : une seule passe de copie (voir plus bas).
		if ( ! ( version_compare( $hts_verrou, '1.1.18', '<' ) && function_exists( 'htsfree_paid_is_installed' ) && htsfree_paid_is_installed() ) ) {
			return;
		}
	}

	/*
	 * GARDE « version commerciale presente ». Les cles hts_* ne nous appartiennent
	 * pas en propre : la version commerciale ecrit les memes. Migrer reviendrait a
	 * DEPLACER puis EFFACER ses donnees (mesure : 16 options vivantes et 124
	 * transients sur une installation reelle). uninstall.php:40 fait deja
	 * exactement ce test avant de purger — la migration doit s'aligner.
	 *
	 * On teste la PRESENCE sur le disque, pas l'activation : le chemin de bascule
	 * normal est « desactiver le commercial, essayer le gratuit », et un plugin
	 * desactive n'apparait pas dans active_plugins.
	 *
	 * On pose quand meme le verrou : la migration n'a plus rien a faire ici, et
	 * sans cela elle serait retentee a chaque requete.
	 */
	/*
	 * v1.1.18 : payant present, on COPIE les reglages vers les cles du gratuit sans rien
	 * effacer (les cles hts_* restent a lui). Avant, rien n'etait copie, pour toujours :
	 * qui desactivait le Pro pour essayer le gratuit retrouvait les reglages par defaut
	 * (titre d'accueil, robots par archive, sitemap...), meme apres suppression du Pro.
	 */
	$hts_garder = function_exists( 'htsfree_paid_is_installed' ) && htsfree_paid_is_installed();

	/*
	 * v1.1.19 — plus de reprise SILENCIEUSE de reglages sensibles (retrait de prefixe, robots,
	 * robots.txt, noindex d'archives, canoniques, hreflang, cohabitation). Mesure avant ce
	 * correctif : un site qui servait /product-category/snap/ sous le gratuit est passe a /snap/
	 * (et l'ancienne adresse en 301) a la mise a jour, sans rien afficher, parce qu'un reglage de
	 * la version Pro etait reste en base.
	 *  - Les cles hts_* viennent de la version Pro quand elle a laisse sa marque hts_light_version.
	 *    Elles ne sont alors JAMAIS effacees (elles sont a elle, meme si elle n'est plus installee).
	 *  - Un reglage sensible de la version Pro n'est repris d'office que si la Pro etait active
	 *    juste avant (ses valeurs etaient celles servies en ligne) ET que le gratuit ne tournait pas
	 *    deja sur ce site. Sinon il est PROPOSE : liste dans un avis, repris sur clic.
	 *  - Tout ce qui est repris est trace (htsfree_reglages_repris) et affiche au client.
	 */
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lecture unique au moment de la migration ; get_option() passerait par les filtres.
	$hts_donnees_pro = null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'hts_light_version' ) );
	$hts_recent      = (array) get_option( 'recently_activated', array() );
	$hts_pro_quand   = (int) ( $hts_recent['hacktheseo/hack-the-seo-light.php'] ?? 0 );
	$hts_pro_en_ligne = $hts_pro_quand > 0 && $hts_pro_quand >= time() - 2 * DAY_IN_SECONDS;
	$hts_rejeu       = '' !== $hts_verrou;
	if ( $hts_donnees_pro ) {
		$hts_garder = true;
	}
	$hts_sensibles = htsfree_reglages_sensibles();
	$hts_reprises  = array();
	$hts_proposees = array();

	$hts_paires = array(
		'hts_activity_logs' => 'htsfree_activity_logs',
		'hts_migration_notice_dismissed' => 'htsfree_migration_notice_dismissed',
		'hts_migration_reassure_dismissed' => 'htsfree_migration_reassure_dismissed',
		'hts_admin_notices' => 'htsfree_admin_notices',
		'hts_author_meta_migrated_to' => 'htsfree_author_meta_migrated_to',
		'hts_breadcrumbs_settings' => 'htsfree_breadcrumbs_settings',
		'hts_cannibal_groups' => 'htsfree_cannibal_groups',
		'hts_cannibal_pairs' => 'htsfree_cannibal_pairs',
		'hts_canonical_conflicts' => 'htsfree_canonical_conflicts',
		'hts_canonical_dismissed' => 'htsfree_canonical_dismissed',
		'hts_canonical_dismissed_data' => 'htsfree_canonical_dismissed_data',
		'hts_canonical_last_scan' => 'htsfree_canonical_last_scan',
		'hts_canonical_settings' => 'htsfree_canonical_settings',
		'hts_canonical_total_found' => 'htsfree_canonical_total_found',
		'hts_circuit_breaker' => 'htsfree_circuit_breaker',
		'hts_coexistence' => 'htsfree_coexistence',
		'hts_coexistence_reviewed' => 'htsfree_coexistence_reviewed',
		'hts_compat_settings' => 'htsfree_compat_settings',
		'hts_excluded_post_types' => 'htsfree_excluded_post_types',
		'hts_external_redirect_plugin_last_seen' => 'htsfree_external_redirect_plugin_last_seen',
		'hts_free_flush_needed' => 'htsfree_flush_needed',
		'hts_free_impact_table_version' => 'htsfree_impact_table_version',
		'hts_free_indexnow_enabled' => 'htsfree_indexnow_enabled',
		'hts_free_indexnow_key' => 'htsfree_indexnow_key',
		'hts_free_indexnow_stats' => 'htsfree_indexnow_stats',
		'hts_free_llmstxt_enabled' => 'htsfree_llmstxt_enabled',
		'hts_free_md_enabled' => 'htsfree_md_enabled',
		'hts_free_module_breadcrumbs' => 'htsfree_module_breadcrumbs',
		'hts_free_module_canonical' => 'htsfree_module_canonical',
		'hts_free_module_impact_tracker' => 'htsfree_module_impact_tracker',
		'hts_free_module_meta_tags' => 'htsfree_module_meta_tags',
		'hts_free_module_redirects' => 'htsfree_module_redirects',
		'hts_free_module_robots' => 'htsfree_module_robots',
		'hts_free_module_schema' => 'htsfree_module_schema',
		'hts_free_module_sitemap' => 'htsfree_module_sitemap',
		'hts_free_module_toc' => 'htsfree_module_toc',
		'hts_free_needs_onboarding' => 'htsfree_needs_onboarding',
		'hts_free_review_state' => 'htsfree_review_state',
		'hts_free_setup_dismissed' => 'htsfree_setup_dismissed',
		'hts_free_version' => 'htsfree_version',
		'hts_free_visits_tracking' => 'htsfree_visits_tracking',
		'hts_global_score_history' => 'htsfree_global_score_history',
		'hts_health_config' => 'htsfree_health_config',
		'hts_health_history' => 'htsfree_health_history',
		'hts_health_results' => 'htsfree_health_results',
		'hts_home_description' => 'htsfree_home_description',
		'hts_home_title' => 'htsfree_home_title',
		'hts_hreflang' => 'htsfree_hreflang',
		'hts_llmstxt_manual_ids' => 'htsfree_llmstxt_manual_ids',
		'hts_llmstxt_mode' => 'htsfree_llmstxt_mode',
		'hts_lock_sitemap_refresh' => 'htsfree_lock_sitemap_refresh',
		'hts_migration_backup' => 'htsfree_migration_backup',
		'hts_migration_first_detected' => 'htsfree_migration_first_detected',
		'hts_migration_report' => 'htsfree_migration_report',
		'hts_migration_schema_last_result' => 'htsfree_migration_schema_last_result',
		'hts_migration_state' => 'htsfree_migration_state',
		'hts_noindex_empty_archives' => 'htsfree_noindex_empty_archives',
		'hts_og_default_image' => 'htsfree_og_default_image',
		'hts_onboarding_done' => 'htsfree_onboarding_completed',
		'hts_pending_import_offers' => 'htsfree_pending_import_offers',
		'hts_permalinks_flush_needed' => 'htsfree_permalinks_flush_needed',
		'hts_redirects_db_version' => 'htsfree_redirects_db_version',
		'hts_redirects_legacy_sweep_v' => 'htsfree_redirects_legacy_sweep_v',
		'hts_redirects_rehash_v' => 'htsfree_redirects_rehash_v',
		'hts_redirects_schema_version' => 'htsfree_redirects_schema_version',
		'hts_rel_prev_next' => 'htsfree_rel_prev_next',
		'hts_robots_defaults_init_v' => 'htsfree_robots_defaults_init_v',
		'hts_robots_global' => 'htsfree_robots_global',
		'hts_robotstxt_custom' => 'htsfree_robotstxt_custom',
		'hts_schema_aggregate_rating' => 'htsfree_schema_aggregate_rating',
		'hts_schema_auto_types' => 'htsfree_schema_auto_types',
		'hts_schema_default_shipping_rate' => 'htsfree_schema_default_shipping_rate',
		'hts_schema_local_business' => 'htsfree_schema_local_business',
		'hts_schema_local_subtype' => 'htsfree_schema_local_subtype',
		'hts_schema_organization_advanced' => 'htsfree_schema_organization_advanced',
		'hts_schema_special_announcement' => 'htsfree_schema_special_announcement',
		'hts_sitemap_cron_cursor' => 'htsfree_sitemap_cron_cursor',
		'hts_sitemap_flush_needed' => 'htsfree_sitemap_flush_needed',
		'hts_sitemap_has_videos' => 'htsfree_sitemap_has_videos',
		'hts_sitemap_rules_installed' => 'htsfree_sitemap_rules_installed',
		'hts_sitemap_settings' => 'htsfree_sitemap_settings',
		'hts_sitemap_stats' => 'htsfree_sitemap_stats',
		'hts_sitemap_user_excluded_cpts' => 'htsfree_sitemap_user_excluded_cpts',
		'hts_social_facebook' => 'htsfree_social_facebook',
		'hts_social_profiles' => 'htsfree_social_profiles',
		'hts_strip_category_base' => 'htsfree_strip_category_base',
		'hts_strip_tag_base' => 'htsfree_strip_tag_base',
		'hts_template_page_title' => 'htsfree_template_page_title',
		'hts_template_post_desc' => 'htsfree_template_post_desc',
		'hts_template_post_title' => 'htsfree_template_post_title',
		'hts_title_separator' => 'htsfree_title_separator',
		'hts_toc_depth' => 'htsfree_toc_depth',
		'hts_toc_min' => 'htsfree_toc_min',
		'hts_toc_style' => 'htsfree_toc_style',
		'hts_twitter_handle' => 'htsfree_twitter_handle',
		'hts_woo_strip_category_base' => 'htsfree_woo_strip_category_base',
		'hts_woo_strip_product_base' => 'htsfree_woo_strip_product_base',
	);

	foreach ( $hts_paires as $hts_ancien => $hts_neuf ) {
		$hts_val = get_option( $hts_ancien, null );
		if ( null === $hts_val ) {
			continue;
		}
		if ( null === get_option( $hts_neuf, null ) ) {
			// v1.1.19 : reglage sensible de la version Pro, ni en ligne ni attendu : propose seulement.
			if ( $hts_donnees_pro && in_array( $hts_neuf, $hts_sensibles, true ) && ( $hts_rejeu || ! $hts_pro_en_ligne ) ) {
				$hts_proposees[ $hts_neuf ] = $hts_val;
				continue;
			}
			// Reporter l'autoload de la ligne d'origine : le forcer a false
			// sortait du cache d'options des cles lues a chaque requete, et
			// ajoutait une requete SQL par cle et par page.
			update_option( $hts_neuf, $hts_val, htsfree_option_autoload( $hts_ancien ) );
			$hts_reprises[ $hts_neuf ] = $hts_val;
		}
		if ( ! $hts_garder ) {
			delete_option( $hts_ancien );
		}
	}

	// v1.1.19 : trace visible, lue par l'avis et l'ecran des reglages (seulement quand les reglages
	// viennent de la version Pro : la migration des anciennes cles du gratuit lui-meme n'est pas une reprise).
	if ( $hts_donnees_pro && ( $hts_reprises || $hts_proposees ) ) {
		update_option(
			'htsfree_reglages_repris',
			array(
				'date'      => current_time( 'mysql' ),
				'reprises'  => $hts_reprises,
				'proposees' => $hts_proposees,
				'vu'        => 0,
			),
			true
		);
	}

	if ( $hts_garder ) {
		// Options a prefixe variable et transients : ceux du payant, on n'y touche pas.
		update_option( 'htsfree_prefixe_migre', HTSFREE_VERSION, true );
		return;
	}

	global $wpdb;

	// Options a prefixe variable : une par extension concurrente detectee.
	$hts_var = array(
		'hts_import_offer_dismissed_'   => 'htsfree_import_offer_dismissed_',
		'hts_cohabit_notice_dismissed_' => 'htsfree_cohabit_notice_dismissed_',
	);
	foreach ( $hts_var as $hts_ap => $hts_np ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- migration unique au chargement : aucune API d'option ne sait lister par prefixe, et mettre en cache une requete qui ne tourne qu'une fois n'a pas de sens.
		$hts_noms = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $hts_ap ) . '%'
			)
		);
		foreach ( (array) $hts_noms as $hts_nom ) {
			$hts_cible = $hts_np . substr( $hts_nom, strlen( $hts_ap ) );
			$hts_v     = get_option( $hts_nom, null );
			if ( null !== $hts_v && null === get_option( $hts_cible, null ) ) {
				update_option( $hts_cible, $hts_v, false );
			}
			delete_option( $hts_nom );
		}
	}

	// Les transients a prefixe court sont ephemeres : on les purge au lieu de
	// les deplacer, ils se reconstruisent au premier besoin. Le souligne est un
	// JOKER en SQL : esc_like() est obligatoire.
	$hts_like = $wpdb->esc_like( '_transient_hts_' ) . '%';
	$hts_liket = $wpdb->esc_like( '_transient_timeout_hts_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- purge unique de transients perimes ; delete_transient() exigerait de connaitre chaque cle, qui est construite dynamiquement.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$hts_like,
			$hts_liket
		)
	);

	// v1.1.18 : autoload, ce verrou est lu a chaque requete.
	update_option( 'htsfree_prefixe_migre', HTSFREE_VERSION, true );
}

/**
 * v1.1.19 — Options dont un changement modifie les ADRESSES du site : les caches qui publient des
 * adresses (llms.txt, llms-full.txt, plan de site) sont vides quand l'une d'elles change.
 * Pas « rewrite_rules » : certaines extensions la reecrivent a chaque visite, et les caches
 * seraient alors recalcules sans arret.
 *
 * @return string[]
 */
function htsfree_options_adresses() {
	return array(
		'permalink_structure', 'category_base', 'tag_base', 'woocommerce_permalinks',
		'htsfree_strip_category_base', 'htsfree_strip_tag_base', 'htsfree_woo_strip_category_base',
		'htsfree_woo_strip_product_base',
	);
}

/**
 * v1.1.19 — Reglages SENSIBLES (cles du gratuit) : ils changent les adresses, ce que Google indexe,
 * ou qui ecrit les balises. Jamais repris en silence depuis la version Pro (voir la migration).
 *
 * @return string[]
 */
function htsfree_reglages_sensibles() {
	return array(
		'htsfree_strip_category_base', 'htsfree_strip_tag_base', 'htsfree_woo_strip_category_base',
		'htsfree_woo_strip_product_base', 'htsfree_robots_global', 'htsfree_robotstxt_custom', 'htsfree_noindex_empty_archives',
		'htsfree_canonical_settings', 'htsfree_hreflang', 'htsfree_compat_settings',
		'htsfree_coexistence', 'htsfree_coexistence_reviewed',
	);
}

/**
 * v1.1.19 — Libelle client d'un reglage repris.
 *
 * @param string $cle Cle htsfree_*.
 * @return string
 */
function htsfree_reglage_libelle( $cle ) {
	$l = array(
		'htsfree_strip_category_base'     => __( 'Remove /category/ from category URLs', 'hack-the-seo' ),
		'htsfree_strip_tag_base'          => __( 'Remove /tag/ from tag URLs', 'hack-the-seo' ),
		'htsfree_woo_strip_category_base' => __( 'Remove the base from product category URLs', 'hack-the-seo' ),
		'htsfree_woo_strip_product_base'  => __( 'Remove the base from product URLs', 'hack-the-seo' ),
		'htsfree_robots_global'           => __( 'Archive indexing (robots)', 'hack-the-seo' ),
		'htsfree_robotstxt_custom'        => __( 'Custom robots.txt file', 'hack-the-seo' ),
		'htsfree_noindex_empty_archives'  => __( 'Empty archives set to noindex', 'hack-the-seo' ),
		'htsfree_canonical_settings'      => __( 'Canonical URL settings', 'hack-the-seo' ),
		'htsfree_hreflang'                => __( 'Language tags (hreflang)', 'hack-the-seo' ),
		'htsfree_compat_settings'         => __( 'Coexistence with another SEO plugin', 'hack-the-seo' ),
		'htsfree_coexistence'             => __( 'Coexistence with another SEO plugin', 'hack-the-seo' ),
		'htsfree_coexistence_reviewed'    => __( 'Coexistence choice already reviewed', 'hack-the-seo' ),
	);
	return isset( $l[ $cle ] ) ? $l[ $cle ] : $cle;
}

/**
 * v1.1.19 — Valeur lisible.
 *
 * @param mixed $v Valeur.
 * @return string
 */
function htsfree_reglage_valeur( $v ) {
	if ( is_array( $v ) ) {
		/* translators: %d: number of values in a detailed setting. */
		return sprintf( __( 'detailed setting (%d values)', 'hack-the-seo' ), count( $v ) );
	}
	if ( '1' === (string) $v ) {
		return __( 'on', 'hack-the-seo' );
	}
	if ( '0' === (string) $v || '' === (string) $v ) {
		return __( 'off', 'hack-the-seo' );
	}
	return mb_substr( (string) $v, 0, 80 );
}

/**
 * v1.1.19 — Bloc HTML (phrase + listes + boutons) des reglages repris de la version Pro.
 *
 * @return string HTML echappe, vide s'il n'y a rien a montrer.
 */
function htsfree_reglages_repris_html() {
	$t = get_option( 'htsfree_reglages_repris', false );
	if ( ! is_array( $t ) || ( empty( $t['reprises'] ) && empty( $t['proposees'] ) ) ) {
		return '';
	}
	$sensibles = htsfree_reglages_sensibles();
	$url       = admin_url( 'admin-post.php' );
	$lien      = function ( $faire, $cle ) use ( $url ) {
		return esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'htsfree_reglages_repris', 'faire' => $faire, 'cle' => $cle ), $url ), 'htsfree_reglages_repris' ) );
	};
	$n_repris  = 0;
	$repris    = '';
	foreach ( (array) $t['reprises'] as $cle => $val ) {
		if ( ! in_array( $cle, $sensibles, true ) ) {
			++$n_repris;
			continue;
		}
		$repris .= '<li><strong>' . esc_html( htsfree_reglage_libelle( $cle ) ) . '</strong>: ' . esc_html( htsfree_reglage_valeur( $val ) ) . '</li>';
	}
	$h = '<p>' . esc_html(
		sprintf(
			/* translators: 1: date, 2: number of settings taken over. */
			__( 'On %1$s, %2$d setting(s) left by the paid Hack The SEO plugin were taken over, so that your site keeps working as before.', 'hack-the-seo' ),
			mysql2date( get_option( 'date_format' ), (string) $t['date'] ),
			count( (array) $t['reprises'] )
		)
	) . '</p>';
	if ( $repris ) {
		$h .= '<p>' . esc_html__( 'Among them, these settings change your URLs or what Google indexes:', 'hack-the-seo' ) . '</p><ul style="list-style:disc;padding-left:20px">' . $repris . '</ul>';
	}
	if ( ! empty( $t['proposees'] ) ) {
		$h .= '<p><strong>' . esc_html__( 'Not taken over, waiting for your decision:', 'hack-the-seo' ) . '</strong> ' . esc_html__( 'these settings change your URLs or what Google indexes, and the paid Hack The SEO plugin was no longer active on this site.', 'hack-the-seo' ) . '</p><ul style="list-style:disc;padding-left:20px">';
		foreach ( (array) $t['proposees'] as $cle => $val ) {
			$h .= '<li><strong>' . esc_html( htsfree_reglage_libelle( $cle ) ) . '</strong>: ' . esc_html( htsfree_reglage_valeur( $val ) )
				. ' <a class="button button-small button-primary" href="' . $lien( 'reprendre', $cle ) . '">' . esc_html__( 'Take over this setting', 'hack-the-seo' ) . '</a>'
				. ' <a class="button button-small" href="' . $lien( 'ignorer', $cle ) . '">' . esc_html__( 'Do not take it over', 'hack-the-seo' ) . '</a></li>';
		}
		$h .= '</ul>';
	}
	if ( empty( $t['vu'] ) ) {
		$h .= '<p><a class="button button-small" href="' . $lien( 'vu', '' ) . '">' . esc_html__( 'Got it, hide this message', 'hack-the-seo' ) . '</a></p>';
	}
	return $h;
}

/**
 * v1.1.19 — Avis d'administration tant que la liste n'a pas ete vue ou qu'un reglage attend.
 */
function htsfree_reglages_repris_avis() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$t = get_option( 'htsfree_reglages_repris', false );
	if ( ! is_array( $t ) || ( ! empty( $t['vu'] ) && empty( $t['proposees'] ) ) ) {
		return;
	}
	$h = htsfree_reglages_repris_html();
	if ( '' === $h ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>Hack The SEO</strong></p>' . $h . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in htsfree_reglages_repris_html().
}

/**
 * v1.1.19 — admin-post.php?action=htsfree_reglages_repris&faire=reprendre|ignorer|vu&cle=…
 */
function htsfree_reglages_repris_action() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Access denied.', 'hack-the-seo' ) );
	}
	check_admin_referer( 'htsfree_reglages_repris' );
	$t     = get_option( 'htsfree_reglages_repris', false );
	$faire = isset( $_GET['faire'] ) ? sanitize_key( wp_unslash( $_GET['faire'] ) ) : '';
	$cle   = isset( $_GET['cle'] ) ? sanitize_key( wp_unslash( $_GET['cle'] ) ) : '';
	if ( is_array( $t ) ) {
		if ( 'vu' === $faire ) {
			$t['vu'] = 1;
		} elseif ( isset( $t['proposees'][ $cle ] ) && in_array( $cle, htsfree_reglages_sensibles(), true ) ) {
			if ( 'reprendre' === $faire ) {
				update_option( $cle, $t['proposees'][ $cle ] );
				$t['reprises'][ $cle ] = $t['proposees'][ $cle ];
				if ( in_array( $cle, array( 'htsfree_strip_category_base', 'htsfree_strip_tag_base', 'htsfree_woo_strip_category_base', 'htsfree_woo_strip_product_base' ), true ) ) {
					update_option( 'htsfree_permalinks_flush_needed', '1' );
				}
				// Fiches sans /product/ : releve des collisions et controle des fiches, avec retour arriere.
				if ( 'htsfree_woo_strip_product_base' === $cle && '1' === (string) $t['proposees'][ $cle ] && class_exists( 'HTSFree_Permalinks' ) ) {
					HTSFree_Permalinks::verifier_fiches_courtes( true );
				}
				if ( function_exists( 'htsfree_add_log' ) ) {
					htsfree_add_log( 'Setting taken over from the paid Hack The SEO plugin at the site owner request: ' . $cle, 'success', 'core' );
				}
			}
			unset( $t['proposees'][ $cle ] );
		}
		update_option( 'htsfree_reglages_repris', $t, true );
	}
	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
	exit;
}

if ( is_admin() ) {
	add_action( 'admin_notices', 'htsfree_reglages_repris_avis' );
	add_action( 'admin_post_htsfree_reglages_repris', 'htsfree_reglages_repris_action' );
}

/**
 * v1.1.19 — Reparation automatique des valeurs abimees par un ancien import : planifiee une seule fois
 * (marque autoloadee, aucune requete une fois posee), depuis l'administration seulement.
 */
function htsfree_planifier_reparation_import() {
	if ( is_admin() && false === get_option( 'htsfree_import_repair_auto', false ) && ! wp_next_scheduled( 'htsfree_import_repair_auto' ) ) {
		wp_schedule_single_event( time() + 120, 'htsfree_import_repair_auto' );
	}
}
add_action( 'admin_init', 'htsfree_planifier_reparation_import' );
add_action(
	'htsfree_import_repair_auto',
	function () {
		if ( class_exists( 'HTSFree_Migration_Wizard' ) && method_exists( 'HTSFree_Migration_Wizard', 'reparation_automatique' ) ) {
			HTSFree_Migration_Wizard::reparation_automatique();
		}
	}
);

function htsfree_maybe_upgrade() {

	if ( get_option( 'htsfree_flush_needed' ) ) {
		delete_option( 'htsfree_flush_needed' );
		flush_rewrite_rules();
	}

	// Cast explicite : en PHP 8, version_compare() sur autre chose qu'une
	// chaine est une erreur FATALE, levee ici sur « init » — donc sur le site
	// entier, admin compris, sans moyen de la corriger depuis WordPress.
	$stored = (string) get_option( 'htsfree_version', '0' );
	if ( version_compare( $stored, HTSFREE_VERSION, '<' ) ) {
		// autoload activé : cette clé est relue à chaque requête front (cf.
		// hts_free_activate). Bascule les installations existantes au 1er update.
		update_option( 'htsfree_version', HTSFREE_VERSION, true );
		flush_rewrite_rules();

		// Le dernier rapport de sante stocke des MESSAGES DEJA TRADUITS. Une mise
		// a jour corrige justement des traductions : sans cette purge, l'ecran
		// Sante continuerait d'afficher indefiniment les anciennes formulations
		// (observe en QA : un texte corrige survivait dans l'option). L'historique
		// (hts_health_history), lui, appartient a l'utilisateur : on n'y touche pas.
		delete_option( 'htsfree_health_results' );

		// Le llms.txt est mis en cache une semaine et n'est invalide qu'a une
		// publication : une mise a jour qui change son format (1.1.14 : liens .md,
		// bloc About, plus de flux RSS) ne se verrait qu'a la publication suivante.
		delete_transient( 'htsfree_llmstxt_cache' );
		delete_transient( 'htsfree_llmstxt_full_cache' );

	/* Les paires de cannibalisation deja stockees ont ete calculees avec des
	 * entites HTML prises pour des mots (« 8217 », « laquo », « eacute ») : des
	 * paires qui n'existent pas, remontees au client. run_scan() conserve toutes
	 * les paires existantes, donc un scan suivant ne les retire PAS. Purge unique,
	 * gardee par un drapeau et non par un numero de version : le correctif peut
	 * partir dans n'importe quel build, la purge doit passer exactement une fois.
	 */
	if ( ! get_option( 'htsfree_cannibal_entity_purge_done' ) ) {
	    if ( class_exists( 'HTSFree_Cannibalization' ) && method_exists( 'HTSFree_Cannibalization', 'purge_entity_phantom_pairs' ) ) {
	        try { HTSFree_Cannibalization::purge_entity_phantom_pairs(); } catch ( \Throwable $e ) { /* non bloquant */ }
	    }
	    update_option( 'htsfree_cannibal_entity_purge_done', 1, false );
	}

		/* Les noms de crons ont ete prefixes htsfree_ (revue wordpress.org du
		 * 05/08). Une planification posee sous l'ancien nom resterait dans
		 * l'option cron a declencher un crochet que plus personne n'ecoute :
		 * elle ne ferait rien, mais elle resterait la indefiniment. On la
		 * retire. Les nouveaux noms sont replanifies par les modules eux-memes
		 * au chargement suivant. */
		// v1.1.18 : ces noms sont AUSSI ceux des crons du payant. S'il est installe,
		// ils sont a lui : on n'y touche pas (il les replanifiait a chaque fois).
		$hts_anciens_crons = htsfree_paid_is_installed() ? array() : array( 'hts_sitemap_cron', 'hts_redirects_cleanup', 'hts_global_score_weekly_snapshot', 'hts_crawls_rotate', 'hts_sitemap_first_generation' );
		foreach ( $hts_anciens_crons as $hts_ancien_cron ) {
			if ( wp_next_scheduled( $hts_ancien_cron ) ) {
				wp_clear_scheduled_hook( $hts_ancien_cron );
			}
		}

		do_action( 'htsfree_upgraded', $stored, HTSFREE_VERSION );
	}
}
add_action( 'init', 'htsfree_maybe_upgrade', 99 );

/*
 * v1.1.25 : l'entree « Automate my SEO » se distingue des autres dans le menu (couleur
 * d'accent, graisse), sur tous les ecrans d'administration. Feuille du coeur « admin-menu » :
 * chargee partout ou le menu s'affiche, rien a charger en plus.
 */
add_action(
	'admin_enqueue_scripts',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_inline_style(
			'admin-menu',
			// Deux identifiants dans le selecteur : la feuille du jeu de couleurs de l'utilisateur,
			// chargee APRES celle-ci, l'emporterait sinon (verifie avec le jeu « Moderne »).
			'#adminmenu #toplevel_page_hack-the-seo .wp-submenu a[href$="page=htsfree-upgrade"]{color:#a5b4fc;font-weight:600}'
			. '#adminmenu #toplevel_page_hack-the-seo .wp-submenu a[href$="page=htsfree-upgrade"]:hover,#adminmenu #toplevel_page_hack-the-seo .wp-submenu a[href$="page=htsfree-upgrade"]:focus{color:#c7d2fe}'
			. '#adminmenu #toplevel_page_hack-the-seo .wp-submenu li.current a[href$="page=htsfree-upgrade"]{color:#fff}'
		);
	}
);

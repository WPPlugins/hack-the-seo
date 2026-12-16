<?php
/*
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
 *
 * Ce fichier n'est JAMAIS charge a la portee globale : il est inclus par
 * htsfree_render_partial() (hack-the-seo.php), donc par `require` DEPUIS
 * l'interieur d'une fonction. Ses variables sont locales a cet appel, elles
 * n'entrent jamais dans $GLOBALS. L'analyseur ne peut pas le voir : il traite
 * tout fichier inclus comme un script de portee globale.
 * Verifiable : c'est l'unique chemin d'inclusion de admin/partials/ dans tout
 * l'arbre.
 */

/**
 * Hack The SEO — Écran « Réglages SEO » (jumeau de l'écran Réglages du payant).
 *
 * Partial de RENDU uniquement : la sous-page est déclarée par le loader
 * (slug `htsfree-seo-settings` → hts_free_render_seo_settings()). Aucun
 * add_menu_page / add_submenu_page ici.
 *
 * ARCHITECTURE (rebuild 17/07, jumeau du payant settings-unified.php) :
 *   - Navigation par onglets URL `&stab=` rendue par HTS_DS::tab_bar(), comme
 *     le payant (liens <a>, full page reload, PAS de JS de switch). Onglet par
 *     défaut = premier onglet (le payant a un défaut ≠ premier onglet : corrigé).
 *   - Onglets : seo (identité, sociaux, schema, fil d'Ariane, sommaire, URLs,
 *     avancé) · indexing (sitemap, robots meta, robots.txt, IndexNow, teaser
 *     GSC) · ai (llms.txt, tracking des visites IA) · modules (interrupteurs)
 *     · health (INCLUSION de health.php en mode embarqué, comme le payant
 *     settings-unified.php : aucun formulaire, tout passe par l'AJAX de
 *     HTS_Health_Check ; la page htsfree-health reste enregistrée par le loader).
 *     Le lien « Go Pro » renvoie vers la page htsfree-upgrade (pas de pricing dupliqué).
 *   - UN formulaire PAR ONGLET, nonce commun `hts_free_save_seo_settings` +
 *     champ caché `stab` : l'enregistrement ne touche QUE les options de
 *     l'onglet soumis. Un champ non affiché n'est JAMAIS écrasé.
 *
 * CONTRATS DE SAUVEGARDE (ne pas casser, voir inventaire 16/07) :
 *   - Clés d'option INCHANGÉES ; flags en STRING '1'/'0' (les modules
 *     comparent `=== '1'`).
 *   - FUSION, jamais remplacement, pour les tableaux : hts_sitemap_settings,
 *     hts_breadcrumbs_settings, hts_schema_auto_types, hts_schema_local_business,
 *     hts_social_profiles (clés cachées + valeurs de l'assistant d'import
 *     préservées).
 *   - Une case tracking IA → DEUX options écrites ensemble
 *     (hts_free_visits_tracking + hts_free_module_impact_tracker).
 *   - Champ POST `hts_indexnow_enabled` → option `hts_free_indexnow_enabled`
 *     (nommage historique, ne pas « corriger » un seul côté).
 *   - `hts_sitemap_user_excluded_cpts` recalculée à chaque save sitemap
 *     (contrat v4.0.105 anti re-ajout de `product` sous WooCommerce).
 *   - Permaliens : HTS_Permalinks::schedule_flush() UNIQUEMENT (jamais
 *     d'update_option maison : INT vs STRING sous cache objet = flush jamais
 *     exécuté → 404).
 *   - robots.txt : wp_strip_all_tags() seulement (les \n sont la syntaxe).
 *   - Purge des transients llms (htsfree_llmstxt_cache + htsfree_llmstxt_full_cache)
 *     au save de l'onglet ai.
 *   - autoload false conservé : hts_robots_global, hts_robotstxt_custom,
 *     hts_sitemap_user_excluded_cpts, hts_schema_local_business.
 *   - Gardes class_exists par section : un module non chargé ne rend NI n'écrit.
 *
 * CORRECTIFS INTÉGRÉS AU REBUILD :
 *   - Les 5 cases Schema mortes (article, product, breadcrumb, organization,
 *     website : clés jamais lues par HTS_Schema_Markup::get_auto_types())
 *     sont RETIRÉES ; remplacées par les 14 types réellement consommés.
 *   - « Tout décocher » les types Schema fonctionne désormais (marqueur caché
 *     hts_schema_auto_present ; l'ancien isset(schema_auto) rendait le
 *     décochage total inopérant).
 *   - hts_free_module_redirects (lu par redirects.php, défaut '1') a enfin
 *     sa case dans l'onglet Modules.
 *   - Défauts d'affichage alignés sur les défauts MODULES : hts_hreflang '1',
 *     hts_rel_prev_next '1', schema tous types '1', breadcrumbs
 *     max_title_chars 50 (l'ancien écran affichait décoché/60 et le premier
 *     save coupait silencieusement des sorties actives).
 *   - Profils sociaux (8 URLs → hts_social_profiles, consommé par
 *     HTS_Schema_Markup::get_social_urls() pour Organization sameAs) : le
 *     réglage existait côté module sans UI.
 *
 * Actions AJAX consommées — toutes vérifiées présentes dans les modules,
 * qui contrôlent nonce (htsfree_admin_nonce) + manage_options :
 *   htsfree_sitemap_regenerate   → HTS_Sitemap::ajax_regenerate()   (registre ssi module ON)
 *   htsfree_llmstxt_refresh      → HTS_LLMs_Txt::ajax_refresh()
 *   htsfree_llmstxt_preview      → HTS_LLMs_Txt::ajax_preview()
 *   htsfree_indexnow_reset_key   → HTS_IndexNow::ajax_reset_key()   (registre ssi IndexNow ON)
 *   htsfree_indexnow_ping_all    → HTS_IndexNow::ajax_ping_recent() (registre ssi IndexNow ON)
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Garde explicite : cet écran écrit des réglages de site.
if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'You do not have permission to access this page.', 'hack-the-seo' ) );
}

if ( ! class_exists( 'HTSFree_DS' ) && defined( 'HTSFREE_PATH' ) && file_exists( HTSFREE_PATH . 'modules/class-hts-design-system.php' ) ) {
	require_once HTSFREE_PATH . 'modules/class-hts-design-system.php';
}
if ( ! class_exists( 'HTSFree_DS' ) ) {
	echo '<div class="wrap"><p>' . esc_html__( 'The design system is missing: this screen cannot be displayed.', 'hack-the-seo' ) . '</p></div>';
	return;
}
if ( ! wp_style_is( 'htsfree-ds-tokens', 'enqueued' ) ) {
	HTSFree_DS::css();
}

$ss_saved  = false;
$ss_action = 'htsfree_save_seo_settings';

/* -------------------------------------------------------------------------
 * Onglets. Whitelist stricte : toute valeur inconnue retombe sur le premier
 * onglet (le payant retombe sur un onglet différent du défaut : corrigé).
 * ---------------------------------------------------------------------- */
	/* Separateur du fil d'Ariane : le formulaire transporte une CLE, pas la valeur.
	 * Envoyer « ␣›␣ » obligeait a lire $_POST sans assainisseur, puisque
	 * sanitize_text_field() fait un trim() et detruit les espaces qui font partie
	 * de chacune des cinq valeurs autorisees. Avec une cle, sanitize_key() suffit
	 * et la valeur canonique est reconstruite ici. */
	$ss_bc_sep_map = array(
		'rsaquo' => ' › ',
		'gt'     => ' > ',
		'arrow'  => ' → ',
		'raquo'  => ' » ',
		'slash'  => ' / ',
	);

$ss_tabs_def = array(
	'seo'      => array(
		'label' => __( 'SEO settings', 'hack-the-seo' ),
		'icon'  => 'gear',
	),
	'indexing' => array(
		'label' => __( 'Indexing', 'hack-the-seo' ),
		'icon'  => 'search',
	),
	'ai'       => array(
		'label' => __( 'AI visibility', 'hack-the-seo' ),
		'icon'  => 'bot',
	),
	'modules'  => array(
		'label' => __( 'Modules', 'hack-the-seo' ),
		'icon'  => 'sliders',
	),
	// Rendu par inclusion de health.php (mode embarqué). Aucune option n'est
	// écrite depuis cet onglet : il est exclu de la branche d'enregistrement.
	'health'   => array(
		'label' => __( 'Health', 'hack-the-seo' ),
		'icon'  => 'check',
	),
);

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture seule d'un paramètre d'onglet, assaini et whitelisté.
$ss_tab = isset( $_GET['stab'] ) ? sanitize_key( wp_unslash( $_GET['stab'] ) ) : 'seo';
if ( ! isset( $ss_tabs_def[ $ss_tab ] ) ) {
	$ss_tab = 'seo';
}

/* -------------------------------------------------------------------------
 * Définition des modules (partagée entre l'enregistrement et le rendu de
 * l'onglet Modules). Un module non chargé n'est ni rendu ni écrit.
 * ---------------------------------------------------------------------- */
$ss_module_defs = array(
	'htsfree_module_meta_tags'   => array(
		'class'   => 'HTSFree_Meta_Tags',
		'label'   => __( 'Title and description tags', 'hack-the-seo' ),
		'desc'    => __( 'Titles, meta descriptions, Open Graph, X cards.', 'hack-the-seo' ),
		'default' => '1',
	),
	'htsfree_module_schema'      => array(
		'class'   => 'HTSFree_Schema_Markup',
		'label'   => __( 'Structured data (schema)', 'hack-the-seo' ),
		'desc'    => __( 'JSON-LD: article, FAQ, product, local business…', 'hack-the-seo' ),
		'default' => '1',
	),
	'htsfree_module_sitemap'     => array(
		'class'   => 'HTSFree_Sitemap',
		'label'   => __( 'XML sitemap', 'hack-the-seo' ),
		'desc'    => __( 'A map of your site, for search engines.', 'hack-the-seo' ),
		'default' => '1',
	),
	'htsfree_module_breadcrumbs' => array(
		'class'   => 'HTSFree_Breadcrumbs',
		'label'   => __( 'Breadcrumbs', 'hack-the-seo' ),
		'desc'    => __( 'The navigation path, displayed and marked up.', 'hack-the-seo' ),
		// '0' : HTS_Breadcrumbs::init() lit ce même défaut. Le passer à '1'
		// des DEUX côtés injecterait un fil d'Ariane partout à l'activation
		// (le second verrou, hts_breadcrumbs_settings['enabled'], vaut déjà '1').
		'default' => '0',
	),
	'htsfree_module_robots'      => array(
		'class'   => 'HTSFree_Robots',
		'label'   => __( 'Robots and indexing', 'hack-the-seo' ),
		'desc'    => __( 'Which pages search engines are allowed to index.', 'hack-the-seo' ),
		'default' => '1',
	),
	'htsfree_module_canonical'   => array(
		'class'   => 'HTSFree_Canonical',
		'label'   => __( 'Canonical URLs', 'hack-the-seo' ),
		'desc'    => __( 'Points to the reference version of a duplicated page.', 'hack-the-seo' ),
		'default' => '1',
	),
	'htsfree_module_redirects'   => array(
		'class'   => 'HTSFree_Redirects',
		'label'   => __( 'Redirections', 'hack-the-seo' ),
		'desc'    => __( '301 redirects, 404 log and redirect suggestions.', 'hack-the-seo' ),
		'default' => '1',
	),
	'htsfree_module_toc'         => array(
		'class'   => 'HTSFree_Table_Of_Contents',
		'label'   => __( 'Automatic table of contents', 'hack-the-seo' ),
		'desc'    => __( 'Adds a table of contents at the top of your posts.', 'hack-the-seo' ),
		'default' => '0',
	),
);

// Les 14 types Schema RÉELLEMENT lus par HTS_Schema_Markup::get_auto_types()
// (défaut module : '1' partout). Les 5 anciennes cases mortes (article,
// product, breadcrumb, organization, website) ne sont plus ni affichées ni
// écrites ; leurs valeurs stockées restent intactes grâce à la fusion.
$ss_schema_types = array(
	'faq'           => array( __( 'FAQ', 'hack-the-seo' ), 'FAQPage' ),
	'howto'         => array( __( 'How-to guides', 'hack-the-seo' ), 'HowTo' ),
	'video'         => array( __( 'Videos', 'hack-the-seo' ), 'VideoObject' ),
	'itemlist'      => array( __( 'Lists', 'hack-the-seo' ), 'ItemList' ),
	'speakable'     => array( __( 'Voice search', 'hack-the-seo' ), 'Speakable' ),
	'recipe'        => array( __( 'Recipes', 'hack-the-seo' ), 'Recipe' ),
	'event'         => array( __( 'Events', 'hack-the-seo' ), 'Event' ),
	'course'        => array( __( 'Courses', 'hack-the-seo' ), 'Course' ),
	'review'        => array( __( 'Reviews', 'hack-the-seo' ), 'Review' ),
	'localbusiness' => array( __( 'Local business', 'hack-the-seo' ), 'LocalBusiness' ),
	'service'       => array( __( 'Services', 'hack-the-seo' ), 'Service' ),
	'jobposting'    => array( __( 'Job offers', 'hack-the-seo' ), 'JobPosting' ),
	'software'      => array( __( 'Software', 'hack-the-seo' ), 'SoftwareApplication' ),
	'profilepage'   => array( __( 'Author pages', 'hack-the-seo' ), 'ProfilePage' ),
);

// Profils sociaux → hts_social_profiles (Organization sameAs, lu par
// HTS_Schema_Markup::get_social_urls() qui itère les VALEURS du tableau).
$ss_social_keys = array(
	'facebook'  => 'Facebook',
	'twitter'   => 'X (Twitter)',
	'linkedin'  => 'LinkedIn',
	'youtube'   => 'YouTube',
	'instagram' => 'Instagram',
	'tiktok'    => 'TikTok',
	'pinterest' => 'Pinterest',
	'github'    => 'GitHub',
);

/* =========================================================================
 * ENREGISTREMENT. Un POST par onglet, vers cette page. Le champ caché `stab`
 * (whitelisté) détermine le SEUL groupe d'options écrit : les options des
 * autres onglets ne sont jamais touchées.
 * ====================================================================== */
if ( isset( $_POST[ $ss_action ] ) ) {
	check_admin_referer( $ss_action );

	$ss_posted_tab = isset( $_POST['stab'] ) ? sanitize_key( wp_unslash( $_POST['stab'] ) ) : '';

	// L'onglet Santé n'a pas de formulaire : un POST forgé stab=health ne doit
	// ni afficher « Réglages enregistrés » ni tracer un log de sauvegarde.
	if ( isset( $ss_tabs_def[ $ss_posted_tab ] ) && 'health' !== $ss_posted_tab ) {

		/* ══════════ Onglet SEO : identité, sociaux, schema, BC, TOC, URLs, avancé ══════════ */
		if ( 'seo' === $ss_posted_tab ) {

			update_option( 'htsfree_home_title', sanitize_text_field( wp_unslash( $_POST['htsfree_home_title'] ?? '' ) ) );
			update_option( 'htsfree_home_description', sanitize_textarea_field( wp_unslash( $_POST['htsfree_home_description'] ?? '' ) ) );

			$ss_sep_allowed = array( '—', '–', '-', '|', '•', '·', '»', '/' );
			$ss_sep         = sanitize_text_field( wp_unslash( $_POST['htsfree_title_separator'] ?? '—' ) );
			update_option( 'htsfree_title_separator', in_array( $ss_sep, $ss_sep_allowed, true ) ? $ss_sep : '—' );

			// L'arobase est retirée : le module la remet, et « @@nom » casserait la carte.
			update_option( 'htsfree_twitter_handle', ltrim( sanitize_text_field( wp_unslash( $_POST['htsfree_twitter_handle'] ?? '' ) ), '@' ) );
			update_option( 'htsfree_og_default_image', esc_url_raw( wp_unslash( $_POST['htsfree_og_default_image'] ?? '' ) ) );
			update_option( 'htsfree_hreflang', ! empty( $_POST['htsfree_hreflang'] ) ? '1' : '0' );
			update_option( 'htsfree_rel_prev_next', ! empty( $_POST['htsfree_rel_prev_next'] ) ? '1' : '0' );

			// ── Profils sociaux : fusion (les valeurs hors formulaire survivent) ──
			$ss_social = (array) get_option( 'htsfree_social_profiles', array() );
			foreach ( array_keys( $ss_social_keys ) as $ss_sp ) {
				$ss_social[ $ss_sp ] = esc_url_raw( wp_unslash( $_POST[ 'social_' . $ss_sp ] ?? '' ) );
			}
			update_option( 'htsfree_social_profiles', $ss_social );

			// ── Schema ──
			if ( class_exists( 'HTSFree_Schema_Markup' ) ) {
				// Marqueur caché : sans lui, décocher TOUTES les cases était un
				// no-op (l'ancien code testait isset($_POST['schema_auto'])).
				if ( isset( $_POST['hts_schema_auto_present'] ) ) {
					$ss_auto    = (array) get_option( 'htsfree_schema_auto_types', array() );
					$ss_checked = isset( $_POST['schema_auto'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['schema_auto'] ) ) : array();
					foreach ( array_keys( $ss_schema_types ) as $ss_f ) {
						$ss_auto[ $ss_f ] = in_array( $ss_f, $ss_checked, true );
					}
					update_option( 'htsfree_schema_auto_types', $ss_auto );
				}

				$ss_subtypes = array_keys( HTSFree_Schema_Markup::LOCAL_SUBTYPES );
				$ss_subtype  = sanitize_text_field( wp_unslash( $_POST['htsfree_schema_local_subtype'] ?? 'LocalBusiness' ) );
				update_option( 'htsfree_schema_local_subtype', in_array( $ss_subtype, $ss_subtypes, true ) ? $ss_subtype : 'LocalBusiness' );

				$ss_local     = (array) get_option( 'htsfree_schema_local_business', array() );
				$ss_local_key = array( 'name', 'address', 'city', 'postal_code', 'country', 'phone', 'email', 'url', 'price_range', 'opening_hours' );
				foreach ( $ss_local_key as $ss_k ) {
					if ( isset( $_POST[ 'local_' . $ss_k ] ) ) {
						$ss_local[ $ss_k ] = sanitize_text_field( wp_unslash( $_POST[ 'local_' . $ss_k ] ) );
					}
				}
				update_option( 'htsfree_schema_local_business', $ss_local, false );

				// v1.1.15 — Identite de l'entreprise (schema Organization + bloc « About » du
				// llms.txt). Fusion : les cles hors formulaire (credentials, member_of,
				// num_employees posees par l'assistant d'import) survivent.
				if ( isset( $_POST['htsfree_org_present'] ) ) {
					$ss_org   = (array) get_option( 'htsfree_schema_organization_advanced', array() );
					// v1.1.17 : decouper AVANT de nettoyer, et nettoyer le lien a part (voir
					// HTSFree_Schema_Markup::identity_list_item) : sanitize_text_field() sur la
					// chaine entiere effacait les %XX des liens Wikipedia ou LinkedIn.
					$ss_liste = function ( $v, $max ) {
						$v = explode( ',', (string) $v );
						$v = class_exists( 'HTSFree_Schema_Markup' ) && method_exists( 'HTSFree_Schema_Markup', 'identity_list_item' )
							? array_map( array( 'HTSFree_Schema_Markup', 'identity_list_item' ), $v )
							: array_map( 'trim', array_map( 'sanitize_text_field', $v ) );
						return array_slice( array_values( array_filter( $v, 'strlen' ) ), 0, $max );
					};
					foreach ( array( 'founding_date', 'slogan', 'legal_name', 'company_id', 'vat_id', 'wikidata' ) as $ss_ok ) {
						$ss_org[ $ss_ok ] = sanitize_text_field( wp_unslash( $_POST[ 'org_' . $ss_ok ] ?? '' ) );
					}
					// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $ss_liste decoupe puis nettoie chaque element (voir plus haut) : nettoyer la chaine entiere effacerait les %XX des liens.
					$ss_org['knows_about']     = $ss_liste( wp_unslash( $_POST['org_knows_about'] ?? '' ), 20 );
					$ss_org['alternate_names'] = $ss_liste( wp_unslash( $_POST['org_alternate_names'] ?? '' ), 5 );
					$ss_org['founders']        = $ss_liste( wp_unslash( $_POST['org_founders'] ?? '' ), 10 );
					// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					update_option( 'htsfree_schema_organization_advanced', $ss_org, false );
				}
			}

			// ── v1.1.15 : Explorer avec l'IA ──
			if ( class_exists( 'HTSFree_AI_Explore' ) && isset( $_POST['htsfree_aiexp_present'] ) ) {
				$ss_ax_services = isset( $_POST['aiexp_services'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['aiexp_services'] ) ) : array();
				$ss_ax_position = sanitize_key( wp_unslash( $_POST['aiexp_position'] ?? 'after' ) );
				update_option(
					HTSFree_AI_Explore::OPTION,
					array(
						'auto'     => ! empty( $_POST['aiexp_auto'] ) ? '1' : '0',
						'position' => in_array( $ss_ax_position, array( 'before', 'after' ), true ) ? $ss_ax_position : 'after',
						'services' => array_values( array_intersect( $ss_ax_services, array_keys( HTSFree_AI_Explore::services() ) ) ),
						'title'    => sanitize_text_field( wp_unslash( $_POST['aiexp_title'] ?? '' ) ),
						'credit'   => ! empty( $_POST['aiexp_credit'] ) ? '1' : '0',
					),
					false
				);
			}

			// ── Fil d'Ariane : fusion dans l'existant ──
			if ( class_exists( 'HTSFree_Breadcrumbs' ) ) {
				$ss_bc      = (array) get_option( 'htsfree_breadcrumbs_settings', array() );
				$ss_bc_sep_key            = sanitize_key( wp_unslash( $_POST['bc_separator'] ?? 'rsaquo' ) );
				$ss_bc['separator']       = isset( $ss_bc_sep_map[ $ss_bc_sep_key ] ) ? $ss_bc_sep_map[ $ss_bc_sep_key ] : ' › ';
				$ss_bc['home_label']      = sanitize_text_field( wp_unslash( $_POST['bc_home_label'] ?? __( 'Home', 'hack-the-seo' ) ) );
				$ss_bc['max_title_chars'] = max( 20, min( 200, isset( $_POST['bc_max_chars'] ) ? (int) $_POST['bc_max_chars'] : 50 ) );
				update_option( 'htsfree_breadcrumbs_settings', $ss_bc );
			}

			// ── Sommaire automatique ──
			if ( class_exists( 'HTSFree_Table_Of_Contents' ) ) {
				$ss_depth = sanitize_text_field( wp_unslash( $_POST['htsfree_toc_depth'] ?? 'h2h3' ) );
				update_option( 'htsfree_toc_depth', in_array( $ss_depth, array( 'h2', 'h2h3' ), true ) ? $ss_depth : 'h2h3' );

				$ss_style = sanitize_text_field( wp_unslash( $_POST['htsfree_toc_style'] ?? 'hts' ) );
				update_option( 'htsfree_toc_style', in_array( $ss_style, array( 'hts', 'minimal' ), true ) ? $ss_style : 'hts' );

				update_option( 'htsfree_toc_min', max( 2, min( 20, isset( $_POST['htsfree_toc_min'] ) ? (int) $_POST['htsfree_toc_min'] : 3 ) ) );
			}

			// ── Permaliens ──
			if ( class_exists( 'HTSFree_Permalinks' ) ) {
				update_option( 'htsfree_strip_category_base', ! empty( $_POST['htsfree_strip_category_base'] ) ? '1' : '0' );
				update_option( 'htsfree_strip_tag_base', ! empty( $_POST['htsfree_strip_tag_base'] ) ? '1' : '0' );
				$ss_fiches_avant = (string) get_option( 'htsfree_woo_strip_product_base', '0' );
				$ss_fiches_voulu = '0';
				if ( class_exists( 'WooCommerce' ) ) {
					update_option( 'htsfree_woo_strip_category_base', ! empty( $_POST['htsfree_woo_strip_category_base'] ) ? '1' : '0' );
					// v1.1.19 : fiches produit sans leur base, eteint par defaut ; refuse quand la
					// base est composee (/boutique/%product_cat%/...), ou l'option ne peut rien faire.
					$ss_fiches_voulu = ! empty( $_POST['htsfree_woo_strip_product_base'] ) ? '1' : '0';
					HTSFree_Permalinks::vider_caches();
					if ( '1' === $ss_fiches_voulu && '' === HTSFree_Permalinks::base_fiche_simple() ) {
						$ss_fiches_voulu = '0';
					}
					update_option( 'htsfree_woo_strip_product_base', $ss_fiches_voulu );
				}
				// ⚠️ schedule_flush() UNIQUEMENT : écrit le bon TYPE ('1' string,
				// comparé === '1' par maybe_flush, y compris sous cache objet
				// persistant) et purge Rocket / W3TC / Super Cache.
				HTSFree_Permalinks::schedule_flush();
				// v1.1.19 : a l'activation, releve AVANT (adresses deja prises) puis controle APRES
				// par le reseau, avec retour arriere. Aux enregistrements suivants, releve seul.
				if ( '1' === $ss_fiches_voulu ) {
					HTSFree_Permalinks::verifier_fiches_courtes( '1' !== $ss_fiches_avant );
				}
			}
		}

		/* ══════════ Onglet INDEXING : sitemap, robots, robots.txt, IndexNow ══════════ */
		if ( 'indexing' === $ss_posted_tab ) {

			// ── Sitemap : fusion dans l'existant (news, video, gzip… préservés) ──
			if ( class_exists( 'HTSFree_Sitemap' ) ) {
				$ss_sm                         = (array) get_option( 'htsfree_sitemap_settings', array() );
				$ss_sm['enabled']              = ! empty( $_POST['sitemap_enabled'] );
				$ss_sm['image_sitemap']        = ! empty( $_POST['sitemap_image'] );
				$ss_sm['taxonomy_sitemap']     = ! empty( $_POST['sitemap_taxonomy'] );
				$ss_sm['exclude_noindex']      = ! empty( $_POST['sitemap_exclude_noindex'] );
				$ss_sm['disable_wp_sitemaps']  = ! empty( $_POST['sitemap_disable_wp'] );
				$ss_sm['max_urls_per_sitemap'] = max( 100, min( 50000, isset( $_POST['sitemap_max_urls'] ) ? (int) $_POST['sitemap_max_urls'] : 1000 ) );

				$ss_raw_pts          = array_map( 'sanitize_key', (array) wp_unslash( $_POST['sitemap_post_types'] ?? array() ) );
				$ss_sm['post_types'] = array_values( array_map( 'sanitize_key', $ss_raw_pts ) );

				// Un type décoché doit le RESTER : sans cette liste, get_settings()
				// re-ajoute « product » à chaque lecture quand WooCommerce est actif.
				$ss_public = array_keys( get_post_types( array( 'public' => true ), 'names' ) );
				$ss_excl   = array_values( array_diff( $ss_public, $ss_sm['post_types'] ) );
				update_option( 'htsfree_sitemap_user_excluded_cpts', $ss_excl, false );

				/* Basculer la generation change les REGLES DE REECRITURE : sans
				 * flush, la regle ^sitemap\.xml/?$ survit en base alors que la
				 * variable de requete n'est plus enregistree, et /sitemap.xml
				 * renvoie la page d'accueil en 200 — un doublon indexable. La
				 * bascule de module, elle, planifiait bien ce flush
				 * (HTSFree_Sitemap::on_module_toggle) : on fait pareil ici. */
				$ss_sm_avant = (array) get_option( 'htsfree_sitemap_settings', array() );
				$ss_sm_bascule = ( ! empty( $ss_sm_avant['enabled'] ) ) !== ( ! empty( $ss_sm['enabled'] ) );
				update_option( 'htsfree_sitemap_settings', $ss_sm );
				if ( $ss_sm_bascule ) {
					update_option( 'htsfree_sitemap_flush_needed', true );
					update_option( 'htsfree_flush_needed', 1, false );
				}
			}

			// ── Robots : règles globales par type d'archive ──
			if ( class_exists( 'HTSFree_Robots' ) ) {
				$ss_directives = array( 'noindex', 'nofollow' );
				$ss_archives_k = array( 'category', 'post_tag', 'author', 'date', 'search', 'pagination' );
				$ss_global     = array();
				$ss_raw_rules  = map_deep( (array) wp_unslash( $_POST['robots_global'] ?? array() ), 'sanitize_text_field' );
				foreach ( $ss_archives_k as $ss_a ) {
					if ( empty( $ss_raw_rules[ $ss_a ] ) || ! is_array( $ss_raw_rules[ $ss_a ] ) ) {
						continue;
					}
					$ss_clean = array_values( array_intersect( array_map( 'sanitize_text_field', $ss_raw_rules[ $ss_a ] ), $ss_directives ) );
					if ( ! empty( $ss_clean ) ) {
						$ss_global[ $ss_a ] = $ss_clean;
					}
				}
				update_option( 'htsfree_robots_global', $ss_global, false );

				// robots.txt : contenu libre. sanitize_textarea_field() écraserait
				// les retours à la ligne, qui SONT la syntaxe du fichier.
				$ss_robotstxt = wp_strip_all_tags( (string) wp_unslash( $_POST['htsfree_robotstxt_custom'] ?? '' ) );
				// v1.1.18 : rien d'enregistre, la zone montrait le texte GENERE. Le
				// renvoyer sans retouche (onglet enregistre pour un autre reglage) le
				// figeait en contenu personnalise. Il reste donc vide ; seul un texte
				// modifie est ecrit. Un contenu deja enregistre n'est pas touche.
				if ( '' === (string) get_option( 'htsfree_robotstxt_custom', '' )
					&& method_exists( 'HTSFree_Robots', 'is_generated_robotstxt' )
					&& HTSFree_Robots::is_generated_robotstxt( $ss_robotstxt ) ) {
					$ss_robotstxt = '';
				}
				update_option( 'htsfree_robotstxt_custom', $ss_robotstxt, false );
			}

			// ── IndexNow (champ POST historique ≠ nom d'option, contrat) ──
			if ( class_exists( 'HTSFree_IndexNow' ) ) {
				update_option( 'htsfree_indexnow_enabled', ! empty( $_POST['hts_indexnow_enabled'] ) ? '1' : '0' );
			}
		}

		/* ══════════ Onglet AI : llms.txt + tracking des visites IA ══════════ */
		if ( 'ai' === $ss_posted_tab ) {

			if ( class_exists( 'HTSFree_LLMs_Txt' ) ) {
				update_option( 'htsfree_llmstxt_enabled', ! empty( $_POST['htsfree_llmstxt_enabled'] ) ? '1' : '0' );
				$ss_llms_mode_p = sanitize_text_field( wp_unslash( $_POST['htsfree_llmstxt_mode'] ?? 'auto' ) );
				update_option( 'htsfree_llmstxt_mode', in_array( $ss_llms_mode_p, array( 'auto', 'manual' ), true ) ? $ss_llms_mode_p : 'auto' );
				// Le fichier est mis en cache : sans purge, le réglage n'aurait
				// aucun effet visible avant expiration.
				delete_transient( 'htsfree_llmstxt_cache' );
				delete_transient( 'htsfree_llmstxt_full_cache' );
				HTSFree_LLMs_Txt::jeter_copie(); // v1.1.24 : le reglage s'applique tout de suite
			}

			// HTS_Impact_Tracker lit DEUX clés : hts_free_visits_tracking (gate du
			// hook du beacon dans init()) et hts_free_module_impact_tracker (relue
			// dans enqueue_tracker() ET seule clé lue par detect_ai_bot(), la
			// détection server-side des robots). Le toggle pilote LES DEUX clés.
			// Décoché = plus aucun enregistrement, ni wp_hts_visits ni wp_hts_crawls.
			if ( class_exists( 'HTSFree_Impact_Tracker' ) ) {
				$ss_track = ! empty( $_POST['htsfree_visits_tracking'] ) ? '1' : '0';
				update_option( 'htsfree_visits_tracking', $ss_track );
				update_option( 'htsfree_module_impact_tracker', $ss_track );
			}

			// Rapport hebdomadaire. Le message de desabonnement promet qu'on
			// peut le rallumer depuis les reglages : cette case est cette
			// promesse. La replanification est faite par maybe_schedule() au
			// prochain admin_init, qui deprogramme aussi quand on decoche.
			if ( class_exists( 'HTSFree_Weekly_Report' ) ) {
				update_option( 'htsfree_wr_enabled', ! empty( $_POST['htsfree_wr_enabled'] ) ? '1' : '0' );
				// v1.1.19 : destinataires ajoutes (un client, un associe), 5 au plus.
				if ( isset( $_POST['htsfree_wr_recipients'] ) ) {
					HTSFree_Weekly_Report::enregistrer_destinataires( sanitize_textarea_field( wp_unslash( $_POST['htsfree_wr_recipients'] ) ) );
				}
			}
		}

		/* ══════════ Onglet MODULES : interrupteurs on/off ══════════ */
		if ( 'modules' === $ss_posted_tab ) {
			foreach ( $ss_module_defs as $ss_opt => $ss_def ) {
				// Un module non chargé n'est pas rendu : ne pas écrire '0' à sa
				// place, sinon il resterait éteint à sa réactivation.
				if ( ! class_exists( $ss_def['class'] ) ) {
					continue;
				}
				update_option( $ss_opt, ! empty( $_POST[ $ss_opt ] ) ? '1' : '0' );
			}
		}

		if ( function_exists( 'htsfree_add_log' ) ) {
			htsfree_add_log( __( 'SEO settings updated', 'hack-the-seo' ), 'success', 'settings' );
		}

		$ss_saved = true;
		$ss_tab   = $ss_posted_tab;
	}
}

/* -------------------------------------------------------------------------
 * Lecture des valeurs courantes (après enregistrement : valeurs fraîches).
 * Défauts d'AFFICHAGE alignés sur les défauts des MODULES consommateurs :
 * une case ne doit jamais s'afficher décochée quand la sortie est active.
 * ---------------------------------------------------------------------- */
$ss_nonce_ajax = wp_create_nonce( 'htsfree_admin_nonce' );

$ss_home_title = (string) get_option( 'htsfree_home_title', '' );
$ss_home_desc  = (string) get_option( 'htsfree_home_description', '' );
$ss_sep_cur    = (string) get_option( 'htsfree_title_separator', '—' );
$ss_twitter    = (string) get_option( 'htsfree_twitter_handle', '' );
$ss_og_image   = (string) get_option( 'htsfree_og_default_image', '' );
// Défaut '1' : HTS_Meta_Tags lit get_option(..., '1') pour ces deux clés.
$ss_hreflang = ( '1' === (string) get_option( 'htsfree_hreflang', '1' ) );
$ss_prevnext = ( '1' === (string) get_option( 'htsfree_rel_prev_next', '1' ) );

$ss_social_cur = (array) get_option( 'htsfree_social_profiles', array() );

$ss_sm_settings = class_exists( 'HTSFree_Sitemap' ) ? HTSFree_Sitemap::get_settings() : array();
$ss_sm_types    = (array) ( $ss_sm_settings['post_types'] ?? array( 'post', 'page' ) );
$ss_sm_last     = class_exists( 'HTSFree_Sitemap' ) && method_exists( 'HTSFree_Sitemap', 'get_last_generated' ) ? HTSFree_Sitemap::get_last_generated() : null;
$ss_sm_total    = class_exists( 'HTSFree_Sitemap' ) && method_exists( 'HTSFree_Sitemap', 'get_total_urls' ) ? (int) HTSFree_Sitemap::get_total_urls() : 0;
$ss_sm_stale    = class_exists( 'HTSFree_Sitemap' ) && method_exists( 'HTSFree_Sitemap', 'is_stale' ) ? HTSFree_Sitemap::is_stale() : false;

$ss_robots_global = (array) get_option( 'htsfree_robots_global', array() );
$ss_robotstxt     = (string) get_option( 'htsfree_robotstxt_custom', '' );
if ( '' === $ss_robotstxt && class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'get_default_robotstxt' ) ) {
	// Jamais de zone de texte vide : on montre ce qui est réellement servi.
	$ss_robotstxt = HTSFree_Robots::get_default_robotstxt();
}
// Diagnostic en lecture seule : un fichier physique masque le robots.txt virtuel.
$ss_robots_physical = class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'has_physical_file' ) ? HTSFree_Robots::has_physical_file() : false;
$ss_blog_public     = (string) get_option( 'blog_public', '1' );

$ss_bc_cur = wp_parse_args(
	(array) get_option( 'htsfree_breadcrumbs_settings', array() ),
	array(
		'separator'       => ' › ',
		'home_label'      => __( 'Home', 'hack-the-seo' ),
		// 50 = défaut de HTS_Breadcrumbs::get_settings() (l'ancien écran affichait 60).
		'max_title_chars' => 50,
	)
);

$ss_toc_depth = (string) get_option( 'htsfree_toc_depth', 'h2h3' );
$ss_toc_style = (string) get_option( 'htsfree_toc_style', 'hts' );
$ss_toc_min   = (int) get_option( 'htsfree_toc_min', 3 );

$ss_llms_on   = ( '1' === (string) get_option( 'htsfree_llmstxt_enabled', '1' ) );
$ss_llms_mode = (string) get_option( 'htsfree_llmstxt_mode', 'auto' );

// Coché seulement si les DEUX clés sont à '1' : le beacon exige les deux, et
// une clé externe passée à '0' signifie qu'au moins un pipeline est éteint.
$ss_track_on = ( '1' === (string) get_option( 'htsfree_visits_tracking', '1' ) )
	&& ( '1' === (string) get_option( 'htsfree_module_impact_tracker', '1' ) );

$ss_in_on    = class_exists( 'HTSFree_IndexNow' ) && method_exists( 'HTSFree_IndexNow', 'is_enabled' ) ? HTSFree_IndexNow::is_enabled() : false;
$ss_in_key   = class_exists( 'HTSFree_IndexNow' ) && method_exists( 'HTSFree_IndexNow', 'get_api_key' ) ? HTSFree_IndexNow::get_api_key() : '';
$ss_in_stats = class_exists( 'HTSFree_IndexNow' ) && method_exists( 'HTSFree_IndexNow', 'get_stats' )
	? HTSFree_IndexNow::get_stats()
	: array(
		'total'   => 0,
		'success' => 0,
		'errors'  => 0,
		'last'    => '',
	);

// Défauts d'affichage = défauts de HTS_Schema_Markup::get_auto_types() ('1'
// partout). L'ancien écran affichait « Local business » décoché par défaut
// alors que le module l'émettait : le premier save coupait la sortie.
$ss_schema_defaults = array();
foreach ( array_keys( $ss_schema_types ) as $ss_sf ) {
	$ss_schema_defaults[ $ss_sf ] = '1';
}
$ss_schema_auto   = wp_parse_args( (array) get_option( 'htsfree_schema_auto_types', array() ), $ss_schema_defaults );
$ss_local_subtype = (string) get_option( 'htsfree_schema_local_subtype', 'LocalBusiness' );
$ss_local_subs    = class_exists( 'HTSFree_Schema_Markup' ) ? HTSFree_Schema_Markup::local_subtype_labels() : array( 'LocalBusiness' => __( 'Local business', 'hack-the-seo' ) );
$ss_local         = (array) get_option( 'htsfree_schema_local_business', array() );
$ss_org           = wp_parse_args( (array) get_option( 'htsfree_schema_organization_advanced', array() ), array( 'founding_date' => '', 'slogan' => '', 'knows_about' => array(), 'legal_name' => '', 'alternate_names' => array(), 'company_id' => '', 'vat_id' => '', 'wikidata' => '', 'founders' => array() ) );

// État réel des modules (pastilles + alertes « module éteint » sur les cartes).
$ss_mod_on = array();
foreach ( $ss_module_defs as $ss_opt => $ss_def ) {
	$ss_mod_on[ $ss_opt ] = class_exists( $ss_def['class'] ) && ( '1' === (string) get_option( $ss_opt, $ss_def['default'] ) );
}

$ss_wizard_url = ( function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( 'htsfree-migration-wizard' ) )
	? admin_url( 'admin.php?page=htsfree-migration-wizard' )
	: '';
$ss_competitors = class_exists( 'HTSFree_Compat' ) && method_exists( 'HTSFree_Compat', 'detect' ) ? (array) HTSFree_Compat::detect() : array();

$ss_coexistence_url = ( function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( 'htsfree-coexistence' ) )
	? admin_url( 'admin.php?page=htsfree-coexistence' )
	: '';
$ss_visites_url = ( function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( 'htsfree-visites-ia' ) )
	? admin_url( 'admin.php?page=htsfree-visites-ia' )
	: '';
$ss_upgrade_url = ( function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( 'htsfree-upgrade' ) )
	? admin_url( 'admin.php?page=htsfree-upgrade' )
	: '';

// Compteurs initiaux en CARACTÈRES (le payant compte des octets via strlen :
// un titre accentué affiche un compte faux jusqu'à la première frappe).
$ss_title_len = function_exists( 'mb_strlen' ) ? mb_strlen( $ss_home_title ) : strlen( $ss_home_title );
$ss_desc_len  = function_exists( 'mb_strlen' ) ? mb_strlen( $ss_home_desc ) : strlen( $ss_home_desc );

// Le bouton « Choisir » de l'image OG utilise la médiathèque native.
if ( 'seo' === $ss_tab && function_exists( 'wp_enqueue_media' ) ) {
	wp_enqueue_media();
}

/**
 * Alerte réutilisable « module éteint » posée sous le titre d'une carte dont
 * les réglages restent enregistrables mais sans effet tant que le module est
 * off. Chaîne unique pour toutes les cartes.
 */
$ss_module_off_notice = __( 'This module is currently turned off: settings are saved but have no effect until you enable it in the Modules tab.', 'hack-the-seo' );
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>

<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
$ss_css = <<<'HTSCSS'
.hts-ss-field{margin-bottom:16px}
.hts-ss-label{display:block;font-size:12px;font-weight:600;color:var(--hts-text);margin-bottom:5px}
.hts-ss-hint{font-size:11px;color:var(--hts-text-3);margin-top:4px;line-height:1.45}
.hts-ss-check{display:flex;align-items:flex-start;gap:8px;padding:7px 8px;margin:0 -8px;border-radius:8px;font-size:13px;color:var(--hts-text);transition:background .12s ease}
.hts-ss-check:hover{background:var(--hts-surface)}
.hts-ss-check input{margin-top:2px;flex-shrink:0}
/* Tuile cochable (types Schema, types de contenu du sitemap) : bord visible,
   surlignée quand cochée (:has = amélioration progressive, dégradé propre). */
.hts-ss-tile{border:1px solid var(--hts-border-sub);border-radius:var(--hts-radius-sm);padding:9px 11px;margin:0;background:var(--hts-bg)}
.hts-ss-tile:hover{border-color:var(--hts-border);background:var(--hts-surface)}
.hts-ss-tile:has(input:checked){border-color:var(--hts-accent);background:var(--hts-accent-bg)}
.hts-ss-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.hts-ss-grid-3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px}
.hts-ss-code{width:100%;min-height:240px;font-family:var(--hts-mono);font-size:12px;line-height:1.6;padding:12px;border:1px solid var(--hts-border);border-radius:var(--hts-radius-sm);background:var(--hts-surface);color:var(--hts-text);resize:vertical}
.hts-ss-sep-btn{padding:8px 16px;border:1.5px solid var(--hts-border);border-radius:var(--hts-radius-sm);background:var(--hts-bg);cursor:pointer;font-size:15px;font-weight:600;color:var(--hts-text-2);font-family:var(--hts-font)}
.hts-ss-sep-btn.active{border-color:var(--hts-accent);color:var(--hts-accent);background:var(--hts-accent-bg)}
.hts-ss-savebar{position:sticky;bottom:0;z-index:20;display:flex;align-items:center;gap:14px;padding:14px 20px;margin-top:24px;background:var(--hts-bg);border:1px solid var(--hts-border);border-radius:var(--hts-radius);box-shadow:var(--hts-shadow-lg);flex-wrap:wrap}
.hts-ss-dirty{display:none;font-size:12px;font-weight:600;color:var(--hts-caution)}
/* Interrupteur iOS : même géométrie que le payant (.hts-onb-toggle 40x22,
   knob 18px, vert quand ON), mais bâti sur un VRAI checkbox focusable. */
.hts-ss-switch{position:relative;width:40px;height:22px;flex-shrink:0;display:inline-block}
.hts-ss-switch input{position:absolute;inset:0;width:100%;height:100%;margin:0;opacity:0;cursor:pointer;z-index:2}
.hts-ss-switch .hts-ss-switch__track{position:absolute;inset:0;background:var(--hts-border);border-radius:11px;transition:background .18s ease}
.hts-ss-switch .hts-ss-switch__track::after{content:'';position:absolute;width:18px;height:18px;background:#fff;border-radius:50%;top:2px;left:2px;box-shadow:0 1px 3px rgba(0,0,0,.15);transition:transform .18s ease}
.hts-ss-switch input:checked+.hts-ss-switch__track{background:var(--hts-success)}
.hts-ss-switch input:checked+.hts-ss-switch__track::after{transform:translateX(18px)}
.hts-ss-switch input:focus-visible+.hts-ss-switch__track{outline:2px solid var(--hts-accent);outline-offset:2px}
/* Aperçu Google : couleurs volontairement calquées sur la SERP réelle
   (imitation d'un rendu externe, hors palette DS, comme dans le payant). */
.hts-ss-serp{border:1px solid var(--hts-border);border-radius:var(--hts-radius-sm);padding:14px 16px;background:#fff;max-width:600px}
.hts-ss-serp__url{font-size:12px;color:#006621;margin-bottom:2px;font-family:arial,sans-serif}
.hts-ss-serp__title{font-size:18px;line-height:1.3;color:#1a0dab;margin-bottom:3px;font-family:arial,sans-serif;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hts-ss-serp__desc{font-size:13px;line-height:1.5;color:#545454;font-family:arial,sans-serif}
.hts-ss-stat{padding:10px 12px;border-radius:var(--hts-radius-sm);background:var(--hts-surface);border:1px solid var(--hts-border-sub);min-width:120px}
.hts-ss-stat__label{font-size:10px;color:var(--hts-text-3);margin-bottom:2px}
.hts-ss-stat__value{font-size:16px;font-weight:800;color:var(--hts-text);letter-spacing:-.02em}
/* Modules : grille de cartes (pattern du payant), interrupteur à droite. */
.hts-ss-modgrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:12px;margin-top:14px}
.hts-ss-modcard{display:flex;align-items:flex-start;justify-content:space-between;gap:14px;border:1px solid var(--hts-border-sub);border-radius:var(--hts-radius-sm);padding:14px 16px;background:var(--hts-bg);transition:border-color .12s ease}
.hts-ss-modcard:hover{border-color:var(--hts-border)}
.hts-ss-tabsrow{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
/* Sommaire d'onglet : pastilles d'ancres vers les cartes réellement rendues. */
.hts-ss-anchors{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 16px}
.hts-ss-anchor{display:inline-flex;align-items:center;font-size:11px;font-weight:600;padding:5px 12px;border:1px solid var(--hts-border);border-radius:20px;color:var(--hts-text-2);background:var(--hts-bg);text-decoration:none;font-family:var(--hts-font);transition:color .12s ease,border-color .12s ease}
.hts-ss-anchor:hover{border-color:var(--hts-accent);color:var(--hts-accent)}
.hts-ss-form .hts-ds-card{scroll-margin-top:56px}
@media(max-width:782px){.hts-ss-grid,.hts-ss-grid-3,.hts-ss-modgrid{grid-template-columns:1fr}}
HTSCSS;

htsfree_inline_css( $ss_css );
?>

<?php // ── Hero (composant DS, comme le payant) ── ?>
<?php
HTSFree_DS::out( HTSFree_DS::hero(
	__( 'Settings', 'hack-the-seo' ),
	__( 'How your site presents itself to Google, social networks and AI assistants. Your SEO is computed on your own server.', 'hack-the-seo' )
) );
?>

<?php // ── Barre d'onglets (composant DS du payant) + pilule Go Pro séparée ── ?>
<div class="hts-ss-tabsrow" style="margin-top:16px">
	<?php
	$ss_tab_items = array();
	foreach ( $ss_tabs_def as $ss_tid => $ss_tdef ) {
		$ss_tab_items[] = array(
			'id'    => $ss_tid,
			'label' => $ss_tdef['label'],
			'icon'  => $ss_tdef['icon'],
			'badge' => 0,
		);
	}
	HTSFree_DS::out( HTSFree_DS::tab_bar( $ss_tab_items, $ss_tab, admin_url( 'admin.php?page=htsfree-seo-settings&stab=%s' ) ) );
	?>
	<?php if ( $ss_upgrade_url ) : ?>
	<div class="hts-ds-tabs">
		<a href="<?php echo esc_url( $ss_upgrade_url ); ?>" class="hts-ds-tabs__item" style="text-decoration:none">
			<?php HTSFree_DS::out( HTSFree_DS::icon( 'zap', 13, 'var(--hts-geo)', '1.8' ) ); ?>
			<?php esc_html_e( 'See plans', 'hack-the-seo' ); ?>
		</a>
	</div>
	<?php endif; ?>
</div>
<div style="margin-top:24px"></div>

<?php if ( $ss_saved ) : ?>
	<div style="margin-bottom:16px">
		<?php HTSFree_DS::out( HTSFree_DS::alert( esc_html__( 'Settings saved.', 'hack-the-seo' ), 'success' ) ); ?>
	</div>
<?php endif; ?>

<?php if ( '0' === $ss_blog_public ) : ?>
	<div style="margin-bottom:16px">
		<?php
		HTSFree_DS::out( HTSFree_DS::alert(
			sprintf(
				/* translators: %s: link to the WordPress reading settings screen. */
				wp_kses_post( __( '<strong>Your site is invisible to Google.</strong> WordPress is blocking every search engine. Fix this in %s by unchecking "Discourage search engines from indexing this site".', 'hack-the-seo' ) ),
				'<a href="' . esc_url( admin_url( 'options-reading.php' ) ) . '" style="color:inherit;font-weight:700;text-decoration:underline">' . esc_html__( 'Settings → Reading', 'hack-the-seo' ) . '</a>'
			),
			'danger'
		) );
		?>
	</div>
<?php endif; ?>

<?php
// v1.1.19 — Reglages repris de la version Pro : la liste reste consultable ici apres l'avis.
$ss_reprise_html = function_exists( 'htsfree_reglages_repris_html' ) ? htsfree_reglages_repris_html() : '';
if ( '' !== $ss_reprise_html ) :
	?>
	<div style="margin-bottom:16px">
		<?php
		HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS, contenu echappe dans htsfree_reglages_repris_html().
			__( 'Settings taken over from the paid Hack The SEO plugin', 'hack-the-seo' ),
			$ss_reprise_html
		) );
		?>
	</div>
<?php endif; ?>

<?php /* ════════════════════════════════════════════════════════════════════
       * ONGLET 1 — SEO SETTINGS
       * ════════════════════════════════════════════════════════════════ */ ?>
<?php if ( 'seo' === $ss_tab ) : ?>

	<?php
	// Sommaire de l'onglet : mêmes libellés que les titres de cartes (aucune
	// chaîne nouvelle), une ancre par carte réellement rendue.
	$ss_anchors = array(
		'#hts-card-home'   => __( 'Home page', 'hack-the-seo' ),
		'#hts-card-social' => __( 'Social sharing', 'hack-the-seo' ),
	);
	if ( class_exists( 'HTSFree_Schema_Markup' ) ) {
		$ss_anchors['#hts-card-schema'] = __( 'Structured data', 'hack-the-seo' );
	}
	if ( class_exists( 'HTSFree_Breadcrumbs' ) ) {
		$ss_anchors['#hts-card-breadcrumbs'] = __( 'Breadcrumbs', 'hack-the-seo' );
	}
	if ( class_exists( 'HTSFree_Table_Of_Contents' ) ) {
		$ss_anchors['#hts-card-toc'] = __( 'Automatic table of contents', 'hack-the-seo' );
	}
	if ( class_exists( 'HTSFree_Permalinks' ) ) {
		$ss_anchors['#hts-card-permalinks'] = __( 'Archive URLs', 'hack-the-seo' );
	}
	$ss_anchors['#hts-card-advanced'] = __( 'Advanced', 'hack-the-seo' );
	?>
	<nav class="hts-ss-anchors" aria-label="<?php esc_attr_e( 'Jump to a section', 'hack-the-seo' ); ?>">
		<?php foreach ( $ss_anchors as $ss_a_href => $ss_a_label ) : ?>
		<a class="hts-ss-anchor" href="<?php echo esc_url( $ss_a_href ); ?>"><?php echo esc_html( $ss_a_label ); ?></a>
		<?php endforeach; ?>
	</nav>

	<?php if ( $ss_wizard_url && ! empty( $ss_competitors ) ) : ?>
	<div class="hts-ds-card" style="margin-bottom:16px">
		<div class="hts-ds-card__body" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap">
			<div style="flex:1;min-width:240px;font-size:13px;color:var(--hts-text-2);line-height:1.5">
				<?php
				printf(
					/* translators: %s: name of the detected SEO plugin. */
					esc_html__( '%s is active: the import assistant brings over its settings and metadata without overwriting anything, with a preview before it is applied.', 'hack-the-seo' ),
					'<strong>' . esc_html( (string) reset( $ss_competitors ) ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				);
				?>
			</div>
			<a href="<?php echo esc_url( $ss_wizard_url ); ?>" class="hts-ds-btn hts-ds-btn--sm" style="text-decoration:none;flex-shrink:0"><?php esc_html_e( 'Open the import assistant', 'hack-the-seo' ); ?></a>
		</div>
	</div>
	<?php endif; ?>

	<form method="post" action="" class="hts-ss-form">
		<?php wp_nonce_field( $ss_action ); ?>
		<input type="hidden" name="<?php echo esc_attr( $ss_action ); ?>" value="1">
		<input type="hidden" name="stab" value="seo">

		<?php // ══════════ PAGE D'ACCUEIL + APERÇU GOOGLE ══════════ ?>
		<div class="hts-ds-card" id="hts-card-home" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Home page', 'hack-the-seo' ),
					__( 'What Google shows when someone searches for your brand.', 'hack-the-seo' )
				) );
				if ( ! $ss_mod_on['htsfree_module_meta_tags'] && class_exists( 'HTSFree_Meta_Tags' ) ) {
					echo '<div style="margin-bottom:14px">';
					HTSFree_DS::out( HTSFree_DS::alert( esc_html( $ss_module_off_notice ), 'warning' ) );
					echo '</div>';
				}
				?>
				<div class="hts-ss-field">
					<label class="hts-ss-label" for="htsfree_home_title"><?php esc_html_e( 'Home page title', 'hack-the-seo' ); ?></label>
					<?php // Input direct : HTS_DS::input ne laisse passer que les attributs data-*, or maxlength est requis ici. ?>
					<input type="text" id="htsfree_home_title" name="htsfree_home_title" class="hts-ds-input" maxlength="70" value="<?php echo esc_attr( $ss_home_title ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" style="width:100%">
					<div class="hts-ss-hint">
						<span id="hts-ss-title-count"><?php echo esc_html( (string) $ss_title_len ); ?></span>/70
						&middot; <?php esc_html_e( 'Recommended: 50 to 60 characters. Leave empty to use the site name.', 'hack-the-seo' ); ?>
					</div>
				</div>
				<div class="hts-ss-field">
					<label class="hts-ss-label" for="htsfree_home_description"><?php esc_html_e( 'Home page description', 'hack-the-seo' ); ?></label>
					<textarea id="htsfree_home_description" name="htsfree_home_description" rows="3" maxlength="320" class="hts-ds-input" style="width:100%;resize:vertical"><?php echo esc_textarea( $ss_home_desc ); ?></textarea>
					<div class="hts-ss-hint">
						<span id="hts-ss-desc-count"><?php echo esc_html( (string) $ss_desc_len ); ?></span>/320
						&middot; <?php esc_html_e( 'Recommended: 120 to 160 characters. This is the text below the title in search results.', 'hack-the-seo' ); ?>
					</div>
				</div>
				<div class="hts-ss-field">
					<span class="hts-ss-label"><?php esc_html_e( 'Title separator', 'hack-the-seo' ); ?></span>
					<div style="display:flex;gap:8px;flex-wrap:wrap">
						<?php foreach ( array( '—', '–', '-', '|', '•', '·', '»', '/' ) as $ss_s ) : ?>
						<label class="hts-ss-sep-btn<?php echo $ss_s === $ss_sep_cur ? ' active' : ''; ?>">
							<input type="radio" name="htsfree_title_separator" value="<?php echo esc_attr( $ss_s ); ?>" <?php checked( $ss_s, $ss_sep_cur ); ?> style="display:none">
							<?php echo esc_html( $ss_s ); ?>
						</label>
						<?php endforeach; ?>
					</div>
					<div class="hts-ss-hint">
						<?php
						printf(
							/* translators: %s: example of a page title using the separator. */
							esc_html__( 'Preview: %s', 'hack-the-seo' ),
							'<span id="hts-ss-sep-preview" style="font-family:var(--hts-mono)">' . esc_html( __( 'Page title', 'hack-the-seo' ) . ' ' . $ss_sep_cur . ' ' . get_bloginfo( 'name' ) ) . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						);
						?>
					</div>
				</div>

				<?php // Aperçu SERP live (pattern du payant, recalculé à la frappe). ?>
				<div class="hts-ss-field" style="margin-bottom:0">
					<span class="hts-ss-label"><?php esc_html_e( 'Google preview', 'hack-the-seo' ); ?></span>
					<div class="hts-ss-serp">
						<div class="hts-ss-serp__url"><?php echo esc_html( preg_replace( '#^https?://#', '', untrailingslashit( home_url() ) ) ); ?></div>
						<div class="hts-ss-serp__title" id="hts-ss-serp-title"><?php echo esc_html( '' !== $ss_home_title ? $ss_home_title : get_bloginfo( 'name' ) ); ?></div>
						<div class="hts-ss-serp__desc" id="hts-ss-serp-desc"><?php echo esc_html( '' !== $ss_home_desc ? $ss_home_desc : ( get_bloginfo( 'description' ) ? get_bloginfo( 'description' ) : __( 'Google will pick an excerpt from your page.', 'hack-the-seo' ) ) ); ?></div>
					</div>
				</div>
			</div>
		</div>

		<?php // ══════════ RÉSEAUX SOCIAUX + PROFILS (sameAs) ══════════ ?>
		<div class="hts-ds-card" id="hts-card-social" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Social sharing', 'hack-the-seo' ),
					__( 'The preview shown when one of your links is shared.', 'hack-the-seo' )
				) );
				?>
				<div class="hts-ss-grid">
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="htsfree_twitter_handle"><?php esc_html_e( 'X (Twitter) account', 'hack-the-seo' ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::input(
							array(
								'type'        => 'text',
								'id'          => 'htsfree_twitter_handle',
								'name'        => 'htsfree_twitter_handle',
								'value'       => esc_attr( $ss_twitter ),
								'placeholder' => 'yourhandle',
								'style'       => 'width:100%',
							)
						) );
						?>
						<div class="hts-ss-hint"><?php esc_html_e( 'Without the @ sign.', 'hack-the-seo' ); ?></div>
					</div>
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="htsfree_og_default_image"><?php esc_html_e( 'Default sharing image', 'hack-the-seo' ); ?></label>
						<div style="display:flex;gap:8px;align-items:flex-start">
							<div style="flex:1">
								<?php
								HTSFree_DS::out( HTSFree_DS::input(
									array(
										'type'        => 'url',
										'id'          => 'htsfree_og_default_image',
										'name'        => 'htsfree_og_default_image',
										'value'       => esc_attr( $ss_og_image ),
										'placeholder' => 'https://…',
										'style'       => 'width:100%',
									)
								) );
								?>
							</div>
							<?php
							HTSFree_DS::out( HTSFree_DS::button(
								__( 'Choose', 'hack-the-seo' ),
								'default',
								'sm',
								array(
									'type' => 'button',
									'id'   => 'hts-ss-og-pick',
								)
							) );
							?>
						</div>
						<div class="hts-ss-hint"><?php esc_html_e( 'Used when the page has no featured image. 1200 × 630 px.', 'hack-the-seo' ); ?></div>
						<?php if ( '' !== $ss_og_image ) : ?>
						<div style="margin-top:8px">
							<img src="<?php echo esc_url( $ss_og_image ); ?>" alt="" style="max-width:180px;max-height:95px;border-radius:var(--hts-radius-sm);border:1px solid var(--hts-border);object-fit:cover">
						</div>
						<?php endif; ?>
					</div>
				</div>

				<hr style="border:none;border-top:1px solid var(--hts-border-sub);margin:6px 0 16px">
				<div style="font-size:12px;font-weight:600;color:var(--hts-text);margin-bottom:4px"><?php esc_html_e( 'Social profiles', 'hack-the-seo' ); ?></div>
				<div class="hts-ss-hint" style="margin:0 0 12px"><?php esc_html_e( 'Linked to your Organization markup (sameAs): it helps Google and AI assistants connect your site to your official accounts.', 'hack-the-seo' ); ?></div>
				<div class="hts-ss-grid">
					<?php foreach ( $ss_social_keys as $ss_sp => $ss_sp_label ) : ?>
					<div class="hts-ss-field" style="margin-bottom:8px">
						<label class="hts-ss-label" for="social_<?php echo esc_attr( $ss_sp ); ?>"><?php echo esc_html( $ss_sp_label ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::input(
							array(
								'type'        => 'url',
								'id'          => 'social_' . $ss_sp,
								'name'        => 'social_' . $ss_sp,
								'value'       => esc_attr( (string) ( $ss_social_cur[ $ss_sp ] ?? '' ) ),
								'placeholder' => 'https://…',
								'style'       => 'width:100%',
							)
						) );
						?>
					</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>

		<?php // ══════════ SCHEMA ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Schema_Markup' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-schema" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Structured data', 'hack-the-seo' ),
					__( 'The markup that lets Google and AI assistants understand your pages. Each type is only added when the page qualifies.', 'hack-the-seo' )
				) );
				if ( ! $ss_mod_on['htsfree_module_schema'] ) {
					echo '<div style="margin-bottom:14px">';
					HTSFree_DS::out( HTSFree_DS::alert( esc_html( $ss_module_off_notice ), 'warning' ) );
					echo '</div>';
				}
				?>
				<?php // Marqueur : permet de tout décocher (contrairement à l'ancien écran). ?>
				<input type="hidden" name="hts_schema_auto_present" value="1">
				<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px;margin-bottom:16px">
					<?php foreach ( $ss_schema_types as $ss_sk => $ss_sl ) : ?>
					<label class="hts-ss-check hts-ss-tile">
						<input type="checkbox" name="schema_auto[]" value="<?php echo esc_attr( $ss_sk ); ?>" <?php checked( ! empty( $ss_schema_auto[ $ss_sk ] ) && '0' !== $ss_schema_auto[ $ss_sk ] ); ?>>
						<span>
							<?php echo esc_html( $ss_sl[0] ); ?>
							<span style="display:block;font-size:10px;color:var(--hts-text-3);font-family:var(--hts-mono)"><?php echo esc_html( $ss_sl[1] ); ?></span>
						</span>
					</label>
					<?php endforeach; ?>
				</div>

				<div class="hts-ss-field" style="max-width:320px">
					<label class="hts-ss-label" for="htsfree_schema_local_subtype"><?php esc_html_e( 'Business type', 'hack-the-seo' ); ?></label>
					<?php
					HTSFree_DS::out( HTSFree_DS::select(
						$ss_local_subs,
						$ss_local_subtype,
						array(
							'id'    => 'htsfree_schema_local_subtype',
							'name'  => 'htsfree_schema_local_subtype',
							'style' => 'width:100%',
						)
					) );
					?>
					<div class="hts-ss-hint"><?php esc_html_e( 'Used if "Local business" is checked above.', 'hack-the-seo' ); ?></div>
				</div>

				<div class="hts-ss-grid">
					<?php
					$ss_local_fields = array(
						'name'          => array( __( 'Business name', 'hack-the-seo' ), 'text' ),
						'phone'         => array( __( 'Phone', 'hack-the-seo' ), 'text' ),
						'address'       => array( __( 'Address', 'hack-the-seo' ), 'text' ),
						'city'          => array( __( 'City', 'hack-the-seo' ), 'text' ),
						'postal_code'   => array( __( 'Postal code', 'hack-the-seo' ), 'text' ),
						'country'       => array( __( 'Country', 'hack-the-seo' ), 'text' ),
						'email'         => array( __( 'Email', 'hack-the-seo' ), 'email' ),
						'url'           => array( __( 'Website', 'hack-the-seo' ), 'url' ),
						'price_range'   => array( __( 'Price range', 'hack-the-seo' ), 'text' ),
						'opening_hours' => array( __( 'Opening hours', 'hack-the-seo' ), 'text' ),
					);
					foreach ( $ss_local_fields as $ss_lk => $ss_lf ) :
						?>
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="local_<?php echo esc_attr( $ss_lk ); ?>"><?php echo esc_html( $ss_lf[0] ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::input(
							array(
								'type'  => $ss_lf[1],
								'id'    => 'local_' . $ss_lk,
								'name'  => 'local_' . $ss_lk,
								'value' => esc_attr( (string) ( $ss_local[ $ss_lk ] ?? '' ) ),
								'style' => 'width:100%',
							)
						) );
						?>
					</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ IDENTITE DE L'ENTREPRISE (v1.1.15) ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Schema_Markup' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-organization" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Business identity', 'hack-the-seo' ),
					__( 'Helps Google and AI assistants recognise your business without confusing it with another one. Used in your structured data and in your llms.txt.', 'hack-the-seo' )
				) );
				?>
				<input type="hidden" name="htsfree_org_present" value="1">
				<div class="hts-ss-grid">
					<?php
					$ss_org_fields = array(
						'legal_name'      => array( __( 'Legal name', 'hack-the-seo' ), '', '' ),
						'alternate_names' => array( __( 'Other brand names (comma-separated)', 'hack-the-seo' ), '', '' ),
						'company_id'      => array( __( 'Company registration number (SIREN or SIRET in France)', 'hack-the-seo' ), '123 456 789', __( 'A French SIREN also adds a link to your official record on annuaire-entreprises.data.gouv.fr.', 'hack-the-seo' ) ),
						'vat_id'          => array( __( 'VAT number', 'hack-the-seo' ), 'FR12123456789', '' ),
						'founding_date'   => array( __( 'Founding year', 'hack-the-seo' ), '2015', '' ),
						'slogan'          => array( __( 'Tagline', 'hack-the-seo' ), '', '' ),
						'wikidata'        => array( __( 'Wikidata page (if it exists)', 'hack-the-seo' ), 'https://www.wikidata.org/wiki/Q123456', '' ),
						'founders'        => array( __( 'Founders (comma-separated)', 'hack-the-seo' ), 'Jane Doe | https://www.linkedin.com/in/...', '' ),
						'knows_about'     => array( __( 'Areas of expertise (comma-separated)', 'hack-the-seo' ), 'SEO | https://en.wikipedia.org/wiki/Search_engine_optimization', __( 'Add the Wikipedia page after a vertical bar to remove any ambiguity.', 'hack-the-seo' ) ),
					);
					foreach ( $ss_org_fields as $ss_ok => $ss_of ) :
						$ss_ov = $ss_org[ $ss_ok ];
						$ss_ov = is_array( $ss_ov ) ? implode( ', ', $ss_ov ) : (string) $ss_ov;
						?>
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="org_<?php echo esc_attr( $ss_ok ); ?>"><?php echo esc_html( $ss_of[0] ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::input(
							array(
								'type'        => 'text',
								'id'          => 'org_' . $ss_ok,
								'name'        => 'org_' . $ss_ok,
								// HTSFree_DS::input() echappe deja : pas d'esc_attr() ici (double echappement).
								'value'       => $ss_ov,
								'placeholder' => $ss_of[1],
								'style'       => 'width:100%',
							)
						) );
						if ( '' !== $ss_of[2] ) :
							?>
						<div class="hts-ss-hint"><?php echo esc_html( $ss_of[2] ); ?></div>
						<?php endif; ?>
					</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ EXPLORER AVEC L'IA (v1.1.15) ══════════ ?>
		<?php if ( class_exists( 'HTSFree_AI_Explore' ) ) : ?>
		<?php $ss_ax = HTSFree_AI_Explore::settings(); ?>
		<div class="hts-ds-card" id="hts-card-ai-explore" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Explore with AI', 'hack-the-seo' ),
					sprintf(
						/* translators: %s: the [htsfree_ai_explore] shortcode. */
						__( 'Buttons that open your article in ChatGPT, Claude, Perplexity or Google AI Mode, with a ready-made request to summarise it and cite your site. Add the "Explore with AI" block or the %s shortcode wherever you want, or insert the buttons on every post below.', 'hack-the-seo' ),
						'[htsfree_ai_explore]'
					)
				) );
				?>
				<input type="hidden" name="htsfree_aiexp_present" value="1">
				<label class="hts-ss-check" style="margin-bottom:10px">
					<input type="checkbox" name="aiexp_auto" value="1" <?php checked( '1', $ss_ax['auto'] ); ?>>
					<span><?php esc_html_e( 'Show the buttons on every post automatically', 'hack-the-seo' ); ?></span>
				</label>
				<div class="hts-ss-grid">
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="aiexp_position"><?php esc_html_e( 'Position', 'hack-the-seo' ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::select(
							array(
								'after'  => __( 'After the content', 'hack-the-seo' ),
								'before' => __( 'Before the content', 'hack-the-seo' ),
							),
							$ss_ax['position'],
							array(
								'id'    => 'aiexp_position',
								'name'  => 'aiexp_position',
								'style' => 'width:100%',
							)
						) );
						?>
					</div>
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="aiexp_title"><?php esc_html_e( 'Heading', 'hack-the-seo' ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::input(
							array(
								'type'        => 'text',
								'id'          => 'aiexp_title',
								'name'        => 'aiexp_title',
								'value'       => $ss_ax['title'],
								'placeholder' => __( 'Explore with AI', 'hack-the-seo' ),
								'style'       => 'width:100%',
							)
						) );
						?>
					</div>
				</div>
				<div class="hts-ss-label" style="margin-top:10px"><?php esc_html_e( 'Assistants offered', 'hack-the-seo' ); ?></div>
				<div class="hts-ss-grid-3">
					<?php foreach ( HTSFree_AI_Explore::services() as $ss_ax_k => $ss_ax_s ) : ?>
					<label class="hts-ss-check hts-ss-tile">
						<input type="checkbox" name="aiexp_services[]" value="<?php echo esc_attr( $ss_ax_k ); ?>" <?php checked( in_array( $ss_ax_k, $ss_ax['services'], true ) ); ?>>
						<span><?php echo esc_html( $ss_ax_s[0] ); ?></span>
					</label>
					<?php endforeach; ?>
				</div>
				<label class="hts-ss-check" style="margin-top:12px">
					<input type="checkbox" name="aiexp_credit" value="1" <?php checked( '1', $ss_ax['credit'] ); ?>>
					<span><?php esc_html_e( 'Show a small "Generated by Hack The SEO" line under the buttons (off by default)', 'hack-the-seo' ); ?></span>
				</label>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ FIL D'ARIANE ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Breadcrumbs' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-breadcrumbs" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Breadcrumbs', 'hack-the-seo' ),
					__( 'The navigation path displayed at the top of your pages.', 'hack-the-seo' )
				) );
				if ( ! $ss_mod_on['htsfree_module_breadcrumbs'] ) {
					echo '<div style="margin-bottom:14px">';
					HTSFree_DS::out( HTSFree_DS::alert( esc_html( $ss_module_off_notice ), 'warning' ) );
					echo '</div>';
				}
				?>
				<div class="hts-ss-grid-3">
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="bc_separator"><?php esc_html_e( 'Separator', 'hack-the-seo' ); ?></label>
						<?php
						$ss_bc_sep_choix = array();
						foreach ( $ss_bc_sep_map as $ss_bc_k => $ss_bc_v ) {
							$ss_bc_sep_choix[ $ss_bc_k ] = trim( $ss_bc_v );
						}
						$ss_bc_sep_actif = array_search( (string) $ss_bc_cur['separator'], $ss_bc_sep_map, true );
						HTSFree_DS::out( HTSFree_DS::select(
							$ss_bc_sep_choix,
							false !== $ss_bc_sep_actif ? $ss_bc_sep_actif : 'rsaquo',
							array(
								'id'    => 'bc_separator',
								'name'  => 'bc_separator',
								'style' => 'width:100%',
							)
						) );
						?>
					</div>
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="bc_home_label"><?php esc_html_e( 'Home label', 'hack-the-seo' ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::input(
							array(
								'type'  => 'text',
								'id'    => 'bc_home_label',
								'name'  => 'bc_home_label',
								'value' => esc_attr( (string) $ss_bc_cur['home_label'] ),
								'style' => 'width:100%',
							)
						) );
						?>
					</div>
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="bc_max_chars"><?php esc_html_e( 'Max. title length', 'hack-the-seo' ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::input(
							array(
								'type'  => 'number',
								'id'    => 'bc_max_chars',
								'name'  => 'bc_max_chars',
								'value' => (int) $ss_bc_cur['max_title_chars'],
								'style' => 'width:100%',
							)
						) );
						?>
					</div>
				</div>
				<div class="hts-ss-hint">
					<?php
					printf(
						/* translators: 1: shortcode, 2: PHP function call. */
						esc_html__( 'Manual insertion: %1$s in content, or %2$s in a theme.', 'hack-the-seo' ),
						'<code class="hts-ds-code">[htsfree_breadcrumbs]</code>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						'<code class="hts-ds-code">&lt;?php htsfree_breadcrumbs(); ?&gt;</code>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					);
					?>
				</div>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ SOMMAIRE ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Table_Of_Contents' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-toc" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Automatic table of contents', 'hack-the-seo' ),
					__( 'Added at the top of your posts, built from their headings.', 'hack-the-seo' )
				) );
				if ( ! $ss_mod_on['htsfree_module_toc'] ) {
					echo '<div style="margin-bottom:14px">';
					HTSFree_DS::out( HTSFree_DS::alert( esc_html( $ss_module_off_notice ), 'warning' ) );
					echo '</div>';
				}
				?>
				<div class="hts-ss-grid-3">
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="htsfree_toc_depth"><?php esc_html_e( 'Heading levels', 'hack-the-seo' ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::select(
							array(
								'h2'   => __( 'Main headings (H2)', 'hack-the-seo' ),
								'h2h3' => __( 'Headings and subheadings (H2 and H3)', 'hack-the-seo' ),
							),
							in_array( $ss_toc_depth, array( 'h2', 'h2h3' ), true ) ? $ss_toc_depth : 'h2h3',
							array(
								'id'    => 'htsfree_toc_depth',
								'name'  => 'htsfree_toc_depth',
								'style' => 'width:100%',
							)
						) );
						?>
					</div>
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="htsfree_toc_style"><?php esc_html_e( 'Appearance', 'hack-the-seo' ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::select(
							array(
								'hts'     => __( 'Hack The SEO style', 'hack-the-seo' ),
								'minimal' => __( 'Minimal: inherits from the theme', 'hack-the-seo' ),
							),
							in_array( $ss_toc_style, array( 'hts', 'minimal' ), true ) ? $ss_toc_style : 'hts',
							array(
								'id'    => 'htsfree_toc_style',
								'name'  => 'htsfree_toc_style',
								'style' => 'width:100%',
							)
						) );
						?>
					</div>
					<div class="hts-ss-field">
						<label class="hts-ss-label" for="htsfree_toc_min"><?php esc_html_e( 'Minimum headings', 'hack-the-seo' ); ?></label>
						<?php
						HTSFree_DS::out( HTSFree_DS::input(
							array(
								'type'  => 'number',
								'id'    => 'htsfree_toc_min',
								'name'  => 'htsfree_toc_min',
								'value' => $ss_toc_min,
								'style' => 'width:100%',
							)
						) );
						?>
						<div class="hts-ss-hint"><?php esc_html_e( 'Between 2 and 20. Below this number of headings, no table of contents is added.', 'hack-the-seo' ); ?></div>
					</div>
				</div>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ PERMALIENS ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Permalinks' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-permalinks" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Archive URLs', 'hack-the-seo' ),
					__( 'Shortens your category and tag URLs. Old addresses are redirected, no link is broken.', 'hack-the-seo' )
				) );
				?>
				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_strip_category_base" value="1" <?php checked( '1' === (string) get_option( 'htsfree_strip_category_base', '0' ) ); ?>>
					<span>
						<?php esc_html_e( 'Remove /category/ from category URLs', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px;font-family:var(--hts-mono)"><?php echo esc_html( '/category/recettes/ → /recettes/' ); ?></span>
					</span>
				</label>
				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_strip_tag_base" value="1" <?php checked( '1' === (string) get_option( 'htsfree_strip_tag_base', '0' ) ); ?>>
					<span>
						<?php esc_html_e( 'Remove /tag/ from tag URLs', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px;font-family:var(--hts-mono)"><?php echo esc_html( '/tag/vegan/ → /vegan/' ); ?></span>
					</span>
				</label>
				<?php if ( class_exists( 'WooCommerce' ) ) : ?>
				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_woo_strip_category_base" value="1" <?php checked( '1' === (string) get_option( 'htsfree_woo_strip_category_base', '0' ) ); ?>>
					<span>
						<?php esc_html_e( 'Remove /product-category/ from WooCommerce categories', 'hack-the-seo' ); ?>
					</span>
				</label>
				<?php
				// v1.1.19 — Adresses de la boutique : les bases reelles, ou les changer, leurs effets,
				// et le retrait de la base des fiches produit (eteint par defaut).
				$ss_wc_liens   = function_exists( 'wc_get_permalink_structure' ) ? wc_get_permalink_structure() : array();
				$ss_base_prod  = '/' . trim( (string) ( $ss_wc_liens['product_base'] ?? 'product' ), '/' ) . '/';
				$ss_base_cat   = '/' . trim( (string) ( $ss_wc_liens['category_base'] ?? 'product-category' ), '/' ) . '/';
				$ss_base_fiche = HTSFree_Permalinks::base_fiche_simple();
				$ss_fiches_on  = '1' === (string) get_option( 'htsfree_woo_strip_product_base', '0' );
				$ss_rapport    = get_option( 'htsfree_fiches_courtes_rapport', array() );
				?>
				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_woo_strip_product_base" value="1" <?php checked( $ss_fiches_on ); ?> <?php disabled( '' === $ss_base_fiche && ! $ss_fiches_on ); ?>>
					<span>
						<?php esc_html_e( 'Remove the base from product URLs', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px;font-family:var(--hts-mono)"><?php echo esc_html( $ss_base_prod . 'my-product/ → /my-product/' ); ?></span>
					</span>
				</label>
				<div class="hts-ss-hint">
					<?php esc_html_e( 'Off by default. Before switching on, every product is checked: if a page, a post or a category already uses the short address, that product keeps its base. Old addresses are redirected (301), then a few products are opened to confirm they answer. If one does not, the option switches itself back off.', 'hack-the-seo' ); ?>
				</div>
				<?php if ( '' === $ss_base_fiche ) : ?>
					<div class="hts-ss-hint">
						<?php
						/* translators: %s: the WooCommerce product base, e.g. /shop/%product_cat%/ */
						echo esc_html( sprintf( __( 'Not available with your product base %s: it contains a variable or several folders. Choose a simple base in Settings > Permalinks to use this option.', 'hack-the-seo' ), $ss_base_prod ) );
						?>
					</div>
				<?php endif; ?>
				<?php
				if ( $ss_fiches_on && is_array( $ss_rapport ) && ! empty( $ss_rapport['date'] ) ) {
					$ss_r_txt = sprintf(
						/* translators: 1: number of products with a short URL, 2: number of products keeping their base. */
						esc_html__( 'Last check: %1$d products use the short address, %2$d keep their base because the short address is already taken.', 'hack-the-seo' ),
						(int) $ss_rapport['courtes'],
						(int) $ss_rapport['gardees']
					);
					foreach ( (array) ( $ss_rapport['exemples_gardees'] ?? array() ) as $ss_g ) {
						$ss_r_txt .= '<br>• ' . esc_html( '/' . rawurldecode( (string) $ss_g['slug'] ) . '/ : ' . (string) $ss_g['fiche'] . ' ← ' . ( 'route' === $ss_g['type'] ? __( 'address reserved by WordPress or another plugin', 'hack-the-seo' ) : (string) $ss_g['nom'] ) );
					}
					if ( 'non_verifie' === ( $ss_rapport['etat'] ?? '' ) ) {
						$ss_r_txt .= '<br>' . esc_html__( 'Your server does not allow the site to open its own pages: open one of your products to check it answers.', 'hack-the-seo' );
					}
					HTSFree_DS::out( '<div style="margin-top:8px">' . HTSFree_DS::alert( $ss_r_txt, 'info' ) . '</div>' );
				} elseif ( ! $ss_fiches_on && is_array( $ss_rapport ) && 'annule' === ( $ss_rapport['etat'] ?? '' ) ) {
					$ss_r_txt = esc_html__( 'The option switched itself back off: after switching on, these checks failed, so nothing was changed on your product addresses.', 'hack-the-seo' );
					foreach ( (array) ( $ss_rapport['controles'] ?? array() ) as $ss_c ) {
						if ( empty( $ss_c['ok'] ) && ! empty( $ss_c['code'] ) ) {
							/* translators: 1: URL, 2: HTTP code received, 3: HTTP code expected. */
							$ss_r_txt .= '<br>• ' . esc_html( sprintf( __( '%1$s answered %2$d instead of %3$d', 'hack-the-seo' ), (string) $ss_c['url'], (int) $ss_c['code'], (int) $ss_c['attendu'] ) );
						}
					}
					HTSFree_DS::out( '<div style="margin-top:8px">' . HTSFree_DS::alert( $ss_r_txt, 'warning' ) . '</div>' );
				}
				?>
				<div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--hts-border)">
					<div class="hts-ds-section-title"><?php esc_html_e( 'Shop addresses', 'hack-the-seo' ); ?></div>
					<div class="hts-ss-hint" style="font-size:12px">
						<?php
						/* translators: 1: product base, 2: product category base. */
						echo esc_html( sprintf( __( 'Your products live under %1$s and your product categories under %2$s. You choose these bases in Settings > Permalinks, in the WooCommerce “Product permalinks” section.', 'hack-the-seo' ), $ss_base_prod, $ss_base_cat ) );
						?>
						<a href="<?php echo esc_url( admin_url( 'options-permalink.php' ) ); ?>"><?php esc_html_e( 'Open Settings > Permalinks', 'hack-the-seo' ); ?></a>
					</div>
					<div class="hts-ss-hint" style="font-size:12px">
						<?php esc_html_e( 'Changing a base changes the address of every product or category. WordPress redirects the old product addresses, but not the old category addresses: they answer “page not found”. Change a base once, early, and check a few pages afterwards.', 'hack-the-seo' ); ?>
					</div>
				</div>
				<?php endif; ?>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ AVANCÉ ══════════ ?>
		<div class="hts-ds-card" id="hts-card-advanced" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Advanced', 'hack-the-seo' ),
					__( 'Only turn these on if you know why.', 'hack-the-seo' )
				) );
				?>
				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_hreflang" value="1" <?php checked( $ss_hreflang ); ?>>
					<span>
						<?php esc_html_e( 'hreflang tags', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'For multilingual sites: links translations to each other. Without a multilingual plugin, it has no effect.', 'hack-the-seo' ); ?></span>
					</span>
				</label>
				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_rel_prev_next" value="1" <?php checked( $ss_prevnext ); ?>>
					<span>
						<?php esc_html_e( 'rel=prev / rel=next tags', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Links the pages of a paginated series. Google no longer uses them, other search engines still do.', 'hack-the-seo' ); ?></span>
					</span>
				</label>
			</div>
		</div>

		<div class="hts-ss-savebar">
			<button type="submit" class="hts-ds-btn hts-ds-btn--primary hts-ds-btn--lg"><?php esc_html_e( 'Save settings', 'hack-the-seo' ); ?></button>
			<span class="hts-ss-dirty"><?php esc_html_e( 'Unsaved changes', 'hack-the-seo' ); ?></span>
			<span style="font-size:12px;color:var(--hts-text-3)"><?php esc_html_e( 'Settings take effect immediately on your site.', 'hack-the-seo' ); ?></span>
		</div>
	</form>
<?php endif; ?>

<?php /* ════════════════════════════════════════════════════════════════════
       * ONGLET 2 — INDEXING
       * ════════════════════════════════════════════════════════════════ */ ?>
<?php if ( 'indexing' === $ss_tab ) : ?>
	<?php
	$ss_anchors = array();
	if ( class_exists( 'HTSFree_Sitemap' ) ) {
		$ss_anchors['#hts-card-sitemap'] = __( 'XML sitemap', 'hack-the-seo' );
	}
	if ( class_exists( 'HTSFree_Robots' ) ) {
		$ss_anchors['#hts-card-archives']  = __( 'Archive indexing', 'hack-the-seo' );
		$ss_anchors['#hts-card-robotstxt'] = __( 'robots.txt file', 'hack-the-seo' );
	}
	if ( class_exists( 'HTSFree_IndexNow' ) ) {
		$ss_anchors['#hts-card-indexnow'] = __( 'IndexNow', 'hack-the-seo' );
	}
	?>
	<?php if ( ! empty( $ss_anchors ) ) : ?>
	<nav class="hts-ss-anchors" aria-label="<?php esc_attr_e( 'Jump to a section', 'hack-the-seo' ); ?>">
		<?php foreach ( $ss_anchors as $ss_a_href => $ss_a_label ) : ?>
		<a class="hts-ss-anchor" href="<?php echo esc_url( $ss_a_href ); ?>"><?php echo esc_html( $ss_a_label ); ?></a>
		<?php endforeach; ?>
	</nav>
	<?php endif; ?>
	<form method="post" action="" class="hts-ss-form">
		<?php wp_nonce_field( $ss_action ); ?>
		<input type="hidden" name="<?php echo esc_attr( $ss_action ); ?>" value="1">
		<input type="hidden" name="stab" value="indexing">

		<?php // ══════════ SITEMAP ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Sitemap' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-sitemap" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
					<div style="flex:1;min-width:220px">
						<?php
						HTSFree_DS::out( HTSFree_DS::section_title(
							__( 'XML sitemap', 'hack-the-seo' ),
							__( 'The list of your pages, served to search engines.', 'hack-the-seo' )
						) );
						?>
					</div>
					<a href="<?php echo esc_url( home_url( '/sitemap.xml' ) ); ?>" target="_blank" rel="noopener" style="font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none;flex-shrink:0"><?php esc_html_e( 'View sitemap', 'hack-the-seo' ); ?></a>
				</div>

				<?php if ( ! $ss_mod_on['htsfree_module_sitemap'] ) : ?>
					<div style="margin-bottom:14px">
						<?php HTSFree_DS::out( HTSFree_DS::alert( esc_html( $ss_module_off_notice ), 'warning' ) ); ?>
					</div>
				<?php endif; ?>

				<?php // Barre d'état réelle (pattern « stats bar » du payant). ?>
				<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px">
					<div class="hts-ss-stat">
						<div class="hts-ss-stat__label"><?php esc_html_e( 'Last generated', 'hack-the-seo' ); ?></div>
						<div class="hts-ss-stat__value" style="font-size:13px">
							<?php echo $ss_sm_last ? esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ss_sm_last ) ) : esc_html__( 'Never', 'hack-the-seo' ); ?>
						</div>
					</div>
					<div class="hts-ss-stat">
						<div class="hts-ss-stat__label"><?php esc_html_e( 'URLs listed', 'hack-the-seo' ); ?></div>
						<div class="hts-ss-stat__value"><?php echo esc_html( number_format_i18n( $ss_sm_total ) ); ?></div>
					</div>
					<?php if ( $ss_sm_stale && $ss_mod_on['htsfree_module_sitemap'] ) : ?>
					<div class="hts-ss-stat" style="background:var(--hts-caution-bg)">
						<div class="hts-ss-stat__label"><?php esc_html_e( 'Status', 'hack-the-seo' ); ?></div>
						<div class="hts-ss-stat__value" style="font-size:13px;color:var(--hts-caution)"><?php esc_html_e( 'Older than 7 days', 'hack-the-seo' ); ?></div>
					</div>
					<?php endif; ?>
				</div>

				<label class="hts-ss-check">
					<input type="checkbox" name="sitemap_enabled" value="1" <?php checked( ! empty( $ss_sm_settings['enabled'] ) ); ?>>
					<span><?php esc_html_e( 'Generate the XML sitemap', 'hack-the-seo' ); ?></span>
				</label>
				<label class="hts-ss-check">
					<input type="checkbox" name="sitemap_disable_wp" value="1" <?php checked( ! empty( $ss_sm_settings['disable_wp_sitemaps'] ) ); ?>>
					<span>
						<?php esc_html_e( 'Disable the built-in WordPress sitemap', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Avoids having two competing sitemaps on the same site.', 'hack-the-seo' ); ?></span>
					</span>
				</label>
				<label class="hts-ss-check">
					<input type="checkbox" name="sitemap_image" value="1" <?php checked( ! empty( $ss_sm_settings['image_sitemap'] ) ); ?>>
					<span><?php esc_html_e( 'Include images', 'hack-the-seo' ); ?></span>
				</label>
				<label class="hts-ss-check">
					<input type="checkbox" name="sitemap_taxonomy" value="1" <?php checked( ! empty( $ss_sm_settings['taxonomy_sitemap'] ) ); ?>>
					<span><?php esc_html_e( 'Include categories and tags', 'hack-the-seo' ); ?></span>
				</label>
				<label class="hts-ss-check" style="border-bottom:1px solid var(--hts-border-sub);padding-bottom:11px;margin-bottom:14px">
					<input type="checkbox" name="sitemap_exclude_noindex" value="1" <?php checked( ! empty( $ss_sm_settings['exclude_noindex'] ) ); ?>>
					<span>
						<?php esc_html_e( 'Exclude noindex pages', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Recommended: a page that may not be indexed has no place in the sitemap.', 'hack-the-seo' ); ?></span>
					</span>
				</label>

				<div class="hts-ss-field">
					<span class="hts-ss-label"><?php esc_html_e( 'Content types included', 'hack-the-seo' ); ?></span>
					<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:8px">
						<?php
						$ss_pts = get_post_types( array( 'public' => true ), 'objects' );
						unset( $ss_pts['attachment'] );
						foreach ( $ss_pts as $ss_pt ) :
							?>
						<label class="hts-ss-check hts-ss-tile">
							<input type="checkbox" name="sitemap_post_types[]" value="<?php echo esc_attr( $ss_pt->name ); ?>" <?php checked( in_array( $ss_pt->name, $ss_sm_types, true ) ); ?>>
							<span><?php echo esc_html( $ss_pt->labels->name ); ?></span>
						</label>
						<?php endforeach; ?>
					</div>
				</div>

				<div class="hts-ss-field" style="max-width:260px">
					<label class="hts-ss-label" for="sitemap_max_urls"><?php esc_html_e( 'URLs per file', 'hack-the-seo' ); ?></label>
					<?php
					HTSFree_DS::out( HTSFree_DS::input(
						array(
							'type'  => 'number',
							'id'    => 'sitemap_max_urls',
							'name'  => 'sitemap_max_urls',
							'value' => (int) ( $ss_sm_settings['max_urls_per_sitemap'] ?? 1000 ),
							'style' => 'width:100%',
						)
					) );
					?>
					<div class="hts-ss-hint"><?php esc_html_e( 'Between 100 and 50,000. On shared hosting, a low value avoids timeouts.', 'hack-the-seo' ); ?></div>
				</div>

				<?php if ( $ss_mod_on['htsfree_module_sitemap'] ) : ?>
				<?php // Le handler AJAX n'est branché que module ON : pas de bouton mort. ?>
				<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
					<?php
					HTSFree_DS::out( HTSFree_DS::button(
						__( 'Regenerate now', 'hack-the-seo' ),
						'default',
						'sm',
						array(
							'type' => 'button',
							'id'   => 'hts-ss-sitemap-regen',
						)
					) );
					?>
					<span id="hts-ss-sitemap-msg" style="font-size:12px;color:var(--hts-text-3)"></span>
				</div>
				<div class="hts-ss-hint"><?php esc_html_e( 'Do this after changing a setting: the sitemap is cached.', 'hack-the-seo' ); ?></div>
				<?php endif; ?>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ INDEXATION DES ARCHIVES (robots meta) ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Robots' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-archives" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Archive indexing', 'hack-the-seo' ),
					__( 'These pages list your content without adding anything new. Keeping them out of the index concentrates value on your real pages.', 'hack-the-seo' )
				) );
				if ( ! $ss_mod_on['htsfree_module_robots'] ) {
					echo '<div style="margin-bottom:14px">';
					HTSFree_DS::out( HTSFree_DS::alert( esc_html( $ss_module_off_notice ), 'warning' ) );
					echo '</div>';
				}

				$ss_archives = array(
					'category'   => array(
						'label' => __( 'Category pages', 'hack-the-seo' ),
						'desc'  => __( 'Category archives.', 'hack-the-seo' ),
						'reco'  => false,
					),
					'post_tag'   => array(
						'label' => __( 'Tag pages', 'hack-the-seo' ),
						'desc'  => __( 'Keyword archives.', 'hack-the-seo' ),
						'reco'  => false,
					),
					'author'     => array(
						'label' => __( 'Author pages', 'hack-the-seo' ),
						'desc'  => __( 'Often too little content of their own.', 'hack-the-seo' ),
						'reco'  => false,
					),
					'date'       => array(
						'label' => __( 'Date archives', 'hack-the-seo' ),
						'desc'  => __( 'Monthly and yearly archives.', 'hack-the-seo' ),
						'reco'  => true,
					),
					'search'     => array(
						'label' => __( 'Internal search results', 'hack-the-seo' ),
						'desc'  => __( 'Should never be indexed.', 'hack-the-seo' ),
						'reco'  => true,
					),
					'pagination' => array(
						'label' => __( 'Paginated pages', 'hack-the-seo' ),
						'desc'  => __( '/page/2, /page/3…', 'hack-the-seo' ),
						// v1.1.16 : plus recommande. Google demande de laisser les pages 2+
						// indexables, elles menent aux contenus anciens.
						'reco'  => false,
					),
				);

				foreach ( $ss_archives as $ss_akey => $ss_a ) :
					$ss_cur      = isset( $ss_robots_global[ $ss_akey ] ) && is_array( $ss_robots_global[ $ss_akey ] ) ? $ss_robots_global[ $ss_akey ] : array();
					$ss_noindex  = in_array( 'noindex', $ss_cur, true );
					$ss_nofollow = in_array( 'nofollow', $ss_cur, true );
					?>
				<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;padding:11px 0;border-bottom:1px solid var(--hts-border-sub);flex-wrap:wrap">
					<div style="flex:1;min-width:200px">
						<div style="font-size:13px;font-weight:600;color:var(--hts-text)">
							<?php echo esc_html( $ss_a['label'] ); ?>
							<?php if ( $ss_a['reco'] ) : ?>
								<?php // Traduction NUE : HTS_DS::badge échappe déjà $text en interne. ?>
								<?php HTSFree_DS::out( HTSFree_DS::badge( __( 'noindex recommended', 'hack-the-seo' ), 'caution' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php endif; ?>
						</div>
						<div style="font-size:11px;color:var(--hts-text-3);margin-top:2px"><?php echo esc_html( $ss_a['desc'] ); ?></div>
					</div>
					<div style="display:flex;gap:14px;flex-shrink:0">
						<label style="display:flex;align-items:center;gap:5px;font-size:12px;color:var(--hts-text-2)">
							<input type="checkbox" name="robots_global[<?php echo esc_attr( $ss_akey ); ?>][]" value="noindex" <?php checked( $ss_noindex ); ?>> noindex
						</label>
						<label style="display:flex;align-items:center;gap:5px;font-size:12px;color:var(--hts-text-2)">
							<input type="checkbox" name="robots_global[<?php echo esc_attr( $ss_akey ); ?>][]" value="nofollow" <?php checked( $ss_nofollow ); ?>> nofollow
						</label>
					</div>
				</div>
				<?php endforeach; ?>
			</div>
		</div>

		<?php // ══════════ ROBOTS.TXT ══════════ ?>
		<div class="hts-ds-card" id="hts-card-robotstxt" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
					<div style="flex:1;min-width:220px">
						<?php
						HTSFree_DS::out( HTSFree_DS::section_title(
							__( 'robots.txt file', 'hack-the-seo' ),
							__( 'The crawling instructions given to robots. Comments start with #.', 'hack-the-seo' )
						) );
						?>
					</div>
					<a href="<?php echo esc_url( home_url( '/robots.txt' ) ); ?>" target="_blank" rel="noopener" style="font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none;flex-shrink:0"><?php esc_html_e( 'View file', 'hack-the-seo' ); ?></a>
				</div>

				<?php if ( $ss_robots_physical ) : ?>
					<div style="margin-bottom:14px">
						<?php HTSFree_DS::out( HTSFree_DS::alert( esc_html__( 'A physical robots.txt file exists at the root of your site: your server serves it directly, so it takes priority over this editor. For the rules below to apply, delete or empty that file from your host.', 'hack-the-seo' ), 'warning' ) ); ?>
					</div>
				<?php endif; ?>

				<?php // Garde-fous live (pattern du payant) : Disallow global, fautes de frappe. ?>
				<div id="hts-ss-robots-warn" style="display:none;margin-bottom:10px"></div>

				<label class="screen-reader-text" for="htsfree_robotstxt_custom"><?php esc_html_e( 'robots.txt file contents', 'hack-the-seo' ); ?></label>
				<textarea id="htsfree_robotstxt_custom" name="htsfree_robotstxt_custom" class="hts-ss-code" spellcheck="false"><?php echo esc_textarea( $ss_robotstxt ); ?></textarea>
				<div class="hts-ss-hint"><?php esc_html_e( 'Virtual file: changes take effect when you save.', 'hack-the-seo' ); ?></div>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ INDEXNOW ══════════ ?>
		<?php if ( class_exists( 'HTSFree_IndexNow' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-indexnow" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'IndexNow', 'hack-the-seo' ),
					__( 'Notifies Bing and Yandex as soon as a page is published or updated, instead of waiting for their next crawl.', 'hack-the-seo' )
				) );
				?>
				<label class="hts-ss-check">
					<input type="checkbox" name="hts_indexnow_enabled" value="1" <?php checked( $ss_in_on ); ?>>
					<span>
						<?php esc_html_e( 'Submit my content to IndexNow', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px">
							<?php esc_html_e( 'External service: the URL of the published page is sent to api.indexnow.org. No content, no personal data.', 'hack-the-seo' ); ?>
						</span>
					</span>
				</label>

				<?php if ( $ss_in_on && $ss_in_key ) : ?>
				<div style="margin-top:14px">
					<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px">
						<div class="hts-ss-stat">
							<div class="hts-ss-stat__label"><?php esc_html_e( 'Submissions', 'hack-the-seo' ); ?></div>
							<div class="hts-ss-stat__value"><?php echo esc_html( number_format_i18n( (int) ( $ss_in_stats['total'] ?? 0 ) ) ); ?></div>
						</div>
						<div class="hts-ss-stat">
							<div class="hts-ss-stat__label"><?php esc_html_e( 'Successful', 'hack-the-seo' ); ?></div>
							<div class="hts-ss-stat__value" style="color:var(--hts-success)"><?php echo esc_html( number_format_i18n( (int) ( $ss_in_stats['success'] ?? 0 ) ) ); ?></div>
						</div>
						<div class="hts-ss-stat">
							<div class="hts-ss-stat__label"><?php esc_html_e( 'Errors', 'hack-the-seo' ); ?></div>
							<div class="hts-ss-stat__value" style="color:<?php echo (int) ( $ss_in_stats['errors'] ?? 0 ) > 0 ? 'var(--hts-danger)' : 'var(--hts-text)'; ?>"><?php echo esc_html( number_format_i18n( (int) ( $ss_in_stats['errors'] ?? 0 ) ) ); ?></div>
						</div>
						<?php if ( ! empty( $ss_in_stats['last'] ) ) : ?>
						<div class="hts-ss-stat">
							<div class="hts-ss-stat__label"><?php esc_html_e( 'Last ping', 'hack-the-seo' ); ?></div>
							<div class="hts-ss-stat__value" style="font-size:13px"><?php echo esc_html( (string) $ss_in_stats['last'] ); ?></div>
						</div>
						<?php endif; ?>
					</div>

					<div style="font-size:12px;color:var(--hts-text-3);margin-bottom:6px"><?php esc_html_e( 'Your key:', 'hack-the-seo' ); ?></div>
					<?php HTSFree_DS::out( HTSFree_DS::code( $ss_in_key ) ); ?>
					<div style="display:flex;align-items:center;gap:10px;margin-top:12px;flex-wrap:wrap">
						<?php
						HTSFree_DS::out( HTSFree_DS::button(
							__( 'Ping the latest content', 'hack-the-seo' ),
							'default',
							'sm',
							array(
								'type' => 'button',
								'id'   => 'hts-ss-in-pingall',
							)
						) );
						HTSFree_DS::out( HTSFree_DS::button(
							__( 'Regenerate the key', 'hack-the-seo' ),
							'default',
							'sm',
							array(
								'type' => 'button',
								'id'   => 'hts-ss-in-reset',
							)
						) );
						?>
						<a href="<?php echo esc_url( home_url( '/' . $ss_in_key . '.txt' ) ); ?>" target="_blank" rel="noopener" style="font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none"><?php esc_html_e( 'Check the key file', 'hack-the-seo' ); ?></a>
						<span id="hts-ss-in-msg" style="font-size:12px;color:var(--hts-text-3)"></span>
					</div>
					<div class="hts-ss-hint"><?php esc_html_e( 'Sends the 50 most recently updated published pages. Pages set to noindex are never submitted.', 'hack-the-seo' ); ?></div>
				</div>
				<?php endif; ?>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ TEASER GSC (même présentation que la carte Google du dashboard) ══════════ ?>
		<div class="hts-ds-card" id="hts-card-gsc" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<div style="display:flex;align-items:center;gap:8px;margin-bottom:10px">
					<?php
					if ( function_exists( 'htsfree_google_g' ) ) {
						HTSFree_DS::out( htsfree_google_g( 18 ) );
					}
					?>
					<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php esc_html_e( 'Google Search Console', 'hack-the-seo' ); ?></span>
					<?php HTSFree_DS::out( HTSFree_DS::badge( __( 'Ultra', 'hack-the-seo' ), 'geo' ) ); ?>
				</div>
				<div style="font-size:13px;color:var(--hts-text-2);line-height:1.6;max-width:560px">
					<?php esc_html_e( 'Connect Google Search Console to see your real clicks, impressions and positions next to these settings. Available with Ultra.', 'hack-the-seo' ); ?>
				</div>
				<div style="margin-top:12px">
					<a href="<?php echo esc_url( $ss_upgrade_url ); ?>" style="display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:8px;border:1px solid var(--hts-border);background:var(--hts-surface);color:var(--hts-text-2);font-size:11px;font-weight:600;font-family:var(--hts-font);text-decoration:none">
						<?php esc_html_e( 'See plans', 'hack-the-seo' ); ?>
					</a>
				</div>
			</div>
		</div>

		<div class="hts-ss-savebar">
			<button type="submit" class="hts-ds-btn hts-ds-btn--primary hts-ds-btn--lg"><?php esc_html_e( 'Save settings', 'hack-the-seo' ); ?></button>
			<span class="hts-ss-dirty"><?php esc_html_e( 'Unsaved changes', 'hack-the-seo' ); ?></span>
			<span style="font-size:12px;color:var(--hts-text-3)"><?php esc_html_e( 'Settings take effect immediately on your site.', 'hack-the-seo' ); ?></span>
		</div>
	</form>
<?php endif; ?>

<?php /* ════════════════════════════════════════════════════════════════════
       * ONGLET 3 — AI VISIBILITY
       * ════════════════════════════════════════════════════════════════ */ ?>
<?php if ( 'ai' === $ss_tab ) : ?>
	<form method="post" action="" class="hts-ss-form">
		<?php wp_nonce_field( $ss_action ); ?>
		<input type="hidden" name="<?php echo esc_attr( $ss_action ); ?>" value="1">
		<input type="hidden" name="stab" value="ai">
		<?php // v1.1.19 : la phrase etait un encadre en bas d'onglet, sous toutes les cartes. ?>
		<p style="margin:0 0 14px;font-size:12px;color:var(--hts-text-3)"><?php esc_html_e( 'The SEO features on this tab run entirely on your own server.', 'hack-the-seo' ); ?></p>

		<?php // ══════════ CONNECTER UN AGENT (MCP) ══════════ ?>
		<?php
		/*
		 * Point d'ENTREE seulement. Le mode d'emploi complet vit sur sa propre
		 * page ( admin/partials/mcp.php ) : connecter un agent est une tache en
		 * trois etapes, pas un reglage a cocher, et un tutoriel a besoin de place.
		 * On ne dit donc pas deux fois la meme chose a deux endroits.
		 */
		$ss_mcp = class_exists( 'HTSFree_MCP_Server' ) ? HTSFree_MCP_Server::status() : null;
		if ( $ss_mcp ) :
			$ss_mcp_pret = ( 'ok' === $ss_mcp['adapter_state'] && ! empty( $ss_mcp['abilities_api'] ) );
			?>
		<div class="hts-ds-card" id="hts-card-mcp" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap">
					<div style="flex:1;min-width:240px">
						<?php
						HTSFree_DS::out( HTSFree_DS::section_title(
							__( 'Connect an AI agent', 'hack-the-seo' ),
							__( 'Let Claude read your SEO data straight from this site. Read-only: an agent can look, never change anything.', 'hack-the-seo' )
						) );
						?>
					</div>
					<div style="flex-shrink:0;align-self:center">
						<?php
						/*
						 * Une ancre, PAS HTSFree_DS::button() : button() rend un
						 * <button>, et un href sur un <button> est inerte. Ce
						 * bouton est la SEULE porte d'entree vers l'ecran de
						 * connexion depuis les Reglages ; en <button> il ne
						 * menait nulle part.
						 */
						?>
						<a class="hts-ds-btn<?php echo $ss_mcp_pret ? ' hts-ds-btn--primary' : ''; ?>" style="text-decoration:none"
							href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-mcp' ) ); ?>"><?php
							echo esc_html( $ss_mcp_pret ? __( 'Set up the connection', 'hack-the-seo' ) : __( 'See why', 'hack-the-seo' ) );
						?></a>
					</div>
				</div>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ LLMS.TXT ══════════ ?>
		<?php if ( class_exists( 'HTSFree_LLMs_Txt' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-llms" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
					<div style="flex:1;min-width:220px">
						<?php
						HTSFree_DS::out( HTSFree_DS::section_title(
							__( 'llms.txt file', 'hack-the-seo' ),
							__( 'An index of your content, written for AI assistants. It helps them cite your pages correctly.', 'hack-the-seo' )
						) );
						?>
					</div>
					<?php if ( $ss_llms_on ) : ?>
					<a href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>" target="_blank" rel="noopener" style="font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none;flex-shrink:0"><?php esc_html_e( 'View file', 'hack-the-seo' ); ?></a>
					<?php endif; ?>
				</div>

				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_llmstxt_enabled" value="1" <?php checked( $ss_llms_on ); ?>>
					<span><?php esc_html_e( 'Publish /llms.txt', 'hack-the-seo' ); ?></span>
				</label>

				<div class="hts-ss-field" style="max-width:320px;margin-top:12px">
					<label class="hts-ss-label" for="htsfree_llmstxt_mode"><?php esc_html_e( 'Content listed', 'hack-the-seo' ); ?></label>
					<?php
					HTSFree_DS::out( HTSFree_DS::select(
						array(
							'auto'   => __( 'Automatic: your best pages', 'hack-the-seo' ),
							'manual' => __( 'Manual: only the pages you choose', 'hack-the-seo' ),
						),
						in_array( $ss_llms_mode, array( 'auto', 'manual' ), true ) ? $ss_llms_mode : 'auto',
						array(
							'id'    => 'htsfree_llmstxt_mode',
							'name'  => 'htsfree_llmstxt_mode',
							'style' => 'width:100%',
						)
					) );
					?>
				</div>

				<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
					<?php
					HTSFree_DS::out( HTSFree_DS::button(
						__( 'Preview', 'hack-the-seo' ),
						'default',
						'sm',
						array(
							'type' => 'button',
							'id'   => 'hts-ss-llms-preview-btn',
						)
					) );
					HTSFree_DS::out( HTSFree_DS::button(
						__( 'Regenerate the file', 'hack-the-seo' ),
						'default',
						'sm',
						array(
							'type' => 'button',
							'id'   => 'hts-ss-llms-refresh',
						)
					) );
					?>
					<span id="hts-ss-llms-msg" style="font-size:12px;color:var(--hts-text-3)"></span>
				</div>

				<?php // Aperçu inline (pattern payant : bloc sombre façon terminal, pas de popup). ?>
				<div id="hts-ss-llms-preview-wrap" style="display:none;margin-top:12px">
					<div id="hts-ss-llms-preview-meta" class="hts-ss-hint" style="margin-bottom:6px"></div>
					<pre id="hts-ss-llms-preview" style="max-height:320px;overflow:auto;margin:0;background:#1d2327;color:#d5dbe3;font-family:var(--hts-mono);font-size:11.5px;line-height:1.6;padding:14px;border-radius:var(--hts-radius-sm);white-space:pre-wrap;word-break:break-word"></pre>
				</div>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ TRACKING DES VISITES IA (1 case → 2 options, contrat) ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Impact_Tracker' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-tracking" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
					<div style="flex:1;min-width:220px">
						<?php
						HTSFree_DS::out( HTSFree_DS::section_title(
							__( 'AI visit tracking', 'hack-the-seo' ),
							__( 'Counts visits arriving from AI chats and AI crawler hits. Stored locally on your site.', 'hack-the-seo' )
						) );
						?>
					</div>
					<?php if ( $ss_visites_url ) : ?>
					<a href="<?php echo esc_url( $ss_visites_url ); ?>" style="font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none;flex-shrink:0"><?php esc_html_e( 'See AI visits', 'hack-the-seo' ); ?></a>
					<?php endif; ?>
				</div>
				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_visits_tracking" value="1" <?php checked( $ss_track_on ); ?>>
					<span>
						<?php esc_html_e( 'AI visit tracking', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Covers both pipelines: human visits coming from AI chats (ChatGPT, Perplexity, Claude…) and crawls by AI robots.', 'hack-the-seo' ); ?></span>
					</span>
				</label>
			</div>
		</div>
		<?php endif; ?>

		<?php // ══════════ RAPPORT HEBDOMADAIRE ══════════ ?>
		<?php if ( class_exists( 'HTSFree_Weekly_Report' ) ) : ?>
		<div class="hts-ds-card" id="hts-card-weekly" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Weekly report by email', 'hack-the-seo' ),
					__( 'Once a week, a short email to your site administrator: which AI crawlers came, what broke, and how your score moved. Sent by your own site, to your own address.', 'hack-the-seo' )
				) );
				?>
				<label class="hts-ss-check">
					<input type="checkbox" name="htsfree_wr_enabled" value="1" <?php checked( HTSFree_Weekly_Report::admin_abonne() ); ?>><?php // v1.1.19 : l administrateur SEUL. actif() compte aussi les destinataires ajoutes : la case restait cochee apres une desinscription, et enregistrer reabonnait. ?>
					<span>
						<?php esc_html_e( 'Send me the weekly report', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:11px;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Nothing is sent on a week with nothing to report, and every email carries a one-click unsubscribe link.', 'hack-the-seo' ); ?></span>
					</span>
				</label>
				<?php // v1.1.19 : destinataires ajoutes, apercu et essai. ?>
				<div style="margin-top:16px">
					<label for="htsfree_wr_recipients" style="display:block;font-size:13px;font-weight:600;color:var(--hts-text)"><?php esc_html_e( 'Also send it to (optional)', 'hack-the-seo' ); ?></label>
					<span style="display:block;font-size:11px;color:var(--hts-text-3);margin:2px 0 6px"><?php esc_html_e( 'Up to 5 addresses, one per line: a client, a partner. They receive the report even if you do not. Each one gets their own unsubscribe link, and never sees your dashboard link.', 'hack-the-seo' ); ?></span>
					<textarea id="htsfree_wr_recipients" name="htsfree_wr_recipients" rows="3" class="hts-ds-input" style="width:100%;max-width:420px" placeholder="client@example.com"><?php echo esc_textarea( implode( "\n", array_keys( HTSFree_Weekly_Report::destinataires_ajoutes() ) ) ); ?></textarea>
				</div>
				<div style="margin-top:12px;display:flex;gap:10px;flex-wrap:wrap;align-items:center">
					<a class="hts-ds-btn" target="_blank" rel="noopener" href="<?php echo esc_url( HTSFree_Weekly_Report::url_apercu() ); ?>"><?php esc_html_e( 'Preview the report', 'hack-the-seo' ); ?></a>
					<a class="hts-ds-btn" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=htsfree_wr_test' ), 'htsfree_wr_test' ) ); ?>"><?php esc_html_e( 'Send me a test report', 'hack-the-seo' ); ?></a>
				</div>
				<?php
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- affichage du resultat de l'essai, aucune action.
				$ss_wr_test = isset( $_GET['htsfree_wr_test'] ) ? sanitize_key( wp_unslash( $_GET['htsfree_wr_test'] ) ) : '';
				if ( '' !== $ss_wr_test ) {
					echo '<div style="margin-top:16px">';
				}
				if ( '1' === $ss_wr_test ) {
					HTSFree_DS::out( HTSFree_DS::alert( sprintf(
						/* translators: %s: email address of the logged-in user. */
						esc_html__( 'Test report sent to %s.', 'hack-the-seo' ),
						esc_html( (string) wp_get_current_user()->user_email )
					), 'success' ) );
				} elseif ( '0' === $ss_wr_test ) {
					HTSFree_DS::out( HTSFree_DS::alert( esc_html__( 'The test report could not be sent. Check that your site can send emails (an SMTP plugin often fixes this).', 'hack-the-seo' ), 'warning' ) );
				}
				if ( '' !== $ss_wr_test ) {
					echo '</div>';
				}
				?>
			</div>
		</div>
		<?php endif; ?>


		<div class="hts-ss-savebar">
			<button type="submit" class="hts-ds-btn hts-ds-btn--primary hts-ds-btn--lg"><?php esc_html_e( 'Save settings', 'hack-the-seo' ); ?></button>
			<span class="hts-ss-dirty"><?php esc_html_e( 'Unsaved changes', 'hack-the-seo' ); ?></span>
			<span style="font-size:12px;color:var(--hts-text-3)"><?php esc_html_e( 'Settings take effect immediately on your site.', 'hack-the-seo' ); ?></span>
		</div>
	</form>

	<?php
	/*
	 * RATTRAPAGE, pas accroche. La carte d'inscription (admin_notices) ne
	 * revient plus une fois l'inscription faite, et se tait 60 jours apres un
	 * refus. Cette section-ci, elle, reste visible EN PERMANENCE : c'est le
	 * seul endroit ou quelqu'un qui a dit non, ou qui veut s'inscrire plus
	 * tard, peut encore le faire.
	 *
	 * Posee APRES le formulaire de reglages, et HORS du <form> : ce n'est pas
	 * un reglage du site, et son bouton ne doit pas pouvoir etre confondu avec
	 * « Save settings ».
	 *
	 * Double garde volontaire. Le module vit dans un fichier separe : s'il
	 * n'est pas charge (build partiel, module retire), cet ecran doit
	 * continuer a s'afficher normalement, sans erreur fatale.
	 */
	if ( class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'section_reglages' ) ) {
		HTSFree_Optin::section_reglages();
	}
	?>
<?php endif; ?>

<?php /* ════════════════════════════════════════════════════════════════════
       * ONGLET 4 — MODULES
       * ════════════════════════════════════════════════════════════════ */ ?>
<?php if ( 'modules' === $ss_tab ) : ?>
	<form method="post" action="" class="hts-ss-form">
		<?php wp_nonce_field( $ss_action ); ?>
		<input type="hidden" name="<?php echo esc_attr( $ss_action ); ?>" value="1">
		<input type="hidden" name="stab" value="modules">

		<div class="hts-ds-card" id="hts-card-modules" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Modules', 'hack-the-seo' ),
					// Conseil devenu inutile : le plugin s'efface DEJA tout seul devant
					// un concurrent. Demander a l'utilisateur de le faire a la main
					// lui donne du travail pour rien, et laisse croire que
					// l'effacement automatique n'existe pas.
					__( 'Switch a module off to stop it entirely. You do not need to do this to avoid duplicates: Hack The SEO already steps aside wherever another SEO plugin is in charge.', 'hack-the-seo' )
				) );

				?>
				<div class="hts-ss-modgrid">
				<?php
				foreach ( $ss_module_defs as $ss_opt => $ss_def ) :
					// Un module non chargé n'est pas proposé : la case n'aurait rien à piloter.
					if ( ! class_exists( $ss_def['class'] ) ) {
						continue;
					}
					$ss_on = $ss_mod_on[ $ss_opt ];
					?>
					<div class="hts-ss-modcard">
						<div style="flex:1;min-width:0">
							<div style="font-size:13px;font-weight:600;color:var(--hts-text)"><?php echo esc_html( $ss_def['label'] ); ?></div>
							<div style="font-size:11px;color:var(--hts-text-3);margin-top:2px;line-height:1.5"><?php echo esc_html( $ss_def['desc'] ); ?></div>
							<span style="display:inline-flex;align-items:center;gap:5px;margin-top:9px;font-size:11px;font-weight:600;color:<?php echo $ss_on ? 'var(--hts-success)' : 'var(--hts-text-3)'; ?>">
								<?php HTSFree_DS::out( HTSFree_DS::dot( $ss_on ? 'ok' : 'warn' ) ); ?>
								<?php echo $ss_on ? esc_html__( 'Active', 'hack-the-seo' ) : esc_html__( 'Off', 'hack-the-seo' ); ?>
							</span>
						</div>
						<label class="hts-ss-switch">
							<input type="checkbox" name="<?php echo esc_attr( $ss_opt ); ?>" value="1" <?php checked( $ss_on ); ?>>
							<span class="hts-ss-switch__track"></span>
							<span class="screen-reader-text"><?php echo esc_html( $ss_def['label'] ); ?></span>
						</label>
					</div>
				<?php endforeach; ?>
				</div>
				<div class="hts-ss-hint" style="margin-top:10px"><?php esc_html_e( 'The status dot shows the saved state: it updates after you save.', 'hack-the-seo' ); ?></div>
			</div>
		</div>

		<?php if ( $ss_coexistence_url ) : ?>
		<div class="hts-ds-card" style="margin-bottom:16px">
			<div class="hts-ds-card__body" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap">
				<div style="flex:1;min-width:240px;font-size:13px;color:var(--hts-text-2);line-height:1.5">
					<?php esc_html_e( 'Another SEO plugin is active alongside Hack The SEO? The overlaps screen shows who outputs what, and lets you pick a single owner per tag.', 'hack-the-seo' ); ?>
				</div>
				<a href="<?php echo esc_url( $ss_coexistence_url ); ?>" class="hts-ds-btn hts-ds-btn--sm" style="text-decoration:none;flex-shrink:0"><?php esc_html_e( 'Review overlaps', 'hack-the-seo' ); ?></a>
			</div>
		</div>
		<?php endif; ?>

		<div class="hts-ss-savebar">
			<button type="submit" class="hts-ds-btn hts-ds-btn--primary hts-ds-btn--lg"><?php esc_html_e( 'Save settings', 'hack-the-seo' ); ?></button>
			<span class="hts-ss-dirty"><?php esc_html_e( 'Unsaved changes', 'hack-the-seo' ); ?></span>
			<span style="font-size:12px;color:var(--hts-text-3)"><?php esc_html_e( 'Settings take effect immediately on your site.', 'hack-the-seo' ); ?></span>
		</div>
	</form>
<?php endif; ?>

<?php /* ════════════════════════════════════════════════════════════════════
       * ONGLET 5 — HEALTH (inclusion embarquée de health.php, comme le payant
       * settings-unified.php avec son onglet « Santé »). Pas de formulaire ici :
       * tout passe par l'AJAX de HTS_Health_Check (nonce htsfree_admin_nonce +
       * manage_options, vérifiés dans le module). La page htsfree-health autonome
       * reste enregistrée par le loader et continue de fonctionner.
       * ════════════════════════════════════════════════════════════════ */ ?>
<?php if ( 'health' === $ss_tab ) : ?>
	<?php
	// Drapeau lu par health.php : en mode embarqué il ne rend NI page_open,
	// NI hero, NI footer/page_close (déjà posés par cet écran).
	$hts_health_embedded = true;
	if ( file_exists( __DIR__ . '/health.php' ) ) {
		include __DIR__ . '/health.php';
	} else {
		// Traductions NUES : HTS_DS::empty_state échappe déjà en interne.
		HTSFree_DS::out( HTSFree_DS::empty_state( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			__( 'The Health module is not available', 'hack-the-seo' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			__( 'It is not loaded on this installation.', 'hack-the-seo' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		) );
	}
	?>
<?php endif; ?>

<?php
// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
// Le corps est un nowdoc (aucun tampon de sortie : exigence de l'annuaire
// wordpress.org), les valeurs PHP sont injectees ensuite par strtr().
$ss_js = <<<'HTSJS'
(function(){
	var nonce   = __HTS_NONCE__;
	var ajaxUrl = __HTS_AJAXURL__;

	var L = {
		working:    __HTS_L_WORKING__,
		done:       __HTS_L_DONE__,
		error:      __HTS_L_ERROR__,
		netErr:     __HTS_L_NETERR__,
		reload:     __HTS_L_RELOAD__,
		sitemap:    __HTS_L_SITEMAP__,
		llms:       __HTS_L_LLMSFILE__,
		llmsCount:  __HTS_L_LLMSCOUNT__,
		serpNoDesc: __HTS_L_SERPNODESC__,
		rbBlockAll: __HTS_L_RBBLOCKALL__,
		rbTypo:     __HTS_L_RBTYPO__,
		rbBlank:    __HTS_L_RBBLANK__,
		ogPick:     __HTS_L_OGPICK__	};

	var sepTitle = __HTS_SEPTITLE__;
	var siteName = __HTS_SITENAME__;
	var tagline  = __HTS_TAGLINE__;

	function post( action ) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', nonce);
		return fetch( ajaxUrl, { method: 'POST', body: fd } ).then(function(r){ return r.json(); });
	}

	function run( btnId, msgId, action, okMsg, reloadAfter ) {
		var btn = document.getElementById( btnId );
		var msg = document.getElementById( msgId );
		if ( btn ) { btn.disabled = true; }
		if ( msg ) { msg.textContent = L.working; msg.style.color = 'var(--hts-text-3)'; }

		post( action ).then(function( r ){
			if ( btn ) { btn.disabled = false; }
			if ( ! msg ) { return; }
			if ( r && r.success ) {
				msg.textContent = ( r.data && r.data.message ) ? r.data.message : okMsg;
				msg.style.color = 'var(--hts-success)';
				if ( reloadAfter ) { setTimeout(function(){ location.reload(); }, 1200); }
			} else {
				msg.textContent = ( r && r.data && r.data.message ) ? r.data.message : L.error;
				msg.style.color = 'var(--hts-danger)';
			}
		}).catch(function(){
			if ( btn ) { btn.disabled = false; }
			if ( msg ) { msg.textContent = L.netErr; msg.style.color = 'var(--hts-danger)'; }
		});
	}

	function bind( id, fn ) {
		var el = document.getElementById( id );
		if ( el ) { el.addEventListener('click', fn); }
	}

	bind('hts-ss-sitemap-regen', function(){ run('hts-ss-sitemap-regen', 'hts-ss-sitemap-msg', 'htsfree_sitemap_regenerate', L.sitemap, false); });
	bind('hts-ss-llms-refresh',  function(){ run('hts-ss-llms-refresh', 'hts-ss-llms-msg', 'htsfree_llmstxt_refresh', L.llms, false); });
	bind('hts-ss-in-reset',      function(){ run('hts-ss-in-reset', 'hts-ss-in-msg', 'htsfree_indexnow_reset_key', L.reload, true); });
	bind('hts-ss-in-pingall',    function(){ run('hts-ss-in-pingall', 'hts-ss-in-msg', 'htsfree_indexnow_ping_all', L.done, false); });

	/* Aperçu llms.txt inline (bloc sombre, pas de popup). */
	bind('hts-ss-llms-preview-btn', function(){
		var btn  = document.getElementById('hts-ss-llms-preview-btn');
		var msg  = document.getElementById('hts-ss-llms-msg');
		var wrap = document.getElementById('hts-ss-llms-preview-wrap');
		var pre  = document.getElementById('hts-ss-llms-preview');
		var meta = document.getElementById('hts-ss-llms-preview-meta');
		if ( btn ) { btn.disabled = true; }
		if ( msg ) { msg.textContent = L.working; msg.style.color = 'var(--hts-text-3)'; }
		post('htsfree_llmstxt_preview').then(function( r ){
			if ( btn ) { btn.disabled = false; }
			if ( r && r.success && r.data ) {
				if ( wrap ) { wrap.style.display = 'block'; }
				if ( pre )  { pre.textContent = r.data.content || ''; }
				if ( meta ) {
					var n = ( r.data.url_count !== undefined && r.data.url_count !== null ) ? String( r.data.url_count ) : '0';
					meta.textContent = L.llmsCount.replace('%s', n) + ( r.data.url ? ' · ' + r.data.url : '' );
				}
				if ( msg ) { msg.textContent = ''; }
			} else if ( msg ) {
				msg.textContent = L.error; msg.style.color = 'var(--hts-danger)';
			}
		}).catch(function(){
			if ( btn ) { btn.disabled = false; }
			if ( msg ) { msg.textContent = L.netErr; msg.style.color = 'var(--hts-danger)'; }
		});
	});

	/* Aperçu du séparateur + état visuel des boutons radio. */
	var sepPreview = document.getElementById('hts-ss-sep-preview');
	document.querySelectorAll('.hts-ss-sep-btn input[type=radio]').forEach(function( input ){
		input.addEventListener('change', function(){
			document.querySelectorAll('.hts-ss-sep-btn').forEach(function( b ){ b.classList.remove('active'); });
			if ( input.parentElement ) { input.parentElement.classList.add('active'); }
			if ( sepPreview ) { sepPreview.textContent = sepTitle + ' ' + input.value + ' ' + siteName; }
		});
	});

	/* Aperçu Google live + compteurs en CARACTÈRES (pas en octets). */
	var stI = document.getElementById('htsfree_home_title');
	var sdI = document.getElementById('htsfree_home_description');
	var pT  = document.getElementById('hts-ss-serp-title');
	var pD  = document.getElementById('hts-ss-serp-desc');
	var cT  = document.getElementById('hts-ss-title-count');
	var cD  = document.getElementById('hts-ss-desc-count');
	function chars( s ) { return Array.from( s ).length; }
	function serpSync() {
		if ( stI && pT ) { pT.textContent = stI.value.trim() !== '' ? stI.value.trim() : siteName; }
		if ( sdI && pD ) { pD.textContent = sdI.value.trim() !== '' ? sdI.value.trim() : ( tagline !== '' ? tagline : L.serpNoDesc ); }
		if ( stI && cT ) { cT.textContent = String( chars( stI.value ) ); }
		if ( sdI && cD ) { cD.textContent = String( chars( sdI.value ) ); }
	}
	if ( stI ) { stI.addEventListener('input', serpSync); }
	if ( sdI ) { sdI.addEventListener('input', serpSync); }
	if ( stI || sdI ) { serpSync(); }

	/* robots.txt : garde-fous live (Disallow global, fautes de frappe) + touche Tab. */
	var rb     = document.getElementById('htsfree_robotstxt_custom');
	var rbWarn = document.getElementById('hts-ss-robots-warn');
	function rbCheck() {
		if ( ! rb || ! rbWarn ) { return; }
		var out = [];
		var ua  = '';
		/* v1.1.17 : ligne vide entre un User-agent et ses regles (meme regle que
		 * HTSFree_Robots::validate_robotstxt). Certains robots arretent le groupe
		 * a la ligne vide et ignorent la suite. Un seul avertissement. */
		var hasUa = false, blankInGroup = false, blankWarned = false;
		rb.value.split('\n').forEach(function( line ){
			var t = line.trim();
			if ( t === '' ) { if ( hasUa ) { blankInGroup = true; } return; }
			if ( t.charAt( 0 ) === '#' ) { return; }
			var m = t.match(/^user-agent\s*:\s*(.+)$/i);
			if ( m ) { ua = m[1].trim(); hasUa = true; blankInGroup = false; return; }
			if ( blankInGroup && ! blankWarned && /^(allow|disallow)\s*:/i.test( t ) ) {
				blankWarned = true;
				out.push( { text: L.rbBlank.replace('%s', t), caution: true } );
			}
			if ( /^(disalow|dissalow|dissallow)\s*:/i.test( t ) ) {
				out.push( { text: L.rbTypo.replace('%s', t.split(':')[0].trim()) } );
			}
			if ( /^disallow\s*:\s*\/\s*$/i.test( t ) && ua === '*' ) {
				out.push( { text: L.rbBlockAll } );
			}
		});
		rbWarn.innerHTML = '';
		if ( out.length ) {
			rbWarn.style.display = 'block';
			out.forEach(function( w ){
				var d = document.createElement('div');
				d.style.cssText = 'padding:8px 12px;border-radius:8px;font-size:12px;margin-bottom:6px;' + ( w.caution ? 'background:var(--hts-caution-bg);color:var(--hts-caution-ink)' : 'background:var(--hts-danger-bg);color:var(--hts-danger)' );
				d.textContent = w.text;
				rbWarn.appendChild( d );
			});
		} else {
			rbWarn.style.display = 'none';
		}
	}
	if ( rb ) {
		rb.addEventListener('input', rbCheck);
		rb.addEventListener('keydown', function( e ){
			if ( e.key === 'Tab' ) {
				e.preventDefault();
				var s = rb.selectionStart, epos = rb.selectionEnd;
				rb.value = rb.value.substring( 0, s ) + '  ' + rb.value.substring( epos );
				rb.selectionStart = s + 2;
				rb.selectionEnd   = s + 2;
			}
		});
		rbCheck();
	}

	/* Image OG : médiathèque native si disponible, sinon le champ URL suffit. */
	var ogBtn = document.getElementById('hts-ss-og-pick');
	if ( ogBtn ) {
		/* Le test d'existence est fait AU CLIC, pas au chargement. Ce bloc est
		 * imprime dans le PIED sur une poignee sans dependance : wp.media
		 * n'etait pas encore la, et le bouton se masquait lui-meme a chaque
		 * affichage — la mediatheque etait donc injoignable en permanence. */
		{
			ogBtn.addEventListener('click', function(){
				if ( ! ( window.wp && window.wp.media ) ) {
					/* Sans la mediatheque, le champ URL reste utilisable : on ne
					 * fait rien plutot que d'ouvrir une fenetre vide. */
					return;
				}
				var frame = window.wp.media({ title: L.ogPick, multiple: false, library: { type: 'image' } });
				frame.on('select', function(){
					var att = frame.state().get('selection').first().toJSON();
					var inp = document.getElementById('htsfree_og_default_image');
					if ( inp && att && att.url ) {
						inp.value = att.url;
						inp.dispatchEvent( new Event('change', { bubbles: true }) );
					}
				});
				frame.open();
			});
		}
	}

	/* Garde anti-perte : le payant perd silencieusement les modifs non
	   sauvées au changement d'onglet. Ici : indicateur + beforeunload. */
	var dirty = false;
	function markDirty() {
		if ( dirty ) { return; }
		dirty = true;
		document.querySelectorAll('.hts-ss-dirty').forEach(function( el ){ el.style.display = 'inline'; });
	}
	document.querySelectorAll('form.hts-ss-form').forEach(function( f ){
		f.addEventListener('change', markDirty);
		f.addEventListener('input', markDirty);
		f.addEventListener('submit', function(){ dirty = false; });
	});
	window.addEventListener('beforeunload', function( e ){
		if ( dirty ) { e.preventDefault(); e.returnValue = ''; }
	});
})();
HTSJS;

$ss_js = strtr(
	$ss_js,
	array(
		'__HTS_NONCE__'        => wp_json_encode( $ss_nonce_ajax ),
		'__HTS_AJAXURL__'      => wp_json_encode( admin_url( 'admin-ajax.php' ) ),
		'__HTS_L_WORKING__'    => wp_json_encode( __( 'Working…', 'hack-the-seo' ) ),
		'__HTS_L_DONE__'       => wp_json_encode( __( 'Done.', 'hack-the-seo' ) ),
		'__HTS_L_ERROR__'      => wp_json_encode( __( 'Failed, please try again.', 'hack-the-seo' ) ),
		'__HTS_L_NETERR__'     => wp_json_encode( __( 'Network error.', 'hack-the-seo' ) ),
		'__HTS_L_RELOAD__'     => wp_json_encode( __( 'Key regenerated, reload the page.', 'hack-the-seo' ) ),
		'__HTS_L_SITEMAP__'    => wp_json_encode( __( 'Sitemap regenerated.', 'hack-the-seo' ) ),
		'__HTS_L_LLMSFILE__'   => wp_json_encode( __( 'llms.txt file regenerated.', 'hack-the-seo' ) ),
		/* translators: %s: number of URLs listed in the llms.txt file. */
		'__HTS_L_LLMSCOUNT__'  => wp_json_encode( __( '%s URLs listed', 'hack-the-seo' ) ),
		'__HTS_L_SERPNODESC__' => wp_json_encode( __( 'Google will pick an excerpt from your page.', 'hack-the-seo' ) ),
		'__HTS_L_RBBLOCKALL__' => wp_json_encode( __( 'Warning: "Disallow: /" under "User-agent: *" blocks every search engine from your whole site.', 'hack-the-seo' ) ),
		/* translators: %s: the misspelled robots.txt directive typed by the user. */
		'__HTS_L_RBTYPO__'     => wp_json_encode( __( 'Possible typo: "%s" is not a valid robots.txt directive.', 'hack-the-seo' ) ),
		/* translators: %s: the robots.txt rule that follows the blank line, wrapped in <strong>. */
		'__HTS_L_RBBLANK__'    => wp_json_encode( __( 'Blank line before %s: some crawlers end the group at a blank line and ignore the rules after it. Replace it with a comment line (#).', 'hack-the-seo' ) ),
		'__HTS_L_OGPICK__'     => wp_json_encode( __( 'Choose an image', 'hack-the-seo' ) ),
		'__HTS_SEPTITLE__'     => wp_json_encode( __( 'Page title', 'hack-the-seo' ) ),
		'__HTS_SITENAME__'     => wp_json_encode( get_bloginfo( 'name' ) ),
		'__HTS_TAGLINE__'      => wp_json_encode( (string) get_bloginfo( 'description' ) ),
	)
);

htsfree_inline_js( $ss_js );
?>

<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>

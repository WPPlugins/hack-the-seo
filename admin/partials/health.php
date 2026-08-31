<?php
/**
 * Hack The SEO — Écran « Santé ».
 *
 * Partial de RENDU uniquement : la sous-page est déclarée par le loader
 * (slug `htsfree-health` → hts_free_render_health()). Aucun add_menu_page /
 * add_submenu_page ici.
 *
 * DEUX MODES DE RENDU (rebuild 24/07, jumeau du payant settings-unified.php) :
 *   - AUTONOME (page htsfree-health) : page complète, avec page_open, hero,
 *     footer et page_close. Conservé pour compatibilité, avec un lien vers
 *     le nouvel emplacement.
 *   - EMBARQUÉ (onglet « Health » de htsfree-seo-settings) : seo-settings.php pose
 *     `$hts_health_embedded = true` puis inclut ce fichier. On ne rend alors
 *     AUCUN wrapper de page (page_open/hero/footer/page_close sont portés par
 *     l'écran Réglages) : seulement le contenu. Le point d'entrée client est
 *     désormais cet onglet.
 *
 * Moteur : modules/class-hts-health-check.php (HTS_Health_Check). La liste des
 * tests est lue à l'exécution via get_tests() : cet écran affiche EXACTEMENT
 * les tests embarqués (FR-27), sans jamais en coder un en dur.
 *
 * ALLÉGÉ (CDC v2.1, FR-30). Coupés en entier, garde comprise :
 *   - « Diagnostic détaillé » : réécrit. La version source affirmait des clés
 *     OpenAI/Anthropic, des crons (embeddings, auto-write, decision engine,
 *     inbox), des tables (workflow, agents, audit trail, embeddings) et un
 *     Workflow Engine qui n'existent pas dans le gratuit : chaque ligne aurait
 *     affiché « MANQUANTE » pour un module jamais livré.
 *     (fuites : embeddings, moteur de workflow, connecteur GSC)
 *   - « Intégrité de mes liens » + hts_fix_broken_links : le moteur de maillage
 *     n'est pas embarqué → bouton mort.
 *   - « Envoyer le rapport au support » + hts_health_send_report : envoyait par
 *     e-mail l'état des clés, le palier d'abonnement et l'URL du SaaS à une
 *     adresse en dur. Hors périmètre du gratuit et de la revue wp.org.
 *   - « Outils avancés » : pointait vers des onglets du Cockpit (exclu).
 *
 * Actions AJAX consommées — à vérifier présentes dans HTS_Health_Check, qui
 * contrôle nonce (htsfree_admin_nonce) + manage_options sur chacune :
 *   htsfree_health_run_all       → ajax_run_all()
 *   htsfree_health_run_single    → ajax_run_single()
 *   htsfree_health_repair        → ajax_repair()
 *   htsfree_health_reset_breaker → ajax_reset_breaker()
 *   htsfree_health_save_config   → ajax_save_config()
 *
 * @package HackTheSEO
 */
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


if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Garde explicite : cet écran expose de la donnée d'administration.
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

// Mode embarqué : posé par seo-settings.php (onglet « Health ») AVANT l'include.
// En rendu autonome (page htsfree-health via le loader), la variable n'existe pas.
$hth_embedded = ! empty( $hts_health_embedded );

if ( ! class_exists( 'HTSFree_Health_Check' ) ) {
	if ( ! $hth_embedded ) {
		HTSFree_DS::out( HTSFree_DS::page_open( true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
	// Traduction NUE ici, et non sa variante échappée : HTS_DS::empty_state
	// échappe déjà $title et $desc en interne. Doubler l'échappement afficherait
	// « n&#039;est » à l'écran. Voir tests/free/i18n-double-escape.php.
	// NB : phpcs:ignore est nécessaire sur CHAQUE ligne — l'annotation posée sur la
	// ligne « echo » ne couvre QUE cette ligne, pas les arguments en dessous.
	HTSFree_DS::out( HTSFree_DS::empty_state( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		__( 'The Health module is not available', 'hack-the-seo' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		__( 'It is not loaded on this installation.', 'hack-the-seo' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	) );
	if ( ! $hth_embedded ) {
		HTSFree_DS::out( HTSFree_DS::page_close() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
	return;
}

$hth_nonce    = wp_create_nonce( 'htsfree_admin_nonce' );
$hth_tests    = HTSFree_Health_Check::get_tests();
$hth_groups   = method_exists( 'HTSFree_Health_Check', 'get_group_labels' ) ? HTSFree_Health_Check::get_group_labels() : array();
$hth_results  = get_option( 'htsfree_health_results', array() );
$hth_test_res = isset( $hth_results['results'] ) ? (array) $hth_results['results'] : array();
$hth_summary  = isset( $hth_results['summary'] ) ? (array) $hth_results['summary'] : array();
$hth_history  = get_option( 'htsfree_health_history', array() );
$hth_breaker  = get_option( HTSFree_Health_Check::OPTION_BREAKER, array() );
$hth_config   = get_option( HTSFree_Health_Check::OPTION_CONFIG, array() );
$hth_score    = HTSFree_Health_Check::get_health_score();
$hth_last_run = isset( $hth_results['timestamp'] ) ? $hth_results['timestamp'] : null;

// Libellé du score. Jamais de rouge sur un état SEO : « à régler » suffit.
if ( null === $hth_score ) {
	$hth_label = __( 'Not checked yet', 'hack-the-seo' );
} elseif ( $hth_score >= 80 ) {
	$hth_label = __( 'Your site is in good health', 'hack-the-seo' );
} elseif ( $hth_score >= 50 ) {
	$hth_label = __( 'A few things to improve', 'hack-the-seo' );
} else {
	$hth_label = __( 'A few things to fix, each one repairs in one click', 'hack-the-seo' );
}

// Regroupement des tests, à partir de ce que le module déclare réellement.
$hth_grouped = array();
foreach ( $hth_tests as $hth_key => $hth_def ) {
	$hth_g = isset( $hth_def['group'] ) ? $hth_def['group'] : 'other';
	$hth_grouped[ $hth_g ][ $hth_key ] = $hth_def;
}

// Libellés de groupe en langage client.
$hth_ceo_groups = array(
	'infrastructure' => __( 'Technical foundations', 'hack-the-seo' ),
	'seo_technique'  => __( 'Search engine optimization', 'hack-the-seo' ),
	'intelligence'   => __( 'Content analysis', 'hack-the-seo' ),
	'other'          => __( 'Other checks', 'hack-the-seo' ),
);

/* -------------------------------------------------------------------------
 * Diagnostic détaillé — réécrit : uniquement des faits vérifiables dans le
 * gratuit. Chaque ligne correspond à un module réellement embarqué.
 * ---------------------------------------------------------------------- */
global $wpdb;
$hth_pt_in  = function_exists( 'htsfree_sql_post_types_in' ) ? htsfree_sql_post_types_in() : "IN ('post','page')";
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Core post/postmeta tables; the only interpolated fragment is the post-type IN() list ($hth_pt_in), built internally by hts_sql_post_types_in() from registered post types (never user input).
$hth_total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type {$hth_pt_in}" );

// Couverture des métas. Les clés concurrentes comptent : une page servie par
// le fallback Yoast/RankMath EST couverte tant que le plugin est là.
$hth_with_title = (int) $wpdb->get_var(
	"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
	 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
	 WHERE pm.meta_key IN ('_hts_meta_title','rank_math_title','_yoast_wpseo_title','_seopress_titles_title')
	   AND pm.meta_value != '' AND p.post_status = 'publish' AND p.post_type {$hth_pt_in}"
);
$hth_with_desc = (int) $wpdb->get_var(
	"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
	 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
	 WHERE pm.meta_key IN ('_hts_meta_description','rank_math_description','_yoast_wpseo_metadesc','_seopress_titles_desc')
	   AND pm.meta_value != '' AND p.post_status = 'publish' AND p.post_type {$hth_pt_in}"
);
$hth_with_feat = (int) $wpdb->get_var(
	"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
	 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_thumbnail_id' AND pm.meta_value > 0
	 WHERE p.post_status = 'publish' AND p.post_type {$hth_pt_in}"
);

// ALT des images.
$hth_img_total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'" );
$hth_img_alt   = (int) $wpdb->get_var(
	"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
	 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attachment_image_alt' AND pm.meta_value != ''
	 WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%'"
);
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

$hth_pct = function ( $n ) use ( $hth_total ) {
	return $hth_total > 0 ? (int) round( $n / $hth_total * 100 ) : 0;
};

// Crons du gratuit uniquement : la liste EXHAUSTIVE est portée par le loader.
// Seuls ceux réellement planifiés par les modules embarqués sont vérifiés ; un
// cron whitelisté mais non planifié (module désactivé) n'est pas une anomalie.
$hth_crons = array();
if ( class_exists( 'HTSFree_Redirects' ) ) {
	$hth_crons['htsfree_redirects_cleanup'] = __( '404 log cleanup', 'hack-the-seo' );
}
// NB : PAS de `hts_health_cron` ici. Ce hook n'est planifié par aucun module et ne
// figure pas dans hts_free_cron_hooks() : le diagnostic se lance à la demande depuis
// cet écran. L'attendre revenait à signaler « Diagnostic automatique manquant » sur
// 100 % des sites, à vie — une fausse anomalie (class_exists est toujours vrai ici).
if ( class_exists( 'HTSFree_Global_Score' ) ) {
	$hth_crons['htsfree_global_score_weekly_snapshot'] = __( 'Score history', 'hack-the-seo' );
}
$hth_crons_ok      = 0;
$hth_crons_missing = array();
foreach ( $hth_crons as $hth_hook => $hth_lbl ) {
	if ( wp_next_scheduled( $hth_hook ) ) {
		$hth_crons_ok++;
	} else {
		$hth_crons_missing[] = $hth_lbl;
	}
}

// Redirections + 404 internes (le drapeau internal_only écarte les sondages
// de robots, qui gonflaient le compteur d'un facteur 200).
$hth_redirects = 0;
$hth_404       = 0;
if ( class_exists( 'HTSFree_Redirects' ) ) {
	// Les règles vivent dans la table wp_hts_redirects, pas dans une option « hts_redirects »
	// (qui n'existe pas) : l'ancien get_option() renvoyait toujours 0. On compte la table.
	$hth_rtable = $wpdb->prefix . HTSFree_Redirects::TABLE_RULES;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; row caching is not applicable here.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hth_rtable ) ) === $hth_rtable ) {
		$hth_redirects = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$hth_rtable}` WHERE enabled = 1" );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( method_exists( 'HTSFree_Redirects', 'get_pending_count' ) ) {
		$hth_404 = (int) HTSFree_Redirects::get_pending_count( true );
	}
}

$hth_rows = array();

// Fondations.
$hth_rows[] = array(
	'g' => __( 'Foundations', 'hack-the-seo' ),
	'n' => __( 'Site indexing', 'hack-the-seo' ),
	'v' => ( '0' === (string) get_option( 'blog_public', '1' ) )
		? __( 'Blocked in the WordPress settings', 'hack-the-seo' )
		: __( 'Allowed', 'hack-the-seo' ),
	's' => ( '0' === (string) get_option( 'blog_public', '1' ) ) ? 'fail' : 'ok',
);
$hth_rows[] = array(
	'g' => '',
	'n' => __( 'Permalinks', 'hack-the-seo' ),
	'v' => get_option( 'permalink_structure' ) ? __( 'Custom', 'hack-the-seo' ) : __( 'Default setting, worth customizing', 'hack-the-seo' ),
	's' => get_option( 'permalink_structure' ) ? 'ok' : 'warn',
);
if ( ! empty( $hth_crons ) ) {
	$hth_rows[] = array(
		'g' => '',
		'n' => __( 'Scheduled tasks', 'hack-the-seo' ),
		// Pas de tiret cadratin dans une chaîne client FR (règle projet).
		'v' => $hth_crons_ok . '/' . count( $hth_crons ) . ( ! empty( $hth_crons_missing ) ? ' : ' . implode( ', ', $hth_crons_missing ) : '' ),
		's' => empty( $hth_crons_missing ) ? 'ok' : 'warn',
	);
}
$hth_rows[] = array(
	'g' => '',
	'n' => __( 'WordPress tasks', 'hack-the-seo' ),
	'v' => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON )
		? __( 'WP-Cron disabled: schedule a server cron', 'hack-the-seo' )
		: __( 'Active', 'hack-the-seo' ),
	's' => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'warn' : 'ok',
);

// Couverture du contenu.
$hth_grp_content = sprintf(
	/* translators: %s: number of published pages. */
	__( 'Content coverage (%s pages)', 'hack-the-seo' ),
	number_format_i18n( $hth_total )
);
$hth_rows[] = array(
	'g' => $hth_grp_content,
	'n' => __( 'SEO title', 'hack-the-seo' ),
	'v' => number_format_i18n( $hth_with_title ) . '/' . number_format_i18n( $hth_total ) . ' (' . $hth_pct( $hth_with_title ) . '%)',
	's' => $hth_pct( $hth_with_title ) >= 80 ? 'ok' : ( $hth_pct( $hth_with_title ) >= 50 ? 'warn' : 'fail' ),
);
$hth_rows[] = array(
	'g' => '',
	'n' => __( 'Meta description', 'hack-the-seo' ),
	'v' => number_format_i18n( $hth_with_desc ) . '/' . number_format_i18n( $hth_total ) . ' (' . $hth_pct( $hth_with_desc ) . '%)',
	's' => $hth_pct( $hth_with_desc ) >= 80 ? 'ok' : ( $hth_pct( $hth_with_desc ) >= 50 ? 'warn' : 'fail' ),
);
$hth_rows[] = array(
	'g' => '',
	'n' => __( 'Featured image', 'hack-the-seo' ),
	'v' => number_format_i18n( $hth_with_feat ) . '/' . number_format_i18n( $hth_total ) . ' (' . $hth_pct( $hth_with_feat ) . '%)',
	's' => $hth_pct( $hth_with_feat ) >= 80 ? 'ok' : 'warn',
);
$hth_alt_pct = $hth_img_total > 0 ? (int) round( $hth_img_alt / $hth_img_total * 100 ) : 100;
$hth_rows[]  = array(
	'g' => '',
	'n' => __( 'Image alt text', 'hack-the-seo' ),
	'v' => number_format_i18n( $hth_img_alt ) . '/' . number_format_i18n( $hth_img_total ) . ' (' . $hth_alt_pct . '%)',
	's' => ( $hth_img_total > 0 && $hth_alt_pct < 70 ) ? 'warn' : 'ok',
);

// SEO technique — uniquement les modules embarqués.
if ( class_exists( 'HTSFree_Sitemap' ) ) {
	$hth_sm     = HTSFree_Sitemap::get_settings();
	$hth_rows[] = array(
		'g' => __( 'Technical SEO', 'hack-the-seo' ),
		'n' => __( 'XML sitemap', 'hack-the-seo' ),
		'v' => ! empty( $hth_sm['enabled'] ) ? __( 'Enabled', 'hack-the-seo' ) : __( 'Disabled', 'hack-the-seo' ),
		's' => ! empty( $hth_sm['enabled'] ) ? 'ok' : 'warn',
	);
}
if ( class_exists( 'HTSFree_Redirects' ) ) {
	$hth_rows[] = array(
		'g' => class_exists( 'HTSFree_Sitemap' ) ? '' : __( 'Technical SEO', 'hack-the-seo' ),
		'n' => __( 'Active redirects', 'hack-the-seo' ),
		'v' => sprintf(
			/* translators: %s: number of active redirect rules. */
			_n( '%s rule', '%s rules', $hth_redirects, 'hack-the-seo' ),
			number_format_i18n( $hth_redirects )
		),
		's' => 'ok',
	);
	$hth_rows[] = array(
		'g' => '',
		'n' => __( 'Missing addresses to review', 'hack-the-seo' ),
		'v' => $hth_404 > 0
			? sprintf(
				/* translators: %s: number of pending internal 404s. */
				_n( '%s address', '%s addresses', $hth_404, 'hack-the-seo' ),
				esc_html( $hth_404 > 999 ? '999+' : number_format_i18n( $hth_404 ) )
			)
			: __( 'None', 'hack-the-seo' ),
		's' => 0 === $hth_404 ? 'ok' : 'warn',
	);
}
if ( class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'has_physical_file' ) ) {
	$hth_physical = HTSFree_Robots::has_physical_file();
	$hth_rows[]   = array(
		'g' => '',
		'n' => __( 'robots.txt file', 'hack-the-seo' ),
		'v' => $hth_physical
			? __( 'Physical file present: it takes precedence over the plugin', 'hack-the-seo' )
			: __( 'Served by WordPress', 'hack-the-seo' ),
		's' => $hth_physical ? 'warn' : 'ok',
	);
}
if ( class_exists( 'HTSFree_LLMs_Txt' ) ) {
	$hth_llms   = ( '1' === (string) get_option( 'htsfree_llmstxt_enabled', '1' ) );
	$hth_rows[] = array(
		'g' => '',
		'n' => __( 'llms.txt file', 'hack-the-seo' ),
		'v' => $hth_llms ? __( 'Enabled', 'hack-the-seo' ) : __( 'Disabled', 'hack-the-seo' ),
		's' => $hth_llms ? 'ok' : 'warn',
	);
}
if ( class_exists( 'HTSFree_IndexNow' ) && method_exists( 'HTSFree_IndexNow', 'is_enabled' ) ) {
	$hth_rows[] = array(
		'g' => '',
		'n' => __( 'IndexNow', 'hack-the-seo' ),
		'v' => HTSFree_IndexNow::is_enabled() ? __( 'Enabled', 'hack-the-seo' ) : __( 'Disabled', 'hack-the-seo' ),
		's' => HTSFree_IndexNow::is_enabled() ? 'ok' : 'warn',
	);
}

// Un plugin SEO concurrent actif en parallèle est le n°1 des doublons de
// balises : on le signale, sans jamais le désactiver dans le dos de l'utilisateur.
if ( class_exists( 'HTSFree_Compat' ) && method_exists( 'HTSFree_Compat', 'detect' ) ) {
	$hth_competitors = (array) HTSFree_Compat::detect();
	$hth_rows[]      = array(
		'g' => __( 'Compatibility', 'hack-the-seo' ),
		'n' => __( 'Another SEO plugin active', 'hack-the-seo' ),
		'v' => empty( $hth_competitors ) ? __( 'None', 'hack-the-seo' ) : implode( ', ', $hth_competitors ),
		's' => empty( $hth_competitors ) ? 'ok' : 'warn',
	);
}
?>

<?php if ( ! $hth_embedded ) : ?>
<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>

<?php // ── Hero (rendu autonome uniquement : l'onglet a déjà le hero des Réglages) ── ?>
<div class="hts-hero" style="margin-bottom:20px">
	<h1 class="hts-hero__title"><?php esc_html_e( 'Health', 'hack-the-seo' ); ?></h1>
	<p class="hts-hero__sub" style="margin:8px 0 0;line-height:1.6;max-width:560px">
		<?php esc_html_e( 'Each test checks one specific point of your installation. Everything runs locally, on your server.', 'hack-the-seo' ); ?>
	</p>
	<?php // Le point d'entrée client est désormais l'onglet Health des Réglages. ?>
	<?php if ( function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( 'htsfree-seo-settings' ) ) : ?>
	<p style="margin:10px 0 0;font-size:12px">
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-seo-settings&stab=health' ) ); ?>" style="color:var(--hts-accent);font-weight:600;text-decoration:none">
			<?php esc_html_e( 'This screen now also lives in Settings, under the Health tab.', 'hack-the-seo' ); ?>
		</a>
	</p>
	<?php endif; ?>
</div>
<?php else : ?>
<?php // ── Intro d'onglet (mode embarqué) : même texte que le sous-titre du hero. ── ?>
<div style="font-size:13px;color:var(--hts-text-2);line-height:1.6;max-width:560px;margin:0 0 16px">
	<?php esc_html_e( 'Each test checks one specific point of your installation. Everything runs locally, on your server.', 'hack-the-seo' ); ?>
</div>
<?php endif; ?>

<?php // ── Score ── ?>
<div class="hts-ds-card" style="margin-bottom:16px">
	<div style="display:flex;align-items:center;gap:24px;padding:24px;flex-wrap:wrap">
		<?php HTSFree_DS::out( HTSFree_DS::ring( null !== $hth_score ? (int) $hth_score : 0, 80, 5 ) ); ?>
		<div style="flex:1;min-width:220px">
			<div style="font-size:18px;font-weight:700;color:var(--hts-text)"><?php echo esc_html( $hth_label ); ?></div>
			<div style="font-size:13px;color:var(--hts-text-3);margin-top:4px" id="hth-score-detail">
				<?php if ( ! empty( $hth_summary ) ) : ?>
					<?php
					printf(
						/* translators: 1: passing tests, 2: tests to watch, 3: failing tests. */
						esc_html__( '%1$s OK, %2$s to watch, %3$s to fix', 'hack-the-seo' ),
						esc_html( number_format_i18n( (int) ( $hth_summary['ok'] ?? 0 ) ) ),
						esc_html( number_format_i18n( (int) ( $hth_summary['warn'] ?? 0 ) ) ),
						esc_html( number_format_i18n( (int) ( $hth_summary['fail'] ?? 0 ) ) )
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'Run a first health check to see the state of your site.', 'hack-the-seo' ); ?>
				<?php endif; ?>
			</div>
			<div style="font-size:11px;color:var(--hts-text-3);margin-top:6px">
				<?php if ( $hth_last_run ) : ?>
					<?php
					printf(
						/* translators: %s: date and time of the last diagnostic run. */
						esc_html__( 'Last health check: %s', 'hack-the-seo' ),
						/* translators: PHP date format, see https://www.php.net/manual/datetime.format.php */
						// $hth_last_run is stored in site-local time (current_time('mysql')); mysql2date
						// interprets it in the site timezone and renders it correctly (no double offset).
						esc_html( mysql2date( _x( 'M j, Y H:i', 'date format with time', 'hack-the-seo' ), $hth_last_run ) )
					);
					?>
				<?php endif; ?>
				<?php // Pas de « Prochain : … » : le diagnostic n'est pas planifié, il se lance depuis cet écran. ?>
			</div>
		</div>
		<div style="flex-shrink:0">
			<?php
			HTSFree_DS::out( HTSFree_DS::button(
				__( 'Test everything', 'hack-the-seo' ),
				'primary',
				'md',
				array(
					'type'    => 'button',
					'id'      => 'hth-run-all-btn',
					'onclick' => 'hthRunAll()',
				)
			) );
			?>
		</div>
	</div>
	<div id="hth-progress" style="display:none;padding:0 24px 16px">
		<div style="height:4px;background:var(--hts-border-sub);border-radius:2px">
			<div id="hth-progress-bar" style="height:100%;background:var(--hts-geo);border-radius:2px;width:0%;transition:width .4s"></div>
		</div>
		<div id="hth-progress-text" style="font-size:11px;color:var(--hts-text-3);margin-top:4px"><?php esc_html_e( 'Analysis in progress…', 'hack-the-seo' ); ?></div>
	</div>
</div>

<?php // ── Tests, groupés ── ?>
<?php foreach ( $hth_grouped as $hth_gkey => $hth_gtests ) : ?>
	<?php
	if ( isset( $hth_ceo_groups[ $hth_gkey ] ) ) {
		$hth_glabel = $hth_ceo_groups[ $hth_gkey ];
	} elseif ( isset( $hth_groups[ $hth_gkey ] ) ) {
		$hth_glabel = $hth_groups[ $hth_gkey ];
	} else {
		$hth_glabel = ucfirst( str_replace( '_', ' ', $hth_gkey ) );
	}
	?>
<div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--hts-text-3);margin:20px 0 8px"><?php echo esc_html( $hth_glabel ); ?></div>
<div class="hts-ds-card" style="margin-bottom:16px;overflow:hidden">
	<?php foreach ( $hth_gtests as $hth_tkey => $hth_tdef ) : ?>
		<?php
		$hth_tr  = isset( $hth_test_res[ $hth_tkey ] ) ? (array) $hth_test_res[ $hth_tkey ] : array();
		$hth_st  = isset( $hth_tr['status'] ) ? $hth_tr['status'] : 'unknown';
		$hth_msg = isset( $hth_tr['message'] ) ? $hth_tr['message'] : __( 'Not tested yet', 'hack-the-seo' );
		$hth_bk  = isset( $hth_breaker[ $hth_tkey ]['status'] ) ? $hth_breaker[ $hth_tkey ]['status'] : 'ok';

		if ( 'ok' === $hth_st ) {
			$hth_badge_css = 'background:var(--hts-success-bg);color:var(--hts-success)';
			$hth_badge_txt = __( 'OK', 'hack-the-seo' );
		} elseif ( 'warn' === $hth_st ) {
			$hth_badge_css = 'background:var(--hts-caution-bg);color:var(--hts-caution)';
			$hth_badge_txt = __( 'To watch', 'hack-the-seo' );
		} elseif ( 'fail' === $hth_st ) {
			$hth_badge_css = 'background:var(--hts-warning-bg,rgba(251,146,60,.12));color:var(--hts-warning,#fb923c)';
			$hth_badge_txt = __( 'To fix', 'hack-the-seo' );
		} else {
			$hth_badge_css = 'background:var(--hts-surface);color:var(--hts-text-3)';
			$hth_badge_txt = __( 'Not tested', 'hack-the-seo' );
		}
		?>
	<div id="hth-row-<?php echo esc_attr( $hth_tkey ); ?>" style="display:flex;align-items:center;gap:14px;padding:12px 20px;border-bottom:1px solid var(--hts-border-sub);flex-wrap:wrap">
		<span id="hth-badge-<?php echo esc_attr( $hth_tkey ); ?>" style="font-size:11px;font-weight:600;padding:3px 10px;border-radius:10px;white-space:nowrap;<?php echo esc_attr( $hth_badge_css ); ?>"><?php echo esc_html( $hth_badge_txt ); ?></span>
		<div style="flex:1;min-width:160px">
			<div style="font-size:13px;font-weight:600;color:var(--hts-text)"><?php echo esc_html( $hth_tdef['name'] ); ?></div>
			<div style="font-size:11px;color:var(--hts-text-3);margin-top:1px" id="hth-msg-<?php echo esc_attr( $hth_tkey ); ?>"><?php echo esc_html( $hth_msg ); ?></div>
		</div>
		<?php if ( 'disabled' === $hth_bk ) : ?>
		<span style="font-size:10px;font-weight:600;padding:3px 8px;border-radius:6px;background:var(--hts-caution-bg);color:var(--hts-caution)"><?php esc_html_e( 'Paused', 'hack-the-seo' ); ?></span>
			<?php
			HTSFree_DS::out( HTSFree_DS::button(
				__( 'Resume', 'hack-the-seo' ),
				'default',
				'sm',
				array(
					'type'    => 'button',
					'onclick' => "hthResetBreaker('" . esc_js( $hth_tkey ) . "',this)",
				)
			) );
			?>
		<?php endif; ?>
		<?php
		if ( ! empty( $hth_tdef['has_repair'] ) ) {
			HTSFree_DS::out( HTSFree_DS::button(
				__( 'Repair', 'hack-the-seo' ),
				'default',
				'sm',
				array(
					'type'    => 'button',
					'id'      => 'hth-repair-' . esc_attr( $hth_tkey ),
					'onclick' => "hthRepair('" . esc_js( $hth_tkey ) . "',this)",
					'style'   => 'ok' === $hth_st ? 'display:none' : '',
				)
			) );
		}
		HTSFree_DS::out( HTSFree_DS::button(
			__( 'Test', 'hack-the-seo' ),
			'default',
			'sm',
			array(
				'type'    => 'button',
				'class'   => 'hth-test-btn',
				'onclick' => "hthRunSingle('" . esc_js( $hth_tkey ) . "',this)",
			)
		) );
		?>
	</div>
	<?php endforeach; ?>
</div>
<?php endforeach; ?>

<?php // ── Historique ── ?>
<?php if ( ! empty( $hth_history ) && is_array( $hth_history ) ) : ?>
<div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--hts-text-3);margin:20px 0 8px"><?php esc_html_e( 'Health check history', 'hack-the-seo' ); ?></div>
<div class="hts-ds-card" style="margin-bottom:16px;overflow:hidden">
	<?php foreach ( array_slice( array_reverse( $hth_history ), 0, 10 ) as $hth_entry ) : ?>
		<?php
		$hth_hs    = isset( $hth_entry['summary'] ) ? (array) $hth_entry['summary'] : array();
		$hth_htot  = (int) ( $hth_hs['total'] ?? 0 );
		$hth_hok   = (int) ( $hth_hs['ok'] ?? 0 );
		$hth_hwarn = (int) ( $hth_hs['warn'] ?? 0 );
		$hth_hfail = (int) ( $hth_hs['fail'] ?? 0 );
		$hth_hpct  = $hth_htot > 0 ? (int) round( ( ( $hth_hok * 100 + $hth_hwarn * 50 ) / ( $hth_htot * 100 ) ) * 100 ) : 0;
		$hth_ts_raw = isset( $hth_entry['timestamp'] ) ? $hth_entry['timestamp'] : '';
		$hth_hts   = strtotime( $hth_ts_raw );
		?>
	<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 20px;border-bottom:1px solid var(--hts-border-sub);font-size:12px;flex-wrap:wrap">
		<span style="color:var(--hts-text-3);font-family:var(--hts-mono);font-size:11px"><?php echo $hth_hts ? esc_html( mysql2date( 'j M Y H:i', $hth_ts_raw ) ) : '—'; ?></span>
		<span>
			<strong style="color:<?php echo $hth_hpct >= 80 ? 'var(--hts-success)' : ( $hth_hpct >= 50 ? 'var(--hts-caution)' : 'var(--hts-caution)' ); ?>"><?php echo (int) $hth_hpct; ?>%</strong>
			<?php
			printf(
				/* translators: 1: passing tests, 2: tests to watch, 3: failing tests. */
				esc_html__( ' · %1$s OK, %2$s to watch, %3$s to fix', 'hack-the-seo' ),
				esc_html( number_format_i18n( $hth_hok ) ),
				esc_html( number_format_i18n( $hth_hwarn ) ),
				esc_html( number_format_i18n( $hth_hfail ) )
			);
			?>
		</span>
		<span style="font-size:10px;color:var(--hts-text-3)"><?php echo esc_html( isset( $hth_entry['source'] ) ? $hth_entry['source'] : __( 'manual', 'hack-the-seo' ) ); ?></span>
	</div>
	<?php endforeach; ?>
</div>
<?php endif; ?>

<?php // ── Configuration ── ?>
<div class="hts-ds-card" style="margin-bottom:16px">
	<div class="hts-ds-card__body">
		<?php
		HTSFree_DS::out( HTSFree_DS::section_title(
			__( 'Monitoring', 'hack-the-seo' ),
			__( 'Email alerts, disabled by default. The email is sent from your server, to your address.', 'hack-the-seo' )
		) );
		?>
		<div style="display:flex;gap:24px;flex-wrap:wrap;align-items:flex-end">
			<?php
			// Case opt-in : c'est la clé « email_alerts » que send_alert() lit avant
			// d'envoyer quoi que ce soit. Sans elle, le champ « adresse » ci-dessous
			// ne servait à rien : aucun e-mail ne pouvait jamais partir.
			?>
			<div>
				<label for="hth-email-alerts" style="font-size:12px;font-weight:600;color:var(--hts-text);display:block;margin-bottom:8px"><?php esc_html_e( 'Receive alerts by email', 'hack-the-seo' ); ?></label>
				<label class="hts-onb-toggle"><input type="checkbox" id="hth-email-alerts" <?php checked( ! empty( $hth_config['email_alerts'] ) ); ?>><span class="sl"></span></label>
			</div>
			<div style="flex:1;min-width:220px">
				<label for="hth-alert-email" style="font-size:12px;font-weight:600;color:var(--hts-text);display:block;margin-bottom:4px"><?php esc_html_e( 'Alert address', 'hack-the-seo' ); ?></label>
				<?php
				HTSFree_DS::out( HTSFree_DS::input(
					array(
						'type'  => 'email',
						'id'    => 'hth-alert-email',
						'value' => esc_attr( isset( $hth_config['alert_email'] ) ? $hth_config['alert_email'] : get_option( 'admin_email' ) ),
						'style' => 'width:100%',
					)
				) );
				?>
				<?php // Texte exact : le diagnostic n'a PAS de tâche planifiée dans la version gratuite. ?>
				<div style="font-size:11px;color:var(--hts-text-3);margin-top:4px"><?php esc_html_e( 'If the box is checked, you get a message whenever a health check pauses a test. The health check runs from this screen, with the “Test everything” button.', 'hack-the-seo' ); ?></div>
			</div>
			<div>
				<?php
				HTSFree_DS::out( HTSFree_DS::button(
					__( 'Save', 'hack-the-seo' ),
					'primary',
					'sm',
					array(
						'type'    => 'button',
						'onclick' => 'hthSaveConfig()',
					)
				) );
				?>
			</div>
		</div>
		<div id="hth-config-msg" style="display:none;margin-top:8px;font-size:12px;font-weight:600"></div>
	</div>
</div>

<?php // ── Diagnostic détaillé ── ?>
<div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--hts-text-3);margin:20px 0 8px"><?php esc_html_e( 'Detailed health check', 'hack-the-seo' ); ?></div>
<div class="hts-ds-card" style="margin-bottom:16px;overflow:hidden">
	<?php
	$hth_last_group = '';
	foreach ( $hth_rows as $hth_row ) :
		if ( ! empty( $hth_row['g'] ) && $hth_row['g'] !== $hth_last_group ) :
			$hth_last_group = $hth_row['g'];
			?>
	<div style="padding:10px 20px;background:var(--hts-surface);border-bottom:1px solid var(--hts-border);font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--hts-text-3)"><?php echo esc_html( $hth_row['g'] ); ?></div>
		<?php endif; ?>
	<div style="display:flex;align-items:center;gap:12px;padding:10px 20px;border-bottom:1px solid var(--hts-border-sub);flex-wrap:wrap">
		<span style="width:8px;height:8px;border-radius:50%;flex-shrink:0;background:<?php echo 'ok' === $hth_row['s'] ? 'var(--hts-success)' : 'var(--hts-caution)'; ?>"></span>
		<span style="flex:1;min-width:150px;font-size:13px;font-weight:500;color:var(--hts-text)"><?php echo esc_html( $hth_row['n'] ); ?></span>
		<span style="font-size:12px;color:var(--hts-text-2);font-family:var(--hts-mono)"><?php echo esc_html( $hth_row['v'] ); ?></span>
	</div>
	<?php endforeach; ?>
</div>

<?php // ── Informations système ── ?>
<div class="hts-ds-card" style="margin-bottom:16px">
	<div class="hts-ds-card__body">
		<div style="font-size:11px;color:var(--hts-text-3);font-family:var(--hts-mono);line-height:1.8">
			<?php
			echo esc_html(
				sprintf(
					'Hack The SEO %s · WordPress %s · PHP %s · MySQL %s · %s · max_execution %ss',
					defined( 'HTSFREE_VERSION' ) ? HTSFREE_VERSION : '?',
					get_bloginfo( 'version' ),
					phpversion(),
					$wpdb->db_version(),
					defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '?',
					(string) ini_get( 'max_execution_time' )
				)
			);
			?>
		</div>
	</div>
</div>

<?php
// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
// Le bloc contient des valeurs injectees par PHP : elles sont posees en
// jetons dans un nowdoc, puis remplacees par strtr(). Aucun tampon de
// sortie n'est ouvert dans ce fichier (exigence de revue wordpress.org).
$hth_health_js = <<<'HTSJS'
(function(){
	var nonce   = __HTS_NONCE__;
	var ajaxUrl = __HTS_AJAXURL__;

	var L = {
		ok:       __HTS_T_OK__,
		warn:     __HTS_T_WARN__,
		fail:     __HTS_T_FAIL__,
		untested: __HTS_T_UNTESTED__,
		testAll:  __HTS_T_TESTALL__,
		running:  __HTS_T_RUNNING__,
		doneMsg:  __HTS_T_DONEMSG__,
		summary:  __HTS_T_SUMMARY__,
		errMsg:   __HTS_T_ERRMSG__,
		netErr:   __HTS_T_NETERR__,
		repair:   __HTS_T_REPAIR__,
		saved:    __HTS_T_SAVED__,
		error:    __HTS_T_ERROR__	};

	function post( action, data ) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', nonce);
		for ( var k in data ) { fd.append(k, data[k]); }
		return fetch( ajaxUrl, { method: 'POST', body: fd } ).then(function(r){ return r.json(); });
	}

	function badgeCss( status ) {
		if ( status === 'ok' )   { return 'background:var(--hts-success-bg);color:var(--hts-success)'; }
		if ( status === 'warn' ) { return 'background:var(--hts-caution-bg);color:var(--hts-caution)'; }
		if ( status === 'fail' ) { return 'background:var(--hts-warning-bg,rgba(251,146,60,.12));color:var(--hts-warning,#fb923c)'; }
		return 'background:var(--hts-surface);color:var(--hts-text-3)';
	}
	function badgeText( status ) {
		if ( status === 'ok' )   { return L.ok; }
		if ( status === 'warn' ) { return L.warn; }
		if ( status === 'fail' ) { return L.fail; }
		return L.untested;
	}

	function updateBadge( key, t ) {
		var b = document.getElementById('hth-badge-' + key);
		var m = document.getElementById('hth-msg-' + key);
		var r = document.getElementById('hth-repair-' + key);
		if ( b ) {
			b.textContent = badgeText( t.status );
			b.style.cssText = 'font-size:11px;font-weight:600;padding:3px 10px;border-radius:10px;white-space:nowrap;' + badgeCss( t.status );
		}
		if ( m ) { m.textContent = t.message || ''; }
		if ( r ) { r.style.display = t.status === 'ok' ? 'none' : 'inline-flex'; }
	}

	window.hthRunAll = function(){
		var btn  = document.getElementById('hth-run-all-btn');
		var prog = document.getElementById('hth-progress');
		var bar  = document.getElementById('hth-progress-bar');
		var txt  = document.getElementById('hth-progress-text');
		btn.disabled = true;
		btn.textContent = L.running;
		prog.style.display = 'block';
		bar.style.width = '30%';
		post('htsfree_health_run_all', {}).then(function(j){
			bar.style.width = '100%';
			if ( j.success && j.data && j.data.results ) {
				var tests = j.data.results, sum = j.data.summary || {};
				for ( var k in tests ) { updateBadge(k, tests[k]); }
				var det = document.getElementById('hth-score-detail');
				if ( det ) {
					det.textContent = L.summary
						.replace('%1$s', String(sum.ok || 0))
						.replace('%2$s', String(sum.warn || 0))
						.replace('%3$s', String(sum.fail || 0));
				}
				txt.textContent = L.doneMsg;
			} else {
				txt.textContent = L.errMsg;
			}
			btn.disabled = false;
			btn.textContent = L.testAll;
			setTimeout(function(){ prog.style.display = 'none'; }, 2500);
		}).catch(function(){
			btn.disabled = false;
			btn.textContent = L.testAll;
			txt.textContent = L.netErr;
		});
	};

	window.hthRunSingle = function( key, btn ){
		btn.disabled = true;
		var t = btn.textContent;
		btn.textContent = '…';
		post('htsfree_health_run_single', { test_key: key }).then(function(j){
			if ( j.success && j.data ) { updateBadge(key, j.data); }
			btn.disabled = false;
			btn.textContent = t;
		}).catch(function(){
			btn.disabled = false;
			btn.textContent = t;
		});
	};

	window.hthRepair = function( key, btn ){
		btn.disabled = true;
		btn.textContent = '…';
		post('htsfree_health_repair', { test_key: key }).then(function(j){
			btn.textContent = j.success ? L.ok : L.error;
			if ( j.success ) {
				setTimeout(function(){
					var row = document.getElementById('hth-row-' + key);
					var test = row ? row.querySelector('.hth-test-btn') : null;
					if ( test ) { hthRunSingle(key, test); }
				}, 500);
			}
			setTimeout(function(){ btn.disabled = false; btn.textContent = L.repair; }, 2000);
		}).catch(function(){
			btn.disabled = false;
			btn.textContent = L.repair;
		});
	};

	window.hthResetBreaker = function( key, btn ){
		btn.disabled = true;
		btn.textContent = '…';
		post('htsfree_health_reset_breaker', { test_key: key }).then(function(j){
			if ( j.success ) { btn.textContent = L.ok; }
			setTimeout(function(){ btn.disabled = false; }, 1500);
		}).catch(function(){ btn.disabled = false; });
	};

	window.hthSaveConfig = function(){
		var em  = document.getElementById('hth-alert-email').value;
		/* email_alerts : clé EXACTE attendue par ajax_save_config() puis relue par
		   send_alert(). L'écran envoyait « auto_repair » (jeté à la sauvegarde) et
		   jamais « email_alerts » → l'opt-in ne pouvait jamais passer à 1. */
		var ea  = document.getElementById('hth-email-alerts').checked ? '1' : '';
		var msg = document.getElementById('hth-config-msg');
		post('htsfree_health_save_config', { alert_email: em, email_alerts: ea }).then(function(j){
			msg.textContent = j.success ? L.saved : L.error;
			msg.style.color = j.success ? 'var(--hts-success)' : 'var(--hts-danger)';
			msg.style.display = 'block';
			setTimeout(function(){ msg.style.display = 'none'; }, 3000);
		});
	};
})();
HTSJS;

htsfree_inline_js(
	strtr(
		$hth_health_js,
		array(
			'__HTS_NONCE__'      => wp_json_encode( $hth_nonce ),
			'__HTS_AJAXURL__'    => wp_json_encode( admin_url( 'admin-ajax.php' ) ),
			'__HTS_T_OK__'       => wp_json_encode( __( 'OK', 'hack-the-seo' ) ),
			'__HTS_T_WARN__'     => wp_json_encode( __( 'To watch', 'hack-the-seo' ) ),
			'__HTS_T_FAIL__'     => wp_json_encode( __( 'To fix', 'hack-the-seo' ) ),
			'__HTS_T_UNTESTED__' => wp_json_encode( __( 'Not tested', 'hack-the-seo' ) ),
			'__HTS_T_TESTALL__'  => wp_json_encode( __( 'Test everything', 'hack-the-seo' ) ),
			'__HTS_T_RUNNING__'  => wp_json_encode( __( 'Analyzing…', 'hack-the-seo' ) ),
			'__HTS_T_DONEMSG__'  => wp_json_encode( __( 'Health check complete', 'hack-the-seo' ) ),
			'__HTS_T_SUMMARY__'  => wp_json_encode( /* translators: 1: passing tests, 2: tests to watch, 3: failing tests. */ __( '%1$s OK, %2$s to watch, %3$s to fix', 'hack-the-seo' ) ),
			'__HTS_T_ERRMSG__'   => wp_json_encode( __( 'The health check failed.', 'hack-the-seo' ) ),
			'__HTS_T_NETERR__'   => wp_json_encode( __( 'Network error.', 'hack-the-seo' ) ),
			'__HTS_T_REPAIR__'   => wp_json_encode( __( 'Repair', 'hack-the-seo' ) ),
			'__HTS_T_SAVED__'    => wp_json_encode( __( 'Saved', 'hack-the-seo' ) ),
			'__HTS_T_ERROR__'    => wp_json_encode( __( 'Error', 'hack-the-seo' ) ),
		)
	)
);
?>

<?php if ( ! $hth_embedded ) : ?>
<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>
<?php endif; ?>

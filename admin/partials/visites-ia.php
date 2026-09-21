<?php
/**
 * Hack The SEO : ecran « Robots IA » (slug htsfree-visites-ia), facon Analytics.
 *
 * Partial de RENDU uniquement : la sous-page est declaree par le loader
 * (slug `htsfree-visites-ia` -> hts_free_render_visites_ia()). Aucun
 * add_menu_page / add_submenu_page ici.
 *
 * REFONTE (specs-refonte-3-ecrans, ECRAN 2) : l'ecran est rebati sur le
 * squelette de admin/partials/analytics.php du payant v4.1.47 (hero KPI
 * sombre, toolbar de periodes, chart jour par jour, cartes Google / Visibilite
 * IA, insights, top pages, activite robots, contenu a rafraichir, table
 * engagement). PASSE PIXEL-PERFECT : hero sans titre visible (label + 4 tuiles
 * comme le payant, h1 en screen-reader-text), gap 16px, marges de section
 * 20/24px, periodes 15/30/90/365 en libelles courts, jauges et libelles du
 * chart alignes sur le payant. LEVIER : les donnees viennent de
 * HTS_Impact_Tracker::get_analytics_data($days) + get_crawl_insights()
 * (transient interne hts_free_analytics_v1_{days}, TTL 300 s), exactement
 * comme le dashboard. Il ne reste que 3 requetes locales bornees (serie
 * crawls IA / jour, periode precedente, derniere visite IA), mises en cache
 * dans le transient htsfree_via_crawl_v1_{days} (TTL 300 s).
 *
 * Frontiere MOAT (Guideline 5 wp.org) :
 * - REEL, jamais verrouille : tout wp_hts_crawls (robots IA/SEO, timeline,
 *   pages scannees) et tout wp_hts_visits (visites referees IA, sources,
 *   articles cites, engagement temps/scroll), stale_posts, insights.
 * - TEASER Pro honnete : la carte Google Search Console reprend la coquille
 *   pixel du payant mais aucun chiffre n'y est presente comme une mesure :
 *   badge « Example » + phrase d'explication VISIBLES pres des chiffres
 *   d'illustration (bloc aria-hidden, opacite reduite), badge Pro et lien
 *   « See plans » vers htsfree-upgrade. La serie Google du chart reste une chip
 *   verrouillee vers htsfree-upgrade, aucune fausse barre. Jamais de
 *   « Coming soon » ni « Unlock ».
 *
 * Cet ecran est en LECTURE SEULE : periode via liens ?days (pas de nonce :
 * une lecture d'ecran avec nonce produirait des liens qui expirent), toggles
 * IA / robots en JS client pur (aucun AJAX, aucun bouton mort).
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

// Garde explicite : cet ecran expose de la donnee d'administration.
if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hack-the-seo' ) );
}

if ( ! class_exists( 'HTSFree_DS' ) && defined( 'HTSFREE_PATH' ) && file_exists( HTSFREE_PATH . 'modules/class-hts-design-system.php' ) ) {
	require_once HTSFREE_PATH . 'modules/class-hts-design-system.php';
}
if ( ! class_exists( 'HTSFree_DS' ) ) {
	echo '<div class="wrap"><p>' . esc_html__( 'The design system is missing, so this screen cannot be displayed.', 'hack-the-seo' ) . '</p></div>';
	return;
}
if ( ! wp_style_is( 'htsfree-ds-tokens', 'enqueued' ) ) {
	HTSFree_DS::css();
}

// Helpers partages (catalogue $hts_free_ai_brands, hts_free_ai_logo, hts_google_g,
// hts_bleed_spark). Tous function_exists-guardes : pas de « Cannot redeclare »
// si le payant est actif.
include_once __DIR__ . '/_helpers.php';

/**
 * Duree lisible en secondes -> « 42s » / « 2min 05s ». Meme nom et meme
 * rendu que le payant (_helpers.php payant), garde function_exists pour la
 * cohabitation FR-2.
 *
 * @param  int $s Secondes.
 * @return string
 */
if ( ! function_exists( 'htsfree_url_test_crawler' ) ) :
/**
 * URL a proposer dans la commande curl de verification.
 *
 * PAS home_url(). Le detecteur sort immediatement sur
 * « if ( is_admin() || ! is_singular() ) return; » — voir detect_ai_bot() dans
 * modules/class-hts-impact-tracker.php, accroche a template_redirect priorite 1.
 * Or l'accueil PAR DEFAUT de WordPress liste les articles : is_singular() y est
 * FAUX. La commande affichee ici ne declenchait donc rien sur une install neuve.
 * L'utilisateur suivait l'instruction du produit, sur le premier ecran apres
 * activation, ne voyait rien s'inscrire, et en concluait que le module etait
 * casse. Corrige en 1.1.10.
 *
 * On vise donc une page REELLEMENT singuliere : le dernier contenu publie.
 * Repli sur l'accueil seulement si le site n'a rien publie — auquel cas il n'y
 * a de toute facon aucune page a faire visiter, et si l'accueil est une page
 * statique il est singulier lui aussi.
 *
 * @return string URL absolue.
 */
function htsfree_url_test_crawler() {
	$derniers = get_posts( array(
		'numberposts'      => 1,
		'post_type'        => array( 'post', 'page' ),
		'post_status'      => 'publish',
		'orderby'          => 'date',
		'order'            => 'DESC',
		'fields'           => 'ids',
		'suppress_filters' => false,
	) );
	if ( ! empty( $derniers[0] ) ) {
		$lien = get_permalink( $derniers[0] );
		if ( is_string( $lien ) && '' !== $lien ) {
			return $lien;
		}
	}
	return home_url( '/' );
}
endif;

if ( ! function_exists( 'htsfree_fmt_time' ) ) :
function htsfree_fmt_time( $s ) {
	$s = (int) $s;
	if ( $s < 60 ) {
		return $s . 's';
	}
	$m   = floor( $s / 60 );
	$sec = $s % 60;
	return $m . 'min' . ( $sec > 0 ? ' ' . $sec . 's' : '' );
}
endif;

/**
 * Categorie d'un robot (ia|seo), avec repli si le module de suivi n'est pas
 * charge. Sert de garde-fou : la colonne bot_category des bases qui ont connu
 * la version complete contient des valeurs heritees ('search') qui feraient
 * compter Googlebot comme un robot IA.
 *
 * @param  string $slug Slug du robot.
 * @return string 'ai'|'seo'
 */
if ( ! function_exists( 'htsfree_bot_category' ) ) :
function htsfree_bot_category( $slug ) {
	if ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'bot_category' ) ) {
		return HTSFree_Impact_Tracker::bot_category( $slug );
	}
	$seo = array( 'googlebot', 'bingbot', 'yandex', 'baidu', 'duckduckgo', 'semrush', 'ahrefs', 'moz', 'screaming' );
	return in_array( strtolower( (string) $slug ), $seo, true ) ? 'seo' : 'ai';
}
endif;

/**
 * Liste des slugs de robots IA (pour la clause IN des 3 requetes crawls).
 *
 * @return array
 */
if ( ! function_exists( 'htsfree_ai_bot_slugs' ) ) :
function htsfree_ai_bot_slugs() {
	$slugs = array();
	if ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'ai_bot_slugs' ) ) {
		$slugs = (array) HTSFree_Impact_Tracker::ai_bot_slugs();
	}
	if ( empty( $slugs ) ) {
		$slugs = array( 'chatgpt', 'perplexity', 'claude', 'gemini', 'copilot', 'cohere', 'meta', 'apple', 'common' );
	}
	return $slugs;
}
endif;

/* -------------------------------------------------------------------------
 * Periode. 4 valeurs IDENTIQUES au payant (15/30/90/365, retention module =
 * 13 mois) : tout le reste retombe sur 30 j. Lecture d'ecran pure : pas de
 * nonce. Deux jeux de libelles : courts pour les pills de la toolbar (meme
 * gabarit que le payant), longs pour les phrases (titre du chart).
 * ---------------------------------------------------------------------- */
$hts_days_allowed = array( 15, 30, 90, 365 );
$hts_days         = isset( $_GET['days'] ) ? (int) $_GET['days'] : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( ! in_array( $hts_days, $hts_days_allowed, true ) ) {
	$hts_days = 30;
}
$hts_base_url      = admin_url( 'admin.php?page=htsfree-visites-ia' );
$hts_upgrade_url   = admin_url( 'admin.php?page=htsfree-upgrade' );
$hts_period_labels = array(
	15  => _x( '15d', 'abbreviated period pill: 15 days', 'hack-the-seo' ),
	30  => _x( '30d', 'abbreviated period pill: 30 days', 'hack-the-seo' ),
	90  => _x( '90d', 'abbreviated period pill: 90 days', 'hack-the-seo' ),
	365 => _x( '12m', 'abbreviated period pill: 12 months', 'hack-the-seo' ),
);
$hts_period_long   = array(
	15  => __( '15 days', 'hack-the-seo' ),
	30  => __( '30 days', 'hack-the-seo' ),
	90  => __( '90 days', 'hack-the-seo' ),
	365 => __( '12 months', 'hack-the-seo' ),
);

global $wpdb, $htsfree_ai_brands;
$hts_visits_table = $wpdb->prefix . 'hts_visits';
$hts_crawls_table = $wpdb->prefix . 'hts_crawls';

// Les tables sont creees par HTS_Impact_Tracker. Absentes = suivi pas demarre.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$hts_has_visits = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hts_visits_table ) ) === $hts_visits_table );
$hts_has_crawls = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hts_crawls_table ) ) === $hts_crawls_table );
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$hts_tables_ready = ( $hts_has_visits && $hts_has_crawls && class_exists( 'HTSFree_Impact_Tracker' ) );

/* -------------------------------------------------------------------------
 * Donnees. UNE source : HTS_Impact_Tracker::get_analytics_data($days)
 * (transient interne 300 s) + get_crawl_insights(). Zero SQL par bloc.
 * ---------------------------------------------------------------------- */
$hts_ana      = array();
$hts_insights = array();
if ( $hts_tables_ready ) {
	$hts_tracker  = new HTSFree_Impact_Tracker();
	$hts_ana      = $hts_tracker->get_analytics_data( $hts_days );
	$hts_insights = (array) $hts_tracker->get_crawl_insights();
}

// Beacon visiteur (wp_hts_visits) : visites HUMAINES arrivees depuis un chat IA.
$hts_ai_total     = (int) ( $hts_ana['ai_total'] ?? 0 );
$hts_ai_prev      = (int) ( $hts_ana['ai_prev'] ?? 0 );
$hts_ai_trend     = (float) ( $hts_ana['ai_trend'] ?? 0 );
$hts_ai_sources   = is_array( $hts_ana['ai_sources'] ?? null ) ? $hts_ana['ai_sources'] : array();
$hts_top_articles = is_array( $hts_ana['top_articles'] ?? null ) ? $hts_ana['top_articles'] : array();
$hts_top_engaged  = is_array( $hts_ana['top_engaged'] ?? null ) ? $hts_ana['top_engaged'] : array();
$hts_daily_visits = is_array( $hts_ana['daily'] ?? null ) ? $hts_ana['daily'] : array();
$hts_stale_posts  = is_array( $hts_ana['stale_posts'] ?? null ) ? $hts_ana['stale_posts'] : array();
$hts_crawl        = is_array( $hts_ana['crawl'] ?? null ) ? $hts_ana['crawl'] : array();

/* -------------------------------------------------------------------------
 * Split robots IA / moteurs. Le slug fait foi : une categorie heritee autre
 * que 'ai'/'seo' ('search' sur les bases venues du payant) est reclassee par
 * hts_free_bot_category, et les totaux sont recomposes depuis les lignes
 * corrigees (les valeurs heritees sont ignorees par cat_totals du module).
 * ---------------------------------------------------------------------- */
$hts_ai_bots  = array();
$hts_seo_bots = array();
$hts_cat_ai   = 0;
$hts_cat_seo  = 0;
$hts_max_bot  = 1;
if ( ! empty( $hts_crawl['bot_sources'] ) && is_array( $hts_crawl['bot_sources'] ) ) {
	foreach ( $hts_crawl['bot_sources'] as $hts_slug => $hts_info ) {
		$hts_col = strtolower( (string) ( $hts_info['category'] ?? '' ) );
		$hts_cat = in_array( $hts_col, array( 'ai', 'seo' ), true ) ? $hts_col : htsfree_bot_category( $hts_slug );
		$hts_row = array(
			'count' => (int) ( $hts_info['count'] ?? 0 ),
			'label' => (string) ( $hts_info['label'] ?? ucfirst( (string) $hts_slug ) ),
			'color' => (string) ( $hts_info['color'] ?? '#6366f1' ),
		);
		if ( 'seo' === $hts_cat ) {
			$hts_seo_bots[ $hts_slug ] = $hts_row;
			$hts_cat_seo              += $hts_row['count'];
		} else {
			$hts_ai_bots[ $hts_slug ] = $hts_row;
			$hts_cat_ai              += $hts_row['count'];
		}
		$hts_max_bot = max( $hts_max_bot, $hts_row['count'] );
	}
}
$hts_cat_total   = $hts_cat_ai + $hts_cat_seo;
$hts_all_bots    = $hts_ai_bots + $hts_seo_bots;
$hts_ai_pct      = $hts_cat_total > 0 ? (int) round( $hts_cat_ai / $hts_cat_total * 100 ) : 0;
$hts_crawl_total = (int) ( $hts_crawl['total'] ?? 0 );

/* -------------------------------------------------------------------------
 * Complement crawls (3 requetes bornees, preparees, cache 300 s) :
 * la serie « passages robots IA / jour » (le moat server-side, peuplee meme
 * sans beacon), la periode precedente (trend honnete du hero) et la derniere
 * visite IA (badge). get_analytics_data ne les fournit pas.
 * ---------------------------------------------------------------------- */
$hts_crawl_daily_map = array();
$hts_ai_crawl_prev   = 0;
$hts_last_seen       = '';
if ( $hts_tables_ready ) {
	$hts_extras = get_transient( 'htsfree_via_crawl_v1_' . $hts_days );
	if ( ! is_array( $hts_extras ) ) {
		$hts_extras      = array( 'daily' => array(), 'prev' => 0, 'last_seen' => '' );
		$hts_cutoff      = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $hts_days . ' days' ) );
		$hts_cutoff_prev = gmdate( 'Y-m-d H:i:s', strtotime( '-' . ( $hts_days * 2 ) . ' days' ) );
		$hts_ai_slugs    = htsfree_ai_bot_slugs();
		$hts_ai_ph       = implode( ',', array_fill( 0, count( $hts_ai_slugs ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Custom plugin table (wp_hts_crawls): table name is $wpdb->prefix and the IN() list is built from array_fill() '%s' placeholders, all user values bound via $wpdb->prepare(); results cached in a transient. No core API exists for this table.
		$hts_daily_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(crawled_at) AS day, COUNT(*) AS cnt
				 FROM {$wpdb->prefix}hts_crawls
				 WHERE bot_source IN ({$hts_ai_ph}) AND crawled_at >= %s
				 GROUP BY DATE(crawled_at)
				 ORDER BY day ASC",
				array_merge( $hts_ai_slugs, array( $hts_cutoff ) )
			)
		);
		foreach ( (array) $hts_daily_rows as $hts_d ) {
			$hts_extras['daily'][ (string) $hts_d->day ] = (int) $hts_d->cnt;
		}

		// Periode precedente de meme duree : une tendance n'a de sens qu'a duree egale.
		$hts_extras['prev'] = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}hts_crawls
				 WHERE bot_source IN ({$hts_ai_ph}) AND crawled_at >= %s AND crawled_at < %s",
				array_merge( $hts_ai_slugs, array( $hts_cutoff_prev, $hts_cutoff ) )
			)
		);

		$hts_extras['last_seen'] = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(crawled_at) FROM {$wpdb->prefix}hts_crawls WHERE bot_source IN ({$hts_ai_ph})",
				$hts_ai_slugs
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		set_transient( 'htsfree_via_crawl_v1_' . $hts_days, $hts_extras, 300 );
	}
	$hts_crawl_daily_map = (array) ( $hts_extras['daily'] ?? array() );
	$hts_ai_crawl_prev   = (int) ( $hts_extras['prev'] ?? 0 );
	$hts_last_seen       = (string) ( $hts_extras['last_seen'] ?? '' );
}

// Serie du chart : passages robots IA / jour, tous les jours de la periode.
$hts_chart_days = array();
$hts_chart_max  = 1;
$hts_chart_sum  = 0;
for ( $hts_i = $hts_days - 1; $hts_i >= 0; $hts_i-- ) {
	$hts_key   = gmdate( 'Y-m-d', strtotime( "-{$hts_i} days" ) );
	$hts_count = isset( $hts_crawl_daily_map[ $hts_key ] ) ? (int) $hts_crawl_daily_map[ $hts_key ] : 0;
	$hts_chart_days[] = array( 'day' => $hts_key, 'count' => $hts_count );
	$hts_chart_max    = max( $hts_chart_max, $hts_count );
	$hts_chart_sum   += $hts_count;
}

// Trend du hero (tuile 1) : passages robots IA vs periode precedente. Honnete :
// affiche seulement si la periode precedente a des donnees (sinon un « +100 % »
// mecanique) et si la variation n'est pas nulle. La valeur de la tuile 1 est
// $hts_chart_sum (somme de la serie slug-based) : sur une base heritee du
// payant, bot_sources peut porter deux categories pour un meme slug et
// ecraser un compte ; la serie par slug ne se fait pas avoir, et la tuile
// reste exactement la somme des barres du chart juste en dessous.
$hts_ai_crawl_trend = 0;
if ( $hts_ai_crawl_prev > 0 ) {
	$hts_ai_crawl_trend = (int) round( ( $hts_chart_sum - $hts_ai_crawl_prev ) / $hts_ai_crawl_prev * 100 );
}

// Sparkline Visibilite IA : jours pleins termines HIER (aujourd'hui = journee
// partielle, exclue), meme regle que le payant et le dashboard.
$hts_ai_spark_pad = array();
for ( $hts_i = $hts_days; $hts_i >= 1; $hts_i-- ) {
	$hts_ai_spark_pad[ gmdate( 'Y-m-d', strtotime( "-{$hts_i} days" ) ) ] = 0;
}
foreach ( $hts_daily_visits as $hts_dd ) {
	if ( isset( $hts_dd['day'], $hts_ai_spark_pad[ $hts_dd['day'] ] ) ) {
		$hts_ai_spark_pad[ $hts_dd['day'] ] = (int) ( $hts_dd['ai'] ?? 0 );
	}
}
$hts_ai_spark = array_values( $hts_ai_spark_pad );

// Top pages : citations beacon d'abord, repli honnete sur les pages les plus
// scannees par les robots IA (les deux sont locales et reelles).
$hts_cited = array();
foreach ( $hts_top_articles as $hts_a ) {
	$hts_pid = (int) ( $hts_a['post_id'] ?? 0 );
	if ( $hts_pid <= 0 || ! get_post( $hts_pid ) ) {
		continue;
	}
	$hts_cited[] = array(
		'post_id' => $hts_pid,
		'title'   => (string) ( $hts_a['title'] ?? get_the_title( $hts_pid ) ),
		'count'   => (int) ( $hts_a['ai_visits'] ?? 0 ),
	);
}
$hts_scanned = array();
if ( ! empty( $hts_crawl['top_scanned'] ) && is_array( $hts_crawl['top_scanned'] ) ) {
	foreach ( $hts_crawl['top_scanned'] as $hts_s ) {
		$hts_pid = (int) ( $hts_s['post_id'] ?? 0 );
		if ( $hts_pid <= 0 || ! get_post( $hts_pid ) ) {
			continue;
		}
		$hts_scanned[] = array(
			'post_id' => $hts_pid,
			'title'   => (string) ( $hts_s['title'] ?? get_the_title( $hts_pid ) ),
			'count'   => (int) ( $hts_s['scans'] ?? 0 ),
		);
	}
}

$hts_llms_enabled = ( '1' === (string) get_option( 'htsfree_llmstxt_enabled', '1' ) );

/* -------------------------------------------------------------------------
 * Tuiles KPI du hero : 4 valeurs 100 % locales (zero GSC dans le hero).
 * ---------------------------------------------------------------------- */
$hts_hero_kpis = array(
	array(
		'label' => __( 'AI crawler passages', 'hack-the-seo' ),
		'value' => number_format_i18n( $hts_chart_sum ),
		'trend' => ( $hts_ai_crawl_prev > 0 && $hts_chart_sum > 0 && 0 !== $hts_ai_crawl_trend ) ? $hts_ai_crawl_trend : null,
		'sub'   => __( 'detected on your server', 'hack-the-seo' ),
	),
	array(
		'label' => __( 'Visits from an AI', 'hack-the-seo' ),
		'value' => number_format_i18n( $hts_ai_total ),
		'trend' => ( $hts_ai_prev > 0 && $hts_ai_total > 0 && 0 !== (int) round( $hts_ai_trend ) ) ? (int) round( $hts_ai_trend ) : null,
		'sub'   => __( 'from ChatGPT, Claude, Perplexity...', 'hack-the-seo' ),
	),
	array(
		'label' => __( 'Distinct AI crawlers', 'hack-the-seo' ),
		'value' => number_format_i18n( count( $hts_ai_bots ) ),
		'trend' => null,
		'sub'   => __( 'seen in this period', 'hack-the-seo' ),
	),
	array(
		'label' => __( 'AI share of crawl', 'hack-the-seo' ),
		'value' => $hts_cat_total > 0 ? number_format_i18n( $hts_ai_pct ) . '%' : '&#8212;',
		'trend' => null,
		'sub'   => __( 'of all crawler passages', 'hack-the-seo' ),
	),
);
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>

<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
$hts_via_css = <<<'HTSCSS'
.hts-via-kpis{display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:16px}
@media(max-width:960px){.hts-via-kpis{grid-template-columns:1fr 1fr}}
@media(max-width:782px){
	.hts-via-grid-2{grid-template-columns:1fr !important}
	.hts-via-kpis{grid-template-columns:1fr 1fr}
}
HTSCSS;
htsfree_inline_css( $hts_via_css );
?>

<?php // ══ 1. HERO sombre : label + 4 tuiles KPI locales, EXACTEMENT la structure du payant (pas de titre visible, h1 en screen-reader-text pour l'accessibilite). ══ ?>
<div class="hts-hero" style="position:relative;overflow:hidden;margin-bottom:20px">
	<div style="position:absolute;top:-40px;right:-40px;width:200px;height:200px;border-radius:50%;background:radial-gradient(circle,rgba(45,127,249,.08) 0%,transparent 70%);pointer-events:none"></div>
	<div style="position:relative;z-index:1">
		<h1 class="screen-reader-text"><?php esc_html_e( 'Analytics', 'hack-the-seo' ); ?></h1>
		<div style="display:flex;align-items:center;gap:8px;margin-bottom:14px">
			<?php HTSFree_DS::out( HTSFree_DS::icon( 'chart', 16, 'rgba(255,255,255,.4)' ) ); ?>
			<span style="font-size:11px;font-weight:600;color:rgba(255,255,255,.4);text-transform:uppercase;letter-spacing:.08em"><?php esc_html_e( 'AI visibility of your site', 'hack-the-seo' ); ?></span>
		</div>
		<div class="hts-via-kpis">
			<?php foreach ( $hts_hero_kpis as $hts_k ) : ?>
			<div style="padding:16px 18px;border-radius:14px;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.06)">
				<div style="font-size:10px;font-weight:600;color:rgba(255,255,255,.35);text-transform:uppercase;letter-spacing:.06em;margin-bottom:8px"><?php echo esc_html( $hts_k['label'] ); ?></div>
				<div style="display:flex;align-items:baseline;gap:8px">
					<span style="font-size:26px;font-weight:800;color:#fff;letter-spacing:-.03em"><?php echo ( '&#8212;' === $hts_k['value'] ) ? '&#8212;' : esc_html( $hts_k['value'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed HTML entity placeholder for an empty value (FR house rule: no raw em dash). ?></span>
					<?php if ( null !== $hts_k['trend'] ) : ?>
					<span style="font-size:12px;font-weight:700;color:<?php echo $hts_k['trend'] > 0 ? 'var(--hts-success)' : 'var(--hts-danger)'; ?>"><?php echo esc_html( ( $hts_k['trend'] > 0 ? '+' : '' ) . number_format_i18n( $hts_k['trend'] ) . '%' ); ?></span>
					<?php endif; ?>
				</div>
				<div style="font-size:11px;color:rgba(255,255,255,.3);margin-top:4px"><?php echo esc_html( $hts_k['sub'] ); ?></div>
			</div>
			<?php endforeach; ?>
		</div>
	</div>
</div>

<?php // ══ 2. TOOLBAR : 4 periodes (liens ?days, lecture seule) + badge derniere visite IA. ══ ?>
<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:24px;flex-wrap:wrap">
	<div class="hts-ds-tabs">
		<?php foreach ( $hts_days_allowed as $hts_d ) : ?>
			<a href="<?php echo esc_url( add_query_arg( 'days', $hts_d, $hts_base_url ) ); ?>"
				class="hts-ds-tabs__item<?php echo ( $hts_d === $hts_days ) ? ' hts-ds-tabs__item--active' : ''; ?>"
				style="text-decoration:none"><?php echo esc_html( $hts_period_labels[ $hts_d ] ); ?></a>
		<?php endforeach; ?>
	</div>
	<?php if ( $hts_last_seen ) : ?>
	<span style="font-size:11px;color:var(--hts-text-3)">
		<?php
		printf(
			/* translators: %s: date and time of the most recent AI bot visit. */
			esc_html__( 'Last AI visit: %s', 'hack-the-seo' ),
			/* translators: PHP date format, see https://www.php.net/manual/datetime.format.php */
			// crawled_at is stored in site-local time (current_time('mysql')); mysql2date reads it
			// in the site timezone and renders it correctly (no spurious +0000 / double offset).
			esc_html( mysql2date( _x( 'M j, Y H:i', 'date format with time', 'hack-the-seo' ), $hts_last_seen ) )
		);
		?>
	</span>
	<?php endif; ?>
</div>

<?php if ( ! $hts_tables_ready ) : ?>

	<?php
	// Tables pas encore creees (ou module absent) : etat vide global honnete,
	// pas de requetes sur des tables inexistantes.
	HTSFree_DS::out( HTSFree_DS::empty_state(
		__( 'The visit log has not been created yet', 'hack-the-seo' ),
		__( 'It is created automatically the first time your site loads. Reload a public page, then come back here.', 'hack-the-seo' )
	) );
	?>

	<div class="hts-ds-card" style="margin-top:16px">
		<div class="hts-ds-card__body">
			<?php
			HTSFree_DS::out( HTSFree_DS::section_title(
				__( 'How to check right now', 'hack-the-seo' ),
				__( 'Simulate an AI crawler visit from a terminal: the visit shows up on this screen.', 'hack-the-seo' )
			) );
			HTSFree_DS::out( HTSFree_DS::code( 'curl -A "GPTBot" ' . htsfree_url_test_crawler() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTS_DS::code() echappe via esc_html().
			?>
			<div style="font-size:12px;color:var(--hts-text-3);margin-top:10px;line-height:1.5">
				<?php esc_html_e( 'Detection happens on the server, from the crawler signature. No script is added to your pages.', 'hack-the-seo' ); ?>
			</div>
		</div>
	</div>

<?php else : ?>

	<?php // ══ 3. CHART : passages robots IA jour par jour (REEL). Serie Google = chip Pro verrouillee (meme gabarit que le bouton Google du payant), aucune fausse barre. ══ ?>
	<div class="hts-ds-card" style="padding:22px 24px;margin-bottom:20px">
		<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;flex-wrap:wrap;gap:8px">
			<span style="font-size:14px;font-weight:700;color:var(--hts-text)">
				<?php
				printf(
					/* translators: %s: selected period label (15 days, 30 days...). */
					esc_html__( 'Crawler traffic, last %s', 'hack-the-seo' ),
					esc_html( $hts_period_long[ $hts_days ] )
				);
				?>
			</span>
			<div style="display:flex;gap:12px;align-items:center">
				<a href="<?php echo esc_url( $hts_upgrade_url ); ?>"
					title="<?php esc_attr_e( 'Google clicks day by day come from Search Console and are available with a Hack The SEO subscription.', 'hack-the-seo' ); ?>"
					style="display:flex;align-items:center;gap:5px;padding:4px 10px;border-radius:6px;background:var(--hts-accent-bg);font-size:11px;font-weight:600;color:var(--hts-accent);text-decoration:none">
					<?php HTSFree_DS::out( htsfree_google_g( 12 ) ); ?> <?php esc_html_e( 'Google', 'hack-the-seo' ); ?><?php HTSFree_DS::out( HTSFree_DS::pro_badge() ); ?>
				</a>
				<button type="button" id="hts-toggle-ia" style="display:flex;align-items:center;gap:5px;padding:4px 10px;border-radius:6px;border:none;background:var(--hts-geo-soft);cursor:pointer;font-family:var(--hts-font);font-size:11px;font-weight:600;color:var(--hts-geo);transition:all .15s">
					<?php HTSFree_DS::out( HTSFree_DS::icon( 'bot', 12, 'var(--hts-geo)' ) ); ?> <?php esc_html_e( 'AI', 'hack-the-seo' ); ?>
				</button>
			</div>
		</div>
		<?php if ( $hts_chart_sum > 0 ) : ?>
			<?php $hts_gap = count( $hts_chart_days ) > 60 ? 1 : ( count( $hts_chart_days ) > 12 ? 2 : 6 ); ?>
		<div style="position:relative;height:146px">
			<div style="display:flex;gap:<?php echo (int) $hts_gap; ?>px;height:100%;position:relative">
				<?php foreach ( $hts_chart_days as $hts_d ) : ?>
					<?php $hts_h = max( 1, (int) round( $hts_d['count'] / $hts_chart_max * 114 ) ); ?>
				<div style="flex:1;position:relative"
					title="<?php echo esc_attr( wp_date( _x( 'M j', 'short date format', 'hack-the-seo' ), strtotime( $hts_d['day'] . ' 12:00:00 +0000' ) ) . ' : ' . sprintf( /* translators: %s: number of AI bot passages. */ _n( '%s AI passage', '%s AI passages', (int) $hts_d['count'], 'hack-the-seo' ), number_format_i18n( (int) $hts_d['count'] ) ) ); ?>">
					<div class="hts-bar-ia" style="position:absolute;bottom:16px;left:0;right:0;height:<?php echo (int) $hts_h; ?>px;background:<?php echo $hts_d['count'] > 0 ? 'var(--hts-geo)' : 'var(--hts-border-sub)'; ?>;opacity:.75;border-radius:3px 3px 0 0"></div>
					<?php if ( count( $hts_chart_days ) <= 31 ) : ?>
					<div style="position:absolute;bottom:0;left:0;right:0;text-align:center;font-size:<?php echo count( $hts_chart_days ) > 12 ? 7 : 10; ?>px;color:var(--hts-faint);line-height:1"><?php echo esc_html( gmdate( 'j', strtotime( $hts_d['day'] ) ) ); ?></div>
					<?php endif; ?>
				</div>
				<?php endforeach; ?>
			</div>
		</div>
			<?php if ( count( $hts_chart_days ) > 31 ) : ?>
		<div style="display:flex;justify-content:space-between;font-size:10px;color:var(--hts-text-3);margin-top:6px">
			<span><?php echo esc_html( wp_date( _x( 'M j', 'short date format', 'hack-the-seo' ), strtotime( $hts_chart_days[0]['day'] . ' 12:00:00 +0000' ) ) ); ?></span>
			<span><?php echo esc_html( wp_date( _x( 'M j', 'short date format', 'hack-the-seo' ), strtotime( $hts_chart_days[ count( $hts_chart_days ) - 1 ]['day'] . ' 12:00:00 +0000' ) ) ); ?></span>
		</div>
			<?php endif; ?>
		<?php else : ?>
		<div style="text-align:center;padding:40px 0;font-size:12px;color:var(--hts-text-3)">
			<?php esc_html_e( 'Tracking has started. Data will appear here with the first crawler passages.', 'hack-the-seo' ); ?>
		</div>
		<?php endif; ?>
	</div>

	<?php if ( 0 === $hts_crawl_total ) : ?>
	<?php // Aide « verifier tout de suite » : uniquement tant qu'aucun crawl n'est enregistre. ?>
	<div class="hts-ds-card" style="margin-bottom:16px">
		<div class="hts-ds-card__body">
			<?php
			HTSFree_DS::out( HTSFree_DS::section_title(
				__( 'How to check right now', 'hack-the-seo' ),
				__( 'Simulate an AI crawler visit from a terminal: the visit shows up on this screen.', 'hack-the-seo' )
			) );
			HTSFree_DS::out( HTSFree_DS::code( 'curl -A "GPTBot" ' . htsfree_url_test_crawler() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTS_DS::code() echappe via esc_html().
			?>
			<div style="font-size:12px;color:var(--hts-text-3);margin-top:10px;line-height:1.5">
				<?php esc_html_e( 'Detection happens on the server, from the crawler signature. No script is added to your pages.', 'hack-the-seo' ); ?>
			</div>
		</div>
	</div>
	<?php endif; ?>

	<?php // ══ 4 + 5. Carte Google (coquille pixel du payant en TEASER Pro honnete : badge Example + phrase visibles, chiffres d'illustration aria-hidden, lien See plans) et carte Visibilite IA (REELLE). ══ ?>
	<div class="hts-via-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px">

		<div class="hts-ds-card" style="padding:22px 24px 0;display:flex;flex-direction:column;overflow:hidden">
			<?php // Entete VISIBLE, meme gabarit que le payant (logo 20 + « Google » 14/700 + badge statut) : ici badge Pro + tag Example + lien See plans. ?>
			<div style="display:flex;align-items:center;gap:8px;margin-bottom:16px">
				<?php HTSFree_DS::out( htsfree_google_g( 20 ) ); ?>
				<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php esc_html_e( 'Google', 'hack-the-seo' ); ?></span>
				<?php HTSFree_DS::out( HTSFree_DS::pro_badge( 'margin-left:0;' ) ); ?>
				<span style="font-size:9px;font-weight:700;padding:2px 8px;border-radius:6px;background:var(--hts-caution-bg);color:var(--hts-caution);text-transform:uppercase;letter-spacing:.04em"><?php esc_html_e( 'Example', 'hack-the-seo' ); ?></span>
				<a href="<?php echo esc_url( $hts_upgrade_url ); ?>" style="margin-left:auto;font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none"><?php esc_html_e( 'See plans', 'hack-the-seo' ); ?></a>
			</div>
			<?php
			// Coquille KPI 2x2 du payant, en ILLUSTRATION : bloc aria-hidden
			// (les lecteurs d'ecran recoivent la phrase ci-dessus, pas les faux
			// chiffres) et opacite reduite pour marquer l'apercu a l'oeil.
			$hts_gsc_demo  = array(
				array( __( 'Clicks', 'hack-the-seo' ), number_format_i18n( 194 ), 'var(--hts-accent)' ),
				array( __( 'Impressions', 'hack-the-seo' ), number_format_i18n( 69756 ), 'var(--hts-text)' ),
				array( __( 'Avg. position', 'hack-the-seo' ), number_format_i18n( 27.4, 1 ), 'var(--hts-success)' ),
				array( __( 'Avg. CTR', 'hack-the-seo' ), number_format_i18n( 0.28, 2 ) . '%', 'var(--hts-text)' ),
			);
			$hts_gsc_shell = '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px">';
			foreach ( $hts_gsc_demo as $hts_g ) {
				$hts_gsc_shell .= '<div style="padding:10px 12px;border-radius:var(--hts-radius-sm);background:var(--hts-surface)">'
					. '<div style="font-size:10px;color:var(--hts-text-3);margin-bottom:2px">' . esc_html( $hts_g[0] ) . '</div>'
					. '<div style="font-size:20px;font-weight:800;color:' . esc_attr( $hts_g[2] ) . ';letter-spacing:-.03em">' . esc_html( $hts_g[1] ) . '</div></div>';
			}
			$hts_gsc_shell .= '</div>';
			?>
			<div aria-hidden="true" style="opacity:.6"><?php HTSFree_DS::out( $hts_gsc_shell ); ?></div>
			<?php // Phrase VISIBLE juste sous les chiffres : jamais presentes comme une mesure. ?>
			<div style="font-size:10px;font-style:italic;color:var(--hts-text-3);line-height:1.5;margin:-4px 0 10px">
				<?php esc_html_e( 'Example figures shown for illustration. Connect Search Console with the Pro plan to see your real data.', 'hack-the-seo' ); ?>
			</div>
			<div style="flex:1"></div>
			<?php
			// Sparkline d'illustration (30 points plausibles), meme moteur de
			// rendu et meme position bord a bord que le payant. aria-hidden aussi.
			?>
			<div aria-hidden="true" style="opacity:.6;line-height:0"><?php HTSFree_DS::out( htsfree_bleed_spark( array( 4, 5, 3, 6, 8, 5, 3, 4, 7, 6, 9, 7, 5, 5, 7, 8, 11, 8, 6, 6, 9, 10, 8, 7, 9, 11, 13, 10, 8, 12 ), 'var(--hts-accent)', 50 ) ); ?></div>
		</div>

		<?php // Visibilite IA : pipeline visites local, meme rendu que le payant, prouve par le dashboard. ?>
		<div class="hts-ds-card" style="padding:22px 24px 0;background:linear-gradient(180deg,var(--hts-geo-soft),var(--hts-bg));border:1px solid var(--hts-geo-border);display:flex;flex-direction:column;overflow:hidden">
			<div style="display:flex;align-items:center;gap:8px;margin-bottom:16px">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'bot', 18, 'var(--hts-geo)' ) ); ?>
				<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php esc_html_e( 'AI visibility', 'hack-the-seo' ); ?></span>
				<?php if ( $hts_ai_prev > 0 && $hts_ai_total > 0 && 0 !== (int) round( $hts_ai_trend ) ) : ?>
				<span style="font-size:12px;font-weight:700;color:<?php echo $hts_ai_trend > 0 ? 'var(--hts-success)' : 'var(--hts-danger)'; ?>"><?php echo esc_html( ( $hts_ai_trend > 0 ? '+' : '' ) . number_format_i18n( (int) round( $hts_ai_trend ) ) . '%' ); ?></span>
				<?php endif; ?>
			</div>
			<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
				<div style="padding:10px 12px;border-radius:var(--hts-radius-sm);background:rgba(255,255,255,.7)">
					<div style="font-size:10px;color:var(--hts-text-3);margin-bottom:2px"><?php esc_html_e( 'Visits from AI chats', 'hack-the-seo' ); ?></div>
					<div style="font-size:20px;font-weight:800;color:var(--hts-geo);letter-spacing:-.03em"><?php echo esc_html( number_format_i18n( $hts_ai_total ) ); ?></div>
				</div>
				<div style="padding:10px 12px;border-radius:var(--hts-radius-sm);background:rgba(255,255,255,.7)">
					<div style="font-size:10px;color:var(--hts-text-3);margin-bottom:2px"><?php esc_html_e( 'Articles cited by AI', 'hack-the-seo' ); ?></div>
					<div style="font-size:20px;font-weight:800;color:var(--hts-success);letter-spacing:-.03em"><?php echo esc_html( number_format_i18n( count( $hts_cited ) ) ); ?></div>
				</div>
			</div>
			<?php if ( ! empty( $hts_ai_sources ) ) : ?>
				<?php
				$hts_max_src = max( 1, (int) ( $hts_ai_sources[0]['count'] ?? 1 ) );
				foreach ( array_slice( $hts_ai_sources, 0, 6 ) as $hts_si => $hts_sr ) :
					$hts_src_slug = (string) ( $hts_sr['source'] ?? '' );
					$hts_src_cnt  = (int) ( $hts_sr['count'] ?? 0 );
					$hts_src_pct  = (int) round( $hts_src_cnt / $hts_max_src * 100 );
					$hts_src_col  = is_array( $htsfree_ai_brands ) && isset( $htsfree_ai_brands[ $hts_src_slug ]['color'] )
						? $htsfree_ai_brands[ $hts_src_slug ]['color']
						: ( method_exists( 'HTSFree_Impact_Tracker', 'source_color' ) ? HTSFree_Impact_Tracker::source_color( $hts_src_slug ) : 'var(--hts-geo)' );
					?>
			<div style="display:flex;align-items:center;gap:8px;padding:7px 0;<?php echo $hts_si > 0 ? 'border-top:1px solid var(--hts-geo-border)' : ''; ?>">
				<?php HTSFree_DS::out( htsfree_ai_logo( $hts_src_slug, 18 ) ); ?>
				<div style="flex:1;height:5px;border-radius:3px;background:rgba(255,255,255,.5);overflow:hidden">
					<div style="width:<?php echo (int) $hts_src_pct; ?>%;height:100%;border-radius:3px;background:<?php echo esc_attr( $hts_src_col ); ?>"></div>
				</div>
				<span style="font-size:11px;font-weight:700;color:var(--hts-text);min-width:30px;text-align:right"><?php echo esc_html( number_format_i18n( $hts_src_cnt ) ); ?></span>
			</div>
				<?php endforeach; ?>
			<?php else : ?>
			<div style="font-size:12px;color:var(--hts-text-3);line-height:1.5;padding:10px 0 6px;text-align:center">
				<?php esc_html_e( 'Tracking has started. Visits coming from ChatGPT, Perplexity or Gemini will appear here.', 'hack-the-seo' ); ?>
			</div>
			<?php endif; ?>
			<div style="flex:1"></div>
			<?php
			// Meme position bord a bord que le payant. Serie reelle (zeros
			// compris) : une ligne plate est une mesure, pas un decor.
			HTSFree_DS::out( htsfree_bleed_spark( $hts_ai_spark, 'var(--hts-geo)', 50 ) );
			?>
		</div>
	</div>

	<?php // ══ 6. INSIGHTS : croisement crawls x score SEO (get_crawl_insights, 100 % local). Section absente quand il n'y a rien a signaler. ══ ?>
	<?php if ( ! empty( $hts_insights ) ) : ?>
	<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
		<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Insights', 'hack-the-seo' ); ?></span>
	</div>
	<div class="hts-via-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:20px">
		<?php
		$hts_insight_map = array(
			'warning' => array( 'gradient' => 'linear-gradient(135deg,var(--hts-caution-bg),var(--hts-bg))', 'border' => 'rgba(245,158,11,.2)', 'icon_c' => 'var(--hts-caution)' ),
			'info'    => array( 'gradient' => 'linear-gradient(135deg,var(--hts-accent-bg),var(--hts-bg))', 'border' => 'rgba(45,127,249,.2)', 'icon_c' => 'var(--hts-accent)' ),
			'error'   => array( 'gradient' => 'linear-gradient(135deg,var(--hts-danger-bg),var(--hts-bg))', 'border' => 'rgba(239,68,68,.2)', 'icon_c' => 'var(--hts-danger)' ),
			'success' => array( 'gradient' => 'linear-gradient(135deg,var(--hts-success-bg),var(--hts-bg))', 'border' => 'rgba(0,210,106,.2)', 'icon_c' => 'var(--hts-success)' ),
		);
		// Les noms d'icones du module sont mappes sur le set Lucide du DS free.
		$hts_icon_map = array(
			'alert-triangle' => 'alert',
			'x-circle'       => 'x',
			'clock'          => 'clock',
		);
		foreach ( array_slice( $hts_insights, 0, 4 ) as $hts_ci ) :
			$hts_type  = (string) ( $hts_ci['type'] ?? 'info' );
			$hts_im    = isset( $hts_insight_map[ $hts_type ] ) ? $hts_insight_map[ $hts_type ] : $hts_insight_map['info'];
			$hts_icon  = (string) ( $hts_ci['icon'] ?? 'info' );
			$hts_icon  = isset( $hts_icon_map[ $hts_icon ] ) ? $hts_icon_map[ $hts_icon ] : $hts_icon;
			$hts_items = array();
			if ( ! empty( $hts_ci['posts'] ) && is_array( $hts_ci['posts'] ) ) {
				$hts_items = $hts_ci['posts'];
			} elseif ( ! empty( $hts_ci['pages'] ) && is_array( $hts_ci['pages'] ) ) {
				$hts_items = $hts_ci['pages'];
			}
			?>
		<div class="hts-ds-card" style="padding:16px 20px;background:<?php echo esc_attr( $hts_im['gradient'] ); ?>;border:1px solid <?php echo esc_attr( $hts_im['border'] ); ?>">
			<div style="display:flex;align-items:flex-start;gap:12px">
				<div style="width:32px;height:32px;border-radius:8px;background:var(--hts-bg);border:1px solid <?php echo esc_attr( $hts_im['border'] ); ?>;display:flex;align-items:center;justify-content:center;flex-shrink:0">
					<?php HTSFree_DS::out( HTSFree_DS::icon( $hts_icon, 14, $hts_im['icon_c'] ) ); ?>
				</div>
				<div style="flex:1;min-width:0">
					<div style="font-size:13px;font-weight:700;color:var(--hts-text)"><?php echo esc_html( (string) ( $hts_ci['title'] ?? '' ) ); ?></div>
					<div style="font-size:11px;color:var(--hts-text-2);margin-top:2px;line-height:1.5"><?php echo esc_html( (string) ( $hts_ci['desc'] ?? '' ) ); ?></div>
				</div>
				<div style="text-align:center;flex-shrink:0">
					<div style="font-size:18px;font-weight:800;color:<?php echo esc_attr( $hts_im['icon_c'] ); ?>"><?php echo esc_html( number_format_i18n( count( $hts_items ) ) ); ?></div>
					<div style="font-size:8px;color:var(--hts-text-3);font-weight:600;text-transform:uppercase"><?php esc_html_e( 'pages', 'hack-the-seo' ); ?></div>
				</div>
			</div>
		</div>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>

	<?php // ══ 7. TOP PAGES CITEES PAR LES IA (REEL, wp_hts_visits ; repli honnete sur les pages les plus scannees, wp_hts_crawls). ══ ?>
	<div class="hts-ds-card" style="padding:22px 24px;margin-bottom:20px;background:linear-gradient(180deg,var(--hts-geo-soft),var(--hts-bg));border:1px solid var(--hts-geo-border)">
		<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:8px">
			<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Top pages seen by AI', 'hack-the-seo' ); ?></span>
			<?php if ( ! empty( $hts_cited ) ) : ?>
			<span style="font-size:10px;color:var(--hts-text-3)"><?php esc_html_e( 'Human visits arriving from an AI chat', 'hack-the-seo' ); ?></span>
			<?php endif; ?>
		</div>
		<?php if ( ! empty( $hts_cited ) ) : ?>
			<?php foreach ( array_slice( $hts_cited, 0, 5 ) as $hts_i => $hts_row ) : ?>
				<?php $hts_edit = get_edit_post_link( $hts_row['post_id'], 'raw' ); ?>
		<div style="display:flex;align-items:center;gap:10px;height:44px;<?php echo $hts_i > 0 ? 'border-top:1px solid var(--hts-geo-border)' : ''; ?>">
			<span style="width:20px;height:20px;border-radius:6px;background:rgba(99,102,241,.15);display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:var(--hts-geo);flex-shrink:0"><?php echo (int) ( $hts_i + 1 ); ?></span>
			<?php if ( $hts_edit ) : ?>
			<a href="<?php echo esc_url( $hts_edit ); ?>" style="flex:1;font-size:12px;font-weight:500;color:var(--hts-text);text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( $hts_row['title'] ); ?></a>
			<?php else : ?>
			<span style="flex:1;font-size:12px;font-weight:500;color:var(--hts-text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( $hts_row['title'] ); ?></span>
			<?php endif; ?>
			<span style="font-size:11px;font-weight:700;color:var(--hts-geo);min-width:30px;text-align:right"><?php echo esc_html( number_format_i18n( $hts_row['count'] ) ); ?></span>
		</div>
			<?php endforeach; ?>
		<?php elseif ( ! empty( $hts_scanned ) ) : ?>
		<div style="font-size:11px;color:var(--hts-text-3);margin-bottom:8px;line-height:1.5">
			<?php esc_html_e( 'No human visits from AI chats yet. In the meantime, here are the pages AI crawlers read most.', 'hack-the-seo' ); ?>
		</div>
			<?php foreach ( array_slice( $hts_scanned, 0, 5 ) as $hts_i => $hts_row ) : ?>
				<?php $hts_edit = get_edit_post_link( $hts_row['post_id'], 'raw' ); ?>
		<div style="display:flex;align-items:center;gap:10px;height:44px;<?php echo $hts_i > 0 ? 'border-top:1px solid var(--hts-geo-border)' : ''; ?>">
			<span style="width:20px;height:20px;border-radius:6px;background:rgba(99,102,241,.15);display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:var(--hts-geo);flex-shrink:0"><?php echo (int) ( $hts_i + 1 ); ?></span>
			<?php if ( $hts_edit ) : ?>
			<a href="<?php echo esc_url( $hts_edit ); ?>" style="flex:1;font-size:12px;font-weight:500;color:var(--hts-text);text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( $hts_row['title'] ); ?></a>
			<?php else : ?>
			<span style="flex:1;font-size:12px;font-weight:500;color:var(--hts-text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( $hts_row['title'] ); ?></span>
			<?php endif; ?>
			<span style="font-size:11px;font-weight:700;color:var(--hts-geo);min-width:30px;text-align:right">
				<?php
				printf(
					/* translators: %s: number of AI crawler reads of this page. */
					esc_html( _n( '%s read', '%s reads', $hts_row['count'], 'hack-the-seo' ) ),
					esc_html( number_format_i18n( $hts_row['count'] ) )
				);
				?>
			</span>
		</div>
			<?php endforeach; ?>
		<?php else : ?>
		<div style="text-align:center;padding:30px 0;font-size:12px;color:var(--hts-text-3)">
			<?php esc_html_e( 'No AI citations detected yet. Tracking has started.', 'hack-the-seo' ); ?>
		</div>
		<?php endif; ?>
	</div>

	<?php // ══ 8 + 9. ACTIVITE ROBOTS (split IA/moteurs + top 3 + liste complete depliable) et CONTENU A RAFRAICHIR (stale_posts). ══ ?>
	<div class="hts-via-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px">

		<div class="hts-ds-card" style="padding:22px 24px">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
				<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Robot activity', 'hack-the-seo' ); ?></span>
				<?php if ( $hts_cat_total > 0 ) : ?>
				<span style="font-size:11px;font-weight:700;color:var(--hts-accent)">
					<?php
					printf(
						/* translators: %s: total number of bot page loads. */
						esc_html__( '%s scans', 'hack-the-seo' ),
						esc_html( number_format_i18n( $hts_cat_total ) )
					);
					?>
				</span>
				<?php endif; ?>
			</div>
			<?php if ( $hts_cat_total > 0 ) : ?>
			<div style="display:flex;justify-content:space-between;font-size:11px;font-weight:600;margin-bottom:6px">
				<span style="color:var(--hts-geo)">
					<?php
					printf(
						/* translators: %s: number of AI bot page loads. */
						esc_html__( 'AI crawlers: %s', 'hack-the-seo' ),
						esc_html( number_format_i18n( $hts_cat_ai ) )
					);
					?>
				</span>
				<span style="color:var(--hts-danger)">
					<?php
					printf(
						/* translators: %s: number of search engine bot page loads. */
						esc_html__( 'Search engines: %s', 'hack-the-seo' ),
						esc_html( number_format_i18n( $hts_cat_seo ) )
					);
					?>
				</span>
			</div>
			<div style="height:8px;border-radius:4px;overflow:hidden;display:flex;margin-bottom:12px">
				<div style="width:<?php echo (int) $hts_ai_pct; ?>%;height:100%;background:linear-gradient(90deg,var(--hts-geo),#A78BFA)"></div>
				<div style="width:<?php echo (int) ( 100 - $hts_ai_pct ); ?>%;height:100%;background:linear-gradient(90deg,#EA4335,#F87171)"></div>
			</div>
			<?php
			// Top 3 : robots IA prioritaires (logos de marque), completes par les
			// moteurs (pastille couleur) si moins de 3 IA.
			$hts_top3 = array_slice( $hts_ai_bots, 0, 3, true );
			if ( count( $hts_top3 ) < 3 ) {
				$hts_top3 = $hts_top3 + array_slice( $hts_seo_bots, 0, 3 - count( $hts_top3 ), true );
			}
			$hts_idx = 0;
			foreach ( $hts_top3 as $hts_slug => $hts_info ) :
				$hts_is_ai = isset( $hts_ai_bots[ $hts_slug ] );
				$hts_pct   = (int) round( $hts_info['count'] / $hts_max_bot * 100 );
				?>
			<div style="display:flex;align-items:center;gap:8px;padding:6px 0;<?php echo $hts_idx > 0 ? 'border-top:1px solid var(--hts-border-sub)' : ''; ?>">
				<?php if ( $hts_is_ai ) : ?>
					<?php HTSFree_DS::out( htsfree_ai_logo( $hts_slug, 16 ) ); ?>
				<?php else : ?>
					<span style="width:16px;height:16px;border-radius:50%;flex-shrink:0;background:<?php echo esc_attr( $hts_info['color'] ); ?>1f;display:inline-flex;align-items:center;justify-content:center"><span style="width:8px;height:8px;border-radius:50%;background:<?php echo esc_attr( $hts_info['color'] ); ?>"></span></span>
				<?php endif; ?>
				<span style="font-size:11px;font-weight:600;color:var(--hts-text);flex:1"><?php echo esc_html( $hts_info['label'] ); ?></span>
				<div style="width:60px;height:4px;border-radius:2px;background:var(--hts-border-sub);overflow:hidden"><div style="width:<?php echo (int) $hts_pct; ?>%;height:100%;border-radius:2px;background:<?php echo esc_attr( $hts_info['color'] ); ?>"></div></div>
				<span style="font-size:11px;font-weight:700;color:var(--hts-text);min-width:30px;text-align:right"><?php echo esc_html( number_format_i18n( $hts_info['count'] ) ); ?></span>
			</div>
				<?php
				$hts_idx++;
			endforeach;
			?>
			<?php if ( count( $hts_all_bots ) > count( $hts_top3 ) ) : ?>
			<button type="button" id="hts-robots-toggle"
				data-label-closed="<?php echo esc_attr( sprintf( /* translators: %s: total number of distinct robots. */ __( 'Show all %s robots', 'hack-the-seo' ), number_format_i18n( count( $hts_all_bots ) ) ) ); ?>"
				data-label-open="<?php esc_attr_e( 'Hide', 'hack-the-seo' ); ?>"
				style="display:flex;align-items:center;gap:4px;margin-top:10px;padding:6px 12px;border-radius:6px;border:1px solid var(--hts-border);background:var(--hts-bg);font-size:11px;font-weight:600;color:var(--hts-text-2);cursor:pointer;font-family:var(--hts-font);width:100%;justify-content:center">
				<?php
				printf(
					/* translators: %s: total number of distinct robots. */
					esc_html__( 'Show all %s robots', 'hack-the-seo' ),
					esc_html( number_format_i18n( count( $hts_all_bots ) ) )
				);
				?>
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'chevron-down', 12, 'var(--hts-text-3)' ) ); ?>
			</button>
			<div id="hts-robots-detail" style="display:none;margin-top:12px">
				<?php
				$hts_top3_slugs = array_keys( $hts_top3 );
				foreach ( array( 'ai' => $hts_ai_bots, 'seo' => $hts_seo_bots ) as $hts_group => $hts_list ) :
					$hts_remaining = array();
					foreach ( $hts_list as $hts_slug => $hts_info ) {
						if ( ! in_array( $hts_slug, $hts_top3_slugs, true ) ) {
							$hts_remaining[ $hts_slug ] = $hts_info;
						}
					}
					if ( empty( $hts_remaining ) ) {
						continue;
					}
					?>
				<div style="font-size:9px;font-weight:700;color:var(--hts-text-3);text-transform:uppercase;letter-spacing:.06em;margin:10px 0 6px"><?php echo esc_html( 'ai' === $hts_group ? __( 'AI crawlers', 'hack-the-seo' ) : __( 'Search engines', 'hack-the-seo' ) ); ?></div>
					<?php foreach ( $hts_remaining as $hts_slug => $hts_info ) : ?>
						<?php $hts_pct = (int) round( $hts_info['count'] / $hts_max_bot * 100 ); ?>
				<div style="display:flex;align-items:center;gap:8px;padding:5px 0">
					<?php if ( 'ai' === $hts_group ) : ?>
						<?php HTSFree_DS::out( htsfree_ai_logo( $hts_slug, 14 ) ); ?>
					<?php else : ?>
						<span style="width:14px;height:14px;border-radius:50%;flex-shrink:0;background:<?php echo esc_attr( $hts_info['color'] ); ?>1f;display:inline-flex;align-items:center;justify-content:center"><span style="width:6px;height:6px;border-radius:50%;background:<?php echo esc_attr( $hts_info['color'] ); ?>"></span></span>
					<?php endif; ?>
					<span style="font-size:11px;font-weight:600;color:var(--hts-text);min-width:70px"><?php echo esc_html( $hts_info['label'] ); ?></span>
					<div style="flex:1;height:4px;border-radius:2px;background:var(--hts-border-sub);overflow:hidden"><div style="width:<?php echo (int) $hts_pct; ?>%;height:100%;border-radius:2px;background:<?php echo esc_attr( $hts_info['color'] ); ?>"></div></div>
					<span style="font-size:10px;font-weight:700;color:var(--hts-text-2);min-width:36px;text-align:right"><?php echo esc_html( number_format_i18n( $hts_info['count'] ) ); ?></span>
				</div>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
			<?php else : ?>
			<div style="text-align:center;padding:30px 0;font-size:12px;color:var(--hts-text-3)">
				<?php esc_html_e( 'No crawler passages in this period yet. Tracking has started.', 'hack-the-seo' ); ?>
			</div>
			<?php endif; ?>
		</div>

		<div class="hts-ds-card" style="padding:22px 24px">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
				<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Content to refresh', 'hack-the-seo' ); ?></span>
				<?php if ( count( $hts_stale_posts ) > 4 ) : ?>
				<span style="font-size:10px;color:var(--hts-text-3)">
					<?php
					printf(
						/* translators: %s: number of stale posts. */
						esc_html__( '%s pages', 'hack-the-seo' ),
						esc_html( number_format_i18n( count( $hts_stale_posts ) ) )
					);
					?>
				</span>
				<?php endif; ?>
			</div>
			<?php if ( ! empty( $hts_stale_posts ) ) : ?>
				<?php foreach ( $hts_stale_posts as $hts_i => $hts_sp ) : ?>
					<?php
					$hts_extra    = $hts_i >= 4 ? ' hts-fresh-extra' : '';
					$hts_stale_ed = (string) ( $hts_sp['edit_url'] ?? '' );
					?>
			<div class="<?php echo esc_attr( trim( $hts_extra ) ); ?>" style="display:<?php echo $hts_i >= 4 ? 'none' : 'flex'; ?>;align-items:center;gap:10px;padding:8px 0;<?php echo $hts_i > 0 ? 'border-top:1px solid var(--hts-border-sub)' : ''; ?>">
				<span style="font-size:9px;font-weight:700;padding:3px 8px;border-radius:6px;background:var(--hts-danger-bg);color:var(--hts-danger);flex-shrink:0">
					<?php
					printf(
						/* translators: %s: number of months since the last update. */
						esc_html__( '%s months', 'hack-the-seo' ),
						esc_html( number_format_i18n( (int) ( $hts_sp['months_ago'] ?? 0 ) ) )
					);
					?>
				</span>
				<?php if ( $hts_stale_ed ) : ?>
				<a href="<?php echo esc_url( $hts_stale_ed ); ?>" style="flex:1;font-size:12px;color:var(--hts-text);text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( (string) ( $hts_sp['title'] ?? '' ) ); ?></a>
				<a href="<?php echo esc_url( $hts_stale_ed ); ?>" style="font-size:11px;font-weight:600;color:var(--hts-accent);text-decoration:none;flex-shrink:0"><?php esc_html_e( 'Update', 'hack-the-seo' ); ?></a>
				<?php else : ?>
				<span style="flex:1;font-size:12px;color:var(--hts-text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( (string) ( $hts_sp['title'] ?? '' ) ); ?></span>
				<?php endif; ?>
			</div>
				<?php endforeach; ?>
			<?php else : ?>
			<div style="text-align:center;padding:30px 0">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'check', 32, 'var(--hts-success)' ) ); ?>
				<div style="font-size:13px;font-weight:600;color:var(--hts-success);margin-top:10px"><?php esc_html_e( 'All your articles are up to date', 'hack-the-seo' ); ?></div>
			</div>
			<?php endif; ?>
		</div>
	</div>

	<?php // ══ 10. TABLE ENGAGEMENT : Page / Visites / IA / Temps / Scroll (beacon local FR-28). ══ ?>
	<div class="hts-ds-card" style="padding:22px 24px;margin-bottom:20px">
		<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
			<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Top pages by engagement', 'hack-the-seo' ); ?></span>
		</div>
		<?php if ( ! empty( $hts_top_engaged ) ) : ?>
		<table style="width:100%;border-collapse:collapse;font-size:12px">
			<thead><tr style="border-bottom:2px solid var(--hts-border)">
				<th style="text-align:left;padding:8px 10px;font-size:10px;font-weight:700;color:var(--hts-text-3);text-transform:uppercase"><?php esc_html_e( 'Page', 'hack-the-seo' ); ?></th>
				<th style="text-align:center;padding:8px 10px;font-size:10px;font-weight:700;color:var(--hts-text-3);text-transform:uppercase"><?php esc_html_e( 'Visits', 'hack-the-seo' ); ?></th>
				<th style="text-align:center;padding:8px 10px;font-size:10px;font-weight:700;color:var(--hts-text-3);text-transform:uppercase"><?php esc_html_e( 'AI', 'hack-the-seo' ); ?></th>
				<th style="text-align:center;padding:8px 10px;font-size:10px;font-weight:700;color:var(--hts-text-3);text-transform:uppercase"><?php esc_html_e( 'Time', 'hack-the-seo' ); ?></th>
				<th style="text-align:center;padding:8px 10px;font-size:10px;font-weight:700;color:var(--hts-text-3);text-transform:uppercase"><?php esc_html_e( 'Scroll', 'hack-the-seo' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( array_slice( $hts_top_engaged, 0, 5 ) as $hts_row ) : ?>
				<?php
				$hts_scroll = (int) ( $hts_row['avg_scroll'] ?? 0 );
				$hts_sc     = $hts_scroll >= 70 ? 'var(--hts-success)' : ( $hts_scroll >= 40 ? 'var(--hts-caution)' : 'var(--hts-danger)' );
				$hts_edit   = get_edit_post_link( (int) ( $hts_row['post_id'] ?? 0 ), 'raw' );
				?>
			<tr style="border-bottom:1px solid var(--hts-border-sub)">
				<td style="padding:10px">
					<?php if ( $hts_edit ) : ?>
					<a href="<?php echo esc_url( $hts_edit ); ?>" style="color:var(--hts-text);text-decoration:none;font-weight:500"><?php echo esc_html( (string) ( $hts_row['title'] ?? '' ) ); ?></a>
					<?php else : ?>
					<span style="font-weight:500"><?php echo esc_html( (string) ( $hts_row['title'] ?? '' ) ); ?></span>
					<?php endif; ?>
				</td>
				<td style="text-align:center;padding:10px;font-weight:600"><?php echo esc_html( number_format_i18n( (int) ( $hts_row['visits'] ?? 0 ) ) ); ?></td>
				<td style="text-align:center;padding:10px">
					<?php if ( (int) ( $hts_row['ai_visits'] ?? 0 ) > 0 ) : ?>
					<span style="background:var(--hts-geo-soft);color:var(--hts-geo);padding:2px 8px;border-radius:8px;font-size:10px;font-weight:700"><?php echo esc_html( number_format_i18n( (int) $hts_row['ai_visits'] ) ); ?></span>
					<?php else : ?>
					<span style="color:var(--hts-text-3)">&#8212;</span>
					<?php endif; ?>
				</td>
				<td style="text-align:center;padding:10px;font-weight:600;color:var(--hts-success)"><?php echo esc_html( htsfree_fmt_time( (int) ( $hts_row['avg_time'] ?? 0 ) ) ); ?></td>
				<td style="text-align:center;padding:10px">
					<div style="display:flex;align-items:center;gap:4px;justify-content:center">
						<div style="width:40px;height:4px;border-radius:2px;background:var(--hts-border-sub);overflow:hidden"><div style="width:<?php echo (int) $hts_scroll; ?>%;height:100%;border-radius:2px;background:<?php echo esc_attr( $hts_sc ); ?>"></div></div>
						<span style="font-size:10px;font-weight:600;color:<?php echo esc_attr( $hts_sc ); ?>"><?php echo esc_html( number_format_i18n( $hts_scroll ) ); ?>%</span>
					</div>
				</td>
			</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php else : ?>
		<div style="text-align:center;padding:30px 0;font-size:12px;color:var(--hts-text-3)">
			<?php esc_html_e( 'Not enough data yet. The visit tracker has started collecting.', 'hack-the-seo' ); ?>
		</div>
		<?php endif; ?>
	</div>

	<?php // ══ 11. Aide a l'action : llms.txt (feature locale du free, conservee). ══ ?>
	<?php if ( ! $hts_llms_enabled ) : ?>
	<div class="hts-ds-card">
		<div class="hts-ds-card__body">
			<?php
			HTSFree_DS::out( HTSFree_DS::section_title(
				__( 'Help AI read your site', 'hack-the-seo' ),
				__( 'The llms.txt file lists your content in a format AI crawlers read directly. It is included in this version and turns on with a single checkbox.', 'hack-the-seo' )
			) );
			?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-seo-settings&stab=ai#hts-card-llms' ) ); ?>" class="hts-ds-btn hts-ds-btn--primary hts-ds-btn--sm" style="text-decoration:none">
				<?php esc_html_e( 'Enable the llms.txt file', 'hack-the-seo' ); ?>
			</a>
		</div>
	</div>
	<?php endif; ?>

	<?php // ══ 12. L'offre du guide, DANS le corps de l'ecran. ══
	/*
	 * POURQUOI ICI, ET PAS AILLEURS.
	 *
	 * Cet ecran vient de montrer QUI est passe. Le guide dit ce que ces robots
	 * retiennent et ce qui change leur reponse : c'est la suite de la meme
	 * phrase, pas une interruption. Place en douzieme position, il arrive une
	 * fois les chiffres lus et l'action gratuite (llms.txt) deja proposee.
	 *
	 * La carte flottante, elle, ne peut pas tenir ce role : elle attend sept
	 * jours apres l'installation. Ce bloc-ci n'attend rien, et il s'efface pour
	 * de bon des que le guide est demande ou refuse. Voir CTX_ECRAN.
	 *
	 * Garde d'existence : ce partial doit rester lisible si le module n'est pas
	 * charge — c'est la regle de tous les appels croises de ce plugin.
	 */
	if ( class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'section_ecran' ) ) {
		HTSFree_Optin::section_ecran();
	}
	?>

	<?php
	// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
	// Nowdoc plutot qu'un tampon de sortie : l'annuaire exige que chaque
	// tampon soit ferme dans la meme portee de fonction. Le bloc est
	// entierement statique, rien n'y est interpole.
	$hts_via_js = <<<'HTSJS'
	/* Toggle IA du chart : JS client pur (aucun AJAX), meme IIFE que le payant. */
	(function(){
		var showIA = true;
		var btn = document.getElementById('hts-toggle-ia');
		if (!btn) { return; }
		btn.addEventListener('click', function(){
			showIA = !showIA;
			document.querySelectorAll('.hts-bar-ia').forEach(function(el){ el.style.display = showIA ? '' : 'none'; });
			btn.style.background = showIA ? 'var(--hts-geo-soft)' : 'var(--hts-border-sub)';
			btn.style.color = showIA ? 'var(--hts-geo)' : 'var(--hts-text-3)';
		});
	})();

	/* Depliage de la liste complete des robots + synchro des lignes
	   supplementaires du bloc « Contenu a rafraichir » (comme le payant). */
	(function(){
		var open = false;
		document.addEventListener('click', function(e){
			var btn = e.target.closest ? e.target.closest('#hts-robots-toggle') : null;
			if (!btn) { return; }
			var detail = document.getElementById('hts-robots-detail');
			if (!detail) { return; }
			open = !open;
			detail.style.display = open ? 'block' : 'none';
			btn.textContent = open ? (btn.dataset.labelOpen || '') : (btn.dataset.labelClosed || '');
			document.querySelectorAll('.hts-fresh-extra').forEach(function(el){
				el.style.display = open ? 'flex' : 'none';
			});
		});
	})();
HTSJS;
	htsfree_inline_js( $hts_via_js );
	?>

<?php endif; ?>

<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>

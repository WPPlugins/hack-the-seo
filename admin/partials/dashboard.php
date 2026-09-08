<?php
/**
 * Hack The SEO — Écran « Tableau de bord » (home jumelle pixel-perfect du payant).
 *
 * Partial de RENDU uniquement : la sous-page est déclarée par le loader
 * (slug `hack-the-seo` → hts_free_render_dashboard()). Aucun add_menu_page /
 * add_submenu_page ici. Les helpers partagés (_helpers.php : catalogue
 * $hts_free_ai_brands, hts_google_g, hts_bleed_spark, hts_free_ai_logo) sont chargés
 * par le loader AVANT ce fichier.
 *
 * STRUCTURE (maquette validée par Eric — hts-free-dashboard-maquette.html) :
 *   1.  HERO « Right now »            RÉEL   (score moyen, anneau 75/50,
 *                                             répartition 80/50, delta 8 sem.,
 *                                             compteur réel de l'inbox locale)
 *   1b. Bandeau première analyse      RÉEL   (bulk score AJAX local)
 *   2a. Carte Google                  DÉMO   (badge « Pro » + label « Example »
 *                                             visible : chiffres d'illustration
 *                                             FLOUTÉS blur(6px), jamais réels)
 *   2b. Carte Visibilité IA           RÉEL   (HTS_Impact_Tracker::get_analytics_data)
 *   3.  Inbox « To do »               RÉEL   (4 compteurs locaux cachés 300 s)
 *                                            + 1 item Pro flouté (aperçu)
 *   4.  Groupes de contenus           APERÇU (vrais titres du site, chiffres
 *                                             démo floutés + voile premium Pro)
 *   5.  Mesure d'impact               PROMO  (auto-promo Pro au DS)
 *   6.  Activités récentes            RÉEL   (crawls IA + journal local, statique)
 *   7.  Détails techniques            RÉEL   (health local + tuiles Pro pointillées)
 *   8.  Footer DS
 *
 * Toutes les surfaces floutées portent un badge « Pro » et un label « Example »
 * visible ; aucune fausse donnée n'est présentée comme réelle (compliance G5).
 *
 * Compteurs : requêtes préparées BORNÉES (agrégats indexés) + transients
 * préfixés hts_free_ (TTL 300 s). Aucune requête sortante.
 *
 * Actions AJAX consommées — nonce + capacité vérifiés dans le module :
 *   htsfree_global_score_bulk → HTS_Global_Score::ajax_bulk_score()  (nonce htsfree_nonce)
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

global $wpdb, $htsfree_ai_brands;

$hts_score_nonce = wp_create_nonce( 'htsfree_nonce' );
$hts_ajax        = admin_url( 'admin-ajax.php' );

/* -------------------------------------------------------------------------
 * Cible d'upsell. add_query_arg construit l'URL utm ; esc_url l'échappe.
 * ---------------------------------------------------------------------- */
$hts_upgrade_base = admin_url( 'admin.php?page=htsfree-upgrade' );
if ( ! function_exists( 'htsfree_up_url' ) ) {
	/**
	 * URL d'upgrade taguée par bloc (mesurable).
	 *
	 * @param string $base    URL de base.
	 * @param string $content Slug du bloc d'origine.
	 * @return string
	 */
	function htsfree_up_url( $base, $content ) {
		/*
		 * MESURE FANTOME SUPPRIMEE. Cette fonction posait utm_source,
		 * utm_medium et utm_content sur $base, qui vaut
		 * admin_url( 'admin.php?page=htsfree-upgrade' ) : une URL INTERNE
		 * d'administration. Des parametres UTM sur une URL interne ne sont vus
		 * par aucun outil de mesure et ne quittent jamais le site — ils ne
		 * mesuraient donc rien, tout en donnant l'illusion du contraire.
		 *
		 * On pose desormais le jeton d'origine, que la page de vente RELIT pour
		 * le reporter en utm_term sur ses vrais liens sortants. La signature
		 * est conservee : les cinq appelants de cet ecran n'ont pas a changer.
		 */
		if ( ! class_exists( 'HTSFree_Attribution' ) ) {
			return $base;
		}
		return HTSFree_Attribution::interne( 'dashboard', 'htsfree-upgrade', $content );
	}
}

$hts_pt_types = function_exists( 'htsfree_seo_post_types_list' ) ? htsfree_seo_post_types_list() : array( 'post', 'page' );
$hts_pt_ph    = implode( ',', array_fill( 0, count( $hts_pt_types ), '%s' ) );

/* -------------------------------------------------------------------------
 * Score de visibilité — HTS_Global_Score est la SSOT (option
 * hts_global_score_history + meta _hts_global_score).
 * ---------------------------------------------------------------------- */
$hts_dist = array(
	'total'    => 0,
	'scored'   => 0,
	'unscored' => 0,
	'average'  => 0,
);
$hts_has_score = class_exists( 'HTSFree_Global_Score' );
if ( $hts_has_score ) {
	$hts_gs   = new HTSFree_Global_Score();
	$hts_dist = wp_parse_args( $hts_gs->get_distribution(), $hts_dist );
}

$hts_avg      = (int) $hts_dist['average'];
$hts_total    = (int) $hts_dist['total'];
$hts_scored   = (int) $hts_dist['scored'];
$hts_unscored = (int) $hts_dist['unscored'];

// Premier lancement : rien n'a jamais été analysé. PAS de fallback « 74 » :
// tant que 0 page n'a de score, le hero montre l'état vide + bouton Analyser.
$hts_needs_scan = ( $hts_has_score && 0 === $hts_scored && $hts_total > 0 );
$hts_positive   = ( $hts_avg >= 60 );

/* -------------------------------------------------------------------------
 * Répartition harmonisée sur les seuils du PAYANT : vert ≥ 80, orange 50-79,
 * rouge < 50 (les tranches internes du free sont 80/60/40 : on recalcule ici,
 * agrégat unique indexé, caché 300 s).
 * ---------------------------------------------------------------------- */
$hts_brk = array( 'good' => 0, 'mid' => 0, 'low' => 0 );
if ( $hts_scored > 0 ) {
	$hts_brk_cached = get_transient( 'htsfree_dash_brackets_v1' );
	if ( is_array( $hts_brk_cached ) ) {
		$hts_brk = $hts_brk_cached;
	} else {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dashboard aggregate; the table names are $wpdb properties and {$hts_pt_ph} is a fixed internal list of %s placeholders, with every user value bound via $wpdb->prepare(). No core API returns this aggregate and row caching does not apply to this one-shot read.
		$hts_brk_row = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$hts_pt_ph} is a fixed list of %s placeholders; values are bound below.
			"SELECT
				SUM(CASE WHEN CAST(pm.meta_value AS UNSIGNED) >= 80 THEN 1 ELSE 0 END) AS good,
				SUM(CASE WHEN CAST(pm.meta_value AS UNSIGNED) >= 50 AND CAST(pm.meta_value AS UNSIGNED) < 80 THEN 1 ELSE 0 END) AS mid,
				SUM(CASE WHEN CAST(pm.meta_value AS UNSIGNED) < 50 THEN 1 ELSE 0 END) AS low
			 FROM {$wpdb->postmeta} pm
			 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = %s AND p.post_status = 'publish' AND p.post_type IN ({$hts_pt_ph})",
			array_merge( array( '_hts_global_score' ), $hts_pt_types )
		) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( $hts_brk_row ) {
			$hts_brk = array(
				'good' => (int) $hts_brk_row->good,
				'mid'  => (int) $hts_brk_row->mid,
				'low'  => (int) $hts_brk_row->low,
			);
		}
		set_transient( 'htsfree_dash_brackets_v1', $hts_brk, 300 );
	}
}

/* -------------------------------------------------------------------------
 * Progrès : delta de score sur les 8 derniers instantanés hebdomadaires.
 * ---------------------------------------------------------------------- */
$hts_delta = 0;
$hts_weeks = 0;
$hts_hist  = get_option( 'htsfree_global_score_history', array() );
if ( is_array( $hts_hist ) ) {
	$hts_recent = array_slice( $hts_hist, -8 );
	if ( count( $hts_recent ) >= 2 ) {
		$hts_first = (int) ( $hts_recent[0]['average'] ?? 0 );
		$hts_last  = (int) ( end( $hts_recent )['average'] ?? 0 );
		$hts_delta = $hts_last - $hts_first;
		$hts_weeks = count( $hts_recent );
	}
}

/* -------------------------------------------------------------------------
 * Santé — HTS_Health_Check est la SSOT. Absent = badge masqué, tuile « — ».
 * ---------------------------------------------------------------------- */
$hts_health = null;
if ( class_exists( 'HTSFree_Health_Check' ) && method_exists( 'HTSFree_Health_Check', 'get_health_score' ) ) {
	$hts_health = HTSFree_Health_Check::get_health_score();
}

/* -------------------------------------------------------------------------
 * Visibilité IA — RÉELLE. HTS_Impact_Tracker::get_analytics_data(30) lit la
 * table locale wp_hts_visits (transient interne 300 s). Gardé par l'existence
 * de la table : sur un site neuf sans table, la carte affiche l'état vide.
 * ---------------------------------------------------------------------- */
$hts_ana          = array();
$hts_ai_total     = 0;
$hts_ai_prev      = 0;
$hts_ai_trend     = 0.0;
$hts_ai_sources   = array();
$hts_ai_cited     = 0;
$hts_ai_spark     = array();
$hts_visits_tbl   = $wpdb->prefix . 'hts_visits';
$hts_crawls_tbl   = $wpdb->prefix . 'hts_crawls';
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$hts_has_visits = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hts_visits_tbl ) ) === $hts_visits_tbl );
$hts_has_crawls = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hts_crawls_tbl ) ) === $hts_crawls_tbl );
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

if ( $hts_has_visits && class_exists( 'HTSFree_Impact_Tracker' ) ) {
	$hts_tracker = new HTSFree_Impact_Tracker();
	$hts_ana     = $hts_tracker->get_analytics_data( 30 );

	$hts_ai_total   = (int) ( $hts_ana['ai_total'] ?? 0 );
	$hts_ai_prev    = (int) ( $hts_ana['ai_prev'] ?? 0 );
	$hts_ai_trend   = (float) ( $hts_ana['ai_trend'] ?? 0 );
	$hts_ai_sources = is_array( $hts_ana['ai_sources'] ?? null ) ? $hts_ana['ai_sources'] : array();
	$hts_ai_cited   = is_array( $hts_ana['top_articles'] ?? null ) ? count( $hts_ana['top_articles'] ) : 0;

	// Sparkline : 30 jours pleins terminés HIER (aujourd'hui = journée
	// partielle, exclue — même règle que le payant).
	$hts_padded = array();
	for ( $hts_i = 30; $hts_i >= 1; $hts_i-- ) {
		$hts_key                = gmdate( 'Y-m-d', strtotime( "-{$hts_i} days" ) );
		$hts_padded[ $hts_key ] = 0;
	}
	foreach ( (array) ( $hts_ana['daily'] ?? array() ) as $hts_dd ) {
		if ( isset( $hts_padded[ $hts_dd['day'] ] ) ) {
			$hts_padded[ $hts_dd['day'] ] = (int) $hts_dd['ai'];
		}
	}
	$hts_ai_spark = array_values( $hts_padded );
}

/* -------------------------------------------------------------------------
 * INBOX LOCALE — 4 compteurs réels, agrégats bornés, cache 300 s.
 * ---------------------------------------------------------------------- */
$hts_inbox = get_transient( 'htsfree_dash_inbox_v1' );
if ( ! is_array( $hts_inbox ) ) {
	$hts_inbox = array( 'low' => 0, 'n404' => 0, 'cannibal' => 0, 'noalt' => 0 );

	// (a) Pages sous 50 = SCORE DE VISIBILITÉ GLOBAL (_hts_global_score) via le
	// helper canonique partagé hts_free_pages_under_50() : exactement le même
	// chiffre que l'anneau/la répartition du hero et que l'écran Actions.
	// Remplace l'ancien décompte sur _hts_combined_score (score de contenu),
	// qui donnait un total différent.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$hts_inbox['low'] = htsfree_pages_under_50();

	// (b) 404 internes actionnables (module Redirects, $internal_only = true :
	// sans ce drapeau les sondages de robots gonflent le chiffre).
	if ( class_exists( 'HTSFree_Redirects' ) && method_exists( 'HTSFree_Redirects', 'get_pending_count' ) ) {
		$hts_inbox['n404'] = (int) HTSFree_Redirects::get_pending_count( true );
	}

	// (c) Groupes en cannibalisation — cache persistant du module (option),
	// PAS de rescan : on compte les groupes du dernier scan.
	if ( class_exists( 'HTSFree_Cannibalization' ) ) {
		$hts_cb      = new HTSFree_Cannibalization();
		$hts_cb_data = $hts_cb->get_groups();
		if ( ! empty( $hts_cb_data['scanned_at'] ) ) {
			$hts_inbox['cannibal'] = count( (array) ( $hts_cb_data['groups'] ?? array() ) );
		}
	}

	// (d) Images de la médiathèque sans texte alternatif (agrégat borné).
	$hts_inbox['noalt'] = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*)
		 FROM {$wpdb->posts} p
		 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attachment_image_alt'
		 WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s
		   AND ( pm.meta_id IS NULL OR pm.meta_value = '' )",
		'image/%'
	) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	set_transient( 'htsfree_dash_inbox_v1', $hts_inbox, 300 );
}
// Total d'actions du dashboard = celui de l'écran Actions (SSOT partagée via
// hts_free_actions_total()), pour que le hero affiche le MÊME nombre que le
// hero de l'écran Actions (le lien pointe d'ailleurs vers cet écran).
$hts_actions_total = htsfree_actions_total();

/* -------------------------------------------------------------------------
 * GROUPES DE CONTENUS (aperçu Pro) — VRAIS titres du site, cache 300 s :
 * catégories les plus fournies → pages parentes → contenus récents.
 * Les CHIFFRES des lignes sont des exemples d'illustration, floutés blur(5px)
 * et aria-hidden : jamais présentés comme des mesures réelles.
 * ---------------------------------------------------------------------- */
$hts_group_titles = get_transient( 'htsfree_dash_groups_v1' );
if ( ! is_array( $hts_group_titles ) ) {
	$hts_group_titles = array();

	// 1. Catégories les plus fournies (la catégorie par défaut est exclue).
	$hts_default_cat = (int) get_option( 'default_category' );
	$hts_terms       = get_terms(
		array(
			'taxonomy'   => 'category',
			'orderby'    => 'count',
			'order'      => 'DESC',
			'number'     => 5,
			'hide_empty' => true,
		)
	);
	if ( ! is_wp_error( $hts_terms ) ) {
		foreach ( $hts_terms as $hts_t ) {
			if ( (int) $hts_t->term_id === $hts_default_cat ) {
				continue;
			}
			$hts_group_titles[] = $hts_t->name;
		}
		$hts_group_titles = array_slice( $hts_group_titles, 0, 4 );
	}

	// 2. À défaut : pages parentes avec le plus d'enfants (agrégat borné).
	if ( count( $hts_group_titles ) < 3 ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$hts_parents = $wpdb->get_col(
			"SELECT post_parent FROM {$wpdb->posts}
			 WHERE post_type = 'page' AND post_status = 'publish' AND post_parent > 0
			 GROUP BY post_parent ORDER BY COUNT(*) DESC LIMIT 4"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( array_map( 'intval', (array) $hts_parents ) as $hts_pid ) {
			$hts_ptitle = get_the_title( $hts_pid );
			if ( '' !== $hts_ptitle && ! in_array( $hts_ptitle, $hts_group_titles, true ) ) {
				$hts_group_titles[] = $hts_ptitle;
			}
		}
		$hts_group_titles = array_slice( $hts_group_titles, 0, 4 );
	}

	// 3. À défaut : les 4 contenus publiés les plus récents.
	if ( count( $hts_group_titles ) < 3 ) {
		$hts_recent_posts = get_posts(
			array(
				'numberposts'      => 4,
				'post_type'        => $hts_pt_types,
				'post_status'      => 'publish',
				'suppress_filters' => false,
			)
		);
		foreach ( $hts_recent_posts as $hts_rp ) {
			if ( '' !== $hts_rp->post_title && ! in_array( $hts_rp->post_title, $hts_group_titles, true ) ) {
				$hts_group_titles[] = $hts_rp->post_title;
			}
		}
		$hts_group_titles = array_slice( $hts_group_titles, 0, 4 );
	}

	set_transient( 'htsfree_dash_groups_v1', $hts_group_titles, 300 );
}
// Site entièrement vide : gabarits génériques (zone floutée d'un aperçu Pro).
if ( empty( $hts_group_titles ) ) {
	$hts_group_titles = array(
		__( 'Your main topic', 'hack-the-seo' ),
		__( 'Your services', 'hack-the-seo' ),
		__( 'Your guides', 'hack-the-seo' ),
	);
}

/* -------------------------------------------------------------------------
 * ACTIVITÉS RÉCENTES — feed 100 % réel, statique : crawls de robots IA
 * (wp_hts_crawls) + journal local (option hts_activity_logs). Max 8.
 * ---------------------------------------------------------------------- */
$hts_feed = array();

if ( $hts_has_crawls ) {
	$hts_ai_slugs = ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'ai_bot_slugs' ) )
		? (array) HTSFree_Impact_Tracker::ai_bot_slugs()
		: array( 'chatgpt', 'perplexity', 'claude', 'gemini', 'copilot', 'cohere', 'meta', 'apple', 'common' );
	$hts_ai_ph = implode( ',', array_fill( 0, count( $hts_ai_slugs ), '%s' ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Custom plugin table; the table name is built from $wpdb->prefix and {$hts_ai_ph} is a fixed internal list of %s placeholders, with every user value bound via $wpdb->prepare(). No core API exists for this table and row caching does not apply to this feed read.
	$hts_crawl_rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$hts_ai_ph} is a fixed list of %s placeholders; table name is $wpdb->prefix . 'hts_crawls'.
		"SELECT c.bot_source, c.crawled_at, p.post_title
		 FROM {$wpdb->prefix}hts_crawls c
		 LEFT JOIN {$wpdb->posts} p ON c.post_id = p.ID
		 WHERE c.bot_source IN ({$hts_ai_ph})
		 ORDER BY c.crawled_at DESC LIMIT 6",
		$hts_ai_slugs
	) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	foreach ( (array) $hts_crawl_rows as $hts_cr ) {
		$hts_bot_label = ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'source_label' ) )
			? HTSFree_Impact_Tracker::source_label( (string) $hts_cr->bot_source )
			: ucfirst( (string) $hts_cr->bot_source );
		$hts_feed[] = array(
			'text'  => sprintf(
				/* translators: 1: AI engine name (ChatGPT, Claude…), 2: page title. */
				__( '%1$s explored %2$s', 'hack-the-seo' ),
				$hts_bot_label,
				mb_strimwidth( (string) ( $hts_cr->post_title ?? '' ), 0, 34, '...' )
			),
			'chip'  => __( 'AI watch', 'hack-the-seo' ),
			'color' => '#7C3AED',
			'ts'    => (string) $hts_cr->crawled_at,
		);
	}
}

if ( function_exists( 'htsfree_get_logs' ) ) {
	foreach ( (array) htsfree_get_logs( 6 ) as $hts_lg ) {
		if ( empty( $hts_lg['message'] ) ) {
			continue;
		}
		$hts_feed[] = array(
			'text'  => mb_strimwidth( (string) $hts_lg['message'], 0, 60, '...' ),
			'chip'  => __( 'Log', 'hack-the-seo' ),
			'color' => 'var(--hts-success)',
			'ts'    => (string) ( $hts_lg['time'] ?? '' ),
		);
	}
}

usort(
	$hts_feed,
	static function ( $a, $b ) {
		return strcmp( $b['ts'], $a['ts'] );
	}
);
$hts_feed = array_slice( $hts_feed, 0, 8 );

// Temps relatifs, calculés côté serveur (feed statique, pas d'animation).
$hts_now_ts = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- intentional local-time timestamp: it is diffed against crawled_at/log values that are stored in site-local time, so switching to time() (UTC) would offset every relative time shown below.
foreach ( $hts_feed as &$hts_fi ) {
	$hts_fi['time'] = '';
	$hts_item_ts    = $hts_fi['ts'] ? strtotime( $hts_fi['ts'] ) : 0;
	if ( $hts_item_ts > 0 ) {
		$hts_fi['time'] = sprintf(
			/* translators: %s: human readable time difference (e.g. "12 mins"). */
			__( '%s ago', 'hack-the-seo' ),
			human_time_diff( min( $hts_item_ts, $hts_now_ts ), $hts_now_ts )
		);
	}
}
unset( $hts_fi );

/* -------------------------------------------------------------------------
 * Assistant d'import : proposé seulement si un concurrent est détecté.
 * ---------------------------------------------------------------------- */
$hts_competitor = array();
if ( class_exists( 'HTSFree_Compat' ) && method_exists( 'HTSFree_Compat', 'detect' ) ) {
	$hts_competitor = (array) HTSFree_Compat::detect();
}
$hts_wizard_url = ( function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( 'htsfree-migration-wizard' ) )
	? admin_url( 'admin.php?page=htsfree-migration-wizard' )
	: '';

/* -------------------------------------------------------------------------
 * SVG cadenas (le catalogue d'icônes du DS n'en a pas) — même tracé que la
 * maquette. Couleur passée en paramètre, échappée à l'appel.
 * ---------------------------------------------------------------------- */
if ( ! function_exists( 'htsfree_lock_svg' ) ) {
	/**
	 * Cadenas outline (viewBox 24).
	 *
	 * @param int    $size  Taille px.
	 * @param string $color Couleur du trait.
	 * @return string
	 */
	function htsfree_lock_svg( $size, $color ) {
		return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr( $color ) . '" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0"><rect x="3" y="11" width="18" height="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>';
	}
}
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>

<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
// Nowdoc plutot qu'un tampon de sortie : l'annuaire demande qu'un
// tampon soit toujours referme dans la meme portee de fonction.
$hts_dash_css = <<<'HTSCSS'
@media(max-width:782px){
	.hts-dash-grid-2{grid-template-columns:1fr !important}
	#hts-dash-tech-grid{grid-template-columns:repeat(2,1fr) !important}
	.hts-hero{flex-direction:column !important;text-align:center;padding:28px 20px 24px !important}
	.hts-hero > div:last-child{margin-top:16px}
}
/* Flous « démo / aperçu Pro » : chiffres jamais présentés comme réels. */
.hts-free-blur6{filter:blur(6px);-webkit-user-select:none;user-select:none;pointer-events:none}
.hts-free-blur5{filter:blur(5px);-webkit-user-select:none;user-select:none;pointer-events:none}
HTSCSS;
htsfree_inline_css( $hts_dash_css );
?>

<?php // ═══ BLOC 1 : HERO « Right now » (RÉEL LOCAL) ═══ ?>
<div class="hts-hero" data-hts-tour="score" style="display:flex;align-items:center;justify-content:space-between;position:relative;overflow:hidden;padding:36px 40px 32px">
	<div style="position:absolute;top:-40px;right:-20px;width:220px;height:220px;border-radius:50%;background:radial-gradient(circle,<?php echo $hts_positive ? 'rgba(0,210,106,.1)' : 'rgba(99,102,241,.12)'; ?> 0%,transparent 70%);pointer-events:none"></div>
	<div style="flex:1;z-index:1">
		<div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
			<?php HTSFree_DS::out( HTSFree_DS::dot( $hts_positive ? 'ok' : 'warn', 8 ) ); ?>
			<span style="font-size:11px;font-weight:600;color:rgba(255,255,255,.45);text-transform:uppercase;letter-spacing:.08em"><?php esc_html_e( 'Right now', 'hack-the-seo' ); ?></span>
		</div>
		<h1 class="hts-hero__title" style="font-size:34px;letter-spacing:-.04em;line-height:1.15">
			<?php
			if ( ! $hts_has_score || 0 === $hts_total ) {
				esc_html_e( 'Welcome to Hack The SEO', 'hack-the-seo' );
			} elseif ( $hts_needs_scan ) {
				esc_html_e( 'First step: analyze your pages', 'hack-the-seo' );
			} elseif ( $hts_avg >= 75 ) {
				esc_html_e( 'Your site is making progress.', 'hack-the-seo' );
			} elseif ( $hts_avg >= 60 ) {
				esc_html_e( 'Your site is on a roll, let\'s keep up the pace.', 'hack-the-seo' );
			} else {
				esc_html_e( 'Your site needs attention.', 'hack-the-seo' );
			}
			?>
		</h1>
		<p class="hts-hero__sub" style="margin:10px 0 24px;line-height:1.6;max-width:520px">
			<?php
			if ( ! $hts_has_score || 0 === $hts_total ) {
				esc_html_e( 'Publish some content, then come back: the visibility score is calculated from your published pages.', 'hack-the-seo' );
			} elseif ( $hts_needs_scan ) {
				printf(
					/* translators: %s: number of pages awaiting analysis. */
					esc_html__( '%s published page(s) are waiting for their first analysis. It runs locally and takes a few seconds.', 'hack-the-seo' ),
					esc_html( number_format_i18n( $hts_total ) )
				);
			} elseif ( $hts_actions_total > 0 ) {
				printf(
					/* translators: %s: number of actions in the local to-do list. */
					esc_html( _n( '%s action to take on your site.', '%s actions to take on your site.', $hts_actions_total, 'hack-the-seo' ) ),
					esc_html( number_format_i18n( $hts_actions_total ) )
				);
			} else {
				esc_html_e( 'Nothing needs your attention right now.', 'hack-the-seo' );
			}
			?>
		</p>
		<div style="display:flex;gap:10px">
			<?php if ( $hts_needs_scan ) : ?>
			<button type="button" id="hts-scan-btn-hero" onclick="htsDashBulkScore()" style="display:flex;align-items:center;gap:8px;padding:11px 22px;border-radius:12px;border:none;background:#fff;color:var(--hts-text);font-size:13px;font-weight:700;cursor:pointer;font-family:var(--hts-font)">
				<?php esc_html_e( 'Analyze my site', 'hack-the-seo' ); ?>
			</button>
			<?php elseif ( $hts_scored > 0 && $hts_actions_total > 0 ) : ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-audit' ) ); ?>" style="display:flex;align-items:center;gap:8px;padding:11px 22px;border-radius:12px;border:none;background:#fff;color:var(--hts-text);font-size:13px;font-weight:700;text-decoration:none;font-family:var(--hts-font)">
				<?php
				printf(
					/* translators: %s: number of actions in the local to-do list. */
					esc_html( _n( 'See my %s action', 'See my %s actions', $hts_actions_total, 'hack-the-seo' ) ),
					esc_html( number_format_i18n( $hts_actions_total ) )
				);
				?>
			</a>
			<?php endif; ?>
		</div>
	</div>
	<?php if ( $hts_has_score && $hts_scored > 0 ) : ?>
	<div style="display:flex;flex-direction:column;align-items:center;gap:6px;z-index:1">
		<?php
		// Anneau du hero : texte blanc sur fond sombre (le ring du DS utilise
		// --hts-text, illisible ici). Couleurs harmonisées payant : 75 / 50.
		$hts_ring_size = 96;
		$hts_ring_sw   = 6;
		$hts_ring_r    = ( $hts_ring_size - $hts_ring_sw ) / 2;
		$hts_ring_ci   = 2 * M_PI * $hts_ring_r;
		$hts_ring_off  = $hts_ring_ci * ( 1 - $hts_avg / 100 );
		$hts_ring_col  = $hts_avg >= 75 ? 'var(--hts-success)' : ( $hts_avg >= 50 ? 'var(--hts-caution)' : 'var(--hts-danger)' );
		?>
		<svg width="<?php echo (int) $hts_ring_size; ?>" height="<?php echo (int) $hts_ring_size; ?>" style="transform:rotate(-90deg);flex-shrink:0" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: visibility score out of 100. */ __( 'Visibility score: %d out of 100', 'hack-the-seo' ), $hts_avg ) ); ?>">
			<circle cx="<?php echo (int) ( $hts_ring_size / 2 ); ?>" cy="<?php echo (int) ( $hts_ring_size / 2 ); ?>" r="<?php echo esc_attr( $hts_ring_r ); ?>" fill="none" stroke="rgba(255,255,255,.06)" stroke-width="<?php echo (int) $hts_ring_sw; ?>"/>
			<circle cx="<?php echo (int) ( $hts_ring_size / 2 ); ?>" cy="<?php echo (int) ( $hts_ring_size / 2 ); ?>" r="<?php echo esc_attr( $hts_ring_r ); ?>" fill="none" stroke="<?php echo esc_attr( $hts_ring_col ); ?>" stroke-width="<?php echo (int) $hts_ring_sw; ?>" stroke-dasharray="<?php echo esc_attr( round( $hts_ring_ci, 2 ) ); ?>" stroke-dashoffset="<?php echo esc_attr( round( $hts_ring_off, 2 ) ); ?>" stroke-linecap="round"/>
			<text x="<?php echo (int) ( $hts_ring_size / 2 ); ?>" y="<?php echo (int) ( $hts_ring_size / 2 ); ?>" text-anchor="middle" dominant-baseline="central" style="transform:rotate(90deg);transform-origin:center;font-size:27px;font-weight:800;fill:#fff;font-family:var(--hts-font)"><?php echo (int) $hts_avg; ?></text>
		</svg>
		<span style="font-size:9px;font-weight:700;color:rgba(255,255,255,.35);text-transform:uppercase;letter-spacing:.1em"><?php esc_html_e( 'Visibility score', 'hack-the-seo' ); ?></span>
		<div style="display:flex;align-items:center;gap:8px;margin-top:6px">
			<span style="font-size:11px;color:rgba(255,255,255,.45)">
				<?php
				printf(
					/* translators: %s: number of analysed articles. */
					esc_html( _n( '%s article', '%s articles', $hts_scored, 'hack-the-seo' ) ),
					esc_html( number_format_i18n( $hts_scored ) )
				);
				?>
			</span>
			<span style="display:flex;align-items:center;gap:3px;font-size:10px;font-weight:700"><span style="width:5px;height:5px;border-radius:50%;background:var(--hts-success);display:inline-block"></span> <span style="color:rgba(255,255,255,.55)"><?php echo esc_html( number_format_i18n( (int) $hts_brk['good'] ) ); ?></span></span>
			<span style="display:flex;align-items:center;gap:3px;font-size:10px;font-weight:700"><span style="width:5px;height:5px;border-radius:50%;background:var(--hts-caution);display:inline-block"></span> <span style="color:rgba(255,255,255,.55)"><?php echo esc_html( number_format_i18n( (int) $hts_brk['mid'] ) ); ?></span></span>
			<span style="display:flex;align-items:center;gap:3px;font-size:10px;font-weight:700"><span style="width:5px;height:5px;border-radius:50%;background:var(--hts-danger);display:inline-block"></span> <span style="color:rgba(255,255,255,.55)"><?php echo esc_html( number_format_i18n( (int) $hts_brk['low'] ) ); ?></span></span>
		</div>
		<?php if ( $hts_delta > 0 ) : ?>
		<span style="margin-top:8px;font-size:10px;font-weight:700;padding:3px 10px;border-radius:6px;background:rgba(0,210,106,.15);color:#7CEBAD">
			<?php
			printf(
				/* translators: 1: score points gained, 2: number of weeks. */
				esc_html__( '+%1$s pts over %2$s weeks', 'hack-the-seo' ),
				esc_html( number_format_i18n( $hts_delta ) ),
				esc_html( number_format_i18n( $hts_weeks ) )
			);
			?>
		</span>
		<?php elseif ( $hts_delta < 0 ) : ?>
		<span style="margin-top:8px;font-size:10px;font-weight:700;padding:3px 10px;border-radius:6px;background:rgba(255,77,106,.15);color:#FF8FA3">
			<?php
			printf(
				/* translators: 1: score points lost (negative), 2: number of weeks. */
				esc_html__( '%1$s pts over %2$s weeks', 'hack-the-seo' ),
				esc_html( number_format_i18n( $hts_delta ) ),
				esc_html( number_format_i18n( $hts_weeks ) )
			);
			?>
		</span>
		<?php endif; ?>
	</div>
	<?php endif; ?>
</div>

<?php // ── BLOC 1b : Bandeau première analyse (RÉEL LOCAL, AJAX bulk existant) ── ?>
<?php if ( $hts_needs_scan ) : ?>
<div class="hts-ds-card" id="hts-initial-scan" style="margin:20px 0;padding:24px 28px;display:flex;align-items:center;gap:20px;border-left:4px solid var(--hts-geo)">
	<div style="width:48px;height:48px;border-radius:50%;background:var(--hts-geo-soft);display:flex;align-items:center;justify-content:center;flex-shrink:0">
		<?php HTSFree_DS::out( HTSFree_DS::icon( 'zap', 24, 'var(--hts-geo)' ) ); ?>
	</div>
	<div style="flex:1">
		<div style="font-size:15px;font-weight:700;color:var(--hts-text);margin-bottom:4px" id="hts-scan-title">
			<?php
			printf(
				/* translators: %s: number of pages not yet analysed. */
				esc_html__( 'Your %s page(s) have not been analyzed yet', 'hack-the-seo' ),
				esc_html( number_format_i18n( $hts_total ) )
			);
			?>
		</div>
		<div style="font-size:13px;color:var(--hts-text-3);line-height:1.5" id="hts-scan-desc"><?php esc_html_e( 'The analysis runs on your server, sends no data anywhere, and calculates your visibility score.', 'hack-the-seo' ); ?></div>
		<div id="hts-scan-progress" style="display:none;margin-top:10px">
			<div style="height:6px;background:var(--hts-surface);border-radius:3px;overflow:hidden">
				<div id="hts-scan-bar" style="height:100%;width:0%;background:var(--hts-geo);border-radius:3px;transition:width .3s"></div>
			</div>
			<div style="font-size:11px;color:var(--hts-text-3);margin-top:4px" id="hts-scan-counter"></div>
		</div>
	</div>
	<?php
	HTSFree_DS::out( HTSFree_DS::button(
		__( 'Analyze my site', 'hack-the-seo' ),
		'geo',
		'md',
		array(
			'type'    => 'button',
			'id'      => 'hts-scan-btn',
			'onclick' => 'htsDashBulkScore()',
			'style'   => 'white-space:nowrap',
		)
	) );
	?>
</div>
<?php endif; ?>

<?php // ── Checklist « Premières étapes » (RÉELLE, auto-détectée, se masque une fois validée) ── ?>
<?php if ( class_exists( 'HTSFree_Setup_Checklist' ) ) { HTSFree_Setup_Checklist::render(); } ?>

<?php // ═══ BLOC 2 : Carte Google (DÉMO « Coming soon », floutée) + Carte Visibilité IA (RÉELLE) ═══ ?>
<div class="hts-dash-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin:20px 0 20px">

	<?php // ── 2a. Google — structure payante, chiffres DÉMO floutés blur(6px). ── ?>
	<div class="hts-ds-card" style="padding:22px 24px 0;display:flex;flex-direction:column;overflow:hidden">
		<div style="display:flex;align-items:center;gap:8px;margin-bottom:16px">
			<?php HTSFree_DS::out( htsfree_google_g( 20 ) ); ?>
			<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php esc_html_e( 'Google', 'hack-the-seo' ); ?></span>
			<?php HTSFree_DS::out( HTSFree_DS::badge( __( 'Pro', 'hack-the-seo' ), 'geo' ) ); ?>
			<span style="font-size:9px;font-weight:700;padding:2px 8px;border-radius:6px;background:var(--hts-surface);color:var(--hts-text-3);text-transform:uppercase;letter-spacing:.04em"><?php esc_html_e( 'Example', 'hack-the-seo' ); ?></span>
		</div>
		<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px">
			<?php
			// Valeurs d'ILLUSTRATION uniquement (floutées + aria-hidden) : la
			// connexion Search Console arrive dans une prochaine version.
			$hts_gsc_demo = array(
				array( __( 'Clicks', 'hack-the-seo' ), '194', 'var(--hts-accent)' ),
				array( __( 'Impressions', 'hack-the-seo' ), '69 756', 'var(--hts-text)' ),
				array( __( 'Avg. position', 'hack-the-seo' ), '27.4', 'var(--hts-success)' ),
				array( __( 'Avg. CTR', 'hack-the-seo' ), '0.28%', 'var(--hts-text)' ),
			);
			foreach ( $hts_gsc_demo as $hts_g ) :
				?>
			<div style="padding:10px 12px;border-radius:var(--hts-radius-sm);background:var(--hts-surface)">
				<div style="font-size:10px;color:var(--hts-text-3);margin-bottom:2px"><?php echo esc_html( $hts_g[0] ); ?></div>
				<div style="font-size:20px;font-weight:800;color:<?php echo esc_attr( $hts_g[2] ); ?>;letter-spacing:-.03em"><span class="hts-free-blur6" aria-hidden="true"><?php echo esc_html( $hts_g[1] ); ?></span></div>
			</div>
			<?php endforeach; ?>
		</div>
		<div style="margin:0 0 16px">
			<?php // Illustration : ces chiffres ne sont pas de vraies données Search Console. ?>
			<div style="font-size:10px;color:var(--hts-text-3);margin-bottom:10px;font-style:italic"><?php esc_html_e( 'Example figures. Connect Search Console with the Pro plan to see your real clicks, impressions and positions.', 'hack-the-seo' ); ?></div>
			<a href="<?php echo esc_url( htsfree_up_url( $hts_upgrade_base, 'gsc_card' ) ); ?>" style="display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:8px;border:1px solid var(--hts-border);background:var(--hts-surface);color:var(--hts-text-2);font-size:11px;font-weight:600;font-family:var(--hts-font);text-decoration:none">
				<?php esc_html_e( 'See plans', 'hack-the-seo' ); ?>
			</a>
		</div>
		<div style="flex:1"></div>
		<?php
		// Sparkline DÉMO statique (30 points plausibles) — courbe d'illustration,
		// même moteur de rendu que le payant (hts_bleed_spark).
		$hts_gsc_demo_spark = array( 4, 5, 3, 6, 8, 5, 3, 4, 7, 6, 9, 7, 5, 5, 7, 8, 11, 8, 6, 6, 9, 10, 8, 7, 9, 11, 13, 10, 8, 12 );
		HTSFree_DS::out( htsfree_bleed_spark( $hts_gsc_demo_spark, 'var(--hts-accent)', 50 ) );
		?>
	</div>

	<?php // ── 2b. Visibilité IA — RÉELLE (pipeline visites local, même code que le payant). ── ?>
	<div class="hts-ds-card" data-hts-tour="ai" style="padding:22px 24px 0;background:linear-gradient(180deg,var(--hts-geo-soft),var(--hts-bg));border:1px solid var(--hts-geo-border);display:flex;flex-direction:column;overflow:hidden">
		<div style="display:flex;align-items:center;gap:8px;margin-bottom:16px">
			<?php HTSFree_DS::out( HTSFree_DS::icon( 'bot', 18, 'var(--hts-geo)' ) ); ?>
			<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php esc_html_e( 'AI visibility', 'hack-the-seo' ); ?></span>
			<?php // Trend honnête : affiché SEULEMENT si la période précédente a des données ET si la période courante en a aussi (un « -100 % » sur une carte à zéro est vrai mais anxiogène). ?>
			<?php if ( $hts_ai_prev > 0 && $hts_ai_total > 0 && 0 !== (int) round( $hts_ai_trend ) ) : ?>
			<span style="font-size:12px;font-weight:700;color:<?php echo $hts_ai_trend > 0 ? 'var(--hts-success)' : 'var(--hts-danger)'; ?>"><?php echo esc_html( ( $hts_ai_trend > 0 ? '+' : '' ) . round( $hts_ai_trend ) . '%' ); ?></span>
			<?php endif; ?>
		</div>
		<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
			<div style="padding:10px 12px;border-radius:var(--hts-radius-sm);background:rgba(255,255,255,.7)">
				<div style="font-size:10px;color:var(--hts-text-3);margin-bottom:2px"><?php esc_html_e( 'Visits from AI chats', 'hack-the-seo' ); ?></div>
				<div style="font-size:20px;font-weight:800;color:var(--hts-geo);letter-spacing:-.03em"><?php echo esc_html( number_format_i18n( $hts_ai_total ) ); ?></div>
			</div>
			<div style="padding:10px 12px;border-radius:var(--hts-radius-sm);background:rgba(255,255,255,.7)">
				<div style="font-size:10px;color:var(--hts-text-3);margin-bottom:2px"><?php esc_html_e( 'Articles cited by AI', 'hack-the-seo' ); ?></div>
				<div style="font-size:20px;font-weight:800;color:var(--hts-success);letter-spacing:-.03em"><?php echo esc_html( number_format_i18n( $hts_ai_cited ) ); ?></div>
			</div>
		</div>
		<?php if ( ! empty( $hts_ai_sources ) ) : ?>
			<?php
			$hts_max_src = max( 1, (int) ( $hts_ai_sources[0]['count'] ?? 1 ) );
			foreach ( array_slice( $hts_ai_sources, 0, 4 ) as $hts_si => $hts_sr ) :
				$hts_slug  = (string) $hts_sr['source'];
				$hts_scnt  = (int) $hts_sr['count'];
				$hts_pct   = (int) round( $hts_scnt / $hts_max_src * 100 );
				$hts_color = is_array( $htsfree_ai_brands ) && isset( $htsfree_ai_brands[ $hts_slug ]['color'] )
					? $htsfree_ai_brands[ $hts_slug ]['color']
					: ( ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'source_color' ) ) ? HTSFree_Impact_Tracker::source_color( $hts_slug ) : 'var(--hts-geo)' );
				?>
		<div style="display:flex;align-items:center;gap:8px;padding:7px 0;<?php echo $hts_si > 0 ? 'border-top:1px solid var(--hts-geo-border)' : ''; ?>">
			<?php HTSFree_DS::out( htsfree_ai_logo( $hts_slug, 18 ) ); ?>
			<div style="flex:1;height:5px;border-radius:3px;background:rgba(255,255,255,.5);overflow:hidden">
				<div style="width:<?php echo (int) $hts_pct; ?>%;height:100%;border-radius:3px;background:<?php echo esc_attr( $hts_color ); ?>"></div>
			</div>
			<span style="font-size:11px;font-weight:700;color:var(--hts-text);min-width:30px;text-align:right"><?php echo esc_html( number_format_i18n( $hts_scnt ) ); ?></span>
		</div>
			<?php endforeach; ?>
		<?php else : ?>
		<div style="font-size:12px;color:var(--hts-text-3);line-height:1.5;padding:10px 0 6px;text-align:center">
			<?php esc_html_e( 'Tracking has started. Visits coming from ChatGPT, Perplexity or Gemini will appear here.', 'hack-the-seo' ); ?>
		</div>
		<?php endif; ?>
		<div style="flex:1"></div>
		<?php
		if ( ! empty( $hts_ai_spark ) && max( $hts_ai_spark ) > 0 ) {
			HTSFree_DS::out( htsfree_bleed_spark( $hts_ai_spark, 'var(--hts-geo)', 50 ) );
		}
		?>
	</div>
</div>

<?php // ═══ BLOC 3 + 4 : Inbox « To do » (RÉELLE + 1 item Pro flouté) + Groupes de contenus (aperçu Pro) ═══ ?>
<div class="hts-dash-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:28px;align-items:stretch">

	<?php // ── 3. Inbox locale réelle. ── ?>
	<div class="hts-ds-card" id="hts-inbox" style="padding:24px 26px;display:flex;flex-direction:column">
		<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px">
			<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'To do', 'hack-the-seo' ); ?></span>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-audit' ) ); ?>" style="font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none"><?php esc_html_e( 'View all', 'hack-the-seo' ); ?></a>
		</div>

		<?php
		// Les 4 items RÉELS : un item n'apparaît que si son compteur est > 0.
		$hts_items = array();
		if ( (int) $hts_inbox['low'] > 0 ) {
			$hts_items[] = array(
				'title'   => sprintf( /* translators: %s: number of pages. */ _n( '%s page to optimize', '%s pages to optimize', (int) $hts_inbox['low'], 'hack-the-seo' ), number_format_i18n( (int) $hts_inbox['low'] ) ),
				'desc'    => __( 'Their visibility score is under 50/100. They hold the whole site back.', 'hack-the-seo' ),
				'gain'    => __( 'The strongest lever on your score', 'hack-the-seo' ),
				'cta'     => __( 'Audit', 'hack-the-seo' ),
				'url'     => admin_url( 'admin.php?page=htsfree-audit' ),
				'urgency' => 'danger',
				'dot'     => 'fail',
			);
		}
		if ( (int) $hts_inbox['n404'] > 0 ) {
			$hts_items[] = array(
				'title'   => sprintf( /* translators: %s: number of 404 errors. */ _n( '%s 404 error to redirect', '%s 404 errors to redirect', (int) $hts_inbox['n404'], 'hack-the-seo' ), number_format_i18n( (int) $hts_inbox['n404'] ) ),
				'desc'    => __( 'Visitors and robots are landing on missing pages.', 'hack-the-seo' ),
				'gain'    => sprintf( /* translators: %s: number of redirects to create. */ _n( '%s redirect to create', '%s redirects to create', (int) $hts_inbox['n404'], 'hack-the-seo' ), number_format_i18n( (int) $hts_inbox['n404'] ) ),
				'cta'     => __( 'Redirect', 'hack-the-seo' ),
				'url'     => admin_url( 'admin.php?page=htsfree-redirections' ),
				'urgency' => 'caution',
				'dot'     => 'warn',
			);
		}
		if ( (int) $hts_inbox['cannibal'] > 0 ) {
			$hts_items[] = array(
				'title'   => sprintf( /* translators: %s: number of groups of competing pages. */ _n( '%s group of competing pages', '%s groups of competing pages', (int) $hts_inbox['cannibal'], 'hack-the-seo' ), number_format_i18n( (int) $hts_inbox['cannibal'] ) ),
				'desc'    => __( 'These pages target the same keyword and fight for the same Google position.', 'hack-the-seo' ),
				'gain'    => __( 'Positions to consolidate', 'hack-the-seo' ),
				'cta'     => __( 'Resolve', 'hack-the-seo' ),
				'url'     => admin_url( 'admin.php?page=htsfree-cannibalization' ),
				'urgency' => 'caution',
				'dot'     => 'warn',
			);
		}
		if ( (int) $hts_inbox['noalt'] > 0 ) {
			$hts_items[] = array(
				'title'   => sprintf( /* translators: %s: number of images without alt text. */ _n( '%s image without alt text', '%s images without alt text', (int) $hts_inbox['noalt'], 'hack-the-seo' ), number_format_i18n( (int) $hts_inbox['noalt'] ) ),
				'desc'    => __( 'Google does not index images without a description.', 'hack-the-seo' ),
				'gain'    => sprintf( /* translators: %s: number of images to describe. */ _n( '%s image to describe', '%s images to describe', (int) $hts_inbox['noalt'], 'hack-the-seo' ), number_format_i18n( (int) $hts_inbox['noalt'] ) ),
				'cta'     => __( 'Fix', 'hack-the-seo' ),
				'url'     => admin_url( 'upload.php?mode=list' ),
				'urgency' => 'success',
				'dot'     => 'ok',
			);
		}
		?>

		<?php if ( empty( $hts_items ) ) : ?>
		<div style="display:flex;flex-direction:column;align-items:center;gap:8px;padding:26px 0;text-align:center">
			<?php HTSFree_DS::out( HTSFree_DS::icon( 'check', 22, 'var(--hts-success)' ) ); ?>
			<div style="font-size:13px;font-weight:700;color:var(--hts-success)"><?php esc_html_e( 'All clear', 'hack-the-seo' ); ?></div>
			<div style="font-size:12px;color:var(--hts-text-3);line-height:1.5"><?php esc_html_e( 'No page under 50, no 404, no competing pages, no missing alt text.', 'hack-the-seo' ); ?></div>
		</div>
		<?php else : ?>
			<?php foreach ( $hts_items as $hts_ii => $hts_it ) : ?>
		<div style="display:flex;align-items:flex-start;gap:14px;padding:16px 0;min-height:90px;<?php echo $hts_ii > 0 ? 'border-top:1px solid var(--hts-border-sub);' : ''; ?>">
			<div style="width:28px;height:28px;border-radius:8px;background:var(--hts-<?php echo esc_attr( $hts_it['urgency'] ); ?>-bg);display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;color:var(--hts-<?php echo esc_attr( $hts_it['urgency'] ); ?>);flex-shrink:0"><?php echo (int) ( $hts_ii + 1 ); ?></div>
			<div style="flex:1;min-width:0">
				<div style="display:flex;align-items:center;gap:8px">
					<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php echo esc_html( $hts_it['title'] ); ?></span>
					<?php HTSFree_DS::out( HTSFree_DS::dot( $hts_it['dot'] ) ); ?>
				</div>
				<div style="font-size:12px;color:var(--hts-text-3);margin-top:3px;line-height:1.4"><?php echo esc_html( $hts_it['desc'] ); ?></div>
				<div style="font-size:12px;font-weight:700;color:var(--hts-accent);margin-top:6px;min-height:16px"><?php echo esc_html( $hts_it['gain'] ); ?></div>
			</div>
			<a href="<?php echo esc_url( $hts_it['url'] ); ?>" style="padding:7px 16px;border-radius:10px;border:1px solid var(--hts-border);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-text);text-decoration:none;flex-shrink:0"><?php echo esc_html( $hts_it['cta'] ); ?></a>
		</div>
			<?php endforeach; ?>
		<?php endif; ?>

		<?php // ── 5e item : APERÇU Pro flouté (le chiffre est un exemple, jamais une mesure). ── ?>
		<div style="display:flex;align-items:flex-start;gap:14px;padding:16px 0;min-height:90px;border-top:1px solid var(--hts-border-sub);">
			<div style="width:28px;height:28px;border-radius:8px;background:var(--hts-geo-soft);display:flex;align-items:center;justify-content:center;flex-shrink:0">
				<?php HTSFree_DS::out( htsfree_lock_svg( 13, 'var(--hts-geo)' ) ); ?>
			</div>
			<div style="flex:1;min-width:0">
				<div style="display:flex;align-items:center;gap:8px">
					<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php esc_html_e( 'Internal links to create automatically', 'hack-the-seo' ); ?></span>
					<?php HTSFree_DS::out( HTSFree_DS::ultra_badge() ); ?>
				</div>
				<div style="font-size:12px;color:var(--hts-text-3);margin-top:3px;line-height:1.4"><?php esc_html_e( 'Ultra generates and places them for you, in the right spot, on your pages.', 'hack-the-seo' ); ?></div>
				<div style="font-size:12px;font-weight:700;color:var(--hts-geo);margin-top:6px;min-height:16px"><?php esc_html_e( 'Automatic internal linking', 'hack-the-seo' ); ?></div>
			</div>
			<a href="<?php echo esc_url( htsfree_up_url( $hts_upgrade_base, 'inbox_links' ) ); ?>" style="padding:7px 16px;border-radius:10px;border:1px solid var(--hts-geo);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-geo);text-decoration:none;flex-shrink:0"><?php esc_html_e( 'See plans', 'hack-the-seo' ); ?></a>
		</div>

		<div style="flex:1"></div>
		<?php if ( $hts_actions_total > 0 ) : ?>
		<div style="padding-top:14px;margin-top:10px;border-top:1px solid var(--hts-border-sub);text-align:center">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-audit' ) ); ?>" style="display:inline-flex;align-items:center;gap:6px;padding:9px 22px;border-radius:10px;border:1px solid var(--hts-border);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-text);text-decoration:none;font-family:var(--hts-font)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'inbox', 13, 'var(--hts-accent)' ) ); ?>
				<?php
				printf(
					/* translators: %s: number of actions in the local to-do list. */
					esc_html( _n( 'See the %s action', 'See the %s actions', $hts_actions_total, 'hack-the-seo' ) ),
					esc_html( number_format_i18n( $hts_actions_total ) )
				);
				?>
			</a>
		</div>
		<?php endif; ?>
	</div>

	<?php // ── 4. Groupes de contenus : vrais titres, chiffres démo floutés, voile premium Pro. ── ?>
	<div class="hts-ds-card" style="padding:24px 26px;display:flex;flex-direction:column">
		<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px">
			<span style="display:inline-flex;align-items:center;gap:8px">
				<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Content groups', 'hack-the-seo' ); ?></span>
				<span style="font-size:9px;font-weight:700;padding:2px 8px;border-radius:6px;background:var(--hts-surface);color:var(--hts-text-3);text-transform:uppercase;letter-spacing:.04em"><?php esc_html_e( 'Example', 'hack-the-seo' ); ?></span>
			</span>
			<a href="<?php echo esc_url( htsfree_up_url( $hts_upgrade_base, 'groups_header' ) ); ?>" style="font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none"><?php esc_html_e( 'View all', 'hack-the-seo' ); ?></a>
		</div>

		<div style="position:relative;flex:1;overflow:hidden">
			<?php
			// Gabarits de métriques d'ILLUSTRATION (zone floutée + aria-hidden) :
			// format EXACT des lignes du payant, appliqué aux vrais titres du site.
			$hts_group_demo = array(
				array(
					'badge'    => sprintf( /* translators: %s: number of clicks (demo preview value). */ __( '+%s clicks', 'hack-the-seo' ), number_format_i18n( 18 ) ),
					'bc'       => 'var(--hts-success)',
					'bbg'      => 'var(--hts-success-bg)',
					'sub'      => sprintf( /* translators: 1: pages, 2: optimizations, 3: AI visits (demo preview values). */ __( '%1$s pages · %2$s optimizations · %3$s AI visits', 'hack-the-seo' ), 9, 6, 4 ),
					'pct'      => 72,
					'grad'     => 'linear-gradient(90deg,var(--hts-success),var(--hts-accent))',
					'score'    => '72/100',
					'sc'       => 'var(--hts-caution)',
					'declining' => false,
				),
				array(
					'badge'    => sprintf( /* translators: %s: number of clicks (demo preview value). */ __( '+%s clicks', 'hack-the-seo' ), number_format_i18n( 9 ) ),
					'bc'       => 'var(--hts-success)',
					'bbg'      => 'var(--hts-success-bg)',
					'sub'      => sprintf( /* translators: 1: pages, 2: optimizations, 3: AI visits (demo preview values). */ __( '%1$s pages · %2$s optimizations · %3$s AI visits', 'hack-the-seo' ), 7, 4, 3 ),
					'pct'      => 81,
					'grad'     => 'linear-gradient(90deg,var(--hts-success),var(--hts-accent))',
					'score'    => '81/100',
					'sc'       => 'var(--hts-success)',
					'declining' => false,
				),
				array(
					'badge'    => sprintf( /* translators: %s: number of AI visits (demo preview value). */ __( '%s AI visits', 'hack-the-seo' ), number_format_i18n( 2 ) ),
					'bc'       => 'var(--hts-geo)',
					'bbg'      => 'var(--hts-geo-soft)',
					'sub'      => sprintf( /* translators: 1: pages, 2: optimizations, 3: AI visits (demo preview values). */ __( '%1$s pages · %2$s optimizations · %3$s AI visits', 'hack-the-seo' ), 6, 3, 2 ),
					'pct'      => 64,
					'grad'     => 'linear-gradient(90deg,var(--hts-success),var(--hts-accent))',
					'score'    => '64/100',
					'sc'       => 'var(--hts-caution)',
					'declining' => false,
				),
				array(
					'badge'    => sprintf( /* translators: %s: number of clicks lost (demo preview value). */ __( '-%s clicks', 'hack-the-seo' ), number_format_i18n( 6 ) ),
					'bc'       => 'var(--hts-danger)',
					'bbg'      => 'var(--hts-danger-bg)',
					'sub'      => sprintf( /* translators: 1: pages, 2: optimizations, 3: AI visits (demo preview values). */ __( '%1$s pages · %2$s optimizations · %3$s AI visits', 'hack-the-seo' ), 11, 2, 1 ),
					'pct'      => 47,
					'grad'     => 'linear-gradient(90deg,var(--hts-danger),var(--hts-caution))',
					'score'    => '47/100',
					'sc'       => 'var(--hts-danger)',
					'declining' => true,
				),
			);
			?>
			<div class="hts-free-blur5" aria-hidden="true">
				<?php foreach ( array_values( $hts_group_titles ) as $hts_gi => $hts_gt ) : ?>
					<?php $hts_gd = $hts_group_demo[ $hts_gi % 4 ]; ?>
				<div style="padding:16px 0;<?php echo $hts_gi > 0 ? 'border-top:1px solid var(--hts-border-sub);' : ''; ?>">
					<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px">
						<span style="font-size:14px;font-weight:700;color:var(--hts-text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0;flex:1"><?php echo esc_html( $hts_gt ); ?></span>
						<div style="display:flex;align-items:center;gap:6px;flex-shrink:0">
							<span style="font-size:11px;font-weight:700;padding:3px 10px;border-radius:6px;color:<?php echo esc_attr( $hts_gd['bc'] ); ?>;background:<?php echo esc_attr( $hts_gd['bbg'] ); ?>"><?php echo esc_html( $hts_gd['badge'] ); ?></span>
							<?php if ( $hts_gd['declining'] ) : ?>
							<span style="font-size:10px;font-weight:700;padding:3px 10px;border-radius:6px;border:1px solid var(--hts-danger);color:var(--hts-danger)"><?php esc_html_e( 'Analyze', 'hack-the-seo' ); ?></span>
							<?php endif; ?>
						</div>
					</div>
					<div style="font-size:12px;color:var(--hts-text-3);margin-bottom:10px"><?php echo esc_html( $hts_gd['sub'] ); ?></div>
					<div style="display:flex;align-items:center;gap:10px">
						<span style="font-size:12px;font-weight:600;color:var(--hts-text-3);min-width:14px;text-align:right">0</span>
						<div style="flex:1;height:6px;border-radius:3px;background:var(--hts-border-sub);overflow:hidden">
							<div style="height:100%;border-radius:3px;background:<?php echo esc_attr( $hts_gd['grad'] ); ?>;width:<?php echo (int) $hts_gd['pct']; ?>%"></div>
						</div>
						<span style="font-size:12px;font-weight:700;color:<?php echo esc_attr( $hts_gd['sc'] ); ?>;min-width:40px;text-align:right"><?php echo esc_html( $hts_gd['score'] ); ?></span>
					</div>
				</div>
				<?php endforeach; ?>
			</div>

			<?php
			// Voile dégradé (transparent → opaque) + carte premium centrée.
			// 1re déclaration : blancs de la maquette (thème clair, tous
			// navigateurs). 2e : color-mix sur var(--hts-bg) — suit le thème
			// sombre quand le navigateur le supporte.
			?>
			<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;background:linear-gradient(180deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.78) 42%,rgba(255,255,255,.97) 100%);background:linear-gradient(180deg,transparent 0%,color-mix(in srgb,var(--hts-bg) 78%,transparent) 42%,color-mix(in srgb,var(--hts-bg) 97%,transparent) 100%)">
				<div style="background:var(--hts-bg);border:1px solid var(--hts-border);border-radius:16px;box-shadow:var(--hts-shadow-lg);padding:24px 26px;max-width:320px;width:86%;text-align:center;margin-top:36px">
					<div style="width:44px;height:44px;border-radius:50%;background:linear-gradient(135deg,#6366F1,#8B5CF6);display:flex;align-items:center;justify-content:center;margin:0 auto 12px">
						<?php HTSFree_DS::out( htsfree_lock_svg( 20, '#fff' ) ); ?>
					</div>
					<div style="font-size:15px;font-weight:800;color:var(--hts-text);line-height:1.3;margin-bottom:8px"><?php esc_html_e( 'Your semantic cocoons, built automatically', 'hack-the-seo' ); ?></div>
					<div style="font-size:12px;color:var(--hts-text-2);line-height:1.5;margin-bottom:16px"><?php esc_html_e( 'Pro maps your pages into cocoons and plans them. Ultra creates the links between them and measures the clicks you gain, without touching your content.', 'hack-the-seo' ); ?></div>
					<a href="<?php echo esc_url( htsfree_up_url( $hts_upgrade_base, 'groups_overlay' ) ); ?>" style="display:inline-flex;align-items:center;gap:6px;padding:9px 20px;border-radius:10px;border:none;background:var(--hts-geo);color:#fff;font-size:12.5px;font-weight:700;text-decoration:none;font-family:var(--hts-font)"><?php esc_html_e( 'See plans', 'hack-the-seo' ); ?></a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-cocoons' ) ); ?>" style="display:block;margin-top:10px;font-size:11.5px;font-weight:600;color:var(--hts-geo);text-decoration:none"><?php esc_html_e( 'Discover cocoons', 'hack-the-seo' ); ?></a>
				</div>
			</div>
		</div>
	</div>
</div>

<?php // ═══ BLOC 5 + 6 : Mesure d'impact (auto-promo Pro) + Activités récentes (RÉELLES) ═══ ?>
<div class="hts-dash-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px">

	<?php // ── 5. Auto-promo « Mesure d'impact » au DS (remplace « Résultats mesurés »). ── ?>
	<div class="hts-ds-card" style="padding:24px 26px;display:flex;flex-direction:column">
		<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px">
			<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Impact measurement', 'hack-the-seo' ); ?></span>
			<?php HTSFree_DS::out( HTSFree_DS::badge( __( 'Pro', 'hack-the-seo' ), 'geo' ) ); ?>
		</div>
		<div style="flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:24px 8px">
			<div style="width:56px;height:56px;border-radius:50%;background:linear-gradient(135deg,#6366F1,#8B5CF6);display:flex;align-items:center;justify-content:center;margin-bottom:16px">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'zap', 28, '#fff' ) ); ?>
			</div>
			<div style="font-size:18px;font-weight:800;color:var(--hts-text);letter-spacing:-.02em;margin-bottom:8px"><?php esc_html_e( 'Pro measures the impact of every action', 'hack-the-seo' ); ?></div>
			<div style="font-size:13px;color:var(--hts-text-2);line-height:1.6;max-width:320px;margin-bottom:20px"><?php esc_html_e( 'Before/after over 30 days for every optimization: Google clicks, positions, visits from AI chats. You see what really works.', 'hack-the-seo' ); ?></div>
			<a href="<?php echo esc_url( htsfree_up_url( $hts_upgrade_base, 'impact_promo' ) ); ?>" style="display:inline-flex;align-items:center;gap:8px;padding:11px 26px;border-radius:12px;border:none;background:var(--hts-geo);color:#fff;font-size:13px;font-weight:700;text-decoration:none;font-family:var(--hts-font)"><?php esc_html_e( 'Go Pro', 'hack-the-seo' ); ?></a>
		</div>
	</div>

	<?php // ── 6. Activités récentes : feed 100 % réel, statique. ── ?>
	<div class="hts-ds-card" style="padding:24px 26px;display:flex;flex-direction:column">
		<div style="margin-bottom:12px">
			<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Recent activity', 'hack-the-seo' ); ?></span>
		</div>
		<?php if ( empty( $hts_feed ) ) : ?>
		<div style="flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;padding:26px 0;text-align:center">
			<?php HTSFree_DS::out( HTSFree_DS::icon( 'clock', 22, 'var(--hts-text-3)' ) ); ?>
			<div style="font-size:13px;font-weight:600;color:var(--hts-text)"><?php esc_html_e( 'Tracking starts now', 'hack-the-seo' ); ?></div>
			<div style="font-size:12px;color:var(--hts-text-3);line-height:1.5"><?php esc_html_e( 'AI crawler visits and plugin activity will appear here.', 'hack-the-seo' ); ?></div>
		</div>
		<?php else : ?>
		<div style="flex:1;overflow:hidden">
			<?php foreach ( $hts_feed as $hts_fx => $hts_fe ) : ?>
				<?php
				$hts_fop   = max( 0.3, round( 1 - $hts_fx * 0.09, 2 ) );
				$hts_first = ( 0 === $hts_fx );
				?>
			<div style="display:flex;gap:10px;padding:9px 0;opacity:<?php echo esc_attr( $hts_fop ); ?>;border-bottom:1px solid var(--hts-border-sub)">
				<div style="flex-shrink:0;width:20px;display:flex;align-items:flex-start;justify-content:center;padding-top:4px">
					<div style="width:<?php echo $hts_first ? 8 : 6; ?>px;height:<?php echo $hts_first ? 8 : 6; ?>px;border-radius:50%;background:<?php echo $hts_first ? esc_attr( $hts_fe['color'] ) : 'var(--hts-success)'; ?>;<?php echo $hts_first ? 'box-shadow:0 0 6px ' . esc_attr( $hts_fe['color'] ) . ';' : ''; ?>"></div>
				</div>
				<div style="min-width:0;flex:1">
					<div style="font-size:12px;font-weight:<?php echo $hts_first ? 600 : 500; ?>;color:<?php echo $hts_first ? 'var(--hts-text)' : 'var(--hts-text-2)'; ?>;line-height:1.35"><?php echo esc_html( $hts_fe['text'] ); ?></div>
					<div style="display:flex;align-items:center;gap:6px;margin-top:2px">
						<span style="font-size:10px;font-weight:600;color:<?php echo '#7C3AED' === $hts_fe['color'] ? '#7C3AED' : 'var(--hts-text-2)'; ?>"><?php echo esc_html( $hts_fe['chip'] ); ?></span>
						<span style="font-size:10px;color:var(--hts-text-3)"><?php echo esc_html( $hts_fe['time'] ); ?></span>
					</div>
				</div>
			</div>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>
	</div>
</div>

<?php // ── Assistant d'import : uniquement si un concurrent est détecté (RÉEL LOCAL). ── ?>
<?php if ( $hts_wizard_url && ! empty( $hts_competitor ) ) : ?>
<div class="hts-ds-card" style="margin-bottom:20px;border-left:4px solid var(--hts-accent)">
	<div class="hts-ds-card__body" style="display:flex;align-items:center;justify-content:space-between;gap:20px;flex-wrap:wrap">
		<div style="flex:1;min-width:240px">
			<div style="font-size:14px;font-weight:700;color:var(--hts-text);margin-bottom:4px">
				<?php
				printf(
					/* translators: %s: name of the detected SEO plugin. */
					esc_html__( '%s is active on this site', 'hack-the-seo' ),
					esc_html( (string) reset( $hts_competitor ) )
				);
				?>
			</div>
			<div style="font-size:12px;color:var(--hts-text-3);line-height:1.5">
				<?php esc_html_e( 'Bring over your titles, descriptions, noindex, canonical and redirects without losing anything. Preview the import before it runs, and undo it afterwards.', 'hack-the-seo' ); ?>
			</div>
		</div>
		<a href="<?php echo esc_url( $hts_wizard_url ); ?>" class="hts-ds-btn hts-ds-btn--primary hts-ds-btn--sm" style="text-decoration:none;flex-shrink:0"><?php esc_html_e( 'Open the import wizard', 'hack-the-seo' ); ?></a>
	</div>
</div>
<?php endif; ?>

<?php if ( $hts_has_score && $hts_total > 0 && ! $hts_needs_scan ) : ?>
<?php // ── Ré-analyse manuelle (RÉEL LOCAL — bulk score AJAX existant). ── ?>
<div class="hts-ds-card" style="margin-bottom:20px">
	<div class="hts-ds-card__body" style="display:flex;align-items:center;justify-content:space-between;gap:20px;flex-wrap:wrap">
		<div style="flex:1;min-width:240px">
			<div style="font-size:13px;font-weight:700;color:var(--hts-text);margin-bottom:2px" id="hts-scan-title"><?php esc_html_e( 'Re-run the site analysis', 'hack-the-seo' ); ?></div>
			<div style="font-size:12px;color:var(--hts-text-3);line-height:1.5" id="hts-scan-desc">
				<?php
				if ( $hts_unscored > 0 ) {
					printf(
						/* translators: %s: number of pages not yet analysed. */
						esc_html__( '%s page(s) have no score yet. The calculation runs locally.', 'hack-the-seo' ),
						esc_html( number_format_i18n( $hts_unscored ) )
					);
				} else {
					esc_html_e( 'All your pages have a score. Re-run it after a batch of edits.', 'hack-the-seo' );
				}
				?>
			</div>
			<div id="hts-scan-progress" style="display:none;margin-top:10px">
				<div style="height:6px;background:var(--hts-surface);border-radius:3px;overflow:hidden">
					<div id="hts-scan-bar" style="height:100%;width:0%;background:var(--hts-geo);border-radius:3px;transition:width .3s"></div>
				</div>
				<div style="font-size:11px;color:var(--hts-text-3);margin-top:4px" id="hts-scan-counter"></div>
			</div>
		</div>
		<?php
		HTSFree_DS::out( HTSFree_DS::button(
			__( 'Analyze my pages', 'hack-the-seo' ),
			'default',
			'sm',
			array(
				'type'    => 'button',
				'id'      => 'hts-scan-btn',
				'onclick' => 'htsDashBulkScore()',
				'style'   => 'flex-shrink:0',
			)
		) );
		?>
	</div>
</div>
<?php endif; ?>

<?php // ═══ BLOC 7 : Détails techniques (repliable — RÉEL LOCAL + tuiles Pro pointillées) ═══ ?>
<div class="hts-ds-card" style="overflow:hidden;margin-bottom:20px">
	<button type="button" onclick="var b=document.getElementById('hts-dash-tech-body');b.style.display=b.style.display==='none'?'block':'none'" style="width:100%;display:flex;align-items:center;justify-content:space-between;padding:16px 24px;border:none;background:none;cursor:pointer;font-family:var(--hts-font)">
		<div style="display:flex;align-items:center;gap:10px">
			<?php HTSFree_DS::out( HTSFree_DS::icon( 'gear', 16, 'var(--hts-text-3)' ) ); ?>
			<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php esc_html_e( 'Technical details', 'hack-the-seo' ); ?></span>
		</div>
		<div style="display:flex;align-items:center;gap:10px">
			<?php if ( null !== $hts_health ) : ?>
			<span style="font-size:12px;font-weight:700;color:<?php echo $hts_health >= 80 ? 'var(--hts-success)' : ( $hts_health >= 50 ? 'var(--hts-caution)' : 'var(--hts-danger)' ); ?>;padding:3px 12px;border-radius:6px;background:<?php echo $hts_health >= 80 ? 'var(--hts-success-bg)' : ( $hts_health >= 50 ? 'var(--hts-caution-bg)' : 'var(--hts-danger-bg)' ); ?>">
				<?php
				printf(
					/* translators: %s: health-check score percentage. */
					esc_html__( '%s%% OK', 'hack-the-seo' ),
					esc_html( number_format_i18n( (int) $hts_health ) )
				);
				?>
			</span>
			<?php endif; ?>
			<?php HTSFree_DS::out( HTSFree_DS::icon( 'chevron-down', 16, 'var(--hts-text-3)' ) ); ?>
		</div>
	</button>
	<div id="hts-dash-tech-body" style="display:none;padding:0 24px 20px">
		<div id="hts-dash-tech-grid" style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:14px">
			<?php // Tuile RÉELLE : santé plugin. Une valeur non mesurée s'affiche « — ». ?>
			<div style="padding:14px 16px;border-radius:var(--hts-radius-sm);background:var(--hts-surface);border:1px solid var(--hts-border-sub)">
				<div style="font-size:10px;font-weight:600;color:var(--hts-text-3);text-transform:uppercase;letter-spacing:.04em;margin-bottom:8px"><?php esc_html_e( 'Plugin health', 'hack-the-seo' ); ?></div>
				<div style="display:flex;align-items:center;gap:6px">
					<?php HTSFree_DS::out( HTSFree_DS::dot( null === $hts_health ? 'warn' : ( $hts_health >= 80 ? 'ok' : ( $hts_health >= 50 ? 'warn' : 'fail' ) ) ) ); ?>
					<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php echo esc_html( null === $hts_health ? '—' : number_format_i18n( (int) $hts_health ) . '%' ); ?></span>
				</div>
			</div>
			<?php // Tuile RÉELLE : redirections / 404 internes en attente. ?>
			<div style="padding:14px 16px;border-radius:var(--hts-radius-sm);background:var(--hts-surface);border:1px solid var(--hts-border-sub)">
				<div style="font-size:10px;font-weight:600;color:var(--hts-text-3);text-transform:uppercase;letter-spacing:.04em;margin-bottom:8px"><?php esc_html_e( 'Redirects', 'hack-the-seo' ); ?></div>
				<div style="display:flex;align-items:center;gap:6px">
					<?php HTSFree_DS::out( HTSFree_DS::dot( (int) $hts_inbox['n404'] > 0 ? 'warn' : 'ok' ) ); ?>
					<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php echo esc_html( (int) $hts_inbox['n404'] > 0 ? number_format_i18n( (int) $hts_inbox['n404'] ) : __( 'OK', 'hack-the-seo' ) ); ?></span>
				</div>
			</div>
			<?php // Tuiles Pro verrouillées (bord pointillé, cadenas, AUCUNE fausse valeur). ?>
			<?php foreach ( array( __( 'Agents', 'hack-the-seo' ), __( 'Search Console', 'hack-the-seo' ) ) as $hts_tp ) : ?>
			<div style="padding:14px 16px;border-radius:var(--hts-radius-sm);background:transparent;border:1px dashed var(--hts-border)">
				<div style="font-size:10px;font-weight:600;color:var(--hts-text-3);text-transform:uppercase;letter-spacing:.04em;margin-bottom:8px"><?php echo esc_html( $hts_tp ); ?></div>
				<div style="display:flex;align-items:center;gap:6px">
					<?php HTSFree_DS::out( htsfree_lock_svg( 13, 'var(--hts-geo)' ) ); ?>
					<span style="font-size:13px;font-weight:700;color:var(--hts-geo)"><?php esc_html_e( 'Pro', 'hack-the-seo' ); ?></span>
				</div>
			</div>
			<?php endforeach; ?>
		</div>
		<div style="text-align:center">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-health' ) ); ?>" class="hts-ds-btn hts-ds-btn--sm" style="text-decoration:none">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'eye', 13, 'var(--hts-text-2)' ) ); ?> <?php esc_html_e( 'See the full diagnostic', 'hack-the-seo' ); ?>
			</a>
		</div>
	</div>
</div>

<?php if ( $hts_has_score && $hts_total > 0 ) : ?>
<?php
// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
// Nowdoc + strtr() plutot qu'un tampon de sortie : exigence de l'annuaire
// wordpress.org, qui demande qu'un tampon soit toujours referme dans la
// meme portee de fonction. Les valeurs PHP passent par des jetons et
// restent encodees par wp_json_encode() : le JS emis est inchange.
$hts_dash_js = <<<'HTSJS'
(function(){
	var nonce   = /*__NONCE__*/;
	var ajaxUrl = /*__AJAX_URL__*/;
	var running = false;

	/**
	 * Analyse par lots. htsfree_global_score_bulk est paginé par offset et renvoie
	 * { processed, total, done } : on rejoue tant que done est faux.
	 */
	window.htsDashBulkScore = function(){
		if ( running ) { return; }
		running = true;

		// Deux boutons declenchent l'analyse (hero + bandeau) : on masque les deux.
		var btns = [ document.getElementById('hts-scan-btn'), document.getElementById('hts-scan-btn-hero') ].filter( Boolean );
		var prog    = document.getElementById('hts-scan-progress');
		var bar     = document.getElementById('hts-scan-bar');
		var counter = document.getElementById('hts-scan-counter');
		var title   = document.getElementById('hts-scan-title');

		btns.forEach( function( b ) { b.disabled = true; b.style.display = 'none'; } );
		if ( prog )  { prog.style.display = 'block'; }
		if ( title ) { title.textContent = /*__T_ANALYZING__*/; }

		function fail( msg ) {
			if ( title )   { title.textContent = msg; }
			btns.forEach( function( b ) { b.disabled = false; b.style.display = ''; } );
			running = false;
		}

		function batch( offset ) {
			var fd = new FormData();
			fd.append('action', 'htsfree_global_score_bulk');
			fd.append('nonce', nonce);
			fd.append('offset', offset);
			fd.append('batch_size', 10);

			fetch( ajaxUrl, { method: 'POST', body: fd } )
				.then(function(r){ return r.json(); })
				.then(function(r){
					if ( ! r || ! r.success || ! r.data ) {
						fail(/*__T_INTERRUPTED__*/);
						return;
					}
					var d    = r.data;
					var done = d.processed || 0;
					var tot  = d.total || 1;
					var pct  = Math.min( 100, Math.round( done / tot * 100 ) );

					if ( bar )     { bar.style.width = pct + '%'; }
					if ( counter ) { counter.textContent = done + ' / ' + tot; }

					if ( d.done ) {
						if ( title )   { title.textContent = /*__T_COMPLETE__*/; }
						if ( bar )     { bar.style.width = '100%'; }
						setTimeout(function(){ location.reload(); }, 900);
						return;
					}
					// Garde-fou : sans progression, on arrête plutôt que boucler.
					if ( done <= offset ) {
						fail(/*__T_UNFINISHED__*/);
						return;
					}
					setTimeout(function(){ batch( done ); }, 250);
				})
				.catch(function(){
					fail(/*__T_NETWORK__*/);
				});
		}
		batch( 0 );
	};
})();
HTSJS;

$hts_dash_js = strtr(
	$hts_dash_js,
	array(
		'/*__NONCE__*/'         => wp_json_encode( $hts_score_nonce ),
		'/*__AJAX_URL__*/'      => wp_json_encode( $hts_ajax ),
		'/*__T_ANALYZING__*/'   => wp_json_encode( __( 'Analyzing…', 'hack-the-seo' ) ),
		'/*__T_INTERRUPTED__*/' => wp_json_encode( __( 'The analysis was interrupted. Try again.', 'hack-the-seo' ) ),
		'/*__T_COMPLETE__*/'    => wp_json_encode( __( 'Analysis complete', 'hack-the-seo' ) ),
		'/*__T_UNFINISHED__*/'  => wp_json_encode( __( 'The analysis could not finish. Try again.', 'hack-the-seo' ) ),
		'/*__T_NETWORK__*/'     => wp_json_encode( __( 'Network error. Reload the page.', 'hack-the-seo' ) ),
	)
);
htsfree_inline_js( $hts_dash_js );
?>
<?php endif; ?>

<?php
/* Relance du tour. Le bouton principal vit dans la carte « Premières étapes »,
 * mais celle-ci disparait une fois la configuration terminee (ou si elle a ete
 * ecartee) : sans ce lien, le tour devenait definitivement inatteignable alors
 * que son moteur reste charge. Place en pied de page, discret, jamais en tete
 * d'ecran. */
?>
<div style="text-align:center;margin:6px 0 2px">
	<button type="button"
		style="background:none;border:none;padding:4px 8px;font-size:12px;color:var(--hts-text-3);cursor:pointer;text-decoration:underline"
		onclick="if(window.htsStartTour){window.htsStartTour();}return false;">
		<?php esc_html_e( 'Replay the guided tour', 'hack-the-seo' ); ?>
	</button>
</div>
<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>

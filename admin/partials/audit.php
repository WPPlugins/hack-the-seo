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
 * Hack The SEO — Écran « Actions » (slug conservé : htsfree-audit).
 *
 * Partial de RENDU uniquement : la sous-page est déclarée par le loader
 * (slug `htsfree-audit` → hts_free_render_audit()). Aucun add_menu_page /
 * add_submenu_page ici. Le slug ne bouge pas : le dashboard et ses
 * deep-links pointent déjà sur admin.php?page=htsfree-audit.
 *
 * MODÈLE « Actions / Pages Actions » (esprit Inbox du payant v4.1.47,
 * inbox.php) transposé au gratuit, moteur 100 % local :
 *   - HERO « N actions vous attendent » : compteur RÉEL agrégé localement
 *     + anneau Visibilité = moyenne réelle des scores (HTS_Global_Score).
 *   - Sous-nav 4 onglets façon payant : Recommandations (RÉEL) ·
 *     Impact (teaser Pro : l'avant/après mesuré exige Search Console) ·
 *     Historique (RÉEL : journal local hts_activity_logs filtré actions,
 *     lecture seule + bandeau Pro honnête : le rollback en un clic n'existe
 *     que dans Pro, aucun faux bouton désactivé côté gratuit) ·
 *     À venir (teaser Pro : file de pose automatique du workflow).
 *   - RECOMMANDATIONS : cartes-accordéon PAR PAGE (pastille de priorité,
 *     badge type, badge « N actions », signaux réels, paire d'anneaux
 *     score actuel → score projeté, chevron), une ligne par correction
 *     locale détectée + cartes SITE (404, cannibalisation, doublons de
 *     titres, images de la médiathèque, santé technique).
 *   - Chaque ligne : badge facette (Metas / Links / Content / AI), label,
 *     micro-reco, bouton « Fix manually » vers une correction RÉELLE
 *     (éditeur de la page, écran Redirections, écran Cannibalisation,
 *     écran Santé, médiathèque). Rien n'est verrouillé côté diagnostic
 *     ni côté correction manuelle (Guideline 5 wp.org).
 *   - Pro = UNIQUEMENT l'automatisation et la mesure : bouton « Apply »
 *     un-clic montré sur UN exemple (cadenas + badge PRO, CTA
 *     htsfree-upgrade), mur « Apply every fix in one click », onglets
 *     Impact / À venir en pro_wall. Jamais de fausse donnée lisible,
 *     jamais de bouton mort.
 *
 * ── SCORE PROJETÉ (2e anneau) : ESTIMATION HONNÊTE, CALCULÉE LOCALEMENT ──
 * Le score global d'une page (meta `_hts_global_score`, HTS_Global_Score)
 * est un composite documenté :
 *     global = 0.25 × meta + 0.30 × on-page + 0.25 × panel + 0.20 × tech
 * Chaque action listée corrige un critère PRÉCIS d'une de ces grilles.
 * Le score projeté additionne au score actuel les points que la grille
 * elle-même rend à la page une fois l'action faite, pondérés par le poids
 * de la grille dans le composite :
 *   ON-PAGE (poids 0.30, grille /100 : h1 20 · images 25 · headings 15 ·
 *   longueur 10 · densité 10 · liens 10 · lisibilité 10) :
 *     - alt d'images corrigés  → critère images remonte au palier
 *       « Alt OK » = 20/25   → récupéré = max(0, 20 − score_images)
 *     - image ajoutée          → même palier 20/25 (image + alt)
 *     - H1 unique rétabli      → palier « 1 H1 » = 14/20
 *     - mot-clé ajouté au H1   → palier « parfait » = 20/20
 *     - H2/H3 structurés       → palier plein = 15/15
 *     - contenu enrichi 800+   → palier « Good » = 8/10
 *   META (poids 0.25, grille normalisée /100 par HTS_Meta_Score) :
 *     - titre SEO réécrit      → critère title_length à son max (15)
 *     - description réécrite   → critère desc_length à son max (15)
 *     récupéré_% = (points rendus / max_total de la grille) × 100
 *   TECH (poids 0.20, 6 checks /100 de HTS_Global_Score) :
 *     - schema réactivé        → check schema  = +15
 *     - noindex retiré         → check indexing = +20
 *   delta = round(0.30 × rec_onpage + 0.25 × rec_meta_% + 0.20 × rec_tech)
 *   projeté = min(100, score_actuel + delta)
 * Aucun chiffre n'est inventé : chaque point vient de la propre grille de
 * scoring locale du plugin, re-calculable en relançant l'analyse. L'anneau
 * projeté est présenté comme une estimation (title explicite). Les données
 * SaaS du payant (impact GSC, workflow) ne sont NI simulées NI affichées.
 *
 * PERF — tout est construit depuis les metas DÉJÀ en base via des requêtes
 * bornées (LIMIT), agrégées dans un transient `hts_free_actions_v1`
 * (TTL 300 s). Aucun scan lourd au rendu : le (re)calcul passe par le
 * bouton « Analyze my pages » (AJAX paginé existant, nonce + capacité),
 * qui purge le cache au rechargement (`htsfree_rescan=1`).
 *
 * Actions AJAX consommées (chacune vérifie nonce + capacité dans son
 * module — inchangées) :
 *   htsfree_health_run_all    → HTS_Health_Check::ajax_run_all()    (nonce htsfree_admin_nonce)
 *   htsfree_global_score_bulk → HTS_Global_Score::ajax_bulk_score() (nonce htsfree_nonce, paginé)
 *   htsfree_cannibal_scan     → HTS_Cannibalization::ajax_scan()    (nonce htsfree_admin_nonce, best-effort)
 *
 * @package HackTheSEO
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

global $wpdb;

$htsfree_admin_nonce = wp_create_nonce( 'htsfree_admin_nonce' );
$hts_score_nonce = wp_create_nonce( 'htsfree_nonce' );
$hts_ajax        = admin_url( 'admin-ajax.php' );
$hts_upgrade_url = admin_url( 'admin.php?page=htsfree-upgrade' );

$hts_url_cannibal = admin_url( 'admin.php?page=htsfree-cannibalization' );
$hts_url_redirect = admin_url( 'admin.php?page=htsfree-redirections' );
$hts_url_health   = admin_url( 'admin.php?page=htsfree-health' );
$hts_url_media    = admin_url( 'upload.php?mode=list' );

// Cadenas partagé avec le dashboard (même nom, garde function_exists : la
// première déclaration gagne, aucune redéclaration possible).
if ( ! function_exists( 'htsfree_lock_svg' ) ) {
	function htsfree_lock_svg( $size, $color ) {
		return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr( $color ) . '" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0"><rect x="3" y="11" width="18" height="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>';
	}
}

// Neutralise les tirets cadratin/demi-cadratin dans les chaînes GÉNÉRÉES par les
// modules HTS (détails de scoring, messages du journal) : certaines sont en
// français et embarquent « — ». Cet écran ne doit jamais afficher de cadratin au
// client (règle UI). On remplace par un point médian, séparateur déjà employé
// ici (les signaux sont joints par « · »). N'altère pas le contenu utilisateur.
if ( ! function_exists( 'htsfree_no_emdash' ) ) {
	function htsfree_no_emdash( $s ) {
		return str_replace(
			array( "\xE2\x80\x94", "\xE2\x80\x93", "\xE2\x80\x95" ), // — – ―
			array( "\xC2\xB7", "\xC2\xB7", "\xC2\xB7" ),             // ·
			(string) $s
		);
	}
}

/* =========================================================================
 * 1. MODÈLE — agrégats locaux bornés, cache transient 300 s.
 *
 * Le modèle est un tableau pur (aucun HTML) : compteurs du hero, cartes
 * PAGE (issues _hts_onpage_detail + métas + schema + noindex + groupe de
 * cannibalisation), cartes SITE (404, cannibalisation, doublons, images
 * médiathèque, santé), compteurs de facettes. `htsfree_rescan=1` (posé par le
 * bouton « Analyze my pages » à la fin de son cycle AJAX) purge le cache.
 * ====================================================================== */

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture seule : purge de cache d'affichage, aucune écriture de donnée.
$hts_force_fresh = isset( $_GET['htsfree_rescan'] );

// Modèle des actions (agrégats locaux bornés, cache transient 300 s). Bâti par
// le helper partagé hts_free_actions_model() : le dashboard consomme le MÊME
// modèle (même transient) via hts_free_actions_total(), garantissant un total
// d'actions identique entre les deux écrans.
$hts_model = htsfree_actions_model( $hts_force_fresh );

/* =========================================================================
 * 2. VARIABLES DE RENDU.
 * ====================================================================== */
$hts_total       = (int) $hts_model['total'];
$hts_scored      = (int) $hts_model['scored'];
$hts_unscored    = (int) $hts_model['unscored'];
$hts_avg         = (int) $hts_model['average'];
$hts_ran_once    = ! empty( $hts_model['ran_once'] );
$hts_cards       = (array) $hts_model['cards'];
$hts_facets      = (array) $hts_model['facets'];
$hts_total_units = (int) $hts_model['total_units'];
$hts_last_audit  = (string) $hts_model['health_last'];

// Onglet actif (deep-link ?actions_tab=..., lecture seule).
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simple sélection d'onglet d'affichage.
$hts_active_tab = isset( $_GET['actions_tab'] ) ? sanitize_key( wp_unslash( $_GET['actions_tab'] ) ) : 'pending';
if ( ! in_array( $hts_active_tab, array( 'pending', 'impact', 'history', 'journal' ), true ) ) {
	$hts_active_tab = 'pending';
}

// Historique local RÉEL : journal d'activité filtré sur les actions faites
// sur le site (jamais mis en cache : lecture d'option, coût nul).
$hts_action_sources = array( 'robots', 'redirects', 'cannibalization', 'sitemap', 'llmstxt', 'indexnow', 'settings', 'breadcrumbs', 'coexistence', 'permalinks', 'schema', 'meta', 'audit' );
$hts_history        = array();
if ( function_exists( 'htsfree_get_logs' ) ) {
	foreach ( (array) htsfree_get_logs( 200 ) as $hts_lg ) {
		if ( in_array( (string) ( $hts_lg['source'] ?? '' ), $hts_action_sources, true ) ) {
			$hts_history[] = $hts_lg;
		}
		if ( count( $hts_history ) >= 30 ) {
			break;
		}
	}
}

// Facettes affichées (pills) : libellés courts façon payant.
$hts_facet_pills = array(
	array( 'id' => 'all',     'label' => __( 'All', 'hack-the-seo' ),            'icon' => '' ),
	array( 'id' => 'meta',    'label' => __( 'Titles & metas', 'hack-the-seo' ), 'icon' => '' ),
	array( 'id' => 'links',   'label' => __( 'Links', 'hack-the-seo' ),          'icon' => 'link' ),
	array( 'id' => 'content', 'label' => __( 'Content', 'hack-the-seo' ),        'icon' => 'edit' ),
	array( 'id' => 'ia',      'label' => __( 'AI visibility', 'hack-the-seo' ),  'icon' => 'bot' ),
);
$hts_facet_badges = array(
	'meta'    => array( __( 'Metas', 'hack-the-seo' ), 'accent' ),
	'links'   => array( __( 'Links', 'hack-the-seo' ), 'info' ),
	'content' => array( __( 'Content', 'hack-the-seo' ), 'default' ),
	'ia'      => array( __( 'AI', 'hack-the-seo' ), 'geo' ),
);
$hts_sev_color = function ( $s ) {
	if ( 'critical' === $s ) {
		return 'var(--hts-danger)';
	}
	return 'warning' === $s ? 'var(--hts-caution)' : 'var(--hts-info)';
};
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>

<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
// Nowdoc plutot qu'un tampon de sortie : exigence de l'annuaire
// wordpress.org, aucun tampon ne doit rester ouvert dans une portee.
$hts_actions_css = <<<'HTSCSS'
@media(max-width:782px){
	.hts-hero{flex-direction:column !important;text-align:center;padding:28px 20px 24px !important}
	.hts-actions-hero-kpis{justify-content:center !important}
}
.hts-actions-line:hover{background:var(--hts-surface)}
.hts-actions-filter{display:flex;align-items:center;gap:5px;padding:7px 14px;border-radius:20px;font-size:12px;font-weight:600;cursor:pointer;font-family:var(--hts-font);background:transparent;border:1.5px solid var(--hts-border);color:var(--hts-text-2)}
.hts-actions-filter.active{background:var(--hts-accent);border-color:transparent;color:#fff}
.hts-actions-card-head:focus-visible{outline:2px solid var(--hts-accent);outline-offset:-2px}
HTSCSS;

htsfree_inline_css( $hts_actions_css );
?>

<?php // ── HERO : « N actions vous attendent » + anneau Visibilité (réels) ── ?>
<div class="hts-hero" style="display:flex;align-items:center;justify-content:space-between;position:relative;overflow:hidden;padding:36px 40px 32px;gap:24px">
	<div style="position:absolute;top:-40px;right:-20px;width:220px;height:220px;border-radius:50%;background:radial-gradient(circle,<?php echo $hts_total_units > 0 ? 'rgba(255,77,106,.12)' : 'rgba(99,102,241,.12)'; ?> 0%,transparent 70%);pointer-events:none"></div>
	<div style="flex:1;z-index:1;min-width:0">
		<div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
			<?php HTSFree_DS::out( HTSFree_DS::dot( $hts_total_units > 0 ? 'warn' : 'ok', 8 ) ); ?>
			<span style="font-size:11px;font-weight:600;color:rgba(255,255,255,.45);text-transform:uppercase;letter-spacing:.08em"><?php esc_html_e( 'Actions', 'hack-the-seo' ); ?></span>
		</div>
		<h1 class="hts-hero__title" style="font-size:32px;letter-spacing:-.04em;line-height:1.2">
			<?php
			if ( 0 === $hts_total ) {
				esc_html_e( 'Nothing to analyze yet', 'hack-the-seo' );
			} elseif ( ! $hts_ran_once && 0 === $hts_total_units ) {
				esc_html_e( 'Find out what to fix first', 'hack-the-seo' );
			} elseif ( 0 === $hts_total_units ) {
				esc_html_e( 'All caught up.', 'hack-the-seo' );
			} else {
				printf(
					/* translators: %s: number of pending local actions. */
					esc_html( _n( '%s action is waiting for you.', '%s actions are waiting for you.', $hts_total_units, 'hack-the-seo' ) ),
					esc_html( number_format_i18n( $hts_total_units ) )
				);
			}
			?>
		</h1>
		<p class="hts-hero__sub" style="margin:10px 0 0;line-height:1.6;max-width:560px">
			<?php
			// Sous-titre honnête : uniquement des compteurs locaux réels.
			$hts_hero_parts = array();
			if ( (int) $hts_model['weak_content'] > 0 ) {
				/* translators: %s: number of pages scoring under 50. */
				$hts_hero_parts[] = sprintf( _n( '%s page under 50', '%s pages under 50', (int) $hts_model['weak_content'], 'hack-the-seo' ), number_format_i18n( (int) $hts_model['weak_content'] ) );
			}
			if ( (int) $hts_model['n404'] > 0 ) {
				/* translators: %s: number of 404 errors. */
				$hts_hero_parts[] = sprintf( _n( '%s 404', '%s 404s', (int) $hts_model['n404'], 'hack-the-seo' ), number_format_i18n( (int) $hts_model['n404'] ) );
			}
			if ( (int) $hts_model['cb_groups'] > 0 ) {
				/* translators: %s: number of groups of competing pages. */
				$hts_hero_parts[] = sprintf( _n( '%s competing group', '%s competing groups', (int) $hts_model['cb_groups'], 'hack-the-seo' ), number_format_i18n( (int) $hts_model['cb_groups'] ) );
			}
			if ( (int) $hts_model['noalt'] > 0 ) {
				/* translators: %s: number of images without alt text. */
				$hts_hero_parts[] = sprintf( _n( '%s image without alt', '%s images without alt', (int) $hts_model['noalt'], 'hack-the-seo' ), number_format_i18n( (int) $hts_model['noalt'] ) );
			}
			if ( ! empty( $hts_hero_parts ) ) {
				echo esc_html( implode( ' · ', $hts_hero_parts ) );
			} elseif ( 0 === $hts_total ) {
				esc_html_e( 'Publish some content, then analyze your pages: every fix will be listed here, page by page.', 'hack-the-seo' );
			} elseif ( ! $hts_ran_once ) {
				esc_html_e( 'Analyze your pages to get a to-do list built from your own content. Everything runs locally, nothing is sent anywhere.', 'hack-the-seo' );
			} else {
				esc_html_e( 'No page under 50, no 404, no competing pages, no missing alt text.', 'hack-the-seo' );
			}
			?>
		</p>
	</div>

	<?php if ( $hts_scored > 0 ) : ?>
	<div style="display:flex;flex-direction:column;align-items:center;gap:8px;z-index:1;flex-shrink:0">
		<?php
		$hts_ring_size = 96;
		$hts_ring_sw   = 6;
		$hts_ring_r    = ( $hts_ring_size - $hts_ring_sw ) / 2;
		$hts_ring_ci   = 2 * M_PI * $hts_ring_r;
		$hts_ring_off  = $hts_ring_ci * ( 1 - $hts_avg / 100 );
		$hts_ring_col  = $hts_avg >= 70 ? 'var(--hts-success)' : ( $hts_avg >= 50 ? 'var(--hts-caution)' : 'var(--hts-danger)' );
		?>
		<svg width="<?php echo (int) $hts_ring_size; ?>" height="<?php echo (int) $hts_ring_size; ?>" style="transform:rotate(-90deg);flex-shrink:0" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: average visibility score out of 100. */ __( 'Average visibility score: %d out of 100', 'hack-the-seo' ), $hts_avg ) ); ?>">
			<circle cx="<?php echo (int) ( $hts_ring_size / 2 ); ?>" cy="<?php echo (int) ( $hts_ring_size / 2 ); ?>" r="<?php echo esc_attr( $hts_ring_r ); ?>" fill="none" stroke="rgba(255,255,255,.06)" stroke-width="<?php echo (int) $hts_ring_sw; ?>"/>
			<circle cx="<?php echo (int) ( $hts_ring_size / 2 ); ?>" cy="<?php echo (int) ( $hts_ring_size / 2 ); ?>" r="<?php echo esc_attr( $hts_ring_r ); ?>" fill="none" stroke="<?php echo esc_attr( $hts_ring_col ); ?>" stroke-width="<?php echo (int) $hts_ring_sw; ?>" stroke-dasharray="<?php echo esc_attr( round( $hts_ring_ci, 2 ) ); ?>" stroke-dashoffset="<?php echo esc_attr( round( $hts_ring_off, 2 ) ); ?>" stroke-linecap="round"/>
			<text x="<?php echo (int) ( $hts_ring_size / 2 ); ?>" y="<?php echo (int) ( $hts_ring_size / 2 ); ?>" text-anchor="middle" dominant-baseline="central" style="transform:rotate(90deg);transform-origin:center;font-size:27px;font-weight:800;fill:#fff;font-family:var(--hts-font)"><?php echo (int) $hts_avg; ?></text>
		</svg>
		<span style="font-size:9px;font-weight:700;color:rgba(255,255,255,.35);text-transform:uppercase;letter-spacing:.1em"><?php esc_html_e( 'Visibility', 'hack-the-seo' ); ?></span>
		<div style="font-size:10px;color:rgba(255,255,255,.4);font-weight:600">
			<?php
			printf(
				/* translators: 1: number of scored pages, 2: total pages. */
				esc_html__( '%1$s of %2$s pages analyzed', 'hack-the-seo' ),
				esc_html( number_format_i18n( $hts_scored ) ),
				esc_html( number_format_i18n( $hts_total ) )
			);
			?>
		</div>
	</div>
	<?php endif; ?>
</div>

<?php // ── Moteur local « Analyze my pages » : AJAX paginé existant, conservé ── ?>
<div class="hts-ds-card" id="hts-audit-runner" style="margin:20px 0;<?php echo $hts_ran_once ? '' : 'border-left:4px solid var(--hts-geo);'; ?>">
	<div class="hts-ds-card__body" style="display:flex;align-items:center;justify-content:space-between;gap:20px;flex-wrap:wrap">
		<div style="flex:1;min-width:240px">
			<div style="font-size:14px;font-weight:700;color:var(--hts-text);margin-bottom:3px" id="hts-audit-run-title">
				<?php echo $hts_ran_once ? esc_html__( 'Refresh the analysis', 'hack-the-seo' ) : esc_html__( 'Analyze your pages for the first time', 'hack-the-seo' ); ?>
			</div>
			<div style="font-size:12px;color:var(--hts-text-3);line-height:1.5" id="hts-audit-run-desc">
				<?php
				if ( '' !== $hts_last_audit && strtotime( $hts_last_audit ) ) {
					printf(
						/* translators: %s: human-readable time since the last analysis. */
						esc_html__( 'Last run %s ago. Scores, technical checks and competing pages feed the action cards below. Everything runs locally.', 'hack-the-seo' ),
						esc_html( human_time_diff( strtotime( $hts_last_audit ), current_time( 'timestamp' ) ) )
					);
				} else {
					esc_html_e( 'Scores, technical checks and competing pages feed the action cards below. Everything runs locally on your server, nothing is sent anywhere.', 'hack-the-seo' );
				}
				?>
			</div>
			<div id="hts-audit-progress" style="display:none;margin-top:12px">
				<div style="height:6px;background:var(--hts-surface);border-radius:3px;overflow:hidden">
					<div id="hts-audit-bar" style="height:100%;width:0%;background:var(--hts-geo);border-radius:3px;transition:width .3s"></div>
				</div>
				<div style="font-size:11px;color:var(--hts-text-3);margin-top:6px" id="hts-audit-phase"></div>
			</div>
		</div>
		<?php
		HTSFree_DS::out( HTSFree_DS::button(
			__( 'Analyze my pages', 'hack-the-seo' ),
			'geo',
			'md',
			array(
				'type'    => 'button',
				'id'      => 'hts-audit-run-btn',
				'onclick' => 'htsRunAudit()',
				'style'   => 'white-space:nowrap;flex-shrink:0',
			),
			HTSFree_DS::icon( 'refresh', 14, 'rgba(255,255,255,.9)' )
		) );
		?>
	</div>
</div>

<?php // ── SOUS-NAV 4 onglets façon payant (bascule client, aucun rechargement) ── ?>
<?php
HTSFree_DS::out( HTSFree_DS::tab_bar(
	array(
		array( 'id' => 'pending', 'label' => __( 'Recommendations', 'hack-the-seo' ), 'badge' => $hts_total_units, 'icon' => 'edit' ),
		array( 'id' => 'impact',  'label' => __( 'Impact', 'hack-the-seo' ),          'badge' => 0, 'icon' => 'chart' ),
		array( 'id' => 'history', 'label' => __( 'History', 'hack-the-seo' ),         'badge' => 0, 'icon' => 'clock' ),
		array( 'id' => 'journal', 'label' => __( 'Upcoming', 'hack-the-seo' ),        'badge' => 0, 'icon' => 'book' ),
	),
	$hts_active_tab
) );
?>

<?php // ═══ ONGLET 1 : RECOMMANDATIONS (RÉEL, page-centrique) ═══ ?>
<div id="hts-tab-pending" style="display:<?php echo 'pending' === $hts_active_tab ? 'block' : 'none'; ?>;margin-top:18px">

<?php if ( 0 === $hts_total && empty( $hts_cards ) ) : ?>
	<?php
	// État vide absolu : aucun contenu publié.
	HTSFree_DS::out( HTSFree_DS::card(
		HTSFree_DS::empty_state(
			__( 'Nothing to analyze yet', 'hack-the-seo' ),
			__( 'Publish some content, then analyze your pages: every fix will be listed here, page by page, with a direct link to correct it.', 'hack-the-seo' )
		)
	) );
	?>
<?php elseif ( empty( $hts_cards ) ) : ?>
	<?php if ( ! $hts_ran_once ) : ?>
		<?php
		// État vide : jamais analysé. Gros CTA vers le moteur local.
		HTSFree_DS::out( HTSFree_DS::card(
			HTSFree_DS::empty_state(
				__( 'Your action plan starts here', 'hack-the-seo' ),
				__( 'Analyze your pages to build a to-do list from your own content: weak pages, missing alt text, H1 problems, competing pages, 404s. Everything runs locally.', 'hack-the-seo' ),
				__( 'Analyze my pages', 'hack-the-seo' ),
				array( 'type' => 'button', 'onclick' => 'htsRunAudit()' )
			)
		) );
		?>
	<?php else : ?>
		<?php
		HTSFree_DS::out( HTSFree_DS::card(
			HTSFree_DS::empty_state(
				__( 'All caught up', 'hack-the-seo' ),
				__( 'No local action is pending. Analyze your pages again after publishing new content.', 'hack-the-seo' )
			)
		) );
		?>
	<?php endif; ?>
<?php else : ?>

	<?php // ── Pills à facettes avec compteurs réels (composant payant) ── ?>
	<div style="display:flex;align-items:center;gap:6px;margin-bottom:18px;flex-wrap:wrap">
		<?php foreach ( $hts_facet_pills as $hts_fi => $hts_fp ) : ?>
			<?php
			$hts_fc = 'all' === $hts_fp['id'] ? $hts_total_units : (int) ( $hts_facets[ $hts_fp['id'] ] ?? 0 );
			if ( 'all' !== $hts_fp['id'] && 0 === $hts_fc ) {
				continue;
			}
			?>
		<button type="button" class="hts-actions-filter<?php echo 0 === $hts_fi ? ' active' : ''; ?>" data-facet="<?php echo esc_attr( $hts_fp['id'] ); ?>">
			<?php
			if ( '' !== $hts_fp['icon'] ) {
				HTSFree_DS::out( HTSFree_DS::icon( $hts_fp['icon'], 12, 'currentColor' ) );
			}
			?>
			<?php echo esc_html( $hts_fp['label'] ); ?> <span style="opacity:.7">(<?php echo esc_html( number_format_i18n( $hts_fc ) ); ?>)</span>
		</button>
		<?php endforeach; ?>
	</div>

	<?php // ── Cartes-accordéon (pages puis diagnostics site, triées par priorité) ── ?>
	<div id="hts-actions-cards">
	<?php $hts_example_done = false; ?>
	<?php foreach ( $hts_cards as $hts_ci => $hts_c ) : ?>
		<?php
		$hts_is_page  = ( 'page' === $hts_c['kind'] );
		$hts_facetset = array();
		foreach ( $hts_c['actions'] as $hts_a ) {
			$hts_facetset[ $hts_a['facet'] ] = true;
		}
		$hts_facets_str = implode( ',', array_keys( $hts_facetset ) );
		$hts_dot_col    = $hts_sev_color( $hts_c['sev'] );
		$hts_act_ct     = (int) $hts_c['units'];
		$hts_body_id    = 'hts-actions-body-' . $hts_ci;
		?>
	<div class="hts-ds-card hts-actions-card" style="padding:0;margin-bottom:14px;overflow:hidden" data-facets="<?php echo esc_attr( $hts_facets_str ); ?>">
		<div class="hts-actions-card-head" role="button" tabindex="0" aria-expanded="false" aria-controls="<?php echo esc_attr( $hts_body_id ); ?>" onclick="htsActionsToggle(this.parentNode)" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();htsActionsToggle(this.parentNode)}" style="width:100%;display:flex;align-items:center;gap:14px;padding:18px 22px;border:none;background:none;cursor:pointer;font-family:var(--hts-font);text-align:left">
			<div style="width:10px;height:10px;border-radius:50%;background:<?php echo esc_attr( $hts_dot_col ); ?>;flex-shrink:0"></div>
			<div style="flex:1;min-width:0">
				<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
					<span style="font-size:15px;font-weight:700;color:var(--hts-text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:100%">
						<?php if ( $hts_is_page && ! empty( $hts_c['edit'] ) ) : ?>
							<a href="<?php echo esc_url( $hts_c['edit'] ); ?>" style="color:inherit;text-decoration:none" onclick="event.stopPropagation()"><?php echo esc_html( $hts_c['title'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $hts_c['title'] ); ?>
						<?php endif; ?>
					</span>
					<?php
					if ( $hts_is_page ) {
						// Badge type de contenu (parité payant : Produit/Page/Article).
						if ( 'product' === $hts_c['ptype'] || 'product_variation' === $hts_c['ptype'] ) {
							HTSFree_DS::out( HTSFree_DS::badge( __( 'Product', 'hack-the-seo' ), 'success' ) );
						} elseif ( 'page' === $hts_c['ptype'] ) {
							HTSFree_DS::out( HTSFree_DS::badge( __( 'Page', 'hack-the-seo' ), 'accent' ) );
						} else {
							HTSFree_DS::out( HTSFree_DS::badge( __( 'Article', 'hack-the-seo' ), 'default' ) );
						}
					} else {
						HTSFree_DS::out( HTSFree_DS::badge( __( 'Site', 'hack-the-seo' ), 'info' ) );
					}
					/* translators: %s: number of pending actions on this card. */
					HTSFree_DS::out( HTSFree_DS::badge( sprintf( _n( '%s action', '%s actions', $hts_act_ct, 'hack-the-seo' ), number_format_i18n( $hts_act_ct ) ) ) );
					?>
				</div>
				<div style="font-size:12px;color:var(--hts-text-3);margin-top:3px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
					<?php echo esc_html( ! empty( $hts_c['signals'] ) ? implode( ' · ', $hts_c['signals'] ) : __( 'Local diagnostic', 'hack-the-seo' ) ); ?>
				</div>
			</div>
			<div style="display:flex;align-items:center;gap:6px;flex-shrink:0">
				<?php if ( $hts_is_page && (int) $hts_c['score'] > 0 ) : ?>
					<?php
					// Paire d'anneaux : score réel actuel → score projeté (estimation
					// locale : points de la grille rendus par les corrections, cf. doc
					// en tête de fichier). L'anneau projeté n'apparaît que si le gain
					// estimé est non nul, et se présente comme une estimation.
					?>
					<span title="<?php echo esc_attr( sprintf( /* translators: 1: current score, 2: projected score. */ __( 'Current score %1$d. If you apply the fixes below, the local scoring grid gives this page back its points: estimated %2$d.', 'hack-the-seo' ), (int) $hts_c['score'], (int) $hts_c['projected'] ) ); ?>" style="display:inline-flex;align-items:center;gap:6px">
						<?php HTSFree_DS::out( HTSFree_DS::ring( (int) $hts_c['score'], 36, 3 ) ); ?>
						<?php if ( (int) $hts_c['projected'] > (int) $hts_c['score'] ) : ?>
							<?php HTSFree_DS::out( HTSFree_DS::icon( 'chevron-right', 12, 'var(--hts-text-3)' ) ); ?>
							<?php HTSFree_DS::out( HTSFree_DS::ring( (int) $hts_c['projected'], 36, 3 ) ); ?>
						<?php endif; ?>
					</span>
				<?php else : ?>
					<span style="font-size:12px;font-weight:700;color:<?php echo esc_attr( $hts_dot_col ); ?>;padding:4px 10px;border-radius:6px;border:1.5px solid <?php echo esc_attr( $hts_dot_col ); ?>;white-space:nowrap"><?php echo esc_html( number_format_i18n( $hts_act_ct ) ); ?></span>
				<?php endif; ?>
			</div>
			<div class="hts-actions-chev" style="transition:transform .15s"><?php HTSFree_DS::out( HTSFree_DS::icon( 'chevron-down', 16, 'var(--hts-text-3)' ) ); ?></div>
		</div>

		<div class="hts-actions-body" id="<?php echo esc_attr( $hts_body_id ); ?>" style="display:none;border-top:1px solid var(--hts-border-sub)">
			<?php foreach ( $hts_c['actions'] as $hts_ai => $hts_a ) : ?>
				<?php
				$hts_bl = isset( $hts_facet_badges[ $hts_a['facet'] ] ) ? $hts_facet_badges[ $hts_a['facet'] ] : $hts_facet_badges['content'];
				?>
			<div class="hts-actions-line" data-facet="<?php echo esc_attr( $hts_a['facet'] ); ?>" style="padding:14px 22px;<?php echo $hts_ai > 0 ? 'border-top:1px solid var(--hts-border-sub);' : ''; ?><?php echo 'ia' === $hts_a['facet'] ? 'background:var(--hts-geo-soft);' : ''; ?>">
				<div style="display:flex;align-items:flex-start;gap:12px">
					<div style="flex:1;min-width:0">
						<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;<?php echo '' !== $hts_a['sugg'] ? 'margin-bottom:4px' : ''; ?>">
							<?php HTSFree_DS::out( HTSFree_DS::badge( $hts_bl[0], $hts_bl[1] ) ); ?>
							<span style="font-size:13px;font-weight:700;color:var(--hts-text)"><?php echo esc_html( $hts_a['label'] ); ?></span>
						</div>
						<?php if ( '' !== $hts_a['sugg'] ) : ?>
						<div style="font-size:12px;color:var(--hts-text-2);line-height:1.5"><?php echo esc_html( htsfree_no_emdash( $hts_a['sugg'] ) ); ?></div>
						<?php endif; ?>
					</div>
					<div style="display:flex;gap:6px;flex-shrink:0;align-items:center">
						<?php if ( ! $hts_example_done ) : ?>
							<?php
							// UN SEUL exemple sur tout l'écran : le « Apply » automatique
							// du payant, montré verrouillé (cadenas + badge ULTRA : palier Ultra). Jamais
							// mort : le clic mène à l'offre. La correction MANUELLE
							// gratuite reste offerte juste à côté (Guideline 5).
							$hts_example_done = true;
							?>
						<a href="<?php echo esc_url( $hts_upgrade_url ); ?>" title="<?php esc_attr_e( 'Ultra applies this fix for you, in one click, reversibly.', 'hack-the-seo' ); ?>" style="display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:var(--hts-radius-sm);border:1px solid var(--hts-geo);color:var(--hts-geo);font-size:11px;font-weight:700;text-decoration:none;white-space:nowrap">
							<?php HTSFree_DS::out( htsfree_lock_svg( 11, 'var(--hts-geo)' ) ); ?>
							<?php esc_html_e( 'Apply', 'hack-the-seo' ); ?>
							<?php HTSFree_DS::out( HTSFree_DS::ultra_badge( 'margin-left:0' ) ); ?>
						</a>
						<?php endif; ?>
						<?php if ( ! empty( $hts_a['fix_url'] ) ) : ?>
						<a href="<?php echo esc_url( $hts_a['fix_url'] ); ?>" class="hts-ds-btn hts-ds-btn--sm" style="text-decoration:none;white-space:nowrap"><?php echo esc_html( $hts_a['fix_label'] ); ?></a>
						<?php endif; ?>
					</div>
				</div>
			</div>
			<?php endforeach; ?>
		</div>
	</div>
	<?php endforeach; ?>
	</div>

	<?php if ( $hts_unscored > 0 ) : ?>
	<div style="display:flex;align-items:center;gap:10px;padding:10px 14px;border:1.5px solid var(--hts-border);border-radius:var(--hts-radius-sm);margin-bottom:20px;font-size:12px;color:var(--hts-text-3)">
		<?php HTSFree_DS::out( HTSFree_DS::icon( 'info', 14, 'var(--hts-text-3)' ) ); ?>
		<div style="flex:1">
			<?php
			printf(
				/* translators: %s: number of pages not analyzed yet. */
				esc_html( _n( '%s page has not been analyzed yet. Analyze your pages to reveal its actions.', '%s pages have not been analyzed yet. Analyze your pages to reveal their actions.', $hts_unscored, 'hack-the-seo' ) ),
				esc_html( number_format_i18n( $hts_unscored ) )
			);
			?>
		</div>
	</div>
	<?php endif; ?>

	<?php // ── AVANT-GOÛT PRO : appliquer toutes les corrections d'un coup ── ?>
	<?php
	HTSFree_DS::out( HTSFree_DS::pro_wall( array(
		'title'    => __( 'Apply every fix in one click', 'hack-the-seo' ),
		'desc'     => __( 'The action list above is free and complete, and every manual fix stays free. Ultra applies them for you across the whole site: titles, descriptions, alt texts, internal links, redirects. Every change stays reversible.', 'hack-the-seo' ),
		'button'   => __( 'See plans', 'hack-the-seo' ),
		'subtitle' => __( 'Your data stays on your server.', 'hack-the-seo' ),
		'url'      => $hts_upgrade_url,
		'preview'  => true,
	) ) );
	?>

<?php endif; ?>
</div>

<?php // ═══ ONGLET 2 : IMPACT (teaser Pro honnête : la mesure exige Search Console) ═══ ?>
<div id="hts-tab-impact" style="display:<?php echo 'impact' === $hts_active_tab ? 'block' : 'none'; ?>;margin-top:18px">
	<?php
	// L'avant/après mesuré du payant (courbe 90 j, clics Google, marqueurs de
	// lots, trajectoire attendue) repose sur Search Console + le workflow
	// SaaS. Aucune donnée locale ne peut le simuler honnêtement : aperçu
	// flouté générique + cadenas + CTA, jamais un chiffre présenté comme réel.
	HTSFree_DS::out( HTSFree_DS::pro_wall( array(
		'title'    => __( 'Measure the real impact of every action', 'hack-the-seo' ),
		'desc'     => __( 'Before/after on your Google clicks for each applied fix: a 90-day curve per page, Google update markers and an expected trajectory. Requires Google Search Console, included with Pro.', 'hack-the-seo' ),
		'button'   => __( 'See the Pro plan', 'hack-the-seo' ),
		'subtitle' => __( 'The action list and manual fixes stay free.', 'hack-the-seo' ),
		'url'      => $hts_upgrade_url,
		'preview'  => true,
	) ) );
	?>
</div>

<?php // ═══ ONGLET 3 : HISTORIQUE (RÉEL : journal local des actions) ═══ ?>
<div id="hts-tab-history" style="display:<?php echo 'history' === $hts_active_tab ? 'block' : 'none'; ?>;margin-top:18px">
	<?php if ( empty( $hts_history ) ) : ?>
		<?php
		HTSFree_DS::out( HTSFree_DS::card(
			HTSFree_DS::empty_state(
				__( 'No action recorded yet', 'hack-the-seo' ),
				__( 'Changes made on this site through Hack The SEO (robots rules, redirects, sitemap, llms.txt, settings) will appear here.', 'hack-the-seo' )
			)
		) );
		?>
	<?php else : ?>
	<div class="hts-ds-card">
		<div class="hts-ds-card__body">
			<div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3);margin-bottom:4px"><?php esc_html_e( 'What happened on this site', 'hack-the-seo' ); ?></div>
			<div style="font-size:12px;color:var(--hts-text-3);line-height:1.5;margin-bottom:10px"><?php esc_html_e( 'The local journal of actions done through Hack The SEO. Stored on your server only.', 'hack-the-seo' ); ?></div>
			<?php foreach ( $hts_history as $hts_hi => $hts_h ) : ?>
				<?php
				$hts_ht   = (string) ( $hts_h['type'] ?? 'info' );
				$hts_dotv = 'ok';
				if ( 'error' === $hts_ht ) {
					$hts_dotv = 'fail';
				} elseif ( 'warn' === $hts_ht || 'warning' === $hts_ht ) {
					$hts_dotv = 'warn';
				}
				$hts_hts = strtotime( (string) ( $hts_h['time'] ?? '' ) );
				?>
			<div style="display:flex;align-items:flex-start;gap:10px;padding:10px 0;<?php echo $hts_hi > 0 ? 'border-top:1px solid var(--hts-border-sub);' : ''; ?>">
				<span style="margin-top:5px"><?php HTSFree_DS::out( HTSFree_DS::dot( $hts_dotv, 8 ) ); ?></span>
				<div style="flex:1;min-width:0">
					<div style="font-size:12.5px;font-weight:600;color:var(--hts-text);line-height:1.45"><?php echo esc_html( htsfree_no_emdash( (string) ( $hts_h['message'] ?? '' ) ) ); ?></div>
					<div style="font-size:11px;color:var(--hts-text-3);margin-top:2px">
						<?php echo esc_html( (string) ( $hts_h['source'] ?? '' ) ); ?>
						<?php if ( $hts_hts ) : ?>
							·
							<?php
							printf(
								/* translators: %s: human-readable time since the log entry. */
								esc_html__( '%s ago', 'hack-the-seo' ),
								esc_html( human_time_diff( $hts_hts, current_time( 'timestamp' ) ) )
							);
							?>
						<?php endif; ?>
					</div>
				</div>
			</div>
			<?php endforeach; ?>
		</div>
	</div>
	<?php endif; ?>

	<?php
	// ── BANDEAU PRO : rollback en un clic (Guideline 5, honnête). ──
	// Le journal ci-dessus reste lisible gratuitement, en lecture seule.
	// La restauration « revenir à l'état d'avant une action » n'existe PAS
	// dans le code du gratuit : aucune fonction n'est verrouillée, donc
	// aucun faux bouton « rollback » désactivé sur les lignes du journal.
	// Simple bandeau descriptif + CTA vers l'offre, même patron visuel que
	// les items Pro discrets du dashboard (cadenas + badge ULTRA : palier Ultra).
	?>
	<div class="hts-ds-card" style="margin-top:14px">
		<div class="hts-ds-card__body" style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
			<div style="width:28px;height:28px;border-radius:8px;background:var(--hts-geo-soft);display:flex;align-items:center;justify-content:center;flex-shrink:0">
				<?php HTSFree_DS::out( htsfree_lock_svg( 13, 'var(--hts-geo)' ) ); ?>
			</div>
			<div style="flex:1;min-width:240px">
				<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
					<span style="font-size:14px;font-weight:700;color:var(--hts-text)"><?php esc_html_e( 'Restore the state before an action, in one click', 'hack-the-seo' ); ?></span>
					<?php HTSFree_DS::out( HTSFree_DS::ultra_badge( 'margin-left:0' ) ); ?>
				</div>
				<div style="font-size:12px;color:var(--hts-text-3);margin-top:3px;line-height:1.5">
					<?php esc_html_e( 'This journal is read-only in the free version. With Ultra, changes applied through Hack The SEO keep a snapshot of the previous state, and a rollback button on each entry restores it: former titles, descriptions, internal links or redirects, exactly as they were.', 'hack-the-seo' ); ?>
				</div>
			</div>
			<a href="<?php echo esc_url( $hts_upgrade_url ); ?>" style="padding:7px 16px;border-radius:10px;border:1px solid var(--hts-geo);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-geo);text-decoration:none;flex-shrink:0;white-space:nowrap"><?php esc_html_e( 'See plans', 'hack-the-seo' ); ?></a>
		</div>
	</div>
</div>

<?php // ═══ ONGLET 4 : À VENIR (teaser Pro : file de pose automatique) ═══ ?>
<div id="hts-tab-journal" style="display:<?php echo 'journal' === $hts_active_tab ? 'block' : 'none'; ?>;margin-top:18px">
	<?php
	// La file de pose du payant (drip quotidien + lots observés 21 jours)
	// n'existe qu'avec le moteur d'application SaaS : teaser flouté honnête.
	HTSFree_DS::out( HTSFree_DS::pro_wall( array(
		'title'    => __( 'Your fixes, applied on autopilot', 'hack-the-seo' ),
		'desc'     => __( 'Ultra queues your fixes and applies them at a safe pace: a daily drip of changes, each batch observed for 21 days before the next one. Nothing to schedule by hand.', 'hack-the-seo' ),
		'button'   => __( 'See plans', 'hack-the-seo' ),
		'subtitle' => __( 'Every change stays reversible.', 'hack-the-seo' ),
		'url'      => $hts_upgrade_url,
		'preview'  => true,
	) ) );
	?>
</div>

<?php
// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
// Nowdoc plutot qu'un tampon de sortie : exigence de l'annuaire
// wordpress.org, aucun tampon ne doit rester ouvert dans une portee.
// Le nowdoc n'interprete rien, donc les « $ » du code JS et les %1$s des
// traductions restent intacts. Les valeurs injectees par PHP sont posees
// en jetons dans le corps, puis remplacees par strtr(). Contenu inchange.
$hts_actions_js = <<<'HTSJS'
(function(){
	var nonceAdmin = /*__NONCE_ADMIN__*/;
	var nonceScore = /*__NONCE_SCORE__*/;
	var ajaxUrl    = /*__AJAX_URL__*/;
	var running    = false;

	/* ── Nettoie htsfree_rescan de l'URL après la reconstruction du cache ── */
	try {
		if ( window.history && window.history.replaceState && window.location.search.indexOf('htsfree_rescan') !== -1 ) {
			var clean = window.location.href.replace(/([?&])htsfree_rescan=1(&|$)/, function(m, p1, p2){ return p2 === '&' ? p1 : ''; });
			window.history.replaceState( null, '', clean );
		}
	} catch (e) {}

	/* ── Sous-nav : bascule d'onglet 100 % client (aucun rechargement) ── */
	var tabIds = [ 'pending', 'impact', 'history', 'journal' ];
	var tabBtns = document.querySelectorAll('.hts-ds-tabs__item[data-tab]');
	function showTab( id ){
		for ( var i = 0; i < tabIds.length; i++ ) {
			var pane = document.getElementById( 'hts-tab-' + tabIds[i] );
			if ( pane ) { pane.style.display = ( tabIds[i] === id ) ? 'block' : 'none'; }
		}
		for ( var j = 0; j < tabBtns.length; j++ ) {
			var on = tabBtns[j].getAttribute('data-tab') === id;
			tabBtns[j].classList.toggle( 'hts-ds-tabs__item--active', on );
		}
	}
	for ( var tb = 0; tb < tabBtns.length; tb++ ) {
		tabBtns[tb].addEventListener('click', function(){ showTab( this.getAttribute('data-tab') ); });
	}

	/* ── Accordéon des cartes d'action ── */
	window.htsActionsToggle = function( card ){
		var body = card.querySelector('.hts-actions-body');
		var chev = card.querySelector('.hts-actions-chev');
		var head = card.querySelector('.hts-actions-card-head');
		if ( ! body ) { return; }
		var open = body.style.display !== 'none';
		body.style.display = open ? 'none' : 'block';
		if ( chev ) { chev.style.transform = open ? '' : 'rotate(180deg)'; }
		if ( head ) { head.setAttribute( 'aria-expanded', open ? 'false' : 'true' ); }
	};

	/* ── Pills à facettes : filtre cartes + lignes ── */
	var pills = document.querySelectorAll('.hts-actions-filter');
	function applyFilter( facet ){
		var cards = document.querySelectorAll('.hts-actions-card');
		for ( var c = 0; c < cards.length; c++ ) {
			var facets = ( cards[c].getAttribute('data-facets') || '' ).split(',');
			var show = ( facet === 'all' ) || facets.indexOf( facet ) !== -1;
			cards[c].style.display = show ? '' : 'none';
			var lines = cards[c].querySelectorAll('.hts-actions-line');
			for ( var l = 0; l < lines.length; l++ ) {
				var lf = lines[l].getAttribute('data-facet');
				lines[l].style.display = ( facet === 'all' || lf === facet ) ? '' : 'none';
			}
		}
	}
	for ( var p = 0; p < pills.length; p++ ) {
		pills[p].addEventListener('click', function(){
			for ( var q = 0; q < pills.length; q++ ) { pills[q].classList.remove('active'); }
			this.classList.add('active');
			applyFilter( this.getAttribute('data-facet') );
		});
	}

	/* ── Moteur local « Analyze my pages » (AJAX paginé, conservé) ── */
	function setPhase( txt, pct ){
		var ph = document.getElementById('hts-audit-phase');
		var b  = document.getElementById('hts-audit-bar');
		if ( ph ) { ph.textContent = txt; }
		if ( b && typeof pct === 'number' ) { b.style.width = Math.max( 0, Math.min( 100, pct ) ) + '%'; }
	}

	function post( action, fields ){
		var fd = new FormData();
		fd.append('action', action);
		for ( var k in fields ) { fd.append( k, fields[k] ); }
		return fetch( ajaxUrl, { method:'POST', body: fd } ).then(function( r ){
			if ( ! r.ok ) { throw new Error( 'HTTP ' + r.status ); }
			return r.json();
		}).then(function( j ){
			/* Un nonce refuse renvoie le corps « -1 » avec un code 403. C'est du
			 * JSON VALIDE : r.json() resout, et sans ce test l'ecran enchainait
			 * ses messages de succes sur trois appels qui n'avaient rien fait. */
			if ( j === -1 || j === 0 || j === null ) { throw new Error( 'refuse' ); }
			if ( j && j.success === false ) { throw new Error( 'echec' ); }
			return j;
		});
	}

	/* Une phase qui echoue est MEMORISEE. « Best-effort » ne veut pas dire
	 * « annoncer que c'est fait ». */
	var htsEchec = false;

	// Phase 1 : sante technique.
	function runHealth(){
		setPhase( /*__T_HEALTH_RUN__*/, 8 );
		return post( 'htsfree_health_run_all', { nonce: nonceAdmin } )
			.then(function(){ setPhase( /*__T_HEALTH_OK__*/, 20 ); })
			.catch(function(){ htsEchec = true; });
	}

	// Phase 2 : scoring de toutes les pages (paginé par offset).
	function runScores(){
		return new Promise(function( resolve ){
			function batch( offset ){
				post( 'htsfree_global_score_bulk', { nonce: nonceScore, offset: offset, batch_size: 10 } )
					.then(function( r ){
						if ( ! r || ! r.success || ! r.data ) { htsEchec = true; resolve(); return; }
						var d    = r.data;
						var done = d.processed || 0;
						var tot  = d.total || 1;
						var pct  = 20 + Math.round( ( done / tot ) * 55 );
						setPhase(
							( /*__T_SCORING__*/ )
								.replace( '%1$s', done ).replace( '%2$s', tot ),
							pct
						);
						if ( d.done || done <= offset ) { resolve(); return; }
						setTimeout(function(){ batch( done ); }, 200 );
					})
					.catch(function(){ htsEchec = true; resolve(); });
			}
			batch( 0 );
		});
	}

	// Phase 3 : cannibalisation (best-effort : scan lourd, tolère l'échec).
	function runCannibal(){
		setPhase( /*__T_CANNIBAL_RUN__*/, 82 );
		return post( 'htsfree_cannibal_scan', { nonce: nonceAdmin } )
			.then(function(){ setPhase( /*__T_CANNIBAL_OK__*/, 96 ); })
			.catch(function(){ htsEchec = true; });
	}

	// Recharge en purgeant le cache d'affichage (htsfree_rescan=1) pour que les
	// cartes reflètent immédiatement les nouveaux scores.
	function reloadFresh(){
		try {
			var url = window.location.href.split('#')[0];
			url += ( url.indexOf('?') === -1 ? '?' : '&' ) + 'htsfree_rescan=1';
			window.location.href = url;
		} catch ( e ) {
			window.location.reload();
		}
	}

	window.htsRunAudit = function(){
		if ( running ) { return; }
		running = true;

		var btn   = document.getElementById('hts-audit-run-btn');
		var prog  = document.getElementById('hts-audit-progress');
		var title = document.getElementById('hts-audit-run-title');
		if ( btn )   { btn.disabled = true; btn.style.display = 'none'; }
		if ( prog )  { prog.style.display = 'block'; }
		if ( title ) { title.textContent = /*__T_ANALYZING__*/; }

		function htsTerminer(){
			if ( htsEchec ) {
				/* Rien n'a abouti : on le dit, on rend le bouton, et surtout on ne
				 * recharge PAS — un rechargement ferait croire a un resultat. */
				setPhase( /*__T_FAILED__*/, 0 );
				if ( btn ) { btn.disabled = false; btn.style.display = ''; }
				return;
			}
			setPhase( /*__T_DONE__*/, 100 );
			setTimeout( reloadFresh, 800 );
		}
		runHealth()
			.then( runScores )
			.then( runCannibal )
			.then( htsTerminer )
			.catch(function(){ htsEchec = true; htsTerminer(); });
	};
})();
HTSJS;

$hts_actions_js = strtr(
	$hts_actions_js,
	array(
		'/*__NONCE_ADMIN__*/'    => wp_json_encode( $htsfree_admin_nonce ),
		'/*__NONCE_SCORE__*/'    => wp_json_encode( $hts_score_nonce ),
		'/*__AJAX_URL__*/'       => wp_json_encode( $hts_ajax ),
		'/*__T_HEALTH_RUN__*/'   => wp_json_encode( __( 'Checking technical health…', 'hack-the-seo' ) ),
		'/*__T_HEALTH_OK__*/'    => wp_json_encode( __( 'Technical health checked.', 'hack-the-seo' ) ),
		'/*__T_SCORING__*/'      => wp_json_encode( /* translators: 1: number of pages scored so far, 2: total pages to score. */ __( 'Scoring pages… %1$s / %2$s', 'hack-the-seo' ) ),
		'/*__T_CANNIBAL_RUN__*/' => wp_json_encode( __( 'Detecting competing pages…', 'hack-the-seo' ) ),
		'/*__T_CANNIBAL_OK__*/'  => wp_json_encode( __( 'Competing pages detected.', 'hack-the-seo' ) ),
		'/*__T_ANALYZING__*/'    => wp_json_encode( __( 'Analyzing your pages…', 'hack-the-seo' ) ),
		'/*__T_DONE__*/'         => wp_json_encode( __( 'Analysis complete', 'hack-the-seo' ) ),
		'/*__T_FAILED__*/'       => wp_json_encode( __( 'The analysis could not run. Reload the page and try again.', 'hack-the-seo' ) ),
	)
);

htsfree_inline_js( $hts_actions_js );
?>

<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>

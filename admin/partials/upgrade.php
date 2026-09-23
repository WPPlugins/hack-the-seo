<?php
/**
 * Hack The SEO — "Go Pro" screen (SaaS sales page).
 *
 * A narrative sales page for the paid product, structured top to bottom:
 *   1. Hero: "executes vs reports" value proposition (Free = local technical
 *      base, Pro/Ultra = the growth engine) with two CTAs.
 *   2. Three narrative benefit stories: one-click execution (Ultra) and
 *      cocoons + internal linking (Pro/Ultra) each have a screenshot slot
 *      that renders a REAL capture when the file exists, otherwise a clean
 *      dashed placeholder frame. Drop the captures in assets/images/ with
 *      these exact names:
 *        - shot-actions.(png|webp|jpg)  (actions list, a fix on every line)
 *        - shot-cocoon.(png|webp|jpg)   (semantic cocoon view)
 *      The third story (native MCP server, Pro) renders a local animated
 *      SVG diagram instead of a capture: nothing to provide, no external
 *      asset, no third-party logo, DS tokens only, reduced-motion aware.
 *      Followed by a compact MCP spotlight card (badge, three sample
 *      questions, trust line, compatible clients; no CTA).
 *   3. Bridge card: the price of a tool, the work of an agency.
 *   4. Plans grid Free / Pro (99) / Ultra (249) — prices, "Launch offer"
 *      badge and struck-through regular price are FROZEN (Omnibus): they
 *      mirror the paid plugin (settings-unified.php, tab "plans" and
 *      class-hts-subscription.php gates). Ultra = 30 articles/month (frozen
 *      wording, v4.1.59). Do not touch without an explicit go.
 *   5. Trust strip (no API keys, reversible, your data) + short comparison
 *      (6 essential rows only).
 *   6. FAQ, final CTA.
 *
 * Guideline 5 (wordpress.org): the paid features are only DESCRIBED here,
 * never coded nor teased as "coming soon", and no traffic or ranking
 * results are promised anywhere on this screen. The only outbound links
 * are the public pricing page.
 *
 * Read-only screen: no AJAX, no account, no network call.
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

/*
 * Toutes les URL sortantes de cet ecran passent par HTSFree_Attribution. Le
 * helper ci-dessous porte l'emplacement ; la source, le medium, la campagne et
 * l'ecran d'origine sont poses par la classe, donc identiques partout.
 *
 * htsfree_pro_url() reste local a ce fichier (pas de fonction globale de plus)
 * et se replie sur une URL nue si la classe manque : mieux vaut un lien qui
 * marche sans mesure qu'un ecran de vente casse.
 */
if ( ! function_exists( 'htsfree_pro_url' ) ) {
	/**
	 * URL sortante de la page de vente, taguee par emplacement.
	 *
	 * @param string $emplacement Emplacement precis du lien.
	 * @return string
	 */
	function htsfree_pro_url( $emplacement ) {
		if ( ! class_exists( 'HTSFree_Attribution' ) ) {
			return 'https://hacktheseo.com/pricing/'; // v1.1.18 : slash final (une redirection de moins).
		}
		return HTSFree_Attribution::sortant( 'https://hacktheseo.com/pricing/', 'pro_page', $emplacement );
	}
}

/* -------------------------------------------------------------------------
 * Screenshot slots. A slot renders the real capture when the file exists in
 * assets/images/, otherwise a neutral dashed placeholder frame (never a
 * broken img, never a fake screenshot).
 * ---------------------------------------------------------------------- */
$hts_img_dir = defined( 'HTSFREE_PATH' ) ? HTSFREE_PATH . 'assets/images/' : '';
$hts_img_url = defined( 'HTSFREE_URL' ) ? HTSFREE_URL . 'assets/images/' : '';

/* Tier badge helper strings (all paid features exist in the paid plugin:
 * inbox one-click actions + rollback = Ultra, cocoon analysis/planning +
 * MCP + GSC = Pro, cocoon build + auto-linking + AI writing = Ultra). */
$hts_up_tier_badges = array(
	'pro'   => array( __( 'Available in Pro', 'hack-the-seo' ), 'geo' ),
	'ultra' => array( __( 'Available in Ultra', 'hack-the-seo' ), 'accent' ),
	'both'  => array( __( 'Pro and Ultra', 'hack-the-seo' ), 'info' ),
);

/* -------------------------------------------------------------------------
 * The three narrative benefit stories. Each one: a number, a tier badge,
 * a headline, one short argument, and a screenshot slot.
 * ---------------------------------------------------------------------- */
$hts_up_stories = array(
	array(
		'tier' => 'ultra',
		'img'  => 'shot-actions',
		'shot' => __( 'The actions list, with a fix on every line', 'hack-the-seo' ),
		't'    => __( 'Your SEO to-do list, finally done', 'hack-the-seo' ),
		'p'    => __( 'An audit that only reports is homework. Here, every finding comes with its fix: metas rewritten, schema repaired, redirects created, in bulk when you want. On Ultra, the Inbox turns the backlog into one-click actions, and every change is logged and reversible.', 'hack-the-seo' ),
	),
	array(
		'tier' => 'both',
		'img'  => 'shot-cocoon',
		'shot' => __( 'The semantic cocoon view', 'hack-the-seo' ),
		't'    => __( 'Build real topical authority', 'hack-the-seo' ),
		'p'    => __( 'A semantic cocoon is one pillar page, its satellite articles, and the internal links that tie them together. Pro reads your whole site and draws that map for you. Ultra goes further: it writes the missing articles and weaves the links automatically, natural anchors included.', 'hack-the-seo' ),
	),
	array(
		'tier' => 'pro',
		'svg'  => true,
		't'    => __( 'Drive your SEO from Claude or ChatGPT', 'hack-the-seo' ),
		'p'    => __( 'The free plugin lets an agent READ your SEO. Pro lets it ACT: it applies the fix, builds the cocoon, writes the article, and you can undo any of it. Connect the AI assistant you already use, then just ask: where am I losing clicks, where is my cannibalization, what is my GEO score. It answers from your real pages, your real scores and your real Search Console data, never from generic web averages.', 'hack-the-seo' ),
	),
);

/* -------------------------------------------------------------------------
 * Story 3 media: the MCP flow, rendered as a native inline SVG. 100%
 * local and vector: no external asset, no third-party logo, DS tokens
 * only, system font stacks via the DS tokens. Three sources on the left
 * flow along dashed paths into the assistant in the middle, which fills
 * the result card on the right. The dash march is CSS (.fpDashL), the
 * travelling dots and the alternating result line are SMIL; all of it
 * degrades to a static diagram under prefers-reduced-motion (see the
 * style block above). No id may collide: everything is htsUpMcp-prefixed.
 * ---------------------------------------------------------------------- */
$hts_up_mcp_svg = '<svg viewBox="0 0 920 470" role="img" aria-label="'
	. esc_attr__( 'Diagram: Hack The SEO, Search Console and your other MCP tools feed Claude, which returns results in plain language.', 'hack-the-seo' )
	. '" style="display:block;width:100%;height:auto">'

	/* Defs: dotted background pattern + the four flow paths (reused by the
	 * visible strokes and by the SMIL motion of the dots). */
	. '<defs>'
	. '<pattern id="htsUpMcpDots" width="24" height="24" patternUnits="userSpaceOnUse"><circle cx="2" cy="2" r="1.6" style="fill:var(--hts-border)"/></pattern>'
	. '<path id="htsUpMcpP1" d="M162 96 C 270 96, 320 205, 396 226" fill="none"/>'
	. '<path id="htsUpMcpP2" d="M162 235 C 250 235, 310 235, 396 235" fill="none"/>'
	. '<path id="htsUpMcpP3" d="M162 374 C 270 374, 320 265, 396 244" fill="none"/>'
	. '<path id="htsUpMcpP4" d="M578 235 C 610 235, 616 232, 634 232" fill="none"/>'
	. '</defs>'
	. '<rect width="920" height="470" style="fill:url(#htsUpMcpDots)" opacity=".55"/>'

	/* Flow strokes: three dashed source paths, one solid output path. */
	. '<use href="#htsUpMcpP1" class="fpDashL" style="stroke:var(--hts-text-3)" stroke-width="2.5" stroke-linecap="round"/>'
	. '<use href="#htsUpMcpP2" class="fpDashL" style="stroke:var(--hts-text-3)" stroke-width="2.5" stroke-linecap="round"/>'
	. '<use href="#htsUpMcpP3" class="fpDashL" style="stroke:var(--hts-text-3)" stroke-width="2.5" stroke-linecap="round"/>'
	. '<use href="#htsUpMcpP4" style="stroke:var(--hts-success)" stroke-width="2.5" stroke-linecap="round"/>'

	/* Source 1: Hack The SEO (offset shadow rect + bordered square, a sober
	 * geo pastille with a vector bolt, label below). */
	. '<rect x="61" y="51" width="100" height="100" rx="22" style="fill:var(--hts-border)"/>'
	. '<rect x="56" y="46" width="100" height="100" rx="22" style="fill:var(--hts-bg);stroke:var(--hts-border)" stroke-width="2.5"/>'
	. '<circle cx="106" cy="96" r="27" style="fill:var(--hts-geo-soft);stroke:var(--hts-geo-border)" stroke-width="2"/>'
	. '<path d="M111 81 L97 100 L105 100 L101 111 L115 92 L107 92 Z" style="fill:var(--hts-geo)"/>'
	. '<text x="106" y="168" text-anchor="middle" style="font-family:var(--hts-font);fill:var(--hts-text-2)" font-size="13" font-weight="600">' . esc_html__( 'Hack The SEO', 'hack-the-seo' ) . '</text>'

	/* Source 2: Search Console (neutral vector magnifier, no brand logo). */
	. '<rect x="61" y="190" width="100" height="100" rx="22" style="fill:var(--hts-border)"/>'
	. '<rect x="56" y="185" width="100" height="100" rx="22" style="fill:var(--hts-bg);stroke:var(--hts-border)" stroke-width="2.5"/>'
	. '<circle cx="106" cy="235" r="27" style="fill:var(--hts-accent-bg)"/>'
	. '<circle cx="102" cy="231" r="9" fill="none" style="stroke:var(--hts-accent)" stroke-width="2.5"/>'
	. '<line x1="108.5" y1="237.5" x2="116" y2="245" style="stroke:var(--hts-accent)" stroke-width="2.5" stroke-linecap="round"/>'
	. '<text x="106" y="307" text-anchor="middle" style="font-family:var(--hts-font);fill:var(--hts-text-2)" font-size="13" font-weight="600">' . esc_html__( 'Search Console', 'hack-the-seo' ) . '</text>'

	/* Source 3: the rest of the MCP toolbox (neutral four-tile icon). */
	. '<rect x="61" y="329" width="100" height="100" rx="22" style="fill:var(--hts-border)"/>'
	. '<rect x="56" y="324" width="100" height="100" rx="22" style="fill:var(--hts-bg);stroke:var(--hts-border)" stroke-width="2.5"/>'
	. '<circle cx="106" cy="374" r="27" style="fill:var(--hts-faint);opacity:.35"/>'
	. '<g style="fill:var(--hts-text-2)"><rect x="95" y="363" width="9" height="9" rx="2"/><rect x="108" y="363" width="9" height="9" rx="2"/><rect x="95" y="376" width="9" height="9" rx="2"/><rect x="108" y="376" width="9" height="9" rx="2"/></g>'
	. '<text x="106" y="446" text-anchor="middle" style="font-family:var(--hts-font);fill:var(--hts-text-2)" font-size="13" font-weight="600">' . esc_html__( 'Your other MCP tools', 'hack-the-seo' ) . '</text>'

	/* Center: the assistant block, pulsing halo behind, generic eight-ray
	 * spark (pure geometry, not a logo). Dark fill inverts cleanly in dark
	 * mode because it uses the text/bg token pair. */
	. '<circle class="fpPulse" cx="486" cy="235" r="70" style="fill:var(--hts-geo)" opacity=".1">'
	. '<animate attributeName="r" values="66;80;66" dur="3.2s" repeatCount="indefinite"/>'
	. '<animate attributeName="opacity" values=".12;.04;.12" dur="3.2s" repeatCount="indefinite"/>'
	. '</circle>'
	. '<rect x="400" y="196" width="172" height="78" rx="20" style="fill:var(--hts-text)"/>'
	. '<g style="stroke:var(--hts-bg)" stroke-width="2.5" stroke-linecap="round">'
	. '<line x1="446" y1="224" x2="446" y2="246"/><line x1="435" y1="235" x2="457" y2="235"/>'
	. '<line x1="438.2" y1="227.2" x2="453.8" y2="242.8"/><line x1="453.8" y1="227.2" x2="438.2" y2="242.8"/>'
	. '</g>'
	. '<text x="504" y="235" text-anchor="middle" dominant-baseline="central" style="font-family:var(--hts-font);fill:var(--hts-bg)" font-size="19" font-weight="700">' . esc_html__( 'Claude', 'hack-the-seo' ) . '</text>'

	/* Result card: title, green check, alternating result line (three
	 * values, SMIL crossfade), subline, rule, bottom trust mention. */
	. '<rect x="645" y="145" width="252" height="185" rx="18" style="fill:var(--hts-border)"/>'
	. '<rect x="640" y="140" width="252" height="185" rx="18" style="fill:var(--hts-bg);stroke:var(--hts-border)" stroke-width="2"/>'
	. '<circle cx="666" cy="172" r="11" style="fill:var(--hts-success)"/>'
	. '<path d="M661 172 l3.5 3.5 l7 -7" fill="none" stroke="#fff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>'
	. '<text x="686" y="172" dominant-baseline="central" style="font-family:var(--hts-mono);fill:var(--hts-text-3);letter-spacing:.14em" font-size="11.5" font-weight="700">' . esc_html__( 'RESULT', 'hack-the-seo' ) . '</text>'
	. '<text class="fpAlt1" x="664" y="218" opacity="0" style="font-family:var(--hts-font);fill:var(--hts-text)" font-size="15" font-weight="800">' . esc_html__( 'Full site audit', 'hack-the-seo' )
	. '<animate attributeName="opacity" values="0;1;1;0;0" keyTimes="0;0.04;0.3;0.36;1" dur="7.2s" begin="0s" repeatCount="indefinite"/></text>'
	. '<text class="fpAlt2" x="664" y="218" opacity="0" style="font-family:var(--hts-font);fill:var(--hts-text)" font-size="15" font-weight="800">' . esc_html__( 'GEO score computed', 'hack-the-seo' )
	. '<animate attributeName="opacity" values="0;1;1;0;0" keyTimes="0;0.04;0.3;0.36;1" dur="7.2s" begin="2.4s" repeatCount="indefinite"/></text>'
	. '<text class="fpAlt3" x="664" y="218" opacity="0" style="font-family:var(--hts-font);fill:var(--hts-text)" font-size="15" font-weight="800">' . esc_html__( '404s handled in one click', 'hack-the-seo' )
	. '<animate attributeName="opacity" values="0;1;1;0;0" keyTimes="0;0.04;0.3;0.36;1" dur="7.2s" begin="4.8s" repeatCount="indefinite"/></text>'
	. '<text x="664" y="243" style="font-family:var(--hts-font);fill:var(--hts-text-2)" font-size="12.5">' . esc_html__( 'in plain language', 'hack-the-seo' ) . '</text>'
	. '<line x1="664" y1="268" x2="868" y2="268" style="stroke:var(--hts-border)" stroke-width="1.5"/>'
	. '<text x="664" y="296" style="font-family:var(--hts-mono);fill:var(--hts-text-3)" font-size="11.5">' . esc_html__( 'read-only, reversible', 'hack-the-seo' ) . '</text>'

	/* Travelling dots on the flow paths. Negative begins avoid the dot
	 * flashing at the origin before its stagger starts. */
	. '<circle class="fpDot" r="5.5" style="fill:var(--hts-geo)"><animateMotion dur="3s" begin="0s" repeatCount="indefinite"><mpath href="#htsUpMcpP1"/></animateMotion></circle>'
	. '<circle class="fpDot" r="5.5" style="fill:var(--hts-accent)"><animateMotion dur="3s" begin="-1s" repeatCount="indefinite"><mpath href="#htsUpMcpP2"/></animateMotion></circle>'
	. '<circle class="fpDot" r="5.5" style="fill:var(--hts-info)"><animateMotion dur="3s" begin="-2s" repeatCount="indefinite"><mpath href="#htsUpMcpP3"/></animateMotion></circle>'
	. '<circle class="fpDot" r="5.5" style="fill:var(--hts-success)"><animateMotion dur="2.4s" begin="0s" repeatCount="indefinite"><mpath href="#htsUpMcpP4"/></animateMotion></circle>'
	. '</svg>';

/* -------------------------------------------------------------------------
 * Short comparison: the six rows that actually decide the purchase. The
 * full matrix lives on hacktheseo.com/pricing. 'yes' renders a check,
 * 'no' renders a dash, any other string renders as text.
 * ---------------------------------------------------------------------- */
$hts_up_compare = array(
	array( __( 'Technical SEO: meta, schema, sitemap, redirects, 404', 'hack-the-seo' ), 'yes', 'yes', 'yes' ),
	array( __( 'SEO and GEO scores on every page', 'hack-the-seo' ), 'yes', 'yes', 'yes' ),
	array( __( 'Semantic cocoons (analysis and planning)', 'hack-the-seo' ), 'no', 'yes', 'yes' ),
	array( __( 'MCP server: drive your SEO from an AI', 'hack-the-seo' ), __( 'Read-only', 'hack-the-seo' ), __( 'Full', 'hack-the-seo' ), __( 'Full', 'hack-the-seo' ) ),
	array( __( 'Articles per month', 'hack-the-seo' ), 'no', __( '10, via the SaaS', 'hack-the-seo' ), __( '30, automatic with images', 'hack-the-seo' ) ),
	array( __( 'Automatic AI internal linking', 'hack-the-seo' ), 'no', 'no', 'yes' ),
);

/* Trust strip: three short reassurances under the plans. */
$hts_up_trust = array(
	array(
		'icon' => 'key',
		't'    => __( 'No API keys to manage', 'hack-the-seo' ),
		'p'    => __( 'AI models, hosting and updates are included in your plan. You install, you connect, it runs.', 'hack-the-seo' ),
	),
	array(
		'icon' => 'shield',
		't'    => __( 'Reversible by design', 'hack-the-seo' ),
		'p'    => __( 'Automated changes are logged in an audit trail and can be reverted. The AI never touches your site outside the limits you set.', 'hack-the-seo' ),
	),
	array(
		'icon' => 'server',
		't'    => __( 'Your site, your data', 'hack-the-seo' ),
		'p'    => __( 'Everything is applied on your own WordPress. If you cancel, the articles, links and settings already in place stay yours.', 'hack-the-seo' ),
	),
);

/* Table cell renderers (icons are DS-built and safe). */
$hts_up_cell_yes = '<span style="display:inline-flex">' . HTSFree_DS::icon( 'check', 15, 'var(--hts-success)', '2.4' ) . '</span><span class="screen-reader-text">' . esc_html__( 'Included', 'hack-the-seo' ) . '</span>';
$hts_up_cell_no  = '<span style="color:var(--hts-text-3)" aria-hidden="true">-</span><span class="screen-reader-text">' . esc_html__( 'Not included', 'hack-the-seo' ) . '</span>';

/* =========================================================================
 * Render.
 * ====================================================================== */
HTSFree_DS::out( HTSFree_DS::page_open( true ) );
?>
<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
// Nowdoc plutot qu'un tampon de sortie : l'annuaire wordpress.org exige que
// tout tampon ouvert soit referme dans la MEME portee de fonction.
$hts_up_css = <<<'HTSCSS'
.hts-up-grid3{display:grid;grid-template-columns:repeat(3,1fr);gap:20px}
@media (max-width:1100px){.hts-up-grid3{grid-template-columns:repeat(2,1fr)}}
@media (max-width:720px){.hts-up-grid3{grid-template-columns:1fr}}
.hts-up-summary::-webkit-details-marker{display:none}
.hts-up-story{display:flex;align-items:center;gap:32px;flex-wrap:wrap}
.hts-up-slot{border:2px dashed var(--hts-border);border-radius:var(--hts-radius);background:var(--hts-faint);min-height:230px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;padding:24px;text-align:center}
/* MCP flow diagram (story 3): dash march is CSS, dots and the result
 * crossfade are SMIL. Reduced motion: dashes stop, moving dots and the
 * pulsing halo are hidden, the first result value is shown statically. */
.fpDashL{stroke-dasharray:6 7;animation:htsUpDash 1.15s linear infinite}
@keyframes htsUpDash{to{stroke-dashoffset:-13}}
@media (prefers-reduced-motion:reduce){
.fpDashL,.fpDot{animation:none}
.fpDot,.fpPulse{visibility:hidden}
.fpAlt2,.fpAlt3{visibility:hidden}
.fpAlt1{opacity:1!important}
}
HTSCSS;

htsfree_inline_css( $hts_up_css );
?>
<?php

/* --- 1. Hero: "executes vs reports" + two CTAs --- */
$hts_hero_cta = '<div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;margin-top:20px">'
	. '<a href="#hts-plans" style="display:inline-block;padding:12px 26px;border-radius:10px;background:var(--hts-geo);color:#fff;font-size:14px;font-weight:700;text-decoration:none">' . esc_html__( 'See plans', 'hack-the-seo' ) . '</a>'
	. '<a href="' . esc_url( htsfree_pro_url( 'hero' ) ) . '" target="_blank" rel="noopener" style="display:inline-block;padding:12px 26px;border-radius:10px;border:1px solid rgba(255,255,255,.35);color:#fff;font-size:14px;font-weight:600;text-decoration:none">' . esc_html__( 'Visit hacktheseo.com', 'hack-the-seo' ) . '</a>'
	. '</div>';

HTSFree_DS::out( HTSFree_DS::hero(
	__( 'The SEO plugin that executes', 'hack-the-seo' ),
	__( 'Most SEO plugins hand you a report and wish you luck. The free plugin covers your technical base, 100% locally: meta, schema, sitemaps, redirects, scores, llms.txt and AI visibility. Pro and Ultra add the part that does the work: cocoons planned, articles written, links woven, fixes applied in one click.', 'hack-the-seo' ),
	$hts_hero_cta
) );

/* --- 2. Three narrative benefit stories with screenshot slots --- */
?>
<div style="text-align:center;margin:40px 0 24px">
	<h2 style="font-size:24px;font-weight:800;color:var(--hts-text);margin:0 0 8px"><?php esc_html_e( 'Stop reporting. Start executing.', 'hack-the-seo' ); ?></h2>
	<p style="font-size:14px;color:var(--hts-text-2);margin:0"><?php esc_html_e( 'Three things change the day you upgrade. No dashboards to babysit, no homework: you approve, it executes.', 'hack-the-seo' ); ?></p>
</div>
<?php
foreach ( $hts_up_stories as $hts_i => $hts_s ) {
	$hts_badge   = $hts_up_tier_badges[ $hts_s['tier'] ];
	$hts_is_svg = ! empty( $hts_s['svg'] );

	/* La capture est nommée SANS extension : on accepte plusieurs formats.
	 * Exiger « .png » en dur laissait un cadre vide sans le moindre message
	 * dès qu'un WebP était déposé (constaté en QA) : le WebP est plus léger,
	 * il est supporté par WordPress depuis la 5.8 et par tous les navigateurs
	 * qui ouvrent l'admin. Le premier format trouvé gagne. */
	$hts_file = '';
	if ( ! $hts_is_svg && $hts_img_dir && ! empty( $hts_s['img'] ) ) {
		foreach ( array( 'png', 'webp', 'jpg', 'jpeg' ) as $hts_ext ) {
			if ( file_exists( $hts_img_dir . $hts_s['img'] . '.' . $hts_ext ) ) {
				$hts_file = $hts_s['img'] . '.' . $hts_ext;
				break;
			}
		}
	}
	$hts_has_img = ( '' !== $hts_file );
	$hts_left    = ( 0 === $hts_i % 2 );

	$hts_txt  = '<div style="flex:1;min-width:280px">';
	$hts_txt .= '<div style="display:flex;align-items:center;gap:12px;margin-bottom:10px">'
		. '<span aria-hidden="true" style="font-size:34px;font-weight:800;line-height:1;color:var(--hts-geo);opacity:.22">0' . intval( $hts_i + 1 ) . '</span>'
		. HTSFree_DS::badge( $hts_badge[0], $hts_badge[1] )
		. '</div>';
	$hts_txt .= '<h3 style="margin:0 0 10px;font-size:20px;font-weight:800;color:var(--hts-text)">' . esc_html( $hts_s['t'] ) . '</h3>';
	$hts_txt .= '<p style="margin:0;font-size:13.5px;line-height:1.7;color:var(--hts-text-2);max-width:460px">' . esc_html( $hts_s['p'] ) . '</p>';
	$hts_txt .= '</div>';

	/* Media slot. Story 3 renders the native MCP flow diagram (no capture
	 * to provide). The other stories: real capture when present, clean
	 * placeholder frame otherwise. Eric: drop the file named in
	 * $hts_s['img'] into assets/images/ and the placeholder is replaced
	 * automatically. */
	$hts_media = '<div style="flex:1.15;min-width:300px">';
	if ( $hts_is_svg ) {
		$hts_media .= '<div style="border:1px solid var(--hts-border);border-radius:var(--hts-radius);background:var(--hts-surface);box-shadow:var(--hts-shadow-md);overflow:hidden">' . $hts_up_mcp_svg . '</div>';
	} elseif ( $hts_has_img ) {
		$hts_media .= '<img src="' . esc_url( $hts_img_url . $hts_file ) . '" alt="' . esc_attr( $hts_s['shot'] ) . '" style="width:100%;height:auto;border-radius:var(--hts-radius);border:1px solid var(--hts-border);box-shadow:var(--hts-shadow-md);display:block">';
	} else {
		$hts_media .= '<div class="hts-up-slot">'
			. HTSFree_DS::icon( 'eye', 22, 'var(--hts-text-3)' )
			. '<span style="font-size:13px;font-weight:700;color:var(--hts-text-2)">' . esc_html__( 'App preview', 'hack-the-seo' ) . '</span>'
			. '<span style="font-size:12px;color:var(--hts-text-3)">' . esc_html( $hts_s['shot'] ) . '</span>'
			. '</div>';
	}
	$hts_media .= '</div>';

	$hts_inner = '<div class="hts-up-story">'
		. ( $hts_left ? $hts_txt . $hts_media : $hts_media . $hts_txt )
		. '</div>';

	HTSFree_DS::out( HTSFree_DS::card( $hts_inner, '', 'padding:30px 32px;margin-bottom:16px' ) );
}

/* --- 2b. MCP spotlight: the differentiator at a glance. One compact card,
 *         no CTA (the plans grid keeps the only commercial CTA). --- */
$hts_mcp_questions = array(
	__( 'Where am I losing clicks?', 'hack-the-seo' ),
	__( 'Where is my cannibalization?', 'hack-the-seo' ),
	__( 'What is my GEO score?', 'hack-the-seo' ),
);

$hts_mcp  = '<div style="display:flex;justify-content:center;margin-bottom:12px">'
	. HTSFree_DS::badge( __( 'Exclusive', 'hack-the-seo' ), 'accent' )
	. '</div>';
$hts_mcp .= '<h2 style="font-size:22px;font-weight:800;color:var(--hts-text);margin:0 0 10px;text-align:center">'
	. esc_html__( 'The only SEO plugin whose agent sees which AI robots came through', 'hack-the-seo' )
	. '</h2>';
$hts_mcp .= '<p style="font-size:14px;line-height:1.7;color:var(--hts-text-2);margin:0 auto 20px;max-width:560px;text-align:center">'
	. esc_html__( 'MCP is the standard that lets an AI assistant talk to your site. Yoast and Rank Math have one too, but none of them shows your agent which AI robots came, on which pages, nor which of your pages they have never read.', 'hack-the-seo' )
	. '</p>';

/* The three questions, rendered as speech-bubble chips: this is what makes
 * the feature tangible. flex-wrap keeps the row responsive without a media
 * query. */
$hts_mcp .= '<div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-bottom:20px">';
foreach ( $hts_mcp_questions as $hts_q ) {
	$hts_mcp .= '<span style="display:inline-flex;align-items:center;gap:8px;padding:10px 16px;border-radius:999px;background:var(--hts-faint);border:1px solid var(--hts-border);font-size:13px;font-weight:600;color:var(--hts-text)">'
		. HTSFree_DS::icon( 'message', 14, 'var(--hts-geo)' )
		. esc_html( $hts_q )
		. '</span>';
}
$hts_mcp .= '</div>';

$hts_mcp .= '<div style="display:flex;flex-direction:column;gap:8px;align-items:center;text-align:center">';
$hts_mcp .= '<span style="display:inline-flex;align-items:flex-start;gap:8px;font-size:12.5px;line-height:1.6;color:var(--hts-text-2)">'
	. HTSFree_DS::icon( 'shield', 14, 'var(--hts-success)' )
	. esc_html__( 'Read-only by default. You enable each capability yourself, and every call is logged.', 'hack-the-seo' )
	. '</span>';
$hts_mcp .= '<span style="display:inline-flex;align-items:flex-start;gap:8px;font-size:12.5px;line-height:1.6;color:var(--hts-text-2)">'
	. HTSFree_DS::icon( 'bot', 14, 'var(--hts-geo)' )
	. esc_html__( 'Works with Claude, Claude Desktop, Cowork and Cursor.', 'hack-the-seo' )
	. '</span>';
$hts_mcp .= '</div>';

HTSFree_DS::out( HTSFree_DS::card( $hts_mcp, '', 'padding:32px;margin:12px 0 8px' ) );

/* --- 3. Plans (FROZEN block: prices mirror the paid plugin, tab "plans";
 *        "Launch offer" + struck regular price are Omnibus-compliant)
 *
 * L'argumentaire « prix d'un outil / travail d'une agence » vivait avant dans
 * une carte séparée, terminée par un bouton « Voir les plans » qui pointait sur
 * la section située juste en dessous. Un bouton qui ne fait rien : la carte est
 * fusionnée dans cet en-tête, un bloc de moins et plus de faux CTA. Le bouton
 * du hero reste le seul raccourci vers les plans. --- */
?>
<div id="hts-plans" style="text-align:center;margin:44px 0 24px">
	<h2 style="font-size:24px;font-weight:800;color:var(--hts-text);margin:0 0 8px"><?php esc_html_e( 'Choose your plan', 'hack-the-seo' ); ?></h2>
	<p style="font-size:14px;line-height:1.7;color:var(--hts-text-2);margin:0 auto 16px;max-width:600px"><?php esc_html_e( 'Agencies bill this production work at €1,500 a month or more. Ultra runs it for €249 a month: planning, writing, linking and fixing, with no API keys to buy and no per-word billing. Everything is included in the subscription.', 'hack-the-seo' ); ?></p>
	<span style="display:inline-flex;align-items:center;gap:6px;padding:6px 16px;border-radius:8px;background:var(--hts-success-bg);color:var(--hts-success);font-size:13px;font-weight:600">
		<?php HTSFree_DS::out( HTSFree_DS::icon( 'check', 14, 'var(--hts-success)' ) ); ?> <?php esc_html_e( 'Your plan: Free', 'hack-the-seo' ); ?>
	</span>
</div>

<div class="hts-up-grid3" style="margin-bottom:12px">

	<!-- FREE (current) -->
	<div class="hts-ds-card" style="padding:28px 24px;display:flex;flex-direction:column;border:2px solid var(--hts-success)">
		<div style="font-size:18px;font-weight:800;color:var(--hts-text);margin-bottom:4px"><?php esc_html_e( 'Free', 'hack-the-seo' ); ?></div>
		<div style="font-size:28px;font-weight:800;color:var(--hts-text)">&euro;0<span style="font-size:13px;font-weight:400;color:var(--hts-text-3)"><?php esc_html_e( '/month', 'hack-the-seo' ); ?></span></div>
		<div style="font-size:12px;color:var(--hts-text-3);margin:8px 0 20px"><?php esc_html_e( 'The full SEO check-up, free forever.', 'hack-the-seo' ); ?></div>
		<ul style="list-style:none;padding:0;margin:0 0 24px;flex:1">
			<?php foreach ( array(
				__( 'Complete technical SEO (12 modules)', 'hack-the-seo' ),
				__( 'SEO score on every page', 'hack-the-seo' ),
				__( 'Keyword cannibalization detection', 'hack-the-seo' ),
				__( 'AI crawler analytics', 'hack-the-seo' ),
				__( 'Redirects and 404 log', 'hack-the-seo' ),
				__( 'Import from another SEO plugin', 'hack-the-seo' ),
			) as $hts_f ) : ?>
			<li style="display:flex;align-items:flex-start;gap:8px;padding:5px 0;font-size:12px;color:var(--hts-text-2)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'check', 13, 'var(--hts-success)' ) ); ?> <?php echo esc_html( $hts_f ); ?>
			</li>
			<?php endforeach; ?>
		</ul>
		<div style="text-align:center;padding:10px;border-radius:10px;background:var(--hts-success-bg);color:var(--hts-success);font-size:13px;font-weight:700"><?php esc_html_e( 'Current plan', 'hack-the-seo' ); ?></div>
	</div>

	<!-- PRO -->
	<div class="hts-ds-card" style="padding:28px 24px;display:flex;flex-direction:column">
		<div style="font-size:18px;font-weight:800;color:var(--hts-text);margin-bottom:4px"><?php esc_html_e( 'Pro', 'hack-the-seo' ); ?></div>
		<div style="display:inline-flex;align-self:flex-start;padding:2px 9px;border-radius:6px;background:var(--hts-geo-soft);color:var(--hts-geo);font-size:10px;font-weight:700;letter-spacing:.04em;margin-bottom:6px"><?php esc_html_e( 'Launch offer', 'hack-the-seo' ); ?></div>
		<div style="font-size:28px;font-weight:800;color:var(--hts-geo)">&euro;99<span style="font-size:13px;font-weight:400;color:var(--hts-text-3)"><?php esc_html_e( '/month', 'hack-the-seo' ); ?></span></div>
		<div style="font-size:12px;font-weight:600;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Regular price', 'hack-the-seo' ); ?> <span style="text-decoration:line-through">&euro;199<?php esc_html_e( '/month', 'hack-the-seo' ); ?></span></div>
		<div style="font-size:12px;color:var(--hts-text-3);margin:8px 0 20px"><?php esc_html_e( 'Analyze, plan, and ask anything.', 'hack-the-seo' ); ?></div>
		<ul style="list-style:none;padding:0;margin:0 0 24px;flex:1">
			<li style="display:flex;align-items:flex-start;gap:8px;padding:5px 0;font-size:12px;color:var(--hts-geo);font-weight:600"><?php HTSFree_DS::out( HTSFree_DS::icon( 'chevron-right', 13, 'var(--hts-geo)' ) ); ?> <?php esc_html_e( 'Everything in Free, plus', 'hack-the-seo' ); ?></li>
			<?php foreach ( array(
				__( 'MCP server (Claude, ChatGPT, Cursor)', 'hack-the-seo' ),
				__( 'Automated reports (linking, content, performance, audit)', 'hack-the-seo' ),
				__( 'Semantic cocoons (AI analysis and planning)', 'hack-the-seo' ),
				__( 'Google Search Console and GA4 reports', 'hack-the-seo' ),
				__( '10 articles per month via the SaaS', 'hack-the-seo' ),
			) as $hts_f ) : ?>
			<li style="display:flex;align-items:flex-start;gap:8px;padding:5px 0;font-size:12px;color:var(--hts-text-2)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'check', 13, 'var(--hts-success)' ) ); ?> <?php echo esc_html( $hts_f ); ?>
			</li>
			<?php endforeach; ?>
		</ul>
		<a href="<?php echo esc_url( htsfree_pro_url( 'plan_pro' ) ); ?>" target="_blank" rel="noopener" style="display:block;text-align:center;padding:12px;border-radius:10px;background:var(--hts-geo);color:#fff;font-size:14px;font-weight:700;text-decoration:none"><?php esc_html_e( 'Subscribe: €99/month', 'hack-the-seo' ); ?></a>
	</div>

	<!-- ULTRA -->
	<div class="hts-ds-card" style="padding:28px 24px;display:flex;flex-direction:column;border:2px solid #8b5cf6;position:relative">
		<div style="position:absolute;top:-10px;right:16px;padding:3px 12px;border-radius:6px;background:linear-gradient(135deg,#8b5cf6,#6366f1);color:#fff;font-size:10px;font-weight:700;letter-spacing:.04em"><?php esc_html_e( 'RECOMMENDED', 'hack-the-seo' ); ?></div>
		<div style="font-size:18px;font-weight:800;color:var(--hts-text);margin-bottom:4px"><?php esc_html_e( 'Ultra', 'hack-the-seo' ); ?></div>
		<div style="display:inline-flex;align-self:flex-start;padding:2px 9px;border-radius:6px;background:rgba(139,92,246,.12);color:#8b5cf6;font-size:10px;font-weight:700;letter-spacing:.04em;margin-bottom:6px"><?php esc_html_e( 'Launch offer', 'hack-the-seo' ); ?></div>
		<div style="font-size:28px;font-weight:800;color:#8b5cf6">&euro;249<span style="font-size:13px;font-weight:400;color:var(--hts-text-3)"><?php esc_html_e( '/month', 'hack-the-seo' ); ?></span></div>
		<div style="font-size:12px;font-weight:600;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Regular price', 'hack-the-seo' ); ?> <span style="text-decoration:line-through">&euro;499<?php esc_html_e( '/month', 'hack-the-seo' ); ?></span></div>
		<div style="font-size:12px;color:var(--hts-text-3);margin:8px 0 20px"><?php esc_html_e( 'Everything automated. You steer, the AI executes.', 'hack-the-seo' ); ?></div>
		<ul style="list-style:none;padding:0;margin:0 0 24px;flex:1">
			<li style="display:flex;align-items:flex-start;gap:8px;padding:5px 0;font-size:12px;color:#8b5cf6;font-weight:600"><?php HTSFree_DS::out( HTSFree_DS::icon( 'chevron-right', 13, '#8b5cf6' ) ); ?> <?php esc_html_e( 'Everything in Pro, plus', 'hack-the-seo' ); ?></li>
			<?php foreach ( array(
				__( '30 articles per month, written automatically with images', 'hack-the-seo' ),
				__( 'Automatic AI internal linking', 'hack-the-seo' ),
				__( 'Cannibalization merge and redirect', 'hack-the-seo' ),
				__( 'Inbox: one-click SEO actions', 'hack-the-seo' ),
				__( 'Agent mode: the AI executes for you', 'hack-the-seo' ),
				__( 'One-click rollback and audit trail', 'hack-the-seo' ),
				__( 'PDF reports with your logo', 'hack-the-seo' ),
				__( 'Automatic scheduled publishing', 'hack-the-seo' ),
				__( 'Optional agents (translation, e-commerce, local)', 'hack-the-seo' ),
			) as $hts_f ) : ?>
			<li style="display:flex;align-items:flex-start;gap:8px;padding:5px 0;font-size:12px;color:var(--hts-text-2)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'check', 13, '#8b5cf6' ) ); ?> <?php echo esc_html( $hts_f ); ?>
			</li>
			<?php endforeach; ?>
		</ul>
		<a href="<?php echo esc_url( htsfree_pro_url( 'plan_ultra' ) ); ?>" target="_blank" rel="noopener" style="display:block;text-align:center;padding:12px;border-radius:10px;background:linear-gradient(135deg,#6366f1,#8b5cf6);color:#fff;font-size:14px;font-weight:700;text-decoration:none;box-shadow:0 4px 14px rgba(99,102,241,.3)"><?php esc_html_e( 'Subscribe: €249/month', 'hack-the-seo' ); ?></a>
	</div>

</div>

<p style="text-align:center;font-size:12px;color:var(--hts-text-3);margin:0 0 28px"><?php esc_html_e( 'No commitment, cancel anytime. One subscription per site.', 'hack-the-seo' ); ?></p>

<!-- 5a. Trust strip -->
<div class="hts-up-grid3" style="margin-bottom:36px">
	<?php foreach ( $hts_up_trust as $hts_b ) :
		$hts_card  = '<div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">'
			. HTSFree_DS::icon( $hts_b['icon'], 18, 'var(--hts-geo)' )
			. '<h3 style="margin:0;font-size:14px;font-weight:800;color:var(--hts-text)">' . esc_html( $hts_b['t'] ) . '</h3></div>';
		$hts_card .= '<p style="margin:0;font-size:12.5px;line-height:1.6;color:var(--hts-text-2)">' . esc_html( $hts_b['p'] ) . '</p>';
		HTSFree_DS::out( HTSFree_DS::card( $hts_card, '', 'padding:22px 20px' ) );
	endforeach; ?>
</div>

<!-- 5b. Short comparison: six essential rows only -->
<div class="hts-ds-card" style="padding:28px 24px;margin-bottom:36px">
	<h3 style="font-size:16px;font-weight:700;color:var(--hts-text);margin:0 0 4px"><?php esc_html_e( 'The essentials, side by side', 'hack-the-seo' ); ?></h3>
	<p style="font-size:12.5px;color:var(--hts-text-3);margin:0 0 16px"><?php esc_html_e( 'Everything you have today stays free. The paid plans only add on top.', 'hack-the-seo' ); ?></p>
	<div style="overflow-x:auto">
		<?php
		$hts_rows = array();
		foreach ( $hts_up_compare as $hts_row ) {
			$hts_cells = array( '<span style="font-size:12.5px;color:var(--hts-text)">' . esc_html( $hts_row[0] ) . '</span>' );
			foreach ( array( $hts_row[1], $hts_row[2], $hts_row[3] ) as $hts_val ) {
				if ( 'yes' === $hts_val ) {
					$hts_cells[] = $hts_up_cell_yes;
				} elseif ( 'no' === $hts_val ) {
					$hts_cells[] = $hts_up_cell_no;
				} else {
					$hts_cells[] = '<span style="font-size:12px;color:var(--hts-text-2)">' . esc_html( $hts_val ) . '</span>';
				}
			}
			$hts_rows[] = $hts_cells;
		}
		HTSFree_DS::out( HTSFree_DS::table(
			array(
				__( 'Feature', 'hack-the-seo' ),
				__( 'Free', 'hack-the-seo' ),
				__( 'Pro', 'hack-the-seo' ),
				__( 'Ultra', 'hack-the-seo' ),
			),
			$hts_rows,
			array( 'left', 'center', 'center', 'center' )
		) );
		?>
	</div>
	<p style="font-size:12px;margin:14px 0 0"><a href="<?php echo esc_url( htsfree_pro_url( 'compare' ) ); ?>" target="_blank" rel="noopener" style="color:var(--hts-geo);text-decoration:none;font-weight:600"><?php esc_html_e( 'See the full feature comparison on hacktheseo.com', 'hack-the-seo' ); ?></a></p>
</div>

<!-- 6. FAQ -->
<div class="hts-ds-card" style="padding:28px 24px;margin-bottom:36px">
	<h3 style="font-size:16px;font-weight:700;color:var(--hts-text);margin:0 0 16px"><?php esc_html_e( 'Frequently asked questions', 'hack-the-seo' ); ?></h3>
	<?php
	$hts_faqs = array(
		array(
			'q' => __( 'Can I change plans at any time?', 'hack-the-seo' ),
			'a' => __( 'Yes. You can upgrade or downgrade instantly, and the change takes effect immediately.', 'hack-the-seo' ),
		),
		array(
			'q' => __( 'Is my data kept when I upgrade?', 'hack-the-seo' ),
			'a' => __( 'Yes. The free and full plugins share the same data keys: your scores, settings and redirects are picked up as they are.', 'hack-the-seo' ),
		),
		array(
			'q' => __( 'How does article writing work?', 'hack-the-seo' ),
			'a' => __( 'On Pro you write from the SaaS (app.hacktheseo.com). On Ultra the plugin writes automatically, with images and internal links.', 'hack-the-seo' ),
		),
		array(
			'q' => __( 'What is AI internal linking?', 'hack-the-seo' ),
			'a' => __( 'The plugin analyzes your articles and places contextual links between them, with natural anchors, a quality score on every link, and one-click rollback. Available on the Ultra plan.', 'hack-the-seo' ),
		),
		array(
			'q' => __( 'Can I add several sites?', 'hack-the-seo' ),
			'a' => __( 'Yes. Each site has its own subscription and its own API key. Agencies: €249 plus €150 per additional site.', 'hack-the-seo' ),
		),
		array(
			'q' => __( 'Is there a commitment?', 'hack-the-seo' ),
			'a' => __( 'No, cancel anytime. Annual plans with 20% off are available on request.', 'hack-the-seo' ),
		),
	);
	foreach ( $hts_faqs as $hts_i => $hts_faq ) : ?>
	<details style="border-bottom:1px solid var(--hts-border-sub);<?php echo 0 === $hts_i ? 'border-top:1px solid var(--hts-border-sub);' : ''; ?>">
		<summary class="hts-up-summary" style="padding:14px 0;font-size:14px;font-weight:600;color:var(--hts-text);cursor:pointer;list-style:none;display:flex;justify-content:space-between;align-items:center">
			<?php echo esc_html( $hts_faq['q'] ); ?>
			<span style="font-size:18px;color:var(--hts-text-3);flex-shrink:0;margin-left:12px" aria-hidden="true">+</span>
		</summary>
		<div style="padding:0 0 14px;font-size:13px;color:var(--hts-text-2);line-height:1.6"><?php echo esc_html( $hts_faq['a'] ); ?></div>
	</details>
	<?php endforeach; ?>
</div>

<!-- 7. Final CTA -->
<div class="hts-ds-card" style="padding:40px 32px;margin-bottom:24px;text-align:center">
	<h2 style="font-size:22px;font-weight:800;color:var(--hts-text);margin:0 0 8px"><?php esc_html_e( 'Ready to move from diagnosis to execution?', 'hack-the-seo' ); ?></h2>
	<p style="font-size:14px;color:var(--hts-text-2);margin:0 0 22px;max-width:520px;margin-left:auto;margin-right:auto"><?php esc_html_e( 'Keep the free plugin as your technical base, and let Pro or Ultra build the cocoons, the links and the articles on top of it.', 'hack-the-seo' ); ?></p>
	<div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
		<a href="<?php echo esc_url( htsfree_pro_url( 'cta_pro' ) ); ?>" target="_blank" rel="noopener" style="display:inline-block;padding:12px 26px;border-radius:10px;background:var(--hts-geo);color:#fff;font-size:14px;font-weight:700;text-decoration:none"><?php esc_html_e( 'Subscribe: €99/month', 'hack-the-seo' ); ?></a>
		<a href="<?php echo esc_url( htsfree_pro_url( 'cta_ultra' ) ); ?>" target="_blank" rel="noopener" style="display:inline-block;padding:12px 26px;border-radius:10px;background:linear-gradient(135deg,#6366f1,#8b5cf6);color:#fff;font-size:14px;font-weight:700;text-decoration:none;box-shadow:0 4px 14px rgba(99,102,241,.3)"><?php esc_html_e( 'Subscribe: €249/month', 'hack-the-seo' ); ?></a>
	</div>
	<p style="font-size:12px;margin:16px 0 0"><a href="<?php echo esc_url( htsfree_pro_url( 'cta_pricing' ) ); ?>" target="_blank" rel="noopener" style="color:var(--hts-geo);text-decoration:none;font-weight:600"><?php esc_html_e( 'See full pricing details on hacktheseo.com', 'hack-the-seo' ); ?></a></p>
</div>

<?php
HTSFree_DS::out( HTSFree_DS::footer() );
HTSFree_DS::out( HTSFree_DS::page_close() );

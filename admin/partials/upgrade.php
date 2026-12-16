<?php
/**
 * Hack The SEO — "Automate my SEO" screen (sales page of the paid offers).
 *
 * 1.1.24 (Eric, 16/12/2026): rewritten around what the paid plugin is today,
 * as told on hacktheseo.com: Claude does the SEO work every morning, the
 * owner approves once a week. Top to bottom:
 *   1. Hero + two CTAs (plans, free 20-minute call).
 *   2. A native mock-up (HTML, DS tokens, translatable): the question asked
 *      to Claude on the left, "Your plan" with its approve buttons on the
 *      right. Labelled as an illustration. No image file.
 *   3. The weekly loop: look, decide, do, check.
 *   4. What Ultra does: eight cards, the recent additions included.
 *   5. You stay in control.
 *   6. Plans Free / Ultra (249) / SEO GEO Pilot (on quote). Names, prices and
 *      bullets mirror hacktheseo.com/pricing/ (read on 16/12/2026).
 *   7. Short comparison, FAQ, final CTA.
 *
 * Guideline 5 (wordpress.org): the paid features are only DESCRIBED here,
 * never coded nor teased as "coming soon", and no traffic or ranking result
 * is promised anywhere on this screen. The only outbound links are the
 * public pricing page and the call booking page.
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

$hts_up_call = class_exists( 'HTSFree_Attribution' ) ? HTSFree_Attribution::demo_url( 'pro_page' ) : '';
$hts_up_call = '' !== $hts_up_call ? $hts_up_call : htsfree_pro_url( 'call' );

/* The weekly loop. */
$hts_up_loop = array(
	array( 'search', __( 'Look', 'hack-the-seo' ), __( 'Your Search Console figures, page by page, and what AI assistants answer about your trade.', 'hack-the-seo' ) ),
	array( 'message', __( 'Decide', 'hack-the-seo' ), __( 'Claude picks the work of the week and explains it in plain words. You approve in one click.', 'hack-the-seo' ) ),
	array( 'zap', __( 'Do', 'hack-the-seo' ), __( 'The plugin applies it inside your WordPress: titles, texts, links, fixes, articles.', 'hack-the-seo' ) ),
	array( 'trending', __( 'Check', 'hack-the-seo' ), __( 'One week, then one month later, each change is compared with pages nobody touched.', 'hack-the-seo' ) ),
);

/* What Ultra does. The last five are the recent additions. */
$hts_up_feats = array(
	array( 'inbox', __( 'Your plan, approved once a week', 'hack-the-seo' ), __( 'A 90-day plan built from your own figures. Each week arrives ready: you approve, refuse or postpone each line.', 'hack-the-seo' ), false ),
	array( 'edit', __( 'Pages that sell, reworked', 'hack-the-seo' ), __( 'Google titles, texts and answers on the pages that bring you customers. Old articles are refreshed before new ones are written.', 'hack-the-seo' ), false ),
	array( 'link', __( 'Internal links that make sense', 'hack-the-seo' ), __( 'Links between pages of the same topic, with anchor text that describes the target page, in its own language.', 'hack-the-seo' ), false ),
	array( 'compass', __( 'Content groups run by Claude', 'hack-the-seo' ), __( 'Your pages are grouped by topic around a main page. Each group shows its score and whether it is rising in Google since its start.', 'hack-the-seo' ), true ),
	array( 'mail', __( 'Links and mentions', 'hack-the-seo' ), __( 'The plugin finds the pages where you should be listed and their contact. Claude drafts the request, you reread it and send it. Nothing leaves without you.', 'hack-the-seo' ), true ),
	array( 'chart', __( 'Statistics with Google Analytics', 'hack-the-seo' ), __( 'Contacts, sales and visits coming from Google and from AI assistants, page by page, on one screen.', 'hack-the-seo' ), true ),
	array( 'target', __( 'Every change measured', 'hack-the-seo' ), __( 'Titles, texts and links keep the Search Console reading of the day they changed, then are judged at 7 and 30 days.', 'hack-the-seo' ), true ),
	array( 'globe', __( 'Shops and multilingual sites', 'hack-the-seo' ), __( 'Product pages checked the way Google reads them: brand, barcode, photos. WPML, Polylang and TranslatePress are respected.', 'hack-the-seo' ), true ),
);

/* You stay in control. */
$hts_up_trust = array(
	array( 'check', __( 'Your approval, every week', 'hack-the-seo' ), __( 'Nothing important is written without your click. Read-only by default: you turn on each capability yourself.', 'hack-the-seo' ) ),
	array( 'refresh', __( 'Undo for 30 days', 'hack-the-seo' ), __( 'Every change is logged and can be reverted in one click. A "Stop everything" button pauses it all.', 'hack-the-seo' ) ),
	array( 'server', __( 'Your site, your data', 'hack-the-seo' ), __( 'Everything is applied on your own WordPress. If you cancel, the articles, links and settings in place stay yours.', 'hack-the-seo' ) ),
);

$hts_up_compare = array(
	array( __( 'Technical SEO: meta, schema, sitemap, redirects, 404', 'hack-the-seo' ), 'yes', 'yes', 'yes' ),
	array( __( 'SEO and GEO scores, AI crawler log, llms.txt', 'hack-the-seo' ), 'yes', 'yes', 'yes' ),
	array( __( 'Claude connection (MCP)', 'hack-the-seo' ), __( 'Reads', 'hack-the-seo' ), __( 'Reads and acts', 'hack-the-seo' ), __( 'Reads and acts', 'hack-the-seo' ) ),
	array( __( 'Search Console and Google Analytics connected', 'hack-the-seo' ), 'no', 'yes', 'yes' ),
	array( __( '90-day plan and weekly approval', 'hack-the-seo' ), 'no', 'yes', 'yes' ),
	array( __( 'Fixes, internal links and articles applied for you', 'hack-the-seo' ), 'no', 'yes', 'yes' ),
	array( __( 'Results measured at 7 and 30 days', 'hack-the-seo' ), 'no', 'yes', 'yes' ),
	array( __( 'Run for you by our team', 'hack-the-seo' ), 'no', 'no', 'yes' ),
);

$hts_up_cell_yes = '<span style="display:inline-flex">' . HTSFree_DS::icon( 'check', 15, 'var(--hts-success)', '2.4' ) . '</span><span class="screen-reader-text">' . esc_html__( 'Included', 'hack-the-seo' ) . '</span>';
$hts_up_cell_no  = '<span style="color:var(--hts-text-3)" aria-hidden="true">-</span><span class="screen-reader-text">' . esc_html__( 'Not included', 'hack-the-seo' ) . '</span>';


/* La semaine type : qui fait quoi, jour par jour. Les noms des jours viennent de WordPress
 * (déjà traduits), pas de nouveau texte à traduire pour eux. */
global $wp_locale;
$hts_up_week = array(
	array( 1, false, __( 'checks your figures', 'hack-the-seo' ) ),
	array( 2, false, __( 'refreshes an old article', 'hack-the-seo' ) ),
	array( 3, false, __( 'a better title in Google', 'hack-the-seo' ) ),
	array( 4, true, __( 'you approve the next week', 'hack-the-seo' ) ),
	array( 5, false, __( 'links between your pages', 'hack-the-seo' ) ),
);

/* Un simple connecteur face à Hack The SEO : ce qu'il faut, sans, avec. */
$hts_up_vs = array(
	array( __( 'Knowing what to do', 'hack-the-seo' ), __( 'You have to ask, every time', 'hack-the-seo' ), __( 'A review, then a 90-day plan, week by week', 'hack-the-seo' ) ),
	array( __( 'Your Google figures', 'hack-the-seo' ), __( 'It does not see them', 'hack-the-seo' ), __( 'Search Console, page by page', 'hack-the-seo' ) ),
	array( __( 'Your layout', 'hack-the-seo' ), __( 'Nothing protects it', 'hack-the-seo' ), __( 'Elementor, the block editor and the classic editor are respected', 'hack-the-seo' ) ),
	array( __( 'A change you do not like', 'hack-the-seo' ), __( 'Up to you to repair it', 'hack-the-seo' ), __( 'Undone in one click, for 30 days', 'hack-the-seo' ) ),
	array( __( 'Knowing if it worked', 'hack-the-seo' ), __( 'Nobody measures', 'hack-the-seo' ), __( 'Every action measured, compared with untouched pages', 'hack-the-seo' ) ),
);

HTSFree_DS::out( HTSFree_DS::page_open( true ) );

/* CSS servi par le coeur (wp_add_inline_style), nowdoc : exigences de l'annuaire wordpress.org.
 * Tout est sous .hup : palette papier / encre / jaune du site public, titres en serif système
 * (aucune police chargée de l'extérieur). Les animations sont en CSS ; le script ne fait que
 * poser .is-in quand un bloc entre à l'écran. Sans script, tout est visible. Avec
 * « réduire les animations », tout est figé. */
$hts_up_css = <<<'HTSCSS'
.hup{--ink:#17161c;--ink2:#4d4b57;--ink3:#8b8995;--paper:#f6f3ec;--line:#e3ded2;--sun:#ffc233;--blue:#2563eb;--green:#1f7a4d;--orange:#e2703a;background:var(--paper);border-radius:22px;overflow:hidden;color:var(--ink);font-size:14px;line-height:1.6;margin:8px 0 24px}
.hup *{box-sizing:border-box}
.hup p{margin:0}
.hup h1,.hup h2,.hup-serif{font-family:"Iowan Old Style","Palatino Linotype",Palatino,Georgia,serif;font-weight:700;letter-spacing:-.015em;color:inherit;padding:0}
.hup h1{font-size:42px;line-height:1.1;margin:0 0 18px}
.hup h2{font-size:34px;line-height:1.15;margin:0 0 12px;max-width:760px}
.hup h3{margin:0;color:inherit}
.hup-sec{padding:64px 56px}
.hup-sec--tight{padding-top:0}
.hup-dark{background:var(--ink);color:#fff}
.hup-lead{font-size:16px;line-height:1.6;color:var(--ink2);max-width:640px}
.hup-dark .hup-lead{color:#b8b6c3}
.hup-eyebrow{display:inline-flex;align-items:center;gap:8px;font-size:11.5px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--ink2);margin-bottom:18px}
.hup-eyebrow i{width:8px;height:8px;border-radius:50%;background:var(--sun);box-shadow:0 0 0 4px rgba(255,194,51,.3)}
.hup-btn{display:inline-flex;align-items:center;justify-content:center;padding:14px 24px;border-radius:999px;font-size:15px;font-weight:700;line-height:1.2;text-decoration:none;transition:transform .18s ease,box-shadow .18s ease}
.hup-btn:hover,.hup-btn:focus{transform:translateY(-2px);box-shadow:0 12px 22px -12px rgba(23,22,28,.55)}
.hup-btn--ink,.hup-btn--ink:hover,.hup-btn--ink:focus{background:var(--ink);color:#fff}
.hup-btn--sun,.hup-btn--sun:hover,.hup-btn--sun:focus{background:var(--sun);color:var(--ink)}
.hup-btn--line,.hup-btn--line:hover,.hup-btn--line:focus{border:1.5px solid currentColor;color:var(--ink)}
.hup-dark .hup-btn--line,.hup-dark .hup-btn--line:hover,.hup-dark .hup-btn--line:focus,.hup-plan--ultra .hup-btn--line{color:#fff}
.hup-btn--block{display:flex;width:100%}
.hup-hero{display:grid;grid-template-columns:1.1fr 1fr;gap:48px;align-items:center}
.hup-hero__txt>*{animation:hup-up .7s cubic-bezier(.2,.7,.2,1) both}
.hup-hero__txt>*:nth-child(2){animation-delay:.08s}.hup-hero__txt>*:nth-child(3){animation-delay:.16s}.hup-hero__txt>*:nth-child(4){animation-delay:.24s}.hup-hero__txt>*:nth-child(5){animation-delay:.32s}
.hup-cta{display:flex;gap:12px;flex-wrap:wrap;margin-top:26px}
.hup-price{margin-top:16px;font-size:13px;color:var(--ink3)}
.hup-stage{display:flex;flex-direction:column;animation:hup-up .9s .2s cubic-bezier(.2,.7,.2,1) both}
.hup-win{background:#fff;border:1px solid var(--line);border-radius:14px;box-shadow:0 22px 44px -24px rgba(23,22,28,.45);overflow:hidden;position:relative}
.hup-win--chat{width:80%}
.hup-win--wp{width:84%;margin:-22px 0 0 auto;z-index:1}
.hup-win__bar{height:40px;display:flex;align-items:center;gap:6px;padding:0 14px;border-bottom:1px solid var(--line);font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:var(--ink3)}
.hup-win__bar i{width:9px;height:9px;border-radius:50%;background:var(--line)}
.hup-win__bar b{margin-left:8px;font-weight:700}
.hup-win__body{padding:14px}
.hup-chat{min-height:150px;padding-bottom:26px}
.hup-q{margin-left:auto;width:fit-content;max-width:88%;padding:9px 14px;border-radius:14px 14px 4px 14px;background:var(--ink);color:#fff;font-size:13px;font-weight:600;animation:hup-q 14s infinite}
.hup-a-wrap{position:relative;margin-top:10px;max-width:94%}
.hup-a{padding:11px 14px;border-radius:14px 14px 14px 4px;background:var(--paper);font-size:13px;line-height:1.55;color:var(--ink);animation:hup-a 14s infinite}
.hup-dots{position:absolute;left:0;top:0;display:flex;gap:5px;padding:13px 14px;border-radius:14px 14px 14px 4px;background:var(--paper);opacity:0;animation:hup-dots 14s infinite}
.hup-dots i,.hup-mini-dots i{width:6px;height:6px;border-radius:50%;background:var(--ink3);animation:hup-blink 1s infinite}
.hup-dots i:nth-child(2),.hup-mini-dots i:nth-child(2){animation-delay:.15s}.hup-dots i:nth-child(3),.hup-mini-dots i:nth-child(3){animation-delay:.3s}
.hup-row{height:48px;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:0 12px;border:1px solid var(--line);border-radius:10px;margin-bottom:8px;font-size:13px;background:#fff}
.hup-row>span:first-child{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.hup-pills{display:inline-grid;flex-shrink:0;justify-items:end}
.hup-pills>*{grid-area:1/1;padding:5px 12px;border-radius:999px;font-size:11.5px;font-weight:700;color:#fff;white-space:nowrap}
.hup-p-a{background:var(--blue)}
.hup-p-d{background:var(--green);opacity:0}
.hup-row:nth-child(1) .hup-p-a{animation:hup-r1a 14s infinite}.hup-row:nth-child(1) .hup-p-d{animation:hup-r1d 14s infinite}
.hup-row:nth-child(2) .hup-p-a{animation:hup-r2a 14s infinite}.hup-row:nth-child(2) .hup-p-d{animation:hup-r2d 14s infinite}
.hup-row:nth-child(3) .hup-p-a{animation:hup-r3a 14s infinite}.hup-row:nth-child(3) .hup-p-d{animation:hup-r3d 14s infinite}
.hup-cursor{position:absolute;right:38px;top:230px;width:20px;height:20px;opacity:0;z-index:2;pointer-events:none;animation:hup-cursor 14s infinite;filter:drop-shadow(0 2px 2px rgba(0,0,0,.3))}
.hup-note{font-size:11.5px;color:var(--ink3);padding-top:2px}
.hup-week{display:grid;grid-template-columns:repeat(5,1fr);gap:14px;margin-top:36px}
.hup-day{background:#fff;border:1.5px solid var(--line);border-radius:14px;padding:18px 12px 20px;text-align:center;animation:hup-day 10s infinite}
.hup-day:nth-child(2){animation-delay:2s}.hup-day:nth-child(3){animation-delay:4s}.hup-day:nth-child(4){animation-delay:6s}.hup-day:nth-child(5){animation-delay:8s}
.hup-day--you{background:#ffe7a3;border-color:#ffe7a3}
.hup-who{display:inline-block;padding:2px 10px;border-radius:999px;background:var(--paper);font-size:11px;font-weight:700;color:var(--ink2)}
.hup-day--you .hup-who{background:var(--sun);color:var(--ink)}
.hup-day__n{display:block;font-size:24px;line-height:1.2;margin:8px 0 4px;text-transform:capitalize}
.hup-day__t{font-size:12.5px;color:var(--ink2);line-height:1.45}
.hup-loop{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-top:36px}
.hup-step{background:#fff;border:1px solid var(--line);border-radius:16px;padding:20px;transition:transform .2s ease,box-shadow .2s ease}
.hup-step:hover{transform:translateY(-4px);box-shadow:0 18px 30px -22px rgba(23,22,28,.5)}
.hup-step h3{font-size:22px;margin:14px 0 6px}
.hup-step p{font-size:13px;color:var(--ink2);line-height:1.55}
.hup-mini{height:104px;border-radius:10px;background:var(--paper);padding:12px;display:flex;align-items:flex-end;gap:5px;overflow:hidden}
.hup-bars span{flex:1;border-radius:3px 3px 0 0;background:#d8d2c3;transform-origin:bottom;transition:transform .9s cubic-bezier(.2,.7,.2,1);transition-delay:calc(var(--i)*70ms)}
.hup-bars span.is-b{background:var(--blue)}
.hup.is-js .hup-rv:not(.is-in) .hup-bars span{transform:scaleY(.12)}
.hup-mini--col{flex-direction:column;align-items:stretch;justify-content:center;gap:7px}
.hup-mini-q{align-self:flex-end;width:62%;height:16px;border-radius:8px 8px 2px 8px;background:var(--ink)}
.hup-mini-dots{align-self:flex-start;display:flex;gap:5px;padding:9px 12px;border-radius:10px 10px 10px 2px;background:#fff}
.hup-mini-line{display:flex;align-items:center;justify-content:space-between;height:22px;padding:0 8px;border-radius:6px;background:#fff}
.hup-mini-line u{display:block;height:5px;border-radius:3px;background:#d8d2c3}
.hup-mini-line b{width:26px;height:10px;border-radius:5px;background:var(--green);transition:background .4s ease;transition-delay:calc(var(--i)*350ms + 400ms)}
.hup.is-js .hup-rv:not(.is-in) .hup-mini-line b{background:var(--blue)}
.hup-mini svg{width:100%;height:100%;display:block}
.hup-draw{stroke-dasharray:1;stroke-dashoffset:0;transition:stroke-dashoffset 1.6s ease .2s}
.hup.is-js .hup-rv:not(.is-in) .hup-draw{stroke-dashoffset:1}
.hup-legend{display:flex;gap:2px 14px;flex-wrap:wrap;margin-top:10px;font-size:11.5px;color:var(--ink3)}
.hup-legend i{display:inline-block;width:14px;height:3px;border-radius:2px;margin-right:6px;vertical-align:middle}
.hup-feats{display:grid;grid-template-columns:1fr 1fr 300px;gap:0 40px;margin-top:36px;align-items:start}
.hup-feat{display:flex;gap:14px;padding:18px 0;border-top:1px solid var(--line)}
.hup-feat__n{font-size:13px;font-weight:700;color:var(--ink3);font-variant-numeric:tabular-nums;padding-top:2px}
.hup-feat h3{font-size:16px;font-weight:700;line-height:1.35;margin-bottom:4px}
.hup-feat p{font-size:13px;color:var(--ink2);line-height:1.55}
.hup-tag{display:inline-block;margin-left:8px;padding:1px 8px;border-radius:4px;background:var(--sun);font-size:10px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--ink);vertical-align:middle}
.hup-graph{grid-column:3;grid-row:1/span 4;background:var(--ink);border-radius:18px;padding:18px;color:#b8b6c3;font-size:12.5px;line-height:1.5;position:sticky;top:48px}
.hup-graph svg{display:block;width:100%;height:auto;animation:hup-float 7s ease-in-out infinite}
.hup-node{transform-box:fill-box;transform-origin:center;transition:transform .5s cubic-bezier(.3,1.6,.5,1);transition-delay:calc(var(--i)*90ms + 300ms)}
.hup.is-js .hup-rv:not(.is-in) .hup-node{transform:scale(0)}
.hup-pulse{transform-box:fill-box;transform-origin:center;animation:hup-pulse 2.6s ease-out infinite}
.hup-vs{width:100%;border-collapse:separate;border-spacing:0;margin-top:36px;font-size:14px}
.hup-vs th,.hup-vs td{padding:16px 18px;text-align:left;border-bottom:1px solid rgba(255,255,255,.09);vertical-align:top;line-height:1.45}
.hup-vs thead th{font-size:12px;font-weight:600;color:#8f8d9b;border-bottom:0}
.hup-vs thead th:last-child{background:var(--sun);color:var(--ink);font-weight:700;border-radius:12px 12px 0 0}
.hup-vs tbody th{font-weight:700;color:#fff;width:26%}
.hup-vs td{color:#8f8d9b;width:30%}
.hup-vs td:last-child{color:#fff;background:rgba(255,255,255,.05);width:44%}
.hup-vs tbody tr:last-child td:last-child{border-radius:0 0 12px 12px}
.hup-vs td:last-child svg{vertical-align:-2px;margin-right:8px}
.hup-keep{display:grid;grid-template-columns:repeat(3,1fr);gap:32px;margin-top:28px}
.hup-keep>div{border-top:2px solid var(--sun);padding-top:16px}
.hup-keep h3{font-size:16px;font-weight:700;margin-bottom:6px;color:#fff}
.hup-keep p{font-size:13px;color:#b8b6c3;line-height:1.55}
.hup-plans{display:grid;grid-template-columns:repeat(3,1fr);gap:20px;margin-top:36px;align-items:stretch}
.hup-plan{position:relative;display:flex;flex-direction:column;background:#fff;border:1px solid var(--line);border-radius:18px;padding:28px 26px;transition:transform .2s ease,box-shadow .2s ease}
.hup-plan:hover{transform:translateY(-4px);box-shadow:0 24px 36px -26px rgba(23,22,28,.55)}
.hup-plan--ultra{background:var(--ink);border-color:var(--ink);color:#fff}
.hup-plan__name{font-size:15px;font-weight:700}
.hup-plan__price{font-size:42px;line-height:1.1;margin-top:10px}
.hup-plan__price small{font-family:inherit;font-size:14px;font-weight:400;letter-spacing:0;opacity:.6}
.hup-plan__terms{font-size:12px;font-weight:600;opacity:.65;margin-top:4px;min-height:36px}
.hup-plan__tag{margin:10px 0 18px;font-size:13.5px;opacity:.85}
.hup-plan ul{list-style:none;margin:0 0 26px;padding:0;flex:1}
.hup-plan li{display:flex;align-items:flex-start;gap:9px;margin:0;padding:6px 0;font-size:13px;line-height:1.45}
.hup-plan li svg{margin-top:3px}
.hup-plan li.is-head{font-weight:700}
.hup-plan__reco{position:absolute;top:-11px;left:26px;padding:3px 12px;border-radius:999px;background:var(--sun);color:var(--ink);font-size:10.5px;font-weight:700;letter-spacing:.06em}
.hup-plan__cur{display:flex;align-items:center;justify-content:center;padding:14px 24px;border-radius:999px;background:var(--paper);font-size:14px;font-weight:700;color:var(--ink2)}
.hup-fine{text-align:center;font-size:12px;color:var(--ink3);margin-top:26px}
.hup-card{background:#fff;border:1px solid var(--line);border-radius:18px;padding:28px}
.hup-card + .hup-card{margin-top:20px}
.hup-card h3{font-size:18px;font-weight:700;margin-bottom:4px}
.hup-card a{color:var(--ink);font-weight:700}
.hup-faq details{border-bottom:1px solid var(--line)}
.hup-faq summary{padding:15px 0;font-size:14.5px;font-weight:600;cursor:pointer;list-style:none;display:flex;justify-content:space-between;align-items:center;gap:12px}
.hup-faq summary::-webkit-details-marker{display:none}
.hup-faq summary span{font-size:20px;line-height:1;color:var(--ink3);transition:transform .2s ease}
.hup-faq details[open] summary span{transform:rotate(45deg)}
.hup-faq details>div{padding:0 0 16px;font-size:13.5px;color:var(--ink2);line-height:1.6;max-width:760px}
.hup-end{text-align:center}
.hup-end h2,.hup-end .hup-lead{margin-left:auto;margin-right:auto}
.hup-end .hup-cta{justify-content:center}
.hup-end__more{display:inline-block;margin-top:20px;font-size:13px;color:#b8b6c3}
.hup-end__more:hover,.hup-end__more:focus{color:#fff}
.hup.is-js .hup-rv{opacity:0;transform:translateY(20px);transition:opacity .7s ease,transform .7s cubic-bezier(.2,.7,.2,1);transition-delay:var(--d,0s)}
.hup.is-js .hup-rv.is-in{opacity:1;transform:none}
@keyframes hup-up{from{opacity:0;transform:translateY(18px)}to{opacity:1;transform:none}}
@keyframes hup-blink{0%,100%{opacity:.25}50%{opacity:1}}
@keyframes hup-q{0%,3%{opacity:0;transform:translateY(8px)}7%,95%{opacity:1;transform:none}99%,100%{opacity:0}}
@keyframes hup-dots{0%,8%{opacity:0}10%,19%{opacity:1}21%,100%{opacity:0}}
@keyframes hup-a{0%,20%{opacity:0;transform:translateY(8px)}24%,95%{opacity:1;transform:none}99%,100%{opacity:0}}
@keyframes hup-r1a{0%,31%{opacity:1}32%,96%{opacity:0}100%{opacity:1}}
@keyframes hup-r1d{0%,31%{opacity:0}32%,96%{opacity:1}100%{opacity:0}}
@keyframes hup-r2a{0%,45%{opacity:1}46%,96%{opacity:0}100%{opacity:1}}
@keyframes hup-r2d{0%,45%{opacity:0}46%,96%{opacity:1}100%{opacity:0}}
@keyframes hup-r3a{0%,59%{opacity:1}60%,96%{opacity:0}100%{opacity:1}}
@keyframes hup-r3d{0%,59%{opacity:0}60%,96%{opacity:1}100%{opacity:0}}
@keyframes hup-cursor{0%,23%{opacity:0;top:230px;transform:none}28%{opacity:1;top:70px;transform:none}31%{top:70px;transform:scale(.78)}33%{top:70px;transform:none}42%{top:126px;transform:none}45%{top:126px;transform:scale(.78)}47%{top:126px;transform:none}56%{top:182px;transform:none}59%{top:182px;transform:scale(.78)}61%,68%{opacity:1;top:182px;transform:none}75%,100%{opacity:0;top:230px}}
@keyframes hup-day{0%,16%{transform:translateY(-7px);box-shadow:0 16px 26px -16px rgba(23,22,28,.5);border-color:var(--ink)}24%,100%{transform:none;box-shadow:none}}
@keyframes hup-float{0%,100%{transform:translateY(0)}50%{transform:translateY(-6px)}}
@keyframes hup-pulse{0%{transform:scale(1);opacity:.55}100%{transform:scale(2.3);opacity:0}}
@media (max-width:1100px){.hup-sec{padding:48px 32px}.hup-hero{grid-template-columns:1fr}.hup h1{font-size:38px}.hup-loop{grid-template-columns:repeat(2,1fr)}.hup-feats{grid-template-columns:1fr 1fr}.hup-graph{grid-column:1/-1;grid-row:auto;position:static;max-width:340px;margin-bottom:24px}.hup-plans{grid-template-columns:1fr}.hup-plan__terms{min-height:0}}
@media (max-width:720px){.hup-sec{padding:36px 20px}.hup h1{font-size:30px}.hup h2{font-size:26px}.hup-week,.hup-loop,.hup-feats,.hup-keep{grid-template-columns:1fr}.hup-win--chat,.hup-win--wp{width:100%}.hup-cursor{display:none}.hup-vs thead{display:none}.hup-vs th,.hup-vs td{display:block;width:auto!important;border-bottom:0;padding:6px 14px}.hup-vs tbody th{padding-top:18px}}
@media (prefers-reduced-motion:reduce){.hup *,.hup *::before,.hup *::after{animation:none!important;transition:none!important}.hup.is-js .hup-rv{opacity:1;transform:none}}
HTSCSS;
htsfree_inline_css( $hts_up_css );

$hts_up_js = <<<'HTSJS'
(function(){var r=document.querySelector('.hup');if(!r||!('IntersectionObserver' in window)){return;}r.classList.add('is-js');var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){e.target.classList.add('is-in');io.unobserve(e.target);}});},{threshold:0.15});Array.prototype.forEach.call(r.querySelectorAll('.hup-rv'),function(n){io.observe(n);});})();
HTSJS;
htsfree_inline_js( $hts_up_js );

$hts_up_check = HTSFree_DS::icon( 'check', 14, '#1f7a4d', '2.6' );
$hts_up_sun   = HTSFree_DS::icon( 'check', 14, '#ffc233', '2.6' );
?>
<div class="hup">

	<?php /* --- 1. Hero : la promesse à gauche, Claude et WordPress qui travaillent à droite. --- */ ?>
	<div class="hup-sec hup-hero">
		<div class="hup-hero__txt">
			<div class="hup-eyebrow"><i></i> Hack The SEO Ultra</div>
			<h1><?php esc_html_e( 'Claude does your SEO every morning. You approve in one click.', 'hack-the-seo' ); ?></h1>
			<p class="hup-lead"><?php esc_html_e( 'The free plugin shows you what to fix. Ultra connects Claude to your WordPress and does the work: your pages that sell reworked, old articles refreshed, pages linked together, errors fixed, and every change measured.', 'hack-the-seo' ); ?></p>
			<div class="hup-cta">
				<a href="<?php echo esc_url( $hts_up_call ); ?>" target="_blank" rel="noopener noreferrer" class="hup-btn hup-btn--ink"><?php esc_html_e( 'Free 20-minute call, on your site', 'hack-the-seo' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'hack-the-seo' ); ?></span></a>
				<a href="#hts-plans" class="hup-btn hup-btn--line"><?php esc_html_e( 'See plans', 'hack-the-seo' ); ?></a>
			</div>
			<p class="hup-price">&euro;249<?php esc_html_e( '/month', 'hack-the-seo' ); ?> &middot; <?php esc_html_e( 'excl. VAT, no commitment', 'hack-the-seo' ); ?></p>
		</div>
		<div class="hup-stage" aria-hidden="true">
			<div class="hup-win hup-win--chat">
				<div class="hup-win__bar"><i></i><i></i><i></i><b>Claude</b></div>
				<div class="hup-win__body hup-chat">
					<div class="hup-q"><?php esc_html_e( 'What do we do on my site this week?', 'hack-the-seo' ); ?></div>
					<div class="hup-a-wrap">
						<div class="hup-dots"><i></i><i></i><i></i></div>
						<div class="hup-a"><?php esc_html_e( 'Three things. A clearer Google title for your Pricing page: it is shown often but rarely clicked. Three links toward the page that sells. And your 2023 guide, refreshed. Everything is waiting in Your plan.', 'hack-the-seo' ); ?></div>
					</div>
				</div>
			</div>
			<div class="hup-win hup-win--wp">
				<div class="hup-win__bar"><i></i><i></i><i></i><b><?php esc_html_e( 'WordPress · Your plan', 'hack-the-seo' ); ?></b></div>
				<div class="hup-win__body">
					<div class="hup-row"><span><?php esc_html_e( 'Google title of the Pricing page', 'hack-the-seo' ); ?></span><span class="hup-pills"><span class="hup-p-a"><?php esc_html_e( 'Approve', 'hack-the-seo' ); ?></span><span class="hup-p-d"><?php esc_html_e( 'Done', 'hack-the-seo' ); ?></span></span></div>
					<div class="hup-row"><span><?php esc_html_e( '3 links toward the page that sells', 'hack-the-seo' ); ?></span><span class="hup-pills"><span class="hup-p-a"><?php esc_html_e( 'Approve', 'hack-the-seo' ); ?></span><span class="hup-p-d"><?php esc_html_e( 'Done', 'hack-the-seo' ); ?></span></span></div>
					<div class="hup-row"><span><?php esc_html_e( 'Guide to refresh: draft ready', 'hack-the-seo' ); ?></span><span class="hup-pills"><span class="hup-p-a"><?php echo esc_html_x( 'Reread', 'button: reread a draft before approving it', 'hack-the-seo' ); ?></span><span class="hup-p-d"><?php esc_html_e( 'Done', 'hack-the-seo' ); ?></span></span></div>
					<p class="hup-note"><?php esc_html_e( 'Illustration. On Ultra, Your plan lists your own pages.', 'hack-the-seo' ); ?></p>
				</div>
				<svg class="hup-cursor" viewBox="0 0 20 20"><path d="M3 2l13 7.5-5.6 1.6L8 17z" fill="#17161c" stroke="#fff" stroke-width="1.4" stroke-linejoin="round"/></svg>
			</div>
		</div>
	</div>

	<?php /* --- 2. La semaine : lui chaque matin, vous un clic. --- */ ?>
	<div class="hup-sec hup-sec--tight">
		<div class="hup-rv">
			<h2><?php esc_html_e( 'Claude, every morning. You, one click a week.', 'hack-the-seo' ); ?></h2>
			<p class="hup-lead"><?php esc_html_e( 'A few minutes a week, to approve the plan of the following week.', 'hack-the-seo' ); ?></p>
		</div>
		<div class="hup-week hup-rv">
			<?php foreach ( $hts_up_week as $hts_d ) : ?>
			<div class="hup-day<?php echo $hts_d[1] ? ' hup-day--you' : ''; ?>">
				<span class="hup-who"><?php echo $hts_d[1] ? esc_html_x( 'You', 'who acts that day, as opposed to Claude', 'hack-the-seo' ) : 'Claude'; ?></span>
				<span class="hup-day__n hup-serif"><?php echo esc_html( $wp_locale->get_weekday( $hts_d[0] ) ); ?></span>
				<span class="hup-day__t"><?php echo esc_html( $hts_d[2] ); ?></span>
			</div>
			<?php endforeach; ?>
		</div>
	</div>

	<?php /* --- 3. La boucle : regarder, décider, faire, vérifier. Un petit visuel par étape. --- */ ?>
	<div class="hup-sec hup-sec--tight">
		<div class="hup-rv">
			<h2><?php esc_html_e( 'Look, decide, do, check. Every week.', 'hack-the-seo' ); ?></h2>
			<p class="hup-lead"><?php esc_html_e( 'Not an article generator. The work of an SEO consultant, done inside your WordPress.', 'hack-the-seo' ); ?></p>
		</div>
		<div class="hup-loop">
			<div class="hup-step hup-rv">
				<div class="hup-mini hup-bars" aria-hidden="true">
					<?php foreach ( array( 34, 40, 38, 46, 44, 52, 62, 70, 80, 92 ) as $hts_i => $hts_h ) : ?>
					<span<?php echo $hts_i > 5 ? ' class="is-b"' : ''; ?> style="height:<?php echo (int) $hts_h; ?>%;--i:<?php echo (int) $hts_i; ?>"></span>
					<?php endforeach; ?>
				</div>
				<h3 class="hup-serif"><?php echo esc_html( $hts_up_loop[0][1] ); ?></h3>
				<p><?php echo esc_html( $hts_up_loop[0][2] ); ?></p>
			</div>
			<div class="hup-step hup-rv" style="--d:.1s">
				<div class="hup-mini hup-mini--col" aria-hidden="true">
					<span class="hup-mini-q"></span>
					<span class="hup-mini-dots"><i></i><i></i><i></i></span>
				</div>
				<h3 class="hup-serif"><?php echo esc_html( $hts_up_loop[1][1] ); ?></h3>
				<p><?php echo esc_html( $hts_up_loop[1][2] ); ?></p>
			</div>
			<div class="hup-step hup-rv" style="--d:.2s">
				<div class="hup-mini hup-mini--col" aria-hidden="true">
					<span class="hup-mini-line"><u style="width:58%"></u><b style="--i:0"></b></span>
					<span class="hup-mini-line"><u style="width:44%"></u><b style="--i:1"></b></span>
					<span class="hup-mini-line"><u style="width:52%"></u><b style="--i:2"></b></span>
				</div>
				<h3 class="hup-serif"><?php echo esc_html( $hts_up_loop[2][1] ); ?></h3>
				<p><?php echo esc_html( $hts_up_loop[2][2] ); ?></p>
			</div>
			<div class="hup-step hup-rv" style="--d:.3s">
				<div class="hup-mini" aria-hidden="true">
					<svg viewBox="0 0 200 80" preserveAspectRatio="none" fill="none" stroke-linecap="round" stroke-linejoin="round">
						<path class="hup-draw" pathLength="1" d="M4 62 L50 60 L100 58 L150 59 L196 56" stroke="#b9b3a4" stroke-width="2.5"/>
						<path class="hup-draw" pathLength="1" d="M4 62 L50 57 L100 46 L150 34 L196 20" stroke="#e2703a" stroke-width="2.5"/>
					</svg>
				</div>
				<h3 class="hup-serif"><?php echo esc_html( $hts_up_loop[3][1] ); ?></h3>
				<p><?php echo esc_html( $hts_up_loop[3][2] ); ?></p>
				<div class="hup-legend"><span><i style="background:#e2703a"></i><?php esc_html_e( 'Changed pages', 'hack-the-seo' ); ?></span><span><i style="background:#b9b3a4"></i><?php esc_html_e( 'Untouched pages', 'hack-the-seo' ); ?></span></div>
				<p class="hup-note"><?php esc_html_e( 'Illustration, not a result.', 'hack-the-seo' ); ?></p>
			</div>
		</div>
	</div>

	<?php /* --- 4. Ce qu'Ultra fait : une liste numérotée, et un groupe de contenus dessiné. --- */ ?>
	<div class="hup-sec hup-sec--tight">
		<div class="hup-rv">
			<h2><?php esc_html_e( 'What Ultra does on your site', 'hack-the-seo' ); ?></h2>
			<p class="hup-lead"><?php esc_html_e( 'Everything below is part of Ultra. The cards marked New arrived in the last weeks.', 'hack-the-seo' ); ?></p>
		</div>
		<div class="hup-feats">
			<div class="hup-graph hup-rv">
				<svg viewBox="0 0 280 240" aria-hidden="true">
					<g stroke="#4a4856" stroke-width="1.5" fill="none">
						<?php
						$hts_up_nodes = array( array( 52, 44, '#2fa56b' ), array( 150, 26, '#2fa56b' ), array( 236, 66, '#ffc233' ), array( 248, 158, '#2fa56b' ), array( 172, 214, '#6b6977' ), array( 78, 204, '#2fa56b' ), array( 30, 130, '#ffc233' ) );
						foreach ( $hts_up_nodes as $hts_n ) {
							echo '<path class="hup-draw" pathLength="1" d="M140 120 L' . (int) $hts_n[0] . ' ' . (int) $hts_n[1] . '"/>';
						}
						?>
						<path class="hup-draw" pathLength="1" d="M52 44 L150 26"/><path class="hup-draw" pathLength="1" d="M248 158 L172 214"/><path class="hup-draw" pathLength="1" d="M78 204 L30 130"/>
					</g>
					<?php foreach ( $hts_up_nodes as $hts_i => $hts_n ) : ?>
					<circle class="hup-node" style="--i:<?php echo (int) $hts_i; ?>" cx="<?php echo (int) $hts_n[0]; ?>" cy="<?php echo (int) $hts_n[1]; ?>" r="11" fill="<?php echo esc_attr( $hts_n[2] ); ?>"/>
					<?php endforeach; ?>
					<circle class="hup-pulse" cx="140" cy="120" r="20" fill="#ffc233"/>
					<circle cx="140" cy="120" r="20" fill="#fff"/>
					<circle cx="140" cy="120" r="8" fill="#17161c"/>
				</svg>
				<p><?php esc_html_e( 'A content group: one main page, and the pages linked to it.', 'hack-the-seo' ); ?></p>
			</div>
			<?php foreach ( $hts_up_feats as $hts_i => $hts_b ) : ?>
			<div class="hup-feat hup-rv" style="--d:<?php echo esc_attr( ( $hts_i % 2 ) * 0.08 ); ?>s">
				<span class="hup-feat__n"><?php echo esc_html( sprintf( '%02d', $hts_i + 1 ) ); ?></span>
				<div>
					<h3><?php echo esc_html( $hts_b[1] ); ?><?php if ( $hts_b[3] ) : ?><span class="hup-tag"><?php esc_html_e( 'New', 'hack-the-seo' ); ?></span><?php endif; ?></h3>
					<p><?php echo esc_html( $hts_b[2] ); ?></p>
				</div>
			</div>
			<?php endforeach; ?>
		</div>
	</div>

	<?php /* --- 5. Bande sombre : un connecteur seul face à Hack The SEO, puis « vous gardez la main ». --- */ ?>
	<div class="hup-sec hup-dark">
		<div class="hup-rv">
			<h2><?php esc_html_e( 'Connecting Claude to WordPress gives it the keys. Hack The SEO teaches it the trade, and sets the limits.', 'hack-the-seo' ); ?></h2>
		</div>
		<table class="hup-vs hup-rv">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'What it takes', 'hack-the-seo' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Claude and a WordPress connector', 'hack-the-seo' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Claude and Hack The SEO', 'hack-the-seo' ); ?></th>
			</tr></thead>
			<tbody>
				<?php foreach ( $hts_up_vs as $hts_row ) : ?>
				<tr><th scope="row"><?php echo esc_html( $hts_row[0] ); ?></th><td><?php echo esc_html( $hts_row[1] ); ?></td><td><?php HTSFree_DS::out( $hts_up_sun ); ?><?php echo esc_html( $hts_row[2] ); ?></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<div class="hup-rv" style="margin-top:56px">
			<h2><?php esc_html_e( 'You stay in control. Always.', 'hack-the-seo' ); ?></h2>
		</div>
		<div class="hup-keep">
			<?php foreach ( $hts_up_trust as $hts_i => $hts_b ) : ?>
			<div class="hup-rv" style="--d:<?php echo esc_attr( $hts_i * 0.1 ); ?>s">
				<h3><?php echo esc_html( $hts_b[1] ); ?></h3>
				<p><?php echo esc_html( $hts_b[2] ); ?></p>
			</div>
			<?php endforeach; ?>
		</div>
	</div>

	<?php
	/* --- 6. Offres. Miroir de hacktheseo.com/pricing/ lu le 16/12/2026 : Ultra 249 EUR HT sans
	 *        engagement ; Pilote SEO GEO sur devis après une visio offerte de 20 minutes. --- */
	?>
	<div id="hts-plans" class="hup-sec">
		<div class="hup-rv">
			<h2><?php esc_html_e( 'Two plans. You drive, or we drive.', 'hack-the-seo' ); ?></h2>
			<p class="hup-lead"><?php esc_html_e( 'An agency bills this work €1,500 a month or more. Ultra does it for €249 a month excl. VAT, with no commitment.', 'hack-the-seo' ); ?></p>
		</div>
		<div class="hup-plans">

			<div class="hup-plan hup-rv">
				<div class="hup-plan__name"><?php esc_html_e( 'Free', 'hack-the-seo' ); ?></div>
				<div class="hup-plan__price hup-serif">&euro;0<small><?php esc_html_e( '/month', 'hack-the-seo' ); ?></small></div>
				<div class="hup-plan__terms"></div>
				<div class="hup-plan__tag"><?php esc_html_e( 'The full SEO check-up, free forever.', 'hack-the-seo' ); ?></div>
				<ul>
					<?php foreach ( array(
						__( 'Complete technical SEO (12 modules)', 'hack-the-seo' ),
						__( 'SEO score on every page', 'hack-the-seo' ),
						__( 'Titles and descriptions to review', 'hack-the-seo' ),
						__( 'Keyword cannibalization detection', 'hack-the-seo' ),
						__( 'AI crawler analytics', 'hack-the-seo' ),
						__( 'Redirects and the real 404s', 'hack-the-seo' ),
						__( 'Claude connection, read-only', 'hack-the-seo' ),
					) as $hts_f ) : ?>
					<li><?php HTSFree_DS::out( $hts_up_check ); ?> <?php echo esc_html( $hts_f ); ?></li>
					<?php endforeach; ?>
				</ul>
				<div class="hup-plan__cur"><?php esc_html_e( 'Current plan', 'hack-the-seo' ); ?></div>
			</div>

			<div class="hup-plan hup-plan--ultra hup-rv" style="--d:.1s">
				<div class="hup-plan__reco"><?php esc_html_e( 'RECOMMENDED', 'hack-the-seo' ); ?></div>
				<div class="hup-plan__name"><?php esc_html_e( 'Ultra', 'hack-the-seo' ); ?></div>
				<div class="hup-plan__price hup-serif">&euro;249<small><?php esc_html_e( '/month', 'hack-the-seo' ); ?></small></div>
				<div class="hup-plan__terms"><?php esc_html_e( 'excl. VAT, no commitment', 'hack-the-seo' ); ?></div>
				<div class="hup-plan__tag"><?php esc_html_e( 'Claude does the work, you approve.', 'hack-the-seo' ); ?></div>
				<ul>
					<li class="is-head"><?php esc_html_e( 'Everything in Free, plus', 'hack-the-seo' ); ?></li>
					<?php foreach ( array(
						__( 'Continuous audit: technical, content, linking, schema', 'hack-the-seo' ),
						__( 'Issues ranked by impact, fixed in one click', 'hack-the-seo' ),
						__( 'Topics that pay, suggested to you', 'hack-the-seo' ),
						__( 'Article drafts for you to review', 'hack-the-seo' ),
						__( 'Internal links, placed once you approve', 'hack-the-seo' ),
						__( 'Content groups, links and mentions, statistics', 'hack-the-seo' ),
						__( 'Your approval on every action', 'hack-the-seo' ),
						__( 'Undo any action for 30 days, full log', 'hack-the-seo' ),
						__( 'Works with Claude (MCP, read-only by default)', 'hack-the-seo' ),
					) as $hts_f ) : ?>
					<li><?php HTSFree_DS::out( $hts_up_sun ); ?> <?php echo esc_html( $hts_f ); ?></li>
					<?php endforeach; ?>
				</ul>
				<a href="<?php echo esc_url( htsfree_pro_url( 'plan_ultra' ) ); ?>" target="_blank" rel="noopener" class="hup-btn hup-btn--sun hup-btn--block"><?php esc_html_e( 'Subscribe: €249/month', 'hack-the-seo' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'hack-the-seo' ); ?></span></a>
			</div>

			<div class="hup-plan hup-rv" style="--d:.2s">
				<div class="hup-plan__name"><?php esc_html_e( 'SEO GEO Pilot', 'hack-the-seo' ); ?></div>
				<div class="hup-plan__price hup-serif"><?php esc_html_e( 'On quote', 'hack-the-seo' ); ?></div>
				<div class="hup-plan__terms"><?php esc_html_e( 'price set for your site after a 20-minute call', 'hack-the-seo' ); ?></div>
				<div class="hup-plan__tag"><?php esc_html_e( 'Our team does it all. You approve.', 'hack-the-seo' ); ?></div>
				<ul>
					<li class="is-head"><?php esc_html_e( 'Everything in Ultra, run by our team', 'hack-the-seo' ); ?></li>
					<?php foreach ( array(
						__( 'Full diagnosis of your site and the pages that sell', 'hack-the-seo' ),
						__( '90-day plan that you approve', 'hack-the-seo' ),
						__( 'New articles, published once you approve', 'hack-the-seo' ),
						__( 'Work on your key pages', 'hack-the-seo' ),
						__( 'Internal links and fixes', 'hack-the-seo' ),
						__( 'Results tracked at 7 and 28 days', 'hack-the-seo' ),
						__( 'A review every month', 'hack-the-seo' ),
						__( 'Off-site actions (lists, directories, reviews): optional, at extra cost', 'hack-the-seo' ),
					) as $hts_f ) : ?>
					<li><?php HTSFree_DS::out( $hts_up_check ); ?> <?php echo esc_html( $hts_f ); ?></li>
					<?php endforeach; ?>
				</ul>
				<a href="<?php echo esc_url( $hts_up_call ); ?>" target="_blank" rel="noopener noreferrer" class="hup-btn hup-btn--ink hup-btn--block"><?php esc_html_e( 'Book my free call', 'hack-the-seo' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'hack-the-seo' ); ?></span></a>
			</div>

		</div>
		<p class="hup-fine"><?php esc_html_e( 'Ultra: one subscription per site. It works with your own Claude subscription (Pro or Max). SEO GEO Pilot: the terms are given during the call.', 'hack-the-seo' ); ?></p>
	</div>

	<?php /* --- 7. Comparatif court, puis questions fréquentes. --- */ ?>
	<div class="hup-sec hup-sec--tight">
		<div class="hup-card hup-rv">
			<h3><?php esc_html_e( 'The essentials, side by side', 'hack-the-seo' ); ?></h3>
			<p style="font-size:13px;color:var(--ink3);margin-bottom:16px"><?php esc_html_e( 'Everything you have today stays free. The paid plans only add on top.', 'hack-the-seo' ); ?></p>
			<div style="overflow-x:auto">
				<?php
				$hts_rows = array();
				foreach ( $hts_up_compare as $hts_row ) {
					$hts_cells = array( '<span style="font-size:13px;color:var(--hts-text)">' . esc_html( $hts_row[0] ) . '</span>' );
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
					array( __( 'Feature', 'hack-the-seo' ), __( 'Free', 'hack-the-seo' ), __( 'Ultra', 'hack-the-seo' ), __( 'SEO GEO Pilot', 'hack-the-seo' ) ),
					$hts_rows,
					array( 'left', 'center', 'center', 'center' )
				) );
				?>
			</div>
			<p style="font-size:12.5px;margin-top:14px"><a href="<?php echo esc_url( htsfree_pro_url( 'compare' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See the full feature comparison on hacktheseo.com', 'hack-the-seo' ); ?></a></p>
		</div>

		<div class="hup-card hup-faq hup-rv">
			<h3 style="margin-bottom:12px"><?php esc_html_e( 'Frequently asked questions', 'hack-the-seo' ); ?></h3>
			<?php
			$hts_faqs = array(
				array( __( 'I know nothing about SEO. Is it for me?', 'hack-the-seo' ), __( 'Yes. Claude explains each proposal in plain words, and you only approve or refuse. If you would rather not look at it at all, the SEO GEO Pilot is run by our team.', 'hack-the-seo' ) ),
				array( __( 'How much time does it take me?', 'hack-the-seo' ), __( 'A few minutes a week, to approve the plan of the following week.', 'hack-the-seo' ) ),
				array( __( 'Do I need a Claude subscription?', 'hack-the-seo' ), __( 'Yes, for Ultra: Claude Pro or Max, on your own account. With the SEO GEO Pilot, our team handles it.', 'hack-the-seo' ) ),
				array( __( 'My site is built with Elementor, Divi or another builder. Does it work?', 'hack-the-seo' ), __( 'Yes. Elementor, Divi, Avada, the block editor and the classic editor are supported, and your layout is respected.', 'hack-the-seo' ) ),
				array( __( 'What if I do not like a change?', 'hack-the-seo' ), __( 'You undo it in one click, for 30 days. Every change is in the log.', 'hack-the-seo' ) ),
				array( __( 'Is my data kept when I upgrade?', 'hack-the-seo' ), __( 'Yes. The free and full plugins share the same data keys: your scores, settings and redirects are picked up as they are.', 'hack-the-seo' ) ),
				array( __( 'Is there a commitment?', 'hack-the-seo' ), __( 'Not on Ultra: you can cancel anytime. For the SEO GEO Pilot, the terms are set during a free 20-minute video call.', 'hack-the-seo' ) ),
			);
			foreach ( $hts_faqs as $hts_faq ) : ?>
			<details>
				<summary><?php echo esc_html( $hts_faq[0] ); ?><span aria-hidden="true">+</span></summary>
				<div><?php echo esc_html( $hts_faq[1] ); ?></div>
			</details>
			<?php endforeach; ?>
		</div>
	</div>

	<?php /* --- 8. Appel final. --- */ ?>
	<div class="hup-sec hup-dark hup-end">
		<div class="hup-rv">
			<h2><?php esc_html_e( 'See what Claude would do on your site', 'hack-the-seo' ); ?></h2>
			<p class="hup-lead"><?php esc_html_e( '20 minutes by video, on your own site, free. You leave with the first actions, whatever you decide.', 'hack-the-seo' ); ?></p>
			<div class="hup-cta">
				<a href="<?php echo esc_url( $hts_up_call ); ?>" target="_blank" rel="noopener noreferrer" class="hup-btn hup-btn--sun"><?php esc_html_e( 'Book my free call', 'hack-the-seo' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'hack-the-seo' ); ?></span></a>
				<a href="<?php echo esc_url( htsfree_pro_url( 'cta_ultra' ) ); ?>" target="_blank" rel="noopener" class="hup-btn hup-btn--line"><?php esc_html_e( 'Subscribe: €249/month', 'hack-the-seo' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'hack-the-seo' ); ?></span></a>
			</div>
			<a class="hup-end__more" href="<?php echo esc_url( htsfree_pro_url( 'cta_pricing' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See full pricing details on hacktheseo.com', 'hack-the-seo' ); ?></a>
		</div>
	</div>

</div>
<?php
HTSFree_DS::out( HTSFree_DS::footer() );
HTSFree_DS::out( HTSFree_DS::page_close() );

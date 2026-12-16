<?php
/**
 * HTS Tour — visite guidée du tableau de bord (spotlight + bulles).
 *
 * Moteur 100 % maison, AUCUNE librairie externe (donc conforme wordpress.org).
 *
 * NE S'AUTO-DÉMARRE JAMAIS. Le tableau de bord a déjà UNE surface d'accueil, la
 * carte HTS_Setup_Checklist ; un overlay plein écran qui tombe par-dessus sans
 * avoir été demandé en faisait une seconde. Le tour ne part donc que sur une
 * action explicite :
 *   - le bouton « Replay the guided tour » du pied du tableau de bord
 *     (admin/partials/dashboard.php, appelle window.htsStartTour()) ;
 *   - le paramètre d'URL ?hts_tour=1.
 * Chaque étape éclaire un élément réel de l'écran ; les étapes dont la cible est
 * absente sont sautées automatiquement.
 *
 * Admin uniquement. Rendu dans le pied de page du seul écran hts (Dashboard).
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Tour {

	const META_DONE = 'hts_free_tour_done';
	const NONCE     = 'htsfree_tour';

	public function init() {
		add_action( 'admin_enqueue_scripts', array( $this, 'styles' ) );
		add_action( 'admin_footer', array( $this, 'render' ) );
		add_action( 'wp_ajax_htsfree_tour_seen', array( $this, 'ajax_seen' ) );
	}

	/** Persiste « tour vu » pour l'utilisateur courant (fin ou passer). */
	public function ajax_seen() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		update_user_meta( get_current_user_id(), self::META_DONE, 1 );
		wp_send_json_success();
	}

	/** Étapes du tour. Cibles = sélecteurs CSS réels de l'écran. */
	private function steps() {
		return array(
			array(
				'target' => '',
				'title'  => __( 'Welcome to Hack The SEO', 'hack-the-seo' ),
				'text'   => __( 'A quick tour of the interface. You can skip it anytime and replay it later.', 'hack-the-seo' ),
			),
			array(
				'target' => '#toplevel_page_hack-the-seo',
				'title'  => __( 'Your navigation', 'hack-the-seo' ),
				'text'   => __( 'Everything lives here: Redirects and 404s, AI Analytics, Content groups, Competing pages, Settings, and Plans.', 'hack-the-seo' ),
			),
			array(
				'target' => '[data-hts-tour="score"]',
				'title'  => __( 'Your SEO health at a glance', 'hack-the-seo' ),
				'text'   => __( 'This is the overall state of your site, computed 100% locally: score, distribution and trend.', 'hack-the-seo' ),
			),
			array(
				'target' => '[data-hts-tour="ai"]',
				'title'  => __( 'AI visibility', 'hack-the-seo' ),
				'text'   => __( 'We record visits from AI crawlers like GPTBot, PerplexityBot, ClaudeBot and Google-Extended directly on your server, with no JavaScript and no external service. Most SEO tools cannot see these crawlers at all, so you can tell which AI engines are actually reading your content.', 'hack-the-seo' ),
			),
			array(
				'target' => '[data-hts-tour="setup"]',
				'title'  => __( 'Start here', 'hack-the-seo' ),
				'text'   => __( 'Your starting point. It opens the setup wizard, then lists what is still worth doing, and disappears once there is nothing left.', 'hack-the-seo' ),
			),
			array(
				'target' => '#toplevel_page_hack-the-seo a[href*="page=htsfree-upgrade"]',
				'title'  => __( 'Go further with Ultra', 'hack-the-seo' ),
				'text'   => __( 'Semantic cocoons, AI articles, automatic internal linking and real Google data. The free plugin stays your technical base.', 'hack-the-seo' ),
			),
			array(
				'target' => '',
				'title'  => __( 'You are all set', 'hack-the-seo' ),
				'text'   => __( 'That is the tour. Explore at your own pace, and replay it anytime from the link at the bottom of this page.', 'hack-the-seo' ),
			),
		);
	}

	/** Vrai si on est sur l'écran Dashboard du plugin. */
	private function is_dashboard() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && false !== strpos( (string) $screen->id, 'page_hack-the-seo' ) && false === strpos( (string) $screen->id, 'htsfree-' );
	}

	/**
	 * Feuille du tour.
	 *
	 * Emise sur admin_enqueue_scripts et pas depuis render() : render()
	 * tourne sur admin_footer, or le coeur a deja imprime ses feuilles dans
	 * l'entete et ne reimprime jamais une poignee marquee « done ». Un
	 * wp_add_inline_style() appele si tard serait perdu sans un bruit.
	 *
	 * Contenu deplace mot pour mot depuis render().
	 *
	 * @return void
	 */
	public function styles() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->is_dashboard() ) {
			return;
		}
		$css = <<<'HTSCSS'
		.hts-tour-ov{position:fixed;inset:0;z-index:99998;background:rgba(15,23,42,.55);opacity:0;transition:opacity .2s;pointer-events:auto}
		.hts-tour-ov.on{opacity:1}
		.hts-tour-hl{position:absolute;z-index:99999;border-radius:12px;box-shadow:0 0 0 3px var(--hts-accent,#6366f1),0 0 0 9999px rgba(15,23,42,.55);transition:all .25s ease;pointer-events:none}
		.hts-tour-pop{position:absolute;z-index:100000;max-width:320px;background:#fff;border-radius:14px;box-shadow:0 18px 50px rgba(15,23,42,.28);padding:18px 20px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif}
		.hts-tour-pop h3{margin:0 0 6px;font-size:15px;font-weight:800;color:#101828;letter-spacing:-.01em}
		.hts-tour-pop p{margin:0 0 14px;font-size:13px;line-height:1.55;color:#475467}
		.hts-tour-foot{display:flex;align-items:center;justify-content:space-between;gap:10px}
		.hts-tour-count{font-size:11px;font-weight:700;color:#98a2b3}
		.hts-tour-btns{display:flex;align-items:center;gap:8px}
		.hts-tour-skip{background:none;border:none;font-size:12px;font-weight:600;color:#98a2b3;cursor:pointer;padding:6px 4px}
		.hts-tour-back{background:#fff;border:1px solid #d8dde6;border-radius:8px;font-size:12px;font-weight:600;color:#475467;cursor:pointer;padding:7px 13px}
		.hts-tour-next{background:var(--hts-accent,#6366f1);border:none;border-radius:8px;font-size:12px;font-weight:700;color:#fff;cursor:pointer;padding:7px 15px}
		.hts-tour-pop--center{position:fixed;top:50%;left:50%;transform:translate(-50%,-50%);max-width:380px}
HTSCSS;

		htsfree_inline_css( $css );
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->is_dashboard() ) {
			return;
		}
		// AUCUN auto-démarrage au premier chargement : la carte d'accueil est la
		// seule surface d'accueil. Le moteur est toujours rendu (le bouton du pied
		// de page appelle window.htsStartTour), mais il ne part de lui-même que
		// sur demande explicite via ?hts_tour=1.
		$hts_tour_flag = isset( $_GET['hts_tour'] ) ? sanitize_text_field( wp_unslash( $_GET['hts_tour'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture d'un simple drapeau UI, aucune action d'ecriture.
		$autostart     = ( '1' === $hts_tour_flag );
		$steps         = $this->steps();
		$data  = array(
			'steps'     => $steps,
			'autostart' => (bool) $autostart,
			'nonce'     => wp_create_nonce( self::NONCE ),
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'i18n'      => array(
				'next' => __( 'Next', 'hack-the-seo' ),
				'back' => __( 'Back', 'hack-the-seo' ),
				'skip' => __( 'Skip', 'hack-the-seo' ),
				'done' => __( 'Got it', 'hack-the-seo' ),
				'of'   => __( 'of', 'hack-the-seo' ),
			),
		);
		?>
		<?php
		$js = <<<'HTSJS'
		( function () {
			var D = /*__HTS_TOUR_DATA__*/;
			function ready( fn ) { if ( document.readyState !== 'loading' ) { fn(); } else { document.addEventListener( 'DOMContentLoaded', fn ); } }
			ready( function () {
				var steps = ( D.steps || [] ).filter( function ( s ) { return ! s.target || document.querySelector( s.target ); } );
				if ( ! steps.length ) { return; }
				var i = 0, ov, hl, pop;
				function persistSeen() {
					var fd = new FormData();
					fd.append( 'action', 'htsfree_tour_seen' );
					fd.append( 'nonce', D.nonce );
					fetch( D.ajax, { method: 'POST', body: fd, credentials: 'same-origin' } ).catch( function () {} );
				}
				function end() {
					if ( ov ) { ov.remove(); }
					if ( hl ) { hl.remove(); }
					if ( pop ) { pop.remove(); }
					ov = hl = pop = null;
					persistSeen();
				}
				function build() {
					ov = document.createElement( 'div' ); ov.className = 'hts-tour-ov';
					document.body.appendChild( ov );
					requestAnimationFrame( function () { ov.classList.add( 'on' ); } );
					hl = document.createElement( 'div' ); hl.className = 'hts-tour-hl'; hl.style.display = 'none';
					document.body.appendChild( hl );
					pop = document.createElement( 'div' ); pop.className = 'hts-tour-pop';
					document.body.appendChild( pop );
					ov.addEventListener( 'click', end );
				}
				function esc( t ) { var d = document.createElement( 'div' ); d.textContent = t; return d.innerHTML; }
				function show() {
					var s = steps[ i ], el = s.target ? document.querySelector( s.target ) : null;
					var last = i === steps.length - 1;
					if ( el ) {
						// v1.1.24 : a target inside a collapsed <details> is opened first; a target that still has no size
						// (admin menu hidden on phones) gets the centered bubble, without a frame.
						var dz = el.parentElement && el.parentElement.closest ? el.parentElement.closest( 'details' ) : null;
						if ( dz && ! dz.open ) { dz.open = true; }
						var rc = el.getBoundingClientRect();
						if ( ! rc.width && ! rc.height ) { el = null; }
					}
					// Réinitialise toute position inline laissée par une étape ciblée
					// précédente, sinon la classe --center (top/left:50%) est écrasée.
					pop.style.top = ''; pop.style.left = '';
					pop.className = 'hts-tour-pop' + ( el ? '' : ' hts-tour-pop--center' );
					if ( ! el ) { hl.style.display = 'none'; }
					pop.innerHTML = '<h3>' + esc( s.title ) + '</h3><p>' + esc( s.text ) + '</p>' +
						'<div class="hts-tour-foot"><span class="hts-tour-count">' + ( i + 1 ) + ' ' + esc( D.i18n.of ) + ' ' + steps.length + '</span>' +
						'<div class="hts-tour-btns">' +
						( last ? '' : '<button type="button" class="hts-tour-skip">' + esc( D.i18n.skip ) + '</button>' ) +
						( i > 0 ? '<button type="button" class="hts-tour-back">' + esc( D.i18n.back ) + '</button>' : '' ) +
						'<button type="button" class="hts-tour-next">' + esc( last ? D.i18n.done : D.i18n.next ) + '</button>' +
						'</div></div>';
					pop.querySelector( '.hts-tour-next' ).addEventListener( 'click', function () { if ( last ) { end(); } else { i++; show(); } } );
					var b = pop.querySelector( '.hts-tour-back' ); if ( b ) { b.addEventListener( 'click', function () { i--; show(); } ); }
					var sk = pop.querySelector( '.hts-tour-skip' ); if ( sk ) { sk.addEventListener( 'click', end ); }
					if ( el ) {
						el.scrollIntoView( { behavior: 'smooth', block: 'center' } );
						setTimeout( function () { place( el ); }, 260 );
					} else {
						hl.style.display = 'none';
					}
				}
				function place( el ) {
					var r = el.getBoundingClientRect(), pad = 6;
					hl.style.display = 'block';
					hl.style.top = ( window.scrollY + r.top - pad ) + 'px';
					hl.style.left = ( window.scrollX + r.left - pad ) + 'px';
					hl.style.width = ( r.width + pad * 2 ) + 'px';
					hl.style.height = ( r.height + pad * 2 ) + 'px';
					pop.className = 'hts-tour-pop';
					var pw = pop.offsetWidth || 320, ph = pop.offsetHeight || 160;
					var top = window.scrollY + r.bottom + 12, left = window.scrollX + r.left;
					if ( r.bottom + ph + 24 > window.innerHeight ) { top = window.scrollY + r.top - ph - 12; }
					if ( top < window.scrollY + 8 ) { top = window.scrollY + 8; }
					if ( left + pw > window.scrollX + window.innerWidth - 12 ) { left = window.scrollX + window.innerWidth - pw - 12; }
					if ( left < window.scrollX + 12 ) { left = window.scrollX + 12; }
					pop.style.top = top + 'px'; pop.style.left = left + 'px';
				}
				function start() { i = 0; build(); show(); }
				window.htsStartTour = start;
				window.addEventListener( 'resize', function () { if ( pop && steps[ i ] && steps[ i ].target ) { var el = document.querySelector( steps[ i ].target ); if ( el ) { place( el ); } } } );
				if ( D.autostart ) { setTimeout( start, 400 ); }
			} );
		} )();
HTSJS;

		htsfree_inline_js( strtr( $js, array( '/*__HTS_TOUR_DATA__*/' => wp_json_encode( $data ) ) ) );
		?>
		<?php
	}
}

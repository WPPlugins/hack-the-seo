<?php
/**
 * v1.1.19 — Avant la désactivation : prévenir, et donner les redirections.
 *
 * Mesuré : à la désactivation, toutes les adresses courtes (catégories sans /category/,
 * catégories produit sans /product-category/, fiches sans /product/) répondent 404, et les
 * redirections de l'extension s'arrêtent. Sur l'écran Extensions, le lien « Désactiver » de
 * l'extension ouvre d'abord une fenêtre qui le dit, chiffres à l'appui, et propose de
 * télécharger ces redirections au format .htaccess (Apache) ou pour l'extension Redirection.
 * Rien n'est écrit sur le serveur : le client colle ou importe lui-même le fichier.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Desactivation {

	const ACTION_EXPORT = 'htsfree_export_redirections';
	const ACTION_BILAN  = 'htsfree_bilan_desactivation';

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'script' ) );
		add_action( 'wp_ajax_' . self::ACTION_BILAN, array( __CLASS__, 'ajax_bilan' ) );
		add_action( 'admin_post_' . self::ACTION_EXPORT, array( __CLASS__, 'telecharger' ) );
	}

	/**
	 * Redirections ACTIVES de l'extension (module en marche).
	 *
	 * @return array[] array( source, cible, code, regex )
	 */
	private static function redirections() {
		if ( get_option( 'htsfree_module_redirects', '1' ) !== '1' || ! class_exists( 'HTSFree_Redirects' ) ) {
			return array();
		}
		global $wpdb;
		$table = $wpdb->prefix . HTSFree_Redirects::TABLE_RULES;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table (internal constant), no user input; read once for an export or a count.
		$rows = $wpdb->get_results( "SELECT source_url, target_url, redirect_type, is_regex FROM {$table} WHERE enabled = 1 ORDER BY id ASC", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( (string) $r['source_url'], (string) $r['target_url'], (int) $r['redirect_type'], (int) $r['is_regex'] );
		}
		return $out;
	}

	/**
	 * Adresses courtes servies par l'extension, avec l'adresse que WordPress servira sans elle.
	 *
	 * @param bool $avec_fiches Compter aussi les fiches produit (une par une).
	 * @return array[] array( chemin court, adresse longue )
	 */
	public static function adresses_courtes( $avec_fiches = true ) {
		if ( ! class_exists( 'HTSFree_Permalinks' ) ) {
			return array();
		}
		$module  = HTSFree_Permalinks::get_instance();
		$filtres = array(
			'category'    => array( 'htsfree_strip_category_base', 'filter_category' ),
			'post_tag'    => array( 'htsfree_strip_tag_base', 'filter_tag' ),
			'product_cat' => array( 'htsfree_woo_strip_category_base', 'filter_product_cat' ),
		);
		$out = array();
		foreach ( $filtres as $taxo => $f ) {
			if ( get_option( $f[0], '0' ) !== '1' || ! taxonomy_exists( $taxo ) ) {
				continue;
			}
			$termes = get_terms( array( 'taxonomy' => $taxo, 'hide_empty' => false, 'parent' => 0 ) );
			if ( is_wp_error( $termes ) ) {
				continue;
			}
			foreach ( $termes as $t ) {
				$court = get_term_link( $t );
				remove_filter( 'term_link', array( $module, $f[1] ), 10 );
				$long = get_term_link( $t );
				add_filter( 'term_link', array( $module, $f[1] ), 10, 3 );
				// Une adresse courte deja servie par une page ou un article n'est pas celle du terme :
				// la renvoyer vers le terme detournerait cette page une fois l'extension desactivee.
				if ( ! is_wp_error( $court ) && ! is_wp_error( $long ) && $court !== $long && ! url_to_postid( $court ) ) {
					$out[] = array( (string) wp_parse_url( $court, PHP_URL_PATH ), $long );
				}
			}
		}
		if ( $avec_fiches && get_option( 'htsfree_woo_strip_product_base', '0' ) === '1' && post_type_exists( 'product' ) ) {
			$ids = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1, 'no_found_rows' => true ) );
			foreach ( $ids as $id ) {
				$court = get_permalink( $id );
				remove_filter( 'post_type_link', array( $module, 'filter_product_link' ), 20 );
				$long = get_permalink( $id );
				add_filter( 'post_type_link', array( $module, 'filter_product_link' ), 20, 2 );
				if ( $court && $long && $court !== $long ) {
					$out[] = array( (string) wp_parse_url( $court, PHP_URL_PATH ), $long );
				}
			}
		}
		// Une adresse, une seule regle : la premiere est celle que le site sert aujourd'hui.
		$vus = array();
		foreach ( $out as $i => $c ) {
			if ( isset( $vus[ $c[0] ] ) ) {
				unset( $out[ $i ] );
			}
			$vus[ $c[0] ] = true;
		}
		return array_values( $out );
	}

	/** Écran Extensions seulement : le lien « Désactiver » passe par la fenêtre. */
	public static function script( $hook ) {
		if ( 'plugins.php' !== $hook || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$donnees = array(
			'plugin'  => plugin_basename( HTSFREE_FILE ),
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'action'  => self::ACTION_BILAN,
			'nonce'   => wp_create_nonce( self::ACTION_BILAN ),
			// Adresse brute (pas wp_nonce_url, qui encode « & » pour une page HTML) : le script y ajoute &format=.
			'export'  => add_query_arg( array( 'action' => self::ACTION_EXPORT, '_wpnonce' => wp_create_nonce( self::ACTION_EXPORT ) ), admin_url( 'admin-post.php' ) ),
			'textes'  => array(
				'titre'     => __( 'Before you deactivate Hack The SEO', 'hack-the-seo' ),
				/* translators: %d: number of short addresses. */
				'courtes'   => __( '%d short addresses (without /category/, /product-category/ or the product base) will answer “page not found”.', 'hack-the-seo' ),
				/* translators: %d: number of redirections. */
				'regles'    => __( 'Your %d redirections will stop working.', 'hack-the-seo' ),
				'conseil'   => __( 'Download them first, to keep them working without the plugin:', 'hack-the-seo' ),
				'htaccess'  => __( 'For .htaccess (Apache)', 'hack-the-seo' ),
				'csv'       => __( 'For the Redirection plugin (CSV)', 'hack-the-seo' ),
				'boucle'    => __( 'If you reactivate Hack The SEO later, remove these rules first: otherwise these addresses will loop.', 'hack-the-seo' ),
				'confirmer' => __( 'Deactivate anyway', 'hack-the-seo' ),
				'annuler'   => __( 'Cancel', 'hack-the-seo' ),
			),
		);
		wp_register_script( 'htsfree-desactivation', false, array(), HTSFREE_VERSION, true );
		wp_enqueue_script( 'htsfree-desactivation' );
		wp_add_inline_script( 'htsfree-desactivation', 'window.htsfreeDesactivation=' . wp_json_encode( $donnees ) . ';' . self::js() );
	}

	/** Compte, pour la fenêtre (appelé au clic, jamais au chargement de l'écran). */
	public static function ajax_bilan() {
		check_ajax_referer( self::ACTION_BILAN, 'nonce' );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( 'Permission denied' );
		}
		$fiches = 0;
		if ( get_option( 'htsfree_woo_strip_product_base', '0' ) === '1' ) {
			$r      = get_option( 'htsfree_fiches_courtes_rapport', array() );
			$fiches = is_array( $r ) && isset( $r['courtes'] ) ? (int) $r['courtes'] : 0;
		}
		wp_send_json_success(
			array(
				'courtes' => count( self::adresses_courtes( false ) ) + $fiches,
				'regles'  => count( self::redirections() ),
			)
		);
	}

	/** Téléchargement du fichier (.htaccess ou CSV de l'extension Redirection). */
	public static function telecharger() {
		check_admin_referer( self::ACTION_EXPORT );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'Permission denied', 'hack-the-seo' ) );
		}
		$format  = isset( $_GET['format'] ) && 'csv' === sanitize_key( wp_unslash( $_GET['format'] ) ) ? 'csv' : 'htaccess';
		$courtes = self::adresses_courtes( true );
		$regles  = self::redirections();
		$date    = gmdate( 'Y-m-d' );

		if ( 'csv' === $format ) {
			$lignes = array( 'source,target,regex,code' );
			foreach ( $courtes as $c ) {
				if ( self::propre( $c[0] ) && self::propre( $c[1] ) ) {
					$lignes[] = self::csv( array( rawurldecode( $c[0] ), $c[1], '0', '301' ) );
				}
			}
			foreach ( $regles as $r ) {
				if ( self::propre( $r[0] ) && self::propre( $r[1] ) ) {
					$lignes[] = self::csv( array( $r[0], 410 === $r[2] ? '' : $r[1], (string) $r[3], (string) $r[2] ) );
				}
			}
			$contenu = implode( "\n", $lignes ) . "\n";
			$nom     = 'hack-the-seo-redirections-' . $date . '.csv';
			$type    = 'text/csv';
		} else {
			$lignes   = array();
			$lignes[] = '# BEGIN Hack The SEO — ' . $date;
			$lignes[] = '# ' . __( 'Paste these lines at the top of your .htaccess file, above the “# BEGIN WordPress” line.', 'hack-the-seo' );
			$lignes[] = '# ' . __( 'If you reactivate Hack The SEO later, remove these rules first: otherwise these addresses will loop.', 'hack-the-seo' );
			$lignes[] = '<IfModule mod_alias.c>';
			if ( $courtes ) {
				$lignes[] = '# ' . __( 'Short addresses served by Hack The SEO', 'hack-the-seo' );
				foreach ( $courtes as $c ) {
					$cible = self::cible_apache( $c[1] );
					if ( self::propre( $c[0] ) && self::propre( $cible ) ) {
						$lignes[] = 'RedirectMatch 301 "^' . self::motif_exact( $c[0] ) . '$" "' . $cible . '"';
					}
				}
			}
			if ( $regles ) {
				$lignes[] = '# ' . __( 'Your redirections', 'hack-the-seo' );
				foreach ( $regles as $r ) {
					$cible = self::cible_apache( $r[1] );
					if ( ! self::propre( $r[0] ) || ! self::propre( $cible ) ) {
						continue;
					}
					$motif = $r[3] ? '(?i)' . $r[0] : '^' . self::motif_exact( $r[0] ) . '$';
					$cible = 410 === $r[2] ? '' : ' "' . $cible . '"';
					$lignes[] = 'RedirectMatch ' . $r[2] . ' "' . $motif . '"' . $cible;
				}
			}
			$lignes[] = '</IfModule>';
			$lignes[] = '# END Hack The SEO';
			$contenu  = implode( "\n", $lignes ) . "\n";
			$nom      = 'hack-the-seo-redirections-' . $date . '.htaccess.txt';
			$type     = 'text/plain';
		}

		nocache_headers();
		header( 'Content-Type: ' . $type . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $nom . '"' );
		echo $contenu; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text file download (.htaccess or CSV), not HTML; every value went through self::propre(), which rejects quotes and control characters.
		exit;
	}

	/** Refuse ce qui casserait le fichier : guillemets, retours à la ligne, caractères de contrôle. */
	private static function propre( $v ) {
		return ! preg_match( '/["\x00-\x1F\x7F]/', (string) $v );
	}

	/**
	 * Cible en clair : RedirectMatch encode lui-meme la cible. Mesure sur Apache 2.4 : une cible
	 * deja encodee (/product/%d1%81.../) sortait encodee deux fois (/product/%25d1%2581.../).
	 */
	private static function cible_apache( $cible ) {
		return false === strpos( (string) $cible, '%' ) ? (string) $cible : rawurldecode( (string) $cible );
	}

	/** Chemin exact, barre finale facultative, pour RedirectMatch. */
	private static function motif_exact( $chemin ) {
		$chemin = rawurldecode( (string) $chemin );
		return preg_quote( untrailingslashit( $chemin ), '"' ) . '/?';
	}

	private static function csv( array $champs ) {
		foreach ( $champs as $i => $v ) {
			$champs[ $i ] = '"' . str_replace( '"', '""', (string) $v ) . '"';
		}
		return implode( ',', $champs );
	}

	/** La fenêtre : construite par le DOM (textContent), aucun HTML injecté. */
	private static function js() {
		return <<<'JS'
(function(){
var D=window.htsfreeDesactivation;if(!D)return;
var sel='tr[data-plugin="'+D.plugin+'"] .deactivate a';
document.addEventListener('click',function(e){
  var a=e.target.closest?e.target.closest(sel):null;if(!a||a.dataset.htsOk)return;
  e.preventDefault();var href=a.href;
  var fd=new FormData();fd.append('action',D.action);fd.append('nonce',D.nonce);
  fetch(D.ajax,{method:'POST',credentials:'same-origin',body:fd}).then(function(r){return r.json();}).then(function(j){
    var c=j&&j.success?j.data:null;
    if(!c||(c.courtes+c.regles)===0){window.location.href=href;return;}
    fenetre(c,href);
  }).catch(function(){window.location.href=href;});
},true);
function el(t,s,txt){var n=document.createElement(t);if(s)n.style.cssText=s;if(txt)n.textContent=txt;return n;}
function fenetre(c,href){
  var T=D.textes,fond=el('div','position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:100000;display:flex;align-items:center;justify-content:center');
  var b=el('div','background:#fff;max-width:520px;width:92%;border-radius:10px;padding:22px 24px;box-shadow:0 10px 40px rgba(0,0,0,.25);font-size:14px;line-height:1.5');
  b.setAttribute('role','dialog');b.setAttribute('aria-modal','true');b.id='htsfree-desactivation';
  b.appendChild(el('h2','margin:0 0 12px;font-size:17px',T.titre));
  var ul=el('ul','margin:0 0 12px 18px;list-style:disc');
  if(c.courtes>0)ul.appendChild(el('li','',T.courtes.replace('%d',c.courtes)));
  if(c.regles>0)ul.appendChild(el('li','',T.regles.replace('%d',c.regles)));
  b.appendChild(ul);b.appendChild(el('p','margin:0 0 8px',T.conseil));
  var p=el('p','margin:0 0 12px;display:flex;gap:8px;flex-wrap:wrap');
  var h=el('a','',T.htaccess);h.className='button';h.href=D.export+'&format=htaccess';
  var v=el('a','',T.csv);v.className='button';v.href=D.export+'&format=csv';
  p.appendChild(h);p.appendChild(v);b.appendChild(p);
  b.appendChild(el('p','margin:0 0 16px;color:#8a4b00;font-size:13px',T.boucle));
  var z=el('p','margin:0;display:flex;gap:8px;justify-content:flex-end');
  var an=el('button','',T.annuler);an.type='button';an.className='button';
  var ok=el('a','',T.confirmer);ok.className='button button-primary';ok.href=href;ok.id='htsfree-desactiver-quand-meme';
  z.appendChild(an);z.appendChild(ok);b.appendChild(z);fond.appendChild(b);document.body.appendChild(fond);
  an.addEventListener('click',function(){fond.remove();});
  fond.addEventListener('click',function(e){if(e.target===fond)fond.remove();});
  an.focus();
}
})();
JS;
	}
}

HTSFree_Desactivation::init();

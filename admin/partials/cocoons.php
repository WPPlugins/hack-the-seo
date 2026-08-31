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
 * Hack The SEO - Écran « Cocoons » : GRILLE DE CARTES façon Cocon Commander payant.
 *
 * Partial de RENDU uniquement : la sous-page est déclarée par le loader
 * (slug `htsfree-cocoons` → hts_free_render_cocoons()). Aucun add_menu_page /
 * add_submenu_page ici.
 *
 * Refonte « désempilée » (verdict CEO 29/07 : une seule idée par zone, UNE
 * seule sollicitation commerciale sur toute la page) :
 *   A. HERO SOMBRE (coque payante .hts-hero + glow radial), sous-titre UNE
 *      phrase + 5 KPI : 4 chiffres RÉELS locaux (SSOT = _hts_global_score via
 *      HTS_Global_Score::get_distribution() + helper canonique
 *      hts_free_pages_under_50(), les MÊMES chiffres que le dashboard) + 1
 *      tuile « Groups detected » verrouillée Pro (cadenas, jamais un faux
 *      nombre, tuile NON cliquable : aucun lien commercial dans le hero).
 *   B. « Your content groups » DIRECTEMENT sous le hero : la seule valeur
 *      gratuite et concrète de l'écran vient en premier (vraies catégories,
 *      vrais scores locaux = la preuve que l'outil fonctionne).
 *   C. GRILLE 2 colonnes de cartes-catégorie (proxy honnête : 1 carte = 1 CATÉGORIE
 *      du site, on ne prétend jamais avoir « détecté un cocon »). Structure de carte
 *      = port EXACT de la carte payante (cocon-commander.php:1785-1860) : HEAD
 *      dégradé par score + glow + anneau HTS_DS::ring = VRAIE moyenne
 *      _hts_global_score des pages de la catégorie (count_ring neutre si non
 *      scorée) ; BODY 4 métriques : Pages = RÉEL net, Densité / Sans lien / Liens
 *      = moteur Pro → illustrations FIXES floutées .hts-free-blur5 + aria-hidden
 *      + voile « Pro preview » (jamais un faux chiffre lisible).
 *      « Non classé » (default_category) = DERNIÈRE carte discrète « À classer »
 *      (border dashed + opacity .7 + chip caution, exact payant NC), jamais en tête,
 *      jamais le pilier du graphe, non cliquable.
 *   D. GRAPHE RADIAL SVG server-side (géométrie exacte du renderer payant
 *      htsCCRenderGraph, INCHANGÉE) rendu sous la grille sur la plus grosse
 *      catégorie THÉMATIQUE. Chaque carte thématique est cliquable et re-rend le
 *      graphe pour SA catégorie : données 100 % réelles pré-collectées dans
 *      window._htsFreeGroups (JSON embarqué), JS client pur, zéro AJAX. Le free
 *      n'a pas de crawler de liens internes → TOUS les liens sont « proposés »
 *      (pointillés violets), jamais un faux « lien existant ».
 *   E. PROCESS EN 5 ÉTAPES allégé (Detection / Semantic grouping / Writing /
 *      Meshing / Continuous updates) : une phrase courte par étape, AUCUN badge
 *      de palier par carte, AUCUN bouton. Les paliers HONNÊTES tiennent sur UNE
 *      ligne discrète sous la grille : détection / regroupement / mises à jour
 *      continues = Pro, rédaction + maillage 1 clic = Ultra. AUCUNE promesse de
 *      résultat trafic/position (readme free + guideline wp.org).
 *   F. CTA FINAL UNIQUE « Build my cocoons » : carte DS propre, SANS flou,
 *      2 phrases, UN SEUL bouton d'upgrade = le seul lien commercial de la
 *      page. L'ancien pro_wall flouté, la barre de pills verrouillées, le
 *      tableau « By hand vs engine » et le glossaire sont SUPPRIMÉS
 *      (redondants : un empilement de décisions, plus une vitrine).
 *
 * Données 100 % LOCALES (0 SaaS, 0 compte) : catégories réelles (get_terms borné),
 * moyennes réelles _hts_global_score (UNE requête groupée préparée), vrais titres /
 * chemins / scores des posts. Cache transients hts_free_* 300 s.
 * Site vide (0 catégorie thématique) : empty_state + gabarits « Example », jamais
 * présentés comme des données réelles.
 *
 * Captures Eric optionnelles : si assets/images/cocoon-graph.png (resp.
 * cocoon-card.png) existe, elle remplace le SVG (resp. la grille).
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Garde explicite : cet écran est réservé aux administrateurs.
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

global $wpdb;

// CTA d'upgrade : page interne du plugin (le partial upgrade.php est livré).
$hts_cc_upgrade_url = admin_url( 'admin.php?page=htsfree-upgrade' );
$hts_cc_audit_url   = admin_url( 'admin.php?page=htsfree-audit' );

// Captures optionnelles fournies par Eric. Fallback = rendu PHP ci-dessous.
$hts_cc_has_graph_img = false;
$hts_cc_has_card_img  = false;
$hts_cc_graph_img_url = '';
$hts_cc_card_img_url  = '';
if ( defined( 'HTSFREE_PATH' ) && defined( 'HTSFREE_URL' ) ) {
	if ( file_exists( HTSFREE_PATH . 'assets/images/cocoon-graph.png' ) ) {
		$hts_cc_has_graph_img = true;
		$hts_cc_graph_img_url = HTSFREE_URL . 'assets/images/cocoon-graph.png';
	}
	if ( file_exists( HTSFREE_PATH . 'assets/images/cocoon-card.png' ) ) {
		$hts_cc_has_card_img = true;
		$hts_cc_card_img_url = HTSFREE_URL . 'assets/images/cocoon-card.png';
	}
}

/* -------------------------------------------------------------------------
 * Helpers locaux (guardés function_exists : aucun risque « Cannot redeclare »
 * si un autre partial les définit aussi).
 * ---------------------------------------------------------------------- */
if ( ! function_exists( 'htsfree_lock_svg' ) ) {
	/**
	 * Cadenas SVG (le catalogue HTS_DS::icon n'a pas de « lock »).
	 *
	 * @param int    $size  Taille px.
	 * @param string $color Couleur du trait.
	 * @return string
	 */
	function htsfree_lock_svg( $size, $color ) {
		return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr( $color ) . '" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0"><rect x="3" y="11" width="18" height="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>';
	}
}

if ( ! function_exists( 'htsfree_cocoon_entry' ) ) {
	/**
	 * Normalise un post en entrée d'aperçu cocon : vrai titre, vrai chemin,
	 * vrai SCORE DE VISIBILITÉ GLOBAL local `_hts_global_score` (SSOT
	 * HTS_Global_Score, le même score que le dashboard ; null si la page
	 * n'est pas scorée - jamais un chiffre inventé).
	 *
	 * @param WP_Post $post Post publié.
	 * @return array{title:string,path:string,score:int|null}
	 */
	function htsfree_cocoon_entry( $post ) {
		$raw   = get_post_meta( $post->ID, '_hts_global_score', true );
		$score = ( '' === $raw || false === $raw || null === $raw ) ? null : max( 0, min( 100, (int) $raw ) );
		$link  = get_permalink( $post );
		$path  = $link ? ( wp_parse_url( $link, PHP_URL_PATH ) ? wp_parse_url( $link, PHP_URL_PATH ) : '' ) : '';
		$title = get_the_title( $post );
		if ( '' === trim( (string) $title ) ) {
			$title = '#' . (int) $post->ID;
		}
		return array(
			'title' => (string) $title,
			'path'  => (string) $path,
			'score' => $score,
		);
	}
}

if ( ! function_exists( 'htsfree_cocoon_positions' ) ) {
	/**
	 * Layout elliptique du graphe : port EXACT du renderer payant
	 * htsCCRenderGraph (1 anneau si N ≤ 8, 2 anneaux si N ≤ 16 : anneau
	 * intérieur à 52 % du rayon, décalé d'un demi-pas angulaire).
	 *
	 * @param int   $ct Nombre de satellites (borné à 12 en amont).
	 * @param float $cx Centre X.
	 * @param float $cy Centre Y.
	 * @param float $rx Rayon elliptique X.
	 * @param float $ry Rayon elliptique Y.
	 * @return array[] Liste de [x, y].
	 */
	function htsfree_cocoon_positions( $ct, $cx, $cy, $rx, $ry ) {
		$pos = array();
		if ( $ct <= 0 ) {
			return $pos;
		}
		if ( $ct <= 8 ) {
			for ( $i = 0; $i < $ct; $i++ ) {
				$a     = -M_PI / 2 + ( 2 * M_PI * $i / $ct );
				$pos[] = array( $cx + cos( $a ) * $rx, $cy + sin( $a ) * $ry );
			}
			return $pos;
		}
		$inner = min( 6, (int) ceil( $ct * 0.4 ) );
		$outer = $ct - $inner;
		for ( $i = 0; $i < $inner; $i++ ) {
			$a     = -M_PI / 2 + ( 2 * M_PI * $i / $inner ) + ( M_PI / $inner );
			$pos[] = array( $cx + cos( $a ) * $rx * 0.52, $cy + sin( $a ) * $ry * 0.52 );
		}
		for ( $i = 0; $i < $outer; $i++ ) {
			$a     = -M_PI / 2 + ( 2 * M_PI * $i / $outer );
			$pos[] = array( $cx + cos( $a ) * $rx, $cy + sin( $a ) * $ry );
		}
		return $pos;
	}
}

if ( ! function_exists( 'htsfree_cocoon_sibling_pairs' ) ) {
	/**
	 * Paires « articles frères » (satellite ↔ satellite) du maillage secondaire.
	 *
	 * Le maillage réel du produit ne se limite pas à satellite → pilier : les
	 * pages d'un même cocon se lient AUSSI entre elles. On ne dessine pas le
	 * graphe complet (12 satellites = 66 traits = illisible) : chaque satellite
	 * est relié à ses DEUX voisins immédiats sur SON anneau, ce qui referme
	 * chaque anneau en polygone (N traits pour N nœuds au lieu de N(N-1)/2).
	 * Les anneaux sont ceux de hts_free_cocoon_positions() : un seul anneau si
	 * N ≤ 8, sinon anneau intérieur [0, $inner[ puis anneau extérieur.
	 *
	 * Un anneau de MOINS DE 3 nœuds ne produit RIEN : à 2 nœuds l'unique
	 * segment frère est le diamètre de l'ellipse, donc exactement colinéaire
	 * aux deux liens vers le pilier ET recouvert en son milieu par le disque
	 * opaque du pilier. Le trait serait invisible à 100 % : mieux vaut ne pas
	 * l'émettre du tout que d'annoncer en légende un trait qui n'existe pas.
	 *
	 * @param int $ct Nombre de satellites (borné à 12 en amont).
	 * @return array[] Liste de paires [index_a, index_b] (indices de positions).
	 */
	function htsfree_cocoon_sibling_pairs( $ct ) {
		$pairs = array();
		if ( $ct < 3 ) {
			return $pairs;
		}
		if ( $ct <= 8 ) {
			$rings = array( array( 0, $ct ) );
		} else {
			$inner = min( 6, (int) ceil( $ct * 0.4 ) );
			$rings = array( array( 0, $inner ), array( $inner, $ct - $inner ) );
		}
		foreach ( $rings as $ring ) {
			$off = $ring[0];
			$n   = $ring[1];
			// Anneau dégénéré (0, 1 ou 2 nœuds) : aucun maillage lisible.
			if ( $n < 3 ) {
				continue;
			}
			for ( $k = 0; $k < $n; $k++ ) {
				$pairs[] = array( $off + $k, $off + ( ( $k + 1 ) % $n ) );
			}
		}
		return $pairs;
	}
}

if ( ! function_exists( 'htsfree_cocoon_point_seg_dist' ) ) {
	/**
	 * Distance d'un point à un SEGMENT (pas à la droite qui le porte).
	 *
	 * Sert de garde-fou géométrique au maillage : tout segment frère qui frôle
	 * le centre du pilier passerait sous le disque opaque du pilier et serait
	 * invisible. Porté à l'identique en JS (htsFreeSegDist) : les deux moteurs
	 * de rendu doivent écarter exactement les mêmes segments.
	 *
	 * @param float $px Point X.
	 * @param float $py Point Y.
	 * @param float $x1 Extrémité A du segment, X.
	 * @param float $y1 Extrémité A du segment, Y.
	 * @param float $x2 Extrémité B du segment, X.
	 * @param float $y2 Extrémité B du segment, Y.
	 * @return float Distance en unités du viewBox.
	 */
	function htsfree_cocoon_point_seg_dist( $px, $py, $x1, $y1, $x2, $y2 ) {
		$vx = $x2 - $x1;
		$vy = $y2 - $y1;
		$l2 = ( $vx * $vx ) + ( $vy * $vy );
		if ( $l2 <= 0 ) {
			return sqrt( ( ( $px - $x1 ) * ( $px - $x1 ) ) + ( ( $py - $y1 ) * ( $py - $y1 ) ) );
		}
		$t = ( ( ( $px - $x1 ) * $vx ) + ( ( $py - $y1 ) * $vy ) ) / $l2;
		if ( $t < 0 ) {
			$t = 0;
		}
		if ( $t > 1 ) {
			$t = 1;
		}
		$dx = $px - ( $x1 + ( $t * $vx ) );
		$dy = $py - ( $y1 + ( $t * $vy ) );
		return sqrt( ( $dx * $dx ) + ( $dy * $dy ) );
	}
}

if ( ! function_exists( 'htsfree_cocoon_score_color' ) ) {
	/**
	 * Couleur d'un nœud selon le VRAI score (seuils du payant : 75 / 50).
	 * Sans score local : accent neutre (même règle que le payant, jamais un
	 * faux chiffre).
	 *
	 * @param int|null $score Score 0-100 ou null.
	 * @return string Variable CSS.
	 */
	function htsfree_cocoon_score_color( $score ) {
		if ( null === $score ) {
			return 'var(--hts-accent)';
		}
		if ( $score >= 75 ) {
			return 'var(--hts-success)';
		}
		if ( $score >= 50 ) {
			return 'var(--hts-caution)';
		}
		return 'var(--hts-danger)';
	}
}

if ( ! function_exists( 'htsfree_cocoon_groups' ) ) {
	/**
	 * COLLECTEUR des cartes-catégorie (SSOT de la grille, cache 300 s).
	 *
	 * Proxy honnête du free : « 1 groupe = 1 CATÉGORIE du site » (get_terms
	 * orderby count, borné à 12). On ne prétend jamais avoir « détecté un
	 * cocon » : on montre les regroupements éditoriaux que WordPress connaît.
	 *
	 * - `cats` : catégories THÉMATIQUES (default_category EXCLUE), ordonnées
	 *   par nb réel de posts publiés DESC. Chacune : term_id, name, path,
	 *   pages (RÉEL, posts publiés), scored, avg (moyenne RÉELLE
	 *   _hts_global_score des posts scorés | null), sats (≤ 12 entrées
	 *   réelles titre/chemin/score via hts_free_cocoon_entry()).
	 * - `nc` : la catégorie par défaut (« Non classé ») SI elle a ≥ 1 post
	 *   publié - rendue en DERNIÈRE carte discrète « À classer », jamais en
	 *   tête, jamais pilier du graphe.
	 *
	 * UNE requête groupée préparée pour pages/scored/avg (pas de N+1), puis
	 * 1 get_posts borné (12) par catégorie thématique pour les satellites.
	 *
	 * @return array{cats:array[],nc:array|null}
	 */
	function htsfree_cocoon_groups() {
		$cached = get_transient( 'htsfree_cocoon_groups_v1' );
		if ( is_array( $cached ) && isset( $cached['cats'] ) ) {
			return $cached;
		}
		global $wpdb;

		$out = array(
			'cats' => array(),
			'nc'   => null,
		);

		/*
		 * « Non classé » n'est PAS une catégorie thématique : elle ne doit jamais
		 * illustrer un cocon. Mais get_option( 'default_category' ) ne connaît
		 * qu'UN SEUL identifiant, alors que Polylang et WPML créent une catégorie
		 * par défaut PAR LANGUE, chacune avec son propre term_id.
		 *
		 * Sans les lignes ci-dessous, la « Non classé » traduite (slug typique :
		 * non-classe-fr) était prise pour une vraie catégorie ; comme c'est
		 * souvent la plus fournie du site, elle passait EN TÊTE et devenait
		 * l'exemple de cocon qui pilote le graphe. Constaté en QA sur un site
		 * Polylang réel.
		 */
		$default_cat  = (int) get_option( 'default_category' );
		$default_cats = array( $default_cat );

		if ( $default_cat && function_exists( 'pll_get_term_translations' ) ) {
			$default_cats = array_merge(
				$default_cats,
				array_map( 'intval', (array) pll_get_term_translations( $default_cat ) )
			);
		}
		if ( $default_cat && defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$hts_cc_wpml_langs = apply_filters( 'wpml_active_languages', null, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre appartenant a WPML : son nom est fixe par WPML, le prefixer reviendrait a appeler un filtre qui n'existe pas.
			if ( is_array( $hts_cc_wpml_langs ) ) {
				foreach ( array_keys( $hts_cc_wpml_langs ) as $hts_cc_wpml_code ) {
					$hts_cc_wpml_tid = apply_filters( 'wpml_object_id', $default_cat, 'category', false, $hts_cc_wpml_code ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre appartenant a WPML : nom impose par WPML.
					if ( $hts_cc_wpml_tid ) {
						$default_cats[] = (int) $hts_cc_wpml_tid;
					}
				}
			}
		}
		$default_cats = array_values( array_unique( array_filter( $default_cats ) ) );
		/** Échappatoire : permet d'écarter d'autres fourre-tout (« Divers », « Actualités »...). */
		$default_cats = array_map( 'intval', (array) apply_filters( 'htsfree_uncategorized_ids', $default_cats ) );

		// Slug de la catégorie par défaut, base du filet de sécurité ci-dessous.
		$hts_cc_def_term = $default_cat ? get_term( $default_cat, 'category' ) : null;
		$hts_cc_def_slug = ( $hts_cc_def_term && ! is_wp_error( $hts_cc_def_term ) ) ? (string) $hts_cc_def_term->slug : '';

		$terms       = get_terms(
			array(
				'taxonomy'   => 'category',
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => 12,
				'hide_empty' => true,
			)
		);
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			$terms = array();
		}

		$by_id = array();
		foreach ( $terms as $t ) {
			$by_id[ (int) $t->term_id ] = $t;
		}
		// La catégorie par défaut est interrogée MÊME hors top 12 (carte NC à part).
		if ( $default_cat > 0 && ! isset( $by_id[ $default_cat ] ) ) {
			$dt = get_term( $default_cat, 'category' );
			if ( $dt && ! is_wp_error( $dt ) && (int) $dt->count > 0 ) {
				$by_id[ $default_cat ] = $dt;
			}
		}

		if ( empty( $by_id ) ) {
			set_transient( 'htsfree_cocoon_groups_v1', $out, 300 );
			return $out;
		}

		$ids = array_map( 'intval', array_keys( $by_id ) );
		$ph  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// Moyennes RÉELLES _hts_global_score par catégorie, UNE requête groupée
		// bornée (top 12 + default). `pages` = posts PUBLIÉS réels (plus honnête
		// que term->count qui peut inclure d'autres statuts).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core join over WordPress tables; the interpolated {$wpdb->...} names and {$ph} placeholder list are internal, all user values are bound via $wpdb->prepare(), and this bounded preview query has no core API and needs no row cache.
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$ph} is a fixed list of %d placeholders; values are bound below.
			"SELECT tt.term_id AS tid,
			        COUNT(DISTINCT p.ID) AS pages,
			        SUM(CASE WHEN pm.meta_value <> '' THEN 1 ELSE 0 END) AS scored,
			        ROUND(AVG(CASE WHEN pm.meta_value <> '' THEN CAST(pm.meta_value AS UNSIGNED) END)) AS avg_score
			 FROM {$wpdb->term_relationships} tr
			 JOIN {$wpdb->term_taxonomy} tt
			      ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'category'
			 JOIN {$wpdb->posts} p
			      ON p.ID = tr.object_id AND p.post_status = 'publish' AND p.post_type = 'post'
			 LEFT JOIN {$wpdb->postmeta} pm
			      ON pm.post_id = p.ID AND pm.meta_key = %s
			 WHERE tt.term_id IN ({$ph})
			 GROUP BY tt.term_id",
			array_merge( array( '_hts_global_score' ), $ids )
		) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$stats = array();
		foreach ( (array) $rows as $r ) {
			$stats[ (int) $r->tid ] = array(
				'pages'  => (int) $r->pages,
				'scored' => (int) $r->scored,
				'avg'    => ( null === $r->avg_score || (int) $r->scored < 1 ) ? null : max( 0, min( 100, (int) $r->avg_score ) ),
			);
		}

		$cats = array();
		foreach ( $by_id as $tid => $term ) {
			if ( ! isset( $stats[ $tid ] ) || $stats[ $tid ]['pages'] < 1 ) {
				continue;
			}
			$tl   = get_term_link( $term );
			$path = ( ! is_wp_error( $tl ) && $tl && wp_parse_url( $tl, PHP_URL_PATH ) ) ? wp_parse_url( $tl, PHP_URL_PATH ) : '';
			$item = array(
				'term_id' => (int) $tid,
				'name'    => (string) $term->name,
				'path'    => (string) $path,
				'pages'   => $stats[ $tid ]['pages'],
				'scored'  => $stats[ $tid ]['scored'],
				'avg'     => $stats[ $tid ]['avg'],
				'sats'    => array(),
			);
			// Filet de sécurité : quand la traduction n'est PAS liée proprement au
			// terme d'origine (import, création manuelle), l'API du plugin
			// multilingue ne la renvoie pas. Polylang et WPML nomment alors le
			// slug « base-de-la-categorie-par-defaut » + suffixe de langue
			// (non-classe-fr, uncategorized-es). Motif volontairement étroit :
			// une vraie catégorie thématique ne porte pas ce slug.
			$hts_cc_is_nc = in_array( $tid, $default_cats, true );
			if ( ! $hts_cc_is_nc && '' !== $hts_cc_def_slug && ! empty( $term->slug ) ) {
				$hts_cc_is_nc = (bool) preg_match(
					'/^' . preg_quote( $hts_cc_def_slug, '/' ) . '-[a-z]{2}(?:[_-][a-z]{2})?$/i',
					(string) $term->slug
				);
			}
			if ( $hts_cc_is_nc ) {
				// « Non classé » : carte discrète en fin de grille, PAS de
				// satellites (elle ne pilote jamais le graphe), PAS d'anneau score.
				// Site multilingue : il en existe une par langue, on garde la plus
				// fournie pour que la carte « À classer » reste parlante.
				if ( null === $out['nc'] || $item['pages'] > $out['nc']['pages'] ) {
					$out['nc'] = $item;
				}
				continue;
			}
			$cats[] = $item;
		}

		// Réordonner par pages réelles DESC (GROUP BY ne garantit pas l'ordre).
		usort(
			$cats,
			function ( $a, $b ) {
				return $b['pages'] - $a['pages'];
			}
		);
		$cats = array_slice( $cats, 0, 12 );

		// Satellites RÉELS (≤ 12) de chaque catégorie thématique : le graphe
		// par-carte est pré-collecté ici (zéro AJAX au clic).
		foreach ( $cats as $k => $cat ) {
			$posts = get_posts(
				array(
					'numberposts'      => 12,
					'category'         => (int) $cat['term_id'],
					'post_type'        => 'post',
					'post_status'      => 'publish',
					'suppress_filters' => false,
				)
			);
			foreach ( $posts as $p ) {
				$cats[ $k ]['sats'][] = htsfree_cocoon_entry( $p );
			}
		}

		$out['cats'] = $cats;
		set_transient( 'htsfree_cocoon_groups_v1', $out, 300 );
		return $out;
	}
}

if ( ! function_exists( 'htsfree_cocoon_card_metrics' ) ) {
	/**
	 * Rangée BODY des 4 métriques de carte (port exact du payant) :
	 * Densité / Sans lien / Liens = moteur Pro → illustrations FIXES (34% / 1 /
	 * 12, jamais une fausse variation par catégorie) floutées .hts-free-blur5 +
	 * aria-hidden="true" + voile « Pro preview » (illisibles humain ET lecteur
	 * d'écran : personne ne peut les prendre pour des données). Pages = RÉEL net.
	 *
	 * @param int $pages Nombre réel de posts publiés de la catégorie.
	 * @return string HTML.
	 */
	function htsfree_cocoon_card_metrics( $pages ) {
		$h  = '<div style="display:flex;position:relative">';
		$h .= '<div style="flex:1;text-align:center;padding:6px 0;position:relative">'
			. '<div style="font-size:16px;font-weight:700;color:var(--hts-text)"><span class="hts-free-blur5" aria-hidden="true">34%</span></div>'
			. '<div style="font-size:10px;color:var(--hts-text-3);margin-top:2px">' . esc_html__( 'Density', 'hack-the-seo' ) . '</div></div>';
		$h .= '<div style="flex:1;text-align:center;padding:6px 0;position:relative">'
			. '<div style="position:absolute;left:0;top:6px;bottom:6px;width:1px;background:var(--hts-border-sub)"></div>'
			. '<div style="font-size:16px;font-weight:700;color:var(--hts-danger)"><span class="hts-free-blur5" aria-hidden="true">1</span></div>'
			. '<div style="font-size:10px;color:var(--hts-text-3);margin-top:2px">' . esc_html__( 'Without link', 'hack-the-seo' ) . '</div></div>';
		$h .= '<div style="flex:1;text-align:center;padding:6px 0;position:relative">'
			. '<div style="position:absolute;left:0;top:6px;bottom:6px;width:1px;background:var(--hts-border-sub)"></div>'
			. '<div style="font-size:16px;font-weight:700;color:var(--hts-text)"><span class="hts-free-blur5" aria-hidden="true">12</span></div>'
			. '<div style="font-size:10px;color:var(--hts-text-3);margin-top:2px">' . esc_html__( 'Links', 'hack-the-seo' ) . '</div></div>';
		$h .= '<div style="flex:1;text-align:center;padding:6px 0;position:relative">'
			. '<div style="position:absolute;left:0;top:6px;bottom:6px;width:1px;background:var(--hts-border-sub)"></div>'
			. '<div style="font-size:16px;font-weight:700;color:var(--hts-text)">' . (int) $pages . '</div>'
			. '<div style="font-size:10px;color:var(--hts-text-3);margin-top:2px">' . esc_html__( 'Pages', 'hack-the-seo' ) . '</div></div>';
		// Voile honnête sur les 3 cellules moteur (75 % gauche).
		$h .= '<div style="position:absolute;left:0;top:0;bottom:14px;width:75%;display:flex;align-items:center;justify-content:center;pointer-events:none">'
			. '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:12px;background:var(--hts-bg);border:1px solid var(--hts-geo-border);font-size:9px;font-weight:700;color:var(--hts-geo-text);box-shadow:0 1px 4px rgba(0,0,0,.08)">'
			. htsfree_lock_svg( 10, 'var(--hts-geo-text)' )
			. esc_html__( 'Pro preview', 'hack-the-seo' )
			. '</span></div>';
		$h .= '</div>';
		$h .= '<div style="margin-top:8px;padding:6px 10px;border-radius:8px;background:var(--hts-geo-soft);font-size:10px;color:var(--hts-geo-text);line-height:1.45;display:flex;gap:6px;align-items:flex-start">'
			. '<span style="flex-shrink:0;margin-top:1px">' . HTSFree_DS::icon( 'info', 11, 'var(--hts-geo-text)' ) . '</span>'
			. '<span>' . esc_html__( 'Density and link metrics are measured by the Pro engine. Ultra inserts the links for you, in one click.', 'hack-the-seo' ) . '</span></div>';
		return $h;
	}
}

/* -------------------------------------------------------------------------
 * KPI HERO - SSOT canonique _hts_global_score : mêmes helpers, donc mêmes
 * chiffres que le dashboard (HTS_Global_Score::get_distribution() +
 * hts_free_pages_under_50()). Cache 300 s.
 * ---------------------------------------------------------------------- */
$hts_cc_kpis = get_transient( 'htsfree_cocoon_kpis_v2' );
if ( ! is_array( $hts_cc_kpis ) ) {
	$hts_cc_kpis = array(
		'scored'    => 0,
		'avg'       => 0,
		'published' => 0,
	);
	if ( class_exists( 'HTSFree_Global_Score' ) ) {
		$hts_cc_gs   = new HTSFree_Global_Score();
		$hts_cc_dist = $hts_cc_gs->get_distribution();
		$hts_cc_kpis['scored']    = (int) ( $hts_cc_dist['scored'] ?? 0 );
		$hts_cc_kpis['avg']       = (int) ( $hts_cc_dist['average'] ?? 0 );
		$hts_cc_kpis['published'] = (int) ( $hts_cc_dist['total'] ?? 0 );
	}
	set_transient( 'htsfree_cocoon_kpis_v2', $hts_cc_kpis, 300 );
}

$hts_cc_scored    = (int) $hts_cc_kpis['scored'];
$hts_cc_avg       = (int) $hts_cc_kpis['avg'];
$hts_cc_published = (int) $hts_cc_kpis['published'];
// « Pages below 50 » : helper canonique partagé (transient propre 300 s) =
// exactement le même chiffre que le dashboard et l'écran Actions.
$hts_cc_low      = function_exists( 'htsfree_pages_under_50' ) ? htsfree_pages_under_50() : 0;
$hts_cc_scan_pct = $hts_cc_published > 0 ? (int) round( 100 * $hts_cc_scored / $hts_cc_published ) : 0;

/* -------------------------------------------------------------------------
 * GRILLE - catégories réelles + carte NC, collecteur SSOT (cache 300 s).
 * ---------------------------------------------------------------------- */
$hts_cc_groups = htsfree_cocoon_groups();
$hts_cc_cats   = is_array( $hts_cc_groups['cats'] ) ? $hts_cc_groups['cats'] : array();
$hts_cc_nc     = ( isset( $hts_cc_groups['nc'] ) && is_array( $hts_cc_groups['nc'] ) ) ? $hts_cc_groups['nc'] : null;

/* -------------------------------------------------------------------------
 * ÉTAT VIDE - aucune catégorie thématique : empty_state + gabarits génériques
 * étiquetés « Example » (jamais présentés comme des données réelles).
 * ---------------------------------------------------------------------- */
$hts_cc_demo = empty( $hts_cc_cats );
if ( $hts_cc_demo ) {
	$hts_cc_cats = array(
		array(
			'term_id' => 0,
			'name'    => __( 'Your main topic', 'hack-the-seo' ),
			'path'    => '',
			'pages'   => 6,
			'scored'  => 6,
			'avg'     => 70,
			'sats'    => array(
				array( 'title' => __( 'Your services', 'hack-the-seo' ), 'path' => '', 'score' => 88 ),
				array( 'title' => __( 'Your guides', 'hack-the-seo' ), 'path' => '', 'score' => 64 ),
				array( 'title' => __( 'Your FAQ', 'hack-the-seo' ), 'path' => '', 'score' => 47 ),
				array( 'title' => __( 'Your case studies', 'hack-the-seo' ), 'path' => '', 'score' => 79 ),
				array( 'title' => __( 'Your pricing page', 'hack-the-seo' ), 'path' => '', 'score' => 58 ),
			),
		),
	);
}

/* -------------------------------------------------------------------------
 * PILIER DU GRAPHE - toujours la plus grosse catégorie THÉMATIQUE (jamais
 * « Non classé »). Pilier sans score → bulle violette « Pillar » (convention
 * payante), satellites = vrais titres + vrais scores.
 * ---------------------------------------------------------------------- */
$hts_cc_first  = $hts_cc_cats[0];
$hts_cc_pillar = array(
	'title' => (string) $hts_cc_first['name'],
	'path'  => (string) $hts_cc_first['path'],
	'score' => $hts_cc_demo ? 82 : null,
);
$hts_cc_sats  = array_slice( (array) $hts_cc_first['sats'], 0, 12 );
$hts_cc_total = max( (int) $hts_cc_first['pages'], count( $hts_cc_sats ) );

$hts_cc_unscored = 0;
foreach ( $hts_cc_sats as $hts_cc_e ) {
	if ( null === $hts_cc_e['score'] ) {
		$hts_cc_unscored++;
	}
}

/* -------------------------------------------------------------------------
 * PAYLOAD JS - graphe par carte : données 100 % réelles pré-collectées
 * (window._htsFreeGroups), JS client pur, zéro AJAX. Tous les liens restent
 * « proposés » quelle que soit la catégorie (pas de crawler de liens en free).
 * ---------------------------------------------------------------------- */
$hts_cc_js_groups = array();
if ( ! $hts_cc_demo ) {
	foreach ( $hts_cc_cats as $hts_cc_c ) {
		if ( empty( $hts_cc_c['sats'] ) ) {
			continue;
		}
		$hts_cc_c_sats     = array_slice( $hts_cc_c['sats'], 0, 12 );
		$hts_cc_c_unscored = 0;
		$hts_cc_js_sats    = array();
		foreach ( $hts_cc_c_sats as $hts_cc_s ) {
			if ( null === $hts_cc_s['score'] ) {
				$hts_cc_c_unscored++;
			}
			$hts_cc_js_sats[] = array(
				't' => (string) $hts_cc_s['title'],
				's' => $hts_cc_s['score'],
			);
		}
		$hts_cc_js_groups[ (string) $hts_cc_c['term_id'] ] = array(
			'name'       => (string) $hts_cc_c['name'],
			'pagesLabel' => sprintf(
				/* translators: %s: real number of published posts in the category. */
				_n( '%s page', '%s pages', (int) $hts_cc_c['pages'], 'hack-the-seo' ),
				number_format_i18n( (int) $hts_cc_c['pages'] )
			),
			'sats'       => $hts_cc_js_sats,
			'unscored'   => $hts_cc_c_unscored,
		);
	}
}
$hts_cc_js_payload = array(
	'groups' => $hts_cc_js_groups,
	'i18n'   => array(
		'pillar'    => __( 'Pillar', 'hack-the-seo' ),
		'notScored' => __( 'Not scored yet', 'hack-the-seo' ),
		'proposed'  => __( 'Proposed link (Pro)', 'hack-the-seo' ),
		/* translators: map legend entry for the illustrative page-to-page mesh. Keep the translation under 18 characters: the legend sits on a fixed 820-unit-wide map and a longer label is cut off by the right edge. */
		'mesh'      => __( 'Example mesh (Pro)', 'hack-the-seo' ),
		// Deux aria-labels : le maillage est conditionnel, la description
		// accessible ne doit pas promettre un trait qui n'est pas dessiné.
		'aria'      => __( 'Cocoon graph preview: one pillar and its satellite pages, with proposed internal links from each page to the pillar', 'hack-the-seo' ),
		'ariaMesh'  => __( 'Cocoon graph preview: one pillar and its satellite pages, with proposed internal links from each page to the pillar and an example mesh between the pages themselves', 'hack-the-seo' ),
	),
);
?>

<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
// Nowdoc et non tampon de sortie : wordpress.org exige que tout tampon ouvert
// soit referme dans la meme portee de fonction. Aucun tampon ici.
$hts_cc_inline_css = <<<'HTSCSS'
@media (max-width: 782px) {
	.hts-cc-kpis  { grid-template-columns: 1fr 1fr !important; }
}
/* Grille de cartes-catégorie : mêmes règles que le payant (.hts-cocon-grid). */
.hts-cocon-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}
@media(max-width:900px){.hts-cocon-grid{grid-template-columns:1fr}}
/* Flou « démo / aperçu Pro » : chiffres jamais présentés comme réels. */
.hts-free-blur5{filter:blur(5px);-webkit-user-select:none;user-select:none;pointer-events:none}
/* Carte active = catégorie affichée dans le graphe. */
.hts-free-card-active{outline:2px solid var(--hts-geo);outline-offset:2px}
HTSCSS;
htsfree_inline_css( $hts_cc_inline_css );
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>

<?php // ═══ BLOC A : HERO SOMBRE (coque payante) + 5 KPI honnêtes ═══ ?>
<div class="hts-hero" style="position:relative;overflow:hidden;margin-bottom:24px">
	<div style="position:absolute;top:-30px;right:-30px;width:180px;height:180px;border-radius:50%;background:radial-gradient(circle,rgba(99,102,241,.08) 0%,transparent 70%);pointer-events:none"></div>
	<div style="position:relative;z-index:1">
		<h1 class="hts-hero__title"><?php esc_html_e( 'Semantic cocoons', 'hack-the-seo' ); ?></h1>
		<p class="hts-hero__sub"><?php esc_html_e( 'A semantic cocoon is a set of pages on one topic, linked together around a pillar page.', 'hack-the-seo' ); ?></p>

		<div class="hts-cc-kpis" style="display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin-top:20px">
			<div style="text-align:center;padding:10px 8px;border-radius:10px;background:rgba(255,255,255,.04)">
				<div style="font-size:20px;font-weight:800;color:#fff"><?php echo $hts_cc_scored > 0 ? (int) $hts_cc_scored : '&mdash;'; ?></div>
				<div style="font-size:9px;color:rgba(255,255,255,.35);font-weight:600;text-transform:uppercase;margin-top:2px"><?php esc_html_e( 'Pages analyzed', 'hack-the-seo' ); ?></div>
			</div>
			<div style="text-align:center;padding:10px 8px;border-radius:10px;background:rgba(255,255,255,.04)">
				<div style="font-size:20px;font-weight:800;color:<?php echo $hts_cc_scored > 0 ? esc_attr( htsfree_cocoon_score_color( $hts_cc_avg ) ) : '#fff'; ?>"><?php echo $hts_cc_scored > 0 ? (int) $hts_cc_avg . '/100' : '&mdash;'; ?></div>
				<div style="font-size:9px;color:rgba(255,255,255,.35);font-weight:600;text-transform:uppercase;margin-top:2px"><?php esc_html_e( 'Avg content score', 'hack-the-seo' ); ?></div>
			</div>
			<div style="text-align:center;padding:10px 8px;border-radius:10px;background:rgba(255,255,255,.04)">
				<div style="font-size:20px;font-weight:800;color:<?php echo ( $hts_cc_scored > 0 && $hts_cc_low > 0 ) ? 'var(--hts-caution)' : '#fff'; ?>"><?php echo $hts_cc_scored > 0 ? (int) $hts_cc_low : '&mdash;'; ?></div>
				<div style="font-size:9px;color:rgba(255,255,255,.35);font-weight:600;text-transform:uppercase;margin-top:2px"><?php esc_html_e( 'Pages below 50', 'hack-the-seo' ); ?></div>
			</div>
			<div style="text-align:center;padding:10px 8px;border-radius:10px;background:rgba(255,255,255,.04)">
				<div style="font-size:20px;font-weight:800;color:#fff"><?php echo $hts_cc_demo ? 0 : count( $hts_cc_cats ); ?></div>
				<div style="font-size:9px;color:rgba(255,255,255,.35);font-weight:600;text-transform:uppercase;margin-top:2px"><?php esc_html_e( 'Categories', 'hack-the-seo' ); ?></div>
			</div>
			<?php // Tuile verrouillée NON cliquable : zéro lien commercial dans le hero. ?>
			<div style="text-align:center;padding:10px 8px;border-radius:10px;background:rgba(255,255,255,.04);border:1px dashed rgba(255,255,255,.14)" title="<?php esc_attr_e( 'Semantic group detection runs on the Pro engine.', 'hack-the-seo' ); ?>">
				<div style="display:flex;align-items:center;justify-content:center;gap:6px;height:26px">
					<?php HTSFree_DS::out( htsfree_lock_svg( 15, 'rgba(255,255,255,.75)' ) ); ?>
					<span style="font-size:12px;font-weight:800;color:rgba(255,255,255,.75);letter-spacing:.04em">PRO</span>
				</div>
				<div style="font-size:9px;color:rgba(255,255,255,.35);font-weight:600;text-transform:uppercase;margin-top:2px"><?php esc_html_e( 'Groups detected', 'hack-the-seo' ); ?></div>
			</div>
		</div>

		<?php // Barre d'analyse (façon payant) : état RÉEL du scoring local. ?>
		<div style="display:flex;align-items:center;gap:12px;margin-top:16px;flex-wrap:wrap">
			<?php if ( $hts_cc_scored > 0 ) : ?>
				<span style="font-size:11px;color:rgba(255,255,255,.4)">
					<?php
					printf(
						/* translators: 1: number of scored pages, 2: number of published pages. */
						esc_html__( 'Local analysis: %1$s of %2$s published pages scored', 'hack-the-seo' ),
						esc_html( number_format_i18n( $hts_cc_scored ) ),
						esc_html( number_format_i18n( $hts_cc_published ) )
					);
					?>
				</span>
				<div style="flex:1;height:4px;border-radius:2px;background:rgba(255,255,255,.06);max-width:200px"><div style="width:<?php echo (int) min( 100, $hts_cc_scan_pct ); ?>%;height:100%;border-radius:2px;background:var(--hts-success)"></div></div>
			<?php else : ?>
				<span style="font-size:11px;color:rgba(255,255,255,.4)"><?php esc_html_e( 'No page scored yet. Run the free site audit to fill this screen with your real scores.', 'hack-the-seo' ); ?></span>
				<a href="<?php echo esc_url( $hts_cc_audit_url ); ?>" style="font-size:11px;font-weight:600;color:#8ab6ff;text-decoration:underline"><?php esc_html_e( 'Open the site audit', 'hack-the-seo' ); ?></a>
			<?php endif; ?>
		</div>
	</div>
</div>

<?php // ═══ BLOC B : « Your content groups » - la valeur gratuite et concrète
      // vient en premier, directement sous le hero (vraies catégories, vraies
      // pages, vrais scores locaux : la preuve que l'outil fonctionne). ═══ ?>
<?php HTSFree_DS::out( HTSFree_DS::section_title(
	__( 'Your content groups', 'hack-the-seo' ),
	__( 'A preview built from your real categories, your real pages and their real local scores. Group detection, meshing and writing run on the Pro engine.', 'hack-the-seo' )
) ); ?>

<div style="margin-top:14px"></div>

<?php // ═══ BLOC C : GRILLE de cartes-catégorie (structure payante exacte) ═══ ?>
<?php if ( $hts_cc_has_card_img ) : ?>
	<img src="<?php echo esc_url( $hts_cc_card_img_url ); ?>" alt="<?php esc_attr_e( 'Cocoon cards', 'hack-the-seo' ); ?>" style="width:100%;height:auto;display:block;border-radius:16px;border:1px solid var(--hts-border)">
<?php else : ?>
	<?php if ( $hts_cc_demo ) : ?>
		<div class="hts-ds-card" style="padding:20px;margin-bottom:16px">
			<?php HTSFree_DS::out( HTSFree_DS::empty_state(
				__( 'No content group yet', 'hack-the-seo' ),
				__( 'Publish a few posts and put them in categories: each category becomes a group preview here.', 'hack-the-seo' )
			) ); ?>
		</div>
	<?php endif; ?>
	<div class="hts-cocon-grid">
		<?php foreach ( $hts_cc_cats as $hts_cc_ci => $hts_cc_cat ) : ?>
			<?php
			$hts_cc_c_avg   = $hts_cc_cat['avg'];
			$hts_cc_c_pages = (int) $hts_cc_cat['pages'];
			// Couleur + dégradé d'en-tête par score (seuils payants 75/50) ;
			// catégorie non scorée → violet Pro (jamais un score inventé).
			if ( null === $hts_cc_c_avg ) {
				$hts_cc_c_col  = 'var(--hts-geo,#7c3aed)';
				$hts_cc_c_grad = 'linear-gradient(160deg,var(--hts-geo-soft,rgba(124,58,237,.08)) 0%,var(--hts-surface) 40%,var(--hts-bg) 100%)';
			} elseif ( $hts_cc_c_avg >= 75 ) {
				$hts_cc_c_col  = 'var(--hts-success)';
				$hts_cc_c_grad = 'linear-gradient(160deg,var(--hts-success-bg,rgba(16,185,129,.08)) 0%,var(--hts-surface) 40%,var(--hts-bg) 100%)';
			} elseif ( $hts_cc_c_avg >= 50 ) {
				$hts_cc_c_col  = 'var(--hts-caution)';
				$hts_cc_c_grad = 'linear-gradient(160deg,var(--hts-caution-bg,rgba(245,158,11,.08)) 0%,var(--hts-surface) 40%,var(--hts-bg) 100%)';
			} else {
				$hts_cc_c_col  = 'var(--hts-danger)';
				$hts_cc_c_grad = 'linear-gradient(160deg,var(--hts-danger-bg,rgba(239,68,68,.08)) 0%,var(--hts-surface) 40%,var(--hts-bg) 100%)';
			}
			// Clic = re-rendu du graphe pour CETTE catégorie (données réelles
			// pré-collectées ; désactivé en démo).
			$hts_cc_clickable = ( ! $hts_cc_demo && isset( $hts_cc_js_groups[ (string) $hts_cc_cat['term_id'] ] ) );
			?>
			<div class="hts-ds-card<?php echo ( $hts_cc_clickable && 0 === $hts_cc_ci ) ? ' hts-free-card-active' : ''; ?>"
				data-hts-term="<?php echo (int) $hts_cc_cat['term_id']; ?>"
				style="padding:0;overflow:hidden;border-radius:22px;<?php echo $hts_cc_clickable ? 'cursor:pointer;' : ''; ?>transition:box-shadow .15s"
				<?php if ( $hts_cc_clickable ) : ?>
				role="button" tabindex="0"
				aria-label="<?php echo esc_attr( sprintf( /* translators: %s: category name. */ __( 'Show the cocoon map for the category %s', 'hack-the-seo' ), $hts_cc_cat['name'] ) ); ?>"
				onclick="htsFreeSwapGraph(<?php echo (int) $hts_cc_cat['term_id']; ?>)"
				onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();this.click();}"
				onmouseenter="this.style.boxShadow='0 4px 20px rgba(0,0,0,.08)'" onmouseleave="this.style.boxShadow='none'"
				<?php endif; ?>>
				<?php // HEAD payant : dégradé par score + glow + anneau + nom réel + chemin réel + chips. ?>
				<div style="position:relative;background:<?php echo esc_attr( $hts_cc_c_grad ); ?>;padding:28px 24px 22px;display:flex;flex-direction:column;align-items:center;border-bottom:1px solid var(--hts-border);overflow:hidden">
					<div style="position:absolute;top:20px;left:50%;transform:translateX(-50%);width:100px;height:100px;border-radius:50%;background:<?php echo esc_attr( $hts_cc_c_col ); ?>;opacity:.06;filter:blur(28px)"></div>
					<div style="position:relative;margin-bottom:12px">
						<?php if ( null !== $hts_cc_c_avg ) : ?>
							<?php HTSFree_DS::out( HTSFree_DS::ring( (int) $hts_cc_c_avg, 84, 6 ) ); ?>
						<?php else : ?>
							<?php HTSFree_DS::out( HTSFree_DS::count_ring( $hts_cc_c_pages, __( 'pages', 'hack-the-seo' ), 84, 6 ) ); ?>
						<?php endif; ?>
					</div>
					<div style="position:relative;font-size:10px;color:var(--hts-text-3);margin-bottom:10px">
						<?php null !== $hts_cc_c_avg ? esc_html_e( 'Content score (local average)', 'hack-the-seo' ) : esc_html_e( 'No local score yet', 'hack-the-seo' ); ?>
					</div>
					<div style="position:relative;font-size:17px;font-weight:700;color:var(--hts-text);text-align:center"><?php echo esc_html( $hts_cc_cat['name'] ); ?></div>
					<?php if ( '' !== $hts_cc_cat['path'] ) : ?>
						<div title="<?php echo esc_attr( $hts_cc_cat['path'] ); ?>" style="position:relative;font-size:12px;color:var(--hts-text-3);margin-top:3px;max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( $hts_cc_cat['path'] ); ?></div>
					<?php endif; ?>
					<div style="position:relative;margin-top:10px;display:flex;gap:6px;align-items:center;flex-wrap:wrap;justify-content:center">
						<span style="font-size:10px;padding:3px 10px;border-radius:12px;background:var(--hts-geo-soft);color:var(--hts-geo-text);font-weight:600">
							<?php
							printf(
								/* translators: %s: real number of published posts in the category. */
								esc_html( _n( '%s page', '%s pages', $hts_cc_c_pages, 'hack-the-seo' ) ),
								esc_html( number_format_i18n( $hts_cc_c_pages ) )
							);
							?>
						</span>
						<?php if ( $hts_cc_demo ) : ?>
							<span style="font-size:10px;padding:3px 10px;border-radius:12px;background:var(--hts-caution-bg,rgba(245,158,11,.12));color:var(--hts-caution);font-weight:700"><?php esc_html_e( 'Example', 'hack-the-seo' ); ?></span>
						<?php elseif ( $hts_cc_c_pages < 2 ) : ?>
							<span style="font-size:10px;padding:3px 10px;border-radius:12px;background:var(--hts-warning-bg,rgba(251,146,60,.1));color:var(--hts-warning,#fb923c);font-weight:700"><?php esc_html_e( 'To complete: add satellite posts', 'hack-the-seo' ); ?></span>
						<?php endif; ?>
					</div>
				</div>
				<?php // BODY payant : 4 métriques (Pages = RÉEL net ; Densité / Sans lien / Liens = flouté Pro). ?>
				<div style="background:var(--hts-bg);padding:14px 20px 16px">
					<?php HTSFree_DS::out( htsfree_cocoon_card_metrics( $hts_cc_c_pages ) ); ?>
				</div>
			</div>
		<?php endforeach; ?>

		<?php // « Non classé » = DERNIÈRE carte discrète « À classer » (exact payant NC :
		      // border dashed + opacity .7 + chip caution). Jamais en tête, jamais le
		      // pilier du graphe, non cliquable, anneau NEUTRE (pas de score). ?>
		<?php if ( ! $hts_cc_demo && null !== $hts_cc_nc && (int) $hts_cc_nc['pages'] > 0 ) : ?>
			<div class="hts-ds-card" style="padding:0;overflow:hidden;border-radius:22px;border:2px dashed var(--hts-border);opacity:0.7">
				<div style="position:relative;background:linear-gradient(160deg,var(--hts-surface) 0%,var(--hts-bg) 100%);padding:28px 24px 22px;display:flex;flex-direction:column;align-items:center;border-bottom:1px solid var(--hts-border);overflow:hidden">
					<div style="position:relative;margin-bottom:12px">
						<?php HTSFree_DS::out( HTSFree_DS::count_ring( (int) $hts_cc_nc['pages'], __( 'pages', 'hack-the-seo' ), 84, 6, 'var(--hts-text-3)' ) ); ?>
					</div>
					<div style="position:relative;font-size:10px;color:var(--hts-text-3);margin-bottom:10px"><?php esc_html_e( 'Default category', 'hack-the-seo' ); ?></div>
					<div style="position:relative;font-size:17px;font-weight:700;color:var(--hts-text);text-align:center"><?php echo esc_html( $hts_cc_nc['name'] ); ?></div>
					<?php if ( '' !== $hts_cc_nc['path'] ) : ?>
						<div title="<?php echo esc_attr( $hts_cc_nc['path'] ); ?>" style="position:relative;font-size:12px;color:var(--hts-text-3);margin-top:3px;max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?php echo esc_html( $hts_cc_nc['path'] ); ?></div>
					<?php endif; ?>
					<div style="position:relative;margin-top:10px;display:flex;gap:6px;align-items:center">
						<span style="font-size:10px;padding:3px 10px;border-radius:12px;background:var(--hts-geo-soft);color:var(--hts-geo-text);font-weight:600">
							<?php
							printf(
								/* translators: %s: real number of published posts in the category. */
								esc_html( _n( '%s page', '%s pages', (int) $hts_cc_nc['pages'], 'hack-the-seo' ) ),
								esc_html( number_format_i18n( (int) $hts_cc_nc['pages'] ) )
							);
							?>
						</span>
					</div>
				</div>
				<div style="background:var(--hts-bg);padding:14px 20px 16px">
					<div style="margin-bottom:6px;padding:6px 10px;border-radius:8px;background:var(--hts-caution-bg,rgba(245,158,11,.1));font-size:10px;color:var(--hts-caution,#f59e0b);line-height:1.4;font-weight:600"><?php esc_html_e( 'To sort out: posts still sitting in the default category. Move them into real topics.', 'hack-the-seo' ); ?></div>
					<?php HTSFree_DS::out( htsfree_cocoon_card_metrics( (int) $hts_cc_nc['pages'] ) ); ?>
				</div>
			</div>
		<?php endif; ?>
	</div>
<?php endif; ?>

<div style="margin-top:32px"></div>

<?php // ═══ BLOC D : graphe radial sombre, géométrie payante, VRAIES pages.
      // Par défaut : la plus grosse catégorie THÉMATIQUE. Clic sur une carte =
      // re-rendu client pour SA catégorie (window._htsFreeGroups, zéro AJAX). ═══ ?>
<?php HTSFree_DS::out( HTSFree_DS::section_title(
	__( 'The cocoon map', 'hack-the-seo' ),
	__( 'The same view as the Pro module, drawn with your pages. Click a card above to draw its category. Colours match the real score: green above 75, orange 50 to 74, red below 50.', 'hack-the-seo' )
) ); ?>

<div style="margin-top:14px"></div>

<?php if ( $hts_cc_has_graph_img ) : ?>
	<img src="<?php echo esc_url( $hts_cc_graph_img_url ); ?>" alt="<?php esc_attr_e( 'Semantic cocoon graph', 'hack-the-seo' ); ?>" style="width:100%;height:auto;display:block;border-radius:16px;border:1px solid var(--hts-border)">
<?php else : ?>
	<?php
	/* ── Géométrie (port exact du payant htsCCRenderGraph) ─────────────
	 * viewBox 0 0 820 560 ; centre 410/280 ; rx = 820 * .34 ; ry = 560 * .37 ;
	 * pilier r32 (liens tronqués à 36), satellites r22 (tronqués à 26) ;
	 * nœuds fill #1E1E24, glow r+6 opacité .06, trait 2.5.
	 */
	$hts_cc_w  = 820;
	$hts_cc_h  = 560;
	$hts_cc_cx = $hts_cc_w / 2;
	$hts_cc_cy = $hts_cc_h / 2;
	$hts_cc_rx = $hts_cc_w * 0.34;
	$hts_cc_ry = $hts_cc_h * 0.37;
	$hts_cc_pos = htsfree_cocoon_positions( count( $hts_cc_sats ), $hts_cc_cx, $hts_cc_cy, $hts_cc_rx, $hts_cc_ry );

	/* ── Maillage secondaire (frères ↔ frères) : les segments sont calculés ICI,
	 * AVANT l'ouverture du SVG, parce que le maillage est CONDITIONNEL. Ni
	 * l'aria-label ni la légende ne doivent annoncer un trait qui n'a pas été
	 * dessiné (moins de 3 satellites, nœuds trop proches, segment masqué par le
	 * pilier). Voisins immédiats sur l'anneau (hts_free_cocoon_sibling_pairs),
	 * tronqués au rayon satellite (26). Port identique côté JS. */
	$hts_cc_mesh = array();
	foreach ( htsfree_cocoon_sibling_pairs( count( $hts_cc_pos ) ) as $hts_cc_pair ) {
		$hts_cc_pa  = $hts_cc_pos[ $hts_cc_pair[0] ];
		$hts_cc_pb  = $hts_cc_pos[ $hts_cc_pair[1] ];
		$hts_cc_sdx = $hts_cc_pb[0] - $hts_cc_pa[0];
		$hts_cc_sdy = $hts_cc_pb[1] - $hts_cc_pa[1];
		$hts_cc_sd  = sqrt( ( $hts_cc_sdx * $hts_cc_sdx ) + ( $hts_cc_sdy * $hts_cc_sdy ) );
		// Deux nœuds trop proches : le segment visible serait un moignon.
		if ( $hts_cc_sd < 62 ) {
			continue;
		}
		$hts_cc_sx1 = $hts_cc_pa[0] + ( ( $hts_cc_sdx / $hts_cc_sd ) * 26 );
		$hts_cc_sy1 = $hts_cc_pa[1] + ( ( $hts_cc_sdy / $hts_cc_sd ) * 26 );
		$hts_cc_sx2 = $hts_cc_pb[0] - ( ( $hts_cc_sdx / $hts_cc_sd ) * 26 );
		$hts_cc_sy2 = $hts_cc_pb[1] - ( ( $hts_cc_sdy / $hts_cc_sd ) * 26 );
		// Segment qui frôle le pilier : sa partie centrale passe sous le disque
		// opaque du pilier (r32) et son halo (r38). Seuil 44 = halo + marge.
		if ( htsfree_cocoon_point_seg_dist( $hts_cc_cx, $hts_cc_cy, $hts_cc_sx1, $hts_cc_sy1, $hts_cc_sx2, $hts_cc_sy2 ) < 44 ) {
			continue;
		}
		$hts_cc_mesh[] = array( $hts_cc_sx1, $hts_cc_sy1, $hts_cc_sx2, $hts_cc_sy2 );
	}
	$hts_cc_mesh_n = count( $hts_cc_mesh );
	$hts_cc_aria   = ( $hts_cc_mesh_n > 0 )
		? __( 'Cocoon graph preview: one pillar and its satellite pages, with proposed internal links from each page to the pillar and an example mesh between the pages themselves', 'hack-the-seo' )
		: __( 'Cocoon graph preview: one pillar and its satellite pages, with proposed internal links from each page to the pillar', 'hack-the-seo' );
	?>
	<div id="hts-free-graph-wrap" style="background:#141419;border:1px solid var(--hts-border);border-radius:16px;overflow:hidden">
		<?php // Barre du haut : VRAI nom du groupe + N pages réel + badge d'honnêteté. ?>
		<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 18px;border-bottom:1px solid rgba(255,255,255,.06);flex-wrap:wrap">
			<div style="display:flex;align-items:baseline;gap:10px;min-width:0">
				<span id="htsFreeGraphName" style="font-size:14px;font-weight:700;color:#fff;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:420px"><?php echo esc_html( $hts_cc_pillar['title'] ); ?></span>
				<span id="htsFreeGraphPages" style="font-size:12px;color:rgba(255,255,255,.4);flex-shrink:0">
					<?php
					printf(
						/* translators: %s: real number of pages in the previewed group. */
						esc_html( _n( '%s page', '%s pages', $hts_cc_total, 'hack-the-seo' ) ),
						esc_html( number_format_i18n( $hts_cc_total ) )
					);
					?>
				</span>
			</div>
			<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
				<?php if ( $hts_cc_demo ) : ?>
					<span style="display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:20px;background:rgba(245,158,11,.16);font-size:11px;font-weight:600;color:#FBBF24"><?php esc_html_e( 'Example data', 'hack-the-seo' ); ?></span>
				<?php endif; ?>
				<span style="display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:20px;background:rgba(139,124,246,.16);font-size:11px;font-weight:600;color:#B9AFFB">
					<?php HTSFree_DS::out( htsfree_lock_svg( 11, '#B9AFFB' ) ); ?>
					<?php esc_html_e( 'Pro preview', 'hack-the-seo' ); ?>
				</span>
			</div>
		</div>
		<div style="overflow-x:auto">
			<svg id="htsFreeGraphSvg" viewBox="0 0 820 560" style="width:100%;min-width:620px;height:auto;display:block;font-family:var(--hts-font)" role="img" aria-label="<?php echo esc_attr( $hts_cc_aria ); ?>">
				<defs>
					<marker id="htsCcArrow" markerWidth="8" markerHeight="8" refX="6" refY="3" orient="auto" markerUnits="userSpaceOnUse">
						<path d="M0,0 L6,3 L0,6 Z" fill="var(--hts-geo)" opacity="0.75"></path>
					</marker>
				</defs>
				<g id="htsFreeGraphInner">

				<?php // Anneaux elliptiques guides (très discrets, comme le payant). ?>
				<ellipse cx="<?php echo esc_attr( sprintf( '%.1F', $hts_cc_cx ) ); ?>" cy="<?php echo esc_attr( sprintf( '%.1F', $hts_cc_cy ) ); ?>" rx="<?php echo esc_attr( sprintf( '%.1F', $hts_cc_rx ) ); ?>" ry="<?php echo esc_attr( sprintf( '%.1F', $hts_cc_ry ) ); ?>" fill="none" stroke="rgba(255,255,255,.05)" stroke-dasharray="2,7"></ellipse>
				<?php if ( count( $hts_cc_sats ) > 8 ) : ?>
					<ellipse cx="<?php echo esc_attr( sprintf( '%.1F', $hts_cc_cx ) ); ?>" cy="<?php echo esc_attr( sprintf( '%.1F', $hts_cc_cy ) ); ?>" rx="<?php echo esc_attr( sprintf( '%.1F', $hts_cc_rx * 0.52 ) ); ?>" ry="<?php echo esc_attr( sprintf( '%.1F', $hts_cc_ry * 0.52 ) ); ?>" fill="none" stroke="rgba(255,255,255,.05)" stroke-dasharray="2,7"></ellipse>
				<?php endif; ?>

				<?php
				// ── Maillage secondaire : liens entre articles FRÈRES (satellite
				// ↔ satellite), dessinés EN PREMIER pour rester SOUS les liens
				// vers le pilier. Segments pré-calculés plus haut ($hts_cc_mesh).
				// Style : 1.2 au lieu de 2, tirets 2,6 au lieu de 6,4, AUCUNE
				// flèche (la relation est réciproque). L'opacité .8 est le
				// minimum qui atteint le 3:1 exigé par WCAG 1.4.11 pour un objet
				// graphique porteur d'information (#6366F1 à 80 % sur le fond
				// #141419 = 3.06:1). Le maillage reste très en retrait du lien
				// pilier : encre 1.2 x .8 x 25 % de tiret = 0.24, contre
				// 2 x .55 x 60 % = 0.66 pour le lien vers le pilier.
				foreach ( $hts_cc_mesh as $hts_cc_ml ) {
					echo '<line x1="' . esc_attr( sprintf( '%.1F', $hts_cc_ml[0] ) ) . '" y1="' . esc_attr( sprintf( '%.1F', $hts_cc_ml[1] ) ) . '" x2="' . esc_attr( sprintf( '%.1F', $hts_cc_ml[2] ) ) . '" y2="' . esc_attr( sprintf( '%.1F', $hts_cc_ml[3] ) ) . '" stroke="var(--hts-geo)" stroke-width="1.2" stroke-dasharray="2,6" stroke-linecap="round" opacity="0.8"></line>';
				}

				// ── Liens : TOUS « proposés » (pointillés violets). Le free n'a
				// pas de crawler de liens internes : aucun trait plein « lien
				// existant » ne serait honnête. Satellite → pilier, tronqués aux
				// rayons du payant (26 satellite / 36 pilier).
				foreach ( $hts_cc_pos as $hts_cc_i => $hts_cc_xy ) {
					$hts_cc_dx   = $hts_cc_cx - $hts_cc_xy[0];
					$hts_cc_dy   = $hts_cc_cy - $hts_cc_xy[1];
					$hts_cc_dist = sqrt( $hts_cc_dx * $hts_cc_dx + $hts_cc_dy * $hts_cc_dy );
					if ( $hts_cc_dist < 1 ) {
						continue;
					}
					$hts_cc_x1 = $hts_cc_xy[0] + ( $hts_cc_dx / $hts_cc_dist ) * 26;
					$hts_cc_y1 = $hts_cc_xy[1] + ( $hts_cc_dy / $hts_cc_dist ) * 26;
					$hts_cc_x2 = $hts_cc_cx - ( $hts_cc_dx / $hts_cc_dist ) * 36;
					$hts_cc_y2 = $hts_cc_cy - ( $hts_cc_dy / $hts_cc_dist ) * 36;
					echo '<line x1="' . esc_attr( sprintf( '%.1F', $hts_cc_x1 ) ) . '" y1="' . esc_attr( sprintf( '%.1F', $hts_cc_y1 ) ) . '" x2="' . esc_attr( sprintf( '%.1F', $hts_cc_x2 ) ) . '" y2="' . esc_attr( sprintf( '%.1F', $hts_cc_y2 ) ) . '" stroke="var(--hts-geo)" stroke-width="2" stroke-dasharray="6,4" opacity="0.55" marker-end="url(#htsCcArrow)"></line>';
				}

				// ── Satellites : VRAI titre + VRAI score (couleur + chiffre). ──
				foreach ( $hts_cc_sats as $hts_cc_i => $hts_cc_s ) {
					if ( ! isset( $hts_cc_pos[ $hts_cc_i ] ) ) {
						break;
					}
					$hts_cc_x   = $hts_cc_pos[ $hts_cc_i ][0];
					$hts_cc_y   = $hts_cc_pos[ $hts_cc_i ][1];
					$hts_cc_col = htsfree_cocoon_score_color( $hts_cc_s['score'] );
					$hts_cc_lbl = ( mb_strlen( $hts_cc_s['title'] ) > 22 ) ? mb_substr( $hts_cc_s['title'], 0, 20 ) . '…' : $hts_cc_s['title'];
					echo '<circle cx="' . esc_attr( sprintf( '%.1F', $hts_cc_x ) ) . '" cy="' . esc_attr( sprintf( '%.1F', $hts_cc_y ) ) . '" r="28" fill="' . esc_attr( $hts_cc_col ) . '" opacity="0.06"></circle>';
					echo '<circle cx="' . esc_attr( sprintf( '%.1F', $hts_cc_x ) ) . '" cy="' . esc_attr( sprintf( '%.1F', $hts_cc_y ) ) . '" r="22" fill="#1E1E24" stroke="' . esc_attr( $hts_cc_col ) . '" stroke-width="2.5"></circle>';
					if ( null !== $hts_cc_s['score'] ) {
						echo '<text x="' . esc_attr( sprintf( '%.1F', $hts_cc_x ) ) . '" y="' . esc_attr( sprintf( '%.1F', $hts_cc_y ) ) . '" text-anchor="middle" dominant-baseline="central" style="font-size:14px;font-weight:800;fill:#fff">' . (int) $hts_cc_s['score'] . '</text>';
					}
					echo '<text x="' . esc_attr( sprintf( '%.1F', $hts_cc_x ) ) . '" y="' . esc_attr( sprintf( '%.1F', $hts_cc_y + 36 ) ) . '" text-anchor="middle" style="font-size:11px;fill:rgba(255,255,255,.5)">' . esc_html( $hts_cc_lbl ) . '</text>';
				}

				// ── Pilier central : r32, trait 2.5 (payant). ──
				$hts_cc_pcol = htsfree_cocoon_score_color( $hts_cc_pillar['score'] );
				if ( null === $hts_cc_pillar['score'] ) {
					// Catégorie non scorée en pilier : bulle violette SANS chiffre
					// (même convention que le payant pour un pilier sans score).
					$hts_cc_pcol = 'var(--hts-geo)';
				}
				$hts_cc_plbl = ( mb_strlen( $hts_cc_pillar['title'] ) > 26 ) ? mb_substr( $hts_cc_pillar['title'], 0, 24 ) . '…' : $hts_cc_pillar['title'];
				echo '<circle cx="' . esc_attr( sprintf( '%.1F', $hts_cc_cx ) ) . '" cy="' . esc_attr( sprintf( '%.1F', $hts_cc_cy ) ) . '" r="38" fill="' . esc_attr( $hts_cc_pcol ) . '" opacity="0.06"></circle>';
				echo '<circle cx="' . esc_attr( sprintf( '%.1F', $hts_cc_cx ) ) . '" cy="' . esc_attr( sprintf( '%.1F', $hts_cc_cy ) ) . '" r="32" fill="#1E1E24" stroke="' . esc_attr( $hts_cc_pcol ) . '" stroke-width="2.5"></circle>';
				if ( null !== $hts_cc_pillar['score'] ) {
					echo '<text x="' . esc_attr( sprintf( '%.1F', $hts_cc_cx ) ) . '" y="' . esc_attr( sprintf( '%.1F', $hts_cc_cy ) ) . '" text-anchor="middle" dominant-baseline="central" style="font-size:18px;font-weight:800;fill:#fff">' . (int) $hts_cc_pillar['score'] . '</text>';
				} else {
					echo '<text x="' . esc_attr( sprintf( '%.1F', $hts_cc_cx ) ) . '" y="' . esc_attr( sprintf( '%.1F', $hts_cc_cy ) ) . '" text-anchor="middle" dominant-baseline="central" style="font-size:11px;font-weight:700;fill:rgba(255,255,255,.75)">' . esc_html__( 'Pillar', 'hack-the-seo' ) . '</text>';
				}
				echo '<text x="' . esc_attr( sprintf( '%.1F', $hts_cc_cx ) ) . '" y="' . esc_attr( sprintf( '%.1F', $hts_cc_cy + 52 ) ) . '" text-anchor="middle" style="font-size:12px;font-weight:600;fill:rgba(255,255,255,.7)">' . esc_html( $hts_cc_plbl ) . '</text>';

				// ── Légende : pastilles de score réel + lien proposé (Pro). ──
				$hts_cc_lx     = 30;
				$hts_cc_ly     = 540;
				$hts_cc_legend = array(
					array( 'dot', 'var(--hts-success)', '> 75' ),
					array( 'dot', 'var(--hts-caution)', '50-74' ),
					array( 'dot', 'var(--hts-danger)', '< 50' ),
				);
				if ( $hts_cc_unscored > 0 ) {
					$hts_cc_legend[] = array( 'dot', 'var(--hts-accent)', __( 'Not scored yet', 'hack-the-seo' ) );
				}
				$hts_cc_legend[] = array( 'dash', 'var(--hts-geo)', __( 'Proposed link (Pro)', 'hack-the-seo' ) );
				// Entrée de maillage : poussée UNIQUEMENT si au moins un segment
				// a réellement été dessiné. Le libellé dit « Example » parce que
				// les paires tracées sont les voisins sur l'anneau, et cet ordre
				// vient de la date de publication : c'est une ILLUSTRATION du
				// maillage page à page, pas la liste des paires que le produit
				// choisirait. Le gratuit n'a pas les données pour promettre plus.
				if ( $hts_cc_mesh_n > 0 ) {
					/* translators: map legend entry for the illustrative page-to-page mesh. Keep the translation under 18 characters: the legend sits on a fixed 820-unit-wide map and a longer label is cut off by the right edge. */
					$hts_cc_legend[] = array( 'mesh', 'var(--hts-geo)', __( 'Example mesh (Pro)', 'hack-the-seo' ) );
				}
				foreach ( $hts_cc_legend as $hts_cc_li ) {
					if ( 'dot' === $hts_cc_li[0] ) {
						echo '<circle cx="' . esc_attr( sprintf( '%.1F', $hts_cc_lx + 5 ) ) . '" cy="' . (int) $hts_cc_ly . '" r="5" fill="' . esc_attr( $hts_cc_li[1] ) . '"></circle>';
						$hts_cc_lx += 16;
					} elseif ( 'mesh' === $hts_cc_li[0] ) {
						// Échantillon STRICTEMENT identique au trait dessiné sur la
						// carte (1.2 / tirets 2,6 / opacité .8) : la légende doit
						// montrer le trait réel, pas une version retouchée.
						echo '<line x1="' . esc_attr( sprintf( '%.1F', $hts_cc_lx ) ) . '" y1="' . (int) $hts_cc_ly . '" x2="' . esc_attr( sprintf( '%.1F', $hts_cc_lx + 32 ) ) . '" y2="' . (int) $hts_cc_ly . '" stroke="' . esc_attr( $hts_cc_li[1] ) . '" stroke-width="1.2" stroke-dasharray="2,6" stroke-linecap="round" opacity="0.8"></line>';
						$hts_cc_lx += 40;
					} else {
						echo '<line x1="' . esc_attr( sprintf( '%.1F', $hts_cc_lx ) ) . '" y1="' . (int) $hts_cc_ly . '" x2="' . esc_attr( sprintf( '%.1F', $hts_cc_lx + 32 ) ) . '" y2="' . (int) $hts_cc_ly . '" stroke="' . esc_attr( $hts_cc_li[1] ) . '" stroke-width="2" stroke-dasharray="6,4"></line>';
						$hts_cc_lx += 40;
					}
					echo '<text x="' . esc_attr( sprintf( '%.1F', $hts_cc_lx ) ) . '" y="' . (int) ( $hts_cc_ly + 4 ) . '" style="font-size:11px;fill:rgba(255,255,255,.5)">' . esc_html( $hts_cc_li[2] ) . '</text>';
					// mb_strlen et NON strlen : strlen compte des OCTETS, alors que
					// le port JS ci-dessous compte des caractères (.length). Dès
					// qu'un libellé traduit porte un accent les deux moteurs
					// plaçaient la légende à des x différents (12.4 px d'écart
					// mesurés en fr_FR), et l'entrée de maillage, dernière de la
					// liste, encaissait la somme des écarts.
					$hts_cc_lx += ( mb_strlen( $hts_cc_li[2] ) * 6.2 ) + 26;
				}
				?>
				</g>
			</svg>
		</div>
	</div>
	<div style="margin-top:8px;font-size:11px;color:var(--hts-text-3);text-align:center">
		<?php if ( $hts_cc_demo ) : ?>
			<?php esc_html_e( 'Example cocoon. Publish a few pages and this map is drawn from your real pages and their real scores.', 'hack-the-seo' ); ?>
		<?php else : ?>
			<?php esc_html_e( 'Drawn from your real pages and their real local content scores. Group detection and the creation of these links are part of Pro.', 'hack-the-seo' ); ?>
		<?php endif; ?>
	</div>

	<?php if ( ! $hts_cc_demo && count( $hts_cc_js_groups ) > 0 ) : ?>
	<?php
	// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
	// Nowdoc et non tampon de sortie : wordpress.org exige que tout tampon
	// ouvert soit referme dans la meme portee de fonction. Aucun tampon ici :
	// le corps reste strictement litteral (aucune interpolation) et la seule
	// valeur injectee par PHP passe par un jeton remplace juste apres.
	// Script inchange.
	$hts_cc_inline_js = <<<'HTSJS'
	/* Graphe par carte : données 100 % réelles pré-collectées côté PHP, re-rendu
	 * 100 % client (zéro AJAX). Géométrie = port exact du renderer payant
	 * htsCCRenderGraph (le même que le rendu PHP server-side ci-dessus). Tous les
	 * liens restent « proposés » (pointillés) : le free n'a pas de crawler. */
	window._htsFreeGroups = /*__HTS_JSON__*/;
	function htsFreePositions(ct, cx, cy, rx, ry) {
		var pos = [], i, a;
		if (ct <= 0) { return pos; }
		if (ct <= 8) {
			for (i = 0; i < ct; i++) {
				a = -Math.PI / 2 + (2 * Math.PI * i / ct);
				pos.push([cx + Math.cos(a) * rx, cy + Math.sin(a) * ry]);
			}
			return pos;
		}
		var inner = Math.min(6, Math.ceil(ct * 0.4)), outer = ct - inner;
		for (i = 0; i < inner; i++) {
			a = -Math.PI / 2 + (2 * Math.PI * i / inner) + (Math.PI / inner);
			pos.push([cx + Math.cos(a) * rx * 0.52, cy + Math.sin(a) * ry * 0.52]);
		}
		for (i = 0; i < outer; i++) {
			a = -Math.PI / 2 + (2 * Math.PI * i / outer);
			pos.push([cx + Math.cos(a) * rx, cy + Math.sin(a) * ry]);
		}
		return pos;
	}
	/* Paires « articles frères » : port EXACT de hts_free_cocoon_sibling_pairs()
	 * (voisins immédiats sur le MÊME anneau, anneau refermé en polygone). Les
	 * deux moteurs doivent produire le même dessin, sinon la carte changerait
	 * d'apparence au premier clic sur une carte-catégorie. */
	function htsFreeSiblingPairs(ct) {
		var pairs = [], rings, inner, r, off, n, k;
		/* Moins de 3 nœuds : à 2 satellites l'unique segment frère est le
		 * diamètre de l'ellipse, colinéaire aux deux liens pilier et masqué en
		 * son milieu par le disque du pilier. On n'émet rien. */
		if (ct < 3) { return pairs; }
		if (ct <= 8) {
			rings = [[0, ct]];
		} else {
			inner = Math.min(6, Math.ceil(ct * 0.4));
			rings = [[0, inner], [inner, ct - inner]];
		}
		for (r = 0; r < rings.length; r++) {
			off = rings[r][0]; n = rings[r][1];
			if (n < 3) { continue; } /* anneau dégénéré : aucun maillage lisible */
			for (k = 0; k < n; k++) { pairs.push([off + k, off + ((k + 1) % n)]); }
		}
		return pairs;
	}
	/* Distance point → SEGMENT : port EXACT de hts_free_cocoon_point_seg_dist(). */
	function htsFreeSegDist(px, py, x1, y1, x2, y2) {
		var vx = x2 - x1, vy = y2 - y1, l2 = (vx * vx) + (vy * vy), t, dx, dy;
		if (l2 <= 0) { return Math.sqrt(((px - x1) * (px - x1)) + ((py - y1) * (py - y1))); }
		t = (((px - x1) * vx) + ((py - y1) * vy)) / l2;
		if (t < 0) { t = 0; }
		if (t > 1) { t = 1; }
		dx = px - (x1 + (t * vx));
		dy = py - (y1 + (t * vy));
		return Math.sqrt((dx * dx) + (dy * dy));
	}
	function htsFreeScoreColor(s) {
		if (s === null || typeof s === 'undefined') { return 'var(--hts-accent)'; }
		if (s >= 75) { return 'var(--hts-success)'; }
		if (s >= 50) { return 'var(--hts-caution)'; }
		return 'var(--hts-danger)';
	}
	function htsFreeSvgEl(tag, attrs, text) {
		var el = document.createElementNS('http://www.w3.org/2000/svg', tag), k;
		for (k in attrs) { if (Object.prototype.hasOwnProperty.call(attrs, k)) { el.setAttribute(k, attrs[k]); } }
		if (typeof text === 'string') { el.textContent = text; } /* textContent : les titres réels ne sont JAMAIS injectés en HTML */
		return el;
	}
	function htsFreeSwapGraph(termId) {
		var data = window._htsFreeGroups || {}, g = (data.groups || {})[String(termId)];
		if (!g) { return; }
		var inner = document.getElementById('htsFreeGraphInner');
		var svgEl = document.getElementById('htsFreeGraphSvg');
		var nameEl = document.getElementById('htsFreeGraphName');
		var pagesEl = document.getElementById('htsFreeGraphPages');
		if (!inner || !svgEl || !nameEl || !pagesEl) { return; }
		var i18n = data.i18n || {};
		var CX = 410, CY = 280, RX = 820 * 0.34, RY = 560 * 0.37;
		var sats = (g.sats || []).slice(0, 12);
		var pos = htsFreePositions(sats.length, CX, CY, RX, RY);
		while (inner.firstChild) { inner.removeChild(inner.firstChild); }
		/* Anneaux guides */
		inner.appendChild(htsFreeSvgEl('ellipse', { cx: CX, cy: CY, rx: RX.toFixed(1), ry: RY.toFixed(1), fill: 'none', stroke: 'rgba(255,255,255,.05)', 'stroke-dasharray': '2,7' }));
		if (sats.length > 8) {
			inner.appendChild(htsFreeSvgEl('ellipse', { cx: CX, cy: CY, rx: (RX * 0.52).toFixed(1), ry: (RY * 0.52).toFixed(1), fill: 'none', stroke: 'rgba(255,255,255,.05)', 'stroke-dasharray': '2,7' }));
		}
		/* Maillage secondaire frères ↔ frères : segments calculés D'ABORD (le
		 * maillage est conditionnel, ni l'aria-label ni la légende ne doivent
		 * annoncer un trait absent), puis dessinés EN PREMIER donc sous les
		 * liens vers le pilier. 1.2 / tirets 2,6 / opacité .8 (minimum WCAG
		 * 1.4.11 : 3.06:1 sur le fond #141419) / pas de flèche. Filtres
		 * identiques au moteur PHP : longueur < 62 et frôlement du pilier < 44. */
		var i, dx, dy, dist, mx1, my1, mx2, my2;
		var sp = htsFreeSiblingPairs(pos.length), pa, pb, mesh = [];
		for (i = 0; i < sp.length; i++) {
			pa = pos[sp[i][0]]; pb = pos[sp[i][1]];
			dx = pb[0] - pa[0]; dy = pb[1] - pa[1];
			dist = Math.sqrt((dx * dx) + (dy * dy));
			if (dist < 62) { continue; }
			mx1 = pa[0] + ((dx / dist) * 26); my1 = pa[1] + ((dy / dist) * 26);
			mx2 = pb[0] - ((dx / dist) * 26); my2 = pb[1] - ((dy / dist) * 26);
			if (htsFreeSegDist(CX, CY, mx1, my1, mx2, my2) < 44) { continue; }
			mesh.push([mx1, my1, mx2, my2]);
		}
		var ariaTxt = (mesh.length > 0) ? i18n.ariaMesh : i18n.aria;
		if (ariaTxt) { svgEl.setAttribute('aria-label', ariaTxt); }
		for (i = 0; i < mesh.length; i++) {
			inner.appendChild(htsFreeSvgEl('line', {
				x1: mesh[i][0].toFixed(1), y1: mesh[i][1].toFixed(1),
				x2: mesh[i][2].toFixed(1), y2: mesh[i][3].toFixed(1),
				stroke: 'var(--hts-geo)', 'stroke-width': '1.2', 'stroke-dasharray': '2,6', 'stroke-linecap': 'round', opacity: '0.8'
			}));
		}
		/* Liens : TOUS proposés (pointillés violets), jamais un faux lien existant */
		for (i = 0; i < pos.length; i++) {
			dx = CX - pos[i][0]; dy = CY - pos[i][1];
			dist = Math.sqrt(dx * dx + dy * dy);
			if (dist < 1) { continue; }
			inner.appendChild(htsFreeSvgEl('line', {
				x1: (pos[i][0] + (dx / dist) * 26).toFixed(1), y1: (pos[i][1] + (dy / dist) * 26).toFixed(1),
				x2: (CX - (dx / dist) * 36).toFixed(1), y2: (CY - (dy / dist) * 36).toFixed(1),
				stroke: 'var(--hts-geo)', 'stroke-width': '2', 'stroke-dasharray': '6,4', opacity: '0.55', 'marker-end': 'url(#htsCcArrow)'
			}));
		}
		/* Satellites : vrai titre + vrai score */
		var s, col, lbl, x, y;
		for (i = 0; i < sats.length; i++) {
			s = sats[i]; x = pos[i][0]; y = pos[i][1];
			col = htsFreeScoreColor(s.s);
			lbl = (s.t.length > 22) ? s.t.slice(0, 20) + '…' : s.t;
			inner.appendChild(htsFreeSvgEl('circle', { cx: x.toFixed(1), cy: y.toFixed(1), r: '28', fill: col, opacity: '0.06' }));
			inner.appendChild(htsFreeSvgEl('circle', { cx: x.toFixed(1), cy: y.toFixed(1), r: '22', fill: '#1E1E24', stroke: col, 'stroke-width': '2.5' }));
			if (s.s !== null && typeof s.s !== 'undefined') {
				inner.appendChild(htsFreeSvgEl('text', { x: x.toFixed(1), y: y.toFixed(1), 'text-anchor': 'middle', 'dominant-baseline': 'central', style: 'font-size:14px;font-weight:800;fill:#fff' }, String(s.s)));
			}
			inner.appendChild(htsFreeSvgEl('text', { x: x.toFixed(1), y: (y + 36).toFixed(1), 'text-anchor': 'middle', style: 'font-size:11px;fill:rgba(255,255,255,.5)' }, lbl));
		}
		/* Pilier : catégorie = pas de score → bulle violette « Pillar » (convention payante) */
		var plbl = (g.name.length > 26) ? g.name.slice(0, 24) + '…' : g.name;
		inner.appendChild(htsFreeSvgEl('circle', { cx: CX, cy: CY, r: '38', fill: 'var(--hts-geo)', opacity: '0.06' }));
		inner.appendChild(htsFreeSvgEl('circle', { cx: CX, cy: CY, r: '32', fill: '#1E1E24', stroke: 'var(--hts-geo)', 'stroke-width': '2.5' }));
		inner.appendChild(htsFreeSvgEl('text', { x: CX, y: CY, 'text-anchor': 'middle', 'dominant-baseline': 'central', style: 'font-size:11px;font-weight:700;fill:rgba(255,255,255,.75)' }, i18n.pillar || 'Pillar'));
		inner.appendChild(htsFreeSvgEl('text', { x: CX, y: CY + 52, 'text-anchor': 'middle', style: 'font-size:12px;font-weight:600;fill:rgba(255,255,255,.7)' }, plbl));
		/* Légende */
		var lx = 30, ly = 540, unscored = parseInt(g.unscored, 10) || 0;
		var legend = [['dot', 'var(--hts-success)', '> 75'], ['dot', 'var(--hts-caution)', '50-74'], ['dot', 'var(--hts-danger)', '< 50']];
		if (unscored > 0) { legend.push(['dot', 'var(--hts-accent)', i18n.notScored || 'Not scored yet']); }
		legend.push(['dash', 'var(--hts-geo)', i18n.proposed || 'Proposed link (Pro)']);
		/* Entrée de maillage : UNIQUEMENT si au moins un segment a été dessiné. */
		if (mesh.length > 0) { legend.push(['mesh', 'var(--hts-geo)', i18n.mesh || 'Example mesh (Pro)']); }
		for (i = 0; i < legend.length; i++) {
			if (legend[i][0] === 'dot') {
				inner.appendChild(htsFreeSvgEl('circle', { cx: (lx + 5).toFixed(1), cy: ly, r: '5', fill: legend[i][1] }));
				lx += 16;
			} else if (legend[i][0] === 'mesh') {
				/* Échantillon strictement identique au trait de la carte (op. .8). */
				inner.appendChild(htsFreeSvgEl('line', { x1: lx.toFixed(1), y1: ly, x2: (lx + 32).toFixed(1), y2: ly, stroke: legend[i][1], 'stroke-width': '1.2', 'stroke-dasharray': '2,6', 'stroke-linecap': 'round', opacity: '0.8' }));
				lx += 40;
			} else {
				inner.appendChild(htsFreeSvgEl('line', { x1: lx.toFixed(1), y1: ly, x2: (lx + 32).toFixed(1), y2: ly, stroke: legend[i][1], 'stroke-width': '2', 'stroke-dasharray': '6,4' }));
				lx += 40;
			}
			inner.appendChild(htsFreeSvgEl('text', { x: lx.toFixed(1), y: ly + 4, style: 'font-size:11px;fill:rgba(255,255,255,.5)' }, legend[i][2]));
			/* .length compte des caractères : le PHP compte désormais avec
			 * mb_strlen (et non strlen/octets), les deux moteurs placent donc la
			 * légende au même x, accents ou pas. */
			lx += (legend[i][2].length * 6.2) + 26;
		}
		/* Barre de titre + surbrillance de la carte active + scroll vers le graphe */
		nameEl.textContent = g.name;
		pagesEl.textContent = g.pagesLabel;
		var cards = document.querySelectorAll('.hts-cocon-grid [data-hts-term]'), c;
		for (i = 0; i < cards.length; i++) {
			c = cards[i];
			if (c.getAttribute('data-hts-term') === String(termId)) { c.classList.add('hts-free-card-active'); } else { c.classList.remove('hts-free-card-active'); }
		}
		var wrap = document.getElementById('hts-free-graph-wrap');
		if (wrap && typeof wrap.scrollIntoView === 'function') { wrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
	}
HTSJS;
	$hts_cc_inline_js = strtr(
		$hts_cc_inline_js,
		array(
			'/*__HTS_JSON__*/' => wp_json_encode( $hts_cc_js_payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ),
		)
	);
	htsfree_inline_js( $hts_cc_inline_js );
	?>
	<?php endif; ?>
<?php endif; ?>

<div style="margin-top:32px"></div>

<?php // ═══ BLOC E : LE PROCESS EN 5 ÉTAPES, allégé (une phrase courte par
      // étape, AUCUN badge de palier par carte, AUCUN bouton). Les paliers
      // honnêtes tiennent sur UNE ligne discrète sous la grille : détection /
      // regroupement / mises à jour continues = Pro, rédaction + maillage
      // 1 clic = Ultra. Aucun chiffre de résultat. ═══ ?>
<?php HTSFree_DS::out( HTSFree_DS::section_title(
	__( 'What the cocoon engine does for you', 'hack-the-seo' ),
	__( 'The engine runs the whole chain: mapping, writing, linking, updating.', 'hack-the-seo' )
) ); ?>

<div style="margin-top:14px"></div>

<?php
$hts_cc_steps = array(
	array(
		'search',
		__( 'Detection', 'hack-the-seo' ),
		__( 'The engine scans your site and proposes pillar candidates.', 'hack-the-seo' ),
	),
	array(
		'target',
		__( 'Semantic grouping', 'hack-the-seo' ),
		__( 'Pages are grouped by what they mean, not by their tags.', 'hack-the-seo' ),
	),
	array(
		'edit',
		__( 'Writing', 'hack-the-seo' ),
		__( 'The AI drafts the missing satellite articles for your review.', 'hack-the-seo' ),
	),
	array(
		'link',
		__( 'Meshing', 'hack-the-seo' ),
		__( 'Internal links are inserted in one click, fully reversible.', 'hack-the-seo' ),
	),
	array(
		'refresh',
		__( 'Continuous updates', 'hack-the-seo' ),
		__( 'The cocoon is recomputed each time your content changes.', 'hack-the-seo' ),
	),
);
?>
<div class="hts-cc-steps" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px">
	<?php foreach ( $hts_cc_steps as $hts_cc_step_i => $hts_cc_step ) : ?>
		<div class="hts-ds-card" style="padding:16px;display:flex;flex-direction:column;gap:8px">
			<div style="display:flex;align-items:center;gap:8px">
				<div style="width:26px;height:26px;border-radius:8px;background:var(--hts-geo-soft);color:var(--hts-geo-text);display:flex;align-items:center;justify-content:center;font-weight:800;font-size:12px"><?php echo (int) ( $hts_cc_step_i + 1 ); ?></div>
				<?php HTSFree_DS::out( HTSFree_DS::icon( $hts_cc_step[0], 16, 'var(--hts-geo)' ) ); ?>
			</div>
			<div style="font-size:13px;font-weight:700;color:var(--hts-text)"><?php echo esc_html( $hts_cc_step[1] ); ?></div>
			<div style="font-size:11.5px;line-height:1.55;color:var(--hts-text-2)"><?php echo esc_html( $hts_cc_step[2] ); ?></div>
		</div>
	<?php endforeach; ?>
</div>

<div style="margin-top:10px;font-size:11px;color:var(--hts-text-3)"><?php esc_html_e( 'Detection, semantic grouping and continuous updates ship with Pro. Article writing and one-click meshing ship with Ultra.', 'hack-the-seo' ); ?></div>

<div style="margin-top:32px"></div>

<?php // ═══ BLOC F : CTA FINAL UNIQUE - carte DS propre, SANS flou, UN SEUL
      // bouton d'upgrade (le seul lien commercial de toute la page). ═══ ?>
<div class="hts-ds-card" style="padding:32px 24px;text-align:center">
	<div style="font-size:18px;font-weight:800;color:var(--hts-text)"><?php esc_html_e( 'Build my cocoons', 'hack-the-seo' ); ?></div>
	<p style="max-width:560px;margin:10px auto 0;font-size:13px;line-height:1.6;color:var(--hts-text-2)"><?php esc_html_e( 'Pro detects your pillars, groups your pages by meaning and keeps the map up to date. Ultra also writes the missing articles and inserts the internal links in one click.', 'hack-the-seo' ); ?></p>
	<a href="<?php echo esc_url( $hts_cc_upgrade_url ); ?>" style="display:inline-flex;align-items:center;gap:6px;margin-top:16px;padding:10px 22px;border-radius:10px;background:var(--hts-geo);color:#fff;font-size:13px;font-weight:700;text-decoration:none;font-family:var(--hts-font)">
		<?php esc_html_e( 'See Pro and Ultra plans', 'hack-the-seo' ); ?>
		<?php HTSFree_DS::out( HTSFree_DS::icon( 'chevron-right', 14, '#fff' ) ); ?>
	</a>
</div>

<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>

<?php
if ( ! defined( 'ABSPATH' ) ) exit;
/**
 * Helpers partagés des partials admin (plugin gratuit).
 *
 * Portés de la version complète (admin/partials/_helpers.php) avec gardes
 * function_exists : la version complète déclare les MÊMES noms (cohabitation
 * FR-2 : si les deux plugins sont actifs, la première déclaration gagne et la
 * seconde est ignorée sans fatal).
 *
 * Catalogue $hts_free_ai_brands : les 4 marques du payant (chatgpt, claude, perplexity,
 * meta) sont reprises TELLES QUELLES, et le gratuit COMPLÈTE avec gemini,
 * copilot, you, phind, cohere, apple et common (icône générique « Autres IA »)
 * pour couvrir tous les slugs de HTS_Impact_Tracker. La fusion est
 * non-destructive : une entrée déjà posée (par le payant) n'est jamais écrasée.
 *
 * Couleurs harmonisées : Claude #D97757 partout, Meta #0866FF partout.
 *
 * @package HackTheSEO
 * @since   1.0.0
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


// Nom PREFIXE : c'est la seule variable globale que ce plugin ecrit, et la
// guideline « Use Prefixes for declarations, globals and stored data » nomme
// explicitement les variables globales. $ai_brands, non prefixe, se serait
// ecrase avec n'importe quelle autre extension utilisant ce nom.
global $htsfree_ai_brands;
$htsfree_ai_brands = array(
	// ── Les 4 du payant, copiés à l'identique (_helpers.php:12-21 payant). ──
	'chatgpt'    => array( 'label' => 'ChatGPT',    'color' => '#10A37F', 'bg' => '#ECFDF5', 'vb' => 16, 'path' => 'M14.949 6.547a3.94 3.94 0 0 0-.348-3.273 4.11 4.11 0 0 0-4.4-1.934A4.1 4.1 0 0 0 8.423.2 4.15 4.15 0 0 0 6.305.086a4.1 4.1 0 0 0-1.891.948 4.04 4.04 0 0 0-1.158 1.753 4.1 4.1 0 0 0-1.563.679A4 4 0 0 0 .554 4.72a3.99 3.99 0 0 0 .502 4.731 3.94 3.94 0 0 0 .346 3.274 4.11 4.11 0 0 0 4.402 1.933c.382.425.852.764 1.377.995.526.231 1.095.35 1.67.346 1.78.002 3.358-1.132 3.901-2.804a4.1 4.1 0 0 0 1.563-.68 4 4 0 0 0 1.14-1.253 3.99 3.99 0 0 0-.506-4.716m-6.097 8.406a3.05 3.05 0 0 1-1.945-.694l.096-.054 3.23-1.838a.53.53 0 0 0 .265-.455v-4.49l1.366.778q.02.011.025.035v3.722c-.003 1.653-1.361 2.992-3.037 2.996m-6.53-2.75a2.95 2.95 0 0 1-.36-2.01l.095.057L5.29 12.09a.53.53 0 0 0 .527 0l3.949-2.246v1.555a.05.05 0 0 1-.022.041L6.473 13.3c-1.454.826-3.311.335-4.15-1.098m-.85-6.94A3.02 3.02 0 0 1 3.07 3.949v3.785a.51.51 0 0 0 .262.451l3.93 2.237-1.366.779a.05.05 0 0 1-.048 0L2.585 9.342a2.98 2.98 0 0 1-1.113-4.094zm11.216 2.571L8.747 5.576l1.362-.776a.05.05 0 0 1 .048 0l3.265 1.86a3 3 0 0 1 1.173 1.207 2.96 2.96 0 0 1-.27 3.2 3.05 3.05 0 0 1-1.36.997V8.279a.52.52 0 0 0-.276-.445m1.36-2.015-.097-.057-3.226-1.855a.53.53 0 0 0-.53 0L6.249 6.153V4.598a.04.04 0 0 1 .019-.04L9.533 2.7a3.07 3.07 0 0 1 3.257.139c.474.325.843.778 1.066 1.303.223.526.289 1.103.191 1.664zM5.503 8.575 4.139 7.8a.05.05 0 0 1-.026-.037V4.049c0-.57.166-1.127.476-1.607s.752-.864 1.275-1.105a3.08 3.08 0 0 1 3.234.41l-.096.054-3.23 1.838a.53.53 0 0 0-.265.455zm.742-1.577 1.758-1 1.762 1v2l-1.755 1-1.762-1z' ),
	'claude'     => array( 'label' => 'Claude',      'color' => '#D97757', 'bg' => '#FEF3EE', 'vb' => 16, 'path' => 'm3.127 10.604 3.135-1.76.053-.153-.053-.085H6.11l-.525-.032-1.791-.048-1.554-.065-1.505-.08-.38-.081L0 7.832l.036-.234.32-.214.455.04 1.009.069 1.513.105 1.097.064 1.626.17h.259l.036-.105-.089-.065-.068-.064-1.566-1.062-1.695-1.121-.887-.646-.48-.327-.243-.306-.104-.67.435-.48.585.04.15.04.593.456 1.267.981 1.654 1.218.242.202.097-.068.012-.049-.109-.181-.9-1.626-.96-1.655-.428-.686-.113-.411a2 2 0 0 1-.068-.484l.496-.674L4.446 0l.662.089.279.242.411.94.666 1.48 1.033 2.014.302.597.162.553.06.17h.105v-.097l.085-1.134.157-1.392.154-1.792.052-.504.25-.605.497-.327.387.186.319.456-.045.294-.19 1.23-.37 1.93-.243 1.29h.142l.161-.16.654-.868 1.097-1.372.484-.545.565-.601.363-.287h.686l.505.751-.226.775-.707.895-.585.759-.839 1.13-.524.904.048.072.125-.012 1.897-.403 1.024-.186 1.223-.21.553.258.06.263-.218.536-1.307.323-1.533.307-2.284.54-.028.02.032.04 1.029.098.44.024h1.077l2.005.15.525.346.315.424-.053.323-.807.411-3.631-.863-.872-.218h-.12v.073l.726.71 1.331 1.202 1.667 1.55.084.383-.214.302-.226-.032-1.464-1.101-.565-.497-1.28-1.077h-.084v.113l.295.432 1.557 2.34.08.718-.112.234-.404.141-.444-.08-.911-1.28-.94-1.44-.759-1.291-.093.053-.448 4.821-.21.246-.484.186-.403-.307-.214-.496.214-.98.258-1.28.21-1.016.19-1.263.112-.42-.008-.028-.092.012-.953 1.307-1.448 1.957-1.146 1.227-.274.109-.477-.247.045-.44.266-.39 1.586-2.018.956-1.25.617-.723-.004-.105h-.036l-4.212 2.736-.75.096-.324-.302.04-.496.154-.162 1.267-.871z' ),
	'perplexity' => array( 'label' => 'Perplexity',  'color' => '#20B8CD', 'bg' => '#ECFEFF', 'vb' => 16, 'path' => 'M8 .188a.5.5 0 0 1 .503.5V4.03l3.022-2.92.059-.048a.51.51 0 0 1 .49-.054.5.5 0 0 1 .306.46v3.247h1.117l.1.01a.5.5 0 0 1 .403.49v5.558a.5.5 0 0 1-.503.5H12.38v3.258a.5.5 0 0 1-.312.462.51.51 0 0 1-.55-.11l-3.016-3.018v3.448c0 .275-.225.5-.503.5a.5.5 0 0 1-.503-.5v-3.448l-3.018 3.019a.51.51 0 0 1-.548.11.5.5 0 0 1-.312-.463v-3.258H2.503a.5.5 0 0 1-.503-.5V5.215l.01-.1c.047-.229.25-.4.493-.4H3.62V1.469l.006-.074a.5.5 0 0 1 .302-.387.51.51 0 0 1 .547.102l3.023 2.92V.687c0-.276.225-.5.503-.5M4.626 9.333v3.984l2.87-2.872v-4.01zm3.877 1.113 2.871 2.871V9.333l-2.87-2.897zm3.733-1.668a.5.5 0 0 1 .145.35v1.145h.612V5.715H9.201zm-9.23 1.495h.613V9.13c0-.131.052-.257.145-.35l3.033-3.064h-3.79zm1.62-5.558H6.76L4.626 2.652zm4.613 0h2.134V2.652z' ),
	'meta_ai'    => array( 'label' => 'Meta AI',     'color' => '#0866FF', 'bg' => '#EBF5FF', 'vb' => 16, 'path' => 'M8.217 5.243C9.145 3.988 10.171 3 11.483 3 13.96 3 16 6.153 16.001 9.907c0 2.29-.986 3.725-2.757 3.725-1.543 0-2.395-.866-3.924-3.424l-.667-1.123-.118-.197a55 55 0 0 0-.53-.877l-1.178 2.08c-1.673 2.925-2.615 3.541-3.923 3.541C1.086 13.632 0 12.217 0 9.973 0 6.388 1.995 3 4.598 3q.477-.001.924.122c.31.086.611.22.913.407.577.359 1.154.915 1.782 1.714m1.516 2.224q-.378-.615-.727-1.133L9 6.326c.845-1.305 1.543-1.954 2.372-1.954 1.723 0 3.102 2.537 3.102 5.653 0 1.188-.39 1.877-1.195 1.877-.773 0-1.142-.51-2.61-2.87zM4.846 4.756c.725.1 1.385.634 2.34 2.001A212 212 0 0 0 5.551 9.3c-1.357 2.126-1.826 2.603-2.581 2.603-.777 0-1.24-.682-1.24-1.9 0-2.602 1.298-5.264 2.846-5.264q.137 0 .27.018' ),
	'meta'       => array( 'label' => 'Meta AI',     'color' => '#0866FF', 'bg' => '#EBF5FF', 'vb' => 16, 'path' => 'M8.217 5.243C9.145 3.988 10.171 3 11.483 3 13.96 3 16 6.153 16.001 9.907c0 2.29-.986 3.725-2.757 3.725-1.543 0-2.395-.866-3.924-3.424l-.667-1.123-.118-.197a55 55 0 0 0-.53-.877l-1.178 2.08c-1.673 2.925-2.615 3.541-3.923 3.541C1.086 13.632 0 12.217 0 9.973 0 6.388 1.995 3 4.598 3q.477-.001.924.122c.31.086.611.22.913.407.577.359 1.154.915 1.782 1.714' ),
	// ── Complétés par le gratuit (paths dessinés maison, viewBox 16). ──
	'gemini'     => array( 'label' => 'Gemini',      'color' => '#4285F4', 'bg' => '#EBF3FE', 'vb' => 16, 'path' => 'M8 0c.38 4.28 3.72 7.62 8 8-4.28.38-7.62 3.72-8 8-.38-4.28-3.72-7.62-8-8 4.28-.38 7.62-3.72 8-8z' ),
	'copilot'    => array( 'label' => 'Copilot',     'color' => '#7C3AED', 'bg' => '#F3EEFE', 'vb' => 16, 'path' => 'M4.5 3h7A2.5 2.5 0 0 1 14 5.5v5a2.5 2.5 0 0 1-2.5 2.5h-7A2.5 2.5 0 0 1 2 10.5v-5A2.5 2.5 0 0 1 4.5 3zm.7 3.7a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6zm5.6 0a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6z' ),
	'you'        => array( 'label' => 'You.com',     'color' => '#F97316', 'bg' => '#FEF0E6', 'vb' => 16, 'path' => 'M3 2h2.6L8 6.2 10.4 2H13L9.3 8.1V14H6.7V8.1L3 2z' ),
	'phind'      => array( 'label' => 'Phind',       'color' => '#16A34A', 'bg' => '#E8F6EE', 'vb' => 16, 'path' => 'M9.5 1L3 9h3.5l0 6L13 7H9.5V1z' ),
	'cohere'     => array( 'label' => 'Cohere',      'color' => '#EF4444', 'bg' => '#FDECEC', 'vb' => 16, 'path' => 'M13.1 11.7A6.5 6.5 0 1 1 13.1 4.3L11 5.8a4 4 0 1 0 0 4.4l2.1 1.5z' ),
	'apple'      => array( 'label' => 'Apple',       'color' => '#333333', 'bg' => '#F1F1F1', 'vb' => 16, 'path' => 'M11.6 8.5c0-1.6 1.3-2.4 1.4-2.5-.8-1.1-2-1.3-2.4-1.3-1-.1-2 .6-2.5.6-.5 0-1.3-.6-2.2-.6-1.1 0-2.2.7-2.8 1.7-1.2 2-.3 5 .9 6.6.6.8 1.2 1.7 2.1 1.7.9 0 1.2-.5 2.2-.5 1 0 1.3.5 2.2.5.9 0 1.5-.8 2.1-1.6.7-.9.9-1.8 1-1.9-.1 0-1.9-.8-2-2.7zM10 3.6c.5-.6.8-1.4.7-2.2-.7 0-1.5.5-2 1-.4.5-.8 1.3-.7 2.1.8.1 1.6-.4 2-.9z' ),
	'common'     => array( 'label' => 'Autres IA',   'color' => '#9CA3AF', 'bg' => '#F3F4F6', 'vb' => 16, 'path' => 'M5 2h6a3 3 0 0 1 3 3v4a3 3 0 0 1-3 3H9.4L6 14.6V12H5a3 3 0 0 1-3-3V5a3 3 0 0 1 3-3zm.8 4.2a1.2 1.2 0 1 0 0 2.4 1.2 1.2 0 0 0 0-2.4zm4.4 0a1.2 1.2 0 1 0 0 2.4 1.2 1.2 0 0 0 0-2.4z' ),
);
// La fusion avec un catalogue préexistant a disparu avec le renommage : elle
// visait le catalogue du plugin payant, qui ne peut de toute façon jamais être
// chargé en même temps (le loader du gratuit s'arrête si le payant est actif).

if ( ! function_exists( 'htsfree_google_g' ) ) {
	function htsfree_google_g( $size = 16 ) {
		$size = absint( $size );
		return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" style="flex-shrink:0"><path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 01-2.2 3.32v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.1z" fill="#4285F4"/><path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/><path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z" fill="#FBBC05"/><path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" fill="#EA4335"/></svg>';
	}
}

if ( ! function_exists( 'htsfree_bleed_spark' ) ) {
	function htsfree_bleed_spark( $data, $color = 'var(--hts-accent)', $h = 50 ) {
		if ( empty( $data ) || count( $data ) < 2 ) return '';
		$W = 400; $pad = 6;
		$max = max( $data ); $min = min( $data ); $range = $max - $min ?: 1;
		$points = array(); $count = count( $data );
		foreach ( $data as $i => $v ) {
			$x = round( $i / max( $count - 1, 1 ) * $W, 1 );
			$y = round( $pad + ( 1 - ( $v - $min ) / $range ) * ( $h - $pad * 2 ), 1 );
			$points[] = "$x,$y";
		}
		$line = implode( ' ', $points );
		$area = "0,$h " . implode( ' ', $points ) . " $W,$h";
		$gid  = 'bleed-' . substr( md5( $color ), 0, 8 );
		$out  = '<div style="margin:0 -24px;overflow:hidden;border-radius:0 0 13px 13px;line-height:0">';
		$out .= '<svg width="100%" height="' . $h . '" viewBox="0 0 ' . $W . ' ' . $h . '" preserveAspectRatio="none" style="display:block">';
		$out .= '<defs><linearGradient id="' . $gid . '" x1="0" x2="0" y1="0" y2="' . $h . '" gradientUnits="userSpaceOnUse"><stop offset="0%" stop-color="' . $color . '" stop-opacity=".2"/><stop offset="100%" stop-color="' . $color . '" stop-opacity=".02"/></linearGradient></defs>';
		$out .= '<polygon points="' . $area . '" fill="url(#' . $gid . ')"/>';
		$out .= '<polyline points="' . $line . '" fill="none" stroke="' . $color . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
		$out .= '</svg></div>';
		return $out;
	}
}

if ( ! function_exists( 'htsfree_ai_logo' ) ) {
	/**
	 * Pastille-logo d'un moteur/robot IA. Ne retourne JAMAIS une chaîne vide :
	 * un slug inconnu du catalogue tombe sur une pastille colorée (initiale du
	 * libellé sur la couleur de HTS_Impact_Tracker::source_color).
	 *
	 * @param string $slug Slug du moteur (chatgpt, claude, gemini, ...).
	 * @param int    $size Taille de la pastille en px.
	 * @return string HTML.
	 */
	function htsfree_ai_logo( $slug, $size = 20 ) {
		global $htsfree_ai_brands;
		$size = max( 8, absint( $size ) );
		$r    = $size > 24 ? '8px' : '50%';
		$b    = is_array( $htsfree_ai_brands ) ? ( $htsfree_ai_brands[ $slug ] ?? null ) : null;
		if ( $b ) {
			$inner = round( $size * 0.6 );
			return '<div style="width:' . $size . 'px;height:' . $size . 'px;border-radius:' . $r . ';background:' . $b['bg'] . ';display:inline-flex;align-items:center;justify-content:center;flex-shrink:0">'
				. '<svg width="' . $inner . '" height="' . $inner . '" viewBox="0 0 ' . $b['vb'] . ' ' . $b['vb'] . '"><path d="' . $b['path'] . '" fill="' . $b['color'] . '"/></svg></div>';
		}
		// Repli : pastille colorée avec l'initiale (jamais de chaîne vide).
		$has_tracker = class_exists( 'HTSFree_Impact_Tracker' );
		$color  = $has_tracker ? HTSFree_Impact_Tracker::source_color( (string) $slug ) : '#6366F1';
		$label  = $has_tracker ? HTSFree_Impact_Tracker::source_label( (string) $slug ) : ucfirst( (string) $slug );
		$letter = strtoupper( mb_substr( trim( (string) $label ) !== '' ? (string) $label : 'IA', 0, 1 ) );
		$fs     = max( 7, (int) round( $size * 0.5 ) );
		return '<div style="width:' . $size . 'px;height:' . $size . 'px;border-radius:' . $r . ';background:' . esc_attr( $color ) . ';color:#fff;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;font-size:' . $fs . 'px;font-weight:600;line-height:1">' . esc_html( $letter ) . '</div>';
	}
}

if ( ! function_exists( 'htsfree_pages_under_50' ) ) {
	/**
	 * Compteur canonique « pages sous 50 » = posts publiés (types suivis) dont le
	 * SCORE DE VISIBILITÉ GLOBAL (_hts_global_score, HTS_Global_Score) est
	 * strictement inférieur à 50. SSOT unique : le dashboard, l'écran Actions et
	 * (à terme) l'écran Cocons affichent tous ce même chiffre. Réutilise le
	 * compteur déjà présent dans le module de score (badge du menu admin), caché
	 * 300 s. Repli à 0 si le module de score n'est pas chargé.
	 *
	 * @return int
	 */
	function htsfree_pages_under_50() {
		$cached = get_transient( 'htsfree_pages_under_50_v1' );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		$count = 0;
		if ( class_exists( 'HTSFree_Global_Score' ) && method_exists( 'HTSFree_Global_Score', 'get_articles_to_fix_count' ) ) {
			$count = (int) HTSFree_Global_Score::get_articles_to_fix_count();
		}
		set_transient( 'htsfree_pages_under_50_v1', $count, 300 );
		return $count;
	}
}

if ( ! function_exists( 'htsfree_actions_model' ) ) :
/**
 * Modèle canonique de l'écran Actions (SSOT du plugin gratuit).
 *
 * Agrégats locaux bornés (scores HTS_Global_Score, santé, cannibalisation,
 * 404, doublons, images sans alt), cachés 300 s dans le transient
 * hts_free_actions_v1. L'écran Actions ET le dashboard consomment le MÊME
 * modèle : le total d'actions (total_units) et le compteur « pages sous 50 »
 * (weak_content) sont donc identiques d'un écran à l'autre.
 *
 * @param bool $force_fresh Ignore le cache (bouton « Analyser », ?htsfree_rescan=1).
 * @return array Modèle complet (compteurs + cartes).
 */
function htsfree_actions_model( $force_fresh = false ) {
	global $wpdb;

	// Le modele embarque des LIBELLES DEJA TRADUITS (titres, descriptions,
	// « Corriger manuellement »...). Une cle unique ferait servir a tous les
	// utilisateurs la langue de celui qui a rempli le cache le premier : sur un
	// site multilingue ou multi-administrateurs, l'ecran s'affichait dans la
	// mauvaise langue pendant 5 minutes. Une cle par locale isole chaque langue.
	$hts_actions_key = 'htsfree_actions_v1_' . get_locale();

	$hts_model = $force_fresh ? false : get_transient( $hts_actions_key );
	if ( is_array( $hts_model ) && ! empty( $hts_model['built_at'] ) ) {
		return $hts_model;
	}

	// URL des écrans de correction (mêmes cibles que l'écran Actions).
	$hts_url_cannibal = admin_url( 'admin.php?page=htsfree-cannibalization' );
	$hts_url_redirect = admin_url( 'admin.php?page=htsfree-redirections' );
	$hts_url_health   = admin_url( 'admin.php?page=htsfree-health' );
	$hts_url_media    = admin_url( 'upload.php?mode=list' );

	// Types de contenu suivis (réglage sitemap, repli post+page) : clause
	// IN(...) bornée pour toutes les requêtes d'agrégation.
	$hts_pt = function_exists( 'htsfree_seo_post_types_list' ) ? htsfree_seo_post_types_list() : array( 'post', 'page' );
	$hts_ph = implode( ',', array_fill( 0, count( $hts_pt ), '%s' ) );

	$hts_model = array(
		'built_at'     => time(),
		'total'        => 0,
		'scored'       => 0,
		'unscored'     => 0,
		'average'      => 0,
		'weak_content' => 0,
		'n404'         => 0,
		'cb_groups'    => 0,
		'cb_critical'  => 0,
		'noalt'        => 0,
		'health_last'  => '',
		'ran_once'     => false,
		'cards'        => array(),
		'facets'       => array( 'meta' => 0, 'links' => 0, 'content' => 0, 'ia' => 0 ),
		'total_units'  => 0,
	);

	/* ── Distribution des scores (HTS_Global_Score, SSOT) ── */
	$hts_worst = array();
	if ( class_exists( 'HTSFree_Global_Score' ) ) {
		$hts_gs   = new HTSFree_Global_Score();
		$hts_dist = (array) $hts_gs->get_distribution();
		$hts_model['total']    = (int) ( $hts_dist['total'] ?? 0 );
		$hts_model['scored']   = (int) ( $hts_dist['scored'] ?? 0 );
		$hts_model['unscored'] = (int) ( $hts_dist['unscored'] ?? 0 );
		$hts_model['average']  = (int) ( $hts_dist['average'] ?? 0 );
		$hts_worst = (array) $hts_gs->get_worst_articles( 12 );
	}

	/* ── Santé technique (résultats stockés, aucune exécution ici) ── */
	$hts_health_results = array();
	if ( class_exists( 'HTSFree_Health_Check' ) ) {
		$hts_hr_opt = get_option( 'htsfree_health_results', null );
		if ( is_array( $hts_hr_opt ) ) {
			$hts_health_results        = (array) ( $hts_hr_opt['results'] ?? array() );
			$hts_model['health_last']  = (string) ( $hts_hr_opt['timestamp'] ?? '' );
		}
	}
	$hts_model['ran_once'] = ( $hts_model['scored'] > 0 ) || ! empty( $hts_health_results );

	/* ── Cannibalisation (groupes stockés) + index page → groupe ── */
	$hts_cb_groups  = array();
	$hts_cb_scanned = '';
	$hts_cb_map     = array();
	if ( class_exists( 'HTSFree_Cannibalization' ) ) {
		$hts_cb      = new HTSFree_Cannibalization();
		$hts_cb_data = (array) $hts_cb->get_groups();
		$hts_cb_groups  = (array) ( $hts_cb_data['groups'] ?? array() );
		$hts_cb_scanned = (string) ( $hts_cb_data['scanned_at'] ?? '' );
		foreach ( $hts_cb_groups as $hts_g ) {
			if ( ( $hts_g['severity'] ?? '' ) === 'critical' ) {
				$hts_model['cb_critical']++;
			}
			foreach ( (array) ( $hts_g['pages'] ?? array() ) as $hts_gp ) {
				$hts_gpid = (int) ( $hts_gp['post_id'] ?? 0 );
				if ( $hts_gpid > 0 && ! isset( $hts_cb_map[ $hts_gpid ] ) ) {
					$hts_cb_map[ $hts_gpid ] = array(
						'keyword'  => (string) ( $hts_g['keyword'] ?? '' ),
						'count'    => (int) ( $hts_g['page_count'] ?? 0 ),
						'severity' => (string) ( $hts_g['severity'] ?? 'warning' ),
					);
				}
			}
		}
		$hts_model['cb_groups'] = count( $hts_cb_groups );
	}
	$hts_model['cb_scanned'] = $hts_cb_scanned;

	/* ── 404 internes en attente (HTS_Redirects) ── */
	if ( class_exists( 'HTSFree_Redirects' ) && method_exists( 'HTSFree_Redirects', 'get_pending_count' ) ) {
		$hts_model['n404'] = (int) HTSFree_Redirects::get_pending_count( true );
	}

	/* ── Requêtes bornées d'agrégation (metas déjà calculées) ── */
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Bounded read-only aggregates for the admin dashboard; every user value is bound via $wpdb->prepare(), the IN() clause uses a dynamically sized %s placeholder list, and the whole model is cached in the hts_free_actions_v1 transient, so per-row caching does not apply.

	// Pages sous 50 (score de visibilité global) : compteur canonique unique,
	// partagé avec le dashboard et l'écran Cocons via hts_free_pages_under_50().
	$hts_model['weak_content'] = htsfree_pages_under_50();

	// Pages sans meta title personnalisé (repli sur le titre WordPress).
	$hts_missing_title_set = array();
	if ( $hts_model['total'] > 0 ) {
		$hts_mt_rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_hts_meta_title' AND pm.meta_value <> ''
				 WHERE p.post_status = 'publish' AND p.post_type IN ({$hts_ph}) AND pm.meta_id IS NULL
				 ORDER BY p.ID DESC LIMIT 100",
				$hts_pt
			)
		);
		foreach ( (array) $hts_mt_rows as $hts_mt_id ) {
			$hts_missing_title_set[ (int) $hts_mt_id ] = true;
		}
	}

	// Titres strictement identiques entre plusieurs pages (doublons).
	$hts_dup_titles = array();
	if ( $hts_model['total'] > 1 ) {
		$hts_dup_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_title, COUNT(*) AS c FROM {$wpdb->posts}
				 WHERE post_status = 'publish' AND post_type IN ({$hts_ph}) AND post_title <> ''
				 GROUP BY post_title HAVING c > 1 ORDER BY c DESC LIMIT 6",
				$hts_pt
			)
		);
		foreach ( (array) $hts_dup_rows as $hts_d ) {
			$hts_dup_titles[] = array( 'title' => (string) $hts_d->post_title, 'count' => (int) $hts_d->c );
		}
	}

	// Images de la médiathèque sans texte alternatif (même agrégat borné
	// que le mini « To do » du dashboard, pour des chiffres cohérents).
	$hts_model['noalt'] = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attachment_image_alt'
			 WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s
			   AND ( pm.meta_id IS NULL OR pm.meta_value = '' )",
			'image/%'
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	/* =====================================================================
	 * CARTES PAGE — une carte par page problématique (grain du payant).
	 * Sources : get_worst_articles(12) + _hts_onpage_detail.issues[] +
	 * _hts_meta_score_detail + _hts_schema_type + noindex + cannibalisation.
	 * ================================================================== */
	$hts_sev_rank = array( 'critical' => 0, 'warning' => 1, 'notice' => 2 );
	$hts_cards    = array();

	foreach ( $hts_worst as $hts_w ) {
		$hts_pid   = (int) ( $hts_w['post_id'] ?? 0 );
		$hts_score = (int) ( $hts_w['score'] ?? 0 );
		if ( ! $hts_pid ) {
			continue;
		}

		// Détails déjà en base (1 requête meta par page, 12 pages max).
		$hts_op       = get_post_meta( $hts_pid, '_hts_onpage_detail', true );
		$hts_op       = is_array( $hts_op ) ? $hts_op : array();
		$hts_issues   = (array) ( $hts_op['issues'] ?? array() );
		$hts_crit     = array();
		foreach ( (array) ( $hts_op['criteria'] ?? array() ) as $hts_cr ) {
			if ( isset( $hts_cr['id'] ) ) {
				$hts_crit[ $hts_cr['id'] ] = array( 'score' => (int) ( $hts_cr['score'] ?? 0 ), 'max' => (int) ( $hts_cr['max'] ?? 0 ), 'detail' => (string) ( $hts_cr['detail'] ?? '' ) );
			}
		}
		$hts_meta_score  = (int) get_post_meta( $hts_pid, '_hts_meta_score', true );
		$hts_meta_detail = get_post_meta( $hts_pid, '_hts_meta_score_detail', true );
		$hts_meta_detail = is_array( $hts_meta_detail ) ? $hts_meta_detail : array();
		$hts_mcrit       = array();
		$hts_meta_max    = 0;
		foreach ( (array) ( $hts_meta_detail['criteria'] ?? array() ) as $hts_mc ) {
			if ( isset( $hts_mc['id'] ) ) {
				$hts_mcrit[ $hts_mc['id'] ] = array( 'score' => (int) ( $hts_mc['score'] ?? 0 ), 'max' => (int) ( $hts_mc['max'] ?? 0 ), 'detail' => (string) ( $hts_mc['detail'] ?? '' ) );
			}
			$hts_meta_max += (int) ( $hts_mc['max'] ?? 0 );
		}
		$hts_schema_type = (string) get_post_meta( $hts_pid, '_hts_schema_type', true );
		$hts_is_noindex  = class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'is_noindex' )
			? (bool) HTSFree_Robots::is_noindex( $hts_pid )
			: false;
		$hts_published   = ( 'publish' === get_post_status( $hts_pid ) );

		$hts_edit = (string) ( $hts_w['edit_url'] ?? '' );
		if ( '' === $hts_edit ) {
			$hts_edit = (string) get_edit_post_link( $hts_pid, 'raw' );
		}

		$hts_actions = array();   // Lignes d'action : facet, label, sugg, fix_url, fix_label, units.
		$hts_signals = array();   // Sous-ligne de signaux réels.
		$hts_rec_onpage = 0;      // Points on-page récupérables (grille /100).
		$hts_rec_meta   = 0;      // Points meta bruts récupérables (avant normalisation).
		$hts_rec_tech   = 0;      // Points tech récupérables (grille /100).

		if ( $hts_score > 0 ) {
			/* translators: %d: page score out of 100. */
			$hts_signals[] = sprintf( __( 'Score %d/100', 'hack-the-seo' ), $hts_score );
		}

		/* ── Images sans alt (issues on-page, une seule ligne groupée) ── */
		$hts_alt_types = array( 'img_no_alt', 'img_empty_alt', 'featured_no_alt', 'img_generic_alt', 'featured_generic_alt', 'generic_alt' );
		$hts_alt_ct    = 0;
		$hts_no_img    = false;
		$hts_h1_multi  = 0;
		$hts_h1_nokw   = false;
		$hts_headings  = false;
		foreach ( $hts_issues as $hts_iss ) {
			$hts_it = (string) ( $hts_iss['type'] ?? '' );
			if ( in_array( $hts_it, $hts_alt_types, true ) ) {
				$hts_alt_ct++;
			} elseif ( 'no_images' === $hts_it ) {
				$hts_no_img = true;
			} elseif ( 'h1_multiple' === $hts_it ) {
				$hts_h1_multi = max( 2, (int) preg_replace( '/\D/', '', (string) ( $hts_iss['detail'] ?? '' ) ) );
			} elseif ( 'h1_no_keyword' === $hts_it ) {
				$hts_h1_nokw = true;
			} elseif ( in_array( $hts_it, array( 'no_headings', 'no_h2', 'heading_skip' ), true ) ) {
				$hts_headings = true;
			}
		}

		if ( $hts_alt_ct > 0 ) {
			$hts_actions[] = array(
				'facet'     => 'content',
				/* translators: %s: number of images missing alt text on this page. */
				'label'     => sprintf( _n( 'Add alt text to %s image', 'Add alt text to %s images', $hts_alt_ct, 'hack-the-seo' ), number_format_i18n( $hts_alt_ct ) ),
				'sugg'      => __( 'Describe each image so Google and AI assistants can read it. The editor lists every image of the page.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => $hts_alt_ct,
			);
			/* translators: %s: number of images missing alt text. */
			$hts_signals[] = sprintf( _n( '%s image without alt', '%s images without alt', $hts_alt_ct, 'hack-the-seo' ), number_format_i18n( $hts_alt_ct ) );
			if ( isset( $hts_crit['images'] ) ) {
				$hts_rec_onpage += max( 0, 20 - $hts_crit['images']['score'] );
			}
		} elseif ( $hts_no_img ) {
			$hts_actions[] = array(
				'facet'     => 'content',
				'label'     => __( 'Add at least one image', 'hack-the-seo' ),
				'sugg'      => __( 'Pages with an illustrated content rank better and get picked up in image search.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			if ( isset( $hts_crit['images'] ) ) {
				$hts_rec_onpage += max( 0, 20 - $hts_crit['images']['score'] );
			}
		}

		/* ── H1 ── */
		if ( $hts_h1_multi > 0 ) {
			$hts_actions[] = array(
				'facet'     => 'content',
				'label'     => __( 'Keep a single H1', 'hack-the-seo' ),
				/* translators: %d: number of H1 tags detected. */
				'sugg'      => sprintf( __( '%d H1 tags detected. Turn the extra ones into H2 so Google reads one main heading.', 'hack-the-seo' ), $hts_h1_multi ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			/* translators: %d: number of H1 tags. */
			$hts_signals[] = sprintf( __( '%d H1 tags', 'hack-the-seo' ), $hts_h1_multi );
			if ( isset( $hts_crit['h1'] ) ) {
				$hts_rec_onpage += max( 0, 14 - $hts_crit['h1']['score'] );
			}
		} elseif ( $hts_h1_nokw ) {
			$hts_actions[] = array(
				'facet'     => 'content',
				'label'     => __( 'Put the focus keyword in the H1', 'hack-the-seo' ),
				'sugg'      => __( 'The main heading does not contain your keyword. Rework it so the page topic is obvious.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			if ( isset( $hts_crit['h1'] ) ) {
				$hts_rec_onpage += max( 0, 20 - $hts_crit['h1']['score'] );
			}
		}

		/* ── Structure Hn ── */
		if ( $hts_headings ) {
			$hts_actions[] = array(
				'facet'     => 'content',
				'label'     => __( 'Structure the page with H2/H3 subheadings', 'hack-the-seo' ),
				'sugg'      => isset( $hts_crit['headings'] ) && '' !== $hts_crit['headings']['detail']
					? $hts_crit['headings']['detail']
					: __( 'A clear heading hierarchy helps readers, Google and AI assistants scan the page.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			if ( isset( $hts_crit['headings'] ) ) {
				$hts_rec_onpage += max( 0, 15 - $hts_crit['headings']['score'] );
			}
		}

		/* ── Contenu mince (critère longueur sous le palier « Good ») ── */
		if ( isset( $hts_crit['length'] ) && $hts_crit['length']['score'] < 8 ) {
			$hts_actions[] = array(
				'facet'     => 'content',
				'label'     => __( 'Enrich the thin content', 'hack-the-seo' ),
				'sugg'      => '' !== $hts_crit['length']['detail']
					? $hts_crit['length']['detail']
					: __( 'Aim for 800+ words: cover the questions your readers actually ask.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			$hts_rec_onpage += max( 0, 8 - $hts_crit['length']['score'] );
		}

		/* ── Metas : titre SEO manquant / titre ou description à réécrire ── */
		if ( isset( $hts_missing_title_set[ $hts_pid ] ) ) {
			$hts_actions[] = array(
				'facet'     => 'meta',
				'label'     => __( 'Write a custom SEO title', 'hack-the-seo' ),
				'sugg'      => __( 'This page falls back to the WordPress title. Set an SEO title to control what Google shows.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			$hts_signals[] = __( 'SEO title missing', 'hack-the-seo' );
			if ( isset( $hts_mcrit['title_length'] ) ) {
				$hts_rec_meta += max( 0, 15 - $hts_mcrit['title_length']['score'] );
			}
		} elseif ( $hts_meta_score > 0 && $hts_meta_score < 50 && isset( $hts_mcrit['title_length'] ) && $hts_mcrit['title_length']['score'] < 11 ) {
			$hts_actions[] = array(
				'facet'     => 'meta',
				'label'     => __( 'Improve the SEO title', 'hack-the-seo' ),
				'sugg'      => '' !== $hts_mcrit['title_length']['detail']
					? $hts_mcrit['title_length']['detail']
					: __( 'Too short or too long for Google results. Aim for 50 to 60 characters.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			$hts_rec_meta += max( 0, 15 - $hts_mcrit['title_length']['score'] );
		}
		if ( $hts_meta_score > 0 && $hts_meta_score < 50 && isset( $hts_mcrit['desc_length'] ) && $hts_mcrit['desc_length']['score'] < 11 ) {
			$hts_actions[] = array(
				'facet'     => 'meta',
				'label'     => 0 === $hts_mcrit['desc_length']['score']
					? __( 'Write a meta description', 'hack-the-seo' )
					: __( 'Improve the meta description', 'hack-the-seo' ),
				'sugg'      => '' !== $hts_mcrit['desc_length']['detail']
					? $hts_mcrit['desc_length']['detail']
					: __( 'Google truncates or rewrites weak descriptions. Aim for 140 to 160 characters.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			$hts_rec_meta += max( 0, 15 - $hts_mcrit['desc_length']['score'] );
		}

		/* ── Noindex suspect (page publiée mais cachée de Google) ── */
		if ( $hts_is_noindex && $hts_published ) {
			$hts_actions[] = array(
				'facet'     => 'meta',
				'label'     => __( 'Published but set to noindex', 'hack-the-seo' ),
				'sugg'      => __( 'Google is told to ignore this page. Remove noindex in the editor if it should rank.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			$hts_signals[] = __( 'noindex', 'hack-the-seo' );
			$hts_rec_tech += 20;
		}

		/* ── Schema désactivé (visibilité IA et résultats enrichis) ── */
		if ( 'none' === $hts_schema_type ) {
			$hts_actions[] = array(
				'facet'     => 'ia',
				'label'     => __( 'Turn structured data back on', 'hack-the-seo' ),
				'sugg'      => __( 'Schema is disabled on this page. Google and AI assistants use it to understand and cite your content.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
			$hts_rec_tech += 15;
		}

		/* ── Cannibalisation : la page appartient à un groupe concurrent ── */
		if ( isset( $hts_cb_map[ $hts_pid ] ) ) {
			$hts_cbp = $hts_cb_map[ $hts_pid ];
			$hts_actions[] = array(
				'facet'     => 'content',
				/* translators: %s: number of other pages competing for the same keyword. */
				'label'     => sprintf( _n( 'Competing with %s other page', 'Competing with %s other pages', max( 1, $hts_cbp['count'] - 1 ), 'hack-the-seo' ), number_format_i18n( max( 1, $hts_cbp['count'] - 1 ) ) ),
				'sugg'      => '' !== $hts_cbp['keyword']
					/* translators: %s: the shared keyword of the competing group. */
					? sprintf( __( 'Several pages target "%s". Merge, redirect or differentiate them from the Competing pages screen.', 'hack-the-seo' ), $hts_cbp['keyword'] )
					: __( 'Several pages fight for the same keyword. Merge, redirect or differentiate them.', 'hack-the-seo' ),
				'fix_url'   => $hts_url_cannibal,
				'fix_label' => __( 'Open Competing pages', 'hack-the-seo' ),
				'units'     => 1,
			);
			$hts_signals[] = __( 'competing group', 'hack-the-seo' );
		}

		/* ── Repli : page < 50 sans issue précise en base ── */
		if ( empty( $hts_actions ) && $hts_score > 0 && $hts_score < 50 ) {
			$hts_actions[] = array(
				'facet'     => 'content',
				'label'     => __( 'Open the editor panel to fix this page', 'hack-the-seo' ),
				'sugg'      => __( 'The Hack The SEO panel in the editor lists what to improve, point by point: length, headings, images, links.', 'hack-the-seo' ),
				'fix_url'   => $hts_edit,
				'fix_label' => __( 'Fix manually', 'hack-the-seo' ),
				'units'     => 1,
			);
		}

		if ( empty( $hts_actions ) ) {
			continue; // Page saine ou non analysée sans signal : pas de carte vide.
		}

		/* ── Score projeté : estimation locale documentée en tête de fichier ── */
		$hts_rec_meta_pct = ( $hts_meta_max > 0 ) ? ( $hts_rec_meta / $hts_meta_max ) * 100 : 0;
		$hts_delta        = (int) round( 0.30 * $hts_rec_onpage + 0.25 * $hts_rec_meta_pct + 0.20 * $hts_rec_tech );
		$hts_projected    = ( $hts_score > 0 && $hts_delta > 0 ) ? min( 100, $hts_score + $hts_delta ) : $hts_score;

		/* ── Priorité de la carte (spec : critique / avertissement / notice) ── */
		$hts_card_sev = 'notice';
		if ( ( $hts_score > 0 && $hts_score < 40 )
			|| ( $hts_is_noindex && $hts_published )
			|| ( isset( $hts_cb_map[ $hts_pid ] ) && 'critical' === $hts_cb_map[ $hts_pid ]['severity'] ) ) {
			$hts_card_sev = 'critical';
		} elseif ( ( $hts_score >= 40 && $hts_score < 60 ) || $hts_alt_ct > 0 || $hts_h1_multi > 0 || ( $hts_meta_score > 0 && $hts_meta_score < 50 ) ) {
			$hts_card_sev = 'warning';
		}

		$hts_units = 0;
		foreach ( $hts_actions as $hts_a ) {
			$hts_units += (int) $hts_a['units'];
		}

		$hts_ptype = (string) get_post_type( $hts_pid );
		$hts_title = (string) ( $hts_w['title'] ?? '' );
		if ( '' === $hts_title ) {
			$hts_title = __( '(no title)', 'hack-the-seo' );
		}

		$hts_cards[] = array(
			'kind'      => 'page',
			'post_id'   => $hts_pid,
			'title'     => $hts_title,
			'ptype'     => $hts_ptype,
			'edit'      => $hts_edit,
			'view'      => (string) ( $hts_w['url'] ?? '' ),
			'score'     => $hts_score,
			'projected' => $hts_projected,
			'sev'       => $hts_card_sev,
			'signals'   => array_slice( $hts_signals, 0, 3 ),
			'actions'   => array_slice( $hts_actions, 0, 6 ),
			'units'     => $hts_units,
		);
	}

	/* =====================================================================
	 * CARTES SITE — diagnostics non rattachés à une page unique.
	 * Même composant carte, CTA vers les écrans locaux. 100 % réel.
	 * ================================================================== */

	// 404 en attente → écran Redirections.
	if ( $hts_model['n404'] > 0 ) {
		$hts_cards[] = array(
			'kind'    => 'site',
			'icon'    => 'link',
			/* translators: %s: number of broken URLs (404). */
			'title'   => sprintf( _n( '%s URL not found (404)', '%s URLs not found (404)', $hts_model['n404'], 'hack-the-seo' ), number_format_i18n( $hts_model['n404'] ) ),
			'sev'     => $hts_model['n404'] > 50 ? 'critical' : 'warning',
			'signals' => array( __( 'Visitors and robots are landing on missing pages', 'hack-the-seo' ) ),
			'actions' => array(
				array(
					'facet'     => 'links',
					'label'     => __( 'Redirect the broken URLs', 'hack-the-seo' ),
					'sugg'      => __( 'Send each dead URL to a relevant page so visitors and Google stop hitting a wall.', 'hack-the-seo' ),
					'fix_url'   => $hts_url_redirect,
					'fix_label' => __( 'Open Redirects & 404s', 'hack-the-seo' ),
					'units'     => $hts_model['n404'],
				),
			),
			'units'   => $hts_model['n404'],
		);
	}

	// Groupes en cannibalisation → écran Cannibalisation.
	if ( $hts_model['cb_groups'] > 0 ) {
		$hts_cb_lines = array();
		foreach ( array_slice( $hts_cb_groups, 0, 3 ) as $hts_g ) {
			$hts_gkw = (string) ( $hts_g['keyword'] ?? '' );
			if ( '' === $hts_gkw ) {
				$hts_gkw = (string) ( $hts_g['pillar_title'] ?? __( '(untitled group)', 'hack-the-seo' ) );
			}
			// Le compte est sorti dans une variable AVANT l'appel, et transtypé ici
			// plutôt qu'en ligne, pour deux raisons cumulées :
			// 1. `wp i18n make-pot` perd le domaine — donc n'extrait pas la chaîne —
			//    quand l'argument « count » de _n() est entouré de parenthèses.
			//    Mesuré : `_n( 'a', 'b', $x ?? 0, 'd' )` est extrait, mais
			//    `_n( 'a', 'b', (int) ( $x ?? 0 ), 'd' )` ne l'est pas. Cette chaîne
			//    n'a jamais été proposée à la traduction à cause de ça.
			// 2. Le transtypage reste obligatoire : WP choisit la forme plurielle par
			//    `1 === $count`, une comparaison STRICTE. Un « 1 » chaîne donnerait le
			//    pluriel sur une seule page.
			$hts_gcount = (int) ( $hts_g['page_count'] ?? 0 );
			$hts_cb_lines[] = array(
				'facet'     => 'content',
				/* translators: %s: keyword shared by a group of competing pages. */
				'label'     => sprintf( __( 'Group "%s"', 'hack-the-seo' ), $hts_gkw ),
				/* translators: %s: number of competing pages in the group. */
				'sugg'      => sprintf( _n( '%s competing page. Keep one strong page: merge, redirect or differentiate.', '%s competing pages. Keep one strong page: merge, redirect or differentiate.', $hts_gcount, 'hack-the-seo' ), number_format_i18n( $hts_gcount ) ),
				'fix_url'   => $hts_url_cannibal,
				'fix_label' => __( 'Open Competing pages', 'hack-the-seo' ),
				'units'     => 1,
			);
		}
		$hts_cards[] = array(
			'kind'    => 'site',
			'icon'    => 'target',
			/* translators: %s: number of groups of competing pages. */
			'title'   => sprintf( _n( '%s group of competing pages', '%s groups of competing pages', $hts_model['cb_groups'], 'hack-the-seo' ), number_format_i18n( $hts_model['cb_groups'] ) ),
			'sev'     => $hts_model['cb_critical'] > 0 ? 'critical' : 'warning',
			'signals' => array( __( 'Pages fighting for the same Google position', 'hack-the-seo' ) ),
			'actions' => $hts_cb_lines,
			'units'   => $hts_model['cb_groups'],
		);
	}

	// Titres en double → liste des contenus filtrée sur le titre.
	if ( ! empty( $hts_dup_titles ) ) {
		$hts_dup_lines = array();
		foreach ( array_slice( $hts_dup_titles, 0, 3 ) as $hts_d ) {
			$hts_dup_lines[] = array(
				'facet'     => 'meta',
				/* translators: %s: the duplicated page title. */
				'label'     => sprintf( __( 'Duplicate title: "%s"', 'hack-the-seo' ), $hts_d['title'] ),
				/* translators: %s: number of pages sharing this exact title. */
				'sugg'      => sprintf( _n( '%s page shares this exact title. Make each title unique so Google picks the right one.', '%s pages share this exact title. Make each title unique so Google picks the right one.', $hts_d['count'], 'hack-the-seo' ), number_format_i18n( $hts_d['count'] ) ),
				'fix_url'   => add_query_arg( 's', rawurlencode( $hts_d['title'] ), admin_url( 'edit.php' ) ),
				'fix_label' => __( 'Find the pages', 'hack-the-seo' ),
				'units'     => 1,
			);
		}
		$hts_cards[] = array(
			'kind'    => 'site',
			'icon'    => 'file',
			/* translators: %s: number of duplicated titles. */
			'title'   => sprintf( _n( '%s duplicate title', '%s duplicate titles', count( $hts_dup_titles ), 'hack-the-seo' ), number_format_i18n( count( $hts_dup_titles ) ) ),
			'sev'     => 'warning',
			'signals' => array( __( 'Several pages share the exact same title', 'hack-the-seo' ) ),
			'actions' => $hts_dup_lines,
			'units'   => count( $hts_dup_titles ),
		);
	}

	// Images de la médiathèque sans alt → médiathèque en vue liste.
	if ( $hts_model['noalt'] > 0 ) {
		$hts_cards[] = array(
			'kind'    => 'site',
			'icon'    => 'eye',
			/* translators: %s: number of Media Library images without alt text. */
			'title'   => sprintf( _n( '%s image without alt text in the Media Library', '%s images without alt text in the Media Library', $hts_model['noalt'], 'hack-the-seo' ), number_format_i18n( $hts_model['noalt'] ) ),
			'sev'     => 'notice',
			'signals' => array( __( 'Google does not index images without a description', 'hack-the-seo' ) ),
			'actions' => array(
				array(
					'facet'     => 'content',
					'label'     => __( 'Describe the images', 'hack-the-seo' ),
					'sugg'      => __( 'Open the Media Library in list view and fill the alternative text column.', 'hack-the-seo' ),
					'fix_url'   => $hts_url_media,
					'fix_label' => __( 'Open the Media Library', 'hack-the-seo' ),
					'units'     => $hts_model['noalt'],
				),
			),
			'units'   => $hts_model['noalt'],
		);
	}

	// Tests santé en échec / avertissement → écran Santé.
	if ( ! empty( $hts_health_results ) ) {
		$hts_health_labels = array(
			'canonical'         => __( 'Canonical URLs', 'hack-the-seo' ),
			'meta_tags'         => __( 'Meta coverage', 'hack-the-seo' ),
			'redirects'         => __( 'Redirect rules', 'hack-the-seo' ),
			'schema_jsonld'     => __( 'Schema output', 'hack-the-seo' ),
			'sitemap_xml'       => __( 'XML sitemap', 'hack-the-seo' ),
			'html_fingerprints' => __( 'Duplicate tags', 'hack-the-seo' ),
			'content_extractor' => __( 'Content extraction', 'hack-the-seo' ),
			'cache_system'      => __( 'Cache system', 'hack-the-seo' ),
		);
		$hts_health_lines = array();
		$hts_health_fail  = 0;
		foreach ( $hts_health_labels as $hts_hk => $hts_hl ) {
			if ( ! isset( $hts_health_results[ $hts_hk ] ) || ! is_array( $hts_health_results[ $hts_hk ] ) ) {
				continue;
			}
			$hts_hs = (string) ( $hts_health_results[ $hts_hk ]['status'] ?? 'ok' );
			if ( 'fail' !== $hts_hs && 'warn' !== $hts_hs ) {
				continue;
			}
			if ( 'fail' === $hts_hs ) {
				$hts_health_fail++;
			}
			$hts_health_lines[] = array(
				'facet'     => 'links',
				'label'     => $hts_hl,
				'sugg'      => (string) ( $hts_health_results[ $hts_hk ]['message'] ?? '' ),
				'fix_url'   => $hts_url_health,
				'fix_label' => __( 'Open Health', 'hack-the-seo' ),
				'units'     => 1,
			);
		}
		if ( ! empty( $hts_health_lines ) ) {
			$hts_cards[] = array(
				'kind'    => 'site',
				'icon'    => 'shield',
				/* translators: %s: number of technical checks that need attention. */
				'title'   => sprintf( _n( '%s technical check needs attention', '%s technical checks need attention', count( $hts_health_lines ), 'hack-the-seo' ), number_format_i18n( count( $hts_health_lines ) ) ),
				'sev'     => $hts_health_fail > 0 ? 'critical' : 'warning',
				'signals' => array( __( 'Sitemap, schema, redirects and duplicate tags, checked locally', 'hack-the-seo' ) ),
				'actions' => array_slice( $hts_health_lines, 0, 6 ),
				'units'   => count( $hts_health_lines ),
			);
		}
	}

	/* ── Tri : sévérité puis pages (score croissant) avant cartes site ── */
	usort( $hts_cards, function ( $a, $b ) use ( $hts_sev_rank ) {
		$ra = isset( $hts_sev_rank[ $a['sev'] ] ) ? $hts_sev_rank[ $a['sev'] ] : 3;
		$rb = isset( $hts_sev_rank[ $b['sev'] ] ) ? $hts_sev_rank[ $b['sev'] ] : 3;
		if ( $ra !== $rb ) {
			return $ra - $rb;
		}
		$fa = ( 'page' === $a['kind'] ) ? 0 : 1;
		$fb = ( 'page' === $b['kind'] ) ? 0 : 1;
		if ( $fa !== $fb ) {
			return $fa - $fb;
		}
		if ( 'page' === $a['kind'] ) {
			return (int) $a['score'] - (int) $b['score'];
		}
		return (int) $b['units'] - (int) $a['units'];
	} );

	/* ── Compteurs de facettes + total (unités réelles) ── */
	foreach ( $hts_cards as $hts_c ) {
		foreach ( $hts_c['actions'] as $hts_a ) {
			$hts_fk = isset( $hts_model['facets'][ $hts_a['facet'] ] ) ? $hts_a['facet'] : 'content';
			$hts_model['facets'][ $hts_fk ] += (int) $hts_a['units'];
			$hts_model['total_units']       += (int) $hts_a['units'];
		}
	}
	$hts_model['cards'] = $hts_cards;

	set_transient( $hts_actions_key, $hts_model, 300 );

	return $hts_model;
}
endif;

if ( ! function_exists( 'htsfree_actions_total' ) ) {
	/**
	 * Total d'actions locales à faire, tel que l'écran Actions le compte
	 * (somme des unités de toutes les cartes). Lit le MÊME modèle caché que
	 * l'écran Actions, donc le hero du dashboard et le hero de l'écran Actions
	 * affichent un total strictement identique.
	 *
	 * @return int
	 */
	function htsfree_actions_total() {
		$model = htsfree_actions_model();
		return (int) ( $model['total_units'] ?? 0 );
	}
}

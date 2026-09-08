<?php
defined( 'ABSPATH' ) || exit;
/**
 * Autochargeur PSR-4 des deux bibliothèques MCP embarquées.
 *
 * On n'embarque PAS l'autochargeur Jetpack livré avec mcp-adapter : c'est une
 * source connue de conflits entre extensions, et il tire 20 fichiers de plus
 * pour rien. Vingt lignes suffisent.
 *
 * ⚠️ Les namespaces de nos deux copies sont PRÉFIXÉS ( `HTSFree\Vendor\WP\MCP`
 * au lieu de `WP\MCP` ). Sans ce cloisonnement, notre copie entrerait en
 * collision avec celles des autres extensions : sur un seul WordPress de test
 * on a relevé WooCommerce en `0.1.0`, Rank Math en `0.4.1` et Novamira en
 * `0.5.0`. Une classe ne se redéclarant pas, le premier chargé gagne et tous
 * les autres tournent contre une API qui n'est pas la leur.
 *
 * @since 1.1.0
 */

class HTSFree_MCP_Autoloader {

	/** Préfixe de namespace => dossier, relatif à la racine du plugin. */
	const MAP = array(
		'HTSFree\\Vendor\\WP\\MCP\\'       => 'vendor/wp-mcp/adapter/',
		'HTSFree\\Vendor\\WP\\McpSchema\\' => 'vendor/wp-mcp/schema/',
	);

	/** @var bool */
	private static $registered = false;

	/**
	 * Enregistre l'autochargeur, une seule fois.
	 */
	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		spl_autoload_register( array( __CLASS__, 'load' ), true, false );
	}

	/**
	 * Résout une classe des deux namespaces embarqués.
	 *
	 * @param string $class Nom pleinement qualifié.
	 * @return void
	 */
	public static function load( $class ) {
		foreach ( self::MAP as $prefix => $dir ) {
			if ( 0 !== strpos( $class, $prefix ) ) {
				continue;
			}
			$relative = substr( $class, strlen( $prefix ) );
			$relative = str_replace( '\\', '/', $relative );
			$path     = HTSFREE_PATH . $dir . $relative . '.php';

			// Garde de traversée : on ne charge que sous notre propre dossier.
			$base = realpath( HTSFREE_PATH . $dir );
			$real = realpath( $path );
			if ( false === $base || false === $real || 0 !== strpos( $real, $base ) ) {
				return;
			}
			require_once $real;
			return;
		}
	}
}

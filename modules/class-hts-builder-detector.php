<?php
/**
 * HTS Builder Detector -- Detects which page builder manages a specific post.
 * Used by actions to choose the correct content modification strategy.
 * PHP 7.4 compatible.
 * @since 3.21.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class HTSFree_Builder_Detector {

    const CLASSIC   = 'classic';
    const BLOCK     = 'block';
    const ELEMENTOR = 'elementor';
    const DIVI      = 'divi';
    const BRICKS    = 'bricks';
    const OXYGEN    = 'oxygen';
    const UNKNOWN   = 'unknown';

    /**
     * Detect the builder used for a specific post.
     */
    public static function detect_for_post( $post_id ) {
        $post = get_post( (int) $post_id );
        if ( ! $post ) return self::UNKNOWN;

        // Elementor
        $el_mode = get_post_meta( $post_id, '_elementor_edit_mode', true );
        // v1.1.24 : Elementor data without the "builder" mode = page no longer built with Elementor, judged on post_content below.
        if ( $el_mode === 'builder' ) return self::ELEMENTOR;

        // Divi
        $divi_use = get_post_meta( $post_id, '_et_pb_use_builder', true );
        if ( $divi_use === 'on' || strpos( $post->post_content, '[et_pb_section' ) !== false ) return self::DIVI;

        // Bricks
        if ( get_post_meta( $post_id, '_bricks_page_content_2', true ) ) return self::BRICKS;

        // Oxygen
        if ( get_post_meta( $post_id, 'ct_builder_shortcodes', true ) ) return self::OXYGEN;

        // Gutenberg blocks
        if ( strpos( $post->post_content, '<!-- wp:' ) !== false ) return self::BLOCK;

        // Classic
        if ( ! empty( trim( $post->post_content ) ) ) return self::CLASSIC;

        return self::UNKNOWN;
    }

    /**
     * Check if post_content modifications are visible on the frontend for this builder.
     */
    public static function is_post_content_visible( $builder ) {
        return in_array( $builder, array( self::CLASSIC, self::BLOCK ), true );
    }

    /**
     * Get the rendered HTML of a post's frontend (for visibility checking).
     * Cached per request via static var.
     */
    /**
     * v3.24.1: $fresh param forces re-fetch. TTL 1h → 60s to avoid stale rollbacks.
     */
    public static function get_rendered_content( $post_id, $fresh = false ) {
        static $cache = array();
        $post_id = (int) $post_id;
        $tkey = 'htsfree_rendered_' . $post_id;

        if ( $fresh ) {
            unset( $cache[ $post_id ] );
            delete_transient( $tkey );
            // v3.61.0 (MAILLAGE-5): invalider aussi le rendu builder-aware partagé.
            if ( class_exists( 'HTS_Rendered_Content' ) ) {
                HTS_Rendered_Content::invalidate( $post_id );
            }
        }

        if ( isset( $cache[ $post_id ] ) ) return $cache[ $post_id ];

        $tcached = get_transient( $tkey );
        if ( $tcached !== false ) { $cache[ $post_id ] = $tcached; return $tcached; }

        // v3.61.0 (MAILLAGE-5) — Source primaire : rendu local builder-aware.
        // L'ancienne implémentation dépendait d'un wp_remote_get loopback vers la
        // permalink, qui échoue silencieusement sur de nombreux hébergements
        // mutualisés (loopback bloqué, mur d'auth, cache servant du stale) →
        // HTML vide → faux négatifs "texte non visible" → rollbacks à tort + 5s
        // perdues par appel. Le rendu local (API Elementor + the_content) est
        // fiable, instantané et sans réseau.
        $html = '';
        if ( class_exists( 'HTS_Rendered_Content' ) ) {
            $html = HTS_Rendered_Content::get( $post_id );
        }

        // Fallback ultime : ancien self-fetch HTTP, uniquement si le rendu local
        // est indisponible ET qu'on n'est pas déjà dans une requête loopback HTS
        // (garde anti-récursion préservée).
        if ( ( ! is_string( $html ) || $html === '' ) && empty( $_SERVER['HTTP_X_HTS_INTERNAL_FETCH'] ) ) {
            $url = get_permalink( $post_id );
            if ( $url ) {
                $response = wp_remote_get( $url, array( 'timeout' => 5, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'redirection' => 2, 'headers' => array( 'X-HTS-Internal-Fetch' => '1' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre du COEUR de WordPress (wp-includes/class-wp-http.php) : on l'applique pour ne pas exiger un certificat valide sur une boucle locale.
                $html = ! is_wp_error( $response ) ? wp_remote_retrieve_body( $response ) : '';
            }
        }
        if ( ! is_string( $html ) ) $html = '';

        // v3.24.1: TTL 1h → 60s
        set_transient( $tkey, $html, 60 );
        $cache[ $post_id ] = $html;
        return $html;
    }

    /**
     * Check if a specific text is visible in the rendered frontend of a post.
     * v3.24.1: $fresh param to force re-fetch after writes.
     */
    public static function is_text_visible_on_frontend( $post_id, $text, $fresh = false ) {
        if ( empty( $text ) ) return false;
        $html = self::get_rendered_content( $post_id, $fresh );
        return ! empty( $html ) && stripos( $html, $text ) !== false;
    }

    /**
     * v3.24.1: Auto-invalidate rendered cache after writes.
     */
    public static function init() {
        add_action( 'save_post', array( __CLASS__, 'invalidate_rendered_cache' ), 10, 1 );
    }

    public static function invalidate_rendered_cache( $post_id, $context = array() ) {
        $post_id = (int) $post_id;
        if ( ! $post_id ) return;
        delete_transient( 'htsfree_rendered_' . $post_id );
    }
}

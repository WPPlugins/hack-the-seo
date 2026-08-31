<?php
/**
 * Language Helper — Multilingual support for all modules
 *
 * Detects post language via Polylang, WPML, TranslatePress, or URL pattern.
 * Ensures cocon/maillage/content-doctor/freshness only work within a single language.
 *
 * @since 2.4.2
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class HTSFree_Language {

    /** @var string|null Cached detection method */
    private static $method = null;

    /** @var array Cached post languages */
    private static $cache = array();

    /** @var array|null Per-request memo of the URL-based language list (BUG 8) */
    private static $url_langs = null;

    /**
     * Transient keys for the persisted URL-language scan.
     * BUG 8: site_has_lang_urls()/detect_url_languages() run get_posts() on
     * every uncached front view; the result is site-level and changes rarely,
     * so it is cached 12 h and invalidated on content/plugin-set changes.
     */
    const TRANSIENT_URL_FLAG = 'htsfree_lang_url_flag';
    const TRANSIENT_URL_LIST = 'htsfree_lang_url_list';

    /**
     * Detect which multilingual plugin is active.
     * @return string  polylang|wpml|translatepress|url|none
     */
    public static function detect_method() {
        if ( self::$method !== null ) return self::$method;

        if ( function_exists( 'pll_get_post_language' ) ) {
            self::$method = 'polylang';
        } elseif ( defined( 'ICL_SITEPRESS_VERSION' ) || function_exists( 'wpml_get_language_information' ) ) {
            self::$method = 'wpml';
        } elseif ( class_exists( 'TRP_Translate_Press' ) ) {
            self::$method = 'translatepress';
        } elseif ( self::site_has_lang_urls() ) {
            self::$method = 'url';
        } else {
            self::$method = 'none';
        }

        return self::$method;
    }

    /**
     * Check if the site uses /xx/ language prefixes in URLs.
     */
    private static function site_has_lang_urls() {
        // BUG 8: persist the scan across requests. Stored as '1'/'0' strings so
        // the negative (mono-language) result — the hot path — is cacheable too;
        // get_transient() returns false only when the value is unset.
        $cached = get_transient( self::TRANSIENT_URL_FLAG );
        if ( '1' === $cached || '0' === $cached ) {
            return '1' === $cached;
        }

        $sample = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 30 ) );
        $langs = array();
        foreach ( $sample as $p ) {
            // Reuse the ISO-validated extractor so a stray 2-letter segment
            // (e.g. a category slug) can never be mistaken for a lang prefix.
            $code = self::extract_lang_from_url( get_permalink( $p->ID ) );
            if ( $code ) {
                $langs[ $code ] = true;
            }
        }
        // Conservative: only claim URL-based multilingual when 2+ DISTINCT valid
        // ISO lang prefixes actually coexist. A single /xx/ prefix (mono-language
        // site under one prefix) must NOT flip the site to multilingual, since
        // this drives hreflang/canonical globally.
        $has = count( $langs ) >= 2;
        set_transient( self::TRANSIENT_URL_FLAG, $has ? '1' : '0', 12 * HOUR_IN_SECONDS );
        return $has;
    }

    /**
     * Get the language of a specific post.
     * @param int $post_id
     * @return string  Language code (e.g. 'fr', 'en') or '' if unknown.
     */
    public static function get_post_language( $post_id ) {
        if ( isset( self::$cache[ $post_id ] ) ) return self::$cache[ $post_id ];

        $method = self::detect_method();
        $lang = '';

        switch ( $method ) {
            case 'polylang':
                $lang = pll_get_post_language( $post_id, 'slug' );
                break;

            case 'wpml':
                $info = apply_filters( 'wpml_post_language_details', null, $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre appartenant a WPML : nom impose par WPML.
                if ( is_array( $info ) && ! empty( $info['language_code'] ) ) {
                    $lang = $info['language_code'];
                }
                break;

            case 'translatepress':
                // TranslatePress stores translations in a single post, 
                // the "original" language is the site default
                $lang = self::get_site_default_lang();
                break;

            case 'url':
                $url = get_permalink( $post_id );
                $lang = self::extract_lang_from_url( $url );
                break;
        }

        $lang = strtolower( trim( $lang ) );
        // Normalize: 'fr-fr' → 'fr', 'en-us' → 'en'
        if ( strlen( $lang ) > 2 && strpos( $lang, '-' ) !== false ) {
            $lang = explode( '-', $lang )[0];
        }

        self::$cache[ $post_id ] = $lang;
        return $lang;
    }

    /**
     * Extract language code from URL pattern like /fr/ or /en/.
     */
    public static function extract_lang_from_url( $url ) {
        // Match /xx/ after domain: https://example.com/fr/page-title/
        if ( preg_match( '#^https?://[^/]+/([a-z]{2})(?:/|$)#i', $url, $m ) ) {
            $code = strtolower( $m[1] );
            // Validate it's a real lang code (ISO 639-1)
            $valid = array( 'aa','ab','af','am','ar','as','ay','az','ba','be','bg','bh','bi','bn','bo','br','ca','co','cs','cy','da','de','dz','el','en','eo','es','et','eu','fa','fi','fj','fo','fr','fy','ga','gd','gl','gn','gu','ha','he','hi','hr','hu','hy','ia','id','ie','ik','is','it','ja','jw','ka','kk','kl','km','kn','ko','ks','ku','ky','la','ln','lo','lt','lv','mg','mi','mk','ml','mn','mo','mr','ms','mt','my','na','ne','nl','no','oc','om','or','pa','pl','ps','pt','qu','rm','rn','ro','ru','rw','sa','sd','sg','sh','si','sk','sl','sm','sn','so','sq','sr','ss','st','su','sv','sw','ta','te','tg','th','ti','tk','tl','tn','to','tr','ts','tt','tw','ug','uk','ur','uz','vi','vo','wo','xh','yi','yo','za','zh','zu' );
            if ( in_array( $code, $valid ) ) {
                return $code;
            }
        }
        return '';
    }

    /**
     * Get site default language.
     */
    public static function get_site_default_lang() {
        if ( function_exists( 'pll_default_language' ) ) {
            return pll_default_language( 'slug' );
        }
        $locale = get_locale(); // e.g. 'fr_FR'
        return substr( $locale, 0, 2 );
    }

    /**
     * Get the current admin language (for filtering).
     * Priority: POST param > Polylang admin filter > site default
     */
    public static function get_current_lang() {
        // Explicit param from AJAX or form
        if ( ! empty( $_POST['lang'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only helper; value only selects the current admin language for filtering/display, no state change.
            return sanitize_text_field( wp_unslash( $_POST['lang'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only helper; value only selects the current admin language for filtering/display, no state change.
        }
        if ( ! empty( $_GET['lang'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only helper; value only selects the current admin language for filtering/display, no state change.
            return sanitize_text_field( wp_unslash( $_GET['lang'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only helper; value only selects the current admin language for filtering/display, no state change.
        }

        // Polylang admin language filter
        if ( function_exists( 'pll_current_language' ) ) {
            $l = pll_current_language( 'slug' );
            if ( $l ) return $l;
        }

        // WPML current language
        if ( defined( 'ICL_LANGUAGE_CODE' ) ) {
            return ICL_LANGUAGE_CODE;
        }

        return self::get_site_default_lang();
    }

    /**
     * Get all available languages on the site.
     * @return array  e.g. [ 'fr' => 'Français', 'en' => 'English' ]
     */
    public static function get_available_languages() {
        $method = self::detect_method();

        if ( $method === 'polylang' && function_exists( 'pll_languages_list' ) ) {
            $slugs = pll_languages_list( array( 'fields' => 'slug' ) );
            $names = pll_languages_list( array( 'fields' => 'name' ) );
            return array_combine( $slugs, $names );
        }

        if ( $method === 'wpml' ) {
            $langs = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre appartenant a WPML : son nom est fixe par WPML, le prefixer reviendrait a appeler un filtre qui n'existe pas.
            if ( is_array( $langs ) ) {
                $result = array();
                foreach ( $langs as $l ) {
                    $result[ $l['language_code'] ] = $l['translated_name'];
                }
                return $result;
            }
        }

        if ( $method === 'url' ) {
            return self::detect_url_languages();
        }

        // Single language site
        $default = self::get_site_default_lang();
        $names = array( 'fr' => 'Français', 'en' => 'English', 'es' => 'Español', 'de' => 'Deutsch', 'it' => 'Italiano', 'pt' => 'Português', 'nl' => 'Nederlands', 'ja' => '日本語', 'zh' => '中文' );
        return array( $default => $names[ $default ] ?? $default );
    }

    /**
     * Detect languages from URL patterns across all posts.
     */
    private static function detect_url_languages() {
        // BUG 8: memoize per-request (get_available_languages()/is_multilingual()
        // can call this several times per view) AND persist across requests so
        // the get_posts(200) scan does not repeat on every uncached front view.
        if ( self::$url_langs !== null ) {
            return self::$url_langs;
        }
        $cached = get_transient( self::TRANSIENT_URL_LIST );
        if ( is_array( $cached ) ) {
            self::$url_langs = $cached;
            return $cached;
        }

        $posts = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'posts_per_page' => 200 ) );
        $langs = array();
        $names = array( 'fr' => 'Français', 'en' => 'English', 'es' => 'Español', 'de' => 'Deutsch', 'it' => 'Italiano', 'pt' => 'Português', 'nl' => 'Nederlands', 'ja' => '日本語', 'zh' => '中文', 'ar' => 'العربية', 'ru' => 'Русский', 'ko' => '한국어', 'pl' => 'Polski', 'sv' => 'Svenska', 'tr' => 'Türkçe' );

        foreach ( $posts as $p ) {
            $code = self::extract_lang_from_url( get_permalink( $p->ID ) );
            if ( $code && ! isset( $langs[ $code ] ) ) {
                $langs[ $code ] = $names[ $code ] ?? strtoupper( $code );
            }
        }

        if ( empty( $langs ) ) {
            $default = self::get_site_default_lang();
            $langs[ $default ] = $names[ $default ] ?? $default;
        }

        self::$url_langs = $langs;
        set_transient( self::TRANSIENT_URL_LIST, $langs, 12 * HOUR_IN_SECONDS );
        return $langs;
    }

    /**
     * Check if the site is multilingual (has 2+ languages).
     */
    public static function is_multilingual() {
        return count( self::get_available_languages() ) > 1;
    }

    /**
     * Filter a WP_Query args array to only get posts of a specific language.
     * Works with Polylang, WPML, or returns unmodified for URL-based detection.
     *
     * @param array  $args  WP_Query arguments
     * @param string $lang  Language code
     * @return array  Modified query args
     */
    public static function filter_query_args( $args, $lang = '' ) {
        if ( ! $lang ) $lang = self::get_current_lang();
        if ( ! $lang ) return $args;

        $method = self::detect_method();

        if ( $method === 'polylang' ) {
            $args['lang'] = $lang;
        } elseif ( $method === 'wpml' ) {
            // WPML auto-filters based on current language
            // Force specific language via suppress_filters
            $args['suppress_filters'] = false;
        }
        // For URL-based: we filter post-query (see filter_posts_by_lang)

        return $args;
    }

    /**
     * Filter an array of posts to keep only those matching a language.
     * Useful for URL-based detection where we can't filter at query level.
     *
     * @param array  $posts  Array of WP_Post objects
     * @param string $lang   Language code
     * @return array  Filtered posts
     */
    public static function filter_posts_by_lang( $posts, $lang = '' ) {
        if ( ! $lang ) $lang = self::get_current_lang();
        if ( ! $lang || ! self::is_multilingual() ) return $posts;

        return array_filter( $posts, function( $post ) use ( $lang ) {
            $post_id = is_object( $post ) ? $post->ID : (int) $post;
            $post_lang = HTSFree_Language::get_post_language( $post_id );
            // Keep if same lang, or if we can't detect the lang (empty)
            return $post_lang === $lang || $post_lang === '';
        } );
    }

    /**
     * Get the option key suffixed by language.
     * e.g. 'hts_cocon_data' → 'hts_cocon_data_fr'
     *
     * @param string $base_key
     * @param string $lang
     * @return string
     */
    public static function lang_option_key( $base_key, $lang = '' ) {
        if ( ! $lang ) $lang = self::get_current_lang();
        if ( ! self::is_multilingual() || ! $lang ) return $base_key;
        return $base_key . '_' . $lang;
    }

    /**
     * Clear the per-request in-memory cache (useful during analysis).
     * Does NOT drop the persisted URL-language scan: site-level detection is
     * stable within a run, and clearing the transient would re-trigger the
     * get_posts() scan (BUG 8). Persistent invalidation lives in
     * invalidate_lang_cache(), wired to content/plugin-set changes.
     */
    public static function clear_cache() {
        self::$cache = array();
        self::$method = null;
        self::$url_langs = null;
    }

    /**
     * Drop the persisted URL-language scan (BUG 8). Hooked to save_post,
     * delete_post and plugin activation/deactivation: adding or removing a
     * /xx/ post, or (de)activating a multilingual plugin, can change the answer.
     */
    public static function invalidate_lang_cache() {
        delete_transient( self::TRANSIENT_URL_FLAG );
        delete_transient( self::TRANSIENT_URL_LIST );
        self::$method    = null;
        self::$url_langs = null;
    }
}

/**
 * BUG 8 — keep the persisted URL-language scan fresh. HTS_Language is a static
 * helper with no init() called from the bootstrap, so it wires its own
 * lifecycle hooks here. This file is require_once'd on every boot from
 * hts_free_load_modules(), mirroring the end-of-file self-registration idiom
 * already used by class-hts-permalinks.php.
 */
add_action( 'save_post', array( 'HTSFree_Language', 'invalidate_lang_cache' ) );
add_action( 'delete_post', array( 'HTSFree_Language', 'invalidate_lang_cache' ) );
add_action( 'activated_plugin', array( 'HTSFree_Language', 'invalidate_lang_cache' ) );
add_action( 'deactivated_plugin', array( 'HTSFree_Language', 'invalidate_lang_cache' ) );

<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Advanced Sitemaps v1.0
 *
 * FEATURES:
 *   - Sitemap Index → links to all sub-sitemaps
 *   - Post-type sitemaps (post, page, custom CPTs)
 *   - Image Sitemap (featured + in-content images)
 *   - News Sitemap (Google News, opt-in) + Video Sitemap (detected embeds)
 *   - Taxonomy sitemaps + hreflang alternates
 *   - HTML Sitemap shortcode [htsfree_sitemap]
 *   - Exclusion intelligente : noindex, canonical→autre page, flagged pages
 *   - Disable WP Core Sitemaps
 *   - Dashboard with stats & warnings
 *
 * NOTE (édition gratuite) :
 *   Aucune soumission réseau n'est faite par ce module. La découverte du sitemap
 *   passe par la déclaration dans robots.txt. La notification des moteurs est
 *   assurée par le module IndexNow dédié (opt-in, OFF par défaut).
 *
 * ARCHITECTURE:
 *   Virtual XML files via rewrite rules (no physical files).
 *   Content generated on-the-fly with transient caching (1h).
 *   Invalidated on post save/delete/status change.
 *
 * NAMING:
 *   /sitemap.xml           → Sitemap Index
 *   /sitemap-post.xml      → Posts sitemap
 *   /sitemap-page.xml      → Pages sitemap
 *   /sitemap-images.xml    → Image sitemap
 *   /sitemap-news.xml      → Google News sitemap (opt-in)
 *   /sitemap-video.xml     → Video sitemap
 *
 * @since 3.2.0
 */

class HTSFree_Sitemap {

    /**
     * v3.64.44 (anti-rafale BDD) : cache des images attachées préchargées pour le batch courant
     * du sitemap images (clé = post_parent). null = non préchargé (fallback get_children).
     * @var array<int,array>|null
     */
    private $attached_cache = null;

    /**
     * v1.0.15 : le cron ne doit pas noyer le journal d'activité (200 entrées) avec une
     * ligne par sous-sitemap régénéré. Quand ce drapeau est levé, les générateurs
     * n'écrivent rien : le cron consigne une seule ligne de synthèse.
     * @var bool
     */
    private static $silent_logs = false;

    /**
     * v1.0.15 : journalisation des générateurs, muette pendant le cron.
     * Statique : get_safe_permalink() (statique) journalise aussi une ligne par
     * permalien reconstruit, soit potentiellement une par URL du sitemap.
     *
     * @param string $message Message déjà traduit.
     * @param string $type    info|success|warning|error.
     */
    private static function log( $message, $type = 'info' ) {
        if ( self::$silent_logs ) return;
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( $message, $type, 'sitemap' );
        }
    }

    /* ══════════════════════════════════════════════
     *  CONSTANTS & OPTIONS
     * ══════════════════════════════════════════════ */

    const OPTION_SETTINGS   = 'htsfree_sitemap_settings';
    const OPTION_STATS      = 'htsfree_sitemap_stats';
    const TRANSIENT_PREFIX  = 'htsfree_sitemap_';
    const CACHE_TTL         = 3600; // 1 hour

    /**
     * Known SEO plugins that generate their own sitemaps.
     * Format: 'slug' => array( 'name', 'class_or_function', 'sitemap_disable_filter_or_action' )
     */
    private static $competing_plugins = array(
        'rank-math' => array(
            'name'     => 'Rank Math',
            'detect'   => 'RankMath\\Sitemap\\Sitemap',   // Class exists check
            'detect_fn' => 'rank_math',                    // Function exists fallback
            'disable'  => 'rank_math/sitemap/enable',      // Filter to disable their sitemap
        ),
        'yoast' => array(
            'name'     => 'Yoast SEO',
            'detect'   => 'WPSEO_Sitemaps',
            'detect_fn' => 'wpseo_init',
            'disable'  => 'wpseo_enable_xml_sitemap',
        ),
        'aioseo' => array(
            'name'     => 'All in One SEO',
            'detect'   => 'AIOSEO\\Plugin\\Common\\Sitemap\\Sitemap',
            'detect_fn' => 'aioseo',
            'disable'  => 'aioseo_sitemap_enabled',
        ),
        'seopress' => array(
            'name'     => 'SEOPress',
            'detect'   => 'JEREMIEL\\SeoPress',
            'detect_fn' => 'seopress_init',
            'disable'  => 'seopress_xml_sitemap_enable',
        ),
        'xml-sitemap-generator' => array(
            'name'     => 'Google XML Sitemaps',
            'detect'   => 'GoogleSitemapGenerator',
            'detect_fn' => '',
            'disable'  => '',
        ),
    );

    /**
     * Detect competing sitemap plugins.
     * Returns array of detected plugin info, or empty array.
     */
    public static function detect_competing_plugins() {
        $found = array();
        foreach ( self::$competing_plugins as $slug => $info ) {
            $detected = false;
            if ( ! empty( $info['detect'] ) && class_exists( $info['detect'] ) ) {
                $detected = true;
            }
            if ( ! $detected && ! empty( $info['detect_fn'] ) && function_exists( $info['detect_fn'] ) ) {
                $detected = true;
            }
            if ( $detected ) {
                $found[ $slug ] = $info;
            }
        }
        return $found;
    }

    /**
     * FR-9 / D10 — HTS sert-il le sitemap sur ce site ?
     *
     * Défaut « HTS s'efface » : dès qu'un concurrent sert déjà un sitemap, HTS
     * ne sert PAS le sien et n'éteint PAS celui du concurrent. Surchargeable
     * par l'utilisateur via l'écran de recouvrements.
     *
     * @return bool
     */
    public static function htsfree_serves_sitemap() {
        $settings = self::get_settings();
        if ( empty( $settings['enabled'] ) ) return false;
        if ( class_exists( 'HTSFree_Meta_Tags' ) && method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' ) ) {
            return HTSFree_Meta_Tags::htsfree_owns( 'sitemap' );
        }
        // Sans le résolveur SSOT : on s'efface s'il y a un concurrent.
        $competitors = self::detect_competing_plugins();
        return empty( $competitors );
    }

    /**
     * Disable competing plugins' sitemaps.
     *
     * FR-9 : n'est plus appelé par défaut. Réservé au cas où l'utilisateur a
     * explicitement confié le sitemap à HTS alors qu'un concurrent est actif
     * (option 'disable_competing', OFF par défaut).
     */
    public static function disable_competing_sitemaps() {
        static $already_run = false;
        if ( $already_run ) return array();
        $already_run = true;

        $competitors = self::detect_competing_plugins();
        foreach ( $competitors as $slug => $info ) {

            // ═══ RANK MATH — disable sitemap output only ═══
            if ( $slug === 'rank-math' ) {
                add_filter( 'rank_math/sitemap/enable', '__return_false', 999 );
                add_filter( 'rank_math/sitemap/content', '__return_empty_string', 999 );
                add_filter( 'rank_math/sitemap/index', '__return_empty_string', 999 );
                // Note: 301 redirect for /sitemap_index.xml handled by maybe_serve_sitemap_early()
 // v3.2.12: log removed — runs every request in init()
            }

            // ═══ YOAST — disable sitemap output only ═══
            elseif ( $slug === 'yoast' ) {
                add_filter( 'wpseo_enable_xml_sitemap', '__return_false', 999 );
                add_filter( 'wpseo_allow_xml_sitemap_ping', '__return_false', 999 );
                add_filter( 'wpseo_sitemap_index', '__return_empty_string', 999 );
 // v3.2.12: log removed — runs every request in init()
            }

            // ═══ AIOSEO ═══
            elseif ( $slug === 'aioseo' ) {
                add_filter( 'aioseo_sitemap_enabled', '__return_false', 999 );
 // v3.2.12: log removed — runs every request in init()
            }

            // ═══ SEOPress ═══
            elseif ( $slug === 'seopress' ) {
                add_filter( 'seopress_xml_sitemap_enable', '__return_false', 999 );
 // v3.2.12: log removed — runs every request in init()
            }
        }
        return $competitors;
    }

    /**
     * Default settings.
     *
     * BEST PRACTICES 2025:
     *   - Google ignores <changefreq> and <priority> → disabled by default
     *   - <lastmod> is the ONLY tag Google actively uses → must be accurate
     *   - Smaller sitemaps (1000 URLs) = faster processing by crawlers
     *   - HTML sitemap dilutes link equity → disabled by default
     *   - Exclude redirected pages from sitemaps (200 OK only)
     *   - Sitemap = weak canonical signal → must align with canonical module
     */
    private static function defaults() {
        return array(
            'enabled'               => true,
            'disable_wp_sitemaps'   => true,
            'image_sitemap'         => true,
            'news_sitemap'          => false,   // Google News sitemap (last 48h articles)
            'news_publication_name' => '',       // Publication name for Google News
            'news_language'         => 'fr',     // Publication language
            'news_post_types'       => array( 'post' ), // Post types eligible for News
            'video_sitemap'         => true,     // Video sitemap from detected embeds
            'taxonomy_sitemap'      => true,     // Taxonomy sitemap (categories, tags, custom taxonomies)
            'html_sitemap'          => false,  // Disabled: dilutes link equity from footer
            'post_types'            => array( 'post', 'page' ),
            'exclude_noindex'       => true,
            'exclude_canonical_other' => true,
            'exclude_redirected'    => true,    // Exclude pages with active 301/302
            // FR-9 / D10 — INVERSÉ : HTS n'éteint JAMAIS le sitemap d'un concurrent
            // par défaut. Quand Rank Math/Yoast/AIOSEO sert déjà un sitemap, c'est
            // HTS qui s'efface (cf. hts_serves_sitemap()). Ce réglage ne passe à
            // true que sur choix explicite de l'utilisateur.
            'disable_competing'     => false,
            'include_legacy_tags'   => false,   // <changefreq> + <priority> — Google ignores them
            'gzip_enabled'          => false,   // OFF by default: let server handle (mod_deflate/nginx). Manual gzip can cause double-compress → page blanche
            'changefreq_page'       => 'monthly',
            'priority_page'         => '0.5',
            'max_urls_per_sitemap'  => 1000,   // Smaller = faster crawler processing
        );
    }

    /**
     * v2.10.60: Auto-detect all public post types (excluding system ones).
     * Cached in transient 24h.
     */
    public static function detect_public_post_types() {
        $cached = get_transient( 'htsfree_detected_post_types' );
        if ( is_array( $cached ) ) return $cached;
        $blacklist = array( 'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'e-floating-buttons', 'elementor_library', 'elementor_snippet' );
        $all = get_post_types( array( 'public' => true ), 'objects' );
        $result = array();
        foreach ( $all as $slug => $pt ) {
            if ( in_array( $slug, $blacklist, true ) ) continue;
            $result[] = $slug;
        }
        set_transient( 'htsfree_detected_post_types', $result, DAY_IN_SECONDS );
        return $result;
    }

    /**
     * v3.25.1 — Public CPT detected but not yet in HTS sitemap settings.
     */
    public static function get_missing_public_post_types() {
        $detected = self::detect_public_post_types();
        $settings = get_option( 'htsfree_sitemap_settings', array() );
        $current  = isset( $settings['post_types'] ) && is_array( $settings['post_types'] )
            ? $settings['post_types']
            : array( 'post', 'page' );
        $excluded = get_option( 'htsfree_excluded_post_types', array() );
        if ( ! is_array( $excluded ) ) $excluded = array();

        $missing = array();
        foreach ( $detected as $slug ) {
            if ( in_array( $slug, $current, true ) ) continue;
            if ( in_array( $slug, $excluded, true ) ) continue;
            $missing[] = $slug;
        }
        return $missing;
    }

    /**
     * v3.25.1 — Add a CPT to the indexed post_types list.
     */
    public static function add_post_type_to_indexed( $slug ) {
        $slug     = sanitize_key( $slug );
        $detected = self::detect_public_post_types();
        if ( ! in_array( $slug, $detected, true ) ) return false;

        $settings = get_option( 'htsfree_sitemap_settings', array() );
        if ( ! isset( $settings['post_types'] ) || ! is_array( $settings['post_types'] ) ) {
            $settings['post_types'] = array( 'post', 'page' );
        }
        if ( ! in_array( $slug, $settings['post_types'], true ) ) {
            $settings['post_types'][] = $slug;
            update_option( 'htsfree_sitemap_settings', $settings );
        }
        delete_transient( 'htsfree_detected_post_types' );
        return true;
    }

    /**
     * v3.25.1 — Mark a CPT as explicitly excluded by admin.
     */
    public static function exclude_post_type( $slug ) {
        $slug     = sanitize_key( $slug );
        $excluded = get_option( 'htsfree_excluded_post_types', array() );
        if ( ! is_array( $excluded ) ) $excluded = array();
        if ( ! in_array( $slug, $excluded, true ) ) {
            $excluded[] = $slug;
            update_option( 'htsfree_excluded_post_types', $excluded );
        }
        return true;
    }

    /**
     * v2.10.60: Auto-detect all public taxonomies.
     */
    public static function detect_public_taxonomies() {
        $cached = get_transient( 'htsfree_detected_taxonomies' );
        if ( is_array( $cached ) ) return $cached;
        $blacklist = array( 'nav_menu', 'link_category', 'post_format', 'wp_pattern_category' );
        $all = get_taxonomies( array( 'public' => true ), 'objects' );
        $result = array();
        foreach ( $all as $slug => $tax ) {
            if ( in_array( $slug, $blacklist, true ) ) continue;
            $result[] = $slug;
        }
        set_transient( 'htsfree_detected_taxonomies', $result, DAY_IN_SECONDS );
        return $result;
    }

    /**
     * v2.10.62: CPT blacklist for auto-inclusion.
     */
    public static function get_cpt_blacklist() {
        return apply_filters( 'htsfree_sitemap_cpt_blacklist', array(
            // WordPress internals
            'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset',
            'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part',
            'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face',
            // Elementor
            'elementor_library', 'elementor_font', 'elementor_icons', 'elementor_snippet',
            'e-landing-page', 'e-floating-buttons',
            // v2.10.62.2: UiCore theme
            'uicore-cd', 'uicore-tb', 'uicore-header', 'uicore-footer', 'uicore-section', 'uicore_cd', 'uicore_tb',
            // v2.10.62.2: Divi Builder
            'et_pb_layout', 'et_body_layout', 'et_header_layout', 'et_footer_layout', 'et_template', 'et_theme_builder',
            // v2.10.62.2: WPBakery
            'vc_grid_item', 'vc_gitem_zone',
            // v2.10.62.2: Bricks / Breakdance / Oxygen / Beaver / Brizy
            'bricks_template', 'bricks_footer', 'bricks_header',
            'breakdance_template', 'breakdance_header', 'breakdance_footer', 'breakdance_block', 'breakdance_popup', 'breakdance_form_record',
            'ct_template', 'oxy_user_library',
            'fl-builder-template', 'fl-theme-layout',
            'brizy_template', 'brizy-template',
            // v2.10.62.2: Kadence / GeneratePress / Astra
            'kadence_element', 'kadence_navigation', 'kadence_form',
            'gblocks_templates', 'gp_elements',
            'astra_adv_header', 'astra-advanced-hook',
            'elementskit_template', 'jet-engine',
            // Forms
            'wpforms', 'wpforms_log', 'wpcf7_contact_form', 'ninja-form', 'nf_sub', 'gf_entry', 'frm_display',
            // WooCommerce internals
            'shop_order', 'shop_order_refund', 'shop_coupon', 'product_variation', 'shop_subscription',
            // Popups
            'popup', 'popup_theme', 'popups', 'popupmaker', 'popup_builder',
            // HTS internals
            'hts_log', 'hts_audit_trail',
            // Misc
            'jp_pay_order', 'jp_pay_product',
        ) );
    }

    /**
     * v2.10.62.2: Heuristic detection of builder/template CPTs.
     */
    public static function is_builder_cpt( $post_type ) {
        $patterns = array(
            '/^uicore[_-]/', '/^et[_-](pb|theme|body)/', '/^bricks[_-]/', '/^breakdance[_-]/',
            '/^oxy[_-]/', '/[_-]template$/', '/[_-]library$/', '/[_-]layout$/',
            '/^fl[_-]/', '/^brizy[_-]?template/', '/^kadence[_-](element|form|nav)/',
            '/^astra[_-](adv|advanced)/', '/^elementskit[_-]/', '/[_-]block$/',
        );
        foreach ( $patterns as $p ) { if ( preg_match( $p, $post_type ) ) return true; }
        return false;
    }

    /**
     * v2.10.62: Auto-include all public CPTs with published posts (opt-out, not opt-in).
     */
    public static function auto_include_public_cpts() {
        if ( ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) return array();
        $settings = get_option( self::OPTION_SETTINGS, array() );
        $current_pts = isset( $settings['post_types'] ) && is_array( $settings['post_types'] ) ? $settings['post_types'] : array();
        $blacklist = self::get_cpt_blacklist();
        $user_excluded = (array) get_option( 'htsfree_sitemap_user_excluded_cpts', array() );
        $all_public = get_post_types( array( 'public' => true ), 'names' );
        $added = array();
        foreach ( $all_public as $pt ) {
            if ( in_array( $pt, $blacklist, true ) || in_array( $pt, $current_pts, true ) || in_array( $pt, $user_excluded, true ) ) continue;
            if ( self::is_builder_cpt( $pt ) ) continue; // v2.10.62.2: heuristic filter
            $count = wp_count_posts( $pt );
            if ( empty( $count->publish ) || (int) $count->publish < 1 ) continue;
            $current_pts[] = $pt;
            $added[] = $pt;
        }
        if ( ! empty( $added ) ) {
            $settings['post_types'] = array_values( array_unique( $current_pts ) );
            update_option( self::OPTION_SETTINGS, $settings );
            self::purge_all_sitemap_transients();
            // v2.10.62.1: Admin notice
            $labels = array_map( function( $pt ) { $o = get_post_type_object( $pt ); return $o ? $o->labels->name : $pt; }, $added );
            $notices = get_option( 'htsfree_admin_notices', array() );
            /* translators: 1: number of content types added, 2: comma-separated list of content type labels. */
            $notices[] = array( 'type' => 'info', 'dismissible' => true, 'message' => sprintf( __( 'Hack The SEO automatically added %1$d content type(s) to the sitemap: <strong>%2$s</strong>.', 'hack-the-seo' ), count( $added ), esc_html( implode( ', ', $labels ) ) ), 'time' => time(), 'context' => 'sitemap_auto_cpt' );
            update_option( 'htsfree_admin_notices', $notices );
            if ( function_exists( 'htsfree_add_log' ) ) {
                /* translators: %s: comma-separated list of content type slugs. */
                htsfree_add_log( sprintf( __( 'Sitemap: content types automatically added: %s', 'hack-the-seo' ), implode( ', ', $added ) ), 'success', 'sitemap' );
            }
        }
        return $added;
    }

    /**
     * v2.10.62.2: One-shot cleanup — remove blacklisted/builder CPTs from existing configs.
     */
    public static function cleanup_blacklisted_cpts() {
        $settings = get_option( self::OPTION_SETTINGS, array() );
        if ( ! is_array( $settings ) || empty( $settings['post_types'] ) ) return array();
        $blacklist = self::get_cpt_blacklist();
        $original = (array) $settings['post_types'];
        $cleaned = array(); $removed = array();
        foreach ( $original as $pt ) {
            if ( in_array( $pt, $blacklist, true ) || self::is_builder_cpt( $pt ) ) { $removed[] = $pt; continue; }
            $cleaned[] = $pt;
        }
        if ( ! empty( $removed ) ) {
            $settings['post_types'] = array_values( array_unique( $cleaned ) );
            update_option( self::OPTION_SETTINGS, $settings );
            self::purge_all_sitemap_transients();
            $labels = array_map( function( $pt ) { $o = get_post_type_object( $pt ); return $o ? $o->labels->name : $pt; }, $removed );
            $notices = get_option( 'htsfree_admin_notices', array() );
            /* translators: 1: number of content types removed, 2: comma-separated list of content type labels. */
            $notices[] = array( 'type' => 'warning', 'dismissible' => true, 'message' => sprintf( __( 'Hack The SEO removed %1$d builder/template content type(s) from the sitemap: <strong>%2$s</strong>.', 'hack-the-seo' ), count( $removed ), esc_html( implode( ', ', $labels ) ) ), 'time' => time(), 'context' => 'sitemap_cleanup_builders' );
            update_option( 'htsfree_admin_notices', $notices );
            if ( function_exists( 'htsfree_add_log' ) ) {
                /* translators: %s: comma-separated list of content type slugs. */
                htsfree_add_log( sprintf( __( 'Sitemap: builder content types removed: %s', 'hack-the-seo' ), implode( ', ', $removed ) ), 'info', 'sitemap' );
            }
        }
        return $removed;
    }

    /**
     * v2.10.62.1: Catch dynamic CPT registration from other plugins.
     */
    public static function on_cpt_registered( $post_type, $args ) {
        if ( ! isset( $args->public ) || ! $args->public ) return;
        if ( in_array( $post_type, self::get_cpt_blacklist(), true ) ) return;
        if ( ! get_transient( 'htsfree_pending_cpt_auto_include' ) ) {
            set_transient( 'htsfree_pending_cpt_auto_include', true, HOUR_IN_SECONDS );
        }
    }

    public static function get_settings() {
        $raw = get_option( self::OPTION_SETTINGS, array() );
        $is_new_install = empty( $raw );
        $s = wp_parse_args( $raw, self::defaults() );

        // v2.10.60: For NEW installs, auto-include all detected public CPT
        if ( $is_new_install ) {
            $detected = self::detect_public_post_types();
            if ( ! empty( $detected ) ) $s['post_types'] = $detected;
        }

        // Auto-include WooCommerce product type when WC is active (backward compat)
        // v4.0.105: respect explicit user opt-out — without this, unchecking "Produits"
        // was force-re-added on every read (same contract as auto_include_public_cpts()).
        if ( class_exists( 'WooCommerce' ) && is_array( $s['post_types'] ) && ! in_array( 'product', $s['post_types'], true ) ) {
            $user_excluded = (array) get_option( 'htsfree_sitemap_user_excluded_cpts', array() );
            if ( ! in_array( 'product', $user_excluded, true ) ) {
                $s['post_types'][] = 'product';
            }
        }

        // v3.64.44 (Fix 5) : sur hébergement mutualisé, chunks plus petits (moins d'URLs par
        // passe de génération) → salve encore plus douce, quitte à produire plus de fichiers.
        if ( function_exists( 'htsfree_is_shared_host' ) && htsfree_is_shared_host() ) {
            $s['max_urls_per_sitemap'] = min( (int) $s['max_urls_per_sitemap'], 500 );
        }

        // v1.1.24 : seuls les types qui peuvent s'afficher sur le site vont au plan. Copie locale :
        // le reglage enregistre ne bouge pas, et le type revient seul s'il redevient affichable.
        // Avant « init », les types des extensions ne sont pas encore enregistres : on ne trie pas.
        if ( is_array( $s['post_types'] ) && ( did_action( 'init' ) || doing_action( 'init' ) ) ) {
            $s['post_types'] = self::types_du_plan( $s['post_types'] );
        }

        return $s;
    }

    /**
     * v1.1.24 — Ce type de contenu peut-il s'afficher sur le site ? Un type qui n'existe plus
     * (extension desactivee) ou qu'on ne peut pas ouvrir par son adresse n'a rien a faire dans le plan.
     *
     * @param string $post_type
     * @return bool
     */
    public static function type_affichable( $post_type ) {
        $post_type = (string) $post_type;
        if ( '' === $post_type || ! post_type_exists( $post_type ) ) {
            return false;
        }
        return (bool) is_post_type_viewable( $post_type );
    }

    /**
     * v1.1.24 — Les types coches qui vont reellement au plan. Lecture seule.
     *
     * @param array $post_types
     * @return array
     */
    public static function types_du_plan( $post_types ) {
        $out = array();
        foreach ( (array) $post_types as $pt ) {
            if ( self::type_affichable( $pt ) ) {
                $out[] = (string) $pt;
            }
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * v1.1.24 — Un type coche dans le reglage enregistre est-il encore inconnu ?
     *
     * @return bool
     */
    private static function type_coche_inconnu() {
        $raw = get_option( self::OPTION_SETTINGS, array() );
        foreach ( (array) ( is_array( $raw ) && isset( $raw['post_types'] ) ? $raw['post_types'] : array() ) as $pt ) {
            if ( '' !== (string) $pt && ! post_type_exists( (string) $pt ) ) {
                return true;
            }
        }
        return false;
    }

    /* ══════════════════════════════════════════════
     *  INIT — Hooks
     * ══════════════════════════════════════════════ */

    public function init() {
        // v1.0.15 — Bascule du module depuis l'onglet Modules : la règle de réécriture
        // ^sitemap\.xml survit dans la base après extinction du module (plus aucune
        // query var enregistrée pour la consommer), et /sitemap.xml servait alors la
        // page d'accueil en 200 au lieu de 404. On demande un flush différé dès que
        // l'interrupteur change, dans un sens comme dans l'autre. Le flush lui-même est
        // fait par le chargeur (hts_free_maybe_upgrade, init:99), qui tourne même quand
        // le module est éteint.
        add_action( 'update_option_htsfree_module_sitemap', array( __CLASS__, 'on_module_toggle' ), 10, 0 );
        add_action( 'add_option_htsfree_module_sitemap',    array( __CLASS__, 'on_module_toggle' ), 10, 0 );

        // ── Cockpit guard: if module is OFF, no sitemap ──
        if ( get_option( 'htsfree_module_sitemap', '1' ) !== '1' ) {
            // Module éteint : la tâche planifiée continuerait à tourner toutes les 6 h
            // pour préchauffer un cache que plus personne ne sert.
            if ( wp_next_scheduled( 'htsfree_sitemap_cron' ) ) {
                wp_clear_scheduled_hook( 'htsfree_sitemap_cron' );
            }
            return;
        }

        $settings = self::get_settings();

        // ═══ FR-9 / D10 — COEXISTENCE « HTS S'EFFACE » ═══
        // Un concurrent sert déjà un sitemap → HTS ne sert pas le sien, ne pose
        // aucune rewrite, ne redirige rien, ne touche pas au robots.txt et
        // n'éteint PAS le concurrent. Les écrans et l'AJAX restent branchés :
        // l'utilisateur doit pouvoir reprendre la main depuis les Réglages SEO.
        $serves = self::htsfree_serves_sitemap();

        if ( $serves ) {

            // ═══ Disable competing sitemaps AS EARLY AS POSSIBLE ═══
            // Uniquement sur choix explicite de l'utilisateur (OFF par défaut).
            // Must run before Rank Math/Yoast init (they hook at init priority 10+)
            if ( ! empty( $settings['disable_competing'] ) ) {
                // Immediate filter registration (before any init hook fires)
                self::disable_competing_sitemaps();
                // Also hook at plugins_loaded for maximum coverage
                add_action( 'plugins_loaded', array( __CLASS__, 'disable_competing_sitemaps' ), 1 );
                // And again at init priority 0 (before Rank Math's priority 10)
                add_action( 'init', array( __CLASS__, 'disable_competing_sitemaps' ), 0 );
            }

            // Rewrite rules for virtual sitemaps
            add_action( 'init',              array( $this, 'register_rewrites' ) );
            add_filter( 'query_vars',        array( $this, 'register_query_vars' ) );
            add_action( 'template_redirect', array( $this, 'render_sitemap' ) );

            // Check if rewrite rules need flushing (set by version upgrade or first activation)
            add_action( 'init',              array( __CLASS__, 'maybe_flush_rules' ), 9999 );

            // Fallback: catch sitemap URLs even without flushed rewrite rules
            add_action( 'parse_request',     array( $this, 'fallback_parse_request' ), 1 );

            // ULTRA-EARLY intercept: serve sitemap directly from init, avant la
            // requete principale et avant que le concurrent ne serve le sien.
            // v1.0.9 (BUG 12) — priorite 20 (et non 1) : a init:1 les taxonomies
            // WooCommerce (enregistrees a init:5) et custom (init:10) n'existent pas
            // encore, donc get_taxonomies()/get_taxonomy() renvoyaient vide → l'index
            // omettait les sitemap-tax-* et les sous-sitemaps de taxonomie etaient
            // generes VIDES puis caches 1 h. Prio 20 = apres l'enregistrement des
            // taxos, toujours bien avant template_redirect. Les post-types ne sont pas
            // affectes (ils passent par du SQL brut + get_safe_permalink).
            add_action( 'init',              array( $this, 'maybe_serve_sitemap_early' ), 20 );

            // Auto-flush rewrite rules on first activation of sitemap module
            if ( ! get_option( 'htsfree_sitemap_rules_installed' ) ) {
                update_option( 'htsfree_sitemap_flush_needed', true );
                update_option( 'htsfree_sitemap_rules_installed', true );
            }

            // Disable WP core sitemaps — seulement si HTS sert le sien. Sinon
            // c'est au concurrent de trancher /wp-sitemap.xml, pas à nous.
            if ( $settings['disable_wp_sitemaps'] ) {
                add_filter( 'wp_sitemaps_enabled', '__return_false' );
            }
        }

        // Exclude sitemaps from WP Rocket cache
        add_filter( 'rocket_cache_reject_uri', array( $this, 'wp_rocket_exclude_sitemaps' ) );

        // Cache invalidation on content changes
        add_action( 'save_post',         array( $this, 'invalidate_cache' ), 20, 2 );
        add_action( 'delete_post',       array( $this, 'invalidate_all_cache' ) );
        add_action( 'transition_post_status', array( $this, 'on_status_change' ), 10, 3 );

        // v4.0.150 (SEO) : purger le cache sitemap dès la création d'une redirection, sinon une URL
        // désormais sous 301 restait servie jusqu'à 1h (TTL du transient) faute de save_post associé.
        add_action( 'htsfree_redirect_created', array( $this, 'invalidate_all_cache' ) );

        // v1.1.19 : les ADRESSES du site changent (permaliens, bases WooCommerce, retrait de prefixe,
        // regles de reecriture reconstruites) : le plan de site en cache publiait les anciennes
        // adresses (mesure : /product-category/snap/ en 404, /category/conseils/ en 301).
        if ( function_exists( 'htsfree_options_adresses' ) ) {
            foreach ( htsfree_options_adresses() as $opt ) {
                add_action( 'update_option_' . $opt, array( $this, 'invalidate_all_cache' ) );
                add_action( 'add_option_' . $opt, array( $this, 'invalidate_all_cache' ) );
            }
        }

        // Note (édition gratuite) : aucun ping moteur au publish. La découverte passe par
        // robots.txt ; la notification est déléguée au module IndexNow (opt-in, OFF par défaut).

        // v2.10.62: Auto-include new public CPTs (opt-out model)
        add_action( 'init', array( __CLASS__, 'auto_include_public_cpts' ), 999 );
        // v2.10.62.1: Catch CPT registered dynamically by other plugins
        add_action( 'registered_post_type', array( __CLASS__, 'on_cpt_registered' ), 10, 2 );

        // v2.10.60: Invalidate CPT/taxonomy detection cache on plugin/theme changes
        $flush_detect = function() { delete_transient( 'htsfree_detected_post_types' ); delete_transient( 'htsfree_detected_taxonomies' ); };
        add_action( 'activated_plugin', $flush_detect );
        add_action( 'deactivated_plugin', $flush_detect );
        add_action( 'switch_theme', $flush_detect );

        // HTML sitemap shortcode
        if ( $settings['html_sitemap'] ) {
            add_shortcode( 'htsfree_sitemap', array( $this, 'shortcode_html_sitemap' ) );
            // Le CSS du plan de site n'est plus renvoyé dans le HTML du
            // shortcode : il est confié au coeur. On le fait ici, depuis
            // wp_enqueue_scripts, pour qu'il parte dans le <head> et que la
            // page ne s'affiche jamais non stylée. Le shortcode garde un
            // second appel de secours (voir enqueue_html_sitemap_css).
            add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_html_sitemap_css' ) );
        }

        // ═══ WP-Cron: auto-refresh sitemaps ═══
        // Register custom cron interval FIRST (needed before wp_schedule_event)
        add_filter( 'cron_schedules', array( $this, 'register_cron_interval' ) );
        add_action( 'htsfree_sitemap_cron', array( $this, 'cron_refresh' ) );
        // FR-9 : ne rien planifier quand HTS ne sert pas le sitemap — régénérer
        // un cache jamais servi coûte cher pour rien sur mutualisé.
        if ( $serves ) {
            if ( ! wp_next_scheduled( 'htsfree_sitemap_cron' ) ) {
                wp_schedule_event( time() + 600, 'htsfree_every_6h', 'htsfree_sitemap_cron' ); // v4.0.23 — etalement install (+0 -> +600)
            }
        } elseif ( wp_next_scheduled( 'htsfree_sitemap_cron' ) ) {
            // v1.0.15 — FR-9 : la garde n'existait qu'à la planification. Quand un
            // concurrent reprend le sitemap (ou que le module est désactivé dans les
            // réglages), la tâche déjà planifiée continuait à tourner toutes les 6 h.
            wp_clear_scheduled_hook( 'htsfree_sitemap_cron' );
        }

        // v3.25.1: Missing CPT detection notice + AJAX
        add_action( 'admin_notices', array( __CLASS__, 'maybe_show_missing_cpt_notice' ) );
        add_action( 'wp_ajax_htsfree_include_missing_cpt', array( __CLASS__, 'ajax_include_missing_cpt' ) );
        add_action( 'wp_ajax_htsfree_exclude_missing_cpt', array( __CLASS__, 'ajax_exclude_missing_cpt' ) );

        // AJAX endpoints
        add_action( 'wp_ajax_htsfree_sitemap_get_data',      array( $this, 'ajax_get_data' ) );
        add_action( 'wp_ajax_htsfree_sitemap_save_settings',  array( $this, 'ajax_save_settings' ) );
        add_action( 'wp_ajax_htsfree_sitemap_regenerate',     array( $this, 'ajax_regenerate' ) );

        // Append sitemap URL to robots.txt (priority 999 = run AFTER Rank Math/Yoast/AIOSEO)
        // FR-9 : seulement si HTS sert le sitemap. Sinon la ligne du concurrent
        // reste seule et intacte.
        if ( $serves ) {
            add_filter( 'robots_txt', array( $this, 'add_to_robots_txt' ), 999, 2 );
        }

 // v3.2.12: Removed — init() runs every request, caused wp_options log flood
    }

    /* ══════════════════════════════════════════════
     *  WP-CRON: Auto-refresh sitemaps
     * ══════════════════════════════════════════════ */

    /**
     * Register custom cron interval: every 6 hours.
     */
    public function register_cron_interval( $schedules ) {
        $schedules['htsfree_every_6h'] = array(
            'interval' => 6 * HOUR_IN_SECONDS,
            // WP 6.7+: the cron_schedules filter runs during plugins_loaded (before init)
            // whenever wp_schedule_event() is called, so translating this label here fires
            // the _load_textdomain_just_in_time notice. The label is admin-debug only
            // (WP Crontrol / Query Monitor), so keep it as a raw string.
            'display'  => 'Every 6 hours (HTS Sitemaps)',
        );
        return $schedules;
    }

    /**
     * v1.0.15 — L'interrupteur du module a changé d'état : demander un flush différé
     * des règles de réécriture au chargeur (init:99), sinon /sitemap.xml reste routé
     * vers une query var qui n'est plus enregistrée.
     */
    public static function on_module_toggle() {
        update_option( 'htsfree_flush_needed', 1, false );
        update_option( 'htsfree_sitemap_flush_needed', true );
    }

    /**
     * v1.0.15 — Nombre maximum de sous-sitemaps régénérés par passage de cron.
     * Le cron n'est qu'un préchauffage de cache (le sitemap est de toute façon
     * généré à la demande) : au-delà de ce budget, un site à 50 000 articles
     * chargeait TOUS ses articles dans un seul processus PHP → fatal mémoire.
     */
    const CRON_MAX_JOBS = 5;

    /**
     * Cron callback: regenerate stale sitemaps (cache pre-warm only).
     * Runs every 6 hours automatically. Aucun appel réseau sortant.
     *
     * v1.0.15 — Budget borné (CRON_MAX_JOBS sous-sitemaps par passage, curseur
     * tournant mémorisé en option) : la mémoire consommée ne dépend plus du nombre
     * total d'articles du site. Le XML généré est désormais réellement mis en cache
     * (avant, il était jeté) et le cache n'est plus vidé en bloc au début du cron,
     * ce qui ouvrait une fenêtre froide pendant toute la durée de la régénération.
     */
    public function cron_refresh() {
        // v1.0.15 — FR-9 : la garde n'existait qu'à la planification. Si HTS ne sert
        // plus le sitemap, la tâche n'a plus d'objet : on la déprogramme.
        if ( ! self::htsfree_serves_sitemap() ) {
            wp_clear_scheduled_hook( 'htsfree_sitemap_cron' );
            return;
        }

        $lock_key = 'htsfree_lock_sitemap_refresh';
        if ( get_transient( $lock_key ) ) {
            return;
        }
        set_transient( $lock_key, 1, 120 );

        try {
            $settings = self::get_settings();
            if ( ! $settings['enabled'] ) {
                delete_transient( $lock_key );
                return;
            }

            // v1.0.15 — Un seul journal de synthèse par passage : avant, chaque
            // sous-sitemap écrivait sa ligne et le fil d'activité (200 entrées) ne
            // contenait plus que du sitemap.
            self::$silent_logs = true;

            // 1) Liste des sous-sitemaps candidats (index + pages de post type + images).
            $max  = max( 1, (int) $settings['max_urls_per_sitemap'] );
            $jobs = array( array( 'kind' => 'index' ) );
            foreach ( (array) $settings['post_types'] as $pt ) {
                $total = $this->count_published_posts( $pt );
                $pages = max( 1, (int) ceil( $total / $max ) );
                for ( $p = 1; $p <= $pages; $p++ ) {
                    $jobs[] = array( 'kind' => 'pt', 'type' => $pt, 'page' => $p );
                }
            }
            if ( $settings['image_sitemap'] ) {
                $jobs[] = array( 'kind' => 'images' );
            }

            // 2) Budget borné + curseur tournant : sur un gros site, chaque passage
            //    régénère une tranche différente au lieu de tout charger d'un coup.
            $total_jobs = count( $jobs );
            $cursor     = (int) get_option( 'htsfree_sitemap_cron_cursor', 0 );
            if ( $cursor < 0 || $cursor >= $total_jobs ) {
                $cursor = 0;
            }
            $budget = min( self::CRON_MAX_JOBS, $total_jobs );
            $done   = 0;

            for ( $i = 0; $i < $budget; $i++ ) {
                $job = $jobs[ ( $cursor + $i ) % $total_jobs ];
                $xml = '';
                $key = '';
                if ( 'index' === $job['kind'] ) {
                    $xml = $this->generate_index();
                    $key = 'index';
                } elseif ( 'images' === $job['kind'] ) {
                    $xml = $this->generate_image_sitemap();
                    $key = 'images';
                } else {
                    $xml = $this->generate_posttype_sitemap( $job['type'], $job['page'] );
                    $key = $job['page'] > 1 ? $job['type'] . '-' . $job['page'] : $job['type'];
                }
                // 3) Préchauffage réel : on remplace la clé au moment où on la réécrit
                //    (aucune purge globale préalable → pas de fenêtre froide).
                if ( $xml && $key ) {
                /*
                 * ⚠️ Un sitemap VIDE ne se garde que cinq minutes.
                 *
                 * Un `<urlset>` sans aucune URL est un XML parfaitement valide :
                 * il partait donc au cache pour une heure, et gelait une anomalie
                 * passagere — compteur de termes pas encore recalcule, contenu en
                 * cours de publication, purge a moitie faite. Sur le plugin payant
                 * ce seul comportement a fait croire pendant une soiree qu'un
                 * correctif installe ne fonctionnait pas. Cinq minutes : assez pour
                 * ne pas regenerer a chaque requete, assez peu pour que le site se
                 * repare tout seul.
                 */
                $htsfree_vide = ( false === strpos( (string) $xml, '<url>' ) && false === strpos( (string) $xml, '<sitemap>' ) );
                    set_transient( self::TRANSIENT_PREFIX . sanitize_key( $key ), $xml, $htsfree_vide ? 5 * MINUTE_IN_SECONDS : self::CACHE_TTL );
                }
                unset( $xml );
                $done++;
            }

            update_option( 'htsfree_sitemap_cron_cursor', ( $cursor + $done ) % $total_jobs, false );

            // 4) Update last generated timestamp
            $stats = get_option( self::OPTION_STATS, array() );
            $stats['last_generated'] = current_time( 'Y-m-d H:i:s' );
            $stats['cron_last_run']  = current_time( 'Y-m-d H:i:s' );
            update_option( self::OPTION_STATS, $stats, false );

            self::$silent_logs = false;
            /* translators: 1: number of sub-sitemaps refreshed, 2: total number of sub-sitemaps. */
            self::log( sprintf( __( 'Sitemap cron: %1$d of %2$d sub-sitemaps refreshed. Next run in 6 hours.', 'hack-the-seo' ), $done, $total_jobs ), 'success' );
            delete_transient( $lock_key );
        } catch ( \Throwable $e ) {
            self::$silent_logs = false;
            delete_transient( $lock_key );
            if ( function_exists( 'htsfree_add_log' ) ) {
                // Arguments remis dans l'ordre de la signature ( $message, $type, $source ) :
                // l'ancien appel loggait « cron » comme message → entrée illisible du feed.
                /* translators: %s: error message. */
                htsfree_add_log( sprintf( __( 'Sitemap cron error: %s', 'hack-the-seo' ), $e->getMessage() ), 'error', 'sitemap' );
            }
        }
    }

    /**
     * Unschedule cron when plugin is deactivated.
     */
    public static function deactivate_cron() {
        $timestamp = wp_next_scheduled( 'htsfree_sitemap_cron' );
        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, 'htsfree_sitemap_cron' );
        }
        delete_option( 'htsfree_sitemap_rules_installed' );
        // v1.0.15 : curseur du préchauffage borné (cf. cron_refresh).
        delete_option( 'htsfree_sitemap_cron_cursor' );
    }

    /* ══════════════════════════════════════════════
     *  REWRITE RULES
     * ══════════════════════════════════════════════ */

    public function register_rewrites() {
        // sitemap.xml → index (with or without trailing slash)
        add_rewrite_rule( '^sitemap\.xml/?$', 'index.php?hts_sitemap=index', 'top' );
        // sitemap-post.xml, sitemap-page.xml, etc.
        add_rewrite_rule( '^sitemap-([a-z0-9_-]+)\.xml/?$', 'index.php?hts_sitemap=$matches[1]', 'top' );
    }

    public function register_query_vars( $vars ) {
        $vars[] = 'hts_sitemap';
        return $vars;
    }

    /**
     * Check if rules need flushing (run once after activation).
     */
    public static function maybe_flush_rules() {
        if ( get_option( 'htsfree_sitemap_flush_needed' ) ) {
            flush_rewrite_rules( false );
            delete_option( 'htsfree_sitemap_flush_needed' );
            // v2.10.60.2: Also purge sitemap transients to force fresh XML generation
            self::purge_all_sitemap_transients();
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( __( 'Rewrite rules flushed, sitemap cache purged', 'hack-the-seo' ), 'info', 'sitemap' );
            }
        }
    }

    /**
     * Direct fallback: catch sitemap URLs even if rewrite rules aren't flushed.
     * Hooks into parse_request to detect /sitemap.xml or /sitemap-*.xml before WP 404s.
     */
    public function fallback_parse_request( $wp ) {
        $path = trim( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), '/' );
        // Remove query string
        $path = strtok( $path, '?' );
        // Handle subdirectory installs
        $home_path = trim( wp_parse_url( home_url(), PHP_URL_PATH ) ?: '', '/' );
        if ( $home_path && strpos( $path, $home_path ) === 0 ) {
            $path = substr( $path, strlen( $home_path ) + 1 );
        }
        $path = trim( $path, '/' );

        if ( $path === 'sitemap.xml' ) {
            $wp->query_vars['hts_sitemap'] = 'index';
        } elseif ( preg_match( '/^sitemap-([a-z0-9_-]+)\.xml$/', $path, $m ) ) {
            $wp->query_vars['hts_sitemap'] = $m[1];
        }
    }

    /**
     * ULTRA-EARLY sitemap intercept — runs at init priority 1.
     * Serves sitemap XML directly BEFORE WordPress routing, Rank Math, Yoast, etc.
     * This guarantees /sitemap.xml works even if:
     *   - Rewrite rules aren't flushed
     *   - Another plugin intercepts the URL
     *   - Server has weird routing
     */
    public function maybe_serve_sitemap_early() {
        // FR-9 — garde de sécurité : ne jamais intercepter une URL de sitemap
        // quand HTS s'efface (le hook n'est déjà pas posé dans init()).
        if ( ! self::htsfree_serves_sitemap() ) return;

        $uri  = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
        $path = trim( strtok( $uri, '?' ), '/' );

        // Handle subdirectory installs
        $home_path = trim( wp_parse_url( home_url(), PHP_URL_PATH ) ?: '', '/' );
        if ( $home_path && strpos( $path, $home_path ) === 0 ) {
            $path = trim( substr( $path, strlen( $home_path ) ), '/' );
        }

        // Match sitemap URLs
        $type = null;
        if ( $path === 'sitemap.xml' ) {
            $type = 'index';
        } elseif ( preg_match( '/^sitemap-([a-z0-9_-]+)\.xml$/', $path, $m ) ) {
            $type = $m[1];
        }

        // ═══ Redirect competing sitemap URLs → HTS sitemap ═══
        // Runs BEFORE Rank Math/Yoast can serve their sitemap
        if ( ! $type ) {
            $settings = self::get_settings();
            if ( $settings['enabled'] && ! empty( $settings['disable_competing'] ) ) {
                $competing_paths = array(
                    'sitemap_index.xml',        // Rank Math + Yoast
                    'wp-sitemap.xml',            // WP Core
                    'aioseo-sitemap.xml',        // AIOSEO
                    'sitemap-seopress.xml',      // SEOPress
                );
                foreach ( $competing_paths as $cp ) {
                    if ( $path === $cp || $path === $cp . '/' ) {
                        header( 'X-HTS-Redirect: competing-sitemap', true );
                        header( 'Location: ' . home_url( '/sitemap.xml' ), true, 301 );
                        exit;
                    }
                }
                // Also catch Rank Math sub-sitemaps: post-sitemap.xml, page-sitemap.xml
                if ( preg_match( '/^(post|page|category|tag|attachment)-sitemap\d*\.xml$/', $path ) ) {
                    header( 'X-HTS-Redirect: competing-sub-sitemap', true );
                    header( 'Location: ' . home_url( '/sitemap.xml' ), true, 301 );
                    exit;
                }
            }
            return;
        }

        $settings = self::get_settings();
        if ( ! $settings['enabled'] ) return;
        // v1.1.24 : un type coche encore inconnu a init 20 est peut-etre enregistre plus tard par son
        // extension. Le meme service repart sur « wp_loaded », quand tous les types ont pu s'enregistrer.
        if ( ! did_action( 'wp_loaded' ) && ! doing_action( 'wp_loaded' ) && self::type_coche_inconnu() ) {
            add_action( 'wp_loaded', array( $this, 'maybe_serve_sitemap_early' ), 1 );
            return;
        }
        // v1.1.24 : site ferme au visiteur (maintenance, bientot disponible, site prive),
        // comme llms.txt et les pages .md : la requete continue dans WordPress.
        if ( function_exists( 'htsfree_site_closed' ) && htsfree_site_closed() ) return;

        // v1.1.18 (report du payant, lot 6 MCP-23) : site masque aux moteurs, 404 ici
        // meme, comme les sitemaps du cœur. S'effacer ne suffit pas : la redirection
        // canonique passe avant render_sitemap(). Rien n'est genere ni ecrit.
        if ( ! self::site_public() ) {
            status_header( 404 );
            nocache_headers();
            header( 'X-HTS-Sitemap: 404-site-not-public' );
            exit;
        }

        // v1.1.18 : un nom que l'index n'annonce pas n'est ni genere ni mis en cache.
        // WordPress repond alors 404 (render_sitemap applique la meme garde).
        if ( ! $this->is_servable_type( $type, $settings ) ) return;

        // Generate XML
        $cache_key = self::TRANSIENT_PREFIX . sanitize_key( $type );
        $xml = get_transient( $cache_key );

        if ( false === $xml ) {
            if ( $type === 'index' ) {
                $xml = $this->generate_index();
            } elseif ( in_array( $type, $settings['post_types'], true ) ) {
                // v1.0.15 : le post type réel passe AVANT les sitemaps système. Un CPT
                // public nommé images / news / video (ou tax-xxx) était annoncé dans
                // l'index mais servi par le mauvais générateur → sitemap vide et URLs
                // jamais soumises. En cas de collision, generate_index() n'annonce plus
                // le sitemap système homonyme.
                $xml = $this->generate_posttype_sitemap( $type, 1 );
            } elseif ( $type === 'images' ) {
                $xml = $this->generate_image_sitemap();
            } elseif ( $type === 'news' ) {
                $xml = $this->generate_news_sitemap();
            } elseif ( $type === 'video' ) {
                $xml = $this->generate_video_sitemap();
            } elseif ( strpos( $type, 'tax-' ) === 0 ) {
                $xml = $this->generate_taxonomy_sitemap( substr( $type, 4 ) );
            } else {
                // Check for paginated post-type: "post-2", "page-3", etc.
                $pt_page = self::parse_paginated_type( $type, $settings['post_types'] );
                if ( $pt_page ) {
                    $xml = $this->generate_posttype_sitemap( $pt_page['type'], $pt_page['page'] );
                } else {
                    return; // Unknown type — let WP handle
                }
            }
            if ( $xml ) {
                /*
                 * ⚠️ Un sitemap VIDE ne se garde que cinq minutes.
                 *
                 * Un `<urlset>` sans aucune URL est un XML parfaitement valide :
                 * il partait donc au cache pour une heure, et gelait une anomalie
                 * passagere — compteur de termes pas encore recalcule, contenu en
                 * cours de publication, purge a moitie faite. Sur le plugin payant
                 * ce seul comportement a fait croire pendant une soiree qu'un
                 * correctif installe ne fonctionnait pas. Cinq minutes : assez pour
                 * ne pas regenerer a chaque requete, assez peu pour que le site se
                 * repare tout seul.
                 */
                $htsfree_vide = ( false === strpos( (string) $xml, '<url>' ) && false === strpos( (string) $xml, '<sitemap>' ) );
                set_transient( $cache_key, $xml, $htsfree_vide ? 5 * MINUTE_IN_SECONDS : self::CACHE_TTL );
            }
        }

        if ( empty( $xml ) ) return;

        // Record stats
        $this->record_serve( $type );

        // Kill ALL output buffers
        while ( ob_get_level() ) {
            ob_end_clean();
        }

        // Bypass WP Rocket / cache plugins
        if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante de convention de l'ecosysteme (WP Rocket, W3 Total Cache, WP Super Cache) : elle n'a d'effet QUE sous ce nom exact. Definie sous garde ! defined().
        if ( ! defined( 'DONOTMINIFY' ) )    define( 'DONOTMINIFY', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante de convention de l'ecosysteme : sans effet sous un autre nom. Definie sous garde ! defined().

        // v3.2.9: ETag + 304 + file cache to prevent 503 on OVH mutualisé
        $etag = md5( $xml );

        // 304 Not Modified path
        $if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ), ' "' ) : '';
        if ( $if_none_match === $etag ) {
            http_response_code( 304 );
            header( 'ETag: "' . $etag . '"' );
            // v3.33.1 — Sitemaps doivent rester frais pour GSC. CDN/Cloudflare ne doivent pas servir une version morte.
            header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
            exit;
        }

        // Write file cache for subsequent hits (avoids cold PHP generation).
        // Chemin resolu par hts_free_cache_dir() : wp_upload_dir() et non un
        // WP_CONTENT_DIR . '/uploads/...' en dur, qui rate le dossier reel des
        // que le site deplace ses televersements (constante UPLOADS, filtre
        // upload_dir, multisite). Cache vide = pas de cache, jamais une erreur.
        $cache_dir = function_exists( 'htsfree_cache_dir' ) ? htsfree_cache_dir( 'sitemaps' ) : '';
        if ( '' !== $cache_dir && ! file_exists( $cache_dir ) ) {
            wp_mkdir_p( $cache_dir );
        }
        if ( '' !== $cache_dir ) {
            @file_put_contents( $cache_dir . sanitize_file_name( $type ) . '.xml', $xml, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort atomic sitemap cache write with LOCK_EX (WP_Filesystem exposes no lock flag); a failure here is deliberately non-fatal and suppressed so serving the sitemap never breaks.
        }

        // Serve
        http_response_code( 200 );
        header( 'Content-Type: application/xml; charset=UTF-8' );
        header( 'X-Robots-Tag: noindex, follow' );
        // v3.33.1 — no-cache pour GSC (CDN ne sert plus la version morte qui causait l'erreur "1 erreur / 0 URL")
        header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
        header( 'ETag: "' . $etag . '"' );
        header( 'Vary: Accept-Encoding' );
        header( 'X-HTS-Sitemap: ' . $type );
        echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML sitemap document served with Content-Type application/xml: every URL/date value is escaped with esc_url()/ent2ncr() at build time; esc_html() here would destroy the XML markup itself.
        exit;
    }

    /**
     * Exclude sitemap URLs from WP Rocket cache.
     */
    public function wp_rocket_exclude_sitemaps( $uris ) {
        $uris[] = '/sitemap\.xml';
        $uris[] = '/sitemap-([a-z0-9_-]+)\.xml';
        return $uris;
    }

    /* ══════════════════════════════════════════════
     *  RENDER SITEMAP (template_redirect)
     * ══════════════════════════════════════════════ */

    /**
     * v1.1.18 (report du payant, lot 6 MCP-23) : le site est-il ouvert aux moteurs
     * (Reglages > Lecture) ? Sur un site masque, WordPress coupe ses propres
     * sitemaps et pose un noindex sur chaque page ; le sitemap HTS soumettait
     * pourtant toutes les pages. Meme lecture que le cœur : (bool) blog_public.
     *
     * @return bool
     */
    public static function site_public() {
        return (bool) get_option( 'blog_public', '1' );
    }

    public function render_sitemap() {
        $type = get_query_var( 'hts_sitemap' );
        if ( empty( $type ) ) return;
        if ( function_exists( 'htsfree_site_closed' ) && htsfree_site_closed() ) return; // v1.1.24, voir maybe_serve_sitemap_early()

        $settings = self::get_settings();
        // v1.1.18 (report du payant, lot 6 MCP-23) : un site masque ne sert pas de
        // sitemap (404), avant meme le cache disque.
        if ( ! $settings['enabled'] || ! self::site_public() ) {
            status_header( 404 );
            exit;
        }

        // v1.1.18 : 404 sans rien ecrire (ni transient, ni fichier, ni statistique)
        // pour un nom que l'index n'annonce pas.
        if ( ! $this->is_servable_type( $type, $settings ) ) {
            status_header( 404 );
            header( 'X-HTS-Sitemap: 404-unknown-type' );
            exit;
        }

        // v3.2.12: File cache read — serve from disk before ANY PHP generation
        $cache_dir  = function_exists( 'htsfree_cache_dir' ) ? htsfree_cache_dir( 'sitemaps' ) : '';
        $cache_file = '' !== $cache_dir ? $cache_dir . sanitize_file_name( $type ) . '.xml' : '';
        if ( '' !== $cache_file && file_exists( $cache_file ) && ( time() - filemtime( $cache_file ) ) < HOUR_IN_SECONDS ) {
            $etag = md5_file( $cache_file );
            $if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ), ' "' ) : '';
            if ( $if_none_match === $etag ) {
                status_header( 304 );
                header( 'ETag: "' . $etag . '"' );
                // v3.33.1 — no-cache : GSC doit toujours recevoir une version fraîche
                header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
                exit;
            }
            if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante de convention de l'ecosysteme (WP Rocket, W3 Total Cache, WP Super Cache) : elle n'a d'effet QUE sous ce nom exact. Definie sous garde ! defined().
            status_header( 200 );
            header( 'Content-Type: application/xml; charset=UTF-8' );
            header( 'X-Robots-Tag: noindex, follow' );
            // v3.33.1 — no-cache : GSC doit toujours recevoir une version fraîche
            header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
            header( 'ETag: "' . $etag . '"' );
            header( 'X-HTS-Sitemap: type=' . $type . ' (file-cache)' );
            global $wp_filesystem;
            if ( ! function_exists( 'WP_Filesystem' ) ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            WP_Filesystem();
            echo $wp_filesystem ? $wp_filesystem->get_contents( $cache_file ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pre-built XML sitemap cache file (application/xml); values were escaped at build time.
            exit;
        }

        // Debug header (visible in DevTools → Network → Response Headers)
        header( 'X-HTS-Sitemap: type=' . $type );

        // Serve from transient cache or generate
        $cache_key = self::TRANSIENT_PREFIX . sanitize_key( $type );
        $xml = get_transient( $cache_key );

        if ( false === $xml ) {
            if ( $type === 'index' ) {
                $xml = $this->generate_index();
            } elseif ( in_array( $type, $settings['post_types'], true ) ) {
                // v1.0.15 : même ordre de résolution que maybe_serve_sitemap_early() —
                // le post type réel prime sur le sitemap système homonyme.
                $xml = $this->generate_posttype_sitemap( $type, 1 );
            } elseif ( $type === 'images' ) {
                $xml = $this->generate_image_sitemap();
            } elseif ( $type === 'news' ) {
                $xml = $this->generate_news_sitemap();
            } elseif ( $type === 'video' ) {
                $xml = $this->generate_video_sitemap();
            } elseif ( strpos( $type, 'tax-' ) === 0 ) {
                $xml = $this->generate_taxonomy_sitemap( substr( $type, 4 ) );
            } else {
                // Check for paginated post-type: "post-2", "page-3", etc.
                $pt_page = self::parse_paginated_type( $type, $settings['post_types'] );
                if ( $pt_page ) {
                    $xml = $this->generate_posttype_sitemap( $pt_page['type'], $pt_page['page'] );
                } else {
                    status_header( 404 );
                    header( 'X-HTS-Sitemap: 404-unknown-type' );
                    exit;
                }
            }

            if ( $xml ) {
                /*
                 * ⚠️ Un sitemap VIDE ne se garde que cinq minutes.
                 *
                 * Un `<urlset>` sans aucune URL est un XML parfaitement valide :
                 * il partait donc au cache pour une heure, et gelait une anomalie
                 * passagere — compteur de termes pas encore recalcule, contenu en
                 * cours de publication, purge a moitie faite. Sur le plugin payant
                 * ce seul comportement a fait croire pendant une soiree qu'un
                 * correctif installe ne fonctionnait pas. Cinq minutes : assez pour
                 * ne pas regenerer a chaque requete, assez peu pour que le site se
                 * repare tout seul.
                 */
                $htsfree_vide = ( false === strpos( (string) $xml, '<url>' ) && false === strpos( (string) $xml, '<sitemap>' ) );
                set_transient( $cache_key, $xml, $htsfree_vide ? 5 * MINUTE_IN_SECONDS : self::CACHE_TTL );
            }
        }

        if ( empty( $xml ) ) {
            status_header( 404 );
            header( 'X-HTS-Sitemap: 404-empty-xml' );
            exit;
        }

        // Update stats
        $this->record_serve( $type );

        // Clean ALL output buffers (themes, plugins, etc. that may interfere)
        while ( ob_get_level() ) {
            ob_end_clean();
        }

        // Bypass WP Rocket / cache plugins
        if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante de convention de l'ecosysteme (WP Rocket, W3 Total Cache, WP Super Cache) : elle n'a d'effet QUE sous ce nom exact. Definie sous garde ! defined().
        if ( ! defined( 'DONOTMINIFY' ) )    define( 'DONOTMINIFY', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante de convention de l'ecosysteme : sans effet sous un autre nom. Definie sous garde ! defined().

        // v3.2.9: ETag + 304 support
        $etag = md5( $xml );
        $if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ), ' "' ) : '';
        if ( $if_none_match === $etag ) {
            status_header( 304 );
            header( 'ETag: "' . $etag . '"' );
            // v3.33.1 — no-cache : GSC doit toujours recevoir une version fraîche
            header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
            exit;
        }

        status_header( 200 );
        header( 'Content-Type: application/xml; charset=UTF-8' );
        header( 'X-Robots-Tag: noindex, follow' );
        // v3.33.1 — no-cache : GSC doit toujours recevoir une version fraîche
        header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
        header( 'ETag: "' . $etag . '"' );
        header( 'Vary: Accept-Encoding' );
        header( 'X-HTS-Sitemap-Size: ' . strlen( $xml ) );

        // Gzip compression — only if server is NOT already compressing AND our manual gzip is on
        $server_already_gzips = (
            ini_get( 'zlib.output_compression' )
            || in_array( 'ob_gzhandler', (array) ob_list_handlers(), true )
        );

        if ( $settings['gzip_enabled']
             && ! $server_already_gzips
             && ! empty( $_SERVER['HTTP_ACCEPT_ENCODING'] )
             && strpos( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ), 'gzip' ) !== false
             && function_exists( 'gzencode' ) ) {
            $compressed = gzencode( $xml, 6 );
            if ( $compressed !== false ) {
                header( 'Content-Encoding: gzip' );
                header( 'Content-Length: ' . strlen( $compressed ) );
                echo $compressed; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- gzip-compressed binary payload of the XML sitemap above; cannot be HTML-escaped.
            } else {
                echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML sitemap document served with Content-Type application/xml: every URL/date value is escaped with esc_url()/ent2ncr() at build time; esc_html() here would destroy the XML markup itself.
            }
        } else {
            // No Content-Length — Apache mod_deflate may change actual size
            echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML sitemap document served with Content-Type application/xml: every URL/date value is escaped with esc_url()/ent2ncr() at build time; esc_html() here would destroy the XML markup itself.
        }
        exit;
    }

    /* ══════════════════════════════════════════════
     *  GENERATE: SITEMAP INDEX
     * ══════════════════════════════════════════════ */

    /**
     * Count published posts for a post type — bypasses Polylang language filter.
     * Polylang hooks wp_count_posts() and filters by current language.
     * Direct SQL ensures we count ALL languages for sitemap generation.
     */
    private function count_published_posts( $post_type ) {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Language-agnostic COUNT on the WP core posts table (bypasses Polylang's per-language filter); the user value is bound via $wpdb->prepare(), and a lightweight COUNT is not worth an object-cache layer.
        $count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
            $post_type
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $count;
    }

    private function generate_index() {
        $settings = self::get_settings();
        $entries  = array();
        $max      = (int) $settings['max_urls_per_sitemap'];
        // v1.0.15 : slugs déjà pris par un post type indexé. Un CPT public nommé
        // images / news / video produisait DEUX entrées pointant la même URL, servie
        // par le mauvais générateur. Le post type gagne (cf. dispatch de rendu) et le
        // sitemap système homonyme n'est plus annoncé.
        $reserved = (array) $settings['post_types'];

        // Post-type sitemaps — with pagination for large sites
        foreach ( $settings['post_types'] as $pt ) {
            // v2.10.60.4: Skip post_types with 0 eligible posts (avoids empty sitemap in GSC)
            if ( $this->count_eligible_posts( $pt ) < 1 ) {
                /* translators: %s: content type slug. */
                self::log( sprintf( __( 'Post type "%s" excluded from the sitemap index: 0 eligible URLs', 'hack-the-seo' ), $pt ), 'info' );
                continue;
            }

            $total = $this->count_published_posts( $pt );
            $pages = max( 1, ceil( $total / $max ) );
            $latest = $this->get_latest_modified( $pt );

            for ( $p = 1; $p <= $pages; $p++ ) {
                $suffix = $p === 1 ? $pt : $pt . '-' . $p;
                $entries[] = array(
                    'loc'     => home_url( '/sitemap-' . $suffix . '.xml' ),
                    'lastmod' => $latest,
                );
            }
        }

        // Taxonomy sitemaps
        if ( ! empty( $settings['taxonomy_sitemap'] ) ) {
            $taxonomies = get_taxonomies( array( 'public' => true, 'show_ui' => true ), 'objects' );
            unset( $taxonomies['post_format'] );
            $global_robots = get_option( 'htsfree_robots_global', array() );
            foreach ( $taxonomies as $tax_slug => $tax_obj ) {
                // v1.1.24 : une taxonomie qu'on ne peut pas ouvrir par son adresse n'a rien a faire dans le plan.
                if ( ! is_taxonomy_viewable( $tax_obj ) ) continue;
                // v2.10.60.2: Skip if globally noindex
                if ( isset( $global_robots[ $tax_slug ] ) && is_array( $global_robots[ $tax_slug ] ) && in_array( 'noindex', $global_robots[ $tax_slug ], true ) ) continue;
                // v2.10.60.2: Count eligible terms (filter noindex at term level)
                $eligible = self::count_eligible_terms( $tax_slug );
                if ( $eligible < 1 ) continue;
                // v1.0.15 : collision avec un post type nommé "tax-xxx".
                if ( in_array( 'tax-' . $tax_slug, $reserved, true ) ) continue;
                $entries[] = array(
                    'loc'     => home_url( '/sitemap-tax-' . $tax_slug . '.xml' ),
                    'lastmod' => current_time( 'c' ),
                );
            }
        }

        // Image sitemap
        if ( $settings['image_sitemap'] && ! in_array( 'images', $reserved, true ) ) {
            $entries[] = array(
                'loc'     => home_url( '/sitemap-images.xml' ),
                'lastmod' => $this->get_latest_modified( 'post' ),
            );
        }

        // News sitemap (Google News — last 48h)
        if ( ! empty( $settings['news_sitemap'] ) && ! in_array( 'news', $reserved, true ) ) {
            // v2.10.60.3: Only list if at least 1 eligible article exists
            $news_pts = ! empty( $settings['news_post_types'] ) ? $settings['news_post_types'] : array( 'post' );
            $news_check = get_posts( array( 'post_type' => $news_pts, 'post_status' => 'publish', 'posts_per_page' => 1, 'date_query' => array( array( 'after' => '48 hours ago' ) ), 'fields' => 'ids', 'lang' => '' ) );
            if ( ! empty( $news_check ) ) {
                $entries[] = array(
                    'loc'     => home_url( '/sitemap-news.xml' ),
                    'lastmod' => current_time( 'c' ),
                );
            }
        }

        // Video sitemap
        // v3.33.1 — N'inclure /sitemap-video.xml dans l'index master QUE si au moins
        // 1 URL vidéo est détectable. Sinon GSC voit "urlset vide" et affiche une erreur.
        if ( ! empty( $settings['video_sitemap'] ) && ! in_array( 'video', $reserved, true ) && $this->has_any_video_url() ) {
            $entries[] = array(
                'loc'     => home_url( '/sitemap-video.xml' ),
                'lastmod' => $this->get_latest_modified( 'post' ),
            );
        }

        // Build XML
        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xsl  = $this->get_xsl_url( 'index' );
        if ( $xsl ) {
            $xml .= '<?xml-stylesheet type="text/xsl" href="' . esc_url( $xsl ) . '"?>' . "\n";
        }
        $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ( $entries as $e ) {
            $xml .= "  <sitemap>\n";
            $xml .= '    <loc>' . esc_url( $e['loc'] ) . "</loc>\n";
            if ( $e['lastmod'] ) {
                $xml .= '    <lastmod>' . esc_html( $e['lastmod'] ) . "</lastmod>\n";
            }
            $xml .= "  </sitemap>\n";
        }

        $xml .= '</sitemapindex>';

        // Update stats
        $this->update_stats( 'index', count( $entries ), 0 );

        /* translators: %d: number of sub-sitemaps. */
        self::log( sprintf( __( 'Sitemap index generated: %d sub-sitemaps', 'hack-the-seo' ), count( $entries ) ), 'success' );

        return $xml;
    }

    /* ══════════════════════════════════════════════
     *  GENERATE: POST-TYPE SITEMAP
     * ══════════════════════════════════════════════ */

    private function generate_posttype_sitemap( $post_type, $page = 1 ) {
        $settings = self::get_settings();
        $max      = (int) $settings['max_urls_per_sitemap'];
        $offset   = ( $page - 1 ) * $max;
        $urls     = $this->get_eligible_urls( $post_type, $max, $offset );

        // v1.0.9 — Nombre d'URLs « home » forcees en tete de la page 1 (0 ou 1). Ces
        // entrees synthetiques s'ajoutent EN EXTRA au budget $max pour ne jamais
        // evincer un post reel de la page 1 (cf. plafond d'emission plus bas).
        $forced_home = 0;

        // v3.32.6 — Garantir la page d'accueil dans sitemap-page (page 1)
        // La home est trop critique pour dépendre de is_excluded() qui peut
        // retourner faux positif sur redirect orphelins ou canonicals legacy.
        // → On check UNIQUEMENT le noindex explicite (action humaine délibérée).
        if ( $post_type === 'page' && $page === 1 ) {
            $show     = get_option( 'show_on_front' );
            $front_id = (int) get_option( 'page_on_front' );
            if ( $show === 'page' && $front_id > 0 ) {
                $home_url = home_url( '/' );
                $already  = false;
                foreach ( $urls as $u ) {
                    if ( untrailingslashit( $u['loc'] ) === untrailingslashit( $home_url ) ) {
                        $already = true;
                        break;
                    }
                }
                if ( ! $already ) {
                    // v3.32.6 — Check UNIQUEMENT noindex explicite, pas is_excluded()
                    $front_post  = get_post( $front_id );
                    $is_publish  = $front_post && $front_post->post_status === 'publish';
                    $has_noindex = false;

                    if ( $is_publish ) {
                        // Noindex meta par-page (action admin via metabox HTS Robots)
                        $robots_meta = get_post_meta( $front_id, '_hts_robots_meta', true );
                        if ( is_array( $robots_meta ) ) {
                            $has_noindex = in_array( 'noindex', $robots_meta, true );
                        } elseif ( is_string( $robots_meta ) && stripos( $robots_meta, 'noindex' ) !== false ) {
                            $has_noindex = true;
                        }
                        // Noindex global pour le post type 'page'
                        if ( ! $has_noindex ) {
                            $global = get_option( 'htsfree_robots_global', array() );
                            if ( ! empty( $global['page'] ) && is_array( $global['page'] )
                                 && in_array( 'noindex', $global['page'], true ) ) {
                                $has_noindex = true;
                            }
                        }
                    }

                    if ( $is_publish && ! $has_noindex ) {
                        array_unshift( $urls, array(
                            'loc'        => $home_url,
                            'lastmod'    => get_post_modified_time( 'Y-m-d\TH:i:sP', true, $front_id ),
                            'changefreq' => 'daily',
                            'priority'   => '1.0',
                        ) );
                        $forced_home = 1;
                        /* translators: %d: page ID of the site front page. */
                        self::log( sprintf( __( 'Sitemap: homepage forced into the sitemap (page #%d)', 'hack-the-seo' ), $front_id ), 'info' );
                    }
                }
            }
        }

        // v1.0.9 (BUG 28) — show_on_front=posts (config WP par defaut) : la home est
        // l'index du blog, sans post support, donc get_eligible_urls() ne peut jamais
        // la renvoyer et elle etait absente de TOUS les sitemaps. On l'injecte en tete
        // de la page 1 du sitemap 'post', comme la home statique l'est pour 'page'.
        // On respecte le noindex EXPLICITE du site : blog_public='0' (« Demander aux
        // moteurs de recherche de ne pas indexer », Reglages > Lecture) = noindex
        // global du coeur WP → dans ce cas on n'injecte pas.
        if ( $post_type === 'post' && $page === 1 ) {
            $show = get_option( 'show_on_front' );
            if ( $show === 'posts' ) {
                $home_url = home_url( '/' );
                $already  = false;
                foreach ( $urls as $u ) {
                    if ( untrailingslashit( $u['loc'] ) === untrailingslashit( $home_url ) ) {
                        $already = true;
                        break;
                    }
                }
                if ( ! $already && get_option( 'blog_public', '1' ) !== '0' ) {
                    array_unshift( $urls, array(
                        'loc'        => $home_url,
                        'lastmod'    => $this->get_latest_modified( 'post' ),
                        'changefreq' => 'daily',
                        'priority'   => '1.0',
                    ) );
                    $forced_home = 1;
                    self::log( __( 'Sitemap: blog homepage forced into the post sitemap (show_on_front=posts)', 'hack-the-seo' ), 'info' );
                }
            }
        }

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xsl  = $this->get_xsl_url( 'urlset' );
        if ( $xsl ) {
            $xml .= '<?xml-stylesheet type="text/xsl" href="' . esc_url( $xsl ) . '"?>' . "\n";
        }
        $xml .= $this->get_urlset_open() . "\n";

        // v1.0.9 — Le budget d'URLs REELLES reste $max ; la home forcee (BUG 28 /
        // v3.32.6) s'ajoute en extra pour ne jamais evincer un post reel de la page 1
        // (une entree de plus, tres en deca de la limite de 50 000 URLs du protocole).
        $emit_cap = $max + $forced_home;
        $count = 0;
        foreach ( $urls as $u ) {
            if ( $count >= $emit_cap ) break;
            $xml .= $this->build_url_entry( $u );
            $count++;
        }

        $xml .= '</urlset>';

        $this->update_stats( 'pt_' . $post_type, $count, 0 );
        /* translators: 1: content type slug, 2: number of URLs. */
        self::log( sprintf( __( 'Sitemap %1$s regenerated: %2$d URLs', 'hack-the-seo' ), $post_type, $count ), 'success' );

        return $xml;
    }

    /* ══════════════════════════════════════════════
     *  GENERATE: TAXONOMY SITEMAP
     * ══════════════════════════════════════════════ */

    private function generate_taxonomy_sitemap( $taxonomy ) {
        $urls = array();
        $tax_obj = get_taxonomy( $taxonomy );

        if ( $tax_obj && $tax_obj->public && is_taxonomy_viewable( $tax_obj ) ) { // v1.1.24
            // v1.1.18 : « lang => '' » neutralise le filtre
            // de langue de Polylang, comme pour les contenus. Sans lui, le sitemap
            // servi en front ne listait que les termes de la langue courante.
            $terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => true, 'number' => 1000, 'lang' => '' ) );
            $settings = self::get_settings();
            $global_robots = get_option( 'htsfree_robots_global', array() );

            // v2.10.60.2: Skip if entire taxonomy is globally noindex
            $skip_all = isset( $global_robots[ $taxonomy ] ) && is_array( $global_robots[ $taxonomy ] ) && in_array( 'noindex', $global_robots[ $taxonomy ], true );

            if ( ! is_wp_error( $terms ) && ! empty( $terms ) && ! $skip_all ) {
                // v1.0.15 : les <lastmod> de TOUS les termes sont calculés en une requête
                // groupée par tranche de 200 (avant : une requête WP_Query PAR terme, soit
                // jusqu'à 1000 requêtes dans une requête front non cachée).
                $lastmods = $this->get_terms_lastmod( $terms );

                foreach ( $terms as $term ) {
                    // v2.10.60.2: Filter noindex at term level (HTS + Yoast + Rank Math)
                    if ( ! empty( $settings['exclude_noindex'] ) && self::is_term_noindex( $term ) ) continue;

                    $link = get_term_link( $term );
                    if ( is_wp_error( $link ) ) continue;

                    $ttid    = isset( $term->term_taxonomy_id ) ? (int) $term->term_taxonomy_id : 0;
                    $lastmod = isset( $lastmods[ $ttid ] ) ? $lastmods[ $ttid ] : '';

                    $entry = array( 'loc' => $link, 'lastmod' => $lastmod );
                    if ( ! empty( $settings['include_legacy_tags'] ) ) {
                        $entry['changefreq'] = 'weekly';
                        $entry['priority']   = '0.4';
                    }
                    $urls[] = $entry;
                }
            }
        }

        // v2.10.60.2: ALWAYS return valid XML (never empty string → never 404)
        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xsl  = $this->get_xsl_url( 'standard' );
        if ( $xsl ) $xml .= '<?xml-stylesheet type="text/xsl" href="' . esc_url( $xsl ) . '"?>' . "\n";
        $xml .= $this->get_urlset_open() . "\n";
        foreach ( $urls as $u ) $xml .= $this->build_url_entry( $u );
        $xml .= '</urlset>';

        $this->update_stats( 'tax-' . $taxonomy, count( $urls ), 0 );
        $tax_label = ( $tax_obj && $tax_obj->label ) ? $tax_obj->label : $taxonomy;
        if ( function_exists( 'htsfree_add_log' ) ) {
            /* translators: 1: taxonomy label, 2: number of eligible terms. */
            htsfree_add_log( sprintf( __( 'Sitemap taxonomy "%1$s": %2$d eligible terms', 'hack-the-seo' ), $tax_label, count( $urls ) ), count( $urls ) > 0 ? 'success' : 'info', 'sitemap' );
        }

        return $xml;
    }

    /**
     * v1.0.15 — Date de dernière modification (GMT) du contenu publié le plus récent de
     * chaque terme, en UNE requête groupée par tranche de 200 termes.
     *
     * Remplace le get_posts() par terme de generate_taxonomy_sitemap() : sur une
     * taxonomie à 1000 termes, la page /sitemap-tax-*.xml déclenchait 1000 requêtes
     * dans une requête front non cachée (timeout sur mutualisé).
     *
     * @param array $terms Termes retournés par get_terms().
     * @return array<int,string> term_taxonomy_id => date ISO 8601 (GMT).
     */
    private function get_terms_lastmod( $terms ) {
        global $wpdb;
        $map   = array();
        $ttids = array();
        foreach ( (array) $terms as $t ) {
            if ( ! empty( $t->term_taxonomy_id ) ) {
                $ttids[] = (int) $t->term_taxonomy_id;
            }
        }
        $ttids = array_values( array_unique( $ttids ) );
        if ( empty( $ttids ) ) {
            return $map;
        }

        foreach ( array_chunk( $ttids, 200 ) as $chunk ) {
            $placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Aggregate over the WP core term_relationships/posts tables (language-agnostic, like the rest of this module); the only interpolated part is the "%d, %d, ..." placeholder list built from count($chunk) (hence the sniff cannot see the placeholders), every term_taxonomy_id is bound via $wpdb->prepare(), and the result is already cached by the surrounding sitemap transient.
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT tr.term_taxonomy_id AS ttid, MAX(p.post_modified_gmt) AS last_modified
                 FROM {$wpdb->term_relationships} tr
                 INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
                 WHERE p.post_status = 'publish' AND tr.term_taxonomy_id IN ({$placeholders})
                 GROUP BY tr.term_taxonomy_id",
                $chunk
            ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            foreach ( (array) $rows as $row ) {
                if ( empty( $row->last_modified ) ) continue;
                $ts = strtotime( $row->last_modified );
                if ( ! $ts ) continue;
                $map[ (int) $row->ttid ] = gmdate( 'Y-m-d\TH:i:s+00:00', $ts );
            }
        }

        return $map;
    }

    /**
     * v2.10.60.2: Check if a term has noindex meta (HTS, Yoast, Rank Math).
     */
    private static function is_term_noindex( $term ) {
        if ( ! $term || empty( $term->term_id ) ) return false;
        $tid = (int) $term->term_id;

        // HTS native
        $hts = get_term_meta( $tid, '_hts_robots_meta', true );
        if ( is_array( $hts ) && in_array( 'noindex', $hts, true ) ) return true;
        if ( is_string( $hts ) && strpos( $hts, 'noindex' ) !== false ) return true;

        // v1.1.18 : les reglages d'un concurrent ne sont lus
        // que s'il est encore actif. Un plugin desinstalle laisse ses donnees en base :
        // les honorer excluait du sitemap des termes que plus rien ne met en noindex.
        $yoast_actif = ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' ) );
        $rm_actif    = ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) );

        // Yoast (wpseo_taxonomy_meta option)
        $yoast = $yoast_actif ? get_option( 'wpseo_taxonomy_meta', array() ) : array();
        if ( ! empty( $yoast[ $term->taxonomy ][ $tid ]['wpseo_noindex'] ) && $yoast[ $term->taxonomy ][ $tid ]['wpseo_noindex'] === 'noindex' ) return true;

        // Rank Math (term meta)
        $rm = $rm_actif ? get_term_meta( $tid, 'rank_math_robots', true ) : '';
        if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) return true;

        return false;
    }

    /**
     * v2.10.60.2: Count eligible terms for sitemap (excludes noindex).
     */
    private static function count_eligible_terms( $taxonomy ) {
        // v1.1.18 : toutes langues Polylang, comme le sitemap servi.
        $terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => true, 'number' => 1000, 'lang' => '' ) );
        if ( is_wp_error( $terms ) || empty( $terms ) ) return 0;
        $settings = self::get_settings();
        if ( empty( $settings['exclude_noindex'] ) ) return count( $terms );
        $count = 0;
        foreach ( $terms as $t ) { if ( ! self::is_term_noindex( $t ) ) $count++; }
        return $count;
    }

    /**
     * v2.10.60.4: Count posts eligible for sitemap (after exclusion filters).
     * Early-exit: returns as soon as ≥1 eligible post is found.
     */
    private function count_eligible_posts( $post_type ) {
        $posts = get_posts( array(
            'post_type' => $post_type, 'post_status' => 'publish',
            'posts_per_page' => 200, 'fields' => 'ids', 'lang' => '',
        ) );
        if ( empty( $posts ) ) return 0;
        $settings = self::get_settings();
        foreach ( $posts as $pid ) {
            if ( ! $this->is_excluded( $pid, $settings ) ) return 1;
        }
        return 0;
    }

    /* ══════════════════════════════════════════════
     *  GENERATE: IMAGE SITEMAP
     * ══════════════════════════════════════════════ */

    private function generate_image_sitemap() {
        $settings = self::get_settings();

        $posts = get_posts( array(
            'post_type'      => $settings['post_types'],
            'post_status'    => 'publish',
            'posts_per_page' => $settings['max_urls_per_sitemap'],
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'lang'           => '',
        ) );

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
        $xml .= '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

        $count       = 0;
        $img_count   = 0;
        $no_img      = 0;

        // v3.64.44 (anti-rafale BDD) : précharger en 1 requête (post_parent IN) toutes les images
        // attachées du batch au lieu d'un get_children PAR post (N+1 au render du sitemap).
        $this->preload_attached_images( wp_list_pluck( $posts, 'ID' ) );

        foreach ( $posts as $p ) {
            if ( $this->is_excluded( $p->ID, $settings ) ) continue;
            // v1.1.24 : respecte la page reservee aux membres (ni ses images ni leur legende).
            if ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $p ) ) continue;

            // v2.10.60.5: Safe extraction — don't crash sitemap on a single broken post
            try {
                $images = $this->get_post_images( $p->ID );
            } catch ( \Throwable $e ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    /* translators: 1: post ID, 2: error message. */
                    htsfree_add_log( sprintf( __( 'Post #%1$d skipped in the image sitemap: %2$s', 'hack-the-seo' ), $p->ID, $e->getMessage() ), 'warning', 'sitemap' );
                }
                continue;
            }
            if ( empty( $images ) ) {
                $no_img++;
                continue;
            }

            // v1.0.15 : on assemble d'abord les images, et on n'émet le bloc <url> que
            // s'il en reste au moins une. Une URL vidée de toutes ses images (ex. src
            // rejeté) ne doit pas produire un <url> sans <image:image>.
            $img_xml   = '';
            $img_local = 0;
            foreach ( $images as $img ) {
                // v1.0.15 : garde finale — un <image:loc></image:loc> vide ne doit jamais
                // sortir (esc_url() renvoie '' sur un schéma non autorisé).
                $loc = esc_url( $img['url'] );
                if ( '' === $loc ) continue;
                $img_xml .= "    <image:image>\n";
                $img_xml .= '      <image:loc>' . $loc . "</image:loc>\n";
                if ( ! empty( $img['title'] ) ) {
                    $img_xml .= '      <image:title>' . $this->xml_escape( $img['title'] ) . "</image:title>\n";
                }
                if ( ! empty( $img['alt'] ) ) {
                    $img_xml .= '      <image:caption>' . $this->xml_escape( $img['alt'] ) . "</image:caption>\n";
                }
                $img_xml .= "    </image:image>\n";
                $img_local++;
            }

            if ( '' === $img_xml ) {
                $no_img++;
                continue;
            }

            $xml .= "  <url>\n";
            $xml .= '    <loc>' . esc_url( self::get_safe_permalink( $p->ID ) ) . "</loc>\n";
            $xml .= $img_xml;
            $xml .= "  </url>\n";
            $img_count += $img_local;
            $count++;
        }

        $xml .= '</urlset>';

        $this->update_stats( 'images', $count, 0, array( 'total_images' => $img_count, 'pages_no_image' => $no_img ) );
        /* translators: 1: number of pages, 2: number of images, 3: number of pages without images. */
        self::log( sprintf( __( 'Image sitemap: %1$d pages, %2$d images (%3$d pages without images)', 'hack-the-seo' ), $count, $img_count, $no_img ), 'success' );

        return $xml;
    }

    /* ══════════════════════════════════════════════
     *  GENERATE: NEWS SITEMAP (Google News — last 48h)
     * ══════════════════════════════════════════════ */

    private function generate_news_sitemap() {
        $settings = self::get_settings();
        // v2.10.60.3: Never return '' — always valid XML
        if ( empty( $settings['news_sitemap'] ) ) return $this->build_empty_sitemap( 'news' );

        $pub_name = $settings['news_publication_name'] ?: get_bloginfo( 'name' );
        $pub_lang = $settings['news_language'] ?: substr( get_locale(), 0, 2 );
        $pts      = $settings['news_post_types'] ?: array( 'post' );

        // Google News: only articles published in the last 48 hours
        $posts = get_posts( array(
            'post_type'      => $pts,
            'post_status'    => 'publish',
            'posts_per_page' => 1000,
            'date_query'     => array( array( 'after' => '48 hours ago' ) ),
            'orderby'        => 'date',
            'order'          => 'DESC',
            'lang'           => '',
        ) );

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
        $xml .= '        xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";

        $count = 0;
        foreach ( $posts as $p ) {
            if ( $this->is_excluded( $p->ID, $settings ) ) continue;

            $xml .= "  <url>\n";
            $xml .= '    <loc>' . esc_url( self::get_safe_permalink( $p->ID ) ) . "</loc>\n";
            $xml .= "    <news:news>\n";
            $xml .= "      <news:publication>\n";
            $xml .= '        <news:name>' . $this->xml_escape( $pub_name ) . "</news:name>\n";
            $xml .= '        <news:language>' . esc_html( $pub_lang ) . "</news:language>\n";
            $xml .= "      </news:publication>\n";
            $xml .= '      <news:publication_date>' . esc_html( get_the_date( 'c', $p ) ) . "</news:publication_date>\n";
            $xml .= '      <news:title>' . $this->xml_escape( get_the_title( $p ) ) . "</news:title>\n";
            $xml .= "    </news:news>\n";
            $xml .= "  </url>\n";
            $count++;
        }

        $xml .= '</urlset>';

        $this->update_stats( 'news', $count, 0 );
        /* translators: %d: number of articles. */
        htsfree_add_log( sprintf( __( 'News sitemap: %d articles (last 48 hours)', 'hack-the-seo' ), $count ), 'success', 'sitemap' );

        return $xml;
    }

    /* ══════════════════════════════════════════════
     *  GENERATE: VIDEO SITEMAP
     * ══════════════════════════════════════════════ */

    private function generate_video_sitemap() {
        $settings = self::get_settings();
        // v2.10.60.3: Never return '' — always valid XML
        if ( empty( $settings['video_sitemap'] ) ) return $this->build_empty_sitemap( 'video' );

        $posts = get_posts( array(
            'post_type'      => $settings['post_types'],
            'post_status'    => 'publish',
            'posts_per_page' => $settings['max_urls_per_sitemap'],
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'lang'           => '',
        ) );

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
        $xml .= '        xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";

        $count = 0;
        foreach ( $posts as $p ) {
            if ( $this->is_excluded( $p->ID, $settings ) ) continue;
            // v1.1.24 : respecte la page reservee aux membres (ni sa video ni le debut de son texte).
            if ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $p ) ) continue;

            // v2.10.61: Parse videos from RAW content (no shortcode execution)
            $videos = $this->extract_videos_safe( $p );
            if ( empty( $videos ) ) continue;

            foreach ( $videos as $video ) {
                $xml .= "  <url>\n";
                $xml .= '    <loc>' . esc_url( self::get_safe_permalink( $p->ID ) ) . "</loc>\n";
                $xml .= "    <video:video>\n";
                $xml .= '      <video:title>' . $this->xml_escape( get_the_title( $p ) ) . "</video:title>\n";
                // v2.10.61.1: Use raw post_content as fallback (no $content var since v2.10.61 refactor)
                $desc = get_the_excerpt( $p ) ?: wp_trim_words( wp_strip_all_tags( $p->post_content ), 25, '…' );
                $xml .= '      <video:description>' . $this->xml_escape( $desc ) . "</video:description>\n";
                if ( ! empty( $video['thumbnail'] ) ) {
                    $xml .= '      <video:thumbnail_loc>' . esc_url( $video['thumbnail'] ) . "</video:thumbnail_loc>\n";
                } elseif ( has_post_thumbnail( $p->ID ) ) {
                    $xml .= '      <video:thumbnail_loc>' . esc_url( get_the_post_thumbnail_url( $p->ID, 'medium' ) ) . "</video:thumbnail_loc>\n";
                }
                if ( ! empty( $video['url'] ) ) {
                    $xml .= '      <video:content_loc>' . esc_url( $video['url'] ) . "</video:content_loc>\n";
                }
                if ( ! empty( $video['embed'] ) ) {
                    $xml .= '      <video:player_loc>' . esc_url( $video['embed'] ) . "</video:player_loc>\n";
                }
                $xml .= '      <video:publication_date>' . esc_html( get_the_date( 'c', $p ) ) . "</video:publication_date>\n";
                $xml .= "    </video:video>\n";
                $xml .= "  </url>\n";
                $count++;
            }
        }

        $xml .= '</urlset>';

        $this->update_stats( 'video', $count, 0 );
        /* translators: %d: number of videos. */
        htsfree_add_log( sprintf( __( 'Video sitemap: %d videos detected', 'hack-the-seo' ), $count ), 'success', 'sitemap' );

        return $xml;
    }

    /**
     * Extract video embeds (YouTube, Vimeo, etc.) from post content.
     */
    // extract_videos() removed in v2.10.61.1 — replaced by extract_videos_safe() in v2.10.61

    /**
     * Get eligible URLs for a post type (excludes noindex, canonical-other, etc.)
     */
    private function get_eligible_urls( $post_type, $limit = 0, $offset = 0 ) {
        $settings = self::get_settings();
        $max = $limit > 0 ? $limit : (int) $settings['max_urls_per_sitemap'];

        // v1.0.9 (BUG 11) — Pagination par fenetre RAW sans chevauchement.
        // Avant : posts_per_page = $max + 50 (« overfetch » pour compenser les
        // exclusions) mais tronque a $max eligibles, PENDANT que la page suivante
        // repartait de l'offset brut ($page-1)*$max → les eligibles qui debordaient
        // de la fenetre etaient RE-EMIS page N+1 (doublons des qu'au moins 1 post
        // etait exclu). Correctif : on lit EXACTEMENT la fenetre brute
        // [offset, offset+max) — fenetres disjointes qui pavent tout [0,total), et le
        // nombre de pages est calcule sur ce meme total brut (generate_index) — puis
        // on filtre les exclusions DANS la fenetre. Zero doublon, zero perte : une
        // page peut simplement etre sous-remplie (URLs exclues), ce qui est conforme
        // au protocole sitemap. Tri deterministe (modified puis ID) pour que les
        // fenetres restent stables entre les requetes servant chaque page.
        $posts = get_posts( array(
            'post_type'      => $post_type,
            'post_status'    => 'publish',
            'posts_per_page' => $max,
            'offset'         => $offset,
            'orderby'        => 'modified ID',
            'order'          => 'DESC',
            'lang'           => '',
        ) );

        $urls = array();

        foreach ( $posts as $p ) {
            if ( count( $urls ) >= $max ) break;
            if ( $this->is_excluded( $p->ID, $settings ) ) continue;

            $urls[] = array(
                // v4.0.142 (SEO §2.4) : post_id requis pour que build_url_entry() émette les
                // alternates hreflang <xhtml:link> (sinon la clé manquait → hreflang jamais généré).
                'post_id'    => $p->ID,
                'loc'        => self::get_safe_permalink( $p->ID ),
                'lastmod'    => get_post_modified_time( 'Y-m-d\TH:i:sP', true, $p->ID ),
                'changefreq' => $settings['changefreq_page'],
                'priority'   => $settings['priority_page'],
            );
        }

        return $urls;
    }

    /**
     * Build a single <url> entry.
     */
    private function build_url_entry( $u ) {
        $settings = self::get_settings();
        $xml  = "  <url>\n";
        $xml .= '    <loc>' . esc_url( $u['loc'] ) . "</loc>\n";

        // Hreflang alternates for multilingual sites
        if ( ! empty( $u['post_id'] ) && class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
            $alternates = $this->get_hreflang_alternates( (int) $u['post_id'] );
            foreach ( $alternates as $lang => $url ) {
                $xml .= '    <xhtml:link rel="alternate" hreflang="' . esc_attr( $lang ) . '" href="' . esc_url( $url ) . '" />' . "\n";
            }
        }

        if ( ! empty( $u['lastmod'] ) ) {
            $xml .= '    <lastmod>' . esc_html( $u['lastmod'] ) . "</lastmod>\n";
        }
        if ( $settings['include_legacy_tags'] ) {
            $xml .= '    <changefreq>' . esc_html( $u['changefreq'] ) . "</changefreq>\n";
            $xml .= '    <priority>' . esc_html( $u['priority'] ) . "</priority>\n";
        }
        $xml .= "  </url>\n";
        return $xml;
    }

    /**
     * Get the urlset opening tag with xhtml namespace if multilingual.
     */
    /**
     * v2.10.60.3: Build empty-but-valid sitemap XML. Prevents 404 on announced URLs.
     */
    private function build_empty_sitemap( $type = 'standard' ) {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        switch ( $type ) {
            case 'news':  $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">'; break;
            case 'video': $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">'; break;
            case 'image': $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'; break;
            default:      $xml .= $this->get_urlset_open(); break;
        }
        $xml .= "\n</urlset>";
        return $xml;
    }

    private function get_urlset_open() {
        $xml = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
        // v4.0.150 (SEO) : n'émettre xmlns:xhtml que si des alternates hreflang seront réellement
        // produits. get_hreflang_alternates() ne gère QUE 'wpml' et 'polylang' ; pour les autres
        // méthodes (ex. 'url' / TranslatePress) aucun <xhtml:link> n'est émis → l'attribut serait inutile.
        if ( class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual()
            && in_array( HTSFree_Language::detect_method(), array( 'wpml', 'polylang' ), true ) ) {
            $xml .= ' xmlns:xhtml="http://www.w3.org/1999/xhtml"';
        }
        $xml .= '>';
        return $xml;
    }

    /**
     * Get hreflang alternate URLs for a post (WPML, Polylang).
     *
     * @param int $post_id
     * @return array  e.g. [ 'fr' => 'https://...', 'en' => 'https://...', 'x-default' => '...' ]
     */
    private function get_hreflang_alternates( $post_id ) {
        if ( ! class_exists( 'HTSFree_Language' ) ) return array();

        $alternates = array();
        $method = HTSFree_Language::detect_method();

        if ( $method === 'wpml' ) {
            $post_type = get_post_type( $post_id );
            $trid = apply_filters( 'wpml_element_trid', null, $post_id, 'post_' . $post_type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre appartenant a WPML : nom impose par WPML.
            if ( $trid ) {
                $translations = apply_filters( 'wpml_get_element_translations', null, $trid, 'post_' . $post_type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre appartenant a WPML : nom impose par WPML.
                if ( is_array( $translations ) ) {
                    foreach ( $translations as $t ) {
                        if ( ! empty( $t->element_id )
                            && get_post_status( $t->element_id ) === 'publish'
                            // v4.0.150 (SEO) : ne pas déclarer en hreflang une traduction elle-même
                            // exclue du sitemap (noindex, sous 301, ou canonicalisée ailleurs).
                            && ! $this->is_excluded( (int) $t->element_id ) ) {
                            $alternates[ $t->language_code ] = get_permalink( $t->element_id );
                        }
                    }
                }
            }
        } elseif ( $method === 'polylang' && function_exists( 'pll_get_post_translations' ) ) {
            $translations = pll_get_post_translations( $post_id );
            if ( is_array( $translations ) ) {
                foreach ( $translations as $lang => $tid ) {
                    if ( $tid && get_post_status( $tid ) === 'publish'
                        // v4.0.150 (SEO) : idem — exclure les traductions noindex / 301 / canonical-ailleurs.
                        && ! $this->is_excluded( (int) $tid ) ) {
                        $alternates[ $lang ] = get_permalink( $tid );
                    }
                }
            }
        }

        // x-default = site default language
        if ( count( $alternates ) >= 2 ) {
            $default_lang = HTSFree_Language::get_site_default_lang();
            if ( isset( $alternates[ $default_lang ] ) ) {
                $alternates['x-default'] = $alternates[ $default_lang ];
            }
        }

        return $alternates;
    }

    /* ══════════════════════════════════════════════
     *  EXCLUSION LOGIC
     * ══════════════════════════════════════════════ */

    /**
     * v1.1.18 : page systeme WooCommerce (panier,
     * commande, compte, CGV) ? Delegue a HTSFree_Meta_Tags::is_wc_system_page(),
     * qui leur pose « noindex, follow » : une seule source de verite. Repli sur
     * les pages declarees a WooCommerce si la methode venait a manquer.
     * Sert aussi a llms-full.txt.
     *
     * @param int $post_id ID du contenu.
     * @return bool
     */
    public static function is_wc_system_page( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 || ! function_exists( 'wc_get_page_id' ) ) {
            return false;
        }
        if ( class_exists( 'HTSFree_Meta_Tags' ) && method_exists( 'HTSFree_Meta_Tags', 'is_wc_system_page' ) ) {
            return (bool) HTSFree_Meta_Tags::is_wc_system_page( $post_id );
        }
        foreach ( array( 'cart', 'checkout', 'myaccount', 'terms' ) as $wc_page ) {
            if ( (int) wc_get_page_id( $wc_page ) === $post_id ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if a post should be excluded from sitemaps.
     *
     * EXCLUSION RULES (best practices 2025):
     *   1. noindex pages (per-page or global rule)
     *   2. Canonical pointing to another URL (sitemap = canonical signal)
     *   3. Active redirect from this URL (only 200 OK in sitemaps)
     *   4. Draft, private, password-protected
     */
    private function is_excluded( $post_id, $settings = null ) {
        if ( ! $settings ) $settings = self::get_settings();

        // v1.1.18 : pages systeme WooCommerce (panier,
        // commande, compte, CGV). Elles portent « noindex, follow » : le sitemap ne
        // doit pas demander a Google de les explorer. Meme regle que Meta Tags.
        if ( self::is_wc_system_page( (int) $post_id ) ) {
            return true;
        }

        // 1) noindex check
        if ( $settings['exclude_noindex'] ) {
            // Per-page robots meta — normalize: can be array ['noindex'] OR string "noindex,nofollow"
            $robots = get_post_meta( $post_id, '_hts_robots_meta', true );
            if ( self::robots_has_noindex( $robots ) ) {
                return true;
            }
            // Also check global noindex rules: stored as ['post' => ['noindex', ...], 'page' => [...]]
            $global = get_option( 'htsfree_robots_global', array() );
            $post   = get_post( $post_id );
            if ( $post && isset( $global[ $post->post_type ] ) ) {
                $g_rules = $global[ $post->post_type ];
                if ( is_array( $g_rules ) && in_array( 'noindex', $g_rules, true ) ) {
                    return true;
                }
            }
            // Also check via HTS_Robots::is_noindex() for maximum safety
            if ( class_exists( 'HTSFree_Robots' ) && HTSFree_Robots::is_noindex( $post_id ) ) {
                return true;
            }
            // v1.1.24 : noindex pose dans une extension SEO ENCORE ACTIVE, tant que la page
            // n'a pas de reglage Hack The SEO : coherent avec la page servie.
            if ( self::concurrent_noindex( $post_id ) ) {
                return true;
            }
        }

        // 2) canonical pointing elsewhere
        if ( $settings['exclude_canonical_other'] ) {
            $canon = get_post_meta( $post_id, '_hts_canonical_url', true );
            if ( $canon && ! empty( $canon ) ) {
                $self_url = get_permalink( $post_id );
                if ( untrailingslashit( $canon ) !== untrailingslashit( $self_url ) ) {
                    return true;
                }
            }
        }

        // 3) Active redirect from this URL → should NOT be in sitemap
        // v3.64.44 (anti-rafale BDD) : avant, on faisait SHOW TABLES + COUNT(*) PAR URL → N+1
        // massif à la génération du sitemap (cause de la rafale post-install). Désormais on
        // précharge UNE fois (static) toutes les sources de redirect actives (enabled=1,
        // is_regex=0) et on teste l'exclusion EN MÉMOIRE — mêmes 3 normalisations, comportement
        // strictement identique. exclude_redirected=true reste le défaut.
        if ( ! empty( $settings['exclude_redirected'] ) && class_exists( 'HTSFree_Redirects' ) ) {
            $redirect_sources = self::get_active_redirect_sources();
            if ( ! empty( $redirect_sources ) ) {
                $post_url  = get_permalink( $post_id );
                $post_path = wp_parse_url( $post_url, PHP_URL_PATH ) ?: '/';
                // v3.32.5 — Préserver '/' pour la home, sinon rtrim normal
                $post_path = ( $post_path === '/' ) ? '/' : rtrim( $post_path, '/' );
                if ( isset( $redirect_sources[ $post_path ] )
                    || isset( $redirect_sources[ ltrim( $post_path, '/' ) ] )
                    || isset( $redirect_sources[ $post_path . '/' ] ) ) {
                    return true;
                }
            }
        }

        // 4) Draft, private, password-protected
        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) return true;
        if ( ! empty( $post->post_password ) ) return true;

        return false;
    }

    /**
     * v1.1.24 : la page est-elle cachee a Google par une extension SEO ACTIVE (Yoast,
     * Rank Math, SEOPress, The SEO Framework) ? Seulement quand la page n'a pas de
     * reglage robots Hack The SEO, qui prime. Une extension desactivee n'est jamais
     * lue : ses anciennes valeurs restees en base ne sont plus servies.
     *
     * @param  int $post_id Contenu.
     * @return bool
     */
    public static function concurrent_noindex( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return false;
        }
        $propre = get_post_meta( $post_id, '_hts_robots_meta', true );
        if ( ( is_array( $propre ) && ! empty( $propre ) ) || ( is_string( $propre ) && '' !== trim( $propre ) ) ) {
            return false;
        }
        if ( defined( 'WPSEO_VERSION' ) && '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
            return true;
        }
        if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
            $rm = get_post_meta( $post_id, 'rank_math_robots', true );
            if ( ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) || ( is_string( $rm ) && false !== strpos( $rm, 'noindex' ) ) ) {
                return true;
            }
        }
        if ( defined( 'SEOPRESS_VERSION' ) && 'yes' === (string) get_post_meta( $post_id, '_seopress_robots_index', true ) ) {
            return true;
        }
        if ( ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'the_seo_framework' ) ) && '1' === (string) get_post_meta( $post_id, '_genesis_noindex', true ) ) {
            return true;
        }
        return false;
    }

    /**
     * v3.64.44 (anti-rafale BDD) : ensemble (clé = source_url) des redirects ACTIFS non-regex,
     * chargé UNE seule fois par requête (static). Remplace le SHOW TABLES + COUNT(*) par URL de
     * is_excluded() (N+1 au render du sitemap). Lecture seule. Le cas is_regex est inchangé :
     * comme avant, seules les sources EXACTES (is_regex=0) excluent une URL du sitemap.
     *
     * @return array<string,bool>
     */
    private static function get_active_redirect_sources() {
        static $cache = null;
        if ( $cache !== null ) {
            return $cache;
        }
        $cache = array();
        global $wpdb;
        $table = $wpdb->prefix . 'hts_redirects';
        // Circuit breaker quota (v3.64.41) : si la base sature, on n'insiste pas (set vide → 0 exclusion).
        if ( function_exists( 'htsfree_db_quota_tripped' ) && htsfree_db_quota_tripped() ) {
            return $cache;
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table ($wpdb->prefix . 'hts_redirects'); the table name is an internal constant (not user input), the query carries no user values, and the result is already memoized in a static per-request cache. No core API exists for this table.
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) === $table ) {
            // v1.0.15 : borne de sécurité. La requête n'avait AUCUN LIMIT : une table de
            // redirections gonflée par un import (centaines de milliers de lignes) se
            // chargeait entière en mémoire pendant la génération du sitemap. 20 000 est
            // très au-dessus de tout usage réel : aucun site normal n'est affecté.
            $sources = $wpdb->get_col( "SELECT source_url FROM {$table} WHERE enabled = 1 AND is_regex = 0 LIMIT 20000" );
            foreach ( (array) $sources as $s ) {
                if ( $s !== null && $s !== '' ) {
                    $cache[ (string) $s ] = true;
                }
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $cache;
    }

    /**
     * Check if robots meta value contains 'noindex'.
     * Handles ALL storage formats:
     *   - Array (from Robots metabox):  ['noindex', 'nofollow']
     *   - String (from Migration/Panel): "noindex,nofollow" or "noindex"
     *   - Serialized (legacy):           a:1:{i:0;s:7:"noindex";}
     *
     * @param mixed $robots  The raw meta value from get_post_meta()
     * @return bool
     */
    private static function robots_has_noindex( $robots ) {
        if ( empty( $robots ) ) return false;
        // Array format (Robots metabox)
        if ( is_array( $robots ) ) {
            return in_array( 'noindex', $robots, true );
        }
        // String format (Migration Wizard / SEO Panel)
        if ( is_string( $robots ) ) {
            // Check comma-separated: "noindex,nofollow"
            $parts = array_map( 'trim', explode( ',', $robots ) );
            return in_array( 'noindex', $parts, true );
        }
        return false;
    }

    /**
     * Parse a paginated sitemap type slug like "post-2" → post type "post", page 2.
     * Returns null if not a valid paginated type.
     *
     * @param string $type       The slug from URL (e.g. "post-2", "product-3")
     * @param array  $post_types Allowed post types
     * @return array|null        ['type' => 'post', 'page' => 2] or null
     */
    /**
     * v1.1.18 : le nom demande correspond-il a un sitemap que ce site sert ?
     *
     * Memes regles que generate_index() : type de contenu indexe (et ses pages
     * existantes), taxonomie publique si les sitemaps de taxonomies sont actifs,
     * images / news / video si leur reglage est actif. Tout le reste = 404, sans
     * generation ni cache : un nom invente ne doit rien ecrire sur le site.
     *
     * @param string $type     Nom extrait de l'URL (sitemap-<type>.xml).
     * @param array  $settings Reglages du module.
     * @return bool
     */
    private function is_servable_type( $type, $settings ) {
        $type = (string) $type;
        if ( 'index' === $type ) {
            return true;
        }
        $post_types = (array) $settings['post_types'];
        if ( in_array( $type, $post_types, true ) ) {
            return true;
        }
        if ( 'images' === $type ) {
            return ! empty( $settings['image_sitemap'] );
        }
        if ( 'news' === $type ) {
            return ! empty( $settings['news_sitemap'] );
        }
        if ( 'video' === $type ) {
            return ! empty( $settings['video_sitemap'] );
        }
        if ( 0 === strpos( $type, 'tax-' ) ) {
            $tax = get_taxonomy( substr( $type, 4 ) );
            return ! empty( $settings['taxonomy_sitemap'] ) && $tax && $tax->public && 'post_format' !== $tax->name && is_taxonomy_viewable( $tax ); // v1.1.24
        }
        $pt_page = self::parse_paginated_type( $type, $post_types );
        if ( ! $pt_page ) {
            return false;
        }
        $max = max( 1, (int) $settings['max_urls_per_sitemap'] );
        return $pt_page['page'] <= (int) ceil( $this->count_published_posts( $pt_page['type'] ) / $max );
    }

    private static function parse_paginated_type( $type, $post_types ) {
        // Match pattern: {post_type}-{page_number}
        if ( preg_match( '/^(.+)-(\d+)$/', $type, $m ) ) {
            $pt   = $m[1];
            $page = (int) $m[2];
            if ( $page >= 2 && in_array( $pt, $post_types, true ) ) {
                return array( 'type' => $pt, 'page' => $page );
            }
        }
        return null;
    }

    /* ══════════════════════════════════════════════
     *  HELPERS: XML-safe text escaping
     * ══════════════════════════════════════════════ */

    /**
     * Escape text for XML output.
     * esc_html() uses htmlspecialchars(double_encode=false) which leaves HTML
     * entities like &rsquo; &ndash; &eacute; untouched — invalid in XML.
     * This method decodes ALL HTML entities to UTF-8 first, then escapes
     * only the 5 XML-safe characters: & < > " '
     *
     * @param string $text
     * @return string XML-safe text
     */
    private function xml_escape( $text ) {
        if ( ! $text ) return '';
        // 1. Decode all HTML entities to UTF-8 characters
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        // 2. Escape for XML (only &, <, >, ", ')
        return htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES, 'UTF-8', true );
    }

    /* ══════════════════════════════════════════════
     *  HELPERS: Image extraction
     * ══════════════════════════════════════════════ */

    /**
     * v2.10.61: Extract images using Yoast-style technique — pure regex + WP APIs.
     * NEVER executes shortcodes/blocks/builders. Safe + fast (< 10ms/post).
     */
    private function get_post_images( $post_id ) {
        $images = array();
        $seen   = array();
        $site_host = wp_parse_url( home_url(), PHP_URL_HOST );

        $add = function( $url, $title = '', $alt = '' ) use ( &$images, &$seen, $site_host ) {
            if ( ! $url ) return;
            $url = trim( $url );
            if ( '' === $url ) return;
            if ( strpos( $url, '//' ) === 0 ) $url = 'https:' . $url;
            if ( strpos( $url, '/' ) === 0 ) $url = home_url( $url );
            // v1.0.15 : n'accepter QUE des URLs http(s) absolues. Un placeholder de
            // lazy-load (data:image/...) sortait en <image:loc></image:loc> vide, et un
            // src relatif ("dossier/img.jpg") était transformé par esc_url() en URL
            // inventée "http://dossier/img.jpg".
            $scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
            if ( 'http' !== $scheme && 'https' !== $scheme ) return;
            if ( isset( $seen[ $url ] ) ) return;
            $ih = wp_parse_url( $url, PHP_URL_HOST );
            if ( $ih && $ih !== $site_host ) return;
            $seen[ $url ] = true;
            $images[] = array( 'url' => $url, 'title' => $title, 'alt' => $alt );
        };

        // 1. Featured image
        $thumb_id = get_post_thumbnail_id( $post_id );
        if ( $thumb_id ) {
            $tu = wp_get_attachment_image_url( $thumb_id, 'full' );
            if ( $tu ) $add( $tu, get_the_title( $thumb_id ), get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) );
        }

        $post = get_post( $post_id );
        if ( ! $post ) return $images;
        $raw = $post->post_content;

        // 2. <img> tags in raw content (regex, ZERO execution)
        if ( $raw && preg_match_all( '/<img[^>]+>/i', $raw, $matches ) ) {
            foreach ( $matches[0] as $tag ) {
                $src = ''; $alt = ''; $ttl = '';
                // v1.0.15 : préférer data-src à src. Avec l'alternance d'origine, un
                // <img src="data:image/gif;..." data-src="photo.jpg"> (lazy-load) faisait
                // retenir le placeholder data: au lieu de la vraie image.
                if ( preg_match( '/\sdata-src=["\']([^"\']+)/i', $tag, $m ) ) {
                    $src = $m[1];
                } elseif ( preg_match( '/\ssrc=["\']([^"\']+)/i', $tag, $m ) ) {
                    $src = $m[1];
                }
                if ( ! $src ) continue;
                if ( preg_match( '/\salt=["\']([^"\']*)/i', $tag, $m ) ) $alt = $m[1];
                if ( preg_match( '/\stitle=["\']([^"\']*)/i', $tag, $m ) ) $ttl = $m[1];
                $add( $src, $ttl, $alt );
                if ( count( $images ) >= 50 ) break;
            }
        }

        // 3. Attached media (WP core — no execution)
        // v3.64.44 : si le batch a été préchargé (génération sitemap), on lit le cache (0 requête) ;
        // sinon fallback get_children (appels hors sitemap). Comportement identique.
        if ( $this->attached_cache !== null ) {
            $attached = isset( $this->attached_cache[ $post_id ] ) ? $this->attached_cache[ $post_id ] : array();
        } else {
            $attached = get_children( array( 'post_parent' => $post_id, 'post_type' => 'attachment', 'post_mime_type' => 'image', 'numberposts' => 50 ) );
        }
        if ( is_array( $attached ) ) {
            foreach ( $attached as $att ) {
                $au = wp_get_attachment_image_url( $att->ID, 'full' );
                if ( $au ) $add( $au, $att->post_title, get_post_meta( $att->ID, '_wp_attachment_image_alt', true ) );
            }
        }

        // 4. Elementor JSON (parsed, NOT rendered)
        $elem = get_post_meta( $post_id, '_elementor_data', true );
        if ( $elem && is_string( $elem ) ) {
            $decoded = json_decode( $elem, true );
            if ( is_array( $decoded ) ) $this->walk_elementor_images( $decoded, $add );
        }

        // 5. Extensibility filter
        return apply_filters( 'htsfree_sitemap_urlimages', $images, $post_id );
    }

    /**
     * v3.64.44 (anti-rafale BDD) : précharge en UNE requête (post_parent__in, borné au batch)
     * toutes les images attachées des posts du sitemap images, groupées par parent (cap 50/parent,
     * ordre date DESC — identique au get_children remplacé). Remplace N get_children par 1 requête.
     *
     * @param int[] $post_ids
     */
    private function preload_attached_images( $post_ids ) {
        $this->attached_cache = array();
        $post_ids = array_values( array_filter( array_map( 'intval', (array) $post_ids ) ) );
        if ( empty( $post_ids ) ) {
            return;
        }
        // Circuit breaker quota (v3.64.41) : en cas de saturation, pas de préchargement.
        if ( function_exists( 'htsfree_db_quota_tripped' ) && htsfree_db_quota_tripped() ) {
            return;
        }
        // v1.0.15 : le batch pouvait valoir 1000 parents et 'numberposts' => -1 ne posait
        // AUCUNE borne — une médiathèque de 60 000 images se chargeait entière en mémoire
        // (fatal sur mutualisé, cron comme front). On découpe par tranches de parents et
        // on plafonne le nombre total d'attachements chargés pour ce batch. Les parents
        // sont traités dans l'ordre du sitemap (modifiés récemment d'abord), donc la
        // dégradation éventuelle ne touche que la queue de la liste.
        $per_query = 100;
        $max_total = 5000;
        $loaded    = 0;
        foreach ( array_chunk( $post_ids, $per_query ) as $chunk ) {
            if ( $loaded >= $max_total ) {
                break;
            }
            $atts = get_posts( array(
                'post_type'        => 'attachment',
                'post_mime_type'   => 'image',
                'post_parent__in'  => $chunk, // borné au batch — PAS un scan site-wide
                'post_status'      => 'any',
                'numberposts'      => $max_total - $loaded,
                'orderby'          => 'date',
                'order'            => 'DESC',
                'no_found_rows'    => true,
            ) );
            $atts = (array) $atts;
            foreach ( $atts as $att ) {
                $pid = (int) $att->post_parent;
                if ( ! isset( $this->attached_cache[ $pid ] ) ) {
                    $this->attached_cache[ $pid ] = array();
                }
                if ( count( $this->attached_cache[ $pid ] ) < 50 ) {
                    $this->attached_cache[ $pid ][] = $att;
                }
            }
            $loaded += count( $atts );
            unset( $atts );
        }
    }

    /** v2.10.61: Recursively extract image URLs from Elementor JSON (no execution). */
    private function walk_elementor_images( $data, $add ) {
        foreach ( $data as $node ) {
            if ( ! is_array( $node ) ) continue;
            if ( isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
                $s = $node['settings'];
                foreach ( array( 'image', 'background_image', 'link_image', 'slide_image' ) as $k ) {
                    if ( isset( $s[ $k ]['url'] ) && is_string( $s[ $k ]['url'] ) ) $add( $s[ $k ]['url'] );
                }
                if ( isset( $s['gallery'] ) && is_array( $s['gallery'] ) ) {
                    foreach ( $s['gallery'] as $g ) { if ( isset( $g['url'] ) ) $add( $g['url'] ); }
                }
            }
            if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
                $this->walk_elementor_images( $node['elements'], $add );
            }
        }
    }

    /**
     * v2.10.61: Extract videos from raw content + Elementor JSON. No shortcode execution.
     */
    /**
     * v3.33.1 — Detect if at least 1 published post embeds a video.
     * Used to decide whether /sitemap-video.xml deserves to be listed in the master index.
     * Caches result 1h (option) so we don't scan all posts on every index render.
     */
    private function has_any_video_url() {
        $cache_key = 'htsfree_sitemap_has_videos';
        $cached    = get_transient( $cache_key );
        if ( $cached === 'yes' ) return true;
        if ( $cached === 'no' )  return false;

        $settings = self::get_settings();
        $posts = get_posts( array(
            'post_type'      => $settings['post_types'],
            'post_status'    => 'publish',
            'posts_per_page' => 100, // budget de scan raisonnable
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'fields'         => 'all',
            'lang'           => '',
        ) );

        foreach ( $posts as $p ) {
            $videos = $this->extract_videos_safe( $p );
            if ( ! empty( $videos ) ) {
                set_transient( $cache_key, 'yes', HOUR_IN_SECONDS );
                return true;
            }
        }
        set_transient( $cache_key, 'no', HOUR_IN_SECONDS );
        return false;
    }

    private function extract_videos_safe( $post ) {
        $videos = array();
        $seen = array();
        $add = function( $url, $embed = '', $thumb = '' ) use ( &$videos, &$seen ) {
            if ( ! $url && ! $embed ) return;
            $k = $url ?: $embed;
            if ( isset( $seen[ $k ] ) ) return;
            $seen[ $k ] = true;
            $videos[] = array( 'url' => $url, 'embed' => $embed, 'thumbnail' => $thumb );
        };

        $raw = $post->post_content;
        if ( $raw ) {
            // YouTube/Vimeo iframes
            if ( preg_match_all( '/<iframe[^>]+src=["\']([^"\']+)/i', $raw, $m ) ) {
                foreach ( $m[1] as $src ) {
                    if ( preg_match( '#youtube\.com/embed/([a-zA-Z0-9_-]+)#', $src, $v ) ) $add( 'https://www.youtube.com/watch?v=' . $v[1], $src );
                    elseif ( preg_match( '#player\.vimeo\.com/video/(\d+)#', $src, $v ) ) $add( 'https://vimeo.com/' . $v[1], $src );
                }
            }
            // YouTube/Vimeo URLs in content
            if ( preg_match_all( '#https?://(?:www\.)?(?:youtube\.com/watch\?v=|youtu\.be/)([a-zA-Z0-9_-]+)#i', $raw, $m ) ) {
                foreach ( $m[1] as $v ) $add( 'https://www.youtube.com/watch?v=' . $v, 'https://www.youtube.com/embed/' . $v );
            }
            if ( preg_match_all( '#https?://(?:www\.)?vimeo\.com/(\d+)#i', $raw, $m ) ) {
                foreach ( $m[1] as $v ) $add( 'https://vimeo.com/' . $v, 'https://player.vimeo.com/video/' . $v );
            }
        }

        // Elementor JSON
        $elem = get_post_meta( $post->ID, '_elementor_data', true );
        if ( $elem && is_string( $elem ) ) {
            $decoded = json_decode( $elem, true );
            if ( is_array( $decoded ) ) $this->walk_elementor_videos( $decoded, $add );
        }

        return apply_filters( 'htsfree_sitemap_urlvideos', $videos, $post->ID );
    }

    /** v2.10.61: Recursively extract video URLs from Elementor JSON. */
    private function walk_elementor_videos( $data, $add ) {
        foreach ( $data as $node ) {
            if ( ! is_array( $node ) ) continue;
            if ( isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
                $s = $node['settings'];
                if ( isset( $s['youtube_url'] ) && preg_match( '#(?:youtube\.com/watch\?v=|youtu\.be/|youtube\.com/embed/)([a-zA-Z0-9_-]+)#', $s['youtube_url'], $m ) ) {
                    $add( 'https://www.youtube.com/watch?v=' . $m[1], 'https://www.youtube.com/embed/' . $m[1] );
                }
                if ( isset( $s['vimeo_url'] ) && preg_match( '#vimeo\.com/(\d+)#', $s['vimeo_url'], $m ) ) {
                    $add( 'https://vimeo.com/' . $m[1], 'https://player.vimeo.com/video/' . $m[1] );
                }
            }
            if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
                $this->walk_elementor_videos( $node['elements'], $add );
            }
        }
    }

    /* ══════════════════════════════════════════════
     *  HELPERS: Dates
     * ══════════════════════════════════════════════ */

    private function get_latest_modified( $post_type ) {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Language-agnostic lookup of the latest modified date on the WP core posts table (bypasses Polylang's per-language filter); the user value is bound via $wpdb->prepare(), and the result is already cached by the surrounding sitemap transient.
        $date = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_modified_gmt FROM $wpdb->posts 
             WHERE post_type = %s AND post_status = 'publish' 
             ORDER BY post_modified_gmt DESC LIMIT 1",
            $post_type
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $date ? gmdate( 'Y-m-d\TH:i:s+00:00', strtotime( $date ) ) : null;
    }

    /* ══════════════════════════════════════════════
     *  XSL STYLESHEET (inline)
     * ══════════════════════════════════════════════ */

    private function get_xsl_url( $type ) {
        // Build URL from plugin root: hack-the-seo/public/xsl/
        $plugin_root_url = plugin_dir_url( dirname( __FILE__ ) );
        if ( $type === 'index' ) {
            return $plugin_root_url . 'public/xsl/sitemap-index.xsl';
        }
        return $plugin_root_url . 'public/xsl/sitemap.xsl';
    }

    /* ══════════════════════════════════════════════
     *  STATS & TRACKING
     * ══════════════════════════════════════════════ */

    private function update_stats( $key, $url_count, $excluded, $extra = array() ) {
        $stats = get_option( self::OPTION_STATS, array() );
        $stats[ $key ] = array_merge( array(
            'urls'      => $url_count,
            'excluded'  => $excluded,
            'generated' => current_time( 'Y-m-d H:i:s' ),
        ), $extra );
        $stats['last_generated'] = current_time( 'Y-m-d H:i:s' );
        update_option( self::OPTION_STATS, $stats, false );
    }

    private function record_serve( $type ) {
        $stats = get_option( self::OPTION_STATS, array() );
        if ( ! isset( $stats['serves'] ) ) $stats['serves'] = array();
        $today = current_time( 'Y-m-d' );
        if ( ! isset( $stats['serves'][ $today ] ) ) $stats['serves'][ $today ] = 0;
        $stats['serves'][ $today ]++;
        // Keep last 30 days
        $stats['serves'] = array_slice( $stats['serves'], -30, 30, true );
        $stats['last_served']     = current_time( 'Y-m-d H:i:s' );
        $stats['last_served_type'] = $type;
        update_option( self::OPTION_STATS, $stats, false );
    }

    /* ══════════════════════════════════════════════
     *  CACHE INVALIDATION
     * ══════════════════════════════════════════════ */

    public function invalidate_cache( $post_id, $post = null ) {
        if ( ! $post ) $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) return;
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) return;

        // Delete all sitemap transients
        $this->invalidate_all_cache();

        /* translators: %d: post ID. */
        htsfree_add_log( sprintf( __( 'Sitemap cache invalidated (post #%d)', 'hack-the-seo' ), $post_id ), 'info', 'sitemap' );
    }

    public function invalidate_all_cache() {
        self::purge_all_sitemap_transients();
    }

    /**
     * v2.10.60.2: Static purge of all sitemap transients.
     * Called from maybe_flush_rules (static context) and invalidate_all_cache (instance context).
     */
    public static function purge_all_sitemap_transients() {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk purge of this plugin's own sitemap transients from the options table; core exposes no API to delete transients by name pattern, the query carries no user input, and caching does not apply to a delete.
        // v1.0.15 : le motif commençait par le joker SQL '_' (non échappé) : MySQL ne
        // pouvait pas utiliser l'index sur option_name et scannait TOUT wp_options à
        // chaque enregistrement de contenu. esc_like() fige le préfixe.
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like( '_transient_' . self::TRANSIENT_PREFIX ) . '%',
            $wpdb->esc_like( '_transient_timeout_' . self::TRANSIENT_PREFIX ) . '%'
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        // v1.1.18 : le cache disque suit la meme purge. Avant, un fichier restait
        // servi jusqu'a une heure apres une publication, et un fichier ecrit pour
        // un nom invente ne disparaissait jamais.
        $dir = function_exists( 'htsfree_cache_dir' ) ? htsfree_cache_dir( 'sitemaps' ) : '';
        if ( '' !== $dir && is_dir( $dir ) ) {
            foreach ( (array) glob( $dir . '*.xml' ) as $file ) {
                wp_delete_file( $file );
            }
        }
    }

    public function on_status_change( $new, $old, $post ) {
        if ( $new !== $old && ( $new === 'publish' || $old === 'publish' ) ) {
            $this->invalidate_all_cache();
        }
    }

    /* ══════════════════════════════════════════════
     *  ROBOTS.TXT
     * ══════════════════════════════════════════════ */

    public function add_to_robots_txt( $output, $public ) {
        if ( '0' === (string) $public ) return $output;
        $settings = self::get_settings();
        if ( ! $settings['enabled'] ) return $output;

        // FR-9 — garde de sécurité : si HTS s'efface, le robots.txt du concurrent
        // ressort tel quel (ni ligne HTS ajoutée, ni ligne concurrente retirée).
        if ( ! self::htsfree_serves_sitemap() ) return $output;

        // Remove competing sitemap lines (Rank Math, Yoast, AIOSEO, etc.)
        if ( ! empty( $settings['disable_competing'] ) ) {
            // Target specific competing sitemap index formats — NOT our /sitemap.xml
            $competing_patterns = array(
                'sitemap_index.xml',       // Rank Math + Yoast index
                'aioseo-sitemap.xml',      // AIOSEO
                'sitemaps.xml',            // SEOPress
                'sitemap-seopress.xml',    // SEOPress alt
                'wp-sitemap.xml',          // WP Core (already disabled but cleanup)
            );
            $lines = explode( "\n", $output );
            $cleaned = array();
            foreach ( $lines as $line ) {
                $skip = false;
                if ( stripos( $line, 'Sitemap:' ) !== false ) {
                    foreach ( $competing_patterns as $pattern ) {
                        if ( stripos( $line, $pattern ) !== false ) {
                            $skip = true;
                            break;
                        }
                    }
                }
                if ( ! $skip ) $cleaned[] = $line;
            }
            $output = implode( "\n", $cleaned );
        }

        // v3.33.1 — Garantir les directives standard si robots.txt est vide.
        // Cas client THELAB (Bridge full-HTML) : robots.txt sortait à 0 octet → 200 corps vide.
        // On ajoute User-agent + Disallow standard de manière idempotente.
        if ( stripos( $output, 'User-agent:' ) === false ) {
            $output = "User-agent: *\nDisallow:\n" . ltrim( $output, "\n" );
        }
        if ( stripos( $output, '/wp-admin/' ) === false ) {
            // Bloc WP standard. On l'append après le premier "User-agent: *" si possible,
            // sinon en fin de fichier — Google tolère les deux.
            $wp_block = "Disallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n";
            $output   = rtrim( $output, "\n" ) . "\n" . $wp_block;
        }

        // Add HTS sitemap line (unique)
        $sitemap_line = 'Sitemap: ' . home_url( '/sitemap.xml' );
        if ( strpos( $output, $sitemap_line ) === false ) {
            $output = rtrim( $output, "\n" ) . "\n" . $sitemap_line . "\n";
        }
        return $output;
    }

    /* ══════════════════════════════════════════════
     *  HTML SITEMAP SHORTCODE [htsfree_sitemap]
     * ══════════════════════════════════════════════ */

    /**
     * Le CSS du plan de site HTML a-t-il déjà été confié au coeur ?
     *
     * @var bool
     */
    private static $html_sitemap_css_done = false;

    /**
     * Feuille du plan de site HTML. Contenu identique à celui qui était
     * renvoyé dans la valeur de retour du shortcode, sans la balise.
     *
     * @return string
     */
    private static function html_sitemap_css() {
        return '
            .htsfree-html-sitemap { max-width: 900px; }
            .hts-sitemap-group { margin-bottom: 24px; }
            .hts-sitemap-group h3 { font-size: 18px; margin-bottom: 8px; border-bottom: 2px solid #e2e8f0; padding-bottom: 4px; }
            .hts-sitemap-group ul { list-style: none; padding: 0; columns: 2; column-gap: 32px; }
            .hts-sitemap-group li { padding: 4px 0; break-inside: avoid; }
            .hts-sitemap-group a { text-decoration: none; color: #2563eb; }
            .hts-sitemap-group a:hover { text-decoration: underline; }
            @media (max-width: 600px) { .hts-sitemap-group ul { columns: 1; } }
        ';
    }

    /**
     * Chemin normal : la page affichée contient-elle le shortcode ?
     *
     * On garde exactement la portée d'avant — le CSS ne sort que là où le plan
     * de site est rendu, jamais sur tout le site — mais on le décide assez tôt
     * pour que le coeur l'imprime dans le <head>.
     *
     * @return void
     */
    public function maybe_enqueue_html_sitemap_css() {
        if ( is_admin() || ! is_singular() ) {
            return;
        }
        $post = get_post();
        if ( ! $post || ! has_shortcode( (string) $post->post_content, 'htsfree_sitemap' ) ) {
            return;
        }
        self::enqueue_html_sitemap_css();
    }

    /**
     * Confie la feuille au coeur, une seule fois par page.
     *
     * Poignée dédiée, et non la poignée « htsfree-inline » partagée : celle-ci est
     * déjà imprimée quand le shortcode s'exécute (il tourne dans le corps de
     * page, après le <head>), et WordPress n'imprime en retard que les poignées
     * qu'il n'a pas encore traitées. Une poignée neuve fonctionne donc dans les
     * deux cas : dans le <head> par le chemin normal, et dans le pied de page
     * via print_late_styles() quand le shortcode est appelé depuis un widget ou
     * un gabarit, hors du contenu de l'article.
     *
     * @return void
     */
    private static function enqueue_html_sitemap_css() {
        if ( self::$html_sitemap_css_done ) {
            return;
        }
        self::$html_sitemap_css_done = true;

        if ( ! wp_style_is( 'htsfree-html-sitemap', 'registered' ) ) {
            wp_register_style( 'htsfree-html-sitemap', false, array(), HTSFREE_VERSION );
        }
        wp_enqueue_style( 'htsfree-html-sitemap' );
        wp_add_inline_style( 'htsfree-html-sitemap', self::html_sitemap_css() );
    }

    public function shortcode_html_sitemap( $atts ) {
        // Secours : le shortcode peut être rendu hors du contenu de l'article
        // (widget, gabarit de thème, do_shortcode). maybe_enqueue_html_sitemap_css()
        // ne l'a alors pas vu passer.
        self::enqueue_html_sitemap_css();

        $atts = shortcode_atts( array(
            'show_dates'  => 'no',
            'max'         => 500,
        ), $atts );

        $settings = self::get_settings();

        $html = '<div class="htsfree-html-sitemap">';

        // Flat list by post type
        foreach ( $settings['post_types'] as $pt ) {
            $pt_obj = get_post_type_object( $pt );
            $label  = $pt_obj ? $pt_obj->labels->name : ucfirst( $pt );
            $posts  = get_posts( array(
                'post_type'      => $pt,
                'post_status'    => 'publish',
                'posts_per_page' => (int) $atts['max'],
                'orderby'        => 'title',
                'order'          => 'ASC',
                'lang'           => '',
            ) );
            if ( empty( $posts ) ) continue;

            $html .= '<div class="hts-sitemap-group">';
            $html .= '<h3>' . esc_html( $label ) . '</h3><ul>';
            foreach ( $posts as $p ) {
                if ( $this->is_excluded( $p->ID, $settings ) ) continue;
                // get_the_modified_date() traverse le filtre du même nom : un autre
                // plugin peut donc en changer la valeur. Le retour d'un shortcode est
                // affiché tel quel par WordPress, il doit être échappé ici.
                $date  = 'yes' === $atts['show_dates'] ? ' <small>(' . esc_html( get_the_modified_date( 'Y-m-d', $p->ID ) ) . ')</small>' : '';
                $html .= '<li><a href="' . esc_url( get_permalink( $p->ID ) ) . '">' . esc_html( $p->post_title ) . '</a>' . $date . '</li>';
            }
            $html .= '</ul></div>';
        }

        $html .= '</div>';

        return $html;
    }

    /* ══════════════════════════════════════════════
     *  AJAX: Get Dashboard Data
     * ══════════════════════════════════════════════ */

    public function ajax_get_data() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden' );

        $settings = self::get_settings();
        $stats    = get_option( self::OPTION_STATS, array() );

        // Build sitemap list with stats
        $sitemaps = array();

        // Post-type sitemaps
        foreach ( $settings['post_types'] as $pt ) {
            $key = 'pt_' . $pt;
            $sitemaps[] = array(
                'name'      => ucfirst( $pt ),
                'url'       => home_url( '/sitemap-' . $pt . '.xml' ),
                'type'      => 'post_type',
                'urls'      => $stats[ $key ]['urls'] ?? '—',
                'excluded'  => $stats[ $key ]['excluded'] ?? 0,
                'generated' => $stats[ $key ]['generated'] ?? null,
            );
        }

        // Image sitemap
        if ( $settings['image_sitemap'] ) {
            $sitemaps[] = array(
 'name' => 'Images',
                'url'       => home_url( '/sitemap-images.xml' ),
                'type'      => 'images',
                'urls'      => $stats['images']['urls'] ?? '—',
                'images'    => $stats['images']['total_images'] ?? 0,
                'no_image'  => $stats['images']['pages_no_image'] ?? 0,
                'generated' => $stats['images']['generated'] ?? null,
            );
        }

        // Warnings
        $warnings = array();
        $last_gen = $stats['last_generated'] ?? null;
        if ( $last_gen && strtotime( $last_gen ) < strtotime( '-7 days' ) ) {
            $warnings[] = array( 'type' => 'warning', 'msg' => __( 'Sitemaps not regenerated in over 7 days. Click "Regenerate" to update.', 'hack-the-seo' ) );
        }
        $no_img = $stats['images']['pages_no_image'] ?? 0;
        if ( $no_img > 5 ) {
            /* translators: %d: number of published pages without an image. */
            $warnings[] = array( 'type' => 'warning', 'msg' => sprintf( __( '%d published pages with no image at all — consider adding some visuals.', 'hack-the-seo' ), $no_img ) );
        }

        // Stale lastmod warning: pages active but not modified in 6+ months
        // v4.0.144 (perf) : compter via found_posts (SQL_CALC_FOUND_ROWS) au lieu de charger TOUS les
        // IDs en mémoire (posts_per_page=-1) juste pour count() — coûteux sur un gros site.
        $stale_q = new WP_Query( array(
            'post_type' => $settings['post_types'], 'post_status' => 'publish',
            'posts_per_page' => 1, 'no_found_rows' => false, 'cache_results' => false, 'fields' => 'ids', 'lang' => '',
            'date_query' => array( array( 'column' => 'post_modified_gmt', 'before' => '6 months ago' ) ),
        ) );
        $stale_6m = (int) $stale_q->found_posts;
        if ( $stale_6m > 10 ) {
            /* translators: %d: number of pages with a lastmod older than 6 months. */
            $warnings[] = array( 'type' => 'info', 'msg' => sprintf( __( '%d pages have a lastmod older than 6 months. Google uses lastmod to prioritize crawling — consider refreshing the content.', 'hack-the-seo' ), $stale_6m ) );
        }

        // HTML sitemap equity warning
        if ( ! empty( $settings['html_sitemap'] ) ) {
 $warnings[] = array( 'type' => 'info', 'msg' => __( 'HTML Sitemap enabled — note that a footer link dilutes each page\'s link equity. Disable it if rarely visited.', 'hack-the-seo' ) );
        }

        // Legacy tags info
        if ( ! empty( $settings['include_legacy_tags'] ) ) {
            $warnings[] = array( 'type' => 'info', 'msg' => __( 'The &lt;changefreq&gt; and &lt;priority&gt; tags are enabled (legacy mode). Google officially ignores them — only &lt;lastmod&gt; is used.', 'hack-the-seo' ) );
        }

        // v1.0.15 — Le sitemap de taxonomie est plafonné à 1000 termes et n'est pas
        // paginé : au-delà, les URLs de termes ne sont jamais soumises. On le dit au
        // lieu de tronquer en silence (la pagination des taxonomies est une décision
        // produit : elle ajouterait de nouvelles URLs de sous-sitemaps).
        if ( ! empty( $settings['taxonomy_sitemap'] ) ) {
            $capped = array();
            $tax_objects = get_taxonomies( array( 'public' => true, 'show_ui' => true ), 'objects' );
            unset( $tax_objects['post_format'] );
            foreach ( $tax_objects as $tax_slug => $tax_obj ) {
                $term_total = wp_count_terms( array( 'taxonomy' => $tax_slug, 'hide_empty' => true ) );
                if ( ! is_wp_error( $term_total ) && (int) $term_total > 1000 ) {
                    $capped[] = ( $tax_obj && $tax_obj->label ? $tax_obj->label : $tax_slug ) . ' (' . (int) $term_total . ')';
                }
            }
            if ( ! empty( $capped ) ) {
                /* translators: %s: comma-separated list of taxonomy labels with their term count. */
                $warnings[] = array( 'type' => 'warning', 'msg' => sprintf( __( 'Taxonomy sitemap capped at 1000 terms per taxonomy: %s. The extra terms are not listed. Reduce the number of terms, or set the surplus to noindex.', 'hack-the-seo' ), esc_html( implode( ', ', $capped ) ) ) );
            }
        }

        // FR-9 / D10 — Recouvrement sitemap : message clair, jamais de doublon.
        $competitors = self::detect_competing_plugins();
        if ( ! empty( $competitors ) ) {
            $names = array_map( function( $c ) { return $c['name']; }, $competitors );
            $names_str = implode( ', ', $names );
            if ( ! self::htsfree_serves_sitemap() ) {
                /* translators: %s: name(s) of the competing SEO plugin(s), wrapped in <strong>. */
 $warnings[] = array( 'type' => 'info', 'msg' => sprintf( __( 'Sitemap managed by <strong>%s</strong>. Hack The SEO stands aside: your current sitemap is served as-is, with no duplicate. To hand the sitemap over to Hack The SEO, use the "Overrides" screen in the SEO Settings.', 'hack-the-seo' ), $names_str ) );
            } elseif ( ! empty( $settings['disable_competing'] ) ) {
                /* translators: %s: name(s) of the competing SEO plugin(s), wrapped in <strong>. */
 $warnings[] = array( 'type' => 'info', 'msg' => sprintf( __( 'Sitemap handed over to Hack The SEO. The sitemaps from <strong>%s</strong> are disabled and redirected to /sitemap.xml, at your request.', 'hack-the-seo' ), $names_str ) );
            } else {
                /* translators: %s: name(s) of the competing SEO plugin(s). Appears twice. */
 $warnings[] = array( 'type' => 'warning', 'msg' => sprintf( __( 'Sitemap handed over to Hack The SEO, but <strong>%1$s</strong> is still serving its own: risk of duplicates in Google. Disable the sitemap from %1$s, or enable "Disable competing sitemaps".', 'hack-the-seo' ), $names_str ) );
            }
        }

        // Total URLs
        $total_urls = 0;
        foreach ( $stats as $k => $v ) {
            if ( is_array( $v ) && isset( $v['urls'] ) && is_numeric( $v['urls'] ) ) {
                $total_urls += $v['urls'];
            }
        }

        // v2.10.60: Detected CPT + taxonomies for UI
        $detected_pts = self::detect_public_post_types();
        $detected_taxs = self::detect_public_taxonomies();
        $missing_pts = array_diff( $detected_pts, $settings['post_types'] );
        if ( ! empty( $missing_pts ) ) {
            $cpt_link = '<a href="#" onclick="document.getElementById(\'hts-sm-cpt-section\').scrollIntoView({behavior:\'smooth\'});return false;">' . __( 'View and enable', 'hack-the-seo' ) . '</a>';
            /* translators: 1: number of content types, 2: comma-separated list of post type slugs (wrapped in <strong>), 3: "View and enable" link HTML. */
            $warnings[] = array( 'type' => 'warning', 'msg' => sprintf( __( '%1$d detected content type(s) not included in the sitemap: <strong>%2$s</strong>. %3$s', 'hack-the-seo' ), count( $missing_pts ), implode( ', ', $missing_pts ), $cpt_link ) );
        }

        // Build CPT info with counts
        $cpt_info = array();
        foreach ( $detected_pts as $pt_slug ) {
            $pt_obj = get_post_type_object( $pt_slug );
            $count = (int) wp_count_posts( $pt_slug )->publish;
            $cpt_info[] = array(
                'slug'    => $pt_slug,
                'label'   => $pt_obj ? $pt_obj->labels->name : ucfirst( $pt_slug ),
                'count'   => $count,
                'active'  => in_array( $pt_slug, $settings['post_types'], true ),
                'is_new'  => in_array( $pt_slug, $missing_pts, true ),
            );
        }

        wp_send_json_success( array(
            'settings'              => $settings,
            'stats'                 => $stats,
            'sitemaps'              => $sitemaps,
            'warnings'              => $warnings,
            'total_urls'            => $total_urls,
            'total_sitemaps'        => count( $sitemaps ),
            'index_url'             => home_url( '/sitemap.xml' ),
            'detected_post_types'   => $cpt_info,
            'detected_taxonomies'   => $detected_taxs,
        ) );
    }

    /* ══════════════════════════════════════════════
     *  AJAX: Save Settings
     * ══════════════════════════════════════════════ */

    public function ajax_save_settings() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden' );

        $new = array(
            'enabled'                 => ! empty( $_POST['enabled'] ),
            'disable_wp_sitemaps'     => ! empty( $_POST['disable_wp_sitemaps'] ),
            'image_sitemap'           => ! empty( $_POST['image_sitemap'] ),
            'taxonomy_sitemap'        => ! empty( $_POST['taxonomy_sitemap'] ),
            'html_sitemap'            => ! empty( $_POST['html_sitemap'] ),
            'exclude_noindex'         => ! empty( $_POST['exclude_noindex'] ),
            'exclude_canonical_other' => ! empty( $_POST['exclude_canonical_other'] ),
            'exclude_redirected'      => ! empty( $_POST['exclude_redirected'] ),
            'disable_competing'       => ! empty( $_POST['disable_competing'] ),
            'include_legacy_tags'     => ! empty( $_POST['include_legacy_tags'] ),
            'gzip_enabled'            => ! empty( $_POST['gzip_enabled'] ),
            'changefreq_page'         => sanitize_text_field( wp_unslash( $_POST['changefreq_page'] ?? 'monthly' ) ),
            'priority_page'           => sanitize_text_field( wp_unslash( $_POST['priority_page'] ?? '0.5' ) ),
            'max_urls_per_sitemap'    => max( 100, min( 50000, intval( $_POST['max_urls_per_sitemap'] ?? 1000 ) ) ),
        );

        // Post types — sanitize
        $raw_pts = isset( $_POST['post_types'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['post_types'] ) ) : array( 'post', 'page' );
        $new['post_types'] = array_map( 'sanitize_key', $raw_pts );

        update_option( self::OPTION_SETTINGS, $new );

        // Flush rewrite rules immediately
        flush_rewrite_rules( false );

        // Invalidate cache
        $this->invalidate_all_cache();

        htsfree_add_log( __( 'Sitemap settings saved', 'hack-the-seo' ), 'success', 'sitemap' );
        wp_send_json_success( array( 'saved' => true ) );
    }

    /* ══════════════════════════════════════════════
     *  AJAX: Regenerate All Sitemaps
     * ══════════════════════════════════════════════ */

    public function ajax_regenerate() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Forbidden' );

        // Clear all caches
        $this->invalidate_all_cache();

        $settings = self::get_settings();
        $generated = array();

        // Generate index
        $xml = $this->generate_index();
        if ( $xml ) {
            set_transient( self::TRANSIENT_PREFIX . 'index', $xml, self::CACHE_TTL );
            $generated[] = 'index';
        }

        // Generate post-type sitemaps
        foreach ( $settings['post_types'] as $pt ) {
            $xml = $this->generate_posttype_sitemap( $pt );
            if ( $xml ) {
                set_transient( self::TRANSIENT_PREFIX . $pt, $xml, self::CACHE_TTL );
                $generated[] = $pt;
            }
        }

        // Generate image sitemap
        if ( $settings['image_sitemap'] ) {
            $xml = $this->generate_image_sitemap();
            if ( $xml ) {
                set_transient( self::TRANSIENT_PREFIX . 'images', $xml, self::CACHE_TTL );
                $generated[] = 'images';
            }
        }

        // Generate news sitemap
        if ( ! empty( $settings['news_sitemap'] ) ) {
            $xml = $this->generate_news_sitemap();
            if ( $xml ) {
                set_transient( self::TRANSIENT_PREFIX . 'news', $xml, self::CACHE_TTL );
                $generated[] = 'news';
            }
        }

        // Generate video sitemap
        if ( ! empty( $settings['video_sitemap'] ) ) {
            $xml = $this->generate_video_sitemap();
            if ( $xml ) {
                set_transient( self::TRANSIENT_PREFIX . 'video', $xml, self::CACHE_TTL );
                $generated[] = 'video';
            }
        }

        // Flush rewrite rules
        flush_rewrite_rules( false );

        /* translators: %d: number of sitemaps. */
        htsfree_add_log( sprintf( __( 'Full regeneration: %d sitemaps', 'hack-the-seo' ), count( $generated ) ), 'success', 'sitemap' );
        wp_send_json_success( array( 'regenerated' => $generated, 'count' => count( $generated ) ) );
    }

    /* ══════════════════════════════════════════════
     *  STATIC HELPERS (for orchestrator / dashboard)
     * ══════════════════════════════════════════════ */

    /**
     * Get total URL count across all sitemaps.
     */
    public static function get_total_urls() {
        $stats = get_option( self::OPTION_STATS, array() );
        $total = 0;
        foreach ( $stats as $k => $v ) {
            if ( is_array( $v ) && isset( $v['urls'] ) && is_numeric( $v['urls'] ) ) {
                $total += (int) $v['urls'];
            }
        }
        return $total;
    }

    /**
     * Get last generation time.
     */
    public static function get_last_generated() {
        $stats = get_option( self::OPTION_STATS, array() );
        return $stats['last_generated'] ?? null;
    }

    /**
     * Check if sitemaps are stale (> 7 days).
     */
    public static function is_stale() {
        $last = self::get_last_generated();
        if ( ! $last ) return true;
        return strtotime( $last ) < strtotime( '-7 days' );
    }

    /**
     * Get warning count (for nav badge).
     */
    public static function get_warning_count() {
        $count = 0;
        if ( self::is_stale() ) $count++;
        $stats = get_option( self::OPTION_STATS, array() );
        $no_img = $stats['images']['pages_no_image'] ?? 0;
        if ( $no_img > 5 ) $count++;
        return $count;
    }

    /**
     * v3.4.7: Force registration of all post types before sitemap generation.
     * External CPTs (MEC events, Tribe Events, AJDE) register at init priority 10+.
     * Depuis v1.0.9 maybe_serve_sitemap_early tourne a init:20 (apres l'enregistrement
     * des taxonomies, cf. BUG 12) ; ce warm reste utile aux autres appelants de
     * get_safe_permalink() (cron, AJAX) qui peuvent survenir avant init:10.
     */
    private static function warm_post_type_registry() {
        static $warmed = false;
        if ( $warmed ) return;
        $warmed = true;
        get_post_types( array( '_builtin' => false ), 'objects' );
        // Bootstrap WooCommerce permalink structure if available
        if ( function_exists( 'wc_get_permalink_structure' ) ) {
            wc_get_permalink_structure();
        }
    }

    /**
     * v3.4.7: Safe permalink resolver — detects ugly ?p=ID URLs and rebuilds clean ones.
     * Handles: post, page, product (WC), and any registered CPT.
     *
     * @param int $post_id Post ID.
     * @return string Clean URL or ugly fallback (never empty for valid published posts).
     */
    public static function get_safe_permalink( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) return '';

        self::warm_post_type_registry();

        $url = get_permalink( $post_id );
        if ( ! $url ) return '';

        // Detect ugly URLs: ?p=ID, ?page_id=ID, &p=ID
        if ( ! preg_match( '#[\?&](p|page_id)=\d+#', $url ) ) {
            return $url; // Already clean
        }

        // v1.1.18 (report du payant 4.1.260, SRC-03) : en permaliens « simples », l'URL
        // brute EST l'URL canonique, la seule que le site sert. La reconstruction
        // ci-dessous publiait /mon-article/, une adresse en 404.
        if ( '' === (string) get_option( 'permalink_structure' ) ) {
            return $url;
        }

        // Rebuild from post_name
        $post = get_post( $post_id );
        if ( ! $post || empty( $post->post_name ) ) {
            /* translators: %d: post ID. */
            self::log( sprintf( __( 'Sitemap: post #%d has no slug, keeping the raw URL', 'hack-the-seo' ), $post_id ), 'warning' );
            return $url; // Fallback: ugly URL is better than empty
        }

        $slug = $post->post_name;
        $type = $post->post_type;

        // Product (WooCommerce)
        if ( $type === 'product' && function_exists( 'wc_get_permalink_structure' ) ) {
            $struct = wc_get_permalink_structure();
            $base = trim( $struct['product_base'] ?? 'product', '/' );
            $base = preg_replace( '/%[^%]+%/', '', $base );
            $base = trim( $base, '/' );
            if ( empty( $base ) ) $base = 'product';
            $rebuilt = home_url( '/' . $base . '/' . $slug . '/' );
        }
        // Page
        elseif ( $type === 'page' ) {
            // v1.1.18 (report du payant 4.1.260, SRC-03) : une page FILLE perdait son
            // parent. get_page_uri() rend le chemin complet (« parent/enfant »).
            $uri     = get_page_uri( $post_id );
            $rebuilt = home_url( '/' . ( $uri ? $uri : $slug ) . '/' );
        }
        // Post
        elseif ( $type === 'post' ) {
            $rebuilt = home_url( '/' . $slug . '/' );
        }
        // Generic CPT
        else {
            $pt_obj = get_post_type_object( $type );
            // v1.1.18 (report du payant 4.1.260, SRC-03) : un type non enregistre ou sans
            // reecriture (rewrite => false) n'a aucune adresse jolie : le site ne sert que
            // ?p=ID. On ne fabrique plus /{type}/{slug}/, qui n'existe pas.
            if ( ! $pt_obj || ! is_array( $pt_obj->rewrite ) ) {
                return $url;
            }
            $pt_slug = $type;
            if ( ! empty( $pt_obj->rewrite['slug'] ) ) {
                $pt_slug = $pt_obj->rewrite['slug'];
            }
            $rebuilt = home_url( '/' . $pt_slug . '/' . $slug . '/' );
        }

        /* translators: 1: post ID, 2: content type, 3: old URL, 4: rebuilt URL. */
        self::log( sprintf( __( 'Sitemap: rebuilt permalink #%1$d (%2$s): %3$s → %4$s', 'hack-the-seo' ), $post_id, $type, $url, $rebuilt ), 'info' );
        return $rebuilt;
    }

    /**
     * v3.25.1 — Admin notice for missing CPT.
     */
    public static function maybe_show_missing_cpt_notice() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        // GUIDELINE 11 : plus d'exception pour le tableau de bord de WordPress, et
        // un test d'ecran serre (« hts » tout court laissait passer trop de choses).
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen ) return;
        $sid = (string) $screen->id;
        if ( false === strpos( $sid, 'hack-the-seo' ) && false === strpos( $sid, '_page_htsfree-' ) ) return;

        $missing = self::get_missing_public_post_types();
        if ( empty( $missing ) ) return;

        $labels = array();
        foreach ( $missing as $slug ) {
            $obj = get_post_type_object( $slug );
            $count = wp_count_posts( $slug );
            $published = isset( $count->publish ) ? (int) $count->publish : 0;
            /* Le balisage est assemble ICI, une fois pour toutes : la version
             * precedente construisait ce <strong> puis repassait toute la
             * chaine dans esc_html() a l'affichage. L'utilisateur lisait
             * « &lt;strong&gt; » en clair. */
            $labels[] = sprintf(
                '<strong>%s</strong> (%s, %s)',
                esc_html( $obj && $obj->labels->name ? $obj->labels->name : $slug ),
                esc_html( $slug ),
                esc_html( sprintf( /* translators: %d: number of published entries. */ _n( '%d published', '%d published', $published, 'hack-the-seo' ), $published ) )
            );
        }

        $nonce = wp_create_nonce( 'htsfree_admin_nonce' );
        echo '<div class="notice notice-warning is-dismissible" style="border-left-color:#f59e0b">';
        echo '<p><strong>Hack The SEO</strong>: ' . esc_html__( 'these content types are not in your sitemap yet.', 'hack-the-seo' ) . '</p>';
        echo '<p>' . wp_kses( implode( ' &middot; ', $labels ), array( 'strong' => array() ) ) . '</p>';
        echo '<p>';
        foreach ( $missing as $slug ) {
            printf(
                '<button class="button button-primary hts-include-cpt-btn" data-slug="%s" style="margin-right:8px">%s</button>',
                esc_attr( $slug ),
                esc_html( sprintf( /* translators: %s: post type slug. */ __( 'Include %s', 'hack-the-seo' ), $slug ) )
            );
        }
        echo '<button class="button hts-exclude-all-cpt-btn">' . esc_html__( 'Stop suggesting this', 'hack-the-seo' ) . '</button>';
        echo '</p>';
        echo '</div>';

        // Le script n'est plus écrit en balise : il est remis au coeur. Poignée
        // dédiée déclarée dépendante de « jquery », parce que ce code appelle
        // jQuery() : la balise part dans le pied de page, donc après jQuery,
        // mais la dépendance doit être dite, pas supposée.
        $js  = 'jQuery(function($){';
        $js .= '$(".hts-include-cpt-btn").on("click",function(e){e.preventDefault();var b=$(this),s=b.data("slug");b.prop("disabled",true).text(' . wp_json_encode( __( 'Including…', 'hack-the-seo' ) ) . ');';
        $js .= '$.post(ajaxurl,{action:"htsfree_include_missing_cpt",slug:s,nonce:"' . esc_js( $nonce ) . '"},function(r){';
        $js .= 'if(r.success){b.text(' . wp_json_encode( __( 'Included', 'hack-the-seo' ) ) . ');setTimeout(function(){location.reload()},800)}else{b.prop("disabled",false).text(' . wp_json_encode( __( 'Error', 'hack-the-seo' ) ) . ')}});});';
        $js .= '$(".hts-exclude-all-cpt-btn").on("click",function(e){e.preventDefault();';
        $js .= '$.post(ajaxurl,{action:"htsfree_exclude_missing_cpt",all:1,nonce:"' . esc_js( $nonce ) . '"},function(){location.reload()})});';
        $js .= '});';

        if ( ! wp_script_is( 'htsfree-sitemap-cpt-notice', 'registered' ) ) {
            wp_register_script( 'htsfree-sitemap-cpt-notice', false, array( 'jquery' ), HTSFREE_VERSION, true );
        }
        wp_enqueue_script( 'htsfree-sitemap-cpt-notice' );
        wp_add_inline_script( 'htsfree-sitemap-cpt-notice', $js );
    }

    public static function ajax_include_missing_cpt() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );
        $slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
        if ( empty( $slug ) ) wp_send_json_error( 'No slug' );
        $ok = self::add_post_type_to_indexed( $slug );
        wp_send_json_success( array( 'included' => $ok, 'slug' => $slug ) );
    }

    public static function ajax_exclude_missing_cpt() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );
        $missing = self::get_missing_public_post_types();
        foreach ( $missing as $slug ) { self::exclude_post_type( $slug ); }
        wp_send_json_success();
    }
}

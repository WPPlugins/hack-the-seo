<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Health Check — Diagnostic local, circuit breaker & réparations connues.
 *
 * Extraction FR-27 (plugin gratuit). Ne restent que les tests des composants
 * réellement embarqués dans le free :
 *   - Infrastructure : extracteur de contenu, cache, compte connecté (opt-in)
 *   - SEO technique  : sitemap, schema, metas, redirections, robots, canonical,
 *                      empreintes HTML (doublons / plugin concurrent)
 *   - Intelligence   : score meta, score on-page, cannibalisation
 *
 * Écarts assumés vs la version complète :
 *   - Aucun cron : le diagnostic est lancé à la demande depuis l'écran Santé.
 *     `hts_health_cron` ne figure pas dans hts_free_cron_hooks() (FR-1bis :
 *     tout cron du payant absent de la liste n'est pas enregistré par le free).
 *   - Aucun test IA / embeddings / moteur de décision / cocon : ces modules ne
 *     sont pas embarqués.
 *   - Aucun envoi de rapport au support (dépendait du tier d'abonnement).
 *   - Aucun e-mail d'alerte (1.1.22) : sans tache planifiee, l'alerte ne partait
 *     que pendant un diagnostic lance a la main. Le probleme reste visible a
 *     l'ecran Sante et dans le journal.
 *
 * Le seul réseau sortant est un loopback vers le site lui-même (sitemap, schema,
 * empreintes HTML), avec vérification SSL déléguée au filtre WordPress (FR-66).
 *
 * @package HackTheSEO
 * @since   1.0.0
 */

class HTSFree_Health_Check {

    /* ══════════════════════════════════════════════════
     *  CONSTANTS
     * ══════════════════════════════════════════════════ */

    const OPTION_RESULTS    = 'htsfree_health_results';
    const OPTION_HISTORY    = 'htsfree_health_history';
    const OPTION_BREAKER    = 'htsfree_circuit_breaker';
    const OPTION_CONFIG     = 'htsfree_health_config';
    const MAX_HISTORY       = 30;
    const BREAKER_THRESHOLD = 3; // échecs consécutifs avant auto-désactivation

    /* ══════════════════════════════════════════════════
     *  INIT
     * ══════════════════════════════════════════════════ */

    public function init() {
        // AJAX endpoints (écran Santé).
        add_action( 'wp_ajax_htsfree_health_run_all',       array( $this, 'ajax_run_all' ) );
        add_action( 'wp_ajax_htsfree_health_run_single',    array( $this, 'ajax_run_single' ) );
        add_action( 'wp_ajax_htsfree_health_get_status',    array( $this, 'ajax_get_status' ) );
        add_action( 'wp_ajax_htsfree_health_repair',        array( $this, 'ajax_repair' ) );
        add_action( 'wp_ajax_htsfree_health_reset_breaker', array( $this, 'ajax_reset_breaker' ) );

        // Initialise le circuit breaker si absent.
        if ( get_option( self::OPTION_BREAKER ) === false ) {
            update_option( self::OPTION_BREAKER, array(), false );
        }
    }

    /* ══════════════════════════════════════════════════
     *  TEST REGISTRY
     * ══════════════════════════════════════════════════ */

    /**
     * @return array [ key => [ name, group, module, has_repair, description ] ]
     */
    public static function get_tests() {
        return array(

            // ── Infrastructure ──
            'content_extractor' => array(
                'name'        => __( 'Content extractor', 'hack-the-seo' ),
                'group'       => 'infrastructure',
                'module'      => 'HTSFree_Content_Extractor',
                'has_repair'  => true,
                'description' => __( 'Checks that post content is correctly extracted (Gutenberg, Elementor, Divi...)', 'hack-the-seo' ),
            ),
            'cache_system' => array(
                'name'        => __( 'Cache system', 'hack-the-seo' ),
                'group'       => 'infrastructure',
                'module'      => 'HTSFree_Content_Extractor',
                'has_repair'  => true,
                'description' => __( 'Checks that the WordPress cache (transients) works correctly', 'hack-the-seo' ),
            ),
            // ── SEO Technique ──
            'sitemap_xml' => array(
                'name'        => __( 'XML sitemap', 'hack-the-seo' ),
                'group'       => 'seo_technique',
                'module'      => 'HTSFree_Sitemap',
                'has_repair'  => true,
                'description' => __( 'Checks that the sitemap is reachable and contains valid XML', 'hack-the-seo' ),
            ),
            'schema_jsonld' => array(
                'name'        => __( 'JSON-LD schema', 'hack-the-seo' ),
                'group'       => 'seo_technique',
                'module'      => 'HTSFree_Schema_Markup',
                'has_repair'  => false,
                'description' => __( 'Checks that structured data is present on posts', 'hack-the-seo' ),
            ),
            'meta_tags' => array(
                'name'        => __( 'Meta tags (title & description)', 'hack-the-seo' ),
                'group'       => 'seo_technique',
                'module'      => 'HTSFree_Meta_Tags',
                'has_repair'  => false,
                'description' => __( 'Checks meta title and description coverage', 'hack-the-seo' ),
            ),
            'redirects' => array(
                'name'        => __( 'Redirects', 'hack-the-seo' ),
                'group'       => 'seo_technique',
                'module'      => 'HTSFree_Redirects',
                'has_repair'  => false,
                'description' => __( 'Checks that there are no redirect loops', 'hack-the-seo' ),
            ),
            'robots_meta' => array(
                'name'        => __( 'Robots meta (indexing)', 'hack-the-seo' ),
                'group'       => 'seo_technique',
                'module'      => 'HTSFree_Robots',
                'has_repair'  => false,
                'description' => __( 'Checks that too many pages are not set to noindex', 'hack-the-seo' ),
            ),
            'canonical' => array(
                'name'        => __( 'Canonical URLs', 'hack-the-seo' ),
                'group'       => 'seo_technique',
                'module'      => 'HTSFree_Canonical',
                'has_repair'  => false,
                'description' => __( 'Checks that canonical URLs are valid', 'hack-the-seo' ),
            ),
            'html_fingerprints' => array(
                'name'        => __( 'HTML fingerprints (duplicates)', 'hack-the-seo' ),
                'group'       => 'seo_technique',
                'module'      => null,
                'has_repair'  => false,
                'description' => __( 'Checks that there are no duplicate tags (title, canonical, OG...)', 'hack-the-seo' ),
            ),

            // ── Intelligence SEO ──
            'meta_score' => array(
                'name'        => __( 'Meta score', 'hack-the-seo' ),
                'group'       => 'intelligence',
                'module'      => 'HTSFree_Meta_Score',
                'has_repair'  => true,
                'description' => __( 'Checks that meta scoring works and returns consistent results', 'hack-the-seo' ),
            ),
            'onpage_score' => array(
                'name'        => __( 'On-page score', 'hack-the-seo' ),
                'group'       => 'intelligence',
                'module'      => 'HTSFree_On_Page_Score',
                'has_repair'  => true,
                'description' => __( 'Checks that content scoring works correctly', 'hack-the-seo' ),
            ),
            'cannibalization' => array(
                'name'        => __( 'Cannibalization', 'hack-the-seo' ),
                'group'       => 'intelligence',
                'module'      => 'HTSFree_Cannibalization',
                'has_repair'  => false,
                'description' => __( 'Checks that cannibalization detection works: keywords and titles', 'hack-the-seo' ),
            ),
        );
    }

    /**
     * Group labels for display (français, non-expert).
     */
    public static function get_group_labels() {
        return array(
            'infrastructure'  => __( 'Infrastructure', 'hack-the-seo' ),
            'seo_technique'   => __( 'Technical SEO', 'hack-the-seo' ),
            'intelligence'    => __( 'SEO Intelligence', 'hack-the-seo' ),
        );
    }

    /* ══════════════════════════════════════════════════
     *  INDIVIDUAL TESTS
     * ══════════════════════════════════════════════════ */

    /**
     * Run a single test.
     * @return array { status: ok|warn|fail, message: string, duration_ms: int, details: array }
     */
    public function run_test( $key ) {
        $start  = microtime( true );
        $method = 'test_' . $key;

        if ( ! method_exists( $this, $method ) ) {
            /* translators: %s: internal test key. */
            return $this->result( 'fail', sprintf( __( 'Undefined test: %s', 'hack-the-seo' ), $key ), $start );
        }

        try {
            $result = $this->$method();
        } catch ( \Throwable $e ) {
            /* translators: %s: PHP error message. */
            return $this->result( 'fail', sprintf( __( 'Unexpected error: %s', 'hack-the-seo' ), $e->getMessage() ), $start );
        }

        $result['duration_ms'] = round( ( microtime( true ) - $start ) * 1000 );
        return $result;
    }

    // ── CONTENT EXTRACTOR ──

    private function test_content_extractor() {
        if ( ! class_exists( 'HTSFree_Content_Extractor' ) ) {
            return $this->result( 'fail', __( 'The content extraction module is not loaded.', 'hack-the-seo' ) );
        }

        $posts = get_posts( array(
            'post_type'   => 'post',
            'post_status' => 'publish',
            'numberposts' => 3,
            'orderby'     => 'rand',
        ) );

        if ( empty( $posts ) ) {
            return $this->result( 'warn', __( 'No published post to test.', 'hack-the-seo' ) );
        }

        $issues = array();
        foreach ( $posts as $p ) {
            $diag = HTSFree_Content_Extractor::diagnose( $p->ID );
            if ( ( $diag['word_count'] ?? 0 ) === 0 ) {
                /* translators: 1: post ID, 2: post title excerpt, 3: detected page builder. */
                $issues[] = sprintf( __( '#%1$d (%2$s...): 0 words extracted, builder: %3$s', 'hack-the-seo' ), $p->ID, mb_substr( $p->post_title, 0, 40 ), ( $diag['builder'] ?? '?' ) );
            }
        }

        if ( ! empty( $issues ) ) {
            /* translators: %d: number of posts with empty content. */
            return $this->result( 'warn', sprintf( __( '%d post(s) with empty content.', 'hack-the-seo' ), count( $issues ) ), 0, $issues );
        }

        /* translators: %d: number of posts tested. */
        return $this->result( 'ok', sprintf( __( '%d posts tested, extraction OK.', 'hack-the-seo' ), count( $posts ) ) );
    }

    // ── CACHE SYSTEM ──

    private function test_cache_system() {
        $test_key = 'htsfree_cx_health_test_' . time();
        $test_val = array( 'content' => 'health_check_test', 'ts' => time() );

        set_transient( $test_key, $test_val, 60 );
        $read = get_transient( $test_key );
        delete_transient( $test_key );

        if ( $read === false ) {
            return $this->result( 'fail', __( 'The WordPress cache is not working (unable to write/read a transient).', 'hack-the-seo' ) );
        }
        if ( $read !== $test_val ) {
            return $this->result( 'fail', __( 'The WordPress cache is corrupted (data read differs from data written).', 'hack-the-seo' ) );
        }

        // Count existing HTS caches
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core WP options table read for a one-off admin health probe using a literal LIKE on this plugin's own transient keys (no user input); the count must reflect live DB state, so row caching is not applicable here.
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '_transient_htsfree_cx_%'"
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        /* translators: %d: number of cached extractions. */
        return $this->result( 'ok', sprintf( __( 'Cache working. %d extraction(s) cached.', 'hack-the-seo' ), $count ) );
    }

    // ── SITEMAP XML ──

    private function test_sitemap_xml() {
        if ( ! class_exists( 'HTSFree_Sitemap' ) ) {
            return $this->result( 'warn', __( 'Sitemap module not loaded.', 'hack-the-seo' ) );
        }

        if ( get_option( 'htsfree_module_sitemap', '1' ) !== '1' ) {
            return $this->result( 'warn', __( 'Sitemap module disabled by the user.', 'hack-the-seo' ) );
        }

        $sitemap_url = home_url( '/sitemap.xml' );
        // Loopback vers le site lui-même. FR-66 : la vérification SSL est déléguée
        // au filtre WordPress standard (jamais désactivée en dur).
        $response = wp_remote_get( $sitemap_url, array(
            'timeout'   => 10,
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre du COEUR de WordPress (wp-includes/class-wp-http.php) : on l'applique pour ne pas exiger un certificat valide sur une boucle locale.
        ) );

        if ( is_wp_error( $response ) ) {
            /* translators: %s: transport error message. */
            return $this->result( 'fail', sprintf( __( 'Sitemap unreachable: %s. Your host may be blocking internal requests.', 'hack-the-seo' ), $response->get_error_message() ) );
        }

        $code = wp_remote_retrieve_response_code( $response );
        // v1.1.24 : site hidden from search engines (Settings > Reading): the sitemap is intentionally not served.
        if ( $code !== 200 && '0' === (string) get_option( 'blog_public', '1' ) ) {
            /* translators: %d: HTTP status code returned by the sitemap. */
            return $this->result( 'warn', sprintf( __( 'Site hidden from search engines (Settings > Reading): the sitemap is intentionally not served (HTTP %d). It will be once "Discourage search engines from indexing this site" is unchecked.', 'hack-the-seo' ), $code ) );
        }
        if ( $code !== 200 ) {
            /* translators: %d: HTTP status code returned by the sitemap. */
            return $this->result( 'fail', sprintf( __( 'The sitemap returns an HTTP %d error instead of 200.', 'hack-the-seo' ), $code ) );
        }

        $body = wp_remote_retrieve_body( $response );

        // v1.1.24 : the PHP XML extension is not always installed: no fatal error on the health screen.
        if ( ! function_exists( 'simplexml_load_string' ) || ! function_exists( 'libxml_use_internal_errors' ) ) {
            return $this->result( 'warn', __( 'PHP XML extension missing on this server: the sitemap validity cannot be checked.', 'hack-the-seo' ) );
        }

        // XML validity
        libxml_use_internal_errors( true );
        $xml    = simplexml_load_string( $body );
        $errors = libxml_get_errors();
        libxml_clear_errors();

        if ( $xml === false || ! empty( $errors ) ) {
            $err_msgs = array();
            foreach ( array_slice( $errors, 0, 3 ) as $e ) {
                /* translators: 1: line number, 2: XML parser message. */
                $err_msgs[] = sprintf( __( 'Line %1$d: %2$s', 'hack-the-seo' ), $e->line, trim( $e->message ) );
            }
            return $this->result( 'fail', __( 'The sitemap XML is invalid.', 'hack-the-seo' ), 0, $err_msgs );
        }

        // Count URLs
        $ns    = $xml->getNamespaces( true );
        $count = count( $xml->children( $ns[''] ?? '' ) );

        // Un INDEX de sitemaps affichait « 6 entrées » (les sous-sitemaps) comme si
        // c'était le nombre d'URLs : libellé honnête, sans aller chercher chaque
        // sous-sitemap (coûteux sur mutualisé).
        if ( 'sitemapindex' === $xml->getName() ) {
            /* translators: %d: number of sub-sitemaps in the index. */
            return $this->result( 'ok', sprintf( __( 'Valid sitemap: index of %d sub-sitemap(s). The total number of URLs is inside each sub-sitemap.', 'hack-the-seo' ), $count ) );
        }

        /* translators: %d: number of URL entries in the sitemap. */
        return $this->result( 'ok', sprintf( __( 'Valid sitemap, %d entry(ies).', 'hack-the-seo' ), $count ) );
    }

    // ── SCHEMA JSON-LD ──

    private function test_schema_jsonld() {
        if ( ! class_exists( 'HTSFree_Schema_Markup' ) ) {
            return $this->result( 'warn', __( 'Schema module not loaded.', 'hack-the-seo' ) );
        }

        if ( get_option( 'htsfree_module_schema', '1' ) === '0' ) {
            return $this->result( 'warn', __( 'Schema module disabled by the user.', 'hack-the-seo' ) );
        }

        // v1.1.18 : quand l'ecran Recouvrements laisse les donnees structurees a un autre
        // plugin SEO (le reglage par defaut a cote de Yoast), ce plugin n'emet rien : le
        // marqueur absent n'est pas un echec.
        if ( class_exists( 'HTSFree_Meta_Tags' ) && method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' ) && ! HTSFree_Meta_Tags::htsfree_owns( 'schema' ) ) {
            return $this->result( 'ok', __( 'Another SEO plugin active', 'hack-the-seo' ) );
        }

        $posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 2, 'orderby' => 'rand' ) );
        if ( empty( $posts ) ) {
            return $this->result( 'warn', __( 'No published post to test.', 'hack-the-seo' ) );
        }

        // Distinguer erreur transport (loopback bloqué) vs vraie erreur schema.
        // Anciennement : toute is_wp_error() comptait comme 'fail' → 3 cycles sur un
        // hébergeur qui bloque les requêtes internes déclenchaient le breaker et une
        // alerte anxiogène alors que le schema était bien émis côté visiteur.
        $issues          = array();
        $transport_fails = 0;
        foreach ( $posts as $p ) {
            $url      = get_permalink( $p->ID );
            $response = wp_remote_get( $url, array(
                'timeout'   => 10,
                'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FR-66, boucle locale. Filtre du COEUR de WordPress (wp-includes/class-wp-http.php) : on l'applique pour ne pas exiger un certificat valide sur une boucle locale.
            ) );

            if ( is_wp_error( $response ) ) {
                $transport_fails++;
                continue;
            }

            $code = wp_remote_retrieve_response_code( $response );
            if ( $code < 200 || $code >= 400 ) {
                // 4xx/5xx du loopback = même catégorie « transport », pas une vraie erreur schema
                $transport_fails++;
                continue;
            }

            $body = wp_remote_retrieve_body( $response );

            // v1.1.24 : JSON-LD blocks with or without quotes around the type (HTML minifiers remove them).
            $nb_blocs = preg_match_all( '/<script\s+type=["\']?application\/ld\+json["\']?\s*>(.*?)<\/script>/si', $body, $m );

            // Check for HTS schema marker
            // v1.1.24 : the marker is an HTML comment that minifiers strip; a served JSON-LD block is enough then.
            if ( stripos( $body, 'Hack The SEO' ) === false && stripos( $body, 'HackTheSEO' ) === false && ! $nb_blocs ) {
                /* translators: 1: post ID, 2: post title excerpt. */
                $issues[] = sprintf( __( '#%1$d (%2$s...): Hack The SEO marker missing from the HTML', 'hack-the-seo' ), $p->ID, mb_substr( $p->post_title, 0, 40 ) );
                continue;
            }

            // Validate JSON-LD
            if ( $nb_blocs ) {
                foreach ( $m[1] as $json_str ) {
                    $decoded = json_decode( $json_str, true );
                    if ( $decoded === null && json_last_error() !== JSON_ERROR_NONE ) {
                        /* translators: 1: post ID, 2: JSON parser error message. */
                        $issues[] = sprintf( __( '#%1$d: invalid JSON-LD, %2$s', 'hack-the-seo' ), $p->ID, json_last_error_msg() );
                    }
                }
            }
        }

        // Si tous les posts ont échoué en transport (loopback bloqué) → warn, pas fail.
        if ( ! empty( $issues ) ) {
            /* translators: %d: number of structured-data issues. */
            return $this->result( 'fail', sprintf( __( '%d issue(s) with structured data.', 'hack-the-seo' ), count( $issues ) ), 0, $issues );
        }

        if ( $transport_fails > 0 && $transport_fails === count( $posts ) ) {
            return $this->result( 'warn', __( 'Inconclusive test: your host is blocking internal requests (loopback). The schema is properly output on the visitor side, but this automatic test cannot verify it.', 'hack-the-seo' ) );
        }

        $tested_ok = count( $posts ) - $transport_fails;
        if ( $transport_fails > 0 ) {
            /* translators: 1: number of posts checked, 2: total posts, 3: number unreachable via loopback. */
            return $this->result( 'ok', sprintf( __( '%1$d/%2$d posts checked, JSON-LD schema correct (%3$d unreachable via loopback).', 'hack-the-seo' ), $tested_ok, count( $posts ), $transport_fails ) );
        }

        /* translators: %d: number of posts checked. */
        return $this->result( 'ok', sprintf( __( '%d posts checked, JSON-LD schema correct.', 'hack-the-seo' ), count( $posts ) ) );
    }

    // ── META TAGS ──

    private function test_meta_tags() {
        if ( ! class_exists( 'HTSFree_Meta_Tags' ) ) {
            return $this->result( 'warn', __( 'Meta Tags module not loaded.', 'hack-the-seo' ) );
        }

        global $wpdb;
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Core WP tables read for a one-off admin health probe; the only interpolation is a locally-built %s placeholder list and every post-type value is bound via $wpdb->prepare(). Counts must reflect live DB state, so caching is not applicable here.
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$placeholders})", $pt_types ) );
        $count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_hts_meta_title' AND pm.meta_value != '' AND p.post_status = 'publish' AND p.post_type IN ({$placeholders})", $pt_types ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

        if ( $total === 0 ) {
            return $this->result( 'warn', __( 'No published content.', 'hack-the-seo' ) );
        }

        $pct = round( ( $count / $total ) * 100 );

        if ( $pct < 30 ) {
            /* translators: 1: number of posts with a custom meta title, 2: total posts, 3: percentage. */
            return $this->result( 'warn', sprintf( __( '%1$d/%2$d posts have a custom meta title (%3$d%%). The others use the default WordPress title.', 'hack-the-seo' ), $count, $total, $pct ) );
        }

        /* translators: 1: number of custom meta titles, 2: total posts, 3: percentage. */
        return $this->result( 'ok', sprintf( __( '%1$d/%2$d custom meta titles (%3$d%%).', 'hack-the-seo' ), $count, $total, $pct ) );
    }

    // ── REDIRECTS ──

    private function test_redirects() {
        if ( ! class_exists( 'HTSFree_Redirects' ) ) {
            return $this->result( 'warn', __( 'Redirects module not loaded.', 'hack-the-seo' ) );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'hts_redirects';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table (hts_redirects); the table name is built from $wpdb->prefix plus an internal literal and the existence probe binds its value via $wpdb->prepare(). No core API exists for this table, and loop/count detection reads live rows so caching is not applicable.
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
            return $this->result( 'warn', __( 'Redirects table not created (no redirect saved).', 'hack-the-seo' ) );
        }

        // Check for loops
        $loops = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} a
             JOIN {$table} b ON a.target_url = b.source_url AND b.target_url = a.source_url
             WHERE a.enabled = 1 AND b.enabled = 1"
        );

        if ( $loops > 0 ) {
            /* translators: %d: number of redirect loops detected. */
            return $this->result( 'fail', sprintf( __( '%d redirect loop(s) detected. Visitors get stuck in an infinite loop. Fix them in Redirects.', 'hack-the-seo' ), $loops ) );
        }

        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE enabled = 1" );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        /* translators: %d: number of active redirects. */
        return $this->result( 'ok', sprintf( __( '%d active redirect(s), no loop.', 'hack-the-seo' ), $total ) );
    }

    // ── ROBOTS META ──

    private function test_robots_meta() {
        // v1.1.24 : the site-wide switch first (Settings > Reading): when it is on, every page is noindex.
        if ( '0' === (string) get_option( 'blog_public', '1' ) ) {
            return $this->result( 'fail', __( 'Your site asks search engines not to index it: all your pages are noindex, whatever their own setting. Uncheck "Discourage search engines from indexing this site" in Settings, then Reading.', 'hack-the-seo' ) );
        }

        if ( ! class_exists( 'HTSFree_Robots' ) ) {
            return $this->result( 'warn', __( 'Robots module not loaded.', 'hack-the-seo' ) );
        }

        global $wpdb;
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Core WP tables read for a one-off admin health probe; the only interpolation is a locally-built %s placeholder list (post-type values bound via $wpdb->prepare()) and a literal meta-key filter. Counts must reflect live DB state, so caching is not applicable here.
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$placeholders})", $pt_types ) );

        // Count noindex pages (handles both array and string formats)
        // v1.1.24 : same population as $total (published content of the tracked types, once per content). Utility pages
        // (legal notice, cart, thank-you...) hidden on purpose are removed from both sides of the ratio.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_value, p.post_name, p.post_type FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_hts_robots_meta' AND pm.meta_value != '' AND p.post_status = 'publish' AND p.post_type IN ({$placeholders})", $pt_types ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
        $noindex_ids = array();
        $utiles_ids  = array();
        foreach ( (array) $rows as $row ) {
            $v  = $row->meta_value;
            $a  = maybe_unserialize( $v );
            $ni = ( is_array( $a ) && in_array( 'noindex', $a, true ) ) || ( is_string( $v ) && strpos( $v, 'noindex' ) !== false );
            if ( ! $ni ) {
                continue;
            }
            $pid   = (int) $row->post_id;
            $slug  = (string) $row->post_name;
            $utile = false;
            if ( 'page' === (string) $row->post_type ) {
                foreach ( HTSFree_Robots::UTILITY_SLUGS as $pat ) {
                    if ( $slug === $pat || preg_match( '/^' . preg_quote( $pat, '/' ) . '-\d+$/', $slug ) ) {
                        $utile = true;
                        break;
                    }
                }
            }
            if ( $utile ) {
                $utiles_ids[ $pid ] = true;
            } else {
                $noindex_ids[ $pid ] = true;
            }
        }
        $noindex_count = count( $noindex_ids );
        $utiles_count  = count( $utiles_ids );
        $utiles_txt    = $utiles_count > 0
            /* translators: %d: number of utility pages (legal notice, cart, thank-you...) hidden from Google. */
            ? ' ' . sprintf( __( 'Utility pages hidden from Google (legal notice, terms, cart, thank-you...): %d, not counted.', 'hack-the-seo' ), $utiles_count )
            : '';

        if ( $total === 0 ) {
            return $this->result( 'warn', __( 'No published content.', 'hack-the-seo' ) );
        }

        $total = max( 0, $total - $utiles_count );
        if ( 0 === $total ) {
            return $this->result( 'ok', __( 'No content page set to noindex.', 'hack-the-seo' ) . $utiles_txt );
        }

        $pct = round( ( $noindex_count / $total ) * 100 );

        if ( $pct > 30 ) {
            /* translators: 1: number of noindex pages, 2: total pages, 3: percentage. */
            return $this->result( 'fail', sprintf( __( '%1$d/%2$d pages are set to noindex (%3$d%%). That is too many: Google cannot see a large part of your site.', 'hack-the-seo' ), $noindex_count, $total, $pct ) . $utiles_txt );
        }
        if ( $pct > 15 ) {
            /* translators: 1: number of noindex pages, 2: total pages, 3: percentage. */
            return $this->result( 'warn', sprintf( __( '%1$d/%2$d pages set to noindex (%3$d%%). Make sure this is intentional.', 'hack-the-seo' ), $noindex_count, $total, $pct ) . $utiles_txt );
        }

        /* translators: 1: number of noindex pages, 2: total pages, 3: percentage. */
        return $this->result( 'ok', sprintf( __( '%1$d page(s) set to noindex out of %2$d (%3$d%%).', 'hack-the-seo' ), $noindex_count, $total, $pct ) . $utiles_txt );
    }

    // ── CANONICAL ──

    private function test_canonical() {
        if ( ! class_exists( 'HTSFree_Canonical' ) ) {
            return $this->result( 'warn', __( 'Canonical module not loaded.', 'hack-the-seo' ) );
        }

        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core WP postmeta read for a one-off admin health probe using a literal meta-key and a literal LIKE filter (no user input); results must reflect live DB state, so row caching is not applicable here.
        // Check for bad canonical URLs (not starting with http)
        $bad = $wpdb->get_results(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta}
             WHERE meta_key = '_hts_canonical_url' AND meta_value != ''
             AND meta_value NOT LIKE 'http%'"
        );

        if ( ! empty( $bad ) ) {
            $issues = array();
            foreach ( array_slice( $bad, 0, 5 ) as $b ) {
                $issues[] = '#' . $b->post_id . ' : "' . $b->meta_value . '"';
            }
            /* translators: %d: number of invalid canonical URLs. */
            return $this->result( 'fail', sprintf( __( '%d invalid canonical URL(s) (do not start with http).', 'hack-the-seo' ), count( $bad ) ), 0, $issues );
        }

        $customs = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_hts_canonical_url' AND meta_value != ''" );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        /* translators: %d: number of custom canonical URLs. */
        return $this->result( 'ok', sprintf( __( '%d custom canonical URL(s), all valid.', 'hack-the-seo' ), $customs ) );
    }

    // ── HTML FINGERPRINTS ──

    private function test_html_fingerprints() {
        $post = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'rand' ) );
        if ( empty( $post ) ) {
            return $this->result( 'warn', __( 'No published post to check.', 'hack-the-seo' ) );
        }

        $url      = get_permalink( $post[0]->ID );
        $response = wp_remote_get( $url, array(
            'timeout'   => 15,
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FR-66, boucle locale. Filtre du COEUR de WordPress (wp-includes/class-wp-http.php) : on l'applique pour ne pas exiger un certificat valide sur une boucle locale.
        ) );

        if ( is_wp_error( $response ) ) {
            /* translators: %s: transport error message. */
            return $this->result( 'warn', sprintf( __( 'Unable to load the page: %s', 'hack-the-seo' ), $response->get_error_message() ) );
        }

        $html   = wp_remote_retrieve_body( $response );
        $issues = array();

        // Extract <head> for performance
        $head = $html;
        $head_start = stripos( $html, '<head' );
        $head_end   = stripos( $html, '</head>' );
        if ( $head_start !== false && $head_end !== false ) {
            $head = substr( $html, $head_start, $head_end - $head_start + 7 );
        }

        // Double canonical
        $canonical_count = (int) preg_match_all( '/<link[^>]+rel=["\']canonical["\'][^>]*>/i', $head );
        /* translators: %d: number of canonical tags found. */
        if ( $canonical_count > 1 ) $issues[] = sprintf( __( '%d canonical tags (duplicate: a competing plugin is injecting its own)', 'hack-the-seo' ), $canonical_count );

        // Double meta description
        $desc_count = (int) preg_match_all( '/<meta[^>]+name=["\']description["\']/i', $head );
        /* translators: %d: number of meta description tags found. */
        if ( $desc_count > 1 ) $issues[] = sprintf( __( '%d meta descriptions (duplicate)', 'hack-the-seo' ), $desc_count );

        // Double title
        // v1.1.24 : counted in the whole served HTML (a theme can print a <title> before the doctype), <svg> icons removed
        // first (they carry their own <title>). Only on a real page (HTTP 200); otherwise in the head only, as before.
        $page_reelle = 200 === (int) wp_remote_retrieve_response_code( $response );
        if ( $page_reelle ) {
            $sans_svg    = preg_replace( '#<svg\b.*?</svg>#is', '', $html );
            $title_count = (int) preg_match_all( '#<title[\s>]#i', is_string( $sans_svg ) ? $sans_svg : $html );
        } else {
            $title_count = substr_count( strtolower( $head ), '<title' );
        }
        /* translators: %d: number of <title> tags found. */
        if ( $title_count > 1 ) $issues[] = sprintf( __( '%d <title> tags (duplicate)', 'hack-the-seo' ), $title_count );

        // v1.1.24 : content printed before the doctype (spaces, BOM, HTML comments and an XML prologue do not count). Read only.
        $pos_doctype = stripos( $html, '<!doctype' );
        if ( $page_reelle && false !== $pos_doctype && $pos_doctype > 0 ) {
            $avant = preg_replace( array( '#<!--.*?-->#s', '#<\?xml\b.*?\?>#is' ), '', substr( $html, 0, $pos_doctype ) );
            $avant = trim( str_replace( "\xEF\xBB\xBF", '', (string) $avant ) );
            if ( '' !== $avant ) $issues[] = __( 'Content is printed before the doctype (the theme probably outputs the page head twice)', 'hack-the-seo' );
        }

        // v1.1.24 : our description must be in the served page, when this plugin serves the meta tags and has one for this content.
        if ( $page_reelle && '1' === (string) get_option( 'htsfree_module_meta_tags', '1' ) && class_exists( 'HTSFree_Meta_Tags' )
            && ( ! method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' ) || HTSFree_Meta_Tags::htsfree_owns( 'meta_tags' ) )
            && ! HTSFree_Meta_Tags::is_wc_system_page( (int) $post[0]->ID ) ) {
            $desc_attendue = (string) ( new HTSFree_Meta_Tags() )->get_meta_description( (int) $post[0]->ID );
            if ( '' !== trim( $desc_attendue ) && 0 === (int) preg_match_all( '/<meta[^>]+name=["\']description["\']/i', $html ) ) {
                $issues[] = __( 'No meta description in the served page, although Hack The SEO has one for this content', 'hack-the-seo' );
            }
        }

        // Double OG
        $og_count = (int) preg_match_all( '/<meta[^>]+property=["\']og:title["\']/i', $head );
        /* translators: %d: number of og:title tags found. */
        if ( $og_count > 1 ) $issues[] = sprintf( __( '%d og:title (duplicate)', 'hack-the-seo' ), $og_count );

        // Double robots
        $robots_count = (int) preg_match_all( '/<meta[^>]+name=["\']robots["\']/i', $head );
        /* translators: %d: number of meta robots tags found. */
        if ( $robots_count > 1 ) $issues[] = sprintf( __( '%d meta robots (duplicate)', 'hack-the-seo' ), $robots_count );

        // Competing plugin markers.
        // A marker only fires when the competing plugin is BOTH actually active AND
        // injecting into the <head>. Previously the patterns were matched against the
        // full body ($html) with no active-plugin check, so a comparative article that
        // merely mentions « Rank Math », « aioseo » or « seopress » raised false
        // « disable it » failures with zero competing plugin installed. HTS_Compat::detect()
        // does the robust active detection (free + pro variants).
        $active_seo = class_exists( 'HTSFree_Compat' ) ? HTSFree_Compat::detect() : array();
        $markers = array(
            'yoast'     => array( 'name' => 'Yoast SEO',      'patterns' => array( 'yoast seo plugin', 'yoast-schema' ) ),
            'rank_math' => array( 'name' => 'Rank Math',      'patterns' => array( 'rank math', 'rank-math' ) ),
            'aioseo'    => array( 'name' => 'All in One SEO', 'patterns' => array( 'all in one seo', 'aioseo' ) ),
            'seopress'  => array( 'name' => 'SEOPress',       'patterns' => array( 'seopress' ) ),
        );
        // v1.1.18 : un concurrent qui emet ses balises n'est une anomalie que si l'ecran
        // Recouvrements a confie ces balises a CE plugin. Sinon c'est le fonctionnement voulu.
        $hts_prend_metas = ! class_exists( 'HTSFree_Meta_Tags' ) || ! method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' ) || HTSFree_Meta_Tags::htsfree_owns( 'meta_tags' );
        foreach ( $markers as $slug => $marker ) {
            if ( ! $hts_prend_metas ) break;
            if ( ! isset( $active_seo[ $slug ] ) ) continue; // Plugin not active → no false alarm.
            foreach ( $marker['patterns'] as $pattern ) {
                if ( stripos( $head, $pattern ) !== false ) {
                    /* translators: %s: name of the competing SEO plugin. */
                    $issues[] = sprintf( __( '%s is still injecting HTML despite Hack The SEO: disable it', 'hack-the-seo' ), $marker['name'] );
                    break;
                }
            }
        }

        if ( ! empty( $issues ) ) {
            /* translators: %d: number of issues detected in the HTML. */
            return $this->result( 'fail', sprintf( __( '%d issue(s) detected in the HTML.', 'hack-the-seo' ), count( $issues ) ), 0, $issues );
        }

        return $this->result( 'ok', __( 'Clean HTML: no duplicates, no conflict with a competing plugin.', 'hack-the-seo' ) );
    }

    // ── META SCORE ──

    private function test_meta_score() {
        if ( ! class_exists( 'HTSFree_Meta_Score' ) ) {
            return $this->result( 'warn', __( 'Meta Score module not loaded.', 'hack-the-seo' ) );
        }

        $posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 3, 'orderby' => 'rand' ) );
        if ( empty( $posts ) ) {
            return $this->result( 'warn', __( 'No post to test.', 'hack-the-seo' ) );
        }

        $scorer = new HTSFree_Meta_Score();
        $issues = array();
        foreach ( $posts as $p ) {
            try {
                $score_data = $scorer->score_post( $p->ID );
                $score = $score_data['score'] ?? -1;
                if ( ! is_numeric( $score ) || $score < 0 || $score > 100 ) {
                    /* translators: 1: post ID, 2: out-of-range score value. */
                    $issues[] = sprintf( __( '#%1$d: score = %2$s (must be between 0 and 100)', 'hack-the-seo' ), $p->ID, $score );
                }
            } catch ( \Throwable $e ) {
                /* translators: 1: post ID, 2: PHP error message. */
                $issues[] = sprintf( __( '#%1$d: error, %2$s', 'hack-the-seo' ), $p->ID, $e->getMessage() );
            }
        }

        if ( ! empty( $issues ) ) {
            return $this->result( 'fail', __( 'The Meta Score returns inconsistent results.', 'hack-the-seo' ), 0, $issues );
        }

        /* translators: %d: number of posts scored. */
        return $this->result( 'ok', sprintf( __( '%d posts scored, consistent results.', 'hack-the-seo' ), count( $posts ) ) );
    }

    // ── ON-PAGE SCORE ──

    private function test_onpage_score() {
        if ( ! class_exists( 'HTSFree_On_Page_Score' ) ) {
            return $this->result( 'warn', __( 'On-Page Score module not loaded.', 'hack-the-seo' ) );
        }

        $posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 3, 'orderby' => 'rand' ) );
        if ( empty( $posts ) ) {
            return $this->result( 'warn', __( 'No post to test.', 'hack-the-seo' ) );
        }

        $scorer = new HTSFree_On_Page_Score();
        $issues = array();
        foreach ( $posts as $p ) {
            try {
                $score_data = $scorer->score_post( $p->ID );
                $score = $score_data['score'] ?? -1;
                if ( ! is_numeric( $score ) || $score < 0 || $score > 100 ) {
                    /* translators: 1: post ID, 2: score value. */
                    $issues[] = sprintf( __( '#%1$d: score = %2$s', 'hack-the-seo' ), $p->ID, $score );
                }
            } catch ( \Throwable $e ) {
                /* translators: 1: post ID, 2: PHP error message. */
                $issues[] = sprintf( __( '#%1$d: error, %2$s', 'hack-the-seo' ), $p->ID, $e->getMessage() );
            }
        }

        if ( ! empty( $issues ) ) {
            return $this->result( 'fail', __( 'The On-Page Score returns inconsistent results.', 'hack-the-seo' ), 0, $issues );
        }

        /* translators: %d: number of posts scored. */
        return $this->result( 'ok', sprintf( __( '%d posts scored, consistent results.', 'hack-the-seo' ), count( $posts ) ) );
    }

    // ── CANNIBALIZATION ──

    private function test_cannibalization() {
        if ( ! class_exists( 'HTSFree_Cannibalization' ) ) {
            return $this->result( 'fail', __( 'The cannibalization detection module is not loaded.', 'hack-the-seo' ) );
        }

        $cannibal = new HTSFree_Cannibalization();

        // Check required methods (couches 2 + 3 du free : mots-clés et titres).
        $methods = array( 'detect_by_keywords', 'detect_by_titles', 'calculate_cannibal_score', 'run_scan' );
        $missing = array();
        foreach ( $methods as $m ) {
            if ( ! method_exists( $cannibal, $m ) ) $missing[] = $m;
        }
        if ( ! empty( $missing ) ) {
            /* translators: %s: comma-separated list of missing method names. */
            return $this->result( 'fail', sprintf( __( 'Missing methods: %s', 'hack-the-seo' ), implode( ', ', $missing ) ) );
        }

        // Check if a scan has been done
        $data = $cannibal->get_pairs();
        if ( empty( $data['scanned_at'] ) ) {
            // v1.1.24 : jamais lance = rien n'a ete verifie, donc pas de vert. Sur un site de moins de
            // 5 contenus publies, il n'y a pas grand-chose a comparer : le message reste informatif.
            $publies = 0;
            foreach ( array( 'post', 'page' ) as $pt ) {
                $c = wp_count_posts( $pt );
                $publies += isset( $c->publish ) ? (int) $c->publish : 0;
            }
            if ( $publies < 5 ) {
                return $this->result( 'ok', __( 'No cannibalization scan performed. Run a scan to detect conflicts.', 'hack-the-seo' ) );
            }
            return $this->result( 'warn', __( 'Competing pages have never been checked: two of your pages may be fighting for the same Google search. Run the check (Hack The SEO > Competing pages, "Analyze my pages" button).', 'hack-the-seo' ) );
        }

        // v1.1.24 : a scan older than 30 days is no longer reported as green (the pages have changed since).
        $critical = $data['critical'] ?? 0;
        $ancien   = self::scan_trop_ancien( $data['scanned_at'] );
        $relance  = $ancien ? sprintf(
            /* translators: %s: date of the last scan (dd/mm/yyyy). */
            __( 'The last check of competing pages dates from %s: run it again (Hack The SEO > Competing pages, "Analyze my pages" button).', 'hack-the-seo' ),
            gmdate( 'd/m/Y', (int) strtotime( (string) $data['scanned_at'] ) )
        ) : '';
        if ( $critical > 0 ) {
            /* translators: %d: number of critical cannibalization pairs. */
            return $this->result( 'warn', trim( sprintf( __( '%d critical cannibalization pair(s) detected. These pages compete with each other.', 'hack-the-seo' ), $critical ) . ' ' . $relance ) );
        }
        if ( $ancien ) {
            return $this->result( 'warn', $relance );
        }

        return $this->result( 'ok', sprintf(
            /* translators: 1: number of pairs detected, 2: last scan date. */
            __( 'Cannibalization detection operational: %1$d pair(s) detected, none critical. Last scan: %2$s.', 'hack-the-seo' ),
            $data['total'] ?? 0, $data['scanned_at']
        ) );
    }

    /** v1.1.24 : age beyond which the cannibalization scan is considered too old (days). */
    const CANNIBAL_SCAN_MAX_JOURS = 30;

    /**
     * v1.1.24 : is the last cannibalization scan older than 30 days? Unreadable date: no (no alert on a doubt).
     *
     * @param string   $scanned_at Scan date ("Y-m-d H:i:s", site time).
     * @param int|null $maintenant Reference timestamp (tests); default: site time.
     * @return bool
     */
    public static function scan_trop_ancien( $scanned_at, $maintenant = null ) {
        $t = strtotime( (string) $scanned_at );
        if ( false === $t || $t <= 0 ) {
            return false;
        }
        if ( null === $maintenant ) {
            // scanned_at is written with current_time() (site time): same reference.
            $maintenant = function_exists( 'current_time' ) ? (int) strtotime( (string) current_time( 'mysql' ) ) : time();
            if ( $maintenant <= 0 ) {
                $maintenant = time();
            }
        }
        return ( (int) $maintenant - $t ) > self::CANNIBAL_SCAN_MAX_JOURS * 86400;
    }

    /* ══════════════════════════════════════════════════
     *  RUN ALL TESTS
     * ══════════════════════════════════════════════════ */

    public function run_all() {
        $tests   = self::get_tests();
        $results = array();

        foreach ( $tests as $key => $info ) {
            $results[ $key ]          = $this->run_test( $key );
            $results[ $key ]['name']  = $info['name'];
            $results[ $key ]['group'] = $info['group'];
        }

        // Save
        $record = array(
            'timestamp' => current_time( 'mysql' ),
            'results'   => $results,
            'summary'   => $this->summarize( $results ),
        );

        update_option( self::OPTION_RESULTS, $record, false );

        // History
        $history = get_option( self::OPTION_HISTORY, array() );
        array_unshift( $history, $record );
        $history = array_slice( $history, 0, self::MAX_HISTORY );
        update_option( self::OPTION_HISTORY, $history, false );

        // Circuit breaker
        $this->process_circuit_breaker( $results );

        return $record;
    }

    private function summarize( $results ) {
        $ok = $warn = $fail = 0;
        foreach ( $results as $r ) {
            if ( ( $r['status'] ?? '' ) === 'ok' )   $ok++;
            if ( ( $r['status'] ?? '' ) === 'warn' ) $warn++;
            if ( ( $r['status'] ?? '' ) === 'fail' ) $fail++;
        }
        $total = count( $results );
        return compact( 'ok', 'warn', 'fail', 'total' );
    }

    /* ══════════════════════════════════════════════════
     *  CIRCUIT BREAKER
     * ══════════════════════════════════════════════════ */

    /**
     * Check if a module should be active for visitors.
     * Admin always sees everything (for debugging).
     *
     * @param string $module_key Test key from get_tests().
     * @return bool true if module should run.
     */
    public static function is_module_ok( $module_key ) {
        // Admin always sees everything
        if ( is_admin() && current_user_can( 'manage_options' ) ) {
            return true;
        }

        $breaker = get_option( self::OPTION_BREAKER, array() );
        $state   = $breaker[ $module_key ] ?? null;
        if ( ! $state ) return true;

        return ( $state['status'] ?? 'ok' ) !== 'disabled';
    }

    /**
     * Process test results → update circuit breaker states.
     */
    private function process_circuit_breaker( $results ) {
        $breaker = get_option( self::OPTION_BREAKER, array() );
        $tests   = self::get_tests();
        $alerts  = array();

        foreach ( $results as $key => $r ) {
            if ( ! isset( $breaker[ $key ] ) ) {
                $breaker[ $key ] = array( 'status' => 'ok', 'fail_count' => 0, 'last_change' => '' );
            }

            $state = &$breaker[ $key ];

            /*
             * v1.1.18 : plus de mise « en pause ». is_module_ok() n'a aucun appelant : aucun
             * module ne s'arretait jamais, mais l'ecran affichait « Paused » et un e-mail
             * annoncait « automatically disabled ». On compte les echecs, sans rien promettre
             * de faux ; un etat « disabled » deja enregistre est remis a « ok ».
             */
            if ( ( $state['status'] ?? '' ) === 'disabled' ) {
                $state['status']      = 'ok';
                $state['last_change'] = current_time( 'mysql' );
            }
            if ( ( $r['status'] ?? '' ) === 'fail' ) {
                $state['fail_count'] = ( $state['fail_count'] ?? 0 ) + 1;
                // Note au journal (voir log_alert) une seule fois,
                // au seuil, avec un message vrai.
                if ( self::BREAKER_THRESHOLD === (int) $state['fail_count'] ) {
                    /* translators: 1: test name, 2: number of consecutive failures, 3: last failure message. */
                    $alerts[] = sprintf( __( '%1$s: failed %2$d times in a row. %3$s', 'hack-the-seo' ), ( $tests[ $key ]['name'] ?? $key ), $state['fail_count'], ( $r['message'] ?? '' ) );
                }
            } elseif ( ( $r['status'] ?? '' ) === 'ok' ) {
                // Auto-recovery: if was disabled and now OK → re-enable
                if ( ( $state['status'] ?? '' ) === 'disabled' ) {
                    $state['status']      = 'ok';
                    $state['last_change'] = current_time( 'mysql' );
                }
                $state['fail_count'] = 0;
            }
        }
        unset( $state );

        update_option( self::OPTION_BREAKER, $breaker, false );

        // Note au journal si un test continue d'echouer
        if ( ! empty( $alerts ) ) {
            $this->log_alert( $alerts );
        }
    }

    /* ══════════════════════════════════════════════════
     *  AUTO-REPAIR
     * ══════════════════════════════════════════════════ */

    /**
     * Attempt auto-repair for a failed test.
     * @return array { success: bool, message: string, retest: string }
     */
    public function repair( $key ) {
        $method = 'repair_' . $key;
        if ( ! method_exists( $this, $method ) ) {
            return array( 'success' => false, 'message' => __( 'No automatic repair available for this test.', 'hack-the-seo' ) );
        }

        try {
            $result = $this->$method();
        } catch ( \Throwable $e ) {
            /* translators: %s: PHP error message. */
            return array( 'success' => false, 'message' => sprintf( __( 'Error: %s', 'hack-the-seo' ), $e->getMessage() ) );
        }

        // Re-test after repair
        $retest = $this->run_test( $key );
        $result['retest'] = $retest['status'];

        // If fixed, reset breaker
        if ( $retest['status'] === 'ok' ) {
            $breaker = get_option( self::OPTION_BREAKER, array() );
            if ( isset( $breaker[ $key ] ) ) {
                $breaker[ $key ]['status']      = 'ok';
                $breaker[ $key ]['fail_count']  = 0;
                $breaker[ $key ]['last_change'] = current_time( 'mysql' );
                update_option( self::OPTION_BREAKER, $breaker, false );
            }
        }

        return $result;
    }

    private function repair_content_extractor() {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct cache-clearing DELETE on the core WP options table using literal LIKE patterns for this plugin's own transient keys (no user input); object caching does not apply to a one-off maintenance action.
        $deleted = (int) $wpdb->query(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_htsfree_cx_%' OR option_name LIKE '_transient_timeout_htsfree_cx_%'"
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        /* translators: %d: number of cache entries cleared. */
        return array( 'success' => true, 'message' => sprintf( __( 'Extractor cache cleared (%d entries). Content will be re-extracted on next load.', 'hack-the-seo' ), $deleted ) );
    }

    private function repair_cache_system() {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct cache-clearing DELETE on the core WP options table using literal LIKE patterns for this plugin's own transient keys (no user input); object caching does not apply to a one-off maintenance action.
        $deleted = (int) $wpdb->query(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_htsfree_%' OR option_name LIKE '_transient_timeout_htsfree_%'"
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        /* translators: %d: number of caches deleted. */
        return array( 'success' => true, 'message' => sprintf( __( '%d Hack The SEO caches deleted.', 'hack-the-seo' ), $deleted ) );
    }

    private function repair_sitemap_xml() {
        if ( class_exists( 'HTSFree_Sitemap' ) ) {
            $sitemap = new HTSFree_Sitemap();
            if ( method_exists( $sitemap, 'invalidate_all_cache' ) ) {
                $sitemap->invalidate_all_cache();
            }
        }
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct cache-clearing DELETE on the core WP options table using literal LIKE patterns for this plugin's own sitemap transient keys (no user input); object caching does not apply to a one-off maintenance action.
        $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_htsfree_sitemap%' OR option_name LIKE '_transient_timeout_htsfree_sitemap%'" );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return array( 'success' => true, 'message' => __( 'Sitemap cache cleared. It will be regenerated on next access.', 'hack-the-seo' ) );
    }

    private function repair_meta_score() {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct cache-clearing DELETEs on core WP options/postmeta tables using literal patterns for this plugin's own cache keys (no user input); object caching does not apply to a one-off maintenance action.
        $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_htsfree_ms_%' OR option_name LIKE '_transient_timeout_htsfree_ms_%'" );
        $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_hts_meta_score_cache'" );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return array( 'success' => true, 'message' => __( 'Meta Score cache cleared. Scores will be recomputed on next display.', 'hack-the-seo' ) );
    }

    private function repair_onpage_score() {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct cache-clearing DELETE on the core WP postmeta table using a literal meta-key for this plugin's own cache (no user input); object caching does not apply to a one-off maintenance action.
        $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_hts_onpage_score_cache'" );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return array( 'success' => true, 'message' => __( 'On-Page Score cache cleared.', 'hack-the-seo' ) );
    }

    /* ══════════════════════════════════════════════════
     *  ALERTS (journal seulement)
     * ══════════════════════════════════════════════════ */

    /**
     * 1.1.22 : plus d'e-mail. Le probleme est note au journal du plugin et
     * reste visible a l'ecran Sante.
     *
     * @param string[] $messages Tests qui echouent.
     */
    private function log_alert( $messages ) {
        if ( function_exists( 'htsfree_add_log' ) ) {
            /* translators: %d: number of problems detected. */
            htsfree_add_log( sprintf( __( 'Health Check: %d problem(s) detected', 'hack-the-seo' ), count( $messages ) ), 'error', 'health' );
        }
    }

    /* ══════════════════════════════════════════════════
     *  AJAX HANDLERS
     * ══════════════════════════════════════════════════ */

    public function ajax_run_all() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();

        $record = $this->run_all();
        wp_send_json_success( $record );
    }

    public function ajax_run_single() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();

        $key = sanitize_text_field( wp_unslash( $_POST['test_key'] ?? '' ) );
        if ( ! $key ) wp_send_json_error( array( 'message' => __( 'Test not specified.', 'hack-the-seo' ) ) );

        $result = $this->run_test( $key );
        $tests  = self::get_tests();
        $result['name'] = $tests[ $key ]['name'] ?? $key;

        wp_send_json_success( $result );
    }

    public function ajax_get_status() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();

        $results = get_option( self::OPTION_RESULTS, null );
        $breaker = get_option( self::OPTION_BREAKER, array() );
        $history = get_option( self::OPTION_HISTORY, array() );
        $config  = get_option( self::OPTION_CONFIG, array() );

        wp_send_json_success( array(
            'results'   => $results,
            'breaker'   => $breaker,
            'history'   => array_slice( $history, 0, 10 ),
            'config'    => $config,
            'tests'     => self::get_tests(),
        ) );
    }

    public function ajax_repair() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();

        $key    = sanitize_text_field( wp_unslash( $_POST['test_key'] ?? '' ) );
        $result = $this->repair( $key );
        wp_send_json_success( $result );
    }

    public function ajax_reset_breaker() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();

        $key     = sanitize_text_field( wp_unslash( $_POST['test_key'] ?? '' ) );
        $breaker = get_option( self::OPTION_BREAKER, array() );

        if ( isset( $breaker[ $key ] ) ) {
            $breaker[ $key ] = array( 'status' => 'ok', 'fail_count' => 0, 'last_change' => current_time( 'mysql' ) );
            update_option( self::OPTION_BREAKER, $breaker, false );
        }

        $tests = self::get_tests();
        /* translators: %s: test name. */
        wp_send_json_success( array( 'message' => sprintf( __( '%s re-enabled.', 'hack-the-seo' ), ( $tests[ $key ]['name'] ?? $key ) ) ) );
    }

    /* ══════════════════════════════════════════════════
     *  STATIC HELPERS (pour usage externe)
     * ══════════════════════════════════════════════════ */

    /**
     * Get overall health score (0-100).
     */
    public static function get_health_score() {
        $results = get_option( self::OPTION_RESULTS, null );
        if ( ! $results || ! isset( $results['summary'] ) ) return null;
        $s = $results['summary'];
        if ( ( $s['total'] ?? 0 ) === 0 ) return null;
        return (int) round( ( ( $s['ok'] * 100 + $s['warn'] * 50 ) / ( $s['total'] * 100 ) ) * 100 );
    }

    /**
     * Get count of issues (fails + warnings) for badges.
     */
    public static function get_issue_count() {
        $results = get_option( self::OPTION_RESULTS, null );
        if ( ! $results || ! isset( $results['summary'] ) ) return 0;
        return ( $results['summary']['fail'] ?? 0 ) + ( $results['summary']['warn'] ?? 0 );
    }

    /**
     * Get last run timestamp.
     */
    public static function get_last_run() {
        $results = get_option( self::OPTION_RESULTS, null );
        return $results['timestamp'] ?? null;
    }

    /**
     * Get breaker status for a module.
     */
    public static function get_breaker_status( $module_key ) {
        $breaker = get_option( self::OPTION_BREAKER, array() );
        return $breaker[ $module_key ]['status'] ?? 'ok';
    }

    /**
     * Résumé pour l'écran Santé.
     * Pas de clé 'next_cron' : le free n'enregistre pas de cron santé.
     */
    public static function get_cockpit_summary() {
        $results = get_option( self::OPTION_RESULTS, null );
        if ( ! $results ) return null;

        $score    = self::get_health_score();
        $summary  = $results['summary'] ?? array();
        $breaker  = get_option( self::OPTION_BREAKER, array() );
        $disabled = 0;
        foreach ( $breaker as $state ) {
            if ( ( $state['status'] ?? '' ) === 'disabled' ) $disabled++;
        }

        return array(
            'score'          => $score,
            'ok'             => $summary['ok'] ?? 0,
            'warn'           => $summary['warn'] ?? 0,
            'fail'           => $summary['fail'] ?? 0,
            'total'          => $summary['total'] ?? 0,
            'disabled_count' => $disabled,
            'last_run'       => $results['timestamp'] ?? null,
        );
    }

    /* ══════════════════════════════════════════════════
     *  INTERNAL HELPER
     * ══════════════════════════════════════════════════ */

    private function result( $status, $message, $start = 0, $details = array() ) {
        return array(
            'status'      => $status,
            'message'     => $message,
            'details'     => $details,
            'duration_ms' => $start ? round( ( microtime( true ) - $start ) * 1000 ) : 0,
        );
    }
}

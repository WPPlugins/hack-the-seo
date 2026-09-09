<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Compatibility Layer — Detecteur.
 *
 * ⚠️ LA DOCTRINE « HTS EST LE SEUL PLUGIN SEO » EST CADUQUE.
 *
 * Elle datait de la v4.0 et disait : apres migration, le concurrent DOIT etre
 * desactive. Ce n'est plus vrai. La cohabitation est desormais le comportement
 * PAR DEFAUT du plugin, et elle est implementee ailleurs :
 * HTSFree_Meta_Tags::htsfree_owns() n'emet un module que si aucun concurrent ne
 * le gere deja (meta_tags, sitemap, canonical, schema, breadcrumbs, robots,
 * hreflang). Il n'y a donc NI double balise title, NI double canonical, NI
 * double schema — c'est precisement ce que cette couche empeche.
 *
 * Cette classe ne fait plus que DETECTER : elle ne neutralise rien elle-meme, et
 * elle ne doit plus reclamer la desactivation du concurrent comme si les
 * doublons existaient. Le message d'alerte a ete corrige en consequence
 * (cf. maybe_warn_competitor_active).
 *
 * L'assistant de migration importe les donnees ; l'ecran « Recouvrements »
 * (admin.php?page=htsfree-coexistence) laisse reprendre chaque module a la main.
 *
 * @since 3.2.1
 * @updated 4.0.0
 */

class HTSFree_Compat {

    const OPTION = 'htsfree_compat_settings';

    /**
     * Feature labels for dashboard display.
     */
    private static $features = array(
        'sitemaps'    => 'Sitemaps XML',
        'redirects'   => 'Redirections 301/302',
        'robots_meta' => 'Robots Meta (noindex/nofollow)',
        'canonical'   => 'Canonical URLs',
        'schema'      => 'Schema / JSON-LD',
        'meta_title'  => 'Meta Title & Description',
        'opengraph'   => 'Open Graph / Social',
    );

    /* ═══════════════════════════════════════
     *  DETECTION
     * ═══════════════════════════════════════ */

    public static function detect() {
        static $cache = null;
        if ( $cache !== null && did_action( 'plugins_loaded' ) ) return $cache;

        $found = array();
        if ( class_exists( 'RankMath' ) || function_exists( 'rank_math' ) )           $found['rank_math'] = 'Rank Math';
        if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Frontend' ) )          $found['yoast']     = 'Yoast SEO';
        if ( function_exists( 'aioseo' ) || class_exists( 'AIOSEO\\Plugin\\AIOSEO' ) ) $found['aioseo']    = 'All in One SEO';
        if ( function_exists( 'seopress_init' ) || defined( 'SEOPRESS_VERSION' ) )     $found['seopress']  = 'SEOPress';
        if ( function_exists( 'the_seo_framework' ) )                                  $found['tsf']       = 'The SEO Framework';

        if ( did_action( 'plugins_loaded' ) ) {
            $cache = $found;
        }
        return $found;
    }

    public static function has_competing_plugin() {
        return ! empty( self::detect() );
    }

    public static function get_competing_name() {
        $detected = self::detect();
        return ! empty( $detected ) ? implode( ', ', $detected ) : '';
    }

    /**
     * Get the plugin file path for deactivation.
     */
    public static function get_plugin_files() {
        // Static map: slug → possible plugin files (including Pro variants)
        $candidates = array(
            'rank_math' => array(
                'seo-by-rank-math/rank-math.php',
                'seo-by-rank-math-pro/rank-math-pro.php',
            ),
            'yoast' => array(
                'wordpress-seo/wp-seo.php',
                'wordpress-seo-premium/wp-seo-premium.php',
            ),
            'aioseo' => array(
                'all-in-one-seo-pack/all_in_one_seo_pack.php',
                'all-in-one-seo-pack-pro/all_in_one_seo_pack_pro.php',
            ),
            'seopress' => array(
                'wp-seopress/seopress.php',
                'wp-seopress-pro/seopress-pro.php',
            ),
            'tsf' => array(
                'autodescription/autodescription.php',
            ),
        );

        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $detected = self::detect();
        $files = array();
        foreach ( $detected as $slug => $name ) {
            if ( ! isset( $candidates[ $slug ] ) ) continue;
            // Find all active plugin files for this slug (free + pro)
            $active_files = array();
            foreach ( $candidates[ $slug ] as $candidate ) {
                if ( is_plugin_active( $candidate ) ) {
                    $active_files[] = $candidate;
                }
            }
            if ( ! empty( $active_files ) ) {
                $files[ $slug ] = array(
                    'name'  => $name,
                    'file'  => $active_files[0],
                    'files' => $active_files,
                );
            } else {
                // Fallback: scan active plugins for folder name match
                $search_terms = array(
                    'rank_math' => 'rank-math',
                    'yoast'     => 'wordpress-seo',
                    'aioseo'    => 'all-in-one-seo',
                    'seopress'  => 'seopress',
                    'tsf'       => 'autodescription',
                );
                if ( isset( $search_terms[ $slug ] ) ) {
                    $active_plugins = get_option( 'active_plugins', array() );
                    foreach ( $active_plugins as $p ) {
                        if ( strpos( $p, $search_terms[ $slug ] ) !== false ) {
                            $active_files[] = $p;
                        }
                    }
                    if ( ! empty( $active_files ) ) {
                        $files[ $slug ] = array(
                            'name'  => $name,
                            'file'  => $active_files[0],
                            'files' => $active_files,
                        );
                    }
                }
            }
        }
        return $files;
    }

    /* ═══════════════════════════════════════
     *  ADMIN WARNING — Competitor still active
     * ═══════════════════════════════════════ */

    /**
     * Accroche le bandeau ci-dessous.
     *
     * Il ne l'etait PAS : la methode existait, traduite et corrigee, et n'etait
     * appelee de nulle part. Le message le plus utile de la cohabitation — « vos
     * donnees sont importees, gardez les deux si vous voulez » — n'a donc jamais
     * ete rendu a personne depuis qu'il a ete ecrit.
     */
    /** Fermeture definitive du bandeau ci-dessous. */
    const OPT_WARN_OFF = 'htsfree_compat_warn_dismissed';
    const NONCE_WARN   = 'htsfree_compat_warn';

    public static function crochets() {
        add_action( 'admin_notices', array( __CLASS__, 'maybe_warn_competitor_active' ) );
        add_action( 'admin_post_htsfree_compat_dismiss', array( __CLASS__, 'handle_dismiss' ) );
    }

    /**
     * Enregistre la fermeture. Sans ce gestionnaire, le bandeau reviendrait a
     * CHAQUE chargement, pour toujours.
     *
     * `is-dismissible` seul est DECORATIF : le coeur retire le bandeau du DOM et
     * n'enregistre rien. Le plugin le sait deja et le documente ailleurs
     * (class-hts-migration-wizard.php, fermeture_persistante). Un bandeau dont
     * la croix ne ferme rien est le motif de refus type de la guideline 11, et
     * celui-ci sort aussi sur l'ecran Extensions : il faut une vraie sortie.
     *
     * On prend le lien explicite plutot que le JavaScript de la croix : c'est le
     * meme mecanisme que la demande d'avis (HTSFree_Growth), il fonctionne sans
     * JavaScript, et il est verifiable a la lecture.
     */
    public static function handle_dismiss() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'hack-the-seo' ), 403 );
        }
        check_admin_referer( self::NONCE_WARN );
        update_option( self::OPT_WARN_OFF, time(), false );
        $retour = wp_get_referer();
        wp_safe_redirect( $retour ? $retour : admin_url( 'plugins.php' ) );
        exit;
    }

    public static function maybe_warn_competitor_active() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        if ( get_option( self::OPT_WARN_OFF ) ) return;
        if ( ! self::has_competing_plugin() ) return;

        $screen = get_current_screen();
        if ( ! $screen ) return;

        /*
         * CANTONNEMENT. Le reste de l'extension s'interdit de parler ailleurs que
         * sur ses propres ecrans (guideline 11, voir HTSFree_Growth). Cette
         * methode ne le faisait pas : accrochee telle quelle, elle aurait pose un
         * bandeau sur CHAQUE page de l'administration, y compris celles des
         * autres extensions. On garde donc les ecrans HTS, plus plugins.php —
         * la ou l'on desactive un plugin, donc la ou ce message sert — ce qui est
         * exactement le perimetre deja retenu pour le bandeau de bienvenue.
         */
        $ecran_hts = ( false !== strpos( $screen->id, 'hack-the-seo' ) )
            || ( 0 === strpos( $screen->id, 'htsfree-' ) )
            || ( false !== strpos( $screen->id, '_page_htsfree-' ) );
        if ( ! $ecran_hts && 'plugins' !== $screen->id ) return;

        // Don't warn on the migration wizard page itself
        if ( strpos( $screen->id, 'htsfree-migration' ) !== false ) return;
        if ( strpos( $screen->id, 'htsfree-onboarding' ) !== false ) return;

        // Check if migration was completed
        $migration_state = get_option( 'htsfree_migration_state', 'not_started' );

        $competitor = self::get_competing_name();

        if ( $migration_state === 'completed' ) {
            /*
             * MESSAGE CORRIGE. L'ancienne version affichait un notice-error rouge
             * annoncant « duplicate meta, duplicate schema, conflicting canonical »
             * si le concurrent restait actif. Ces trois doublons N'ARRIVENT PAS :
             * HTSFree_Meta_Tags::htsfree_owns() fait s'effacer HTS sur tout module
             * deja gere par un concurrent. Le message decrivait donc un danger que
             * le plugin empeche, et il contredisait l'ecran « Recouvrements » qui
             * dit l'inverse a deux clics de la.
             *
             * Ce qui est VRAI apres une migration terminee : les donnees sont dans
             * HTS mais c'est encore le concurrent qui produit la sortie, donc
             * l'import ne se voit pas. C'est une information, pas une urgence :
             * bandeau d'avertissement refermable, et non plus une erreur.
             */
            echo '<div class="notice notice-warning is-dismissible">';
            echo '<p><strong>Hack The SEO</strong> — ';
            echo wp_kses_post( sprintf(
                /* translators: 1: name of the still-active competing SEO plugin. 2: same plugin name. */
                __( 'Your data has been imported, but %1$s still handles the output, so the import is not visible on your pages yet. Nothing is broken and nothing is duplicated: Hack The SEO steps aside wherever %2$s is in charge. Deactivate it when you are ready, or keep both and choose module by module.', 'hack-the-seo' ),
                esc_html( $competitor ),
                esc_html( $competitor )
            ) );
            echo ' <a href="' . esc_url( admin_url( 'admin.php?page=htsfree-coexistence' ) ) . '"><strong>' . esc_html__( 'Choose who handles what', 'hack-the-seo' ) . '</strong></a>';
            echo ' &middot; <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Go to plugins', 'hack-the-seo' ) . '</a>';
            echo ' &middot; <a href="' . esc_url( wp_nonce_url(
                admin_url( 'admin-post.php?action=htsfree_compat_dismiss' ),
                self::NONCE_WARN
            ) ) . '">' . esc_html__( 'Do not show this again', 'hack-the-seo' ) . '</a>';
            echo '</p></div>';
        }
        // Note: if migration not started, the Migration Wizard's own notice handles the prompt
    }

    /* ═══════════════════════════════════════
     *  CONFLICT REPORT (for dashboard)
     * ═══════════════════════════════════════ */

    public static function get_conflict_report() {
        $detected = self::detect();

        if ( empty( $detected ) ) {
            return array(
                'status'    => 'ok',
                'message'   => __( 'No other SEO plugin detected. Hack The SEO handles everything.', 'hack-the-seo' ),
                'plugins'   => array(),
                'features'  => array(),
                'progress'  => 100,
            );
        }

        $migration_state = get_option( 'htsfree_migration_state', 'not_started' );
        $features = array();

        foreach ( self::$features as $key => $label ) {
            $features[] = array(
                'feature'       => $label,
                'handled_by'    => 'Hack The SEO',
                'hts_handles'   => true,
                'module_exists' => true,
 'icon' => '',
            );
        }

        if ( $migration_state === 'completed' ) {
            return array(
                'status'    => 'conflict',
                'message'   => sprintf(
                    // Fonction sans appelant aujourd'hui, mais la chaine vit dans
                    // les catalogues et serait fausse si on la rebranchait.
                    /* translators: %s: comma-separated list of detected competing SEO plugins. */
                    __( 'The migration is complete. %s is still active and still produces the output, so the import is not visible yet. Nothing is duplicated.', 'hack-the-seo' ),
                    implode( ', ', $detected )
                ),
                'plugins'   => $detected,
                'features'  => $features,
                'progress'  => 100,
            );
        }

        return array(
            'status'    => 'needs_migration',
            'message'   => sprintf(
                /* translators: 1: comma-separated list of detected competing SEO plugins. 2: same list. */
                __( '%1$s detected — Run the Migration Wizard to import your data and deactivate %2$s.', 'hack-the-seo' ),
                implode( ', ', $detected ),
                implode( ', ', $detected )
            ),
            'plugins'   => $detected,
            'features'  => $features,
            'progress'  => 0,
        );
    }

    /* ═══════════════════════════════════════
     *  SETTINGS (legacy — kept for backward compat)
     * ═══════════════════════════════════════ */

    public static function get_settings() {
        return get_option( self::OPTION, array() );
    }
}

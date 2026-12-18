<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Migration Wizard — Import concurrent & reprise en main (FR-33 / D9).
 *
 * Importe Yoast / Rank Math / AIOSEO / SEOPress : métas, robots (noindex),
 * canonical, focus keyword, OG & Twitter, réglages globaux, schema, robots
 * d'archives, plus les redirections de 6 sources externes (dont le plugin
 * « Redirection » de John Godley).
 *
 * Principes :
 *   - Métas robots / canonical / focus kw / pillar : COPIÉES vers les clés _hts_*
 *   - Redirections : INSÉRÉES dans la table hts_redirects (origin = 'import')
 *   - Les données du plugin d'origine ne sont JAMAIS modifiées ni supprimées
 *   - Une valeur HTS déjà posée n'est jamais écrasée (import idempotent)
 *   - 100 % local : ce module ne fait AUCUN appel réseau sortant
 *
 * L'écran vit dans admin/partials/migration-wizard.php ; la sous-page est
 * déclarée par le loader (slug `htsfree-migration-wizard`). Ce module n'enregistre
 * aucune page : il n'expose que les handlers AJAX et les notices.
 *
 * @package HackTheSEO
 */

class HTSFree_Migration_Wizard {

    const OPTION_STATE    = 'htsfree_migration_state';
    const OPTION_BACKUP   = 'htsfree_migration_backup';
    const OPTION_REPORT   = 'htsfree_migration_report';
    const BATCH_SIZE      = 100;
    const NONCE           = 'htsfree_migration_nonce';

    /**
     * v1.1.25 : champs repris d'une autre extension qui restent des COPIES (cible => cle source).
     * Tant que la copie n'est pas retouchee dans ce plugin, un changement fait dans l'extension
     * d'origine la met a jour (voir suivre_source()).
     */
    const META_COPIES     = '_htsfree_copies_import';

    /* ═══════════════════════════════════════════════════
     *  META KEY MAPPING — Competitor → HTS
     * ═══════════════════════════════════════════════════ */

    private static $meta_map = array(
        'rank_math' => array(
            'robots'      => array( 'source' => 'rank_math_robots',           'target' => '_hts_robots_meta',       'type' => 'robots' ),
            'canonical'   => array( 'source' => 'rank_math_canonical_url',    'target' => '_hts_canonical_url',     'type' => 'url' ),
            'focus_kw'    => array( 'source' => 'rank_math_focus_keyword',    'target' => '_hts_focus_keyword',     'type' => 'string' ),
            'pillar'      => array( 'source' => 'rank_math_pillar_content',   'target' => '_hts_pillar',            'type' => 'bool' ),
            'meta_title'  => array( 'source' => 'rank_math_title',            'target' => '_hts_meta_title',        'type' => 'string' ),
            'meta_desc'   => array( 'source' => 'rank_math_description',      'target' => '_hts_meta_description',  'type' => 'string' ),
            'og_title'    => array( 'source' => 'rank_math_facebook_title',   'target' => '_hts_og_title',          'type' => 'string' ),
            'og_desc'     => array( 'source' => 'rank_math_facebook_description', 'target' => '_hts_og_description','type' => 'string' ),
            'og_image'    => array( 'source' => 'rank_math_facebook_image',   'target' => '_hts_og_image',          'type' => 'url' ),
            'tw_title'    => array( 'source' => 'rank_math_twitter_title',    'target' => '_hts_twitter_title',     'type' => 'string' ),
            'tw_desc'     => array( 'source' => 'rank_math_twitter_description','target' => '_hts_twitter_description','type' => 'string' ),
        ),
        'yoast' => array(
            'robots_noindex'  => array( 'source' => '_yoast_wpseo_meta-robots-noindex',  'target' => '_hts_robots_meta',       'type' => 'yoast_robots' ),
            'robots_nofollow' => array( 'source' => '_yoast_wpseo_meta-robots-nofollow', 'target' => '_hts_robots_meta',       'type' => 'yoast_robots' ),
            'canonical'       => array( 'source' => '_yoast_wpseo_canonical',            'target' => '_hts_canonical_url',     'type' => 'url' ),
            'focus_kw'        => array( 'source' => '_yoast_wpseo_focuskw',              'target' => '_hts_focus_keyword',     'type' => 'string' ),
            'pillar'          => array( 'source' => '_yoast_wpseo_is_cornerstone',       'target' => '_hts_pillar',            'type' => 'bool' ),
            'meta_title'      => array( 'source' => '_yoast_wpseo_title',                'target' => '_hts_meta_title',        'type' => 'string' ),
            'meta_desc'       => array( 'source' => '_yoast_wpseo_metadesc',             'target' => '_hts_meta_description',  'type' => 'string' ),
            'og_title'        => array( 'source' => '_yoast_wpseo_opengraph-title',      'target' => '_hts_og_title',          'type' => 'string' ),
            'og_desc'         => array( 'source' => '_yoast_wpseo_opengraph-description','target' => '_hts_og_description',    'type' => 'string' ),
            'og_image'        => array( 'source' => '_yoast_wpseo_opengraph-image',      'target' => '_hts_og_image',          'type' => 'url' ),
            'tw_title'        => array( 'source' => '_yoast_wpseo_twitter-title',        'target' => '_hts_twitter_title',     'type' => 'string' ),
            'tw_desc'         => array( 'source' => '_yoast_wpseo_twitter-description',  'target' => '_hts_twitter_description','type' => 'string' ),
        ),
        'aioseo' => array(
            'canonical'  => array( 'source' => '_aioseo_canonical_url',   'target' => '_hts_canonical_url',     'type' => 'url' ),
            'focus_kw'   => array( 'source' => '_aioseo_keywords',        'target' => '_hts_focus_keyword',     'type' => 'string' ),
            'pillar'     => array( 'source' => '_aioseo_pillar_content',  'target' => '_hts_pillar',            'type' => 'bool' ),
            'meta_title' => array( 'source' => '_aioseo_title',           'target' => '_hts_meta_title',        'type' => 'string' ),
            'meta_desc'  => array( 'source' => '_aioseo_description',     'target' => '_hts_meta_description',  'type' => 'string' ),
            'og_title'   => array( 'source' => '_aioseo_og_title',        'target' => '_hts_og_title',          'type' => 'string' ),
            'og_desc'    => array( 'source' => '_aioseo_og_description',  'target' => '_hts_og_description',    'type' => 'string' ),
        ),
        'seopress' => array(
            'canonical'  => array( 'source' => '_seopress_robots_canonical',    'target' => '_hts_canonical_url',     'type' => 'url' ),
            'focus_kw'   => array( 'source' => '_seopress_analysis_target_kw',  'target' => '_hts_focus_keyword',     'type' => 'string' ),
            'meta_title' => array( 'source' => '_seopress_titles_title',        'target' => '_hts_meta_title',        'type' => 'string' ),
            'meta_desc'  => array( 'source' => '_seopress_titles_desc',         'target' => '_hts_meta_description',  'type' => 'string' ),
            'og_title'   => array( 'source' => '_seopress_social_fb_title',     'target' => '_hts_og_title',          'type' => 'string' ),
            'og_desc'    => array( 'source' => '_seopress_social_fb_desc',      'target' => '_hts_og_description',    'type' => 'string' ),
            'og_image'   => array( 'source' => '_seopress_social_fb_img',       'target' => '_hts_og_image',          'type' => 'url' ),
            // v1.1.24 : titre et description de la carte X (Twitter) saisis dans SEOPress.
            'tw_title'   => array( 'source' => '_seopress_social_twitter_title', 'target' => '_hts_twitter_title',      'type' => 'string' ),
            'tw_desc'    => array( 'source' => '_seopress_social_twitter_desc',  'target' => '_hts_twitter_description','type' => 'string' ),
        ),
    );

    /* ═══════════════════════════════════════════════════
     *  INIT
     * ═══════════════════════════════════════════════════ */

    public function init() {
        // Pas d'add_submenu_page ici : le loader déclare la page `htsfree-migration-wizard`
        // (whitelist FR-1bis, sans entrée de menu permanente) et rend le partial.

        // AJAX handlers
        add_action( 'wp_ajax_htsfree_wizard_detect',           array( $this, 'ajax_detect' ) );
        add_action( 'wp_ajax_htsfree_wizard_import_batch',     array( $this, 'ajax_import_batch' ) );
        add_action( 'wp_ajax_htsfree_wizard_import_redirects', array( $this, 'ajax_import_redirects' ) );
        // Preview dry-run avant import (compte valid/rejected sans insérer)
        add_action( 'wp_ajax_htsfree_wizard_preview_redirects', array( $this, 'ajax_preview_redirects' ) );
        add_action( 'wp_ajax_htsfree_wizard_apply_takeover',   array( $this, 'ajax_apply_takeover' ) );
        add_action( 'wp_ajax_htsfree_wizard_import_globals',   array( $this, 'ajax_import_globals' ) );
        add_action( 'wp_ajax_htsfree_wizard_import_schema',    array( $this, 'ajax_import_schema' ) );
        add_action( 'wp_ajax_htsfree_wizard_deactivate',       array( $this, 'ajax_deactivate_competitor' ) );
        add_action( 'wp_ajax_htsfree_wizard_rollback',         array( $this, 'ajax_rollback' ) );
        // v1.1.19 — reparation, sur clic, des valeurs abimees par un ancien import.
        add_action( 'wp_ajax_htsfree_wizard_repair_imported',  array( $this, 'ajax_repair_imported' ) );
        add_action( 'wp_ajax_htsfree_wizard_repair_undo',      array( $this, 'ajax_repair_undo' ) );

        // Show notice if competitor detected + no migration done
        add_action( 'admin_notices', array( $this, 'maybe_show_notice' ) );

        // v3.32.18 Patch OO Livrable 1.2 — post-import confirmation banner (one-shot)
        add_action( 'admin_notices', array( $this, 'maybe_show_archive_import_confirmation' ) );

        // AJAX: dismiss persistent migration notice (30-day snooze)
        add_action( 'wp_ajax_htsfree_dismiss_migration_notice', array( $this, 'ajax_dismiss_migration_notice' ) );
    }

    /**
     * v3.32.18 Patch OO Livrable 1.2 — Post-import confirmation banner.
     * Shows once after archive_robots settings have been imported from a competitor plugin.
     * Lets the user know they can safely uninstall the competitor.
     */
    public function maybe_show_archive_import_confirmation() {
        $data = get_transient( 'htsfree_archive_robots_imported_notice' );
        if ( ! $data || ! is_array( $data ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;

        // GUIDELINE 11 — meme garde que les autres bandeaux. C'etait le seul
        // des sept a ne pas l'avoir : le transient vit 5 minutes, et TOUT ecran
        // charge dans cette fenetre affichait la confirmation, y compris le
        // tableau de bord, la liste des extensions ou l'edition d'un article.
        // La liste des extensions est admise en plus des ecrans du plugin :
        // le message dit « vous pouvez desinstaller X », c'est la qu'on le fait.
        if ( ! self::sur_ecran_hts( true ) ) return;

        $plugin = $data['plugin'] ?? '';
        $imported = $data['imported'] ?? array();
        $plugin_label = array(
            'yoast' => 'Yoast SEO', 'rank_math' => 'RankMath',
            'aioseo' => 'All in One SEO', 'seopress' => 'SEOPress',
        )[ $plugin ] ?? $plugin;

        $keys_html = '';
        foreach ( $imported as $k ) {
            if ( strpos( $k, 'archive_robots_' ) === 0 ) {
                $clean = str_replace( array( 'archive_robots_', '_noindex', '_index' ), array( '', '', '' ), $k );
                $is_noindex = ( strpos( $k, '_noindex' ) !== false );
                $keys_html .= '<span style="background:' . ( $is_noindex ? '#fee2e2;color:#991b1b' : '#dcfce7;color:#166534' ) . ';padding:2px 8px;border-radius:3px;font-size:11px;font-weight:600;margin-right:6px;">' . esc_html( $clean ) . ' : ' . ( $is_noindex ? 'noindex' : 'index' ) . '</span>';
            }
        }
        if ( ! $keys_html ) {
            delete_transient( 'htsfree_archive_robots_imported_notice' );
            return;
        }

        echo '<div class="notice notice-success is-dismissible" style="border-left-color:#16a34a;">';
        echo '<p><strong>' . sprintf(
            /* translators: %s: the source plugin name (e.g. Yoast SEO). */
            esc_html__( 'Archive SEO settings imported from %s:', 'hack-the-seo' ),
            esc_html( $plugin_label )
        ) . '</strong></p>';
        echo '<p style="margin:6px 0;">' . wp_kses_post( $keys_html ) . '</p>';
        // v1.1.24 : no "safely" when deactivating would drop addresses.
        $risque = self::risque_adresses( $plugin );
        if ( '' !== $risque ) {
            echo '<p style="margin:6px 0 0;color:#475569;">' . esc_html( $risque ) . '</p>';
        } else {
            echo '<p style="margin:6px 0 0;color:#475569;">' . wp_kses(
                sprintf(
                    /* translators: %s: the source plugin name (e.g. Yoast SEO). */
                    __( 'You can safely uninstall <strong>%s</strong>: Hack The SEO now handles the indexing of your archives.', 'hack-the-seo' ),
                    esc_html( $plugin_label )
                ),
                array( 'strong' => array() )
            ) . '</p>';
        }
        echo '</div>';

        delete_transient( 'htsfree_archive_robots_imported_notice' );
    }

    /* ═══════════════════════════════════════════════════
     *  DETECTION (leverages HTS_Compat)
     * ═══════════════════════════════════════════════════ */

    public static function detect_plugins() {
        if ( ! class_exists( 'HTSFree_Compat' ) ) return array();
        return HTSFree_Compat::detect();
    }

    /* ═══════════════════════════════════════════════════
     *  COUNT DATA — Per plugin
     * ═══════════════════════════════════════════════════ */

    public static function count_data( $plugin_slug ) {
        global $wpdb;
        $counts = array();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Migration counts: table names are internal constants ($wpdb->prefix + a hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot read, no core API, object caching not applicable.
        switch ( $plugin_slug ) {

            case 'rank_math':
                $counts['meta_titles']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'rank_math_title' AND meta_value != ''" );
                $counts['meta_descs']   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'rank_math_description' AND meta_value != ''" );
                // Only count posts with actual noindex/nofollow (not default index,follow)
                $counts['robots']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'rank_math_robots' AND meta_value != '' AND (meta_value LIKE '%noindex%' OR meta_value LIKE '%nofollow%')" );
                $counts['canonical']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'rank_math_canonical_url' AND meta_value != ''" );
                $counts['focus_kw']     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'rank_math_focus_keyword' AND meta_value != ''" );
                $counts['pillar']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'rank_math_pillar_content' AND meta_value = 'on'" );
                // Redirections — check if RM table exists
                $rm_table = $wpdb->prefix . 'rank_math_redirections';
                $table_exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s", DB_NAME, $rm_table ) );
                $counts['redirections'] = $table_exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$rm_table}" ) : 0;
                // OG data (read-only, just for display)
                $counts['og_titles']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'rank_math_facebook_title' AND meta_value != ''" );
                break;

            case 'yoast':
                $counts['meta_titles']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_wpseo_title' AND meta_value != ''" );
                $counts['meta_descs']   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_wpseo_metadesc' AND meta_value != ''" );
                $counts['robots']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_wpseo_meta-robots-noindex' AND meta_value = '1'" );
                $counts['canonical']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_wpseo_canonical' AND meta_value != ''" );
                $counts['focus_kw']     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_wpseo_focuskw' AND meta_value != ''" );
                $counts['pillar']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_wpseo_is_cornerstone' AND meta_value = '1'" );
                // Yoast Premium redirections
                $counts['redirections'] = count( self::yoast_premium_plain_redirects() ); // v1.1.18
                // Also check Yoast table
                $yt = $wpdb->prefix . 'yoast_seo_redirects';
                $yt_exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s", DB_NAME, $yt ) );
                if ( $yt_exists ) {
                    $counts['redirections'] += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$yt}" );
                }
                $counts['og_titles'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_wpseo_opengraph-title' AND meta_value != ''" );
                // v1.1.24 : + category titles and descriptions typed in Yoast (option wpseo_taxonomy_meta).
                $termes_yoast = self::import_yoast_termes( '', false );
                $counts['meta_titles'] = (int) ( $counts['meta_titles'] ?? 0 ) + $termes_yoast['wpseo_title'];
                $counts['meta_descs']  = (int) ( $counts['meta_descs'] ?? 0 ) + $termes_yoast['wpseo_desc'];
                break;

            case 'aioseo':
                // AIOSEO uses custom table wp_aioseo_posts
                $at = $wpdb->prefix . 'aioseo_posts';
                $at_exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s", DB_NAME, $at ) );
                if ( $at_exists ) {
                    $counts['meta_titles']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$at} WHERE title IS NOT NULL AND title != ''" );
                    $counts['meta_descs']   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$at} WHERE description IS NOT NULL AND description != ''" );
                    $counts['robots']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$at} WHERE robots_noindex = 1 AND robots_default = 0" ); // v1.1.24 : AIOSEO only reads robots_noindex when « use default settings » is unchecked
                    $counts['canonical']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$at} WHERE canonical_url IS NOT NULL AND canonical_url != ''" );
                    // v1.1.24 : AIOSEO 4 keeps the focus keyphrase, the pillar flag and the social fields in
                    // its own table. Read only in post meta, they were counted as zero and never taken over.
                    $counts['focus_kw']     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$at} WHERE keyphrases LIKE '%\"keyphrase\":\"_%'" );
                    $counts['pillar']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$at} WHERE pillar_content = 1" );
                    $counts['og_titles']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$at} WHERE ( og_title IS NOT NULL AND og_title != '' ) OR ( og_description IS NOT NULL AND og_description != '' ) OR ( og_image_custom_url IS NOT NULL AND og_image_custom_url != '' ) OR ( twitter_title IS NOT NULL AND twitter_title != '' ) OR ( twitter_description IS NOT NULL AND twitter_description != '' )" );
                } else {
                    // Fallback to postmeta
                    $counts['meta_titles']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aioseo_title' AND meta_value != ''" );
                    $counts['meta_descs']   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aioseo_description' AND meta_value != ''" );
                    $counts['robots']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aioseo_noindex' AND meta_value = '1'" );
                    $counts['canonical']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aioseo_canonical_url' AND meta_value != ''" );
                }
                if ( ! $at_exists ) {
                    $counts['focus_kw']     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aioseo_keywords' AND meta_value != ''" );
                    $counts['pillar']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aioseo_pillar_content' AND meta_value = '1'" );
                }
                $art = $wpdb->prefix . 'aioseo_redirects';
                $art_exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s", DB_NAME, $art ) );
                $counts['redirections'] = $art_exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$art}" ) : 0;
                if ( ! $at_exists ) {
                    $counts['og_titles'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aioseo_og_title' AND meta_value != ''" );
                }
                break;

            case 'seopress':
                $counts['meta_titles']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_seopress_titles_title' AND meta_value != ''" );
                $counts['meta_descs']   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_seopress_titles_desc' AND meta_value != ''" );
                $counts['robots']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_seopress_robots_index' AND meta_value = 'yes'" );
                $counts['canonical']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_seopress_robots_canonical' AND meta_value != ''" );
                $counts['focus_kw']     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_seopress_analysis_target_kw' AND meta_value != ''" );
                $counts['pillar']       = 0;
                // v1.1.18 (report du payant 4.1.267, ECR-03) : ce zero etait ecrit en dur.
                // L'ecran annoncait « aucune redirection » a un client qui en avait deux cents,
                // puis proposait de desactiver SEOPress. On ne compte que ce que l'import saura
                // reprendre : ni motif regex, ni regle conditionnee a la connexion.
                $counts['redirections'] = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->posts} p
                     INNER JOIN {$wpdb->postmeta} en ON en.post_id = p.ID AND en.meta_key = '_seopress_redirections_enabled' AND en.meta_value = 'yes'
                     INNER JOIN {$wpdb->postmeta} v  ON v.post_id  = p.ID AND v.meta_key  = '_seopress_redirections_value'  AND v.meta_value != ''
                     LEFT  JOIN {$wpdb->postmeta} rx ON rx.post_id = p.ID AND rx.meta_key = '_seopress_redirections_enabled_regex' AND rx.meta_value = 'yes'
                     LEFT  JOIN {$wpdb->postmeta} ls ON ls.post_id = p.ID AND ls.meta_key = '_seopress_redirections_logged_status' AND ls.meta_value IN ('only_logged_in','only_not_logged_in')
                     WHERE p.post_type = %s AND p.post_status = 'publish' AND rx.meta_id IS NULL AND ls.meta_id IS NULL",
                    'seopress_404'
                ) );
                $counts['og_titles']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_seopress_social_fb_title' AND meta_value != ''" );
                break;

            default:
                $counts = array( 'meta_titles' => 0, 'meta_descs' => 0, 'robots' => 0, 'canonical' => 0, 'focus_kw' => 0, 'pillar' => 0, 'redirections' => 0, 'og_titles' => 0 );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $counts['total_importable'] = ( $counts['robots'] ?? 0 ) + ( $counts['canonical'] ?? 0 )
                                    + ( $counts['focus_kw'] ?? 0 ) + ( $counts['pillar'] ?? 0 )
                                    + ( $counts['redirections'] ?? 0 )
                                    + ( $counts['meta_titles'] ?? 0 ) + ( $counts['meta_descs'] ?? 0 )
                                    + ( $counts['og_titles'] ?? 0 );

        return $counts;
    }

    /* ═══════════════════════════════════════════════════
     *  BACKUP — Before import
     * ═══════════════════════════════════════════════════ */

    public static function create_backup() {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration backup counts: direct reads on core postmeta and the plugin's own hts_redirects table; one-shot, no core API, object caching not applicable.
        $backup = array(
            'timestamp'  => time(),
            'date'       => current_time( 'mysql' ),
            'compat'     => get_option( HTSFree_Compat::OPTION, array() ),
            // v1.1.18 : la reprise en main ecrit la coexistence ; le retour arriere la restaure.
            'coexistence' => get_option( 'htsfree_coexistence', null ),
            'hts_meta'   => array(
                'robots'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_hts_robots_meta'" ),
                'canonical' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_hts_canonical_url' AND meta_value != ''" ),
                'focus_kw'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_hts_focus_keyword' AND meta_value != ''" ),
                'pillar'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_hts_pillar'" ),
            ),
            'redirects_count' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}hts_redirects WHERE origin = 'import'" ),
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        update_option( self::OPTION_BACKUP, $backup );
        return $backup;
    }

    /* ═══════════════════════════════════════════════════
     *  IMPORT — Batch post meta
     * ═══════════════════════════════════════════════════ */

    /**
     * Import a batch of post meta from a competitor plugin.
     *
     * @param string $plugin_slug  rank_math|yoast|aioseo|seopress
     * @param string $data_type    robots|canonical|focus_kw|pillar
     * @param int    $offset       Batch offset
     * @return array               [ 'imported' => int, 'skipped' => int, 'done' => bool ]
     */
    public static function import_meta_batch( $plugin_slug, $data_type, $offset = 0 ) {
        global $wpdb;

        if ( ! isset( self::$meta_map[ $plugin_slug ] ) ) {
            return array( 'imported' => 0, 'skipped' => 0, 'done' => true, 'error' => 'Plugin inconnu' );
        }

        // Special handling: Yoast has 2 separate keys for robots
        if ( $plugin_slug === 'yoast' && $data_type === 'robots' ) {
            return self::import_yoast_robots_batch( $offset );
        }

        // Special handling: AIOSEO custom table for robots
        if ( $plugin_slug === 'aioseo' && $data_type === 'robots' ) {
            return self::import_aioseo_robots_batch( $offset );
        }

        /*
         * v1.1.18 (report du payant 4.1.267, ECR-01) : pour AIOSEO 4, titre, description et
         * adresse canonique vivent dans la table wp_aioseo_posts, celle que le COMPTEUR lit.
         * L'import ne lisait que des metadonnees de contenu : l'ecran promettait « 480 titres »
         * et n'en reprenait aucun (« _aioseo_canonical_url » n'existe dans aucune version 4).
         * Repli sur les metadonnees quand la table est absente, comme le compteur.
         */
        if ( $plugin_slug === 'aioseo'
             && in_array( $data_type, array( 'meta_title', 'meta_desc', 'canonical', 'focus_kw', 'pillar', 'og_title', 'og_desc', 'og_image', 'tw_title', 'tw_desc' ), true )
             && self::table_existe( $wpdb->prefix . 'aioseo_posts' ) ) {
            return self::import_aioseo_table_batch( $data_type, $offset );
        }

        // Special handling: SEOPress robots
        if ( $plugin_slug === 'seopress' && $data_type === 'robots' ) {
            return self::import_seopress_robots_batch( $offset );
        }

        $map_key = $data_type;
        if ( ! isset( self::$meta_map[ $plugin_slug ][ $map_key ] ) ) {
            /* translators: 1: data type, 2: plugin slug. */
            return array( 'imported' => 0, 'skipped' => 0, 'done' => true, 'error' => sprintf( __( 'Type %1$s not supported for %2$s', 'hack-the-seo' ), $data_type, $plugin_slug ) );
        }

        $mapping    = self::$meta_map[ $plugin_slug ][ $map_key ];
        $source_key = $mapping['source'];
        $target_key = $mapping['target'];
        $type       = $mapping['type'];

        // v1.1.24 : Yoast stores a category's title and description in the OPTION wpseo_taxonomy_meta
        // (not in metas): taken over with the first batch, an existing value is never overwritten.
        $termes = array( 'imported' => 0, 'skipped' => 0 );
        if ( 'yoast' === $plugin_slug && 0 === (int) $offset && in_array( $map_key, array( 'meta_title', 'meta_desc' ), true ) ) {
            $termes = self::import_yoast_termes( $map_key, true );
        }

        // Get batch of post IDs that have this source meta
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read on core postmeta for the migration batch; one-shot query, values bound via $wpdb->prepare(), object caching not applicable.
        $post_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = %s AND meta_value != ''
             ORDER BY post_id ASC
             LIMIT %d OFFSET %d",
            $source_key, self::BATCH_SIZE, $offset
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( empty( $post_ids ) ) {
            return array( 'imported' => $termes['imported'], 'skipped' => $termes['skipped'], 'done' => true );
        }

        $imported = $termes['imported'];
        $skipped  = $termes['skipped'];

        foreach ( $post_ids as $post_id ) {
            $post_id = (int) $post_id;

            // Skip if HTS already has a value (don't overwrite)
            $existing = get_post_meta( $post_id, $target_key, true );
            if ( ! empty( $existing ) ) {
                $skipped++;
                continue;
            }

            $value = get_post_meta( $post_id, $source_key, true );
            if ( empty( $value ) ) {
                $skipped++;
                continue;
            }

            // Convert value based on type
            $hts_value = self::convert_meta_value( $value, $type, $plugin_slug );
            if ( $hts_value === null ) {
                $skipped++;
                continue;
            }

            update_post_meta( $post_id, $target_key, wp_slash( $hts_value ) ); // v1.1.19 : update_post_meta retire un niveau d'antislash
            self::marquer_copie( $post_id, $target_key, $source_key ); // v1.1.25
            $imported++;
        }

        $done = count( $post_ids ) < self::BATCH_SIZE;

        return array( 'imported' => $imported, 'skipped' => $skipped, 'done' => $done );
    }

    /**
     * v1.1.24 : Yoast category titles/descriptions (option wpseo_taxonomy_meta). Without $ecrire: counts
     * per field. With $ecrire: writes the term metas, never over an existing value.
     *
     * @param string $map_key 'meta_title' or 'meta_desc'.
     * @param bool   $ecrire
     * @return array
     */
    private static function import_yoast_termes( $map_key, $ecrire ) {
        $yoast = get_option( 'wpseo_taxonomy_meta' );
        if ( ! $ecrire ) {
            $n = array( 'wpseo_title' => 0, 'wpseo_desc' => 0 );
            if ( is_array( $yoast ) ) {
                foreach ( $yoast as $termes ) {
                    foreach ( (array) $termes as $donnees ) {
                        foreach ( $n as $champ => $v ) {
                            if ( is_array( $donnees ) && isset( $donnees[ $champ ] ) && is_string( $donnees[ $champ ] ) && '' !== trim( $donnees[ $champ ] ) ) {
                                $n[ $champ ]++;
                            }
                        }
                    }
                }
            }
            return $n;
        }
        $res = array( 'imported' => 0, 'skipped' => 0 );
        if ( ! is_array( $yoast ) || ! class_exists( 'HTSFree_Meta_Tags' ) || ! method_exists( 'HTSFree_Meta_Tags', 'valeur_yoast_terme' ) ) {
            return $res;
        }
        $champ = 'meta_title' === $map_key ? 'wpseo_title' : 'wpseo_desc';
        $cible = self::$meta_map['yoast'][ $map_key ]['target'];
        foreach ( $yoast as $taxonomy => $termes ) {
            foreach ( (array) $termes as $term_id => $donnees ) {
                if ( ! is_array( $donnees ) || empty( $donnees[ $champ ] ) ) {
                    continue;
                }
                $term = get_term( (int) $term_id, (string) $taxonomy );
                if ( ! ( $term instanceof WP_Term ) || '' !== (string) get_term_meta( $term->term_id, $cible, true ) ) {
                    $res['skipped']++;
                    continue;
                }
                $valeur = self::texte_importe( HTSFree_Meta_Tags::valeur_yoast_terme( $term, $champ ) );
                if ( '' === $valeur ) {
                    $res['skipped']++;
                    continue;
                }
                update_term_meta( $term->term_id, $cible, wp_slash( $valeur ) );
                $res['imported']++;
            }
        }
        return $res;
    }

    /**
     * Convert competitor meta value to HTS format.
     */
    /**
     * Table de passage « slug d'import » → « slug d'offre » (celui des bandeaux
     * d'import de HTS_Redirects, produit par sanitize_title() d'un libellé, donc
     * en tirets). SSOT : c'est le seul endroit où cette correspondance est
     * écrite, et elle sert dans les DEUX sens (nettoyage d'offre après import,
     * et lien profond « Aperçu avant import » du bandeau).
     *
     * @return array<string,string>
     */
    private static function offer_slug_map() {
        // ⚠️ SSOT — cette table DOIT couvrir tout ce que HTS_Redirects détecte
        // réellement (get_active_external_redirect_plugin() +
        // get_all_active_external_redirect_plugins(), slug = sanitize_title du
        // label pour les plugins dédiés, clé en dur pour les suites SEO).
        // Une source détectée mais absente d'ici n'est PAS traduite par
        // normalize_source() : elle rate la liste des sources connues et l'écran
        // répond « Source inconnue » dans un alert() brut (gap M4).
        return array(
            // ── Plugins dédiés (9) — labels côté HTS_Redirects ──
            'redirection_plugin'           => 'redirection-john-godley',
            'safe_redirect_manager'        => 'safe-redirect-manager',
            'simple_301'                   => 'simple-301-redirects',
            'eps_301'                      => '301-redirects-webfactory',
            'quick_301'                    => 'quick-301-redirects',
            '404_to_301'                   => '404-to-301',
            'all_404_redirect_to_homepage' => 'all-404-redirect-to-homepage',
            'permalink_manager'            => 'permalink-manager',
            'custom_permalinks'            => 'custom-permalinks',
            // ── Suites SEO (4) ──
            'rank_math'                    => 'rank-math',
            'yoast'                        => 'yoast-premium',
            'aioseo'                       => 'aioseo-pro',
            'seopress'                     => 'seopress-pro',
        );
        // NB : Pretty Links et ThirstyAffiliates ne figurent PAS ici — ils ont été
        // retirés de la détection (plugins d'affiliation, pas de redirection SEO).
    }

    /**
     * Sources dont la preview ET l'import direct sont implémentés.
     *
     * @return string[] Slugs côté preview.
     */
    private static function preview_supported_sources() {
        return array(
            'redirection_john_godley', 'safe_redirect_manager', 'simple_301', 'eps_301',
            'rank_math', 'yoast_premium', 'aioseo_pro',
        );
    }

    /**
     * Sources détectables, mais dont l'import direct n'est pas implémenté : on le
     * DIT (message + repli CSV) au lieu de laisser croire à un import à 0 règle.
     *
     * @return string[] Slugs côté preview.
     */
    private static function preview_pending_sources() {
        return array(
            'quick_301', '404_to_301', 'all_404_redirect_to_homepage',
            'permalink_manager', 'custom_permalinks', 'seopress_pro',
        );
    }

    /**
     * L'écran sait-il répondre proprement à une preview sur cette source ?
     * Gate du lien profond (?action=preview&source=…) : sans ce test, une source
     * hors périmètre déclencherait un alert() « Source inconnue » au visage de
     * l'utilisateur. Accepte les trois vocabulaires (offre / import / preview).
     *
     * @param  string $source Slug d'offre, d'import ou de preview.
     * @return bool
     */
    public static function is_previewable_source( $source ) {
        $source = self::normalize_preview_source( (string) $source );
        return in_array( $source, self::preview_supported_sources(), true )
            || in_array( $source, self::preview_pending_sources(), true );
    }

    /**
     * Ramène n'importe quel slug de source (import, offre en tirets, ou déjà
     * preview) vers le vocabulaire de l'import. Trois vocabulaires coexistent
     * dans le code d'origine pour les MÊMES sources : cette fonction est le
     * point unique où ils se rejoignent.
     *
     * @param  string $source Slug d'import, d'offre ou de preview.
     * @return string Slug côté import.
     */
    public static function normalize_source( $source ) {
        $source = (string) $source;
        // Slug d'offre (tirets) → slug d'import.
        $from_offer = array_flip( self::offer_slug_map() );
        if ( isset( $from_offer[ $source ] ) ) {
            return $from_offer[ $source ];
        }
        // Slug de preview → slug d'import.
        $from_preview = array(
            'redirection_john_godley' => 'redirection_plugin',
            'yoast_premium'           => 'yoast',
            'aioseo_pro'              => 'aioseo',
            'seopress_pro'            => 'seopress',
        );
        return $from_preview[ $source ] ?? $source;
    }

    /**
     * Slug d'import → slug attendu par read_external_redirects_for_preview().
     *
     * @param  string $source Slug côté import (ou déjà côté preview).
     * @return string Slug côté preview.
     */
    private static function normalize_preview_source( $source ) {
        $map = array(
            'redirection_plugin' => 'redirection_john_godley',
            'yoast'              => 'yoast_premium',
            'aioseo'             => 'aioseo_pro',
            // SEOPress stocke ses redirections en CPT : pas d'import direct.
            // Le mapper ici le range parmi les sources « connues mais non
            // implémentées », qui répondent un message clair au lieu d'une
            // erreur « source inconnue ».
            'seopress'           => 'seopress_pro',
        );
        $source = self::normalize_source( $source );
        return $map[ $source ] ?? $source;
    }

    /**
     * Preview dry-run : compte les redirections importables SANS rien insérer.
     * Endpoint AJAX wp_ajax_htsfree_wizard_preview_redirects. Réutilise
     * validate_redirect_entry(), donc la preview reflète exactement ce que
     * l'import retiendra. Source via $_POST['source'].
     */
    public function ajax_preview_redirects() {
        $this->verify_ajax();

        $source = self::normalize_preview_source( sanitize_text_field( wp_unslash( $_POST['source'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.

        // Sources détectables mais dont l'import direct n'est pas implémenté :
        // on le dit au lieu de laisser croire à un import à 0 règle.
        if ( in_array( $source, self::preview_pending_sources(), true ) ) {
            wp_send_json_success( array(
                'source'           => $source,
                'total'            => 0,
                'valid'            => 0,
                'rejected'         => 0,
                'rejected_details' => array(),
                'sample_valid'     => array(),
                'message'          => __( 'Direct import from this source is not available. Export your redirects as a CSV file, then use the CSV import on the Redirects screen.', 'hack-the-seo' ),
            ) );
        }

        // Sources couvertes par la preview ET par l'import direct.
        if ( ! in_array( $source, self::preview_supported_sources(), true ) ) {
            wp_send_json_error( __( 'Unknown or unsupported source.', 'hack-the-seo' ) );
        }

        $rows = self::read_external_redirects_for_preview( $source );

        $valid             = 0;
        $rejected          = 0;
        $rejected_details  = array();
        $sample_valid      = array();
        foreach ( $rows as $row ) {
            $check = self::validate_redirect_entry( $row['source'], $row['target'] );
            if ( $check['valid'] ) {
                $valid++;
                if ( count( $sample_valid ) < 10 ) $sample_valid[] = $row;
            } else {
                $rejected++;
                if ( count( $rejected_details ) < 50 ) {
                    $rejected_details[] = array_merge( $row, array( 'reason' => $check['reason'] ) );
                }
            }
        }

        wp_send_json_success( array(
            'source'           => $source,
            'total'            => count( $rows ),
            'valid'            => $valid,
            'rejected'         => $rejected,
            'rejected_details' => $rejected_details,
            'sample_valid'     => $sample_valid,
        ) );
    }

    /**
     * v3.32.10 Patch U — Lit les redirections d'un plugin externe pour la preview
     * (ajax_preview_redirects). Réplique la logique de lecture des fonctions
     * import_redirections_* sans dupliquer la partie INSERT.
     * LIMIT 1000 par sécurité (preview = échantillonnage UI).
     *
     * @return array<array{source: string, target: string}>
     */
    private static function read_external_redirects_for_preview( $source ) {
        global $wpdb;
        $rows = array();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Migration preview: table names are internal constants ($wpdb->prefix + a hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot read, no core API, object caching not applicable.
        switch ( $source ) {
            case 'redirection_john_godley':
                $rd = $wpdb->prefix . 'redirection_items';
                if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $rd ) ) === $rd ) {
                    $raw = $wpdb->get_results( "SELECT * FROM {$rd} WHERE status='enabled' LIMIT 1000" );
                    foreach ( $raw as $r ) {
                        if ( ( $r->action_type ?? '' ) !== 'url' ) continue;
                        $src_url = '/' . ltrim( $r->url, '/' );
                        $tgt = $r->action_data;
                        if ( substr( $tgt, 0, 1 ) === '{' ) {
                            $d = json_decode( $tgt, true );
                            $tgt = $d['url'] ?? '';
                        }
                        $rows[] = array( 'source' => $src_url, 'target' => $tgt );
                    }
                }
                break;

            case 'safe_redirect_manager':
                $posts = $wpdb->get_results( $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE post_type=%s AND post_status='publish' LIMIT 1000",
                    'redirect_rule'
                ) );
                foreach ( $posts as $p ) {
                    $from = get_post_meta( $p->ID, '_redirect_rule_from', true );
                    $to   = get_post_meta( $p->ID, '_redirect_rule_to', true );
                    $rows[] = array( 'source' => '/' . ltrim( (string) $from, '/' ), 'target' => (string) $to );
                }
                break;

            case 'simple_301':
            case 'eps_301':
                // Les deux slugs pointent sur import_redirections_simple_options(),
                // qui lit les DEUX options : la preview doit lire les deux aussi,
                // sinon elle sous-compte ce qui sera réellement importé.
                $simple = get_option( '301_redirects', array() );
                if ( is_array( $simple ) ) {
                    foreach ( $simple as $from => $to ) {
                        $rows[] = array( 'source' => '/' . ltrim( $from, '/' ), 'target' => (string) $to );
                    }
                }
                $eps = get_option( 'eps_301_redirects', array() );
                if ( is_array( $eps ) ) {
                    foreach ( $eps as $rule ) {
                        if ( ! is_array( $rule ) || empty( $rule['url'] ) || empty( $rule['redirect'] ) ) continue;
                        $rows[] = array( 'source' => '/' . ltrim( $rule['url'], '/' ), 'target' => (string) $rule['redirect'] );
                    }
                }
                break;

            case 'rank_math':
                $rm_table = $wpdb->prefix . 'rank_math_redirections';
                $table_exists = $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
                    DB_NAME, $rm_table
                ) );
                if ( $table_exists ) {
                    $raw = $wpdb->get_results( "SELECT id, sources, url_to FROM {$rm_table} ORDER BY id ASC LIMIT 1000" );
                    foreach ( $raw as $row ) {
                        $sources = json_decode( $row->sources, true );
                        if ( ! is_array( $sources ) ) $sources = maybe_unserialize( $row->sources );
                        if ( ! is_array( $sources ) ) continue;
                        foreach ( $sources as $s ) {
                            $pattern = isset( $s['pattern'] ) ? (string) $s['pattern'] : '';
                            if ( $pattern === '' ) continue;
                            $rows[] = array(
                                'source' => '/' . ltrim( $pattern, '/' ),
                                'target' => (string) $row->url_to,
                            );
                            if ( count( $rows ) >= 1000 ) break 2;
                        }
                    }
                }
                break;

            case 'yoast_premium':
                foreach ( self::yoast_premium_plain_redirects() as $r ) { // v1.1.18
                    $rows[] = array(
                        'source' => '/' . ltrim( $r['origin'], '/' ),
                        'target' => $r['url'],
                    );
                    if ( count( $rows ) >= 1000 ) break;
                }
                if ( count( $rows ) < 1000 ) {
                    $yt = $wpdb->prefix . 'yoast_seo_redirects';
                    $yt_exists = $wpdb->get_var( $wpdb->prepare(
                        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
                        DB_NAME, $yt
                    ) );
                    if ( $yt_exists ) {
                        $limit = 1000 - count( $rows );
                        $raw = $wpdb->get_results( $wpdb->prepare( "SELECT old_url, new_url FROM {$yt} LIMIT %d", $limit ) );
                        foreach ( $raw as $row ) {
                            $old = isset( $row->old_url ) ? (string) $row->old_url : '';
                            if ( $old === '' ) continue;
                            $rows[] = array(
                                'source' => '/' . ltrim( $old, '/' ),
                                'target' => isset( $row->new_url ) ? (string) $row->new_url : '',
                            );
                        }
                    }
                }
                break;

            case 'aioseo_pro':
                $aio_table = $wpdb->prefix . 'aioseo_redirects';
                $table_exists = $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
                    DB_NAME, $aio_table
                ) );
                if ( $table_exists ) {
                    $raw = $wpdb->get_results( "SELECT source_url, target_url FROM {$aio_table} ORDER BY id ASC LIMIT 1000" );
                    foreach ( $raw as $row ) {
                        $src_url = isset( $row->source_url ) ? (string) $row->source_url : '';
                        if ( $src_url === '' ) continue;
                        $rows[] = array(
                            'source' => '/' . ltrim( $src_url, '/' ),
                            'target' => isset( $row->target_url ) ? (string) $row->target_url : '',
                        );
                    }
                }
                break;
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return $rows;
    }

    /**
     * v3.32.6 — Validate redirect entry before insert.
     * Refuse sources orphelines, targets invalides, loops source=target.
     */
    private static function validate_redirect_entry( $source, $target ) {
        $source_clean = trim( (string) $source );
        if ( $source_clean === '' || $source_clean === '/' || $source_clean === '//' ) {
            return array( 'valid' => false, 'reason' => 'source_root_or_empty' );
        }
        $target_clean = trim( (string) $target );
        if ( $target_clean === '' ) {
            return array( 'valid' => false, 'reason' => 'target_empty' );
        }
        if ( strpos( $target_clean, 'http' ) === 0 ) {
            $parsed = wp_parse_url( $target_clean );
            $host = $parsed['host'] ?? '';
            if ( $host === '' || strpos( $host, '.' ) === false ) {
                return array( 'valid' => false, 'reason' => 'target_invalid_host' );
            }
        }
        if ( $source_clean === $target_clean ) {
            return array( 'valid' => false, 'reason' => 'source_equals_target' );
        }
        // v1.1.24 : same comparison as the redirect engine (normalized path, site address, trailing
        // slash): « /a » to « https://site/a/ » is a rule to itself.
        if ( self::cible_meme_page_que_source( $source_clean, $target_clean ) ) {
            return array( 'valid' => false, 'reason' => 'source_equals_target' );
        }
        return array( 'valid' => true, 'reason' => '' );
    }

    /**
     * v1.1.24 : does the target point to the same address as the source, on this site? Site host (up to
     * « www. »), path normalized like the redirect engine. A regex pattern is not compared; a target on
     * another site is never the same.
     *
     * @param string $source
     * @param string $target
     * @return bool
     */
    private static function cible_meme_page_que_source( $source, $target ) {
        if ( preg_match( '/[\^\$\*\+\?\(\)\[\]\{\}\|\\\\]/', (string) $source ) ) return false;
        $hote_cible = wp_parse_url( (string) $target, PHP_URL_HOST );
        if ( ! empty( $hote_cible ) ) {
            $hote_site = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
            $sans_www  = function ( $h ) { return preg_replace( '#^www\.#', '', strtolower( (string) $h ) ); };
            if ( empty( $hote_site ) || $sans_www( $hote_cible ) !== $sans_www( $hote_site ) ) return false;
        }
        $chemin_cible = wp_parse_url( (string) $target, PHP_URL_PATH );
        if ( ! empty( $hote_cible ) && ( null === $chemin_cible || '' === $chemin_cible ) ) $chemin_cible = '/';
        if ( null === $chemin_cible || false === $chemin_cible ) $chemin_cible = (string) $target;
        if ( class_exists( 'HTSFree_Redirects' ) && method_exists( 'HTSFree_Redirects', 'normalize_url' ) ) {
            return HTSFree_Redirects::normalize_url( $source ) === HTSFree_Redirects::normalize_url( $chemin_cible );
        }
        $n = function ( $u ) {
            $p = wp_parse_url( (string) $u, PHP_URL_PATH );
            return trailingslashit( strtolower( rawurldecode( (string) ( $p ? $p : $u ) ) ) );
        };
        return $n( $source ) === $n( $chemin_cible );
    }

    /**
     * v1.1.19 — Texte repris d'une autre extension SEO : le meme nettoyage
     * que sanitize_text_field() (UTF-8 valide, balises retirees, sauts de ligne et espaces resserres),
     * SAUF la suppression des sequences « %xx ». sanitize_text_field() les efface, ce qui detruisait
     * les variables des titres : « %%category%% » devenait « %tegory%% », « %date% » devenait « te% ».
     * La sortie reste echappee a l'affichage, garder les « % » est sans risque.
     */
    public static function texte_importe( $value ) {
        $filtre = wp_check_invalid_utf8( (string) $value );
        if ( strpos( $filtre, '<' ) !== false ) {
            $filtre = wp_pre_kses_less_than( $filtre );
            $filtre = wp_strip_all_tags( $filtre, false );
            $filtre = str_replace( "<\n", "&lt;\n", $filtre );
        }
        $filtre = preg_replace( '/[\r\n\t ]+/', ' ', $filtre );
        return trim( (string) $filtre );
    }

    /**
     * v1.1.19 — Adresse reprise (canonique, image de partage) :
     * esc_url_raw(), qui garde les « %C3%A9 » d'une adresse accentuee (« /caf%C3%A9/ » devenait « /caf/ »).
     */
    public static function adresse_importee( $value ) {
        return esc_url_raw( trim( (string) $value ) );
    }

    /**
     * v1.1.19 — Repare les valeurs abimees par un import d'avant la 1.1.19,
     * SANS rien deviner : une valeur n'est corrigee que si elle est EXACTEMENT la forme abimee
     * (sanitize_text_field) de la valeur de l'autre extension encore en base, et que cette forme
     * differe de la bonne. Une valeur retouchee depuis l'import ne correspond plus : pas touchee.
     *
     * @param bool $appliquer false = liste seulement (aucune ecriture), true = corrige.
     * @return array { total, corriges, lignes[] (200 premieres) }
     */
    public static function reparer_valeurs_importees( $appliquer = false ) {
        global $wpdb;
        $lignes   = array();
        $total    = 0;
        $corriges = 0;
        $sauve    = array();
        $voir     = function ( $objet, $cle, $source, $avant, $apres ) use ( &$lignes, &$total ) {
            $total++;
            if ( count( $lignes ) < 200 ) {
                $lignes[] = array( 'objet' => $objet, 'cle' => $cle, 'source' => $source, 'avant' => $avant, 'apres' => $apres );
            }
        };
        $bonne = function ( $valeur, $type ) {
            return 'url' === $type ? self::adresse_importee( $valeur ) : self::texte_importe( $valeur );
        };
        $pourcent = '%' . $wpdb->esc_like( '%' ) . '%';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off repair scan on core postmeta and the AIOSEO table; the table names come from $wpdb and fixed column names, every value is bound via $wpdb->prepare().
        // 1. Metas de contenu.
        $vus = array();
        foreach ( self::$meta_map as $map ) {
            foreach ( $map as $m ) {
                if ( ! in_array( $m['type'], array( 'string', 'url' ), true ) ) {
                    continue;
                }
                $k = $m['source'] . '>' . $m['target'];
                if ( isset( $vus[ $k ] ) ) {
                    continue;
                }
                $vus[ $k ] = true;
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT h.post_id, h.meta_value AS hts, s.meta_value AS src
                     FROM {$wpdb->postmeta} h
                     JOIN {$wpdb->postmeta} s ON s.post_id = h.post_id AND s.meta_key = %s
                     WHERE h.meta_key = %s AND s.meta_value LIKE %s
                     LIMIT 5000",
                    $m['source'], $m['target'], $pourcent
                ) );
                foreach ( (array) $rows as $r ) {
                    $abimee = sanitize_text_field( (string) $r->src );
                    $juste  = $bonne( (string) $r->src, $m['type'] );
                    if ( (string) $r->hts !== $abimee || $abimee === $juste || '' === $juste ) {
                        continue;
                    }
                    $voir( '#' . (int) $r->post_id, $m['target'], $m['source'], (string) $r->hts, $juste );
                    if ( $appliquer && update_post_meta( (int) $r->post_id, $m['target'], wp_slash( $juste ), wp_slash( (string) $r->hts ) )
                        && (string) get_post_meta( (int) $r->post_id, $m['target'], true ) === $juste ) {
                        $corriges++;
                        $sauve[] = array( (int) $r->post_id, $m['target'], (string) $r->hts, $juste );
                    }
                }
            }
        }

        // 2. AIOSEO 4 : table wp_aioseo_posts.
        $at = $wpdb->prefix . 'aioseo_posts';
        if ( self::table_existe( $at ) ) {
            $colonnes = array(
                'title'         => array( '_hts_meta_title', 'string' ),
                'description'   => array( '_hts_meta_description', 'string' ),
                'canonical_url' => array( '_hts_canonical_url', 'url' ),
            );
            foreach ( $colonnes as $col => $cible ) {
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $col is one of the three fixed AIOSEO column names listed just above, never user input.
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT a.post_id, a.{$col} AS src, h.meta_value AS hts FROM {$at} a
                     JOIN {$wpdb->postmeta} h ON h.post_id = a.post_id AND h.meta_key = %s
                     WHERE a.{$col} LIKE %s LIMIT 5000",
                    $cible[0], $pourcent
                ) );
                foreach ( (array) $rows as $r ) {
                    $abimee = sanitize_text_field( (string) $r->src );
                    $juste  = $bonne( (string) $r->src, $cible[1] );
                    if ( (string) $r->hts !== $abimee || $abimee === $juste || '' === $juste ) {
                        continue;
                    }
                    $voir( '#' . (int) $r->post_id, $cible[0], 'aioseo_posts.' . $col, (string) $r->hts, $juste );
                    if ( $appliquer && update_post_meta( (int) $r->post_id, $cible[0], wp_slash( $juste ), wp_slash( (string) $r->hts ) )
                        && (string) get_post_meta( (int) $r->post_id, $cible[0], true ) === $juste ) {
                        $corriges++;
                        $sauve[] = array( (int) $r->post_id, $cible[0], (string) $r->hts, $juste );
                    }
                }
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // 3. Titre et description de l'accueil.
        $rm     = (array) get_option( 'rank-math-options-titles', array() );
        $yo     = (array) get_option( 'wpseo_titles', array() );
        $sp     = (array) get_option( 'seopress_titles_option_name', array() );
        $ai_raw = get_option( 'aioseo_options', '' );
        $ai     = is_string( $ai_raw ) ? (array) json_decode( $ai_raw, true ) : (array) $ai_raw;
        $sources = array(
            'htsfree_home_title'       => array(
                'rank-math homepage_title'      => $rm['homepage_title'] ?? '',
                'wpseo_titles title-home-wpseo' => $yo['title-home-wpseo'] ?? '',
                'seopress home_site_title'      => $sp['seopress_titles_home_site_title'] ?? '',
                'aioseo siteTitle'              => $ai['searchAppearance']['global']['siteTitle'] ?? '',
            ),
            'htsfree_home_description' => array(
                'rank-math homepage_description'   => $rm['homepage_description'] ?? '',
                'wpseo_titles metadesc-home-wpseo' => $yo['metadesc-home-wpseo'] ?? '',
            ),
        );
        foreach ( $sources as $option => $candidates ) {
            $actuelle = (string) get_option( $option, '' );
            if ( '' === $actuelle ) {
                continue;
            }
            foreach ( $candidates as $nom => $src ) {
                if ( ! is_string( $src ) || false === strpos( $src, '%' ) ) {
                    continue;
                }
                $abimee = sanitize_text_field( $src );
                $juste  = self::texte_importe( $src );
                if ( $actuelle !== $abimee || $abimee === $juste || '' === $juste ) {
                    continue;
                }
                $voir( '-', $option, $nom, $actuelle, $juste );
                if ( $appliquer ) {
                    update_option( $option, $juste );
                    if ( (string) get_option( $option, '' ) === $juste ) {
                        $corriges++;
                        $sauve[] = array( 0, $option, $actuelle, $juste );
                    }
                }
                break;
            }
        }

        if ( $appliquer && $corriges ) {
            $trace   = (array) get_option( 'htsfree_import_repair_backup', array() );
            $trace[] = array( 'date' => current_time( 'mysql' ), 'valeurs' => array_slice( $sauve, 0, 2000 ) );
            update_option( 'htsfree_import_repair_backup', array_slice( $trace, -5 ), false );
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( sprintf( 'SEO import: %d value(s) damaged by an earlier import repaired (title variables, accented URLs)', $corriges ), 'success', 'migration' );
            }
        }
        return array( 'total' => $total, 'corriges' => $corriges, 'lignes' => $lignes );
    }

    /** v1.1.19 — marque de la reparation automatique (une seule passe par site, autoloadee : zero requete ensuite). */
    const REPARATION_AUTO = 'htsfree_import_repair_auto';

    /**
     * v1.1.19 — Reparation AUTOMATIQUE, une fois par site, par une tache
     * planifiee. Sure parce qu'elle ne devine rien (voir reparer_valeurs_importees()). La marque est
     * posee AVANT de reparer : jamais de seconde passe. Anciennes valeurs gardees, retour arriere
     * depuis l'assistant d'import.
     */
    public static function reparation_automatique() {
        if ( false !== get_option( self::REPARATION_AUTO, false ) ) {
            return;
        }
        add_option( self::REPARATION_AUTO, array( 'date' => current_time( 'mysql' ), 'etat' => 'en_cours' ), '', 'yes' );
        $r = self::reparer_valeurs_importees( true );
        update_option( self::REPARATION_AUTO, array( 'date' => current_time( 'mysql' ), 'etat' => 'fait', 'total' => (int) $r['total'], 'corriges' => (int) $r['corriges'] ), true );
    }

    /**
     * v1.1.19 — Revient aux valeurs d'avant la derniere reparation. Une valeur n'est remise que si elle
     * vaut encore la valeur reparee : une retouche faite depuis n'est jamais ecrasee.
     *
     * @return array { remises, gardees }
     */
    public static function annuler_derniere_reparation() {
        $trace = (array) get_option( 'htsfree_import_repair_backup', array() );
        if ( empty( $trace ) ) {
            return array( 'remises' => 0, 'gardees' => 0 );
        }
        $i       = count( $trace ) - 1;
        $remises = 0;
        $gardees = 0;
        foreach ( (array) $trace[ $i ]['valeurs'] as $v ) {
            if ( ! isset( $v[3] ) ) {
                ++$gardees;
                continue;
            }
            list( $pid, $cle, $avant, $apres ) = $v;
            if ( $pid > 0 ) {
                $ok = (string) get_post_meta( (int) $pid, $cle, true ) === (string) $apres
                    && update_post_meta( (int) $pid, $cle, wp_slash( (string) $avant ), wp_slash( (string) $apres ) );
            } else {
                $ok = 0 === strpos( $cle, 'htsfree_' ) && (string) get_option( $cle, '' ) === (string) $apres && update_option( $cle, $avant );
            }
            if ( $ok ) {
                ++$remises;
            } else {
                ++$gardees;
            }
        }
        $trace[ $i ]['annulee'] = current_time( 'mysql' );
        update_option( 'htsfree_import_repair_backup', $trace, false );
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'SEO import: repair undone at the site owner request, %d value(s) restored, %d left (changed since)', $remises, $gardees ), 'info', 'migration' );
        }
        return array( 'remises' => $remises, 'gardees' => $gardees );
    }

    /* ═══════════════════════════════════════════════════
     *  v1.1.25 — SUIVI DES VALEURS REPRISES
     *
     *  L'assistant recopie titre, description et textes de partage d'une autre extension.
     *  Ensuite, ce plugin lisait toujours SA copie en premier : un titre modifie dans Yoast
     *  (ou Rank Math, SEOPress, AIOSEO) n'apparaissait plus sur la page tant qu'on ne le
     *  ressaisissait pas ici. Desormais une copie suit l'original jusqu'a ce qu'on la
     *  retouche dans ce plugin : la saisie faite ici reste prioritaire.
     * ═══════════════════════════════════════════════════ */

    /**
     * Cles sources suivies => cle de ce plugin. Textes seulement (titre, description, partage).
     *
     * @return array
     */
    public static function champs_suivis() {
        static $carte = null;
        if ( null !== $carte ) {
            return $carte;
        }
        $carte = array();
        foreach ( self::$meta_map as $champs ) {
            foreach ( array( 'meta_title', 'meta_desc', 'og_title', 'og_desc', 'tw_title', 'tw_desc' ) as $type ) {
                if ( isset( $champs[ $type ] ) ) {
                    $carte[ $champs[ $type ]['source'] ] = $champs[ $type ]['target'];
                }
            }
        }
        // AIOSEO 4 recopie aussi ses textes de carte X dans ces metadonnees.
        $carte['_aioseo_twitter_title']       = '_hts_twitter_title';
        $carte['_aioseo_twitter_description'] = '_hts_twitter_description';
        return $carte;
    }

    /** Accroches posees a chaque requete (une extension peut enregistrer hors administration). */
    public static function suivre_les_sources() {
        add_action( 'added_post_meta',  array( __CLASS__, 'source_ajoutee' ), 10, 4 );
        add_action( 'update_post_meta', array( __CLASS__, 'source_modifiee' ), 10, 4 );
        add_action( 'delete_post_meta', array( __CLASS__, 'source_effacee' ), 10, 4 );
    }

    /** @internal */
    public static function source_ajoutee( $meta_id, $post_id, $meta_key, $meta_value ) {
        self::suivre_source( $post_id, $meta_key, '', $meta_value );
    }

    /** @internal Appelee AVANT l'ecriture : get_post_meta() rend encore l'ancienne valeur. */
    public static function source_modifiee( $meta_id, $post_id, $meta_key, $meta_value ) {
        if ( ! is_string( $meta_key ) || ! isset( self::champs_suivis()[ $meta_key ] ) ) {
            return;
        }
        self::suivre_source( $post_id, $meta_key, get_post_meta( (int) $post_id, $meta_key, true ), $meta_value );
    }

    /** @internal Appelee AVANT l'effacement. */
    public static function source_effacee( $meta_ids, $post_id, $meta_key, $meta_value ) {
        if ( ! is_string( $meta_key ) || ! isset( self::champs_suivis()[ $meta_key ] ) ) {
            return;
        }
        self::suivre_source( $post_id, $meta_key, get_post_meta( (int) $post_id, $meta_key, true ), '' );
    }

    /**
     * Met la copie a jour si elle suit encore l'original.
     *
     * Une copie suit l'original si l'import l'a marquee comme telle, ou, pour un import fait
     * avant la 1.1.25 (sans marque), si elle est encore identique a l'ancienne valeur source.
     * Une valeur saisie dans ce plugin ne bouge jamais.
     */
    private static function suivre_source( $post_id, $meta_key, $ancienne, $nouvelle ) {
        $carte = self::champs_suivis();
        if ( ! is_string( $meta_key ) || ! isset( $carte[ $meta_key ] ) ) {
            return;
        }
        $post_id = (int) $post_id;
        if ( $post_id <= 0 || wp_is_post_revision( $post_id ) ) {
            return;
        }
        $cible  = $carte[ $meta_key ];
        $copies = get_post_meta( $post_id, self::META_COPIES, true );
        if ( ! is_array( $copies ) ) {
            $copies = array();
        }
        $actuelle = (string) get_post_meta( $post_id, $cible, true );

        if ( ! isset( $copies[ $cible ] ) || $copies[ $cible ] !== $meta_key ) {
            if ( isset( $copies[ $cible ] ) ) {
                return; // Copie d'une autre extension : elle suit celle-la.
            }
            $ancienne = is_scalar( $ancienne ) ? self::texte_importe( (string) $ancienne ) : '';
            if ( '' === $actuelle || '' === $ancienne || $actuelle !== $ancienne ) {
                return; // Saisie propre a ce plugin, ou rien a suivre.
            }
            $copies[ $cible ] = $meta_key;
            update_post_meta( $post_id, self::META_COPIES, $copies );
        }

        $nouvelle = is_scalar( $nouvelle ) ? self::texte_importe( (string) $nouvelle ) : '';
        if ( $nouvelle === $actuelle ) {
            return;
        }
        if ( '' === $nouvelle ) {
            delete_post_meta( $post_id, $cible );
        } else {
            update_post_meta( $post_id, $cible, wp_slash( $nouvelle ) );
        }
    }

    /** Marque une valeur que l'assistant vient de recopier. */
    private static function marquer_copie( $post_id, $cible, $source ) {
        if ( ! in_array( $cible, self::champs_suivis(), true ) ) {
            return;
        }
        $copies = get_post_meta( (int) $post_id, self::META_COPIES, true );
        if ( ! is_array( $copies ) ) {
            $copies = array();
        }
        $copies[ $cible ] = $source;
        update_post_meta( (int) $post_id, self::META_COPIES, $copies );
    }

    /**
     * La valeur vient d'etre saisie dans ce plugin : elle ne suit plus l'autre extension.
     *
     * @param int    $post_id Contenu.
     * @param string $cible   Cle de ce plugin (_hts_meta_title, ...).
     */
    public static function oublier_copie( $post_id, $cible ) {
        $copies = get_post_meta( (int) $post_id, self::META_COPIES, true );
        if ( ! is_array( $copies ) || ! isset( $copies[ $cible ] ) ) {
            return;
        }
        unset( $copies[ $cible ] );
        if ( empty( $copies ) ) {
            delete_post_meta( (int) $post_id, self::META_COPIES );
        } else {
            update_post_meta( (int) $post_id, self::META_COPIES, $copies );
        }
    }

    private static function convert_meta_value( $value, $type, $plugin_slug ) {
        switch ( $type ) {
            case 'string':
                return self::texte_importe( $value );

            case 'url':
                $url = self::adresse_importee( $value );
                return '' === $url ? null : $url;

            case 'bool':
                return ( $value === 'on' || $value === '1' || $value === 1 ) ? '1' : null;

            case 'robots':
                // Rank Math stores robots as serialized array: a:2:{i:0;s:5:"index";i:1;s:6:"follow";}
                $arr = maybe_unserialize( $value );
                if ( is_array( $arr ) ) {
                    // Convert RM format to HTS format (array)
                    $noindex  = in_array( 'noindex', $arr, true );
                    $nofollow = in_array( 'nofollow', $arr, true );
                    if ( ! $noindex && ! $nofollow ) return null; // Default = index,follow → nothing to store
                    $hts_val = array();
                    if ( $noindex )  $hts_val[] = 'noindex';
                    if ( $nofollow ) $hts_val[] = 'nofollow';
                    return $hts_val;
                }
                // If it's already a string like "noindex,nofollow" → convert to array
                if ( is_string( $value ) && ( strpos( $value, 'noindex' ) !== false || strpos( $value, 'nofollow' ) !== false ) ) {
                    return array_filter( array_map( 'trim', explode( ',', $value ) ) );
                }
                return null;

            default:
                return self::texte_importe( $value );
        }
    }

    /**
     * Yoast robots: 2 separate meta keys → 1 HTS meta
     */
    /**
     * v1.1.18 : la table existe-t-elle ?
     *
     * @param string $table Nom complet, prefixe compris.
     * @return bool
     */
    private static function table_existe( $table ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lecture ponctuelle du schema, pendant l'import.
        return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    }

    /**
     * v1.1.18 (report du payant 4.1.267, ECR-01) : titre, description et canonique depuis
     * la table d'AIOSEO. Meme pagination et meme garde de non-ecrasement que les robots.
     *
     * @param string $data_type meta_title | meta_desc | canonical
     * @param int    $offset    Decalage.
     * @return array
     */
    private static function import_aioseo_table_batch( $data_type, $offset ) {
        global $wpdb;
        $at       = $wpdb->prefix . 'aioseo_posts';
        $colonnes = array(
            'meta_title' => array( 'title', '_hts_meta_title' ),
            'meta_desc'  => array( 'description', '_hts_meta_description' ),
            'canonical'  => array( 'canonical_url', '_hts_canonical_url' ),
            // v1.1.24 : the table also carries these; they were read in post meta only, where AIOSEO 4
            // does not always write them.
            'focus_kw'   => array( 'keyphrases', '_hts_focus_keyword' ),
            'pillar'     => array( 'pillar_content', '_hts_pillar' ),
            'og_title'   => array( 'og_title', '_hts_og_title' ),
            'og_desc'    => array( 'og_description', '_hts_og_description' ),
            'og_image'   => array( 'og_image_custom_url', '_hts_og_image' ),
            'tw_title'   => array( 'twitter_title', '_hts_twitter_title' ),
            'tw_desc'    => array( 'twitter_description', '_hts_twitter_description' ),
        );
        if ( ! isset( $colonnes[ $data_type ] ) ) {
            return array( 'imported' => 0, 'skipped' => 0, 'done' => true );
        }
        list( $colonne, $cible ) = $colonnes[ $data_type ];

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table d'AIOSEO (prefixe + nom fixe) et colonne tiree de la liste blanche ci-dessus ; valeurs liees par prepare().
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, `{$colonne}` AS valeur FROM {$at}
             WHERE `{$colonne}` IS NOT NULL AND `{$colonne}` != ''
             ORDER BY post_id ASC LIMIT %d OFFSET %d",
            self::BATCH_SIZE, $offset
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( empty( $rows ) ) {
            return array( 'imported' => 0, 'skipped' => 0, 'done' => true );
        }

        $imported = 0;
        $skipped  = 0;
        foreach ( $rows as $row ) {
            $pid = (int) $row->post_id;
            if ( $pid <= 0 ) { $skipped++; continue; }
            // Jamais ecraser une valeur deja saisie dans ce plugin.
            if ( '' !== (string) get_post_meta( $pid, $cible, true ) ) { $skipped++; continue; }
            $valeur = is_string( $row->valeur ) ? trim( $row->valeur ) : '';
            // v1.1.24 : AIOSEO tags (« #post_title #separator_sa #site_title ») are kept as typed. The
            // title and description output has resolved them since 1.1.18; skipping them here left
            // every title built with a tag (the usual case in AIOSEO) behind.
            if ( '' === $valeur ) { $skipped++; continue; }
            if ( 'focus_kw' === $data_type ) {
                // {"focus":{"keyphrase":"…"},"additional":[…]}
                $kp     = json_decode( $valeur, true );
                $valeur = ( is_array( $kp ) && isset( $kp['focus']['keyphrase'] ) && is_string( $kp['focus']['keyphrase'] ) ) ? trim( $kp['focus']['keyphrase'] ) : '';
                if ( '' === $valeur ) { $skipped++; continue; }
            }
            if ( 'pillar' === $data_type ) {
                if ( '1' !== (string) $valeur ) { $skipped++; continue; }
                update_post_meta( $pid, $cible, '1' );
                $imported++;
                continue;
            }
            $valeur = in_array( $data_type, array( 'canonical', 'og_image' ), true ) ? esc_url_raw( $valeur ) : self::texte_importe( $valeur ); // v1.1.19 : garde les variables « %… »
            if ( '' === $valeur ) { $skipped++; continue; }
            update_post_meta( $pid, $cible, wp_slash( $valeur ) ); // v1.1.19 : wp_slash
            // v1.1.25 : AIOSEO recopie ces colonnes dans des metadonnees : la copie les suit.
            $hts_sources_aioseo = array( 'title' => '_aioseo_title', 'description' => '_aioseo_description', 'og_title' => '_aioseo_og_title', 'og_description' => '_aioseo_og_description', 'twitter_title' => '_aioseo_twitter_title', 'twitter_description' => '_aioseo_twitter_description' );
            if ( isset( $hts_sources_aioseo[ $colonne ] ) ) {
                self::marquer_copie( $pid, $cible, $hts_sources_aioseo[ $colonne ] );
            }
            $imported++;
        }
        return array( 'imported' => $imported, 'skipped' => $skipped, 'done' => count( $rows ) < self::BATCH_SIZE );
    }

    private static function import_yoast_robots_batch( $offset ) {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read on core postmeta for the migration batch; one-shot query, values bound via $wpdb->prepare(), object caching not applicable.
        $post_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key IN ('_yoast_wpseo_meta-robots-noindex', '_yoast_wpseo_meta-robots-nofollow')
             AND meta_value = '1'
             ORDER BY post_id ASC
             LIMIT %d OFFSET %d",
            self::BATCH_SIZE, $offset
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( empty( $post_ids ) ) {
            return array( 'imported' => 0, 'skipped' => 0, 'done' => true );
        }

        $imported = 0;
        $skipped  = 0;

        foreach ( $post_ids as $post_id ) {
            $post_id = (int) $post_id;
            $existing = get_post_meta( $post_id, '_hts_robots_meta', true );
            if ( ! empty( $existing ) ) { $skipped++; continue; }

            $noindex  = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) === '1';
            $nofollow = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', true ) === '1';

            if ( ! $noindex && ! $nofollow ) { $skipped++; continue; }

            $vals = array();
            if ( $noindex )  $vals[] = 'noindex';
            if ( $nofollow ) $vals[] = 'nofollow';

            update_post_meta( $post_id, '_hts_robots_meta', $vals );
            $imported++;
        }

        return array( 'imported' => $imported, 'skipped' => $skipped, 'done' => count( $post_ids ) < self::BATCH_SIZE );
    }

    /**
     * AIOSEO robots: custom table wp_aioseo_posts
     */
    private static function import_aioseo_robots_batch( $offset ) {
        global $wpdb;
        $at = $wpdb->prefix . 'aioseo_posts';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- AIOSEO posts table name is an internal constant ($wpdb->prefix + hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot migration read, no core API, object caching not applicable.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, robots_noindex, robots_nofollow FROM {$at}
             WHERE (robots_noindex = 1 OR robots_nofollow = 1) AND robots_default = 0
             ORDER BY post_id ASC LIMIT %d OFFSET %d",
            self::BATCH_SIZE, $offset
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ( empty( $rows ) ) {
            return array( 'imported' => 0, 'skipped' => 0, 'done' => true );
        }

        $imported = 0;
        $skipped  = 0;

        foreach ( $rows as $row ) {
            $pid = (int) $row->post_id;
            $existing = get_post_meta( $pid, '_hts_robots_meta', true );
            if ( ! empty( $existing ) ) { $skipped++; continue; }

            $vals = array();
            if ( $row->robots_noindex )  $vals[] = 'noindex';
            if ( $row->robots_nofollow ) $vals[] = 'nofollow';
            if ( empty( $vals ) ) { $skipped++; continue; }

            update_post_meta( $pid, '_hts_robots_meta', $vals );
            $imported++;
        }

        return array( 'imported' => $imported, 'skipped' => $skipped, 'done' => count( $rows ) < self::BATCH_SIZE );
    }

    /**
     * SEOPress robots: _seopress_robots_index = 'yes' means noindex
     */
    private static function import_seopress_robots_batch( $offset ) {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read on core postmeta for the migration batch; one-shot query, values bound via $wpdb->prepare(), object caching not applicable.
        $post_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key IN ('_seopress_robots_index','_seopress_robots_follow')
             AND meta_value = 'yes'
             ORDER BY post_id ASC LIMIT %d OFFSET %d",
            self::BATCH_SIZE, $offset
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( empty( $post_ids ) ) {
            return array( 'imported' => 0, 'skipped' => 0, 'done' => true );
        }

        $imported = 0;
        $skipped  = 0;

        foreach ( $post_ids as $post_id ) {
            $post_id = (int) $post_id;
            $existing = get_post_meta( $post_id, '_hts_robots_meta', true );
            if ( ! empty( $existing ) ) { $skipped++; continue; }

            $noindex  = get_post_meta( $post_id, '_seopress_robots_index', true ) === 'yes';
            $nofollow = get_post_meta( $post_id, '_seopress_robots_follow', true ) === 'yes';
            if ( ! $noindex && ! $nofollow ) { $skipped++; continue; }

            $vals = array();
            if ( $noindex )  $vals[] = 'noindex';
            if ( $nofollow ) $vals[] = 'nofollow';

            update_post_meta( $post_id, '_hts_robots_meta', $vals );
            $imported++;
        }

        return array( 'imported' => $imported, 'skipped' => $skipped, 'done' => count( $post_ids ) < self::BATCH_SIZE );
    }

    /* ═══════════════════════════════════════════════════
     *  IMPORT — Redirections
     * ═══════════════════════════════════════════════════ */

    public static function import_redirections( $plugin_slug ) {
        // Ensure the redirects table exists before importing
        if ( class_exists( 'HTSFree_Redirects' ) ) {
            HTSFree_Redirects::create_tables();
        }

        // Les bandeaux d'offre de HTS_Redirects passent un slug en tirets :
        // sans cette normalisation, ils tomberaient sur le `default` et
        // importeraient 0 règle en silence.
        $plugin_slug = self::normalize_source( $plugin_slug );

        switch ( $plugin_slug ) {
            case 'rank_math':          $r = self::import_redirections_rank_math(); break;
            case 'yoast':              $r = self::import_redirections_yoast(); break;
            case 'aioseo':             $r = self::import_redirections_aioseo(); break;
            case 'seopress':           $r = self::import_redirections_seopress(); break; // v1.1.18 (payant 4.1.267, ECR-03)
            case 'redirection_plugin': $r = self::import_redirections_redirection_plugin(); break; // v3.6.9
            case 'safe_redirect_manager': $r = self::import_redirections_safe_redirect_manager(); break; // v3.6.9
            case 'simple_301':
            case 'eps_301':            $r = self::import_redirections_simple_options(); break; // v3.6.9
            default:                   return array( 'imported' => 0, 'skipped' => 0, 'errors' => 0 );
        }
        // v1.1.18 : les regex importees servent tout de suite, pas apres les 5 minutes du
        // cache des regles regex.
        wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' );
        delete_transient( 'htsfree_redirect_regex_rules' );
        return $r;
    }

    /**
     * v1.1.18 (report du payant 4.1.267, ECR-03) : redirections de SEOPress (type de
     * contenu seopress_404). Memes filtres que le compteur.
     *
     * @return array imported / skipped / errors
     */
    private static function import_redirections_seopress() {
        global $wpdb;
        $ht = $wpdb->prefix . 'hts_redirects';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Lecture des regles de SEOPress et ecriture dans la table du plugin (prefixe + nom fixe) ; valeurs liees par prepare() ou par insert().
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} en ON en.post_id = p.ID AND en.meta_key = '_seopress_redirections_enabled' AND en.meta_value = 'yes'
             INNER JOIN {$wpdb->postmeta} v  ON v.post_id  = p.ID AND v.meta_key  = '_seopress_redirections_value'  AND v.meta_value != ''
             LEFT  JOIN {$wpdb->postmeta} rx ON rx.post_id = p.ID AND rx.meta_key = '_seopress_redirections_enabled_regex' AND rx.meta_value = 'yes'
             LEFT  JOIN {$wpdb->postmeta} ls ON ls.post_id = p.ID AND ls.meta_key = '_seopress_redirections_logged_status' AND ls.meta_value IN ('only_logged_in','only_not_logged_in')
             WHERE p.post_type = %s AND p.post_status = 'publish' AND rx.meta_id IS NULL AND ls.meta_id IS NULL
             ORDER BY p.ID ASC",
            'seopress_404'
        ) );

        $i = 0; $s = 0; $e = 0;
        foreach ( $ids as $id ) {
            $id    = (int) $id;
            $titre = get_post_field( 'post_title', $id );
            $cible = get_post_meta( $id, '_seopress_redirections_value', true );
            if ( empty( $titre ) || empty( $cible ) ) { $e++; continue; }

            $src = self::canonical_import_source( '/' . ltrim( $titre, '/' ) );
            if ( '' === $src ) { $s++; continue; }
            $hash = md5( $src );
            if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$ht} WHERE source_hash=%s", $hash ) ) ) { $s++; continue; }

            $code  = self::sanitize_import_redirect_code( get_post_meta( $id, '_seopress_redirections_type', true ) );
            $check = self::validate_redirect_entry( $src, $cible );
            if ( ! $check['valid'] ) { $e++; continue; }

            $ok = $wpdb->insert( $ht, array(
                'source_url'    => $src,
                'source_hash'   => $hash,
                'target_url'    => esc_url_raw( $cible ),
                'redirect_type' => $code,
                'is_regex'      => 0,
                'origin'        => 'import',
                'enabled'       => 1,
                'notes'         => '[src=seopress] SEOPress #' . $id,
            ) );
            if ( $ok ) { $i++; } else { $e++; }
        }
        // v1.1.24 : SEOPress rules with a regular expression, or limited to logged-in (or logged-out)
        // visitors, are not taken over. The screen now says how many.
        $non_reprises = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} en ON en.post_id = p.ID AND en.meta_key = '_seopress_redirections_enabled' AND en.meta_value = 'yes'
             INNER JOIN {$wpdb->postmeta} v  ON v.post_id  = p.ID AND v.meta_key  = '_seopress_redirections_value'  AND v.meta_value != ''
             LEFT  JOIN {$wpdb->postmeta} rx ON rx.post_id = p.ID AND rx.meta_key = '_seopress_redirections_enabled_regex' AND rx.meta_value = 'yes'
             LEFT  JOIN {$wpdb->postmeta} ls ON ls.post_id = p.ID AND ls.meta_key = '_seopress_redirections_logged_status' AND ls.meta_value IN ('only_logged_in','only_not_logged_in')
             WHERE p.post_type = %s AND p.post_status = 'publish' AND ( rx.meta_id IS NOT NULL OR ls.meta_id IS NOT NULL )",
            'seopress_404'
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( $non_reprises && function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'SEOPress import: %d redirect(s) not taken over (rule type not supported, to redo by hand)', $non_reprises ), 'warning', 'migration' );
        }
        return array( 'imported' => $i, 'skipped' => $s, 'errors' => $e, 'non_reprises' => $non_reprises );
    }

    /**
     * v1.1.18 : un motif regex importe, rendu applicable par le moteur de ce plugin.
     *
     * Le moteur compare le motif au chemin COMPLET (barre oblique en tete, et en fin).
     * Prefixer « / » devant « ^/old/(.*)$ » donnait « /^/old/(.*)$ », qui ne correspond
     * jamais ; et « $ » refusait la barre finale que le moteur ajoute. L'ancre reste en
     * tete, suivie d'une seule barre oblique ; « $ » tolere la barre finale.
     *
     * @param  string $pattern Motif d'origine (Rank Math, Redirection).
     * @return string
     */
    private static function regex_import_source( $pattern ) {
        $p = trim( (string) $pattern );
        if ( '^' === substr( $p, 0, 1 ) ) {
            $p = '^/' . ltrim( substr( $p, 1 ), '/' );
        } else {
            $p = '/' . ltrim( $p, '/' );
        }
        if ( '$' === substr( $p, -1 ) && '\\$' !== substr( $p, -2 ) ) {
            $p = rtrim( substr( $p, 0, -1 ), '/' ) . '/?$';
        }
        return $p;
    }

    /**
     * v1.0.15 — Clé canonique d'une source de redirection importée.
     *
     * Le moteur front recalcule `md5( HTS_Redirects::normalize_url( $uri ) )` à chaque
     * requête (décodage %XX, minuscules multibyte, slash final). Une source importée
     * hashée BRUTE (« /old-page » vs « /old-page/ », « /Old-Page/ », « /caf%C3%A9/ »)
     * produit un hash qui ne correspond à rien : la règle est stockée, comptée comme
     * « importée », mais ne se déclenche JAMAIS. On applique donc exactement la même
     * normalisation que le moteur avant de hasher.
     *
     * Un motif regex n'est JAMAIS passé ici (la normalisation le casserait) : le front
     * l'utilise tel quel dans preg_match().
     *
     * @param  string $source_url Source déjà préfixée d'un slash.
     * @return string Source canonique, ou '' si elle ne doit pas être importée.
     */
    private static function canonical_import_source( $source_url ) {
        if ( ! class_exists( 'HTSFree_Redirects' ) || ! method_exists( 'HTSFree_Redirects', 'normalize_url' ) ) {
            return (string) $source_url;
        }
        $clean = HTSFree_Redirects::normalize_url( $source_url );
        // Mêmes chemins critiques que HTS_Redirects::add_redirect_rule() : une source vide
        // ou exotique (« /?p=12 ») se normalise en « / » et redirigerait la page d'accueil.
        $blocked = array( '', '/', '/wp-admin/', '/wp-login.php/', '/wp-cron.php/', '/xmlrpc.php/', '/feed/' );
        if ( in_array( $clean, $blocked, true ) ) {
            return '';
        }
        return $clean;
    }

    /**
     * v1.0.15 — Code HTTP importable depuis un plugin concurrent.
     *
     * Rank Math, Yoast Premium et AIOSEO exposent 410 et 451 dans leur menu déroulant.
     * Un code non-3xx transmis tel quel à wp_redirect() déclenche wp_die() (écran
     * d'erreur WordPress brut) ; avec une cible vide, wp_redirect() n'envoie aucun
     * en-tête et le visiteur reçoit une page BLANCHE en HTTP 200 (thin content indexé).
     * On restreint donc aux codes que le moteur HTS sait servir, et on ramène 451 sur
     * 410 (même intention côté client : sortir l'URL de l'index).
     *
     * @param  mixed $raw Code brut lu chez le plugin source.
     * @return int Code HTTP sûr.
     */
    private static function sanitize_import_redirect_code( $raw ) {
        $code = (int) $raw;
        if ( 451 === $code ) {
            $code = 410;
        }
        return in_array( $code, array( 301, 302, 307, 308, 410 ), true ) ? $code : 301;
    }

    private static function import_redirections_rank_math() {
        global $wpdb;
        $rm_table  = $wpdb->prefix . 'rank_math_redirections';
        $hts_table = $wpdb->prefix . 'hts_redirects';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are internal constants ($wpdb->prefix + a hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot migration import, no core API, object caching not applicable.
        $table_exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
            DB_NAME, $rm_table
        ) );
        if ( ! $table_exists ) return array( 'imported' => 0, 'skipped' => 0, 'errors' => 0 );

        $rows = $wpdb->get_results( "SELECT * FROM {$rm_table} ORDER BY id ASC" );
        $imported = 0;
        $skipped  = 0;
        $errors   = 0;
        $non_reprises = 0; // v1.1.24 : rules that cannot be taken over faithfully, said on screen

        foreach ( $rows as $row ) {
            // Parse sources — Rank Math stores as JSON, but older versions used serialized PHP
            $sources = json_decode( $row->sources, true );
            if ( ! is_array( $sources ) ) {
                $sources = maybe_unserialize( $row->sources );
            }
            if ( ! is_array( $sources ) ) { $errors++; continue; }

            foreach ( $sources as $source ) {
                $source_url = isset( $source['pattern'] ) ? $source['pattern'] : '';
                if ( empty( $source_url ) ) { $errors++; continue; }

                // v1.0.15 — le drapeau regex doit être connu AVANT le hash : un motif regex
                // ne doit pas être normalisé (le front l'utilise tel quel dans preg_match).
                $is_regex = isset( $source['comparison'] ) && $source['comparison'] === 'regex' ? 1 : 0;
                // v1.1.24 : « contains », « starts with », « ends with » were taken over as an exact
                // address. They become the equivalent pattern when it can be reproduced faithfully;
                // otherwise the rule is not taken over, and the screen says so.
                $rm_comparaison = isset( $source['comparison'] ) ? (string) $source['comparison'] : 'exact';
                $motif_converti = false;
                if ( ! $is_regex && 'exact' !== $rm_comparaison && '' !== $rm_comparaison ) {
                    $source_url = self::rank_math_motif( $rm_comparaison, $source_url, (string) $row->url_to );
                    if ( '' === $source_url ) { $non_reprises++; continue; }
                    $is_regex       = 1;
                    $motif_converti = true;
                }

                // Normalize
                // v1.1.18 : un motif regex garde son ancre (voir regex_import_source()).
                if ( ! $motif_converti ) {
                    $source_url = $is_regex ? self::regex_import_source( $source_url ) : '/' . ltrim( $source_url, '/' );
                }
                if ( ! $is_regex ) {
                    // v1.0.15 — clé canonique = celle que le front recalcule, sinon règle morte.
                    $source_url = self::canonical_import_source( $source_url );
                    if ( '' === $source_url ) { $skipped++; continue; }
                }
                $source_hash = md5( $source_url );

                // Check for duplicate
                // v4.0.120 BUG-CRIT-21 — on lit l'origin : ne JAMAIS écraser une redirection NON-import
                // (manuelle, cocon, slug_change…). On ne met à jour QUE nos propres imports antérieurs.
                $existing = $wpdb->get_row( $wpdb->prepare(
                    "SELECT id, origin, hit_count FROM {$hts_table} WHERE source_hash = %s",
                    $source_hash
                ) );

                if ( $existing ) {
                    if ( $existing->origin !== 'import' ) {
                        // Redirection non-import existante : la version main/cocon gagne, on n'y touche pas.
                        $skipped++;
                        continue;
                    }
                    // Notre import antérieur : on garde celui avec le plus de hits.
                    $existing_hits = (int) $existing->hit_count;
                    $rm_hits = (int) ( $row->hits ?? 0 );
                    // v1.0.15 — code HTTP borné (451/0 → page blanche ou wp_die côté front).
                    $rm_code_u = self::sanitize_import_redirect_code( $row->header_code );
                    // v4.0.120 BUG-CRIT-21 — ne pas esc_url_raw une cible regex (cela la casserait).
                    $target_url_u = ( $is_regex && ! $motif_converti ) ? $row->url_to : esc_url_raw( $row->url_to ); // v1.1.24 : converted pattern = plain target
                    // v1.0.15 — une cible vide sur un code 3xx = page BLANCHE en HTTP 200 :
                    // on ne remplace pas la règle existante par une règle cassée.
                    if ( 410 !== $rm_code_u && '' === trim( (string) $target_url_u ) ) {
                        $skipped++;
                        continue;
                    }
                    if ( $rm_hits > $existing_hits ) {
                        $wpdb->update( $hts_table, array(
                            'target_url'    => $target_url_u,
                            'redirect_type' => $rm_code_u,
                            'hit_count'     => $rm_hits,
                            'origin'        => 'import',
                            'notes'         => '[src=rank_math] Rank Math import (updated: more hits)',
                        ), array( 'id' => $existing->id ) );
                        $imported++;
                    } else {
                        $skipped++;
                    }
                    continue;
                }

                // Determine if regex : $is_regex a été calculé plus haut (avant le hash).

                $target_url = $row->url_to;
                if ( ! $is_regex || $motif_converti ) { // v1.1.24 : the target of a converted pattern is a plain address
                    $target_url = esc_url_raw( $target_url );
                }

                // v1.0.15 — code HTTP borné + refus d'une cible vide sur un code 3xx
                // (wp_redirect('') n'envoie aucun en-tête → page BLANCHE en HTTP 200).
                $rm_code = self::sanitize_import_redirect_code( $row->header_code );
                if ( 410 !== $rm_code && '' === trim( (string) $target_url ) ) {
                    $errors++;
                    continue;
                }

                $result = $wpdb->insert( $hts_table, array(
                    'source_url'    => $source_url,
                    'source_hash'   => $source_hash,
                    'target_url'    => $target_url,
                    'redirect_type' => $rm_code,
                    'is_regex'      => $is_regex,
                    'origin'        => 'import',
                    'hit_count'     => (int) ( $row->hits ?? 0 ),
                    'enabled'       => ( $row->status ?? 'active' ) === 'active' ? 1 : 0,
                    'notes'         => sprintf( '[src=rank_math] Imported from Rank Math (ID:%d)', $row->id ),
                ) );

                if ( $result ) {
                    $imported++;
                } else {
                    $errors++;
                    if ( function_exists( 'htsfree_add_log' ) ) {
                        htsfree_add_log(
                            sprintf( 'Redirect import error (RM ID:%d, source:%s): %s', $row->id, $source_url, $wpdb->last_error ),
                            'error', 'migration'
                        );
                    }
                }
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ( $non_reprises && function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'Rank Math import: %d redirect(s) not taken over (rule type not supported, to redo by hand)', $non_reprises ), 'warning', 'migration' );
        }
        return array( 'imported' => $imported, 'skipped' => $skipped, 'errors' => $errors, 'non_reprises' => $non_reprises );
    }

    /**
     * v1.1.24 : Rank Math « starts with », « ends with », « contains » rule turned into the equivalent
     * pattern, only when it is reproduced faithfully (lowercase, no leading slash, plain characters) and
     * the target is not caught by the pattern. '' otherwise (rule not taken over).
     *
     * @param string $comparaison
     * @param string $pattern
     * @param string $cible
     * @return string
     */
    private static function rank_math_motif( $comparaison, $pattern, $cible ) {
        $p = rtrim( trim( (string) $pattern ), '/' );
        if ( '' === $p || '/' === $p[0] || 1 !== preg_match( '/^[\p{Ll}\p{Lo}\p{Mn}\p{Nd}\-_.~\/]+$/u', $p ) ) return '';
        if ( function_exists( 'mb_strtolower' ) ? mb_strtolower( $p, 'UTF-8' ) !== $p : strtolower( $p ) !== $p ) return '';
        switch ( $comparaison ) {
            case 'start':    $motif = '^/' . preg_quote( $p ) . '.*$'; break;
            case 'end':      $motif = '^.*' . preg_quote( $p ) . '/?$'; break;
            case 'contains': $motif = '^.*' . preg_quote( $p ) . '.*$'; break;
            default:         return '';
        }
        $rx = '@' . str_replace( '@', '\\@', $motif ) . '@i';
        if ( false === @preg_match( $rx, '' ) ) return ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- validity test of a pattern.
        $hote_cible = (string) wp_parse_url( (string) $cible, PHP_URL_HOST );
        $hote_site  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        if ( '' === $hote_cible || 0 === strcasecmp( $hote_cible, $hote_site ) ) {
            $chemin_cible = (string) wp_parse_url( (string) $cible, PHP_URL_PATH );
            $chemin_cible = class_exists( 'HTSFree_Redirects' ) ? HTSFree_Redirects::normalize_url( '' !== $chemin_cible ? $chemin_cible : '/' ) : $chemin_cible;
            if ( preg_match( $rx, $chemin_cible ) ) return '';
        }
        return $motif;
    }

    /**
     * v1.1.18 : les redirections SIMPLES de Yoast Premium, sous une forme unique.
     *
     * Yoast Premium range dans « wpseo-premium-redirects-export-plain » un tableau INDEXE
     * PAR L'ADRESSE D'ORIGINE ( origine => [ url, type ] ). Le code lisait une cle
     * « origin » qui n'y figure pas : chaque regle devenait « / », puis etait refusee ;
     * l'ecran annoncait N regles et en importait 0. On lit d'abord la liste de reference
     * « wpseo-premium-redirects-base » (qui porte origin, url, type et format), sinon
     * l'export ; les motifs regex sont laisses de cote (motifs Yoast non compatibles).
     *
     * @return array<int, array{origin:string, url:string, type:mixed}>
     */
    private static function yoast_premium_plain_redirects() {
        $out  = array();
        $base = get_option( 'wpseo-premium-redirects-base', array() );
        if ( is_array( $base ) && ! empty( $base ) ) {
            foreach ( $base as $r ) {
                if ( ! is_array( $r ) || ( isset( $r['format'] ) && 'plain' !== $r['format'] ) ) {
                    continue;
                }
                $origin = isset( $r['origin'] ) ? (string) $r['origin'] : '';
                if ( '' !== $origin ) {
                    $out[] = array( 'origin' => $origin, 'url' => (string) ( $r['url'] ?? '' ), 'type' => $r['type'] ?? 301 );
                }
            }
            return $out;
        }
        $plain = get_option( 'wpseo-premium-redirects-export-plain', array() );
        foreach ( is_array( $plain ) ? $plain : array() as $cle => $r ) {
            if ( ! is_array( $r ) ) {
                continue;
            }
            $origin = isset( $r['origin'] ) ? (string) $r['origin'] : ( is_string( $cle ) ? $cle : '' );
            if ( '' !== $origin ) {
                $out[] = array( 'origin' => $origin, 'url' => (string) ( $r['url'] ?? '' ), 'type' => $r['type'] ?? 301 );
            }
        }
        return $out;
    }

    private static function import_redirections_yoast() {
        global $wpdb;
        $hts_table = $wpdb->prefix . 'hts_redirects';
        $imported  = 0;
        $skipped   = 0;
        $errors    = 0;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are internal constants ($wpdb->prefix + a hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot migration import, no core API, object caching not applicable.
        // Method 1: wp_options (Yoast Premium export)
        $redirects = self::yoast_premium_plain_redirects(); // v1.1.18
        if ( ! empty( $redirects ) ) {
            foreach ( $redirects as $r ) {
                // v1.0.15 — clé canonique = celle que le front recalcule, sinon règle morte.
                $source_url = self::canonical_import_source( '/' . ltrim( $r['origin'], '/' ) );
                if ( '' === $source_url ) { $skipped++; continue; }
                $source_hash = md5( $source_url );

                $exists = $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM {$hts_table} WHERE source_hash = %s", $source_hash
                ) );
                if ( $exists ) { $skipped++; continue; }

                // v1.0.15 — code HTTP borné (Yoast expose 410 et 451) + refus d'une cible
                // vide sur un code 3xx (page BLANCHE en HTTP 200 côté visiteur).
                $y_code   = self::sanitize_import_redirect_code( $r['type'] ?? 301 );
                $y_target = esc_url_raw( $r['url'] ?? '' );
                if ( 410 !== $y_code && '' === trim( (string) $y_target ) ) { $errors++; continue; }

                $result = $wpdb->insert( $hts_table, array(
                    'source_url'    => $source_url,
                    'source_hash'   => $source_hash,
                    'target_url'    => $y_target,
                    'redirect_type' => $y_code,
                    'is_regex'      => 0,
                    'origin'        => 'import',
                    'hit_count'     => 0,
                    'enabled'       => 1,
                    'notes'         => '[src=yoast_premium] Imported from Yoast Premium',
                ) );
                $result ? $imported++ : $errors++;
            }
        }

        // Method 2: Yoast table (if exists)
        $yt = $wpdb->prefix . 'yoast_seo_redirects';
        $yt_exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
            DB_NAME, $yt
        ) );
        if ( $yt_exists ) {
            $rows = $wpdb->get_results( "SELECT * FROM {$yt}" );
            foreach ( $rows as $row ) {
                // v1.0.15 — clé canonique = celle que le front recalcule, sinon règle morte.
                $source_url = self::canonical_import_source( '/' . ltrim( $row->old_url ?? '', '/' ) );
                if ( '' === $source_url ) { $skipped++; continue; }
                $source_hash = md5( $source_url );
                $exists = $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM {$hts_table} WHERE source_hash = %s", $source_hash
                ) );
                if ( $exists ) { $skipped++; continue; }

                // v1.0.15 — code HTTP borné + refus d'une cible vide sur un code 3xx.
                $yt_code   = self::sanitize_import_redirect_code( $row->type ?? 301 );
                $yt_target = esc_url_raw( $row->new_url ?? '' );
                if ( 410 !== $yt_code && '' === trim( (string) $yt_target ) ) { $errors++; continue; }

                $result = $wpdb->insert( $hts_table, array(
                    'source_url'    => $source_url,
                    'source_hash'   => $source_hash,
                    'target_url'    => $yt_target,
                    'redirect_type' => $yt_code,
                    'is_regex'      => 0,
                    'origin'        => 'import',
                    'hit_count'     => 0,
                    'enabled'       => 1,
                    'notes'         => '[src=yoast_premium] Imported from Yoast (table)',
                ) );
                $result ? $imported++ : $errors++;
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        // v1.1.24 : Yoast Premium regular-expression rules are not taken over. They were left out
        // without a word; the screen now says how many, as it does for Rank Math and All in One SEO.
        $non_reprises = 0;
        $y_base       = get_option( 'wpseo-premium-redirects-base', array() );
        foreach ( is_array( $y_base ) ? $y_base : array() as $y_regle ) {
            if ( is_array( $y_regle ) && isset( $y_regle['format'] ) && 'regex' === $y_regle['format'] ) {
                $non_reprises++;
            }
        }
        if ( 0 === $non_reprises && empty( $y_base ) ) {
            $y_regex      = get_option( 'wpseo-premium-redirects-export-regex', array() );
            $non_reprises = is_array( $y_regex ) ? count( $y_regex ) : 0;
        }
        if ( $non_reprises && function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'Yoast import: %d redirect(s) not taken over (rule type not supported, to redo by hand)', $non_reprises ), 'warning', 'migration' );
        }
        return array( 'imported' => $imported, 'skipped' => $skipped, 'errors' => $errors, 'non_reprises' => $non_reprises );
    }

    private static function import_redirections_aioseo() {
        global $wpdb;
        $aio_table = $wpdb->prefix . 'aioseo_redirects';
        $hts_table = $wpdb->prefix . 'hts_redirects';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are internal constants ($wpdb->prefix + a hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot migration import, no core API, object caching not applicable.
        $table_exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
            DB_NAME, $aio_table
        ) );
        if ( ! $table_exists ) return array( 'imported' => 0, 'skipped' => 0, 'errors' => 0 );

        $rows     = $wpdb->get_results( "SELECT * FROM {$aio_table} ORDER BY id ASC" );
        $imported = 0;
        $skipped  = 0;
        $errors   = 0;
        $non_reprises = 0;

        foreach ( $rows as $row ) {
            // v1.1.24 : an AIOSEO regular-expression rule was taken over as an exact address (never
            // triggered, counted as imported). It is not taken over, and the screen says so.
            if ( ! empty( $row->regex ) ) { $non_reprises++; continue; }
            // v1.0.15 — clé canonique = celle que le front recalcule, sinon règle morte.
            $source_url = self::canonical_import_source( '/' . ltrim( $row->source_url ?? '', '/' ) );
            if ( '' === $source_url ) { $skipped++; continue; }
            $source_hash = md5( $source_url );

            $exists = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$hts_table} WHERE source_hash = %s", $source_hash
            ) );
            if ( $exists ) { $skipped++; continue; }

            // v1.0.15 — code HTTP borné (AIOSEO expose 410 et 451) + refus d'une cible
            // vide sur un code 3xx (page BLANCHE en HTTP 200 côté visiteur).
            $aio_code   = self::sanitize_import_redirect_code( $row->type ?? 301 );
            $aio_target = esc_url_raw( $row->target_url ?? '' );
            if ( 410 !== $aio_code && '' === trim( (string) $aio_target ) ) { $errors++; continue; }

            $result = $wpdb->insert( $hts_table, array(
                'source_url'    => $source_url,
                'source_hash'   => $source_hash,
                'target_url'    => $aio_target,
                'redirect_type' => $aio_code,
                'is_regex'      => 0,
                'origin'        => 'import',
                'hit_count'     => (int) ( $row->hits ?? 0 ),
                'enabled'       => (int) ( $row->enabled ?? 1 ),
                'notes'         => sprintf( '[src=aioseo_pro] Imported from AIOSEO (ID:%d)', $row->id ),
            ) );
            $result ? $imported++ : $errors++;
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return array( 'imported' => $imported, 'skipped' => $skipped, 'errors' => $errors, 'non_reprises' => $non_reprises );
    }

    /* ═══════════════════════════════════════════════════
     *  TAKEOVER — Apply compat settings
     * ═══════════════════════════════════════════════════ */

    public static function apply_takeover( $features = array() ) {
        $settings = array();
        $defaults = array( 'sitemaps', 'redirects', 'robots_meta', 'canonical', 'schema', 'meta_title', 'opengraph' );

        foreach ( $defaults as $f ) {
            $settings[ $f ] = in_array( $f, $features, true ) ? 'hts' : 'other';
        }

        update_option( HTSFree_Compat::OPTION, $settings );

        /* L'option ci-dessus n'est lue par AUCUN module de sortie : l'etape
         * « Qui gere quoi ? » repondait « applique » et ne changeait rien.
         * Le SSOT reellement consulte est HTSFree_Meta_Tags::OPTION_COEXISTENCE,
         * interroge par htsfree_owns() avant chaque emission. On y ecrit donc
         * la meme decision, traduite dans SES slugs.
         *
         * « redirects » n'a pas de sortie arbitrable (une redirection n'est pas
         * une balise) : la case reste dans l'assistant pour l'option de compat
         * ci-dessus, mais elle n'a pas d'equivalent de coexistence.
         * « meta_title » et « opengraph » gouvernent la meme sortie, meta_tags :
         * il suffit que l'une des deux soit cochee pour que HTS la reprenne. */
        $carte = array(
            'meta_title'  => 'meta_tags',
            'opengraph'   => 'meta_tags',
            'robots_meta' => 'robots',
            'canonical'   => 'canonical',
            'schema'      => 'schema',
            'sitemaps'    => 'sitemap',
        );
        /* On calcule d'abord la decision de CHAQUE module (un OU logique sur les
         * cases qui le gouvernent), puis on l'ecrit. Tester case par case
         * empechait de RENDRE la main : une fois 'hts' pose, plus rien ne le
         * remettait a 'concurrent'. */
        $decision = array();
        foreach ( $carte as $hts_case => $hts_module ) {
            $hts_pris = ( 'hts' === $settings[ $hts_case ] );
            $decision[ $hts_module ] = ( isset( $decision[ $hts_module ] ) && $decision[ $hts_module ] ) || $hts_pris;
        }
        $coex = (array) get_option( HTSFree_Meta_Tags::OPTION_COEXISTENCE, array() );
        foreach ( $decision as $hts_module => $hts_pris ) {
            $coex[ $hts_module ] = $hts_pris ? 'hts' : 'concurrent';
        }
        update_option( HTSFree_Meta_Tags::OPTION_COEXISTENCE, $coex );

        if ( function_exists( 'htsfree_add_log' ) ) {
            $active = array_filter( $settings, function( $v ) { return $v === 'hts'; } );
            htsfree_add_log(
 sprintf( 'Migration Wizard: takeover applied to %s', implode( ', ', array_keys( $active ) ) ),
                'success', 'migration'
            );
        }

        return $settings;
    }

    /* ═══════════════════════════════════════════════════
     *  ROLLBACK
     * ═══════════════════════════════════════════════════ */

    public static function rollback() {
        global $wpdb;

        $backup = get_option( self::OPTION_BACKUP );
        if ( ! $backup ) return array( 'success' => false, 'error' => __( 'No backup found', 'hack-the-seo' ) );

        // Restore compat settings
        if ( isset( $backup['compat'] ) ) {
            update_option( HTSFree_Compat::OPTION, $backup['compat'] );
        }
        // v1.1.18 : rendre la main au concurrent. Seule la coexistence decide qui emet quoi :
        // sans cette restauration, « Migration rolled back » s'affichait alors que ce plugin
        // continuait d'emettre et que Yoast restait coupe.
        if ( array_key_exists( 'coexistence', (array) $backup ) ) {
            if ( null === $backup['coexistence'] ) {
                delete_option( 'htsfree_coexistence' );
            } else {
                update_option( 'htsfree_coexistence', $backup['coexistence'] );
            }
        }

        // Remove imported redirections
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletes the plugin's own migration-imported rows in hts_redirects; direct delete, no core API, object caching not applicable.
        // v1.1.18 (report du payant 4.1.142, ECR-02) : seulement les lignes ecrites par
        // CET assistant (notes prefixees « [src=<slug>] »). L'import CSV de l'ecran
        // Redirections ecrit lui aussi origin='import' : annuler une migration effacait
        // aussi les redirections importees a la main, sans restauration possible.
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}hts_redirects WHERE origin = 'import' AND notes LIKE %s",
            $wpdb->esc_like( '[src=' ) . '%'
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // v1.1.18 : les regex supprimees ne doivent pas rester servies 5 minutes par le cache.
        wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' );
        delete_transient( 'htsfree_redirect_regex_rules' );

        // Remove imported meta (only those from migration — identified by presence of both source + HTS meta)
        // We don't delete ALL HTS meta — only those that match a known import pattern
        // Safe approach: delete migration state, let user re-run if needed
        delete_option( self::OPTION_STATE );
        delete_option( self::OPTION_REPORT );

        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( __( 'Migration Wizard: rollback done', 'hack-the-seo' ), 'warning', 'migration' );
        }

        return array( 'success' => true, 'message' => __( 'Rollback done. Imported meta are kept (non-destructive). Imported redirects have been deleted.', 'hack-the-seo' ) );
    }

    /* ═══════════════════════════════════════════════════
     *  IMPORT — Global Settings (templates titles/desc)
     * ═══════════════════════════════════════════════════ */

    public static function import_global_settings( $plugin_slug ) {
        $imported = array();
        $skipped  = array();

        switch ( $plugin_slug ) {
            case 'rank_math':
                $opts = get_option( 'rank-math-options-titles', array() );
                // Homepage
                if ( ! empty( $opts['homepage_title'] ) && ! get_option( 'htsfree_home_title' ) ) {
                    update_option( 'htsfree_home_title', self::texte_importe( $opts['homepage_title'] ) );
                    $imported[] = 'home_title';
                } else { $skipped[] = 'home_title'; }
                if ( ! empty( $opts['homepage_description'] ) && ! get_option( 'htsfree_home_description' ) ) {
                    update_option( 'htsfree_home_description', self::texte_importe( $opts['homepage_description'] ) );
                    $imported[] = 'home_description';
                } else { $skipped[] = 'home_description'; }
                // Post title template
                if ( ! empty( $opts['pt_post_title'] ) && ! get_option( 'htsfree_template_post_title' ) ) {
                    $skipped[] = 'post_title_template'; // v1.1.18 : pas de gabarit de titre dans ce plugin, rien ne lirait la valeur.
                } else { $skipped[] = 'post_title_template'; }
                if ( ! empty( $opts['pt_post_description'] ) && ! get_option( 'htsfree_template_post_desc' ) ) {
                    $skipped[] = 'post_desc_template'; // v1.1.18 : pas de gabarit de titre dans ce plugin, rien ne lirait la valeur.
                } else { $skipped[] = 'post_desc_template'; }
                // Page title template
                if ( ! empty( $opts['pt_page_title'] ) && ! get_option( 'htsfree_template_page_title' ) ) {
                    $skipped[] = 'page_title_template'; // v1.1.18 : pas de gabarit de titre dans ce plugin, rien ne lirait la valeur.
                } else { $skipped[] = 'page_title_template'; }
                // Separator
                if ( ! empty( $opts['title_separator'] ) && ! get_option( 'htsfree_title_separator' ) ) {
                    update_option( 'htsfree_title_separator', sanitize_text_field( $opts['title_separator'] ) );
                    $imported[] = 'separator';
                } else { $skipped[] = 'separator'; }
                // Noindex empty archives
                // v4.0.120 BUG-CRIT-21 — idempotent : ne pas écraser un choix utilisateur déjà posé
                // (comme les options sœurs séparateur/etc. qui gardent via ! get_option / false ===).
                if ( ! empty( $opts['noindex_empty_archive'] ) && false === get_option( 'htsfree_noindex_empty_archives', false ) ) {
                    $skipped[] = 'noindex_empty_archives'; // v1.1.18 : reglage sans lecteur dans ce plugin.
                } elseif ( ! empty( $opts['noindex_empty_archive'] ) ) {
                    $skipped[] = 'noindex_empty_archives';
                }
                // Social profiles
                // v1.1.24 : Rank Math keeps the social accounts with its title settings
                // (rank-math-options-titles). Read in the general options, they were never found.
                $social = array_merge( (array) get_option( 'rank-math-options-general', array() ), array_filter( array_intersect_key( (array) $opts, array( 'social_url_facebook' => 1, 'twitter_author_names' => 1 ) ) ) );
                if ( ! empty( $social['social_url_facebook'] ) && empty( ( (array) get_option( 'htsfree_social_profiles', array() ) )['facebook'] ) ) {
                    // v1.1.18 : dans les profils sociaux reellement lus (htsfree_social_facebook n'etait lu par rien).
                    $hts_profils = (array) get_option( 'htsfree_social_profiles', array() );
                    $hts_profils['facebook'] = esc_url_raw( $social['social_url_facebook'] );
                    update_option( 'htsfree_social_profiles', $hts_profils );
                    $imported[] = 'social_facebook';
                }
                if ( ! empty( $social['twitter_author_names'] ) && ! get_option( 'htsfree_twitter_handle' ) ) {
                    update_option( 'htsfree_twitter_handle', '@' . ltrim( sanitize_text_field( $social['twitter_author_names'] ), '@' ) );
                    $imported[] = 'twitter_handle';
                }
                break;

            case 'yoast':
                $titles = get_option( 'wpseo_titles', array() );
                $social = get_option( 'wpseo_social', array() );
                // v3.32.53 — Yoast homepage : pas posée auparavant, ajoutée pour complétude.
                // Yoast stocke le titre home dans `wpseo_titles.title-home-wpseo` (template) ou
                // dans la page d'accueil statique. On lit le template si présent.
                if ( ! empty( $titles['title-home-wpseo'] ) && ! get_option( 'htsfree_home_title' ) ) {
                    update_option( 'htsfree_home_title', self::texte_importe( $titles['title-home-wpseo'] ) );
                    $imported[] = 'home_title';
                }
                if ( ! empty( $titles['metadesc-home-wpseo'] ) && ! get_option( 'htsfree_home_description' ) ) {
                    update_option( 'htsfree_home_description', self::texte_importe( $titles['metadesc-home-wpseo'] ) );
                    $imported[] = 'home_description';
                }
                // Yoast Facebook social URL
                if ( ! empty( $social['facebook_site'] ) && empty( ( (array) get_option( 'htsfree_social_profiles', array() ) )['facebook'] ) ) {
                    // v1.1.18 : dans les profils sociaux reellement lus (htsfree_social_facebook n'etait lu par rien).
                    $hts_profils = (array) get_option( 'htsfree_social_profiles', array() );
                    $hts_profils['facebook'] = esc_url_raw( $social['facebook_site'] );
                    update_option( 'htsfree_social_profiles', $hts_profils );
                    $imported[] = 'social_facebook';
                }
                // Separator
                if ( ! empty( $titles['separator'] ) && ! get_option( 'htsfree_title_separator' ) ) {
                    // Yoast uses codes like 'sc-dash', 'sc-pipe', etc.
                    // v1.1.24 : same table as the one Yoast serves (its « sc-lt » shows « > » and « sc-gt » « < »).
                    $sep_map = array(
                        'sc-dash' => '-', 'sc-ndash' => '–', 'sc-mdash' => '—', 'sc-colon' => ':', 'sc-middot' => '·', 'sc-bull' => '•',
                        'sc-star' => '*', 'sc-smstar' => '⋆', 'sc-pipe' => '|', 'sc-tilde' => '~', 'sc-laquo' => '«', 'sc-raquo' => '»',
                        'sc-lt' => '>', 'sc-gt' => '<',
                    );
                    $sep = isset( $sep_map[ $titles['separator'] ] ) ? $sep_map[ $titles['separator'] ] : '-';
                    update_option( 'htsfree_title_separator', $sep );
                    $imported[] = 'separator';
                } else { $skipped[] = 'separator'; }
                // Post title template
                if ( ! empty( $titles['title-post'] ) && ! get_option( 'htsfree_template_post_title' ) ) {
                    $skipped[] = 'post_title_template'; // v1.1.18 : pas de gabarit de titre dans ce plugin, rien ne lirait la valeur.
                } else { $skipped[] = 'post_title_template'; }
                if ( ! empty( $titles['metadesc-post'] ) && ! get_option( 'htsfree_template_post_desc' ) ) {
                    $skipped[] = 'post_desc_template'; // v1.1.18 : pas de gabarit de titre dans ce plugin, rien ne lirait la valeur.
                } else { $skipped[] = 'post_desc_template'; }
                // Social
                if ( ! empty( $social['twitter_site'] ) && ! get_option( 'htsfree_twitter_handle' ) ) {
                    update_option( 'htsfree_twitter_handle', '@' . ltrim( sanitize_text_field( $social['twitter_site'] ), '@' ) );
                    $imported[] = 'twitter_handle';
                }
                if ( ! empty( $social['og_default_image'] ) && ! get_option( 'htsfree_og_default_image' ) ) {
                    update_option( 'htsfree_og_default_image', esc_url_raw( $social['og_default_image'] ) );
                    $imported[] = 'og_default_image';
                }
                break;

            case 'seopress':
                $titles = get_option( 'seopress_titles_option_name', array() );
                if ( ! empty( $titles['seopress_titles_sep'] ) && ! get_option( 'htsfree_title_separator' ) ) {
                    update_option( 'htsfree_title_separator', sanitize_text_field( $titles['seopress_titles_sep'] ) );
                    $imported[] = 'separator';
                }
                if ( ! empty( $titles['seopress_titles_home_site_title'] ) && ! get_option( 'htsfree_home_title' ) ) {
                    update_option( 'htsfree_home_title', self::texte_importe( $titles['seopress_titles_home_site_title'] ) );
                    $imported[] = 'home_title';
                }
                // v1.1.24 : the homepage description typed in SEOPress was left behind.
                if ( ! empty( $titles['seopress_titles_home_site_desc'] ) && ! get_option( 'htsfree_home_description' ) ) {
                    update_option( 'htsfree_home_description', self::texte_importe( $titles['seopress_titles_home_site_desc'] ) );
                    $imported[] = 'home_description';
                }
                $social = get_option( 'seopress_social_option_name', array() );
                if ( ! empty( $social['seopress_social_accounts_twitter'] ) && ! get_option( 'htsfree_twitter_handle' ) ) {
                    update_option( 'htsfree_twitter_handle', '@' . ltrim( sanitize_text_field( $social['seopress_social_accounts_twitter'] ), '@' ) );
                    $imported[] = 'twitter_handle';
                }
                if ( ! empty( $social['seopress_social_accounts_facebook'] ) && empty( ( (array) get_option( 'htsfree_social_profiles', array() ) )['facebook'] ) ) {
                    $hts_profils = (array) get_option( 'htsfree_social_profiles', array() );
                    $hts_profils['facebook'] = esc_url_raw( $social['seopress_social_accounts_facebook'] );
                    update_option( 'htsfree_social_profiles', $hts_profils );
                    $imported[] = 'social_facebook';
                }
                break;

            case 'aioseo':
                // AIOSEO stores in aioseo_options (JSON blob)
                $raw = get_option( 'aioseo_options', '' );
                $opts = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
                if ( is_array( $opts ) ) {
                    $sep = $opts['searchAppearance']['global']['separator'] ?? '';
                    if ( $sep && ! get_option( 'htsfree_title_separator' ) ) {
                        update_option( 'htsfree_title_separator', sanitize_text_field( $sep ) );
                        $imported[] = 'separator';
                    }
                    $home_title = $opts['searchAppearance']['global']['siteTitle'] ?? '';
                    if ( $home_title && ! get_option( 'htsfree_home_title' ) ) {
                        update_option( 'htsfree_home_title', self::texte_importe( $home_title ) );
                        $imported[] = 'home_title';
                    }
                    // v1.1.24 : homepage description and Facebook page typed in AIOSEO.
                    $home_desc = $opts['searchAppearance']['global']['metaDescription'] ?? '';
                    if ( is_string( $home_desc ) && '' !== trim( $home_desc ) && ! get_option( 'htsfree_home_description' ) ) {
                        update_option( 'htsfree_home_description', self::texte_importe( $home_desc ) );
                        $imported[] = 'home_description';
                    }
                    $aio_fb = $opts['social']['profiles']['urls']['facebookPageUrl'] ?? '';
                    if ( is_string( $aio_fb ) && '' !== trim( $aio_fb ) && empty( ( (array) get_option( 'htsfree_social_profiles', array() ) )['facebook'] ) ) {
                        $hts_profils = (array) get_option( 'htsfree_social_profiles', array() );
                        $hts_profils['facebook'] = esc_url_raw( $aio_fb );
                        update_option( 'htsfree_social_profiles', $hts_profils );
                        $imported[] = 'social_facebook';
                    }
                }
                break;
        }

        // v3.32.17 Patch NN Volet 2 — also import archive robots (noindex tax/author/date/search) settings
        $archive_result = self::import_archive_robots_settings( $plugin_slug );
        $imported = array_merge( $imported, $archive_result['imported'] );
        $skipped  = array_merge( $skipped, $archive_result['skipped'] );

        // v3.32.18 Patch OO Livrable 1.2 — one-shot transient for post-import confirmation banner
        if ( ! empty( $archive_result['imported'] ) ) {
            set_transient( 'htsfree_archive_robots_imported_notice', array(
                'plugin'   => $plugin_slug,
                'imported' => $archive_result['imported'],
                'time'     => time(),
            ), 5 * MINUTE_IN_SECONDS );
        }

        if ( function_exists( 'htsfree_add_log' ) && ! empty( $imported ) ) {
            htsfree_add_log(
 sprintf( 'Migration Wizard: %d global settings imported from %s (%s)',
                    count( $imported ), $plugin_slug, implode( ', ', $imported ) ),
                'success', 'migration'
            );
        }

        return array( 'imported' => $imported, 'skipped' => $skipped );
    }

    /**
     * v3.33.0 — Import schema concurrent (LocalBusiness / Organization / FAQ / AggregateRating).
     *
     * Stratégie « zéro perte à la désactivation » :
     *   1. Options propres du concurrent (Yoast `wpseo_titles` + `wpseo_local` ; RankMath `rank-math-options-titles`).
     *   2. Fallback parser le JSON-LD réel du <head> de la home AVANT désactivation
     *      (couvre les cas où le schema vient du thème / Elementor / Trustindex).
     *   3. 1.1.22 (décision 41) : la note d'avis de la home (aggregateRating de
     *      l'entreprise) n'est plus reprise. Le balisage HTS ne met plus de note sur
     *      l'entreprise : l'importer allumait une note que Google refuse.
     *
     * Idempotent : ne touche jamais une valeur HTS déjà saisie (`hts_schema_local_business`
     * + `hts_schema_organization_advanced`).
     *
     * GARDE PERMALIENS (perma) : aucune écriture de structure URL ici.
     *
     * @param string $plugin_slug 'yoast' | 'rank_math' | 'aioseo' | 'seopress'
     * @return array{imported: string[], skipped: string[], sources: array, has_local: bool,
     *               has_org: bool, faq_detected: int, concurrent_had_local: bool}
     */
    public static function import_schema_settings( $plugin_slug ) {
        $imported = array();
        $skipped  = array();
        $sources  = array();

        // ── 1. Tentative depuis les options PROPRES du concurrent ──
        $local_from_opts = self::extract_local_from_competitor_options( $plugin_slug );
        $org_from_opts   = self::extract_org_from_competitor_options( $plugin_slug );
        if ( ! empty( $local_from_opts ) ) $sources['local_from_options'] = $plugin_slug;
        if ( ! empty( $org_from_opts ) )   $sources['org_from_options']   = $plugin_slug;

        // ── 2. Fallback : parser le JSON-LD du HTML de la home ──
        $local_from_html = null;
        $org_from_html   = null;
        $faq_count       = 0;
        if ( class_exists( 'HTSFree_JSONLD_Extractor' ) ) {
            $html = HTSFree_JSONLD_Extractor::fetch_html( home_url( '/' ) );
            if ( $html ) {
                $blocks = HTSFree_JSONLD_Extractor::extract_blocks( $html );
                if ( ! empty( $blocks ) ) {
                    $sources['jsonld_blocks_found'] = count( $blocks );
                    $faq_count = HTSFree_JSONLD_Extractor::count_faqpage( $blocks );
                    $lb_block = HTSFree_JSONLD_Extractor::find_by_type( $blocks, HTSFree_JSONLD_Extractor::local_business_subtypes() );
                    if ( $lb_block ) {
                        $local_from_html = HTSFree_JSONLD_Extractor::map_local_business( $lb_block );
                        if ( $local_from_html ) $sources['local_from_jsonld'] = true;
                    }
                    $org_block = HTSFree_JSONLD_Extractor::find_by_type( $blocks, array( 'Organization' ) );
                    if ( $org_block ) {
                        $org_from_html = HTSFree_JSONLD_Extractor::map_organization( $org_block );
                        if ( $org_from_html ) $sources['org_from_jsonld'] = true;
                    }
                }
            }
        }

        // ── 3. Fusion : options concurrent prioritaires, fallback JSON-LD ──
        $local_merged = self::merge_local( $local_from_opts, $local_from_html );
        $org_merged   = self::merge_org( $org_from_opts, $org_from_html );

        // ── 4. Écriture LocalBusiness (idempotent) ──
        if ( ! empty( $local_merged ) && ! empty( $local_merged['name'] ) ) {
            $existing = get_option( 'htsfree_schema_local_business', array() );
            if ( ! is_array( $existing ) ) $existing = array();
            // Ne pas écraser une saisie manuelle : on ne pose que les CLÉS absentes/vides
            $changed = false;
            foreach ( array( 'name', 'address', 'city', 'postal_code', 'country', 'phone', 'email', 'url', 'lat', 'lng', 'price_range', 'opening_hours' ) as $k ) {
                if ( empty( $existing[ $k ] ) && ! empty( $local_merged[ $k ] ) ) {
                    $existing[ $k ] = sanitize_text_field( (string) $local_merged[ $k ] );
                    $changed = true;
                }
            }
            if ( $changed ) {
                update_option( 'htsfree_schema_local_business', $existing, false );
                $imported[] = 'local_business';
            } else {
                $skipped[] = 'local_business_already_set';
            }
            // Sous-type (CoworkingSpace, Restaurant…) — option séparée
            if ( ! empty( $local_merged['subtype'] ) && get_option( 'htsfree_schema_local_subtype' ) === false ) {
                update_option( 'htsfree_schema_local_subtype', sanitize_text_field( $local_merged['subtype'] ), false );
                $imported[] = 'local_subtype';
            }
        }

        // ── 5. Écriture Organization advanced (idempotent) ──
        if ( ! empty( $org_merged ) ) {
            $existing_adv = get_option( 'htsfree_schema_organization_advanced', array() );
            if ( ! is_array( $existing_adv ) ) $existing_adv = array();
            $changed = false;
            foreach ( array( 'founding_date', 'slogan' ) as $k ) {
                if ( empty( $existing_adv[ $k ] ) && ! empty( $org_merged[ $k ] ) ) {
                    $existing_adv[ $k ] = sanitize_text_field( (string) $org_merged[ $k ] );
                    $changed = true;
                }
            }
            if ( ! empty( $org_merged['num_employees'] ) && empty( $existing_adv['num_employees'] ) ) {
                $existing_adv['num_employees'] = (int) $org_merged['num_employees'];
                $changed = true;
            }
            if ( $changed ) {
                update_option( 'htsfree_schema_organization_advanced', $existing_adv, false );
                $imported[] = 'organization';
            } else {
                $skipped[] = 'organization_already_set';
            }
        }

        // ── 6. 1.1.22 (décision 41) : plus d'import de la note d'avis de l'entreprise.
        // Avant, la note trouvée dans le JSON-LD de la home était écrite dans
        // htsfree_schema_aggregate_rating avec enabled '1', ce qui l'allumait par
        // défaut sur l'Organization. Cette note n'est plus émise, donc plus importée.

        // ── 7. FAQPage : pas d'écriture (HTS détecte auto via hts_schema_auto_types.faqpage) ──
        // On stocke juste l'info dans le log pour le récap UI.
        if ( $faq_count > 0 ) {
            $sources['faq_detected_count'] = $faq_count;
        }

        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf(
                'Migration Schema (%s) : imported=%d, skipped=%d, sources=%s',
                $plugin_slug, count( $imported ), count( $skipped ),
                wp_json_encode( $sources )
            ), 'success', 'migration' );
        }

        $result = array(
            'imported'       => $imported,
            'skipped'        => $skipped,
            'sources'        => $sources,
            'has_local'      => ! empty( $local_merged['name'] ),
            'has_org'        => ! empty( $org_merged['name'] ?? '' ),
            'faq_detected'   => $faq_count,
            // Flag pour le garde-fou de la notice de désactivation :
            // « le concurrent avait-il un LocalBusiness ? » (HTML ou options).
            // Si oui mais hts_schema_local_business reste vide → désactiver = perdre étoiles.
            'concurrent_had_local' => ! empty( $local_from_opts ) || ! empty( $local_from_html ),
        );
        update_option( 'htsfree_migration_schema_last_result', $result, false );
        return $result;
    }

    /** v3.33.0 — Extrait LocalBusiness depuis les options propres du concurrent. */
    private static function extract_local_from_competitor_options( $plugin_slug ) {
        $out = array();
        switch ( $plugin_slug ) {
            case 'yoast':
                // Yoast Local SEO (addon payant) : option wpseo_local
                $local = get_option( 'wpseo_local', array() );
                if ( is_array( $local ) && ! empty( $local['location_name'] ?? $local['business_name'] ?? '' ) ) {
                    $out['name']         = (string) ( $local['location_name'] ?? $local['business_name'] ?? '' );
                    $out['address']      = (string) ( $local['location_address']     ?? $local['business_address']     ?? '' );
                    $out['city']         = (string) ( $local['location_city']        ?? $local['business_city']        ?? '' );
                    $out['postal_code']  = (string) ( $local['location_zipcode']     ?? $local['business_zipcode']     ?? '' );
                    $out['country']      = (string) ( $local['location_country']     ?? $local['business_country']     ?? '' );
                    $out['phone']        = (string) ( $local['location_phone']       ?? $local['business_phone']       ?? '' );
                    $out['email']        = (string) ( $local['location_email']       ?? $local['business_email']       ?? '' );
                    $out['lat']          = (string) ( $local['location_coords']['lat'] ?? $local['location_lat'] ?? '' );
                    $out['lng']          = (string) ( $local['location_coords']['lng'] ?? $local['location_lng'] ?? '' );
                    $out['price_range']  = (string) ( $local['location_price_range'] ?? '' );
                    $out['subtype']      = (string) ( $local['business_type']        ?? '' );
                }
                break;
            case 'rank_math':
                $opts = get_option( 'rank-math-options-titles', array() );
                if ( is_array( $opts ) && ! empty( $opts['knowledgegraph_name'] ?? '' ) ) {
                    $out['name']        = (string) $opts['knowledgegraph_name'];
                    $out['address']     = (string) ( $opts['local_address']['streetAddress']  ?? $opts['local_address'] ?? '' );
                    $out['city']        = (string) ( $opts['local_address']['addressLocality']   ?? '' );
                    $out['postal_code'] = (string) ( $opts['local_address']['postalCode']        ?? '' );
                    $out['country']     = (string) ( $opts['local_address']['addressCountry']    ?? '' );
                    $out['phone']       = (string) ( $opts['phone']                              ?? '' );
                    $out['subtype']     = (string) ( $opts['local_business_type']                ?? '' );
                    if ( ! empty( $opts['geo'] ) ) {
                        list( $lat, $lng ) = array_pad( explode( ',', (string) $opts['geo'] ), 2, '' );
                        $out['lat'] = trim( $lat );
                        $out['lng'] = trim( $lng );
                    }
                }
                break;
        }
        return $out;
    }

    /** v3.33.0 — Extrait Organization depuis les options propres du concurrent. */
    private static function extract_org_from_competitor_options( $plugin_slug ) {
        $out = array();
        switch ( $plugin_slug ) {
            case 'yoast':
                $opts = get_option( 'wpseo_titles', array() );
                if ( is_array( $opts ) && ! empty( $opts['company_name'] ?? '' ) ) {
                    $out['name'] = (string) $opts['company_name'];
                    $out['logo'] = (string) ( $opts['company_logo'] ?? '' );
                }
                break;
            case 'rank_math':
                $opts = get_option( 'rank-math-options-titles', array() );
                if ( is_array( $opts ) && ! empty( $opts['knowledgegraph_name'] ?? '' ) ) {
                    $out['name'] = (string) $opts['knowledgegraph_name'];
                    $out['logo'] = (string) ( $opts['knowledgegraph_logo'] ?? '' );
                }
                break;
        }
        return $out;
    }

    /** Fusion deux LocalBusiness (options prioritaire, JSON-LD fallback). */
    private static function merge_local( $opts, $html ) {
        if ( empty( $opts ) && empty( $html ) ) return array();
        if ( empty( $opts ) ) return is_array( $html ) ? $html : array();
        if ( empty( $html ) ) return is_array( $opts ) ? $opts : array();
        $merged = $html; // base
        foreach ( $opts as $k => $v ) {
            if ( ! empty( $v ) ) $merged[ $k ] = $v;
        }
        return $merged;
    }

    /** Fusion deux Organization. */
    private static function merge_org( $opts, $html ) {
        if ( empty( $opts ) && empty( $html ) ) return array();
        if ( empty( $opts ) ) return is_array( $html ) ? $html : array();
        if ( empty( $html ) ) return is_array( $opts ) ? $opts : array();
        $merged = $html;
        foreach ( $opts as $k => $v ) {
            if ( ! empty( $v ) ) $merged[ $k ] = $v;
        }
        return $merged;
    }

    /**
     * v3.32.17 Patch NN Volet 2 — Import archive robots settings (noindex on category/tag/author/date/search)
     * from the competitor SEO plugin into hts_robots_global option.
     *
     * Respects manual user settings: NEVER overwrites a key already set in hts_robots_global.
     * Stores HTS-independent data so it survives the competitor plugin removal.
     *
     * @param string $plugin_slug 'yoast' | 'rank_math' | 'aioseo' | 'seopress'
     * @return array{ imported: string[], skipped: string[] }
     */
    public static function import_archive_robots_settings( $plugin_slug ) {
        $imported = array();
        $skipped  = array();

        $current = get_option( 'htsfree_robots_global', array() );
        if ( ! is_array( $current ) ) {
            $current = array();
        }

        // Build proposed map from competitor plugin
        $proposed = array();

        switch ( $plugin_slug ) {
            case 'yoast':
                $titles = get_option( 'wpseo_titles', array() );
                if ( ! is_array( $titles ) ) { $titles = array(); }
                // Yoast keys are 0/1 or true/false strings
                $yoast_keys = array(
                    'category'   => 'noindex-tax-category',
                    'post_tag'   => 'noindex-tax-post_tag',
                    'author'     => 'noindex-author-wpseo',
                    'date'       => 'noindex-archive-wpseo',
                );
                foreach ( $yoast_keys as $hts_key => $yoast_key ) {
                    if ( array_key_exists( $yoast_key, $titles ) ) {
                        $is_noindex = ! empty( $titles[ $yoast_key ] ) && $titles[ $yoast_key ] !== '0' && $titles[ $yoast_key ] !== false;
                        $proposed[ $hts_key ] = $is_noindex ? array( 'noindex' ) : array();
                    }
                }
                // Yoast natively forces noindex on search
                $proposed['search'] = array( 'noindex' );
                break;

            case 'rank_math':
                $opts = get_option( 'rank-math-options-titles', array() );
                if ( ! is_array( $opts ) ) { $opts = array(); }
                // v1.1.24 : the keys read here (noindex_category, noindex_author…) do not exist in
                // Rank Math, so nothing was taken over and its « noindex » on author, date or tag
                // archives was lost once it was deactivated. Rank Math: « X_custom_robots » on = the
                // « X_robots » list applies, otherwise the global list (robots_global).
                if ( ! empty( $opts ) ) {
                    $rm_global = in_array( 'noindex', (array) ( $opts['robots_global'] ?? array() ), true );
                    $rm_oui    = function ( $cle ) use ( $opts ) {
                        return isset( $opts[ $cle ] ) && in_array( $opts[ $cle ], array( 'on', '1', 1, true ), true );
                    };
                    $rm_noindex = function ( $prefixe ) use ( $opts, $rm_global, $rm_oui ) {
                        return $rm_oui( $prefixe . '_custom_robots' )
                            ? in_array( 'noindex', (array) ( $opts[ $prefixe . '_robots' ] ?? array() ), true )
                            : $rm_global;
                    };
                    $proposed['category'] = $rm_noindex( 'tax_category' ) ? array( 'noindex' ) : array();
                    $proposed['post_tag'] = $rm_noindex( 'tax_post_tag' ) ? array( 'noindex' ) : array();
                    $proposed['author']   = $rm_noindex( 'author' ) ? array( 'noindex' ) : array();
                    $proposed['date']     = ( in_array( 'noindex', (array) ( $opts['date_archive_robots'] ?? array() ), true ) || $rm_oui( 'disable_date_archives' ) ) ? array( 'noindex' ) : array();
                    $proposed['search']   = $rm_oui( 'noindex_search' ) ? array( 'noindex' ) : array();
                }
                break;

            case 'aioseo':
                $raw = get_option( 'aioseo_options', '' );
                $opts = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
                // v1.1.24 : AIOSEO 4 keeps the category and tag settings in a second option
                // (aioseo_options_dynamic), and a « noindex » only applies when « use default settings »
                // is off: with it on, the global setting decides.
                $raw_dyn = get_option( 'aioseo_options_dynamic', '' );
                $dyn     = is_string( $raw_dyn ) ? json_decode( $raw_dyn, true ) : $raw_dyn;
                if ( is_array( $opts ) ) {
                    $aio_global = $opts['searchAppearance']['advanced']['globalRobotsMeta'] ?? array();
                    $aio_global = ( is_array( $aio_global ) && empty( $aio_global['default'] ) && ! empty( $aio_global['noindex'] ) );
                    $aio_noindex = function ( $robots ) use ( $aio_global ) {
                        if ( ! is_array( $robots ) ) { return null; }
                        return ( ! array_key_exists( 'default', $robots ) || empty( $robots['default'] ) ) ? ! empty( $robots['noindex'] ) : $aio_global;
                    };
                    $aio_lus = array(
                        'category' => ( is_array( $dyn ) ? ( $dyn['searchAppearance']['taxonomies']['category']['advanced']['robotsMeta'] ?? null ) : null ) ?? ( $opts['searchAppearance']['taxonomies']['category']['advanced']['robotsMeta'] ?? null ),
                        'post_tag' => ( is_array( $dyn ) ? ( $dyn['searchAppearance']['taxonomies']['post_tag']['advanced']['robotsMeta'] ?? null ) : null ) ?? ( $opts['searchAppearance']['taxonomies']['post_tag']['advanced']['robotsMeta'] ?? null ),
                        'author'   => $opts['searchAppearance']['archives']['author']['advanced']['robotsMeta'] ?? null,
                        'date'     => $opts['searchAppearance']['archives']['date']['advanced']['robotsMeta'] ?? null,
                        'search'   => $opts['searchAppearance']['archives']['search']['advanced']['robotsMeta'] ?? null,
                    );
                    foreach ( $aio_lus as $hts_key => $robots ) {
                        $aio_r = $aio_noindex( $robots );
                        if ( null !== $aio_r ) {
                            $proposed[ $hts_key ] = $aio_r ? array( 'noindex' ) : array();
                        }
                    }
                }
                break;

            case 'seopress':
                $sp = get_option( 'seopress_titles_option_name', array() );
                if ( ! is_array( $sp ) ) { $sp = array(); }
                // v1.1.24 : SEOPress writes « noindex » under seopress_titles_tax_titles[taxonomy]['noindex']
                // and, for authors and dates, in flat keys. The keys read until now matched neither, so
                // its « noindex » on author, date or tag archives was lost once it was deactivated.
                if ( ! empty( $sp ) ) {
                    $tax = isset( $sp['seopress_titles_tax_titles'] ) && is_array( $sp['seopress_titles_tax_titles'] ) ? $sp['seopress_titles_tax_titles'] : array();
                    foreach ( array( 'category', 'post_tag' ) as $sp_tax ) {
                        $proposed[ $sp_tax ] = ( ! empty( $tax[ $sp_tax ]['noindex'] ) || ! empty( $tax[ $sp_tax ]['seopress_titles_tax_noindex'] ) ) ? array( 'noindex' ) : array();
                    }
                    $arch = isset( $sp['seopress_titles_archives'] ) && is_array( $sp['seopress_titles_archives'] ) ? $sp['seopress_titles_archives'] : array();
                    $proposed['author'] = ( ! empty( $sp['seopress_titles_archives_author_noindex'] ) || ! empty( $arch['author']['seopress_titles_archives_author_noindex'] ) ) ? array( 'noindex' ) : array();
                    $proposed['date']   = ( ! empty( $sp['seopress_titles_archives_date_noindex'] ) || ! empty( $arch['date']['seopress_titles_archives_date_noindex'] ) ) ? array( 'noindex' ) : array();
                    $proposed['search'] = ! empty( $sp['seopress_titles_archives_search_title_noindex'] ) ? array( 'noindex' ) : array();
                }
                break;
        }

        // Merge with respect: never overwrite existing manual keys
        $new = $current;
        foreach ( $proposed as $key => $val ) {
            if ( isset( $current[ $key ] ) ) {
                $skipped[] = 'archive_robots_' . $key . '_manual';
                continue;
            }
            $new[ $key ] = $val;
            $imported[] = 'archive_robots_' . $key . ( in_array( 'noindex', $val, true ) ? '_noindex' : '_index' );
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log(
                    sprintf( 'Migration Wizard: archive robots %s = %s (depuis %s)', $key, in_array( 'noindex', $val, true ) ? 'noindex' : 'index', $plugin_slug ),
                    'info', 'migration'
                );
            }
        }

        if ( $new !== $current ) {
            update_option( 'htsfree_robots_global', $new, false );
        }

        return array( 'imported' => $imported, 'skipped' => $skipped );
    }

    /* ═══════════════════════════════════════════════════
     *  DEACTIVATE COMPETITOR — Guided plugin deactivation
     * ═══════════════════════════════════════════════════ */

    /**
     * v1.1.24 : addresses the other plugin shortens (no /category/, no product category or product
     * prefix) and Hack The SEO does not: deactivating it would turn them into not-found pages.
     * Read only. The matching Hack The SEO settings are never switched on by the import (they change
     * addresses): the message says which one to switch on, and where.
     *
     * @param string $plugin_slug
     * @return string '' when nothing changes; otherwise the sentence to show.
     */
    public static function risque_adresses( $plugin_slug ) {
        $ext = array( 'categories' => false, 'categories_produits' => false, 'fiches' => false );
        switch ( (string) $plugin_slug ) {
            case 'rank_math':
                $g = get_option( 'rank-math-options-general', array() );
                $g = is_array( $g ) ? $g : array();
                $ext['categories'] = 'on' === (string) ( $g['strip_category_base'] ?? '' );
                if ( in_array( 'woocommerce', (array) get_option( 'rank_math_modules', array() ), true ) ) {
                    $ext['categories_produits'] = 'on' === (string) ( $g['wc_remove_category_base'] ?? '' );
                    $ext['fiches']              = 'on' === (string) ( $g['wc_remove_product_base'] ?? '' );
                }
                break;
            case 'yoast':
                $t = get_option( 'wpseo_titles', array() );
                $ext['categories'] = is_array( $t ) && ! empty( $t['stripcategorybase'] );
                break;
            case 'seopress':
                $tg = get_option( 'seopress_toggle', array() );
                if ( is_array( $tg ) && '1' === (string) ( $tg['toggle-advanced'] ?? '' ) ) {
                    $a = get_option( 'seopress_advanced_option_name', array() );
                    $a = is_array( $a ) ? $a : array();
                    $ext['categories']          = ! empty( $a['seopress_advanced_advanced_category_url'] );
                    $ext['categories_produits'] = ! empty( $a['seopress_advanced_advanced_product_cat_url'] );
                }
                break;
            case 'aioseo':
                $raw = get_option( 'aioseo_options', '' );
                $o   = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
                $ext['categories'] = is_array( $o ) && ! empty( $o['searchAppearance']['advanced']['removeCategoryBase'] );
                break;
        }
        $woo     = class_exists( 'WooCommerce' );
        $reglage = array(
            'categories'          => array( 'htsfree_strip_category_base', __( 'your categories', 'hack-the-seo' ), __( 'Remove /category/ from category URLs', 'hack-the-seo' ) ),
            'categories_produits' => array( 'htsfree_woo_strip_category_base', __( 'your product categories', 'hack-the-seo' ), __( 'Remove /product-category/ from WooCommerce categories', 'hack-the-seo' ) ),
            'fiches'              => array( 'htsfree_woo_strip_product_base', __( 'your products', 'hack-the-seo' ), __( 'Remove the base from product URLs', 'hack-the-seo' ) ),
        );
        $quoi     = array();
        $ou       = array();
        $sans_hts = false;
        foreach ( $ext as $k => $raccourcies ) {
            if ( ! $raccourcies || ( 'categories' !== $k && ! $woo ) || '1' === (string) get_option( $reglage[ $k ][0], '0' ) ) {
                continue;
            }
            $quoi[] = $reglage[ $k ][1];
            $ou[]   = '"' . $reglage[ $k ][2] . '"';
            if ( 'fiches' === $k && class_exists( 'HTSFree_Permalinks' ) && method_exists( 'HTSFree_Permalinks', 'base_fiche_simple' ) && '' === HTSFree_Permalinks::base_fiche_simple() ) {
                $sans_hts = true;
            }
        }
        if ( ! $quoi ) {
            return '';
        }
        $connues = array( 'rank_math' => 'Rank Math', 'yoast' => 'Yoast SEO', 'aioseo' => 'All in One SEO', 'seopress' => 'SEOPress' );
        $nom     = $connues[ (string) $plugin_slug ];
        if ( $sans_hts ) {
            return sprintf(
                /* translators: 1: plugin name, 2: list of shortened address types. */
                __( '%1$s shortens the addresses of %2$s. Deactivating it now would turn them into not-found pages in Google, and Hack The SEO cannot keep these addresses on your site yet. Keep it active.', 'hack-the-seo' ),
                $nom, implode( ', ', $quoi )
            );
        }
        return sprintf(
            /* translators: 1: plugin name, 2: list of shortened address types, 3: list of setting names. */
            __( '%1$s shortens the addresses of %2$s. Deactivating it now would turn them into not-found pages in Google. First switch on %3$s in Hack The SEO Settings: the addresses stay the same.', 'hack-the-seo' ),
            $nom, implode( ', ', $quoi ), implode( ', ', $ou )
        );
    }

    public static function deactivate_competitor( $plugin_slug ) {
        if ( ! class_exists( 'HTSFree_Compat' ) ) {
            return array( 'success' => false, 'error' => __( 'The compatibility module is not loaded.', 'hack-the-seo' ) );
        }

        $plugin_files = HTSFree_Compat::get_plugin_files();
        // v1.1.19 : extension connue mais INACTIVE (detectee par ses seules donnees en base) : il n'y a
        // rien a desactiver. Avant, le client lisait « Unrecognized plugin: yoast » sur un site ou Yoast
        // n'etait meme pas installe.
        $connues = array(
            'rank_math' => 'Rank Math',
            'yoast'     => 'Yoast SEO',
            'aioseo'    => 'All in One SEO',
            'seopress'  => 'SEOPress',
            'tsf'       => 'The SEO Framework',
        );
        if ( ! isset( $plugin_files[ $plugin_slug ] ) && isset( $connues[ $plugin_slug ] ) ) {
            return array(
                'success'          => true,
                /* translators: %s: plugin name. */
                'message'          => sprintf( __( '%s is not active on this site: there is nothing to deactivate.', 'hack-the-seo' ), $connues[ $plugin_slug ] ),
                'already_inactive' => true,
            );
        }
        if ( ! isset( $plugin_files[ $plugin_slug ] ) ) {
            /* translators: %s: plugin slug. */
            return array( 'success' => false, 'error' => sprintf( __( 'Unrecognized plugin: %s', 'hack-the-seo' ), $plugin_slug ) );
        }

        // v1.1.24 : addresses shortened by the other plugin and not by Hack The SEO: refused here,
        // server side, for every button that deactivates.
        $adresses = self::risque_adresses( $plugin_slug );
        if ( '' !== $adresses ) {
            return array( 'success' => false, 'blocage' => true, 'error' => $adresses );
        }

        $plugin_name = $plugin_files[ $plugin_slug ]['name'];
        // Deactivate all active files (free + pro)
        $all_files   = isset( $plugin_files[ $plugin_slug ]['files'] )
                     ? $plugin_files[ $plugin_slug ]['files']
                     : array( $plugin_files[ $plugin_slug ]['file'] );

        if ( ! function_exists( 'deactivate_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // Check if any are active
        $active = array_filter( $all_files, 'is_plugin_active' );
        if ( empty( $active ) ) {
            /* translators: %s: plugin name. */
            return array( 'success' => true, 'message' => sprintf( __( '%s is already deactivated.', 'hack-the-seo' ), $plugin_name ), 'already_inactive' => true );
        }

        /*
         * v1.1.18 : en multisite, deactivate_plugins() sans troisieme argument
         * desactive AUSSI pour tout le reseau. L'administrateur d'un sous-site ne
         * touche qu'a son site ; une extension activee pour le reseau exige les
         * droits du super-administrateur.
         */
        $network = is_multisite() ? array_values( array_filter( $active, 'is_plugin_active_for_network' ) ) : array();
        if ( ! empty( $network ) && ! current_user_can( 'manage_network_plugins' ) ) {
            /* translators: 1: plugin name, 2: comma-separated list of plugin files still active. */
            return array( 'success' => false, 'error' => sprintf( __( 'Could not deactivate %1$s (%2$s)', 'hack-the-seo' ), $plugin_name, implode( ', ', $network ) ) );
        }
        $site = array_values( array_diff( $active, $network ) );
        if ( ! empty( $site ) ) {
            deactivate_plugins( $site, false, false );
        }
        if ( ! empty( $network ) ) {
            deactivate_plugins( $network, false, true );
        }

        // Verify
        $still_active = array_filter( $active, 'is_plugin_active' );
        if ( ! empty( $still_active ) ) {
            // v1.1.24 : the screen shows the plugin name only; the file path goes to the log.
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( sprintf( 'Migration Wizard: %s still active after deactivation (%s)', $plugin_name, implode( ', ', $still_active ) ), 'warning', 'migration' );
            }
            /* translators: %s: plugin name. */
            return array( 'success' => false, 'error' => sprintf( __( 'Could not deactivate %s. Try again from the WordPress Plugins page.', 'hack-the-seo' ), $plugin_name ) );
        }

        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
 sprintf( 'Migration Wizard: %s deactivated successfully (%s)', $plugin_name, implode( ', ', $active ) ),
                'success', 'migration'
            );
        }

        /* translators: %s: plugin name. */
        return array( 'success' => true, 'message' => sprintf( __( '%s deactivated successfully.', 'hack-the-seo' ), $plugin_name ), 'plugin' => $plugin_name );
    }

    /* ═══════════════════════════════════════════════════
     *  AJAX HANDLERS
     * ═══════════════════════════════════════════════════ */

    private function verify_ajax() {
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( __( 'Access denied', 'hack-the-seo' ) );
        check_ajax_referer( self::NONCE, 'nonce' );
    }

    public function ajax_detect() {
        // Le controle d'acces AVANT le tampon : verify_ajax() se termine par un
        // wp_die() quand le nonce est invalide, ce qui saute les ob_end_clean()
        // plus bas et laissait le tampon ouvert — PHP le vidait alors en fin de
        // script, a cote du corps JSON, exactement le contraire du but recherche.
        $this->verify_ajax();
        ob_start();
        try {
            $plugins = self::detect_plugins();

            // Fallback : si HTS_Compat ne trouve rien, détecter via postmeta directement
            if ( empty( $plugins ) ) {
                global $wpdb;
                // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fallback competitor detection: direct COUNT on core postmeta with literal meta keys (no user input); one-shot read, no core API, object caching not applicable.
                // RankMath : check if meta keys exist in DB even if plugin class not loaded yet
                $rm = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'rank_math_title' LIMIT 1" );
                if ( $rm > 0 ) $plugins['rank_math'] = 'Rank Math';
                // Yoast
                $yo = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_wpseo_title' LIMIT 1" );
                if ( $yo > 0 ) $plugins['yoast'] = 'Yoast SEO';
                // AIOSEO
                $ai = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_aioseo_title' LIMIT 1" );
                if ( $ai > 0 ) $plugins['aioseo'] = 'All in One SEO';
                // SEOPress
                $sp = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_seopress_titles_title' LIMIT 1" );
                if ( $sp > 0 ) $plugins['seopress'] = 'SEOPress';
                // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            }

            $data = array();
            // v1.1.19 : une extension peut n'etre detectee que par ses DONNEES restees en base (repli
            // ci-dessus). L'etape « desactiver » doit le savoir : on ne desactive pas ce qui ne tourne pas.
            $actives = self::detect_plugins();
            foreach ( $plugins as $slug => $name ) {
                // HTS_Compat détecte plus de plugins que le wizard ne sait
                // importer (The SEO Framework n'a pas de table de
                // correspondance ici). On le dit au lieu de proposer un import
                // qui ne reprendrait rien : la reprise en main et la
                // désactivation, elles, restent disponibles.
                $supported = isset( self::$meta_map[ $slug ] );
                $data[ $slug ] = array(
                    'name'      => $name,
                    'active'    => isset( $actives[ $slug ] ),
                    'supported' => $supported,
                    'counts'    => $supported
                        ? self::count_data( $slug )
                        : self::count_data( '__none__' ),
                );
            }

            // Un notice PHP émis par un plugin tiers pendant la détection
            // corromprait le JSON : on jette le tampon avant de répondre.
            ob_end_clean();
            wp_send_json_success( $data );
        } catch ( \Throwable $e ) {
            ob_end_clean();
            /* translators: 1: error message, 2: file name, 3: line number. */
            wp_send_json_error( sprintf( __( 'Detection error: %1$s (%2$s:%3$d)', 'hack-the-seo' ), $e->getMessage(), basename( $e->getFile() ), $e->getLine() ) );
        }
    }

    public function ajax_import_batch() {
        $this->verify_ajax();
        $plugin    = sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
        $data_type = sanitize_text_field( wp_unslash( $_POST['data_type'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
        $offset    = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler; value is an integer id fully sanitized by the (int) cast.

        if ( ! $plugin || ! $data_type ) {
            wp_send_json_error( __( 'Missing parameters', 'hack-the-seo' ) );
        }

        // Create backup on first batch
        if ( $offset === 0 ) {
            self::create_backup();
        }

        $result = self::import_meta_batch( $plugin, $data_type, $offset );
        wp_send_json_success( $result );
    }

    public function ajax_import_redirects() {
        $this->verify_ajax();
        $plugin = sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
        if ( ! $plugin ) wp_send_json_error( __( 'Missing plugin', 'hack-the-seo' ) );

        $result = self::import_redirections( $plugin );

        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
 sprintf( 'Migration Wizard: %d redirects imported from %s (%d skipped, %d errors)',
                    $result['imported'], $plugin, $result['skipped'], $result['errors'] ),
                'success', 'migration'
            );
        }

        // Cleanup automatique de l'offre d'import après un import réussi : le
        // bandeau « ce plugin est désactivé, importez ses redirections » n'a
        // plus lieu d'être.
        $imported = isset( $result['imported'] ) ? (int) $result['imported'] : 0;
        if ( $imported > 0 ) {
            $offer_slug_map = self::offer_slug_map();
            $import_slug    = self::normalize_source( $plugin );
            $offer_slug     = isset( $offer_slug_map[ $import_slug ] ) ? $offer_slug_map[ $import_slug ] : $plugin;
            $offers = get_option( 'htsfree_pending_import_offers', array() );
            if ( is_array( $offers ) && isset( $offers[ $offer_slug ] ) ) {
                unset( $offers[ $offer_slug ] );
                update_option( 'htsfree_pending_import_offers', $offers, false );
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( sprintf( 'Import offer auto-cleaned for %s after successful import (%d rules)', $offer_slug, $imported ), 'info', 'redirects' );
                }
            }
        }

        wp_send_json_success( $result );
    }

    public function ajax_apply_takeover() {
        $this->verify_ajax();
        $features = isset( $_POST['features'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['features'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
        // v1.1.18 : une reprise en main sans import prealable doit rester annulable.
        if ( ! get_option( self::OPTION_BACKUP ) ) {
            self::create_backup();
        }
        $settings = self::apply_takeover( $features );

        // Save final report
        $report = array(
            'timestamp' => time(),
            'date'      => current_time( 'mysql' ),
            'plugin'    => sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
            'features'  => $features,
            'settings'  => $settings,
        );
        update_option( self::OPTION_REPORT, $report );
        update_option( self::OPTION_STATE, 'completed' );

        wp_send_json_success( $report );
    }

    /**
     * v1.1.19 — appliquer=1 corrige ; sinon renvoie seulement la liste (aucune ecriture).
     */
    /**
     * v1.1.19 — « Restore the previous values ».
     */
    public function ajax_repair_undo() {
        $this->verify_ajax();
        wp_send_json_success( self::annuler_derniere_reparation() );
    }

    public function ajax_repair_imported() {
        $this->verify_ajax();
        $appliquer = isset( $_POST['appliquer'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['appliquer'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
        wp_send_json_success( self::reparer_valeurs_importees( $appliquer ) );
    }

    public function ajax_rollback() {
        $this->verify_ajax();
        $result = self::rollback();
        wp_send_json_success( $result );
    }

    public function ajax_import_globals() {
        $this->verify_ajax();
        $plugin = sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
        if ( ! $plugin ) wp_send_json_error( __( 'Missing plugin', 'hack-the-seo' ) );
        $result = self::import_global_settings( $plugin );
        wp_send_json_success( $result );
    }

    /**
     * Import du schema (LocalBusiness + Organization + AggregateRating), avec
     * repli sur le JSON-LD de la page d'accueil (loopback du site).
     */
    public function ajax_import_schema() {
        $this->verify_ajax();
        $plugin = sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
        if ( ! $plugin ) wp_send_json_error( __( 'Missing plugin', 'hack-the-seo' ) );
        wp_send_json_success( self::import_schema_settings( $plugin ) );
    }

    public function ajax_deactivate_competitor() {
        $this->verify_ajax();
        $plugin = sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this handler.
        if ( ! $plugin ) wp_send_json_error( __( 'Missing plugin', 'hack-the-seo' ) );
        $result = self::deactivate_competitor( $plugin );
        if ( $result['success'] ) {
            wp_send_json_success( $result );
        } else {
            wp_send_json_error( $result['error'] ?? 'Erreur inconnue' );
        }
    }

    /* ═══════════════════════════════════════════════════
     *  ADMIN NOTICE — Prompt migration
     * ═══════════════════════════════════════════════════ */

    /**
     * AJAX : masquer la notice de migration persistante (report de 30 jours).
     */
    /**
     * Sommes-nous sur un ecran ou ce plugin a le droit de parler ?
     *
     * @param bool $avec_extensions Admettre aussi la liste des extensions.
     * @return bool
     */
    private static function sur_ecran_hts( $avec_extensions = false ) {
        $ecran = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $ecran ) {
            return false;
        }
        $id = (string) $ecran->id;
        if ( false !== strpos( $id, 'hack-the-seo' ) || false !== strpos( $id, '_page_htsfree-' ) ) {
            return true;
        }
        return $avec_extensions && 'plugins' === $id;
    }

    /**
     * Rend la croix du coeur PERSISTANTE pour un bandeau donne.
     *
     * `is-dismissible` seul est decoratif : le coeur retire le bandeau du DOM et
     * rien n'est enregistre, si bien qu'il revient au rechargement suivant. On
     * ecoute donc la croix que le coeur injecte et on enregistre la fermeture.
     * C'est aussi ce qui remplace le bouton de fermeture maison : il faisait
     * DOUBLON avec celui du coeur (deux croix superposees) et seul le sien
     * persistait.
     *
     * @param string $id  Identifiant DOM du bandeau.
     * @param string $cle Cle d'enregistrement cote serveur.
     * @return void
     */
    private static function fermeture_persistante( $id, $cle ) {
        htsfree_inline_js(
            '(function(){var n=document.getElementById(' . wp_json_encode( $id ) . ');if(!n)return;'
            . 'n.addEventListener("click",function(e){var c=e.target.closest?e.target.closest(".notice-dismiss"):null;if(!c)return;'
            . 'var fd=new FormData();fd.append("action","htsfree_dismiss_migration_notice");'
            . 'fd.append("cle",' . wp_json_encode( $cle ) . ');'
            . 'fd.append("nonce",' . wp_json_encode( wp_create_nonce( self::NONCE ) ) . ');'
            . 'fetch(ajaxurl,{method:"POST",body:fd});});})();'
        );
    }

    public function ajax_dismiss_migration_notice() {
        $this->verify_ajax();
        // Liste blanche : la cle vient du navigateur, elle ne doit pas pouvoir
        // designer une option arbitraire.
        $cles = array(
            'migration' => 'htsfree_migration_notice_dismissed',
            'reassure'  => 'htsfree_migration_reassure_dismissed',
        );
        $cle = isset( $_POST['cle'] ) ? sanitize_key( wp_unslash( $_POST['cle'] ) ) : 'migration'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via verify_ajax() which calls check_ajax_referer() at the top of this method.
        $option = isset( $cles[ $cle ] ) ? $cles[ $cle ] : $cles['migration'];
        update_option( $option, time(), false );
        wp_send_json_success();
    }

    public function maybe_show_notice() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        if ( get_option( self::OPTION_STATE ) === 'completed' ) return;
        if ( ! HTSFree_Compat::has_competing_plugin() ) return;

		// GUIDELINE 11 — garde d'ecran POSITIVE. Un bandeau du plugin ne parle que
		// sur les ecrans du plugin. L'ancienne garde se contentait d'EXCLURE deux
		// pages : le bandeau sortait donc sur le tableau de bord, les extensions,
		// l'edition d'articles, la mediatheque, les reglages... Mesure avant
		// correctif : 425 octets de bandeau sur 8 ecrans du coeur.
		$hts_ecran = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $hts_ecran ) {
			return;
		}
		$hts_id = (string) $hts_ecran->id;
		if ( false === strpos( $hts_id, 'hack-the-seo' ) && false === strpos( $hts_id, '_page_htsfree-' ) ) {
			return;
		}

        $screen = $hts_ecran;
        if ( strpos( $hts_id, 'htsfree-migration' ) !== false ) return;
        if ( strpos( $hts_id, 'htsfree-onboarding' ) !== false ) return;
        /*
         * Ecran « Recouvrements » : ce bandeau y etait un TROISIEME message
         * disant la meme chose que l'encadre bleu de la page, et son lien
         * « Choisir qui gere quoi » pointait vers la page ou l'on se trouve
         * deja. Trois bandeaux empiles pour une seule idee, c'est du bruit.
         */
        if ( strpos( $hts_id, 'htsfree-coexistence' ) !== false ) return;

        $competitor = HTSFree_Compat::get_competing_name();
        $url = admin_url( 'admin.php?page=htsfree-migration-wizard' );

        // v3.32.56 Fix #2 — Si l'onboarding est terminé ET que l'import a été fait (import_choice='yes'),
        // l'invite « importez vos données » est absurde puisque c'est déjà fait. À la place, on affiche
        // une notice success de RÉASSURANCE invitant à désactiver/supprimer le concurrent en sécurité,
        // avec un bouton qui appelle l'AJAX htsfree_wizard_deactivate EXISTANT (réutilise ajax_deactivate_competitor).
        // Signaux réutilisés (pas de nouveau flag) :
        //   - hts_onboarding_done (timestamp posé par l'onboarding)
        //   - hts_onboarding_identity.import_choice (posé par hts_onboarding_confirm_identity en .52)
        // Si import_choice='no' (refus explicite) OU onboarding pas fait → comportement actuel inchangé.
        /*
         * SIGNAL CORRIGE. Cette condition lisait hts_onboarding_identity, une
         * option qu'AUCUN fichier de cette extension n'ecrit : elle etait donc
         * fausse a jamais, et le bandeau de reassurance qu'elle gouverne — le
         * seul endroit qui dit « votre import est fait, vous pouvez garder les
         * deux » — n'a jamais ete affiche. Le commentaire d'origine l'avoue a
         * demi-mot : le poseur cite etait un handler du plugin payant, jamais
         * porte ici.
         *
         * On lit desormais le signal REEL, celui que ajax_apply_takeover ecrit a
         * la fin d'un import : OPTION_STATE vaut 'completed'.
         */
        $ob_imported = ( 'completed' === get_option( self::OPTION_STATE, 'not_started' ) );

        if ( $ob_imported ) {
            // v3.33.0 — GARDE-FOU SCHEMA : ne PAS afficher le bouton "Désactiver" si on a
            // détecté un LocalBusiness chez le concurrent MAIS qu'on ne l'a PAS encore
            // importé côté HTS (option hts_schema_local_business vide). Désactiver dans
            // ce cas = perdre les étoiles Google. À la place, avertir + lien vers wizard.
            $hts_local = get_option( 'htsfree_schema_local_business', array() );
            $hts_has_local = is_array( $hts_local ) && ! empty( $hts_local['name'] );
            // On vérifie le payload schema enregistré au moment de la migration
            if ( get_option( 'htsfree_migration_reassure_dismissed' ) ) {
                return;
            }

            $last_schema_import = get_option( 'htsfree_migration_schema_last_result', array() );
            $concurrent_had_local = is_array( $last_schema_import )
                && ! empty( $last_schema_import['concurrent_had_local'] );
            $unsafe_to_deactivate = $concurrent_had_local && ! $hts_has_local;

            // Slug exact du concurrent encore actif (array_key_first PHP 7.3+, plugin minPHP 7.4)
            $detected_slugs = HTSFree_Compat::detect();
            $slug = ! empty( $detected_slugs ) ? (string) array_key_first( $detected_slugs ) : '';
            // Nonce EXACT attendu par ajax_deactivate_competitor → verify_ajax() → check_ajax_referer( self::NONCE, 'nonce' )
            $deact_nonce = wp_create_nonce( self::NONCE );
            $extensions_url = admin_url( 'plugins.php' );
            $wizard_url     = admin_url( 'admin.php?page=htsfree-migration-wizard' );

            // v1.1.24 : addresses shortened by the other plugin and not by Hack The SEO: no button.
            $risque = '' !== $slug ? self::risque_adresses( $slug ) : '';
            if ( '' !== $risque ) {
                echo '<div class="notice notice-warning is-dismissible" id="hts-onb-reassure-notice"><p><strong>Hack The SEO</strong>: ' . esc_html( $risque ) . '</p></div>';
                self::fermeture_persistante( 'hts-onb-reassure-notice', 'reassure' );
                return;
            }

            if ( $unsafe_to_deactivate ) {
                // BLOQUE le bouton — schema non migré, désactiver casserait LocalBusiness
                echo '<div class="notice notice-warning is-dismissible" id="hts-onb-reassure-notice">';
                /* translators: %s: competing plugin name. */
                echo '<p><strong>Hack The SEO</strong>: ' . esc_html( sprintf( /* translators: %s: competing plugin name. */ __( 'your SEO data has been imported from %s, ', 'hack-the-seo' ), $competitor ) );
                echo wp_kses( __( 'but your <strong>business listing</strong> (LocalBusiness) could not be imported automatically. ', 'hack-the-seo' ), array( 'strong' => array() ) );
                /* translators: %s: competing plugin name. */
                echo wp_kses( sprintf( /* translators: %s: competing plugin name. */ __( 'To avoid losing your Google stars, finish the setup before deactivating %s.</p>', 'hack-the-seo' ), esc_html( $competitor ) ), array( 'p' => array() ) );
                echo '<p><a href="' . esc_url( $wizard_url ) . '" class="button">' . esc_html__( 'Open the migration wizard', 'hack-the-seo' ) . '</a></p>';
                echo '</div>';
                self::fermeture_persistante( 'hts-onb-reassure-notice', 'reassure' );
                return;
            }

            echo '<div class="notice notice-success is-dismissible" id="hts-onb-reassure-notice">';
            /* translators: %s: competing plugin name. */
            echo '<p><strong>Hack The SEO</strong>: ' . esc_html( sprintf( /* translators: %s: competing plugin name. */ __( 'your SEO data has been imported from %s. ', 'hack-the-seo' ), $competitor ) );
            /* translators: %s: competing plugin name. */
            echo wp_kses( sprintf( /* translators: %s: competing plugin name. */ __( 'You can now <strong>deactivate %s</strong> safely', 'hack-the-seo' ), esc_html( $competitor ) ), array( 'strong' => array() ) );
            /* translators: %s: URL to the Plugins screen. */
            echo ' (' . wp_kses( sprintf( /* translators: %s: URL to the Plugins screen. */ __( 'or <a href="%s">delete it under Plugins</a>', 'hack-the-seo' ), esc_url( $extensions_url ) ), array( 'a' => array( 'href' => array() ) ) ) . ').';
            echo ' ' . esc_html__( 'You can reinstall it later if needed.', 'hack-the-seo' ) . '</p>';
            /*
             * L'ALTERNATIVE MANQUAIT. Ce bandeau ne proposait qu'une suite :
             * desactiver. C'etait la seule voie du temps ou HTS se voulait le
             * seul plugin SEO du site. Depuis, la cohabitation est le
             * comportement PAR DEFAUT — garder les deux est aussi valide, et
             * c'est meme l'argument principal de la fiche wordpress.org. Un
             * bandeau qui n'offre qu'une porte pousse l'utilisateur vers une
             * decision qu'il n'a pas besoin de prendre.
             */
            echo '<p>' . wp_kses(
                sprintf(
                    /* translators: 1: competing plugin name. 2: URL of the Overlaps screen. */
                    __( 'Or keep both: Hack The SEO steps aside wherever %1$s is in charge, so nothing is emitted twice. <a href="%2$s">Choose who handles what</a>.', 'hack-the-seo' ),
                    esc_html( $competitor ),
                    esc_url( admin_url( 'admin.php?page=htsfree-coexistence' ) )
                ),
                array( 'a' => array( 'href' => array() ) )
            ) . '</p>';
            /* translators: %s: competing plugin name. */
            echo '<p><button type="button" class="button button-primary" id="hts-onb-deactivate-competitor">' . sprintf( esc_html__( 'Deactivate %s now', 'hack-the-seo' ), esc_html( $competitor ) ) . '</button></p>';
            /* translators: %s: competing plugin name. */
            $deact_label = sprintf( __( 'Deactivate %s now', 'hack-the-seo' ), $competitor );
            htsfree_inline_js( '(function(){var b=document.getElementById("hts-onb-deactivate-competitor");if(!b)return;b.addEventListener("click",function(){b.disabled=true;b.textContent=' . wp_json_encode( __( 'Deactivating…', 'hack-the-seo' ) ) . ';var fd=new FormData();fd.append("action","htsfree_wizard_deactivate");fd.append("plugin",' . wp_json_encode( $slug ) . ');fd.append("nonce",' . wp_json_encode( $deact_nonce ) . ');fetch(ajaxurl,{method:"POST",body:fd}).then(function(r){return r.json();}).then(function(res){if(res&&res.success){location.reload();}else{b.disabled=false;b.textContent=' . wp_json_encode( $deact_label ) . ';}}).catch(function(){b.disabled=false;b.textContent=' . wp_json_encode( $deact_label ) . ';});});})();' );
            echo '</div>';
            self::fermeture_persistante( 'hts-onb-reassure-notice', 'reassure' );
            return;
        }

        // ── Track first detection date ──
        $first_seen = get_option( 'htsfree_migration_first_detected' );
        if ( ! $first_seen ) {
            update_option( 'htsfree_migration_first_detected', time(), false );
            $first_seen = time();
        }

        $days_since = floor( ( time() - (int) $first_seen ) / DAY_IN_SECONDS );

        // ── Persistent notice after 7 days ──
        if ( $days_since >= 7 ) {
            $dismissed = get_option( 'htsfree_migration_notice_dismissed' );
            if ( $dismissed ) {
                $dismissed_time = (int) $dismissed;
                $days_dismissed = floor( ( time() - $dismissed_time ) / DAY_IN_SECONDS );
                if ( $days_dismissed < 30 ) return; // Respect 30-day snooze
                // Re-show after 30 days
                delete_option( 'htsfree_migration_notice_dismissed' );
            }

            // is-dismissible du coeur, et pas un bouton de fermeture maison : un
            // bandeau qu'on ne peut pas fermer avec le mecanisme standard de
            // WordPress est precisement ce que la guideline 11 refuse.
            /*
             * TON REECRIT. L'ancienne version comptait les jours (« It has been
             * 12 days ») et fermait sur une menace de perte de donnees : un
             * decompte de culpabilite plus une menace, pour une action qui est
             * facultative et annulable. Elle etait aussi PERIMEE depuis la
             * 1.1.0 : l'extension cohabite desormais avec le plugin concurrent,
             * donc rien n'est perdu si l'on n'importe pas.
             *
             * On dit ce qu'on APPORTE, pas ce qu'on risque. Le decompte de jours
             * est supprime : il ne renseignait personne et ne servait qu'a peser.
             * Bandeau d'information, plus d'avertissement.
             */
            echo '<div class="notice notice-info is-dismissible" id="hts-migration-persistent-notice">';
            echo '<p><strong>Hack The SEO</strong>: ';
            /* translators: %s: competing plugin name. */
            echo esc_html( sprintf( /* translators: %s: competing plugin name. */ __( '%s still handles your titles and descriptions, and that is fine. ', 'hack-the-seo' ), $competitor ) );
            echo '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Copy your SEO data across', 'hack-the-seo' ) . '</a> ';
            echo esc_html__( 'whenever you like: it takes one pass, it changes nothing in the other plugin, and it can be undone.', 'hack-the-seo' ) . '</p>';
            echo '</div>';
            self::fermeture_persistante( 'hts-migration-persistent-notice', 'migration' );
            return;
        }

        // ── Notice standard, masquable (7 premiers jours) ──
        // Sa croix persiste, comme celle de l'escalade et sur la MEME cle : c'est
        // le meme message. Fermer le bandeau du jour 2 met donc aussi en sommeil
        // celui du jour 7, ce qui est ce qu'un utilisateur attend d'une croix.
        if ( get_option( 'htsfree_migration_notice_dismissed' ) ) {
            return;
        }
        /*
         * TON REECRIT, meme raison que le bandeau d'escalade ci-dessus. La
         * seconde ligne, en ambre, enumerait ce qui « serait perdu » : elle
         * decrivait un danger que l'extension ELLE-MEME empeche depuis la 1.1.0,
         * et elle disait « avant de le desinstaller » alors qu'on ne demande
         * plus a personne de desinstaller quoi que ce soit.
         *
         * La seconde ligne dit maintenant ce qui rassure vraiment : l'autre
         * plugin n'est pas touche, et l'operation s'annule.
         */
        echo '<div class="notice notice-info is-dismissible" id="hts-migration-early-notice">';
        echo '<p><strong>Hack The SEO</strong>: ';
        /* translators: %s: competing plugin name. */
        echo esc_html( sprintf( /* translators: %s: competing plugin name. */ __( '%s detected. ', 'hack-the-seo' ), $competitor ) );
        echo '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Copy your SEO data across', 'hack-the-seo' ) . '</a> ';
        echo esc_html__( 'in one pass: your titles, your descriptions, your canonicals and your redirects, with nothing to type again.', 'hack-the-seo' );
        echo '<br><span style="font-size:12px;color:#646970;">' . esc_html__( 'Your other SEO plugin keeps running and is not modified. Hack The SEO steps aside wherever it is in charge, and the import can be undone.', 'hack-the-seo' ) . ' ';
        // Le lien manquait : la phrase disait que HTS s'efface, sans dire OU
        // l'on decide de cela. L'ecran existe depuis la 1.1.0, il etait juste
        // invisible.
        echo '<a href="' . esc_url( admin_url( 'admin.php?page=htsfree-coexistence' ) ) . '">' . esc_html__( 'Choose who handles what', 'hack-the-seo' ) . '</a></span>';
        echo '</p></div>';
        self::fermeture_persistante( 'hts-migration-early-notice', 'migration' );
    }

    /** v3.6.9: Import from Redirection plugin (John Godley) — wp_redirection_items */
    private static function import_redirections_redirection_plugin() {
        global $wpdb;
        $rd = $wpdb->prefix . 'redirection_items';
        $ht = $wpdb->prefix . 'hts_redirects';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are internal constants ($wpdb->prefix + a hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot migration import, no core API, object caching not applicable.
        if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s", DB_NAME, $rd ) ) ) {
            return array( 'imported' => 0, 'skipped' => 0, 'errors' => 0 );
        }
        $rows = $wpdb->get_results( "SELECT * FROM {$rd} WHERE status='enabled'" );
        $i = 0; $s = 0; $e = 0;
        foreach ( $rows as $r ) {
            if ( ( $r->action_type ?? '' ) !== 'url' ) { $s++; continue; }
            // v1.0.15 — clé canonique = celle que le front recalcule (md5(normalize_url())),
            // sinon la règle importée n'est jamais déclenchée. Jamais sur un motif regex.
            $is_regex_g = (int) ( $r->regex ?? 0 );
            $src = $is_regex_g ? self::regex_import_source( $r->url ) : '/' . ltrim( $r->url, '/' ); // v1.1.18
            if ( ! $is_regex_g ) {
                $src = self::canonical_import_source( $src );
                if ( '' === $src ) { $s++; continue; }
            }
            $tgt = $r->action_data;
            if ( substr( $tgt, 0, 1 ) === '{' ) { $d = json_decode( $tgt, true ); $tgt = $d['url'] ?? ''; }
            if ( empty( $tgt ) ) { $e++; continue; }
            $hash = md5( $src );
            if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$ht} WHERE source_hash=%s", $hash ) ) ) { $s++; continue; }
            $code = in_array( (int)( $r->action_code ?? 301 ), array(301,302,307,410), true ) ? (int) $r->action_code : 301;
            // v3.32.6 — Validation pre-insert (refuse orphelines + invalides)
            $_v32check = self::validate_redirect_entry( $src, $tgt );
            if ( ! $_v32check['valid'] ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( sprintf( 'Import redirect REFUSED (redirection_john_godley): source="%s" target="%s" reason="%s"', $src, $tgt, $_v32check['reason'] ), 'warning', 'migration' );
                }
                $e++; continue;
            }
            $ok = $wpdb->insert( $ht, array( 'source_url' => $src, 'source_hash' => $hash, 'target_url' => esc_url_raw( $tgt ), 'redirect_type' => $code, 'is_regex' => $is_regex_g, 'origin' => 'import', 'enabled' => 1, 'notes' => '[src=redirection_john_godley] Redirection (John Godley) #' . $r->id ) );
            if ( $ok ) $i++; else $e++;
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( function_exists( 'htsfree_add_log' ) ) htsfree_add_log( "Import Redirection: {$i} imp, {$s} skip", 'success', 'migration' );
        return array( 'imported' => $i, 'skipped' => $s, 'errors' => $e );
    }

    /** v3.6.9: Import from Safe Redirect Manager (CPT redirect_rule) */
    private static function import_redirections_safe_redirect_manager() {
        global $wpdb;
        $ht = $wpdb->prefix . 'hts_redirects';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are internal constants ($wpdb->prefix + a hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot migration import, no core API, object caching not applicable.
        $posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type=%s AND post_status='publish'", 'redirect_rule' ) );
        $i = 0; $s = 0; $e = 0;
        foreach ( $posts as $p ) {
            $from = get_post_meta( $p->ID, '_redirect_rule_from', true );
            $to = get_post_meta( $p->ID, '_redirect_rule_to', true );
            if ( empty( $from ) || empty( $to ) ) { $e++; continue; }
            // v1.0.15 — clé canonique = celle que le front recalcule, sinon règle morte.
            $src = self::canonical_import_source( '/' . ltrim( $from, '/' ) );
            if ( '' === $src ) { $s++; continue; }
            $hash = md5( $src );
            if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$ht} WHERE source_hash=%s", $hash ) ) ) { $s++; continue; }
            $code = (int) get_post_meta( $p->ID, '_redirect_rule_status_code', true );
            if ( ! in_array( $code, array(301,302,307,410), true ) ) $code = 301;
            // v3.32.6 — Validation pre-insert (refuse orphelines + invalides)
            $_v32check = self::validate_redirect_entry( $src, $to );
            if ( ! $_v32check['valid'] ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( sprintf( 'Import redirect REFUSED (safe_redirect_manager): source="%s" target="%s" reason="%s"', $src, $to, $_v32check['reason'] ), 'warning', 'migration' );
                }
                $e++; continue;
            }
            $ok = $wpdb->insert( $ht, array( 'source_url' => $src, 'source_hash' => $hash, 'target_url' => esc_url_raw( $to ), 'redirect_type' => $code, 'is_regex' => 0, 'origin' => 'import', 'enabled' => 1, 'notes' => '[src=safe_redirect_manager] Safe Redirect Manager #' . $p->ID ) );
            if ( $ok ) $i++; else $e++;
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return array( 'imported' => $i, 'skipped' => $s, 'errors' => $e );
    }

    /** v3.6.9: Import from Simple 301 Redirects + EPS 301 (wp_options based) */
    private static function import_redirections_simple_options() {
        global $wpdb;
        $ht = $wpdb->prefix . 'hts_redirects';
        $i = 0; $s = 0; $e = 0;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is an internal constant ($wpdb->prefix + a hardcoded suffix), not user input; user values are bound via $wpdb->prepare(). One-shot migration import, no core API, object caching not applicable.
        $simple = get_option( '301_redirects', array() );
        if ( is_array( $simple ) ) {
            foreach ( $simple as $from => $to ) {
                // v1.0.15 — clé canonique = celle que le front recalcule, sinon règle morte.
                $src = self::canonical_import_source( '/' . ltrim( $from, '/' ) );
                if ( '' === $src ) { $s++; continue; }
                $hash = md5( $src );
                if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$ht} WHERE source_hash=%s", $hash ) ) ) { $s++; continue; }
                // v3.32.6 — Validation pre-insert (refuse orphelines + invalides)
                $_v32check = self::validate_redirect_entry( $src, $to );
                if ( ! $_v32check['valid'] ) {
                    if ( function_exists( 'htsfree_add_log' ) ) {
                        htsfree_add_log( sprintf( 'Import redirect REFUSED (simple_301): source="%s" target="%s" reason="%s"', $src, $to, $_v32check['reason'] ), 'warning', 'migration' );
                    }
                    $e++; continue;
                }
                $ok = $wpdb->insert( $ht, array( 'source_url' => $src, 'source_hash' => $hash, 'target_url' => esc_url_raw( $to ), 'redirect_type' => 301, 'is_regex' => 0, 'origin' => 'import', 'enabled' => 1, 'notes' => '[src=simple_301] Simple 301 Redirects' ) );
                if ( $ok ) $i++; else $e++;
            }
        }
        $eps = get_option( 'eps_301_redirects', array() );
        if ( is_array( $eps ) ) {
            foreach ( $eps as $rule ) {
                if ( ! is_array( $rule ) || empty( $rule['url'] ) || empty( $rule['redirect'] ) ) continue;
                // v1.0.15 — clé canonique = celle que le front recalcule, sinon règle morte.
                $src = self::canonical_import_source( '/' . ltrim( $rule['url'], '/' ) );
                if ( '' === $src ) { $s++; continue; }
                $hash = md5( $src );
                if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$ht} WHERE source_hash=%s", $hash ) ) ) { $s++; continue; }
                // v3.32.6 — Validation pre-insert (refuse orphelines + invalides)
                $_v32check = self::validate_redirect_entry( $src, $rule['redirect'] );
                if ( ! $_v32check['valid'] ) {
                    if ( function_exists( 'htsfree_add_log' ) ) {
                        htsfree_add_log( sprintf( 'Import redirect REFUSED (webfactory_301): source="%s" target="%s" reason="%s"', $src, $rule['redirect'], $_v32check['reason'] ), 'warning', 'migration' );
                    }
                    $e++; continue;
                }
                $ok = $wpdb->insert( $ht, array( 'source_url' => $src, 'source_hash' => $hash, 'target_url' => esc_url_raw( $rule['redirect'] ), 'redirect_type' => self::sanitize_import_redirect_code( $rule['type'] ?? 301 ), 'is_regex' => 0, 'origin' => 'import', 'enabled' => 1, 'notes' => '[src=webfactory_301] 301 Redirects (WebFactory)' ) );
                if ( $ok ) $i++; else $e++;
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return array( 'imported' => $i, 'skipped' => $s, 'errors' => $e );
    }

    /** v3.6.9: Detect all external redirect sources */
    public static function detect_all_redirect_sources() {
        global $wpdb;
        $out = array();
        $checks = array(
            'redirection_plugin' => array( 'suffixe' => 'redirection_items',      'name' => 'Redirection (John Godley)', 'filtre' => 'actives' ),
            'rank_math'          => array( 'suffixe' => 'rank_math_redirections', 'name' => 'Rank Math',                   'filtre' => 'toutes' ),
            'aioseo'             => array( 'suffixe' => 'aioseo_redirects',       'name' => 'All in One SEO',              'filtre' => 'toutes' ),
        );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names/WHERE come from an internal hardcoded $checks map ($wpdb->prefix + hardcoded suffixes), not user input; user values are bound via $wpdb->prepare(). Detection read, no core API, object caching not applicable.
        foreach ( $checks as $key => $c ) {
            if ( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s", DB_NAME, $wpdb->prefix . preg_replace( '/[^a-z0-9_]/', '', (string) $c['suffixe'] ) ) ) ) {
                /* Le relecteur wordpress.org a cite cette ligne : le nom de table ET la
                 * clause WHERE venaient d'un tableau, donc de deux variables dans la
                 * chaine SQL. Les valeurs etaient litterales, mais un lecteur ne peut
                 * pas le savoir en lisant la requete. La clause devient un branchement
                 * sur des chaines ecrites ici, et le nom de table est reconstruit a
                 * partir du prefixe de $wpdb et d'un suffixe filtre. */
                $hts_suffixe = preg_replace( '/[^a-z0-9_]/', '', (string) $c['suffixe'] );
                $hts_table   = $wpdb->prefix . $hts_suffixe;
                if ( 'actives' === $c['filtre'] ) {
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $hts_table = prefixe de $wpdb + suffixe filtre en [a-z0-9_] ; un nom de table ne peut pas etre lie par un placeholder.
                    $ct = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$hts_table} WHERE status = %s", 'enabled' ) );
                } else {
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Idem : seul le nom de table est interpole, il est filtre juste au-dessus.
                    $ct = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$hts_table}" );
                }
                if ( $ct > 0 ) $out[ $key ] = array( 'name' => $c['name'], 'count' => $ct );
            }
        }
        $srm = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type=%s AND post_status='publish'", 'redirect_rule' ) );
        if ( $srm > 0 ) $out['safe_redirect_manager'] = array( 'name' => 'Safe Redirect Manager', 'count' => $srm );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $s301 = get_option( '301_redirects', array() );
        if ( is_array( $s301 ) && count( $s301 ) > 0 ) $out['simple_301'] = array( 'name' => 'Simple 301 Redirects', 'count' => count( $s301 ) );
        return $out;
    }
}

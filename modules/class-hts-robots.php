<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Robots Meta / Indexation Control v4
 *
 * PHILOSOPHY: Noindex is DANGEROUS. The module NEVER suggests noindex
 * on content pages. Only explicit utility pages get noindex.
 *
 * SUGGESTION LOGIC:
 * Content page thin → Réécrire (always)
 * Content page orphan → Intégrer au cocon (always)
 * Content page 0 clic → Optimiser metas (always)
 * Content page not GEO → Enrichir GEO (always)
 * Utility page (CGV, merci, panier...) → Noindex
 *
 * SAFETY:
 *   is_utility_page() = WHITELIST of slugs. Only these get noindex.
 *   is_protected()    = BLACKLIST. These can NEVER be noindexed even manually.
 *   inject_robots_meta() = FINAL NET. Strips noindex from protected at render.
 *
 * For the orchestrator: process ALL suggestions safely. No noindex
 * will ever be suggested on a content page.
 *
 * @since 3.0.0
 */

class HTSFree_Robots {

    const META_KEY         = '_hts_robots_meta';
    const OPTION_GLOBAL    = 'htsfree_robots_global';
    const OPTION_ROBOTSTXT = 'htsfree_robotstxt_custom';

    // v1.1.13 : revision du bloc de robots d'IA propose au blocage dans le
    // robots.txt genere. A incrementer a chaque changement du bloc : c'est elle
    // qui declenche UNE fois la mise a niveau des robots.txt deja enregistres.
    // v1.1.14 : '2026-09-23' — la mise a niveau retire aussi les deux regles
    // qui bloquaient CSS et JavaScript, et regroupe les robots d'IA dans le
    // groupe principal, voir upgrade_stored_robotstxt().
    // v1.1.24 : '2026-12-15' — rejoue la mise a niveau pour retirer la regle du cache.
    const AI_BLOCK_REV        = '2026-12-15';
    const OPTION_AI_BLOCK_REV = 'htsfree_robots_ai_block_rev';

    // v1.0.0 — robots.txt VIRTUEL SEUL. Le sous-système « robots.txt physique »
    // (écriture à la racine, adoption sentinel-gated, cron de réparation) est
    // hors périmètre : le plugin n'écrit RIEN hors de wp-content. Le robots.txt
    // est servi par le filtre 'robots_txt' du cœur WordPress.

    /**
     * v3.32.17 Patch NN Volet 3.2 — Sane defaults for hts_robots_global if no SEO plugin settings were imported.
     * Only sets if the option literally does not exist (false === get_option).
     * NEVER overwrites a manual array (even empty array() — that's a deliberate user choice).
     * Idempotent via guard option hts_robots_defaults_init_v.
     *
     * v1.0.14 — Les archives de contenu (category, post_tag, author, date) ne sont
     * PLUS pré-réglées. Poser noindex d'office à l'activation désindexait les pages
     * /categorie/xxx/ d'un site où elles reçoivent du trafic, et l'assistant de
     * migration considérait ensuite ces clés comme un choix manuel de l'utilisateur
     * (isset($current[$key]) → skipped) : le vrai réglage du plugin concurrent
     * n'était jamais importé. Clé absente = comportement du cœur WordPress
     * (indexable) ET, en coexistence, la balise robots du concurrent est laissée
     * en place (cf. HTS_Meta_Tags, « HTS émet-il son propre robots sur cette
     * requête ? »). Seule la recherche interne garde un défaut noindex (la
     * pagination l'a perdu en v1.1.16, voir ci-dessous).
     */
    public static function maybe_init_archive_defaults() {
        /*
         * v1.1.16 — la pagination n'est PLUS mise en
         * noindex d'office. Google demande de laisser indexables les pages 2, 3...
         * d'une archive : ce sont elles qui menent aux contenus anciens. Un noindex
         * y est traite a terme comme un nofollow, et les contenus profonds finissent
         * par sortir de l'index. Le reglage reste dans l'ecran Robots pour qui le
         * veut. La recherche interne, elle, reste en noindex.
         */
        if ( get_option( 'htsfree_robots_defaults_init_v' ) === '1.1.16' ) {
            return;
        }
        $global = get_option( 'htsfree_robots_global', false );
        if ( false === $global ) {
            // Installation neuve.
            update_option( 'htsfree_robots_global', array(
                'search' => array( 'noindex' ),
            ), false );
        } elseif ( is_array( $global ) && isset( $global['pagination'] ) && array( 'noindex' ) === $global['pagination'] ) {
            // Site existant portant EXACTEMENT l'ancien defaut : on retire la
            // directive. Toute autre valeur (nofollow ajoute, etc.) est un choix de
            // l'utilisateur et n'est pas touchee.
            unset( $global['pagination'] );
            update_option( 'htsfree_robots_global', $global, false );
        }
        update_option( 'htsfree_robots_defaults_init_v', '1.1.16', false );
    }

    /**
     * Explicit utility slugs — the ONLY pages that can get noindex suggestion.
     * This is a closed whitelist. Nothing else gets noindex.
     */
    const UTILITY_SLUGS = array(
        // Legal
        'mentions-legales', 'politique-de-confidentialite', 'cgv', 'cgu',
        'legal-notice', 'privacy-policy', 'terms-and-conditions', 'terms-of-service',
        'cookie-policy', 'politique-cookies', 'rgpd', 'gdpr',
        // Transactional / functional
        'panier', 'cart', 'checkout', 'commande', 'order',
        'mon-compte', 'my-account', 'login', 'connexion', 'register', 'inscription',
        // Post-conversion
        'thank-you', 'merci', 'confirmation', 'remerciement',
        'confirmation-commande', 'order-confirmation',
        // System
        'wp-login', 'wp-admin', 'sitemap', 'feed',
        'sample-page', 'exemple-de-page', 'test',
    );

    public function init() {
        // v3.32.17 Patch NN Volet 3.2 — apply defaults if option never set (idempotent)
        self::maybe_init_archive_defaults();
        // v1.1.13 : remplace, une fois, l'ancien bloc de robots d'IA dans le
        // robots.txt deja enregistre. Avant la garde du module, comme la ligne
        // du dessus : le texte stocke est faux meme quand le module est coupe.
        self::maybe_upgrade_ai_block();

        // ── Cockpit guard: if module is OFF, skip frontend injection ──
        if ( get_option( 'htsfree_module_robots', '1' ) !== '1' ) return;

        // FR-9 / D10 — Coexistence : si un concurrent gère déjà la balise robots,
        // HTS s'efface. Le noindex posé par le client dans son plugin actuel doit
        // survivre : on n'émet rien par-dessus. Surchargeable par l'utilisateur
        // via l'écran de recouvrements.
        if ( ! class_exists( 'HTSFree_Meta_Tags' ) || ! method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' )
            || HTSFree_Meta_Tags::htsfree_owns( 'robots' ) ) {
            // Priorité 0 : AVANT wp_robots() du cœur (wp_head prio 1). À prio 5,
            // le remove_all_filters('wp_robots') arrivait APRÈS l'écho du cœur →
            // DEUX balises meta robots sur les pages noindex (archives ET
            // singulières). À prio 0, la neutralisation précède la sortie du cœur.
            add_action( 'wp_head', array( $this, 'inject_robots_meta' ), 0 );
        }

        // ── robots.txt VIRTUEL — filtre du cœur WP, aucune écriture disque ──
        // Toujours accroché : sans contenu personnalisé, le filtre complète la
        // sortie par défaut de WordPress avec la référence au sitemap.
        add_filter( 'robots_txt', array( $this, 'filter_robots_txt' ), 999, 2 );

        // Metabox, AJAX, suggestions: always active (internal features, no frontend output)
        add_action( 'add_meta_boxes', array( $this, 'register_metabox' ) );
        add_action( 'save_post', array( $this, 'save_metabox' ), 10, 2 );
        add_action( 'init', array( $this, 'register_post_meta' ) );
        add_action( 'wp_ajax_htsfree_robots_save_global',  array( $this, 'ajax_save_global' ) );
        add_action( 'wp_ajax_htsfree_robots_get_data',     array( $this, 'ajax_get_data' ) );
        add_action( 'wp_ajax_htsfree_robots_batch_action', array( $this, 'ajax_batch_action' ) );
        add_action( 'wp_ajax_htsfree_robots_toggle_page',  array( $this, 'ajax_toggle_page' ) );
        add_action( 'wp_ajax_htsfree_robotstxt_preview',   array( $this, 'ajax_robotstxt_preview' ) );
        add_action( 'wp_ajax_htsfree_robotstxt_defaults',  array( $this, 'ajax_robotstxt_defaults' ) );
    }

    /* ══════════════════════════════════════════════
     *  is_utility_page() — Whitelist approach
     *  Returns slug match or false.
     *  ONLY these pages can receive a noindex suggestion.
     * ══════════════════════════════════════════════ */

    public static function is_utility_page( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post ) return false;
        $slug = $post->post_name;
        foreach ( self::UTILITY_SLUGS as $pat ) {
            if ( $slug === $pat || strpos( $slug, $pat ) === 0 ) return $pat;
        }
        return false;
    }

    /* ══════════════════════════════════════════════
     *  is_protected() — Hard lock, checked at every write
     *  These pages can NEVER be noindexed, not even manually.
     * ══════════════════════════════════════════════ */

    public static function is_protected( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post ) return array( false, '' );

        $pid = (int) $post_id;

        // Homepage
        if ( (int) get_option( 'page_on_front' ) === $pid )
            return array( true, __( 'Homepage', 'hack-the-seo' ) );

        // Blog page
        if ( (int) get_option( 'page_for_posts' ) === $pid )
            return array( true, __( 'Blog page', 'hack-the-seo' ) );

        // WooCommerce pages
        if ( function_exists( 'wc_get_page_id' ) ) {
            $wc = array( 'shop'=>__( 'Shop', 'hack-the-seo' ),'cart'=>__( 'Cart', 'hack-the-seo' ),'checkout'=>__( 'Checkout', 'hack-the-seo' ),'myaccount'=>__( 'My account', 'hack-the-seo' ) );
            foreach ( $wc as $k => $l ) {
                if ( (int) wc_get_page_id( $k ) === $pid ) return array( true, "WooCommerce ({$l})" );
            }
        }

        // Pages in menu
        foreach ( get_nav_menu_locations() as $loc => $mid ) {
            if ( ! $mid ) continue;
            $items = wp_get_nav_menu_items( $mid );
            if ( is_array( $items ) ) {
                foreach ( $items as $item ) {
                    if ( (int) $item->object_id === $pid ) return array( true, __( 'In the navigation menu', 'hack-the-seo' ) );
                }
            }
        }

        // Parent pages
        if ( $post->post_type === 'page' ) {
            global $wpdb;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core WP table read; $pid is bound via $wpdb->prepare(). One-off COUNT behind the noindex safety gate; persistent object caching is not warranted for this admin-time check.
            $ch = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent=%d AND post_status='publish'", $pid
            ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            /* translators: %d: number of child pages. */
            if ( $ch > 0 ) return array( true, sprintf( __( 'Parent page (%d children)', 'hack-the-seo' ), $ch ) );
        }

        // Structural slugs
        $struct = array( 'blog','articles','actualites','news','ressources','resources','services','produits','products','contact','a-propos','about','about-us','qui-sommes-nous','equipe','team','portfolio','projets','projects','formations','tarifs','pricing','faq','aide','help','support','categories','category' );
        /* translators: %s: page slug. */
        if ( in_array( $post->post_name, $struct, true ) )
            return array( true, sprintf( /* translators: %s: page slug. */ __( 'Structural page (/%s/)', 'hack-the-seo' ), $post->post_name ) );

        // High traffic
        $clicks = (int) get_post_meta( $pid, '_hts_gsc_clicks', true );
        if ( ! $clicks && class_exists( 'HTSFree_Search_Data' ) ) {
            $hts_sc = HTSFree_Search_Data::page_data( $pid );
            $clicks = (int) ( $hts_sc['clicks'] ?? 0 );
        }
        /* translators: %d: number of clicks. */
        if ( $clicks >= 50 ) return array( true, sprintf( __( 'High traffic (%d clicks)', 'hack-the-seo' ), $clicks ) );

        return array( false, '' );
    }

    /* ══════════════════════════════════════════════
     *  wp_head — FINAL SAFETY NET
     * ══════════════════════════════════════════════ */

    public function inject_robots_meta() {
		// Idempotence : certains thèmes exécutent wp_head deux fois.
		if ( ! function_exists( 'htsfree_head_once' ) || ! htsfree_head_once( 'robots_meta' ) ) {
			return;
		}
        if ( is_admin() ) return;

        // ── Archive global rules (category, tag, author, date, search, pagination) ──
        if ( ! is_singular() ) {
            $g = get_option( self::OPTION_GLOBAL, array() );
            $dirs = array();

            if ( is_category() && ! empty( $g['category'] ) )     $dirs = (array) $g['category'];
            elseif ( is_tag() && ! empty( $g['post_tag'] ) )      $dirs = (array) $g['post_tag'];
            elseif ( is_author() && ! empty( $g['author'] ) )     $dirs = (array) $g['author'];
            elseif ( is_date() && ! empty( $g['date'] ) )         $dirs = (array) $g['date'];
            elseif ( is_search() && ! empty( $g['search'] ) )     $dirs = (array) $g['search'];
            // P1-3 : noindex sur catégories WooCommerce VIDES (0 produit). Évite l'indexation
            // de pages d'archives sans contenu utile. Les product_cat non vides restent index.
            elseif ( function_exists( 'is_tax' ) && is_tax( 'product_cat' ) ) {
                $pc_term = get_queried_object();
                if ( $pc_term && isset( $pc_term->count ) && (int) $pc_term->count === 0 ) {
                    // v1.1.18 : le compteur ne voit que les
                    // produits rattaches DIRECTEMENT. Une categorie parente (produits dans
                    // les sous-categories) ou depubliee quelques semaines tombait a 0 et
                    // passait en noindex alors que le sitemap la publie. Noindex seulement
                    // sans sous-categorie ET sans aucun objet rattache (tous statuts). Un
                    // WP_Error n'est pas vide : aucun noindex, l'erreur penche du cote sur.
                    $pc_enfants = get_term_children( $pc_term->term_id, 'product_cat' );
                    $pc_objets  = get_objects_in_term( $pc_term->term_id, 'product_cat' );
                    if ( empty( $pc_enfants ) && empty( $pc_objets ) ) {
                        $dirs = array( 'noindex' );
                    }
                }
            }

            // Pagination (page/2+) — applies on top of other archive types
            if ( is_paged() && ! empty( $g['pagination'] ) ) {
                $dirs = array_unique( array_merge( $dirs, (array) $g['pagination'] ) );
            }

            // v3.32.17 Patch NN Volet 3.3 — never noindex a category/tag that already ranks (protect existing traffic)
            if ( ( is_category() || is_tag() ) && in_array( 'noindex', $dirs, true ) ) {
                $term = get_queried_object();
                if ( $term && ! empty( $term->term_id ) ) {
                    $t_clicks = (int) get_term_meta( $term->term_id, '_hts_gsc_clicks', true );
                    $t_impr   = (int) get_term_meta( $term->term_id, '_hts_gsc_impressions', true );
                    $t_pos    = (float) get_term_meta( $term->term_id, '_hts_gsc_position', true );
                    $thresholds = apply_filters( 'htsfree_category_positioned_threshold', array(
                        'clicks'      => 5,
                        'impressions' => 50,
                        'position'    => 15,
                    ) );
                    $positioned = ( $t_clicks >= (int) $thresholds['clicks'] )
                        || ( $t_impr >= (int) $thresholds['impressions'] && $t_pos > 0 && $t_pos <= (float) $thresholds['position'] );
                    if ( $positioned ) {
                        $dirs = array_values( array_diff( $dirs, array( 'noindex' ) ) );
                    }
                }
            }

            // v1.1.18 : site masque = noindex, nofollow.
            $dirs = self::appliquer_reglage_visibilite( $dirs );

            if ( ! empty( $dirs ) ) {
                // Même mécanisme que la branche singulière ci-dessous : neutraliser
                // wp_robots du cœur, sinon l'archive porte DEUX balises meta robots
                // (celle de HTS + celle du cœur, ex. max-image-preview:large).
                remove_all_filters( 'wp_robots' );
                add_filter( 'wp_robots', '__return_empty_array', 9999 );
                echo '<meta name="robots" content="' . esc_attr( implode( ', ', $dirs ) ) . '">' . "\n";
            }
            return;
        }

        // ── Singular posts/pages ──
        $post_id = get_the_ID();
        if ( ! $post_id ) return;

        $directives = $this->get_effective_robots( $post_id );

        // FINAL NET: strip noindex from protected.
        // Perf: is_protected() hydrates every nav-menu location and runs a COUNT
        // query. Its result is only consumed when the page is noindex, so gate the
        // call behind that check — strictly iso-behavior (the && already short-
        // circuited $prot away on index pages), but no menu scan on ~100% of views.
        if ( in_array( 'noindex', $directives, true ) ) {
            list( $prot, ) = self::is_protected( $post_id );
            if ( $prot ) {
                // v1.1.18 : le filet reste AU RENDU, la
                // suppression part. Une simple vue de page effacait la meta en base
                // (page de menu desindexee volontairement, noindex importe) : le
                // reglage du proprietaire est conserve, seul l'affichage l'ignore.
                $directives = array_diff( $directives, array( 'noindex' ) );
            }
        }

        // v1.1.18 : site masque = noindex, nofollow, sans max-*.
        $directives = self::appliquer_reglage_visibilite( $directives );

        if ( ! empty( $directives ) ) {
            // Preserve Google Discover eligibility: add max-image-preview:large
            // unless the page is noindex (no point advertising images on hidden pages)
            if ( ! in_array( 'noindex', $directives, true ) ) {
                $directives[] = 'max-image-preview:large';
            }
            // Disable WP 5.7+ wp_robots entirely — HTS handles all robots directives
            remove_all_filters( 'wp_robots' );
            add_filter( 'wp_robots', '__return_empty_array', 9999 );
            echo '<meta name="robots" content="' . esc_attr( implode( ', ', $directives ) ) . '">' . "\n";
        } else {
            // v1.1.18 : sur un site masque, on ne touche a
            // rien (« max-image-preview » y serait une invitation a indexer).
            if ( ! get_option( 'blog_public' ) ) {
                return;
            }
            // No HTS directives → still ensure max-image-preview:large for Discover
            // Let WP handle it, but remove any conflicting filters
            add_filter( 'wp_robots', function( $robots ) {
                $robots['max-image-preview'] = 'large';
                return $robots;
            }, 999 );
        }
    }

    /**
     * v1.1.18 : « Demander aux moteurs de ne pas indexer
     * ce site » a le dernier mot.
     *
     * Le cœur applique ce reglage par wp_robots_noindex(), accroche a « wp_robots ».
     * inject_robots_meta() retire tous ces filtres avant d'ecrire sa propre balise :
     * sans ce garde, un site masque recevait une balise sans noindex (voire
     * « max-image-preview:large »). On reproduit la semantique du cœur
     * (noindex, nofollow) et on ecarte toute directive « max-* ».
     *
     * @param array $directives Directives calculees par HTS.
     * @return array
     */
    private static function appliquer_reglage_visibilite( $directives ) {
        if ( get_option( 'blog_public' ) ) {
            return array_values( (array) $directives );
        }
        $directives = array_values( array_diff( (array) $directives, array( 'index', 'follow' ) ) );
        foreach ( array( 'nofollow', 'noindex' ) as $forcee ) {
            if ( ! in_array( $forcee, $directives, true ) ) {
                array_unshift( $directives, $forcee );
            }
        }
        return array_values( array_filter( $directives, function( $d ) {
            return 0 !== strpos( strtolower( (string) $d ), 'max-' );
        } ) );
    }

    public function get_effective_robots( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post ) return array();
        $pm = self::normalize_robots_meta( get_post_meta( $post_id, self::META_KEY, true ) );
        if ( ! empty( $pm ) ) return $pm;
        $g = get_option( self::OPTION_GLOBAL, array() );
        return ( isset( $g[ $post->post_type ] ) && is_array( $g[ $post->post_type ] ) ) ? $g[ $post->post_type ] : array();
    }

    public static function is_noindex( $post_id ) {
        $m = self::normalize_robots_meta( get_post_meta( $post_id, self::META_KEY, true ) );
        if ( in_array( 'noindex', $m, true ) ) return true;
        $g = get_option( self::OPTION_GLOBAL, array() );
        $pt = get_post_type( $post_id );
        return ( isset( $g[ $pt ] ) && is_array( $g[ $pt ] ) && in_array( 'noindex', $g[ $pt ], true ) );
    }

    /**
     * Normalize robots meta to a flat array of directives.
     * Handles ALL storage formats:
     *   - Array:  ['noindex', 'nofollow']          (from Robots metabox)
     *   - String: "noindex,nofollow" or "noindex"   (from Migration Wizard / SEO Panel)
     *   - Empty:  null, '', false, []               (no directives)
     *
     * @param mixed $raw  The raw meta value from get_post_meta()
     * @return array Flat array of directive strings
     */
    public static function normalize_robots_meta( $raw ) {
        if ( empty( $raw ) ) return array();
        if ( is_array( $raw ) ) return array_values( $raw );
        if ( is_string( $raw ) ) {
            return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) );
        }
        return array();
    }

    public function register_post_meta() {
        foreach ( get_post_types( array( 'public' => true ) ) as $pt ) {
            register_post_meta( $pt, self::META_KEY, array(
                'type'=>'array','single'=>true,
                'show_in_rest'=>array('schema'=>array('type'=>'array','items'=>array('type'=>'string'))),
                'auth_callback'=>function(){ return current_user_can('edit_posts'); },
            ) );
        }
    }

    /* ══════════════════════════════════════════════
     *  METABOX — Shows protection status, blocks noindex
     * ══════════════════════════════════════════════ */

    public function register_metabox() {
        foreach ( get_post_types( array( 'public' => true ) ) as $pt ) {
 add_meta_box( 'hts-robots-meta', __( 'HTS — Indexing', 'hack-the-seo' ), array( $this, 'render_metabox' ), $pt, 'side', 'default' );
        }
    }

    public function render_metabox( $post ) {
        wp_nonce_field( 'htsfree_robots_save', 'htsfree_robots_nonce' );
        $current = self::normalize_robots_meta( get_post_meta( $post->ID, self::META_KEY, true ) );

        list( $prot, $preason ) = self::is_protected( $post->ID );
        if ( $prot ) {
            echo '<div style="background:rgba(5,150,105,0.08);border-left:3px solid #059669;padding:8px;margin-bottom:10px;font-size:12px;border-radius:4px;">';
 echo '<strong>' . esc_html__( 'Protected', 'hack-the-seo' ) . '</strong> — ' . esc_html( $preason ) . '<br><em class="hts-text-secondary">' . esc_html__( 'Noindex blocked.', 'hack-the-seo' ) . '</em></div>';
        }

        $suggestion = $this->get_page_suggestion( $post->ID );
        if ( $suggestion ) {
 $icons = array('rewrite'=>'','integrate_cocon'=>'','optimize_metas'=>'','enrich_geo'=>'','noindex'=>'');
            echo '<div style="border-left:3px solid '.esc_attr($suggestion['color']).';padding:8px;margin-bottom:10px;font-size:12px;border-radius:4px;background:rgba(0,0,0,0.02);">';
 echo '<strong>'.esc_html($icons[$suggestion['action']]??'').' '.esc_html($suggestion['action_label']).'</strong><br>'.esc_html($suggestion['reason']).'</div>';
        }

        $opts = array('noindex'=>__( 'Do not index', 'hack-the-seo' ),'nofollow'=>__( 'Do not follow', 'hack-the-seo' ),'noarchive'=>__( 'No cache', 'hack-the-seo' ),'noimageindex'=>__( 'No image indexing', 'hack-the-seo' ));
        foreach ( $opts as $val => $label ) {
            $dis = ($val==='noindex' && $prot) ? 'disabled' : '';
            $chk = (!$dis && in_array($val,$current,true)) ? 'checked' : '';
            echo '<label style="display:block;margin:4px 0;font-size:13px;'.($dis?'opacity:0.4;':'').'"><input type="checkbox" name="hts_robots[]" value="'.esc_attr($val).'" '.esc_attr($chk).' '.esc_attr($dis).'> '.esc_html($label).'</label>';
        }
    }

    public function save_metabox( $post_id, $post ) {
        if ( !isset($_POST['htsfree_robots_nonce']) || !wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['htsfree_robots_nonce'] ) ), 'htsfree_robots_save' ) ) return;
        if ( defined('DOING_AUTOSAVE') && DOING_AUTOSAVE ) return;
        if ( !current_user_can('edit_post',$post_id) ) return;
        // v4.1.21 — Garde anti-fuite $_POST : n'appliquer le formulaire que si save_post concerne le post
        // soumis (un wp_update_post programmatique sur une autre page redéclenche ce handler — cf. incident 08/07).
        if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id ) return;

        $robots = array_intersect( array_map('sanitize_text_field', wp_unslash( (array)($_POST['hts_robots']??array()) )), array('noindex','nofollow','noarchive','noimageindex') );

        // HARD LOCK
        list($prot,) = self::is_protected($post_id);
        if ($prot) $robots = array_diff($robots, array('noindex'));

        !empty($robots) ? update_post_meta($post_id,self::META_KEY,array_values($robots)) : delete_post_meta($post_id,self::META_KEY);
    }

    /* ══════════════════════════════════════════════
     *  SUGGESTIONS — Noindex ONLY for utility whitelist
     *
     *  Content page → ALWAYS an improvement action
     *  Utility page → noindex
     *  That's it. No grey zone.
     * ══════════════════════════════════════════════ */

    public function get_page_suggestion( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) return null;
        if ( self::is_noindex( $post_id ) ) return null;

        // ── Check if utility page → only case where noindex is suggested ──
        $utility_match = self::is_utility_page( $post_id );
        if ( $utility_match ) {
            // Even utility pages: don't suggest noindex if protected
            list($prot,) = self::is_protected( $post_id );
            if ( $prot ) return null; // skip entirely
            return array(
                'action'       => 'noindex',
                'action_label' => 'Noindex',
                /* translators: %s: the matched utility page slug. */
                'reason'       => sprintf( __( 'Utility page (%s). No SEO value.', 'hack-the-seo' ), $utility_match ),
                'source'       => 'utility',
                'priority'     => 3,
                'color'        => '#dc2626',
            );
        }

        // ══════════════════════════════════════
        //  FROM HERE: content pages ONLY
        //  → NEVER noindex, always improvement
        // ══════════════════════════════════════

        // Gather data
        $doctor = get_post_meta( $post_id, '_hts_doctor_result', true );
        $wc = is_array($doctor) ? (int)($doctor['word_count']??0) : 0;
        if (!$wc) $wc = htsfree_word_count( wp_strip_all_tags($post->post_content) );

        $gsc_clicks = (int) get_post_meta($post_id,'_hts_gsc_clicks',true);
        $gsc_impr   = (int) get_post_meta($post_id,'_hts_gsc_impressions',true);
        $gsc_ctr    = (float) get_post_meta($post_id,'_hts_gsc_ctr',true);
        $gsc_pos    = (float) get_post_meta($post_id,'_hts_gsc_position',true);
        // v1.1.24 : chiffres de la Search Console importes par l'administrateur (ecran Titres).
        if ( ! $gsc_impr && class_exists( 'HTSFree_Search_Data' ) ) {
            $hts_sc = HTSFree_Search_Data::page_data( $post_id );
            if ( ! empty( $hts_sc['impressions'] ) ) {
                $gsc_clicks = (int) $hts_sc['clicks'];
                $gsc_impr   = (int) $hts_sc['impressions'];
                $gsc_ctr    = (float) $hts_sc['ctr'];
                $gsc_pos    = (float) $hts_sc['position'];
            }
        }

        // ── Priority 1: THIN CONTENT → Rewrite ──
        if ( $wc > 0 && $wc < 300 ) {
            /* translators: %d: word count of the page. */
            $r = sprintf( __( 'Thin content (%d words)', 'hack-the-seo' ), $wc );
            /* translators: %d: number of GSC impressions. */
            if ( $gsc_impr > 0 ) $r .= sprintf( __( ', %d GSC impressions', 'hack-the-seo' ), $gsc_impr );
            $r .= __( ' → Enrich to 1500+ words with an FAQ, hard data, sources.', 'hack-the-seo' );
            return array( 'action'=>'rewrite','action_label'=>__( 'Rewrite / Enrich', 'hack-the-seo' ),'reason'=>$r,'source'=>'content_doctor','priority'=>9,'color'=>'#2563eb' );
        }

        // ── Priority 3: IMPRESSIONS + 0 CLICKS → Metas ──
        if ( $gsc_impr > 30 && $gsc_clicks === 0 ) {
            /* translators: 1: number of impressions, 2: average position. */
            return array( 'action'=>'optimize_metas','action_label'=>__( 'Optimize metas', 'hack-the-seo' ),'reason'=>sprintf( __( '%1$d impressions, 0 clicks → Rewrite Title/Description (avg. pos: %2$s).', 'hack-the-seo' ), $gsc_impr, round($gsc_pos,1) ),'source'=>'gsc','priority'=>8,'color'=>'#d97706' );
        }

        // ── Priority 4: LOW CTR → Metas ──
        if ( $gsc_impr > 100 && $gsc_ctr > 0 && $gsc_ctr < 0.02 ) {
            /* translators: 1: click-through rate percentage, 2: number of impressions. */
            return array( 'action'=>'optimize_metas','action_label'=>__( 'Optimize metas', 'hack-the-seo' ),'reason'=>sprintf( __( 'Low CTR (%1$s%%) on %2$d impressions.', 'hack-the-seo' ), round($gsc_ctr*100,1), $gsc_impr ),'source'=>'gsc','priority'=>6,'color'=>'#d97706' );
        }

        // ── Priority 5: NOT GEO-READY → Enrich ──
        if ( $wc >= 300 && $wc < 1500 && $gsc_impr > 0 ) {
            $has_faq = (stripos($post->post_content,'faq')!==false || stripos($post->post_content,'question')!==false);
            $has_stats = (bool)preg_match('/\d+\s*%/',$post->post_content);
            if ( !$has_faq || !$has_stats || $wc < 1200 ) {
                $m = array();
                /* translators: %d: word count of the page. */
                if ($wc<1500) $m[] = sprintf( __( '%d/1500+ words', 'hack-the-seo' ), $wc );
                if (!$has_faq) $m[] = __( 'no FAQ', 'hack-the-seo' );
                if (!$has_stats) $m[] = __( 'no hard data', 'hack-the-seo' );
                /* translators: 1: number of impressions, 2: comma-separated list of missing elements. */
                return array( 'action'=>'enrich_geo','action_label'=>__( 'Enrich GEO', 'hack-the-seo' ),'reason'=>sprintf( __( 'Potential (%1$d impr.) — %2$s. Add an FAQ, stats, sources for ChatGPT/Perplexity.', 'hack-the-seo' ), $gsc_impr, implode(', ',$m) ),'source'=>'geo','priority'=>5,'color'=>'#059669' );
            }
        }

        // No suggestion = page is fine
        return null;
    }

    public static function get_all_candidates() {
        global $wpdb;
        $inst = new self();
        $out = array();
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Core WP table read; {$placeholders} is a run of %s built by array_fill() (never user input) and every value in $pt_types is bound via $wpdb->prepare(). Admin candidate listing; row caching is not applicable.
        $posts = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_title, post_name, post_type FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ({$placeholders}) ORDER BY ID DESC LIMIT 500", $pt_types
        ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        foreach ($posts as $p) {
            $s = $inst->get_page_suggestion((int)$p['ID']);
            if ($s) $out[] = array_merge($s, array('post_id'=>(int)$p['ID'],'title'=>$p['post_title'],'slug'=>$p['post_name'],'post_type'=>$p['post_type'],'edit_url'=>get_edit_post_link((int)$p['ID'],''),'permalink'=>get_permalink((int)$p['ID'])));
        }
        usort($out, function($a,$b){ return ($b['priority']??0)<=>($a['priority']??0); });
        return $out;
    }

    /* ── Stats ── */

    public static function get_crawl_budget_stats() {
        global $wpdb;
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Core WP tables (posts/postmeta) read for crawl-budget stats; {$placeholders} is a run of %s from array_fill() (never user input) and all values are bound via $wpdb->prepare(). Aggregate admin counters; row caching is not applicable.
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ({$placeholders})", $pt_types ) );
        $rows = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key=%s",self::META_KEY));
        $hts = 0; foreach ($rows as $v){ $a=maybe_unserialize($v); if(is_array($a)&&in_array('noindex',$a,true)) $hts++; }
        $other = 0;
        $g = get_option(self::OPTION_GLOBAL,array()); $gn = 0;
        foreach ($g as $pt=>$d){ if(is_array($d)&&in_array('noindex',$d,true)) $gn+=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status='publish' AND post_type=%s",$pt)); }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $tn = $hts+$other+$gn;
        return array('total_pages'=>$total,'indexed'=>max(0,$total-$tn),'noindex_hts'=>$hts,'noindex_other'=>$other,'noindex_global'=>$gn,'total_noindex'=>$tn);
    }

    /* ══════════════════════════════════════════════
     *  AJAX — All enforce is_protected() on write
     * ══════════════════════════════════════════════ */

    public function ajax_save_global() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );
        $rules=array(); $raw = map_deep( (array) wp_unslash( $_POST['rules'] ?? array() ), 'sanitize_text_field' );
        if (is_array($raw)){ $ok=array('noindex','nofollow','noarchive','noimageindex');
            foreach($raw as $pt=>$d){ $pt=sanitize_key($pt); if(is_array($d)){$c=array_intersect(array_map('sanitize_text_field',$d),$ok); if(!empty($c))$rules[$pt]=array_values($c);} } }
        update_option( self::OPTION_GLOBAL, $rules, false );
        htsfree_add_log( __( 'Robots rules updated', 'hack-the-seo' ), 'success', 'robots' );
        wp_send_json_success();
    }

    public function ajax_get_data() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );
        wp_send_json_success(array('budget'=>self::get_crawl_budget_stats(),'candidates'=>self::get_all_candidates(),'global'=>get_option(self::OPTION_GLOBAL,array())));
    }

    public function ajax_batch_action() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );
        $act = sanitize_text_field( wp_unslash( $_POST['sub_action'] ?? '' ) );
        $ids = array_map('intval',(array)($_POST['ids']??array()));
        if (empty($ids)) wp_send_json_error( __( 'No ID', 'hack-the-seo' ) );

        $count=0; $skipped=0;
        if ($act==='noindex') {
            foreach ($ids as $pid) {
                if ($pid<=0) continue;
                list($prot,) = self::is_protected($pid);
                if ($prot) { $skipped++; continue; }
                $c=self::normalize_robots_meta(get_post_meta($pid,self::META_KEY,true));
                if (!in_array('noindex',$c,true)){ $c[]='noindex'; update_post_meta($pid,self::META_KEY,$c); $count++; }
            }
            /* translators: %d: number of pages set to noindex. */
            htsfree_add_log( sprintf( __( '%d page(s) set to noindex', 'hack-the-seo' ), $count ) . ( $skipped ? ' ' . sprintf( /* translators: %d: number of protected pages skipped. */ __( '(%d protected page(s) skipped)', 'hack-the-seo' ), $skipped ) : '' ), 'success', 'robots' );
        } elseif ($act==='remove_noindex') {
            foreach ($ids as $pid) {
                if ($pid<=0) continue;
                $c=self::normalize_robots_meta(get_post_meta($pid,self::META_KEY,true));
                if(in_array('noindex',$c,true)){ $c=array_values(array_diff($c,array('noindex'))); empty($c)?delete_post_meta($pid,self::META_KEY):update_post_meta($pid,self::META_KEY,$c); $count++; }
            }
            /* translators: %d: number of pages made indexable again. */
            htsfree_add_log( sprintf( __( '%d page(s) made indexable again', 'hack-the-seo' ), $count ), 'info', 'robots' );
        }
        wp_send_json_success(array('count'=>$count,'skipped'=>$skipped));
    }

    public function ajax_toggle_page() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );
        $pid = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        if (!$pid) wp_send_json_error( __( 'ID required', 'hack-the-seo' ) );

        $c=self::normalize_robots_meta(get_post_meta($pid,self::META_KEY,true));

        if (in_array('noindex',$c,true)) {
            // Remove → always OK
            $c=array_diff($c,array('noindex'));
            empty($c)?delete_post_meta($pid,self::META_KEY):update_post_meta($pid,self::META_KEY,array_values($c));
            if (function_exists('htsfree_add_log')) {
                /* translators: 1: page title, 2: page ID. */
                htsfree_add_log( sprintf( __( 'Noindex removed: "%1$s" (ID %2$d)', 'hack-the-seo' ), get_the_title( $pid ), $pid ), 'info', 'robots' );
            }
            wp_send_json_success(array('noindex'=>false));
        } else {
            // Add → check protection
            list($prot,$reason) = self::is_protected($pid);
            /* translators: %s: the reason the page is protected. */
 if ($prot) wp_send_json_error( sprintf( __( 'Protected page: %s. Noindex not possible.', 'hack-the-seo' ), $reason ) );
            $c[]='noindex'; update_post_meta($pid,self::META_KEY,$c);
            if (function_exists('htsfree_add_log')) {
                /* translators: 1: page title, 2: page ID. */
                htsfree_add_log( sprintf( __( 'Noindex applied: "%1$s" (ID %2$d)', 'hack-the-seo' ), get_the_title( $pid ), $pid ), 'warning', 'robots' );
            }
            wp_send_json_success(array('noindex'=>true));
        }
    }

    /* ══════════════════════════════════════════════
     *  ROBOTS.TXT EDITOR — Virtual file via filter
     * ══════════════════════════════════════════════ */

    /**
     * robots.txt VIRTUEL — filtre 'robots_txt' du cœur WordPress.
     *
     * Aucune écriture disque : WordPress sert cette sortie sur /robots.txt tant
     * qu'aucun fichier physique n'existe à la racine. Priorité 999 pour passer
     * après les autres extensions.
     *
     * Deux cas :
     *   - aucun contenu personnalisé → passe-plat : la sortie du cœur fait foi ;
     *   - contenu personnalisé défini → il fait foi, tel quel.
     *
     * ⚠️ La ligne « Sitemap: » n'est PAS ajoutée ici : elle appartient à
     * HTS_Sitemap::add_to_robots_txt() (même priorité 999, enregistré après ce
     * module), qui l'ajoute de façon idempotente ET seulement si HTS sert
     * réellement le sitemap (garde FR-9 de coexistence). La rajouter ici
     * dupliquerait la source de vérité et, sur un site où un concurrent sert le
     * sitemap, publierait une URL de sitemap que HTS ne sert pas.
     *
     * @param  string $output Sortie robots.txt courante.
     * @param  string $public Réglage blog_public.
     * @return string
     */
    public function filter_robots_txt( $output, $public ) {
        $custom = (string) get_option( self::OPTION_ROBOTSTXT, '' );
        if ( '' === trim( $custom ) ) {
            return $output; // Rien à dire : le cœur (+ HTS_Sitemap) font foi.
        }

        // Réglages → Lecture → « Demander aux moteurs de ne pas indexer ce
        // site ». Le cœur sert Disallow: / — on ne le contredit JAMAIS, et on
        // explique pourquoi le contenu personnalisé est sans effet.
        if ( '0' === (string) $public ) {
            return "User-agent: *\nDisallow: /\n\n"
                 . '# ' . __( 'WordPress is set to discourage indexing (Settings → Reading).', 'hack-the-seo' ) . "\n"
                 . '# ' . __( "Hack The SEO's custom robots.txt is ignored while this setting is active.", 'hack-the-seo' ) . "\n";
        }

        return $custom;
    }

    /**
     * Robots d'IA proposes au blocage dans le robots.txt genere.
     *
     * v1.1.13 : la liste precedente proposait « Claude-Web » et « anthropic-ai »
     * pour Anthropic. Aucun des deux n'apparait dans la documentation des robots
     * d'Anthropic (support.claude.com/en/articles/8896518, relue le 21/09/2026),
     * qui nomme ClaudeBot, Claude-User et Claude-SearchBot : decommenter
     * l'ancienne liste ne bloquait rien chez Anthropic. Elle oubliait aussi Meta,
     * premier robot d'IA mesure sur les sites clients, et Amazon.
     *
     * Seuls des jetons robots.txt documentes par leur editeur figurent ici. Le
     * detecteur (HTSFree_Impact_Tracker::$ai_bots) garde les formes historiques,
     * et c'est voulu : RECONNAITRE un ancien agent est sans danger, PROPOSER de le
     * bloquer induit en erreur.
     *
     * @return string[]
     */
    public static function ai_crawler_tokens() {
        return array(
            'GPTBot', 'OAI-SearchBot', 'ChatGPT-User',
            'ClaudeBot', 'Claude-SearchBot', 'Claude-User',
            'PerplexityBot', 'Perplexity-User',
            'Google-Extended', 'Applebot-Extended',
            'meta-externalagent', 'Amazonbot', 'Bytespider', 'CCBot',
        );
    }

    /**
     * Le bloc ecrit par toutes les versions jusqu'a la 1.1.12, a l'identique.
     * Ne jamais modifier cette liste : elle sert a RECONNAITRE ce qui est stocke.
     *
     * @return string[]
     */
    private static function legacy_ai_crawler_tokens() {
        return array( 'GPTBot', 'ChatGPT-User', 'Claude-Web', 'Google-Extended', 'CCBot', 'anthropic-ai', 'PerplexityBot' );
    }

    /**
     * Une paire commentee « # User-agent / # Disallow » par jeton.
     *
     * @param  string[] $tokens
     * @return string[]
     */
    private static function ai_crawler_lines( $tokens ) {
        $lines = array();
        foreach ( $tokens as $token ) {
            $lines[] = '# User-agent: ' . $token;
            $lines[] = '# Disallow: /';
        }
        return $lines;
    }

    /**
     * Remplace l'ancien bloc de robots d'IA par le bloc actuel, et rien d'autre.
     *
     * On cherche les 14 lignes commentees EXACTES que le plugin a ecrites, dans
     * les deux fins de ligne (une zone de texte enregistre en CRLF). Si le
     * proprietaire a touche une seule de ces lignes (decommente une regle,
     * supprime une paire), le bloc ne correspond plus et le contenu revient tel
     * quel : une regle ACTIVE ecrite par le proprietaire n'est jamais reecrite.
     *
     * @param  string $content
     * @return string
     */
    public static function upgrade_ai_block( $content ) {
        $content = (string) $content;
        foreach ( array( "\r\n", "\n" ) as $eol ) {
            $old = implode( $eol, self::ai_crawler_lines( self::legacy_ai_crawler_tokens() ) );
            if ( false !== strpos( $content, $old ) ) {
                $new = implode( $eol, self::ai_crawler_lines( self::ai_crawler_tokens() ) );
                return str_replace( $old, $new, $content );
            }
        }
        return $content;
    }

    /**
     * Les robots d'IA nommes un par un en tete du groupe principal.
     *
     * v1.1.14 : nommer un robot ne change rien a ce qu'il a le droit de lire,
     * « * » l'autorisait deja. C'est un signal lisible pour les humains et pour
     * les outils d'audit GEO. Les noms sont places DANS le groupe de « * » et non
     * dans des groupes a part : un robot n'applique que le groupe qui porte son
     * nom, et un groupe « User-agent: GPTBot / Allow: / » seul lui aurait ouvert
     * /wp-admin/ et la recherche interne. Des lignes User-agent consecutives
     * partagent les memes regles (RFC 9309, section 2.1).
     *
     * Bloquer reste possible en decommentant une paire du bloc plus bas : Google
     * et la RFC fusionnent les groupes d'un meme robot (Disallow: / l'emporte),
     * et le lecteur de Python lit le groupe qui contient « * » en DERNIER.
     *
     * @return string[]
     */
    private static function ai_allow_lines() {
        $lines   = array();
        $lines[] = '# ' . __( 'AI crawlers allowed, named one by one: they follow the same rules as every crawler.', 'hack-the-seo' );
        $lines[] = '# ' . __( 'To block one, uncomment its pair further down.', 'hack-the-seo' );
        foreach ( self::ai_crawler_tokens() as $token ) {
            $lines[] = 'User-agent: ' . $token;
        }
        return $lines;
    }

    /**
     * v1.1.14 : retire du texte stocke les regles « Disallow: /wp-includes/ » et
     * « Disallow: /wp-content/plugins/ ». Elles empechent Google de charger le
     * CSS et le JavaScript : il rend la page sans mise en forme. Le payant les a
     * retirees de son generateur en 4.1.143 (SRC-05), le gratuit ne l'avait
     * jamais fait : chaque installation les ecrivait encore.
     *
     * On cherche les trois lignes consecutives EXACTES que le plugin ecrivait,
     * en debut de ligne, dans les deux fins de ligne. Une regle deplacee,
     * commentee ou retouchee par le proprietaire ne correspond plus : rien
     * n'est touche.
     *
     * @param  string $content
     * @return string
     */
    public static function remove_blocked_assets( $content ) {
        $content = (string) $content;
        // v1.1.17 : ces trois lignes figurent aussi dans des modeles de robots.txt tres
        // repandus. Un texte colle ou ecrit a la main par le proprietaire n'est pas
        // touche : on n'agit que sur un texte qui porte la signature du plugin.
        if ( ! self::written_by_plugin( $content ) ) {
            return $content;
        }
        foreach ( array( "\r\n", "\n" ) as $eol ) {
            $old = $eol . 'Disallow: /wp-includes/' . $eol . 'Disallow: /wp-content/plugins/' . $eol . 'Disallow: /wp-content/cache/';
            if ( false !== strpos( $content, $old ) ) {
                $content = str_replace( $old, $eol . 'Disallow: /wp-content/cache/', $content );
            }
            // v1.1.24 : la regle du cache part aussi. Les extensions de
            // cache (WP Rocket, Autoptimize, W3 Total Cache, WP Fastest Cache) rangent sous
            // /wp-content/cache/ le CSS et le JS minifies : Google rendait la page sans mise en
            // forme. Seule la suite exacte du generateur est retiree (regle suivie de /wp-json/).
            $cache = $eol . 'Disallow: /wp-content/cache/' . $eol . 'Disallow: /wp-json/';
            if ( false !== strpos( $content, $cache ) ) {
                $content = str_replace( $cache, $eol . 'Disallow: /wp-json/', $content );
            }
        }
        return $content;
    }

    /**
     * v1.1.17 — le texte stocke a-t-il ete ecrit par le plugin ?
     *
     * Deux signatures, l'une ou l'autre : le bloc commente des robots d'IA, ancien ou
     * actuel, a l'identique (les jetons ne sont jamais traduits) ; ou une premiere
     * ligne de commentaire qui nomme Hack The SEO (l'en-tete du generateur, traduit
     * dans la langue du site au moment de l'ecriture, garde toujours le nom).
     *
     * @param  string $content
     * @return bool
     */
    private static function written_by_plugin( $content ) {
        $content = (string) $content;
        foreach ( array( "\r\n", "\n" ) as $eol ) {
            foreach ( array( self::ai_crawler_tokens(), self::legacy_ai_crawler_tokens() ) as $tokens ) {
                if ( false !== strpos( $content, implode( $eol, self::ai_crawler_lines( $tokens ) ) ) ) {
                    return true;
                }
            }
        }
        $first = strtok( ltrim( $content ), "\r\n" );
        return false !== $first && 0 === strpos( $first, '#' ) && false !== stripos( $first, 'Hack The SEO' );
    }

    /**
     * v1.1.14 : nomme les robots d'IA dans le groupe principal, et retire les
     * lignes vides de ce groupe.
     *
     * Les lignes vides : la norme de 1994, que suit encore le lecteur de la
     * bibliotheque standard de Python (urllib.robotparser), termine un groupe a
     * la premiere ligne vide. Mesure le 23/09/2026 sur un robots.txt genere par
     * le plugin : ce lecteur n'appliquait a GPTBot que « Disallow: /wp-admin/ »
     * et le laissait lire /?s=, /feed/ et /wp-json/. Les commentaires, eux, ne
     * coupent rien.
     *
     * Ne s'applique qu'a un texte ecrit par le plugin et jamais restructure :
     * il contient le bloc commente actuel a l'identique, et « User-agent: * »
     * y est la SEULE ligne User-agent active. Un proprietaire qui a ecrit son
     * propre groupe voit son texte rendu tel quel. Idempotent : une fois les
     * robots nommes, la seconde condition ne tient plus.
     *
     * @param  string $content
     * @return string
     */
    public static function group_ai_crawlers( $content ) {
        $content = (string) $content;
        $eol     = ( false !== strpos( $content, "\r\n" ) ) ? "\r\n" : "\n";
        $tokens  = self::ai_crawler_tokens();
        if ( false === strpos( $content, implode( $eol, self::ai_crawler_lines( $tokens ) ) ) ) {
            return $content;
        }

        $lines = explode( $eol, $content );
        $ua    = -1;
        foreach ( $lines as $i => $line ) {
            $line = trim( $line );
            if ( 0 !== stripos( $line, 'user-agent:' ) ) {
                continue;
            }
            if ( $ua >= 0 || '*' !== trim( substr( $line, 11 ) ) ) {
                return $content;
            }
            $ua = $i;
        }
        if ( $ua < 0 ) {
            return $content;
        }

        // Le groupe s'arrete au bloc commente, et aux commentaires qui l'annoncent.
        $end = array_search( '# User-agent: ' . $tokens[0], $lines, true );
        if ( false === $end || $end <= $ua ) {
            return $content;
        }
        while ( $end - 1 > $ua && 0 === strpos( ltrim( $lines[ $end - 1 ] ), '#' ) ) {
            $end--;
        }

        $out = array_merge( array_slice( $lines, 0, $ua ), self::ai_allow_lines(), array( $lines[ $ua ] ) );
        for ( $i = $ua + 1; $i < $end; $i++ ) {
            if ( '' !== trim( $lines[ $i ] ) ) {
                $out[] = $lines[ $i ];
            }
        }
        $out[] = '';
        return implode( $eol, array_merge( $out, array_slice( $lines, $end ) ) );
    }

    /**
     * Toutes les mises a niveau d'un robots.txt stocke, dans l'ordre : le bloc
     * d'IA d'abord (group_ai_crawlers() reconnait le texte a ce bloc).
     *
     * @param  string $content
     * @return string
     */
    public static function upgrade_stored_robotstxt( $content ) {
        return self::group_ai_crawlers( self::remove_blocked_assets( self::upgrade_ai_block( $content ) ) );
    }

    /**
     * Met a niveau, une seule fois par revision, le robots.txt deja enregistre.
     *
     * Corriger le generateur ne repare RIEN sur un site en service : le
     * robots.txt servi est le texte STOCKE dans OPTION_ROBOTSTXT, genere une
     * fois, parfois des mois plus tot. Idempotent ; ensuite, une seule lecture
     * d'option chargee d'office par requete.
     */
    public static function maybe_upgrade_ai_block() {
        if ( get_option( self::OPTION_AI_BLOCK_REV ) === self::AI_BLOCK_REV ) {
            return;
        }
        $custom = (string) get_option( self::OPTION_ROBOTSTXT, '' );
        if ( '' !== $custom ) {
            $upgraded = self::upgrade_stored_robotstxt( $custom );
            // Ecriture refusee par la base : on reessaiera a la prochaine requete
            // plutot que de marquer la revision comme faite.
            if ( $upgraded !== $custom && ! update_option( self::OPTION_ROBOTSTXT, $upgraded ) ) {
                return;
            }
        }
        update_option( self::OPTION_AI_BLOCK_REV, self::AI_BLOCK_REV, true );
    }

    /**
     * Generate smart default robots.txt content.
     */
    public static function get_default_robotstxt() {
        $lines = array();
        $lines[] = '# ' . __( 'robots.txt generated by Hack The SEO', 'hack-the-seo' );
        $lines[] = '# ' . gmdate( 'Y-m-d H:i' ) . ' UTC';
        $lines[] = '';
        // v1.1.14 : les robots d'IA sont nommes dans le groupe principal, et le
        // groupe n'a plus AUCUNE ligne vide (un commentaire les remplace) : le
        // lecteur de Python arretait le groupe a la premiere, apres admin-ajax.
        // Voir ai_allow_lines() et group_ai_crawlers().
        $lines   = array_merge( $lines, self::ai_allow_lines() );
        $lines[] = 'User-agent: *';
        $lines[] = 'Disallow: /wp-admin/';
        $lines[] = 'Allow: /wp-admin/admin-ajax.php';
        $lines[] = '# ' . __( 'Block system folders', 'hack-the-seo' );
        // v1.1.14 : « Disallow: /wp-includes/ » et « Disallow: /wp-content/plugins/ »
        // retirees, comme dans le payant en 4.1.143 (SRC-05). Elles bloquaient
        // jQuery et les CSS/JS des constructeurs de pages, de WooCommerce et des
        // extensions : Google rendait la page sans styles ni scripts (evaluation
        // mobile ratee, LCP et CLS faux, contenu injecte en JS invisible, alerte
        // « Ressources bloquees » dans la Search Console).
        // v1.1.24 : « Disallow: /wp-content/cache/ » retiree pour la meme raison (CSS et JS
        // minifies des extensions de cache), et des textes deja enregistres par remove_blocked_assets().
        $lines[] = 'Disallow: /wp-json/';
        $lines[] = 'Disallow: /feed/';
        $lines[] = 'Disallow: /comments/feed/';
        $lines[] = 'Disallow: /trackback/';
        $lines[] = 'Disallow: /?s=';
        $lines[] = 'Disallow: /search/';
        // v3.32.6 — Wildcard patterns pour bloquer feeds/embeds/trackback/ical à TOUS les niveaux d'URL
        $lines[] = 'Disallow: */feed/';
        $lines[] = 'Disallow: */embed/';
        $lines[] = 'Disallow: */trackback/';
        $lines[] = 'Disallow: */ical/';
        $lines[] = 'Disallow: */?ical=';
        $lines[] = '# ' . __( 'Useless query parameters', 'hack-the-seo' );
        $lines[] = 'Disallow: /*?replytocom=';
        $lines[] = 'Disallow: /*?attachment_id=';

        // WooCommerce
        if ( class_exists( 'WooCommerce' ) ) {
            $lines[] = '# WooCommerce: ' . __( 'Functional pages', 'hack-the-seo' );
            $lines[] = 'Disallow: /panier/';
            $lines[] = 'Disallow: /cart/';
            $lines[] = 'Disallow: /checkout/';
            $lines[] = 'Disallow: /mon-compte/';
            $lines[] = 'Disallow: /my-account/';
        }
        $lines[] = '';

        // AI crawlers — opt-in by default (user can restrict)
        $lines[] = '# ' . __( 'AI crawlers: allowed by default', 'hack-the-seo' );
        $lines[] = '# ' . __( 'Uncomment to block specific AI crawlers:', 'hack-the-seo' );
        $lines   = array_merge( $lines, self::ai_crawler_lines( self::ai_crawler_tokens() ) );
        $lines[] = '';

        // Sitemap auto-detect
        $sitemap_url = self::detect_sitemap_url();
        if ( $sitemap_url ) {
            $lines[] = '# Sitemap';
            $lines[] = 'Sitemap: ' . $sitemap_url;
            $lines[] = '';
        }

        // llms.txt reference if enabled
        if ( get_option( 'htsfree_llmstxt_enabled', '1' ) === '1' ) {
            $lines[] = '# llms.txt: ' . __( 'AI visibility', 'hack-the-seo' );
            $lines[] = '# ' . home_url( '/llms.txt' );
            $lines[] = '';
        }

        return implode( "\n", $lines );
    }

    /**
     * v1.1.18 : le texte soumis est-il le robots.txt GENERE, sans retouche ?
     *
     * Sert a l'enregistrement de l'onglet Indexation : la zone de texte est
     * pre-remplie avec ce texte quand rien n'est enregistre, et le renvoyer tel
     * quel ne doit pas le figer en contenu personnalise. Comparaison normalisee :
     * fins de ligne, espaces de fin de ligne, lignes vides aux extremites, et la
     * ligne d'horodatage (« # AAAA-MM-JJ HH:MM UTC »), regeneree a chaque appel.
     *
     * @param  string $content Texte soumis.
     * @return bool
     */
    public static function is_generated_robotstxt( $content ) {
        $normaliser = function ( $texte ) {
            $texte = str_replace( array( "\r\n", "\r" ), "\n", (string) $texte );
            $sans  = preg_replace( '/^#[ \t]*\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC[ \t]*$/m', '', $texte );
            if ( null !== $sans ) {
                $texte = $sans;
            }
            return trim( implode( "\n", array_map( 'rtrim', explode( "\n", $texte ) ) ) );
        };
        $soumis = $normaliser( $content );
        return '' !== $soumis && $soumis === $normaliser( self::get_default_robotstxt() );
    }

    /**
     * Auto-detect sitemap URL (HTS → Rank Math → Yoast → WP core).
     */
    public static function detect_sitemap_url() {
        // v1.1.18 : un site masque aux moteurs ne sert aucun sitemap (celui du plugin
        // repond 404, ceux du coeur sont coupes) : rien a annoncer.
        if ( ! get_option( 'blog_public', '1' ) ) {
            return '';
        }
        // HTS sitemap
        // v1.1.18 : seulement s'il est reellement servi. La classe existe meme quand le
        // plugin s'efface devant Yoast ou Rank Math : le robots.txt et le llms.txt
        // annoncaient alors /sitemap.xml au lieu du sitemap du concurrent.
        if ( class_exists( 'HTSFree_Sitemap' ) && HTSFree_Sitemap::htsfree_serves_sitemap() ) {
            $htsfree_sm = HTSFree_Sitemap::get_settings();
            if ( ! empty( $htsfree_sm['enabled'] ) ) {
                return home_url( '/sitemap.xml' );
            }
        }
        // Rank Math
        if ( class_exists( 'RankMath' ) ) {
            return home_url( '/sitemap_index.xml' );
        }
        // Yoast
        if ( defined( 'WPSEO_VERSION' ) ) {
            return home_url( '/sitemap_index.xml' );
        }
        // WordPress core sitemap (5.5+)
        if ( function_exists( 'wp_get_sitemap_providers' ) ) {
            return home_url( '/wp-sitemap.xml' );
        }
        return '';
    }

    /**
     * Un fichier robots.txt physique existe-t-il à la racine du site ?
     *
     * DIAGNOSTIC EN LECTURE SEULE. Un fichier physique est servi par le serveur
     * web AVANT que PHP ne démarre : le filtre 'robots_txt' n'est alors jamais
     * exécuté et le robots.txt virtuel est masqué. L'écran Santé le signale ;
     * le plugin n'écrit ni ne supprime jamais ce fichier.
     *
     * @return bool
     */
    public static function has_physical_file() {
        return file_exists( ABSPATH . 'robots.txt' );
    }

    /**
     * Validate robots.txt content and return warnings.
     */
    public static function validate_robotstxt( $content ) {
        $warnings = array();
        $lines = explode( "\n", $content );

        $has_user_agent = false;
        $has_disallow_all = false;
        $current_ua = '';
        // v1.1.14 : une ligne vide entre un User-agent et ses regles. Le lecteur de
        // Python (norme de 1994) arrete le groupe a la ligne vide et ignore la suite.
        $blank_in_group = false;
        $blank_warned   = false;

        foreach ( $lines as $i => $line ) {
            $line = trim( $line );
            if ( $line === '' ) {
                if ( $has_user_agent ) $blank_in_group = true;
                continue;
            }
            if ( strpos( $line, '#' ) === 0 ) continue;

            // Check User-agent
            if ( stripos( $line, 'user-agent:' ) === 0 ) {
                $ua = trim( substr( $line, 11 ) );
                $has_user_agent = true;
                $current_ua = $ua;
                $blank_in_group = false;
            } elseif ( $blank_in_group && ! $blank_warned && preg_match( '/^(allow|disallow):/i', $line ) ) {
                $blank_warned = true;
                $warnings[] = array(
                    'type'    => 'warning',
                    /* translators: %s: the robots.txt rule that follows the blank line, wrapped in <strong>. */
                    'message' => sprintf( __( 'Blank line before %s: some crawlers end the group at a blank line and ignore the rules after it. Replace it with a comment line (#).', 'hack-the-seo' ), '<strong>' . esc_html( $line ) . '</strong>' ),
                );
            }

            // Check Disallow: /
            if ( preg_match( '/^disallow:\s*\/\s*$/i', $line ) && $current_ua === '*' ) {
                $has_disallow_all = true;
            }
        }

        if ( $has_disallow_all ) {
            $warnings[] = array(
                'type'    => 'danger',
                /* translators: %s: the "Disallow: /" directive, wrapped in <strong>. */
                'message' => sprintf( __( '%s detected for User-agent: * — This blocks ALL search engines! Your site will no longer be indexed.', 'hack-the-seo' ), '<strong>Disallow: /</strong>' ),
            );
        }

        if ( ! $has_user_agent && ! empty( trim( $content ) ) ) {
            $warnings[] = array(
                'type'    => 'warning',
                /* translators: %s: the "User-agent" directive, wrapped in <strong>. */
                'message' => sprintf( __( 'No %s detected. Directives without a User-agent are ignored by crawlers.', 'hack-the-seo' ), '<strong>User-agent</strong>' ),
            );
        }

        // Check for common mistakes
        if ( stripos( $content, 'Disalow:' ) !== false || stripos( $content, 'Dissallow:' ) !== false ) {
            $warnings[] = array(
                'type'    => 'warning',
                /* translators: %s: the "Disallow" directive, wrapped in <strong>. */
                'message' => sprintf( __( 'Typo detected: check the spelling of %s.', 'hack-the-seo' ), '<strong>Disallow</strong>' ),
            );
        }

        return $warnings;
    }

    /**
     * AJAX: Preview current effective robots.txt.
     */
    public function ajax_robotstxt_preview() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );

        $public = get_option( 'blog_public', '1' );

        // Sortie par défaut du cœur WordPress, passée par NOTRE filtre : l'aperçu
        // est donc exactement ce que /robots.txt sert (sauf masquage physique).
        $default = "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n";
        $content = $this->filter_robots_txt( $default, $public );

        $warnings = self::validate_robotstxt( $content );

        wp_send_json_success( array(
            'content'       => $content,
            'warnings'      => $warnings,
            'has_physical'  => self::has_physical_file(),
            'blog_public'   => $public,
            'url'           => home_url( '/robots.txt' ),
        ) );
    }

    /**
     * AJAX: Get smart defaults.
     */
    public function ajax_robotstxt_defaults() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );

        wp_send_json_success( array(
            'content'  => self::get_default_robotstxt(),
            'sitemap'  => self::detect_sitemap_url(),
        ) );
    }

    public static function get_suggestion_count() {
        $c=get_transient('htsfree_robots_suggestion_count');
        if (false!==$c) return (int)$c;
        $n=count(self::get_all_candidates());
        set_transient('htsfree_robots_suggestion_count',$n,600);
        return $n;
    }
}

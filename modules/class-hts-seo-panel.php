<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS SEO Panel v4 — Unified Editor Experience
 *
 * THE SINGLE VISIBLE SCORE for editors and admin columns.
 * Premium metabox replacing meta-tags, robots, canonical metaboxes.
 * Self-contained 21-check scoring engine (no dependency on Meta Score / On-Page Score).
 *
 * Meta Score = backend-only (feeds Orchestrator).
 * On-Page Score = deprecated (kept for history/backward compat).
 * SEO Panel = the one score users see in the editor + posts list column.
 *
 * Scoring weights:
 *   SEO de base      (5 checks) → 35% of score
 *   Contenu          (5 checks) → 25% of score
 *   Meta & SERP      (3 checks) → 15% of score
 *   Citabilité GEO   (6 checks) → 20% of score   ← v1.7.0 (+freshness)
 *   Lisibilité       (2 checks) → 5% of score
 *   Hidden penalty: over-optimization (negative only, not displayed as check)
 *
 * @since 4.0.0
 */

class HTSFree_SEO_Panel {

    const NONCE = 'htsfree_seo_panel_nonce';

    public function init() {
        add_action( 'add_meta_boxes', array( $this, 'register' ), 5 );
        add_action( 'save_post',      array( $this, 'save' ), 10, 2 );
        add_action( 'add_meta_boxes', array( $this, 'remove_old_metaboxes' ), 99 );
        add_action( 'wp_ajax_htsfree_panel_score', array( $this, 'ajax_score' ) );
        // Lightweight status widget in Gutenberg sidebar (Article panel)
        add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_gutenberg_status' ) );

        // Admin columns
        add_filter( 'manage_posts_columns',       array( $this, 'add_columns' ) );
        add_filter( 'manage_pages_columns',        array( $this, 'add_columns' ) );
        add_action( 'manage_posts_custom_column',  array( $this, 'render_column' ), 10, 2 );
        add_action( 'manage_pages_custom_column',  array( $this, 'render_column' ), 10, 2 );
        add_filter( 'manage_edit-post_sortable_columns',  array( $this, 'sortable_columns' ) );
        add_filter( 'manage_edit-page_sortable_columns',  array( $this, 'sortable_columns' ) );
        add_action( 'pre_get_posts', array( $this, 'sort_by_score' ) );
        // Le CSS des colonnes part par wp_add_inline_style : il doit donc etre
        // confie au coeur AVANT que celui-ci n'imprime les feuilles de l'entete.
        // « admin_head » est trop tard (les styles sont deja sortis) ;
        // « admin_enqueue_scripts » est le moment prevu, et get_current_screen()
        // y est deja disponible.
        add_action( 'admin_enqueue_scripts', array( $this, 'column_css' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'panel_css' ) );

        // Score filter dropdown in post list
        add_action( 'restrict_manage_posts', array( $this, 'score_filter_dropdown' ) );
    }

    public function register() {
        foreach ( get_post_types( array( 'public' => true ), 'names' ) as $pt ) {
            if ( $pt === 'attachment' ) continue;
            add_meta_box( 'hts-seo-panel', 'Hack The SEO', array( $this, 'render' ), $pt, 'normal', 'high' );
            // Sidebar summary for Classic Editor (hidden in Gutenberg via CSS)
            add_meta_box( 'hts-seo-summary', 'Hack The SEO', array( $this, 'render_summary' ), $pt, 'side', 'high' );
        }
    }

    public function remove_old_metaboxes() {
        foreach ( get_post_types( array( 'public' => true ), 'names' ) as $pt ) {
            remove_meta_box( 'hts-meta-tags', $pt, 'normal' );
            remove_meta_box( 'hts-robots-meta', $pt, 'side' );
            remove_meta_box( 'hts_canonical_metabox', $pt, 'side' );
            // v4.0.147 : le Schema vivait à 2 endroits (select "Type de Schema" onglet Avancé
            // + metabox side "HTS Schema") avec 2 save_post concurrents sur _hts_schema_type.
            // SSOT désormais = l'UI Schema complète, embarquée dans l'onglet Avancé.
            remove_meta_box( 'hts-schema-pro', $pt, 'side' );
        }
    }

    /**
     * Enqueue the lightweight Gutenberg status widget (PluginPostStatusInfo).
     * Shows score + keyword in the "Article" sidebar panel.
     *
     * Le fichier JS est optionnel : la garde file_exists() évite un 404 sur
     * chaque écran d'édition s'il n'est pas livré.
     * Décision à trancher : embarquer le JS (+1 fichier = coupe compensatoire) ou
     * retirer ce widget (le metabox principal reste rendu sous l'éditeur).
     */
    public function enqueue_gutenberg_status() {
        global $post;
        if ( ! $post ) return;
        if ( get_option( 'htsfree_module_meta_tags', '1' ) !== '1' ) return;
        if ( ! $this->is_block_editor_active( $post ) ) return;
        if ( ! defined( 'HTSFREE_PATH' ) || ! defined( 'HTSFREE_URL' ) ) return;
        if ( ! file_exists( HTSFREE_PATH . 'admin/js/hts-gutenberg-status.js' ) ) return;

        wp_enqueue_script(
            'htsfree-gutenberg-status',
            HTSFREE_URL . 'admin/js/hts-gutenberg-status.js',
            array( 'wp-plugins', 'wp-element', 'wp-dom-ready' ),
            defined( 'HTSFREE_VERSION' ) ? HTSFREE_VERSION : false,
            true
        );
        wp_localize_script( 'htsfree-gutenberg-status', 'htsFreeSidebar', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'htsfree_panel_score' ),
            'postId'  => $post->ID,
        ) );
    }

    /* ══════════════════════════════════════════════════════════════════
     *  21-CHECK SCORING ENGINE
     * ══════════════════════════════════════════════════════════════════ */

    /**
     * v4.1.41 — Normalise un mot-clé principal avant tout check.
     *
     * trim() ne retire QUE les blancs ASCII. Un mot-clé collé depuis un doc, un chat ou un
     * tableur garde son espace insécable final (U+00A0), son espace fine insécable (U+202F,
     * typographie FR courante) ou son BOM (U+FEFF) : le mot-clé « seo » devient « seo\xC2\xA0 »,
     * aucun stripos() ne matche plus, et les 6 checks kw (title, desc, H1, sous-titres, densité,
     * alt) tombent en échec SANS que l'utilisateur puisse voir pourquoi — le caractère est invisible.
     *
     * On énumère les caractères explicitement au lieu d'utiliser \s ou \h : ces classes ne
     * couvrent l'Unicode que si PCRE est compilé avec PCRE_UCP, ce qui n'est pas garanti sur
     * les PHP 7.4 des hébergeurs mutualisés clients (vérifié : sur PCRE 10.44 /u suffit, mais
     * on ne peut pas le supposer partout). L'énumération est correcte quelle que soit la build.
     *
     * @param mixed $kw
     * @return string
     */
    public static function normalize_keyword( $kw ) {
        if ( ! is_string( $kw ) || '' === $kw ) {
            return '';
        }

        // 1. Largeur nulle : purs artefacts de copier-coller, jamais signifiants dans un mot-clé.
        //    ZWNJ (U+200C) et ZWJ (U+200D) sont VOLONTAIREMENT exclus : ils portent du sens en
        //    arabe/persan/indien et composent les emoji — les retirer casserait ces mots-clés.
        $out = preg_replace( '/[\x{200B}\x{FEFF}]/u', '', $kw );

        // 2. Tous les espaces Unicode (catégorie Zs + insécables) -> espace simple.
        if ( null !== $out ) {
            $out = preg_replace( '/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', ' ', $out );
        }

        // preg_replace() renvoie null sur UTF-8 invalide. Dans ce cas on ne casse rien :
        // on retombe sur le comportement historique (trim ASCII) plutôt que de vider le mot-clé.
        if ( null === $out ) {
            return trim( $kw );
        }

        // 3. Collapse des suites de blancs ASCII + trim. Sans /u : sûr en UTF-8, aucun octet
        //    de séquence multi-octets n'est < 0x80.
        $out = preg_replace( '/\s+/', ' ', $out );
        if ( null === $out ) {
            return trim( $kw );
        }

        return trim( $out );
    }

    /**
     * Run all 21 checks + hidden penalties.
     *
     * @param int   $post_id
     * @param array $overrides Optional live field values (kw, title, desc, slug) for real-time analysis without saving.
     * @param bool  $force     Bypass the per-request cache (needed right after meta writes, e.g. save()).
     * @return array {
     *   score: int 0-100,
     *   groups: array { key => { label, weight, checks: array{ id, status, text, points, max } } },
     *   penalty: int (negative points from over-optimization)
     * }
     */
    public function run_checks( $post_id, $overrides = array(), $force = false ) {
        // v4.0.147 : cache par requête (sans overrides). Le chargement de l'éditeur exécutait
        // l'analyse complète 2× (metabox principal + résumé side) : do_shortcode + do_blocks +
        // regex sur tout le contenu + requête SQL dupe-title, le tout en double.
        static $request_cache = array();
        $cache_key = (int) $post_id;
        if ( ! $force && empty( $overrides ) && isset( $request_cache[ $cache_key ] ) ) {
            return $request_cache[ $cache_key ];
        }

        $post = get_post( $post_id );
        if ( ! $post ) return array( 'score' => 0, 'groups' => array(), 'penalty' => 0 );

        // v1.0.12 (parité v3.51.0/v4.0.148, adaptée free) : une fiche produit WooCommerce
        // NE DOIT PAS être notée par le moteur éditorial 21-checks (plancher 800 mots,
        // « no H1 »…) : son contenu vient de WooCommerce, pas de l'éditeur → score faux
        // (~38) + yo-yo. Le scorer produit dédié appartient à la version Pro ; le free
        // n'invente AUCUN chiffre : état exempt honnête, rien n'est persisté (cf. save(),
        // ajax_score(), HTS_Global_Score). Les onglets meta/SERP/Avancé restent actifs.
        if ( 'product' === $post->post_type ) {
            $result = array(
                'score'   => null,
                'groups'  => array(),
                'penalty' => 0,
                'exempt'  => 'product',
            );
            $request_cache[ $cache_key ] = $result;
            return $result;
        }

        // Use overrides if provided (live AJAX), otherwise read from DB
        // v4.1.41 : normalize_keyword() au lieu de trim() sur CHAQUE point de lecture — un
        // insécable/BOM invisible en fin de mot-clé faisait échouer les 6 checks kw en silence.
        // La branche override (AJAX live) est concernée aussi : sinon le score live et le score
        // enregistré divergeaient dès que l'utilisateur collait son mot-clé dans le champ.
        if ( isset( $overrides['kw'] ) ) {
            $kw = mb_strtolower( self::normalize_keyword( $overrides['kw'] ) );
        } else {
            $kw = self::normalize_keyword( get_post_meta( $post_id, '_hts_focus_keyword', true ) );
            if ( ! $kw ) $kw = self::normalize_keyword( get_post_meta( $post_id, '_hts_api_keyword', true ) );
            if ( ! $kw ) $kw = self::normalize_keyword( get_post_meta( $post_id, 'rank_math_focus_keyword', true ) );
            if ( ! $kw ) $kw = self::normalize_keyword( get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ) );
            // v1.1.24 : SEOPress, puis requete principale importee de la Search Console.
            if ( ! $kw && class_exists( 'HTSFree_Search_Data' ) ) $kw = self::normalize_keyword( HTSFree_Search_Data::reliable_keyword( $post_id ) );
            if ( ! $kw ) $kw = self::normalize_keyword( get_post_meta( $post_id, '_hts_gsc_top_query', true ) );
            $kw = mb_strtolower( $kw );
        }
        $title      = isset( $overrides['title'] )      ? $overrides['title']                          : get_post_meta( $post_id, '_hts_meta_title', true );
        $desc       = isset( $overrides['desc'] )       ? $overrides['desc']                           : get_post_meta( $post_id, '_hts_meta_description', true );
        $slug       = isset( $overrides['slug'] )       ? sanitize_title( $overrides['slug'] )         : $post->post_name;
        $post_title = isset( $overrides['post_title'] ) ? $overrides['post_title']                     : $post->post_title;
        $pt         = $post->post_type;

        // Get rendered content: live override or from DB/Content Extractor
        if ( isset( $overrides['content'] ) && $overrides['content'] !== '' ) {
            // Live content from editor (Gutenberg sends serialized blocks, Classic sends HTML)
            $content = $overrides['content'];
            // v2.10.60.6: Safe shortcode + blocks (prevents third-party plugin crashes)
            if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
                $content = HTSFree_Content_Extractor::safe_do_shortcode( $content, 'seo_panel_live' );
            } else {
                try { $content = do_shortcode( $content ); } catch ( \Throwable $e ) { /* skip */ }
            }
            try { if ( function_exists( 'do_blocks' ) ) $content = do_blocks( $content ); } catch ( \Throwable $e ) { /* skip */ }
            // Only wpautop if content doesn't already have block-level HTML
            // (Gutenberg output already has <p> tags; wpautop would double-wrap)
            if ( stripos( $content, '<p' ) === false && stripos( $content, '<div' ) === false ) {
                $content = wpautop( $content );
            }
        } else {
            if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
                $content = HTSFree_Content_Extractor::get_content( $post_id );
                if ( ! $content ) {
                    $content = $post->post_content;
                }
            } else {
                $content = $post->post_content;
            }
            // v2.10.60.6: Safe shortcode + blocks (prevents third-party plugin crashes)
            if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
                $content = HTSFree_Content_Extractor::safe_do_shortcode( $content, 'seo_panel_db' );
            } else {
                try { $content = do_shortcode( $content ); } catch ( \Throwable $e ) { /* skip */ }
            }
            try { if ( function_exists( 'do_blocks' ) ) $content = do_blocks( $content ); } catch ( \Throwable $e ) { /* skip */ }
            $content = wpautop( $content );
        }

        // Strip any remaining Gutenberg block comments before text analysis
        $content = preg_replace( '/<!--\s*\/?wp:[^>]*-->/s', '', $content );

        $text        = wp_strip_all_tags( $content );
        $text_lower  = mb_strtolower( $text );
        $words       = htsfree_word_count( $text );
        $site_name   = get_bloginfo( 'name' );
        $sep         = get_option( 'htsfree_title_separator', '—' );

        // Resolve effective title/desc (use live post_title, not DB)
        $eff_title = $title ?: ( $post_title . ' ' . $sep . ' ' . $site_name );
        $eff_desc  = $desc ?: wp_trim_words( $text, 25, '…' );

        // v4.0.148 : résoudre les placeholders comme le fait la SERP preview (hpUpd) et le rendu
        // front (HTS_Meta_Tags). Sans ça, un meta title « %title% %sep% %sitename% » était noté
        // sur le template brut : title_len « trop court », kw_title « mot-clé absent », dupe-title
        // sur la chaîne littérale → le score PHP divergeait en permanence du score live affiché.
        $ph_search  = array( '%title%', '%sitename%', '%sep%', '%focuskw%' );
        $ph_replace = array( $post_title, $site_name, $sep, $kw );
        if ( strpos( $eff_title, '%' ) !== false ) $eff_title = str_replace( $ph_search, $ph_replace, $eff_title );
        if ( strpos( $eff_desc, '%' ) !== false )  $eff_desc  = str_replace( $ph_search, $ph_replace, $eff_desc );

        // Parse headings from content
        preg_match_all( '/<h([1-6])[^>]*>(.*?)<\/h\1>/si', $content, $h_matches, PREG_SET_ORDER );
        $headings = array();
        $has_explicit_h1 = false;
        foreach ( $h_matches as $m ) {
            if ( (int) $m[1] === 1 ) $has_explicit_h1 = true;
            $headings[] = array( 'level' => (int) $m[1], 'text' => mb_strtolower( wp_strip_all_tags( $m[2] ) ) );
        }

        // WordPress renders the post title as H1 via the theme template.
        // If no explicit <h1> is found in post_content, inject the post title as virtual H1.
        // This is the standard behavior for Classic Editor, Gutenberg, and most themes.
        // Page builders (Elementor, Divi) that include their own H1 in content are already covered above.
        // v4.1.41 : on TRACE que ce H1 est virtuel. Sans ça, l'échec kw_h1 disait « modifiez le
        // titre de l'article » alors que c'est le titre WORDPRESS qui a été évalué — le client
        // voyait son H1 à l'écran et ne pouvait pas comprendre pourquoi il « ne comptait pas ».
        $h1_is_virtual = false;
        if ( ! $has_explicit_h1 && $post_title ) {
            array_unshift( $headings, array(
                'level' => 1,
                'text'  => mb_strtolower( $post_title ),
            ) );
            $h1_is_virtual = true;
        }

        // Parse images
        preg_match_all( '/<img[^>]+>/si', $content, $img_matches );
        $images = $img_matches[0] ?? array();
        $images_with_alt = 0;
        $images_with_kw_alt = 0;
        foreach ( $images as $img ) {
            if ( preg_match( '/alt=["\']([^"\']+)["\']/i', $img, $alt_m ) ) {
                $images_with_alt++;
                if ( $kw && stripos( $alt_m[1], $kw ) !== false ) $images_with_kw_alt++;
            }
        }

        // Parse links
        // v4.0.148 : classification par hôte normalisé (au lieu de strpos préfixe brut). Avant,
        // `strpos($href, $home) === 0` comptait https://example.com.evil.tld comme INTERNE et, si
        // le site tourne sans www, https://www.example.com/ma-page comme EXTERNE → maillage réel
        // vu comme « page isolée ». On compare désormais les hôtes (www. ignoré) ; les liens
        // relatifs (pas d'hôte) et scheme-relative //host/x sont correctement classés.
        preg_match_all( '/<a[^>]+href=["\']([^"\']+)["\'][^>]*>/si', $content, $link_matches );
        $site_host = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        $internal_links = 0;
        $external_links = 0;
        foreach ( $link_matches[1] ?? array() as $href ) {
            $href = trim( $href );
            if ( $href === '' || $href[0] === '#' ) continue; // ancres pures : ni interne ni externe
            if ( stripos( $href, 'mailto:' ) === 0 || stripos( $href, 'tel:' ) === 0 || stripos( $href, 'javascript:' ) === 0 ) continue;
            $host = wp_parse_url( $href, PHP_URL_HOST );
            if ( $host === null || $host === false || $host === '' ) {
                // URL relative (/page, page/, ?p=123) → interne
                $internal_links++;
            } else {
                $host = preg_replace( '/^www\./i', '', strtolower( $host ) );
                if ( $host === $site_host ) $internal_links++;
                else $external_links++;
            }
        }

        // First 100 words
        $first_words = implode( ' ', array_slice( explode( ' ', $text_lower ), 0, 100 ) );

        // ── Groups & Checks ──
        $groups = array();

        // ═══ GROUP 1: SEO DE BASE (35%) ═══
        $g1 = array( 'label' => __( 'Basic SEO', 'hack-the-seo' ), 'weight' => 35, 'checks' => array() );

        // 1. Keyword in title
        if ( ! $kw ) {
            $g1['checks'][] = array( 'id' => 'kw_title', 'status' => 'warn', 'text' => __( 'No focus keyword set', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Set your focus keyword in the field above. Choose the term your visitors type into Google.', 'hack-the-seo' ) );
        } else {
            $kw_in_title = stripos( mb_strtolower( $eff_title ), $kw ) !== false;
            $kw_starts_title = stripos( mb_strtolower( $eff_title ), $kw ) === 0 || stripos( mb_strtolower( $eff_title ), $kw ) <= 3;
            if ( $kw_starts_title ) {
                $g1['checks'][] = array( 'id' => 'kw_title', 'status' => 'ok', 'text' => __( 'Keyword at the start of the SEO title — excellent', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
            } elseif ( $kw_in_title ) {
                /* translators: %s: the focus keyword. */
                $g1['checks'][] = array( 'id' => 'kw_title', 'status' => 'warn', 'text' => __( 'Keyword present in the SEO title but not at the start', 'hack-the-seo' ), 'points' => 6, 'max' => 10, 'fix' => sprintf( __( 'Move your keyword to the start of the title. Google gives more weight to the first words. Example: "%s: your complete guide".', 'hack-the-seo' ), $kw ) );
            } else {
                /* translators: %s: the focus keyword. */
                $g1['checks'][] = array( 'id' => 'kw_title', 'status' => 'fail', 'text' => __( 'Keyword missing from the SEO title', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => sprintf( __( 'Put your keyword at the start of the title. Example: instead of "Our complete guide", write "%s: complete guide 2026".', 'hack-the-seo' ), $kw ) );
            }
        }

        // 2. Keyword in meta desc
        if ( $kw ) {
            $kw_in_desc = stripos( mb_strtolower( $eff_desc ), $kw ) !== false;
            $g1['checks'][] = $kw_in_desc
                ? array( 'id' => 'kw_desc', 'status' => 'ok', 'text' => __( 'Keyword present in the meta description', 'hack-the-seo' ), 'points' => 10, 'max' => 10 )
                : array( 'id' => 'kw_desc', 'status' => 'fail', 'text' => __( 'Keyword missing from the meta description', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => __( 'Weave your keyword naturally into the meta description. It appears under the title in Google.', 'hack-the-seo' ) );
        } else {
            $g1['checks'][] = array( 'id' => 'kw_desc', 'status' => 'warn', 'text' => __( 'No keyword — meta description cannot be checked', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Set a focus keyword first so this check can run.', 'hack-the-seo' ) );
        }

        // 3. Keyword in H1
        $h1s = array_filter( $headings, function( $h ) { return $h['level'] === 1; } );
        if ( $kw && ! empty( $h1s ) ) {
            $kw_in_h1 = false;
            foreach ( $h1s as $h1 ) { if ( stripos( $h1['text'], $kw ) !== false ) { $kw_in_h1 = true; break; } }
            // v4.1.41 : quand le H1 est virtuel (aucun <h1> dans le contenu -> c'est le titre WP
            // qui fait foi), on le DIT. Règle UX HTS : chaque alerte = pourquoi + comment corriger.
            $kw_h1_fix = $h1_is_virtual
                ? __( 'No H1 found in the content — the WordPress page title acts as the H1. Include the keyword in the page title (or check that your page builder exposes an H1).', 'hack-the-seo' )
                : __( 'The main page heading (H1) should contain your keyword. Edit the post title.', 'hack-the-seo' );
            $g1['checks'][] = $kw_in_h1
                ? array( 'id' => 'kw_h1', 'status' => 'ok', 'text' => __( 'Keyword present in the H1', 'hack-the-seo' ), 'points' => 10, 'max' => 10 )
                : array( 'id' => 'kw_h1', 'status' => 'fail', 'text' => $h1_is_virtual ? __( 'Keyword missing from the H1 (WordPress title)', 'hack-the-seo' ) : __( 'Keyword missing from the H1', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => $kw_h1_fix );
        } elseif ( empty( $h1s ) ) {
            $g1['checks'][] = array( 'id' => 'kw_h1', 'status' => 'fail', 'text' => __( 'No H1 found on the page', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => __( 'Every page must have a main heading (H1). Check your theme settings or add an H1 manually.', 'hack-the-seo' ) );
        } else {
            $g1['checks'][] = array( 'id' => 'kw_h1', 'status' => 'warn', 'text' => __( 'No keyword — H1 cannot be checked', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Set a focus keyword first so this check can run.', 'hack-the-seo' ) );
        }

        // 4. Keyword in URL
        $is_front = ( (int) get_option( 'page_on_front' ) === $post_id && get_option( 'show_on_front' ) === 'page' );
        if ( $is_front ) {
            // Front page URL is just "/" — slug is irrelevant, give full points
            $g1['checks'][] = array( 'id' => 'kw_url', 'status' => 'ok', 'text' => __( 'Home page — site root URL', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
        } elseif ( $kw ) {
            $slug_clean = str_replace( '-', ' ', $slug );
            // Normalize accents: WordPress strips accents in slugs, so compare without them
            $kw_words = explode( ' ', function_exists( 'remove_accents' ) ? remove_accents( $kw ) : $kw );
            $found_words = 0;
            foreach ( $kw_words as $w ) { if ( $w !== '' && stripos( $slug_clean, $w ) !== false ) $found_words++; }
            $coverage = count( $kw_words ) > 0 ? $found_words / count( $kw_words ) : 0;

            if ( $coverage >= 0.8 ) {
                $g1['checks'][] = array( 'id' => 'kw_url', 'status' => 'ok', 'text' => __( 'Keyword reflected in the URL', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
            } elseif ( $coverage >= 0.4 ) {
                $g1['checks'][] = array( 'id' => 'kw_url', 'status' => 'warn', 'text' => __( 'URL partially optimized for the keyword', 'hack-the-seo' ), 'points' => 5, 'max' => 10, 'fix' => __( 'Ideally the URL should contain every word of your keyword, separated by hyphens.', 'hack-the-seo' ) );
            } else {
                $g1['checks'][] = array( 'id' => 'kw_url', 'status' => 'fail', 'text' => __( 'Keyword missing from the URL', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => __( 'Edit the permalink to include your keyword. Warning: if the page is already live, create a 301 redirect from the old URL.', 'hack-the-seo' ) );
            }
        } else {
            $g1['checks'][] = array( 'id' => 'kw_url', 'status' => 'warn', 'text' => __( 'No keyword — URL cannot be checked', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Set a focus keyword first so this check can run.', 'hack-the-seo' ) );
        }

        // 5. Keyword in first 100 words
        if ( $kw ) {
            $kw_in_intro = stripos( $first_words, $kw ) !== false;
            $g1['checks'][] = $kw_in_intro
                ? array( 'id' => 'kw_intro', 'status' => 'ok', 'text' => __( 'Keyword present in the introduction', 'hack-the-seo' ), 'points' => 10, 'max' => 10 )
                : array( 'id' => 'kw_intro', 'status' => 'warn', 'text' => __( 'Keyword missing from the first 100 words', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Mention your keyword in the very first sentences. Google and AI engines give more weight to the start of the text.', 'hack-the-seo' ) );
        } else {
            $g1['checks'][] = array( 'id' => 'kw_intro', 'status' => 'warn', 'text' => __( 'No keyword — introduction cannot be checked', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Set a focus keyword first so this check can run.', 'hack-the-seo' ) );
        }
        $groups['seo_base'] = $g1;

        // ═══ GROUP 2: CONTENU (25%) ═══
        $g2 = array( 'label' => __( 'Content', 'hack-the-seo' ), 'weight' => 25, 'checks' => array() );

        // 6. Content length
        $min_words = $pt === 'page' ? 300 : 800;
        if ( $words >= $min_words ) {
            /* translators: %s: formatted word count. */
            $g2['checks'][] = array( 'id' => 'length', 'status' => 'ok', 'text' => sprintf( __( '%s words — sufficient length', 'hack-the-seo' ), number_format( $words, 0, ',', ' ' ) ), 'points' => 10, 'max' => 10 );
        } elseif ( $words >= $min_words * 0.5 ) {
            /* translators: 1: formatted word count, 2: recommended minimum word count. */
            $g2['checks'][] = array( 'id' => 'length', 'status' => 'warn', 'text' => sprintf( __( '%1$s words — content a little short (recommended: %2$d+)', 'hack-the-seo' ), number_format( $words, 0, ',', ' ' ), $min_words ), 'points' => 5, 'max' => 10, 'fix' => __( 'Expand your content: add examples, an FAQ, or practical tips to flesh out the article.', 'hack-the-seo' ) );
        } else {
            /* translators: 1: formatted word count, 2: minimum word count. */
            $g2['checks'][] = array( 'id' => 'length', 'status' => 'fail', 'text' => sprintf( __( '%1$s words — content too short (min. %2$d)', 'hack-the-seo' ), number_format( $words, 0, ',', ' ' ), $min_words ), 'points' => 1, 'max' => 10, 'fix' => sprintf( /* translators: %d: minimum recommended word count. */ __( 'This content is too short to rank well. Aim for at least %d words by adding sections useful to the reader.', 'hack-the-seo' ), $min_words ) );
        }

        // 7. Keyword in at least 1 subheading
        if ( $kw ) {
            $sub_headings = array_filter( $headings, function( $h ) { return $h['level'] >= 2; } );
            $kw_in_sub = false;
            foreach ( $sub_headings as $sh ) { if ( stripos( $sh['text'], $kw ) !== false ) { $kw_in_sub = true; break; } }
            $g2['checks'][] = $kw_in_sub
                ? array( 'id' => 'kw_sub', 'status' => 'ok', 'text' => __( 'Keyword present in an H2/H3 subheading', 'hack-the-seo' ), 'points' => 10, 'max' => 10 )
                : array( 'id' => 'kw_sub', 'status' => 'warn', 'text' => __( 'Keyword missing from the subheadings (H2/H3)', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Add your keyword to at least one H2 subheading. It helps Google understand the main topic.', 'hack-the-seo' ) );
        } else {
            $g2['checks'][] = array( 'id' => 'kw_sub', 'status' => 'warn', 'text' => __( 'No keyword — subheadings cannot be checked', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Set a focus keyword first so this check can run.', 'hack-the-seo' ) );
        }

        // 8. Images with relevant alt
        $img_count = count( $images );
        if ( $img_count === 0 ) {
            $g2['checks'][] = array( 'id' => 'images', 'status' => 'warn', 'text' => __( 'No images — add some visuals', 'hack-the-seo' ), 'points' => 2, 'max' => 10, 'fix' => __( 'Add at least one relevant image with an alt text describing it. Visuals improve engagement.', 'hack-the-seo' ) );
        } elseif ( $images_with_alt < $img_count ) {
            $missing = $img_count - $images_with_alt;
            /* translators: 1: number of images missing an alt attribute, 2: total number of images. */
            $g2['checks'][] = array( 'id' => 'images', 'status' => 'warn', 'text' => sprintf( __( '%1$d image(s) without an alt attribute out of %2$d', 'hack-the-seo' ), $missing, $img_count ), 'points' => 5, 'max' => 10, 'fix' => __( 'Click each image and fill in the "Alt text" field. Describe what the image shows in a few words.', 'hack-the-seo' ) );
        } else {
            /* translators: %d: number of images with alt text. */
            $g2['checks'][] = array( 'id' => 'images', 'status' => 'ok', 'text' => sprintf( __( '%d image(s) with alt text', 'hack-the-seo' ), $img_count ), 'points' => 10, 'max' => 10 );
        }

        // 9. Internal links — scales with content length (best practice 2026: 1 link per 500 words)
        $ideal_links = max( 2, (int) floor( $words / 500 ) );
        if ( $internal_links >= $ideal_links ) {
            /* translators: 1: number of internal links, 2: recommended minimum, 3: formatted word count. */
            $g2['checks'][] = array( 'id' => 'int_links', 'status' => 'ok', 'text' => sprintf( __( '%1$d internal link(s) — good interlinking (recommended: %2$d+ for %3$s words)', 'hack-the-seo' ), $internal_links, $ideal_links, number_format( $words, 0, ',', ' ' ) ), 'points' => 10, 'max' => 10 );
        } elseif ( $internal_links >= max( 1, (int) floor( $ideal_links * 0.5 ) ) ) {
            /* translators: 1: number of internal links, 2: formatted word count, 3: ideal number of links. */
            $g2['checks'][] = array( 'id' => 'int_links', 'status' => 'warn', 'text' => sprintf( __( '%1$d internal link(s) — not enough for %2$s words (ideal: %3$d+)', 'hack-the-seo' ), $internal_links, number_format( $words, 0, ',', ' ' ), $ideal_links ), 'points' => 5, 'max' => 10, 'fix' => sprintf( /* translators: %d: number of additional internal links to add. */ __( 'Add %d more internal link(s). Rule of thumb: one relevant link roughly every 500 words.', 'hack-the-seo' ), ( $ideal_links - $internal_links ) ) );
        } elseif ( $internal_links >= 1 ) {
            /* translators: %d: number of additional internal links to add. */
            $g2['checks'][] = array( 'id' => 'int_links', 'status' => 'warn', 'text' => sprintf( __( 'Only one internal link — try adding %d more', 'hack-the-seo' ), ( $ideal_links - 1 ) ), 'points' => 3, 'max' => 10, 'fix' => sprintf( /* translators: %d: ideal number of internal links. */ __( 'Add links to other articles on your site about related topics. Aim for %d links for an article of this length.', 'hack-the-seo' ), $ideal_links ) );
        } else {
            /* translators: %d: minimum number of internal links to add. */
            $g2['checks'][] = array( 'id' => 'int_links', 'status' => 'fail', 'text' => __( 'No internal links — cut off from the rest of the site', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => sprintf( __( 'This article is isolated: Google will struggle to find it. Add at least %d links to other pages on your site.', 'hack-the-seo' ), $ideal_links ) );
        }

        // 10. External links
        if ( $external_links >= 1 ) {
            /* translators: %d: number of external links. */
            $g2['checks'][] = array( 'id' => 'ext_links', 'status' => 'ok', 'text' => sprintf( __( '%d external link(s) — adds credibility to the content', 'hack-the-seo' ), $external_links ), 'points' => 10, 'max' => 10 );
        } else {
            $g2['checks'][] = array( 'id' => 'ext_links', 'status' => 'warn', 'text' => __( 'No external links — cite your sources', 'hack-the-seo' ), 'points' => 3, 'max' => 10, 'fix' => __( 'Cite at least one trustworthy source (study, official site, reference article). It strengthens your credibility with Google and AI engines.', 'hack-the-seo' ) );
        }
        $groups['content'] = $g2;

        // ═══ GROUP 3: META & SERP (15%) ═══
        $g3 = array( 'label' => __( 'Meta & SERP', 'hack-the-seo' ), 'weight' => 15, 'checks' => array() );

        // 11. Title length
        $title_len = mb_strlen( $eff_title );
        if ( $title_len >= 30 && $title_len <= 60 ) {
            /* translators: %d: title length in characters. */
            $g3['checks'][] = array( 'id' => 'title_len', 'status' => 'ok', 'text' => sprintf( __( 'Title: %d characters — ideal length', 'hack-the-seo' ), $title_len ), 'points' => 10, 'max' => 10 );
        } elseif ( $title_len > 60 && $title_len <= 70 ) {
            /* translators: %d: title length in characters. */
            $g3['checks'][] = array( 'id' => 'title_len', 'status' => 'warn', 'text' => sprintf( __( 'Title: %d chars — Google truncation risk (max 60)', 'hack-the-seo' ), $title_len ), 'points' => 6, 'max' => 10, 'fix' => __( 'Shorten your title to 60 characters max so it displays in full in Google.', 'hack-the-seo' ) );
        } elseif ( $title_len < 30 ) {
            /* translators: %d: title length in characters. */
            $g3['checks'][] = array( 'id' => 'title_len', 'status' => 'warn', 'text' => sprintf( __( 'Title: %d chars — too short (min. 30)', 'hack-the-seo' ), $title_len ), 'points' => 4, 'max' => 10, 'fix' => __( 'Enrich your title: add a qualifier, the year, or a benefit. Aim for 30-60 characters.', 'hack-the-seo' ) );
        } else {
            /* translators: %d: title length in characters. */
            $g3['checks'][] = array( 'id' => 'title_len', 'status' => 'fail', 'text' => sprintf( __( 'Title: %d chars — will be truncated in the SERPs', 'hack-the-seo' ), $title_len ), 'points' => 2, 'max' => 10, 'fix' => __( 'Your title will be cut off in Google. Rewrite it in 60 characters max, keeping the keyword at the start.', 'hack-the-seo' ) );
        }

        // 12. Description length
        $desc_len = mb_strlen( $eff_desc );
        if ( $desc_len >= 120 && $desc_len <= 155 ) {
            /* translators: %d: description length in characters. */
            $g3['checks'][] = array( 'id' => 'desc_len', 'status' => 'ok', 'text' => sprintf( __( 'Description: %d chars — optimal length', 'hack-the-seo' ), $desc_len ), 'points' => 10, 'max' => 10 );
        } elseif ( $desc_len >= 80 && $desc_len < 120 ) {
            /* translators: %d: description length in characters. */
            $g3['checks'][] = array( 'id' => 'desc_len', 'status' => 'warn', 'text' => sprintf( __( 'Description: %d chars — a little short (ideal: 120-155)', 'hack-the-seo' ), $desc_len ), 'points' => 6, 'max' => 10, 'fix' => __( 'Lengthen your description to 120-155 characters. Add a benefit or a call to action to encourage clicks.', 'hack-the-seo' ) );
        } elseif ( $desc_len > 155 && $desc_len <= 170 ) {
            /* translators: %d: description length in characters. */
            $g3['checks'][] = array( 'id' => 'desc_len', 'status' => 'warn', 'text' => sprintf( __( 'Description: %d chars — truncation risk', 'hack-the-seo' ), $desc_len ), 'points' => 6, 'max' => 10, 'fix' => __( 'Shorten your description to 155 characters max so it displays in full in Google.', 'hack-the-seo' ) );
        } else {
            $status = $desc_len === 0 ? 'fail' : 'warn';
            /* translators: %d: description length in characters. */
            $text = $desc_len === 0 ? __( 'No meta description set', 'hack-the-seo' ) : sprintf( __( 'Description: %d chars — outside the recommended range', 'hack-the-seo' ), $desc_len );
            $fix = $desc_len === 0
                ? __( 'Write a meta description of 120-155 characters that summarizes the page and makes people want to click.', 'hack-the-seo' )
                : __( 'Adjust your description length to between 120 and 155 characters for optimal display in Google.', 'hack-the-seo' );
            $g3['checks'][] = array( 'id' => 'desc_len', 'status' => $status, 'text' => $text, 'points' => $desc_len === 0 ? 0 : 3, 'max' => 10, 'fix' => $fix );
        }

        // 13. Uniqueness
        global $wpdb;
        $dupe_title = 0;
        $dupe_pages_html = '';
        if ( $eff_title ) {
            // v4.0.148 : JOIN sur wp_posts + filtre statut/type. Sans ça, les metas des posts en
            // corbeille, auto-drafts, révisions et CPT non publics comptaient comme duplicatas →
            // faux « Title dupliqué » (0/10) impossible à résoudre sans vider la corbeille.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core WP tables (postmeta/posts) read for a duplicate-title check; the meta key is a fixed internal literal and all user values ($eff_title, $post_id) are bound via $wpdb->prepare(). No core API returns this filtered/joined set, and this per-request editor read is not row-cacheable.
            $dupe_ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT pm.post_id FROM {$wpdb->postmeta} pm
                 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE pm.meta_key = '_hts_meta_title' AND pm.meta_value = %s AND pm.post_id != %d
                   AND p.post_status IN ( 'publish', 'future', 'pending', 'draft', 'private' )
                   AND p.post_type NOT IN ( 'revision', 'attachment' )",
                $eff_title, $post_id
            ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $dupe_title = count( $dupe_ids );
            if ( $dupe_title > 0 ) {
                $dupe_links = array();
                foreach ( array_slice( $dupe_ids, 0, 5 ) as $did ) {
                    $dtitle = get_the_title( $did );
                    if ( ! $dtitle ) $dtitle = '#' . $did;
                    $dupe_links[] = '<a href="' . esc_url( get_edit_post_link( $did ) ) . '" target="_blank" style="color:var(--c-accent);text-decoration:underline;">' . esc_html( mb_strimwidth( $dtitle, 0, 40, '…' ) ) . '</a>';
                }
                $dupe_pages_html = ' → ' . implode( ', ', $dupe_links );
                /* translators: %d: number of additional duplicate pages. */
                if ( $dupe_title > 5 ) $dupe_pages_html .= ' ' . sprintf( __( '(+%d more)', 'hack-the-seo' ), ( $dupe_title - 5 ) );
            }
        }
        if ( $dupe_title === 0 ) {
            $g3['checks'][] = array( 'id' => 'unique', 'status' => 'ok', 'text' => __( 'Unique title — no duplicate found', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
        } else {
            $dupe_names = array();
            foreach ( array_slice( $dupe_ids, 0, 5 ) as $did ) {
                $dn = get_the_title( $did );
                $dupe_names[] = $dn ? mb_strimwidth( $dn, 0, 40, '…' ) : '#' . $did;
            }
            /* translators: 1: number of other pages with the same title, 2: comma-separated list of page titles. */
            $dupe_text = sprintf( __( 'Title duplicated on %1$d other page(s): %2$s', 'hack-the-seo' ), $dupe_title, implode( ', ', $dupe_names ) );
            $g3['checks'][] = array( 'id' => 'unique', 'status' => 'fail', 'text' => $dupe_text, 'points' => 0, 'max' => 10, 'fix' => __( 'Every page must have a unique title. Edit it to distinguish it from the other pages on your site.', 'hack-the-seo' ), 'details_html' => $dupe_pages_html );
        }
        $groups['meta'] = $g3;

        // ═══ GROUP 4: LISIBILITÉ (5%) ═══
        $g4 = array( 'label' => __( 'Readability', 'hack-the-seo' ), 'weight' => 5, 'checks' => array() );

        // 14. Paragraph length (use HTML content, not stripped text, to properly detect paragraph boundaries)
        preg_match_all( '/<p[^>]*>(.*?)<\/p>/si', $content, $p_matches );
        $para_texts = array();
        foreach ( $p_matches[1] as $p_html ) {
            $p_clean = trim( wp_strip_all_tags( $p_html ) );
            if ( htsfree_word_count( $p_clean ) > 5 ) {
                $para_texts[] = $p_clean;
            }
        }
        // Fallback: if no <p> tags found (plain text), split on double newlines
        if ( empty( $para_texts ) ) {
            $raw_paras = preg_split( '/\n\s*\n/', $text ) ?: [];
            foreach ( $raw_paras as $rp ) {
                $rp = trim( $rp );
                if ( htsfree_word_count( $rp ) > 5 ) {
                    $para_texts[] = $rp;
                }
            }
        }
        $long_paragraphs = 0;
        $long_para_details = array();
        foreach ( $para_texts as $i => $p ) {
            $wc = htsfree_word_count( $p );
            if ( $wc > 150 ) {
                $long_paragraphs++;
                $excerpt = mb_strimwidth( $p, 0, 80, '…' );
                /* translators: 1: paragraph number, 2: word count, 3: paragraph excerpt. */
                $long_para_details[] = sprintf( __( '¶%1$d — %2$d words: "%3$s"', 'hack-the-seo' ), ( $i + 1 ), $wc, $excerpt );
            }
        }

        if ( $long_paragraphs === 0 ) {
            $g4['checks'][] = array( 'id' => 'paragraphs', 'status' => 'ok', 'text' => __( 'Reasonably sized paragraphs', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
        } elseif ( $long_paragraphs <= 2 ) {
            /* translators: %d: number of overly long paragraphs. */
            $g4['checks'][] = array( 'id' => 'paragraphs', 'status' => 'warn', 'text' => sprintf( __( '%d paragraph(s) too long (>150 words) — split them up', 'hack-the-seo' ), $long_paragraphs ), 'points' => 5, 'max' => 10, 'details' => $long_para_details, 'fix' => __( 'Break long paragraphs into blocks of 3-4 sentences. Readers and AI engines prefer airy text.', 'hack-the-seo' ) );
        } else {
            /* translators: %d: number of overly long paragraphs. */
            $g4['checks'][] = array( 'id' => 'paragraphs', 'status' => 'fail', 'text' => sprintf( __( '%d paragraphs too long — break up your content', 'hack-the-seo' ), $long_paragraphs ), 'points' => 1, 'max' => 10, 'details' => $long_para_details, 'fix' => __( 'Too many massive blocks of text. Break each paragraph into 3-4 sentences max and add subheadings between sections.', 'hack-the-seo' ) );
        }

        // 15. Heading hierarchy
        $h1_count = count( array_filter( $headings, function( $h ) { return $h['level'] === 1; } ) );
        $has_h2 = ! empty( array_filter( $headings, function( $h ) { return $h['level'] === 2; } ) );
        $has_skip = false;
        $prev_level = 1;
        foreach ( $headings as $h ) {
            if ( $h['level'] > $prev_level + 1 ) { $has_skip = true; break; }
            $prev_level = $h['level'];
        }

        if ( $h1_count === 1 && $has_h2 && ! $has_skip ) {
            $g4['checks'][] = array( 'id' => 'hierarchy', 'status' => 'ok', 'text' => __( 'Correct heading structure — single H1, logical hierarchy', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
        } elseif ( $h1_count > 1 ) {
            /* translators: %d: number of H1 tags found. */
            $g4['checks'][] = array( 'id' => 'hierarchy', 'status' => 'fail', 'text' => sprintf( __( '%d H1 tags — there should only be one', 'hack-the-seo' ), $h1_count ), 'points' => 2, 'max' => 10, 'fix' => __( 'There should be only one H1 per page (the main title). Turn the extra H1s into H2s.', 'hack-the-seo' ) );
        } elseif ( $has_skip ) {
            $g4['checks'][] = array( 'id' => 'hierarchy', 'status' => 'warn', 'text' => __( 'Level skip in the subheadings', 'hack-the-seo' ), 'points' => 5, 'max' => 10, 'fix' => __( 'Your subheadings skip a level (for example H2 then H4 without an H3). Put them back in order.', 'hack-the-seo' ) );
        } elseif ( ! $has_h2 && $words > 300 ) {
            $g4['checks'][] = array( 'id' => 'hierarchy', 'status' => 'warn', 'text' => __( 'No subheadings — structure your content', 'hack-the-seo' ), 'points' => 4, 'max' => 10, 'fix' => __( 'Add subheadings to organize your content. One subheading every 200-300 words.', 'hack-the-seo' ) );
        } else {
            $g4['checks'][] = array( 'id' => 'hierarchy', 'status' => 'ok', 'text' => __( 'Correct structure', 'hack-the-seo' ), 'points' => 8, 'max' => 10 );
        }
        $groups['readability'] = $g4;

        // ═══ GROUP 5: CITABILITÉ GEO (20%) — v1.6.0 ═══
        // Mesure la capacité du contenu à être cité par les moteurs IA (ChatGPT, Perplexity, Gemini…)
        $g5 = array( 'label' => __( 'GEO citability', 'hack-the-seo' ), 'weight' => 20, 'checks' => array() );

        // 16. Réponse directe en introduction (100 premiers mots)
        // Vérifie que l'intro contient au moins une phrase affirmative (pas uniquement des questions)
        // et qu'elle ne commence pas par du remplissage ("Dans cet article, nous allons...")
        $intro_sentences = preg_split( '/(?<=[.!?…])\s+/', trim( $first_words ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
        $has_direct_answer = false;
        $filler_patterns = '/^(dans cet article|dans ce guide|bienvenue|introduction|nous allons|on va voir|vous (allez|êtes)|in this article|welcome)/iu';
        foreach ( $intro_sentences as $sentence ) {
            $s = trim( $sentence );
            if ( mb_strlen( $s ) < 20 ) continue; // trop court pour être une vraie phrase
            // Exclure les questions et le remplissage
            $is_question = mb_substr( rtrim( $s ), -1 ) === '?' || preg_match( '/^(comment|pourquoi|quand|o[uù]|qui|quel|est-ce|what|how|why|when|where|who)\b/iu', $s );
            $is_filler   = preg_match( $filler_patterns, $s );
            if ( ! $is_question && ! $is_filler ) {
                $has_direct_answer = true;
                break;
            }
        }
        if ( $has_direct_answer ) {
            $g5['checks'][] = array( 'id' => 'geo_intro', 'status' => 'ok', 'text' => __( 'Direct answer detected in the introduction', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
        } elseif ( $words < 50 ) {
            $g5['checks'][] = array( 'id' => 'geo_intro', 'status' => 'warn', 'text' => __( 'Content too short to evaluate the introduction', 'hack-the-seo' ), 'points' => 5, 'max' => 10, 'fix' => __( 'Flesh out your content. A good introduction starts by answering the reader\'s question directly.', 'hack-the-seo' ) );
        } else {
            $g5['checks'][] = array( 'id' => 'geo_intro', 'status' => 'fail', 'text' => __( 'No direct answer in the introduction', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => __( 'Start with a sentence that answers the reader\'s question. AI engines often cite the first lines of an article.', 'hack-the-seo' ) );
        }

        // 17. Listes ou tableaux (structuration citable)
        $has_list  = preg_match( '/<(ul|ol)\b/i', $content );
        $has_table = preg_match( '/<table\b/i', $content );
        $list_count = (int) preg_match_all( '/<(ul|ol)\b/i', $content );
        $table_count = (int) preg_match_all( '/<table\b/i', $content );
        $struct_count = $list_count + $table_count;

        if ( $struct_count >= 2 ) {
            /* translators: %d: number of structured elements (lists/tables). */
            $g5['checks'][] = array( 'id' => 'geo_lists', 'status' => 'ok', 'text' => sprintf( __( '%d structured element(s) (lists/tables) — excellent for AI', 'hack-the-seo' ), $struct_count ), 'points' => 10, 'max' => 10 );
        } elseif ( $struct_count === 1 ) {
            $g5['checks'][] = array( 'id' => 'geo_lists', 'status' => 'ok', 'text' => __( '1 structured element detected (list or table)', 'hack-the-seo' ), 'points' => 7, 'max' => 10 );
        } else {
            $g5['checks'][] = array( 'id' => 'geo_lists', 'status' => 'fail', 'text' => __( 'No list or table detected', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => __( 'Add a bulleted list or a comparison table. AI engines love to cite structured content.', 'hack-the-seo' ) );
        }

        // 18. Données chiffrées (chiffres, statistiques, dates)
        // Cherche des patterns de données : nombres avec unités, pourcentages, dates, montants
        // v4.0.148 : le \b final rendait %, €, $, £ inopérants (ce sont des caractères non-mot :
        // « 29€ », « 35% » suivis d'un espace/ponctuation n'ont pas de frontière de mot après
        // l'unité → jamais matchés). On ne garde le \b que pour les unités alphabétiques.
        $num_patterns = (int) preg_match_all( '/\b\d[\d\s,.]*(?:%|€|\$|£|(?:ans?|mois|jours?|heures?|kg|km|m²|millions?|milliards?|k)\b)/iu', $text, $num_m );
        $num_standalone = (int) preg_match_all( '/\b\d{2,}\b/', $text, $num_s ); // nombres de 2+ chiffres
        $num_count = min( $num_patterns + intval( $num_standalone / 3 ), 20 ); // pondéré, cap à 20

        if ( $num_count >= 3 ) {
            $g5['checks'][] = array( 'id' => 'geo_data', 'status' => 'ok', 'text' => __( 'Numeric data present — strengthens credibility', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
        } elseif ( $num_count >= 1 ) {
            $g5['checks'][] = array( 'id' => 'geo_data', 'status' => 'warn', 'text' => __( 'Little numeric data — add some statistics', 'hack-the-seo' ), 'points' => 5, 'max' => 10, 'fix' => __( 'Add concrete figures: percentages, dates, amounts. It strengthens credibility for Google and AI engines.', 'hack-the-seo' ) );
        } else {
            $g5['checks'][] = array( 'id' => 'geo_data', 'status' => 'fail', 'text' => __( 'No numeric data detected', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => __( 'Add figures or dates. Examples: "+35% in 2025", "in 3 steps", "from €29".', 'hack-the-seo' ) );
        }

        // 19. Sources externes (réutilise $external_links déjà calculé)
        if ( $external_links >= 2 ) {
            /* translators: %d: number of external sources cited. */
            $g5['checks'][] = array( 'id' => 'geo_sources', 'status' => 'ok', 'text' => sprintf( __( '%d external source(s) cited — credible for AI', 'hack-the-seo' ), $external_links ), 'points' => 10, 'max' => 10 );
        } elseif ( $external_links === 1 ) {
            $g5['checks'][] = array( 'id' => 'geo_sources', 'status' => 'warn', 'text' => __( 'Only one external source — add a second one', 'hack-the-seo' ), 'points' => 5, 'max' => 10, 'fix' => __( 'Add a second link to a trustworthy source (study, official site). Two sources minimum strengthen your credibility.', 'hack-the-seo' ) );
        } else {
            $g5['checks'][] = array( 'id' => 'geo_sources', 'status' => 'fail', 'text' => __( 'No external source cited', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => __( 'Cite at least one trustworthy source. AI engines and Google value sourced, verifiable content.', 'hack-the-seo' ) );
        }

        // 20. FAQ, définitions ou blocs Q&A
        $has_faq_schema = preg_match( '/FAQPage/i', $content );
        $has_faq_heading = preg_match( '/<h[2-4][^>]*>.*?(FAQ|foire aux questions|questions fréquentes|questions? \/ réponses?)/i', $content );
        $has_definition = preg_match( '/<(dfn|abbr|dl)\b/i', $content );
        // Détection pattern "Qu'est-ce que" / "Définition :" dans les headings
        $has_def_heading = preg_match( '/<h[2-4][^>]*>.*?(qu\x{0027}est-ce que|définition|c\x{0027}est quoi)/iu', $content );
        // Compter les patterns Q&A (heading avec "?" suivi d'un paragraphe)
        $qa_count = (int) preg_match_all( '/<h[2-4][^>]*>[^<]*\?[^<]*<\/h[2-4]>/i', $content );

        $faq_score = 0;
        if ( $has_faq_schema || $has_faq_heading ) $faq_score += 5;
        if ( $has_definition || $has_def_heading ) $faq_score += 3;
        if ( $qa_count >= 3 ) $faq_score += 5;
        elseif ( $qa_count >= 1 ) $faq_score += 2;

        if ( $faq_score >= 5 ) {
            $g5['checks'][] = array( 'id' => 'geo_faq', 'status' => 'ok', 'text' => __( 'FAQ or definitions detected — ideal format for AI', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
        } elseif ( $faq_score >= 2 ) {
            $g5['checks'][] = array( 'id' => 'geo_faq', 'status' => 'warn', 'text' => __( 'Some Q&A elements detected — add an FAQ section', 'hack-the-seo' ), 'points' => 5, 'max' => 10, 'fix' => __( 'Add 2-3 frequently asked questions with short answers. It is the format most cited by AI engines.', 'hack-the-seo' ) );
        } else {
            $g5['checks'][] = array( 'id' => 'geo_faq', 'status' => 'fail', 'text' => __( 'No FAQ or definition detected', 'hack-the-seo' ), 'points' => 0, 'max' => 10, 'fix' => __( 'Add a "Frequently asked questions" section with 2-3 short questions and answers. It is the AI engines\' favorite format.', 'hack-the-seo' ) );
        }

        // 21. Freshness — contenu mis à jour récemment
        // Les IA et Google favorisent les contenus frais. > 12 mois sans mise à jour = périmé.
        $modified_ts = get_post_modified_time( 'U', false, $post );
        $months_since = ( time() - $modified_ts ) / ( 30 * DAY_IN_SECONDS );
        if ( $months_since <= 6 ) {
            $g5['checks'][] = array( 'id' => 'geo_freshness', 'status' => 'ok', 'text' => __( 'Content updated recently — freshness signal', 'hack-the-seo' ), 'points' => 10, 'max' => 10 );
        } elseif ( $months_since <= 12 ) {
            $g5['checks'][] = array( 'id' => 'geo_freshness', 'status' => 'warn', 'text' => __( 'Last updated more than 6 months ago', 'hack-the-seo' ), 'points' => 5, 'max' => 10, 'fix' => __( 'Refresh this article: check the figures, add recent information. Google and AI engines prefer fresh content.', 'hack-the-seo' ) );
        } else {
            $fresh_months = round( $months_since );
            /* translators: %d: number of months since the last update. */
            $g5['checks'][] = array( 'id' => 'geo_freshness', 'status' => 'fail', 'text' => sprintf( __( 'Outdated content — no update in %d months', 'hack-the-seo' ), $fresh_months ), 'points' => 0, 'max' => 10, 'fix' => __( 'This article has not been modified in over a year. Update it with current data to improve its visibility.', 'hack-the-seo' ) );
        }

        $groups['geo'] = $g5;

        // Réordonner les groupes pour l'affichage : SEO base > Contenu > GEO > Meta > Lisibilité
        $groups = array(
            'seo_base'    => $groups['seo_base'],
            'content'     => $groups['content'],
            'geo'         => $groups['geo'],
            'meta'        => $groups['meta'],
            'readability' => $groups['readability'],
        );

        // ═══ HIDDEN PENALTY: Over-optimization ═══
        // Best practice 2026: Google Helpful Content Update penalizes keyword stuffing above 2.5%
        $penalty = 0;
        if ( $kw && $words > 0 ) {
            $kw_count = mb_substr_count( $text_lower, $kw );
            $density  = ( $kw_count * htsfree_word_count( $kw ) ) / $words * 100;
            if ( $density > 2.5 ) {
                $penalty = min( 15, round( ( $density - 2.5 ) * 6 ) ); // up to -15
            }
        }

        // ═══ COMPUTE SCORE ═══
        $weighted_total = 0;
        $weighted_max   = 0;
        foreach ( $groups as $g ) {
            $group_pts = array_sum( array_column( $g['checks'], 'points' ) );
            $group_max = array_sum( array_column( $g['checks'], 'max' ) );
            $group_pct = $group_max > 0 ? $group_pts / $group_max : 0;
            $weighted_total += $group_pct * $g['weight'];
            $weighted_max   += $g['weight'];
        }

        $score = $weighted_max > 0 ? round( ( $weighted_total / $weighted_max ) * 100 ) : 0;
        $score = max( 0, $score - $penalty );

        // v4.0.149 — Dual score Google / GEO (panneau Cockpit). Dérivés des MÊMES groupes,
        // sans toucher au score global `score` (SSOT de _hts_combined_score et de tout l'aval).
        //  • GEO   = groupe « Citabilité GEO » seul (réponse directe, listes, données, sources,
        //            FAQ, fraîcheur) → capacité à être cité par ChatGPT/Perplexity.
        //  • Google = les 4 autres groupes (SEO base, contenu, meta, lisibilité) renormalisés.
        $geo_pts = array_sum( array_column( $groups['geo']['checks'], 'points' ) );
        $geo_max = array_sum( array_column( $groups['geo']['checks'], 'max' ) );
        $geo_score = $geo_max > 0 ? (int) round( $geo_pts / $geo_max * 100 ) : 0;

        $g_total = 0; $g_max = 0;
        foreach ( $groups as $gk => $g ) {
            if ( $gk === 'geo' ) continue;
            $gp = array_sum( array_column( $g['checks'], 'points' ) );
            $gm = array_sum( array_column( $g['checks'], 'max' ) );
            $gpct = $gm > 0 ? $gp / $gm : 0;
            $g_total += $gpct * $g['weight'];
            $g_max   += $g['weight'];
        }
        $google_score = $g_max > 0 ? (int) round( $g_total / $g_max * 100 ) : 0;
        $google_score = max( 0, $google_score - $penalty ); // la pénalité de sur-optim est un signal Google

        // Debug metadata for diagnostic panel
        $debug = array(
            'words'           => $words,
            'content_bytes'   => strlen( $content ),
            'text_bytes'      => strlen( $text ),
            'headings'        => count( $headings ),
            'h1_count'        => count( array_filter( $headings, function( $h ) { return $h['level'] === 1; } ) ),
            'images'          => count( $images ),
            'internal_links'  => $internal_links,
            'external_links'  => $external_links,
            'kw'              => $kw,
            'has_overrides'   => ! empty( $overrides ),
            'content_source'  => ! empty( $overrides ) ? 'live_editor' : ( class_exists( 'HTSFree_Content_Extractor' ) ? 'content_extractor' : 'post_content' ),
            // v4.1.41 : d'où vient le H1 évalué. « titre WP » = aucun <h1> trouvé dans le contenu
            // (le thème le rend hors post_content, ou le builder ne l'expose pas à l'extraction).
            'h1_source'       => $h1_is_virtual ? 'WP title (virtual)' : 'content',
            'content_preview' => mb_strimwidth( $text, 0, 200, '…' ),
        );

        $result = array(
            'score'        => $score,
            'google_score' => $google_score,
            'geo_score'    => $geo_score,
            'groups'       => $groups,
            'penalty'      => $penalty,
            'debug'        => $debug,
        );
        if ( empty( $overrides ) ) {
            $request_cache[ $cache_key ] = $result;
        }
        return $result;
    }

    /* ══════════════════════════════════════════════════════════════════
     *  RENDER
     * ══════════════════════════════════════════════════════════════════ */

    /**
     * Feuilles du panneau et du resume lateral.
     *
     * Le CSS ne part plus en balise ecrite a la main : il est confie au coeur
     * par wp_add_inline_style(). Or le coeur imprime les feuilles dans
     * l'entete, AVANT que les metaboxes ne soient rendues : un appel depuis
     * render() arriverait apres la sortie et serait purement perdu (la poignee
     * est deja marquee « done », WP ne la reimprime jamais). Le CSS est donc
     * emis ici, sur admin_enqueue_scripts, ou get_current_screen() repond deja.
     *
     * Contenu deplace mot pour mot depuis render() et render_summary().
     *
     * @return void
     */
    public function panel_css() {
        $s = get_current_screen();
        if ( ! $s || 'post' !== $s->base ) {
            return;
        }
        if ( get_option( 'htsfree_module_meta_tags', '1' ) !== '1' ) {
            return;
        }
        $hts_panel_css = <<<'HTSCSS'
        /* ─── HTS Panel — v4.0.147 design refresh ─── */
        #hts-seo-panel { border-color: #e4e7ec; border-radius: 8px; overflow: hidden; }
        #hts-seo-panel .postbox-header,
        #hts-seo-panel .postbox-header h2,
        #hts-seo-panel h2.hndle { background: #fff !important; color: #101828 !important; border-bottom: 1px solid #eaecf0 !important; font-size: 13px !important; }
        #hts-seo-panel .inside { padding: 0 !important; margin: 0 !important; }

        .hp { --c-bg:#fff; --c-surface:#f8fafc; --c-border:#eaecf0; --c-border2:#d8dde6; --c-text:#101828; --c-text1:#101828; --c-text2:#475467; --c-text3:#98a2b3;
              --c-ok:#16a34a; --c-ok-bg:#f0fdf4; --c-warn:#d97706; --c-warn-bg:#fffbeb; --c-fail:#dc2626; --c-fail-bg:#fef2f2; --c-blue:#2563eb; --c-blue-bg:#eff6ff;
              --c-accent:#6366f1; --c-accent-bg:#eef2ff; --c-primary:#6366f1;
              --c-geo:#0891b2; --c-geo-bg:#e5f6fb;
              font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color: var(--c-text); line-height: 1.5; font-size:13px; }
        .hp *, .hp *::before, .hp *::after { box-sizing: border-box; }
        .hp .hts-hidden { display:none !important; }

        /* ─ Spinner (était référencé mais jamais défini) ─ */
        .hp-spinner { display:inline-block; width:14px; height:14px; border:2px solid var(--c-border2); border-top-color:var(--c-accent); border-radius:50%; vertical-align:-2px; margin-right:6px; animation:hp-spin .7s linear infinite; }
        @keyframes hp-spin { to { transform:rotate(360deg); } }

        /* ─ Score strip ─ */
        .hp-strip { display:flex; align-items:center; gap:14px; padding:16px 20px; background:var(--c-bg); border-bottom:1px solid var(--c-border); flex-wrap:wrap; }
        .hp-ring { position:relative; width:56px; height:56px; flex-shrink:0; }
        .hp-ring svg { width:56px; height:56px; transform:rotate(-90deg); }
        .hp-ring .track { fill:none; stroke:#eef1f5; stroke-width:4.5; }
        .hp-ring .bar { fill:none; stroke-width:4.5; stroke-linecap:round; transition:stroke-dashoffset .6s ease, stroke .3s ease; }
        .hp-ring .num { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; font-size:17px; font-weight:700; letter-spacing:-.3px; }
        .hp-strip-info { flex:1; min-width:140px; }
        .hp-strip-info strong { font-size:14px; display:block; letter-spacing:-.1px; }
        .hp-strip-info small { color:var(--c-text3); font-size:12px; }
        .hp-chip { display:inline-flex; align-items:center; gap:5px; font-size:11px; font-weight:600; padding:3px 10px; border-radius:20px; white-space:nowrap; max-width:180px; overflow:hidden; text-overflow:ellipsis; }
        .hp-kw { display:inline-flex; align-items:center; background:var(--c-blue-bg); color:var(--c-blue); font-size:11px; font-weight:600; padding:3px 10px; border-radius:20px; white-space:nowrap; max-width:200px; overflow:hidden; text-overflow:ellipsis; }
        .hp-chip--noindex { background:var(--c-fail-bg); color:var(--c-fail); }
        .hp-chip--noindex::before { content:''; width:6px; height:6px; border-radius:50%; background:var(--c-fail); }

        /* ─ Buttons ─ */
        .hp-btn { display:inline-flex; align-items:center; gap:6px; background:var(--c-bg); border:1px solid var(--c-border2); color:var(--c-text2); padding:7px 14px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer; transition:all .15s; line-height:1.3; }
        .hp-btn:hover { border-color:var(--c-accent); color:var(--c-accent); background:var(--c-accent-bg); }
        .hp-btn:disabled { opacity:.55; cursor:default; }
        .hp-btn--primary, .hp-btn[style*="--c-accent"] { }
        .hp-btn-primary { background:var(--c-accent); border-color:var(--c-accent); color:#fff; }
        .hp-btn-primary:hover { background:#4f46e5; border-color:#4f46e5; color:#fff; }

        /* ─ Tabs (badge inline — fini le chevauchement du label) ─ */
        .hp-tabs { display:flex; border-bottom:1px solid var(--c-border); background:var(--c-bg); overflow-x:auto; scrollbar-width:none; }
        .hp-tabs::-webkit-scrollbar { display:none; }
        .hp-tab { flex:1 0 auto; display:inline-flex; align-items:center; justify-content:center; gap:6px; padding:11px 14px; text-align:center; font-size:12.5px; font-weight:600; color:var(--c-text3); cursor:pointer; border-bottom:2px solid transparent; transition:color .15s, border-color .15s, background .15s; user-select:none; white-space:nowrap; }
        .hp-tab:hover { color:var(--c-text2); background:var(--c-surface); }
        .hp-tab.on { color:var(--c-accent); border-bottom-color:var(--c-accent); }
        .hp-tab .ct { position:static; min-width:17px; height:17px; background:var(--c-fail); color:#fff; font-size:10px; font-weight:700; border-radius:9px; display:inline-flex; align-items:center; justify-content:center; padding:0 5px; line-height:1; }

        /* ─ Panels ─ */
        .hp-pane { display:none; padding:20px; }
        .hp-pane.on { display:block; }

        /* ─ Fields ─ */
        .hp-f { margin-bottom:16px; }
        .hp-f label { display:block; font-size:11px; font-weight:700; color:var(--c-text2); text-transform:uppercase; letter-spacing:.5px; margin-bottom:6px; }
        .hp-f input[type="text"], .hp-f input[type="url"], .hp-f textarea, .hp-f select { width:100%; padding:9px 12px; border:1px solid var(--c-border2); border-radius:8px; font-size:13.5px; color:var(--c-text); background:var(--c-bg); transition:border-color .15s, box-shadow .15s; font-family:inherit; }
        .hp-f input:focus, .hp-f textarea:focus, .hp-f select:focus { outline:none; border-color:var(--c-accent); box-shadow:0 0 0 3px rgba(99,102,241,.12); }
        .hp-f textarea { height:60px; resize:vertical; }
        .hp-f .sub { display:flex; justify-content:space-between; margin-top:4px; font-size:11px; color:var(--c-text3); }
        .hp-f .sub .over { color:var(--c-fail); font-weight:700; }
        .hp-f .sub code { background:var(--c-surface); border:1px solid var(--c-border); padding:1px 5px; border-radius:4px; font-size:10px; color:var(--c-text2); }
        .hp-hint { font-size:11px; color:var(--c-text3); margin-top:4px; }

        /* ─ SERP preview ─ */
        .hp-serp { background:#fff; border:1px solid var(--c-border2); border-radius:12px; padding:16px 18px; margin-top:12px; transition:max-width .25s ease; box-shadow:0 1px 2px rgba(16,24,40,.04); }
        .hp-serp .su { font-size:12px; color:#202124; display:flex; align-items:center; gap:8px; }
        .hp-serp .su .ico { width:18px; height:18px; border-radius:50%; background:#f1f3f4; border:1px solid #e4e7ec; display:flex; align-items:center; justify-content:center; font-size:9px; font-weight:700; color:#5f6368; flex-shrink:0; }
        .hp-serp .st { font-size:17px; color:#1a0dab; margin:4px 0 2px; line-height:1.3; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .hp-serp .st:hover { text-decoration:underline; cursor:pointer; }
        .hp-serp .sd { font-size:12.5px; color:#4d5156; line-height:1.5; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
        .hp-serp .sd b { font-weight:700; color:#202124; }
        .hp-serp-bar { display:inline-flex; gap:0; margin-top:10px; border:1px solid var(--c-border2); border-radius:8px; overflow:hidden; }
        .hp-serp-bar button { padding:4px 14px; font-size:11px; border:none; background:var(--c-bg); color:var(--c-text3); cursor:pointer; font-weight:600; transition:all .15s; }
        .hp-serp-bar button + button { border-left:1px solid var(--c-border2); }
        .hp-serp-bar button.on { color:var(--c-accent); background:var(--c-accent-bg); }

        /* ─ Analysis groups ─ */
        .hp-grp { margin-bottom:12px; border:1px solid var(--c-border); border-radius:10px; overflow:hidden; background:var(--c-bg); }
        .hp-grp-head { display:flex; align-items:center; justify-content:space-between; gap:8px; padding:11px 14px; background:var(--c-surface); cursor:pointer; user-select:none; }
        .hp-grp-head:hover { background:#f1f4f9; }
        .hp-grp-head span:first-child { font-size:13px; font-weight:600; }
        .hp-grp-badge { font-size:10.5px; font-weight:700; padding:3px 10px; border-radius:12px; white-space:nowrap; }
        .hp-grp-badge.ok { background:var(--c-ok-bg); color:var(--c-ok); }
        .hp-grp-badge.warn { background:var(--c-warn-bg); color:var(--c-warn); }
        .hp-grp-badge.fail { background:var(--c-fail-bg); color:var(--c-fail); }
        .hp-grp-body { border-top:1px solid var(--c-border); }
        .hp-chk { display:flex; align-items:flex-start; flex-wrap:wrap; gap:10px; padding:9px 14px; font-size:12.5px; color:var(--c-text2); border-bottom:1px solid var(--c-border); }
        .hp-chk:last-child { border-bottom:none; }
        .hp-dot { flex-shrink:0; width:8px; height:8px; border-radius:50%; margin-top:5px; }
        .hp-dot.ok { background:var(--c-ok); }
        .hp-dot.warn { background:var(--c-warn); }
        .hp-dot.fail { background:var(--c-fail); }
        .hp-chk-details { flex-wrap:wrap; }
        .hp-detail-toggle { cursor:pointer; color:var(--c-primary); font-size:11px; text-decoration:none; margin-left:4px; transition:transform .15s; display:inline-block; }
        .hp-chk-details.open .hp-detail-toggle { transform:rotate(90deg); }
        .hp-detail-list { display:none; width:100%; margin:6px 0 0 18px; }
        .hp-chk-details.open .hp-detail-list { display:block; }
        .hp-chk-advice { display:none; width:100%; margin:4px 0 2px 18px; padding:8px 12px; font-size:12px; color:var(--c-text2); line-height:1.5; background:var(--c-accent-bg); border-radius:8px; border-left:2px solid var(--c-accent); }
        .hp-chk-fix.show-fix .hp-chk-advice { display:block; }
        .hp-fix-toggle { cursor:pointer; color:var(--c-primary); font-size:12px; text-decoration:none; margin-left:4px; opacity:.7; transition:opacity .15s; }
        .hp-fix-toggle:hover { opacity:1; }
        .hp-dbg-card { background:var(--c-surface); border:1px solid var(--c-border); border-radius:8px; padding:9px 10px; text-align:center; }
        .hp-dbg-card small { display:block; font-size:10px; color:var(--c-text3); text-transform:uppercase; letter-spacing:.4px; margin-bottom:2px; }
        .hp-dbg-card strong { display:block; font-size:15px; color:var(--c-text); }
        .hp-detail-item { font-size:11.5px; color:var(--c-text3); padding:3px 0 3px 10px; border-left:2px solid var(--c-warn); margin-bottom:3px; line-height:1.4; }

        /* ─ Penalty ─ */
        .hp-penalty { margin-top:12px; padding:10px 14px; background:var(--c-fail-bg); border:1px solid rgba(220,38,38,.15); border-radius:10px; font-size:12px; color:var(--c-fail); }

        /* ─ Toggle ─ */
        .hp-tgl { display:flex; align-items:center; gap:10px; padding:10px 12px; border:1px solid var(--c-border2); border-radius:8px; margin-bottom:8px; cursor:pointer; transition:border-color .15s, background .15s; background:var(--c-bg); }
        .hp-tgl:hover { border-color:var(--c-accent); }
        .hp-tgl:has(input:checked) { border-color:var(--c-accent); background:var(--c-accent-bg); }
        .hp-tgl input { accent-color:var(--c-accent); width:15px; height:15px; flex-shrink:0; }
        .hp-tgl .t { font-size:13px; font-weight:600; color:var(--c-text); }
        .hp-tgl .d { font-size:11px; color:var(--c-text3); margin-top:1px; }

        /* ─ Image picker ─ */
        .hp-img { display:flex; align-items:center; gap:12px; padding:12px; border:1px dashed var(--c-border2); border-radius:10px; cursor:pointer; transition:border-color .15s, background .15s; }
        .hp-img:hover { border-color:var(--c-accent); background:var(--c-accent-bg); }
        .hp-img img { width:52px; height:52px; object-fit:cover; border-radius:8px; }
        .hp-img .ph { width:52px; height:52px; background:var(--c-surface); border:1px solid var(--c-border); border-radius:8px; display:flex; align-items:center; justify-content:center; color:var(--c-text3); font-size:18px; }

        /* ─ Top fixes ─ */
        .hp-fixes { padding:8px 20px 10px; background:var(--c-bg); border-bottom:1px solid var(--c-border); }
        .hp-fix { display:flex; align-items:flex-start; gap:8px; font-size:12px; color:var(--c-text2); padding:3px 0; line-height:1.45; }
        .hp-fix-dot { width:6px; height:6px; border-radius:50%; flex-shrink:0; margin-top:5px; }
        .hp-fix.fail .hp-fix-dot { background:var(--c-fail); }
        .hp-fix.warn .hp-fix-dot { background:var(--c-warn); }

        /* ═ v4.0.149 Cockpit : dual-gauge Google + GEO ═ */
        .hp-cockpit { display:flex; gap:12px; padding:16px 18px; background:var(--c-bg); border-bottom:1px solid var(--c-border); }
        .hp-gauge { flex:1; display:flex; align-items:center; gap:12px; padding:12px 14px; border:1px solid var(--c-border); border-radius:12px; background:var(--c-bg); min-width:0; }
        .hp-gauge .hp-ring2 { position:relative; width:52px; height:52px; flex-shrink:0; }
        .hp-gauge .hp-ring2 svg { width:52px; height:52px; transform:rotate(-90deg); }
        .hp-gauge .hp-ring2 .track { fill:none; stroke:#eef1f5; stroke-width:5; }
        .hp-gauge .hp-ring2 .bar { fill:none; stroke-width:5; stroke-linecap:round; transition:stroke-dashoffset .7s cubic-bezier(.2,.7,.2,1), stroke .3s; }
        .hp-gauge .hp-ring2 .num { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; font-size:16px; font-weight:800; font-variant-numeric:tabular-nums; letter-spacing:-.02em; }
        .hp-gauge .gm { min-width:0; }
        .hp-gauge .gm .lbl2 { font-size:10px; font-weight:700; letter-spacing:.09em; text-transform:uppercase; color:var(--c-text3); }
        .hp-gauge .gm strong { display:block; font-size:14.5px; letter-spacing:-.01em; line-height:1.2; }
        .hp-gauge .gm .verdict { font-size:12px; color:var(--c-text2); margin-top:2px; font-weight:600; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .hp-gauge--geo { background:linear-gradient(180deg,#f3fbfd,#fff); border-color:#cdeaf1; }
        .hp-cockpit-side { display:flex; flex-direction:column; gap:6px; align-items:flex-end; justify-content:center; flex-shrink:0; }

        /* ═ Coach : cartes d'action ═ */
        .hp-coach { display:flex; flex-direction:column; gap:10px; margin-bottom:18px; }
        .hp-cc { display:flex; gap:12px; padding:13px 14px; border:1px solid var(--c-border); border-radius:13px; background:var(--c-bg); transition:border-color .15s, box-shadow .15s; }
        .hp-cc:hover { border-color:var(--c-border2); box-shadow:0 6px 18px -12px rgba(15,20,36,.3); }
        .hp-cc-ic { width:32px; height:32px; flex:0 0 auto; border-radius:9px; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:14px; }
        .hp-cc-ic.geo { background:var(--c-geo-bg,#e5f6fb); color:var(--c-geo,#0891b2); }
        .hp-cc-ic.seo { background:var(--c-accent-bg); color:var(--c-accent); }
        .hp-cc-ic.warn { background:var(--c-warn-bg); color:var(--c-warn); }
        .hp-cc-ic.fail { background:var(--c-fail-bg); color:var(--c-fail); }
        .hp-cc .bd { flex:1; min-width:0; }
        .hp-cc .bd .sub { font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.07em; color:var(--c-text3); margin-bottom:3px; }
        .hp-cc .bd p { margin:0 0 9px; font-size:13px; color:var(--c-text); line-height:1.45; }
        .hp-cc-empty { display:flex; align-items:center; gap:8px; padding:12px 14px; border-radius:11px; background:var(--c-ok-bg); color:var(--c-text2); font-size:12.5px; font-weight:600; }
        .hp-cc-empty b { color:var(--c-ok); }

        /* ═ Aperçu : citation IA ═ */
        .hp-ai { border:1px solid #cdeaf1; border-radius:14px; background:#fff; padding:14px 15px; }
        .hp-ai .who { display:flex; align-items:center; gap:8px; margin-bottom:8px; }
        .hp-ai .who .av { width:22px; height:22px; border-radius:6px; background:var(--c-geo,#0891b2); color:#fff; display:flex; align-items:center; justify-content:center; font-size:11px; font-weight:800; }
        .hp-ai .who span { font-size:11.5px; font-weight:700; color:var(--c-text2); }
        .hp-ai blockquote { margin:0; font-size:13.5px; line-height:1.6; color:var(--c-text); }
        .hp-ai blockquote mark { background:var(--c-geo-bg,#e5f6fb); color:var(--c-geo,#0891b2); padding:0 3px; border-radius:3px; font-weight:600; }
        .hp-ai .cite { margin-top:9px; padding-top:9px; border-top:1px dashed var(--c-border); font-size:11px; color:var(--c-text3); }
        .hp-section-lbl { font-size:10.5px; font-weight:700; letter-spacing:.09em; text-transform:uppercase; color:var(--c-text3); margin:0 0 8px; display:block; }
        .hp-collapse-head { display:flex; align-items:center; justify-content:space-between; padding:11px 14px; border:1px dashed var(--c-border); border-radius:10px; color:var(--c-text2); font-size:12.5px; font-weight:600; cursor:pointer; margin-top:6px; }
        .hp-collapse-head:hover { border-color:var(--c-accent); color:var(--c-accent); }
        .hp-collapse-body { display:none; margin-top:12px; }
        .hp-collapse.open .hp-collapse-body { display:block; }
        .hp-collapse.open .hp-collapse-head .caret { transform:rotate(180deg); }
        .hp-collapse-head .caret { transition:transform .15s; }

        /* ═ Panneaux de champs ═ */
        .hp-panel { border:1px solid var(--c-border); border-radius:12px; padding:14px; margin-bottom:16px; background:var(--c-bg); }
        .hp-panel--seo { border-color:#dce0fb; background:linear-gradient(180deg,#fbfbff,#fff); }
        .hp-panel-head { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:12px; }
        .hp-panel-title { display:inline-flex; align-items:center; gap:8px; font-size:12.5px; font-weight:700; color:var(--c-text); }
        .hp-panel-ic { width:24px; height:24px; border-radius:7px; display:inline-flex; align-items:center; justify-content:center; font-size:13px; font-weight:800; }
        .hp-panel-ic.seo { background:var(--c-accent-bg); color:var(--c-accent); }

        /* Déroulant de propositions (s'ouvre sous les champs) */

        /* ─ Schema embarqué (onglet Avancé) ─ */
        .hp-schema-embed { border:1px solid var(--c-border); border-radius:10px; padding:14px; background:var(--c-bg); }
        .hp-schema-embed .hts-sp-row label { display:block; font-size:11px; font-weight:700; color:var(--c-text2); text-transform:none; letter-spacing:0; margin-bottom:3px; }
        .hp-schema-embed .hts-sp-row { margin:10px 0; }
        .hp-schema-embed .hts-sp-row input, .hp-schema-embed .hts-sp-row select, .hp-schema-embed .hts-sp-row textarea { width:100%; padding:7px 10px; border:1px solid var(--c-border2); border-radius:8px; font-size:12.5px; color:var(--c-text); background:var(--c-bg); }
        .hp-schema-embed .hts-sp-row input:focus, .hp-schema-embed .hts-sp-row select:focus, .hp-schema-embed .hts-sp-row textarea:focus { outline:none; border-color:var(--c-accent); box-shadow:0 0 0 3px rgba(99,102,241,.12); }
        .hp-schema-embed .hts-sp-fields { background:var(--c-surface); border:1px solid var(--c-border); border-radius:8px; }
        .hp-schema-embed .hts-sp-hint { font-size:11px; color:var(--c-text3); }
            /* Hide sidebar summary in Gutenberg — the PluginPostStatusInfo widget is used instead */
            body.block-editor-page #hts-seo-summary { display:none !important; }
            .hts-summary-wrap { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; }
            .hts-summary-top { display:flex; align-items:center; gap:12px; margin-bottom:12px; }
            .hts-summary-ring { position:relative; width:48px; height:48px; flex-shrink:0; }
            .hts-summary-ring svg { transform:rotate(-90deg); }
            .hts-summary-num { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; font-size:14px; font-weight:700; }
            .hts-summary-info { flex:1; min-width:0; }
            .hts-summary-kw { display:inline-block; background:#eff6ff; color:#2563eb; padding:1px 8px; border-radius:10px; font-size:11px; font-weight:600; max-width:100%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
            .hts-summary-words { font-size:11px; color:#6b7280; margin-top:2px; }
            .hts-summary-issues { margin:0; padding:0; list-style:none; }
            .hts-summary-issues li { display:flex; align-items:flex-start; gap:8px; padding:5px 0; font-size:12px; color:#374151; border-top:1px solid #f3f4f6; }
            .hts-summary-issues li:first-child { border-top:none; }
            .hts-summary-dot { width:6px; height:6px; border-radius:50%; flex-shrink:0; margin-top:5px; }
            .hts-summary-dot.fail { background:#dc2626; }
            .hts-summary-dot.warn { background:#d97706; }
            .hts-summary-link { display:block; text-align:center; margin-top:10px; font-size:12px; color:#2563eb; text-decoration:none; }
            .hts-summary-link:hover { text-decoration:underline; }
HTSCSS;
        htsfree_inline_css( $hts_panel_css );
    }

    public function render( $post ) {
        // ── Cockpit guard: if core module is OFF, show disabled message ──
        if ( get_option( 'htsfree_module_meta_tags', '1' ) !== '1' ) {
            echo '<div style="padding:20px;text-align:center;color:#64748b;font-size:13px;">';
            echo '<p style="font-size:15px;font-weight:600;margin-bottom:8px;">' . esc_html__( 'Meta Tags module disabled', 'hack-the-seo' ) . '</p>';
            /* translators: %s: link to the SEO Settings page. */
            echo '<p>' . sprintf( esc_html__( 'Re-enable it in %s to use the SEO panel.', 'hack-the-seo' ), '<a href="' . esc_url( admin_url( 'admin.php?page=htsfree-seo-settings' ) ) . '">' . esc_html__( 'SEO Settings', 'hack-the-seo' ) . '</a>' ) . '</p>';
            echo '</div>';
            return;
        }

        // ── Builder detection: show helpful banner ──
        if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
            HTSFree_Content_Extractor::get_content( $post->ID ); // triggers detection
            $builder = HTSFree_Content_Extractor::get_detected_builder();
            $builder_names = array(
                'elementor' => 'Elementor',
                'divi'      => 'Divi',
                'wpbakery'  => 'WPBakery',
                'beaver'    => 'Beaver Builder',
                'oxygen'    => 'Oxygen',
                'bricks'    => 'Bricks',
                'brizy'     => 'Brizy',
            );
            // Also match "elementor+woo" etc.
            $base_builder = explode( '+', $builder )[0];
            if ( isset( $builder_names[ $base_builder ] ) ) {
                $name = $builder_names[ $base_builder ];
                echo '<div style="padding:10px 14px;margin:0 0 1px;background:#eff6ff;border-bottom:1px solid #bfdbfe;font-size:12px;color:#1e40af;line-height:1.5;">';
                /* translators: %s: page builder name (e.g. Elementor). */
                echo '<strong>' . sprintf( esc_html__( '%s detected', 'hack-the-seo' ), esc_html( $name ) ) . '</strong> &mdash; ';
                echo esc_html__( 'The SEO analysis is based on the saved content. ', 'hack-the-seo' );
                /* translators: %s: page builder name (e.g. Elementor). */
                echo sprintf( esc_html__( 'Edit in %s, save, then come back here to see the updated score. ', 'hack-the-seo' ), esc_html( $name ) );
                echo esc_html__( 'The meta fields (title, description, schema) can be edited below.', 'hack-the-seo' );
                echo '</div>';
            }
        }

        // ── Freshness alert: article not updated for > 12 months ──
        $modified_ts = get_post_modified_time( 'U', false, $post );
        if ( $modified_ts && $post->post_status === 'publish' ) {
            $months_since = ( time() - $modified_ts ) / ( 30 * DAY_IN_SECONDS );
            if ( $months_since > 12 ) {
                $m = round( $months_since );
                echo '<div style="padding:10px 14px;margin:0 0 1px;background:#fef2f2;border-bottom:1px solid #fecaca;font-size:12px;color:#991b1b;line-height:1.5;display:flex;align-items:center;gap:8px;">';
                if ( class_exists( 'HTS_Icons' ) ) { HTS_Icons::render( 'alert-triangle', 'hts-icon--sm hts-icon--danger' ); }
                /* translators: %s: number of months since the last update. */
                echo '<span><strong>' . esc_html__( 'Outdated content', 'hack-the-seo' ) . '</strong> &mdash; ' . sprintf( esc_html__( 'Last updated %s months ago. ', 'hack-the-seo' ), esc_html( $m ) );
                echo esc_html__( 'Refresh the information to improve your visibility on Google and AI engines.', 'hack-the-seo' ) . '</span>';
                echo '</div>';
            }
        }

        wp_nonce_field( self::NONCE, '_hts_seo_panel_nonce' );
        $d = $this->get_post_data( $post );
        // v1.1.25 : valeurs affichees a l'ouverture. A l'enregistrement, un champ que
        // l'utilisateur n'a pas touche n'est pas reecrit : il n'efface donc plus une valeur
        // que Yoast (ou Rank Math, SEOPress, AIOSEO) vient de mettre a jour dans la meme requete.
        foreach ( array( 'meta_title', 'meta_desc', 'og_title', 'og_desc', 'tw_title', 'tw_desc' ) as $hts_champ ) {
            echo '<input type="hidden" name="hts_initial[' . esc_attr( $hts_champ ) . ']" value="' . esc_attr( (string) $d[ $hts_champ ] ) . '">';
        }
        $analysis = $this->run_checks( $post->ID );
        $score = $analysis['score'];
        $is_front_page = ( (int) get_option( 'page_on_front' ) === $post->ID && get_option( 'show_on_front' ) === 'page' );
        ?>


        <div class="hp" id="hp" data-pid="<?php echo (int) $post->ID; ?>">

            <!-- ═ Cockpit : dual-gauge Google + GEO ═ -->
            <?php
            // v1.0.12 : variables jauge définies inconditionnellement (une fiche produit
            // exemptée n'a pas de jauge, mais l'onglet Aperçu réutilise $geo_sc plus bas).
            $g_score  = isset( $analysis['google_score'] ) ? (int) $analysis['google_score'] : (int) $score;
            $geo_sc   = isset( $analysis['geo_score'] ) ? (int) $analysis['geo_score'] : 0;
            $g_col    = $this->color( $g_score );
            $geo_col  = '#0891b2';
            $dash     = 163.4; // 2πr, r=26
            ?>
            <?php if ( ! empty( $analysis['exempt'] ) ) : ?>
            <!-- v1.0.12 : fiche produit exemptée — pas de jauge plutôt qu'un chiffre faux.
                 Sans #hp-ring, le JS live (hpDoRefresh) se désarme tout seul (garde if(!ring)). -->
            <div class="hp-cockpit" style="display:block;">
                <strong style="display:block;font-size:13px;color:#101828;margin-bottom:2px;"><?php esc_html_e( 'WooCommerce product', 'hack-the-seo' ); ?></strong>
                <span style="font-size:12.5px;color:#475467;line-height:1.6;">
                    <?php esc_html_e( 'The editorial score (800 words, H1…) does not apply to a product page, so no score is displayed rather than a misleading one. The meta, preview and advanced tabs below are fully active.', 'hack-the-seo' ); ?>
                    <?php esc_html_e( 'The dedicated WooCommerce product analysis is part of Ultra.', 'hack-the-seo' ); ?>
                </span>
            </div>
            <?php else : ?>
            <div class="hp-cockpit">
                <div class="hp-gauge">
                    <div class="hp-ring2" id="hp-ring">
                        <svg viewBox="0 0 60 60">
                            <circle class="track" cx="30" cy="30" r="26"/>
                            <circle class="bar" id="hp-bar" cx="30" cy="30" r="26"
                                    stroke-dasharray="<?php echo esc_attr( $dash ); ?>" stroke-dashoffset="<?php echo esc_attr( round( $dash - ( $dash * $g_score / 100 ), 1 ) ); ?>"
                                    stroke="<?php echo esc_attr( $g_col ); ?>"/>
                        </svg>
                        <div class="num" id="hp-num" style="color:<?php echo esc_attr( $g_col ); ?>"><?php echo (int) $g_score; ?></div>
                    </div>
                    <div class="gm">
                        <span class="lbl2"><?php esc_html_e( 'Search ranking', 'hack-the-seo' ); ?></span>
                        <strong>Google</strong>
                        <div class="verdict" id="hp-label" style="color:<?php echo esc_attr( $g_col ); ?>"><?php echo esc_html( $this->label( $g_score ) ); ?></div>
                    </div>
                </div>
                <div class="hp-gauge hp-gauge--geo">
                    <div class="hp-ring2" id="hp-ring-geo">
                        <svg viewBox="0 0 60 60">
                            <circle class="track" cx="30" cy="30" r="26"/>
                            <circle class="bar" id="hp-bar-geo" cx="30" cy="30" r="26"
                                    stroke-dasharray="<?php echo esc_attr( $dash ); ?>" stroke-dashoffset="<?php echo esc_attr( round( $dash - ( $dash * $geo_sc / 100 ), 1 ) ); ?>"
                                    stroke="<?php echo esc_attr( $geo_col ); ?>"/>
                        </svg>
                        <div class="num" id="hp-num-geo" style="color:<?php echo esc_attr( $geo_col ); ?>"><?php echo (int) $geo_sc; ?></div>
                    </div>
                    <div class="gm">
                        <span class="lbl2"><?php esc_html_e( 'AI citability', 'hack-the-seo' ); ?></span>
                        <strong>GEO</strong>
                        <div class="verdict" id="hp-label-geo"><?php echo esc_html( $this->geo_label( $geo_sc ) ); ?></div>
                    </div>
                </div>
                <div class="hp-cockpit-side">
                    <?php if ( strpos( $d['robots'], 'noindex' ) !== false ) : ?><span class="hp-chip hp-chip--noindex" title="<?php esc_attr_e( 'This page will not be indexed by Google (adjustable in the Advanced tab)', 'hack-the-seo' ); ?>">Noindex</span><?php endif; ?>
                    <?php if ( $d['focus_kw'] ) : ?><span class="hp-kw" title="<?php echo esc_attr( $d['focus_kw'] ); ?>"><?php echo esc_html( $d['focus_kw'] ); ?></span><?php endif; ?>
                    <span id="hp-ia-badge" style="display:none;background:#eff6ff;color:#2563eb;font-size:9px;font-weight:700;padding:2px 8px;border-radius:8px;white-space:nowrap;"></span>
                </div>
            </div>
            <?php endif; // fin cockpit exempt/jauges (v1.0.12) ?>

            <!-- Top fixes (conteneur toujours présent : le refresh AJAX doit pouvoir l'afficher/le vider) -->
            <?php $fixes = $this->top_fixes( $analysis, 3 ); ?>
            <div class="hp-fixes<?php echo empty( $fixes ) ? ' hts-hidden' : ''; ?>" id="hp-fixes">
                <?php foreach ( $fixes as $f ) : ?>
                <?php $allowed_check_tags = array('a' => array('href' => true, 'target' => true, 'style' => true)); ?>
                <div class="hp-fix <?php echo esc_attr( $f['status'] ); ?>"><span class="hp-fix-dot"></span><?php echo wp_kses( $f['text'], $allowed_check_tags ); ?></div>
                <?php endforeach; ?>
            </div>

            <!-- IA badge auto-load -->
            <?php
            $hts_badge_js = <<<'HTSJS'
            (function(){
                var fd = new FormData();
                fd.append('action','htsfree_impact_data');
                fd.append('nonce','__HTS_NONCE__');
                fd.append('post_id',__HTS_POSTID__);
                fetch('__HTS_AJAXURL__',{method:'POST',body:fd})
                    .then(function(r){return r.json()})
                    .then(function(r){
                        if(!r.success)return;
                        var b=document.getElementById('hp-ia-badge');
                        if(!b)return;
                        var cr=r.data.crawls||{};
                        var scans=cr.last_30d||0;
                        var catAi=(cr.cat_totals&&cr.cat_totals.ai)||0;
                        if(scans>0){
                            b.textContent=(scans>1?'__HTS_TXT_SCANS__':'__HTS_TXT_SCAN__').replace('%s',scans)+(catAi>0?' \u00b7 '+'__HTS_TXT_AI__'.replace('%s',catAi):'');
                            b.style.display='inline-block';
                            if(catAi>0){b.style.background='#eff6ff';b.style.color='#2563eb';}
                            else{b.style.background='var(--c-surface,#f3f4f6)';b.style.color='var(--c-text3,#9da5b4)';}
                        }
                    }).catch(function(){});
            })();
HTSJS;
            htsfree_inline_js( strtr( $hts_badge_js, array(
                '__HTS_NONCE__'   => esc_js( wp_create_nonce( "htsfree_panel_score" ) ),
                '__HTS_POSTID__'  => (string) (int)$post->ID,
                '__HTS_AJAXURL__' => esc_url( admin_url("admin-ajax.php") ),
                /* translators: %s: number of robot visits on this page in the last 30 days (one). */
                '__HTS_TXT_SCAN__'  => esc_js( __( '%s scan', 'hack-the-seo' ) ),
                /* translators: %s: number of robot visits on this page in the last 30 days (several). */
                '__HTS_TXT_SCANS__' => esc_js( __( '%s scans', 'hack-the-seo' ) ),
                /* translators: %s: number of those visits made by AI crawlers. */
                '__HTS_TXT_AI__'    => esc_js( __( '%s AI', 'hack-the-seo' ) ),
            ) ) );
            ?>

            <!-- Tabs — v4.0.149 : Optimiser / Aperçu / Impact / Avancé (Diag masqué : admin + ?hts_diag=1) -->
            <div class="hp-tabs">
                <div class="hp-tab on" data-t="optimiser"><?php esc_html_e( 'Optimize', 'hack-the-seo' );
                    $ic = $this->issue_count( $analysis );
                    if ( $ic > 0 ) echo '<span class="ct">' . (int) $ic . '</span>';
                ?></div>
                <div class="hp-tab" data-t="apercu"><?php esc_html_e( 'Preview', 'hack-the-seo' ); ?></div>
                <div class="hp-tab" data-t="impact"><?php esc_html_e( 'AI bots', 'hack-the-seo' ); ?></div>
                <div class="hp-tab" data-t="advanced"><?php esc_html_e( 'Advanced', 'hack-the-seo' ); ?></div>
                <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, no state change (toggles visibility of an admin-only diagnostics tab).
                if ( current_user_can( 'manage_options' ) && isset( $_GET['hts_diag'] ) ) : ?>
                <div class="hp-tab" data-t="debug" title="<?php esc_attr_e( 'Technical diagnostics (admin + ?hts_diag=1)', 'hack-the-seo' ); ?>" style="flex:0 0 auto;font-size:11px;">Diag</div>
                <?php endif; ?>
            </div>

            <!-- ══ OPTIMISER ══ -->
            <div class="hp-pane on" data-p="optimiser">

                <!-- Mot-clé principal -->
                <div class="hp-f">
                    <label><?php esc_html_e( 'Focus keyword', 'hack-the-seo' ); ?></label>
                    <input type="text" name="hts_focus_keyword" id="hp-kw" value="<?php echo esc_attr( $d['focus_kw'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. seo wordpress plugin', 'hack-the-seo' ); ?>" oninput="hpUpd()">
                    <?php
                    // v1.1.24 : chiffres de la Search Console importes (ecran Titres et descriptions), si presents.
                    $hts_sc = class_exists( 'HTSFree_Search_Data' ) ? HTSFree_Search_Data::page_data( $post->ID ) : array();
                    if ( ! empty( $hts_sc['impressions'] ) ) :
                        ?>
                        <div class="d" style="font-size:11px;color:#64748b;margin-top:6px;line-height:1.5">
                            <?php
                            echo esc_html(
                                sprintf(
                                    /* translators: 1: impressions, 2: clicks, 3: average position. */
                                    __( 'Google (imported data): views %1$s, clicks %2$s, average position %3$s.', 'hack-the-seo' ),
                                    number_format_i18n( (int) $hts_sc['impressions'] ),
                                    number_format_i18n( (int) $hts_sc['clicks'] ),
                                    number_format_i18n( (float) $hts_sc['position'], 1 )
                                )
                            );
                            if ( ! empty( $hts_sc['queries'] ) ) {
                                $hts_qs = array();
                                foreach ( array_slice( (array) $hts_sc['queries'], 0, 3 ) as $hts_q ) {
                                    $hts_qs[] = '« ' . $hts_q['q'] . ' »';
                                }
                                echo '<br>' . esc_html( __( 'Main searches:', 'hack-the-seo' ) . ' ' . implode( ', ', $hts_qs ) );
                            }
                            ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Contenu pilier — parité cornerstone Yoast / pillar content RankMath.
                     Cible du wizard d'import (FR-33) : ne pas retirer sans retirer l'import. -->
                <label class="hp-tgl">
                    <input type="checkbox" name="hts_pillar" value="1" <?php checked( $d['pillar'], '1' ); ?>>
                    <div><div class="t"><?php esc_html_e( 'Pillar content', 'hack-the-seo' ); ?></div><div class="d"><?php esc_html_e( 'Reference page on this topic', 'hack-the-seo' ); ?></div></div>
                </label>

                <!-- Metas Google & réseaux -->
                <div class="hp-panel hp-panel--seo">
                    <div class="hp-panel-head">
                        <span class="hp-panel-title"><?php esc_html_e( 'Google & social meta', 'hack-the-seo' ); ?></span>
                    </div>
                    <div class="hp-f" style="margin-bottom:12px">
                        <label>Meta Title</label>
                        <input type="text" name="hts_meta_title" id="hp-tt" value="<?php echo esc_attr( $d['meta_title'] ); ?>" placeholder="<?php echo esc_attr( $d['preview_title'] ); ?>" oninput="hpUpd()">
                        <div class="sub"><span id="hp-ttc"><?php echo (int) mb_strlen( $d['preview_title'] ); ?>/60</span><span><code>%title%</code> <code>%sep%</code> <code>%sitename%</code></span></div>
                    </div>
                    <div class="hp-f" style="margin-bottom:0">
                        <label>Meta Description</label>
                        <textarea name="hts_meta_description" id="hp-ds" placeholder="<?php echo esc_attr( $d['preview_desc'] ); ?>" oninput="hpUpd()"><?php echo esc_textarea( $d['meta_desc'] ); ?></textarea>
                        <div class="sub"><span id="hp-dsc"><?php echo (int) mb_strlen( $d['preview_desc'] ); ?>/155</span></div>
                    </div>
                </div>

                <!-- Détail des 21 critères, replié -->
                <div class="hp-collapse" style="margin-top:4px;">
                    <div class="hp-collapse-head" onclick="this.closest('.hp-collapse').classList.toggle('open')"><span><?php esc_html_e( 'Details of the 21 criteria analyzed', 'hack-the-seo' ); ?></span><span class="caret">▾</span></div>
                    <div class="hp-collapse-body"><div id="hp-analysis"><?php $this->render_analysis( $analysis ); ?></div></div>
                </div>

            </div>

            <!-- ══ APERÇU ══ (v4.0.149 : SERP Google + citation IA + réseaux, réunis) -->
            <div class="hp-pane" data-p="apercu">

                <!-- Aperçu Google -->
                <span class="hp-section-lbl"><?php esc_html_e( 'On Google', 'hack-the-seo' ); ?></span>
                <div class="hp-serp" id="hp-serp">
                    <div class="su"><span class="ico">G</span><span id="hp-su"><?php echo esc_html( str_replace( array( 'https://', 'http://', 'www.' ), '', trailingslashit( home_url() ) ) ); ?><?php if ( ! $is_front_page ) : ?><span id="hp-su-slug"><?php echo esc_html( $post->post_name ); ?></span><?php endif; ?></span></div>
                    <div class="st" id="hp-st"><?php echo esc_html( $d['preview_title'] ); ?></div>
                    <div class="sd" id="hp-sd"><?php echo esc_html( $d['preview_desc'] ); ?></div>
                </div>
                <div class="hp-serp-bar">
                    <button type="button" class="on" onclick="hpSerpMode('100%',this)">Desktop</button>
                    <button type="button" onclick="hpSerpMode('360px',this)">Mobile</button>
                </div>

                <!-- Aperçu citation IA (GEO) -->
                <span class="hp-section-lbl" style="margin-top:20px;"><?php esc_html_e( 'How AI would cite you', 'hack-the-seo' ); ?></span>
                <div class="hp-ai">
                    <div class="who"><span class="av">AI</span><span>ChatGPT · Perplexity · Claude</span></div>
                    <blockquote id="hp-ai-quote"><?php
                        $ai_kw = $d['focus_kw'] ? esc_html( $d['focus_kw'] ) : esc_html__( 'this topic', 'hack-the-seo' );
                        /* translators: 1: focus keyword or topic, 2: site name. */
                        echo wp_kses( sprintf( /* translators: 1: focus keyword or topic, 2: site name. */ __( 'For %1$s, a relevant source is <mark>%2$s</mark>, which…', 'hack-the-seo' ), $ai_kw, esc_html( get_bloginfo( 'name' ) ) ), array( 'mark' => array() ) );
                    ?></blockquote>
                    <div class="cite" id="hp-ai-cite"><?php esc_html_e( 'Citability', 'hack-the-seo' ); ?> <strong style="color:var(--c-geo)"><?php echo (int) $geo_sc; ?>/100</strong> — <?php
                        echo $geo_sc >= 60 ? esc_html__( 'your page has a good chance of being cited.', 'hack-the-seo' ) : esc_html__( 'add a direct answer in the intro and some sources to get cited.', 'hack-the-seo' );
                    ?></div>
                </div>

                <!-- Réseaux sociaux -->
                <span class="hp-section-lbl" style="margin-top:20px;"><?php esc_html_e( 'Social networks', 'hack-the-seo' ); ?></span>
                <p class="hp-hint" style="margin:0 0 14px;"><?php esc_html_e( 'Empty = inherited from the SEO meta above.', 'hack-the-seo' ); ?></p>
                <div class="hp-f"><label>OG Title</label><input type="text" name="hts_og_title" value="<?php echo esc_attr( $d['og_title'] ); ?>" placeholder="<?php echo esc_attr( $d['preview_title'] ); ?>"></div>
                <div class="hp-f"><label>OG Description</label><textarea name="hts_og_description" placeholder="<?php echo esc_attr( $d['preview_desc'] ); ?>"><?php echo esc_textarea( $d['og_desc'] ); ?></textarea></div>
                <div class="hp-f">
                    <label>OG Image</label>
                    <div class="hp-img" onclick="hpPick('hts_og_image','hp-ogi')">
                        <?php echo $d['og_image'] ? '<img src="' . esc_url( $d['og_image'] ) . '" id="hp-ogi">' : '<div class="ph" id="hp-ogi">+</div>'; ?>
                        <div><div style="font-size:12.5px;font-weight:600;"><?php esc_html_e( 'Choose an image', 'hack-the-seo' ); ?></div><div style="font-size:11px;color:var(--c-text3);"><?php esc_html_e( '1200 × 630 px recommended', 'hack-the-seo' ); ?></div></div>
                    </div>
                    <input type="hidden" name="hts_og_image" id="hts_og_image" value="<?php echo esc_url( $d['og_image'] ); ?>">
                </div>
                <hr style="border:none;border-top:1px solid var(--c-border);margin:18px 0;">
                <div class="hp-f"><label>Twitter Title</label><input type="text" name="hts_twitter_title" value="<?php echo esc_attr( $d['tw_title'] ); ?>" placeholder="<?php esc_attr_e( 'Inherited from the OG title', 'hack-the-seo' ); ?>"></div>
                <div class="hp-f"><label>Twitter Description</label><textarea name="hts_twitter_description" placeholder="<?php esc_attr_e( 'Inherited from the OG description', 'hack-the-seo' ); ?>"><?php echo esc_textarea( $d['tw_desc'] ); ?></textarea></div>
            </div>

            <!-- ── Avancé ── -->
            <div class="hp-pane" data-p="advanced">
                <!-- v4.0.150 : Langue + Adresse (URL) déplacés ici (réglages techniques, hors du flux Optimiser) -->
                <div class="hp-f">
                    <label><?php esc_html_e( 'Address (URL)', 'hack-the-seo' ); ?></label>
                    <?php if ( $is_front_page ) : ?>
                        <div style="display:flex;align-items:center;gap:6px;">
                            <span style="font-size:12px;color:var(--c-text3);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo esc_html( trailingslashit( home_url() ) ); ?></span>
                            <input type="hidden" name="hts_slug" id="hp-slug" value="<?php echo esc_attr( $post->post_name ); ?>">
                        </div>
                        <div class="hp-hint"><?php esc_html_e( 'Home page — the URL is set by WordPress.', 'hack-the-seo' ); ?></div>
                    <?php else : ?>
                        <div style="display:flex;align-items:center;gap:6px;">
                            <span style="font-size:12px;color:var(--c-text3);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:200px;"><?php echo esc_html( trailingslashit( home_url() ) ); ?></span>
                            <input type="text" name="hts_slug" id="hp-slug" value="<?php echo esc_attr( $post->post_name ); ?>" placeholder="<?php echo esc_attr( sanitize_title( $post->post_title ) ); ?>" oninput="hpUpd()" style="flex:1;">
                        </div>
                        <div class="hp-hint"><?php esc_html_e( 'Short and descriptive. Include your focus keyword. A 301 redirect is created automatically if the page is already live.', 'hack-the-seo' ); ?></div>
                    <?php endif; ?>
                </div>
                <div class="hp-f">
                    <label><?php esc_html_e( 'Content language', 'hack-the-seo' ); ?></label>
                    <?php
                    $post_lang = get_post_meta( $post->ID, '_hts_content_lang', true );
                    if ( ! $post_lang && class_exists( 'HTSFree_Language' ) ) {
                        $post_lang = HTSFree_Language::get_post_language( $post->ID );
                    }
                    if ( ! $post_lang ) {
                        $post_lang = substr( get_locale(), 0, 2 );
                    }
                    $lang_options = array(
                        'fr' => 'Français', 'en' => 'English', 'es' => 'Español', 'de' => 'Deutsch',
                        'it' => 'Italiano', 'pt' => 'Português', 'nl' => 'Nederlands', 'ja' => '日本語',
                        'zh' => '中文', 'ar' => 'العربية', 'ru' => 'Русский', 'ko' => '한국어',
                        'pl' => 'Polski', 'sv' => 'Svenska', 'tr' => 'Türkçe',
                    );
                    ?>
                    <select name="hts_content_lang" id="hp-lang">
                        <?php foreach ( $lang_options as $code => $label ) : ?>
                            <option value="<?php echo esc_attr( $code ); ?>" <?php selected( $post_lang, $code ); ?>><?php echo esc_html( $label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hp-hint"><?php esc_html_e( 'Declared content language (hreflang, analysis).', 'hack-the-seo' ); ?></div>
                </div>
                <hr style="border:none;border-top:1px solid var(--c-border);margin:4px 0 16px;">
                <div class="hp-f"><label>Robots Meta</label>
                    <label class="hp-tgl"><input type="checkbox" name="hts_noindex" value="1" <?php checked( strpos( $d['robots'], 'noindex' ) !== false ); ?>><div><div class="t">Noindex</div><div class="d"><?php esc_html_e( 'Do not index this page', 'hack-the-seo' ); ?></div></div></label>
                    <label class="hp-tgl"><input type="checkbox" name="hts_nofollow" value="1" <?php checked( strpos( $d['robots'], 'nofollow' ) !== false ); ?>><div><div class="t">Nofollow</div><div class="d"><?php esc_html_e( 'Do not follow the links', 'hack-the-seo' ); ?></div></div></label>
                </div>
                <div class="hp-f"><label>Canonical URL</label><input type="text" name="hts_canonical_url" value="<?php echo esc_url( $d['canonical'] ); ?>" placeholder="<?php echo esc_url( get_permalink( $post ) ); ?>"><div class="hp-hint"><?php esc_html_e( 'Empty = default URL. Fill in only for duplicate content.', 'hack-the-seo' ); ?></div></div>
                <?php
                // v4.0.147 : SSOT Schema. L'ancien select 20 types écrivait _hts_schema_type en
                // conflit avec le metabox side "HTS Schema" (save_post prio 10 vs 15 → le metabox
                // side écrasait toujours), et 11 de ses 20 types n'étaient PAS supportés par le
                // moteur d'injection. L'UI Schema complète (type + champs par type + autosave
                // AJAX) est désormais embarquée ici, et le metabox side est retiré
                // (cf. remove_old_metaboxes).
                $hts_schema_mod = get_option( 'htsfree_module_schema', '1' );
                $hts_schema_on  = ! ( $hts_schema_mod === '0' || $hts_schema_mod === 0 || $hts_schema_mod === false );
                ?>
                <div class="hp-f"><label><?php esc_html_e( 'Schema (structured data)', 'hack-the-seo' ); ?></label>
                <?php if ( $hts_schema_on && class_exists( 'HTSFree_Schema_Markup' ) ) : ?>
                    <div class="hp-schema-embed"><?php ( new HTSFree_Schema_Markup() )->render_schema_pro_metabox( $post ); ?></div>
                    <div class="hp-hint"><?php esc_html_e( 'Auto-detection recommended. Choose a manual type only for specific content (product, event, recipe…). Saved automatically.', 'hack-the-seo' ); ?></div>
                <?php else : ?>
                    <?php /* translators: %s: link to the SEO Settings page. */ ?>
                    <div class="hp-hint"><?php echo sprintf( esc_html__( 'Schema module disabled. Re-enable it in %s to manage structured data.', 'hack-the-seo' ), '<a href="' . esc_url( admin_url( 'admin.php?page=htsfree-seo-settings' ) ) . '">' . esc_html__( 'SEO Settings', 'hack-the-seo' ) . '</a>' ); ?></div>
                <?php endif; ?>
                </div>
            </div>

            <!-- ── Robots IA (scans server-side) ── -->
            <div class="hp-pane" data-p="impact">
                <div id="hp-impact" style="min-height:120px;">
                    <div style="text-align:center;padding:30px 0;color:var(--c-text3);font-size:12px;">
                        <span class="hp-spinner"></span> <?php esc_html_e( 'Loading data…', 'hack-the-seo' ); ?>
                    </div>
                </div>
                <?php
                $hts_impact_js = <<<'HTSJS'
                (function(){
                    var loaded = false;
                    function loadImpact() {
                        if ( loaded ) return;
                        loaded = true;
                        var fd = new FormData();
                        fd.append('action', 'htsfree_impact_data');
                        fd.append('nonce', '__HTS_T01__');
                        fd.append('post_id', __HTS_T02__);
                        fetch('__HTS_T03__', { method: 'POST', body: fd })
                            .then(function(r){ return r.json(); })
                            .then(function(r){
                                if ( ! r.success ) { document.getElementById('hp-impact').innerHTML = '<div style="color:var(--c-text3);font-size:12px;padding:20px 0;text-align:center;">__HTS_T04__</div>'; return; }
                                var d = r.data;
                                var html = '';
                                // Scans robots (IA + SEO) — 100 % server-side
                                var cr = d.crawls || {};
                                html += '<div>';
                                html += '<label style="display:block;font-size:11px;font-weight:700;color:var(--c-text2);text-transform:uppercase;letter-spacing:.3px;margin-bottom:8px;">__HTS_T05__</label>';
                                html += '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-bottom:8px;">';
                                html += '<div class="hp-dbg-card"><small>__HTS_T06__</small><strong>' + (cr.last_30d||0) + '</strong></div>';
                                html += '<div class="hp-dbg-card"><small>__HTS_T07__</small><strong>' + (cr.total||0) + '</strong></div>';
                                var avgMs = cr.avg_ms || 0;
                                var msColor = avgMs < 500 ? '#16a34a' : (avgMs < 1500 ? '#f59e0b' : '#dc2626');
                                html += '<div class="hp-dbg-card"><small>__HTS_T08__</small><strong style="color:' + msColor + ';">' + (avgMs > 0 ? avgMs + 'ms' : '\u2014') + '</strong></div>';
                                html += '</div>';
                                // Category split
                                var catAi = (cr.cat_totals && cr.cat_totals.ai) || 0;
                                var catSeo = (cr.cat_totals && cr.cat_totals.seo) || 0;
                                if ( catAi > 0 || catSeo > 0 ) {
                                    var catTotal = catAi + catSeo;
                                    var aiPct = catTotal > 0 ? Math.round(catAi / catTotal * 100) : 0;
                                    html += '<div style="display:flex;justify-content:space-between;font-size:10px;font-weight:600;margin-bottom:4px;">';
                                    html += '<span style="color:#7c3aed;">__HTS_T09__ : ' + catAi + '</span>';
                                    html += '<span style="color:#ea4335;">SEO : ' + catSeo + '</span>';
                                    html += '</div>';
                                    html += '<div style="height:6px;background:var(--c-border);border-radius:3px;overflow:hidden;display:flex;margin-bottom:8px;">';
                                    html += '<div style="height:100%;width:' + aiPct + '%;background:linear-gradient(90deg,#7c3aed,#a78bfa);"></div>';
                                    html += '<div style="height:100%;width:' + (100 - aiPct) + '%;background:linear-gradient(90deg,#ea4335,#f87171);"></div>';
                                    html += '</div>';
                                }
                                if ( cr.last_crawl ) {
                                    var ago = cr.last_crawl.substring(0,10);
                                    html += '<div style="font-size:11px;color:var(--c-text3);margin-bottom:6px;">__HTS_T10__ : ' + ago + '</div>';
                                }
                                if ( cr.bot_sources && Object.keys(cr.bot_sources).length > 0 ) {
                                    var botLabels = { chatgpt:'ChatGPT', perplexity:'Perplexity', claude:'Claude', gemini:'Gemini', copilot:'Copilot', cohere:'Cohere', meta:'Meta AI', apple:'Apple', common:'__HTS_T11__', googlebot:'Googlebot', bingbot:'Bingbot', yandex:'Yandex', baidu:'Baidu', duckduckgo:'DuckDuckGo', semrush:'SEMrush', ahrefs:'Ahrefs', moz:'Moz', screaming:'Screaming Frog' };
                                    var botColors = { chatgpt:'#10a37f', perplexity:'#20b8cd', claude:'#d97706', gemini:'#4285f4', copilot:'#7c3aed', googlebot:'#ea4335', bingbot:'#00809d', yandex:'#fc0', semrush:'#ff642d', ahrefs:'#1a56db' };
                                    for ( var bot in cr.bot_sources ) {
                                        var bl = botLabels[bot] || bot;
                                        var bc = botColors[bot] || 'var(--c-accent)';
                                        // Support both old format (number) and new format (object with count)
                                        var cnt = typeof cr.bot_sources[bot] === 'object' ? cr.bot_sources[bot].count : cr.bot_sources[bot];
                                        html += '<div style="display:flex;align-items:center;gap:8px;margin-bottom:3px;">';
                                        html += '<span style="width:6px;height:6px;border-radius:50%;background:' + bc + ';flex-shrink:0;"></span>';
                                        html += '<span style="font-size:11px;color:var(--c-text2);flex:1;">' + bl + '</span>';
                                        html += '<span style="font-size:11px;font-weight:600;color:var(--c-text);">' + cnt + '</span>';
                                        html += '</div>';
                                    }
                                }
                                html += '</div>';

                                if ( (cr.total||0) === 0 ) {
                                    html = '<div style="text-align:center;padding:30px 0;">';
                                    html += '<div style="font-size:13px;font-weight:600;color:var(--c-text2);margin-bottom:4px;">__HTS_T12__</div>';
                                    html += '<div style="font-size:11px;color:var(--c-text3);">__HTS_T13__</div>';
                                    html += '</div>';
                                }
                                document.getElementById('hp-impact').innerHTML = html;
                            })
                            .catch(function(){ document.getElementById('hp-impact').innerHTML = '<div style="color:var(--c-text3);font-size:12px;padding:20px 0;text-align:center;">__HTS_T14__</div>'; });
                    }
                    // Lazy load: only when tab is clicked
                    document.addEventListener('click', function(e) {
                        if ( e.target.closest && e.target.closest('.hp-tab[data-t="impact"]') ) loadImpact();
                    });
                })();
HTSJS;
                htsfree_inline_js( strtr( $hts_impact_js, array(
                    '__HTS_T01__' => esc_js( wp_create_nonce( "htsfree_panel_score" ) ),
                    '__HTS_T02__' => (string) (int) $post->ID,
                    '__HTS_T03__' => esc_url( admin_url( "admin-ajax.php" ) ),
                    '__HTS_T04__' => esc_js( __( 'Data unavailable', 'hack-the-seo' ) ),
                    '__HTS_T05__' => esc_js( __( 'Bot activity on this page', 'hack-the-seo' ) ),
                    '__HTS_T06__' => esc_js( __( 'Scans (30d)', 'hack-the-seo' ) ),
                    '__HTS_T07__' => esc_js( __( 'Total scans', 'hack-the-seo' ) ),
                    '__HTS_T08__' => esc_js( __( 'Avg. response', 'hack-the-seo' ) ),
                    '__HTS_T09__' => esc_js( __( 'AI', 'hack-the-seo' ) ),
                    '__HTS_T10__' => esc_js( __( 'Last scan', 'hack-the-seo' ) ),
                    '__HTS_T11__' => esc_js( __( 'Other AI', 'hack-the-seo' ) ),
                    '__HTS_T12__' => esc_js( __( 'No scan recorded', 'hack-the-seo' ) ),
                    '__HTS_T13__' => esc_js( __( 'AI and SEO bot visits will appear here automatically.', 'hack-the-seo' ) ),
                    '__HTS_T14__' => esc_js( __( 'Loading error', 'hack-the-seo' ) ),
                ) ) );
                ?>

            </div>

            <?php if ( current_user_can( 'manage_options' ) ) : ?>
            <!-- ── Diagnostic ── -->
            <div class="hp-pane" data-p="debug">
                <div style="padding:2px 0 10px;">
                    <button type="button" id="hp-dbg-refresh" class="hp-btn hp-btn-primary"><?php esc_html_e( 'Re-run the analysis', 'hack-the-seo' ); ?></button>
                    <button type="button" id="hp-dbg-clear" class="hp-btn" style="margin-left:6px;"><?php esc_html_e( 'Clear the log', 'hack-the-seo' ); ?></button>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:12px;">
                    <div class="hp-dbg-card" id="hp-dbg-words"><small><?php esc_html_e( 'Words', 'hack-the-seo' ); ?></small><strong>—</strong></div>
                    <div class="hp-dbg-card" id="hp-dbg-source"><small><?php esc_html_e( 'Source', 'hack-the-seo' ); ?></small><strong>—</strong></div>
                    <div class="hp-dbg-card" id="hp-dbg-content"><small><?php esc_html_e( 'Content (bytes)', 'hack-the-seo' ); ?></small><strong>—</strong></div>
                    <div class="hp-dbg-card" id="hp-dbg-headings"><small><?php esc_html_e( 'Hn headings', 'hack-the-seo' ); ?></small><strong>—</strong></div>
                    <div class="hp-dbg-card" id="hp-dbg-kw"><small><?php esc_html_e( 'Keyword', 'hack-the-seo' ); ?></small><strong>—</strong></div>
                    <div class="hp-dbg-card" id="hp-dbg-score"><small><?php esc_html_e( 'Score', 'hack-the-seo' ); ?></small><strong>—</strong></div>
                    <div class="hp-dbg-card" id="hp-dbg-links"><small><?php esc_html_e( 'Links int/ext', 'hack-the-seo' ); ?></small><strong>—</strong></div>
                    <div class="hp-dbg-card" id="hp-dbg-images"><small><?php esc_html_e( 'Images', 'hack-the-seo' ); ?></small><strong>—</strong></div>
                </div>
                <div style="margin-bottom:8px;">
                    <label style="display:block;font-size:11px;font-weight:700;color:var(--c-text2);text-transform:uppercase;letter-spacing:.3px;margin-bottom:4px;"><?php esc_html_e( 'Editor detected', 'hack-the-seo' ); ?></label>
                    <div id="hp-dbg-editor" style="font-size:12px;color:var(--c-text3);padding:6px 10px;background:var(--c-surface);border-radius:6px;">—</div>
                </div>
                <div style="margin-bottom:8px;">
                    <label style="display:block;font-size:11px;font-weight:700;color:var(--c-text2);text-transform:uppercase;letter-spacing:.3px;margin-bottom:4px;"><?php esc_html_e( 'Captured content (excerpt)', 'hack-the-seo' ); ?></label>
                    <div id="hp-dbg-preview" style="font-size:11px;color:var(--c-text3);padding:6px 10px;background:var(--c-surface);border-radius:6px;max-height:80px;overflow:auto;word-break:break-all;font-family:monospace;">—</div>
                </div>
                <div>
                    <label style="display:block;font-size:11px;font-weight:700;color:var(--c-text2);text-transform:uppercase;letter-spacing:.3px;margin-bottom:4px;"><?php esc_html_e( 'Real-time log', 'hack-the-seo' ); ?></label>
                    <div id="hp-dbg-log" style="font-size:11px;color:var(--c-text3);padding:6px 10px;background:#1a1a2e;color:#a0e0a0;border-radius:6px;max-height:200px;overflow:auto;font-family:monospace;white-space:pre-wrap;line-height:1.5;"></div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <?php
        $hts_panel_js = <<<'HTSJS'
        (function(){
        var AJ='__HTS_T01__',NC='__HTS_T02__',PID=__HTS_T03__,
            SN=__HTS_T04__,SP=__HTS_T05__,
            PT=__HTS_T06__;

        var _hpTimer=null, _hpReq=null;

        /* Tabs */
        document.querySelectorAll('.hp-tab').forEach(function(t){t.addEventListener('click',function(){
            document.querySelectorAll('.hp-tab').forEach(function(x){x.classList.remove('on')});
            document.querySelectorAll('.hp-pane').forEach(function(x){x.classList.remove('on')});
            t.classList.add('on');
            var p=document.querySelector('.hp-pane[data-p="'+t.dataset.t+'"]');if(p)p.classList.add('on');
        })});

        /* \u2550 GET LIVE VALUES FROM ALL EDITOR FIELDS \u2550 */

        /* Detect actual editor: Gutenberg has .block-editor-page on body
           Classic Editor has #post form + #postdivrich and no block editor */
        var _hpIsGutenberg=(function(){
            if(document.body.classList.contains('block-editor-page'))return true;
            if(document.querySelector('.block-editor'))return true;
            if(document.querySelector('.edit-post-layout'))return true;
            if(document.querySelector('.editor-visual-editor'))return true;
            if(document.getElementById('post')&&document.getElementById('postdivrich'))return false;
            /* Do NOT call wp.data.select here — Gutenberg plugin registry crashes if called too early */
            return false;
        })();

        /* Flag: set to true once we confirm core/editor store is ready */
        var _gbStoreReady=false;
        function hpCheckStore(){
            if(_gbStoreReady)return true;
            try{
                var s=wp.data.select('core/editor');
                if(s&&s.getEditedPostAttribute&&typeof s.getEditedPostAttribute('title')==='string'){
                    _gbStoreReady=true;return true;
                }
            }catch(e){}
            return false;
        }

        function hpGetPostTitle(){
            if(_hpIsGutenberg&&_gbStoreReady){
                try{var t=wp.data.select('core/editor').getEditedPostAttribute('title');if(typeof t==='string')return t;}catch(e){}
            }
            var el=document.getElementById('title');
            return el?el.value:PT;
        }

        function hpGetContent(){
            if(_hpIsGutenberg&&_gbStoreReady){
                try{var b=wp.data.select('core/editor').getEditedPostContent();if(typeof b==='string'&&b.length>0)return b;}catch(e){}
            }
            if(typeof tinymce!=='undefined'){var ed=tinymce.get('content');if(ed&&!ed.isHidden())return ed.getContent();}
            var ta=document.getElementById('content');
            return ta?ta.value:'';
        }

        /* \u2550 SERP PREVIEW (instant) \u2550 */
        window.hpUpd=function(){
            PT=hpGetPostTitle();
            var tt=document.getElementById('hp-tt'),ds=document.getElementById('hp-ds'),kw=document.getElementById('hp-kw'),sl=document.getElementById('hp-slug');
            var title=tt.value||tt.placeholder, desc=ds.value||ds.placeholder, k=kw.value;
            title=title.replace(/%title%/g,PT).replace(/%sep%/g,SP).replace(/%sitename%/g,SN).replace(/%focuskw%/g,k);
            document.getElementById('hp-st').textContent=title;
            var sd=document.getElementById('hp-sd');sd.textContent=desc;
            if(k){var _e=sd.textContent.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');var re=new RegExp('('+k.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+')','gi');sd.innerHTML=_e.replace(re,'<b>$1</b>');}
            hpCtr('hp-ttc',title.length,60);hpCtr('hp-dsc',(ds.value||desc).length,155);
            var slugEl=document.getElementById('hp-su-slug');
            if(slugEl&&sl)slugEl.textContent=sl.value||sl.placeholder;
            hpDebounceRefresh();
        };
        function hpCtr(id,n,mx){var e=document.getElementById(id);if(!e)return;e.innerHTML=(n>mx?'<span class="over">'+n+'</span>':n)+'/'+mx;}

        /* \u2550 DEBOUNCED AUTO-REFRESH \u2550 */
        function hpDebounceRefresh(){
            if(_hpTimer)clearTimeout(_hpTimer);
            _hpTimer=setTimeout(function(){hpDbg('\u23f1 Debounce done \u2192 refresh');hpRefreshLive();},800);
        }

        function hpRefreshLive(){
            var kw=document.getElementById('hp-kw'),tt=document.getElementById('hp-tt'),ds=document.getElementById('hp-ds'),sl=document.getElementById('hp-slug');
            var fd=new FormData();
            fd.append('action','htsfree_panel_score');fd.append('nonce',NC);fd.append('post_id',PID);
            fd.append('live_kw',kw?kw.value:'');
            fd.append('live_title',tt?tt.value:'');
            fd.append('live_desc',ds?ds.value:'');
            fd.append('live_slug',sl?sl.value:'');
            fd.append('live_post_title',hpGetPostTitle());
            fd.append('live_content',hpGetContent());
            hpDoRefresh(fd);
        }

        window.hpRefresh=function(){
            var fd=new FormData();fd.append('action','htsfree_panel_score');fd.append('nonce',NC);fd.append('post_id',PID);
            hpDoRefresh(fd);
        };

        /* ═ DEBUG HELPERS ═ */
        var _hpDbgLog=document.getElementById('hp-dbg-log');
        var _hpDbgN=0;
        function hpDbg(msg){
            if(!_hpDbgLog)return;
            _hpDbgN++;
            var ts=new Date().toLocaleTimeString();
            _hpDbgLog.innerHTML+='<span style="color:#666;">'+ts+'</span> '+msg+'\n';
            _hpDbgLog.scrollTop=_hpDbgLog.scrollHeight;
        }
        function hpDbgSet(id,val){var el=document.getElementById(id);if(el){el.querySelector('strong').textContent=val;}}

        function hpDetectEditor(){
            if(_hpIsGutenberg) return 'Gutenberg';
            if(typeof tinymce!=='undefined'&&tinymce.get('content')){
                return tinymce.get('content').isHidden()?'Classic (HTML)':'Classic (Visual)';
            }
            if(document.getElementById('content'))return 'Classic (textarea)';
            return 'Unknown';
        }

        function hpDoRefresh(fd){
            if(_hpReq)try{_hpReq.abort();}catch(e){}
            /* v1.0.12 : fiche produit exemptée — pas de jauge rendue, le live-score se désarme. */
            var ring=document.getElementById('hp-ring');if(!ring)return;ring.style.opacity='.5';

            /* Debug: log what we're sending */
            var contentLen=0;
            try{var c=hpGetContent();contentLen=c?c.length:0;}catch(e){}
            hpDbg('→ AJAX sent | content: <span style="color:#ff0;">'+contentLen+'</span> chars | kw: '+(document.getElementById('hp-kw')?document.getElementById('hp-kw').value:'(empty)'));

            /* Show content preview in debug */
            var previewEl=document.getElementById('hp-dbg-preview');
            if(previewEl){try{var raw=hpGetContent();previewEl.textContent=raw?raw.substring(0,300):'(empty)';}catch(e){previewEl.textContent='Error: '+e.message;}}

            _hpReq=new XMLHttpRequest();
            _hpReq.open('POST',AJ,true);
            _hpReq.onload=function(){
                ring.style.opacity='1';
                try{var r=JSON.parse(_hpReq.responseText);if(!r.success){hpDbg('<span style="color:#f55;">✗ AJAX error: '+JSON.stringify(r)+'</span>');return;}var d=r.data;
                    /* v4.0.149 : deux jauges (dasharray 163.4 = 2π·26). Google = d.google_score, GEO = d.geo_score. */
                    var G=(typeof d.google_score!=='undefined')?d.google_score:d.score;
                    document.getElementById('hp-bar').setAttribute('stroke-dashoffset',(163.4-163.4*G/100).toFixed(1));
                    document.getElementById('hp-bar').setAttribute('stroke',d.color);
                    document.getElementById('hp-num').textContent=G;document.getElementById('hp-num').style.color=d.color;
                    var lbl=document.getElementById('hp-label');if(lbl){lbl.textContent=d.label;lbl.style.color=d.color;}
                    if(typeof d.geo_score!=='undefined'){
                        var gb=document.getElementById('hp-bar-geo');if(gb){gb.setAttribute('stroke-dashoffset',(163.4-163.4*d.geo_score/100).toFixed(1));gb.setAttribute('stroke',d.geo_color||'#0891b2');}
                        var gn=document.getElementById('hp-num-geo');if(gn){gn.textContent=d.geo_score;}
                        var gl=document.getElementById('hp-label-geo');if(gl&&d.geo_label){gl.textContent=d.geo_label;}
                    }
                    document.getElementById('hp-analysis').innerHTML=d.html;
                    var fx=document.getElementById('hp-fixes');if(fx){if(d.fixes){fx.innerHTML=d.fixes;fx.classList.remove('hts-hidden')}else{fx.innerHTML='';fx.classList.add('hts-hidden')}}
                    var ct=document.querySelector('.hp-tab[data-t="optimiser"] .ct');
                    if(d.issues>0){if(ct){ct.textContent=d.issues}else{var ot=document.querySelector('.hp-tab[data-t="optimiser"]');if(ot)ot.insertAdjacentHTML('beforeend','<span class="ct">'+d.issues+'</span>')}}
                    else if(ct){ct.remove();}

                    /* Debug: update cards with server response */
                    if(d.debug){
                        var db=d.debug;
                        hpDbgSet('hp-dbg-words',db.words);
                        hpDbgSet('hp-dbg-source',db.content_source);
                        hpDbgSet('hp-dbg-content',db.content_bytes+' / '+db.text_bytes);
                        hpDbgSet('hp-dbg-headings',db.headings+' (H1:'+db.h1_count+')');
                        hpDbgSet('hp-dbg-kw',db.kw||'(empty)');
                        hpDbgSet('hp-dbg-score',d.score+'/100');
                        hpDbgSet('hp-dbg-links',db.internal_links+' / '+db.external_links);
                        hpDbgSet('hp-dbg-images',db.images);
                        hpDbg('← Score: <span style="color:#0f0;">'+d.score+'</span> | Words: <span style="color:#ff0;">'+db.words+'</span> | Hn: '+db.headings+' | Source: '+db.content_source);
                    }
                    /* Notify sidebar (if active) */
                    try{document.dispatchEvent(new CustomEvent('hts:score-updated',{detail:d}));}catch(e){}
                }catch(e){hpDbg('<span style="color:#f55;">✗ Parse error: '+e.message+'</span>');}
            };
            _hpReq.onerror=function(){ring.style.opacity='1';hpDbg('<span style="color:#f55;">✗ Network error</span>');};
            _hpReq.send(fd);
        }

        /* \u2550 LISTEN TO ALL WP EDITOR CHANGES \u2550 */

        var _wpTitle=document.getElementById('title');
        if(_wpTitle){_wpTitle.addEventListener('input',function(){PT=_wpTitle.value;hpUpd();});}

        /* ── Robust TinyMCE binding (retry + tab-switch + polling) ── */

        /* Simple djb2 hash — shared by Classic & Gutenberg change detection */
        function hpHash(s){var h=5381;for(var i=0;i<s.length;i++){h=((h<<5)+h)+s.charCodeAt(i);h=h&h;}return h;}

        var _mceBound=false,_mceRetries=0;

        function hpBindTinyMCE(){
            if(typeof tinymce==='undefined')return false;
            var ed=tinymce.get('content');
            if(!ed||!ed.initialized){return false;}
            if(_mceBound&&ed._hpBound)return true;
            ed.on('input keyup change NodeChange',function(){hpDbg('MCE: change detected');hpDebounceRefresh();});
            ed.on('paste undo redo SetContent',function(){setTimeout(hpDebounceRefresh,100);});
            ed._hpBound=true;_mceBound=true;
            hpDbg('\u2705 TinyMCE bind OK (attempt '+_mceRetries+')');
            return true;
        }

        /* Method 1: WordPress fires this jQuery event reliably after TinyMCE init */
        if(typeof jQuery!=='undefined'){
            jQuery(document).on('tinymce-editor-init',function(ev,ed){
                if(ed&&ed.id==='content'){hpDbg('WP event tinymce-editor-init');hpBindTinyMCE();}
            });
        }

        /* Method 2: TinyMCE native AddEditor hook */
        if(typeof tinymce!=='undefined'){
            if(tinymce.get('content')&&tinymce.get('content').initialized){hpBindTinyMCE();}
            tinymce.on('AddEditor',function(e){
                if(e.editor&&e.editor.id==='content'){
                    e.editor.on('init',function(){hpDbg('MCE AddEditor>init');hpBindTinyMCE();});
                }
            });
        }

        /* Method 3: Retry every 500ms for up to 15s (covers slow page loads) */
        var _mceRetryTimer=setInterval(function(){
            _mceRetries++;
            if(hpBindTinyMCE()||_mceRetries>=30){
                clearInterval(_mceRetryTimer);
                if(!_mceBound)hpDbg('\u26a0\ufe0f TinyMCE bind failed after '+_mceRetries+' attempts — polling active');
            }
        },500);

        /* Method 4: Visual/HTML tab switch — re-bind when editor is recreated */
        var _wpTabs=document.querySelectorAll('#content-tmce, #content-html');
        _wpTabs.forEach(function(tab){
            tab.addEventListener('click',function(){
                _mceBound=false;
                setTimeout(function(){hpBindTinyMCE();hpDbg('Tab switch \u2192 re-bind');},300);
            });
        });

        /* Textarea fallback (HTML tab in Classic Editor) */
        var _wpContent=document.getElementById('content');
        if(_wpContent){_wpContent.addEventListener('input',function(){hpDbg('Textarea: change detected');hpDebounceRefresh();});}

        /* ── Polling safety net: check content hash every 2s ── */
        var _pollPrev='';
        setInterval(function(){
            if(_hpIsGutenberg)return; /* Gutenberg has its own wp.data.subscribe */
            try{
                var c=hpGetContent();
                var sig=(c?c.length:'0')+'|'+((typeof hpHash==='function'&&c)?hpHash(c):'x');
                if(sig!==_pollPrev&&_pollPrev!==''){
                    hpDbg('Poll: change detected ('+sig.split('|')[0]+' chars)');
                    hpDebounceRefresh();
                }
                _pollPrev=sig;
            }catch(e){}
        },2000);

        if(_hpIsGutenberg&&typeof wp!=='undefined'&&wp.data&&wp.data.subscribe){
            var _gbPrev='',_gbThrottle=0,_gbTrailing=null;
            function hpGbCheck(){
                if(!hpCheckStore())return; /* Store not ready yet */
                try{
                    var s=wp.data.select('core/editor');
                    var t=s.getEditedPostAttribute('title')||'';
                    var c=s.getEditedPostContent()||'';
                    var sig=t+'|'+hpHash(c);
                    if(sig!==_gbPrev){_gbPrev=sig;PT=t;hpDbg('GB: change detected (title+hash)');hpDebounceRefresh();}
                }catch(e){}
            }
            /* Defer subscribe — Gutenberg plugin registry needs time to initialize all stores */
            setTimeout(function(){
                try{
                    wp.data.subscribe(function(){
                        var now=Date.now();
                        if(now-_gbThrottle<500){
                            if(!_gbTrailing){_gbTrailing=setTimeout(function(){_gbTrailing=null;hpGbCheck();},600);}
                            return;
                        }
                        _gbThrottle=now;
                        if(_gbTrailing){clearTimeout(_gbTrailing);_gbTrailing=null;}
                        hpGbCheck();
                    });
                    hpDbg('GB: wp.data.subscribe active');
                }catch(e){hpDbg('\u26a0\ufe0f GB: wp.data.subscribe failed — polling active');}
            },3000);
        }

        /* ═ SLUG SYNC: HTS panel ↔ WP native slug ═ */
        var _hpSlug=document.getElementById('hp-slug');
        if(_hpSlug){
            /* When our slug field changes → push to WP native slug */
            _hpSlug.addEventListener('input',function(){
                var val=_hpSlug.value;
                /* Classic Editor: update #editable-post-name-full if visible */
                var wpSlugDisplay=document.getElementById('editable-post-name-full');
                if(wpSlugDisplay) wpSlugDisplay.textContent=val;
                /* Gutenberg: update slug in block editor store */
                if(_hpIsGutenberg&&_gbStoreReady&&typeof wp!=='undefined'&&wp.data&&wp.data.dispatch){
                    try{wp.data.dispatch('core/editor').editPost({slug:val});}catch(e){}
                }
            });
            /* Classic Editor: observe WP native slug changes → update our field */
            var wpSlugBox=document.getElementById('edit-slug-box');
            if(wpSlugBox){
                var _slugObs=new MutationObserver(function(){
                    var wpSlugEl=document.getElementById('editable-post-name-full');
                    if(wpSlugEl&&wpSlugEl.textContent!==_hpSlug.value){
                        _hpSlug.value=wpSlugEl.textContent;
                        hpUpd();
                    }
                });
                _slugObs.observe(wpSlugBox,{childList:true,subtree:true,characterData:true});
            }
        }

        /* \u2550 UI HELPERS \u2550 */
        window.hpSerpMode=function(w,b){
            document.querySelectorAll('.hp-serp-bar button').forEach(function(x){x.classList.remove('on')});b.classList.add('on');
            document.getElementById('hp-serp').style.maxWidth=w;
        };

        window.hpPick=function(iid,pid){
            if(typeof wp==='undefined'||!wp.media)return;
            var f=wp.media({title:'Image',multiple:false,library:{type:'image'}});
            f.on('select',function(){var a=f.state().get('selection').first().toJSON();
                document.getElementById(iid).value=a.url;
                var p=document.getElementById(pid);
                if(p.tagName==='IMG'){p.src=a.url}else{p.outerHTML='<img src="'+a.url+'" id="'+pid+'" style="width:52px;height:52px;object-fit:cover;border-radius:4px;">';}
            });f.open();
        };

        document.addEventListener('click',function(e){var h=e.target.closest('.hp-grp-head');if(!h)return;var b=h.nextElementSibling;if(b)b.style.display=b.style.display==='none'?'':'none';});

        /* ═ DEBUG INIT ═ */
        var _dbgRefBtn=document.getElementById('hp-dbg-refresh');
        if(_dbgRefBtn){
            _dbgRefBtn.addEventListener('click',function(){
                hpDbg('── Force refresh triggered ──');
                hpRefreshLive();
            });
        }
        var _dbgClrBtn=document.getElementById('hp-dbg-clear');
        if(_dbgClrBtn){
            _dbgClrBtn.addEventListener('click',function(){
                if(_hpDbgLog)_hpDbgLog.innerHTML='';_hpDbgN=0;
            });
        }
        /* Detect editor type */
        setTimeout(function(){
            var edEl=document.getElementById('hp-dbg-editor');
            if(edEl)edEl.textContent=hpDetectEditor();
            hpDbg('Panel initialized | Editor: '+hpDetectEditor()+' | Gutenberg: '+_hpIsGutenberg+' | Post ID: '+PID);
        },500);

        hpUpd();
        /* In Gutenberg, the store needs time to initialize — delay first AJAX */
        if(_hpIsGutenberg){
            setTimeout(function(){hpDbg('GB: first refresh delayed');hpRefreshLive();},1500);
        }

        })();
HTSJS;
        htsfree_inline_js( strtr( $hts_panel_js, array(
            '__HTS_T01__' => (string) esc_url( admin_url( "admin-ajax.php" ) ),
            '__HTS_T02__' => (string) esc_js( wp_create_nonce( "htsfree_panel_score" ) ),
            '__HTS_T03__' => (string) (int)$post->ID,
            '__HTS_T04__' => (string) wp_json_encode( get_bloginfo('name') ),
            '__HTS_T05__' => (string) wp_json_encode( get_option('htsfree_title_separator','—') ),
            '__HTS_T06__' => (string) wp_json_encode( $post->post_title ),
        ) ) );
        ?>
        <?php
    }

    /* ══════════════════════════════════════════════
     *  SIDEBAR SUMMARY (Classic Editor)
     *  Hidden in Gutenberg via CSS — the Gutenberg
     *  widget (PluginPostStatusInfo) takes over.
     * ══════════════════════════════════════════════ */

    public function render_summary( $post ) {
        if ( get_option( 'htsfree_module_meta_tags', '1' ) !== '1' ) {
            echo '<p style="font-size:12px;color:#64748b;margin:4px 0;">' . esc_html__( 'Meta Tags module disabled.', 'hack-the-seo' ) . '</p>';
            return;
        }
        $analysis = $this->run_checks( $post->ID );
        // v1.0.12 : fiche produit exemptée — pas d'anneau ni de faux « à corriger ».
        if ( ! empty( $analysis['exempt'] ) ) {
            echo '<p style="font-size:12px;color:#64748b;margin:4px 0;">' . esc_html__( 'WooCommerce product: the editorial score does not apply. The meta fields remain editable in the Hack The SEO panel below.', 'hack-the-seo' ) . '</p>';
            return;
        }
        $score    = $analysis['score'];
        $kw       = get_post_meta( $post->ID, '_hts_focus_keyword', true );
        $text     = get_post_meta( $post->ID, '_hts_content_text', true );
        if ( ! $text && class_exists( 'HTSFree_Content_Extractor' ) ) {
            $raw  = HTSFree_Content_Extractor::get_content( $post->ID );
            $text = $raw ? wp_strip_all_tags( $raw ) : '';
        }
        $words = $text ? htsfree_word_count( $text ) : 0;

        // Collect top 3 issues (fail first, then warn)
        $issues = array();
        foreach ( $analysis['groups'] as $g ) {
            foreach ( $g['checks'] as $c ) {
                if ( $c['status'] === 'fail' || $c['status'] === 'warn' ) {
                    $issues[] = $c;
                }
            }
        }
        usort( $issues, function( $a, $b ) {
            if ( $a['status'] === $b['status'] ) return 0;
            return $a['status'] === 'fail' ? -1 : 1;
        });
        $issues = array_slice( $issues, 0, 3 );

        // Score color — v4.0.148 : aligné sur la SSOT color() (80/60/40) au lieu de l'ancien
        // seuil 80/50 qui rendait ce résumé orange quand le panneau principal était bleu « Bon ».
        $color = $this->color( $score );

        // SVG ring
        $circumference = 87.96; // 2 * PI * 14
        $offset = $circumference - ( $circumference * $score / 100 );
        ?>
        <div class="hts-summary-wrap">
            <div class="hts-summary-top">
                <div class="hts-summary-ring">
                    <svg width="48" height="48">
                        <circle cx="24" cy="24" r="19" fill="none" stroke="#e5e7eb" stroke-width="3.5"/>
                        <circle cx="24" cy="24" r="19" fill="none" stroke="<?php echo esc_attr( $color ); ?>" stroke-width="3.5" stroke-linecap="round"
                            stroke-dasharray="<?php echo esc_attr( 2 * M_PI * 19 ); ?>"
                            stroke-dashoffset="<?php echo esc_attr( ( 2 * M_PI * 19 ) - ( 2 * M_PI * 19 * $score / 100 ) ); ?>"/>
                    </svg>
                    <div class="hts-summary-num" style="color:<?php echo esc_attr( $color ); ?>"><?php echo (int) $score; ?></div>
                </div>
                <div class="hts-summary-info">
                    <?php if ( $kw ) : ?>
                        <span class="hts-summary-kw"><?php echo esc_html( $kw ); ?></span>
                    <?php endif; ?>
                    <?php if ( $words ) : ?>
                        <?php /* translators: %s: formatted word count. */ ?>
                        <div class="hts-summary-words"><?php printf( esc_html__( '%s words', 'hack-the-seo' ), number_format( $words, 0, ',', ' ' ) ); ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ( ! empty( $issues ) ) : ?>
                <ul class="hts-summary-issues">
                    <?php foreach ( $issues as $issue ) : ?>
                        <li>
                            <span class="hts-summary-dot <?php echo esc_attr( $issue['status'] ); ?>"></span>
                            <span><?php echo esc_html( $issue['text'] ); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <a href="#hts-seo-panel" class="hts-summary-link">↓ <?php esc_html_e( 'See the full panel', 'hack-the-seo' ); ?></a>
        </div>
        <?php
    }

    /* ══════════════════════════════════════════════
     *  RENDER ANALYSIS HTML
     * ══════════════════════════════════════════════ */

    public function render_analysis( $analysis ) {
        // v1.0.12 : fiche produit exemptée — aucun check éditorial applicable, zéro faux échec.
        if ( ! empty( $analysis['exempt'] ) ) {
            echo '<p style="font-size:12px;color:#64748b;margin:8px 0;">' . esc_html__( 'Editorial checks do not apply to WooCommerce products. The dedicated product analysis is part of Ultra.', 'hack-the-seo' ) . '</p>';
            return;
        }
        foreach ( $analysis['groups'] as $g ) {
            $ok = 0; $warn = 0; $fail = 0;
            foreach ( $g['checks'] as $c ) {
                if ( $c['status'] === 'ok' ) $ok++;
                elseif ( $c['status'] === 'warn' ) $warn++;
                elseif ( $c['status'] === 'fail' ) $fail++;
            }

            /* translators: %d: number of failed checks. */
            if ( $fail > 0 ) { $bc = 'fail'; $bt = sprintf( _n( '%d error', '%d errors', $fail, 'hack-the-seo' ), $fail ); }
            /* translators: %d: number of checks to improve. */
            elseif ( $warn > 0 ) { $bc = 'warn'; $bt = sprintf( __( '%d to improve', 'hack-the-seo' ), $warn ); }
            else { $bc = 'ok'; $bt = __( 'All good', 'hack-the-seo' ); }

            echo '<div class="hp-grp">';
            echo '<div class="hp-grp-head"><span>' . esc_html( $g['label'] ) . ' <small style="color:var(--c-text3);font-weight:400;">(' . (int) $g['weight'] . '%)</small></span><span class="hp-grp-badge ' . esc_attr( $bc ) . '">' . esc_html( $bt ) . '</span></div>';
            echo '<div class="hp-grp-body">';
            foreach ( $g['checks'] as $c ) {
                $has_details = ! empty( $c['details'] );
                $has_fix     = ! empty( $c['fix'] ) && $c['status'] !== 'ok';
                $chk_classes = 'hp-chk';
                if ( $has_details ) $chk_classes .= ' hp-chk-details';
                if ( $has_fix )     $chk_classes .= ' hp-chk-fix';
                echo '<div class="' . esc_attr( $chk_classes ) . '">';
                echo '<span class="hp-dot ' . esc_attr( $c['status'] ) . '"></span>';
                $allowed_check_tags = array('a' => array('href' => true, 'target' => true, 'style' => true));
                echo '<span class="hp-chk-text">' . wp_kses( $c['text'], $allowed_check_tags );
                if ( $has_fix ) {
                    echo ' <a class="hp-fix-toggle" onclick="this.closest(\'.hp-chk-fix\').classList.toggle(\'show-fix\')" title="' . esc_attr__( 'How to fix it?', 'hack-the-seo' ) . '">ⓘ</a>';
                }
                if ( $has_details ) {
                    echo ' <a class="hp-detail-toggle" onclick="this.closest(\'.hp-chk-details\').classList.toggle(\'open\')" title="' . esc_attr__( 'View details', 'hack-the-seo' ) . '">▸</a>';
                }
                echo '</span>';
                if ( $has_fix ) {
                    echo '<div class="hp-chk-advice">→ ' . esc_html( $c['fix'] ) . '</div>';
                }
                if ( $has_details ) {
                    echo '<div class="hp-detail-list">';
                    foreach ( $c['details'] as $detail ) {
                        echo '<div class="hp-detail-item">' . esc_html( $detail ) . '</div>';
                    }
                    echo '</div>';
                }
                echo '</div>';
            }
            echo '</div></div>';
        }

        if ( $analysis['penalty'] > 0 ) {
            /* translators: %d: number of penalty points. */
            echo '<div class="hp-penalty">' . sprintf( esc_html__( 'Over-optimization detected — %d point penalty. Reduce keyword repetition.', 'hack-the-seo' ), (int) $analysis['penalty'] ) . '</div>';
        }
    }

    /* ══════════════════════════════════════════════
     *  SAVE
     * ══════════════════════════════════════════════ */

    public function save( $post_id, $post ) {
        if ( ! isset( $_POST['_hts_seo_panel_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_hts_seo_panel_nonce'] ) ), self::NONCE ) ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) return;
        // v4.1.21 — Garde anti-fuite $_POST : ce save_post peut se redéclencher sur un AUTRE post via
        // n'importe quel wp_update_post programmatique (le nôtre plus bas pour le slug, celui d'un autre
        // plugin, un import en masse…). N'appliquer le formulaire QUE s'il concerne le post soumis, sinon
        // les champs du post en cours (slug, mot-clé, metas…) écrasent ceux de l'autre post → slugs/metas
        // détruits en masse. Cf. incident 08/07/2026. Rejoué en unitaire (T4.1).
        if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id ) return;

        $this->sm( $post_id, '_hts_focus_keyword', sanitize_text_field( wp_unslash( $_POST['hts_focus_keyword'] ?? '' ) ) );
        $this->sm_texte( $post_id, '_hts_meta_title', 'hts_meta_title', 'meta_title', false );
        $this->sm_texte( $post_id, '_hts_meta_description', 'hts_meta_description', 'meta_desc', true );
        $this->sm( $post_id, '_hts_pillar', ! empty( $_POST['hts_pillar'] ) ? '1' : '' );
        if ( isset( $_POST['hts_content_lang'] ) ) {
            $allowed_langs = array( 'fr','en','es','de','it','pt','nl','ja','zh','ar','ru','ko','pl','sv','tr' );
            $lang = sanitize_text_field( wp_unslash( $_POST['hts_content_lang'] ) );
            if ( in_array( $lang, $allowed_langs, true ) ) {
                $this->sm( $post_id, '_hts_content_lang', $lang );
            }
        }
        $this->sm_texte( $post_id, '_hts_og_title', 'hts_og_title', 'og_title', false );
        $this->sm_texte( $post_id, '_hts_og_description', 'hts_og_description', 'og_desc', true );
        $this->sm( $post_id, '_hts_og_image', esc_url_raw( wp_unslash( $_POST['hts_og_image'] ?? '' ) ) );
        $this->sm_texte( $post_id, '_hts_twitter_title', 'hts_twitter_title', 'tw_title', false );
        $this->sm_texte( $post_id, '_hts_twitter_description', 'hts_twitter_description', 'tw_desc', true );

        $robots = array();
        if ( ! empty( $_POST['hts_noindex'] ) ) $robots[] = 'noindex';
        if ( ! empty( $_POST['hts_nofollow'] ) ) $robots[] = 'nofollow';
        $this->sm( $post_id, '_hts_robots_meta', ! empty( $robots ) ? $robots : '' );
        $this->sm( $post_id, '_hts_canonical_url', esc_url_raw( wp_unslash( $_POST['hts_canonical_url'] ?? '' ) ) );

        // v4.0.147 : _hts_schema_type n'est PLUS écrit ici. Écrivain unique = HTS_Schema_Markup
        // (UI Schema embarquée dans l'onglet Avancé : autosave AJAX + fallback save_post).
        // L'ancien double-write (prio 10 ici vs 15 côté Schema) écrasait le choix utilisateur.

        // Slug: update post_name if user edited it in the SEO panel (skip front page)
        $is_front = ( (int) get_option( 'page_on_front' ) === $post_id && get_option( 'show_on_front' ) === 'page' );
        if ( ! empty( $_POST['hts_slug'] ) && ! $is_front ) {
            $new_slug = sanitize_title( wp_unslash( $_POST['hts_slug'] ) );
            if ( $new_slug && $new_slug !== $post->post_name ) {
                // Use wp_unique_post_slug to avoid collisions
                $new_slug = wp_unique_post_slug( $new_slug, $post_id, $post->post_status, $post->post_type, $post->post_parent );
                // v4.0.148 (P1) : passer par wp_update_post au lieu d'un $wpdb->update direct.
                // L'UPDATE SQL brut court-circuitait le hook post_updated → ni le _wp_old_slug de
                // WP (redirection 301 native) ni HTS_Redirects::slug_change_guardian (hooké
                // post_updated) ne voyaient le changement : l'ancienne URL indexée tombait en 404,
                // l'exact contraire de la promesse du plugin. On retire temporairement notre propre
                // hook save() pour éviter la récursion, puis wp_update_post rejoue post_updated
                // avec les bons before/after → _wp_old_slug + garde-fou 301 créés normalement.
                remove_action( 'save_post', array( $this, 'save' ), 10 );
                wp_update_post( array( 'ID' => $post_id, 'post_name' => $new_slug ) );
                add_action( 'save_post', array( $this, 'save' ), 10, 2 );
                clean_post_cache( $post_id );
            }
        }

        // Compute & cache score for admin columns ($force=true : les metas viennent d'être écrites,
        // le cache par requête serait périmé si run_checks a déjà tourné dans cette requête)
        $a = $this->run_checks( $post_id, array(), true );
        // v1.0.12 : produit exempté → on ne persiste AUCUN score, et on purge un éventuel
        // score éditorial faux (~38) hérité d'une version précédente.
        if ( ! empty( $a['exempt'] ) || null === $a['score'] ) {
            delete_post_meta( $post_id, '_hts_combined_score' );
        } else {
            update_post_meta( $post_id, '_hts_combined_score', (int) $a['score'] );
        }
    }

    /**
     * v1.1.25 : enregistre un texte du panneau (titre, description, partage).
     *
     * Champ inchange depuis l'ouverture : rien n'est reecrit (la valeur a pu etre mise a jour
     * entre-temps par le suivi d'une autre extension). Champ modifie : la saisie est
     * enregistree et ne suit plus l'autre extension. Sans la valeur d'ouverture (formulaire
     * d'une version anterieure), comportement d'avant.
     * Appelee depuis save(), apres la verification du jeton.
     */
    private function sm_texte( $id, $key, $champ, $initial, $multiligne ) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Jeton verifie dans save(), seul appelant.
        $brut = wp_unslash( $_POST[ $champ ] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nettoye juste en dessous.
        $val  = $multiligne ? sanitize_textarea_field( $brut ) : sanitize_text_field( $brut );
        if ( isset( $_POST['hts_initial'] ) && is_array( $_POST['hts_initial'] ) && isset( $_POST['hts_initial'][ $initial ] ) ) {
            $ouverture = wp_unslash( $_POST['hts_initial'][ $initial ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nettoye juste en dessous.
            $ouverture = $multiligne ? sanitize_textarea_field( $ouverture ) : sanitize_text_field( $ouverture );
            if ( $ouverture === $val ) {
                return;
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $avant = (string) get_post_meta( $id, $key, true );
        $this->sm( $id, $key, $val );
        if ( $val !== $avant && class_exists( 'HTSFree_Migration_Wizard' ) && method_exists( 'HTSFree_Migration_Wizard', 'oublier_copie' ) ) {
            HTSFree_Migration_Wizard::oublier_copie( $id, $key );
        }
    }

    private function sm( $id, $key, $val ) {
        // v4.0.148 : un test truthy supprimait les valeurs légitimes « 0 » (title/desc/og « 0 »)
        // et l'exception « auto » (héritée de _hts_schema_type, plus écrit ici) effaçait un
        // mot-clé principal valant littéralement « auto » (site automobile) à chaque save.
        // On ne supprime que le vide réel.
        $drop = ( $val === '' || $val === null || ( is_array( $val ) && empty( $val ) ) );
        if ( ! $drop ) update_post_meta( $id, $key, $val );
        else delete_post_meta( $id, $key );
    }

    /* ══════════════════════════════════════════════
     *  AJAX
     * ══════════════════════════════════════════════ */

    public function ajax_score() {
        check_ajax_referer( 'htsfree_panel_score', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) wp_send_json_error();

        $pid = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        if ( ! $pid ) wp_send_json_error();
        // v4.0.143 (sécu, IDOR) : cap PAR objet (idem save() de ce module) — pas de scoring d'un post non éditable.
        if ( ! current_user_can( 'edit_post', $pid ) ) wp_send_json_error();

        // Live overrides from the editor (don't save to DB — that happens on post save)
        $overrides = array();
        if ( isset( $_POST['live_kw'] ) )         $overrides['kw']         = sanitize_text_field( wp_unslash( $_POST['live_kw'] ) );
        if ( isset( $_POST['live_title'] ) )      $overrides['title']      = sanitize_text_field( wp_unslash( $_POST['live_title'] ) );
        if ( isset( $_POST['live_desc'] ) )       $overrides['desc']       = sanitize_textarea_field( wp_unslash( $_POST['live_desc'] ) );
        if ( isset( $_POST['live_slug'] ) )       $overrides['slug']       = sanitize_title( wp_unslash( $_POST['live_slug'] ) );
        if ( isset( $_POST['live_post_title'] ) ) $overrides['post_title'] = sanitize_text_field( wp_unslash( $_POST['live_post_title'] ) );
        if ( isset( $_POST['live_content'] ) )    $overrides['content']    = wp_kses_post( wp_unslash( $_POST['live_content'] ) );

        $a = $this->run_checks( $pid, $overrides );

        // Only persist score to DB if no overrides (= manual "Analyser" click or post save)
        if ( empty( $overrides ) ) {
            // v1.0.12 : produit exempté → jamais de score persisté.
            if ( ! empty( $a['exempt'] ) || null === $a['score'] ) {
                delete_post_meta( $pid, '_hts_combined_score' );
            } else {
                update_post_meta( $pid, '_hts_combined_score', (int) $a['score'] );
            }
        }

        ob_start(); $this->render_analysis( $a ); $html = ob_get_clean();

        $g_sc   = isset( $a['google_score'] ) ? (int) $a['google_score'] : (int) $a['score'];
        $geo_sc = isset( $a['geo_score'] ) ? (int) $a['geo_score'] : 0;
        wp_send_json_success( array(
            'score'        => $a['score'],
            'google_score' => $g_sc,
            'geo_score'    => $geo_sc,
            'color'        => $this->color( $g_sc ),
            'label'        => $this->label( $g_sc ),
            'geo_color'    => '#0891b2',
            'geo_label'    => $this->geo_label( $geo_sc ),
            'issues'       => $this->issue_count( $a ),
            'html'         => $html,
            'fixes'        => $this->render_fixes_html( $a ),
            'groups'       => isset( $a['groups'] ) ? $a['groups'] : array(),
            'top_fixes'    => $this->top_fixes( $a, 3 ),
            'debug'        => isset( $a['debug'] ) ? array_merge( $a['debug'], array( 'penalty' => $a['penalty'] ?? 0 ) ) : array(),
        ) );
    }

    /* ══════════════════════════════════════════════
     *  ADMIN COLUMNS
     * ══════════════════════════════════════════════ */

    public function add_columns( $cols ) {
        $new = array();
        foreach ( $cols as $k => $v ) {
            $new[ $k ] = $v;
            if ( $k === 'title' ) { $new['hts_score'] = __( 'SEO', 'hack-the-seo' ); $new['hts_kw'] = __( 'Keyword', 'hack-the-seo' ); $new['hts_meta_title'] = __( 'Meta Title', 'hack-the-seo' ); $new['hts_meta_desc'] = __( 'Meta Desc.', 'hack-the-seo' ); }
        }
        return $new;
    }

    public function render_column( $col, $pid ) {
        if ( $col === 'hts_score' ) {
            // v1.0.13 : produit WooCommerce exempté du score éditorial — TOUJOURS un tiret,
            // AVANT la branche « score stocké » : un produit noté par une version antérieure
            // porte encore un _hts_combined_score menteur (~38) qu'on purge au passage, sinon
            // la colonne afficherait ce vieux chiffre au lieu de l'état exempt.
            if ( 'product' === get_post_type( $pid ) ) {
                if ( '' !== get_post_meta( $pid, '_hts_combined_score', true ) ) {
                    delete_post_meta( $pid, '_hts_combined_score' );
                }
                echo '<span style="color:#bbb">&mdash;</span>';
                return;
            }
            // v4.0.148 : distinguer « meta absente » de « score calculé = 0 » (atteignable via la
            // pénalité de sur-optimisation). Avant, $s > 0 affichait « Analyse en cours… » pour
            // toujours sur une page réellement notée 0 — état incoherent que rien ne résolvait.
            $raw = get_post_meta( $pid, '_hts_combined_score', true );
            $s   = (int) $raw;
            if ( $raw !== '' && $raw !== false ) {
                echo '<span style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:50%;font-size:11px;font-weight:700;color:#fff;background:' . esc_attr( $this->color( $s ) ) . '">' . (int) $s . '</span>';
            } elseif ( 'publish' === get_post_status( $pid ) ) {
                // v4.0.23 (PART 3) — page publiee sans score = le scoring n'est pas encore passe (install fraiche /
                // host lent). Etat rassurant « Analyse en cours » au lieu d'un tiret nu qui parait casse. Zero chiffre invente.
                echo '<span style="font-size:10px;color:#9ca3af;white-space:nowrap">' . esc_html__( 'Analysis in progress…', 'hack-the-seo' ) . '</span>';
            } else {
                echo '<span style="color:#bbb">&mdash;</span>';
            }
            /* Freshness badge masqué — trop anxiogène pour les clients, à réintroduire avec seuil plus intelligent
            $modified_ts = get_post_modified_time( 'U', false, $pid );
            if ( $modified_ts && ( time() - $modified_ts ) > ( 365 * DAY_IN_SECONDS ) ) {
                $months = round( ( time() - $modified_ts ) / ( 30 * DAY_IN_SECONDS ) );
                echo '<br><span title="Pas mis à jour depuis ' . esc_attr( $months ) . ' mois" style="...">Périmé</span>';
            }
            */
            // Scans IA badge (batched query, cached per request)
            $scans = $this->get_column_crawl_count( $pid );
            if ( $scans > 0 ) {
                /* translators: %d: number of bot scans this month. */
                $scans_title = sprintf( _n( '%d bot scan this month', '%d bot scans this month', $scans, 'hack-the-seo' ), $scans );
                /* translators: %d: number of scans. */
                $scans_badge = sprintf( _n( '%d scan', '%d scans', $scans, 'hack-the-seo' ), $scans );
                echo '<br><span title="' . esc_attr( $scans_title ) . '" style="display:inline-block;margin-top:3px;background:#eff6ff;color:#2563eb;font-size:9px;font-weight:700;padding:2px 6px;border-radius:8px;line-height:1.3;">' . esc_html( $scans_badge ) . '</span>';
            }
        }
        if ( $col === 'hts_kw' ) {
            $kw = get_post_meta( $pid, '_hts_focus_keyword', true );
            echo $kw
                ? '<span style="background:#eff6ff;color:#2563eb;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600">' . esc_html( $kw ) . '</span>'
                : '<span style="color:#ccc">—</span>';
        }
        if ( $col === 'hts_meta_title' ) {
            $mt = get_post_meta( $pid, '_hts_meta_title', true );
            echo $mt ? '<span style="font-size:11px;color:#64748b">' . esc_html( mb_strimwidth( $mt, 0, 50, '…' ) ) . '</span>' : '<span style="color:#ccc">—</span>';
        }
        if ( $col === 'hts_meta_desc' ) {
            $md = get_post_meta( $pid, '_hts_meta_description', true );
            echo $md ? '<span style="font-size:11px;color:#64748b">' . esc_html( mb_strimwidth( $md, 0, 60, '…' ) ) . '</span>' : '<span style="color:#ccc">—</span>';
        }
    }

    /**
     * Get crawl count for a post in the last 30 days (batched, cached per request).
     */
    private function get_column_crawl_count( $pid ) {
        static $crawl_cache = null;
        if ( $crawl_cache === null ) {
            $crawl_cache = array();
            global $wpdb;
            $ct = $wpdb->prefix . 'hts_crawls';
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table (hts_crawls); the interpolated name {$ct} is $wpdb->prefix plus a fixed internal literal (never user input) and every user value is bound via $wpdb->prepare(). No core API lists custom tables or returns these crawl counts, and this per-request static-cached read is not row-cacheable.
            if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $ct ) ) === $ct ) {
                $d30 = gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) );
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT post_id, COUNT(*) AS cnt FROM {$ct}
                     WHERE crawled_at > %s GROUP BY post_id",
                    $d30
                ) );
                foreach ( $rows as $r ) { $crawl_cache[ (int) $r->post_id ] = (int) $r->cnt; }
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        }
        return $crawl_cache[ $pid ] ?? 0;
    }

    public function sortable_columns( $c ) { $c['hts_score'] = 'hts_score'; return $c; }

    public function sort_by_score( $q ) {
        if ( ! is_admin() || ! $q->is_main_query() ) return;
        if ( $q->get( 'orderby' ) === 'hts_score' ) { $q->set( 'meta_key', '_hts_combined_score' ); $q->set( 'orderby', 'meta_value_num' ); }

        // Score filter
        $filter = sanitize_text_field( wp_unslash( $_GET['hts_score_filter'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin list filter; the value is whitelisted via in_array() below and only narrows the query, no state change.
        if ( $filter && in_array( $filter, array( 'low', 'mid', 'high', 'none' ), true ) ) {
            $mq = $q->get( 'meta_query' ) ?: array();
            if ( $filter === 'none' ) {
                $mq[] = array( 'key' => '_hts_combined_score', 'compare' => 'NOT EXISTS' );
            } elseif ( $filter === 'low' ) {
                $mq[] = array( 'key' => '_hts_combined_score', 'value' => 50, 'compare' => '<', 'type' => 'NUMERIC' );
            } elseif ( $filter === 'mid' ) {
                $mq[] = array( 'key' => '_hts_combined_score', 'value' => array( 50, 79 ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' );
            } elseif ( $filter === 'high' ) {
                $mq[] = array( 'key' => '_hts_combined_score', 'value' => 80, 'compare' => '>=', 'type' => 'NUMERIC' );
            }
            $q->set( 'meta_query', $mq );
        }
    }

    public function score_filter_dropdown( $post_type ) {
        if ( ! in_array( $post_type, get_post_types( array( 'public' => true ), 'names' ), true ) ) return;
        $current = sanitize_text_field( wp_unslash( $_GET['hts_score_filter'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only; only sets the dropdown's selected state, no state change.
        ?>
        <select name="hts_score_filter" style="max-width:160px;">
            <option value=""><?php esc_html_e( 'SEO score', 'hack-the-seo' ); ?></option>
            <option value="high" <?php selected( $current, 'high' ); ?>><?php esc_html_e( 'Score ≥ 80', 'hack-the-seo' ); ?></option>
            <option value="mid" <?php selected( $current, 'mid' ); ?>><?php esc_html_e( 'Score 50–79', 'hack-the-seo' ); ?></option>
            <option value="low" <?php selected( $current, 'low' ); ?>><?php esc_html_e( 'Score < 50', 'hack-the-seo' ); ?></option>
            <option value="none" <?php selected( $current, 'none' ); ?>><?php esc_html_e( 'No score', 'hack-the-seo' ); ?></option>
        </select>
        <?php
    }

    public function column_css() {
        $s = get_current_screen(); if ( ! $s || $s->base !== 'edit' ) return;
        htsfree_inline_css( '.column-hts_score{width:50px;text-align:center}.column-hts_kw{width:140px}' );
    }

    /* ══════════════════════════════════════════════
     *  HELPERS
     * ══════════════════════════════════════════════ */

    private function get_post_data( $post ) {
        $mt = class_exists( 'HTSFree_Meta_Tags' ) ? new HTSFree_Meta_Tags() : null;
        $title = get_post_meta( $post->ID, '_hts_meta_title', true );
        $desc  = get_post_meta( $post->ID, '_hts_meta_description', true );
        $sep   = get_option( 'htsfree_title_separator', '—' );

        $pt = $title;
        if ( ! $pt && $mt ) $pt = $mt->get_meta_title( $post->ID );
        if ( ! $pt ) $pt = $post->post_title . ' ' . $sep . ' ' . get_bloginfo( 'name' );

        $pd = $desc;
        if ( ! $pd && $mt ) $pd = $mt->get_meta_description( $post->ID );
        if ( ! $pd ) $pd = wp_trim_words( wp_strip_all_tags( $post->post_content ), 25, '…' );

        return array(
            'meta_title' => $title, 'meta_desc' => $desc, 'preview_title' => $pt, 'preview_desc' => $pd,
            'focus_kw' => get_post_meta( $post->ID, '_hts_focus_keyword', true )
                ?: get_post_meta( $post->ID, '_hts_api_keyword', true )
                ?: get_post_meta( $post->ID, 'rank_math_focus_keyword', true )
                ?: get_post_meta( $post->ID, '_yoast_wpseo_focuskw', true )
                ?: get_post_meta( $post->ID, '_hts_gsc_top_query', true )
                ?: ( class_exists( 'HTSFree_Search_Data' ) ? HTSFree_Search_Data::reliable_keyword( $post->ID ) : '' ),
            'pillar' => get_post_meta( $post->ID, '_hts_pillar', true ),
            'robots' => $this->get_robots_string( $post->ID ),
            'canonical' => get_post_meta( $post->ID, '_hts_canonical_url', true ),
            'og_title' => get_post_meta( $post->ID, '_hts_og_title', true ),
            'og_desc' => get_post_meta( $post->ID, '_hts_og_description', true ),
            'og_image' => get_post_meta( $post->ID, '_hts_og_image', true ),
            'tw_title' => get_post_meta( $post->ID, '_hts_twitter_title', true ),
            'tw_desc' => get_post_meta( $post->ID, '_hts_twitter_description', true ),
        );
    }

    private function get_robots_string( $post_id ) {
        $val = get_post_meta( $post_id, '_hts_robots_meta', true );
        if ( is_array( $val ) ) return implode( ',', $val );
        if ( is_string( $val ) ) return $val;
        return '';
    }

    /**
     * Check if the block editor is active for this post.
     * Returns false if Classic Editor plugin forces classic mode.
     */
    private function is_block_editor_active( $post ) {
        // Classic Editor plugin: ?classic-editor in URL
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, no state change (detects Classic Editor mode from the URL to choose which UI to render).
        if ( isset( $_GET['classic-editor'] ) || isset( $_GET['classic-editor__forget'] ) ) return false;

        // Classic Editor plugin option: "replace" = always classic
        if ( get_option( 'classic-editor-replace', 'no-replace' ) === 'replace' ) return false;

        // WP 5.0+ native check
        if ( $post && function_exists( 'use_block_editor_for_post' ) ) {
            return use_block_editor_for_post( $post );
        }

        // Screen check (may not be available at enqueue time)
        $screen = get_current_screen();
        if ( $screen && method_exists( $screen, 'is_block_editor' ) ) {
            return $screen->is_block_editor();
        }

        return true;
    }

    private function issue_count( $a ) {
        $c = 0;
        foreach ( $a['groups'] as $g ) { foreach ( $g['checks'] as $ch ) { if ( $ch['status'] !== 'ok' ) $c++; } }
        return $c;
    }

    /**
     * Get the N most impactful failing checks (fail first, then warn, sorted by lost points).
     */
    private function top_fixes( $a, $n = 3 ) {
        $items = array();
        // Weight multiplier per group
        $weights = array( 'seo_base' => 5, 'content' => 3, 'geo' => 2, 'meta' => 1.5, 'readability' => 0.5 );
        foreach ( $a['groups'] as $gk => $g ) {
            $w = $weights[ $gk ] ?? 1;
            foreach ( $g['checks'] as $c ) {
                if ( $c['status'] === 'ok' ) continue;
                $lost = ( $c['max'] - $c['points'] ) * $w;
                $items[] = array( 'status' => $c['status'], 'text' => $c['text'], 'fix' => isset( $c['fix'] ) ? $c['fix'] : '', 'lost' => $lost );
            }
        }
        // Sort: fail first, then by lost points desc
        usort( $items, function( $a, $b ) {
            if ( $a['status'] !== $b['status'] ) return $a['status'] === 'fail' ? -1 : 1;
            return $b['lost'] - $a['lost'];
        });
        return array_slice( $items, 0, $n );
    }

    private function render_fixes_html( $a ) {
        $fixes = $this->top_fixes( $a, 3 );
        if ( empty( $fixes ) ) return '';
        $html = '';
        foreach ( $fixes as $f ) {
            $allowed_check_tags = array('a' => array('href' => true, 'target' => true, 'style' => true));
            $html .= '<div class="hp-fix ' . esc_attr( $f['status'] ) . '"><span class="hp-fix-dot"></span>' . wp_kses( $f['text'], $allowed_check_tags ) . '</div>';
        }
        return $html;
    }

    // v3.51.0 (SCO-03): seuils unifies via la SSOT HTS_Global_Score::grade (80/60/40 =>
    // A/B/C/D). Supprime la 3e echelle divergente (color() utilisait 80/50). Fallback local
    // aligne 80/60/40 si le module de score n'est pas charge (contexte degrade).
    private function color( $s ) {
        if ( class_exists( 'HTSFree_Global_Score' ) && method_exists( 'HTSFree_Global_Score', 'grade_color' ) ) {
            return HTSFree_Global_Score::grade_color( HTSFree_Global_Score::grade( (int) $s ) );
        }
        return $s >= 80 ? '#16a34a' : ( $s >= 60 ? '#3b82f6' : ( $s >= 40 ? '#f59e0b' : '#dc2626' ) );
    }

    private function label( $s ) {
        // Conserve le texte descriptif riche, mais les seuils proviennent de la SSOT.
        $g = ( class_exists( 'HTSFree_Global_Score' ) && method_exists( 'HTSFree_Global_Score', 'grade' ) )
            ? HTSFree_Global_Score::grade( (int) $s )
            : ( $s >= 80 ? 'A' : ( $s >= 60 ? 'B' : ( $s >= 40 ? 'C' : 'D' ) ) );
        switch ( $g ) {
            case 'A': return __( 'Excellent', 'hack-the-seo' );
            case 'B': return __( 'Good — some improvements possible', 'hack-the-seo' );
            case 'C': return __( 'Average — optimization recommended', 'hack-the-seo' );
            default:  return __( 'Weak — action required', 'hack-the-seo' );
        }
    }

    private function short_url( $u ) {
        $u = str_replace( array( 'https://', 'http://', 'www.' ), '', $u );
        return strlen( $u ) > 55 ? substr( $u, 0, 52 ) . '...' : $u;
    }

    // v4.0.149 — Verdict court pour la jauge GEO (citabilité IA).
    private function geo_label( $s ) {
        if ( $s >= 80 ) return __( 'Highly citable by AI', 'hack-the-seo' );
        if ( $s >= 60 ) return __( 'Citable — needs reinforcing', 'hack-the-seo' );
        if ( $s >= 40 ) return __( 'Rarely cited by AI', 'hack-the-seo' );
        return __( 'Invisible to AI', 'hack-the-seo' );
    }

}

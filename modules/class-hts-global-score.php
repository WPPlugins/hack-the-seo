<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Global Score — Score composite pour Light
 *
 * Combine le score SEO Panel existant (meta+contenu+SERP+lisibilité+GEO)
 * avec un score technique par article pour obtenir un score global unique.
 *
 * Formule : meta 25% + on-page 30% + SEO Panel 25% + technique 20%
 * (repli 30/50/20 sans on-page, 75/25 sans meta ni on-page).
 * Pondérations exposées dans le retour de compute() : décision D3, assumée.
 *
 * Score technique (6 checks normalisés à 100) :
 *   1. Mot-clé principal défini
 *   2. Schema JSON-LD configuré
 *   3. Canonical URL propre
 *   4. Pas de noindex accidentel
 *   5. Image mise en avant présente
 *   6. Liens entrants internes (pas orphelin)
 *
 * Features :
 *   - Auto-recompute quand le score SEO Panel change
 *   - Dashboard distribution + pires articles + batch
 *   - ROI timeline : snapshot hebdomadaire
 *   - "Analyser tout le site" batch AJAX
 *
 * @since 1.12.0
 */

class HTSFree_Global_Score {

    const META_GLOBAL       = '_hts_global_score';
    const META_GLOBAL_DETAIL = '_hts_global_score_detail';
    const META_GLOBAL_DATE  = '_hts_global_score_date';

    /* Weights — Phase 2: meta 25% + onpage 30% + panel 25% + tech 20% */
    const W_PANEL  = 0.25;
    const W_TECH   = 0.20;
    const W_META   = 0.25;
    const W_ONPAGE = 0.30;

    /**
     * Garde de ré-entrance : vrai pendant que compute() écrit lui-même
     * _hts_combined_score (cf. on_meta_updated()).
     *
     * @var bool
     */
    private static $in_compute = false;

    public function init() {
        // AJAX
        add_action( 'wp_ajax_htsfree_global_score_get',       array( $this, 'ajax_get_score' ) );
        add_action( 'wp_ajax_htsfree_global_score_bulk',      array( $this, 'ajax_bulk_score' ) );
        add_action( 'wp_ajax_htsfree_global_score_worst',     array( $this, 'ajax_get_worst' ) );
        add_action( 'wp_ajax_htsfree_global_score_batch_fix', array( $this, 'ajax_batch_fix' ) );
        add_action( 'wp_ajax_htsfree_global_score_dashboard', array( $this, 'ajax_dashboard' ) );

        // Auto-recompute when SEO Panel score changes
        add_action( 'updated_post_meta', array( $this, 'on_meta_updated' ), 10, 4 );
        add_action( 'added_post_meta',   array( $this, 'on_meta_updated' ), 10, 4 );
        // v1.0.12 : une fiche produit purge son _hts_combined_score au save (exemption) ;
        // sans écouter deleted_post_meta, le _hts_global_score hérité ne se rafraîchissait
        // qu'au prochain rescan. Le debounce interne évite tout recompute en boucle.
        add_action( 'deleted_post_meta', array( $this, 'on_meta_updated' ), 10, 4 );

        // Weekly snapshot cron for ROI timeline
        add_action( 'htsfree_global_score_weekly_snapshot', array( $this, 'snapshot_scores' ) );
        if ( ! wp_next_scheduled( 'htsfree_global_score_weekly_snapshot' ) ) {
            wp_schedule_event( time(), 'weekly', 'htsfree_global_score_weekly_snapshot' );
        }
    }

    /* ──────────────────────────────────────────────
     *  AUTO-RECOMPUTE on SEO Panel score change
     * ────────────────────────────────────────────── */

    public function on_meta_updated( $meta_id, $post_id, $meta_key, $meta_value ) {
        if ( $meta_key !== '_hts_combined_score' ) return;

        // Ré-entrance : compute() écrit (ou purge) lui-même _hts_combined_score, ce qui
        // déclenche updated_post_meta / deleted_post_meta. Sans ce garde, le hook rappelait
        // compute_and_save() DEPUIS l'intérieur de compute() : le panel, le score meta, le
        // score on-page ET le scan SQL des liens entrants étaient exécutés DEUX fois par
        // article, soit 2 balayages complets de wp_posts par article dans « Analyser mes
        // pages ». Le calcul en cours écrit déjà le score global : rien à replanifier ici.
        if ( self::$in_compute ) return;

        // Debounce: once per request per post
        static $computed = array();
        if ( isset( $computed[ $post_id ] ) ) return;
        $computed[ $post_id ] = true;

        // Force fresh sub-scores: this runs on the _hts_combined_score write (save_post prio 10),
        // before the meta/on-page caches are refreshed (prio 30/35). Reading those caches here
        // pinned 55% of the composite to the pre-edit state until the next recompute.
        $this->compute_and_save( $post_id, true );
    }

    /* ──────────────────────────────────────────────
     *  CORE: Compute Global Score
     * ────────────────────────────────────────────── */

    /**
     * Compute global composite score for a single post.
     *
     * @param int  $post_id
     * @param bool $force  Force recompute sub-scores
     * @return array
     */
    public function compute( $post_id, $force = false ) {
        $post = get_post( $post_id );
        if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'draft', 'future' ), true ) ) {
            return $this->empty_result();
        }

        // ── SEO Panel score (already covers meta+contenu+SERP+lisibilité+GEO) ──
        // v1.0.12 : fiche produit WooCommerce exemptée du scorer éditorial (cf.
        // HTS_SEO_Panel::run_checks) — le composant panel est retiré du composite
        // (poids renormalisés plus bas) au lieu de peser un 0/38 mensonger, et un
        // éventuel score hérité est purgé.
        $panel_exempt = ( 'product' === $post->post_type );
        $panel_score  = $panel_exempt ? 0 : (int) get_post_meta( $post_id, '_hts_combined_score', true );
        // Les écritures/purges de _hts_combined_score ci-dessous déclenchent
        // updated_post_meta / deleted_post_meta, donc on_meta_updated() : sans ce garde,
        // tout le calcul était rejoué une seconde fois depuis l'intérieur de compute().
        $prev_in_compute  = self::$in_compute;
        self::$in_compute = true;
        try {
            if ( $panel_exempt ) {
                delete_post_meta( $post_id, '_hts_combined_score' );
            } elseif ( $force || $panel_score === 0 ) {
                // If no panel score exists or force recompute, run SEO Panel checks
                if ( class_exists( 'HTSFree_SEO_Panel' ) ) {
                    $panel = new HTSFree_SEO_Panel();
                    $result = $panel->run_checks( $post_id );
                    if ( ! empty( $result['exempt'] ) || null === ( $result['score'] ?? null ) ) {
                        $panel_exempt = true;
                        delete_post_meta( $post_id, '_hts_combined_score' );
                    } else {
                        $panel_score = (int) ( $result['score'] ?? 0 );
                        update_post_meta( $post_id, '_hts_combined_score', $panel_score );
                    }
                }
            }
        } finally {
            self::$in_compute = $prev_in_compute;
        }

        // ── Technical Score ──
        $tech = $this->compute_technical( $post_id, $post );

        // ── Meta Score (Phase 1 — if module active) ──
        $meta_score = 0;
        $has_meta_score = false;
        if ( class_exists( 'HTSFree_Meta_Score' ) ) {
            $ms = new HTSFree_Meta_Score();
            // Honor the caller's freshness intent. Passing use_cache=true unconditionally read
            // the meta sub-score cache, which is STALE at save time: the global recompute fires
            // on the _hts_combined_score write (save_post prio 10) BEFORE the meta/on-page caches
            // are refreshed (prio 30/35), so the composite was pinned to the pre-edit sub-scores
            // (meta 25% + on-page 30% = 55% of the score). Fresh recompute costs a few ms and only
            // runs on admin actions / the weekly cron, never on a front request.
            $ms_result = $ms->compute( $post_id, ! $force );
            $meta_score = (int) ( $ms_result['score'] ?? 0 );
            $has_meta_score = true;
        }

        // ── On-Page Score (Phase 2 — if module active) ──
        // v1.0.14 : la grille on-page est ÉDITORIALE (H1, nombre de mots, densité du
        // mot-clé, liens dans le contenu). Sur une fiche produit WooCommerce, la
        // description vit hors de post_content : le moteur lui-même ne note jamais un
        // produit (HTS_On_Page_Score::on_save_post ne traite que 'post' et 'page').
        // Seul le score global l'appelait de force, ce qui remettait ~40 % du composite
        // produit sous une grille de blog, exactement le chiffre faux que l'exemption
        // v1.0.12 devait supprimer. Le composant est donc retiré comme le panel.
        $onpage_score = 0;
        $has_onpage_score = false;
        if ( ! $panel_exempt && class_exists( 'HTSFree_On_Page_Score' ) ) {
            $ops = new HTSFree_On_Page_Score();
            $ops_result = $ops->compute( $post_id, ! $force );
            $onpage_score = (int) ( $ops_result['score'] ?? 0 );
            $has_onpage_score = true;
        }

        // ── Composite ──
        // v1.0.12 / v1.0.14 : page exemptée (fiche produit) → les composantes ÉDITORIALES
        // (panel + on-page) sont retirées et les poids restants renormalisés, jamais
        // pesées à 0. Les branches non exemptées sont inchangées.
        if ( $panel_exempt ) {
            if ( $has_meta_score ) {
                $composite = round(
                    ( ( $meta_score * self::W_META ) + ( $tech['score'] * self::W_TECH ) )
                    / ( self::W_META + self::W_TECH )
                );
                $weights = array( 'meta' => self::W_META, 'tech' => self::W_TECH );
            } else {
                $composite = round( $tech['score'] );
                $weights   = array( 'tech' => self::W_TECH );
            }
        } elseif ( $has_meta_score && $has_onpage_score ) {
            // Phase 2: meta 25% + onpage 30% + panel 25% + tech 20%
            $composite = round(
                ( $meta_score    * self::W_META ) +
                ( $onpage_score  * self::W_ONPAGE ) +
                ( $panel_score   * self::W_PANEL ) +
                ( $tech['score'] * self::W_TECH )
            );
            $weights = array( 'meta' => self::W_META, 'onpage' => self::W_ONPAGE, 'panel' => self::W_PANEL, 'tech' => self::W_TECH );
        } elseif ( $has_meta_score ) {
            // Phase 1 fallback: meta 30% + panel 50% + tech 20%
            $composite = round(
                ( $meta_score    * 0.30 ) +
                ( $panel_score   * 0.50 ) +
                ( $tech['score'] * 0.20 )
            );
            $weights = array( 'meta' => 0.30, 'panel' => 0.50, 'tech' => 0.20 );
        } else {
            // Pre-Phase 1 fallback: panel 75% + tech 25%
            $composite = round(
                ( $panel_score   * 0.75 ) +
                ( $tech['score'] * 0.25 )
            );
            $weights = array( 'panel' => 0.75, 'tech' => 0.25 );
        }
        $composite = max( 0, min( 100, $composite ) );

        return array(
            'score'         => $composite,
            'panel_score'   => $panel_score,
            'meta_score'    => $meta_score,
            'onpage_score'  => $onpage_score,
            'tech_score'    => $tech['score'],
            'tech_detail'   => $tech['checks'],
            'grade'         => self::grade( $composite ),
            'weights'       => $weights,
        );
    }

    /**
     * Compute and save to post meta.
     */
    public function compute_and_save( $post_id, $force = false ) {
        try {
            $result = $this->compute( $post_id, $force );
        } catch ( \Throwable $e ) {
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                htsfree_debug_log( '[Global Score] compute() crash post #' . $post_id . ' : ' . $e->getMessage() );
            }
            $result = $this->empty_result();
        }
        update_post_meta( $post_id, self::META_GLOBAL, $result['score'] );
        update_post_meta( $post_id, self::META_GLOBAL_DETAIL, wp_json_encode( array(
            'panel_score'  => $result['panel_score'],
            'meta_score'   => $result['meta_score'] ?? 0,
            'onpage_score' => $result['onpage_score'] ?? 0,
            'tech_score'   => $result['tech_score'],
            'grade'        => $result['grade'],
        ) ) );
        update_post_meta( $post_id, self::META_GLOBAL_DATE, time() );
        return $result;
    }

    private function empty_result() {
        return array( 'score' => 0, 'panel_score' => 0, 'tech_score' => 0, 'tech_detail' => array(), 'grade' => 'D' );
    }

    /* ──────────────────────────────────────────────
     *  TECHNICAL SCORE (per article, 6 checks)
     * ────────────────────────────────────────────── */

    private function compute_technical( $post_id, $post = null ) {
        if ( ! $post ) $post = get_post( $post_id );
        $checks = array();
        $total  = 0;
        $max    = 0;

        // 1. Focus keyword set (0 or 15)
        $kw = trim( get_post_meta( $post_id, '_hts_focus_keyword', true ) );
        $pts = $kw ? 15 : 0;
        $checks[] = array(
            'id'     => 'focus_keyword',
            'label'  => __( 'Focus keyword', 'hack-the-seo' ),
            'status' => $kw ? 'ok' : 'fail',
            'text'   => $kw
                /* translators: %s: the focus keyword set on the post. */
                ? sprintf( __( 'Focus keyword set: %s', 'hack-the-seo' ), esc_html( $kw ) )
                : __( 'No focus keyword — essential for SEO', 'hack-the-seo' ),
            'points' => $pts,
            'max'    => 15,
        );
        $total += $pts;
        $max   += 15;

        // 2. Schema JSON-LD configured (0 or 15)
        $schema_type = get_post_meta( $post_id, '_hts_schema_type', true );
        $has_schema  = ! empty( $schema_type ) && $schema_type !== 'none';
        // v1.1.24 : in automatic mode (no type chosen), the types really served (noted by the Schema module at render) count.
        // When another SEO plugin serves the structured data (Schema module off, or left to it), the page is not "without schema".
        $hts_mod_schema = get_option( 'htsfree_module_schema', '1' );
        $hts_schema_sert = ! ( '0' === $hts_mod_schema || 0 === $hts_mod_schema || false === $hts_mod_schema )
            && ( ! class_exists( 'HTSFree_Meta_Tags' ) || ! method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' ) || HTSFree_Meta_Tags::htsfree_owns( 'schema' ) );
        if ( empty( $schema_type ) && $hts_schema_sert ) {
            $hts_rendus = get_post_meta( $post_id, '_hts_schemas_detected', true );
            $hts_rendus = is_array( $hts_rendus ) ? array_values( array_unique( array_filter( $hts_rendus, 'is_string' ) ) ) : array();
            if ( ! empty( $hts_rendus ) ) {
                $has_schema  = true;
                $schema_type = implode( ', ', $hts_rendus );
            }
        }
        $schema_par = '';
        if ( ! $has_schema && ! $hts_schema_sert && class_exists( 'HTSFree_Compat' ) ) {
            foreach ( (array) HTSFree_Compat::detect() as $hts_slug => $hts_nom ) {
                if ( in_array( $hts_slug, array( 'yoast', 'rank_math', 'aioseo', 'seopress' ), true ) ) {
                    $has_schema = true;
                    $schema_par = (string) $hts_nom;
                    break;
                }
            }
        }
        $pts = $has_schema ? 15 : 0;
        $checks[] = array(
            'id'     => 'schema',
            'label'  => __( 'JSON-LD schema', 'hack-the-seo' ),
            'status' => $has_schema ? 'ok' : 'warn',
            'text'   => '' !== $schema_par
                /* translators: %s: name of the SEO plugin serving the structured data. */
                ? sprintf( __( 'Structured data served by %s', 'hack-the-seo' ), esc_html( $schema_par ) )
                : ( $has_schema
                /* translators: %s: the configured schema type, e.g. "Article". */
                ? sprintf( __( 'Schema configured: %s', 'hack-the-seo' ), esc_html( $schema_type ) )
                : __( 'No JSON-LD schema — helps Google understand the content', 'hack-the-seo' ) ),
            'points' => $pts,
            'max'    => 15,
        );
        $total += $pts;
        $max   += 15;

        // 3. Canonical clean (20 pts)
        $custom_canonical = get_post_meta( $post_id, '_hts_canonical_url', true );
        $canonical_text   = __( 'Clean canonical URL', 'hack-the-seo' );
        if ( $custom_canonical ) {
            $permalink = get_permalink( $post_id );
            if ( untrailingslashit( $custom_canonical ) === untrailingslashit( $permalink ) ) {
                $canonical_text = __( 'Self-referencing canonical (unnecessary but harmless)', 'hack-the-seo' );
            } else {
                /* translators: %s: the canonical URL path this post points to. */
                $canonical_text = sprintf( __( 'Custom canonical pointing to %s', 'hack-the-seo' ), esc_html( wp_parse_url( $custom_canonical, PHP_URL_PATH ) ?: $custom_canonical ) );
            }
        }
        $pts = 20; // Canonical is always "OK" unless missing entirely — handled by the plugin
        $checks[] = array(
            'id'     => 'canonical',
            'label'  => __( 'Canonical URL', 'hack-the-seo' ),
            'status' => 'ok',
            'text'   => $canonical_text,
            'points' => $pts,
            'max'    => 20,
        );
        $total += $pts;
        $max   += 20;

        // 4. Not accidentally noindexed (0 or 20)
        // v4.0.146 — _hts_robots_meta est stocké en ARRAY : `stripos( $array, ... )` = TypeError FATAL
        // en PHP 8 (avalé par le try/catch de compute_and_save → score 0/grade D bidon pour TOUTE page
        // noindex au format array). is_noindex() normalise array+global+string.
        $is_noindex  = ( class_exists( 'HTSFree_Robots' ) && HTSFree_Robots::is_noindex( $post_id ) );
        $accidental  = $is_noindex && $post->post_status === 'publish';
        $pts = $accidental ? 0 : 20;
        // v1.1.24 : whole site hidden from search engines (Settings > Reading): never "Indexable by Google". Points unchanged.
        $site_cache = '0' === (string) get_option( 'blog_public', '1' );
        $checks[] = array(
            'id'     => 'indexation',
            'label'  => __( 'Indexing', 'hack-the-seo' ),
            'status' => $accidental ? 'fail' : ( $site_cache ? 'warn' : 'ok' ),
            'text'   => $accidental
                ? __( 'Post is published but marked noindex — Google will not index it!', 'hack-the-seo' )
                : ( $is_noindex ? __( 'Intentional noindex (draft/utility page)', 'hack-the-seo' ) : ( $site_cache ? __( 'Site hidden from search engines (Settings > Reading): not indexed for now', 'hack-the-seo' ) : __( 'Indexable by Google', 'hack-the-seo' ) ) ),
            'points' => $pts,
            'max'    => 20,
        );
        $total += $pts;
        $max   += 20;

        // 5. Featured image present (0 or 15)
        $has_thumb = has_post_thumbnail( $post_id );
        $pts = $has_thumb ? 15 : 0;
        $checks[] = array(
            'id'     => 'featured_image',
            'label'  => __( 'Featured image', 'hack-the-seo' ),
            'status' => $has_thumb ? 'ok' : 'warn',
            'text'   => $has_thumb
                ? __( 'Featured image set', 'hack-the-seo' )
                : __( 'No featured image — important for social networks and Google', 'hack-the-seo' ),
            'points' => $pts,
            'max'    => 15,
        );
        $total += $pts;
        $max   += 15;

        // 6. Inbound internal links (0-15)
        global $wpdb;
        $url_path = wp_parse_url( get_permalink( $post_id ), PHP_URL_PATH );
        $inbound  = 0;
        if ( $url_path ) {
            $pt_types     = htsfree_seo_post_types_list();
            $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom plugin table; identifiers are internal constants and user values bound via $wpdb->prepare(); dynamic IN() list built from a %s placeholder array so the replacement count is dynamic and correct at runtime. Direct query on core WP tables ({$wpdb->posts}); no core API exists for this inbound-link count. Per-request read, row caching not applicable.
            $inbound = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT ID) FROM {$wpdb->posts}
                 WHERE post_status = 'publish'
                   AND post_type IN ({$placeholders})
                   AND ID != %d
                   AND post_content LIKE %s",
                array_merge( $pt_types, array( $post_id, '%' . $wpdb->esc_like( $url_path ) . '%' ) )
            ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        }
        if ( $inbound >= 3 ) {
            $pts = 15; $status = 'ok';
            $text = sprintf(
                /* translators: %d: number of internal pages linking to this article. */
                _n( '%d page links to this article: good internal linking', '%d pages link to this article: good internal linking', $inbound, 'hack-the-seo' ),
                $inbound
            );
        } elseif ( $inbound >= 1 ) {
            $pts = 10; $status = 'warn';
            $text = sprintf(
                /* translators: %d: number of internal pages linking to this article. */
                _n( '%d page links to this article: try adding more', '%d pages link to this article: try adding more', $inbound, 'hack-the-seo' ),
                $inbound
            );
        } else {
            $pts = 0; $status = 'fail';
            $text = __( 'No inbound internal links: orphan article, invisible to Google', 'hack-the-seo' );
        }
        $checks[] = array(
            'id'     => 'inbound_links',
            'label'  => __( 'Inbound internal links', 'hack-the-seo' ),
            'status' => $status,
            'text'   => $text,
            'points' => $pts,
            'max'    => 15,
        );
        $total += $pts;
        $max   += 15;

        // Normalize to 0-100
        $score = $max > 0 ? round( $total / $max * 100 ) : 0;

        return array( 'score' => $score, 'checks' => $checks );
    }

    /* ──────────────────────────────────────────────
     *  WORST ARTICLES
     * ────────────────────────────────────────────── */

    public function get_worst_articles( $limit = 20 ) {
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        global $wpdb;

        // S18 FIX: Build SQL language clause
        $gs_lang_clause = '';
        $gs_lang_ids    = array();
        if ( class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
            $gs_lang = HTSFree_Language::get_current_lang();
            if ( $gs_lang ) {
                $lang_args = array(
                    'post_type' => array( 'post', 'page' ), 'post_status' => 'publish',
                    'posts_per_page' => -1, 'no_found_rows' => true, 'cache_results' => false, 'fields' => 'ids', 'suppress_filters' => false,
                );
                $lang_args = HTSFree_Language::filter_query_args( $lang_args, $gs_lang );
                $gs_post_ids = get_posts( $lang_args );
                if ( HTSFree_Language::detect_method() === 'url' ) {
                    // Prime post cache in a single query to avoid N+1 get_post() calls.
                    if ( ! empty( $gs_post_ids ) && function_exists( '_prime_post_caches' ) ) {
                        _prime_post_caches( array_map( 'intval', $gs_post_ids ), false, false );
                    }
                    $gs_post_objects = array_map( 'get_post', $gs_post_ids );
                    $gs_post_objects = array_values( HTSFree_Language::filter_posts_by_lang( $gs_post_objects, $gs_lang ) );
                    $gs_post_ids = wp_list_pluck( $gs_post_objects, 'ID' );
                }
                if ( ! empty( $gs_post_ids ) ) {
                    // Motif officiel des listes IN() : un %d par valeur, et les
                    // valeurs liees par prepare(). Les identifiants etaient deja
                    // castes en entier, mais la requete portait des litteraux au
                    // lieu de placeholders — c'est ce que le relecteur a releve.
                    $gs_lang_ids    = array_map( 'intval', $gs_post_ids );
                    $gs_lang_clause = ' AND p.ID IN (' . implode( ',', array_fill( 0, count( $gs_lang_ids ), '%d' ) ) . ')';
                }
            }
        }

        // Posts with lowest global score
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom plugin table; identifiers are internal constants and user values bound via $wpdb->prepare(); dynamic IN() list built from a %s placeholder array so the replacement count is dynamic and correct at runtime. Direct query on core WP tables; no core API exists for this lowest-score report. Interpolated fragments ({$placeholders}, {$gs_lang_clause}, {$exclude}) are %s placeholder lists or integer-only ID lists built via implode over array_map('intval', ...). Row caching not applicable.
        $scored_ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$gs_lang_clause} is either '' or ' AND p.ID IN (...)' built exclusively from implode over array_map('intval', ...): integers only, no user input.
            "SELECT pm.post_id
             FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s
               AND p.post_status = 'publish'
               AND p.post_type IN ({$placeholders})
               {$gs_lang_clause}
             ORDER BY CAST(pm.meta_value AS UNSIGNED) ASC
             LIMIT %d",
            array_merge( array( self::META_GLOBAL ), $pt_types, $gs_lang_ids, array( $limit ) )
        ) );

        // Also include unscored posts (worst by definition)
        $remaining = $limit - count( $scored_ids );
        if ( $remaining > 0 ) {
            // Meme motif pour le NOT IN() : jamais de liste litterale dans la
            // requete. Sur liste vide on garde un seul placeholder lie a 0, qui
            // n'exclut aucun identifiant reel.
            $gs_exclude_ids = ! empty( $scored_ids ) ? array_map( 'intval', $scored_ids ) : array( 0 );
            $exclude        = implode( ',', array_fill( 0, count( $gs_exclude_ids ), '%d' ) );
            $unscored_ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$exclude} and {$gs_lang_clause} are built exclusively from implode over array_map('intval', ...): integers only, no user input.
                "SELECT p.ID FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
                 WHERE p.post_status = 'publish' AND p.post_type IN ({$placeholders})
                   AND pm.meta_id IS NULL AND p.ID NOT IN ({$exclude})
                   {$gs_lang_clause}
                 LIMIT %d",
                array_merge( array( self::META_GLOBAL ), $pt_types, $gs_exclude_ids, $gs_lang_ids, array( $remaining ) )
            ) );
            $scored_ids = array_merge( $unscored_ids, $scored_ids ); // Unscored first
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $results = array();
        foreach ( array_slice( $scored_ids, 0, $limit ) as $pid ) {
            $pid = (int) $pid;
            $detail_raw = get_post_meta( $pid, self::META_GLOBAL_DETAIL, true );
            $detail     = $detail_raw ? json_decode( $detail_raw, true ) : array();
            $score      = (int) get_post_meta( $pid, self::META_GLOBAL, true );

            $results[] = array(
                'post_id'     => $pid,
                'title'       => get_the_title( $pid ),
                'url'         => get_permalink( $pid ),
                'edit_url'    => get_edit_post_link( $pid, 'raw' ),
                'score'       => $score,
                'panel_score' => (int) ( $detail['panel_score'] ?? 0 ),
                'tech_score'  => (int) ( $detail['tech_score'] ?? 0 ),
                'grade'       => $detail['grade'] ?? self::grade( $score ),
                'scored_at'   => (int) get_post_meta( $pid, self::META_GLOBAL_DATE, true ),
            );
        }

        return $results;
    }

    /* ──────────────────────────────────────────────
     *  DISTRIBUTION STATS
     * ────────────────────────────────────────────── */

    public function get_distribution() {
        global $wpdb;
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Custom plugin query; identifiers are internal constants and user values bound via $wpdb->prepare(); dynamic IN() list built from a %s placeholder array so the interpolated {$placeholders} carries the real placeholders. Direct aggregate/report queries on core WP tables; no core API exists for this score distribution. Row caching not applicable.
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$placeholders})",
            $pt_types
        ) );

        $mk = self::META_GLOBAL;

        $scored = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT pm.post_id)
             FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s AND p.post_status = 'publish' AND p.post_type IN ({$placeholders})",
            array_merge( array( $mk ), $pt_types )
        ) );

        $brackets = array( 'excellent' => 0, 'bon' => 0, 'moyen' => 0, 'faible' => 0 );

        if ( $scored > 0 ) {
            // Le comptage par tranche est agrégé PAR MySQL. La version précédente
            // ramenait UNE LIGNE PAR ARTICLE SCORÉ en mémoire PHP puis bouclait dessus :
            // sur un site de 50 000 pages, le tableau de bord (et les écrans Cocons /
            // helpers, qui appellent aussi get_distribution()) chargeait 50 000 objets
            // à chaque affichage. Seuils et affectation identiques à la boucle PHP.
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT
                    SUM( CASE WHEN CAST(pm.meta_value AS UNSIGNED) >= 80 THEN 1 ELSE 0 END ) AS excellent,
                    SUM( CASE WHEN CAST(pm.meta_value AS UNSIGNED) >= 60 AND CAST(pm.meta_value AS UNSIGNED) < 80 THEN 1 ELSE 0 END ) AS bon,
                    SUM( CASE WHEN CAST(pm.meta_value AS UNSIGNED) >= 40 AND CAST(pm.meta_value AS UNSIGNED) < 60 THEN 1 ELSE 0 END ) AS moyen,
                    SUM( CASE WHEN CAST(pm.meta_value AS UNSIGNED) < 40 THEN 1 ELSE 0 END ) AS faible
                 FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE pm.meta_key = %s AND p.post_status = 'publish' AND p.post_type IN ({$placeholders})",
                array_merge( array( $mk ), $pt_types )
            ) );
            if ( $row ) {
                $brackets['excellent'] = (int) $row->excellent;
                $brackets['bon']       = (int) $row->bon;
                $brackets['moyen']     = (int) $row->moyen;
                $brackets['faible']    = (int) $row->faible;
            }
        }

        $avg = 0;
        if ( $scored > 0 ) {
            $avg = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT ROUND(AVG(CAST(pm.meta_value AS UNSIGNED)))
                 FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE pm.meta_key = %s AND p.post_status = 'publish' AND p.post_type IN ({$placeholders})",
                array_merge( array( $mk ), $pt_types )
            ) );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        return array(
            'total'    => $total,
            'scored'   => $scored,
            'unscored' => $total - $scored,
            'average'  => $avg,
            'grade'    => self::grade( $avg ),
            'brackets' => $brackets,
        );
    }

    /**
     * Weekly snapshot for ROI timeline.
     */
    public function snapshot_scores() {
        $dist = $this->get_distribution();

        // Aucun article scoré = aucune moyenne réelle. get_distribution() renvoie alors
        // average = 0, et l'enregistrer fabriquait une progression : le premier instantané
        // est planifié à time() (donc joué dès la première visite admin, avant tout
        // scoring), puis le tableau de bord affichait « +62 pts » dès que le client
        // lançait sa première analyse, sans qu'il ait rien changé sur son site.
        if ( empty( $dist['scored'] ) ) {
            return $dist;
        }

        $history = get_option( 'htsfree_global_score_history', array() );
        $history[] = array(
            'date'     => current_time( 'Y-m-d' ),
            'average'  => $dist['average'],
            'scored'   => $dist['scored'],
            'brackets' => $dist['brackets'],
        );
        // Keep last 52 weeks
        if ( count( $history ) > 52 ) {
            $history = array_slice( $history, -52 );
        }
        update_option( 'htsfree_global_score_history', $history, false );
        return $dist;
    }

    /* ──────────────────────────────────────────────
     *  AJAX HANDLERS
     * ────────────────────────────────────────────── */

    public function ajax_get_score() {
        check_ajax_referer( 'htsfree_nonce', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) wp_send_json_error( __( 'Access denied', 'hack-the-seo' ) );
        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        if ( ! $post_id ) wp_send_json_error( 'Missing ID' );
        // Controle par OBJET, miroir de ajax_batch_fix() 130 lignes plus bas :
        // compute_and_save() ECRIT des meta sur ce contenu.
        if ( ! current_user_can( 'edit_post', $post_id ) ) wp_send_json_error( __( 'Access denied', 'hack-the-seo' ) );

        $result = $this->compute_and_save( $post_id, true );
        wp_send_json_success( $result );
    }

    public function ajax_bulk_score() {
        check_ajax_referer( 'htsfree_nonce', 'nonce' );
        // Balayage a l'echelle du SITE : titres, URL, scores et historique
        // de tous les contenus. Seuls des ecrans manage_options l'appellent.
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( __( 'Access denied', 'hack-the-seo' ) );

        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        $batch_size = min( 20, max( 1, isset( $_POST['batch_size'] ) ? (int) $_POST['batch_size'] : 10 ) );
        $offset     = max( 0, isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0 );

        global $wpdb;

        // Total published posts
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom plugin query; identifiers are internal constants and user values bound via $wpdb->prepare(); dynamic IN() list built from a %s placeholder array so the interpolated {$placeholders} carries the real placeholders and the replacement count is dynamic and correct at runtime. Direct queries on core WP tables for batch paging; no core API exists for this offset scan. Row caching not applicable to this admin batch action.
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$placeholders})",
            $pt_types
        ) );

        // Get a batch by offset
        $batch_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_status = 'publish' AND post_type IN ({$placeholders})
             ORDER BY ID ASC LIMIT %d OFFSET %d",
            array_merge( $pt_types, array( $batch_size, $offset ) )
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $results = array();

        // Garde de temps. Scorer un article balaie wp_posts (comptage des liens entrants) :
        // sur un gros site, un lot entier pouvait dépasser max_execution_time, la requête
        // AJAX mourait sans réponse JSON et la barre de progression restait figée
        // définitivement — le client n'obtenait jamais son score. On rend la main après
        // ~15 s en annonçant l'avancement RÉEL : le JS repart de « processed » et la boucle
        // aboutit, simplement en plus de requêtes. Sur un petit site le garde ne sert jamais.
        $started       = microtime( true );
        $processed_now = 0;

        foreach ( $batch_ids as $pid ) {
            try {
                $r = $this->compute_and_save( (int) $pid, true );
                $results[] = array(
                    'post_id' => (int) $pid,
                    'title'   => get_the_title( $pid ),
                    'score'   => $r['score'],
                    'grade'   => $r['grade'],
                );
            } catch ( \Throwable $e ) {
                // Skip l'article fautif, log en debug, continue le batch
                if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                    htsfree_debug_log( '[Global Score] Erreur batch post #' . $pid . ' : ' . $e->getMessage() );
                }
                $results[] = array(
                    'post_id' => (int) $pid,
                    'title'   => get_the_title( $pid ),
                    'score'   => 0,
                    'grade'   => 'D',
                    'error'   => true,
                );
            }

            // Au moins un article traité par requête, sinon le JS voit « pas de
            // progression » et abandonne l'analyse.
            $processed_now++;
            if ( ( microtime( true ) - $started ) > 15.0 ) {
                break;
            }
        }

        $processed = $offset + $processed_now;
        $done      = $processed >= $total;

        // Les écrans Tableau de bord et Actions servent leurs listes depuis des
        // transients de 300 s. Sans cette purge, l'analyse écrit bien les scores
        // mais les deux écrans continuent d'afficher « pages non analysées »
        // pendant cinq minutes, et l'utilisateur relance l'analyse pour rien.
        if ( $done ) {
            self::purge_view_caches();
        }

        wp_send_json_success( array(
            'results'   => $results,
            'processed' => $processed,
            'total'     => $total,
            'done'      => $done,
        ) );
    }

    /**
     * Vide les caches d'affichage alimentés par les scores.
     *
     * Le modèle de la page Actions est mis en cache par locale : on purge la
     * locale du site et celle de l'utilisateur courant, qui peuvent différer.
     *
     * @return void
     */
    public static function purge_view_caches() {
        $locales = array_unique( array( get_locale(), get_user_locale() ) );
        foreach ( $locales as $locale ) {
            delete_transient( 'htsfree_actions_v1_' . $locale );
        }
        delete_transient( 'htsfree_pages_under_50_v1' );
        delete_transient( 'htsfree_dash_inbox_v1' );
        delete_transient( 'htsfree_dash_brackets_v1' );
    }

    public function ajax_get_worst() {
        check_ajax_referer( 'htsfree_nonce', 'nonce' );
        // Balayage a l'echelle du SITE : titres, URL, scores et historique
        // de tous les contenus. Seuls des ecrans manage_options l'appellent.
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( __( 'Access denied', 'hack-the-seo' ) );

        $limit = min( 50, max( 5, isset( $_POST['limit'] ) ? (int) $_POST['limit'] : 20 ) );
        $worst = $this->get_worst_articles( $limit );

        wp_send_json_success( array(
            'articles' => $worst,
            'count'    => count( $worst ),
        ) );
    }

    public function ajax_batch_fix() {
        check_ajax_referer( 'htsfree_nonce', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) wp_send_json_error( __( 'Access denied', 'hack-the-seo' ) );

        $post_id  = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $fix_type = sanitize_text_field( wp_unslash( $_POST['fix_type'] ?? '' ) );

        if ( ! $post_id || ! $fix_type ) wp_send_json_error( __( 'Missing parameters', 'hack-the-seo' ) );

        // Per-object capability check (miroir des fixes .143) : empêche
        // qu'un utilisateur réécrive le score d'un post qu'il ne peut pas éditer.
        if ( ! current_user_can( 'edit_post', $post_id ) ) wp_send_json_error( __( 'Access denied', 'hack-the-seo' ) );

        $result = array( 'post_id' => $post_id, 'fix_type' => $fix_type, 'status' => 'skipped' );

        try {
            switch ( $fix_type ) {
                case 'rescore_all':
                    $r = $this->compute_and_save( $post_id, true );
                    $result['status'] = 'success';
                    $result['score']  = $r['score'];
                    $result['global_score'] = $r['score'];
                    break;

                case 'rescore_panel':
                    if ( class_exists( 'HTSFree_SEO_Panel' ) ) {
                        $panel = new HTSFree_SEO_Panel();
                        $a = $panel->run_checks( $post_id );
                        // v1.0.12 : produit exempté → aucun score persisté (purge du legacy).
                        if ( ! empty( $a['exempt'] ) || null === $a['score'] ) {
                            delete_post_meta( $post_id, '_hts_combined_score' );
                            $result['status'] = 'success';
                            $result['score']  = null;
                        } else {
                            update_post_meta( $post_id, '_hts_combined_score', (int) $a['score'] );
                            // Global will auto-recompute via on_meta_updated hook
                            $result['status'] = 'success';
                            $result['score']  = $a['score'];
                        }
                    }
                    break;

                default:
                    $result['status'] = 'unknown_fix_type';
            }
        } catch ( \Throwable $e ) {
            $result['status'] = 'error';
            $result['error']  = $e->getMessage();
        }

        // Return fresh global score. Force a fresh recompute so the returned value is not
        // overwritten with cache-based sub-scores (the batch fix just changed the underlying
        // meta/content, whose sub-score caches are not yet refreshed here).
        if ( $result['status'] === 'success' && ! isset( $result['global_score'] ) ) {
            $g = $this->compute_and_save( $post_id, true );
            $result['global_score'] = $g['score'];
        }

        wp_send_json_success( $result );
    }

    public function ajax_dashboard() {
        check_ajax_referer( 'htsfree_nonce', 'nonce' );
        // Balayage a l'echelle du SITE : titres, URL, scores et historique
        // de tous les contenus. Seuls des ecrans manage_options l'appellent.
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( __( 'Access denied', 'hack-the-seo' ) );

        $dist    = $this->get_distribution();
        $history = get_option( 'htsfree_global_score_history', array() );
        $worst   = $this->get_worst_articles( 5 );

        wp_send_json_success( array(
            'distribution' => $dist,
            'history'      => $history,
            'worst_5'      => $worst,
        ) );
    }

    /* ──────────────────────────────────────────────
     *  HELPERS
     * ────────────────────────────────────────────── */

    public static function grade( $score ) {
        if ( $score >= 80 ) return 'A';
        if ( $score >= 60 ) return 'B';
        if ( $score >= 40 ) return 'C';
        return 'D';
    }

    public static function grade_label( $grade ) {
        // Note: the value is returned (not echoed) and escaped by the caller,
        // so use __() here — escaping it twice would corrupt the output.
        $labels = array(
            'A' => __( 'Excellent', 'hack-the-seo' ),
            'B' => __( 'Good', 'hack-the-seo' ),
            'C' => __( 'Needs improvement', 'hack-the-seo' ),
            'D' => __( 'Critical', 'hack-the-seo' ),
        );
        return $labels[ $grade ] ?? __( 'Not rated', 'hack-the-seo' );
    }

    public static function grade_color( $grade ) {
        $colors = array( 'A' => '#22c55e', 'B' => '#3b82f6', 'C' => '#f59e0b', 'D' => '#ef4444' );
        return $colors[ $grade ] ?? '#94a3b8';
    }

    /**
     * Nombre d'articles à corriger (score < 50) — badge du menu admin.
     */
    public static function get_articles_to_fix_count() {
        global $wpdb;
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direct count on core WP tables for the admin menu badge; no core API exists for this filtered count. {$placeholders} is a list of %s bound via $wpdb->prepare() and every user value is passed as a prepare() argument. Row caching not applicable.
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT pm.post_id)
             FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s AND CAST(pm.meta_value AS UNSIGNED) < 50
               AND p.post_status = 'publish' AND p.post_type IN ({$placeholders})",
            array_merge( array( self::META_GLOBAL ), $pt_types )
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }
}

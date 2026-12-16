<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Breadcrumbs
 *
 * Breadcrumbs built on the WordPress category hierarchy.
 * Home > Category > Article
 *
 * Features:
 * - Trail builder based on the deepest WordPress category + its ancestors
 * - JSON-LD BreadcrumbList auto-inject in wp_head
 * - HTML renderer: shortcode [htsfree_breadcrumbs] + PHP function htsfree_breadcrumbs()
 * - Gutenberg Block (server-side)
 * - Simple fallback (Home > Current) when the page has no category
 * - Dual mode: HTML+JSON or JSON-only (for themes with existing visual breadcrumbs)
 * - Customization: separator, max chars, show home, wrapper class
 *
 * @since 3.0.0
 */

class HTSFree_Breadcrumbs {

    const OPTION_KEY = 'htsfree_breadcrumbs_settings';

    /* Default settings */
    private static $defaults = array(
        'enabled'        => '1',
        'mode'           => 'both',       // 'both' | 'json_only' | 'html_only'
        'separator'      => ' › ',        // › / > / → / »
        'show_home'      => '1',
        'home_label'     => '',   // vide = « Home » traduit, resolu dans get_settings()
        'max_title_chars'=> 50,
        'show_current'   => '1',          // Show current page (non-linked) at end
        'wrapper_class'  => 'hts-breadcrumbs',
        'auto_inject'    => '1',          // Auto-inject before content
        'inject_position'=> 'before',     // 'before' | 'after' content
    );

    /* ══════════════════════════════════════════════
     *  INIT
     * ══════════════════════════════════════════════ */

    public function init() {
        // ── Cockpit guard: if module is OFF, no breadcrumbs ──
        if ( get_option( 'htsfree_module_breadcrumbs', '0' ) !== '1' ) return;

        $settings = self::get_settings( false );
        if ( $settings['enabled'] !== '1' ) return;

        // JSON-LD in wp_head (always if mode includes json)
        // FR-9 / D10 — Coexistence : Yoast/Rank Math émettent leur propre
        // BreadcrumbList. Si le concurrent gère le fil d'Ariane, HTS n'émet pas
        // le sien (le fil HTML, lui, reste posé par l'utilisateur via shortcode
        // ou bloc : ce n'est pas un recouvrement automatique).
        $owns_bc = ! class_exists( 'HTSFree_Meta_Tags' ) || ! method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' )
            || HTSFree_Meta_Tags::htsfree_owns( 'breadcrumbs' );

        if ( $owns_bc && in_array( $settings['mode'], array( 'both', 'json_only' ), true ) ) {
            add_action( 'wp_head', array( $this, 'inject_jsonld' ), 90 );

            // FR-9 / D10 — The user handed breadcrumbs to HTS while another SEO
            // plugin is active. HTS emits its own BreadcrumbList, so the
            // competitor piece must go: two BreadcrumbList on one page is the
            // exact duplicate the overlaps screen promises to prevent. Scoped
            // to the breadcrumb piece ONLY — the rest of the competitor graph
            // (Article, WebPage, ...) is untouched.
            if ( class_exists( 'HTSFree_Meta_Tags' )
                && method_exists( 'HTSFree_Meta_Tags', 'detect_seo_competitors' )
                && HTSFree_Meta_Tags::detect_seo_competitors() ) {
                self::suppress_competitor_breadcrumb_jsonld();
            }
        }

        // Auto-inject HTML before/after content
        if ( $settings['auto_inject'] === '1' && in_array( $settings['mode'], array( 'both', 'html_only' ), true ) ) {
            add_filter( 'the_content', array( $this, 'auto_inject_html' ), 5 );
        }

        // Shortcode
        add_shortcode( 'htsfree_breadcrumbs', array( $this, 'shortcode_handler' ) );

        // Gutenberg block (server-side rendered)
        add_action( 'init', array( $this, 'register_block' ) );

        // AJAX settings
    }

    /* ══════════════════════════════════════════════
     *  SETTINGS
     * ══════════════════════════════════════════════ */

    public static function get_settings( $avec_libelle = true ) {
        $saved    = get_option( self::OPTION_KEY, array() );
        $settings = wp_parse_args( $saved, self::$defaults );

        // v1.1.18 : init() tourne sur plugins_loaded, avant init : y appeler __() chargeait
        // le domaine trop tot (notice « _load_textdomain_just_in_time » a chaque requete, et
        // mauvaise langue avec Polylang ou WPML). init() n'a pas besoin du libelle.
        if ( ! $avec_libelle ) {
            return $settings;
        }

        /*
         * Le libelle d'accueil ne peut pas porter __() dans le tableau de
         * constantes : il serait fige avant le chargement des traductions. On le
         * resout ici, a la lecture. Ce libelle part aussi dans le JSON-LD
         * BreadcrumbList que Google lit : il doit suivre la langue du site.
         */
        if ( '' === (string) $settings['home_label'] ) {
            $settings['home_label'] = __( 'Home', 'hack-the-seo' );
        }

        return $settings;
    }

    /*
     * ajax_save_settings() a ete SUPPRIME (revue wordpress.org, 05/08).
     *
     * Ce point d'entree AJAX n'avait aucun appelant dans le plugin — ni PHP, ni
     * JavaScript : les reglages du fil d'Ariane s'enregistrent par le formulaire
     * de admin/partials/seo-settings.php. Il ecrivait pourtant l'option ENTIERE
     * sans liste blanche (n'importe quelle chaine passait en « mode », en
     * « inject_position », en separateur) et ecrasait les cles absentes du POST.
     * Un point d'entree en ecriture sans client, c'est de la surface d'attaque
     * offerte.
     */

    /* ══════════════════════════════════════════════
     *  BUILD TRAIL — Core Logic
     *
     *  Priority:
     *  1. WP Category: Home > Category > Current
     *  2. Simple: Home > Current
     * ══════════════════════════════════════════════ */

    /**
     * Build the breadcrumb trail for a given post.
     * Returns array of [ 'label' => string, 'url' => string|null ]
     * Last item has url = null (current page).
     */
    public static function build_trail( $post_id = null ) {
        if ( ! $post_id ) $post_id = get_the_ID();
        if ( ! $post_id ) return array();

        $post = get_post( $post_id );
        if ( ! $post ) return array();

        $settings = self::get_settings();
        $trail = array();

        // ── Home ──
        if ( $settings['show_home'] === '1' ) {
            $trail[] = array(
                'label' => $settings['home_label'],
                'url'   => home_url( '/' ),
            );
        }

        // ── WordPress category ──
        $cat_trail = self::get_category_trail( $post_id );
        if ( ! empty( $cat_trail ) ) {
            $trail = array_merge( $trail, $cat_trail );
        }

        // ── Current page ──
        if ( $settings['show_current'] === '1' ) {
            $trail[] = array(
                'label' => self::truncate( $post->post_title, $settings['max_title_chars'] ),
                'url'   => null, // No link for current page
            );
        }

        return $trail;
    }

    /**
     * Hierarchy trail for the post's context (everything BETWEEN Home and the
     * current page). The current post title itself is appended separately by
     * build_trail() via show_current.
     *
     * - post                    : deepest WordPress category + its ancestors (linked)
     * - product (WooCommerce)    : Shop page + primary product_cat + its ancestors (linked)
     * - page / hierarchical CPT  : parent chain via get_post_ancestors() (linked)
     *
     * v3.55.0 (BUG 22) : auparavant seul post_type 'post' produisait une
     * hiérarchie ; pages enfants et produits retombaient sur « Accueil > Courant »
     * (fil à 2 items, sous-parité Yoast/RankMath).
     */
    private static function get_category_trail( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post ) return array();

        $settings = self::get_settings();

        // ── WooCommerce product: Shop > primary product_cat (+ ancestors) ──
        if ( 'product' === $post->post_type ) {
            $chain = array();

            if ( function_exists( 'wc_get_page_id' ) ) {
                $shop_id = (int) wc_get_page_id( 'shop' );
                if ( $shop_id > 0 ) {
                    $shop = get_post( $shop_id );
                    if ( $shop && 'publish' === $shop->post_status ) {
                        $chain[] = array(
                            'label' => self::truncate( $shop->post_title, $settings['max_title_chars'] ),
                            'url'   => get_permalink( $shop_id ),
                        );
                    }
                }
            }

            $best_term = self::pick_deepest_term( get_the_terms( $post_id, 'product_cat' ), 'product_cat' );
            if ( $best_term ) {
                $chain = array_merge( $chain, self::build_term_chain_linked( $best_term, $settings ) );
            }

            return $chain;
        }

        // ── Post: deepest WordPress category + ancestors ──
        if ( 'post' === $post->post_type ) {
            $best_cat = self::pick_deepest_term( get_the_category( $post_id ), 'category' );
            if ( ! $best_cat ) return array();
            return self::build_term_chain_linked( $best_cat, $settings );
        }

        // ── Page / hierarchical CPT: parent chain (top → immediate parent) ──
        if ( is_post_type_hierarchical( $post->post_type ) ) {
            $chain = array();
            $ancestors = array_reverse( get_post_ancestors( $post_id ) );
            foreach ( $ancestors as $anc_id ) {
                $anc = get_post( $anc_id );
                if ( $anc && 'publish' === $anc->post_status ) {
                    $chain[] = array(
                        'label' => self::truncate( $anc->post_title, $settings['max_title_chars'] ),
                        'url'   => get_permalink( $anc_id ),
                    );
                }
            }
            return $chain;
        }

        return array();
    }

    /**
     * Pick the "deepest" term (most ancestors) from a set of terms.
     *
     * @param array|false|WP_Error $terms    Terms from get_the_category()/get_the_terms().
     * @param string               $taxonomy Taxonomy for the ancestor lookup.
     * @return \WP_Term|null
     */
    private static function pick_deepest_term( $terms, $taxonomy ) {
        if ( empty( $terms ) || is_wp_error( $terms ) ) return null;

        $best = null;
        $best_depth = -1;
        foreach ( $terms as $t ) {
            if ( ! ( $t instanceof \WP_Term ) ) continue;
            $depth = count( get_ancestors( $t->term_id, $taxonomy ) );
            if ( $depth > $best_depth ) {
                $best_depth = $depth;
                $best = $t;
            }
        }
        return $best;
    }

    /**
     * Linked term chain: ancestors (linked) + the term itself (linked).
     * Used when the term is NOT the current page (post category, product cat):
     * the current post title is appended separately by build_trail().
     *
     * @param \WP_Term $term     Term to build the chain for.
     * @param array    $settings Breadcrumb settings.
     * @return array
     */
    private static function build_term_chain_linked( $term, $settings ) {
        if ( ! ( $term instanceof \WP_Term ) ) return array();
        $taxonomy = $term->taxonomy;

        $chain = array();
        $ancestors = array_reverse( get_ancestors( $term->term_id, $taxonomy ) );
        foreach ( $ancestors as $anc_id ) {
            $anc = get_term( $anc_id, $taxonomy );
            if ( $anc && ! is_wp_error( $anc ) ) {
                $url = get_term_link( $anc );
                $chain[] = array(
                    'label' => self::truncate( $anc->name, $settings['max_title_chars'] ),
                    'url'   => is_wp_error( $url ) ? null : $url,
                );
            }
        }

        $url = get_term_link( $term );
        $chain[] = array(
            'label' => self::truncate( $term->name, $settings['max_title_chars'] ),
            'url'   => is_wp_error( $url ) ? null : $url,
        );

        return $chain;
    }

    /* ══════════════════════════════════════════════
     *  HTML RENDERING
     * ══════════════════════════════════════════════ */

    /**
     * Render breadcrumbs as HTML nav element.
     */
    public static function render_html( $post_id = null ) {
        $trail = self::build_trail( $post_id );
        if ( empty( $trail ) ) return '';

        $settings = self::get_settings();
        $sep = esc_html( $settings['separator'] );
        $class = esc_attr( $settings['wrapper_class'] );

        $html = '<nav class="' . $class . '" aria-label="' . esc_attr__( 'Breadcrumb', 'hack-the-seo' ) . '">';
        $html .= '<ol itemscope itemtype="https://schema.org/BreadcrumbList" style="display:flex;flex-wrap:wrap;list-style:none;margin:0;padding:0;font-size:13px;gap:2px;">';

        foreach ( $trail as $i => $crumb ) {
            $pos = $i + 1;
            $is_last = ( $crumb['url'] === null );

            $html .= '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem" style="display:flex;align-items:center;gap:2px;">';

            if ( $i > 0 ) {
                $html .= '<span class="' . $class . '-sep" style="color:#94a3b8;margin:0 2px;">' . $sep . '</span>';
            }

            if ( $crumb['url'] && ! $is_last ) {
                $html .= '<a itemprop="item" href="' . esc_url( $crumb['url'] ) . '" style="color:#3b82f6;text-decoration:none;">';
                $html .= '<span itemprop="name">' . esc_html( $crumb['label'] ) . '</span>';
                $html .= '</a>';
            } else {
                $html .= '<span itemprop="name" class="hts-text-secondary">' . esc_html( $crumb['label'] ) . '</span>';
            }

            $html .= '<meta itemprop="position" content="' . $pos . '">';
            $html .= '</li>';
        }

        $html .= '</ol></nav>';

        return $html;
    }

    /**
     * Auto-inject HTML before/after the_content.
     */
    public function auto_inject_html( $content ) {
        if ( ! is_singular() || is_admin() ) return $content;

        // Don't inject on homepage
        if ( is_front_page() || is_home() ) return $content;

        $html = self::render_html();
        if ( ! $html ) return $content;

        $settings = self::get_settings();
        $wrapper = '<div class="hts-breadcrumbs-auto hts-mb-4">' . $html . '</div>';

        if ( $settings['inject_position'] === 'after' ) {
            return $content . $wrapper;
        }
        return $wrapper . $content;
    }

    /* ══════════════════════════════════════════════
     *  FR-9 / D10 — Competitor BreadcrumbList suppression
     *  Only registered when HTS owns breadcrumbs AND emits JSON-LD.
     * ══════════════════════════════════════════════ */

    private static function suppress_competitor_breadcrumb_jsonld() {
        // Yoast 20+: drop the BreadcrumbList piece from the schema graph, then
        // the dangling breadcrumb reference left inside the WebPage piece.
        add_filter( 'wpseo_schema_needs_breadcrumb', '__return_false', 999 );
        add_filter( 'wpseo_schema_webpage', array( __CLASS__, 'strip_webpage_breadcrumb_ref' ), 999 );

        // Rank Math: its JSON-LD collection keys the piece as 'breadcrumb'
        // (type BreadcrumbList). Both spellings covered defensively.
        add_filter( 'rank_math/json_ld', array( __CLASS__, 'strip_rank_math_breadcrumb' ), 999 );

        // AIOSEO: flat list of graphs, remove the BreadcrumbList entries.
        add_filter( 'aioseo_schema_output', array( __CLASS__, 'strip_aioseo_breadcrumb' ), 999 );
    }

    /**
     * Yoast WebPage piece: remove the breadcrumb @id reference once the
     * BreadcrumbList piece itself is gone (avoids a dangling reference).
     *
     * @param array $data WebPage schema piece.
     * @return array
     */
    public static function strip_webpage_breadcrumb_ref( $data ) {
        if ( is_array( $data ) ) {
            unset( $data['breadcrumb'] );
        }
        return $data;
    }

    /**
     * Rank Math JSON-LD collection: drop the breadcrumb entry.
     *
     * @param array $data Rank Math JSON-LD data.
     * @return array
     */
    public static function strip_rank_math_breadcrumb( $data ) {
        if ( is_array( $data ) ) {
            unset( $data['breadcrumb'], $data['BreadcrumbList'] );
        }
        return $data;
    }

    /**
     * AIOSEO schema output: drop BreadcrumbList graphs.
     *
     * @param array $graphs AIOSEO graphs.
     * @return array
     */
    public static function strip_aioseo_breadcrumb( $graphs ) {
        if ( ! is_array( $graphs ) ) {
            return $graphs;
        }
        foreach ( $graphs as $i => $g ) {
            if ( is_array( $g ) && isset( $g['@type'] ) && 'BreadcrumbList' === $g['@type'] ) {
                unset( $graphs[ $i ] );
            }
        }
        return array_values( $graphs );
    }

    /* ══════════════════════════════════════════════
     *  JSON-LD BreadcrumbList
     * ══════════════════════════════════════════════ */

    public function inject_jsonld() {
		// Idempotence : certains thèmes exécutent wp_head deux fois.
		if ( ! function_exists( 'htsfree_head_once' ) || ! htsfree_head_once( 'breadcrumbs' ) ) {
			return;
		}
        // v1.1.24 : sur la boutique, WooCommerce ecrivait aussi son BreadcrumbList : deux fils
        // sur la meme page. On garde le notre et on vide le sien.
        if ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) {
            add_filter( 'woocommerce_structured_data_breadcrumblist', '__return_empty_array' );
        }
        // v1.1.24 : page des articles distincte de l'accueil : Accueil > Blog, et plus un fil
        // reduit a l'accueil.
        if ( is_home() && ! is_front_page() ) {
            $blog_id  = (int) get_option( 'page_for_posts' );
            $blog_nom = $blog_id ? trim( wp_strip_all_tags( (string) get_the_title( $blog_id ) ) ) : '';
            if ( '' !== $blog_nom ) {
                $bc_reglages = self::get_settings();
                self::echo_breadcrumb_jsonld( array(
                    array( 'label' => $bc_reglages['home_label'], 'url' => home_url( '/' ) ),
                    array( 'label' => $blog_nom, 'url' => '' ),
                ) );
                return;
            }
        }
        // v2.10.59: Always output minimal breadcrumb on home (parity Yoast/RankMath)
        if ( is_front_page() || is_home() ) {
            $home_bc = array(
                '@context'        => 'https://schema.org',
                '@type'           => 'BreadcrumbList',
                'itemListElement' => array( array( '@type' => 'ListItem', 'position' => 1, 'name' => __( 'Home', 'hack-the-seo' ), 'item' => home_url( '/' ) ) ),
            );
            // v4.0.142 (SEO NEW-P1) : JSON_HEX_* bloque le break-out </script> (miroir schema-markup:819).
            echo '<script type="application/ld+json">' . wp_json_encode( $home_bc, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE ) . '</script>' . "\n";
            return;
        }
        // v3.54.0 (GEO-03): BreadcrumbList sur les archives de taxonomie (product_cat,
        // category, tag, taxos custom hierarchiques). Auparavant aucune archive n'emettait
        // de fil d'Ariane JSON-LD (early return non-singular). Additif, lecture locale only.
        if ( ! is_singular() ) {
            if ( is_category() || is_tag() || is_tax() ) {
                $term = get_queried_object();
                if ( $term instanceof \WP_Term ) {
                    $trail = self::build_term_trail( $term );
                    if ( ! empty( $trail ) ) {
                        self::echo_breadcrumb_jsonld( $trail );
                    }
                }
            }
            return;
        }

        // v4.0.142 (SEO NEW-P1) : pas de fil d'Ariane JSON-LD sur une page cachée aux moteurs
        // (noindex / protégée par mot de passe / preview) — cohérent avec robots/sitemap/llms.txt.
        $qo = get_queried_object();
        if ( $qo instanceof WP_Post ) {
            if ( post_password_required( $qo ) || is_preview()
                || ( class_exists( 'HTSFree_Robots' ) && HTSFree_Robots::is_noindex( $qo->ID ) ) ) {
                return;
            }
        }

        $trail = self::build_trail();
        if ( empty( $trail ) ) return;
        self::echo_breadcrumb_jsonld( $trail );
    }

    /**
     * v3.54.0 (GEO-03): construit le fil d'Ariane d'une archive de terme :
     * ancetres (lies) puis le terme courant (page actuelle, sans lien). Mirroir de
     * get_category_trail() pour n'importe quelle taxonomie hierarchique.
     *
     * @param \WP_Term $term Terme interroge (product_cat, category, …).
     * @return array
     */
    private static function build_term_trail( $term ) {
        if ( ! ( $term instanceof \WP_Term ) ) return array();
        $settings = self::get_settings();
        $taxonomy = $term->taxonomy;

        $chain = array();

        // ── Home ── (BUG 23) miroir de build_trail():144-149. Sans ce crumb,
        // une archive de terme de premier niveau n'émet qu'un seul ListItem →
        // inéligible aux rich results Google (>= 2 items requis) et incohérent
        // avec le fil singulier qui commence par Accueil quand show_home=1.
        if ( $settings['show_home'] === '1' ) {
            $chain[] = array(
                'label' => $settings['home_label'],
                'url'   => home_url( '/' ),
            );
        }

        $ancestors = array_reverse( get_ancestors( $term->term_id, $taxonomy ) );
        foreach ( $ancestors as $anc_id ) {
            $anc = get_term( $anc_id, $taxonomy );
            if ( $anc && ! is_wp_error( $anc ) ) {
                $url = get_term_link( $anc );
                $chain[] = array(
                    'label' => self::truncate( $anc->name, $settings['max_title_chars'] ),
                    'url'   => is_wp_error( $url ) ? null : $url,
                );
            }
        }

        // Terme courant = page actuelle → pas de lien (convention render_html / singulier).
        $chain[] = array(
            'label' => self::truncate( $term->name, $settings['max_title_chars'] ),
            'url'   => null,
        );

        return $chain;
    }

    /**
     * v3.54.0 (GEO-03): emet le JSON-LD BreadcrumbList pour un trail donne.
     * Factorise la sortie partagee entre pages singulieres et archives.
     *
     * @param array $trail Liste de crumbs { label, url }.
     * @return void
     */
    private static function echo_breadcrumb_jsonld( $trail ) {
        $items = array();
        foreach ( $trail as $i => $crumb ) {
            $item = array(
                '@type'    => 'ListItem',
                'position' => $i + 1,
                'name'     => $crumb['label'],
            );
            if ( ! empty( $crumb['url'] ) ) {
                $item['item'] = $crumb['url'];
            }
            $items[] = $item;
        }

        $jsonld = array(
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $items,
        );

        // v4.0.142 (SEO NEW-P1) : JSON_HEX_* bloque le break-out </script> (miroir schema-markup:819).
        echo '<script type="application/ld+json">' . wp_json_encode( $jsonld, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE ) . '</script>' . "\n";
    }

    /* ══════════════════════════════════════════════
     *  SHORTCODE [htsfree_breadcrumbs]
     * ══════════════════════════════════════════════ */

    public function shortcode_handler( $atts ) {
        $atts = shortcode_atts( array(
            'post_id' => null,
        ), $atts );

        return self::render_html( $atts['post_id'] ? (int) $atts['post_id'] : null );
    }

    /* ══════════════════════════════════════════════
     *  GUTENBERG BLOCK (Server-Side Rendered)
     * ══════════════════════════════════════════════ */

    public function register_block() {
        if ( ! function_exists( 'register_block_type' ) ) return;

        // Sans script d'editeur, le bloc existait cote serveur mais n'etait
        // propose dans AUCUN inserteur : personne ne pouvait l'ajouter, alors
        // que le readme le promet. Le script le declare a l'editeur.
        $hts_bloc_js = HTSFREE_PATH . 'admin/js/hts-breadcrumbs-block.js';
        $hts_poignee = '';
        if ( file_exists( $hts_bloc_js ) ) {
            $hts_poignee = 'htsfree-breadcrumbs-block';
            wp_register_script(
                $hts_poignee,
                HTSFREE_URL . 'admin/js/hts-breadcrumbs-block.js',
                array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-i18n' ),
                HTSFREE_VERSION,
                true
            );
            if ( function_exists( 'wp_set_script_translations' ) ) {
                wp_set_script_translations( $hts_poignee, 'hack-the-seo', HTSFREE_PATH . 'languages' );
            }
        }

        $hts_args = array(
            'render_callback' => array( $this, 'render_block' ),
            'attributes'      => array(),
        );
        if ( $hts_poignee ) {
            $hts_args['editor_script'] = $hts_poignee;
        }
        register_block_type( 'htsfree/breadcrumbs', $hts_args );
    }

    public function render_block( $attributes ) {
        return self::render_html();
    }

    /* ══════════════════════════════════════════════
     *  UTILITY
     * ══════════════════════════════════════════════ */

    private static function truncate( $text, $max = 50 ) {
        if ( mb_strlen( $text ) <= $max ) return $text;
        return mb_substr( $text, 0, $max - 1 ) . '…';
    }
}

/* ══════════════════════════════════════════════
 *  GLOBAL HELPER FUNCTION
 *  Usage in themes: <?php hts_breadcrumbs(); ?>
 * ══════════════════════════════════════════════ */

if ( ! function_exists( 'htsfree_breadcrumbs' ) ) {
    function htsfree_breadcrumbs( $post_id = null ) {
        // Custom kses set: keep the schema.org microdata attributes and the
        // <meta itemprop="position"> tags that wp_kses_post() would strip.
        $allowed = array(
            'nav'  => array( 'class' => true, 'aria-label' => true, 'style' => true ),
            'ol'   => array( 'class' => true, 'style' => true, 'itemscope' => true, 'itemtype' => true ),
            'li'   => array( 'class' => true, 'style' => true, 'itemprop' => true, 'itemscope' => true, 'itemtype' => true ),
            'a'    => array( 'class' => true, 'style' => true, 'href' => true, 'itemprop' => true ),
            'span' => array( 'class' => true, 'style' => true, 'itemprop' => true ),
            'meta' => array( 'itemprop' => true, 'content' => true ),
        );
        // list-style:none is part of the theme-independent inline styling but
        // is not in WP core's safe-CSS allowlist: allow it for this call only.
        $hts_bc_css = static function ( $props ) {
            $props[] = 'list-style';
            return $props;
        };
        add_filter( 'safe_style_css', $hts_bc_css );
        echo wp_kses( HTSFree_Breadcrumbs::render_html( $post_id ), $allowed );
        remove_filter( 'safe_style_css', $hts_bc_css );
    }
}

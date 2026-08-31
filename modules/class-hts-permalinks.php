<?php
/**
 * HTS Permalinks — Strip taxonomy base prefixes + auto 301.
 *
 * /category/X/ → /X/, /tag/X/ → /X/, /categorie-produit/X/ → /X/
 * Each controlled by a toggle in Reglages SEO. OFF by default.
 *
 * v3.5.3: Uses 'request' filter + DB lookup instead of add_rewrite_rule (which
 * doesn't work because WP's default %postname% rule matches first).
 *
 * @since 3.5.1
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class HTSFree_Permalinks {

    private static $instance = null;
    private $strip_category = false;
    private $strip_tag = false;
    private $strip_product_cat = false;

    public static function get_instance() {
        if ( null === self::$instance ) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        $this->strip_category    = get_option( 'htsfree_strip_category_base', '0' ) === '1';
        $this->strip_tag         = get_option( 'htsfree_strip_tag_base', '0' ) === '1';
        $this->strip_product_cat = get_option( 'htsfree_woo_strip_category_base', '0' ) === '1';

        if ( $this->strip_category || $this->strip_tag || $this->strip_product_cat ) {
            $this->register_hooks();
        }
    }

    private function register_hooks() {
        // URL output filters (strip /category/ etc. from rendered links)
        if ( $this->strip_category ) {
            add_filter( 'term_link', array( $this, 'filter_category' ), 10, 3 );
        }
        if ( $this->strip_tag ) {
            add_filter( 'term_link', array( $this, 'filter_tag' ), 10, 3 );
        }
        if ( $this->strip_product_cat && class_exists( 'WooCommerce' ) ) {
            add_filter( 'term_link', array( $this, 'filter_product_cat' ), 10, 3 );
        }

        // v3.5.3: Resolve clean URLs via request filter (replaces broken add_rewrite_rule)
        add_filter( 'request', array( $this, 'maybe_resolve_clean_url' ), 10, 1 );

        // Auto-301 from legacy /category/X/ URLs
        add_action( 'template_redirect', array( $this, 'maybe_redirect_legacy' ) );
    }

    /**
     * v3.5.3: Resolve clean URLs by intercepting WP query vars.
     * Runs AFTER URL parsing but BEFORE DB lookup. If the slug matches
     * a taxonomy term (and no post/page claims it), rewrite to taxonomy query.
     */
    public function maybe_resolve_clean_url( $query_vars ) {
        // Only care about single-slug lookups (name or pagename)
        $slug = '';
        if ( ! empty( $query_vars['name'] ) ) {
            $slug = $query_vars['name'];
        } elseif ( ! empty( $query_vars['pagename'] ) ) {
            $slug = $query_vars['pagename'];
        }
        if ( empty( $slug ) || strpos( $slug, '/' ) !== false ) return $query_vars;

        // ── v3.64.46 (FIX taxo custom, cas client « region ») ─────────────────
        // Le module ne doit JAMAIS interferer avec une taxonomie autre que
        // category / post_tag / product_cat. Deux protections :
        //
        // (1b) ROBUSTESSE — sous une structure /%category%/%postname%/, la regle
        // greedy de WP route /region/auvergne/ en category_name='region' +
        // name='auvergne'. Si 'region' est la BASE d'une taxo custom publique et
        // que 'auvergne' y existe comme terme : l'URL appartient explicitement a
        // cette taxo -> on resout VERS elle (200 garanti meme si ses rewrite
        // rules sont perimees — flush fait sans le theme, cache Seraphinite...).
        $ctx_base = '';
        if ( ! empty( $query_vars['category_name'] ) && strpos( $query_vars['category_name'], '/' ) === false ) {
            $ctx_base = (string) $query_vars['category_name'];
        }
        if ( $ctx_base !== '' ) {
            $custom_tax = $this->custom_tax_for_base( $ctx_base );
            if ( $custom_tax !== '' ) {
                $term = get_term_by( 'slug', $slug, $custom_tax );
                if ( $term && ! is_wp_error( $term ) && ! $this->slug_is_post_or_page( $slug ) ) {
                    $tax_obj = get_taxonomy( $custom_tax );
                    $qv      = ( $tax_obj && ! empty( $tax_obj->query_var ) ) ? $tax_obj->query_var : '';
                    unset( $query_vars['name'], $query_vars['pagename'], $query_vars['category_name'] );
                    if ( $qv ) {
                        $query_vars[ $qv ] = $slug;
                    } else {
                        $query_vars['taxonomy'] = $custom_tax;
                        $query_vars['term']     = $slug;
                    }
                    return $query_vars;
                }
                // Base d'une taxo custom mais terme inconnu : l'URL est dans le
                // namespace de cette taxo -> HTS s'efface totalement (pas de
                // reecriture category/tag/product_cat possible plus bas).
                return $query_vars;
            }
        }
        //
        // (1a) GARDE — si le slug correspond a un terme d'une taxonomie publique
        // custom, l'URL lui appartient (ou est ambigue) : HTS s'efface et ne
        // reecrit RIEN. Sans cette garde, un terme 'category' homonyme detournait
        // la page de la taxo custom (bug client /region/{slug}/ casse).
        if ( $this->slug_belongs_to_custom_taxonomy( $slug ) ) {
            return $query_vars;
        }
        // ──────────────────────────────────────────────────────────────────────

        // Category
        if ( $this->strip_category ) {
            $term = get_term_by( 'slug', $slug, 'category' );
            if ( $term && ! is_wp_error( $term ) && ! $this->slug_is_post_or_page( $slug ) ) {
                unset( $query_vars['name'], $query_vars['pagename'] );
                $query_vars['category_name'] = $slug;
                return $query_vars;
            }
        }

        // Tag
        if ( $this->strip_tag ) {
            $term = get_term_by( 'slug', $slug, 'post_tag' );
            if ( $term && ! is_wp_error( $term ) && ! $this->slug_is_post_or_page( $slug ) ) {
                unset( $query_vars['name'], $query_vars['pagename'] );
                $query_vars['tag'] = $slug;
                return $query_vars;
            }
        }

        // Product category (WooCommerce)
        if ( $this->strip_product_cat && taxonomy_exists( 'product_cat' ) ) {
            $term = get_term_by( 'slug', $slug, 'product_cat' );
            if ( $term && ! is_wp_error( $term ) && ! $this->slug_is_post_or_page( $slug ) ) {
                unset( $query_vars['name'], $query_vars['pagename'] );
                $query_vars['product_cat'] = $slug;
                return $query_vars;
            }
        }

        return $query_vars;
    }

    /**
     * v3.64.46 — Liste des taxonomies publiques CUSTOM (toutes les taxos
     * publiques enregistrees SAUF category / post_tag / product_cat), moins
     * celles explicitement exclues via le filtre support.
     *
     * @return array slugs de taxonomies, ex. array( 'region' ).
     */
    private function public_custom_taxonomies() {
        static $cache = null;
        if ( null !== $cache ) return $cache;
        $all = get_taxonomies( array( 'public' => true ), 'names' );
        unset( $all['category'], $all['post_tag'], $all['product_cat'] );

        /**
         * Filter: taxonomies que le module permaliens doit IGNORER totalement
         * (soupape support si un cas tordu persiste). Defaut : vide — toutes
         * les taxos custom sont deja epargnees par les gardes v3.64.46.
         *
         * @since 3.64.46
         * @param array $excluded Slugs de taxonomies a exclure du module.
         */
        $excluded = (array) apply_filters( 'htsfree_permalinks_excluded_taxonomies', array() );
        foreach ( $excluded as $ex ) unset( $all[ $ex ] );

        $cache = array_values( $all );
        return $cache;
    }

    /**
     * v3.64.46 — La taxo custom publique dont la base rewrite correspond a ce
     * segment d'URL ('' si aucune). Ex. 'region' -> taxo `region`.
     */
    private function custom_tax_for_base( $base ) {
        $base = trim( (string) $base, '/' );
        if ( $base === '' ) return '';
        foreach ( $this->public_custom_taxonomies() as $tax ) {
            $obj = get_taxonomy( $tax );
            if ( ! $obj ) continue;
            $rw = is_array( $obj->rewrite ) ? trim( (string) ( $obj->rewrite['slug'] ?? '' ), '/' ) : '';
            if ( $rw === '' ) $rw = $tax;
            // La base peut etre multi-segment (ex. 'coachs/region') : comparer au dernier segment aussi.
            if ( $rw === $base || basename( $rw ) === $base ) return $tax;
        }
        return '';
    }

    /**
     * v3.64.46 — True si le slug existe comme terme d'une taxo publique custom
     * (l'URL lui appartient ou est ambigue -> le module s'efface).
     */
    private function slug_belongs_to_custom_taxonomy( $slug ) {
        foreach ( $this->public_custom_taxonomies() as $tax ) {
            $term = get_term_by( 'slug', $slug, $tax );
            if ( $term && ! is_wp_error( $term ) ) return true;
        }
        return false;
    }

    /**
     * Check if slug is taken by a published post or page (conflict guard).
     */
    private function slug_is_post_or_page( $slug ) {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check on the core posts table; the slug value is bound via $wpdb->prepare(), and this ad-hoc redirect guard runs per-request and is not cacheable.
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' AND post_type IN ('post','page') LIMIT 1",
            $slug
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    // ── Term link filters (strip base from rendered URLs) ──

    public function filter_category( $url, $term, $taxonomy ) {
        if ( $taxonomy !== 'category' ) return $url;
        $base = get_option( 'category_base' ) ?: 'category';
        return $this->strip_base( $url, $base );
    }

    public function filter_tag( $url, $term, $taxonomy ) {
        if ( $taxonomy !== 'post_tag' ) return $url;
        $base = get_option( 'tag_base' ) ?: 'tag';
        return $this->strip_base( $url, $base );
    }

    public function filter_product_cat( $url, $term, $taxonomy ) {
        if ( $taxonomy !== 'product_cat' ) return $url;
        $wc = function_exists( 'wc_get_permalink_structure' ) ? wc_get_permalink_structure() : array();
        $base = ! empty( $wc['category_base'] ) ? trim( $wc['category_base'], '/' ) : 'product-category';
        if ( strpos( $url, '/' . $base . '/' ) === false ) {
            $alts = array( 'categorie-produit', 'product-category', 'categoria-prodotto', 'produktkategorie' );
            foreach ( $alts as $alt ) {
                if ( strpos( $url, '/' . $alt . '/' ) !== false ) { $base = $alt; break; }
            }
        }
        return $this->strip_base( $url, $base );
    }

    private function strip_base( $url, $base ) {
        if ( empty( $base ) ) return $url;
        $home = trailingslashit( home_url( '/' ) );
        $pattern = '#^(' . preg_quote( $home, '#' ) . ')' . preg_quote( $base, '#' ) . '/#';
        $clean = preg_replace( $pattern, '$1', $url, 1 );

        // v3.64.46 — collision avec une taxo custom : l'URL strippee /slug/ ne
        // resoudra plus en categorie (la taxo custom gagne a la resolution).
        // On garde alors le lien NON strippe pour ne jamais rendre un lien mort.
        if ( $clean !== $url ) {
            // v1.0.15 — termes ENFANTS (sous-categorie, categorie produit
            // imbriquee) : le chemin strippe est multi-segment
            // (/vetements/robes/) et maybe_resolve_clean_url() n'accepte qu'un
            // seul segment (voir la garde strpos( $slug, '/' )) : l'URL
            // strippee serait une 404. On garde le lien d'origine, qui reste
            // servi en 200 par WordPress.
            $rel = trim( (string) substr( (string) $clean, strlen( $home ) ), '/' );
            if ( strpos( $rel, '/' ) !== false ) {
                return $url;
            }

            $last = basename( untrailingslashit( (string) $clean ) );
            if ( $last !== '' && $this->slug_belongs_to_custom_taxonomy( $last ) ) {
                return $url;
            }
        }
        return $clean;
    }

    // ── Legacy 301 redirects ──

    public function maybe_redirect_legacy() {
        if ( is_admin() || wp_doing_ajax() ) return;

        // v3.64.46 — ceinture + bretelles : si la page courante est l'archive
        // d'une taxonomie custom (toute is_tax SAUF product_cat), le module ne
        // touche a RIEN. Les gardes is_category/is_tag/is_tax('product_cat')
        // ci-dessous le couvrent deja en principe ; ce return explicite garantit
        // qu'aucune evolution future ne pourra re-aspirer une taxo client.
        if ( is_tax() && ! is_tax( 'product_cat' ) ) return;

        // v3.64.33 (P0-1) — Ne JAMAIS rediriger sur un simple match regex de l'URI brute.
        // WordPress a déjà résolu la requête : on ne 301 QUE si la page courante est
        // réellement l'archive de la bonne taxonomie (is_category / is_tag / is_tax),
        // que le terme capturé existe, et que la cible « propre » ne collisionne pas avec
        // un post/page. Sinon : une taxo custom, un CPT ou une page 200 partageant la base
        // (ou une 404) se faisait aspirer par un 301 vers une URL qui n'existe pas.
        $uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );

        if ( $this->strip_category && is_category() ) {
            $base = get_option( 'category_base' ) ?: 'category';
            if ( preg_match( '#^/' . preg_quote( $base, '#' ) . '/(.+?)(/page/\d+/?)?$#', $uri, $m ) ) {
                $this->redirect_legacy_term( $m[1], 'category', ( $m[2] ?? '' ) );
            }
        }
        if ( $this->strip_tag && is_tag() ) {
            $base = get_option( 'tag_base' ) ?: 'tag';
            if ( preg_match( '#^/' . preg_quote( $base, '#' ) . '/(.+?)/?$#', $uri, $m ) ) {
                $this->redirect_legacy_term( $m[1], 'post_tag', '' );
            }
        }
        if ( $this->strip_product_cat && class_exists( 'WooCommerce' ) && is_tax( 'product_cat' ) ) {
            $wc = function_exists( 'wc_get_permalink_structure' ) ? wc_get_permalink_structure() : array();
            $base = ! empty( $wc['category_base'] ) ? trim( $wc['category_base'], '/' ) : 'product-category';
            $bases = array_unique( array( $base, 'categorie-produit', 'product-category' ) );
            foreach ( $bases as $b ) {
                if ( preg_match( '#^/' . preg_quote( $b, '#' ) . '/(.+?)/?$#', $uri, $m ) ) {
                    $this->redirect_legacy_term( $m[1], 'product_cat', '' );
                    break;
                }
            }
        }
    }

    /**
     * v3.64.33 (P0-1) — Émet le 301 legacy→propre UNIQUEMENT si toutes les gardes passent :
     *  (a) le dernier segment du chemin est un terme EXISTANT de la bonne taxonomie ;
     *  (b) la cible « propre » n'est pas déjà réclamée par un post/page publié (collision) ;
     *  puis logge la règle (origine « HTS Permaliens ») pour qu'elle soit visible du client.
     * Toute garde qui échoue = on NE redirige PAS (la page courante reste servie en 200).
     */
    private function redirect_legacy_term( $path, $taxonomy, $suffix ) {
        $path = trim( (string) $path, '/' );
        if ( $path === '' ) return;

        // v1.0.15 — chemin MULTI-SEGMENT (sous-categorie, categorie produit
        // imbriquee) : la cible « propre » /parent/enfant/ n'est pas resolue par
        // maybe_resolve_clean_url() (qui n'accepte qu'un seul segment), donc ce
        // 301 pointerait vers une 404. On ne redirige pas : l'URL d'origine
        // /base/parent/enfant/ reste servie en 200.
        if ( strpos( $path, '/' ) !== false ) return;

        // Dernier segment = slug du terme (gère les catégories produit imbriquées).
        $parts = explode( '/', $path );
        $slug  = end( $parts );

        // (a) Le terme doit exister dans CETTE taxonomie.
        $term = get_term_by( 'slug', $slug, $taxonomy );
        if ( ! $term || is_wp_error( $term ) ) return;

        // (b) La cible « propre » ne doit pas entrer en collision avec un post/page.
        if ( $this->slug_is_post_or_page( $slug ) ) return;

        // (c) v3.64.46 — ni avec un terme de taxonomie custom : la garde de
        // resolution refuse desormais de servir /slug/ comme categorie dans ce
        // cas (la taxo custom gagne), donc 301 vers /slug/ = 404 garanti. On ne
        // redirige pas : /category/slug/ reste servie en 200 (chemin propre).
        if ( $this->slug_belongs_to_custom_taxonomy( $slug ) ) return;

        $source = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
        $target = home_url( '/' . $path . '/' . $suffix );

        // Log visible (le client doit pouvoir VOIR la règle 301 émise par HTS).
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
                /* translators: 1: source URL, 2: target URL. */
                sprintf( __( 'HTS Permalinks: 301 %1$s → %2$s', 'hack-the-seo' ), esc_url_raw( $source ), esc_url_raw( $target ) ),
                'info',
                'permalinks'
            );
        }

        wp_safe_redirect( $target, 301 );
        exit;
    }

    // ── Flush helpers ──

    public static function schedule_flush() {
        update_option( 'htsfree_permalinks_flush_needed', '1' );
        if ( function_exists( 'rocket_clean_domain' ) ) rocket_clean_domain();
        if ( function_exists( 'wp_cache_clear_cache' ) ) wp_cache_clear_cache();
        if ( function_exists( 'w3tc_flush_all' ) ) w3tc_flush_all();
    }

    public static function maybe_flush() {
        if ( get_option( 'htsfree_permalinks_flush_needed' ) === '1' ) {
            // Flush DUR. flush_rewrite_rules( false ) ne regenere que l'option
            // rewrite_rules et n'ecrit JAMAIS le bloc « # BEGIN WordPress » du
            // .htaccess : sous Apache, tout le site restait en 404 jusqu'a un
            // passage manuel par Reglages > Permaliens. Ce repli n'en etait
            // donc pas un.
            flush_rewrite_rules( true );
            delete_option( 'htsfree_permalinks_flush_needed' );
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( __( 'Permalinks: rewrite rules flushed', 'hack-the-seo' ), 'info', 'permalinks' );
            }
        }
    }
}

HTSFree_Permalinks::get_instance();
add_action( 'init', array( 'HTSFree_Permalinks', 'maybe_flush' ), 99 );

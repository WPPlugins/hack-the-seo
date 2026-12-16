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
    private $strip_product = false;

    /** v1.1.19 — Adresses courtes deja prises (slug => occupant), chargees une fois par requete. */
    private static $occupants = null;
    /** v1.1.19 — Decision par slug (true = /slug/ libre pour la fiche). */
    private static $libres = array();
    /** v1.1.19 — Base simple des fiches produit, calculee une fois par requete. */
    private static $base_fiche = null;

    public static function get_instance() {
        if ( null === self::$instance ) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        $this->strip_category    = get_option( 'htsfree_strip_category_base', '0' ) === '1';
        $this->strip_tag         = get_option( 'htsfree_strip_tag_base', '0' ) === '1';
        $this->strip_product_cat = get_option( 'htsfree_woo_strip_category_base', '0' ) === '1';
        $this->strip_product     = get_option( 'htsfree_woo_strip_product_base', '0' ) === '1';

        if ( $this->strip_category || $this->strip_tag || $this->strip_product_cat || $this->strip_product ) {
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

        // v1.1.19 — Fiches produit sans /product/ (option eteinte par defaut).
        if ( $this->strip_product && class_exists( 'WooCommerce' ) ) {
            add_filter( 'post_type_link', array( $this, 'filter_product_link' ), 20, 2 );
            add_filter( 'request', array( $this, 'resoudre_fiche_courte' ), 11, 1 );
            add_action( 'template_redirect', array( $this, 'rediriger_ancienne_fiche' ), 5 );
        }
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
        return $this->garder_si_occupe( $url, $this->strip_base( $url, $base ), 'category' );
    }

    public function filter_tag( $url, $term, $taxonomy ) {
        if ( $taxonomy !== 'post_tag' ) return $url;
        $base = get_option( 'tag_base' ) ?: 'tag';
        return $this->garder_si_occupe( $url, $this->strip_base( $url, $base ), 'post_tag' );
    }

    /**
     * v1.1.19 (report du payant 4.1.314, lot 1e) — l'adresse courte /slug/ n'est donnee au terme
     * que si c'est bien lui que le site y sert. maybe_resolve_clean_url() cede /slug/ a un
     * article ou une page publie, puis sert dans l'ordre categorie, etiquette, categorie produit.
     * Mesure : la categorie produit « Promo » pointait vers la PAGE Promo, et la categorie
     * produit « uncategorized » vers la categorie de blog de meme nom. Le lien garde alors sa base.
     */
    private function garder_si_occupe( $url, $clean, $taxonomy ) {
        if ( $clean === $url ) {
            return $url;
        }
        $slug = basename( untrailingslashit( (string) $clean ) );
        return $this->court_occupe( rawurldecode( $slug ), $taxonomy ) ? $url : $clean;
    }

    private function court_occupe( $slug, $taxonomy ) {
        static $cache = array();
        $cle = $taxonomy . '|' . $slug;
        if ( isset( $cache[ $cle ] ) ) {
            return $cache[ $cle ];
        }
        $occupe = $this->slug_is_post_or_page( $slug );
        if ( ! $occupe && 'category' !== $taxonomy && $this->strip_category ) {
            $occupe = (bool) get_term_by( 'slug', $slug, 'category' );
        }
        if ( ! $occupe && 'product_cat' === $taxonomy && $this->strip_tag ) {
            $occupe = (bool) get_term_by( 'slug', $slug, 'post_tag' );
        }
        $cache[ $cle ] = $occupe;
        return $occupe;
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
        return $this->garder_si_occupe( $url, $this->strip_base( $url, $base ), 'product_cat' );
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

    // ── v1.1.19 : fiches produit sans /product/ ──

    /**
     * Base « simple » des fiches produit (« product », « produit », « shop »...) : un seul
     * segment, sans variable. '' quand l'option ne peut rien faire : WooCommerce absent,
     * permaliens « simples », ou base composee (/boutique/%product_cat%/...).
     *
     * @return string
     */
    public static function base_fiche_simple() {
        if ( null !== self::$base_fiche ) {
            return self::$base_fiche;
        }
        self::$base_fiche = '';
        if ( ! function_exists( 'wc_get_permalink_structure' ) || '' === (string) get_option( 'permalink_structure' ) ) {
            return self::$base_fiche;
        }
        $wc   = wc_get_permalink_structure();
        $base = trim( (string) ( isset( $wc['product_rewrite_slug'] ) ? $wc['product_rewrite_slug'] : '' ), '/' );
        if ( '' !== $base && false === strpos( $base, '%' ) && false === strpos( $base, '/' ) ) {
            self::$base_fiche = $base;
        }
        return self::$base_fiche;
    }

    /** Oublie les decisions de la requete (apres un changement de reglage). */
    public static function vider_caches() {
        self::$occupants  = null;
        self::$libres     = array();
        self::$base_fiche = null;
    }

    /**
     * Ce qui occupe DEJA l'adresse courte /slug/ : '' si elle est libre, sinon un tableau
     * array( 'type' => page|post|category|post_tag|product_cat|route, 'nom' => ... ).
     * Une fiche dont l'adresse courte est prise garde /product/ : on ne sert jamais deux
     * contenus a la meme adresse.
     *
     * @param string $slug post_name de la fiche.
     * @return array|string
     */
    public static function occupant_adresse_courte( $slug ) {
        $slug = (string) $slug;
        if ( '' === $slug ) {
            return array( 'type' => 'route', 'nom' => '' );
        }
        $occupants = self::occupants_connus();
        if ( isset( $occupants[ $slug ] ) ) {
            return $occupants[ $slug ];
        }
        if ( self::route_reservee( $slug ) ) {
            return array( 'type' => 'route', 'nom' => '/' . $slug . '/' );
        }
        return '';
    }

    /**
     * Pages et articles publies, et termes servis a la racine, qui portent le slug d'une
     * fiche produit publiee. Deux requetes par chargement de page, quel que soit le nombre
     * de fiches affichees.
     *
     * @return array slug => array( 'type', 'nom' )
     */
    private static function occupants_connus() {
        if ( null !== self::$occupants ) {
            return self::$occupants;
        }
        global $wpdb;
        $occupants = array();
        $structure = trailingslashit( (string) get_option( 'permalink_structure' ) );

        // Une page de premier niveau est toujours a /slug/ ; un article seulement sous /%postname%/.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core tables, fixed SQL without user input. Result cached for the request in self::$occupants.
        if ( '/%postname%/' === $structure ) {
            $rows = $wpdb->get_results(
                "SELECT p.post_name, p.post_type, p.post_title FROM {$wpdb->posts} p
                 WHERE p.post_status = 'publish' AND ( ( p.post_type = 'page' AND p.post_parent = 0 ) OR p.post_type = 'post' )
                 AND p.post_name IN ( SELECT q.post_name FROM {$wpdb->posts} q WHERE q.post_type = 'product' AND q.post_status = 'publish' )",
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                "SELECT p.post_name, p.post_type, p.post_title FROM {$wpdb->posts} p
                 WHERE p.post_status = 'publish' AND p.post_type = 'page' AND p.post_parent = 0
                 AND p.post_name IN ( SELECT q.post_name FROM {$wpdb->posts} q WHERE q.post_type = 'product' AND q.post_status = 'publish' )",
                ARRAY_A
            );
        }
        foreach ( (array) $rows as $r ) {
            $occupants[ (string) $r['post_name'] ] = array( 'type' => (string) $r['post_type'], 'nom' => (string) $r['post_title'] );
        }

        // Termes servis a /slug/ : categorie de blog (retrait de /category/ ou structure en
        // %category%), etiquette et categorie produit quand leur prefixe est retire. Seuls
        // les termes de premier niveau : un terme enfant garde son chemin complet.
        $taxos = array();
        if ( get_option( 'htsfree_strip_category_base', '0' ) === '1' || 0 === strpos( $structure, '/%category%' ) ) {
            $taxos[] = 'category';
        }
        if ( get_option( 'htsfree_strip_tag_base', '0' ) === '1' ) {
            $taxos[] = 'post_tag';
        }
        if ( get_option( 'htsfree_woo_strip_category_base', '0' ) === '1' ) {
            $taxos[] = 'product_cat';
        }
        if ( $taxos ) {
            // Trois taxonomies au plus : trois marqueurs fixes (la premiere repetee au besoin).
            $taxos = array_pad( $taxos, 3, $taxos[0] );
            $rows  = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT t.slug, tt.taxonomy, t.name FROM {$wpdb->terms} t
                     INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
                     WHERE tt.taxonomy IN ( %s, %s, %s ) AND tt.parent = 0
                     AND t.slug IN ( SELECT q.post_name FROM {$wpdb->posts} q WHERE q.post_type = 'product' AND q.post_status = 'publish' )",
                    $taxos[0],
                    $taxos[1],
                    $taxos[2]
                ),
                ARRAY_A
            );
            foreach ( (array) $rows as $r ) {
                if ( ! isset( $occupants[ (string) $r['slug'] ] ) ) {
                    $occupants[ (string) $r['slug'] ] = array( 'type' => (string) $r['taxonomy'], 'nom' => (string) $r['name'] );
                }
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        self::$occupants = $occupants;
        return self::$occupants;
    }

    /**
     * Rejoue la lecture des regles de WordPress (WP::parse_request) sur « slug » : true
     * quand une vraie route autre que la voie de repli (article, page, categorie) sert
     * deja /slug/ (flux, plan de site, API, extension...).
     *
     * @param string $slug
     * @return bool
     */
    private static function route_reservee( $slug ) {
        global $wp_rewrite;
        $regles = $wp_rewrite ? $wp_rewrite->wp_rewrite_rules() : array();
        if ( empty( $regles ) || ! is_array( $regles ) ) {
            return false;
        }
        $repli = array( 'name', 'pagename', 'category_name', 'page', 'paged', 'cpage' );
        foreach ( $regles as $motif => $requete ) {
            $trouve = array();
            if ( ! preg_match( '#^' . $motif . '#', $slug, $trouve ) && ! preg_match( '#^' . $motif . '#', urldecode( $slug ), $trouve ) ) {
                continue;
            }
            // Regle de page « verbeuse » : WordPress passe a la suivante si la page n'existe pas.
            $num = array();
            if ( $wp_rewrite->use_verbose_page_rules && preg_match( '/pagename=\$matches\[([0-9]+)\]/', $requete, $num ) ) {
                if ( ! isset( $trouve[ $num[1] ] ) || ! get_page_by_path( $trouve[ $num[1] ] ) ) {
                    continue;
                }
            }
            $requete = preg_replace( '!^.+\?!', '', $requete );
            $vars    = array();
            parse_str( WP_MatchesMapRegex::apply( $requete, $trouve ), $vars );
            foreach ( array_keys( $vars ) as $cle ) {
                if ( ! in_array( $cle, $repli, true ) ) {
                    return true;
                }
            }
            return false;
        }
        return false;
    }

    /** True si la fiche de ce slug peut prendre l'adresse courte /slug/. */
    public static function adresse_fiche_libre( $slug ) {
        $slug = (string) $slug;
        if ( ! isset( self::$libres[ $slug ] ) ) {
            self::$libres[ $slug ] = ( '' === self::occupant_adresse_courte( $slug ) );
        }
        return self::$libres[ $slug ];
    }

    /**
     * Adresse courte d'une fiche (https://site/slug/), ou '' si elle garde /base/ :
     * base composee, fiche non publiee, adresse deja prise, ou lien de forme inattendue.
     *
     * @param WP_Post $post
     * @param string  $url  Adresse WooCommerce d'origine.
     * @return string
     */
    public static function lien_court( $post, $url ) {
        if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || 'publish' !== $post->post_status || '' === (string) $post->post_name ) {
            return '';
        }
        $base = self::base_fiche_simple();
        if ( '' === $base ) {
            return '';
        }
        $home    = trailingslashit( home_url( '/' ) );
        $prefixe = $home . $base . '/';
        if ( 0 !== strpos( (string) $url, $prefixe ) ) {
            return '';
        }
        $reste = (string) substr( (string) $url, strlen( $prefixe ) );
        if ( trim( $reste, '/' ) !== (string) $post->post_name || ! self::adresse_fiche_libre( $post->post_name ) ) {
            return '';
        }
        return $home . $reste;
    }

    public function filter_product_link( $url, $post ) {
        $court = self::lien_court( $post, $url );
        return '' !== $court ? $court : $url;
    }

    /**
     * Sert /slug/ a la fiche produit quand WordPress n'y a trouve que sa voie de repli
     * (article ou page introuvable). Jamais quand une vraie route ou un contenu publie
     * tient deja cette adresse : les memes gardes que pour le lien.
     */
    public function resoudre_fiche_courte( $query_vars ) {
        global $wp;
        $chemin = ( $wp instanceof WP ) ? trim( (string) $wp->request, '/' ) : '';
        if ( '' === $chemin || false !== strpos( $chemin, '/' ) || '' === self::base_fiche_simple() ) {
            return $query_vars;
        }
        foreach ( array_keys( (array) $query_vars ) as $cle ) {
            if ( ! in_array( $cle, array( 'name', 'pagename', 'category_name', 'page', 'paged', 'cpage', 'error' ), true ) ) {
                return $query_vars;
            }
        }
        $fiche = get_page_by_path( $chemin, OBJECT, 'product' );
        if ( ! $fiche instanceof WP_Post || 'publish' !== $fiche->post_status || ! self::adresse_fiche_libre( $fiche->post_name ) ) {
            return $query_vars;
        }
        return array(
            'product'   => $fiche->post_name,
            'post_type' => 'product',
            'name'      => $fiche->post_name,
        );
    }

    /**
     * 301 de l'ancienne adresse /product/slug/ vers /slug/, parametres gardes (variations,
     * suivi). Rien si la fiche garde /product/ : pas de boucle possible.
     */
    public function rediriger_ancienne_fiche() {
        if ( is_admin() || wp_doing_ajax() || is_preview() || ! is_singular( 'product' ) ) {
            return;
        }
        $fiche = get_queried_object();
        $base  = self::base_fiche_simple();
        if ( ! $fiche instanceof WP_Post || '' === $base ) {
            return;
        }
        $uri     = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
        $demande = (string) wp_parse_url( $uri, PHP_URL_PATH );
        $racine  = trailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
        $ancien  = $racine . $base . '/' . $fiche->post_name;
        if ( strtolower( rawurldecode( untrailingslashit( $demande ) ) ) !== strtolower( rawurldecode( $ancien ) ) ) {
            return;
        }
        $cible = get_permalink( $fiche );
        if ( ! $cible || untrailingslashit( (string) wp_parse_url( $cible, PHP_URL_PATH ) ) === untrailingslashit( $demande ) ) {
            return;
        }
        $params = (string) wp_parse_url( $uri, PHP_URL_QUERY );
        if ( '' !== $params ) {
            $cible .= ( false === strpos( $cible, '?' ) ? '?' : '&' ) . $params;
        }
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
                /* translators: 1: source URL, 2: target URL. */
                sprintf( __( 'HTS Permalinks: 301 %1$s → %2$s', 'hack-the-seo' ), esc_url_raw( $demande ), esc_url_raw( $cible ) ),
                'info',
                'permalinks'
            );
        }
        wp_safe_redirect( $cible, 301 );
        exit;
    }

    /**
     * Relevé AVANT / vérification APRÈS, lance a l'activation de l'option : fiches qui passent
     * a l'adresse courte, fiches qui gardent /product/ (et pourquoi), puis controle reel de
     * quelques fiches par le reseau. Si une fiche ne repond pas 200, ou si son ancienne
     * adresse ne redirige pas vers la nouvelle, l'option est ETEINTE aussitot (retour arriere).
     *
     * @param bool $par_le_reseau Faire le controle HTTP.
     * @return array Rapport (aussi enregistre dans htsfree_fiches_courtes_rapport).
     */
    public static function verifier_fiches_courtes( $par_le_reseau = true ) {
        global $wpdb;
        self::vider_caches();
        // Grand catalogue : le releve rejoue les regles de reecriture pour chaque fiche.
        if ( function_exists( 'wc_set_time_limit' ) ) {
            wc_set_time_limit( 120 );
        }
        $base    = self::base_fiche_simple();
        $rapport = array(
            'date'    => time(),
            'base'    => $base,
            'total'   => 0,
            'courtes' => 0,
            'gardees' => 0,
            'exemples_gardees' => array(),
            'controles' => array(),
            'etat'    => 'ok',
        );
        if ( '' === $base ) {
            $rapport['etat'] = 'base_composee';
            update_option( 'htsfree_fiches_courtes_rapport', $rapport, false );
            return $rapport;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off check run when the admin turns the option on; core table, no user input.
        $fiches = $wpdb->get_results( "SELECT ID, post_name, post_title FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' ORDER BY ID", ARRAY_A );
        $home   = trailingslashit( home_url( '/' ) );
        $a_tester = array();
        foreach ( (array) $fiches as $f ) {
            $rapport['total']++;
            $occupant = self::occupant_adresse_courte( $f['post_name'] );
            if ( '' !== $occupant ) {
                $rapport['gardees']++;
                if ( count( $rapport['exemples_gardees'] ) < 20 ) {
                    $rapport['exemples_gardees'][] = array( 'fiche' => (string) $f['post_title'], 'slug' => (string) $f['post_name'], 'type' => $occupant['type'], 'nom' => $occupant['nom'] );
                }
                continue;
            }
            $rapport['courtes']++;
            if ( count( $a_tester ) < 5 ) {
                $a_tester[] = $f;
            }
        }

        if ( $par_le_reseau && $a_tester ) {
            $args = array(
                'timeout'             => 10, // une fiche WooCommerce non cachee peut prendre 3-4 s sur un mutualise
                'redirection'         => 0,
                'limit_response_size' => 4096,
                // Meme reglage que les controles internes de WordPress (Sante du site) : filtre du coeur.
                'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, applied exactly like core's own loopback requests.
            );
            $reseau = false;
            foreach ( $a_tester as $f ) {
                $nouvelle = user_trailingslashit( $home . $f['post_name'], 'single' );
                $ancienne = user_trailingslashit( $home . $base . '/' . $f['post_name'], 'single' );
                foreach ( array( array( $nouvelle, 200, '' ), array( $ancienne, 301, $nouvelle ) ) as $cas ) {
                    $r    = wp_remote_get( $cas[0], $args );
                    if ( is_wp_error( $r ) && ! $reseau ) {
                        // Le site ne peut pas s'ouvrir lui-meme (pare-feu, authentification) : inutile
                        // d'attendre les autres delais, le rapport le dira au client.
                        $rapport['controles'][] = array( 'url' => $cas[0], 'attendu' => $cas[1], 'code' => 0, 'ok' => false );
                        break 2;
                    }
                    $code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
                    $ok   = ( $code === $cas[1] );
                    if ( $ok && '' !== $cas[2] ) {
                        $vers = (string) wp_remote_retrieve_header( $r, 'location' );
                        $ok   = ( untrailingslashit( (string) wp_parse_url( $vers, PHP_URL_PATH ) ) === untrailingslashit( (string) wp_parse_url( $cas[2], PHP_URL_PATH ) ) );
                    }
                    if ( $code > 0 ) {
                        $reseau = true;
                    }
                    $rapport['controles'][] = array( 'url' => $cas[0], 'attendu' => $cas[1], 'code' => $code, 'ok' => $ok );
                }
            }
            if ( ! $reseau ) {
                $rapport['etat'] = 'non_verifie';
            } else {
                foreach ( $rapport['controles'] as $c ) {
                    if ( $c['code'] > 0 && ! $c['ok'] ) {
                        $rapport['etat'] = 'annule';
                        update_option( 'htsfree_woo_strip_product_base', '0' );
                        self::vider_caches();
                        if ( function_exists( 'htsfree_add_log' ) ) {
                            /* translators: 1: tested URL, 2: HTTP status code. */
                            htsfree_add_log( sprintf( __( 'Short product URLs turned back off: %1$s answered %2$d.', 'hack-the-seo' ), esc_url_raw( $c['url'] ), (int) $c['code'] ), 'warning', 'permalinks' );
                        }
                        break;
                    }
                }
            }
        }
        update_option( 'htsfree_fiches_courtes_rapport', $rapport, false );
        return $rapport;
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

        // (b2) v1.1.19 — ni avec un terme servi avant lui a /slug/ (categorie, puis etiquette) :
        // la 301 menerait a cet autre terme.
        if ( $this->court_occupe( $slug, $taxonomy ) ) return;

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
        // v1.1.24 : one attempt per cache extension (LiteSpeed too); an error in one does not stop the others.
        $purgeurs = array(
            function () { if ( function_exists( 'rocket_clean_domain' ) ) rocket_clean_domain(); },
            function () { if ( function_exists( 'wp_cache_clear_cache' ) ) wp_cache_clear_cache(); },
            function () { if ( function_exists( 'w3tc_flush_all' ) ) w3tc_flush_all(); },
            function () { do_action( 'litespeed_purge_all' ); }, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own public hook.
        );
        foreach ( $purgeurs as $purgeur ) {
            try {
                $purgeur();
            } catch ( \Throwable $e ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( 'Cache purge error: ' . $e->getMessage(), 'warning', 'permalinks' );
                }
            }
        }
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

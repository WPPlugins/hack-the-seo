<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Meta Tags — Full SEO Meta Takeover
 *
 * Gère TOUS les meta tags SEO :
 *   - <title>           → document_title_parts filter
 *   - meta description  → wp_head injection
 *   - Open Graph        → og:title, og:description, og:url, og:type, og:image, og:locale, og:site_name
 *   - Twitter Cards     → twitter:card, twitter:title, twitter:description, twitter:image
 *   - Alt text          → Auto-fill missing alt from filename/title/focus keyword
 *
 * Cascade de lecture :
 *   1. HTS meta (_hts_meta_title, _hts_meta_description)
 *   2. Competitor meta (rank_math_title, _yoast_wpseo_title, etc.)
 *   3. Auto-generated from post title + excerpt
 *
 * Variable resolution:
 *   %title%, %sep%, %sitename%, %page%, %excerpt%, %category%, %tag%, %date%
 *   %%title%%, %%sep%%, %%sitename%% (Yoast format)
 *
 * @since 3.3.0
 */

class HTSFree_Meta_Tags {

    /** @var string Separator for title */
    private $sep = '—';

    /** @var bool Le buffer wp_head doit-il retirer le JSON-LD concurrent ? (FR-9) */
    private $buffer_strip_jsonld = false;

    /** Niveau ob_* du buffer OG ouvert par start_og_cleanup_buffer(). 0 = aucun. */
    private $og_buffer_level = 0;

    /** Option SSOT du mode coexistence : array( module => 'hts'|'concurrent' ). */
    const OPTION_COEXISTENCE = 'htsfree_coexistence';

    /* ═══════════════════════════════════════════════════════════════
     *  FR-9 / D10 — MODE COEXISTENCE « HTS S'EFFACE »
     *
     *  Politique par défaut (matrice CDC § 4.2a) :
     *    - Sans concurrent  : HTS émet tout (sauf IndexNow, opt-in ailleurs).
     *    - Avec concurrent  : HTS s'efface MODULE PAR MODULE sur les sorties
     *                         front déjà gérées par le concurrent. HTS n'émet
     *                         pas de doublon et n'éteint JAMAIS le concurrent.
     *                         Le scoring, la cannibalisation et les bots IA
     *                         restent actifs (aucune sortie front).
     *  Surchargeable par l'utilisateur, module par module, via l'écran de
     *  recouvrements (admin/partials/coexistence.php).
     * ═══════════════════════════════════════════════════════════════ */

    /** Sorties front susceptibles d'entrer en recouvrement avec un concurrent. */
    public static function coexistence_modules() {
        return array( 'meta_tags', 'sitemap', 'canonical', 'schema', 'breadcrumbs', 'robots', 'hreflang' );
    }

    /**
     * Concurrents SEO généralistes actifs (title, description, OG, canonical,
     * schema, robots). Détection historique — cf. FR-10.
     * Jetpack n'y figure pas : il n'émet que des OG, traités comme un doublon
     * de thème lorsque HTS gère les metas.
     *
     * @return array slug => nom affichable
     */
    public static function detect_seo_competitors() {
        $found = array();
        if ( class_exists( 'RankMath' ) || function_exists( 'rank_math' ) ) $found['rank-math'] = 'Rank Math';
        if ( defined( 'WPSEO_VERSION' ) )                                   $found['yoast']     = 'Yoast SEO';
        if ( function_exists( 'aioseo' ) )                                  $found['aioseo']    = 'All in One SEO';
        if ( defined( 'SEOPRESS_VERSION' ) )                                $found['seopress']  = 'SEOPress';
        // The SEO Framework : déjà reconnu par HTS_Compat::detect() (et déclaré
        // concurrent sur canonical/meta/schema), il manquait ICI — la garde de
        // coexistence ne se déclenchait donc jamais et la page sortait avec DEUX
        // <link rel="canonical"> et deux jeux de metas.
        if ( function_exists( 'the_seo_framework' ) )                       $found['tsf']       = 'The SEO Framework';
        return $found;
    }

    /** Un concurrent SEO généraliste est-il actif ? */
    public static function has_seo_competitor() {
        $c = self::detect_seo_competitors();
        return ! empty( $c );
    }

    /**
     * Qui gère déjà cette sortie côté concurrent ? '' si personne.
     *
     * @param  string $module Un des slugs de coexistence_modules().
     * @return string Nom affichable du plugin concurrent, ou ''.
     */
    public static function competitor_for( $module ) {
        // hreflang : les plugins multilingues émettent leurs propres alternates.
        if ( 'hreflang' === $module ) {
            if ( function_exists( 'pll_the_languages' ) )     return 'Polylang';
            if ( defined( 'ICL_SITEPRESS_VERSION' ) )         return 'WPML';
            if ( class_exists( 'TRP_Translate_Press' ) )      return 'TranslatePress';
            return '';
        }

        // sitemap : détecteur dédié du module sitemap (couvre aussi Google XML Sitemaps).
        if ( 'sitemap' === $module ) {
            if ( class_exists( 'HTSFree_Sitemap' ) && method_exists( 'HTSFree_Sitemap', 'detect_competing_plugins' ) ) {
                $found = HTSFree_Sitemap::detect_competing_plugins();
                if ( ! empty( $found ) ) {
                    $first = reset( $found );
                    return isset( $first['name'] ) ? (string) $first['name'] : '';
                }
            }
            return '';
        }

        // meta_tags, canonical, schema, breadcrumbs, robots.
        $seo = self::detect_seo_competitors();
        return empty( $seo ) ? '' : (string) reset( $seo );
    }

    /**
     * SSOT — HTS émet-il la sortie front de ce module sur ce site ?
     *
     * Le choix explicite de l'utilisateur (écran de recouvrements) prime.
     * À défaut : HTS s'efface dès qu'un concurrent gère déjà cette sortie.
     *
     * @param  string $module Un des slugs de coexistence_modules().
     * @return bool
     */
    public static function htsfree_owns( $module ) {
        $choices = get_option( self::OPTION_COEXISTENCE, array() );
        if ( is_array( $choices ) && isset( $choices[ $module ] ) ) {
            if ( 'hts' === $choices[ $module ] ) {
                return true;
            }
            if ( 'concurrent' === $choices[ $module ] ) {
                /*
                 * ⚠️ FILET DE SÉCURITÉ — sans lui, une page pouvait perdre son
                 * title et sa meta description SANS UN MOT.
                 *
                 * Le choix « c'est l'autre extension qui s'en charge » était
                 * absolu : il rendait false quoi qu'il arrive. Le jour où
                 * l'utilisateur désactivait ou supprimait cette extension,
                 * PERSONNE n'émettait plus la sortie — ni elle, puisqu'elle
                 * n'est plus là, ni nous, puisqu'on s'était effacés pour de bon.
                 * Silencieux, et catastrophique sur du SEO.
                 *
                 * Le choix exprime une PRÉFÉRENCE (« je préfère l'autre »), pas
                 * un souhait de vide. On la respecte tant que l'autre est là, et
                 * on reprend la main sinon.
                 */
                return '' === self::competitor_for( $module );
            }
        }
        // Défaut FR-9 : « HTS s'efface » tant qu'un concurrent gère la sortie.
        return '' === self::competitor_for( $module );
    }

    /**
     * Recouvrements détectés, pour l'écran de coexistence.
     *
     * @return array module => array( 'competitor' => string, 'owner' => 'hts'|'concurrent', 'auto' => bool )
     */
    public static function coexistence_state() {
        $choices = get_option( self::OPTION_COEXISTENCE, array() );
        if ( ! is_array( $choices ) ) $choices = array();

        $state = array();
        foreach ( self::coexistence_modules() as $module ) {
            $competitor = self::competitor_for( $module );
            $state[ $module ] = array(
                'competitor' => $competitor,
                'owner'      => self::htsfree_owns( $module ) ? 'hts' : 'concurrent',
                'auto'       => ! isset( $choices[ $module ] ),
            );
        }
        return $state;
    }

    public function init() {
        if ( get_option( 'htsfree_module_meta_tags', '1' ) !== '1' ) return;

        // FR-9 — Coexistence : si un concurrent gère déjà les metas, HTS n'émet
        // AUCUNE sortie front (ni title, ni description, ni OG/Twitter) et ne
        // touche pas au concurrent. Les surfaces admin (aperçu SERP, metabox,
        // scoring) restent actives : elles n'ont pas de sortie front.
        if ( self::htsfree_owns( 'meta_tags' ) ) {
            // ── Buffer de nettoyage des og/description résiduels ──
            // Enregistré ICI, et non depuis arbitrate_competitor_meta() : ce
            // dernier tourne déjà sur wp_head:0, or WP_Hook itère une COPIE de
            // la file de priorité 0 → un add_action posé depuis ce callback
            // n'est jamais exécuté sur ce tour. Le START était donc sauté et le
            // END (9999) faisait un ob_get_clean() sur le buffer d'autrui.
            // START est posé AVANT arbitrate (même priorité 0 → ordre d'ajout),
            // et START/END partagent la même condition : jamais l'un sans l'autre.
            add_action( 'wp_head', array( $this, 'start_og_cleanup_buffer' ), 0 );
            add_action( 'wp_head', array( $this, 'end_og_cleanup_buffer' ), 9999 );

            // ── Title ──
            add_filter( 'pre_get_document_title', array( $this, 'filter_title' ), 999 );
            add_filter( 'document_title_parts',   array( $this, 'filter_title_parts' ), 999 );
            add_filter( 'document_title_separator', array( $this, 'filter_separator' ), 999 );

            // ── Meta description + OG + Twitter → wp_head ──
            add_action( 'wp_head', array( $this, 'inject_meta_tags' ), 1 );

            // Pages système WooCommerce (panier, commande, mon compte, CGV,
            // endpoints WC) : inject_meta_tags() y émet « noindex, follow ».
            // wp_robots() du cœur tourne AUSSI en wp_head:1, et AVANT nous
            // (enregistré dans default-filters.php) : la page sortait avec DEUX
            // balises meta robots contradictoires. On vide la liste du cœur pour
            // ces pages-là uniquement ; notre balise reste la seule.
            add_filter( 'wp_robots', array( $this, 'silence_core_robots_on_wc_pages' ), 9999 );

            // ── Rel prev/next (pagination) → wp_head ──
            add_action( 'wp_head', array( $this, 'inject_rel_prev_next' ), 2 );
        }

        // ── Hreflang (multilingual) → wp_head ──
        // Arbitrage distinct : TranslatePress/Polylang/WPML émettent leurs propres
        // alternates → une seule série dans la page (gap M7).
        if ( self::htsfree_owns( 'hreflang' ) ) {
            add_action( 'wp_head', array( $this, 'inject_hreflang' ), 2 );
        }

        // ── Arbitrage des recouvrements (JAMAIS de neutralisation par défaut) ──
        add_action( 'wp_head', array( $this, 'arbitrate_competitor_meta' ), 0 );

        // ── Alt text auto-fill on save ──
        add_action( 'save_post', array( $this, 'auto_fill_image_alts' ), 20, 2 );

        // ── Admin: meta box in post editor ──
        add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
        add_action( 'save_post',      array( $this, 'save_meta_box' ), 10, 2 );
        // Le CSS de la boîte n'est plus écrit en balise dans le corps de page :
        // il est confié au coeur depuis admin_enqueue_scripts, qui s'exécute
        // avant l'impression des styles du <head>. Confié depuis la boîte
        // elle-même, il serait perdu : la poignée serait déjà imprimée.
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_meta_box_css' ) );

        // ── AJAX: preview ──
        add_action( 'wp_ajax_htsfree_meta_preview', array( $this, 'ajax_preview' ) );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  SEPARATOR
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * Separateur injecte entre les morceaux du titre.
     *
     * Troisieme filtre de la meme grappe. L'ecran de reglages verrouille bien la
     * valeur par liste blanche, mais l'assistant de migration ecrit la MEME
     * option en recopiant celle d'un concurrent, sans liste blanche : la garde
     * n'est donc pas au meme endroit que l'ecriture. On echappe a la sortie,
     * seul endroit qui couvre tous les chemins d'ecriture.
     *
     * @param string $sep Separateur propose par le coeur.
     * @return string
     */
    public function filter_separator( $sep ) {
        $sep = $this->separateur_choisi();
        // v1.1.24 : le coeur passe le titre assemble dans wptexturize, qui change
        // « - » en tiret demi-cadratin. Le tiret simple choisi (ou repris de Yoast,
        // Rank Math, SEOPress, All in One SEO) devenait « – » sur les pages sans
        // titre saisi. L'entite n'est pas texturisee et s'affiche « - ».
        // Seul le coeur recoit l'entite : nos propres assemblages gardent le caractere.
        return '-' === $sep ? '&#45;' : $sep;
    }

    /**
     * Separateur choisi, assaini, en caractere (jamais en entite).
     *
     * @return string
     */
    private function separateur_choisi() {
        $custom = get_option( 'htsfree_title_separator', '' );
        return $this->titre_sur( $custom ? $custom : $this->sep );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  TITLE — pre_get_document_title (highest priority)
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * Assainisseur de sortie des trois filtres du titre.
     *
     * Le coeur n'echappe RIEN entre ces filtres et le echo :
     * general-template.php applique document_title_separator, puis
     * document_title_parts, puis implode, puis _wp_render_title_tag() ecrit
     * `'<title>' . wp_get_document_title() . '</title>'`. Verifie ligne a ligne
     * sur WordPress 7.0.2 : il n'y a pas un seul esc_ sur ce chemin.
     *
     * On decode d'abord les entites pour ne pas ecrire &amp;amp; la ou
     * l'utilisateur a saisi « & », puis on retire tout balisage et on echappe
     * une seule fois. Le <title> est du RCDATA : sans cela, un `</title>` place
     * dans une meta ferme la balise et ce qui suit s'execute.
     *
     * @param mixed $valeur Valeur brute issue d'une meta, d'une option ou d'un terme.
     * @return string
     */
    private function titre_sur( $valeur ) {
        if ( ! is_string( $valeur ) || '' === $valeur ) {
            return is_string( $valeur ) ? $valeur : '';
        }
        return esc_html( wp_strip_all_tags( html_entity_decode( $valeur, ENT_QUOTES, 'UTF-8' ) ) );
    }

    /**
     * Valeur rendue au coeur pour la balise <title>.
     *
     * _wp_render_title_tag() ecrit le retour de ce filtre TEL QUEL, sans
     * echappement. Un titre porte par une meta de post pouvait donc y injecter
     * du balisage. On decode d'abord les entites pour ne pas ecrire &amp;amp;
     * la ou l'utilisateur a saisi « & », puis on retire tout balisage et on
     * echappe une seule fois.
     *
     * @param string $title Titre propose par le coeur.
     * @return string Titre sur, ou chaine vide pour laisser le coeur decider.
     */
    public function filter_title( $title ) {
        $sortie = $this->build_document_title( $title );
        if ( ! is_string( $sortie ) || '' === $sortie ) {
            return $sortie;
        }
        // v1.1.18 : un titre vide apres assainissement n'est jamais rendu ; le coeur reprend la main.
        $sur = $this->titre_sur( $sortie );
        return '' === trim( $sur ) ? $title : $sur;
    }

    /**
     * Choix du titre, sans consideration d'echappement (cf. filter_title()).
     *
     * @param string $title Titre propose par le coeur.
     * @return string
     */
    private function build_document_title( $title ) {
        // Only override if we have a custom title for this page
        if ( is_singular() ) {
            $post_id = get_queried_object_id();
            $custom  = $this->get_meta_title( $post_id );
            // v1.1.18 : page 2+ (contenu decoupe, accueil statique pagine) : « Page N » ajoute,
            // comme le coeur le fait sur un titre non personnalise.
            if ( $custom ) return $this->suffixe_page( $custom );
        }

        // Page des articles (Réglages > Lecture = page statique + page des
        // articles) : is_home() y est vrai mais is_front_page() faux. Sans cette
        // branche, /blog/ recevait le <title> de la PAGE D'ACCUEIL — deux URL
        // indexables au titre identique, cannibalisation créée par le plugin.
        if ( is_home() && ! is_front_page() ) {
            $blog_id = (int) get_option( 'page_for_posts' );
            if ( $blog_id ) {
                $custom = $this->get_meta_title( $blog_id );
                if ( $custom ) return $this->suffixe_page( $custom ); // v1.1.18 : « Page N » en page 2+.
            }
            // Aucun titre HTS pour cette page : on laisse WordPress composer le
            // titre normal de la page des articles (jamais celui de l'accueil).
            return $title;
        }

        // v1.1.18 : page Boutique WooCommerce : titre saisi (ou importe) sur la page
        // Boutique elle-meme. Sans titre saisi, rien ne change : le coeur compose.
        $shop_id = $this->id_page_boutique();
        if ( $shop_id ) {
            $custom = $this->get_meta_title( $shop_id );
            if ( $custom ) return $this->suffixe_page( $custom );
        }

        // Homepage safety net
        if ( ( is_front_page() || is_home() ) && empty( $title ) ) {
            // v1.1.18 : un reglage d'accueil qui se resout en vide (variable inconnue)
            // ne produit plus un <title> vide : on retombe sur le nom du site, comme
            // sans reglage. « Page N » ajoute en page 2+.
            $home_title = $this->titre_accueil_reglage();
            if ( '' !== $home_title ) return $this->suffixe_page( $home_title );
            return $this->suffixe_page( get_bloginfo( 'name' ) );
        }

        return $title; // Let document_title_parts handle the rest
    }

    /* ═══════════════════════════════════════════════════════════════
     *  v1.1.18 : PAGINATION, ACCUEIL, BOUTIQUE — petites aides partagees
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * v1.1.18 : numero de la page courante (archive paginee ou contenu decoupe),
     * 1 par defaut. Meme calcul que wp_get_document_title() dans le coeur. En admin
     * (liste des articles, apercus), la pagination de l'ecran n'est pas celle d'une page.
     *
     * @return int
     */
    private function numero_page_courante() {
        if ( is_admin() || is_404() ) {
            return 1;
        }
        $n = max( 1, (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
        // v1.1.24 : accueil statique d'une seule page appele en /page/2/ : pas de « Page N »
        // dans le title (la canonique renvoie deja vers l'accueil).
        if ( $n >= 2 && is_front_page() && 'page' === get_option( 'show_on_front' )
            && class_exists( 'HTSFree_Canonical' ) && method_exists( 'HTSFree_Canonical', 'page_accueil_hors_limite' )
            && HTSFree_Canonical::page_accueil_hors_limite( get_post( (int) get_option( 'page_on_front' ) ), $n ) ) {
            return 1;
        }
        return $n;
    }

    /**
     * v1.1.18 : libelle « Page N », vide en page 1. Chaine « Page » deja traduite.
     *
     * @return string
     */
    private function libelle_page() {
        $n = $this->numero_page_courante();
        return $n >= 2 ? __( 'Page', 'hack-the-seo' ) . ' ' . $n : '';
    }

    /**
     * v1.1.18 : ajoute « separateur Page N » a un titre en page 2+, sauf s'il le porte deja.
     *
     * @param string $title Titre choisi.
     * @return string
     */
    private function suffixe_page( $title ) {
        $libelle = $this->libelle_page();
        if ( '' === $libelle || ! is_string( $title ) || '' === trim( $title ) ) {
            return $title;
        }
        if ( false !== mb_stripos( $title, $libelle ) ) {
            return $title;
        }
        return $title . ' ' . $this->separateur_choisi() . ' ' . $libelle;
    }

    /**
     * v1.1.18 : titre d'accueil regle dans le plugin, variables resolues. '' si absent ou vide.
     *
     * @return string
     */
    private function titre_accueil_reglage() {
        $brut = (string) get_option( 'htsfree_home_title', '' );
        return '' === trim( $brut ) ? '' : trim( $this->resolve_variables( $brut ) );
    }

    /**
     * v1.1.18 : description d'accueil reglee dans le plugin, variables resolues. '' si absente.
     *
     * @return string
     */
    private function description_accueil_reglage() {
        $brut = (string) get_option( 'htsfree_home_description', '' );
        return '' === trim( $brut ) ? '' : trim( $this->resolve_variables( $brut ) );
    }

    /**
     * v1.1.18 : identifiant de la page Boutique WooCommerce si la requete courante
     * est la Boutique (archive des produits), 0 sinon. Une recherche de produits
     * (?s=…&post_type=product) repond aussi a is_shop() : elle reste une recherche.
     *
     * @return int
     */
    private function id_page_boutique() {
        if ( ! function_exists( 'is_shop' ) || ! function_exists( 'wc_get_page_id' ) || ! is_shop() || is_search() ) {
            return 0;
        }
        $shop_id = (int) wc_get_page_id( 'shop' );
        return $shop_id > 0 ? $shop_id : 0;
    }

    /**
     * Morceaux du titre rendus au coeur.
     *
     * Filtre VOISIN de pre_get_document_title, enregistre une ligne plus bas, et
     * aussi peu echappe par le coeur. Il etait reste brut : sur une archive de
     * terme, filter_title() ne court-circuite pas et c'est CE retour qui part
     * dans le <title>, avec des term-meta que le plugin n'ecrit pas lui-meme
     * (rank_math_title, _seopress_titles_title, _aioseo_title).
     *
     * @param array $parts Morceaux proposes par le coeur.
     * @return array
     */
    public function filter_title_parts( $parts ) {
        $origine = $parts;
        $parts   = $this->assembler_morceaux_titre( $parts );
        if ( ! is_array( $parts ) ) {
            return $parts;
        }
        // v1.1.18 : un titre qui se resout en vide ne part jamais dans <title> : on rend
        // au coeur ses propres morceaux (assainis comme les notres).
        if ( isset( $parts['title'] ) && '' === trim( $this->titre_sur( $parts['title'] ) ) && is_array( $origine ) ) {
            $parts = $origine;
        }
        // v1.1.18 : pas de « Page N » en double quand le titre choisi le porte deja (%page%).
        $libelle = $this->libelle_page();
        if ( '' !== $libelle && isset( $parts['page'], $parts['title'] ) && false !== mb_stripos( (string) $parts['title'], $libelle ) ) {
            unset( $parts['page'] );
        }
        foreach ( $parts as $cle => $morceau ) {
            $parts[ $cle ] = $this->titre_sur( $morceau );
        }
        return $parts;
    }

    /**
     * v1.1.18 : titre autoportant (il porte deja un separateur) qui garde le morceau
     * « Page N » pose par le coeur en page 2+. Avant, la page 2 d'une archive avait
     * exactement le titre de la page 1.
     *
     * @param string $title Titre autoportant.
     * @param array  $parts Morceaux proposes par le coeur.
     * @return array
     */
    private function titre_autoportant( $title, $parts ) {
        $out = array( 'title' => $title );
        if ( is_array( $parts ) && ! empty( $parts['page'] ) ) {
            $out['page'] = $parts['page'];
        }
        return $out;
    }

    /**
     * Choix des morceaux, sans consideration d'echappement (cf. filter_title_parts()).
     *
     * @param array $parts Morceaux proposes par le coeur.
     * @return array
     */
    private function assembler_morceaux_titre( $parts ) {
        if ( is_singular() ) {
            $post_id = get_queried_object_id();
            $custom  = $this->get_meta_title( $post_id );
            if ( $custom ) {
                // If custom title contains a separator, it's self-contained
                if ( preg_match( '/\s[-|–—]\s/', $custom ) ) {
                    return $this->titre_autoportant( $custom, $parts ); // v1.1.18 : garde « Page N ».
                }
                // Otherwise let WordPress append the site name
                $parts['title'] = $custom;
                return $parts;
            }
        }

        // Page des articles : elle a son propre titre, jamais celui de l'accueil.
        if ( is_home() && ! is_front_page() ) {
            $blog_id = (int) get_option( 'page_for_posts' );
            if ( $blog_id ) {
                $stored = $this->get_meta_title( $blog_id );
                if ( $stored !== '' ) {
                    // Même règle que la branche singulière : un titre qui porte
                    // déjà un séparateur est autoportant.
                    if ( preg_match( '/\s[-|–—]\s/u', $stored ) ) {
                        return $this->titre_autoportant( $stored, $parts ); // v1.1.18 : garde « Page N ».
                    }
                    $parts['title'] = $stored;
                }
            }
            return $parts;
        }

        // Home page
        if ( is_front_page() || is_home() ) {
            // v1.1.18 : un reglage qui se resout en vide retombe sur le chemin sans reglage.
            $home_title = $this->titre_accueil_reglage();
            if ( '' !== $home_title ) {
                return $this->titre_autoportant( $home_title, $parts ); // v1.1.18 : garde « Page N ».
            }
            if ( empty( $parts['title'] ) ) {
                $parts['title'] = get_bloginfo( 'name' );
            }
        }

        // Archives
        if ( is_category() || is_tag() || is_tax() ) {
            $term = get_queried_object();
            if ( $term ) {
                // v3.64.9 (G2): prefer stored HTS/competitor term-meta title,
                // else fall back to the term name (zero regression).
                $stored = $this->get_term_meta_title( $term->term_id );
                if ( $stored !== '' ) {
                    // Mirror the singular branch: if the stored title already
                    // contains a separator it is self-contained — return it as
                    // the whole title so WordPress does not append the site name.
                    // /u flag so multibyte dashes (– —) match correctly.
                    if ( preg_match( '/\s[-|–—]\s/u', $stored ) ) {
                        return $this->titre_autoportant( $stored, $parts ); // v1.1.18 : garde « Page N ».
                    }
                    $parts['title'] = $stored;
                } else {
                    $parts['title'] = $term->name;
                }
            }
        }

        return $parts;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  CLEAN TRUNCATE — Word-boundary + orphan stopword strip
     *  Used for both meta title (~60) and meta description (~155).
     *  Idempotent: feeding back an already clean output returns identical string.
     *  v3.33.1 B4 fix: prevents "de", "à", "le", etc. orphans at end.
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * rtrim() des espaces et de la ponctuation de fin, SÛR EN UTF-8.
     *
     * rtrim() travaille octet par octet : une charlist contenant des caractères
     * multi-octets (— – ’) y injecte les octets 0x80, 0x93, 0x94 et 0x99, qui
     * sont aussi des octets de continuation de milliers de caractères UTF-8
     * (CJK, cyrillique, arabe, capitales accentuées…). Le dernier caractère
     * était alors amputé → chaîne UTF-8 invalide → esc_attr() renvoyait ''
     * (meta description vide) et le <title> partait en mojibake.
     *
     * Même jeu de caractères que les rtrim() d'origine, mais appliqué
     * caractère par caractère : sortie identique sur du texte latin.
     *
     * @param string $text   Chaîne à nettoyer.
     * @param bool   $quotes Retirer aussi les apostrophes finales (' et ’).
     * @return string
     */
    private function rtrim_meta_punctuation( $text, $quotes = false ) {
        $text  = (string) $text;
        $class = ' \t\n\r\x{0}\x{B},;:.\-\x{2013}\x{2014}';
        if ( $quotes ) {
            $class .= '\x{27}\x{2019}';
        }
        $out = preg_replace( '/[' . $class . ']+$/u', '', $text );
        // PCRE échoue (null) sur une entrée déjà invalide : on préfère la
        // chaîne d'origine à une chaîne vide.
        return ( null === $out ) ? $text : $out;
    }

    /**
     * v1.1.18 : plafond de longueur applique AU RENDU d'un titre.
     *
     * Tout titre saisi ou importe de plus de 65 caracteres etait recoupe a 60 avec « … »
     * a chaque affichage, dans <title>, og:title et twitter:title, alors que la valeur en
     * base restait entiere. Au rendu on sert desormais ce qui est stocke ; la politique de
     * longueur reste aux chemins d'ecriture (metabox, qui borne deja avant d'enregistrer).
     *
     * Pour retablir l'ancien comportement sur un site donne :
     *   add_filter( 'htsfree_meta_title_render_cap', function () { return 65; } );
     *
     * @param string $title Titre resolu, tel que stocke.
     * @return string
     */
    private function apply_render_cap( $title ) {
        if ( ! is_string( $title ) || '' === $title ) {
            return '';
        }
        $cap = (int) apply_filters( 'htsfree_meta_title_render_cap', 0 );
        if ( $cap > 0 && mb_strlen( $title ) > $cap ) {
            // -5 reproduit l'ancien couple de seuils (65 declenche, coupe a 60).
            return $this->clean_truncate_meta( $title, max( 20, $cap - 5 ) );
        }
        return $title;
    }

    private function clean_truncate_meta( $text, $limit ) {
        if ( ! is_string( $text ) || $text === '' ) {
            return '';
        }
        // Normalize whitespace first so length checks are accurate
        $text  = trim( preg_replace( '/\s+/', ' ', $text ) );
        $limit = max( 20, (int) $limit );

        // Ellipsis is 1 char (mb), we already account for it
        $ellipsis = '…';

        // Fast path: already within budget, nothing to cut
        if ( mb_strlen( $text ) <= $limit ) {
            // Idempotence: if a previous pass left a trailing ellipsis with
            // an orphan stopword just before (paranoid case), clean it.
            return $this->strip_trailing_orphan_before_ellipsis( $text );
        }

        // Reserve 1 char for the ellipsis
        $budget = $limit - 1;

        // Take a hard window, then walk back to the last word boundary
        $window = mb_substr( $text, 0, $budget );

        // If the cut landed inside a word (next char in source is letter/digit),
        // walk back to the last whitespace.
        $next_char = mb_substr( $text, $budget, 1 );
        if ( $next_char !== '' && ! preg_match( '/\s/u', $next_char ) ) {
            $last_space = mb_strrpos( $window, ' ' );
            if ( $last_space !== false && $last_space > 0 ) {
                $window = mb_substr( $window, 0, $last_space );
            }
        }

        $window = $this->rtrim_meta_punctuation( $window );

        // Strip orphan French stopword(s) at the end. Loop max 2 times so we
        // never end on "de la", "à un", "et de" etc.
        $window = $this->strip_trailing_stopwords( $window, 2 );

        if ( $window === '' ) {
            // Pathological: a single huge token longer than budget. Fall back
            // to hard char cut so we still respect the limit.
            return mb_substr( $text, 0, $budget ) . $ellipsis;
        }

        return $window . $ellipsis;
    }

    /**
     * Remove up to $max trailing French stopwords (orphan mots-outils).
     * Case-insensitive, accent-aware.
     */
    private function strip_trailing_stopwords( $text, $max = 2 ) {
        static $stopwords = array(
            'de', 'du', 'des', 'le', 'la', 'les', 'l',
            'un', 'une', 'd',
            'et', 'ou', 'ni', 'mais', 'donc', 'car',
            'à', 'au', 'aux', 'en', 'par', 'pour', 'avec', 'sans', 'sur', 'sous', 'dans', 'chez', 'vers',
            'que', 'qui', 'quoi', 'dont', 'où',
            'ce', 'cet', 'cette', 'ces',
            'son', 'sa', 'ses', 'leur', 'leurs', 'mon', 'ma', 'mes', 'ton', 'ta', 'tes', 'notre', 'nos', 'votre', 'vos',
            'mêmes', 'même', 'si',
        );
        for ( $i = 0; $i < $max; $i++ ) {
            $parts = preg_split( '/\s+/u', $text );
            if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
                break; // Never strip if it would leave the string empty
            }
            $last = $parts[ count( $parts ) - 1 ];
            // Compare lowercased, no trailing punctuation
            $last_norm = mb_strtolower( $this->rtrim_meta_punctuation( $last, true ), 'UTF-8' );
            if ( $last_norm !== '' && in_array( $last_norm, $stopwords, true ) ) {
                array_pop( $parts );
                $text = $this->rtrim_meta_punctuation( implode( ' ', $parts ) );
                continue;
            }
            break;
        }
        return $text;
    }

    /**
     * Paranoid idempotence helper: if an upstream pass produced "... de…",
     * peel back the orphan even though the string is within the limit.
     */
    private function strip_trailing_orphan_before_ellipsis( $text ) {
        $ellipsis = '…';
        if ( mb_substr( $text, -1 ) !== $ellipsis ) {
            return $text;
        }
        $body = mb_substr( $text, 0, -1 );
        $body = $this->rtrim_meta_punctuation( $body );
        $cleaned = $this->strip_trailing_stopwords( $body, 1 );
        if ( $cleaned !== $body ) {
            return $cleaned . $ellipsis;
        }
        return $text;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  GET META TITLE — Cascade HTS → Competitor → Auto
     * ═══════════════════════════════════════════════════════════════ */

    public function get_meta_title( $post_id ) {
        // 1. HTS custom
        $title = get_post_meta( $post_id, '_hts_meta_title', true );
        if ( ! empty( $title ) ) {
            $resolved = $this->resolve_variables( $title, $post_id );
            if ( ! empty( trim( $resolved ) ) ) {
                // v1.1.18 : plus de coupe a 60 au rendu d'un titre saisi.
                return $this->apply_render_cap( $resolved );
            }
        }

        // 2. Competitor meta — resolve first, skip if result is empty
        // v1.1.24 : l'extension active d'abord (voir cles_par_extension_active()).
        $competitor_keys = self::cles_par_extension_active( array(
            'rank_math' => 'rank_math_title',
            'yoast'     => '_yoast_wpseo_title',
            'seopress'  => '_seopress_titles_title',
            'aioseo'    => '_aioseo_title',
        ) );
        foreach ( $competitor_keys as $key ) {
            $val = get_post_meta( $post_id, $key, true );
            if ( ! empty( $val ) ) {
                $resolved = $this->resolve_variables( $val, $post_id );
                if ( ! empty( trim( $resolved ) ) ) {
                    // v1.1.18 : idem pour un titre importe d'un concurrent.
                    return $this->apply_render_cap( $resolved );
                }
            }
        }

        // 3. Auto: "Post Title — Site Name"
        return '';
    }

    /* ═══════════════════════════════════════════════════════════════
     *  GET META DESCRIPTION — Cascade HTS → Competitor → Auto
     * ═══════════════════════════════════════════════════════════════ */

    public function get_meta_description( $post_id ) {
        // v1.1.18 : etapes 1 et 2 (saisie HTS, puis import concurrent) sorties dans
        // get_stored_meta_description(), reutilisee par l'accueil statique et la Boutique.
        $stored = $this->get_stored_meta_description( $post_id );
        if ( '' !== $stored ) {
            return $stored;
        }
        return $this->get_auto_meta_description( $post_id );
    }

    /**
     * v1.1.18 : description SAISIE pour un contenu (HTS, puis import concurrent), variables
     * resolues. '' si aucune : l'appelant decide du repli (reglage, generation automatique).
     *
     * @param int $post_id Contenu.
     * @return string
     */
    public function get_stored_meta_description( $post_id ) {
        // 1. HTS custom
        $desc = get_post_meta( $post_id, '_hts_meta_description', true );
        if ( ! empty( $desc ) ) {
            $resolved = $this->resolve_variables( $desc, $post_id );
            if ( ! empty( trim( $resolved ) ) ) {
                // v3.33.1 B4 (THELAB /accelerateur-startup-montpellier/): safety net.
                // SaaS-generated descriptions may overshoot the 155-char SERP budget
                // (observed: 173 chars ending on orphan "de"). Re-truncate at word boundary.
                if ( mb_strlen( $resolved ) > 160 ) {
                    $resolved = $this->clean_truncate_meta( $resolved, 155 );
                }
                return $resolved;
            }
        }

        // 2. Competitor meta — resolve first, skip if result is empty (e.g. %excerpt% with no excerpt)
        // v1.1.24 : l'extension active d'abord (voir cles_par_extension_active()).
        $competitor_keys = self::cles_par_extension_active( array(
            'rank_math' => 'rank_math_description',
            'yoast'     => '_yoast_wpseo_metadesc',
            'seopress'  => '_seopress_titles_desc',
            'aioseo'    => '_aioseo_description',
        ) );
        foreach ( $competitor_keys as $key ) {
            $val = get_post_meta( $post_id, $key, true );
            if ( ! empty( $val ) ) {
                $resolved = $this->resolve_variables( $val, $post_id );
                if ( ! empty( trim( $resolved ) ) ) {
                    // v3.33.1 B4: safety net on imported competitor descriptions too
                    if ( mb_strlen( $resolved ) > 160 ) {
                        $resolved = $this->clean_truncate_meta( $resolved, 155 );
                    }
                    return $resolved;
                }
            }
        }

        return '';
    }

    /**
     * v1.1.18 : etape 3 de get_meta_description(), inchangee : description generee
     * depuis l'extrait puis le contenu.
     *
     * @param int $post_id Contenu.
     * @return string
     */
    private function get_auto_meta_description( $post_id ) {
        // 3. Auto from excerpt → stripped content
        $post = get_post( $post_id );
        if ( ! $post ) return '';

        // BUG4 (SÉCURITÉ) — jamais d'auto-génération de description sur un post
        // protégé par mot de passe. WordPress masque le corps derrière le
        // formulaire, mais le chemin auto ci-dessous lit $post->post_content en
        // clair (chemin direct, contenu > 200 chars) et fuiterait le corps
        // protégé mot pour mot dans meta/og/twitter description servie à TOUS les
        // crawlers et scrapers sociaux. Une _hts_meta_description explicite ou
        // une description concurrente importée (traitées plus haut) sont
        // authorées volontairement et restent émises ; seule l'auto-génération
        // est court-circuitée. post_password_required() respecte le cookie de
        // déverrouillage légitime, comme le reste du plugin.
        if ( post_password_required( $post ) ) {
            return '';
        }
        // v1.1.24 : respecte la page reservee aux membres (extension d'adhesion) : pas de
        // description tiree du contenu. Un extrait saisi a la main reste utilise.
        if ( '' === (string) $post->post_excerpt && function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $post ) ) {
            return '';
        }

        $desc = $post->post_excerpt;
        if ( ! empty( $desc ) ) {
            $desc = wp_strip_all_tags( $desc );
        }
        // v1.1.24 : la page des articles n'affiche pas son propre contenu mais la liste des
        // articles. Sans extrait : le slogan du site (jamais celui livre par WordPress).
        $page_articles = (int) $post_id > 0 && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === (int) $post_id;
        if ( empty( $desc ) && $page_articles ) {
            $desc = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) get_bloginfo( 'description' ) ) ) );
            if ( preg_match( '/^(just another wordpress(\.com)? site|yet another wordpress site|un (autre )?site utilisant wordpress|encore un site wordpress)$/i', $desc ) ) {
                $desc = '';
            }
            return $desc;
        }
        if ( empty( $desc ) ) {
            // Use Content Extractor (handles Elementor, Divi, etc.) if available
            if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
                $desc = HTSFree_Content_Extractor::get_content( $post_id );
                // BUG4 — quand l'extracteur a dû retomber sur le fetch HTTP de la
                // page front rendue ('+http'), c'est que le contenu propre du post
                // restait sous le seuil de contenu réel (<200 chars). Ce que le
                // fetch renvoie est alors dominé par le chrome du thème (formulaire
                // de commentaires, « Écrit par… », navigation) et non par du vrai
                // contenu : comme Yoast, on n'émet AUCUNE description auto plutôt
                // que du boilerplate. (Évite aussi le wp_remote_get synchrone
                // vers soi-même déjà payé par l'extracteur.)
                if ( method_exists( 'HTSFree_Content_Extractor', 'get_detected_builder' )
                    && strpos( (string) HTSFree_Content_Extractor::get_detected_builder(), '+http' ) !== false ) {
                    return '';
                }
            } else {
                $desc = $post->post_content;
            }
            // Strip shortcodes BEFORE stripping tags (prevents [contact-form-7 ...] in SERP)
            $desc = strip_shortcodes( $desc );
            // v3.0.0-beta.9: Also strip unregistered shortcodes (Bug #2 — [qsm], [gallery] etc. in REST/cron context)
            $desc = preg_replace( '/\[[^\]]*\]/', '', $desc );
            $desc = function_exists( 'htsfree_html_to_text' ) ? htsfree_html_to_text( $desc ) : wp_strip_all_tags( $desc ); // v1.1.18 : sans mots colles.
        }
        // Normalize whitespace
        $desc = preg_replace( '/\s+/', ' ', trim( $desc ) );
        // v1.1.24 : contenu abime (antislashs perdus dans des donnees de constructeur :
        // « coordonnu00e9es ttntt ») : plutot aucune description automatique que du charabia.
        if ( self::texte_abime( $desc ) ) {
            return '';
        }
        // v3.33.1 B4: word-boundary + orphan-stopword aware truncation
        if ( mb_strlen( $desc ) > 155 ) {
            $desc = $this->clean_truncate_meta( $desc, 155 );
        }

        return $desc;
    }

    /**
     * v1.1.24 : vrai quand un texte porte les traces d'un JSON qui a perdu ses
     * antislashs (« u00e9 » a la place de « e accent », « ttntt » a la place des
     * retours a la ligne). Jamais applique a une description saisie.
     *
     * @param  string $s Texte.
     * @return bool
     */
    public static function texte_abime( $s ) {
        $s = (string) $s;
        if ( '' === $s ) {
            return false;
        }
        if ( preg_match( '/(?<![0-9\\\\])u00(?:a0|ab|bb|[c-f][0-9a-f])/', $s ) ) {
            return true;
        }
        return (bool) preg_match( '/(?:t{2,}n){2,}|(?<!\p{L})t{2,}nt{2,}(?!\p{L})/u', $s );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  GET TERM META TITLE / DESCRIPTION — v3.64.9 (G2)
     *  Cascade HTS term-meta → competitor term-meta → '' (caller falls back
     *  to $term->name / $term->description). Mirrors EXACTLY the post path's
     *  competitor-key precedence (rank_math → seopress → aioseo). Yoast term
     *  meta is an OPTION (not term-meta) so it is not read here.
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * Stored SEO title for a term. Empty string => caller should fall back.
     *
     * @param int $term_id
     * @return string
     */
    public function get_term_meta_title( $term_id ) {
        $term_id = (int) $term_id;
        if ( $term_id <= 0 ) return '';

        // v1.1.18 : les titres de terme (saisis ou importes) passent enfin par
        // resolve_variables() avec le contexte du terme : « %term% %sep% %sitename% »
        // sortait tel quel. Une valeur qui se resout en vide passe a la source suivante.
        $term = get_term( $term_id );
        if ( ! ( $term instanceof WP_Term ) ) {
            $term = null;
        }

        // 1. HTS custom term-meta
        $title = get_term_meta( $term_id, '_hts_meta_title', true );
        if ( ! empty( $title ) ) {
            $resolved = $this->resolve_variables( $title, 0, $term );
            if ( '' !== trim( $resolved ) ) {
                // v1.1.18 : plus de coupe a 60 au rendu.
                return $this->apply_render_cap( $resolved );
            }
        }

        // 2. Competitor term-meta — same precedence as the post path.
        // v1.1.24 : le titre de terme saisi dans Yoast (option wpseo_taxonomy_meta) est lu
        // aussi ; l'extension active d'abord (voir cles_par_extension_active()).
        $competitor_keys = self::cles_par_extension_active( array(
            'rank_math' => 'rank_math_title',
            'yoast'     => 'wpseo_taxonomy_meta',
            'seopress'  => '_seopress_titles_title',
            'aioseo'    => '_aioseo_title',
        ) );
        foreach ( $competitor_keys as $key ) {
            $val = ( 'wpseo_taxonomy_meta' === $key )
                ? self::valeur_yoast_terme( $term, 'wpseo_title' )
                : get_term_meta( $term_id, $key, true );
            if ( ! empty( $val ) ) {
                $resolved = $this->resolve_variables( $val, 0, $term ); // v1.1.18 : variables resolues.
                if ( '' !== trim( $resolved ) ) {
                    return $this->apply_render_cap( $resolved ); // v1.1.18.
                }
            }
        }

        return '';
    }

    /**
     * Stored SEO description for a term. Empty string => caller should fall back.
     *
     * @param int $term_id
     * @return string
     */
    public function get_term_meta_description( $term_id ) {
        $term_id = (int) $term_id;
        if ( $term_id <= 0 ) return '';

        // v1.1.18 : meme resolution des variables que pour le titre du terme
        // (« %term_description% » importe de Rank Math sortait tel quel).
        $term = get_term( $term_id );
        if ( ! ( $term instanceof WP_Term ) ) {
            $term = null;
        }

        // 1. HTS custom term-meta
        $desc = get_term_meta( $term_id, '_hts_meta_description', true );
        if ( ! empty( $desc ) ) {
            $desc = $this->resolve_variables( $desc, 0, $term );
            if ( '' !== trim( $desc ) ) {
                if ( mb_strlen( $desc ) > 160 ) {
                    $desc = $this->clean_truncate_meta( $desc, 155 );
                }
                return $desc;
            }
        }

        // 2. Competitor term-meta — same precedence as the post path.
        // v1.1.24 : idem pour la description de terme saisie dans Yoast (wpseo_desc).
        $competitor_keys = self::cles_par_extension_active( array(
            'rank_math' => 'rank_math_description',
            'yoast'     => 'wpseo_taxonomy_meta',
            'seopress'  => '_seopress_titles_desc',
            'aioseo'    => '_aioseo_description',
        ) );
        foreach ( $competitor_keys as $key ) {
            $val = ( 'wpseo_taxonomy_meta' === $key )
                ? self::valeur_yoast_terme( $term, 'wpseo_desc' )
                : get_term_meta( $term_id, $key, true );
            if ( ! empty( $val ) ) {
                $val = $this->resolve_variables( $val, 0, $term ); // v1.1.18 : variables resolues.
                if ( '' === trim( $val ) ) {
                    continue;
                }
                if ( mb_strlen( $val ) > 160 ) {
                    $val = $this->clean_truncate_meta( $val, 155 );
                }
                return $val;
            }
        }

        return '';
    }

    /**
     * v1.1.24 : ordre de lecture des titres et descriptions saisis dans une autre
     * extension SEO. Un site passe d'une extension a une autre garde les valeurs de
     * l'ancienne : l'extension active passe d'abord, puis celle dont les reglages ont
     * ete repris (htsfree_migration_report), puis les autres dans l'ordre d'avant.
     *
     * @param  array $cles Cle par extension (rank_math, yoast, seopress, aioseo), dans l'ordre d'avant.
     * @return string[]
     */
    private static function cles_par_extension_active( array $cles ) {
        $preferees = ( class_exists( 'HTSFree_Compat' ) && method_exists( 'HTSFree_Compat', 'detect' ) ) ? array_keys( (array) HTSFree_Compat::detect() ) : array();
        $rapport   = get_option( 'htsfree_migration_report', array() );
        if ( is_array( $rapport ) && ! empty( $rapport['plugin'] ) && is_string( $rapport['plugin'] ) ) {
            $preferees[] = $rapport['plugin'];
        }
        $ordre = array();
        foreach ( array_merge( $preferees, array_keys( $cles ) ) as $slug ) {
            if ( isset( $cles[ $slug ] ) && ! in_array( $cles[ $slug ], $ordre, true ) ) {
                $ordre[] = $cles[ $slug ];
            }
        }
        return $ordre;
    }

    /**
     * v1.1.24 : valeur BRUTE saisie dans Yoast pour un terme (option wpseo_taxonomy_meta,
     * cle 'wpseo_title' ou 'wpseo_desc'), ou '' si rien n'est saisi. L'appelant resout
     * les variables. Une valeur qui contient une variable inconnue sur un terme n'est
     * jamais servie ('') : l'appelant passe a la source suivante.
     *
     * @param  WP_Term|null $term  Terme.
     * @param  string       $champ 'wpseo_title' | 'wpseo_desc'.
     * @return string
     */
    public static function valeur_yoast_terme( $term, $champ ) {
        if ( ! ( $term instanceof WP_Term ) ) {
            return '';
        }
        $yoast = get_option( 'wpseo_taxonomy_meta' );
        if ( ! is_array( $yoast ) || ! isset( $yoast[ $term->taxonomy ][ $term->term_id ][ $champ ] ) ) {
            return '';
        }
        $val = $yoast[ $term->taxonomy ][ $term->term_id ][ $champ ];
        if ( ! is_string( $val ) || '' === trim( $val ) ) {
            return '';
        }
        $connues = array(
            'term_title', 'term_description', 'category', 'category_description', 'tag', 'tag_description',
            'sitename', 'sitedesc', 'sep', 'page', 'pagenumber',
            'currentyear', 'currentmonth', 'currentday', 'currentdate', 'currenttime',
        );
        if ( preg_match_all( '/%%([^%]+)%%/', $val, $m ) ) {
            foreach ( $m[1] as $var ) {
                if ( ! in_array( $var, $connues, true ) ) {
                    return '';
                }
            }
        }
        $reste = $val;
        foreach ( $connues as $var ) {
            $reste = str_replace( '%%' . $var . '%%', '', $reste );
        }
        if ( false !== strpos( $reste, '%%' ) ) {
            return '';
        }
        return trim( $val );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  VARIABLE RESOLUTION
     *  Supports both %var% (RM/HTS) and %%var%% (Yoast) formats
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * @param string       $template Modele a resoudre.
     * @param int          $post_id  Contenu de contexte (0 = aucun).
     * @param WP_Term|null $term     v1.1.18 : terme de contexte (titre/description de terme).
     * @return string
     */
    public function resolve_variables( $template, $post_id = 0, $term = null ) {
        if ( empty( $template ) ) return '';

        $post = $post_id ? get_post( $post_id ) : null;

        $replacements = array(
            'sitename'     => get_bloginfo( 'name' ),
            'site_title'   => get_bloginfo( 'name' ),
            'sitedesc'     => get_bloginfo( 'description' ),
            'sep'          => $this->separateur_choisi(),
            'separator'    => $this->separateur_choisi(),
            // v1.1.18 : variables SEOPress (%%sitetitle%%, %%tagline%%). Inconnues, elles etaient
            // effacees par le nettoyage plus bas et pouvaient laisser un <title> vide.
            'sitetitle'    => get_bloginfo( 'name' ),
            'tagline'      => get_bloginfo( 'description' ),
            // v1.1.18 : dates courantes Yoast / Rank Math / SEOPress,
            // effacees jusqu'ici (« Meilleur X en %%currentyear%% » sortait sans l'annee).
            // wp_date() respecte le fuseau du site.
            'currentyear'  => (string) wp_date( 'Y' ),
            'currentmonth' => (string) wp_date( 'F' ),
            'currentday'   => (string) wp_date( 'j' ),
            'currentdate'  => (string) wp_date( 'j F Y' ),
            'currenttime'  => (string) wp_date( 'H:i' ),
            // v1.1.18 : %page% valait « 1 » en page 1 et n'existait que sur un contenu. Vide en
            // page 1, « Page N » au-dela, partout. %pagenumber% garde le numero seul.
            'page'         => $this->libelle_page(),
            'pagenumber'   => (string) $this->numero_page_courante(),
        );

        if ( $post ) {
            $replacements['title']        = $post->post_title;
            $replacements['post_title']   = $post->post_title;
            $replacements['excerpt']      = $post->post_excerpt ?: ( ( '' !== (string) $post->post_password || ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $post ) ) ) ? '' : wp_trim_words( htsfree_html_to_text( strip_shortcodes( $post->post_content ) ), 20, '…' ) ); // v1.1.18 : sans mots colles ; v1.1.24 : rien d'un contenu reserve.
            $replacements['excerpt_only'] = $post->post_excerpt;
            $replacements['date']         = get_the_date( '', $post );
            $replacements['modified']     = get_the_modified_date( '', $post );
            $replacements['id']           = $post->ID;
            $replacements['name']         = $post->post_name;
            $replacements['author']       = get_the_author_meta( 'display_name', $post->post_author );
            $replacements['user']         = get_the_author_meta( 'display_name', $post->post_author );

            // v1.1.18 : alias SEOPress des variables de contenu.
            $replacements['post_excerpt'] = $replacements['excerpt'];
            $replacements['post_date']    = $replacements['date'];
            $replacements['post_author']  = $replacements['author'];

            // Category
            $cats = get_the_category( $post->ID );
            $replacements['category']     = ! empty( $cats ) ? $cats[0]->name : '';
            $replacements['category_title'] = $replacements['category'];
            $replacements['primary_category'] = $replacements['category'];
            // v1.1.18 : %categories% (Rank Math), toutes les categories.
            $replacements['categories']   = ! empty( $cats ) ? implode( ', ', wp_list_pluck( $cats, 'name' ) ) : '';

            // Tags
            $tags = get_the_tags( $post->ID );
            $replacements['tag']          = ! empty( $tags ) ? $tags[0]->name : '';
            $replacements['tags']         = ! empty( $tags ) ? implode( ', ', wp_list_pluck( $tags, 'name' ) ) : '';

            // Focus keyword
            $kw = get_post_meta( $post->ID, '_hts_focus_keyword', true );
            if ( ! $kw ) $kw = get_post_meta( $post->ID, 'rank_math_focus_keyword', true );
            if ( ! $kw ) $kw = get_post_meta( $post->ID, '_yoast_wpseo_focuskw', true );
            $replacements['focuskw']      = $kw ?: '';
            $replacements['keyword']      = $kw ?: '';

            // v1.1.18 : page / pagenumber definis plus haut pour tous les contextes.
        }

        // Term (archives)
        // v1.1.18 : terme fourni par l'appelant (titre ou description d'un terme), sinon celui
        // de l'archive courante. term_title vaut le NOM du terme (sens de Yoast, Rank Math et
        // SEOPress) : relire ici le titre SEO stocke bouclerait, get_term_meta_title()
        // resolvant desormais lui-meme ses variables.
        if ( ! $post ) {
            if ( ! ( $term instanceof WP_Term ) && ( is_category() || is_tag() || is_tax() ) ) {
                $queried = get_queried_object();
                $term    = ( $queried instanceof WP_Term ) ? $queried : null;
            }
            if ( $term instanceof WP_Term ) {
                $term_desc = function_exists( 'htsfree_html_to_text' )
                    ? htsfree_html_to_text( $term->description )
                    : trim( wp_strip_all_tags( $term->description ) );
                $replacements['term']                  = $term->name; // Rank Math %term%.
                $replacements['term_title']            = $term->name;
                $replacements['term_description']      = $term_desc;
                $replacements['category']              = $term->name;
                $replacements['tag']                   = $term->name;
                $replacements['category_description']  = $term_desc; // Yoast.
                $replacements['tag_description']       = $term_desc; // Yoast, SEOPress.
                $replacements['_category_title']       = $term->name; // SEOPress.
                $replacements['_category_description'] = $term_desc; // SEOPress.
                $replacements['tag_title']             = $term->name; // SEOPress.
            }
        }

        // Replace %%var%% (Yoast format) first, then %var% (RM/HTS format)
        foreach ( $replacements as $var => $value ) {
            $template = str_replace( '%%' . $var . '%%', $value, $template );
            $template = str_replace( '%' . $var . '%', $value, $template );
        }

        // v1.1.18 : balises AIOSEO (« #post_title #separator_sa #site_title »), lues telles
        // quelles dans _aioseo_title. Seules les balises connues sont remplacees : un « #1 »
        // ou un mot-diese ordinaire reste intact.
        if ( false !== strpos( $template, '#' ) ) {
            $aioseo = array(
                'site_title'           => 'sitename',
                'separator_sa'         => 'sep',
                'tagline'              => 'sitedesc',
                'post_title'           => 'title',
                'post_excerpt_only'    => 'excerpt_only',
                'post_excerpt'         => 'excerpt',
                'post_date'            => 'date',
                'author_name'          => 'author',
                'categories'           => 'categories',
                'taxonomy_title'       => 'term_title',
                'taxonomy_description' => 'term_description',
                'current_year'         => 'currentyear',
                'current_month'        => 'currentmonth',
                'current_day'          => 'currentday',
                'current_date'         => 'currentdate',
                'page_number'          => 'page',
            );
            $vus      = 0;
            $template = preg_replace_callback(
                '/(?<![\w&#])#(' . implode( '|', array_keys( $aioseo ) ) . ')(?![a-z0-9_])/',
                function ( $m ) use ( $aioseo, $replacements ) {
                    $cle = $aioseo[ $m[1] ];
                    return isset( $replacements[ $cle ] ) ? (string) $replacements[ $cle ] : '';
                },
                $template,
                -1,
                $vus
            );
            // Modele AIOSEO reconnu : ses autres balises (#custom_field-x, #author_first_name…)
            // sont retirees, comme les %variables% inconnues ci-dessous.
            if ( $vus > 0 ) {
                $template = preg_replace( '/(?<![\w&#])#[a-z]+(?:_[a-z0-9]+)+(?:-[a-z0-9_-]+)?(?![a-z0-9_])/', '', (string) $template );
            }
        }

        // Clean up unreplaced variables
        $template = preg_replace( '/%%?[a-z_]+%%?/', '', $template );
        $template = preg_replace( '/\s{2,}/', ' ', trim( $template ) );

        return $template;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  INJECT — Meta Description + Open Graph + Twitter Cards
     * ═══════════════════════════════════════════════════════════════ */

    public static function is_wc_system_page( $post_id = 0 ) {
        if ( ! function_exists( 'wc_get_page_id' ) ) return false;
        if ( ! $post_id ) $post_id = get_queried_object_id();
        if ( ! $post_id ) return false;
        $wc_pages = array(
            wc_get_page_id( 'cart' ),
            wc_get_page_id( 'checkout' ),
            wc_get_page_id( 'myaccount' ),
            wc_get_page_id( 'terms' ),
        );
        if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) return true;
        return in_array( $post_id, $wc_pages, true );
    }

    /**
     * Une seule balise meta robots sur les pages système WooCommerce.
     *
     * inject_meta_tags() y émet « noindex, follow » ; sans cette garde le cœur
     * émettait en plus sa propre balise (max-image-preview:large, indexable),
     * juste avant la nôtre et dans le même <head> : deux balises contradictoires
     * sur /panier/, /commande/, /mon-compte/ et tous les endpoints WC.
     *
     * @param  array $robots Directives du cœur (WP 5.7+).
     * @return array
     */
    public function silence_core_robots_on_wc_pages( $robots ) {
        if ( is_admin() ) return $robots;
        if ( is_singular() && self::is_wc_system_page() ) {
            return array();
        }
        return $robots;
    }

    public function inject_meta_tags() {
		// Idempotence : certains thèmes exécutent wp_head deux fois.
		if ( ! function_exists( 'htsfree_head_once' ) || ! htsfree_head_once( 'meta_tags' ) ) {
			return;
		}
        if ( is_admin() ) return;

        // FR-9 — garde de sécurité : jamais de sortie front en double si un
        // concurrent gère les metas (le hook n'est déjà pas posé dans init()).
        if ( ! self::htsfree_owns( 'meta_tags' ) ) return;

        // WC system pages: noindex + canonical only
        if ( is_singular() && self::is_wc_system_page() ) {
            echo '<meta name="robots" content="noindex, follow" />' . "\n";
            echo '<link rel="canonical" href="' . esc_url( get_permalink() ) . '" />' . "\n";
            return;
        }

        $post_id = 0;
        $title   = '';
        $desc    = '';
        $url     = '';
        $type    = 'website';
        $image   = '';
        $img_w   = '';
        $img_h   = '';
        // v4.0.150 — ID de pièce jointe DÉJÀ connu (featured / thumb WC / logo / og_default) : sert
        // à résoudre l'alt sans scan SQL guid LIKE. Reste 0 quand l'image vient d'une URL brute.
        $img_att_id = 0;

        if ( is_singular() ) {
            $post_id = get_queried_object_id();
            $post    = get_post( $post_id );
            if ( is_front_page() ) {
                // v1.1.18 : accueil en page statique. Les reglages d'accueil etaient ignores
                // ici (description, og:*, twitter:*). Ordre : meta saisie de la page (HTS ou
                // importee) > reglage d'accueil du plugin > generation automatique.
                $title = $this->get_meta_title( $post_id );
                if ( '' === $title ) $title = $this->titre_accueil_reglage();
                if ( '' === $title ) $title = get_the_title( $post_id );
                $desc = $this->get_stored_meta_description( $post_id );
                if ( '' === $desc ) $desc = $this->description_accueil_reglage();
                if ( '' === $desc ) $desc = $this->get_auto_meta_description( $post_id );
            } else {
                $title = $this->get_meta_title( $post_id ) ?: get_the_title( $post_id );
                $desc  = $this->get_meta_description( $post_id );
            }
            $title   = $this->suffixe_page( $title ); // v1.1.18 : « Page N » en page 2+, comme <title>.
            $url     = get_permalink( $post_id );
            $type    = 'website';
            if ( get_post_type( $post_id ) === 'post' ) {
                $type = 'article';
            } elseif ( in_array( get_post_type( $post_id ), array( 'page' ), true ) ) {
                $type = 'website';
            } else {
                // CPTs: use 'article' by default, filterable
                // WooCommerce products → og:type = product (og:type = og:product is standard)
                if ( get_post_type( $post_id ) === 'product' && function_exists( 'wc_get_product' ) ) {
                    $type = 'product';
                } else {
                    /**
                     * Filter: Open Graph type for posts/CPTs.
                     *
                     * @since 1.0.0
                     * @param string $type      OG type (default 'article').
                     * @param string $post_type Post type slug.
                     * @param int    $post_id   Post ID.
                     */
                    $type = apply_filters( 'htsfree_og_type', 'article', get_post_type( $post_id ), $post_id );
                }
            }

            // Image — Priority: 1) Custom OG image from SEO Panel, 2) Featured image
            $custom_og = get_post_meta( $post_id, '_hts_og_image', true );
            if ( $custom_og ) {
                $image = $custom_og;
                // Try to get dimensions from attachment
                $custom_og_id = attachment_url_to_postid( $custom_og );
                if ( $custom_og_id ) {
                    $img_att_id = (int) $custom_og_id;
                    $og_meta = wp_get_attachment_metadata( $custom_og_id );
                    if ( $og_meta && isset( $og_meta['width'], $og_meta['height'] ) ) {
                        $img_w = (int) $og_meta['width'];
                        $img_h = (int) $og_meta['height'];
                    }
                }
            } elseif ( has_post_thumbnail( $post_id ) ) {
                $img_id  = get_post_thumbnail_id( $post_id );
                $img_att_id = (int) $img_id;
                $image   = wp_get_attachment_image_url( $img_id, 'full' );
                $img_meta = wp_get_attachment_metadata( $img_id );
                if ( $img_meta && isset( $img_meta['width'], $img_meta['height'] ) ) {
                    $img_w = (int) $img_meta['width'];
                    $img_h = (int) $img_meta['height'];
                }
            }
        } elseif ( is_home() && ! is_front_page() ) {
            // Page des articles (Réglages > Lecture) : URL, titre et description
            // PROPRES. Auparavant cette page tombait dans la branche « accueil »
            // et sortait avec le title/description de la home (doublon indexable)
            // et un og:url pointant vers l'accueil, en contradiction avec la
            // canonical /blog/ émise par HTS lui-même.
            $blog_id = (int) get_option( 'page_for_posts' );
            if ( $blog_id ) {
                $title = $this->get_meta_title( $blog_id ) ?: get_the_title( $blog_id );
                $desc  = $this->get_meta_description( $blog_id );
                $url   = get_permalink( $blog_id );
            }
            if ( empty( $title ) ) {
                $title = get_bloginfo( 'name' );
            }
            $title = $this->suffixe_page( $title ); // v1.1.18 : « Page N » en page 2+.
            if ( empty( $url ) ) {
                $url = home_url( '/' );
            }
        } elseif ( is_front_page() || is_home() ) {
            // v1.1.18 : un reglage qui se resout en vide retombe sur le nom / le slogan du site
            // (avant : og:title vide). « Page N » ajoute au titre en page 2+.
            $title = $this->titre_accueil_reglage();
            if ( '' === $title ) $title = get_bloginfo( 'name' );
            $title = $this->suffixe_page( $title );
            $desc  = $this->description_accueil_reglage();
            if ( '' === $desc ) $desc = get_bloginfo( 'description' );
            $url   = home_url( '/' );
        } elseif ( $this->id_page_boutique() ) {
            // v1.1.18 : page Boutique WooCommerce. Elle tombait dans « autres archives » :
            // aucune meta description, et le titre saisi sur la page Boutique ignore. On lit
            // les metas saisies (HTS, puis import concurrent) de cette page. Sans saisie,
            // rien ne change : titre du coeur, pas de description.
            $shop_id    = $this->id_page_boutique();
            $shop_title = $this->get_meta_title( $shop_id );
            $title      = '' !== $shop_title ? $this->suffixe_page( $shop_title ) : wp_get_document_title();
            $desc       = $this->get_stored_meta_description( $shop_id );
            $url        = get_post_type_archive_link( 'product' );
            if ( ! $url ) {
                $url = get_permalink( $shop_id );
            }
        } elseif ( is_category() || is_tag() || is_tax() ) {
            $term  = get_queried_object();
            // v3.64.9 (G2): prefer stored HTS/competitor term-meta TITLE, else
            // fall back to the term name (zero regression for terms w/o meta).
            $stored_title = $term ? $this->get_term_meta_title( $term->term_id ) : '';
            $title = $stored_title !== '' ? $stored_title : ( $term ? $term->name : '' );
            $title = $this->suffixe_page( $title ); // v1.1.18 : « Page N » en page 2+.

            // v3.64.9 (G2): prefer stored term-meta DESCRIPTION, else fall back
            // to the trimmed term description (existing behavior preserved).
            $stored_desc = $term ? $this->get_term_meta_description( $term->term_id ) : '';
            if ( $stored_desc !== '' ) {
                $desc = $stored_desc;
            } elseif ( $term && $term->description ) {
                $raw = str_replace(
                    array( '</p>', '</div>', '</li>', '</h1>', '</h2>', '</h3>', '<br>', '<br/>', '<br />' ),
                    ' ', $term->description
                );
                $desc = wp_trim_words( wp_strip_all_tags( $raw ), 25, '...' );
            } else {
                $desc = '';
            }
            $url   = $term ? get_term_link( $term ) : '';
            if ( is_wp_error( $url ) ) {
                $url = ''; // v1.1.18 : jamais un WP_Error passe a esc_url().
            }

            // WC category thumbnail
            if ( $term && function_exists( 'wc_get_page_id' ) ) {
                $thumb_id = get_term_meta( $term->term_id, 'thumbnail_id', true );
                if ( $thumb_id ) {
                    $img_att_id = (int) $thumb_id;
                    $image = wp_get_attachment_image_url( $thumb_id, 'full' );
                }
            }
        } elseif ( is_search() ) {
            // v1.1.18 (report du payant, SRCH-1) : la recherche tombait dans « autres
            // archives », qui retire la query string ; or l'identite d'une recherche EST sa
            // query string. og:url y valait donc l'accueil. get_search_link() sans argument
            // lit le terme brut (pas la version echappee pour l'affichage) et suit la
            // structure de permaliens. Pas de canonique ici : choix du module canonique.
            $title = wp_get_document_title();
            $url   = ( '' !== (string) get_search_query( false ) ) ? get_search_link() : home_url( '/' );
        } else {
            // Other archives
            $title = wp_get_document_title();
            // v4.0.148 — URL canonique d'archive SANS (a) double-préfixe sur install en sous-répertoire
            // (home_url() ré-ajoutait le chemin home DÉJÀ présent dans REQUEST_URI → domaine/blog/blog/…)
            // ni (b) fuite de query string (utm/gclid/paramètres arbitraires reflétés dans og:url).
            // REQUEST_URI est relatif à la RACINE du domaine → on le combine au host DE CONFIANCE
            // (home_url, stocké en base — jamais le header Host, non fiable), query retirée.
            $req_path = strtok( (string) esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) ), '?' );
            $home_p   = wp_parse_url( home_url( '/' ) );
            if ( ! empty( $home_p['host'] ) ) {
                $scheme = $home_p['scheme'] ?? ( is_ssl() ? 'https' : 'http' );
                $port   = isset( $home_p['port'] ) ? ':' . (int) $home_p['port'] : '';
                $url    = $scheme . '://' . $home_p['host'] . $port . '/' . ltrim( (string) $req_path, '/' );
            } else {
                $url = home_url( (string) $req_path );
            }
        }

        // v1.1.18 : page 2+ d'une archive (accueil des articles, page des articles, terme,
        // Boutique, archive de type) : og:url pointait sur la page 1. On reprend la
        // canonique paginee du module canonique, deja auto-referente depuis la 1.1.16.
        if ( ! is_singular() && ! is_search() && is_paged()
            && class_exists( 'HTSFree_Canonical' ) && method_exists( 'HTSFree_Canonical', 'get_archive_canonical' ) ) {
            $url_paginee = HTSFree_Canonical::get_archive_canonical();
            if ( is_string( $url_paginee ) && '' !== $url_paginee ) {
                $url = $url_paginee;
            }
        }

        // Fallback image: HTS default OG image
        if ( empty( $image ) ) {
            $og_default = get_option( 'htsfree_og_default_image', '' );
            if ( $og_default ) {
                $image = $og_default;
                // v4.0.146 — ne PAS forcer 1200x630 en dur (crop social erroné si l'image diffère).
                // Vraies dimensions si c'est une pièce jointe locale ; sinon on OMET width/height
                // (l'attribut est optionnel — mieux vaut rien que de fausses dimensions).
                $img_w = 0; $img_h = 0;
                $og_att = function_exists( 'attachment_url_to_postid' ) ? attachment_url_to_postid( $og_default ) : 0;
                if ( $og_att ) {
                    $img_att_id = (int) $og_att;
                    $om = wp_get_attachment_metadata( $og_att );
                    if ( $om && isset( $om['width'], $om['height'] ) ) { $img_w = (int) $om['width']; $img_h = (int) $om['height']; }
                }
            }
        }

        // Fallback image: site logo
        if ( empty( $image ) ) {
            $logo_id = get_theme_mod( 'custom_logo' );
            if ( $logo_id ) {
                $img_att_id = (int) $logo_id;
                $image = wp_get_attachment_image_url( $logo_id, 'full' );
                $lm = wp_get_attachment_metadata( $logo_id );
                if ( $lm && isset( $lm['width'], $lm['height'] ) ) {
                    $img_w = (int) $lm['width'];
                    $img_h = (int) $lm['height'];
                }
            }
        }

        // Fallback image: site icon
        if ( empty( $image ) ) {
            $site_icon_id = get_option( 'site_icon' );
            if ( $site_icon_id ) {
                $img_att_id = (int) $site_icon_id;
                $image = wp_get_attachment_image_url( $site_icon_id, 'full' );
            }
        }

        // v4.0.148 — alt de l'image sociale (og:image:alt / twitter:image:alt, accessibilité +
        // signal social) : alt réel de la pièce jointe si l'URL est résoluble en pièce jointe locale,
        // sinon on retombera sur le titre au moment de l'émission.
        // v4.0.150 — RÉGRESSION .148 corrigée : ne JAMAIS déclencher attachment_url_to_postid()
        // (scan SQL guid LIKE non caché) au rendu front normal. On préfère l'ID de pièce jointe
        // DÉJÀ résolu en amont ($img_att_id). Sinon (image = URL brute : custom OG sans ID,
        // og_default externe…) on tente la résolution UNE fois puis on met le résultat en cache
        // (transient court par URL) ; à défaut d'ID on retombera sur og_title/sitename à l'émission.
        $img_alt = '';
        if ( ! empty( $image ) ) {
            if ( ! $img_att_id && function_exists( 'attachment_url_to_postid' ) ) {
                $alt_cache_key = 'htsfree_img_att_' . md5( (string) $image );
                $cached_att    = get_transient( $alt_cache_key );
                if ( false === $cached_att ) {
                    $cached_att = (int) attachment_url_to_postid( $image );
                    // Cache 12 h (y compris le résultat 0 = « pas une pièce jointe locale »)
                    // pour éviter de re-scanner le guid à chaque vue.
                    set_transient( $alt_cache_key, $cached_att, 12 * HOUR_IN_SECONDS );
                }
                $img_att_id = (int) $cached_att;
            }
            if ( $img_att_id ) {
                $img_alt = trim( (string) get_post_meta( $img_att_id, '_wp_attachment_image_alt', true ) );
            }
        }

        $locale   = get_locale();
        $sitename = get_bloginfo( 'name' );

        // v3.64.45: overrides sociaux PAR POST enfin rendus. Ces metas sont
        // sauvegardees par le SEO Panel et importees par le Migration Wizard
        // (Yoast/RankMath/AIOSEO) mais n'etaient jamais emises (audit 11/06).
        $og_title = $title;
        $og_desc  = $desc;
        $tw_title = '';
        $tw_desc  = '';
        if ( ! empty( $post_id ) && is_singular() ) {
            // v1.1.18 : ces valeurs, souvent importees de Yoast / Rank Math, passent enfin par
            // resolve_variables() (« %%title%% %%sep%% %%sitename%% » sortait tel quel). Une
            // valeur qui se resout en vide est ignoree : on garde le titre / la description.
            $ov = trim( $this->resolve_variables( (string) get_post_meta( $post_id, '_hts_og_title', true ), $post_id ) );
            if ( $ov !== '' ) $og_title = $ov;
            $ov = trim( $this->resolve_variables( (string) get_post_meta( $post_id, '_hts_og_description', true ), $post_id ) );
            if ( $ov !== '' ) $og_desc = $ov;
            $tw_title = trim( $this->resolve_variables( (string) get_post_meta( $post_id, '_hts_twitter_title', true ), $post_id ) );
            $tw_desc  = trim( $this->resolve_variables( (string) get_post_meta( $post_id, '_hts_twitter_description', true ), $post_id ) );
        }
        if ( $tw_title === '' ) $tw_title = $og_title;
        if ( $tw_desc === '' )  $tw_desc  = $og_desc;

        echo "\n<!-- Hack The SEO v" . ( defined( 'HTSFREE_VERSION' ) ? esc_html( HTSFREE_VERSION ) : '1.0.0' ) . " — HackTheSEO.com -->\n";

        // ── Meta Description ──
        if ( $desc ) {
            echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
        }

        // ── Open Graph ──
        echo '<meta property="og:locale" content="' . esc_attr( $locale ) . '" />' . "\n";
        echo '<meta property="og:type" content="' . esc_attr( $type ) . '" />' . "\n";
        if ( $og_title ) echo '<meta property="og:title" content="' . esc_attr( $og_title ) . '" />' . "\n";
        if ( $og_desc )  echo '<meta property="og:description" content="' . esc_attr( $og_desc ) . '" />' . "\n";
        if ( $url )   echo '<meta property="og:url" content="' . esc_url( $url ) . '" />' . "\n";
        echo '<meta property="og:site_name" content="' . esc_attr( $sitename ) . '" />' . "\n";

        if ( $image ) {
            echo '<meta property="og:image" content="' . esc_url( $image ) . '" />' . "\n";
            if ( $img_w && $img_h ) {
                echo '<meta property="og:image:width" content="' . esc_attr( $img_w ) . '" />' . "\n";
                echo '<meta property="og:image:height" content="' . esc_attr( $img_h ) . '" />' . "\n";
            }
            // Detect actual MIME type from URL extension
            $img_ext  = strtolower( pathinfo( wp_parse_url( $image, PHP_URL_PATH ) ?: '', PATHINFO_EXTENSION ) );
            $mime_map = array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'avif' => 'image/avif' );
            $img_mime = $mime_map[ $img_ext ] ?? 'image/jpeg';
            echo '<meta property="og:image:type" content="' . esc_attr( $img_mime ) . '" />' . "\n";
            // og:image:alt — alt de la pièce jointe, sinon le titre OG, sinon le nom du site.
            $og_img_alt = $img_alt !== '' ? $img_alt : ( $og_title !== '' ? $og_title : $sitename );
            if ( $og_img_alt !== '' ) {
                echo '<meta property="og:image:alt" content="' . esc_attr( $og_img_alt ) . '" />' . "\n";
            }
        }

        // Article specific OG
        if ( $type === 'article' && $post_id ) {
            echo '<meta property="article:published_time" content="' . esc_attr( get_the_date( 'c', $post_id ) ) . '" />' . "\n";
            echo '<meta property="article:modified_time" content="' . esc_attr( get_the_modified_date( 'c', $post_id ) ) . '" />' . "\n";
            $author = get_userdata( get_post_field( 'post_author', $post_id ) );
            if ( $author ) {
                echo '<meta property="article:author" content="' . esc_attr( $author->display_name ) . '" />' . "\n";
            }
            $cats = get_the_category( $post_id );
            if ( ! empty( $cats ) ) {
                echo '<meta property="article:section" content="' . esc_attr( $cats[0]->name ) . '" />' . "\n";
            }
            $tags = get_the_tags( $post_id );
            if ( ! empty( $tags ) ) {
                foreach ( array_slice( $tags, 0, 5 ) as $tag ) {
                    echo '<meta property="article:tag" content="' . esc_attr( $tag->name ) . '" />' . "\n";
                }
            }
        }

        // Product specific OG (WooCommerce)
        if ( $type === 'product' && $post_id && function_exists( 'wc_get_product' ) ) {
            $wc_product = wc_get_product( $post_id );
            if ( $wc_product ) {
                $price = $wc_product->get_price();
                if ( $price !== '' && $price !== null ) {
                    $currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR';
                    echo '<meta property="product:price:amount" content="' . esc_attr( $price ) . '" />' . "\n";
                    echo '<meta property="product:price:currency" content="' . esc_attr( $currency ) . '" />' . "\n";
                }
                $stock = $wc_product->get_stock_status();
                // v4.0.146 — valeurs de l'espace de noms OG product (« in stock »/« out of stock »/
                // « backorder ») au lieu des codes internes WooCommerce (instock/oos/pending) que ni
                // Facebook, ni Google Merchant, ni Pinterest ne reconnaissent.
                $avail = ( $stock === 'instock' ) ? 'in stock' : ( ( $stock === 'onbackorder' ) ? 'backorder' : 'out of stock' );
                echo '<meta property="product:availability" content="' . esc_attr( $avail ) . '" />' . "\n";
                // Brand
                $brands = wp_get_post_terms( $post_id, 'product_brand', array( 'fields' => 'names' ) );
                if ( is_wp_error( $brands ) || empty( $brands ) ) {
                    $brands = wp_get_post_terms( $post_id, 'pa_marque', array( 'fields' => 'names' ) );
                }
                if ( ! is_wp_error( $brands ) && ! empty( $brands ) ) {
                    echo '<meta property="product:brand" content="' . esc_attr( $brands[0] ) . '" />' . "\n";
                }
            }
        }

        // ── Twitter Cards ──
        $twitter_card = $image ? 'summary_large_image' : 'summary';
        echo '<meta name="twitter:card" content="' . esc_attr( $twitter_card ) . '" />' . "\n";
        if ( $tw_title ) echo '<meta name="twitter:title" content="' . esc_attr( $tw_title ) . '" />' . "\n";
        if ( $tw_desc )  echo '<meta name="twitter:description" content="' . esc_attr( $tw_desc ) . '" />' . "\n";
        if ( $image ) echo '<meta name="twitter:image" content="' . esc_url( $image ) . '" />' . "\n";
        if ( $image ) {
            $tw_img_alt = $img_alt !== '' ? $img_alt : ( $tw_title !== '' ? $tw_title : $sitename );
            if ( $tw_img_alt !== '' ) echo '<meta name="twitter:image:alt" content="' . esc_attr( $tw_img_alt ) . '" />' . "\n";
        }

        // Twitter site handle
        $twitter = $this->get_twitter_handle();
        if ( $twitter ) echo '<meta name="twitter:site" content="' . esc_attr( $twitter ) . '" />' . "\n";

        echo "<!-- /Hack The SEO -->\n";
    }

    /**
     * Get Twitter handle from various sources
     */
    private function get_twitter_handle() {
        // v1.1.15 : twitter:site attend « @compte ». Seule la branche Yoast ajoutait le « @ ».
        // Une URL de profil (x.com/compte, twitter.com/compte) est ramenee au compte.
        $h = self::normalize_twitter_handle( get_option( 'htsfree_twitter_handle', '' ) );
        if ( $h ) return $h;
        // Fallback: Rank Math
        $rm = get_option( 'rank-math-options-titles', array() );
        if ( ! empty( $rm['twitter_author_names'] ) ) return self::normalize_twitter_handle( $rm['twitter_author_names'] );
        // Fallback: Yoast
        $ys = get_option( 'wpseo_social', array() );
        if ( ! empty( $ys['twitter_site'] ) ) return '@' . ltrim( $ys['twitter_site'], '@' );
        return '';
    }

    /**
     * v1.1.15 — « compte », « @compte » ou « https://x.com/compte » → « @compte ».
     * Rend '' pour une valeur qui n'est pas un nom de compte X valide (1 a 15 caracteres).
     *
     * @param  string $raw Valeur saisie.
     * @return string
     */
    public static function normalize_twitter_handle( $raw ) {
        $h = trim( (string) $raw );
        if ( preg_match( '#^(?:https?://)?(?:www\.|mobile\.)?(?:twitter|x)\.com/@?([A-Za-z0-9_]{1,15})#i', $h, $m ) ) {
            $h = $m[1];
        }
        $h = ltrim( $h, '@' );
        return preg_match( '/^[A-Za-z0-9_]{1,15}$/', $h ) ? '@' . $h : '';
    }

    /* ═══════════════════════════════════════════════════════════════
     *  ARBITRAGE DES RECOUVREMENTS (FR-9 / D10)
     *
     *  Remplace l'ancienne « Full neutralization » (défaut ON), qui écrasait
     *  silencieusement Yoast/Rank Math dès qu'ils étaient actifs.
     *
     *  Règle : HTS ne neutralise une sortie concurrente QUE sur les modules
     *  dont il émet lui-même la sortie — c'est-à-dire sans concurrent, ou sur
     *  choix explicite de l'utilisateur. À défaut, HTS s'efface et ne touche
     *  à RIEN : le concurrent garde la main, aucune balise en double.
     * ═══════════════════════════════════════════════════════════════ */

    public function arbitrate_competitor_meta() {
        $owns_meta   = self::htsfree_owns( 'meta_tags' );
        $owns_schema = self::htsfree_owns( 'schema' );
        $owns_canon  = self::htsfree_owns( 'canonical' );
        // v1.1.24 : module Schema coupe par le client : le JSON-LD du concurrent est le seul
        // balisage de la page, on ne le vide plus.
        $mod_schema = get_option( 'htsfree_module_schema', '1' );
        if ( '0' === $mod_schema || 0 === $mod_schema || false === $mod_schema ) {
            $owns_schema = false;
        }
        // v1.1.24 : module Canonique eteint : on ne vide plus la canonique de Rank Math,
        // Yoast ou SEOPress, sinon la page n'en a plus aucune.
        $hts_emet_canonique = $owns_canon && '1' === (string) get_option( 'htsfree_module_canonical', '1' );

        // Le buffer wp_head ne retire le JSON-LD concurrent que si HTS émet le sien.
        $this->buffer_strip_jsonld = $owns_schema;

        // v3.32.17 Patch NN Volet 3.1 — HTS émet-il son propre robots sur cette requête ?
        // Sur singular/home toujours. Sur les archives, seulement si hts_robots_global
        // porte une règle. Sinon on garde la balise robots du concurrent, pour que le
        // noindex du client sur les archives survive.
        $hts_handles_robots = self::htsfree_owns( 'robots' );
        if ( $hts_handles_robots && ! ( is_singular() || is_front_page() || is_home() ) ) {
            $g = get_option( 'htsfree_robots_global', array() );
            if ( ! is_array( $g ) ) { $g = array(); }
            if ( is_category() )      $hts_handles_robots = ! empty( $g['category'] );
            elseif ( is_tag() )       $hts_handles_robots = ! empty( $g['post_tag'] );
            elseif ( is_author() )    $hts_handles_robots = ! empty( $g['author'] );
            elseif ( is_date() )      $hts_handles_robots = ! empty( $g['date'] );
            elseif ( is_search() )    $hts_handles_robots = ! empty( $g['search'] );
            else                      $hts_handles_robots = false;
        }

        // ══════════════════════════════════════════════════════════
        //  RANK MATH
        // ══════════════════════════════════════════════════════════
        if ( class_exists( 'RankMath' ) ) {
            // Head::head() émet title + description + OG + canonical + robots d'un
            // seul bloc : on ne le retire que si HTS reprend TOUTES ces sorties.
            if ( $owns_meta && $owns_canon && $hts_handles_robots ) {
                $head = \RankMath\Frontend\Head::class ?? null;
                if ( $head && method_exists( $head, 'get' ) ) {
                    remove_action( 'wp_head', array( \RankMath\Frontend\Head::get(), 'head' ), 1 );
                }
            }
            if ( $owns_meta ) {
                add_filter( 'rank_math/frontend/title', '__return_empty_string', 999 );
                add_filter( 'rank_math/frontend/description', '__return_empty_string', 999 );
                add_filter( 'rank_math/opengraph/facebook', '__return_false', 999 );
                add_filter( 'rank_math/opengraph/twitter', '__return_false', 999 );
            }
            if ( $owns_schema ) {
                // RM émet son JSON-LD via une classe JsonLD séparée en wp_footer.
                add_filter( 'rank_math/json_ld', '__return_empty_array', 999 );
                if ( class_exists( 'RankMath\\Schema\\JsonLD' ) ) {
                    remove_all_actions( 'rank_math/json_ld' );
                }
            }
            if ( $hts_emet_canonique ) {
                add_filter( 'rank_math/frontend/canonical', '__return_empty_string', 999 );
            }
            if ( $hts_handles_robots ) {
                add_filter( 'rank_math/frontend/robots', '__return_empty_array', 999 );
            }
        }

        // ══════════════════════════════════════════════════════════
        //  YOAST (supporte Yoast 20+)
        // ══════════════════════════════════════════════════════════
        if ( defined( 'WPSEO_VERSION' ) ) {
            if ( $owns_meta ) {
                // Legacy : WPSEO_Frontend (Yoast < 20)
                add_filter( 'wpseo_title', '__return_empty_string', 999 );
                add_filter( 'wpseo_metadesc', '__return_empty_string', 999 );
                add_filter( 'wpseo_opengraph_url', '__return_empty_string', 999 );
                if ( class_exists( 'WPSEO_Frontend' ) && method_exists( 'WPSEO_Frontend', 'get_instance' ) ) {
                    $front = WPSEO_Frontend::get_instance();
                    remove_action( 'wpseo_head', array( $front, 'head' ), 1 );
                }
                // Yoast 20+ : presenters + social metadata
                add_filter( 'wpseo_output_social_metadata', '__return_false', 999 );
            }
            if ( $owns_schema ) {
                add_filter( 'wpseo_json_ld_output', '__return_empty_array', 999 );
                add_filter( 'wpseo_schema_graph', '__return_empty_array', 999 );
            }
            if ( $hts_emet_canonique ) {
                add_filter( 'wpseo_canonical', '__return_empty_string', 999 );
            }
            if ( $hts_handles_robots ) {
                add_filter( 'wpseo_robots', '__return_empty_string', 999 );
                add_filter( 'wpseo_robots_array', '__return_empty_array', 999 );
            }
            // wpseo_head vide TOUTE la sortie Yoast (metas + canonical + robots) :
            // réservé au cas où HTS reprend l'ensemble.
            if ( $owns_meta && $owns_canon && $hts_handles_robots ) {
                add_filter( 'wpseo_head', '__return_empty_string', 999 );
            }
        }

        // ══════════════════════════════════════════════════════════
        //  AIOSEO
        // ══════════════════════════════════════════════════════════
        if ( function_exists( 'aioseo' ) ) {
            // aioseo_disable coupe tout (metas + canonical + robots) : même réserve.
            if ( $owns_meta && $owns_canon && $hts_handles_robots ) {
                add_filter( 'aioseo_disable', '__return_true' );
                // v1.1.24 : AIOSEO pose sa reecriture du titre au crochet « wp », avant
                // ce wp_head:0 ; aioseo_disable arrive trop tard pour elle : le <title>
                // servi restait celui d'AIOSEO.
                if ( is_object( aioseo() ) && isset( aioseo()->head ) && is_object( aioseo()->head ) ) {
                    remove_filter( 'pre_get_document_title', array( aioseo()->head, 'getTitle' ), 99999 );
                    remove_filter( 'wp_title', array( aioseo()->head, 'getTitle' ), 99999 );
                }
            }
            if ( $owns_schema ) {
                add_filter( 'aioseo_schema_output', '__return_empty_array', 999 );
            }
        }

        // ══════════════════════════════════════════════════════════
        //  SEOPRESS
        // ══════════════════════════════════════════════════════════
        if ( defined( 'SEOPRESS_VERSION' ) ) {
            // v1.1.24 : une seule balise canonical (sinon la sienne et la notre).
            if ( $hts_emet_canonique ) {
                add_filter( 'seopress_titles_canonical', '__return_empty_string', 999 );
            }
            // v1.1.24 : robots seulement si HTS en ecrit une (sinon celle de SEOPress reste).
            if ( $hts_handles_robots ) {
                add_filter( 'seopress_titles_robots', '__return_empty_string', 999 );
            }
            if ( $owns_meta ) {
                remove_action( 'wp_head', 'seopress_social_og_metatags' );
                remove_action( 'wp_head', 'seopress_social_twitter_metatags' );
            }
            if ( $owns_schema ) {
                add_filter( 'seopress_schemas_auto_output', '__return_false', 999 );
                add_filter( 'seopress_jsonld_output', '__return_empty_array', 999 );
            }
        }

        // ══════════════════════════════════════════════════════════
        //  THÈMES & PLUGINS NON-SEO — doublons d'OG
        //  Uniquement quand HTS émet ses propres OG : sinon ces tags sont la
        //  seule sortie sociale de la page, on n'y touche pas.
        // ══════════════════════════════════════════════════════════
        if ( $owns_meta ) {

            // Jetpack (module Open Graph)
            if ( class_exists( 'Jetpack' ) ) {
                add_filter( 'jetpack_enable_open_graph', '__return_false', 999 );
                remove_action( 'wp_head', 'jetpack_og_tags' );
            }

            // WooCommerce — v3.12.0 : retire aussi les og des structured data WC
            remove_action( 'wp_head', 'wc_page_meta_tags' );
            if ( class_exists( 'WooCommerce' ) ) {
                // WC 3.x+ : les structured data incluent des og sur les fiches produit
                if ( class_exists( 'WC_Structured_Data' ) ) {
                    $wc_sd = method_exists( 'WC_Structured_Data', 'get_instance' ) ? WC_Structured_Data::get_instance() : null;
                    if ( $wc_sd ) {
                        remove_action( 'wp_head', array( $wc_sd, 'output_structured_data' ), 20 );
                    }
                }
                // og du thème Storefront
                remove_action( 'wp_head', 'storefront_social_meta', 20 );
            }

            // Genesis framework
            remove_action( 'wp_head', 'genesis_open_graph_meta' );
            remove_action( 'genesis_meta', 'genesis_open_graph_meta' );

            // og de thème via wp_head
            remove_action( 'wp_head', 'flavor_open_graph', 99 );
            remove_action( 'wp_head', 'developer_og_tags' );

            // Thème The7 — injecte ses og via presscore_meta_open_graph()
            remove_action( 'wp_head', 'presscore_meta_open_graph' );
            remove_action( 'wp_head', 'dt_meta_open_graph' );
            add_filter( 'presscore_og_tags', '__return_empty_array', 999 );

            // Elementor — peut injecter des og selon la configuration
            if ( defined( 'ELEMENTOR_VERSION' ) ) {
                add_filter( 'elementor/frontend/open_graph', '__return_false', 999 );
            }

            // Le buffer de nettoyage des og/description résiduels est enregistré
            // dans init() : un add_action posé ici, depuis un callback wp_head:0
            // déjà en cours, arriverait trop tard (WP_Hook itère une copie de la
            // file de priorité 0) — le START serait sauté et le END ferait un
            // ob_get_clean() sur un buffer qui ne lui appartient pas.
        }
    }

    /**
     * Start output buffering to strip duplicate OG tags from themes/plugins.
     * Only buffers wp_head output.
     */
    public function start_og_cleanup_buffer() {
        $this->og_buffer_level = ob_start() ? ob_get_level() : 0;
    }

    /**
     * End output buffer and strip any OG/Twitter meta tags not inside our marker block.
     * Only processes wp_head output.
     */
    public function end_og_cleanup_buffer() {
        // Garde d'appariement : on ne ferme QUE le buffer ouvert par notre START,
        // jamais celui d'un tiers ouvert entre-temps (ni aucun si START n'a pas tourné).
        if ( ! $this->og_buffer_level || ob_get_level() !== $this->og_buffer_level ) {
            $this->og_buffer_level = 0;
            return;
        }
        $this->og_buffer_level = 0;

        $html = ob_get_clean();
        if ( empty( $html ) ) {
            return;
        }

        // Find our block markers
        $start_marker = '<!-- Hack The SEO v';
        $end_marker   = '<!-- /Hack The SEO -->';
        $start_pos    = strpos( $html, $start_marker );
        $end_pos      = strpos( $html, $end_marker );

        if ( $start_pos === false || $end_pos === false ) {
            // Our block not found — don't touch anything
            echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Full-document head buffer passthrough (output buffering interception): the surrounding markup IS the page being served and cannot be re-escaped; the only fragment we inject ($ours) is built with esc_attr()/esc_url() upstream.
            return;
        }

        $end_pos += strlen( $end_marker );

        // Split HTML into: before our block | our block | after our block
        $before = substr( $html, 0, $start_pos );
        $ours   = substr( $html, $start_pos, $end_pos - $start_pos );
        $after  = substr( $html, $end_pos );

        // Pattern to match OG and Twitter meta tags
        $og_pattern = '/<meta[^>]+(?:property=["\']og:|name=["\']twitter:)[^>]*>\s*\n?/i';

        // Strip from before and after our block only
        $before_clean = preg_replace( $og_pattern, '', $before );
        $after_clean  = preg_replace( $og_pattern, '', $after );

        // Also strip duplicate meta descriptions (not inside our block).
        // UNIQUEMENT si notre bloc en contient une : sur les archives auteur/date/
        // CPT, la recherche et les 404, HTS n'émet AUCUNE description — on effaçait
        // alors celle du thème sans la remplacer, et la page se retrouvait sans
        // aucune description dans les SERP et les aperçus sociaux.
        if ( false !== stripos( $ours, 'name="description"' ) ) {
            $desc_pattern = '/<meta[^>]+name=["\']description["\'][^>]*>\s*\n?/i';
            $before_clean = preg_replace( $desc_pattern, '', $before_clean );
            $after_clean  = preg_replace( $desc_pattern, '', $after_clean );
        }

        // FR-9 — Le JSON-LD concurrent n'est retiré que si HTS émet le sien
        // (module schema arbitré séparément des metas). Sinon on laisse passer.
        if ( ! $this->buffer_strip_jsonld ) {
            if ( null === $before_clean ) $before_clean = $before;
            if ( null === $after_clean )  $after_clean  = $after;
            echo $before_clean . $ours . $after_clean; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Full-document head buffer passthrough (output buffering interception): the surrounding markup IS the page being served and cannot be re-escaped; the only fragment we inject ($ours) is built with esc_attr()/esc_url() upstream.
            return;
        }

        // Also strip competitor SEO JSON-LD from wp_head (Yoast, Rank Math, AIOSEO, SEOPress)
        // IMPORTANT: Only strip schemas from known SEO plugins. Preserve schemas from
        // MEC, WooCommerce, The Events Calendar, and any other non-SEO plugins.
        $jsonld_pattern = '/(?:<!--[^>]*-->\\s*)?<script[^>]*type=["\']application\/ld\+json["\'][^>]*>.*?<\/script>\\s*/si';

        // Signatures of known SEO competitor JSON-LD (safe to strip)
        $competitor_signatures = array(
            'yoast-schema-graph',   // Yoast
            'rank-math',            // Rank Math
            'rank_math',            // Rank Math variant
            'aioseo',               // AIOSEO
            'seopress',             // SEOPress
            'schema-graph-piece',   // Yoast internals
        );

        $strip_competitor_jsonld = function( $m ) use ( $competitor_signatures ) {
            $block = $m[0];
            // Always keep HTS blocks
            if ( strpos( $block, 'HackTheSEO' ) !== false || strpos( $block, 'Hack The SEO' ) !== false || strpos( $block, 'HTS Light' ) !== false ) return $block;
            // Only strip if it matches a known SEO competitor
            foreach ( $competitor_signatures as $sig ) {
                if ( stripos( $block, $sig ) !== false ) return '';
            }
            // Preserve everything else (MEC, WooCommerce, theme, other plugins)
            return $block;
        };

        // v4.0.118 BUG-CRIT-18 — préserver la valeur précédente si PCRE échoue (null) au lieu de vider le head/OG
        $bc = preg_replace_callback( $jsonld_pattern, $strip_competitor_jsonld, $before_clean );
        if ( null !== $bc ) $before_clean = $bc;
        $ac = preg_replace_callback( $jsonld_pattern, $strip_competitor_jsonld, $after_clean );
        if ( null !== $ac ) $after_clean  = $ac;

        // Ultime filet : ne jamais émettre un head vidé si une regex a échoué en amont
        if ( null === $before_clean ) $before_clean = $before;
        if ( null === $after_clean )  $after_clean  = $after;
        echo $before_clean . $ours . $after_clean; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Full-document head buffer passthrough (output buffering interception): the surrounding markup IS the page being served and cannot be re-escaped; the only fragment we inject ($ours) is built with esc_attr()/esc_url() upstream.
    }

    /* ═══════════════════════════════════════════════════════════════
     *  ALT TEXT AUTO-FILL
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * On post save: find images in content missing alt text,
     * auto-generate from filename, post title, or focus keyword.
     */
    public function auto_fill_image_alts( $post_id, $post ) {
        if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) return;
        if ( $post->post_status !== 'publish' ) return;

        $content = $post->post_content;
        $updated = false;

        // Find images in content
        // v1.1.18 : motif sensible aux guillemets. '/<img[^>]+>/si'
        // s'arretait au premier '>' rencontre, y compris dans une valeur d'attribut
        // (title="Accueil > Bureaux") : l'alt existant n'etait plus vu et un second attribut
        // alt etait ajoute en tete de balise, celui que le navigateur retient.
        if ( ! preg_match_all( '/<img(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/si', $content, $imgs ) ) return;

        $focus_kw = get_post_meta( $post_id, '_hts_focus_keyword', true );
        if ( ! $focus_kw ) $focus_kw = get_post_meta( $post_id, 'rank_math_focus_keyword', true );
        if ( ! $focus_kw ) $focus_kw = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );

        foreach ( $imgs[0] as $img_tag ) {
            // Skip if already has non-empty alt
            // v1.1.18 : attribut alt reconnu quelle que soit la casse et avec des espaces
            // autour du « = » (jamais un data-alt) ; sinon un second alt etait ajoute.
            if ( preg_match( '/\salt\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $img_tag, $alt_match ) ) {
                $alt_existant = $alt_match[1] . ( isset( $alt_match[2] ) ? $alt_match[2] : '' ) . ( isset( $alt_match[3] ) ? $alt_match[3] : '' );
                if ( '' !== trim( $alt_existant ) ) continue;
            }

            // Extract src to find attachment
            if ( ! preg_match( '/src=["\']([^"\']+)["\']/i', $img_tag, $src_match ) ) continue;
            $src = $src_match[1];

            // Generate alt text
            $alt = $this->generate_alt_text( $src, $post->post_title, $focus_kw );
            if ( empty( $alt ) ) continue;

            // Update in content
            // v1.1.18 : remplacement par rappel (un « $1 » ou un antislash dans l'alt n'est
            // jamais interprete) ; un alt vide est rempli, un alt absent est ajoute, un alt
            // sans valeur (« <img alt> ») est laisse tel quel : jamais deux attributs alt.
            $alt_attr = 'alt="' . esc_attr( $alt ) . '"';
            $new_tag  = $img_tag;
            if ( preg_match( '/\salt\s*=\s*(?:""|\'\')/i', $img_tag ) ) {
                // Replace empty alt
                $new_tag = preg_replace_callback(
                    '/(\s)alt\s*=\s*(?:""|\'\')/i',
                    function ( $m ) use ( $alt_attr ) {
                        return $m[1] . $alt_attr;
                    },
                    $img_tag,
                    1
                );
            } elseif ( ! preg_match( '/\salt(?=[\s=\/>])/i', $img_tag ) ) {
                // Add alt attribute
                $new_tag = preg_replace_callback(
                    '/^<img/i',
                    function ( $m ) use ( $alt_attr ) {
                        return $m[0] . ' ' . $alt_attr;
                    },
                    $img_tag,
                    1
                );
            }

            if ( $new_tag !== $img_tag ) {
                $content = str_replace( $img_tag, $new_tag, $content );
                $updated = true;
            }

            // Also update the attachment meta
            $attach_id = $this->get_attachment_id_from_url( $src );
            if ( $attach_id ) {
                $existing_alt = get_post_meta( $attach_id, '_wp_attachment_image_alt', true );
                if ( empty( $existing_alt ) ) {
                    update_post_meta( $attach_id, '_wp_attachment_image_alt', $alt );
                }
            }
        }

        // Also update featured image alt
        if ( has_post_thumbnail( $post_id ) ) {
            $thumb_id  = get_post_thumbnail_id( $post_id );
            $thumb_alt = get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
            if ( empty( $thumb_alt ) ) {
                $alt = $this->generate_alt_text( '', $post->post_title, $focus_kw, true );
                if ( $alt ) update_post_meta( $thumb_id, '_wp_attachment_image_alt', $alt );
            }
        }

        // Save updated content
        if ( $updated ) {
            remove_action( 'save_post', array( $this, 'auto_fill_image_alts' ), 20 );
            // v1.1.18 : $content sort de $post->post_content, donc
            // non slashe, et wp_insert_post() applique wp_unslash() avant d'ecrire. Sans
            // wp_slash(), chaque enregistrement retirait un niveau d'antislash du contenu.
            $upd = wp_update_post( array( 'ID' => $post_id, 'post_content' => wp_slash( $content ) ) );
            add_action( 'save_post', array( $this, 'auto_fill_image_alts' ), 20, 2 );
            if ( is_wp_error( $upd ) || 0 === $upd ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( 'Meta Tags: failed to save alts for post #' . $post_id, 'warning', 'meta-tags' );
                }
            }
        }
    }

    /**
     * Generate meaningful alt text
     */
    private function generate_alt_text( $src, $post_title, $focus_kw, $is_featured = false ) {
        // Priority 1: focus keyword + context
        if ( $focus_kw ) {
            if ( $is_featured ) {
                return $focus_kw . ' — ' . $post_title;
            }
            return $focus_kw;
        }

        // Priority 2: filename cleanup
        if ( $src ) {
            $filename = pathinfo( wp_parse_url( $src, PHP_URL_PATH ), PATHINFO_FILENAME );
            // Clean: remove dimensions, hashes, common prefixes
            $filename = preg_replace( '/-\d+x\d+$/', '', $filename );
            $filename = preg_replace( '/-[a-f0-9]{8,}$/', '', $filename );
            $filename = str_replace( array( '-', '_' ), ' ', $filename );
            $filename = ucfirst( trim( $filename ) );
            if ( mb_strlen( $filename ) > 5 ) return $filename;
        }

        // Priority 3: post title
        if ( $post_title ) return $post_title;

        return '';
    }

    /**
     * Get attachment ID from URL
     */
    private function get_attachment_id_from_url( $url ) {
        global $wpdb;
        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! $path ) return 0;
        // Remove size suffix
        $path = preg_replace( '/-\d+x\d+\./', '.', $path );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Attachment-ID reverse lookup by guid on the core posts table; the value is bound via $wpdb->prepare() and no core API maps a (possibly resized) image URL to its attachment ID. Runs only on save_post (admin), so per-request object caching is not applicable.
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE guid LIKE %s AND post_type = 'attachment' LIMIT 1",
            '%' . $wpdb->esc_like( $path )
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $id;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  META BOX — Post editor
     * ═══════════════════════════════════════════════════════════════ */

    public function add_meta_box() {
        add_meta_box(
            'hts-meta-tags',
 'HTS — Meta SEO',
            array( $this, 'render_meta_box' ),
            array( 'post', 'page' ),
            'normal',
            'high'
        );
    }

    /**
     * Feuille de la boîte « HTS — Meta SEO ».
     *
     * Même portée qu'avant : la boîte n'est déclarée que pour « post » et
     * « page » (voir add_meta_box ci-dessus), le CSS ne sort donc que sur
     * l'écran d'édition de ces deux types.
     *
     * @param string $hook_suffix Écran courant.
     * @return void
     */
    public function enqueue_meta_box_css( $hook_suffix ) {
        if ( 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || ! in_array( $screen->post_type, array( 'post', 'page' ), true ) ) {
            return;
        }
        // La boîte peut avoir été retirée par remove_meta_box() — c'est le cas
        // par défaut, le panneau SEO la remplace. Elle ne rend alors rien, et
        // son CSS ne doit pas sortir non plus : sans ce contrôle on ajouterait
        // au <head> de chaque écran d'édition une feuille qui ne style rien.
        // Le registre est déjà rempli ici : le coeur déclenche add_meta_boxes
        // dans edit-form-advanced.php AVANT d'inclure admin-header.php, donc
        // avant admin_enqueue_scripts.
        global $wp_meta_boxes;
        $presente = false;
        if ( ! empty( $wp_meta_boxes[ $screen->post_type ]['normal'] ) ) {
            foreach ( (array) $wp_meta_boxes[ $screen->post_type ]['normal'] as $boites ) {
                if ( ! empty( $boites['hts-meta-tags'] ) ) {
                    $presente = true;
                    break;
                }
            }
        }
        if ( ! $presente ) {
            return;
        }
        // Corps en nowdoc : aucune interpolation, la feuille part octet pour
        // octet. Aucun tampon de sortie a refermer.
        $hts_meta_box_css = <<<'HTSCSS'
            .hts-meta-field { margin-bottom:16px; }
            .hts-meta-field label { display:block; font-weight:600; margin-bottom:4px; font-size:13px; }
            .hts-meta-field input, .hts-meta-field textarea { width:100%; padding:8px 12px; border:1px solid #ddd; border-radius:6px; font-size:14px; }
            .hts-meta-field textarea { height:60px; resize:vertical; }
            .hts-meta-counter { font-size:11px; color:#888; margin-top:4px; }
            .hts-meta-counter.warn { color:#e67e22; }
            .hts-meta-counter.danger { color:#e74c3c; }
            .hts-meta-source { display:inline-block; font-size:11px; padding:2px 8px; border-radius:10px; margin-left:8px; }
            .hts-meta-source.hts { background:#d4f5d0; color:#2d7d2a; }
            .hts-meta-source.concurrent { background:#ffeaa7; color:#856404; }
            .hts-meta-source.auto { background:#e8e8e8; color:#666; }
            .hts-meta-preview { background:#fff; border:1px solid #e0e0e0; border-radius:8px; padding:16px; margin-top:16px; }
            .hts-meta-preview .serp-title { color:#1a0dab; font-size:18px; text-decoration:underline; cursor:pointer; }
            .hts-meta-preview .serp-url { color:#006621; font-size:14px; margin:2px 0; }
            .hts-meta-preview .serp-desc { color:#545454; font-size:13px; }
HTSCSS;

        htsfree_inline_css( $hts_meta_box_css );
    }

    public function render_meta_box( $post ) {
        wp_nonce_field( 'htsfree_meta_tags_save', '_hts_meta_tags_nonce' );

        $title = get_post_meta( $post->ID, '_hts_meta_title', true );
        $desc  = get_post_meta( $post->ID, '_hts_meta_description', true );

        // Show current source
        $title_source = 'auto';
        $desc_source  = 'auto';
        if ( ! empty( $title ) ) $title_source = 'hts';
        elseif ( $this->get_competitor_meta( $post->ID, 'title' ) ) $title_source = 'concurrent';
        if ( ! empty( $desc ) ) $desc_source = 'hts';
        elseif ( $this->get_competitor_meta( $post->ID, 'desc' ) ) $desc_source = 'concurrent';

        $preview_title = $this->get_meta_title( $post->ID ) ?: $post->post_title . ' ' . $this->sep . ' ' . get_bloginfo( 'name' );
        $preview_desc  = $this->get_meta_description( $post->ID );
        ?>
        <div class="hts-meta-field">
            <label>
                Meta Title
                <span class="hts-meta-source <?php echo esc_attr( $title_source ); ?>">
                    <?php echo $title_source === 'hts' ? esc_html__( 'Custom', 'hack-the-seo' ) : ( $title_source === 'concurrent' ? esc_html__( 'Imported', 'hack-the-seo' ) : esc_html__( 'Auto', 'hack-the-seo' ) ); ?>
                </span>
            </label>
            <input type="text" name="hts_meta_title" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php echo esc_attr( $preview_title ); ?>" oninput="htsMetaCount(this, 60, '.hts-title-count')">
            <div class="hts-meta-counter hts-title-count"><?php echo (int) mb_strlen( $preview_title ); ?>/60 <?php echo esc_html__( 'characters', 'hack-the-seo' ); ?></div>
            <small style="color:#999;">Variables: %title%, %sep%, %sitename%, %category%, %focuskw%</small>
        </div>
        <div class="hts-meta-field">
            <label>
                Meta Description
                <span class="hts-meta-source <?php echo esc_attr( $desc_source ); ?>">
                    <?php echo $desc_source === 'hts' ? esc_html__( 'Custom', 'hack-the-seo' ) : ( $desc_source === 'concurrent' ? esc_html__( 'Imported', 'hack-the-seo' ) : esc_html__( 'Auto', 'hack-the-seo' ) ); ?>
                </span>
            </label>
            <textarea name="hts_meta_description" placeholder="<?php echo esc_attr( $preview_desc ); ?>" oninput="htsMetaCount(this, 155, '.hts-desc-count')"><?php echo esc_textarea( $desc ); ?></textarea>
            <div class="hts-meta-counter hts-desc-count"><?php echo (int) mb_strlen( $preview_desc ); ?>/155 <?php echo esc_html__( 'characters', 'hack-the-seo' ); ?></div>
        </div>
        <div class="hts-meta-preview">
            <div style="font-size:11px;color:#999;margin-bottom:8px;"><?php echo esc_html__( 'Google SERP preview:', 'hack-the-seo' ); ?></div>
            <div class="serp-title"><?php echo esc_html( $preview_title ); ?></div>
            <div class="serp-url"><?php echo esc_url( get_permalink( $post->ID ) ); ?></div>
            <div class="serp-desc"><?php echo esc_html( $preview_desc ); ?></div>
        </div>
        <?php
        // Corps en nowdoc : aucune interpolation. La chaine traduite est posee
        // en jeton puis remplacee par strtr(), le JS part octet pour octet.
        // Aucun tampon de sortie a refermer.
        //
        // htsMetaCount est appelée par des attributs oninput : la définir depuis
        // le pied de page suffit, l'appel n'a lieu qu'à la saisie. Les compteurs
        // affichés au chargement sont, eux, calculés côté serveur.
        $hts_meta_count_js = <<<'HTSJS'
        function htsMetaCount(el, max, target) {
            var len = el.value.length || el.placeholder.length;
            var counter = document.querySelector(target);
            if (!counter) return;
            counter.textContent = len + '/' + max + ' __HTS_T_CHARACTERS__';
            counter.className = 'hts-meta-counter' + (len > max ? ' danger' : (len > max * 0.9 ? ' warn' : ''));
        }
HTSJS;

        $hts_meta_count_js = strtr(
            $hts_meta_count_js,
            array(
                '__HTS_T_CHARACTERS__' => esc_js( __( 'characters', 'hack-the-seo' ) ),
            )
        );

        htsfree_inline_js( $hts_meta_count_js );
    }

    private function get_competitor_meta( $post_id, $type ) {
        $keys = $type === 'title'
            ? array( 'rank_math_title', '_yoast_wpseo_title', '_seopress_titles_title' )
            : array( 'rank_math_description', '_yoast_wpseo_metadesc', '_seopress_titles_desc' );
        foreach ( $keys as $k ) {
            $v = get_post_meta( $post_id, $k, true );
            if ( ! empty( $v ) ) return $v;
        }
        return '';
    }

    public function save_meta_box( $post_id, $post ) {
        if ( ! isset( $_POST['_hts_meta_tags_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_hts_meta_tags_nonce'] ) ), 'htsfree_meta_tags_save' ) ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) return;
        // v4.1.21 — Garde anti-fuite $_POST : n'appliquer le formulaire que si save_post concerne bien le
        // post soumis. Un wp_update_post programmatique sur une autre page (maillage cocon) redéclenche ce
        // handler et, sans cette garde, écrit les metas du post en cours sur la page sœur.
        if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id ) return;

        $title = sanitize_text_field( wp_unslash( $_POST['hts_meta_title'] ?? '' ) );
        $desc  = sanitize_textarea_field( wp_unslash( $_POST['hts_meta_description'] ?? '' ) );

        // P2 #26: Truncate meta title/desc to SEO-safe lengths
        // v3.33.1 B4: word-boundary + orphan-stopword aware
        if ( $title && mb_strlen( $title ) > 65 ) {
            $title = $this->clean_truncate_meta( $title, 60 );
        }
        if ( $desc && mb_strlen( $desc ) > 160 ) {
            $desc = $this->clean_truncate_meta( $desc, 155 );
        }

        // v1.1.25 : une valeur retouchee ici ne suit plus l'extension d'ou elle a ete reprise.
        if ( class_exists( 'HTSFree_Migration_Wizard' ) && method_exists( 'HTSFree_Migration_Wizard', 'oublier_copie' ) ) {
            if ( $title !== (string) get_post_meta( $post_id, '_hts_meta_title', true ) ) {
                HTSFree_Migration_Wizard::oublier_copie( $post_id, '_hts_meta_title' );
            }
            if ( $desc !== (string) get_post_meta( $post_id, '_hts_meta_description', true ) ) {
                HTSFree_Migration_Wizard::oublier_copie( $post_id, '_hts_meta_description' );
            }
        }

        if ( $title ) update_post_meta( $post_id, '_hts_meta_title', $title );
        else delete_post_meta( $post_id, '_hts_meta_title' );

        if ( $desc ) update_post_meta( $post_id, '_hts_meta_description', $desc );
        else delete_post_meta( $post_id, '_hts_meta_description' );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  AJAX — Preview
     * ═══════════════════════════════════════════════════════════════ */

    public function ajax_preview() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();
        $post_id = absint( $_POST['post_id'] ?? 0 );
        if ( ! $post_id ) wp_send_json_error();

        wp_send_json_success( array(
            'title'       => $this->get_meta_title( $post_id ) ?: get_the_title( $post_id ) . ' ' . $this->sep . ' ' . get_bloginfo( 'name' ),
            'description' => $this->get_meta_description( $post_id ),
            'url'         => get_permalink( $post_id ),
        ) );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  PUBLIC API
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * Scan all published posts for missing meta descriptions
     */
    public function get_missing_meta_stats() {
        global $wpdb;
        $total = (int) wp_count_posts()->publish;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate COUNT over the core postmeta table for an admin stats screen; static SQL with no user input. A WP_Query/meta_query equivalent would load every post into memory, whereas a direct COUNT is the intended, lighter approach.
        $with_desc = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
             WHERE meta_key IN ('_hts_meta_description','rank_math_description','_yoast_wpseo_metadesc','_seopress_titles_desc')
             AND meta_value != ''"
        );
        $with_title = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
             WHERE meta_key IN ('_hts_meta_title','rank_math_title','_yoast_wpseo_title','_seopress_titles_title')
             AND meta_value != ''"
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return array(
            'total'          => $total,
            'with_title'     => $with_title,
            'missing_title'  => $total - $with_title,
            'with_desc'      => $with_desc,
            'missing_desc'   => $total - $with_desc,
        );
    }

    /* =========================================================================
     * REL PREV / NEXT — Pagination hints for search engines
     * WordPress removed these in 5.3+. Google says they're a "hint",
     * still useful for crawl budget and page discovery.
     * ====================================================================== */

    /**
     * Inject <link rel="prev"> and <link rel="next"> for paginated content.
     * Covers: archive pages, paginated single posts (<!--nextpage-->).
     */
    public function inject_rel_prev_next() {
		// Idempotence : certains thèmes exécutent wp_head deux fois.
		if ( ! function_exists( 'htsfree_head_once' ) || ! htsfree_head_once( 'rel_prev_next' ) ) {
			return;
		}
        if ( is_admin() ) return;
        if ( get_option( 'htsfree_rel_prev_next', '1' ) !== '1' ) return;

        if ( is_singular() ) {
            // Paginated single posts (<!--nextpage-->)
            global $page, $numpages, $post;
            if ( ! $post || $numpages <= 1 ) return;

            $base = get_permalink( $post->ID );

            if ( $page > 1 ) {
                $prev_page = $page - 1;
                $prev_url = ( $prev_page === 1 )
                    ? $base
                    : trailingslashit( $base ) . user_trailingslashit( $prev_page, 'single_paged' );
                echo '<link rel="prev" href="' . esc_url( $prev_url ) . '" />' . "\n";
            }

            if ( $page < $numpages ) {
                $next_url = trailingslashit( $base ) . user_trailingslashit( $page + 1, 'single_paged' );
                echo '<link rel="next" href="' . esc_url( $next_url ) . '" />' . "\n";
            }
        } elseif ( is_archive() || is_home() || is_search() ) {
            // Archive / blog / search pagination
            global $wp_query;
            $paged     = max( 1, get_query_var( 'paged', 1 ) );
            $max_pages = (int) $wp_query->max_num_pages;

            if ( $max_pages <= 1 ) return;

            if ( $paged > 1 ) {
                echo '<link rel="prev" href="' . esc_url( get_pagenum_link( $paged - 1 ) ) . '" />' . "\n";
            }

            if ( $paged < $max_pages ) {
                echo '<link rel="next" href="' . esc_url( get_pagenum_link( $paged + 1 ) ) . '" />' . "\n";
            }
        }
    }

    /* =========================================================================
     * HREFLANG — Multilingual alternate links
     * Auto-detects WPML, Polylang, TranslatePress.
     * Also supports manual hreflang via a filter.
     * ====================================================================== */

    /**
     * Inject hreflang link tags for multilingual sites.
     */
    public function inject_hreflang() {
		// Idempotence : certains thèmes exécutent wp_head deux fois.
		if ( ! function_exists( 'htsfree_head_once' ) || ! htsfree_head_once( 'hreflang' ) ) {
			return;
		}
        if ( is_admin() ) return;
        if ( get_option( 'htsfree_hreflang', '1' ) !== '1' ) return;

        // FR-9 (gap M7) — garde de sécurité : une seule série d'alternates dans
        // la page. TranslatePress/Polylang/WPML émettent les leurs → HTS s'efface.
        if ( ! self::htsfree_owns( 'hreflang' ) ) return;

        // S18 FIX: Polylang & WPML inject their own hreflang natively — skip to avoid duplicates
        if ( function_exists( 'pll_the_languages' ) || defined( 'ICL_SITEPRESS_VERSION' ) ) {
            return;
        }

        $hreflangs = array();

        // NOTE (v4.0.150) : les deux branches WPML et Polylang ci-dessous sont INATTEIGNABLES —
        // le return anticipé plus haut sort dès que Polylang OU WPML est actif (ils émettent leur
        // propre hreflang). Elles sont conservées (mortes) volontairement comme documentation du
        // mapping ; SEULE la branche TranslatePress s'exécute réellement. Ne rien changer ici sans
        // revoir le guard de sortie, sous peine de dupliquer les hreflang Polylang/WPML.

        // ── WPML (code mort : cf. return anticipé) ──
        if ( defined( 'ICL_SITEPRESS_VERSION' ) && function_exists( 'icl_get_languages' ) ) {
            $langs = icl_get_languages( 'skip_missing=0&orderby=code' );
            if ( is_array( $langs ) ) {
                foreach ( $langs as $lang ) {
                    if ( ! empty( $lang['url'] ) && ! empty( $lang['language_code'] ) ) {
                        $hreflangs[ $lang['language_code'] ] = $lang['url'];
                    }
                }
            }
        }

        // ── Polylang ──
        elseif ( function_exists( 'pll_the_languages' ) ) {
            $pll_langs = pll_the_languages( array( 'raw' => 1 ) );
            if ( is_array( $pll_langs ) ) {
                foreach ( $pll_langs as $lang ) {
                    if ( ! empty( $lang['url'] ) && ! empty( $lang['slug'] ) ) {
                        $hreflangs[ $lang['slug'] ] = $lang['url'];
                    }
                }
            }
        }

        // ── TranslatePress ──
        elseif ( class_exists( 'TRP_Translate_Press' ) ) {
            $trp      = \TRP_Translate_Press::get_trp_instance();
            $settings = $trp->get_component( 'settings' );
            if ( $settings ) {
                $trp_settings = $settings->get_settings();
                $url_conv     = $trp->get_component( 'url_converter' );
                if ( $url_conv && ! empty( $trp_settings['publish-languages'] ) ) {
                    // v4.0.150 — retirer la query string (utm/gclid/paramètres arbitraires) sinon
                    // les URL hreflang traduites reflètent des paramètres parasites.
                    $current_url = home_url( strtok( (string) esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) ), '?' ) );
                    foreach ( $trp_settings['publish-languages'] as $lang_code ) {
                        $translated_url = $url_conv->get_url_for_language( $lang_code, $current_url, '' );
                        if ( $translated_url ) {
                            $hreflangs[ $lang_code ] = $translated_url;
                        }
                    }
                }
            }
        }

        /**
         * Filter: hreflang link pairs (lang_code => URL).
         *
         * @since 1.4.0
         * @param array $hreflangs Associative array of lang_code => URL.
         */
        $hreflangs = apply_filters( 'htsfree_hreflang_links', $hreflangs );

        if ( empty( $hreflangs ) || count( $hreflangs ) < 2 ) return;

        foreach ( $hreflangs as $lang => $url ) {
            echo '<link rel="alternate" hreflang="' . esc_attr( $lang ) . '" href="' . esc_url( $url ) . '" />' . "\n";
        }

        // x-default = site default language (same logic as sitemap)
        $default_url = null;
        if ( class_exists( 'HTSFree_Language' ) ) {
            $default_lang = HTSFree_Language::get_site_default_lang();
            if ( $default_lang && isset( $hreflangs[ $default_lang ] ) ) {
                $default_url = $hreflangs[ $default_lang ];
            }
        }
        if ( ! $default_url ) {
            $default_url = reset( $hreflangs ); // fallback to first
        }
        echo '<link rel="alternate" hreflang="x-default" href="' . esc_url( $default_url ) . '" />' . "\n";
    }

}

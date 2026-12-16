<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Canonical & Anti-Cannibalisation Module v2
 *
 * 2-Layer Detection Engine:
 *   Layer 1: TRUE DUPLICATES     — same content hash, same title, same slug
 *   Layer 2: KEYWORD CANNIB.     — same focus keyword (RankMath/Yoast) targeting same query
 *
 * Business logic:
 *   - On niche sites, related content is NORMAL — only flag real conflicts
 *   - Focus keyword is the #1 cannibalisation signal
 *   - Content hash catches CMS duplicates (migration, staging, copy errors)
 *
 * @since 3.1.0
 */

class HTSFree_Canonical {

    const OPT_SETTINGS  = 'htsfree_canonical_settings';
    const OPT_CONFLICTS = 'htsfree_canonical_conflicts';
    const OPT_DISMISSED = 'htsfree_canonical_dismissed';
    const META_CANONICAL = '_hts_canonical_url';
    const MAX_CONFLICTS  = 60;

    /* French stopwords — expanded */
    private static $stopwords_fr = array(
        'dans','avec','pour','plus','aussi','cette','tout','mais','sont','etre','être','avoir','fait',
        'meme','même','comme','sans','nous','vous','leur','tres','très','bien','apres','après',
        'alors','autre','entre','quand','depuis','encore','quelque','toujours','tous','quel','quelle',
        'elle','elles','ils','cela','ceci','dont','donc','sera','etait','était','faire','peut',
        'vers','chez','doit','faut','aucun','celui','celle','ceux','rien','mieux','moins','sous',
        'avant','chaque','notre','votre','leurs','autres','assez','contre','pendant','selon','parce',
        'ainsi','deja','déjà','tant','ces','des','les','une','que','qui','par','sur','aux','ses','son',
        'comment','pourquoi','lorsque','plusieurs','seul','seule','nouveau','nouvelle','grand','grande',
        'petit','petite','premier','premiere','première','dernier','derniere','dernière','certains',
        'certaines','souvent','vraiment','toute','toutes','beaucoup','plutot','plutôt','cependant',
        'pourtant','toutefois','surtout','autrement','egalement','également','evidemment','évidemment',
        'simplement','uniquement','directement','actuellement','generalement','généralement',
        'article','page','site','blog','guide','complet','decouvrir','découvrir','savoir',
    );

    /* English stopwords */
    private static $stopwords_en = array(
        'the','a','an','and','or','but','in','on','at','to','for','of','with','by','from','is','are',
        'was','were','be','been','has','have','had','do','does','did','will','would','could','should',
        'may','might','can','shall','this','that','these','those','it','its','not','no','nor','as',
        'if','so','than','too','very','just','about','above','after','again','all','also','am','any',
        'because','before','between','both','each','few','more','most','other','our','out','own',
        'same','some','such','then','there','through','under','up','what','when','where','which',
        'while','who','whom','why','how',
    );

    /* Spanish stopwords */
    private static $stopwords_es = array(
        'el','la','los','las','un','una','unos','unas','de','del','al','y','o','en','que','es',
        'por','con','para','como','pero','su','sus','se','no','más','este','esta','estos','estas',
    );

    /* German stopwords */
    private static $stopwords_de = array(
        'der','die','das','ein','eine','und','oder','aber','in','von','mit','auf','für','an','bei',
        'nach','zu','aus','um','über','ist','sind','war','hat','haben','wird','werden','kann',
        'nicht','auch','noch','nur','schon','wenn','als','wie','so','dass',
    );

    /* Merged stopwords (all languages) */
    private static $stopwords = null;

    /**
     * Get merged stopwords from all languages.
     *
     * @return array
     */
    private static function get_stopwords() {
        if ( self::$stopwords === null ) {
            self::$stopwords = array_merge(
                self::$stopwords_fr,
                self::$stopwords_en,
                self::$stopwords_es,
                self::$stopwords_de
            );
        }
        return self::$stopwords;
    }

    /**
     * Strip accents from a string (é→e, è→e, ê→e, etc.)
     */
    private static function strip_accents( $str ) {
        $map = array(
            'à'=>'a','â'=>'a','ä'=>'a','á'=>'a','ã'=>'a',
            'è'=>'e','ê'=>'e','ë'=>'e','é'=>'e',
            'ì'=>'i','î'=>'i','ï'=>'i','í'=>'i',
            'ò'=>'o','ô'=>'o','ö'=>'o','ó'=>'o','õ'=>'o',
            'ù'=>'u','û'=>'u','ü'=>'u','ú'=>'u',
            'ÿ'=>'y','ý'=>'y','ñ'=>'n','ç'=>'c','œ'=>'oe','æ'=>'ae',
        );
        return strtr( mb_strtolower( $str ), $map );
    }

    private static $defaults = array(
        'enabled'              => '1',
        'auto_inject'          => '1',
        'self_referencing'     => '1',
        'strategy'             => 'smart',
        'remove_wp_canonical'  => '1',
        'exclude_noindex'      => '1',
    );

    public function __construct() {
        // v1.1.24 : comparaison en chaine (l'option peut revenir en entier 1 du cache objet).
        if ( '1' !== (string) get_option( 'htsfree_module_canonical', '1' ) ) return;
        $this->init();
    }

    public function init() {
        // FR-9 / D10 — Coexistence : si un concurrent gère déjà la canonique,
        // HTS s'efface (aucune balise en double) et ne retire pas celle de WP :
        // c'est au concurrent de trancher. Surchargeable par l'utilisateur via
        // l'écran de recouvrements.
        $owns = ! class_exists( 'HTSFree_Meta_Tags' ) || ! method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' )
            || HTSFree_Meta_Tags::htsfree_owns( 'canonical' );

        if ( $owns ) {
            add_action( 'wp_head', array( $this, 'inject_canonical' ), 1 );
            $s = self::get_settings();
            if ( $s['remove_wp_canonical'] === '1' ) {
                remove_action( 'wp_head', 'rel_canonical' );
                remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
            }
        }

        // Anti-cannibalisation detection: always active (doesn't output anything)
        add_action( 'add_meta_boxes', array( $this, 'register_metabox' ) );
        add_action( 'save_post', array( $this, 'save_metabox' ), 10, 2 );
        add_action( 'init', array( $this, 'register_post_meta' ) );

        // v1.0.10 (U29) — Le moteur de conflits/suggestions (detect/resolve/dismiss/
        // restore/save_settings/set_manual + get_data) n'est cable a AUCUN ecran de
        // l'edition gratuite : la surface « Pages en concurrence » du free passe par
        // le module Cannibalisation (hts_cannibal_*). On n'enregistre donc pas ces 7
        // endpoints AJAX inutiles (reduction de surface pour la revue wordpress.org).
        // La lecture read-only de OPT_CONFLICTS dans get_canonical_url()/render_metabox()
        // reste en place : elle degrade proprement si l'option est vide (cas free) et
        // honore les canonicals resolus herites d'une install payante (downgrade Pro->free).
    }

    public static function get_settings() {
        return wp_parse_args( get_option( self::OPT_SETTINGS, array() ), self::$defaults );
    }

    /* == CANONICAL INJECTION == */

    public function inject_canonical() {
		// Idempotence : certains thèmes exécutent wp_head deux fois.
		if ( ! function_exists( 'htsfree_head_once' ) || ! htsfree_head_once( 'canonical' ) ) {
			return;
		}
        if ( is_admin() || wp_doing_ajax() ) return;

        // FR-9 — garde de sécurité : jamais de canonique en double.
        if ( class_exists( 'HTSFree_Meta_Tags' ) && method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' )
            && ! HTSFree_Meta_Tags::htsfree_owns( 'canonical' ) ) return;

        $s = self::get_settings();
        if ( $s['enabled'] !== '1' || $s['auto_inject'] !== '1' ) return;

        // v4.0.142 (SEO NEW-P2) : les pages système WooCommerce (cart/checkout/account/terms)
        // reçoivent déjà leur canonical de HTS_Meta_Tags::inject_meta_tags() ; ne pas le ré-émettre
        // ici sinon DOUBLE <link rel="canonical">. On ne s'efface QUE si le module Meta Tags est
        // réellement actif (même condition que meta-tags:31) — sinon zéro canonical sur ces pages.
        // v1.0.14 — On ne s'efface que si HTS_Meta_Tags va REELLEMENT emettre : son
        // inject_meta_tags() commence par « if ( ! hts_owns('meta_tags') ) return; ».
        // Sans ce second test, la repartition « canonical = HTS / metas = concurrent »
        // laissait panier, commande et mon-compte SANS aucune canonique (HTS s'efface,
        // le module Meta Tags s'efface aussi, et rel_canonical du coeur a ete retire).
        if ( is_singular() && class_exists( 'HTSFree_Meta_Tags' ) && HTSFree_Meta_Tags::is_wc_system_page()
            && get_option( 'htsfree_module_meta_tags', '1' ) === '1'
            && ( ! method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' ) || HTSFree_Meta_Tags::htsfree_owns( 'meta_tags' ) ) ) return;

        // ── Archives: category, tag, author, date, post type, pagination ──
        if ( ! is_singular() ) {
            $canonical = self::get_archive_canonical();
            if ( $canonical ) {
                echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";
            }
            return;
        }

        // ── Singular posts/pages ──
        $post_id = get_queried_object_id();
        if ( ! $post_id ) return;
        $canonical = self::get_canonical_url( $post_id );
        if ( $canonical ) echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";
    }

    /**
     * Get canonical URL for archive pages.
     *
     * Logic:
     *  - Paginated archives (/page/2+) → self-referencing (v1.1.16, was page 1)
     *  - Category / Tag / Author / PostType → self-referencing (page 1)
     *  - Date archives → self-referencing
     *  - Search → no canonical (noindex anyway)
     *  - 404 → no canonical
     */
    public static function get_archive_canonical() {
        // No canonical for search results or 404
        if ( is_search() || is_404() ) return '';

        $canonical = '';

        if ( is_category() || is_tag() || is_tax() ) {
            $term = get_queried_object();
            if ( $term && ! is_wp_error( $term ) ) {
                $canonical = get_term_link( $term );
                if ( is_wp_error( $canonical ) ) $canonical = '';
            }
        } elseif ( is_author() ) {
            $canonical = get_author_posts_url( get_queried_object_id() );
        } elseif ( is_date() ) {
            if ( is_day() ) {
                $canonical = get_day_link( get_query_var( 'year' ), get_query_var( 'monthnum' ), get_query_var( 'day' ) );
            } elseif ( is_month() ) {
                $canonical = get_month_link( get_query_var( 'year' ), get_query_var( 'monthnum' ) );
            } elseif ( is_year() ) {
                $canonical = get_year_link( get_query_var( 'year' ) );
            }
        } elseif ( is_post_type_archive() ) {
            $canonical = get_post_type_archive_link( get_query_var( 'post_type' ) );
        } elseif ( is_home() ) {
            // Blog page
            $page_for_posts = (int) get_option( 'page_for_posts' );
            $canonical = $page_for_posts ? get_permalink( $page_for_posts ) : home_url( '/' );
        } elseif ( is_front_page() && ! is_singular() ) {
            $canonical = home_url( '/' );
        }

        // v1.1.16 — chaque page paginee declare SA PROPRE
        // canonique. Pointer /categorie/page/2/ vers /categorie/ fait traiter la page 2
        // comme un doublon de la page 1 : Google la desindexe, avec tout ce qui n'est
        // liste QUE sur les pages 2 et suivantes. Google demande l'auto-canonique sur
        // les pages paginees depuis l'abandon de rel=next/prev (2019).
        if ( ! empty( $canonical ) && is_paged() ) {
            $page = (int) get_query_var( 'paged' );
            if ( $page > 1 ) {
                global $wp_rewrite;
                $canonical = ( $wp_rewrite && $wp_rewrite->using_permalinks() )
                    ? trailingslashit( $canonical ) . trailingslashit( $wp_rewrite->pagination_base . '/' . $page )
                    : add_query_arg( 'paged', $page, $canonical );
            }
        }

        return $canonical;
    }

    public static function get_canonical_url( $post_id ) {
        $manual = get_post_meta( $post_id, self::META_CANONICAL, true );
        if ( ! empty( $manual ) ) return $manual;

        $conflicts = get_option( self::OPT_CONFLICTS, array() );
        foreach ( $conflicts as $c ) {
            if ( ( $c['status'] ?? '' ) !== 'resolved' ) continue;
            if ( (int) ( $c['loser_id'] ?? 0 ) === (int) $post_id ) {
                $w = $c['winner_id'] ?? 0;
                if ( $w ) return get_permalink( $w );
            }
        }

        // v4.0.150 (LOW) — Pas de self-canonical sur une page noindex singulière : un
        // self-canonical + noindex = signal contradictoire pour les moteurs. Un canonical
        // manuel ou issu d'un conflit résolu (ci-dessus) reste honoré ; seul le fallback
        // self-referencing est supprimé.
        if ( class_exists( 'HTSFree_Robots' ) && HTSFree_Robots::is_noindex( $post_id ) ) return '';

        $s = self::get_settings();
        if ( $s['self_referencing'] !== '1' ) return '';
        // v1.1.18 : contenu decoupe par <!--nextpage--> (ou pagination des commentaires) :
        // la page 2+ declarait la canonique de la page 1 et se faisait traiter en doublon.
        // wp_get_canonical_url() du coeur ajoute la pagination, mais seulement pour le
        // contenu de la requete courante : ailleurs (ecrans d'admin) il rend le permalien.
        // Canonique manuelle, gagnant de conflit et regle noindex (plus haut) inchanges.
        return self::auto_canonique_singuliere( $post_id );
    }

    /**
     * v1.1.18 : auto-canonique d'un contenu singulier, pagination comprise.
     *
     * @param int $post_id Contenu.
     * @return string|false Permalien pagine, ou retour de get_permalink() en repli.
     */
    private static function auto_canonique_singuliere( $post_id ) {
        $permalien = get_permalink( $post_id );
        // Rend false hors statut « publish » (brouillon previsualise, piece jointe) :
        // on garde alors le permalien, comme avant.
        $url = wp_get_canonical_url( $post_id );
        if ( ! is_string( $url ) || '' === $url ) {
            return $permalien;
        }
        // Une canonique ne porte pas d'ancre : la pagination des commentaires du coeur
        // ajoute « #comments ».
        $morceaux = explode( '#', $url, 2 );
        $url      = $morceaux[0];

        // Accueil en page statique : le coeur ecrit /2/, adresse qui n'existe pas ; la page 2
        // de l'accueil vit sous /page/2/ (meme forme que _wp_link_page() et la pagination d'une
        // boucle de requete).
        $page = (int) get_query_var( 'page' );
        if ( $page >= 2 && ! get_query_var( 'cpage' ) && get_option( 'permalink_structure' )
            && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post_id
            && get_queried_object_id() === (int) $post_id ) {
            // v1.1.24 : /page/2/ ou /page/999/ d'un accueil qui n'a qu'une page : la canonique
            // revient a l'accueil (plus de pages en double).
            if ( self::page_accueil_hors_limite( get_post( $post_id ), $page ) ) {
                return home_url( '/' );
            }
            global $wp_rewrite;
            $base = ( $wp_rewrite && ! empty( $wp_rewrite->pagination_base ) ) ? $wp_rewrite->pagination_base : 'page';
            $url  = trailingslashit( $permalien ) . user_trailingslashit( $base . '/' . $page, 'single_paged' );
        }
        return $url;
    }

    /**
     * v1.1.24 : vrai quand la page N demandee sur l'accueil statique n'existe pas. L'accueil
     * compte autant de pages que de <!--nextpage--> + 1. Une liste paginable (bloc de requete,
     * code court de liste, constructeur actif, pagination Elementor) : on ne touche a rien.
     *
     * @param  WP_Post|int|null $post Accueil.
     * @param  int              $page Numero de page demande.
     * @return bool
     */
    public static function page_accueil_hors_limite( $post, $page ) {
        $page = (int) $page;
        if ( $page < 2 ) {
            return false;
        }
        if ( is_numeric( $post ) ) {
            $post = get_post( (int) $post );
        }
        if ( ! is_object( $post ) || empty( $post->ID ) ) {
            return false;
        }
        if ( 'page' !== get_option( 'show_on_front' ) || (int) get_option( 'page_on_front' ) !== (int) $post->ID ) {
            return false;
        }
        $contenu = isset( $post->post_content ) ? (string) $post->post_content : '';
        $nb      = substr_count( $contenu, '<!--nextpage-->' ) + 1;
        if ( $page <= $nb ) {
            return false;
        }
        if ( function_exists( 'has_block' ) && ( has_block( 'core/query-pagination', $post ) || has_block( 'core/query', $post ) || has_block( 'woocommerce/product-collection', $post ) ) ) {
            return false;
        }
        if ( preg_match( '/\[(?:et_pb_blog|et_pb_portfolio|et_pb_filterable_portfolio|et_pb_shop|fusion_blog|fusion_portfolio|fusion_woo_product_grid|products|recent_products|recent_posts|vc_[a-z_]+|ux_products|blog_posts)\b/i', $contenu ) ) {
            return false;
        }
        $pid = (int) $post->ID;
        if ( 'on' === get_post_meta( $pid, '_et_pb_use_builder', true )
            || 'active' === get_post_meta( $pid, '_fusion_builder_status', true )
            || 'true' === (string) get_post_meta( $pid, '_wpb_vc_js_status', true )
            || get_post_meta( $pid, '_fl_builder_enabled', true ) ) {
            return false;
        }
        $elementor = get_post_meta( $pid, '_elementor_data', true );
        if ( is_array( $elementor ) ) {
            $elementor = wp_json_encode( $elementor );
        }
        if ( is_string( $elementor ) && false !== strpos( $elementor, 'pagination_type' ) ) {
            return false;
        }
        return true;
    }

    public static function is_canonical( $pid ) {
        $url = self::get_canonical_url( $pid );
        return ( $url === get_permalink( $pid ) || empty( $url ) );
    }

    /* == METABOX == */

    public function register_post_meta() {
        foreach ( get_post_types( array( 'public' => true ) ) as $pt ) {
            register_post_meta( $pt, self::META_CANONICAL, array(
                'show_in_rest' => true, 'single' => true, 'type' => 'string',
                'auth_callback' => function() { return current_user_can( 'edit_posts' ); },
            ) );
        }
    }

    /**
     * Libelle lisible d'un type de conflit.
     *
     * Le tableau des conflits est PERSISTE en option : on y stocke desormais une
     * cle stable, et la traduction se fait ici, a l'affichage. Stocker la chaine
     * traduite fige la langue au moment de l'analyse.
     *
     * @param string $layer Cle du type de conflit.
     * @return string Libelle traduit, prefixe de la relation (« ... avec : »).
     */
    public static function layer_label( $layer ) {
        switch ( (string) $layer ) {
            case 'copy_error':
                return __( 'CMS copy error, conflicts with:', 'hack-the-seo' );
            case 'duplicate_exact':
                return __( 'Exact duplicate of:', 'hack-the-seo' );
            case 'duplicate_near':
                return __( 'Near-duplicate of:', 'hack-the-seo' );
            case 'duplicate_slug':
                return __( 'Duplicate slug, conflicts with:', 'hack-the-seo' );
            case 'title_bug':
                return __( 'Same title as:', 'hack-the-seo' );
            case 'keyword':
                return __( 'Same focus keyword as:', 'hack-the-seo' );
        }
        return __( 'Keyword cannibalization with:', 'hack-the-seo' );
    }

    public function register_metabox() {
        foreach ( get_post_types( array( 'public' => true ) ) as $pt ) {
            add_meta_box( 'hts_canonical_metabox', __( 'Hack The SEO: canonical URL', 'hack-the-seo' ), array( $this, 'render_metabox' ), $pt, 'side', 'default' );
        }
    }

    public function render_metabox( $post ) {
        wp_nonce_field( 'htsfree_canonical_save', 'htsfree_canonical_nonce' );
        $value = get_post_meta( $post->ID, self::META_CANONICAL, true );
        echo '<div style="font-size:12px;">';
        echo '<label style="font-weight:600;display:block;margin-bottom:6px;">' . esc_html__( 'Canonical URL', 'hack-the-seo' ) . '</label>';
        echo '<input type="url" name="hts_canonical_url" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( get_permalink( $post->ID ) ) . '" style="width:100%;padding:6px 8px;border:1px solid #ddd;border-radius:4px;font-size:12px;">';
        echo '<p style="color:#94a3b8;margin:6px 0 0;font-size:11px;">' . esc_html__( 'Leave empty for a self-referencing canonical.', 'hack-the-seo' ) . '</p>';

        $conflicts = get_option( self::OPT_CONFLICTS, array() );
        foreach ( $conflicts as $c ) {
            if ( ( $c['status'] ?? '' ) === 'resolved' ) continue;
            if ( (int) ( $c['page_a'] ?? 0 ) === $post->ID || (int) ( $c['page_b'] ?? 0 ) === $post->ID ) {
                $other = (int) $c['page_a'] === $post->ID ? $c['page_b'] : $c['page_a'];
                echo '<div style="margin-top:8px;padding:8px;background:#fef3c7;border-radius:4px;font-size:11px;">';
                echo esc_html( self::layer_label( isset( $c['layer'] ) ? $c['layer'] : '' ) ) . ' ';
                echo '<a href="' . esc_url( get_edit_post_link( $other ) ) . '">' . esc_html( get_the_title( $other ) ) . '</a>';
                echo '</div>';
                break;
            }
        }
        echo '</div>';
    }

    public function save_metabox( $post_id, $post ) {
        if ( ! isset( $_POST['htsfree_canonical_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['htsfree_canonical_nonce'] ) ), 'htsfree_canonical_save' ) ) return;
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        // v4.1.21 — Garde anti-fuite $_POST : n'appliquer le formulaire que si save_post concerne le post
        // soumis (un wp_update_post programmatique sur une autre page redéclenche ce handler — cf. incident 08/07).
        if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id ) return;
        // esc_url_raw() transforme les espaces de FIN en %20 : un trim() applique
        // ensuite ne les voit plus, et la canonique enregistree se terminait par
        // « %20%20 ». On coupe donc AVANT d'echapper, sur une instruction separee
        // pour que l'analyseur voie bien l'assainisseur envelopper le superglobal.
        $url_brut = esc_url_raw( wp_unslash( $_POST['hts_canonical_url'] ?? '' ) );
        $url      = trim( preg_replace( '/(?:%20)+$/', '', trim( $url_brut ) ) );
        if ( $url === get_permalink( $post_id ) ) $url = '';
        $url ? update_post_meta( $post_id, self::META_CANONICAL, $url ) : delete_post_meta( $post_id, self::META_CANONICAL );
    }

    /* ====================================================
     *  2-LAYER DETECTION ENGINE
     * ==================================================== */

    public function detect_conflicts() {
        $settings  = self::get_settings();
        $dismissed = get_option( self::OPT_DISMISSED, array() );

        // FIX 1: Preserve previously resolved conflicts
        $old_conflicts = get_option( self::OPT_CONFLICTS, array() );
        $resolved_map  = array();
        foreach ( $old_conflicts as $oc ) {
            if ( ( $oc['status'] ?? '' ) === 'resolved' ) {
                $resolved_map[ $oc['pair_key'] ] = $oc;
            }
        }

        $posts = get_posts( array(
            'post_type' => array( 'post', 'page' ), 'post_status' => 'publish',
            'posts_per_page' => 500, 'fields' => 'ids', // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded one-shot admin cannibalisation scan (hard cap 500 posts, IDs only); paginating would add DB round-trips with no user benefit.
        ) );
        if ( count( $posts ) < 2 ) return array();

        // v4.0.150 (LANG) — Miroir de split_groups_by_language côté cocon : sur site
        // multilingue (Polylang/WPML/URL), une paire de langues différentes = 2 traductions,
        // JAMAIS de la cannibalisation. Sans ce filet, layer_duplicate Case 3 (slug identique)
        // matchait 2 traductions → canonical/301 loser→winner = désindexation de la traduction.
        $is_multilingual = class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual();

        // FIX 3: Strip accents in stopwords once
        $sw_normalized = array();
        foreach ( self::get_stopwords() as $sw ) {
            $sw_normalized[] = self::strip_accents( $sw );
        }

        // Pre-load all page data
        $pages = array();
        foreach ( $posts as $pid ) {
            $post = get_post( $pid );
            if ( ! $post ) continue;
            if ( $settings['exclude_noindex'] === '1' && class_exists( 'HTSFree_Robots' ) && HTSFree_Robots::is_noindex( $pid ) ) continue;

            // FIX 5: Detect page builders — skip Elementor/Divi JSON content
            $is_builder = false;
            if ( get_post_meta( $pid, '_elementor_data', true ) ) $is_builder = true;
            if ( get_post_meta( $pid, '_et_pb_use_builder', true ) === 'on' ) $is_builder = true;

            $raw_content = $post->post_content;
            $text = wp_strip_all_tags( $raw_content );
            $wc   = htsfree_word_count( $text );

            // FIX 3: Strip accents before word extraction
            $text_norm = self::strip_accents( $text );

            // Significant words (accent-normalized)
            $all_words = preg_split( '/[\s\-_:,\.\|;!?\(\)\/\'"«»\x{2019}\x{2018}]+/u', $text_norm ) ?: [];
            $sig = array();
            foreach ( $all_words as $w ) {
                $w = trim( $w );
                if ( mb_strlen( $w ) <= 3 || in_array( $w, $sw_normalized ) ) continue;
                $sig[] = $w;
            }
            $sig_set = array_unique( $sig );

            // Focus keyword
            $fkw = get_post_meta( $pid, 'rank_math_focus_keyword', true ) ?: get_post_meta( $pid, '_yoast_wpseo_focuskw', true );

            $pages[ $pid ] = array(
                'title'      => self::strip_accents( trim( $post->post_title ) ),
                'slug'       => $post->post_name,
                'hash'       => md5( $text ),
                'wc'         => $wc,
                'sig_set'    => $sig_set,
                'fkw'        => self::strip_accents( trim( $fkw ) ),
                'cluster'    => '',
                'is_pillar'  => false,
                'is_builder' => $is_builder,
                'lang'       => $is_multilingual ? HTSFree_Language::get_post_language( $pid ) : '',
            );
        }

        // Cluster/pillar mapping is not available in this edition: pages keep the
        // neutral defaults set above ('cluster' => '', 'is_pillar' => false).
        $pillars = array();

        // Embedding vectors are not available in this edition: similarity
        // confirmation stays neutral (esim = 0) in every detection layer.
        $vectors = array();

        // Detection loop
        $conflicts = array();
        $seen = array();
        $pids = array_keys( $pages );
        $cnt  = count( $pids );

        for ( $i = 0; $i < $cnt; $i++ ) {
            for ( $j = $i + 1; $j < $cnt; $j++ ) {
                $pa = $pids[$i]; $pb = $pids[$j];
                $pk = $pa . '-' . $pb;
                if ( in_array( $pk, $dismissed ) || isset( $seen[$pk] ) ) continue;

                $a = $pages[$pa]; $b = $pages[$pb];

                // v4.0.150 (LANG) — Sur site multilingue, ignorer toute paire de langues
                // différentes (2 traductions ≠ cannibalisation). Conservateur : si une des
                // deux langues est indétectable (vide), on NE saute PAS — le reste des couches
                // (hash/slug/keyword) reste applicable sur site mono-langue non concerné.
                if ( $is_multilingual && $a['lang'] !== '' && $b['lang'] !== '' && $a['lang'] !== $b['lang'] ) {
                    continue;
                }

                $c = null;

                // Layer 1: Duplicates
                $c = $this->layer_duplicate( $pa, $pb, $a, $b );
                // Layer 2: Keywords
                if ( !$c ) $c = $this->layer_keyword( $pa, $pb, $a, $b, $vectors );

                if ( $c ) {
                    $c['pair_key'] = $pk;
                    $c['page_a']   = $pa;
                    $c['page_b']   = $pb;
                    $c['title_a']  = get_the_title( $pa );
                    $c['title_b']  = get_the_title( $pb );
                    $c['status']   = 'pending';
                    $c['suggestion'] = $this->suggest( $pa, $pb, $a, $b, $c, $pillars, $settings['strategy'] );

                    // FIX 1: Restore resolved status if previously resolved
                    if ( isset( $resolved_map[ $pk ] ) ) {
                        $c['status']      = 'resolved';
                        $c['resolved_at'] = $resolved_map[ $pk ]['resolved_at'] ?? '';
                        $c['winner_id']   = $resolved_map[ $pk ]['winner_id'] ?? 0;
                        $c['loser_id']    = $resolved_map[ $pk ]['loser_id'] ?? 0;
                        $c['action']      = $resolved_map[ $pk ]['action'] ?? '';
                    }

                    $conflicts[] = $c;
                    $seen[$pk] = 1;
                }
            }
        }

        // FIX 1: Also keep resolved conflicts that are no longer detected (don't lose history)
        foreach ( $resolved_map as $pk => $rc ) {
            if ( ! isset( $seen[$pk] ) ) {
                $conflicts[] = $rc;
            }
        }

        // Sort
        $ro = array( 'critical' => 0, 'high' => 1, 'medium' => 2, 'opportunity' => 3 );
        usort( $conflicts, function( $a, $b ) use ( $ro ) {
            // Resolved always at the end
            $sa = ( $a['status'] ?? '' ) === 'resolved' ? 1 : 0;
            $sb = ( $b['status'] ?? '' ) === 'resolved' ? 1 : 0;
            if ( $sa !== $sb ) return $sa - $sb;
            $ra = $ro[$a['risk'] ?? 'medium'] ?? 9;
            $rb = $ro[$b['risk'] ?? 'medium'] ?? 9;
            return $ra !== $rb ? $ra - $rb : ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
        } );

        $total = count( $conflicts );
        if ( $total > self::MAX_CONFLICTS ) $conflicts = array_slice( $conflicts, 0, self::MAX_CONFLICTS );

        update_option( self::OPT_CONFLICTS, $conflicts, false );
        update_option( 'htsfree_canonical_total_found', $total, false );

        update_option( 'htsfree_canonical_last_scan', current_time( 'mysql' ), false );

        return $conflicts;
    }

    /* -- LAYER 1: TRUE DUPLICATES -- */
    private function layer_duplicate( $pa, $pb, $a, $b ) {
        // Slug similarity (helps detect copy errors vs real duplicates)
        $slug_sim = 0;
        $sw_a = array_filter( preg_split('/[-_]/', $a['slug']) ?: [], function($w){ return mb_strlen($w) > 2; } );
        $sw_b = array_filter( preg_split('/[-_]/', $b['slug']) ?: [], function($w){ return mb_strlen($w) > 2; } );
        if ( !empty($sw_a) && !empty($sw_b) ) {
            $si = count( array_intersect($sw_a, $sw_b) );
            $su = count( array_unique( array_merge($sw_a, $sw_b) ) );
            $slug_sim = $su > 0 ? $si / $su : 0;
        }

        // ── Case 1: Exact same content (hash match) ──
        // FIX 4: wc > 100 (was 50) to avoid false positives on thin/placeholder content
        // FIX 5: Skip if either page uses a page builder (Elementor/Divi strip to same text)
        if ( $a['hash'] === $b['hash'] && $a['wc'] > 100 && !($a['is_builder'] ?? false) && !($b['is_builder'] ?? false) ) {
            // Slugs very different = CMS copy error (content pasted in wrong post)
            if ( $slug_sim < 0.20 ) {
                return array(
                    'layer' => 'copy_error', 'layer_label' => 'copy_error',
                    'risk' => 'critical', 'score' => 100,
                    'detail' => "post_content identique (MD5) mais slugs differents :\n/" . $a['slug'] . "/ vs /" . $b['slug'] . "/\n→ Le contenu a ete copie dans le mauvais post. Verifier et corriger le post_content.",
                    'evidence' => array('type'=>'copy_error','hash_match'=>true,'slug_a'=>$a['slug'],'slug_b'=>$b['slug'],'slug_sim'=>round($slug_sim,4),'wc_a'=>$a['wc'],'wc_b'=>$b['wc']),
                );
            }
            // Slugs similar = true duplicate
            return array(
                'layer' => 'duplicate', 'layer_label' => 'duplicate_exact',
                'risk' => 'critical', 'score' => 100,
                'detail' => 'Contenu identique (MD5)' . ($a['title']===$b['title'] ? ' + titre identique' : '') . ' — /' . $a['slug'] . '/ vs /' . $b['slug'] . '/',
                'evidence' => array('type'=>'content_duplicate','hash_match'=>true,'slug_a'=>$a['slug'],'slug_b'=>$b['slug'],'wc_a'=>$a['wc'],'wc_b'=>$b['wc']),
            );
        }

        // ── Case 2: Same title — check if content is similar or not ──
        if ( $a['title'] === $b['title'] && ! empty( $a['title'] ) ) {
            // Quick content similarity check via sig_words
            $sa = $a['sig_set']; $sb = $b['sig_set'];
            $content_sim = 0;
            if ( ! empty( $sa ) && ! empty( $sb ) ) {
                $inter = count( array_intersect( $sa, $sb ) );
                $union = count( array_unique( array_merge( $sa, $sb ) ) );
                $content_sim = $union > 0 ? $inter / $union : 0;
            }

            if ( $content_sim > 0.30 ) {
                return array(
                    'layer' => 'duplicate', 'layer_label' => 'duplicate_near',
                    'risk' => 'critical', 'score' => 95,
                    'detail' => 'Titre identique + contenu similaire (' . round($content_sim*100) . '%) — /' . $a['slug'] . '/ vs /' . $b['slug'] . '/',
                    'evidence' => array('type'=>'near_duplicate','content_sim'=>round($content_sim,4),'slug_a'=>$a['slug'],'slug_b'=>$b['slug'],'wc_a'=>$a['wc'],'wc_b'=>$b['wc']),
                );
            } else {
                return array(
                    'layer' => 'title_bug', 'layer_label' => 'title_bug',
                    'risk' => 'critical', 'score' => 90,
                    'detail' => 'Meme titre mais contenu different (' . round($content_sim*100) . '% overlap) — /' . $a['slug'] . '/ vs /' . $b['slug'] . '/ → un post_title est incorrect',
                    'evidence' => array('type'=>'title_mismatch','content_sim'=>round($content_sim,4),'slug_a'=>$a['slug'],'slug_b'=>$b['slug'],'wc_a'=>$a['wc'],'wc_b'=>$b['wc']),
                );
            }
        }

        // ── Case 3: Same slug ──
        if ( $a['slug'] === $b['slug'] && ! empty( $a['slug'] ) ) {
            return array(
                'layer' => 'duplicate', 'layer_label' => 'duplicate_slug',
                'risk' => 'high', 'score' => 70,
                'detail' => 'Slug identique : /' . $a['slug'] . '/',
                'evidence' => array('type'=>'slug_duplicate','slug'=>$a['slug']),
            );
        }

        return null;
    }

    /* -- LAYER 2: KEYWORD CANNIBALISATION -- */
    private function layer_keyword( $pa, $pb, $a, $b, $vectors ) {
        if ( empty($a['fkw']) || empty($b['fkw']) ) return null;

        $exact    = ( $a['fkw'] === $b['fkw'] );

        // "Contains" check — but exclude pillar/support relationships
        $contains = false;
        if ( !$exact ) {
            $a_in_b = mb_strpos( $b['fkw'], $a['fkw'] ) !== false;
            $b_in_a = mb_strpos( $a['fkw'], $b['fkw'] ) !== false;

            if ( $a_in_b || $b_in_a ) {
                // Count words in each keyword
                $wa = count( array_filter( explode(' ', $a['fkw']), function($w){ return mb_strlen($w) > 1; } ) );
                $wb = count( array_filter( explode(' ', $b['fkw']), function($w){ return mb_strlen($w) > 1; } ) );
                $short = min($wa, $wb);
                $long  = max($wa, $wb);

                // If the short keyword is 1 word and the long is 2+, this is pillar/support
                // e.g. "psilocybine" (1 word) vs "depression psilocybine" (2 words) → NOT cannibalization
                // But "depression psilocybine" (2) vs "psilocybine depression traitement" (3) → could be cannibalization
                if ( $short === 1 && $long >= 2 ) {
                    // 1-word keyword contained in 2+ word keyword = pillar/support → SKIP
                    $contains = false;
                } elseif ( $long - $short >= 2 ) {
                    // Very different lengths (2+ extra words) = hierarchical → SKIP
                    $contains = false;
                } else {
                    // Close in length (e.g. "depression psilocybine" vs "psilocybine depression") → real overlap
                    $contains = true;
                }

                // Exception: if BOTH pages are pillar → flag anyway (conflict)
                if ( !$contains && $a['is_pillar'] && $b['is_pillar'] ) {
                    $contains = true;
                }
            }
        }

        // Cross-title check (keyword A in title B AND keyword B in title A)
        $cross = !$exact && !$contains && ( mb_strpos($b['title'],$a['fkw']) !== false && mb_strpos($a['title'],$b['fkw']) !== false );

        if ( !$exact && !$contains && !$cross ) return null;

        $esim = 0;

        $risk = 'high'; $score = 80;
        if ( $exact ) { $risk = 'critical'; $score = 95; }
        elseif ( $contains && $esim > 0.85 ) { $risk = 'critical'; $score = 90; }

        $r = array();
        if ($exact) $r[] = 'Meme focus keyword : "' . $a['fkw'] . '"';
        elseif ($contains) $r[] = 'Keywords proches : "' . $a['fkw'] . '" / "' . $b['fkw'] . '"';
        else $r[] = 'Keywords croises dans les titres';
        if ($esim > 0.80) $r[] = 'Embeddings : ' . round($esim*100) . '%';
        if ($a['cluster'] && $a['cluster']===$b['cluster']) $r[] = 'Cluster : ' . $a['cluster'];

        return array(
            'layer' => 'keyword', 'layer_label' => 'keyword',
            'risk' => $risk, 'score' => $score,
            'detail' => implode( ' / ', $r ),
            'evidence' => array( 'fkw_a'=>$a['fkw'], 'fkw_b'=>$b['fkw'], 'exact'=>$exact, 'contains'=>$contains, 'embed_sim'=>round($esim,4) ),
        );
    }

    /* -- SUGGESTION ENGINE -- */
    private function suggest( $pa, $pb, $a, $b, $conflict, $pillars, $strategy ) {
        $layer = $conflict['layer'] ?? '';

        if ( $layer === 'copy_error' ) {
            // Don't suggest redirect — the content was pasted in the wrong post
 return array('action'=>'review','winner_id'=>0,'loser_id'=>0,'reason'=>'Erreur CMS : le post_content est identique mais les slugs indiquent des sujets differents. Ouvrir les 2 posts et corriger le contenu du mauvais.');
        }
        if ( $layer === 'duplicate' ) {
            $sa = $this->strength($pa); $sb = $this->strength($pb);
            $w = $sa >= $sb ? $pa : $pb; $l = $w===$pa ? $pb : $pa;
            return array('action'=>'redirect','winner_id'=>$w,'loser_id'=>$l,'reason'=>'Vrai doublon CMS → redirect 301 vers la page la plus forte');
        }
        if ( $layer === 'title_bug' ) {
            // Don't suggest merge — suggest fixing the title
            return array('action'=>'review','winner_id'=>0,'loser_id'=>0,'reason'=>'Corriger le titre incorrect — les contenus sont differents, un post_title est faux');
        }
        if ( $strategy === 'manual' ) {
            return array('action'=>'review','winner_id'=>0,'loser_id'=>0,'reason'=>'Revue manuelle requise');
        }

        $cl = $a['cluster'] ?: $b['cluster'];
        $pil = $pillars[$cl] ?? 0;

        if ( $strategy === 'pillar_first' && $pil ) {
            if ((int)$pa===$pil) return array('action'=>'canonical','winner_id'=>$pa,'loser_id'=>$pb,'reason'=>'Pilier du cluster');
            if ((int)$pb===$pil) return array('action'=>'canonical','winner_id'=>$pb,'loser_id'=>$pa,'reason'=>'Pilier du cluster');
        }

        $sa = $this->strength($pa); $sb = $this->strength($pb);
        if ($pil && (int)$pa===$pil) $sa += 50;
        if ($pil && (int)$pb===$pil) $sb += 50;
        $w = $sa >= $sb ? $pa : $pb; $l = $w===$pa ? $pb : $pa;

        $risk = $conflict['risk'] ?? 'medium';
        if ( $risk === 'critical' || $risk === 'high' ) {
            return array('action'=>'canonical','winner_id'=>$w,'loser_id'=>$l,'reason'=>'Page la plus forte (GSC + contenu + pilier)');
        }
        return array('action'=>'differentiate','winner_id'=>0,'loser_id'=>0,'reason'=>'Differencier le contenu — angle unique par page');
    }

    private function strength( $pid ) {
        $cl = (int) get_post_meta($pid,'_hts_gsc_clicks',true);
        $im = (int) get_post_meta($pid,'_hts_gsc_impressions',true);
        $p  = get_post($pid);
        $wc = $p ? htsfree_word_count(wp_strip_all_tags($p->post_content)) : 0;
        return ($cl*3) + ($im*0.1) + ($wc/100);
    }

    /* == RESOLVE == */
    public function resolve_conflict( $pk, $wid, $lid, $act = 'canonical' ) {
        // v4.0.150 (MED) — Ne JAMAIS canoniser/301 un loser vers un winner non publié
        // (winner trashé/brouillon → désindexation du loser vers une 404). Défense en amont
        // de tous les chemins destructeurs ci-dessous.
        if ( in_array( $act, array( 'canonical', 'redirect', 'merge' ), true ) && $wid ) {
            if ( get_post_status( (int) $wid ) !== 'publish' ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    /* translators: 1: post ID, 2: action name. */
                    htsfree_add_log( sprintf( __( 'Canonical resolve refused: winner #%1$d not published (%2$s), no destructive action', 'hack-the-seo' ), (int) $wid, $act ), 'error', 'canonical' );
                }
                return false;
            }
            // v4.0.150 (LANG) — défense en profondeur : refuser tout écrit destructeur
            // entre deux langues différentes (winner/loser = traductions).
            if ( $lid && class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
                $lw = HTSFree_Language::get_post_language( (int) $wid );
                $ll = HTSFree_Language::get_post_language( (int) $lid );
                if ( $lw !== '' && $ll !== '' && $lw !== $ll ) {
                    if ( function_exists( 'htsfree_add_log' ) ) {
                        /* translators: 1: language code of the winner page, 2: language code of the loser page. */
                        htsfree_add_log( sprintf( __( 'Canonical resolve refused: winner (%1$s) and loser (%2$s) in different languages: translations, not cannibalization', 'hack-the-seo' ), $lw, $ll ), 'error', 'canonical' );
                    }
                    return false;
                }
            }
        }

        $cs = get_option( self::OPT_CONFLICTS, array() );
        foreach ( $cs as &$c ) {
            if ( $c['pair_key'] !== $pk ) continue;
            $c['status'] = 'resolved'; $c['winner_id'] = (int)$wid; $c['loser_id'] = (int)$lid;
            $c['action'] = $act; $c['resolved_at'] = current_time('mysql');

            if ( $act === 'canonical' && $lid && $wid ) {
                update_post_meta( $lid, self::META_CANONICAL, get_permalink($wid) );
                if (function_exists('htsfree_add_log')) htsfree_add_log(sprintf('Canonical: "%s" → "%s" (%s)', get_the_title($lid), get_the_title($wid), $c['layer_label']??''));
            } elseif ( $act === 'redirect' && $lid && $wid ) {
                // V4 alpha.13 (R-29) — l'insert brut utilisait des COLONNES INEXISTANTES
                // (source/target/type vs source_url/target_url/redirect_type + hash requis,
                // origin hors ENUM) : la 301 n'était JAMAIS créée mais le log disait succès.
                // Passage par l'API canonique (hash, dédup, sanitization, invalidation caches)
                // + historisation annulable (pipeline alpha.6).
                $r29_rule = 0;
                if ( class_exists( 'HTSFree_Redirects' ) ) {
                    $r29 = new HTSFree_Redirects();
                    if ( method_exists( $r29, 'add_redirect_rule' ) ) {
                        $r29_rule = (int) $r29->add_redirect_rule( wp_make_link_relative( get_permalink( $lid ) ), get_permalink( $wid ), 301, 'cocon', 'Anti-cannib: ' . ( $c['layer_label'] ?? '' ) );
                    }
                }
                if (function_exists('htsfree_add_log')) htsfree_add_log( $r29_rule
                    ? sprintf('Redirect 301 (cannib): "%s" → "%s" (%s), rule #%d', get_the_title($lid), get_the_title($wid), $c['layer_label']??'', $r29_rule)
                    : sprintf('Redirect 301 (cannib) FAILED (no rule created): "%s" → "%s"', get_the_title($lid), get_the_title($wid)), $r29_rule ? 'success' : 'error', 'canonical' );
            } elseif ( $act === 'merge' && $lid && $wid ) {
                // Merge = redirect 301 + mark for content consolidation — V4 alpha.13 (R-29) idem.
                $r29_rule = 0;
                if ( class_exists( 'HTSFree_Redirects' ) ) {
                    $r29 = new HTSFree_Redirects();
                    if ( method_exists( $r29, 'add_redirect_rule' ) ) {
                        $r29_rule = (int) $r29->add_redirect_rule( wp_make_link_relative( get_permalink( $lid ) ), get_permalink( $wid ), 301, 'cocon', 'Anti-cannib merge: ' . ( $c['layer_label'] ?? '' ) );
                    }
                }
                if (function_exists('htsfree_add_log')) htsfree_add_log( $r29_rule
                    ? sprintf('Merge (cannib): "%s" → "%s", 301 created (rule #%d), content to consolidate (%s)', get_the_title($lid), get_the_title($wid), $r29_rule, $c['layer_label']??'')
                    : sprintf('Merge (cannib) FAILED (no rule created): "%s" → "%s"', get_the_title($lid), get_the_title($wid)), $r29_rule ? 'success' : 'error', 'canonical' );
            }
            break;
        }
        update_option( self::OPT_CONFLICTS, $cs, false );
        return true;
    }

    /* == STATS == */
    public static function get_stats() {
        $cs = get_option( self::OPT_CONFLICTS, array() );
        $st = array('total'=>count($cs),'pending'=>0,'resolved'=>0,
            'by_layer'=>array('copy_error'=>0,'duplicate'=>0,'title_bug'=>0,'keyword'=>0),
            'by_risk'=>array('critical'=>0,'high'=>0,'medium'=>0,'opportunity'=>0),
            'custom_canonicals'=>0);
        foreach ($cs as $c) {
            if (($c['status']??'')==='resolved') $st['resolved']++; else {
                $st['pending']++;
                $l=$c['layer']??''; $r=$c['risk']??'';
                if (isset($st['by_layer'][$l])) $st['by_layer'][$l]++;
                if (isset($st['by_risk'][$r])) $st['by_risk'][$r]++;
            }
        }
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only COUNT on core postmeta; the meta_key is an internal class constant and the value is bound via $wpdb->prepare(). Feeds a live admin stats panel, so a persistent cache would need invalidation on every canonical write and is not warranted for a single COUNT.
        $st['custom_canonicals'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value != ''", self::META_CANONICAL ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $st;
    }

    public static function get_conflict_count() {
        $cs = get_option( self::OPT_CONFLICTS, array() );
        return count(array_filter($cs, function($c){return ($c['status']??'')!=='resolved';}));
    }

    /* == AJAX == */
    public function ajax_get_data() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Permission denied');
        wp_send_json_success(array('conflicts'=>get_option(self::OPT_CONFLICTS,array()),'stats'=>self::get_stats(),'settings'=>self::get_settings()));
    }

    public function ajax_detect() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Permission denied');
        $cs = $this->detect_conflicts();
        $tf = (int)get_option('htsfree_canonical_total_found',count($cs));
        $st = self::get_stats();
        $p = array();
        if ($st['by_layer']['copy_error']) $p[] = $st['by_layer']['copy_error'].' erreur(s) CMS';
        if ($st['by_layer']['duplicate']) $p[] = $st['by_layer']['duplicate'].' doublon(s)';
        if ($st['by_layer']['title_bug']) $p[] = $st['by_layer']['title_bug'].' bug(s) titre';
        if ($st['by_layer']['keyword']) $p[] = $st['by_layer']['keyword'].' keyword(s)';
        $msg = count($cs).' conflit(s)';
        if (!empty($p)) $msg .= ' : ' . implode(', ', $p);

        // LOG: Scan
        if (function_exists('htsfree_add_log')) {
            htsfree_add_log('Canonical scan : ' . $msg . ' (resolved preserves: ' . $st['resolved'] . ')');
        }

        wp_send_json_success(array('conflicts'=>$cs,'stats'=>$st,'total_found'=>$tf,'message'=>$msg));
    }

    public function ajax_resolve() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Permission denied');
        $pk = sanitize_text_field(wp_unslash($_POST['pair_key']??''));
        $wid = isset( $_POST['winner_id'] ) ? (int) $_POST['winner_id'] : 0; $lid = isset( $_POST['loser_id'] ) ? (int) $_POST['loser_id'] : 0;
        $act = sanitize_text_field(wp_unslash($_POST['resolve_action']??'canonical'));
        if (!$pk||!$wid||!$lid) wp_send_json_error('Missing parameters');
        if (!in_array($act,array('canonical','redirect','merge'))) $act='canonical';
        $this->resolve_conflict($pk,$wid,$lid,$act);
        wp_send_json_success(array('stats'=>self::get_stats(),'message'=>'Conflit resolu'));
    }

    public function ajax_dismiss() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Permission denied');
        $pk = sanitize_text_field(wp_unslash($_POST['pair_key']??''));
        if (!$pk) wp_send_json_error('Missing parameter');

        // Store full conflict data before removing (for restore)
        $cs = get_option(self::OPT_CONFLICTS,array());
        $dismissed_data = get_option('htsfree_canonical_dismissed_data', array());
        foreach ($cs as $c) {
            if ($c['pair_key'] === $pk) {
                $c['dismissed_at'] = current_time('mysql');
                $dismissed_data[$pk] = $c;

                // LOG: Dismiss with details
                if (function_exists('htsfree_add_log')) {
                    $ta = $c['title_a'] ?? 'ID '.$c['page_a'];
                    $tb = $c['title_b'] ?? 'ID '.$c['page_b'];
                    htsfree_add_log(sprintf('Canonical dismiss : "%s" vs "%s" (%s)', $ta, $tb, $c['layer_label']??$c['layer']??''));
                }
                break;
            }
        }
        update_option('htsfree_canonical_dismissed_data', $dismissed_data, false);

        // Add to dismissed keys list
        $d = get_option(self::OPT_DISMISSED,array());
        if (!in_array($pk,$d)) { $d[]=$pk; update_option(self::OPT_DISMISSED,$d,false); }

        // Remove from active conflicts
        $cs = array_values(array_filter($cs, function($c)use($pk){return $c['pair_key']!==$pk;}));
        update_option(self::OPT_CONFLICTS,$cs,false);

        wp_send_json_success(array('stats'=>self::get_stats()));
    }

    /**
     * AJAX: Restore a dismissed conflict
     */
    public function ajax_restore_dismissed() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Permission denied');
        $pk = sanitize_text_field(wp_unslash($_POST['pair_key']??''));
        if (!$pk) wp_send_json_error('Missing parameter');

        // Remove from dismissed keys
        $d = get_option(self::OPT_DISMISSED, array());
        $d = array_values(array_filter($d, function($k) use($pk) { return $k !== $pk; }));
        update_option(self::OPT_DISMISSED, $d, false);

        // Restore conflict data if available
        $dismissed_data = get_option('htsfree_canonical_dismissed_data', array());
        if (isset($dismissed_data[$pk])) {
            $restored = $dismissed_data[$pk];
            $restored['status'] = 'pending';
            unset($restored['dismissed_at']);
            $cs = get_option(self::OPT_CONFLICTS, array());
            $cs[] = $restored;
            update_option(self::OPT_CONFLICTS, $cs, false);
            unset($dismissed_data[$pk]);
            update_option('htsfree_canonical_dismissed_data', $dismissed_data, false);

            // LOG: Restore
            if (function_exists('htsfree_add_log')) {
                $ta = $restored['title_a'] ?? 'ID '.$restored['page_a'];
                $tb = $restored['title_b'] ?? 'ID '.$restored['page_b'];
                htsfree_add_log(sprintf('Canonical restore : "%s" vs "%s"', $ta, $tb));
            }
        }

        wp_send_json_success(array('stats'=>self::get_stats()));
    }

    public function ajax_save_settings() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Permission denied');
        $new = array(
            'enabled'=>sanitize_text_field(wp_unslash($_POST['enabled']??'1')),
            'auto_inject'=>sanitize_text_field(wp_unslash($_POST['auto_inject']??'1')),
            'self_referencing'=>sanitize_text_field(wp_unslash($_POST['self_referencing']??'1')),
            'strategy'=>sanitize_text_field(wp_unslash($_POST['strategy']??'smart')),
            'remove_wp_canonical'=>sanitize_text_field(wp_unslash($_POST['remove_wp_canonical']??'1')),
            'exclude_noindex'=>sanitize_text_field(wp_unslash($_POST['exclude_noindex']??'1')),
        );
        $old = self::get_settings();
        update_option(self::OPT_SETTINGS, $new);

        // LOG: Settings change with diff
        if (function_exists('htsfree_add_log')) {
            $changes = array();
            foreach ($new as $k => $v) {
                if (($old[$k] ?? '') != $v) $changes[] = $k . ': ' . ($old[$k]??'') . ' → ' . $v;
            }
            if (!empty($changes)) {
                htsfree_add_log('Canonical settings : ' . implode(', ', $changes));
            }
        }

        wp_send_json_success('OK');
    }

    public function ajax_set_manual() {
        check_ajax_referer('htsfree_admin_nonce','nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Permission denied');
        $pid = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0; $url_brut = esc_url_raw(wp_unslash($_POST['canonical_url']??'')); $url = trim( preg_replace( '/(?:%20)+$/', '', trim( $url_brut ) ) );
        if (!$pid) wp_send_json_error('Missing post ID');
        $old_url = get_post_meta($pid, self::META_CANONICAL, true);
        $url ? update_post_meta($pid,self::META_CANONICAL,$url) : delete_post_meta($pid,self::META_CANONICAL);

        // LOG: Manual canonical
        if (function_exists('htsfree_add_log')) {
            if ($url) {
                htsfree_add_log(sprintf('Canonical manual : "%s" → %s (was: %s)', get_the_title($pid), $url, $old_url ?: 'self'));
            } else {
                htsfree_add_log(sprintf('Canonical manual supprime : "%s" (was: %s)', get_the_title($pid), $old_url));
            }
        }

        wp_send_json_success('OK');
    }
}

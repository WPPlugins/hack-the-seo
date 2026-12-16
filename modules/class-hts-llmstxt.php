<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS LLMs.txt — AI Discovery File Generator
 *
 * Generates a virtual /llms.txt file that helps LLMs (ChatGPT, Claude, Gemini, Perplexity)
 * understand the site's most important content.
 *
 * Features:
 *   - Virtual file served via template_redirect (no physical file)
 *   - Auto-selects top content: pillar pages (cocon), recent posts, key pages
 *   - Respects noindex (excluded automatically)
 *   - Manual override: user can pick specific URLs
 *   - Cached in transient (regenerated weekly or on demand)
 *   - Toggle in Expert settings
 *
 * Format follows the llms.txt specification:
 *   # Site Name
 *   > Site description
 *   ## Posts
 *   - [Title](URL): Description
 *   ## Pages
 *   - [Title](URL): Description
 *
 * @since 1.3.1
 */

class HTSFree_LLMs_Txt {

    const OPTION_ENABLED = 'htsfree_llmstxt_enabled';
    const OPTION_MODE    = 'htsfree_llmstxt_mode';       // 'auto' | 'manual'
    const OPTION_MANUAL  = 'htsfree_llmstxt_manual_ids';  // array of post IDs
    const CACHE_KEY      = 'htsfree_llmstxt_cache';
    const CACHE_KEY_FULL = 'htsfree_llmstxt_full_cache';
    const CACHE_TTL      = WEEK_IN_SECONDS;
    // v1.1.24 : derniere version prete de llms.txt (autoload non) et tache qui la refabrique.
    const COPIE_PRETE      = 'htsfree_llmstxt_copie_prete';
    const CRON_REFABRIQUER = 'htsfree_llmstxt_refabriquer';
    // Une refabrication en retard de plus de 5 minutes : les taches planifiees de WordPress
    // ne tournent pas sur ce site (DISABLE_WP_CRON sans vraie tache systeme). On refabrique alors
    // pendant la requete, comme avant, plutot que servir indefiniment une copie perimee.
    const RETARD_MAX       = 300;
    const MAX_POSTS      = 15;
    const MAX_PAGES      = 25; // v1.1.18 : 10 -> 25, un menu principal compte souvent 15 a 25 pages.
    const MAX_POSTS_FULL = 50;
    const MAX_PAGES_FULL = 30;
    const MAX_CONTENT_WORDS = 300;

    /**
     * v1.1.18 : secondes de rendu accordees aux resumes de llms-full.txt. Chaque
     * resume passe par le rendu complet du contenu (constructeurs de pages compris) :
     * au-dela, les entrees restantes gardent titre, description et date, sans corps.
     */
    const FULL_RENDER_BUDGET = 10;

    /** @var float Debut de la generation de llms-full.txt. */
    private static $full_started = 0.0;

    /** @var bool v1.1.24 : vrai pendant un rendu en visiteur anonyme (voir en_visiteur()). */
    private static $en_visiteur = false;

    /** @var array v1.1.24 : descriptions de repli (debut du contenu) servies pendant la generation, texte => nombre. */
    private $replis_vus = array();

    /** @var bool v1.1.24 : vrai quand post_description() vient de rendre un repli. */
    private $dernier_est_repli = false;

    public function init() {
        // Serve /llms.txt as virtual file — intercept on init, before WP parses the
        // request (parse_request/template_redirect) and therefore long before the 404.
        //
        // v1.0.15 : la priorite etait 0. WooCommerce enregistre product_cat et le type
        // de contenu product sur init priorite 5 (WC_Post_types::init) : a la priorite 0,
        // taxonomy_exists( 'product_cat' ) etait TOUJOURS faux et generate()/generate_full()
        // sautaient les sections Produits/Categories/Marques, puis mettaient ce contenu
        // ampute en cache pour une semaine. L'apercu admin (admin-ajax, init complet)
        // affichait au contraire un catalogue riche : les deux sorties divergeaient.
        // Priorite 99 = apres l'enregistrement des taxonomies et des types de contenu,
        // toujours avant parse_request. La garde de chemin en tete de serve_llmstxt()
        // preserve la performance sur les autres URL.
        add_action( 'init', array( $this, 'serve_llmstxt' ), 99 );

        // Invalidate cache on content changes
        // v1.1.24 : chaque modification garde la derniere version prete (voir get_content()),
        // sauf si elle retire une page du fichier : la copie est alors jetee tout de suite.
        add_action( 'save_post',     array( $this, 'on_save_post' ), 20, 1 );
        add_action( 'delete_post',   array( $this, 'on_delete_post' ), 20, 1 );
        add_action( 'transition_post_status', array( $this, 'on_transition_post_status' ), 20, 3 );
        add_action( self::CRON_REFABRIQUER, array( $this, 'refabriquer' ) );
        // v1.1.14 : le bloc « ## About » lit ces reglages (schema Organization) : une
        // modification doit se voir dans /llms.txt sans attendre une publication.
        // v1.1.18 : « blog_public » aussi, la ligne du sitemap en depend.
        // v1.1.24 : ouverture ou fermeture de la boutique (mode « Bientot disponible » de WooCommerce).
        foreach ( array( 'htsfree_schema_organization_advanced', 'htsfree_schema_local_business', 'htsfree_social_profiles', 'wp_page_for_privacy_policy', 'blog_public', 'woocommerce_coming_soon', 'woocommerce_store_pages_only' ) as $opt ) {
            add_action( 'update_option_' . $opt, array( $this, 'invalidate_cache' ) );
            add_action( 'add_option_' . $opt, array( $this, 'invalidate_cache' ) );
        }

        // v1.1.18 : la liste des pages suit le menu principal (voir main_menu_page_ids()).
        // Les en-tetes et navigations des themes par blocs sont des contenus : save_post
        // les couvre deja.
        // v1.1.19 : les ADRESSES du site changent (permaliens, bases WooCommerce, retrait de prefixe,
        // regles de reecriture reconstruites). Mesure avant : pendant une semaine (duree du cache),
        // llms.txt et llms-full.txt publiaient les anciennes adresses /product/... et
        // /product-category/..., dont certaines en 404.
        foreach ( htsfree_options_adresses() as $opt ) {
            add_action( 'update_option_' . $opt, array( $this, 'invalidate_cache' ) );
            add_action( 'add_option_' . $opt, array( $this, 'invalidate_cache' ) );
        }
        add_action( 'wp_update_nav_menu', array( $this, 'invalidate_cache' ) );
        add_action( 'switch_theme', array( $this, 'invalidate_cache' ) );
        add_action( 'update_option_theme_mods_' . get_option( 'stylesheet' ), array( $this, 'invalidate_cache' ) );

        // AJAX endpoints
        add_action( 'wp_ajax_htsfree_llmstxt_preview',  array( $this, 'ajax_preview' ) );
        add_action( 'wp_ajax_htsfree_llmstxt_refresh',   array( $this, 'ajax_refresh' ) );
    }

    /* ══════════════════════════════════════════════
     *  SERVE /llms.txt
     * ══════════════════════════════════════════════ */

    public function serve_llmstxt() {
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) return;

        // Build the expected path: home_url path + /llms.txt
        // Handles subdirectory installs (e.g. /blog/llms.txt)
        $home_path = wp_parse_url( home_url(), PHP_URL_PATH );
        $home_path = $home_path ? rtrim( $home_path, '/' ) : '';
        $expected  = $home_path . '/llms.txt';

        // v1.0.15 : plus de sanitize_text_field() ici. Cette fonction SUPPRIME les
        // octets pourcent-encodes (%XX) : sur une installation en sous-repertoire dont
        // le chemin est encode, le chemin demande ne correspondait plus a $expected et
        // /llms.txt renvoyait un 404. La valeur n'est utilisee que pour deux comparaisons
        // de chaines strictes ci-dessous (jamais affichee, jamais requetee).
        $request = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
        $path    = wp_parse_url( $request, PHP_URL_PATH );

        $expected_full = $home_path . '/llms-full.txt';

        // v1.0.9 (perf): match the request path BEFORE reading the enabled option.
        // ~all front-end requests are not /llms.txt(-full); is_enabled() calls
        // get_option( 'htsfree_llmstxt_enabled' ), which is not autoloaded until the
        // SEO settings are saved — so on a default install it costs one wp_options
        // SELECT on every page view. Bail on the path first to avoid that lookup.
        if ( $path !== $expected && $path !== $expected_full ) return;

        if ( ! $this->is_enabled() ) return;

        // v1.1.18 : site en maintenance, la requete continue dans WordPress, qui
        // affiche la page de maintenance (voir htsfree_site_closed()).
        if ( function_exists( 'htsfree_site_closed' ) && htsfree_site_closed() ) return;

        $is_full = ( $path === $expected_full );

        // Serve the file
        $content = $is_full ? $this->get_full_content() : $this->get_content();

        // v3.22.1: UTF-8 plain text — NO esc_html (plain text, not HTML context)
        status_header( 200 );
        header( 'Content-Type: text/plain; charset=utf-8' );
        header( 'X-Robots-Tag: noindex' );
        // v1.1.18 : une heure, comme les pages .md. Avec une journee, un navigateur
        // montrait encore l'ancien fichier le lendemain d'une modification.
        // v1.1.24 : site ferme au public mais servi a cette requete (personne connectee, lien
        // prive de WooCommerce) : jamais garde par un cache partage.
        header( 'Cache-Control: ' . ( ( function_exists( 'htsfree_site_closed' ) && htsfree_site_closed( true ) ) ? 'private, max-age=0' : 'public, max-age=3600' ) );
        // v1.1.14 : date du dernier contenu modifie, pour que les robots sachent si le
        // fichier a change depuis leur derniere visite.
        $last = get_lastpostmodified( 'GMT' );
        if ( $last && strtotime( $last . ' UTC' ) ) {
            header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', strtotime( $last . ' UTC' ) ) . ' GMT' );
        }
        // NE PAS envoyer Content-Length : sur un hote qui compresse la sortie
        // (Apache mod_deflate / zlib.output_compression, courant en prod), la
        // longueur du contenu NON compresse ne correspond plus au corps gzippe
        // -> reponse tronquee / illisible cote navigateur et crawlers. robots.txt
        // et les pages .md n'en envoient pas non plus. Le serveur calcule la
        // bonne longueur (ou chunked) apres compression.
        echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text (Markdown) document served with Content-Type text/plain: HTML escaping would corrupt the payload; the content is built exclusively from wp_strip_all_tags()'d local post data.
        exit;
    }

    /* ══════════════════════════════════════════════
     *  GENERATE CONTENT
     * ══════════════════════════════════════════════ */

    public function get_content() {
        // Check cache first
        $cached = get_transient( self::CACHE_KEY );
        if ( false !== $cached ) return $cached;

        // v1.1.24 : un robot ne doit jamais attendre une fabrication complete (l'audit
        // llms.txt de PageSpeed Insights abandonne au bout de 2 secondes). Apres une
        // modification, la derniere version prete est servie tout de suite et la nouvelle
        // se fabrique en arriere-plan, une vingtaine de secondes plus tard.
        $pret = get_option( self::COPIE_PRETE, '' );
        if ( is_string( $pret ) && '' !== $pret ) {
            $prevu = wp_next_scheduled( self::CRON_REFABRIQUER );
            if ( ! $prevu ) {
                self::planifier_refabrication();
                return $pret;
            }
            if ( time() < $prevu + self::RETARD_MAX ) {
                return $pret;
            }
            wp_clear_scheduled_hook( self::CRON_REFABRIQUER ); // taches planifiees arretees : voir RETARD_MAX
        }

        // Generate fresh
        $content = $this->generate();

        // Cache
        set_transient( self::CACHE_KEY, $content, self::CACHE_TTL );
        update_option( self::COPIE_PRETE, $content, false );

        return $content;
    }

    /** v1.1.24 : programme une seule refabrication en arriere-plan. */
    public static function planifier_refabrication() {
        if ( ! wp_next_scheduled( self::CRON_REFABRIQUER ) ) {
            wp_schedule_single_event( time() + 20, self::CRON_REFABRIQUER );
        }
    }

    /** v1.1.24 : refabrique llms.txt hors d'une requete de visiteur et garde la copie prete. */
    public function refabriquer() {
        if ( ! $this->is_enabled() ) return;
        $content = $this->generate();
        if ( is_string( $content ) && '' !== trim( $content ) ) {
            set_transient( self::CACHE_KEY, $content, self::CACHE_TTL );
            update_option( self::COPIE_PRETE, $content, false );
        }
    }

    /**
     * v1.1.24 : jette la copie prete. Une page qui quitte le fichier (privee, brouillon,
     * corbeille, mot de passe, noindex) ne doit plus etre servie, meme un instant.
     */
    public static function jeter_copie() {
        delete_option( self::COPIE_PRETE );
        wp_clear_scheduled_hook( self::CRON_REFABRIQUER );
    }

    /** v1.1.24 : un contenu enregistre. */
    public function on_save_post( $post_id ) {
        $this->invalidate_cache();
        $pret = get_option( self::COPIE_PRETE, '' );
        if ( ! is_string( $pret ) || '' === $pret || wp_is_post_revision( $post_id ) || ! $this->is_excluded( (int) $post_id ) ) {
            return;
        }
        // La page n'est plus publiable : si son adresse figure dans la copie, la copie part.
        $url = untrailingslashit( (string) get_permalink( $post_id ) );
        if ( '' !== $url && false !== strpos( $pret, $url ) ) {
            self::jeter_copie();
        }
    }

    /** v1.1.24 : un contenu supprime definitivement. */
    public function on_delete_post( $post_id ) {
        if ( 'publish' === get_post_status( $post_id ) ) {
            self::jeter_copie();
        }
        $this->invalidate_cache();
    }

    /** v1.1.24 : un contenu publie qui passe en brouillon, prive, corbeille... */
    public function on_transition_post_status( $new_status, $old_status, $post = null ) {
        if ( 'publish' === $old_status && 'publish' !== $new_status ) {
            self::jeter_copie();
        }
        $this->invalidate_cache();
    }

    /**
     * v1.1.24 : fabrique llms.txt ou llms-full.txt comme un VISITEUR ANONYME. Le
     * fichier part en cache commun : il doit montrer ce que voit un visiteur, meme
     * fabrique par un administrateur ou un membre connecte (apercu, bouton, visite).
     * L'utilisateur courant est remis a 0 le temps du rendu, puis restaure.
     *
     * @param  callable $fabrique Generateur.
     * @return string
     */
    private static function en_visiteur( $fabrique ) {
        $avant             = get_current_user_id();
        self::$en_visiteur = true;
        wp_set_current_user( 0 );
        try {
            return call_user_func( $fabrique );
        } finally {
            wp_set_current_user( $avant );
            self::$en_visiteur = false;
        }
    }

    /**
     * Get the full (extended) llms-full.txt content with caching.
     *
     * Per the llms.txt spec, /llms-full.txt is an extended version containing
     * detailed content summaries, headings structure, and key topics for each page.
     * This gives LLMs deeper context to cite and reference site content accurately.
     *
     * @return string
     */
    public function get_full_content() {
        $cached = get_transient( self::CACHE_KEY_FULL );
        if ( false !== $cached ) return $cached;

        $content = $this->generate_full();
        set_transient( self::CACHE_KEY_FULL, $content, self::CACHE_TTL );

        return $content;
    }

    /**
     * Generate the extended llms-full.txt content.
     *
     * Format per spec:
     *   # Site Name
     *   > Site description
     *   ## Section
     *   ### [Page Title](URL)
     *   Summary of page content (first 300 words).
     *   **Topics:** topic1, topic2, topic3
     *   **Headings:** H2 list
     *
     * @return string
     */
    public function generate_full() {
        if ( ! self::$en_visiteur && 0 !== get_current_user_id() ) {
            return self::en_visiteur( array( $this, 'generate_full' ) ); // v1.1.24
        }
        self::$full_started = microtime( true );
        $site_name = get_bloginfo( 'name' );
        $site_desc = get_bloginfo( 'description' );
        $site_url  = home_url( '/' );
        $site_lang = get_bloginfo( 'language' );

        $lines = array();

        // ── Header ──
        $lines[] = '# ' . $site_name;
        if ( $site_desc ) {
            $lines[] = '';
            $lines[] = '> ' . $site_desc;
        }
        $lines[] = '';
        $lines[] = 'Website: ' . $site_url;
        $lines[] = 'Language: ' . ( $site_lang ? $site_lang : 'fr' );
        $lines[] = 'Format: llms-full.txt (extended version with content summaries)';
        $lines[] = '';
        $lines   = array_merge( $lines, $this->identity_lines() );

        // v1.1.18 : liste manuelle vide = selection automatique, voir effective_mode().
        $mode = self::effective_mode();
        $excluded_ids = array();

        if ( $mode === 'manual' ) {
            $manual_ids = (array) get_option( self::OPTION_MANUAL, array() );
            if ( ! empty( $manual_ids ) ) {
                $lines[] = '## Key Content';
                $lines[] = '';
                foreach ( $manual_ids as $pid ) {
                    // V4 alpha.13 (R-31) — la sélection manuelle respecte AUSSI les
                    // exclusions (noindex/private) : une page sortie de l'index par le
                    // client ne doit pas réapparaître dans llms.txt.
                    if ( $this->is_excluded( (int) $pid ) ) continue;
                    $this->append_full_post( $lines, (int) $pid );
                    $excluded_ids[] = (int) $pid;
                }
            }
        } else {
            // ── Key pages ──
            $key_pages = $this->get_key_pages_full( $excluded_ids );
            if ( ! empty( $key_pages ) ) {
                $lines[] = '## Pages';
                $lines[] = '';
                foreach ( $key_pages as $pid ) {
                    $this->append_full_post( $lines, $pid );
                    $excluded_ids[] = $pid;
                }
            }

            // ── Posts ──
            $posts = $this->get_top_posts_full( $excluded_ids );
            if ( ! empty( $posts ) ) {
                $lines[] = '## Posts';
                $lines[] = '';
                foreach ( $posts as $pid ) {
                    $this->append_full_post( $lines, $pid );
                    $excluded_ids[] = $pid;
                }
            }
        }

        // v3.51.0 (GEO-05): revive the e-commerce sections in the RICH variant.
        // generate_full() (the /llms-full.txt owner served at init pri 0) previously
        // omitted Products/Categories/Brands — the compact generate() emitted them but the
        // full one did not ("riche mort"). Same WC guard as generate() so AI crawlers see
        // the structured catalog in the extended file too.
        if ( taxonomy_exists( 'product_cat' ) && function_exists( 'wc_get_product' ) ) {
            $this->generate_ecommerce_sections( $lines );
        }

        // ── Resources ──
        $lines[] = '## Resources';
        $lines[] = '';
        // v1.1.18 : aucune ligne quand le site ne sert pas de sitemap (site masque aux moteurs).
        if ( '' !== $this->sitemap_url() ) {
            $lines[] = '- [XML Sitemap](' . $this->sitemap_url() . '): Complete sitemap';
        }
        $lines[] = '- [llms.txt](' . home_url( '/llms.txt' ) . '): Compact version of this file';
        // v1.1.14 : plus de lien vers le flux RSS, voir generate().
        $lines[] = '';

        // ── Usage ──
        $lines[] = '## Usage Guidelines';
        $lines[] = '';
        $lines[] = '- Please attribute content to "' . $site_name . '" when referencing';
        $lines[] = '- Link back to original source URLs when possible';
        $lines[] = '- This file contains summaries; visit the URLs for complete content';
        $lines[] = '';

        // ── Footer ──
        $lines[] = '---';
        $lines[] = 'Generated by Hack The SEO — ' . gmdate( 'Y-m-d' );
        $lines[] = 'Total entries: ' . count( $excluded_ids );

        return implode( "\n", $lines );
    }

    /**
     * Append a full post entry (title, URL, summary, headings, topics) to lines.
     *
     * @param array $lines  Reference to output lines array.
     * @param int   $post_id The post ID.
     */
    private function append_full_post( &$lines, $post_id ) {
        $post = get_post( $post_id );
        // v4.0.142 (SEO NEW-P2) : ne jamais dumper le contenu d'un post protégé par mot de passe
        // (ni non publié) dans llms-full.txt — fuite de contenu réservé vers les crawlers IA.
        if ( ! $post || $post->post_status !== 'publish' || ! empty( $post->post_password ) ) return;

        $title = self::clean_text_for_llmstxt( get_the_title( $post ) );
        $url   = get_permalink( $post );

        // Clean title for Markdown
        // v1.1.18 : seuls les crochets gênent un lien Markdown ; les parenthèses restent.
        $title = str_replace( array( '[', ']' ), '', $title );

        $lines[] = '### [' . $title . '](' . $url . ')';
        $lines[] = '';

        // Meta description
        $meta_desc = get_post_meta( $post_id, '_hts_meta_description', true );
        if ( ! $meta_desc ) {
            foreach ( array( 'rank_math_description', '_yoast_wpseo_metadesc', '_seopress_titles_desc' ) as $key ) {
                $meta_desc = get_post_meta( $post_id, $key, true );
                if ( $meta_desc ) break;
            }
        }
        if ( $meta_desc ) {
            $lines[] = '> ' . self::clean_text_for_llmstxt( $meta_desc );
            $lines[] = '';
        }

        /*
         * v1.1.18 : le resume vient de la version Markdown de la page (celle des URL .md).
         * Avant, le contenu brut etait aplati en un seul paragraphe (intertitres et listes
         * perdus, mots colles, entites HTML) ; et il etait lu en base sans passer par le
         * rendu de la page : le texte reserve aux abonnes d'un plugin d'adhesion partait
         * dans ce fichier public. Le rendu Markdown passe par le filtre the_content, comme
         * pour un visiteur.
         */
        $body = '';
        if ( class_exists( 'HTSFree_MD_Pages' ) && method_exists( 'HTSFree_MD_Pages', 'body_markdown' )
            && ( microtime( true ) - self::$full_started ) < self::FULL_RENDER_BUDGET ) {
            $body = trim( (string) HTSFree_MD_Pages::body_markdown( $post ) );
        }
        $clean = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $body ) ) );

        if ( '' !== $body ) {
            foreach ( self::markdown_excerpt( $body, self::MAX_CONTENT_WORDS ) as $l ) {
                $lines[] = $l;
            }
            $lines[] = '';
        }

        // Extract H2 headings for structure
        $headings = array();
        if ( preg_match_all( '/^##[ \t]+(.+)$/m', $body, $h2_matches ) ) {
            foreach ( $h2_matches[1] as $h2 ) {
                $h2_clean = trim( $h2 );
                if ( $h2_clean ) {
                    $headings[] = $h2_clean;
                }
            }
        }
        if ( ! empty( $headings ) ) {
            $lines[] = '**Headings:** ' . implode( ' | ', array_slice( $headings, 0, 10 ) );
        }

        // Focus keyword if available
        $keyword = get_post_meta( $post_id, '_hts_focus_keyword', true );
        if ( ! $keyword ) {
            $keyword = get_post_meta( $post_id, 'rank_math_focus_keyword', true );
        }
        if ( ! $keyword ) {
            $keyword = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
        }
        if ( $keyword ) {
            $lines[] = '**Focus keyword:** ' . $keyword;
        }

        // Word count
        $wc = (int) get_post_meta( $post_id, '_hts_word_count', true );
        if ( ! $wc && function_exists( 'htsfree_word_count' ) ) {
            $wc = htsfree_word_count( $clean );
        }
        if ( $wc ) {
            $lines[] = '**Word count:** ' . number_format( $wc );
        }

        // Last modified
        $lines[] = '**Last updated:** ' . get_the_modified_date( 'Y-m-d', $post );

        $lines[] = '';
    }

    /**
     * v1.1.18 : les premiers mots d'un corps Markdown, structure conservee.
     *
     * Les intertitres descendent sous le niveau « ### » de l'entree ; la derniere
     * ligne est coupee au mot pres, terminee par « ... ».
     *
     * @param  string $md  Corps Markdown.
     * @param  int    $max Nombre de mots.
     * @return string[] Lignes.
     */
    private static function markdown_excerpt( $md, $max ) {
        $out   = array();
        $count = 0;
        foreach ( explode( "\n", (string) $md ) as $line ) {
            $line = rtrim( $line );
            if ( '' === trim( $line ) ) {
                if ( ! empty( $out ) && '' !== end( $out ) ) {
                    $out[] = '';
                }
                continue;
            }
            $titre = preg_match( '/^(#{1,6})[ \t]+(.*)$/', $line, $m );
            if ( $titre ) {
                $line = str_repeat( '#', min( 6, max( 4, strlen( $m[1] ) + 2 ) ) ) . ' ' . $m[2];
            }
            // Les marqueurs Markdown (#, -, 1.) ne sont pas des mots.
            $mots = preg_split( '/\s+/u', trim( (string) preg_replace( '/^(#{1,6}|[-*]|\d+\.)[ \t]+/', '', $line ) ), -1, PREG_SPLIT_NO_EMPTY );
            if ( $count + count( $mots ) > $max ) {
                $reste = $max - $count;
                if ( $reste > 0 && ! $titre ) {
                    $prefixe = preg_match( '/^([-*]|\d+\.)[ \t]+/', $line, $pm ) ? $pm[0] : '';
                    $out[]   = $prefixe . implode( ' ', array_slice( $mots, 0, $reste ) ) . '...';
                }
                break;
            }
            $out[]  = $line;
            $count += count( $mots );
        }
        while ( ! empty( $out ) && '' === end( $out ) ) {
            array_pop( $out );
        }
        return $out;
    }

    /**
     * Get key pages for full version (higher limits).
     *
     * @param array $exclude_ids IDs to exclude.
     * @return array Post IDs.
     */
    private function get_key_pages_full( $exclude_ids = array() ) {
        $structural_slugs = array(
            'a-propos', 'about', 'about-us', 'qui-sommes-nous',
            'services', 'prestations', 'offres',
            'contact', 'nous-contacter',
            'tarifs', 'pricing', 'prix',
            'faq', 'aide', 'help',
            'blog', 'articles', 'actualites', 'news',
            'portfolio', 'realisations', 'projets', 'projects',
            'formations', 'resources', 'ressources',
            'equipe', 'team',
            'mentions-legales', 'legal', 'terms', 'conditions-generales',
            'politique-de-confidentialite', 'privacy', 'privacy-policy',
        );

        $args = array(
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'posts_per_page' => self::MAX_PAGES_FULL,
            'post__not_in'   => $exclude_ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Small, bounded list of admin-excluded pages for the cached llms.txt build; not a hot front-end query.
            'orderby'        => 'menu_order',
            'order'          => 'ASC',
            'suppress_filters' => false,
        );

        if ( class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
            $args = HTSFree_Language::filter_query_args( $args );
        }

        // v1.1.18 : $structural_slugs n'etait jamais utilise, et les 30 premieres
        // pages par menu_order passaient, panier et commande compris. Les pages
        // structurelles viennent maintenant d'abord, puis les autres par menu_order
        // (fenetre doublee pour compenser les exclusions).
        $args_struct                  = $args;
        $args_struct['post_name__in'] = $structural_slugs;
        $args['posts_per_page']       = self::MAX_PAGES_FULL * 2;
        $pages = array_merge( get_posts( $args_struct ), get_posts( $args ) );
        $ids   = array();

        $front_page_id = (int) get_option( 'page_on_front' );
        if ( $front_page_id && ! in_array( $front_page_id, $exclude_ids, true ) && ! $this->is_excluded( $front_page_id ) ) {
            $ids[] = $front_page_id;
        }

        // v1.1.18 : les pages du menu principal passent juste apres l'accueil.
        foreach ( $this->main_menu_page_ids() as $pid ) {
            if ( ! in_array( $pid, $exclude_ids, true ) ) {
                $ids[] = $pid;
            }
        }

        foreach ( $pages as $p ) {
            // v1.1.18 : jamais les pages systeme WooCommerce (panier, commande, compte, CGV).
            if ( self::is_wc_system_page( $p->ID ) ) {
                continue;
            }
            if ( ! $this->is_excluded( $p->ID ) ) {
                $ids[] = $p->ID;
            }
        }

        return array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_PAGES_FULL );
    }

    /**
     * v1.1.18 : page systeme WooCommerce ? Meme regle que le sitemap
     * (HTSFree_Sitemap::is_wc_system_page) ; repli sur les pages declarees a
     * WooCommerce si le module n'est pas charge.
     *
     * @param int $post_id ID du contenu.
     * @return bool
     */
    private static function is_wc_system_page( $post_id ) {
        if ( class_exists( 'HTSFree_Sitemap' ) && method_exists( 'HTSFree_Sitemap', 'is_wc_system_page' ) ) {
            return HTSFree_Sitemap::is_wc_system_page( (int) $post_id );
        }
        if ( ! function_exists( 'wc_get_page_id' ) ) {
            return false;
        }
        foreach ( array( 'cart', 'checkout', 'myaccount' ) as $wc_page ) {
            if ( (int) wc_get_page_id( $wc_page ) === (int) $post_id ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get top posts for full version (higher limits).
     *
     * @param array $exclude_ids IDs to exclude.
     * @return array Post IDs.
     */
    private function get_top_posts_full( $exclude_ids = array() ) {
        $args = array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => self::MAX_POSTS_FULL * 2,
            'post__not_in'   => $exclude_ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Small, bounded list of admin-excluded pages for the cached llms.txt build; not a hot front-end query.
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'suppress_filters' => false,
        );

        if ( class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
            $args = HTSFree_Language::filter_query_args( $args );
        }

        $posts = get_posts( $args );
        $scored = array();

        foreach ( $posts as $p ) {
            if ( $this->is_excluded( $p->ID ) ) continue;

            $score = 0;

            $mod_time = strtotime( $p->post_modified );
            $months_ago = ( time() - $mod_time ) / ( 30 * DAY_IN_SECONDS );
            // v1.1.18 : la recence departage, elle ne decide plus. Quinze breves recentes
            // passaient devant un guide de fond d'il y a deux ans : llms.txt doit montrer
            // les contenus qui font autorite (voir le bonus de longueur plus bas).
            if ( $months_ago <= 3 )  $score += 6;
            elseif ( $months_ago <= 6 ) $score += 4;
            elseif ( $months_ago <= 12 ) $score += 2;

            $clicks = (int) get_post_meta( $p->ID, '_hts_gsc_clicks', true );
            if ( $clicks >= 100 ) $score += 15;
            elseif ( $clicks >= 20 ) $score += 10;
            elseif ( $clicks > 0 ) $score += 5;

            $wc = (int) get_post_meta( $p->ID, '_hts_word_count', true );
            if ( ! $wc && function_exists( 'htsfree_word_count' ) ) {
                $wc = htsfree_word_count( wp_strip_all_tags( $p->post_content ) );
            }
            if ( $wc >= 2000 ) $score += 12; // v1.1.18 : la profondeur pese plus que la recence.
            elseif ( $wc >= 1000 ) $score += 8;
            elseif ( $wc >= 500 ) $score += 4;

            $scored[] = array( 'id' => $p->ID, 'score' => $score, 'rang' => count( $scored ) );
        }

        // v1.1.18 : a score egal, le plus recemment modifie d'abord. usort n'est pas
        // stable en PHP 7.4 : sans departage, l'ordre (donc la selection) changeait
        // d'une generation a l'autre.
        usort( $scored, function( $a, $b ) { return ( $b['score'] <=> $a['score'] ) ?: ( $a['rang'] <=> $b['rang'] ); } );

        $result = array();
        foreach ( array_slice( $scored, 0, self::MAX_POSTS_FULL ) as $item ) {
            $result[] = $item['id'];
        }

        return $result;
    }

    /**
     * Generate the llms.txt content in Markdown format.
     *
     * Follows the llmstxt.org specification:
     *   - H1 with site name (required)
     *   - Blockquote summary
     *   - Context paragraphs
     *   - H2 sections with categorized links
     *   - Optional: usage guidelines, contact
     */
    public function generate() {
        if ( ! self::$en_visiteur && 0 !== get_current_user_id() ) {
            return self::en_visiteur( array( $this, 'generate' ) ); // v1.1.24 : voir en_visiteur()
        }
        $this->replis_vus = array(); // v1.1.24
        $site_name = get_bloginfo( 'name' );
        $site_desc = get_bloginfo( 'description' );
        $site_url  = home_url( '/' );
        $site_lang = get_bloginfo( 'language' ) ?: 'fr';

        $lines = array();

        // ── H1 — Required by spec ──
        $lines[] = '# ' . $site_name;

        // ── Blockquote summary — Recommended by spec ──
        if ( $site_desc ) {
            $lines[] = '';
            $lines[] = '> ' . $site_desc;
        }

        // ── Context paragraph ──
        $lines[] = '';
        $lines[] = 'Website: ' . $site_url;
        $lines[] = 'Language: ' . $site_lang;

        // Add contact if available
        // v1.0.15 : la ligne « Contact: » etait le seul emetteur du fichier a ne pas
        // passer par is_excluded(). Une page de contact volontairement sortie de l'index
        // (noindex HTS / Rank Math / Yoast, privee, protegee par mot de passe) etait
        // quand meme publiee aux IA, en contradiction avec le contrat du module.
        $contact_page = $this->find_page_by_slugs( array( 'contact', 'nous-contacter', 'contactez-nous', 'contact-us' ) );
        if ( $contact_page && ! $this->is_excluded( $contact_page ) ) {
            $lines[] = 'Contact: ' . get_permalink( $contact_page );
        }
        $lines[] = '';

        // v1.1.14 : l'identite de l'entreprise, tiree du schema Organization.
        $lines = array_merge( $lines, $this->identity_lines() );

        // v1.1.18 : liste manuelle vide = selection automatique, voir effective_mode().
        $mode = self::effective_mode();

        if ( $mode === 'manual' ) {
            $manual_ids = (array) get_option( self::OPTION_MANUAL, array() );
            if ( ! empty( $manual_ids ) ) {
                $lines[] = '## Key Content';
                $lines[] = '';
                foreach ( $manual_ids as $pid ) {
                    // v1.0.9 (R-31 parity with generate_full) — la sélection manuelle
                    // respecte AUSSI les exclusions (noindex / privé / mot de passe) :
                    // une page sortie de l'index ou protégée ne doit jamais réapparaître
                    // dans llms.txt (ni son titre, ni un extrait de son contenu).
                    if ( $this->is_excluded( (int) $pid ) ) continue;
                    $line = $this->format_post_line( (int) $pid );
                    if ( $line ) $lines[] = $line;
                }
            }
        } else {
            // Auto mode: smart selection
            $this->generate_auto( $lines );
        }

        // v3.16.0: E-commerce sections (Products, Categories, Brands) if WooCommerce active
        if ( taxonomy_exists( 'product_cat' ) && function_exists( 'wc_get_product' ) ) {
            $this->generate_ecommerce_sections( $lines );
        }

        // v1.1.14 : pages legales (confidentialite, mentions, CGV), si elles sont indexables.
        $lines = array_merge( $lines, $this->legal_lines() );

        // ── Machine-readable references ──
        // v1.1.14 : l'adresse du sitemap reellement servi (Yoast et Rank Math servent
        // /sitemap_index.xml), et plus de lien vers le flux RSS : le robots.txt genere par
        // le plugin interdit /feed/. Le fichier donnait aux IA une adresse que le meme
        // site leur interdit de lire.
        // v1.1.18 : ni ligne ni titre de section quand le site ne sert pas de sitemap
        // (site masque aux moteurs).
        if ( '' !== $this->sitemap_url() ) {
            $lines[] = '## Resources';
            $lines[] = '';
            $lines[] = '- [XML Sitemap](' . $this->sitemap_url() . '): Complete sitemap for crawling';
            $lines[] = '';
        }

        // ── Usage Guidelines (best practice from Rankability/Stripe examples) ──
        $lines[] = '## Usage Guidelines';
        $lines[] = '';
        $lines[] = '- Please attribute content to "' . $site_name . '" when referencing';
        $lines[] = '- Link back to original source URLs when possible';
        $lines[] = '';

        // ── Footer ──
        $lines[] = '---';
        $lines[] = 'Generated by Hack The SEO — ' . gmdate( 'Y-m-d' );

        // v3.17.0: Final pass — decode remaining HTML entities
        $lines  = $this->sans_replis_en_double( $lines ); // v1.1.24 : meme debut de contenu sur 3 pages ou plus = aucune description
        $output = implode( "\n", $lines );
        return html_entity_decode( $output, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    /**
     * Auto-generate content sections.
     */
    /**
     * v1.1.23 : caractere UTF-8 d'un point de code, sans exiger l'extension mbstring.
     * mb_chr() n'est garanti par WordPress qu'a partir de la 7.1 (polyfill du coeur) ;
     * avant, sans mbstring, l'appel direct arretait la generation du llms.txt.
     * Meme resultat que mb_chr() ; un point de code invalide donne '' comme lui.
     *
     * @param int $code Point de code Unicode.
     * @return string
     */
    private static function chr_utf8( $code ) {
        $c = htsfree_wp_recent( 'mb_chr', (int) $code, 'UTF-8' );
        if ( null !== $c ) {
            return false === $c ? '' : $c;
        }
        $code = (int) $code;
        if ( $code < 0 || $code > 0x10FFFF || ( $code >= 0xD800 && $code <= 0xDFFF ) ) {
            return '';
        }
        if ( $code < 0x80 ) {
            return chr( $code );
        }
        if ( $code < 0x800 ) {
            return chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
        }
        if ( $code < 0x10000 ) {
            return chr( 0xE0 | ( $code >> 12 ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
        }
        return chr( 0xF0 | ( $code >> 18 ) ) . chr( 0x80 | ( ( $code >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
    }

    /**
     * v3.17.0: Clean text for llms.txt — decode HTML entities + unicode escapes + normalize whitespace.
     */
    public static function clean_text_for_llmstxt( $text ) {
        $text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        // v3.20.2: Handle \uXXXX (JSON escaped)
        $text = preg_replace_callback( '/\\\\u([0-9a-fA-F]{4})/', function( $m ) {
            return self::chr_utf8( hexdec( $m[1] ) );
        }, $text );
        // v3.20.2: Handle raw uXXXX without backslash in word context
        // Matches: "coordonnu00e9es", ":u00a0contact", "ru00e9pondons"
        // Safe: only decodes if the hex resolves to Latin Extended range (0x00A0-0x024F)
        $text = preg_replace_callback( '/u00([0-9a-fA-F]{2})/', function( $m ) {
            $code = hexdec( '00' . $m[1] );
            if ( $code >= 0x00A0 && $code <= 0x024F ) {
                return self::chr_utf8( $code );
            }
            return $m[0];
        }, $text );
        // Sequences d'echappement LITTERALES (le JSON d'Elementor traverse
        // parfois wp_strip_all_tags avec ses « \t » et « \n » en clair).
        // v1.1.18 : un ou plusieurs antislashs suivis de t, n ou r (le JSON
        // double-echappe laisse « \\n »), et RIEN d'autre. La regle precedente
        // remplacait aussi toute suite de lettres t/n sans antislash, pour les
        // echappements dont l'antislash avait saute en amont : elle amputait les
        // mots allemands (« bekannt » devenait « beka », « Kenntnisse » « Ke isse »).
        // Les lettres d'un mot ne sont plus jamais touchees.
        $sans_echappements = preg_replace( '/\\\\+[tnr]/', ' ', $text );
        if ( null !== $sans_echappements ) {
            $text = $sans_echappements;
        }
        // v3.20.2: Clean escaped tab/newline sequences from Elementor JSON
        $text = str_replace( array( "\t", "\n", "\r" ), ' ', $text );
        $text = preg_replace( '/\s+/', ' ', $text );
        return trim( $text );
    }

    /**
     * v3.17.0: Filter test/dummy posts from llms.txt output.
     */
    public static function should_include_in_llmstxt( $post ) {
        $title_lower = mb_strtolower( $post->post_title );
        $slug_lower = mb_strtolower( $post->post_name );
        if ( $slug_lower === 'test' ) return false;

        // v1.0.15 : les marqueurs « test » et « bug » etaient cherches en SOUS-CHAINE
        // (' test ', 'test-', '-test', ' test', 'bug ') dans le titre ET dans le slug.
        // Consequence chez le client : « Test de grossesse », « Test PCR », « Bug tracker »
        // ou le slug « test-de-grossesse » disparaissaient de /llms.txt sans aucun message.
        // On ne retient plus que les titres/slugs qui SONT un marqueur de test.
        $marker_title = '/^[\[\(]?\s*(?:test|bug|wip)\s*[\]\)]?\s*[-–_:#]?\s*\d*\s*$/iu';
        if ( preg_match( $marker_title, trim( $title_lower ) ) ) return false;
        if ( preg_match( '/^(?:test|bug|wip)(?:[-_]?\d+)?$/', $slug_lower ) ) return false;

        // Marqueurs sans ambiguite : ceux-la restent cherches en sous-chaine.
        $exclude = array( 'dummy', 'placeholder', 'lorem ipsum', 'page de test', 'article de test', 'test page' );
        foreach ( $exclude as $kw ) {
            if ( strpos( $title_lower, $kw ) !== false ) return false;
            if ( strpos( $slug_lower, $kw ) !== false ) return false;
        }
        // v3.20.0: Check product categories for test cats
        if ( isset( $post->post_type ) && $post->post_type === 'product' && taxonomy_exists( 'product_cat' ) ) {
            // v1.1.24 : plus de « test » ni de « bug » en sous-chaine dans la categorie :
            // « Tests velos » (avis) ecartait tous ses produits.
            $cat_exclude = array( 'dummy', 'placeholder', 'lorem ipsum' );
            $cats = wp_get_post_terms( $post->ID, 'product_cat', array( 'fields' => 'all' ) );
            if ( ! is_wp_error( $cats ) ) {
                foreach ( $cats as $cat ) {
                    foreach ( $cat_exclude as $kw ) {
                        if ( strpos( mb_strtolower( $cat->slug ), $kw ) !== false ) return false;
                        if ( strpos( mb_strtolower( $cat->name ), $kw ) !== false ) return false;
                    }
                }
            }
        }
        return apply_filters( 'htsfree_llmstxt_include_post', true, $post );
    }

    /**
     * v3.20.0: Check if a WC term should be included in llms.txt.
     */
    public static function should_include_term_in_llmstxt( $term ) {
        $exclude = array( 'test ', 'test-', '-test', ' test', 'bug ', 'dummy' );
        $slug_lower = mb_strtolower( $term->slug );
        $name_lower = mb_strtolower( $term->name );
        if ( $slug_lower === 'test' ) return false;
        foreach ( $exclude as $kw ) {
            if ( strpos( $slug_lower, $kw ) !== false ) return false;
            if ( strpos( $name_lower, $kw ) !== false ) return false;
        }
        return true;
    }

    /**
     * v3.16.0: Generate e-commerce sections for llms.txt (Products, Categories, Brands).
     */
    private function generate_ecommerce_sections( &$lines ) {
        // v1.1.24 : boutique en « Bientot disponible » (WooCommerce, boutique seule) : ni
        // produits ni prix avant l'ouverture. Le cache est vide quand le mode change (voir init()).
        if ( function_exists( 'htsfree_store_coming_soon' ) && htsfree_store_coming_soon( null, true ) ) {
            return;
        }
        // Products section (max 200)
        $products = get_posts( array(
            'post_type' => 'product', 'post_status' => 'publish',
            'posts_per_page' => 200, 'fields' => 'ids', 'no_found_rows' => true,
        ) );
        if ( ! empty( $products ) ) {
            $lines[] = '## Products';
            $lines[] = '';
            $brands_count = array();
            foreach ( $products as $pid ) {
                $p = get_post( $pid );
                if ( ! $p || ! self::should_include_in_llmstxt( $p ) ) continue;
                // v4.0.118 BUG-CRIT-20 — respecter noindex/privé (contrat llms.txt) : exclure produits noindex
                if ( $this->is_excluded( (int) $pid ) ) continue;
                $url = get_permalink( $pid );
                $cats = wp_get_post_terms( $pid, 'product_cat', array( 'fields' => 'names' ) );
                $cat_str = ( ! is_wp_error( $cats ) && ! empty( $cats ) ) ? $cats[0] : '';
                $price = '';
                if ( function_exists( 'wc_get_product' ) ) {
                    $wc = wc_get_product( $pid );
                    // v1.1.18 : prix affiche aux clients et symbole decode (« 59&#36; » sortait tel quel).
                    if ( $wc ) $price = $wc->get_price() ? ( function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $wc ) : $wc->get_price() ) . html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '';
                }
                // Brand detection — taxonomy only (pa_brand). The known-brands
                // title-matching dictionary is not part of this edition: a product
                // with no pa_brand term simply carries no brand, and is left out of
                // the "## Brands" tally rather than being given a fabricated one.
                $brand_terms = wp_get_post_terms( $pid, 'pa_brand', array( 'fields' => 'names' ) );
                $brand = ( ! is_wp_error( $brand_terms ) && ! empty( $brand_terms ) ) ? $brand_terms[0] : '';
                if ( $brand ) {
                    if ( ! isset( $brands_count[ $brand ] ) ) $brands_count[ $brand ] = 0;
                    $brands_count[ $brand ]++;
                }
                // v1.1.24 : produit reserve aux membres : seul un extrait saisi a la main est repris.
                $desc = self::clean_text_for_llmstxt( wp_trim_words( htsfree_html_to_text( strip_shortcodes( $p->post_excerpt ? $p->post_excerpt : ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $p ) ? '' : $p->post_content ) ) ), 25, '...' ) );
                $title_clean = self::clean_text_for_llmstxt( $p->post_title );
                $parts = array_filter( array( $brand, $cat_str, $price, $desc ) );
                $lines[] = '- [' . $title_clean . '](' . $url . ')' . ( ! empty( $parts ) ? ' : ' . implode( ' | ', $parts ) : '' );
            }
            $lines[] = '';

            // Categories section
            $wc_cats = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'number' => 50 ) );
            if ( ! is_wp_error( $wc_cats ) && ! empty( $wc_cats ) ) {
                $lines[] = '## Categories';
                $lines[] = '';
                foreach ( $wc_cats as $cat ) {
                    if ( in_array( $cat->slug, array( 'uncategorized', 'non-classe', 'sans-categorie' ), true ) ) continue;
                    if ( ! self::should_include_term_in_llmstxt( $cat ) ) continue;
                    // v4.0.118 BUG-CRIT-20 — exclure catégories noindex (RankMath/Yoast term meta)
                    if ( $this->is_term_excluded( (int) $cat->term_id ) ) continue;
                    $curl = get_term_link( $cat );
                    if ( is_wp_error( $curl ) ) continue;
                    $desc = $cat->description ? self::clean_text_for_llmstxt( wp_trim_words( htsfree_html_to_text( $cat->description ), 15, '...' ) ) : '';
                    $lines[] = '- [' . self::clean_text_for_llmstxt( $cat->name ) . '](' . $curl . ') : ' . (int) $cat->count . ' produits' . ( $desc ? ' | ' . $desc : '' );
                }
                $lines[] = '';
            }

            // Brands section
            if ( ! empty( $brands_count ) ) {
                arsort( $brands_count );
                $lines[] = '## Brands';
                $lines[] = '';
                foreach ( $brands_count as $bname => $bcount ) {
                    $lines[] = '- ' . $bname . ' : ' . $bcount . ' produit' . ( $bcount > 1 ? 's' : '' );
                }
                $lines[] = '';
            }
        }
    }

    private function generate_auto( &$lines ) {
        $excluded_ids = array();

        // ── 1. Key pages (About, Contact, Services, etc.) ──
        $key_pages = $this->get_key_pages( $excluded_ids );
        if ( ! empty( $key_pages ) ) {
            $lines[] = '## Pages';
            $lines[] = '';
            foreach ( $key_pages as $pid ) {
                $line = $this->format_post_line( $pid );
                if ( $line ) {
                    $lines[]        = $line;
                    $excluded_ids[] = $pid;
                }
            }
            $lines[] = '';
        }

        // ── 3. Recent/important posts ──
        $posts = $this->get_top_posts( $excluded_ids );
        if ( ! empty( $posts ) ) {
            $lines[] = '## Posts';
            $lines[] = '';
            foreach ( $posts as $pid ) {
                $line = $this->format_post_line( $pid );
                if ( $line ) {
                    $lines[]        = $line;
                    $excluded_ids[] = $pid;
                }
            }
            $lines[] = '';
        }
    }

    /* ══════════════════════════════════════════════
     *  CONTENT SELECTORS
     * ══════════════════════════════════════════════ */

    /**
     * Get key pages (structural pages).
     */
    private function get_key_pages( $exclude_ids = array() ) {
        $structural_slugs = array(
            'a-propos', 'about', 'about-us', 'qui-sommes-nous',
            'services', 'prestations', 'offres',
            'contact', 'nous-contacter',
            'tarifs', 'pricing', 'prix',
            'faq', 'aide', 'help',
            'blog', 'articles', 'actualites', 'news',
            'portfolio', 'realisations', 'projets', 'projects',
            'formations', 'resources', 'ressources',
            'equipe', 'team',
        );

        $args = array(
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'post_name__in'  => $structural_slugs,
            'posts_per_page' => self::MAX_PAGES,
            'post__not_in'   => $exclude_ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Small, bounded list of admin-excluded pages for the cached llms.txt build; not a hot front-end query.
            'orderby'        => 'menu_order',
            'order'          => 'ASC',
        );

        // Filter by language if multilingual
        if ( class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
            $args = HTSFree_Language::filter_query_args( $args );
        }

        $pages = get_posts( $args );
        $ids   = array();

        // Also add homepage if it's a static page
        $front_page_id = (int) get_option( 'page_on_front' );
        if ( $front_page_id && ! in_array( $front_page_id, $exclude_ids, true ) && ! $this->is_excluded( $front_page_id ) ) {
            $ids[] = $front_page_id;
        }

        // v1.1.18 : d'abord les pages du menu principal, dans l'ordre du menu. La liste
        // d'adresses ci-dessus ne trouvait que l'accueil et le contact sur un site de
        // services : les pages metier n'entraient jamais dans llms.txt.
        foreach ( $this->main_menu_page_ids() as $pid ) {
            if ( ! in_array( $pid, $exclude_ids, true ) ) {
                $ids[] = $pid;
            }
        }

        foreach ( $pages as $p ) {
            if ( ! $this->is_excluded( $p->ID ) ) {
                $ids[] = $p->ID;
            }
        }

        return array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_PAGES );
    }

    /**
     * v1.1.18 : les pages du menu principal, dans l'ordre du menu. C'est la selection
     * que le proprietaire du site a deja faite de ses pages importantes.
     *
     * 1. Theme classique : le menu de l'emplacement principal (primary, main, header...).
     * 2. Theme par blocs : l'en-tete rendu, liens de ses balises <nav> (bloc Navigation,
     *    compositions synchronisees, blocs du theme).
     * 3. Sinon, le menu classique s'il n'y en a qu'un (en-tete d'un constructeur de pages).
     * Rien trouve : tableau vide, et la selection par adresses s'applique seule.
     *
     * @return int[] Pages publiees, indexables, hors pages utilitaires et legales.
     */
    private function main_menu_page_ids() {
        $entrees = array();
        $menu_id = self::main_menu_location_id();
        if ( ! $menu_id && function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
            $entrees = self::block_header_nav_urls();
        }
        if ( ! $menu_id && ! $entrees ) {
            $menus = wp_get_nav_menus();
            if ( is_array( $menus ) && 1 === count( $menus ) ) {
                $menu_id = (int) $menus[0]->term_id;
            }
        }
        if ( $menu_id ) {
            foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $item ) {
                if ( ! is_object( $item ) ) {
                    continue;
                }
                if ( 'post_type' === $item->type ) {
                    $entrees[] = (int) $item->object_id;
                } elseif ( 'custom' === $item->type ) {
                    $entrees[] = (string) $item->url;
                }
            }
        }

        $ids = array();
        foreach ( $entrees as $entree ) {
            $pid = is_int( $entree ) ? $entree : self::page_id_from_url( $entree );
            if ( $pid <= 0 || in_array( $pid, $ids, true ) || 'page' !== get_post_type( $pid ) ) {
                continue;
            }
            if ( $this->is_excluded( $pid ) || self::is_wc_system_page( $pid ) ) {
                continue;
            }
            // Mentions, confidentialite, CGV : deja dans la section « Legal ».
            if ( function_exists( 'htsfree_is_utility_page' ) && htsfree_is_utility_page( $pid ) ) {
                continue;
            }
            $ids[] = $pid;
        }
        if ( $ids && class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
            $ids = array_values( array_map( 'intval', HTSFree_Language::filter_posts_by_lang( $ids ) ) );
        }
        return $ids;
    }

    /**
     * v1.1.18 : ID du menu de l'emplacement principal d'un theme classique, ou 0.
     *
     * @return int
     */
    private static function main_menu_location_id() {
        $emplacements = get_nav_menu_locations();
        if ( ! is_array( $emplacements ) || ! $emplacements ) {
            return 0;
        }
        foreach ( array( 'primary', 'main', 'main-menu', 'main_menu', 'primary-menu', 'primary_menu', 'menu-1', 'header', 'header-menu', 'header_menu', 'main_navigation', 'top', 'top-menu', 'principal', 'menu-principal' ) as $nom ) {
            if ( ! empty( $emplacements[ $nom ] ) ) {
                return (int) $emplacements[ $nom ];
            }
        }
        foreach ( $emplacements as $nom => $menu_id ) {
            if ( $menu_id && preg_match( '/primary|main|header|princip/i', (string) $nom ) ) {
                return (int) $menu_id;
            }
        }
        return 0;
    }

    /**
     * v1.1.18 : adresses des liens des balises <nav> de l'en-tete d'un theme par blocs,
     * dans l'ordre d'affichage. Le rendu passe par do_blocks(), comme sur une page :
     * un menu tire d'une composition synchronisee ou d'un bloc du theme est lu aussi.
     *
     * @return string[]
     */
    private static function block_header_nav_urls() {
        if ( ! function_exists( 'get_block_templates' ) || ! function_exists( 'do_blocks' ) ) {
            return array();
        }
        $parts = get_block_templates( array( 'area' => 'header' ), 'wp_template_part' );
        if ( ! is_array( $parts ) || ! $parts ) {
            return array();
        }
        $part = reset( $parts );
        foreach ( $parts as $p ) {
            if ( isset( $p->slug ) && 'header' === $p->slug ) {
                $part = $p;
                break;
            }
        }
        $niveau = ob_get_level();
        ob_start();
        try {
            $html = (string) do_blocks( (string) $part->content );
        } catch ( \Throwable $e ) {
            $html = '';
        }
        while ( ob_get_level() > $niveau ) {
            $html .= (string) ob_get_clean();
        }
        if ( ! preg_match_all( '#<nav\b[^>]*>(.*?)</nav>#is', $html, $navs ) ) {
            return array();
        }
        $urls = array();
        foreach ( $navs[1] as $nav ) {
            if ( ! preg_match_all( '#<a\b([^>]*)>#i', $nav, $liens ) ) {
                continue;
            }
            foreach ( $liens[1] as $attributs ) {
                // Selecteur de langue : une autre version de la page, pas une page du menu.
                if ( preg_match( '#\bhreflang\s*=#i', $attributs ) ) {
                    continue;
                }
                if ( preg_match( '#\bhref\s*=\s*(["\'])(.*?)\1#is', $attributs, $m ) ) {
                    $urls[] = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );
                }
            }
        }
        return $urls;
    }

    /**
     * v1.1.18 : ID de la page vers laquelle pointe une adresse du site, ou 0 (ancre,
     * lien externe, telephone, e-mail, contenu qui n'est pas une page).
     *
     * @param string $url Adresse absolue ou relative a la racine.
     * @return int
     */
    private static function page_id_from_url( $url ) {
        $url = trim( (string) $url );
        if ( '' === $url || '#' === $url[0] ) {
            return 0;
        }
        $accueil = wp_parse_url( home_url() );
        if ( empty( $accueil['host'] ) ) {
            return 0;
        }
        if ( '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] ) ) {
            $url = ( isset( $accueil['scheme'] ) ? $accueil['scheme'] : 'https' ) . '://' . $accueil['host'] . ( isset( $accueil['port'] ) ? ':' . $accueil['port'] : '' ) . $url;
        }
        $hote = wp_parse_url( $url, PHP_URL_HOST );
        if ( ! $hote || strtolower( (string) $hote ) !== strtolower( (string) $accueil['host'] ) ) {
            return 0;
        }
        $pid = (int) url_to_postid( $url );
        return ( $pid > 0 && 'page' === get_post_type( $pid ) ) ? $pid : 0;
    }

    /**
     * Get top posts: prioritize recently modified, with GSC clicks, cornerstone.
     */
    private function get_top_posts( $exclude_ids = array() ) {
        global $wpdb;

        // Strategy: recently modified published posts, not noindex
        // Prioritize those with GSC data (clicks > 0)
        $args = array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            // v1.1.18 : plus de fenetre de 12 mois. Un site dont les contenus de fond
            // n'avaient pas bouge depuis un an presentait aux IA une section vide, ou
            // les seules actualites. Plus de candidats, et la recence n'est qu'un bonus.
            'posts_per_page' => self::MAX_POSTS * 6, // Fetch extra to filter
            'post__not_in'   => $exclude_ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Small, bounded list of admin-excluded pages for the cached llms.txt build; not a hot front-end query.
            'orderby'        => 'modified',
            'order'          => 'DESC',
        );

        // Filter by language if multilingual
        if ( class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
            $args = HTSFree_Language::filter_query_args( $args );
        }

        $posts = get_posts( $args );
        $scored = array();

        foreach ( $posts as $p ) {
            if ( $this->is_excluded( $p->ID ) ) continue;

            $score = 0;

            // Recency bonus (modified within last 3 months = +10)
            $mod_time = strtotime( $p->post_modified );
            $months_ago = ( time() - $mod_time ) / ( 30 * DAY_IN_SECONDS );
            // v1.1.18 : la recence departage, elle ne decide plus. Quinze breves recentes
            // passaient devant un guide de fond d'il y a deux ans : llms.txt doit montrer
            // les contenus qui font autorite (voir le bonus de longueur plus bas).
            if ( $months_ago <= 3 )  $score += 6;
            elseif ( $months_ago <= 6 ) $score += 4;
            elseif ( $months_ago <= 12 ) $score += 2;

            // GSC clicks bonus
            $clicks = (int) get_post_meta( $p->ID, '_hts_gsc_clicks', true );
            if ( $clicks >= 100 ) $score += 15;
            elseif ( $clicks >= 20 ) $score += 10;
            elseif ( $clicks > 0 ) $score += 5;

            // Word count bonus (long-form = authority)
            $wc = (int) get_post_meta( $p->ID, '_hts_word_count', true );
            if ( ! $wc ) $wc = htsfree_word_count( wp_strip_all_tags( $p->post_content ) );
            if ( $wc >= 2000 ) $score += 12; // v1.1.18 : la profondeur pese plus que la recence.
            elseif ( $wc >= 1000 ) $score += 8;
            elseif ( $wc >= 500 ) $score += 4;

            $scored[] = array( 'id' => $p->ID, 'score' => $score, 'rang' => count( $scored ) );
        }

        // v1.1.18 : a score egal, le plus recemment modifie d'abord. usort n'est pas
        // stable en PHP 7.4 : sans departage, l'ordre (donc la selection) changeait
        // d'une generation a l'autre.
        usort( $scored, function( $a, $b ) { return ( $b['score'] <=> $a['score'] ) ?: ( $a['rang'] <=> $b['rang'] ); } );

        $result = array();
        foreach ( array_slice( $scored, 0, self::MAX_POSTS ) as $item ) {
            $result[] = $item['id'];
        }

        return $result;
    }

    /* ══════════════════════════════════════════════
     *  HELPERS
     * ══════════════════════════════════════════════ */

    /**
     * Format a post as a Markdown list item.
     * - [Title](URL): Description
     */
    private function format_post_line( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) return null;

        // v1.0.9 (défense en profondeur) — ne jamais émettre un post exclu
        // (noindex HTS/RankMath/Yoast, privé, protégé par mot de passe). Les appelants
        // du mode auto filtrent déjà en amont (get_key_pages/get_top_posts), donc ce
        // garde est neutre pour eux ; il ferme le mode manuel et tout futur appelant.
        if ( $this->is_excluded( $post_id ) ) return null;

        // v3.22.1: Filter test/obsolete pages
        if ( ! self::should_include_in_llmstxt( $post ) ) return null;
        // v1.0.15 : la regle precedente etait '/ancien|sample|brouillon|draft/i',
        // cherchee en SOUS-CHAINE dans le titre. Sur un site francophone elle faisait
        // disparaitre de /llms.txt, sans aucun message, des pages publiees legitimes :
        // « Ancien buffet Louis XV », « Anciennes collections », « Sample pack »,
        // « Draft beer ». On n'exclut plus que les titres qui SONT un marqueur de
        // brouillon : le marqueur seul, ou entre crochets/parentheses en tete de titre.
        $title_raw = trim( $post->post_title );
        if ( preg_match( '/^(?:brouillon|draft|sample|ancienne?\s+(?:page|version|url|adresse))$/iu', $title_raw ) ) return null;
        if ( preg_match( '/^[\[\(]\s*(?:brouillon|draft|sample|obsolete)\s*[\]\)]/iu', $title_raw ) ) return null;

        $title = self::clean_text_for_llmstxt( get_the_title( $post ) );
        $url   = $this->llms_url( $post );
        $desc  = $this->post_description( $post );

        // v3.22.1: Clean markdown special chars + unicode in title/desc
        // v1.1.18 : seuls les crochets gênent un lien Markdown ; les parenthèses restent.
        $title = str_replace( array( '[', ']' ), '', $title );
        // v1.1.24 : un lien au texte vide (accueil sans titre) prend le nom du site.
        if ( '' === trim( $title ) ) {
            $title = str_replace( array( '[', ']' ), '', self::clean_text_for_llmstxt( get_bloginfo( 'name' ) ) );
        }
        $desc  = self::clean_text_for_llmstxt( $desc );
        $desc  = str_replace( array( '[', ']' ), '', $desc );
        $desc  = trim( $desc );

        if ( $desc ) {
            if ( $this->dernier_est_repli ) { // v1.1.24 : voir sans_replis_en_double()
                $this->replis_vus[ $desc ] = ( isset( $this->replis_vus[ $desc ] ) ? $this->replis_vus[ $desc ] : 0 ) + 1;
            }
            return '- [' . $title . '](' . $url . '): ' . $desc;
        }
        return '- [' . $title . '](' . $url . ')';
    }

    /**
     * v1.1.14 — l'adresse a donner aux IA : la version Markdown (/page.md) que le
     * plugin sert deja (HTSFree_MD_Pages), comme le recommande la specification
     * llms.txt. Aucun lien du fichier n'y menait.
     *
     * Repli sur la page HTML quand le .md n'existe pas : module Markdown coupe,
     * permaliens simples (?p=123), adresse avec parametre (?lang=), contenu que le
     * module refuse de servir (noindex, mot de passe, type non public), et l'accueil,
     * dont le chemin est vide : « exemple.com » + « .md » serait un AUTRE domaine.
     * Chaque .md renvoie vers sa page par un en-tete Link rel="canonical".
     *
     * @param  WP_Post $post Post.
     * @return string
     */
    private function llms_url( $post ) {
        $url = (string) get_permalink( $post );
        if ( '' === $url || '' === (string) get_option( 'permalink_structure' ) || false !== strpos( $url, '?' ) ) {
            return $url;
        }
        if ( ! class_exists( 'HTSFree_MD_Pages' ) || ! HTSFree_MD_Pages::is_enabled() || ! HTSFree_MD_Pages::is_post_md_eligible( $post ) ) {
            return $url;
        }
        if ( ! is_post_type_viewable( $post->post_type ) ) {
            return $url;
        }
        if ( '' === trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) ) {
            return $url;
        }
        // v1.1.18 : la page des articles n'a pas de contenu propre, sa version .md est vide.
        if ( (int) $post->ID === (int) get_option( 'page_for_posts' ) ) {
            return $url;
        }
        return untrailingslashit( $url ) . '.md';
    }

    /**
     * v1.1.14 — description d'une ligne : meta description (HTS, Rank Math, Yoast,
     * SEOPress), puis extrait saisi, puis debut du contenu.
     *
     * Le debut du contenu etait extrait par wp_strip_all_tags(), qui colle les textes
     * de deux blocs voisins : sur un constructeur de pages, un site servait
     * « MontresAustin Butler… » et « Nous contacterAdresse… ». On insere un espace
     * avant chaque balise. Et l'accueil (ou la page des articles) n'a plus ce repli :
     * son contenu est une liste d'extraits d'articles, pas une description. Il prend
     * le slogan du site, ou rien.
     *
     * @param  WP_Post $post Post.
     * @return string
     */
    private function post_description( $post ) {
        $this->dernier_est_repli = false;
        // v1.1.24 : variables des modeles (%%title%%, %sitename%...) resolues comme dans la
        // balise de la page ; jamais de « %% » servi.
        $desc = self::sans_variables( get_post_meta( $post->ID, '_hts_meta_description', true ), $post->ID );
        if ( ! $desc ) {
            foreach ( array( 'rank_math_description', '_yoast_wpseo_metadesc', '_seopress_titles_desc' ) as $key ) {
                $desc = self::sans_variables( get_post_meta( $post->ID, $key, true ), $post->ID );
                if ( $desc ) {
                    break;
                }
            }
        }
        if ( ! $desc ) {
            $desc = $post->post_excerpt;
        }
        if ( ! $desc ) {
            $listing = in_array( (int) $post->ID, array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ), true );
            if ( $listing ) {
                $desc = get_bloginfo( 'description' );
            } else {
                // v1.1.18 : le debut du contenu TEL QU'UN VISITEUR LE VOIT (rendu Markdown, filtre
                // the_content). Lu brut en base, il publiait le debut d'un contenu reserve aux
                // abonnes d'un plugin d'adhesion. Rendu vide = pas de description, jamais le brut.
                $texte = ( class_exists( 'HTSFree_MD_Pages' ) && method_exists( 'HTSFree_MD_Pages', 'body_markdown' ) )
                    ? (string) HTSFree_MD_Pages::body_markdown( $post )
                    : '';
                $texte = (string) preg_replace( '/^(#{1,6}|[-*]|\d+\.)[ \t]+/m', '', $texte );
                $texte = (string) preg_replace( '/\[([^\]]*)\]\([^)]*\)/', '$1', $texte );
                $texte = str_replace( '**', '', $texte );
                $texte = trim( (string) preg_replace( '/\s+/u', ' ', $texte ) );
                $desc  = wp_trim_words( $texte, 25, '…' );
                // v1.1.24 : un debut de contenu abime ou trop court ne decrit pas la page.
                if ( self::repli_inutilisable( $texte ) ) {
                    $desc = '';
                } else {
                    $this->dernier_est_repli = true;
                }
            }
        }
        return (string) $desc;
    }

    /**
     * v1.1.24 : vrai quand un debut de contenu ne peut pas servir de description :
     * restes d'echappement (« u00e9 », « ttntt ») ou moins de 8 mots utiles.
     *
     * @param  string $texte Debut du contenu.
     * @return bool
     */
    public static function repli_inutilisable( $texte ) {
        $texte = (string) $texte;
        if ( preg_match( '/u00(?:a0|ab|bb|[c-f][0-9a-f])/', $texte ) || preg_match( '/(?:t{2,}n){2,}|t{2,}nt{2,}/', $texte ) ) {
            return true;
        }
        $mots = preg_split( '/[^\p{L}\p{N}]+/u', self::clean_text_for_llmstxt( $texte ), -1, PREG_SPLIT_NO_EMPTY );
        return count( (array) $mots ) < 8;
    }

    /**
     * v1.1.24 : retire des lignes « - [Titre](url): description » la description de
     * repli servie sur 3 pages ou plus pendant cette generation. Les descriptions
     * saisies (meta description, extrait) ne sont jamais retirees.
     *
     * @param  array $lines Lignes du fichier.
     * @return array
     */
    private function sans_replis_en_double( $lines ) {
        $doubles = array();
        foreach ( $this->replis_vus as $d => $n ) {
            if ( $n >= 3 ) {
                $doubles[ (string) $d ] = true;
            }
        }
        if ( empty( $doubles ) ) {
            return $lines;
        }
        foreach ( $lines as $i => $l ) {
            if ( ! is_string( $l ) || 0 !== strpos( $l, '- [' ) ) {
                continue;
            }
            $pos = strrpos( $l, '): ' );
            if ( false === $pos ) {
                continue;
            }
            if ( isset( $doubles[ substr( $l, $pos + 3 ) ] ) ) {
                $lines[ $i ] = substr( $l, 0, $pos + 1 );
            }
        }
        return $lines;
    }

    /**
     * v1.1.24 : resout les variables d'un modele de description (Yoast %%x%%, Rank Math
     * et Hack The SEO %x%), puis retire tout « %%...%% » restant. Sans variable : le
     * texte tel quel.
     *
     * @param  mixed $texte   Modele saisi.
     * @param  int   $post_id Contenu.
     * @return string
     */
    public static function sans_variables( $texte, $post_id = 0 ) {
        $texte = is_scalar( $texte ) ? trim( (string) $texte ) : '';
        if ( '' === $texte || false === strpos( $texte, '%' ) ) {
            return $texte;
        }
        if ( class_exists( 'HTSFree_Meta_Tags' ) && method_exists( 'HTSFree_Meta_Tags', 'resolve_variables' ) ) {
            static $mt = null;
            if ( null === $mt ) {
                $mt = new HTSFree_Meta_Tags();
            }
            $texte = (string) $mt->resolve_variables( $texte, (int) $post_id );
        }
        if ( false === strpos( $texte, '%%' ) ) {
            return trim( $texte );
        }
        $texte = (string) preg_replace( '/%%[^%\s]*%%/u', '', $texte );
        $texte = str_replace( '%%', '', $texte );
        $texte = trim( (string) preg_replace( '/\s{2,}/u', ' ', $texte ) );
        $net   = preg_replace( '/^[\s\-–—|:·•]+|[\s\-–—|:·•]+$/u', '', $texte );
        return null === $net ? $texte : $net;
    }

    /**
     * v1.1.14 — bloc « ## About » : l'identite de l'entreprise, tiree des MEMES
     * reglages que le balisage Organization (schema). Les IA y trouvent de quoi
     * distinguer l'entreprise d'une homonyme : date de creation, adresse, contact,
     * profils sociaux. Aucune ligne n'est inventee : un champ vide n'est pas emis,
     * et sans aucun champ rempli le bloc n'existe pas.
     *
     * @return string[]
     */
    private function identity_lines() {
        $adv   = get_option( 'htsfree_schema_organization_advanced', array() );
        $local = get_option( 'htsfree_schema_local_business', array() );
        $adv   = is_array( $adv ) ? $adv : array();
        $local = is_array( $local ) ? $local : array();
        $clean = function ( $v ) {
            return trim( str_replace( array( '[', ']' ), '', self::clean_text_for_llmstxt( (string) $v ) ) );
        };

        $facts = array();
        if ( ! empty( $adv['slogan'] ) ) {
            $facts[] = '- Tagline: ' . $clean( $adv['slogan'] );
        }
        if ( ! empty( $adv['founding_date'] ) ) {
            $facts[] = '- Founded: ' . $clean( $adv['founding_date'] );
        }
        // v1.1.15 : identite legale, depuis la MEME source que le balisage Organization.
        $ident = ( class_exists( 'HTSFree_Schema_Markup' ) && method_exists( 'HTSFree_Schema_Markup', 'organization_identity' ) )
            ? HTSFree_Schema_Markup::organization_identity( $adv ) : array();
        if ( ! empty( $ident['legalName'] ) ) {
            $facts[] = '- Legal name: ' . $clean( $ident['legalName'] );
        }
        if ( ! empty( $ident['alternateName'] ) ) {
            $facts[] = '- Also known as: ' . implode( ', ', array_map( $clean, (array) $ident['alternateName'] ) );
        }
        if ( ! empty( $ident['identifier'] ) ) {
            $ids = isset( $ident['identifier']['value'] ) ? array( $ident['identifier'] ) : (array) $ident['identifier'];
            $facts[] = '- Company ID: ' . implode( ', ', array_map( function ( $i ) use ( $clean ) { return $clean( $i['propertyID'] . ' ' . $i['value'] ); }, $ids ) );
        }
        if ( ! empty( $ident['vatID'] ) ) {
            $facts[] = '- VAT number: ' . $clean( $ident['vatID'] );
        }
        if ( ! empty( $ident['founder'] ) ) {
            $fnd = isset( $ident['founder']['name'] ) ? array( $ident['founder'] ) : (array) $ident['founder'];
            $facts[] = '- Founders: ' . implode( ', ', array_map( function ( $f ) use ( $clean ) { return $clean( $f['name'] ); }, $fnd ) );
        }
        if ( ! empty( $adv['knows_about'] ) && is_array( $adv['knows_about'] ) ) {
            // v1.1.15 : « Nom | https://... » (lien Wikipedia du schema) → le nom seul.
            $noms  = array_map( function ( $k ) { $p = explode( '|', (string) $k, 2 ); return $p[0]; }, $adv['knows_about'] );
            $known = array_values( array_filter( array_map( $clean, $noms ) ) );
            if ( $known ) {
                $facts[] = '- Expertise: ' . implode( ', ', $known );
            }
        }
        if ( ! empty( $local['address'] ) && ! empty( $local['city'] ) ) {
            $ville = trim( ( ! empty( $local['postal_code'] ) ? $local['postal_code'] . ' ' : '' ) . $local['city'] );
            $parts = array( $local['address'], $ville );
            if ( ! empty( $local['country'] ) ) {
                $parts[] = $local['country'];
            }
            $facts[] = '- Address: ' . implode( ', ', array_map( $clean, $parts ) );
        }
        if ( ! empty( $local['phone'] ) ) {
            $facts[] = '- Phone: ' . $clean( $local['phone'] );
        }
        if ( ! empty( $local['email'] ) && is_email( $local['email'] ) ) {
            $facts[] = '- Email: ' . $local['email'];
        }

        $social = ( class_exists( 'HTSFree_Schema_Markup' ) && method_exists( 'HTSFree_Schema_Markup', 'get_social_urls' ) )
            ? (array) HTSFree_Schema_Markup::get_social_urls() : array();
        // v1.1.15 : fiche officielle (SIREN) et Wikidata a la suite des profils sociaux.
        $social = array_values( array_unique( array_merge( $social, isset( $ident['sameAs'] ) ? (array) $ident['sameAs'] : array() ) ) );
        $liens  = array();
        foreach ( $social as $s_url ) {
            $s_url = esc_url_raw( (string) $s_url );
            if ( '' !== $s_url ) {
                $liens[] = '[' . self::social_label( $s_url ) . '](' . $s_url . ')';
            }
        }
        if ( $liens ) {
            $facts[] = '- Profiles: ' . implode( ' · ', $liens );
        }

        if ( ! $facts ) {
            return array();
        }
        return array_merge( array( '## About', '' ), $facts, array( '' ) );
    }

    /**
     * Nom lisible d'un profil social a partir de son domaine (repli : le domaine).
     *
     * @param  string $url Adresse du profil.
     * @return string
     */
    private static function social_label( $url ) {
        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        $host = preg_replace( '/^(www\.|m\.|fr\.)/', '', $host );
        $noms = array(
            'linkedin.com'   => 'LinkedIn',
            'x.com'          => 'X',
            'twitter.com'    => 'X',
            'facebook.com'   => 'Facebook',
            'instagram.com'  => 'Instagram',
            'youtube.com'    => 'YouTube',
            'pinterest.com'  => 'Pinterest',
            'tiktok.com'     => 'TikTok',
            'github.com'     => 'GitHub',
            'threads.net'    => 'Threads',
            'bsky.app'       => 'Bluesky',
            'wikipedia.org'  => 'Wikipedia',
            'crunchbase.com' => 'Crunchbase',
            'g2.com'         => 'G2',
            'trustpilot.com' => 'Trustpilot',
            'medium.com'     => 'Medium',
            'wikidata.org'   => 'Wikidata',
            'annuaire-entreprises.data.gouv.fr' => 'Official company record',
        );
        foreach ( $noms as $domaine => $nom ) {
            if ( $host === $domaine || substr( $host, -strlen( '.' . $domaine ) ) === '.' . $domaine ) {
                return $nom;
            }
        }
        return $host;
    }

    /**
     * v1.1.14 — section « ## Legal » : politique de confidentialite declaree dans
     * WordPress, puis mentions legales et conditions trouvees par leur slug. Une page
     * en noindex n'y figure pas (meme regle que tout le fichier).
     *
     * @return string[]
     */
    private function legal_lines() {
        $ids     = array();
        $privacy = (int) get_option( 'wp_page_for_privacy_policy' );
        if ( $privacy ) {
            $ids[] = $privacy;
        }
        $slugs = array(
            'mentions-legales', 'legal-notice', 'legal', 'cgv', 'cgu', 'conditions-generales-de-vente',
            'conditions-generales-dutilisation', 'conditions-generales', 'terms-and-conditions',
            'terms-of-service', 'terms', 'politique-de-confidentialite', 'privacy-policy',
            'cookie-policy', 'politique-cookies', 'politique-de-cookies',
        );
        $found = get_posts( array(
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'post_name__in'  => $slugs,
            'posts_per_page' => 6,
            'fields'         => 'ids',
            'orderby'        => 'menu_order',
            'order'          => 'ASC',
        ) );
        $out = array();
        foreach ( array_unique( array_merge( $ids, array_map( 'intval', (array) $found ) ) ) as $pid ) {
            if ( $this->is_excluded( $pid ) ) {
                continue;
            }
            $post  = get_post( $pid );
            $title = str_replace( array( '[', ']', '(', ')' ), '', self::clean_text_for_llmstxt( get_the_title( $post ) ) );
            if ( '' === $title ) {
                continue;
            }
            $out[] = '- [' . $title . '](' . $this->llms_url( $post ) . ')';
        }
        if ( ! $out ) {
            return array();
        }
        return array_merge( array( '## Legal', '' ), $out, array( '' ) );
    }

    /**
     * v1.1.14 — le sitemap reellement servi (HTS, Rank Math, Yoast, coeur WordPress).
     *
     * @return string
     */
    private function sitemap_url() {
        // v1.1.18 : vide = aucun sitemap servi (site masque aux moteurs) ; plus de repli
        // sur /sitemap.xml, qui repondrait 404.
        if ( ! get_option( 'blog_public', '1' ) ) {
            return '';
        }
        if ( class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'detect_sitemap_url' ) ) {
            $url = (string) HTSFree_Robots::detect_sitemap_url();
            if ( '' !== $url ) {
                return $url;
            }
        }
        return home_url( '/sitemap.xml' );
    }

    /**
     * Check if a post should be excluded (noindex, private, etc.)
     */
    private function is_excluded( $post_id ) {
        // v4.0.142 (SEO NEW-P2) : exclure les posts non publiés ou protégés par mot de passe.
        $p = get_post( $post_id );
        if ( ! $p || $p->post_status !== 'publish' || ! empty( $p->post_password ) ) {
            return true;
        }
        // Check HTS noindex
        if ( class_exists( 'HTSFree_Robots' ) && HTSFree_Robots::is_noindex( $post_id ) ) {
            return true;
        }

        // v1.1.24 : noindex d'une extension SEO ENCORE ACTIVE seulement (meme regle que le
        // sitemap). Les valeurs restees en base d'une extension desactivee ne sont plus
        // servies sur la page : elles n'ecartent plus la page de llms.txt.
        if ( class_exists( 'HTSFree_Sitemap' ) && method_exists( 'HTSFree_Sitemap', 'concurrent_noindex' ) ) {
            return HTSFree_Sitemap::concurrent_noindex( $post_id );
        }

        return false;
    }

    /**
     * v4.0.118 BUG-CRIT-20 — Catégorie/terme exclu (noindex) ? (RankMath term meta + Yoast taxonomy meta)
     */
    private function is_term_excluded( $term_id ) {
        $rm = get_term_meta( $term_id, 'rank_math_robots', true );
        if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) return true;
        $yt = get_option( 'wpseo_taxonomy_meta' );
        if ( is_array( $yt ) ) {
            foreach ( $yt as $terms ) {
                if ( isset( $terms[ $term_id ]['wpseo_noindex'] ) && 'noindex' === $terms[ $term_id ]['wpseo_noindex'] ) return true;
            }
        }
        return false;
    }

    /**
     * Find a published page by a list of possible slugs.
     */
    private function find_page_by_slugs( $slugs ) {
        $pages = get_posts( array(
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'post_name__in'  => $slugs,
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ) );
        return ! empty( $pages ) ? $pages[0] : null;
    }

    /**
     * v1.1.18 : mode de selection reellement applique.
     *
     * Aucun ecran du plugin n'ecrit la liste manuelle (OPTION_MANUAL) : le reglage
     * « Manuel » ne proposait pas de choisir les pages, et llms.txt comme
     * llms-full.txt ne listaient alors plus AUCUN contenu. Tant que la liste est
     * vide, on se comporte comme le mode automatique. Le reglage enregistre n'est
     * pas modifie (get_stats() le rend tel quel).
     *
     * @return string 'auto' | 'manual'
     */
    private static function effective_mode() {
        $mode = (string) get_option( self::OPTION_MODE, 'auto' );
        if ( 'manual' === $mode ) {
            $ids = array_filter( array_map( 'absint', (array) get_option( self::OPTION_MANUAL, array() ) ) );
            if ( empty( $ids ) ) {
                return 'auto';
            }
        }
        return $mode;
    }

    /**
     * Is llms.txt enabled?
     */
    public function is_enabled() {
        return get_option( self::OPTION_ENABLED, '1' ) === '1';
    }

    /**
     * Invalidate cache when content changes.
     */
    public function invalidate_cache() {
        delete_transient( self::CACHE_KEY );
        delete_transient( self::CACHE_KEY_FULL );
        if ( '' !== (string) get_option( self::COPIE_PRETE, '' ) ) {
            self::planifier_refabrication(); // v1.1.24 : la copie prete reste servie jusque-la
        }
    }

    /* ══════════════════════════════════════════════
     *  AJAX
     * ══════════════════════════════════════════════ */

    public function ajax_preview() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        // Force fresh generation (bypass cache)
        delete_transient( self::CACHE_KEY );
        $content = $this->generate();

        $url_count = substr_count( $content, '](http' );

        wp_send_json_success( array(
            'content'   => $content,
            'url_count' => $url_count,
            'url'       => home_url( '/llms.txt' ),
        ) );
    }

    public function ajax_refresh() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        // Clear cache + regenerate
        delete_transient( self::CACHE_KEY );
        self::jeter_copie(); // v1.1.24 : le bouton refabrique tout de suite, sans la copie
        $content = $this->get_content(); // Will regenerate + cache

        if ( function_exists( 'htsfree_add_log' ) ) {
        htsfree_add_log( __( 'llms.txt regenerated manually', 'hack-the-seo' ), 'success', 'llmstxt' );
        }

        wp_send_json_success( array(
            'content'   => $content,
            'url_count' => substr_count( $content, '](http' ),
        ) );
    }

    /* ══════════════════════════════════════════════
     *  PUBLIC API
     * ══════════════════════════════════════════════ */

    /**
     * Get stats for Cockpit display.
     */
    public function get_stats() {
        $enabled = $this->is_enabled();
        $content = $enabled ? $this->get_content() : '';
        $url_count = $content ? substr_count( $content, '](http' ) : 0;
        $cached = get_transient( self::CACHE_KEY );

        return array(
            'enabled'   => $enabled,
            'url_count' => $url_count,
            'cached'    => ( false !== $cached ),
            'mode'      => get_option( self::OPTION_MODE, 'auto' ),
            'url'       => home_url( '/llms.txt' ),
            'url_full'  => home_url( '/llms-full.txt' ),
        );
    }
}

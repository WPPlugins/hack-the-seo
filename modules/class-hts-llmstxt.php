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
    const MAX_POSTS      = 15;
    const MAX_PAGES      = 10;
    const MAX_POSTS_FULL = 50;
    const MAX_PAGES_FULL = 30;
    const MAX_CONTENT_WORDS = 300;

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
        add_action( 'save_post',     array( $this, 'invalidate_cache' ), 20 );
        add_action( 'delete_post',   array( $this, 'invalidate_cache' ), 20 );
        add_action( 'transition_post_status', array( $this, 'invalidate_cache' ), 20 );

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

        $is_full = ( $path === $expected_full );

        // Serve the file
        $content = $is_full ? $this->get_full_content() : $this->get_content();

        // v3.22.1: UTF-8 plain text — NO esc_html (plain text, not HTML context)
        status_header( 200 );
        header( 'Content-Type: text/plain; charset=utf-8' );
        header( 'X-Robots-Tag: noindex' );
        header( 'Cache-Control: public, max-age=86400' );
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

        // Generate fresh
        $content = $this->generate();

        // Cache
        set_transient( self::CACHE_KEY, $content, self::CACHE_TTL );

        return $content;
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

        $mode = get_option( self::OPTION_MODE, 'auto' );
        $excluded_ids = array();

        if ( $mode === 'manual' ) {
            $manual_ids = get_option( self::OPTION_MANUAL, array() );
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
        $lines[] = '- [XML Sitemap](' . home_url( '/sitemap.xml' ) . '): Complete sitemap';
        $lines[] = '- [llms.txt](' . home_url( '/llms.txt' ) . '): Compact version of this file';
        $feed_url = get_feed_link( 'rss2' );
        if ( $feed_url ) {
            $lines[] = '- [RSS Feed](' . $feed_url . '): Latest content';
        }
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

        $title = get_the_title( $post );
        $url   = get_permalink( $post );

        // Clean title for Markdown
        $title = str_replace( array( '[', ']', '(', ')' ), '', $title );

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
            $lines[] = '> ' . str_replace( array( "\r", "\n" ), ' ', $meta_desc );
            $lines[] = '';
        }

        // Content summary (first N words, stripped of HTML)
        $content = $post->post_content;

        // Handle page builders
        if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
            $extracted = HTSFree_Content_Extractor::get_content( $post_id );
            if ( ! empty( $extracted ) ) {
                $content = $extracted;
            }
        }

        $clean = wp_strip_all_tags( $content );
        $clean = preg_replace( '/\s+/', ' ', $clean );
        $clean = trim( $clean );

        if ( $clean ) {
            $summary = wp_trim_words( $clean, self::MAX_CONTENT_WORDS, '...' );
            $lines[] = $summary;
            $lines[] = '';
        }

        // Extract H2 headings for structure
        $headings = array();
        if ( preg_match_all( '/<h2[^>]*>(.*?)<\/h2>/is', $content, $h2_matches ) ) {
            foreach ( $h2_matches[1] as $h2 ) {
                $h2_clean = trim( wp_strip_all_tags( $h2 ) );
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

        $pages = get_posts( $args );
        $ids   = array();

        $front_page_id = (int) get_option( 'page_on_front' );
        if ( $front_page_id && ! in_array( $front_page_id, $exclude_ids, true ) && ! $this->is_excluded( $front_page_id ) ) {
            $ids[] = $front_page_id;
        }

        foreach ( $pages as $p ) {
            if ( ! $this->is_excluded( $p->ID ) ) {
                $ids[] = $p->ID;
            }
        }

        return array_slice( array_unique( $ids ), 0, self::MAX_PAGES_FULL );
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
            if ( $months_ago <= 3 )  $score += 10;
            elseif ( $months_ago <= 6 ) $score += 5;

            $clicks = (int) get_post_meta( $p->ID, '_hts_gsc_clicks', true );
            if ( $clicks >= 100 ) $score += 15;
            elseif ( $clicks >= 20 ) $score += 10;
            elseif ( $clicks > 0 ) $score += 5;

            $wc = (int) get_post_meta( $p->ID, '_hts_word_count', true );
            if ( ! $wc && function_exists( 'htsfree_word_count' ) ) {
                $wc = htsfree_word_count( wp_strip_all_tags( $p->post_content ) );
            }
            if ( $wc >= 2000 ) $score += 8;
            elseif ( $wc >= 1000 ) $score += 4;

            $scored[] = array( 'id' => $p->ID, 'score' => $score );
        }

        usort( $scored, function( $a, $b ) { return $b['score'] <=> $a['score']; } );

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

        $mode = get_option( self::OPTION_MODE, 'auto' );

        if ( $mode === 'manual' ) {
            $manual_ids = get_option( self::OPTION_MANUAL, array() );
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

        // ── Machine-readable references ──
        $lines[] = '## Resources';
        $lines[] = '';
        $lines[] = '- [XML Sitemap](' . home_url( '/sitemap.xml' ) . '): Complete sitemap for crawling';
        $feed_url = get_feed_link( 'rss2' );
        if ( $feed_url ) {
            $lines[] = '- [RSS Feed](' . $feed_url . '): Latest published content';
        }
        $lines[] = '';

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
        $output = implode( "\n", $lines );
        return html_entity_decode( $output, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    /**
     * Auto-generate content sections.
     */
    /**
     * v3.17.0: Clean text for llms.txt — decode HTML entities + unicode escapes + normalize whitespace.
     */
    public static function clean_text_for_llmstxt( $text ) {
        $text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        // v3.20.2: Handle \uXXXX (JSON escaped)
        $text = preg_replace_callback( '/\\\\u([0-9a-fA-F]{4})/', function( $m ) {
            return mb_chr( hexdec( $m[1] ), 'UTF-8' );
        }, $text );
        // v3.20.2: Handle raw uXXXX without backslash in word context
        // Matches: "coordonnu00e9es", ":u00a0contact", "ru00e9pondons"
        // Safe: only decodes if the hex resolves to Latin Extended range (0x00A0-0x024F)
        $text = preg_replace_callback( '/u00([0-9a-fA-F]{2})/', function( $m ) {
            $code = hexdec( '00' . $m[1] );
            if ( $code >= 0x00A0 && $code <= 0x024F ) {
                return mb_chr( $code, 'UTF-8' );
            }
            return $m[0];
        }, $text );
        // Sequences d'echappement LITTERALES (le JSON d'Elementor traverse
        // parfois wp_strip_all_tags avec ses « \t » et « \n » en clair).
        $text = str_replace( array( '\\t', '\\n', '\\r' ), ' ', $text );
        /* Meme accident que les « u00e9 » traites plus haut : quand le backslash
         * a deja saute en amont, il ne reste que les LETTRES de l'echappement,
         * collees au mot — « Nos coordonneesttnttEmail : … ». On ne remplace que
         * les suites d'au moins trois t/n contenant les DEUX lettres : aucun mot
         * francais ni anglais ne contient « ttn », « tnt » ni « ntt ». */
        $text = preg_replace( '/(?=[tn]{3,})(?=[tn]*t)(?=[tn]*n)[tn]{3,}/u', ' ', $text );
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
            // Liste d'origine conservee telle quelle pour les categories produit
            // (comportement inchange sur ce chemin).
            $cat_exclude = array( 'test ', 'test-', '-test', ' test', 'bug ', 'dummy', 'placeholder', 'lorem ipsum' );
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
                    if ( $wc ) $price = $wc->get_price() ? $wc->get_price() . get_woocommerce_currency_symbol() : '';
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
                $desc = self::clean_text_for_llmstxt( wp_trim_words( wp_strip_all_tags( $p->post_excerpt ? $p->post_excerpt : $p->post_content ), 25, '...' ) );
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
                    $desc = $cat->description ? self::clean_text_for_llmstxt( wp_trim_words( wp_strip_all_tags( $cat->description ), 15, '...' ) ) : '';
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

        foreach ( $pages as $p ) {
            if ( ! $this->is_excluded( $p->ID ) ) {
                $ids[] = $p->ID;
            }
        }

        return array_slice( array_unique( $ids ), 0, self::MAX_PAGES );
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
            'posts_per_page' => self::MAX_POSTS * 2, // Fetch extra to filter
            'post__not_in'   => $exclude_ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Small, bounded list of admin-excluded pages for the cached llms.txt build; not a hot front-end query.
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'date_query'     => array(
                array(
                    'column' => 'post_modified',
                    'after'  => '12 months ago',
                ),
            ),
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
            if ( $months_ago <= 3 )  $score += 10;
            elseif ( $months_ago <= 6 ) $score += 5;

            // GSC clicks bonus
            $clicks = (int) get_post_meta( $p->ID, '_hts_gsc_clicks', true );
            if ( $clicks >= 100 ) $score += 15;
            elseif ( $clicks >= 20 ) $score += 10;
            elseif ( $clicks > 0 ) $score += 5;

            // Word count bonus (long-form = authority)
            $wc = (int) get_post_meta( $p->ID, '_hts_word_count', true );
            if ( ! $wc ) $wc = htsfree_word_count( wp_strip_all_tags( $p->post_content ) );
            if ( $wc >= 2000 ) $score += 8;
            elseif ( $wc >= 1000 ) $score += 4;

            $scored[] = array( 'id' => $p->ID, 'score' => $score );
        }

        // Sort by score descending
        usort( $scored, function( $a, $b ) { return $b['score'] <=> $a['score']; } );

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
        $url   = get_permalink( $post );

        // Description: HTS meta desc → excerpt → trimmed content
        $desc = get_post_meta( $post_id, '_hts_meta_description', true );
        if ( ! $desc ) {
            // Try competitor meta descriptions
            foreach ( array( 'rank_math_description', '_yoast_wpseo_metadesc', '_seopress_titles_desc' ) as $key ) {
                $desc = get_post_meta( $post_id, $key, true );
                if ( $desc ) break;
            }
        }
        if ( ! $desc ) $desc = $post->post_excerpt;
        if ( ! $desc ) $desc = wp_trim_words( wp_strip_all_tags( $post->post_content ), 25, '…' );

        // v3.22.1: Clean markdown special chars + unicode in title/desc
        $title = str_replace( array( '[', ']', '(', ')' ), '', $title );
        $desc  = self::clean_text_for_llmstxt( $desc );
        $desc  = str_replace( array( '[', ']', '(', ')' ), '', $desc );
        $desc  = trim( $desc );

        if ( $desc ) {
            return '- [' . $title . '](' . $url . '): ' . $desc;
        }
        return '- [' . $title . '](' . $url . ')';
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

        // Check competitor noindex (Rank Math)
        $rm_robots = get_post_meta( $post_id, 'rank_math_robots', true );
        if ( is_array( $rm_robots ) && in_array( 'noindex', $rm_robots, true ) ) {
            return true;
        }

        // Check Yoast noindex
        $yoast_noindex = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
        if ( $yoast_noindex === '1' ) {
            return true;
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

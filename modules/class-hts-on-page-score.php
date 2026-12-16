<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS On-Page Score — Content Quality Scoring Engine (Light)
 *
 * Scoring qualité de contenu sur 7 critères (0-100) + suggestions locales.
 * 100 % local : aucun appel réseau, aucune écriture dans le contenu.
 *
 * Criteria: H1(20), Images(25), Headings(15), Length(10), Density(10), Links(10), Readability(10)
 *
 * @since 1.0.0
 */

class HTSFree_On_Page_Score {

    const VERSION      = '1.0.0';
    const SCORE_META   = '_hts_onpage_score';
    const DETAIL_META  = '_hts_onpage_detail';

    /**
     * Seuil "contenu court" en mots.
     *
     * @return int
     */
    public static function get_thin_content_words() {
        return 300;
    }

    /**
     * Vérifier les ALT des images.
     *
     * @return bool
     */
    public static function get_check_alt_enabled() {
        return true;
    }

    public function init() {
        add_action( 'save_post', array( $this, 'on_save_post' ), 35, 2 );
        add_action( 'wp_ajax_htsfree_onpage_score_get',   array( $this, 'ajax_get_score' ) );
        add_action( 'wp_ajax_htsfree_onpage_generate',     array( $this, 'ajax_generate' ) );
    }

    public function on_save_post( $post_id, $post ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( wp_is_post_revision( $post_id ) ) return;
        if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) return;
        if ( ! in_array( $post->post_status, array( 'publish', 'draft', 'future' ), true ) ) return;
        $this->score_post( $post_id );
    }

    /* ═══ PUBLIC API ═══ */

    public function compute( $post_id, $use_cache = false ) {
        if ( $use_cache ) {
            $cached = get_post_meta( $post_id, self::DETAIL_META, true );
            if ( is_array( $cached ) && ! empty( $cached['score'] ) ) return $cached;
        }
        return $this->score_post( $post_id );
    }

    /* ═══ 1. SCORING ENGINE (0-100) ═══ */

    public function score_post( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'draft', 'future' ), true ) ) {
            return array( 'score' => 0, 'grade' => 'D', 'criteria' => array(), 'issues' => array() );
        }

        $content = '';
        $builder = 'standard';
        if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
            $content = HTSFree_Content_Extractor::get_content( $post_id );
            $builder = HTSFree_Content_Extractor::get_detected_builder();
        }
        if ( ! $content ) $content = $post->post_content;
        $keyword = $this->get_focus_keyword( $post_id );

        $criteria = array();
        $issues   = array();

        $h1r = $this->score_h1( $content, $post->post_title, $keyword, $post_id );
        $criteria[] = $h1r['criterion'];
        if ( ! empty( $h1r['issues'] ) ) $issues = array_merge( $issues, $h1r['issues'] );

        $imgr = $this->score_images( $content, $keyword, $post_id );
        $criteria[] = $imgr['criterion'];
        if ( ! empty( $imgr['issues'] ) ) $issues = array_merge( $issues, $imgr['issues'] );

        $hr = $this->score_heading_structure( $content );
        $criteria[] = $hr['criterion'];
        if ( ! empty( $hr['issues'] ) ) $issues = array_merge( $issues, $hr['issues'] );

        $criteria[] = $this->score_content_length( $content );
        $criteria[] = $this->score_keyword_density( $content, $keyword );

        $lr = $this->score_internal_links( $content, $post_id );
        $criteria[] = $lr['criterion'];

        $criteria[] = $this->score_readability( $content );

        $raw = 0; $max = 0;
        foreach ( $criteria as $c ) { $raw += $c['score']; $max += $c['max']; }
        $total = $max > 0 ? round( $raw / $max * 100 ) : 0;

        $result = array(
            'score' => $total, 'grade' => $this->grade( $total ),
            'criteria' => $criteria, 'issues' => $issues,
            'post_id' => $post_id, 'scored_at' => time(), 'builder' => $builder,
        );

        update_post_meta( $post_id, self::SCORE_META, $total );
        update_post_meta( $post_id, self::DETAIL_META, $result );
        return $result;
    }

    /* ─── Individual Criteria ─── */

    private function score_h1( $content, $post_title, $keyword, $post_id = 0 ) {
        $issues = array();
        preg_match_all( '/<h1[^>]*>(.*?)<\/h1>/is', $content, $matches );
        $h1s = $matches[1] ?? array();
        $effective_h1 = ! empty( $h1s ) ? wp_strip_all_tags( $h1s[0] ) : $post_title;
        $score = 0; $detail = ''; $len = mb_strlen( $effective_h1 );

        if ( count( $h1s ) > 1 ) {
            /* translators: %d: number of H1 tags found. */
            $score = 4; $detail = sprintf( __( '%d H1 tags detected — a single H1 is recommended', 'hack-the-seo' ), count( $h1s ) );
            /* translators: %d: number of H1 tags found. */
            $issues[] = array( 'type' => 'h1_multiple', 'element' => 'h1', 'current' => implode( ' | ', array_map( 'wp_strip_all_tags', $h1s ) ), 'detail' => sprintf( __( '%d H1 tags', 'hack-the-seo' ), count( $h1s ) ), 'post_id' => $post_id );
        } else {
            // v3.32.38 E : aligner score H1 contenu vs thème — un H1 rendu par le thème (the_title)
            // est équivalent SEO-wise à un H1 dans le contenu. Le post #24499 voit h1_count=0 dans le HTML
            // brut car le thème rend le H1 hors post_content. Ajustement : 14 dans les 2 cas (l'audit
            // continue d'enrichir via keyword/longueur).
            $source = ! empty( $h1s ) ? __( 'content', 'hack-the-seo' ) : __( 'theme (title)', 'hack-the-seo' );
            $score = 14;
            /* translators: %s: source of the H1 (content or theme title). */
            $detail = sprintf( __( '✓ H1 via %s', 'hack-the-seo' ), $source );
            if ( $keyword ) {
                if ( mb_stripos( $effective_h1, $keyword ) !== false ) {
                    $score = 20; $detail .= ' ' . __( '+ keyword present — Perfect', 'hack-the-seo' );
                } else {
                    $kw_parts = explode( ' ', mb_strtolower( $keyword ) );
                    $h1_lower = mb_strtolower( $effective_h1 );
                    $found = 0;
                    foreach ( $kw_parts as $part ) { if ( mb_strlen( $part ) > 3 && mb_strpos( $h1_lower, $part ) !== false ) $found++; }
                    if ( count( $kw_parts ) > 0 && $found / count( $kw_parts ) >= 0.5 ) {
                        /* translators: 1: number of matched keyword terms, 2: total keyword terms. */
                        $score = 14; $detail .= ' — ' . sprintf( __( 'partial keyword (%1$d/%2$d)', 'hack-the-seo' ), $found, count( $kw_parts ) );
                    } else {
                        $score = max( 6, $score - 6 ); $detail .= ' — ' . __( 'keyword missing', 'hack-the-seo' );
                        $issues[] = array( 'type' => 'h1_no_keyword', 'element' => 'h1', 'current' => $effective_h1, 'detail' => __( 'Keyword missing from the H1', 'hack-the-seo' ), 'post_id' => $post_id );
                    }
                }
            } else { $score = min( 16, $score + 2 ); }
            /* translators: %d: character length of the H1. */
            if ( $len > 80 ) { $score = max( 4, $score - 4 ); $detail .= ' — ' . sprintf( __( 'too long (%d chars)', 'hack-the-seo' ), $len ); }
            /* translators: %d: character length of the H1. */
            elseif ( $len < 15 ) { $score = max( 4, $score - 3 ); $detail .= ' — ' . sprintf( __( 'very short (%d chars)', 'hack-the-seo' ), $len ); }
        }
        return array( 'criterion' => array( 'id' => 'h1', 'label' => __( 'H1 tag', 'hack-the-seo' ), 'weight' => 20, 'score' => min( 20, $score ), 'max' => 20, 'detail' => $detail ), 'issues' => $issues );
    }

    private function score_images( $content, $keyword, $post_id ) {
        $issues = array();
        $check_alt = self::get_check_alt_enabled();
        $featured_id = get_post_thumbnail_id( $post_id );
        $has_featured = (bool) $featured_id;
        $featured_alt = $has_featured ? trim( get_post_meta( $featured_id, '_wp_attachment_image_alt', true ) ) : '';
        preg_match_all( '/<img[^>]+>/i', $content, $matches );
        $imgs = $matches[0] ?? array();

        if ( empty( $imgs ) && ! $has_featured ) {
            return array( 'criterion' => array( 'id' => 'images', 'label' => __( 'Images & Alt', 'hack-the-seo' ), 'weight' => 25, 'score' => 5, 'max' => 25, 'detail' => __( 'No image', 'hack-the-seo' ) ), 'issues' => array( array( 'type' => 'no_images', 'element' => 'img', 'current' => '', 'detail' => __( 'No image — add at least 1 image', 'hack-the-seo' ), 'post_id' => $post_id ) ) );
        }

        // Si le check ALT est désactivé, on compte les images et on retourne un score neutre
        if ( ! $check_alt ) {
            $total_imgs = count( $imgs ) + ( $has_featured ? 1 : 0 );
            $score = $total_imgs > 0 ? 20 : 10;
            return array(
                'criterion' => array(
                    'id'     => 'images',
                    'label'  => __( 'Images & Alt', 'hack-the-seo' ),
                    'weight' => 25,
                    'score'  => $score,
                    'max'    => 25,
                    /* translators: %d: number of images. */
                    'detail' => sprintf( __( '%d image(s) — ALT check disabled in settings', 'hack-the-seo' ), $total_imgs ),
                    'alt_check_disabled' => true,
                ),
                'issues' => array(),
            );
        }

        $total_imgs = count( $imgs ) + ( $has_featured ? 1 : 0 );
        $missing_alt = 0; $empty_alt = 0; $generic_alt = 0; $with_keyword = 0;
        $generic_pat = '/^(image|img|photo|screenshot|capture|picture|untitled|sans.titre|dsc|dcim|img_?\d+)/i';

        if ( $has_featured ) {
            if ( ! $featured_alt ) { $missing_alt++; $issues[] = array( 'type' => 'featured_no_alt', 'element' => 'featured', 'current' => '', 'detail' => __( 'Featured image: alt missing', 'hack-the-seo' ), 'post_id' => $post_id, 'attachment_id' => $featured_id ); }
            elseif ( preg_match( $generic_pat, $featured_alt ) ) { $generic_alt++; $issues[] = array( 'type' => 'featured_generic_alt', 'element' => 'featured', 'current' => $featured_alt, 'detail' => __( 'Featured image: generic alt', 'hack-the-seo' ), 'post_id' => $post_id, 'attachment_id' => $featured_id ); }
            elseif ( $keyword && mb_stripos( $featured_alt, $keyword ) !== false ) { $with_keyword++; }
        }

        $seen_srcs = array();
        $feat_src_base = '';
        if ( $has_featured ) { $f_url = wp_get_attachment_url( $featured_id ); $fb = strtolower( basename( $f_url ?: '' ) ); if ( $fb ) $seen_srcs[] = $fb; $feat_src_base = preg_replace( '/-\d+x\d+(?=\.\w+$)/', '', $fb ); }

        foreach ( $imgs as $img ) {
            if ( class_exists( 'HTSFree_Content_Extractor' ) ) $img = HTSFree_Content_Extractor::resolve_lazy_src( $img );
            $full_src = ''; if ( preg_match( '/src\s*=\s*["\']([^"\']+)["\']/', $img, $sm ) ) $full_src = $sm[1];
            if ( strpos( $full_src, 'data:' ) === 0 ) { $total_imgs--; continue; }
            if ( preg_match( '/width\s*=\s*["\']?1["\']?/i', $img ) && preg_match( '/height\s*=\s*["\']?1["\']?/i', $img ) ) { $total_imgs--; continue; }
            if ( class_exists( 'HTSFree_Content_Extractor' ) && HTSFree_Content_Extractor::is_decorative_svg( $img ) ) { $total_imgs--; continue; }
            $img_src = basename( $full_src ); $src_lower = strtolower( $img_src );
            if ( $has_featured && $img_src ) {
                $att_id = 0; if ( preg_match( '/class\s*=\s*["\'][^"\']*wp-image-(\d+)/', $img, $cm ) ) $att_id = (int) $cm[1];
                if ( $att_id && $att_id === $featured_id ) { $total_imgs--; continue; }
                $sb = preg_replace( '/-\d+x\d+(?=\.\w+$)/', '', $src_lower );
                if ( $sb && $feat_src_base && $sb === $feat_src_base ) { $total_imgs--; continue; }
            }
            if ( $src_lower && in_array( $src_lower, $seen_srcs, true ) ) { $total_imgs--; continue; }
            if ( $src_lower ) $seen_srcs[] = $src_lower;

            if ( ! preg_match( '/alt\s*=\s*["\']([^"\']*)["\']/', $img, $am ) ) {
                /* translators: %s: image file name. */
                $missing_alt++; $issues[] = array( 'type' => 'img_no_alt', 'element' => 'img', 'current' => '', 'src' => $img_src, 'detail' => sprintf( __( 'Alt missing: %s', 'hack-the-seo' ), $img_src ), 'post_id' => $post_id, 'img_tag' => mb_substr( $img, 0, 300 ) ); continue;
            }
            $alt = trim( $am[1] );
            /* translators: %s: image file name. */
            if ( $alt === '' ) { $empty_alt++; $issues[] = array( 'type' => 'img_empty_alt', 'element' => 'img', 'current' => '', 'src' => $img_src, 'detail' => sprintf( __( 'Alt empty: %s', 'hack-the-seo' ), $img_src ), 'post_id' => $post_id, 'img_tag' => mb_substr( $img, 0, 300 ) ); continue; }
            if ( preg_match( $generic_pat, $alt ) ) { $generic_alt++; $issues[] = array( 'type' => 'img_generic_alt', 'element' => 'img', 'current' => $alt, 'detail' => __( 'Generic alt', 'hack-the-seo' ), 'post_id' => $post_id, 'img_tag' => mb_substr( $img, 0, 300 ) ); }
            if ( $keyword && mb_stripos( $alt, $keyword ) !== false ) $with_keyword++;
        }

        $bad = $missing_alt + $empty_alt + $generic_alt;
        $total_imgs = max( 1, $total_imgs );
        /* translators: %d: number of images. */
        if ( $bad === 0 && $with_keyword >= 1 ) { $score = 25; $detail = sprintf( __( '✓ %d images — All optimized', 'hack-the-seo' ), $total_imgs ); }
        /* translators: %d: number of images. */
        elseif ( $bad === 0 ) { $score = 20; $detail = sprintf( __( '✓ %d images — Alt OK', 'hack-the-seo' ), $total_imgs ); }
        /* translators: 1: total number of images, 2: number of images with alt issues. */
        else { $pct = $bad / $total_imgs; $score = $pct > 0.5 ? 5 : ( $pct > 0.25 ? 12 : 17 ); $detail = sprintf( __( '%1$d images — %2$d alt to fix', 'hack-the-seo' ), $total_imgs, $bad ); }

        return array( 'criterion' => array( 'id' => 'images', 'label' => __( 'Images & Alt', 'hack-the-seo' ), 'weight' => 25, 'score' => min( 25, $score ), 'max' => 25, 'detail' => $detail ), 'issues' => $issues );
    }

    private function score_heading_structure( $content ) {
        $issues = array(); $headings = array();
        if ( preg_match_all( '/<h([2-6])[^>]*>(.*?)<\/h\1>/is', $content, $m ) ) {
            foreach ( $m[1] as $i => $l ) $headings[] = array( 'level' => (int) $l, 'text' => wp_strip_all_tags( $m[2][$i] ) );
        }
        if ( empty( $headings ) ) {
            return array( 'criterion' => array( 'id' => 'headings', 'label' => __( 'Hn structure', 'hack-the-seo' ), 'weight' => 15, 'score' => 3, 'max' => 15, 'detail' => __( 'No H2-H6 subheading', 'hack-the-seo' ) ), 'issues' => array( array( 'type' => 'no_headings', 'element' => 'headings', 'current' => '', 'detail' => __( 'Add H2/H3 subheadings', 'hack-the-seo' ) ) ) );
        }
        /* translators: %d: number of subheadings. */
        $score = 9; $dp = array( sprintf( __( '%d subheadings', 'hack-the-seo' ), count( $headings ) ) );
        $h2c = count( array_filter( $headings, function( $h ) { return $h['level'] === 2; } ) );
        if ( $h2c === 0 ) { $score -= 3; $dp[] = __( 'no H2', 'hack-the-seo' ); $issues[] = array( 'type' => 'no_h2', 'element' => 'headings', 'current' => '', 'detail' => __( 'No H2', 'hack-the-seo' ) ); }
        /* translators: %d: number of H2 tags. */
        elseif ( $h2c >= 2 ) { $score += 3; $dp[] = sprintf( __( '%d H2', 'hack-the-seo' ), $h2c ); }
        $skip = false;
        for ( $i = 1; $i < count( $headings ); $i++ ) { if ( $headings[$i]['level'] > $headings[$i-1]['level'] + 1 ) { $skip = true; break; } }
        if ( $skip ) { $score -= 2; $dp[] = __( 'broken hierarchy', 'hack-the-seo' ); $issues[] = array( 'type' => 'heading_skip', 'element' => 'headings', 'current' => '', 'detail' => __( 'Hn level skip', 'hack-the-seo' ) ); }
        else { $score += 3; $dp[] = __( '✓ hierarchy OK', 'hack-the-seo' ); }
        return array( 'criterion' => array( 'id' => 'headings', 'label' => __( 'Hn structure', 'hack-the-seo' ), 'weight' => 15, 'score' => min( 15, max( 0, $score ) ), 'max' => 15, 'detail' => implode( ' | ', $dp ) ), 'issues' => $issues );
    }

    private function score_content_length( $content ) {
        $w = htsfree_word_count( wp_strip_all_tags( $content ) );
        $thin = self::get_thin_content_words();
        /* translators: %d: word count. */
        if ( $w >= 1500 ) return array( 'id' => 'length', 'label' => __( 'Content length', 'hack-the-seo' ), 'weight' => 10, 'score' => 10, 'max' => 10, 'detail' => sprintf( __( '✓ %d words — Excellent', 'hack-the-seo' ), $w ) );
        /* translators: %d: word count. */
        if ( $w >= 800 )  return array( 'id' => 'length', 'label' => __( 'Content length', 'hack-the-seo' ), 'weight' => 10, 'score' => 8, 'max' => 10, 'detail' => sprintf( __( '✓ %d words — Good', 'hack-the-seo' ), $w ) );
        /* translators: %d: word count. */
        if ( $w >= $thin ) return array( 'id' => 'length', 'label' => __( 'Content length', 'hack-the-seo' ), 'weight' => 10, 'score' => 5, 'max' => 10, 'detail' => sprintf( __( '%d words — Short (800+ recommended)', 'hack-the-seo' ), $w ) );
        /* translators: 1: word count, 2: thin-content word threshold. */
        return array( 'id' => 'length', 'label' => __( 'Content length', 'hack-the-seo' ), 'weight' => 10, 'score' => 2, 'max' => 10, 'detail' => sprintf( __( '%1$d words — Very short (less than %2$d)', 'hack-the-seo' ), $w, $thin ) );
    }

    private function score_keyword_density( $content, $keyword ) {
        if ( ! $keyword ) return array( 'id' => 'density', 'label' => __( 'Keyword density', 'hack-the-seo' ), 'weight' => 10, 'score' => 5, 'max' => 10, 'detail' => __( 'No focus keyword set', 'hack-the-seo' ) );
        $text = mb_strtolower( wp_strip_all_tags( $content ) ); $kw = mb_strtolower( $keyword );
        $words = htsfree_word_count( $text );
        if ( $words === 0 ) return array( 'id' => 'density', 'label' => __( 'Keyword density', 'hack-the-seo' ), 'weight' => 10, 'score' => 0, 'max' => 10, 'detail' => __( 'Empty content', 'hack-the-seo' ) );
        $count = $this->count_keyword_fuzzy( $text, $kw );
        $d = ( $count * htsfree_word_count( $kw ) ) / $words * 100;
        /* translators: 1: keyword density percentage, 2: keyword occurrence count. */
        if ( $d >= 0.5 && $d <= 2.5 ) return array( 'id' => 'density', 'label' => __( 'Keyword density', 'hack-the-seo' ), 'weight' => 10, 'score' => 10, 'max' => 10, 'detail' => sprintf( __( '✓ %1$s%% (%2$dx) — Ideal', 'hack-the-seo' ), round( $d, 1 ), $count ) );
        /* translators: %s: keyword density percentage. */
        if ( $d > 2.5 ) return array( 'id' => 'density', 'label' => __( 'Keyword density', 'hack-the-seo' ), 'weight' => 10, 'score' => 4, 'max' => 10, 'detail' => sprintf( __( '%s%% — Over-optimization', 'hack-the-seo' ), round( $d, 1 ) ) );
        /* translators: %s: keyword density percentage. */
        if ( $d > 0 ) return array( 'id' => 'density', 'label' => __( 'Keyword density', 'hack-the-seo' ), 'weight' => 10, 'score' => 6, 'max' => 10, 'detail' => sprintf( __( '%s%% — Too low', 'hack-the-seo' ), round( $d, 1 ) ) );
        return array( 'id' => 'density', 'label' => __( 'Keyword density', 'hack-the-seo' ), 'weight' => 10, 'score' => 0, 'max' => 10, 'detail' => __( 'Keyword missing', 'hack-the-seo' ) );
    }

    private function score_internal_links( $content, $post_id ) {
        $home = home_url(); preg_match_all( '/<a\s[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>/i', $content, $m );
        $int = 0; foreach ( $m[1] ?? array() as $u ) { if ( strpos( $u, $home ) !== false || ( strpos( $u, '/' ) === 0 && strpos( $u, '//' ) !== 0 ) ) $int++; }

        // Fix 3: Brouillons — ne pas pénaliser, les liens frères sont ajoutés à la publication
        $post_status = get_post_status( $post_id );
        if ( $post_status === 'draft' || $post_status === 'auto-draft' ) {
            /* translators: %d: number of internal links. */
            $note = $int > 0 ? sprintf( __( '%d internal link(s)', 'hack-the-seo' ), $int ) : __( 'Draft: internal links not evaluated', 'hack-the-seo' );
            return array( 'criterion' => array( 'id' => 'links', 'label' => __( 'Internal links', 'hack-the-seo' ), 'weight' => 10, 'score' => 8, 'max' => 10, 'detail' => $note ) );
        }

        /* translators: %d: number of internal links. */
        if ( $int >= 3 ) return array( 'criterion' => array( 'id' => 'links', 'label' => __( 'Internal links', 'hack-the-seo' ), 'weight' => 10, 'score' => 10, 'max' => 10, 'detail' => sprintf( __( '✓ %d internal links', 'hack-the-seo' ), $int ) ) );
        /* translators: %d: number of internal links. */
        if ( $int >= 1 ) return array( 'criterion' => array( 'id' => 'links', 'label' => __( 'Internal links', 'hack-the-seo' ), 'weight' => 10, 'score' => 6, 'max' => 10, 'detail' => sprintf( __( '%d internal link(s) — Add more (min 3)', 'hack-the-seo' ), $int ) ) );
        return array( 'criterion' => array( 'id' => 'links', 'label' => __( 'Internal links', 'hack-the-seo' ), 'weight' => 10, 'score' => 1, 'max' => 10, 'detail' => __( 'No internal link', 'hack-the-seo' ) ) );
    }

    private function score_readability( $content ) {
        $text = wp_strip_all_tags( $content ); $sents = preg_split( '/[.!?]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
        $c = count( $sents ); if ( $c === 0 ) return array( 'id' => 'readability', 'label' => __( 'Readability', 'hack-the-seo' ), 'weight' => 10, 'score' => 0, 'max' => 10, 'detail' => __( 'Empty content', 'hack-the-seo' ) );
        $tw = 0; $long = 0; foreach ( $sents as $s ) { $w = htsfree_word_count( trim( $s ) ); $tw += $w; if ( $w > 25 ) $long++; }
        $avg = $tw / $c;
        /* translators: %d: average number of words per sentence. */
        if ( $avg <= 20 && $long / $c < 0.2 ) return array( 'id' => 'readability', 'label' => __( 'Readability', 'hack-the-seo' ), 'weight' => 10, 'score' => 10, 'max' => 10, 'detail' => sprintf( __( '✓ Short sentences (avg. %d words)', 'hack-the-seo' ), round( $avg ) ) );
        /* translators: 1: average words per sentence, 2: number of long sentences. */
        if ( $avg <= 25 ) return array( 'id' => 'readability', 'label' => __( 'Readability', 'hack-the-seo' ), 'weight' => 10, 'score' => 7, 'max' => 10, 'detail' => sprintf( __( 'Medium sentences (%1$d words, %2$d long)', 'hack-the-seo' ), round( $avg ), $long ) );
        /* translators: %d: average number of words per sentence. */
        return array( 'id' => 'readability', 'label' => __( 'Readability', 'hack-the-seo' ), 'weight' => 10, 'score' => 4, 'max' => 10, 'detail' => sprintf( __( 'Sentences too long (avg. %d words)', 'hack-the-seo' ), round( $avg ) ) );
    }

    /* ═══ 2. SUGGESTIONS LOCALES (lecture seule) ═══ */

    public function generate_suggestions( $post_id, $issues = null ) {
        $post = get_post( $post_id );
        if ( ! $post ) return array( 'suggestions' => array() );
        $keyword = $this->get_focus_keyword( $post_id );
        $title = $post->post_title;
        $content = class_exists( 'HTSFree_Content_Extractor' ) ? HTSFree_Content_Extractor::get_content( $post_id ) : $post->post_content;
        $detail = get_post_meta( $post_id, self::DETAIL_META, true );
        $cmap = array(); foreach ( ($detail['criteria'] ?? array()) as $c ) $cmap[ $c['id'] ] = $c;

        $suggestions = array();
        $suggestions = array_merge( $suggestions, $this->suggest_images( $content, $keyword, $title, $post_id ) );
        $suggestions = array_merge( $suggestions, $this->suggest_links( $post_id, $content, $keyword, $cmap ) );
        $suggestions = array_merge( $suggestions, $this->suggest_headings( $post_id, $content, $keyword, $title, $cmap ) );
        $suggestions = array_merge( $suggestions, $this->suggest_h1( $title, $keyword ) );
        $suggestions = array_merge( $suggestions, $this->suggest_density( $content, $keyword, $cmap ) );
        $suggestions = array_merge( $suggestions, $this->suggest_length( $content, $keyword, $title, $cmap ) );
        return array( 'suggestions' => $suggestions );
    }

    private function suggest_images( $content, $keyword, $title, $post_id ) {
        $needs_fix = array();
        $featured_id = get_post_thumbnail_id( $post_id );
        $generic_pat = '/^(image|img|photo|screenshot|capture|picture|untitled|sans.titre|dsc|dcim|img_?\d+)/i';

        if ( $featured_id ) {
            $fa = trim( get_post_meta( $featured_id, '_wp_attachment_image_alt', true ) );
            $fu = wp_get_attachment_url( $featured_id );
            $st = 'ok';
            if ( ! $fa ) $st = 'missing'; elseif ( preg_match( $generic_pat, $fa ) ) $st = 'generic'; elseif ( mb_strlen( $fa ) > 125 ) $st = 'too_long';
            if ( $st !== 'ok' ) $needs_fix[] = array( 'src' => basename( $fu ?: 'featured' ), 'alt' => $fa, 'status' => $st, 'is_featured' => true, 'attachment_id' => $featured_id, 'img_tag' => '' );
        }

        preg_match_all( '/<img[^>]+>/i', $content, $matches );
        $seen = array();
        foreach ( $matches[0] ?? array() as $img ) {
            if ( class_exists( 'HTSFree_Content_Extractor' ) ) $img = HTSFree_Content_Extractor::resolve_lazy_src( $img );
            $fs = ''; if ( preg_match( '/src\s*=\s*["\']([^"\']+)["\']/', $img, $sm ) ) $fs = $sm[1];
            if ( strpos( $fs, 'data:' ) === 0 ) continue;
            $src = basename( $fs ); $sl = strtolower( $src );
            if ( $sl && in_array( $sl, $seen, true ) ) continue; if ( $sl ) $seen[] = $sl;
            $aid = 0; if ( preg_match( '/wp-image-(\d+)/', $img, $cm ) ) $aid = (int) $cm[1];
            if ( $aid && $featured_id && $aid === $featured_id ) continue;

            $ha = preg_match( '/alt\s*=\s*["\']([^"\']*)["\']/', $img, $am ); $alt = $ha ? $am[1] : null;
            $st = 'ok';
            if ( $alt === null ) $st = 'missing'; elseif ( trim( $alt ) === '' ) $st = 'empty'; elseif ( preg_match( $generic_pat, $alt ) ) $st = 'generic';
            if ( $st !== 'ok' ) $needs_fix[] = array( 'src' => $src, 'alt' => $alt ?? '', 'status' => $st, 'is_featured' => false, 'attachment_id' => $aid, 'img_tag' => mb_substr( $img, 0, 300 ) );
        }
        if ( empty( $needs_fix ) ) return array();

        $sugs = array();
        /* translators: %d: number of images to fix. */
        $sugs[] = array( 'type' => 'img_summary', 'current' => '', 'auto' => false, 'suggestion' => sprintf( __( '%d image(s) to fix', 'hack-the-seo' ), count( $needs_fix ) ), 'reason' => __( 'Alt text improves your ranking in Google Images', 'hack-the-seo' ) );
        foreach ( $needs_fix as $img ) {
            $cs = preg_replace( '/[-_\d]+\.(jpg|jpeg|png|gif|webp|avif|svg)$/i', '', $img['src'] );
            $cs = str_replace( array('-','_'), ' ', $cs );
            $as = $keyword ? $keyword . ' — ' . ucfirst( $cs ) : ucfirst( $cs );
            $sugs[] = array( 'type' => 'img_alt', 'current' => $img['alt'], 'src' => $img['src'], 'img_tag' => $img['img_tag'], 'is_featured' => $img['is_featured'], 'attachment_id' => $img['attachment_id'], 'suggestion' => mb_substr( $as, 0, 120 ), 'reason' => ($img['is_featured'] ? 'Featured — Alt ' : 'Alt ') . $img['status'], 'auto' => false );
        }
        return $sugs;
    }

    private function suggest_links( $post_id, $content, $keyword, $cmap ) {
        $lc = $cmap['links'] ?? null;
        if ( $lc && $lc['max'] > 0 && $lc['score'] / $lc['max'] >= 0.8 ) return array();
        $home = home_url(); preg_match_all( '/<a\s[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>/i', $content, $lm );
        $eu = array(); foreach ( $lm[1] ?? array() as $u ) { if ( strpos( $u, $home ) !== false || ( strpos( $u, '/' ) === 0 && strpos( $u, '//' ) !== 0 ) ) $eu[] = $u; }
        $ic = count( $eu );
        if ( $ic >= 3 || ! $keyword ) return array();

        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Excludes a single post (the current one) from a bounded 10-row related-content lookup; not a hot path.
        $related = get_posts( array( 'post_type' => array('post','page'), 'post_status' => 'publish', 'posts_per_page' => 10, 's' => $keyword, 'exclude' => array( $post_id ) ) );
        $items = array(); $plain = mb_strtolower( wp_strip_all_tags( $content ) );
        foreach ( $related as $rel ) {
            $ru = get_permalink( $rel->ID ); if ( in_array( $ru, $eu, true ) ) continue;
            $anchor = '';
            if ( mb_stripos( $plain, mb_strtolower( $rel->post_title ) ) !== false ) { $pos = mb_stripos( wp_strip_all_tags( $content ), $rel->post_title ); $anchor = $pos !== false ? mb_substr( wp_strip_all_tags( $content ), $pos, mb_strlen( $rel->post_title ) ) : $rel->post_title; }
            elseif ( mb_stripos( $plain, mb_strtolower( $keyword ) ) !== false && mb_stripos( mb_strtolower( $rel->post_title ), mb_strtolower( $keyword ) ) !== false ) { $anchor = $keyword; }
            if ( ! $anchor ) continue;
            if ( preg_match( '/<a[^>]*>[^<]*' . preg_quote( $anchor, '/' ) . '[^<]*<\/a>/i', $content ) ) continue;
            $items[] = array( 'type' => 'internal_link', 'anchor_text' => $anchor, 'target_id' => $rel->ID, 'target_url' => $ru, 'target_title' => $rel->post_title, 'reason' => __( 'Strengthen your internal linking', 'hack-the-seo' ), 'suggestion' => $anchor . ' → ' . $rel->post_title, 'current' => $anchor, 'auto' => false );
            if ( count( $items ) >= 5 ) break;
        }
        /* translators: 1: number of internal links, 2: number of opportunities. */
        if ( ! empty( $items ) ) array_unshift( $items, array( 'type' => 'link_summary', 'auto' => false, 'suggestion' => sprintf( __( '%1$d internal links · %2$d opportunity(ies)', 'hack-the-seo' ), $ic, count( $items ) ), 'reason' => __( 'Internal links help Google understand your site structure', 'hack-the-seo' ), 'current' => '' ) );
        return $items;
    }

    private function suggest_headings( $post_id, $content, $keyword, $title, $cmap ) {
        $hc = $cmap['headings'] ?? null;
        if ( $hc && $hc['max'] > 0 && $hc['score'] / $hc['max'] >= 0.8 ) return array();
        $blocks = preg_split( '/(<h[2-6][^>]*>.*?<\/h[2-6]>)/is', $content, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: [];
        $orphans = array(); $cp = 0; $cos = '';
        foreach ( $blocks as $b ) {
            $t = trim( $b ); if ( empty( $t ) ) continue;
            if ( preg_match( '/^<h[2-6]/i', $t ) ) { if ( $cp >= 3 && $cos ) $orphans[] = array( 'ib' => mb_substr( $cos, 0, 200 ), 'pc' => $cp ); $cp = 0; $cos = ''; }
            else { $cp += max( 1, preg_match_all( '/<p[^>]*>/i', $b ) ); if ( ! $cos && mb_strlen( trim( wp_strip_all_tags( $b ) ) ) > 20 ) $cos = trim( wp_strip_all_tags( $b ) ); }
        }
        if ( $cp >= 3 && $cos ) $orphans[] = array( 'ib' => mb_substr( $cos, 0, 200 ), 'pc' => $cp );

        preg_match_all( '/<h([2-6])[^>]*>/i', $content, $eh );
        $hcount = count( $eh[0] ?? array() );
        if ( empty( $orphans ) && $hcount > 0 ) return array();

        $sugs = array();
        foreach ( array_slice( $orphans, 0, 4 ) as $o ) {
            $ht = ucfirst( implode( ' ', array_slice( explode( ' ', $o['ib'] ), 0, 6 ) ) ) . '…';
            /* translators: %d: number of paragraphs without a subheading. */
            $sugs[] = array( 'type' => 'heading_insert', 'suggestion' => $ht, 'heading_level' => 2, 'insert_before' => $o['ib'], 'reason' => sprintf( __( '%d paragraphs without a subheading', 'hack-the-seo' ), $o['pc'] ), 'current' => '', 'auto' => false );
        }
        /* translators: 1: number of subheadings, 2: number of subheadings to add. */
        if ( ! empty( $sugs ) ) array_unshift( $sugs, array( 'type' => 'heading_summary', 'auto' => false, 'suggestion' => sprintf( __( '%1$d subheadings · %2$d to add', 'hack-the-seo' ), $hcount, count( $sugs ) ), 'reason' => __( 'Structure your content for readers and Google', 'hack-the-seo' ), 'current' => '' ) );
        return $sugs;
    }

    private function suggest_h1( $title, $keyword ) {
        $tips = array(); $len = mb_strlen( $title );
        /* translators: %s: the focus keyword. */
        if ( $keyword && mb_stripos( $title, $keyword ) === false ) $tips[] = sprintf( __( 'Add "%s" to your title/H1.', 'hack-the-seo' ), $keyword );
        /* translators: %d: character length of the H1. */
        if ( $len > 70 ) $tips[] = sprintf( __( 'H1 too long (%d chars) — 60-70 max.', 'hack-the-seo' ), $len );
        if ( $len < 20 ) $tips[] = __( 'H1 very short — expand it.', 'hack-the-seo' );
        if ( empty( $tips ) ) return array();
        $s = array();
        foreach ( $tips as $t ) $s[] = array( 'type' => 'h1_advice', 'current' => $title, 'suggestion' => $t, 'reason' => __( 'Edit it in the WordPress editor', 'hack-the-seo' ), 'auto' => false );
        return $s;
    }

    private function suggest_density( $content, $keyword, $cmap ) {
        if ( ! $keyword ) return array();
        $dc = $cmap['density'] ?? null;
        if ( $dc && $dc['max'] > 0 && $dc['score'] / $dc['max'] >= 0.8 ) return array();
        $text = mb_strtolower( wp_strip_all_tags( $content ) ); $kw = mb_strtolower( $keyword );
        $words = htsfree_word_count( $text );
        $count = $this->count_keyword_fuzzy( $text, $kw );
        $d = $words > 0 ? round( ( $count * htsfree_word_count( $kw ) ) / $words * 100, 1 ) : 0;
        if ( $d >= 0.5 && $d <= 2.5 ) return array();
        if ( $d < 0.5 ) {
            $target = max( 1, (int) ceil( $words * 0.01 / max( 1, htsfree_word_count( $kw ) ) ) );
            /* translators: 1: keyword density percentage, 2: number of occurrences to add. */
            return array( array( 'type' => 'density_advice', 'auto' => false, 'suggestion' => sprintf( __( 'Density: %1$s%% — add ~%2$d occurrence(s)', 'hack-the-seo' ), $d, max( 0, $target - $count ) ), 'reason' => __( 'Your keyword is too rare in the text', 'hack-the-seo' ), 'current' => $d . '% (' . $count . 'x)' ) );
        }
        /* translators: %s: keyword density percentage. */
        return array( array( 'type' => 'density_advice', 'auto' => false, 'suggestion' => sprintf( __( 'Density: %s%% — replace some occurrences with synonyms', 'hack-the-seo' ), $d ), 'reason' => __( 'Over-optimization risk', 'hack-the-seo' ), 'current' => $d . '% (' . $count . 'x)' ) );
    }

    private function suggest_length( $content, $keyword, $title, $cmap ) {
        $lc = $cmap['length'] ?? null;
        if ( $lc && $lc['max'] > 0 && $lc['score'] / $lc['max'] >= 0.8 ) return array();
        $w = htsfree_word_count( wp_strip_all_tags( $content ) );
        if ( $w >= 800 ) return array();
        $target = $w < 300 ? 1200 : 800; $gap = $target - $w;
        /* translators: %d: current word count. */
        $cur = sprintf( __( '%d words', 'hack-the-seo' ), $w );
        /* translators: 1: current word count, 2: number of words to add. */
        return array( array( 'type' => 'content_advice', 'auto' => false, 'suggestion' => sprintf( __( '%1$d words — add ~%2$d words', 'hack-the-seo' ), $w, $gap ), 'reason' => __( 'Longer articles rank better on Google', 'hack-the-seo' ), 'current' => $cur ) );
    }

    /* ═══ 3. AJAX ENDPOINTS (lecture seule) ═══ */

    public function ajax_get_score() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );
        $pid = absint( $_POST['post_id'] ?? 0 );
        // v4.0.148 (IDOR) : cap par objet — pas de lecture du score d'un post non éditable.
        if ( ! $pid || ! current_user_can( 'edit_post', $pid ) ) wp_send_json_error( __( 'post_id required', 'hack-the-seo' ) );
        wp_send_json_success( $this->score_post( $pid ) );
    }

    public function ajax_generate() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) wp_send_json_error( __( 'Permission denied', 'hack-the-seo' ) );
        $pid = absint( $_POST['post_id'] ?? 0 );
        // v4.0.148 (IDOR + coût) : cap par objet — generate_suggestions consomme des ressources.
        if ( ! $pid || ! current_user_can( 'edit_post', $pid ) ) wp_send_json_error( __( 'post_id required', 'hack-the-seo' ) );
        $detail = get_post_meta( $pid, self::DETAIL_META, true );
        if ( ! $detail ) $detail = $this->score_post( $pid );
        $result = $this->generate_suggestions( $pid, $detail['issues'] ?? array() );
        wp_send_json_success( array( 'suggestions' => $result['suggestions'], 'current' => $detail, 'post_id' => $pid ) );
    }

    /* ═══ HELPERS ═══ */

    private function get_focus_keyword( $post_id ) {
        // v1.1.24 : meme mot-cle fiable que le score des metas (voir HTSFree_Search_Data).
        if ( class_exists( 'HTSFree_Search_Data' ) ) {
            return HTSFree_Search_Data::reliable_keyword( $post_id );
        }
        $kw = get_post_meta( $post_id, '_hts_focus_keyword', true );
        if ( ! $kw ) $kw = get_post_meta( $post_id, '_hts_api_keyword', true );
        if ( ! $kw ) $kw = get_post_meta( $post_id, 'rank_math_focus_keyword', true );
        if ( ! $kw ) $kw = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
        if ( ! $kw ) $kw = get_post_meta( $post_id, '_hts_gsc_top_query', true );
        return $kw ?: '';
    }

    private function grade( $score ) {
        if ( $score >= 80 ) return 'A'; if ( $score >= 60 ) return 'B'; if ( $score >= 40 ) return 'C'; return 'D';
    }

    private function count_keyword_fuzzy( $text, $kw ) {
        $count = mb_substr_count( $text, $kw );
        $kw_words = preg_split( '/\s+/', $kw ) ?: [];
        if ( count( $kw_words ) >= 2 ) {
            $pp = array(); foreach ( $kw_words as $w ) { $base = preg_replace( '/(s|x|es)$/iu', '', $w ); $pp[] = preg_quote( $base, '/' ) . '(?:s|x|es)?'; }
            $fuzzy = (int) preg_match_all( '/' . implode( '\s+', $pp ) . '/iu', $text );
            return max( $count, $fuzzy );
        }
        $base = preg_replace( '/(s|x|es)$/iu', '', $kw );
        $fuzzy = (int) preg_match_all( '/' . preg_quote( $base, '/' ) . '(?:s|x|es)?/iu', $text );
        return max( $count, $fuzzy );
    }
}

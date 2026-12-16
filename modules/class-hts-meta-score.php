<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Meta Score — Scoring des meta title & description
 *
 * Note un meta title / meta description sur 100. 100 % local :
 * aucun appel réseau, aucune génération, aucune écriture de meta.
 *
 * 6 critères de scoring :
 *   1. Title length           (15)  — 50-60 chars optimal
 *   2. Description length     (15)  — 120-160 chars optimal
 *   3. Keyword in title       (20)  — present + front-loaded
 *   4. Keyword in description (15)  — present naturally
 *   5. Semantic alignment     (20)  — word overlap fallback (no embeddings)
 *   6. Quality signals        (15)  — power words, CTA, no stuffing, numbers
 *
 * Total weight = 100 (already normalized)
 *
 * @since 1.0.0
 */

class HTSFree_Meta_Score {

    const SCORE_META    = '_hts_meta_score';
    const SCORE_DETAIL  = '_hts_meta_score_detail';

    /**
     * Longueur cible pour le titre SEO.
     *
     * @return int
     */
    public static function get_title_max_length() {
        return 60;
    }

    /**
     * Longueur cible pour la meta description.
     *
     * @return int
     */
    public static function get_desc_max_length() {
        return 155;
    }

    /* ═══════════════════════════════════════════════════
     *  POWER WORDS — trigger emotion / click (FR + EN)
     * ═══════════════════════════════════════════════════ */

    private static $power_words = array(
        // FR
        'ultime', 'guide', 'complet', 'meilleur', 'gratuit', 'exclusif', 'secret',
        'découvrez', 'comment', 'pourquoi', 'astuce', 'conseil', 'essentiel',
        'incontournable', 'efficace', 'rapide', 'facile', 'simple', 'top',
        'erreur', 'éviter', 'comparatif', 'avis', 'test',
        'nouveau', 'tendance', 'résultat', 'prouvé', 'optimiser', 'booster',
        'augmenter', 'améliorer', 'transformer', 'maîtriser',
        // EN
        'ultimate', 'guide', 'complete', 'best', 'free', 'exclusive', 'secret',
        'discover', 'how', 'why', 'tips', 'essential', 'effective', 'fast',
        'easy', 'simple', 'top', 'step-by-step', 'mistake', 'avoid',
        'comparison', 'review', 'new', 'proven', 'optimize', 'boost', 'increase',
    );

    private static $cta_words = array(
        // FR
        'découvrez', 'apprenez', 'téléchargez', 'essayez', 'commencez',
        'obtenez', 'profitez', 'réservez', 'contactez', 'inscrivez',
        'cliquez', 'consultez', 'explorez', 'lisez', 'trouvez',
        // EN
        'discover', 'learn', 'download', 'try', 'start', 'get',
        'book', 'contact', 'sign up', 'click', 'explore', 'read', 'find',
    );

    /* ═══════════════════════════════════════════════════
     *  INIT
     * ═══════════════════════════════════════════════════ */

    public function init() {
        // Score on save
        add_action( 'save_post', array( $this, 'on_save_post' ), 30, 2 );

        // AJAX (lecture seule)
        add_action( 'wp_ajax_htsfree_meta_score_get', array( $this, 'ajax_get_score' ) );
    }

    /* ═══════════════════════════════════════════════════
     *  1. SCORING ENGINE (0-100)
     * ═══════════════════════════════════════════════════ */

    /**
     * Compute meta score. Public API used by Global Score, Test Suite, etc.
     *
     * @param int  $post_id
     * @param bool $use_cache
     * @return array { score, grade, criteria[], title, description, keyword }
     */
    public function compute( $post_id, $use_cache = false ) {
        // Alias for compat
        return $this->score_post( $post_id, $use_cache );
    }

    /**
     * Score a post's meta tags.
     *
     * @param int  $post_id
     * @param bool $use_cache
     * @return array
     */
    public function score_post( $post_id, $use_cache = false ) {
        if ( $use_cache ) {
            $cached = get_post_meta( $post_id, self::SCORE_DETAIL, true );
            if ( ! empty( $cached ) && is_array( $cached ) ) {
                $age = time() - ( $cached['scored_at'] ?? 0 );
                // v1.1.24 : un detail calcule avant la detection honnete du mot-cle est recalcule.
                if ( $age < DAY_IN_SECONDS && ! empty( $cached['kw_v'] ) ) return $cached;
            }
        }

        $post = get_post( $post_id );
        if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'draft', 'future' ), true ) ) {
            return array( 'score' => 0, 'grade' => 'N/A', 'criteria' => array() );
        }

        $title   = $this->get_effective_title( $post_id );
        $desc    = $this->get_effective_desc( $post_id );
        $keyword = $this->get_focus_keyword( $post_id );
        $content = '';
        if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
            $content = wp_strip_all_tags( HTSFree_Content_Extractor::get_content( $post_id ) );
        }

        $criteria = array();

        // ── 1. Title length (weight 15) ──
        $criteria[] = $this->score_title_length( $title );

        // ── 2. Description length (weight 15) ──
        $criteria[] = $this->score_desc_length( $desc );

        // ── 3. Keyword in title (weight 20) ──
        $criteria[] = $this->score_keyword_in_title( $title, $keyword );

        // ── 4. Keyword in desc (weight 15) ──
        $criteria[] = $this->score_keyword_in_desc( $desc, $keyword );

        // ── 5. Semantic alignment (weight 20) ──
        $criteria[] = $this->score_semantic_fallback( $title, $desc, $content, $post_id );

        // ── 6. Quality signals (weight 15) ──
        $criteria[] = $this->score_quality_signals( $title, $desc, $keyword );

        // Sum and normalize
        $raw_total = 0;
        $max_total = 0;
        foreach ( $criteria as $c ) {
            $raw_total += $c['score'];
            $max_total += $c['max'];
        }
        $total = $max_total > 0 ? round( $raw_total / $max_total * 100 ) : 0;

        $result = array(
            'score'       => $total,
            'grade'       => $this->grade( $total ),
            'criteria'    => $criteria,
            'title'       => $title,
            'description' => $desc,
            'keyword'     => $keyword,
            'kw_v'        => 2,
            'scored_at'   => time(),
            'post_id'     => $post_id,
        );

        // Cache
        update_post_meta( $post_id, self::SCORE_META, $total );
        update_post_meta( $post_id, self::SCORE_DETAIL, $result );

        return $result;
    }

    /* ─── Individual criteria ─── */

    /**
     * 1. Title length — uses configurable target from agent settings.
     */
    private function score_title_length( $title ) {
        $len = mb_strlen( $title );
        $target = self::get_title_max_length();
        $optimal_min = max( 30, $target - 10 ); // ex: 50 si target=60
        $ok_min      = max( 25, $target - 20 ); // ex: 40
        $ok_max      = $target + 5;              // ex: 65
        $wide_min    = max( 20, $target - 30 );  // ex: 30
        $wide_max    = $target + 10;             // ex: 70

        if ( $len >= $optimal_min && $len <= $target ) {
            /* translators: %d: character count of the title. */
            $score = 15; $detail = sprintf( __( '%d chars — Optimal ✓', 'hack-the-seo' ), $len );
        } elseif ( $len >= $ok_min && $len <= $ok_max ) {
            /* translators: 1: character count, 2: minimum recommended length, 3: maximum recommended length. */
            $score = 11; $detail = sprintf( __( '%1$d chars — Good, aim for %2$d-%3$d', 'hack-the-seo' ), $len, $optimal_min, $target );
        } elseif ( $len >= $wide_min && $len <= $wide_max ) {
            /* translators: %d: character count of the title. */
            $score = 6; $detail = sprintf( __( '%d chars —', 'hack-the-seo' ), $len ) . ' ' . ( $len < $optimal_min ? __( 'Too short', 'hack-the-seo' ) : __( 'Truncation risk', 'hack-the-seo' ) );
        } elseif ( $len > 0 ) {
            /* translators: %d: character count of the title. */
            $score = 3; $detail = sprintf( __( '%d chars —', 'hack-the-seo' ), $len ) . ' ' . ( $len < $wide_min ? __( 'Way too short', 'hack-the-seo' ) : __( 'Will be truncated by Google', 'hack-the-seo' ) );
        } else {
            $score = 0; $detail = __( 'No meta title set', 'hack-the-seo' );
        }

        return array(
            'id' => 'title_length', 'label' => __( 'Title length', 'hack-the-seo' ), 'weight' => 15,
            'score' => $score, 'max' => 15, 'detail' => $detail,
        );
    }

    /**
     * 2. Description length — uses configurable target from agent settings.
     */
    private function score_desc_length( $desc ) {
        $len = mb_strlen( $desc );
        $target = self::get_desc_max_length();
        $optimal_min = max( 50, $target - 35 ); // ex: 120 si target=155
        $ok_min      = max( 40, $target - 55 ); // ex: 100
        $ok_max      = $target + 15;             // ex: 170
        $wide_min    = max( 30, $target - 105 ); // ex: 50
        $wide_max    = $target + 45;             // ex: 200

        if ( $len >= $optimal_min && $len <= $target + 5 ) {
            /* translators: %d: character count of the description. */
            $score = 15; $detail = sprintf( __( '%d chars — Optimal ✓', 'hack-the-seo' ), $len );
        } elseif ( $len >= $ok_min && $len <= $ok_max ) {
            /* translators: 1: character count, 2: minimum recommended length, 3: maximum recommended length. */
            $score = 11; $detail = sprintf( __( '%1$d chars — Good, aim for %2$d-%3$d', 'hack-the-seo' ), $len, $optimal_min, ( $target + 5 ) );
        } elseif ( $len >= $wide_min && $len <= $wide_max ) {
            /* translators: %d: character count of the description. */
            $score = 6; $detail = sprintf( __( '%d chars —', 'hack-the-seo' ), $len ) . ' ' . ( $len < $optimal_min ? __( 'Too short, use the space', 'hack-the-seo' ) : __( 'Truncation risk', 'hack-the-seo' ) );
        } elseif ( $len > 0 ) {
            /* translators: %d: character count of the description. */
            $score = 3; $detail = sprintf( __( '%d chars — Sub-optimal', 'hack-the-seo' ), $len );
        } else {
            $score = 0; $detail = __( 'No meta description — Google will generate its own', 'hack-the-seo' );
        }

        return array(
            'id' => 'desc_length', 'label' => __( 'Description length', 'hack-the-seo' ), 'weight' => 15,
            'score' => $score, 'max' => 15, 'detail' => $detail,
        );
    }

    /**
     * 3. Keyword in title — present + front-loaded
     */
    private function score_keyword_in_title( $title, $keyword ) {
        if ( ! $keyword ) {
            // v1.1.24 : sans mot-cle fiable, le critere est mis de cote (max 0) au lieu d'etre
            // juge sur un mot-cle invente : la note porte sur les autres criteres.
            return array(
                'id' => 'kw_title', 'label' => __( 'Keyword in title', 'hack-the-seo' ), 'weight' => 20,
                'score' => 0, 'max' => 0, 'skipped' => true,
                'detail' => __( 'No focus keyword yet: this check waits until you set one in the SEO panel (or import your Search Console data).', 'hack-the-seo' ),
            );
        }

        $title_lower = mb_strtolower( $title );
        $kw_lower    = mb_strtolower( $keyword );
        $pos = mb_strpos( $title_lower, $kw_lower );
        // v1.1.24 : accents, ordre des mots et pluriels ignores. Tous les termes presents = present.
        if ( false === $pos && class_exists( 'HTSFree_Search_Data' ) ) {
            $hts_m = HTSFree_Search_Data::match_terms( $title, $keyword );
            if ( $hts_m['total'] > 0 && $hts_m['found'] === $hts_m['total'] ) {
                $pos = max( 0, $hts_m['first_pos'] );
            }
        }

        if ( $pos === false ) {
            // Partial match
            $kw_parts = explode( ' ', $kw_lower );
            $partial  = 0;
            foreach ( $kw_parts as $part ) {
                if ( mb_strlen( $part ) > 3 && mb_strpos( $title_lower, $part ) !== false ) {
                    $partial++;
                }
            }
            $ratio = count( $kw_parts ) > 0 ? $partial / count( $kw_parts ) : 0;

            if ( $ratio >= 0.5 ) {
                return array(
                    'id' => 'kw_title', 'label' => __( 'Keyword in title', 'hack-the-seo' ), 'weight' => 20,
                    'score' => 9, 'max' => 20,
                    /* translators: 1: number of matched terms, 2: total number of keyword terms. */
                    'detail' => sprintf( __( 'Keyword partially present (%1$d/%2$d terms)', 'hack-the-seo' ), $partial, count( $kw_parts ) ),
                );
            }
            return array(
                'id' => 'kw_title', 'label' => __( 'Keyword in title', 'hack-the-seo' ), 'weight' => 20,
                'score' => 0, 'max' => 20,
                /* translators: %s: the focus keyword. */
                'detail' => sprintf( __( 'Keyword "%s" missing from the title', 'hack-the-seo' ), $keyword ),
            );
        }

        // Present — check position
        if ( $pos <= 5 ) {
            return array(
                'id' => 'kw_title', 'label' => __( 'Keyword in title', 'hack-the-seo' ), 'weight' => 20,
                'score' => 20, 'max' => 20,
                /* translators: %d: character position of the keyword in the title. */
                'detail' => sprintf( __( '✓ Front-loaded (position %d) — Ideal', 'hack-the-seo' ), $pos ),
            );
        } elseif ( $pos <= 30 ) {
            return array(
                'id' => 'kw_title', 'label' => __( 'Keyword in title', 'hack-the-seo' ), 'weight' => 20,
                'score' => 16, 'max' => 20,
                /* translators: %d: character position of the keyword in the title. */
                'detail' => sprintf( __( '✓ Present (position %d) — Ideally within the first 5 characters', 'hack-the-seo' ), $pos ),
            );
        }
        return array(
            'id' => 'kw_title', 'label' => __( 'Keyword in title', 'hack-the-seo' ), 'weight' => 20,
            'score' => 11, 'max' => 20,
            /* translators: %d: character position of the keyword in the title. */
            'detail' => sprintf( __( '✓ Present but too far (position %d) — Front-load it', 'hack-the-seo' ), $pos ),
        );
    }

    /**
     * 4. Keyword in description — naturally present
     */
    private function score_keyword_in_desc( $desc, $keyword ) {
        if ( ! $keyword ) {
            // v1.1.24 : critere mis de cote sans mot-cle fiable (voir score_keyword_in_title()).
            return array(
                'id' => 'kw_desc', 'label' => __( 'Keyword in description', 'hack-the-seo' ), 'weight' => 15,
                'score' => 0, 'max' => 0, 'skipped' => true,
                'detail' => __( 'No focus keyword yet: this check waits until you set one.', 'hack-the-seo' ),
            );
        }

        if ( ! $desc ) {
            return array(
                'id' => 'kw_desc', 'label' => __( 'Keyword in description', 'hack-the-seo' ), 'weight' => 15,
                'score' => 0, 'max' => 15, 'detail' => __( 'No meta description', 'hack-the-seo' ),
            );
        }

        $desc_lower = mb_strtolower( $desc );
        $kw_lower   = mb_strtolower( $keyword );
        $count      = mb_substr_count( $desc_lower, $kw_lower );
        // v1.1.24 : accents, ordre des mots et pluriels ignores.
        if ( 0 === $count && class_exists( 'HTSFree_Search_Data' ) ) {
            $hts_m = HTSFree_Search_Data::match_terms( $desc, $keyword );
            if ( $hts_m['total'] > 0 && $hts_m['found'] === $hts_m['total'] ) {
                $count = 1;
            }
        }

        // Keyword stuffing
        if ( $count > 2 ) {
            return array(
                'id' => 'kw_desc', 'label' => __( 'Keyword in description', 'hack-the-seo' ), 'weight' => 15,
                'score' => 5, 'max' => 15,
                /* translators: %d: number of times the keyword appears. */
                'detail' => sprintf( __( 'Keyword stuffing (%dx) — Max 1-2 occurrences', 'hack-the-seo' ), $count ),
            );
        }

        if ( $count >= 1 ) {
            return array(
                'id' => 'kw_desc', 'label' => __( 'Keyword in description', 'hack-the-seo' ), 'weight' => 15,
                'score' => 15, 'max' => 15,
                /* translators: %d: number of times the keyword appears. */
                'detail' => sprintf( __( '✓ Present naturally (%dx)', 'hack-the-seo' ), $count ),
            );
        }

        // Partial match
        $kw_parts = explode( ' ', $kw_lower );
        $found = 0;
        foreach ( $kw_parts as $part ) {
            if ( mb_strlen( $part ) > 3 && mb_strpos( $desc_lower, $part ) !== false ) $found++;
        }
        if ( $found > 0 && count( $kw_parts ) > 0 ) {
            $ratio = round( $found / count( $kw_parts ) * 100 );
            return array(
                'id' => 'kw_desc', 'label' => __( 'Keyword in description', 'hack-the-seo' ), 'weight' => 15,
                'score' => min( 10, round( 10 * $found / count( $kw_parts ) ) ), 'max' => 15,
                /* translators: 1: number of matched terms, 2: total terms, 3: percentage. */
                'detail' => sprintf( __( 'Partial: %1$d/%2$d terms (%3$d%%)', 'hack-the-seo' ), $found, count( $kw_parts ), $ratio ),
            );
        }

        return array(
            'id' => 'kw_desc', 'label' => __( 'Keyword in description', 'hack-the-seo' ), 'weight' => 15,
            'score' => 0, 'max' => 15,
            /* translators: %s: the focus keyword. */
            'detail' => sprintf( __( 'Keyword "%s" missing from the description', 'hack-the-seo' ), $keyword ),
        );
    }

    /**
     * 5. Alignement sémantique — recouvrement de termes meta/contenu (100 % local).
     */
    private function score_semantic_fallback( $title, $desc, $content, $post_id = 0 ) {
        if ( ! $content || ( ! $title && ! $desc ) ) {
            return array(
                'id' => 'semantic', 'label' => __( 'Semantic alignment', 'hack-the-seo' ), 'weight' => 20,
                'score' => 5, 'max' => 20,
                'detail' => __( 'Not enough content for semantic analysis — neutral score', 'hack-the-seo' ),
            );
        }

        // ── Recouvrement de termes meta ↔ contenu ──
        $meta_words = array_unique( explode( ' ', mb_strtolower( $title . ' ' . $desc ) ) );
        $meta_words = array_filter( $meta_words, function( $w ) { return mb_strlen( $w ) > 3; } );

        $content_lower = mb_strtolower( mb_substr( $content, 0, 5000 ) );
        $found = 0;
        foreach ( $meta_words as $word ) {
            if ( mb_strpos( $content_lower, $word ) !== false ) $found++;
        }
        $total_words = count( $meta_words );
        $ratio = $total_words > 0 ? $found / $total_words : 0;
        $score = round( $ratio * 20 );

        if ( $ratio >= 0.8 ) {
            /* translators: %d: percentage of meta terms found in the content. */
            $detail = sprintf( __( 'Excellent — %d%% of meta terms found in the content', 'hack-the-seo' ), round( $ratio * 100 ) );
        } elseif ( $ratio >= 0.5 ) {
            /* translators: %d: percentage of meta terms aligned with the content. */
            $detail = sprintf( __( 'Good — %d%% of terms aligned', 'hack-the-seo' ), round( $ratio * 100 ) );
        } else {
            /* translators: %d: percentage of meta terms aligned with the content. */
            $detail = sprintf( __( 'Weak — only %d%%. Meta and content diverge', 'hack-the-seo' ), round( $ratio * 100 ) );
        }

        return array(
            'id' => 'semantic', 'label' => __( 'Semantic alignment', 'hack-the-seo' ), 'weight' => 20,
            'score' => min( 20, $score ), 'max' => 20, 'detail' => $detail,
            'method' => 'word_overlap',
        );
    }

    /**
     * 6. Quality signals — power words, CTA, no stuffing, format
     */
    private function score_quality_signals( $title, $desc, $keyword ) {
        $score   = 0;
        $signals = array();

        $title_lower = mb_strtolower( $title );
        $desc_lower  = mb_strtolower( $desc );
        $combined    = $title_lower . ' ' . $desc_lower;

        // Power words (max 4 pts)
        $pw_found = 0;
        foreach ( self::$power_words as $pw ) {
            if ( mb_strpos( $combined, $pw ) !== false ) $pw_found++;
        }
        if ( $pw_found >= 2 ) {
            /* translators: %d: number of power words found. */
            $score += 4; $signals[] = sprintf( __( '%d power words', 'hack-the-seo' ), $pw_found );
        } elseif ( $pw_found === 1 ) {
            $score += 2; $signals[] = __( '1 power word', 'hack-the-seo' );
        }

        // CTA in description (max 4 pts)
        if ( $desc ) {
            $cta_found = false;
            foreach ( self::$cta_words as $cta ) {
                if ( mb_strpos( $desc_lower, $cta ) !== false ) {
                    $cta_found = true;
                    break;
                }
            }
            if ( $cta_found ) {
                $score += 4; $signals[] = __( 'CTA detected', 'hack-the-seo' );
            }
        }

        // Number in title (boosts CTR) (max 3 pts)
        if ( preg_match( '/\d+/', $title ) ) {
            $score += 3; $signals[] = __( 'Number in the title', 'hack-the-seo' );
        }

        // No keyword stuffing (max 4 pts penalty)
        if ( $keyword ) {
            $kw_lower = mb_strtolower( $keyword );
            $kw_count = mb_substr_count( $title_lower, $kw_lower );
            if ( $kw_count > 1 ) {
                /* translators: %d: number of times the keyword appears in the title. */
                $score -= 3; $signals[] = sprintf( __( 'Keyword stuffing in title (%dx)', 'hack-the-seo' ), $kw_count );
            } else {
                $score += 4; $signals[] = __( 'No stuffing', 'hack-the-seo' );
            }
        } else {
            $score += 2;
        }

        $score = max( 0, min( 15, $score ) );
        $detail = empty( $signals ) ? __( 'No quality signal detected', 'hack-the-seo' ) : implode( ' · ', $signals );

        return array(
            'id' => 'quality', 'label' => __( 'Quality signals', 'hack-the-seo' ), 'weight' => 15,
            'score' => $score, 'max' => 15, 'detail' => $detail,
        );
    }

    /**
     * v2.5.13: Penalize fake numbers in title and description.
     *
     * Detects patterns like "7 steps", "5 conseils", "10 strategies" and checks
     * if the number matches the actual H2 count. For non-listicle articles,
     * ANY number + action-word pattern is penalized.
     *
     * @since 2.5.13
     */
    private function score_number_accuracy( $post_id, $title, $desc ) {
        $score  = 10; // Start with full score, deduct for violations
        $detail = __( 'Numbers are consistent', 'hack-the-seo' );

        // Get real H2 count
        $full_content = '';
        if ( class_exists( 'HTSFree_Content_Extractor' ) ) {
            $full_content = HTSFree_Content_Extractor::get_content( $post_id );
        } else {
            $p = get_post( $post_id );
            $full_content = $p ? $p->post_content : '';
        }
        $h2_count = (int) preg_match_all( '/<h2[\s>]/i', $full_content );

        // Detect listicle (50%+ H2 look like list items)
        $list_patterns = 0;
        if ( preg_match_all( '/<h2[^>]*>(.*?)<\/h2>/si', $full_content, $h2m ) ) {
            foreach ( $h2m[1] as $h ) {
                $h = trim( wp_strip_all_tags( $h ) );
                if ( preg_match( '/^\d+[\.\)\s]|^(tip|step|conseil|étape|astuce|strateg|method|way|reason|benefit)/i', $h ) ) {
                    $list_patterns++;
                }
            }
        }
        $is_listicle = ( $h2_count > 0 && $list_patterns >= ( $h2_count * 0.5 ) );

        // Pattern: number + action word (in title or description)
        $number_pattern = '/\b(\d{1,2})\s+(step|steps|tip|tips|conseil|conseils|étape|étapes|astuce|astuces|strateg|method|methods|méthode|méthodes|way|ways|reason|reasons|raison|raisons|clé|clés|key|keys|technique|techniques|essential|powerful|incontournable|best|meilleur|top|format|formats|point|points|secret|secrets|rule|rules|règle|règles)\b/i';

        $combined = $title . ' ' . $desc;
        if ( preg_match_all( $number_pattern, $combined, $matches ) ) {
            foreach ( $matches[1] as $found_number ) {
                $num = (int) $found_number;
                if ( $is_listicle ) {
                    // Listicle: number must match H2 count (excluding FAQ)
                    $real_count = $h2_count;
                    if ( preg_match_all( '/<h2[^>]*>(.*?)<\/h2>/si', $full_content, $faq_check ) ) {
                        foreach ( $faq_check[1] as $fh ) {
                            if ( preg_match( '/^FAQ|^Questions?\s/i', trim( wp_strip_all_tags( $fh ) ) ) ) $real_count--;
                        }
                    }
                    if ( $num !== $real_count ) {
                        $score = 0;
                        /* translators: 1: the number stated in the title, 2: the actual number of sections. */
                        $detail = sprintf( __( 'Wrong number: "%1$d" used but the article has %2$d sections', 'hack-the-seo' ), $num, $real_count );
                        break;
                    }
                } else {
                    // Non-listicle: ANY number + action word is suspicious
                    $score = 0;
                    /* translators: 1: the number stated in the title, 2: the action word following it. */
                    $detail = sprintf( __( 'Made-up number: "%1$d %2$s" — this article is not a list', 'hack-the-seo' ), $num, $matches[2][0] );
                    break;
                }
            }
        }

        return array(
            'id' => 'number_accuracy', 'label' => __( 'Number accuracy', 'hack-the-seo' ), 'weight' => 10,
            'score' => $score, 'max' => 10, 'detail' => $detail,
        );
    }

    /* ═══════════════════════════════════════════════════
     *  3. APPLY / ROLLBACK
     * ═══════════════════════════════════════════════════ */

    /**
     * On save_post: detect meta change, log to history
     */
    public function on_save_post( $post_id, $post ) {
        if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) return;
        // v3.64.10 (BLOC 2): also warm the meta-score cache on product saves so the
        // editor's meta-score UI shows a fresh score for WooCommerce products
        // (was post+page only). Pairs with the cron scan now including products.
        if ( ! in_array( $post->post_type, array( 'post', 'page', 'product' ), true ) ) return;

        // Re-score silently
        $this->score_post( $post_id );
    }

    /* ═══════════════════════════════════════════════════
     *  4. AJAX ENDPOINTS
     * ═══════════════════════════════════════════════════ */

    public function ajax_get_score() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );
        $post_id = absint( $_POST['post_id'] ?? 0 );
        if ( ! $post_id ) wp_send_json_error( __( 'post_id required', 'hack-the-seo' ) );
        // « edit_posts » dit seulement que l'utilisateur ecrit quelque part ; il
        // ne dit rien de CE contenu-ci. Sans ce second controle, un contributeur
        // lit le titre, la meta description et le mot-cle cible d'un brouillon
        // qui ne lui appartient pas, et y ecrit les meta de score.
        if ( ! current_user_can( 'edit_post', $post_id ) ) wp_send_json_error( __( 'Insufficient permissions.', 'hack-the-seo' ) );
        wp_send_json_success( $this->score_post( $post_id ) );
    }

    /* ═══════════════════════════════════════════════════
     *  HELPERS
     * ═══════════════════════════════════════════════════ */

    private function get_effective_title( $post_id ) {
        if ( class_exists( 'HTSFree_Meta_Tags' ) ) {
            $mt = new HTSFree_Meta_Tags();
            if ( method_exists( $mt, 'get_meta_title' ) ) {
                $t = $mt->get_meta_title( $post_id );
                if ( $t ) return $t;
            }
        }
        $title = get_post_meta( $post_id, '_hts_meta_title', true );
        return $title ?: get_the_title( $post_id );
    }

    private function get_effective_desc( $post_id ) {
        if ( class_exists( 'HTSFree_Meta_Tags' ) ) {
            $mt = new HTSFree_Meta_Tags();
            if ( method_exists( $mt, 'get_meta_description' ) ) {
                $d = $mt->get_meta_description( $post_id );
                if ( $d ) return $d;
            }
        }
        return get_post_meta( $post_id, '_hts_meta_description', true ) ?: '';
    }

    /**
     * Mot-cle principal FIABLE de la page, '' sinon.
     *
     * v1.1.24 : plus de mot-cle fabrique avec les premiers mots du titre (il etait ensuite
     * « trouve » dans le titre, 20 points sur 100 offerts a chaque page). Sources : mot-cle
     * declare (Hack The SEO, Rank Math, Yoast, SEOPress), puis requete principale importee de la
     * Search Console. Voir HTSFree_Search_Data::resolve_keyword().
     *
     * @param int $post_id Page.
     * @return string
     */
    public function get_focus_keyword( $post_id ) {
        if ( class_exists( 'HTSFree_Search_Data' ) ) {
            return HTSFree_Search_Data::reliable_keyword( $post_id );
        }
        foreach ( array( '_hts_focus_keyword', '_hts_api_keyword', 'rank_math_focus_keyword', '_yoast_wpseo_focuskw' ) as $hts_k ) {
            $kw = trim( (string) get_post_meta( $post_id, $hts_k, true ) );
            if ( '' !== $kw ) {
                return $kw;
            }
        }
        return '';
    }

    private function grade( $score ) {
        if ( $score >= 80 ) return 'A';
        if ( $score >= 60 ) return 'B';
        if ( $score >= 40 ) return 'C';
        return 'D';
    }

    /**
     * Get worst scored posts (public API for Decision Engine)
     */
    public function get_worst_scored( $limit = 10 ) {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only reporting query for the Decision Engine; the meta key is an internal constant and all user values are bound via $wpdb->prepare(). No core API returns this joined/sorted set, and the short-lived result makes row caching inapplicable.
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT pm.post_id, pm.meta_value as score, p.post_title
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
             WHERE pm.meta_key = %s
             AND p.post_status = 'publish'
             AND CAST(pm.meta_value AS UNSIGNED) < 50
             ORDER BY CAST(pm.meta_value AS UNSIGNED) ASC
             LIMIT %d",
            self::SCORE_META, $limit
        ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

}

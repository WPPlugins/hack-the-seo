<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Cannibalization Detector
 *
 * Détecte les paires de pages en cannibalisation SEO via 2 méthodes 100 % locales :
 * - Focus keywords identiques/proches (lit aussi les clés Rank Math / Yoast)
 * - Titres trop similaires (Jaccard)
 *
 * Calcule un score 0-100 par paire, regroupe les pages en conflit (Union-Find) et
 * recommande une action : fusionner, rediriger ou différencier. La DÉTECTION et la
 * RECOMMANDATION sont complètes ; l'EXÉCUTION automatique (301, fusion, canonical en
 * masse) reste manuelle : chacun applique la recommandation depuis WordPress.
 *
 * Aucun appel réseau, aucun embedding : tout le calcul se fait sur le serveur du site.
 *
 * @package    Hack_The_SEO
 */

if ( ! defined( 'WPINC' ) ) die;

class HTSFree_Cannibalization {

    /** Option key for stored pairs */
    const PAIRS_OPTION = 'htsfree_cannibal_pairs';

    /** Thresholds */
    const EMB_THRESHOLD_HIGH   = 0.90; // Cosine > this = strong cannibal
    const EMB_THRESHOLD_MEDIUM = 0.82; // Cosine > this = possible cannibal
    const JACCARD_THRESHOLD    = 0.65; // Title Jaccard > this = suspicious
    const SCORE_CRITICAL       = 80;
    const SCORE_WARNING        = 50;

    /**
     * VERSION DU BARÈME (v1.0.14).
     *
     * Le barème 1 était calibré pour une couche d'embeddings qui n'existe PAS dans cette
     * version : `cosine` valait toujours 0, donc une paire vue par une seule méthode
     * plafonnait à 35/100 et le seuil de regroupement (50) n'était jamais atteint. Résultat
     * observé : des paires détectées, zéro groupe affiché, un compteur « critique » figé à 0
     * puisque 80/100 était arithmétiquement hors d'atteinte.
     *
     * Le barème 2 note sur les DEUX preuves réellement disponibles en local (mot-clé cible
     * identique, similarité des titres). 50 et 80 y sont atteignables — voir
     * calculate_cannibal_score().
     *
     * Toute paire persistée porte le numéro du barème qui l'a notée : run_scan() refuse de
     * conserver un score produit par un barème périmé (pas de cohabitation silencieuse), et
     * get_pairs() expose `scores_stale` pour que l'écran ne présente jamais un vieux score
     * comme s'il venait du barème courant.
     */
    const SCORE_MODEL = 2;

    /** Option key for stored groups */
    const GROUPS_OPTION = 'htsfree_cannibal_groups';

    /** Groups with more pages than this will be split into sub-clusters */
    const SUBCLUSTER_THRESHOLD = 15;

    public function init() {
        add_action( 'wp_ajax_htsfree_cannibal_scan',         array( $this, 'ajax_scan' ) );
        add_action( 'wp_ajax_htsfree_cannibal_get_pairs',    array( $this, 'ajax_get_pairs' ) );
        add_action( 'wp_ajax_htsfree_cannibal_get_groups',   array( $this, 'ajax_get_groups' ) );
        add_action( 'wp_ajax_htsfree_cannibal_dismiss',      array( $this, 'ajax_dismiss' ) );
        add_action( 'wp_ajax_htsfree_cannibal_exclude_page', array( $this, 'ajax_exclude_page' ) );
    }

    /* =========================================================================
     * DETECTION — 2 couches locales (mots-clés + titres)
     * ====================================================================== */

    /**
     * Run full cannibalization scan.
     * Combines the 2 local detection methods, deduplicates, scores each pair.
     *
     * @return array [ pairs[], stats ]
     */
    public function run_scan() {
        $pairs = array();

        // v4.0.127 — ROBUSTESSE : chaque couche dans son propre try/catch. Si une couche échoue
        // (erreur transitoire sur des données réelles), le scan ne plante PLUS en entier — il
        // continue avec la couche restante (dégradation gracieuse) et journalise la vraie cause.
        // Tue le symptôme « Échec » opaque.

        // Couche 1 : mots-clés cibles
        $kw_pairs = array();
        try { $kw_pairs = $this->detect_by_keywords(); }
        catch ( \Throwable $e ) { if ( function_exists( 'htsfree_add_log' ) ) htsfree_add_log( 'Cannibalization: keywords layer skipped (non-blocking failure): ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(), 'warning', 'cannibalization' ); }
        foreach ( $kw_pairs as $p ) {
            $key = $this->pair_key( $p['post_a'], $p['post_b'] );
            if ( isset( $pairs[ $key ] ) ) {
                // Merge methods
                $pairs[ $key ]['methods'][] = 'keyword';
                $pairs[ $key ]['keyword_match'] = $p['keyword_match'] ?? '';
            } else {
                $pairs[ $key ] = $p;
            }
        }

        // Couche 2 : similarité des titres
        $title_pairs = array();
        try { $title_pairs = $this->detect_by_titles(); }
        catch ( \Throwable $e ) { if ( function_exists( 'htsfree_add_log' ) ) htsfree_add_log( 'Cannibalization: titles layer skipped (non-blocking failure): ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(), 'warning', 'cannibalization' ); }
        foreach ( $title_pairs as $p ) {
            $key = $this->pair_key( $p['post_a'], $p['post_b'] );
            if ( isset( $pairs[ $key ] ) ) {
                $pairs[ $key ]['methods'][] = 'title';
                $pairs[ $key ]['title_similarity'] = $p['title_similarity'] ?? 0;
            } else {
                $pairs[ $key ] = $p;
            }
        }

        // Score each pair
        foreach ( $pairs as &$pair ) {
            $pair['score']          = $this->calculate_cannibal_score( $pair );
            $pair['score_model']    = self::SCORE_MODEL;
            $pair['recommendation'] = $this->recommend_action( $pair );
        }
        unset( $pair );

        // ── MERGE with existing data ──
        // Strategy: keep ALL existing pairs, update re-detected ones, add new ones
        $existing = get_option( self::PAIRS_OPTION, array() );
        $existing_pairs = $existing['pairs'] ?? array();

        // Index existing by key.
        // v4.0.127 — ROBUSTESSE : purge des paires MORTES (page supprimée / non publiée) au
        // moment de la fusion. run_scan accumulait TOUTES les paires sans fin → le set grossit
        // (≈3446 sur hacktheseo) → chaque scan + build_groups plus lourd → timeouts. Une paire
        // vers une page non publiée n'est plus une cannibalisation : on la laisse tomber. Mémo statut.
        $existing_by_key = array();
        $hts_pub_memo = array();
        $hts_is_pub = function( $pid ) use ( &$hts_pub_memo ) {
            $pid = (int) $pid;
            if ( ! $pid ) return false;
            if ( ! isset( $hts_pub_memo[ $pid ] ) ) { $hts_pub_memo[ $pid ] = ( get_post_status( $pid ) === 'publish' ); }
            return $hts_pub_memo[ $pid ];
        };
        // Périmètre free : le scan free ne détecte que des articles/pages via mots-clés + titres.
        // Sur une install ayant connu le payant, l'option PARTAGÉE hts_cannibal_pairs contient des
        // paires « embeddings » (signal payant) portant sur des produits que le free ne sait ni
        // détecter, ni scorer, ni rafraîchir. En les conservant dans la fusion, le free affichait
        // des centaines de paires étrangères comme s'il les avait trouvées, sans jamais pouvoir les
        // mettre à jour ni les purger. On les écarte : une vraie cannibalisation article/page sera
        // ré-ajoutée proprement par l'overlay des détections fraîches ci-dessous.
        //
        // DEUX RÈGLES ABSOLUES, dans cet ordre :
        //
        //  1. Une paire que le scan COURANT vient de re-détecter est TOUJOURS indexée, quels que
        //     soient son périmètre et son barème d'origine. Sinon la boucle de recouvrement plus
        //     bas ne la retrouve pas et la réinsère comme paire NEUVE en 'active' : le « ce n'est
        //     pas un doublon » de l'utilisateur était effacé et la paire revenait à l'écran, en
        //     contradiction directe avec ce que l'écran lui promet (« dismissed permanently…
        //     even after a new scan »).
        //
        //  2. Une paire portant un STATUT UTILISATEUR (dismissed / redirected / merge_pending)
        //     n'est JAMAIS supprimée. C'est du travail humain, pas une donnée de scan : la 301
        //     a réellement été posée, le « ce n'est pas un doublon » a réellement été cliqué.
        //     Si son score vient d'un barème périmé, on NEUTRALISE le score (score et
        //     recommandation à null) au lieu de jeter la ligne. Sans cette règle, le tout
        //     premier scan après la mise à jour vidait ces paires (aucune ne porte encore
        //     `score_model`) et le compteur « Handled » de l'écran tombait d'autant — y compris
        //     via l'écran « Analyser mon site », qui déclenche ce scan sans jamais ouvrir
        //     l'écran concerné.
        //
        // Ne restent donc purgeables que les paires ACTIVES : mortes (page dépubliée), hors
        // périmètre, ou notées par un barème périmé et non re-détectées par ce scan.
        $hts_dropped_stale = 0;
        $hts_neutralized   = 0;
        $hts_user_statuses = array( 'dismissed', 'redirected', 'merge_pending' );
        foreach ( $existing_pairs as $ep ) {
            if ( ! $hts_is_pub( $ep['post_a'] ?? 0 ) || ! $hts_is_pub( $ep['post_b'] ?? 0 ) ) continue; // paire morte
            $ek       = $this->pair_key( $ep['post_a'] ?? 0, $ep['post_b'] ?? 0 );
            $curated  = in_array( (string) ( $ep['status'] ?? 'active' ), $hts_user_statuses, true );
            $detected = isset( $pairs[ $ek ] ); // re-détectée par CE scan

            if ( ! $detected && ! $curated ) {
                // Hors périmètre : type ≠ article/page, ou méthode que ce module ne produit pas.
                if ( ! $this->is_free_scope_pair( (array) $ep ) ) continue;
                // Barème périmé et non re-détectée : les deux détecteurs viennent de balayer le
                // corpus et ne l'ont pas retrouvée, son score n'est pas comparable aux autres.
                if ( (int) ( $ep['score_model'] ?? 0 ) !== self::SCORE_MODEL ) {
                    $hts_dropped_stale++;
                    continue;
                }
            } elseif ( ! $detected && $curated && (int) ( $ep['score_model'] ?? 0 ) !== self::SCORE_MODEL ) {
                // Travail utilisateur conservé, score périmé neutralisé (jamais affiché comme
                // s'il venait du barème courant ; ces paires ne sont de toute façon ni listées
                // ni regroupées tant qu'elles portent leur statut).
                $ep['score']          = null;
                $ep['recommendation'] = null;
                $ep['score_model']    = self::SCORE_MODEL;
                $hts_neutralized++;
            }

            $existing_by_key[ $ek ] = $ep;
        }

        // Build final set: start with all existing, then overlay new detections
        $final = $existing_by_key;

        foreach ( $pairs as $key => $new_pair ) {
            if ( isset( $final[ $key ] ) ) {
                $old = $final[ $key ];
                // Update detection data (score, methods, cosine) with fresh scan
                $new_pair['status']       = $old['status'] ?? 'active';
                $new_pair['action_taken'] = $old['action_taken'] ?? null;
                $final[ $key ] = $new_pair;
            } else {
                // Brand new pair
                $new_pair['status'] = 'active';
                $final[ $key ] = $new_pair;
            }
        }

        // Sort by score desc
        uasort( $final, function( $a, $b ) { return ( $b['score'] ?? 0 ) - ( $a['score'] ?? 0 ); } );

        // v3.61.0 (LOT 7 / CANNIBAL-1) — Source de temps UNIQUE pour pairs ET groups.
        // Avant : deux appels current_time() distincts (un pour pairs, un pour groups)
        // pouvaient diverger d'une seconde sur hôte mutualisé lent et casser la
        // cohérence "même scan". On capture l'horodatage une seule fois.
        $scanned_at = current_time( 'Y-m-d H:i:s' );

        // Store
        $result = array(
            'pairs'       => array_values( $final ),
            'total'       => count( $final ),
            'score_model' => self::SCORE_MODEL,
            'critical'   => count( array_filter( $final, function( $p ) { return ( $p['score'] ?? 0 ) >= self::SCORE_CRITICAL; } ) ),
            'warning'    => count( array_filter( $final, function( $p ) { return ( $p['score'] ?? 0 ) >= self::SCORE_WARNING && ( $p['score'] ?? 0 ) < self::SCORE_CRITICAL; } ) ),
            'scanned_at' => $scanned_at,
        );

        update_option( self::PAIRS_OPTION, $result, false );

        // ── BUILD GROUPS (Union-Find clustering) ──
        $groups = $this->build_groups( array_values( $final ) );
        $groups_data = array(
            'groups'       => $groups,
            'total_groups' => count( $groups ),
            'total_pages'  => array_sum( array_column( $groups, 'page_count' ) ),
            'scanned_at'   => $scanned_at,
            'score_model'  => self::SCORE_MODEL,
        );
        update_option( self::GROUPS_OPTION, $groups_data, false );

        if ( function_exists( 'htsfree_add_log' ) ) {
            $new_count = count( $pairs ) - count( array_intersect_key( $pairs, $existing_by_key ) );
            htsfree_add_log(
                sprintf( 'Scan cannibalisation : %d paire(s) total (%d nouvelles, %d critiques, %d attention) → %d groupe(s)',
                    $result['total'], max( 0, $new_count ), $result['critical'], $result['warning'], count( $groups ) ),
                $result['critical'] > 0 ? 'warning' : 'success', 'cannibalization'
            );
            if ( $hts_dropped_stale > 0 ) {
                htsfree_add_log(
                    sprintf( 'Scan cannibalisation : %d paire(s) active(s) notee(s) par un bareme precedent et non re-detectee(s) ont ete retirees (bareme courant : %d).', $hts_dropped_stale, self::SCORE_MODEL ),
                    'info', 'cannibalization'
                );
            }
            if ( $hts_neutralized > 0 ) {
                htsfree_add_log(
                    sprintf( 'Scan cannibalisation : %d paire(s) deja traitee(s) (ignoree / redirigee) ont ete CONSERVEES ; leur score, issu du bareme precedent, a ete neutralise.', $hts_neutralized ),
                    'info', 'cannibalization'
                );
            }
        }

        return $result;
    }

    /**
     * Couche 1 : détection par mots-clés cibles identiques / recouvrants.
     * Two published pages targeting the same keyword = cannibal.
     */
    public function detect_by_keywords() {
        $pairs = array();

        // Collect all focus keywords
        $posts = get_posts( array(
            'post_type'      => array( 'post', 'page' ),
            'post_status'    => 'publish',
            'posts_per_page' => 500,
        ) );

        $is_multilingual = $this->is_multilingual();

        $kw_map = array(); // keyword => [ post_ids ]
        foreach ( $posts as $p ) {
            $kw = get_post_meta( $p->ID, '_hts_focus_keyword', true );
            // v1.1.18 : Rank Math range plusieurs mots-cles separes par des virgules ; le premier est
            // le principal. Compare en bloc, « seo, seo local » ne rejoignait jamais « seo ».
            if ( ! $kw ) $kw = trim( (string) strtok( (string) get_post_meta( $p->ID, 'rank_math_focus_keyword', true ), ',' ) );
            if ( ! $kw ) $kw = get_post_meta( $p->ID, '_yoast_wpseo_focuskw', true );
            if ( empty( $kw ) ) continue;

            $normalized = mb_strtolower( trim( $kw ) );
            // On multilingue, grouper par langue+keyword pour ne pas mélanger.
            // v3.64.15 : si la langue est inconnue ('') on EXCLUT le post du regroupement
            // par keyword (impossible de garantir la même langue → on ne risque pas un
            // pairing cross-langue via un préfixe vide commun).
            if ( $is_multilingual ) {
                $lang = $this->post_lang( $p->ID );
                if ( $lang === '' ) continue;
                $normalized = $lang . ':' . $normalized;
            }
            $kw_map[ $normalized ][] = $p->ID;
        }

        // Find duplicates
        foreach ( $kw_map as $kw => $pids ) {
            if ( count( $pids ) < 2 ) continue;

            // Nettoyer le préfixe langue pour le display
            $display_kw = $is_multilingual ? preg_replace( '/^[a-z]{2}:/', '', $kw ) : $kw;

            // Generate pairs for all combinations
            for ( $i = 0; $i < count( $pids ); $i++ ) {
                for ( $j = $i + 1; $j < count( $pids ); $j++ ) {
                    // v3.64.15 : garde-fou final (traductions explicites, etc.).
                    if ( $is_multilingual && ! $this->same_language( $pids[ $i ], $pids[ $j ] ) ) continue;

                    $pairs[] = array(
                        'post_a'          => $pids[ $i ],
                        'post_b'          => $pids[ $j ],
                        'title_a'         => get_the_title( $pids[ $i ] ),
                        'title_b'         => get_the_title( $pids[ $j ] ),
                        'url_a'           => get_permalink( $pids[ $i ] ),
                        'url_b'           => get_permalink( $pids[ $j ] ),
                        'cosine'          => 0,
                        'methods'         => array( 'keyword' ),
                        'keyword_match'   => $display_kw,
                        'title_similarity' => 0,
                    );
                }
            }
        }

        return $pairs;
    }

    /**
     * Couche 2 : détection par similarité des titres (indice de Jaccard).
     * Titles that share too many words = likely cannibal.
     */
    public function detect_by_titles() {
        $pairs = array();

        $posts = get_posts( array(
            'post_type'      => array( 'post', 'page' ),
            'post_status'    => 'publish',
            'posts_per_page' => 500,
        ) );

        $is_multilingual = $this->is_multilingual();

        // Pre-load languages to avoid N² calls to get_post_language() (warms our cache).
        if ( $is_multilingual ) {
            foreach ( $posts as $p ) {
                $this->post_lang( $p->ID );
            }
        }

        $count = count( $posts );
        for ( $i = 0; $i < $count; $i++ ) {
            $words_a = $this->title_words( $posts[ $i ]->post_title );
            if ( count( $words_a ) < 3 ) continue; // Skip very short titles

            for ( $j = $i + 1; $j < $count; $j++ ) {
                // Skip cross-language pairs (a translation is NEVER a cannibal).
                // v3.64.15 : refuse aussi langue inconnue et paires de traductions.
                if ( $is_multilingual && ! $this->same_language( $posts[ $i ]->ID, $posts[ $j ]->ID ) ) continue;

                $words_b = $this->title_words( $posts[ $j ]->post_title );
                if ( count( $words_b ) < 3 ) continue;

                $sim = $this->jaccard( $words_a, $words_b );
                if ( $sim >= self::JACCARD_THRESHOLD ) {
                    $pairs[] = array(
                        'post_a'          => $posts[ $i ]->ID,
                        'post_b'          => $posts[ $j ]->ID,
                        'title_a'         => $posts[ $i ]->post_title,
                        'title_b'         => $posts[ $j ]->post_title,
                        'url_a'           => get_permalink( $posts[ $i ]->ID ),
                        'url_b'           => get_permalink( $posts[ $j ]->ID ),
                        'cosine'          => 0,
                        'methods'         => array( 'title' ),
                        'keyword_match'   => '',
                        'title_similarity' => round( $sim, 3 ),
                    );
                }
            }
        }

        return $pairs;
    }

    /* =========================================================================
     * SCORING
     * ====================================================================== */

    /**
     * Calculate cannibal score 0-100 for a pair — BARÈME 2 (cf. self::SCORE_MODEL).
     *
     * Noté sur les deux preuves réellement produites en local :
     *
     *   Preuve A — mot-clé cible identique déclaré sur les deux pages ......... 65 pts
     *              (le propriétaire du site a lui-même déclaré la même cible :
     *               c'est le signal le plus direct dont on dispose)
     *   Preuve B — titres similaires (Jaccard >= JACCARD_THRESHOLD) ..... 45 à 75 pts
     *              45 au seuil de détection (0.65), 75 pour des titres identiques
     *
     * Combinaison : preuve la plus forte à 100 %, seconde preuve à 35 % (confirmation
     * croisée). Deux preuves qui se recoupent valent plus qu'une seule, sans que la somme
     * sature bêtement à 100.
     *
     * Puis la divergence de contenu retire jusqu'à 15 points (deux pages qui visent le
     * même mot-clé mais traitent des sujets réellement différents sont présentées comme un
     * risque plus faible). Notes RÉELLES, pénalité de contenu comprise :
     *
     *   mot-clé seul ................................. 50 à 65  (toujours « à surveiller »)
     *   titres seuls ................................. 30 à 75
     *   mot-clé + titres à 0.65 ...................... 66 à 81
     *   mot-clé + titres à 0.90 ...................... 73 à 88
     *   mot-clé + titres identiques .................. 76 à 91
     *
     * Preuve A vaut 65 et non 55 pour une raison mesurée : la pénalité de contenu vaut
     * presque toujours 8 à 15 sur des articles réels (deux pages distinctes n'ont jamais
     * exactement les mêmes H2). À 55, la paire « deux pages déclarent le MÊME mot-clé
     * cible » — le cas emblématique de la cannibalisation — retombait à 40-47, donc SOUS
     * SCORE_WARNING : elle n'était ni regroupée ni signalée, et l'écran la qualifiait de
     * « risque faible ». À 65, elle reste dans la bande 50-65 quelle que soit la pénalité :
     * toujours visible, jamais « critique » à elle seule.
     *
     * SCORE_CRITICAL (80) exige donc la DOUBLE preuve (même mot-clé cible ET titres
     * proches) : ni la preuve mot-clé (65 max) ni la preuve titres (75 max) ne l'atteint
     * seule. C'est assumé — un seul signal local ne suffit pas à déclarer une fusion.
     *
     * `cosine` reste lu pour rester compatible avec une paire produite par une couche
     * embeddings externe, mais il vaut 0 dans cette version : il n'est plus la condition
     * qui rend un score élevé atteignable.
     *
     * @param array $pair
     * @return int Score 0-100
     */
    public function calculate_cannibal_score( array $pair ) {
        $methods = (array) ( $pair['methods'] ?? array() );

        // ── Preuve A : mot-clé cible identique ──
        $kw_points = ! empty( $pair['keyword_match'] ) ? 65 : 0;

        // ── Preuve B : similarité des titres ──
        $title_points = 0;
        $title_sim    = (float) ( $pair['title_similarity'] ?? 0 );
        if ( $title_sim >= self::JACCARD_THRESHOLD ) {
            $span         = max( 0.01, 1 - self::JACCARD_THRESHOLD );
            $title_points = 45 + (int) round( 30 * min( 1, ( $title_sim - self::JACCARD_THRESHOLD ) / $span ) );
        } elseif ( in_array( 'title', $methods, true ) ) {
            // Paire détectée par la couche titres mais dont la similarité n'a pas été
            // persistée (donnée héritée) : on lui accorde le plancher de la preuve.
            $title_points = 45;
        }

        // ── Preuve C (optionnelle) : cosinus d'embeddings, absent de cette version ──
        $cosine        = (float) ( $pair['cosine'] ?? 0 );
        $cosine_points = 0;
        if ( $cosine >= self::EMB_THRESHOLD_HIGH ) {
            $cosine_points = 75;
        } elseif ( $cosine >= self::EMB_THRESHOLD_MEDIUM ) {
            $cosine_points = 45 + (int) round( 30 * ( $cosine - self::EMB_THRESHOLD_MEDIUM ) / ( self::EMB_THRESHOLD_HIGH - self::EMB_THRESHOLD_MEDIUM ) );
        }

        $evidence = array( $kw_points, $title_points, $cosine_points );
        rsort( $evidence, SORT_NUMERIC );

        // Preuve principale à 100 %, chaque preuve corroborante à 35 %.
        $score = (int) $evidence[0]
            + (int) round( 0.35 * (int) $evidence[1] )
            + (int) round( 0.35 * (int) $evidence[2] );

        // ── Divergence de contenu (jusqu'à -15) ──
        // Deux pages qui partagent un mot-clé mais dont les H2 et le vocabulaire diffèrent
        // visent probablement des intentions différentes → on abaisse le score.
        $content_divergence = $this->compute_content_divergence( $pair['post_a'] ?? 0, $pair['post_b'] ?? 0 );

        if ( null === $content_divergence ) {
            // CONTENU NON MESURABLE (au moins une des deux pages a un post_content vide :
            // constructeur de page, page de template, contenu stocké ailleurs). « Non mesuré »
            // n'est PAS « intention identique » : rendre 0 ici donnait la note MAXIMALE à la
            // paire dont on ne sait justement rien, qui passait devant toutes les paires
            // réellement comparées et se voyait recommander une FUSION. On applique la
            // pénalité médiane et on plafonne sous le seuil critique : jamais de « fusionner »
            // sur deux pages dont le contenu n'a pas pu être comparé.
            $score = min( $score - 8, self::SCORE_CRITICAL - 1 );
        } elseif ( $content_divergence > 0 ) {
            $score -= $content_divergence;
        }

        return min( 100, max( 0, $score ) );
    }

    /**
     * Compute content divergence between two posts.
     * Compares H2 headings + top keywords to determine if pages target different intents.
     *
     * @return int|null Reduction points (0 = identical intent, up to 15 = very different),
     *                  ou NULL quand la comparaison est IMPOSSIBLE (au moins un des deux
     *                  post_content est vide). Ne jamais confondre les deux : 0 signifie
     *                  « comparé, et les deux pages se recouvrent », null signifie
     *                  « rien à comparer ». C'est à l'appelant de décider quoi en faire.
     */
    private function compute_content_divergence( $post_a, $post_b ) {
        $content_a = (string) get_post_field( 'post_content', $post_a );
        $content_b = (string) get_post_field( 'post_content', $post_b );
        if ( '' === trim( $content_a ) || '' === trim( $content_b ) ) return null;

        // Extract H2s
        preg_match_all( '/<h2[^>]*>(.*?)<\/h2>/si', $content_a, $h2a );
        preg_match_all( '/<h2[^>]*>(.*?)<\/h2>/si', $content_b, $h2b );
        $h2_words_a = $this->extract_words( implode( ' ', $h2a[1] ?? array() ) );
        $h2_words_b = $this->extract_words( implode( ' ', $h2b[1] ?? array() ) );

        // H2 Jaccard overlap
        $h2_overlap = 0;
        if ( ! empty( $h2_words_a ) && ! empty( $h2_words_b ) ) {
            $inter = count( array_intersect( $h2_words_a, $h2_words_b ) );
            $union = count( array_unique( array_merge( $h2_words_a, $h2_words_b ) ) );
            $h2_overlap = $union > 0 ? $inter / $union : 0;
        }

        // Content top keywords overlap (first 2000 chars)
        $text_a = $this->extract_words( mb_substr( wp_strip_all_tags( $content_a ), 0, 2000 ) );
        $text_b = $this->extract_words( mb_substr( wp_strip_all_tags( $content_b ), 0, 2000 ) );
        $content_overlap = 0;
        if ( ! empty( $text_a ) && ! empty( $text_b ) ) {
            // Use top 30 most frequent words
            $freq_a = array_count_values( $text_a );
            $freq_b = array_count_values( $text_b );
            arsort( $freq_a ); arsort( $freq_b );
            $top_a = array_keys( array_slice( $freq_a, 0, 30 ) );
            $top_b = array_keys( array_slice( $freq_b, 0, 30 ) );
            $inter = count( array_intersect( $top_a, $top_b ) );
            $content_overlap = $inter / 30;
        }

        // Combined divergence: low H2 overlap + low content overlap = different intent
        $avg_overlap = ( $h2_overlap + $content_overlap ) / 2;

        // Barème 2 : la pénalité est ramenée à 15 points maximum (elle allait jusqu'à 25).
        // Mesurée sur des articles réels, cette pénalité est presque toujours non nulle (deux
        // pages distinctes n'ont jamais exactement les mêmes H2) : à -25 elle annulait à elle
        // seule la preuve « même mot-clé cible » et renvoyait sous le seuil de regroupement des
        // paires pourtant réelles. Elle reste ce qui distingue « même cible, même sujet » de
        // « même cible, sujets différents », sans plus pouvoir effacer la détection.
        // Échelle : 0.40 de recouvrement et plus = 0 ; 0.20 = -8 ; 0.00 = -15.
        if ( $avg_overlap >= 0.40 ) return 0;
        if ( $avg_overlap >= 0.20 ) return (int) round( 8 * ( 0.40 - $avg_overlap ) / 0.20 );
        return 8 + (int) round( 7 * ( 0.20 - $avg_overlap ) / 0.20 );
    }

    /**
     * Extract meaningful words from text (strip stopwords, short words).
     */
    private function extract_words( $text ) {
        // Meme raison que dans title_words() : wp_strip_all_tags() retire les balises mais pas
        // les entites, et le decoupage sur la ponctuation transforme ensuite &nbsp; en jeton
        // « nbsp » et &eacute; en « eacute ». Decodage avant nettoyage, une seule fois.
        $text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = mb_strtolower( wp_strip_all_tags( $text ) );
        $words = preg_split( '/[\s\p{P}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
        $stopwords = array( 'le', 'la', 'les', 'de', 'du', 'des', 'un', 'une', 'et', 'en', 'à', 'a', 'au', 'aux', 'pour', 'par', 'sur', 'dans', 'avec', 'qui', 'que', 'ce', 'est', 'son', 'sa', 'ses', 'il', 'elle', 'nous', 'vous', 'ils', 'elles', 'pas', 'ne', 'se', 'ou', 'mais', 'the', 'and', 'or', 'is', 'to', 'of', 'in', 'for', 'on', 'it', 'this', 'that', 'are', 'was', 'be', 'has', 'have', 'not', 'your', 'our', 'their', 'plus', 'aussi', 'très', 'bien', 'peut', 'être', 'fait', 'comme', 'tout', 'même', 'cette', 'ces', 'nos', 'vos' );
        return array_values( array_filter( $words, function( $w ) use ( $stopwords ) {
            return mb_strlen( $w ) >= 3 && ! in_array( $w, $stopwords, true );
        } ) );
    }

    /**
     * Libellé client court d'une action recommandée.
     *
     * @param string $action merge|redirect|differentiate|keep
     * @return string
     */
    private function action_label( $action ) {
        switch ( $action ) {
            case 'merge':
                return __( 'Merge', 'hack-the-seo' );
            case 'redirect':
                return __( 'Redirect', 'hack-the-seo' );
            case 'differentiate':
                return __( 'Differentiate', 'hack-the-seo' );
        }
        return __( 'Keep both', 'hack-the-seo' );
    }

    /**
     * Recommend action based on pair analysis.
     *
     * @param array $pair
     * @return array { action, label, reason, winner, loser }
     */
    private function recommend_action( array $pair ) {
        $score  = $pair['score'] ?? 0;
        $cosine = $pair['cosine'] ?? 0;

        // Get GSC performance for each page
        $perf_a = $this->get_page_performance( $pair['post_a'] );
        $perf_b = $this->get_page_performance( $pair['post_b'] );

        // If one page clearly outperforms, recommend redirect the weaker
        if ( $perf_a && $perf_b ) {
            $score_a = ( $perf_a['clicks'] ?? 0 ) * 2 + ( $perf_a['impressions'] ?? 0 );
            $score_b = ( $perf_b['clicks'] ?? 0 ) * 2 + ( $perf_b['impressions'] ?? 0 );

            if ( $score_a > $score_b * 3 && $score >= self::SCORE_WARNING ) {
                return array(
                    'action'  => 'redirect',
                    'label'   => $this->action_label( 'redirect' ),
                    'reason'  => sprintf(
                        /* translators: 1: clicks on page A, 2: clicks on page B. */
                        __( 'Page A performs clearly better (%1$d clicks vs %2$d). Redirect B to A.', 'hack-the-seo' ),
                        $perf_a['clicks'] ?? 0, $perf_b['clicks'] ?? 0
                    ),
                    'winner'  => $pair['post_a'],
                    'loser'   => $pair['post_b'],
                );
            }

            if ( $score_b > $score_a * 3 && $score >= self::SCORE_WARNING ) {
                return array(
                    'action'  => 'redirect',
                    'label'   => $this->action_label( 'redirect' ),
                    'reason'  => sprintf(
                        /* translators: 1: clicks on page B, 2: clicks on page A. */
                        __( 'Page B performs clearly better (%1$d clicks vs %2$d). Redirect A to B.', 'hack-the-seo' ),
                        $perf_b['clicks'] ?? 0, $perf_a['clicks'] ?? 0
                    ),
                    'winner'  => $pair['post_b'],
                    'loser'   => $pair['post_a'],
                );
            }
        }

        // Score élevé + preuve forte = candidat à la fusion.
        //
        // Avant : la condition exigeait `cosine >= 0.90`, or le cosinus vaut TOUJOURS 0 dans
        // cette version (pas de couche embeddings) → la branche « fusionner » était morte et
        // aucune paire ne pouvait jamais être recommandée à la fusion. On accepte désormais la
        // preuve locale équivalente : même mot-clé cible ET titres similaires, les deux
        // détecteurs concordants. Le cosinus reste accepté pour une paire d'origine externe.
        $strong_local_evidence = ! empty( $pair['keyword_match'] )
            && (float) ( $pair['title_similarity'] ?? 0 ) >= self::JACCARD_THRESHOLD;
        if ( $score >= self::SCORE_CRITICAL && ( $strong_local_evidence || $cosine >= self::EMB_THRESHOLD_HIGH ) ) {
            return array(
                'action' => 'merge',
                'label'  => $this->action_label( 'merge' ),
                'reason' => __( 'Very similar content. Merge the two articles into a single, more complete one.', 'hack-the-seo' ),
                'winner' => ( $perf_a && $perf_b && ( $perf_a['clicks'] ?? 0 ) >= ( $perf_b['clicks'] ?? 0 ) )
                    ? $pair['post_a'] : $pair['post_b'],
                'loser'  => ( $perf_a && $perf_b && ( $perf_a['clicks'] ?? 0 ) >= ( $perf_b['clicks'] ?? 0 ) )
                    ? $pair['post_b'] : $pair['post_a'],
            );
        }

        // Medium score = differentiate
        if ( $score >= self::SCORE_WARNING ) {
            return array(
                'action' => 'differentiate',
                'label'  => $this->action_label( 'differentiate' ),
                'reason' => __( 'These pages target close topics. Differentiate them by clarifying each one\'s unique angle.', 'hack-the-seo' ),
                'winner' => null,
                'loser'  => null,
            );
        }

        // Low score = keep both
        return array(
            'action' => 'keep',
            'label'  => $this->action_label( 'keep' ),
            'reason' => __( 'Low risk. The pages are sufficiently differentiated.', 'hack-the-seo' ),
            'winner' => null,
            'loser'  => null,
        );
    }

    /* =========================================================================
     * GROUPING — Union-Find + Cluster Builder
     * ====================================================================== */

    /**
     * Build cannibalization groups from pairs using Union-Find.
     *
     * Instead of showing 190 individual pairs for 20 "ai writer" pages,
     * groups them into a single actionable cluster:
     * "ai writer — 22 pages se cannibalisent → garder 1, traiter 21"
     *
     * @param array $pairs  All detected pairs
     * @return array Groups with pages, stats, and pillar recommendation
     */
    /**
     * v4.0.130 — ID de groupe STABLE (déterministe), dérivé des post_ids MEMBRES triés, et non
     * de la position du scan. Avant : `group_0/1/2…` repositionnés à CHAQUE rebuild (scan/action)
     * → l'onglet ouvert envoyait un id périmé → « Groupe introuvable » (Ignorer/Changer pilier).
     * Maintenant : un même ensemble de pages = TOUJOURS le même id → un onglet périmé matche encore.
     *
     * @param array $pages
     * @return string
     */
    private function stable_group_id( $pages ) {
        $ids = array();
        foreach ( (array) $pages as $pg ) {
            $pid = (int) ( isset( $pg['post_id'] ) ? $pg['post_id'] : 0 );
            if ( $pid ) { $ids[] = $pid; }
        }
        sort( $ids, SORT_NUMERIC );
        return 'group_' . substr( md5( implode( '-', $ids ) ), 0, 12 );
    }

    public function build_groups( array $pairs ) {
        if ( empty( $pairs ) ) return array();

        // ── Step 1: Union-Find to build connected components ──
        $parent = array();
        $rank   = array();

        // Initialize: each post_id is its own parent
        foreach ( $pairs as $pair ) {
            $a = (int) $pair['post_a'];
            $b = (int) $pair['post_b'];
            if ( ! isset( $parent[ $a ] ) ) { $parent[ $a ] = $a; $rank[ $a ] = 0; }
            if ( ! isset( $parent[ $b ] ) ) { $parent[ $b ] = $b; $rank[ $b ] = 0; }
        }

        // Only union pairs with score >= WARNING (skip noise)
        $is_multilingual = $this->is_multilingual();
        foreach ( $pairs as $pair ) {
            $score = $pair['score'] ?? 0;
            if ( $score < self::SCORE_WARNING ) continue;
            if ( in_array( $pair['status'] ?? '', array( 'dismissed', 'redirected' ), true ) ) continue;

            // v3.64.15 (launch-blocker) — FINAL LANGUAGE GATE.
            // A translation is NEVER a cannibal. Even if a pair entered via the
            // 3 detectors, $pairs here is the MERGED set (run_scan overlays new
            // detections on top of ALL pairs persisted in PAIRS_OPTION). Legacy
            // pairs created BEFORE the per-detector language filter existed are
            // still present and would otherwise be unioned, producing mixed
            // EN/FR clusters (e.g. the live "ai writer" group that proposed
            // redirecting FR pages to an EN pillar). We re-check language HERE so
            // it is impossible to cluster two pages of different languages,
            // regardless of how the pair got into the set.
            if ( $is_multilingual && ! $this->same_language( (int) $pair['post_a'], (int) $pair['post_b'] ) ) continue;

            // v4.0.124 — FILET ÉLIGIBILITÉ au scan : une page déjà redirigée (301 active) ou une
            // page d'événement (série de sessions ≠ doublons) n'entre JAMAIS dans un groupe.
            if ( ! $this->is_cannibal_eligible( (int) $pair['post_a'] ) || ! $this->is_cannibal_eligible( (int) $pair['post_b'] ) ) continue;

            $this->uf_union( $parent, $rank, (int) $pair['post_a'], (int) $pair['post_b'] );
        }

        // ── Step 2: Collect components ──
        $components = array(); // root => [ post_ids ]
        foreach ( array_keys( $parent ) as $pid ) {
            $root = $this->uf_find( $parent, $pid );
            $components[ $root ][] = $pid;
        }

        // Filter: only groups with 2+ pages are interesting
        $components = array_filter( $components, function( $members ) {
            return count( $members ) >= 2;
        } );

        if ( empty( $components ) ) return array();

        // ── Step 3: Enrich each group ──
        // Index pairs by post for fast lookup
        $pairs_by_post = array();
        foreach ( $pairs as $pair ) {
            $pairs_by_post[ (int) $pair['post_a'] ][] = $pair;
            $pairs_by_post[ (int) $pair['post_b'] ][] = $pair;
        }

        $groups = array();
        $group_idx = 0;

        foreach ( $components as $root => $member_ids ) {
            $member_ids = array_unique( $member_ids );
            sort( $member_ids );

            // Collect all pairs within this group
            $group_pairs = array();
            $member_set = array_flip( $member_ids );
            $seen_pairs = array();
            foreach ( $member_ids as $pid ) {
                foreach ( ( $pairs_by_post[ $pid ] ?? array() ) as $pair ) {
                    $pkey = $this->pair_key( $pair['post_a'], $pair['post_b'] );
                    if ( isset( $seen_pairs[ $pkey ] ) ) continue;
                    // Only include pairs where both posts are in this group
                    if ( isset( $member_set[ (int) $pair['post_a'] ] ) && isset( $member_set[ (int) $pair['post_b'] ] ) ) {
                        $group_pairs[ $pkey ] = $pair;
                        $seen_pairs[ $pkey ] = true;
                    }
                }
            }

            // Compute group stats
            $scores = array_column( $group_pairs, 'score' );
            $avg_score = ! empty( $scores ) ? round( array_sum( $scores ) / count( $scores ) ) : 0;
            $max_score = ! empty( $scores ) ? max( $scores ) : 0;

            // Find common keyword(s) across pairs
            $kw_freq = array();
            foreach ( $group_pairs as $gp ) {
                $kw = $gp['keyword_match'] ?? '';
                if ( ! empty( $kw ) ) {
                    $kw_freq[ $kw ] = ( $kw_freq[ $kw ] ?? 0 ) + 1;
                }
            }
            arsort( $kw_freq );
            $common_keywords = array_keys( $kw_freq );
            $primary_keyword = ! empty( $common_keywords ) ? $common_keywords[0] : '';

            // If no keyword match, try to find common words in titles
            if ( empty( $primary_keyword ) ) {
                $primary_keyword = $this->find_common_title_theme( $member_ids );
            }

            // Build page details with enriched pillar signals.
            // v3.32.29 Bug 5 (edge case dismiss) : si un membre est supprimé entre scan et
            // clic (get_post → null), on garde un stub minimal avec post_id pour que le
            // dismiss handler puisse marquer correctement TOUTES les paires du groupe
            // (sinon les paires impliquant le post supprimé restaient 'active' → groupe
            // reformé au rebuild). Le stub est marqué status='deleted' pour la traçabilité.
            $pages = array();
            foreach ( $member_ids as $pid ) {
                $post = get_post( $pid );
                if ( ! $post ) {
                    $pages[] = array(
                        'post_id'        => (int) $pid,
                        /* translators: %d: the deleted post ID. */
                        'title'          => sprintf( __( '(Deleted page #%d)', 'hack-the-seo' ), (int) $pid ),
                        'url'            => '',
                        'clicks'         => null,
                        'impressions'    => null,
                        'avg_position'   => null,
                        'has_gsc'        => false,
                        'content_length' => 0,
                        'in_links'       => 0,
                        'date'           => '',
                        'status'         => 'deleted',
                        'protected'      => false,
                        'pillar_score'   => 0,
                    );
                    continue;
                }

                // Pas de table GSC (cas du gratuit) → get_page_performance() renvoie
                // null. On laisse alors clicks/impressions/position à NULL : un 0
                // serait une donnée FABRIQUÉE, affichée comme une mesure et lue par
                // generate_group_advice() pour recommander des 301 destructrices sur
                // des pages dont le trafic est en réalité INCONNU. has_gsc porte la
                // distinction « mesuré à zéro » vs « jamais mesuré ».
                $perf = $this->get_page_performance( $pid );
                $pages[] = array(
                    'post_id'        => $pid,
                    'title'          => get_the_title( $pid ),
                    'url'            => get_permalink( $pid ),
                    'clicks'         => ( null === $perf ) ? null : (int) ( $perf['clicks'] ?? 0 ),
                    'impressions'    => ( null === $perf ) ? null : (int) ( $perf['impressions'] ?? 0 ),
                    'avg_position'   => ( null === $perf ) ? null : round( (float) ( $perf['avg_position'] ?? 0 ), 1 ),
                    'has_gsc'        => ( null !== $perf ),
                    'content_length' => mb_strlen( $post->post_content ?? '' ),
                    'in_links'       => $this->get_internal_links_in( $pid ),
                    'date'           => $post->post_date,
                    'status'         => $post->post_status,
                    'protected'      => $this->is_navigational_page( $pid ), // v4.0.128 — page importante : visible mais jamais redirigée
                    'pillar_score'   => 0, // Will be calculated below
                );
            }

            // Calculate pillar score for each page (relative to group)
            foreach ( $pages as &$pg ) {
                $pg['pillar_score'] = $this->calculate_pillar_score( $pg, $pages );
            }
            unset( $pg );

            // Sort pages by pillar_score desc (enriched multi-signal ranking)
            usort( $pages, function( $a, $b ) {
                return $b['pillar_score'] - $a['pillar_score'];
            } );

            // Pillar = highest pillar_score page
            $pillar_id = ! empty( $pages ) ? $pages[0]['post_id'] : $member_ids[0];

            // Severity
            $severity = 'ok';
            if ( $max_score >= self::SCORE_CRITICAL ) $severity = 'critical';
            elseif ( $max_score >= self::SCORE_WARNING ) $severity = 'warning';

            $groups[] = array(
                'id'               => $this->stable_group_id( $pages ), // v4.0.130 — id stable (contenu, pas position)
                'keyword'          => $primary_keyword,
                'common_keywords'  => array_slice( $common_keywords, 0, 5 ),
                'pages'            => $pages,
                'page_count'       => count( $pages ),
                'pairs_count'      => count( $group_pairs ),
                'avg_score'        => $avg_score,
                'max_score'        => $max_score,
                'severity'         => $severity,
                'pillar_id'        => $pillar_id,
                'pillar_title'     => get_the_title( $pillar_id ),
                'advice'           => '', // Will be filled below
            );

            $group_idx++;
        }

        // ── Step 4: Sub-cluster large groups ──
        $split_groups = array();
        foreach ( $groups as $g ) {
            if ( $g['page_count'] > self::SUBCLUSTER_THRESHOLD ) {
                $subs = $this->split_large_group( $g, $pairs_by_post );
                foreach ( $subs as $sub ) {
                    $sub['id'] = $this->stable_group_id( isset( $sub['pages'] ) ? $sub['pages'] : array() ); // v4.0.130 — id stable
                    $group_idx++;
                    $split_groups[] = $sub;
                }
            } else {
                $split_groups[] = $g;
            }
        }
        $groups = $split_groups;

        // ── Step 5: Generate actionable advice for each group ──
        foreach ( $groups as &$g ) {
            $g['advice'] = $this->generate_group_advice( $g );
        }
        unset( $g );

        // Sort groups: critical first, then by page_count desc
        usort( $groups, function( $a, $b ) {
            $sev_order = array( 'critical' => 0, 'warning' => 1, 'ok' => 2 );
            $sa = $sev_order[ $a['severity'] ] ?? 2;
            $sb = $sev_order[ $b['severity'] ] ?? 2;
            if ( $sa !== $sb ) return $sa - $sb;
            return $b['page_count'] - $a['page_count'];
        } );

        return $groups;
    }

    /**
     * Find common theme from titles when no keyword match exists.
     */
    private function find_common_title_theme( array $post_ids ) {
        $all_words = array();
        foreach ( $post_ids as $pid ) {
            $words = $this->title_words( get_the_title( $pid ) );
            foreach ( $words as $w ) {
                $all_words[ $w ] = ( $all_words[ $w ] ?? 0 ) + 1;
            }
        }

        // Words that appear in >50% of titles
        $threshold = count( $post_ids ) * 0.5;
        $common = array_filter( $all_words, function( $count ) use ( $threshold ) {
            return $count >= $threshold;
        } );

        arsort( $common );
        $top = array_slice( array_keys( $common ), 0, 3 );
        return ! empty( $top ) ? implode( ' ', $top ) : __( '(common theme)', 'hack-the-seo' );
    }

    /**
     * Split a large group into thematic sub-clusters using title word similarity.
     *
     * For groups > SUBCLUSTER_THRESHOLD pages, re-clusters by Jaccard similarity
     * on title words with a higher threshold (0.30) to create tighter sub-groups.
     *
     * @param array $group       The original group data
     * @param array $pairs_by_post  Pairs indexed by post_id
     * @return array Sub-groups (same structure as a group)
     */
    private function split_large_group( array $group, array $pairs_by_post ) {
        $pages = $group['pages'] ?? array();
        if ( count( $pages ) <= self::SUBCLUSTER_THRESHOLD ) {
            return array( $group );
        }

        // Build title-word vectors for each page
        $page_words = array();
        foreach ( $pages as $pg ) {
            $page_words[ $pg['post_id'] ] = $this->title_words( $pg['title'] ?? '' );
        }

        // Greedy clustering: assign each page to the most similar existing cluster
        $clusters = array(); // [ [ 'centroid_words' => [...], 'all_words' => [...], 'pids' => [...] ] ]

        foreach ( $pages as $pg ) {
            $pid = $pg['post_id'];
            $words = $page_words[ $pid ] ?? array();
            if ( empty( $words ) ) {
                if ( empty( $clusters ) ) {
                    $clusters[] = array( 'centroid_words' => $words, 'all_words' => array(), 'pids' => array( $pid ) );
                } else {
                    $clusters[0]['pids'][] = $pid;
                }
                continue;
            }

            $best_idx = -1;
            $best_sim = 0;

            foreach ( $clusters as $idx => $cl ) {
                $sim = $this->jaccard( $words, $cl['centroid_words'] );
                if ( $sim > $best_sim ) {
                    $best_sim = $sim;
                    $best_idx = $idx;
                }
            }

            if ( $best_sim >= 0.30 && $best_idx >= 0 ) {
                // Add to existing cluster
                $clusters[ $best_idx ]['pids'][] = $pid;
                // Track all words with frequency
                foreach ( $words as $w ) {
                    $clusters[ $best_idx ]['all_words'][ $w ] = ( $clusters[ $best_idx ]['all_words'][ $w ] ?? 0 ) + 1;
                }
                // Rebuild centroid: top 6 most frequent words (prevents centroid bloat)
                $freq = $clusters[ $best_idx ]['all_words'];
                arsort( $freq );
                $clusters[ $best_idx ]['centroid_words'] = array_slice( array_keys( $freq ), 0, 6 );
            } else {
                // Start new cluster
                $word_freq = array();
                foreach ( $words as $w ) { $word_freq[ $w ] = 1; }
                $clusters[] = array( 'centroid_words' => $words, 'all_words' => $word_freq, 'pids' => array( $pid ) );
            }
        }

        // Merge tiny clusters (< 2 pages) into the nearest cluster
        $merged = array();
        $orphans = array();
        foreach ( $clusters as $cl ) {
            if ( count( $cl['pids'] ) >= 2 ) {
                $merged[] = $cl;
            } else {
                $orphans = array_merge( $orphans, $cl['pids'] );
            }
        }
        // Assign orphans to nearest cluster
        foreach ( $orphans as $opid ) {
            $words = $page_words[ $opid ] ?? array();
            $best_idx = 0;
            $best_sim = -1;
            foreach ( $merged as $idx => $cl ) {
                $sim = $this->jaccard( $words, $cl['centroid_words'] );
                if ( $sim > $best_sim ) { $best_sim = $sim; $best_idx = $idx; }
            }
            if ( ! empty( $merged ) ) {
                $merged[ $best_idx ]['pids'][] = $opid;
            }
        }

        // If we only got 1 cluster, splitting didn't help → return original
        if ( count( $merged ) <= 1 ) {
            $group['advice'] = '';
            return array( $group );
        }

        // Build sub-groups from clusters
        $pages_by_id = array();
        foreach ( $pages as $pg ) {
            $pages_by_id[ $pg['post_id'] ] = $pg;
        }

        $sub_groups = array();
        foreach ( $merged as $cl ) {
            $sub_pages = array();
            foreach ( $cl['pids'] as $pid ) {
                if ( isset( $pages_by_id[ $pid ] ) ) {
                    $sub_pages[] = $pages_by_id[ $pid ];
                }
            }
            if ( empty( $sub_pages ) ) continue;

            // Re-sort by pillar_score
            usort( $sub_pages, function( $a, $b ) {
                return ( $b['pillar_score'] ?? 0 ) - ( $a['pillar_score'] ?? 0 );
            } );

            $pillar_id = $sub_pages[0]['post_id'];

            // Count intra-cluster pairs
            $sub_set = array_flip( $cl['pids'] );
            $sub_pairs_count = 0;
            $sub_scores = array();
            $counted = array();
            foreach ( $cl['pids'] as $pid ) {
                foreach ( ( $pairs_by_post[ $pid ] ?? array() ) as $pair ) {
                    if ( isset( $sub_set[ (int) $pair['post_a'] ] ) && isset( $sub_set[ (int) $pair['post_b'] ] ) ) {
                        $pkey = $this->pair_key( $pair['post_a'], $pair['post_b'] );
                        if ( ! isset( $counted[ $pkey ] ) ) {
                            $sub_pairs_count++;
                            $sub_scores[] = $pair['score'] ?? 0;
                            $counted[ $pkey ] = true;
                        }
                    }
                }
            }

            $avg_score = ! empty( $sub_scores ) ? (int) round( array_sum( $sub_scores ) / count( $sub_scores ) ) : $group['avg_score'];
            $max_score = ! empty( $sub_scores ) ? max( $sub_scores ) : $group['max_score'];

            $severity = 'ok';
            if ( $max_score >= self::SCORE_CRITICAL ) $severity = 'critical';
            elseif ( $max_score >= self::SCORE_WARNING ) $severity = 'warning';

            // Sub-group keyword from common title words
            $sub_keyword = $this->find_common_title_theme( $cl['pids'] );

            $sub_groups[] = array(
                'id'               => '', // Will be assigned by caller
                'keyword'          => $sub_keyword,
                'common_keywords'  => array( $sub_keyword ),
                'pages'            => $sub_pages,
                'page_count'       => count( $sub_pages ),
                'pairs_count'      => $sub_pairs_count,
                'avg_score'        => $avg_score,
                'max_score'        => $max_score,
                'severity'         => $severity,
                'pillar_id'        => $pillar_id,
                'pillar_title'     => get_the_title( $pillar_id ),
                'advice'           => '',
                'parent_keyword'   => $group['keyword'] ?? '',
            );
        }

        return $sub_groups;
    }

    /**
     * Generate actionable advice for a group based on its data.
     * Rules-based, no AI needed.
     *
     * @param array $group
     * @return string Human-readable advice
     */
    private function generate_group_advice( array $group ) {
        $pages      = $group['pages'] ?? array();
        $page_count = $group['page_count'] ?? count( $pages );
        $pillar_id  = $group['pillar_id'] ?? 0;
        $max_score  = $group['max_score'] ?? 0;
        $severity   = $group['severity'] ?? 'ok';

        if ( $page_count < 2 ) return '';

        // v4.0.128 — Groupe contenant une/des page(s) IMPORTANTE(s) (accueil/menu/tarifs/landing) :
        // on NE redirige PAS — on prévient le client et on conseille de différencier les autres.
        $hts_prot = 0;
        foreach ( $pages as $pg ) { if ( ! empty( $pg['protected'] ) ) { $hts_prot++; } }
        if ( $hts_prot > 0 ) {
            /* translators: %d: number of important pages (home, menu, pricing or landing) in the group. */
            return sprintf( _n( 'WARNING: this group contains %d IMPORTANT page (home, menu, pricing or landing). Do NOT redirect it. Instead, differentiate the OTHER pages (give each a unique angle) to resolve the competition.', 'WARNING: this group contains %d IMPORTANT pages (home, menu, pricing or landing). Do NOT redirect them. Instead, differentiate the OTHER pages (give each a unique angle) to resolve the competition.', $hts_prot, 'hack-the-seo' ), $hts_prot );
        }

        // ── Le trafic est-il MESURÉ sur ce groupe ? ──
        // Sans table GSC (cas du gratuit), build_groups laisse clicks à null : le
        // trafic est INCONNU, pas nul. L'advice reste alors MUET sur le trafic —
        // affirmer « ces pages n'ont aucun clic » sur une non-mesure pousserait le
        // client à rediriger en 301 des pages qui rankent peut-être très bien.
        $gsc_available = false;
        foreach ( $pages as $pg ) {
            if ( ! empty( $pg['has_gsc'] ) ) { $gsc_available = true; break; }
        }

        $advice_parts = array();

        if ( ! $gsc_available ) {
            // Conseil fondé UNIQUEMENT sur la similarité et la structure.
            if ( $max_score >= self::SCORE_CRITICAL ) {
                $advice_parts[] = __( 'Very similar content. Keep the most complete page as the pillar and merge in the best passages from the others. Check each page\'s traffic in Search Console before any redirect.', 'hack-the-seo' );
            } else {
                $advice_parts[] = __( 'Differentiate the angles: clarify each page\'s unique topic to eliminate the overlap.', 'hack-the-seo' );
            }

            if ( ! empty( $group['parent_keyword'] ) ) {
                $advice_parts[] = sprintf(
                    /* translators: %s: the parent cluster keyword. */
                    __( 'This sub-group is part of the "%s" cluster, which was split automatically.', 'hack-the-seo' ),
                    $group['parent_keyword']
                );
            }
            return implode( ' ', $advice_parts );
        }

        // Count pages with zero clicks
        $zero_clicks = 0;
        $with_traffic = 0;
        $pillar_clicks = 0;
        foreach ( $pages as $pg ) {
            if ( (int) ( $pg['clicks'] ?? 0 ) === 0 ) {
                $zero_clicks++;
            } else {
                $with_traffic++;
            }
            if ( (int) $pg['post_id'] === (int) $pillar_id ) {
                $pillar_clicks = (int) ( $pg['clicks'] ?? 0 );
            }
        }

        // ── Pattern 1: Massive group with mostly zero-traffic pages ──
        if ( $page_count > 10 && $zero_clicks > $page_count * 0.8 ) {
            $advice_parts[] = sprintf(
                /* translators: 1: number of pages with no clicks, 2: total pages in the group. */
                __( '%1$d/%2$d pages have no clicks. Redirect them to the pillar to concentrate authority.', 'hack-the-seo' ),
                $zero_clicks, $page_count
            );
        }

        // ── Pattern 2: Small group (2-4 pages) ──
        elseif ( $page_count <= 4 ) {
            if ( $max_score >= self::SCORE_CRITICAL ) {
                $advice_parts[] = __( 'Very similar content. Manually merge the best passages into the pillar, then redirect.', 'hack-the-seo' );
            } else {
                $advice_parts[] = __( 'Differentiate the angles: clarify each page\'s unique topic to eliminate the overlap.', 'hack-the-seo' );
            }
        }

        // ── Pattern 3: Medium group with a strong pillar ──
        elseif ( $pillar_clicks > 0 && $zero_clicks > $page_count * 0.5 ) {
            $advice_parts[] = sprintf(
                /* translators: 1: clicks on the pillar page, 2: number of pages with no clicks. */
                __( 'The pillar already gets traffic (%1$d clicks). Redirect the %2$d pages with no clicks to strengthen its authority.', 'hack-the-seo' ),
                $pillar_clicks, $zero_clicks
            );
        }

        // ── Pattern 4: All pages have zero traffic ──
        elseif ( $with_traffic === 0 ) {
            $advice_parts[] = __( 'No page generates traffic. Keep the most complete one as the pillar, redirect the others, and enrich the pillar.', 'hack-the-seo' );
        }

        // ── Pattern 5: Multiple pages with traffic (real competition) ──
        elseif ( $with_traffic >= 3 ) {
            $advice_parts[] = sprintf(
                /* translators: %d: number of pages that capture traffic. */
                __( '%d pages capture traffic: check whether they target different intents before redirecting.', 'hack-the-seo' ),
                $with_traffic
            );
        }

        // ── Default ──
        else {
            $advice_parts[] = __( 'Keep the recommended pillar and redirect the redundant pages to it.', 'hack-the-seo' );
        }

        // ── Bonus: sub-clustered group hint ──
        if ( ! empty( $group['parent_keyword'] ) ) {
            $advice_parts[] = sprintf(
                /* translators: %s: the parent cluster keyword. */
                __( 'This sub-group is part of the "%s" cluster, which was split automatically.', 'hack-the-seo' ),
                $group['parent_keyword']
            );
        }

        return implode( ' ', $advice_parts );
    }

    /**
     * Union-Find: Find root with path compression.
     */
    private function uf_find( array &$parent, $x ) {
        if ( $parent[ $x ] !== $x ) {
            $parent[ $x ] = $this->uf_find( $parent, $parent[ $x ] );
        }
        return $parent[ $x ];
    }

    /**
     * Union-Find: Union by rank.
     */
    private function uf_union( array &$parent, array &$rank, $x, $y ) {
        $rx = $this->uf_find( $parent, $x );
        $ry = $this->uf_find( $parent, $y );
        if ( $rx === $ry ) return;

        if ( $rank[ $rx ] < $rank[ $ry ] ) {
            $parent[ $rx ] = $ry;
        } elseif ( $rank[ $rx ] > $rank[ $ry ] ) {
            $parent[ $ry ] = $rx;
        } else {
            $parent[ $ry ] = $rx;
            $rank[ $rx ]++;
        }
    }

    /* =========================================================================
     * LANGUAGE SAFETY (v3.64.15 — launch-blocker)
     *
     * A translation is NEVER a cannibal. Redirecting / canonicalising a FR page
     * to an EN pillar destroys a page that targets FR queries.
     *
     * Two pages may only be paired/unioned if they share the SAME language.
     * This is the single source of truth used by all 3 detectors AND by
     * build_groups() (the final clustering gate that also catches legacy
     * cross-language pairs persisted in PAIRS_OPTION before this guard existed).
     * ====================================================================== */

    /** @var bool|null Cached multilingual flag for the current request. */
    private $ml_is_multilingual = null;

    /** @var array Cached post_id => language slug for the current request. */
    private $ml_lang_cache = array();

    /** @var array Cached post_id => [translated post ids] (Polylang) for the current request. */
    private $ml_translations_cache = array();

    /**
     * Is the site multilingual? Cached for the request.
     *
     * @return bool
     */
    private function is_multilingual() {
        if ( $this->ml_is_multilingual === null ) {
            $this->ml_is_multilingual = class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual();
        }
        return $this->ml_is_multilingual;
    }

    /**
     * Resolve the language slug of a post (cached). Empty string if unknown.
     *
     * @param int $post_id
     * @return string  e.g. 'fr', 'en', or '' when undetectable.
     */
    private function post_lang( $post_id ) {
        $post_id = (int) $post_id;
        if ( ! array_key_exists( $post_id, $this->ml_lang_cache ) ) {
            $this->ml_lang_cache[ $post_id ] = class_exists( 'HTSFree_Language' )
                ? HTSFree_Language::get_post_language( $post_id )
                : '';
        }
        return $this->ml_lang_cache[ $post_id ];
    }

    /**
     * Are two posts translations of each other? (Polylang)
     *
     * Defensive belt beyond the same-language rule: even if the language of one
     * of the two posts can't be resolved, an explicit translation relationship
     * means they must NEVER be clustered together.
     *
     * @param int $a
     * @param int $b
     * @return bool
     */
    private function are_translations( $a, $b ) {
        if ( ! function_exists( 'pll_get_post_translations' ) ) return false;

        $a = (int) $a;
        $b = (int) $b;

        if ( ! array_key_exists( $a, $this->ml_translations_cache ) ) {
            $set = pll_get_post_translations( $a ); // [ 'fr' => id, 'en' => id, ... ]
            $this->ml_translations_cache[ $a ] = is_array( $set ) ? array_map( 'intval', array_values( $set ) ) : array();
        }

        return in_array( $b, $this->ml_translations_cache[ $a ], true );
    }

    /**
     * Decide whether two posts are allowed to be paired / unioned.
     *
     * Rules (only enforced on multilingual sites — single-language installs are
     * unaffected, preserving existing behaviour):
     *   1. Two posts that are translations of each other are NEVER allowed.
     *   2. Both languages must be known AND identical. If EITHER language is
     *      empty (undetectable), the pair is REFUSED. This deliberately closes
     *      the previous permissive-empty gap where a post whose language could
     *      not be resolved (e.g. root-URL posts on a site using URL-based
     *      detection) leaked across languages and produced mixed EN/FR clusters.
     *
     * @param int $a post id
     * @param int $b post id
     * @return bool  true = same language, safe to pair; false = must not pair.
     */
    private function same_language( $a, $b ) {
        if ( ! $this->is_multilingual() ) return true; // single-language site: nothing to filter

        // Rule 1: explicit translation pair → never cluster.
        if ( $this->are_translations( $a, $b ) ) return false;

        // Rule 2: both languages known AND equal.
        $la = $this->post_lang( $a );
        $lb = $this->post_lang( $b );
        if ( $la === '' || $lb === '' ) return false; // conservative: unknown language is not "same"
        return $la === $lb;
    }

    /**
     * Get stored groups from last scan.
     *
     * Expose les MÊMES clés de service que get_pairs() :
     *   - score_model  : barème qui a produit les scores stockés (0 si inconnu)
     *   - scores_stale : true si ces scores ne viennent PAS du barème courant.
     *
     * Sans cela l'écran se contredisait : le bandeau annonçait « les scores ne sont pas
     * affichés tant que vous n'avez pas relancé l'analyse » (vrai pour les paires) pendant
     * que les cartes de groupe affichaient en gros les scores et la sévérité de l'ancien
     * barème, et que les onglets en tiraient leurs compteurs.
     */
    public function get_groups() {
        $data = get_option( self::GROUPS_OPTION, array( 'groups' => array(), 'total_groups' => 0 ) );
        if ( ! is_array( $data ) ) {
            $data = array( 'groups' => array(), 'total_groups' => 0 );
        }
        if ( ! isset( $data['groups'] ) || ! is_array( $data['groups'] ) ) {
            $data['groups'] = array();
        }
        // v4.0.123 — FILET LANGUE au point de SERVICE : un groupe de cannibalisation doit être
        // MONOLINGUE (sinon un 301 enverrait un secondaire vers un pilier d'une AUTRE langue =
        // désindexation). On re-découpe par langue tout groupe persisté mixte (données héritées
        // d'avant la gate v3.64.15, ou edge). No-op total sur site mono-langue.
        $data = $this->split_groups_by_language( $data );
        // v4.0.124 — FILET ÉLIGIBILITÉ au service : retire des groupes persistés toute page
        // déjà redirigée (301 active) ou page d'événement (série de sessions ≠ doublons).
        // Le tableau reflète la réalité SANS rescan (corrige « la page redirigée reste affichée »).
        $data = $this->filter_cannibal_groups( $data );

        $data['score_model']  = (int) ( $data['score_model'] ?? 0 );
        $data['scores_stale'] = ( self::SCORE_MODEL !== $data['score_model'] ) && ! empty( $data['groups'] );

        return $data;
    }

    /**
     * v4.0.123 — Scinde tout groupe persisté MULTILINGUE en sous-groupes monolingues.
     * SSOT langue = post_lang() (Polylang/WPML), identique à same_language(). No-op si mono-langue.
     * Garantit que l'UI, les handlers 301 et l'ability ne voient JAMAIS un groupe mixte.
     *
     * @param array $groups_data { groups: array, total_groups: int }
     * @return array
     */
    private function split_groups_by_language( $groups_data ) {
        if ( ! is_array( $groups_data ) || ! $this->is_multilingual() ) {
            return $groups_data;
        }
        $groups = ( isset( $groups_data['groups'] ) && is_array( $groups_data['groups'] ) ) ? $groups_data['groups'] : array();
        if ( empty( $groups ) ) {
            return $groups_data;
        }

        $out       = array();
        $did_split = false;

        foreach ( $groups as $g ) {
            $pages = ( isset( $g['pages'] ) && is_array( $g['pages'] ) ) ? $g['pages'] : array();
            if ( count( $pages ) < 2 ) { $out[] = $g; continue; }

            // Bucket des pages par langue résolue (même source que same_language()).
            $buckets = array();
            foreach ( $pages as $pg ) {
                $pid  = (int) ( isset( $pg['post_id'] ) ? $pg['post_id'] : 0 );
                $lang = $pid ? $this->post_lang( $pid ) : '';
                $key  = ( $lang !== '' ) ? $lang : '__unknown__';
                $buckets[ $key ][] = $pg;
            }

            if ( count( $buckets ) <= 1 ) { $out[] = $g; continue; } // déjà monolingue

            // Groupe mixte → on le scinde par langue (un secondaire isolé n'est plus un cannibale).
            $did_split = true;
            foreach ( $buckets as $lang => $bpages ) {
                if ( count( $bpages ) < 2 ) { continue; }
                usort( $bpages, function( $a, $b ) {
                    return ( (int) ( isset( $b['pillar_score'] ) ? $b['pillar_score'] : 0 ) )
                         - ( (int) ( isset( $a['pillar_score'] ) ? $a['pillar_score'] : 0 ) );
                } );
                $sub                 = $g;
                $sub['id']           = ( isset( $g['id'] ) ? $g['id'] : 'group' ) . '_' . ( $lang === '__unknown__' ? 'x' : preg_replace( '/[^a-z0-9]/i', '', strtolower( $lang ) ) );
                $sub['pages']        = array_values( $bpages );
                $sub['page_count']   = count( $bpages );
                $sub['pillar_id']    = (int) ( isset( $bpages[0]['post_id'] ) ? $bpages[0]['post_id'] : 0 );
                $sub['pillar_title'] = (string) ( isset( $bpages[0]['title'] ) ? $bpages[0]['title'] : '' );
                $sub['lang']         = ( $lang === '__unknown__' ) ? '' : $lang;
                $this->recompute_group_stats( $sub ); // v4.0.124 — stats par-langue cohérentes (corrige aussi le gap .123)
                $out[] = $sub;
            }
        }

        if ( ! $did_split ) {
            return $groups_data;
        }
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'Cannibalization: groups re-split by language at service time (inherited mixed data) → %d monolingual group(s).', count( $out ) ), 'info', 'cannibalization' );
        }
        $groups_data['groups']       = array_values( $out );
        $groups_data['total_groups'] = count( $out );
        return $groups_data;
    }

    /**
     * v4.0.124 — Filet ÉLIGIBILITÉ au service. Retire de chaque groupe persisté les pages NON
     * éligibles (déjà redirigées 301, ou pages d'événement) ; re-choisit le pilier par
     * pillar_score ; dissout les groupes tombés sous 2 pages (plus de concurrence réelle).
     * Idempotent, no-op si rien à retirer. Travail IN-MEMORY (pas d'update_option).
     *
     * @param array $groups_data
     * @return array
     */
    private function filter_cannibal_groups( $groups_data ) {
        if ( ! is_array( $groups_data ) ) return $groups_data;
        $groups = ( isset( $groups_data['groups'] ) && is_array( $groups_data['groups'] ) ) ? $groups_data['groups'] : array();
        if ( empty( $groups ) ) return $groups_data;

        $out = array(); $changed = false;
        foreach ( $groups as $g ) {
            $pages = ( isset( $g['pages'] ) && is_array( $g['pages'] ) ) ? $g['pages'] : array();
            if ( count( $pages ) < 2 ) { $out[] = $g; continue; }

            $kept = array();
            foreach ( $pages as $pg ) {
                $pid = (int) ( isset( $pg['post_id'] ) ? $pg['post_id'] : 0 );
                $url = isset( $pg['url'] ) ? (string) $pg['url'] : '';
                if ( ! $pid || ! $this->is_cannibal_eligible( $pid, $url ) ) { $changed = true; continue; }
                // Même périmètre que les paires (SSOT is_free_scope_post). L'option des groupes
                // est PARTAGÉE : sur une install ayant connu une autre couche de détection, elle
                // peut contenir des pages d'un type que ce scan ne sait ni noter ni rafraîchir.
                if ( ! $this->is_free_scope_post( $pid ) ) { $changed = true; continue; }
                $prot = $this->is_navigational_page( $pid ); // v4.0.128 — marque page importante (visible, jamais redirigée)
                if ( ! isset( $pg['protected'] ) || $pg['protected'] !== $prot ) { $pg['protected'] = $prot; $changed = true; }
                $kept[] = $pg;
            }

            if ( count( $kept ) < 2 ) { $changed = true; continue; } // groupe dissous

            if ( count( $kept ) !== count( $pages ) ) {
                usort( $kept, function( $a, $b ) {
                    return ( (int) ( isset( $b['pillar_score'] ) ? $b['pillar_score'] : 0 ) )
                         - ( (int) ( isset( $a['pillar_score'] ) ? $a['pillar_score'] : 0 ) );
                } );
                $g['pages']        = array_values( $kept );
                $g['page_count']   = count( $kept );
                $g['pillar_id']    = (int) ( isset( $kept[0]['post_id'] ) ? $kept[0]['post_id'] : 0 );
                $g['pillar_title'] = (string) ( isset( $kept[0]['title'] ) ? $kept[0]['title'] : '' );
                $this->recompute_group_stats( $g ); // v4.0.124 — severity/scores/advice cohérents avec les pages survivantes
            }
            $out[] = $g;
        }

        if ( ! $changed ) return $groups_data;
        $groups_data['groups']       = array_values( $out );
        $groups_data['total_groups'] = count( $out );
        return $groups_data;
    }

    /**
     * v4.0.124 — Recalcule les stats dérivées d'un groupe (max_score/avg_score/severity/
     * pairs_count/advice) à partir des PAIRES survivantes, après retrait de pages. Évite une
     * severity/recommandation périmée (ex. « critical » alors que la page forte a été retirée).
     * Mêmes règles que build_groups (paires score≥WARNING, hors dismissed/redirected). Si aucune
     * paire survivante, on garde l'existant plutôt que fabriquer un verdict. Mémo paires request-scoped.
     *
     * @param array $g  (par référence)
     */
    private function recompute_group_stats( &$g ) {
        static $pairs = null;
        if ( $pairs === null ) {
            $pd    = get_option( self::PAIRS_OPTION, array() );
            $pairs = ( isset( $pd['pairs'] ) && is_array( $pd['pairs'] ) ) ? $pd['pairs'] : array();
        }
        $ids = array();
        foreach ( ( isset( $g['pages'] ) && is_array( $g['pages'] ) ? $g['pages'] : array() ) as $pg ) {
            $pid = (int) ( isset( $pg['post_id'] ) ? $pg['post_id'] : 0 );
            if ( $pid ) { $ids[ $pid ] = true; }
        }
        $scores = array();
        foreach ( $pairs as $p ) {
            $s = (int) ( isset( $p['score'] ) ? $p['score'] : 0 );
            if ( $s < self::SCORE_WARNING ) continue;
            if ( in_array( isset( $p['status'] ) ? $p['status'] : '', array( 'dismissed', 'redirected' ), true ) ) continue;
            $a = (int) ( isset( $p['post_a'] ) ? $p['post_a'] : 0 );
            $b = (int) ( isset( $p['post_b'] ) ? $p['post_b'] : 0 );
            if ( isset( $ids[ $a ] ) && isset( $ids[ $b ] ) ) { $scores[] = $s; }
        }
        if ( ! empty( $scores ) ) {
            $g['avg_score']   = (int) round( array_sum( $scores ) / count( $scores ) );
            $g['max_score']   = max( $scores );
            $g['pairs_count'] = count( $scores );
            $g['severity']    = ( $g['max_score'] >= self::SCORE_CRITICAL ) ? 'critical' : ( ( $g['max_score'] >= self::SCORE_WARNING ) ? 'warning' : 'ok' );
        }
        if ( method_exists( $this, 'generate_group_advice' ) ) {
            $g['advice'] = $this->generate_group_advice( $g );
        }
    }

    /**
     * v4.0.124 — Une page est-elle un candidat LÉGITIME à la cannibalisation ?
     * NON si : page d'événement (série de sessions ≠ doublons) OU déjà interceptée par une
     * redirection active (plus une page vivante). Mémo request-scoped.
     *
     * @param int    $post_id
     * @param string $url  Permalien (optionnel, évite un get_permalink).
     * @return bool
     */
    private function is_cannibal_eligible( $post_id, $url = '' ) {
        $post_id = (int) $post_id;
        if ( ! $post_id ) return false;
        static $memo = array();
        if ( isset( $memo[ $post_id ] ) ) return $memo[ $post_id ];
        $eligible = true;
        if ( get_post_meta( $post_id, '_hts_cannib_exclude', true ) ) {
            $eligible = false; // v4.0.127 — exclusion MANUELLE (bouton « Exclure »)
        } elseif ( $this->is_event_page( $post_id, $url ) ) {
            $eligible = false; // série de sessions ≠ doublons
        } elseif ( $this->url_is_redirected( $post_id, $url ) ) {
            $eligible = false; // déjà résolue (301 active)
        } elseif ( self::page_masquee( $post_id ) ) {
            $eligible = false; // v1.1.24 : page hidden from Google, outside the analysis (its pairs stay stored)
        }
        // v4.0.128 — les pages NAVIGATIONNELLES/importantes (home/menu/tarifs/landing) ne sont
        // PLUS exclues ici : les drop dissolvait le groupe et MASQUAIT la cannibalisation. Elles
        // restent VISIBLES, marquées `protected` (jamais de 301) — cf. is_navigational_page.
        $memo[ $post_id ] = $eligible;
        return $eligible;
    }

    /**
     * v4.0.126 — Une page est-elle NAVIGATIONNELLE / COMMERCIALE (à NE jamais proposer en
     * cannibalisation : rediriger la home, la page tarifs ou une landing produit = catastrophe) ?
     * Signaux (v4.0.129, règle « menu + footer ») : (1) home / page des articles, (2) pages
     * WooCommerce cœur, (3) page présente dans un MENU de navigation (header + FOOTER + tous menus),
     * (4) filtre d'extension. Le flag _hts_money_page a été retiré (captait des articles de blog).
     * Mémo menus request-scoped.
     *
     * @param int $post_id
     * @return bool
     */
    private function is_navigational_page( $post_id ) {
        $post_id = (int) $post_id;
        if ( ! $post_id ) return false;

        // (1) Page d'accueil / page des articles.
        if ( (int) get_option( 'page_on_front' ) === $post_id || (int) get_option( 'page_for_posts' ) === $post_id ) return true;

        // (2) Pages WooCommerce cœur (boutique/panier/commande/compte).
        if ( function_exists( 'wc_get_page_id' ) ) {
            foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $hts_wc ) {
                if ( (int) wc_get_page_id( $hts_wc ) === $post_id ) return true;
            }
        }

        // (3) v4.0.129 — Page présente dans un MENU de navigation (header + FOOTER + tous menus :
        //     wp_get_nav_menus() les couvre tous). Signal le plus fiable (règle Eric « menu + footer »).
        //     Le flag _hts_money_page a été RETIRÉ : il flaggait à tort des ARTICLES de blog hors nav
        //     (ex. « Intelligence artificielle SEO », « Analyse intention recherche »…).
        static $menu_ids = null;
        if ( $menu_ids === null ) {
            $menu_ids = array();
            if ( function_exists( 'wp_get_nav_menus' ) && function_exists( 'wp_get_nav_menu_items' ) ) {
                foreach ( (array) wp_get_nav_menus() as $hts_menu ) {
                    if ( ! isset( $hts_menu->term_id ) ) continue;
                    $hts_items = wp_get_nav_menu_items( $hts_menu->term_id );
                    if ( ! is_array( $hts_items ) ) continue;
                    foreach ( $hts_items as $hts_it ) {
                        if ( ( ! isset( $hts_it->type ) || $hts_it->type === 'post_type' ) && ! empty( $hts_it->object_id ) ) {
                            $menu_ids[ (int) $hts_it->object_id ] = true;
                        }
                    }
                }
            }
        }
        if ( isset( $menu_ids[ $post_id ] ) ) return true;

        return (bool) apply_filters( 'htsfree_cannibal_is_navigational_page', false, $post_id );
    }

    /**
     * v4.0.124 — Détection MULTI-SIGNAL d'une page d'événement (Modern Events Calendar,
     * The Events Calendar, etc.) : (1) CPT d'événement connu, (2) permalien sous /events/,
     * (3) JSON-LD Event/EventSeries dans le contenu, (4) filtre d'extension. NE vise PAS les
     * produits (e-commerce reste éligible à la cannibalisation).
     *
     * @param int    $post_id
     * @param string $url
     * @return bool
     */
    private function is_event_page( $post_id, $url = '' ) {
        $pt = get_post_type( $post_id );
        $event_cpts = apply_filters( 'htsfree_cannibal_event_post_types', array(
            'mec-events', 'tribe_events', 'tribe_event_series', 'ajde_events', 'mp-event', 'event', 'events', 'eventer',
        ) );
        if ( $pt && in_array( $pt, $event_cpts, true ) ) return true;

        if ( $url === '' ) { $url = (string) get_permalink( $post_id ); }
        $path = $url ? (string) wp_parse_url( $url, PHP_URL_PATH ) : '';
        if ( $path !== '' && preg_match( '#/events?/#i', $path ) ) return true;

        // (3) Schema Event RÉELLEMENT émis : on parse les blocs JSON-LD et on exige un @type
        // RACINE (ou nœud @graph) de type Event* — PAS un sous-événement imbriqué ni un
        // code-sample en prose (évite d'exclure à tort un article légitime qui documente/cite
        // du schema Event). Les signaux CPT + /events/ couvrent déjà les vrais plugins event.
        $content = (string) get_post_field( 'post_content', $post_id );
        if ( $content !== '' && stripos( $content, 'application/ld+json' ) !== false
             && preg_match_all( '#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $content, $blocks ) ) {
            $event_types = array( 'event', 'eventseries', 'businessevent', 'socialevent', 'festival', 'musicevent', 'theaterevent', 'screeningevent', 'educationevent', 'sportsevent' );
            foreach ( $blocks[1] as $json ) {
                $decoded = json_decode( trim( (string) $json ), true );
                if ( ! is_array( $decoded ) ) continue;
                $nodes = ( isset( $decoded['@graph'] ) && is_array( $decoded['@graph'] ) ) ? $decoded['@graph'] : array( $decoded );
                foreach ( $nodes as $node ) {
                    if ( ! is_array( $node ) || ! isset( $node['@type'] ) ) continue;
                    foreach ( (array) $node['@type'] as $t ) {
                        if ( in_array( strtolower( (string) $t ), $event_types, true ) ) return true;
                    }
                }
            }
        }

        return (bool) apply_filters( 'htsfree_cannibal_is_event_page', false, $post_id, $url );
    }

    /**
     * v4.0.124 — La page est-elle déjà interceptée par une redirection active (301/302/410) ?
     * Délègue au helper public HTS_Redirects::url_is_intercepted. Une page redirigée ne sert
     * plus de contenu : elle ne cannibalise plus rien.
     *
     * @param int    $post_id
     * @param string $url
     * @return bool
     */
    private function url_is_redirected( $post_id, $url = '' ) {
        if ( ! class_exists( 'HTSFree_Redirects' ) ) return false;
        if ( $url === '' ) { $url = (string) get_permalink( $post_id ); }
        if ( $url === '' ) return false;
        static $redir = null;
        if ( $redir === null ) { $redir = new HTSFree_Redirects(); }
        return method_exists( $redir, 'url_is_intercepted' ) ? (bool) $redir->url_is_intercepted( $url ) : false;
    }

    /**
     * v4.0.125 — Nombre de redirections actives pointant VERS cette page (signal hub pour le
     * pillar_score). Délègue au helper public HTS_Redirects::count_incoming_redirects.
     *
     * @param string $url
     * @param int    $post_id
     * @return int
     */
    private function incoming_redirect_count( $url = '', $post_id = 0 ) {
        if ( $url === '' && $post_id ) { $url = (string) get_permalink( $post_id ); }
        if ( $url === '' || ! class_exists( 'HTSFree_Redirects' ) ) return 0;
        static $redir = null;
        if ( $redir === null ) { $redir = new HTSFree_Redirects(); }
        return method_exists( $redir, 'count_incoming_redirects' ) ? (int) $redir->count_incoming_redirects( $url ) : 0;
    }

    /* =========================================================================
     * HELPERS
     * ====================================================================== */

    /**
     * Calculate enriched pillar score for a page within a group.
     *
     * Signals (weighted):
     * - Clics GSC 30j          : 30 pts max (primary traffic signal)
     * - Impressions GSC 30j    : 15 pts max (visibility signal)
     * - Position moyenne       : 15 pts max (ranking signal, lower = better)
     * - Liens internes entrants: 20 pts max (authority/structure signal from Cocon)
     * - Longueur contenu       : 10 pts max (depth signal)
     * - Ancienneté             : 10 pts max (older = more authority)
     *
     * @param array $page_data  Page data with clicks, impressions, avg_position, content_length, date
     * @param array $all_pages  All pages in the group (for relative scoring)
     * @return int Score 0-100
     */
    public function calculate_pillar_score( array $page_data, array $all_pages ) {
        $score = 0;

        // Extract max values from group for relative scoring
        $clicks_arr      = array_column( $all_pages, 'clicks' );
        $max_clicks      = ! empty( $clicks_arr ) ? max( 1, max( $clicks_arr ) ) : 1;
        $impressions_arr = array_column( $all_pages, 'impressions' );
        $max_impressions = ! empty( $impressions_arr ) ? max( 1, max( $impressions_arr ) ) : 1;
        $length_arr      = array_column( $all_pages, 'content_length' );
        $max_length      = ! empty( $length_arr ) ? max( 1, max( $length_arr ) ) : 1;
        $in_links_arr    = array_column( $all_pages, 'in_links' );
        $max_in_links    = ! empty( $in_links_arr ) ? max( 1, max( $in_links_arr ) ) : 1;

        // Oldest date in group (for relative age)
        $dates = array_filter( array_column( $all_pages, 'date' ) );
        $oldest_ts = ! empty( $dates ) ? min( array_map( 'strtotime', $dates ) ) : time();
        $newest_ts = ! empty( $dates ) ? max( array_map( 'strtotime', $dates ) ) : time();
        $age_range = max( 1, $newest_ts - $oldest_ts );

        // 1. Clics (30 pts) — most important signal
        $clicks = (int) ( $page_data['clicks'] ?? 0 );
        $score += (int) round( 30 * ( $clicks / $max_clicks ) );

        // 2. Impressions (15 pts)
        $impressions = (int) ( $page_data['impressions'] ?? 0 );
        $score += (int) round( 15 * ( $impressions / $max_impressions ) );

        // 3. Position moyenne (15 pts) — lower position = better score
        $pos = (float) ( $page_data['avg_position'] ?? 0 );
        if ( $pos > 0 && $pos <= 100 ) {
            // Position 1 = 15 pts, position 10 = 9 pts, position 50 = 0 pts
            $score += (int) round( max( 0, 15 * ( 1 - ( $pos - 1 ) / 49 ) ) );
        }

        // 4. Liens internes entrants (20 pts)
        $in_links = (int) ( $page_data['in_links'] ?? 0 );
        $score += (int) round( 20 * ( $in_links / $max_in_links ) );

        // 5. Longueur contenu (10 pts)
        $length = (int) ( $page_data['content_length'] ?? 0 );
        $score += (int) round( 10 * ( $length / $max_length ) );

        // 6. Ancienneté (10 pts) — older = more authority
        $page_ts = strtotime( $page_data['date'] ?? 'now' );
        $age_from_newest = $newest_ts - $page_ts; // seconds since newest page
        $score += (int) round( 10 * ( $age_from_newest / $age_range ) );

        // 7. v4.0.125 — Redirections ENTRANTES (hub) : une page que d'autres redirigent déjà vers
        // elle a accumulé de l'équité → fort signal pilier (décisif quand le trafic est ~0). Évite
        // de proposer un hub comme perdant (ce qui créerait des chaînes ; cf. raccourci-arrière).
        $hts_incoming = $this->incoming_redirect_count( isset( $page_data['url'] ) ? (string) $page_data['url'] : '', (int) ( $page_data['post_id'] ?? 0 ) );
        if ( $hts_incoming > 0 ) { $score += min( 40, $hts_incoming * 5 ); }

        return min( 100, max( 0, $score ) );
    }

    /**
     * Get internal inbound link count for a post from Cocon data.
     *
     * @param int $post_id
     * @return int Number of internal links pointing to this page
     */
    private function get_internal_links_in( $post_id ) {
        static $cocon_cache = null;

        if ( $cocon_cache === null ) {
            $cocon_cache = array();

            // Try language-specific data first
            $data = null;
            if ( class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
                $lang = HTSFree_Language::get_current_lang();
                if ( $lang ) {
                    $data = get_option( 'hts_cocon_data_' . $lang, array() );
                }
            }
            if ( empty( $data['nodes'] ) ) {
                $data = get_option( 'hts_cocon_data', array() );
            }

            if ( ! empty( $data['nodes'] ) ) {
                foreach ( $data['nodes'] as $node ) {
                    $pid = (int) ( $node['id'] ?? 0 );
                    if ( $pid > 0 ) {
                        $cocon_cache[ $pid ] = (int) ( $node['in_count'] ?? $node['in_count_semantic'] ?? 0 );
                    }
                }
            }
        }

        return $cocon_cache[ (int) $post_id ] ?? 0;
    }

    /**
     * Get GSC performance data for a page.
     */
    private function get_page_performance( $post_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'hts_gsc_data';

        // Check table exists (cached)
        static $gsc_table_exists = null;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; row caching is not applicable here.
        if ( $gsc_table_exists === null ) {
            $gsc_table_exists = (bool) ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) === $table );
        }
        if ( ! $gsc_table_exists ) {
            return null;
        }

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom GSC data table; the table name is an internal constant and the post_id value is bound via $wpdb->prepare().
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT SUM(clicks) as clicks, SUM(impressions) as impressions, AVG(position) as avg_position
             FROM {$table} WHERE post_id = %d AND fetch_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)",
            $post_id
        ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        return ( $row && $row['clicks'] !== null ) ? $row : null;
    }

    /**
     * Une paire est-elle DANS LE PÉRIMÈTRE de cette version ?
     *
     * Le scan de cette version ne détecte que des articles/pages, et seulement par mots-clés
     * cibles ou par similarité de titres. L'option `hts_cannibal_pairs` peut toutefois
     * contenir des paires produites par une autre couche (méthode « embeddings », produits
     * e-commerce) : ce module ne sait ni les noter, ni les rafraîchir, ni les purger. Les
     * afficher reviendrait à présenter au client des centaines de lignes qu'aucune action de
     * l'écran ne peut faire évoluer.
     *
     * SSOT unique : utilisée par run_scan() (fusion) ET par get_pairs_page() (affichage), pour
     * que les deux ne puissent pas diverger.
     *
     * @param array $pair
     * @return bool
     */
    private function is_free_scope_pair( array $pair ) {
        $methods = array( 'keyword', 'title' );
        if ( ! $this->is_free_scope_post( $pair['post_a'] ?? 0 )
          || ! $this->is_free_scope_post( $pair['post_b'] ?? 0 ) ) {
            return false;
        }
        return ! array_diff( (array) ( $pair['methods'] ?? array() ), $methods );
    }

    /**
     * Une PAGE est-elle dans le périmètre de cette version ? (SSOT du type de contenu :
     * is_free_scope_pair pour les paires, filter_cannibal_groups pour les groupes.)
     *
     * @param int $post_id
     * @return bool
     */
    private function is_free_scope_post( $post_id ) {
        return in_array( get_post_type( (int) $post_id ), array( 'post', 'page' ), true );
    }

    /**
     * Titre d'une page en TEXTE BRUT (entités HTML décodées).
     *
     * get_the_title() passe par wptexturize, qui remplace l'apostrophe droite par &rsquo;.
     * Toute couche d'affichage qui ré-échappe (le JS de l'écran) montrerait alors l'entité
     * en toutes lettres. On sert du texte, la couche d'affichage échappe.
     *
     * @param int $post_id
     * @return string
     */
    private function plain_title( $post_id ) {
        return html_entity_decode( (string) get_the_title( (int) $post_id ), ENT_QUOTES, 'UTF-8' );
    }

    /**
     * Purge, UNE SEULE FOIS par site, les paires nees de la tokenisation des entites HTML.
     *
     * Pourquoi une purge est indispensable et pas seulement le correctif de
     * title_words() / extract_words() : run_scan() part de TOUTES les paires deja
     * stockees et ne fait que superposer les nouvelles detections
     * ($final = $existing_by_key). Une paire fantome entre deux pages toujours
     * publiees n'est donc jamais retiree par un scan suivant : elle ne sera
     * simplement pas re-detectee, et elle survivra indefiniment. Sans cette purge,
     * le correctif ne change rien pour un site deja scanne.
     *
     * Le retrait est CHIRURGICAL, deux conditions cumulees :
     *   1. la paire a ete detectee par le SEUL titre — c'est la detection que les
     *      jetons de typographie faussaient ; une paire vue par les mots-cles ou
     *      les embeddings repose sur un autre signal, on la garde ;
     *   2. le client n'a rien decide dessus — pas d'action enregistree et statut
     *      encore « active ». Une paire traitee, ignoree ou fusionnee porte une
     *      decision humaine : la supprimer la ferait revenir en « a traiter » au
     *      scan suivant, et ferait perdre ce choix.
     *
     * Les paires legitimes retirees ici reviennent au prochain scan, avec un
     * score calcule sur des jetons justes.
     *
     * @return int Nombre de paires retirees (0 = rien a faire, aucune ecriture).
     */
    public static function purge_entity_phantom_pairs() {
        $data = get_option( self::PAIRS_OPTION, array() );
        if ( ! is_array( $data ) || empty( $data['pairs'] ) || ! is_array( $data['pairs'] ) ) {
            return 0;
        }

        $kept    = array();
        $removed = 0;
        foreach ( $data['pairs'] as $p ) {
            if ( ! is_array( $p ) ) { continue; }
            $methods    = array_values( array_unique( (array) ( $p['methods'] ?? array() ) ) );
            $title_only = ( array( 'title' ) === $methods );
            $status     = (string) ( $p['status'] ?? 'active' );
            $decided    = ! empty( $p['action_taken'] ) || ! in_array( $status, array( '', 'active' ), true );
            if ( $title_only && ! $decided ) { $removed++; continue; }
            $kept[] = $p;
        }

        if ( 0 === $removed ) {
            return 0;
        }

        // On reecrit les memes compteurs que run_scan(), et RIEN d'autre : les autres
        // cles de l'option (horodatage du dernier scan, modele de score) restent en place.
        $data['pairs']    = array_values( $kept );
        $data['total']    = count( $kept );
        $data['critical'] = count( array_filter( $kept, function( $p ) { return ( $p['score'] ?? 0 ) >= self::SCORE_CRITICAL; } ) );
        $data['warning']  = count( array_filter( $kept, function( $p ) { return ( $p['score'] ?? 0 ) >= self::SCORE_WARNING && ( $p['score'] ?? 0 ) < self::SCORE_CRITICAL; } ) );
        update_option( self::PAIRS_OPTION, $data, false );

        // Les groupes sont DERIVES des paires : en garder des anciens afficherait
        // encore les grappes fantomes. On ne les recalcule pas ici (Union-Find sur
        // un hebergement mutualise, pendant un « init » de mise a jour, c'est le
        // genre de calcul qui fait expirer la requete) : l'ecran repart sur son etat
        // vide, qui invite a relancer une analyse, et le prochain scan les reconstruit.
        delete_option( self::GROUPS_OPTION );

        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'Cannibalisation : %d paire(s) retiree(s), detectees sur des entites HTML prises pour des mots.', $removed ), 'info' );
        }

        return $removed;
    }

    /**
     * Generate a consistent key for a pair (always lower ID first).
     */
    private function pair_key( $a, $b ) {
        return min( $a, $b ) . '_' . max( $a, $b );
    }

    /**
     * Extract significant words from a title.
     *
     * Les tokens d'UN caractère sont écartés (bruit de ponctuation), SAUF les chiffres :
     * « Recette de crêpes pour 4 personnes » et « … pour 6 personnes » perdaient leur 4 et
     * leur 6, sortaient à Jaccard 1.00 et étaient présentées comme deux fois le même titre.
     * Le chiffre isolé est précisément ce qui différencie ces pages (quantité, millésime,
     * numéro d'épisode) : il compte.
     */
    private function title_words( $title ) {
        $stop = function_exists( 'htsfree_get_stopwords' ) ? htsfree_get_stopwords() : array();
        // WordPress stocke et sert les titres texturises : wptexturize remplace l'apostrophe
        // par &#8217;, le tiret par &#8211;, les guillemets par &laquo; / &raquo;, et les
        // imports laissent des entites nommees en base. Sans decodage, le nettoyage qui suit
        // efface le &, le # et le ; et laisse « 8217 », « laquo », « amp » comme jetons : deux
        // titres francais sans rapport partagent alors des jetons de pure typographie, ce qui
        // gonfle Jaccard et fabrique des paires de cannibalisation qui n'existent pas. Pire,
        // &eacute; coupe « debutant » en « eacute » + « butant » : le vrai mot disparait du calcul.
        // Un seul decodage, jamais en boucle. Ces jetons ne sont jamais reaffiches (calcul seul).
        $title = html_entity_decode( (string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $title = preg_replace( '/[^\p{L}\p{N}\s\'-]/u', ' ', mb_strtolower( trim( $title ) ) );
        $words = preg_split( '/\s+/', $title, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
        return array_values( array_unique( array_filter( $words, function( $w ) use ( $stop ) {
            if ( in_array( $w, $stop, true ) ) return false;
            return mb_strlen( $w ) >= 2 || ctype_digit( $w );
        } ) ) );
    }

    /**
     * Jaccard similarity between two word arrays.
     */
    private function jaccard( array $a, array $b ) {
        $sa = array_flip( $a );
        $sb = array_flip( $b );
        $inter = count( array_intersect_key( $sa, $sb ) );
        $union = count( $sa ) + count( $sb ) - $inter;
        return $union > 0 ? $inter / $union : 0;
    }

    /**
     * Get stored pairs from last scan.
     *
     * Ajoute deux clés de service :
     *   - score_model  : numéro du barème qui a produit les scores stockés (0 si inconnu)
     *   - scores_stale : true si ces scores ne viennent PAS du barème courant. L'écran doit
     *                    alors s'abstenir de les afficher comme des scores valides et
     *                    proposer de relancer l'analyse. Aucun recalcul n'est fait ici :
     *                    re-noter des milliers de paires au chargement d'une page admin
     *                    (chaque score relit le contenu des deux articles) serait un coût
     *                    caché sur une simple visite d'écran. Le recalcul appartient au scan.
     */
    /**
     * v1.1.24 : is this page hidden from Google (noindex)? Such a page is not part of the analysis:
     * its stored pairs are kept as they are (status included), only not shown nor counted, and
     * come back if the page is indexed again.
     *
     * @param int $post_id
     * @return bool
     */
    private static function page_masquee( $post_id ) {
        return class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'is_noindex' ) && HTSFree_Robots::is_noindex( (int) $post_id );
    }

    /**
     * v1.1.24 : stored pairs without those touching a page hidden from Google. For display only,
     * never saved back. Total recounted; shape kept.
     *
     * @return array
     */
    public function get_pairs_visibles() {
        $data = $this->get_pairs();
        if ( empty( $data['pairs'] ) ) {
            return $data;
        }
        $data['pairs'] = array_values( array_filter( $data['pairs'], function ( $p ) {
            return ! self::page_masquee( (int) ( $p['post_a'] ?? 0 ) ) && ! self::page_masquee( (int) ( $p['post_b'] ?? 0 ) );
        } ) );
        $data['total'] = count( $data['pairs'] );
        return $data;
    }

    public function get_pairs() {
        $data = get_option( self::PAIRS_OPTION, array( 'pairs' => array(), 'total' => 0 ) );
        if ( ! is_array( $data ) ) {
            $data = array( 'pairs' => array(), 'total' => 0 );
        }
        if ( ! isset( $data['pairs'] ) || ! is_array( $data['pairs'] ) ) {
            $data['pairs'] = array();
        }
        $data['score_model']  = (int) ( $data['score_model'] ?? 0 );
        $data['scores_stale'] = ( self::SCORE_MODEL !== $data['score_model'] ) && ! empty( $data['pairs'] );
        return $data;
    }

    /**
     * Liste PAGINÉE des paires détectées, prête à afficher.
     *
     * Existe parce que l'écran ne savait afficher QUE des groupes : une paire qui n'atteint
     * pas le seuil de regroupement était détectée, stockée, comptée… et invisible. C'est le
     * point que le readme promet (« une action recommandée par paire »).
     *
     * Applique les mêmes filets que les groupes (page dépubliée, page exclue, page déjà
     * redirigée, page d'événement) pour ne jamais afficher une paire qui n'existe plus.
     *
     * @param int  $offset
     * @param int  $limit
     * @param bool $only_ungrouped  true = ne renvoie que les paires qui ne sont PAS déjà
     *                              présentées dans un groupe (évite le doublon d'affichage).
     * @return array
     */
    public function get_pairs_page( $offset = 0, $limit = 20, $only_ungrouped = true ) {
        $offset = max( 0, (int) $offset );
        $limit  = max( 1, min( 100, (int) $limit ) );

        $data  = $this->get_pairs();
        $stale = ! empty( $data['scores_stale'] );
        $pairs = $data['pairs'];

        // Carte post_id => id du groupe qui l'affiche déjà.
        $grouped = array();
        if ( $only_ungrouped ) {
            $gdata = $this->get_groups();
            foreach ( (array) ( $gdata['groups'] ?? array() ) as $g ) {
                $gid = (string) ( $g['id'] ?? '' );
                if ( '' === $gid ) continue;
                foreach ( (array) ( $g['pages'] ?? array() ) as $pg ) {
                    $pid = (int) ( $pg['post_id'] ?? 0 );
                    if ( $pid ) { $grouped[ $pid ] = $gid; }
                }
            }
        }

        $rows = array();
        foreach ( $pairs as $p ) {
            $a = (int) ( $p['post_a'] ?? 0 );
            $b = (int) ( $p['post_b'] ?? 0 );
            if ( ! $a || ! $b ) continue;
            if ( ! $this->is_free_scope_pair( (array) $p ) ) continue;
            if ( in_array( (string) ( $p['status'] ?? 'active' ), array( 'dismissed', 'redirected', 'merge_pending' ), true ) ) continue;
            if ( 'publish' !== get_post_status( $a ) || 'publish' !== get_post_status( $b ) ) continue;
            if ( ! $this->is_cannibal_eligible( $a ) || ! $this->is_cannibal_eligible( $b ) ) continue;
            if ( $only_ungrouped && isset( $grouped[ $a ], $grouped[ $b ] ) && $grouped[ $a ] === $grouped[ $b ] ) continue;
            $rows[] = $p;
        }

        usort( $rows, function( $x, $y ) {
            return (int) ( $y['score'] ?? 0 ) - (int) ( $x['score'] ?? 0 );
        } );

        $total = count( $rows );
        $slice = array_slice( $rows, $offset, $limit );

        $out = array();
        foreach ( $slice as $p ) {
            $a   = (int) $p['post_a'];
            $b   = (int) $p['post_b'];
            $rec = ( ! $stale && isset( $p['recommendation'] ) && is_array( $p['recommendation'] ) ) ? $p['recommendation'] : array();

            // Score et recommandation ne sont PUBLIÉS que s'ils viennent du barème courant.
            // Sinon on n'affiche que des faits indépendants du barème (les deux pages, le
            // mot-clé commun, la similarité des titres) et l'écran invite à relancer.
            $score    = $stale ? null : (int) ( $p['score'] ?? 0 );
            $severity = 'unknown';
            if ( null !== $score ) {
                $severity = ( $score >= self::SCORE_CRITICAL ) ? 'critical' : ( ( $score >= self::SCORE_WARNING ) ? 'warning' : 'ok' );
            }

            $action = (string) ( $rec['action'] ?? '' );
            $out[]  = array(
                'pair_key'         => $this->pair_key( $a, $b ),
                'post_a'           => $a,
                'post_b'           => $b,
                // get_the_title() renvoie des ENTITÉS (wptexturize pose &rsquo;). Le rendu
                // ré-échappe côté client : sans décodage, le client lisait « d&rsquo;escalade »
                // en toutes lettres. On décode ici, le JS échappe ensuite (contexte texte).
                'title_a'          => $this->plain_title( $a ),
                'title_b'          => $this->plain_title( $b ),
                'url_a'            => get_permalink( $a ),
                'url_b'            => get_permalink( $b ),
                'keyword_match'    => (string) ( $p['keyword_match'] ?? '' ),
                'title_similarity' => (float) ( $p['title_similarity'] ?? 0 ),
                'methods'          => array_values( (array) ( $p['methods'] ?? array() ) ),
                'score'            => $score,
                'severity'         => $severity,
                'action'           => $action,
                'action_label'     => ( '' !== $action ) ? ( (string) ( $rec['label'] ?? $this->action_label( $action ) ) ) : '',
                'reason'           => (string) ( $rec['reason'] ?? '' ),
            );
        }

        return array(
            'pairs'        => $out,
            'total'        => $total,
            'offset'       => $offset,
            'limit'        => $limit,
            'has_more'     => ( $offset + $limit ) < $total,
            'scores_stale' => $stale,
            'score_model'  => (int) $data['score_model'],
        );
    }

    /* =========================================================================
     * AJAX HANDLERS
     * ====================================================================== */

    /**
     * AJAX: Run full scan.
     */
    public function ajax_scan() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        // v3.64.19 (DIAG cannibalisation) : message explicite — plus aucune branche d'erreur
        // opaque (« Échec » sans raison). La permission était l'unique wp_send_json_error vide.
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'You do not have permission to do this.' );

        // v3.64.19 (DIAG cannibalisation — fix #1, diagnostique) : le scan (O(n²) + réchauffage
        // cache/get_post sur le corpus embeddings) peut être lourd À FROID sur hébergement
        // mutualisé. Deux garde-fous :
        //   1) @set_time_limit(120) — best-effort : si la cause est un dépassement de
        //      max_execution_time (~30s), on lui laisse le temps de finir (mesuré ~32s à froid).
        //      Un VRAI timeout PHP est un fatal NON catchable → on le PRÉVIENT plutôt que le capturer.
        //   2) try/catch \Throwable — capture toute Error/Exception catchable (TypeError des helpers
        //      langue sur données prod, etc.) et renvoie la VRAIE raison au lieu de « Échec ».
        // Objectif : transformer le symptôme opaque en cause réelle. PAS d'archi async ici
        // (tenue en réserve tant que la cause n'est pas confirmée par le message réel / status code).
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Best-effort guard against a PHP fatal max_execution_time timeout on shared hosting; a real PHP timeout is non-catchable so it must be prevented, not caught. Guarded by function_exists and error-suppressed for hosts that disable it.
        if ( function_exists( 'set_time_limit' ) ) {
            // On ne RALLONGE que si l'hote est plus serre que nous, et on ne bride
            // JAMAIS un hote sans limite : set_time_limit() FIXE le budget, il ne
            // l'ajoute pas. L'ancien appel ramenait a 120 s un hebergeur qui en
            // accordait 300, et imposait une limite la ou il n'y en avait aucune.
            // La portee reste ce seul gestionnaire AJAX, jamais le chargement de
            // page ni le boot du plugin.
            $hts_max_exec = (int) ini_get( 'max_execution_time' );
            if ( $hts_max_exec > 0 && $hts_max_exec < 120 ) {
                @set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Scan de cannibalisation mesure a ~32 s a froid ; un vrai timeout PHP est un fatal NON rattrapable, on le previent au lieu de le capturer. Declenche a la main par un administrateur. Silencie : certains hebergeurs desactivent la fonction.
            }
        }

        try {
            $result = $this->run_scan();
        } catch ( \Throwable $e ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log(
                    'Cannibalization scan failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(),
                    'error', 'cannibalization'
                );
            }
            wp_send_json_error( $e->getMessage() !== '' ? $e->getMessage() : 'Erreur interne du scan.' );
        }

        wp_send_json_success( $result );
    }

    /**
     * v4.0.127 — Exclusion MANUELLE d'une page de la cannibalisation (bouton « Exclure »).
     * Pose le meta _hts_cannib_exclude=1, respecté par is_cannibal_eligible (scan + serve).
     * Pour les pages importantes/landings que la détection auto ne reconnaît pas (template par
     * défaut, indexées, hors menu — ex. /lp-fb/). Réversible (suppression du meta).
     */
    public function ajax_exclude_page() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'You do not have permission to do this.' );
        $post_id = absint( isset( $_POST['post_id'] ) ? $_POST['post_id'] : 0 );
        if ( ! $post_id || ! get_post( $post_id ) ) wp_send_json_error( 'Page not found.' );
        update_post_meta( $post_id, '_hts_cannib_exclude', 1 );
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'Cannibalisation : page #%d (%s) exclue manuellement.', $post_id, get_the_title( $post_id ) ), 'info', 'cannibalization' );
        }
        wp_send_json_success( array( 'post_id' => $post_id ) );
    }

    /**
     * AJAX : liste paginée des paires détectées (écran « Pages en concurrence »).
     *
     * Params (POST) :
     * - offset (int, défaut 0)
     * - limit  (int, défaut 20, plafonné à 50)
     * - scope  ('ungrouped' par défaut : masque les paires déjà présentées dans un groupe ;
     *           'all' : toutes les paires actives)
     */
    public function ajax_get_pairs() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'You do not have permission to do this.' );


        $offset = max( 0, isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0 );

        $limit  = max( 1, min( 50, isset( $_POST['limit'] ) ? (int) $_POST['limit'] : 20 ) );
        $scope  = sanitize_text_field( wp_unslash( $_POST['scope'] ?? 'ungrouped' ) );

        wp_send_json_success( $this->get_pairs_page( $offset, $limit, 'all' !== $scope ) );
    }

    /**
     * AJAX: Get stored groups with pagination and severity filter.
     *
     * Params (GET/POST):
     * - offset (int, default 0)
     * - limit  (int, default 20)
     * - severity (string: 'all'|'critical'|'warning', default 'all')
     *
     * Renvoie aussi `counts` (all / critical / warning) : les onglets étaient rendus UNE
     * fois côté serveur et plus jamais mis à jour, si bien qu'après une curation l'écran
     * pouvait afficher « Critical (1) » au-dessus d'une liste vide.
     *
     * Et `scores_stale` : quand les scores stockés viennent d'un barème précédent, le score,
     * la moyenne, la sévérité et le conseil sont RETIRÉS de la réponse. L'écran annonce au
     * client qu'il ne les montre pas tant que l'analyse n'a pas été relancée : il ne peut pas
     * les afficher quand même sur les cartes de groupe.
     */
    public function ajax_get_groups() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'You do not have permission to do this.' );

        $data     = $this->get_groups();
        $groups   = $data['groups'] ?? array();
        $stale    = ! empty( $data['scores_stale'] );

        if ( $stale ) {
            foreach ( $groups as &$hts_g ) {
                $hts_g['max_score'] = null;
                $hts_g['avg_score'] = null;
                $hts_g['severity']  = 'unknown';
                $hts_g['advice']    = '';
            }
            unset( $hts_g );
        }

        $counts = array(
            'all'      => count( $groups ),
            'critical' => count( array_filter( $groups, function( $g ) { return 'critical' === ( $g['severity'] ?? '' ); } ) ),
            'warning'  => count( array_filter( $groups, function( $g ) { return 'warning' === ( $g['severity'] ?? '' ); } ) ),
        );

        $offset   = max( 0, isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0 );

        $limit    = max( 1, min( 50, isset( $_POST['limit'] ) ? (int) $_POST['limit'] : 20 ) );
        $severity = sanitize_text_field( wp_unslash( $_POST['severity'] ?? 'all' ) );

        // Filter by severity
        if ( $severity !== 'all' ) {
            $groups = array_values( array_filter( $groups, function( $g ) use ( $severity ) {
                return ( $g['severity'] ?? '' ) === $severity;
            } ) );
        }

        $total_filtered = count( $groups );
        $page_groups    = array_slice( $groups, $offset, $limit );

        // Titres en texte brut : le rendu client ré-échappe (cf. plain_title()).
        foreach ( $page_groups as &$hts_pg ) {
            if ( ! empty( $hts_pg['pillar_title'] ) ) {
                $hts_pg['pillar_title'] = html_entity_decode( (string) $hts_pg['pillar_title'], ENT_QUOTES, 'UTF-8' );
            }
            if ( isset( $hts_pg['pages'] ) && is_array( $hts_pg['pages'] ) ) {
                foreach ( $hts_pg['pages'] as &$hts_pp ) {
                    if ( ! empty( $hts_pp['title'] ) ) {
                        $hts_pp['title'] = html_entity_decode( (string) $hts_pp['title'], ENT_QUOTES, 'UTF-8' );
                    }
                }
                unset( $hts_pp );
            }
        }
        unset( $hts_pg );

        wp_send_json_success( array(
            'groups'         => $page_groups,
            'total_filtered' => $total_filtered,
            'total_groups'   => $data['total_groups'] ?? 0,
            'total_pages'    => $data['total_pages'] ?? 0,
            'counts'         => $counts,
            'scores_stale'   => $stale,
            'scanned_at'     => $data['scanned_at'] ?? '',
            'offset'         => $offset,
            'limit'          => $limit,
            'has_more'       => ( $offset + $limit ) < $total_filtered,
        ) );
    }

    /**
     * AJAX : ignorer une paire (curation, non destructif).
     *
     * La paire passe en `dismissed` : elle disparaît du tableau et n'est plus regroupée
     * (build_groups + recompute_group_stats sautent les paires `dismissed`). Aucune page,
     * aucun contenu et aucune redirection ne sont touchés — c'est un simple marquage.
     *
     * ⚠️ Ce marquage est TERMINAL : scan() reporte le status existant sur la paire
     * re-détectée (`$new_pair['status'] = $old['status'] ?? 'active'`), donc un nouveau
     * scan ne la fait PAS réapparaître. Aucun chemin de code ne repasse une paire
     * `dismissed` en `active`. Toute chaîne client doit le dire ainsi.
     *
     * ⚠️ Les GROUPES sont reconstruits dans la foulée. Sans cela, marquer la paire ne
     * changeait rien à la liste des groupes (get_groups() sert GROUPS_OPTION tel quel) :
     * le client cliquait « Ce n'est pas un doublon », recevait « Paire ignorée », et
     * retrouvait exactement le même groupe avec exactement le même score et le même
     * bouton. Il pouvait recommencer indéfiniment : c'est le chemin « qui ramène au même
     * écran sans rien changer » que ce chantier devait supprimer.
     */
    public function ajax_dismiss() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'You do not have permission to do this.' );

        $pair_key = sanitize_text_field( isset( $_POST['pair_key'] ) ? wp_unslash( $_POST['pair_key'] ) : '' );
        if ( '' === $pair_key ) wp_send_json_error( __( 'Pair not specified.', 'hack-the-seo' ) );

        $data  = $this->get_pairs();
        $pairs = isset( $data['pairs'] ) && is_array( $data['pairs'] ) ? $data['pairs'] : array();

        $found = false;
        foreach ( $pairs as &$pair ) {
            if ( $this->pair_key( $pair['post_a'], $pair['post_b'] ) === $pair_key ) {
                $pair['status'] = 'dismissed';
                $found = true;
                break;
            }
        }
        unset( $pair );

        /*
         * v1.1.18 : un groupe est une chaine de paires (A-B, B-C) : le bouton « ce n'est pas
         * un doublon : C » visait la paire (pilier A, C), qui n'existe pas. On ecarte alors
         * les paires reelles qui relient C aux autres pages du groupe.
         */
        $page_id = isset( $_POST['page_id'] ) ? absint( $_POST['page_id'] ) : 0;
        if ( ! $found && $page_id > 0 ) {
            $ids    = array_map( 'intval', explode( '_', $pair_key ) );
            $groupe = array();
            foreach ( (array) ( $this->get_groups()['groups'] ?? array() ) as $g ) {
                $membres = array_map( 'intval', wp_list_pluck( (array) ( $g['pages'] ?? array() ), 'post_id' ) );
                if ( in_array( $page_id, $membres, true ) && ! array_diff( $ids, $membres ) ) {
                    $groupe = $membres;
                    break;
                }
            }
            foreach ( $pairs as &$pair ) {
                $a = (int) $pair['post_a'];
                $b = (int) $pair['post_b'];
                if ( ( 'dismissed' !== ( $pair['status'] ?? '' ) )
                    && ( ( $a === $page_id && in_array( $b, $groupe, true ) ) || ( $b === $page_id && in_array( $a, $groupe, true ) ) ) ) {
                    $pair['status'] = 'dismissed';
                    $found = true;
                }
            }
            unset( $pair );
        }

        if ( ! $found ) wp_send_json_error( __( 'Pair not specified.', 'hack-the-seo' ) );

        $data['pairs'] = $pairs;
        // `scores_stale` est une clé de SERVICE calculée par get_pairs() : elle n'a rien à
        // faire dans l'option persistée.
        unset( $data['scores_stale'] );
        update_option( self::PAIRS_OPTION, $data, false );

        $groups = $this->rebuild_groups_from_pairs( $pairs );

        wp_send_json_success( array(
            'action'       => 'dismiss',
            'pair_key'     => $pair_key,
            'total_groups' => count( $groups ),
        ) );
    }

    /**
     * Reconstruit et persiste les GROUPES à partir d'un jeu de paires à jour.
     *
     * Appelée après une curation (paire ignorée) : build_groups() saute les paires
     * `dismissed`, donc le groupe rétrécit ou se dissout, et la sévérité comme le score
     * maximum sont recalculés. On conserve l'horodatage du dernier scan et le numéro de
     * barème : une curation n'est pas un scan et ne doit pas se faire passer pour tel.
     *
     * @param array $pairs
     * @return array Groupes reconstruits.
     */
    private function rebuild_groups_from_pairs( array $pairs ) {
        $prev   = get_option( self::GROUPS_OPTION, array() );
        $groups = $this->build_groups( array_values( $pairs ) );

        update_option( self::GROUPS_OPTION, array(
            'groups'       => $groups,
            'total_groups' => count( $groups ),
            'total_pages'  => array_sum( array_column( $groups, 'page_count' ) ),
            'scanned_at'   => (string) ( is_array( $prev ) && isset( $prev['scanned_at'] ) ? $prev['scanned_at'] : '' ),
            'score_model'  => (int) ( is_array( $prev ) && isset( $prev['score_model'] ) ? $prev['score_model'] : 0 ),
        ), false );

        return $groups;
    }
}

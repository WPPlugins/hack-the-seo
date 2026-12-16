<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Impact Tracker — Visites des bots IA + visites humaines venues des chats IA.
 *
 * Extraction FR-28 (plugin gratuit). Deux classes, un seul fichier (budget FR-4) :
 *   - HTS_Impact_Tracker : détection des robots IA et SEO (server-side) ET
 *     pipeline VISITES (beacon JS + referrer), porté à l'identique de la
 *     version complète (décision Eric : « exactement le même code »).
 *   - HTS_AI_Crawl_Gap   : croisement « pages lues par les IA » × score GEO.
 *
 * DEUX PIPELINES, DEUX TABLES :
 *   - wp_hts_crawls : robots (User-Agent, `template_redirect`, zéro JS). Un
 *     `curl -A GPTBot https://votre-site/article/` suffit à produire une ligne.
 *   - wp_hts_visits : visiteurs HUMAINS arrivés depuis un chat IA (referrer,
 *     beacon public/js/hts-tracker.js → AJAX htsfree_track_visit). Schéma colonne à
 *     colonne IDENTIQUE à la version complète (v1.4) : au passage vers la
 *     version complète, celle-ci reprend les données sans aucune migration.
 *
 * Ce que le beacon envoie : post_id, referrer, temps actif, profondeur de
 * scroll. AJAX first-party uniquement (admin-ajax.php du site), aucun cookie,
 * aucune requête sortante, aucune donnée personnelle (l'IP ne sert qu'à un
 * rate-limit par transient et n'est jamais stockée).
 *
 * Écarts assumés vs la version complète :
 *   - Gate du beacon : la version complète le conditionne à hts_api_key ||
 *     hts_onboarding_done ; le gratuit est actif par défaut, débrayable via le
 *     réglage hts_free_visits_tracking ('1' par défaut).
 *   - Options propres au gratuit : hts_free_impact_table_version (version de
 *     table) et transient d'analytics hts_free_analytics_v1_{days} — jamais les
 *     clés de la version complète (aucune pollution croisée).
 *   - La création de propositions à partir des écarts est retirée (elle
 *     dépendait du moteur de propositions de la version complète).
 *
 * @package HackTheSEO
 * @since   1.0.0
 */

class HTSFree_Impact_Tracker {

    /**
     * Bump = re-passage de dbDelta. 2.0 : wp_hts_crawls seule (FR-28).
     * 2.1 : + wp_hts_visits (pipeline VISITES porté, schéma identique payant v1.4).
     */
    const TABLE_VERSION = '2.1';

    /** Action du nonce public du beacon — IDENTIQUE à la version complète. */
    const NONCE_ACTION = 'htsfree_impact_track';

    /** Cron de rotation/purge de wp_hts_crawls (whitelist hts_free_cron_hooks). */
    const CRON_ROTATE = 'htsfree_crawls_rotate';

    /** Rétention des lignes de crawl. */
    const RETENTION = '-13 months';

    /**
     * Moteurs IA identifiables par le referrer (humain arrivé depuis un chat IA).
     * Conservé comme catalogue de référence : sert aux libellés et reste exposé
     * via ai_source_slugs() / detect_ai_source().
     */
    private static $ai_sources = array(
        'chatgpt'    => array( 'chat.openai.com', 'chatgpt.com' ),
        'perplexity' => array( 'perplexity.ai' ),
        'claude'     => array( 'claude.ai', 'anthropic.com' ),
        'gemini'     => array( 'gemini.google.com', 'bard.google.com' ),
        'copilot'    => array( 'copilot.microsoft.com' ),
        'you'        => array( 'you.com' ),
        'phind'      => array( 'phind.com' ),
    );

    /**
     * Robots IA — sous-chaînes de User-Agent. C'EST le catalogue du différenciateur.
     * Chaque clé est un slug (aligné sur source_label), la valeur des motifs d'UA.
     */
    private static $ai_bots = array(
        // OAI-SearchBot : crawler de la recherche d'OpenAI, distinct de GPTBot
        // (entrainement) et de ChatGPT-User (navigation a la demande).
        'chatgpt'    => array( 'GPTBot', 'ChatGPT-User', 'OAI-SearchBot' ),
        // PerplexityBot indexe ; Perplexity-User va chercher la page quand un
        // humain pose la question. Deux agents distincts, deux usages.
        'perplexity' => array( 'PerplexityBot', 'Perplexity-User' ),
        // Les trois agents Anthropic actuels, plus deux formes historiques.
        'claude'     => array( 'ClaudeBot', 'Claude-User', 'Claude-SearchBot', 'Claude-Web', 'anthropic-ai' ),
        // Google n'expose AUCUN agent utilisateur propre a Gemini.
        // « Google-Extended doesn't have a separate HTTP request user agent
        // string. Crawling is done with existing Google user agent strings ;
        // the robots.txt user-agent token is used in a control capacity. »
        // Le motif « Google-Extended » ne pouvait donc jamais correspondre, et
        // « Gemini-Bot » n'existe pas dans la liste publiee par Google. Seul
        // Google-CloudVertexBot est un agent reel, envoye quand un agent
        // Vertex AI va chercher une page. Le trafic humain venant de
        // gemini.google.com reste detecte par le referrer ($ai_sources).
        'gemini'     => array( 'Google-CloudVertexBot' ),
        // Microsoft ne documente aucun agent propre a Copilot : ses passages se
        // font sous bingbot, qui est deja compte cote SEO. Plutot que de garder
        // « CopilotBot », un motif invente qui ne se declenchait jamais, on
        // n'annonce rien ici. Copilot reste detecte par le referrer.
        'copilot'    => array(),
        'cohere'     => array( 'cohere-ai' ),
        'meta'       => array( 'Meta-ExternalAgent', 'FacebookBot' ),
        // « Applebot-Extended does not crawl webpages » : c'est un jeton de
        // robots.txt, pas un agent. Le robot reel est Applebot, dont l'agent
        // contient « Applebot/x.y ». Attention a ne jamais raccourcir ce motif :
        // « Apple » seul capturerait AppleWebKit, donc tous les Safari et Chrome.
        'apple'      => array( 'Applebot' ),
        'common'     => array( 'CCBot', 'Bytespider', 'Diffbot' ),
    );

    /**
     * Metier reel de chaque robot, par motif d'agent utilisateur.
     *
     * Table REPRISE du harnais d'analyse de journaux (skills/ai-bot-log-forensics/
     * scripts/parse_logs.py, champ « purpose »), et non reecrite : deux tables
     * divergeraient, et c'est le chiffre rendu au client qui en paierait le prix.
     * Vocabulaire, tel quel :
     *   training   : collecte de corpus pour entrainer un modele
     *   search     : construction ou rafraichissement d'un index interroge au moment de repondre
     *   user_fetch : aller chercher la page MAINTENANT, parce qu'un humain vient de poser une question
     *   preview    : depliage de lien, ce n'est pas un signal IA
     *
     * Les motifs sont ordonnes du PLUS SPECIFIQUE au plus general : « applebot » est un
     * prefixe de « applebot-extended » et « mistralai » de « mistralai-user ». Le premier
     * motif trouve gagne, donc cet ordre n'est pas cosmetique.
     *
     * Releve des agents : 2026-09-08. Cette liste bouge, la re-verifier avant de la citer.
     */
    const BOT_PURPOSE_SURVEY = '2026-09-08';

    private static $bot_purposes = array(
        'google-cloudvertexbot' => 'user_fetch', // Google-CloudVertexBot (Google)
        'meta-externalfetcher'  => 'user_fetch', // meta-externalfetcher (Meta)
        'facebookexternalhit'   => 'preview', // facebookexternalhit (Meta)
        'meta-externalagent'    => 'training', // meta-externalagent (Meta)
        'applebot-extended'     => 'training', // Applebot-Extended (Apple)
        'claude-searchbot'      => 'search', // Claude-SearchBot (Anthropic)
        'perplexity-user'       => 'user_fetch', // Perplexity-User (Perplexity)
        'google-extended'       => 'training', // Google-Extended (Google)
        'webzio-extended'       => 'training', // Webzio-Extended (Webz.io)
        'mistralai-user'        => 'user_fetch', // MistralAI-User (Mistral AI)
        'oai-searchbot'         => 'search', // OAI-SearchBot (OpenAI)
        'perplexitybot'         => 'search', // PerplexityBot (Perplexity)
        'chatgpt-user'          => 'user_fetch', // ChatGPT-User (OpenAI)
        'anthropic-ai'          => 'training', // anthropic-ai (legacy) (Anthropic)
        'tiktokspider'          => 'training', // TikTokSpider (ByteDance)
        'imagesiftbot'          => 'training', // ImagesiftBot (Hive)
        'claude-user'           => 'user_fetch', // Claude-User (Anthropic)
        'googleother'           => 'training', // GoogleOther (Google)
        'facebookbot'           => 'training', // FacebookBot (Meta)
        'claude-web'            => 'user_fetch', // claude-web (legacy) (Anthropic)
        'bytespider'            => 'training', // Bytespider (ByteDance)
        'claudebot'             => 'training', // ClaudeBot (Anthropic)
        'googlebot'             => 'search', // Googlebot (Google)
        'amazonbot'             => 'search', // Amazonbot (Amazon)
        'cohere-ai'             => 'user_fetch', // cohere-ai (Cohere)
        'mistralai'             => 'training', // MistralAI (other) (Mistral AI)
        'omgilibot'             => 'training', // Omgilibot (Webz.io)
        'applebot'              => 'search', // Applebot (Apple)
        'deepseek'              => 'training', // DeepSeek (undocumented) (DeepSeek)
        'timpibot'              => 'training', // Timpibot (Timpi)
        'petalbot'              => 'search', // PetalBot (Huawei)
        'bingbot'               => 'search', // Bingbot (Microsoft)
        'xai-bot'               => 'training', // xAI-Bot (xAI)
        'grokbot'               => 'user_fetch', // GrokBot (xAI)
        'diffbot'               => 'training', // Diffbot (Diffbot)
        'gptbot'                => 'training', // GPTBot (OpenAI)
        'youbot'                => 'search', // YouBot (You.com)
        'ccbot'                 => 'training', // CCBot (Common Crawl)
    );

    /**
     * Metier d'un passage, deduit de son AGENT UTILISATEUR.
     *
     * Pourquoi l'agent et pas bot_source : un bucket bot_source vaut pour un
     * FOURNISSEUR, et un fournisseur fait les trois metiers a la fois. « chatgpt »
     * reunit GPTBot (entrainement), ChatGPT-User (reponse a la demande) et
     * OAI-SearchBot (index de recherche) ; « claude » reunit ClaudeBot, Claude-User
     * et Claude-SearchBot. Deduire un metier d'un bucket reviendrait a presenter
     * comme precis un chiffre qui ne l'est pas — exactement le defaut qu'on corrige.
     * L'agent utilisateur, lui, nomme l'agent exact, et la table hts_crawls le garde.
     *
     * @param string $ua Agent utilisateur tel qu'il a ete enregistre.
     * @return string 'training'|'search'|'user_fetch'|'preview', ou '' si inconnu.
     *                Une chaine VIDE n'est pas un metier : l'appelant doit la compter
     *                a part et ne jamais la ranger d'office dans un des quatre.
     */
    public static function ua_purpose( $ua ) {
        $ua = strtolower( (string) $ua );
        if ( '' === $ua ) {
            return '';
        }
        foreach ( self::$bot_purposes as $motif => $metier ) {
            if ( false !== strpos( $ua, $motif ) ) {
                return $metier;
            }
        }
        return '';
    }

    /**
     * Ventile des passages par metier, a partir de couples agent utilisateur => nombre.
     *
     * Methode PURE : aucune requete, aucun effet de bord, donc mesurable telle quelle.
     *
     * Ce que cette methode REFUSE de faire : repartir les passages non reconnus sur les
     * quatre metiers, et calculer une part sur un total qui les inclurait. Un passage dont
     * l'agent est inconnu ou vide (lignes anterieures a l'enregistrement de l'agent) est
     * compte dans « unknown », et les parts sont calculees sur les seuls passages CLASSES.
     * Une part inventee sur un denominateur gonfle est pire que l'absence de part.
     *
     * @param array $par_ua Paires agent utilisateur => nombre de passages.
     * @return array { by_purpose: array, classified: int, unknown: int }
     */
    public static function ventile_par_metier( $par_ua ) {
        $metiers = array( 'user_fetch' => 0, 'search' => 0, 'training' => 0, 'preview' => 0 );
        $unknown = 0;
        foreach ( (array) $par_ua as $ua => $n ) {
            $n = (int) $n;
            if ( $n <= 0 ) { continue; }
            $m = self::ua_purpose( $ua );
            if ( '' === $m || ! isset( $metiers[ $m ] ) ) { $unknown += $n; continue; }
            $metiers[ $m ] += $n;
        }
        $classes = array_sum( $metiers );
        $out = array();
        foreach ( $metiers as $m => $n ) {
            $out[ $m ] = array(
                'crawls' => $n,
                // Part calculee sur les passages CLASSES, jamais sur le total brut.
                'share'  => $classes > 0 ? round( $n / $classes, 3 ) : 0.0,
            );
        }
        return array( 'by_purpose' => $out, 'classified' => $classes, 'unknown' => $unknown );
    }

    /**
     * Robots des moteurs classiques — détectés à côté des IA pour l'analyse de crawl.
     * Séparés de $ai_bots pour pouvoir distinguer IA et SEO.
     */
    private static $seo_bots = array(
        'googlebot'  => array( 'Googlebot', 'Googlebot-Image', 'Googlebot-Video', 'Googlebot-News', 'Storebot-Google', 'Google-InspectionTool' ),
        'bingbot'    => array( 'bingbot', 'msnbot', 'BingPreview' ),
        'yandex'     => array( 'YandexBot', 'YandexImages', 'YandexMobileBot' ),
        'baidu'      => array( 'Baiduspider' ),
        'duckduckgo' => array( 'DuckDuckBot' ),
        'semrush'    => array( 'SemrushBot' ),
        'ahrefs'     => array( 'AhrefsBot' ),
        'moz'        => array( 'DotBot', 'rogerbot' ),
        'screaming'  => array( 'Screaming Frog' ),
    );

    const BOT_CAT_AI  = 'ai';
    const BOT_CAT_SEO = 'seo';

    /* ══════════════════════════════════════════════════════════════
     *  INIT
     * ══════════════════════════════════════════════════════════════ */

    public function init() {
        // Création / mise à jour des tables.
        add_action( 'admin_init', array( $this, 'maybe_create_table' ) );

        // Beacon front (visites humaines). Gate FREE : actif par défaut,
        // débrayable — remplace le gate payant hts_api_key || hts_onboarding_done
        // (le gratuit ne demande aucun compte).
        if ( get_option( 'htsfree_visits_tracking', '1' ) === '1' ) {
            add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_tracker' ) );
        }

        // AJAX du beacon (public : nopriv pour les visiteurs, priv pour les connectés).
        add_action( 'wp_ajax_htsfree_track_visit',        array( $this, 'ajax_track' ) );
        add_action( 'wp_ajax_nopriv_htsfree_track_visit', array( $this, 'ajax_track' ) );

        // Détection des robots, server-side, sur chaque page publique.
        add_action( 'template_redirect', array( $this, 'detect_ai_bot' ), 1 );

        // AJAX admin : données d'impact pour le panneau SEO.
        add_action( 'wp_ajax_htsfree_impact_data', array( $this, 'ajax_impact_data' ) );

        // Rotation hebdomadaire de wp_hts_crawls.
        add_action( self::CRON_ROTATE, array( $this, 'cleanup_old_data' ) );
        if ( ! wp_next_scheduled( self::CRON_ROTATE ) ) {
            wp_schedule_event( time() + 3600, 'weekly', self::CRON_ROTATE );
        }
    }

    /* ══════════════════════════════════════════════════════════════
     *  TABLE
     * ══════════════════════════════════════════════════════════════ */

    public function maybe_create_table() {
        // Clé PROPRE au gratuit : « hts_impact_table_version » est lue par la
        // version complète (gate version_compare >= 1.4). L'écrire ici ferait
        // court-circuiter sa propre création de wp_hts_visits au retour vers le
        // payant → beacon et lecteurs sur une table absente. Même règle que
        // pour IndexNow : le gratuit n'écrit JAMAIS une option lue par le payant.
        // Cast explicite : version_compare() sur un non-scalaire est fatal en PHP 8.
        $installed = (string) get_option( 'htsfree_impact_table_version', '0' );

        global $wpdb;

        if ( version_compare( $installed, self::TABLE_VERSION, '>=' ) ) {
            // L'option seule ne suffit pas : si les tables ont été droppées de
            // l'extérieur (optimiseur BDD, migration, suppression manuelle),
            // l'early-return les rendrait irrécupérables et chaque insert serait
            // silencieusement perdu. On ne court-circuite que si les DEUX tables
            // existent réellement. Coût nul en régime normal : ces 2 SHOW TABLES
            // ne s'exécutent que dans admin_init.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence probe on the plugin's own tables; the name is bound via $wpdb->prepare( %s ) and no core API lists custom tables.
            $visits_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'hts_visits' ) );
            $crawls_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'hts_crawls' ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if ( $visits_exists && $crawls_exists ) {
                return;
            }
            // Sinon : on continue vers dbDelta (idempotent) qui recrée le manquant.
        }

        $charset = $wpdb->get_charset_collate();

        // Table des visites humaines — SCHÉMA IDENTIQUE colonne à colonne à la
        // version complète (v1.4) : la donnée est PARTAGÉE, le payant la reprend
        // telle quelle (son dbDelta ne migre rien).
        $visits_table = $wpdb->prefix . 'hts_visits';
        $sql1 = "CREATE TABLE {$visits_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            visited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            referrer VARCHAR(500) DEFAULT '',
            ai_source VARCHAR(30) DEFAULT '',
            active_time INT UNSIGNED DEFAULT 0 COMMENT 'seconds',
            scroll_depth TINYINT UNSIGNED DEFAULT 0 COMMENT '0-100 percent',
            is_ai TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_post_date (post_id, visited_at),
            KEY idx_ai_date (is_ai, visited_at),
            KEY idx_post_ai (post_id, is_ai, visited_at),
            KEY idx_visited (visited_at),
            KEY idx_visited_engaged (visited_at, post_id, active_time, scroll_depth, is_ai)
        ) {$charset};";

        $crawls_table = $wpdb->prefix . 'hts_crawls';
        $sql = "CREATE TABLE {$crawls_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            crawled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            bot_source VARCHAR(30) NOT NULL DEFAULT '',
            bot_category VARCHAR(10) NOT NULL DEFAULT 'ai' COMMENT 'ai or seo',
            status_code SMALLINT UNSIGNED NOT NULL DEFAULT 200,
            response_ms INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'server response time ms',
            user_agent VARCHAR(500) DEFAULT '',
            PRIMARY KEY (id),
            KEY idx_post_date (post_id, crawled_at),
            KEY idx_bot_date (bot_source, crawled_at),
            KEY idx_post_bot (post_id, bot_source, crawled_at),
            KEY idx_cat_date (bot_category, crawled_at),
            KEY idx_crawled (crawled_at)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql1 );
        dbDelta( $sql );

        update_option( 'htsfree_impact_table_version', self::TABLE_VERSION, false );
    }

    private function table() {
        global $wpdb;
        return $wpdb->prefix . 'hts_visits';
    }

    private function crawl_table() {
        global $wpdb;
        return $wpdb->prefix . 'hts_crawls';
    }

    /* ══════════════════════════════════════════════════════════════
     *  DÉTECTION DES ROBOTS (server-side, template_redirect)
     * ══════════════════════════════════════════════════════════════ */

    /**
     * Détecte les robots IA et SEO via le User-Agent sur chaque page singulière.
     * Écrit dans wp_hts_crawls (bot_category, status_code, response_ms).
     * Plafonné : 1 crawl par robot et par page et par heure.
     *
     * 100 % server-side : aucun JavaScript n'est nécessaire.
     */
    public function detect_ai_bot() {
        if ( is_admin() || ! is_singular() ) return;
        $this->record_crawl( get_queried_object() );
    }

    /**
     * v1.1.18 : passage d'un robot sur la version Markdown (.md) d'un contenu.
     *
     * Les URL .md sont servies avant template_redirect (puis exit) : detect_ai_bot()
     * ne les voyait jamais, alors que c'est le format servi aux agents IA. Meme
     * ligne que pour la page HTML (meme contenu, meme table).
     *
     * @param WP_Post $post Contenu servi.
     * @return void
     */
    public static function track_markdown_visit( $post ) {
        ( new self() )->record_crawl( $post );
    }

    /**
     * Enregistre le passage d'un robot IA ou SEO sur un contenu publie.
     *
     * @param mixed $post Contenu (WP_Post attendu).
     * @return void
     */
    public function record_crawl( $post ) {
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        if ( empty( $ua ) ) return;

        // Robots IA d'abord, puis robots SEO. Le match (stripos en mémoire) est
        // gratuit : on l'exécute AVANT le get_option, sinon on paie 1 SELECT par
        // page vue pour TOUT le trafic non-bot (l'option n'est pas autoloadée par
        // défaut → miss du cache alloptions à chaque requête). Comportement
        // inchangé : aucune ligne n'est écrite tant que l'option n'est pas '1',
        // et le trafic humain sort ici sans jamais toucher les options.
        $bot_source   = $this->match_ai_bot( $ua );
        $bot_category = self::BOT_CAT_AI;

        if ( ! $bot_source ) {
            $bot_source   = $this->match_seo_bot( $ua );
            $bot_category = self::BOT_CAT_SEO;
        }

        if ( ! $bot_source ) return;

        if ( get_option( 'htsfree_module_impact_tracker', '1' ) !== '1' ) return;

        if ( ! $post || ! isset( $post->ID, $post->post_status ) || $post->post_status !== 'publish' ) return;

        // Plafond : 1 crawl par robot + page par heure. Le transient n'est posé
        // qu'APRÈS un INSERT réussi (plus bas) : si la table est absente (fenêtre
        // juste après une activation WP-CLI, avant tout admin_init) ou si l'INSERT
        // échoue, le prochain hit du même bot doit pouvoir réessayer au lieu d'être
        // bloqué 1 h sur un échec silencieux — sinon double perte : le hit ET
        // l'heure qui suit pour la même paire bot+page.
        // v1.1.18 : le plafond vaut par AGENT, pas par famille. GPTBot, OAI-SearchBot et
        // ChatGPT-User partagent la famille « chatgpt » : un passage de GPTBot masquait
        // pendant une heure celui d'OAI-SearchBot sur la meme page (metiers differents).
        $rl_key = 'htsfree_cr_' . substr( md5( $this->matched_agent( $ua ) . '|' . $post->ID ), 0, 12 );
        if ( get_transient( $rl_key ) ) return;

        // Temps de réponse (depuis le démarrage de PHP).
        $response_ms = 0;
        if ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
            $response_ms = (int) round( ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000 );
        }

        // Code HTTP que WordPress s'apprête à envoyer (à template_redirect : 200 en général).
        $status_code = http_response_code();
        if ( ! $status_code ) $status_code = 200;

        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; $wpdb->insert() binds every column value through the API and caching does not apply to a write.
        $inserted = $wpdb->insert( $this->crawl_table(), array(
            'post_id'      => $post->ID,
            'crawled_at'   => current_time( 'mysql' ),
            'bot_source'   => $bot_source,
            'bot_category' => $bot_category,
            'status_code'  => $status_code,
            'response_ms'  => $response_ms,
            'user_agent'   => mb_substr( $ua, 0, 500 ),
        ), array( '%d', '%s', '%s', '%s', '%d', '%d', '%s' ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        // Plafond horaire posé seulement si la ligne a bien été écrite.
        if ( $inserted ) {
            set_transient( $rl_key, 1, 3600 );
        }
    }

    /**
     * Match User-Agent against known AI bot patterns.
     *
     * @param string $ua User-Agent string.
     * @return string|false Bot source slug or false.
     */
    public function match_ai_bot( $ua ) {
        foreach ( self::$ai_bots as $slug => $patterns ) {
            foreach ( $patterns as $pattern ) {
                if ( stripos( $ua, $pattern ) !== false ) {
                    return $slug;
                }
            }
        }
        return false;
    }

    /**
     * Match User-Agent against known SEO/search engine bot patterns.
     *
     * @param string $ua User-Agent string.
     * @return string|false Bot source slug or false.
     */
    /**
     * v1.1.18 : motif d'agent reconnu dans le User-Agent (« OAI-SearchBot »...).
     *
     * @param string $ua User-Agent.
     * @return string Motif, ou le User-Agent lui-meme a defaut.
     */
    private function matched_agent( $ua ) {
        foreach ( array_merge( array_values( self::$ai_bots ), array_values( self::$seo_bots ) ) as $patterns ) {
            foreach ( $patterns as $pattern ) {
                if ( stripos( $ua, $pattern ) !== false ) {
                    return strtolower( $pattern );
                }
            }
        }
        return (string) $ua;
    }

    public function match_seo_bot( $ua ) {
        foreach ( self::$seo_bots as $slug => $patterns ) {
            foreach ( $patterns as $pattern ) {
                if ( stripos( $ua, $pattern ) !== false ) {
                    return $slug;
                }
            }
        }
        return false;
    }

    /**
     * Get the category of a bot slug.
     *
     * @param string $slug Bot source slug.
     * @return string 'ai' or 'seo'.
     */
    public static function bot_category( $slug ) {
        if ( isset( self::$ai_bots[ $slug ] ) )  return self::BOT_CAT_AI;
        if ( isset( self::$seo_bots[ $slug ] ) ) return self::BOT_CAT_SEO;
        return self::BOT_CAT_AI; // défaut
    }

    /**
     * Identifie le moteur IA d'origine à partir d'un referrer.
     *
     * @param string $referrer
     * @return string Slug du moteur, ou '' si le referrer n'est pas un moteur IA connu.
     */
    public function detect_ai_source( $referrer ) {
        if ( empty( $referrer ) ) return '';

        // Comparaison sur le NOM D'HÔTE seul. Un strpos sur l'URL entière comptait
        // comme « citation IA » n'importe quelle URL contenant la sous-chaîne
        // ailleurs que dans le domaine (chemin, paramètres) : par exemple
        // https://exemple.fr/comparatif-perplexity.ai-vs-chatgpt.com/ ou toute URL
        // contenant « you.com ». Le chiffre central du produit était donc gonflé.
        $host = wp_parse_url( $referrer, PHP_URL_HOST );
        if ( empty( $host ) ) return '';
        $host = strtolower( $host );

        foreach ( self::$ai_sources as $slug => $patterns ) {
            foreach ( $patterns as $pattern ) {
                // Domaine exact ou sous-domaine (www.perplexity.ai, etc.).
                if ( $host === $pattern || substr( $host, - ( strlen( $pattern ) + 1 ) ) === '.' . $pattern ) {
                    return $slug;
                }
            }
        }
        return '';
    }

    /* ══════════════════════════════════════════════════════════════
     *  SCRIPT DE TRACKING FRONT (visites humaines) — porté du payant :278-298
     * ══════════════════════════════════════════════════════════════ */

    public function enqueue_tracker() {
        if ( ! is_singular() ) return;
        if ( is_admin() ) return;
        $post = get_queried_object();
        if ( ! $post || $post->post_status !== 'publish' ) return;
        if ( get_option( 'htsfree_module_impact_tracker', '1' ) !== '1' ) return;

        wp_enqueue_script(
            'htsfree-impact-tracker',
            HTSFREE_URL . 'public/js/hts-tracker.js',
            array(),
            HTSFREE_VERSION,
            true
        );

        // Pas de nonce ici : cet endpoint est un compteur public anonyme et le
        // nonce, inline dans le HTML public, ne protège rien. Pire, un cache de
        // page (WP Rocket, CDN) fige ce nonce : une fois expiré (12-24 h) il fait
        // rejeter 100 % des visites en silence. On s'appuie côté serveur sur le
        // rate-limit IP + la vérification « post publié » + un contrôle
        // same-origin (ajax_track), pattern des plugins de statistiques WP.
        wp_localize_script( 'htsfree-impact-tracker', 'htsFreeTrack', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'postId'  => $post->ID,
        ) );
    }

    /* ══════════════════════════════════════════════════════════════
     *  AJAX : ENREGISTRER UNE VISITE (humaine, beacon) — payant :304-342
     * ══════════════════════════════════════════════════════════════ */

    public function ajax_track() {
        // Interrupteur client. L'écran Réglages SEO (onglet AI) promet « décoché =
        // plus aucun enregistrement » et écrit les DEUX clés ; le gate n'existait
        // que sur l'injection du beacon (init/enqueue_tracker), donc un POST direct
        // vers admin-ajax.php continuait de remplir wp_hts_visits alors que le
        // client croyait avoir tout coupé. Défauts inchangés ('1') : aucun effet
        // sur une installation nominale.
        if ( get_option( 'htsfree_visits_tracking', '1' ) !== '1'
            || get_option( 'htsfree_module_impact_tracker', '1' ) !== '1' ) {
            wp_send_json_error( 'disabled' );
        }

        // Endpoint public anonyme de comptage : PAS de nonce (il est inline dans
        // le HTML public — donc figé par tout cache de page et inexploitable une
        // fois expiré, ce qui perdait 100 % des visites en silence). On garde à
        // la place le contrôle same-origin + la vérification « post publié » +
        // le rate-limit IP ci-dessous, pattern des plugins de statistiques WP.
        if ( ! $this->is_same_origin_request() ) {
            wp_send_json_error( 'origin' );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public anonymous tracking beacon (wp_ajax_nopriv); a nonce is unusable behind page caches. Protected by same-origin check + per-IP rate limit + published-post check; values sanitized (absint/esc_url_raw).
        $post_id      = isset( $_POST['post_id'] )      ? absint( $_POST['post_id'] )      : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public anonymous tracking beacon (wp_ajax_nopriv); a nonce is unusable behind page caches. Protected by same-origin check + per-IP rate limit + published-post check; values sanitized (absint/esc_url_raw).
        $active_time  = isset( $_POST['active_time'] )  ? min( 3600, absint( $_POST['active_time'] ) ) : 0; // v1.1.24 : capped at one hour.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public anonymous tracking beacon (wp_ajax_nopriv); a nonce is unusable behind page caches. Protected by same-origin check + per-IP rate limit + published-post check; values sanitized (absint/esc_url_raw).
        $scroll_depth = isset( $_POST['scroll_depth'] ) ? min( 100, absint( $_POST['scroll_depth'] ) ) : 0;
        // is_scalar obligatoire : posté sous la forme referrer[]=x, wp_unslash()
        // renvoie un tableau et esc_url_raw() part en TypeError fatale (PHP 8),
        // donc HTTP 500 + trace dans le journal d'erreurs à chaque requête forgée.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public anonymous tracking beacon (wp_ajax_nopriv); a nonce is unusable behind page caches. Protected by same-origin check + per-IP rate limit + published-post check; values sanitized (absint/esc_url_raw).
        $referrer     = ( isset( $_POST['referrer'] ) && is_scalar( $_POST['referrer'] ) ) ? esc_url_raw( wp_unslash( (string) $_POST['referrer'] ) ) : '';

        // Durci : le beacon n'est enqueue que sur des posts publiés ; on refuse
        // ici tout post_id qui n'est pas un contenu publié (brouillon, privé,
        // corbeille, inexistant) au lieu du simple get_post() d'origine.
        // v1.1.24 : only content WordPress shows to the public (published and of a viewable type).
        $post = $post_id ? get_post( $post_id ) : null;
        if ( ! $post || ! is_post_publicly_viewable( $post ) ) {
            wp_send_json_error( 'invalid_post' );
        }

        // Rate limit : 1 visite max par IP + page par 30 minutes (transient hts_vrl_*).
        $ip_hash       = wp_hash( $this->get_visitor_ip() . '|' . $post_id ); // v1.1.18 : empreinte salee.
        $transient_key = 'htsfree_vrl_' . substr( $ip_hash, 0, 16 );
        if ( get_transient( $transient_key ) ) {
            // v1.1.24 : updates have their own hourly budget, like inserts.
            if ( ! $this->consume_write_budget( 'maj' ) ) {
                wp_send_json_error( 'busy' );
            }
            $this->update_engagement( $post_id, $referrer, $active_time, $scroll_depth );
            wp_send_json_success( 'updated' );
        }

        // Plafond GLOBAL d'écritures par heure, indépendant de l'IP. Le rate-limit
        // ci-dessus est indexé sur une IP que l'appelant peut faire varier (en-têtes
        // de proxy) : il ne borne donc PAS le volume. Sans ce plafond, un POST en
        // boucle sur cet endpoint public fait grossir wp_hts_visits (données gardées
        // 13 mois) ET wp_options (2 lignes de transient par requête) sans limite.
        // Valeur volontairement large : le trafic légitime ne l'atteint pas (au plus
        // 1 écriture par IP + page et par 30 min) et le filtre permet de la relever
        // sur un très gros site. Au-delà, la visite est simplement non comptée.
        if ( ! $this->consume_write_budget() ) {
            wp_send_json_error( 'busy' );
        }

        set_transient( $transient_key, 1, 1800 );

        $ai_source = $this->detect_ai_source( $referrer );
        $is_ai     = $ai_source !== '' ? 1 : 0;

        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; $wpdb->insert() binds every column value through the API and caching does not apply to a write.
        $wpdb->insert( $this->table(), array(
            'post_id'      => $post_id,
            'visited_at'   => current_time( 'mysql' ),
            'referrer'     => mb_substr( $referrer, 0, 500 ),
            'ai_source'    => $ai_source,
            'active_time'  => $active_time,
            'scroll_depth' => $scroll_depth,
            'is_ai'        => $is_ai,
        ), array( '%d', '%s', '%s', '%s', '%d', '%d', '%d' ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        wp_send_json_success( 'tracked' );
    }

    /**
     * Budget d'écritures de visites pour l'heure en cours (compteur transient).
     *
     * @return bool true si l'écriture est autorisée (le compteur est alors consommé).
     */
    private function consume_write_budget( $nature = 'ins' ) {
        /**
         * Nombre maximum de visites enregistrées par heure, tous visiteurs confondus.
         *
         * @param int $cap Plafond horaire (défaut 2000).
         */
        $cap = (int) apply_filters( 'htsfree_visits_hourly_cap', 2000 );
        if ( $cap <= 0 ) {
            $cap = 2000;
        }

        $key   = 'htsfree_vbudget_' . gmdate( 'YmdH' ) . ( 'ins' === $nature ? '' : '_' . $nature );
        $count = (int) get_transient( $key );
        if ( $count >= $cap ) {
            return false;
        }
        set_transient( $key, $count + 1, 2 * HOUR_IN_SECONDS );
        return true;
    }

    private function update_engagement( $post_id, $referrer, $active_time, $scroll_depth ) {
        global $wpdb;
        $vt = $this->table();
        // Même horloge que l'écriture. Les lignes sont datées avec
        // current_time('mysql') (heure locale WP) ; comparer avec NOW() (heure du
        // serveur MySQL, en général UTC) faisait échouer cet UPDATE à TOUS les
        // coups dans les fuseaux en décalage négatif — temps de lecture et
        // profondeur de scroll perdus en silence. La borne est donc calculée en
        // PHP, sur la même horloge que visited_at.
        $since = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - 30 * MINUTE_IN_SECONDS );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; {$vt} is $wpdb->prefix plus a fixed literal and every value is bound via $wpdb->prepare(). Caching does not apply to an UPDATE.
        $wpdb->query( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$vt} is $wpdb->prefix . 'hts_visits' (fixed literal); values are passed via placeholders.
            "UPDATE {$vt} SET active_time = GREATEST(active_time, %d), scroll_depth = GREATEST(scroll_depth, %d)
             WHERE post_id = %d AND referrer = %s AND visited_at > %s
             ORDER BY id DESC LIMIT 1",
            $active_time, $scroll_depth, $post_id, mb_substr( $referrer, 0, 500 ), $since
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * IP du visiteur — ne sert QU'AU rate-limit (hashée dans une clé de
     * transient), jamais stockée en base.
     */
    private function get_visitor_ip() {
        $headers = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR' );
        foreach ( $headers as $h ) {
            if ( ! empty( $_SERVER[ $h ] ) ) {
                $ip    = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $h ] ) ) );
                $clean = trim( $ip[0] );
                if ( filter_var( $clean, FILTER_VALIDATE_IP ) ) {
                    return $clean;
                }
            }
        }
        return '0.0.0.0';
    }

    /**
     * Contrôle same-origin du beacon (remplace le nonce sur cet endpoint public).
     *
     * Le beacon est un POST first-party (sendBeacon / XHR depuis la page). On
     * vérifie que l'en-tête Origin — ou, à défaut, Referer — pointe bien vers le
     * site : un navigateur envoie toujours Origin sur un POST, et une requête
     * forgée depuis un site tiers portera l'origine de l'attaquant (rejetée).
     *
     * Volontairement tolérant : si NI Origin NI Referer ne sont présents
     * (certains navigateurs/proxys les suppriment), on laisse passer — le
     * rate-limit par IP borne alors les abus, et l'objectif du correctif est de
     * NE PAS reperdre de visites légitimes. Aucune requête sortante.
     *
     * @return bool true si la requête peut être comptée.
     */
    private function is_same_origin_request() {
        $allowed = array();
        foreach ( array( home_url(), site_url() ) as $u ) {
            $h = wp_parse_url( $u, PHP_URL_HOST );
            if ( $h ) { $allowed[] = strtolower( $h ); }
        }
        if ( ! empty( $_SERVER['HTTP_HOST'] ) ) {
            $req = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) );
            $req = preg_replace( '/:\d+$/', '', $req ); // sans le port
            if ( $req ) { $allowed[] = $req; }
        }
        if ( empty( $allowed ) ) return true; // pas de référence fiable → ne pas bloquer

        if ( ! empty( $_SERVER['HTTP_ORIGIN'] ) ) {
            $candidate = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) );
        } elseif ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
            $candidate = sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
        } else {
            return true; // ni Origin ni Referer → borné par le rate-limit IP
        }

        $cand_host = wp_parse_url( sanitize_text_field( $candidate ), PHP_URL_HOST );
        if ( empty( $cand_host ) ) return true;
        return in_array( strtolower( $cand_host ), $allowed, true );
    }

    /* ══════════════════════════════════════════════════════════════
     *  STATS
     * ══════════════════════════════════════════════════════════════ */

    /**
     * Stats d'une page, pour le panneau SEO — visites (payant :385-421) + crawls.
     * Les clés ai_crawls_30d / seo_crawls_30d / last_crawl du free sont conservées.
     */
    public function get_post_stats( $post_id ) {
        global $wpdb;
        $table = $this->table();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; the interpolated name is $wpdb->prefix plus an internal fixed literal and every user value is bound via $wpdb->prepare(). No core API exists for this table and row caching is not applicable to these on-demand admin reads.
        $totals = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$table} is $wpdb->prefix . 'hts_visits' (fixed literal).
            "SELECT COUNT(*) AS total_visits, SUM(is_ai) AS ai_visits,
                    AVG(LEAST(active_time, 3600)) AS avg_active_time, AVG(scroll_depth) AS avg_scroll_depth
            FROM {$table} WHERE post_id = %d", $post_id
        ) );

        $d30 = $wpdb->get_row( $wpdb->prepare(
            "SELECT COUNT(*) AS total_30d, SUM(is_ai) AS ai_30d
             FROM {$table} WHERE post_id = %d AND visited_at > DATE_SUB(NOW(), INTERVAL 30 DAY)", $post_id
        ) );

        $sources = $wpdb->get_results( $wpdb->prepare(
            "SELECT ai_source, COUNT(*) AS cnt FROM {$table}
             WHERE post_id = %d AND is_ai = 1 AND visited_at > DATE_SUB(NOW(), INTERVAL 30 DAY)
             GROUP BY ai_source ORDER BY cnt DESC", $post_id
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $ai_sources = array();
        foreach ( $sources as $s ) { $ai_sources[ $s->ai_source ] = (int) $s->cnt; }

        $crawls = $this->get_post_crawl_stats( $post_id );

        return array(
            'total_visits'     => (int) ( $totals->total_visits ?? 0 ),
            'ai_visits'        => (int) ( $totals->ai_visits ?? 0 ),
            'avg_active_time'  => round( (float) ( $totals->avg_active_time ?? 0 ) ),
            'avg_scroll_depth' => round( (float) ( $totals->avg_scroll_depth ?? 0 ) ),
            'total_visits_30d' => (int) ( $d30->total_30d ?? 0 ),
            'ai_visits_30d'    => (int) ( $d30->ai_30d ?? 0 ),
            'ai_sources'       => $ai_sources,
            'crawls'           => $crawls,
            // Clés historiques du free (rétro-compat de l'extrait).
            'ai_crawls_30d'    => (int) ( $crawls['cat_totals']['ai'] ?? 0 ),
            'seo_crawls_30d'   => (int) ( $crawls['cat_totals']['seo'] ?? 0 ),
            'last_crawl'       => $crawls['last_crawl'] ?? null,
        );
    }

    /**
     * Stats du site — visites IA du mois (payant :423-474) + crawls.
     * ATTENTION sémantique : depuis le port du pipeline VISITES,
     * ai_this_month / trend_pct / top_articles portent sur les VISITES humaines
     * venues des chats IA (comme le payant), plus sur les crawls. Les crawls
     * restent disponibles sous la clé 'crawls' (et seo_this_month y est adossé).
     * Cache au niveau de la requête (appelée plusieurs fois par écran).
     */
    public function get_site_stats() {
        static $cached = null;
        if ( $cached !== null ) return $cached;

        global $wpdb;
        $table = $this->table();

        // Bornes calculées sur l'horloge d'ÉCRITURE (visited_at = current_time,
        // heure locale WP). En UTC, la carte « ce mois-ci » retombait à zéro
        // pendant les dernières heures locales de chaque mois pour les fuseaux
        // décalés. Sur un site en UTC, valeurs identiques à l'ancien calcul.
        $this_month_start = current_time( 'Y-m-01 00:00:00' );
        $prev_month_ts    = strtotime( '-1 month', strtotime( $this_month_start ) );
        $last_month_start = gmdate( 'Y-m-01 00:00:00', $prev_month_ts );
        $last_month_end   = gmdate( 'Y-m-t 23:59:59', $prev_month_ts );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; the interpolated name is $wpdb->prefix plus an internal fixed literal and every user value is bound via $wpdb->prepare(). No core API exists for this table and row caching is not applicable to these on-demand admin reads.
        $tm = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$table} is $wpdb->prefix . 'hts_visits' (fixed literal).
            "SELECT COUNT(*) AS total, SUM(is_ai) AS ai FROM {$table} WHERE visited_at >= %s",
            $this_month_start
        ) );
        $lm = $wpdb->get_row( $wpdb->prepare(
            "SELECT SUM(is_ai) AS ai FROM {$table} WHERE visited_at >= %s AND visited_at <= %s",
            $last_month_start, $last_month_end
        ) );

        $ai_this = (int) ( $tm->ai ?? 0 );
        $ai_last = (int) ( $lm->ai ?? 0 );
        $trend   = $ai_last > 0 ? round( ( $ai_this - $ai_last ) / $ai_last * 100, 1 ) : ( $ai_this > 0 ? 100 : 0 );

        $top_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, COUNT(*) AS ai_visits FROM {$table}
             WHERE is_ai = 1 AND visited_at >= %s GROUP BY post_id ORDER BY ai_visits DESC LIMIT 3",
            $this_month_start
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $top_articles = array();
        foreach ( $top_rows as $r ) {
            $top_articles[] = array(
                'post_id'   => (int) $r->post_id,
                'title'     => get_the_title( $r->post_id ),
                'ai_visits' => (int) $r->ai_visits,
            );
        }

        $crawl_site = $this->get_site_crawl_stats();

        $cached = array(
            'ai_this_month'    => $ai_this,
            'ai_last_month'    => $ai_last,
            'trend_pct'        => $trend,
            'total_this_month' => (int) ( $tm->total ?? 0 ),
            'top_articles'     => $top_articles,
            'crawls'           => $crawl_site,
            // Clé historique du free (adossée aux crawls, comme avant le port).
            'seo_this_month'   => (int) ( $crawl_site['cat_totals']['seo'] ?? 0 ),
        );
        return $cached;
    }

    /**
     * Crawl stats for a single post — catégories + temps de réponse.
     */
    public function get_post_crawl_stats( $post_id ) {
        global $wpdb;
        $ct = $this->crawl_table();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; the interpolated name is $wpdb->prefix plus an internal fixed literal and every user value is bound via $wpdb->prepare(). No core API exists for this table and row caching is not applicable to these on-demand admin reads.
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$ct} WHERE post_id = %d", $post_id
        ) );
        $d30 = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$ct} WHERE post_id = %d AND crawled_at > DATE_SUB(NOW(), INTERVAL 30 DAY)", $post_id
        ) );
        $last_crawl = $wpdb->get_var( $wpdb->prepare(
            "SELECT crawled_at FROM {$ct} WHERE post_id = %d ORDER BY crawled_at DESC LIMIT 1", $post_id
        ) );

        // Répartition par robot (30 jours) avec catégorie.
        $bots = $wpdb->get_results( $wpdb->prepare(
            "SELECT bot_source, bot_category, COUNT(*) AS cnt FROM {$ct}
             WHERE post_id = %d AND crawled_at > DATE_SUB(NOW(), INTERVAL 30 DAY)
             GROUP BY bot_source, bot_category ORDER BY cnt DESC", $post_id
        ) );
        $bot_sources = array();
        $cat_totals  = array( 'ai' => 0, 'seo' => 0 );
        foreach ( $bots as $b ) {
            $cat = $b->bot_category ?: self::bot_category( $b->bot_source );
            $bot_sources[ $b->bot_source ] = array(
                'count'    => (int) $b->cnt,
                'category' => $cat,
            );
            if ( isset( $cat_totals[ $cat ] ) ) {
                $cat_totals[ $cat ] += (int) $b->cnt;
            }
        }

        // Temps de réponse moyen pour cette page.
        $avg_ms = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT AVG(response_ms) FROM {$ct} WHERE post_id = %d AND response_ms > 0 AND crawled_at > DATE_SUB(NOW(), INTERVAL 30 DAY)", $post_id
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return array(
            'total'        => $total,
            'last_30d'     => $d30,
            'last_crawl'   => $last_crawl,
            'bot_sources'  => $bot_sources,
            'cat_totals'   => $cat_totals,
            'avg_ms'       => $avg_ms,
        );
    }

    /**
     * Site-wide crawl stats — catégories, temps de réponse, erreurs.
     */
    public function get_site_crawl_stats() {
        global $wpdb;
        $ct = $this->crawl_table();

        // Même horloge que crawled_at (current_time, heure locale WP) — cf.
        // get_site_stats(). Identique à l'ancien calcul sur un site en UTC.
        $this_month       = current_time( 'Y-m-01 00:00:00' );
        $prev_month_ts    = strtotime( '-1 month', strtotime( $this_month ) );
        $last_month_start = gmdate( 'Y-m-01 00:00:00', $prev_month_ts );
        $last_month_end   = gmdate( 'Y-m-t 23:59:59', $prev_month_ts );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; the interpolated name is $wpdb->prefix plus an internal fixed literal and the IN() list uses %s placeholders generated from a fixed post-type list, all bound via $wpdb->prepare(). No core API exists for this table and row caching is not applicable to these on-demand admin reads.
        $tm = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$ct} WHERE crawled_at >= %s", $this_month
        ) );
        $lm = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$ct} WHERE crawled_at >= %s AND crawled_at <= %s",
            $last_month_start, $last_month_end
        ) );

        $trend = $lm > 0 ? round( ( $tm - $lm ) / $lm * 100, 1 ) : ( $tm > 0 ? 100 : 0 );

        // Répartition par robot ce mois-ci.
        $bots = $wpdb->get_results( $wpdb->prepare(
            "SELECT bot_source, bot_category, COUNT(*) AS cnt FROM {$ct} WHERE crawled_at >= %s GROUP BY bot_source, bot_category ORDER BY cnt DESC",
            $this_month
        ) );
        $bot_sources = array();
        $cat_totals  = array( 'ai' => 0, 'seo' => 0 );
        foreach ( $bots as $b ) {
            $cat = $b->bot_category ?: self::bot_category( $b->bot_source );
            $bot_sources[ $b->bot_source ] = array(
                'count'    => (int) $b->cnt,
                'category' => $cat,
            );
            if ( isset( $cat_totals[ $cat ] ) ) {
                $cat_totals[ $cat ] += (int) $b->cnt;
            }
        }

        // Pages les plus scannées PAR LES ROBOTS IA uniquement (voir get_analytics_data).
        $top = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, COUNT(*) AS scans FROM {$ct}
             WHERE crawled_at >= %s AND bot_category = %s
             GROUP BY post_id ORDER BY scans DESC LIMIT 5",
            $this_month,
            self::BOT_CAT_AI
        ) );
        $top_scanned = array();
        foreach ( $top as $r ) {
            $top_scanned[] = array(
                'post_id' => (int) $r->post_id,
                'title'   => get_the_title( $r->post_id ),
                'scans'   => (int) $r->scans,
            );
        }

        // Temps de réponse (30 jours, lignes avec response_ms > 0).
        $d30_cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) );
        $perf = $wpdb->get_row( $wpdb->prepare(
            "SELECT AVG(response_ms) AS avg_ms, MAX(response_ms) AS max_ms, MIN(response_ms) AS min_ms
             FROM {$ct} WHERE crawled_at > %s AND response_ms > 0",
            $d30_cutoff
        ) );

        // Répartition des codes HTTP (30 jours).
        $statuses = $wpdb->get_results( $wpdb->prepare(
            "SELECT status_code, COUNT(*) AS cnt FROM {$ct}
             WHERE crawled_at > %s
             GROUP BY status_code ORDER BY cnt DESC",
            $d30_cutoff
        ) );
        $status_breakdown = array();
        foreach ( $statuses as $s ) {
            $status_breakdown[ (int) $s->status_code ] = (int) $s->cnt;
        }

        // Fréquence de crawl : par jour sur 30 jours, par catégorie.
        $daily_crawls = $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE(crawled_at) AS day, bot_category, COUNT(*) AS cnt
             FROM {$ct} WHERE crawled_at > %s
             GROUP BY DATE(crawled_at), bot_category ORDER BY day ASC",
            $d30_cutoff
        ) );

        // Pages jamais crawlées (publiées, 0 crawl).
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        $uncrawled_count = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$ct} is $wpdb->prefix . a fixed literal (internal crawl table); no user input reaches the query.
            "SELECT COUNT(*) FROM {$wpdb->posts} p
             WHERE p.post_status = 'publish' AND p.post_type IN ({$placeholders})
             AND p.ID NOT IN (SELECT DISTINCT post_id FROM {$ct})",
            $pt_types
        ) );
        $total_published = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$placeholders})",
            $pt_types
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return array(
            'this_month'       => $tm,
            'last_month'       => $lm,
            'trend_pct'        => $trend,
            'bot_sources'      => $bot_sources,
            'cat_totals'       => $cat_totals,
            'top_scanned'      => $top_scanned,
            'response_avg_ms'  => (int) round( (float) ( $perf->avg_ms ?? 0 ) ),
            'response_max_ms'  => (int) ( $perf->max_ms ?? 0 ),
            'status_breakdown' => $status_breakdown,
            'daily_crawls'     => $daily_crawls,
            'uncrawled_count'  => $uncrawled_count,
            'total_published'  => $total_published,
        );
    }

    /* ══════════════════════════════════════════════════════════════
     *  AJAX : DONNÉES POUR LE PANNEAU SEO
     * ══════════════════════════════════════════════════════════════ */

    public function ajax_impact_data() {
        check_ajax_referer( 'htsfree_panel_score', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) wp_send_json_error( 'You do not have permission to do this.' );
        $post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
        // Cap par objet (IDOR) : les crawls d'une page ne doivent pas être lisibles
        // par un utilisateur qui n'a pas le droit d'éditer cette page.
        if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) wp_send_json_error( 'missing_post_id' );
        $stats = $this->get_post_stats( $post_id );
        wp_send_json_success( $stats );
    }

    /* ══════════════════════════════════════════════════════════════
     *  ANALYTICS — requête centralisée pour toute période (payant :663-906)
     * ══════════════════════════════════════════════════════════════ */

    /**
     * Toutes les données analytics pour une période (en jours).
     * Source de la carte « Visibilité IA » du tableau de bord.
     *
     * Transient PROPRE au gratuit : hts_free_analytics_v1_{days} (TTL 300 s) —
     * jamais hts_analytics_v1_* (clé du payant), aucune pollution croisée.
     *
     * @param int $days Fenêtre en jours (7, 30, 90, 365).
     * @return array Toutes les sections analytics.
     */
    public function get_analytics_data( $days = 30 ) {
        // Cache au niveau de la requête.
        static $cache = array();
        if ( isset( $cache[ $days ] ) ) return $cache[ $days ];

        $days      = max( 1, (int) $days );
        $cache_key = 'htsfree_analytics_v1_' . $days;
        $cached    = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            $cache[ $days ] = $cached;
            return $cached;
        }

        global $wpdb;
        $vt     = $this->table();
        $ct     = $this->crawl_table();
        $cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

        // ── 1. KPI d'engagement ──
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin tables; every interpolated name is $wpdb->prefix plus an internal fixed literal, the IN() list uses %s placeholders generated from a fixed post-type list, and all user values are bound via $wpdb->prepare(). No core API exists for these tables; results are already cached in a transient by the caller so per-row caching is not applicable.
        $eng = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$vt} is $wpdb->prefix . 'hts_visits' (fixed literal).
            "SELECT AVG(LEAST(active_time, 3600)) AS avg_time, AVG(scroll_depth) AS avg_scroll, COUNT(*) AS total
             FROM {$vt} WHERE visited_at > %s",
            $cutoff
        ) );
        $bounces = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$vt} WHERE visited_at > %s AND active_time < 15",
            $cutoff
        ) );
        $total_visits = (int) ( $eng->total ?? 0 );
        $engagement   = array(
            'avg_time'    => round( (float) ( $eng->avg_time ?? 0 ) ),
            'avg_scroll'  => round( (float) ( $eng->avg_scroll ?? 0 ) ),
            'total'       => $total_visits,
            'bounce_rate' => $total_visits > 0 ? round( $bounces / $total_visits * 100 ) : 0,
        );

        // ── 2. Visites IA de la période ──
        $ai_total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$vt} WHERE is_ai = 1 AND visited_at > %s",
            $cutoff
        ) );

        // Période précédente de même longueur, pour le trend.
        $prev_cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-" . ( $days * 2 ) . " days" ) );
        $ai_prev = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$vt} WHERE is_ai = 1 AND visited_at > %s AND visited_at <= %s",
            $prev_cutoff, $cutoff
        ) );
        $ai_trend = $ai_prev > 0 ? round( ( $ai_total - $ai_prev ) / $ai_prev * 100, 1 ) : ( $ai_total > 0 ? 100 : 0 );

        // ── 3. Répartition par moteur IA ──
        $src_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT ai_source, COUNT(*) AS cnt FROM {$vt}
             WHERE is_ai = 1 AND visited_at > %s
             GROUP BY ai_source ORDER BY cnt DESC",
            $cutoff
        ) );

        // ── 4. Articles cités (top articles par visites IA, LIMIT 5 identique payant) ──
        $top_ai = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, COUNT(*) AS ai_visits FROM {$vt}
             WHERE is_ai = 1 AND visited_at > %s
             GROUP BY post_id ORDER BY ai_visits DESC LIMIT 5",
            $cutoff
        ) );
        $top_articles = array();
        foreach ( $top_ai as $r ) {
            $top_articles[] = array(
                'post_id'   => (int) $r->post_id,
                'title'     => get_the_title( $r->post_id ),
                'ai_visits' => (int) $r->ai_visits,
            );
        }

        // ── 5. Articles les plus engageants (min 3 visites) ──
        $top_engaged = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, AVG(LEAST(active_time, 3600)) AS avg_time, AVG(scroll_depth) AS avg_scroll,
                    COUNT(*) AS visits, SUM(is_ai) AS ai_visits
             FROM {$vt}
             WHERE visited_at > %s
             GROUP BY post_id HAVING visits >= 3
             ORDER BY avg_time DESC LIMIT 10",
            $cutoff
        ) );
        $engaged_data = array();
        foreach ( $top_engaged as $row ) {
            if ( function_exists( 'htsfree_is_utility_page' ) && htsfree_is_utility_page( (int) $row->post_id ) ) continue;
            $engaged_data[] = array(
                'post_id'    => (int) $row->post_id,
                'title'      => get_the_title( $row->post_id ),
                'visits'     => (int) $row->visits,
                'ai_visits'  => (int) $row->ai_visits,
                'avg_time'   => round( (float) $row->avg_time ),
                'avg_scroll' => round( (float) $row->avg_scroll ),
            );
        }

        // ── 6. Visites par jour (pour la courbe) ──
        $daily_data = $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE(visited_at) AS day, COUNT(*) AS total, SUM(is_ai) AS ai
             FROM {$vt}
             WHERE visited_at > %s
             GROUP BY DATE(visited_at) ORDER BY day ASC",
            $cutoff
        ) );
        $daily = array();
        foreach ( $daily_data as $dd ) {
            $daily[] = array(
                'day'   => $dd->day,
                'total' => (int) $dd->total,
                'ai'    => (int) ( $dd->ai ?? 0 ),
            );
        }

        // ── 7. Contenus anciens (> 12 mois, indépendant de la période) ──
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        $stale_posts  = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders are built from a fixed post-type list; values are passed via %s placeholders.
            "SELECT ID, post_title, post_modified
             FROM {$wpdb->posts}
             WHERE post_status = 'publish' AND post_type IN ({$placeholders})
             AND post_modified < DATE_SUB(NOW(), INTERVAL 12 MONTH)
             ORDER BY post_modified ASC LIMIT 15",
            $pt_types
        ) );
        $stale = array();
        foreach ( $stale_posts as $sp ) {
            if ( function_exists( 'htsfree_is_utility_page' ) && htsfree_is_utility_page( (int) $sp->ID ) ) continue;
            $stale[] = array(
                'ID'         => (int) $sp->ID,
                'title'      => $sp->post_title,
                'months_ago' => (int) round( ( time() - strtotime( $sp->post_modified ) ) / ( 30 * DAY_IN_SECONDS ) ),
                'edit_url'   => get_edit_post_link( $sp->ID, 'raw' ),
            );
        }

        // ── 8. Crawls de la période ──
        $crawl_total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$ct} WHERE crawled_at > %s", $cutoff
        ) );
        $crawl_prev = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$ct} WHERE crawled_at > %s AND crawled_at <= %s",
            $prev_cutoff, $cutoff
        ) );
        $crawl_trend = $crawl_prev > 0 ? round( ( $crawl_total - $crawl_prev ) / $crawl_prev * 100, 1 ) : ( $crawl_total > 0 ? 100 : 0 );

        // Répartition par robot.
        $bots = $wpdb->get_results( $wpdb->prepare(
            "SELECT bot_source, bot_category, COUNT(*) AS cnt FROM {$ct}
             WHERE crawled_at > %s GROUP BY bot_source, bot_category ORDER BY cnt DESC",
            $cutoff
        ) );
        $bot_sources = array();
        $cat_totals  = array( 'ai' => 0, 'seo' => 0 );
        foreach ( $bots as $b ) {
            $cat = $b->bot_category ?: self::bot_category( $b->bot_source );
            $bot_sources[ $b->bot_source ] = array(
                'count'    => (int) $b->cnt,
                'category' => $cat,
                'label'    => self::source_label( $b->bot_source ),
                'color'    => self::source_color( $b->bot_source ),
            );
            if ( isset( $cat_totals[ $cat ] ) ) {
                $cat_totals[ $cat ] += (int) $b->cnt;
            }
        }

        // Pages les plus scannées PAR LES ROBOTS IA uniquement : ce jeu de données
        // est affiché sous un titre « vues par les IA ». Sans ce filtre, un passage
        // de rogerbot ou d'AhrefsBot serait présenté au client comme une lecture IA.
        $top_scanned_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, COUNT(*) AS scans FROM {$ct}
             WHERE crawled_at > %s AND bot_category = %s
             GROUP BY post_id ORDER BY scans DESC LIMIT 5",
            $cutoff,
            self::BOT_CAT_AI
        ) );
        $top_scanned = array();
        foreach ( $top_scanned_rows as $r ) {
            $top_scanned[] = array(
                'post_id' => (int) $r->post_id,
                'title'   => get_the_title( $r->post_id ),
                'scans'   => (int) $r->scans,
            );
        }

        // Temps de réponse + répartition des codes HTTP.
        $perf = $wpdb->get_row( $wpdb->prepare(
            "SELECT AVG(response_ms) AS avg_ms, MAX(response_ms) AS max_ms
             FROM {$ct} WHERE crawled_at > %s AND response_ms > 0",
            $cutoff
        ) );
        $statuses = $wpdb->get_results( $wpdb->prepare(
            "SELECT status_code, COUNT(*) AS cnt FROM {$ct}
             WHERE crawled_at > %s GROUP BY status_code ORDER BY cnt DESC",
            $cutoff
        ) );
        $status_breakdown = array();
        foreach ( $statuses as $s ) {
            $status_breakdown[ (int) $s->status_code ] = (int) $s->cnt;
        }

        // Couverture de crawl.
        $uncrawled_count = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$ct} is $wpdb->prefix . 'hts_crawls' (fixed literal); values are passed via %s placeholders.
            "SELECT COUNT(*) FROM {$wpdb->posts} p
             WHERE p.post_status = 'publish' AND p.post_type IN ({$placeholders})
             AND p.ID NOT IN (SELECT DISTINCT post_id FROM {$ct})",
            $pt_types
        ) );
        $total_published = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$placeholders})",
            $pt_types
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

        // ── 9. Données GSC (si connecté — jamais le cas en gratuit standalone) ──
        $gsc_data = null;
        if ( class_exists( 'HTS_GSC_Connect' ) && get_option( 'hts_module_gsc', '1' ) === '1' ) {
            $gsc = new HTS_GSC_Connect();
            if ( $gsc->is_connected() && $gsc->has_data() ) {
                $gsc_data = $gsc->get_site_data( $days );
            }
        }

        $cache[ $days ] = array(
            'days'        => $days,
            'engagement'  => $engagement,
            'ai_total'    => $ai_total,
            'ai_trend'    => $ai_trend,
            'ai_prev'     => $ai_prev,
            'ai_sources'  => $src_rows ? array_map( function( $r ) {
                return array( 'source' => $r->ai_source, 'count' => (int) $r->cnt );
            }, $src_rows ) : array(),
            'top_articles'  => $top_articles,
            'top_engaged'   => $engaged_data,
            'daily'         => $daily,
            'stale_posts'   => $stale,
            'crawl'         => array(
                'total'            => $crawl_total,
                'trend'            => $crawl_trend,
                'cat_totals'       => $cat_totals,
                'bot_sources'      => $bot_sources,
                'top_scanned'      => $top_scanned,
                'response_avg_ms'  => (int) round( (float) ( $perf->avg_ms ?? 0 ) ),
                'response_max_ms'  => (int) ( $perf->max_ms ?? 0 ),
                'status_breakdown' => $status_breakdown,
                'uncrawled_count'  => $uncrawled_count,
                'total_published'  => $total_published,
            ),
            'gsc' => $gsc_data,
        );
        set_transient( $cache_key, $cache[ $days ], 300 );
        return $cache[ $days ];
    }

    /* ══════════════════════════════════════════════════════════════
     *  ROTATION
     * ══════════════════════════════════════════════════════════════ */

    public function cleanup_old_data() {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', strtotime( self::RETENTION ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; the interpolated name is $wpdb->prefix plus a fixed literal and the cutoff is bound via $wpdb->prepare(). Caching does not apply to a DELETE.
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$this->table()} WHERE visited_at < %s", $cutoff
        ) );
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$this->crawl_table()} WHERE crawled_at < %s", $cutoff
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /* ══════════════════════════════════════════════════════════════
     *  HELPERS — LIBELLÉS
     * ══════════════════════════════════════════════════════════════ */

    public static function source_label( $slug ) {
        $labels = array(
            'chatgpt'    => 'ChatGPT',
            'perplexity' => 'Perplexity',
            'claude'     => 'Claude',
            'gemini'     => 'Gemini',
            'copilot'    => 'Copilot',
            'cohere'     => 'Cohere',
            'meta'       => 'Meta AI',
            'apple'      => 'Apple',
            'common'     => __( 'Other AI', 'hack-the-seo' ),
            'you'        => 'You.com',
            'phind'      => 'Phind',
            'googlebot'  => 'Googlebot',
            'bingbot'    => 'Bingbot',
            'yandex'     => 'Yandex',
            'baidu'      => 'Baidu',
            'duckduckgo' => 'DuckDuckGo',
            'semrush'    => 'SEMrush',
            'ahrefs'     => 'Ahrefs',
            'moz'        => 'Moz',
            'screaming'  => 'Screaming Frog',
        );
        return $labels[ $slug ] ?? ucfirst( $slug );
    }

    /**
     * Couleur d'un robot (pour les graphiques).
     */
    public static function source_color( $slug ) {
        $colors = array(
            'chatgpt'    => '#10a37f',
            'perplexity' => '#20b8cd',
            'claude'     => '#D97757',
            'gemini'     => '#4285f4',
            'copilot'    => '#7c3aed',
            'cohere'     => '#ef4444',
            'meta'       => '#0866FF',
            'apple'      => '#333333',
            'common'     => '#9ca3af',
            'you'        => '#f97316',
            'phind'      => '#16a34a',
            'googlebot'  => '#ea4335',
            'bingbot'    => '#00809d',
            'yandex'     => '#fc0',
            'baidu'      => '#2932e1',
            'duckduckgo' => '#de5833',
            'semrush'    => '#ff642d',
            'ahrefs'     => '#1a56db',
            'moz'        => '#52a8e8',
            'screaming'  => '#55b849',
        );
        return $colors[ $slug ] ?? '#6366f1';
    }

    public static function ai_source_slugs() {
        return array_keys( self::$ai_sources );
    }

    public static function ai_bot_slugs() {
        return array_keys( self::$ai_bots );
    }

    public static function seo_bot_slugs() {
        return array_keys( self::$seo_bots );
    }

    public static function all_bot_slugs() {
        return array_merge( array_keys( self::$ai_bots ), array_keys( self::$seo_bots ) );
    }

    /* ══════════════════════════════════════════════════════════════
     *  INSIGHTS — croisement crawl × scores SEO
     * ══════════════════════════════════════════════════════════════ */

    public function get_crawl_insights() {
        global $wpdb;
        $ct = $this->crawl_table();
        $insights = array();

        // 1. Bon score SEO mais jamais crawlé → problème de maillage.
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; the interpolated name is $wpdb->prefix plus an internal fixed literal and the IN() list uses %s placeholders generated from a fixed post-type list, all bound via $wpdb->prepare(). No core API exists for this table and row caching is not applicable to these on-demand admin reads.
        $uncrawled_good = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$ct} is $wpdb->prefix . a fixed literal (internal crawl table); no user input reaches the query.
            "SELECT p.ID, p.post_title
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_hts_seo_score'
             WHERE p.post_status = 'publish' AND p.post_type IN ({$placeholders})
             AND CAST(pm.meta_value AS UNSIGNED) >= 70
             AND p.ID NOT IN (SELECT DISTINCT post_id FROM {$ct})
             LIMIT 5",
            $pt_types
        ) );
        if ( ! empty( $uncrawled_good ) ) {
            $insights[] = array(
                'type'    => 'warning',
                'icon'    => 'alert-triangle',
                'title'   => __( 'Good score but never crawled', 'hack-the-seo' ),
                /* translators: %d: number of well-optimized posts never visited by bots. */
                'desc'    => sprintf( _n( '%d well-optimized post has never been visited by bots. Check your internal linking.', '%d well-optimized posts have never been visited by bots. Check your internal linking.', count( $uncrawled_good ), 'hack-the-seo' ), count( $uncrawled_good ) ),
                'posts'   => $uncrawled_good,
            );
        }

        $d30_cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) );

        // 2. Erreurs HTTP servies aux robots.
        $errors = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$ct}
             WHERE crawled_at > %s
             AND status_code >= 400",
            $d30_cutoff
        ) );
        if ( $errors > 0 ) {
            $error_pages = $wpdb->get_results( $wpdb->prepare(
                "SELECT post_id, status_code, COUNT(*) AS cnt FROM {$ct}
                 WHERE crawled_at > %s AND status_code >= 400
                 GROUP BY post_id, status_code ORDER BY cnt DESC LIMIT 5",
                $d30_cutoff
            ) );
            $insights[] = array(
                'type'  => 'error',
                'icon'  => 'x-circle',
                /* translators: %d: number of HTTP errors detected. */
                'title' => sprintf( _n( '%d HTTP error detected', '%d HTTP errors detected', $errors, 'hack-the-seo' ), $errors ),
                'desc'  => __( 'Bots are receiving errors (404, 500) on some pages. Check your redirects.', 'hack-the-seo' ),
                'pages' => $error_pages,
            );
        }

        // 3. Temps de réponse élevés.
        $slow_pages = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, AVG(response_ms) AS avg_ms, COUNT(*) AS crawls FROM {$ct}
             WHERE crawled_at > %s AND response_ms > 0
             GROUP BY post_id HAVING avg_ms > 2000
             ORDER BY avg_ms DESC LIMIT 5",
            $d30_cutoff
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( ! empty( $slow_pages ) ) {
            $insights[] = array(
                'type'  => 'warning',
                'icon'  => 'clock',
                'title' => __( 'High response time', 'hack-the-seo' ),
                /* translators: %d: number of slow pages. */
                'desc'  => sprintf( _n( '%d page with an average response time over 2 seconds for bots.', '%d pages with an average response time over 2 seconds for bots.', count( $slow_pages ), 'hack-the-seo' ), count( $slow_pages ) ),
                'pages' => $slow_pages,
            );
        }

        return $insights;
    }
}

/**
 * HTS_AI_Crawl_Gap — « Les IA lisent ces pages, rendez-les citables ».
 *
 * Le signal est inversé par rapport au marché : on ne se demande pas « comment
 * être crawlé » mais « les IA me crawlent DÉJÀ ici, convertissons ».
 *
 * Source de vérité : wp_hts_crawls (bot_category = 'ai'), alimentée server-side
 * par HTS_Impact_Tracker::detect_ai_bot(). Le score GEO (_hts_geo_score) n'est
 * pas calculé par le plugin gratuit : dans ce cas toutes les pages crawlées sont
 * retenues et compute() liste simplement les pages les plus lues par les IA.
 * Si un score GEO existe (posé par la version complète), les pages déjà citables
 * (score >= 50) sont écartées.
 *
 * @since 1.0.0
 */
class HTSFree_AI_Crawl_Gap {

    public static function init() {
        add_action( 'wp_ajax_htsfree_ai_crawl_gap', array( __CLASS__, 'ajax_scan' ) );
    }

    /**
     * Pages réellement crawlées par les robots IA (fenêtre $days) dont le score
     * GEO est faible ou absent.
     *
     * @return array[] { post_id, title, ai_hits, top_bot, geo_score }
     */
    public static function compute( $days = 30, $min_hits = 3, $limit = 10 ) {
        global $wpdb;
        $t = $wpdb->prefix . 'hts_crawls';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; {$t} is $wpdb->prefix plus a fixed literal and every user value is bound via $wpdb->prepare(). No core API exists for this table and row caching is not applicable to this on-demand admin read.
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) return array();

        $cutoff = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
        $rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$t} is $wpdb->prefix . 'hts_crawls' (fixed literal); values are passed via %s placeholders.
            "SELECT post_id, COUNT(*) AS hits,
                    SUBSTRING_INDEX( GROUP_CONCAT( bot_source ORDER BY crawled_at DESC SEPARATOR ',' ), ',', 1 ) AS top_bot
             FROM {$t}
             WHERE bot_category = %s AND post_id > 0 AND crawled_at >= %s
             GROUP BY post_id
             HAVING hits >= %d
             ORDER BY hits DESC
             LIMIT 100",
            HTSFree_Impact_Tracker::BOT_CAT_AI, $cutoff, max( 1, (int) $min_hits )
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $out = array();
        foreach ( (array) $rows as $r ) {
            $pid = (int) $r->post_id;
            if ( 'publish' !== get_post_status( $pid ) ) continue;
            $score_raw = get_post_meta( $pid, '_hts_geo_score', true );
            $has_score = ( '' !== (string) $score_raw );
            $score     = (int) $score_raw;
            if ( $has_score && $score >= 50 ) continue; // déjà citable → pas un gap
            $out[] = array(
                'post_id'   => $pid,
                'title'     => get_the_title( $pid ),
                'ai_hits'   => (int) $r->hits,
                'top_bot'   => HTSFree_Impact_Tracker::source_label( (string) $r->top_bot ),
                'geo_score' => $has_score ? $score : null,
            );
            if ( count( $out ) >= $limit ) break;
        }
        return $out;
    }

    public static function ajax_scan() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => __( 'Permission denied', 'hack-the-seo' ) ) );
        $days = max( 7, min( 90, absint( $_POST['days'] ?? 30 ) ) );
        wp_send_json_success( array( 'gaps' => self::compute( $days ), 'days' => $days ) );
    }
}

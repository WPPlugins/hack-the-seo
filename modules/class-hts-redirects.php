<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Redirections & 404 Monitor
 *
 * HTS_Redirects : redirections 301/302/307/410, CRUD, import/export CSV, journal 404.
 *
 * Features:
 * - 404 monitoring with grouped logs (hit count, source, user-agent)
 * - Suggestion locale par similarité de slug : 100 % locale (SQL + recouvrement de
 *   mots), 0 appel réseau, 0 API. Toute suggestion passe par une validation
 *   manuelle — aucune application automatique.
 * - Slug Change Guardian: auto-301 when post_name changes
 * - Regex Redirects for complex migrations
 * - Redirections servies en PHP (universel, tous serveurs). Le plugin n'écrit
 *   JAMAIS le .htaccess : un .htaccess invalide met tout le site en erreur 500,
 *   et rien n'est écrit hors de wp-content.
 * - Import/Export CSV
 * - Dashboard: grouped logs, suggestions locales, 1-click actions
 *
 * @since 3.0.0
 */

class HTSFree_Redirects {

    const TABLE_404     = 'hts_404_log';
    const TABLE_RULES   = 'hts_redirects';
    const VERSION_KEY   = 'htsfree_redirects_db_version';
    const DB_VERSION    = '1.2'; // v3.64.44 : + index idx_source_url (lookup exclusion sitemap)

    /**
     * v3.2.12: URLs critiques qui ne doivent JAMAIS etre capturees en 404 ni redirigees.
     */
    private static $CRITICAL_BLACKLIST = array(
        '#^/api(/|$)#i',
        '#^/wp-json(/|$)#i',
        '#^/wp(/|$)#i',
        '#^/wp-admin#i',
        '#^/wp-content#i',
        '#^/wp-includes#i',
        '#^/cgi-bin(/|$)#i',
        '#^/feed(/|$)#i',
        '#^/xmlrpc\.php$#i',
        '#\.xml$#i',
        '#\.json$#i',
        '#\.txt$#i',
        '#^/\.well-known/#i',
        '#^/robots\.txt$#i',
        '#^/favicon\.ico$#i',
    );

    /**
     * v3.2.12: Check if a URL matches the critical blacklist.
     */
    public static function is_blacklisted_source( $url ) {
        $path = wp_parse_url( $url, PHP_URL_PATH ) ?: $url;
        foreach ( self::$CRITICAL_BLACKLIST as $pattern ) {
            if ( preg_match( $pattern, $path ) ) return true;
        }
        return false;
    }

    /* ══════════════════════════════════════════════
     *  INIT
     * ══════════════════════════════════════════════ */

    public function init() {
        // ── Cockpit guard: if module is OFF, no redirects/404 monitoring ──
        if ( get_option( 'htsfree_module_redirects', '1' ) !== '1' ) return;

        // Create tables on first load
        self::maybe_create_tables();

        // ── Migrate: add source column if missing (v1.1) ──
        self::maybe_migrate_tables();

        // ── Frontend: Monitor 404 ──
        if ( ! is_admin() ) {
            add_action( 'template_redirect', array( $this, 'handle_request' ), 1 );
        }

        // ── Slug Change Guardian ──
        add_action( 'post_updated', array( $this, 'slug_change_guardian' ), 10, 3 );

        // ── Post Trash/Delete → Cocon-aware redirect ──
        add_action( 'wp_trash_post', array( $this, 'on_post_trash' ) );
        // ── v1.0.9 (BUG 1) Restauration depuis la corbeille → désactiver la 301 résiduelle ──
        // Sans ce hook, un article restauré restait 301 (permanente) vers l'archive catégorie
        // créée par on_post_trash : page vivante inaccessible à son URL canonique, désindexation.
        add_action( 'untrashed_post', array( $this, 'on_post_untrash' ) );
        // v1.1.19 : un contenu publie a une adresse qu'une regle « corbeille »
        // ou « changement d'adresse » redirige encore : la regle est desactivee.
        add_action( 'transition_post_status', array( $this, 'liberer_adresse_publiee' ), 10, 3 );

        // ── v3.32.7 Patch K + L : cohabitation notices ──
        add_action( 'admin_notices', array( $this, 'maybe_show_cohabit_notice' ) );
        add_action( 'admin_init', array( $this, 'detect_external_plugin_state_change' ), 50 );
        add_action( 'admin_notices', array( $this, 'maybe_show_import_offer_notice' ) );
        add_action( 'wp_ajax_htsfree_dismiss_import_offer', array( $this, 'ajax_dismiss_import_offer' ) );
        // v3.32.11 Patch X — Dismiss du bandeau cohabitation par-plugin
        add_action( 'wp_ajax_htsfree_dismiss_cohabit_notice', array( $this, 'ajax_dismiss_cohabit_notice' ) );

        // ── AJAX endpoints ──
        add_action( 'wp_ajax_htsfree_redirect_action',     array( $this, 'ajax_redirect_action' ) );
        add_action( 'wp_ajax_htsfree_404_action',           array( $this, 'ajax_404_action' ) );
        add_action( 'wp_ajax_htsfree_redirect_import_csv',  array( $this, 'ajax_import_csv' ) );
        add_action( 'wp_ajax_htsfree_redirect_export_csv',  array( $this, 'ajax_export_csv' ) );
        add_action( 'wp_ajax_htsfree_redirect_suggest_ai',  array( $this, 'ajax_suggest_ai' ) );
        add_action( 'wp_ajax_htsfree_redirect_bulk',        array( $this, 'ajax_bulk_action' ) );
        add_action( 'wp_ajax_htsfree_redirect_get_data',    array( $this, 'ajax_get_dashboard_data' ) );
        add_action( 'wp_ajax_htsfree_redirect_rules_page',  array( $this, 'ajax_rules_page' ) ); // v1.1.24
        add_action( 'wp_ajax_htsfree_redirect_search_pages', array( $this, 'ajax_search_pages' ) );
        add_action( 'wp_ajax_htsfree_redirect_run_cleanup', array( $this, 'ajax_run_cleanup' ) ); // v3.6.8
        add_action( 'wp_ajax_htsfree_import_redirect_source', array( $this, 'ajax_import_redirect_source' ) ); // v3.6.9
        add_action( 'wp_ajax_htsfree_redirect_purge_noise',  array( $this, 'ajax_purge_noise' ) ); // v3.64.15 Phase 1.2

        // ── Cron: cleanup old 404 logs ──
        add_action( 'htsfree_redirects_cleanup', array( $this, 'cron_cleanup' ) );
        if ( ! wp_next_scheduled( 'htsfree_redirects_cleanup' ) ) {
            wp_schedule_event( time(), 'daily', 'htsfree_redirects_cleanup' );
        }

        // v3.32.14 Patch KK2 — sweep legacy 404 one-time au upgrade
        add_action( 'init', array( $this, 'sweep_legacy_404s_once' ), 99 );

        // v1.0.9 (BUG 18) — re-hash one-time des règles dont la source contient du percent-encodage
        // ou du non-ASCII : leur source_hash, calculé avant le fix normalize_url, ne correspond plus
        // à la clé canonique décodée. Sans ce sweep, une règle encodée qui fonctionnait régresserait.
        add_action( 'init', array( $this, 'rehash_encoded_rules_once' ), 98 );
        }

    /**
     * v1.0.9 (BUG 18) — Recalcule source_hash = md5( normalize_url( source_url ) ) pour toutes
     * les règles exactes (non-regex) dont la source contient un octet non-ASCII ou du
     * percent-encodage. Idempotent (les sources purement ASCII lowercase gardent leur hash) et
     * exécuté une seule fois (option de garde). Respecte la clé UNIQUE idx_source_hash : si le
     * nouveau hash est déjà pris par une AUTRE règle, on ne touche pas (pas d'erreur duplicate).
     */
    public function rehash_encoded_rules_once() {
        if ( get_option( 'htsfree_redirects_rehash_v' ) === '1.0.9' ) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;
        // Ne charger que les candidates : source non purement ASCII, OU contenant un '%'.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table (no WP core API for redirect rules); the table name is an internal constant and every user value is bound through $wpdb->prepare(). One-time maintenance sweep, caching would be counter-productive.
        $rows = $wpdb->get_results(
            "SELECT id, source_url, source_hash FROM {$table}
             WHERE is_regex = 0 AND ( source_url LIKE '%\\%%' OR source_url REGEXP '[^ -~]' )",
            ARRAY_A
        );
        $fixed = 0;
        foreach ( (array) $rows as $row ) {
            $new_hash = md5( self::normalize_url( $row['source_url'] ) );
            if ( $new_hash === $row['source_hash'] ) {
                continue; // déjà canonique
            }
            $clash = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE source_hash = %s AND id != %d LIMIT 1",
                $new_hash, (int) $row['id']
            ) );
            if ( $clash ) {
                continue; // collision (doublon encodé/clair) → on laisse tel quel, pas de duplicate key
            }
            $wpdb->update( $table, array( 'source_hash' => $new_hash ), array( 'id' => (int) $row['id'] ) );
            $fixed++;
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( $fixed > 0 ) {
            wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' );
            delete_transient( 'htsfree_redirect_regex_rules' );
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( sprintf( 'BUG 18 — %d redirect rule(s) re-hashed to the decoded canonical key', $fixed ), 'info', 'redirects' );
            }
        }
        // autoload=true : le garde est lu à chaque init ; autoloadé, il ne coûte aucune requête
        // une fois posé (aligné sur hts_redirects_schema_version).
        update_option( 'htsfree_redirects_rehash_v', '1.0.9', true );
    }

    /**
     * v3.32.14 Patch KK2 — Sweep one-time des 404 legacy.
     * Re-évalue should_skip_404() sur toutes les 404 'new'/'suggested' en BDD.
     * Marque comme 'ignored' celles qui matchent désormais les nouveaux skip rules.
     * Exécution unique par version : option 'htsfree_redirects_legacy_sweep_v' pour idempotence.
     */
    public function sweep_legacy_404s_once() {
        $option_key = 'htsfree_redirects_legacy_sweep_v';
        // v3.32.16 Patch MM8 — bump target_version pour ré-exécuter le sweep avec les nouveaux filtres LL1/LL3/MM1-MM7
        $target_version = '3.32.16';
        if ( get_option( $option_key ) === $target_version ) {
            return; // Déjà fait pour cette version
        }
        global $wpdb;
        $t404 = $wpdb->prefix . self::TABLE_404;
        $batch_size = 2000;
        $offset = 0;
        $marked = 0;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; row caching is not applicable here.
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, url FROM {$t404} WHERE status IN ('new','suggested') LIMIT %d OFFSET %d",
                $batch_size, $offset
            ), ARRAY_A );
            if ( empty( $rows ) ) break;
            foreach ( $rows as $row ) {
                if ( self::should_skip_404( $row['url'] ) ) {
                    $wpdb->update( $t404, array( 'status' => 'ignored' ), array( 'id' => (int) $row['id'] ) );
                    $marked++;
                }
            }
            $offset += $batch_size;
        } while ( count( $rows ) === $batch_size );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        update_option( $option_key, $target_version, false );

        if ( $marked > 0 && function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
                sprintf( 'Sweep legacy 404 v%s: %d entries marked as ignored', $target_version, $marked ),
                'info', 'redirects'
            );
        }
    }

    /* ══════════════════════════════════════════════
     *  DATABASE TABLES
     * ══════════════════════════════════════════════ */

    public static function maybe_create_tables() {
        if ( get_option( self::VERSION_KEY ) === self::DB_VERSION ) return;
        self::create_tables();
        update_option( self::VERSION_KEY, self::DB_VERSION );
    }

    public static function create_tables() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        // ── 404 Log table ──
        $t404 = $wpdb->prefix . self::TABLE_404;
        $sql1 = "CREATE TABLE IF NOT EXISTS {$t404} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            url VARCHAR(2048) NOT NULL,
            url_hash CHAR(32) NOT NULL,
            referer VARCHAR(2048) DEFAULT '',
            user_agent VARCHAR(512) DEFAULT '',
            ip_hash CHAR(32) DEFAULT '',
            hit_count INT UNSIGNED NOT NULL DEFAULT 1,
            is_external TINYINT(1) NOT NULL DEFAULT 0,
            first_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            status ENUM('new','redirected','ignored','suggested') NOT NULL DEFAULT 'new',
            suggested_target BIGINT(20) UNSIGNED DEFAULT NULL,
            suggested_score FLOAT DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_url_hash (url_hash),
            KEY idx_status (status),
            KEY idx_hits (hit_count),
            KEY idx_last (last_seen)
        ) {$charset};";

        // ── Redirects rules table ──
        // ⚠️ v1.1.18 : « IF NOT EXISTS » est VOLONTAIRE ici, ne pas le retirer comme l'a fait le
        // payant (4.1.129). La clause rend dbDelta inerte sur une table existante. Or ces tables
        // sont PARTAGEES avec le payant, dont l'ENUM « origin » compte trois valeurs de plus
        // (cannibalization, cannib_merge, cannib_redirect) : sans la clause, dbDelta ramenerait
        // la colonne a la liste courte du gratuit et viderait l'origine de ces regles.
        $tred = $wpdb->prefix . self::TABLE_RULES;
        $sql2 = "CREATE TABLE IF NOT EXISTS {$tred} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            source_url VARCHAR(2048) NOT NULL,
            source_hash CHAR(32) NOT NULL,
            target_url VARCHAR(2048) NOT NULL,
            redirect_type SMALLINT NOT NULL DEFAULT 301,
            is_regex TINYINT(1) NOT NULL DEFAULT 0,
            origin ENUM('manual','slug_change','ai_auto','ai_suggested','cocon','import','pattern') NOT NULL DEFAULT 'manual',
            hit_count INT UNSIGNED NOT NULL DEFAULT 0,
            last_hit DATETIME DEFAULT NULL,
            notes VARCHAR(500) DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            enabled TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            UNIQUE KEY idx_source_hash (source_hash),
            KEY idx_enabled (enabled),
            KEY idx_origin (origin)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql1 );
        dbDelta( $sql2 );

        // v3.64.44 (anti-rafale BDD) : index sur source_url (préfixe 191 pour utf8mb4 — la colonne
        // est VARCHAR(2048)) pour accélérer le lookup d'exclusion du sitemap sur gros volume de
        // redirects. dbDelta gère mal les clés à préfixe → on l'ajoute explicitement, idempotent.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). One-time schema setup (index add); no core API exists for this table; row caching is not applicable here.
        $has_idx = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(1) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = %s AND index_name = 'idx_source_url'",
            $tred
        ) );
        if ( ! $has_idx ) {
            $wpdb->query( "ALTER TABLE {$tred} ADD KEY idx_source_url (source_url(191))" );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Add new columns to existing tables (safe: checks if column exists first).
     */
    public static function maybe_migrate_tables() {
        global $wpdb;

        // v3.64.45 : guard par option de version — cette methode tournait a
        // CHAQUE hit front/admin et la requete information_schema est couteuse
        // sur mutualise (audit 11/06, E5-06). Une fois la migration v1.1 faite,
        // plus aucune requete.
        if ( get_option( 'htsfree_redirects_schema_version' ) === '1.1' ) {
            return;
        }

        $t404 = $wpdb->prefix . self::TABLE_404;

        // v1.1: Add 'source' column to track where 404 was detected (monitor, gsc, import)
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). One-time column migration; no core API exists for this table; row caching is not applicable here.
        $col_exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = %s AND table_name = %s AND column_name = 'source'",
            DB_NAME, $t404
        ) );
        if ( ! $col_exists ) {
            $wpdb->query( "ALTER TABLE {$t404} ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'monitor' AFTER suggested_score" );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        update_option( 'htsfree_redirects_schema_version', '1.1', true ); // autoload : lu a chaque hit
    }

    /* ══════════════════════════════════════════════
     *  FRONTEND: HANDLE REQUEST (404 + Redirect)
     * ══════════════════════════════════════════════ */

    public function handle_request() {
        // Skip admin, AJAX, cron
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) return;

        // v3.32.6 — Cohabitation avec plugin Redirection (John Godley)
        // Si Redirection est actif, on cède les règles manuelles/import et on
        // ne traite QUE les règles d'origine interne HTS (automatiques).
        // v3.32.7 — Élargissement à 18 plugins + filter hook + toggle manuel.
        // v3.32.12 Patch AA — Yield UNIQUEMENT les règles 'import' (dupliquées depuis le plugin externe).
        // Toutes les autres règles HTS (manual, slug_change, ai_*, cocon, pattern) s'appliquent normalement.
        // v1.0.14 (perf) — la DÉTECTION est déplacée plus bas, dans le bloc « une règle a matché » et
        // uniquement pour une règle d'origine 'import' : elle charge wp-admin/includes/plugin.php
        // (~90 Ko) puis enchaîne une quinzaine de is_plugin_active(), coût payé jusqu'ici sur CHAQUE
        // page vue du site, y compris sur un site sans la moindre redirection. Résultat identique.

        global $wpdb;
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
        $request_path = strtok( $request_uri, '?' ); // Strip query string for matching

        // ── Never redirect critical paths ──
        $safe_paths = array( '/', '/wp-admin', '/wp-login.php', '/wp-cron.php', '/xmlrpc.php' );
        $normalized_request = self::normalize_url( $request_path );
        foreach ( $safe_paths as $sp ) {
            if ( $normalized_request === self::normalize_url( $sp ) ) return;
        }

        // ── Check redirect rules ──
        $redirect = $this->find_redirect_rule( $request_path );
        if ( $redirect ) {
            // v3.32.12 Patch AA — Yield UNIQUEMENT 'import' au plugin externe.
            // v1.1.19 : une regle « import » cede de nouveau la main a
            // l'extension de redirection active, SAUF les lignes importees par CSV depuis la 1.1.19
            // (notes « [csv] ... », voir ajax_import_csv()), qui n'existent que chez nous. La 1.1.18
            // ne cedait plus que les notes « [src=... ] » : les copies faites AVANT cette marque (notes
            // libres) etaient alors servies par Hack The SEO, sur les adresses avec parametre que
            // l'extension ne reconnait pas, et meme apres que le client les avait modifiees ou
            // supprimees dans son extension. Une ligne CSV d'avant la 1.1.19 n'a pas de marque :
            // indiscernable d'une copie ancienne, elle cede comme jusqu'en 1.1.17.
            // v1.1.24 : the rule only yields to the extension IT CAME FROM (« [src=...] » mark), when that
            // extension is still active with its redirects. Any listed extension used to switch it off.
            if ( 'import' === ( $redirect['origin'] ?? '' ) && 0 !== strpos( (string) ( $redirect['notes'] ?? '' ), '[csv]' )
                && $this->extension_d_origine_sert_encore( (string) ( $redirect['notes'] ?? '' ) ) ) {
                return; // yield to external plugin (règle dupliquée depuis import)
            }

            // v1.1.24 : a « pattern » rule suggested by the 404 screen only serves addresses WordPress
            // cannot serve. A live page (post, page, archive) at that address keeps being served.
            if ( 'pattern' === ( $redirect['origin'] ?? '' ) && ! is_404() ) {
                return;
            }

            // v1.0.9 (BUG 1) — Filet runtime : ne JAMAIS servir une redirection AUTO (cocon,
            // slug_change, ai_*, pattern, import) dont la source résout en réalité vers un post/page
            // PUBLIÉ. Cas : article restauré depuis la corbeille (301 vers la catégorie devenue
            // obsolète) ou règle importée périmée. La page vivante reste accessible à son URL
            // canonique. Coûte 1 lookup, UNIQUEMENT sur une requête qui a déjà matché une règle. Les
            // règles 'manual' restent honorées (redirection explicite voulue par l'admin).
            // v1.1.19 : sauf les redirections d'une page concurrente choisies
            // dans l'ecran des conflits (origine « cocon » sans « trashed » dans les notes) : elles
            // visent EXPRES une page encore en ligne. Le filet les ignorait, le choix du client ne
            // faisait donc rien (mesure : 200 au lieu de 301).
            $hts_fusion_voulue = 'cocon' === ( $redirect['origin'] ?? '' ) && false === stripos( (string) ( $redirect['notes'] ?? '' ), 'trashed' );
            if ( ( $redirect['origin'] ?? '' ) !== 'manual' && ! $hts_fusion_voulue ) {
                // v1.1.18 : origine du site + chemin demande. home_url( $request_path ) doublait le
                // dossier d'un site en sous-repertoire (« /wp/wp/x/ ») : le filet ne resolvait rien.
                $live_id = htsfree_url_to_postid( untrailingslashit( (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url( '/' ) ) ) . $request_path );
                if ( $live_id > 0 ) {
                    $live_post = get_post( $live_id );
                    if ( $live_post && $live_post->post_status === 'publish' ) {
                        // v1.1.19 : une regle « corbeille » ou « changement
                        // d'adresse » perimee est desactivee une fois (visible dans l'ecran Redirections),
                        // au lieu d'etre ignoree a chaque visite en restant affichee comme active.
                        if ( self::regle_d_adresse_liberee( $redirect ) ) {
                            self::desactiver_regles_liberees( array( (int) $redirect['id'] ), self::normalize_url( $request_path ) );
                            return;
                        }
                        if ( function_exists( 'htsfree_add_log' ) ) {
                            htsfree_add_log( sprintf( 'Redirect skipped: %s resolves to published post #%d (stale rule #%d ignored)', $request_path, $live_id, (int) $redirect['id'] ), 'info', 'redirects' );
                        }
                        return;
                    }
                }
            }

            $target = $redirect['target_url'];

            // Loop protection: don't redirect to self
            $target_path = wp_parse_url( $target, PHP_URL_PATH ) ?: $target;
            $current_path = self::normalize_url( $request_path );
            $target_norm  = self::normalize_url( $target_path );

            // v1.1.18 : une cible sur un AUTRE hote ne boucle pas.
            if ( $target_norm === $current_path && ! self::cible_externe( $target ) ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( 'Redirect loop blocked: ' . $current_path . ' → ' . $target, 'warning', 'redirects' );
                }
                return;
            }

            // v1.0.9 (BUG 14) — Anti-boucle RÉCIPROQUE au runtime. Chaque requête ne voit qu'UN saut,
            // donc la garde self-redirect ci-dessus ne détecte pas une paire regex A→B / B→A (le
            // navigateur fait le ping-pong sur plusieurs requêtes → ERR_TOO_MANY_REDIRECTS). Re-passe
            // d'UN niveau : si la cible re-redirige exactement vers la source courante, on coupe (on
            // ne redirige pas : la page réelle ou le 404 s'affiche) et on loggue. 1 lookup, seulement
            // sur une requête déjà matchée ; une chaîne légitime A→B→C ne matche pas (C ≠ A).
            // v1.1.18 : pas pour une cible sur un autre domaine. Son chemin retombe sur la regle
            // elle-meme (« /x/ » vers « https://nouveau.fr/x/ ») : la garde croyait a une boucle.
            if ( $target_norm !== '' && (int) $redirect['redirect_type'] !== 410 && ! self::cible_externe( $target ) ) {
                $next_rule = $this->find_redirect_rule( $target_path );
                if ( $next_rule ) {
                    $next_target_path = self::normalize_url( wp_parse_url( $next_rule['target_url'], PHP_URL_PATH ) ?: $next_rule['target_url'] );
                    if ( $next_target_path === $current_path ) {
                        if ( function_exists( 'htsfree_add_log' ) ) {
                            htsfree_add_log( sprintf( 'Reciprocal redirect loop blocked at runtime: %s <-> %s (rules #%d / #%d)', $current_path, $target_norm, (int) $redirect['id'], (int) $next_rule['id'] ), 'warning', 'redirects' );
                        }
                        return;
                    }
                }
            }

            // Update hit count
            $rules_table = $wpdb->prefix . self::TABLE_RULES;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; row caching is not applicable here.
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$rules_table} SET hit_count = hit_count + 1, last_hit = NOW() WHERE id = %d",
                $redirect['id']
            ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

            $rtype = (int) $redirect['redirect_type'];

            // 410 Gone: no Location header, send proper HTTP 410 + noindex for fast deindexation
            if ( $rtype === 410 ) {
                status_header( 410 );
                header( 'X-Robots-Tag: noindex' );
                nocache_headers();
                if ( file_exists( get_404_template() ) ) {
                    include get_404_template();
                } else {
                    echo '<!DOCTYPE html><html><head><title>410 Gone</title></head><body><h1>410 Gone</h1><p>' . esc_html__( 'This page has been permanently removed.', 'hack-the-seo' ) . '</p></body></html>';
                }
                exit;
            }

            // v1.0.14 — Conserver la query string entrante (utm_*, gclid, filtres boutique,
            // pagination) : sans elle, un visiteur venu d'une campagne sur une ancienne URL perd
            // son attribution (compté « direct » dans GA4/Ads) et les filtres d'une ancienne URL
            // de catégorie sont perdus. Report UNIQUEMENT si la cible ne porte ni query ni
            // fragment : on ne réécrit jamais une cible déjà paramétrée. Le filtre
            // 'hts_redirect_forward_query' permet de désactiver le report.
            $hts_qs_pos     = strpos( $request_uri, '?' );
            $incoming_query = ( false !== $hts_qs_pos ) ? substr( $request_uri, $hts_qs_pos + 1 ) : '';
            if ( '' !== $incoming_query
                && strpos( $target, '?' ) === false
                && strpos( $target, '#' ) === false
                && apply_filters( 'htsfree_redirect_forward_query', true, $target, $request_path ) ) {
                $target .= '?' . $incoming_query;
            }

            wp_redirect( $target, $rtype ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- redirect engine intentionally sends visitors to admin-configured destinations, which may be external; wp_safe_redirect would break that. exit() follows.
            exit;
        }

        // v3.6.8: Pass FULL URI (with QS) so should_skip_404 can filter plugin patterns
        // v1.1.24 : only a real 404 is logged (WordPress may still redirect this address itself).
        if ( is_404() && ! self::wordpress_redirigera() ) {
            $this->log_404( $request_uri );
        }
    }

    /**
     * v1.1.24 : will WordPress redirect this 404 itself (redirect_canonical, including the guessed
     * permalink)? Redirects nothing: only asks for the address.
     *
     * @return bool
     */
    public static function wordpress_redirigera() {
        if ( ! function_exists( 'redirect_canonical' ) || false === has_action( 'template_redirect', 'redirect_canonical' ) ) {
            return false;
        }
        $cible = redirect_canonical( null, false );
        if ( is_string( $cible ) && '' !== $cible ) {
            return true;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, read the same way core does.
        if ( function_exists( 'redirect_guess_404_permalink' ) && apply_filters( 'do_redirect_guess_404_permalink', true ) ) {
            $devinee = redirect_guess_404_permalink();
            if ( is_string( $devinee ) && '' !== $devinee ) {
                return true;
            }
        }
        return false;
    }

    /**
     * v1.1.24 : is the extension an imported rule came from (« [src=...] » mark) still active with its
     * redirects? Without a mark, only extensions that keep a list of redirects count.
     *
     * @param string $notes
     * @return bool
     */
    private function extension_d_origine_sert_encore( $notes ) {
        if ( get_option( 'hts_force_disable_manual_redirects', false ) ) {
            return true;
        }
        $actives = self::sources_de_redirections_actives();
        if ( preg_match( '/^\[src=([a-z0-9_]+)\]/i', (string) $notes, $m ) ) {
            return isset( $actives[ strtolower( $m[1] ) ] );
        }
        $sans_liste = array( '404_to_301' => true, 'all_404_redirect_to_homepage' => true, 'permalink_manager' => true, 'custom_permalinks' => true );
        if ( array_diff_key( $actives, $sans_liste ) ) {
            return true;
        }
        $declaree = apply_filters( 'htsfree_external_redirect_plugin_detected', null );
        return is_array( $declaree ) && ! empty( $declaree['label'] );
    }

    /**
     * v1.1.24 : active redirect extensions, keyed by their « [src=...] » mark (the one written by the
     * import wizard). Rank Math only counts when its redirections module is on.
     *
     * @return array<string,bool>
     */
    private static function sources_de_redirections_actives() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $sources = array(
            'redirection_john_godley'      => array( 'redirection/redirection.php' ),
            'safe_redirect_manager'        => array( 'safe-redirect-manager/safe-redirect-manager.php' ),
            'simple_301'                   => array( 'simple-301-redirects/wp-simple-301-redirects.php' ),
            'webfactory_301'               => array( '301-redirects/301-redirects.php' ),
            'quick_301'                    => array( 'quick-301-redirects/quick-301-redirects.php' ),
            '404_to_301'                   => array( '404-to-301/404-to-301.php' ),
            'all_404_redirect_to_homepage' => array( 'all-404-redirect-to-homepage/all-404-redirect-to-homepage.php' ),
            'permalink_manager'            => array( 'permalink-manager/permalink-manager.php' ),
            'custom_permalinks'            => array( 'custom-permalinks/custom-permalinks.php' ),
            'rank_math'                    => array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' ),
            'yoast_premium'                => array( 'wordpress-seo-premium/wp-seo-premium.php' ),
            'aioseo_pro'                   => array( 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' ),
            'seopress'                     => array( 'wp-seopress-pro/seopress-pro.php' ),
            'seopress_pro'                 => array( 'wp-seopress-pro/seopress-pro.php' ),
        );
        $actives = array();
        foreach ( $sources as $src => $fichiers ) {
            foreach ( $fichiers as $fichier ) {
                if ( ! is_plugin_active( $fichier ) ) {
                    continue;
                }
                if ( 'rank_math' === $src && class_exists( '\\RankMath\\Helper' ) && method_exists( '\\RankMath\\Helper', 'is_module_active' )
                    && ! \RankMath\Helper::is_module_active( 'redirections' ) ) {
                    continue;
                }
                $actives[ $src ] = true;
                break;
            }
        }
        return $actives;
    }

    /**
     * Find matching redirect rule for a URI.
     * Priority: exact match > regex match.
     */
    /**
     * v3.32.6 — Detect if Redirection plugin (John Godley) is active.
     * Quand actif, HTS yield les redirections importées et ne traite que ses
     * origines internes (changement de slug, suppression, pattern, suggestions locales).
     */
    private function is_redirection_plugin_active() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        return is_plugin_active( 'redirection/redirection.php' );
    }

    /**
     * v3.32.7 — Detect any known external redirect plugin (18 plugins covered).
     * Returns array { slug, label, plugin_file, detected_via } or null.
     *
     * 3-level detection :
     *   1. Hardcoded list of dedicated + SEO suite plugins
     *   2. Filter hook 'hts_external_redirect_plugin_detected'
     *   3. Manual toggle option 'hts_force_disable_manual_redirects'
     */
    private function get_active_external_redirect_plugin() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // NIVEAU 1 — Plugins dédiés redirection
        $dedicated = array(
            'redirection/redirection.php'                      => 'Redirection (John Godley)',
            'safe-redirect-manager/safe-redirect-manager.php'  => 'Safe Redirect Manager',
            'simple-301-redirects/wp-simple-301-redirects.php' => 'Simple 301 Redirects',
            '301-redirects/301-redirects.php'                  => '301 Redirects (WebFactory)',
            'quick-301-redirects/quick-301-redirects.php'      => 'Quick 301 Redirects',
            '404-to-301/404-to-301.php'                        => '404 to 301',
            'all-404-redirect-to-homepage/all-404-redirect-to-homepage.php' => 'All 404 Redirect to Homepage',
            // v3.32.12 Patch BB — Pretty Links et ThirstyAffiliates RETIRÉS (plugins d'affiliation, pas de redirection SEO).
            'permalink-manager/permalink-manager.php'          => 'Permalink Manager',
            'custom-permalinks/custom-permalinks.php'          => 'Custom Permalinks',
        );
        foreach ( $dedicated as $file => $label ) {
            if ( is_plugin_active( $file ) ) {
                return array(
                    'slug'         => sanitize_title( $label ),
                    'label'        => $label,
                    'plugin_file'  => $file,
                    'detected_via' => 'dedicated',
                );
            }
        }

        // NIVEAU 1bis — Plugins SEO avec module Redirections
        $seo_suites = array(
            'rank-math' => array(
                'files' => array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' ),
                'label' => 'Rank Math (module Redirections)',
                'check' => function() {
                    if ( class_exists( '\\RankMath\\Helper' )
                         && method_exists( '\\RankMath\\Helper', 'is_module_active' ) ) {
                        return \RankMath\Helper::is_module_active( 'redirections' );
                    }
                    return true; // Rank Math active le module par défaut
                },
            ),
            'yoast-premium' => array(
                'files' => array( 'wordpress-seo-premium/wp-seo-premium.php' ),
                'label' => 'Yoast SEO Premium (module Redirects)',
                'check' => function() { return true; },
            ),
            'aioseo-pro' => array(
                'files' => array( 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' ),
                'label' => 'All in One SEO Pro (module Redirection Manager)',
                'check' => function() { return true; },
            ),
            'seopress-pro' => array(
                'files' => array( 'wp-seopress-pro/seopress-pro.php' ),
                'label' => 'SEOPress Pro (module Redirections)',
                'check' => function() { return true; },
            ),
        );
        foreach ( $seo_suites as $slug => $cfg ) {
            foreach ( $cfg['files'] as $file ) {
                if ( is_plugin_active( $file ) ) {
                    $check_cb = $cfg['check'];
                    if ( is_callable( $check_cb ) && $check_cb() ) {
                        return array(
                            'slug'         => $slug,
                            'label'        => $cfg['label'],
                            'plugin_file'  => $file,
                            'detected_via' => 'seo_suite',
                        );
                    }
                }
            }
        }

        // NIVEAU 2 — Filter hook pour plugins non listés
        $custom = apply_filters( 'htsfree_external_redirect_plugin_detected', null );
        if ( is_array( $custom ) && ! empty( $custom['label'] ) ) {
            $custom['detected_via'] = 'filter';
            if ( empty( $custom['slug'] ) ) $custom['slug'] = sanitize_title( $custom['label'] );
            if ( ! isset( $custom['plugin_file'] ) ) $custom['plugin_file'] = null;
            return $custom;
        }

        // NIVEAU 3 — Toggle manuel utilisateur (panic button)
        if ( get_option( 'hts_force_disable_manual_redirects', false ) ) {
            return array(
                'slug'         => 'manual-override',
                'label'        => __( 'HTS redirects turned off manually (settings)', 'hack-the-seo' ),
                'plugin_file'  => null,
                'detected_via' => 'manual_toggle',
            );
        }

        return null;
    }

    /**
     * v3.32.7 Patch K — Bandeau cohabitation sur page admin Redirects (fallback admin_notices).
     */
    public function maybe_show_cohabit_notice() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen ) return;
        if ( strpos( (string) $screen->id, 'htsfree-redirections' ) === false ) return;
        $external = $this->get_active_external_redirect_plugin();
        if ( $external === null ) return;
        // v3.32.11 Patch X — skip si l'utilisateur a dismissed pour ce plugin
        $slug = isset( $external['slug'] ) ? sanitize_key( $external['slug'] ) : '';
        if ( $slug !== '' && get_option( 'htsfree_cohabit_notice_dismissed_' . $slug, false ) ) {
            return;
        }
        $this->render_cohabitation_notice( $external );
    }

    /**
     * v3.32.7 Patch K — HTML du bandeau cohabitation (réutilisable).
     */
    private function render_cohabitation_notice( $external ) {
        $label = isset( $external['label'] ) ? (string) $external['label'] : '';
        $via   = isset( $external['detected_via'] ) ? (string) $external['detected_via'] : '';
        // v3.32.11 Patch X — slug + nonce pour bouton dismiss par-plugin
        $slug  = isset( $external['slug'] ) ? sanitize_key( $external['slug'] ) : '';
        $nonce = wp_create_nonce( 'htsfree_cohabit_notice' );
        ?>
        <div class="notice notice-info hts-notice hts-cohabit-notice"
             data-slug="<?php echo esc_attr( $slug ); ?>"
             data-nonce="<?php echo esc_attr( $nonce ); ?>"
             style="border-left-width:4px;padding:12px 16px;margin:16px 0;position:relative;">
            <p style="margin:0 0 8px;font-size:14px;">
                <strong>&#8505;&#65039; <?php esc_html_e( 'Plugin detected:', 'hack-the-seo' ); ?> <?php echo esc_html( $label ); ?></strong>
                <?php if ( $via === 'manual_toggle' ) : ?>
                    <span style="opacity:.7;"><?php esc_html_e( '(enabled manually in settings)', 'hack-the-seo' ); ?></span>
                <?php endif; ?>
            </p>
            <p style="margin:0;font-size:13px;line-height:1.5;">
                <?php
                printf(
                    /* translators: 1: opening <strong> tag, 2: closing </strong> tag. */
                    esc_html__( 'To avoid conflicts, Hack The SEO applies its own rules (slug change, page deletion, local suggestions that you approve) and %1$sleaves you in control%2$s of imported redirects.', 'hack-the-seo' ),
                    '<strong>', '</strong>'
                );
                ?>
                <br><?php
                printf(
                    /* translators: 1: opening <strong> tag, 2: closing </strong> tag, 3: the external plugin name. */
                    esc_html__( 'Imported %1$sredirects%2$s remain to be managed in %3$s.', 'hack-the-seo' ),
                    '<strong>', '</strong>', esc_html( $label )
                );
                ?>
            </p>
            <p style="margin:8px 0 0;font-size:13px;line-height:1.5;border-top:1px solid rgba(0,0,0,.05);padding-top:8px;">
                &#128161; <strong><?php esc_html_e( 'Manage everything from Hack The SEO?', 'hack-the-seo' ); ?></strong>
                <?php
                printf(
                    /* translators: 1: the external plugin name, 2: the "WordPress > Plugins" menu path (bold). */
                    esc_html__( 'Whenever you like, deactivate %1$s from %2$s.', 'hack-the-seo' ),
                    esc_html( $label ),
                    '<strong>WordPress &rsaquo; Plugins</strong>'
                );
                ?>
                <?php
                printf(
                    /* translators: 1: opening <strong> tag, 2: closing </strong> tag, 3: opening <strong> tag, 4: closing </strong> tag. */
                    esc_html__( 'We will detect the deactivation and offer to import all your redirects in one click, %1$swith a preview%2$s and %3$ssecure validation%4$s (invalid rules are automatically rejected).', 'hack-the-seo' ),
                    '<strong>', '</strong>', '<strong>', '</strong>'
                );
                ?>
                <br>
                <span style="opacity:.85;">&#8627; <?php esc_html_e( 'No downtime: Hack The SEO takes over immediately.', 'hack-the-seo' ); ?></span>
            </p>
            <p style="margin:10px 0 0;text-align:right;">
                <a href="#" class="hts-dismiss-cohabit-notice"
                   style="font-size:12px;color:#666;text-decoration:none;cursor:pointer;"
                   data-slug="<?php echo esc_attr( $slug ); ?>">
                    &#x2715; <?php esc_html_e( 'Got it, don\'t show again', 'hack-the-seo' ); ?>
                </a>
            </p>
        </div>
        <?php
        // Le script n'est plus écrit en balise : il est remis au coeur, sur une
        // poignée dédiée déclarée dépendante de « jquery ». Le code n'agit que
        // par délégation sur document, il fonctionne donc identiquement depuis
        // le pied de page.
        $js = <<<'HTSJS'
        (function($){
            $(document).off('click.htsCohabitNotice')
                       .on('click.htsCohabitNotice','.hts-dismiss-cohabit-notice',function(e){
                e.preventDefault();
                var $link   = $(this);
                var $notice = $link.closest('.hts-cohabit-notice');
                var slug    = $link.data('slug') || $notice.data('slug');
                var nonce   = $notice.data('nonce');
                if ( ! slug || ! nonce ) return;
                $.post(ajaxurl, {
                    action: 'htsfree_dismiss_cohabit_notice',
                    slug:   slug,
                    nonce:  nonce
                }, function(){
                    $notice.fadeOut(200);
                });
            });
        })(jQuery);
HTSJS;
        self::enqueue_notice_js( 'hts-redirects-cohabit-notice', $js );
    }

    /**
     * Remet un script de bandeau au coeur, sur une poignée dédiée.
     *
     * Poignée dédiée plutôt que la poignée « htsfree-inline » partagée : ces
     * scripts appellent jQuery, et la dépendance doit être déclarée. Une
     * poignée enregistrée ici, pendant admin_notices, n'a jamais été traitée :
     * WordPress l'imprime dans le pied de page, après jQuery.
     *
     * @param string $poignee Identifiant de la poignée.
     * @param string $js      Code, sans balise script.
     * @return void
     */
    private static function enqueue_notice_js( $poignee, $js ) {
        $js = trim( (string) $js );
        if ( '' === $js ) {
            return;
        }
        if ( ! wp_script_is( $poignee, 'registered' ) ) {
            wp_register_script( $poignee, false, array( 'jquery' ), HTSFREE_VERSION, true );
        }
        wp_enqueue_script( $poignee );
        wp_add_inline_script( $poignee, $js );
    }

    /**
     * v3.32.8 Patch N — Liste TOUS les plugins externes de redirection actifs.
     * Scanne intégralement (vs get_active_external_redirect_plugin qui retourne le 1er).
     * @return array { slug => array{ slug, label, plugin_file, detected_via } }
     */
    private function get_all_active_external_redirect_plugins() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $found = array();
        $dedicated = array(
            'redirection/redirection.php'                      => 'Redirection (John Godley)',
            'safe-redirect-manager/safe-redirect-manager.php'  => 'Safe Redirect Manager',
            'simple-301-redirects/wp-simple-301-redirects.php' => 'Simple 301 Redirects',
            '301-redirects/301-redirects.php'                  => '301 Redirects (WebFactory)',
            'quick-301-redirects/quick-301-redirects.php'      => 'Quick 301 Redirects',
            '404-to-301/404-to-301.php'                        => '404 to 301',
            'all-404-redirect-to-homepage/all-404-redirect-to-homepage.php' => 'All 404 Redirect to Homepage',
            // v3.32.12 Patch BB — Pretty Links et ThirstyAffiliates RETIRÉS (plugins d'affiliation).
            'permalink-manager/permalink-manager.php'          => 'Permalink Manager',
            'custom-permalinks/custom-permalinks.php'          => 'Custom Permalinks',
        );
        foreach ( $dedicated as $file => $label ) {
            if ( is_plugin_active( $file ) ) {
                $slug = sanitize_title( $label );
                $found[ $slug ] = array(
                    'slug'         => $slug,
                    'label'        => $label,
                    'plugin_file'  => $file,
                    'detected_via' => 'dedicated',
                );
            }
        }
        $seo_suites = array(
            'rank-math'     => array(
                'files' => array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' ),
                'label' => 'Rank Math (module Redirections)',
            ),
            'yoast-premium' => array(
                'files' => array( 'wordpress-seo-premium/wp-seo-premium.php' ),
                'label' => 'Yoast SEO Premium (module Redirects)',
            ),
            'aioseo-pro'    => array(
                'files' => array( 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' ),
                'label' => 'All in One SEO Pro (module Redirection Manager)',
            ),
            'seopress-pro'  => array(
                'files' => array( 'wp-seopress-pro/seopress-pro.php' ),
                'label' => 'SEOPress Pro (module Redirections)',
            ),
        );
        foreach ( $seo_suites as $slug => $cfg ) {
            foreach ( $cfg['files'] as $file ) {
                if ( is_plugin_active( $file ) ) {
                    if ( $slug === 'rank-math' && class_exists( '\\RankMath\\Helper' )
                         && method_exists( '\\RankMath\\Helper', 'is_module_active' ) ) {
                        if ( ! \RankMath\Helper::is_module_active( 'redirections' ) ) {
                            continue 2;
                        }
                    }
                    $found[ $slug ] = array(
                        'slug'         => $slug,
                        'label'        => $cfg['label'],
                        'plugin_file'  => $file,
                        'detected_via' => 'seo_suite',
                    );
                    break;
                }
            }
        }
        $custom = apply_filters( 'htsfree_external_redirect_plugin_detected', null );
        if ( is_array( $custom ) && ! empty( $custom['slug'] ) && ! empty( $custom['label'] ) ) {
            $custom['detected_via'] = 'filter';
            if ( ! isset( $custom['plugin_file'] ) ) $custom['plugin_file'] = null;
            $found[ $custom['slug'] ] = $custom;
        }
        return $found;
    }

    /**
     * v3.32.8 Patch N — Normalise legacy v3.32.7 (mono-plugin) vers multi-plugins.
     */
    private function normalize_last_seen( $raw ) {
        if ( ! is_array( $raw ) || empty( $raw ) ) return array();
        $first_key = array_key_first( $raw );
        if ( is_string( $first_key ) && isset( $raw[ $first_key ]['slug'] ) ) {
            return $raw;
        }
        if ( isset( $raw['slug'] ) && isset( $raw['label'] ) ) {
            return array( $raw['slug'] => $raw );
        }
        return array();
    }

    /**
     * v3.32.9 Patch S — Dédup par-plugin (vs globale buggée v3.32.8).
     * Compte les entrées origin='import' AVEC marqueur [src=<slug>] dans notes.
     * Mapping plugin_slug HTS (sanitize_title des labels) → source slug du préfixe notes.
     * Fallback legacy (entrées sans marqueur) : retourne false → propose l'offre par défaut.
     */
    private function is_plugin_already_imported( $plugin_slug ) {
        global $wpdb;
        $table = $wpdb->prefix . 'hts_redirects';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; row caching is not applicable here.
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
            return false;
        }
        // Map slug HTS (last_seen format) → source slug utilisé dans le préfixe notes [src=...]
        $source_map = array(
            'redirection-john-godley'      => 'redirection_john_godley',
            'safe-redirect-manager'        => 'safe_redirect_manager',
            'simple-301-redirects'         => 'simple_301',
            '301-redirects-webfactory'     => 'webfactory_301',
            'quick-301-redirects'          => 'quick_301',
            '404-to-301'                   => '404_to_301',
            'all-404-redirect-to-homepage' => 'all_404_redirect_to_homepage',
            'pretty-links'                 => 'pretty_links',
            'thirstyaffiliates'            => 'thirstyaffiliates',
            'permalink-manager'            => 'permalink_manager',
            'custom-permalinks'            => 'custom_permalinks',
            'rank-math'                    => 'rank_math',
            'yoast-premium'                => 'yoast_premium',
            'aioseo-pro'                   => 'aioseo_pro',
            'seopress-pro'                 => 'seopress_pro',
        );
        $source_slug = isset( $source_map[ $plugin_slug ] ) ? $source_map[ $plugin_slug ] : $plugin_slug;
        $like_pattern = '[src=' . $source_slug . ']%';
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; the table name is an internal constant and the LIKE value is bound via $wpdb->prepare().
        $count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE origin = 'import' AND notes LIKE %s",
            $like_pattern
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // Seuil 3 entrées par-plugin (plus strict que v3.32.8 globale=5, car maintenant précis)
        if ( $count >= 3 ) return true;
        // Fallback legacy v3.32.6-v3.32.8 : entrées origin='import' sans marqueur [src=...]
        // → on ne peut pas attribuer à un plugin spécifique. Conservative : retourner false
        // pour proposer l'offre. L'utilisateur peut Ignorer si déjà fait.
        return false;
    }

    /**
     * v3.32.8 Patch N — Crée une offre d'import pour un plugin externe disparu
     * SI elle n'a pas déjà été dismissed et n'est pas en doublon (Patch P).
     */
    private function maybe_create_import_offer( $prev_data ) {
        if ( empty( $prev_data['slug'] ) ) return;
        $slug = $prev_data['slug'];
        if ( get_option( 'htsfree_import_offer_dismissed_' . sanitize_key( $slug ), false ) ) return;
        if ( $this->is_plugin_already_imported( $slug ) ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                /* translators: %s: plugin slug. */
                htsfree_add_log( sprintf( __( 'Plugin %s deactivated but already imported into HTS (5+ entries): offer skipped', 'hack-the-seo' ), $slug ), 'info', 'redirects' );
            }
            return;
        }
        $offers = get_option( 'htsfree_pending_import_offers', array() );
        if ( ! is_array( $offers ) ) $offers = array();
        if ( ! isset( $offers[ $slug ] ) ) {
            $offers[ $slug ] = array(
                'slug'        => $slug,
                'label'       => $prev_data['label'] ?? $slug,
                'plugin_file' => $prev_data['plugin_file'] ?? null,
                'offered_at'  => current_time( 'mysql' ),
            );
            update_option( 'htsfree_pending_import_offers', $offers, false );
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( sprintf( 'Import offer created for missing plugin: %s', $prev_data['label'] ?? $slug ), 'info', 'redirects' );
            }
        }
    }

    /**
     * v3.32.8 Patch N — Tracking multi-plugins. Détecte transitions actif → désactivé
     * sur CHAQUE plugin externe indépendamment. Compat rétro format v3.32.7.
     */
    public function detect_external_plugin_state_change() {
        $current_set  = $this->get_all_active_external_redirect_plugins();
        $previous_raw = get_option( 'htsfree_external_redirect_plugin_last_seen', null );
        $previous_set = $this->normalize_last_seen( $previous_raw );

        foreach ( $previous_set as $slug => $prev_data ) {
            if ( ! isset( $current_set[ $slug ] ) ) {
                $this->maybe_create_import_offer( $prev_data );
            }
        }

        $pending_all = get_option( 'htsfree_pending_import_offers', array() );
        if ( is_array( $pending_all ) ) {
            $changed = false;
            foreach ( array_keys( $pending_all ) as $pending_slug ) {
                if ( isset( $current_set[ $pending_slug ] ) ) {
                    unset( $pending_all[ $pending_slug ] );
                    $changed = true;
                    if ( function_exists( 'htsfree_add_log' ) ) {
                        /* translators: %s: plugin slug. */
                        htsfree_add_log( sprintf( __( 'Plugin %s reactivated: import offer cleared', 'hack-the-seo' ), $pending_slug ), 'info', 'redirects' );
                    }
                }
            }
            if ( $changed ) update_option( 'htsfree_pending_import_offers', $pending_all, false );
        }

        $new_last_seen = array();
        foreach ( $current_set as $slug => $data ) {
            $new_last_seen[ $slug ] = array(
                'slug'        => $data['slug'],
                'label'       => $data['label'],
                'plugin_file' => $data['plugin_file'] ?? null,
                'seen_at'     => current_time( 'mysql' ),
            );
        }
        update_option( 'htsfree_external_redirect_plugin_last_seen', $new_last_seen, false );
    }

    /**
     * v3.32.8 Patch N — Bandeau admin multi-offres (1 bandeau par plugin disparu).
     * Compat rétro avec ancien format singulier hts_pending_import_offer (v3.32.7).
     */
    public function maybe_show_import_offer_notice() {
        $offers = get_option( 'htsfree_pending_import_offers', array() );
        // Compat rétro v3.32.7 : migrate ancien format singulier vers pluriel
        // v1.1.18 : hts_pending_import_offer est une option du payant : jamais lue ni
        // supprimee ici tant qu'il est installe.
        if ( ( empty( $offers ) || ! is_array( $offers ) ) && ! ( function_exists( 'htsfree_paid_is_installed' ) && htsfree_paid_is_installed() ) ) {
            $legacy = get_option( 'hts_pending_import_offer', null );
            if ( is_array( $legacy ) && ! empty( $legacy['slug'] ) ) {
                $offers = array( $legacy['slug'] => $legacy );
                update_option( 'htsfree_pending_import_offers', $offers, false );
                delete_option( 'hts_pending_import_offer' );
            }
        }
        if ( empty( $offers ) ) return;

        // Garde d'écran. L'ancien test « l'identifiant contient hts » était faux
        // DANS LES DEUX SENS : « admin_page_htsfree-onboarding » le passait, donc ce
        // bandeau s'affichait en plein parcours de configuration, tandis que
        // « toplevel_page_hack-the-seo » ne le passait PAS, donc il se taisait
        // sur le tableau de bord — le seul écran où il a sa place. Même logique
        // que HTS_Growth::is_own_screen().
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen ) return;
        $screen_id = (string) $screen->id;
        foreach ( array( 'htsfree-onboarding', 'htsfree-migration-wizard' ) as $hts_setup_screen ) {
            if ( false !== strpos( $screen_id, $hts_setup_screen ) ) return;
        }
        if ( false === strpos( $screen_id, 'hack-the-seo' ) && false === strpos( $screen_id, '_page_htsfree-' ) ) return;

        foreach ( $offers as $offer ) {
            $this->render_import_offer_notice( $offer );
        }
    }

    /**
     * v3.32.8 Patch N — HTML d'un bandeau d'offre d'import (par plugin disparu).
     */
    private function render_import_offer_notice( $offer ) {
        $label = esc_html( (string) ( $offer['label'] ?? $offer['slug'] ?? '' ) );
        $slug  = sanitize_key( $offer['slug'] ?? '' );
        if ( $slug === '' ) return;
        $nonce = wp_create_nonce( 'htsfree_import_offer' );
        ?>
        <div class="notice notice-warning hts-notice hts-import-offer"
             data-slug="<?php echo esc_attr( $slug ); ?>"
             data-nonce="<?php echo esc_attr( $nonce ); ?>"
             style="border-left-width:4px;padding:12px 16px;">
            <p style="margin:0 0 8px;font-size:14px;">
                <strong>&#9888;&#65039; <?php
                    /* translators: %s: the deactivated plugin name. */
                    printf( esc_html__( 'Deactivated plugin %s detected.', 'hack-the-seo' ), esc_html( $label ) );
                ?></strong>
            </p>
            <p style="margin:0 0 10px;font-size:13px;line-height:1.5;">
                <?php esc_html_e( 'Do you want to import its redirects into Hack The SEO to make sure they keep working?', 'hack-the-seo' ); ?>
                <br><?php
                printf(
                    /* translators: 1: opening <strong> tag, 2: closing </strong> tag. */
                    esc_html__( 'The import is %1$sprotected%2$s: invalid rules (orphaned sources, broken targets) are automatically rejected.', 'hack-the-seo' ),
                    '<strong>', '</strong>'
                );
                ?>
            </p>
            <p style="margin:0;">
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-migration-wizard&source=' . urlencode( $slug ) . '&action=preview' ) ); ?>"
                   class="button button-primary"><?php esc_html_e( 'Preview before import', 'hack-the-seo' ); ?></a>
                &nbsp;
                <a href="#" class="button hts-dismiss-import-offer"
                   data-slug="<?php echo esc_attr( $slug ); ?>"><?php esc_html_e( 'Dismiss permanently', 'hack-the-seo' ); ?></a>
            </p>
        </div>
        <?php
        // Même traitement que le bandeau de cohabitation : le code part au
        // coeur, sur une poignée dédiée dépendante de « jquery ».
        $js = <<<'HTSJS'
        (function($){
            $(document).off('click.htsImportOffer').on('click.htsImportOffer','.hts-dismiss-import-offer',function(e){
                e.preventDefault();
                var slug = $(this).data('slug');
                var $notice = $(this).closest('.hts-import-offer');
                $.post(ajaxurl, {
                    action: 'htsfree_dismiss_import_offer',
                    slug: slug,
                    nonce: $notice.data('nonce')
                }, function(){
                    $notice.fadeOut();
                });
            });
        })(jQuery);
HTSJS;
        self::enqueue_notice_js( 'hts-redirects-import-offer', $js );
    }

    /**
     * v3.32.7 Patch L — AJAX : dismiss définitif de l'offre d'import.
     * v3.32.8 Patch N — Adapté au nouveau format multi-plugins hts_pending_import_offers.
     */
    public function ajax_dismiss_import_offer() {
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'forbidden', 403 );
        check_ajax_referer( 'htsfree_import_offer', 'nonce' );
        $slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
        if ( $slug === '' ) wp_send_json_error( 'empty_slug' );
        update_option( 'htsfree_import_offer_dismissed_' . $slug, current_time( 'mysql' ), false );
        // v3.32.8 — supprimer uniquement l'offre du slug ciblé (multi-plugins)
        $offers = get_option( 'htsfree_pending_import_offers', array() );
        if ( is_array( $offers ) && isset( $offers[ $slug ] ) ) {
            unset( $offers[ $slug ] );
            update_option( 'htsfree_pending_import_offers', $offers, false );
        }
        // Compat rétro : nettoyer l'ancienne option singulière si présente
        // v1.1.18 : sauf si le payant est installe (c'est son option).
        if ( ! ( function_exists( 'htsfree_paid_is_installed' ) && htsfree_paid_is_installed() ) ) {
            delete_option( 'hts_pending_import_offer' );
        }
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( 'Import offer dismissed for ' . $slug, 'info', 'redirects' );
        }
        wp_send_json_success();
    }

    /**
     * v3.32.11 Patch X — AJAX : dismiss définitif du bandeau cohabitation par-plugin.
     * Si l'utilisateur change de plugin externe, le nouveau plugin re-affiche le bandeau.
     */
    public function ajax_dismiss_cohabit_notice() {
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'forbidden', 403 );
        check_ajax_referer( 'htsfree_cohabit_notice', 'nonce' );
        $slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
        if ( $slug === '' ) wp_send_json_error( 'empty_slug' );
        update_option( 'htsfree_cohabit_notice_dismissed_' . $slug, current_time( 'mysql' ), false );
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( 'Cohabit notice dismissed for ' . $slug, 'info', 'redirects' );
        }
        wp_send_json_success();
    }

    private function find_redirect_rule( $uri ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;

        // Normalize URI
        $uri_clean = self::normalize_url( $uri );
        $hash      = md5( $uri_clean );

        // Exact match (indexed, fast)
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; results are cached via wp_cache/transient just below.
        $exact = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE source_hash = %s AND enabled = 1 AND is_regex = 0 LIMIT 1",
            $hash
        ), ARRAY_A );

        if ( $exact ) return $exact;

        // Regex match (slower, only if we have regex rules)
        // Use transient (DB-backed) as fallback — wp_cache alone is per-request on most shared hosting.
        $regex_rules = wp_cache_get( 'htsfree_redirect_regex_rules', 'htsfree_redirects' );
        if ( false === $regex_rules ) {
            $regex_rules = get_transient( 'htsfree_redirect_regex_rules' );
        }
        if ( false === $regex_rules || ! is_array( $regex_rules ) ) {
            $regex_rules = $wpdb->get_results(
                "SELECT * FROM {$table} WHERE is_regex = 1 AND enabled = 1 ORDER BY id ASC",
                ARRAY_A
            );
            wp_cache_set( 'htsfree_redirect_regex_rules', $regex_rules, 'htsfree_redirects', 300 );
            set_transient( 'htsfree_redirect_regex_rules', $regex_rules, 300 );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // v4.1.43 (L6-01) — garde ReDoS : le path front est 100 % contrôlé par un visiteur non
        // authentifié ; combiné à un motif regex pathologique stocké, un path très long peut
        // déclencher un backtracking catastrophique brûlé à chaque hit. On borne l'entrée avant
        // la boucle (un slug légitime dépasse rarement 512 chars). Le match exact (indexé) a
        // déjà été tenté au-dessus.
        if ( strlen( $uri_clean ) > 512 ) {
            return null;
        }

        foreach ( $regex_rules as $rule ) {
            $pattern = '@' . str_replace( '@', '\\@', $rule['source_url'] ) . '@i';
            if ( @preg_match( $pattern, $uri_clean, $matches ) ) {
                // Support backreferences in target ($1, $2, etc.)
                $target = preg_replace( $pattern, $rule['target_url'], $uri_clean );
                // v1.1.20 — securite (report du payant 4.1.291 et 4.1.385) : la cible reste celle
                // que l'administrateur a choisie, ou la regle ne s'applique pas.
                $target = self::keep_relative_target_local( $rule['target_url'], (string) $target );
                if ( null === $target ) {
                    continue;
                }
                $rule['target_url'] = $target;
                return $rule;
            }
        }

        return null;
    }

    /**
     * v1.1.18 : une regle dont la cible est un chemin du site doit rester sur le site
     * apres substitution des $1, $2... : le resultat est ramene a un chemin simple
     * (une seule barre oblique en tete, ni schema ni hote).
     *
     * v1.1.20 (report du payant 4.1.291 et 4.1.385) : la cible est bornee telle que
     * wp_redirect() l'enverra. Cible absolue : l'hote du resultat doit etre celui ecrit dans la
     * regle, sinon la regle ne s'applique pas (une migration de domaine « ^/(.*) » vers
     * « https://nouveau.fr/$1 » fonctionne donc comme avant).
     *
     * @param string $template Cible telle qu'enregistree dans la regle.
     * @param string $target   Cible apres substitution.
     * @return string|null Cible a servir, ou null si la regle ne doit pas s'appliquer.
     */
    private static function keep_relative_target_local( $template, $target ) {
        if ( function_exists( 'wp_sanitize_redirect' ) ) {
            $target = wp_sanitize_redirect( (string) $target );
        }
        $fixed         = preg_replace( '/\$\{?\d+\}?|\\\\\d+/', '', (string) $template );
        $template_host = (string) wp_parse_url( (string) $fixed, PHP_URL_HOST );
        if ( '' !== $template_host || preg_match( '#^[a-z][a-z0-9+.-]*:#i', (string) $fixed ) ) {
            $target_host = (string) wp_parse_url( $target, PHP_URL_HOST );
            if ( '' !== $template_host && 0 !== strcasecmp( $template_host, $target_host ) ) {
                return null;
            }
            return $target; // cible absolue choisie par l'administrateur
        }
        if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $target ) ) {
            $target = (string) wp_parse_url( $target, PHP_URL_PATH );
        }
        return '/' . ltrim( $target, "/\\ \t" );
    }

    /**
     * v4.0.124 — Public : cette URL est-elle déjà interceptée par une règle active
     * (301/302/410 exacte OU regex) ? Utilisé par la cannibalisation pour exclure une page
     * déjà redirigée (elle ne sert plus de contenu → ce n'est plus un cannibale). Délègue à
     * find_redirect_rule (qui normalise l'URI lui-même).
     *
     * @param string $url URL ou URI.
     * @return bool
     */
    public function url_is_intercepted( $url ) {
        if ( ! is_string( $url ) || $url === '' ) return false;
        return (bool) $this->find_redirect_rule( $url );
    }

    /**
     * v4.0.125 — Public : combien de règles ACTIVES (exactes, non-regex) redirigent vers cette
     * URL ? Une page que beaucoup d'autres pointent est un HUB de consolidation (équité accumulée)
     * → signal pilier fort pour la cannibalisation. Map construite une fois par requête.
     *
     * @param string $url URL ou URI cible.
     * @return int
     */
    public function count_incoming_redirects( $url ) {
        if ( ! is_string( $url ) || $url === '' ) return 0;
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;
        static $map = null;
        if ( $map === null ) {
            $map       = array();
            $site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
            $rows      = $wpdb->get_col( "SELECT target_url FROM {$table} WHERE enabled = 1 AND is_regex = 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and there are no user values. No core API exists for this table; result is memoized in a request-scoped static below.
            foreach ( (array) $rows as $t ) {
                // v4.0.125 — ne compter que les cibles LOCALES (une redirection externe partageant
                // un path ne doit pas gonfler le signal hub).
                $thost = (string) wp_parse_url( $t, PHP_URL_HOST );
                if ( $thost !== '' && $site_host !== '' && strcasecmp( $thost, $site_host ) !== 0 ) continue;
                $tp = self::normalize_url( wp_parse_url( $t, PHP_URL_PATH ) ?: $t );
                if ( $tp !== '' ) { $map[ $tp ] = ( isset( $map[ $tp ] ) ? $map[ $tp ] : 0 ) + 1; }
            }
        }
        $path = self::normalize_url( wp_parse_url( $url, PHP_URL_PATH ) ?: $url );
        return isset( $map[ $path ] ) ? (int) $map[ $path ] : 0;
    }

    /* ══════════════════════════════════════════════
     *  404 LOGGING
     * ══════════════════════════════════════════════ */

    /**
     * Log a 404 hit. Groups by URL (increment hit_count if already exists).
     * Includes a safety check: verify the URL doesn't resolve to a real published page
     * (protects against false 404s from Polylang, rewrite rule conflicts, etc.)
     */
    private function log_404( $uri ) {
        // v3.2.12: Skip critical URLs + dev user-agents
        if ( self::is_blacklisted_source( $uri ) ) return;
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';
        // v1.1.18 : « wordpress/ » et « hack the seo » = requetes du site vers lui-meme (verification
        // des 404, lecture du HTML) : elles gonflaient le compteur de visites d'une 404.
        if ( preg_match( '/(curl|postmanruntime|python-requests|go-http-client|axios|wget|headlesschrome|lighthouse|^wordpress\/|hack the seo|hts-indexer)/i', $ua ) ) return; // v1.1.24 : + our own page reader

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_404;

        // Bot filter for 404 logging (3 tiers):
        // 1. AI bots (gptbot, perplexity, claudebot, cohere, googlebot) → ALWAYS log (GEO opportunities)
        // 2. Spam bots (semrush, ahrefs, mj12, dotbot, bytespider, ccbot) → NEVER log
        // 3. Generic bot patterns (bot, crawl, spider) → skip if NOT an AI bot
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';

        // Check AI bots first — these are valuable, always log them
        // v1.1.25 : + les agents qui lisent une page POUR une personne (ChatGPT-User, Claude-User,
        // OAI-SearchBot, Applebot) : leur « bot » dans le nom les faisait jeter par le filtre generique.
        $ai_bot_patterns = array( 'gptbot', 'perplexity', 'claudebot', 'cohere', 'googlebot', 'bingbot', 'google-extended', 'chatgpt-user', 'oai-searchbot', 'claude-user', 'claude-searchbot', 'applebot' );
        $is_ai_bot = false;
        foreach ( $ai_bot_patterns as $aip ) {
            if ( strpos( $ua, $aip ) !== false ) {
                $is_ai_bot = true;
                break;
            }
        }

        if ( ! $is_ai_bot ) {
            // Not an AI bot → check if it's a spam bot or generic crawler
            $spam_patterns = array( 'semrush', 'ahrefs', 'mj12', 'dotbot', 'bytespider', 'ccbot', 'slurp', 'yandex', 'baidu', 'sogou', 'seznambot' );
            foreach ( $spam_patterns as $sp ) {
                if ( strpos( $ua, $sp ) !== false ) return; // Spam → don't log
            }
            // Generic bot patterns → skip (noise from unknown crawlers)
            $generic_patterns = array( 'bot', 'crawl', 'spider' );
            foreach ( $generic_patterns as $gp ) {
                if ( strpos( $ua, $gp ) !== false ) return; // Generic crawler → don't log
            }
        }

        // v3.6.8: should_skip_404 needs full URI (with QS) for plugin filtering
        if ( $this->should_skip_404( $uri ) ) return;

        // v3.6.8: Strip QS AFTER filtering — store clean path only
        $uri = strtok( $uri, '?' );

        if ( $this->url_resolves_to_content( $uri ) ) return;

        $url_clean = self::normalize_url( $uri );
        $url_hash  = md5( $url_clean );
        $referer   = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

        $ua        = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 500 ) : '';
        // v1.1.18 : empreinte salee (wp_hash, cle du site). Un md5 nu d'une adresse IPv4 se
        // retrouve en quelques secondes : ce n'etait pas une donnee anonymisee.
        // v1.1.25 : derriere Cloudflare, REMOTE_ADDR est l'adresse du relais, partagee par des
        // milliers de visiteurs : l'empreinte ne distinguait plus personne et un scanner se
        // confondait avec les clients (voir real_404_sql(), « rafale »). Cloudflare transmet
        // l'adresse reelle dans CF-Connecting-IP. Elle ne sert qu'a cette empreinte, jamais a
        // une decision de securite : la falsifier ne donne rien.
        $ip_brute  = ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) )
            : sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
        $ip_hash   = wp_hash( $ip_brute ); // Privacy: only store hash

        // Is external referrer?
        $is_external = 0;
        if ( $referer ) {
            $ref_host  = wp_parse_url( $referer, PHP_URL_HOST );
            $site_host = wp_parse_url( home_url(), PHP_URL_HOST );
            $is_external = ( $ref_host && $ref_host !== $site_host ) ? 1 : 0;
        }

        // Upsert: increment hit_count if URL already exists
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this 404-log table; row caching is not applicable to this write path.
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE url_hash = %s LIMIT 1",
            $url_hash
        ) );

        // v4.1.43 (round 4) — CAP + KILL-SWITCH anti-reflood (finding H). Quand le journal 404
        // « new/suggested » atteint le plafond (bot flood), on cesse d'INSÉRER de NOUVELLES 404
        // distinctes — les existantes continuent d'incrémenter (upsert ci-dessous). Compteur mis
        // en cache (transient 5 min) pour éviter un COUNT à chaque hit. Débloqué par une purge/cron.
        if ( ! $existing ) {
            $cap = (int) apply_filters( 'htsfree_404_log_cap', (int) get_option( 'hts_404_log_cap', 10000 ) );
            if ( $cap > 0 ) {
                $cnt = get_transient( 'htsfree_404_new_count' );
                if ( $cnt === false ) {
                    $cnt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status IN ('new','suggested')" );
                    set_transient( 'htsfree_404_new_count', $cnt, 300 );
                }
                if ( (int) $cnt >= $cap ) {
                    // v1.0.14 — ÉVICTION plutôt que blocage. Le plafond était atteint par des
                    // sondes de bots (URL hallucinées, vues 1 fois, sans referer) : à partir de
                    // là le module cessait d'enregistrer TOUTE nouvelle 404, y compris les vraies
                    // pages cassées du client, jusqu'au ménage du cron (90 jours). On libère
                    // d'abord la plus ancienne sonde sans valeur (statut 'new', 1 seul hit, aucun
                    // referer) et on insère normalement. Si aucune sonde n'est évictable (journal
                    // rempli de 404 réelles), on conserve l'ancien comportement de garde-fou.
                    $evicted = $wpdb->query(
                        "DELETE FROM {$table}
                         WHERE status = 'new' AND hit_count <= 1 AND ( referer IS NULL OR referer = '' )
                         ORDER BY last_seen ASC LIMIT 1"
                    );
                    // v1.1.24 : hardened. Failing that, the oldest entry seen only ONCE makes room
                    // (never an entry seen twice or more).
                    if ( ! $evicted ) {
                        $evicted = $wpdb->query(
                            "DELETE FROM {$wpdb->prefix}hts_404_log
                             WHERE status = 'new' AND hit_count <= 1
                             ORDER BY last_seen ASC LIMIT 1"
                        );
                    }
                    if ( $evicted ) {
                        $cnt = max( 0, (int) $cnt - 1 );
                        set_transient( 'htsfree_404_new_count', $cnt, 300 );
                    } else {
                        if ( ! get_transient( 'htsfree_404_cap_hit' ) ) {
                            set_transient( 'htsfree_404_cap_hit', 1, HOUR_IN_SECONDS );
                            if ( function_exists( 'htsfree_add_log' ) ) {
                                htsfree_add_log( sprintf( '404 log capped at %d (bot flood): new distinct 404s ignored until cleanup', $cap ), 'warning', 'redirects' );
                            }
                        }
                        return; // journal plein de 404 réelles : ne pas ajouter de nouvelle entrée
                    }
                }
            }
        }

        if ( $existing ) {
            // v1.1.18 : une 404 servie prouve qu'aucune regle active ne couvre l'URL : une ligne
            // « redirected » (regle supprimee ou desactivee depuis) repasse « new », sinon elle
            // restait invisible a jamais. last_seen a l'heure du site, comme first_seen.
            // v1.1.25 : seul le PREMIER visiteur laissait son navigateur dans la ligne. Si Google
            // ou un assistant IA demande ensuite la meme adresse, on le retient : c'est la preuve
            // que l'adresse existe ailleurs que dans la tete d'un scanner (voir real_404_sql()).
            $signe = preg_match( '/googlebot|bingbot|gptbot|chatgpt-user|oai-searchbot|claudebot|claude-user|perplexity|applebot/i', $ua ) ? 1 : 0;
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET hit_count = hit_count + 1, last_seen = %s,
                 referer = CASE WHEN %s != '' THEN %s ELSE referer END,
                 is_external = GREATEST(is_external, %d),
                 user_agent = CASE WHEN %d = 1 AND LOWER(user_agent) NOT REGEXP 'googlebot|bingbot' THEN %s ELSE user_agent END,
                 status = CASE WHEN status = 'redirected' THEN 'new' ELSE status END
                 WHERE id = %d",
                current_time( 'mysql' ), $referer, $referer, $is_external, $signe, $ua, $existing
            ) );
        } else {
            $wpdb->insert( $table, array(
                'url'         => $url_clean,
                'url_hash'    => $url_hash,
                'referer'     => $referer,
                'user_agent'  => $ua,
                'ip_hash'     => $ip_hash,
                'hit_count'   => 1,
                'is_external' => $is_external,
                'first_seen'  => current_time( 'mysql' ),
                'last_seen'   => current_time( 'mysql' ),
                'status'      => 'new',
            ) );

            // v4.1.43 (round 4) — tenir le compteur de cap à jour (nouvelle 404 distincte insérée).
            $cnt_now = get_transient( 'htsfree_404_new_count' );
            if ( $cnt_now !== false ) { set_transient( 'htsfree_404_new_count', (int) $cnt_now + 1, 300 ); }

            // Schedule the local slug-similarity suggestion asynchronously to avoid
            // frontend slowdown. If a bot scans 100 URLs in 10s, synchronous matching
            // causes memory overflow. Rate-limit: max 1 batch per 60s via transient lock.
            $suggest_id = $wpdb->insert_id;
            if ( ! get_transient( 'htsfree_ai_suggest_lock' ) ) {
                set_transient( 'htsfree_ai_suggest_lock', 1, 60 );
                $this->auto_suggest_redirect( $url_clean, $suggest_id );
            }
            // Remaining unsugested 404s will be processed by bulk_rescan_ai or cron.
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Skip logging for irrelevant 404s.
     */
    /** v3.6.8: Public wrapper for should_skip_404 */
    public static function is_skippable_404( $uri ) {
        static $inst = null;
        if ( ! $inst ) $inst = new self();
        return $inst->should_skip_404( $uri );
    }

    private function should_skip_404( $uri ) {
        $basename = basename( strtok( $uri, '?' ) );
        if ( $basename === 'robots.txt' || preg_match( '/^sitemap.*\.xml$/i', $basename ) ) return false;
        // v3.6.8: Query-string pollution
        if ( strpos( $uri, '?' ) !== false ) {
            $qs = wp_parse_url( $uri, PHP_URL_QUERY ) ?: '';
            if ( $qs !== '' ) {
                parse_str( $qs, $qp );
                $skip = array('add-to-cart','remove_item','wc-ajax','orderby','min_price','max_price','rating_filter','add_to_wishlist','elementor-preview','elementor_library','elementor-edit','wpforms_form_id','gform_redirect','cf7_status','_wpcf7','fluentform_id','mc4wp_form_id','gdpr_action','ckattempt','preview','preview_id','customize_changeset_uuid','attachment_id','rest_route','action');
                foreach ( $skip as $k ) { if ( isset( $qp[ $k ] ) ) return true; }
                foreach ( array_keys( $qp ) as $k ) { if ( strpos( $k, 'filter_' ) === 0 || strpos( $k, 'pa_' ) === 0 || strpos( $k, 'wc_' ) === 0 ) return true; }
                if ( isset( $qp['lang'] ) && strlen( $qp['lang'] ) <= 5 ) return true;
            }
        }
        // v1.0.9 (BUG 16) — Les règles suivantes sont de NATURE PATH : les évaluer sur le CHEMIN
        // seul (sans query string). Sinon un vrai 404 dont la query string contient une URL
        // (?next=https://…, ?ref=site.com/x) est avalé par les règles « double slash » / « domaine
        // dans le path » et n'est JAMAIS loggé ; et un média à cache-buster (/video.mp4?ver=3) rate
        // sa règle ancrée $. Le bloc QS-pollution ci-dessus et la règle srcset %20https: (juste plus
        // bas) gardent VOLONTAIREMENT l'URI complète.
        $full_uri  = $uri;
        $path_only = strtok( $uri, '?' );
        if ( preg_match( '#/page/(\d+)/?$#', $path_only, $pm ) && (int) $pm[1] > 50 ) return true;

        // Static assets (images, fonts, scripts, styles, sourcemaps)
        if ( preg_match( '/\.(css|js|png|jpg|jpeg|gif|svg|webp|avif|woff2?|ttf|eot|otf|ico|map)$/i', $path_only ) ) return true;
        // Data/config files (json, rss, atom — but NOT xml/txt which may include sitemap/robots above)
        if ( preg_match( '/\.(json|rss|atom)$/i', $path_only ) ) return true;
        // Non-critical xml/txt files (skip manifest.json-like, but keep sitemap/robots visible)
        if ( preg_match( '/\.(xml|txt)$/i', $path_only ) && strpos( $path_only, '/wp-content/' ) !== false ) return true;
        // WP uploads / media (srcset, thumbnails, encoded image URLs)
        if ( strpos( $path_only, '/wp-content/uploads/' ) !== false ) return true;
        if ( strpos( $path_only, '/wp-content/themes/' ) !== false ) return true;
        if ( strpos( $path_only, '/wp-content/plugins/' ) !== false ) return true;
        // URL-encoded garbage (srcset leaks like image.jpg%201024w,%20https://...)
        // v4.1.43 (round 2) — exiger le SEPARATEUR de schema apres %20http (avant : '%20'+'http'
        // n'importe ou avalait un vrai backlink casse vers /mon%20guide%20http/).
        if ( strpos( $uri, '%20' ) !== false && preg_match( '#%20https?(:|%3a)#i', $uri ) ) return true;
        // v1.0.9 (BUG 16) — À partir d'ici, toutes les règles restantes sont de NATURE PATH :
        // on bascule $uri sur le chemin seul. Le bloc QS-pollution et la règle srcset ci-dessus
        // avaient besoin de la query string ; plus aucune règle en aval n'en a besoin.
        $uri = $path_only;
        // WP internal
        if ( strpos( $uri, '/wp-admin' ) !== false ) return true;
        if ( strpos( $uri, '/wp-json' ) !== false )  return true;
        if ( strpos( $uri, '/wp-cron' ) !== false )  return true;
        if ( strpos( $uri, '/xmlrpc' ) !== false )   return true;
        // v4.1.43 (round 2) — ancre au endpoint feed WP reel (avant : '/feed' en substring
        // avalait /feedback/ et tout slug commencant par 'feed').
        if ( preg_match( '#/feed(/|$|\?)#', $uri ) ) return true;
        // Common bot probes & security scanners
        if ( preg_match( '/\.(php|asp|aspx|jsp|cgi|env|git|bak|sql|zip|rar|tar|gz|log|ini|conf|yml|yaml|toml|sh)$/i', $uri ) ) return true;
        if ( strpos( $uri, '.well-known' ) !== false ) return true;
        if ( strpos( $uri, '/wp-includes' ) !== false ) return true;
        // Security scanner / CMS probe paths.
        // v4.1.43 (contre-audit round 2) — CE tableau ne contient PLUS que des motifs
        // matchables en SUBSTRING SANS collision possible avec un slug de contenu :
        // fichiers/dotfiles, fragments mi-path, tokens multi-mots, schémas non-HTTP,
        // sitemaps nommés. Les tokens « nom de répertoire » (mysql, console, drupal, /old/,
        // /new/, /test/…) qui avalaient des slugs légitimes en substring (ex : /console →
        // /consoles-de-jeux/, /magento → /magento-vs-woo/, /test/ → /blog/test/x/) ont été
        // SORTIS d'ici et sont désormais matchés ANCRÉS AU SEGMENT via les 2 regex plus bas.
        $probe_paths = array(
            '/admin/config', '/magento_version',
            '/.env', '/.git/', '/node_modules/', '/cgi-bin/', '/debug/',
            // v3.6.9: API/GraphQL/Docker/Swagger/Jira/macOS scanners
            '/api/graphql', '/api/gql', '/v2/_catalog', '/v1/_catalog',
            '/swagger.json', '/v2/api-docs', '/v3/api-docs', '/api-docs', '/webjars/',
            '/meta-inf/', '/atlassian-', 'jira-webapp-dist', 'pom.properties',
            '/server-status', '/server-info', '/nginx_status', '/healthz',
            '/.ds_store', '/.svn/', '/.hg/', '/desktop.ini',
            '/wp-config', '/configuration.php', '/sites/default/', '/install.php', '/setup.php', '/upgrade.php',
            '/ads.txt', '/security.txt', '/humans.txt',
            '/ip.php', '/getip', '/myip', '/check-ip',
            '/blog/wp-admin/', '/blog/wp-login.php',
            '/.aws/credentials', '/aws-secret', '/aws.json', '/aws-credentials',
            '/credentials.json', '/credentials.txt', '/secrets.yml', '/secrets.json',
            // v3.32.13 Patch JJ3 — 14 scanners 2026 spécifiques détectés en prod (Eric old.old + Dimitri)
            '/trace.axd', '/ecp/', '/_profiler/', '/phpinfo', '/.pypirc',
            '/login.action', '/___proxy_subdomain_', '/@vite/', '/@vite/env/',
            '/_environment/', '/php-cgi/',
            '/wp-content/cache/autoptimize/js/+url+/',
            '/.dockerignore', '/.env.local', '/.env.production',
            // v3.32.13 Patch JJ3 — schemas non-HTTP traités comme path (bug WP)
            '/tel:', '/mailto:', '/javascript:', '/sms:',
            // v3.32.13 Patch JJ3 — sitemaps Yoast legacy / supprimés
            '/event-sitemap.xml', '/event-categories-sitemap.xml',
            '/author-sitemap.xml',
            // v3.32.13 Patch JJ3 — URLs de test HTS qui polluent prod
            '/hts-test-', '/hts-debug-',
            '/customer/address_file/upload/',
            // v3.32.14 Patch KK3 — sitemaps Yoast/SEO legacy variants supplémentaires
            '/news_sitemap.xml', '/tutos-sitemap.xml', '/tutoriels-categories-sitemap.xml',
            '/etiquette-sitemap.xml', '/diy-tutorial-sitemap.xml',
            '/sitemap_index.xml.new', '/sitemap.html',
        );
        $uri_lower = strtolower( $uri );
        foreach ( $probe_paths as $pp ) {
            if ( strpos( $uri_lower, $pp ) !== false ) return true;
        }
        // v4.1.43 (round 2) — Tokens junk purs (JAMAIS un slug de contenu), matchés comme
        // SEGMENT complet à n'importe quelle profondeur (avant : substring → /console avalait
        // /consoles-de-jeux/, /mysql avalait /mysql-pour-debutants/). '(^|/)…(/|$)' = frontière
        // de segment ; 'nutshell' ne matche donc PAS 'shell'.
        $path_only = strtok( $uri, '?' );
        if ( preg_match( '#(^|/)(phpmyadmin|pma|myadmin|mysql|shell|webshell|cmd|getcmd|solr|actuator|telescope|struts)(/|$)#i', $path_only ) ) return true;
        // v4.1.43 (round 2) — Probes d'install/staging + noms de CMS/outils : UNIQUEMENT en
        // RACINE (les scanners tapent la racine). /tutoriels/drupal/ ou /jeux/console/ sont du
        // contenu profond → loggés. /magento-vs-woo/ n'est pas un segment 'magento' → loggé.
        if ( preg_match( '#^/(wordpress|wp[0-9]?|old|old-site|new-site|staging|preprod|preprod-site|backups?|bak|te?mp|site|ipfs|geoserver|file-manager|vendor|webroot|console|magento|joomla|drupal|typo3|umbraco|graphql|gql|administrator|swagger|swagger-ui|x|\.dj|mcp|sse|ip|blog-verify)(/|$)#i', $path_only ) ) return true;

        // v4.1.44 (round 4, cas Renaissance) — bruit qui noie le journal sur les sites scannés :
        // (a) astérisque littéral dans l'URL (jamais un vrai slug, = scanner/wildcard) ;
        if ( strpos( $uri, '*' ) !== false ) return true;
        // (b) archives d'AUTEUR (jamais une « page à rediriger » — /author/, /author/x/page/N/) ;
        if ( preg_match( '#^/author(/|$)#i', $path_only ) ) return true;
        // (c) archives de DATE « nues » (/YYYY/, /YYYY/MM/, /YYYY/MM/DD/ sans slug après = archive
        //     vide, pas du contenu ; un vrai permalien /2025/01/14/mon-article/ ne matche PAS car il
        //     y a un segment après la date).
        if ( preg_match( '#^/[0-9]{4}(/[0-9]{2}(/[0-9]{2})?)?/?$#', $path_only ) ) return true;

        // v3.32.13 Patch JJ3 — bug Yoast/heading : URL avec suffixe /h/ (8 URLs détectées Dimitri)
        // v4.1.43 (round 2) — ancré RACINE (avant : '#/h/$#' tuait /glossaire/h/, /annuaire/h/).
        if ( preg_match( '#^/h/$#', $uri ) ) return true;

        // v3.32.13 Patch JJ3 — backlinks toxiques : URL contient un domaine .com/.fr/.net dans le path
        // v4.1.43 (round 2) — exiger un CARACTÈRE après le domaine (toxique = /spam.com/casino/),
        // pour ne PAS tuer un slug légitime SE TERMINANT par un TLD (/avis-sur-booking.com/).
        if ( preg_match( '#/[a-z0-9-]+\.(com|fr|net|org|io|co|de|es)/[a-z0-9]#i', $uri ) ) return true;

        // v3.32.13 Patch JJ3 — paths /page/N/assets/ : pagination Yoast/WordPress legacy
        if ( preg_match( '#/page/[0-9]+/assets/?$#', $uri ) ) return true;

        // v3.32.14 Patch KK3 — buy product pages avec hash numérique (.html)
        if ( preg_match( '#/buy/[0-9]+-[0-9]+\.html$#', $uri ) ) return true;
        // v3.32.14 Patch KK3 — sitemaps thématiques génériques *-sitemap.xml
        if ( preg_match( '#/[a-z0-9_-]+-sitemap\.xml$#', $uri ) ) return true;

        // v3.32.15 Patch LL1 — suffixe /false/ parasite (résidu plugin tiers — vu chez Dimitri)
        if ( preg_match( '#/false/?$#', $uri ) ) return true;
        // v3.32.15 Patch LL1 — URLs Events Calendar Pro (action~month/exact_date~...)
        if ( preg_match( '#\baction~[a-z]+/exact_date~#', $uri ) ) return true;
        // v3.32.15 Patch LL3 — _wp_link_placeholder WordPress (lien non résolu, cible cassée)
        if ( strpos( $uri, '_wp_link_placeholder' ) !== false ) return true;
        // v3.32.15 Patch LL3 — double slash dans path (URLs cassées générées par des modules tiers)
        if ( strpos( $uri, '//' ) !== false ) return true;
        // v3.32.15 Patch LL3 — IDs 404-XXXXXXXXXXX collés (signature ai_auto bug)
        if ( preg_match( '#/404-[0-9]{10,}/?$#', $uri ) ) return true;

        // v3.32.16 Patch MM1 — source maps JS/CSS avec préfixe slug (plugins type Leaflet)
        // Note : [;/]* (au lieu de [;/]? prévu au brief) pour matcher leaflet.js.map;/ (2 chars terminaux ; suivi de /)
        if ( preg_match( '#\.(js|css)\.map[;/]*$#', $uri ) ) return true;
        // v3.32.16 Patch MM2 — URLs contenant un JWT ou payload base64 long (>50 chars commençant par eyj)
        if ( preg_match( '#/eyj[a-z0-9_-]{50,}/?$#i', $uri ) ) return true;
        // v3.32.16 Patch MM3 — fichiers média isolés (suffixe ou avec slash final)
        if ( preg_match( '#\.(mp4|mov|flv|avi|webm|mkv|m4v|wmv)/?$#i', $uri ) ) return true;
        // v3.32.16 Patch MM4 — scanners Struts/Java avec suffixe .action
        if ( preg_match( '#\.action/?$#i', $uri ) ) return true;
        // v3.32.16 Patch MM5 — sitemap text variant
        if ( $uri === '/sitemap.txt' || $uri === '/sitemap.txt/' ) return true;
        // v3.32.16 Patch MM6 — URLs avec encodage URL résiduel.
        // v4.1.43 (round 2) — ne matcher QUE des octets réellement junk (contrôle %00-%1f, espace
        // %20, guillemets %22/%27, chevrons %3c/%3e). L'ancien '#/%[a-f0-9]{2}([a-z0-9]*%…)#'
        // avalait TOUT slug 100% non-latin une fois encodé (cyrillique, arabe, CJK) et /été/.
        if ( preg_match( '#%(0[0-9a-f]|1[0-9a-f]|22|27|3c|3e)#i', $uri ) ) return true;
        if ( strpos( $uri, '%e2%80%a6' ) !== false ) return true; // ellipsis résiduelle
        // Note : '%20' (espace) seul N'est PLUS un skip — un backlink cassé à espace encodé est
        // un 404 récupérable ; le srcset reste couvert par la règle %20https: + l'extension .jpg.
        // v3.32.16 Patch MM7 — pagination /page/ sans numéro (Yoast pagination cassée)
        if ( preg_match( '#/page/?$#', $uri ) ) return true;

        // Ignore sourcemap and service-worker requests
        if ( strpos( $uri, 'service-worker' ) !== false ) return true;
        if ( strpos( $uri, 'browserconfig' ) !== false ) return true;
        // Very long URLs (> 500 chars) are almost always garbage/bot probes
        // v1.0.9 (BUG 16) — mesure sur l'URI COMPLÈTE (path + QS) : $uri a été réduit au path.
        if ( strlen( $full_uri ) > 500 ) return true;
        return false;
    }

    /**
     * v1.1.24 : base of Dokan vendor pages (« store » by default), lowercase, no surrounding slashes.
     * Empty string when Dokan is not active.
     *
     * @return string
     */
    public static function base_fiches_vendeurs() {
        if ( ! function_exists( 'dokan_get_option' ) ) {
            return '';
        }
        $b = (string) dokan_get_option( 'custom_store_url', 'dokan_general', 'store' );
        $b = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $b ), 'UTF-8' ) : strtolower( trim( $b ) );
        return trim( $b, '/' );
    }

    /**
     * v1.1.24 : is this address a page that EXISTS, but not as published content? A Dokan vendor page
     * or a private page answers « not found » to logged-out visitors and opens for logged-in members.
     * Never logged as a 404, never redirected. Filter 'htsfree_page_hors_wordpress' for other extensions.
     *
     * @param string $chemin path or full address of the site.
     * @return string|null reason ('fiche_vendeur', 'contenu_prive', …) or null.
     */
    public static function page_hors_wordpress( $chemin ) {
        static $memo = array();
        $chemin = trim( (string) $chemin );
        if ( '' === $chemin ) {
            return null;
        }
        $norm = self::normalize_url( $chemin );
        $cle  = (int) get_current_blog_id() . '|' . $norm;
        if ( array_key_exists( $cle, $memo ) ) {
            return $memo[ $cle ];
        }
        $p        = self::chemin_sans_dossier_du_site( $norm );
        $segments = array_values( array_filter( explode( '/', trim( $p, '/' ) ), 'strlen' ) );
        $raison   = null;
        if ( $segments ) {
            $chemin_page = implode( '/', $segments );
            if ( count( $segments ) > 1 && function_exists( 'pll_languages_list' ) ) {
                $langues = (array) pll_languages_list( array( 'fields' => 'slug' ) );
                if ( in_array( $segments[0], $langues, true ) ) {
                    array_shift( $segments );
                }
            }
            $fiches = self::base_fiches_vendeurs();
            if ( '' !== $fiches ) {
                $nb_base = count( explode( '/', $fiches ) );
                if ( count( $segments ) > $nb_base && implode( '/', array_slice( $segments, 0, $nb_base ) ) === $fiches ) {
                    $u = get_user_by( 'slug', (string) $segments[ $nb_base ] );
                    if ( $u && function_exists( 'dokan_is_user_seller' ) && dokan_is_user_seller( (int) $u->ID ) ) {
                        $raison = 'fiche_vendeur';
                    }
                }
            }
            if ( null === $raison && self::contenu_prive_a_cette_adresse( $chemin_page ) ) {
                $raison = 'contenu_prive';
            }
        }
        $raison = apply_filters( 'htsfree_page_hors_wordpress', $raison, $norm );
        $raison = ( null === $raison || '' === $raison || ! is_scalar( $raison ) ) ? null : sanitize_key( (string) $raison );
        if ( count( $memo ) > 500 ) {
            $memo = array();
        }
        $memo[ $cle ] = $raison;
        return $raison;
    }

    /**
     * v1.1.24 : a 404 log line that is a page which exists (vendor page, private page): the line leaves
     * the log and the message for the administrator is returned. Empty string otherwise (nothing touched).
     *
     * @param array $row log line (id, url).
     * @return string
     */
    private static function refus_ligne_hors_wordpress( $row ) {
        $url    = (string) ( $row['url'] ?? '' );
        $chemin = wp_parse_url( $url, PHP_URL_PATH ) ?: $url;
        $raison = '' === trim( (string) $chemin ) ? null : self::page_hors_wordpress( $chemin );
        if ( null === $raison ) {
            return '';
        }
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . self::TABLE_404, array( 'id' => (int) ( $row['id'] ?? 0 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table, single row.
        delete_transient( 'htsfree_redirect_patterns_cache' );
        delete_transient( 'htsfree_404_new_count' );
        if ( 'fiche_vendeur' === $raison ) {
            return __( 'This address is the page of a vendor of your marketplace. It exists, even if logged-out visitors could not open it: a redirect would close it to the vendor too. Nothing was created. This line was removed from the list of missing pages.', 'hack-the-seo' );
        }
        if ( 'contenu_prive' === $raison ) {
            return __( 'This address is a private page of your site. It exists: only administrators and editors see it. A redirect would send them elsewhere too. Nothing was created. This line was removed from the list of missing pages.', 'hack-the-seo' );
        }
        return __( 'This address is a page that exists outside WordPress. It is not a broken page: a redirect would stop it from opening. Nothing was created. This line was removed from the list of missing pages.', 'hack-the-seo' );
    }

    /**
     * v1.1.24 : normalized path without the site folder (site installed in a subfolder), starting with /.
     *
     * @param string $norm path already passed through normalize_url().
     * @return string
     */
    private static function chemin_sans_dossier_du_site( $norm ) {
        $p    = '/' . ltrim( (string) $norm, '/' );
        $base = '/' . trim( strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ), '/' ) . '/';
        if ( '//' !== $base && 0 === strpos( $p, $base ) ) {
            $p = '/' . substr( $p, strlen( $base ) );
        }
        return $p;
    }

    /**
     * v1.1.24 : does a PRIVATE content have EXACTLY this address? Looked up by name (last segment), then
     * only the content whose real address (get_permalink) is the requested path is kept. If a PUBLISHED
     * content has this address, the page opens for everyone: not a private page.
     *
     * @param string $chemin_page normalized path without site folder nor surrounding slashes.
     * @return bool
     */
    private static function contenu_prive_a_cette_adresse( $chemin_page ) {
        global $wpdb;
        $segs  = explode( '/', (string) $chemin_page );
        $nom   = sanitize_title_for_query( str_replace( '%20', ' ', rawurlencode( (string) end( $segs ) ) ) );
        $types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
        if ( '' === $nom || ! $types ) {
            return false;
        }
        $marques = implode( ',', array_fill( 0, count( $types ), '%s' ) );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- core posts table; IN() list made of %s placeholders, every value bound via $wpdb->prepare(); memoized by the caller.
        $lignes  = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_name = %s AND post_status IN ('publish','private') AND post_type IN ({$marques}) ORDER BY ID LIMIT 20",
            array_merge( array( $nom ), $types )
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $prive = false;
        foreach ( (array) $lignes as $l ) {
            $contenu = get_post( (int) $l->ID );
            if ( ! $contenu ) {
                continue;
            }
            if ( 'private' === $contenu->post_status ) {
                // In-memory copy only (nothing written): the address it has for those who can read it.
                $contenu              = clone $contenu;
                $contenu->post_status = 'publish';
            }
            $adresse = trim( self::chemin_sans_dossier_du_site( self::normalize_url( (string) get_permalink( $contenu ) ) ), '/' );
            if ( $adresse !== (string) $chemin_page ) {
                continue;
            }
            if ( 'publish' === $l->post_status ) {
                return false;
            }
            $prive = true;
        }
        return $prive;
    }

    /**
     * Check if a URI actually resolves to published content.
     * Catches false 404s caused by Polylang, rewrite conflicts, or taxonomy archives.
     * Uses hts_url_to_postid() + manual slug lookup + taxonomy check.
     *
     * @param string $uri The request URI path.
     * @return bool True if URL maps to real content (= false 404).
     */
    private function url_resolves_to_content( $uri ) {
        global $wpdb;

        // v1.1.24 : a page that exists outside published content (marketplace vendor page, private
        // page) is not an error, even when it answers « not found » to a logged-out visitor.
        if ( null !== self::page_hors_wordpress( $uri ) ) return true;

        // Negative cache: if we already checked this URI recently and it was a real 404, skip DB queries.
        // Prevents 100s of queries on bot scans hitting the same set of URLs.
        $cache_key = 'hts_404_real_' . md5( $uri );
        $cached = wp_cache_get( $cache_key, 'htsfree_redirects' );
        if ( $cached === 'miss' ) return false; // Known real 404

        // Method 1: WordPress url_to_postid (handles most permalink structures)
        $full_url = home_url( $uri );
        $post_id  = htsfree_url_to_postid( $full_url );
        if ( $post_id > 0 ) {
            $post = get_post( $post_id );
            if ( $post && $post->post_status === 'publish' ) return true;
        }

        // Method 2: Manual slug lookup — only for single-segment paths to avoid false matches
        // e.g. /domain-authority/ → slug "domain-authority" is safe
        // but /en/seo/ → slug "seo" could match an unrelated FR page
        $path = trim( $uri, '/' );
        $segments = explode( '/', $path );
        $slug = end( $segments );

        // v1.1.18 : seulement les types de contenu qui ont une page publique. Un bloc
        // reutilisable ou un modele Elementor nomme « news » cachait une vraie 404 sur /news/.
        $types_publics = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
        if ( count( $segments ) === 1 && $slug && strlen( $slug ) >= 2 && ! empty( $types_publics ) ) {
            $marques = implode( ',', array_fill( 0, count( $types_publics ), '%s' ) );
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Direct slug-existence lookup on core wp_posts; every value (slug and post types) is bound via $wpdb->prepare(), the IN() list is built from %s placeholders only; the caller negative-caches the result for this request.
            $exists = $wpdb->get_var( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' AND post_type IN ({$marques}) LIMIT 1",
                array_merge( array( $slug ), $types_publics )
            ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            if ( $exists ) return true;
        }

        // Method 3: Check if it's a taxonomy term archive (category, tag) — single segment only
        // v1.1.18 : une archive n'est a « /slug/ » que si ce plugin retire la base de la
        // taxonomie. Sinon « /news/ » est une vraie 404, meme avec une categorie « news ».
        if ( count( $segments ) === 1 && $slug ) {
            $term = '1' === (string) get_option( 'htsfree_strip_category_base', '0' ) ? get_term_by( 'slug', $slug, 'category' ) : false;
            if ( ! $term && '1' === (string) get_option( 'htsfree_strip_tag_base', '0' ) ) $term = get_term_by( 'slug', $slug, 'post_tag' );
            if ( $term && ! is_wp_error( $term ) ) return true;
        }

        // Method 4: Polylang language root (e.g. /fr/, /en/, /es/)
        if ( function_exists( 'pll_languages_list' ) ) {
            $lang_slugs = pll_languages_list( array( 'fields' => 'slug' ) );
            $first_segment = $segments[0] ?? '';
            if ( in_array( $first_segment, $lang_slugs, true ) ) {
                // Language homepage like /fr/
                if ( count( $segments ) === 1 ) return true;
                // For lang-prefixed URLs, try url_to_postid with the full URL
                // (Polylang hooks into this and resolves translated slugs)
                // Already checked in Method 1 above, so only do slug lookup
                // for 2-segment paths like /en/seo/ where slug is unambiguous
                if ( count( $segments ) === 2 ) {
                    $lang_slug = $segments[1];
                    if ( $lang_slug && strlen( $lang_slug ) >= 2 ) {
                        $exists = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct slug-existence lookup on core wp_posts, value bound via $wpdb->prepare(); no non-SQL WP API resolves a raw slug to a published post efficiently, and the caller negative-caches the result for this request.
                            "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' LIMIT 1",
                            $lang_slug
                        ) );
                        if ( $exists ) return true;
                    }
                }
            }
        }

        // No content found — cache as negative for 5 min to avoid repeated DB hits
        wp_cache_set( $cache_key, 'miss', 'htsfree_redirects', 300 );
        return false;
    }

    /* ══════════════════════════════════════════════
     *  SUGGESTION LOCALE PAR SIMILARITÉ DE SLUG
     *  100 % locale : SQL + recouvrement de mots — 0 appel réseau
     * ══════════════════════════════════════════════ */

    /**
     * Suggest a redirect target for a 404 URL using local slug similarity.
     * ALL suggestions require client validation (no auto-apply).
     *
     * Strategy:
     *   1. Extract meaningful words from the 404 slug
     *   2. Find published page with best title/slug overlap (lexical, language-aware)
     *   3. Cap the score with the Jaccard guard when the slug overlap is too thin
     *
     * All results are saved as status='suggested' in the 404 log.
     * The client validates/rejects from the Inbox UI.
     */
    private function auto_suggest_redirect( $url, $log_id ) {
        global $wpdb;
        $t404 = $wpdb->prefix . self::TABLE_404;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin tables (404 log + redirect rules); table names are internal constants and all user values are bound via $wpdb->prepare(). No core API exists for these tables; row caching is not applicable to these writes.

        // v3.6.9: Skip the suggestion on false 404s (defensive cleanup)
        if ( self::is_skippable_404( $url ) ) {
            $wpdb->delete( $t404, array( 'id' => (int) $log_id ) );
            return;
        }

        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! $path ) return;

        // ── Pre-check: skip if a redirect rule already exists for this URL ──
        $normalized = self::normalize_url( $path );
        $hash = md5( $normalized );
        $rules_table   = $wpdb->prefix . self::TABLE_RULES;
        $existing_rule = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$rules_table} WHERE source_hash = %s LIMIT 1",
            $hash
        ) );
        if ( $existing_rule ) {
            $wpdb->update( $t404, array( 'status' => 'redirected' ), array( 'id' => $log_id ) );
            return;
        }

        // ── Pre-check: skip if URL resolves to real content (false 404) ──
        if ( $this->url_resolves_to_content( $path ) ) {
            $wpdb->delete( $t404, array( 'id' => $log_id ) );
            return;
        }

        $slug = basename( rtrim( $path, '/' ) );
        if ( ! $slug || $slug === '/' ) return;

        $words = $this->extract_slug_words( $slug );
        if ( empty( $words ) ) return;

        // ── Detect language from URL prefix (Polylang/hreflang) ──
        $url_lang = $this->detect_url_language( $path );

        // ── Suggestion locale : pré-filtre lexical (gratuit, rapide, language-aware) ──
        $best_match = $this->lexical_match( $words, $url_lang );

        $target_id = null;
        $score     = 0.0;
        $method    = '';

        if ( $best_match && $best_match['score'] > 0.2 ) {
            $target_id = $best_match['post_id'];
            $score     = $best_match['score'];
            $method    = 'lexical';
        }

        // v3.32.15 Patch LL2 — garde sémantique sur la suggestion locale.
        // Empêche les scores 1.0 absurdes (ex : /api/ → "Thérapies à la psilocybine").
        // Si overlap Jaccard entre mots du slug source et mots du slug cible < 0.20,
        // plafonner à 0.50 → passe en validation manuelle.
        if ( $target_id && $score >= 0.95 && $method === 'lexical' ) {
            $target_slug = get_post_field( 'post_name', $target_id );
            if ( $target_slug ) {
                $source_words = array_filter( preg_split( '/[\s\-_]+/', strtolower( $slug ) ) );
                $target_words = array_filter( preg_split( '/[\s\-_]+/', strtolower( $target_slug ) ) );
                $source_set   = array_unique( $source_words );
                $target_set   = array_unique( $target_words );
                if ( ! empty( $source_set ) && ! empty( $target_set ) ) {
                    $intersect = array_intersect( $source_set, $target_set );
                    $union     = array_unique( array_merge( $source_set, $target_set ) );
                    $jaccard   = count( $union ) > 0 ? count( $intersect ) / count( $union ) : 0;
                    if ( $jaccard < 0.20 ) {
                        $score = 0.50;
                        if ( function_exists( 'htsfree_add_log' ) ) {
                            htsfree_add_log(
                                sprintf( 'Garde de score LL2 : "%s" -> "%s" plafonne 1.0 -> 0.50 (jaccard %.2f < 0.20)', $slug, $target_slug, $jaccard ),
                                'info', 'redirects'
                            );
                        }
                    }
                }
            }
        }

        // ── Final guard: never suggest a page in the wrong language ──
        if ( $target_id && $url_lang && ! $this->post_matches_language( $target_id, $url_lang ) ) {
            $target_id = null;
        }

        // v1.1.24 : the homepage is never an automatic target (a mass 301 to it reads as a soft 404).
        if ( $target_id && self::est_page_accueil( $target_id ) ) {
            $target_id = null;
        }

        if ( ! $target_id ) return;

        // Update 404 log with suggestion
        $wpdb->update( $t404, array(
            'suggested_target' => $target_id,
            'suggested_score'  => round( $score, 4 ),
            'status'           => 'suggested',
        ), array( 'id' => $log_id ) );

        // ── Toute suggestion locale exige une validation client ──
        // Le changement de slug crée une 301 automatique (déterministe), mais la
        // suggestion par similarité de slug passe TOUJOURS par l'Inbox.
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
                sprintf( 'Suggestion locale : %s → %s (score %.0f%%, %s)', $slug, get_the_title( $target_id ), $score * 100, $method ),
                'info', 'redirects'
            );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Extract meaningful words from a URL slug.
     */
    private function extract_slug_words( $slug ) {
        // Remove file extensions
        $slug = preg_replace( '/\.[a-z]{2,4}$/', '', $slug );
        // Split on separators
        $parts = preg_split( '/[-_\/]+/', $slug ) ?: [];
        // Filter stopwords and short words
        $stopwords = function_exists( 'htsfree_get_stopwords' ) ? htsfree_get_stopwords() : array();
        $stopwords = array_merge( $stopwords, array( 'html', 'php', 'com', 'www', 'http', 'https', 'page', 'index' ) );

        $words = array();
        foreach ( $parts as $w ) {
            $w = mb_strtolower( trim( $w ) );
            if ( mb_strlen( $w ) >= 3 && ! in_array( $w, $stopwords, true ) ) {
                $words[] = $w;
            }
        }
        return $words;
    }

    /**
     * Lexical matching: find published page whose slug/title best matches the 404 words.
     * If $url_lang is set (Polylang), only matches pages in that language.
     * Returns [ 'post_id' => int, 'score' => float ] or null.
     */
    private function lexical_match( $words, $url_lang = null ) {
        global $wpdb;

        // Build Polylang language filter if applicable
        $lang_join  = '';
        $lang_where = '';
        if ( $url_lang && function_exists( 'pll_languages_list' ) ) {
            $tax = 'language';
            $term = get_term_by( 'slug', $url_lang, $tax );
            if ( $term && ! is_wp_error( $term ) ) {
                $lang_join  = " INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID";
                $lang_where = $wpdb->prepare( " AND tr.term_taxonomy_id = %d", $term->term_taxonomy_id );
            }
        }

        // Build LIKE conditions for each word
        $like_clauses = array();
        $like_values  = array();
        foreach ( $words as $w ) {
            $like_clauses[] = "(p.post_name LIKE %s OR p.post_title LIKE %s)";
            $like_values[]  = '%' . $wpdb->esc_like( $w ) . '%';
            $like_values[]  = '%' . $wpdb->esc_like( $w ) . '%';
        }

        if ( empty( $like_clauses ) ) return null;

        // Count matching words per post (higher = better match)
        $select_parts = array();
        foreach ( $words as $w ) {
            $esc = $wpdb->esc_like( $w );
            $select_parts[] = $wpdb->prepare(
                "(CASE WHEN p.post_name LIKE %s THEN 1 ELSE 0 END) + (CASE WHEN p.post_title LIKE %s THEN 1 ELSE 0 END)",
                '%' . $esc . '%', '%' . $esc . '%'
            );
        }
        $score_expr = implode( ' + ', $select_parts );
        $total_possible = count( $words ) * 2; // max score = all words in both slug and title

        $where = implode( ' OR ', $like_clauses );
        $pt_in = htsfree_sql_post_types_in();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Custom plugin table; identifiers are internal constants and user values bound via $wpdb->prepare(); dynamic IN() list built from a %s placeholder array.
        $query = $wpdb->prepare(
            "SELECT p.ID, ({$score_expr}) as match_score
             FROM {$wpdb->posts} p{$lang_join}
             WHERE p.post_status = 'publish'
               AND p.post_type {$pt_in}
               AND ({$where}){$lang_where}
             ORDER BY match_score DESC
             LIMIT 1",
            $like_values
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        $result = $wpdb->get_row( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- $query is built just above with $wpdb->prepare(): all LIKE values are %s placeholders; the interpolated fragments (score expression, language join, post type IN clause) are internally generated with $wpdb->prepare()/esc_sql and contain no direct user input. One-off lexical lookup for a single 404 suggestion; caching is not applicable.
        if ( ! $result || $result->match_score <= 0 ) return null;

        return array(
            'post_id' => (int) $result->ID,
            'score'   => min( 1.0, (float) $result->match_score / max( 1, $total_possible ) ),
        );
    }

    /* ══════════════════════════════════════════════
     *  SLUG CHANGE GUARDIAN
     * ══════════════════════════════════════════════ */

    /**
     * When a post's slug changes, auto-create a 301 redirect from old to new.
     */
    public function slug_change_guardian( $post_id, $post_after, $post_before ) {
        // Only published posts
        if ( $post_before->post_status !== 'publish' && $post_after->post_status !== 'publish' ) return;
        // v1.0.14 — MISE À LA CORBEILLE : ne rien créer ici. WordPress renomme le slug en
        // « ...__trashed » puis déclenche post_updated ; get_permalink() sur un post en corbeille
        // renvoie un permalien NON joli (/?p=123), et add_redirect_rule écrasait alors la règle
        // que on_post_trash venait de créer (301 vers la catégorie, ou 410 Gone) par un 301
        // permanent vers /?p=123 qui répond 404. on_post_trash gère déjà ce cas.
        if ( 'trash' === $post_after->post_status ) return;
        if ( '__trashed' === substr( (string) $post_after->post_name, -9 ) ) return;
        // Only if slug actually changed
        if ( $post_before->post_name === $post_after->post_name ) return;
        // Skip revisions and auto-drafts
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) return;
        // Guard: never create redirects for critical paths
        $safe_paths = array( '/', '/wp-admin', '/wp-login.php', '/wp-cron.php', '/xmlrpc.php', '/wp-json' );
        if ( in_array( '/' . trim( $post_before->post_name, '/' ), $safe_paths, true ) ) {
            return;
        }

        $new_url = get_permalink( $post_id );
        if ( ! $new_url ) return;

        // Build old URL by replacing ONLY the slug segment in the new permalink path.
        // Using str_replace on the full URL is dangerous when the slug appears in the
        // domain or parent slugs (e.g. /seo/seo-guide/ with slug "seo" → corrupts URL).
        $new_path = wp_parse_url( $new_url, PHP_URL_PATH );
        if ( ! $new_path ) return;
        // v1.0.14 — Cible sans chemin réel (permaliens simples : https://site.tld/?p=123) : le
        // chemin vaut '/', la règle pointerait vers une URL non canonique. On s'abstient.
        if ( '/' === trim( $new_path ) ) return;

        // Replace only the last occurrence of the new slug with the old slug in the path.
        // This handles hierarchical posts (/parent/child/) and flat structures (/slug/).
        $old_slug = $post_before->post_name;
        $new_slug = $post_after->post_name;
        $last_pos = strrpos( $new_path, $new_slug );
        if ( $last_pos !== false ) {
            $old_path = substr_replace( $new_path, $old_slug, $last_pos, strlen( $new_slug ) );
        } else {
            // Fallback: simple slug path
            $old_path = '/' . $old_slug . '/';
        }

        // v1.1.19 : l'ancienne adresse est deja occupee par un AUTRE
        // contenu publie : pas de redirection qui le rendrait inaccessible.
        $hts_occupant = self::contenu_publie_a( $old_path, $post_id );
        if ( $hts_occupant ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( sprintf( 'Slug changed: "%s" → "%s", no 301: %s is used by published content #%d', $post_before->post_name, $post_after->post_name, $old_path, $hts_occupant ), 'info', 'redirects' );
            }
            return;
        }

        // V4 alpha.6 (R-78, tranché Eric) : l'auto-301 au changement de slug est CONSERVÉE
        // (protection anti-404). L'historisation dans l'Audit Trail n'existe pas dans le
        // plugin gratuit ; la création reste tracée via hts_add_log ci-dessous.
        $this->add_redirect_rule(
            $old_path,
            $new_url,
            301,
            'slug_change',
            sprintf( 'Slug change auto-detect: "%s" → "%s"', $post_before->post_name, $post_after->post_name )
        );

        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
 sprintf( 'Slug changed: "%s" → "%s" (301 auto-created)', $post_before->post_name, $post_after->post_name ),
                'success', 'redirects'
            );
        }
    }

    /* ══════════════════════════════════════════════
     *  POST TRASH → REDIRECTION CATÉGORIE, SINON 410 GONE
     * ══════════════════════════════════════════════ */

    /**
     * When a post is trashed, redirect to a topically relevant target
     * (deepest category archive), or send an explicit 410 Gone.
     */
    public function on_post_trash( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'publish' ) return;

        $old_url = get_permalink( $post_id );
        if ( ! $old_url ) return;

        $target_url = null;
        $note       = '';
        $rtype      = 301;

        // Strategy 1: Parent category archive (topically relevant, better than homepage)
        if ( ! $target_url ) {
            /*
             * v1.1.18 (report du payant 4.1.262, RED-03) : get_the_category() ne connait que
             * la taxonomie « category ». Un produit WooCommerce mis a la corbeille (fin de
             * serie) n'avait donc jamais de categorie et partait en 410, desindexe avec ses
             * liens, alors que sa categorie produit est une cible pertinente. On parcourt les
             * taxonomies hierarchiques et publiques du type de contenu.
             */
            $termes       = array();
            $type_du_post = get_post_type( $post_id );
            if ( $type_du_post ) {
                foreach ( get_object_taxonomies( $type_du_post, 'objects' ) as $tax ) {
                    if ( empty( $tax->hierarchical ) || empty( $tax->public ) ) { continue; }
                    $trouves = get_the_terms( $post_id, $tax->name );
                    if ( is_wp_error( $trouves ) || empty( $trouves ) ) { continue; }
                    foreach ( $trouves as $terme ) { $termes[] = $terme; }
                }
            }
            if ( ! empty( $termes ) ) {
                // Pick the deepest (most specific) term
                usort( $termes, function( $a, $b ) {
                    return (int) $b->parent - (int) $a->parent;
                } );
                foreach ( $termes as $terme ) {
                    $lien = get_term_link( $terme );
                    if ( is_wp_error( $lien ) || ! $lien || $lien === home_url( '/' ) ) { continue; }
                    $target_url = $lien;
                    $note = sprintf( 'Post trashed → %s "%s" (SEO-safe fallback)', $terme->taxonomy, $terme->name );
                    break;
                }
            }
        }

        // Strategy 2: 410 Gone (better than homepage 301 — Google 2026 recommends
        // explicit deletion signals over soft-404 patterns to homepage)
        if ( ! $target_url ) {
            $rtype = 410;
            $target_url = ''; // 410 has no target
            $note = 'Post trashed, 410 Gone (no category found: avoids a blind redirect to the homepage)';
        }

        $old_path = wp_parse_url( $old_url, PHP_URL_PATH );
        if ( $old_path ) {
            // v3.32.12 Patch GG — Si 410, passer target vide (autorisé maintenant). Sinon target_url valide.
        $this->add_redirect_rule( $old_path, $target_url ?: '', $rtype, 'cocon', $note );
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log(
                    sprintf( 'Post deleted "%s" → %s', $post->post_title, $rtype === 410 ? '410 Gone' : $target_url ),
                    'info', 'redirects'
                );
            }
        }
    }

    /**
     * v1.0.9 (BUG 1) — Quand un article est restauré depuis la corbeille, désactiver (jamais
     * supprimer) la règle exacte dont la SOURCE est l'URL canonique restaurée. on_post_trash a
     * créé une 301 permanente vers l'archive catégorie (ou un 410) ; après restauration, cette
     * règle masquerait la page vivante à son propre permalien et enverrait une 301 à Google.
     * Le filet runtime de handle_request couvre en plus les règles obsolètes non exactes.
     */
    /**
     * v1.1.19 — Regle posee parce qu'une adresse s'est liberee : mise a la
     * corbeille (origine « cocon », notes « Post trashed ... », voir on_post_trash) ou changement
     * d'adresse (« slug_change »). Les redirections de pages concurrentes ecrivent aussi « cocon »,
     * mais visent expres une page en ligne : leurs notes ne portent pas « trashed ».
     */
    /**
     * v1.1.19 — Identifiant du contenu publie dont l'adresse est
     * EXACTEMENT $path (0 sinon), en ignorant $sauf_id.
     */
    private static function contenu_publie_a( $path, $sauf_id = 0 ) {
        $cible   = self::normalize_url( $path );
        $origine = untrailingslashit( (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url( '/' ) ) );
        $id      = (int) url_to_postid( $origine . $cible );
        if ( ! $id || (int) $sauf_id === $id || 'publish' !== get_post_status( $id ) ) {
            return 0;
        }
        $lien = get_permalink( $id );
        if ( ! $lien || self::normalize_url( (string) wp_parse_url( $lien, PHP_URL_PATH ) ) !== $cible ) {
            return 0;
        }
        return $id;
    }

    private static function regle_d_adresse_liberee( $rule ) {
        $origin = (string) ( $rule['origin'] ?? '' );
        if ( 'slug_change' === $origin ) {
            return true;
        }
        return 'cocon' === $origin && false !== stripos( (string) ( $rule['notes'] ?? '' ), 'trashed' );
    }

    /**
     * Desactive (enabled = 0, jamais de suppression) des regles d'adresse liberee, avec une trace.
     */
    private static function desactiver_regles_liberees( array $ids, $chemin ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;
        $n     = 0;
        foreach ( $ids as $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; values bound by $wpdb->update(); the rules cache is invalidated right below.
            $n += (int) $wpdb->update( $table, array( 'enabled' => 0 ), array( 'id' => (int) $id, 'enabled' => 1 ) );
        }
        if ( ! $n ) {
            return 0;
        }
        wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' );
        delete_transient( 'htsfree_redirect_regex_rules' );
        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'Address %s is used again by published content: %d automatic redirect(s) disabled (#%s)', $chemin, $n, implode( ', #', array_map( 'intval', $ids ) ) ), 'success', 'redirects' );
        }
        return $n;
    }

    /**
     * transition_post_status — un contenu passe (ou reste) publie : les regles « corbeille » et
     * « changement d'adresse » posees sur SON adresse ne doivent plus le cacher (produit recree au
     * meme slug, page restauree qui repasse par le brouillon, nouvelle page a l'ancien nom).
     */
    public function liberer_adresse_publiee( $new_status, $old_status, $post ) {
        if ( 'publish' !== $new_status || ! ( $post instanceof WP_Post ) ) {
            return;
        }
        if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || ! is_post_type_viewable( $post->post_type ) ) {
            return;
        }
        if ( '__trashed' === substr( (string) $post->post_name, -9 ) ) {
            return;
        }
        $lien   = get_permalink( $post );
        $chemin = $lien ? (string) wp_parse_url( $lien, PHP_URL_PATH ) : '';
        if ( '' === trim( $chemin, '/' ) ) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and the value is bound via $wpdb->prepare().
        $regles = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, origin, notes FROM {$table} WHERE enabled = 1 AND is_regex = 0 AND source_hash = %s",
            md5( self::normalize_url( $chemin ) )
        ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $ids = array();
        foreach ( (array) $regles as $r ) {
            if ( self::regle_d_adresse_liberee( $r ) ) {
                $ids[] = (int) $r['id'];
            }
        }
        if ( $ids ) {
            self::desactiver_regles_liberees( $ids, self::normalize_url( $chemin ) );
        }
    }

    public function on_post_untrash( $post_id ) {
        $post = get_post( $post_id );
        if ( ! $post ) return;

        $url = get_permalink( $post_id );
        if ( ! $url ) return;
        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! $path ) return;

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;
        $hash  = md5( self::normalize_url( $path ) );

        // idx_source_hash est UNIQUE → au plus une règle exacte pour cette source.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; the regex-rules cache is invalidated right below.
        $rule = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, target_url, redirect_type FROM {$table} WHERE source_hash = %s AND is_regex = 0 AND enabled = 1 LIMIT 1",
            $hash
        ), ARRAY_A );
        if ( ! $rule ) return;

        $wpdb->update( $table, array( 'enabled' => 0 ), array( 'id' => (int) $rule['id'] ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' );
        delete_transient( 'htsfree_redirect_regex_rules' );

        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
                sprintf( 'Post restored "%s" → stale redirect rule #%d disabled (%s was %d → %s)', $post->post_title, (int) $rule['id'], self::normalize_url( $path ), (int) $rule['redirect_type'], $rule['target_url'] !== '' ? $rule['target_url'] : '410 Gone' ),
                'info', 'redirects'
            );
        }
    }

    /* ══════════════════════════════════════════════
     *  REDIRECT RULE MANAGEMENT
     * ══════════════════════════════════════════════ */

    /**
     * Add a redirect rule (upsert: update if source already exists).
     */
    public function add_redirect_rule( $source, $target, $type = 301, $origin = 'manual', $notes = '' ) {
        // v3.32.6 — Sanitization input. Refuse les sources orphelines + targets invalides + loops.
        // Note : retourne false (pas WP_Error) pour préserver compat 8+ callers existants
        // qui testent if ( $result ) ou if ( ! $result ).
        $source_clean_in = trim( (string) $source );
        $target_clean_in = trim( (string) $target );
        if ( $source_clean_in === '' || $source_clean_in === '/' || $source_clean_in === '//' ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( sprintf( 'add_redirect_rule REFUSED: empty or root source ("%s" → "%s")', $source, $target ), 'warning', 'redirects' );
            }
            return false;
        }
        // v3.32.12 Patch GG — Pour type 410 (Gone), target peut être vide
        $type_int = (int) $type;
        if ( $target_clean_in === '' && $type_int !== 410 ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( sprintf( 'add_redirect_rule REFUSED: empty target for source "%s"', $source ), 'warning', 'redirects' );
            }
            return false;
        }
        if ( strpos( $target_clean_in, 'http' ) === 0 ) {
            $parsed_tgt = wp_parse_url( $target_clean_in );
            $host_tgt   = $parsed_tgt['host'] ?? '';
            if ( $host_tgt === '' || strpos( $host_tgt, '.' ) === false ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( sprintf( 'add_redirect_rule REFUSED: target without a valid hostname ("%s")', $target ), 'warning', 'redirects' );
                }
                return false;
            }
        }
        if ( $source_clean_in === $target_clean_in ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( sprintf( 'add_redirect_rule REFUSED: source=target loop ("%s")', $source ), 'warning', 'redirects' );
            }
            return false;
        }

        // v3.2.12: Block redirects from critical URLs
        if ( self::is_blacklisted_source( $source ) ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                /* translators: %s: source URL. */
                htsfree_add_log( sprintf( __( 'Redirect blocked, critical URL: %s', 'hack-the-seo' ), $source ), 'warning', 'redirects' );
            }
            return false;
        }

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; the regex-rules cache is invalidated after each write below.

        $source_clean = self::normalize_url( $source );

        // ── Truncate URLs to fit the VARCHAR(2048) columns (source_url / target_url) ──
        // v1.0.9 (BUG 31) — l'ancien plafond 255 tuait silencieusement toute règle dont le
        // chemin dépassait 255 caractères : source coupée → source_hash calculé sur la version
        // tronquée alors que find_redirect_rule hashe l'URI COMPLÈTE → jamais déclenchée ; cible
        // coupée en plein segment → 301 vers une URL cassée. Le schéma est VARCHAR(2048).
        if ( mb_strlen( $source_clean ) > 2048 ) {
            $source_clean = mb_substr( $source_clean, 0, 2048 );
        }
        if ( mb_strlen( $target ) > 2048 ) {
            $target = mb_substr( $target, 0, 2048 );
        }

        // ── Never allow redirects on critical paths ──
        $blocked = array( '/', '/wp-admin/', '/wp-login.php/', '/wp-cron.php/', '/xmlrpc.php/', '/feed/' );
        if ( in_array( $source_clean, $blocked, true ) ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( 'Blocked redirect on critical path: ' . $source_clean, 'warning', 'redirects' );
            }
            return 0;
        }

        // ── Prevent self-redirect (source = target path) ──
        $target_path = self::normalize_url( wp_parse_url( $target, PHP_URL_PATH ) ?: $target );
        // v1.1.18 : une cible hors du domaine n'est jamais une auto-redirection.
        $cible_hors_site = self::cible_externe( $target );
        if ( $source_clean === $target_path && ! $cible_hors_site ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log( 'Blocked self-redirect: ' . $source_clean, 'warning', 'redirects' );
            }
            return 0;
        }

        // ── v1.1.19 — une regle posee par le client (manuelle) ou reprise
        // de son ancienne extension (import) n'est jamais ecrasee par une ecriture automatique. Avant :
        // l'« upsert » plus bas remplacait sa cible sans rien dire (mesure : regle manuelle /x/ vers
        // /cart/, puis ecriture automatique sur /x/ : la regle servait /shop/). Controle AVANT toute
        // autre ecriture : une regle refusee ne doit rien modifier ailleurs.
        // v1.1.19 — seulement les ecritures AUTOMATIQUES (sans clic) :
        // changement d'adresse, corbeille, fusion automatique, redirection automatique d'une 404.
        $hts_ecriture_auto = in_array( (string) $origin, array( 'slug_change', 'cannib_merge', 'ai_auto' ), true )
            || ( 'cocon' === (string) $origin && false !== stripos( (string) $notes, 'trashed' ) );
        if ( $hts_ecriture_auto ) {
            $hts_proprio = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, origin FROM {$table} WHERE source_hash = %s LIMIT 1",
                md5( $source_clean )
            ), ARRAY_A );
            if ( $hts_proprio && in_array( (string) $hts_proprio['origin'], array( 'manual', 'import' ), true ) ) {
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( sprintf( 'Automatic redirect (%s) not written on %s: the site owner rule #%d (%s) is kept', $origin, $source_clean, (int) $hts_proprio['id'], $hts_proprio['origin'] ), 'info', 'redirects' );
                }
                return false;
            }
        }

        // ── v4.1.43 (round 2) ANTI-BOUCLE RECIPROQUE (L3-F1, CRITIQUE) ──
        // Cas : contenu renomme /a/->/b/ (regle #1) puis ramene /b/->/a/. Sans garde on obtient
        // /a/->/b/ ET /b/->/a/ = boucle infinie (ERR_TOO_MANY_REDIRECTS) qui tue les DEUX pages ;
        // la garde self-redirect (source===target) ne l'attrape pas et le raccourci de chaine
        // se contentait d'un break silencieux. Ici : si une regle INVERSE active existe (sa
        // source = notre cible, sa cible = notre source), on la DESACTIVE (enabled=0, reversible,
        // jamais delete) — le contenu est revenu a sa place, l'ancienne 301 est obsolete.
        // Comportement Yoast Premium au rename-back. Scope au reciproque DIRECT (1 hop), non-410.
        // v1.1.18 : hors domaine, la regle « inverse » trouvee par le chemin serait une regle
        // interne sans rapport (meme chemin, autre site) : pas de controle.
        if ( $type_int !== 410 && $target_path !== '' && $target_path !== $source_clean && ! $cible_hors_site ) {
            $rev = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, target_url, redirect_type FROM {$table} WHERE source_hash = %s AND enabled = 1 AND is_regex = 0 LIMIT 1",
                md5( $target_path )
            ), ARRAY_A );
            if ( $rev && (int) $rev['redirect_type'] !== 410 ) {
                $rev_tp = self::normalize_url( wp_parse_url( $rev['target_url'], PHP_URL_PATH ) ?: $rev['target_url'] );
                if ( $rev_tp === $source_clean ) {
                    $wpdb->update( $table, array( 'enabled' => 0 ), array( 'id' => (int) $rev['id'] ) );
                    wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' );
                    delete_transient( 'htsfree_redirect_regex_rules' );
                    if ( function_exists( 'htsfree_add_log' ) ) {
                        htsfree_add_log( sprintf( 'Reciprocal loop avoided: reverse rule #%d disabled (%s -> %s obsolete, content moved back to %s)', (int) $rev['id'], $target_path, $source_clean, $target_path ), 'warning', 'redirects' );
                    }
                }
            }
        }

        // ── Prevent chain creation: auto-shortcut if target already redirects elsewhere ──
        // Follow the chain up to 5 hops to find the final destination.
        // This prevents A→B→C chains that waste crawl budget.
        $final_target = $target;
        $final_target_path = $target_path;
        $hops = 0;
        // v1.1.18 : on ne suit pas une cible sur un autre domaine. Son chemin retombait sur une
        // regle LOCALE homonyme, et « /support/ » vers « https://aide.exemple.org/contact/ »
        // etait enregistree vers la page locale « /nous-contacter/ ».
        while ( $hops < 5 && ! self::cible_externe( $final_target ) ) {
            $chain_hash = md5( $final_target_path );
            $chain_rule = $wpdb->get_row( $wpdb->prepare(
                "SELECT target_url, redirect_type FROM {$table} WHERE source_hash = %s AND enabled = 1 LIMIT 1",
                $chain_hash
            ), ARRAY_A );
            if ( ! $chain_rule ) break;
            // Don't follow 410 chains
            if ( (int) $chain_rule['redirect_type'] === 410 ) break;
            $final_target = $chain_rule['target_url'];
            $final_target_path = self::normalize_url( wp_parse_url( $final_target, PHP_URL_PATH ) ?: $final_target );
            // Safety: don't loop back to source
            if ( $final_target_path === $source_clean ) break;
            $hops++;
        }
        if ( $hops > 0 ) {
            $target = $final_target;
            $target_path = $final_target_path;
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log(
                    sprintf( 'Chain shortened (%d hops): %s → %s', $hops, $source_clean, $target_path ),
                    'info', 'redirects'
                );
            }
        }

        $source_hash  = md5( $source_clean );

        // Check if rule already exists for this source
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE source_hash = %s LIMIT 1",
            $source_hash
        ) );

        // Sanitize target: keep paths as-is, sanitize full URLs
        // v1.0.14 — sanitize_text_field() supprimait les séquences %XX d'un chemin cible
        // (/nouvelle-p%C3%A2tisserie/ → /nouvelle-ptisserie/) : 301 vers une URL inexistante.
        $safe_target = ( strpos( $target, '/' ) === 0 )
            ? self::sanitize_url_field( $target )
            : esc_url_raw( $target );

        // v4.0.125 — RACCOURCI ARRIÈRE : quand cette source DEVIENT une redirection, les règles
        // existantes qui visaient déjà cette source deviendraient des chaînes X→Source→Cible. On
        // les re-pointe vers la cible finale. GARDES (revue adverse) :
        //   (a) jamais pour 410/cible vide — sinon on réécrirait un 301 valide vers une cible vide ;
        //   (b) cible existante LOCALE uniquement — on ne touche JAMAIS une redirection externe qui
        //       partagerait le même path (corruption silencieuse) ;
        //   (c) pré-filtre SQL LIKE + LIMIT pour borner le travail (pas de full-scan PHP) ;
        //   (d) anti-boucle ; (e) chaque réécriture journalisée avec l'ANCIENNE cible (audit/restaurable).
        if ( $type_int !== 410 && $safe_target !== '' ) {
            $hts_site_host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
            $hts_target_path = ( strpos( $safe_target, '/' ) === 0 )
                ? self::normalize_url( $safe_target )
                : self::normalize_url( wp_parse_url( $safe_target, PHP_URL_PATH ) ?: $safe_target );
            $hts_like     = '%' . $wpdb->esc_like( trim( $source_clean, '/' ) ) . '%';
            $hts_incoming = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, source_url, target_url FROM {$table} WHERE enabled = 1 AND is_regex = 0 AND id != %d AND target_url LIKE %s LIMIT 500",
                (int) ( $existing ? $existing : 0 ), $hts_like
            ), ARRAY_A );
            $hts_flattened = 0;
            foreach ( (array) $hts_incoming as $hts_r ) {
                // (b) cible externe → collision de path fortuite, ne pas toucher.
                $hts_rhost = (string) wp_parse_url( $hts_r['target_url'], PHP_URL_HOST );
                if ( $hts_rhost !== '' && $hts_site_host !== '' && strcasecmp( $hts_rhost, $hts_site_host ) !== 0 ) continue;
                $hts_rt = self::normalize_url( wp_parse_url( $hts_r['target_url'], PHP_URL_PATH ) ?: $hts_r['target_url'] );
                if ( $hts_rt !== $source_clean ) continue;                                       // ne visait pas cette source
                if ( self::normalize_url( $hts_r['source_url'] ) === $hts_target_path ) continue;  // anti-boucle
                $wpdb->update( $table, array( 'target_url' => $safe_target ), array( 'id' => (int) $hts_r['id'] ) );
                $hts_flattened++;
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log( sprintf( 'Chain flattened: rule #%d re-pointed %s → %s (old target: %s)', (int) $hts_r['id'], self::normalize_url( $hts_r['source_url'] ), $safe_target, $hts_r['target_url'] ), 'info', 'redirects' );
                }
            }
            unset( $hts_flattened );
        }

        if ( $existing ) {
            $wpdb->update( $table, array(
                'target_url'    => $safe_target,
                'redirect_type' => (int) $type,
                'notes'         => sanitize_text_field( $notes ),
                'enabled'       => 1,
            ), array( 'id' => $existing ) );
            // V4 alpha.67 (LOOP NUIT, 301 x cocons) — signaler la (re)activation pour eviction cocon temps reel.
            do_action( 'htsfree_redirect_created', $source_clean, $safe_target, (int) $type );
            return (int) $existing;
        }

        $wpdb->insert( $table, array(
            'source_url'    => $source_clean,
            'source_hash'   => $source_hash,
            'target_url'    => $safe_target,
            'redirect_type' => (int) $type,
            'is_regex'      => 0,
            'origin'        => $origin,
            'notes'         => sanitize_text_field( $notes ),
            'enabled'       => 1,
        ) );

        // Invalidate regex cache
        wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' ); delete_transient( 'htsfree_redirect_regex_rules' ); delete_transient( 'htsfree_redirect_patterns_cache' );

        // V4 alpha.67 (LOOP NUIT, 301 x cocons) — signaler la creation pour eviction cocon temps reel.
        do_action( 'htsfree_redirect_created', $source_clean, $safe_target, (int) $type );

        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (int) $wpdb->insert_id;
    }

    /**
     * v1.0.14 — Nettoyage d'un champ URL/chemin saisi par l'administrateur.
     *
     * NE PAS utiliser sanitize_text_field() sur une URL : WordPress y SUPPRIME toutes les
     * séquences %XX (_sanitize_text_fields), donc /cat%C3%A9gorie/ devenait /catgorie/ et
     * /%d1%82%d0%b5%d1%81%d1%82/ devenait '//'. Les URLs percent-encodées (Search Console,
     * logs serveur, exports d'anciens CMS) donnaient alors une règle qui ne matchait rien,
     * ou pire une cible cassée (301 vers un 404). On retire ici balises, caractères de
     * contrôle et CR/LF, et on borne la longueur à celle de la colonne (VARCHAR 2048).
     *
     * @param string $value Valeur brute (déjà passée par wp_unslash() par l'appelant).
     * @return string
     */
    private static function sanitize_url_field( $value ) {
        $value = wp_strip_all_tags( (string) $value );
        $value = preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
        $value = trim( (string) $value );
        if ( mb_strlen( $value ) > 2048 ) {
            $value = mb_substr( $value, 0, 2048 );
        }
        return $value;
    }

    /**
     * Normalize a URL/path for consistent matching.
     */
    /**
     * v1.1.18 (report du payant 4.1.136, RED-01) : la cible pointe-t-elle vers un
     * AUTRE hote que le site ?
     *
     * Les gardes anti-boucle comparaient le CHEMIN seul. Or le premier usage d'un
     * module de redirection est le changement de nom de domaine : « /contact/ »
     * vers « https://nouveau.fr/contact/ » a le meme chemin des deux cotes. La regle
     * etait refusee a la saisie et ignoree a l'execution. Une cible sur un autre
     * hote ne peut pas boucler sur le site courant.
     *
     * @param  string $target Cible.
     * @return bool
     */
    public static function cible_externe( $target ) {
        $hote_cible = wp_parse_url( (string) $target, PHP_URL_HOST );
        if ( empty( $hote_cible ) ) {
            return false;
        }
        $hote_site = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
        if ( empty( $hote_site ) ) {
            return false;
        }
        return strtolower( $hote_cible ) !== strtolower( $hote_site );
    }

    /**
     * v1.1.24 : would « source → target » close a loop with the ACTIVE rules (A→B while B→A exists,
     * or A→B→C→A)? Follows the chain over 5 hops at most (exact, internal rules, 410 excluded),
     * ignoring rule $id_exclu (the one being edited or re-enabled).
     *
     * @param string $source
     * @param string $target
     * @param int    $id_exclu
     * @return bool
     */
    private static function boucle_avec_regles_actives( $source, $target, $id_exclu = 0 ) {
        global $wpdb;
        if ( '' === trim( (string) $target ) || self::cible_externe( $target ) ) {
            return false;
        }
        $vus  = array( self::normalize_url( $source ) => true );
        $cour = self::normalize_url( wp_parse_url( $target, PHP_URL_PATH ) ?: $target );
        for ( $saut = 0; $saut < 5; $saut++ ) {
            if ( isset( $vus[ $cour ] ) ) {
                return true;
            }
            $vus[ $cour ] = true;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table, live state needed.
            $suite = $wpdb->get_row( $wpdb->prepare(
                "SELECT target_url, redirect_type FROM {$wpdb->prefix}hts_redirects WHERE source_hash = %s AND enabled = 1 AND is_regex = 0 AND id != %d LIMIT 1",
                md5( $cour ), (int) $id_exclu
            ), ARRAY_A );
            if ( ! $suite || 410 === (int) $suite['redirect_type'] || '' === (string) $suite['target_url'] || self::cible_externe( $suite['target_url'] ) ) {
                return false;
            }
            $cour = self::normalize_url( wp_parse_url( $suite['target_url'], PHP_URL_PATH ) ?: $suite['target_url'] );
        }
        return isset( $vus[ $cour ] );
    }

    /**
     * v1.1.24 : true when the content is the static front page (never an automatic redirect target).
     *
     * @param int $post_id
     * @return bool
     */
    private static function est_page_accueil( $post_id ) {
        $post_id = (int) $post_id;
        return $post_id > 0 && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post_id;
    }

    public static function normalize_url( $url ) {
        $path = wp_parse_url( $url, PHP_URL_PATH );
        if ( ! $path ) $path = $url;
        // v1.0.9 (BUG 18) — Décoder le pourcentage-encodage AVANT de hasher : une règle saisie
        // en clair UTF-8 (/тест/, /été/) était stockée en clair mais le navigateur envoie
        // REQUEST_URI percent-encodé (/%d1%82%d0%b5%d1%81%d1%82/) → md5 différents → jamais
        // matchée. On ramène les deux formes à la même clé canonique décodée.
        $decoded = rawurldecode( (string) $path );
        if ( is_string( $decoded ) && '' !== $decoded ) {
            $path = $decoded;
        }
        $path = trim( $path );
        // v1.0.9 (BUG 18) — Pliage de casse MULTIBYTE : strtolower ne plie que l'ASCII, donc
        // /ДОМ/ ne matchait pas /дом/. mb_strtolower plie cyrillique/grec/accents.
        $path = function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
        // Ensure trailing slash for consistency
        if ( substr( $path, -1 ) !== '/' && ! preg_match( '/\.[a-z]{2,4}$/', $path ) ) {
            $path .= '/';
        }
        return $path;
    }

    /* ══════════════════════════════════════════════
     *  PATTERN DETECTION
     * ══════════════════════════════════════════════ */

    /**
     * v4.0.145 — Bases de réécriture ENREGISTRÉES (taxonomies + CPT + archives). Sert à ne
     * JAMAIS proposer NI créer une redirection large `/{base}/(.+)` qui écraserait une archive
     * légitime (la classe de bug `/region/*` vue en prod). Slugs en minuscule (1er segment inclus).
     */
    private static function registered_rewrite_bases() {
        $bases = array();
        if ( function_exists( 'get_taxonomies' ) ) {
            foreach ( get_taxonomies( array(), 'objects' ) as $tax ) {
                if ( ! empty( $tax->rewrite['slug'] ) ) { $bases[] = trim( $tax->rewrite['slug'], '/' ); }
                if ( ! empty( $tax->name ) ) { $bases[] = $tax->name; }
            }
        }
        if ( function_exists( 'get_post_types' ) ) {
            foreach ( get_post_types( array(), 'objects' ) as $pt ) {
                if ( ! empty( $pt->rewrite['slug'] ) ) { $bases[] = trim( $pt->rewrite['slug'], '/' ); }
                if ( is_string( $pt->has_archive ) && '' !== $pt->has_archive ) { $bases[] = trim( $pt->has_archive, '/' ); }
                if ( ! empty( $pt->name ) ) { $bases[] = $pt->name; }
            }
        }
        $out = array();
        foreach ( $bases as $b ) {
            $b = strtolower( (string) $b );
            if ( '' === $b ) { continue; }
            $out[] = $b;
            $first = explode( '/', $b )[0];
            if ( $first !== $b && '' !== $first ) { $out[] = $first; }
        }
        return array_values( array_unique( array_filter( $out ) ) );
    }

    /**
     * Detect patterns in 404 logs (e.g., year migration, path prefix changes).
     * Returns suggested regex redirects.
     */
    public static function detect_patterns() {
        global $wpdb;
        $t404  = $wpdb->prefix . self::TABLE_404;
        $trule = $wpdb->prefix . self::TABLE_RULES;

        $patterns = array();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin tables (404 log + redirect rules); table names are internal constants and there is no direct user input in these read-only pattern-detection queries. No core API exists for these tables; the caller caches the result (transient) for 5 min.
        // v3.32.13 Patch JJ2 — élargi à status 'suggested' + LIMIT 200 pour clients gros volumes
        // Bug : 'suggested' = 404 avec proposition locale en cours. Ces 404 étaient exclues du
        // pattern detector → patterns récurrents non détectés (cas Dimitri 2022 : 7 URLs 86 hits, non détecté)
        $year_404s = $wpdb->get_results(
            "SELECT f.url, f.hit_count FROM {$t404} f
             LEFT JOIN {$trule} r ON r.source_hash = MD5(LOWER(TRIM(f.url)))
             WHERE f.status IN ('new','suggested') AND r.id IS NULL
               AND f.url REGEXP '/20[0-9]{2}/'
               AND f.url NOT LIKE '%/wp-content/%'
               AND f.url NOT LIKE '%\\%20%'
               AND CHAR_LENGTH(f.url) < 200
             ORDER BY f.hit_count DESC LIMIT 200",
            ARRAY_A
        );

        // v3.32.13 Patch JJ2 — filtrer les URLs déjà matchées par une regex existante
        // Bug : LEFT JOIN sur source_hash ne match pas les regex (source_hash=MD5(pattern))
        $active_regex_patterns = $wpdb->get_col(
            "SELECT source_url FROM {$trule} WHERE is_regex = 1 AND enabled = 1"
        );
        if ( ! empty( $active_regex_patterns ) ) {
            $year_404s = array_filter( $year_404s, function( $row ) use ( $active_regex_patterns ) {
                foreach ( $active_regex_patterns as $pattern ) {
                    $delimited = '@' . str_replace( '@', '\\@', $pattern ) . '@i';
                    if ( @preg_match( $delimited, $row['url'] ) ) {
                        return false;
                    }
                }
                return true;
            } );
        }

        $year_groups = array(); // year → [ urls ]
        $year_counts = array();
        foreach ( $year_404s as $row ) {
            if ( self::is_skippable_404( $row['url'] ) ) continue; // v3.6.8
            if ( preg_match( '/(20\d{2})/', $row['url'], $m ) ) {
                $year = $m[1];
                if ( ! isset( $year_counts[ $year ] ) ) { $year_counts[ $year ] = 0; $year_groups[ $year ] = array(); }
                $year_counts[ $year ] += (int) $row['hit_count'];
                // Only include clean, short URLs as samples (skip wp-content/uploads, encoded garbage)
                if ( count( $year_groups[ $year ] ) < 5
                    && strlen( $row['url'] ) < 120
                    && strpos( $row['url'], '/wp-content/' ) === false
                    && strpos( $row['url'], '%20' ) === false
                ) {
                    $year_groups[ $year ][] = $row['url'];
                }
            }
        }

        foreach ( $year_counts as $year => $count ) {
            // v3.32.13 Patch JJ2 — seuil abaissé 10 → 5 pour mieux servir petits volumes
            if ( $count >= 5 ) {
                // v3.32.12 Patch CC — Détecter archives date /YYYY/MM/DD/ → target=home (pas $1)
                $samples_for_year = $year_groups[ $year ] ?? array();
                $is_date_archive = false;
                foreach ( $samples_for_year as $sample_url ) {
                    if ( preg_match( '#^/\d{4}/\d{1,2}(/\d{1,2})?/?$#', $sample_url ) ) {
                        $is_date_archive = true;
                        break;
                    }
                }
                if ( $is_date_archive ) {
                    $patterns[] = array(
                        'type'        => 'year_archive_to_home',
                        'pattern'     => "^/{$year}/[0-9]{1,2}(/[0-9]{1,2})?/?$",
                        'target'      => '/',
                        'count'       => $count,
                        'label'       => sprintf(
                            /* translators: 1: year, 2: number of 404 hits. */
                            __( 'Year %1$s archives detected (%2$d hits) → home', 'hack-the-seo' ),
                            $year, $count
                        ),
                        'samples'     => $samples_for_year,
                        'target_safe' => true,
                    );
                } else {
                    $patterns[] = array(
                        'type'    => 'year_migration',
                        // v1.0.14 — motif ANCRÉ (^) : sans l'ancre, `/2019/(.+)` attrapait aussi
                        // /blog/2019/... ou /categorie/2019/..., soit une 301 de masse sur des pages
                        // vivantes. Le cas visé (/2019/03/slug/) matche exactement comme avant.
                        'pattern' => "^/{$year}/(.+)",
                        'target'  => '/$1',
                        'count'   => $count,
                        'label'   => sprintf(
                            /* translators: 1: year, 2: number of 404 hits. */
                            __( 'Year %1$s migration detected (%2$d hits)', 'hack-the-seo' ),
                            $year, $count
                        ),
                        'samples' => $samples_for_year,
                    );
                }
            }
        }

        // Prefix pattern: /old-prefix/slug → /new-prefix/slug
        // v3.32.13 Patch JJ2 — élargi à status 'suggested' + filtre regex existants
        $prefix_404s = $wpdb->get_results(
            "SELECT f.url, f.hit_count FROM {$t404} f
             LEFT JOIN {$trule} r ON r.source_hash = MD5(LOWER(TRIM(f.url)))
             WHERE f.status IN ('new','suggested') AND r.id IS NULL
               AND f.hit_count >= 3
             ORDER BY f.hit_count DESC LIMIT 200",
            ARRAY_A
        );

        // v3.32.13 Patch JJ2 — filtrer les URLs déjà matchées par une regex existante
        if ( ! isset( $active_regex_patterns ) ) {
            $active_regex_patterns = $wpdb->get_col(
                "SELECT source_url FROM {$trule} WHERE is_regex = 1 AND enabled = 1"
            );
        }
        if ( ! empty( $active_regex_patterns ) ) {
            $prefix_404s = array_filter( $prefix_404s, function( $row ) use ( $active_regex_patterns ) {
                foreach ( $active_regex_patterns as $pattern ) {
                    $delimited = '@' . str_replace( '@', '\\@', $pattern ) . '@i';
                    if ( @preg_match( $delimited, $row['url'] ) ) {
                        return false;
                    }
                }
                return true;
            } );
        }

        // v3.32.13 Patch JJ4 — récupérer les codes langue actifs Polylang/WPML/GTranslate
        // pour exclure leurs préfixes du pattern detector (sinon désastre SEO multi-langue)
        $lang_prefixes_to_skip = array();
        if ( function_exists( 'pll_languages_list' ) ) {
            $pll_slugs = pll_languages_list( array( 'fields' => 'slug' ) );
            if ( is_array( $pll_slugs ) ) {
                foreach ( $pll_slugs as $slug ) {
                    $lang_prefixes_to_skip[] = strtolower( trim( $slug ) );
                }
            }
        }
        if ( defined( 'ICL_SITEPRESS_VERSION' ) && function_exists( 'icl_get_languages' ) ) {
            $wpml_langs = icl_get_languages( 'skip_missing=0&orderby=code' );
            if ( is_array( $wpml_langs ) ) {
                foreach ( $wpml_langs as $code => $lang ) {
                    $lang_prefixes_to_skip[] = strtolower( trim( $code ) );
                }
            }
        }
        // v3.32.13 Patch JJ4 — Fallback codes ISO 639-1 + WP legacy (sécurité supplémentaire)
        $fallback_lang_codes = array(
            'fr', 'en', 'es', 'de', 'it', 'pt', 'nl', 'ja', 'zh',
            'ru', 'ar', 'pl', 'tr', 'sv', 'da', 'no', 'fi',
        );
        $wp_legacy_prefixes_to_skip = array(
            'author', 'tag', 'category', 'cat', 'page', 'attachment',
            'feed', 'comments', 'trackback', 'wp-content', 'wp-includes',
        );
        // v4.0.145 — ne JAMAIS proposer /{base}/(.+) pour une taxonomie/CPT enregistrée (classe /region/*).
        $prefixes_to_skip = array_unique( array_merge( $lang_prefixes_to_skip, $fallback_lang_codes, $wp_legacy_prefixes_to_skip, self::registered_rewrite_bases() ) );
        /*
         * v1.1.18 : jamais le dossier d'installation (site en sous-repertoire : TOUTES les
         * 404 commencent par lui), ni le prefixe fixe des permaliens (« /blog/%postname%/ »),
         * ni l'annee quand la structure des permaliens commence par elle : « Appliquer »
         * aurait envoye tout le site hors de WordPress.
         */
        global $wp_rewrite;
        $home_seg  = strtolower( (string) strtok( trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ), '/' ) );
        $front_seg = $wp_rewrite ? strtolower( (string) strtok( trim( (string) $wp_rewrite->front, '/' ), '/' ) ) : '';
        foreach ( array( $home_seg, $front_seg ) as $seg ) {
            if ( '' !== $seg && false === strpos( $seg, '%' ) ) {
                $prefixes_to_skip[] = $seg;
            }
        }
        $annee_vivante = $wp_rewrite && 0 === strpos( ltrim( (string) $wp_rewrite->permalink_structure, '/' ), '%year%' );

        $prefix_counts = array();
        $prefix_groups = array();
        foreach ( $prefix_404s as $row ) {
            // Skip wp-content and encoded garbage entirely from prefix detection
            if ( strpos( $row['url'], '/wp-content/' ) !== false ) continue;
            if ( strpos( $row['url'], '%20' ) !== false ) continue;
            if ( strlen( $row['url'] ) > 200 ) continue;

            $parts = explode( '/', trim( $row['url'], '/' ) );
            if ( count( $parts ) >= 2 ) {
                $prefix = '/' . $parts[0] . '/';
                // v3.32.13 Patch JJ4 — skip préfixes langue actifs + WP legacy
                if ( in_array( strtolower( $parts[0] ), $prefixes_to_skip, true ) ) {
                    continue;
                }
                if ( $annee_vivante && preg_match( '/^\d{4}$/', $parts[0] ) ) {
                    continue;
                }
                if ( ! isset( $prefix_counts[ $prefix ] ) ) { $prefix_counts[ $prefix ] = 0; $prefix_groups[ $prefix ] = array(); }
                $prefix_counts[ $prefix ]++;
                if ( count( $prefix_groups[ $prefix ] ) < 5 && strlen( $row['url'] ) < 120 ) {
                    $prefix_groups[ $prefix ][] = $row['url'];
                }
            }
        }

        foreach ( $prefix_counts as $prefix => $count ) {
            if ( $count >= 5 ) {
                $patterns[] = array(
                    'type'    => 'prefix_migration',
                    'pattern' => '^' . $prefix . '(.+)', // v1.1.18 : ancre, « /shop/ » ne touche plus « /fr/shop/x/ ».
                    'target'  => '/$1',
                    'count'   => $count,
                    'label'   => sprintf(
                        /* translators: 1: URL prefix, 2: number of URLs. */
                        __( 'Prefix "%1$s" obsolete (%2$d URLs)', 'hack-the-seo' ),
                        $prefix, $count
                    ),
                    'samples' => $prefix_groups[ $prefix ] ?? array(),
                );
            }
        }

        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $patterns;
    }

    /* ══════════════════════════════════════════════
     *  AJAX HANDLERS
     * ══════════════════════════════════════════════ */

    /**
     * Manage redirect rules (add, edit, delete, toggle).
     */
    public function ajax_redirect_action() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) { wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) ); }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        global $wpdb;
        $table  = $wpdb->prefix . self::TABLE_RULES;
        $action = sanitize_text_field( wp_unslash( $_POST['sub_action'] ?? '' ) );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; the regex-rules cache is invalidated after each write.
        switch ( $action ) {
            case 'add':

                $source = self::sanitize_url_field( wp_strip_all_tags( wp_unslash( $_POST['source'] ?? '' ) ) );

                $raw_target = self::sanitize_url_field( wp_strip_all_tags( wp_unslash( $_POST['target'] ?? '' ) ) );
                $target = ( strpos( $raw_target, '/' ) === 0 )
                    ? $raw_target
                    : esc_url_raw( $raw_target );

                $type   = isset( $_POST['type'] ) ? (int) $_POST['type'] : 301;
                if ( ! in_array( $type, array( 301, 302, 307, 410 ), true ) ) $type = 301;

                $regex  = isset( $_POST['is_regex'] ) ? (int) $_POST['is_regex'] : 0;
                $notes  = sanitize_text_field( wp_unslash( $_POST['notes'] ?? '' ) );

                if ( ! $source ) {
                    wp_send_json_error( __( 'Source required', 'hack-the-seo' ) );
                }
                if ( $type !== 410 && ! $target ) {
                    wp_send_json_error( __( 'Source and target required', 'hack-the-seo' ) );
                }

                // Validate regex if applicable
                if ( $regex && @preg_match( '@' . str_replace( '@', '\\@', $source ) . '@', '' ) === false ) {
                    wp_send_json_error( __( 'Invalid regular expression', 'hack-the-seo' ) );
                }

                // Prevent redirect loop
                $source_path = $regex ? $source : self::normalize_url( $source );
                $target_path = self::normalize_url( wp_parse_url( $target, PHP_URL_PATH ) ?: $target );
                // v1.1.18 : une migration de domaine garde le meme chemin.
                if ( ! $regex && $source_path === $target_path && ! self::cible_externe( $target ) ) {
                    wp_send_json_error( __( 'Loop detected: source and target are identical', 'hack-the-seo' ) );
                }
                // v3.32.12 Patch EE — Loop detection pour règles regex
                // v1.1.18 : sauf cible sur un autre domaine (« ^/(.*) » vers « https://nouveau.fr/$1 »).
                if ( $regex && ! self::cible_externe( $target ) ) {
                    $pattern_safe = '@' . str_replace( '@', '\\@', $source ) . '@i';
                    if ( @preg_match( $pattern_safe, $target_path ) ) {
                        wp_send_json_error( __( 'Loop detected: the target matches the source pattern. This would create an infinite loop.', 'hack-the-seo' ) );
                    }
                    // v4.0.145 — refuser un motif large qui capturerait une ARCHIVE enregistrée
                    // (taxonomie/CPT) : `/region/(.+)` casserait l'archive /region/ (classe /region/*).
                    $rx_first = strtolower( explode( '/', ltrim( (string) $source, '/^' ) )[0] );
                    if ( '' !== $rx_first && preg_match( '/^[a-z0-9_-]+$/', $rx_first ) && in_array( $rx_first, self::registered_rewrite_bases(), true ) ) {
                        wp_send_json_error( sprintf(
                            /* translators: %s: the URL prefix / rewrite base (e.g. "region"). */
                            __( 'Pattern rejected: "/%s/" is a registered archive (taxonomy/CPT). A broad redirect would break it (already seen on /region/). Create targeted redirects instead.', 'hack-the-seo' ),
                            $rx_first
                        ) );
                    }

                    // v1.0.9 (BUG 14) — Check croisé RÉCIPROQUE à la création. Patch EE ne teste que
                    // « la cible matche MA source » ; il ne voit pas une paire A→B / B→A où chaque
                    // règle est valide isolément. On simule un saut : on remplace les back-references
                    // de la cible par un jeton générique, et si une règle regex ACTIVE existante
                    // attrape cette cible et la renvoie vers une URL que MA source matcherait → boucle
                    // infinie → refus. Aucun faux positif : une chaîne A→B→C ne se renvoie pas vers A.
                    if ( '' !== (string) $target ) {
                        $probe       = preg_replace( '/(\$\{?\d+\}?|\\\\\d+)/', 'htsloopprobe', (string) $target );
                        $probe_path  = self::normalize_url( wp_parse_url( $probe, PHP_URL_PATH ) ?: $probe );
                        $new_pat     = '@' . str_replace( '@', '\\@', $source ) . '@i';
                        $existing_rx = $wpdb->get_results(
                            "SELECT id, source_url, target_url FROM {$table} WHERE is_regex = 1 AND enabled = 1",
                            ARRAY_A
                        );
                        foreach ( (array) $existing_rx as $er ) {
                            $er_pat = '@' . str_replace( '@', '\\@', $er['source_url'] ) . '@i';
                            if ( ! @preg_match( $er_pat, $probe_path ) ) continue;
                            $back      = preg_replace( $er_pat, $er['target_url'], $probe_path );
                            $back_path = self::normalize_url( wp_parse_url( $back, PHP_URL_PATH ) ?: $back );
                            if ( @preg_match( $new_pat, $back_path ) ) {
                                wp_send_json_error( __( 'Loop detected: this pattern and an existing rule redirect to each other. This would create an infinite loop.', 'hack-the-seo' ) );
                            }
                        }
                    }
                }

                // Use upsert method for non-regex (handles duplicates gracefully)
                if ( ! $regex ) {
                    $rule_id = $this->add_redirect_rule( $source, $target, $type, 'manual', $notes );
                } else {
                    // v3.32.12 Patch DD — Si la note marque une règle issue du panneau « Motifs » → origin='pattern'
                    // v1.0.14 (fix) — l'ancien test cherchait un libellé français figé
                    // (« Pattern auto-détecté ») que l'interface n'envoie JAMAIS : elle poste la note
                    // TRADUITE de admin/partials/redirections.php (__( 'Automatically detected pattern' )).
                    // Conséquence : origin retombait toujours sur 'manual', ce qui désactivait le filet
                    // runtime de handle_request (ne jamais rediriger une page PUBLIÉE) sur les regex les
                    // plus larges du plugin. On compare désormais à la même chaîne traduite, avec repli
                    // sur la source anglaise et sur les anciens marqueurs (règles déjà stockées).
                    $regex_origin  = 'manual';
                    $origin_markers = array(
                        __( 'Automatically detected pattern', 'hack-the-seo' ),
                        'Automatically detected pattern',
                        'Pattern auto-détecté',
                        'Pattern auto-detecte',
                    );
                    foreach ( $origin_markers as $origin_marker ) {
                        if ( '' !== $origin_marker && stripos( $notes, $origin_marker ) !== false ) {
                            $regex_origin = 'pattern';
                            break;
                        }
                    }

                    $source_hash = md5( $source );
                    $existing = $wpdb->get_var( $wpdb->prepare(
                        "SELECT id FROM {$table} WHERE source_hash = %s LIMIT 1", $source_hash
                    ) );
                    if ( $existing ) {
                        $wpdb->update( $table, array(
                            'target_url' => $target, 'redirect_type' => $type,
                            'notes' => $notes, 'enabled' => 1,
                        ), array( 'id' => $existing ) );
                        $rule_id = (int) $existing;
                    } else {
                        $wpdb->insert( $table, array(
                            'source_url' => $source, 'source_hash' => $source_hash,
                            'target_url' => $target, 'redirect_type' => $type,
                            'is_regex' => 1, 'origin' => $regex_origin,
                            'notes' => $notes, 'enabled' => 1,
                        ) );
                        $rule_id = (int) $wpdb->insert_id;
                    }
                }

                if ( ! $rule_id ) {
                    wp_send_json_error( __( 'Database error:', 'hack-the-seo' ) . ' ' . $wpdb->last_error );
                }

                wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' ); delete_transient( 'htsfree_redirect_regex_rules' ); delete_transient( 'htsfree_redirect_patterns_cache' );

                // For regex rules: mark all matching 404s as redirected
                if ( $regex ) {
                    // v3.32.13 Patch JJ6 — élargi LIMIT 500 → 2000 pour clients gros volumes (Dimitri 757+)
                    $t404_mark = $wpdb->prefix . self::TABLE_404;
                    $pending_404s = $wpdb->get_results(
                        "SELECT id, url FROM {$t404_mark} WHERE status IN ('new','suggested') LIMIT 2000",
                        ARRAY_A
                    );
                    $pattern_safe = '@' . str_replace( '@', '\\@', $source ) . '@i';
                    $marked_count = 0;
                    foreach ( $pending_404s as $p404 ) {
                        $test_path = self::normalize_url( wp_parse_url( $p404['url'], PHP_URL_PATH ) ?: $p404['url'] );
                        if ( @preg_match( $pattern_safe, $test_path ) ) {
                            $wpdb->update( $t404_mark, array( 'status' => 'redirected' ), array( 'id' => (int) $p404['id'] ) );
                            $marked_count++;
                        }
                    }
                    // v3.32.13 Patch JJ6 — log pour audit
                    if ( $marked_count > 0 && function_exists( 'htsfree_add_log' ) ) {
                        htsfree_add_log(
                            sprintf( 'Regex pattern "%s" applied: %d 404s marked as redirected', $source, $marked_count ),
                            'info', 'redirects'
                        );
                    }
                }

                if ( function_exists( 'htsfree_add_log' ) ) {
                    /* translators: 1: source path, 2: target path. */
                    htsfree_add_log( sprintf( __( 'Redirect: %1$s → %2$s', 'hack-the-seo' ), $source_path, wp_parse_url( $target, PHP_URL_PATH ) ), 'success', 'redirects' );
                }
                wp_send_json_success( array( 'id' => $rule_id ) );
                break;

            case 'edit':

                $id     = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;

                $raw_target = self::sanitize_url_field( wp_strip_all_tags( wp_unslash( $_POST['target'] ?? '' ) ) );
                $target = ( strpos( $raw_target, '/' ) === 0 )
                    ? $raw_target
                    : esc_url_raw( $raw_target );

                $type   = isset( $_POST['type'] ) ? (int) $_POST['type'] : 301;
                // v1.1.18 : 308 accepte (une regle 308 importee redevenait 301 a la premiere modification).
                if ( ! in_array( $type, array( 301, 302, 307, 308, 410 ), true ) ) $type = 301;
                $notes  = sanitize_text_field( wp_unslash( $_POST['notes'] ?? '' ) );

                // v1.1.18 : une regle 410 n'a pas de cible ; elle etait impossible a modifier.
                if ( ! $id || ( ! $target && 410 !== $type ) ) wp_send_json_error( __( 'ID and target required', 'hack-the-seo' ) );

                $old = $wpdb->get_row( $wpdb->prepare( "SELECT source_url, target_url, redirect_type, is_regex FROM {$table} WHERE id = %d", $id ), ARRAY_A );
                if ( ! $old ) wp_send_json_error( __( 'ID required', 'hack-the-seo' ) );
                // v1.1.18 : memes gardes qu'a la creation. Une cible modifiee vers sa propre source
                // faisait une boucle que rien ne signalait (« Redirect updated », puis 404).
                if ( 410 !== $type && ! (int) $old['is_regex']
                    && self::normalize_url( $old['source_url'] ) === self::normalize_url( wp_parse_url( $target, PHP_URL_PATH ) ?: $target )
                    && ! self::cible_externe( $target ) ) {
                    wp_send_json_error( __( 'Loop detected: source and target are identical', 'hack-the-seo' ) );
                }
                // v1.1.24 : the new target must not lead back to the source through other active rules.
                if ( 410 !== $type && ! (int) $old['is_regex'] && self::boucle_avec_regles_actives( $old['source_url'], $target, $id ) ) {
                    wp_send_json_error( __( 'Loop detected: the destination page already redirects to this address. Edit or disable the other redirect first.', 'hack-the-seo' ) );
                }
                $maj = $wpdb->update( $table, array(
                    'target_url'    => 410 === $type ? '' : $target,
                    'redirect_type' => $type,
                    'notes'         => $notes,
                ), array( 'id' => $id ) );
                if ( false === $maj ) {
                    wp_send_json_error( __( 'Database error:', 'hack-the-seo' ) . ' ' . $wpdb->last_error );
                }

                wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' ); delete_transient( 'htsfree_redirect_regex_rules' ); delete_transient( 'htsfree_redirect_patterns_cache' );
                if ( function_exists('htsfree_add_log') && $old ) {
                    /* translators: 1: source URL, 2: new target URL, 3: previous target URL, 4: previous redirect type, 5: new redirect type. */
                    htsfree_add_log( sprintf( __( 'Redirect updated: %1$s → %2$s (was → %3$s, type %4$d→%5$d)', 'hack-the-seo' ), $old['source_url'], $target, $old['target_url'], $old['redirect_type'], $type ), 'info', 'redirects' );
                }
                wp_send_json_success();
                break;

            case 'delete':

                $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
                if ( ! $id ) wp_send_json_error( __( 'ID required', 'hack-the-seo' ) );
                $old = $wpdb->get_row( $wpdb->prepare( "SELECT source_url, target_url FROM {$table} WHERE id = %d", $id ), ARRAY_A );
                $wpdb->delete( $table, array( 'id' => $id ) );
                wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' ); delete_transient( 'htsfree_redirect_regex_rules' ); delete_transient( 'htsfree_redirect_patterns_cache' );
                if ( function_exists('htsfree_add_log') && $old ) {
                    /* translators: 1: source URL, 2: target URL. */
                    htsfree_add_log( sprintf( __( 'Redirect deleted: %1$s → %2$s', 'hack-the-seo' ), $old['source_url'], $old['target_url'] ), 'warning', 'redirects' );
                }
                wp_send_json_success();
                break;

            case 'toggle':

                $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
                if ( ! $id ) wp_send_json_error( __( 'ID required', 'hack-the-seo' ) );
                $row = $wpdb->get_row( $wpdb->prepare( "SELECT source_url, target_url, redirect_type, is_regex, enabled FROM {$table} WHERE id = %d", $id ), ARRAY_A );
                $current = $row ? $row['enabled'] : 0;
                // v1.1.24 : re-enabling a rule must not close a loop with the active rules.
                if ( $row && ! $current && 410 !== (int) $row['redirect_type'] && ! (int) $row['is_regex']
                    && self::boucle_avec_regles_actives( $row['source_url'], $row['target_url'], $id ) ) {
                    wp_send_json_error( __( 'Loop detected: the destination page already redirects to this address. Edit or disable the other redirect first.', 'hack-the-seo' ) );
                }
                $wpdb->update( $table, array( 'enabled' => $current ? 0 : 1 ), array( 'id' => $id ) );
                wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' ); delete_transient( 'htsfree_redirect_regex_rules' ); delete_transient( 'htsfree_redirect_patterns_cache' );
                if ( function_exists('htsfree_add_log') && $row ) {
                    htsfree_add_log(
                        $current
                            /* translators: %s: source URL. */
                            ? sprintf( __( 'Redirect disabled: %s', 'hack-the-seo' ), $row['source_url'] )
                            /* translators: %s: source URL. */
                            : sprintf( __( 'Redirect re-enabled: %s', 'hack-the-seo' ), $row['source_url'] ),
                        'info',
                        'redirects'
                    );
                }
                wp_send_json_success( array( 'enabled' => ! $current ) );
                break;

            default:
                wp_send_json_error( __( 'Unknown action', 'hack-the-seo' ) );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Manage 404 logs (ignore, create redirect, clear).
     */
    public function ajax_404_action() {
        // JSON-safe nonce check (check_ajax_referer dies with -1 HTML on failure → breaks fetch .json())
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) {
            wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) );
        }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        global $wpdb;
        $t404   = $wpdb->prefix . self::TABLE_404;
        $action = sanitize_text_field( wp_unslash( $_POST['sub_action'] ?? '' ) );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin tables (404 log + redirect rules; optional hts_gsc_data). Table names are internal constants and all user values are bound via $wpdb->prepare(); the few interpolated fragments come from internal helpers (self::actionable_404_sql) with zero input. No core API exists for these tables; caches are invalidated on write.
        switch ( $action ) {
            case 'ignore':

                $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
                $row_404 = $wpdb->get_row( $wpdb->prepare( "SELECT url FROM {$t404} WHERE id = %d", $id ), ARRAY_A );
                $wpdb->update( $t404, array( 'status' => 'ignored' ), array( 'id' => $id ) );
                if ( function_exists('htsfree_add_log') && $row_404 ) {
                    /* translators: %s: 404 URL. */
                    htsfree_add_log( sprintf( __( '404 ignored: %s', 'hack-the-seo' ), $row_404['url'] ), 'info', 'redirects' );
                }
                wp_send_json_success();
                break;

            case 'redirect':

                $id     = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;

                $raw_target = self::sanitize_url_field( wp_strip_all_tags( wp_unslash( $_POST['target'] ?? '' ) ) );
                // If it starts with / it's a path, keep as-is; if full URL, sanitize
                $target = ( strpos( $raw_target, '/' ) === 0 )
                    ? $raw_target
                    : esc_url_raw( $raw_target );

                $type   = isset( $_POST['type'] ) ? (int) $_POST['type'] : 301;
                if ( ! in_array( $type, array( 301, 302, 307, 410 ), true ) ) $type = 301;

                if ( ! $id || ! $target ) wp_send_json_error( __( 'ID and target required', 'hack-the-seo' ) );

                $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t404} WHERE id = %d", $id ), ARRAY_A );
                if ( ! $row ) wp_send_json_error( __( '404 not found', 'hack-the-seo' ) );
                // v1.1.24 : never a redirect on a page that exists (vendor page, private page).
                $refus_hors_wp = self::refus_ligne_hors_wordpress( $row );
                if ( '' !== $refus_hors_wp ) wp_send_json_error( $refus_hors_wp );

                $rule_id = $this->add_redirect_rule(
                    wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'],
                    $target,
                    $type,
                    'manual',
                    sprintf( '404 → redirect (%d hits)', $row['hit_count'] )
                );


                /* add_redirect_rule() rend false ou 0 pour SEPT refus metier
                 * legitimes (source vide, cible identique a la source, chemin
                 * critique, auto-redirection...) et n'ecrit alors aucune regle.
                 * Sans ce test, la 404 passait quand meme en « redirected », la
                 * ligne disparaissait de la liste et le client affichait un
                 * succes : l'URL continuait de renvoyer 404 pour toujours. */
                if ( ! $rule_id ) {
                    wp_send_json_error( __( 'This redirect could not be created. Check that the target is different from the source and is not a WordPress system path.', 'hack-the-seo' ) );
                }
                $wpdb->update( $t404, array( 'status' => 'redirected' ), array( 'id' => $id ) );
                if ( function_exists( 'htsfree_add_log' ) ) {
                    /* translators: 1: 404 URL, 2: target URL. */
                    htsfree_add_log( sprintf( __( '404 redirected: %1$s → %2$s', 'hack-the-seo' ), $row['url'], $target ), 'success', 'redirects' );
                }
                wp_send_json_success( array( 'rule_id' => $rule_id ) );
                break;

            case 'accept_suggestion':

                $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
                $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t404} WHERE id = %d", $id ), ARRAY_A );
                if ( ! $row || ! $row['suggested_target'] ) wp_send_json_error( __( 'No suggestion', 'hack-the-seo' ) );
                // v1.1.24 : same guard as « Redirect ».
                $refus_hors_wp = self::refus_ligne_hors_wordpress( $row );
                if ( '' !== $refus_hors_wp ) wp_send_json_error( $refus_hors_wp );

                $target_url = get_permalink( (int) $row['suggested_target'] );
                if ( ! $target_url ) wp_send_json_error( __( 'Invalid target', 'hack-the-seo' ) );

                // v3.64.16 — single manual accept is NOT blocked (admin made an
                // explicit choice) but we WARN when it crosses languages or the
                // origin language is unknown on a multilingual site, so a mistaken
                // FR→EN redirect doesn't pass silently. (Bulk accept hard-skips.)
                $single_lang_reason = '';
                if ( ! $this->bulk_redirect_language_ok( $row['url'], (int) $row['suggested_target'], $single_lang_reason )
                     && function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log(
                        sprintf( 'Manual accept WITH language WARNING: %s → %s (%s)', $row['url'], $target_url, $single_lang_reason ),
                        'warning', 'redirects'
                    );
                }

                $rule_id = $this->add_redirect_rule(
                    wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'],
                    $target_url,
                    301,
                    'ai_suggested',
                    sprintf( 'Local suggestion accepted (score %.0f%%)', ( $row['suggested_score'] ?? 0 ) * 100 )
                );


                /* add_redirect_rule() rend false ou 0 pour SEPT refus metier
                 * legitimes (source vide, cible identique a la source, chemin
                 * critique, auto-redirection...) et n'ecrit alors aucune regle.
                 * Sans ce test, la 404 passait quand meme en « redirected », la
                 * ligne disparaissait de la liste et le client affichait un
                 * succes : l'URL continuait de renvoyer 404 pour toujours. */
                if ( ! $rule_id ) {
                    wp_send_json_error( __( 'This redirect could not be created. Check that the target is different from the source and is not a WordPress system path.', 'hack-the-seo' ) );
                }
                $wpdb->update( $t404, array( 'status' => 'redirected' ), array( 'id' => $id ) );
                if ( function_exists('htsfree_add_log') ) {
                    /* translators: 1: 404 URL, 2: target URL, 3: suggestion score in percent. */
                    htsfree_add_log( sprintf( __( '404 local suggestion accepted: %1$s → %2$s (score %3$.0f%%)', 'hack-the-seo' ), $row['url'], $target_url, ( $row['suggested_score'] ?? 0 ) * 100 ), 'success', 'redirects' );
                }
                wp_send_json_success( array( 'rule_id' => $rule_id ) );
                break;

            case 'clear_resolved':
                $count_cleared = $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status IN ('redirected','ignored')" );
                $wpdb->query( "DELETE FROM {$t404} WHERE status IN ('redirected','ignored')" );
                if ( function_exists('htsfree_add_log') ) {
                    /* translators: %d: number of purged entries. */
                    htsfree_add_log( sprintf( __( 'Resolved 404s purged: %d entries', 'hack-the-seo' ), (int) $count_cleared ), 'info', 'redirects' );
                }
                wp_send_json_success();
                break;

            case 'clear_all':
                $count_all = $wpdb->get_var( "SELECT COUNT(*) FROM {$t404}" );
                $wpdb->query( "TRUNCATE TABLE {$t404}" );
                if ( function_exists('htsfree_add_log') ) {
                    /* translators: %d: number of purged entries. */
                    htsfree_add_log( sprintf( __( 'All 404s purged: %d entries', 'hack-the-seo' ), (int) $count_all ), 'warning', 'redirects' );
                }
                wp_send_json_success();
                break;

            case 'purge_bot_probes':
                // v4.1.43 (round 4) — purge EFFICACE du bruit (finding H). Avant : liste de probes
                // hardcodée en SUBSTRING (LIMIT 2000) → inefficace sur un journal noyé et sujette aux
                // mêmes faux positifs que l'ancien should_skip. Maintenant : (a) should_skip_404
                // (matching ANCRÉ, cohérent) sur un lot plus large, (b) sondes 1-hit sans referer
                // (tout âge, SQL), (c) spam-UA nommés (SQL), (d) reset du cap.
                // Ne touche JAMAIS les règles ni les 404 à hits répétés AVEC referer (potentielles vraies).
                $deleted = 0;
                $probe_rows = $wpdb->get_results(
                    "SELECT id, url FROM {$t404} WHERE status IN ('new','suggested') LIMIT 10000",
                    ARRAY_A
                );
                foreach ( $probe_rows as $row ) {
                    $path = wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'];
                    if ( $this->should_skip_404( $path ) ) {
                        $wpdb->delete( $t404, array( 'id' => (int) $row['id'] ) );
                        $deleted++;
                    }
                }
                // Sondes à hit unique sans referer (bruit scanner) — SQL rapide, tout âge.
                $deleted += (int) $wpdb->query(
                    "DELETE FROM {$t404} WHERE status IN ('new','suggested') AND hit_count = 1 AND ( referer IS NULL OR referer = '' )"
                );
                // Also delete spam bot entries (user_agent contains spam bot names)
                $spam_ua_deleted = (int) $wpdb->query(
                    "DELETE FROM {$t404}
                     WHERE status IN ('new','suggested')
                       AND (user_agent LIKE '%semrush%' OR user_agent LIKE '%ahrefs%'
                            OR user_agent LIKE '%bytespider%' OR user_agent LIKE '%mj12%'
                            OR user_agent LIKE '%dotbot%' OR user_agent LIKE '%ccbot%'
                            OR user_agent LIKE '%petalbot%' OR user_agent LIKE '%dataforseo%'
                            OR user_agent LIKE '%zoominfobot%'
                            OR user_agent LIKE '%yandexbot%' OR user_agent LIKE '%baiduspider%'
                            OR user_agent LIKE '%seznambot%')"
                );
                $total_purged = $deleted + $spam_ua_deleted;
                // v4.1.43 (round 4) — débloquer le cap + rafraîchir les caches après suppression.
                delete_transient( 'htsfree_404_new_count' );
                delete_transient( 'htsfree_404_cap_hit' );
                delete_transient( 'htsfree_redirect_patterns_cache' );
                if ( function_exists('htsfree_add_log') ) {
                    /* translators: 1: number of scanner/probe URLs, 2: number of spam bots, 3: total purged. */
                    htsfree_add_log( sprintf( __( '404 bots purged: %1$d scanners/probes + %2$d spam bots = %3$d total', 'hack-the-seo' ), $deleted, $spam_ua_deleted, $total_purged ), 'info', 'redirects' );
                }
                $remaining = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status IN ('new','suggested')" );
                wp_send_json_success( array(
                    'purged'    => $total_purged,
                    'probes'    => $deleted,
                    'spam_bots' => $spam_ua_deleted,
                    'remaining' => $remaining,
                ) );
                break;

            case 'cleanup_false_positives':
                $trule_fp = $wpdb->prefix . self::TABLE_RULES;
                $step = sanitize_text_field( wp_unslash( $_POST['step'] ?? 'all' ) );
                $result = array();

                if ( $step === 'rules' || $step === 'all' ) {
                    // Step 0: Bulk-mark 404s that have a redirect rule
                    $marked = (int) $wpdb->query(
                        "UPDATE {$t404} f
                         INNER JOIN {$trule_fp} r ON (
                             r.source_hash = f.url_hash
                             OR r.source_hash = MD5(LOWER(CONCAT(TRIM(TRAILING '/' FROM f.url), '/')))
                         )
                         SET f.status = 'redirected'
                         WHERE f.status IN ('new','suggested')"
                    );
                    $result['marked_rules'] = $marked;
                    if ( $step === 'rules' ) {
                        $result['remaining'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status IN ('new','suggested')" );
                        wp_send_json_success( $result );
                    }
                }

                if ( $step === 'extensions' || $step === 'all' ) {
                    // Step 1: Extension filter
                    $ext_404s = $wpdb->get_results(
                        "SELECT id, url FROM {$t404} WHERE status IN ('new','suggested') LIMIT 5000", // v3.6.8
                        ARRAY_A
                    );
                    $skipped = 0;
                    foreach ( $ext_404s as $row ) {
                        $path = wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'];
                        if ( $this->should_skip_404( $path ) ) {
                            $wpdb->delete( $t404, array( 'id' => (int) $row['id'] ) );
                            $skipped++;
                        }
                    }
                    $result['skipped_ext'] = $skipped;
                    if ( $step === 'extensions' ) {
                        $result['remaining'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status IN ('new','suggested')" );
                        wp_send_json_success( $result );
                    }
                }

                if ( $step === 'content' || $step === 'all' ) {
                    // Step 2: URL resolution (posts, taxonomies, Polylang)
                    $content_404s = $wpdb->get_results(
                        "SELECT id, url FROM {$t404} WHERE status IN ('new','suggested') ORDER BY hit_count DESC LIMIT 500",
                        ARRAY_A
                    );
                    $cleaned = 0;
                    foreach ( $content_404s as $row ) {
                        $path = wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'];
                        if ( $this->url_resolves_to_content( $path ) ) {
                            $wpdb->delete( $t404, array( 'id' => (int) $row['id'] ) );
                            $cleaned++;
                        }
                    }
                    $result['cleaned'] = $cleaned;
                    if ( $step === 'content' ) {
                        $result['remaining'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status IN ('new','suggested')" );
                        wp_send_json_success( $result );
                    }
                }

                if ( $step === 'http' || $step === 'all' ) {
                    // Step 3: HTTP HEAD check (WordPress native redirects)
                    // v4.1.43 (round 4) — 8 URLs × 2s = 16s max (avant : 20 × 3s = 60s → sur
                    // mutualisé lent + gros journal, l'AJAX dépassait la limite → « Failed to
                    // fetch » côté navigateur). 16s reste sous les limites habituelles (30s).
                    // Le reste est rattrapé aux passes suivantes.
                    $http_404s = $wpdb->get_results(
                        "SELECT id, url FROM {$t404} WHERE status IN ('new','suggested') ORDER BY hit_count DESC LIMIT 8",
                        ARRAY_A
                    );
                    $wp_redirect = 0;
                    foreach ( $http_404s as $row ) {
                        $path = wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'];
                        $test_url = home_url( $path );
                        $response = wp_remote_head( $test_url, array(
                            'timeout'     => 2,
                            'redirection' => 0,
                            // FR-66 : boucle locale (home_url) — laisser l'hôte décider de la
                            // vérification TLS via le filtre WP standard.
                            'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre du COEUR de WordPress (wp-includes/class-wp-http.php) : on l'applique pour ne pas exiger un certificat valide sur une boucle locale.
                        ) );
                        if ( ! is_wp_error( $response ) ) {
                            $code = wp_remote_retrieve_response_code( $response );
                            if ( $code >= 200 && $code < 400 ) {
                                $wpdb->delete( $t404, array( 'id' => (int) $row['id'] ) );
                                $wp_redirect++;
                            }
                        }
                    }
                    $result['wp_redirect'] = $wp_redirect;
                    if ( $step === 'http' ) {
                        $result['remaining'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status IN ('new','suggested')" );
                        wp_send_json_success( $result );
                    }
                }

                // Full run (step=all): return totals
                $total = ( $result['marked_rules'] ?? 0 ) + ( $result['skipped_ext'] ?? 0 )
                       + ( $result['cleaned'] ?? 0 ) + ( $result['wp_redirect'] ?? 0 );
                $result['total'] = $total;
                $result['remaining'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status IN ('new','suggested')" );
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log(
                        sprintf( 'Cleanup: %d rules, %d pages, %d ext, %d WP. %d remaining',
                            $result['marked_rules'] ?? 0, $result['cleaned'] ?? 0,
                            $result['skipped_ext'] ?? 0, $result['wp_redirect'] ?? 0, $result['remaining'] ),
                        'success', 'redirects'
                    );
                }
                wp_send_json_success( $result );
                break;

            case 'bulk_rescan_ai':
                // Re-run local suggestions on 404s that have no suggestion yet.
                // v3.64.15 Phase 1.2 — only rescan ACTIONABLE 404s (hit>=2 OR has
                // referer). Single-hit no-referer probes are noise: don't spend
                // cycles on them and don't surface them in the Inbox.
                $actionable = self::actionable_404_sql( '' );
                $no_sugg    = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$actionable*} is a hardcoded SQL fragment from self::actionable_404_sql() (hit-count/referer conditions, zero input); table vars are $wpdb->prefix . class constants.
                    "SELECT id, url FROM {$t404} WHERE status = 'new' AND suggested_target IS NULL AND {$actionable} ORDER BY hit_count DESC LIMIT 100",
                    ARRAY_A
                );
                $found = 0;
                $scanned = 0;
                foreach ( $no_sugg as $row ) {
                    $scanned++;
                    $this->auto_suggest_redirect( $row['url'], (int) $row['id'] );
                    // Check if suggestion was added
                    $updated = $wpdb->get_var( $wpdb->prepare(
                        "SELECT suggested_target FROM {$t404} WHERE id = %d", $row['id']
                    ) );
                    if ( $updated ) $found++;
                }
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log(
                        sprintf( 'Rescan of local suggestions: %d scanned, %d new suggestions found', $scanned, $found ),
                        'success', 'redirects'
                    );
                }
                wp_send_json_success( array( 'scanned' => $scanned, 'found' => $found ) );
                break;

            case 'import_gsc_404s':
                // Cross-reference GSC URLs with published posts to discover 404s from Google's perspective
                // v1.0.9 (BUG 30) — $rules_table était utilisé plus bas (test « déjà une règle ? »)
                // sans jamais être défini dans ce handler (régression d'extraction) → E_NOTICE +
                // requête sur `` (préfixe vide) : une URL déjà redirigée était réimportée en 404.
                $rules_table = $wpdb->prefix . self::TABLE_RULES;
                $t_gsc = $wpdb->prefix . 'hts_gsc_data';
                $gsc_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $t_gsc ) );
                if ( ! $gsc_exists ) {
                    // v1.0.0 : aucun connecteur Search Console n'est embarqué — cette
                    // table n'existe que sur un site ayant utilisé la version complète.
                    // On ne promet donc AUCUNE connexion ici (elle n'existe pas).
                    wp_send_json_error( __( 'No Search Console data available on this site.', 'hack-the-seo' ) );
                }

                // Get all unique GSC URLs that had traffic in the last 90 days
                $gsc_urls = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$t_gsc} is $wpdb->prefix . 'hts_gsc_data' (fixed literal); the query has no other variable part.
                    "SELECT url, SUM(clicks) as total_clicks, SUM(impressions) as total_impressions, MAX(fetch_date) as last_fetch
                     FROM {$t_gsc}
                     WHERE fetch_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
                     GROUP BY url
                     HAVING total_clicks > 0 OR total_impressions > 5
                     ORDER BY total_clicks DESC
                     LIMIT 500",
                    ARRAY_A
                );

                $imported = 0;
                $already_ok = 0;
                $already_redirected = 0;
                $already_logged = 0;
                $site_url = trailingslashit( home_url() );

                foreach ( $gsc_urls as $gsc_row ) {
                    $full_url = $gsc_row['url'];
                    // Extract path from the full URL
                    $path = wp_parse_url( $full_url, PHP_URL_PATH );
                    if ( ! $path || $path === '/' ) continue;

                    // Skip filtered URLs
                    if ( $this->should_skip_404( $path ) ) continue;

                    // Check if this URL resolves to real content (posts, pages, Polylang homes, taxonomies)
                    // Uses the same comprehensive check as the live 404 monitor
                    if ( $this->url_resolves_to_content( $path ) ) {
                        $already_ok++;
                        continue;
                    }

                    // Check if there's already a redirect rule for this URL
                    $normalized = self::normalize_url( $path );
                    $hash = md5( $normalized );
                    $has_rule = $wpdb->get_var( $wpdb->prepare(
                        "SELECT id FROM {$rules_table} WHERE source_hash = %s AND enabled = 1 LIMIT 1",
                        $hash
                    ) );
                    if ( $has_rule ) {
                        $already_redirected++;
                        continue;
                    }

                    // Check if already in the 404 log
                    $url_hash = md5( $normalized );
                    $exists = $wpdb->get_var( $wpdb->prepare(
                        "SELECT id FROM {$t404} WHERE url_hash = %s LIMIT 1",
                        $url_hash
                    ) );
                    if ( $exists ) {
                        // Update source to 'gsc' if it was 'monitor' and add GSC clicks data
                        $wpdb->query( $wpdb->prepare(
                            "UPDATE {$t404} SET source = 'gsc' WHERE id = %d AND source = 'monitor'",
                            $exists
                        ) );
                        $already_logged++;
                        continue;
                    }

                    // This is a NEW 404 discovered via GSC — import it
                    $wpdb->insert( $t404, array(
                        'url'         => $normalized,
                        'url_hash'    => $url_hash,
                        'referer'     => 'Google Search',
                        'user_agent'  => 'Googlebot (GSC import)',
                        'ip_hash'     => '',
                        'hit_count'   => max( 1, (int) $gsc_row['total_clicks'] ),
                        'is_external' => 1,
                        'first_seen'  => current_time( 'mysql' ),
                        'last_seen'   => current_time( 'mysql' ),
                        'status'      => 'new',
                        'source'      => 'gsc',
                    ) );

                    // Try to auto-suggest a redirect
                    $new_id = $wpdb->insert_id;
                    if ( $new_id ) {
                        $this->auto_suggest_redirect( $normalized, $new_id );
                        $imported++;
                    }
                }

                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log(
                        sprintf( 'GSC 404 import: %d new, %d already logged, %d already redirected, %d OK',
                            $imported, $already_logged, $already_redirected, $already_ok ),
                        'success', 'redirects'
                    );
                }
                wp_send_json_success( array(
                    'imported'           => $imported,
                    'already_logged'     => $already_logged,
                    'already_redirected' => $already_redirected,
                    'already_ok'         => $already_ok,
                    'total_checked'      => count( $gsc_urls ),
                ) );
                break;

            case 'audit_ai_redirects':
                // Audit all ai_auto redirections: check if source actually 404s and target resolves
                global $wpdb;
                $trule = $wpdb->prefix . self::TABLE_RULES;
                $ai_rules = $wpdb->get_results(
                    "SELECT id, source_url, target_url, hit_count, notes FROM {$trule} WHERE origin = 'ai_auto' AND enabled = 1 ORDER BY hit_count DESC LIMIT 200",
                    ARRAY_A
                );
                $ok = 0;
                $broken_target = array();
                $high_traffic_redirected = array();
                $total = count( $ai_rules );

                // Check if GSC table exists
                $t_gsc_audit = $wpdb->prefix . 'hts_gsc_data';
                $gsc_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $t_gsc_audit ) );

                foreach ( $ai_rules as $rule ) {
                    // GSC traffic of the SOURCE page (was it valuable before redirect?)
                    $src_gsc = 0;
                    if ( $gsc_exists ) {
                        $full_src = home_url( $rule['source_url'] );
                        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom GSC data table; the table name is an internal constant and the URL value is bound via $wpdb->prepare().
                        $src_gsc = (int) $wpdb->get_var( $wpdb->prepare(
                            "SELECT SUM(clicks) FROM {$t_gsc_audit} WHERE url = %s AND fetch_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)",
                            $full_src
                        ) );
                    }

                    // Check if target post still exists
                    $target_id = htsfree_url_to_postid( $rule['target_url'] );
                    $target_ok = false;
                    if ( $target_id > 0 ) {
                        $post = get_post( $target_id );
                        if ( $post && $post->post_status === 'publish' ) {
                            $target_ok = true;
                        }
                    }

                    if ( $target_ok ) {
                        $ok++;
                        // Flag if source had significant GSC traffic (>10 clicks = needs review)
                        if ( $src_gsc > 10 ) {
                            $high_traffic_redirected[] = array(
                                'id'         => $rule['id'],
                                'source'     => $rule['source_url'],
                                'target'     => $rule['target_url'],
                                'gsc_clicks' => $src_gsc,
                                'hits'       => $rule['hit_count'],
                            );
                        }
                    } else {
                        $broken_target[] = array(
                            'id'         => $rule['id'],
                            'source'     => $rule['source_url'],
                            'target'     => $rule['target_url'],
                            'gsc_clicks' => $src_gsc,
                            'hits'       => $rule['hit_count'],
                        );
                    }
                }
                if ( function_exists( 'htsfree_add_log' ) ) {
                    htsfree_add_log(
                        sprintf( 'Audit of automatic redirects: %d checked, %d OK, %d broken targets, %d with GSC traffic', $total, $ok, count( $broken_target ), count( $high_traffic_redirected ) ),
                        count( $broken_target ) > 0 ? 'warning' : 'success', 'redirects'
                    );
                }
                wp_send_json_success( array(
                    'total'          => $total,
                    'ok'             => $ok,
                    'broken'         => count( $broken_target ),
                    'broken_list'    => array_slice( $broken_target, 0, 20 ),
                    'high_traffic'   => count( $high_traffic_redirected ),
                    'high_traffic_list' => array_slice( $high_traffic_redirected, 0, 20 ),
                ) );
                break;

            default:
                wp_send_json_error( __( 'Unknown action', 'hack-the-seo' ) );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Re-run the local slug-similarity suggestion for a specific 404.
     */
    public function ajax_suggest_ai() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) { wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) ); }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );


        $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
        if ( ! $id ) wp_send_json_error( __( 'ID required', 'hack-the-seo' ) );

        global $wpdb;
        $t404 = $wpdb->prefix . self::TABLE_404;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; row caching is not applicable to this write path.
        $row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t404} WHERE id = %d", $id ), ARRAY_A );
        if ( ! $row ) wp_send_json_error( __( '404 not found', 'hack-the-seo' ) );

        // Reset and re-suggest
        $wpdb->update( $t404, array( 'status' => 'new', 'suggested_target' => null, 'suggested_score' => null ), array( 'id' => $id ) );
        $this->auto_suggest_redirect( $row['url'], $id );

        // Reload
        $updated = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t404} WHERE id = %d", $id ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        wp_send_json_success( $updated );
    }

    /**
     * Bulk actions on 404s or redirects.
     */
    public function ajax_bulk_action() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) { wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) ); }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        global $wpdb;
        $action = sanitize_text_field( wp_unslash( $_POST['sub_action'] ?? '' ) );
        $ids    = array_map( 'intval', (array) wp_unslash( $_POST['ids'] ?? array() ) );
        // Filter out zeros (invalid IDs)
        $ids    = array_filter( $ids, function( $id ) { return $id > 0; } );

        if ( empty( $ids ) ) wp_send_json_error( __( 'No ID selected', 'hack-the-seo' ) );

        // Build safe placeholders for IN clause
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $t404_table   = $wpdb->prefix . self::TABLE_404;
        $rules_table  = $wpdb->prefix . self::TABLE_RULES;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Custom plugin tables; table names are internal constants. The IN() list is built exclusively from %d placeholders (array_fill on intval'd IDs) and passed to $wpdb->prepare(); every value is bound. No core API exists for these tables; caches are invalidated on write.
        switch ( $action ) {
            case 'ignore_404s':
                $wpdb->query( $wpdb->prepare(
                    "UPDATE {$t404_table} SET status = 'ignored' WHERE id IN ({$placeholders})",
                    $ids
                ) );
                if ( function_exists('htsfree_add_log') ) {
                    /* translators: %d: number of entries. */
                    htsfree_add_log( sprintf( __( '404s ignored in bulk: %d entries', 'hack-the-seo' ), count( $ids ) ), 'info', 'redirects' );
                }
                break;
            case 'delete_redirects':
                $wpdb->query( $wpdb->prepare(
                    "DELETE FROM {$rules_table} WHERE id IN ({$placeholders})",
                    $ids
                ) );
                wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' ); delete_transient( 'htsfree_redirect_regex_rules' ); delete_transient( 'htsfree_redirect_patterns_cache' );
                if ( function_exists('htsfree_add_log') ) {
                    /* translators: %d: number of redirects. */
                    htsfree_add_log( sprintf( __( 'Redirects deleted in bulk: %d', 'hack-the-seo' ), count( $ids ) ), 'warning', 'redirects' );
                }
                break;
            case 'accept_all_suggestions':
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT * FROM {$t404_table} WHERE id IN ({$placeholders}) AND suggested_target IS NOT NULL AND status IN ('new','suggested')",
                    $ids
                ), ARRAY_A );
                $created      = 0;
                $skipped_lang = 0;
                foreach ( $rows as $row ) {
                    // v3.6.8: Skip false 404s in bulk accept
                    if ( self::is_skippable_404( $row['url'] ) ) {
                        $wpdb->update( $wpdb->prefix . self::TABLE_404, array( 'status' => 'ignored' ), array( 'id' => $row['id'] ) );
                        continue;
                    }
                    // v3.64.16 — per-item cross-language guard. On a multilingual
                    // site, NEVER auto-301 a 404 to a target in another language,
                    // and NEVER auto-accept when the 404 origin language is unknown
                    // (no /xx/ prefix). Such items stay 'suggested' for manual review.
                    $lang_reason = '';
                    if ( ! $this->bulk_redirect_language_ok( $row['url'], (int) $row['suggested_target'], $lang_reason ) ) {
                        $skipped_lang++;
                        if ( function_exists( 'htsfree_add_log' ) ) {
                            htsfree_add_log(
                                sprintf( 'Bulk accept SKIP (language): %s (%s)', $row['url'], $lang_reason ),
                                'warning', 'redirects'
                            );
                        }
                        continue;
                    }
                    // v1.1.24 : an older suggestion pointing to the homepage is not applied in bulk,
                    // nor a line that is a page which exists (vendor page, private page).
                    if ( self::est_page_accueil( (int) $row['suggested_target'] ) || '' !== self::refus_ligne_hors_wordpress( $row ) ) {
                        continue;
                    }
                    $target_url = get_permalink( (int) $row['suggested_target'] );
                    if ( $target_url ) {
                        $this->add_redirect_rule(
                            wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'],
                            $target_url, 301, 'ai_suggested',
                            sprintf( 'Bulk accept: local suggestion (score %.0f%%)', ( $row['suggested_score'] ?? 0 ) * 100 )
                        );
                        $wpdb->update( $wpdb->prefix . self::TABLE_404, array( 'status' => 'redirected' ), array( 'id' => $row['id'] ) );
                        $created++;
                    }
                }
                if ( function_exists( 'htsfree_add_log' ) ) {
                    $msg = "{$created} local suggestions accepted in bulk";
                    if ( $skipped_lang > 0 ) {
                        $msg .= sprintf( ', %d skipped (multilingual guard)', $skipped_lang );
                    }
                    htsfree_add_log( $msg, 'success', 'redirects' );
                }
                break;
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        wp_send_json_success();
    }

    /**
     * Get full dashboard data via AJAX.
     */
    /**
     * v1.1.24 : one page of 100 rules, with a search over ALL rules (source, target, notes, code).
     * The screen used to receive only the 100 most recent: beyond that, a rule could not be seen,
     * edited or deleted.
     */
    public function ajax_rules_page() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) { wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) ); }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        global $wpdb;
        $par  = 100;
        $page = min( 100000, max( 0, isset( $_POST['page'] ) ? (int) $_POST['page'] : 0 ) );
        $q    = trim( sanitize_text_field( wp_unslash( $_POST['recherche'] ?? '' ) ) );
        if ( function_exists( 'mb_substr' ) ) { $q = mb_substr( $q, 0, 200 ); }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table, every value bound via $wpdb->prepare(); paginated admin read.
        if ( '' !== $q ) {
            $like  = '%' . $wpdb->esc_like( $q ) . '%';
            $total = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hts_redirects WHERE ( source_url LIKE %s OR target_url LIKE %s OR notes LIKE %s OR CAST(redirect_type AS CHAR) LIKE %s )",
                $like, $like, $like, $like
            ) );
            $rules = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}hts_redirects WHERE ( source_url LIKE %s OR target_url LIKE %s OR notes LIKE %s OR CAST(redirect_type AS CHAR) LIKE %s ) ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
                $like, $like, $like, $like, $par, $page * $par
            ), ARRAY_A );
        } else {
            $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}hts_redirects" );
            $rules = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}hts_redirects ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
                $par, $page * $par
            ), ARRAY_A );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        wp_send_json_success( array(
            'rules' => is_array( $rules ) ? $rules : array(),
            'total' => $total,
            'page'  => $page,
        ) );
    }

    public function ajax_get_dashboard_data() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) { wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) ); }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );


        $offset    = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0;
        $hide_bots = ( sanitize_text_field( wp_unslash( $_POST['hide_bots'] ?? '1' ) ) === '1' );
        wp_send_json_success( self::get_dashboard_data( $offset, $hide_bots ) );
    }

    /* ══════════════════════════════════════════════
     *  IMPORT / EXPORT CSV
     * ══════════════════════════════════════════════ */

    public function ajax_import_csv() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) { wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) ); }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        if ( empty( $_FILES['csv_file'] ) ) wp_send_json_error( __( 'No file', 'hack-the-seo' ) );

        // Validate file extension
        // v1.0.14 — PAS de wp_unslash() sur $_FILES : WordPress ne slashe JAMAIS ce superglobal
        // (wp_magic_quotes() ne traite que GET/POST/COOKIE/SERVER), donc unslasher y détruit de
        // VRAIS antislashs. sanitize_file_name() est le nettoyage adapté à un nom de fichier.

        $ext = strtolower( pathinfo( sanitize_file_name( $_FILES['csv_file']['name'] ?? '' ), PATHINFO_EXTENSION ) );
        if ( ! in_array( $ext, array( 'csv', 'tsv', 'txt' ), true ) ) {
            wp_send_json_error( __( 'Accepted format: CSV, TSV or TXT only.', 'hack-the-seo' ) );
        }

        // Validate file size (max 2MB)

        if ( ( isset( $_FILES['csv_file']['size'] ) ? (int) $_FILES['csv_file']['size'] : 0 ) > 2 * 1024 * 1024 ) {
            wp_send_json_error( __( 'File too large (max 2 MB).', 'hack-the-seo' ) );
        }

        // v1.0.14 — Chemin temporaire généré par PHP : ni wp_unslash() (WordPress ne slashe pas
        // $_FILES : sur IIS/Windows, C:\Windows\Temp\phpXXXX.tmp devenait C:WindowsTempphpXXXX.tmp
        // et l'import répondait « Unreadable file »), ni sanitize_text_field() (qui supprimerait
        // les %XX d'un upload_tmp_dir exotique). Validé par is_uploaded_file().

        $file = isset( $_FILES['csv_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['csv_file']['tmp_name'] ) : '';
        if ( ! is_string( $file ) || '' === $file || ! is_uploaded_file( $file ) || ! is_readable( $file ) ) {
            wp_send_json_error( __( 'Unreadable file', 'hack-the-seo' ) );
        }

        // Read via WP_Filesystem (file size already capped at 2 MB above).
        global $wp_filesystem;
        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        WP_Filesystem();
        $csv_raw = $wp_filesystem ? $wp_filesystem->get_contents( $file ) : false;
        if ( false === $csv_raw || '' === $csv_raw ) {
            wp_send_json_error( __( 'Unable to open the file.', 'hack-the-seo' ) );
        }
        $csv_lines = preg_split( '/\r\n|\r|\n/', $csv_raw );
        if ( '' === end( $csv_lines ) ) {
            array_pop( $csv_lines ); // Trailing newline: not a data row.
        }
        reset( $csv_lines );
        /*
         * v1.1.18 (report du payant 4.1.262, RED-06) : le separateur est devine sur la
         * premiere ligne, et elle n'est plus jetee d'office. La virgule etait imposee alors
         * que l'ecran accepte le .tsv et qu'un tableur en francais exporte au point-virgule
         * (« 0 importees, 850 erreurs ») ; un fichier sans en-tete perdait sa premiere regle.
         */
        $csv_sep   = ',';
        $premiere  = (string) reset( $csv_lines );
        $candidats = array( ',' => substr_count( $premiere, ',' ), ';' => substr_count( $premiere, ';' ), "\t" => substr_count( $premiere, "\t" ) );
        arsort( $candidats );
        if ( reset( $candidats ) > 0 ) {
            $csv_sep = (string) key( $candidats );
        }
        // Un en-tete ne commence ni par un chemin ni par une adresse : sinon c'est une donnee.
        $c0 = trim( (string) ( str_getcsv( $premiere, $csv_sep, '"', '\\' )[0] ?? '' ) );
        if ( ! ( '' !== $c0 && ( '/' === $c0[0] || '^' === $c0[0] || 0 === stripos( $c0, 'http' ) ) ) ) {
            array_shift( $csv_lines ); // Header row (column names), discarded.
        }
        $count   = 0;
        $errors  = 0;
        $max_rows = 2000; // Safety limit to prevent PHP timeout on massive files
        // v1.1.24 : import in batches of 2,000 lines: the answer says where to resume (« suite »), the
        // screen sends the same file again from there until the end. « depart » = data lines already read.
        $csv_lines = array_values( $csv_lines );
        $depart    = max( 0, absint( wp_unslash( $_POST['depart'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked at the top of this handler.
        $suite     = 0;

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; the regex-rules cache is invalidated after the import loop.
        foreach ( $csv_lines as $csv_idx => $csv_line ) {
            if ( $csv_idx < $depart ) {
                continue; // v1.1.24 : read by an earlier batch.
            }
            if ( '' === trim( (string) $csv_line ) ) {
                continue; // v1.1.18 : une ligne vide n'est pas une erreur.
            }
            $row = str_getcsv( $csv_line, $csv_sep, '"', '\\' );
            if ( $count + $errors >= $max_rows ) {
                $suite = (int) $csv_idx; // v1.1.24 : the next batch resumes here.
                break;
            }
            if ( count( $row ) < 2 ) { $errors++; continue; }

            $source = trim( $row[0] );
            $target = trim( $row[1] );
            $type   = isset( $row[2] ) ? (int) $row[2] : 301;
            $regex  = isset( $row[3] ) ? (int) $row[3] : 0;
            $notes  = isset( $row[4] ) ? trim( $row[4] ) : 'Import CSV';
            // v1.1.19 : marque « [csv] », seule facon de distinguer une regle importee par CSV (qui
            // n'existe que chez nous, donc ne cede jamais la main) d'une copie de regle d'une autre
            // extension (voir handle_request()). Une note deja marquee est gardee telle quelle.
            if ( 0 !== strpos( $notes, '[csv]' ) && 0 !== strpos( $notes, '[src=' ) ) {
                $notes = '[csv] ' . $notes;
            }
            // v1.0.9 (2e passe) — honorer la colonne 'enabled' (index 7 de l'export) si présente :
            // sans ça, une règle volontairement désactivée revenait ACTIVE après un cycle
            // export/import. Défaut = actif (CSV utilisateur à ≤5 colonnes → rétro-compatible).
            $enabled = ( isset( $row[7] ) && '' !== $row[7] ) ? ( (int) $row[7] ? 1 : 0 ) : 1;

            // Validate redirect type
            if ( ! in_array( $type, array( 301, 302, 307, 308, 410 ), true ) ) $type = 301;

            if ( ! $source || ( ! $target && $type !== 410 ) ) { $errors++; continue; }

            // v4.0.145 — sécurité import CSV : les lignes NON-regex passent par le créateur VALIDÉ
            // (anti self-redirect / blacklist critique / aplatissement de chaîne / dedup) au lieu
            // d'un INSERT brut qui pouvait injecter des boucles.
            if ( ! $regex ) {
                $rid = $this->add_redirect_rule( $source, $target, $type, 'import', sanitize_text_field( $notes ) );
                if ( $rid ) {
                    // add_redirect_rule force enabled=1 ; réappliquer l'état demandé par le CSV.
                    if ( 0 === $enabled ) {
                        $wpdb->update( $table, array( 'enabled' => 0 ), array( 'id' => (int) $rid ) );
                    }
                    $count++;
                } else { $errors++; }
                continue;
            }
            // Ligne REGEX : refuser un motif large sur une archive enregistrée (classe /region/*).
            $csv_first = strtolower( explode( '/', ltrim( (string) $source, '/^' ) )[0] );
            if ( '' !== $csv_first && preg_match( '/^[a-z0-9_-]+$/', $csv_first ) && in_array( $csv_first, self::registered_rewrite_bases(), true ) ) {
                $errors++; continue;
            }
            // v4.1.43 (round 3, L6-02) — valider que le motif COMPILE avant l'INSERT. Le chemin
            // 'add' passe par add_redirect_rule ; l'import insérait le regex BRUT, donc un motif
            // invalide atterrissait directement dans le moteur front (@preg_match échouait à
            // chaque requête). @preg_match renvoie false sur motif non compilable.
            if ( @preg_match( '@' . str_replace( '@', '\\@', $source ) . '@i', '' ) === false ) {
                $errors++; continue;
            }
            $source_clean = $source;
            $src_hash     = md5( $source_clean );
            // v1.1.18 (report du payant 4.1.262, RED-07) : sanitize_text_field() detruisait les %XX.
            $safe_target  = ( strpos( $target, '/' ) === 0 ) ? self::sanitize_url_field( $target ) : esc_url_raw( $target );
            // v1.0.9 (2e passe) — UPSERT par source_hash (la table porte une UNIQUE KEY idx_source_hash).
            // L'ancien INSERT brut + $count++ INCONDITIONNEL : (a) ré-importer un CSV regex modifié
            // échouait en doublon SILENCIEUX tout en étant compté « importé », la cible restant
            // l'ancienne ; (b) la colonne enabled était ignorée. On met à jour si la source existe,
            // sinon on insère, on honore enabled, et on ne compte QUE les écritures réelles.
            $existing_rx = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE source_hash = %s LIMIT 1", $src_hash
            ) );
            if ( $existing_rx ) {
                $wpdb->update( $table, array(
                    'target_url'    => $safe_target,
                    'redirect_type' => $type,
                    'is_regex'      => 1,
                    'origin'        => 'import',
                    'notes'         => sanitize_text_field( $notes ),
                    'enabled'       => $enabled,
                ), array( 'id' => (int) $existing_rx ) );
                $count++;
            } else {
                $ins = $wpdb->insert( $table, array(
                    'source_url'    => $source_clean,
                    'source_hash'   => $src_hash,
                    'target_url'    => $safe_target,
                    'redirect_type' => $type,
                    'is_regex'      => 1,
                    'origin'        => 'import',
                    'notes'         => sanitize_text_field( $notes ),
                    'enabled'       => $enabled,
                ) );
                if ( false === $ins ) { $errors++; } else { $count++; }
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' ); delete_transient( 'htsfree_redirect_regex_rules' ); delete_transient( 'htsfree_redirect_patterns_cache' );
        if ( function_exists( 'htsfree_add_log' ) ) {
            /* translators: %d: number of imported redirects. */
            htsfree_add_log( sprintf( __( 'CSV import: %d redirects imported', 'hack-the-seo' ), $count ) . ( $errors ? ' ' . sprintf( /* translators: %d: number of errors. */ __( '(%d errors)', 'hack-the-seo' ), $errors ) : '' ), 'success', 'redirects' );
        }
        wp_send_json_success( array( 'imported' => $count, 'errors' => $errors, 'suite' => $suite ) );
    }

    public function ajax_export_csv() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) { wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) ); }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_RULES;
        $rules = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and there is no user input. No core API exists for this table; a full export cannot be cached meaningfully.

        $csv = "source_url,target_url,redirect_type,is_regex,notes,origin,hit_count,enabled\n";
        foreach ( $rules as $r ) {
            // v1.0.9 (2e passe) — échapper les guillemets ("→"") sur TOUTES les colonnes entre
            // guillemets (source_url/target_url/notes/origin), pas seulement notes : une source
            // contenant un " (REQUEST_URI d'un backlink cassé loggé en 404 puis redirigé) produisait
            // un CSV malformé qui corrompait la règle au ré-import. Round-trip sûr : str_getcsv
            // redouble en sens inverse.
            $csv .= sprintf(
                '"%s","%s",%d,%d,"%s","%s",%d,%d' . "\n",
                str_replace( '"', '""', $r['source_url'] ),
                str_replace( '"', '""', $r['target_url'] ),
                $r['redirect_type'], $r['is_regex'],
                str_replace( '"', '""', $r['notes'] ),
                str_replace( '"', '""', $r['origin'] ),
                $r['hit_count'], $r['enabled']
            );
        }

        wp_send_json_success( array( 'csv' => $csv ) );
    }

    /* ══════════════════════════════════════════════
     *  DASHBOARD DATA
     * ══════════════════════════════════════════════ */

    /**
     * v3.64.15 Phase 1.2 — Surface filter for the *actionable* 404 list.
     *
     * The 404 log captures EVERYTHING for stats (incl. single-hit probes of
     * hallucinated URLs from AI bots / scanner junk). But only a subset are real
     * "pages to redirect". A 404 is considered ACTIONABLE (surfaced in the admin
     * Redirections 404 tab + fed to the Inbox local suggestions) only when it has:
     *   - hit_count >= 2  (seen more than once = not a one-off probe), OR
     *   - a real referer  (something actually linked to it — internal or external).
     *
     * GSC-imported rows always carry referer = 'Google Search' (see ajax bulk
     * import_gsc), so real lost-traffic URLs are never hidden by this filter.
     *
     * Single-hit, no-referer rows STAY LOGGED (for stats) but are NOT surfaced.
     * This is additive + non-destructive: capture/logging is untouched, only the
     * SURFACING queries use this clause. Reversible by removing the clause.
     *
     * @param string $alias SQL table alias for the 404-log table (e.g. 'f').
     *                       Pass '' when the query has no alias (plain FROM table).
     * @return string SQL boolean fragment, safe to inline (no user input).
     */
    public static function actionable_404_sql( $alias = 'f' ) {
        // Only [a-z0-9_] chars allowed — defensive, no external input expected.
        $a = preg_replace( '/[^a-z0-9_]/i', '', (string) $alias );
        // Column prefix: "f." when an alias is given, "" (unqualified) otherwise.
        $p = ( $a === '' ) ? '' : ( $a . '.' );
        // referer column defaults to '' (never NULL) in the schema, but guard NULL anyway.
        return "( {$p}hit_count >= 2 OR ( {$p}referer IS NOT NULL AND {$p}referer <> '' ) )";
    }

    /**
     * v4.1.45 (round 4c) — filtre « VRAIE 404 » (vue par défaut).
     *
     * Leçon marché (Rank Math, AIOSEO, SEOPress, Screaming Frog, Link Whisper) + Google : on ne
     * peut PAS distinguer une vraie 404 d'un hit de bot depuis le LOG SEUL (URL/UA/referer sont
     * falsifiables/optionnels, et hit_count récompense les bots qui bouclent). La seule façon
     * fiable = exiger la preuve qu'un LIEN RÉEL existe, signal qu'un scanner ne peut pas simuler :
     *   1. referer INTERNE (referer<>'' ET is_external=0) = un lien SUR le site pointe vers ce 404 ;
     *   2. confirmée GSC (source='gsc') = Google a réellement tenté de la crawler (indexée/liée).
     * Les hits directs de bots (sans referer) et les referers EXTERNES (spoofables) sont écartés
     * de la vue par défaut. Le reste reste loggé (audit) et visible via « tout afficher ».
     *
     * Note free : aucun connecteur GSC n'est embarqué (la table hts_gsc_data n'existe pas), donc la
     * branche source='gsc' reste dormante et la vue par défaut = « referer interne » = les vraies 404.
     *
     * @param string $alias SQL table alias for the 404-log table (e.g. 'f').
     * @return string SQL boolean fragment, safe to inline (no user input).
     */
    public static function real_404_sql( $alias = 'f' ) {
        global $wpdb;
        $a = preg_replace( '/[^a-z0-9_]/i', '', (string) $alias );
        $p = ( $a === '' ) ? '' : ( $a . '.' );

        /*
         * v1.1.25 : « VRAIE 404 » REVUE (retour d'Eric du 16/12/2026 : « ça affiche tout ou rien »).
         *
         * L'ancienne definition n'acceptait QUE le referer interne. Elle cachait donc les vraies
         * pertes les plus courantes : l'ancienne page que Google revient chercher (Googlebot, sans
         * referer), le lien d'un autre site (referer externe), l'adresse que des visitants tapent
         * ou gardent en favori. Et le bouton « tout afficher » montrait a l'inverse tout le bruit.
         *
         * Une 404 est maintenant reelle si l'un de ces signaux la porte :
         *   1. un lien INTERNE y mene (referer du site) ;
         *   2. Google ou Bing l'ont demandee (ils ne crawlent que des adresses trouvees quelque part) ;
         *   3. un lien EXTERNE y mene, hors rafale de scanner ;
         *   4. un assistant IA l'a demandee 3 fois ou plus (opportunite GEO, comme le badge) ;
         *   5. elle a ete vue 2 fois ou plus, hors chemin de sonde et hors rafale de scanner.
         *
         * RAFALE DE SCANNER : une meme adresse IP (empreinte) qui fait naitre 6 nouvelles 404 ou
         * plus dans la meme heure, sans lien interne. Un visiteur ne fait pas ca ; un scanner le
         * fait toujours. La fenetre d'une heure evite de condamner l'IP partagee d'un proxy
         * (Cloudflare non configure) dont les visiteurs arrivent etales dans le temps.
         * Comme le payant (4.1.531) : seules les lignes nees dans l'heure de la rafale sont
         * ecartees. La meme adresse, une autre heure, compte comme un visiteur ordinaire.
         *
         * Aucune colonne ajoutee : tout se lit sur la table existante (partagee avec le payant).
         * Pas de « % » dans ce fragment : il passe parfois par $wpdb->prepare().
         */
        $moteur  = "LOWER({$p}user_agent) REGEXP 'googlebot|bingbot'";
        $ia      = "LOWER({$p}user_agent) REGEXP 'gptbot|chatgpt-user|oai-searchbot|claudebot|claude-user|perplexity|google-extended|applebot'";
        $sonde   = "LOWER({$p}url) REGEXP '^/(login|log-in|signin|sign-in|signup|register|admin|user|users|dashboard|portal|owa|autodiscover|remote|api|cgi|backup|backups|db|database|demo|test|tests|dev|cms|panel|cpanel|webmail|phpinfo|auth|oauth|ajax|config|install|setup|private|secret|uploads|assets|static|images|img|js|css)(/|$)'";
        // Empreintes en rafale calculees une fois (cles_rafale()), puis passees en liste fixe.
        $cles    = self::cles_rafale();
        $rafale  = empty( $cles ) ? '0'
            : "( MD5( CONCAT( FLOOR( UNIX_TIMESTAMP( {$p}first_seen ) / 3600 ), '|', {$p}ip_hash ) ) IN ('" . implode( "','", $cles ) . "') )";
        $ref_int = "( {$p}referer IS NOT NULL AND {$p}referer <> '' AND {$p}is_external = 0 )";
        $ref_ext = "( {$p}referer IS NOT NULL AND {$p}referer <> '' AND {$p}is_external = 1 )";

        return "( {$ref_int} OR {$p}source = 'gsc' OR {$moteur}"
            . " OR ( {$ia} AND {$p}hit_count >= 3 )"
            . " OR ( NOT {$rafale} AND ( {$ref_ext} OR ( {$p}hit_count >= 2 AND NOT {$sonde} ) ) ) )";
    }

    /** Empreintes en rafale pour la requete PHP en cours. */
    private static $cles_rafale = null;

    /**
     * Rafales : MD5 de « heure|ip_hash » pour chaque heure ou une meme empreinte d'adresse a fait
     * naitre 6 lignes ou plus sans lien interne.
     * Une requete de regroupement, gardee en memoire et 10 minutes en transient.
     * Hexadecimal seulement : s'insere tel quel dans le fragment SQL.
     *
     * @return string[]
     */
    public static function cles_rafale() {
        if ( null !== self::$cles_rafale ) {
            return self::$cles_rafale;
        }
        $cache = get_transient( 'htsfree_404_rafales' );
        if ( is_array( $cache ) ) {
            self::$cles_rafale = $cache;
            return $cache;
        }
        global $wpdb;
        $t404 = $wpdb->prefix . self::TABLE_404;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and the query has no user input. Cached just below (transient, 10 min).
        $cles = (array) $wpdb->get_col(
            "SELECT MD5( CONCAT( FLOOR( UNIX_TIMESTAMP( first_seen ) / 3600 ), '|', ip_hash ) ) AS k
             FROM {$t404}
             WHERE ip_hash <> '' AND NOT ( referer IS NOT NULL AND referer <> '' AND is_external = 0 )
             GROUP BY k HAVING COUNT(*) >= 6
             ORDER BY COUNT(*) DESC LIMIT 5000"
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        self::$cles_rafale = array_values( array_filter( $cles, function ( $k ) {
            return (bool) preg_match( '/^[0-9a-f]{32}$/', (string) $k );
        } ) );
        set_transient( 'htsfree_404_rafales', self::$cles_rafale, 10 * MINUTE_IN_SECONDS );
        return self::$cles_rafale;
    }

    public static function get_dashboard_data( $offset = 0, $hide_bots = true ) {
        global $wpdb;
        delete_transient( 'htsfree_404_badge' ); // Le badge suit les chiffres de cet ecran.
        $t404  = $wpdb->prefix . self::TABLE_404;
        $trule = $wpdb->prefix . self::TABLE_RULES;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin tables (404 log + redirect rules; optional hts_gsc_data). Table names are internal constants and all user values are bound via $wpdb->prepare(); interpolated fragments come from internal helpers (self::real_404_sql / actionable_404_sql) with zero input. No core API exists for these tables; this is a read-only admin dashboard aggregation.
        // Stats
        $stats = array(
            'total_404'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404}" ),
            'new_404'         => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status = 'new'" ),
            'suggested_404'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status = 'suggested'" ),
            'redirected_404'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status = 'redirected'" ),
            'total_redirects' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$trule}" ),
            'active_redirects'=> (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$trule} WHERE enabled = 1" ),
            'auto_redirects'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$trule} WHERE origin IN ('slug_change','cocon','pattern')" ), // v3.32.12 Patch HH
            'ai_redirects'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$trule} WHERE origin IN ('ai_auto','ai_suggested')" ),
            'total_hits'      => (int) $wpdb->get_var( "SELECT COALESCE(SUM(hit_count),0) FROM {$trule}" ),
        );

        // GSC connection status
        $gsc_connected = class_exists( 'HTS_GSC_Connect' ) && ( new HTS_GSC_Connect() )->is_connected();
        $stats['gsc_connected'] = $gsc_connected;

        // GSC-based real traffic metrics (not bot hits)
        $t_gsc = $wpdb->prefix . 'hts_gsc_data';
        $gsc_table_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $t_gsc ) );

        $stats['gsc_lost_clicks'] = 0;    // Clicks on pages that are now 404
        $stats['gsc_saved_clicks'] = 0;   // Clicks on pages that have been redirected
        // v4.1.43 (round 4) — COMPTEUR HONNÊTE : nb de 404 qui ont un VRAI trafic GSC (Google les
        // a réellement servies à des utilisateurs). Sur un journal noyé de bots (ex. 44 000), c'est
        // le SEUL chiffre actionnable — les autres sont quasi toutes du bruit bot. Reste 0 dans le
        // free (aucune table GSC), mais la clé est exposée pour cohérence data-plane avec le payant.
        $stats['gsc_real_404'] = 0;
        // État du kill-switch (journal plafonné par le flood) — pour bandeau UI.
        $stats['flood_capped'] = (bool) get_transient( 'htsfree_404_cap_hit' );

        if ( $gsc_table_exists ) {
            // Lost clicks: sum GSC clicks for URLs currently in the 404 log (status new/suggested)
            $stats['gsc_lost_clicks'] = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$t_gsc}/{$t404} are $wpdb->prefix . fixed literals; the home URL is passed as a %s placeholder.
                "SELECT COALESCE(SUM(g.clicks), 0)
                 FROM {$t_gsc} g
                 INNER JOIN {$t404} f ON g.url = CONCAT(%s, f.url)
                 WHERE f.status IN ('new','suggested')
                   AND g.fetch_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)",
                home_url()
            ) );

            // v4.1.43 (round 4) — nb DISTINCT de 404 pending ayant un trafic GSC réel (clics OU impressions).
            $stats['gsc_real_404'] = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$t_gsc}/{$t404} are $wpdb->prefix . fixed literals; the home URL is passed as a %s placeholder.
                "SELECT COUNT(DISTINCT f.id)
                 FROM {$t404} f
                 INNER JOIN {$t_gsc} g ON g.url = CONCAT(%s, f.url)
                 WHERE f.status IN ('new','suggested')
                   AND g.fetch_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
                   AND ( g.clicks > 0 OR g.impressions > 0 )",
                home_url()
            ) );

            // Saved clicks: sum GSC clicks for URLs that have active redirects
            $stats['gsc_saved_clicks'] = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$t_gsc}/{$trule} are $wpdb->prefix . fixed literals; the home URL is passed as a %s placeholder.
                "SELECT COALESCE(SUM(g.clicks), 0)
                 FROM {$t_gsc} g
                 INNER JOIN {$trule} r ON g.url = CONCAT(%s, r.source_url)
                 WHERE r.enabled = 1
                   AND g.fetch_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)",
                home_url()
            ) );
        }

        // Top 404s (new + suggested, grouped, sorted by impact)
        // Exclude 404s that already have ANY redirect rule (enabled OR disabled)
        // If a rule exists, it belongs in the Redirections tab, not here
        // Bot filtering is done in PHP after the query (not in SQL — avoids edge cases with NULL/encoding)
        // See post-query filter below after $top_404s is populated

        // v3.32.13 Patch JJ1 — total_pending exclut aussi les 404 matchant une regex active
        // Bug : le LEFT JOIN sur source_hash ne fonctionne pas pour les règles regex
        // (source_hash = MD5(pattern) != MD5(url réelle)). On compte d'abord les 404
        // matchant une règle regex active, puis on les soustrait.
        $active_regex_patterns = $wpdb->get_col(
            "SELECT source_url FROM {$trule} WHERE is_regex = 1 AND enabled = 1"
        );

        // v4.1.43 — filtre spam-bots appliqué AUSSI en SQL : sans lui, un crawler nommé
        // (SEMrush/Ahrefs en audit) frappant un lien interne cassé a un referer interne,
        // passe real_404_sql, compte dans total_pending (hero) mais est retiré de la liste
        // par le filtre PHP post-requête → hero > lignes affichées. Le COUNT doit couvrir
        // le MÊME ensemble que l'affichage.
        $bot_ua_sql = '';
        if ( $hide_bots ) {
            $spam_bots_sql = array( 'semrush', 'ahrefs', 'bytespider', 'mj12', 'dotbot', 'ccbot', 'yandexbot', 'baiduspider', 'sogou', 'seznambot', 'petalbot', 'dataforseo', 'zoominfobot' );
            $likes         = array();
            foreach ( $spam_bots_sql as $sb ) {
                $likes[] = "f.user_agent LIKE '%" . esc_sql( $sb ) . "%'";
            }
            $bot_ua_sql = ' AND NOT ( ' . implode( ' OR ', $likes ) . ' )';
        }
        // Variante pour les requêtes passées par $wpdb->prepare() : les % littéraux des LIKE
        // doivent être doublés, sinon prepare() les traite comme des placeholders.
        $bot_ua_sql_prep = str_replace( '%', '%%', $bot_ua_sql );

        // v4.1.45 (round 4c) — VUE PAR DÉFAUT = « vraies 404 » (referer interne OU confirmé GSC),
        // seule façon fiable d'écarter le flood de scanners (cf. real_404_sql). Le toggle « tout
        // afficher » (hide_bots=off) revient à la définition large historique (actionable). Dans le
        // free (pas de GSC), real_404_sql se réduit à « referer interne » = les vraies 404.
        $act_sql = $hide_bots ? self::real_404_sql( 'f' ) : self::actionable_404_sql( 'f' );

        // Count total pending (for pagination)
        // v3.64.15 Phase 1.2 — only count ACTIONABLE 404s (hit>=2 OR has referer).
        $total_pending = (int) $wpdb->get_var( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$act_sql} is a hardcoded SQL fragment from self::real_404_sql()/self::actionable_404_sql() (referer/is_external/hit-count/source conditions, zero input); table vars are $wpdb->prefix . class constants.
            "SELECT COUNT(*) FROM {$t404} f
             LEFT JOIN {$trule} r ON (
                 r.source_hash = f.url_hash
                 OR r.source_hash = MD5(LOWER(CONCAT(TRIM(TRAILING '/' FROM f.url), '/')))
             )
             WHERE f.status IN ('new','suggested')
               AND r.id IS NULL
               AND {$act_sql}{$bot_ua_sql}"
        );

        // v4.1.43 (round 2, L2-01) — nombre de lignes RÉELLEMENT servibles par la liste (= AVANT
        // soustraction regex). La requête liste plus bas N'exclut PAS les 404 matchant une regex
        // active (le LEFT JOIN sur source_hash ne les attrape pas : MD5(pattern) != MD5(url)), donc
        // piloter « Charger plus » avec total_pending (regex-soustrait) masquait le bouton trop tôt
        // et rendait ces lignes injoignables. On expose les DEUX : total_pending (hero/badge, honnête)
        // et total_browsable (bouton pagination, = lignes réellement paginables).
        $total_browsable = $total_pending;

        // v3.32.13 Patch JJ1 — soustraire les 404 matchant une regex active.
        // v4.1.43 (round 4) — garde perf : ne PAS charger tout le journal en PHP quand il est
        // gonflé (bots). Au-delà de 5000 pending, on saute cette soustraction (le fetch de dizaines
        // de milliers d'URL + double boucle preg_match faisait +20 Mo et plusieurs secondes sur
        // mutualisé). total_pending peut alors sur-compter légèrement les 404 couvertes par une
        // regex, mais total_browsable (pagination) reste juste.
        if ( ! empty( $active_regex_patterns ) && $total_pending <= 5000 ) {
            $pending_urls = $wpdb->get_col( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$act_sql} is a hardcoded SQL fragment from self::real_404_sql()/self::actionable_404_sql() (referer/is_external/hit-count/source conditions, zero input); table vars are $wpdb->prefix . class constants.
                "SELECT f.url FROM {$t404} f
                 LEFT JOIN {$trule} r ON (
                     r.source_hash = f.url_hash
                     OR r.source_hash = MD5(LOWER(CONCAT(TRIM(TRAILING '/' FROM f.url), '/')))
                 )
                 WHERE f.status IN ('new','suggested')
                   AND r.id IS NULL
                   AND {$act_sql}{$bot_ua_sql}
                 LIMIT 5000"
            );
            $regex_matched = 0;
            foreach ( $pending_urls as $url ) {
                foreach ( $active_regex_patterns as $pattern ) {
                    $delimited = '@' . str_replace( '@', '\\@', $pattern ) . '@i';
                    if ( @preg_match( $delimited, $url ) ) {
                        $regex_matched++;
                        break;
                    }
                }
            }
            $total_pending = max( 0, $total_pending - $regex_matched );
        }

        $stats['total_pending']   = $total_pending;
        $stats['total_browsable'] = $total_browsable; // v4.1.43 (L2-01) : pilote « Charger plus »

        $per_page = 200; // Fetch more rows to compensate for PHP bot filtering
        $safe_offset = max( 0, (int) $offset );

        // v3.64.15 Phase 1.2 — surface only ACTIONABLE 404s (hit>=2 OR has referer).
        // Single-hit no-referer probes (AI-bot hallucinations / scanner junk) stay
        // LOGGED but are not shown here as "pages to redirect".
        // v4.1.43 (round 2, L2-02) — ORDER BY déterministe (impact_score DESC, f.id ASC) : sans le
        // tiebreaker f.id, deux 404 à impact égal pouvaient permuter entre deux pages et une même
        // ligne être sautée ou dupliquée au « Charger plus ».
        $top_404s = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$act_sql} is a hardcoded SQL fragment from self::real_404_sql()/self::actionable_404_sql() (referer/is_external/hit-count/source conditions, zero input); table vars are $wpdb->prefix . class constants.
            $wpdb->prepare(
                "SELECT f.*,
                        f.last_seen as last_hit,
                        (f.hit_count * (1 + f.is_external * 2)) as impact_score
                 FROM {$t404} f
                 LEFT JOIN {$trule} r ON (
                     r.source_hash = f.url_hash
                     OR r.source_hash = MD5(LOWER(CONCAT(TRIM(TRAILING '/' FROM f.url), '/')))
                 )
                 WHERE f.status IN ('new','suggested')
                   AND r.id IS NULL
                   AND {$act_sql}{$bot_ua_sql_prep}
                 ORDER BY impact_score DESC, f.id ASC
                 LIMIT %d OFFSET %d",
                $per_page, $safe_offset
            ),
            ARRAY_A
        );

        // Auto-mark 404s covered by an ACTIVE rule as 'redirected'
        // v1.1.18 (report du payant 4.1.43, L5-01) : une regle desactivee ne redirige pas ;
        // elle faisait pourtant disparaitre la 404 de la liste.
        $wpdb->query(
            "UPDATE {$t404} f
             INNER JOIN {$trule} r ON (
                 ( r.source_hash = f.url_hash
                   OR r.source_hash = MD5(LOWER(CONCAT(TRIM(TRAILING '/' FROM f.url), '/'))) )
                 AND r.enabled = 1
             )
             SET f.status = 'redirected'
             WHERE f.status IN ('new','suggested')"
        );

        // Enrich 404s with suggestion titles, GSC data, and GEO bot flag
        // GEO = only TRUE AI content seekers (not search engine crawlers)
        $geo_bot_patterns = array( 'gptbot', 'perplexitybot', 'perplexity-user', 'claudebot', 'cohere-ai', 'google-extended', 'chatgpt-user', 'amazonbot', 'anthropic-ai' );
        // URLs that are NEVER GEO opportunities (bot probes, utility pages, security scans)
        $probe_url_patterns = array(
            '/forgot-password', '/login', '/register', '/admin', '/administrator',
            '/wp-login', '/user/', '/account', '/signin', '/signup', '/auth',
            '/phpmyadmin', '/pma', '/shell', '/webshell', '/cmd', '/getcmd',
            '/backup', '/new', '/terms', '/theme/', '/support',
            '/graphql', '/magento', '/wp-config', '/.env', '/.git',
            '/xmlrpc', '/wp-json', '/api/', '/rest/', '/debug',
        );
        foreach ( $top_404s as &$item ) {
            // Flag AI bots with multiple hits as GEO opportunities
            $ua_lower = strtolower( $item['user_agent'] ?? '' );
            $url_lower = strtolower( $item['url'] ?? '' );
            $item['is_geo_bot'] = false;

            // Must have 3+ hits AND be a real AI bot AND not a probe URL
            if ( (int) $item['hit_count'] >= 3 ) {
                $is_ai = false;
                foreach ( $geo_bot_patterns as $pattern ) {
                    if ( strpos( $ua_lower, $pattern ) !== false ) {
                        $is_ai = true;
                        break;
                    }
                }
                if ( $is_ai ) {
                    // Check URL is not a known probe/utility path
                    $is_probe = false;
                    foreach ( $probe_url_patterns as $probe ) {
                        if ( strpos( $url_lower, $probe ) !== false ) {
                            $is_probe = true;
                            break;
                        }
                    }
                    // Only content-like URLs get the GEO badge
                    $item['is_geo_bot'] = ! $is_probe;
                }
            }
            if ( $item['suggested_target'] ) {
                $sugg_post = get_post( (int) $item['suggested_target'] );
                if ( $sugg_post && $sugg_post->post_status === 'publish' && ! self::est_page_accueil( $sugg_post->ID ) ) { // v1.1.24 : never the homepage
                    $item['suggested_title'] = $sugg_post->post_title;
                    $item['suggested_url']   = get_permalink( $sugg_post );
                    $target_clicks = (int) get_post_meta( $sugg_post->ID, '_hts_gsc_clicks', true );
                    $item['target_gsc_clicks'] = $target_clicks;
                } else {
                    // Post deleted or unpublished — clear stale suggestion
                    $item['suggested_target'] = null;
                    $item['suggested_score']  = 0;
                    $item['suggested_title']  = '';
                    $item['suggested_url']    = '';
                }
            }

            // GSC traffic of the 404 URL itself (was this page getting traffic before it broke?)
            if ( $gsc_table_exists ) {
                $full_404_url = home_url( $item['url'] );
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom GSC data table; the table name is an internal constant and the URL value is bound via $wpdb->prepare().
                $gsc_clicks = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT SUM(clicks) FROM {$t_gsc} WHERE url = %s AND fetch_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)",
                    $full_404_url
                ) );
                $item['gsc_clicks'] = $gsc_clicks;
            } else {
                $item['gsc_clicks'] = 0;
            }
        }
        unset( $item );

        // ── PHP bot filter (replaces SQL $bot_clause — bulletproof, no SQL edge cases) ──
        // When hide_bots is true: remove ONLY named spam bots from the results
        // AI bots (GEO opportunities), real visitors, GSC imports → always kept
        $pre_filter_count = count( $top_404s );
        if ( $hide_bots && ! empty( $top_404s ) ) {
            $spam_patterns = array( 'semrush', 'ahrefs', 'ahrefsbot', 'bytespider', 'mj12', 'dotbot', 'ccbot', 'yandexbot', 'baiduspider', 'sogou', 'seznambot', 'petalbot', 'dataforseo', 'zoominfobot' );
            $top_404s = array_values( array_filter( $top_404s, function( $row ) use ( $spam_patterns ) {
                $ua = strtolower( $row['user_agent'] ?? '' );
                if ( $ua === '' ) return true; // No user_agent = real visitor or unknown → keep
                foreach ( $spam_patterns as $sp ) {
                    if ( strpos( $ua, $sp ) !== false ) return false; // Spam bot → hide
                }
                return true; // Not a spam bot → keep (includes AI bots, real visitors, security probes)
            } ) );
        }
        $post_filter_count = count( $top_404s );
        // Cap at 50 for display
        $top_404s = array_slice( $top_404s, 0, 50 );
        // v4.1.43 (round 2, L2-01) — NE PLUS écraser total_pending avec le compte de la PAGE courante
        // (plafonnée à 200) : c'était le bug « Charger plus » qui masquait le bouton dès la 1re page et
        // rendait injoignables les 404 au-delà de la 200e, et faisait diverger le hero du badge sidebar.
        // total_pending (honnête) et total_browsable (pagination) viennent des COUNT SQL calculés plus
        // haut ; le filtre PHP ci-dessus ne nettoie QUE la page affichée.
        // Debug info (visible in browser console → Network → response JSON)
        $stats['_debug_filter'] = array(
            'hide_bots'        => $hide_bots,
            'sql_fetched'      => $pre_filter_count,
            'after_php_filter' => $post_filter_count,
            'displayed'        => count( $top_404s ),
            'sample_ua'        => ! empty( $top_404s ) ? substr( $top_404s[0]['user_agent'] ?? '(empty)', 0, 80 ) : '(no rows)',
        );

        // Active redirect rules
        $rules = $wpdb->get_results(
            "SELECT * FROM {$trule} ORDER BY created_at DESC LIMIT 100",
            ARRAY_A
        );

        // Enrich rules with GSC traffic of source URL (was it a valuable page?)
        if ( $gsc_table_exists ) {
            foreach ( $rules as &$rule ) {
                $full_src_url = home_url( $rule['source_url'] );
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom GSC data table; the table name is an internal constant and the URL value is bound via $wpdb->prepare().
                $src_clicks = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT SUM(clicks) FROM {$t_gsc} WHERE url = %s AND fetch_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)",
                    $full_src_url
                ) );
                $rule['gsc_clicks_source'] = $src_clicks;
            }
            unset( $rule );
        }

        // Pattern detection — cached 5 min to avoid expensive REGEXP queries on every dashboard load
        $patterns = get_transient( 'htsfree_redirect_patterns_cache' );
        if ( false === $patterns ) {
            $patterns = self::detect_patterns();
            set_transient( 'htsfree_redirect_patterns_cache', $patterns, 300 );
        }

        // ── Health checks (best practice: Rank Math, Redirection, AIOSEO) ──
        $health = array();

        // A1: Redirect chain detection (A→B where B is source of another rule B→C)
        $chains = $wpdb->get_results(
            "SELECT r1.id as chain_start_id, r1.redirect_type, r1.source_url as chain_start, r1.target_url as chain_mid,
                    r2.target_url as chain_end, r1.hit_count
             FROM {$trule} r1
             INNER JOIN {$trule} r2 ON r2.source_hash = MD5(LOWER(TRIM(TRAILING '/' FROM
                 COALESCE(SUBSTRING_INDEX(r1.target_url, '://', -1), r1.target_url)
             )))
             WHERE r1.enabled = 1 AND r2.enabled = 1
             LIMIT 20",
            ARRAY_A
        );
        // Simpler fallback: check if any target path matches a source
        if ( empty( $chains ) ) {
            $chains = $wpdb->get_results(
                "SELECT r1.id as chain_start_id, r1.redirect_type, r1.source_url as chain_start, r1.target_url as chain_mid,
                        r2.target_url as chain_end, r1.hit_count
                 FROM {$trule} r1
                 INNER JOIN {$trule} r2 ON r2.source_url = TRIM(TRAILING '/' FROM
                     SUBSTRING_INDEX(r1.target_url, '://', -1)
                 ) OR r2.source_url = CONCAT(TRIM(TRAILING '/' FROM
                     SUBSTRING_INDEX(r1.target_url, '://', -1)
                 ), '/')
                 WHERE r1.enabled = 1 AND r2.enabled = 1 AND r1.id != r2.id
                 LIMIT 20",
                ARRAY_A
            );
        }
        if ( ! empty( $chains ) ) {
            $health[] = array(
                'type'    => 'chain',
                'severity'=> 'warning',
                /* translators: %d: number of redirect chains. */
                'label'   => sprintf( __( '%d redirect chain(s) detected', 'hack-the-seo' ), count( $chains ) ),
                'desc'    => __( 'Some redirects point to other redirects. This slows the site down and wastes Google\'s crawl budget.', 'hack-the-seo' ),
                'action'  => __( 'Shorten the chains to point directly to the final destination.', 'hack-the-seo' ),
                'items'   => array_slice( $chains, 0, 5 ),
            );
        }

        // A3: Stale redirects (target URL no longer resolves to a published post)
        $stale = array();
        $sample_rules = $wpdb->get_results(
            "SELECT id, source_url, target_url, hit_count FROM {$trule} WHERE enabled = 1 AND is_regex = 0 ORDER BY hit_count DESC LIMIT 50",
            ARRAY_A
        );
        foreach ( $sample_rules as $rule ) {
            $target_path = wp_parse_url( $rule['target_url'], PHP_URL_PATH );
            if ( $target_path ) {
                $target_id = htsfree_url_to_postid( $rule['target_url'] );
                if ( $target_id > 0 ) {
                    $post = get_post( $target_id );
                    if ( $post && $post->post_status !== 'publish' ) {
                        $stale[] = $rule;
                    }
                }
                // Also flag if target is homepage and source is a content page (lazy redirect)
            }
        }
        if ( ! empty( $stale ) ) {
            $health[] = array(
                'type'     => 'stale',
                'severity' => 'error',
                /* translators: %d: number of redirects to deleted pages. */
                'label'    => sprintf( __( '%d redirect(s) to deleted pages', 'hack-the-seo' ), count( $stale ) ),
                'desc'     => __( 'These redirects point to pages that no longer exist or are no longer published.', 'hack-the-seo' ),
                'action'   => __( 'Update the destination or delete the redirect.', 'hack-the-seo' ),
                'items'    => array_slice( $stale, 0, 5 ),
            );
        }

        // A4: 404 spike detection (last 24h vs 7-day average)
        $last_24h = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$t404} WHERE first_seen >= DATE_SUB(NOW(), INTERVAL 24 HOUR)"
        );
        $avg_7d = (float) $wpdb->get_var(
            "SELECT COUNT(*) / 7 FROM {$t404} WHERE first_seen >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND first_seen < DATE_SUB(NOW(), INTERVAL 24 HOUR)"
        );
        if ( $avg_7d > 0 && $last_24h > $avg_7d * 3 && $last_24h > 10 ) {
            $health[] = array(
                'type'     => 'spike',
                'severity' => 'warning',
                /* translators: 1: number of new 404 errors in 24h, 2: average 404s per day. */
                'label'    => sprintf( __( '404 spike: %1$d new errors in 24h (average: %2$.0f/day)', 'hack-the-seo' ), $last_24h, $avg_7d ),
                'desc'     => __( 'The number of 404 errors has tripled compared to normal. Check whether a migration or a change broke some links.', 'hack-the-seo' ),
                'action'   => __( 'Check the latest changes to the site.', 'hack-the-seo' ),
                'items'    => array(),
            );
        }

        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return array(
            'stats'    => $stats,
            'top_404s' => $top_404s,
            'rules'    => $rules,
            'rules_total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}hts_redirects" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- v1.1.24 : real total (the list holds 100).
            'patterns' => $patterns,
            'health'   => $health,
        );
    }

    /**
     * Quick stats for sidebar badge.
     */
    public static function get_pending_count( $internal_only = false ) {
        // Demande a chaque page de l'admin : 5 minutes de memoire, effacee par l'ecran des 404.
        $memo = get_transient( 'htsfree_404_badge' );
        if ( false !== $memo ) {
            return (int) $memo;
        }
        global $wpdb;
        $t404 = $wpdb->prefix . self::TABLE_404;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and all user values are bound via $wpdb->prepare(); the interpolated WHERE fragment comes from self::real_404_sql() with zero input. No core API exists for this table; this is a lightweight read-only sidebar count.
        // Check table exists
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = %s",
            DB_NAME, $t404
        ) );
        if ( ! $exists ) return 0;

        // v4.1.45 (round 4c) — le badge compte les VRAIES 404 (referer interne OU confirmé GSC),
        // cohérent avec la vue par défaut du dashboard (real_404_sql). Ça règle définitivement le
        // « 49 594 / 55 857 » anxiogène : le flood de scanners (accès direct sans referer, referers
        // externes spoofés, hit_count élevé) n'est PLUS compté. $internal_only devient redondant
        // (real_404_sql exige déjà is_external=0 sur la branche referer) et est ignoré.
        $where = "status IN ('new','suggested') AND " . self::real_404_sql( '' );
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE {$where}" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$where} is a hardcoded SQL fragment from self::real_404_sql() (referer/is_external/source conditions, zero input); table var is $wpdb->prefix . class constant.
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        set_transient( 'htsfree_404_badge', $count, 5 * MINUTE_IN_SECONDS );
        return $count;
    }

    /* ══════════════════════════════════════════════
     *  CRON CLEANUP
     * ══════════════════════════════════════════════ */

    /**
     * Clean up old 404 logs (keep 90 days for new, 30 days for resolved).
     */
    /** v3.6.8: Manual cleanup trigger via AJAX */
    public function ajax_run_cleanup() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) wp_send_json_error( 'Invalid nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );
        if ( function_exists( 'set_time_limit' ) ) {
            // On ne RALLONGE que si l'hote est plus serre que nous, et on ne bride
            // JAMAIS un hote sans limite : set_time_limit() FIXE le budget, il ne
            // l'ajoute pas. L'ancien appel ramenait a 120 s un hebergeur qui en
            // accordait 300, et imposait une limite la ou il n'y en avait aucune.
            // La portee reste ce seul gestionnaire AJAX, jamais le chargement de
            // page ni le boot du plugin.
            $hts_max_exec = (int) ini_get( 'max_execution_time' );
            if ( $hts_max_exec > 0 && $hts_max_exec < 120 ) {
                @set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Nettoyage du journal 404, declenche a la main par un administrateur (nonce + manage_options verifies plus haut). Silencie : certains hebergeurs desactivent la fonction.
            }
        }
        global $wpdb;
        $t = $wpdb->prefix . self::TABLE_404;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; the table name is an internal constant and there is no user input. No core API exists for this table; before/after counts must reflect the live table.
        $before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status IN ('new','suggested')" );
        $this->cron_cleanup();
        $after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status IN ('new','suggested')" );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $removed = max( 0, $before - $after );
        if ( function_exists( 'htsfree_add_log' ) ) {
            /* translators: 1: number of removed entries, 2: count before, 3: count after. */
            htsfree_add_log( sprintf( __( 'Manual 404 cleanup: %1$d removed (%2$d before, %3$d after)', 'hack-the-seo' ), $removed, $before, $after ), 'success', 'redirects' );
        }
        wp_send_json_success( array( 'message' => $removed . ' fausses 404 supprimees. ' . $after . ' vraies 404 conservees.', 'removed' => $removed ) );
    }

    /**
     * v3.64.15 Phase 1.2 — "Purge noise" : narrow, reversible-in-spirit, logged delete.
     *
     * Deletes ONLY 404-log rows that are ALL of:
     *   - hit_count = 1                          (seen exactly once)
     *   - no referer (NULL or '')                (nothing linked to it)
     *   - last_seen older than 30 days           (gave it time to recur — it didn't)
     *   - status IN ('new','suggested')          (NEVER 'redirected' / 'ignored')
     *
     * These are the AI-bot probes of hallucinated URLs / single-hit scanner junk.
     * This is the ONLY deletion this button performs and it is intentionally narrow.
     *
     * SAFETY:
     *   - Touches the 404 LOG table only — NEVER the redirect RULES table.
     *   - Skips any 404 with status 'redirected' (a rule exists) or 'ignored'.
     *   - Skips anything with a referer or more than one hit (potentially real).
     *   - Count purged is written to the activity log (hts_add_log).
     */
    public function ajax_purge_noise() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) wp_send_json_error( 'Invalid nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );
        if ( function_exists( 'set_time_limit' ) ) {
            // On ne RALLONGE que si l'hote est plus serre que nous, et on ne bride
            // JAMAIS un hote sans limite : set_time_limit() FIXE le budget, il ne
            // l'ajoute pas. L'ancien appel ramenait a 120 s un hebergeur qui en
            // accordait 300, et imposait une limite la ou il n'y en avait aucune.
            // La portee reste ce seul gestionnaire AJAX, jamais le chargement de
            // page ni le boot du plugin.
            $hts_max_exec = (int) ini_get( 'max_execution_time' );
            if ( $hts_max_exec > 0 && $hts_max_exec < 120 ) {
                @set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Purge du bruit 404, lots bornes a LIMIT 10000, declenchee a la main par un administrateur (nonce + manage_options verifies plus haut). Silencie : certains hebergeurs desactivent la fonction.
            }
        }

        global $wpdb;
        $t404 = $wpdb->prefix . self::TABLE_404;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Custom plugin 404-log table; the table name is an internal constant and all user values are bound via $wpdb->prepare(); the %d placeholder lives inside the interpolated $where fragment so the sniff cannot see it. No core API exists for this table; this is an admin-triggered maintenance purge, caching is not applicable.
        // v4.1.43 (round 4) — mode 'aggressive' (finding H) : purge EFFICACE du bruit clair sur un
        // journal gonflé par les bots, bornée et SÛRE (ne touche jamais les règles). Le mode par
        // défaut ('safe') reste STRICTEMENT identique (1 hit, sans referer, >30j).
        $mode = sanitize_key( wp_unslash( $_POST['mode'] ?? 'safe' ) );

        if ( $mode === 'aggressive' ) {
            $purged = 0;
            // (a) Bots spam nommés (UA) — SQL rapide.
            $purged += (int) $wpdb->query(
                "DELETE FROM {$t404} WHERE status IN ('new','suggested') AND (
                    user_agent LIKE '%semrush%' OR user_agent LIKE '%ahrefs%' OR user_agent LIKE '%bytespider%'
                    OR user_agent LIKE '%mj12%' OR user_agent LIKE '%dotbot%' OR user_agent LIKE '%ccbot%'
                    OR user_agent LIKE '%petalbot%' OR user_agent LIKE '%dataforseo%' OR user_agent LIKE '%zoominfobot%'
                    OR user_agent LIKE '%yandexbot%' OR user_agent LIKE '%baiduspider%' OR user_agent LIKE '%seznambot%' )"
            );
            // (b) Sondes 1-hit sans referer, SANS plancher d'âge (mode explicite agressif).
            $purged += (int) $wpdb->query(
                "DELETE FROM {$t404} WHERE status IN ('new','suggested') AND hit_count = 1 AND ( referer IS NULL OR referer = '' )"
            );
            // (c) Paths scanner (should_skip_404), par lots bornés — jamais du contenu.
            $skipped = 0;
            $rows = $wpdb->get_results( "SELECT id, url FROM {$t404} WHERE status IN ('new','suggested') LIMIT 10000", ARRAY_A );
            foreach ( $rows as $row ) {
                $path = wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'];
                if ( $this->should_skip_404( $path ) ) { $wpdb->delete( $t404, array( 'id' => (int) $row['id'] ) ); $skipped++; }
            }
            $purged += $skipped;

            // Débloquer le cap + rafraîchir les caches.
            delete_transient( 'htsfree_404_new_count' );
            delete_transient( 'htsfree_404_cap_hit' );
            delete_transient( 'htsfree_redirect_patterns_cache' );

            $remaining = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t404} WHERE status IN ('new','suggested')" );
            if ( function_exists( 'htsfree_add_log' ) ) {
                /* translators: 1: number of purged entries, 2: number remaining. */
                htsfree_add_log( sprintf( __( 'Aggressive 404 noise purge: %1$d removed (spam-UA + 1-hit probes + scanners), %2$d remaining', 'hack-the-seo' ), $purged, $remaining ), 'success', 'redirects' );
            }
            wp_send_json_success( array(
                /* translators: 1: number of fake pages removed, 2: number remaining. */
                'message'   => sprintf( __( '%1$d fake pages (bots/scanners) removed. %2$d remaining.', 'hack-the-seo' ), $purged, $remaining ),
                'purged'    => $purged,
                'remaining' => $remaining,
                'mode'      => 'aggressive',
            ) );
        }

        // ── Mode SAFE (défaut, inchangé) ──
        // Optional age override (days), clamped to a safe floor of 30 days so the
        // caller can never make this purge MORE aggressive than the documented rule.
        $days = isset( $_POST['days'] ) ? absint( $_POST['days'] ) : 30;
        if ( $days < 30 ) $days = 30;

        // Narrow WHERE — all four conditions must hold. Never targets rules.
        $where = "hit_count = 1
                  AND ( referer IS NULL OR referer = '' )
                  AND status IN ('new','suggested')
                  AND last_seen < DATE_SUB(NOW(), INTERVAL %d DAY)";

        // Count first (for the log + UI message), then delete the exact same set.
        $to_purge = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$t404} WHERE {$where}",
            $days
        ) );

        $purged = 0;
        if ( $to_purge > 0 ) {
            $purged = (int) $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$t404} WHERE {$where}",
                $days
            ) );
        }

        // Invalidate the patterns cache since the 404 set changed.
        delete_transient( 'htsfree_redirect_patterns_cache' );
        // v4.1.43 (round 4) — le compteur de cap n'est plus fiable après suppression.
        delete_transient( 'htsfree_404_new_count' );

        if ( function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log(
                sprintf( 'Purge bruit 404 : %d sondes supprimees (1 hit, sans referer, >%dj, new/suggested)', $purged, $days ),
                'success', 'redirects'
            );
        }

        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        wp_send_json_success( array(
            'message' => sprintf( '%d fausses pages (sondes de bots) supprimees.', $purged ),
            'purged'  => $purged,
            'days'    => $days,
        ) );
    }

    /** v3.6.9: Import redirects from external plugin */
    public function ajax_import_redirect_source() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) wp_send_json_error( 'Invalid nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );
        $src = sanitize_key( wp_unslash( $_POST['source'] ?? '' ) );
        if ( ! $src || ! class_exists( 'HTSFree_Migration_Wizard' ) ) wp_send_json_error( 'Invalid source' );
        if ( function_exists( 'set_time_limit' ) ) {
            // On ne RALLONGE que si l'hote est plus serre que nous, et on ne bride
            // JAMAIS un hote sans limite : set_time_limit() FIXE le budget, il ne
            // l'ajoute pas. L'ancien appel ramenait a 120 s un hebergeur qui en
            // accordait 300, et imposait une limite la ou il n'y en avait aucune.
            // La portee reste ce seul gestionnaire AJAX, jamais le chargement de
            // page ni le boot du plugin.
            $hts_max_exec = (int) ini_get( 'max_execution_time' );
            if ( $hts_max_exec > 0 && $hts_max_exec < 120 ) {
                @set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Import ponctuel des redirections d'un plugin concurrent, declenche a la main par un administrateur (nonce + manage_options verifies plus haut). Silencie : certains hebergeurs desactivent la fonction.
            }
        }
        $r = HTSFree_Migration_Wizard::import_redirections( $src );
        wp_cache_delete( 'htsfree_redirect_regex_rules', 'htsfree_redirects' );
        delete_transient( 'htsfree_redirect_regex_rules' );
        wp_send_json_success( $r );
    }

    public function cron_cleanup() {
        global $wpdb;
        $t404 = $wpdb->prefix . self::TABLE_404;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin 404-log table; the table name is an internal constant and all user values are bound via $wpdb->prepare(). No core API exists for this table; this scheduled cleanup operates on the live table.
        // Remove resolved 404s older than 30 days
        $deleted_resolved = $wpdb->query(
            "DELETE FROM {$t404} WHERE status IN ('redirected','ignored') AND last_seen < DATE_SUB(NOW(), INTERVAL 30 DAY)"
        );

        // Remove new 404s older than 90 days with < 3 hits (likely one-off probes)
        $deleted_old = $wpdb->query(
            "DELETE FROM {$t404} WHERE status = 'new' AND hit_count < 3 AND last_seen < DATE_SUB(NOW(), INTERVAL 90 DAY)"
        );

        // Remove stale "new" 404s older than 180 days (prevents table from growing indefinitely)
        $deleted_stale = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$t404} WHERE status = 'new' AND last_seen < DATE_SUB(NOW(), INTERVAL %d DAY) LIMIT 1000",
            180
        ) );

        // ── Auto-cleanup false positives: remove 404s that match filtered extensions ──
        $deleted_ext = 0;
        $pending = $wpdb->get_results(
            "SELECT id, url FROM {$t404} WHERE status IN ('new','suggested') LIMIT 5000", // v3.6.8
            ARRAY_A
        );
        foreach ( $pending as $row ) {
            $path = wp_parse_url( $row['url'], PHP_URL_PATH ) ?: $row['url'];
            if ( $this->should_skip_404( $path ) ) {
                $wpdb->delete( $t404, array( 'id' => (int) $row['id'] ) );
                $deleted_ext++;
            }
        }

        if ( $deleted_resolved || $deleted_old || $deleted_stale || $deleted_ext ) {
            if ( function_exists( 'htsfree_add_log' ) ) {
                htsfree_add_log(
 sprintf( 'Redirects cleanup: %d resolved, %d old, %d stale 180d, %d false positives removed', $deleted_resolved, $deleted_old, $deleted_stale, $deleted_ext ),
                    'info', 'redirects'
                );
            }
        }

        // ── Cron : suggestions locales pour les 404 rate-limitées en frontend ──
        // This catches all 404s where auto_suggest was skipped due to the transient lock.
        // v3.64.15 Phase 1.2 — only suggest for ACTIONABLE 404s (hit>=2 OR has referer);
        // single-hit no-referer probes stay logged but get no suggestion.
        $actionable = self::actionable_404_sql( '' );
        $unsugested = $wpdb->get_results( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$actionable*} is a hardcoded SQL fragment from self::actionable_404_sql() (hit-count/referer conditions, zero input); table vars are $wpdb->prefix . class constants.
            "SELECT id, url FROM {$t404} WHERE status = 'new' AND suggested_target IS NULL AND {$actionable} ORDER BY hit_count DESC LIMIT 20",
            ARRAY_A
        );
        $cron_suggested = 0;
        foreach ( $unsugested as $row ) {
            $this->auto_suggest_redirect( $row['url'], (int) $row['id'] );
            $cron_suggested++;
        }
        if ( $cron_suggested > 0 && function_exists( 'htsfree_add_log' ) ) {
            htsfree_add_log( sprintf( 'Cron local suggestions: %d 404s processed', $cron_suggested ), 'info', 'redirects' );
        }

        // Invalidate patterns cache after cleanup (data changed)
        delete_transient( 'htsfree_redirect_patterns_cache' );
        // v4.1.43 (round 4) — le cron a supprimé des lignes : recompter au prochain hit (cap).
        delete_transient( 'htsfree_404_new_count' );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /* ══════════════════════════════════════════════
     *  LANGUE (Polylang / WPML / URL)
     * ══════════════════════════════════════════════ */

    /**
     * Detect language from a URL path using language prefixes.
     * e.g. /fr/guide-seo/ → 'fr', /en/seo-guide/ → 'en', /guide-seo/ → null
     *
     * Contract: returns a non-empty slug ONLY when the URL carries an explicit
     * language prefix. Returns null when the language cannot be inferred from the
     * URL alone (no prefix). Callers MUST treat null as "unknown" — see the bulk
     * accept guard (v3.64.16) which refuses unknown-origin auto-accepts on
     * multilingual sites instead of letting them fall open.
     *
     * @param string $path URL path
     * @return string|null Language slug or null if no language prefix detected
     */
    private function detect_url_language( $path ) {
        // Primary: Polylang language slugs as directory prefix.
        if ( function_exists( 'pll_languages_list' ) ) {
            $lang_slugs = pll_languages_list( array( 'fields' => 'slug' ) );
            if ( ! empty( $lang_slugs ) ) {
                $segments = explode( '/', trim( $path, '/' ) );
                $first = isset( $segments[0] ) ? $segments[0] : '';
                if ( $first && in_array( $first, $lang_slugs, true ) ) {
                    return $first;
                }
            }
        }

        // Fallback: generic ISO 639-1 /xx/ prefix via HTS_Language (covers WPML
        // and URL-based multilingual setups that don't expose pll_languages_list).
        if ( class_exists( 'HTSFree_Language' ) ) {
            $code = HTSFree_Language::extract_lang_from_url( 'https://x.tld/' . ltrim( (string) $path, '/' ) );
            if ( $code !== '' ) {
                return $code;
            }
        }

        // No language prefix → unknown. NEVER guess; callers handle null conservatively.
        return null;
    }

    /**
     * Check if a post belongs to a specific language.
     *
     * Two modes:
     *  - $strict = false (default, legacy): permissive. A post with no resolvable
     *    language is allowed to match. Used by the suggestion-STORAGE path where
     *    the guard is already gated on a known $url_lang and a wrong-language miss
     *    only affects a single stored suggestion the admin will still review.
     *  - $strict = true: conservative. On a multilingual site a post whose language
     *    cannot be resolved does NOT match. Used by the BULK auto-accept guard
     *    (v3.64.16) so an unknown-language target can never be mass-redirected.
     *
     * Uses HTS_Language (Polylang/WPML/url) when available, falling back to the
     * Polylang API for backward compatibility.
     *
     * @param int    $post_id Post ID
     * @param string $lang    Language slug (e.g. 'fr', 'en')
     * @param bool   $strict  Treat unresolved post language as non-matching.
     * @return bool
     */
    private function post_matches_language( $post_id, $lang, $strict = false ) {
        $post_lang = '';
        if ( class_exists( 'HTSFree_Language' ) ) {
            $post_lang = HTSFree_Language::get_post_language( (int) $post_id );
        } elseif ( function_exists( 'pll_get_post_language' ) ) {
            $post_lang = (string) pll_get_post_language( (int) $post_id, 'slug' );
        } else {
            return true; // No multilingual layer at all = always match.
        }

        $post_lang = strtolower( trim( (string) $post_lang ) );
        if ( $post_lang === '' ) {
            // Unresolved post language. Strict callers (bulk) must refuse; legacy
            // callers keep the permissive behaviour to avoid changing the
            // suggestion-storage flow on single-language installs.
            return $strict ? false : true;
        }

        return $post_lang === strtolower( (string) $lang );
    }

    /**
     * Is the site multilingual? (Polylang / WPML / url-based via HTS_Language.)
     *
     * @return bool
     */
    private function is_multilingual_site() {
        if ( class_exists( 'HTSFree_Language' ) ) {
            return (bool) HTSFree_Language::is_multilingual();
        }
        // Minimal Polylang fallback if the helper class is unavailable.
        if ( function_exists( 'pll_languages_list' ) ) {
            $slugs = pll_languages_list( array( 'fields' => 'slug' ) );
            return is_array( $slugs ) && count( $slugs ) > 1;
        }
        return false;
    }

    /**
     * Cross-language guard for BULK auto-accept of local redirect suggestions.
     * (v3.64.16) — closes the same "filter falls open" confounder fixed in the
     * cannibalization module: when a 404 URL has no /xx/ language prefix the
     * origin language is UNKNOWN, and the suggestion engine's truthy-gated guard
     * ($url_lang && ...) was skipped entirely — so a FR-origin 404 could be
     * mass-redirected (301) to an EN target.
     *
     * Policy (only enforced on multilingual sites — single-language installs are
     * unaffected and always return true):
     *   1. Resolve the origin language from the 404 URL prefix.
     *   2. Resolve the target language from the post (strict: unknown = no match).
     *   3. UNKNOWN origin language → REFUSE (conservative). A bulk accept must not
     *      auto-create a 301 from an unknown-language source. The admin can still
     *      accept it one-by-one via accept_suggestion (which only warns).
     *   4. Known origin language that differs from the target → REFUSE.
     *
     * @param string $source_url Raw 404 URL (or path).
     * @param int    $target_id  Suggested target post ID.
     * @param string &$reason     Filled with a short skip reason for logging.
     * @return bool  true = safe to auto-redirect; false = skip this item.
     */
    private function bulk_redirect_language_ok( $source_url, $target_id, &$reason = '' ) {
        if ( ! $this->is_multilingual_site() ) {
            return true; // single-language site: nothing to filter.
        }

        $path        = wp_parse_url( $source_url, PHP_URL_PATH ) ?: $source_url;
        $origin_lang = $this->detect_url_language( $path );

        if ( $origin_lang === null || $origin_lang === '' ) {
            // Rule 3: unknown origin language on a multilingual site → require manual.
            $reason = 'unknown 404 language (no /xx/ prefix): manual accept required';
            return false;
        }

        // Rule 4: strict target-language check (unresolved target also fails here).
        if ( ! $this->post_matches_language( (int) $target_id, $origin_lang, true ) ) {
            $reason = sprintf( 'target language ≠ 404 language (%s)', strtoupper( $origin_lang ) );
            return false;
        }

        return true;
    }

    /* ══════════════════════════════════════════════
     *  PAGE SEARCH (Autocomplete for redirect target)
     * ══════════════════════════════════════════════ */

    /**
     * Search published pages by title/slug for autocomplete.
     * Returns up to 8 results matching the query.
     */
    public function ajax_search_pages() {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? $_REQUEST['nonce'] ?? '' ) ), 'htsfree_admin_nonce' ) ) { wp_send_json_error( __( 'Session expired — reload the page (F5)', 'hack-the-seo' ) ); }
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Permission denied' );

        $q = sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) );
        if ( strlen( $q ) < 2 ) wp_send_json_success( array() );

        global $wpdb;
        $like = '%' . $wpdb->esc_like( $q ) . '%';
        $pt_types     = htsfree_seo_post_types_list();
        $placeholders = implode( ',', array_fill( 0, count( $pt_types ), '%s' ) );
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom dynamic IN() list built from a %s placeholder array (array_fill on internal post-type constants) and merged into the replacements passed to $wpdb->prepare(); the sniff cannot count placeholders hidden inside the interpolated $placeholders fragment.
        $results = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only autocomplete on core wp_posts; the IN() list is built from %s placeholders (array_fill on post types) and every value is bound via $wpdb->prepare(). Admin-only typeahead; per-keystroke results are not cached.
            "SELECT ID, post_title, post_name FROM {$wpdb->posts}
             WHERE post_status = 'publish'
               AND post_type IN ({$placeholders})
               AND (post_title LIKE %s OR post_name LIKE %s)
             ORDER BY 
               CASE WHEN post_title LIKE %s THEN 0 ELSE 1 END,
               post_date DESC
             LIMIT 8",
            array_merge( $pt_types, array( $like, $like, $like ) )
        ), ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $pages = array();
        foreach ( $results as $r ) {
            $permalink = get_permalink( (int) $r['ID'] );
            $path = wp_parse_url( $permalink, PHP_URL_PATH ) ?: '/' . $r['post_name'] . '/';
            $pages[] = array(
                'id'    => (int) $r['ID'],
                'title' => $r['post_title'],
                'url'   => $path,
            );
        }

        wp_send_json_success( $pages );
    }
}

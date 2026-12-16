<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Abilities — surface MCP en LECTURE SEULE du plugin gratuit
 *
 * Déclare 12 abilities via l'Abilities API du cœur (WordPress 6.9+). Aucune
 * écriture : apply, rollback, cocons et génération restent dans l'extension
 * payante. La ligne « MCP server » de la page Go Pro devient read-only / full.
 *
 * ⚠️ AUCUNE REQUÊTE SORTANTE. C'est l'agent qui appelle le site ; le site
 * n'appelle personne. La promesse « 100% local, aucun compte » reste vraie.
 *
 * Enregistrement conditionnel (FR-2bis) : le gratuit exige WP 5.9, l'Abilities
 * API n'arrive qu'en 6.9. Sous 6.9 cette classe ne déclare RIEN et rien ne
 * casse — motif repris d'AIOSEO, en production sur 2 M de sites.
 *
 * Les abilities seules ne servent pas MCP : le cœur n'embarque pas de serveur.
 * Elles deviennent joignables dès qu'une extension MCP est présente sur le
 * site (mcp-adapter, Royal MCP, Easy MCP AI — toutes les découvrent seules).
 *
 * @since 1.1.0
 */

class HTSFree_Abilities {

	/** Préfixe de toutes nos abilities. */
	const NS = 'hack-the-seo';

	/**
	 * LISTE BLANCHE — les identifiants exposés au serveur MCP.
	 *
	 * ⚠️ Nommée une par une, JAMAIS calculée par un filtre. Un filtre sur un
	 * drapeau « écriture » dépendrait d'un contrat qu'on n'a pas vérifié ; une
	 * liste en dur ne peut pas dériver toute seule. Ajouter une ability ici est
	 * une décision, pas un effet de bord.
	 *
	 * @return string[]
	 */
	public static function exposed_ability_ids() {
		return array(
			self::NS . '/ai-bots-summary',
			self::NS . '/ai-bots-by-page',
			self::NS . '/ai-bots-timeline',
			self::NS . '/page-geo-score',
			self::NS . '/page-scores',
			self::NS . '/site-global-score',
			self::NS . '/cannibalization-pairs',
			self::NS . '/redirects-list',
			self::NS . '/notfound-log',
			self::NS . '/llmstxt-get',
			self::NS . '/page-markdown',
			self::NS . '/site-health',
			// v1.1.24 : titres et descriptions a revoir (lecture seule).
			self::NS . '/titles-to-review',
		);
	}

	/**
	 * La capacité WordPress exigée par une ability.
	 *
	 * ⚠️ Source unique : l'écran des capacités la LIT ici plutôt que de tenir sa
	 * propre liste. Une seconde liste dériverait de celle-ci sans prévenir, et
	 * l'écran finirait par annoncer une permission qui n'est plus la vraie.
	 *
	 * @param string $id Identifiant complet de l'ability.
	 * @return string 'manage_options' ou 'edit_posts'.
	 */
	public static function capability_for( $id ) {
		/*
		 * La regle posee au depart : manage_options pour tout ce qui est journal
		 * ou vue d'ensemble du site, edit_posts UNIQUEMENT pour les scores d'UNE
		 * page. Deux abilities y contrevenaient en retombant sur edit_posts —
		 * donc lisibles par un simple contributeur :
		 *   site-global-score      : la distribution des scores de TOUT le site
		 *   cannibalization-pairs  : le rapport des pages qui se concurrencent
		 * Ni l'une ni l'autre ne parle d'une page en particulier.
		 */
		$site = array(
			self::NS . '/ai-bots-summary',
			self::NS . '/ai-bots-by-page',
			self::NS . '/ai-bots-timeline',
			self::NS . '/redirects-list',
			self::NS . '/notfound-log',
			self::NS . '/site-health',
			self::NS . '/site-global-score',
			self::NS . '/cannibalization-pairs',
			self::NS . '/titles-to-review',
		);
		return in_array( (string) $id, $site, true ) ? 'manage_options' : 'edit_posts';
	}

	/** Fenêtre par défaut, en jours, pour les passages de robots. */
	const DEFAULT_DAYS = 30;

	/**
	 * ⚠️ PLANCHER DE BASE — ne pas retirer.
	 *
	 * Sous ce nombre de passages sur la période de référence, une variation en
	 * pourcentage n'est que du bruit de Poisson (l'écart-type vaut la racine de
	 * la base : sur 3, il vaut ±2). Le payant rend « +467 % » sur une base de 3
	 * (bug déposé le 02/09, ability ai_bot_visits). Un agent restitue ce chiffre
	 * comme un fait à l'utilisateur : on fabrique une conclusion fausse et on la
	 * livre avec assurance. Sur une installation neuve — le cas de la quasi-
	 * totalité du parc gratuit — la base vaut 0, 1 ou 2.
	 */
	const BASE_MINIMALE = 15;

	/**
	 * Accroche l'enregistrement. Sans effet sous WordPress 6.9.
	 */
	public function init() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/* ----------------------------------------------------------------------
	 * Permissions — adossées à un utilisateur WordPress, jamais à un jeton.
	 * -------------------------------------------------------------------- */

	/**
	 * Journaux et réglages : donnée de SITE, pas de contenu.
	 *
	 * @return bool
	 */
	public function can_read_site_data() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Scores et analyses d'un contenu.
	 *
	 * @return bool
	 */
	public function can_read_post_data() {
		return current_user_can( 'edit_posts' );
	}

	/* ----------------------------------------------------------------------
	 * Métadonnées communes.
	 * -------------------------------------------------------------------- */

	/**
	 * Annotation de lecture seule + exposition MCP.
	 *
	 * @return array
	 */
	private function readonly_meta() {
		return array(
			'annotations'  => array( 'readonly' => true ),
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
		);
	}

	/**
	 * Schéma d'entrée permissif pour les abilities sans argument.
	 *
	 * ⚠️ Sans schéma d'entrée, l'Abilities API rejette TOUTE entrée fournie
	 * avec `ability_missing_input_schema` — y compris le tableau vide que les
	 * clients MCP et WP-CLI passent pour un appel sans argument.
	 *
	 * @return array
	 */
	private function no_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => new stdClass(),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * Schéma d'entrée « un identifiant de contenu ».
	 *
	 * @return array
	 */
	private function post_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'postId' => array(
					'type'        => 'integer',
					'description' => __( 'Numeric ID of the post or page.', 'hack-the-seo' ),
				),
			),
			'required'             => array( 'postId' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Schéma d'entrée « une fenêtre en jours ».
	 *
	 * @return array
	 */
	private function days_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'days' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => 365,
					'default'     => self::DEFAULT_DAYS,
					'description' => __( 'Size of the observation window, in days.', 'hack-the-seo' ),
				),
			),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/* ----------------------------------------------------------------------
	 * Déclaration.
	 * -------------------------------------------------------------------- */

	/**
	 * Deux catégories : la donnée de site, et l'analyse de contenu.
	 */
	public function register_categories() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		htsfree_wp_recent(
			'wp_register_ability_category',
			self::NS . '-crawl',
			array(
				'label'       => __( 'Hack The SEO — AI crawlers', 'hack-the-seo' ),
				'description' => __( 'How AI and SEO robots actually crawled this site.', 'hack-the-seo' ),
			)
		);
		htsfree_wp_recent(
			'wp_register_ability_category',
			self::NS . '-analysis',
			array(
				'label'       => __( 'Hack The SEO — SEO analysis', 'hack-the-seo' ),
				'description' => __( 'Locally computed SEO scores and site diagnostics.', 'hack-the-seo' ),
			)
		);
	}

	/**
	 * Les 12. Toutes en lecture seule.
	 */
	public function register_abilities() {
		$crawl    = self::NS . '-crawl';
		$analysis = self::NS . '-analysis';

		/* --- Passages de robots (3) — donnée de site --------------------- */

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/ai-bots-summary',
			array(
				'label'               => __( 'AI crawler summary', 'hack-the-seo' ),
				'description'         => __( 'Number of AI and SEO crawler hits over a window, broken down by robot. Aggregated counts only.', 'hack-the-seo' ),
				'category'            => $crawl,
				'input_schema'        => $this->days_input_schema(),
				'execute_callback'    => array( $this, 'exec_ai_bots_summary' ),
				'permission_callback' => array( $this, 'can_read_site_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/ai-bots-by-page',
			array(
				'label'               => __( 'AI crawler hits per page', 'hack-the-seo' ),
				'description'         => __( 'AI crawler coverage per page: the most crawled URLs, and — more useful — the published pages no AI crawler has fetched at all during the window.', 'hack-the-seo' ),
				'category'            => $crawl,
				'input_schema'        => $this->days_input_schema(),
				'execute_callback'    => array( $this, 'exec_ai_bots_by_page' ),
				'permission_callback' => array( $this, 'can_read_site_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/ai-bots-timeline',
			array(
				'label'               => __( 'AI crawler daily timeline', 'hack-the-seo' ),
				'description'         => __( 'Daily count of AI crawler hits. Days before the first observation are omitted, never zero-filled.', 'hack-the-seo' ),
				'category'            => $crawl,
				'input_schema'        => $this->days_input_schema(),
				'execute_callback'    => array( $this, 'exec_ai_bots_timeline' ),
				'permission_callback' => array( $this, 'can_read_site_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		/* --- Scores (4) — analyse de contenu ----------------------------- */

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/page-geo-score',
			array(
				'label'               => __( 'GEO score for a page', 'hack-the-seo' ),
				'description'         => __( 'Generative Engine Optimization score for one post or page.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->post_input_schema(),
				'execute_callback'    => array( $this, 'exec_page_geo_score' ),
				'permission_callback' => array( $this, 'can_read_post_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/page-scores',
			array(
				'label'               => __( 'On-page and meta scores for a page', 'hack-the-seo' ),
				'description'         => __( 'Locally computed on-page SEO score and title/meta-description score for one post or page, with their issues.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->post_input_schema(),
				'execute_callback'    => array( $this, 'exec_page_scores' ),
				'permission_callback' => array( $this, 'can_read_post_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/site-global-score',
			array(
				'label'               => __( 'Site-wide global score', 'hack-the-seo' ),
				'description'         => __( 'Distribution of the composite SEO score across the site, plus the worst-scoring content.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->no_input_schema(),
				'execute_callback'    => array( $this, 'exec_site_global_score' ),
				'permission_callback' => array( $this, 'can_read_site_data' ), // v1.1.18 : aligne sur capability_for().
				'meta'                => $this->readonly_meta(),
			)
		);

		/* --- Structure (3) ----------------------------------------------- */

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/cannibalization-pairs',
			array(
				'label'               => __( 'Keyword cannibalization pairs', 'hack-the-seo' ),
				'description'         => __( 'Pairs of pages competing on the same query, with a severity score.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->no_input_schema(),
				'execute_callback'    => array( $this, 'exec_cannibalization_pairs' ),
				'permission_callback' => array( $this, 'can_read_site_data' ), // v1.1.18 : aligne sur capability_for().
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/redirects-list',
			array(
				'label'               => __( 'Redirect rules', 'hack-the-seo' ),
				'description'         => __( 'The redirect rules configured on this site.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->no_input_schema(),
				'execute_callback'    => array( $this, 'exec_redirects_list' ),
				'permission_callback' => array( $this, 'can_read_site_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/notfound-log',
			array(
				'label'               => __( '404 log', 'hack-the-seo' ),
				'description'         => __( 'URLs that returned 404, with a hit count. Aggregated: no visitor data is returned.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->no_input_schema(),
				'execute_callback'    => array( $this, 'exec_notfound_log' ),
				'permission_callback' => array( $this, 'can_read_site_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		/* --- Fichiers pour agents (2) + santé (1) ------------------------ */

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/llmstxt-get',
			array(
				'label'               => __( 'llms.txt content', 'hack-the-seo' ),
				'description'         => __( 'The llms.txt this site serves to AI agents.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->no_input_schema(),
				'execute_callback'    => array( $this, 'exec_llmstxt_get' ),
				'permission_callback' => array( $this, 'can_read_post_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/page-markdown',
			array(
				'label'               => __( 'Markdown version of a page', 'hack-the-seo' ),
				'description'         => __( 'The Markdown rendering of one published post or page, as served to AI agents.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->post_input_schema(),
				'execute_callback'    => array( $this, 'exec_page_markdown' ),
				'permission_callback' => array( $this, 'can_read_post_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/site-health',
			array(
				'label'               => __( 'Plugin health check', 'hack-the-seo' ),
				'description'         => __( 'Result of the LAST local SEO health check: what is configured, what is missing. Reports the stored result; it does not re-run the tests.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->no_input_schema(),
				'execute_callback'    => array( $this, 'exec_site_health' ),
				'permission_callback' => array( $this, 'can_read_site_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		htsfree_wp_recent(
			'wp_register_ability',
			self::NS . '/titles-to-review',
			array(
				'label'               => __( 'Titles and descriptions to review', 'hack-the-seo' ),
				'description'         => __( 'Published pages whose Google title or meta description can win more clicks, most useful first: each with its current title and description, the problems found, and the imported Search Console figures when the administrator added them (views, clicks, position, main search). Read only.', 'hack-the-seo' ),
				'category'            => $analysis,
				'input_schema'        => $this->no_input_schema(),
				'execute_callback'    => array( $this, 'exec_titles_to_review' ),
				'permission_callback' => array( $this, 'can_read_site_data' ),
				'meta'                => $this->readonly_meta(),
			)
		);
	}

	/**
	 * v1.1.24 — titres et descriptions a revoir (50 premieres pages).
	 *
	 * @return array|WP_Error
	 */
	public function exec_titles_to_review() {
		if ( ! class_exists( 'HTSFree_Search_Data' ) ) {
			return new WP_Error( 'hts_module_missing', __( 'This module is not available.', 'hack-the-seo' ) );
		}
		$list    = HTSFree_Search_Data::review_list( true );
		$summary = HTSFree_Search_Data::summary();
		$pages   = array();
		foreach ( array_slice( $list['items'], 0, 50 ) as $it ) {
			$pages[] = array(
				'post_id'     => (int) $it['post_id'],
				'url'         => $it['url'],
				'title'       => $it['title'],
				'description' => $it['desc'],
				'problems'    => wp_list_pluck( $it['issues'], 'text' ),
				'impressions' => (int) $it['impressions'],
				'clicks'      => (int) $it['clicks'],
				'position'    => (float) $it['position'],
				'main_search' => $it['query'],
			);
		}
		return array(
			'checked'              => (int) $list['scanned'],
			'to_review'            => count( $list['items'] ),
			'returned'             => count( $pages ),
			'search_console_data'  => ! empty( $summary['imported_at'] ) ? gmdate( 'Y-m-d', (int) $summary['imported_at'] ) : null,
			'pages'                => $pages,
		);
	}

	/* ----------------------------------------------------------------------
	 * Exécutions — passages de robots.
	 *
	 * ⚠️ RÈGLE ABSOLUE : ces trois abilities agrègent. La table `hts_crawls`
	 * porte `user_agent VARCHAR(500)` et `hts_404_log` porte `referer` et
	 * `user_agent` — donnée de visiteurs réels. AUCUNE de ces colonnes ne doit
	 * apparaître dans un retour : ce serait exfiltrer de la donnée personnelle
	 * par une porte MCP. On ne sélectionne QUE des comptes et des libellés.
	 * -------------------------------------------------------------------- */

	/**
	 * Nom de la table des passages de robots.
	 *
	 * @return string
	 */
	private function crawl_table() {
		global $wpdb;
		return $wpdb->prefix . 'hts_crawls';
	}

	/**
	 * Vrai si la table des passages existe.
	 *
	 * @return bool
	 */
	private function has_crawl_table() {
		global $wpdb;
		$t = $this->crawl_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
	}

	/**
	 * Fenêtre demandée, bornée.
	 *
	 * @param mixed $input Entrée de l'ability.
	 * @return int
	 */
	private function days_from( $input ) {
		$days = is_array( $input ) && isset( $input['days'] ) ? (int) $input['days'] : self::DEFAULT_DAYS;
		return max( 1, min( 365, $days ) );
	}

	/**
	 * Variation entre deux fenêtres de 7 jours, QUALIFIÉE.
	 *
	 * Ne rend jamais un pourcentage nu : sous le plancher, le pourcentage est
	 * du bruit, et une base à zéro rendrait « 0 % » là où l'activité est
	 * précisément nouvelle. On rend un état que l'agent peut restituer sans
	 * inventer. Voir BASE_MINIMALE.
	 *
	 * @param int $last7 Passages sur les 7 derniers jours.
	 * @param int $prev7 Passages sur les 7 jours précédents.
	 * @return array
	 */
	private function qualified_trend( $last7, $prev7 ) {
		$last7 = (int) $last7;
		$prev7 = (int) $prev7;

		$base = array(
			'window'       => '7d_vs_previous_7d',
			'last_7_days'  => $last7,
			'prior_7_days' => $prev7,
		);

		if ( 0 === $prev7 && $last7 > 0 ) {
			return array_merge(
				$base,
				array(
					'state'   => 'new',
					'percent' => null,
					'note'    => __( 'No crawls in the prior window: this is new activity, not a percentage change.', 'hack-the-seo' ),
				)
			);
		}

		if ( $prev7 < self::BASE_MINIMALE ) {
			return array_merge(
				$base,
				array(
					'state'   => 'baseline_too_low',
					'percent' => null,
					/* translators: %d: minimum number of hits required. */
					'note'    => sprintf( __( 'The prior window holds %1$d hits, below the %2$d needed for a percentage to mean anything. Report the raw counts, not a trend.', 'hack-the-seo' ), $prev7, self::BASE_MINIMALE ),
				)
			);
		}

		return array_merge(
			$base,
			array(
				'state'   => 'measured',
				'percent' => (int) round( ( $last7 - $prev7 ) / $prev7 * 100 ),
				'note'    => '',
			)
		);
	}

	/**
	 * Passages par robot sur la fenêtre, plus la variation qualifiée.
	 *
	 * @param mixed $input Entrée.
	 * @return array|WP_Error
	 */
	public function exec_ai_bots_summary( $input = array() ) {
		global $wpdb;
		if ( ! $this->has_crawl_table() ) {
			return $this->no_crawl_data();
		}
		$days   = $this->days_from( $input );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT bot_source, bot_category, COUNT(*) AS hits
				 FROM {$wpdb->prefix}hts_crawls WHERE crawled_at >= %s
				 GROUP BY bot_source, bot_category
				 ORDER BY hits DESC LIMIT 50",
				$cutoff
			)
		);

		$c7  = gmdate( 'Y-m-d H:i:s', time() - ( 7 * DAY_IN_SECONDS ) );
		$c14 = gmdate( 'Y-m-d H:i:s', time() - ( 14 * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$last7 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}hts_crawls WHERE bot_category = 'ai' AND crawled_at >= %s", $c7 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$prev7 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}hts_crawls WHERE bot_category = 'ai' AND crawled_at >= %s AND crawled_at < %s", $c14, $c7 ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$by_bot  = array();
		$total_ai = 0;
		$total_seo = 0;
		foreach ( (array) $rows as $r ) {
			$hits = (int) $r->hits;
			$by_bot[] = array(
				'bot'      => (string) $r->bot_source,
				'category' => (string) $r->bot_category,
				'hits'     => $hits,
			);
			if ( 'ai' === $r->bot_category ) {
				$total_ai += $hits;
			} else {
				$total_seo += $hits;
			}
		}

		/*
		 * VENTILATION PAR MÉTIER. Un total de passages IA additionne des robots qui
		 * n'ont pas le même métier : entraîner un modèle, alimenter un index, ou aller
		 * chercher la page MAINTENANT parce qu'un humain vient de poser une question.
		 * Seul le dernier peut produire une citation qu'un visiteur voit. Mesuré le
		 * 09/09/2026 sur deux sites sans rapport : les métiers qui ne répondent à
		 * personne pesaient environ neuf dixièmes du total. Rendre le seul total laisse
		 * un agent conclure « votre visibilité IA vaut 5 583 » et le dire à l'utilisateur
		 * comme un fait.
		 *
		 * La ventilation porte sur l'AGENT UTILISATEUR, jamais sur bot_source : un bucket
		 * bot_source vaut pour un fournisseur, et « chatgpt » réunit GPTBot (entraînement),
		 * ChatGPT-User (réponse) et OAI-SearchBot (index). Voir ua_purpose().
		 *
		 * total_ai_hits et by_bot ne changent pas.
		 */
		$par_metier = null;
		if ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'ventile_par_metier' ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ua_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_agent, COUNT(*) AS hits
					 FROM {$wpdb->prefix}hts_crawls WHERE bot_category = 'ai' AND crawled_at >= %s
					 GROUP BY user_agent ORDER BY hits DESC LIMIT 1000",
					$cutoff
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$par_ua = array();
			foreach ( (array) $ua_rows as $u ) {
				$par_ua[ (string) $u->user_agent ] = (int) $u->hits;
			}
			$par_metier = HTSFree_Impact_Tracker::ventile_par_metier( $par_ua );
		}

		$out = array(
			'period_days'      => $days,
			'total_ai_hits'    => $total_ai,
			'total_seo_hits'   => $total_seo,
			'by_bot'           => $by_bot,
			'trend'            => $this->qualified_trend( $last7, $prev7 ),
		);

		if ( is_array( $par_metier ) ) {
			$out['by_purpose']            = $par_metier['by_purpose'];
			$out['by_purpose_classified'] = $par_metier['classified'];
			// Les passages dont l'agent est inconnu ou absent ne sont rangés dans aucun
			// métier, et les parts portent sur by_purpose_classified, pas sur le total.
			$out['by_purpose_unknown']    = $par_metier['unknown'];
			$out['by_purpose_survey']     = HTSFree_Impact_Tracker::BOT_PURPOSE_SURVEY;
			$out['by_purpose_note']       = __( 'Real purpose of each robot, derived from its user agent. user_fetch means the page was fetched to answer someone right now, the only purpose that can produce a citation a visitor sees; search feeds an index queried at answer time; training collects a corpus to train a model; preview is link unfurling, not an AI signal. Shares are computed on by_purpose_classified, not on total_ai_hits: by_purpose_unknown counts hits whose user agent is unknown or missing.', 'hack-the-seo' );
		}

		return $out;
	}

	/**
	 * Les pages les plus parcourues sur la fenêtre.
	 *
	 * @param mixed $input Entrée.
	 * @return array|WP_Error
	 */
	public function exec_ai_bots_by_page( $input = array() ) {
		global $wpdb;
		if ( ! $this->has_crawl_table() ) {
			return $this->no_crawl_data();
		}
		$days   = $this->days_from( $input );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		/*
		 * ⚠️ LA JOINTURE N'EST PAS DECORATIVE — c'est la garde anti-exfiltration.
		 *
		 * Sans elle, cette requete sortait des post_id BRUTS de la table de
		 * passages, et la boucle plus bas appelait get_the_title() dessus. Or un
		 * contenu publie puis repasse en brouillon, mis en prive, ou protege par
		 * mot de passe GARDE ses lignes de passage : son titre ressortait donc
		 * ici, alors que la promesse du produit est qu'aucune ability ne rend de
		 * contenu non publie. La moitie never_crawled filtrait, celle-ci non.
		 *
		 * On filtre sur le STATUT et le MOT DE PASSE, mais volontairement PAS sur
		 * post_type : never_crawled se limite a post/page parce qu'il propose une
		 * liste de travail editoriale, tandis qu'ici restreindre le type ferait
		 * disparaitre du rapport une fiche produit reellement parcourue.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.post_id, COUNT(*) AS hits
				 FROM {$wpdb->prefix}hts_crawls c
				 INNER JOIN {$wpdb->posts} p ON p.ID = c.post_id
				 WHERE c.bot_category = 'ai' AND c.crawled_at >= %s AND c.post_id > 0
				   AND p.post_status = 'publish'
				   AND p.post_password = ''
				 GROUP BY c.post_id ORDER BY hits DESC LIMIT 25",
				$cutoff
			)
		);

		$pages = array();
		foreach ( (array) $rows as $r ) {
			$pid = (int) $r->post_id;
			$pages[] = array(
				'post_id' => $pid,
				'title'   => (string) get_the_title( $pid ),
				'url'     => (string) get_permalink( $pid ),
				'hits'    => (int) $r->hits,
			);
		}

		/*
		 * ⚠️ LA VALEUR EST DANS LE MANQUE, PAS DANS LE SOMMET.
		 *
		 * « Mes pages les plus parcourues » est une metrique de vanite : elle
		 * confirme ce qu'on sait deja. La question qui se traduit en action est
		 * l'inverse — QUELLES PAGES PUBLIEES AUCUN ROBOT D'IA N'A JAMAIS VUES ?
		 * C'est une liste de trous, donc une liste de travail. Aucune autre
		 * extension SEO gratuite ne sait repondre a ca.
		 */
		$jamais = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows_vides = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_date
				 FROM {$wpdb->posts} p
				 WHERE p.post_status = 'publish'
				   AND p.post_type IN ( 'post', 'page' )
				   AND p.post_password = ''
				   AND NOT EXISTS (
					   SELECT 1 FROM {$wpdb->prefix}hts_crawls c
					   WHERE c.post_id = p.ID AND c.bot_category = 'ai' AND c.crawled_at >= %s
				   )
				 ORDER BY p.post_date DESC
				 LIMIT 25",
				$cutoff
			)
		);
		foreach ( (array) $rows_vides as $r ) {
			$jamais[] = array(
				'post_id'   => (int) $r->ID,
				'title'     => (string) $r->post_title,
				'url'       => (string) get_permalink( (int) $r->ID ),
				'published' => (string) $r->post_date,
			);
		}

		return array(
			'period_days'   => $days,
			'most_crawled'  => $pages,
			'never_crawled' => $jamais,
			'note'          => __( 'never_crawled lists published content that no AI crawler fetched during the window. That is the actionable list: these pages cannot be cited by an AI assistant that has never read them.', 'hack-the-seo' ),
		);
	}

	/**
	 * Série quotidienne des passages de robots IA.
	 *
	 * Les jours antérieurs à la première observation sont OMIS, jamais remplis
	 * de zéros : « pas de mesure » ne doit pas se lire « pas de robot ».
	 *
	 * @param mixed $input Entrée.
	 * @return array|WP_Error
	 */
	public function exec_ai_bots_timeline( $input = array() ) {
		global $wpdb;
		if ( ! $this->has_crawl_table() ) {
			return $this->no_crawl_data();
		}
		$days   = $this->days_from( $input );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(crawled_at) AS day, COUNT(*) AS hits FROM {$wpdb->prefix}hts_crawls
				 WHERE bot_category = 'ai' AND crawled_at >= %s
				 GROUP BY DATE(crawled_at) ORDER BY day ASC LIMIT 366",
				$cutoff
			)
		);
		// Première observation TOUTES catégories : c'est le début de la MESURE,
		// pas du trafic IA. Prendre le premier passage « ai » ferait commencer
		// la couverture au premier robot vu, et masquerait les jours où l'on
		// mesurait sans en voir aucun — qui sont une information.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$first = (string) $wpdb->get_var( "SELECT DATE(MIN(crawled_at)) FROM {$wpdb->prefix}hts_crawls" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$seen = array();
		foreach ( (array) $rows as $r ) {
			$seen[ (string) $r->day ] = (int) $r->hits;
		}

		$series = array();
		$start  = max( strtotime( gmdate( 'Y-m-d', time() - ( $days * DAY_IN_SECONDS ) ) ), $first ? strtotime( $first ) : 0 );
		$end    = strtotime( gmdate( 'Y-m-d' ) );
		for ( $t = $start; $t <= $end; $t += DAY_IN_SECONDS ) {
			$d = gmdate( 'Y-m-d', $t );
			$series[] = array(
				'date' => $d,
				'hits' => isset( $seen[ $d ] ) ? $seen[ $d ] : 0,
			);
		}

		return array(
			'period_days'       => $days,
			'first_observation' => $first ? $first : null,
			'note'              => __( 'Days before the first observation are omitted, not zero-filled: absence of measurement is not absence of crawling.', 'hack-the-seo' ),
			'series'            => $series,
		);
	}

	/**
	 * Retour commun quand le suivi n'a jamais tourné.
	 *
	 * @return array
	 */
	private function no_crawl_data() {
		return array(
			'state' => 'no_data',
			'note'  => __( 'The Impact Tracker table does not exist yet: no crawl has been recorded on this site.', 'hack-the-seo' ),
		);
	}

	/* ----------------------------------------------------------------------
	 * Exécutions — scores.
	 * -------------------------------------------------------------------- */

	/**
	 * Valide un identifiant de contenu et rend l'objet.
	 *
	 * @param mixed  $input Entrée.
	 * @param string $cap   Capacité exigée sur CE contenu (meta-capacité WordPress).
	 * @return WP_Post|WP_Error
	 */
	private function post_from( $input, $cap = 'edit_post' ) {
		$pid  = is_array( $input ) && isset( $input['postId'] ) ? (int) $input['postId'] : 0;
		$post = $pid > 0 ? get_post( $pid ) : null;
		// v1.1.18 : edit_posts ouvre l'ability, mais chaque contenu se controle a part :
		// un contributeur ne lit pas le brouillon d'un autre auteur. Meme reponse qu'un
		// ID inconnu, pour ne pas reveler qu'un contenu existe.
		if ( ! $post || ! current_user_can( $cap, $post->ID ) ) {
			return new WP_Error( 'hts_post_not_found', __( 'No post or page with that ID.', 'hack-the-seo' ), array( 'status' => 404 ) );
		}
		return $post;
	}

	/**
	 * Score GEO d'une page.
	 *
	 * 1.1.22 : l'outil lisait la meta _hts_geo_score, que le gratuit n'ecrit
	 * jamais (seul le plugin payant la pose, avec son propre calcul) : il
	 * repondait « pas encore de score » sur toutes les pages et renvoyait vers
	 * un panneau qui ne la remplissait pas. Le score est maintenant calcule a la
	 * volee par les controles GEO du panneau SEO (le meme chiffre que le
	 * panneau affiche), en lecture seule : rien n'est ecrit, et la meta du
	 * payant n'est jamais touchee.
	 *
	 * @param mixed $input Entrée.
	 * @return array|WP_Error
	 */
	public function exec_page_geo_score( $input = array() ) {
		$post = $this->post_from( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$out = array(
			'post_id' => (int) $post->ID,
			'title'   => (string) get_the_title( $post ),
			'score'   => null,
			'state'   => 'not_available',
			'note'    => '',
		);
		if ( ! class_exists( 'HTSFree_SEO_Panel' ) ) {
			$out['note'] = __( 'The GEO score is not available: the SEO analysis module is not loaded on this site.', 'hack-the-seo' );
			return $out;
		}
		$analysis = ( new HTSFree_SEO_Panel() )->run_checks( $post->ID );
		if ( ! empty( $analysis['exempt'] ) || ! isset( $analysis['geo_score'] ) ) {
			$out['note'] = __( 'The GEO score is not available for this page: the free plugin does not score WooCommerce product pages, because their text comes from WooCommerce and not from the editor.', 'hack-the-seo' );
			return $out;
		}
		$out['score'] = (int) $analysis['geo_score'];
		$out['state'] = 'computed';
		$out['note']  = __( 'Computed now from the GEO checks of the SEO panel, out of 100. Open the page in the editor to see each check and what to fix.', 'hack-the-seo' );
		return $out;
	}

	/**
	 * Scores on-page et meta d'une page, en un seul appel.
	 *
	 * @param mixed $input Entrée.
	 * @return array|WP_Error
	 */
	public function exec_page_scores( $input = array() ) {
		$post = $this->post_from( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$out = array(
			'post_id' => (int) $post->ID,
			'title'   => (string) get_the_title( $post ),
			'url'     => (string) get_permalink( $post ),
		);
		$out['onpage'] = class_exists( 'HTSFree_On_Page_Score' )
			? ( new HTSFree_On_Page_Score() )->compute( $post->ID, true )
			: null;
		$out['meta'] = class_exists( 'HTSFree_Meta_Score' )
			? ( new HTSFree_Meta_Score() )->compute( $post->ID, true )
			: null;
		return $out;
	}

	/**
	 * Distribution du score global sur tout le site.
	 *
	 * @return array|WP_Error
	 */
	public function exec_site_global_score() {
		if ( ! class_exists( 'HTSFree_Global_Score' ) ) {
			return new WP_Error( 'hts_module_missing', __( 'The global score module is not available.', 'hack-the-seo' ) );
		}
		$mod   = new HTSFree_Global_Score();
		$worst = array();
		foreach ( (array) $mod->get_worst_articles( 10 ) as $w ) {
			$w = (array) $w;
			$pid = isset( $w['ID'] ) ? (int) $w['ID'] : ( isset( $w['post_id'] ) ? (int) $w['post_id'] : 0 );
			if ( ! $pid ) {
				continue;
			}
			$worst[] = array(
				'post_id' => $pid,
				'title'   => (string) get_the_title( $pid ),
				'url'     => (string) get_permalink( $pid ),
				'score'   => isset( $w['score'] ) ? (int) $w['score'] : (int) get_post_meta( $pid, '_hts_global_score', true ),
			);
		}
		return array(
			'distribution'   => $mod->get_distribution(),
			'worst_articles' => $worst,
		);
	}

	/* ----------------------------------------------------------------------
	 * Exécutions — structure.
	 * -------------------------------------------------------------------- */

	/**
	 * Paires de cannibalisation.
	 *
	 * @return array|WP_Error
	 */
	public function exec_cannibalization_pairs() {
		if ( ! class_exists( 'HTSFree_Cannibalization' ) ) {
			return new WP_Error( 'hts_module_missing', __( 'The cannibalization module is not available.', 'hack-the-seo' ) );
		}
		$mod = new HTSFree_Cannibalization();
		// ⚠️ get_pairs() rend une ENVELOPPE ( pairs / total / score_model /
		// scores_stale ), pas une liste : itérer dessus rend « [[],0,0,false] ».
		// get_pairs_page() est le lecteur formaté, et il filtre en plus sur le
		// périmètre gratuit ( is_free_scope_pair ).
		$page = (array) $mod->get_pairs_page( 0, 50, false );
		return array(
			'count'        => isset( $page['total'] ) ? (int) $page['total'] : 0,
			'returned'     => isset( $page['pairs'] ) ? count( (array) $page['pairs'] ) : 0,
			'scores_stale' => ! empty( $page['scores_stale'] ),
			'pairs'        => isset( $page['pairs'] ) ? array_values( (array) $page['pairs'] ) : array(),
		);
	}

	/**
	 * Règles de redirection.
	 *
	 * @return array
	 */
	public function exec_redirects_list() {
		global $wpdb;
		$t = $wpdb->prefix . 'hts_redirects';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return array( 'state' => 'no_data', 'rules' => array() );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT source_url, target_url, redirect_type, is_regex, hit_count, enabled, last_hit
			 FROM {$wpdb->prefix}hts_redirects ORDER BY hit_count DESC LIMIT 200"
		);
		$rules = array();
		foreach ( (array) $rows as $r ) {
			$rules[] = array(
				'source'   => (string) $r->source_url,
				'target'   => (string) $r->target_url,
				'type'     => (int) $r->redirect_type,
				'is_regex' => (bool) $r->is_regex,
				'enabled'  => (bool) $r->enabled,
				'hits'     => (int) $r->hit_count,
				'last_hit' => $r->last_hit ? (string) $r->last_hit : null,
			);
		}
		return array( 'count' => count( $rules ), 'rules' => $rules );
	}

	/**
	 * Journal des 404.
	 *
	 * ⚠️ La table porte `referer` et `user_agent`. On ne les sélectionne PAS :
	 * ce sont des données de visiteurs, elles n'ont rien à faire dans une
	 * réponse MCP. Seules l'URL et les comptes sortent.
	 *
	 * @return array
	 */
	public function exec_notfound_log() {
		global $wpdb;
		$t = $wpdb->prefix . 'hts_404_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return array( 'state' => 'no_data', 'urls' => array() );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT url, hit_count, is_external, first_seen, last_seen
			 FROM {$wpdb->prefix}hts_404_log ORDER BY hit_count DESC LIMIT 100"
		);
		$urls = array();
		foreach ( (array) $rows as $r ) {
			$urls[] = array(
				'url'         => (string) $r->url,
				'hits'        => (int) $r->hit_count,
				'is_external' => (bool) $r->is_external,
				'first_seen'  => (string) $r->first_seen,
				'last_seen'   => (string) $r->last_seen,
			);
		}
		return array( 'count' => count( $urls ), 'urls' => $urls );
	}

	/* ----------------------------------------------------------------------
	 * Exécutions — fichiers pour agents et santé.
	 * -------------------------------------------------------------------- */

	/**
	 * Contenu du llms.txt servi par le site.
	 *
	 * @return array|WP_Error
	 */
	public function exec_llmstxt_get() {
		if ( ! class_exists( 'HTSFree_LLMs_Txt' ) ) {
			return new WP_Error( 'hts_module_missing', __( 'The llms.txt module is not available.', 'hack-the-seo' ) );
		}
		$mod = new HTSFree_LLMs_Txt();
		return array(
			'url'     => home_url( '/llms.txt' ),
			'content' => (string) $mod->get_content(),
		);
	}

	/**
	 * Version Markdown d'une page.
	 *
	 * ⚠️ Contenu PUBLIÉ uniquement. Un brouillon, une page privée ou une page
	 * protégée par mot de passe ne doit jamais ressortir par cette porte.
	 *
	 * @param mixed $input Entrée.
	 * @return array|WP_Error
	 */
	public function exec_page_markdown( $input = array() ) {
		$post = $this->post_from( $input, 'read_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		// v1.1.16 : un type de contenu sans page publique n'a pas de version
		// Markdown. Meme reponse qu'un ID inconnu.
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return new WP_Error( 'hts_post_not_found', __( 'No post or page with that ID.', 'hack-the-seo' ), array( 'status' => 404 ) );
		}
		if ( 'publish' !== $post->post_status ) {
			return new WP_Error(
				'hts_not_published',
				__( 'Only published content is exposed as Markdown.', 'hack-the-seo' ),
				array( 'status' => 403 )
			);
		}
		if ( '' !== (string) $post->post_password ) {
			return new WP_Error(
				'hts_password_protected',
				__( 'This content is password protected and is not exposed.', 'hack-the-seo' ),
				array( 'status' => 403 )
			);
		}
		if ( ! class_exists( 'HTSFree_MD_Pages' ) || ! method_exists( 'HTSFree_MD_Pages', 'generate_markdown' ) ) {
			return new WP_Error( 'hts_module_missing', __( 'The Markdown pages module is not available.', 'hack-the-seo' ) );
		}
		return array(
			'post_id'  => (int) $post->ID,
			'title'    => (string) get_the_title( $post ),
			'url'      => (string) get_permalink( $post ),
			'markdown' => (string) HTSFree_MD_Pages::generate_markdown( $post ),
		);
	}

	/**
	 * Résultat des tests de santé locaux.
	 *
	 * @return array|WP_Error
	 */
	public function exec_site_health() {
		if ( ! class_exists( 'HTSFree_Health_Check' ) ) {
			return new WP_Error( 'hts_module_missing', __( 'The health check module is not available.', 'hack-the-seo' ) );
		}

		/*
		 * ⚠️ NE PAS appeler run_all() ici.
		 *
		 * run_all() relance TOUS les tests — 1,9 s mesurées — et surtout il ÉCRIT
		 * deux options à chaque appel ( htsfree_health_results et
		 * htsfree_health_history ). Or cette ability est annoncée `readonly` et
		 * rien ne limite le débit d'un agent : un agent qui boucle ferait
		 * travailler la base à chaque tour, en croyant ne faire que lire.
		 *
		 * On lit donc le dernier résultat enregistré par l'écran Santé. S'il n'y
		 * en a pas, on le DIT plutôt que d'en fabriquer un : « pas de mesure »
		 * n'est pas « tout va bien ».
		 */
		$record = get_option( HTSFree_Health_Check::OPTION_RESULTS, null );
		if ( ! is_array( $record ) || empty( $record['results'] ) ) {
			return array(
				'state' => 'not_run',
				'note'  => __( 'No health check has been run on this site yet. Open Settings then Health and run one; this tool reports its result afterwards.', 'hack-the-seo' ),
			);
		}

		return array(
			'state'    => 'ok',
			'score'    => HTSFree_Health_Check::get_health_score(),
			'issues'   => HTSFree_Health_Check::get_issue_count(),
			'last_run' => HTSFree_Health_Check::get_last_run(),
			'summary'  => isset( $record['summary'] ) ? $record['summary'] : null,
			'tests'    => $record['results'],
		);
	}
}

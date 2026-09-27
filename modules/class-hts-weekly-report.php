<?php
/**
 * Rapport hebdomadaire par e-mail — plugin GRATUIT.
 *
 * CE QU'IL FAIT. Une fois par semaine, il regarde la semaine QUI VIENT DE SE
 * FERMER, en tire des chiffres, et les envoie a l'adresse d'administration du
 * site, plus aux destinataires que l'administrateur a ajoutes (un client, un
 * associe). Rien ne sort vers un tiers : wp_mail() passe par le serveur de
 * messagerie du site. Ce module n'ajoute AUCUN appel wp_remote_*.
 *
 * v1.1.19 : l'e-mail devient un vrai rapport, en HTML (tuiles de chiffres
 * comparees a la semaine d'avant, detail par robot IA, pages les plus lues,
 * conseil de la semaine), avec une version texte jointe. Aucune image distante :
 * tout est dessine en HTML et en styles en ligne, donc rien n'est charge depuis
 * un serveur quand le destinataire ouvre l'e-mail.
 *
 * LES HORLOGES SONT MELANGEES EN BASE, ET C'EST UN PIEGE.
 *   Datees a l'heure LOCALE WordPress, donc utilisables pour une fenetre :
 *     hts_crawls.crawled_at    current_time('mysql')
 *     hts_visits.visited_at    current_time('mysql')
 *     hts_404_log.first_seen   current_time('mysql')
 *   Datees a l'horloge du serveur MySQL, donc JAMAIS utilisees ici pour borner :
 *     hts_404_log.last_seen    NOW()
 *     hts_redirects.last_hit   NOW()
 *   Melanger les deux decalerait la fenetre du fuseau du site.
 *
 * LES MESURES DOIVENT ETRE REJOUABLES. Un rapport relu dans six mois ne doit
 * pas mentir. Deux consequences :
 *   - Le score ne vient PAS de get_distribution(), qui mesure AUJOURD'HUI et
 *     lance quatre agregats lourds sur postmeta. Il vient de l'option
 *     htsfree_global_score_history, dont chaque entree est DATEE.
 *   - Les redirections sont des CUMULS. On ne les recalcule pas : on compare au
 *     cumul ECRIT la semaine precedente, dans htsfree_wr_ledger.
 *
 * ON N'ENVOIE JAMAIS UN RAPPORT VIDE. Un site neuf n'a rien a dire ; lui
 * envoyer « 0 passage, 0 visite, 0 erreur » chaque lundi est le meilleur moyen
 * de se faire desabonner avant d'avoir servi a quelque chose.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Weekly_Report {

	const CRON       = 'htsfree_weekly_report';
	const OPT_ON     = 'htsfree_wr_enabled';
	const OPT_LAST   = 'htsfree_wr_last';
	const OPT_LEDGER = 'htsfree_wr_ledger';
	const OPT_TOKEN  = 'htsfree_wr_token';

	/** v1.1.19 : destinataires ajoutes par l'administrateur, adresse => jeton de desabonnement. */
	const OPT_DEST = 'htsfree_wr_recipients';

	/** Plafond des destinataires ajoutes : un rapport de site, pas une lettre d'information. */
	const MAX_DEST = 5;

	/**
	 * Accroche. Le tableau ci-dessous est la SEULE source des crochets : le banc
	 * verifie que chaque cible est is_callable(), donc une methode accrochee mais
	 * jamais ecrite devient impossible.
	 *
	 * @return array<string,array{0:string,1:string}> crochet => [classe, methode]
	 */
	public static function crochets() {
		return array(
			self::CRON                            => array( __CLASS__, 'run_cron' ),
			'admin_init'                          => array( __CLASS__, 'maybe_schedule' ),
			'admin_post_htsfree_wr_unsub'         => array( __CLASS__, 'handle_unsub' ),
			'admin_post_nopriv_htsfree_wr_unsub'  => array( __CLASS__, 'handle_unsub' ),
			'admin_post_htsfree_wr_preview'       => array( __CLASS__, 'handle_preview' ),
			'admin_post_htsfree_wr_test'          => array( __CLASS__, 'handle_test' ),
		);
	}

	public function init() {
		foreach ( self::crochets() as $crochet => $cible ) {
			add_action( $crochet, $cible );
		}
	}

	/**
	 * Programme le cron. Volontairement minuscule : appelee sur admin_init, elle
	 * ne doit RIEN faire de lourd. Elle lit une option autochargee et sort.
	 */
	public static function maybe_schedule() {
		if ( ! self::actif() ) {
			$suivant = wp_next_scheduled( self::CRON );
			if ( $suivant ) {
				wp_unschedule_event( $suivant, self::CRON );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::CRON );
		}
	}

	/**
	 * L'administrateur recoit-il le rapport ? ETEINT par defaut.
	 *
	 * Rien ne part sans que l'utilisateur l'ait allume. Depuis la 1.1.19,
	 * l'assistant de premier lancement propose la case, cochee : c'est un e-mail
	 * du site vers son propre administrateur, et l'utilisateur la voit avant
	 * d'enregistrer. La case vit aussi dans les reglages, onglet « AI visibility ».
	 *
	 * @return bool
	 */
	public static function admin_abonne() {
		return '1' === (string) get_option( self::OPT_ON, '0' );
	}

	/**
	 * Le rapport part-il cette semaine ? Oui si l'administrateur est abonne OU si
	 * des destinataires ont ete ajoutes. v1.1.19 : les destinataires ajoutes (les
	 * clients d'une agence) recoivent le rapport meme quand l'administrateur ne le
	 * recoit pas, et la desinscription de l'administrateur ne les coupe pas.
	 *
	 * @return bool
	 */
	public static function actif() {
		return self::admin_abonne() || ! empty( self::destinataires_ajoutes() );
	}

	/* ------------------------------------------------------------------ */
	/* La fenetre                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Bornes de la semaine qui vient de se fermer, en heure LOCALE WordPress.
	 *
	 * @param int|null $maintenant Horodatage local, pour les tests.
	 * @return array{debut:string,fin:string,cle:string}
	 */
	public static function fenetre( $maintenant = null ) {
		$t = null === $maintenant ? (int) current_time( 'timestamp' ) : (int) $maintenant; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		// Lundi 00:00 de la semaine EN COURS, puis on recule d'une semaine.
		$jour  = (int) gmdate( 'N', $t );            // 1 = lundi
		$minuit = $t - ( ( $jour - 1 ) * DAY_IN_SECONDS );
		$minuit = (int) strtotime( gmdate( 'Y-m-d 00:00:00', $minuit ) );
		$debut  = $minuit - ( 7 * DAY_IN_SECONDS );
		return array(
			'debut' => gmdate( 'Y-m-d H:i:s', $debut ),
			'fin'   => gmdate( 'Y-m-d H:i:s', $minuit ),
			'cle'   => gmdate( 'o-\WW', $debut ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* La construction                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Construit le rapport de la semaine fermee. Fonction PURE : elle n'ecrit
	 * aucune option, n'envoie rien, et peut etre rejouee sans effet de bord.
	 *
	 * @param int|null $maintenant Horodatage local, pour les tests.
	 * @return array
	 */
	public static function build( $maintenant = null ) {
		global $wpdb;
		$f = self::fenetre( $maintenant );
		$r = array(
			'cle'     => $f['cle'],
			'debut'   => $f['debut'],
			'fin'     => $f['fin'],
			'nombres' => array(),
			'lignes'  => array(),
			'robots'  => array(),
			'pages'   => array(),
			'prec'    => array(),
		);

		// La semaine d'avant, pour les comparaisons. Meme calcul, fenetre reculee d'une semaine.
		$p = self::fenetre( strtotime( $f['debut'] ) + DAY_IN_SECONDS );

		/*
		 * phpcs:disable sur tout le bloc de mesure. Les avertissements tombent a
		 * l'interieur de requetes multilignes, donc une annotation ligne a ligne
		 * ne les couvre pas — meme traitement que HTSFree_Redirects::get_dashboard_data().
		 *
		 * Justification : les quatre noms de table sont { $wpdb->prefix } suivi
		 * d'un litteral fixe, sans aucune entree utilisateur. Les seules valeurs
		 * variables — les bornes des fenetres — sont liees par des marqueurs %s
		 * dans $wpdb->prepare(). { $vraie } vient de
		 * HTSFree_Redirects::real_404_sql(), qui construit un fragment SQL a
		 * partir d'un alias nettoye par preg_replace et ne prend aucune entree.
		 * Aucun cache : ces requetes tournent une fois par semaine, dans un cron,
		 * jamais sur une requete de visiteur.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$tc = $wpdb->prefix . 'hts_crawls';
		$tv = $wpdb->prefix . 'hts_visits';
		$t4 = $wpdb->prefix . 'hts_404_log';
		$tr = $wpdb->prefix . 'hts_redirects';

		// A. Passages de robots IA, et pages distinctes touchees.
		$ia = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS passages, COUNT(DISTINCT post_id) AS pages
			 FROM {$tc}
			 WHERE bot_category = 'ai' AND crawled_at >= %s AND crawled_at < %s",
			$f['debut'], $f['fin']
		), ARRAY_A );
		$r['nombres']['ia_passages'] = isset( $ia['passages'] ) ? (int) $ia['passages'] : 0;
		$r['nombres']['ia_pages']    = isset( $ia['pages'] ) ? (int) $ia['pages'] : 0;

		$ia_p = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS passages, COUNT(DISTINCT post_id) AS pages
			 FROM {$tc}
			 WHERE bot_category = 'ai' AND crawled_at >= %s AND crawled_at < %s",
			$p['debut'], $p['fin']
		), ARRAY_A );
		$r['prec']['ia_passages'] = isset( $ia_p['passages'] ) ? (int) $ia_p['passages'] : 0;
		$r['prec']['ia_pages']    = isset( $ia_p['pages'] ) ? (int) $ia_p['pages'] : 0;

		// v1.1.19 : detail par robot, et pages les plus lues.
		$robots = $wpdb->get_results( $wpdb->prepare(
			"SELECT bot_source, COUNT(*) AS n FROM {$tc}
			 WHERE bot_category = 'ai' AND crawled_at >= %s AND crawled_at < %s
			 GROUP BY bot_source ORDER BY n DESC LIMIT 6",
			$f['debut'], $f['fin']
		), ARRAY_A );
		foreach ( (array) $robots as $ligne ) {
			$r['robots'][ (string) $ligne['bot_source'] ] = (int) $ligne['n'];
		}
		$pages = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, COUNT(*) AS n FROM {$tc}
			 WHERE bot_category = 'ai' AND post_id > 0 AND crawled_at >= %s AND crawled_at < %s
			 GROUP BY post_id ORDER BY n DESC LIMIT 5",
			$f['debut'], $f['fin']
		), ARRAY_A );
		foreach ( (array) $pages as $ligne ) {
			$r['pages'][ (int) $ligne['post_id'] ] = (int) $ligne['n'];
		}

		// B. Visites humaines arrivees depuis un chat IA.
		$r['nombres']['visites_ia'] = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$tv} WHERE is_ai = 1 AND visited_at >= %s AND visited_at < %s",
			$f['debut'], $f['fin']
		) );
		$r['prec']['visites_ia'] = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$tv} WHERE is_ai = 1 AND visited_at >= %s AND visited_at < %s",
			$p['debut'], $p['fin']
		) );

		// C. Nouvelles 404 REELLES. « Nouvelle » se lit sur first_seen (heure
		// locale), jamais sur last_seen (horloge MySQL). « Reelle » emploie la
		// definition du plugin lui-meme : is_external = 0 est la valeur PAR
		// DEFAUT en l'absence de referer, donc s'en servir seul serait faux.
		$vraie = class_exists( 'HTSFree_Redirects' ) && method_exists( 'HTSFree_Redirects', 'real_404_sql' )
			? HTSFree_Redirects::real_404_sql( 'f' )
			: '1=1';
		$r['nombres']['erreurs'] = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t4} f
			 WHERE f.first_seen >= %s AND f.first_seen < %s AND {$vraie}",
			$f['debut'], $f['fin']
		) );

		// D. Score : historique DATE, jamais un recalcul d'aujourd'hui.
		$hist  = get_option( 'htsfree_global_score_history', array() );
		$avant = null;
		$apres = null;
		foreach ( (array) $hist as $e ) {
			if ( ! isset( $e['date'], $e['average'] ) ) { continue; }
			$d = (string) $e['date'];
			if ( $d < substr( $f['debut'], 0, 10 ) ) { $avant = (int) $e['average']; }
			if ( $d < substr( $f['fin'], 0, 10 ) )   { $apres = (int) $e['average']; }
		}
		$r['nombres']['score']       = null === $apres ? 0 : $apres;
		$r['nombres']['score_delta'] = ( null === $avant || null === $apres ) ? 0 : ( $apres - $avant );

		// E. Redirections : cumul compare au cumul ECRIT la semaine d'avant.
		$cumul = (int) $wpdb->get_var( "SELECT COALESCE(SUM(hit_count),0) FROM {$tr} WHERE enabled = 1" );
		$livre = get_option( self::OPT_LEDGER, array() );
		$vieux = isset( $livre['redirect_hits'] ) ? (int) $livre['redirect_hits'] : null;
		$r['nombres']['redirect_cumul'] = $cumul;
		$r['nombres']['redirections']   = ( null === $vieux ) ? 0 : max( 0, $cumul - $vieux );

		// F. v1.1.19 : l'etat du site AUJOURD'HUI (ce bloc-ci n'est pas rejouable,
		// et le rapport le dit) : repartition des scores, pages jamais lues par une
		// IA depuis 30 jours, pages decouvertes cette semaine, et les pages lues
		// cette semaine dont le score est le plus faible.
		$tp  = $wpdb->posts;
		$tpm = $wpdb->postmeta;
		$rep = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS total,
			        SUM( CAST(pm.meta_value AS UNSIGNED) >= 80 ) AS vert,
			        SUM( CAST(pm.meta_value AS UNSIGNED) >= 50 AND CAST(pm.meta_value AS UNSIGNED) < 80 ) AS moyen,
			        SUM( CAST(pm.meta_value AS UNSIGNED) < 50 ) AS faible
			 FROM {$tpm} pm JOIN {$tp} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = %s AND p.post_status = 'publish'",
			'_hts_combined_score'
		), ARRAY_A );
		$r['sante'] = array(
			'total'  => isset( $rep['total'] ) ? (int) $rep['total'] : 0,
			'vert'   => isset( $rep['vert'] ) ? (int) $rep['vert'] : 0,
			'moyen'  => isset( $rep['moyen'] ) ? (int) $rep['moyen'] : 0,
			'faible' => isset( $rep['faible'] ) ? (int) $rep['faible'] : 0,
		);
		$trente = gmdate( 'Y-m-d H:i:s', strtotime( $f['fin'] ) - 30 * DAY_IN_SECONDS );
		$r['sante']['jamais_lues'] = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$tp} p
			 WHERE p.post_status = 'publish' AND p.post_type IN ('post','page')
			 AND NOT EXISTS ( SELECT 1 FROM {$tc} c WHERE c.post_id = p.ID AND c.bot_category = 'ai' AND c.crawled_at >= %s )",
			$trente
		) );
		$r['sante']['nouvelles'] = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT c.post_id) FROM {$tc} c
			 WHERE c.bot_category = 'ai' AND c.post_id > 0 AND c.crawled_at >= %s AND c.crawled_at < %s
			 AND NOT EXISTS ( SELECT 1 FROM {$tc} c2 WHERE c2.post_id = c.post_id AND c2.bot_category = 'ai' AND c2.crawled_at < %s )",
			$f['debut'], $f['fin'], $f['debut']
		) );
		$prio = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.post_id, CAST(pm.meta_value AS UNSIGNED) AS score, COUNT(*) AS n
			 FROM {$tc} c JOIN {$tpm} pm ON pm.post_id = c.post_id AND pm.meta_key = %s
			 WHERE c.bot_category = 'ai' AND c.post_id > 0 AND c.crawled_at >= %s AND c.crawled_at < %s
			 GROUP BY c.post_id, score HAVING score < 70 ORDER BY score ASC, n DESC LIMIT 3",
			'_hts_combined_score', $f['debut'], $f['fin']
		), ARRAY_A );
		$r['priorites'] = array();
		foreach ( (array) $prio as $ligne ) {
			$r['priorites'][ (int) $ligne['post_id'] ] = array( 'score' => (int) $ligne['score'], 'n' => (int) $ligne['n'] );
		}

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$r['lignes']  = self::lignes( $r['nombres'] );
		$r['notable'] = ! empty( $r['lignes'] );
		return $r;
	}

	/**
	 * v1.1.19 : un rapport d'exemple, pour l'apercu et l'envoi d'essai d'un site
	 * qui n'a encore rien a dire. Ses chiffres sont inventes, et le rendu le dit.
	 *
	 * @return array
	 */
	public static function exemple() {
		$f = self::fenetre();
		$n = array(
			'ia_passages'    => 143,
			'ia_pages'       => 38,
			'visites_ia'     => 12,
			'erreurs'        => 3,
			'score'          => 74,
			'score_delta'    => 4,
			'redirect_cumul' => 0,
			'redirections'   => 27,
		);
		$pages = array();
		$ids   = get_posts( array(
			'post_type'      => array( 'post', 'page' ),
			'post_status'    => 'publish',
			'posts_per_page' => 3,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		$compte = array( 21, 14, 9 );
		foreach ( (array) $ids as $i => $id ) {
			$pages[ (int) $id ] = isset( $compte[ $i ] ) ? $compte[ $i ] : 5;
		}
		return array(
			'cle'     => $f['cle'],
			'debut'   => $f['debut'],
			'fin'     => $f['fin'],
			'nombres' => $n,
			'lignes'  => self::lignes( $n ),
			'robots'  => array(
				'chatgpt'    => 71,
				'claude'     => 34,
				'perplexity' => 22,
				'meta'       => 11,
				'apple'      => 5,
			),
			'pages'   => $pages,
			'prec'    => array(
				'ia_passages' => 118,
				'ia_pages'    => 31,
				'visites_ia'  => 7,
			),
			'sante'   => array( 'total' => 64, 'vert' => 21, 'moyen' => 31, 'faible' => 12, 'jamais_lues' => 17, 'nouvelles' => 4 ),
			'priorites' => array_slice( array_map( function ( $n ) { return array( 'score' => 41, 'n' => $n ); }, $pages ), 0, 2, true ),
			'notable' => true,
			'exemple' => true,
		);
	}

	/**
	 * Les phrases. Chacune ne porte QU'UN seul nombre variable : _n() ne
	 * pluralise qu'un argument, et une phrase a deux nombres produit
	 * « lu 7 fois, sur 1 pages ». Elles forment la version texte de l'e-mail et
	 * decident s'il y a quelque chose a dire.
	 *
	 * @param array $n Nombres mesures.
	 * @return string[]
	 */
	public static function lignes( $n ) {
		$l = array();

		if ( ! empty( $n['ia_passages'] ) ) {
			$l[] = sprintf(
				/* translators: %s: number of AI crawler visits during the week. */
				_n( 'AI crawlers read your site %s time this week.', 'AI crawlers read your site %s times this week.', (int) $n['ia_passages'], 'hack-the-seo' ),
				number_format_i18n( (int) $n['ia_passages'] )
			);
			if ( ! empty( $n['ia_pages'] ) ) {
				$l[] = sprintf(
					/* translators: %s: number of distinct pages read by AI crawlers. */
					_n( 'They went to %s page.', 'They went to %s different pages.', (int) $n['ia_pages'], 'hack-the-seo' ),
					number_format_i18n( (int) $n['ia_pages'] )
				);
			}
		}
		if ( ! empty( $n['visites_ia'] ) ) {
			$l[] = sprintf(
				/* translators: %s: number of human visits arriving from an AI chat. */
				_n( '%s visitor arrived from an AI chat.', '%s visitors arrived from an AI chat.', (int) $n['visites_ia'], 'hack-the-seo' ),
				number_format_i18n( (int) $n['visites_ia'] )
			);
		}
		if ( ! empty( $n['erreurs'] ) ) {
			$l[] = sprintf(
				/* translators: %s: number of new broken links found this week. */
				_n( '%s new broken link was found. Each one costs you a visitor.', '%s new broken links were found. Each one costs you a visitor.', (int) $n['erreurs'], 'hack-the-seo' ),
				number_format_i18n( (int) $n['erreurs'] )
			);
		}
		if ( ! empty( $n['score_delta'] ) ) {
			$d = (int) $n['score_delta'];
			$l[] = $d > 0
				? sprintf(
					/* translators: %s: number of points the site score gained. */
					_n( 'Your site score gained %s point.', 'Your site score gained %s points.', $d, 'hack-the-seo' ),
					number_format_i18n( $d )
				)
				: sprintf(
					/* translators: %s: number of points the site score lost. */
					_n( 'Your site score lost %s point.', 'Your site score lost %s points.', abs( $d ), 'hack-the-seo' ),
					number_format_i18n( abs( $d ) )
				);
		}
		if ( ! empty( $n['redirections'] ) ) {
			$l[] = sprintf(
				/* translators: %s: number of visitors caught by redirects. */
				_n( 'Your redirects caught %s visitor who would have hit an error page.', 'Your redirects caught %s visitors who would have hit an error page.', (int) $n['redirections'], 'hack-the-seo' ),
				number_format_i18n( (int) $n['redirections'] )
			);
		}
		return $l;
	}

	/**
	 * v1.1.19 : LE conseil de la semaine, tire des chiffres. Un seul : un rapport
	 * qui donne dix conseils n'en fait suivre aucun.
	 *
	 * @param array $r Rapport.
	 * @return array{titre:string,texte:string,lien:string,bouton:string}
	 */
	public static function conseil( $r ) {
		$r = self::normaliser( $r );
		$n = $r['nombres'];
		if ( ! empty( $n['erreurs'] ) ) {
			return array(
				'titre'  => __( 'Fix your new broken links', 'hack-the-seo' ),
				'texte'  => __( 'Each broken link sends a visitor, or an AI crawler, to an error page. One redirect per link is enough, and the plugin suggests the target.', 'hack-the-seo' ),
				'lien'   => admin_url( 'admin.php?page=htsfree-redirections' ),
				'bouton' => __( 'See the broken links', 'hack-the-seo' ),
			);
		}
		if ( empty( $n['ia_passages'] ) ) {
			return array(
				'titre'  => __( 'Check that AI crawlers are allowed in', 'hack-the-seo' ),
				'texte'  => __( 'No AI crawler came this week. Make sure your robots.txt does not block GPTBot, ClaudeBot or PerplexityBot, and that your llms.txt file is on.', 'hack-the-seo' ),
				'lien'   => admin_url( 'admin.php?page=htsfree-seo-settings&stab=indexing' ),
				'bouton' => __( 'Open the indexing settings', 'hack-the-seo' ),
			);
		}
		if ( empty( $n['visites_ia'] ) ) {
			return array(
				'titre'  => __( 'Turn AI readers into visitors', 'hack-the-seo' ),
				'texte'  => __( 'AI crawlers read your pages, but no visitor came from an AI chat yet. Pages that answer one clear question, with a short summary at the top, are the ones AI assistants quote and link to.', 'hack-the-seo' ),
				'lien'   => admin_url( 'admin.php?page=hack-the-seo' ),
				'bouton' => __( 'See my pages to improve', 'hack-the-seo' ),
			);
		}
		return array(
			'titre'  => __( 'Update the pages AI assistants read the most', 'hack-the-seo' ),
			'texte'  => __( 'The pages at the top of the list above are the ones AI assistants rely on. A date, a figure or an example added this week keeps them quoted.', 'hack-the-seo' ),
			'lien'   => admin_url( 'admin.php?page=htsfree-visites-ia' ),
			'bouton' => __( 'See AI visits', 'hack-the-seo' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Le rendu                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Complete un rapport partiel avec des valeurs neutres. Les fonctions de rendu
	 * et d'envoi sont publiques : un appelant qui passe un rapport incomplet (un
	 * ancien format, un filtre tiers) ne doit produire ni avertissement PHP ni
	 * e-mail casse.
	 *
	 * @param mixed $r Rapport.
	 * @return array
	 */
	public static function normaliser( $r ) {
		$f = self::fenetre();
		$r = wp_parse_args(
			is_array( $r ) ? $r : array(),
			array(
				'cle'     => $f['cle'],
				'debut'   => $f['debut'],
				'fin'     => $f['fin'],
				'nombres' => array(),
				'lignes'  => array(),
				'robots'  => array(),
				'pages'   => array(),
				'prec'    => array(),
				'sante'   => array(),
				'priorites' => array(),
			)
		);
		$r['sante'] = wp_parse_args(
			is_array( $r['sante'] ) ? $r['sante'] : array(),
			array( 'total' => 0, 'vert' => 0, 'moyen' => 0, 'faible' => 0, 'jamais_lues' => 0, 'nouvelles' => 0 )
		);
		$r['priorites'] = is_array( $r['priorites'] ) ? $r['priorites'] : array();
		$r['nombres'] = wp_parse_args(
			is_array( $r['nombres'] ) ? $r['nombres'] : array(),
			array(
				'ia_passages'  => 0,
				'ia_pages'     => 0,
				'visites_ia'   => 0,
				'erreurs'      => 0,
				'score'        => 0,
				'score_delta'  => 0,
				'redirections' => 0,
			)
		);
		foreach ( array( 'lignes', 'robots', 'pages', 'prec' ) as $cle ) {
			$r[ $cle ] = is_array( $r[ $cle ] ) ? $r[ $cle ] : array();
		}
		return $r;
	}

	/**
	 * Evolution par rapport a la semaine d'avant, prete a afficher.
	 *
	 * @param int $maintenant Valeur de la semaine.
	 * @param int $avant      Valeur de la semaine d'avant.
	 * @return array{texte:string,couleur:string}
	 */
	public static function evolution( $maintenant, $avant ) {
		$maintenant = (int) $maintenant;
		$avant      = (int) $avant;
		if ( $avant <= 0 ) {
			return $maintenant > 0
				? array( 'texte' => __( 'new this week', 'hack-the-seo' ), 'couleur' => '#059669' )
				: array( 'texte' => '', 'couleur' => '#6b7280' );
		}
		$pct = (int) round( ( $maintenant - $avant ) * 100 / $avant );
		if ( 0 === $pct ) {
			return array( 'texte' => __( 'same as last week', 'hack-the-seo' ), 'couleur' => '#6b7280' );
		}
		return array(
			'texte'   => sprintf(
				/* translators: %s: signed percentage change versus the previous week, e.g. +21 %. */
				__( '%s vs last week', 'hack-the-seo' ),
				( $pct > 0 ? '+' : '' ) . number_format_i18n( $pct ) . ' %'
			),
			'couleur' => $pct > 0 ? '#059669' : '#dc2626',
		);
	}

	/**
	 * Les dates de la semaine, dans la langue du site.
	 *
	 * @param array $r Rapport.
	 * @return string
	 */
	private static function periode( $r ) {
		$r     = self::normaliser( $r );
		$debut = strtotime( $r['debut'] );
		$fin   = strtotime( $r['fin'] ) - DAY_IN_SECONDS;
		// « 14 au 20 septembre 2026 », ou « 29 septembre au 5 octobre 2026 ».
		$meme_mois = gmdate( 'Y-m', $debut ) === gmdate( 'Y-m', $fin );
		return sprintf(
			/* translators: 1: first day of the week (day, or day and month), 2: last day of the week (day, month and year). */
			__( 'Week of %1$s to %2$s', 'hack-the-seo' ),
			date_i18n( $meme_mois ? 'j' : 'j F', $debut ),
			date_i18n( 'j F Y', $fin )
		);
	}

	/**
	 * Nom du site, sans entites.
	 *
	 * @return string
	 */
	private static function nom_du_site() {
		return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}

	/**
	 * Une tuile de chiffre (cellule de tableau, styles en ligne).
	 *
	 * @param string $valeur  Chiffre affiche.
	 * @param string $libelle Libelle.
	 * @param array  $evo     Evolution (evolution()).
	 * @return string
	 */
	private static function tuile( $valeur, $libelle, $evo ) {
		$h  = '<td width="50%" valign="top" style="padding:6px">';
		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f8fd;border:1px solid #e7e7f3;border-radius:10px"><tr><td style="padding:16px 18px">';
		$h .= '<div style="font-size:28px;line-height:32px;font-weight:700;color:#1f2937">' . esc_html( $valeur ) . '</div>';
		$h .= '<div style="font-size:13px;line-height:18px;color:#4b5563;margin-top:4px">' . esc_html( $libelle ) . '</div>';
		// Toujours une troisieme ligne, meme vide : les quatre tuiles gardent la meme hauteur.
		$h .= '<div style="font-size:12px;line-height:16px;font-weight:600;color:' . esc_attr( $evo['couleur'] ) . ';margin-top:6px">' . ( '' !== $evo['texte'] ? esc_html( $evo['texte'] ) : '&nbsp;' ) . '</div>';
		$h .= '</td></tr></table></td>';
		return $h;
	}

	/**
	 * Titre de section.
	 *
	 * @param string $texte Titre.
	 * @return string
	 */
	private static function titre_section( $texte ) {
		return '<tr><td style="padding:26px 30px 8px 30px;font-size:15px;line-height:20px;font-weight:700;color:#1f2937">' . esc_html( $texte ) . '</td></tr>';
	}

	/**
	 * v1.1.19 : les phrases de l'etat du site (une par nombre, voir lignes()).
	 *
	 * @param array $s Bloc « sante » du rapport.
	 * @return string[]
	 */
	private static function lignes_sante( $s ) {
		$l = array();
		if ( ! empty( $s['jamais_lues'] ) ) {
			$l[] = sprintf(
				/* translators: %s: number of published pages no AI crawler visited in the last 30 days. */
				_n( '%s page has not been read by any AI crawler in the last 30 days.', '%s pages have not been read by any AI crawler in the last 30 days.', (int) $s['jamais_lues'], 'hack-the-seo' ),
				number_format_i18n( (int) $s['jamais_lues'] )
			);
		}
		if ( ! empty( $s['nouvelles'] ) ) {
			$l[] = sprintf(
				/* translators: %s: number of pages AI crawlers read for the first time this week. */
				_n( 'AI crawlers discovered %s new page this week.', 'AI crawlers discovered %s new pages this week.', (int) $s['nouvelles'], 'hack-the-seo' ),
				number_format_i18n( (int) $s['nouvelles'] )
			);
		}
		return $l;
	}

	/**
	 * v1.1.19 : « Votre site en un coup d'oeil » (repartition des scores, pages
	 * jamais lues, pages decouvertes) et « A ameliorer en priorite ».
	 *
	 * @param array $r Rapport normalise.
	 * @return string HTML (lignes de tableau), ou '' si rien a montrer.
	 */
	private static function bloc_sante( $r ) {
		$s = $r['sante'];
		$h = '';
		if ( ! empty( $s['total'] ) ) {
			$h .= self::titre_section( __( 'Your site at a glance', 'hack-the-seo' ) );
			$h .= '<tr><td style="padding:0 24px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>';
			$cases = array(
				array( (int) $s['vert'], '#059669', __( 'pages score 80 or more', 'hack-the-seo' ) ),
				array( (int) $s['moyen'], '#d97706', __( 'pages score 50 to 79', 'hack-the-seo' ) ),
				array( (int) $s['faible'], '#dc2626', __( 'pages score under 50', 'hack-the-seo' ) ),
			);
			foreach ( $cases as $cas ) {
				$h .= '<td width="33%" valign="top" style="padding:6px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f8fd;border:1px solid #e7e7f3;border-radius:10px"><tr><td style="padding:12px 14px">';
				$h .= '<div style="font-size:22px;line-height:26px;font-weight:700;color:' . esc_attr( $cas[1] ) . '">' . esc_html( number_format_i18n( $cas[0] ) ) . '</div>';
				$h .= '<div style="font-size:12px;line-height:16px;color:#4b5563;margin-top:4px">' . esc_html( $cas[2] ) . '</div>';
				$h .= '</td></tr></table></td>';
			}
			$h .= '</tr></table></td></tr>';
			$lignes = self::lignes_sante( $s );
			if ( $lignes ) {
				$h .= '<tr><td style="padding:8px 30px 0 30px">';
				foreach ( $lignes as $ligne ) {
					$h .= '<div style="font-size:14px;line-height:22px;color:#374151">&bull; ' . esc_html( $ligne ) . '</div>';
				}
				$h .= '</td></tr>';
			}
		}
		if ( ! empty( $r['priorites'] ) ) {
			$h .= self::titre_section( __( 'Improve these pages first', 'hack-the-seo' ) );
			$h .= '<tr><td style="padding:0 30px"><div style="font-size:13px;line-height:19px;color:#6b7280;margin-bottom:6px">' . esc_html__( 'AI crawlers read them this week, but their score is low.', 'hack-the-seo' ) . '</div>';
			foreach ( $r['priorites'] as $pid => $p ) {
				$titre = html_entity_decode( wp_strip_all_tags( get_the_title( (int) $pid ) ), ENT_QUOTES, 'UTF-8' );
				if ( '' === trim( $titre ) ) {
					continue;
				}
				$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-bottom:1px solid #f0f0f6"><tr>';
				$h .= '<td style="padding:9px 0;font-size:14px;line-height:19px"><a href="' . esc_url( get_permalink( (int) $pid ) ) . '" style="color:#4338ca;text-decoration:none">' . esc_html( $titre ) . '</a></td>';
				// Meme code couleur que la repartition : rouge sous 50, orange de 50 a 69.
				$couleur_score = (int) $p['score'] < 50 ? '#dc2626' : '#d97706';
				$h .= '<td width="90" align="right" style="padding:9px 0;font-size:13px;font-weight:600;color:' . esc_attr( $couleur_score ) . '">' . esc_html( sprintf(
					/* translators: %s: page score out of 100. */
					__( 'score %s/100', 'hack-the-seo' ),
					number_format_i18n( (int) $p['score'] )
				) ) . '</td>';
				$h .= '</tr></table>';
			}
			$h .= '</td></tr>';
		}
		return $h;
	}

	/**
	 * L'e-mail en HTML. Tableaux et styles en ligne : c'est ce que lisent Gmail,
	 * Outlook et les messageries mobiles. Aucune image, aucune police distante.
	 *
	 * @param array  $r      Rapport (build() ou exemple()).
	 * @param string $desabo Lien de desabonnement de CE destinataire.
	 * @param bool   $ajoute Destinataire ajoute par l'administrateur (pas l'administrateur lui-meme).
	 * @return string
	 */
	public static function html( $r, $desabo, $ajoute = false ) {
		$r    = self::normaliser( $r );
		$n    = $r['nombres'];
		$prec = isset( $r['prec'] ) ? (array) $r['prec'] : array();
		$site = self::nom_du_site();
		$lien_tableau = admin_url( 'admin.php?page=hack-the-seo' );

		$h  = '<!DOCTYPE html><html lang="' . esc_attr( str_replace( '_', '-', get_locale() ) ) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title>' . esc_html( $site ) . '</title></head>';
		$h .= '<body style="margin:0;padding:0;background:#f1f2f9;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#1f2937">';

		// Texte d'apercu dans la boite de reception : la premiere phrase.
		if ( ! empty( $r['lignes'][0] ) ) {
			$h .= '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . esc_html( $r['lignes'][0] ) . '</div>';
		}

		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f2f9"><tr><td align="center" style="padding:24px 12px">';
		$h .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden;box-shadow:0 1px 3px rgba(17,24,39,.08)">';

		// Bandeau.
		$h .= '<tr><td bgcolor="#6366f1" style="background:#6366f1;background-image:linear-gradient(135deg,#6366f1,#8b5cf6);padding:26px 30px">';
		$h .= '<div style="font-size:12px;line-height:16px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#e0e7ff">Hack The SEO</div>';
		$h .= '<div style="font-size:22px;line-height:28px;font-weight:700;color:#ffffff;margin-top:6px">' . esc_html__( 'Your week in SEO and AI visibility', 'hack-the-seo' ) . '</div>';
		$h .= '<div style="font-size:14px;line-height:20px;color:#eef2ff;margin-top:6px">' . esc_html( $site ) . ' &middot; ' . esc_html( self::periode( $r ) ) . '</div>';
		$h .= '</td></tr>';

		if ( ! empty( $r['exemple'] ) ) {
			$h .= '<tr><td style="padding:14px 30px 0 30px"><div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:10px 12px;font-size:13px;line-height:18px;color:#9a3412">' . esc_html__( 'Sample report: your site has nothing to report yet, so these figures are examples. Real reports only use your own data.', 'hack-the-seo' ) . '</div></td></tr>';
		}

		// Tuiles.
		$h .= '<tr><td style="padding:18px 24px 0 24px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>';
		$h .= self::tuile( number_format_i18n( (int) $n['ia_passages'] ), __( 'visits by AI crawlers', 'hack-the-seo' ), self::evolution( $n['ia_passages'], isset( $prec['ia_passages'] ) ? $prec['ia_passages'] : 0 ) );
		$h .= self::tuile( number_format_i18n( (int) $n['ia_pages'] ), __( 'pages read by AI', 'hack-the-seo' ), self::evolution( $n['ia_pages'], isset( $prec['ia_pages'] ) ? $prec['ia_pages'] : 0 ) );
		$h .= '</tr><tr>';
		$h .= self::tuile( number_format_i18n( (int) $n['visites_ia'] ), __( 'visitors sent by AI chats', 'hack-the-seo' ), self::evolution( $n['visites_ia'], isset( $prec['visites_ia'] ) ? $prec['visites_ia'] : 0 ) );
		$score_evo = array( 'texte' => '', 'couleur' => '#6b7280' );
		if ( ! empty( $n['score_delta'] ) ) {
			$d         = (int) $n['score_delta'];
			$score_evo = array(
				'texte'   => sprintf(
					/* translators: %s: signed number of points, e.g. +4. */
					__( '%s points this week', 'hack-the-seo' ),
					( $d > 0 ? '+' : '' ) . number_format_i18n( $d )
				),
				'couleur' => $d > 0 ? '#059669' : '#dc2626',
			);
		}
		$h .= self::tuile( ! empty( $n['score'] ) ? number_format_i18n( (int) $n['score'] ) . '/100' : '—', __( 'site visibility score', 'hack-the-seo' ), $score_evo );
		$h .= '</tr></table></td></tr>';

		// Erreurs et redirections : une ligne chacune, seulement si non nulles.
		$extra = array();
		if ( ! empty( $n['erreurs'] ) ) {
			$extra[] = array( '#dc2626', sprintf(
				/* translators: %s: number of new broken links. */
				_n( '%s new broken link found', '%s new broken links found', (int) $n['erreurs'], 'hack-the-seo' ),
				number_format_i18n( (int) $n['erreurs'] )
			) );
		}
		if ( ! empty( $n['redirections'] ) ) {
			$extra[] = array( '#059669', sprintf(
				/* translators: %s: number of visitors caught by redirects. */
				_n( '%s visitor saved from an error page by your redirects', '%s visitors saved from an error page by your redirects', (int) $n['redirections'], 'hack-the-seo' ),
				number_format_i18n( (int) $n['redirections'] )
			) );
		}
		if ( $extra ) {
			$h .= '<tr><td style="padding:10px 30px 0 30px">';
			foreach ( $extra as $e ) {
				$h .= '<div style="font-size:14px;line-height:22px;color:#374151"><span style="display:inline-block;width:8px;height:8px;border-radius:4px;background:' . esc_attr( $e[0] ) . ';margin-right:8px"></span>' . esc_html( $e[1] ) . '</div>';
			}
			$h .= '</td></tr>';
		}

		// Detail par robot.
		if ( ! empty( $r['robots'] ) ) {
			$h  .= self::titre_section( __( 'Which AI crawlers came', 'hack-the-seo' ) );
			$max = max( 1, (int) max( $r['robots'] ) );
			$h  .= '<tr><td style="padding:0 30px">';
			foreach ( $r['robots'] as $slug => $nb ) {
				$nom     = ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'source_label' ) ) ? (string) HTSFree_Impact_Tracker::source_label( $slug ) : ucfirst( (string) $slug );
				$couleur = ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'source_color' ) ) ? (string) HTSFree_Impact_Tracker::source_color( $slug ) : '#6366f1';
				if ( ! preg_match( '/^#[0-9a-fA-F]{3,8}$/', $couleur ) || in_array( strtolower( $couleur ), array( '#fff', '#ffffff' ), true ) ) {
					$couleur = '#6366f1';
				}
				$largeur = max( 2, (int) round( ( (int) $nb ) * 100 / $max ) );
				$h      .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 8px 0"><tr>';
				$h      .= '<td width="130" style="font-size:13px;line-height:18px;color:#374151;padding-right:10px">' . esc_html( $nom ) . '</td>';
				$h      .= '<td><div style="background:#eef0f7;border-radius:4px;height:10px"><div style="width:' . (int) $largeur . '%;background:' . esc_attr( $couleur ) . ';border-radius:4px;height:10px"></div></div></td>';
				$h      .= '<td width="52" align="right" style="font-size:13px;line-height:18px;font-weight:600;color:#1f2937">' . esc_html( number_format_i18n( (int) $nb ) ) . '</td>';
				$h      .= '</tr></table>';
			}
			$h .= '</td></tr>';
		}

		// Pages les plus lues.
		if ( ! empty( $r['pages'] ) ) {
			$h .= self::titre_section( __( 'Pages AI crawlers read the most', 'hack-the-seo' ) );
			$h .= '<tr><td style="padding:0 30px">';
			$rang = 0;
			foreach ( $r['pages'] as $pid => $nb ) {
				$titre = html_entity_decode( wp_strip_all_tags( get_the_title( (int) $pid ) ), ENT_QUOTES, 'UTF-8' );
				if ( '' === trim( $titre ) ) {
					continue;
				}
				++$rang;
				$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-bottom:1px solid #f0f0f6"><tr>';
				$h .= '<td width="26" style="padding:9px 0;font-size:13px;color:#9ca3af">' . (int) $rang . '</td>';
				$h .= '<td style="padding:9px 0;font-size:14px;line-height:19px"><a href="' . esc_url( get_permalink( (int) $pid ) ) . '" style="color:#4338ca;text-decoration:none">' . esc_html( $titre ) . '</a></td>';
				$h .= '<td width="70" align="right" style="padding:9px 0;font-size:13px;color:#4b5563">' . esc_html( sprintf(
					/* translators: %s: number of AI crawler visits on one page. */
					_n( '%s visit', '%s visits', (int) $nb, 'hack-the-seo' ),
					number_format_i18n( (int) $nb )
				) ) . '</td>';
				$h .= '</tr></table>';
			}
			$h .= '</td></tr>';
		}

		$h .= self::bloc_sante( $r );

		// Conseil de la semaine.
		$c  = self::conseil( $r );
		$h .= '<tr><td style="padding:26px 30px 0 30px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef2ff;border-radius:10px"><tr><td style="padding:18px 20px">';
		$h .= '<div style="font-size:12px;line-height:16px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#4f46e5">' . esc_html__( 'Tip of the week', 'hack-the-seo' ) . '</div>';
		$h .= '<div style="font-size:16px;line-height:22px;font-weight:700;color:#1f2937;margin-top:6px">' . esc_html( $c['titre'] ) . '</div>';
		$h .= '<div style="font-size:14px;line-height:21px;color:#374151;margin-top:6px">' . esc_html( $c['texte'] ) . '</div>';
		if ( ! $ajoute ) {
			$h .= '<div style="margin-top:12px"><a href="' . esc_url( $c['lien'] ) . '" style="font-size:14px;font-weight:600;color:#4338ca;text-decoration:none">' . esc_html( $c['bouton'] ) . ' &rarr;</a></div>';
		}
		$h .= '</td></tr></table></td></tr>';

		// v1.1.19 : un destinataire ajoute (le client d'une agence) decouvre le plugin
		// ici. C'est LUI qui choisit d'aller voir : on ne recueille pas son adresse.
		if ( $ajoute ) {
			$h .= '<tr><td style="padding:26px 30px 28px 30px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e7e7f3;border-radius:10px"><tr><td align="center" style="padding:20px">';
			$h .= '<div style="font-size:16px;line-height:22px;font-weight:700;color:#1f2937">' . esc_html__( 'Get this report for your own site', 'hack-the-seo' ) . '</div>';
			$h .= '<div style="font-size:14px;line-height:20px;color:#4b5563;margin-top:6px">' . esc_html__( 'See which AI assistants read your WordPress site, every week, for free.', 'hack-the-seo' ) . '</div>';
			$h .= '<div style="margin-top:14px"><a href="' . esc_url( class_exists( 'HTSFree_Recommend' ) ? HTSFree_Recommend::page_du_plugin( 'report', 'recipient_cta' ) : 'https://hacktheseo.com/free-wordpress-seo-plugin/' ) . '" style="display:inline-block;background:#4f46e5;color:#ffffff;font-size:14px;font-weight:600;text-decoration:none;padding:11px 20px;border-radius:8px">' . esc_html__( 'Get the free plugin', 'hack-the-seo' ) . '</a></div>';
			$h .= '</td></tr></table></td></tr>';
		}

		// Bouton principal : le tableau de bord, pour l'administrateur seulement
		// (un destinataire ajoute n'a pas de compte sur le site).
		if ( ! $ajoute ) {
			$h .= '<tr><td align="center" style="padding:28px 30px 28px 30px"><a href="' . esc_url( $lien_tableau ) . '" style="display:inline-block;background:#4f46e5;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none;padding:12px 22px;border-radius:8px">' . esc_html__( 'Open my dashboard', 'hack-the-seo' ) . '</a></td></tr>';
		}

		// v1.1.19 : la visio offerte, pour l'administrateur seulement. Un destinataire ajoute
		// est le client d'une agence : on ne lui propose rien par-dessus elle.
		$visio = ( ! $ajoute && class_exists( 'HTSFree_Attribution' ) ) ? HTSFree_Attribution::demo_url( 'report_call' ) : '';
		if ( '' !== $visio ) {
			$h .= '<tr><td style="padding:0 30px 28px 30px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e7e7f3;border-radius:10px"><tr><td style="padding:18px 20px">';
			$h .= '<div style="font-size:15px;line-height:21px;font-weight:700;color:#1f2937">' . esc_html__( 'Read this report together, for free', 'hack-the-seo' ) . '</div>';
			$h .= '<div style="font-size:14px;line-height:20px;color:#4b5563;margin-top:6px">' . esc_html__( '20 minutes on video with Eric from Hack The SEO: what AI assistants see of your site, and what to do first. No commitment.', 'hack-the-seo' ) . '</div>';
			$h .= '<div style="margin-top:12px"><a href="' . esc_url( $visio ) . '" style="font-size:14px;font-weight:600;color:#4338ca;text-decoration:none">' . esc_html__( 'Book my free call', 'hack-the-seo' ) . ' &rarr;</a></div>';
			$h .= '</td></tr></table></td></tr>';
		}

		// Pied.
		$h .= '<tr><td style="padding:24px 30px 30px 30px;border-top:1px solid #f0f0f6">';
		$h .= '<div style="font-size:13px;line-height:19px;color:#4b5563">';
		$h .= sprintf(
			/* translators: %s: link to the Hack The SEO plugin page, with the words "Hack The SEO". */
			esc_html__( 'Report prepared by %s, the free WordPress plugin that tracks AI crawlers and makes your site readable by AI assistants.', 'hack-the-seo' ),
			'<a href="' . esc_url( class_exists( 'HTSFree_Recommend' ) ? HTSFree_Recommend::page_du_plugin( 'report', $ajoute ? 'recipient' : 'admin' ) : 'https://hacktheseo.com/free-wordpress-seo-plugin/' ) . '" style="color:#4338ca;text-decoration:none;font-weight:600">Hack The SEO</a>'
		);
		$h .= '</div>';
		if ( $ajoute ) {
			$h .= '<div style="font-size:12px;line-height:17px;color:#6b7280;margin-top:12px">' . esc_html( sprintf(
				/* translators: %s: site name. */
				__( 'You receive this report because the administrator of %s added your address.', 'hack-the-seo' ),
				$site
			) ) . '</div>';
		} else {
			$h .= '<div style="font-size:12px;line-height:17px;color:#6b7280;margin-top:12px">' . esc_html__( 'Sent by your own site, from your own server. Nothing was sent anywhere else.', 'hack-the-seo' ) . '</div>';
		}
		$h .= '<div style="font-size:12px;line-height:17px;margin-top:6px"><a href="' . esc_url( $desabo ) . '" style="color:#6b7280">' . esc_html__( 'Unsubscribe from this report', 'hack-the-seo' ) . '</a></div>';
		$h .= '</td></tr>';

		$h .= '</table></td></tr></table></body></html>';
		return $h;
	}

	/**
	 * La version texte, jointe a l'HTML : lue par les messageries qui n'affichent
	 * pas l'HTML, et prise en compte par les filtres anti-spam.
	 *
	 * @param array  $r      Rapport.
	 * @param string $desabo Lien de desabonnement de CE destinataire.
	 * @param bool   $ajoute Destinataire ajoute par l'administrateur.
	 * @return string
	 */
	public static function texte( $r, $desabo, $ajoute = false ) {
		$r  = self::normaliser( $r );
		$t  = self::nom_du_site() . ' — ' . self::periode( $r ) . "\n\n";
		$t .= implode( "\n", array_map( function ( $l ) { return '- ' . $l; }, (array) $r['lignes'] ) );
		$s  = $r['sante'];
		if ( ! empty( $s['total'] ) ) {
			$t .= "\n\n" . __( 'Your site at a glance', 'hack-the-seo' ) . "\n";
			foreach ( self::lignes_sante( $s ) as $ligne ) {
				$t .= '- ' . $ligne . "\n";
			}
		}
		$c  = self::conseil( $r );
		$t .= "\n\n" . __( 'Tip of the week', 'hack-the-seo' ) . "\n" . $c['titre'] . "\n" . $c['texte'] . "\n";
		if ( ! $ajoute ) {
			$t .= "\n" . __( 'See the detail in your dashboard:', 'hack-the-seo' ) . "\n";
			$t .= class_exists( 'HTSFree_Attribution' )
				? HTSFree_Attribution::interne( 'report', 'hack-the-seo' )
				: admin_url( 'admin.php?page=hack-the-seo' );
			$t .= "\n";
			// v1.1.19 : la visio offerte (administrateur seulement, comme dans la version HTML).
			$visio = class_exists( 'HTSFree_Attribution' ) ? HTSFree_Attribution::demo_url( 'report_call' ) : '';
			if ( '' !== $visio ) {
				$t .= "\n" . __( 'Read this report together, for free: 20 minutes on video with Eric from Hack The SEO. Book here:', 'hack-the-seo' ) . "\n" . $visio . "\n";
			}
		}
		$t .= "\n" . __( 'To stop receiving this email, open this link:', 'hack-the-seo' ) . "\n" . $desabo . "\n";
		return $t;
	}

	/* ------------------------------------------------------------------ */
	/* Les destinataires                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Destinataires ajoutes, adresse => jeton.
	 *
	 * @return array<string,string>
	 */
	public static function destinataires_ajoutes() {
		$d = get_option( self::OPT_DEST, array() );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Enregistre la liste saisie dans les reglages : une adresse par ligne (ou
	 * separees par des virgules). Adresses invalides et doublons ecartes,
	 * adresse d'administration ecartee (elle recoit deja le rapport), plafond de
	 * MAX_DEST. Un destinataire deja present garde son jeton : son lien de
	 * desabonnement reste valable.
	 *
	 * @param string $saisie Texte brut du champ.
	 * @return array<string,string> La liste enregistree.
	 */
	public static function enregistrer_destinataires( $saisie ) {
		$anciens = self::destinataires_ajoutes();
		$admin   = strtolower( (string) get_option( 'admin_email' ) );
		$liste   = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $saisie ) as $a ) {
			$a = strtolower( sanitize_email( $a ) );
			if ( '' === $a || ! is_email( $a ) || $a === $admin || isset( $liste[ $a ] ) ) {
				continue;
			}
			$liste[ $a ] = isset( $anciens[ $a ] ) ? (string) $anciens[ $a ] : wp_generate_password( 32, false, false );
			if ( count( $liste ) >= self::MAX_DEST ) {
				break;
			}
		}
		update_option( self::OPT_DEST, $liste, false );
		return $liste;
	}

	/* ------------------------------------------------------------------ */
	/* L'envoi                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Le cron. SEUL proprietaire des effets de bord : il construit, decide,
	 * envoie, puis ecrit l'etat. build() reste pure.
	 */
	public static function run_cron() {
		if ( ! self::actif() ) {
			return false;
		}
		$r    = self::build();
		$prec = get_option( self::OPT_LAST, array() );

		// Deja envoye pour cette semaine : deux visites simultanees peuvent
		// declencher le cron, et un cron WordPress ne part que si quelqu'un
		// passe. La cle de semaine est le garde-fou.
		if ( isset( $prec['cle'] ) && $prec['cle'] === $r['cle'] ) {
			return false;
		}

		// Rien a dire : on n'envoie pas, mais on memorise quand meme le cumul,
		// sinon la premiere semaine parlante compterait depuis l'origine.
		self::ecrire_livre( $r );
		if ( empty( $r['notable'] ) ) {
			$r['envoye'] = false;
			update_option( self::OPT_LAST, $r, false );
			return false;
		}

		$envoye = self::envoyer( $r );
		$r['envoye'] = $envoye;
		if ( $envoye ) {
			// v1.1.19 : date d'envoi, lue par la demande d'avis (HTSFree_Growth), dont le
			// palier en cache est recalcule tout de suite.
			$r['envoye_le'] = time();
			delete_transient( 'htsfree_growth_milestone' );
		}
		update_option( self::OPT_LAST, $r, false );
		return $envoye;
	}

	/**
	 * Memorise les cumuls de la semaine, pour que la suivante mesure un delta.
	 *
	 * @param array $r Rapport.
	 */
	private static function ecrire_livre( $r ) {
		update_option( self::OPT_LEDGER, array(
			'cle'           => $r['cle'],
			'redirect_hits' => isset( $r['nombres']['redirect_cumul'] ) ? (int) $r['nombres']['redirect_cumul'] : 0,
		), false );
	}

	/**
	 * Objet de l'e-mail : le chiffre de la semaine, quand il y en a un.
	 *
	 * @param array $r Rapport.
	 * @return string
	 */
	public static function sujet( $r ) {
		$r   = self::normaliser( $r );
		$nom = self::nom_du_site();
		$n   = (int) ( isset( $r['nombres']['ia_passages'] ) ? $r['nombres']['ia_passages'] : 0 );
		if ( $n > 0 ) {
			return sprintf(
				/* translators: 1: site name, 2: number of AI crawler visits during the week. */
				_n( '[%1$s] Your week: AI crawlers read your site %2$s time', '[%1$s] Your week: AI crawlers read your site %2$s times', $n, 'hack-the-seo' ),
				$nom,
				number_format_i18n( $n )
			);
		}
		/* translators: %s: site name. */
		return sprintf( __( '[%s] Your week in SEO', 'hack-the-seo' ), $nom );
	}

	/**
	 * Envoie l'e-mail a l'administrateur et aux destinataires ajoutes, chacun
	 * avec SON lien de desabonnement.
	 *
	 * @param array  $r          Rapport.
	 * @param bool   $admin_seul Envoi d'essai : un seul destinataire, sans les destinataires ajoutes.
	 * @param string $vers       Envoi d'essai : adresse de la personne connectee. Le bouton dit
	 *                           « M'envoyer » : l'adresse d'administration du site peut etre celle
	 *                           d'un associe (mesure sur un site de preproduction, le 24/09).
	 * @return bool Vrai si au moins un e-mail est parti.
	 */
	public static function envoyer( $r, $admin_seul = false, $vers = '' ) {
		$r      = self::normaliser( $r );
		$envois = array();
		$admin  = ( $admin_seul && is_email( $vers ) ) ? $vers : get_option( 'admin_email' );
		// L'administrateur recoit le rapport s'il y est abonne ; l'essai, lui, part toujours.
		if ( is_email( $admin ) && ( $admin_seul || self::admin_abonne() ) ) {
			$envois[] = array( $admin, self::url_desabonnement(), false );
		}
		if ( ! $admin_seul ) {
			foreach ( self::destinataires_ajoutes() as $adresse => $jeton ) {
				if ( is_email( $adresse ) ) {
					$envois[] = array( $adresse, self::url_desabonnement( $jeton ), true );
				}
			}
		}
		if ( ! $envois ) {
			return false;
		}

		$sujet = self::sujet( $r );
		if ( ! empty( $r['exemple'] ) || $admin_seul ) {
			/* translators: %s: email subject. */
			$sujet = sprintf( __( '[Test] %s', 'hack-the-seo' ), $sujet );
		}

		$au_moins_un = false;
		foreach ( $envois as $envoi ) {
			list( $dest, $desabo, $ajoute ) = $envoi;
			$texte = self::texte( $r, $desabo, $ajoute );
			// Version texte jointe (multipart/alternative) : posee sur l'objet
			// PHPMailer de CET envoi, puis retiree.
			$alt = function ( $phpmailer ) use ( $texte ) {
				$phpmailer->AltBody = $texte; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- propriete de PHPMailer.
			};
			add_action( 'phpmailer_init', $alt );
			// v1.1.18 : desabonnement standard (RFC 8058) : les messageries l'affichent en un
			// bouton et l'appellent en POST, jamais en ouvrant simplement le lien.
			$entetes = array(
				'Content-Type: text/html; charset=UTF-8',
				'List-Unsubscribe: <' . $desabo . '>',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			);
			$ok = (bool) wp_mail( $dest, $sujet, self::html( $r, $desabo, $ajoute ), $entetes );
			remove_action( 'phpmailer_init', $alt );
			$au_moins_un = $au_moins_un || $ok;
		}
		return $au_moins_un;
	}

	/* ------------------------------------------------------------------ */
	/* Apercu et essai (reglages)                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Le rapport a montrer : la semaine fermee, ou l'exemple si elle n'a rien a dire.
	 *
	 * @return array
	 */
	private static function rapport_a_montrer() {
		$r = self::build();
		return empty( $r['notable'] ) ? self::exemple() : $r;
	}

	/**
	 * Apercu dans le navigateur (lien des reglages). Rien n'est envoye.
	 */
	public static function handle_preview() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hack-the-seo' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'htsfree_wr_preview' );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::html( self::rapport_a_montrer(), '#', false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() echappe chaque valeur dynamique (esc_html, esc_url, esc_attr).
		exit;
	}

	/**
	 * Envoi d'essai a la personne connectee seulement (bouton des reglages).
	 */
	public static function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hack-the-seo' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'htsfree_wr_test' );
		$ok = self::envoyer( self::rapport_a_montrer(), true, (string) wp_get_current_user()->user_email );
		wp_safe_redirect( add_query_arg(
			array(
				'page'            => 'htsfree-seo-settings',
				'stab'            => 'ai',
				'htsfree_wr_test' => $ok ? '1' : '0',
			),
			admin_url( 'admin.php' )
		) . '#hts-card-weekly' );
		exit;
	}

	/** @return string URL de l'apercu, avec son nonce. */
	public static function url_apercu() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=htsfree_wr_preview' ), 'htsfree_wr_preview' );
	}

	/* ------------------------------------------------------------------ */
	/* Le desabonnement                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Jeton de desabonnement de l'administrateur, cree a la demande et stable ensuite.
	 *
	 * @return string
	 */
	public static function jeton() {
		$j = (string) get_option( self::OPT_TOKEN, '' );
		if ( '' === $j ) {
			$j = wp_generate_password( 32, false, false );
			update_option( self::OPT_TOKEN, $j, false );
		}
		return $j;
	}

	/**
	 * @param string|null $jeton Jeton d'un destinataire ajoute ; null = l'administrateur.
	 * @return string
	 */
	public static function url_desabonnement( $jeton = null ) {
		return add_query_arg(
			array(
				'action' => 'htsfree_wr_unsub',
				'jeton'  => null === $jeton ? self::jeton() : (string) $jeton,
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Desabonnement en un clic depuis l'e-mail.
	 *
	 * Accroche AUSSI sur admin_post_nopriv : le destinataire clique depuis sa
	 * boite, souvent sans session WordPress ouverte. La preuve n'est donc pas un
	 * nonce (qui est lie a une session) mais le jeton, compare en temps
	 * constant. Le jeton de l'administrateur eteint le rapport ; celui d'un
	 * destinataire ajoute retire seulement ce destinataire.
	 */
	public static function handle_unsub() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- le jeton EST la preuve ; un nonce est lie a une session, et ce lien est clique depuis une boite mail.
		$recu    = isset( $_GET['jeton'] ) ? sanitize_text_field( wp_unslash( $_GET['jeton'] ) ) : '';
		$attendu = (string) get_option( self::OPT_TOKEN, '' );

		$qui = '';
		if ( '' !== $recu && '' !== $attendu && hash_equals( $attendu, $recu ) ) {
			$qui = 'admin';
		} elseif ( '' !== $recu ) {
			foreach ( self::destinataires_ajoutes() as $adresse => $jeton ) {
				if ( '' !== (string) $jeton && hash_equals( (string) $jeton, $recu ) ) {
					$qui = (string) $adresse;
					break;
				}
			}
		}
		if ( '' === $qui ) {
			wp_die(
				esc_html__( 'This unsubscribe link is no longer valid.', 'hack-the-seo' ),
				esc_html__( 'Weekly report', 'hack-the-seo' ),
				array( 'response' => 403 )
			);
		}

		/*
		 * v1.1.18 : ouvrir le lien ne desabonne plus, il demande confirmation. Les
		 * antivirus de messagerie d'entreprise ouvrent chaque lien d'un e-mail pour
		 * l'analyser : le rapport s'eteignait sans que personne n'ait clique. Seul
		 * un POST desabonne (bouton ci-dessous, ou desabonnement en un clic de la
		 * messagerie, voir envoyer()).
		 */
		$methode = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' !== $methode ) {
			$page = '<p>' . esc_html__( 'Do you want to stop receiving the weekly report by email?', 'hack-the-seo' ) . '</p>'
				. '<form method="post" action="' . esc_url( self::url_desabonnement( $recu ) ) . '">'
				. '<p><button type="submit" class="button button-primary">' . esc_html__( 'Confirm', 'hack-the-seo' ) . '</button></p>'
				. '</form>';
			wp_die(
				$page, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chaque morceau est echappe ci-dessus (esc_html__, esc_url).
				esc_html__( 'Weekly report', 'hack-the-seo' ),
				array( 'response' => 200 )
			);
		}

		if ( 'admin' !== $qui ) {
			$liste = self::destinataires_ajoutes();
			unset( $liste[ $qui ] );
			update_option( self::OPT_DEST, $liste, false );
			wp_die(
				esc_html__( 'Done. You will not receive this weekly report again.', 'hack-the-seo' ),
				esc_html__( 'Weekly report', 'hack-the-seo' ),
				array( 'response' => 200 )
			);
		}

		update_option( self::OPT_ON, '0' );
		// Les destinataires ajoutes continuent de le recevoir : le cron ne s'arrete
		// que si plus personne n'attend le rapport.
		if ( ! self::actif() ) {
			$suivant = wp_next_scheduled( self::CRON );
			if ( $suivant ) {
				wp_unschedule_event( $suivant, self::CRON );
			}
		}
		wp_die(
			self::actif()
				? esc_html__( 'Done. You will not receive the weekly report again. The other people you added still receive it.', 'hack-the-seo' )
				: esc_html__( 'Done. You will not receive the weekly report again. You can switch it back on from the plugin settings at any time.', 'hack-the-seo' ),
			esc_html__( 'Weekly report', 'hack-the-seo' ),
			array( 'response' => 200 )
		);
	}
}

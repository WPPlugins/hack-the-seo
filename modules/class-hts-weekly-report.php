<?php
/**
 * Rapport hebdomadaire par e-mail — plugin GRATUIT.
 *
 * CE QU'IL FAIT. Une fois par semaine, il regarde la semaine QUI VIENT DE SE
 * FERMER, en tire quelques phrases chiffrees, et les envoie a l'adresse
 * d'administration du site. Rien ne sort vers un tiers : wp_mail() passe par le
 * serveur de messagerie du site. Ce module n'ajoute AUCUN appel wp_remote_*.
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

	const CRON      = 'htsfree_weekly_report';
	const OPT_ON    = 'htsfree_wr_enabled';
	const OPT_LAST  = 'htsfree_wr_last';
	const OPT_LEDGER = 'htsfree_wr_ledger';
	const OPT_TOKEN = 'htsfree_wr_token';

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
	 * Le rapport est ETEINT par defaut.
	 *
	 * Tout le reste du plugin tient sur une promesse : rien ne part sans que
	 * l'utilisateur l'ait allume. IndexNow sort eteint et la fiche en fait un
	 * argument. Expedier un e-mail non sollicite dans le meme paquet
	 * contredirait cette posture dans le meme document.
	 *
	 * Le cout est assume : un rapport qu'il faut aller activer est un rapport
	 * que beaucoup ne verront pas. La case vit dans les reglages, onglet
	 * « AI visibility ».
	 *
	 * @return bool
	 */
	public static function actif() {
		return '1' === (string) get_option( self::OPT_ON, '0' );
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
	 * Construit le rapport de la semaine fermee. Fonction PURE : elle ne touche
	 * a aucune option, n'envoie rien, et peut etre rejouee sans effet de bord.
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
		);

		/*
		 * phpcs:disable sur tout le bloc de mesure. Les avertissements tombent a
		 * l'interieur de requetes multilignes, donc une annotation ligne a ligne
		 * ne les couvre pas — meme traitement que HTSFree_Redirects::get_dashboard_data().
		 *
		 * Justification : les quatre noms de table sont { $wpdb->prefix } suivi
		 * d'un litteral fixe, sans aucune entree utilisateur. Les seules valeurs
		 * variables — les deux bornes de la fenetre — sont liees par des
		 * marqueurs %s dans $wpdb->prepare(). { $vraie } vient de
		 * HTSFree_Redirects::real_404_sql(), qui construit un fragment SQL a
		 * partir d'un alias nettoye par preg_replace et ne prend aucune entree.
		 * Aucun cache : ces quatre requetes tournent une fois par semaine, dans
		 * un cron, jamais sur une requete de visiteur.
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

		// B. Visites humaines arrivees depuis un chat IA.
		$r['nombres']['visites_ia'] = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$tv} WHERE is_ai = 1 AND visited_at >= %s AND visited_at < %s",
			$f['debut'], $f['fin']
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

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$r['lignes']  = self::lignes( $r['nombres'] );
		$r['notable'] = ! empty( $r['lignes'] );
		return $r;
	}

	/**
	 * Les phrases. Chacune ne porte QU'UN seul nombre variable : _n() ne
	 * pluralise qu'un argument, et une phrase a deux nombres produit
	 * « lu 7 fois, sur 1 pages ».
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
	 * Envoie l'e-mail. Texte brut : aucun HTML a faire passer les filtres, et
	 * aucune image distante a charger.
	 *
	 * @param array $r Rapport.
	 * @return bool
	 */
	public static function envoyer( $r ) {
		$dest = get_option( 'admin_email' );
		if ( ! is_email( $dest ) ) {
			return false;
		}
		$nom = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );

		/* translators: %s: site name. */
		$sujet = sprintf( __( '[%s] Your week in SEO', 'hack-the-seo' ), $nom );

		$corps  = implode( "\n", array_map( function ( $l ) { return '- ' . $l; }, $r['lignes'] ) );
		$corps .= "\n\n" . __( 'See the detail in your dashboard:', 'hack-the-seo' ) . "\n";
		$corps .= class_exists( 'HTSFree_Attribution' )
			? HTSFree_Attribution::interne( 'report', 'hack-the-seo' )
			: admin_url( 'admin.php?page=hack-the-seo' );
		$corps .= "\n\n" . __( 'To stop receiving this email, open this link:', 'hack-the-seo' ) . "\n";
		$corps .= self::url_desabonnement();
		$corps .= "\n\n" . __( 'Sent by the Hack The SEO plugin, from your own site. Nothing was sent anywhere else.', 'hack-the-seo' ) . "\n";

		// v1.1.18 : desabonnement standard (RFC 8058) : les messageries l'affichent en un
		// bouton et l'appellent en POST, jamais en ouvrant simplement le lien.
		$entetes = array(
			'List-Unsubscribe: <' . self::url_desabonnement() . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);

		return (bool) wp_mail( $dest, $sujet, $corps, $entetes );
	}

	/* ------------------------------------------------------------------ */
	/* Le desabonnement                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Jeton de desabonnement, cree a la demande et stable ensuite.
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

	/** @return string */
	public static function url_desabonnement() {
		return add_query_arg(
			array(
				'action' => 'htsfree_wr_unsub',
				'jeton'  => self::jeton(),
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
	 * constant.
	 */
	public static function handle_unsub() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- le jeton EST la preuve ; un nonce est lie a une session, et ce lien est clique depuis une boite mail.
		$recu = isset( $_GET['jeton'] ) ? sanitize_text_field( wp_unslash( $_GET['jeton'] ) ) : '';
		$attendu = (string) get_option( self::OPT_TOKEN, '' );

		if ( '' === $attendu || '' === $recu || ! hash_equals( $attendu, $recu ) ) {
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
				. '<form method="post" action="' . esc_url( self::url_desabonnement() ) . '">'
				. '<p><button type="submit" class="button button-primary">' . esc_html__( 'Confirm', 'hack-the-seo' ) . '</button></p>'
				. '</form>';
			wp_die(
				$page, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- chaque morceau est echappe ci-dessus (esc_html__, esc_url).
				esc_html__( 'Weekly report', 'hack-the-seo' ),
				array( 'response' => 200 )
			);
		}

		update_option( self::OPT_ON, '0' );
		$suivant = wp_next_scheduled( self::CRON );
		if ( $suivant ) {
			wp_unschedule_event( $suivant, self::CRON );
		}
		wp_die(
			esc_html__( 'Done. You will not receive the weekly report again. You can switch it back on from the plugin settings at any time.', 'hack-the-seo' ),
			esc_html__( 'Weekly report', 'hack-the-seo' ),
			array( 'response' => 200 )
		);
	}
}

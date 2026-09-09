<?php
/**
 * HTS Dashboard Widget : « Robots IA cette semaine ».
 *
 * POURQUOI CE MODULE EXISTE. Avant lui, l'extension n'existait QUE dans son
 * propre menu : aucun widget de tableau de bord, aucun test Site Health, aucune
 * ligne de meta sur l'ecran Extensions. Un administrateur qui n'ouvrait pas le
 * menu Hack The SEO ne recroisait jamais le produit apres l'installation, et
 * toute la retention reposait sur une visite volontaire d'une entree de menu.
 * L'accueil de wp-admin est le seul ecran que tout le monde voit a chaque
 * connexion : c'est la qu'il faut redonner le chiffre.
 *
 * CE QU'IL NE FAIT PAS, et c'est deliberé :
 *  - aucune requete sortante, aucun cookie, aucune telemetrie ;
 *  - aucune promotion, aucun lien vers l'offre payante. Un widget d'accueil qui
 *    vend est exactement ce que la guideline 11 de wordpress.org reproche.
 *    Il donne un chiffre et un lien vers l'ecran qui le detaille, rien d'autre ;
 *  - aucune requete lourde a chaque chargement : le calcul est mis en cache une
 *    heure, et la table peut etre absente sans que rien ne casse.
 *
 * @package HackTheSEO
 * @since   1.1.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Dashboard_Widget {

	const WIDGET_ID = 'htsfree_ai_crawlers';
	const CACHE_KEY = 'htsfree_dashboard_week';
	const CACHE_TTL = HOUR_IN_SECONDS;

	/** Nombre de robots nommes dans le widget. Au-dela, la carte devient une liste. */
	const TOP_BOTS = 3;

	public function init() {
		add_action( 'wp_dashboard_setup', array( $this, 'register' ) );
	}

	/**
	 * Enregistre le widget. Meme capacite que le reste de l'extension
	 * (manage_options) : un contributeur ne doit pas voir les journaux du site.
	 */
	public function register() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Hack The SEO: AI crawlers this week', 'hack-the-seo' ),
			array( $this, 'render' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Mesure
	 * ------------------------------------------------------------------ */

	/**
	 * Deux fenetres de 7 jours consecutives, plus les robots les plus actifs.
	 *
	 * La comparaison porte sur la semaine PRECEDENTE, pas sur une moyenne : un
	 * editeur veut savoir si ca monte ou si ca descend depuis la derniere fois
	 * qu'il a regarde, et il regarde une fois par semaine.
	 *
	 * @return array{ok:bool,cette:int,avant:int,bots:array,depuis:string}
	 */
	private function mesurer() {
		$cache = get_transient( self::CACHE_KEY );
		if ( is_array( $cache ) && isset( $cache['ok'] ) ) {
			return $cache;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'hts_crawls';

		// La table est creee a l'activation, mais un site restaure depuis une
		// sauvegarde partielle peut l'avoir perdue. Sans ce garde-fou, le widget
		// afficherait une erreur SQL sur l'accueil de wp-admin.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verification d'existence, mise en cache par le transient ci-dessous.
		$existe = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $existe !== $table ) {
			$vide = array( 'ok' => false, 'cette' => 0, 'avant' => 0, 'bots' => array(), 'depuis' => '' );
			set_transient( self::CACHE_KEY, $vide, self::CACHE_TTL );
			return $vide;
		}

		// current_time( 'mysql' ) : la colonne crawled_at est ecrite en heure
		// LOCALE du site (impact-tracker), pas en UTC. Comparer a UTC decalerait
		// les deux fenetres du fuseau du site, soit jusqu'a 13 heures.
		$maintenant = current_time( 'mysql' );
		$j7  = gmdate( 'Y-m-d H:i:s', strtotime( $maintenant ) - 7 * DAY_IN_SECONDS );
		$j14 = gmdate( 'Y-m-d H:i:s', strtotime( $maintenant ) - 14 * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} est $wpdb->prefix . 'hts_crawls' (litteral fixe) ; toutes les valeurs comparees sont liees par placeholder ; resultat mis en cache 1 h.
		$cette = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE bot_category = %s AND crawled_at >= %s",
			'ai',
			$j7
		) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- meme justification.
		$avant = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE bot_category = %s AND crawled_at >= %s AND crawled_at < %s",
			'ai',
			$j14,
			$j7
		) );

		/*
		 * LIMIT passe par un marqueur %d, jamais par une concatenation. Coller
		 * une valeur au bout d'une chaine confiee a prepare() casse la promesse
		 * de la requete preparee AUX YEUX DE L'ANALYSE, et Plugin Check le compte
		 * comme une ERREUR, pas comme un avertissement, donc comme un motif de
		 * refus a la revue. Que la valeur soit ici une constante entiere de la
		 * classe n'y change rien : c'est la FORME qui est jugee.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} est un litteral fixe ; toutes les valeurs sont liees.
		$bots = $wpdb->get_results( $wpdb->prepare(
			"SELECT bot_source, COUNT(*) AS n FROM {$table}
			 WHERE bot_category = %s AND crawled_at >= %s
			 GROUP BY bot_source ORDER BY n DESC LIMIT %d",
			'ai',
			$j7,
			self::TOP_BOTS
		), ARRAY_A );

		// Date du tout premier passage : sert a distinguer « le site est calme »
		// de « l'extension vient d'etre installee ». Les deux affichent zero, et
		// ce ne sont pas du tout les memes situations.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- meme justification.
		$depuis = (string) $wpdb->get_var( $wpdb->prepare(
			"SELECT MIN(crawled_at) FROM {$table} WHERE bot_category = %s",
			'ai'
		) );

		// Date du DERNIER passage. Sans elle, un site qui a eu des robots mais
		// aucun cette semaine affiche un « 0 » nu, impossible a distinguer d'une
		// panne de journalisation. C'est le defaut que ce widget est cense fermer.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- meme justification.
		$dernier = (string) $wpdb->get_var( $wpdb->prepare(
			"SELECT MAX(crawled_at) FROM {$table} WHERE bot_category = %s",
			'ai'
		) );

		$out = array(
			'ok'      => true,
			'cette'   => $cette,
			'avant'   => $avant,
			'bots'    => is_array( $bots ) ? $bots : array(),
			'depuis'  => $depuis,
			'dernier' => $dernier,
		);
		set_transient( self::CACHE_KEY, $out, self::CACHE_TTL );
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Rendu
	 * ------------------------------------------------------------------ */

	public function render() {
		$d       = $this->mesurer();
		$ecran   = admin_url( 'admin.php?page=htsfree-visites-ia' );
		$cette   = (int) $d['cette'];
		$avant   = (int) $d['avant'];

		if ( empty( $d['ok'] ) ) {
			echo '<p>' . esc_html__( 'The crawler log is not available yet. It is created the first time an AI crawler reads one of your pages.', 'hack-the-seo' ) . '</p>';
			return;
		}

		echo '<p style="font-size:28px;line-height:1;margin:0 0 6px;font-weight:600">' . esc_html( number_format_i18n( $cette ) ) . '</p>';
		echo '<p style="margin:0 0 10px;color:#646970">'
			. esc_html( _n( 'AI crawler visit in the last 7 days', 'AI crawler visits in the last 7 days', $cette, 'hack-the-seo' ) )
			. '</p>';

		// La comparaison n'a de sens que si la semaine precedente a existe. Sur
		// une extension installee il y a trois jours, « -100 % » ne veut rien
		// dire : on se tait plutot que d'inventer une tendance.
		if ( $avant > 0 ) {
			$delta = $cette - $avant;
			if ( 0 === $delta ) {
				$phrase = __( 'Same as the week before.', 'hack-the-seo' );
			} elseif ( $delta > 0 ) {
				/* translators: %s: number of additional visits compared with the previous week. */
				$phrase = sprintf( __( '%s more than the week before.', 'hack-the-seo' ), number_format_i18n( $delta ) );
			} else {
				/* translators: %s: number of fewer visits compared with the previous week. */
				$phrase = sprintf( __( '%s fewer than the week before.', 'hack-the-seo' ), number_format_i18n( abs( $delta ) ) );
			}
			echo '<p style="margin:0 0 10px">' . esc_html( $phrase ) . '</p>';
		}

		if ( ! empty( $d['bots'] ) ) {
			$noms = array();
			foreach ( $d['bots'] as $b ) {
				$noms[] = sprintf(
					'%s (%s)',
					(string) $b['bot_source'],
					number_format_i18n( (int) $b['n'] )
				);
			}
			echo '<p style="margin:0 0 10px">' . esc_html( implode( ', ', $noms ) ) . '</p>';
		}

		/*
		 * Zero passage cette semaine : DEUX situations tres differentes, qu'un
		 * « 0 » nu confond. Jamais aucun robot depuis l'installation, ou bien
		 * des robots deja venus mais pas ces sept derniers jours. Dans les deux
		 * cas on le dit, sinon l'utilisateur lit une panne la ou il n'y en a pas.
		 */
		if ( 0 === $cette ) {
			$dernier = isset( $d['dernier'] ) ? (string) $d['dernier'] : '';
			if ( '' === (string) $d['depuis'] ) {
				$note = __( 'No AI crawler has read your site yet. This is normal on a new or quiet site. To check that logging works, request one of your pages with an AI user agent.', 'hack-the-seo' );
			} else {
				$note = sprintf(
					/* translators: %s: human readable time difference, for example "3 weeks". */
					__( 'None this week. The last one came %s ago, and everything recorded before that is still on the Analytics screen.', 'hack-the-seo' ),
					human_time_diff( (int) strtotime( $dernier ), (int) current_time( 'timestamp' ) )
				);
			}
			echo '<p style="margin:0 0 10px;color:#646970">' . esc_html( $note ) . '</p>';
		}

		echo '<p style="margin:0"><a href="' . esc_url( $ecran ) . '">'
			. esc_html__( 'See which pages they read', 'hack-the-seo' )
			. '</a></p>';
	}
}

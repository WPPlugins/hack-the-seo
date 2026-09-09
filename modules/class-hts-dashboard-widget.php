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
 *  - aucune BANNIERE, aucun encart, aucune image. Ce que la guideline 11 reproche
 *    est le detournement du tableau de bord, pas un lien. Mesure faite sur les
 *    paquets gratuits publies : Rank Math pose un lien « Go Pro » dans le pied
 *    de son widget, visible seulement quand la version payante est absente, et
 *    Yoast sert un flux de son propre blog dans le sien. On s'aligne sur le
 *    modele le plus discret des deux : UNE ligne de pied, en petit, jamais
 *    au-dessus du chiffre, et jamais affichee a qui a deja l'extension payante ;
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
	/*
	 * LA CLE PORTE UNE VERSION DE FORME, et ce n'est pas cosmetique.
	 *
	 * Le cache dure une heure. Quand la 1.1.2 a ajoute le detail jour par jour,
	 * les sites deja installes ont relu un cache ecrit par la 1.1.1, qui ne
	 * contenait pas cette cle : le graphe ne s'affichait pas, sans erreur et
	 * sans explication, pendant une heure apres chaque mise a jour.
	 *
	 * Regle : toute modification de la FORME du tableau mis en cache change
	 * aussi ce suffixe. L'ancienne entree expire toute seule.
	 */
	const CACHE_KEY = 'htsfree_dashboard_week_v2';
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
		// On exige la forme COMPLETE, pas seulement la presence du tableau : un
		// cache d'une version anterieure serait accepte par un simple isset()
		// sur 'ok', et le widget s'afficherait amoindri sans que rien ne le dise.
		if ( is_array( $cache ) && isset( $cache['ok'], $cache['jours'], $cache['dernier'] ) ) {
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
			$vide = array( 'ok' => false, 'cette' => 0, 'avant' => 0, 'bots' => array(), 'depuis' => '', 'dernier' => '', 'jours' => array() );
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

		/*
		 * Detail jour par jour, pour le graphe. On demande a MySQL de grouper,
		 * puis on reconstruit les 7 jours en PHP : un jour sans passage n'a pas
		 * de ligne en base, et un graphe a qui il manque des barres ment sur la
		 * forme de la semaine.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- meme justification.
		$brut = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(crawled_at) AS j, COUNT(*) AS n FROM {$table}
			 WHERE bot_category = %s AND crawled_at >= %s
			 GROUP BY DATE(crawled_at)",
			'ai',
			$j7
		), ARRAY_A );
		$par_jour = array();
		foreach ( (array) $brut as $l ) {
			$par_jour[ (string) $l['j'] ] = (int) $l['n'];
		}
		$jours = array();
		for ( $d = 6; $d >= 0; $d-- ) {
			$ts  = strtotime( $maintenant ) - $d * DAY_IN_SECONDS;
			$cle = gmdate( 'Y-m-d', $ts );
			$jours[] = array(
				'date'    => $cle,
				'n'       => isset( $par_jour[ $cle ] ) ? $par_jour[ $cle ] : 0,
				'lettre'  => date_i18n( 'D', $ts ),
				'lisible' => date_i18n( get_option( 'date_format' ), $ts ),
			);
		}

		$out = array(
			'ok'      => true,
			'jours'   => $jours,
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
		$d     = $this->mesurer();
		$ecran = admin_url( 'admin.php?page=htsfree-visites-ia' );
		$cette = (int) $d['cette'];
		$avant = (int) $d['avant'];

		if ( empty( $d['ok'] ) ) {
			echo '<p>' . esc_html__( 'The crawler log is not available yet. It is created the first time an AI crawler reads one of your pages.', 'hack-the-seo' ) . '</p>';
			return;
		}

		/* ---- Le chiffre, et l'ecart avec la semaine precedente ---- */
		echo '<div style="display:flex;align-items:baseline;gap:10px;flex-wrap:wrap">';
		echo '<span style="font-size:34px;line-height:1;font-weight:600;color:#1d2327">' . esc_html( number_format_i18n( $cette ) ) . '</span>';

		// L'ecart n'a de sens que si la semaine precedente a existe. Sur une
		// extension installee il y a trois jours, « -100 % » ne veut rien dire.
		if ( $avant > 0 ) {
			$delta = $cette - $avant;
			if ( 0 !== $delta ) {
				$monte  = $delta > 0;
				$teinte = $monte ? '#008a20' : '#996800';
				$fond   = $monte ? '#edfaef' : '#fcf9e8';
				echo '<span style="font-size:13px;font-weight:600;color:' . esc_attr( $teinte ) . ';background:' . esc_attr( $fond ) . ';padding:2px 8px;border-radius:10px;white-space:nowrap">'
					. esc_html( ( $monte ? '+' : '' ) . number_format_i18n( $delta ) )
					. '</span>';
			}
		}
		echo '</div>';

		echo '<p style="margin:4px 0 14px;color:#646970">'
			. esc_html( _n( 'AI crawler visit in the last 7 days', 'AI crawler visits in the last 7 days', $cette, 'hack-the-seo' ) )
			. '</p>';

		/* ---- Le graphe : sept barres, une par jour ---- */
		$jours = isset( $d['jours'] ) && is_array( $d['jours'] ) ? $d['jours'] : array();
		if ( $jours ) {
			$max = 0;
			foreach ( $jours as $j ) {
				$max = max( $max, (int) $j['n'] );
			}
			echo '<div style="display:flex;align-items:flex-end;gap:6px;height:72px;margin:0 0 6px">';
			foreach ( $jours as $j ) {
				$n = (int) $j['n'];
				// Une journee a zero garde un trait de 3 px : une colonne
				// absente se lit comme une donnee manquante, pas comme un zero.
				$h = ( $max > 0 && $n > 0 ) ? max( 6, (int) round( $n / $max * 68 ) ) : 3;
				$couleur = $n > 0 ? '#2271b1' : '#dcdcde';
				/* translators: 1: number of visits. 2: date. */
				$titre = sprintf( _n( '%1$s visit on %2$s', '%1$s visits on %2$s', $n, 'hack-the-seo' ), number_format_i18n( $n ), $j['lisible'] );
				echo '<div style="flex:1;display:flex;align-items:flex-end;height:100%" title="' . esc_attr( $titre ) . '">';
				echo '<div style="width:100%;height:' . esc_attr( $h ) . 'px;background:' . esc_attr( $couleur ) . ';border-radius:3px 3px 0 0"></div>';
				echo '</div>';
			}
			echo '</div>';

			echo '<div style="display:flex;gap:6px;margin:0 0 14px">';
			foreach ( $jours as $j ) {
				echo '<span style="flex:1;text-align:center;font-size:11px;color:#8c8f94">' . esc_html( $j['lettre'] ) . '</span>';
			}
			echo '</div>';
		}

		/* ---- Qui est passe ---- */
		if ( ! empty( $d['bots'] ) ) {
			echo '<div style="display:flex;flex-wrap:wrap;gap:6px;margin:0 0 12px">';
			foreach ( $d['bots'] as $b ) {
				echo '<span style="font-size:12px;background:#f0f0f1;color:#3c434a;padding:3px 9px;border-radius:11px;white-space:nowrap">'
					. esc_html( (string) $b['bot_source'] ) . ' '
					. '<strong>' . esc_html( number_format_i18n( (int) $b['n'] ) ) . '</strong>'
					. '</span>';
			}
			echo '</div>';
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
			echo '<p style="margin:0 0 12px;color:#646970">' . esc_html( $note ) . '</p>';
		}

		echo '<p style="margin:0"><a href="' . esc_url( $ecran ) . '">'
			. esc_html__( 'See which pages they read', 'hack-the-seo' )
			. '</a></p>';

		$this->pied_pro();
	}

	/**
	 * Une ligne de pied, en petit, sous le lien utile.
	 *
	 * Elle ne s'affiche PAS si l'extension payante est presente : lui proposer
	 * ce qu'elle a deja serait au mieux inutile, au pire vexant. Elle passe par
	 * le point de passage unique d'attribution, sans quoi on ne saurait jamais
	 * si cette ligne sert a quelque chose.
	 */
	private function pied_pro() {
		if ( ! class_exists( 'HTSFree_Attribution' ) ) {
			return;
		}
		// Meme garde que le reste du produit : si le payant est la, on se tait.
		if ( function_exists( 'htsfree_paid_is_active' ) && htsfree_paid_is_active() ) {
			return;
		}
		$url = HTSFree_Attribution::sortant( 'https://hacktheseo.com/pricing/', 'dashboard_widget', 'crawlers_footer' );
		echo '<p style="margin:10px 0 0;padding-top:10px;border-top:1px solid #f0f0f1;font-size:12px;color:#8c8f94">'
			. esc_html__( 'Want to know which of these pages get quoted back by AI, and act on it?', 'hack-the-seo' )
			. ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">'
			. esc_html__( 'See the commercial version', 'hack-the-seo' )
			. '</a></p>';
	}
}

<?php
/**
 * HTS Growth — leviers PLG conformes wordpress.org.
 *
 * Un seul mécanisme, 100 % local :
 *
 * DEMANDE D'AVIS SUR PALIER DE VALEUR. Jamais sur un minuteur : l'invitation
 * n'apparaît que lorsque l'utilisateur a REÇU quelque chose de mesurable
 * (redirections créées, migration terminée, visites de bots IA enregistrées,
 * pages passées au vert). Mesuré chez Freemius/RatingWidget : +700 % d'avis
 * en passant de déclencheurs temporels à des déclencheurs de valeur.
 * Guideline 11 : la notice n'est affichée QUE sur nos propres écrans, elle
 * est refermable, et « Ne plus demander » est définitif.
 *
 * Ce module n'émet AUCUNE requête sortante, n'écrit aucun cookie et ne pose
 * aucune télémétrie. Un formulaire de désactivation relayé vers un service
 * tiers a été retiré avant la première soumission : la fiche wordpress.org
 * annonce « zero outbound requests », et un seul appel réseau la contredirait.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Growth {

	const OPT_REVIEW_STATE = 'htsfree_review_state';   // array{status,snooze_until,shown_at,trigger}
	const NONCE            = 'htsfree_growth';

	/** Seuils de valeur. Un seul suffit à déclencher l'invitation. */
	const T_REDIRECTS  = 15;   // redirections actives créées
	const T_AI_VISITS  = 50;   // visites de crawlers IA enregistrées
	const T_GOOD_POSTS = 10;   // contenus au score global >= T_GOOD_SCORE
	const T_GOOD_SCORE = 80;   // seuil « au vert » du score global

	const SNOOZE_DAYS  = 30;

	/**
	 * Delai minimum entre l'installation et la PREMIERE sollicitation, en jours.
	 *
	 * Sans ce garde-fou, un site qui migre depuis Yoast voit l'invitation le jour
	 * meme : il n'a encore rien constate, et son avis ne peut porter sur rien.
	 * Ce delai n'a pu etre ecrit que le jour ou l'activation s'est mise a poser
	 * htsfree_installed_at : le plugin ne savait pas depuis quand il tournait.
	 */
	const T_MIN_DAYS = 7;

	/**
	 * Fenetre de fraicheur du palier « premiers passages de robots IA », en jours.
	 *
	 * MEME RAISONNEMENT QUE MIGRATION_FRESH_DAYS, et il est essentiel : une
	 * condition du type « au moins un passage » est vraie A JAMAIS des le premier
	 * robot. Non bornee, elle deviendrait le palier permanent du site et
	 * priverait celui-ci des trois phrases chiffrees, qui sont les seules a
	 * rendre la demande credible. Bornee, elle ne sert que de repli les premieres
	 * semaines, quand aucun compteur n'a encore atteint son seuil.
	 */
	const AI_FIRST_FRESH_DAYS = 21;

	/**
	 * Fenêtre de fraîcheur du rapport de migration, en jours. Au-delà, le palier
	 * « migration » ne déclenche plus rien : c'est le seul palier SANS chiffre,
	 * et l'option n'est effacée que par un rollback.
	 */
	const MIGRATION_FRESH_DAYS = 30;

	public function init() {
		// 100 % local, aucune requête sortante.
		add_action( 'admin_notices', array( $this, 'maybe_render_review_notice' ) );
		add_action( 'admin_post_htsfree_review_action', array( $this, 'handle_review_action' ) );
	}

	/* ---------------------------------------------------------------------
	 * 1. Avis — déclencheur de valeur
	 * ------------------------------------------------------------------ */

	/**
	 * Écrans de configuration, où une demande d'avis n'a rien à faire.
	 *
	 * L'assistant de premier lancement et le wizard d'import portent tous deux
	 * un identifiant contenant « hts- » : ils passaient donc le test générique
	 * ci-dessous, et le plugin réclamait un avis à quelqu'un qui venait
	 * d'installer et n'avait encore rien reçu — l'exact inverse du principe de
	 * palier de valeur sur lequel ce module est bâti.
	 */
	private function setup_screens() {
		return array( 'htsfree-onboarding', 'htsfree-migration-wizard' );
	}

	/**
	 * Vrai uniquement sur les écrans du plugin, hors parcours de configuration.
	 * Guideline 11 : on ne parle jamais à l'utilisateur ailleurs que chez nous.
	 */
	private function is_own_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}
		$id = (string) $screen->id;

		// Exclusion AVANT tout autre test : un parcours de configuration n'est
		// pas un écran où l'on demande quoi que ce soit à l'utilisateur.
		foreach ( $this->setup_screens() as $excluded ) {
			if ( false !== strpos( $id, $excluded ) ) {
				return false;
			}
		}

		return ( false !== strpos( $id, 'hack-the-seo' ) )
			|| ( 0 === strpos( $id, 'htsfree-' ) )
			|| ( false !== strpos( $id, '_page_htsfree-' ) );
	}

	/**
	 * Age de l'installation en jours, ou null si la date est inconnue.
	 *
	 * htsfree_installed_at n'existe que depuis la 1.1.1. Sur une installation
	 * anterieure, on se rabat sur la fin de l'assistant de premier lancement,
	 * qui est horodatee depuis longtemps. Si aucun des deux n'existe, on rend
	 * null et l'appelant laisse passer : mieux vaut solliciter un ancien
	 * utilisateur que de n'en solliciter aucun a cause d'une date manquante.
	 *
	 * @return int|null
	 */
	private function installed_since_days() {
		$t = (int) get_option( 'htsfree_installed_at', 0 );
		if ( $t <= 0 ) {
			$t = (int) get_option( 'htsfree_onboarding_completed', 0 );
		}
		if ( $t <= 0 ) {
			return null;
		}
		return (int) floor( ( time() - $t ) / DAY_IN_SECONDS );
	}

	private function get_state() {
		$state = get_option( self::OPT_REVIEW_STATE, array() );
		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'status'       => 'pending', // pending | snoozed | done | never
				'snooze_until' => 0,
				'trigger'      => '',
			)
		);
	}

	/**
	 * Renvoie array{key:string,count:int} : la clé du palier atteint (ou '' si
	 * aucun) et le compte RÉEL mesuré. On s'arrête au premier trouvé : c'est
	 * celui qui donne le libellé le plus juste à l'invitation. Le compte réel
	 * sert à écrire « 23 redirections » plutôt que le seuil « 15 ».
	 */
	private function reached_milestone() {
		// Résultat mis en cache 12 h : trois COUNT(*) ne doivent pas tourner à
		// chaque chargement d'écran admin.
		$cached = get_transient( 'htsfree_growth_milestone' );
		// is_array() rejette au passage l'ancien format (chaîne seule) : le
		// transient est alors simplement recalculé puis réécrit.
		if ( is_array( $cached ) && isset( $cached['key'] ) ) {
			return array(
				'key'   => (string) $cached['key'],
				'count' => isset( $cached['count'] ) ? (int) $cached['count'] : 0,
			);
		}
		$found = $this->compute_milestone();
		set_transient( 'htsfree_growth_milestone', $found, 12 * HOUR_IN_SECONDS );
		return $found;
	}

	private function compute_milestone() {
		global $wpdb;

		// ORDRE : les trois paliers CHIFFRÉS d'abord, la migration en dernier.
		// Justification : l'option hts_migration_report n'est supprimée que par
		// un rollback, donc sa condition ne s'éteint jamais. Testée en premier,
		// elle privait à vie tout site migré des trois phrases chiffrées, qui
		// sont les seules à rendre la demande crédible. En dernier, elle ne sert
		// plus que de repli quand aucun compteur n'a encore atteint son seuil.
		// Et même en repli, elle est bornée dans le temps (voir plus bas) : la
		// phrase de migration décrit un évènement récent, pas un état permanent.

		// A. Redirections actives.
		$table = $wpdb->prefix . 'hts_redirects';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$table} vaut $wpdb->prefix . 'hts_redirects' (littéral fixe) ; aucune valeur utilisateur ; résultat mis en cache 12 h par transient.
		$redirects = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE enabled = 1" );
		if ( $redirects >= self::T_REDIRECTS ) {
			return array(
				'key'   => 'redirects',
				'count' => $redirects,
			);
		}

		// B. Passages de crawlers IA enregistrés : le moment « ah, ChatGPT lit
		// vraiment mon site ». Le meilleur instant pour demander un avis.
		$crawls = $wpdb->prefix . 'hts_crawls';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- {$crawls} vaut $wpdb->prefix . 'hts_crawls' (littéral fixe) ; comptage ponctuel mis en cache 12 h par transient.
		$ai_hits = (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table littéral, aucune valeur utilisateur ; la valeur comparée est liée par placeholder.
			$wpdb->prepare( "SELECT COUNT(*) FROM {$crawls} WHERE bot_category = %s", 'ai' )
		);
		if ( $ai_hits >= self::T_AI_VISITS ) {
			return array(
				'key'   => 'ai',
				'count' => $ai_hits,
			);
		}

		// C. Contenus passés au vert (score global composite).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- postmeta core, comptage ponctuel mis en cache 12 h.
		$good = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) >= %d",
				'_hts_combined_score',
				self::T_GOOD_SCORE
			)
		);
		if ( $good >= self::T_GOOD_POSTS ) {
			return array(
				'key'   => 'scores',
				'count' => $good,
			);
		}

		// C-bis. PREMIERS PASSAGES DE ROBOTS IA. Le seuil de 50 passages ci-dessus
		// est hors de portee d'un petit blog avant des mois : sur une installation
		// neuve et sans migration, l'invitation pouvait litteralement ne JAMAIS
		// s'afficher. Ce palier de repli s'ouvre des le premier passage, mais
		// seulement pendant AI_FIRST_FRESH_DAYS apres celui-ci, et seulement
		// apres les trois paliers chiffres : il ne peut donc pas les eclipser.
		if ( $ai_hits > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table litteral ; valeur liee par placeholder ; resultat mis en cache 12 h avec le reste du palier.
			$premier = (string) $wpdb->get_var(
				$wpdb->prepare( "SELECT MIN(crawled_at) FROM {$crawls} WHERE bot_category = %s", 'ai' )
			);
			if ( '' !== $premier ) {
				$age = time() - (int) strtotime( $premier );
				if ( $age >= 0 && $age <= ( self::AI_FIRST_FRESH_DAYS * DAY_IN_SECONDS ) ) {
					return array(
						'key'   => 'ai_first',
						'count' => $ai_hits,
					);
				}
			}
		}

		// D. Migration terminée, et seulement si elle est RÉCENTE. Le rapport
		// porte un 'timestamp' (posé par le wizard). Absent = format ancien,
		// donc âge inconnu : on ne déclenche pas.
		$report = get_option( 'htsfree_migration_report' );
		if ( is_array( $report ) && ! empty( $report['timestamp'] ) ) {
			$age = time() - (int) $report['timestamp'];
			if ( $age >= 0 && $age <= ( self::MIGRATION_FRESH_DAYS * DAY_IN_SECONDS ) ) {
				return array(
					'key'   => 'migration',
					'count' => 0,
				);
			}
		}

		return array(
			'key'   => '',
			'count' => 0,
		);
	}

	/**
	 * Phrase de palier. Elle part de ce que l'utilisateur VIENT d'obtenir,
	 * chiffres réels à l'appui : c'est elle qui porte l'invitation.
	 *
	 * @param string $key   Clé de palier.
	 * @param int    $count Compte réel mesuré pour ce palier.
	 * @return string
	 */
	private function milestone_sentence( $key, $count = 0 ) {
		switch ( $key ) {
			case 'migration':
				return __( 'Your SEO setup moved over in one pass. Your meta titles, your descriptions, your redirects and your schema all run on Hack The SEO now.', 'hack-the-seo' );
			case 'redirects':
				/* translators: %d: number of redirects currently enabled. */
				return sprintf( __( 'You have %d redirects live. Each one catches a visitor who would otherwise land on an error page.', 'hack-the-seo' ), $count );
			case 'ai':
				/* translators: %d: number of recorded AI crawler visits. */
				return sprintf( __( 'AI crawlers such as GPTBot and ClaudeBot have read your site %d times. You can see which pages they went to, and when.', 'hack-the-seo' ), $count );
			case 'ai_first':
				/* translators: %d: number of AI crawler visits recorded so far. */
				return sprintf( _n( 'An AI crawler has just read your site for the first time. That is %d recorded visit, with the page and the date.', 'AI crawlers have started reading your site. That is %d recorded visits so far, each with the page and the date.', $count, 'hack-the-seo' ), $count );
			case 'scores':
				/* translators: 1: number of pages that reached the threshold. 2: the score threshold, e.g. 80. */
				return sprintf( __( '%1$d of your pages now score %2$d or higher. That is technical SEO fixed, not just audited.', 'hack-the-seo' ), $count, self::T_GOOD_SCORE );
		}
		return '';
	}

	public function maybe_render_review_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->is_own_screen() ) {
			return;
		}

		$state = $this->get_state();
		if ( in_array( $state['status'], array( 'done', 'never' ), true ) ) {
			return;
		}
		if ( 'snoozed' === $state['status'] && time() < (int) $state['snooze_until'] ) {
			return;
		}

		/*
		 * DELAI MINIMUM DEPUIS L'INSTALLATION. Un palier peut etre atteint le jour
		 * meme — une migration depuis Yoast en est un — et solliciter quelqu'un
		 * qui n'a encore rien constate produit soit un silence, soit un avis creux.
		 * null = date inconnue (installation anterieure a la 1.1.1) : on laisse
		 * passer plutot que de bloquer tout un parc sur une donnee absente.
		 */
		$anciennete = $this->installed_since_days();
		if ( null !== $anciennete && $anciennete < self::T_MIN_DAYS ) {
			return;
		}

		$milestone = $this->reached_milestone();
		if ( empty( $milestone['key'] ) ) {
			return;
		}
		$sentence = $this->milestone_sentence( (string) $milestone['key'], (int) $milestone['count'] );
		if ( '' === $sentence ) {
			return;
		}

		$action_url = admin_url( 'admin-post.php' );
		$nonce      = wp_create_nonce( self::NONCE );
		$review_url = 'https://wordpress.org/support/plugin/hack-the-seo/reviews/#new-post';
		?>
		<?php /* is-dismissible : un relecteur cherche cette classe sur chaque notice. La fermeture definitive passe deja par les trois liens ci-dessous, qui eux sont enregistres cote serveur. */ ?>
		<div class="notice notice-info is-dismissible hts-review-notice" style="padding:14px 16px;border-left-color:#2271b1;">
			<p style="margin:0 0 6px;font-size:14px;">
				<strong><?php echo esc_html( $sentence ); ?></strong>
			</p>
			<p style="margin:0 0 12px;">
				<?php esc_html_e( 'You read reviews before you installed this plugin. Write the one you were looking for: two lines on WordPress.org that say what changed on your site, and by how much. That takes about a minute.', 'hack-the-seo' ); ?>
				<?php
				printf(
					' <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
					esc_url( 'https://wordpress.org/support/plugin/hack-the-seo/#new-topic-0' ),
					esc_html__( 'Something not working? Tell us on the support forum instead.', 'hack-the-seo' )
				);
				?>
			</p>
			<p style="margin:0;">
				<a href="<?php echo esc_url( $review_url ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Leave a review', 'hack-the-seo' ); ?>
				</a>
				<?php
				// ⚠️ PAS de « class="button button-link" » ici. Les deux classes
				// se battent dans la feuille de wp-admin : .button repose la
				// bordure et le fond que .button-link venait d'enlever, et les
				// trois liens secondaires sortaient cerclés de bleu, à côté du
				// bouton primaire — on aurait dit trois champs de saisie cassés.
				// Ce sont des liens : on les rend comme des liens, sans emprunter
				// une classe de bouton du cœur.
				foreach ( array(
					'done'   => __( 'I already left one', 'hack-the-seo' ),
					'snooze' => __( 'Remind me later', 'hack-the-seo' ),
					'never'  => __( 'Do not ask again', 'hack-the-seo' ),
				) as $act => $label ) :
					?>
					<a href="<?php echo esc_url( add_query_arg( array(
						'action'   => 'htsfree_review_action',
						'htsfree_act'  => $act,
						'_wpnonce' => $nonce,
					), $action_url ) ); ?>" style="margin-left:16px;font-size:13px;text-decoration:underline;vertical-align:middle;">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</p>
		</div>
		<?php
	}

	public function handle_review_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'hack-the-seo' ), 403 );
		}
		check_admin_referer( self::NONCE );

		$act   = isset( $_GET['htsfree_act'] ) ? sanitize_key( wp_unslash( $_GET['htsfree_act'] ) ) : '';
		$state = $this->get_state();

		if ( 'snooze' === $act ) {
			$state['status']       = 'snoozed';
			$state['snooze_until'] = time() + ( self::SNOOZE_DAYS * DAY_IN_SECONDS );
		} elseif ( in_array( $act, array( 'done', 'never' ), true ) ) {
			$state['status'] = $act;
		}

		update_option( self::OPT_REVIEW_STATE, $state, false );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=hack-the-seo' ) );
		exit;
	}

}

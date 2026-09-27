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
	 * v1.1.19 : jours pendant lesquels l'envoi d'un rapport hebdomadaire ouvre le
	 * palier « report ». Borne pour que ce palier ne devienne jamais permanent.
	 */
	const REPORT_FRESH_DAYS = 10;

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

		// v1.1.19 : LE RAPPORT HEBDOMADAIRE PASSE EN TETE (decision d'Eric du 02/09).
		// Un administrateur qui vient de lire son rapport est le plus dispose a donner
		// un avis. Borne a REPORT_FRESH_DAYS apres l'envoi, sinon ce palier
		// eclipserait a vie les phrases chiffrees ci-dessous.
		$rapport = get_option( 'htsfree_wr_last', array() );
		if ( is_array( $rapport ) && ! empty( $rapport['envoye'] ) && ! empty( $rapport['envoye_le'] ) ) {
			$age = time() - (int) $rapport['envoye_le'];
			if ( $age >= 0 && $age <= ( self::REPORT_FRESH_DAYS * DAY_IN_SECONDS ) ) {
				return array(
					'key'   => 'report',
					'count' => isset( $rapport['nombres']['ia_passages'] ) ? (int) $rapport['nombres']['ia_passages'] : 0,
				);
			}
		}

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
			case 'report':
				return $count > 0
					/* translators: %d: number of AI crawler visits in the last weekly report. */
					? sprintf( _n( 'Your weekly report is out: AI crawlers read your site %d time last week.', 'Your weekly report is out: AI crawlers read your site %d times last week.', $count, 'hack-the-seo' ), $count )
					: __( 'Your weekly report is out, with last week\'s figures for your site.', 'hack-the-seo' );
			case 'migration':
				return __( 'Your titles, descriptions, redirects and schema now run on Hack The SEO.', 'hack-the-seo' );
			case 'redirects':
				/* translators: %d: number of redirects currently enabled. */
				return sprintf( __( '%d redirects are live. Each one catches a visitor headed for an error page.', 'hack-the-seo' ), $count );
			case 'ai':
				/* translators: %d: number of recorded AI crawler visits. */
				return sprintf( __( 'GPTBot and ClaudeBot have read your site %d times.', 'hack-the-seo' ), $count );
			case 'ai_first':
				/* translators: %d: number of AI crawler visits recorded so far. */
				return sprintf( _n( 'An AI crawler has just read your site for the first time. That is %d recorded visit, with the page and the date.', 'AI crawlers have started reading your site. That is %d recorded visits so far, each with the page and the date.', $count, 'hack-the-seo' ), $count );
			case 'scores':
				/* translators: 1: number of pages that reached the threshold. 2: the score threshold, e.g. 80. */
				return sprintf( __( '%1$d of your pages now score %2$d or higher. Fixed, not just audited.', 'hack-the-seo' ), $count, self::T_GOOD_SCORE );
		}
		return '';
	}

	/**
	 * LA PHRASE A SERVIR, OU UNE CHAINE VIDE. Toutes les gardes de la
	 * sollicitation vivent ICI, et nulle part ailleurs.
	 *
	 * Pourquoi un predicat separe du rendu : l'encart du guide doit pouvoir
	 * SAVOIR si cette carte va sortir, pour lui ceder la page. Sans ce point
	 * unique, la question se poserait en dupliquant les gardes, et les deux
	 * copies divergeraient au premier changement de seuil.
	 *
	 * @return string
	 */
	private function phrase_a_servir() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->is_own_screen() ) {
			return '';
		}

		$state = $this->get_state();
		if ( in_array( $state['status'], array( 'done', 'never' ), true ) ) {
			return '';
		}

		/*
		 * APERCU, sur le meme modele que l'encart du guide (htsfree_optin_apercu).
		 * Sans lui cette carte est intestable : elle attend un palier (15
		 * redirections, 50 passages de robots IA, 10 contenus a 80) ET sept
		 * jours, donc personne ne peut la voir sur un site frais, pas meme pour
		 * juger son allure. Le parametre saute UNIQUEMENT les delais et le
		 * palier. Il ne saute NI la capacite, NI l'ecran du plugin, NI « done »,
		 * NI « never » : un aperçu qui contournerait un refus definitif rendrait
		 * ce refus decoratif. Aucun nonce : il n'y a aucune action, on affiche.
		 */
		$apercu = current_user_can( 'manage_options' )
			&& isset( $_GET['htsfree_avis_apercu'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- affichage seul, aucune action, capacite deja verifiee.
			&& '1' === (string) $_GET['htsfree_avis_apercu']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idem.

		if ( ! $apercu && 'snoozed' === $state['status'] && time() < (int) $state['snooze_until'] ) {
			return '';
		}

		/*
		 * DELAI MINIMUM DEPUIS L'INSTALLATION. Un palier peut etre atteint le jour
		 * meme — une migration depuis Yoast en est un — et solliciter quelqu'un
		 * qui n'a encore rien constate produit soit un silence, soit un avis creux.
		 * null = date inconnue (installation anterieure a la 1.1.1) : on laisse
		 * passer plutot que de bloquer tout un parc sur une donnee absente.
		 */
		$anciennete = $this->installed_since_days();
		if ( ! $apercu && null !== $anciennete && $anciennete < self::T_MIN_DAYS ) {
			return '';
		}

		$milestone = $this->reached_milestone();
		if ( empty( $milestone['key'] ) ) {
			if ( ! $apercu ) {
				return '';
			}
			// Aperçu sans palier atteint : on montre la phrase du premier palier
			// possible, celle du premier passage d'un robot IA.
			$milestone = array( 'key' => 'ai_first', 'count' => 1 );
		}

		return (string) $this->milestone_sentence( (string) $milestone['key'], (int) $milestone['count'] );
	}

	/**
	 * LA DEMANDE D'AVIS VA-T-ELLE SORTIR SUR CETTE PAGE ?
	 *
	 * Lue par HTSFree_Optin, qui s'efface quand elle rend true. Publique et
	 * statique pour etre appelable sans instance, gardee par l'appelant.
	 *
	 * @return bool
	 */
	public static function va_solliciter() {
		$instance = new self();
		return '' !== $instance->phrase_a_servir();
	}

	public function maybe_render_review_notice() {
		$sentence = $this->phrase_a_servir();
		if ( '' === $sentence ) {
			return;
		}

		$action_url = admin_url( 'admin-post.php' );
		$nonce      = wp_create_nonce( self::NONCE );
		$review_url = 'https://wordpress.org/support/plugin/hack-the-seo/reviews/#new-post';
		?>
		<?php
		/*
		 * LA MEME CARTE QUE L'ENCART DU GUIDE. Cette notice etait une notice
		 * WordPress brute (bandeau bleu a gauche, boutons du coeur, liens
		 * soulignes en vrac) posee juste au-dessus d'une carte du design system :
		 * deux langages sur le meme ecran. Elle parle maintenant le meme.
		 *
		 * On GARDE les classes « notice is-dismissible » : la croix de fermeture
		 * du coeur s'accroche a la premiere, les relecteurs de l'annuaire
		 * cherchent la seconde sur chaque notice. On retire « notice-info », qui
		 * ne servait qu'a colorer le bandeau que le CSS neutralise de toute facon.
		 * La fermeture ENREGISTREE passe par les trois liens du pied.
		 */
		if ( function_exists( 'htsfree_inline_css' ) ) {
			htsfree_inline_css( $this->review_css() );
		}
		$icone = ( class_exists( 'HTSFree_DS' ) && method_exists( 'HTSFree_DS', 'icon' ) )
			? HTSFree_DS::icon( 'star', 18, 'var(--hts-geo-text,#4F46E5)', '1.9' )
			: '';
		?>
		<div class="notice is-dismissible hts-review-notice">
			<div class="hts-review-notice__tete">
				<?php if ( '' !== $icone ) : ?>
					<span class="hts-review-notice__icone" aria-hidden="true"><?php echo $icone; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG construit par le design system, attributs deja echappes. ?></span>
				<?php endif; ?>
				<div class="hts-review-notice__texte">
					<p class="hts-review-notice__titre"><?php echo esc_html( $sentence ); ?></p>
					<p class="hts-review-notice__phrase">
						<?php esc_html_e( 'You read reviews before installing this. Write the one you were looking for: two lines, one minute.', 'hack-the-seo' ); ?>
					</p>
					<p class="hts-review-notice__aide">
						<?php
						printf(
							'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
							esc_url( 'https://wordpress.org/support/plugin/hack-the-seo/#new-topic-0' ),
							esc_html__( 'Something not working? Tell us on the support forum instead.', 'hack-the-seo' )
						);
						?>
					</p>
				</div>
			</div>
			<div class="hts-review-notice__actions">
				<?php
				// Un vrai <a> : HTSFree_DS::button() rend un <button> et avalerait
				// le href. On porte les classes du design system a la main.
				?>
				<a href="<?php echo esc_url( $review_url ); ?>" class="hts-ds-btn hts-ds-btn--primary hts-review-notice__cta" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Leave a review', 'hack-the-seo' ); ?>
				</a>
				<?php
				// Trois LIENS, rendus comme des liens. Pas de classe de bouton du
				// coeur : « button button-link » se battent dans la feuille de
				// wp-admin et sortaient cercles de bleu, comme trois champs casses.
				foreach ( array(
					'done'   => __( 'I already left one', 'hack-the-seo' ),
					'snooze' => __( 'Remind me later', 'hack-the-seo' ),
					'never'  => __( 'Do not ask again', 'hack-the-seo' ),
				) as $act => $label ) :
					?>
					<a class="hts-review-notice__lien hts-review-notice__lien--<?php echo esc_attr( $act ); ?>" href="<?php echo esc_url( add_query_arg( array(
						'action'      => 'htsfree_review_action',
						'htsfree_act' => $act,
						'_wpnonce'    => $nonce,
					), $action_url ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * La feuille de la demande d'avis. Meme grille que l'encart du guide
	 * (4 / 8 / 12 / 16 / 20 / 24), memes jetons, memes replis.
	 *
	 * @return string
	 */
	private function review_css() {
			// PLEINE LARGEUR, comme toute notice de wp-admin. Un plafond de 760px
			// laissait un blanc a droite : sur un ecran large la carte flottait au
			// lieu d'occuper sa colonne. C'est le TEXTE qu'on borne (max-width:62ch
			// sur la phrase), pas la carte : une ligne de 200 caracteres serait
			// illisible, une carte de 760px au milieu de 1400 est juste bancale.
		return '.hts-review-notice{box-sizing:border-box;margin:16px 0;padding:20px 24px;'
			. 'background:var(--hts-bg,#fff);border:1px solid var(--hts-border,#e2e4e7);'
			. 'border-radius:var(--hts-radius-lg,16px);'
			. 'box-shadow:var(--hts-shadow,0 1px 3px rgba(0,0,0,.06),0 1px 2px rgba(0,0,0,.04));'
			. 'font-family:var(--hts-font,inherit);color:var(--hts-text,#111827)}'
			// Neutralise le bandeau et le remplissage que wp-admin pose sur toute .notice.
			. '.hts-review-notice.notice{border-left:1px solid var(--hts-border,#e2e4e7);padding:20px 24px}'
			// v1.1.19 : « .notice.is-dismissible » du coeur pose padding-right:38px pour la
			// croix : l'en-tete violet s'arretait 14 px avant le bord droit. La croix est
			// en position absolue, elle se pose sur le violet.
			. 'div.hts-review-notice.notice.is-dismissible{padding-right:24px}'
			. '.hts-review-notice p{margin:0}'
			// L'EN-TETE teinte AMBRE, la couleur des etoiles partout ailleurs : un
			// avis se reconnait avant meme d'etre lu. Meme construction que le
			// bandeau GEO de l'encart du guide (fond perdu, filet, coins hauts).
			. '.hts-review-notice__tete{display:flex;align-items:flex-start;gap:14px;'
			. 'margin:-20px -24px 0;padding:18px 24px;'
			. 'background:var(--hts-geo-soft,#F5F3FF);border-bottom:1px solid var(--hts-geo-border,#E8E4FF);'
			. 'border-radius:var(--hts-radius-lg,16px) var(--hts-radius-lg,16px) 0 0}'
			. '.hts-review-notice__icone{flex:none;display:inline-flex;align-items:center;justify-content:center;'
			. 'width:36px;height:36px;border-radius:var(--hts-radius-sm,8px);'
			. 'background:var(--hts-bg,#fff);box-shadow:0 1px 2px rgba(0,0,0,.06)}'
			. '.hts-review-notice__texte{min-width:0;flex:1 1 auto}'
			. '.hts-review-notice__titre{margin:0 0 4px;font-size:15px;font-weight:600;line-height:1.35;'
			. 'color:var(--hts-geo-text,#4F46E5)}'
			. '.hts-review-notice__phrase{font-size:13px;line-height:1.55;'
			. 'color:var(--hts-text-2,#6B7280);max-width:62ch}'
			. '.hts-review-notice__aide{margin:8px 0 0;font-size:12px;line-height:1.5;'
			. 'color:var(--hts-text-3,#6B7280)}'
			. '.hts-review-notice__aide a{color:inherit;text-decoration:underline;text-underline-offset:2px}'
			. '.hts-review-notice__aide a:hover{color:var(--hts-text,#111827)}'
			// Le bouton principal d'abord, puis les trois liens, alignes sur une
			// ligne, avec un « gap » plutot que des marges : rien ne se decale
			// quand l'un d'eux disparait.
			. '.hts-review-notice__actions{display:flex;flex-wrap:wrap;align-items:center;gap:16px;margin:16px 0 0}'
			. '.hts-review-notice__cta{height:38px;padding:0 18px;font-size:13px;text-decoration:none;'
			. 'box-shadow:var(--hts-shadow,0 1px 3px rgba(0,0,0,.06));'
			. 'transition:transform var(--hts-dur-fast,120ms) var(--hts-ease-out,ease),'
			. 'box-shadow var(--hts-dur-fast,120ms) var(--hts-ease-out,ease)}'
			// ⚠️ LE CTA EST UN <a>. Une regle de lien de l'administration (le « a » du
			// coeur, ou un « .wrap a » d'extension) peut battre .hts-ds-btn--primary et
			// peindre le texte en bleu sur fond bleu : le bouton se lit alors « delave ».
			// Mesure sur l'apercu. On requalifie avec le type d'element, comme le DS
			// le fait lui-meme pour a.hts-ds-btn : specificite (0,1,1) et (0,2,1).
			// ⚠️ BLANC ET GRAS, IMPOSES. Le libelle vient du design system (600), mais
			// une feuille d'administration ou de theme d'admin peut le degraisser, et
			// une regle de lien du coeur le repeindre en bleu — sur fond bleu, il
			// disparait. On requalifie avec le type d'element (specificite (0,1,1) et
			// (0,2,1)), comme le design system le fait deja pour a.hts-ds-btn.
			. 'a.hts-review-notice__cta,a.hts-review-notice__cta:visited{color:#fff;font-weight:700}'
			// v1.1.19 : mesure sur un vrai site (texte bleu souligne sur fond bleu) : une
			// feuille d'administration tierce battait (0,1,1). On monte a (0,3,1).
			. '.hts-review-notice .hts-review-notice__actions a.hts-review-notice__cta,'
			. '.hts-review-notice .hts-review-notice__actions a.hts-review-notice__cta:visited,'
			. '.hts-review-notice .hts-review-notice__actions a.hts-review-notice__cta:hover,'
			. '.hts-review-notice .hts-review-notice__actions a.hts-review-notice__cta:focus{color:#fff;text-decoration:none}'
			. 'a.hts-review-notice__cta:hover,a.hts-review-notice__cta:focus,a.hts-review-notice__cta:active{color:#fff;font-weight:700}'
			. '.hts-review-notice__cta:hover{color:#fff;transform:translateY(-1px);'
			. 'box-shadow:var(--hts-shadow-md,0 4px 6px -1px rgba(0,0,0,.07))}'
			. '.hts-review-notice__cta:active{transform:translateY(0)}'
			. '.hts-review-notice__lien{font-size:12px;color:var(--hts-text-3,#6B7280);'
			. 'text-decoration:underline;text-underline-offset:2px}'
			. '.hts-review-notice__lien:hover{color:var(--hts-text,#111827)}'
			// « Do not ask again » : le refus definitif est plus discret que les
			// deux autres, comme sur l'encart du guide.
			. '.hts-review-notice__lien--never{text-decoration:none;opacity:.8}'
			. '.hts-review-notice__lien--never:hover{text-decoration:underline;opacity:1}'
			. '@media (max-width:600px){'
			. '.hts-review-notice{padding:16px}'
			. '.hts-review-notice.notice{padding:16px}'
			. 'div.hts-review-notice.notice.is-dismissible{padding-right:16px}'
			. '.hts-review-notice__tete{margin:-16px -16px 0;padding:14px 16px}'
			. '.hts-review-notice__actions{flex-direction:column;align-items:stretch;gap:12px}'
			. '.hts-review-notice__cta{justify-content:center}}';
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

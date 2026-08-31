<?php
/**
 * HTS Setup Checklist — carte d'accueil du tableau de bord.
 *
 * UNE carte, DEUX MODES MUTUELLEMENT EXCLUSIFS, arbitrés par le seul drapeau
 * hts_onboarding_done :
 *
 *   MODE A (hts_onboarding_done absent) : un sas. Titre, une phrase, un bouton
 *   « Start setup » vers l'assistant. Zéro item, zéro compteur, zéro barre de
 *   progression.
 *
 *   MODE B (hts_onboarding_done posé) : au plus 3 rappels NON COCHABLES, chacun
 *   rendu seulement si sa condition d'état est vraie, chacun avec son bouton.
 *   La carte ne rend RIEN quand le pool est vide.
 *
 * Les deux modes ne coexistent jamais. L'ancre data-hts-tour="setup" est portée
 * par la carte dans les deux modes (bulle 5 de la visite guidée).
 *
 * 100 % local. Aucune donnée envoyée. Rendu par le tableau de bord via
 * HTS_Setup_Checklist::render(). Aucune nouvelle page de menu.
 *
 * Options lues / écrites (préfixe hts_free_, supprimées par uninstall.php) :
 *   hts_free_setup_dismissed  (int timestamp) — carte masquée volontairement.
 *   hts_free_setup_manual     (array)         — PLUS ÉCRITE. Elle doit rester
 *     dans uninstall.php pour être nettoyée chez les installations 1.0.14 qui
 *     l'ont déjà en base : c'était la case « sitemap coché à la main », le
 *     verrou qui rendait la carte immortelle.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Setup_Checklist {

	const OPT_DISMISSED = 'htsfree_setup_dismissed';
	const NONCE         = 'htsfree_setup';

	public function init() {
		add_action( 'admin_init', array( $this, 'maybe_handle_action' ) );
	}

	/**
	 * Traite le lien « Dismiss », gardé par capability ET nonce, puis redirige
	 * vers le tableau de bord pour qu'un rafraîchissement ne rejoue rien.
	 */
	public function maybe_handle_action() {
		if ( ! isset( $_GET['hts_setup'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['hts_setup'] ) );

		if ( 'dismiss' === $action ) {
			update_option( self::OPT_DISMISSED, time(), false );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=hack-the-seo' ) );
		exit;
	}

	/* ─────────────────────────────────────────────────────────────
	 *  DÉTECTION D'ÉTAT
	 * ───────────────────────────────────────────────────────────── */

	/** Vrai si l'assistant a été atteint jusqu'au bout (ou quitté par « I am done »). */
	private static function onboarding_done() {
		return (bool) get_option( 'htsfree_onboarding_completed' );
	}

	/** Vrai si la page de l'assistant est réellement livrée dans ce build. */
	private static function wizard_available() {
		return function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( 'htsfree-onboarding' );
	}

	private static function is_indexable() {
		return '0' !== (string) get_option( 'blog_public', '1' );
	}

	/** Vrai si le module sitemap sert réellement un /sitemap.xml. */
	private static function sitemap_served() {
		return '1' === (string) get_option( 'htsfree_module_sitemap', '1' );
	}

	private static function organization_done() {
		$social = (array) get_option( 'htsfree_social_profiles', array() );
		foreach ( $social as $v ) {
			if ( '' !== trim( (string) $v ) ) {
				return true;
			}
		}
		return (bool) get_theme_mod( 'custom_logo' );
	}

	private static function author_done() {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return false;
		}
		$fields = array( 'job_title', 'works_for', 'linkedin_url', 'twitter_url' );
		if ( class_exists( 'HTSFree_Author_Schema_Migration' ) ) {
			foreach ( $fields as $f ) {
				if ( '' !== trim( (string) HTSFree_Author_Schema_Migration::get_field( $uid, $f ) ) ) {
					return true;
				}
			}
		}
		return '' !== trim( (string) get_user_meta( $uid, 'description', true ) );
	}

	/* ─────────────────────────────────────────────────────────────
	 *  MODE B — POOL DE RAPPELS (3 maximum, non cochables)
	 * ───────────────────────────────────────────────────────────── */

	/**
	 * Pool ordonné. Chaque entrée : label, cta_url, cta_label, note, external.
	 * Tous les libellés sont des chaînes DÉJÀ traduites dans les 5 langues.
	 *
	 * @return array
	 */
	public static function reminders() {
		$out = array();

		// 1. Fiche auteur — PAR UTILISATEUR (author_done lit l'utilisateur courant).
		if ( ! self::author_done() ) {
			$out[] = array(
				'label'     => __( 'Complete your author profile', 'hack-the-seo' ),
				'cta_url'   => admin_url( 'profile.php' ),
				'cta_label' => __( 'Edit my profile', 'hack-the-seo' ),
			);
		}

		// 2. Sitemap dans Search Console — indétectable côté site, donc jamais
		// coché : on ne l'affiche que tant que le conseil est vrai (un sitemap
		// est réellement servi, et le site n'est pas masqué des moteurs).
		if ( self::sitemap_served() && self::is_indexable() ) {
			$out[] = array(
				'label'     => __( 'Submit your sitemap to Google Search Console', 'hack-the-seo' ),
				'note'      => home_url( '/sitemap.xml' ),
				'cta_url'   => 'https://search.google.com/search-console',
				'cta_label' => __( 'Open Search Console', 'hack-the-seo' ),
				'external'  => true,
			);
		}

		// 3. Profils de marque — SEULE la condition métier arbitre : aucun profil
		// social renseigné et aucun logo. On n'arbitre PAS sur l'existence de
		// hts_social_profiles : cette option est réécrite par l'onglet SEO
		// (seo-settings.php) à CHAQUE enregistrement, même avec les 8 champs
		// vides — et c'est justement l'écran vers lequel pointe le rappel.
		// Le rappel s'éteignait donc sans qu'aucun sameAs n'existe.
		if ( ! self::organization_done() ) {
			$out[] = array(
				'label'     => __( 'Fill in your company details', 'hack-the-seo' ),
				'cta_url'   => admin_url( 'admin.php?page=htsfree-seo-settings' ),
				'cta_label' => __( 'Open SEO settings', 'hack-the-seo' ),
			);
		}

		return array_slice( $out, 0, 3 );
	}

	/**
	 * Vrai si la carte a quelque chose à dire, dans l'un ou l'autre mode.
	 */
	public static function should_show() {
		if ( get_option( self::OPT_DISMISSED ) ) {
			return false;
		}
		if ( ! self::onboarding_done() ) {
			return self::wizard_available(); // mode A : le sas n'a de sens que si l'assistant existe
		}
		$reminders = self::reminders();
		return ! empty( $reminders ); // mode B : la carte se masque d'elle-même
	}

	private static function action_url( $action ) {
		return wp_nonce_url( admin_url( 'admin.php?page=hack-the-seo&hts_setup=' . $action ), self::NONCE );
	}

	private static function dismiss_link() {
		?>
		<a href="<?php echo esc_url( self::action_url( 'dismiss' ) ); ?>" style="font-size:11.5px;font-weight:600;color:var(--hts-text-3);text-decoration:none;white-space:nowrap" title="<?php esc_attr_e( 'Hide this checklist', 'hack-the-seo' ); ?>"><?php esc_html_e( 'Dismiss', 'hack-the-seo' ); ?></a>
		<?php
	}

	/* ─────────────────────────────────────────────────────────────
	 *  RENDU
	 * ───────────────────────────────────────────────────────────── */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) || ! self::should_show() ) {
			return;
		}
		if ( self::onboarding_done() ) {
			self::render_mode_b();
			return;
		}
		self::render_mode_a();
	}

	/**
	 * MODE A — le sas. Un titre, une phrase, un bouton. 21 mots.
	 */
	private static function render_mode_a() {
		$onb_url = admin_url( 'admin.php?page=htsfree-onboarding' );
		?>
		<div class="hts-ds-card" data-hts-tour="setup" style="padding:22px 24px;margin:0 0 20px;display:flex;align-items:center;gap:12px 20px;flex-wrap:wrap">
			<div style="flex:1 1 300px;min-width:0">
				<div style="font-size:15px;font-weight:800;color:var(--hts-text);letter-spacing:-.01em;line-height:1.35"><?php esc_html_e( 'First steps', 'hack-the-seo' ); ?></div>
				<div style="font-size:12px;color:var(--hts-text-3);margin-top:4px;line-height:1.5;max-width:62ch"><?php esc_html_e( 'Set up the few things Hack The SEO cannot guess from your site. Takes about two minutes.', 'hack-the-seo' ); ?></div>
			</div>
			<div style="display:flex;align-items:center;gap:16px;flex-shrink:0;margin-left:auto">
				<?php self::dismiss_link(); ?>
				<a class="hts-ds-btn hts-ds-btn--primary" href="<?php echo esc_url( $onb_url ); ?>" style="white-space:nowrap"><?php esc_html_e( 'Start setup', 'hack-the-seo' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * MODE B — au plus 3 rappels non cochables. Aucun compteur, aucune barre,
	 * aucune case à cocher. 32 mots au pire (3 rappels affichés).
	 */
	private static function render_mode_b() {
		$reminders = self::reminders();
		?>
		<div class="hts-ds-card" data-hts-tour="setup" style="padding:20px 24px;margin:0 0 20px">
			<div style="display:flex;align-items:baseline;justify-content:space-between;gap:8px 16px;flex-wrap:wrap">
				<div style="font-size:15px;font-weight:800;color:var(--hts-text);letter-spacing:-.01em;line-height:1.35"><?php esc_html_e( 'What is next', 'hack-the-seo' ); ?></div>
				<div style="display:flex;align-items:baseline;gap:14px;flex-shrink:0;margin-left:auto">
					<?php
					// Pas de « Commencer la configuration » ici : à ce stade
					// onboarding_done() est vrai par construction, on inviterait
					// donc à démarrer ce que l'utilisateur vient de finir. La
					// chaîne reste employée par le mode d'entrée, aucune
					// traduction ne devient orpheline.
					self::dismiss_link();
					?>
				</div>
			</div>

			<?php foreach ( $reminders as $i => $r ) : ?>
				<div style="display:flex;align-items:center;gap:10px 14px;padding:13px 0 0;margin-top:13px;flex-wrap:wrap;<?php echo 0 === $i ? '' : 'border-top:1px solid var(--hts-border-sub)'; ?>">
					<div style="flex:1 1 240px;min-width:0">
						<div style="font-size:13.5px;font-weight:700;line-height:20px;color:var(--hts-text)"><?php echo esc_html( $r['label'] ); ?></div>
						<?php if ( ! empty( $r['note'] ) ) : ?>
							<div style="font-size:11px;margin-top:6px"><code style="background:var(--hts-surface);border:1px solid var(--hts-border-sub);padding:2px 7px;border-radius:5px;color:var(--hts-text-2)"><?php echo esc_html( $r['note'] ); ?></code></div>
						<?php endif; ?>
					</div>
					<a class="hts-ds-btn hts-ds-btn--sm" href="<?php echo esc_url( $r['cta_url'] ); ?>"<?php echo empty( $r['external'] ) ? '' : ' target="_blank" rel="noopener"'; ?> style="flex-shrink:0;margin-left:auto;white-space:nowrap"><?php echo esc_html( $r['cta_label'] ); ?></a>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}
}

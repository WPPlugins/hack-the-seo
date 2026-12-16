<?php
/**
 * Hack The SEO — carte « Nouveautes » du tableau de bord du plugin (v1.1.24).
 *
 * Regles (directives de wordpress.org sur les avis d'administration) :
 * - seulement sur le tableau de bord du plugin, jamais ailleurs dans l'administration ;
 * - aucun point ni pastille sur le menu de WordPress ;
 * - une carte a la fois, la plus ancienne non vue d'abord ; « J'ai vu » la ferme ;
 * - au plus une carte tous les 30 jours apres la precedente fermee ;
 * - jamais pendant les 14 premiers jours, ni en meme temps qu'une autre demande du plugin
 *   (demande d'avis, offre du guide) ;
 * - une case « Ne plus me montrer les nouveautes » coupe tout, pour ce compte ;
 * - la liste est ecrite dans le plugin : aucune requete sortante, rien n'est telecharge.
 *
 * Une annonce peut presenter une fonction de l'offre payante : elle le dit alors clairement
 * (« Dans Hack The SEO Ultra ») et son lien mene a l'ecran Offres du plugin.
 *
 * @package HackTheSEO
 */

defined( 'ABSPATH' ) || exit;

class HTSFree_Nouveautes {

	/** Meta utilisateur : identifiants des annonces vues. */
	const META = '_htsfree_nouveautes_vues';

	/** Meta utilisateur : horodatage de la derniere carte fermee. */
	const META_LAST = '_htsfree_nouveautes_derniere';

	/** Meta utilisateur : « ne plus montrer ». */
	const META_OFF = '_htsfree_nouveautes_off';

	/** Ecart minimal entre deux cartes. */
	const ESPACE_JOURS = 30;

	const NONCE = 'htsfree_nouveautes';

	/**
	 * Les annonces, de la plus ancienne a la plus recente.
	 *
	 * @return array[]
	 */
	public static function annonces() {
		return array(
			array(
				'id'    => '2026-12-titres',
				'ultra' => false,
				'titre' => __( 'New: Titles & descriptions', 'hack-the-seo' ),
				'texte' => __( 'A new screen lists the pages whose Google title or description can win more clicks, the most useful first. Add your Search Console export (optional) to base it on real searches. Everything stays on your site.', 'hack-the-seo' ),
				'page'  => 'htsfree-titles',
				'bouton' => __( 'Open the list', 'hack-the-seo' ),
			),
			array(
				'id'    => '2026-12-ultra-stats',
				'ultra' => true,
				'titre' => __( 'In Hack The SEO Ultra: what your site brings in', 'hack-the-seo' ),
				'texte' => __( 'Ultra connects Google Analytics and shows, page by page, the contact requests, sales and visits that come from Google and from AI assistants.', 'hack-the-seo' ),
				'page'  => 'htsfree-upgrade',
				'bouton' => __( 'See the plans', 'hack-the-seo' ),
			),
		);
	}

	/**
	 * Accroches.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_htsfree_nouveaute_vue', array( __CLASS__, 'handle_seen' ) );
	}

	/**
	 * Annonces non vues par ce compte.
	 *
	 * @return array[]
	 */
	private static function a_voir() {
		$vues = get_user_meta( get_current_user_id(), self::META, true );
		$vues = is_array( $vues ) ? $vues : array();
		return array_values(
			array_filter(
				self::annonces(),
				function ( $a ) use ( $vues ) {
					return ! in_array( $a['id'], $vues, true );
				}
			)
		);
	}

	/**
	 * La carte a montrer maintenant, ou null.
	 *
	 * @return array|null
	 */
	public static function carte_du_moment() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$uid = get_current_user_id();
		if ( get_user_meta( $uid, self::META_OFF, true ) ) {
			return null;
		}
		$last = (int) get_user_meta( $uid, self::META_LAST, true );
		if ( $last && ( time() - $last ) < self::ESPACE_JOURS * DAY_IN_SECONDS ) {
			return null;
		}
		// Pas pendant les deux premieres semaines : la personne decouvre encore le plugin.
		$installe = (int) get_option( 'htsfree_installed_at', 0 );
		$age      = $installe ? (int) floor( ( time() - $installe ) / DAY_IN_SECONDS ) : 365;
		if ( $age < 14 ) {
			return null;
		}
		// L'offre du guide passe devant tant que la personne n'y a pas repondu (45 jours au plus).
		if ( $age < 45 && class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'etat_guide' ) && '' === HTSFree_Optin::etat_guide() ) {
			return null;
		}
		// Une seule demande a la fois : la demande d'avis passe devant.
		if ( class_exists( 'HTSFree_Growth' ) && method_exists( 'HTSFree_Growth', 'va_solliciter' ) && HTSFree_Growth::va_solliciter() ) {
			return null;
		}
		$liste = self::a_voir();
		return empty( $liste ) ? null : $liste[0];
	}

	/**
	 * Rendu, appele par le tableau de bord du plugin.
	 *
	 * @return void
	 */
	public static function render() {
		$a = self::carte_du_moment();
		if ( null === $a ) {
			return;
		}
		$action = admin_url( 'admin-post.php' );
		?>
		<div class="hts-ds-card" style="margin:0 0 16px;padding:16px 18px;display:flex;gap:14px;align-items:flex-start">
			<div style="flex-shrink:0;margin-top:2px"><?php HTSFree_DS::out( HTSFree_DS::icon( $a['ultra'] ? 'star' : 'lightbulb', 20, 'var(--hts-accent)' ) ); ?></div>
			<div style="flex:1;min-width:0">
				<div style="font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--hts-text-3);margin-bottom:4px"><?php echo esc_html( $a['ultra'] ? __( 'Hack The SEO Ultra (paid)', 'hack-the-seo' ) : __( 'What is new', 'hack-the-seo' ) ); ?></div>
				<div style="font-size:15px;font-weight:700;color:var(--hts-text)"><?php echo esc_html( $a['titre'] ); ?></div>
				<p style="margin:4px 0 12px;font-size:13px;line-height:1.55;color:var(--hts-text-2)"><?php echo esc_html( $a['texte'] ); ?></p>
				<form method="post" action="<?php echo esc_url( $action ); ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:0">
					<input type="hidden" name="action" value="htsfree_nouveaute_vue">
					<input type="hidden" name="id" value="<?php echo esc_attr( $a['id'] ); ?>">
					<?php wp_nonce_field( self::NONCE ); ?>
					<button type="submit" name="aller" value="1" class="hts-ds-btn hts-ds-btn--sm hts-ds-btn--primary"><?php echo esc_html( $a['bouton'] ); ?></button>
					<button type="submit" name="aller" value="0" class="hts-ds-btn hts-ds-btn--sm hts-ds-btn--ghost"><?php esc_html_e( 'Got it', 'hack-the-seo' ); ?></button>
					<label style="font-size:12px;color:var(--hts-text-3);display:flex;gap:6px;align-items:center">
						<input type="checkbox" name="off" value="1"> <?php esc_html_e( 'Do not show me news any more', 'hack-the-seo' ); ?>
					</label>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * « J'ai vu » ou le bouton principal (admin-post).
	 *
	 * @return void
	 */
	public static function handle_seen() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'hack-the-seo' ), 403 );
		}
		check_admin_referer( self::NONCE );
		$id    = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$aller = isset( $_POST['aller'] ) && '1' === sanitize_key( wp_unslash( $_POST['aller'] ) );
		$off   = ! empty( $_POST['off'] );
		$uid   = get_current_user_id();
		$cible = admin_url( 'admin.php?page=hack-the-seo' );
		foreach ( self::annonces() as $a ) {
			if ( sanitize_key( $a['id'] ) !== $id ) {
				continue;
			}
			$vues   = get_user_meta( $uid, self::META, true );
			$vues   = is_array( $vues ) ? $vues : array();
			$vues[] = $a['id'];
			update_user_meta( $uid, self::META, array_values( array_unique( $vues ) ) );
			update_user_meta( $uid, self::META_LAST, time() );
			if ( $aller ) {
				$cible = admin_url( 'admin.php?page=' . $a['page'] );
			}
		}
		if ( $off ) {
			update_user_meta( $uid, self::META_OFF, 1 );
		}
		wp_safe_redirect( $cible );
		exit;
	}
}

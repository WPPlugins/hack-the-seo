<?php
/**
 * Hack The SEO — Écran « Importer depuis un autre plugin SEO » (FR-33 / D9).
 *
 * Partial de RENDU uniquement : la sous-page est déclarée par le loader (slug
 * `htsfree-migration-wizard` → hts_free_render_migration_wizard()), whitelistée
 * SANS entrée de menu permanente. Aucun add_menu_page / add_submenu_page ici.
 *
 * Moteur : modules/class-hts-migration-wizard.php (HTS_Migration_Wizard),
 * 100 % local, aucun appel réseau sortant.
 *
 * Actions AJAX consommées par cet écran — toutes vérifiées présentes dans le
 * moteur extrait, qui contrôle le nonce + manage_options sur chacune via
 * verify_ajax() :
 *   htsfree_wizard_detect            → ajax_detect()
 *   htsfree_wizard_preview_redirects → ajax_preview_redirects()  (dry-run)
 *   htsfree_wizard_import_batch      → ajax_import_batch()
 *   htsfree_wizard_import_redirects  → ajax_import_redirects()
 *   htsfree_wizard_import_globals    → ajax_import_globals()
 *   htsfree_wizard_import_schema     → ajax_import_schema()
 *   htsfree_wizard_apply_takeover    → ajax_apply_takeover()
 *   htsfree_wizard_deactivate        → ajax_deactivate_competitor()
 *   htsfree_wizard_rollback          → ajax_rollback()
 *
 * Le nonce est celui du moteur (HTS_Migration_Wizard::NONCE) : un seul nonce
 * pour tout l'écran, aucune action ne peut diverger de sa contrepartie.
 *
 * @package HackTheSEO
 */
/*
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
 *
 * Ce fichier n'est JAMAIS charge a la portee globale : il est inclus par
 * htsfree_render_partial() (hack-the-seo.php), donc par `require` DEPUIS
 * l'interieur d'une fonction. Ses variables sont locales a cet appel, elles
 * n'entrent jamais dans $GLOBALS. L'analyseur ne peut pas le voir : il traite
 * tout fichier inclus comme un script de portee globale.
 * Verifiable : c'est l'unique chemin d'inclusion de admin/partials/ dans tout
 * l'arbre.
 */


if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Garde explicite : cet écran importe et écrit des données SEO.
if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'You do not have permission to access this page.', 'hack-the-seo' ) );
}

if ( ! class_exists( 'HTSFree_DS' ) && defined( 'HTSFREE_PATH' ) && file_exists( HTSFREE_PATH . 'modules/class-hts-design-system.php' ) ) {
	require_once HTSFREE_PATH . 'modules/class-hts-design-system.php';
}
if ( ! class_exists( 'HTSFree_DS' ) ) {
	echo '<div class="wrap"><p>' . esc_html__( 'The design system is missing, so this screen cannot be displayed.', 'hack-the-seo' ) . '</p></div>';
	return;
}
// Filet : les tokens du DS doivent être présents même si aucun hook
// admin_enqueue_scripts ne les a chargés en amont.
if ( ! wp_style_is( 'htsfree-ds-tokens', 'enqueued' ) ) {
	HTSFree_DS::css();
}

// Sans le moteur, aucun bouton de cet écran n'aurait de contrepartie : on
// refuse d'afficher un assistant décoratif.
if ( ! class_exists( 'HTSFree_Migration_Wizard' ) ) {
	HTSFree_DS::out( HTSFree_DS::page_open() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
	HTSFree_DS::out( HTSFree_DS::hero( __( 'Import from another SEO plugin', 'hack-the-seo' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	HTSFree_DS::out( HTSFree_DS::alert( esc_html__( 'The import module is missing. Reinstall the plugin to restore this screen.', 'hack-the-seo' ), 'danger' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	HTSFree_DS::out( HTSFree_DS::page_close() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	return;
}

$htsfree_nonce = wp_create_nonce( HTSFree_Migration_Wizard::NONCE );
$hts_ajax  = admin_url( 'admin-ajax.php' );
$hts_batch = (int) HTSFree_Migration_Wizard::BATCH_SIZE;

// Sources de redirections externes hors suites SEO (plugin « Redirection » de
// John Godley, Safe Redirect Manager, Simple 301…). Lecture seule.
$hts_redirect_sources = HTSFree_Migration_Wizard::detect_all_redirect_sources();

// Retour de fin de parcours : vers l'onboarding s'il est réellement enregistré,
// sinon vers le tableau de bord. Jamais de lien mort.
//
// AUCUN paramètre d'étape ni de clé : l'onboarding est une page unique, sans
// numérotation. Le lien pointe la page, rien d'autre. (Il portait `hts_key=site`
// pour viser une étape qui n'existe plus ; un paramètre orphelin sur un écran
// sans étapes ne peut que dérouter.)
$hts_from_onboarding = isset( $_GET['from'] ) && 'onboarding' === $_GET['from']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simple aiguillage d'affichage.
$hts_onboarding_url  = $hts_from_onboarding ? menu_page_url( 'htsfree-onboarding', false ) : '';
$hts_done_url        = $hts_onboarding_url ? $hts_onboarding_url : admin_url( 'admin.php?page=hack-the-seo' );
$hts_done_label      = $hts_onboarding_url
	? __( 'Continue setup', 'hack-the-seo' )
	: __( 'Go to the dashboard', 'hack-the-seo' );

// ── Le filet « retour arrière » n'existe que s'il a quelque chose à défaire ──
//
// L'ancien garde se contentait de « l'option de sauvegarde existe ». Il est
// faux dans les deux sens :
//   · HTS_Migration_Wizard::rollback() ne SUPPRIME PAS cette option, donc une
//     fois le retour arrière effectué le bloc restait là, à proposer d'annuler
//     une migration déjà annulée ;
//   · un import qui n'a rien ramené crée quand même la sauvegarde (elle est
//     posée au tout premier lot), donc le bloc s'affichait pour rien.
// On teste désormais ce que le bloc PROMET, mot pour mot :
//   1. « supprime les redirections importées »   → en reste-t-il en base ?
//   2. « rétablit la répartition qui gère quoi » → diffère-t-elle de l'actuelle ?
// Aucune des deux : il n'y a rien à défaire, le bloc n'est pas rendu.
$hts_backup     = get_option( 'htsfree_migration_backup' );
$hts_has_backup = false;
if ( is_array( $hts_backup ) && ! empty( $hts_backup ) ) {
	global $wpdb;
	$hts_rd_table = $wpdb->prefix . 'hts_redirects';
	$hts_rd_left  = 0;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table propre au plugin, nom construit sur $wpdb->prefix et un suffixe en dur ; aucune API cœur pour cette table et aucun cache d'objet applicable. Lecture seule.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hts_rd_table ) ) === $hts_rd_table ) {
		$hts_rd_left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$hts_rd_table} WHERE origin = 'import'" );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$hts_split_now  = class_exists( 'HTSFree_Compat' ) ? get_option( HTSFree_Compat::OPTION, array() ) : array();
	$hts_split_back = ( isset( $hts_backup['compat'] ) && is_array( $hts_backup['compat'] ) ) ? $hts_backup['compat'] : array();
	$hts_has_backup = ( $hts_rd_left > 0 ) || ( $hts_split_back !== $hts_split_now );
}

// Lien profond du bandeau « Aperçu avant import » de l'écran Redirections
// (admin.php?page=htsfree-migration-wizard&source=<slug>&action=preview). Le slug
// y est celui des offres (en tirets) : le moteur le normalise lui-même.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- lecture seule : ouvre une simulation, n'écrit rien.
$hts_deep_preview = ( isset( $_GET['action'], $_GET['source'] ) && 'preview' === $_GET['action'] )
	? sanitize_key( wp_unslash( $_GET['source'] ) )
	: '';
// phpcs:enable WordPress.Security.NonceVerification.Recommended

// Même garde que le bouton « Aperçu » : on n'ouvre la simulation que sur une
// source que le moteur sait traiter. Sans ce test, une source hors périmètre
// (URL bricolée, offre obsolète) partait quand même en AJAX et revenait en
// « Source inconnue » dans un alert() brut.
if ( '' !== $hts_deep_preview && ! HTSFree_Migration_Wizard::is_previewable_source( $hts_deep_preview ) ) {
	$hts_deep_preview = '';
}

/**
 * Cases de reprise en main. Les descriptions décrivent EXACTEMENT ce que fait
 * le plugin gratuit : aucune mention d'analyse IA, de cocon ni de service
 * distant, qui n'existent pas ici.
 */
$hts_takeover_features = array(
	'meta_title' => array(
		__( 'Meta title & description', 'hack-the-seo' ),
		/* translators: %title% and %sitename% are literal SEO variable names shown as-is to the user — NOT printf placeholders. Do not translate them and do not convert them to %%. */
		__( 'Read in cascade: Hack The SEO first, then your previous plugin, then an automatic fallback. The variables (%title%, %sitename%) are resolved on output.', 'hack-the-seo' ),
	),
	'robots_meta' => array(
		__( 'Robots meta / noindex', 'hack-the-seo' ),
		__( 'Indexing rules per page and per archive (categories, tags, author, date, search).', 'hack-the-seo' ),
	),
	'canonical' => array(
		__( 'Canonical URLs', 'hack-the-seo' ),
		__( 'A canonical URL per page, plus detection of pages competing on the same query.', 'hack-the-seo' ),
	),
	'redirects' => array(
		__( '301 / 302 redirects', 'hack-the-seo' ),
		__( 'Imported redirects, 404 monitoring and local suggestions based on slug similarity (manual approval).', 'hack-the-seo' ),
	),
	'sitemaps' => array(
		__( 'XML sitemaps', 'hack-the-seo' ),
		__( 'Sitemap index and sitemaps per content type.', 'hack-the-seo' ),
	),
	'schema' => array(
		__( 'Schema / JSON-LD', 'hack-the-seo' ),
		__( 'Article, FAQ, breadcrumbs, LocalBusiness and Organization.', 'hack-the-seo' ),
	),
	'opengraph' => array(
		__( 'Open Graph & Twitter Cards', 'hack-the-seo' ),
		__( 'og:title, og:description, og:image, og:url and Twitter Cards.', 'hack-the-seo' ),
	),
);
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS. ?>

<?php
HTSFree_DS::out( HTSFree_DS::hero( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
	__( 'Import from another SEO plugin', 'hack-the-seo' ),
	__( 'Your settings are copied into Hack The SEO. The original plugin is neither modified nor deleted.', 'hack-the-seo' )
) );
?>

<?php // ── Fil des étapes ── ?>
<div class="hts-wiz-steps" id="wiz-steps">
	<?php
	$hts_steps = array(
		__( 'Detection', 'hack-the-seo' ),
		__( 'Import', 'hack-the-seo' ),
		__( 'Who handles what', 'hack-the-seo' ),
		__( 'Previous plugin', 'hack-the-seo' ),
		__( 'Done', 'hack-the-seo' ),
	);
	foreach ( $hts_steps as $hts_i => $hts_label ) :
		?>
		<div class="hts-wiz-step-dot<?php echo 0 === $hts_i ? ' is-current' : ''; ?>" data-step="<?php echo (int) ( $hts_i + 1 ); ?>">
			<span class="num"><?php echo (int) ( $hts_i + 1 ); ?></span>
			<span class="lbl"><?php echo esc_html( $hts_label ); ?></span>
		</div>
	<?php endforeach; ?>
</div>

<?php // ═══ ÉTAPE 1 : DÉTECTION ═══ ?>
<div class="hts-wiz-panel is-active" id="wiz-step-1">
	<div id="wiz-detect-loading" class="hts-ds-text-center" style="padding:40px 0">
		<span class="hts-wiz-spinner"></span>
		<p class="hts-ds-section-desc" style="margin-top:12px"><?php esc_html_e( 'Checking which SEO plugins are installed…', 'hack-the-seo' ); ?></p>
	</div>

	<div id="wiz-detect-results" hidden></div>

	<div id="wiz-detect-empty" hidden>
		<?php
		HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
			__( 'No other SEO plugin detected', 'hack-the-seo' ),
			'<p class="hts-ds-section-desc">' . esc_html__( 'Hack The SEO is the only active SEO plugin on this site, so there is nothing to import.', 'hack-the-seo' ) . '</p>'
			. '<div class="hts-ds-mt-4"><a class="hts-ds-btn hts-ds-btn--primary" href="' . esc_url( admin_url( 'admin.php?page=htsfree-seo-settings' ) ) . '">' . esc_html__( 'Go to SEO settings', 'hack-the-seo' ) . '</a></div>'
		) );
		?>
	</div>

	<?php if ( ! empty( $hts_redirect_sources ) ) : ?>
		<?php
		// Sources de redirections hors suites SEO. Elles s'importent seules :
		// aucune dépendance à la détection d'un plugin SEO concurrent.
		$hts_rows = '';
		foreach ( $hts_redirect_sources as $hts_slug => $hts_src ) {
			$hts_rows .= '<div class="hts-ds-row">'
				. '<div class="hts-ds-row__left">'
				. '<div class="hts-ds-row__label">' . esc_html( $hts_src['name'] ) . '</div>'
				. '<div class="hts-ds-row__desc">' . esc_html( sprintf(
					/* translators: %d: number of redirect rules detected. */
					_n( '%d rule detected', '%d rules detected', (int) $hts_src['count'], 'hack-the-seo' ),
					(int) $hts_src['count']
				) ) . '</div>'
				. '</div>'
				// Chemin de côté : ces redirections s'importent hors du parcours
				// principal. Le bouton portait le poids PRIMAIRE, donc autant de
				// « actions principales » que de sources détectées, en concurrence
				// avec la seule que l'étape recommande (« Démarrer l'import »).
				// Il redevient neutre.
				. '<div class="hts-ds-row__right hts-ds-flex hts-ds-gap-2">'
				. '<button type="button" class="hts-ds-btn hts-ds-btn--sm js-wiz-preview" data-source="' . esc_attr( $hts_slug ) . '">' . esc_html__( 'Preview', 'hack-the-seo' ) . '</button>'
				. '<button type="button" class="hts-ds-btn hts-ds-btn--sm js-wiz-import-src" data-source="' . esc_attr( $hts_slug ) . '">' . esc_html__( 'Import', 'hack-the-seo' ) . '</button>'
				. '</div>'
				. '</div>';
		}
		HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
			__( 'Redirects from other plugins', 'hack-the-seo' ),
			$hts_rows,
			__( 'These rules can be imported independently of your SEO plugin. Use "Preview" to see what will be imported before you run it.', 'hack-the-seo' )
		) );
		?>
	<?php endif; ?>
</div>

<?php // ═══ ÉTAPE 2 : IMPORT ═══ ?>
<div class="hts-wiz-panel" id="wiz-step-2">
	<?php
	ob_start();
	?>
	<div id="wiz-import-list"></div>
	<?php
	// « Aperçu des redirections » n'est pas une action de l'étape : c'est un
	// outil d'inspection de la ligne « Redirections » ci-dessus. Il siégeait
	// dans la barre d'actions, au même gabarit que le bouton principal, ce qui
	// faisait trois boutons de même poids sur un écran. Il descend d'un cran et
	// se range sous la liste qu'il inspecte. Le JS le masque quand il n'y a
	// aucune redirection à simuler : un bouton qui ne fait rien n'existe pas.
	?>
	<div class="hts-ds-mt-3" id="wiz-preview-row" hidden>
		<button type="button" class="hts-ds-btn hts-ds-btn--sm" id="wiz-btn-preview-redirects"><?php esc_html_e( 'Preview redirects', 'hack-the-seo' ); ?></button>
	</div>
	<div class="hts-ds-progress hts-ds-mt-4"><div class="hts-ds-progress__bar" id="wiz-import-bar" style="width:0"></div></div>
	<div class="hts-ds-section-desc hts-ds-text-center hts-ds-mt-4" id="wiz-import-status"></div>
	<?php
	// UNE seule action principale, et c'est celle que l'écran recommande.
	// « Continuer » siégeait ici en PRIMAIRE à côté de « Démarrer l'import » :
	// deux actions principales contradictoires, dont l'une sautait justement
	// l'import que l'écran venait de proposer. Il devient une sortie secondaire
	// dont le libellé dit ce qu'elle fait : configurer sans importer. Le JS le
	// repasse en primaire une fois l'import terminé, quand il devient enfin
	// l'action recommandée (et que « Démarrer l'import » a disparu).
	?>
	<div class="hts-ds-flex hts-ds-gap-3 hts-ds-mt-6" style="justify-content:space-between">
		<button type="button" class="hts-ds-btn js-wiz-go" data-step="1"><?php esc_html_e( 'Back', 'hack-the-seo' ); ?></button>
		<span class="hts-ds-flex hts-ds-gap-2">
			<button type="button" class="hts-ds-btn js-wiz-go" data-step="3" id="wiz-btn-next-2"><?php esc_html_e( 'Set up without importing', 'hack-the-seo' ); ?></button>
			<button type="button" class="hts-ds-btn hts-ds-btn--primary" id="wiz-btn-start-import"><?php esc_html_e( 'Start import', 'hack-the-seo' ); ?></button>
		</span>
	</div>
	<?php
	$hts_body = ob_get_clean();
	HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
		__( 'Import your data', 'hack-the-seo' ),
		$hts_body,
		__( 'A value already set in Hack The SEO is never overwritten. You can run the import again without creating duplicates.', 'hack-the-seo' )
	) );
	?>
</div>

<?php // ═══ ÉTAPE 3 : REPRISE EN MAIN ═══ ?>
<div class="hts-wiz-panel" id="wiz-step-3">
	<?php
	ob_start();
	foreach ( $hts_takeover_features as $hts_key => $hts_feat ) :
		?>
		<label class="hts-wiz-check">
			<input type="checkbox" name="takeover[]" value="<?php echo esc_attr( $hts_key ); ?>" checked>
			<span>
				<span class="hts-ds-row__label"><?php echo esc_html( $hts_feat[0] ); ?></span>
				<span class="hts-ds-row__desc"><?php echo esc_html( $hts_feat[1] ); ?></span>
			</span>
		</label>
		<?php
	endforeach;
	HTSFree_DS::out( HTSFree_DS::info_box( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
		esc_html__( 'Clearing a box leaves that feature to your previous plugin: Hack The SEO will output nothing for it on the front end. You can change these choices later in the SEO settings.', 'hack-the-seo' )
	) );
	?>
	<div class="hts-ds-flex hts-ds-gap-3 hts-ds-mt-6" style="justify-content:space-between">
		<button type="button" class="hts-ds-btn js-wiz-go" data-step="2"><?php esc_html_e( 'Back', 'hack-the-seo' ); ?></button>
		<button type="button" class="hts-ds-btn hts-ds-btn--primary" id="wiz-btn-apply-takeover"><?php esc_html_e( 'Apply', 'hack-the-seo' ); ?></button>
	</div>
	<?php
	$hts_body = ob_get_clean();
	HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
		__( 'Who handles what?', 'hack-the-seo' ),
		$hts_body,
		// Cette etape EST le selecteur de cohabitation : annoncer des doublons
		// qu'elle sert a eviter etait contradictoire. Par defaut HTS s'efface
		// deja ; cet ecran sert a REPRENDRE ce qu'on veut.
		__( 'By default Hack The SEO steps aside wherever your current plugin is in charge, so nothing is emitted twice. Use this step to take back whatever you want it to handle.', 'hack-the-seo' )
	) );
	?>
</div>

<?php // ═══ ÉTAPE 4 : DÉSACTIVATION DE L'ANCIEN PLUGIN ═══ ?>
<div class="hts-wiz-panel" id="wiz-step-4">
	<?php
	ob_start();
	?>
	<div id="wiz-deactivate-alert">
	<?php
	HTSFree_DS::out( HTSFree_DS::alert( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
		/*
		 * L'ancien texte annoncait « duplicate meta titles, conflicting canonical
		 * URLs, duplicate schema and two sitemaps ». Ces quatre doublons
		 * N'ARRIVENT PAS : HTSFree_Meta_Tags::htsfree_owns() fait s'effacer HTS
		 * sur tout module deja gere par un concurrent. Le message decrivait un
		 * danger que le plugin empeche, et il contredisait l'ecran
		 * « Recouvrements ». Ce qui est vrai ici : apres l'import, c'est encore
		 * l'ancien plugin qui produit la sortie, donc le travail fait ne se voit
		 * pas. La desactivation est un choix, pas une reparation.
		 */
		esc_html__( 'Your data is now in Hack The SEO, but the previous plugin still produces the output, so nothing has changed on your pages yet. Nothing is duplicated: Hack The SEO steps aside wherever the other plugin is in charge. Deactivate it to let your imported settings take over, or keep both and choose module by module from the Overlaps screen.', 'hack-the-seo' ),
		'warning'
	) );
	?>
	</div>
	<div class="hts-ds-row hts-ds-mt-4" id="wiz-deactivate-row">
		<div class="hts-ds-row__left">
			<div class="hts-ds-row__label" id="wiz-deactivate-name"><?php esc_html_e( 'Previous SEO plugin', 'hack-the-seo' ); ?></div>
			<div class="hts-ds-row__desc"><?php esc_html_e( 'It will be deactivated, not deleted. Its data stays in the database and you can reactivate it at any time.', 'hack-the-seo' ); ?></div>
		</div>
		<div class="hts-ds-row__right">
			<?php
			// Action RECOMMANDEE de l'etape, et REVERSIBLE (la description
			// juste au-dessus le dit : « deactivated, not deleted »). Le rouge
			// est reserve a ce qui detruit sans retour ; ici il annoncait une
			// destruction qui n'existe pas. Le poids « primaire » remet
			// l'emphase sur ce que l'etape demande de faire.
			?>
			<button type="button" class="hts-ds-btn hts-ds-btn--primary" id="wiz-btn-deactivate"><?php esc_html_e( 'Deactivate', 'hack-the-seo' ); ?></button>
		</div>
	</div>
	<div id="wiz-deactivate-result" class="hts-ds-mt-4" hidden></div>
	<div class="hts-ds-flex hts-ds-gap-3 hts-ds-mt-6" style="justify-content:space-between">
		<button type="button" class="hts-ds-btn js-wiz-go" data-step="3"><?php esc_html_e( 'Back', 'hack-the-seo' ); ?></button>
		<?php
		// « Passer » n'est jamais l'action recommandee : ce bouton portait le
		// poids primaire pendant que l'action recommandee portait le rouge,
		// soit une hierarchie inversee. Il redevient neutre.
		?>
		<button type="button" class="hts-ds-btn js-wiz-go" data-step="5" id="wiz-btn-skip-deactivate"><?php esc_html_e( 'Skip this step', 'hack-the-seo' ); ?></button>
	</div>
	<?php
	$hts_body = ob_get_clean();
	HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
		__( 'Deactivate the previous SEO plugin', 'hack-the-seo' ),
		$hts_body,
		__( 'Optional step: you can also do this from the Plugins screen.', 'hack-the-seo' )
	) );
	?>
</div>

<?php // ═══ ÉTAPE 5 : RÉCAPITULATIF ═══ ?>
<div class="hts-wiz-panel" id="wiz-step-5">
	<?php
	ob_start();
	?>
	<div class="hts-ds-grid-3" id="wiz-summary"></div>
	<div id="wiz-competitor-warn" class="hts-ds-mt-4"></div>
	<details class="hts-ds-mt-4">
		<summary style="cursor:pointer;font-size:13px"><?php esc_html_e( 'What was not imported, and why', 'hack-the-seo' ); ?></summary>
		<ul class="hts-ds-section-desc" style="margin:8px 0 0;padding-left:20px;line-height:1.8">
			<li><?php esc_html_e( 'Rank tracking and analytics: Hack The SEO does not include a tracker. Check your Google Search Console directly.', 'hack-the-seo' ); ?></li>
			<li><?php esc_html_e( 'Dedicated SEO roles: the native WordPress capabilities are used instead.', 'hack-the-seo' ); ?></li>
			<li><?php esc_html_e( 'Performance settings (minification, lazy load): out of scope, use a dedicated plugin.', 'hack-the-seo' ); ?></li>
			<li><?php esc_html_e( 'Social links and profiles: handled by your theme or a social plugin.', 'hack-the-seo' ); ?></li>
		</ul>
	</details>
	<div class="hts-ds-flex hts-ds-gap-3 hts-ds-mt-6" style="justify-content:center">
		<a class="hts-ds-btn hts-ds-btn--primary" href="<?php echo esc_url( $hts_done_url ); ?>"><?php echo esc_html( $hts_done_label ); ?></a>
	</div>
	<?php
	$hts_body = ob_get_clean();
	HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
		__( 'Migration complete', 'hack-the-seo' ),
		$hts_body,
		__( 'A summary of what was imported.', 'hack-the-seo' )
	) );
	?>
</div>

<?php
// ── Filet de sécurité : retour arrière ──
//
// Ce bloc n'est PAS une action de l'étape en cours : c'est un recours, pour
// après. Il collait pourtant sous le bouton principal de l'écran actif (il
// suivait immédiatement le dernier panneau, et les panneaux inactifs sont en
// display:none), si bien que sur « Détection » on lisait « Démarrer l'import »
// puis, deux pixels dessous, un texte qui explique comment tout annuler.
// Il descend en pied d'écran, derrière un filet et une vraie respiration, pour
// qu'aucun regard ne le rattache au bouton du dessus.
//
// Le garde $hts_has_backup vérifie qu'il y a réellement quelque chose à
// défaire (voir son calcul en haut de fichier). L'identifiant
// #wiz-rollback-card ne bouge pas : le JS le révèle après un import réel.
?>
<div class="hts-wiz-safety-zone" id="wiz-rollback-card"<?php echo $hts_has_backup ? '' : ' hidden'; ?>>
	<?php
	HTSFree_DS::out( HTSFree_DS::card( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS.
		'<div class="hts-wiz-safety">'
		. '<span class="hts-wiz-safety__icon">' . HTSFree_DS::icon( 'refresh', 18, 'var(--hts-text-2)' ) . '</span>'
		. '<div class="hts-wiz-safety__text">' . esc_html__( 'Removes the imported redirects and restores the "who handles what" split from before the import. The imported metas are kept: nothing is destroyed.', 'hack-the-seo' ) . '</div>'
		. '<div class="hts-wiz-safety__action"><button type="button" class="hts-ds-btn hts-ds-btn--sm" id="wiz-btn-rollback">' . esc_html__( 'Roll back the migration', 'hack-the-seo' ) . '</button></div>'
		. '</div>',
		'hts-ds-card--muted'
	) );
	?>
</div>

<?php
// v1.1.19 — Reparation AUTOMATIQUE des valeurs abimees par un ancien import
// (HTSFree_Migration_Wizard::reparation_automatique()). La carte n'apparait que si des valeurs ont
// reellement ete reparees sur ce site : la liste, et le retour aux valeurs d'avant.
$hts_rep_trace = (array) get_option( 'htsfree_import_repair_backup', array() );
$hts_rep_der   = $hts_rep_trace ? end( $hts_rep_trace ) : null;
if ( is_array( $hts_rep_der ) && ! empty( $hts_rep_der['valeurs'] ) ) :
	$hts_rep_lignes = '';
	foreach ( array_slice( (array) $hts_rep_der['valeurs'], 0, 100 ) as $hts_v ) {
		$hts_rep_objet   = (int) $hts_v[0] > 0
			/* translators: %d: post ID. */
			? sprintf( __( 'content #%d', 'hack-the-seo' ), (int) $hts_v[0] )
			: __( 'setting', 'hack-the-seo' );
		$hts_rep_lignes .= '<div style="padding:6px 0;border-bottom:1px solid var(--hts-border-sub);word-break:break-word">'
			. esc_html( $hts_rep_objet . ' · ' . $hts_v[1] . ' : « ' . $hts_v[2] . ' »' . ( isset( $hts_v[3] ) ? ' → « ' . $hts_v[3] . ' »' : '' ) ) . '</div>';
	}
	if ( ! empty( $hts_rep_der['annulee'] ) ) {
		/* translators: %s: date. */
		$hts_rep_phrase = sprintf( __( 'Repair undone on %s: the previous values are back.', 'hack-the-seo' ), mysql2date( get_option( 'date_format' ), (string) $hts_rep_der['annulee'] ) );
	} else {
		$hts_rep_phrase = sprintf(
			/* translators: 1: date, 2: number of values repaired. */
			__( 'On %1$s, %2$d value(s) damaged by an import from an earlier version (title variables such as the category or the date, canonical URLs with accents) were repaired from the values your previous plugin still stores. Nothing else was changed.', 'hack-the-seo' ),
			mysql2date( get_option( 'date_format' ), (string) $hts_rep_der['date'] ),
			count( (array) $hts_rep_der['valeurs'] )
		);
	}
	?>
<div class="hts-wiz-safety-zone" id="wiz-repair-card">
	<?php
	HTSFree_DS::out( HTSFree_DS::card( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS, contenu echappe ci-dessus.
		'<div class="hts-ds-section-title">' . esc_html__( 'Titles repaired automatically', 'hack-the-seo' ) . '</div>'
		. '<div class="hts-ds-section-desc">' . esc_html( $hts_rep_phrase ) . '</div>'
		. '<details class="hts-ds-mt-4" style="font-size:13px"><summary style="cursor:pointer">' . esc_html__( 'See the values', 'hack-the-seo' ) . '</summary>' . $hts_rep_lignes . '</details>'
		. ( empty( $hts_rep_der['annulee'] ) ? '<div class="hts-ds-mt-4"><button type="button" class="hts-ds-btn hts-ds-btn--sm" id="wiz-repair-undo">' . esc_html__( 'Restore the previous values', 'hack-the-seo' ) . '</button></div>' : '' )
		. '<div id="wiz-repair-result" class="hts-ds-mt-4" style="font-size:13px"></div>',
		'hts-ds-card--muted'
	) );
	?>
</div>
<?php endif; ?>

<?php // ── Modale d'aperçu (dry-run) ── ?>
<div class="hts-wiz-modal" id="wiz-preview-modal" hidden>
	<div class="hts-wiz-modal__box">
		<div class="hts-ds-section-title"><?php esc_html_e( 'Preview before import', 'hack-the-seo' ); ?></div>
		<div class="hts-ds-section-desc"><?php esc_html_e( 'Simulation: nothing is written until you start the import.', 'hack-the-seo' ); ?></div>
		<div id="wiz-preview-loading" class="hts-ds-text-center" style="padding:24px 0">
			<span class="hts-wiz-spinner"></span>
		</div>
		<div id="wiz-preview-result" hidden>
			<div class="hts-ds-grid-3 hts-ds-mt-4">
				<div class="hts-wiz-stat"><div class="num" id="wiz-preview-total">0</div><div class="lbl"><?php esc_html_e( 'Rules detected', 'hack-the-seo' ); ?></div></div>
				<div class="hts-wiz-stat"><div class="num" id="wiz-preview-valid" style="color:var(--hts-success)">0</div><div class="lbl"><?php esc_html_e( 'Will be imported', 'hack-the-seo' ); ?></div></div>
				<div class="hts-wiz-stat"><div class="num" id="wiz-preview-rejected" style="color:var(--hts-caution)">0</div><div class="lbl"><?php esc_html_e( 'Rejected', 'hack-the-seo' ); ?></div></div>
			</div>
			<div id="wiz-preview-message" class="hts-ds-mt-4" hidden></div>
			<details class="hts-ds-mt-4">
				<summary style="cursor:pointer;font-size:13px"><?php esc_html_e( 'Rejected rules and reason', 'hack-the-seo' ); ?></summary>
				<div class="hts-wiz-pre" id="wiz-preview-rejected-list"></div>
			</details>
			<details class="hts-ds-mt-4">
				<summary style="cursor:pointer;font-size:13px"><?php esc_html_e( 'Sample of the rules that will be imported', 'hack-the-seo' ); ?></summary>
				<div class="hts-wiz-pre" id="wiz-preview-sample-list"></div>
			</details>
		</div>
		<div class="hts-ds-flex hts-ds-gap-2 hts-ds-mt-6" style="justify-content:flex-end">
			<button type="button" class="hts-ds-btn" id="wiz-preview-close"><?php esc_html_e( 'Close', 'hack-the-seo' ); ?></button>
		</div>
	</div>
</div>

<?php HTSFree_DS::out( HTSFree_DS::footer() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS. ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML du DS. ?>

<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
// Nowdoc plutot qu'un tampon de sortie : exigence de l'annuaire
// wordpress.org, aucun tampon ne doit rester ouvert dans une portee.
$hts_wizard_css = <<<'HTSCSS'
/* Composants propres à l'assistant, construits sur les tokens du DS. */
.hts-wiz-steps{display:flex;gap:8px;margin:0 0 20px;flex-wrap:wrap}
/* Fil des etapes. Memes choix de couleur que .hts-ds-steps du socle :
   l'etape FAITE porte un repere plein var(--hts-text), l'etape COURANTE un
   repere plein var(--hts-accent), les suivantes un repere vide. Le libelle ne
   porte jamais la couleur d'accent (3.81:1, sous le seuil AA du texte). */
.hts-wiz-step-dot{display:flex;align-items:center;gap:8px;padding:8px 14px;border-radius:var(--hts-radius-pill);border:1.5px solid var(--hts-border);color:var(--hts-gray-600);font-size:12px;font-weight:600}
.hts-wiz-step-dot .num{display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border-radius:50%;background:var(--hts-bg);border:1.5px solid var(--hts-border);color:var(--hts-text-2);font-size:11px;font-weight:700}
.hts-wiz-step-dot.is-current{border-color:var(--hts-accent);color:var(--hts-text)}
.hts-wiz-step-dot.is-current .num{background:var(--hts-accent);border-color:var(--hts-accent);color:#fff}
.hts-wiz-step-dot.is-done{border-color:var(--hts-border);color:var(--hts-gray-600)}
.hts-wiz-step-dot.is-done .num{background:var(--hts-text);border-color:var(--hts-text);color:var(--hts-bg)}
.hts-wiz-panel{display:none}
.hts-wiz-panel.is-active{display:block}
.hts-wiz-check{display:flex;gap:12px;align-items:flex-start;padding:12px 0;border-bottom:1px solid var(--hts-border-sub)}
.hts-wiz-check:last-of-type{border-bottom:0}
.hts-wiz-check input{margin-top:3px;flex:0 0 auto}
.hts-wiz-check span{display:block}
.hts-wiz-import-item{display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid var(--hts-border-sub);font-size:13px}
.hts-wiz-import-item .name{flex:1}
.hts-wiz-import-item .status{font-size:11px;font-weight:600;padding:3px 10px;border-radius:var(--hts-radius-pill);border:1.5px solid var(--hts-border);color:var(--hts-text-3);white-space:nowrap}
.hts-wiz-import-item .status.is-running{border-color:var(--hts-info);color:var(--hts-info)}
.hts-wiz-import-item .status.is-done{border-color:var(--hts-success);color:var(--hts-success)}
.hts-wiz-import-item .status.is-skip{border-color:var(--hts-border);color:var(--hts-text-3)}
.hts-wiz-import-item .status.is-error{border-color:var(--hts-danger);color:var(--hts-danger)}
.hts-wiz-stat{text-align:center;padding:14px 10px;border:1.5px solid var(--hts-border);border-radius:var(--hts-radius-sm)}
.hts-wiz-stat .num{font-size:24px;font-weight:800;line-height:1.1}
.hts-wiz-stat .lbl{font-size:11px;color:var(--hts-text-3);margin-top:4px}
/* L'attribut hidden ne masquait AUCUN bouton du design system : la regle
   auteur .hts-ds-btn{display:inline-flex} bat [hidden]{display:none} de la
   feuille du navigateur (specificite egale, feuille auteur prioritaire).
   Consequence mesuree sur l'ecran « Import » : « Continuer », pose en hidden
   dans le HTML, s'affichait quand meme a cote de « Demarrer l'import » ; et
   apres l'import, `btn.hidden = true` ne retirait pas « Demarrer l'import ».
   Une seule regle auteur remet l'attribut hidden dans son role. */
.hts-wiz-panel [hidden],
#wiz-rollback-card[hidden]{display:none}
/* Zone de recours, en pied d'ecran : detachee du contenu de l'etape par un
   filet et une vraie respiration, pour qu'on ne la lise jamais comme la suite
   du bouton principal. */
.hts-wiz-safety-zone{margin-top:40px;padding-top:24px;border-top:1px solid var(--hts-border-sub)}
/* Filet de securite (retour arriere) : note de bas d'ecran, jamais une alerte.
   Le poids visuel vient du seul pictogramme ; aucune couleur de statut. */
.hts-wiz-safety{display:flex;align-items:center;gap:14px;padding:14px 18px}
.hts-wiz-safety__icon{display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;flex:0 0 auto;border-radius:50%;background:var(--hts-bg);border:1px solid var(--hts-border)}
.hts-wiz-safety__text{flex:1;min-width:0;font-size:12px;line-height:1.6;color:var(--hts-text-2)}
.hts-wiz-safety__action{flex:0 0 auto}
@media (max-width:782px){
	.hts-wiz-safety{align-items:flex-start;flex-wrap:wrap}
	.hts-wiz-safety__text{flex:1 1 0}
	.hts-wiz-safety__action{flex:1 1 100%;margin-left:48px}
}
/* Les depliants ne repondaient a rien au survol : meme principe que le socle. */
.hts-wiz-panel summary,
.hts-wiz-modal summary{color:var(--hts-text-2);transition:color var(--hts-dur-fast) var(--hts-ease-out)}
.hts-wiz-panel summary:hover,
.hts-wiz-modal summary:hover{color:var(--hts-text)}
@media (prefers-reduced-motion: reduce){
	.hts-wiz-panel summary,
	.hts-wiz-modal summary{transition:none}
}
.hts-wiz-spinner{display:inline-block;width:18px;height:18px;border:2px solid var(--hts-border);border-top-color:var(--hts-accent);border-radius:50%;animation:hts-wiz-spin .7s linear infinite;vertical-align:middle}
@keyframes hts-wiz-spin{to{transform:rotate(360deg)}}
.hts-wiz-modal{position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:99999;display:flex;align-items:center;justify-content:center;padding:20px}
.hts-wiz-modal[hidden]{display:none}
.hts-wiz-modal__box{background:var(--hts-surface);border:1px solid var(--hts-border);border-radius:var(--hts-radius-lg);padding:24px;width:100%;max-width:720px;max-height:85vh;overflow:auto;box-shadow:var(--hts-shadow-lg)}
.hts-wiz-pre{max-height:220px;overflow:auto;margin-top:8px;padding:10px;font-family:var(--hts-mono);font-size:11px;line-height:1.7;background:var(--hts-faint);border:1px solid var(--hts-border-sub);border-radius:var(--hts-radius-xs);word-break:break-all}
HTSCSS;

htsfree_inline_css( $hts_wizard_css );
?>

<?php
// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
// Nowdoc plutot qu'un tampon de sortie : exigence de l'annuaire
// wordpress.org, aucun tampon ne doit rester ouvert dans une portee.
// Le nowdoc n'interprete rien, donc les « $ » du code JS ($(), $$(),
// la regex des formats) et les %1$d des traductions restent intacts.
// Les valeurs injectees par PHP sont posees en jetons dans le corps,
// puis remplacees par strtr(). Contenu inchange.
$hts_wizard_js = <<<'HTSJS'
(function () {
	'use strict';

	var AJAX  = /*__AJAX_URL__*/;
	var NONCE = /*__NONCE__*/;
	var BATCH = /*__BATCH__*/;
	var DEEP_PREVIEW = /*__DEEP_PREVIEW__*/;
	var I18N  = /*__I18N__*/;

	var detected   = {};
	var primary    = '';
	var results    = {};
	// Un aller-retour par « Retour » ne doit pas repeindre la liste en « En
	// attente » alors que l'import a déjà tourné : l'écran mentirait sur son
	// propre état, et « Démarrer l'import » n'est plus là pour le rejouer.
	var importRan  = false;

	var $  = function (s) { return document.querySelector(s); };
	var $$ = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };

	// Mini-sprintf : gère %d, %s et les positions %1$d. Le %% littéral est mis
	// de côté sur un caractère qui ne peut pas apparaître dans une traduction,
	// puis restauré en fin de passe.
	function sprintf(tpl) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(tpl)
			.replace(/%%/g, '\u0000')
			.replace(/%(\d+)\$[ds]/g, function (m, n) { return String(args[n - 1]); })
			.replace(/%[ds]/g, function () { return String(args[i++]); })
			.replace(/\u0000/g, '%');
	}

	function esc(s) {
		var d = document.createElement('div');
		d.textContent = s == null ? '' : String(s);
		return d.innerHTML;
	}

	/* ─── Appel AJAX : un seul nonce, une seule porte d'entrée ─── */
	function post(action, data, signal) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', NONCE);
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (Array.isArray(v)) {
				v.forEach(function (i) { fd.append(k + '[]', i); });
			} else {
				fd.append(k, v);
			}
		});
		return fetch(AJAX, { method: 'POST', body: fd, credentials: 'same-origin', signal: signal })
			.then(function (r) {
				return r.text().then(function (txt) {
					if (!r.ok) { throw new Error('HTTP ' + r.status); }
					try { return JSON.parse(txt); } catch (e) { throw new Error(I18N.badJson); }
				});
			});
	}

	/* ─── Navigation ─── */
	function goStep(n) {
		$$('.hts-wiz-panel').forEach(function (el) { el.classList.remove('is-active'); });
		var target = document.getElementById('wiz-step-' + n);
		if (target) { target.classList.add('is-active'); }
		$$('.hts-wiz-step-dot').forEach(function (dot) {
			var s = parseInt(dot.getAttribute('data-step'), 10);
			dot.classList.toggle('is-done', s < n);
			dot.classList.toggle('is-current', s === n);
		});
		if (n === 2 && !importRan) { renderImportList(); }
		if (n === 5) { renderSummary(); }
		window.scrollTo({ top: 0, behavior: 'smooth' });
	}

	/* ─── Étape 1 : détection ─── */
	function detect() {
		var loadEl = $('#wiz-detect-loading');
		var ctrl = new AbortController();
		var to = setTimeout(function () { ctrl.abort(); }, 20000);

		post('htsfree_wizard_detect', {}, ctrl.signal).then(function (res) {
			clearTimeout(to);
			if (!res.success) { throw new Error(res.data || I18N.serverError); }
			if (!res.data || !Object.keys(res.data).length) {
				loadEl.hidden = true;
				$('#wiz-detect-empty').hidden = false;
				return;
			}
			detected = res.data;
			// On pilote l'import sur le premier plugin RÉELLEMENT importable ;
			// à défaut, on garde le premier détecté pour la reprise en main et
			// la désactivation, qui fonctionnent pour tous.
			var supported = Object.keys(detected).filter(function (s) { return detected[s].supported; });
			primary = supported.length ? supported[0] : Object.keys(detected)[0];
			renderDetection(supported.length > 0);
		}).catch(function (err) {
			clearTimeout(to);
			var msg = err.name === 'AbortError' ? I18N.timeout : err.message;
			loadEl.innerHTML = '<p class="hts-ds-row__label">' + esc(I18N.detectError) + '</p>'
				+ '<p class="hts-ds-section-desc">' + esc(msg) + '</p>'
				+ '<button type="button" class="hts-ds-btn hts-ds-mt-4" id="wiz-retry">' + esc(I18N.retry) + '</button>';
			var rb = $('#wiz-retry');
			if (rb) { rb.addEventListener('click', function () { location.reload(); }); }
		});
	}

	var COUNT_LABELS = /*__COUNT_LABELS__*/;

	function renderDetection(hasSupported) {
		var html = '';
		Object.keys(detected).forEach(function (slug) {
			var info = detected[slug];
			var c = info.counts || {};
			html += '<div class="hts-ds-card"><div class="hts-ds-card__header">'
				+ '<div class="hts-ds-card__title">' + esc(info.name) + '</div>';
			if (!info.supported) {
				html += '<span class="hts-ds-badge hts-ds-badge--caution">'
					+ /*__BADGE_UNSUPPORTED__*/					+ '</span>';
			}
			html += '</div><div class="hts-ds-card__body">';
			if (info.supported) {
				html += '<div class="hts-ds-grid-3">';
				Object.keys(COUNT_LABELS).forEach(function (k) {
					html += '<div class="hts-wiz-stat"><div class="num">' + (parseInt(c[k], 10) || 0) + '</div>'
						+ '<div class="lbl">' + esc(COUNT_LABELS[k]) + '</div></div>';
				});
				html += '</div>';
			} else {
				html += '<p class="hts-ds-section-desc">'
					+ /*__TXT_UNSUPPORTED__*/					+ '</p>';
			}
			html += '</div></div>';
		});

		// Sans plugin importable, l'étape « Import » n'aurait rien à faire :
		// on envoie directement sur la reprise en main.
		html += '<div class="hts-ds-flex hts-ds-gap-3 hts-ds-mt-4" style="justify-content:flex-end">'
			+ '<button type="button" class="hts-ds-btn hts-ds-btn--primary js-wiz-go" data-step="' + (hasSupported ? '2' : '3') + '">'
			+ (hasSupported
				? /*__BTN_START_IMPORT__*/				: /*__BTN_NO_IMPORT__*/)
			+ '</button></div>';

		$('#wiz-detect-loading').hidden = true;
		var box = $('#wiz-detect-results');
		box.innerHTML = html;
		box.hidden = false;
	}

	/* ─── Étape 2 : import ─── */
	// Chaque tâche est adossée à une action AJAX réellement déclarée par le
	// moteur : aucune ligne de cette liste ne peut être un bouton mort.
	var TASKS = /*__TASKS__*/;

	var OG_TYPES = ['og_title', 'og_desc', 'og_image', 'tw_title', 'tw_desc'];

	function taskCount(task) {
		if (!task.count) { return null; } // Opération unitaire : pas de compteur.
		var c = (detected[primary] && detected[primary].counts) || {};
		return parseInt(c[task.count], 10) || 0;
	}

	function renderImportList() {
		var html = '';
		TASKS.forEach(function (t) {
			var n = taskCount(t);
			var skip = n === 0;
			var suffix = n === null ? '' : ' (' + n + ')';
			html += '<div class="hts-wiz-import-item">'
				+ '<span class="name">' + esc(t.label) + '<span style="color:var(--hts-text-3)">' + suffix + '</span></span>'
				+ '<span class="status ' + (skip ? 'is-skip' : '') + '" id="wiz-st-' + t.key + '">'
				+ esc(skip ? I18N.none : I18N.pending) + '</span></div>';
		});
		$('#wiz-import-list').innerHTML = html;

		// « Aperçu des redirections » n'a de contrepartie que sur un plugin dont
		// on sait lire les redirections, ET s'il y en a. Sans ce garde, le clic
		// ne faisait rien du tout : un bouton qui annonce une simulation
		// impossible. On ne le montre que quand il marche.
		var counts = (detected[primary] && detected[primary].counts) || {};
		var canPreview = !!(primary && detected[primary] && detected[primary].supported
			&& (parseInt(counts.redirections, 10) || 0) > 0);
		$('#wiz-preview-row').hidden = !canPreview;
	}

	function setStatus(key, txt, cls) {
		var el = document.getElementById('wiz-st-' + key);
		if (!el) { return; }
		el.className = 'status ' + (cls || '');
		el.textContent = txt;
	}

	// Import batché : on rappelle la même action avec un offset croissant tant
	// que le serveur ne dit pas « done ». Le garde-fou de tours évite la boucle
	// infinie si une réponse revenait sans le drapeau.
	function importBatched(dataType) {
		var offset = 0, imported = 0, skipped = 0, guard = 0;
		function next() {
			return post('htsfree_wizard_import_batch', { plugin: primary, data_type: dataType, offset: offset })
				.then(function (res) {
					if (!res.success) { return { imported: imported, skipped: skipped, error: true }; }
					imported += parseInt(res.data.imported, 10) || 0;
					skipped  += parseInt(res.data.skipped, 10) || 0;
					offset   += BATCH;
					guard++;
					if (res.data.done || guard > 5000) { return { imported: imported, skipped: skipped }; }
					return next();
				});
		}
		return next();
	}

	function runImport() {
		var btn = $('#wiz-btn-start-import');
		btn.disabled = true;
		btn.textContent = I18N.importing;
		results = {};

		var total = 0;
		TASKS.forEach(function (t) { total += taskCount(t) || 0; });
		var done = 0;

		function bump(add) {
			done += add;
			var pct = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 100;
			$('#wiz-import-bar').style.width = pct + '%';
			$('#wiz-import-status').textContent = sprintf(I18N.progress, pct, Math.min(done, total), total);
		}

		var chain = Promise.resolve();
		TASKS.forEach(function (t) {
			chain = chain.then(function () {
				var n = taskCount(t);
				if (n === 0) { results[t.key] = { imported: 0 }; return; }
				setStatus(t.key, I18N.running, 'is-running');

				if (t.key === 'redirects') {
					return post('htsfree_wizard_import_redirects', { plugin: primary }).then(function (res) {
						if (!res.success) { setStatus(t.key, I18N.error, 'is-error'); return; }
						results[t.key] = res.data;
						var txt = sprintf(I18N.importedRules, parseInt(res.data.imported, 10) || 0);
						/* Règle projet : jamais de tiret cadratin dans une chaîne client. */
						if (res.data.errors > 0) { txt += ': ' + sprintf(I18N.withErrors, res.data.errors); }
						// v1.1.24 : les règles impossibles à reprendre fidèlement sont annoncées.
						if (parseInt(res.data.non_reprises, 10) > 0) { txt += '. ' + sprintf(I18N.notTaken, parseInt(res.data.non_reprises, 10)); }
						setStatus(t.key, txt, 'is-done');
						bump(n);
					});
				}
				if (t.key === 'globals') {
					return post('htsfree_wizard_import_globals', { plugin: primary }).then(function (res) {
						if (!res.success) { setStatus(t.key, I18N.error, 'is-error'); return; }
						results[t.key] = res.data;
						var len = (res.data.imported || []).length;
						setStatus(t.key, len ? sprintf(I18N.importedSet, len) : I18N.none, len ? 'is-done' : 'is-skip');
					});
				}
				if (t.key === 'schema') {
					return post('htsfree_wizard_import_schema', { plugin: primary }).then(function (res) {
						if (!res.success) { setStatus(t.key, I18N.error, 'is-error'); return; }
						results[t.key] = res.data;
						var len = (res.data.imported || []).length;
						setStatus(t.key, len ? sprintf(I18N.importedSet, len) : I18N.none, len ? 'is-done' : 'is-skip');
					});
				}
				if (t.key === 'og') {
					var totalOg = 0;
					var ogChain = Promise.resolve();
					OG_TYPES.forEach(function (ogType) {
						ogChain = ogChain.then(function () {
							return importBatched(ogType).then(function (r) { totalOg += r.imported; });
						});
					});
					return ogChain.then(function () {
						results[t.key] = { imported: totalOg };
						setStatus(t.key, totalOg ? sprintf(I18N.imported, totalOg) : I18N.none, totalOg ? 'is-done' : 'is-skip');
						bump(n);
					});
				}
				return importBatched(t.key).then(function (r) {
					results[t.key] = r;
					setStatus(t.key, r.imported ? sprintf(I18N.imported, r.imported) : I18N.none, r.imported ? 'is-done' : 'is-skip');
					bump(n);
				});
			});
		});

		chain.then(function () {
			importRan = true;
			$('#wiz-import-bar').style.width = '100%';
			$('#wiz-import-status').textContent = I18N.importDone;
			btn.hidden = true;
			// L'import est fait : la sortie secondaire devient l'unique action
			// principale de l'écran, et son libellé le dit.
			var next = $('#wiz-btn-next-2');
			next.classList.add('hts-ds-btn--primary');
			next.textContent = I18N.continueLbl;
			// Le retour arrière ne s'affiche que s'il a quelque chose à défaire :
			// il promet de supprimer les redirections importées. Zéro redirection
			// importée, rien à défaire, pas de bloc.
			if (results.redirects && (parseInt(results.redirects.imported, 10) || 0) > 0) {
				$('#wiz-rollback-card').hidden = false;
			}
		}).catch(function (err) {
			btn.disabled = false;
			btn.textContent = I18N.error;
			$('#wiz-import-status').textContent = err.message;
		});
	}

	/* ─── Étape 3 : reprise en main ─── */
	function applyTakeover() {
		var btn = $('#wiz-btn-apply-takeover');
		var features = $$('input[name="takeover[]"]:checked').map(function (c) { return c.value; });
		btn.disabled = true;
		btn.textContent = I18N.applying;

		post('htsfree_wizard_apply_takeover', { features: features, plugin: primary }).then(function (res) {
			btn.disabled = false;
			btn.textContent = I18N.apply;
			if (!res.success) { window.alert(I18N.takeoverError); return; }
			// La répartition « qui gère quoi » vient de changer : le retour
			// arrière a maintenant quelque chose à rétablir.
			$('#wiz-rollback-card').hidden = false;
			var name = (detected[primary] && detected[primary].name) || I18N.oldPlugin;
			$('#wiz-deactivate-name').textContent = name;
			goStep(4);
			// v1.1.19 : extension reperee par ses seules donnees, elle ne tourne pas sur ce site. On ne
			// propose pas de la desactiver : on le dit, et « Terminer » devient l'action principale.
			if (detected[primary] && detected[primary].active === false) {
				var box = $('#wiz-deactivate-result');
				box.hidden = false;
				box.className = 'hts-ds-info hts-ds-mt-4';
				box.textContent = sprintf(I18N.notActive, name);
				$('#wiz-btn-deactivate').hidden = true;
				// L'encadre « l'ancienne extension produit encore l'affichage, desactivez-la » et la ligne
				// « elle sera desactivee » decrivent une extension ACTIVE : ici ils seraient faux.
				// style.display et non hidden : leurs styles imposent display:flex, qui l'emporte sur hidden.
				$('#wiz-deactivate-alert').style.display = 'none';
				$('#wiz-deactivate-row').style.display = 'none';
				var skip = $('#wiz-btn-skip-deactivate');
				skip.textContent = I18N.finish;
				skip.classList.add('hts-ds-btn--primary');
			}
		}).catch(function () {
			btn.disabled = false;
			btn.textContent = I18N.apply;
			window.alert(I18N.takeoverError);
		});
	}

	/* ─── Étape 4 : désactivation ─── */
	function deactivate() {
		var btn = $('#wiz-btn-deactivate');
		var box = $('#wiz-deactivate-result');
		btn.disabled = true;
		btn.textContent = I18N.deactivating;

		post('htsfree_wizard_deactivate', { plugin: primary }).then(function (res) {
			box.hidden = false;
			if (res.success) {
				var name = (detected[primary] && detected[primary].name) || I18N.oldPlugin;
				box.className = 'hts-ds-info hts-ds-mt-4';
				box.textContent = sprintf(I18N.deactivated, name);
				btn.hidden = true;
				// « Désactiver » a disparu : « Terminer » devient l'unique action
				// de l'écran, donc la principale. Sans cela, l'étape se retrouvait
				// sans aucune action mise en avant.
				var skip = $('#wiz-btn-skip-deactivate');
				skip.textContent = I18N.finish;
				skip.classList.add('hts-ds-btn--primary');
			} else {
				box.className = 'hts-ds-info hts-ds-mt-4';
				box.innerHTML = esc(res.data || I18N.deactivateKo)
					+ ' <a href="' + /*__URL_PLUGINS__*/ + '">'
					+ /*__LBL_OPEN_PLUGINS__*/ + '</a>';
				btn.disabled = false;
				btn.textContent = I18N.retry;
			}
		}).catch(function () {
			box.hidden = false;
			box.className = 'hts-ds-info hts-ds-mt-4';
			box.textContent = I18N.deactivateKo;
			btn.disabled = false;
			btn.textContent = I18N.retry;
		});
	}

	/* ─── Étape 5 : récapitulatif ─── */
	function renderSummary() {
		var r = results;
		function num(k) { return (r[k] && parseInt(r[k].imported, 10)) || 0; }
		var cells = [
			[num('meta_title'), /*__SUM_TITLES__*/],
			[num('meta_desc'), /*__SUM_DESCS__*/],
			[num('robots'), /*__SUM_ROBOTS__*/],
			[num('redirects'), /*__SUM_REDIRECTS__*/],
			[num('og'), /*__SUM_OG__*/],
			[num('canonical') + num('focus_kw') + num('pillar'), /*__SUM_MISC__*/]
		];
		/* Rien d'importé ne doit pas s'annoncer « Migration terminée » avec six
		   compteurs à zéro : l'utilisateur a le droit d'avoir refusé l'import,
		   et c'est le dernier écran qu'il voit. On requalifie le titre et on
		   retire la grille plutôt que de peindre des zéros. */
		var total = cells.reduce(function (acc, c) { return acc + c[0]; }, 0);
		var head  = document.querySelector('#wiz-step-5 .hts-ds-section-title');
		var sub   = head ? head.nextElementSibling : null;
		var grid  = $('#wiz-summary');

		if (0 === total) {
			grid.innerHTML = '';
			grid.hidden = true;
			if (head) { head.textContent = I18N.doneTitle; }
			if (sub)  { sub.textContent = I18N.none; }
		} else {
			grid.hidden = false;
			grid.innerHTML = cells.map(function (c) {
				return '<div class="hts-wiz-stat"><div class="num">' + c[0] + '</div><div class="lbl">' + esc(c[1]) + '</div></div>';
			}).join('');
		}

		var name = (detected[primary] && detected[primary].name) || I18N.oldPlugin;
		var gone = $('#wiz-btn-deactivate').hidden;
		var warn = $('#wiz-competitor-warn');
		warn.className = 'hts-ds-info hts-ds-mt-4';
		// v1.1.19 : extension reperee par ses seules donnees : elle n'a jamais ete « desactivee ».
		var inactive = detected[primary] && detected[primary].active === false;
		warn.textContent = inactive ? sprintf(I18N.notActive, name) : sprintf(gone ? I18N.allGood : I18N.stillActive, name);
	}

	/* ─── Retour arrière ─── */
	function rollback() {
		if (!window.confirm(I18N.rollbackAsk)) { return; }
		post('htsfree_wizard_rollback', {}).then(function (res) {
			// Le moteur répond TOUJOURS wp_send_json_success(), même quand il
			// n'a rien fait (« No backup found » arrive dans res.data.success à
			// false). L'écran annonçait donc « migration annulée » sur un
			// non-événement. On lit le verdict du moteur, pas l'enveloppe.
			var ko = !res.success || (res.data && false === res.data.success);
			if (ko) {
				window.alert((res.data && res.data.error) || I18N.serverError);
				return;
			}
			window.alert(I18N.rollbackDone);
			location.reload();
		}).catch(function (err) {
			window.alert(err.message);
		});
	}

	/* ─── Aperçu dry-run ─── */
	function openPreview(source) {
		var modal = $('#wiz-preview-modal');
		modal.hidden = false;
		$('#wiz-preview-loading').hidden = false;
		$('#wiz-preview-result').hidden = true;

		post('htsfree_wizard_preview_redirects', { source: source }).then(function (res) {
			$('#wiz-preview-loading').hidden = true;
			if (!res.success) {
				modal.hidden = true;
				window.alert(I18N.previewKo + ' ' + (res.data || I18N.serverError));
				return;
			}
			var d = res.data || {};
			$('#wiz-preview-total').textContent    = d.total || 0;
			$('#wiz-preview-valid').textContent    = d.valid || 0;
			$('#wiz-preview-rejected').textContent = d.rejected || 0;

			var msg = $('#wiz-preview-message');
			if (d.message) {
				msg.className = 'hts-ds-info hts-ds-mt-4';
				msg.textContent = d.message;
				msg.hidden = false;
			} else {
				msg.hidden = true;
			}

			var rej = (d.rejected_details || []).map(function (x) {
				return '<div>[' + esc(x.reason) + '] ' + esc(x.source) + ' &rarr; ' + esc(x.target) + '</div>';
			}).join('');
			$('#wiz-preview-rejected-list').innerHTML = rej || '<div>' + esc(I18N.noRejected) + '</div>';

			var sam = (d.sample_valid || []).map(function (x) {
				return '<div>' + esc(x.source) + ' &rarr; ' + esc(x.target) + '</div>';
			}).join('');
			$('#wiz-preview-sample-list').innerHTML = sam || '<div>' + esc(I18N.noSample) + '</div>';

			$('#wiz-preview-result').hidden = false;
		}).catch(function (err) {
			$('#wiz-preview-loading').hidden = true;
			modal.hidden = true;
			window.alert(I18N.previewKo + ' ' + err.message);
		});
	}

	// Import d'une source de redirections isolée (étape 1, hors suite SEO).
	function importSource(btn) {
		var source = btn.getAttribute('data-source');
		btn.disabled = true;
		btn.textContent = I18N.running;
		post('htsfree_wizard_import_redirects', { plugin: source }).then(function (res) {
			if (res.success) {
				var n = parseInt(res.data.imported, 10) || 0;
				btn.textContent = sprintf(I18N.importedRules, n);
				// Zéro règle importée : rien à supprimer, donc pas de filet.
				if (n > 0) { $('#wiz-rollback-card').hidden = false; }
			} else {
				btn.disabled = false;
				btn.textContent = I18N.error;
			}
		}).catch(function () {
			btn.disabled = false;
			btn.textContent = I18N.error;
		});
	}

	/* ─── Câblage ─── */
	// Délégation : les cartes de détection sont rendues après coup, un
	// addEventListener direct au chargement les manquerait.
	document.addEventListener('click', function (e) {
		var go = e.target.closest('.js-wiz-go');
		if (go) { e.preventDefault(); goStep(parseInt(go.getAttribute('data-step'), 10)); return; }

		var prev = e.target.closest('.js-wiz-preview');
		if (prev) { e.preventDefault(); openPreview(prev.getAttribute('data-source')); return; }

		var imp = e.target.closest('.js-wiz-import-src');
		if (imp) { e.preventDefault(); importSource(imp); return; }
	});

	$('#wiz-btn-start-import').addEventListener('click', runImport);
	$('#wiz-btn-apply-takeover').addEventListener('click', applyTakeover);
	$('#wiz-btn-deactivate').addEventListener('click', deactivate);
	$('#wiz-btn-rollback').addEventListener('click', rollback);
	// v1.1.19 — retour aux valeurs d'avant la reparation automatique.
	var undoBtn = $('#wiz-repair-undo');
	if (undoBtn) {
		undoBtn.addEventListener('click', function () {
			var out = $('#wiz-repair-result');
			undoBtn.disabled = true;
			out.textContent = I18N.repairUndoing;
			post('htsfree_wizard_repair_undo', {}).then(function (res) {
				if (!res || !res.success) { out.textContent = I18N.repairUndoFailed; undoBtn.disabled = false; return; }
				var d = res.data || {};
				out.textContent = sprintf(I18N.repairRestored, d.remises || 0) + (d.gardees ? ' ' + sprintf(I18N.repairKept, d.gardees) : '');
				undoBtn.hidden = true;
			}).catch(function () { out.textContent = I18N.repairUndoFailed; undoBtn.disabled = false; });
		});
	}

	// Double sécurité : le bouton est déjà masqué par renderImportList() quand
	// aucune simulation n'est possible. Ce garde reste, pour qu'un clic hors
	// parcours ne déclenche jamais une erreur « source inconnue » au visage de
	// l'utilisateur.
	$('#wiz-btn-preview-redirects').addEventListener('click', function () {
		if (primary && detected[primary] && detected[primary].supported) { openPreview(primary); }
	});
	$('#wiz-preview-close').addEventListener('click', function () { $('#wiz-preview-modal').hidden = true; });
	$('#wiz-preview-modal').addEventListener('click', function (e) {
		if (e.target === this) { this.hidden = true; }
	});

	detect();

	// Arrivée depuis le bandeau « Aperçu avant import » de l'écran Redirections :
	// on ouvre directement la simulation sur la source demandée.
	if (DEEP_PREVIEW) { openPreview(DEEP_PREVIEW); }
})();
HTSJS;

$hts_wizard_js = strtr(
	$hts_wizard_js,
	array(
		'/*__AJAX_URL__*/'          => wp_json_encode( $hts_ajax ),
		'/*__NONCE__*/'             => wp_json_encode( $htsfree_nonce ),
		'/*__BATCH__*/'             => (string) (int) $hts_batch,
		'/*__DEEP_PREVIEW__*/'      => wp_json_encode( $hts_deep_preview ),
		'/*__I18N__*/'              => wp_json_encode( array(
				'detectError'   => __( 'Detection failed:', 'hack-the-seo' ),
				'retry'         => __( 'Retry', 'hack-the-seo' ),
				'timeout'       => __( 'The server did not respond within 20 seconds. A security plugin may be blocking AJAX requests.', 'hack-the-seo' ),
				'serverError'   => __( 'Unknown server error.', 'hack-the-seo' ),
				'badJson'       => __( 'The server response could not be read. Another plugin is probably writing to the page.', 'hack-the-seo' ),
				'repairUndoing'    => __( 'Restoring the previous values…', 'hack-the-seo' ),
				/* translators: %d: number of values restored. */
				'repairRestored'   => __( '%d value(s) restored.', 'hack-the-seo' ),
				/* translators: %d: number of values left as they are. */
				'repairKept'       => __( '%d value(s) left as they are, because they were edited since.', 'hack-the-seo' ),
				'repairUndoFailed' => __( 'The undo failed. Reload the page and try again.', 'hack-the-seo' ),
				'pending'       => __( 'Pending', 'hack-the-seo' ),
				'running'       => __( 'Running…', 'hack-the-seo' ),
				'none'          => __( 'Nothing to import', 'hack-the-seo' ),
				// Réemploi de deux chaînes déjà au catalogue dans les 5 langues, pour
				// que l'écran final cesse d'annoncer « Migration terminée » quand
				// l'utilisateur a refusé l'import. Coût de traduction : nul.
				'doneTitle'     => __( 'Done', 'hack-the-seo' ),
				'error'         => __( 'Error', 'hack-the-seo' ),
				'importing'     => __( 'Importing…', 'hack-the-seo' ),
				'importDone'    => __( 'Import complete.', 'hack-the-seo' ),
				// L'import fini, la sortie secondaire devient la seule action de
				// l'écran : elle prend le libellé et le poids qui vont avec.
				'continueLbl'   => __( 'Continue', 'hack-the-seo' ),
				/* translators: %1$d: progress percentage. %2$d: number of items processed. %3$d: total number of items. */
				'progress'      => __( '%1$d%%: %2$d / %3$d items processed', 'hack-the-seo' ),
				/* translators: %d: number of imported items. */
				'imported'      => __( '%d imported', 'hack-the-seo' ),
				/* translators: %d: number of imported redirect rules. */
				'importedRules' => __( '%d rules imported', 'hack-the-seo' ),
				/* translators: %d: number of imported settings. */
				'importedSet'   => __( '%d settings', 'hack-the-seo' ),
				/* translators: %d: number of items that failed to import. */
				'withErrors'    => __( '%d failed', 'hack-the-seo' ),
				/* translators: %d: number of redirects. */
				'notTaken'      => __( '%d not taken over (rule type not supported, to redo by hand on the Redirects screen)', 'hack-the-seo' ),
				'takeoverError' => __( 'The settings could not be applied.', 'hack-the-seo' ),
				'apply'         => __( 'Apply', 'hack-the-seo' ),
				'applying'      => __( 'Applying…', 'hack-the-seo' ),
				'deactivating'  => __( 'Deactivating…', 'hack-the-seo' ),
				/* translators: %s: name of the previous SEO plugin that was deactivated. */
				'deactivated'   => __( '%s is deactivated. Hack The SEO now handles the site SEO on its own.', 'hack-the-seo' ),
				'deactivateKo'  => __( 'The plugin could not be deactivated. You can do it from the Plugins screen.', 'hack-the-seo' ),
				/* translators: %s: plugin name. */
				'notActive'     => __( '%s is not active on this site: there is nothing to deactivate.', 'hack-the-seo' ),
				'finish'        => __( 'Finish', 'hack-the-seo' ),
				// « duplicate tags » etait FAUX : htsfree_owns() fait s'efface HTS sur
				// tout module deja gere par un concurrent, il n'y a donc pas de
				// balise en double. Ce qui est vrai : tant que l'autre plugin est
				// la, c'est lui qui produit la sortie, donc l'import ne se voit pas.
				/* translators: %s: name of the previous SEO plugin still active. */
				'stillActive'   => __( '%s is still active, so it is still producing the output and your import is not visible yet. Nothing is duplicated.', 'hack-the-seo' ),
				/* translators: %s: name of the previous SEO plugin that was deactivated. */
				'allGood'       => __( '%s is deactivated. The migration is complete.', 'hack-the-seo' ),
				// v1.1.18 : les « \n » de cette chaine sont litteraux (guillemets simples) ; la
				// confirmation affichait « \n\n » en clair. Convertis ici, sans changer la chaine.
				'rollbackAsk'   => str_replace( '\n', "\n", __( 'Roll back the migration?\n\nThe imported redirects will be deleted. The imported metas will be kept.', 'hack-the-seo' ) ),
				'rollbackDone'  => __( 'Migration rolled back. The page will reload.', 'hack-the-seo' ),
				'previewKo'     => __( 'The preview failed:', 'hack-the-seo' ),
				'oldPlugin'     => __( 'the previous plugin', 'hack-the-seo' ),
				'noRejected'    => __( 'No rules were rejected.', 'hack-the-seo' ),
				'noSample'      => __( 'No rules to import.', 'hack-the-seo' ),
			) ),
		'/*__COUNT_LABELS__*/'      => wp_json_encode( array(
				'meta_titles'  => __( 'Meta titles', 'hack-the-seo' ),
				'meta_descs'   => __( 'Meta descriptions', 'hack-the-seo' ),
				'robots'       => __( 'Robots (noindex)', 'hack-the-seo' ),
				'canonical'    => __( 'Canonical URLs', 'hack-the-seo' ),
				'focus_kw'     => __( 'Focus keywords', 'hack-the-seo' ),
				'pillar'       => __( 'Pillar pages', 'hack-the-seo' ),
				'redirections' => __( 'Redirects', 'hack-the-seo' ),
				'og_titles'    => __( 'Open Graph', 'hack-the-seo' ),
			) ),
		'/*__BADGE_UNSUPPORTED__*/' => wp_json_encode( esc_html__( 'Automatic import unavailable', 'hack-the-seo' ) ),
		'/*__TXT_UNSUPPORTED__*/'   => wp_json_encode( esc_html__( 'Hack The SEO cannot read the data from this plugin yet. You can still hand the site SEO over to it, then deactivate the old plugin. Your settings will need to be entered again.', 'hack-the-seo' ) ),
		'/*__BTN_START_IMPORT__*/'  => wp_json_encode( esc_html__( 'Start the import', 'hack-the-seo' ) ),
		'/*__BTN_NO_IMPORT__*/'     => wp_json_encode( esc_html__( 'Set up without importing', 'hack-the-seo' ) ),
		'/*__TASKS__*/'             => wp_json_encode( array(
				array( 'key' => 'meta_title', 'label' => __( 'Meta titles', 'hack-the-seo' ),                          'count' => 'meta_titles' ),
				array( 'key' => 'meta_desc',  'label' => __( 'Meta descriptions', 'hack-the-seo' ),                    'count' => 'meta_descs' ),
				array( 'key' => 'robots',     'label' => __( 'Robots meta (noindex / nofollow)', 'hack-the-seo' ),     'count' => 'robots' ),
				array( 'key' => 'canonical',  'label' => __( 'Canonical URLs', 'hack-the-seo' ),                        'count' => 'canonical' ),
				array( 'key' => 'focus_kw',   'label' => __( 'Focus keywords', 'hack-the-seo' ),                        'count' => 'focus_kw' ),
				array( 'key' => 'pillar',     'label' => __( 'Pillar pages', 'hack-the-seo' ),                          'count' => 'pillar' ),
				array( 'key' => 'og',         'label' => __( 'Open Graph and Twitter Cards', 'hack-the-seo' ),          'count' => 'og_titles' ),
				array( 'key' => 'redirects',  'label' => __( 'Redirects', 'hack-the-seo' ),                             'count' => 'redirections' ),
				array( 'key' => 'globals',    'label' => __( 'Global settings and archive indexing', 'hack-the-seo' ), 'count' => '' ),
				array( 'key' => 'schema',     'label' => __( 'Schema (local business, organization)', 'hack-the-seo' ), 'count' => '' ),
			) ),
		'/*__URL_PLUGINS__*/'       => wp_json_encode( esc_url( admin_url( 'plugins.php' ) ) ),
		'/*__LBL_OPEN_PLUGINS__*/'  => wp_json_encode( esc_html__( 'Open Plugins', 'hack-the-seo' ) ),
		'/*__SUM_TITLES__*/'        => wp_json_encode( esc_html__( 'Meta titles', 'hack-the-seo' ) ),
		'/*__SUM_DESCS__*/'         => wp_json_encode( esc_html__( 'Meta descriptions', 'hack-the-seo' ) ),
		'/*__SUM_ROBOTS__*/'        => wp_json_encode( esc_html__( 'Robots meta', 'hack-the-seo' ) ),
		'/*__SUM_REDIRECTS__*/'     => wp_json_encode( esc_html__( 'Redirects', 'hack-the-seo' ) ),
		'/*__SUM_OG__*/'            => wp_json_encode( esc_html__( 'Open Graph', 'hack-the-seo' ) ),
		'/*__SUM_MISC__*/'          => wp_json_encode( esc_html__( 'Canonical, keywords, pillars', 'hack-the-seo' ) ),
	)
);

htsfree_inline_js( $hts_wizard_js );
?>

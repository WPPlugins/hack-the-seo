<?php
/**
 * Hack The SEO — Écran « Redirections & 404 ».
 *
 * Partial de RENDU uniquement : la sous-page est déclarée par le loader
 * (slug `htsfree-redirections` → hts_free_render_redirections()). Aucun
 * add_menu_page / add_submenu_page ici.
 *
 * Moteur : modules/class-hts-redirects.php (HTS_Redirects).
 *
 * Actions AJAX consommées par cet écran — toutes vérifiées présentes dans le
 * moteur extrait, qui contrôle nonce + manage_options sur chacune :
 *   htsfree_redirect_get_data      → ajax_get_dashboard_data()
 *   htsfree_redirect_action        → ajax_redirect_action()   (add / delete)
 *   htsfree_404_action             → ajax_404_action()         (ignore / redirect /
 *                                accept_suggestion / cleanup_false_positives /
 *                                bulk_rescan_ai / purge_bot_probes)
 *   htsfree_redirect_search_pages  → ajax_search_pages()
 *   htsfree_redirect_run_cleanup   → ajax_run_cleanup()
 *   htsfree_redirect_import_csv    → ajax_import_csv()
 *   htsfree_redirect_export_csv    → ajax_export_csv()
 *
 * La suggestion affichée ici est une SUGGESTION LOCALE PAR SIMILARITÉ DE SLUG
 * (correspondance lexicale calculée sur le site, sans service externe). Elle
 * exige toujours une validation manuelle : aucune application automatique.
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

// Garde explicite : cet écran expose de la donnée d'administration.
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

$htsfree_nonce = wp_create_nonce( 'htsfree_admin_nonce' );
$hts_ajax  = admin_url( 'admin-ajax.php' );

// Lien vers l'assistant d'import, uniquement s'il est réellement livré.
$hts_wizard_url = ( function_exists( 'htsfree_partial_exists' ) && htsfree_partial_exists( 'htsfree-migration-wizard' ) )
	? admin_url( 'admin.php?page=htsfree-migration-wizard' )
	: '';

// Lien d'upsell — les suggestions IA de redirection sont une fonction SaaS (Pro).
$hts_upgrade_url = admin_url( 'admin.php?page=htsfree-upgrade' );
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>
<?php
/*
 * v1.1.18 : module Redirections eteint = aucune action AJAX enregistree. L'ecran restait sur
 * « Loading... » et « Create » repondait « Server error ». On le dit, avec le lien pour le
 * rallumer.
 */
if ( get_option( 'htsfree_module_redirects', '1' ) !== '1' ) {
	HTSFree_DS::out( HTSFree_DS::alert( sprintf(
		/* translators: %s: link to the SEO Settings page. */
		esc_html__( 'Redirects module disabled. Re-enable it in %s to manage your redirects.', 'hack-the-seo' ),
		'<a href="' . esc_url( admin_url( 'admin.php?page=htsfree-seo-settings&stab=modules' ) ) . '">' . esc_html__( 'SEO Settings', 'hack-the-seo' ) . '</a>'
	), 'warning' ) );
	HTSFree_DS::out( HTSFree_DS::page_close() );
	return;
}
?>

<?php // ── Hero ── ?>
<div class="hts-hero" style="position:relative;overflow:hidden;margin-bottom:20px">
	<div style="position:absolute;top:-30px;right:-30px;width:180px;height:180px;border-radius:50%;background:radial-gradient(circle,rgba(0,210,106,.08) 0%,transparent 70%);pointer-events:none"></div>
	<div style="display:flex;align-items:center;justify-content:space-between;position:relative;z-index:1">
		<div style="flex:1">
			<h1 class="hts-hero__title"><?php esc_html_e( 'Redirects', 'hack-the-seo' ); ?></h1>
			<p style="font-size:14px;color:rgba(255,255,255,.55);margin:6px 0 0;line-height:1.5" id="hero-sub"><?php esc_html_e( 'Loading…', 'hack-the-seo' ); ?></p>
		</div>
		<div style="display:flex;gap:14px;position:relative;z-index:1">
			<div style="text-align:center;padding:10px 18px;border-radius:12px;background:rgba(255,255,255,.06)">
				<div style="font-size:24px;font-weight:800;color:var(--hts-success)" id="hero-rules">—</div>
				<div style="font-size:9px;color:rgba(255,255,255,.35);font-weight:600;text-transform:uppercase;letter-spacing:.06em;margin-top:2px"><?php esc_html_e( 'Active redirects', 'hack-the-seo' ); ?></div>
			</div>
			<div style="text-align:center;padding:10px 18px;border-radius:12px;background:rgba(239,68,68,.1)" id="hero-404-box">
				<div style="font-size:24px;font-weight:800;color:var(--hts-danger)" id="hero-404">—</div>
				<div style="font-size:9px;color:rgba(255,255,255,.35);font-weight:600;text-transform:uppercase;letter-spacing:.06em;margin-top:2px"><?php esc_html_e( '404 errors', 'hack-the-seo' ); ?></div>
			</div>
		</div>
	</div>
</div>

<?php
HTSFree_DS::out( HTSFree_DS::tab_bar(
	array(
		array(
			'id'    => 'home',
			'label' => __( 'Overview', 'hack-the-seo' ),
			'icon'  => '',
			'badge' => 0,
		),
		array(
			'id'    => '404s',
			'label' => __( 'Missing pages', 'hack-the-seo' ),
			'icon'  => '',
			'badge' => 0,
		),
		array(
			'id'    => 'rules',
			'label' => __( 'Redirects', 'hack-the-seo' ),
			'icon'  => '',
			'badge' => 0,
		),
	),
	'home'
) );
?>

<div style="margin-top:24px"></div>

<div class="hts-rd">
	<div id="hts-ld" style="text-align:center;padding:30px;color:var(--hts-text-3);font-size:13px"><?php esc_html_e( 'Loading…', 'hack-the-seo' ); ?></div>

	<!-- ═══ VUE D'ENSEMBLE ═══ -->
	<div class="vw active" id="vw-home">

		<?php
		/*
		 * Teaser Pro — Suggestions IA de redirection (emplacement de l'ancienne
		 * carte violette « Suggestions IA » du payant).
		 *
		 * L'auto-suggestion IA (analyse de toutes les 404, meilleure cible +
		 * score de confiance, validation en masse) est une fonction SaaS : c'est
		 * ici un APERÇU verrouillé, pas un bouton mort. Les correspondances
		 * LOCALES par similarité de slug restent pleinement actives plus bas
		 * (section « Dernières erreurs 404 » et onglet « Pages introuvables »).
		 */
		$hts_rd_teaser_rows = array(
			array(
				'from'  => '/blog/old-post',
				'to'    => __( 'Complete SEO guide', 'hack-the-seo' ),
				'score' => '96%',
			),
			array(
				'from'  => '/product/v1',
				'to'    => __( 'Our new collection', 'hack-the-seo' ),
				'score' => '88%',
			),
		);
		?>
		<div style="position:relative;border-radius:18px;overflow:hidden;background:linear-gradient(135deg,var(--hts-geo-soft) 0%,var(--hts-bg) 60%,var(--hts-geo-soft) 100%);border:1px solid var(--hts-geo-border);padding:22px 24px;margin-bottom:24px">
			<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px">
				<div style="display:flex;align-items:center;gap:8px">
					<?php HTSFree_DS::out( HTSFree_DS::icon( 'zap', 16, 'var(--hts-geo)' ) ); ?>
					<span style="font-size:14px;font-weight:700;color:var(--hts-geo-text)"><?php esc_html_e( 'AI redirect suggestions', 'hack-the-seo' ); ?></span>
					<?php HTSFree_DS::out( HTSFree_DS::ultra_badge() ); ?>
				</div>
				<a href="<?php echo esc_url( $hts_upgrade_url ); ?>" style="display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border-radius:10px;background:linear-gradient(135deg,#6366f1,#8b5cf6);color:#fff;font-size:12px;font-weight:700;text-decoration:none;box-shadow:0 4px 14px rgba(99,102,241,.3);white-space:nowrap">
					<?php HTSFree_DS::out( HTSFree_DS::icon( 'zap', 13, '#fff' ) ); ?> <?php esc_html_e( 'See plans', 'hack-the-seo' ); ?>
				</a>
			</div>
			<div style="font-size:12.5px;line-height:1.5;color:var(--hts-text-2);margin-bottom:16px;max-width:640px">
				<?php esc_html_e( 'Ultra scans your 404 errors, suggests the best matching page for each one with a confidence score, and lets you approve them in bulk. Your data stays on your server.', 'hack-the-seo' ); ?>
			</div>
			<div style="position:relative">
				<div aria-hidden="true" style="filter:blur(3px);-webkit-filter:blur(3px);pointer-events:none;user-select:none;opacity:.85">
					<?php foreach ( $hts_rd_teaser_rows as $hts_rd_tr ) : ?>
					<div style="display:flex;align-items:center;gap:12px;padding:12px 16px;border-radius:12px;background:var(--hts-bg);border:1px solid var(--hts-geo-border);margin-bottom:8px">
						<span style="width:8px;height:8px;border-radius:50%;background:var(--hts-danger);flex-shrink:0"></span>
						<div style="flex:1;min-width:0;display:flex;align-items:center;gap:6px;flex-wrap:wrap">
							<code style="font-size:12px;color:var(--hts-danger);font-family:var(--hts-mono)"><?php echo esc_html( $hts_rd_tr['from'] ); ?></code>
							<span style="color:var(--hts-text-3);font-size:11px">&rarr;</span>
							<code style="font-size:12px;color:var(--hts-success);font-weight:600;font-family:var(--hts-mono)"><?php echo esc_html( $hts_rd_tr['to'] ); ?></code>
						</div>
						<span style="font-size:11px;font-weight:700;color:var(--hts-success)"><?php echo esc_html( $hts_rd_tr['score'] ); ?></span>
						<span style="padding:6px 14px;border-radius:10px;background:var(--hts-success);color:#fff;font-size:11px;font-weight:600"><?php esc_html_e( 'Approve', 'hack-the-seo' ); ?></span>
					</div>
					<?php endforeach; ?>
				</div>
				<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none">
					<div style="width:44px;height:44px;border-radius:50%;background:rgba(99,102,241,.16);display:flex;align-items:center;justify-content:center;box-shadow:0 4px 14px rgba(99,102,241,.25)">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--hts-geo)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
					</div>
				</div>
			</div>
		</div>

		<!-- Santé des redirections (chaînes, cibles supprimées, pics de 404) -->
		<div id="health-box"></div>

		<!-- Motifs récurrents détectés -->
		<div id="pat-box"></div>

		<!-- Dernières erreurs 404 -->
		<div id="ov-404-section" style="display:none;margin-bottom:24px">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
				<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Latest 404 errors', 'hack-the-seo' ); ?></span>
				<button style="font-size:12px;font-weight:600;color:var(--hts-accent);background:none;border:none;cursor:pointer;font-family:var(--hts-font)" onclick="htsRN(document.querySelector('[data-tab=&quot;404s&quot;]'))"><?php esc_html_e( 'View all', 'hack-the-seo' ); ?></button>
			</div>
			<div id="ov-404-list"></div>
		</div>

		<!-- Dernières redirections -->
		<div id="ov-rules-section" style="display:none;margin-top:24px">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
				<span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--hts-text-3)"><?php esc_html_e( 'Latest redirects', 'hack-the-seo' ); ?></span>
				<button style="font-size:12px;font-weight:600;color:var(--hts-accent);background:none;border:none;cursor:pointer;font-family:var(--hts-font)" onclick="htsRN(document.querySelector('[data-tab=&quot;rules&quot;]'))"><?php esc_html_e( 'View all', 'hack-the-seo' ); ?></button>
			</div>
			<div id="ov-rules-list"></div>
		</div>
	</div>

	<!-- ═══ PAGES INTROUVABLES ═══ -->
	<div class="vw" id="vw-404s">
		<div style="display:flex;align-items:center;gap:12px;margin-bottom:12px">
			<div style="display:flex;align-items:center;gap:8px;flex:1;padding:8px 14px;border:1.5px solid var(--hts-border);border-radius:10px;background:var(--hts-bg)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'search', 14, 'var(--hts-text-3)' ) ); ?>
				<input id="f-search" type="text" placeholder="<?php esc_attr_e( 'Search a 404 error...', 'hack-the-seo' ); ?>" style="flex:1;border:none;outline:none;font-size:13px;font-family:var(--hts-font);color:var(--hts-text);background:transparent">
			</div>
			<button id="btn-analyse" onclick="_runAnalysis(this)" title="<?php esc_attr_e( 'Cleans up false 404s, then looks for a matching page by slug similarity', 'hack-the-seo' ); ?>" style="display:flex;align-items:center;gap:6px;padding:8px 20px;border-radius:10px;border:none;background:var(--hts-accent);color:#fff;font-size:12px;font-weight:600;cursor:pointer;font-family:var(--hts-font);white-space:nowrap">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'search', 13, '#fff' ) ); ?> <?php esc_html_e( 'Run analysis', 'hack-the-seo' ); ?>
			</button>
			<button onclick="_runCleanup404(this)" title="<?php esc_attr_e( 'Deletes false 404s (WooCommerce, plugins, technical resources)', 'hack-the-seo' ); ?>" style="display:flex;align-items:center;gap:6px;padding:8px 16px;border-radius:10px;border:1px solid var(--hts-border);background:var(--hts-bg);color:var(--hts-text-2);font-size:12px;font-weight:600;cursor:pointer;font-family:var(--hts-font);white-space:nowrap">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'refresh', 13, 'var(--hts-text-3)' ) ); ?> <?php esc_html_e( 'Clean up', 'hack-the-seo' ); ?>
			</button>
			<button onclick="_purgeBots(this)" title="<?php esc_attr_e( 'Deletes false 404s generated by bots and security scanners', 'hack-the-seo' ); ?>" style="display:flex;align-items:center;gap:6px;padding:8px 16px;border-radius:10px;border:1px solid var(--hts-border);background:var(--hts-bg);color:var(--hts-text-2);font-size:12px;font-weight:600;cursor:pointer;font-family:var(--hts-font);white-space:nowrap">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'trash', 13, 'var(--hts-text-3)' ) ); ?> <?php esc_html_e( 'Purge bots', 'hack-the-seo' ); ?>
			</button>
		</div>

		<!-- Barre de progression de l'analyse -->
		<div id="analysis-progress" style="display:none;margin-bottom:12px">
			<div style="display:flex;align-items:center;gap:16px;padding:14px 20px;background:var(--hts-bg);border:1px solid var(--hts-border);border-radius:14px;box-shadow:var(--hts-shadow)">
				<div style="width:32px;height:32px;position:relative;flex-shrink:0">
					<div style="position:absolute;inset:2px;border-radius:50%;border:1px solid var(--hts-border-sub)"></div>
					<div style="position:absolute;inset:0;animation:htsSpin 1.8s linear infinite">
						<div style="width:6px;height:6px;border-radius:50%;background:var(--hts-accent);position:absolute;top:0;left:50%;margin-left:-3px"></div>
					</div>
					<div style="position:absolute;inset:5px;animation:htsSpin 2.8s linear infinite reverse">
						<div style="width:4px;height:4px;border-radius:50%;background:var(--hts-accent);opacity:.5;position:absolute;top:0;left:50%;margin-left:-2px"></div>
					</div>
					<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center">
						<div style="width:5px;height:5px;border-radius:50%;background:var(--hts-accent);opacity:.7;animation:htsPulse 2s ease-in-out infinite"></div>
					</div>
				</div>
				<div style="min-width:0;flex:1">
					<span id="analysis-label" style="font-size:13px;font-weight:600;color:var(--hts-text)"><?php esc_html_e( 'Preparing...', 'hack-the-seo' ); ?></span>
					<div style="margin-top:8px;height:3px;border-radius:2px;background:var(--hts-surface);overflow:hidden">
						<div id="analysis-bar" style="height:100%;width:0%;border-radius:2px;background:var(--hts-accent);transition:width .4s ease"></div>
					</div>
				</div>
			</div>
		</div>

		<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
			<label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:12px;color:var(--hts-text-3)">
				<input type="checkbox" id="f-show-bots" style="accent-color:var(--hts-accent)"> <?php esc_html_e( 'Show all (includes bot/scanner noise)', 'hack-the-seo' ); ?>
			</label>
			<span id="f-count" style="font-size:12px;color:var(--hts-text-3)"></span>
		</div>
		<div id="f-list"></div>
		<div class="hts-hidden" id="f-empty" style="padding:30px 20px;text-align:center;color:var(--hts-text-3);font-size:13px"><?php esc_html_e( 'No 404 errors pending', 'hack-the-seo' ); ?></div>
	</div>

	<!-- ═══ REDIRECTIONS ═══ -->
	<div class="vw" id="vw-rules">
		<!-- Barre d'outils : recherche + ajout + import/export CSV -->
		<div style="display:flex;align-items:center;gap:12px;margin-bottom:16px">
			<div style="display:flex;align-items:center;gap:8px;flex:1;padding:8px 14px;border:1.5px solid var(--hts-border);border-radius:10px;background:var(--hts-bg)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'search', 14, 'var(--hts-text-3)' ) ); ?>
				<input id="r-search" type="text" placeholder="<?php esc_attr_e( 'Search...', 'hack-the-seo' ); ?>" style="flex:1;border:none;outline:none;font-size:13px;font-family:var(--hts-font);color:var(--hts-text);background:transparent">
			</div>
			<button id="btn-add-toggle" style="display:flex;align-items:center;gap:5px;padding:8px 16px;border-radius:10px;border:none;background:var(--hts-accent);color:#fff;font-size:12px;font-weight:600;cursor:pointer;font-family:var(--hts-font)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'plus', 13, '#fff' ) ); ?> <?php esc_html_e( 'Add', 'hack-the-seo' ); ?>
			</button>
			<label style="cursor:pointer;margin:0;display:flex;align-items:center;gap:5px;padding:8px 14px;border-radius:10px;border:1px solid var(--hts-border);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-text-2);font-family:var(--hts-font)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'upload', 13, 'var(--hts-text-3)' ) ); ?> <?php esc_html_e( 'Import a CSV', 'hack-the-seo' ); ?>
				<input type="file" id="imp-file" accept=".csv,.tsv,.txt" style="display:none">
			</label>
			<button onclick="_export()" style="display:flex;align-items:center;gap:5px;padding:8px 14px;border-radius:10px;border:1px solid var(--hts-border);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-text-2);cursor:pointer;font-family:var(--hts-font)">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'download', 13, 'var(--hts-text-3)' ) ); ?> <?php esc_html_e( 'Export', 'hack-the-seo' ); ?>
			</button>
		</div>
		<?php if ( $hts_wizard_url ) : ?>
		<div style="margin:-8px 0 16px;font-size:11px;color:var(--hts-text-3)">
			<?php esc_html_e( 'Coming from another redirect plugin?', 'hack-the-seo' ); ?>
			<a href="<?php echo esc_url( $hts_wizard_url ); ?>" style="color:var(--hts-accent);font-weight:600"><?php esc_html_e( 'Use the import wizard', 'hack-the-seo' ); ?></a>
		</div>
		<?php endif; ?>
		<div id="imp-msg" style="font-size:11px;margin-bottom:8px;display:none"></div>

		<!-- Formulaire d'ajout / modification -->
		<div id="add-form" class="hts-ds-card" style="display:none;padding:16px 20px;margin-bottom:16px;border-radius:14px">
			<div style="display:flex;align-items:center;gap:10px">
				<input id="a-src" placeholder="<?php esc_attr_e( '/old-url', 'hack-the-seo' ); ?>" style="flex:1;padding:9px 12px;border-radius:8px;border:1.5px solid var(--hts-border);font-size:13px;font-family:var(--hts-mono);color:var(--hts-text);background:var(--hts-bg)">
				<span style="color:var(--hts-faint);font-size:13px">&rarr;</span>
				<div class="ac-wrap" style="flex:2">
					<input id="a-tgt" class="hts-ac-input" placeholder="<?php esc_attr_e( 'Search a page or paste a URL', 'hack-the-seo' ); ?>" style="padding:9px 12px;border-radius:8px;border:1.5px solid var(--hts-border);font-size:13px;font-family:var(--hts-mono);color:var(--hts-text);background:var(--hts-bg)" autocomplete="off">
					<div class="ac-drop" id="acd-a-tgt"></div>
				</div>
				<select id="a-typ" style="padding:9px 10px;border-radius:8px;border:1.5px solid var(--hts-border);font-size:13px;font-family:var(--hts-font);color:var(--hts-text);background:var(--hts-bg);cursor:pointer">
					<option>301</option><option>302</option><option>307</option><option>410</option>
				</select>
				<label style="display:flex;align-items:center;gap:4px;font-size:12px;color:var(--hts-text-2);cursor:pointer;white-space:nowrap">
					<input type="checkbox" id="a-rgx" style="accent-color:var(--hts-accent)"> <?php esc_html_e( 'Regex', 'hack-the-seo' ); ?>
				</label>
				<button id="a-submit" onclick="_addRule()" style="padding:9px 20px;border-radius:8px;border:none;background:var(--hts-success);color:#fff;font-size:13px;font-weight:700;cursor:pointer;font-family:var(--hts-font)"><?php esc_html_e( 'Create', 'hack-the-seo' ); ?></button>
			</div>
			<span id="a-msg" style="font-size:11px;margin-top:6px;display:block"></span>
		</div>

		<div id="r-list"></div>
		<button type="button" id="r-more" onclick="_chercherRegles((R.rq&&R.rq.page||0)+1)" style="display:none;margin:8px auto 0;padding:8px 16px;border-radius:10px;border:1px solid var(--hts-border);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-text-2);cursor:pointer;font-family:var(--hts-font)"></button>
		<div class="hts-hidden" id="r-empty" style="padding:30px 20px;text-align:center;color:var(--hts-text-3);font-size:13px"><?php esc_html_e( 'No redirects', 'hack-the-seo' ); ?></div>
	</div>
</div>

<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>

<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
// Nowdoc et non tampon de sortie : l'annuaire exige que tout tampon soit
// referme dans la meme portee de fonction. Ici il n'y a plus de tampon.
$hts_rd_css = <<<'HTSCSS'
.hts-rd .vw{display:none}
.hts-rd .vw.active{display:block}
.hts-rd code{font-family:var(--hts-mono);font-size:11px;background:none;padding:0;border:none;color:inherit;border-radius:0}

/* ── Lignes de carte ── */
.hts-rd .cd-row{padding:10px 20px;border-bottom:1px solid var(--hts-border-sub);display:flex;align-items:center;gap:10px;transition:opacity .25s,max-height .3s,padding .3s}
.hts-rd .cd-row:hover{background:var(--hts-surface)}
.hts-rd .cd-row:last-child{border-bottom:none}

/* ── Pastilles ── */
.hts-rd .dot{width:8px;height:8px;border-radius:50%;display:inline-block;flex-shrink:0}
.hts-rd .dot-g{background:var(--hts-success)}.hts-rd .dot-o{background:var(--hts-caution)}.hts-rd .dot-r{background:var(--hts-danger)}.hts-rd .dot-x{background:var(--hts-gray-200)}

/* ── Boutons en ligne ── */
.hts-rd .bn{padding:6px 14px;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;border:1px solid var(--hts-border);background:var(--hts-bg);color:var(--hts-text);transition:all .15s;white-space:nowrap;display:inline-flex;align-items:center;gap:5px;font-family:var(--hts-font)}
.hts-rd .bn:hover{border-color:var(--hts-accent);color:var(--hts-accent)}
.hts-rd .bn-grn{background:var(--hts-success);color:#fff;border-color:var(--hts-success)}
.hts-rd .bn-grn:hover{background:#059669;border-color:#059669;color:#fff}
.hts-rd .bn-s{padding:5px 10px;font-size:11px;color:var(--hts-text-2)}
.hts-rd .bn-a{padding:5px 10px;border-radius:var(--hts-radius-xs);border:none;background:var(--hts-success-bg);cursor:pointer;font-size:11px;font-weight:600;color:var(--hts-success);font-family:var(--hts-font)}
.hts-rd .bn-i{width:26px;height:26px;border-radius:6px;border:1px solid var(--hts-border-sub);background:var(--hts-bg);cursor:pointer;display:flex;align-items:center;justify-content:center;padding:0}
.hts-rd .bn-i:hover{border-color:var(--hts-border);background:var(--hts-surface)}
.hts-rd .bn-d{color:var(--hts-danger);border-color:var(--hts-danger-bg)}
.hts-rd .bn-d:hover{background:var(--hts-danger-bg)}

/* ── Badges d'origine ── */
.hts-rd .ob{font-size:9px;font-weight:700;padding:2px 7px;border-radius:4px;flex-shrink:0}
.hts-rd .ob-sg{background:var(--hts-accent-bg);color:var(--hts-accent)}
.hts-rd .ob-sl{background:var(--hts-accent-bg);color:var(--hts-accent)}
.hts-rd .ob-mn{background:var(--hts-surface);color:var(--hts-text-3)}
.hts-rd .ob-im{background:#fef3c7;color:#92400e}
.hts-rd .ob-pt{background:#e0e7ff;color:#3730a3}
.hts-rd .tb{font-size:10px;font-weight:700;padding:1px 6px;border-radius:4px;background:var(--hts-accent-bg);color:var(--hts-accent);flex-shrink:0}

/* ── URLs ── */
.hts-rd .ar{display:inline-block;color:var(--hts-faint);margin:0 2px;font-size:12px}

/* ── Motifs récurrents ── */
.hts-rd .pat{background:var(--hts-caution-bg);border-radius:14px;border:1px solid var(--hts-caution);padding:12px 20px;margin-bottom:14px;display:flex;align-items:center;justify-content:space-between;gap:12px}

/* ── Cartes 404 ── */
.hts-rd .f-card{background:var(--hts-bg);border-radius:14px;border:1px solid var(--hts-border);box-shadow:0 1px 2px rgba(0,0,0,.04),0 1px 3px rgba(0,0,0,.03);margin-bottom:8px;overflow:visible;position:relative}
.hts-rd .f-card--sugg{background:linear-gradient(135deg,var(--hts-accent-bg),var(--hts-bg));border-color:var(--hts-accent)}
.hts-rd .f-card .f-main{display:flex;align-items:center;gap:12px;padding:14px 20px}
.hts-rd .f-card .f-url{flex:1;min-width:0}
.hts-rd .f-card .f-url a{display:block;text-decoration:none;padding:0;margin:0;background:none;border:none;box-shadow:none}
.hts-rd .f-card .f-url code{font-size:12px;color:var(--hts-accent);font-family:var(--hts-mono);display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-decoration:none}
.hts-rd .f-card .f-sugg{font-size:11px;margin-top:3px;display:flex;align-items:center;gap:4px}
.hts-rd .f-card .f-sugg a{padding:0;margin:0;background:none;border:none;box-shadow:none}
.hts-rd .f-card .f-hits{font-size:12px;font-weight:700;color:var(--hts-success);font-family:var(--hts-mono);width:40px;text-align:right;flex-shrink:0}
.hts-rd .f-card .f-ago{font-size:10px;color:var(--hts-text-3);width:70px;text-align:right;flex-shrink:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hts-rd .f-card .f-acts{display:flex;gap:4px;flex-shrink:0;min-width:180px;justify-content:flex-end}
.hts-rd .f-card .f-inline{padding:14px 20px;border-top:1px solid var(--hts-border-sub);background:var(--hts-surface);display:flex;align-items:center;gap:12px;border-radius:0 0 14px 14px}

/* ── Cartes de règle ── */
.hts-rd .r-card{background:var(--hts-bg);border-radius:14px;border:1px solid var(--hts-border);box-shadow:0 1px 2px rgba(0,0,0,.04),0 1px 3px rgba(0,0,0,.03);padding:14px 20px;margin-bottom:8px}
.hts-rd .r-card .r-main{display:flex;align-items:center;gap:12px}
.hts-rd .r-card .r-src{font-size:12px;color:var(--hts-text-3);font-family:var(--hts-mono);text-decoration:line-through;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:280px;display:inline-block}
.hts-rd .r-card .r-tgt{font-size:12px;color:var(--hts-accent);font-weight:600;font-family:var(--hts-mono);text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:400px;display:inline-block}
.hts-rd .r-card .r-meta{display:flex;align-items:center;gap:8px;margin-top:3px}
.hts-rd .r-card a{padding:0;margin:0;background:none;border:none;box-shadow:none;text-decoration:none}

/* ── Cartes de la vue d'ensemble ── */
.hts-rd .ov-card{background:var(--hts-bg);border-radius:14px;border:1px solid var(--hts-border);box-shadow:0 1px 2px rgba(0,0,0,.04),0 1px 3px rgba(0,0,0,.03);padding:0;margin-bottom:8px;overflow:visible;position:relative}
.hts-rd .ov-card .ov-main{display:flex;align-items:center;gap:12px;padding:12px 20px}
.hts-rd .ov-card a{padding:0;margin:0;background:none;border:none;box-shadow:none;text-decoration:none}
.hts-rd .ov-card .ov-inline{padding:14px 20px;border-top:1px solid var(--hts-border-sub);background:var(--hts-surface);display:flex;align-items:center;gap:12px;border-radius:0 0 14px 14px}

/* ── Transitions ── */
.hts-rd .f-card,.hts-rd .r-card,.hts-rd .ov-card{transition:opacity .25s,max-height .3s}

/* ── Boutons des formulaires en ligne ── */
.hts-rd .bn-apply{padding:9px 18px;border-radius:8px;border:none;background:var(--hts-success);color:#fff;font-size:12px;font-weight:700;cursor:pointer;font-family:var(--hts-font);flex-shrink:0;white-space:nowrap}
.hts-rd .bn-apply:hover{background:#059669}
.hts-rd .bn-cancel{padding:9px 14px;border-radius:8px;border:1px solid var(--hts-border);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-text-2);cursor:pointer;font-family:var(--hts-font);flex-shrink:0;white-space:nowrap}
.hts-rd .bn-cancel:hover{border-color:var(--hts-text-3)}

/* ── Autocomplétion ── */
.hts-rd .ac-wrap{position:relative;flex:1}
.hts-rd .ac-wrap input{width:100%;box-sizing:border-box}
.hts-rd .ac-drop{position:absolute;top:100%;left:0;right:0;margin-top:4px;background:var(--hts-bg);border-radius:10px;border:1px solid var(--hts-border);box-shadow:0 8px 32px rgba(0,0,0,.12);z-index:50;max-height:320px;overflow-y:auto;display:none}
.hts-rd .ac-drop::-webkit-scrollbar{width:6px}
.hts-rd .ac-drop::-webkit-scrollbar-track{background:transparent}
.hts-rd .ac-drop::-webkit-scrollbar-thumb{background:var(--hts-border);border-radius:3px}
.hts-rd .ac-drop.open{display:block}
.hts-rd .ac-item{width:100%;padding:10px 14px;border:none;border-bottom:1px solid var(--hts-border-sub);background:var(--hts-bg);cursor:pointer;font-family:var(--hts-font);text-align:left;display:block}
.hts-rd .ac-item:last-child{border-bottom:none}
.hts-rd .ac-item:hover{background:var(--hts-surface)}
.hts-rd .ac-item .ac-title{font-size:13px;font-weight:600;color:var(--hts-text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hts-rd .ac-item .ac-url{font-size:11px;color:var(--hts-text-3);font-family:var(--hts-mono);margin-top:1px}

.hts-hidden{display:none!important}
HTSCSS;
htsfree_inline_css( $hts_rd_css );
?>

<?php
// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
// Nowdoc et non tampon de sortie : l'annuaire exige que tout tampon soit
// referme dans la meme portee de fonction. Ici il n'y a plus de tampon.
// Le corps contient des dollars et des antislashs (regex, placeholders) :
// le nowdoc n'interprete rien. Les valeurs PHP sont injectees ensuite via
// des jetons uniques.
$hts_rd_js = <<<'HTSJS'
(function(){
var R = {
	nonce: '__HTS_RD_NONCE__',
	ajax: '__HTS_RD_AJAX__',
	data: null,
	offset: 0
};

/* ═══ Libellés traduits (les clés JS et valeurs ENUM ne changent jamais) ═══ */
var RI18N = __HTS_RD_I18N__;

/* ═══ Toast + modale — helpers du Design System (HTS_DS::page_close) ═══ */
function _toast(msg,type){ if(window._htsToast) window._htsToast(msg,type); }
/* _htsConfirm injecte title/msg en innerHTML : on échappe AVANT de passer
   (les messages peuvent contenir des URLs venant de la base). */
function _confirm(title,msg,okLabel,cls){
	if(!window._htsConfirm) return Promise.resolve(window.confirm(msg));
	return window._htsConfirm(esc(title),esc(msg).replace(/\n/g,'<br>'),okLabel?esc(okLabel):'',cls);
}

/* ═══ Fragments SVG ═══ */
var SVG_X = '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="var(--hts-faint)" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
var SVG_X_DANGER = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--hts-danger)" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
var SVG_EXT = '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="var(--hts-text-3)" stroke-width="2"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>';
var SVG_EDIT = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--hts-text-3)" stroke-width="1.7"><path d="M4 20h16M4 20V16L14.586 5.414a2 2 0 012.828 0L19.586 7.586a2 2 0 010 2.828L9 20"/></svg>';
var SVG_ZAP = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--hts-caution)" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>';
var SVG_BOT = '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="1.7"><rect x="4" y="8" width="16" height="12" rx="2"/><path d="M12 8V4"/><circle cx="9" cy="14" r="1"/><circle cx="15" cy="14" r="1"/></svg>';

/* ═══ NAVIGATION ═══ */
window.htsRN = function(btn) {
	if (!btn) return;
	var view = btn.getAttribute('data-tab') || btn.getAttribute('data-view');
	if (!view) return;
	document.querySelectorAll('.hts-ds-tabs__item').forEach(function(t){t.classList.remove('hts-ds-tabs__item--active')});
	document.querySelectorAll('.hts-rd .vw').forEach(function(v){v.classList.remove('active')});
	btn.classList.add('hts-ds-tabs__item--active');
	var el = document.getElementById('vw-' + view);
	if (el) el.classList.add('active');
	document.querySelectorAll('.hts-ds-tabs__item').forEach(function(t){
		var badge = t.querySelector('.hts-tab-badge-ds');
		if (badge) badge.style.background = t.classList.contains('hts-ds-tabs__item--active') ? 'var(--hts-accent)' : 'var(--hts-text-3)';
	});
};
document.querySelectorAll('.hts-ds-tabs__item').forEach(function(t) {
	t.addEventListener('click', function(e) {
		e.preventDefault();
		htsRN(this);
	});
});

/* ═══ Bascule du formulaire d'ajout ═══ */
/* BUG 17 : remise à zéro complète du formulaire (sort du mode édition, réactive les
   champs source/regex verrouillés pendant l'édition). Appelée à l'ouverture « nouvelle
   règle » et après un enregistrement réussi. */
window._resetAddForm=function(){
	window._editingRuleId=0;
	window._editingRuleNotes='';
	var srcEl=document.getElementById('a-src');if(srcEl){srcEl.value='';srcEl.disabled=false;}
	var tgtEl=document.getElementById('a-tgt');if(tgtEl)tgtEl.value='';
	var rgxEl=document.getElementById('a-rgx');if(rgxEl){rgxEl.checked=false;rgxEl.disabled=false;}
	var btn=document.getElementById('a-submit');if(btn)btn.textContent=RI18N.create;
};
document.getElementById('btn-add-toggle').addEventListener('click', function(){
	var f = document.getElementById('add-form');
	var isHidden = f.style.display === 'none';
	f.style.display = isHidden ? 'block' : 'none';
	if (isHidden) {
		window._resetAddForm();
		document.getElementById('a-msg').textContent = '';
	}
});

/* ═══ CHARGEMENT ═══ */
var _initDone = false;
function load(append) {
	if (!append) R.offset = 0;
	var fd = new FormData();
	fd.append('action','htsfree_redirect_get_data');
	fd.append('nonce',R.nonce);
	fd.append('offset',R.offset||0);
	var showBots=document.getElementById('f-show-bots');
	fd.append('hide_bots',showBots&&showBots.checked?'0':'1');
	fetch(R.ajax,{method:'POST',body:fd})
	.then(function(r){return r.json()})
	.then(function(j){
		if (!j.success) return;
		var d = j.data;
		R.data = d;
		document.getElementById('hts-ld').style.display = 'none';

		/* ── Hero ── */
		var stats = d.stats || {};
		var heroSub = document.getElementById('hero-sub');
		var heroRules = document.getElementById('hero-rules');
		var hero404 = document.getElementById('hero-404');
		/* stats.active_redirects = COUNT réel côté moteur. d.rules est plafonné
		   à 100 lignes : ne jamais compter dessus pour un KPI. */
		var activeCount = (typeof stats.active_redirects !== 'undefined')
			? parseInt(stats.active_redirects,10)||0
			: (d.rules||[]).filter(function(r){return r.enabled=='1'||r.active}).length;
		/* v1.1.18 : 0 est une vraie valeur. Avec «||», zero 404 a traiter retombait sur le
		   total brut (passages de robots compris) : le bandeau affichait 1200 pour une liste vide. */
		var t404 = (typeof stats.total_pending !== 'undefined' && stats.total_pending !== null)
			? (parseInt(stats.total_pending,10)||0)
			: (stats.total_404||d.total_404s||0);
		/* v4.1.43 (round 4) — compteur honnête : sur un journal noyé de bots, seul « à trafic réel »
		   (404 que Google a réellement servies) est actionnable ; + bandeau si le journal est plafonné.
		   Dans le free (pas de GSC), realTxt reste inerte faute de gsc_connected. */
		var realTxt = (stats.gsc_connected && stats.gsc_real_404 != null) ? (' · ' + RI18N.realTraffic.replace('%s', fmtN(stats.gsc_real_404))) : '';
		var floodTxt = stats.flood_capped ? (' · ' + RI18N.floodNotice) : '';
		if (heroSub) heroSub.textContent = (activeCount===1?RI18N.redirActive1:RI18N.redirActiveN).replace('%s',activeCount) + ' · ' + (parseInt(t404,10)===1?RI18N.err4041:RI18N.err404N).replace('%s',t404) + realTxt + floodTxt;
		if (heroRules) heroRules.textContent = fmtN(activeCount);
		if (hero404) hero404.textContent = t404;
		var hero404Box = document.getElementById('hero-404-box');
		if (hero404Box) hero404Box.style.background = t404 > 0 ? 'rgba(239,68,68,.1)' : 'rgba(255,255,255,.06)';

		/* ── Badges des onglets ── */
		document.querySelectorAll('.hts-ds-tabs__item').forEach(function(t) {
			var tabId = t.getAttribute('data-tab');
			var existing = t.querySelector('.hts-tab-badge-ds');
			if (existing) existing.remove();
			var val = 0;
			if (tabId === '404s') val = t404;
			if (tabId === 'rules') val = (d.rules_total!=null) ? (parseInt(d.rules_total,10)||0) : (d.rules||[]).length; /* v1.1.24 : real total */
			if (val > 0) {
				var badge = document.createElement('span');
				badge.className = 'hts-tab-badge-ds';
				badge.style.cssText = 'min-width:18px;height:18px;border-radius:9px;padding:0 5px;color:#fff;font-size:10px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;margin-left:4px';
				badge.style.background = t.classList.contains('hts-ds-tabs__item--active') ? 'var(--hts-accent)' : 'var(--hts-text-3)';
				badge.textContent = val;
				t.appendChild(badge);
			}
		});

		renderHome(d);
		render404s(d);
		R.rq = {q:'', page:0, total:(d.rules_total!=null)?(parseInt(d.rules_total,10)||0):(d.rules||[]).length};
		renderRules(d);
		/* v1.1.24 : a search in progress is replayed on the server after a reload. */
		var _rs=document.getElementById('r-search'); if (_rs && _rs.value.trim() !== '') _chercherRegles(0);
		_acBind();
		if (!_initDone) {
			_initDone = true;
			document.getElementById('r-search').addEventListener('input', _filterRules);
			document.getElementById('f-search').addEventListener('input', _filter404s);
			var _showBots=document.getElementById('f-show-bots');
			if(_showBots)_showBots.addEventListener('change',function(){load()});
		}
	})
	.catch(function(e){
		document.getElementById('hts-ld').textContent = RI18N.loadError + ' ' + e.message;
		document.getElementById('hts-ld').style.color = 'var(--hts-danger)';
	});
}

/* ═══ VUE D'ENSEMBLE ═══ */
function renderHome(d) {
	/* Santé des redirections */
	var hb=document.getElementById('health-box');hb.innerHTML='';
	(d.health||[]).forEach(function(h){
		var sevColor=h.severity==='critical'||h.severity==='error'?'var(--hts-danger)':'var(--hts-caution)';
		var sevIcon=h.severity==='critical'||h.severity==='error'
			?'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="'+sevColor+'" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>'
			:'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="'+sevColor+'" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
		if(h.type==='spike'){
			hb.innerHTML+='<div style="padding:8px 16px;border-radius:8px;background:var(--hts-caution-bg);margin-bottom:10px;font-size:11px;color:var(--hts-caution);display:flex;align-items:center;gap:6px">'
				+sevIcon+'<span>'+esc(h.label)+'</span></div>';
			return;
		}
		var cardHtml='<div class="hts-ds-card" style="margin-bottom:14px;border-color:'+sevColor+'">'
			+'<div style="padding:14px 20px;display:flex;align-items:center;gap:10px;border-bottom:1px solid var(--hts-border-sub)">'+sevIcon
			+'<span style="font-size:13px;font-weight:700;color:'+sevColor+'">'+esc(h.label||h.desc)+'</span></div>'
			+'<div style="padding:0">';
		if((h.type==='chain'||h.type==='loop')&&h.items&&h.items.length){
			(h.items||[]).forEach(function(c){
				window._htsChains=window._htsChains||{};
				window._htsChains[parseInt(c.chain_start_id||c.id,10)||0]=c;
				cardHtml+='<div class="cd-row" style="gap:8px">'
					+'<span class="dot dot-r"></span>'
					+'<code style="flex:1;font-size:11px;color:var(--hts-text)">'+esc(c.chain_start||c.chain||c.loop||'')+'</code>'
					+'<span class="ar">&rarr;</span><code style="font-size:11px;color:var(--hts-caution)">'+esc(c.chain_mid||'')+'</code>'
					+'<span class="ar">&rarr;</span><code style="font-size:11px;color:var(--hts-danger)">'+esc(c.chain_end||'')+'</code>'
					+'<button class="bn bn-s" onclick="'+(h.type==='loop'?'_delRule':'_fixChain')+'('+(parseInt(c.chain_start_id||c.id,10)||0)+')">'+esc(RI18N.fix)+'</button>'
					+'</div>';
			});
		}
		if((h.type==='broken'||h.type==='stale')&&h.items&&h.items.length){
			(h.items||[]).forEach(function(s){
				cardHtml+='<div class="cd-row" style="gap:8px">'
					+'<span class="dot dot-o"></span>'
					+'<div style="flex:1;min-width:0"><code style="font-size:11px;color:var(--hts-text-3);text-decoration:line-through">'+esc(s.source_url||s.source)+'</code><span class="ar">&rarr;</span><code style="font-size:11px;color:var(--hts-danger)">'+esc(s.target_url||s.target)+' ('+esc(s.status||RI18N.deleted)+')</code></div>'
					+'<button class="bn bn-s bn-d" onclick="_delRule('+s.id+')">'+esc(RI18N.del)+'</button>'
					+'</div>';
			});
		}
		cardHtml+='</div></div>';
		hb.innerHTML+=cardHtml;
	});

	/* Motifs récurrents — 2 maximum, uniquement s'ils sont documentés */
	var pb=document.getElementById('pat-box');pb.innerHTML='';
	var patShown=0;
	(d.patterns||[]).forEach(function(p){
		var samples=(p.samples||[]).filter(function(u){return u&&u.length>1&&u.length<120});
		if(!samples.length||p.count<3)return;
		if(patShown>=2)return;
		patShown++;
		var html='<div class="pat">'
			+'<div style="flex:1">'
			+'<div style="display:flex;align-items:center;gap:6px;margin-bottom:4px">'+SVG_ZAP
			+'<span style="font-size:12px;font-weight:700;color:var(--hts-text)">'+esc(p.label||p.pattern)+'</span>'
			+'<span style="font-size:11px;color:var(--hts-text-3)">'+fmtN(p.count)+' URLs</span>'
			+'</div>'
			+'<div style="font-size:11px;color:var(--hts-text-3);margin-bottom:6px">'+esc(p.description||RI18N.patternDefault)+'</div>'
			+'<details style="font-size:11px;color:var(--hts-text-3)"><summary style="cursor:pointer">'+esc(RI18N.examples)+'</summary><div style="margin-top:4px">';
		samples.slice(0,3).forEach(function(url){
			html+='<code style="display:block;font-size:10px;padding:2px 0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+esc(url)+'</code>';
		});
		html+='</div></details></div>';
		if(p.target){
			/* Le motif est stocké dans un dictionnaire global : aucune donnée
			   utilisateur n'est injectée dans l'attribut onclick. */
			window._htsPatterns = window._htsPatterns || {};
			var _patKey = 'pat_' + (window._htsPatternCounter = (window._htsPatternCounter || 0) + 1);
			window._htsPatterns[_patKey] = {
				pat: p.pattern,
				tgt: p.target,
				label: p.label || p.pattern,
				count: p.count,
				samples: p.samples || []
			};
			html+='<button class="bn bn-grn bn-s" onclick="_applyPatSafe(\''+_patKey+'\')">'+esc(RI18N.applyPattern)+'</button>';
		}
		html+='</div>';
		pb.innerHTML+=html;
	});

	/* Dernières erreurs 404 */
	var ov404Sec=document.getElementById('ov-404-section'),ov404List=document.getElementById('ov-404-list');
	var all404=(d.top_404s||[]);
	if(all404.length){
		ov404Sec.style.display='block';
		var h2='';
		all404.slice(0,3).forEach(function(f,i){
			var sc=f.suggested_target?Math.round(parseFloat(f.suggested_score)*100):0;
			var scCol=sc>=75?'var(--hts-success)':sc>=50?'var(--hts-caution)':'var(--hts-danger)';
			var sugUrl=f.suggested_url||f.suggested_target;
			var sugLink=f.suggested_url||('/'+f.suggested_target+'/');
			h2+='<div class="ov-card" id="ovf-'+f.id+'" style="z-index:'+(window._ovRedirecting===i?50:1)+'">'
				+'<div class="ov-main">'
				+'<span class="dot '+(sc>=50?'dot-o':'dot-r')+'"></span>'
				+'<div style="flex:1;min-width:0">'
				+'<a href="'+escA(f.url)+'" target="_blank" rel="noopener" style="text-decoration:none" onclick="event.stopPropagation()"><code style="font-size:12px;color:var(--hts-accent);font-family:var(--hts-mono);display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+esc(f.url)+'</code></a>';
			if(f.suggested_target){
				h2+='<div style="display:flex;align-items:center;gap:4px;margin-top:2px">'
					+'<span style="font-size:11px;color:'+(sc>=50?'var(--hts-success)':'var(--hts-caution)')+'">'+esc(RI18N.closeMatch)+' <a href="'+escA(sugLink)+'" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline" onclick="event.stopPropagation()">'+esc(f.suggested_title||sugUrl)+'</a></span>'
					+'<span style="font-size:10px;font-weight:700;color:'+scCol+'" title="'+escA(RI18N.simTitle)+'">'+sc+'%</span>'
					+'</div>';
			}
			h2+='</div>'
				+'<span style="font-size:12px;font-weight:700;color:var(--hts-success);font-family:var(--hts-mono);width:40px;text-align:right;flex-shrink:0">'+fmtN(f.hit_count||f.hits||0)+'</span>'
				+'<span style="font-size:10px;color:var(--hts-text-3);width:70px;text-align:right;flex-shrink:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+ago(f.last_hit)+'</span>'
				+'<div style="display:flex;gap:4px;flex-shrink:0;justify-content:flex-end">';
			if(sc>=50)h2+='<button class="bn-a" title="'+escA(RI18N.acceptTitle)+'" onclick="f404(\'accept_suggestion\','+f.id+',{},function(){load()})">'+esc(RI18N.approve)+'</button>';
			h2+='<button class="bn bn-s" onclick="_ovRedirect('+i+','+f.id+')">'+esc(RI18N.redirect)+'</button>'
				+'<a href="'+escA(f.url)+'" target="_blank" rel="noopener" class="bn-i">'+SVG_EXT+'</a>'
				+'<button class="bn-i" title="'+escA(RI18N.ignore)+'" onclick="f404(\'ignore\','+f.id+',{},function(){load()})">'+SVG_X+'</button>'
				+'</div></div>';
			/* Formulaire de redirection en ligne */
			h2+='<div class="ov-inline" id="ovi-'+i+'" style="display:none">'
				+'<span style="font-size:12px;font-weight:600;color:var(--hts-text-3);flex-shrink:0">'+esc(RI18N.redirectTo)+'</span>'
				+'<div class="ac-wrap">'
				+'<input id="ovt-'+f.id+'" class="hts-ac-input" placeholder="'+escA(RI18N.searchPh)+'" style="padding:9px 14px;border-radius:8px;border:1.5px solid var(--hts-accent);font-size:13px;font-family:var(--hts-font);color:var(--hts-text);background:var(--hts-bg);outline:none" autocomplete="off">'
				+'<div class="ac-drop" id="acd-ovt-'+f.id+'"></div>'
				+'</div>'
				+'<button class="bn-apply" onclick="_ovApply('+f.id+')">'+esc(RI18N.apply)+'</button>'
				+'<button class="bn-cancel" onclick="_ovCloseRedirect()">'+esc(RI18N.cancel)+'</button>'
				+'</div>';
			h2+='</div>';
		});
		ov404List.innerHTML=h2;
	}else{ov404Sec.style.display='none';}

	/* Dernières redirections */
	var ovRulesSec=document.getElementById('ov-rules-section'),ovRulesList=document.getElementById('ov-rules-list');
	var rules=d.rules||[];
	if(rules.length){
		ovRulesSec.style.display='block';
		var h3='';
		rules.slice(0,3).forEach(function(r){
			var isActive=r.enabled=='1'||r.active;
			var isRegex=r.is_regex=='1'||r.is_regex===1;
			var srcD=r.source_url||r.source,tgtD=r.target_url||r.target;
			if(isRegex){
				srcD=srcD.replace(/\(\.\+\)/g,'*').replace(/^\//,'').replace(/\/$/,'');
				if(srcD)srcD='/'+srcD+'/';
				tgtD=tgtD.replace(/\/\$\d/g,'').replace(/^\//,'/')||RI18N.matchingPage;
				if(tgtD==='/')tgtD=RI18N.matchingPage;
			}
			h3+='<div class="r-card" style="padding:12px 20px"><div class="r-main">'
				+'<span class="dot '+(isActive?'dot-g':'dot-o')+'"></span>'
				+'<div style="flex:1;min-width:0">'
				+'<div style="display:flex;align-items:center;gap:6px">'
				+'<span class="r-src" style="font-size:11px">'+esc(srcD)+'</span>'
				+'<span style="color:var(--hts-faint);font-size:11px">→</span>'
				+'<span class="r-tgt" style="font-size:11px">'+esc(tgtD)+'</span>'
				+'</div>'
				+'<div class="r-meta">'
				+'<span class="tb">'+esc(r.redirect_type||r.type)+'</span>'
				+(isRegex?'<span class="ob" style="background:var(--hts-caution-bg);color:var(--hts-caution)">Regex</span>':'')
				+'<span class="ob '+_originCls(r.origin)+'">'+esc(_originLbl(r.origin))+'</span>'
				+'<span style="font-family:var(--hts-mono);font-size:10px;color:var(--hts-text-3)">'+fmtN(r.hit_count||r.hits||0)+' hits</span>'
				+'</div></div></div></div>';
		});
		ovRulesList.innerHTML=h3;
	}else{ovRulesSec.style.display='none';}
}

/* ═══ Origine d'une règle ═══ */
function _originCls(o){
	if(o==='ai_auto'||o==='ai_suggested')return 'ob-sg';
	if(o==='slug_change')return 'ob-sl';
	if(o==='import')return 'ob-im';
	if(o==='pattern')return 'ob-pt';
	return 'ob-mn';
}
function _originLbl(o){
	if(o==='ai_auto'||o==='ai_suggested')return RI18N.originSuggestion;
	if(o==='slug_change')return RI18N.originSlug;
	if(o==='import')return RI18N.originImport;
	if(o==='pattern')return RI18N.originPattern;
	return RI18N.originManual;
}

/* ═══ LISTE DES 404 ═══ */
function render404s(d) {
	var list=document.getElementById('f-list'),empty=document.getElementById('f-empty'),countEl=document.getElementById('f-count');
	var items=d.top_404s||[];
	if(countEl)countEl.textContent=(items.length===1?RI18N.err4041:RI18N.err404N).replace('%s',items.length);
	if(!items.length){list.innerHTML='';empty.classList.remove('hts-hidden');return;}
	empty.classList.add('hts-hidden');
	var h='';
	items.forEach(function(f,i){
		var sc=f.suggested_target?Math.round(parseFloat(f.suggested_score)*100):0;
		var scCol=sc>=75?'var(--hts-success)':sc>=50?'var(--hts-caution)':'var(--hts-danger)';
		var sugUrl=f.suggested_url||f.suggested_target;
		var hasSugg=sc>=50;
		var isGeo=!!f.is_geo_bot;
		h+='<div class="f-card'+(hasSugg?' f-card--sugg':'')+'" id="fr-'+f.id+'" style="z-index:'+(window._f404Redirecting===i?50:1)+(isGeo?';border-left:3px solid var(--hts-caution)':'')+'">'
			+'<div class="f-main">'
			+'<span class="dot '+(isGeo||hasSugg?'dot-o':'dot-r')+'"></span>'
			+'<div class="f-url">'
			+'<a href="'+escA(f.url)+'" target="_blank" rel="noopener" style="text-decoration:none" onclick="event.stopPropagation()"><code>'+esc(f.url)+'</code></a>';
		if(isGeo){
			h+='<div style="display:inline-flex;align-items:center;gap:4px;margin-left:8px;padding:2px 8px;border-radius:6px;background:rgba(245,158,11,.12);color:#d97706;font-size:10px;font-weight:700;vertical-align:middle" title="'+escA(RI18N.geoTitle)+'">'+SVG_BOT+' '+esc(RI18N.geoBadge)+'</div>';
		}
		if(f.suggested_target){
			var sugLink=f.suggested_url||('/'+f.suggested_target+'/');
			h+='<div class="f-sugg" style="color:'+(hasSugg?'var(--hts-success)':'var(--hts-caution)')+'">'
				+esc(RI18N.closeMatch)+' <a href="'+escA(sugLink)+'" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline" onclick="event.stopPropagation()">'+esc(f.suggested_title||sugUrl)+'</a>'
				+' <span style="font-size:10px;font-weight:700;color:'+scCol+'" title="'+escA(RI18N.simTitle)+'">'+sc+'%</span>'
				+'</div>';
		}
		h+='</div>'
			+'<div class="f-hits">'+fmtN(f.hit_count||f.hits||0)+'</div>'
			+'<div class="f-ago">'+ago(f.last_hit)+'</div>'
			+'<div class="f-acts">';
		if(hasSugg)h+='<button class="bn-a" title="'+escA(RI18N.acceptTitle)+'" onclick="f404(\'accept_suggestion\','+f.id+',{},function(){load()})">'+esc(RI18N.approve)+'</button>';
		h+='<button class="bn bn-s" onclick="_f404Redirect('+i+','+f.id+')">'+esc(RI18N.redirect)+'</button>'
			+'<a href="'+escA(f.url)+'" target="_blank" rel="noopener" class="bn-i">'+SVG_EXT+'</a>'
			+'<button class="bn-i" title="'+escA(RI18N.ignore)+'" onclick="f404(\'ignore\','+f.id+',{},function(){load()})">'+SVG_X+'</button>'
			+'</div></div>';
		/* Formulaire de redirection en ligne */
		h+='<div class="f-inline" id="fi-'+i+'" style="display:none">'
			+'<span style="font-size:12px;font-weight:600;color:var(--hts-text-3);flex-shrink:0">'+esc(RI18N.redirectTo)+'</span>'
			+'<div class="ac-wrap">'
			+'<input id="ft-'+f.id+'" class="hts-ac-input" placeholder="'+escA(RI18N.searchPhEx)+'" style="padding:9px 14px;border-radius:8px;border:1.5px solid var(--hts-accent);font-size:13px;font-family:var(--hts-font);color:var(--hts-text);background:var(--hts-bg);outline:none" autocomplete="off">'
			+'<div class="ac-drop" id="acd-ft-'+f.id+'"></div>'
			+'</div>'
			+'<button class="bn-apply" onclick="_f404Apply('+f.id+')">'+esc(RI18N.apply)+'</button>'
			+'<button class="bn-cancel" onclick="_f404CloseRedirect()">'+esc(RI18N.cancel)+'</button>'
			+'</div>';
		h+='</div>';
	});
	list.innerHTML=h;
	/* Pagination */
	var loadMore=document.getElementById('f-load-more');
	if(!loadMore){
		loadMore=document.createElement('div');
		loadMore.id='f-load-more';
		loadMore.style.cssText='text-align:center;padding:16px 0';
		list.parentNode.insertBefore(loadMore,list.nextSibling);
	}
	/* v4.1.43 (L2-01) — piloter « Charger plus » avec total_browsable (lignes réellement paginables,
	   AVANT soustraction regex) : total_pending peut être plus petit et masquerait le bouton trop tôt. */
	var total=R.data&&R.data.stats?(R.data.stats.total_browsable||R.data.stats.total_pending||0):0;
	var shown=items.length;
	if(total>shown){
		loadMore.innerHTML='<button onclick="_loadMore404s()" style="padding:8px 24px;border-radius:8px;border:1px solid var(--hts-border);background:var(--hts-bg);font-size:12px;font-weight:600;color:var(--hts-text-2);cursor:pointer;font-family:var(--hts-font)">'+esc(RI18N.loadMore)+' ('+shown+' / '+total+')</button>';
		loadMore.style.display='block';
	}else{
		loadMore.style.display='none';
	}
}

/* ═══ LISTE DES REDIRECTIONS ═══ */
function renderRules(d,ajout) {
	var list=document.getElementById('r-list'),empty=document.getElementById('r-empty');
	var rules=d.rules||[];
	if(!rules.length&&!ajout){list.innerHTML='';empty.classList.remove('hts-hidden');_majPlusRegles(0);return;}
	empty.classList.add('hts-hidden');
	var h='';
	rules.forEach(function(r){
		var isActive=r.enabled=='1'||r.active;
		var isRegex=r.is_regex=='1'||r.is_regex===1;
		var srcDisplay=r.source_url||r.source;
		var tgtDisplay=r.target_url||r.target;
		/* Rendu lisible des motifs regex */
		if(isRegex){
			srcDisplay=srcDisplay.replace(/\(\.\+\)/g,'*').replace(/\(\[^\/\]\+\)/g,'*').replace(/^\//,'').replace(/\/$/,'');
			if(srcDisplay)srcDisplay=RI18N.urlsContaining.replace('%s','/'+srcDisplay+'/');
			tgtDisplay=tgtDisplay.replace(/\/\$\d/g,'').replace(/^\//,'/')||RI18N.samePath;
			if(tgtDisplay==='/')tgtDisplay=RI18N.matchingPage;
		}
		var srcTag=isRegex?'<span class="r-src">'+esc(srcDisplay)+'</span>':'<a href="'+escA(r.source_url||r.source)+'" target="_blank" rel="noopener" class="r-src">'+esc(srcDisplay)+'</a>';
		var tgtTag=isRegex?'<span class="r-tgt">'+esc(tgtDisplay)+'</span>':'<a href="'+escA(r.target_url||r.target)+'" target="_blank" rel="noopener" class="r-tgt">'+esc(tgtDisplay)+'</a>';
		/* src/tgt hors onclick : stockés dans un dictionnaire global */
		window._htsRules = window._htsRules || {};
		/* BUG 17 : on stocke aussi type/regex/notes pour que l'édition ne les
		   reconvertisse pas silencieusement à leurs valeurs par défaut (302→301,
		   regex→littéral, notes effacées). */
		window._htsRules[r.id] = {
			src: (r.source_url||r.source||''),
			tgt: (r.target_url||r.target||''),
			type: (r.redirect_type||r.type||'301'),
			regex: isRegex,
			notes: (r.notes||'')
		};
		h+='<div class="r-card" style="opacity:'+(isActive?'1':'0.5')+'">'
			+'<div class="r-main">'
			+'<span class="dot '+(isActive?'dot-g':'dot-o')+'"></span>'
			+'<div style="flex:1;min-width:0">'
			+'<div style="display:flex;align-items:center;gap:6px">'
			+srcTag
			+'<span style="color:var(--hts-faint);font-size:11px">→</span>'
			+tgtTag
			+'</div>'
			+'<div class="r-meta">'
			+'<span class="tb">'+esc(r.redirect_type||r.type)+'</span>'
			+(isRegex?'<span class="ob" style="background:var(--hts-caution-bg);color:var(--hts-caution)">Regex</span>':'')
			+'<span class="ob '+_originCls(r.origin)+'">'+esc(_originLbl(r.origin))+'</span>'
			+'<span style="font-family:var(--hts-mono);font-size:10px;color:var(--hts-text-3)">'+fmtN(r.hit_count||r.hits||0)+' hits</span>'
			+'</div></div>'
			+'<div style="display:flex;gap:4px;flex-shrink:0">'
			+'<button class="bn-i" style="width:28px;height:28px;border:1px solid var(--hts-border)" onclick="_editRule('+r.id+')" title="'+escA(RI18N.editLbl)+'">'+SVG_EDIT+'</button>'
			+'<button class="bn-i" style="width:28px;height:28px;border:1px solid var(--hts-danger-bg)" onclick="_delRule('+r.id+')" title="'+escA(RI18N.del)+'">'+SVG_X_DANGER+'</button>'
			+'</div></div></div>';
	});
	if(ajout)list.insertAdjacentHTML('beforeend',h);else list.innerHTML=h;
	_majPlusRegles(list.querySelectorAll('.r-card').length);
}
/* v1.1.24 : rules arrive in pages of 100; « Show more » and the search ask the server, so every
   rule can be seen, searched and edited. */
function _majPlusRegles(n){
	var b=document.getElementById('r-more');if(!b)return;
	var tot=(R.rq&&R.rq.total!=null)?R.rq.total:n;
	if(n<tot){b.style.display='block';b.textContent=RI18N.showMoreRules.replace('%1$s',n).replace('%2$s',tot);}
	else{b.style.display='none';}
}
window._chercherRegles=function(page){
	if((page||0)>0){if(R.rqOcc)return;R.rqOcc=true;}
	var champ=document.getElementById('r-search');
	var q=champ?(champ.value||'').trim():'';
	var fd=new FormData();fd.append('action','htsfree_redirect_rules_page');fd.append('nonce',R.nonce);fd.append('recherche',q);fd.append('page',page||0);
	fetch(R.ajax,{method:'POST',body:fd}).then(function(r){return r.json()}).then(function(j){
		if((page||0)>0)R.rqOcc=false;
		if(!j.success||!j.data)return;
		if(champ&&q!==(champ.value||'').trim())return;
		R.rq={q:q,page:parseInt(j.data.page,10)||0,total:parseInt(j.data.total,10)||0};
		renderRules({rules:j.data.rules||[]},(page||0)>0);
	}).catch(function(e){if((page||0)>0)R.rqOcc=false;_toast(RI18N.networkError+' '+e.message,'error')});
};
var _rqMinuteur=null;

/* ═══ AJAX — journal 404 (action : htsfree_404_action) ═══ */
window.f404=function(sub,id,extra,cb){
	var fd=new FormData();fd.append('action','htsfree_404_action');fd.append('nonce',R.nonce);fd.append('sub_action',sub);if(id)fd.append('id',id);
	if(extra)Object.keys(extra).forEach(function(k){fd.append(k,extra[k])});
	fetch(R.ajax,{method:'POST',body:fd})
	.then(function(r){
		if(!r.ok)throw new Error('HTTP '+r.status);
		return r.text();
	})
	.then(function(txt){
		try{var j=JSON.parse(txt)}catch(e){throw new Error(RI18N.invalidResponse+' '+txt.substring(0,100))}
		if(!j.success&&j.data){_toast(typeof j.data==='string'?j.data:RI18N.serverError,'error');return}
		if(cb)cb(j);
	})
	.catch(function(e){_toast(RI18N.error+' '+e.message,'error')});
};

/* ═══ Formulaires de redirection en ligne ═══ */
window._f404Redirecting = null;
window._f404Redirect = function(idx, id) {
	_f404CloseRedirect();
	window._f404Redirecting = idx;
	var el = document.getElementById('fi-'+idx);
	if (el) { el.style.display = 'flex'; el.parentNode.style.zIndex = 50; }
};
window._f404CloseRedirect = function() {
	document.querySelectorAll('.f-card .f-inline').forEach(function(el){ el.style.display = 'none'; el.parentNode.style.zIndex = 1; });
	window._f404Redirecting = null;
};
window._f404Apply = function(id) {
	var inp = document.getElementById('ft-'+id);
	if (!inp || !inp.value.trim()) return;
	f404('redirect', id, {target: inp.value.trim()}, function(){ _f404CloseRedirect(); load(); });
};

window._ovRedirecting = null;
window._ovRedirect = function(idx, id) {
	_ovCloseRedirect();
	window._ovRedirecting = idx;
	var el = document.getElementById('ovi-'+idx);
	if (el) { el.style.display = 'flex'; el.parentNode.style.zIndex = 50; }
};
window._ovCloseRedirect = function() {
	document.querySelectorAll('.ov-card .ov-inline').forEach(function(el){ el.style.display = 'none'; el.parentNode.style.zIndex = 1; });
	window._ovRedirecting = null;
};
window._ovApply = function(id) {
	var inp = document.getElementById('ovt-'+id);
	if (!inp || !inp.value.trim()) return;
	f404('redirect', id, {target: inp.value.trim()}, function(){ _ovCloseRedirect(); load(); });
};

/* ═══ ANALYSE DES 404 ═══
   2 étapes, 100 % locales : nettoyage des faux positifs puis recherche
   d'une page proche par similarité de slug. Les suggestions trouvées
   restent à valider une par une. */
window._runAnalysis=function(btn){
	btn.disabled=true;
	var prog=document.getElementById('analysis-progress');
	var bar=document.getElementById('analysis-bar');
	var label=document.getElementById('analysis-label');
	prog.style.display='block';
	bar.style.width='0%';
	var results={clean:0,scanned:0,found:0};

	/* Étape 1/2 — nettoyage des faux positifs */
	label.textContent=RI18N.cleaningFP;bar.style.width='10%';
	f404('cleanup_false_positives',0,{},function(j1){
		results.clean=j1.data&&j1.data.total||0;
		bar.style.width='50%';

		/* Étape 2/2 — recherche de correspondances de slug */
		label.textContent=RI18N.searchingMatches;
		f404('bulk_rescan_ai',0,{},function(j2){
			results.scanned=j2.data&&j2.data.scanned||0;
			results.found=j2.data&&j2.data.found||0;
			bar.style.width='100%';
			label.textContent=RI18N.done;

			setTimeout(function(){
				prog.style.display='none';
				btn.disabled=false;
				var msg=RI18N.analysisDone+'\n\n';
				if(results.clean>0)msg+='• '+RI18N.cleanedLine.replace('%s',results.clean)+'\n';
				if(results.found>0)msg+='• '+RI18N.foundLine.replace('%1$s',results.found).replace('%2$s',results.scanned)+'\n';
				if(results.clean===0&&results.found===0)msg+=RI18N.noChange;
				_toast(msg,'success');
				load();
			},600);
		});
	});
};
window._purgeBots=function(btn){
	_confirm(RI18N.purgeTitle,RI18N.purgeBody,RI18N.purgeOk,'danger').then(function(ok){
		if(!ok)return;
		if(btn)btn.disabled=true;
		f404('purge_bot_probes',0,{},function(j){
			if(btn)btn.disabled=false;
			if(j.success){
				var d=j.data||{};
				_toast(RI18N.purgeToast.replace('%1$s',d.purged).replace('%2$s',d.probes).replace('%3$s',d.spam_bots).replace('%4$s',d.remaining),'success');
				load();
			}
		});
	});
};
window._loadMore404s=function(){
	R.offset=(R.offset||0)+50;
	var fd=new FormData();
	fd.append('action','htsfree_redirect_get_data');
	fd.append('nonce',R.nonce);
	fd.append('offset',R.offset);
	var _sb=document.getElementById('f-show-bots');
	fd.append('hide_bots',_sb&&_sb.checked?'0':'1');
	fetch(R.ajax,{method:'POST',body:fd})
	.then(function(r){return r.json()})
	.then(function(j){
		if(!j.success||!j.data)return;
		var newItems=j.data.top_404s||[];
		if(!newItems.length){
			var btn=document.getElementById('f-load-more');
			if(btn)btn.innerHTML='<span style="font-size:12px;color:var(--hts-text-3)">'+esc(RI18N.all404Shown)+'</span>';
			return;
		}
		R.data.top_404s=(R.data.top_404s||[]).concat(newItems);
		render404s(R.data);
		_acBind();
	})
	.catch(function(e){_toast(RI18N.error+' '+e.message,'error')});
};
/* Ménage manuel du journal 404 (action : htsfree_redirect_run_cleanup) */
window._runCleanup404=function(btn){
	_confirm(RI18N.cleanupTitle,RI18N.cleanupBody,RI18N.cleanupOk).then(function(ok){
		if(!ok)return;
		btn.disabled=true;
		var prev=btn.innerHTML;
		btn.textContent=RI18N.cleaning;
		var fd=new FormData();fd.append('action','htsfree_redirect_run_cleanup');fd.append('nonce',R.nonce);
		fetch(R.ajax,{method:'POST',body:fd}).then(function(r){return r.json()}).then(function(d){
			btn.disabled=false;btn.innerHTML=prev;
			if(d.success){_toast(d.data.message,'success');setTimeout(function(){load()},500);}
			else{_toast(d.data||RI18N.serverError,'error');}
		}).catch(function(e){btn.disabled=false;btn.innerHTML=prev;_toast(RI18N.networkError+' '+e.message,'error');});
	});
};
window._applyPatSafe=function(patKey){
	var p = (window._htsPatterns || {})[patKey];
	if (!p) { _toast(RI18N.patNotFound,'error'); return; }
	var pat = p.pat, tgt = p.tgt, count = p.count;
	var samples = p.samples || [];
	/* Aperçu : source + cible + 3 exemples avant/après */
	var desc = RI18N.sourceLbl + ' ' + pat + '\n';
	desc += RI18N.targetLbl + ' ' + (tgt || '(410 Gone)') + '\n\n';
	if (samples.length > 0) {
		desc += RI18N.examplesMax + '\n';
		samples.slice(0,3).forEach(function(s){
			var preview = tgt || '(410)';
			try {
				var re = new RegExp(pat.replace(/^\//, '/'), 'i');
				preview = s.replace(re, tgt || '/');
			} catch(e){}
			desc += '  ' + s + ' → ' + preview + '\n';
		});
		desc += '\n';
	}
	desc += RI18N.checkTarget;
	_confirm(RI18N.applyForTitle.replace('%s',count||RI18N.these),desc,RI18N.redirect).then(function(ok){
		if(!ok)return;
		var fd=new FormData();fd.append('action','htsfree_redirect_action');fd.append('nonce',R.nonce);fd.append('sub_action','add');
		fd.append('source',pat);fd.append('target',tgt||'/');fd.append('type',tgt?'301':'410');fd.append('is_regex','1');
		fd.append('notes',RI18N.patternNote);
		fetch(R.ajax,{method:'POST',body:fd})
		.then(function(r){return r.json()})
		.then(function(j){
			if(j.success){
				_toast(RI18N.redirectApplied,'success');
				load();
			}else{
				_toast(RI18N.error+' '+(j.data||RI18N.failed),'error');
			}
		})
		.catch(function(e){_toast(RI18N.networkError+' '+e.message,'error')});
	});
};

/* ═══ AJAX — règles de redirection (action : htsfree_redirect_action) ═══ */
function rAjax(sub,id,cb){
	var fd=new FormData();fd.append('action','htsfree_redirect_action');fd.append('nonce',R.nonce);fd.append('sub_action',sub);fd.append('id',id);
	fetch(R.ajax,{method:'POST',body:fd})
	.then(function(r){return r.json()})
	.then(function(j){if(cb)cb(j)})
	.catch(function(e){_toast(RI18N.networkError+' '+e.message,'error')});
}
/* v1.1.18 : « Fix » sur une chaine A -> B -> C faisait pointer A vers C. Il SUPPRIMAIT A,
   qui tombait en 404. La destination finale est lue dans le dictionnaire des chaines (aucune
   donnee utilisateur dans onclick), puis A est modifiee comme par le formulaire. */
window._fixChain=function(id){
	var c=(window._htsChains||{})[id];
	if(!c||!c.chain_end){ _toast(RI18N.networkError,'error'); return; }
	var fd=new FormData();fd.append('action','htsfree_redirect_action');fd.append('nonce',R.nonce);
	fd.append('sub_action','edit');fd.append('id',id);fd.append('target',c.chain_end);fd.append('type',c.redirect_type||301);
	fetch(R.ajax,{method:'POST',body:fd}).then(function(r){return r.json()}).then(function(j){
		if(j&&j.success){ load(); } else { _toast((j&&j.data)?String(j.data):RI18N.networkError,'error'); }
	}).catch(function(e){_toast(RI18N.networkError+' '+e.message,'error')});
};
window._delRule=function(id){_confirm(RI18N.delRuleTitle,RI18N.delRuleBody,RI18N.del,'danger').then(function(ok){if(!ok)return;rAjax('delete',id,function(){load()})})};
window._editRule=function(id){
	/* src/tgt lus depuis le dictionnaire : aucune donnée utilisateur dans onclick */
	var rr=(window._htsRules||{})[id]||{};
	var form=document.getElementById('add-form');
	form.style.display='block';
	document.getElementById('a-src').value=rr.src||'';
	document.getElementById('a-tgt').value=rr.tgt||'';
	/* BUG 17 : restaurer type + mode regex pour ne pas les réécrire à leur valeur
	   par défaut lors de la sauvegarde. */
	var typEl=document.getElementById('a-typ');if(typEl)typEl.value=(rr.type||'301');
	var rgxEl=document.getElementById('a-rgx');if(rgxEl)rgxEl.checked=!!rr.regex;
	/* L'update serveur (sub_action=edit) préserve la source et le mode regex : il ne
	   les modifie pas. On verrouille donc ces deux champs en édition pour ne pas laisser
	   croire qu'ils sont modifiables ici (ce serait une modification ignorée en silence). */
	var srcEl=document.getElementById('a-src');if(srcEl)srcEl.disabled=true;
	if(rgxEl)rgxEl.disabled=true;
	window._editingRuleId=id;
	window._editingRuleNotes=(rr.notes||'');
	var btn=document.getElementById('a-submit');
	if(btn)btn.textContent=RI18N.update;
	form.scrollIntoView({behavior:'smooth',block:'center'});
};
window._filterRules=function(){
	/* v1.1.24 : the search covers all rules (server), not only the 100 displayed. */
	clearTimeout(_rqMinuteur);
	_rqMinuteur=setTimeout(function(){_chercherRegles(0)},300);
};
window._filter404s=function(){
	var q=document.getElementById('f-search').value.toLowerCase();
	document.querySelectorAll('#f-list .f-card').forEach(function(row){
		row.style.display=row.textContent.toLowerCase().indexOf(q)>=0?'':'none';
	});
};
window._addRule=function(){
	var src=document.getElementById('a-src').value.trim();
	var tgt=document.getElementById('a-tgt').value.trim();
	var typ=document.getElementById('a-typ').value;
	var rgx=document.getElementById('a-rgx').checked;
	var msg=document.getElementById('a-msg');
	var editId=window._editingRuleId||0;
	if(!src){msg.textContent=RI18N.srcRequired;msg.style.color='var(--hts-danger)';return;}

	/* 2e passe : désactiver le bouton pendant l'appel — empêche le double-clic (2e POST
	   parallèle). Réactivé dans .then (succès + erreur serveur) et .catch (erreur réseau). */
	var _sub=document.getElementById('a-submit');
	if(_sub&&_sub.disabled)return;
	if(_sub)_sub.disabled=true;

	/* BUG 17 : en édition, on fait un update atomique via sub_action=edit au lieu de
	   delete+add. L'ancien flux supprimait la règle AVANT de la recréer : si l'add
	   échouait (cible vide, boucle, regex invalide, panne réseau…) la règle était perdue
	   définitivement. Il convertissait aussi silencieusement type/regex/notes. edit
	   préserve source + is_regex + notes et journalise la transition côté serveur. */
	var fd=new FormData();fd.append('action','htsfree_redirect_action');fd.append('nonce',R.nonce);
	if(editId){
		fd.append('sub_action','edit');fd.append('id',editId);
		fd.append('target',tgt);fd.append('type',typ);
		fd.append('notes',window._editingRuleNotes||'');
	}else{
		fd.append('sub_action','add');
		fd.append('source',src);fd.append('target',tgt);fd.append('type',typ);fd.append('is_regex',rgx?'1':'0');
	}
	fetch(R.ajax,{method:'POST',body:fd}).then(function(r){return r.json()}).then(function(j){
		if(_sub)_sub.disabled=false;
		if(j.success){
			msg.textContent=editId?RI18N.ruleUpdated:RI18N.ruleCreated;
			msg.style.color='var(--hts-success)';
			window._resetAddForm();
			load();
			setTimeout(function(){msg.textContent='';document.getElementById('add-form').style.display='none'},2000);
		}
		else{msg.textContent=j.data||RI18N.serverError;msg.style.color='var(--hts-danger)';}
	}).catch(function(){if(_sub)_sub.disabled=false;msg.textContent=RI18N.networkError;msg.style.color='var(--hts-danger)';});
};

/* ═══ IMPORT / EXPORT CSV ═══ */
document.getElementById('imp-file').addEventListener('change',function(){
	var file=this.files[0];
	var msg=document.getElementById('imp-msg');
	if(!file)return;
	msg.style.display='block';
	msg.textContent=RI18N.importing;msg.style.color='var(--hts-accent)';
	/* v1.1.24 : import in batches of 2,000 lines, the same file is sent again from line « suite » until the end. */
	var tot={imported:0,errors:0};
	var lot=function(depart){
		var fd=new FormData();fd.append('action','htsfree_redirect_import_csv');fd.append('nonce',R.nonce);fd.append('csv_file',file);fd.append('depart',depart);
		fetch(R.ajax,{method:'POST',body:fd}).then(function(r){return r.json()}).then(function(j){
			if(j.success){tot.imported+=(parseInt(j.data.imported,10)||0);tot.errors+=(parseInt(j.data.errors,10)||0);}
			var suite=j.success?(parseInt(j.data.suite,10)||0):0;
			if(j.success&&suite>depart){lot(suite);return;}
			var fait=RI18N.importedCount.replace('%s',tot.imported)+(tot.errors?' '+RI18N.importErrors.replace('%s',tot.errors):'');
			msg.textContent=j.success?fait:(depart>0?fait+' ':'')+RI18N.error+' '+(j.data||'');
			msg.style.color=j.success?'var(--hts-success)':'var(--hts-danger)';
			if(j.success||depart>0)load();
			setTimeout(function(){msg.style.display='none'},5000);
		}).catch(function(){msg.textContent=RI18N.networkError;msg.style.color='var(--hts-danger)';});
	};
	lot(0);
	this.value='';
});
window._export=function(){
	var fd=new FormData();fd.append('action','htsfree_redirect_export_csv');fd.append('nonce',R.nonce);
	fetch(R.ajax,{method:'POST',body:fd}).then(function(r){return r.json()}).then(function(j){
		if(!j.success||!j.data||!j.data.csv){_toast(RI18N.exportError,'error');return;}
		var blob=new Blob([j.data.csv],{type:'text/csv'});
		var url=URL.createObjectURL(blob);
		var a=document.createElement('a');a.href=url;a.download='hts-redirections-'+new Date().toISOString().slice(0,10)+'.csv';
		document.body.appendChild(a);a.click();document.body.removeChild(a);URL.revokeObjectURL(url);
	}).catch(function(e){_toast(RI18N.networkError+' '+e.message,'error')});
};

/* ═══ AUTOCOMPLÉTION — recherche de page cible ═══ */
var _acTimer=null;
function _acBind(){
	document.querySelectorAll('.hts-ac-input').forEach(function(inp){
		if(inp.dataset.acBound)return;
		inp.dataset.acBound='1';
		var dropId='acd-'+inp.id;
		inp.addEventListener('input',function(){
			var q=inp.value.trim();
			clearTimeout(_acTimer);
			var drop=document.getElementById(dropId);
			if(!drop)return;
			if(q.length<2){drop.classList.remove('open');drop.innerHTML='';return;}
			/* Commence par / ou http : l'utilisateur saisit une URL, pas de recherche */
			if(q.charAt(0)==='/'||q.indexOf('http')===0){drop.classList.remove('open');return;}
			_acTimer=setTimeout(function(){
				var fd=new FormData();
				fd.append('action','htsfree_redirect_search_pages');
				fd.append('nonce',R.nonce);
				fd.append('q',q);
				fetch(R.ajax,{method:'POST',body:fd})
				.then(function(r){return r.json()})
				.then(function(j){
					if(!j.success||!j.data||!j.data.length){drop.classList.remove('open');drop.innerHTML='';return;}
					var html='';
					j.data.forEach(function(p){
						html+='<button class="ac-item" data-url="'+escA(p.url)+'" type="button">'
							+'<div class="ac-title">'+esc(p.title)+'</div>'
							+'<div class="ac-url">'+esc(p.url)+'</div>'
							+'</button>';
					});
					drop.innerHTML=html;
					drop.classList.add('open');
					drop.querySelectorAll('.ac-item').forEach(function(item){
						item.addEventListener('click',function(e){
							e.preventDefault();
							e.stopPropagation();
							inp.value=item.dataset.url;
							drop.classList.remove('open');
							drop.innerHTML='';
						});
					});
				})
				.catch(function(){drop.classList.remove('open');});
			},250);
		});
		/* Fermeture au blur, avec délai pour laisser passer le clic */
		inp.addEventListener('blur',function(){
			setTimeout(function(){
				var drop=document.getElementById(dropId);
				if(drop)drop.classList.remove('open');
			},200);
		});
	});
}

/* ═══ HELPERS ═══ */
function esc(s){if(s===null||s===undefined)return '';var d=document.createElement('div');d.appendChild(document.createTextNode(s));return d.innerHTML}
function escA(s){return esc(s).replace(/'/g,'&#39;').replace(/"/g,'&quot;')}
function ago(d){if(!d)return '';var df=Math.max(0,Math.floor((Date.now()-new Date(String(d).replace(' ','T')).getTime())/1000));if(df<60)return RI18N.agoNow;if(df<3600)return RI18N.agoMin.replace('%s',Math.floor(df/60));if(df<86400)return RI18N.agoH.replace('%s',Math.floor(df/3600));return RI18N.agoD.replace('%s',Math.floor(df/86400))}
function fmtN(n){if(typeof n!=='number')n=parseInt(n,10)||0;return n.toLocaleString()}

/* ═══ Exposition globale (les attributs onclick s'exécutent hors IIFE) ═══ */
window.load = load;

/* ═══ INIT ═══ */
load();
})();
HTSJS;

$hts_rd_js = strtr(
	$hts_rd_js,
	array(
		'__HTS_RD_NONCE__' => esc_js( $htsfree_nonce ),
		'__HTS_RD_AJAX__'  => esc_js( $hts_ajax ),
		'__HTS_RD_I18N__'  => wp_json_encode( array(
			'create'           => __( 'Create', 'hack-the-seo' ),
			'update'           => __( 'Update', 'hack-the-seo' ),
			'fix'              => __( 'Fix', 'hack-the-seo' ),
			'del'              => __( 'Delete', 'hack-the-seo' ),
			'deleted'          => __( 'deleted', 'hack-the-seo' ),
			'patternDefault'   => __( 'Recurring pattern detected', 'hack-the-seo' ),
			'examples'         => __( 'Examples', 'hack-the-seo' ),
			'applyPattern'     => __( 'Apply the pattern', 'hack-the-seo' ),
			'closeMatch'       => __( 'Close match found:', 'hack-the-seo' ),
			'simTitle'         => __( 'Slug similarity computed locally, needs your review', 'hack-the-seo' ),
			'acceptTitle'      => __( 'Create the 301 redirect to the suggested page', 'hack-the-seo' ),
			'approve'          => __( 'Approve', 'hack-the-seo' ),
			'redirect'         => __( 'Redirect', 'hack-the-seo' ),
			'ignore'           => __( 'Ignore', 'hack-the-seo' ),
			'redirectTo'       => __( 'Redirect to:', 'hack-the-seo' ),
			'searchPh'         => __( 'Search a page or paste a URL', 'hack-the-seo' ),
			/* translators: the path in parentheses is only an example of a pasted URL. */
			'searchPhEx'       => __( 'Search a page or paste a URL (e.g. /blog/)', 'hack-the-seo' ),
			'apply'            => __( 'Apply', 'hack-the-seo' ),
			'cancel'           => __( 'Cancel', 'hack-the-seo' ),
			'matchingPage'     => __( 'matching page', 'hack-the-seo' ),
			'samePath'         => __( 'same path without the prefix', 'hack-the-seo' ),
			/* translators: %s: readable form of a regex redirect source. */
			'urlsContaining'   => __( 'URLs containing %s', 'hack-the-seo' ),
			'originSuggestion' => __( 'Suggestion', 'hack-the-seo' ),
			'originSlug'       => __( 'Slug', 'hack-the-seo' ),
			'originImport'     => __( 'Import', 'hack-the-seo' ),
			'originPattern'    => __( 'Pattern', 'hack-the-seo' ),
			'originManual'     => __( 'Manual', 'hack-the-seo' ),
			'geoBadge'         => __( 'GEO opportunity', 'hack-the-seo' ),
			'geoTitle'         => __( 'This URL is requested by generative engine bots (GPTbot, PerplexityBot...). Redirecting it to a relevant page helps your site get cited.', 'hack-the-seo' ),
			'loadMore'         => __( 'Load more', 'hack-the-seo' ),
			'all404Shown'      => __( 'All 404 errors are displayed', 'hack-the-seo' ),
			'loadError'        => __( 'Loading error:', 'hack-the-seo' ),
			'invalidResponse'  => __( 'Invalid response:', 'hack-the-seo' ),
			'serverError'      => __( 'Server error', 'hack-the-seo' ),
			'error'            => __( 'Error:', 'hack-the-seo' ),
			'networkError'     => __( 'Network error:', 'hack-the-seo' ),
			/* translators: 1: number of rules shown, 2: total number of rules. */
			'showMoreRules'    => __( 'Show more (%1$s of %2$s)', 'hack-the-seo' ),
			/* translators: %s: number of active redirect rules. */
			'redirActive1'     => __( '%s active redirect', 'hack-the-seo' ),
			/* translators: %s: number of active redirect rules. */
			'redirActiveN'     => __( '%s active redirects', 'hack-the-seo' ),
			/* translators: %s: number of 404 errors. */
			'err4041'          => __( '%s 404 error', 'hack-the-seo' ),
			/* translators: %s: number of 404 errors. */
			'err404N'          => __( '%s 404 errors', 'hack-the-seo' ),
			/* translators: %s: number of 404s that received real (Search Console) traffic. */
			'realTraffic'      => __( '%s with real traffic', 'hack-the-seo' ),
			'floodNotice'      => __( 'log flooded by bots, purge the noise', 'hack-the-seo' ),
			'cleaningFP'       => __( 'Cleaning up false positives...', 'hack-the-seo' ),
			'searchingMatches' => __( 'Looking for close matches by slug similarity...', 'hack-the-seo' ),
			'done'             => __( 'Done!', 'hack-the-seo' ),
			'analysisDone'     => __( 'Analysis complete:', 'hack-the-seo' ),
			/* translators: %s: number of false-positive 404s removed. */
			'cleanedLine'      => __( '%s false positive(s) cleaned up', 'hack-the-seo' ),
			/* translators: %1$s: number of local suggestions found. %2$s: number of 404s scanned. */
			'foundLine'        => __( '%1$s local suggestion(s) found out of %2$s scanned, awaiting your review', 'hack-the-seo' ),
			'noChange'         => __( 'No changes detected. Everything is up to date.', 'hack-the-seo' ),
			'purgeTitle'       => __( 'Purge bot 404s?', 'hack-the-seo' ),
			'purgeBody'        => __( 'Deletes fake 404s created by bots (security scanners, SEO spam crawlers, probe URLs such as /phpmyadmin, /login, /.env...). Real visitor 404s and GEO opportunities are kept.', 'hack-the-seo' ),
			'purgeOk'          => __( 'Purge', 'hack-the-seo' ),
			/* translators: %1$s: total bot 404s deleted. %2$s: probe URLs. %3$s: spam-bot hits. %4$s: remaining 404s. */
			'purgeToast'       => __( '%1$s bot 404s deleted (%2$s probes + %3$s spam). %4$s remaining.', 'hack-the-seo' ),
			'cleanupTitle'     => __( 'Run the cleanup?', 'hack-the-seo' ),
			'cleanupBody'      => __( 'Deletes fake 404s (WooCommerce, plugins, technical resources). Real 404s are kept.', 'hack-the-seo' ),
			'cleanupOk'        => __( 'Run', 'hack-the-seo' ),
			'cleaning'         => __( 'Cleaning...', 'hack-the-seo' ),
			'patNotFound'      => __( 'Error: pattern not found. Reload the page.', 'hack-the-seo' ),
			'sourceLbl'        => __( 'Source:', 'hack-the-seo' ),
			'targetLbl'        => __( 'Target:', 'hack-the-seo' ),
			'examplesMax'      => __( 'Examples (up to 3):', 'hack-the-seo' ),
			'checkTarget'      => __( 'Check the target before approving. If it points to a 404 page, the redirect will not work. You can edit it later from the Redirects tab.', 'hack-the-seo' ),
			/* translators: %s: number of URLs matching the pattern, or the word "these". */
			'applyForTitle'    => __( 'Apply to %s pages?', 'hack-the-seo' ),
			'these'            => __( 'these', 'hack-the-seo' ),
			'patternNote'      => __( 'Automatically detected pattern', 'hack-the-seo' ),
			'redirectApplied'  => __( 'Redirect applied!', 'hack-the-seo' ),
			'failed'           => __( 'Failed', 'hack-the-seo' ),
			'delRuleTitle'     => __( 'Delete this redirect?', 'hack-the-seo' ),
			'delRuleBody'      => __( 'The rule will be deleted. Visitors will no longer be redirected.', 'hack-the-seo' ),
			'editLbl'          => __( 'Edit', 'hack-the-seo' ),
			'srcRequired'      => __( 'Source required', 'hack-the-seo' ),
			'ruleUpdated'      => __( 'Redirect updated', 'hack-the-seo' ),
			'ruleCreated'      => __( 'Redirect created', 'hack-the-seo' ),
			'importing'        => __( 'Importing...', 'hack-the-seo' ),
			/* translators: %s: number of imported redirect rules. */
			'importedCount'    => __( '%s imported', 'hack-the-seo' ),
			/* translators: %s: number of rows that could not be imported. */
			'importErrors'     => __( '(%s errors)', 'hack-the-seo' ),
			'exportError'      => __( 'Export error', 'hack-the-seo' ),
			'agoNow'           => __( 'now', 'hack-the-seo' ),
			/* translators: %s: number of minutes elapsed. Keep it short: shown in a narrow column. */
			'agoMin'           => __( '%s min', 'hack-the-seo' ),
			/* translators: %s: number of hours elapsed. Keep it short: shown in a narrow column. */
			'agoH'             => __( '%s h', 'hack-the-seo' ),
			/* translators: %s: number of days elapsed. Keep it short: shown in a narrow column. */
			'agoD'             => __( '%s d', 'hack-the-seo' ),
		) ),
	)
);
htsfree_inline_js( $hts_rd_js );
?>

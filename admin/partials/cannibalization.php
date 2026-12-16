<?php
/**
 * Hack The SEO — Écran « Cannibalisation » (« Pages en concurrence »).
 *
 * Partial de RENDU uniquement : la sous-page est déclarée par le loader
 * (slug `htsfree-cannibalization` → hts_free_render_cannibalization()). Aucun
 * add_menu_page / add_submenu_page ici.
 *
 * Moteur : modules/class-hts-cannibalization.php (HTS_Cannibalization).
 *
 * ALLÉGÉ (CDC v2.1, FR-26). La DÉTECTION est intégralement gratuite ; c'est
 * l'EXÉCUTION qui est payante. Coupés en entier, garde comprise :
 *   - « Canonicaliser vers le pilier » / « Rediriger (301) » / « Marquer pour
 *     fusion » : le moteur du gratuit ne porte plus ajax_group_action (fuites
 *     abonnement/paliers, commandeur de cocon, moteur de workflow, journal
 *     d'audit). Remplacés par une barre « Bulk actions » DISCRÈTE sous la
 *     liste : deux liens badgés PRO (rediriger en masse / canonicaliser en un
 *     clic) + « See plans », qui mènent à la page des offres. Ces actions sont
 *     ABSENTES du code (upsell honnête), pas verrouillées. La barre est cachée
 *     au rendu serveur et n'est affichée PAR LE JS qu'une fois des groupes
 *     réellement rendus : l'ancien pro_wall plein écran était la seule chose
 *     visible pendant le chargement AJAX (flash d'upsell sur écran vide).
 *   - « Changer le pilier » / « Définir comme pilier » : l'action
 *     hts_cannibal_change_pillar vivait dans le fichier principal du payant,
 *     hors de l'arbre extrait → aurait été un bouton mort.
 *   - Bouton « Analyser avec l'IA » : renommé « Analyser mes pages ». Le scan
 *     du gratuit est LOCAL (mots-clés + titres) ; la couche embeddings est
 *     retirée. Le mot « IA » aurait été un mensonge.
 *   - Modale « agent non activé » : pointait vers les réglages du payant.
 *
 * Actions AJAX consommées — toutes vérifiées présentes dans le moteur extrait,
 * qui contrôle nonce (htsfree_admin_nonce) + manage_options sur chacune :
 *   htsfree_cannibal_scan         → ajax_scan()
 *   htsfree_cannibal_get_groups   → ajax_get_groups()   (offset / limit / severity)
 *   htsfree_cannibal_get_pairs    → ajax_get_pairs()    (offset / limit / scope)
 *   htsfree_cannibal_exclude_page → ajax_exclude_page() (post_id)
 *   htsfree_cannibal_dismiss      → ajax_dismiss()      (pair_key)
 *
 * DEUX LISTES, PAS UNE (v1.0.14). L'écran ne savait rendre que des GROUPES. Une paire
 * détectée qui n'atteint pas le seuil de regroupement était stockée, comptée… et
 * invisible : le client voyait « 0 groupe / 0 page / 0 critique » sous une date de dernier
 * scan, et un message qui l'invitait à relancer une analyse déjà faite. Le conteneur
 * #hts-cb-pairs rend désormais ces paires, avec l'action recommandée pour chacune
 * (htsfree_cannibal_get_pairs était enregistrée côté moteur mais n'était appelée par personne).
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
	echo '<div class="wrap"><p>' . esc_html__( 'The design system is missing: this screen cannot be displayed.', 'hack-the-seo' ) . '</p></div>';
	return;
}
if ( ! wp_style_is( 'htsfree-ds-tokens', 'enqueued' ) ) {
	HTSFree_DS::css();
}

if ( ! class_exists( 'HTSFree_Cannibalization' ) ) {
	HTSFree_DS::out( HTSFree_DS::page_open( true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	// Traduction NUE ici, et non sa variante échappée : HTS_DS::empty_state
	// échappe déjà $title et $desc en interne. Doubler l'échappement afficherait
	// « n&#039;est » à l'écran. Voir tests/free/i18n-double-escape.php.
	// NB : phpcs:ignore est nécessaire sur CHAQUE ligne — l'annotation posée sur la
	// ligne « echo » ne couvre QUE cette ligne, pas les arguments en dessous.
	HTSFree_DS::out( HTSFree_DS::empty_state( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		__( 'The detection module is not available', 'hack-the-seo' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		__( 'It is not loaded on this installation.', 'hack-the-seo' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	) );
	HTSFree_DS::out( HTSFree_DS::page_close() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	return;
}

$cb_nonce = wp_create_nonce( 'htsfree_admin_nonce' );
$cb_ajax  = admin_url( 'admin-ajax.php' );

$cb            = new HTSFree_Cannibalization();
$cb_pairs_raw  = $cb->get_pairs_visibles(); // v1.1.24 : without pages hidden from Google (pairs stay stored)
$cb_groups_raw = $cb->get_groups();

// Paires réellement AFFICHABLES (pages toujours publiées, non exclues, non redirigées).
// `$cb_pairs_view` = celles qui ne sont dans AUCUN groupe : c'est ce que la section
// « paires » du bas rend. `$cb_pairs_all` = toutes les paires actives, pour le compteur du
// hero. Sans ces deux nombres, l'écran affichait « 0 » partout tout en portant une date de
// dernier scan : le client voyait un écran vide alors que la détection avait bien trouvé
// quelque chose.
$cb_pairs_view   = $cb->get_pairs_page( 0, 1, true );
$cb_pairs_all    = $cb->get_pairs_page( 0, 1, false );
$cb_pairs_total  = (int) ( $cb_pairs_view['total'] ?? 0 );
$cb_pairs_active = (int) ( $cb_pairs_all['total'] ?? 0 );

// Barème périmé : la question se pose pour les DEUX listes. Les groupes portent eux aussi
// un `score_model` ; ne regarder que celui des paires laissait les cartes de groupe afficher
// les scores de l'ancien barème juste sous un bandeau annonçant qu'on ne les affichait pas.
$cb_scores_stale = ! empty( $cb_pairs_all['scores_stale'] ) || ! empty( $cb_groups_raw['scores_stale'] );

$cb_pairs   = (array) ( $cb_pairs_raw['pairs'] ?? array() );
$cb_groups  = (array) ( $cb_groups_raw['groups'] ?? array() );
$cb_scanned = (string) ( $cb_groups_raw['scanned_at'] ?? ( $cb_pairs_raw['scanned_at'] ?? '' ) );

$cb_total_groups = count( $cb_groups );
$cb_total_pages  = (int) ( $cb_groups_raw['total_pages'] ?? 0 );
$cb_critical     = count(
	array_filter(
		$cb_groups,
		function ( $g ) {
			return 'critical' === ( $g['severity'] ?? '' );
		}
	)
);
$cb_warning = count(
	array_filter(
		$cb_groups,
		function ( $g ) {
			return 'warning' === ( $g['severity'] ?? '' );
		}
	)
);
$cb_resolved = count(
	array_filter(
		$cb_pairs,
		function ( $p ) {
			return in_array( $p['status'] ?? '', array( 'dismissed', 'redirected', 'merge_pending' ), true );
		}
	)
);

$cb_has_groups = ! empty( $cb_groups );
$cb_has_pairs  = $cb_pairs_total > 0;

// Un écran « vide » n'est légitime que si RIEN n'est affichable : ni groupe, ni paire.
$cb_has_content = $cb_has_groups || $cb_has_pairs;

// Lien d'upsell — taxonomie utm unifiée (CDC § 5.4.3). Consommé par les trois
// liens de la barre « Bulk actions » (teaser Pro discret sous la liste).
$cb_upgrade_url = admin_url( 'admin.php?page=htsfree-upgrade' );

// ── Hero KPIs ──
// « Critical » et « To watch » sont dérivés de la SÉVÉRITÉ des groupes, donc de leurs
// scores : quand ces scores viennent d'un barème précédent, on affiche un tiret plutôt
// qu'un chiffre que le bandeau juste en dessous déclare ne pas montrer.
$cb_hero_kpis = '<div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:16px">';
foreach ( array(
	array(
		'l' => __( 'Groups', 'hack-the-seo' ),
		'v' => $cb_total_groups,
		'c' => 'rgba(255,255,255,.9)',
	),
	array(
		'l' => __( 'Pages', 'hack-the-seo' ),
		'v' => $cb_total_pages,
		'c' => 'rgba(255,255,255,.9)',
	),
	array(
		'l' => __( 'Pairs', 'hack-the-seo' ),
		'v' => $cb_pairs_active,
		'c' => 'rgba(255,255,255,.9)',
	),
	array(
		'l' => __( 'Critical', 'hack-the-seo' ),
		'v' => $cb_critical,
		'c' => 'var(--hts-danger)',
		'x' => $cb_scores_stale,
	),
	array(
		'l' => __( 'To watch', 'hack-the-seo' ),
		'v' => $cb_warning,
		'c' => 'var(--hts-caution)',
		'x' => $cb_scores_stale,
	),
	array(
		'l' => __( 'Handled', 'hack-the-seo' ),
		'v' => $cb_resolved,
		'c' => 'var(--hts-success)',
	),
) as $cb_k ) {
	$cb_kv = empty( $cb_k['x'] ) ? number_format_i18n( (int) $cb_k['v'] ) : '—';
	$cb_hero_kpis .= '<div style="text-align:center;padding:8px 16px;border-radius:8px;background:rgba(255,255,255,.05)">'
		. '<div style="font-size:18px;font-weight:800;color:' . esc_attr( $cb_k['c'] ) . '">' . esc_html( $cb_kv ) . '</div>'
		. '<div style="font-size:9px;color:rgba(255,255,255,.35);font-weight:600;text-transform:uppercase;letter-spacing:.05em;margin-top:2px">' . esc_html( $cb_k['l'] ) . '</div>'
		. '</div>';
}
$cb_hero_kpis .= '</div>';

if ( $cb_scanned ) {
	$cb_hero_kpis .= '<div style="display:flex;align-items:center;gap:8px;margin-top:14px;font-size:11px;color:rgba(255,255,255,.35)">'
		. HTSFree_DS::dot( 'ok', 6 )
		. '<span>' . esc_html( sprintf( /* translators: %s: date of the last scan. */ __( 'Last scan: %s', 'hack-the-seo' ), $cb_scanned ) ) . '</span>'
		. '</div>';
}
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>
<?php
HTSFree_DS::out( HTSFree_DS::hero(
	__( 'Competing pages', 'hack-the-seo' ),
	__( 'When two of your pages target the same keyword, they compete against each other on Google. Here are the ones that do.', 'hack-the-seo' ),
	$cb_hero_kpis
) );
?>

<div style="margin-top:24px"></div>

<?php if ( $cb_scores_stale ) : ?>

	<?php
	// Les scores stockés viennent d'un barème précédent : ils ne sont PAS comparables à ceux
	// du barème courant. On le dit, et le moteur n'expose ni score ni recommandation tant que
	// l'analyse n'a pas été relancée (get_pairs_page).
	HTSFree_DS::out( HTSFree_DS::alert( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		esc_html__( 'These results were scored by an earlier version of the plugin. Their scores and recommendations are not shown until you run the analysis again.', 'hack-the-seo' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		'info'
	) );
	?>
	<div style="margin-top:20px"></div>

<?php endif; ?>

<?php if ( $cb_has_content ) : ?>

	<?php // ── Filtres + scan ── ?>
	<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:20px;flex-wrap:wrap">
		<?php
		// Les onglets de sévérité filtrent des GROUPES : sans groupe, ils n'ont rien à filtrer.
		// Ils sont aussi masqués quand les scores viennent d'un barème précédent : ils
		// trieraient sur une sévérité que l'écran a justement décidé de ne pas afficher.
		// Les compteurs sont dans des <span> adressables : le JS les remet à jour après
		// chaque chargement, sinon l'écran continuait d'annoncer « Critical (1) » au-dessus
		// d'une liste devenue vide.
		?>
		<div class="hts-ds-tabs" id="hts-cb-tabs"<?php if ( ! $cb_has_groups || $cb_scores_stale ) : ?> style="display:none"<?php endif; ?>>
			<button type="button" class="hts-ds-tabs__item hts-ds-tabs__item--active" data-severity="all" onclick="htsCbFilter('all',this)">
				<span id="hts-cb-tab-all"><?php
					printf(
						/* translators: %s: total number of groups. */
						esc_html__( 'All (%s)', 'hack-the-seo' ),
						esc_html( number_format_i18n( $cb_total_groups ) )
					);
				?></span>
			</button>
			<button type="button" class="hts-ds-tabs__item" data-severity="critical" onclick="htsCbFilter('critical',this)">
				<?php HTSFree_DS::out( HTSFree_DS::dot( 'fail', 6 ) ); ?>
				<span id="hts-cb-tab-critical"><?php
					printf(
						/* translators: %s: number of critical groups. */
						esc_html__( 'Critical (%s)', 'hack-the-seo' ),
						esc_html( number_format_i18n( $cb_critical ) )
					);
				?></span>
			</button>
			<button type="button" class="hts-ds-tabs__item" data-severity="warning" onclick="htsCbFilter('warning',this)">
				<?php HTSFree_DS::out( HTSFree_DS::dot( 'warn', 6 ) ); ?>
				<span id="hts-cb-tab-warning"><?php
					printf(
						/* translators: %s: number of groups to watch. */
						esc_html__( 'To watch (%s)', 'hack-the-seo' ),
						esc_html( number_format_i18n( $cb_warning ) )
					);
				?></span>
			</button>
		</div>
		<?php
		HTSFree_DS::out( HTSFree_DS::button(
			__( 'Analyze my pages', 'hack-the-seo' ),
			'primary',
			'sm',
			array(
				'type'    => 'button',
				'id'      => 'hts-cb-scan',
				'onclick' => 'htsCbScan()',
			),
			HTSFree_DS::icon( 'refresh', 13, 'rgba(255,255,255,.9)' )
		) );
		?>
	</div>

<?php endif; ?>

<?php // ── Barre de progression du scan (partagée par tous les états) ── ?>
<div id="hts-cb-scan-progress" style="display:none;margin-bottom:24px">
	<div style="display:flex;align-items:center;gap:16px;padding:14px 20px;background:var(--hts-bg);border:1px solid var(--hts-border);border-radius:14px;box-shadow:var(--hts-shadow)">
		<div style="width:32px;height:32px;position:relative;flex-shrink:0">
			<div style="position:absolute;inset:2px;border-radius:50%;border:1px solid var(--hts-border-sub)"></div>
			<div style="position:absolute;inset:0;animation:htsSpin 1.8s linear infinite">
				<div style="width:6px;height:6px;border-radius:50%;background:var(--hts-geo);position:absolute;top:0;left:50%;margin-left:-3px"></div>
			</div>
			<div style="position:absolute;inset:5px;animation:htsSpin 2.8s linear infinite reverse">
				<div style="width:4px;height:4px;border-radius:50%;background:var(--hts-geo);opacity:.5;position:absolute;top:0;left:50%;margin-left:-2px"></div>
			</div>
			<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center">
				<div style="width:5px;height:5px;border-radius:50%;background:var(--hts-geo);opacity:.7;animation:htsPulse 2s ease-in-out infinite"></div>
			</div>
		</div>
		<div style="min-width:0;flex:1">
			<div id="hts-cb-scan-label" style="font-size:13px;font-weight:600;color:var(--hts-text)"><?php esc_html_e( 'Analysis in progress…', 'hack-the-seo' ); ?></div>
			<div id="hts-cb-scan-detail" style="font-size:11px;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Preparing…', 'hack-the-seo' ); ?></div>
			<div style="margin-top:8px;width:100%;height:3px;border-radius:2px;background:var(--hts-surface);overflow:hidden">
				<div id="hts-cb-scan-bar" style="height:100%;width:0%;border-radius:2px;background:var(--hts-geo);transition:width .6s ease"></div>
			</div>
		</div>
	</div>
</div>

<?php if ( $cb_has_groups ) : ?>

	<div id="hts-cb-groups"></div>

	<div id="hts-cb-load-more" style="display:none;text-align:center;margin:16px 0">
		<?php
		HTSFree_DS::out( HTSFree_DS::button(
			__( 'Load more groups', 'hack-the-seo' ),
			'default',
			'md',
			array(
				'type'    => 'button',
				'onclick' => 'htsCbLoadMore()',
			)
		) );
		?>
	</div>

	<div id="hts-cb-loading" style="text-align:center;padding:20px;color:var(--hts-text-3);font-size:12px">
		<?php esc_html_e( 'Loading groups…', 'hack-the-seo' ); ?>
	</div>

	<?php
	// ── Teaser Pro discret : actions de masse. Rediriger un groupe entier ou le
	// canonicaliser vers le pilier n'existe PAS dans le code du gratuit (upsell
	// honnête, rien de « verrouillé ») : les liens badgés PRO mènent à la page
	// des offres. display:none au rendu serveur : c'est loadGroups() qui affiche
	// la barre UNE FOIS des groupes réellement rendus, jamais pendant le
	// chargement AJAX ni sur une liste vide (anti-flash).
	?>
	<div id="hts-cb-pro-actions" style="display:none;margin-top:20px">
		<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 16px;background:var(--hts-surface);border:1px solid var(--hts-border-sub);border-radius:var(--hts-radius)">
			<span style="font-size:10px;font-weight:700;color:var(--hts-text-3);text-transform:uppercase;letter-spacing:.05em"><?php esc_html_e( 'Bulk actions', 'hack-the-seo' ); ?></span>
			<a class="hts-ds-btn hts-ds-btn--sm" style="text-decoration:none" href="<?php echo esc_url( $cb_upgrade_url ); ?>" title="<?php esc_attr_e( 'Available with the Ultra plan.', 'hack-the-seo' ); ?>"><?php esc_html_e( 'Redirect in bulk', 'hack-the-seo' ); ?><?php HTSFree_DS::out( HTSFree_DS::ultra_badge() ); ?></a>
			<a class="hts-ds-btn hts-ds-btn--sm" style="text-decoration:none" href="<?php echo esc_url( $cb_upgrade_url ); ?>" title="<?php esc_attr_e( 'Available with the Ultra plan.', 'hack-the-seo' ); ?>"><?php esc_html_e( 'Canonicalize in one click', 'hack-the-seo' ); ?><?php HTSFree_DS::out( HTSFree_DS::ultra_badge() ); ?></a>
			<span style="flex:1;min-width:8px" aria-hidden="true"></span>
			<span style="font-size:11px;color:var(--hts-text-3)"><?php esc_html_e( 'The Ultra plan applies the fix to a whole group at once, reversibly.', 'hack-the-seo' ); ?></span>
			<a href="<?php echo esc_url( $cb_upgrade_url ); ?>" style="font-size:12px;font-weight:600;color:var(--hts-accent);text-decoration:none"><?php esc_html_e( 'See plans', 'hack-the-seo' ); ?></a>
		</div>
	</div>

<?php endif; ?>

<?php if ( $cb_has_content ) : ?>

	<?php
	// ── Paires détectées hors groupe ──
	// La section est présente dans le DOM dès qu'il y a QUELQUE CHOSE à afficher, et non
	// seulement s'il reste des paires au moment du rendu serveur : sinon, quand le client
	// dissolvait le dernier groupe ou traitait la dernière paire, le JS n'avait plus aucun
	// conteneur où écrire et l'écran devenait muet jusqu'au rechargement manuel. Elle est
	// masquée tant qu'elle n'a rien à montrer, et seulement si un groupe est affiché
	// au-dessus (cf. syncPairsSection dans le script plus bas).
	// C'EST LE CORRECTIF DE FOND DE L'ÉCRAN. Une paire dont le score n'atteint pas le seuil
	// de regroupement était détectée, stockée, comptée… et jamais affichée : l'écran ne
	// savait rendre QUE des groupes. Le client voyait « 0 » partout avec une date de scan, et
	// un message qui lui demandait de relancer une analyse déjà faite. Ces paires sont
	// maintenant rendues telles quelles, avec l'action recommandée pour chacune.
	?>
	<div id="hts-cb-pairs-section" style="margin-top:<?php echo esc_attr( $cb_has_groups ? '32px' : '0' ); ?><?php echo $cb_has_pairs ? '' : ';display:none'; ?>">
		<?php
		HTSFree_DS::out( HTSFree_DS::section_title( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$cb_has_groups
				? __( 'Other detected pairs', 'hack-the-seo' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				: __( 'Detected pairs', 'hack-the-seo' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			__( 'Each line is a pair of pages that overlap without forming a group, with the signal that flagged it and the action we suggest.', 'hack-the-seo' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		) );
		?>

		<div id="hts-cb-pairs" style="margin-top:12px"></div>

		<div id="hts-cb-pairs-loading" style="text-align:center;padding:20px;color:var(--hts-text-3);font-size:12px">
			<?php esc_html_e( 'Loading pairs…', 'hack-the-seo' ); ?>
		</div>

		<div id="hts-cb-pairs-more" style="display:none;text-align:center;margin:16px 0">
			<?php
			HTSFree_DS::out( HTSFree_DS::button(
				__( 'Load more pairs', 'hack-the-seo' ),
				'default',
				'md',
				array(
					'type'    => 'button',
					'onclick' => 'htsCbPairsMore()',
				)
			) );
			?>
		</div>
	</div>

<?php endif; ?>

<?php if ( ! $cb_has_content ) : ?>

	<?php if ( $cb_scanned ) : ?>

		<?php
		HTSFree_DS::out( HTSFree_DS::empty_state(
			__( 'No competition detected', 'hack-the-seo' ),
			__( 'None of your pages compete with each other. Run a new analysis after publishing new content.', 'hack-the-seo' ),
			__( 'Run the analysis again', 'hack-the-seo' ),
			array(
				'type'    => 'button',
				'onclick' => 'htsCbScan()',
			)
		) );
		?>

	<?php else : ?>

		<?php
		HTSFree_DS::out( HTSFree_DS::empty_state(
			__( 'No analysis run yet', 'hack-the-seo' ),
			__( 'The analysis compares the keywords and titles of your published pages. It runs on your server, with no data sent.', 'hack-the-seo' ),
			__( 'Analyze my pages', 'hack-the-seo' ),
			array(
				'type'    => 'button',
				'onclick' => 'htsCbScan()',
			)
		) );
		?>

	<?php endif; ?>

<?php endif; ?>

<div id="hts-cb-toast" style="position:fixed;bottom:30px;right:30px;background:var(--hts-success);color:rgba(255,255,255,.95);padding:12px 20px;border-radius:var(--hts-radius);font-size:13px;font-weight:600;z-index:99999;display:none;box-shadow:var(--hts-shadow-lg)"></div>

<?php // ── Modale de confirmation ── ?>
<div class="hts-cb-modal-overlay" id="hts-cb-modal">
	<div class="hts-cb-modal">
		<div class="hts-cb-modal-header">
			<h4 id="hts-cb-modal-title"><?php esc_html_e( 'Confirm', 'hack-the-seo' ); ?></h4>
			<button type="button" class="modal-close" onclick="htsCbModalClose()" aria-label="<?php esc_attr_e( 'Close', 'hack-the-seo' ); ?>">&times;</button>
		</div>
		<div class="hts-cb-modal-body" id="hts-cb-modal-body"></div>
		<div class="hts-cb-modal-footer">
			<?php
			HTSFree_DS::out( HTSFree_DS::button(
				__( 'Cancel', 'hack-the-seo' ),
				'default',
				'md',
				array(
					'type'    => 'button',
					'onclick' => 'htsCbModalClose()',
				)
			) );
			?>
			<button type="button" class="hts-ds-btn hts-ds-btn--primary" id="hts-cb-modal-confirm"><?php esc_html_e( 'Confirm', 'hack-the-seo' ); ?></button>
		</div>
	</div>
</div>

<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>

<?php
// CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
// exigence de l'annuaire wordpress.org. Contenu inchange.
// Nowdoc et non tampon de sortie : l'annuaire exige qu'un tampon ouvert soit
// referme dans la MEME portee. Aucun octet de la feuille ne change.
$hts_cb_css = <<<'HTSCSS'
.hts-cb-group{background:var(--hts-bg);border:1px solid var(--hts-border);border-radius:var(--hts-radius-lg);margin-bottom:12px;overflow:hidden;box-shadow:var(--hts-shadow)}
.hts-cb-group.critical{border-color:var(--hts-danger)}
.hts-cb-group.warning{border-color:var(--hts-caution)}
.hts-cb-group-head{display:flex;align-items:center;padding:16px 20px;cursor:pointer;gap:12px}
.hts-cb-group-head:hover{background:var(--hts-surface)}
.hts-cb-group-score{font-size:22px;font-weight:800;min-width:45px;text-align:center}
.hts-cb-group-score.crit{color:var(--hts-danger)}
.hts-cb-group-score.warn{color:var(--hts-caution)}
.hts-cb-group-score.safe{color:var(--hts-success)}
.hts-cb-group-info{flex:1;min-width:0}
.hts-cb-group-kw{font-size:14px;font-weight:700;color:var(--hts-text)}
.hts-cb-group-kw .keyword{background:var(--hts-caution-bg);color:var(--hts-caution);padding:2px 8px;border-radius:4px;font-size:12px;font-weight:600;margin-left:6px}
.hts-cb-group-meta{font-size:11px;color:var(--hts-text-3);margin-top:3px;display:flex;gap:12px;flex-wrap:wrap}
.hts-cb-group-chevron{font-size:18px;color:var(--hts-text-3);transition:transform var(--hts-dur-normal)}
.hts-cb-group.open .hts-cb-group-chevron{transform:rotate(90deg)}
.hts-cb-group-body{display:none;border-top:1px solid var(--hts-border-sub);padding:16px 20px}
.hts-cb-group.open .hts-cb-group-body{display:block}
.hts-cb-best-bar{background:var(--hts-accent-bg);border:1px solid var(--hts-accent);border-radius:var(--hts-radius-sm);padding:10px 14px;margin-bottom:14px;display:flex;align-items:center;gap:10px;font-size:12px;flex-wrap:wrap}
.hts-cb-best-bar .label{font-weight:700;color:var(--hts-accent)}
.hts-cb-best-bar a{color:var(--hts-accent);text-decoration:none}
.hts-cb-best-bar a:hover{text-decoration:underline}
.hts-cb-advice{background:var(--hts-caution-bg);border:1px solid var(--hts-caution);border-radius:var(--hts-radius-sm);padding:10px 14px;margin-bottom:14px;font-size:12px;color:var(--hts-caution);line-height:1.5}
.hts-cb-table{width:100%;border-collapse:collapse;font-size:12px}
.hts-cb-table th{text-align:left;font-size:10px;color:var(--hts-text-3);text-transform:uppercase;font-weight:600;letter-spacing:.3px;padding:6px 8px;border-bottom:1px solid var(--hts-border-sub);white-space:nowrap}
.hts-cb-table td{padding:8px;border-bottom:1px solid var(--hts-border-sub);vertical-align:top}
.hts-cb-table tr:last-child td{border-bottom:none}
.hts-cb-table .best-row{background:var(--hts-success-bg)}
.hts-cb-table a{color:var(--hts-accent);text-decoration:none;font-weight:500}
.hts-cb-table a:hover{text-decoration:underline}
.hts-cb-table .num-cell{text-align:right;font-family:var(--hts-mono);font-size:11px}
.hts-cb-exclude{font-size:11px;color:var(--hts-text-3);background:none;border:none;cursor:pointer;text-decoration:underline;font-family:var(--hts-font);padding:0;margin-left:6px}
.hts-cb-actions{display:flex;gap:8px;margin-top:14px;flex-wrap:wrap;align-items:center}
.hts-cb-pair{display:flex;align-items:flex-start;gap:14px;padding:14px 18px;background:var(--hts-bg);border:1px solid var(--hts-border);border-radius:var(--hts-radius);margin-bottom:8px}
.hts-cb-pair.critical{border-color:var(--hts-danger)}
.hts-cb-pair.warning{border-color:var(--hts-caution)}
.hts-cb-pair-score{font-size:19px;font-weight:800;min-width:42px;text-align:center;line-height:1.2}
.hts-cb-pair-score small{display:block;font-size:9px;font-weight:600;color:var(--hts-text-3);text-transform:uppercase;letter-spacing:.05em}
.hts-cb-pair-main{flex:1;min-width:0}
.hts-cb-pair-main a{color:var(--hts-accent);text-decoration:none;font-weight:500;font-size:13px}
.hts-cb-pair-main a:hover{text-decoration:underline}
.hts-cb-pair-line{margin-bottom:3px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hts-cb-pair-meta{font-size:11px;color:var(--hts-text-3);margin-top:6px;display:flex;gap:12px;flex-wrap:wrap}
.hts-cb-pair-side{width:210px;flex-shrink:0;text-align:right}
.hts-cb-pair-action{font-size:12px;font-weight:700;color:var(--hts-text)}
.hts-cb-pair-reason{font-size:11px;color:var(--hts-text-3);margin-top:3px;line-height:1.45;text-align:right}
.hts-cb-pair-side .hts-cb-exclude{margin:8px 0 0 0;display:inline-block}
@media (max-width:782px){.hts-cb-pair{flex-wrap:wrap}.hts-cb-pair-side{width:100%;text-align:left}.hts-cb-pair-reason{text-align:left}}
.hts-cb-modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:100000;display:none;align-items:center;justify-content:center}
.hts-cb-modal-overlay.open{display:flex}
.hts-cb-modal{background:var(--hts-bg);border-radius:var(--hts-radius-lg);width:95%;max-width:540px;max-height:80vh;overflow:hidden;box-shadow:var(--hts-shadow-lg);display:flex;flex-direction:column}
.hts-cb-modal-header{padding:18px 22px;border-bottom:1px solid var(--hts-border-sub);display:flex;align-items:center;gap:10px}
.hts-cb-modal-header h4{margin:0;font-size:15px;font-weight:700;color:var(--hts-text);flex:1}
.hts-cb-modal-header .modal-close{background:none;border:none;font-size:18px;color:var(--hts-text-3);cursor:pointer;padding:4px 8px;border-radius:var(--hts-radius-xs)}
.hts-cb-modal-body{padding:18px 22px;overflow-y:auto;flex:1;font-size:13px;color:var(--hts-text-2);line-height:1.6}
.hts-cb-modal-footer{padding:14px 22px;border-top:1px solid var(--hts-border-sub);display:flex;gap:10px;justify-content:flex-end}
HTSCSS;

htsfree_inline_css( $hts_cb_css );
?>

<?php
// JS servi par le coeur (wp_add_inline_script), imprime dans le pied.
// Le corps est un NOWDOC : rien n'y est interprete, ni les $ de jQuery ni les
// placeholders %1$s / %2$s. Les valeurs calculees par PHP sont injectees
// ensuite par strtr() sur des jetons @@HTSnn@@ qui n'existent nulle part
// ailleurs dans le corps. Sortie identique a l'octet pres a l'ancien tampon.
$hts_cb_js = <<<'HTSJS'
(function(){
	'use strict';

	var ajaxUrl  = @@HTS01@@;
	var nonce    = @@HTS02@@;
	var PER_PAGE = 20;

	/* Seuils SERVIS PAR LE MOTEUR, jamais recopiés à la main : la couleur d'une carte de
	   groupe et la sévérité calculée en PHP doivent bouger ensemble si le barème évolue. */
	var TH_CRIT = @@HTS03@@;
	var TH_WARN = @@HTS04@@;

	var currentOffset   = 0;
	var currentSeverity = 'all';
	var requestId       = 0; /* anti-stale : on ignore les réponses périmées */

	var L = {
		competing:  @@HTS05@@,
		scoreMeta:  @@HTS06@@,
		pairs:      @@HTS07@@,
		best:       @@HTS08@@,
		colPage:    @@HTS09@@,
		colScore:   @@HTS10@@,
		colClicks:  @@HTS11@@,
		colImpr:    @@HTS12@@,
		colPos:     @@HTS13@@,
		colLinks:   @@HTS14@@,
		colDate:    @@HTS15@@,
		exclude:    @@HTS16@@,
		excludeTip: @@HTS17@@,
		excludeT:   @@HTS18@@,
		excludeB:   @@HTS19@@,
		ignore:     @@HTS20@@,
		ignoreT:    @@HTS21@@,
		ignoreB:    @@HTS22@@,
		ignoreOk:   @@HTS23@@,
		excludeOk:  @@HTS24@@,
		protected:  @@HTS25@@,
		confirm:    @@HTS26@@,
		errPrefix:  @@HTS27@@,
		netErr:     @@HTS28@@,
		loadErr:    @@HTS29@@,
		scanDone:   @@HTS30@@,
		scanResult: @@HTS31@@,
		scanFail:   @@HTS32@@,
		/* ── Liste des paires (détections hors groupe) ── */
		pairsErr:   @@HTS33@@,
		pairsNone:  @@HTS34@@,
				sigKeyword: @@HTS35@@,
		sigTitles:  @@HTS36@@,
		riskLabel:  @@HTS37@@,
		notScored:  @@HTS38@@,
		rescanHint: @@HTS39@@,
		/* ── États vides et compteurs d'onglets ── */
		groupsNone:   @@HTS40@@,
		groupsFilter: @@HTS41@@,
		rescanGroup:  @@HTS42@@,
				tabAll:       @@HTS43@@,
		tabCritical:  @@HTS44@@,
		tabWarning:   @@HTS45@@	};

	/* Étapes affichées pendant le scan. Elles décrivent ce que fait vraiment le
	   moteur du gratuit : comparaison locale de mots-clés et de titres. */
	var scanSteps = [
		{ pct: 10, label: @@HTS46@@, detail: @@HTS47@@ },
		{ pct: 35, label: @@HTS48@@, detail: @@HTS49@@ },
		{ pct: 60, label: @@HTS50@@, detail: @@HTS51@@ },
		{ pct: 85, label: @@HTS52@@, detail: @@HTS53@@ }
	];

	function htsPost( action, data ) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', nonce);
		for ( var k in data ) {
			if ( Array.isArray( data[k] ) ) {
				data[k].forEach(function(v){ fd.append(k + '[]', v); });
			} else {
				fd.append(k, data[k]);
			}
		}
		return fetch( ajaxUrl, { method: 'POST', body: fd } ).then(function(r){ return r.json(); });
	}

	function toast( msg, isError ) {
		var t = document.getElementById('hts-cb-toast');
		if ( ! t ) { return; }
		t.textContent = msg;
		t.style.background = isError ? 'var(--hts-danger)' : 'var(--hts-success)';
		t.style.display = 'block';
		setTimeout(function(){ t.style.display = 'none'; }, isError ? 5000 : 3000);
	}

	/* Échappe AUSSI les quotes : sûr en contexte attribut (href/data-*), pas
	   seulement en contexte texte. */
	function esc( str ) {
		return String( str == null ? '' : str ).replace(/[&<>"']/g, function(c){
			return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c];
		});
	}
	function sprintf1( tpl, a ) { return String(tpl).replace('%s', a); }
	function sprintf2( tpl, a, b ) { return String(tpl).replace('%1$s', a).replace('%2$s', b); }
	function trimStr( str, len ) { str = str || ''; return str.length > len ? str.substring(0, len) + '…' : str; }
	/* Colonnes GSC uniquement. null/undefined = trafic JAMAIS MESURÉ (pas de table
	   GSC) → « — ». Afficher 0 ferait passer une absence de mesure pour une mesure. */
	function fmtNum( n ) {
		if ( n === null || typeof n === 'undefined' || n === '' ) { return '—'; }
		var v = Number( n );
		if ( isNaN( v ) ) { return '—'; }
		return v.toLocaleString( document.documentElement.lang || undefined );
	}
	function fmtDate( d ) {
		if ( ! d ) { return '—'; }
		var dt = new Date( d );
		if ( isNaN( dt ) ) { return '—'; }
		return dt.toLocaleDateString( document.documentElement.lang || undefined );
	}
	function scoreColor( s ) {
		if ( s >= 60 ) { return 'var(--hts-success)'; }
		if ( s >= 30 ) { return 'var(--hts-caution)'; }
		return 'var(--hts-text-3)';
	}
	/* Même convention que le moteur : la clé d'une paire est « min_max ». */
	function pairKey( a, b ) {
		a = parseInt(a, 10); b = parseInt(b, 10);
		return Math.min(a, b) + '_' + Math.max(a, b);
	}

	function renderGroup( g ) {
		var severity  = g.severity || 'ok';
		/* Le moteur retire score / moyenne / sévérité quand ils viennent d'un barème
		   précédent : on affiche alors « — / Not scored », comme pour les paires, au lieu
		   d'un chiffre en gros sous un bandeau qui dit ne pas montrer les scores. */
		var hasScore  = ( g.max_score !== null && typeof g.max_score !== 'undefined' );
		var maxScore  = hasScore ? ( g.max_score || 0 ) : null;
		var avgScore  = ( g.avg_score === null || typeof g.avg_score === 'undefined' ) ? null : g.avg_score;
		var keyword   = g.keyword || '';
		var pages     = g.pages || [];
		var pageCount = g.page_count || pages.length;
		var pairsCt   = g.pairs_count || 0;
		var bestId    = g.pillar_id || 0;
		var bestTitle = g.pillar_title || '';
		var groupId   = g.id || '';
		var scoreCls  = ! hasScore ? 'safe' : ( maxScore >= TH_CRIT ? 'crit' : ( maxScore >= TH_WARN ? 'warn' : 'safe' ) );

		var bestScore = 0;
		for ( var i = 0; i < pages.length; i++ ) {
			if ( parseInt(pages[i].post_id, 10) === parseInt(bestId, 10) ) {
				bestScore = pages[i].pillar_score || 0;
				break;
			}
		}

		var html = '<div class="hts-cb-group ' + esc(severity) + '" data-severity="' + esc(severity) + '" data-group-id="' + esc(groupId) + '">';
		html += '<div class="hts-cb-group-head" onclick="htsCbToggle(this.parentNode)">';
		if ( hasScore ) {
			html += '<div class="hts-cb-group-score ' + scoreCls + '">' + maxScore + '</div>';
		} else {
			html += '<div class="hts-cb-group-score" style="font-size:15px;color:var(--hts-text-3)" title="' + esc(L.rescanGroup) + '">—</div>';
		}
		html += '<div class="hts-cb-group-info"><div class="hts-cb-group-kw">' + esc( sprintf1( L.competing, pageCount ) );
		if ( keyword ) { html += ' <span class="keyword">' + esc(keyword) + '</span>'; }
		html += '</div><div class="hts-cb-group-meta"><span>'
			+ ( hasScore ? esc( sprintf2( L.scoreMeta, maxScore, ( avgScore === null ? '—' : avgScore ) ) ) : esc(L.notScored) )
			+ '</span>';
		html += '<span>' + esc( sprintf1( L.pairs, pairsCt ) ) + '</span>';
		html += '</div></div><div class="hts-cb-group-chevron">&rsaquo;</div></div>';

		html += '<div class="hts-cb-group-body">';

		if ( bestId ) {
			html += '<div class="hts-cb-best-bar">';
			html += '<span class="label">' + esc(L.best) + '</span>';
			html += '<a href="' + esc( g.pillar_url || ('/?p=' + bestId) ) + '" target="_blank" rel="noopener">' + esc(bestTitle) + '</a>';
			html += '<span style="font-size:11px;color:var(--hts-accent);font-weight:600">(' + bestScore + '/100)</span>';
			html += '</div>';
		}

		var advice = g.advice || '';
		if ( advice ) { html += '<div class="hts-cb-advice">' + esc(advice) + '</div>'; }

		html += '<table class="hts-cb-table"><thead><tr>';
		html += '<th>' + esc(L.colPage) + '</th>';
		html += '<th style="text-align:right">' + esc(L.colScore) + '</th>';
		html += '<th style="text-align:right">' + esc(L.colClicks) + '</th>';
		html += '<th style="text-align:right">' + esc(L.colImpr) + '</th>';
		html += '<th style="text-align:right">' + esc(L.colPos) + '</th>';
		html += '<th style="text-align:right">' + esc(L.colLinks) + '</th>';
		html += '<th style="text-align:right">' + esc(L.colDate) + '</th>';
		html += '</tr></thead><tbody>';

		for ( var p = 0; p < pages.length; p++ ) {
			var pg     = pages[p];
			var isBest = parseInt(pg.post_id, 10) === parseInt(bestId, 10);
			var ps     = pg.pillar_score || 0;
			var pos    = parseFloat(pg.avg_position) || 0;

			html += '<tr class="' + ( isBest ? 'best-row' : '' ) + '" data-pid="' + parseInt(pg.post_id, 10) + '">';
			html += '<td><a href="' + esc( pg.url || '' ) + '" target="_blank" rel="noopener">' + esc( trimStr( pg.title, 60 ) ) + '</a>';
			if ( pg.protected ) {
				html += ' <span style="display:inline-block;margin-left:6px;padding:1px 6px;border-radius:3px;font-size:10px;font-weight:700;background:var(--hts-caution-bg);color:var(--hts-caution)">' + esc(L.protected) + '</span>';
			}
			html += '<button type="button" class="hts-cb-exclude" title="' + esc(L.excludeTip) + '" onclick="event.stopPropagation();htsCbExclude(' + parseInt(pg.post_id, 10) + ')">' + esc(L.exclude) + '</button>';
			html += '</td>';
			html += '<td class="num-cell"><span style="font-weight:700;color:' + scoreColor(ps) + '">' + ps + '</span></td>';
			html += '<td class="num-cell">' + fmtNum(pg.clicks) + '</td>';
			html += '<td class="num-cell">' + fmtNum(pg.impressions) + '</td>';
			html += '<td class="num-cell">' + ( pos > 0 ? pos : '—' ) + '</td>';
			html += '<td class="num-cell">' + ( pg.in_links || 0 ) + '</td>';
			html += '<td class="num-cell" style="font-size:10px">' + fmtDate(pg.date) + '</td>';
			html += '</tr>';
		}
		html += '</tbody></table>';

		/* Seule action de groupe restante : écarter la paire (curation, gratuit).
		   L'exécution (redirection en masse / canonicalisation) n'existe que
		   dans le payant : teaser = barre « Bulk actions » sous la liste. */
		if ( bestId && pages.length >= 2 ) {
			html += '<div class="hts-cb-actions">';
			for ( var q = 0; q < pages.length; q++ ) {
				var other = pages[q];
				if ( parseInt(other.post_id, 10) === parseInt(bestId, 10) ) { continue; }
				/* JAMAIS de valeur dynamique dans un attribut onclick : le navigateur
				   DÉCODE les entités d'une valeur d'attribut AVANT de compiler le
				   gestionnaire, donc le &#39; produit par esc() y redevient une apostrophe
				   et referme la chaîne JS (titre d'article = exécution de code dans
				   wp-admin). La clé passe par un data-*, le clic par délégation. */
				/* v1.1.18 : data-cb-page = la page a sortir du groupe. Un groupe est une CHAINE de
				   paires : (pilier, page) n'existe pas toujours, le serveur retrouve alors les
				   paires reelles qui relient cette page au groupe. */
				html += '<button type="button" class="hts-ds-btn hts-ds-btn--sm" data-cb-dismiss="' + esc( pairKey( bestId, other.post_id ) ) + '" data-cb-page="' + ( parseInt( other.post_id, 10 ) || 0 ) + '">'
					/* Pas de tiret cadratin dans une chaîne client (règle projet). */
					+ esc(L.ignore) + ': ' + esc( trimStr( other.title, 28 ) ) + '</button>';
			}
			html += '</div>';
		}

		html += '</div></div>';
		return html;
	}

	function loadGroups( append ) {
		var container = document.getElementById('hts-cb-groups');
		if ( ! container ) { return; }

		requestId++;
		var thisRequest = requestId;

		if ( ! append ) { currentOffset = 0; container.innerHTML = ''; }

		var loadingEl = document.getElementById('hts-cb-loading');
		if ( loadingEl ) { loadingEl.style.display = 'block'; }

		/* Anti-flash : pendant un (re)chargement plein, le teaser Pro est caché.
		   « Loading groups… » prime ; le teaser ne revient (plus bas) que si des
		   groupes sont réellement rendus. Sur un append (Load more), la liste
		   reste affichée : on ne fait pas clignoter la barre. */
		var proBar = document.getElementById('hts-cb-pro-actions');
		if ( proBar && ! append ) { proBar.style.display = 'none'; }

		htsPost('htsfree_cannibal_get_groups', { offset: currentOffset, limit: PER_PAGE, severity: currentSeverity })
			.then(function( res ){
				if ( thisRequest !== requestId ) { return; } /* réponse périmée */
				if ( ! res.success || ! res.data ) {
					/* réponse d'erreur applicative : ne pas laisser une zone muette */
					if ( loadingEl ) { loadingEl.textContent = L.loadErr; loadingEl.style.display = 'block'; }
					return;
				}
				if ( loadingEl ) { loadingEl.style.display = 'none'; }

				var groups = res.data.groups || [];
				var html = '';
				groups.forEach(function(g){ html += renderGroup(g); });

				if ( append ) { container.innerHTML += html; }
				else { container.innerHTML = html; }

				currentOffset += groups.length;
				var loadMore = document.getElementById('hts-cb-load-more');
				if ( loadMore ) { loadMore.style.display = res.data.has_more ? 'block' : 'none'; }

				/* Compteurs d'onglets : rendus une fois par le serveur, ils mentaient
				   dès qu'une curation dissolvait un groupe. Le moteur les renvoie. */
				updateTabCounts( res.data.counts );

				/* Zone vide = un message, jamais un blanc muet sous des onglets. */
				if ( loadingEl && ! container.children.length ) {
					loadingEl.textContent = ( currentSeverity === 'all' ) ? L.groupsNone : L.groupsFilter;
					loadingEl.style.display = 'block';
				}

				/* Le teaser Pro n'apparaît qu'adossé à du contenu réel : au moins
				   un groupe rendu. Liste vide (filtre sans résultat) = pas de
				   teaser qui dominerait un écran vide. */
				if ( proBar ) { proBar.style.display = container.children.length ? '' : 'none'; }
				syncPairsSection();
			})
			.catch(function(){
				if ( thisRequest !== requestId ) { return; }
				if ( loadingEl ) { loadingEl.textContent = L.loadErr; }
			});
	}

	function updateTabCounts( counts ) {
		if ( ! counts ) { return; }
		var map = {
			'hts-cb-tab-all':      sprintf1( L.tabAll, counts.all || 0 ),
			'hts-cb-tab-critical': sprintf1( L.tabCritical, counts.critical || 0 ),
			'hts-cb-tab-warning':  sprintf1( L.tabWarning, counts.warning || 0 )
		};
		for ( var id in map ) {
			var el = document.getElementById( id );
			if ( el ) { el.textContent = map[ id ]; }
		}
	}

	/* La section « paires » reste dans le DOM même vide (sinon plus rien à remplir après
	   une curation). On ne la masque que si elle n'a rien à dire ET qu'un groupe est bien
	   affiché au-dessus : jamais d'écran totalement blanc. */
	function syncPairsSection() {
		var section = document.getElementById('hts-cb-pairs-section');
		var pWrap   = document.getElementById('hts-cb-pairs');
		var gWrap   = document.getElementById('hts-cb-groups');
		if ( ! section || ! pWrap ) { return; }
		var hasPairs  = pWrap.children.length > 0;
		var hasGroups = !! ( gWrap && gWrap.children.length );
		section.style.display = ( hasPairs || ! hasGroups ) ? '' : 'none';
	}

	/* ── Paires détectées hors groupe ──
	   Le moteur renvoie la paire complète (les deux pages, le signal qui l'a fait sortir,
	   le score et l'action recommandée). `score` vaut null quand les scores stockés
	   viennent d'un barème précédent : on affiche alors le fait détecté, jamais un chiffre
	   qui ne veut plus rien dire. */
	function renderPair( p ) {
		var sev   = p.severity || 'ok';
		var score = ( p.score === null || typeof p.score === 'undefined' ) ? null : parseInt( p.score, 10 );
		var col   = ( sev === 'critical' ) ? 'var(--hts-danger)' : ( sev === 'warning' ? 'var(--hts-caution)' : 'var(--hts-text-3)' );

		var html = '<div class="hts-cb-pair ' + esc(sev) + '" data-pair-key="' + esc( p.pair_key || '' ) + '">';

		html += '<div class="hts-cb-pair-score">';
		if ( score === null ) {
			html += '<span style="font-size:15px;color:var(--hts-text-3)" title="' + esc(L.rescanHint) + '">—</span>'
				+ '<small>' + esc(L.notScored) + '</small>';
		} else {
			html += '<span style="color:' + col + '">' + score + '</span>'
				+ '<small>' + esc(L.riskLabel) + '</small>';
		}
		html += '</div>';

		html += '<div class="hts-cb-pair-main">';
		html += '<div class="hts-cb-pair-line"><a href="' + esc( p.url_a || '' ) + '" target="_blank" rel="noopener">' + esc( trimStr( p.title_a, 80 ) ) + '</a></div>';
		html += '<div class="hts-cb-pair-line"><a href="' + esc( p.url_b || '' ) + '" target="_blank" rel="noopener">' + esc( trimStr( p.title_b, 80 ) ) + '</a></div>';

		html += '<div class="hts-cb-pair-meta">';
		if ( p.keyword_match ) {
			html += '<span>' + esc( sprintf1( L.sigKeyword, trimStr( p.keyword_match, 40 ) ) ) + '</span>';
		}
		var sim = parseFloat( p.title_similarity ) || 0;
		if ( sim > 0 ) {
			html += '<span>' + esc( sprintf1( L.sigTitles, Math.round( sim * 100 ) + '%' ) ) + '</span>';
		}
		html += '</div></div>';

		html += '<div class="hts-cb-pair-side">';
		if ( p.action_label ) {
			html += '<div class="hts-cb-pair-action">' + esc( p.action_label ) + '</div>';
		}
		if ( p.reason ) {
			html += '<div class="hts-cb-pair-reason">' + esc( p.reason ) + '</div>';
		}
		/* data-* + délégation : voir le commentaire de renderGroup. Un attribut onclick
		   construit par concaténation est décodé avant compilation, donc échapper la valeur
		   n'y suffit pas. */
		html += '<button type="button" class="hts-cb-exclude" data-cb-dismiss="' + esc( p.pair_key || '' ) + '">' + esc(L.ignore) + '</button>';
		html += '</div>';

		html += '</div>';
		return html;
	}

	var pairsOffset = 0;
	var pairsReq    = 0;

	function loadPairs( append ) {
		var container = document.getElementById('hts-cb-pairs');
		if ( ! container ) { return; }
		var section = document.getElementById('hts-cb-pairs-section');

		pairsReq++;
		var thisRequest = pairsReq;

		if ( ! append ) { pairsOffset = 0; container.innerHTML = ''; }

		var loadingEl = document.getElementById('hts-cb-pairs-loading');
		if ( loadingEl ) { loadingEl.textContent = @@HTS54@@; loadingEl.style.display = 'block'; }

		htsPost('htsfree_cannibal_get_pairs', { offset: pairsOffset, limit: PER_PAGE })
			.then(function( res ){
				if ( thisRequest !== pairsReq ) { return; } /* réponse périmée */
				if ( ! res.success || ! res.data ) {
					if ( loadingEl ) { loadingEl.textContent = L.pairsErr; loadingEl.style.display = 'block'; }
					if ( section ) { section.style.display = ''; }
					return;
				}

				var pairs = res.data.pairs || [];
				var html  = '';
				pairs.forEach(function(p){ html += renderPair(p); });

				if ( append ) { container.innerHTML += html; }
				else { container.innerHTML = html; }

				pairsOffset += pairs.length;

				if ( loadingEl ) {
					if ( container.children.length ) { loadingEl.style.display = 'none'; }
					else { loadingEl.textContent = L.pairsNone; loadingEl.style.display = 'block'; }
				}

				var moreBtn = document.getElementById('hts-cb-pairs-more');
				if ( moreBtn ) { moreBtn.style.display = res.data.has_more ? 'block' : 'none'; }
				syncPairsSection();
			})
			.catch(function(){
				if ( thisRequest !== pairsReq ) { return; }
				/* Pas de syncPairsSection ici : le message d'erreur vit DANS la section,
				   la masquer effacerait la seule explication donnée au client. */
				if ( loadingEl ) { loadingEl.textContent = L.pairsErr; loadingEl.style.display = 'block'; }
				if ( section ) { section.style.display = ''; }
			});
	}

	/* Une curation (ignorer une paire, exclure une page) change les DEUX listes :
	   la paire peut être dans un groupe comme hors groupe. On recharge les deux. */
	function reloadLists() {
		loadGroups( false );
		loadPairs( false );
	}

	window.htsCbPairsMore = function(){ loadPairs( true ); };
	window.htsCbLoadMore = function(){ loadGroups( true ); };
	window.htsCbToggle   = function( el ){ el.classList.toggle('open'); };

	window.htsCbFilter = function( level, el ){
		document.querySelectorAll('#hts-cb-tabs .hts-ds-tabs__item').forEach(function(t){
			t.classList.remove('hts-ds-tabs__item--active');
		});
		el.classList.add('hts-ds-tabs__item--active');
		currentSeverity = level;
		loadGroups( false );
	};

	window.htsCbScan = function(){
		var progress = document.getElementById('hts-cb-scan-progress');
		var bar      = document.getElementById('hts-cb-scan-bar');
		var label    = document.getElementById('hts-cb-scan-label');
		var detail   = document.getElementById('hts-cb-scan-detail');
		var scanBtn  = document.getElementById('hts-cb-scan');

		if ( progress ) { progress.style.display = 'block'; }
		if ( scanBtn )  { scanBtn.disabled = true; }
		if ( bar )      { bar.style.width = '0%'; }

		var stepIdx = 0;
		var stepTimer = setInterval(function(){
			if ( stepIdx >= scanSteps.length ) { clearInterval(stepTimer); return; }
			var s = scanSteps[stepIdx];
			if ( bar )    { bar.style.width = s.pct + '%'; }
			if ( label )  { label.textContent = s.label; }
			if ( detail ) { detail.textContent = s.detail; }
			stepIdx++;
		}, 1500);

		htsPost('htsfree_cannibal_scan', {})
			.then(function( res ){
				clearInterval(stepTimer);
				if ( bar )     { bar.style.width = '100%'; }
				if ( scanBtn ) { scanBtn.disabled = false; }

				if ( res.success ) {
					if ( label )  { label.textContent = L.scanDone; }
					if ( detail ) {
						detail.textContent = sprintf2( L.scanResult, ( res.data && res.data.total ) || 0, ( res.data && res.data.critical ) || 0 );
					}
					/* Le scan change les groupes ET les compteurs du hero : on
					   recharge, sinon les chiffres du haut mentiraient. */
					setTimeout(function(){ location.reload(); }, 1200);
				} else {
					if ( label )  { label.textContent = L.scanFail; }
					if ( detail ) { detail.textContent = String( res.data || '' ); }
					if ( bar )    { bar.style.background = 'var(--hts-danger)'; }
				}
			})
			.catch(function(){
				clearInterval(stepTimer);
				if ( bar )     { bar.style.width = '100%'; bar.style.background = 'var(--hts-danger)'; }
				if ( label )   { label.textContent = L.netErr; }
				if ( scanBtn ) { scanBtn.disabled = false; }
			});
	};

	/* ── Modale ── */
	window.htsCbModalClose = function(){
		document.getElementById('hts-cb-modal').classList.remove('open');
	};
	function showModal( opts ) {
		document.getElementById('hts-cb-modal-title').textContent = opts.title || L.confirm;
		document.getElementById('hts-cb-modal-body').textContent  = opts.body || '';
		var confirmBtn = document.getElementById('hts-cb-modal-confirm');
		confirmBtn.textContent = opts.confirmText || L.confirm;
		confirmBtn.onclick = function(){
			htsCbModalClose();
			if ( opts.onConfirm ) { opts.onConfirm(); }
		};
		document.getElementById('hts-cb-modal').classList.add('open');
	}

	window.htsCbExclude = function( pid ){
		var row   = document.querySelector('tr[data-pid="' + pid + '"]');
		var link  = row ? row.querySelector('td a') : null;
		var title = link ? link.textContent : ( '#' + pid );
		showModal({
			title: L.excludeT,
			body: sprintf1( L.excludeB, title ),
			confirmText: L.exclude,
			onConfirm: function(){
				htsPost('htsfree_cannibal_exclude_page', { post_id: pid })
					.then(function( res ){
						if ( res && res.success ) { toast( L.excludeOk ); reloadLists(); }
						else { toast( L.errPrefix + ( ( res && res.data ) || '' ), true ); }
					})
					.catch(function(){ toast( L.netErr, true ); });
			}
		});
	};

	/* Délégation : le bouton « Ce n'est pas un doublon » porte data-cb-dismiss.
	   Aucune donnée d'article ne transite plus par un attribut d'événement, où le
	   navigateur décode les entités avant de compiler le code. */
	document.addEventListener('click', function( e ){
		var btn = e.target && e.target.closest ? e.target.closest('[data-cb-dismiss]') : null;
		if ( ! btn ) { return; }
		e.preventDefault();
		e.stopPropagation();
		window.htsCbDismiss( btn.getAttribute('data-cb-dismiss'), btn.getAttribute('data-cb-page') || 0 );
	});

	window.htsCbDismiss = function( key, page ){
		showModal({
			title: L.ignoreT,
			body: L.ignoreB,
			confirmText: L.ignore,
			onConfirm: function(){
				htsPost('htsfree_cannibal_dismiss', { pair_key: key, page_id: parseInt( page, 10 ) || 0 })
					.then(function( res ){
						if ( res && res.success ) { toast( L.ignoreOk ); reloadLists(); }
						else { toast( L.errPrefix + ( ( res && res.data ) || '' ), true ); }
					})
					.catch(function(){ toast( L.netErr, true ); });
			}
		});
	};

	document.addEventListener('DOMContentLoaded', function(){ reloadLists(); });
})();
HTSJS;

// Commentaires translators sur leur PROPRE ligne, et non en ligne dans
// l'appel : place sur la meme ligne que le __(), l'extracteur les reporte
// aussi sur la chaine SUIVANTE. « Risk », qui ne porte aucun placeholder,
// se retrouvait dans le catalogue avec le commentaire de « Similar titles ».
$hts_cb_js = strtr(
	$hts_cb_js,
	array(
		'@@HTS01@@' => wp_json_encode( $cb_ajax ),
		'@@HTS02@@' => wp_json_encode( $cb_nonce ),
		'@@HTS03@@' => (string) (int) HTSFree_Cannibalization::SCORE_CRITICAL,
		'@@HTS04@@' => (string) (int) HTSFree_Cannibalization::SCORE_WARNING,
		'@@HTS05@@' => wp_json_encode( /* translators: %s: number of competing pages in the group. */ __( '%s competing pages', 'hack-the-seo' ) ),
		'@@HTS06@@' => wp_json_encode( /* translators: %1$s: highest score in the group. %2$s: average score. */ __( 'Top score: %1$s · average: %2$s', 'hack-the-seo' ) ),
		'@@HTS07@@' => wp_json_encode( /* translators: %s: number of competing page pairs. */ __( '%s pair(s)', 'hack-the-seo' ) ),
		'@@HTS08@@' => wp_json_encode( __( 'Recommended pillar:', 'hack-the-seo' ) ),
		'@@HTS09@@' => wp_json_encode( __( 'Page', 'hack-the-seo' ) ),
		'@@HTS10@@' => wp_json_encode( __( 'Score', 'hack-the-seo' ) ),
		'@@HTS11@@' => wp_json_encode( __( 'Clicks 30 d', 'hack-the-seo' ) ),
		'@@HTS12@@' => wp_json_encode( __( 'Impressions', 'hack-the-seo' ) ),
		'@@HTS13@@' => wp_json_encode( __( 'Position', 'hack-the-seo' ) ),
		'@@HTS14@@' => wp_json_encode( __( 'Links', 'hack-the-seo' ) ),
		'@@HTS15@@' => wp_json_encode( __( 'Date', 'hack-the-seo' ) ),
		'@@HTS16@@' => wp_json_encode( __( 'Exclude', 'hack-the-seo' ) ),
		'@@HTS17@@' => wp_json_encode( __( 'Important page or landing page: never suggest it again.', 'hack-the-seo' ) ),
		'@@HTS18@@' => wp_json_encode( __( 'Exclude this page', 'hack-the-seo' ) ),
		'@@HTS19@@' => wp_json_encode( /* translators: %s: title of the page being excluded. */ __( '“%s” will never be suggested as competing again. Reversible at any time.', 'hack-the-seo' ) ),
		'@@HTS20@@' => wp_json_encode( __( 'This is not a duplicate', 'hack-the-seo' ) ),
		'@@HTS21@@' => wp_json_encode( __( 'Dismiss this pair', 'hack-the-seo' ) ),
		'@@HTS22@@' => wp_json_encode( __( 'This pair will be dismissed permanently: it will no longer be reported, even if the problem persists and even after a new scan.', 'hack-the-seo' ) ),
		'@@HTS23@@' => wp_json_encode( __( 'Pair dismissed', 'hack-the-seo' ) ),
		'@@HTS24@@' => wp_json_encode( __( 'Page excluded', 'hack-the-seo' ) ),
		'@@HTS25@@' => wp_json_encode( __( 'Important page', 'hack-the-seo' ) ),
		'@@HTS26@@' => wp_json_encode( __( 'Confirm', 'hack-the-seo' ) ),
		'@@HTS27@@' => wp_json_encode( __( 'Error: ', 'hack-the-seo' ) ),
		'@@HTS28@@' => wp_json_encode( __( 'Network error, try again.', 'hack-the-seo' ) ),
		'@@HTS29@@' => wp_json_encode( __( 'Could not load the groups.', 'hack-the-seo' ) ),
		'@@HTS30@@' => wp_json_encode( __( 'Analysis complete', 'hack-the-seo' ) ),
		'@@HTS31@@' => wp_json_encode( /* translators: %1$s: total number of detected pairs. %2$s: number of critical pairs. */ __( '%1$s pair(s) detected, including %2$s critical.', 'hack-the-seo' ) ),
		'@@HTS32@@' => wp_json_encode( __( 'The analysis failed.', 'hack-the-seo' ) ),
		'@@HTS33@@' => wp_json_encode( __( 'Could not load the pairs.', 'hack-the-seo' ) ),
		'@@HTS34@@' => wp_json_encode( __( 'No pair left to review.', 'hack-the-seo' ) ),
		/* translators: %s: the keyword both pages target. */
		'@@HTS35@@' => wp_json_encode( __( 'Same target keyword: %s', 'hack-the-seo' ) ),
		/* translators: %s: title similarity as a percentage, e.g. "85%". */
		'@@HTS36@@' => wp_json_encode( __( 'Similar titles (%s)', 'hack-the-seo' ) ),
		'@@HTS37@@' => wp_json_encode( __( 'Risk', 'hack-the-seo' ) ),
		'@@HTS38@@' => wp_json_encode( __( 'Not scored', 'hack-the-seo' ) ),
		'@@HTS39@@' => wp_json_encode( __( 'Run the analysis again to score this pair.', 'hack-the-seo' ) ),
		'@@HTS40@@' => wp_json_encode( __( 'No group of competing pages left.', 'hack-the-seo' ) ),
		'@@HTS41@@' => wp_json_encode( __( 'No group matches this filter.', 'hack-the-seo' ) ),
		'@@HTS42@@' => wp_json_encode( __( 'Run the analysis again to score this group.', 'hack-the-seo' ) ),
		/* translators: %s: total number of groups. */
		'@@HTS43@@' => wp_json_encode( __( 'All (%s)', 'hack-the-seo' ) ),
		/* translators: %s: number of critical groups. */
		'@@HTS44@@' => wp_json_encode( __( 'Critical (%s)', 'hack-the-seo' ) ),
		/* translators: %s: number of groups to watch. */
		'@@HTS45@@' => wp_json_encode( __( 'To watch (%s)', 'hack-the-seo' ) ),
		'@@HTS46@@' => wp_json_encode( __( 'Reading your pages', 'hack-the-seo' ) ),
		'@@HTS47@@' => wp_json_encode( __( 'Fetching all your published content…', 'hack-the-seo' ) ),
		'@@HTS48@@' => wp_json_encode( __( 'Comparing keywords', 'hack-the-seo' ) ),
		'@@HTS49@@' => wp_json_encode( __( 'Spotting pages that target the same keyword…', 'hack-the-seo' ) ),
		'@@HTS50@@' => wp_json_encode( __( 'Comparing titles', 'hack-the-seo' ) ),
		'@@HTS51@@' => wp_json_encode( __( 'Detecting titles that are too close to each other…', 'hack-the-seo' ) ),
		'@@HTS52@@' => wp_json_encode( __( 'Grouping', 'hack-the-seo' ) ),
		'@@HTS53@@' => wp_json_encode( __( 'Building the groups and picking the best page…', 'hack-the-seo' ) ),
		'@@HTS54@@' => wp_json_encode( __( 'Loading pairs…', 'hack-the-seo' ) ),
	)
);

htsfree_inline_js( $hts_cb_js );
?>

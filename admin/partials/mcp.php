<?php
defined( 'ABSPATH' ) || exit;
/**
 * Écran « Connexion IA » — page dédiée, trois onglets.
 *
 * Pourquoi une page et non une carte dans les Réglages : connecter un agent est
 * une TÂCHE, pas un réglage à cocher, et il y a trois choses à montrer — comment
 * se connecter, ce que l'agent sait faire, ce qu'il a fait. Le payant a la même
 * page ( « Connexion IA », onglets Desktop / Claude.ai / Avancé / Capacités /
 * Journal ) : on garde le même nom et le même découpage, en plus court.
 *
 * ⚠️ Aucun emoji : règle UI client.
 * ⚠️ HTSFree_DS::table() N'ÉCHAPPE PAS ses cellules : tout échapper ici.
 *
 * @since 1.1.0
 */

if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'You are not allowed to view this page.', 'hack-the-seo' ) );
}

$htsfree_mcp_etat = class_exists( 'HTSFree_MCP_Server' ) ? HTSFree_MCP_Server::status() : null;
$htsfree_mcp_api  = $htsfree_mcp_etat && ! empty( $htsfree_mcp_etat['abilities_api'] );
$htsfree_mcp_pret = $htsfree_mcp_etat && 'ok' === $htsfree_mcp_etat['adapter_state'];
$htsfree_mcp_ssl  = function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available();

// Les abilities réellement enregistrées, lues dans le registre du cœur : l'écran
// ne tient AUCUNE liste de son côté, il ne peut donc pas dériver du code.
$htsfree_mcp_abilities = array();
if ( function_exists( 'wp_get_abilities' ) && class_exists( 'HTSFree_Abilities' ) ) {
	$htsfree_mcp_exposees = HTSFree_Abilities::exposed_ability_ids();
	foreach ( wp_get_abilities() as $htsfree_mcp_a ) {
		$htsfree_mcp_n = is_object( $htsfree_mcp_a ) && method_exists( $htsfree_mcp_a, 'get_name' )
			? $htsfree_mcp_a->get_name() : (string) $htsfree_mcp_a;
		if ( in_array( $htsfree_mcp_n, $htsfree_mcp_exposees, true ) ) {
			$htsfree_mcp_abilities[ $htsfree_mcp_n ] = $htsfree_mcp_a;
		}
	}
}
$htsfree_mcp_outils  = count( $htsfree_mcp_abilities );
$htsfree_mcp_journal = class_exists( 'HTSFree_MCP_Server' ) ? HTSFree_MCP_Server::journal() : array();

$htsfree_mcp_onglets = array(
	'connexion'  => __( 'Connection', 'hack-the-seo' ),
	'capacites'  => __( 'What it can do', 'hack-the-seo' ),
	'journal'    => __( 'Activity', 'hack-the-seo' ),
);
$htsfree_mcp_tab = isset( $_GET['mtab'] ) ? sanitize_key( wp_unslash( $_GET['mtab'] ) ) : 'connexion'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( ! isset( $htsfree_mcp_onglets[ $htsfree_mcp_tab ] ) ) {
	$htsfree_mcp_tab = 'connexion';
}

HTSFree_DS::css();
HTSFree_DS::out( HTSFree_DS::page_open( true ) );
HTSFree_DS::out( HTSFree_DS::hero(
	__( 'AI connection', 'hack-the-seo' ),
	__( 'Let Claude read your SEO data straight from this site. Read-only: an agent can look, never change anything.', 'hack-the-seo' )
) );

// ── Bandeau d'état, visible sur tous les onglets ──
?>
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px">
	<?php
	HTSFree_DS::out( HTSFree_DS::connection_status(
		$htsfree_mcp_api ? __( 'WordPress ready', 'hack-the-seo' )
			/* translators: %s: required WordPress version. */
			: sprintf( __( 'Needs WordPress %s', 'hack-the-seo' ), '6.9' ),
		$htsfree_mcp_api
	) );
	HTSFree_DS::out( HTSFree_DS::connection_status(
		$htsfree_mcp_pret
			/* translators: %s: MCP adapter version. */
			? sprintf( __( 'MCP server %s', 'hack-the-seo' ), (string) $htsfree_mcp_etat['adapter_version'] )
			: __( 'MCP server off', 'hack-the-seo' ),
		$htsfree_mcp_pret
	) );
	HTSFree_DS::out( HTSFree_DS::connection_status(
		/* translators: %d: number of read-only tools. */
		sprintf( _n( '%d read-only tool', '%d read-only tools', (int) $htsfree_mcp_outils, 'hack-the-seo' ), (int) $htsfree_mcp_outils ),
		$htsfree_mcp_outils > 0
	) );
	HTSFree_DS::out( HTSFree_DS::connection_status(
		$htsfree_mcp_ssl ? __( 'HTTPS', 'hack-the-seo' ) : __( 'HTTPS required', 'hack-the-seo' ),
		$htsfree_mcp_ssl
	) );
	?>
</div>

<?php
/*
 * ── QUI EST CONNECTÉ ──
 *
 * MCP est sans état entre deux appels : il n'existe aucune « connexion
 * permanente » à interroger. On affiche donc ce qui est vrai — la dernière
 * session ouverte, par qui, et depuis quand — plutôt qu'un voyant « en ligne »
 * qui mentirait dès la minute suivante.
 */
$htsfree_mcp_client  = class_exists( 'HTSFree_MCP_Server' ) ? HTSFree_MCP_Server::client() : null;
$htsfree_mcp_dernier = ! empty( $htsfree_mcp_journal ) ? $htsfree_mcp_journal[0] : null;
if ( $htsfree_mcp_client ) :
	$htsfree_mcp_actif = ! empty( $htsfree_mcp_client['actif'] );
	$htsfree_mcp_nom   = '' !== $htsfree_mcp_client['name']
		? $htsfree_mcp_client['name']
		: __( 'An AI agent', 'hack-the-seo' );
	?>
	<div class="hts-ds-card" style="margin-bottom:16px;border-left:3px solid <?php echo $htsfree_mcp_actif ? 'var(--hts-success)' : 'var(--hts-border)'; ?>">
		<div class="hts-ds-card__body" style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
			<?php HTSFree_DS::out( HTSFree_DS::dot( $htsfree_mcp_actif ? 'ok' : 'warn', 10 ) ); ?>
			<div style="flex:1;min-width:240px">
				<div style="font-size:15px;font-weight:700;color:var(--hts-text)">
					<?php
					if ( $htsfree_mcp_actif ) {
						printf(
							/* translators: %s: name of the connected AI client, e.g. Claude Code. */
							esc_html__( '%s is connected', 'hack-the-seo' ),
							esc_html( $htsfree_mcp_nom )
						);
					} else {
						printf(
							/* translators: %s: name of the AI client that connected last. */
							esc_html__( 'Last connected: %s', 'hack-the-seo' ),
							esc_html( $htsfree_mcp_nom )
						);
					}
					if ( '' !== $htsfree_mcp_client['version'] ) {
						echo ' <span style="font-weight:400;color:var(--hts-text-3)">' . esc_html( $htsfree_mcp_client['version'] ) . '</span>';
					}
					?>
				</div>
				<div style="font-size:12px;color:var(--hts-text-3);margin-top:4px">
					<?php
					printf(
						/* translators: 1: WordPress account, 2: human time difference, e.g. "3 minutes". */
						esc_html__( 'Session opened with the account %1$s, %2$s ago.', 'hack-the-seo' ),
						esc_html( $htsfree_mcp_client['user'] ),
						esc_html( human_time_diff( (int) $htsfree_mcp_client['gmt'] ) )
					);
					if ( $htsfree_mcp_dernier ) {
						echo ' ';
						printf(
							/* translators: 1: tool name, 2: human time difference. */
							esc_html__( 'Last tool called: %1$s, %2$s ago.', 'hack-the-seo' ),
							esc_html( str_replace( 'hack-the-seo-', '', (string) $htsfree_mcp_dernier['tool'] ) ),
							esc_html( human_time_diff( (int) strtotime( get_gmt_from_date( (string) $htsfree_mcp_dernier['date'] ) . ' UTC' ) ) )
						);
					}
					?>
				</div>
			</div>
			<div style="flex-shrink:0">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-mcp&mtab=journal' ) ); ?>"
				   style="font-size:12px;color:var(--hts-accent);text-decoration:none">
					<?php esc_html_e( 'See the activity', 'hack-the-seo' ); ?>
				</a>
			</div>
		</div>
	</div>
	<?php
endif;

/*
 * ⚠️ tab_bar() construit ses liens avec sprintf( $base_url, $id ) : il faut lui
 * passer un gabarit contenant %s, PAS une url par onglet — une clé 'url' serait
 * ignorée et les onglets deviendraient des boutons JS sans destination.
 */
$htsfree_mcp_icones = array( 'connexion' => 'key', 'capacites' => 'bot', 'journal' => 'chart' );
$htsfree_mcp_tabs   = array();
foreach ( $htsfree_mcp_onglets as $htsfree_mcp_id => $htsfree_mcp_lab ) {
	$htsfree_mcp_tabs[] = array(
		'id'    => $htsfree_mcp_id,
		'label' => $htsfree_mcp_lab,
		'icon'  => isset( $htsfree_mcp_icones[ $htsfree_mcp_id ] ) ? $htsfree_mcp_icones[ $htsfree_mcp_id ] : '',
		'badge' => ( 'journal' === $htsfree_mcp_id ) ? count( $htsfree_mcp_journal ) : 0,
	);
}
HTSFree_DS::out( HTSFree_DS::tab_bar(
	$htsfree_mcp_tabs,
	$htsfree_mcp_tab,
	admin_url( 'admin.php?page=htsfree-mcp&mtab=%s' )
) );
echo '<div style="height:16px"></div>';

if ( ! $htsfree_mcp_api ) {
	HTSFree_DS::out( HTSFree_DS::alert(
		sprintf(
			/* translators: %s: current WordPress version. */
			esc_html__( 'This feature needs WordPress 6.9 or newer. This site runs %s. Everything else on the plugin keeps working exactly as before.', 'hack-the-seo' ),
			esc_html( get_bloginfo( 'version' ) )
		),
		'warning'
	) );
} elseif ( ! $htsfree_mcp_pret ) {
	HTSFree_DS::out( HTSFree_DS::alert( esc_html( $htsfree_mcp_etat['note'] ), 'warning' ) );
} else {

	/* ══════════════════ ONGLET 1 — CONNEXION ══════════════════ */
	if ( 'connexion' === $htsfree_mcp_tab ) :
		?>
		<div class="hts-ds-card" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Step 1 — Create your key', 'hack-the-seo' ),
					__( 'One click. The key is created by WordPress itself and stays in your own database: no account, no sign-up, nothing leaves this site.', 'hack-the-seo' )
				) );
				?>
				<?php if ( ! $htsfree_mcp_ssl ) : ?>
					<?php
					HTSFree_DS::out( HTSFree_DS::alert(
						esc_html__( 'WordPress only issues connection keys over HTTPS. Enable HTTPS on this site, then come back to this page.', 'hack-the-seo' ),
						'warning'
					) );
					?>
				<?php else : ?>
					<div style="margin-top:14px">
						<?php
						HTSFree_DS::out( HTSFree_DS::button(
							__( 'Create a connection key', 'hack-the-seo' ),
							'primary', 'md',
							array( 'type' => 'button', 'id' => 'hts-mcp-gen' )
						) );
						?>
						<span id="hts-mcp-msg" style="margin-left:10px;font-size:12px;color:var(--hts-text-3)"></span>
					</div>
				<?php endif; ?>
			</div>
		</div>

		<div class="hts-ds-card" id="hts-mcp-out" style="margin-bottom:16px;<?php echo $htsfree_mcp_ssl ? 'display:none' : ''; ?>">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Your connection line — paste it into your AI client', 'hack-the-seo' ),
					__( 'Pick the line matching the tool you use. Copy it now: for your security, WordPress shows the key only once.', 'hack-the-seo' )
				) );
				?>
				<div style="margin-top:16px">
					<div style="font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:var(--hts-text-3);margin-bottom:6px">
						<?php esc_html_e( 'Claude Code — paste in a terminal', 'hack-the-seo' ); ?>
					</div>
					<textarea id="hts-mcp-cli" readonly rows="3" class="hts-ds-input" style="width:100%;font-family:monospace;font-size:12px"></textarea>
				</div>
				<div style="margin-top:16px">
					<div style="font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:var(--hts-text-3);margin-bottom:6px">
						<?php esc_html_e( 'Claude Desktop — add to your configuration file', 'hack-the-seo' ); ?>
					</div>
					<textarea id="hts-mcp-desktop" readonly rows="10" class="hts-ds-input" style="width:100%;font-family:monospace;font-size:12px"></textarea>
					<div style="font-size:12px;color:var(--hts-text-3);margin-top:8px">
						<?php esc_html_e( 'In Claude Desktop the file is under Settings, Developer, Edit config. Restart the app after saving.', 'hack-the-seo' ); ?>
					</div>
				</div>
			</div>
		</div>

		<div class="hts-ds-card" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Step 2 — Check that it works', 'hack-the-seo' ),
					__( 'Ask your agent this question. If it answers with real figures, you are connected.', 'hack-the-seo' )
				) );
				?>
				<div style="margin-top:12px">
					<?php HTSFree_DS::out( HTSFree_DS::code( __( 'Which of my pages has no AI crawler ever visited?', 'hack-the-seo' ) ) ); ?>
				</div>
			</div>
		</div>

		<?php if ( ! empty( $htsfree_mcp_etat['endpoint'] ) ) : ?>
		<div style="font-size:11px;color:var(--hts-text-3)">
			<?php esc_html_e( 'Endpoint', 'hack-the-seo' ); ?>:
			<?php HTSFree_DS::out( HTSFree_DS::code( $htsfree_mcp_etat['endpoint'] ) ); ?>
			&nbsp;&middot;&nbsp;
			<?php
			printf(
				/* translators: 1: adapter version, 2: where the library comes from. */
				esc_html__( 'MCP adapter %1$s (%2$s)', 'hack-the-seo' ),
				esc_html( (string) $htsfree_mcp_etat['adapter_version'] ),
				esc_html( (string) $htsfree_mcp_etat['adapter_source'] )
			);
			?>
		</div>
		<?php endif; ?>
		<?php

	/* ══════════════════ ONGLET 2 — CAPACITÉS ══════════════════ */
	elseif ( 'capacites' === $htsfree_mcp_tab ) :
		$htsfree_mcp_lignes = array();
		foreach ( $htsfree_mcp_abilities as $htsfree_mcp_id => $htsfree_mcp_ab ) {
			$htsfree_mcp_cap = HTSFree_Abilities::capability_for( $htsfree_mcp_id );
			$htsfree_mcp_lignes[] = array(
				'<code class="hts-ds-code">' . esc_html( str_replace( 'hack-the-seo/', '', $htsfree_mcp_id ) ) . '</code>',
				'<span style="color:var(--hts-text-2)">' . esc_html(
					method_exists( $htsfree_mcp_ab, 'get_description' ) ? (string) $htsfree_mcp_ab->get_description() : ''
				) . '</span>',
				/*
				 * « Contributeur », pas « Editeur ». La capacite reelle est
				 * edit_posts, et le Contributeur la possede — comme l'Auteur et
				 * l'Editeur. Afficher « Editeur » annoncait une restriction plus
				 * forte que celle qui s'applique vraiment, sur l'ecran meme qui
				 * sert a dire qui peut lire les donnees du site. Le role affiche
				 * est le role MINIMUM qui detient la capacite.
				 */
				HTSFree_DS::badge(
					'manage_options' === $htsfree_mcp_cap
						? __( 'Administrator', 'hack-the-seo' )
						: __( 'Contributor', 'hack-the-seo' ),
					'default'
				),
				HTSFree_DS::badge( __( 'Read', 'hack-the-seo' ), 'success' ),
			);
		}
		HTSFree_DS::out( HTSFree_DS::card_section(
			/* translators: %d: number of tools. */
			sprintf( __( '%d tools, all read-only', 'hack-the-seo' ), (int) $htsfree_mcp_outils ),
			$htsfree_mcp_lignes
				? HTSFree_DS::table(
					array(
						__( 'Tool', 'hack-the-seo' ),
						__( 'What it returns', 'hack-the-seo' ),
						__( 'Minimum role', 'hack-the-seo' ),
						__( 'Access', 'hack-the-seo' ),
					),
					$htsfree_mcp_lignes,
					array( 'left', 'left', 'left', 'left' )
				)
				: HTSFree_DS::empty_state( __( 'No tool registered', 'hack-the-seo' ) ),
			__( 'An agent sees exactly what your own WordPress account is allowed to see, never more. No visitor data ever leaves this site.', 'hack-the-seo' )
		) );
		echo '<div style="height:16px"></div>';

		// ── Ce que le Pro ajoute ──
		?>
		<div class="hts-ds-card" style="margin-bottom:16px;border:1px solid var(--hts-accent,#2563eb)">
			<div class="hts-ds-card__body">
				<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap">
					<div style="flex:1;min-width:260px">
						<div style="font-size:16px;font-weight:700;color:var(--hts-text)">
							<?php esc_html_e( 'Let your agent act, not just look', 'hack-the-seo' ); ?>
							<?php HTSFree_DS::out( HTSFree_DS::pro_badge() ); ?>
						</div>
						<div style="font-size:13px;color:var(--hts-text-3);margin-top:6px">
							<?php esc_html_e( 'The free plugin lets an agent read. The Pro version lets it work: it applies the fix, and you can undo it.', 'hack-the-seo' ); ?>
						</div>
						<ul style="margin:14px 0 0;padding-left:18px;font-size:13px;color:var(--hts-text-2);line-height:1.9">
							<li><?php esc_html_e( 'Apply a correction and roll it back, with a full history of what changed', 'hack-the-seo' ); ?></li>
							<li><?php esc_html_e( 'Build content groups and internal links, then check the result', 'hack-the-seo' ); ?></li>
							<li><?php esc_html_e( 'Write and refresh content, generate images and alt text', 'hack-the-seo' ); ?></li>
							<li><?php esc_html_e( 'Connect from claude.ai in one click: paste a URL, approve, done. No key to copy.', 'hack-the-seo' ); ?></li>
						</ul>
					</div>
					<div style="flex-shrink:0;align-self:center">
						<?php
						/*
						 * Une ancre, PAS HTSFree_DS::button() : button() rend un
						 * <button>, et un href sur un <button> est inerte — le
						 * bouton ne naviguait nulle part. C'est l'idiome employe
						 * partout ailleurs dans le plugin (cannibalization.php:359,
						 * dashboard.php:1044, seo-settings.php:735).
						 */
						?>
						<a class="hts-ds-btn hts-ds-btn--primary" style="text-decoration:none"
							href="<?php echo esc_url( admin_url( 'admin.php?page=htsfree-upgrade' ) ); ?>"><?php esc_html_e( 'See the Pro version', 'hack-the-seo' ); ?></a>
					</div>
				</div>
			</div>
		</div>
		<?php

	/* ══════════════════ ONGLET 3 — JOURNAL ══════════════════ */
	else :
		$htsfree_mcp_corps = '';
		if ( $htsfree_mcp_journal ) {
			$htsfree_mcp_lignes = array();
			foreach ( array_slice( $htsfree_mcp_journal, 0, 25 ) as $htsfree_mcp_l ) {
				$htsfree_mcp_ok = ! empty( $htsfree_mcp_l['ok'] );
				$htsfree_mcp_lignes[] = array(
					'<span style="white-space:nowrap">' . esc_html(
						mysql2date( _x( 'M j, H:i', 'date format with time', 'hack-the-seo' ), (string) $htsfree_mcp_l['date'] )
					) . '</span>',
					esc_html( (string) $htsfree_mcp_l['user'] ),
					'<code class="hts-ds-code">' . esc_html( str_replace( 'hack-the-seo-', '', (string) $htsfree_mcp_l['tool'] ) ) . '</code>',
					HTSFree_DS::badge(
						$htsfree_mcp_ok ? __( 'OK', 'hack-the-seo' ) : ( (string) $htsfree_mcp_l['err'] ? (string) $htsfree_mcp_l['err'] : __( 'Error', 'hack-the-seo' ) ),
						$htsfree_mcp_ok ? 'success' : 'danger'
					),
					esc_html( (int) $htsfree_mcp_l['ms'] . ' ms' ),
				);
			}
			$htsfree_mcp_corps = HTSFree_DS::table(
				array(
					__( 'When', 'hack-the-seo' ),
					__( 'Account', 'hack-the-seo' ),
					__( 'Tool', 'hack-the-seo' ),
					__( 'Result', 'hack-the-seo' ),
					__( 'Time', 'hack-the-seo' ),
				),
				$htsfree_mcp_lignes,
				array( 'left', 'left', 'left', 'left', 'right' )
			);
		} else {
			$htsfree_mcp_corps = HTSFree_DS::empty_state(
				__( 'No agent has called yet', 'hack-the-seo' ),
				__( 'Once an agent is connected, every call it makes shows up here: when, which account, which tool, and how long it took.', 'hack-the-seo' )
			);
		}
		HTSFree_DS::out( HTSFree_DS::card_section(
			__( 'Agent activity', 'hack-the-seo' ),
			$htsfree_mcp_corps,
			sprintf(
				/* translators: %d: number of calls kept in the log. */
				__( 'The last %d calls made by an AI agent on this site. Kept locally, never sent anywhere.', 'hack-the-seo' ),
				(int) HTSFree_MCP_Server::LOG_MAX
			)
		) );
	endif;
}

HTSFree_DS::out( HTSFree_DS::page_close() );

/*
 * JS servi par le cœur. Jetons remplacés par strtr(). Aucun onclick en ligne :
 * il s'évaluerait en portée globale et ne verrait pas l'IIFE.
 */
if ( $htsfree_mcp_pret && $htsfree_mcp_ssl && 'connexion' === $htsfree_mcp_tab ) :
	$htsfree_mcp_js = <<<'HTSMCPJS'
(function(){
	var bouton = document.getElementById('hts-mcp-gen');
	if ( ! bouton ) { return; }
	var msg  = document.getElementById('hts-mcp-msg');
	var zone = document.getElementById('hts-mcp-out');
	var L = { creation: __T_CREATION__, pret: __T_PRET__, echec: __T_ECHEC__, reseau: __T_RESEAU__ };

	bouton.addEventListener('click', function(){
		bouton.disabled = true;
		msg.textContent = L.creation;
		var fd = new FormData();
		fd.append('action', 'htsfree_mcp_create_key');
		fd.append('nonce', __NONCE__);
		fetch(__AJAXURL__, { method: 'POST', body: fd })
			.then(function(r){ return r.json(); })
			.then(function(j){
				if ( ! j || ! j.success ) {
					msg.textContent = ( j && j.data && j.data.message ) ? j.data.message : L.echec;
					bouton.disabled = false;
					return;
				}
				document.getElementById('hts-mcp-cli').value     = j.data.cli;
				document.getElementById('hts-mcp-desktop').value = j.data.desktop;
				zone.style.display = '';
				msg.textContent = L.pret;
				zone.scrollIntoView({ behavior: 'smooth', block: 'start' });
			})
			.catch(function(){ msg.textContent = L.reseau; bouton.disabled = false; });
	});
})();
HTSMCPJS;
	htsfree_inline_js( strtr( $htsfree_mcp_js, array(
		'__NONCE__'      => wp_json_encode( wp_create_nonce( 'htsfree_admin_nonce' ) ),
		'__AJAXURL__'    => wp_json_encode( admin_url( 'admin-ajax.php' ) ),
		'__T_CREATION__' => wp_json_encode( __( 'Creating…', 'hack-the-seo' ) ),
		'__T_PRET__'     => wp_json_encode( __( 'Key created. Copy it now.', 'hack-the-seo' ) ),
		'__T_ECHEC__'    => wp_json_encode( __( 'The key could not be created.', 'hack-the-seo' ) ),
		'__T_RESEAU__'   => wp_json_encode( __( 'Network error.', 'hack-the-seo' ) ),
	) ) );
endif;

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
	foreach ( (array) htsfree_wp_recent( 'wp_get_abilities' ) as $htsfree_mcp_a ) {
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
	__( 'Let an AI assistant read your SEO data straight from this site. Read-only: an agent can look, never change anything.', 'hack-the-seo' )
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
		<?php
		/*
		 * POURQUOI CETTE CARTE EXISTE, ET POURQUOI ELLE EST COURTE.
		 *
		 * L'ecran ouvrait sur « Etape 1 — Creez votre cle » : un mode d'emploi pour
		 * un objet jamais nomme. Premiere version : trois paragraphes. Verdict
		 * d'Eric le 11/09 : « trop compliqué pas assez visuel ». Il avait raison,
		 * personne ne lit trois paragraphes avant de cliquer sur un bouton.
		 *
		 * Trois tuiles, une icone et UNE phrase chacune. La regle tenue ici : si
		 * une tuile demande deux phrases, c'est qu'elle en cache deux — on coupe.
		 * La troisieme (lecture seule) reste la derniere parce que c'est l'objection
		 * qui arrete la main, et elle doit etre lue juste avant le bouton.
		 */
		?>
		<div class="hts-ds-card" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'What this is for', 'hack-the-seo' ),
					__( 'Ask questions about your own site and get answers from your real data.', 'hack-the-seo' )
				) );

				$htsfree_mcp_tuiles = array(
					array( 'search', __( 'Ask, do not hunt', 'hack-the-seo' ),
						__( '"Which pages have no meta description?" It reads the answer here.', 'hack-the-seo' ) ),
					array( 'chart', __( 'Your figures', 'hack-the-seo' ),
						__( 'Your pages, your scores, your crawler visits. Not general advice.', 'hack-the-seo' ) ),
					array( 'shield', __( 'Read-only', 'hack-the-seo' ),
						__( 'It cannot publish, edit or delete. Revoke the key anytime.', 'hack-the-seo' ) ),
				);
				?>
				<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin-top:16px">
					<?php foreach ( $htsfree_mcp_tuiles as $htsfree_mcp_t ) : ?>
						<div style="background:var(--hts-geo-soft);border:1px solid var(--hts-geo-border);border-radius:10px;padding:14px">
							<div style="display:flex;align-items:center;gap:8px;margin-bottom:6px">
								<?php HTSFree_DS::out( HTSFree_DS::icon( $htsfree_mcp_t[0], 16, 'var(--hts-geo)' ) ); ?>
								<span style="font-weight:600;font-size:13px;color:var(--hts-geo-text)"><?php echo esc_html( $htsfree_mcp_t[1] ); ?></span>
							</div>
							<div style="font-size:12px;color:var(--hts-text-2);line-height:1.5"><?php echo esc_html( $htsfree_mcp_t[2] ); ?></div>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>

		<div class="hts-ds-card" style="margin-bottom:16px">
			<div class="hts-ds-card__body">
				<?php
				HTSFree_DS::out( HTSFree_DS::section_title(
					__( 'Step 1 — Create your key', 'hack-the-seo' ),
					__( 'One click. The key is created by WordPress itself and stays in your own database.', 'hack-the-seo' )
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
					__( 'Your connection line', 'hack-the-seo' ),
					__( 'Pick your tool. Copy it now: for your security, WordPress shows the key only once.', 'hack-the-seo' )
				) );

				/*
				 * UN SELECTEUR, PAS UNE PILE.
				 *
				 * Les trois blocs etaient empiles : chacun lisait les instructions
				 * des deux autres avant de trouver les siennes, et ChatGPT occupait
				 * une carte entiere pour dire « non ». Un onglet par outil : on ne
				 * voit que le sien.
				 *
				 * ChatGPT est DANS la liste, volontairement. L'en retirer ferait
				 * croire a un oubli et enverrait essayer quand meme ; l'y laisser
				 * avec sa reponse coute un clic et fait gagner une heure. Il porte
				 * sa pastille grise : on voit avant de cliquer que ce n'est pas pret.
				 *
				 * « cible » vaut soit l'id d'un <textarea> rempli par le JS de la
				 * page, soit une chaine vide pour un panneau purement textuel.
				 * ⚠️ A REVERIFIER a chaque publication : si ChatGPT accepte un jour
				 * un en-tete statique, sa pastille et son panneau doivent changer.
				 */
				/*
				 * LES CINQ PARCOURS, ET D'OU ILS VIENNENT.
				 *
				 * Chaque suite d'etapes a ete relevee dans la doc de l'EDITEUR puis
				 * soumise a un second passage charge de la REFUTER. Ce que ce second
				 * passage a corrige, et qu'il ne faut pas « simplifier » plus tard :
				 *
				 *  - Claude Code : l'installation prealable manquait. Sans elle,
				 *    l'etape suivante meurt sur « command not found » et le tuto est
				 *    indebuggable pour un non-developpeur. Et la commande doit partir
				 *    du terminal, PAS d'une session claude deja ouverte.
				 *  - ChatGPT : la premiere version disait « impossible ». C'est FAUX.
				 *    learn.chatgpt.com documente « http_headers : Map of header names
				 *    to static values » pour un serveur Streamable HTTP. Notre en-tete
				 *    passe — dans l'APPLICATION DE BUREAU seulement. Sur chatgpt.com,
				 *    non : OAuth, aucune authentification, ou un melange, rien d'autre.
				 *  - Windsurf s'appelle desormais Devin Desktop chez Cognition
				 *    (docs.windsurf.com repond 308 vers docs.devin.ai). Le fichier,
				 *    lui, n'a pas bouge : ~/.codeium/windsurf/mcp_config.json.
				 *
				 * ⚠️ RELEVE DU 11/09/2026. Ces interfaces bougent tous les mois. Une
				 * etape qu'on ne peut plus confirmer dans la doc de l'editeur doit etre
				 * RETIREE, pas devinee : un menu qui n'existe plus fait croire que le
				 * plugin est casse.
				 */
				/*
				 * L'APPLICATION CLAUDE PASSE PAR UNE EXTENSION (29/10/2026).
				 *
				 * L'ancien onglet « Claude Desktop » faisait coller un bloc url +
				 * headers dans claude_desktop_config.json. L'application l'IGNORE :
				 * son schema n'accepte qu'un serveur lance par « command » (verifie
				 * dans Claude Desktop 4.29.0, entree sautee avec « Some MCP servers
				 * couldn't be loaded »). Et les en-tetes fixes des connecteurs de
				 * claude.ai sont en beta reservee a certains comptes. Un compte Claude
				 * gratuit n'avait donc AUCUN chemin.
				 *
				 * L'extension Hack The SEO pour Claude (.mcpb, fabriquee par
				 * HTSFree_Claude_Extension avec l'adresse de ce site deja remplie)
				 * tourne avec le Node fourni par l'application : le client la
				 * telecharge, la glisse dans Claude (Parametres > Extensions), clique Installer et colle
				 * la cle. Le double-clic n'ouvre pas toujours Claude (installation du 04/11/2026 avec une
				 * cliente) : la consigne passe donc par la page Extensions, qui marche partout. Elle reste en
				 * premier : c'est le seul chemin sans abonnement payant ni terminal.
				 */
				$htsfree_mcp_clients = array(
					array(
						'id'     => 'claude-app',
						'nom'    => __( 'Claude app', 'hack-the-seo' ),
						'cible'  => '',
						'champs' => true,
						'pret'   => true,
						'etapes' => array(
							__( 'Download the extension with the button above. In the Claude app, open Settings (Cmd + comma on Mac, Ctrl + comma on Windows), then Extensions, under This computer.', 'hack-the-seo' ),
							__( 'Drag the downloaded file onto the Extensions page, then click Install.', 'hack-the-seo' ),
							__( 'Claude asks for the key: paste it. The connection address is already filled in.', 'hack-the-seo' ),
							__( 'Works in the Claude app for Mac and Windows, with your usual Claude account. Nothing else to install.', 'hack-the-seo' ),
						),
						'verif'  => __( 'In a new conversation, ask: "Which are my ten lowest-rated pages?"', 'hack-the-seo' ),
					),
					array(
						'id'     => 'cli',
						'nom'    => 'Claude Code',
						'cible'  => 'hts-mcp-cli',
						'pret'   => true,
						'etapes' => array(
							__( 'Install Claude Code and sign in. Without it, the command below does not exist yet.', 'hack-the-seo' ),
							__( 'Open Terminal (macOS) or PowerShell (Windows). In the terminal itself, not inside an open Claude conversation.', 'hack-the-seo' ),
							__( 'Paste the line above and press Enter. Any folder will do.', 'hack-the-seo' ),
						),
						'verif'  => __( 'Type claude mcp list. Your site should be listed as connected.', 'hack-the-seo' ),
					),
					array(
						'id'     => 'cursor',
						'nom'    => 'Cursor',
						'cible'  => 'hts-mcp-desktop-2',
						'pret'   => true,
						'etapes' => array(
							__( 'Open the file mcp.json in the .cursor folder of your home directory. Create it if it is not there.', 'hack-the-seo' ),
							__( 'Paste the block above into it.', 'hack-the-seo' ),
							__( 'Save, then restart Cursor.', 'hack-the-seo' ),
						),
						'verif'  => __( 'Cursor lists the server in its MCP settings once it has restarted.', 'hack-the-seo' ),
					),
					array(
						'id'     => 'windsurf',
						'nom'    => 'Windsurf',
						'cible'  => 'hts-mcp-desktop-3',
						'pret'   => true,
						'etapes' => array(
							__( 'Windsurf is now called Devin Desktop. The steps are the same.', 'hack-the-seo' ),
							__( 'Open the file mcp_config.json, in the .codeium/windsurf folder of your home directory.', 'hack-the-seo' ),
							__( 'Paste the block above, save, and reopen the app.', 'hack-the-seo' ),
						),
						'verif'  => __( 'The server shows up in the MCP list of the Cascade panel.', 'hack-the-seo' ),
					),
					array(
						'id'     => 'chatgpt',
						'nom'    => 'ChatGPT',
						'cible'  => 'hts-mcp-codex',
						'pret'   => true,
						'etapes' => array(
							__( 'The ChatGPT desktop app only. This does not work on chatgpt.com in a browser, which accepts no key of this kind.', 'hack-the-seo' ),
							__( 'Open the file config.toml, in the .codex folder of your home directory. Create it if it is not there.', 'hack-the-seo' ),
							__( 'Paste the block above, save, then quit and reopen the app.', 'hack-the-seo' ),
						),
						'verif'  => __( 'In a conversation, type /mcp. Your site should be listed as connected.', 'hack-the-seo' ),
					),
				);
				?>
				<div style="display:flex;flex-wrap:wrap;gap:6px;margin:16px 0 14px">
					<?php foreach ( $htsfree_mcp_clients as $htsfree_mcp_i => $htsfree_mcp_c ) : ?>
						<button type="button" class="hts-mcp-pill<?php echo 0 === $htsfree_mcp_i ? ' is-on' : ''; ?>"
							data-cible="<?php echo esc_attr( $htsfree_mcp_c['id'] ); ?>">
							<?php if ( ! $htsfree_mcp_c['pret'] ) : ?>
								<span style="width:6px;height:6px;border-radius:50%;background:var(--hts-text-3);display:inline-block"></span>
							<?php endif; ?>
							<?php echo esc_html( $htsfree_mcp_c['nom'] ); ?>
						</button>
					<?php endforeach; ?>
				</div>

				<?php foreach ( $htsfree_mcp_clients as $htsfree_mcp_i => $htsfree_mcp_c ) : ?>
					<div class="hts-mcp-panneau" data-panneau="<?php echo esc_attr( $htsfree_mcp_c['id'] ); ?>" <?php echo 0 === $htsfree_mcp_i ? '' : 'hidden'; ?>>
						<?php if ( ! empty( $htsfree_mcp_c['champs'] ) ) : ?>
							<?php
							/* Le bouton telecharge l'extension fabriquee pour ce site ; le guide montre l'installation en images. */
							$htsfree_mcp_guide = 0 === strpos( get_user_locale(), 'fr' )
								? 'https://hacktheseo.com/fr/tuto-extension-claude/'
								: 'https://hacktheseo.com/connect-claude-to-your-wordpress-site-free-plugin/';
							?>
							<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin-bottom:12px">
								<?php if ( class_exists( 'HTSFree_Claude_Extension' ) ) : ?>
								<a class="hts-ds-btn hts-ds-btn--primary" id="hts-mcp-app-telecharger" style="text-decoration:none"
									href="<?php echo esc_url( HTSFree_Claude_Extension::url() ); ?>"><?php esc_html_e( 'Download the extension for Claude', 'hack-the-seo' ); ?></a>
								<?php endif; ?>
								<a target="_blank" rel="noopener" href="<?php echo esc_url( $htsfree_mcp_guide ); ?>"><?php esc_html_e( 'Step-by-step guide, with pictures', 'hack-the-seo' ); ?></a>
							</div>
							<label for="hts-mcp-app-adresse" style="display:block;font-weight:600;font-size:12px;margin:0 0 4px"><?php esc_html_e( 'Connection address', 'hack-the-seo' ); ?></label>
							<?php /* 1.1.21 : un bouton Copier par champ. La cle est longue et ne s'affiche qu'une fois : la selectionner a la main en oubliait un bout. */ ?>
							<div style="display:flex;gap:8px;align-items:center;margin-bottom:10px">
								<input type="text" id="hts-mcp-app-adresse" readonly class="hts-ds-input" style="flex:1;min-width:0;font-family:monospace;font-size:12px">
								<button type="button" class="hts-ds-btn hts-ds-btn--sm" data-hts-copier="hts-mcp-app-adresse"><?php esc_html_e( 'Copy', 'hack-the-seo' ); ?></button>
							</div>
							<label for="hts-mcp-app-cle" style="display:block;font-weight:600;font-size:12px;margin:0 0 4px"><?php esc_html_e( 'Connection key', 'hack-the-seo' ); ?></label>
							<div style="display:flex;gap:8px;align-items:center">
								<input type="text" id="hts-mcp-app-cle" readonly class="hts-ds-input" style="flex:1;min-width:0;font-family:monospace;font-size:12px">
								<button type="button" class="hts-ds-btn hts-ds-btn--sm" data-hts-copier="hts-mcp-app-cle"><?php esc_html_e( 'Copy', 'hack-the-seo' ); ?></button>
							</div>
						<?php else : ?>
						<textarea id="<?php echo esc_attr( $htsfree_mcp_c['cible'] ); ?>" readonly
							rows="<?php echo 'hts-mcp-cli' === $htsfree_mcp_c['cible'] ? 3 : ( 'hts-mcp-codex' === $htsfree_mcp_c['cible'] ? 4 : 10 ); ?>"
							class="hts-ds-input" style="width:100%;font-family:monospace;font-size:12px"></textarea>
						<?php endif; ?>
						<ol class="hts-mcp-etapes">
							<?php foreach ( $htsfree_mcp_c['etapes'] as $htsfree_mcp_e ) : ?>
								<li><?php echo esc_html( $htsfree_mcp_e ); ?></li>
							<?php endforeach; ?>
						</ol>
						<div class="hts-mcp-verif">
							<?php HTSFree_DS::out( HTSFree_DS::icon( 'check', 14, 'var(--hts-ok, #16a34a)' ) ); ?>
							<span><?php echo esc_html( $htsfree_mcp_c['verif'] ); ?></span>
						</div>
					</div>
				<?php endforeach; ?>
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
/*
 * STYLE ET BASCULE DU SELECTEUR — HORS DE LA GARDE HTTPS, ET C'EST LE POINT.
 *
 * Ces deux blocs vivaient sous « $htsfree_mcp_ssl » avec le script qui fabrique
 * la cle. Or la carte du selecteur, elle, s'affiche MEME sans HTTPS. Resultat
 * mesure sur un site en clair : cinq pastilles sans style et sans clic, qui ont
 * l'air casse. Le script de creation de cle garde sa garde (sans HTTPS,
 * WordPress refuse d'emettre une cle) ; l'apparence et la bascule, non : elles
 * doivent suivre ce qui est REELLEMENT rendu.
 */
if ( $htsfree_mcp_pret && 'connexion' === $htsfree_mcp_tab ) :
	/*
	 * STYLE DES PASTILLES.
	 *
	 * ⚠️ LA REGLE [hidden] EST OBLIGATOIRE, PAS DECORATIVE. Toute declaration
	 * « display » d'auteur bat le [hidden]{display:none} du navigateur, quelle
	 * que soit la specificite. Le jour ou quelqu'un donnera un display a
	 * .hts-mcp-panneau, les cinq panneaux s'afficheront d'un coup et le
	 * selecteur n'aura plus l'air de rien faire. Cette ligne l'empeche.
	 */
	htsfree_inline_css(
		'.hts-mcp-panneau[hidden]{display:none}'
		. '.hts-mcp-pill{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:999px;'
		. 'border:1px solid var(--hts-border-sub);background:var(--hts-surface);color:var(--hts-text-2);'
		. 'font-size:12px;font-weight:600;cursor:pointer;line-height:1.4}'
		. '.hts-mcp-pill:hover{border-color:var(--hts-geo-border);color:var(--hts-geo-text)}'
		. '.hts-mcp-pill.is-on{background:var(--hts-geo-soft);border-color:var(--hts-geo-border);color:var(--hts-geo-text)}'
		// Compteur maison : les puces natives d'un <ol> heritent du reset de wp-admin
		// et disparaissent une fois sur deux selon le theme d'administration.
		. '.hts-mcp-etapes{counter-reset:hts-e;list-style:none;margin:14px 0 0;padding:0}'
		. '.hts-mcp-etapes li{counter-increment:hts-e;position:relative;padding:0 0 0 28px;margin-bottom:9px;'
		. 'font-size:12.5px;line-height:1.55;color:var(--hts-text-2)}'
		. '.hts-mcp-etapes li:last-child{margin-bottom:0}'
		. '.hts-mcp-etapes li::before{content:counter(hts-e);position:absolute;left:0;top:0;width:19px;height:19px;'
		. 'border-radius:50%;background:var(--hts-geo-soft);color:var(--hts-geo-text);font-size:11px;font-weight:700;'
		. 'display:flex;align-items:center;justify-content:center;line-height:1}'
		. '.hts-mcp-verif{display:flex;align-items:flex-start;gap:7px;margin-top:14px;padding-top:12px;'
		. 'border-top:1px solid var(--hts-border-sub);font-size:12px;color:var(--hts-text-3);line-height:1.5}'
	);


	$htsfree_mcp_selecteur_js = <<<'HTSPILLJS'
/* Selecteur d'outil. Delegation sur le document : les pastilles vivent dans une
   carte masquee jusqu'a la creation de la cle, donc elles peuvent ne pas exister
   au moment ou ce script tourne. */
(function(){
	document.addEventListener('click', function(e){
		var pill = e.target.closest ? e.target.closest('.hts-mcp-pill') : null;
		if (!pill) { return; }
		var cible = pill.getAttribute('data-cible');
		document.querySelectorAll('.hts-mcp-pill').forEach(function(p){
			p.classList.toggle('is-on', p === pill);
		});
		document.querySelectorAll('.hts-mcp-panneau').forEach(function(panneau){
			/* .hidden et non style.display : le panneau retrouve l'affichage que
			   sa feuille lui donne, au lieu d'un « block » impose en dur. */
			panneau.hidden = ( panneau.getAttribute('data-panneau') !== cible );
		});
	});
})();
HTSPILLJS;
	htsfree_inline_js( $htsfree_mcp_selecteur_js );
endif;

if ( $htsfree_mcp_pret && $htsfree_mcp_ssl && 'connexion' === $htsfree_mcp_tab ) :
	$htsfree_mcp_js = <<<'HTSMCPJS'
(function(){
	var bouton = document.getElementById('hts-mcp-gen');
	if ( ! bouton ) { return; }
	var msg  = document.getElementById('hts-mcp-msg');
	var zone = document.getElementById('hts-mcp-out');
	var L = { creation: __T_CREATION__, pret: __T_PRET__, echec: __T_ECHEC__, reseau: __T_RESEAU__, copie: __T_COPIE__, copieEchec: __T_COPIE_ECHEC__ };
	/* Boutons Copier de l'onglet Claude (application). Le presse-papiers moderne exige
	   HTTPS ; sans lui (ou s'il refuse), on retombe sur la selection + execCommand. */
	Array.prototype.forEach.call(document.querySelectorAll('[data-hts-copier]'), function(b){
		var libelle = b.textContent;
		b.addEventListener('click', function(){
			var champ = document.getElementById(b.getAttribute('data-hts-copier'));
			if ( ! champ || ! champ.value ) { return; }
			var fini = function(ok){
				if ( ok ) {
					b.textContent = L.copie;
					setTimeout(function(){ b.textContent = libelle; }, 2000);
				} else {
					msg.textContent = L.copieEchec;
				}
			};
			var main = function(){
				champ.focus(); champ.select();
				var ok = false;
				try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
				fini(ok);
			};
			if ( navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext ) {
				navigator.clipboard.writeText(champ.value).then(function(){ fini(true); }, main);
				return;
			}
			main();
		});
	});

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
				/* Onglet « Claude (application) » : l'extension demande l'adresse et la
				   clé séparément, on les rend chacune dans son champ. */
				var adresse = document.getElementById('hts-mcp-app-adresse');
				var cle     = document.getElementById('hts-mcp-app-cle');
				if (adresse && j.data.endpoint) { adresse.value = j.data.endpoint; }
				if (cle && j.data.basic_header) { cle.value = j.data.basic_header; }
				/* Cursor et Windsurf prennent le bloc de Claude Desktop mot pour mot.
				   On recopie la MEME valeur plutot que d'en fabriquer d'autres cote
				   serveur : trois sources pour une seule cle, c'est trois endroits
				   ou elle peut diverger. */
				['hts-mcp-desktop','hts-mcp-desktop-2','hts-mcp-desktop-3'].forEach(function(id){
					var el = document.getElementById(id);
					if (el) { el.value = j.data.desktop; }
				});
				/* ChatGPT partage sa configuration avec Codex, qui lit du TOML :
				   son bloc n'a donc rien a voir avec le JSON des autres. */
				var codex = document.getElementById('hts-mcp-codex');
				if (codex && j.data.codex) { codex.value = j.data.codex; }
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
		'__T_COPIE__'    => wp_json_encode( __( 'Copied', 'hack-the-seo' ) ),
		'__T_COPIE_ECHEC__' => wp_json_encode( __( 'Copy failed. Select the text and copy it by hand.', 'hack-the-seo' ) ),
	) ) );
endif;

<?php
/**
 * Hack The SEO — Onboarding (premier lancement).
 *
 * Partial de RENDU SEUL, atteint par redirection au premier lancement.
 * Pas d'entrée de menu (CDC v2.1, FR-1bis). Aucun add_menu_page ici.
 *
 * ⚠️ AUCUNE ÉCRITURE DE FORMULAIRE ICI. Ce fichier est le callback de
 * add_submenu_page : il tourne dans do_action( $page_hook ), donc APRÈS le
 * require de wp-admin/admin-header.php. Les en-têtes sont déjà partis
 * (mesuré : </head> à l'octet 52 852 avant le premier octet du callback), un
 * wp_safe_redirect() y est ignoré et le exit() tronque la page : écran blanc,
 * et un F5 rejoue le POST. Le traitement vit donc sur admin_init, dans
 * hts_free_onboarding_handle() (hack-the-seo.php), exactement comme
 * HTS_Setup_Checklist::maybe_handle_action().
 *
 * ── UNE SEULE PAGE, AUCUNE ÉTAPE ──────────────────────────────────────────
 * Le parcours réel enchaînait TROIS numérotations : « étape 1 sur 3 » ici, un
 * wizard d'import « 1 sur 5 », puis un retour sur « étape 1 sur 2 ». Deux
 * assistants imbriqués, chacun avec son fil : plus personne ne savait où il en
 * était. Le fil, le compteur et la notion même d'étape ont donc disparu de cet
 * écran. Il ne reste qu'une page qui défile :
 *
 *   1. l'import, UNIQUEMENT si un plugin SEO concurrent est détecté et que le
 *      wizard est livré ;
 *   2. « Votre site », le formulaire qui écrit réellement ;
 *   3. après enregistrement : le récapitulatif de ce qui a été appliqué, puis
 *      le bloc d'analyse ;
 *   4. l'encart d'inscription au guide, rendu par HTSFree_Optin, SANS
 *      condition d'enregistrement : il fait partie de la page dès l'arrivée
 *      au lieu de surgir après un clic sur « Save » ;
 *   5. la sortie, « Go to the dashboard », toujours le dernier élément.
 *
 * Les quatre premiers sont des blocs de contenu et portent le même rythme
 * vertical (feuille en haut de fichier). Aucun n'en portait avant : ils se
 * touchaient tous, y compris l'encart d'inscription qui, en plus, était 340px
 * plus court que ses voisines.
 *
 * Le seul fil d'étapes restant dans le produit est celui du wizard d'import,
 * qui est un vrai processus en plusieurs passes.
 *
 * Ce que le formulaire écrit :
 *   - hts_home_title / hts_home_description (bloc rendu tant que le titre
 *     d'accueil est vide : sur un WordPress neuf il l'est, donc l'assistant
 *     écrit ; après un import il ne l'est plus, et on ne demande pas à un
 *     non-technicien de valider un gabarit « %%sitename%% %%sep%% … » qu'il
 *     n'a pas écrit et que le plugin sait déjà résoudre) ;
 *   - blog_public          (bloc conditionnel, site masqué uniquement, et
 *                           STRICTEMENT dans le sens masqué -> visible) ;
 *   - permalink_structure  (bloc conditionnel, permaliens bruts uniquement) ;
 *   - hts_social_profiles  (fusion : un champ vide n'écrase jamais rien).
 *
 * ⚠️ Aucun paramètre d'aiguillage n'est plus lu : un hts_step ou un hts_key
 * hérité d'un ancien lien est simplement ignoré, la page se rend entière.
 *
 * ⚠️ LES APPELS SORTANTS DE CET ÉCRAN. Le rendu n'en fait AUCUN, et
 * l'analyse non plus : elle passe par un admin-ajax vers ce même site (action
 * htsfree_global_score_bulk), ce qui n'est pas un appel sortant.
 *
 * En revanche, depuis que le bas de page porte HTSFree_Optin::etape_wizard()
 * (voir le bloc en bas de fichier), cette page peut déclencher UN appel sortant :
 * un clic volontaire sur le bouton de l'encart poste en admin-ajax vers
 * htsfree_optin_submit, qui fait un wp_remote_post() vers hacktheseo.com. Rien ne
 * part sans ce clic, et rien ne part si le module n'est pas livré.
 * Ne plus écrire ici que cet écran ne peut pas appeler l'extérieur : c'était vrai,
 * ça ne l'est plus, et readme.txt compte désormais NEUF sites d'appel wp_remote_,
 * dont celui-là.
 *
 * ⚠️ Le bloc d'analyse RÉUTILISE les identifiants figés du tableau de bord
 * (hts-scan-btn, hts-scan-progress, hts-scan-bar, hts-scan-counter,
 * hts-scan-title) : la fonction de pilotage est portée ici telle quelle et ne
 * se câble que sur ces identifiants.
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

// Garde explicite : cet écran écrit des réglages.
if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hack-the-seo' ) );
}

if ( ! class_exists( 'HTSFree_DS' ) && defined( 'HTSFREE_PATH' ) && file_exists( HTSFREE_PATH . 'modules/class-hts-design-system.php' ) ) {
	require_once HTSFREE_PATH . 'modules/class-hts-design-system.php';
}
if ( ! class_exists( 'HTSFree_DS' ) ) {
	echo '<div class="wrap"><p>' . esc_html__( 'The design system is missing, so this screen cannot be displayed.', 'hack-the-seo' ) . '</p></div>';
	return;
}
if ( ! wp_style_is( 'htsfree-ds-tokens', 'enqueued' ) ) {
	HTSFree_DS::css();
}

// Le slug est lu dans la requête plutôt que codé en dur : le loader reste
// libre de le nommer, sans qu'un slug figé ici ne casse les liens.
$onb_slug = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'htsfree-onboarding'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture d'aiguillage d'affichage.

// URL canonique de CET écran. Le formulaire y poste, et le traitement y
// revient : aucun paramètre d'étape n'est transporté.
$onb_self_url = add_query_arg( array( 'page' => $onb_slug ), admin_url( 'admin.php' ) );

/* -------------------------------------------------------------------------
 * La carte d'import n'existe que s'il y a quelque chose à importer ET un
 * wizard livré : jamais de « rien à faire ici ».
 * ---------------------------------------------------------------------- */
$onb_has_import = (
	class_exists( 'HTSFree_Compat' )
	&& method_exists( 'HTSFree_Compat', 'has_competing_plugin' )
	&& HTSFree_Compat::has_competing_plugin()
	&& function_exists( 'htsfree_partial_exists' )
	&& htsfree_partial_exists( 'htsfree-migration-wizard' )
	// ⚠️ Et la migration ne doit pas être DÉJÀ faite. Désactiver l'ancien
	// plugin est une étape facultative du wizard : sans ce garde, quelqu'un
	// qui vient d'importer et n'a pas désactivé Yoast revient sur cette page
	// et la première carte lui propose l'import qu'il vient de terminer.
	&& 'completed' !== (string) get_option( 'htsfree_migration_state', '' )
);

/* -------------------------------------------------------------------------
 * SORTIE. UNE seule, en bas de page, après le contenu. Elle était en haut à
 * droite du bandeau, libellée « J'ai terminé » : posée là, avant d'avoir rien
 * fait, elle se lisait comme une action à accomplir. Le lien est TRAITÉ sur
 * admin_init, par hts_free_onboarding_handle() : ici on ne fabrique que l'URL.
 * ---------------------------------------------------------------------- */
$onb_done_url = wp_nonce_url(
	add_query_arg(
		array(
			'page'         => $onb_slug,
			'hts_onb_done' => '1',
		),
		admin_url( 'admin.php' )
	),
	'htsfree_onboarding_done'
);

/* -------------------------------------------------------------------------
 * Profils sociaux. Mêmes clés que seo-settings.php ($ss_social_keys) : les
 * libellés sont des noms de marque, donc NON traduisibles.
 * ---------------------------------------------------------------------- */
$onb_social_keys = array(
	'facebook'  => 'Facebook',
	'twitter'   => 'X (Twitter)',
	'linkedin'  => 'LinkedIn',
	'youtube'   => 'YouTube',
	'instagram' => 'Instagram',
	'tiktok'    => 'TikTok',
	'pinterest' => 'Pinterest',
	'github'    => 'GitHub',
);

/* -------------------------------------------------------------------------
 * Ce qui a RÉELLEMENT été écrit, posé par hts_free_onboarding_handle(). Stocké
 * hors URL pour qu'un récapitulatif ne puisse pas être forgé à la main : un
 * récap qui ment est pire qu'un récap absent. Sa PRÉSENCE est aussi le seul
 * signal « l'enregistrement a eu lieu » : plus aucun numéro d'étape ne le dit.
 *
 * ⚠️ Surtout pas (array) get_transient() : en PHP, (array) false vaut
 * array( 0 => false ), donc un tableau NON VIDE.
 * ---------------------------------------------------------------------- */
$onb_applied_key = 'htsfree_onb_applied_' . get_current_user_id();
$onb_applied_tr  = get_transient( $onb_applied_key );
$onb_saved       = is_array( $onb_applied_tr );
$onb_applied_now = $onb_saved ? $onb_applied_tr : array();

/* -------------------------------------------------------------------------
 * État réel du site, lu au moment du rendu.
 * ---------------------------------------------------------------------- */
$onb_site_name  = get_bloginfo( 'name' );
$onb_competitor = ( class_exists( 'HTSFree_Compat' ) && method_exists( 'HTSFree_Compat', 'get_competing_name' ) ) ? (string) HTSFree_Compat::get_competing_name() : '';
$onb_wizard_url = add_query_arg(
	array(
		'page' => 'htsfree-migration-wizard',
		'from' => 'onboarding',
	),
	admin_url( 'admin.php' )
);

$onb_blocked  = ( '0' === (string) get_option( 'blog_public', '1' ) );
$onb_no_perma = ( '' === (string) get_option( 'permalink_structure', '' ) );
$onb_social   = (array) get_option( 'htsfree_social_profiles', array() );

// Page d'accueil. Mêmes options que admin/partials/seo-settings.php (242-243
// à l'écriture, 433-434 à la lecture) : aucune option nouvelle.
//
// ⚠️ Le bloc n'est rendu QUE si hts_home_title est encore vide. Après un import
// Yoast, l'option contient un gabarit du type « %%sitename%% %%page%%
// %%sep%% %%sitedesc%% » : HTS sait le résoudre (class-hts-meta-tags.php:761),
// mais le montrer revient à demander à un non-technicien de valider un code
// qu'il n'a pas écrit. On ne pose jamais une question dont on connaît déjà la
// réponse. Sur un site neuf l'option est vide : le bloc s'affiche, et
// l'assistant écrit bien quelque chose.
//
// ⚠️ L'identité du site sert de PLACEHOLDER, jamais de valeur pré-saisie.
// Écrire le nom du site dans hts_home_title parce que l'utilisateur a cliqué
// « Enregistrer » sans rien taper empoisonnerait l'import : le wizard ne
// reprend le titre d'accueil du concurrent que si l'option est encore VIDE
// (class-hts-migration-wizard.php:1322, 1326, 1376, 1380, 1428, 1450). Le
// titre importé serait perdu, sans le moindre message.
$onb_home_title    = (string) get_option( 'htsfree_home_title', '' );
$onb_home_desc     = (string) get_option( 'htsfree_home_description', '' );
$onb_home_title_ph = (string) get_bloginfo( 'name' );
$onb_home_desc_ph  = (string) get_bloginfo( 'description' );
$onb_show_home     = ( '' === $onb_home_title );

/* -------------------------------------------------------------------------
 * Permaliens : la case n'est proposée que si le flush DUR pourra réellement
 * aboutir. flush_rules( true ) réécrit le bloc « # BEGIN WordPress » du
 * .htaccess ; sous Apache, avec un .htaccess non inscriptible, il échoue EN
 * SILENCE et tout le site part en 404. Sur nginx/IIS, got_mod_rewrite() est
 * faux et il n'y a pas de .htaccess à écrire : rien à vérifier.
 *
 * La MÊME fonction arbitre l'affichage et l'écriture : le formulaire ne peut
 * pas proposer ce que le traitement refusera.
 * ---------------------------------------------------------------------- */
$onb_can_flush = ( ! $onb_no_perma || ! function_exists( 'htsfree_can_write_htaccess' ) || htsfree_can_write_htaccess() );

/* -------------------------------------------------------------------------
 * Modules réellement chargés. Le mur de 12 étiquettes pesait à lui seul 31
 * mots en français : on n'en montre plus que CINQ — celles dont la sortie est
 * visible sur le site — et le reste tient dans un compteur. Les étiquettes et
 * « (+%d more) » sont déjà traduites dans les 5 langues.
 * ---------------------------------------------------------------------- */
$onb_modules      = array();
$onb_modules_more = 0;
if ( $onb_saved ) {
	// Les cinq premières produisent une sortie visible sur le site public :
	// ce sont elles qu'on montre. Les suivantes ne sont que comptées.
	foreach ( array(
		'HTSFree_Meta_Tags'       => __( 'Titles and descriptions', 'hack-the-seo' ),
		'HTSFree_Schema_Markup'   => __( 'Structured data', 'hack-the-seo' ),
		'HTSFree_Sitemap'         => __( 'XML sitemap', 'hack-the-seo' ),
		'HTSFree_Canonical'       => __( 'Canonical URLs', 'hack-the-seo' ),
		'HTSFree_Breadcrumbs'     => __( 'Breadcrumbs', 'hack-the-seo' ),
		'HTSFree_LLMs_Txt'        => __( 'llms.txt file', 'hack-the-seo' ),
		'HTSFree_Redirects'       => __( 'Redirects and 404s', 'hack-the-seo' ),
		'HTSFree_Robots'          => __( 'Robots and indexing', 'hack-the-seo' ),
		'HTSFree_IndexNow'        => __( 'IndexNow', 'hack-the-seo' ),
		'HTSFree_Cannibalization' => __( 'Competing pages', 'hack-the-seo' ),
		'HTSFree_Global_Score'    => __( 'Visibility score', 'hack-the-seo' ),
		'HTSFree_Health_Check'    => __( 'Site health check', 'hack-the-seo' ),
	) as $onb_class => $onb_label ) {
		if ( ! class_exists( $onb_class ) ) {
			continue;
		}
		if ( count( $onb_modules ) < 5 ) {
			$onb_modules[] = $onb_label;
		} else {
			++$onb_modules_more;
		}
	}
}

// Analyse : moteur présent, contenu publié, pages sans score.
$onb_has_score = class_exists( 'HTSFree_Global_Score' );
$onb_total     = 0;
$onb_unscored  = 0;
if ( $onb_saved && $onb_has_score ) {
	$onb_gs   = new HTSFree_Global_Score();
	$onb_dist = wp_parse_args(
		$onb_gs->get_distribution(),
		array(
			'total'    => 0,
			'unscored' => 0,
		)
	);
	$onb_total    = (int) $onb_dist['total'];
	$onb_unscored = (int) $onb_dist['unscored'];
}
$onb_show_scan   = ( $onb_saved && $onb_has_score && $onb_total > 0 && $onb_unscored > 0 );
$onb_score_nonce = wp_create_nonce( 'htsfree_nonce' );
$onb_ajax_url    = admin_url( 'admin-ajax.php' );
?>

<?php HTSFree_DS::out( HTSFree_DS::page_open( true ) ); ?>

<?php
/*
 * CSS servi par le coeur (wp_add_inline_style) plutot qu'ecrit en balise :
 * exigence de l'annuaire wordpress.org.
 *
 * ⚠️ LE POURQUOI VIT ICI, PAS DANS LA FEUILLE. Un commentaire ecrit dans le
 * nowdoc ci-dessous part sur le reseau a chaque chargement de l'ecran ; ecrit
 * ici, il est lu par PHP et ne quitte jamais le serveur. Les regles gardent
 * donc un repere court, et l'explication est ci-dessous.
 *
 * ── LE RYTHME VERTICAL DE LA PAGE ─────────────────────────────────────────
 * Aucune carte du design system ne porte de marge : sur les autres ecrans,
 * c'est l'appelant qui la pose (tableau de bord : margin-bottom 20px sur
 * chaque carte, admin/partials/dashboard.php:1036, 1059, 1101). Cet ecran ne
 * la posait NULLE PART. Mesure sur le rendu reel : ZERO pixel entre la carte
 * du formulaire et « Your site is set up ». C'est le « tout est colle » vu par
 * Eric, et ce n'etait pas une impression.
 * La valeur est REPRISE du tableau de bord (--hts-sp-5 = 20px), elle n'est pas
 * inventee ici : deux ecrans du meme produit ne doivent pas respirer
 * differemment.
 * Le selecteur d'enfant direct ne vise que les blocs de PREMIER niveau, donc
 * jamais une carte imbriquee. Et cette feuille ne part que sur cet ecran :
 * htsfree_inline_css() greffe le CSS sur la requete en cours, pas sur une
 * feuille de fichier partagee par les onze ecrans.
 *
 * ── LA LARGEUR DE L'ENCART D'INSCRIPTION ──────────────────────────────────
 * C'est une piece a part, avec sa propre feuille : il se donne 760px et ses
 * propres marges (class-hts-optin.php:566). Sur cette page large (1100px
 * mesures) il se calait donc 340px plus court que ses voisines, ce qui le
 * faisait lire comme un bloc etranger tombe en bas de page. On l'aligne ICI,
 * depuis l'ecran qui le recoit, sans toucher au module : les deux autres
 * emplacements (la carte et les reglages) gardent leur largeur.
 *
 * ── RECAPITULATIF : TROIS BLOCS, TROIS RESPIRATIONS ───────────────────────
 * Le titre, la liste de ce qui a ete ecrit, la rangee de pastilles et
 * l'encadre d'analyse se touchaient : 4px sous le titre, 18px ailleurs.
 * Chaque bloc pose desormais sa propre marge HAUTE, une seule fois, pour que
 * l'ordre reel des blocs (ils sont TOUS conditionnels) ne change jamais
 * l'espacement.
 * ⚠️ Ne pas remettre de marge BASSE : deux blocs absents laisseraient un vide
 * en bas de carte.
 * ⚠️ .hts-ds-section-desc porte 20px de marge basse dans le design system.
 * Sans la neutraliser, la phrase se cumule avec la marge haute du bloc
 * suivant : 40px quand elle est la, 20px quand elle ne l'est pas, soit deux
 * mises en page differentes pour la meme carte.
 * ⚠️ #hts-onb-recap est l'IDENTIFIANT DE LA CARTE, .hts-onb-recap la liste a
 * l'interieur : ce sont deux choses, malgre le nom.
 * Les pastilles : le gap a DEUX valeurs, et la premiere est l'interligne quand
 * elles passent a la ligne. Elles y passent des qu'il y en a cinq plus le
 * compteur, donc sur un ecran de portable, toujours.
 *
 * ── DEUX SEUILS, ET C'EST VOULU ───────────────────────────────────────────
 * 782px est celui de wp-admin, qui replie sa propre barre laterale : c'est la
 * que la grille des profils sociaux doit tomber sur une colonne.
 * 800px est celui de l'encadre d'analyse, mesure sur son contenu : sous cette
 * largeur, le texte (min-width 240px) et le bouton (white-space:nowrap) ne
 * tiennent plus cote a cote. Mesure a 760px avant correctif : le texte etait
 * ecrase a 472px contre le bouton ; apres, le bouton passe dessous et prend la
 * largeur.
 */
htsfree_inline_css(
	<<<'CSS'
/* Rythme vertical : meme valeur que les cartes du tableau de bord. */
.hts-ds-page > .hts-ds-card,
.hts-ds-page > form,
.hts-ds-page > .htsfree-optin{margin-bottom:var(--hts-sp-5)}
/* L'encart d'inscription se donne 760px : on l'aligne sur ses voisines. */
.hts-ds-page > .htsfree-optin{max-width:none;margin-top:0}
.hts-onb-desc{font-size:13px;color:var(--hts-text-3);line-height:1.55}
.hts-onb-actions{margin-top:18px;display:flex;gap:10px;flex-wrap:wrap;align-items:center}
/* Blocs de réglage de la carte « Votre site ». */
.hts-onb-block{padding:16px 0;border-top:1px solid var(--hts-border-sub)}
.hts-onb-block:first-of-type{border-top:none;padding-top:8px}
.hts-onb-label{font-size:13px;font-weight:700;color:var(--hts-text);margin-bottom:4px}
.hts-onb-note{font-size:12px;color:var(--hts-text-3);line-height:1.5;margin-bottom:10px}
.hts-onb-choice{display:flex;align-items:flex-start;gap:8px;font-size:13px;color:var(--hts-text-2);line-height:1.5;padding:5px 0;cursor:pointer}
.hts-onb-choice input{margin:2px 0 0;flex:0 0 auto}
.hts-onb-social{display:grid;grid-template-columns:1fr 1fr;gap:10px 18px}
.hts-onb-social__f{display:flex;flex-direction:column;gap:4px}
.hts-onb-social__l{font-size:11px;font-weight:600;color:var(--hts-text-3)}
/* Recapitulatif : chaque bloc pose sa marge HAUTE, jamais de marge basse. */
.hts-onb-recap{display:flex;flex-direction:column;gap:10px;margin:14px 0 0}
.hts-onb-recap__i{display:flex;align-items:flex-start;gap:9px;font-size:13px;color:var(--hts-text-2);line-height:1.5}
#hts-onb-recap .hts-ds-section-desc{margin-bottom:0}
.hts-onb-mods{display:flex;flex-wrap:wrap;gap:10px 8px;margin-top:var(--hts-sp-5)}
.hts-onb-scan{display:flex;align-items:center;gap:20px;flex-wrap:wrap;padding:18px 20px;margin-top:var(--hts-sp-6);border-radius:var(--hts-radius-sm);background:var(--hts-surface);border:1px solid var(--hts-border-sub)}
.hts-onb-scan__b{flex:1;min-width:240px}
/* Sortie unique, en bas de page, après le contenu. */
.hts-onb-exit{margin:0 0 4px}
/* 800px : l'encadre d'analyse. 782px : wp-admin. Voir le bloc PHP ci-dessus. */
@media(max-width:800px){
	.hts-onb-scan{flex-direction:column;align-items:stretch;gap:14px}
	.hts-onb-scan__b{min-width:0}
	.hts-onb-scan .hts-ds-btn{width:100%}
}
@media(max-width:782px){
	.hts-onb-social{grid-template-columns:1fr}
}
CSS
);
?>

<?php
// ── En-tête. Le sous-titre est supprimé : chaque carte se décrit elle-même.
HTSFree_DS::out( HTSFree_DS::hero(
	sprintf(
		/* translators: %s: site name. */
		__( 'Welcome to %s', 'hack-the-seo' ),
		$onb_site_name
	)
) );
?>

<?php if ( $onb_has_import ) : ?>
<?php // ══ Import : reprendre un travail déjà fait, avant d'en refaire ══ ?>
<div class="hts-ds-card">
	<div class="hts-ds-card__body">
		<?php
		HTSFree_DS::out( HTSFree_DS::section_title(
			__( 'Bring over your existing SEO data', 'hack-the-seo' ),
			sprintf(
				/* translators: %s: name of the detected SEO plugin. */
				__( '%s is active. The import wizard shows you a preview before it writes anything, and you can undo it in one click.', 'hack-the-seo' ),
				$onb_competitor
			)
		) );
		?>
		<div class="hts-onb-actions">
			<?php // from=onboarding : c'est ce paramètre qui fait dire « Continue setup » au bouton final du wizard. ?>
			<a href="<?php echo esc_url( $onb_wizard_url ); ?>" class="hts-ds-btn hts-ds-btn--primary"><?php esc_html_e( 'Open the import wizard', 'hack-the-seo' ); ?></a>
		</div>
	</div>
</div>
<?php endif; ?>

<?php // ══ « Votre site » : la carte qui ÉCRIT. POST sur la même page. ══ ?>
<form method="post" action="<?php echo esc_url( $onb_self_url ); ?>">
	<?php wp_nonce_field( 'htsfree_onb_save' ); ?>
	<input type="hidden" name="htsfree_onb_save" value="1">
	<div class="hts-ds-card">
		<div class="hts-ds-card__body">
			<?php
			HTSFree_DS::out( HTSFree_DS::section_title(
				__( 'Your site', 'hack-the-seo' ),
				__( 'Already filled in. Change what is wrong, then save.', 'hack-the-seo' )
			) );
			?>

			<?php if ( $onb_blocked ) : ?>
			<?php // BLOC A. Rendu UNIQUEMENT si le site est masqué, et STRICTEMENT
				// unidirectionnel : une case décochée n'envoie rien, donc aucun
				// chemin de cet écran ne peut masquer un site visible. Décochée
				// par défaut : une préproduction volontairement masquée ne
				// bascule jamais par inadvertance. ?>
			<div class="hts-onb-block">
				<div class="hts-onb-label"><?php esc_html_e( 'Search engine visibility', 'hack-the-seo' ); ?></div>
				<div class="hts-onb-note"><?php esc_html_e( 'Your site is currently hidden from search engines.', 'hack-the-seo' ); ?></div>
				<label class="hts-onb-choice">
					<input type="checkbox" name="hts_onb_blog_public" value="1">
					<span><?php esc_html_e( 'Visible to search engines', 'hack-the-seo' ); ?></span>
				</label>
			</div>
			<?php endif; ?>

			<?php if ( $onb_no_perma && $onb_can_flush ) : ?>
			<?php // BLOC B. Rendu UNIQUEMENT si aucune URL lisible n'existe (il
				// n'y a donc rien à casser) ET si le flush dur pourra écrire le
				// .htaccess. Case décochée par défaut. ?>
			<div class="hts-onb-block">
				<div class="hts-onb-label"><?php esc_html_e( 'Page URLs', 'hack-the-seo' ); ?></div>
				<div class="hts-onb-note"><?php esc_html_e( 'Your URLs still look like ?p=123. Nothing can break yet.', 'hack-the-seo' ); ?></div>
				<label class="hts-onb-choice">
					<input type="checkbox" name="hts_onb_permalinks" value="1">
					<span><?php esc_html_e( 'Switch to readable URLs (/sample-post/)', 'hack-the-seo' ); ?></span>
				</label>
			</div>
			<?php endif; ?>

			<?php if ( $onb_show_home ) : ?>
			<?php // BLOC D. Rendu tant que le titre d'accueil est vide, c'est-à-dire
				// sur toute installation qui n'a pas importé de gabarit. Sans lui,
				// un WordPress neuf (déjà visible, déjà en jolis permaliens) ne
				// verrait AUCUN réglage : l'assistant n'écrirait rien. Libellés,
				// maxlength et assainisseurs repris de seo-settings.php (719, 728).
				// Pas d'intitulé de bloc : « Home page title » et « Home page
				// description » se nomment déjà eux-mêmes. ?>
			<div class="hts-onb-block">
				<label class="hts-onb-social__f" style="margin-bottom:10px">
					<span class="hts-onb-social__l"><?php esc_html_e( 'Home page title', 'hack-the-seo' ); ?></span>
					<?php // Input direct : HTS_DS::input ne laisse passer que les attributs data-*, or maxlength est requis ici. ?>
					<input type="text" name="htsfree_home_title" class="hts-ds-input" maxlength="70" value="<?php echo esc_attr( $onb_home_title ); ?>" placeholder="<?php echo esc_attr( $onb_home_title_ph ); ?>" style="width:100%">
				</label>
				<label class="hts-onb-social__f">
					<span class="hts-onb-social__l"><?php esc_html_e( 'Home page description', 'hack-the-seo' ); ?></span>
					<textarea name="htsfree_home_description" rows="2" maxlength="320" class="hts-ds-input" placeholder="<?php echo esc_attr( $onb_home_desc_ph ); ?>" style="width:100%;resize:vertical"><?php echo esc_textarea( $onb_home_desc ); ?></textarea>
				</label>
			</div>
			<?php endif; ?>

			<?php // BLOC C. Toujours rendu. Libellés = noms de marque, non traduits. ?>
			<div class="hts-onb-block">
				<div class="hts-onb-label"><?php esc_html_e( 'Social profiles', 'hack-the-seo' ); ?></div>
				<div class="hts-onb-note"><?php esc_html_e( 'They tell Google and AI assistants who you are.', 'hack-the-seo' ); ?></div>
				<div class="hts-onb-social">
					<?php foreach ( $onb_social_keys as $onb_sk => $onb_sl ) : ?>
					<label class="hts-onb-social__f">
						<span class="hts-onb-social__l"><?php echo esc_html( $onb_sl ); ?></span>
						<?php
						HTSFree_DS::out( HTSFree_DS::input( array(
							'type'        => 'url',
							'name'        => 'social_' . $onb_sk,
							'value'       => isset( $onb_social[ $onb_sk ] ) ? (string) $onb_social[ $onb_sk ] : '',
							'placeholder' => 'https://',
						) ) );
						?>
					</label>
					<?php endforeach; ?>
				</div>
			</div>

			<?php
			// BLOC E (v1.1.19). Deux cases COCHEES d'avance, lues avant d'enregistrer : un
			// e-mail du site vers son propre administrateur, et des boutons affiches sous
			// les articles. Rien ne part vers un tiers. Rendues seulement tant que le
			// reglage n'a jamais ete fait, pour ne jamais rallumer ce qu'on a eteint.
			$onb_offre_rapport  = class_exists( 'HTSFree_Weekly_Report' ) && ! HTSFree_Weekly_Report::admin_abonne();
			$onb_offre_boutons  = class_exists( 'HTSFree_AI_Explore' ) && false === get_option( HTSFree_AI_Explore::OPTION );
			// Troisieme case (v1.1.19) : les conseils GEO par e-mail (Klaviyo). DECOCHEE : c'est
			// un consentement marketing, il ne se donne jamais par defaut.
			$onb_offre_conseils = class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'case_assistant_proposable' ) && HTSFree_Optin::case_assistant_proposable();
			$onb_moi            = (string) wp_get_current_user()->user_email;
			?>
			<?php if ( $onb_offre_rapport || $onb_offre_boutons || $onb_offre_conseils ) : ?>
			<div class="hts-onb-block">
				<div class="hts-onb-label"><?php esc_html_e( 'Your weekly report and your posts', 'hack-the-seo' ); ?></div>
				<?php if ( $onb_offre_rapport ) : ?>
				<label class="hts-onb-choice">
					<input type="checkbox" name="htsfree_onb_report" value="1" checked>
					<span>
						<?php esc_html_e( 'Send me a weekly report by email: AI crawler visits, pages they read, broken links and score', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:12px;color:var(--hts-text-3);margin-top:2px">
							<?php
							printf(
								/* translators: %s: site administrator email address. */
								esc_html__( 'Sent by your own site to %s. One click to unsubscribe.', 'hack-the-seo' ),
								esc_html( (string) get_option( 'admin_email' ) )
							);
							?>
						</span>
					</span>
				</label>
				<?php endif; ?>
				<?php if ( $onb_offre_boutons ) : ?>
				<label class="hts-onb-choice">
					<input type="checkbox" name="htsfree_onb_ai_buttons" value="1" checked>
					<span>
						<?php esc_html_e( 'Show "Explore with AI" buttons under my posts', 'hack-the-seo' ); ?>
						<span style="display:block;font-size:12px;color:var(--hts-text-3);margin-top:2px"><?php esc_html_e( 'Your readers get a summary in ChatGPT, Claude or Perplexity, with your site named as the source.', 'hack-the-seo' ); ?></span>
					</span>
				</label>
				<?php endif; ?>
				<?php if ( $onb_offre_conseils ) : ?>
				<label class="hts-onb-choice">
					<input type="checkbox" name="htsfree_onb_conseils" value="1">
					<span>
						<?php echo esc_html( HTSFree_Optin::libelle_assistant( $onb_moi ) ); ?>
						<span style="display:block;font-size:12px;color:var(--hts-text-3);margin-top:2px">
							<?php
							printf(
								'%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s<span class="screen-reader-text"> %4$s</span></a>',
								esc_html__( 'Your address is handled by Hack The SEO and Klaviyo, our email tool.', 'hack-the-seo' ),
								esc_url( HTSFree_Optin::PRIVACY_URL ),
								esc_html__( 'Privacy policy', 'hack-the-seo' ),
								esc_html__( '(opens in a new tab)', 'hack-the-seo' )
							);
							?>
						</span>
					</span>
				</label>
				<?php endif; ?>
			</div>
			<?php endif; ?>

			<div class="hts-onb-actions">
				<button type="submit" class="hts-ds-btn hts-ds-btn--primary"><?php esc_html_e( 'Save', 'hack-the-seo' ); ?></button>
			</div>
		</div>
	</div>
</form>

<?php if ( $onb_saved ) : ?>
<?php // ══ Après enregistrement : récap honnête, puis l'analyse, sur place ══ ?>
<div class="hts-ds-card" id="hts-onb-recap">
	<div class="hts-ds-card__body">
		<?php
		// Le sous-titre disparaît dès qu'il y a un récapitulatif : celui-ci dit
		// déjà, en mieux, « voilà ce qui tourne ».
		HTSFree_DS::out( HTSFree_DS::section_title(
			__( 'Your site is set up', 'hack-the-seo' ),
			empty( $onb_applied_now ) ? __( 'Here is what is already running. Nothing else to configure.', 'hack-the-seo' ) : ''
		) );
		?>

		<?php if ( ! empty( $onb_applied_now ) ) : ?>
		<div class="hts-onb-recap">
			<?php
			// Uniquement ce qui a été ÉCRIT. Un récap qui ment est pire qu'un
			// récap absent.
			$onb_recap_lines = array();
			if ( ! empty( $onb_applied_now['blog_public'] ) ) {
				$onb_recap_lines[] = __( 'Search engines can now index your site.', 'hack-the-seo' );
			}
			if ( ! empty( $onb_applied_now['permalinks'] ) ) {
				$onb_recap_lines[] = __( 'Your URLs are now readable.', 'hack-the-seo' );
			}
			if ( ! empty( $onb_applied_now['home'] ) ) {
				$onb_recap_lines[] = __( 'Your home page title and description are saved.', 'hack-the-seo' );
			}
			if ( ! empty( $onb_applied_now['social'] ) ) {
				$onb_recap_lines[] = __( 'Your social profiles are saved.', 'hack-the-seo' );
			}
			if ( ! empty( $onb_applied_now['report'] ) ) {
				$onb_recap_lines[] = __( 'You will receive your weekly report by email.', 'hack-the-seo' );
			}
			if ( ! empty( $onb_applied_now['ai_buttons'] ) ) {
				$onb_recap_lines[] = __( 'The "Explore with AI" buttons now appear under your posts.', 'hack-the-seo' );
			}
			if ( isset( $onb_applied_now['conseils'] ) ) {
				$onb_recap_lines[] = 'ok' === $onb_applied_now['conseils']
					? __( 'Check your inbox: confirm your subscription to receive the guide and the GEO tips.', 'hack-the-seo' )
					: __( 'The subscription to GEO tips did not go through. You can try again with the card below.', 'hack-the-seo' );
			}
			foreach ( $onb_recap_lines as $onb_rl ) :
				?>
			<div class="hts-onb-recap__i">
				<?php HTSFree_DS::out( HTSFree_DS::icon( 'check', 16, 'var(--hts-success)' ) ); ?>
				<span><?php echo esc_html( $onb_rl ); ?></span>
			</div>
			<?php endforeach; ?>
		</div>
		<?php endif; ?>

		<?php if ( ! empty( $onb_modules ) ) : ?>
		<?php // La mise en page part dans la feuille : un style en ligne « gap:8px » ne dit rien de l'interligne des pastilles repliees, et c'est justement ce qui manquait. ?>
		<div class="hts-onb-mods">
			<?php foreach ( $onb_modules as $onb_m ) : ?>
				<?php HTSFree_DS::out( HTSFree_DS::badge( $onb_m, 'default', true ) ); ?>
			<?php endforeach; ?>
			<?php if ( $onb_modules_more > 0 ) : ?>
				<?php
				HTSFree_DS::out( HTSFree_DS::badge(
					sprintf(
						/* translators: %d: number of additional modules that are running. */
						__( '(+%d more)', 'hack-the-seo' ),
						$onb_modules_more
					),
					'default',
					true
				) );
				?>
			<?php endif; ?>
		</div>
		<?php endif; ?>

		<?php if ( $onb_show_scan ) : ?>
		<?php // Identifiants FIGÉS : la fonction de pilotage ne se câble que sur eux. ?>
		<div class="hts-onb-scan">
			<div class="hts-onb-scan__b">
				<div style="font-size:14px;font-weight:700;color:var(--hts-text);margin-bottom:3px" id="hts-scan-title">
					<?php
					printf(
						/* translators: %s: number of pages not yet analysed. */
						esc_html__( 'Your %s page(s) have not been analyzed yet', 'hack-the-seo' ),
						esc_html( number_format_i18n( $onb_unscored ) )
					);
					?>
				</div>
				<div class="hts-onb-desc"><?php esc_html_e( 'The analysis runs on your server and calculates your visibility score.', 'hack-the-seo' ); ?></div>
				<div id="hts-scan-progress" style="display:none;margin-top:10px">
					<div style="height:6px;background:var(--hts-bg);border-radius:3px;overflow:hidden">
						<div id="hts-scan-bar" style="height:100%;width:0%;background:var(--hts-geo);border-radius:3px;transition:width .3s"></div>
					</div>
					<div style="font-size:11px;color:var(--hts-text-3);margin-top:4px" id="hts-scan-counter"></div>
				</div>
			</div>
			<?php
			HTSFree_DS::out( HTSFree_DS::button(
				__( 'Analyze my site', 'hack-the-seo' ),
				'geo',
				'md',
				array(
					'type'    => 'button',
					'id'      => 'hts-scan-btn',
					'onclick' => 'htsDashBulkScore()',
					'style'   => 'white-space:nowrap',
				)
			) );
			?>
		</div>
		<?php endif; ?>
	</div>
</div>
<?php endif; ?>

<?php
/*
 * ══ Le guide, dans le flux de la page, juste avant la sortie ══
 *
 * POURQUOI ICI, ET NULLE PART AILLEURS.
 *
 * Cet écran n'a pas d'étapes : c'est UNE page qui défile (voir l'en-tête du
 * fichier). L'encart est le dernier BLOC DE CONTENU de cette page, à la suite
 * de « Your site is set up », et il porte le même rythme vertical que les
 * cartes qui le précèdent (voir la feuille en haut de ce fichier : la marge de
 * 20px et la largeur sont posées ici, l'écran qui le reçoit, pas dans le
 * module).
 *
 * ⛔ IL N'EST PLUS CONDITIONNÉ À $onb_saved, NE PAS REMETTRE CETTE GARDE.
 *
 * $onb_saved ne vaut vrai qu'entre l'enregistrement du formulaire et
 * l'expiration du transient de récapitulatif, quinze minutes plus tard
 * (le set_transient de fin de htsfree_onboarding_handle(), dans
 * hack-the-seo.php — pas de numéro de ligne : ce fichier est édité tous les
 * jours, le numéro était déjà faux de 48 lignes en le relisant).
 * Conditionné à lui, l'encart n'existait donc pas à
 * l'arrivée sur la page, puis APPARAISSAIT d'un coup après un clic sur
 * « Save » : un bloc surgi en bas d'écran, sous un bouton qu'on venait
 * d'actionner pour autre chose. Un élément qui n'était pas là et qui apparaît
 * n'est pas lu comme une suite, il est lu comme une interruption — c'est
 * exactement le reproche fait à cet écran. Et passé quinze minutes, il
 * disparaissait aussi discrètement qu'il était venu.
 *
 * Rendu sans condition, il fait partie du décor dès qu'on arrive : on le voit,
 * on le lit, on l'ignore ou on s'en sert, mais il ne surgit jamais.
 *
 * ⚠️ APRÈS </form>. La carte « Votre site » ouvre un formulaire plus haut et
 * le referme avant ce bloc : un formulaire imbriqué casserait son
 * enregistrement. Ne jamais remonter cet appel au-dessus de </form>.
 *
 * ⚠️ AVANT la sortie, jamais autour. L'INSCRIPTION NE DOIT JAMAIS BLOQUER LA
 * FIN DU PARCOURS : le lien « Go to the dashboard » qui suit est rendu hors de
 * toute condition, hors de tout formulaire, et c'est un vrai <a> traité sur
 * admin_init. Que le module soit absent, qu'il rende un encart, un message
 * d'erreur ou rien du tout, ce lien reste affiché et cliquable, et il reste le
 * DERNIER élément de la page. Aucun chemin de ce bloc ne peut retenir
 * quelqu'un ici.
 *
 * ⚠️ Garde double, class_exists + method_exists : le module est une pièce
 * séparée, il peut ne pas être livré. Sans lui, ce bloc ne fait rien et la page
 * se rend entière, sortie comprise.
 *
 * ⚠️ Le module se tait tout seul quand il le doit : etape_wizard() sort sans
 * rien rendre si l'inscription est déjà faite ou définitivement refusée
 * (class-hts-optin.php:934), sans capacité manage_options, et dans le bac à
 * sable de wordpress.org. Retirer $onb_saved ne montre donc rien de plus à
 * quelqu'un qui a déjà dit non.
 *
 * Le module rend TOUT lui-même (titre, texte, case, bouton, mention légale) :
 * aucune chaîne affichée n'est écrite ici, et il n'y a donc rien à traduire
 * dans ce fichier pour cet encart.
 */
// v1.1.19 : quand le bloc E propose deja la case « conseils GEO », l'encart ferait
// doublon sur la meme page. empty() couvre le cas ou le formulaire n'est pas rendu.
// v1.1.19 : la sortie de l'encart est gardee pour savoir s'il s'est affiche : la carte de la
// visio offerte, plus bas, ne s'empile jamais avec lui (un seul message a la fois).
$onb_guide_html = '';
if (
	empty( $onb_offre_conseils )
	&& class_exists( 'HTSFree_Optin' )
	&& method_exists( 'HTSFree_Optin', 'etape_wizard' )
) {
	ob_start();
	HTSFree_Optin::etape_wizard();
	$onb_guide_html = (string) ob_get_clean();
	echo $onb_guide_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML rendered and escaped by HTSFree_Optin::etape_wizard(), echoed unchanged.
}
?>

<?php
// v1.1.19 : la visio offerte, au moment ou le site vient d'etre configure. Un simple
// lien (rien ne part du site), affiche seulement apres l'enregistrement.
$onb_visio = ( $onb_saved && '' === trim( $onb_guide_html ) && class_exists( 'HTSFree_Attribution' ) ) ? HTSFree_Attribution::demo_url( 'onboarding_call' ) : '';
if ( '' !== $onb_visio ) :
	?>
<div class="hts-ds-card" id="hts-onb-visio" style="margin-top:16px">
	<div class="hts-ds-card__body" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap">
		<div style="flex:1;min-width:240px">
			<div style="font-weight:600;font-size:14px;color:var(--hts-text)"><?php esc_html_e( 'A free call to go through your site together', 'hack-the-seo' ); ?></div>
			<div style="font-size:13px;color:var(--hts-text-2);margin-top:4px"><?php esc_html_e( '20 minutes on video with Eric from Hack The SEO: what AI assistants see of your site, and what to do first. No commitment.', 'hack-the-seo' ); ?></div>
		</div>
		<a href="<?php echo esc_url( $onb_visio ); ?>" target="_blank" rel="noopener noreferrer" class="hts-ds-btn hts-ds-btn--primary hts-ds-btn--sm" style="text-decoration:none;flex-shrink:0"><?php esc_html_e( 'Book my free call', 'hack-the-seo' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'hack-the-seo' ); ?></span></a>
	</div>
</div>
<?php endif; ?>

<?php // ══ Sortie unique, après tout le contenu. Elle sort, elle ne félicite pas. ══ ?>
<div class="hts-onb-exit">
	<a href="<?php echo esc_url( $onb_done_url ); ?>" class="hts-ds-btn"><?php esc_html_e( 'Go to the dashboard', 'hack-the-seo' ); ?></a>
</div>

<?php if ( $onb_show_scan ) : ?>
<?php
// JS servi par le coeur (wp_add_inline_script), imprime dans le pied de page.
// Corps en nowdoc : aucune interpolation, le JS part octet pour octet. Les
// valeurs injectees par PHP (chaines traduites, URLs, nonces) sont posees en
// jetons puis remplacees par strtr(). Aucun tampon de sortie a refermer.
$onb_scan_js = <<<'HTSJS'
(function(){
	var nonce   = /*__HTS_NONCE__*/;
	var ajaxUrl = /*__HTS_AJAX_URL__*/;
	var running = false;

	/**
	 * Analyse par lots, portée telle quelle depuis le tableau de bord.
	 * htsfree_global_score_bulk est paginé par offset et renvoie
	 * { processed, total, done } : on rejoue tant que done est faux.
	 * admin-ajax vers CE site : aucun appel sortant.
	 */
	window.htsDashBulkScore = function(){
		if ( running ) { return; }
		running = true;

		var btns = [ document.getElementById('hts-scan-btn') ].filter( Boolean );
		var prog    = document.getElementById('hts-scan-progress');
		var bar     = document.getElementById('hts-scan-bar');
		var counter = document.getElementById('hts-scan-counter');
		var title   = document.getElementById('hts-scan-title');

		btns.forEach( function( b ) { b.disabled = true; b.style.display = 'none'; } );
		if ( prog )  { prog.style.display = 'block'; }
		if ( title ) { title.textContent = /*__HTS_T_ANALYZING__*/; }

		function fail( msg ) {
			if ( title )   { title.textContent = msg; }
			btns.forEach( function( b ) { b.disabled = false; b.style.display = ''; } );
			running = false;
		}

		function batch( offset ) {
			var fd = new FormData();
			fd.append('action', 'htsfree_global_score_bulk');
			fd.append('nonce', nonce);
			fd.append('offset', offset);
			fd.append('batch_size', 10);

			fetch( ajaxUrl, { method: 'POST', body: fd } )
				.then(function(r){ return r.json(); })
				.then(function(r){
					if ( ! r || ! r.success || ! r.data ) {
						fail(/*__HTS_T_INTERRUPTED__*/);
						return;
					}
					var d    = r.data;
					var done = d.processed || 0;
					var tot  = d.total || 1;
					var pct  = Math.min( 100, Math.round( done / tot * 100 ) );

					if ( bar )     { bar.style.width = pct + '%'; }
					if ( counter ) { counter.textContent = done + ' / ' + tot; }

					if ( d.done ) {
						if ( title )   { title.textContent = /*__HTS_T_COMPLETE__*/; }
						if ( bar )     { bar.style.width = '100%'; }
						setTimeout(function(){ location.reload(); }, 900);
						return;
					}
					// Garde-fou : sans progression, on arrête plutôt que boucler.
					if ( done <= offset ) {
						fail(/*__HTS_T_UNFINISHED__*/);
						return;
					}
					setTimeout(function(){ batch( done ); }, 250);
				})
				.catch(function(){
					fail(/*__HTS_T_NETWORK__*/);
				});
		}
		batch( 0 );
	};
})();
HTSJS;

$onb_scan_js = strtr(
	$onb_scan_js,
	array(
		'/*__HTS_NONCE__*/'         => wp_json_encode( $onb_score_nonce ),
		'/*__HTS_AJAX_URL__*/'      => wp_json_encode( $onb_ajax_url ),
		'/*__HTS_T_ANALYZING__*/'   => wp_json_encode( __( 'Analyzing…', 'hack-the-seo' ) ),
		'/*__HTS_T_INTERRUPTED__*/' => wp_json_encode( __( 'The analysis was interrupted. Try again.', 'hack-the-seo' ) ),
		'/*__HTS_T_COMPLETE__*/'    => wp_json_encode( __( 'Analysis complete', 'hack-the-seo' ) ),
		'/*__HTS_T_UNFINISHED__*/'  => wp_json_encode( __( 'The analysis could not finish. Try again.', 'hack-the-seo' ) ),
		'/*__HTS_T_NETWORK__*/'     => wp_json_encode( __( 'Network error. Reload the page.', 'hack-the-seo' ) ),
	)
);

htsfree_inline_js( $onb_scan_js );
?>
<?php endif; ?>

<?php HTSFree_DS::out( HTSFree_DS::footer() ); ?>
<?php HTSFree_DS::out( HTSFree_DS::page_close() ); ?>

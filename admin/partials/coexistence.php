<?php
/**
 * Hack The SEO — Écran « Recouvrements » (FR-9 / D10, livrable T2.6a).
 *
 * Partial de RENDU + traitement de son propre POST. Ne déclare AUCUNE
 * sous-page : le loader du free fige 8 sous-pages et refuse le reste. Cet
 * écran s'affiche EMBARQUÉ dans les Réglages SEO (slug `htsfree-seo-settings`)
 * et depuis l'onboarding.
 *
 * Intégration :
 *   include HTS_FREE_PATH . 'admin/partials/coexistence.php';
 * Par défaut le partial rend sa propre page (titre + chrome). Pour l'insérer
 * dans un écran existant, poser AVANT l'include :
 *   $hts_coexistence_embedded = true;
 *
 * Politique appliquée (SSOT : HTS_Meta_Tags::htsfree_owns()) :
 *   - Sans concurrent : Hack The SEO gère tout.
 *   - Avec concurrent : Hack The SEO s'efface module par module. Il n'émet
 *     aucune sortie en double et n'éteint jamais le plugin en place.
 *   - Le choix de l'utilisateur, par module, prime toujours sur ce défaut.
 *
 * Le scoring, la cannibalisation et le suivi des bots IA ne figurent pas ici :
 * ils n'ont aucune sortie front, donc aucun recouvrement possible.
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

// Garde explicite : cet écran écrit un réglage d'administration.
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
if ( ! class_exists( 'HTSFree_Meta_Tags' ) || ! method_exists( 'HTSFree_Meta_Tags', 'coexistence_state' ) ) {
	echo '<div class="wrap"><p>' . esc_html__( 'The Meta Tags module is missing, so overlaps cannot be calculated.', 'hack-the-seo' ) . '</p></div>';
	return;
}
// Filet : les tokens du DS doivent être présents même si aucun hook
// admin_enqueue_scripts ne les a chargés en amont.
if ( ! wp_style_is( 'htsfree-ds-tokens', 'enqueued' ) ) {
	HTSFree_DS::css();
}

$hts_cx_embedded = ! empty( $hts_coexistence_embedded );
$hts_cx_notice   = '';

/* ═══════════════════════════════════════════════════════════════
 *  TRAITEMENT DU FORMULAIRE
 * ═══════════════════════════════════════════════════════════════ */

if ( isset( $_POST['hts_coexistence_submit'] ) ) {
	check_admin_referer( 'htsfree_coexistence_save' );

	$hts_cx_modules = HTSFree_Meta_Tags::coexistence_modules();

	if ( isset( $_POST['hts_coexistence_reset'] ) ) {
		// Retour à l'automatique : plus aucun choix figé, on repasse au défaut
		// module par module.
		delete_option( HTSFree_Meta_Tags::OPTION_COEXISTENCE );
		// Confirmation COURTE : l'encadre permanent de la page explique deja le
		// principe. Le repeter ici faisait deux bandeaux pour une seule idee.
		$hts_cx_notice = __( 'Your choices are cleared. Each output goes back to the plugin that already handles it.', 'hack-the-seo' );
	} elseif ( isset( $_POST['hts_coexistence_all_hts'] ) ) {
		/*
		 * Tout confier à Hack The SEO, en un geste.
		 *
		 * hreflang est EXCLU, comme partout ailleurs sur cet écran : les
		 * extensions multilingues émettent leurs propres alternates sans qu'on
		 * puisse les en empêcher de façon fiable, donc le confier à HTS
		 * fabriquerait DEUX séries hreflang dans la page — exactement le défaut
		 * que ce mode ferme. Un bouton « tout » qui ferait ça serait un piège.
		 */
		$hts_cx_tout = array();
		foreach ( $hts_cx_modules as $hts_cx_module ) {
			if ( 'hreflang' === $hts_cx_module ) {
				continue;
			}
			$hts_cx_tout[ $hts_cx_module ] = 'hts';
		}
		update_option( HTSFree_Meta_Tags::OPTION_COEXISTENCE, $hts_cx_tout );
		$hts_cx_notice = __( 'Hack The SEO now handles every output below. Your other plugin stays active and untouched.', 'hack-the-seo' );
	} else {
		$hts_cx_choices = array();
		$hts_cx_raw     = map_deep( (array) wp_unslash( $_POST['hts_cx'] ?? array() ), 'sanitize_text_field' );

		foreach ( $hts_cx_modules as $hts_cx_module ) {
			if ( ! isset( $hts_cx_raw[ $hts_cx_module ] ) ) {
				continue;
			}
			// hreflang n'est pas arbitrable : cf. le rendu plus bas. On refuse
			// la valeur même envoyée à la main, sinon deux séries d'alternates.
			if ( 'hreflang' === $hts_cx_module ) {
				continue;
			}
			$hts_cx_value = sanitize_key( $hts_cx_raw[ $hts_cx_module ] );
			// 'auto' n'est pas stocké : l'absence de clé EST le défaut automatique.
			if ( 'hts' === $hts_cx_value || 'concurrent' === $hts_cx_value ) {
				$hts_cx_choices[ $hts_cx_module ] = $hts_cx_value;
			}
		}

		if ( empty( $hts_cx_choices ) ) {
			delete_option( HTSFree_Meta_Tags::OPTION_COEXISTENCE );
		} else {
			update_option( HTSFree_Meta_Tags::OPTION_COEXISTENCE, $hts_cx_choices );
		}
		$hts_cx_notice = __( 'Your choices are saved.', 'hack-the-seo' );
	}

	// L'écran a été vu : l'onboarding n'a plus à le proposer d'office.
	update_option( 'htsfree_coexistence_reviewed', 1 );

	if ( function_exists( 'htsfree_add_log' ) ) {
		// Signature : hts_add_log( $message, $type, $source ) — l'ancien appel
		// passait ( 'coexistence', message ) et polluait le type de log.
		/* translators: %s: JSON summary of the saved choices. */
		htsfree_add_log( sprintf( __( 'Coexistence choices saved: %s', 'hack-the-seo' ), wp_json_encode( get_option( HTSFree_Meta_Tags::OPTION_COEXISTENCE, array() ) ) ), 'info', 'coexistence' );
	}
}

/* ═══════════════════════════════════════════════════════════════
 *  ÉTAT COURANT
 * ═══════════════════════════════════════════════════════════════ */

$hts_cx_state   = HTSFree_Meta_Tags::coexistence_state();
$hts_cx_choices = get_option( HTSFree_Meta_Tags::OPTION_COEXISTENCE, array() );
if ( ! is_array( $hts_cx_choices ) ) {
	$hts_cx_choices = array();
}

$hts_cx_labels = array(
	'meta_tags'   => array(
		__( 'Title, description and social sharing', 'hack-the-seo' ),
		__( 'The title tag, the meta description and the Open Graph and Twitter tags on your pages.', 'hack-the-seo' ),
		'file',
	),
	'sitemap'     => array(
		__( 'XML sitemap', 'hack-the-seo' ),
		__( 'The site map you submit to search engines.', 'hack-the-seo' ),
		'compass',
	),
	'canonical'   => array(
		__( 'Canonical URL', 'hack-the-seo' ),
		__( 'The tag that points to the reference version of a page when duplicates exist.', 'hack-the-seo' ),
		'link',
	),
	'schema'      => array(
		__( 'Structured data', 'hack-the-seo' ),
		__( 'The JSON-LD that feeds Google rich results.', 'hack-the-seo' ),
		'star',
	),
	'breadcrumbs' => array(
		__( 'Breadcrumbs', 'hack-the-seo' ),
		__( 'The BreadcrumbList markup shown under your link in search results.', 'hack-the-seo' ),
		'chevron-right',
	),
	'robots'      => array(
		__( 'Robots tag', 'hack-the-seo' ),
		__( 'The index or noindex instruction sent to search engines for each page.', 'hack-the-seo' ),
		'eye',
	),
	'hreflang'    => array(
		__( 'hreflang tags', 'hack-the-seo' ),
		__( 'The links between translated versions of the same page. Your multilingual plugin outputs these itself, so Hack The SEO adds none, to avoid two sets on the page.', 'hack-the-seo' ),
		'globe',
	),
);

// On ne montre que les VRAIS recouvrements : un module sans concurrent en face
// n'a rien à arbitrer, il est géré par Hack The SEO et c'est tout.
$hts_cx_overlaps = array();
foreach ( $hts_cx_state as $hts_cx_module => $hts_cx_info ) {
	if ( '' !== $hts_cx_info['competitor'] ) {
		$hts_cx_overlaps[ $hts_cx_module ] = $hts_cx_info;
	}
}

$hts_cx_detected = HTSFree_Meta_Tags::detect_seo_competitors();

/* ═══════════════════════════════════════════════════════════════
 *  RENDU
 * ═══════════════════════════════════════════════════════════════ */

if ( ! $hts_cx_embedded ) {
	echo '<div class="wrap">';
	HTSFree_DS::out( HTSFree_DS::page_open() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- DS renvoie du HTML de présentation.
	HTSFree_DS::out( HTSFree_DS::hero( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		__( 'Overlaps', 'hack-the-seo' ),
		__( 'Who handles what, when another SEO plugin is already in place on this site.', 'hack-the-seo' )
	) );
}

if ( $hts_cx_notice ) {
	HTSFree_DS::out( HTSFree_DS::alert( esc_html( $hts_cx_notice ), 'success' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '<div style="height:12px"></div>';
}

if ( empty( $hts_cx_overlaps ) ) {

	HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		__( 'Overlaps', 'hack-the-seo' ),
		HTSFree_DS::empty_state(
			__( 'No overlaps detected', 'hack-the-seo' ),
			__( 'No other SEO plugin handles this output on this site. Hack The SEO takes care of all of it.', 'hack-the-seo' )
		),
		__( 'What Hack The SEO outputs, alongside your current SEO plugin.', 'hack-the-seo' )
	) );

} else {

	$hts_cx_names = implode( ', ', array_values( $hts_cx_detected ) );
	if ( '' === $hts_cx_names ) {
		// Cas TranslatePress ou plugin de sitemap seul : pas de concurrent SEO
		// généraliste, mais un recouvrement bien réel.
		$hts_cx_first = reset( $hts_cx_overlaps );
		$hts_cx_names = $hts_cx_first['competitor'];
	}

	/*
	 * UN SEUL BANDEAU A LA FOIS.
	 *
	 * L'encadre permanent explique le principe ; la confirmation d'action dit ce
	 * qui vient de se passer. Empiles, ils disaient deux fois la meme chose a
	 * quelques centimetres d'ecart : « chaque sortie revient a l'extension qui la
	 * gere deja » juste au-dessus de « Hack The SEO s'efface sur les sorties
	 * ci-dessous ». Deux bandeaux pour une idee, sur l'ecran meme dont le sujet
	 * est d'eviter les doublons.
	 *
	 * Quand une action vient d'avoir lieu, sa confirmation suffit : elle est plus
	 * precise et c'est elle qu'on est venu lire. L'explication permanente revient
	 * des le chargement suivant.
	 */
	if ( ! $hts_cx_notice ) {
		HTSFree_DS::out( HTSFree_DS::alert( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			sprintf(
				/* translators: %s: name of the detected plugin(s). */
				esc_html__( '%s is already in place on this site. By default, Hack The SEO steps aside on the output below: it adds nothing twice and never deactivates your plugin. Your analysis (scores, keyword cannibalization, AI crawler visits) keeps working either way.', 'hack-the-seo' ),
				'<strong>' . esc_html( $hts_cx_names ) . '</strong>'
			),
			'info'
		) );
		echo '<div style="height:16px"></div>';
	}

	$hts_cx_rows  = '';
	$hts_cx_i     = 0;
	$hts_cx_total = count( $hts_cx_overlaps );

	foreach ( $hts_cx_overlaps as $hts_cx_module => $hts_cx_info ) {
		$hts_cx_i++;
		$hts_cx_def   = isset( $hts_cx_labels[ $hts_cx_module ] )
			? $hts_cx_labels[ $hts_cx_module ]
			: array( $hts_cx_module, '', 'gear' );
		$hts_cx_owner = $hts_cx_info['owner'];

		/*
		 * Sans choix figé, on affiche CE QUI SE PASSE REELLEMENT — donc le
		 * proprietaire effectif de la sortie, calcule par htsfree_owns(). La
		 * liste ne peut donc jamais montrer autre chose que la verite.
		 */
		$hts_cx_value = isset( $hts_cx_choices[ $hts_cx_module ] )
			? $hts_cx_choices[ $hts_cx_module ]
			: ( 'hts' === $hts_cx_owner ? 'hts' : 'concurrent' );

		if ( 'hreflang' === $hts_cx_module ) {
			// Pas de choix ici, et c'est volontaire : les plugins multilingues
			// émettent leurs propres alternates sans qu'on puisse les en
			// empêcher de façon fiable. Proposer « Hack The SEO gère »
			// fabriquerait DEUX séries hreflang dans la page, c'est-à-dire
			// exactement le défaut que ce mode est censé fermer.
			$hts_cx_control = '';
		} else {
			$hts_cx_options = array(
				/*
				 * DEUX options, plus trois. « Automatique » et « c'est l'autre qui
				 * s'en charge » produisaient EXACTEMENT le meme resultat des qu'un
				 * concurrent etait installe : deux libelles pour un seul
				 * comportement, dont l'un ( « Automatique » ) ne voulait rien dire
				 * pour qui n'a pas lu le code.
				 *
				 * On ne pose plus qu'une question, celle que l'utilisateur se pose :
				 * qui produit cette sortie ?
				 */
				'concurrent' => sprintf(
					/* translators: %s: name of the detected competing plugin. */
					__( '%s handles it', 'hack-the-seo' ),
					$hts_cx_info['competitor']
				),
				'hts'        => __( 'Hack The SEO handles it', 'hack-the-seo' ),
			);

			$hts_cx_control = HTSFree_DS::select(
				$hts_cx_options,
				$hts_cx_value,
				array(
					'name'  => 'hts_cx[' . $hts_cx_module . ']',
					'id'    => 'htsfree_cx_' . $hts_cx_module,
					'style' => 'min-width:260px',
				)
			);
		}

		// État réellement appliqué, pour que la ligne ne mente jamais.
		$hts_cx_badge = ( 'hts' === $hts_cx_owner )
			? HTSFree_DS::badge( __( 'Hack The SEO outputs', 'hack-the-seo' ), 'success', true )
			: HTSFree_DS::badge(
				sprintf(
					/* translators: %s: name of the detected competing plugin. */
					__( '%s outputs', 'hack-the-seo' ),
					$hts_cx_info['competitor']
				),
				'default',
				true
			);

		$hts_cx_control = '<div style="display:flex;align-items:center;gap:10px;justify-content:flex-end;flex-wrap:wrap">'
			. $hts_cx_badge . $hts_cx_control . '</div>';

		$hts_cx_rows .= HTSFree_DS::row(
			$hts_cx_def[0],
			$hts_cx_def[1],
			$hts_cx_control,
			( $hts_cx_i === $hts_cx_total ),
			$hts_cx_def[2]
		);
	}

	/*
	 * Trois actions, aucune n'est presentee comme « la bonne » :
	 *   - Enregistrer les choix ligne par ligne.
	 *   - Tout confier a Hack The SEO en un geste. Demande par le CEO : sans ce
	 *     bouton, basculer un site entier voulait dire ouvrir six listes
	 *     deroulantes l'une apres l'autre.
	 *   - Revenir a l'automatique, c'est-a-dire effacer tous les choix figes.
	 */
	$hts_cx_actions = HTSFree_DS::button( __( 'Save', 'hack-the-seo' ), 'primary', 'md', array( 'type' => 'submit' ) )
		. ' '
		. HTSFree_DS::button(
			__( 'Hand everything to Hack The SEO', 'hack-the-seo' ),
			'default',
			'md',
			array( 'type' => 'submit', 'name' => 'hts_coexistence_all_hts', 'value' => '1' )
		)
		. ' '
		. HTSFree_DS::button(
			__( 'Undo my choices', 'hack-the-seo' ),
			'ghost',
			'md',
			array( 'type' => 'submit', 'name' => 'hts_coexistence_reset', 'value' => '1' )
		);

	$hts_cx_body = $hts_cx_rows
		. '<div style="height:16px"></div>'
		. HTSFree_DS::info_box(
			esc_html__( 'If you hand an output to Hack The SEO while your current plugin also produces it, Hack The SEO suppresses the other output to avoid duplicates. That is the only case where it touches it.', 'hack-the-seo' )
		)
		. '<div style="height:16px"></div>'
		. $hts_cx_actions;

	echo '<form method="post" action="">';
	wp_nonce_field( 'htsfree_coexistence_save' );
	echo '<input type="hidden" name="hts_coexistence_submit" value="1" />';
	HTSFree_DS::out( HTSFree_DS::card_section( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		__( 'Who handles what', 'hack-the-seo' ),
		$hts_cx_body,
		__( 'One choice per output. Nothing is overwritten without your approval.', 'hack-the-seo' )
	) );
	echo '</form>';
}

if ( ! $hts_cx_embedded ) {
	HTSFree_DS::out( HTSFree_DS::page_close() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '</div>';
}

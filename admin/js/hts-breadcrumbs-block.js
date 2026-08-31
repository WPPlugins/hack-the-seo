/**
 * Declare le bloc « Fil d'Ariane » AUPRES DE L'EDITEUR.
 *
 * Pourquoi ce fichier existe. Le bloc etait enregistre cote PHP uniquement
 * (register_block_type avec un render_callback). Il rendait donc correctement
 * si le balisage etait deja dans le contenu, mais l'editeur ne savait pas qu'il
 * existait : il n'apparaissait dans AUCUN inserteur, et il n'y avait donc
 * aucune facon pour un utilisateur de l'ajouter. Le readme le promettait
 * pourtant noir sur blanc.
 *
 * L'apercu de l'editeur est volontairement STATIQUE : wp.serverSideRender
 * ferait un aller-retour REST a chaque frappe, et le plugin promet de ne
 * declencher aucune requete que l'utilisateur n'a pas demandee. Le fil est de
 * toute facon calcule a partir de la hierarchie reelle au moment du rendu de
 * la page publique, ce qu'un apercu dans l'editeur ne peut pas reproduire.
 */
( function ( blocks, element, blockEditor, i18n ) {
	'use strict';

	if ( ! blocks || ! element || ! blocks.registerBlockType ) {
		return;
	}

	var el = element.createElement;
	var __ = i18n.__;
	// useBlockProps n'existe pas avant WordPress 5.6 ; le plancher du plugin est
	// 5.9, mais un repli coute une ligne et evite un ecran blanc si l'API bouge.
	var props = ( blockEditor && blockEditor.useBlockProps )
		? blockEditor.useBlockProps
		: function ( x ) { return x || {}; };

	blocks.registerBlockType( 'htsfree/breadcrumbs', {
		apiVersion: 2,
		title: __( 'Breadcrumbs', 'hack-the-seo' ),
		description: __( 'Shows the breadcrumb trail built from your category hierarchy, with matching BreadcrumbList structured data.', 'hack-the-seo' ),
		category: 'widgets',
		icon: 'menu-alt',
		keywords: [ __( 'breadcrumb', 'hack-the-seo' ), __( 'navigation', 'hack-the-seo' ), 'seo' ],
		supports: { html: false, multiple: false, reusable: false },

		edit: function () {
			return el(
				'div',
				props( { className: 'hts-breadcrumbs-apercu' } ),
				el(
					'div',
					{
						style: {
							border: '1px dashed #c3c4c7',
							borderRadius: '4px',
							padding: '12px 14px',
							color: '#50575e',
							fontSize: '13px',
							lineHeight: '1.5',
						},
					},
					el( 'strong', null, __( 'Breadcrumbs', 'hack-the-seo' ) ),
					el( 'br' ),
					__( 'The trail is built from this page’s real hierarchy when the page is served.', 'hack-the-seo' )
				)
			);
		},

		// Rendu cote serveur : rien a enregistrer dans le contenu.
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.i18n );

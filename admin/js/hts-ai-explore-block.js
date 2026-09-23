/**
 * Declare le bloc « Explorer avec l'IA » aupres de l'editeur (v1.1.15).
 *
 * Apercu STATIQUE, comme le bloc Fil d'Ariane : pas d'aller-retour REST a
 * chaque frappe. Les boutons reels (services choisis dans les reglages, adresse
 * de la page) sont construits au rendu de la page publique.
 */
( function ( blocks, element, blockEditor, components, i18n ) {
	'use strict';

	if ( ! blocks || ! element || ! blocks.registerBlockType ) {
		return;
	}

	var el = element.createElement;
	var __ = i18n.__;
	var sprintf = i18n.sprintf;
	var props = ( blockEditor && blockEditor.useBlockProps )
		? blockEditor.useBlockProps
		: function ( x ) { return x || {}; };
	var Inspector = blockEditor && blockEditor.InspectorControls;
	var Panel = components && components.PanelBody;
	var Text = components && components.TextControl;

	var services = [
		[ 'ChatGPT', '#10a37f' ],
		[ 'Claude', '#d97757' ],
		[ 'Perplexity', '#20808d' ],
		[ 'Google AI Mode', '#ffffff' ]
	];

	function bouton( s ) {
		return el(
			'div',
			{
				key: s[ 0 ],
				style: {
					display: 'flex',
					alignItems: 'center',
					gap: '12px',
					padding: '12px 16px',
					border: '1px solid rgba(128,128,128,.28)',
					borderRadius: '16px',
					fontWeight: 500
				}
			},
			el( 'span', {
				style: {
					width: '32px',
					height: '32px',
					borderRadius: '50%',
					background: s[ 1 ],
					boxShadow: 'inset 0 0 0 1px rgba(128,128,128,.3)',
					flex: '0 0 auto'
				}
			} ),
			/* translators: %s: name of an AI assistant (ChatGPT, Claude...). */
			sprintf( __( 'Read with %s', 'hack-the-seo' ), s[ 0 ] )
		);
	}

	blocks.registerBlockType( 'htsfree/ai-explore', {
		apiVersion: 2,
		title: __( 'Explore with AI', 'hack-the-seo' ),
		description: __( 'Buttons that open this page in ChatGPT, Claude, Perplexity or Google AI Mode, with a ready-made request to summarise it.', 'hack-the-seo' ),
		category: 'widgets',
		icon: 'format-chat',
		keywords: [ 'ChatGPT', 'Claude', 'Perplexity', __( 'AI', 'hack-the-seo' ) ],
		attributes: {
			title: { type: 'string', default: '' }
		},
		supports: { html: false, multiple: false, reusable: false },

		edit: function ( p ) {
			var titre = p.attributes.title || __( 'Explore with AI', 'hack-the-seo' );
			return el(
				'div',
				props( {} ),
				Inspector && Panel && Text ? el(
					Inspector,
					null,
					el(
						Panel,
						{ title: __( 'Settings', 'hack-the-seo' ) },
						el( Text, {
							label: __( 'Heading', 'hack-the-seo' ),
							help: __( 'Leave empty to use the heading set in Hack The SEO > SEO settings.', 'hack-the-seo' ),
							value: p.attributes.title,
							onChange: function ( v ) { p.setAttributes( { title: v } ); }
						} )
					)
				) : null,
				el( 'p', { style: { margin: '0 0 .75em', opacity: 0.65 } }, titre ),
				el(
					'div',
					{ style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fill,minmax(200px,1fr))', gap: '12px' } },
					services.map( bouton )
				)
			);
		},

		// Rendu cote serveur : seul l'attribut « title » est enregistre.
		save: function () {
			return null;
		}
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );

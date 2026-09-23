<?php
/**
 * « Explorer avec l'IA » — boutons qui ouvrent la page courante dans ChatGPT,
 * Claude, Perplexity, Google AI Mode ou Le Chat, avec une consigne deja ecrite
 * (« lis cette page et resume-la »).
 *
 * v1.1.15. Trois portes :
 *   1. le bloc Gutenberg « htsfree/ai-explore » ;
 *   2. le shortcode [htsfree_ai_explore] ;
 *   3. l'insertion automatique sous (ou au-dessus de) chaque article, DESACTIVEE
 *      par defaut : rien n'apparait sur un site tant que son proprietaire ne l'a
 *      pas demande.
 *
 * Integration chez les clients : feuille de style autonome, prefixee, qui herite
 * de la police et de la couleur du texte du theme. Les bordures et les survols
 * sont en gris semi-transparent : lisibles sur fond clair comme sur fond sombre.
 * Les regles qui ecrasent les soulignements et couleurs de liens imposes par les
 * themes (« .entry-content a ») sont volontairement fortes.
 *
 * Mention « Genere par Hack The SEO » : OPTIONNELLE et DESACTIVEE par defaut.
 * Les regles de wordpress.org (guideline 10) interdisent tout credit visible sur
 * le site sans l'accord explicite du proprietaire. Le lien porte rel="nofollow" :
 * un lien de credit insere par une extension sur des milliers de sites est
 * exactement ce que Google sanctionne comme schema de liens.
 *
 * 100 % local : aucune requete sortante. Les boutons sont de simples liens que
 * le visiteur choisit de suivre.
 *
 * PHP 7.4 strict : pas de match/enum/nullsafe/named-args.
 *
 * @package Hack_The_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HTSFree_AI_Explore' ) ) {

	class HTSFree_AI_Explore {

		const OPTION = 'htsfree_ai_explore';

		/**
		 * La feuille de style n'est ajoutee qu'une fois par page.
		 *
		 * @var bool
		 */
		private static $style_done = false;

		/**
		 * Accroche les hooks.
		 */
		public function init() {
			add_shortcode( 'htsfree_ai_explore', array( __CLASS__, 'shortcode' ) );
			add_action( 'init', array( __CLASS__, 'register_block' ) );
			add_filter( 'the_content', array( __CLASS__, 'auto_insert' ), 20 );
		}

		/**
		 * Services proposes : cle => [ nom affiche, modele d'adresse, couleur ].
		 * Le modele recoit la consigne encodee a la place de %s.
		 *
		 * @return array
		 */
		public static function services() {
			return array(
				'chatgpt'    => array( 'ChatGPT', 'https://chatgpt.com/?hints=search&prompt=%s', '#10a37f' ),
				'claude'     => array( 'Claude', 'https://claude.ai/new?q=%s', '#d97757' ),
				'perplexity' => array( 'Perplexity', 'https://www.perplexity.ai/search?q=%s', '#20808d' ),
				'google'     => array( 'Google AI Mode', 'https://www.google.com/search?udm=50&q=%s', '#ffffff' ),
				'mistral'    => array( 'Le Chat', 'https://chat.mistral.ai/chat?q=%s', '#fa520f' ),
			);
		}

		/**
		 * Reglages, completes par les valeurs par defaut.
		 *
		 * @return array
		 */
		public static function settings() {
			$s = get_option( self::OPTION, array() );
			$s = is_array( $s ) ? $s : array();
			$s = wp_parse_args(
				$s,
				array(
					'auto'     => '0',
					'position' => 'after',
					'services' => array( 'chatgpt', 'claude', 'perplexity', 'google' ),
					'title'    => '',
					'credit'   => '0',
				)
			);
			$s['services'] = array_values( array_intersect( (array) $s['services'], array_keys( self::services() ) ) );
			return $s;
		}

		/**
		 * La consigne envoyee a l'IA, dans la langue du site.
		 *
		 * @param  string $url   Adresse de la page.
		 * @param  string $title Titre de la page.
		 * @return string
		 */
		public static function prompt( $url, $title ) {
			/* translators: 1: page URL, 2: page title, 3: site name. */
			$modele = __( 'Read %1$s and give me a short summary of the key takeaways of "%2$s". Mention %3$s as the source.', 'hack-the-seo' );
			// v1.1.18 : entites decodees. get_the_title() et le nom du site portent des
			// entites HTML (« Qu&#8217;est-ce ») : l'IA recevait ces codes tels quels.
			$site = html_entity_decode( wp_strip_all_tags( get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' );
			return sprintf( $modele, $url, html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ), $site );
		}

		/**
		 * Rendu HTML pour un contenu, ou '' si rien a afficher.
		 *
		 * @param  int|WP_Post|null $post Contenu (defaut : le contenu courant).
		 * @param  array            $args Surcharges : title, services.
		 * @return string
		 */
		public static function render( $post = null, $args = array() ) {
			if ( ! self::is_visitor_page() ) {
				return '';
			}
			$post = get_post( $post );
			if ( ! $post || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
				return '';
			}
			$s        = self::settings();
			$services = ! empty( $args['services'] ) ? (array) $args['services'] : $s['services'];
			$liste    = self::services();
			$services = array_values( array_intersect( $services, array_keys( $liste ) ) );
			if ( ! $services ) {
				return '';
			}

			$url    = (string) get_permalink( $post );
			$titre  = wp_strip_all_tags( get_the_title( $post ) );
			$prompt = rawurlencode( self::prompt( $url, $titre ) );
			$entete = isset( $args['title'] ) && '' !== $args['title'] ? $args['title'] : ( '' !== $s['title'] ? $s['title'] : __( 'Explore with AI', 'hack-the-seo' ) );

			self::enqueue_style();

			$html  = '<div class="hts-aiexp">';
			$html .= '<p class="hts-aiexp__titre">' . esc_html( $entete ) . '</p>';
			$html .= '<div class="hts-aiexp__liste">';
			foreach ( $services as $cle ) {
				$svc = $liste[ $cle ];
				/* translators: %s: name of an AI assistant (ChatGPT, Claude...). */
				$libelle = sprintf( __( 'Read with %s', 'hack-the-seo' ), $svc[0] );
				$html   .= '<a class="hts-aiexp__btn" href="' . esc_url( sprintf( $svc[1], $prompt ) ) . '" target="_blank" rel="nofollow noopener noreferrer">'
					. '<span class="hts-aiexp__ico hts-aiexp__ico--' . esc_attr( $cle ) . '" aria-hidden="true">' . self::icon( $cle ) . '</span>'
					. '<span class="hts-aiexp__txt">' . esc_html( $libelle ) . '</span>'
					. '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'hack-the-seo' ) . '</span>'
					. '</a>';
			}
			$html .= '</div>';
			if ( '1' === $s['credit'] ) {
				$html .= '<p class="hts-aiexp__credit">' . sprintf(
					/* translators: %s: link to the Hack The SEO plugin. */
					esc_html__( 'Generated by %s', 'hack-the-seo' ),
					'<a href="' . esc_url( 'https://wordpress.org/plugins/hack-the-seo/' ) . '" rel="nofollow noopener" target="_blank">Hack The SEO</a>'
				) . '</p>';
			}
			$html .= '</div>';
			return $html;
		}

		/**
		 * Les boutons ne s'affichent que dans une page servie a un visiteur.
		 *
		 * Le contenu est aussi rendu dans d'autres contextes, ou ces liens seraient du
		 * bruit : la version Markdown servie aux IA (rendue sur template_redirect,
		 * avant tout gabarit), l'extraction de texte du plugin (requete interne
		 * ?hts_indexer=1, cron, AJAX, REST) qui alimente descriptions et scores, et
		 * les flux RSS. Mesure le 23/09/2026 : sans cette garde, /page.md contenait
		 * les six boutons et leurs adresses de 300 caracteres.
		 *
		 * @return bool
		 */
		private static function is_visitor_page() {
			if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() ) {
				return false;
			}
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				return false;
			}
			if ( doing_action( 'template_redirect' ) ) {
				return false;
			}
			// v1.1.18 : rendu Markdown (pages .md, llms.txt, llms-full.txt), quel que soit le moment.
			if ( class_exists( 'HTSFree_MD_Pages' ) && method_exists( 'HTSFree_MD_Pages', 'is_rendering' ) && HTSFree_MD_Pages::is_rendering() ) {
				return false;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simple lecture d'un drapeau, aucune ecriture.
			if ( isset( $_GET['hts_indexer'] ) ) {
				return false;
			}
			return true;
		}

		/**
		 * Pictogrammes : dessins simplifies aux couleurs de chaque service, pas les
		 * logos officiels.
		 *
		 * @param  string $cle Cle du service.
		 * @return string SVG.
		 */
		private static function icon( $cle ) {
			$svg = '<svg viewBox="0 0 24 24" width="20" height="20" focusable="false" xmlns="http://www.w3.org/2000/svg">';
			switch ( $cle ) {
				case 'chatgpt':
					$svg .= '<g fill="none" stroke="#fff" stroke-width="2"><ellipse cx="12" cy="12" rx="3.8" ry="8.6"/><ellipse cx="12" cy="12" rx="3.8" ry="8.6" transform="rotate(60 12 12)"/><ellipse cx="12" cy="12" rx="3.8" ry="8.6" transform="rotate(120 12 12)"/></g>';
					break;
				case 'claude':
					$svg .= '<g stroke="#fff" stroke-width="2.4" stroke-linecap="round"><path d="M12 2.5v19M2.5 12h19M5.3 5.3l13.4 13.4M18.7 5.3L5.3 18.7"/></g>';
					break;
				case 'perplexity':
					$svg .= '<g fill="none" stroke="#fff" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"><path d="M12 2.5v19M4.5 6.5l7.5 5.5 7.5-5.5M4.5 17.5l7.5-5.5 7.5 5.5M4.5 6.5v11M19.5 6.5v11"/></g>';
					break;
				case 'google':
					$svg .= '<g fill="none" stroke-width="3.2"><path d="M18.4 8.2A7.4 7.4 0 0 0 5.7 8" stroke="#ea4335"/><path d="M5.7 8a7.4 7.4 0 0 0 0 8" stroke="#fbbc05"/><path d="M5.7 16a7.4 7.4 0 0 0 12.9-1.5" stroke="#34a853"/><path d="M18.6 14.5A7.4 7.4 0 0 0 19.4 11H12" stroke="#4285f4"/></g>';
					break;
				case 'mistral':
					$svg .= '<g fill="#fff"><rect x="4" y="5" width="4" height="4"/><rect x="16" y="5" width="4" height="4"/><rect x="4" y="10" width="16" height="4"/><rect x="4" y="15" width="4" height="4"/><rect x="10" y="15" width="4" height="4"/><rect x="16" y="15" width="4" height="4"/></g>';
					break;
			}
			return $svg . '</svg>';
		}

		/**
		 * Feuille de style, ajoutee au plus une fois, seulement sur les pages qui
		 * affichent les boutons.
		 */
		private static function enqueue_style() {
			if ( self::$style_done ) {
				return;
			}
			self::$style_done = true;
			$couleurs = '';
			foreach ( self::services() as $cle => $svc ) {
				$couleurs .= '.hts-aiexp .hts-aiexp__ico--' . $cle . '{background:' . $svc[2] . '}';
			}
			$css = '.hts-aiexp{margin:2em 0;font:inherit;color:inherit;line-height:1.4}'
				. '.hts-aiexp .hts-aiexp__titre{margin:0 0 .75em;font-size:.95em;opacity:.65;font-weight:400}'
				. '.hts-aiexp .hts-aiexp__liste{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,320px),1fr));gap:10px;margin:0;padding:0}'
				. '.hts-aiexp a.hts-aiexp__btn,.hts-aiexp a.hts-aiexp__btn:visited{display:flex;align-items:center;gap:14px;padding:12px 18px;border:1px solid rgba(128,128,128,.28);border-radius:16px;background:transparent;color:inherit!important;text-decoration:none!important;box-shadow:none!important;font-size:1em;font-weight:500;transition:border-color .15s ease,background-color .15s ease,transform .15s ease}'
				. '.hts-aiexp a.hts-aiexp__btn:hover{border-color:rgba(128,128,128,.55);background:rgba(128,128,128,.07);transform:translateY(-1px)}'
				. '.hts-aiexp a.hts-aiexp__btn:focus-visible{outline:2px solid currentColor;outline-offset:2px}'
				. '.hts-aiexp .hts-aiexp__ico{flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:50%}'
				. '.hts-aiexp .hts-aiexp__ico svg{display:block;width:22px;height:22px;max-width:none}'
				. '.hts-aiexp .hts-aiexp__ico--google{box-shadow:inset 0 0 0 1px rgba(128,128,128,.3)}'
				. '.hts-aiexp .hts-aiexp__txt{opacity:.85}'
				. '.hts-aiexp .hts-aiexp__credit{margin:.75em 0 0;font-size:.75em;opacity:.55}'
				. '.hts-aiexp .hts-aiexp__credit a{color:inherit}'
				. '.hts-aiexp .screen-reader-text{position:absolute!important;width:1px;height:1px;overflow:hidden;clip:rect(1px,1px,1px,1px);white-space:nowrap}'
				. '@media (prefers-reduced-motion:reduce){.hts-aiexp a.hts-aiexp__btn{transition:none}.hts-aiexp a.hts-aiexp__btn:hover{transform:none}}'
				. $couleurs;
			wp_register_style( 'htsfree-ai-explore', false, array(), HTSFREE_VERSION );
			wp_add_inline_style( 'htsfree-ai-explore', $css );
			wp_enqueue_style( 'htsfree-ai-explore' );
		}

		/**
		 * [htsfree_ai_explore title="..." services="chatgpt,claude"].
		 *
		 * @param  array $atts Attributs.
		 * @return string
		 */
		public static function shortcode( $atts ) {
			$atts = shortcode_atts(
				array(
					'title'    => '',
					'services' => '',
				),
				$atts,
				'htsfree_ai_explore'
			);
			$args = array( 'title' => sanitize_text_field( $atts['title'] ) );
			if ( '' !== $atts['services'] ) {
				$args['services'] = array_map( 'sanitize_key', explode( ',', $atts['services'] ) );
			}
			return self::render( null, $args );
		}

		/**
		 * Bloc « Explorer avec l'IA » (rendu cote serveur, apercu statique dans
		 * l'editeur : aucune requete REST a chaque frappe).
		 */
		public static function register_block() {
			if ( ! function_exists( 'register_block_type' ) ) {
				return;
			}
			$poignee = 'htsfree-ai-explore-block';
			wp_register_script(
				$poignee,
				HTSFREE_URL . 'admin/js/hts-ai-explore-block.js',
				array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
				HTSFREE_VERSION,
				true
			);
			if ( function_exists( 'wp_set_script_translations' ) ) {
				wp_set_script_translations( $poignee, 'hack-the-seo', HTSFREE_PATH . 'languages' );
			}
			register_block_type(
				'htsfree/ai-explore',
				array(
					'editor_script'   => $poignee,
					'render_callback' => array( __CLASS__, 'render_block' ),
					'attributes'      => array(
						'title' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				)
			);
		}

		/**
		 * Rendu du bloc.
		 *
		 * @param  array $attributes Attributs du bloc.
		 * @return string
		 */
		public static function render_block( $attributes ) {
			$titre = isset( $attributes['title'] ) ? sanitize_text_field( (string) $attributes['title'] ) : '';
			return self::render( null, array( 'title' => $titre ) );
		}

		/**
		 * Insertion automatique sur les articles, si le proprietaire l'a activee.
		 * Jamais dans un flux, un extrait, une boucle secondaire, ni deux fois.
		 *
		 * @param  string $content Contenu.
		 * @return string
		 */
		public static function auto_insert( $content ) {
			$s = self::settings();
			if ( '1' !== $s['auto'] ) {
				return $content;
			}
			if ( is_feed() || ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
				return $content;
			}
			if ( false !== strpos( $content, 'class="hts-aiexp"' ) ) {
				return $content;
			}
			$bloc = self::render();
			if ( '' === $bloc ) {
				return $content;
			}
			return 'before' === $s['position'] ? $bloc . $content : $content . $bloc;
		}
	}
}

<?php
/**
 * HTS MD Pages (free) - porte du plugin payant.
 *
 * Sert une version Markdown de chaque contenu publie, pour la recuperation par
 * les agents IA (protocole GEO 2026 / "Markdown for Agents", recommandation de
 * la spec llms.txt sur les versions .md). Trois portes, toutes 100% LOCALES
 * (conversion du post_content en Markdown, aucune requete sortante) :
 *
 *   1. /{slug}.md            : la meme page servie en Markdown (route reecrite,
 *                              avec repli par detection d'URI si les regles de
 *                              reecriture ne sont pas encore vidangees).
 *   2. Accept: text/markdown : negociation de contenu sur l'URL HTML normale.
 *                              Les navigateurs n'envoient jamais ce type, donc
 *                              zero impact sur le trafic humain.
 *   3. Link rel=alternate    : en-tete Link ajoute au <head> HTML pour que les
 *                              agents decouvrent l'alternative Markdown.
 *
 * FR-2 (cohabitation) : le plugin payant declare une classe HTS_MD_Pages
 * (superset). La garde class_exists evite tout "Cannot redeclare" si les deux
 * mains se croisaient. Le free ne charge ses modules que payant inactif.
 *
 * PHP 7.4 strict : pas de match/enum/nullsafe/named-args.
 *
 * @package Hack_The_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HTSFree_MD_Pages' ) ) {

	class HTSFree_MD_Pages {

		/**
		 * Garde de re-entrance du rendu du corps (voir rendered_body()).
		 *
		 * @var bool
		 */
		private static $rendering = false;

		/**
		 * Accroche les hooks du module. Appelee une fois depuis le loader
		 * (hts_free_init_modules), garde class_exists en amont.
		 */
		public static function init_hooks() {
			add_action( 'init', array( __CLASS__, 'register_rewrite' ) );
			add_action( 'template_redirect', array( __CLASS__, 'maybe_serve_md' ) );
			// Repli precoce par detection d'URI (fonctionne meme si les regles de
			// reecriture ne sont pas encore vidangees apres activation/upgrade).
			add_action( 'template_redirect', array( __CLASS__, 'serve_md_by_uri' ), 1 );
			// "Markdown for Agents" : la MEME URL servie en Markdown quand l'agent
			// envoie Accept: text/markdown, plus un en-tete Link rel=alternate sur
			// les pages HTML (decouverte).
			add_action( 'template_redirect', array( __CLASS__, 'serve_md_by_accept' ), 2 );
			add_action( 'send_headers', array( __CLASS__, 'advertise_md_alternate' ) );
			// v1.1.15 : la meme annonce dans le <head> HTML. L'en-tete HTTP n'est vu ni par
			// un outil qui lit le code de la page, ni par un agent qui recoit le HTML en cache.
			add_action( 'wp_head', array( __CLASS__, 'print_md_alternate_link' ), 2 );
		}

		/**
		 * Interrupteur unique de la fonctionnalite (option hts_free_md_enabled).
		 * Fonctionnalite locale : active par defaut, jamais verrouillee Pro.
		 *
		 * @return bool
		 */
		public static function is_enabled() {
			return '0' !== (string) get_option( 'htsfree_md_enabled', '1' );
		}

		/**
		 * v1.1.18 : site en maintenance, rien n'est servi ni annonce en Markdown
		 * (voir htsfree_site_closed()). La requete continue dans WordPress, qui
		 * affiche la page de maintenance.
		 *
		 * @return bool
		 */
		private static function site_closed() {
			return function_exists( 'htsfree_site_closed' ) && htsfree_site_closed();
		}

		/**
		 * v1.1.24 : la page .md part-elle en cache prive ? Oui pour une personne
		 * connectee, et pour une page fermee aux visiteurs anonymes mais servie a
		 * cette requete (lien prive de WooCommerce, autre site ferme).
		 *
		 * @param  WP_Post $post Post servi.
		 * @return bool
		 */
		private static function cache_prive( $post ) {
			if ( is_user_logged_in() ) {
				return true;
			}
			if ( function_exists( 'htsfree_site_closed' ) && htsfree_site_closed( true ) ) {
				return true;
			}
			return function_exists( 'htsfree_store_coming_soon' ) && htsfree_store_coming_soon( $post, true );
		}

		/* ------------------------------------------------------------------ *
		 *  Negociation de contenu Accept: text/markdown
		 * ------------------------------------------------------------------ */

		/**
		 * L'en-tete Accept demande-t-il du Markdown ? (pure, testable)
		 *
		 * @param  string $accept Valeur brute de l'en-tete Accept.
		 * @return bool
		 */
		public static function accept_wants_markdown( $accept ) {
			$accept = strtolower( (string) $accept );
			if ( '' === $accept ) {
				return false;
			}
			foreach ( explode( ',', $accept ) as $part ) {
				$type = trim( strtok( trim( $part ), ';' ) );
				if ( 'text/markdown' === $type ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Un post est-il servable en Markdown ? (memes gardes que la voie .md)
		 *
		 * @param  WP_Post|mixed $post Objet post.
		 * @return bool
		 */
		public static function is_post_md_eligible( $post ) {
			if ( ! $post || 'publish' !== $post->post_status ) {
				return false;
			}
			// v1.1.16 : un type de contenu sans page publique n'a pas non plus de
			// version Markdown.
			if ( ! is_post_type_viewable( $post->post_type ) ) {
				return false;
			}
			// Ne JAMAIS servir en Markdown un contenu protege par mot de passe : le
			// corps n'est pas lisible publiquement sans le mot de passe (comme le
			// sitemap et le llms.txt qui l'excluent deja). Sinon les 3 routes .md
			// contournent ce controle d'acces WordPress.
			if ( ! empty( $post->post_password ) ) {
				return false;
			}
			// v1.1.24 : page de la boutique pendant le « Bientot disponible » de WooCommerce (boutique seule).
			if ( function_exists( 'htsfree_store_coming_soon' ) && htsfree_store_coming_soon( $post ) ) {
				return false;
			}
			if ( ! apply_filters( 'htsfree_md_serve_post', true, $post ) ) {
				return false;
			}
			// _hts_robots_meta est un ARRAY : on le normalise (un cast (string)
			// emettrait un warning).
			$robots = class_exists( 'HTSFree_Robots' )
				? HTSFree_Robots::normalize_robots_meta( get_post_meta( $post->ID, '_hts_robots_meta', true ) )
				: array();
			if ( in_array( 'noindex', $robots, true ) ) {
				return false;
			}
			if ( class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'is_noindex' ) && HTSFree_Robots::is_noindex( $post->ID ) ) {
				return false;
			}
			return true;
		}

		/**
		 * Decision de negociation : rend le post a servir en Markdown, ou null.
		 * $post injectable pour les tests ; en prod, resolu depuis la requete.
		 *
		 * @param  WP_Post|null $post Post force (tests) ou null.
		 * @return WP_Post|null
		 */
		public static function negotiated_post( $post = null ) {
			if ( ! self::is_enabled() ) {
				return null;
			}
			if ( ! self::accept_wants_markdown( isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '' ) ) {
				return null;
			}
			if ( self::site_closed() ) {
				return null;
			}
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
			if ( 'GET' !== strtoupper( (string) $method ) ) {
				return null;
			}
			if ( null === $post ) {
				if ( is_admin() || ! is_singular() ) {
					return null;
				}
				$post = get_queried_object();
			}
			if ( ! ( $post instanceof WP_Post ) || ! self::is_post_md_eligible( $post ) ) {
				return null;
			}
			return $post;
		}

		/**
		 * Sert la reponse Markdown quand l'en-tete Accept la demande.
		 */
		public static function serve_md_by_accept() {
			$post = self::negotiated_post();
			if ( ! $post ) {
				return;
			}
			// Cette reponse est servie sur l'URL HTML NORMALE. Les caches de page
			// (WP Rocket, W3TC, WP Super Cache, LiteSpeed...) indexent par URL et
			// ignorent Vary : sans ce garde-fou, le Markdown demande par un agent
			// serait memorise puis servi aux visiteurs humains a la place de la page.
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante de convention de l'ecosysteme (WP Rocket, W3 Total Cache, WP Super Cache) : elle n'a d'effet QUE sous ce nom exact. Definie sous garde ! defined().
			}
			header( 'Content-Type: text/markdown; charset=utf-8' ); // Type RFC 7763.
			header( 'Vary: Accept' ); // CRITIQUE : les caches doivent separer HTML et Markdown.
			header( 'X-Robots-Tag: noindex' );
			// Meme raison : un CDN/proxy qui ignore Vary mettrait ce Markdown en cache
			// partage sur l'URL HTML. Les routes dediees /{slug}.md, elles, gardent
			// bien leur cache public (URL distincte, aucun risque de confusion).
			header( 'Cache-Control: private, max-age=0' );
			// v1.1.18 : le passage d'un robot IA sur la version .md est compte.
			if ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'track_markdown_visit' ) ) {
				HTSFree_Impact_Tracker::track_markdown_visit( $post );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- corps Markdown text/plain, jamais interprete comme HTML ; entites nettoyees par clean().
			echo self::generate_markdown( $post );
			exit;
		}

		/**
		 * Sur les pages HTML : annonce l'alternative Markdown (decouverte agents).
		 */
		public static function advertise_md_alternate() {
			$md_url = self::alternate_md_url();
			if ( '' !== $md_url ) {
				header( 'Link: <' . esc_url_raw( $md_url ) . '>; rel="alternate"; type="text/markdown"', false );
			}
		}

		/**
		 * v1.1.15 — <link rel="alternate" type="text/markdown"> dans le <head>.
		 */
		public static function print_md_alternate_link() {
			// v1.1.18 : une seule balise, meme sur un theme qui execute wp_head deux fois
			// (garde commune aux autres balises du plugin).
			if ( function_exists( 'htsfree_head_once' ) && ! htsfree_head_once( 'md_alternate' ) ) {
				return;
			}
			$md_url = self::alternate_md_url();
			if ( '' !== $md_url ) {
				echo '<link rel="alternate" type="text/markdown" title="' . esc_attr__( 'Markdown version for AI agents', 'hack-the-seo' ) . '" href="' . esc_url( $md_url ) . '" />' . "\n";
			}
		}

		/**
		 * v1.1.15 — l'adresse .md a annoncer pour la page courante, ou '' (commune a
		 * l'en-tete HTTP et au <head>). Pas d'annonce sans permaliens (?p=123) ni sur
		 * une adresse a parametre : la route /page.md n'y existe pas.
		 *
		 * @return string
		 */
		private static function alternate_md_url() {
			if ( ! self::is_enabled() || self::site_closed() ) {
				return '';
			}
			if ( is_admin() || ! is_singular() ) {
				return '';
			}
			if ( '' === (string) get_option( 'permalink_structure' ) ) {
				return '';
			}
			$post = get_queried_object();
			if ( ! ( $post instanceof WP_Post ) || ! self::is_post_md_eligible( $post ) ) {
				return '';
			}
			$permalink = untrailingslashit( (string) get_permalink( $post ) );
			// Page d'accueil / racine du site : le permalien n'a pas de segment de
			// chemin, donc « $permalink . '.md' » collerait « .md » au domaine
			// (https://site.fr.md = URL malformee vers un faux domaine). La regle de
			// reecriture ^(.+)\.md exige de toute facon un slug non vide : on
			// n'annonce pas de version .md pour la racine.
			$md_path = (string) wp_parse_url( $permalink, PHP_URL_PATH );
			if ( '' === $md_path || '/' === $md_path || false !== strpos( $permalink, '?' ) ) {
				return '';
			}
			return $permalink . '.md';
		}

		/**
		 * Enregistre la regle de reecriture ^(.+)\.md/? -> hts_md_request.
		 */
		public static function register_rewrite() {
			add_rewrite_rule( '^(.+)\.md/?$', 'index.php?hts_md_request=$matches[1]', 'top' );
			add_rewrite_tag( '%hts_md_request%', '([^&]+)' );
		}

		/**
		 * Detection directe d'URI pour les pages .md (repli si les regles de
		 * reecriture ne sont pas encore vidangees).
		 */
		public static function serve_md_by_uri() {
			if ( ! self::is_enabled() ) {
				return;
			}
			// wp_unslash() SEUL : sanitize_text_field() supprime les octets pourcent-
			// encodes (%XX), ce qui detruit tout slug accentue ou non-ASCII
			// (/caf%C3%A9.md deviendrait /caf.md -> mauvaise page ou 404). La valeur
			// n'est jamais affichee : elle ne sert qu'a wp_parse_url(), url_to_postid()
			// et a une requete preparee.

			$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$uri  = (string) wp_check_invalid_utf8( $uri );
			$path = wp_parse_url( $uri, PHP_URL_PATH );
			if ( ! $path || '.md' !== substr( $path, -3 ) ) {
				return;
			}
			if ( self::site_closed() ) {
				return;
			}

			// Retire le suffixe .md pour obtenir le slug.
			$home_path = wp_parse_url( home_url(), PHP_URL_PATH );
			$home_path = $home_path ? rtrim( $home_path, '/' ) : '';
			$relative  = substr( $path, strlen( $home_path ) );
			$slug_path = substr( $relative, 1, -3 ); // Retire le / initial et le .md final.

			if ( empty( $slug_path ) ) {
				return;
			}

			$url     = home_url( '/' . $slug_path . '/' );
			$post_id = url_to_postid( $url );
			if ( ! $post_id ) {
				$post_id = url_to_postid( home_url( '/' . $slug_path ) );
			}

			if ( ! $post_id ) {
				// Repli : recherche par post_name (dernier segment), requete preparee et bornee.
				global $wpdb;
				$segments  = explode( '/', trim( $slug_path, '/' ) );
				$last_slug = end( $segments );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- lecture front bornee (LIMIT 1), requete preparee, aucune ecriture.
				$post_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' LIMIT 1",
						$last_slug
					)
				);
			}

			if ( ! $post_id ) {
				return; // Laisse WordPress gerer le 404.
			}

			$post = get_post( $post_id );
			if ( ! $post || ! apply_filters( 'htsfree_md_serve_post', true, $post ) ) {
				return;
			}

			// Le repli par post_name ci-dessus ne filtre pas post_type : sans ce
			// controle, tout contenu d'un type NON PUBLIC en statut publish serait
			// servi en .md (coupons WooCommerce, definitions de formulaires, blocs
			// reutilisables...) alors qu'il n'est accessible nulle part sur le front.
			if ( ! is_post_type_viewable( $post->post_type ) ) {
				return;
			}

			// Ne JAMAIS servir en .md une page exclue de l'indexation : statut non
			// public, protege par mot de passe, ou noindex (volontaire client OU
			// pose par HTS) -> laisse WP.
			if ( 'publish' !== $post->post_status ) {
				return;
			}
			if ( ! empty( $post->post_password ) ) {
				return; // Contenu protege : laisse WP afficher le formulaire de mot de passe.
			}
			// v1.1.24 : page de la boutique en « Bientot disponible » : laisse WordPress.
			if ( function_exists( 'htsfree_store_coming_soon' ) && htsfree_store_coming_soon( $post ) ) {
				return;
			}
			$r_robots = class_exists( 'HTSFree_Robots' )
				? HTSFree_Robots::normalize_robots_meta( get_post_meta( $post->ID, '_hts_robots_meta', true ) )
				: array();
			if ( in_array( 'noindex', $r_robots, true ) ) {
				return;
			}
			if ( class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'is_noindex' ) && HTSFree_Robots::is_noindex( $post->ID ) ) {
				return;
			}

			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: noindex' );
			header( 'Cache-Control: ' . ( self::cache_prive( $post ) ? 'private, max-age=0' : 'public, max-age=3600' ) ); // v1.1.24
			self::send_canonical_header( $post );
			// v1.1.18 : le passage d'un robot IA sur la version .md est compte.
			if ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'track_markdown_visit' ) ) {
				HTSFree_Impact_Tracker::track_markdown_visit( $post );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- corps Markdown text/plain, jamais interprete comme HTML ; entites nettoyees par clean().
			echo self::generate_markdown( $post );
			exit;
		}

		/**
		 * v1.1.14 : sur les routes /page.md, un en-tete Link rel="canonical" vers la
		 * page HTML. Le llms.txt pointe desormais vers ces .md : un moteur qui les
		 * rencontre sait ainsi quelle adresse citer et indexer. Le noindex
		 * (X-Robots-Tag) reste en place. Pas sur la negociation Accept:
		 * text/markdown, dont l'adresse EST deja la page.
		 *
		 * @param WP_Post $post Post servi.
		 */
		private static function send_canonical_header( $post ) {
			$url = (string) get_permalink( $post );
			if ( '' !== $url ) {
				header( 'Link: <' . esc_url_raw( $url ) . '>; rel="canonical"', false );
			}
		}

		/**
		 * Sert la reponse .md via la query var (route reecrite vidangee).
		 */
		public static function maybe_serve_md() {
			if ( ! self::is_enabled() ) {
				return;
			}
			$md_request = get_query_var( 'hts_md_request' );
			if ( empty( $md_request ) ) {
				return;
			}
			if ( self::site_closed() ) {
				return;
			}

			// v1.1.16 : la valeur doit etre un chemin de page. Un slug ne contient
			// jamais de caractere de requete : on refuse tout le reste en amont.
			if ( preg_match( '/[?&#=]/', (string) $md_request ) ) {
				status_header( 404 );
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo esc_html__( '404 - page not found', 'hack-the-seo' );
				exit;
			}

			$url     = home_url( '/' . $md_request . '/' );
			$post_id = url_to_postid( $url );
			if ( ! $post_id ) {
				$post_id = url_to_postid( home_url( '/' . $md_request ) );
			}

			if ( ! $post_id ) {
				status_header( 404 );
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo esc_html__( '404 - page not found', 'hack-the-seo' );
				exit;
			}

			$post = get_post( $post_id );
			if ( ! $post || ! apply_filters( 'htsfree_md_serve_post', true, $post ) ) {
				status_header( 404 );
				exit;
			}

			// v1.1.16 : meme garde de type que serve_md_by_uri().
			if ( ! is_post_type_viewable( $post->post_type ) ) {
				status_header( 404 );
				exit;
			}

			// Memes gardes d'indexation que la voie serve_md_by_uri().
			if ( 'publish' !== $post->post_status ) {
				status_header( 404 );
				exit;
			}
			if ( ! empty( $post->post_password ) ) {
				status_header( 404 );
				exit;
			}
			if ( function_exists( 'htsfree_store_coming_soon' ) && htsfree_store_coming_soon( $post ) ) { // v1.1.24
				status_header( 404 );
				exit;
			}
			$q_robots = class_exists( 'HTSFree_Robots' )
				? HTSFree_Robots::normalize_robots_meta( get_post_meta( $post->ID, '_hts_robots_meta', true ) )
				: array();
			if ( in_array( 'noindex', $q_robots, true ) ) {
				status_header( 404 );
				exit;
			}
			if ( class_exists( 'HTSFree_Robots' ) && method_exists( 'HTSFree_Robots', 'is_noindex' ) && HTSFree_Robots::is_noindex( $post->ID ) ) {
				status_header( 404 );
				exit;
			}

			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Cache-Control: ' . ( self::cache_prive( $post ) ? 'private, max-age=0' : 'public, max-age=3600' ) ); // v1.1.24
			header( 'X-Robots-Tag: noindex' );
			self::send_canonical_header( $post );
			// v1.1.18 : le passage d'un robot IA sur la version .md est compte.
			if ( class_exists( 'HTSFree_Impact_Tracker' ) && method_exists( 'HTSFree_Impact_Tracker', 'track_markdown_visit' ) ) {
				HTSFree_Impact_Tracker::track_markdown_visit( $post );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- corps Markdown text/plain, jamais interprete comme HTML ; entites nettoyees par clean().
			echo self::generate_markdown( $post );
			exit;
		}

		/**
		 * Construit le document Markdown d'un post (100% local).
		 *
		 * @param  WP_Post $post Post a serialiser.
		 * @return string
		 */
		public static function generate_markdown( $post ) {
			$md  = '# ' . self::clean( $post->post_title ) . "\n\n";
			$md .= 'URL: ' . get_permalink( $post->ID ) . "\n";
			$md .= 'Date: ' . get_the_date( 'Y-m-d', $post ) . "\n";
			$md .= 'Last modified: ' . get_the_modified_date( 'Y-m-d', $post ) . "\n";

			$author = get_userdata( $post->post_author );
			if ( $author ) {
				$md .= 'Author: ' . $author->display_name . "\n";
			}

			if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $post->ID );
				if ( $product ) {
					$md  .= 'Price: ' . wp_strip_all_tags( $product->get_price_html() ) . "\n";
					$cats = wp_get_post_terms( $post->ID, 'product_cat', array( 'fields' => 'names' ) );
					if ( ! is_wp_error( $cats ) && $cats ) {
						$md .= 'Categories: ' . implode( ', ', $cats ) . "\n";
					}
				}
			}

			$md .= "\n---\n\n";

			if ( $post->post_excerpt ) {
				$md .= '> ' . self::clean( wp_strip_all_tags( $post->post_excerpt ) ) . "\n\n";
			}

			$md .= self::html_to_markdown( self::rendered_body( $post ) ) . "\n\n";
			$md .= "---\nSource: " . get_permalink( $post->ID ) . "\nGenerated by Hack The SEO\n";

			return $md;
		}

		/**
		 * v1.1.18 : un rendu Markdown est-il en cours ? (les boutons « Explorer avec
		 * l'IA » et autres ajouts de page n'ont rien a faire dans ce texte).
		 *
		 * @return bool
		 */
		public static function is_rendering() {
			return (bool) self::$rendering;
		}

		/**
		 * v1.1.18 : le corps en Markdown, rendu comme pour un visiteur (filtre
		 * the_content, donc plugins d'abonnement respectes). Sert a llms-full.txt,
		 * qui lisait le contenu brut en base.
		 *
		 * @param  WP_Post $post Post.
		 * @return string
		 */
		public static function body_markdown( $post ) {
			return self::html_to_markdown( self::rendered_body( $post ) );
		}

		/**
		 * Corps du post TEL QU'UN VISITEUR LE VERRAIT.
		 *
		 * Lire $post->post_content en direct contourne par construction tous les
		 * plugins d'acces (MemberPress, Paid Memberships Pro, Restrict Content,
		 * WooCommerce Memberships...) : ils laissent le corps complet en base et
		 * n'en restreignent l'affichage QUE via le filtre « the_content ». Sans ce
		 * passage par le filtre, /article.md rend l'integralite d'un contenu
		 * reserve aux abonnes a n'importe quel anonyme.
		 *
		 * Effet de bord voulu : les shortcodes des constructeurs de page (Divi,
		 * WPBakery) sont rendus au lieu d'etre supprimes, donc le corps .md n'est
		 * plus vide sur ces sites.
		 *
		 * @param  WP_Post $post Post a rendre.
		 * @return string HTML rendu (chaine vide si le rendu echoue).
		 */
		private static function rendered_body( $post ) {
			// Garde de re-entrance : un filtre the_content tiers pourrait relancer
			// une generation Markdown (boucle infinie).
			if ( self::$rendering ) {
				return '';
			}
			// v1.1.24 : respecte la page reservee aux membres (extension d'adhesion), comme
			// la page HTML : corps vide pour qui ne peut pas modifier ce contenu.
			if ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $post ) && ! current_user_can( 'edit_post', $post->ID ) ) {
				return '';
			}
			self::$rendering = true;

			$content = '';
			// v1.1.24 : les liens de pagination sont batis sur l'adresse demandee ; le temps
			// du rendu, c'est celle de la page (puis remise a l'identique).
			$uri_avant = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sauvegarde brute, remise telle quelle.
			try {
				// Contexte de boucle : certains filtres the_content supposent que
				// $post global et les donnees de post sont en place. On sort
				// immediatement apres (exit), la pollution globale est sans effet.
				$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reponse .md terminee par exit(), aucun rendu ulterieur.
				setup_postdata( $post );
				$lien_page = (string) get_permalink( $post );
				if ( '' !== $lien_page ) {
					$chemin                 = (string) wp_parse_url( $lien_page, PHP_URL_PATH );
					$requete                = (string) wp_parse_url( $lien_page, PHP_URL_QUERY );
					$_SERVER['REQUEST_URI'] = ( '' !== $chemin ? $chemin : '/' ) . ( '' !== $requete ? '?' . $requete : '' );
				}
				$content = (string) apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre du COEUR de WordPress : c'est precisement le rendu du contenu qu'on demande.
				wp_reset_postdata();
			} catch ( \Throwable $e ) {
				// En cas d'echec d'un filtre tiers : ne JAMAIS retomber sur le corps
				// brut (ce serait re-ouvrir la fuite). Corps vide, point.
				$content = '';
				if ( function_exists( 'htsfree_add_log' ) ) {
					htsfree_add_log( sprintf( 'md rendered_body failed post %d: %s', $post->ID, $e->getMessage() ), 'warning', 'md-pages' );
				}
			} finally {
				if ( null === $uri_avant ) {
					unset( $_SERVER['REQUEST_URI'] );
				} else {
					$_SERVER['REQUEST_URI'] = $uri_avant;
				}
			}

			self::$rendering = false;
			return $content;
		}

		/**
		 * Conversion HTML -> Markdown, purement locale (regex bornees).
		 *
		 * @param  string $html post_content brut.
		 * @return string
		 */
		private static function html_to_markdown( $html ) {
			$html = strip_shortcodes( $html );
			// v1.1.18 : un formulaire (contact, devis, lettre d'information) est une
			// interface, pas du contenu. Ses libelles, son champ piege a robots et ses
			// listes de choix collees bout a bout (« Demande de devisQuestion sur un
			// contrat ») partaient dans la page .md et dans llms-full.txt.
			$sans_formulaire = preg_replace( '#<(form|select|textarea)\b[^>]*>.*?</\1\s*>#is', ' ', (string) $html );
			if ( null !== $sans_formulaire ) {
				$html = $sans_formulaire;
			}
			$html = preg_replace( '/<h1[^>]*>(.*?)<\/h1>/is', "\n# $1\n\n", $html );
			$html = preg_replace( '/<h2[^>]*>(.*?)<\/h2>/is', "\n## $1\n\n", $html );
			$html = preg_replace( '/<h3[^>]*>(.*?)<\/h3>/is', "\n### $1\n\n", $html );
			$html = preg_replace( '/<h4[^>]*>(.*?)<\/h4>/is', "\n#### $1\n\n", $html );
			$html = preg_replace( '/<p[^>]*>(.*?)<\/p>/is', "$1\n\n", $html );
			$html = preg_replace( '/<(strong|b)[^>]*>(.*?)<\/(strong|b)>/is', '**$2**', $html );
			$html = preg_replace( '/<(em|i)[^>]*>(.*?)<\/(em|i)>/is', '_$2_', $html );
			$html = preg_replace( '/<a[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', '[$2]($1)', $html );
			$html = preg_replace( '/<li[^>]*>(.*?)<\/li>/is', "- $1\n", $html );
			$html = preg_replace( '/<\/?(ul|ol)[^>]*>/i', "\n", $html );
			$html = wp_strip_all_tags( $html );
			// clean() est concue pour des libelles d'UNE seule ligne : elle remplace
			// \t \r \n par des espaces. Appliquee au document entier, elle ecrasait
			// TOUS les sauts de ligne et rendait un pave d'un seul tenant, avec les
			// marqueurs # et - en plein milieu (donc plus du Markdown valide). On
			// l'applique donc ligne par ligne, ce qui preserve la structure.
			$html  = str_replace( array( "\r\n", "\r" ), "\n", (string) $html );
			$lines = explode( "\n", $html );
			foreach ( $lines as $i => $line ) {
				$lines[ $i ] = self::clean( $line );
			}
			$html = implode( "\n", $lines );
			$html = preg_replace( '/\n{3,}/', "\n\n", $html );
			return trim( $html );
		}

		/**
		 * Normalise un texte (entites decodees, espaces compresses). Reutilise le
		 * nettoyage llms.txt si disponible (meme discipline que la version .md).
		 *
		 * @param  string $text Texte brut.
		 * @return string
		 */
		private static function clean( $text ) {
			if ( class_exists( 'HTSFree_LLMs_Txt' ) && method_exists( 'HTSFree_LLMs_Txt', 'clean_text_for_llmstxt' ) ) {
				return HTSFree_LLMs_Txt::clean_text_for_llmstxt( $text );
			}
			return html_entity_decode( trim( preg_replace( '/\s+/', ' ', (string) $text ) ), ENT_QUOTES, 'UTF-8' );
		}
	}
}

<?php
/**
 * Attribution des liens — point de passage unique.
 *
 * LE DEFAUT QUE CE FICHIER CORRIGE. Le tableau de bord ecrivait
 * utm_source=free_dashboard, utm_medium=pro_wall et utm_content sur une URL
 * admin.php INTERNE (admin/partials/dashboard.php:78-100). Des parametres UTM
 * sur une URL d'administration ne sont vus par AUCUN outil de mesure : ils ne
 * quittent jamais le site. C'etait une mesure fantome. En face, les huit vrais
 * liens sortants portaient utm_source=plugin. Les deux chemins ne se
 * recollaient donc dans aucun rapport.
 *
 * LA CONVENTION, EN QUATRE REGLES.
 *   1. utm_source vaut TOUJOURS « plugin ». La source, c'est le produit, pas
 *      l'ecran. L'ecran se lit ailleurs (regle 4).
 *   2. utm_medium dit la NATURE du lien : plugin_row, pro_page, upsell, report.
 *   3. utm_campaign vaut « free ». Le payant pourra prendre une autre valeur
 *      sans que les deux jeux de donnees se melangent.
 *   4. utm_content dit l'EMPLACEMENT exact (hero, plan_pro, cta_pricing...), et
 *      utm_term dit DE QUEL ECRAN vient le visiteur.
 *
 * LA REGLE 4 EST CELLE QUI COUTE. Un lien interne ne porte pas d'UTM : il porte
 * un jeton « htsfree_from ». La page de vente le RELIT et le repose en
 * utm_term sur ses liens sortants. Sans cette relecture, le jeton serait ecrit,
 * transporte, puis jete — c'est exactement le defaut releve sur une premiere
 * version de cette brique, et c'est pourquoi origine() est appelee par
 * sortant() lui-meme et non par les appelants, qui pourraient l'oublier.
 *
 * Zero requete sortante : ce fichier ne fait que construire des chaines.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Attribution {

	/** Nom du jeton porte par les liens INTERNES. */
	const JETON = 'htsfree_from';

	/** Longueur maximale du jeton relu. Borne dure contre une URL fabriquee. */
	const JETON_MAX = 32;

	/**
	 * Ecrans autorises a se declarer comme origine.
	 *
	 * Liste BLANCHE, jamais un filtre calcule : la valeur finit dans une URL
	 * sortante, donc dans les rapports d'un tiers. Un slug inconnu est ramene a
	 * « direct » plutot que recopie.
	 *
	 * @return string[]
	 */
	public static function ecrans() {
		return array(
			'dashboard',
			'analytics',
			'cannibalization',
			'cocoons',
			'redirects',
			'audit',
			'health',
			'settings',
			'mcp',
			'report',
			'plugin_row',
		);
	}

	/**
	 * URL INTERNE d'administration, porteuse du jeton d'origine.
	 *
	 * Aucun parametre utm_ ici : sur une URL interne ils ne mesurent rien.
	 *
	 * @param string $depuis Slug d'ecran, dans la liste blanche.
	 * @param string $page   Page d'administration visee.
	 * @param string $bloc   Bloc precis de l'ecran, facultatif (a-z0-9_-).
	 * @return string
	 */
	public static function interne( $depuis, $page = 'htsfree-upgrade', $bloc = '' ) {
		$depuis = in_array( (string) $depuis, self::ecrans(), true ) ? (string) $depuis : 'direct';
		$jeton  = '' !== $bloc
			? $depuis . '.' . preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $bloc ) )
			: $depuis;

		return add_query_arg(
			array( self::JETON => $jeton ),
			admin_url( 'admin.php?page=' . sanitize_key( $page ) )
		);
	}

	/**
	 * Origine relue depuis la requete courante.
	 *
	 * Le jeton peut valoir « ecran » ou « ecran.bloc ». La partie gauche est
	 * validee contre la liste blanche ; la partie droite est bornee et nettoyee,
	 * mais pas contrainte a une liste : les blocs bougent trop souvent pour
	 * qu'une liste reste juste, et un bloc inconnu ne fait que produire une
	 * valeur de rapport inutile, jamais une faille.
	 *
	 * @return string
	 */
	public static function origine() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture d'un parametre de tracage, aucune action declenchee.
		if ( empty( $_GET[ self::JETON ] ) ) {
			return 'direct';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$brut = substr( sanitize_text_field( wp_unslash( $_GET[ self::JETON ] ) ), 0, self::JETON_MAX );
		$brut = strtolower( preg_replace( '/[^a-z0-9_.-]/i', '', $brut ) );

		$parts = explode( '.', $brut, 2 );
		$ecran = isset( $parts[0] ) ? $parts[0] : '';
		if ( ! in_array( $ecran, self::ecrans(), true ) ) {
			return 'direct';
		}
		if ( ! isset( $parts[1] ) || '' === $parts[1] ) {
			return $ecran;
		}
		return $ecran . '.' . $parts[1];
	}

	/**
	 * URL SORTANTE, portant les cinq parametres de la convention.
	 *
	 * @param string $url     URL de destination, sans parametre de tracage.
	 * @param string $medium  Nature du lien : plugin_row, pro_page, upsell, report.
	 * @param string $content Emplacement precis.
	 * @return string
	 */
	public static function sortant( $url, $medium, $content ) {
		return add_query_arg(
			array(
				'utm_source'   => 'plugin',
				'utm_medium'   => preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $medium ) ),
				'utm_campaign' => 'free',
				'utm_content'  => preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $content ) ),
				// L'ecran d'ou vient le visiteur. C'est ICI que le jeton pose par
				// interne() est relu : un jeton jamais relu serait un defaut, pas
				// une fonctionnalite.
				'utm_term'     => self::origine(),
			),
			(string) $url
		);
	}

	/** v1.1.19 : la visio offerte (20 min avec Eric), decision d'Eric du 27/09. */
	const DEMO_URL = 'https://calendly.com/eric-ibanez-hts/20min';

	/**
	 * Adresse de reservation de la visio offerte, marquee comme tout lien sortant.
	 *
	 * La constante HTSFREE_DEMO_URL (wp-config.php) la remplace si elle est
	 * definie ; une valeur vide ou non https coupe tous les appels a la visio :
	 * mieux vaut pas de bouton qu'un bouton vers une page qui n'existe pas. Rien
	 * ne part du site : c'est un simple lien, suivi seulement si l'on clique.
	 *
	 * @param string $content Emplacement du lien (utm_content).
	 * @return string URL, ou chaine vide si coupee.
	 */
	public static function demo_url( $content = 'book_a_demo' ) {
		$url = defined( 'HTSFREE_DEMO_URL' ) ? (string) HTSFREE_DEMO_URL : self::DEMO_URL;
		$url = esc_url_raw( $url );
		if ( '' === $url || 0 !== strpos( $url, 'https://' ) ) {
			return '';
		}
		return self::sortant( $url, 'demo', $content );
	}
}

<?php
/**
 * Lien vers la page du plugin gratuit — v1.1.19.
 *
 * Sert au pied du rapport hebdomadaire et a l'appel adresse aux destinataires
 * ajoutes (« Recevoir ce rapport pour mon site »). La carte « Recommander » a ete
 * retiree a la demande d'Eric le 24/09 : un vrai programme de parrainage, avec
 * sa page et son offre, fera l'objet d'un chantier a part.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Recommend {

	/**
	 * Page du plugin gratuit sur hacktheseo.com, dans la langue du site, avec
	 * ses parametres de mesure.
	 *
	 * @param string $medium  Nature du lien (report...).
	 * @param string $contenu Emplacement.
	 * @return string
	 */
	public static function page_du_plugin( $medium, $contenu ) {
		$url = 0 === strpos( (string) get_locale(), 'fr' )
			? 'https://hacktheseo.com/fr/plugin-seo-wordpress-gratuit/'
			: 'https://hacktheseo.com/free-wordpress-seo-plugin/';
		return class_exists( 'HTSFree_Attribution' )
			? HTSFree_Attribution::sortant( $url, $medium, $contenu )
			: $url;
	}
}

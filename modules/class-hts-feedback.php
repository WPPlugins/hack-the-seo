<?php
/**
 * Feedback par ecran — plugin GRATUIT.
 *
 * LA CONTRAINTE COMMANDE LA CONCEPTION. Le plugin s'engage publiquement sur
 * « exactement neuf sites d'appel wp_remote_ », et il ne collecte rien. Il ne
 * peut donc PAS transmettre un retour d'utilisateur : ni a nous, ni ailleurs.
 * Plutot que de contourner la contrainte, on construit autour d'elle.
 *
 * CE QUE CA FAIT. Un lien discret dans le pied de page de chaque ecran ouvre un
 * composeur. L'utilisateur ecrit, choisit ou non de joindre le resume technique
 * de son installation, copie le tout, et ouvre le forum de support de
 * wordpress.org. C'est LUI qui envoie, en connaissance de cause.
 *
 * TROIS DEFAUTS D'UNE PREMIERE VERSION, evites ici par construction :
 *   1. sanitize_textarea_field() CAVIARDE le texte de l'utilisateur : il applique
 *      wp_strip_all_tags() des qu'un « < » apparait et supprime en boucle toute
 *      sequence %XX. Un retour contenant « ma page /a%20b ne marche pas » en
 *      ressortait mutile. Ici le texte de l'utilisateur ne traverse JAMAIS PHP :
 *      il est compose dans le navigateur et copie dans le presse-papiers. Rien
 *      a nettoyer, donc rien a abimer.
 *   2. Une retention de 30 jours annoncee mais jamais ecrite en base. Ici on
 *      n'ecrit RIEN : ni option, ni transient, ni table. Pas de brouillon, donc
 *      pas de retention a tenir ni de donnee a purger a la desinstallation.
 *   3. Un appel AJAX et un nonce pour rien. Il n'y a aucun aller-retour serveur.
 *
 * Le resume technique est calcule cote PHP et rendu ECHAPPE dans la page : il
 * ne contient que des versions et des etats de modules, jamais l'adresse du
 * site, jamais une cle, jamais une donnee de visiteur.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Feedback {

	/** Forum de support de l'extension, sur wordpress.org. */
	const FORUM = 'https://wordpress.org/support/plugin/hack-the-seo/#new-topic-0';

	/**
	 * Resume technique joignable au message.
	 *
	 * Volontairement pauvre : ce qui aide a reproduire un defaut, et rien de
	 * plus. Pas d'URL de site, pas de nom d'utilisateur, pas de cle.
	 *
	 * @return array<string,string>
	 */
	public static function environnement() {
		$modules = array();
		foreach ( array(
			'meta_tags'      => __( 'Meta tags', 'hack-the-seo' ),
			'schema'         => __( 'Schema', 'hack-the-seo' ),
			'sitemap'        => __( 'Sitemap', 'hack-the-seo' ),
			'redirects'      => __( 'Redirects', 'hack-the-seo' ),
			'breadcrumbs'    => __( 'Breadcrumbs', 'hack-the-seo' ),
			'canonical'      => __( 'Canonical', 'hack-the-seo' ),
			'robots'         => __( 'Robots', 'hack-the-seo' ),
			'toc'            => __( 'Table of contents', 'hack-the-seo' ),
			'impact_tracker' => __( 'AI visit tracking', 'hack-the-seo' ),
		) as $cle => $nom ) {
			// Le defaut n'est PAS '1' pour tout le monde : toc et breadcrumbs
			// sortent eteints. Lire un defaut faux ferait ecrire « actif » a cote
			// d'un module qui ne l'est pas, et enverrait le support sur une
			// fausse piste.
			$defaut = in_array( $cle, array( 'toc', 'breadcrumbs' ), true ) ? '0' : '1';
			if ( '1' === (string) get_option( 'htsfree_module_' . $cle, $defaut ) ) {
				$modules[] = $nom;
			}
		}

		$autres = array();
		foreach ( array(
			'wordpress-seo/wp-seo.php'            => 'Yoast SEO',
			'seo-by-rank-math/rank-math.php'      => 'Rank Math',
			'all-in-one-seo-pack/all_in_one_seo_pack.php' => 'All in One SEO',
			'wp-seopress/seopress.php'            => 'SEOPress',
		) as $fichier => $nom ) {
			if ( is_plugin_active( $fichier ) ) {
				$autres[] = $nom;
			}
		}

		return array(
			__( 'Plugin', 'hack-the-seo' )      => defined( 'HTSFREE_VERSION' ) ? HTSFREE_VERSION : '?',
			__( 'WordPress', 'hack-the-seo' )   => get_bloginfo( 'version' ),
			__( 'PHP', 'hack-the-seo' )         => PHP_VERSION,
			__( 'Multisite', 'hack-the-seo' )   => is_multisite() ? __( 'yes', 'hack-the-seo' ) : __( 'no', 'hack-the-seo' ),
			__( 'Active modules', 'hack-the-seo' ) => $modules ? implode( ', ', $modules ) : __( 'none', 'hack-the-seo' ),
			__( 'Other SEO plugins', 'hack-the-seo' ) => $autres ? implode( ', ', $autres ) : __( 'none', 'hack-the-seo' ),
		);
	}

	/**
	 * Le lien du pied de page et le composeur.
	 *
	 * Rendu par HTSFree_DS::footer(), donc present sur les onze ecrans sans
	 * qu'aucun d'eux n'ait a changer.
	 *
	 * @return string
	 */
	public static function rendu() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$env   = self::environnement();
		$lignes = array();
		foreach ( $env as $k => $v ) {
			$lignes[] = $k . ' : ' . $v;
		}
		$resume = implode( "\n", $lignes );

		$html  = '<div class="hts-fb">';
		$html .= '<button type="button" class="hts-fb-ouvrir" aria-expanded="false" aria-controls="hts-fb-panneau">'
			. esc_html__( 'Something missing or broken? Tell us', 'hack-the-seo' ) . '</button>';

		$html .= '<div class="hts-fb-panneau" id="hts-fb-panneau" hidden>';
		$html .= '<p class="hts-fb-note">'
			. esc_html__( 'Nothing is sent from here. You write, you copy, and you paste it on the support forum yourself.', 'hack-the-seo' )
			. '</p>';
		$html .= '<textarea class="hts-fb-texte" rows="5" placeholder="'
			. esc_attr__( 'What were you trying to do, and what happened instead?', 'hack-the-seo' ) . '"></textarea>';
		$html .= '<label class="hts-fb-joindre"><input type="checkbox" class="hts-fb-case" checked> '
			. esc_html__( 'Attach my setup (versions and active modules, nothing else)', 'hack-the-seo' ) . '</label>';
		$html .= '<pre class="hts-fb-env">' . esc_html( $resume ) . '</pre>';
		$html .= '<div class="hts-fb-actions">';
		$html .= '<button type="button" class="hts-ds-btn hts-ds-btn--primary hts-fb-copier">'
			. esc_html__( 'Copy my message', 'hack-the-seo' ) . '</button> ';
		$html .= '<a class="hts-ds-btn" style="text-decoration:none" target="_blank" rel="noopener" href="'
			. esc_url( self::FORUM ) . '">' . esc_html__( 'Open the support forum', 'hack-the-seo' ) . '</a>';
		$html .= '<span class="hts-fb-etat" role="status" aria-live="polite"></span>';
		$html .= '</div></div></div>';

		return $html;
	}

	/** Feuille de style du composeur. */
	public static function css() {
		return '.hts-fb{margin-top:10px}'
			. '.hts-fb-ouvrir{background:none;border:0;padding:0;font:inherit;font-size:12px;'
			. 'color:var(--hts-text-3,#6b7280);text-decoration:underline;cursor:pointer}'
			. '.hts-fb-ouvrir:hover{color:var(--hts-text,#111)}'
			. '.hts-fb-panneau{margin-top:10px;max-width:640px;padding:14px;border-radius:10px;'
			. 'border:1px solid var(--hts-border,#e5e7eb);background:var(--hts-card,#fff)}'
			. '.hts-fb-note{margin:0 0 10px;font-size:12px;color:var(--hts-text-3,#6b7280)}'
			. '.hts-fb-texte{width:100%;font:inherit;font-size:13px;padding:8px;border-radius:8px;'
			. 'border:1px solid var(--hts-border,#e5e7eb)}'
			. '.hts-fb-joindre{display:block;margin:10px 0 6px;font-size:12px}'
			. '.hts-fb-env{margin:0 0 12px;padding:8px 10px;border-radius:8px;font-size:11px;'
			. 'white-space:pre-wrap;background:var(--hts-bg-2,#f9fafb);color:var(--hts-text-2,#374151)}'
			. '.hts-fb-actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap}'
			. '.hts-fb-etat{font-size:12px;color:var(--hts-success,#15803d)}';
	}

	/**
	 * Le comportement. Aucun onclick inline : un onclick s'execute en portee
	 * GLOBALE, et une fonction definie dans une IIFE y serait introuvable.
	 *
	 * @return string
	 */
	public static function js() {
		$copie  = esc_js( __( 'Copied. Paste it on the forum.', 'hack-the-seo' ) );
		$echec  = esc_js( __( 'Copy failed. Select the text and copy it by hand.', 'hack-the-seo' ) );
		$vide   = esc_js( __( 'Write your message first.', 'hack-the-seo' ) );

		return "(function(){
	var racine = document.querySelector('.hts-fb');
	if ( ! racine ) { return; }
	var ouvrir = racine.querySelector('.hts-fb-ouvrir');
	var panneau = racine.querySelector('.hts-fb-panneau');
	var texte = racine.querySelector('.hts-fb-texte');
	var caseEnv = racine.querySelector('.hts-fb-case');
	var env = racine.querySelector('.hts-fb-env');
	var copier = racine.querySelector('.hts-fb-copier');
	var etat = racine.querySelector('.hts-fb-etat');

	ouvrir.addEventListener('click', function(){
		var ferme = panneau.hidden;
		panneau.hidden = ! ferme;
		ouvrir.setAttribute('aria-expanded', ferme ? 'true' : 'false');
		if ( ferme ) { texte.focus(); }
	});
	caseEnv.addEventListener('change', function(){ env.hidden = ! caseEnv.checked; });

	copier.addEventListener('click', function(){
		var msg = ( texte.value || '' ).trim();
		if ( ! msg ) { etat.textContent = '{$vide}'; texte.focus(); return; }
		if ( caseEnv.checked ) { msg += String.fromCharCode(10,10) + '---' + String.fromCharCode(10) + env.textContent; }
		var fini = function(ok){ etat.textContent = ok ? '{$copie}' : '{$echec}'; };
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText(msg).then(function(){ fini(true); }, function(){ fini(false); });
			return;
		}
		var z = document.createElement('textarea');
		z.value = msg; z.setAttribute('readonly',''); z.style.position='fixed'; z.style.left='-9999px';
		document.body.appendChild(z); z.select();
		var ok = false;
		try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
		document.body.removeChild(z);
		fini(ok);
	});
})();";
	}
}

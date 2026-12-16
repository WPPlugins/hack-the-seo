<?php
/**
 * HTS Optin — l'encart « guide de la recherche IA » du plugin GRATUIT.
 *
 * ---------------------------------------------------------------------------
 * BRANCHEMENT (a faire par le chef d'orchestre, PAS ici)
 *
 * 1. Dans htsfree_load_modules(), tableau $modules, apres
 *    'modules/class-hts-growth.php' :
 *
 *        'modules/class-hts-optin.php',
 *
 * 2. Dans htsfree_init_modules(), DANS le bloc « if ( is_admin() ) », a cote de
 *    HTSFree_Growth — la ligne exacte a ajouter :
 *
 *        if ( class_exists( 'HTSFree_Optin' ) ) { ( new HTSFree_Optin() )->crochets(); }
 *
 *    crochets() est idempotente : un second appel n'accroche rien de plus. Une
 *    methode init() existe aussi, en simple alias, pour un chargeur generique.
 * ---------------------------------------------------------------------------
 *
 * LES TROIS EMPLACEMENTS, ET LE CONTRAT AVEC LES DEUX AUTRES CHANTIERS
 *
 *   1. LA CARTE, sur admin_notices, ecrans du plugin uniquement. C'est
 *      l'accroche. Elle ne revient JAMAIS apres une inscription, se tait
 *      15 jours apres un « Not now », et disparait pour de bon apres un
 *      « Do not show this again ». Accrochee ici, personne n'a rien a faire.
 *
 *   2. L'ECRAN DES REGLAGES, TOUJOURS visible. C'est le rattrapage : celui qui
 *      a dit non, ou qui veut s'inscrire plus tard, ou l'administrateur suivant
 *      qui veut inscrire SON adresse. Le partial l'appelle ainsi :
 *
 *          if ( class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'section_reglages' ) ) {
 *              HTSFree_Optin::section_reglages();
 *          }
 *
 *   3. LA FIN DU PARCOURS DE PREMIER LANCEMENT, une fois. C'est le meilleur
 *      moment : la personne vient de voir ce que le plugin sait faire.
 *
 *          if ( class_exists( 'HTSFree_Optin' ) && method_exists( 'HTSFree_Optin', 'etape_wizard' ) ) {
 *              HTSFree_Optin::etape_wizard();
 *          }
 *
 * Les deux methodes publiques statiques ECHOENT (elles ne rendent pas de
 * chaine), ne prennent aucun argument, et sont SANS EFFET si l'utilisateur n'a
 * pas manage_options ou si l'on est dans le bac a sable de wordpress.org. Elles
 * emettent elles-memes leur CSS et leur JS : les deux ecrans qui les appellent
 * sont precisement ceux ou la carte ne sort jamais, donc ou assets() se tait.
 *
 * UN SEUL RENDU DE FORMULAIRE pour les trois : rendre( $contexte ). Deux
 * formulaires copies-colles finiraient par diverger — ce fichier en a deja fait
 * la demonstration avec son message de succes, dedouble puis remis en commun.
 * ---------------------------------------------------------------------------
 *
 * CE QUE CA FAIT. Un encart propose le guide par e-mail.
 * L'adresse part vers hacktheseo.com, qui la remet a Klaviyo.
 * La liste cible est reglee en DOUBLE OPT-IN : c'est Klaviyo qui envoie le mail
 * de confirmation, et personne n'est inscrit avant le clic. Le plugin ne code
 * donc AUCUNE confirmation maison, et le message de succes ne dit jamais
 * « guide envoye » : il dit d'aller regarder sa boite.
 *
 * CE QUI EST ENVOYE, ET RIEN D'AUTRE : email, consent, consent_version, source,
 * plugin_version, locale. Pas d'URL de site, pas de nom, pas d'IP ajoutee par le
 * plugin, aucune statistique. La fiche wordpress.org declarera exactement ces
 * six champs : un septieme rendrait la fiche fausse.
 *
 * ⚠️ DEUX POINTS A REMONTER AU CHEF D'ORCHESTRE, hors perimetre de ce fichier :
 *
 *   a) REGLE. L'agent utilisateur par defaut de WordPress porte l'URL du site
 *      (« WordPress/<version>; <home_url> »). Un agent explicite est desormais
 *      pose dans wp_remote_post() pour que « rien d'autre n'est envoye » soit
 *      vrai au sens strict, en-tetes compris. Voir le commentaire sur place.
 *
 *   b) LE README ANNONCE « exactement neuf sites d'appel wp_remote_ » ET « zero
 *      requete sortante par defaut ». Ce module en ajoute un dixieme. Il n'est
 *      declenche que par un clic explicite (comme IndexNow), donc « zero par
 *      defaut » reste vrai ; mais la phrase « lisez vous-meme les neuf sites
 *      d'appel » devient fausse des la publication. readme.txt n'est pas touche
 *      ici : c'est au chef d'orchestre de le mettre a jour.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Optin {

	/** Route du contrat. Une seule adresse, ecrite une seule fois. */
	const ENDPOINT = 'https://hacktheseo.com/wp-json/hts/v1/free-optin';

	/** Page de confidentialite, liee sous le bouton. */
	const PRIVACY_URL = 'https://hacktheseo.com/privacy-policy/';

	/**
	 * Version du texte de consentement. Elle voyage dans la charge utile ET
	 * reste en preuve locale : si le libelle change un jour, les deux versions
	 * restent distinguables sans avoir a deviner qui a consenti a quoi.
	 */
	const CONSENT_VERSION = '2026-09-optin-v1';

	/** v1.1.19 : version du libelle de la case de l'assistant de configuration. */
	const CONSENT_VERSION_ASSISTANT = '2026-09-onb-v2'; // v2 (27/09) : « then one email a week at most » retire du libelle, a la demande d'Eric.

	/** Origine declaree au serveur. Valeur du contrat, jamais calculee. */
	const SOURCE = 'wp-plugin-free';

	/** Etat local : status, time, consent_version, consent_time_gmt, consent_text. */
	const OPT_STATE = 'htsfree_optin_state';

	/** Drapeau pose par le blueprint du bac a sable wordpress.org. */
	const OPT_DEMO = 'htsfree_demo_mode';

	/** Nonce partage par les 32 autres gestionnaires AJAX de l'extension. */
	const NONCE = 'htsfree_admin_nonce';

	const ACTION_SUBMIT  = 'htsfree_optin_submit';
	const ACTION_DISMISS = 'htsfree_optin_dismiss';

	/**
	 * LES DEUX NIVEAUX DE REFUS, ET POURQUOI ILS PARTAGENT UNE SEULE ACTION.
	 *
	 * « Not now » reporte la carte, « Do not show this again » la retire pour de
	 * bon. Deux intentions, mais un seul gestionnaire AJAX : ajax_plus_tard()
	 * recoit un parametre « mode ». Une SECONDE action aurait double la surface
	 * a verifier — un deuxieme nom a accrocher, un deuxieme chemin ou verifier
	 * le nonce, la capacite et le bac a sable, et un deuxieme endroit ou l'on
	 * peut oublier l'un des trois. Un parametre valide cote serveur coute une
	 * ligne et se relit d'un coup d'oeil.
	 *
	 * ⚠️ CES DEUX VALEURS SONT DES CONSTANTES, PAS DES TRADUCTIONS. Elles
	 * voyagent donc dans le SECOND encodage de js() (« var A »), a cote des
	 * noms d'action, et JAMAIS dans celui des phrases (« var T »). Le repli
	 * documente « T = {} » emporterait sinon le mode avec lui : le POST
	 * partirait avec « mode=undefined », que le serveur relit en 'later' — le
	 * refus definitif deviendrait un simple report, en silence. Voir le long
	 * commentaire de js().
	 */
	const MODE_LATER = 'later';
	const MODE_NEVER = 'never';

	/**
	 * Les trois emplacements. Le contexte voyage jusqu'au navigateur, en
	 * data-contexte : le JavaScript en a besoin pour savoir si le formulaire
	 * doit disparaitre apres un envoi (carte, wizard) ou rester utilisable
	 * (reglages).
	 *
	 * ⚠️ js() compare a la chaine 'reglages' EN DUR, et pas a une valeur
	 * injectee : le repli « T = {} » de js() (chaine non-UTF8) rendrait sinon la
	 * comparaison toujours fausse, et le formulaire des reglages disparaitrait
	 * apres un envoi. Si l'on renomme cette constante, il faut renommer le
	 * litteral la-bas.
	 */
	const CTX_CARTE    = 'carte';
	const CTX_REGLAGES = 'reglages';
	const CTX_WIZARD   = 'wizard';

	/** Dans la boite de dialogue ouverte depuis « Premieres etapes ». */
	const CTX_MODALE   = 'modale';

	/**
	 * DANS LE CORPS DE L'ECRAN « Robots IA », a la suite des chiffres.
	 *
	 * Ce contexte existe parce que la CARTE ne pouvait pas tenir ce role : elle
	 * attend DELAI_MIN_JOURS apres l'installation, donc elle est invisible sur
	 * une installation fraiche — exactement le moment ou la question « est-ce que
	 * les IA me citent ? » se pose le plus fort. Le bloc de l'ecran n'a pas ce
	 * delai : il n'interrompt rien, il prolonge ce que la personne vient de lire.
	 *
	 * Contrepartie, et c'est la raison du reste du dispositif : puisqu'il sort
	 * tout de suite, il doit savoir s'effacer. Il disparait definitivement des
	 * que le guide a ete demande ('done') ou refuse ('never').
	 */
	const CTX_ECRAN    = 'ecran';

	/** Delai de grace apres installation, en jours. */
	/**
	 * L'ECRAN OU L'ENCART DEBUTE. « Robots IA » montre les passages de GPTBot et
	 * consorts ; le guide propose repond a la question que cet ecran vient de
	 * poser. C'est le seul endroit du plugin ou l'offre et ce que la personne
	 * regarde parlent de la MEME chose.
	 */
	const ECRAN_PRIORITAIRE = 'htsfree-visites-ia';

	/**
	 * LE TABLEAU DE BORD, SANS DELAI (1.1.12).
	 *
	 * L'offre n'etait visible le jour de l'installation QUE sur l'ecran Analytics.
	 * Or beaucoup d'installes n'y vont jamais : ils ouvrent le tableau de bord et
	 * s'arretent la. Ils ne voyaient donc rien pendant SEPT jours, le temps que la
	 * carte se debloque — et a une installation active par jour, c'est la majorite
	 * du gisement qui passait a la trappe.
	 *
	 * Ici la carte sort des le premier jour. Elle garde TOUT le reste : « done » et
	 * « never » restent definitifs, « Not now » la tait quinze jours, elle cede la
	 * page a la demande d'avis, et elle ne sort jamais hors des ecrans du plugin.
	 *
	 * COMPARAISON STRICTE, pas strpos : l'id de CHAQUE sous-ecran du plugin contient
	 * « hack-the-seo » (« hack-the-seo_page_htsfree-visites-ia »...). Un strpos ici
	 * leverait le delai partout, ce qui n'est pas ce qu'on veut.
	 */
	const ECRAN_ACCUEIL = 'toplevel_page_hack-the-seo';

	/**
	 * Combien d'ecrans du plugin on laisse passer en attendant cet ecran-la.
	 * Passe ce compte, l'encart sort partout : preferer un emplacement ne doit
	 * jamais revenir a n'en avoir aucun pour qui ne visite jamais cet ecran.
	 */
	const VUES_AVANT_REPLI = 3;

	const DELAI_MIN_JOURS = 7;

	/**
	 * Report apres un « Not now », en jours.
	 *
	 * 15, et non plus 60. « Not now » veut dire « pas maintenant » : deux mois
	 * de silence, c'etait un refus definitif deguise en report. Il l'etait
	 * parce qu'il n'existait qu'UN seul lien, qui devait donc porter les deux
	 * intentions a la fois. Maintenant que « Do not show this again » existe et
	 * pose l'etat 'never', le report peut redevenir un vrai report.
	 */
	const REPORT_JOURS = 15;

	/** Timeout de l'appel sortant, en secondes. Valeur du brief. */
	const TIMEOUT = 10;

	/** Garde d'idempotence de crochets(). */
	private $accroche = false;

	/** Memoire de la decision d'affichage, calculee une seule fois par requete. */
	private $decision = null;

	/**
	 * Vrai des que le CSS et le JS ont ete confies au coeur.
	 *
	 * STATIQUE, et c'est voulu. Depuis que les reglages et le wizard appellent
	 * leur rendu par une methode STATIQUE, deux instances coexistent dans la
	 * meme requete : celle qu'accroche le chargeur, et celle que fabrique
	 * instance(). Un drapeau d'instance aurait laisse chacune emettre sa copie
	 * de la feuille et du script — donc deux fois le meme code, et surtout deux
	 * fois les ecouteurs, c'est-a-dire DEUX appels sortants par clic.
	 */
	private static $assets_emis = false;

	/** Instance partagee par les deux points d'entree statiques. */
	private static $instance = null;

	/* =====================================================================
	 * Accroche
	 * ================================================================== */

	/**
	 * Accroche les crochets. Idempotente : appelee deux fois, elle n'accroche
	 * qu'une fois — sans quoi l'encart s'afficherait en double et le gestionnaire
	 * AJAX tournerait deux fois.
	 *
	 * @return void
	 */
	public function crochets() {
		if ( $this->accroche ) {
			return;
		}
		$this->accroche = true;

		// Le CSS et le JS partent depuis admin_enqueue_scripts, pas depuis
		// admin_notices : la poignee de style du plugin est deja IMPRIMEE quand
		// admin_notices se declenche, et htsfree_inline_css() devrait alors ouvrir
		// une poignee tardive, sortie en pied de page. L'encart s'afficherait une
		// fraction de seconde sans mise en forme.
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ), 20 );
		add_action( 'admin_notices', array( $this, 'peut_etre_afficher' ) );
		add_action( 'wp_ajax_' . self::ACTION_SUBMIT, array( $this, 'ajax_soumettre' ) );
		add_action( 'wp_ajax_' . self::ACTION_DISMISS, array( $this, 'ajax_plus_tard' ) );
	}

	/**
	 * Alias, pour un chargeur generique qui appellerait init() comme pour les
	 * autres modules. crochets() reste la methode de reference.
	 *
	 * @return void
	 */
	public function init() {
		$this->crochets();
	}

	/* =====================================================================
	 * 2. Le bac a sable de wordpress.org
	 * ================================================================== */

	/**
	 * Vrai si l'on tourne dans un WordPress jetable et non dans un vrai site.
	 *
	 * POURQUOI CETTE METHODE EXISTE — a lire avant de la simplifier.
	 *
	 * Le bouton « Live Preview » de la fiche wordpress.org depose n'importe quel
	 * visiteur ANONYME dans un WordPress jetable, ou il est connecte d'office en
	 * ADMINISTRATEUR. Toutes nos gardes habituelles y sont vertes : la session
	 * est reelle, manage_options est vrai, et le nonce servi par la page est
	 * parfaitement valide. Autrement dit, si cet encart s'affichait la, un
	 * inconnu pourrait saisir l'adresse e-mail d'un TIERS et declencher a son
	 * insu un mail de confirmation portant notre nom — autant de fois qu'il le
	 * veut, et sans qu'aucun controle du plugin ne s'y oppose. Ce n'est pas une
	 * hypothese : c'est le fonctionnement normal du bac a sable.
	 *
	 * Trois signaux, independants, parce qu'aucun n'est garanti a lui seul :
	 *   - htsfree_demo_mode : pose par NOTRE blueprint, le seul signal que l'on
	 *     controle ; absent si le visiteur arrive par un autre blueprint ;
	 *   - l'hote de la requete : le bac a sable est servi depuis
	 *     playground.wordpress.net, mais un hote personnalise le contournerait ;
	 *   - les constantes WP_PLAYGROUND / PLAYGROUND_SANDBOX, posees par certains
	 *     environnements, absentes d'autres.
	 *
	 * En cas de doute on ne montre pas l'encart : le cout d'un faux positif est
	 * un abonne en moins, le cout d'un faux negatif est une adresse de tiers
	 * inscrite a notre place.
	 *
	 * @return bool
	 */
	private function est_bac_a_sable() {
		// 1. Le drapeau du blueprint. get_option rend false si l'option n'existe
		// pas ; '0' et 'false' sont traites comme faux, tout le reste comme vrai.
		$demo = get_option( self::OPT_DEMO, '' );
		if ( is_array( $demo ) ) {
			return true; // Valeur inattendue : on se protege plutot que de deviner.
		}
		$demo = strtolower( trim( (string) $demo ) );
		if ( '' !== $demo && '0' !== $demo && 'false' !== $demo && 'no' !== $demo ) {
			return true;
		}

		// 2. L'hote. On regarde celui de la REQUETE et celui du site : le premier
		// peut etre absent en CLI, le second est toujours la.
		$hotes = array();
		if ( isset( $_SERVER['HTTP_HOST'] ) ) {
			$hotes[] = strtolower( (string) wp_unslash( $_SERVER['HTTP_HOST'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compare en minuscules a un litteral, jamais affiche ni stocke.
		}
		$hotes[] = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		foreach ( $hotes as $hote ) {
			if ( '' !== $hote && false !== strpos( $hote, 'playground.wordpress.net' ) ) {
				return true;
			}
		}

		// 3. Les constantes d'environnement.
		if ( defined( 'WP_PLAYGROUND' ) || defined( 'PLAYGROUND_SANDBOX' ) ) {
			return true;
		}

		return false;
	}

	/* =====================================================================
	 * 5. Ou l'encart s'affiche
	 * ================================================================== */

	/**
	 * Ecrans de configuration : un parcours d'installation n'est pas un endroit
	 * ou l'on propose quoi que ce soit. Meme liste que HTSFree_Growth.
	 *
	 * @return string[]
	 */
	private function ecrans_de_configuration() {
		return array(
			'htsfree-onboarding',
			'htsfree-migration-wizard',
			/*
			 * ⚠️ L'ECRAN DES REGLAGES PORTE DESORMAIS LE FORMULAIRE, ET IL EST
			 * QUAND MEME DANS CETTE LISTE. Ce n'est pas une contradiction : la
			 * liste n'ecarte que LA CARTE (admin_notices). Le formulaire y est
			 * pose explicitement par le partial, via section_reglages().
			 *
			 * Sans cette entree, les DEUX sortiraient sur la meme page : la
			 * carte en haut et la section en bas, deux fois le meme texte.
			 * NE PAS RETIRER cette ligne en croyant « debloquer » l'emplacement,
			 * il n'est pas bloque.
			 *
			 * La phrase de l'ecran a ete resserree en consequence par le
			 * chantier « reglages » : « The SEO features on this tab run
			 * entirely on your own server. » (seo-settings.php, juste au-dessus
			 * de l'appel). Elle ne dit plus « Every feature », qui aurait ete
			 * dementi par le formulaire pose en dessous. Si quelqu'un la
			 * relargit un jour, elle redevient un mensonge visible.
			 */
			'htsfree-seo-settings',
		);
	}

	/**
	 * Vrai uniquement sur les ecrans du plugin.
	 *
	 * MECANISME REPRIS TEL QUEL DE HTSFree_Growth::is_own_screen() : on lit
	 * get_current_screen()->id, on ECARTE d'abord les ecrans de configuration
	 * (leurs identifiants contiennent « hts- » et passeraient donc le test
	 * generique), puis on n'accepte que trois formes d'identifiant — « hack-the-seo »
	 * quelque part, un prefixe « htsfree- », ou le motif « _page_htsfree- » des
	 * sous-pages. Guideline 11 de wordpress.org : on ne parle jamais a
	 * l'utilisateur sur l'ecran d'une autre extension.
	 *
	 * @return bool
	 */
	/**
	 * L'identifiant de l'ecran courant, ou une chaine vide hors administration.
	 *
	 * @return string
	 */
	private function ecran_courant_id() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return '';
		}
		$ecran = get_current_screen();
		return $ecran ? (string) $ecran->id : '';
	}

	private function est_ecran_du_plugin() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$ecran = get_current_screen();
		if ( ! $ecran ) {
			return false;
		}
		$id = (string) $ecran->id;

		foreach ( $this->ecrans_de_configuration() as $exclu ) {
			if ( false !== strpos( $id, $exclu ) ) {
				return false;
			}
		}

		return ( false !== strpos( $id, 'hack-the-seo' ) )
			|| ( 0 === strpos( $id, 'htsfree-' ) )
			|| ( false !== strpos( $id, '_page_htsfree-' ) );
	}

	/* =====================================================================
	 * 3. Ne plus rien demander une fois que c'est fait
	 * ================================================================== */

	/**
	 * Etat local, toujours rendu complet.
	 *
	 * LES QUATRE ETATS, ET CE QUI LES SEPARE :
	 *   ''          rien ne s'est passe ;
	 *   'dismissed' « Not now » : la carte se tait REPORT_JOURS jours ;
	 *   'never'     « Do not show this again » : la carte ne revient jamais ;
	 *   'done'      inscription servie : la carte ne revient jamais non plus.
	 *
	 * 'never' et 'done' se ressemblent a l'affichage et ne doivent surtout pas
	 * etre confondus a l'ecriture : 'done' porte une preuve de consentement et
	 * declenche la ligne « deja demande depuis ce site » sur les reglages,
	 * 'never' ne dit rien d'autre que « ne m'interromps plus ».
	 *
	 * @return array<string,mixed>
	 */
	private function etat() {
		$etat = get_option( self::OPT_STATE, array() );
		return wp_parse_args(
			is_array( $etat ) ? $etat : array(),
			array(
				'status'           => '',   // '' | 'done' | 'dismissed' | 'never'
				'time'             => 0,
				'consent_version'  => '',
				'consent_time_gmt' => '',
				'consent_text'     => '',
			)
		);
	}

	/**
	 * Age de l'installation en jours, ou null si la date est inconnue.
	 *
	 * htsfree_installed_at est ecrite a l'activation depuis la 1.1.1 seulement.
	 * Sur une installation anterieure on se rabat sur la fin de l'assistant de
	 * premier lancement. Si aucune des deux n'existe on rend null, et l'appelant
	 * LAISSE PASSER : une installation sans date est forcement ancienne, et
	 * bloquer tout un parc sur une donnee absente coute plus cher que d'afficher
	 * l'encart un peu tot a quelques sites.
	 *
	 * @return int|null
	 */
	private function anciennete_jours() {
		$t = (int) get_option( 'htsfree_installed_at', 0 );
		if ( $t <= 0 ) {
			$t = (int) get_option( 'htsfree_onboarding_completed', 0 );
		}
		if ( $t <= 0 ) {
			return null;
		}
		return (int) floor( ( time() - $t ) / DAY_IN_SECONDS );
	}

	/**
	 * Toutes les conditions d'affichage, en un seul endroit et calculees une
	 * seule fois par requete (admin_enqueue_scripts puis admin_notices lisent la
	 * meme reponse).
	 *
	 * @return bool
	 */
	private function doit_afficher() {
		if ( null !== $this->decision ) {
			return $this->decision;
		}
		$this->decision = false;

		if ( ! current_user_can( 'manage_options' ) ) {
			return $this->decision;
		}
		if ( ! $this->est_ecran_du_plugin() ) {
			return $this->decision;
		}
		if ( $this->est_bac_a_sable() ) {
			return $this->decision;
		}

		/*
		 * APERCU. Sans lui l'encart est intestable : il attend sept jours apres
		 * l'installation, donc personne ne peut le voir sur un site frais, pas meme
		 * pour verifier une livraison. Le parametre ne saute QUE les deux delais.
		 * Il ne saute NI la capacite, NI la restriction aux ecrans du plugin, NI la
		 * garde du bac a sable, NI les etats definitifs « done » et « never » : un
		 * apercu qui contournerait la garde du bac a sable rouvrirait exactement le
		 * trou qu'elle bouche, et un apercu qui ressusciterait la carte apres un
		 * « Do not show this again » ferait mentir ce lien.
		 * Aucun nonce : ce parametre ne declenche aucune action, il affiche.
		 */
		$apercu = current_user_can( 'manage_options' )
			&& isset( $_GET['htsfree_optin_apercu'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- affichage seul, aucune action, capacite deja verifiee.
			&& '1' === sanitize_key( wp_unslash( $_GET['htsfree_optin_apercu'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idem.

		$accueil = ( self::ECRAN_ACCUEIL === $this->ecran_courant_id() );

		$etat = $this->etat();

		/*
		 * LES DEUX ETATS DEFINITIFS, TRAITES PAREIL — ET C'EST TOUT CE QUE
		 * « never » CHANGE ICI.
		 *
		 * 'done' : la personne s'est inscrite, l'accroche n'a plus d'objet.
		 * 'never' : la personne a demande qu'on ne le lui propose plus.
		 * Dans les deux cas la CARTE ne revient jamais — et dans les deux cas
		 * la section des reglages, elle, reste entiere : voir rendre().
		 */
		if ( in_array( $etat['status'], array( 'done', 'never' ), true ) ) {
			return $this->decision; // Definitif : l'encart ne revient jamais.
		}
		if ( ! $apercu && 'dismissed' === $etat['status'] ) {
			$fin = (int) $etat['time'] + ( self::REPORT_JOURS * DAY_IN_SECONDS );
			if ( time() < $fin ) {
				return $this->decision;
			}
		}

		$jours = $this->anciennete_jours();
		if ( ! $apercu && ! $accueil && null !== $jours && $jours < self::DELAI_MIN_JOURS ) {
			return $this->decision;
		}

		/*
		 * UNE SEULE SOLLICITATION A LA FOIS.
		 *
		 * Cette carte et la demande d'avis avaient EXACTEMENT la meme regle
		 * d'ecran et le meme crochet admin_notices, sans priorite : des qu'un
		 * palier d'avis etait atteint, les deux sortaient l'une sous l'autre.
		 * Deux demandes empilees ne font pas deux chances, elles font deux refus.
		 *
		 * L'avis passe devant, et c'est deliberé : il ne se declenche que sur un
		 * palier reellement atteint, apres sept jours, une fois — c'est rare et
		 * ca se perime. L'encart, lui, peut sortir sur n'importe quel autre
		 * chargement de page. Ceder ces quelques pages ne lui coute presque rien ;
		 * l'inverse aurait pu faire taire l'avis pour toujours.
		 */
		if ( ! $apercu
			&& class_exists( 'HTSFree_Growth' )
			&& method_exists( 'HTSFree_Growth', 'va_solliciter' )
			&& HTSFree_Growth::va_solliciter()
		) {
			return $this->decision;
		}

		/*
		 * OU L'ENCART DEBUTE : sur « Robots IA » en priorite.
		 *
		 * Le guide dit ce que GPTBot et ClaudeBot recuperent sur le site. L'ecran
		 * « Robots IA » affiche precisement leurs passages. Y proposer le guide,
		 * c'est repondre a la question que la personne est en train de se poser ;
		 * le proposer sur l'ecran des redirections, c'est l'interrompre.
		 *
		 * Le repli est le garde-fou : on laisse passer VUES_AVANT_REPLI ecrans du
		 * plugin, puis l'encart sort partout. Quelqu'un qui ne visite jamais
		 * « Robots IA » finit donc par le voir, avec trois pages de retard au pire.
		 * Sans ce repli, preferer un ecran reviendrait a en exclure tous les autres.
		 */
		if ( false !== strpos( $this->ecran_courant_id(), self::ECRAN_PRIORITAIRE ) ) {
			/*
			 * L'ECRAN PRIORITAIRE N'EST PLUS A LA CARTE : IL EST AU BLOC EN LIGNE.
			 *
			 * section_ecran() pose le meme formulaire DANS le corps de cet ecran,
			 * sous les chiffres, et sans le delai de sept jours. Laisser la carte
			 * sortir ici aussi afficherait deux fois la meme offre sur la meme
			 * page — le defaut precis qu'on a passe la 1.1.8 a corriger entre la
			 * carte et la demande d'avis. On rend donc l'ecran au bloc.
			 *
			 * ATTENTION : ce n'est PAS une exclusion qui ferait perdre un
			 * emplacement. L'offre est toujours sur cet ecran, elle y est meme
			 * plus tot qu'avant ; c'est la surface qui change, pas la presence.
			 * Et le repli ci-dessous continue de couvrir tous les autres ecrans.
			 */
			return $this->decision;
		}

		if ( ! $apercu && ! $accueil ) {
			$vues = isset( $etat['vues'] ) ? (int) $etat['vues'] : 0;
			if ( $vues < self::VUES_AVANT_REPLI ) {
				// Au plus VUES_AVANT_REPLI ecritures dans toute la vie de l'option.
				$etat['vues'] = $vues + 1;
				update_option( self::OPT_STATE, $etat, false );
				return $this->decision;
			}
		}

		$this->decision = true;
		return $this->decision;
	}

	/* =====================================================================
	 * 1. L'encart
	 * ================================================================== */

	/**
	 * Le libelle EXACT de la case a cocher.
	 *
	 * Source unique : il est affiche par render() et recopie tel quel dans la
	 * preuve de consentement. Deux litteraux separes finiraient par diverger, et
	 * la preuve ne prouverait plus rien.
	 *
	 * @return string
	 */
	private function libelle_consentement() {
		return __( 'Send me the guide and the newsletter. One click to unsubscribe.', 'hack-the-seo' );
	}

	/**
	 * Feuille de style et comportement, sur les seuls ecrans ou la CARTE sort.
	 *
	 * @return void
	 */
	public function assets() {
		if ( ! $this->doit_afficher() ) {
			return;
		}
		$this->assets_forcees();
	}

	/**
	 * Le meme envoi, mais sans condition d'affichage.
	 *
	 * Les reglages et le wizard vivent sur des ecrans que doit_afficher() ecarte
	 * VOLONTAIREMENT (ce sont des ecrans de configuration, et l'etat peut valoir
	 * 'done'). Passer par assets() les aurait laisses sans feuille ni script :
	 * un formulaire non mis en forme, avec un bouton desactive a vie.
	 *
	 * @return void
	 */
	private function assets_forcees() {
		if ( self::$assets_emis ) {
			return;
		}
		self::$assets_emis = true;
		if ( function_exists( 'htsfree_inline_css' ) ) {
			htsfree_inline_css( $this->css() );
		}
		if ( function_exists( 'htsfree_inline_js' ) ) {
			htsfree_inline_js( $this->js() );
		}
	}

	/**
	 * Styles. UNE CARTE, pas une notice de wp-admin.
	 *
	 * La version precedente imitait une notice : bandeau bleu a gauche
	 * (border-left-color:#2271b1), pleine largeur, et TOUT sur une seule ligne
	 * — champ, case a cocher et bouton cote a cote. La case, coincee au milieu,
	 * poussait le bouton hors de l'ecran des que la traduction s'allongeait, et
	 * l'ensemble etait illisible. Rejete.
	 *
	 * Ici : les memes jetons que les blocs du tableau de bord (fond, coins
	 * arrondis, ombre legere, bordure fine), puis un empilement lisible —
	 * titre, une phrase, la ligne champ + bouton, la case a cocher SUR SA
	 * PROPRE LIGNE, et la mention legale en gris clair tout en bas.
	 *
	 * Les valeurs de repli des var() ne sont pas decoratives : elles servent le
	 * jour ou la feuille du design system n'est pas la (elle n'est mise en file
	 * que sur les ecrans du plugin).
	 *
	 * @return string
	 */
	private function css() {
		/*
		 * UNE ECHELLE, PAS DES VALEURS AU HASARD : 4 / 8 / 12 / 16 / 20 / 24.
		 * Les marges precedentes valaient 16, 18, 6, 14, 12, 10, 8 et 2 px sans
		 * logique commune, et l'encart semblait « mou ». Tout ci-dessous tombe
		 * sur cette grille.
		 *
		 * Les jetons viennent d'admin/css/hts-ds-tokens.css ; chaque var() porte
		 * un repli pour le cas ou la feuille du design system ne serait pas
		 * chargee sur l'ecran (les reglages et le wizard passent par assets_forcees()).
		 */
			// PLEINE LARGEUR, comme toute notice de wp-admin. Un plafond de 760px
			// laissait un blanc a droite : sur un ecran large la carte flottait au
			// lieu d'occuper sa colonne. C'est le TEXTE qu'on borne (max-width:62ch
			// sur la phrase), pas la carte : une ligne de 200 caracteres serait
			// illisible, une carte de 760px au milieu de 1400 est juste bancale.
		return '.htsfree-optin{box-sizing:border-box;margin:16px 0;padding:20px 24px;'
			. 'background:var(--hts-bg,#fff);border:1px solid var(--hts-border,#e2e4e7);'
			. 'border-radius:var(--hts-radius-lg,16px);'
			. 'box-shadow:var(--hts-shadow,0 1px 3px rgba(0,0,0,.06),0 1px 2px rgba(0,0,0,.04));'
			. 'font-family:var(--hts-font,inherit);color:var(--hts-text,#111827)}'
			// wp-admin habille TOUTE notice d'un bandeau colore a gauche et d'un
			// remplissage a lui. Ces deux declarations le neutralisent sans renoncer
			// aux classes « notice is-dismissible » : la croix de fermeture du coeur
			// s'accroche a la premiere, et les relecteurs de l'annuaire cherchent la
			// seconde sur chaque notice.
			. '.htsfree-optin.notice{border-left:1px solid var(--hts-border,#e2e4e7);padding:20px 24px}'
			. '.htsfree-optin p{margin:0}'
			// L'EN-TETE : un BANDEAU teinte GEO, a fond perdu (il annule le remplissage
			// de la carte par des marges negatives et le reprend en padding), ferme
			// par un filet GEO. La couleur porte le SUJET : c'est la famille que le
			// plugin emploie deja pour tout ce qui touche au GEO.
			. '.htsfree-optin-entete{display:flex;align-items:center;gap:18px;'
			. 'margin:-20px -24px 0;padding:18px 24px;'
			. 'background:var(--hts-geo-soft,#F5F3FF);border-bottom:1px solid var(--hts-geo-border,#E8E4FF);'
			. 'border-radius:var(--hts-radius-lg,16px) var(--hts-radius-lg,16px) 0 0}'
			// LA COUVERTURE : une page blanche legerement inclinee, une ombre GEO
			// douce, l'icone livre et trois lignes de texte suggerees. C'est la
			// « maquette du document » des pages qui convertissent, sans image.
			. '.htsfree-optin-couv{flex:none;width:64px;height:76px;display:flex;align-items:center;justify-content:center}'
			. '.htsfree-optin-couv-page{width:54px;height:68px;border-radius:6px;background:var(--hts-bg,#fff);'
			. 'border:1px solid var(--hts-geo-border,#E8E4FF);transform:rotate(-4deg);'
			. 'box-shadow:0 6px 14px -6px rgba(79,70,229,.35),0 1px 2px rgba(0,0,0,.06);'
			. 'display:flex;flex-direction:column;align-items:flex-start;gap:4px;padding:8px}'
			. '.htsfree-optin-couv-page i{display:block;height:3px;border-radius:2px;background:var(--hts-geo-border,#E8E4FF);width:100%}'
			. '.htsfree-optin-couv-page i:nth-child(3){width:70%}.htsfree-optin-couv-page i:nth-child(4){width:85%}'
			. '.htsfree-optin-icone{display:inline-flex;margin:0 0 3px}'
			. '.htsfree-optin-texte{min-width:0;flex:1 1 auto}'
			. '.htsfree-optin-titre{margin:0 0 4px;font-size:15px;font-weight:600;line-height:1.35;'
			. 'color:var(--hts-geo-text,#4F46E5)}'
			. '.htsfree-optin-phrase{font-size:13px;line-height:1.55;'
			. 'color:var(--hts-text-2,#6B7280);max-width:62ch}'
			// « DEJA DEMANDE » : un etat, pas du corps de texte. Fond succes tres
			// clair, encre succes foncee, petit rayon. Il etait auparavant une
			// phrase entiere en vert vif entre la description et le formulaire.
			. '.htsfree-optin-fait{margin:12px 0 0;padding:8px 12px;font-size:12.5px;line-height:1.5;'
			. 'border-radius:var(--hts-radius-sm,8px);'
			. 'background:var(--hts-success-bg,#D5FFE8);color:var(--hts-success-ink,#0F8A4C)}'
			// Le formulaire est une COLONNE : chaque bloc a sa ligne.
			. '.htsfree-optin-form{display:flex;flex-direction:column;gap:12px;margin:16px 0 0}'
			// ⚠️ SANS CETTE LIGNE, « forme.hidden = true » NE MASQUE RIEN. L'attribut
			// hidden ne vaut que par la regle [hidden]{display:none} de la feuille du
			// NAVIGATEUR, et toute declaration display de la feuille de l'AUTEUR la
			// bat, quelle que soit la specificite. Le display:flex ci-dessus gagnait
			// donc contre hidden : apres un envoi reussi, le champ, la case et le
			// bouton restaient a l'ecran sous le message « allez voir votre boite »,
			// et un second clic repartait vers hacktheseo.com.
			. '.htsfree-optin-form[hidden]{display:none}'
			// LA CASE : au-dessus de la ligne champ+bouton (voir rendre()).
			. '.htsfree-optin-accord{display:flex;align-items:flex-start;gap:8px;'
			. 'font-size:13px;line-height:1.5;color:var(--hts-text,#111827);max-width:62ch;cursor:pointer}'
			. '.htsfree-optin-accord input{margin:3px 0 0;flex:none;cursor:pointer}'
			// LA SEULE LIGNE HORIZONTALE : le champ et le bouton. Elle est PLAFONNEE
			// a 520 px : auparavant le champ s'etirait avec la carte pendant que le
			// bouton restait fixe, et le vide entre les deux grandissait avec la
			// largeur. Les deux restent maintenant ensemble.
			. '.htsfree-optin-ligne{display:flex;flex-wrap:wrap;align-items:center;gap:10px;max-width:520px}'
			. '.htsfree-optin-email{flex:1 1 220px;min-width:0;max-width:320px;height:38px;'
			. 'font-size:13.5px;transition:border-color var(--hts-dur-fast,120ms) var(--hts-ease-out,ease)}'
			. '.htsfree-optin-email:focus{outline:2px solid var(--hts-focus,var(--hts-accent,#2D7FF9));outline-offset:1px}'
			// LE BOUTON : hauteur alignee sur le champ. Son etat DESACTIVE est
			// dessine expres, au lieu du grisatre par defaut du navigateur qui se
			// lisait « casse » : on garde la couleur, on baisse l'opacite, on retire
			// le relief, on change le curseur. Quand la case est cochee, il revient
			// a pleine force avec une transition : on VOIT qu'on vient de le debloquer.
			. '.htsfree-optin-envoyer{flex:none;height:38px;padding:0 18px;font-size:13px;'
			. 'transition:opacity var(--hts-dur-normal,200ms) var(--hts-ease-out,ease),'
			. 'transform var(--hts-dur-fast,120ms) var(--hts-ease-out,ease),'
			. 'box-shadow var(--hts-dur-fast,120ms) var(--hts-ease-out,ease)}'
			. '.htsfree-optin-envoyer:disabled{opacity:.45;cursor:not-allowed;box-shadow:none;transform:none}'
			. '.htsfree-optin-envoyer:not(:disabled){box-shadow:var(--hts-shadow,0 1px 3px rgba(0,0,0,.06))}'
			. '.htsfree-optin-envoyer:not(:disabled):hover{transform:translateY(-1px);'
			. 'box-shadow:0 6px 14px -6px rgba(79,70,229,.45)}'
			. '.htsfree-optin-envoyer:not(:disabled):active{transform:translateY(0)}'
			. '.htsfree-optin-legal{margin:4px 0 0;font-size:12px;line-height:1.5;'
			. 'color:var(--hts-text-3,#6B7280)}'
			. '.htsfree-optin-legal a{color:inherit;text-decoration:underline;text-underline-offset:2px}'
			. '.htsfree-optin-legal a:hover{color:var(--hts-text,#111827)}'
			// LE PIED PORTE LES DEUX REFUS, COTE A COTE. « gap » plutot qu'une
			// marge sur le second : quand l'un des deux est masque apres un envoi
			// reussi, une marge laisserait un blanc devant le survivant.
			. '.htsfree-optin-pied{margin:16px 0 0;display:flex;flex-wrap:wrap;'
			. 'align-items:center;gap:16px}'
			. '.htsfree-optin-plus-tard{font-size:12px;color:var(--hts-text-3,#6B7280);'
			. 'text-decoration:underline;text-underline-offset:2px}'
			. '.htsfree-optin-plus-tard:hover{color:var(--hts-text,#111827)}'
			// Meme piege que pour le formulaire : « plusTard.hidden = true » n'aurait
			// rien masque le jour ou une regle poserait un display sur ce lien.
			//
			// ⚠️ ET LE PIED EST DESORMAIS UN display:flex. Ce n'est plus une
			// hypothese d'avenir : sans les deux regles [hidden] ci-dessous, une
			// regle d'auteur posant un display sur ces liens battrait le
			// [hidden]{display:none} de la feuille du NAVIGATEUR, exactement comme
			// le formulaire l'a deja fait (voir plus haut). On garde les deux.
			. '.htsfree-optin-plus-tard[hidden]{display:none}'
			// v1.1.19 : LE REFUS EST UN VRAI BOUTON, « Not interested » (demande d'Eric :
			// une sortie franche plutot qu'un lien discret qu'on ne trouve pas).
			. '.htsfree-optin-jamais{display:inline-flex;align-items:center;height:34px;padding:0 16px;'
			. 'border:1px solid var(--hts-border,#e2e4e7);border-radius:var(--hts-radius-sm,8px);'
			. 'background:var(--hts-bg,#fff);font-size:13px;font-weight:600;color:var(--hts-text-2,#4B5563);'
			. 'text-decoration:none}'
			. '.htsfree-optin-jamais:hover{color:var(--hts-text,#111827);border-color:var(--hts-text-3,#9CA3AF)}'
			. '.htsfree-optin-jamais[hidden]{display:none}'
			. '.htsfree-optin-etat{margin:12px 0 0;font-size:13px;line-height:1.5;'
			. 'color:var(--hts-success-ink,#0F8A4C)}'
			. '.htsfree-optin-etat:empty{display:none}'
			. '.htsfree-optin-etat.est-erreur{color:var(--hts-danger-ink,var(--hts-danger,#b32d2e))}'
			// Mobile, et colonne etroite de wp-admin : le champ et le bouton
			// s'empilent au lieu de deborder.
			//
			// ⚠️ « flex:none » N'EST PAS DECORATIF. Le champ porte flex:1 1 220px
			// ci-dessus : dans une ligne, ces 220px sont une LARGEUR de base ; des
			// que la ligne passe en colonne, l'axe principal devient vertical et
			// les memes 220px deviennent une HAUTEUR. Mesure sur cet encart : un
			// champ e-mail de 240 pixels de haut sur telephone, vu a l'oeil et
			// invisible dans un banc. On remet donc le champ en taille naturelle.
			// LA MODALE. <dialog> est masque par defaut par le navigateur ; ouvert,
			// il se centre. On lui retire bordure et remplissage : la carte qu'il
			// contient porte deja les siens.
			. '.htsfree-optin-modale{border:0;padding:0;background:transparent;max-width:min(640px,calc(100vw - 32px));'
			. 'width:100%;box-shadow:var(--hts-shadow-lg,0 10px 15px -3px rgba(0,0,0,.08))}'
			. '.htsfree-optin-modale::backdrop{background:rgba(17,24,39,.55)}'
			. '.htsfree-optin-modale .htsfree-optin{margin:0;box-shadow:none}'
			. '@media (max-width:600px){'
			. '.htsfree-optin{padding:16px}'
			. '.htsfree-optin.notice{padding:16px}'
			. '.htsfree-optin-entete{margin:-16px -16px 0;padding:14px 16px;gap:14px}'
			. '.htsfree-optin-ligne{flex-direction:column;align-items:stretch;max-width:none}'
			. '.htsfree-optin-email{flex:none;width:100%;max-width:none}'
			. '.htsfree-optin-envoyer{width:100%;justify-content:center}}';
	}

	/**
	 * Le comportement.
	 *
	 * AUCUN onclick en ligne : un onclick s'execute en portee GLOBALE, et une
	 * fonction definie dans une IIFE y serait introuvable.
	 *
	 * ⚠️ ON NE TOUCHE JAMAIS a .checked depuis le code. La case vit dans un
	 * <label> : le navigateur bascule DEJA l'etat quand on clique dessus, et un
	 * « case.checked = ! case.checked » ajoute par nos soins produirait une
	 * DOUBLE bascule, c'est-a-dire une case qui ne reagit pas au clic. On se
	 * contente d'ECOUTER l'evenement change.
	 *
	 * ⚠️ PAS D'esc_js() SUR CES MESSAGES. esc_js() applique _wp_specialchars( ENT_COMPAT )
	 * AVANT d'echapper : une traduction contenant un GUILLEMET DOUBLE ressort en
	 * « &quot; » LITTERAL a l'ecran. Mesure sur ce fichier : « Entrez votre "adresse". »
	 * s'affichait « Entrez votre &quot;adresse&quot;. ». Le JavaScript reste valide,
	 * donc rien ne casse : le texte est simplement faux, et seulement dans les
	 * langues traduites — invisible pour un relecteur anglophone. Les traducteurs
	 * allemands et francais mettent des guillemets doubles couramment.
	 *
	 * On passe donc par wp_json_encode(), qui produit un litteral JavaScript exact.
	 * Les drapeaux HEX servent le contexte <script> : un « </script> » glisse dans
	 * une traduction sortirait de la balise, car wp_add_inline_script() n'echappe
	 * rien. JSON_HEX_TAG les rend en <, que le moteur JS relit correctement.
	 *
	 * @return string
	 */
	private function js() {
		$msg = wp_json_encode(
			array(
				'vide'      => __( 'Please enter your email address.', 'hack-the-seo' ),
				'coche'     => __( 'Please tick the box before sending.', 'hack-the-seo' ),
				'envoi'     => __( 'Sending...', 'hack-the-seo' ),
				'reseau'    => $this->message_reseau(),
				'generique' => $this->message_generique(),
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		/*
		 * wp_json_encode() rend false sur une chaine non-UTF8 (un .mo abime, par
		 * exemple). Coller ce false donnerait « var T = ; », une erreur de syntaxe
		 * qui tuerait TOUT le paquet « htsfree-inline » — donc aussi le JavaScript
		 * des autres modules, qui partagent cette poignee. On replie sur un objet
		 * vide : le bouton, l'envoi et le « Not now » continuent VRAIMENT de
		 * fonctionner (les deux noms d'action sont encodes a part, juste en
		 * dessous), et seules les cinq phrases d'etat sortent vides. Un encart muet vaut mieux
		 * qu'un encart mort, et infiniment mieux qu'une console rouge sur toute
		 * l'administration.
		 */
		if ( ! is_string( $msg ) || '' === $msg ) {
			$msg = '{}';
		}

		/*
		 * LES NOMS D'ACTION — ET DESORMAIS LES DEUX MODES — VOYAGENT A PART,
		 * ET C'EST LE POINT.
		 *
		 * Ils etaient dans le meme wp_json_encode() que les phrases traduites.
		 * Or ce sont des CONSTANTES DE CLASSE, pas des traductions : rien ne
		 * justifiait de les faire dependre de l'integrite d'un .mo. Le repli
		 * « T = {} » ci-dessus les emportait avec lui, et la propriete valait
		 * alors undefined : le POST partait avec « action=undefined »,
		 * admin-ajax repondait « 0 », et l'encart affichait « reseau
		 * injoignable » A CHAQUE CLIC, pour toujours. Le commentaire du repli
		 * promettait exactement l'inverse — « l'envoi et le Not now continuent
		 * de fonctionner » — donc personne ne serait venu chercher la.
		 *
		 * ⚠️ LE MODE DE REFUS SUIT LA MEME REGLE, ET C'EST DELIBERE. C'est une
		 * constante, pas une phrase : il n'a rien a faire dans T. S'il y etait,
		 * le repli l'emporterait et « Do not show this again » posterait
		 * « mode=undefined ». Le serveur relit toute valeur inconnue en 'later'
		 * (voir ajax_plus_tard) : le lien repondrait donc succes, la carte
		 * disparaitrait de l'ecran — et reviendrait quinze jours plus tard.
		 * Un refus definitif silencieusement degrade en report, sans la moindre
		 * erreur visible nulle part. C'est exactement la panne que le
		 * deplacement des noms d'action a deja corrigee une fois.
		 *
		 * Ces quatre valeurs sont de l'ASCII pur : leur encodage ne peut pas
		 * echouer sur une chaine non-UTF8. Le repli redevient ce qu'il annonce :
		 * cinq phrases vides, et un encart qui marche.
		 */
		$act = wp_json_encode(
			array(
				'envoi'  => self::ACTION_SUBMIT,
				'tard'   => self::ACTION_DISMISS,
				'mtard'  => self::MODE_LATER,
				'mnever' => self::MODE_NEVER,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( ! is_string( $act ) || '' === $act ) {
			$act = '{}';
		}

		return "(function(){
	var T = {$msg};
	var A = {$act};

	// TOUS les encarts, pas le premier. Le script est emis une seule fois pour
	// la requete, et trois emplacements partagent la meme classe : un
	// querySelector() simple aurait laisse le deuxieme encart sans ecouteur,
	// c'est-a-dire avec un bouton desactive a vie. Les emplacements ne se
	// croisent pas aujourd'hui (la carte ne sort ni sur les reglages ni dans le
	// parcours d'installation), mais rien ne le garantit demain.
	function brancher( boite ) {
		var champ    = boite.querySelector('.htsfree-optin-email');
		var accord   = boite.querySelector('.htsfree-optin-consent');
		var envoyer  = boite.querySelector('.htsfree-optin-envoyer');
		var plusTard = boite.querySelector('.htsfree-optin-plus-tard');
		var jamais   = boite.querySelector('.htsfree-optin-jamais');
		var etat     = boite.querySelector('.htsfree-optin-etat');
		var forme    = boite.querySelector('.htsfree-optin-form');
		var nonce    = boite.getAttribute('data-nonce') || '';
		var url      = boite.getAttribute('data-ajax') || '';
		var ctx      = boite.getAttribute('data-contexte') || '';
		var enCours  = false;

		// Un emplacement incomplet ne doit pas emporter les autres avec lui.
		// « plusTard » et « jamais » sont VOLONTAIREMENT absents des reglages :
		// ce sont les seuls a etre testes avant chaque usage.
		if ( ! champ || ! accord || ! envoyer || ! etat || ! forme ) { return; }

		function dire( texte, erreur ) {
			// « || '' » : jamais le mot « undefined » a l'ecran si T est retombe
			// sur l'objet vide du repli ci-dessus.
			etat.textContent = texte || '';
			etat.className = 'htsfree-optin-etat' + ( erreur ? ' est-erreur' : '' );
		}

		// GARDE NAVIGATEUR. Le bouton reste desactive tant que la case n'est pas
		// cochee. On LIT accord.checked, on ne l'ecrit jamais (piege de la double
		// bascule dans un <label>).
		function majBouton() { envoyer.disabled = enCours || ! accord.checked; }
		accord.addEventListener('change', majBouton);
		majBouton();

		function encode( o ) {
			var p = [];
			for ( var k in o ) {
				if ( Object.prototype.hasOwnProperty.call( o, k ) ) {
					p.push( encodeURIComponent(k) + '=' + encodeURIComponent(o[k]) );
				}
			}
			return p.join('&');
		}

		function poster( donnees, ok, ko ) {
			var xhr = new XMLHttpRequest();
			xhr.open('POST', url, true);
			xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
			xhr.onreadystatechange = function() {
				if ( 4 !== xhr.readyState ) { return; }
				var rep = null;
				try { rep = JSON.parse( xhr.responseText ); } catch ( e ) { rep = null; }
				if ( rep && typeof rep.success !== 'undefined' ) { ok( rep ); } else { ko(); }
			};
			xhr.onerror = ko;
			xhr.send( donnees );
		}

		function soumettre() {
			if ( enCours ) { return; }
			if ( ! accord.checked ) { dire( T.coche, true ); return; }
			var adresse = ( champ.value || '' ).replace(/^\\s+|\\s+$/g, '');
			if ( ! adresse ) { dire( T.vide, true ); champ.focus(); return; }

			enCours = true; majBouton(); dire( T.envoi, false );
			poster(
				encode({ action: A.envoi, nonce: nonce, email: adresse, consent: '1' }),
				function( rep ) {
					enCours = false; majBouton();
					var m = ( rep.data && rep.data.message ) ? rep.data.message : T.generique;
					if ( rep.success ) {
						dire( m, false );
						if ( 'reglages' === ctx ) {
							// L'ECRAN DES REGLAGES GARDE SON FORMULAIRE. C'est un
							// reglage permanent, pas une accroche : un site a
							// plusieurs administrateurs, et le suivant doit pouvoir
							// inscrire SON adresse sans recharger la page. On vide
							// le champ, rien de plus.
							//
							// ⚠️ ON NE TOUCHE PAS a accord.checked, meme ici. La
							// regle est absolue dans ce fichier, et une exception
							// « inoffensive » est exactement ce qui la fait sauter
							// ailleurs six mois plus tard.
							champ.value = '';
						} else {
							forme.hidden = true;
							if ( plusTard ) { plusTard.hidden = true; }
							// Le refus definitif n'a plus de sens une fois
							// l'inscription faite : l'etat vaut 'done', la carte
							// ne reviendra de toute facon jamais.
							if ( jamais ) { jamais.hidden = true; }
						}
					} else {
						dire( m, true );
					}
				},
				function() { enCours = false; majBouton(); dire( T.reseau, true ); }
			);
		}

		envoyer.addEventListener('click', soumettre);
		champ.addEventListener('keydown', function( e ) {
			if ( 13 === e.keyCode ) { e.preventDefault(); soumettre(); }
		});

		// LES DEUX REFUS PARTAGENT CE BRANCHEMENT, comme ils partagent l'action
		// cote serveur. Seul le mode change. Deux ecouteurs copies-colles
		// auraient diverge — ce fichier a deja paye ce prix avec son message de
		// succes, dedouble puis remis en commun.
		//
		// « mode » vient de A, jamais de T : voir le commentaire de js() cote
		// PHP. Si le repli « T = {} » se declenche, ces deux liens continuent de
		// poster le BON mode.
		function brancherRefus( lien, mode ) {
			if ( ! lien ) { return; }
			lien.addEventListener('click', function( e ) {
				e.preventDefault();
				poster(
					encode({ action: A.tard, nonce: nonce, mode: mode }),
					function( rep ) {
						if ( rep.success ) {
							if ( boite.parentNode ) { boite.parentNode.removeChild( boite ); }
						} else {
							dire( T.generique, true );
						}
					},
					function() { dire( T.reseau, true ); }
				);
			});
		}
		brancherRefus( plusTard, A.mtard );
		brancherRefus( jamais, A.mnever );
	}

	var boites = document.querySelectorAll('.htsfree-optin');
	for ( var i = 0; i < boites.length; i++ ) { brancher( boites[i] ); }

	/*
	 * LA MODALE, ouverte depuis « Premieres etapes ».
	 *
	 * showModal() apporte le piege a focus, Echap et le fond assombri. Un
	 * navigateur trop ancien pour <dialog> n'a pas showModal : on laisse alors
	 * le lien faire ce qu'il sait faire, aller a l'ecran des reglages, ou la
	 * meme section vit en permanence. Personne ne se retrouve devant un bouton
	 * mort.
	 */
	var modale = document.querySelector('.htsfree-optin-modale');
	var ouvreurs = document.querySelectorAll('[data-htsfree-optin-ouvrir]');
	for ( var o = 0; o < ouvreurs.length; o++ ) {
		(function( lien ) {
			lien.addEventListener('click', function( ev ) {
				if ( ! modale || typeof modale.showModal !== 'function' ) { return; }
				ev.preventDefault();
				modale.showModal();
				var champ = modale.querySelector('.htsfree-optin-email');
				if ( champ ) { champ.focus(); }
			});
		})( ouvreurs[o] );
	}
	/* Un clic sur le fond ferme : <dialog> ne le fait pas tout seul. */
	if ( modale ) {
		modale.addEventListener('click', function( ev ) {
			if ( ev.target === modale ) { modale.close(); }
		});
	}
})();";
	}

	/**
	 * LA CARTE, sur admin_notices. L'accroche.
	 *
	 * @return void
	 */
	public function peut_etre_afficher() {
		if ( ! $this->doit_afficher() ) {
			return;
		}
		$this->rendre( self::CTX_CARTE );
	}

	/**
	 * L'ECRAN DES REGLAGES. Toujours la.
	 *
	 * Point d'entree du chantier « reglages ». Signature figee par le contrat :
	 * statique, publique, sans argument, elle ECHOE.
	 *
	 * @return void
	 */
	public static function section_reglages() {
		self::instance()->rendre( self::CTX_REGLAGES );
	}

	/**
	 * LE BLOC DANS LE CORPS DE L'ECRAN « Robots IA ».
	 *
	 * Appele par admin/partials/visites-ia.php, apres les chiffres et apres
	 * l'action llms.txt. Aucun delai : c'est le seul emplacement visible le jour
	 * de l'installation, et c'est sa raison d'etre.
	 *
	 * QUATRE GARDES, ET LA TROISIEME EST LA DEMANDE EXPLICITE :
	 *   1. la capacite et le bac a sable — rendre() les revoit, on ne s'y fie
	 *      pas seulement, mais on evite d'allumer les assets pour rien ;
	 *   2. 'done'  : le guide a ete demande, l'offre n'a plus d'objet ;
	 *   3. 'never' : la personne a dit de ne plus le proposer ;
	 *   4. 'dismissed' : « Not now » vaut AUSSI ici, REPORT_JOURS jours durant.
	 *
	 * Les deux premiers etats sont DEFINITIFS ici, comme pour la carte.
	 * Contrairement a l'ecran des reglages, ce bloc ne rattrape rien : le
	 * formulaire permanent reste en bas des reglages, et c'est lui qui autorise
	 * ce definitif-ci.
	 *
	 * POURQUOI LA QUATRIEME GARDE (1.1.10). Jusqu'ici « Not now » ne taisait que
	 * la carte : quelqu'un qui avait repousse l'offre la retrouvait quand meme a
	 * CHAQUE ouverture de cet ecran, sans que rien ne le lui dise. Son refus ne
	 * valait que pour une surface sur deux — c'est la definition du « nagging »,
	 * et c'est la seule chose qu'un relecteur wp.org ou un utilisateur agace
	 * pouvait nous reprocher. Un refus vaut maintenant pour les DEUX surfaces,
	 * avec la meme fenetre et la meme borne que doit_afficher().
	 *
	 * Ce que cette garde NE change pas : le bloc reste visible le jour de
	 * l'installation. Elle ne s'arme qu'apres un refus explicite ; sans refus,
	 * aucun delai ne s'applique, et c'est toujours sa raison d'etre.
	 *
	 * @return void
	 */
	public static function section_ecran() {
		$instance = self::instance();
		if ( ! current_user_can( 'manage_options' ) || $instance->est_bac_a_sable() ) {
			return;
		}
		$etat = $instance->etat();
		if ( in_array( $etat['status'], array( 'done', 'never' ), true ) ) {
			return;
		}
		/*
		 * L'APERCU SAUTE CETTE FENETRE, comme il saute celle de doit_afficher().
		 * Sans cette echappatoire le bloc deviendrait intestable des le premier
		 * « Not now » — et les deux surfaces, qui doivent se comporter pareil,
		 * divergeraient. L'apercu ne saute toujours NI 'done' NI 'never' :
		 * ces deux-la sont testes plus haut, avant d'arriver ici.
		 */
		$apercu = isset( $_GET['htsfree_optin_apercu'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- affichage seul, aucune action, capacite deja verifiee.
			&& '1' === sanitize_key( wp_unslash( $_GET['htsfree_optin_apercu'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- idem.

		if ( ! $apercu && 'dismissed' === $etat['status'] ) {
			$fin = (int) $etat['time'] + ( self::REPORT_JOURS * DAY_IN_SECONDS );
			if ( time() < $fin ) {
				return;
			}
		}
		/*
		 * UNE SEULE SOLLICITATION PAR ECRAN, ici aussi (meme regle que la carte,
		 * voir doit_afficher()). Sans ce garde, l'ecran « Robots IA » montrait la
		 * demande d'avis au-dessus des chiffres ET ce bloc juste en dessous :
		 * deux demandes de part et d'autre du bandeau, remarque d'Eric du 16/12.
		 * L'avis passe devant ; le bloc revient des que l'avis est regle.
		 */
		if ( ! $apercu
			&& class_exists( 'HTSFree_Growth' )
			&& method_exists( 'HTSFree_Growth', 'va_solliciter' )
			&& HTSFree_Growth::va_solliciter()
		) {
			return;
		}
		$instance->rendre( self::CTX_ECRAN );
	}

	/**
	 * LA FIN DU PARCOURS DE PREMIER LANCEMENT. Une fois.
	 *
	 * Point d'entree du chantier « wizard ». Meme contrat.
	 *
	 * @return void
	 */
	/**
	 * L'ETAT DU GUIDE, POUR QUI DOIT S'Y ADAPTER SANS TOUCHER A CET ETAT.
	 *
	 * Lu par la carte « Premieres etapes » : elle coche son etape quand le guide
	 * a ete demande, et retire l'etape quand la personne a dit « ne plus me le
	 * proposer ». Sans ce point de lecture, elle devrait relire l'option en
	 * dupliquant le nom de la cle et la forme du tableau.
	 *
	 * @return string '' | 'done' | 'dismissed' | 'never'
	 */
	public static function etat_guide() {
		$etat = self::instance()->etat();
		return isset( $etat['status'] ) ? (string) $etat['status'] : '';
	}

	/**
	 * LA MODALE, ET SON DECLENCHEUR.
	 *
	 * Rendue une seule fois par page, a la suite de la carte « Premieres
	 * etapes ». Le bouton de l'etape porte data-htsfree-optin-ouvrir ; le
	 * JavaScript de ce module ouvre la boite.
	 *
	 * On emploie <dialog> du navigateur, PAS une surcouche maison : il apporte
	 * deja le piege a focus, la fermeture par Echap, l'inertie de la page
	 * derriere et le fond assombri (::backdrop). Une modale ecrite a la main
	 * rate presque toujours l'un des quatre, et le rate en silence pour qui
	 * navigue au clavier.
	 *
	 * @return void
	 */
	public static function modale() {
		$instance = self::instance();
		if ( ! current_user_can( 'manage_options' ) || $instance->est_bac_a_sable() ) {
			return;
		}
		$etat = $instance->etat();
		if ( in_array( $etat['status'], array( 'done', 'never' ), true ) ) {
			return;
		}
		?>
		<dialog class="htsfree-optin-modale" aria-label="<?php esc_attr_e( 'Do AI assistants quote your site?', 'hack-the-seo' ); ?>">
			<?php $instance->rendre( self::CTX_MODALE ); ?>
		</dialog>
		<?php
	}

	public static function etape_wizard() {
		$instance = self::instance();

		/*
		 * « Une fois » : le docbloc le promet, rendre() ne le tenait pas. Sans
		 * cette garde, quelqu'un qui s'est deja inscrit revoit le formulaire
		 * chaque fois qu'il repasse par le parcours. Les reglages, eux, gardent
		 * le formulaire visible meme apres une inscription, et c'est voulu :
		 * c'est le seul endroit ou l'on peut inscrire une seconde adresse.
		 *
		 * 'never' EST ICI POUR LA MEME RAISON QUE 'done'. Le parcours de premier
		 * lancement est une interruption, exactement comme la carte : quelqu'un
		 * qui a clique « Do not show this again » ne doit pas le retrouver a la
		 * fin du wizard. Sans cette ligne, le refus definitif ne serait definitif
		 * que sur DEUX des trois emplacements, et le troisieme reviendrait au
		 * pire moment — celui ou l'on croyait en avoir fini.
		 */
		$etat   = $instance->etat();
		$statut = isset( $etat['status'] ) ? $etat['status'] : '';
		if ( 'done' === $statut || 'never' === $statut ) {
			return;
		}

		$instance->rendre( self::CTX_WIZARD );
	}

	/**
	 * L'instance que servent les deux points d'entree statiques.
	 *
	 * @return HTSFree_Optin
	 */
	private static function instance() {
		if ( ! ( self::$instance instanceof self ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * LE FORMULAIRE, UNE SEULE FOIS, POUR LES TROIS EMPLACEMENTS.
	 *
	 * Ce qui change d'un emplacement a l'autre tient en trois lignes : le
	 * conteneur (une notice pour la carte, une carte du design system pour les
	 * deux autres), la presence du lien « Not now », et la ligne de confirmation
	 * quand l'etat vaut 'done'. Tout le reste est commun — et doit le rester :
	 * ce fichier a deja montre ce que coute un texte dedouble.
	 *
	 * @param string $contexte Une des trois constantes CTX_*.
	 * @return void
	 */
	private function rendre( $contexte ) {
		/*
		 * LES DEUX GARDES DU CONTRAT, ici et pas chez les appelants. Un partial
		 * qui oublierait de verifier la capacite, ou un ecran de reglages
		 * atteint depuis le bac a sable de wordpress.org, ne doivent pas
		 * dependre de la vigilance de l'appelant : la meme adresse de tiers
		 * partirait, par une autre porte.
		 */
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( $this->est_bac_a_sable() ) {
			return;
		}

		$contexte = in_array( $contexte, array( self::CTX_CARTE, self::CTX_REGLAGES, self::CTX_WIZARD, self::CTX_MODALE, self::CTX_ECRAN ), true )
			? $contexte
			: self::CTX_CARTE;
		$carte    = ( self::CTX_CARTE === $contexte );

		/*
		 * FILET. Le CSS et le JS partent normalement d'admin_enqueue_scripts.
		 * Si ce module etait un jour accroche APRES le declenchement de ce
		 * crochet, l'encart sortirait quand meme ici — mais sans JavaScript,
		 * donc avec un bouton desactive a vie et un lien « Not now » inerte.
		 * Un encart mort ne se voit pas dans un banc : on le rattrape ici.
		 * htsfree_inline_js() sait ouvrir une poignee tardive, le script part
		 * alors en pied de page au lieu de l'en-tete, et tout fonctionne.
		 *
		 * Et c'est la SEULE voie pour les reglages et le wizard : leurs ecrans
		 * sont exclus de doit_afficher(), donc assets() s'y tait.
		 */
		$this->assets_forcees();

		// is-dismissible : un relecteur cherche cette classe sur chaque notice.
		// La fermeture ENREGISTREE passe par « Not now ». Les deux autres
		// emplacements ne sont pas des notices : ni croix, ni classes du coeur.
		$classes = $carte
			? 'notice notice-info is-dismissible htsfree-optin htsfree-optin--carte'
			: 'htsfree-optin htsfree-optin--' . $contexte;

		$etat = $this->etat();
		$fait = ( 'done' === $etat['status'] );
		?>
		<div class="<?php echo esc_attr( $classes ); ?>"
			data-contexte="<?php echo esc_attr( $contexte ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>"
			data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">

			<?php
			/*
			 * L'EN-TETE : un bandeau teinte de la couleur GEO du design system, une
			 * COUVERTURE de livre blanc dessinee en CSS (l'oeil voit ce qu'il va
			 * recevoir : une page, pas une lettre), puis le titre et la phrase.
			 *
			 * L'icone est « book », pas « mail » : on offre un guide pour se former
			 * au GEO et aux IA, pas une inscription a une lettre d'information. Le
			 * premier essai avec une enveloppe se lisait « newsletter » — remarque
			 * du dirigeant, sur l'apercu. La couverture ne porte AUCUN texte : pas
			 * de chaine a traduire, et rien qui puisse mentir sur le contenu.
			 */
			$icone = ( class_exists( 'HTSFree_DS' ) && method_exists( 'HTSFree_DS', 'icon' ) )
				? HTSFree_DS::icon( 'book', 20, 'var(--hts-geo-text,#4F46E5)', '1.8' )
				: '';
			?>
			<div class="htsfree-optin-entete">
				<div class="htsfree-optin-couv" aria-hidden="true">
					<div class="htsfree-optin-couv-page">
						<?php if ( '' !== $icone ) : ?><span class="htsfree-optin-icone"><?php echo $icone; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG construit par le design system, attributs deja echappes. ?></span><?php endif; ?>
						<i></i><i></i><i></i>
					</div>
				</div>
				<div class="htsfree-optin-texte">
					<p class="htsfree-optin-titre">
						<?php esc_html_e( 'Do AI assistants quote your site?', 'hack-the-seo' ); ?>
					</p>
					<p class="htsfree-optin-phrase">
						<?php esc_html_e( 'The guide that shows what GPTBot and ClaudeBot pick up on your site, what they ignore, and the settings that change their answer.', 'hack-the-seo' ); ?>
					</p>
				</div>
			</div>
			<?php
			/*
			 * DEJA DEMANDE, ET LE FORMULAIRE RESTE UTILISABLE.
			 *
			 * La carte, elle, ne revient jamais dans ce cas : doit_afficher()
			 * l'a deja arretee. Mais un reglage n'est pas une accroche. Un site
			 * a plusieurs administrateurs, et le suivant a le droit d'inscrire
			 * SON adresse. Ce n'est pas un contournement de l'etat 'done' :
			 * c'est le comportement attendu d'un reglage permanent.
			 */
			if ( $fait ) {
				?>
				<p class="htsfree-optin-fait">
					<?php esc_html_e( 'The guide has already been requested from this site. You can request it for another address below.', 'hack-the-seo' ); ?>
				</p>
				<?php
			}

			/*
			 * PAS de <form>. Sans JavaScript, un <form> sans action reposterait
			 * la page d'administration courante en POST : au mieux un rechargement
			 * inutile, au pire un ecran qui reagit a un POST qu'il n'attendait pas.
			 * Ici, sans JavaScript, il ne se passe simplement rien.
			 */
			?>
			<div class="htsfree-optin-form">

				<?php
				/*
				 * LE CHAMP ET LE BOUTON, SUR LA MEME LIGNE. La case a cocher etait
				 * COINCEE ENTRE LES DEUX : c'est ce qui rendait l'encart illisible
				 * des que la traduction s'allongeait. Elle a maintenant sa ligne.
				 *
				 * Le champ n'est pas rendu par HTSFree_DS::input() : ce composant
				 * ne laisse passer que les attributs data-*, il avalerait donc
				 * l'aria-label et l'autocomplete. On ecrit l'element a la main, en
				 * portant la classe du design system pour l'apparence.
				 */
				?>
				<div class="htsfree-optin-ligne">
					<input type="email"
						class="hts-ds-input htsfree-optin-email"
						autocomplete="email"
						aria-label="<?php esc_attr_e( 'Email address', 'hack-the-seo' ); ?>"
						placeholder="<?php esc_attr_e( 'you@example.com', 'hack-the-seo' ); ?>">

					<?php
					// ⚠️ HTSFree_DS::button() rend TOUJOURS un <button> : c'est
					// exactement ce qu'il faut ici (aucun href, rien a naviguer).
					// « disabled » est pose des le rendu : la garde navigateur tient
					// donc AVANT meme que le JavaScript ne soit execute.
					$bouton = array(
						'type'     => 'button',
						'class'    => 'htsfree-optin-envoyer',
						'disabled' => 'disabled',
					);
					if ( class_exists( 'HTSFree_DS' ) && method_exists( 'HTSFree_DS', 'button' ) ) {
						// Sortie deja echappee par le composant.
						echo HTSFree_DS::button( __( 'Get the guide', 'hack-the-seo' ), 'geo', 'md', $bouton ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					} else {
						?>
						<button type="button" class="button button-primary htsfree-optin-envoyer" disabled="disabled">
							<?php esc_html_e( 'Get the guide', 'hack-the-seo' ); ?>
						</button>
						<?php
					}
					?>
				</div>

				<?php
				/*
				 * LA CASE VIENT SOUS LA LIGNE CHAMP + BOUTON, sur sa propre ligne.
				 * C'est l'ordre choisi par le dirigeant sur l'apercu (un essai l'avait
				 * remontee au-dessus). Le bouton reste desactive tant qu'elle n'est
				 * pas cochee : son etat desactive est DESSINE (opacite, curseur, voir
				 * css()) pour se lire « en attente de la case », jamais « casse ».
				 *
				 * NON COCHEE PAR DEFAUT, et le libelle dit LES DEUX choses : le
				 * guide et la lettre d'information. Une case pre-cochee, ou un
				 * libelle qui ne mentionnerait que le guide, ne serait pas un
				 * consentement.
				 */
				?>
				<label class="htsfree-optin-accord">
					<input type="checkbox" class="htsfree-optin-consent" value="1">
					<span><?php echo esc_html( $this->libelle_consentement() ); ?></span>
				</label>


				<p class="htsfree-optin-legal">
					<?php
					/*
					 * LA MENTION NOMME TOUJOURS LES DEUX DESTINATAIRES : Hack The
					 * SEO ET Klaviyo. La fiche wordpress.org les declare tous les
					 * deux ; une interface qui n'en nommerait qu'un la
					 * contredirait. Le detail vit derriere le lien.
					 *
					 * ⛔ « Nothing else is sent » A ETE RETIREE DE CETTE PHRASE, NE
					 *    PAS LA REMETTRE.
					 *
					 * Elle etait exacte et parlait du CONTENU DE LA REQUETE : pas
					 * d'URL de site, pas de nom, aucune statistique. Mais posee la,
					 * juste sous une case a cocher qui promet une lettre
					 * d'information, elle se lit « nous ne vous enverrons rien
					 * d'autre » — donc comme l'engagement inverse de celui que la
					 * case vient de prendre. Ce n'est pas une hypothese de
					 * relecteur : c'est la lecture qu'en a faite le dirigeant de
					 * l'editeur, qui connait pourtant le produit. Un utilisateur
					 * n'aura pas plus de contexte que lui.
					 *
					 * La phrase reste dans readme.txt, ou le contexte enumere juste
					 * avant les six champs envoyes : elle y est sans ambiguite.
					 *
					 * Un vrai <a> : HTSFree_DS::button() avalerait le href.
					 * Ce lien ne passe VOLONTAIREMENT pas par HTSFree_Attribution :
					 * une phrase de confidentialite ne peut pas porter elle-meme des
					 * parametres de suivi.
					 *
					 * L'ONGLET ANNONCE AUX LECTEURS D'ECRAN. target="_blank" fait
					 * changer de contexte sans prevenir : quelqu'un qui navigue a la
					 * voix perd sa page et ne sait pas pourquoi. La convention de
					 * WordPress est un span.screen-reader-text A L'INTERIEUR du lien
					 * — invisible a l'oeil, lu a la suite du libelle. La classe est
					 * fournie par la feuille du coeur (common.css), presente sur
					 * tout ecran de wp-admin : on n'en redefinit pas une copie ici,
					 * deux definitions concurrentes de screen-reader-text finissent
					 * toujours par se contredire.
					 *
					 * L'espace qui ouvre le span est DANS LE BALISAGE, pas dans la
					 * chaine traduite : un espace en bord de msgid se perd a la
					 * relecture, et « Privacy policy(opens in a new tab) » serait lu
					 * d'un seul tenant.
					 */
					printf(
						'%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s<span class="screen-reader-text"> %4$s</span></a>',
						esc_html__( 'Your address is handled by Hack The SEO and Klaviyo, our email tool.', 'hack-the-seo' ),
						esc_url( self::PRIVACY_URL ),
						esc_html__( 'Privacy policy', 'hack-the-seo' ),
						esc_html__( '(opens in a new tab)', 'hack-the-seo' )
					);
					?>
				</p>
			</div>

			<?php
			/*
			 * LES DEUX NIVEAUX DE REFUS, COTE A COTE.
			 *
			 *   « Not now »             reporte la carte de REPORT_JOURS jours ;
			 *   « Do not show this again » la retire definitivement.
			 *
			 * Le second est volontairement PLUS DISCRET (voir css()) : c'est une
			 * porte de sortie, pas une proposition. La mettre au meme poids que
			 * « Not now » reviendrait a suggerer le refus definitif a quelqu'un
			 * qui voulait seulement gagner du temps.
			 *
			 * 🔑 POURQUOI UN REFUS DEFINITIF EST ACCEPTABLE ICI, ET PAS AILLEURS.
			 *
			 * Ces deux liens ne retirent QUE l'interruption. La section des
			 * reglages, elle, reste entiere dans les deux cas — c'est ce qui rend
			 * « Do not show this again » tenable plutot que frustrant. « Ne plus me
			 * le proposer » veut dire « ne m'interromps plus », jamais
			 * « retire-moi la fonction » : personne ne demande a perdre l'acces a
			 * quelque chose, on demande a ne plus etre sollicite. Un ecran de
			 * reglages est un endroit ou l'on va DELIBEREMENT ; il ne peut donc
			 * pas interrompre, et il n'y a rien a y refuser. C'est le rattrapage,
			 * et c'est la moitie du raisonnement qui autorise l'autre : sans lui,
			 * un clic malheureux fermerait la porte pour de bon, et il faudrait
			 * remettre un delai a la place du definitif.
			 *
			 * D'ou l'absence des DEUX liens sur l'ecran des reglages : il n'y a ni
			 * rien a y reporter, ni rien a y refuser.
			 */
			if ( self::CTX_REGLAGES !== $contexte && self::CTX_MODALE !== $contexte ) {
				?>
				<p class="htsfree-optin-pied">
					<?php // v1.1.19 : le refus definitif devient un vrai bouton (demande d'Eric). ?>
					<a href="#" class="htsfree-optin-jamais"><?php esc_html_e( 'Not interested', 'hack-the-seo' ); ?></a>
					<a href="#" class="htsfree-optin-plus-tard"><?php esc_html_e( 'Not now', 'hack-the-seo' ); ?></a>
				</p>
				<?php
			}
			?>

			<p class="htsfree-optin-etat" role="status" aria-live="polite"></p>
		</div>
		<?php
	}

	/* =====================================================================
	 * 4. Les gestionnaires AJAX
	 * ================================================================== */

	/** @return string Reseau injoignable. Jamais un code HTTP nu. */
	private function message_reseau() {
		return __( 'We could not reach hacktheseo.com. Please try again in a moment.', 'hack-the-seo' );
	}

	/** @return string Repli quand la reponse n'entre dans aucun cas du contrat. */
	private function message_generique() {
		return __( 'Something went wrong. Please try again in a moment.', 'hack-the-seo' );
	}

	/**
	 * LA VERITE DU DOUBLE OPT-IN, en un seul endroit.
	 *
	 * Rien n'est envoye tant que la personne n'a pas clique dans le mail de
	 * confirmation : ce message ne doit donc jamais dire « guide envoye ».
	 *
	 * Il a longtemps eu DEUX appelants — la reponse d'un envoi reussi et celle
	 * d'une soumission deja servie — et les deux litteraux avaient diverge :
	 * l'un des deux s'etait remis a mentir sans que personne ne le voie. C'est
	 * ce qui a fait de ce texte une methode. Le second appelant a disparu avec
	 * le court-circuit sur 'done' (voir ajax_soumettre) ; la methode reste, elle
	 * a deja prouve son utilite.
	 *
	 * @return string
	 */
	private function message_succes() {
		return __( 'Almost done. Check your inbox and click the confirmation link, then the guide is on its way.', 'hack-the-seo' );
	}

	/**
	 * Traduit une erreur du contrat en une phrase humaine.
	 *
	 * Un code HTTP nu n'apprend rien a un editeur de site : chaque cas du
	 * contrat a sa phrase, et tout cas inconnu tombe sur le repli generique.
	 *
	 * @param string $code Cle d'erreur rendue par la route.
	 * @return string
	 */
	private function message_erreur( $code ) {
		switch ( (string) $code ) {
			case 'invalid_email':
				return __( 'That email address does not look valid. Please check it and try again.', 'hack-the-seo' );
			case 'consent_required':
				return __( 'Please tick the box before sending.', 'hack-the-seo' );
			case 'rate_limited':
				return __( 'Too many requests right now. Please wait a few minutes and try again.', 'hack-the-seo' );
			case 'upstream_failed':
				return __( 'Our email provider refused the request. Please try again in a few minutes.', 'hack-the-seo' );
			case 'not_configured':
				return __( 'The guide cannot be sent right now. Please try again later.', 'hack-the-seo' );
			case 'bad_request':
			default:
				return $this->message_generique();
		}
	}

	/**
	 * Vrai si toutes les valeurs de $_POST sont scalaires.
	 *
	 * Un « email[]=a&email[]=b » fait rendre un TABLEAU a $_POST['email'] :
	 * trim() et sanitize_email() emettent alors une notice et rendent une chaine
	 * vide, ou pire selon la version de PHP. On refuse la requete entiere plutot
	 * que de nettoyer champ par champ.
	 *
	 * @return bool
	 */
	private function tous_scalaires() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- le nonce est verifie par l'appelant avant cet appel ; on n'inspecte ici que la FORME des valeurs.
		foreach ( (array) $_POST as $valeur ) {
			if ( ! is_scalar( $valeur ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Locale a servir au guide. get_user_locale() rend la langue choisie par
	 * l'administrateur, qui peut differer de celle du site.
	 *
	 * @return string
	 */
	private function locale() {
		if ( function_exists( 'get_user_locale' ) ) {
			return (string) get_user_locale();
		}
		return (string) get_locale();
	}

	/**
	 * Soumission de l'encart.
	 *
	 * @return void
	 */
	public function ajax_soumettre() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'hack-the-seo' ) ) );
		}

		// GARDE SERVEUR du bac a sable. La garde d'affichage ne suffit pas : dans
		// le bac a sable, un visiteur anonyme est administrateur et dispose d'un
		// nonce valide, il pourrait donc appeler cette action directement.
		if ( $this->est_bac_a_sable() ) {
			wp_send_json_error( array( 'message' => __( 'This is a demo site. The guide cannot be requested from here.', 'hack-the-seo' ) ) );
		}

		/*
		 * ⛔ IL Y AVAIT ICI UN COURT-CIRCUIT SUR 'done'. IL A ETE RETIRE.
		 *    NE PAS LE REMETTRE SANS LIRE CE QUI SUIT.
		 *
		 * Ce qu'il faisait : si l'etat valait 'done', l'action repondait le
		 * message de succes SANS RIEN ENVOYER. Pourquoi il avait ete ajoute :
		 * le formulaire restait a l'ecran apres un envoi reussi — l'attribut
		 * hidden etait battu par le display:flex de notre propre feuille — donc
		 * un second clic repartait vers hacktheseo.com. C'etait un pansement sur
		 * un defaut de CSS.
		 *
		 * Ce defaut est corrige depuis, dans css() : la regle
		 * « .htsfree-optin-form[hidden]{display:none} » masque bel et bien le
		 * formulaire. Le pansement, lui, avait deux couts reels :
		 *   - il empechait d'inscrire une DEUXIEME adresse depuis le meme site,
		 *     ce qui est l'usage normal d'un site a plusieurs administrateurs et
		 *     la raison d'etre de la section permanente des reglages ;
		 *   - il rendait le module intestable : une fois 'done' pose, plus rien
		 *     ne partait jamais, quel que soit l'ecran.
		 *
		 * Ce qui protege reellement contre l'abus n'a pas bouge et ne depend pas
		 * de cette ligne : la capacite manage_options, le nonce, la garde du bac
		 * a sable ci-dessus, et la limitation de debit de la route distante
		 * (reponse 'rate_limited', traduite en clair par message_erreur()).
		 *
		 * L'etat 'done' continue de servir a UNE chose, et elle est intacte :
		 * LA CARTE NE REVIENT JAMAIS (voir doit_afficher()).
		 */

		if ( ! $this->tous_scalaires() ) {
			wp_send_json_error( array( 'message' => $this->message_erreur( 'bad_request' ) ) );
		}

		/*
		 * L'ADRESSE, ET POURQUOI LA COMPARAISON EST STRICTE.
		 *
		 * sanitize_email() ne valide pas : il MUTE, et en silence. Donne
		 * « jean dupont@exemple.com », il rend « jeandupont@exemple.com » —
		 * l'adresse d'une AUTRE personne, parfaitement valide, a qui nous
		 * enverrions un mail de confirmation qu'elle n'a jamais demande. La
		 * comparaison $email !== $brut est ce qui rattrape cela : toute
		 * transformation, si petite soit-elle, fait echouer la requete au lieu
		 * de la faire aboutir sur la mauvaise personne.
		 */
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- valeur brute VOLONTAIRE : elle est comparee a sa version nettoyee juste apres, et n'est jamais affichee ni stockee.
		$brut  = isset( $_POST['email'] ) ? trim( (string) wp_unslash( $_POST['email'] ) ) : '';
		$email = sanitize_email( $brut );
		if ( '' === $email || $email !== $brut || ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => $this->message_erreur( 'invalid_email' ) ) );
		}

		// LA CASE. Garde navigateur ET garde serveur : la premiere est une
		// commodite, la seconde est la seule qui compte.
		$accord = isset( $_POST['consent'] ) ? strtolower( trim( (string) wp_unslash( $_POST['consent'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compare a une liste blanche de litteraux.
		if ( ! in_array( $accord, array( '1', 'true', 'on', 'yes' ), true ) ) {
			wp_send_json_error( array( 'message' => $this->message_erreur( 'consent_required' ) ) );
		}

		/*
		 * PREUVE DE CONSENTEMENT, ECRITE AVANT L'APPEL SORTANT.
		 *
		 * Si le reseau tombe entre l'ecriture et la reponse, la preuve existe
		 * quand meme : c'est le sens d'une preuve. On y met la version du texte,
		 * l'heure GMT et le LIBELLE EXACT qui etait affiche — pas une reference,
		 * le texte lui-meme, sinon un changement de formulation rendrait la
		 * preuve illisible.
		 *
		 * On n'y met PAS l'adresse e-mail. Elle n'a rien a faire dans la base du
		 * client : elle est chez nous et chez Klaviyo, et nulle part ailleurs.
		 *
		 * Le status reste vide a ce stade. Il ne passe a 'done' qu'apres un
		 * ok:true : sans quoi une panne reseau condamnerait l'utilisateur a ne
		 * jamais revoir l'encart, pour un guide qu'il n'a jamais recu.
		 *
		 * ⚠️ ET ON NE TOUCHE PAS A 'time' ICI. 'time' n'horodate pas le
		 * consentement (c'est le role de consent_time_gmt) : c'est la borne de
		 * depart de la fenetre de report du « Not now ». Le remettre a maintenant
		 * ANNULAIT l'intention ci-dessus dans le seul cas qui compte : quelqu'un
		 * qui avait reporte, qui revoit l'encart une fois REPORT_JOURS passes,
		 * qui saisit son adresse, et dont la requete echoue. Le status restait
		 * 'dismissed', mais la fenetre repartait pour REPORT_JOURS jours —
		 * l'encart disparaissait a nouveau, pour un guide qu'il n'a toujours pas
		 * recu. Mesure sur ce fichier : doit_afficher() rendait false juste
		 * apres l'echec. (Ce commentaire citait « 61 » et « 60 jours » du temps
		 * ou le report en durait 60 : on ne remet pas de nombre en dur ici, il
		 * redeviendrait faux au prochain reglage de REPORT_JOURS.)
		 */
		$res = $this->inscrire( $email, $this->libelle_consentement(), self::CONSENT_VERSION );
		if ( ! empty( $res['ok'] ) ) {
			wp_send_json_success( array( 'message' => $this->message_succes() ) );
		}
		if ( ! empty( $res['reseau'] ) ) {
			wp_send_json_error( array( 'message' => $this->message_reseau() ) );
		}
		wp_send_json_error( array( 'message' => $this->message_erreur( (string) $res['code'] ) ) );
	}

	/**
	 * v1.1.19 : L'INSCRIPTION ELLE-MEME, commune a l'encart (AJAX) et a la case de
	 * l'assistant de configuration. L'appelant a deja verifie l'adresse et le
	 * consentement ; on enregistre ici CE QUI a ete accepte (libelle et version),
	 * AVANT tout appel, puis on transmet.
	 *
	 * @param string $email   Adresse deja validee.
	 * @param string $texte   Libelle exact du consentement donne.
	 * @param string $version Version de ce libelle.
	 * @return array{ok:bool,code:string,reseau:bool}
	 */
	private function inscrire( $email, $texte, $version ) {
		$etat                     = $this->etat();
		$etat['consent_version']  = (string) $version;
		$etat['consent_time_gmt'] = gmdate( 'Y-m-d H:i:s' );
		$etat['consent_text']     = (string) $texte;
		update_option( self::OPT_STATE, $etat, false );

		$charge = array(
			'email'           => $email,
			'consent'         => true,
			'consent_version' => (string) $version,
			'source'          => self::SOURCE,
			'plugin_version'  => defined( 'HTSFREE_VERSION' ) ? HTSFREE_VERSION : '',
			'locale'          => $this->locale(),
		);

		$reponse = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( $charge ),
				'user-agent'  => 'Hack The SEO',
			)
		);
		if ( is_wp_error( $reponse ) ) {
			return array( 'ok' => false, 'code' => '', 'reseau' => true );
		}

		$code = (int) wp_remote_retrieve_response_code( $reponse );
		$corp = json_decode( (string) wp_remote_retrieve_body( $reponse ), true );
		if ( 200 === $code && is_array( $corp ) && ! empty( $corp['ok'] ) ) {
			$etat['status'] = 'done';
			$etat['time']   = time();
			update_option( self::OPT_STATE, $etat, false );
			return array( 'ok' => true, 'code' => '', 'reseau' => false );
		}
		$code_erreur = ( is_array( $corp ) && isset( $corp['error'] ) && is_scalar( $corp['error'] ) ) ? (string) $corp['error'] : '';
		return array( 'ok' => false, 'code' => $code_erreur, 'reseau' => false );
	}

	/**
	 * v1.1.19 : la case de l'assistant peut-elle etre proposee ? Pas dans le bac a
	 * sable de wordpress.org (voir est_bac_a_sable), ni apres une inscription ou un
	 * refus definitif.
	 *
	 * @return bool
	 */
	public static function case_assistant_proposable() {
		$moi = self::instance();
		return current_user_can( 'manage_options' )
			&& ! $moi->est_bac_a_sable()
			&& ! in_array( self::etat_guide(), array( 'done', 'never' ), true );
	}

	/**
	 * v1.1.19 : libelle EXACT de la case de l'assistant (enregistre comme preuve
	 * du consentement).
	 *
	 * @param string $email Adresse de la personne connectee.
	 * @return string
	 */
	public static function libelle_assistant( $email ) {
		return sprintf(
			/* translators: %s: email address of the logged-in user. */
			__( 'Send GEO tips to %s: the guide to get quoted by AI assistants. No spam, one click to unsubscribe.', 'hack-the-seo' ),
			$email
		);
	}

	/**
	 * v1.1.19 : inscription depuis la case de l'assistant (case cochee, formulaire
	 * enregistre avec son nonce, capacite verifiee par l'appelant et ici).
	 *
	 * @param string $email Adresse de la personne connectee.
	 * @return bool
	 */
	public static function inscrire_depuis_assistant( $email ) {
		if ( ! self::case_assistant_proposable() ) {
			return 'done' === self::etat_guide();
		}
		$email = sanitize_email( (string) $email );
		if ( '' === $email || ! is_email( $email ) ) {
			return false;
		}
		$res = self::instance()->inscrire( $email, self::libelle_assistant( $email ), self::CONSENT_VERSION_ASSISTANT );
		return ! empty( $res['ok'] );
	}

	/**
	 * LES DEUX REFUS, PAR UN SEUL CHEMIN.
	 *
	 *   mode=later (defaut) : « Not now ». La carte se tait REPORT_JOURS jours.
	 *   mode=never          : « Do not show this again ». Elle ne revient jamais.
	 *
	 * Un seul gestionnaire, donc un seul endroit ou le nonce, la capacite et le
	 * bac a sable sont verifies. C'est tout l'interet du parametre : le second
	 * niveau de refus n'ajoute aucune porte a surveiller.
	 *
	 * @return void
	 */
	public function ajax_plus_tard() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'hack-the-seo' ) ) );
		}
		if ( $this->est_bac_a_sable() ) {
			wp_send_json_error( array( 'message' => __( 'This is a demo site. The guide cannot be requested from here.', 'hack-the-seo' ) ) );
		}

		/*
		 * LE MODE, VALIDE ICI ET NULLE PART AILLEURS.
		 *
		 * Ecrit a l'envers a dessein : SEUL le litteral 'never' obtient le refus
		 * definitif, tout le reste retombe sur 'later'. Une liste blanche a deux
		 * entrees se serait relue pareil, mais la forme choisie rend la faute
		 * impossible : un mode absent, mal orthographie, ou parti en
		 * « mode=undefined » parce qu'un repli JavaScript l'a emporte, donne un
		 * simple report — le moins destructeur des deux. L'inverse aurait fait
		 * disparaitre la carte pour toujours sur une faute de frappe.
		 *
		 * is_scalar() d'abord : « mode[]=never » ferait rendre un TABLEAU a
		 * $_POST['mode'], et (string) sur un tableau emet une notice et rend
		 * « Array ». Meme raisonnement que tous_scalaires() plus haut.
		 */
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compare a un litteral unique, jamais affiche ni stocke tel quel.
		$brut = ( isset( $_POST['mode'] ) && is_scalar( $_POST['mode'] ) ) ? (string) wp_unslash( $_POST['mode'] ) : '';
		$mode = ( self::MODE_NEVER === strtolower( trim( $brut ) ) ) ? self::MODE_NEVER : self::MODE_LATER;

		/*
		 * ⚠️ UN REFUS NE PEUT QUE RENFORCER LE SILENCE, JAMAIS LE DESSERRER.
		 *
		 * 'done' d'abord, et pour la raison connue : il porte la preuve de
		 * consentement, et la carte ne revient de toute facon jamais dans cet
		 * etat. L'ecraser ne changerait rien a l'ecran et perdrait une
		 * information.
		 *
		 * 'never' ensuite — ET CE CAS N'EST PAS THEORIQUE. Deux onglets de
		 * wp-admin ouverts sur un ecran du plugin, c'est ordinaire. On clique
		 * « Do not show this again » dans le premier ; le second, charge AVANT,
		 * affiche encore sa carte, donc encore son « Not now ». Un clic dessus
		 * — par reflexe, ou juste pour faire disparaitre l'encart — repassait le
		 * statut a 'dismissed' : le refus DEFINITIF redevenait un report de
		 * REPORT_JOURS jours, sans la moindre erreur visible. Mesure faite avant
		 * correction : status 'never', puis 'dismissed', puis carte de retour au
		 * seizieme jour.
		 *
		 * On n'ecrit donc que si le nouvel etat ne DESSERRE pas l'ancien. Un
		 * 'never' repose sur un 'never' se reecrit sans effet visible : c'est
		 * voulu, l'idempotence coute moins cher qu'une exception de plus.
		 */
		$etat     = $this->etat();
		$statut   = $etat['status'];
		$desserre = ( 'done' === $statut )
			|| ( 'never' === $statut && self::MODE_NEVER !== $mode );

		if ( ! $desserre ) {
			$etat['status'] = ( self::MODE_NEVER === $mode ) ? 'never' : 'dismissed';
			$etat['time']   = time();
			update_option( self::OPT_STATE, $etat, false );
		}

		wp_send_json_success( array( 'message' => '' ) );
	}
}

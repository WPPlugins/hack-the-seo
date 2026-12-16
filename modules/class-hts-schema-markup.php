<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS Schema Markup — Full Takeover + types manuels
 *
 * HTS gère TOUS les schemas JSON-LD. Le concurrent est désactivé via HTS_Compat.
 *
 * Schemas générés :
 *   GLOBAL (toutes pages) :
 *   - Organization    → Identité du site (logo, social, contact)
 *   - WebSite         → SearchAction (sitelinks search box)
 *
 *   POSTS (is_singular post) :
 *   - Article         → Complet (author, dates, image, publisher, wordCount, about, mentions)
 *   - FAQPage         → Détecté depuis le contenu (H3?, details/summary, Gutenberg blocks)
 *   - HowTo           → Détecté depuis les étapes numérotées
 *   - VideoObject     → Détecté depuis les embeds YouTube/Vimeo
 *   - ItemList        → Détecté depuis les listicles
 *   - Speakable       → Optimisation voix + citations IA
 *
 *   SCHEMA PRO (sélection manuelle par post, meta box éditeur) :
 *   - Product         → Prix, marque, SKU/GTIN, note, disponibilité
 *   - LocalBusiness   → Adresse, geo, horaires, sous-types (Restaurant, Store…)
 *   - Event           → Dates, lieu, statut, billetterie
 *   - Course          → Organisme, mode (online/présentiel), langue, prix
 *   - Recipe          → Ingrédients, temps, portions, nutrition, étapes auto-detect
 *   - JobPosting      → Contrat, salaire, télétravail, entreprise, date limite
 *
 *   PAGES (is_singular page) :
 *   - WebPage         → Avec Speakable
 *   - Types manuels   → Même sélection manuelle disponible
 *
 *   BREADCRUMBS :
 *   - BreadcrumbList  → Géré par class-hts-breadcrumbs.php (pas dupliqué ici)
 *
 * @since 3.3.0 — Full takeover rewrite
 * @since 5.0.0 — Schema: 6 nouveaux types manuels + meta box éditeur
 */

class HTSFree_Schema_Markup {

    /* ══════════════════════════════════════════════
     *  SCHEMA PRO — Constants
     * ══════════════════════════════════════════════ */

    const META_TYPE = '_hts_schema_type';     // 'auto' | 'Product' | 'LocalBusiness' | ...
    const META_DATA = '_hts_schema_pro_data'; // array of type-specific fields
    const OPT_LOCAL = 'htsfree_schema_local_business'; // global LocalBusiness settings

    // v1.1.15 : Article et ses sous-types emis par le module (Schema Pro compris).
    // v1.1.15 : reglages « Organization avancee » (date de fondation, identite legale...).
    const OPT_ORG_ADV = 'htsfree_schema_organization_advanced';

    const ARTICLE_TYPES = array( 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'Report', 'ScholarlyArticle' );

    /**
     * v2.10.65: LocalBusiness subtypes (schema.org).
     */
    const LOCAL_SUBTYPES = array(
        'LocalBusiness'              => 'Commerce / Entreprise locale',
        'Store'                      => 'Magasin',
        'Restaurant'                 => 'Restaurant',
        'CafeOrCoffeeShop'           => 'Cafe', // v1.1.18 : sequence d'echappement litterale entre apostrophes, affichee telle quelle.
        'BarOrPub'                   => 'Bar',
        'Bakery'                     => 'Boulangerie',
        'FoodEstablishment'          => 'Etablissement alimentaire',
        'LodgingBusiness'            => 'Hebergement',
        'Hotel'                      => 'Hotel',
        'BedAndBreakfast'            => "Chambre d'hotes",
        'Hostel'                     => 'Auberge',
        'HealthAndBeautyBusiness'    => 'Sante & Beaute',
        'BeautySalon'                => 'Salon de beaute',
        'HairSalon'                  => 'Coiffeur',
        'Dentist'                    => 'Dentiste',
        'Physician'                  => 'Medecin',
        // v1.1.18 : propose par le panneau Schema de chaque page mais absent d'ici, il
        // retombait en silence sur « LocalBusiness » (sous-types desynchronises, SCH-12).
        'MedicalBusiness'            => 'Etablissement medical',
        'DaySpa'                     => 'Spa',
        'AutomotiveBusiness'         => 'Automobile',
        'AutoRepair'                 => 'Garage auto',
        'GasStation'                 => 'Station-service',
        'ProfessionalService'        => 'Service professionnel',
        'LegalService'               => 'Service juridique',
        'Attorney'                   => 'Avocat',
        'Notary'                     => 'Notaire',
        'AccountingService'          => 'Comptable',
        'FinancialService'           => 'Service financier',
        'InsuranceAgency'            => "Agence d'assurance",
        'RealEstateAgent'            => 'Agent immobilier',
        'TravelAgency'               => 'Agence de voyage',
        'EntertainmentBusiness'      => 'Loisirs',
        'NightClub'                  => 'Discotheque',
        'MovieTheater'               => 'Cinema',
        'SportsActivityLocation'     => 'Lieu sportif',
        'StadiumOrArena'             => 'Stade',
        'ExerciseGym'                => 'Salle de sport',
        'EducationalOrganization'    => 'Organisation educative',
        'School'                     => 'Ecole',
        'ChildCare'                  => 'Garderie',
        'HomeAndConstructionBusiness' => 'BTP / Maison',
        'GeneralContractor'          => "Entreprise generale du batiment", // v4.0.25 (LOT 1)
        'Electrician'                => 'Electricien',
        'Plumber'                    => 'Plombier',
        'Locksmith'                  => 'Serrurier',
        'HVACBusiness'               => 'Chauffage / Climatisation',
        'MovingCompany'              => 'Demenagement',
        'EmergencyService'           => "Service d'urgence",
        'Library'                    => 'Bibliotheque',
        'GovernmentOffice'           => 'Administration',
    );

    /**
     * v1.1.24 : libelles traduits des sous-types (la constante garde les cles ; ses libelles
     * francais s'affichaient tels quels sur les sites en anglais).
     *
     * @return array<string,string> Cle schema.org => libelle dans la langue du site.
     */
    public static function local_subtype_labels() {
        $labels = array(
            'LocalBusiness' => __( 'Local business', 'hack-the-seo' ),
            'Store' => __( 'Store', 'hack-the-seo' ),
            'Restaurant' => __( 'Restaurant', 'hack-the-seo' ),
            'CafeOrCoffeeShop' => __( 'Café or coffee shop', 'hack-the-seo' ),
            'BarOrPub' => __( 'Bar or pub', 'hack-the-seo' ),
            'Bakery' => __( 'Bakery', 'hack-the-seo' ),
            'FoodEstablishment' => __( 'Food establishment', 'hack-the-seo' ),
            'LodgingBusiness' => __( 'Lodging', 'hack-the-seo' ),
            'Hotel' => __( 'Hotel', 'hack-the-seo' ),
            'BedAndBreakfast' => __( 'Bed and breakfast', 'hack-the-seo' ),
            'Hostel' => __( 'Hostel', 'hack-the-seo' ),
            'HealthAndBeautyBusiness' => __( 'Health and beauty', 'hack-the-seo' ),
            'BeautySalon' => __( 'Beauty salon', 'hack-the-seo' ),
            'HairSalon' => __( 'Hair salon', 'hack-the-seo' ),
            'Dentist' => __( 'Dentist', 'hack-the-seo' ),
            'Physician' => __( 'Doctor', 'hack-the-seo' ),
            'MedicalBusiness' => __( 'Medical practice', 'hack-the-seo' ),
            'DaySpa' => __( 'Spa', 'hack-the-seo' ),
            'AutomotiveBusiness' => __( 'Automotive', 'hack-the-seo' ),
            'AutoRepair' => __( 'Car repair', 'hack-the-seo' ),
            'GasStation' => __( 'Gas station', 'hack-the-seo' ),
            'ProfessionalService' => __( 'Professional service', 'hack-the-seo' ),
            'LegalService' => __( 'Legal service', 'hack-the-seo' ),
            'Attorney' => __( 'Lawyer', 'hack-the-seo' ),
            'Notary' => __( 'Notary', 'hack-the-seo' ),
            'AccountingService' => __( 'Accountant', 'hack-the-seo' ),
            'FinancialService' => __( 'Financial service', 'hack-the-seo' ),
            'InsuranceAgency' => __( 'Insurance agency', 'hack-the-seo' ),
            'RealEstateAgent' => __( 'Real estate agent', 'hack-the-seo' ),
            'TravelAgency' => __( 'Travel agency', 'hack-the-seo' ),
            'EntertainmentBusiness' => __( 'Entertainment', 'hack-the-seo' ),
            'NightClub' => __( 'Nightclub', 'hack-the-seo' ),
            'MovieTheater' => __( 'Cinema', 'hack-the-seo' ),
            'SportsActivityLocation' => __( 'Sports venue', 'hack-the-seo' ),
            'StadiumOrArena' => __( 'Stadium or arena', 'hack-the-seo' ),
            'ExerciseGym' => __( 'Gym', 'hack-the-seo' ),
            'EducationalOrganization' => __( 'Educational organization', 'hack-the-seo' ),
            'School' => __( 'School', 'hack-the-seo' ),
            'ChildCare' => __( 'Childcare', 'hack-the-seo' ),
            'HomeAndConstructionBusiness' => __( 'Home and construction', 'hack-the-seo' ),
            'GeneralContractor' => __( 'General contractor', 'hack-the-seo' ),
            'Electrician' => __( 'Electrician', 'hack-the-seo' ),
            'Plumber' => __( 'Plumber', 'hack-the-seo' ),
            'Locksmith' => __( 'Locksmith', 'hack-the-seo' ),
            'HVACBusiness' => __( 'Heating and air conditioning', 'hack-the-seo' ),
            'MovingCompany' => __( 'Moving company', 'hack-the-seo' ),
            'EmergencyService' => __( 'Emergency service', 'hack-the-seo' ),
            'Library' => __( 'Library', 'hack-the-seo' ),
            'GovernmentOffice' => __( 'Government office', 'hack-the-seo' ),
        );
        // Une cle ajoutee a la constante sans libelle reste proposee, sous son nom schema.org.
        foreach ( array_keys( self::LOCAL_SUBTYPES ) as $cle ) {
            if ( ! isset( $labels[ $cle ] ) ) { $labels[ $cle ] = $cle; }
        }
        return $labels;
    }


    /**
     * Available manual schema types (beyond auto-detected ones).
     * Key = @type value, label = French admin label, icon = emoji.
     */
    const PRO_TYPES = array(
        'auto'                => array( 'label' => 'Auto-detect (default)',          'icon' => '' ),
        'Product'             => array( 'label' => 'Product',                        'icon' => '' ),
        'LocalBusiness'       => array( 'label' => 'LocalBusiness (business)',       'icon' => '' ),
        'Event'               => array( 'label' => 'Event',                          'icon' => '' ),
        'Course'              => array( 'label' => 'Course (training)',              'icon' => '' ),
        'Recipe'              => array( 'label' => 'Recipe',                         'icon' => '' ),
        'JobPosting'          => array( 'label' => 'JobPosting (job offer)',         'icon' => '' ),
        'Book'                => array( 'label' => 'Book',                           'icon' => '' ),
        'Review'              => array( 'label' => 'Review',                         'icon' => '' ),
        'SoftwareApplication' => array( 'label' => 'SoftwareApplication (software)', 'icon' => '' ),
        // v4.1.30 — parité RankMath : types opt-in MANUELS supplémentaires (jamais auto-émis).
        'NewsArticle'    => array( 'label' => 'NewsArticle (news)',        'icon' => '' ),
        'BlogPosting'    => array( 'label' => 'BlogPosting (blog post)',   'icon' => '' ),
        'Restaurant'     => array( 'label' => 'Restaurant',               'icon' => '' ),
        'QAPage'         => array( 'label' => 'QAPage (question/answer)',  'icon' => '' ),
        'Dataset'        => array( 'label' => 'Dataset',                   'icon' => '' ),
        'Movie'          => array( 'label' => 'Movie',                     'icon' => '' ),
        'MusicRecording' => array( 'label' => 'Music',                    'icon' => '' ),
        'PodcastEpisode' => array( 'label' => 'PodcastEpisode (podcast)', 'icon' => '' ),
        'ClaimReview'    => array( 'label' => 'ClaimReview (fact-check)',  'icon' => '' ),
    );

    public function init() {
        // Loose check: handles '1', 1, true — anything truthy except explicit '0'
        $mod = get_option( 'htsfree_module_schema', '1' );
        if ( $mod === '0' || $mod === 0 || $mod === false ) {
            $this->debug_log( 'init', 'Schema module disabled' );
            return;
        }

        // ── FR-9 / D10 — Coexistence : un concurrent gère déjà les données
        // structurées → HTS s'efface. Aucun JSON-LD HTS émis, aucun JSON-LD
        // concurrent neutralisé, et surtout le dédoublonnage WooCommerce n'est
        // PAS posé : sans schéma Product HTS, retirer celui de WC laisserait la
        // boutique sans AUCUN rich result produit (CDC FR-11, gap M11 : le
        // filtre et build_product_schema vivent et meurent ensemble).
        // Surchargeable par l'utilisateur via l'écran de recouvrements.
        $owns_schema = ! class_exists( 'HTSFree_Meta_Tags' ) || ! method_exists( 'HTSFree_Meta_Tags', 'htsfree_owns' )
            || HTSFree_Meta_Tags::htsfree_owns( 'schema' );

        if ( $owns_schema ) {
            // ── Neutralize competitor schema JSON-LD EARLY ──
            // Must run before wp_footer where RM outputs its JSON-LD
            add_action( 'wp', array( $this, 'neutralize_competitor_schema' ), 1 );

            add_action( 'wp_head', array( $this, 'inject_global_schemas' ), 1 );
            add_action( 'wp_head', array( $this, 'inject_page_schemas' ),  5 );

            // ── Nuclear: clean competitor JSON-LD from wp_footer ──
            // Only activate when a competitor SEO plugin with schema output is present
            // (buffer wraps entire wp_footer — costly on sites with Elementor/heavy themes)
            $has_schema_competitor = class_exists( 'RankMath' )
                || defined( 'WPSEO_VERSION' )
                || function_exists( 'aioseo' )
                || defined( 'SEOPRESS_VERSION' );

            if ( $has_schema_competitor ) {
                add_action( 'wp_footer', array( $this, 'start_jsonld_cleanup_buffer' ), 0 );
                add_action( 'wp_footer', array( $this, 'end_jsonld_cleanup_buffer' ), 9999 );
            }

            add_filter( 'woocommerce_structured_data_product', '__return_empty_array', 999 );
        }

        add_action( 'wp_ajax_htsfree_schema_preview', array( $this, 'ajax_preview' ) );

        // ── Schema: register meta for Gutenberg REST save ──
        add_action( 'init', array( $this, 'register_schema_pro_meta' ) );

        // ── Schema: meta box in post editor ──
        add_action( 'add_meta_boxes', array( $this, 'add_schema_pro_metabox' ) );
        add_action( 'save_post',      array( $this, 'save_schema_pro_metabox' ), 15, 2 );
        // Le CSS de la boîte n'est plus écrit en balise dans le corps de page :
        // il est confié au coeur depuis admin_enqueue_scripts, qui s'exécute
        // avant l'impression des styles du <head>. Confié depuis la boîte
        // elle-même, il serait perdu : la poignée serait déjà imprimée.
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_schema_pro_metabox_css' ) );

        // ── Schema: AJAX save (works in both Classic + Gutenberg) ──
        add_action( 'wp_ajax_htsfree_schema_pro_save', array( $this, 'ajax_save_schema_pro' ) );

        // ── Schema: AJAX save LocalBusiness global settings ──
        add_action( 'wp_ajax_htsfree_schema_save_local', array( $this, 'ajax_save_local_settings' ) );

    }

    /* ═══════════════════════════════════════════════════════════════
     *  COMPETITOR SCHEMA NEUTRALIZATION
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * Neutralize competitor JSON-LD output via filters.
     * Called early (wp action, priority 1) before any schema rendering.
     */
    public function neutralize_competitor_schema() {
        // Rank Math — JsonLD class hooks into wp_footer
        if ( class_exists( 'RankMath' ) || function_exists( 'rank_math' ) ) {
            add_filter( 'rank_math/json_ld', '__return_empty_array', 999 );
            $this->debug_log( 'compat', 'Rank Math schema JSON-LD neutralized' );
        }

        // Yoast — Schema via wpseo_head presenters
        if ( defined( 'WPSEO_VERSION' ) ) {
            add_filter( 'wpseo_json_ld_output', '__return_empty_array', 999 );
            add_filter( 'wpseo_schema_graph', '__return_empty_array', 999 );
            $this->debug_log( 'compat', 'Yoast schema JSON-LD neutralized' );
        }

        // AIOSEO
        if ( function_exists( 'aioseo' ) ) {
            add_filter( 'aioseo_schema_output', '__return_empty_array', 999 );
        }

        // SEOPress
        if ( defined( 'SEOPRESS_VERSION' ) ) {
            add_filter( 'seopress_schemas_auto_output', '__return_false', 999 );
            add_filter( 'seopress_jsonld_output', '__return_empty_array', 999 );
        }
    }

    /**
     * Start wp_footer output buffer to catch any remaining competitor JSON-LD.
     */
    /**
     * Niveau de la pile de tampons AVANT l'ouverture du nôtre, ou null si nous
     * n'en avons pas ouvert. Sert de garde à la fermeture : sans lui, on ferme
     * à l'aveugle le tampon qui se trouve en haut de la pile — qui peut être
     * celui d'un autre plugin si quelqu'un en a ouvert ou fermé un entre nos
     * deux crochets de wp_footer (0 puis 9999). On avalerait alors sa sortie.
     *
     * @var int|null
     */
    private $jsonld_ob_level = null;

    public function start_jsonld_cleanup_buffer() {
        if ( is_admin() ) return;
        $this->jsonld_ob_level = ob_get_level();
        ob_start();
    }

    /**
     * End wp_footer buffer and strip non-HTS JSON-LD script blocks.
     */
    public function end_jsonld_cleanup_buffer() {
        if ( is_admin() ) return;

        // Nous n'avons rien ouvert : rien à fermer.
        if ( null === $this->jsonld_ob_level ) return;

        // La pile doit être exactement d'un cran au-dessus de ce qu'elle était.
        // Sinon un autre composant a ouvert ou fermé un tampon entre-temps, et
        // le tampon du dessus n'est plus le nôtre : on le laisse tranquille.
        // Notre contenu partira normalement avec le tampon de qui le possède.
        if ( ob_get_level() !== $this->jsonld_ob_level + 1 ) {
            $this->jsonld_ob_level = null;
            return;
        }

        $html = ob_get_clean();
        $this->jsonld_ob_level = null;
        if ( empty( $html ) ) return;

        // Remove any JSON-LD block not preceded by the HackTheSEO marker
        $clean = preg_replace_callback(
            '/(?:<!--[^>]*-->\\s*)?<script[^>]*type=["\']application\/ld\+json["\'][^>]*>.*?<\/script>\\s*/si',
            function( $match ) {
                // Keep our own JSON-LD (marked with HackTheSEO comment)
                if ( strpos( $match[0], 'HackTheSEO' ) !== false || strpos( $match[0], 'hack-the-seo' ) !== false ) {
                    return $match[0];
                }
                // v1.1.18 : on ne retire QUE les blocs signes par un plugin SEO concurrent
                // (report du payant 4.1.139 / SCH-01). Le fil d'Ariane et les avis de
                // WooCommerce, un Event ou un widget d'avis tiers ne sont plus effaces.
                $htsfree_competitor_signatures = array(
                    'yoast-schema-graph',      // Yoast    : class="yoast-schema-graph"
                    'rank-math-',              // RankMath : class="rank-math-..."
                    'aioseo-schema',           // AIOSEO   : class="aioseo-schema"
                    'id="website-schema"',     // SEOPress : id="website-schema"
                    "id='website-schema'",
                );
                foreach ( $htsfree_competitor_signatures as $htsfree_signature ) {
                    if ( stripos( $match[0], $htsfree_signature ) !== false ) {
                        return '';
                    }
                }
                return $match[0];
            },
            $html
        );

        // v4.0.118 BUG-CRIT-18 — PCRE peut renvoyer null sur footer lourd (limites backtrack/recursion) → ré-émettre l'original au lieu de vider le footer
        echo ( null === $clean ) ? $html : $clean; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Full-document footer buffer passthrough (output buffering interception): the surrounding markup IS the page being served; we only remove competitor JSON-LD blocks and re-emit the original buffer untouched.
    }

    /**
     * Debug log — only when WP_DEBUG + WP_DEBUG_LOG are on.
     */
    private function debug_log( $context, $message ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            htsfree_debug_log( '[Schema][' . $context . '] ' . $message );
        }
    }

    /**
     * Get the language for a specific post (or blog default for global schemas).
     * Uses HTS_Language for multilingual sites (Polylang, WPML, etc.).
     *
     * @param WP_Post|null $post  Post object, or null for global schemas.
     * @return string  Language in BCP-47 format (e.g. 'fr-FR', 'en-US').
     */
    private function get_post_language( $post = null ) {
        if ( $post && class_exists( 'HTSFree_Language' ) && HTSFree_Language::is_multilingual() ) {
            $lang = HTSFree_Language::get_post_language( $post->ID );
            if ( $lang ) {
                $locale_map = array(
                    'fr' => 'fr-FR', 'en' => 'en-US', 'es' => 'es-ES',
                    'de' => 'de-DE', 'it' => 'it-IT', 'pt' => 'pt-PT',
                    'nl' => 'nl-NL', 'ja' => 'ja-JP', 'zh' => 'zh-CN',
                    'ar' => 'ar-SA', 'ru' => 'ru-RU', 'ko' => 'ko-KR',
                    'pl' => 'pl-PL', 'sv' => 'sv-SE', 'tr' => 'tr-TR',
                );
                return $locale_map[ $lang ] ?? $lang;
            }
        }
        return get_bloginfo( 'language' );
    }

    /**
     * Get auto-detected schema types toggle settings.
     * Returns assoc array with keys: faq, howto, video, itemlist, speakable — all '1' by default.
     */
    private function get_auto_types() {
        static $types = null;
        if ( null !== $types ) return $types;

        $defaults = array(
            'faq'       => '1',
            'howto'     => '1',
            'video'     => '1',
            'itemlist'  => '1',
            'speakable' => '1',
            // Sprint Robustesse: new auto-detected types
            'recipe'         => '1',
            'event'          => '1',
            'course'         => '1',
            'review'         => '1',
            'localbusiness'  => '1',
            'service'        => '1', // v2.10.59: réactivé (build_service_schema implémenté)
            'jobposting'     => '1',
            'software'       => '1',
            'profilepage'    => '1',
        );
        $types = wp_parse_args( get_option( 'htsfree_schema_auto_types', array() ), $defaults );
        return $types;
    }

    /**
     * v3.32.28 B-FAQ-builders : détecte la présence d'un widget FAQ d'un page builder
     * connu sur le post. Si oui → le builder émet déjà son propre FAQPage → HTS skip
     * l'émission pour ne pas créer un doublon (cause du doublon FAQ hacktheseo.com).
     *
     * Couvre Elementor, Divi, Bricks, Oxygen (les 4 builders listés par Eric).
     * v4.0.112 : couvre AUSSI un FAQPage JSON-LD posé manuellement dans un widget
     * "html"/"code"/"shortcode" du builder (token "FAQPage" dans la meta du builder) —
     * cas qui ne matche aucune signature de widget FAQ natif mais émet bien un FAQPage.
     * Détection conservatrice : on cherche la SIGNATURE du widget FAQ, sans dépendre
     * de l'éventuel flag « schema » du builder (qui peut être activé par défaut ou non
     * selon les versions). Hypothèse pragmatique : la présence d'un widget FAQ ≈ FAQPage
     * sera émis. Faux-positif acceptable (skip HTS sur une page sans FAQ schema builder)
     * vs faux-négatif inacceptable (doublon).
     *
     * @param int $post_id
     * @return bool true si un widget FAQ builder est détecté
     */
    public static function has_builder_faq_widget( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return false;
        }

        // ── Elementor : meta `_elementor_data` contient les widgets en JSON ──
        $elementor_data = get_post_meta( $post_id, '_elementor_data', true );
        if ( ! empty( $elementor_data ) && is_string( $elementor_data ) ) {
            // Widgets FAQ Elementor (natifs ou via add-ons populaires)
            // - widgetType="accordion" (Elementor Pro accordéon avec FAQ schema toggle)
            // - widgetType contenant "faq" (Elementor Pro FAQ, ElementsKit FAQ, JetElements FAQ, Essential Addons FAQ…)
            if ( preg_match( '/"widgetType"\s*:\s*"[^"]*(?:accordion|faq)[^"]*"/i', $elementor_data ) ) {
                return true;
            }
            // v4.0.112 — FAQPage JSON-LD MANUEL embarqué dans un widget Elementor "html"
            // (widgetType="html.default") / "text-editor" / "shortcode" : ces widgets ne
            // matchent PAS la signature accordion|faq ci-dessus, mais émettent quand même un
            // FAQPage sur la page. `_elementor_data` stocke le markup échappé ; le token
            // littéral "FAQPage" y apparaît tel quel. Sans ce test, HTS ré-émet son propre
            // FAQPage → DOUBLON. Cause confirmée moncoachbrico /formation-bricolage/
            // (2 FAQPage : auto HTS + widget html manuel).
            // v4.1.33 — FIX faux positif : on n'exige PLUS la simple présence du MOT « FAQPage ».
            // Une page de documentation qui LISTE les types de schéma (ex.
            // <span class="hts-pill">FAQPage</span>) la déclenchait à tort → elle bloquait sa
            // PROPRE détection FAQ (cas /documentation-wordpress-seo-plugin/). _elementor_data
            // stocke le JSON échappé → on déséchappe \" puis on exige un vrai "@type":"FAQPage"
            // (le doublon moncoachbrico — vrai JSON-LD embarqué — reste couvert).
            $decoded_eldata = str_replace( '\\"', '"', $elementor_data );
            if ( strpos( $decoded_eldata, '"@type":"FAQPage"' ) !== false
              || strpos( $decoded_eldata, '"@type": "FAQPage"' ) !== false ) {
                return true;
            }
        }

        // ── Divi : meta `_et_pb_use_builder` + post_content contient [et_pb_accordion] ──
        $et_use_builder = get_post_meta( $post_id, '_et_pb_use_builder', true );
        if ( $et_use_builder === 'on' ) {
            $post = get_post( $post_id );
            if ( $post && ! empty( $post->post_content ) ) {
                if ( strpos( $post->post_content, '[et_pb_accordion' ) !== false
                  || strpos( $post->post_content, '[dipi_accordion' ) !== false  // Divi Plus FAQ
                  || stripos( $post->post_content, '[et_pb_faq' ) !== false ) {
                    return true;
                }
            }
        }

        // ── Bricks : meta `_bricks_page_content_2` (JSON des éléments) ──
        $bricks_data = get_post_meta( $post_id, '_bricks_page_content_2', true );
        if ( empty( $bricks_data ) ) {
            // Fallback ancienne meta Bricks
            $bricks_data = get_post_meta( $post_id, '_bricks_page_content', true );
        }
        if ( ! empty( $bricks_data ) && is_string( $bricks_data ) ) {
            // Élément FAQ natif (accordion/faq/toggle) OU FAQPage JSON-LD manuel dans un
            // élément Bricks "code"/"html" (v4.0.112 — même logique anti-doublon qu'Elementor).
            if ( preg_match( '/"name"\s*:\s*"(?:accordion|faq|toggle)"/i', $bricks_data ) ) {
                return true;
            }
            // v4.1.34 — FIX faux positif (même bug que le chemin Elementor) : exiger un VRAI
            // FAQPage JSON-LD embarqué (élément code/html), pas la simple mention du mot
            // « FAQPage » en texte (page qui documente/liste les types de schéma).
            $decoded_bricks = str_replace( '\\"', '"', $bricks_data );
            if ( strpos( $decoded_bricks, '"@type":"FAQPage"' ) !== false
              || strpos( $decoded_bricks, '"@type": "FAQPage"' ) !== false ) {
                return true;
            }
        }

        // ── Oxygen : meta `ct_builder_shortcodes` contient [ct_section]… ──
        $oxygen_shortcodes = get_post_meta( $post_id, 'ct_builder_shortcodes', true );
        if ( empty( $oxygen_shortcodes ) ) {
            $oxygen_shortcodes = get_post_meta( $post_id, '_ct_builder_shortcodes', true );
        }
        if ( ! empty( $oxygen_shortcodes ) && is_string( $oxygen_shortcodes ) ) {
            if ( stripos( $oxygen_shortcodes, 'ct_toggle' ) !== false
              || stripos( $oxygen_shortcodes, 'oxy_accordion' ) !== false
              || stripos( $oxygen_shortcodes, 'oxy_faq' ) !== false ) {
                return true;
            }
        }

        // ── Filtre extensible pour builders custom / autres détections ──
        return (bool) apply_filters( 'htsfree_has_builder_faq_widget', false, $post_id );
    }

    /**
     * v4.1.35 — La page a-t-elle DÉJÀ un nœud JSON-LD @type=$type inline (dans le contenu,
     * un widget Elementor `html`/`code`, ou un élément Bricks) ? Sert à NE PAS DUPLIQUER un
     * schéma déjà émis par un widget/thème (principe « déjà présent → pas dupliquer »).
     *
     * ⚠️ À réserver aux types NON-graphe (SoftwareApplication, Product, Event, Recipe…). NE PAS
     * utiliser pour Organization/WebSite/WebPage : ce sont les ancres @id du graphe du plugin
     * (Article.publisher → #organization, isPartOf → #website…) ; les retirer laisserait des
     * références pendantes → ces 3 doivent être retirés côté widget, pas côté plugin.
     *
     * Détection PRÉCISE : on cherche la structure JSON-LD `"@type":"X"` (échappée ou non),
     * jamais le mot seul → une page qui MENTIONNE « SoftwareApplication » en texte ne compte pas.
     */
    public static function page_has_inline_type( $post_id, $type ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) return false;
        $post = get_post( $post_id );
        if ( ! $post ) return false;
        $type    = preg_replace( '/[^A-Za-z]/', '', (string) $type );
        $needles = array( '"@type":"' . $type . '"', '"@type": "' . $type . '"' );

        $haystacks = array( (string) $post->post_content );
        $eldata = get_post_meta( $post_id, '_elementor_data', true );
        if ( is_string( $eldata ) && $eldata !== '' ) $haystacks[] = str_replace( '\\"', '"', $eldata );
        $bricks = get_post_meta( $post_id, '_bricks_page_content_2', true );
        if ( empty( $bricks ) ) $bricks = get_post_meta( $post_id, '_bricks_page_content', true );
        if ( is_string( $bricks ) && $bricks !== '' ) $haystacks[] = str_replace( '\\"', '"', $bricks );

        foreach ( $haystacks as $hay ) {
            foreach ( $needles as $n ) {
                if ( strpos( $hay, $n ) !== false ) return true;
            }
        }
        return false;
    }

    /**
     * v4.0.26 (LOT B) — Détecteur FAQ ROBUSTE, source unique pour le dédup.
     * Agrège TOUS les signaux (avant le seul heading texte) pour ne jamais dire
     * « pas de FAQ » alors qu'une FAQ existe (risque doublon client) :
     *   1. heading <h2/h3> « FAQ / Questions fréquentes / Foire aux questions »
     *   2. bloc FAQ injecté par HTS (marqueur hts-faq)
     *   3. FAQPage JSON-LD déjà présent dans le contenu (thème/builder/concurrent)
     *   4. ≥2 blocs <details> (Q&A repliables)
     *   5. meta _hts_faq_added (HTS a déjà posé une FAQ)
     *   6. widget FAQ/accordéon de page-builder (Elementor/Divi/Bricks/Oxygen)
     * Lecture seule, aucune écriture. Réutilisé à la proposition (geo-score) ET à
     * l'exécution (content-refresh).
     *
     * @param int $post_id
     * @return bool
     */
    public static function post_has_faq( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) return false;
        $post = get_post( $post_id );
        if ( ! $post ) return false;
        $content = (string) $post->post_content;

        // 1. heading texte
        if ( preg_match( '/<h[23][^>]*>[^<]*(?:FAQ|Questions?\s+fr[ée]quentes?|Foire\s+aux\s+questions)/ui', $content ) ) return true;
        // 2. bloc FAQ injecté par HTS
        if ( strpos( $content, 'hts-faq' ) !== false ) return true;
        // 3. FAQPage JSON-LD déjà dans le contenu
        if ( strpos( $content, '"@type":"FAQPage"' ) !== false || strpos( $content, '"@type": "FAQPage"' ) !== false ) return true;
        // 4. ≥2 blocs <details> (Q&A repliables)
        if ( preg_match_all( '/<details[^>]*>.*?<\/details>/si', $content ) >= 2 ) return true;
        // 5. meta laissée par une injection HTS précédente
        if ( get_post_meta( $post_id, '_hts_faq_added', true ) ) return true;
        // 6. widget FAQ / accordéon de page-builder
        if ( self::has_builder_faq_widget( $post_id ) ) return true;

        return false;
    }

    /**
     * v4.1.32 — Variante SCHÉMA de post_has_faq(). Renvoie true UNIQUEMENT si la page
     * possède DÉJÀ un FAQPage (JSON-LD inline, injection HTS antérieure, ou widget de
     * page-builder qui émet son propre FAQPage). NE tient PAS compte de la simple présence
     * de CONTENU FAQ (titre « FAQ », <details>) — car c'est justement le signal que
     * detect_faq() doit exploiter pour ÉMETTRE le schéma.
     *
     * Sert de garde anti-doublon au chemin PAGE, aligné sur le chemin POST ($has_inline_faq).
     * Cause du bug : l'ancienne garde utilisait post_has_faq() (large : heading + <details>),
     * qui sautait la détection sur une page ayant une vraie FAQ en <details> mais aucun
     * schéma (ex. /documentation-wordpress-seo-plugin/). Le post_has_faq() large reste
     * utilisé par content-refresh / geo-score, qui veulent savoir si du contenu FAQ existe.
     * On NE teste PAS la classe « hts-faq » (trop large : matche des classes CSS de mise en
     * page) — la meta _hts_faq_added couvre les injections HTS réelles.
     */
    public static function post_has_faq_schema( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) return false;
        $post = get_post( $post_id );
        if ( ! $post ) return false;
        $content = (string) $post->post_content;

        // 1. FAQPage JSON-LD déjà présent (thème / plugin / manuel) → ne pas dupliquer.
        if ( strpos( $content, '"@type":"FAQPage"' ) !== false || strpos( $content, '"@type": "FAQPage"' ) !== false ) return true;
        // 2. Injection FAQ HTS antérieure (marqueur meta dédié).
        if ( get_post_meta( $post_id, '_hts_faq_added', true ) ) return true;
        // 3. Widget FAQ de page-builder qui émet DÉJÀ son propre FAQPage (Elementor accordion/faq…).
        if ( self::has_builder_faq_widget( $post_id ) ) return true;

        return false;
    }

    /**
     * v4.0.112 — Garde anti-doublon ULTIME, source-agnostique : la page RENDUE porte-t-elle
     * déjà un FAQPage, quelle qu'en soit l'origine (template Elementor GLOBAL, thème codé en
     * dur, plugin tiers) — cas invisibles depuis post_content / _elementor_data du post seul,
     * donc non couverts par post_has_faq(). On parse le HTML rendu et on compte les FAQPage.
     *
     * RÉSEAU : un seul fetch de la permalink, MIS EN CACHE (post meta, TTL 7 j). À n'appeler
     * QUE depuis un contexte hors-rendu (exécution d'action : drip/cron/AJAX) — JAMAIS depuis
     * wp_head. En contexte non autorisé ($allow_fetch=false) sans cache frais, retourne false
     * (ne se prononce pas) plutôt que de faire un appel réseau interdit.
     *
     * @param int  $post_id
     * @param bool $allow_fetch  Autoriser le fetch réseau si le cache est absent/périmé.
     * @return bool true si la page rendue contient ≥1 FAQPage.
     */
    public static function rendered_page_has_faqpage( $post_id, $allow_fetch = false ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) return false;

        $cached = get_post_meta( $post_id, '_hts_rendered_faqpage', true );
        $ts     = (int) get_post_meta( $post_id, '_hts_rendered_faqpage_ts', true );
        $ttl    = (int) apply_filters( 'htsfree_rendered_faqpage_ttl', WEEK_IN_SECONDS );
        if ( $cached !== '' && ( time() - $ts ) < $ttl ) {
            return $cached === '1';
        }

        // Pas de cache frais : ne fetch QUE si explicitement autorisé (hors rendu).
        if ( ! $allow_fetch || ! class_exists( 'HTSFree_JSONLD_Extractor' ) ) {
            return false;
        }

        $url = get_permalink( $post_id );
        if ( empty( $url ) ) return false;

        $html = HTSFree_JSONLD_Extractor::fetch_html( $url ); // timeout court + circuit breaker interne
        $has  = false;
        if ( ! empty( $html ) ) {
            $blocks = HTSFree_JSONLD_Extractor::extract_blocks( $html );
            $has    = HTSFree_JSONLD_Extractor::count_faqpage( $blocks ) > 0;
        } else {
            // Fetch impossible (cron sans loopback, hébergeur fermé…) : on NE met PAS en
            // cache un faux négatif → on laissera post_has_faq() décider, et on retentera.
            return false;
        }

        update_post_meta( $post_id, '_hts_rendered_faqpage', $has ? '1' : '0' );
        update_post_meta( $post_id, '_hts_rendered_faqpage_ts', time() );
        return $has;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  GLOBAL SCHEMAS — Organization + WebSite
     * ═══════════════════════════════════════════════════════════════ */

    public function inject_global_schemas() {
		// Idempotence : certains thèmes exécutent wp_head deux fois.
		if ( ! function_exists( 'htsfree_head_once' ) || ! htsfree_head_once( 'schema_global' ) ) {
			return;
		}
        if ( is_admin() ) {
            $this->debug_log( 'global', 'Skipped — is_admin()' );
            return;
        }
        static $injected = false;
        if ( $injected ) return;
        $injected = true;

        // v3.33.1 B5: detect hardcoded LocalBusiness in post_content (theme/Bridge/Elementor)
        // If present, we relate via stable @id rather than duplicate the entity.
        $lb_in_content = $this->detect_localbusiness_in_content();

        $schemas = array();
        $org = $this->build_organization( $lb_in_content );
        if ( $org ) $schemas[] = $org;

        // v3.33.1 B5: emit a LocalBusiness stub when one is present in post_content
        // — gives a stable @id (home_url('/#localbusiness')) that WebSite/WebPage can reference.
        // No data duplication: only @id + relation to Organization. The hardcoded LB in
        // post_content keeps providing all the LocalBusiness facets (address, geo, etc.).
        if ( $lb_in_content ) {
            $lb_stub = $this->build_localbusiness_stub( $lb_in_content );
            if ( $lb_stub ) $schemas[] = $lb_stub;
        }

        $schemas[] = $this->build_website( $lb_in_content );

        if ( ! empty( $schemas ) ) {
            $this->output_graph( $schemas, 'Global' );
            $this->debug_log( 'global', count( $schemas ) . ' schema(s) injected' . ( $lb_in_content ? ' (LB hardcoded detected)' : '' ) );
        }
    }

    /**
     * v1.1.18 : sous-types LocalBusiness a reconnaitre dans un bloc deja pose par le theme
     * (report du payant 4.1.263 / SCH-12). La liste de l'extracteur, recopiee a la main, a
     * derive de LOCAL_SUBTYPES dans les deux sens (Attorney, Notary, ExerciseGym, Hostel,
     * AutoRepair... absents d'un cote ; FastFoodRestaurant, NailSalon, Museum... de l'autre) :
     * un bloc « Avocat » du theme n'etait pas vu et HTS publiait un second commerce local.
     * Plus la liste est large, moins il y a de doublon : l'union est la seule reunion sure.
     *
     * @return string[]
     */
    private static function local_business_types() {
        $extracteur = class_exists( 'HTSFree_JSONLD_Extractor' ) ? (array) HTSFree_JSONLD_Extractor::local_business_subtypes() : array();
        return array_values( array_unique( array_merge( $extracteur, array_keys( self::LOCAL_SUBTYPES ) ) ) );
    }

    /**
     * v3.33.1 B5: Detect a hardcoded LocalBusiness (or subtype) JSON-LD block
     * already present in the current $post->post_content.
     *
     * READ-ONLY — never modifies post_content. Uses HTS_JSONLD_Extractor (DOM-safe parse,
     * no regex over JSON). On any parsing failure → returns null silently (fallback "absent").
     *
     * @return array|null Decoded LocalBusiness block if found, null otherwise.
     */
    private function detect_localbusiness_in_content() {
        // Memoize per request (called from inject_global_schemas + build_webpage_schema).
        static $cache = array();
        if ( ! class_exists( 'HTSFree_JSONLD_Extractor' ) ) return null;
        if ( ! is_singular() ) return null;
        global $post;
        if ( ! $post || empty( $post->post_content ) ) return null;
        $key = (int) $post->ID;
        if ( array_key_exists( $key, $cache ) ) return $cache[ $key ];
        try {
            // Fast guard — avoid heavy regex on every page if no LD+JSON marker
            if ( stripos( $post->post_content, 'application/ld+json' ) === false ) {
                $cache[ $key ] = null;
                return null;
            }
            $blocks = HTSFree_JSONLD_Extractor::extract_blocks( $post->post_content );
            if ( empty( $blocks ) ) {
                $cache[ $key ] = null;
                return null;
            }
            $subtypes = self::local_business_types(); // v1.1.18 : union avec LOCAL_SUBTYPES (SCH-12).
            $hit = HTSFree_JSONLD_Extractor::find_by_type( $blocks, $subtypes );
            $cache[ $key ] = is_array( $hit ) ? $hit : null;
            return $cache[ $key ];
        } catch ( \Throwable $e ) {
            $this->debug_log( 'lb_detect', 'EXCEPTION: ' . $e->getMessage() );
            $cache[ $key ] = null;
            return null;
        }
    }

    /**
     * v3.33.1 B5: Minimal LocalBusiness stub with stable @id, used to anchor
     * WebSite.publisher / WebPage.about when the actual LocalBusiness markup
     * lives in post_content (Bridge / theme / Elementor).
     *
     * @param array $lb_hard Decoded hardcoded LocalBusiness block (for subtype hint).
     * @return array|null
     */
    private function build_localbusiness_stub( $lb_hard ) {
        // v1.1.18 : WordPress stocke le nom du site echappe (« L&#039;Atelier &amp; Fils ») : on decode.
        $name = $this->decode_schema_text( get_bloginfo( 'name' ) );
        if ( ! $name ) return null;
        $subtype = 'LocalBusiness';
        if ( isset( $lb_hard['@type'] ) ) {
            $types = is_array( $lb_hard['@type'] ) ? $lb_hard['@type'] : array( $lb_hard['@type'] );
            $valid = self::local_business_types(); // v1.1.18 : union avec LOCAL_SUBTYPES (SCH-12).
            foreach ( $types as $t ) {
                if ( in_array( $t, $valid, true ) && $t !== 'LocalBusiness' ) { $subtype = $t; break; }
                if ( $t === 'LocalBusiness' ) $subtype = 'LocalBusiness';
            }
        }
        return array(
            '@context'         => 'https://schema.org',
            '@type'            => $subtype,
            '@id'              => home_url( '/#localbusiness' ),
            'name'             => $name,
            'url'              => home_url( '/' ),
            'parentOrganization' => array( '@id' => home_url( '/#organization' ) ),
        );
    }

    private function build_organization( $lb_in_content = null ) {
        // v1.1.18 : WordPress stocke le nom du site echappe (« L&#039;Atelier &amp; Fils ») : on decode.
        $name = $this->decode_schema_text( get_bloginfo( 'name' ) );
        if ( ! $name ) return null;

        $org = array(
            '@context' => 'https://schema.org',
            '@type'    => 'Organization',
            '@id'      => home_url( '/#organization' ),
            'name'     => $name,
            'url'      => home_url( '/' ),
        );

        // v3.33.1 B5: when a hardcoded LocalBusiness exists in post_content, relate to it
        // via subOrganization @id. Org and LB stay distinct (we never touch post_content),
        // but the @id link tells Google "these refer to the same business identity".
        if ( is_array( $lb_in_content ) ) {
            $org['subOrganization'] = array( '@id' => home_url( '/#localbusiness' ) );
        }

        // Logo
        $custom_logo_id = get_theme_mod( 'custom_logo' );
        if ( $custom_logo_id ) {
            $logo_url  = wp_get_attachment_image_url( $custom_logo_id, 'full' );
            $logo_meta = wp_get_attachment_metadata( $custom_logo_id );
            if ( $logo_url ) {
                $logo = array(
                    '@type' => 'ImageObject', '@id' => home_url( '/#logo' ),
                    'url' => $logo_url, 'contentUrl' => $logo_url, 'caption' => $name,
                );
                if ( $logo_meta && isset( $logo_meta['width'], $logo_meta['height'] ) ) {
                    $logo['width']  = (int) $logo_meta['width'];
                    $logo['height'] = (int) $logo_meta['height'];
                }
                $org['logo']  = $logo;
                $org['image'] = array( '@id' => home_url( '/#logo' ) );
            }
        }

        $desc = $this->decode_schema_text( get_bloginfo( 'description' ) ); // v1.1.18 : entites decodees.
        if ( $desc ) $org['description'] = $desc;

        $social_urls = $this->get_social_urls();
        if ( ! empty( $social_urls ) ) $org['sameAs'] = $social_urls;

        // 1.1.22 (decision 41) : plus d'aggregateRating ni de review sur
        // l'Organisation. Google ignore les avis qu'une entreprise publie sur
        // elle-meme (avis auto-attribues) et peut sanctionner le balisage. L'option
        // htsfree_schema_aggregate_rating est conservee en base mais n'est plus
        // emise. Les notes des produits, recettes, livres, logiciels et films
        // ne changent pas.

        // v2.10.59: Organization advanced fields
        // v3.33.1 B9: only emit fields actually filled in by the user (no placeholders).
        // Reconciliation rule: HTS-saved values prime over a possibly-hallucinated
        // hardcoded LocalBusiness in post_content (e.g. foundingDate 2018 vs theme 2023).
        // We never modify post_content — the @id link from subOrganization tells search
        // engines the two entities are the same business; HTS values stay authoritative.
        $adv = get_option( 'htsfree_schema_organization_advanced', array() );
        if ( ! empty( $adv['founding_date'] ) ) $org['foundingDate'] = $adv['founding_date'];
        if ( ! empty( $adv['num_employees'] ) ) $org['numberOfEmployees'] = array( '@type' => 'QuantitativeValue', 'value' => (int) $adv['num_employees'] );
        if ( ! empty( $adv['slogan'] ) ) $org['slogan'] = $adv['slogan'];
        if ( ! empty( $adv['knows_about'] ) && is_array( $adv['knows_about'] ) ) {
            // v1.1.15 : « Nom | https://fr.wikipedia.org/wiki/... » devient un Thing relie a sa page
            // Wikipedia/Wikidata, ce qui leve l'ambiguite pour les moteurs. Un nom seul reste un texte.
            $known = self::knows_about_nodes( $adv['knows_about'] );
            if ( ! empty( $known ) ) $org['knowsAbout'] = $known;
        }
        // v1.1.15 : preuves d'identite (raison sociale, SIREN, TVA, Wikidata, fondateurs, autres
        // noms). Voir organization_identity().
        $ident = self::organization_identity( $adv );
        foreach ( array( 'legalName', 'alternateName', 'identifier', 'vatID', 'founder' ) as $ik ) {
            if ( isset( $ident[ $ik ] ) ) $org[ $ik ] = $ident[ $ik ];
        }
        if ( ! empty( $ident['sameAs'] ) ) {
            $org['sameAs'] = array_values( array_unique( array_merge( isset( $org['sameAs'] ) ? (array) $org['sameAs'] : array(), $ident['sameAs'] ) ) );
        }
        if ( ! empty( $adv['credentials'] ) && is_array( $adv['credentials'] ) ) {
            $creds = array_values( array_filter( array_map( 'trim', $adv['credentials'] ) ) );
            if ( ! empty( $creds ) ) {
                $org['hasCredential'] = array_map( function( $c ) { return array( '@type' => 'EducationalOccupationalCredential', 'name' => $c ); }, $creds );
            }
        }
        // v3.33.1 B9: partnerships / memberships — emitted only when actually filled.
        if ( ! empty( $adv['member_of'] ) && is_array( $adv['member_of'] ) ) {
            $members = array_values( array_filter( array_map( 'trim', $adv['member_of'] ) ) );
            if ( ! empty( $members ) ) {
                $org['memberOf'] = array_map( function( $m ) { return array( '@type' => 'Organization', 'name' => $m ); }, $members );
            }
        }

        // v2.10.65: Auto contactPoint + telephone + email + address
        $local_biz = get_option( self::OPT_LOCAL, array() );
        $org_email = '';
        if ( ! empty( $local_biz['email'] ) ) {
            $org_email = $local_biz['email'];
        }

        $org_phone = '';
        if ( ! empty( $local_biz['phone'] ) ) {
            $org_phone = $local_biz['phone'];
        }

        $org_address = null;
        if ( ! empty( $local_biz['address'] ) && ! empty( $local_biz['city'] ) ) {
            $org_address = array(
                '@type'           => 'PostalAddress',
                'streetAddress'   => $local_biz['address'],
                'addressLocality' => $local_biz['city'],
            );
            if ( ! empty( $local_biz['postal_code'] ) ) $org_address['postalCode']     = $local_biz['postal_code'];
            if ( ! empty( $local_biz['country'] ) )     $org_address['addressCountry'] = $local_biz['country'];
        } elseif ( function_exists( 'WC' ) && WC()->countries ) {
            $wc_address = WC()->countries->get_base_address();
            $wc_city    = WC()->countries->get_base_city();
            $wc_country = WC()->countries->get_base_country();
            if ( $wc_address && $wc_city ) {
                $org_address = array(
                    '@type'           => 'PostalAddress',
                    'streetAddress'   => $wc_address,
                    'addressLocality' => $wc_city,
                );
                $wc_postcode = WC()->countries->get_base_postcode();
                if ( $wc_postcode ) $org_address['postalCode']     = $wc_postcode;
                if ( $wc_country )  $org_address['addressCountry'] = $wc_country;
            }
        }

        if ( $org_address ) $org['address']   = $org_address;
        if ( $org_phone )   $org['telephone'] = $org_phone;
        if ( $org_email )   $org['email']     = $org_email;

        if ( $org_phone || $org_email ) {
            $cp = array(
                '@type'       => 'ContactPoint',
                'contactType' => 'customer service',
            );
            if ( $org_phone ) $cp['telephone'] = $org_phone;
            if ( $org_email ) $cp['email']     = $org_email;
            $locale = get_locale();
            if ( $locale ) $cp['availableLanguage'] = substr( $locale, 0, 2 );
            $org['contactPoint'] = array( $cp );
        }

        // v4.0.25 (LOT 1) / v4.0.26 (LOT A) — Entite homepage LocalBusiness.
        // On ne pollue PAS #organization quand une fiche LocalBusiness est codee en dur
        // dans le contenu (un noeud #localbusiness separe porte alors ces donnees). Hors
        // ce cas :
        //   - l'UPGRADE @type reste conditionne au sous-type choisi (ex. GeneralContractor)
        //     + adresse presente ; l'@id reste #organization a dessein (un sous-type
        //     LocalBusiness EST une Organization → publisher/provider restent valides,
        //     class-hts-knowledge-graph.php:70 definit aussi #organization) ;
        //   - les CHAMPS LOCAUX (geo/areaServed/openingHours/priceRange) sont desormais
        //     emis des qu'ils sont remplis, INDEPENDAMMENT du sous-type (v4.0.25 les
        //     verrouillait a tort dans la condition de sous-type → UI inutilisable sans
        //     upgrade).
        $cfg_subtype = get_option( 'htsfree_schema_local_subtype', 'LocalBusiness' );
        if ( ! is_array( $lb_in_content ) ) {
            /*
             * v1.1.18 : geo, openingHours et priceRange sont des proprietes de
             * LocalBusiness, pas d'Organization (avertissement des validateurs). Des
             * horaires, une gamme de prix ou des coordonnees saisis avec une adresse
             * font donc de l'entreprise un LocalBusiness (ou le sous-type choisi) ;
             * sans adresse, ces champs ne sont pas emis.
             */
            $sous_type = isset( self::LOCAL_SUBTYPES[ $cfg_subtype ] ) ? $cfg_subtype : 'LocalBusiness';
            $has_geo   = ! empty( $local_biz['lat'] ) && ! empty( $local_biz['lng'] );
            $facettes  = $has_geo || ! empty( $local_biz['opening_hours'] ) || ! empty( $local_biz['price_range'] );
            $est_local = ( 'LocalBusiness' !== $sous_type && ! empty( $local_biz['address'] ) && ! empty( $local_biz['city'] ) )
                || ( $facettes && ! empty( $org['address'] ) );
            if ( $est_local ) {
                $org['@type'] = $sous_type;
                if ( $has_geo ) {
                    $org['geo'] = array( '@type' => 'GeoCoordinates', 'latitude' => floatval( $local_biz['lat'] ), 'longitude' => floatval( $local_biz['lng'] ) );
                }
                if ( ! empty( $local_biz['opening_hours'] ) ) $org['openingHours'] = $local_biz['opening_hours'];
                if ( ! empty( $local_biz['price_range'] ) )   $org['priceRange']   = $local_biz['price_range'];
            }
            $org_area = self::parse_area_served( $local_biz['area_served'] ?? '' );
            if ( ! empty( $org_area ) ) {
                $org['areaServed'] = count( $org_area ) === 1 ? $org_area[0] : $org_area;
            }
        }

        return $org;
    }

    /**
     * v4.0.25 (LOT 1) — Normalise une liste de zones desservies (chaine separee par
     * des virgules) en tableau de chaines propres pour le champ schema areaServed.
     *
     * @param string $raw
     * @return array
     */
    private static function parse_area_served( $raw ) {
        if ( ! is_string( $raw ) || trim( $raw ) === '' ) return array();
        $parts = array_map( 'trim', explode( ',', $raw ) );
        return array_values( array_filter( $parts, function( $p ) { return $p !== ''; } ) );
    }

    /**
     * v2.10.65: Output schemas as a single @graph with stable @ids.
     * Better rich snippet attribution than multiple separate JSON-LD blocks.
     */
    private function output_graph( $schemas, $label = '' ) {
        $schemas = array_filter( $schemas );
        if ( empty( $schemas ) ) return;

        $graph = array();
        $seen_ids = array();
        foreach ( $schemas as $s ) {
            // v4.0.142 : ignorer les schémas nuls/vides (ex. Review self-review supprimé)
            if ( empty( $s ) || ! is_array( $s ) ) continue;
            // Add @id if missing
            $auto_id = false;
            if ( ! isset( $s['@id'] ) && isset( $s['@type'] ) ) {
                $type_slug = is_array( $s['@type'] ) ? $s['@type'][0] : $s['@type'];
                $base_url  = ! empty( $s['url'] ) ? $s['url'] : home_url( '/' );
                $s['@id']  = $base_url . '#' . strtolower( $type_slug );
                $auto_id   = true;
            }
            unset( $s['@context'] );

            // v3.20.2: Dedup by @id — first entity with a given @id wins
            if ( isset( $s['@id'] ) ) {
                $node_id = $s['@id'];
                if ( isset( $seen_ids[ $node_id ] ) ) {
                    // v1.0.15 — Un @id AUTO-GENERE (le builder n'en pose pas) peut entrer en
                    // collision entre deux entites REELLEMENT distinctes. Les jeter faisait
                    // disparaitre du graphe des noeuds legitimes en silence. On ne jette donc
                    // que les doublons STRICTS (meme contenu = comportement v3.20.2) ; sinon on
                    // suffixe pour conserver l'entite. Un @id POSE PAR LE BUILDER conserve la
                    // dedup historique : deux noeuds qui revendiquent la meme identite = doublon.
                    if ( ! $auto_id ) continue;
                    $fingerprint = $s;
                    unset( $fingerprint['@id'] );
                    $suffix    = 1;
                    $candidate = $node_id;
                    $is_dup    = false;
                    while ( isset( $seen_ids[ $candidate ] ) ) {
                        // Comparaison de tableaux : == compare les paires cle/valeur sans imposer
                        // l'ordre des cles, c'est exactement le test de doublon voulu.
                        if ( $seen_ids[ $candidate ] == $fingerprint ) { // phpcs:ignore WordPress.PHP.StrictComparisons.LooseComparison -- cf. commentaire ci-dessus.
                            $is_dup = true;
                            break;
                        }
                        $suffix++;
                        $candidate = $node_id . '-' . $suffix;
                    }
                    if ( $is_dup ) continue;
                    $s['@id'] = $candidate;
                    $node_id  = $candidate;
                }
                $stored = $s;
                unset( $stored['@id'] );
                $seen_ids[ $node_id ] = $stored;
            }

            // v3.20.2: Enrich Person entities with full E-E-A-T data
            $s_type = isset( $s['@type'] ) ? ( is_array( $s['@type'] ) ? $s['@type'][0] : $s['@type'] ) : '';
            if ( $s_type === 'Person' && class_exists( 'HTSFree_Author_Schema_Migration' ) ) {
                $s = self::enrich_person_entity( $s );
            }

            $graph[] = $s;
        }

        $output = array(
            '@context' => 'https://schema.org',
            '@graph'   => $graph,
        );

        echo "\n<!-- HackTheSEO Schema (" . esc_html( $label ) . ") -->\n";
        echo '<script type="application/ld+json">';
        // v4.0.118 BUG-CRIT-09 — JSON_HEX_TAG|AMP|APOS|QUOT pour bloquer le break-out </script> (un titre/Product name piégé n'exécute plus de JS dans le <head>)
        echo wp_json_encode( $output, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
        echo "</script>\n";
    }

    /**
     * v2.10.65: SpecialAnnouncement for temporary promos (Black Friday, etc.).
     */
    private function build_special_announcement() {
        $opt = get_option( 'htsfree_schema_special_announcement', array() );
        if ( empty( $opt['enabled'] ) || empty( $opt['title'] ) ) return null;

        $now   = time();
        $start = ! empty( $opt['start_date'] ) ? strtotime( $opt['start_date'] ) : 0;
        $end   = ! empty( $opt['end_date'] )   ? strtotime( $opt['end_date'] )   : 0;

        if ( $start && $now < $start ) return null;
        if ( $end   && $now > $end )   return null;

        $schema = array(
            '@context'   => 'https://schema.org',
            '@type'      => 'SpecialAnnouncement',
            'name'       => $opt['title'],
            'text'       => ! empty( $opt['text'] ) ? $opt['text'] : $opt['title'],
            'datePosted' => gmdate( 'c', $start ?: $now ),
        );
        if ( $end )                    $schema['expires']  = gmdate( 'c', $end );
        if ( ! empty( $opt['category'] ) ) $schema['category'] = $opt['category'];
        if ( ! empty( $opt['url'] ) )      $schema['url']      = $opt['url'];

        return $schema;
    }


    /**
     * v1.1.15 — identite legale de l'entreprise pour le balisage Organization, a partir des
     * reglages « Organization avancee ». Seuls les champs remplis produisent une propriete.
     *
     *   legal_name      → legalName
     *   alternate_names → alternateName (texte si un seul nom, liste sinon)
     *   company_id      → identifier. 9 ou 14 chiffres : SIREN (et SIRET), plus un lien sameAs
     *                     vers la fiche officielle annuaire-entreprises.data.gouv.fr (source
     *                     publique de l'Etat). Autre format : identifiant d'immatriculation brut.
     *   vat_id          → vatID
     *   wikidata        → sameAs (adresse Wikidata, ou identifiant Q123)
     *   founders        → founder (Person ; « Nom | https://... » ajoute un sameAs)
     *
     * Publique : le llms.txt (bloc « ## About ») lit la meme source.
     *
     * @param  array $adv Option Organization avancee.
     * @return array
     */
    public static function organization_identity( $adv ) {
        $adv = is_array( $adv ) ? $adv : array();
        $out = array();
        $txt = function ( $v ) { return trim( wp_strip_all_tags( (string) $v ) ); };

        if ( $txt( $adv['legal_name'] ?? '' ) !== '' ) $out['legalName'] = $txt( $adv['legal_name'] );

        $alts = array_values( array_filter( array_map( $txt, (array) ( $adv['alternate_names'] ?? array() ) ) ) );
        if ( $alts ) $out['alternateName'] = count( $alts ) === 1 ? $alts[0] : $alts;

        $same = array();
        $raw  = $txt( $adv['company_id'] ?? '' );
        if ( $raw !== '' ) {
            $digits = preg_replace( '/\D/', '', $raw );
            // v1.1.17 : 9 ou 14 chiffres ne suffisent pas. Un CNPJ bresilien, un IDE suisse
            // ou un EIN americain se declaraient SIREN et pointaient vers la fiche d'une
            // entreprise francaise, parfois bien reelle. On exige l'ecriture francaise
            // (chiffres et espaces seulement) et la cle de controle du SIREN (Luhn).
            if ( preg_match( '/^[\d\s]+$/u', $raw ) && self::is_siren_or_siret( $digits ) ) {
                $siren = substr( $digits, 0, 9 );
                $ids   = array( array( '@type' => 'PropertyValue', 'propertyID' => 'SIREN', 'value' => $siren ) );
                if ( strlen( $digits ) === 14 ) $ids[] = array( '@type' => 'PropertyValue', 'propertyID' => 'SIRET', 'value' => $digits );
                $out['identifier'] = count( $ids ) === 1 ? $ids[0] : $ids;
                $same[] = 'https://annuaire-entreprises.data.gouv.fr/entreprise/' . $siren;
            } else {
                $out['identifier'] = array( '@type' => 'PropertyValue', 'propertyID' => 'Company registration number', 'value' => $raw );
            }
        }

        $vat = strtoupper( preg_replace( '/\s+/', '', $txt( $adv['vat_id'] ?? '' ) ) );
        if ( $vat !== '' && preg_match( '/^[A-Z]{2}[A-Z0-9]{2,13}$/', $vat ) ) $out['vatID'] = $vat;

        $wd = $txt( $adv['wikidata'] ?? '' );
        if ( preg_match( '/^Q\d+$/i', $wd ) ) {
            $same[] = 'https://www.wikidata.org/wiki/' . strtoupper( $wd );
        } elseif ( preg_match( '#^https?://(?:www\.)?wikidata\.org/wiki/(Q\d+)#i', $wd, $m ) ) {
            $same[] = 'https://www.wikidata.org/wiki/' . strtoupper( $m[1] );
        }
        if ( $same ) $out['sameAs'] = $same;

        $founders = array();
        foreach ( (array) ( $adv['founders'] ?? array() ) as $f ) {
            $node = self::named_node( 'Person', $f );
            if ( $node ) $founders[] = $node;
        }
        if ( $founders ) $out['founder'] = count( $founders ) === 1 ? $founders[0] : $founders;
        return $out;
    }

    /**
     * v1.1.17 — SIREN (9 chiffres) ou SIRET (14 chiffres) valide : cle de Luhn sur le
     * SIREN, et sur le SIRET entier. Exception documentee par l'INSEE : les SIRET de
     * La Poste (SIREN 356000000) suivent une autre regle, somme des chiffres multiple de 5.
     *
     * @param  string $digits Chiffres seuls.
     * @return bool
     */
    public static function is_siren_or_siret( $digits ) {
        $digits = (string) $digits;
        if ( ! preg_match( '/^\d{9}(\d{5})?$/', $digits ) || ! self::luhn_ok( substr( $digits, 0, 9 ) ) ) {
            return false;
        }
        if ( 14 !== strlen( $digits ) ) {
            return true;
        }
        if ( '356000000' === substr( $digits, 0, 9 ) ) {
            return 0 === array_sum( str_split( $digits ) ) % 5;
        }
        return self::luhn_ok( $digits );
    }

    /**
     * Cle de Luhn : en partant de la droite, un chiffre sur deux est double.
     *
     * @param  string $digits
     * @return bool
     */
    private static function luhn_ok( $digits ) {
        $sum = 0;
        $dbl = false;
        for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
            $n = (int) $digits[ $i ];
            if ( $dbl ) {
                $n *= 2;
                if ( $n > 9 ) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $dbl  = ! $dbl;
        }
        return 0 === $sum % 10;
    }

    /**
     * v1.1.17 — un element des listes de la carte Identite (expertises, autres noms,
     * fondateurs), « Nom » ou « Nom | https://adresse », nettoye pour l'enregistrement.
     *
     * Le nom et le lien se nettoient SEPAREMENT : sanitize_text_field() retire les
     * octets %XX, donc detruisait les liens Wikipedia ou LinkedIn copies depuis le
     * navigateur (…/wiki/R%C3%A9f… devenait …/wiki/Rf…, une page qui n'existe pas).
     * Les caracteres accentues d'un lien colle tel quel sont encodes, sinon le
     * controle d'adresse du schema les rejetait sans rien dire.
     *
     * @param  string $raw
     * @return string '' si le nom est vide.
     */
    public static function identity_list_item( $raw ) {
        $parts = array_map( 'trim', explode( '|', (string) $raw, 2 ) );
        $name  = sanitize_text_field( $parts[0] );
        if ( '' === $name ) {
            return '';
        }
        if ( isset( $parts[1] ) && '' !== $parts[1] ) {
            $url = esc_url_raw( self::encode_non_ascii( $parts[1] ), array( 'http', 'https' ) );
            if ( '' !== $url ) {
                return $name . ' | ' . $url;
            }
        }
        return $name;
    }

    /**
     * Encode en %XX les caracteres non ASCII d'une adresse (…/wiki/Référencement).
     *
     * @param  string $url
     * @return string
     */
    private static function encode_non_ascii( $url ) {
        return (string) preg_replace_callback(
            '/[^\x00-\x7F]+/',
            function ( $m ) {
                return rawurlencode( $m[0] );
            },
            trim( (string) $url )
        );
    }

    /**
     * v1.1.15 — domaines d'expertise : « Nom | https://... » → Thing relie, « Nom » → texte.
     *
     * @param  array $items
     * @return array
     */
    private static function knows_about_nodes( $items ) {
        $out = array();
        foreach ( (array) $items as $it ) {
            $it = trim( (string) $it );
            if ( $it === '' ) continue;
            $node = self::named_node( 'Thing', $it );
            if ( ! $node ) continue;
            $out[] = isset( $node['sameAs'] ) ? $node : $node['name'];
        }
        return $out;
    }

    /**
     * « Nom » ou « Nom | https://adresse » → noeud schema.org du type demande, ou null.
     *
     * @param  string $type
     * @param  string $raw
     * @return array|null
     */
    private static function named_node( $type, $raw ) {
        $parts = array_map( 'trim', explode( '|', (string) $raw, 2 ) );
        $name  = trim( wp_strip_all_tags( $parts[0] ) );
        if ( $name === '' ) return null;
        $node = array( '@type' => $type, 'name' => $name );
        // v1.1.17 : un lien enregistre avec ses accents (avant la 1.1.17) est encode
        // avant le controle, qui le rejetait.
        $url = isset( $parts[1] ) ? self::encode_non_ascii( $parts[1] ) : '';
        if ( '' !== $url && filter_var( $url, FILTER_VALIDATE_URL ) && preg_match( '#^https?://#i', $url ) ) {
            $node['sameAs'] = esc_url_raw( $url );
        }
        return $node;
    }

    private function build_website( $lb_in_content = null ) {
        // v3.33.1 B5: publisher points at the LocalBusiness when one is in post_content,
        // otherwise at Organization (default behavior preserved).
        $publisher_id = is_array( $lb_in_content ) ? home_url( '/#localbusiness' ) : home_url( '/#organization' );
        $schema = array(
            '@context'  => 'https://schema.org',
            '@type'     => 'WebSite',
            '@id'       => home_url( '/#website' ),
            'name'      => $this->decode_schema_text( get_bloginfo( 'name' ) ), // v1.1.18 : entites decodees.
            'url'       => home_url( '/' ),
            'publisher' => array( '@id' => $publisher_id ),
        );
        $desc = $this->decode_schema_text( get_bloginfo( 'description' ) ); // v1.1.18 : entites decodees.
        if ( $desc ) $schema['description'] = $desc;
        $lang = get_bloginfo( 'language' );
        if ( $lang ) $schema['inLanguage'] = $lang;
        // v1.1.15 : autres noms de la marque (« Hack The SEO », « HackTheSEO »). Google les lit pour
        // le nom de site affiche dans les resultats.
        $alt = self::organization_identity( (array) get_option( self::OPT_ORG_ADV, array() ) );
        if ( isset( $alt['alternateName'] ) ) $schema['alternateName'] = $alt['alternateName'];

        $schema['potentialAction'] = array(
            '@type'       => 'SearchAction',
            'target'      => array( '@type' => 'EntryPoint', 'urlTemplate' => home_url( '/?s={search_term_string}' ) ),
            'query-input' => 'required name=search_term_string',
        );
        return $schema;
    }

    /**
     * v1.1.14 : publique et statique, pour que le llms.txt (bloc « ## About ») lise
     * la MEME source que le balisage Organization. Elle n'utilise pas $this : son
     * appelant ($this->get_social_urls()) reste valide.
     *
     * @return string[]
     */
    public static function get_social_urls() {
        $urls = array();

        // HTS custom
        $hts_social = get_option( 'htsfree_social_profiles', array() );
        if ( is_array( $hts_social ) ) {
            foreach ( $hts_social as $url ) {
                if ( ! empty( $url ) && filter_var( $url, FILTER_VALIDATE_URL ) ) $urls[] = $url;
            }
        }
        // Fallback: Rank Math
        if ( empty( $urls ) ) {
            $rm = get_option( 'rank-math-options-titles', array() );
            foreach ( array( 'social_url_facebook', 'social_url_twitter', 'social_url_linkedin', 'social_url_instagram', 'social_url_youtube', 'social_url_pinterest' ) as $k ) {
                if ( ! empty( $rm[ $k ] ) && filter_var( $rm[ $k ], FILTER_VALIDATE_URL ) ) $urls[] = $rm[ $k ];
            }
        }
        // Fallback: Yoast
        if ( empty( $urls ) ) {
            $ys = get_option( 'wpseo_social', array() );
            foreach ( array( 'facebook_site', 'twitter_site', 'instagram_url', 'linkedin_url', 'youtube_url', 'pinterest_url' ) as $k ) {
                if ( ! empty( $ys[ $k ] ) ) {
                    $val = $ys[ $k ];
                    if ( $k === 'twitter_site' && strpos( $val, 'http' ) === false ) $val = 'https://twitter.com/' . ltrim( $val, '@' );
                    if ( filter_var( $val, FILTER_VALIDATE_URL ) ) $urls[] = $val;
                }
            }
        }
        return array_unique( $urls );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  PAGE SCHEMAS — Article + enrichments
     * ═══════════════════════════════════════════════════════════════ */

    public function inject_page_schemas() {
		// Idempotence : certains thèmes exécutent wp_head deux fois.
		if ( ! function_exists( 'htsfree_head_once' ) || ! htsfree_head_once( 'schema_page' ) ) {
			return;
		}
        if ( is_admin() ) {
            $this->debug_log( 'page', 'Skipped — is_admin()' );
            return;
        }

        if ( is_singular() && class_exists( 'HTSFree_Meta_Tags' ) && HTSFree_Meta_Tags::is_wc_system_page() ) return;

        // v4.0.142 (SEO NEW-P1) : ne pas émettre de schéma sur une page cachée aux moteurs
        // (noindex / protégée par mot de passe / preview). Cohérent avec robots + sitemap + llms.txt,
        // qui excluent tous le noindex. N'affecte PAS les schémas globaux (Organization/WebSite) ni
        // les archives de taxonomie (product_cat) — uniquement le schéma singulier de la page.
        if ( is_singular() ) {
            $qo = get_queried_object();
            if ( $qo instanceof WP_Post ) {
                if ( post_password_required( $qo ) || is_preview()
                    || ( class_exists( 'HTSFree_Robots' ) && HTSFree_Robots::is_noindex( $qo->ID ) ) ) {
                    $this->debug_log( 'page', 'Skipped — noindex/password/preview #' . $qo->ID );
                    return;
                }
            }
        }

        try {
            if ( is_singular( 'post' ) ) {
                $this->debug_log( 'page', 'is_singular(post) → inject_post_schemas()' );
                $this->inject_post_schemas();
                return;
            }
            if ( is_singular( 'page' ) ) {
                $this->debug_log( 'page', 'is_singular(page) → inject_static_page_schemas()' );
                $this->inject_static_page_schemas();
                return;
            }
            // Support custom post types (public, non-builtin)
            if ( is_singular() ) {
                $pt = get_post_type();

                // ── Skip CPTs known to inject their own schema ──
                // These plugins generate their own JSON-LD (Event, Product, etc.)
                /**
                 * Filter: post types to skip for auto schema generation.
                 *
                 * @since 1.4.9
                 * @param array $skip_cpts Post type slugs to skip.
                 */
                $skip_cpts = apply_filters( 'htsfree_schema_skip_post_types', array(
                    // WooCommerce internals (Product schema handled via auto-detect)
                    'product_variation',    // WooCommerce
                    'shop_order',           // WooCommerce
                    // Plugin internals (not actual content pages)
                    'tribe_venue',          // The Events Calendar venues
                    'tribe_organizer',      // The Events Calendar organizers
                    'give_forms',           // GiveWP
                    'resume',               // WP Job Manager
                    // Note: tribe_events, event, mec-events, job_listing are now
                    // AUTO-DETECTED by HTS — we inject proper schema from plugin data.
                ) );

                if ( in_array( $pt, $skip_cpts, true ) ) {
                    $this->debug_log( 'page', 'Skipping CPT=' . $pt . ' (has own schema)' );
                    return;
                }

                $this->debug_log( 'page', 'is_singular() CPT=' . $pt . ' → inject_post_schemas()' );
                $this->inject_post_schemas();
                return;
            }

            $this->debug_log( 'page', 'Aucune condition remplie — is_singular()=' . ( is_singular() ? 'true' : 'false' ) . ' queried_object=' . get_class( get_queried_object() ?: new stdClass() ) );

            // ═══ v3.51.0 (GEO-02): CollectionPage + ItemList for WooCommerce product_cat ═══
            // product_cat archives n'emettaient AUCUN schema. On expose la categorie comme
            // une liste curee de produits (carrousel-eligible, lisible par les moteurs GEO).
            if ( function_exists( 'is_product_category' ) && is_product_category() ) {
                $term = get_queried_object();
                if ( $term instanceof \WP_Term ) {
                    $cp = $this->build_product_category_schema( $term );
                    if ( $cp ) {
                        $this->output_graph( array( $cp ), 'CollectionPage' );
                        $this->debug_log( 'page', 'CollectionPage+ItemList for product_cat #' . $term->term_id );
                    }
                }
                return;
            }

            // ═══ Sprint Robustesse: ProfilePage for author archives ═══
            $auto_types = $this->get_auto_types();
            if ( is_author() && ! empty( $auto_types['profilepage'] ) ) {
                $author = get_queried_object();
                if ( $author && $author instanceof \WP_User ) {
                    $schema = array(
                        '@context'    => 'https://schema.org',
                        '@type'       => 'ProfilePage',
                        'name'        => $author->display_name,
                        'url'         => get_author_posts_url( $author->ID ),
                        'description' => get_the_author_meta( 'description', $author->ID ),
                        'mainEntity'  => array(
                            '@type' => 'Person',
                            // v1.1.18 : meme @id que l'auteur des articles : une seule personne.
                            '@id'   => home_url( '/author/' . $author->user_nicename . '/#person' ),
                            'name'  => $author->display_name,
                            'url'   => get_author_posts_url( $author->ID ),
                        ),
                    );
                    // v1.1.18 : d=404, pas l'avatar generique de Gravatar pour un auteur sans photo.
                    $avatar = get_avatar_url( $author->ID, array( 'size' => 512, 'default' => '404' ) );
                    if ( $avatar ) $schema['mainEntity']['image'] = $avatar;
                    $bio = get_the_author_meta( 'description', $author->ID );
                    if ( $bio ) $schema['mainEntity']['description'] = wp_strip_all_tags( $bio );

                    $this->output_graph( array( $schema ), 'ProfilePage' );
                    $this->debug_log( 'page', 'ProfilePage schema for author #' . $author->ID );
                }
            }
        } catch ( \Throwable $e ) {
            $this->debug_log( 'page', 'EXCEPTION: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
        }
    }

    private function inject_post_schemas() {
        global $post;
        if ( ! $post ) {
            $this->debug_log( 'post', 'Skipped — global $post is null' );
            return;
        }

        try {
            $raw_content = $post->post_content; // Raw for inline schema detection
            $content     = self::contenu_pour_balisage( $post ); // Extracted for analysis — v1.1.24 : vide si reserve aux membres
            $schemas  = array();
            $detected = array();

        // ═══ SCHEMA PRO: Check manual type override ═══
        $manual_type = get_post_meta( $post->ID, self::META_TYPE, true ) ?: 'auto';
        $pro_data    = get_post_meta( $post->ID, self::META_DATA, true ) ?: array();

        // Detect inline schemas from cocon create_draft (needs the raw post_content, where JSON-LD blocks live)
        // v3.32.28 B-FAQ-builders: étend la détection aux widgets FAQ des page builders
        // (Elementor accordion+schema, Divi accordion, Bricks accordion, Oxygen accordion)
        // qui émettent un FAQPage hors post_content. Cause confirmée Eric pour le doublon hacktheseo.com.
        // Intention : « laisser faire s'il est déjà sur la page » → si un builder émet déjà
        // un FAQPage, HTS skip son émission → 1 seul FAQPage par page, jamais 0.
        $has_inline_faq     = ( strpos( $raw_content, '"@type":"FAQPage"' ) !== false || strpos( $raw_content, '"@type": "FAQPage"' ) !== false );
        if ( ! $has_inline_faq ) {
            $has_inline_faq = self::has_builder_faq_widget( $post->ID );
        }
        $has_inline_article = ( strpos( $raw_content, 'HackTheSEO Schema Injection' ) !== false && strpos( $raw_content, '"@type":"Article"' ) !== false );

        // ═══ 1. PRIMARY SCHEMA — Manual type OR Article ═══
        if ( $manual_type !== 'auto' && array_key_exists( $manual_type, self::PRO_TYPES ) ) {
            // Manual Schema type selected
            $builder_map = array(
                'Product'       => 'build_product_schema',
                'LocalBusiness' => 'build_local_business_schema',
                'Event'         => 'build_event_schema',
                'Course'        => 'build_course_schema',
                'Recipe'        => 'build_recipe_schema',
                'JobPosting'    => 'build_job_posting_schema',
                'Book'          => 'build_book_schema',
                'Review'        => 'build_review_schema',
                'SoftwareApplication' => 'build_software_schema',
                // v4.1.30 — types RankMath opt-in manuels (jamais auto-émis)
                'NewsArticle'    => 'build_newsarticle_schema',
                'BlogPosting'    => 'build_blogposting_schema',
                'Restaurant'     => 'build_restaurant_schema',
                'QAPage'         => 'build_qapage_schema',
                'Dataset'        => 'build_dataset_schema',
                'Movie'          => 'build_movie_schema',
                'MusicRecording' => 'build_music_schema',
                'PodcastEpisode' => 'build_podcast_schema',
                'ClaimReview'    => 'build_claimreview_schema',
            );
            // v4.1.37 — « déjà présent → pas dupliquer » AUSSI pour un type MANUEL : si un widget/
            // thème émet déjà un SoftwareApplication inline (le plus complet, avec les Offers), le
            // plugin s'efface même quand SoftwareApplication est le type Schema choisi sur la page.
            $skip_manual = ( $manual_type === 'SoftwareApplication' && self::page_has_inline_type( $post->ID, 'SoftwareApplication' ) );
            if ( isset( $builder_map[ $manual_type ] ) && ! $skip_manual ) {
                $method = $builder_map[ $manual_type ];
                // v1.1.18 : « Product » choisi a la main sur une fiche WooCommerce ne lisait que la
                // saisie Schema (vide par defaut) : ni prix ni stock, alors que le balisage natif de
                // WooCommerce est coupe (report du payant 4.1.143 / ECOM-02). On lit WooCommerce.
                $manual_data = $pro_data;
                if ( $manual_type === 'Product' && $post->post_type === 'product' && function_exists( 'wc_get_product' ) ) {
                    $manual_data = self::merge_wc_product_data( $this->get_wc_product_data( $post->ID ), $pro_data );
                }
                // v1.1.18 : Product peut rendre null (ni offers, ni note, ni avis) : rien n'entre
                // alors dans le graphe (report du payant 4.1.173 / SCH-13).
                $construit = $this->$method( $post, $manual_data );
                if ( is_array( $construit ) && ! empty( $construit ) ) {
                    $schemas[]  = $construit;
                    $detected[] = $manual_type;
                    $this->debug_log( 'post', 'Schema manual type: ' . $manual_type );
                }
            }
            // Still add Article as secondary schema (for rich snippet coverage) —
            // v4.1.30 : sauf si le type manuel EST déjà un Article (NewsArticle/BlogPosting),
            // pour ne pas émettre Article + NewsArticle en double sur la même URL.
            // v1.1.18 : jamais d'Article sur une fiche produit, comme en mode auto (report du
            // payant 4.1.143 / ECOM-02) : Product ET Article sur la meme URL se contredisaient.
            if ( ! $has_inline_article && $post->post_type !== 'product'
                && ! in_array( $manual_type, array( 'NewsArticle', 'BlogPosting' ), true ) ) {
                $schemas[]  = $this->build_article_schema( $post );
                $detected[] = 'Article';
            }
        } elseif ( $post->post_type === 'product' && function_exists( 'wc_get_product' ) ) {
            // ═══ WooCommerce auto-detect: Product schema from WC data ═══
            $wc_data = $this->get_wc_product_data( $post->ID );
            $merged  = self::merge_wc_product_data( $wc_data, $pro_data ); // v1.1.18 : prix, devise et stock vivants de WooCommerce.
            // v1.1.18 : meme garde (report du payant 4.1.173 / SCH-13).
            $construit = $this->build_product_schema( $post, $merged );
            if ( is_array( $construit ) && ! empty( $construit ) ) {
                $schemas[]  = $construit;
                $detected[] = 'Product';
                $this->debug_log( 'post', 'WooCommerce auto-detect Product schema for #' . $post->ID );
            }
        } elseif ( ! $has_inline_article && $this->is_article_eligible_post_type( $post->post_type ) ) {
            // v3.61.0 (LOT 5) — Auto mode: Article as primary, UNIQUEMENT pour les
            // post types éditoriaux (post + CPT publics). On ne force plus Article
            // sur des types non-éditoriaux (attachment/page/product) : la décision
            // du schéma primaire est pilotée par post_type, pas par heuristique.
            $schemas[]  = $this->build_article_schema( $post );
            $detected[] = 'Article';
        }

        // ═══ 2. FAQPage ═══
        $auto_types = $this->get_auto_types();

        // v2.10.65: Auto-flag Event/Course detection for known plugin CPTs
        if ( in_array( $post->post_type, array( 'tribe_events', 'ajde_events', 'mec-events', 'event' ), true ) ) {
            $auto_types['event'] = true;
        }
        if ( in_array( $post->post_type, array( 'sfwd-courses', 'course', 'courses' ), true ) ) {
            $auto_types['course'] = true;
        }

        if ( ! empty( $auto_types['faq'] ) && ! $has_inline_faq ) {
            $faq = $this->detect_faq( $content );
            if ( ! empty( $faq ) ) {
                $schemas[]  = $this->build_faq_schema( $faq, $post );
                $detected[] = 'FAQPage';
                // v3.20.0: Flag for QAPage conflict prevention
                if ( class_exists( 'HTSFree_QAPage_Detector' ) ) HTSFree_QAPage_Detector::mark_faqpage_injected( $post->ID ); // v1.1.18 : plus d'ecriture en base.
            }
        }

        // ═══ 3. HowTo ═══
        // v1.1.24 : pas de HowTo automatique si la page en sort deja un, ni sous 3 vraies
        // etapes (nom lisible, sans doublon).
        if ( ! empty( $auto_types['howto'] ) && ! self::contient_howto( $raw_content ) ) {
        $howto = self::vraies_etapes( $this->detect_howto( $content, $post ) );
        if ( count( $howto ) >= 3 ) {
            $schemas[]  = $this->build_howto_schema( $howto, $post );
            $detected[] = 'HowTo';
        }
        }

        // ═══ 4. VideoObject ═══
        if ( ! empty( $auto_types['video'] ) ) {
        $videos = $this->detect_videos( $content );
        if ( ! empty( $videos ) ) {
            foreach ( $videos as $v ) $schemas[] = $this->build_video_schema( $v, $post );
            $detected[] = 'VideoObject';
        }
        }

        // ═══ 5. ItemList ═══
        if ( ! empty( $auto_types['itemlist'] ) ) {
        $items = $this->detect_itemlist( $content, $post );
        if ( ! empty( $items ) ) {
            $schemas[]  = $this->build_itemlist_schema( $items, $post );
            $detected[] = 'ItemList';
        }
        }

        // ═══ 6. Speakable — merged into existing WebPage schema ═══
        if ( ! empty( $auto_types['speakable'] ) && ! $has_inline_article ) {
            // v3.20.0: Theme-aware speakable selectors
            $speakable_selectors = self::detect_speakable_selectors( $content );

            // v3.61.0 (LOT 5) — Cohérence par post_type : sur un post/CPT l'entité
            // primaire est Article (pas WebPage). On fusionne donc Speakable dans
            // l'Article OU la WebPage déjà présente, plutôt que d'émettre une WebPage
            // orpheline (= 2e entité page-level non reliée à l'Article, @id concurrent).
            // WebPage reste réservée aux pages via inject_static_page_schemas().
            $speakable_merged = false;
            foreach ( $schemas as &$s ) {
                $stype = isset( $s['@type'] ) ? $s['@type'] : '';
                if ( is_array( $stype ) ) $stype = (string) reset( $stype );
                // v1.1.15 : les SOUS-TYPES d'Article comptent aussi. Un article dont le type
                // Schema Pro est « BlogPosting » ou « NewsArticle » ne recevait pas le Speakable :
                // build_speakable_schema() ajoutait alors une WebPage orpheline (@id derive
                // « URL#webpage ») que rien ne reliait a l'article, dont mainEntityOfPage vaut
                // « URL ». Deux entites « page » distinctes pour une seule URL.
                if ( $stype === 'WebPage' || in_array( $stype, self::ARTICLE_TYPES, true ) ) {
                    $s['speakable'] = array(
                        '@type' => 'SpeakableSpecification',
                        'cssSelector' => $speakable_selectors,
                    );
                    $speakable_merged = true;
                    break;
                }
            }
            unset( $s );
            if ( ! $speakable_merged ) {
                $schemas[] = $this->build_speakable_schema( $post );
            }
            $detected[] = 'Speakable';
        }

        // ═══════════════════════════════════════════════════════════════
        //  SPRINT ROBUSTESSE — AUTO-DETECTION OF PRO TYPES
        //  Only when manual_type = 'auto' (don't override explicit choice)
        // ═══════════════════════════════════════════════════════════════
        if ( $manual_type === 'auto' ) {

            // ═══ 7. Recipe — plugins + content patterns ═══
            if ( ! empty( $auto_types['recipe'] ) && ! in_array( 'Recipe', $detected, true ) ) {
                $recipe_data = $this->detect_recipe( $post, $content );
                // v4.0.142 (SEO §2.3) : detect_recipe() renvoie array() (sentinelle « recette
                // détectée, données gérées en interne ») pour WP Recipe Maker / Tasty — un array
                // vide est falsy et faisait DROP le schéma. On teste `false !==` pour le conserver.
                // v1.1.18 : plus de sentinelle array() : un plugin de recette => false (SCH-02).
                if ( false !== $recipe_data ) {
                    $schemas[]  = $this->build_recipe_schema( $post, $recipe_data );
                    $detected[] = 'Recipe';
                }
            }

            // ═══ 8. Event — plugins + future dates ═══
            if ( ! empty( $auto_types['event'] ) && ! in_array( 'Event', $detected, true ) ) {
                $event_data = $this->detect_event( $post, $content );
                if ( $event_data ) {
                    $schemas[]  = $this->build_event_schema( $post, $event_data );
                    $detected[] = 'Event';
                }
            }

            // ═══ 9. Course — LMS plugins + content patterns ═══
            if ( ! empty( $auto_types['course'] ) && ! in_array( 'Course', $detected, true ) ) {
                $course_data = $this->detect_course( $post, $content );
                if ( $course_data ) {
                    $schemas[]  = $this->build_course_schema( $post, $course_data );
                    $detected[] = 'Course';
                }
            }

            // ═══ 10. Review — rating patterns in content ═══
            if ( ! empty( $auto_types['review'] ) && ! in_array( 'Review', $detected, true ) ) {
                $review_data = $this->detect_review( $post, $content );
                if ( $review_data ) {
                    $schemas[]  = $this->build_review_schema( $post, $review_data );
                    $detected[] = 'Review';
                }
            }

            // ═══ 11. LocalBusiness — contact/about pages with address+phone ═══
            // v1.1.18 : seulement si le site n'emet pas deja son Organization. Sinon la page
            // Contact declarait une SECONDE entreprise (autre @id, description = texte de la
            // page) ; l'entreprise reste une seule entite, #organization, qui porte l'adresse.
            if ( ! empty( $auto_types['localbusiness'] ) && ! in_array( 'LocalBusiness', $detected, true ) && '' === (string) get_bloginfo( 'name' ) ) {
                if ( $post->post_type === 'page' && $this->detect_local_business_page( $post, $content ) ) {
                    $schemas[]  = $this->build_local_business_schema( $post, $pro_data );
                    $detected[] = 'LocalBusiness';
                }
            }

            // ═══ 12. JobPosting — job manager plugins ═══
            if ( ! empty( $auto_types['jobposting'] ) && ! in_array( 'JobPosting', $detected, true ) ) {
                $job_data = $this->detect_job_posting( $post, $content );
                // v4.0.114 — n'émettre un JobPosting QUE s'il peut être VALIDE pour Google :
                // `jobLocation` est REQUIS (ou `jobLocationType` pour le télétravail). La détection
                // par CONTENU (heuristique) ne fournit jamais de lieu → JobPosting « jobLocation
                // manquant » = INVALIDE (cas annuaire artisandart.fr : 40 pages KO en GSC). On exige
                // donc un lieu réel (plugin emploi) ou le flag remote ; sinon on n'émet rien (mieux
                // qu'un schéma invalide, qui ne génère aucun rich result et pollue la Search Console).
                if ( $job_data && ( ! empty( $job_data['job_location'] ) || ! empty( $job_data['job_remote'] ) ) ) {
                    $schemas[]  = $this->build_job_posting_schema( $post, $job_data );
                    $detected[] = 'JobPosting';
                }
            }

            // ═══ 13. Service — cours, prestations, coaching ═══
            if ( ! empty( $auto_types['service'] ) && ! in_array( 'Service', $detected, true ) ) {
                $service_data = $this->detect_service( $post, $content );
                if ( $service_data ) {
                    $schemas[]  = $this->build_service_schema( $post, $service_data );
                    $detected[] = 'Service';
                }
            }

            // ═══ 14. SoftwareApplication — download/app pages ═══
            if ( ! empty( $auto_types['software'] ) && ! in_array( 'SoftwareApplication', $detected, true )
                 && ! self::page_has_inline_type( $post->ID, 'SoftwareApplication' ) ) {
                // v4.1.35 — « déjà présent → pas dupliquer » : si un widget/thème émet déjà un
                // SoftwareApplication inline (ex. widget Elementor avec les Offers Free/Pro/Ultra),
                // le plugin s'efface pour éviter le doublon. SoftwareApplication n'est pas une
                // ancre @id du graphe → skip sûr (contrairement à Organization/WebSite/WebPage).
                $sw_data = $this->detect_software( $post, $content );
                // v1.1.18 : Google rejette un SoftwareApplication sans offers, note ni avis (« Il faut
                // indiquer offers, review ou aggregateRating ») : sans eux, on n'emet rien.
                $sw_schema = $sw_data ? $this->build_software_schema( $post, $sw_data ) : null;
                if ( $sw_schema && self::produit_publiable( $sw_schema ) ) {
                    $schemas[]  = $sw_schema;
                    $detected[] = 'SoftwareApplication';
                }
            }

        } // end manual_type === 'auto'

        // Save + inject (only write if changed to avoid DB writes on every page view)
        $old = get_post_meta( $post->ID, '_hts_schemas_detected', true );
        if ( $old !== $detected ) {
            update_post_meta( $post->ID, '_hts_schemas_detected', $detected );
        }
        $old_count = (int) get_post_meta( $post->ID, '_hts_schemas_count', true );
        if ( $old_count !== count( $schemas ) ) {
            update_post_meta( $post->ID, '_hts_schemas_count', count( $schemas ) );
        }

        if ( ! empty( $schemas ) ) {
            // Note agregee depuis un plugin d'avis tiers (100% local) — attachee
            // comme UNE source d'AggregateRating, seulement si aucune n'existe deja.
            $this->maybe_attach_detected_rating( $schemas, $post );

            // QAPage auto-detectee (100% local) — UNE seule par page, jamais vide,
            // jamais en doublon d'une FAQPage. Meme discipline que le rating ci-dessus.
            $this->maybe_attach_detected_qapage( $schemas, $post );

            // v2.10.65: SpecialAnnouncement if active
            $special = $this->build_special_announcement();
            if ( $special ) $schemas[] = $special;

            $this->output_graph( $schemas, count( $schemas ) . ' : ' . implode( ', ', $detected ) );
            $this->debug_log( 'post', 'Post #' . $post->ID . ' — ' . count( $schemas ) . ' schema(s) : ' . implode( ', ', $detected ) );
        } else {
            $this->debug_log( 'post', 'Post #' . $post->ID . ' — no schema generated (inline_article=' . ( $has_inline_article ? 'Y' : 'N' ) . ', inline_faq=' . ( $has_inline_faq ? 'Y' : 'N' ) . ')' );
        }

        } catch ( \Throwable $e ) {
            $this->debug_log( 'post', 'EXCEPTION post #' . ( $post->ID ?? '?' ) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
            // Fallback: at minimum output an Article schema comment so Health Check can trace
            echo "\n<!-- HackTheSEO Schema (ERROR: " . esc_html( $e->getMessage() ) . ") -->\n";
        }
    }

    private function inject_static_page_schemas() {
        global $post;
        if ( ! $post ) return;

        $schemas  = array();
        $detected = array();

        // ═══ SCHEMA PRO: Check manual type override ═══
        $manual_type = get_post_meta( $post->ID, self::META_TYPE, true ) ?: 'auto';
        $pro_data    = get_post_meta( $post->ID, self::META_DATA, true ) ?: array();

        if ( $manual_type !== 'auto' && array_key_exists( $manual_type, self::PRO_TYPES ) ) {
            $builder_map = array(
                'Product'       => 'build_product_schema',
                'LocalBusiness' => 'build_local_business_schema',
                'Event'         => 'build_event_schema',
                'Course'        => 'build_course_schema',
                'Recipe'        => 'build_recipe_schema',
                'JobPosting'    => 'build_job_posting_schema',
                'Book'          => 'build_book_schema',
                'Review'        => 'build_review_schema',
                'SoftwareApplication' => 'build_software_schema',
                // v4.1.30 — types RankMath opt-in manuels (jamais auto-émis)
                'NewsArticle'    => 'build_newsarticle_schema',
                'BlogPosting'    => 'build_blogposting_schema',
                'Restaurant'     => 'build_restaurant_schema',
                'QAPage'         => 'build_qapage_schema',
                'Dataset'        => 'build_dataset_schema',
                'Movie'          => 'build_movie_schema',
                'MusicRecording' => 'build_music_schema',
                'PodcastEpisode' => 'build_podcast_schema',
                'ClaimReview'    => 'build_claimreview_schema',
            );
            // v4.1.37 — « déjà présent → pas dupliquer » aussi pour un type MANUEL (cf. /fr/ : type
            // Schema = SoftwareApplication ET widget avec son propre SoftwareApplication complet).
            $skip_manual = ( $manual_type === 'SoftwareApplication' && self::page_has_inline_type( $post->ID, 'SoftwareApplication' ) );
            if ( isset( $builder_map[ $manual_type ] ) && ! $skip_manual ) {
                $method = $builder_map[ $manual_type ];
                // v1.1.18 : meme garde que les deux autres appelants (report du payant 4.1.173 / SCH-13).
                $construit = $this->$method( $post, $pro_data );
                if ( is_array( $construit ) && ! empty( $construit ) ) {
                    $schemas[]  = $construit;
                    $detected[] = $manual_type;
                }
            }
        }

        $webpage_schema = $this->build_webpage_schema( $post );

        $auto_types = $this->get_auto_types();

        // v2.10.65: Auto-flag Event/Course detection for known plugin CPTs
        if ( in_array( $post->post_type, array( 'tribe_events', 'ajde_events', 'mec-events', 'event' ), true ) ) {
            $auto_types['event'] = true;
        }
        if ( in_array( $post->post_type, array( 'sfwd-courses', 'course', 'courses' ), true ) ) {
            $auto_types['course'] = true;
        }

        if ( ! empty( $auto_types['speakable'] ) ) {
            // v2.10.3: Smart speakable — TL;DR blockquote priority
            $_sp_content = $post->post_content ?? '';
            $_sp_selectors = array( 'h1' );
            if ( strpos( $_sp_content, 'L&#039;essentiel en 30 secondes' ) !== false
              || strpos( $_sp_content, "L'essentiel en 30 secondes" ) !== false
              || strpos( $_sp_content, 'essentiel en 30' ) !== false ) {
                $_sp_selectors[] = 'blockquote:first-of-type';
            } else {
                $_sp_selectors[] = '.entry-content p:first-of-type';
                $_sp_selectors[] = '.post-content p:first-of-type';
                $_sp_selectors[] = 'article p:first-of-type';
            }
            $webpage_schema['speakable'] = array(
                '@type' => 'SpeakableSpecification',
                'cssSelector' => $_sp_selectors,
            );
            $detected[] = 'Speakable';
        }

        $schemas[]  = $webpage_schema;
        $detected[] = 'WebPage';

        // Sprint Robustesse: full auto-detection chain on pages (same as posts)
        $content = self::contenu_pour_balisage( $post ); // v1.1.24 : vide si reserve aux membres

        // FAQPage
        // v4.0.113 — DÉDUP (elle MANQUAIT totalement sur le chemin PAGE → vraie cause du
        // doublon moncoachbrico /formation-bricolage/ : c'est une Page → inject_static_page_schemas,
        // qui émettait un FAQPage SANS vérifier l'existant, alors que le chemin POST le faisait).
        // v4.1.32 — On ne saute QUE si un FAQPage EXISTE DÉJÀ (post_has_faq_schema : JSON-LD
        // FAQPage inline + meta HTS + widget builder Elementor via _elementor_data, fix v4.0.112).
        // L'ancienne garde post_has_faq() (large) sautait AUSSI dès qu'il y avait du CONTENU FAQ
        // (titre « FAQ » ou <details>) → une page avec une vraie FAQ en <details> mais SANS schéma
        // (ex. /documentation-wordpress-seo-plugin/) n'émettait JAMAIS de FAQPage. La dédup
        // moncoachbrico reste garantie (widget builder → has_builder_faq_widget). 1 FAQPage, jamais 0.
        if ( ! empty( $auto_types['faq'] ) && ! self::post_has_faq_schema( $post->ID ) ) {
            $faq = $this->detect_faq( $content );
            if ( ! empty( $faq ) ) {
                $schemas[]  = $this->build_faq_schema( $faq, $post );
                $detected[] = 'FAQPage';
                // v3.20.0: flag anti-conflit QAPage (cohérent avec le chemin POST)
                if ( class_exists( 'HTSFree_QAPage_Detector' ) ) HTSFree_QAPage_Detector::mark_faqpage_injected( $post->ID ); // v1.1.18 : plus d'ecriture en base.
            }
        }

        // HowTo
        if ( ! empty( $auto_types['howto'] ) ) {
            $howto = $this->detect_howto( $content, $post );
            if ( ! empty( $howto ) ) {
                $schemas[]  = $this->build_howto_schema( $howto, $post );
                $detected[] = 'HowTo';
            }
        }

        // VideoObject
        if ( ! empty( $auto_types['video'] ) ) {
            $videos = $this->detect_videos( $content );
            if ( ! empty( $videos ) ) {
                foreach ( $videos as $v ) $schemas[] = $this->build_video_schema( $v, $post );
                $detected[] = 'VideoObject';
            }
        }

        // ItemList
        if ( ! empty( $auto_types['itemlist'] ) ) {
            $items = $this->detect_itemlist( $content, $post );
            if ( ! empty( $items ) ) {
                $schemas[]  = $this->build_itemlist_schema( $items, $post );
                $detected[] = 'ItemList';
            }
        }

        // Auto-detection of Pro types (only when manual_type = 'auto')
        if ( $manual_type === 'auto' ) {

            // Recipe
            if ( ! empty( $auto_types['recipe'] ) && ! in_array( 'Recipe', $detected, true ) ) {
                $recipe_data = $this->detect_recipe( $post, $content );
                // v4.0.142 (SEO §2.3) : detect_recipe() renvoie array() (sentinelle « recette
                // détectée, données gérées en interne ») pour WP Recipe Maker / Tasty — un array
                // vide est falsy et faisait DROP le schéma. On teste `false !==` pour le conserver.
                // v1.1.18 : plus de sentinelle array() : un plugin de recette => false (SCH-02).
                if ( false !== $recipe_data ) {
                    $schemas[]  = $this->build_recipe_schema( $post, $recipe_data );
                    $detected[] = 'Recipe';
                }
            }

            // Event
            if ( ! empty( $auto_types['event'] ) && ! in_array( 'Event', $detected, true ) ) {
                $event_data = $this->detect_event( $post, $content );
                if ( $event_data ) {
                    $schemas[]  = $this->build_event_schema( $post, $event_data );
                    $detected[] = 'Event';
                }
            }

            // Course
            if ( ! empty( $auto_types['course'] ) && ! in_array( 'Course', $detected, true ) ) {
                $course_data = $this->detect_course( $post, $content );
                if ( $course_data ) {
                    $schemas[]  = $this->build_course_schema( $post, $course_data );
                    $detected[] = 'Course';
                }
            }

            // Review
            if ( ! empty( $auto_types['review'] ) && ! in_array( 'Review', $detected, true ) ) {
                $review_data = $this->detect_review( $post, $content );
                if ( $review_data ) {
                    $schemas[]  = $this->build_review_schema( $post, $review_data );
                    $detected[] = 'Review';
                }
            }

            // LocalBusiness (pages only — already ensured by being in inject_static_page_schemas)
            // v1.1.18 : meme regle qu'au point 11 : une seule entite pour l'entreprise.
            if ( ! empty( $auto_types['localbusiness'] ) && ! in_array( 'LocalBusiness', $detected, true ) && '' === (string) get_bloginfo( 'name' ) ) {
                if ( $this->detect_local_business_page( $post, $content ) ) {
                    $schemas[]  = $this->build_local_business_schema( $post, $pro_data );
                    $detected[] = 'LocalBusiness';
                }
            }

            // JobPosting
            if ( ! empty( $auto_types['jobposting'] ) && ! in_array( 'JobPosting', $detected, true ) ) {
                $job_data = $this->detect_job_posting( $post, $content );
                // v4.0.114 — n'émettre un JobPosting QUE s'il peut être VALIDE pour Google :
                // `jobLocation` est REQUIS (ou `jobLocationType` pour le télétravail). La détection
                // par CONTENU (heuristique) ne fournit jamais de lieu → JobPosting « jobLocation
                // manquant » = INVALIDE (cas annuaire artisandart.fr : 40 pages KO en GSC). On exige
                // donc un lieu réel (plugin emploi) ou le flag remote ; sinon on n'émet rien (mieux
                // qu'un schéma invalide, qui ne génère aucun rich result et pollue la Search Console).
                if ( $job_data && ( ! empty( $job_data['job_location'] ) || ! empty( $job_data['job_remote'] ) ) ) {
                    $schemas[]  = $this->build_job_posting_schema( $post, $job_data );
                    $detected[] = 'JobPosting';
                }
            }

            // SoftwareApplication
            if ( ! empty( $auto_types['software'] ) && ! in_array( 'SoftwareApplication', $detected, true )
                 && ! self::page_has_inline_type( $post->ID, 'SoftwareApplication' ) ) {
                // v4.1.35 — « déjà présent → pas dupliquer » : si un widget/thème émet déjà un
                // SoftwareApplication inline (ex. widget Elementor avec les Offers Free/Pro/Ultra),
                // le plugin s'efface pour éviter le doublon. SoftwareApplication n'est pas une
                // ancre @id du graphe → skip sûr (contrairement à Organization/WebSite/WebPage).
                $sw_data = $this->detect_software( $post, $content );
                // v1.1.18 : Google rejette un SoftwareApplication sans offers, note ni avis (« Il faut
                // indiquer offers, review ou aggregateRating ») : sans eux, on n'emet rien.
                $sw_schema = $sw_data ? $this->build_software_schema( $post, $sw_data ) : null;
                if ( $sw_schema && self::produit_publiable( $sw_schema ) ) {
                    $schemas[]  = $sw_schema;
                    $detected[] = 'SoftwareApplication';
                }
            }

        } // end manual_type === 'auto'

        // Save + inject (only write if changed to avoid DB writes on every page view)
        $old = get_post_meta( $post->ID, '_hts_schemas_detected', true );
        if ( $old !== $detected ) {
            update_post_meta( $post->ID, '_hts_schemas_detected', $detected );
        }
        $old_count = (int) get_post_meta( $post->ID, '_hts_schemas_count', true );
        if ( $old_count !== count( $schemas ) ) {
            update_post_meta( $post->ID, '_hts_schemas_count', count( $schemas ) );
        }

        // Note agregee depuis un plugin d'avis tiers (100% local) — attachee
        // comme UNE source d'AggregateRating, seulement si aucune n'existe deja.
        $this->maybe_attach_detected_rating( $schemas, $post );

        // QAPage auto-detectee (100% local) — UNE seule par page, jamais vide,
        // jamais en doublon d'une FAQPage. Meme discipline que le rating ci-dessus.
        $this->maybe_attach_detected_qapage( $schemas, $post );

        // v2.10.65: SpecialAnnouncement if active
        $special = $this->build_special_announcement();
        if ( $special ) $schemas[] = $special;

        $this->output_graph( $schemas, count( $schemas ) . ' : ' . implode( ', ', $detected ) );
    }

    /**
     * v1.0.6 — Note agregee depuis un plugin d'avis TIERS (Judge.me, Yotpo,
     * Stamped, Site Reviews, Loox, Reviews.io, Trustpilot, WP Customer Reviews,
     * YITH, Customer Reviews for WC, WP Recipe Maker, Tasty, ...), consommee
     * comme UNE source d'AggregateRating via HTS_Reviews_Detector (0 remote).
     *
     * PRIORITE (une SEULE AggregateRating par page) :
     *   1. WooCommerce natif / saisie manuelle : deja poses par
     *      build_product_schema() et build_recipe_schema(). Si une aggregateRating
     *      existe deja sur N'IMPORTE QUEL bloc de la page, on ne touche a rien —
     *      le detecteur ne s'ajoute PAS (jamais deux notes).
     *   2. Sinon, detecteur tiers : la note detectee est attachee a l'entite
     *      primaire de la page (Product > Recipe > ... > Article). Jamais a
     *      l'entreprise (LocalBusiness, Restaurant, Service) ni a une WebPage
     *      generique : decision 41, 1.1.22.
     *
     * Regle d'or anti-double JSON-LD : ce chemin n'EMET jamais un bloc separe ;
     * il enrichit un bloc existant, une seule fois. Controle utilisateur : gate
     * sur la case "Reviews" des reglages Schema (hts_schema_auto_types['review'],
     * defaut actif, jamais verrouille).
     *
     * @param array   $schemas Liste des schemas de la page (par reference).
     * @param WP_Post $post    Contenu courant.
     */
    private function maybe_attach_detected_rating( &$schemas, $post ) {
        if ( empty( $schemas ) || ! $post || ! isset( $post->ID ) ) {
            return;
        }
        if ( ! class_exists( 'HTSFree_Reviews_Detector' ) ) {
            return;
        }

        // Controle utilisateur : la case "Reviews" gate la detection (defaut '1').
        $auto = $this->get_auto_types();
        if ( empty( $auto['review'] ) || '0' === $auto['review'] ) {
            return;
        }

        // 1) Une AggregateRating existe deja (Woo natif / saisie manuelle) ? Stop.
        foreach ( $schemas as $s ) {
            if ( is_array( $s ) && ! empty( $s['aggregateRating'] ) ) {
                return;
            }
        }

        // 2) Entite primaire porteuse, par ordre de priorite SEO. 1.1.22
        // (decision 41) : ni LocalBusiness, ni Restaurant, ni Service, ni
        // WebPage. Une note tiers ne va jamais sur l'entreprise elle-meme ni
        // sur une page generique (l'accueil en tete).
        $priority = array(
            'Product', 'Recipe', 'Book', 'Movie', 'SoftwareApplication',
            'Event', 'Course', 'NewsArticle', 'BlogPosting', 'Article',
        );
        $target_index = -1;
        foreach ( $priority as $ptype ) {
            foreach ( $schemas as $i => $s ) {
                if ( ! is_array( $s ) || empty( $s['@type'] ) ) {
                    continue;
                }
                $stype = $s['@type'];
                $match = is_array( $stype ) ? in_array( $ptype, $stype, true ) : ( $stype === $ptype );
                if ( $match ) {
                    $target_index = $i;
                    break 2;
                }
            }
        }
        if ( $target_index < 0 ) {
            return; // Aucune entite ne porte legitimement une note (ex. FAQPage seul).
        }

        // 3) Detecter (0 remote) et attacher, une seule fois.
        $rating = HTSFree_Reviews_Detector::get_rating_for_post( $post->ID );
        if ( ! $rating || empty( $rating['rating_value'] ) || empty( $rating['review_count'] ) ) {
            return;
        }

        $schemas[ $target_index ]['aggregateRating'] = array(
            '@type'       => 'AggregateRating',
            'ratingValue' => (float) $rating['rating_value'],
            'bestRating'  => 5,
            'worstRating' => 1,
            'reviewCount' => (int) $rating['review_count'],
        );
    }

    /**
     * QAPage auto-detectee (100% local) via HTS_QAPage_Detector, consommee
     * comme UNE source, avec la MEME discipline que le Reviews Detector : point
     * d'integration unique appele avant output_graph, garde class_exists, JAMAIS
     * de bloc separe. Le detecteur ne s'auto-injecte pas ; c'est HTS_Schema_Markup
     * qui pose l'unique QAPage du graphe.
     *
     * Regles (une seule QAPage par page, jamais vide, jamais en doublon d'une FAQPage) :
     *   0. Gate sur la case Schema "FAQ" (hts_schema_auto_types['faq'], defaut '1') :
     *      QAPage est le pendant question/reponse de FAQPage ; couper la detection
     *      FAQ coupe aussi l'auto-QAPage. Jamais verrouille Pro.
     *   1. Si un QAPage OU un FAQPage est deja dans le graphe de la page
     *      (type manuel QAPage, FAQPage auto, ...) : on ne pose rien.
     *   2. Si une FAQPage existe AILLEURS sur la page (JSON-LD inline, widget FAQ
     *      d'un page builder, bloc Yoast/Rank Math, plugin FAQ tiers) : on ne pose
     *      rien (pas de QAPage concurrent d'une FAQPage sur la meme URL).
     *   3. Sinon, build_qapage_jsonld() rend null en dessous de 2 paires Q/R :
     *      le noeud n'est donc JAMAIS emis vide. On ajoute UN seul noeud.
     *   4. v1.0.15 — Ce noeud AUTO est publie en FAQPage (reponses redigees par le
     *      site, plusieurs Question) et non en QAPage, qui n'accepte qu'UNE Question
     *      et decrit des reponses d'utilisateurs.
     *
     * @param array   $schemas Liste des schemas de la page (par reference).
     * @param WP_Post $post    Contenu courant.
     */
    private function maybe_attach_detected_qapage( &$schemas, $post ) {
        if ( ! $post || ! isset( $post->ID ) ) {
            return;
        }
        if ( ! class_exists( 'HTSFree_QAPage_Detector' ) ) {
            return;
        }

        // 0) Gate utilisateur (case "FAQ" des reglages Schema, defaut '1').
        $auto = $this->get_auto_types();
        if ( empty( $auto['faq'] ) || '0' === $auto['faq'] ) {
            return;
        }

        // 1) Un QAPage ou un FAQPage est-il deja dans le graphe ? Stop.
        foreach ( $schemas as $s ) {
            if ( ! is_array( $s ) || empty( $s['@type'] ) ) {
                continue;
            }
            $t = is_array( $s['@type'] ) ? $s['@type'] : array( $s['@type'] );
            if ( in_array( 'QAPage', $t, true ) || in_array( 'FAQPage', $t, true ) ) {
                return;
            }
        }

        // 2) Une FAQPage existe-t-elle ailleurs sur la page ? Stop.
        if ( HTSFree_QAPage_Detector::has_faqpage_injected( $post->ID )
            || self::has_builder_faq_widget( $post->ID ) ) {
            return;
        }

        // 3) Detecter (0 remote) et poser UN seul noeud (>= 2 paires, sinon null).
        $node = HTSFree_QAPage_Detector::build_qapage_jsonld( $post->ID );
        if ( ! is_array( $node ) || empty( $node['mainEntity'] ) ) {
            return;
        }

        // v1.0.15 — Le noeud auto est publie en FAQPage, pas en QAPage.
        // QAPage decrit une page de questions/reponses d'UTILISATEURS et n'accepte
        // qu'UNE seule Question dans mainEntity ; le detecteur, lui, renvoie N paires
        // dont les reponses sont redigees par le site. Emis en QAPage, ce noeud etait
        // donc invalide (mainEntity multiple) et trompeur (reponses du site) sur des
        // articles ordinaires : erreur de donnees structurees en Search Console.
        // FAQPage est le type prevu pour des reponses redigees par le site et accepte
        // plusieurs Question. Le contenu detecte n'est pas modifie : seul le type change.
        // Le QAPage MANUEL (type Schema « QAPage », une seule Question) reste intact.
        $node['@type'] = 'FAQPage';

        $schemas[] = $node;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  BUILD — Article / BlogPosting (COMPLETE)
     * ═══════════════════════════════════════════════════════════════ */


    /**
     * Tronquer une reponse de FAQ SANS couper au milieu d'un mot.
     *
     * Ce que voyait un moteur de reponse IA avant ce correctif, mesure sur un
     * article reel : « … sevrage, rebond anxieux, rechute depressive, voi... ».
     * Le schema FAQPage est precisement ce qu'ingerent ChatGPT, Perplexity et
     * les apercus IA de Google : une reponse coupee en plein mot y reste
     * coupee. On recule jusqu'a la derniere espace, puis on retire la
     * ponctuation orpheline laissee par la coupe.
     *
     * @param string $texte Reponse complete.
     * @param int    $max   Longueur maximale, points de suspension compris.
     * @return string
     */
    private static function tronquer_sur_mot( $texte, $max ) {
        $texte = trim( (string) $texte );
        if ( mb_strlen( $texte ) <= $max ) {
            return $texte;
        }
        $budget  = $max - 3;
        $fenetre = mb_substr( $texte, 0, $budget );
        // La coupe est-elle tombee DANS un mot ? Le caractere suivant tranche.
        $suivant = mb_substr( $texte, $budget, 1 );
        if ( '' !== $suivant && ! preg_match( '/\s/u', $suivant ) ) {
            $espace = mb_strrpos( $fenetre, ' ' );
            if ( false !== $espace && $espace > 0 ) {
                $fenetre = mb_substr( $fenetre, 0, $espace );
            }
        }
        $fenetre = preg_replace( '/[\s,;:.\x{2013}\x{2014}-]+$/u', '', $fenetre );
        // Mot unique plus long que le budget : on retombe sur la coupe dure,
        // la borne de longueur doit tenir dans tous les cas.
        if ( '' === $fenetre ) {
            return mb_substr( $texte, 0, $budget ) . '...';
        }
        return $fenetre . '...';
    }

    /**
     * v3.61.0 (LOT 5) — Article n'est émis par défaut que pour des post types
     * éditoriaux. Types exclus = pris en charge par un autre schéma dédié
     * (Product) ou non-éditoriaux (page/attachment). Pages → WebPage via
     * inject_static_page_schemas(). Tous les autres CPT publics restent éligibles
     * (comportement v3.60.0 préservé), seuls les types ci-dessous sont écartés.
     *
     * @param string $post_type
     * @return bool
     */
    private function is_article_eligible_post_type( $post_type ) {
        $non_article = array( 'page', 'attachment', 'product', 'product_variation' );
        return ! in_array( (string) $post_type, $non_article, true );
    }

    /** v1.1.24 : noms d'auteur qui ne designent personne. Compares sans accents ni casse. */
    const AUTEURS_GENERIQUES = array( 'admin', 'administrateur', 'administrator', 'webmaster', 'redaction', 'la redaction', 'equipe', "l'equipe", 'l equipe', 'team', 'editor', 'editeur', 'auteur', 'author', 'contributeur', 'wordpress', 'site' );

    /**
     * v1.1.24 : compte sans vrai nom ni biographie : le nom affiche est un identifiant
     * technique (chiffres, adresse e-mail, 4 lettres ou moins), ou un nom generique
     * (AUTEURS_GENERIQUES), ou le nom du site. Un compte avec une biographie garde sa
     * fiche Person.
     *
     * @param  WP_User $u Utilisateur.
     * @return bool
     */
    public static function auteur_generique( $u ) {
        if ( ! is_object( $u ) ) {
            return false;
        }
        if ( '' !== self::clean_schema_text( get_the_author_meta( 'description', $u->ID ) ) ) {
            return false;
        }
        $norme = function ( $t ) {
            $t = html_entity_decode( (string) $t, ENT_QUOTES, 'UTF-8' );
            $t = function_exists( 'remove_accents' ) ? remove_accents( $t ) : $t;
            $t = str_replace( array( '’', '-', '_', '.' ), array( "'", ' ', ' ', ' ' ), strtolower( $t ) );
            return trim( (string) preg_replace( '/\s+/', ' ', $t ) );
        };
        $nom = $norme( isset( $u->display_name ) ? $u->display_name : '' );
        if ( '' === $nom ) {
            return true;
        }
        if ( in_array( $nom, self::AUTEURS_GENERIQUES, true ) || $nom === $norme( get_bloginfo( 'name' ) ) ) {
            return true;
        }
        foreach ( array( isset( $u->user_login ) ? $u->user_login : '', isset( $u->user_nicename ) ? $u->user_nicename : '' ) as $id ) {
            if ( '' !== (string) $id && $nom === $norme( $id )
                && ( preg_match( '/\d|@/', (string) $id ) || mb_strlen( str_replace( ' ', '', $nom ) ) <= 4 ) ) {
                return true;
            }
        }
        return false;
    }

    private function build_article_schema( $post ) {
        $schema = array(
            '@context'         => 'https://schema.org',
            '@type'            => 'Article',
            '@id'              => get_permalink( $post ) . '#article',
            'headline'         => $this->schema_title( $post ),
            'url'              => get_permalink( $post ),
            'mainEntityOfPage' => array( '@type' => 'WebPage', '@id' => get_permalink( $post ) . '#webpage', 'url' => get_permalink( $post ) ), // v1.1.24 : meme @id que le noeud WebPage
            'datePublished'    => get_the_date( 'c', $post ),
            'dateModified'     => get_the_modified_date( 'c', $post ),
            'isPartOf'         => array( '@id' => home_url( '/#website' ) ),
        );

        // ── Author ──
        $author = get_userdata( $post->post_author );
        if ( $author && self::auteur_generique( $author ) ) {
            // v1.1.24 : un compte sans vrai nom (nom affiche = identifiant technique, ou
            // « admin », « redaction »...) et sans biographie signe au nom de l'organisation.
            $schema['author'] = array( '@id' => home_url( '/#organization' ) );
            $author = null;
        }
        if ( $author ) {
            $a = array( '@type' => 'Person', 'name' => $this->decode_schema_text( $author->display_name ), 'url' => get_author_posts_url( $author->ID ) ); // v1.1.24 : nom decode
            // v1.1.15 : @id stable (meme forme que le Knowledge Graph du payant) : l'auteur de
            // chaque article est reconnu comme UNE personne d'une page a l'autre.
            $a['@id'] = home_url( '/author/' . $author->user_nicename . '/#person' );
            $bio = self::clean_schema_text( get_the_author_meta( 'description', $author->ID ) );
            if ( $bio !== '' ) $a['description'] = $bio;
            // v1.1.18 : d=404, pas l'avatar generique de Gravatar pour un auteur sans photo.
            $avatar = get_avatar_url( $author->ID, array( 'size' => 96, 'default' => '404' ) );
            if ( $avatar ) $a['image'] = $avatar;

            // v2.10.65: author.sameAs for E-E-A-T (LinkedIn, Twitter, Instagram, etc.)
            $sameAs = array();
            foreach ( array( 'hts_linkedin', 'hts_twitter', 'hts_instagram', 'hts_facebook', 'hts_youtube', 'hts_website' ) as $k ) {
                $url = get_the_author_meta( $k, $author->ID );
                if ( $url && filter_var( $url, FILTER_VALIDATE_URL ) ) {
                    $sameAs[] = $url;
                }
            }
            if ( ! empty( $sameAs ) ) $a['sameAs'] = $sameAs;

            // v2.10.65: jobTitle if defined in user profile
            $job_title = get_the_author_meta( 'hts_job_title', $author->ID );
            if ( $job_title ) $a['jobTitle'] = $job_title;

            $schema['author'] = $a;
        }

        // ── Publisher ──
        $schema['publisher'] = array( '@id' => home_url( '/#organization' ) );

        // ── Image ──
        if ( has_post_thumbnail( $post->ID ) ) {
            $img_id   = get_post_thumbnail_id( $post->ID );
            $img_url  = wp_get_attachment_image_url( $img_id, 'full' );
            $img_meta = wp_get_attachment_metadata( $img_id );
            if ( $img_url ) {
                $image = array( '@type' => 'ImageObject', 'url' => $img_url );
                if ( $img_meta && isset( $img_meta['width'], $img_meta['height'] ) ) {
                    $image['width']  = (int) $img_meta['width'];
                    $image['height'] = (int) $img_meta['height'];
                }
                $schema['image']        = $image;
                $schema['thumbnailUrl'] = $img_url;
            }
        }

        // ── Description ──
        $desc = $this->get_schema_excerpt( $post );
        if ( ! $desc ) $desc = wp_trim_words( htsfree_html_to_text( self::contenu_pour_balisage( $post ) ), 30, '…' ); // v1.1.18 : sans mots colles ; v1.1.24 : rien d'un contenu reserve.
        if ( $desc ) $schema['description'] = $desc;

        // ── Word count ──
        $wc = htsfree_word_count( wp_strip_all_tags( HTSFree_Content_Extractor::get_content( $post->ID ) ) );
        if ( $wc > 0 ) $schema['wordCount'] = $wc;

        // ── Language ──
        $lang = $this->get_post_language( $post );
        if ( $lang ) $schema['inLanguage'] = $lang;

        // ── Categories ──
        $cats = get_the_category( $post->ID );
        // v1.1.18 : un nom de categorie est stocke echappe (« Maison &amp; Jardin ») : on decode.
        if ( ! empty( $cats ) ) $schema['articleSection'] = array_map( array( $this, 'decode_schema_text' ), wp_list_pluck( $cats, 'name' ) );

        // ── Focus keyword (HTS → RM → Yoast → API) ──
        $kw = get_post_meta( $post->ID, '_hts_focus_keyword', true );
        if ( ! $kw ) $kw = get_post_meta( $post->ID, 'rank_math_focus_keyword', true );
        if ( ! $kw ) $kw = get_post_meta( $post->ID, '_yoast_wpseo_focuskw', true );
        if ( ! $kw ) $kw = get_post_meta( $post->ID, '_hts_api_keyword', true );
        if ( $kw ) $schema['keywords'] = $kw;

        // ── Tags as fallback keywords ──
        if ( ! $kw ) {
            $tags = get_the_tags( $post->ID );
            if ( ! empty( $tags ) ) $schema['keywords'] = $this->decode_schema_text( implode( ', ', wp_list_pluck( $tags, 'name' ) ) ); // v1.1.18 : entites decodees.
        }

        // ── Cocon enrichments (about, mentions) ──
        $enrichments = get_post_meta( $post->ID, '_hts_schema_enrichments', true );
        if ( is_array( $enrichments ) ) {
            if ( ! empty( $enrichments['about'] ) )    $schema['about']    = $enrichments['about'];
            if ( ! empty( $enrichments['mentions'] ) ) $schema['mentions'] = $enrichments['mentions'];
        }

        // ── Comments ──
        $comments = (int) get_comments_number( $post->ID );
        if ( $comments > 0 ) $schema['commentCount'] = $comments;

        return $schema;
    }

    private function build_webpage_schema( $post ) {
        $schema = array(
            '@context'      => 'https://schema.org',
            '@type'         => 'WebPage',
            '@id'           => get_permalink( $post ) . '#webpage',
            'name'          => $this->schema_title( $post ),
            'url'           => get_permalink( $post ),
            'datePublished' => get_the_date( 'c', $post ),
            'dateModified'  => get_the_modified_date( 'c', $post ),
            'isPartOf'      => array( '@id' => home_url( '/#website' ) ),
        );
        // v3.33.1 B5: when a hardcoded LocalBusiness is present in this page's content,
        // declare it as the subject of the page via `about` → stable @id link.
        $lb_in_content = $this->detect_localbusiness_in_content();
        if ( $lb_in_content ) {
            $schema['about'] = array( '@id' => home_url( '/#localbusiness' ) );
        }
        $desc = $this->get_schema_excerpt( $post );
        if ( $desc ) $schema['description'] = $desc;

        // v2.10.58: Primary image of page — ImageObject complet (parité Yoast)
        if ( has_post_thumbnail( $post->ID ) ) {
            $img_id   = get_post_thumbnail_id( $post->ID );
            $img_url  = wp_get_attachment_image_url( $img_id, 'full' );
            $img_meta = wp_get_attachment_metadata( $img_id );
            if ( $img_url ) {
                $image = array(
                    '@type'      => 'ImageObject',
                    '@id'        => get_permalink( $post ) . '#primaryimage',
                    'url'        => $img_url,
                    'contentUrl' => $img_url,
                );
                if ( $img_meta && isset( $img_meta['width'], $img_meta['height'] ) ) {
                    $image['width']  = (int) $img_meta['width'];
                    $image['height'] = (int) $img_meta['height'];
                }
                $alt = get_post_meta( $img_id, '_wp_attachment_image_alt', true );
                if ( $alt ) $image['caption'] = $alt;
                $schema['primaryImageOfPage'] = array( '@id' => get_permalink( $post ) . '#primaryimage' );
                $schema['image']              = $image;
                $schema['thumbnailUrl']       = $img_url;
            }
        }

        $lang = $this->get_post_language( $post );
        if ( $lang ) $schema['inLanguage'] = $lang;
        return $schema;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  DETECTION — FAQ
     * ═══════════════════════════════════════════════════════════════ */

    private function detect_faq( $content ) {
        $faqs = array();
        $content = self::sans_blocs_avis( $content ); // v1.1.24 : un avis client n'est jamais une question-reponse

        // Méthode 1 : H3+ avec "?"
        // v1.1.18 : seulement si le contenu annonce une FAQ (intertitre FAQ, questions
        // frequentes...) : des intertitres en question ne font pas une FAQ.
        $pattern = '/<h([2-6])[^>]*>(.*?\?)\s*<\/h\1>(.*?)(?=<h[2-6]|$)/si';
        $faq_annoncee = ! class_exists( 'HTSFree_QAPage_Detector' ) || HTSFree_QAPage_Detector::has_faq_marker( '', $content );
        if ( $faq_annoncee && preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $m ) {
                $lvl = (int) $m[1]; $q = wp_strip_all_tags( $m[2] ); $raw = $m[3];
                $a = htsfree_html_to_text( $raw ); // v1.1.18 : sans mots colles.
                if ( preg_match( '/<h[2-6][^>]*>/i', $raw ) ) continue;
                if ( mb_strlen( $a ) < 50 || mb_strlen( $a ) > 600 ) continue;
                if ( mb_strpos( $a, '.' ) === false ) continue;
                if ( preg_match( '/<(img|figure|iframe)/i', $raw ) ) continue;
                $after = mb_strpos( $content, $raw ) + mb_strlen( $raw );
                if ( $after < mb_strlen( $content ) ) {
                    $next = mb_substr( $content, $after, 200 );
                    if ( preg_match( '/^\s*<h([2-6])/i', $next, $nh ) && (int) $nh[1] > $lvl ) continue;
                }
                if ( $lvl <= 2 ) continue;
                if ( mb_strlen( $a ) > 300 ) $a = self::tronquer_sur_mot( $a, 300 );
                $faqs[] = array( 'question' => $q, 'answer' => $a );
            }
        }

        // Méthode 2 : Yoast FAQ block
        if ( preg_match_all( '/<!-- wp:yoast\/faq-block.*?-->(.*?)<!-- \/wp:yoast\/faq-block -->/si', $content, $yf ) ) {
            foreach ( $yf[1] as $block ) {
                if ( preg_match_all( '/<div class="schema-faq-question">(.*?)<\/div>.*?<div class="schema-faq-answer">(.*?)<\/div>/si', $block, $qas, PREG_SET_ORDER ) ) {
                    foreach ( $qas as $qa ) $faqs[] = array( 'question' => wp_strip_all_tags( $qa[1] ), 'answer' => htsfree_html_to_text( $qa[2] ) );
                }
            }
        }

        // Méthode 2bis (v4.1.55) : bloc Yoast FAQ RENDU. Le HTML rendu perd le commentaire
        // <!-- wp:yoast/faq-block --> et Yoast moderne émet <strong class="schema-faq-question">
        // + <p class="schema-faq-answer"> (au lieu de <div>). La Méthode 2 ci-dessus (qui exige
        // le commentaire + des <div>) ne matche donc plus. On matche ici sur la CLASSE CSS,
        // tag-agnostic (strong/div/p/hN), sans dépendre du commentaire. Classes ultra-spécifiques
        // à Yoast FAQ → aucun faux positif. Cf. mdp-data.com /data-act…/ (6 Q/R non émises av. .55).
        if ( empty( $faqs ) && strpos( $content, 'schema-faq-question' ) !== false ) {
            if ( preg_match_all(
                '/class="[^"]*schema-faq-question[^"]*"[^>]*>(.*?)<\/(?:strong|div|h[2-6]|p|span)>.*?class="[^"]*schema-faq-answer[^"]*"[^>]*>(.*?)<\/(?:p|div|span)>/si',
                $content, $ym, PREG_SET_ORDER
            ) ) {
                foreach ( $ym as $qa ) {
                    $q = trim( wp_strip_all_tags( $qa[1] ) );
                    $a = htsfree_html_to_text( $qa[2] );
                    if ( mb_strlen( $q ) < 5 || mb_strlen( $a ) < 20 ) continue;
                    if ( mb_strlen( $a ) > 300 ) $a = self::tronquer_sur_mot( $a, 300 );
                    $faqs[] = array( 'question' => $q, 'answer' => $a );
                }
            }
        }

        // Méthode 3 : <details><summary> — only if summary looks like a question
        if ( preg_match_all( '/<details[^>]*>\s*<summary[^>]*>(.*?)<\/summary>(.*?)<\/details>/si', $content, $dm, PREG_SET_ORDER ) ) {
            foreach ( $dm as $d ) {
                // v4.1.56 — FAQ native HTS : le <summary> porte un numéro d'affichage
                // <span class="hts-faq-q-num">01</span> + le vrai libellé <span class="hts-faq-q-text">…
                // + une icône <span class="hts-faq-toggle">. Sans traitement, le strip colle le numéro
                // au texte (« 01Can you migrate… »). On lit le libellé propre s'il existe, sinon on
                // retire juste le numéro. Cf. hacktheseo.com/aioseo-alternative/.
                $q_src = $d[1];
                if ( preg_match( '/class="[^"]*hts-faq-q-text[^"]*"[^>]*>(.*?)<\/span>/si', $q_src, $qt ) ) {
                    $q_src = $qt[1];
                } else {
                    $q_src = preg_replace( '/<span[^>]*class="[^"]*hts-faq-q-num[^"]*"[^>]*>.*?<\/span>/si', '', $q_src );
                }
                $q = html_entity_decode( trim( wp_strip_all_tags( $q_src ) ), ENT_QUOTES, 'UTF-8' );
                $a = html_entity_decode( htsfree_html_to_text( $d[2] ), ENT_QUOTES, 'UTF-8' );
                if ( mb_strlen( $q ) < 5 || mb_strlen( $a ) < 20 ) continue;
                // Must look like a question: ends with "?" OR starts with question word
                $is_question = ( mb_substr( trim( $q ), -1 ) === '?' )
                    || preg_match( '/^(comment|pourquoi|quand|combien|quel|quelle|quels|quelles|où|est-ce|peut-on|faut-il|how|what|when|where|why|which|can|do|does|is|are|should|wie|was|wann|wo|warum|welche|welcher|welches|kann|cómo|qué|cuándo|dónde|por\s?qué|cuál|cuáles|come|cosa|quando|dove|perché|quale|quali|como|quando|onde|por\s?que|qual|quais|hoe|wat|wanneer|waar|waarom|welke)/ui', $q );
                if ( ! $is_question ) continue;
                if ( mb_strlen( $a ) > 300 ) $a = self::tronquer_sur_mot( $a, 300 );
                $faqs[] = array( 'question' => $q, 'answer' => $a );
            }
        }

        // Méthode 4 : Rank Math FAQ block
        if ( preg_match_all( '/<!-- wp:rank-math\/faq-block.*?-->(.*?)<!-- \/wp:rank-math\/faq-block -->/si', $content, $rf ) ) {
            foreach ( $rf[1] as $block ) {
                if ( preg_match_all( '/<div class="rank-math-faq-item"[^>]*>.*?<h[2-6][^>]*class="[^"]*faq-question[^"]*"[^>]*>(.*?)<\/h[2-6]>.*?<div class="[^"]*faq-answer[^"]*"[^>]*>(.*?)<\/div>/si', $block, $rqas, PREG_SET_ORDER ) ) {
                    foreach ( $rqas as $qa ) $faqs[] = array( 'question' => wp_strip_all_tags( $qa[1] ), 'answer' => htsfree_html_to_text( $qa[2] ) );
                }
            }
        }

        // Méthode 5 : Builder-agnostic — text Q&A after a "FAQ" heading
        // Catches Elementor addons, Brizy, Breakdance, etc. where accordion
        // outputs as plain text without <details> or structured HTML.
        if ( empty( $faqs ) ) {
            // Find the FAQ section (everything after a heading containing "FAQ" / "Questions")
            $faq_heading_pattern = '/<h[2-4][^>]*>[^<]*(faq|frequently\s+asked|questions?\s+fr[ée]quentes?|fragen|preguntas\s+frecuentes|domande\s+frequenti|perguntas\s+frequentes)[^<]*<\/h[2-4]>/iu';
            if ( preg_match( $faq_heading_pattern, $content, $faq_hm, PREG_OFFSET_CAPTURE ) ) {
                // v4.1.64 FIX octet/car : $faq_hm[0][1] = offset OCTET (PREG_OFFSET_CAPTURE) → substr (octet).
                // mb_substr (caractère) dérivait sur contenu FR accentué → section FAQ tronquée/vide.
                $faq_section = substr( $content, $faq_hm[0][1] );

                // Extract Q&A pairs: any sentence ending with "?" followed by non-question text
                $plain = wp_strip_all_tags( $faq_section );
                // Split into lines/sentences
                $lines = preg_split( '/[\n\r]+/', $plain, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
                $lines = array_map( 'trim', $lines );
                $lines = array_filter( $lines, function( $l ) { return mb_strlen( $l ) > 5; } );
                $lines = array_values( $lines );

                for ( $i = 0; $i < count( $lines ); $i++ ) {
                    $line = trim( $lines[ $i ] );
                    // Is this a question?
                    if ( mb_substr( $line, -1 ) === '?' && mb_strlen( $line ) >= 15 ) {
                        // Next line(s) = answer (concatenate until next question or end)
                        $answer_parts = array();
                        for ( $j = $i + 1; $j < count( $lines ); $j++ ) {
                            $next = trim( $lines[ $j ] );
                            if ( mb_substr( $next, -1 ) === '?' && mb_strlen( $next ) >= 15 ) break;
                            if ( mb_strlen( $next ) > 10 ) $answer_parts[] = $next;
                        }
                        $answer = implode( ' ', $answer_parts );
                        if ( mb_strlen( $answer ) >= 50 && mb_strlen( $answer ) <= 2000 ) {
                            if ( mb_strlen( $answer ) > 300 ) $answer = self::tronquer_sur_mot( $answer, 300 );
                            $faqs[] = array( 'question' => $line, 'answer' => $answer );
                        }
                        $i = $j - 1; // Skip to next question
                    }
                }
            }
        }

        // v2.10.59 Méthode 6 : Elementor accordion/toggle items (rendered HTML)
        if ( empty( $faqs ) ) {
            if ( preg_match_all( '/<div[^>]*class="[^"]*(?:elementor-(?:accordion|toggle)-(?:item|title)|elementor-tab-title)[^"]*"[^>]*>(.*?)<\/div>\s*<div[^>]*class="[^"]*(?:elementor-(?:accordion|toggle|tab)-content)[^"]*"[^>]*>(.*?)<\/div>/si', $content, $em, PREG_SET_ORDER ) ) {
                foreach ( $em as $e ) {
                    $q = trim( wp_strip_all_tags( $e[1] ) );
                    $a = htsfree_html_to_text( $e[2] );
                    if ( mb_strlen( $q ) >= 10 && mb_strlen( $a ) >= 30 && mb_strlen( $a ) <= 2000 ) {
                        if ( mb_strlen( $a ) > 300 ) $a = self::tronquer_sur_mot( $a, 300 );
                        $faqs[] = array( 'question' => $q, 'answer' => $a );
                    }
                }
            }
        }

        // v2.10.59 Méthode 7 : questions commençant par mot interrogatif (sans ?) après heading FAQ/Questions
        if ( empty( $faqs ) ) {
            $faq_hdr = '/<h[2-4][^>]*>[^<]*(faq|questions?|aide|help)[^<]*<\/h[2-4]>/iu';
            if ( preg_match( $faq_hdr, $content, $_fhm, PREG_OFFSET_CAPTURE ) ) {
                $faq_plain = wp_strip_all_tags( substr( $content, $_fhm[0][1] ) ); // v4.1.64 : offset OCTET → substr (pas mb_substr)
                $faq_lines = array_values( array_filter( array_map( 'trim', preg_split( '/[\n\r]+/', $faq_plain ) ?: [] ), function( $l ) { return mb_strlen( $l ) > 5; } ) );
                $qwords = '/^(comment|pourquoi|quand|combien|quel|quelle|où|est-ce|peut-on|faut-il|how|what|when|where|why|which|can|do|is|are)/iu';
                for ( $i = 0; $i < count( $faq_lines ); $i++ ) {
                    $line = $faq_lines[ $i ];
                    if ( ( mb_substr( $line, -1 ) === '?' && mb_strlen( $line ) >= 12 ) || ( preg_match( $qwords, $line ) && mb_strlen( $line ) <= 120 ) ) {
                        $ans = array();
                        for ( $j = $i + 1; $j < count( $faq_lines ); $j++ ) {
                            $next = $faq_lines[ $j ];
                            if ( ( mb_substr( $next, -1 ) === '?' && mb_strlen( $next ) >= 12 ) || ( preg_match( $qwords, $next ) && mb_strlen( $next ) <= 120 ) ) break;
                            if ( mb_strlen( $next ) > 8 ) $ans[] = $next;
                        }
                        $a = implode( ' ', $ans );
                        if ( mb_strlen( $a ) >= 30 ) {
                            if ( mb_strlen( $a ) > 300 ) $a = self::tronquer_sur_mot( $a, 300 );
                            $faqs[] = array( 'question' => $line, 'answer' => $a );
                        }
                        $i = $j - 1;
                    }
                }
            }
        }

        // Dedup (case-insensitive)
        $seen = array(); $unique = array();
        foreach ( $faqs as $f ) {
            $k = md5( mb_strtolower( $f['question'] ) );
            if ( isset( $seen[ $k ] ) ) continue;
            $seen[ $k ] = true; $unique[] = $f;
        }
        return count( $unique ) >= 2 ? array_slice( $unique, 0, 10 ) : array();
    }

    private function build_faq_schema( $faqs, $post = null ) {
        $entities = array();
        foreach ( $faqs as $f ) {
            $entities[] = array( '@type' => 'Question', 'name' => $f['question'], 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $f['answer'] ) );
        }
        $schema = array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities );
        // v1.0.15 — @id ancre sur la page. Sans lui, output_graph derivait un @id de
        // home_url() : toutes les FAQ du site annonçaient la MEME identite
        // (https://exemple.com/#faqpage), et Google fusionnait des entites distinctes.
        $permalink = $post ? get_permalink( $post ) : '';
        if ( $permalink ) $schema['@id'] = $permalink . '#faqpage';
        return $schema;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  DETECTION — HowTo
     * ═══════════════════════════════════════════════════════════════ */

    private function detect_howto( $content, $post ) {
        // v1.1.24 : une fiche produit n'a pas d'« etapes » detectees par motif (les avis
        // clients sortaient en HowTo) ; un avis client n'est jamais une etape.
        if ( self::est_fiche_produit( $post ) ) {
            return array();
        }
        $content = self::sans_blocs_avis( $content );
        $steps = array();

        // Pattern 1: H2/H3 with "Étape N" / "Step N" / "N." prefix
        // v1.1.15 : modificateur /u et « É » majuscule. Sans /u, la classe [eé] compare des
        // OCTETS : « Étape 1 » (É = C3 89) ne correspondait jamais, et aucun tutoriel francais
        // titre « Étape 1 : … » n'etait reconnu. Sur un contenu en UTF-8 invalide, /u fait
        // echouer preg_match_all() : aucune etape, comme avant sur ce cas.
        $pattern = '/<h[23][^>]*>\s*(?:(?:[eéÉ]tape|step|schritt|paso|passo|stap|steg)\s*(\d+)\s*[:.\-—]?\s*(.*?)|((\d+)[.)]\s*(.*?)))\s*<\/h[23]>(.*?)(?=<h[23]|$)/siu';
        if ( preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $m ) {
                $title = wp_strip_all_tags( ! empty( $m[2] ) ? $m[2] : ( $m[5] ?? '' ) );
                $desc  = trim( mb_substr( wp_strip_all_tags( $m[6] ?? '' ), 0, 250 ) );
                if ( empty( $title ) || mb_strlen( $title ) < 3 ) continue;
                $steps[] = array( 'name' => trim( $title ), 'text' => $desc );
            }
        }

        // Pattern 2: <ol><li>
        if ( empty( $steps ) && preg_match( '/<ol[^>]*>(.*?)<\/ol>/si', $content, $ol ) ) {
            // v4.1.56 — La liste de SOURCES/références générée par HTS (<ol class="hts-sources-list">)
            // n'est JAMAIS un tutoriel : detect_howto la prenait pour un HowTo (ex. 11 sources →
            // 11 faux HowToStep sur /aioseo-alternative/). La garde décorative .36 ne la couvre pas
            // (sa numérotation « 01. » est un compteur CSS, absente du HTML). On exclut la classe.
            $ol_is_sources = ( strpos( $ol[0], 'hts-sources-list' ) !== false );
            if ( ! $ol_is_sources && preg_match_all( '/<li[^>]*>(.*?)<\/li>/si', $ol[1], $lis ) && count( $lis[1] ) >= 3 ) {
                // v4.1.36 — NE PAS confondre une liste ordonnée DÉCORATIVE (widget stylé) avec un
                // tutoriel. Une vraie liste how-to en prose s'appuie sur la numérotation AUTO du
                // <ol> ; une liste stylée répète le numéro dans chaque <li> (<b>1</b>, <span>1</span>,
                // « 1. ») — c'est le pipeline animé de la home (<li><b>1</b><span>Plan…</span><em></em>)
                // que le plugin prenait pour un HowTo, avec des steps cassées « 1Plan de l'article ».
                // Si la majorité des <li> commencent par un numéro redondant → liste décorative → skip.
                $decor = 0;
                foreach ( $lis[1] as $li ) {
                    if ( preg_match( '#^\s*(?:<(?:b|strong|span|i|em|div)[^>]*>\s*\d{1,2}\s*</(?:b|strong|span|i|em|div)>|\d{1,2}\s*[.)°:\-])#i', $li ) ) {
                        $decor++;
                    }
                }
                if ( $decor < ceil( count( $lis[1] ) / 2 ) ) {
                    foreach ( $lis[1] as $li ) {
                        $t = trim( wp_strip_all_tags( $li ) );
                        // Sécurité : retire un numéro résiduel collé en tête (« 1Plan… » → « Plan… »).
                        $t = preg_replace( '/^\s*\d{1,2}\s*[.)°:\-]?\s*/u', '', $t );
                        if ( mb_strlen( $t ) < 8 ) continue; // v2.10.59: lowered from 10
                        $steps[] = array( 'name' => mb_substr( $t, 0, 80 ), 'text' => $t );
                    }
                }
            }
        }

        // v2.10.59 Pattern 3: numbered spans/divs (Elementor step widgets, moncoachbrico style)
        // Matches: <span>1</span><p>text</p> or <div>1</div><div>text</div>
        if ( empty( $steps ) ) {
            if ( preg_match_all( '/<(?:span|div|strong)[^>]*>\s*(\d{1,2})\s*<\/(?:span|div|strong)>\s*(?:<[^>]*>)*\s*([^<]{10,200})/si', $content, $nm, PREG_SET_ORDER ) ) {
                $numbered = array();
                foreach ( $nm as $n ) {
                    $num = (int) $n[1];
                    $text = trim( wp_strip_all_tags( $n[2] ) );
                    if ( $num >= 1 && $num <= 20 && mb_strlen( $text ) >= 8 ) {
                        $numbered[ $num ] = array( 'name' => mb_substr( $text, 0, 80 ), 'text' => $text );
                    }
                }
                ksort( $numbered );
                if ( count( $numbered ) >= 3 ) $steps = array_values( $numbered );
            }
        }

        // v2.10.59 Pattern 4: plain text numbered lines after "comment ça se passe" / "how it works"
        if ( empty( $steps ) ) {
            $how_pattern = '/(comment\s+[çc]a\s+se\s+passe|how\s+it\s+works|les\s+[eé]tapes|mode\s+d.emploi|proc[eé]dure)/iu';
            if ( preg_match( $how_pattern, $content, $_hm, PREG_OFFSET_CAPTURE ) ) {
                $after = wp_strip_all_tags( substr( $content, $_hm[0][1] ) ); // v4.1.64 : offset OCTET → substr (pas mb_substr)
                if ( preg_match_all( '/(?:^|\n)\s*(\d{1,2})\s*[.)\-:]\s*(.{10,200})/u', $after, $pl, PREG_SET_ORDER ) ) {
                    foreach ( $pl as $p ) {
                        $steps[] = array( 'name' => trim( $p[2] ), 'text' => trim( $p[2] ) );
                    }
                }
            }
        }

        return count( $steps ) >= 3 ? array_slice( $steps, 0, 15 ) : array();
    }

    /**
     * v1.1.15 — texte pret pour le JSON-LD : balises retirees, entites decodees
     * (« &hellip; », « &#8217; »), suspension d'extrait « [...] » retiree, espaces, retours
     * a la ligne et tabulations ramenes a un espace. Avec $max, coupe a la frontiere de mot
     * et termine par « … » au lieu de couper un mot en deux.
     *
     * @param  string $text Texte brut.
     * @param  int    $max  0 = pas de limite.
     * @return string
     */
    private static function clean_schema_text( $text, $max = 0 ) {
        $text = wp_strip_all_tags( str_replace( '<', ' <', (string) $text ) );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( '/\s*\[(?:…|\.\.\.)\]\s*$/u', '…', $text );
        $text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
        if ( $max > 0 && mb_strlen( $text ) > $max ) {
            $coupe  = mb_substr( $text, 0, $max );
            $espace = mb_strrpos( $coupe, ' ' );
            if ( false !== $espace && $espace > $max * 0.6 ) {
                $coupe = mb_substr( $coupe, 0, $espace );
            }
            $text = rtrim( $coupe, " \t,;:.-–—" ) . '…';
        }
        return $text;
    }

    private function build_howto_schema( $steps, $post ) {
        // v1.1.15 : textes nettoyes (retours a la ligne et tabulations bruts, mot coupe par
        // un mb_substr() a 250 caracteres, « [&hellip;] » d'extrait). Voir clean_schema_text().
        $items = array();
        foreach ( $steps as $s ) {
            $nom   = self::clean_schema_text( $s['name'], 110 );
            $texte = self::clean_schema_text( $s['text'], 500 );
            if ( $nom === '' ) {
                continue;
            }
            $items[] = array( '@type' => 'HowToStep', 'position' => count( $items ) + 1, 'name' => $nom, 'text' => $texte !== '' ? $texte : $nom );
        }
        $schema = array( '@context' => 'https://schema.org', '@type' => 'HowTo', 'name' => $this->schema_title( $post ), 'step' => $items );
        // v1.0.15 — @id ancre sur la page (sinon home_url()#howto, identique sur tout le site).
        $howto_permalink = get_permalink( $post );
        if ( $howto_permalink ) $schema['@id'] = $howto_permalink . '#howto';
        $ex = self::clean_schema_text( $this->get_schema_excerpt( $post ) );
        if ( $ex !== '' ) $schema['description'] = $ex;
        if ( has_post_thumbnail( $post ) ) {
            $img = wp_get_attachment_image_url( get_post_thumbnail_id( $post ), 'full' );
            if ( $img ) $schema['image'] = $img;
        }
        return $schema;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  DETECTION — VideoObject
     * ═══════════════════════════════════════════════════════════════ */

    private function detect_videos( $content ) {
        $videos = array();
        /*
         * v1.1.18 : un LIEN vers une video n'est pas une video de la page (report du payant
         * 4.1.263 / SCH-06). Un article qui citait une video YouTube en <a href> la declarait
         * comme la sienne, avec son titre et sa date de publication en guise de mise en ligne.
         * On retire les balises de lien AVANT de chercher : il reste les vraies integrations
         * (iframe, embed, bloc oEmbed).
         */
        $contenu_integrations = preg_replace( '/<(a|area)\b[^>]*>/i', '', (string) $content );
        if ( null === $contenu_integrations ) { $contenu_integrations = (string) $content; }
        $content = $contenu_integrations;
        foreach ( array( '/(?:youtube\.com\/(?:watch\?v=|embed\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/i', '/<!-- wp:embed.*?youtube.*?-->\s*<figure[^>]*>.*?(?:youtube\.com\/(?:watch\?v=|embed\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/si' ) as $p ) {
            if ( preg_match_all( $p, $content, $m ) ) {
                foreach ( $m[1] as $vid ) {
                    $videos[] = array( 'platform' => 'youtube', 'id' => $vid, 'url' => 'https://www.youtube.com/watch?v=' . $vid, 'embed' => 'https://www.youtube.com/embed/' . $vid, 'thumb' => 'https://img.youtube.com/vi/' . $vid . '/hqdefault.jpg' ); // v1.1.18 (SCH-06) : maxresdefault n'existe pas pour toutes les videos (vignette morte).
                }
            }
        }
        if ( preg_match_all( '/vimeo\.com\/(\d+)/i', $content, $vm ) ) {
            foreach ( $vm[1] as $vid ) {
                $videos[] = array( 'platform' => 'vimeo', 'id' => $vid, 'url' => 'https://vimeo.com/' . $vid, 'embed' => 'https://player.vimeo.com/video/' . $vid, 'thumb' => '' );
            }
        }
        $seen = array(); $unique = array();
        foreach ( $videos as $v ) { if ( isset( $seen[ $v['id'] ] ) ) continue; $seen[ $v['id'] ] = true; $unique[] = $v; }
        return array_slice( $unique, 0, 3 );
    }

    private function build_video_schema( $video, $post ) {
        $s = array(
            '@context'   => 'https://schema.org',
            '@type'      => 'VideoObject',
            'name'       => $this->schema_title( $post ),
            'contentUrl' => $video['url'],
            'embedUrl'   => $video['embed'],
            'uploadDate' => get_the_date( 'c', $post ),
        );

        // v1.0.15 — @id UNIQUE par video. Sans lui, output_graph derivait le meme @id
        // (home_url()#videoobject) pour toutes les videos : sur un article qui en contient
        // 2 ou 3, seule la PREMIERE survivait a la deduplication, les autres etaient
        // supprimees du graphe avant affichage.
        $video_permalink = get_permalink( $post );
        $video_slug      = ! empty( $video['id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $video['id'] ) : '';
        if ( $video_permalink && '' !== $video_slug ) {
            $s['@id'] = $video_permalink . '#video-' . $video_slug;
        }

        $desc = $this->get_schema_excerpt( $post );
        if ( ! $desc && ! ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $post ) ) ) $desc = wp_trim_words( htsfree_html_to_text( strip_shortcodes( (string) $post->post_content ) ), 30, '...' ); // v1.1.24 : rien d'un contenu reserve.
        if ( $desc ) $s['description'] = $desc;

        // v2.10.65: Thumbnail with dimensions
        if ( has_post_thumbnail( $post->ID ) ) {
            $thumb_id   = get_post_thumbnail_id( $post->ID );
            $thumb_url  = wp_get_attachment_image_url( $thumb_id, 'full' );
            $thumb_meta = wp_get_attachment_metadata( $thumb_id );
            if ( $thumb_url ) {
                $s['thumbnailUrl'] = $thumb_url;
                if ( $thumb_meta && isset( $thumb_meta['width'], $thumb_meta['height'] ) ) {
                    $s['thumbnail'] = array(
                        '@type'  => 'ImageObject',
                        'url'    => $thumb_url,
                        'width'  => (int) $thumb_meta['width'],
                        'height' => (int) $thumb_meta['height'],
                    );
                }
            }
        } elseif ( ! empty( $video['thumb'] ) ) {
            $s['thumbnailUrl'] = $video['thumb'];
        }

        // v2.10.65: Duration if available (ISO 8601)
        if ( ! empty( $video['duration'] ) ) {
            $s['duration'] = $video['duration'];
        }

        // Publisher reference
        $s['publisher'] = array( '@id' => home_url( '/#organization' ) );

        return $s;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  DETECTION — ItemList
     * ═══════════════════════════════════════════════════════════════ */

    /** v1.1.24 : etapes au nom lisible (3 caracteres et plus apres nettoyage), sans doublon. */
    private static function vraies_etapes( $steps ) {
        $out = array();
        $vus = array();
        foreach ( (array) $steps as $st ) {
            $n = is_array( $st ) ? self::clean_schema_text( isset( $st['name'] ) ? $st['name'] : '', 110 ) : '';
            $k = mb_strtolower( $n );
            if ( mb_strlen( $n ) < 3 || isset( $vus[ $k ] ) ) {
                continue;
            }
            $vus[ $k ] = true;
            $out[]     = $st;
        }
        return $out;
    }

    /**
     * v1.1.24 : la page sort-elle deja un HowTo (JSON-LD dans le contenu, bloc « how-to »
     * de Yoast ou Rank Math, microdonnees) ? Alors pas de second HowTo automatique.
     */
    private static function contient_howto( $raw ) {
        $raw = (string) $raw;
        return (bool) preg_match( '/"@type"\s*:\s*"HowTo"|wp:yoast\/how-to-block|wp:rank-math\/howto-block|itemtype=["\']https?:\/\/schema\.org\/HowTo["\']/i', $raw );
    }

    /**
     * v1.1.24 : une fiche produit WooCommerce n'est ni un tutoriel ni une liste « top N ».
     *
     * @param  WP_Post $post Contenu.
     * @return bool
     */
    private static function est_fiche_produit( $post ) {
        return $post && isset( $post->post_type ) && in_array( $post->post_type, array( 'product', 'product_variation' ), true );
    }

    /**
     * v1.1.24 : retire les blocs d'avis clients (CusRev, onglet WooCommerce, Judge.me, Yotpo,
     * #reviews) du HTML lu par les detecteurs FAQ et HowTo. Retrait de l'element entier ;
     * sans fermeture trouvee, seule la balise ouvrante part.
     *
     * @param  string $html HTML.
     * @return string
     */
    private static function sans_blocs_avis( $html ) {
        $html = (string) $html;
        if ( '' === $html || ! preg_match( '/cr-reviews|cr-all-reviews|ivole|woocommerce-reviews|judgeme|jdgm|yotpo|reviews/i', $html ) ) {
            return $html;
        }
        $marque  = '/^(?:cr-reviews|cr-all-reviews|ivole|woocommerce-reviews|judgeme|jdgm|yotpo)/i';
        $vides   = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );
        $depart  = 0;
        $garde   = 0;
        // Garde-fou sur le nombre de balises lues ; la boucle avance toujours.
        while ( $garde++ < 20000 && preg_match( '/<([a-z][a-z0-9]*)\b[^>]*>/i', $html, $o, PREG_OFFSET_CAPTURE, $depart ) ) {
            $balise = $o[0][0];
            $pos    = $o[0][1];
            $nom    = strtolower( $o[1][0] );
            $avis   = false;
            if ( preg_match( '/\bclass\s*=\s*(["\'])(.*?)\1/is', $balise, $c ) ) {
                foreach ( preg_split( '/\s+/', trim( $c[2] ) ) as $jeton ) {
                    if ( '' !== $jeton && preg_match( $marque, $jeton ) ) { $avis = true; break; }
                }
            }
            if ( ! $avis && preg_match( '/\bid\s*=\s*(["\'])(.*?)\1/is', $balise, $c ) ) {
                $id   = trim( $c[2] );
                $avis = ( 'reviews' === strtolower( $id ) || preg_match( $marque, $id ) );
            }
            if ( ! $avis ) {
                $depart = $pos + strlen( $balise );
                continue;
            }
            $fin = $pos + strlen( $balise );
            if ( ! in_array( $nom, $vides, true ) && '/>' !== substr( $balise, -2 ) ) {
                $profondeur = 1;
                $curseur    = $fin;
                $fin        = -1;
                while ( preg_match( '/<(\/?)' . preg_quote( $nom, '/' ) . '\b[^>]*>/i', $html, $t, PREG_OFFSET_CAPTURE, $curseur ) ) {
                    $curseur = $t[0][1] + strlen( $t[0][0] );
                    if ( '/' === $t[1][0] ) {
                        if ( --$profondeur === 0 ) { $fin = $curseur; break; }
                    } elseif ( '/>' !== substr( $t[0][0], -2 ) ) {
                        $profondeur++;
                    }
                }
                if ( $fin < 0 ) {
                    $fin = $pos + strlen( $balise ); // pas de fermeture : on ne retire que la balise ouvrante
                }
            }
            $html   = substr( $html, 0, $pos ) . substr( $html, $fin );
            $depart = $pos;
        }
        return $html;
    }

    private function detect_itemlist( $content, $post ) {
        if ( self::est_fiche_produit( $post ) ) return array(); // v1.1.24 : pas de liste « top N » par motif sur une fiche produit
        $title = get_the_title( $post );
        if ( ! preg_match( '/\b(\d+)\s*(meilleur|best|top|conseil|astuce|tip|raison|reason|façon|way|outil|tool|étape|step|erreur|error|avantage|benefit|idée|idea|exemple|example|film|livre|book)/ui', $title ) ) return array();
        $items = array();
        if ( preg_match_all( '/<h2[^>]*>(.*?)<\/h2>/si', $content, $h2s ) ) {
            foreach ( $h2s[1] as $h2 ) {
                $t = wp_strip_all_tags( $h2 );
                if ( mb_strlen( $t ) < 5 ) continue;
                if ( preg_match( '/^(faq|conclusion|sources?|références?|sommaire|table des|en résumé|pour aller)/ui', $t ) ) continue;
                $items[] = $t;
            }
        }
        return count( $items ) >= 3 ? array_slice( $items, 0, 20 ) : array();
    }

    private function build_itemlist_schema( $items, $post ) {
        $els = array();
        foreach ( $items as $i => $name ) $els[] = array( '@type' => 'ListItem', 'position' => $i + 1, 'name' => $name );
        $schema = array( '@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => $this->schema_title( $post ), 'numberOfItems' => count( $els ), 'itemListElement' => $els );
        // v1.0.15 — @id ancre sur la page (sinon home_url()#itemlist, identique sur tout le site).
        $list_permalink = get_permalink( $post );
        if ( $list_permalink ) $schema['@id'] = $list_permalink . '#itemlist';
        return $schema;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  SPEAKABLE
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * v3.20.2: Enrich a Person entity with full E-E-A-T data from Knowledge Graph + Migration.
     */
    private static function enrich_person_entity( $person ) {
        $user_id = 0;

        // v3.20.3: Robust user matching — @id, url, name fallbacks
        if ( ! $user_id && isset( $person['@id'] ) ) {
            if ( preg_match( '~/author/([^/#]+)~', $person['@id'], $m ) ) { // v1.0.12 : délimiteur ~ (le # dans la classe cassait le motif #-délimité → « Unknown modifier »)
                $u = get_user_by( 'slug', $m[1] );
                if ( $u ) $user_id = $u->ID;
            }
        }
        if ( ! $user_id && isset( $person['url'] ) ) {
            if ( preg_match( '#/author/([^/]+)/?$#', $person['url'], $m ) ) {
                $u = get_user_by( 'slug', $m[1] );
                if ( $u ) $user_id = $u->ID;
            }
        }
        if ( ! $user_id && isset( $person['name'] ) ) {
            global $wpdb;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core users table lookup by display_name, for which no get_user_by() variant exists; the value is bound via $wpdb->prepare() and this one-off author match is not row-cacheable.
            $found = $wpdb->get_var( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE display_name = %s LIMIT 1",
                $person['name']
            ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if ( $found ) $user_id = (int) $found;
        }

        if ( ! $user_id ) return $person;

        // v1.0.12 (parité payant enrich sameAs) : le formulaire free collecte
        // Wikipedia/Wikidata/ORCID/Scholar/GitHub mais le graphe front ne les
        // émettait jamais (E-E-A-T affaibli). On pose le sameAs complet depuis
        // les métas auteur, comme le payant (100 % local, aucune URL inventée).
        if ( class_exists( 'HTSFree_Author_Schema' ) ) {
            $same_as = HTSFree_Author_Schema::get_author_same_as( $user_id );
            if ( ! empty( $same_as ) ) $person['sameAs'] = array_values( $same_as );
        }

        // v3.20.3: Always enrich knowsAbout
        if ( class_exists( 'HTSFree_Author_Schema_Migration' ) ) {
            $knows = HTSFree_Author_Schema_Migration::get_field( $user_id, 'knows_about' );
            if ( $knows ) $person['knowsAbout'] = array_filter( array_map( 'trim', explode( ',', $knows ) ) );

            $job = HTSFree_Author_Schema_Migration::get_field( $user_id, 'job_title' );
            if ( $job ) $person['jobTitle'] = $job;
        }

        return $person;
    }

    private function build_speakable_schema( $post ) {
        // v3.20.0: Theme-aware speakable — detect content wrapper from active theme/builder
        $c = $post->post_content ?? '';
        $sel = self::detect_speakable_selectors( $c );
        return array(
            '@context' => 'https://schema.org', '@type' => 'WebPage',
            'name' => $this->schema_title( $post ), 'url' => get_permalink( $post ),
            'speakable' => array( '@type' => 'SpeakableSpecification', 'cssSelector' => $sel ),
        );
    }

    /**
     * v3.20.0: Detect correct CSS selectors for speakable based on theme/builder.
     * Avoids hardcoded .entry-content that fails on Elementor/Divi/etc.
     */
    private static function detect_speakable_selectors( $content ) {
        $sel = array();

        // TL;DR blockquote priority
        if ( strpos( $content, 'essentiel en 30' ) !== false ) {
            $sel[] = '[data-elementor-type] h1, .entry-title, h1';
            $sel[] = 'blockquote:first-of-type';
            return $sel;
        }

        // Detect builder/theme
        $is_elementor = ( strpos( $content, 'elementor' ) !== false || defined( 'ELEMENTOR_VERSION' ) );
        $is_divi = ( strpos( $content, 'et_pb_' ) !== false || defined( 'ET_BUILDER_VERSION' ) );
        $is_oxygen = defined( 'CT_VERSION' );
        $is_bricks = defined( 'BRICKS_VERSION' );
        $is_generatepress = ( strpos( get_template(), 'generatepress' ) !== false );
        $is_astra = ( strpos( get_template(), 'astra' ) !== false );

        // Title selector (most reliable)
        if ( $is_elementor ) {
            $sel[] = '.elementor-heading-title';
            $sel[] = '.elementor-widget-theme-post-content p:first-of-type';
        } elseif ( $is_divi ) {
            $sel[] = '.et_pb_post_title h1';
            $sel[] = '.et_pb_post_content p:first-of-type';
        } elseif ( $is_oxygen ) {
            $sel[] = '.ct-headline';
            $sel[] = '.ct-text-block p:first-of-type';
        } elseif ( $is_bricks ) {
            $sel[] = '.brxe-post-title';
            $sel[] = '.brxe-post-content p:first-of-type';
        } else {
            // Standard themes (GeneratePress, Astra, TwentyTwenty, etc.)
            $sel[] = 'h1.entry-title, h1.post-title, h1';
            // Try multiple common content wrappers
            if ( $is_generatepress ) {
                $sel[] = '.entry-content p:first-of-type';
            } elseif ( $is_astra ) {
                $sel[] = '.entry-content p:first-of-type';
            } else {
                $sel[] = '.entry-content p:first-of-type, .post-content p:first-of-type, article p:first-of-type';
            }
        }

        return $sel;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  AUTO-DETECTION — Sprint Robustesse
     *
     *  Conservative detection: better to miss than to generate wrong schema.
     *  Each function returns array (data for build_*) or false.
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * Detect Recipe from:
     * - WP Recipe Maker plugin (wprm_recipe post type or shortcode)
     * - Tasty Recipes shortcode
     * - Content patterns: ingredients list + cooking instructions
     */
    private function detect_recipe( $post, $content ) {
        $raw = $post->post_content;

        // Plugin: WP Recipe Maker
        // v1.1.18 : quand un plugin de recette balise deja, HTS ne balise pas (report du payant
        // 4.1.263 / SCH-02). La sentinelle array() publiait une Recipe SQUELETTE a cote de la
        // fiche complete du plugin : champs obligatoires manquants en Search Console.
        if ( strpos( $raw, '[wprm-recipe' ) !== false || $post->post_type === 'wprm_recipe' ) {
            return false;
        }

        // Plugin: Tasty Recipes
        if ( strpos( $raw, '[tasty-recipe' ) !== false ) {
            return false; // v1.1.18 (SCH-02)
        }

        // v4.0.168 Plugin: Cooked / Recipe Card Blocks / WP Ultimate Recipe
        if ( strpos( $raw, '[cooked-' ) !== false || strpos( $raw, 'wp-block-recipe-card' ) !== false
             || strpos( $raw, '[ultimate-recipe' ) !== false || $post->post_type === 'cp_recipe' ) {
            return false; // v1.1.18 (SCH-02)
        }

        // ═══ Content-based — v4.1.30 DURCI (anti faux positifs GSC « Recipe ») ═══
        // Bug historique : signaux « 2 sur 3 » avec regex SANS limite de mot.
        //   • « audit fixed in 1 click » matchait « 1 cl » (unité collée au mot suivant),
        //   • « fournisseur » / « provenant » matchaient les mots four / oven en sous-chaîne,
        //   • le seul mot « Recipe » d'une page qui LISTE les types de schéma suffisait.
        // → Recipe émis sur /documentation…/, /pricing/, /faq…/ (13 champs « manquants » GSC).
        //
        // Nouveau contrat HAUTE PRÉCISION : une recette SE DÉFINIT par une vraie liste
        // d'ingrédients quantifiés. On EXIGE donc ≥3 lignes « nombre + unité » BORNÉES
        // par des limites de mot (\b) — un signal quasi impossible à déclencher par
        // accident sur une page marketing — PLUS un signal de contexte (intitulé
        // « Ingrédients », mot recette non ambigu, ou vrai temps de cuisson).
        // Sans liste d'ingrédients réelle → on n'émet JAMAIS de Recipe en auto.

        // Signal FORT & OBLIGATOIRE : ≥3 tokens « quantité + unité » isolés. Le \b final
        // est la clé anti-régression : l'unité doit être un token complet, pas un début
        // de mot → « 1 click » (1 cl), « 5 languages » (5 l), « 2 GB » (2 g), « 4 GHz »
        // (4 g) ne matchent plus. Unités culinaires FR + EN uniquement.
        $unit = 'g|kg|mg|gr|grammes?|ml|cl|dl|l|litres?|c\.?\s?[àa]\.?\s?[sc]\.?|c[àa][sc]|cuill[eè]res?|cuil\.?|tasses?|cups?|oz|lb|livres?|pinc[ée]es?|pinch|gousses?|sachets?|brins?|tranches?|noix|c\.?\s?[àa]\s?(?:soupe|caf[ée])';
        $ing_regex = '/(?:^|[\s>•·▪◦\-–—\*\|\(])\d+(?:[.,\/]\d+)?\s?(?:' . $unit . ')\b/iu';
        $ingredient_lines = preg_match_all( $ing_regex, $content, $_im );

        if ( $ingredient_lines < 3 ) {
            return false; // pas de vraie liste d'ingrédients → jamais de Recipe auto
        }

        // Signal de CONTEXTE — au moins un, tous BORNÉS (\b), sans four/oven/cooking/recipe
        // (retirés : trop fréquents en sous-texte SEO/marketing anglais, cf. bug).
        $has_context = ( preg_match( '/\bingr[ée]dients?\b/iu', $content )
                        || preg_match( '/\bingredients?\b/iu', $content ) );
        if ( ! $has_context ) {
            $recipe_words = array( 'recette', 'recettes', 'ricetta', 'rezept', 'receta', 'preparazione' );
            $title_lower  = mb_strtolower( $post->post_title );
            foreach ( $recipe_words as $w ) {
                if ( mb_strpos( $title_lower, $w ) !== false ) { $has_context = true; break; }
            }
        }
        $has_time = (bool) preg_match( '/\b(pr[ée]paration|pr[ée]p|cuisson|cooking|baking)\b\s*:?\s*\d+\s*(min|minutes?|h|heures?|hours?)\b/iu', $content );

        if ( ! $has_context && ! $has_time ) {
            return false; // liste d'ingrédients mais aucun contexte recette → on s'abstient
        }

        // Extraction temps prép/cuisson (bornée).
        $data = array();
        if ( preg_match( '/\bpr[ée]p(?:aration)?\b\.?\s*:?\s*(\d+)\s*(min|minutes?|h|heures?)\b/iu', $content, $tm ) ) {
            $data['recipe_prep_time'] = stripos( $tm[2], 'h' ) === 0 ? (int) $tm[1] * 60 : (int) $tm[1];
        }
        if ( preg_match( '/\b(cuisson|cooking|baking)\b\s*:?\s*(\d+)\s*(min|minutes?|h|heures?)\b/iu', $content, $tm ) ) {
            $data['recipe_cook_time'] = stripos( $tm[3], 'h' ) === 0 ? (int) $tm[2] * 60 : (int) $tm[2];
        }

        return $data;
    }

    /**
     * Detect Event from:
     * - The Events Calendar plugin (tribe_events post type)
     * - Events Manager, Modern Events Calendar
     * - Content with future date + location patterns
     */
    private function detect_event( $post, $content ) {
        // Plugin: The Events Calendar (v2.10.65: enriched with timezone, online event, venue city)
        if ( $post->post_type === 'tribe_events' && class_exists( 'Tribe__Events__Main' ) ) {
            $data = array();
            $start = get_post_meta( $post->ID, '_EventStartDate', true );
            $end   = get_post_meta( $post->ID, '_EventEndDate', true );
            if ( $start ) $data['event_start'] = $start;
            if ( $end )   $data['event_end']   = $end;
            $tz = get_post_meta( $post->ID, '_EventTimezone', true );
            if ( $tz ) $data['event_timezone'] = $tz;
            $venue_id = (int) get_post_meta( $post->ID, '_EventVenueID', true );
            if ( $venue_id ) {
                $data['event_location'] = get_the_title( $venue_id );
                $data['event_address']  = get_post_meta( $venue_id, '_VenueAddress', true );
                $venue_city = get_post_meta( $venue_id, '_VenueCity', true );
                if ( $venue_city ) $data['event_city'] = $venue_city;
            }
            if ( get_post_meta( $post->ID, '_tribe_events_is_virtual', true ) === 'yes' ) {
                $data['event_status'] = 'EventMovedOnline';
                $vurl = get_post_meta( $post->ID, '_tribe_events_virtual_url', true );
                if ( $vurl ) $data['event_url'] = $vurl;
            }
            $cost = get_post_meta( $post->ID, '_EventCost', true );
            if ( $cost !== '' && $cost !== false ) $data['event_price'] = preg_replace( '/[^\d.]/', '', $cost );
            return $data;
        }

        // Plugin: Events Manager
        if ( $post->post_type === 'event' ) {
            $data = array();
            $start = get_post_meta( $post->ID, '_event_start_date', true );
            if ( $start ) $data['event_start'] = $start;
            $end = get_post_meta( $post->ID, '_event_end_date', true );
            if ( $end ) $data['event_end'] = $end;
            return $data;
        }

        // v2.10.65: Plugin: EventOn (ajde_events post_type)
        if ( $post->post_type === 'ajde_events' && class_exists( 'EventON' ) ) {
            $start_unix = (int) get_post_meta( $post->ID, 'evcal_srow', true );
            $end_unix   = (int) get_post_meta( $post->ID, 'evcal_erow', true );
            if ( $start_unix ) {
                $data = array(
                    'event_start' => gmdate( 'c', $start_unix ),
                    'event_end'   => $end_unix ? gmdate( 'c', $end_unix ) : gmdate( 'c', $start_unix ),
                );
                $loc = get_post_meta( $post->ID, 'evcal_location_name', true );
                $addr = get_post_meta( $post->ID, 'evcal_location', true );
                if ( $loc )  $data['event_location'] = $loc;
                if ( $addr ) $data['event_address']  = $addr;
                return $data;
            }
        }

        // Plugin: Modern Events Calendar (v2.10.65: enriched with venue)
        if ( $post->post_type === 'mec-events' ) {
            $data = array();
            $mec_start = get_post_meta( $post->ID, 'mec_start_date', true );
            if ( $mec_start ) $data['event_start'] = $mec_start;
            $mec_end = get_post_meta( $post->ID, 'mec_end_date', true );
            if ( $mec_end ) $data['event_end'] = $mec_end;
            $loc_id = (int) get_post_meta( $post->ID, 'mec_location_id', true );
            if ( $loc_id ) {
                $loc_terms = get_the_terms( $post, 'mec_location' );
                if ( $loc_terms && ! is_wp_error( $loc_terms ) ) {
                    $data['event_location'] = $loc_terms[0]->name;
                }
            }
            return $data;
        }

        // v3.61.0 (LOT 5) — La détection Event "content-based" est la plus
        // sujette aux faux positifs : la page d'accueil, le shop WooCommerce ou
        // une landing promo contiennent souvent un mot type "réservation"/"booking"
        // + une date future → Event injecté à tort (incohérent par post_type).
        // On exclut donc explicitement la home statique et la page boutique.
        $front_id = (int) get_option( 'page_on_front' );
        if ( $front_id && (int) $post->ID === $front_id ) {
            return false;
        }
        if ( function_exists( 'wc_get_page_id' ) && (int) $post->ID === (int) wc_get_page_id( 'shop' ) ) {
            return false;
        }

        // Content-based: need future date + event signals
        $lower = mb_strtolower( $content );
        // v4.1.30 : limites de mot (\b) — sinon « event » matchait « prevent »/« eventually »
        // en sous-chaîne. Combiné à la date-future obligatoire ci-dessous, faux positif ~nul.
        $has_event_word = (bool) preg_match( '/\b(inscription|registration|anmeldung|inscripci[óo]n|r[ée]servation|booking|[ée]v[ée]nement|event|conf[ée]rence|conference|webinaire|webinar|atelier|workshop|salon|s[ée]minaire|seminar)\b/iu', $lower );
        if ( ! $has_event_word ) return false;

        // Look for a future date in content
        if ( preg_match( '/(\d{1,2})\s*(janvier|février|mars|avril|mai|juin|juillet|août|septembre|octobre|novembre|décembre|january|february|march|april|may|june|july|august|september|october|november|december)\s*(\d{4})/iu', $content, $dm ) ) {
            $date_str = $dm[1] . ' ' . $dm[2] . ' ' . $dm[3];
            $ts = strtotime( $date_str );
            // v3.61.0 (LOT 5) — borne le futur à ~3 ans : une date trop lointaine
            // (mention de copyright, échéance légale, "2099"…) n'est pas un Event.
            if ( $ts && $ts > time() && $ts < ( time() + 3 * YEAR_IN_SECONDS ) ) {
                return array( 'event_start' => wp_date( 'Y-m-d', $ts ) );
            }
        }

        return false;
    }

    /**
     * Detect Course from:
     * - LearnDash, Sensei, Tutor LMS, LifterLMS post types
     * - Content patterns: programme, modules, durée, instructeur
     */
    private function detect_course( $post, $content ) {
        // Plugin: LearnDash
        if ( $post->post_type === 'sfwd-courses' ) {
            $data = array( 'course_name' => get_the_title( $post ) );
            $price = get_post_meta( $post->ID, '_sfwd-courses_course_price', true );
            if ( $price ) $data['course_price'] = $price;
            return $data;
        }

        // Plugin: Sensei LMS
        if ( $post->post_type === 'course' && class_exists( 'Sensei_Main' ) ) {
            return array( 'course_name' => get_the_title( $post ) );
        }

        // Plugin: Tutor LMS
        if ( $post->post_type === 'courses' && defined( 'TUTOR_VERSION' ) ) {
            $data = array( 'course_name' => get_the_title( $post ) );
            $price = get_post_meta( $post->ID, '_tutor_course_price', true );
            if ( $price ) $data['course_price'] = $price;
            return $data;
        }

        // Plugin: LifterLMS
        if ( $post->post_type === 'course' && class_exists( 'LifterLMS' ) ) {
            return array( 'course_name' => get_the_title( $post ) );
        }

        // v3.20.2: Content-based Course detection DISABLED — too many false positives
        // (words like "programme", "objectifs", "compétences" trigger on non-course sites).
        // Course schema is now ONLY injected for LMS plugin CPTs (LearnDash, Sensei, Tutor, Lifter).
        return false;

        $data = array( 'course_name' => get_the_title( $post ) );
        // Try to extract duration
        if ( preg_match( '/(dur[ée]e|duration)\s*:?\s*(\d+)\s*(h|heures?|hours?|jours?|days?|semaines?|weeks?)/iu', $content, $dur ) ) {
            $data['course_duration'] = $dur[2] . ' ' . $dur[3];
        }
        return $data;
    }

    /**
     * Detect Review from:
     * - Star rating patterns (X/5, X/10, ★)
     * - Review verdict patterns in title or content
     */
    private function detect_review( $post, $content ) {
        // v3.64.16 — SECURITY (anti Google manual action): NE JAMAIS auto-émettre un
        // Review/AggregateRating « maison ». L'ancienne heuristique fabriquait un Review
        // dont author = l'auteur de l'article et itemReviewed = le sujet de l'article
        // lui-même (auto-review : un éditeur qui note son propre sujet). Google traite
        // cela comme une violation de données structurées → action manuelle + perte de
        // TOUS les rich results du site.
        //
        // Règle : aucun Review n'est jamais auto-émis depuis ce chemin.
        //
        // NB : les avis légitimes restent émis par les chemins dédiés et non modifiés
        // (avis WooCommerce natifs sur les fiches produit, saisie manuelle du type
        // Review). L'AggregateRating global d'Organisation n'est plus emis (1.1.22).
        //
        // Ce chemin AUTO ne peut produire qu'un Review auto-rédigé (author = auteur du
        // post, itemReviewed = sujet du post). Un Review dont itemReviewed est la page /
        // le site / l'org lui-même est interdit (auto-review) → on n'émet JAMAIS de
        // Review auto ici. L'ancienne heuristique (mots-clés du titre + pattern
        // « Note : 8/10 » → author = post_author) a été retirée : c'était la cause
        // directe de l'auto-review pénalisable.
        return false;
    }

    /**
     * Detect LocalBusiness page:
     * - Contact/About page with address + phone
     * - Only on pages (not posts)
     */
    private function detect_local_business_page( $post, $content ) {
        $slug  = $post->post_name;
        $lower = mb_strtolower( $content );

        // Must be a contact/about-like page
        $contact_slugs = array( 'contact', 'a-propos', 'about', 'about-us', 'notre-agence', 'qui-sommes-nous', 'impressum', 'kontakt', 'contacto', 'chi-siamo', 'quem-somos' );
        $is_contact = false;
        foreach ( $contact_slugs as $s ) {
            if ( strpos( $slug, $s ) !== false ) { $is_contact = true; break; }
        }

        if ( ! $is_contact ) {
            // Also check title
            $title_lower = mb_strtolower( $post->post_title );
            $contact_titles = array( 'contact', 'à propos', 'about', 'qui sommes', 'notre agence', 'impressum', 'kontakt', 'quiénes somos', 'chi siamo' );
            foreach ( $contact_titles as $t ) {
                if ( mb_strpos( $title_lower, $t ) !== false ) { $is_contact = true; break; }
            }
        }
        if ( ! $is_contact ) return false;

        // Need at least address OR phone in content
        $has_phone   = (bool) preg_match( '/(?:\+?\d{1,4}[\s.-]?)?\(?\d{1,5}\)?[\s.-]?\d{2,5}[\s.-]?\d{2,5}[\s.-]?\d{0,5}/', $content );
        $has_address = (bool) preg_match( '/\d{4,5}\s+\w/u', $content ); // postal code followed by city
        $has_tel     = ( strpos( $lower, 'tel:' ) !== false || strpos( $lower, 'téléphone' ) !== false || strpos( $lower, 'phone' ) !== false || strpos( $lower, 'telefon' ) !== false );

        // Check if LocalBusiness global settings exist (more reliable)
        $global = self::get_local_settings();
        $has_global = ! empty( $global['address'] ) || ! empty( $global['phone'] );

        return $has_global || ( $has_phone && ( $has_address || $has_tel ) );
    }

    /**
     * Detect JobPosting from:
     * - WP Job Manager plugin (job_listing post type)
     * - Simple Job Board, WP Job Openings
     * - Content patterns: salary + apply + job requirements
     */
    private function detect_job_posting( $post, $content ) {
        // Plugin: WP Job Manager
        if ( $post->post_type === 'job_listing' ) {
            $data = array( 'job_title' => get_the_title( $post ) );
            $loc = get_post_meta( $post->ID, '_job_location', true );
            if ( $loc ) $data['job_location'] = $loc;
            $company = get_post_meta( $post->ID, '_company_name', true );
            if ( $company ) $data['job_company'] = $company;
            $type = get_post_meta( $post->ID, '_job_type', true );
            if ( $type ) $data['job_employment_type'] = strtoupper( str_replace( array( '-', ' ' ), '_', $type ) );
            return $data;
        }

        // Plugin: Simple Job Board
        if ( $post->post_type === 'jobpost' ) {
            return array( 'job_title' => get_the_title( $post ) );
        }

        // Plugin: WP Job Openings
        if ( $post->post_type === 'awsm_job_openings' ) {
            return array( 'job_title' => get_the_title( $post ) );
        }

        // Content-based: need job title signals + apply/salary
        $lower = mb_strtolower( $content );
        $title_lower = mb_strtolower( $post->post_title );
        $signals = 0;

        // Must have job-related word in TITLE (not just content — too many false positives)
        $title_job_words = array( 'recrutement', 'hiring', 'we\'re hiring', 'on recrute', 'offre d\'emploi', 'job', 'stellenangebot', 'oferta de empleo', 'poste à pourvoir', 'cdi', 'cdd', 'stage', 'alternance' );
        $has_job_title = false;
        foreach ( $title_job_words as $w ) {
            if ( mb_strpos( $title_lower, $w ) !== false ) { $has_job_title = true; break; }
        }
        if ( ! $has_job_title ) return false;

        // Content must have apply/salary signals
        // Use word boundary \b to prevent 'intern' matching 'internal'
        $apply_patterns = array(
            '/\b(postuler|candidature|candidater|apply now|bewerben|solicitar)\b/iu',
            '/\b(salaire|salary|rémunération|compensation|gehalt|sueldo)\b/iu',
            '/\b(contrat|contract|temps plein|full[\s-]time|part[\s-]time|teilzeit)\b/iu',
            '/\b(télétravail|remote work|home[\s-]?office|freelance)\b/iu',
        );
        foreach ( $apply_patterns as $p ) {
            if ( preg_match( $p, $content ) ) { $signals++; }
        }

        if ( $signals < 1 ) return false;
        return array( 'job_title' => get_the_title( $post ) );
    }

    /**
     * Detect SoftwareApplication from:
     * - Download/app pages with version + OS requirements
     * - Plugin/theme pages
     */
    private function detect_software( $post, $content ) {
        $lower = mb_strtolower( $content );
        $title_lower = mb_strtolower( $post->post_title );
        $signals = 0;

        // MUST have software keyword in TITLE (not just content — avoids homepage false positives)
        $sw_title_words = array( 'logiciel', 'software', 'application', 'app', 'plugin', 'extension', 'outil', 'tool', 'saas' );
        $has_sw_title = false;
        foreach ( $sw_title_words as $w ) {
            // Use word boundary to avoid "tool" matching in "tooltip" etc.
            if ( preg_match( '/\b' . preg_quote( $w, '/' ) . '\b/iu', $post->post_title ) ) {
                $has_sw_title = true;
                $signals++;
                break;
            }
        }
        if ( ! $has_sw_title ) return false;

        // Version pattern
        if ( preg_match( '/v(?:ersion)?\s*\.?\s*\d+\.\d+/i', $content ) ) $signals++;

        // Download/install signals (word boundary)
        if ( preg_match( '/\b(télécharger|download|installer|install|herunterladen|descargar|scaricare)\b/iu', $content ) ) $signals++;

        // Pricing signals only count if specific to the software (not generic SaaS pricing)
        if ( preg_match( '/\b(plan gratuit|free plan|essai gratuit|free trial|open[\s-]?source)\b/iu', $content ) ) $signals++;

        // OS/platform mentions
        // v1.1.18 : bornes de mot. Sans elles, « ios » se trouvait dans « scenarios » ou
        // « curiosite », et une page quelconque au titre « outil » gagnait son 2e signal.
        if ( preg_match( '/\b(windows|macos|linux|ios|android)\b/iu', $content ) ) $signals++;

        if ( $signals < 2 ) return false;

        // v4.1.31 — FIX clés : detect_software renvoyait 'software_name'/'software_os'
        // alors que build_software_schema lit 'soft_name'/'soft_os'/'soft_category'.
        // Conséquence : le SoftwareApplication AUTO sortait sans operatingSystem ni
        // applicationCategory → « élément non valide » Google (≥2 propriétés requises
        // parmi offers/aggregateRating/applicationCategory/operatingSystem). On aligne
        // les clés ET on garantit 2 propriétés valides (operatingSystem + category).
        $os = preg_match( '/\bwordpress\b/i', $post->post_title . ' ' . $content ) ? 'WordPress' : 'Web';
        $data = array(
            'soft_name'     => get_the_title( $post ),
            'soft_os'       => $os,
            'soft_category' => 'BusinessApplication',
        );

        return $data;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  SCHEMA PRO — Register post meta for Gutenberg REST save
     *  (same pattern as canonical + robots — required for block editor)
     * ═══════════════════════════════════════════════════════════════ */

    public function register_schema_pro_meta() {
        foreach ( get_post_types( array( 'public' => true ) ) as $pt ) {
            register_post_meta( $pt, self::META_TYPE, array(
                'show_in_rest'  => true,
                'single'        => true,
                'type'          => 'string',
                'default'       => 'auto',
                'auth_callback' => function() { return current_user_can( 'edit_posts' ); },
            ) );
            register_post_meta( $pt, self::META_DATA, array(
                'show_in_rest'  => array(
                    'schema' => array(
                        'type'                 => 'object',
                        'additionalProperties' => array( 'type' => 'string' ),
                    ),
                ),
                'single'        => true,
                'type'          => 'object',
                'default'       => array(),
                'auth_callback' => function() { return current_user_can( 'edit_posts' ); },
            ) );
        }
    }

    /* ═══════════════════════════════════════════════════════════════
     *  SCHEMA PRO — Meta Box (post editor)
     * ═══════════════════════════════════════════════════════════════ */

    public function add_schema_pro_metabox() {
        $post_types = get_post_types( array( 'public' => true ), 'names' );
        foreach ( $post_types as $pt ) {
 add_meta_box( 'hts-schema-pro', 'HTS Schema', array( $this, 'render_schema_pro_metabox' ), $pt, 'side', 'default' );
        }
    }

    /**
     * Translated, human-readable label for a Schema Pro type.
     * Lives in a method (not the PRO_TYPES const) because const array
     * values cannot hold gettext calls.
     *
     * @param string $key @type key from PRO_TYPES.
     * @return string
     */
    private static function pro_type_label( $key ) {
        switch ( $key ) {
            case 'auto':                return __( 'Auto-detect (default)', 'hack-the-seo' );
            case 'Product':             return __( 'Product', 'hack-the-seo' );
            case 'LocalBusiness':       return __( 'LocalBusiness (business)', 'hack-the-seo' );
            case 'Event':               return __( 'Event', 'hack-the-seo' );
            case 'Course':              return __( 'Course (training)', 'hack-the-seo' );
            case 'Recipe':              return __( 'Recipe', 'hack-the-seo' );
            case 'JobPosting':          return __( 'JobPosting (job offer)', 'hack-the-seo' );
            case 'Book':                return __( 'Book', 'hack-the-seo' );
            case 'Review':              return __( 'Review', 'hack-the-seo' );
            case 'SoftwareApplication': return __( 'SoftwareApplication (software)', 'hack-the-seo' );
            case 'NewsArticle':         return __( 'NewsArticle (news)', 'hack-the-seo' );
            case 'BlogPosting':         return __( 'BlogPosting (blog post)', 'hack-the-seo' );
            case 'Restaurant':          return __( 'Restaurant', 'hack-the-seo' );
            case 'QAPage':              return __( 'QAPage (question/answer)', 'hack-the-seo' );
            case 'Dataset':             return __( 'Dataset', 'hack-the-seo' );
            case 'Movie':               return __( 'Movie', 'hack-the-seo' );
            case 'MusicRecording':      return __( 'Music', 'hack-the-seo' );
            case 'PodcastEpisode':      return __( 'PodcastEpisode (podcast)', 'hack-the-seo' );
            case 'ClaimReview':         return __( 'ClaimReview (fact-check)', 'hack-the-seo' );
        }
        return isset( self::PRO_TYPES[ $key ]['label'] ) ? self::PRO_TYPES[ $key ]['label'] : $key;
    }

    /**
     * Feuille de l'interface Schema.
     *
     * Même portée qu'avant. Cette interface sort à deux endroits : la boîte
     * « HTS Schema » de la colonne latérale, et l'onglet Avancé du panneau SEO,
     * qui appelle render_schema_pro_metabox() (class-hts-seo-panel.php:1422).
     * Le CSS ne doit donc sortir que là où l'une des deux est présente — on
     * interroge le registre des boîtes plutôt que de deviner.
     *
     * Le registre est déjà rempli ici : le coeur déclenche add_meta_boxes dans
     * edit-form-advanced.php AVANT d'inclure admin-header.php, donc avant
     * admin_enqueue_scripts.
     *
     * @param string $hook_suffix Écran courant.
     * @return void
     */
    public function enqueue_schema_pro_metabox_css( $hook_suffix ) {
        if ( 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || ! $screen->post_type ) {
            return;
        }
        global $wp_meta_boxes;
        $presente = false;
        if ( ! empty( $wp_meta_boxes[ $screen->post_type ] ) ) {
            foreach ( (array) $wp_meta_boxes[ $screen->post_type ] as $contextes ) {
                foreach ( (array) $contextes as $boites ) {
                    if ( ! empty( $boites['hts-schema-pro'] ) || ! empty( $boites['hts-seo-panel'] ) ) {
                        $presente = true;
                        break 2;
                    }
                }
            }
        }
        if ( ! $presente ) {
            return;
        }
        $hts_sp_css = <<<'HTSCSS'
            .hts-sp-row { margin: 6px 0; }
            .hts-sp-row label { display: block; font-weight: 600; font-size: 11px; margin-bottom: 2px; color: #1e293b; }
            .hts-sp-row input, .hts-sp-row select, .hts-sp-row textarea { width: 100%; font-size: 12px; }
            .hts-sp-row textarea { min-height: 50px; }
            .hts-sp-fields { display: none; margin-top: 8px; padding: 8px; background: #f8fafc; border-radius: 6px; border: 1px solid #e2e8f0; }
            .hts-sp-fields.active { display: block; }
            .hts-sp-hint { font-size: 10px; color: #64748b; margin-top: 2px; }
HTSCSS;
        htsfree_inline_css( $hts_sp_css );
    }

    /**
     * 1.1.22 (TA-3) : une note saisie n'est balisee qu'avec son vrai nombre
     * d'avis (au moins 1). Jamais de « 1 avis » par defaut.
     *
     * @param array  $data   Champs Schema de la page.
     * @param string $prefix Prefixe du type (product, course, recipe, ...).
     * @return bool
     */
    private static function has_real_reviews( $data, $prefix ) {
        return ! empty( $data[ $prefix . '_rating' ] ) && (int) ( $data[ $prefix . '_review_count' ] ?? 0 ) >= 1;
    }

    /**
     * 1.1.22 : la phrase qui dit au client pourquoi sa note n'est pas balisee,
     * avec le seul geste qui la fait revenir : saisir le vrai nombre d'avis.
     *
     * @param array  $data   Champs Schema de la page.
     * @param string $prefix Prefixe du type.
     */
    /**
     * 1.1.22 : code-barres sans espaces ni tirets (les seuls separateurs acceptes).
     *
     * @param mixed $code Valeur saisie.
     * @return string
     */
    private static function gtin_digits( $code ) {
        return preg_replace( '/[\s-]/', '', trim( (string) $code ) );
    }

    /**
     * 1.1.22 : propriete schema.org du code-barres (gtin8, gtin12, gtin13, gtin14),
     * ou null s'il n'est pas valide : que des chiffres, 8, 12, 13 ou 14 chiffres,
     * pas que des zeros, cle de controle GS1 juste. Meme regle que PrestaShop et
     * Shopify (Values::validGtin). Methode pure.
     *
     * @param string $code Code sans separateurs.
     * @return string|null
     */
    public static function gtin_key( $code ) {
        $keys = array( 8 => 'gtin8', 12 => 'gtin12', 13 => 'gtin13', 14 => 'gtin14' );
        $code = (string) $code;
        if ( ! preg_match( '/^\d+$/', $code ) || ! isset( $keys[ strlen( $code ) ] ) || '' === trim( $code, '0' ) ) {
            return null;
        }
        $sum = 0;
        // Poids 3 pour le chiffre juste avant la cle, puis 1, 3, 1... vers la gauche.
        foreach ( array_reverse( str_split( substr( $code, 0, -1 ) ) ) as $i => $c ) {
            $sum += (int) $c * ( 0 === $i % 2 ? 3 : 1 );
        }
        return ( 10 - $sum % 10 ) % 10 === (int) substr( $code, -1 ) ? $keys[ strlen( $code ) ] : null;
    }

    /**
     * 1.1.22 : dit au client pourquoi un code-barres n'est pas publie, ou qu'une
     * reference ressemble a un code-barres. Ne copie jamais rien a sa place.
     *
     * @param WP_Post $post Contenu edite.
     * @param array   $data Champs Schema de la page.
     */
    private function render_gtin_hint( $post, $data ) {
        $data = is_array( $data ) ? $data : array();
        $from_wc = false;
        if ( empty( $data['product_gtin'] ) && $post instanceof WP_Post && 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
            $wc = $this->get_wc_product_data( $post->ID );
            if ( ! empty( $wc['product_gtin'] ) ) {
                $data['product_gtin'] = $wc['product_gtin'];
                $from_wc = true;
            }
            if ( empty( $data['product_sku'] ) && ! empty( $wc['product_sku'] ) ) {
                $data['product_sku'] = $wc['product_sku'];
            }
        }
        if ( ! empty( $data['product_gtin'] ) ) {
            if ( null === self::gtin_key( self::gtin_digits( $data['product_gtin'] ) ) ) {
                $msg = $from_wc
                    ? __( 'The barcode entered in WooCommerce is not sent to Google: its length or its check digit is wrong. Check the number printed under the barcode.', 'hack-the-seo' )
                    : __( 'This barcode is not sent to Google: its length or its check digit is wrong. Check the number printed under the barcode.', 'hack-the-seo' );
                echo '<div class="hts-sp-hint" style="color:#b45309">' . esc_html( $msg ) . '</div>';
            }
            return;
        }
        if ( ! empty( $data['product_sku'] ) && null !== self::gtin_key( self::gtin_digits( $data['product_sku'] ) ) ) {
            echo '<div class="hts-sp-hint" style="color:#b45309">' . esc_html__( 'Your reference looks like a barcode. If it is one, also enter it in the Barcode field: Google only reads a barcode from that field.', 'hack-the-seo' ) . '</div>';
        }
    }

    private static function render_rating_hint( $data, $prefix ) {
        if ( empty( $data[ $prefix . '_rating' ] ) || self::has_real_reviews( $data, $prefix ) ) {
            return;
        }
        echo '<div class="hts-sp-hint" style="color:#b45309">' . esc_html__( 'This rating is not sent to Google because the number of reviews is empty. Enter the real number of reviews to show it again.', 'hack-the-seo' ) . '</div>';
    }

    public function render_schema_pro_metabox( $post ) {
        wp_nonce_field( 'htsfree_schema_pro_save', 'htsfree_schema_pro_nonce' );
        $type = get_post_meta( $post->ID, self::META_TYPE, true ) ?: 'auto';
        $data = get_post_meta( $post->ID, self::META_DATA, true ) ?: array();
        ?>
        <div class="hts-sp-row">
            <label for="hts_sp_schema_type"><?php esc_html_e( 'Schema type', 'hack-the-seo' ); ?></label>
            <select name="hts_sp_schema_type" id="hts_sp_schema_type" onchange="htsSPToggle(this.value)">
                <?php foreach ( self::PRO_TYPES as $k => $v ) : ?>
                    <option value="<?php echo esc_attr( $k ); ?>" <?php selected( $type, $k ); ?>><?php echo esc_html( trim( $v['icon'] . ' ' . self::pro_type_label( $k ) ) ); ?></option>
                <?php endforeach; ?>
            </select>
            <div class="hts-sp-hint"><?php esc_html_e( 'Auto = Article + FAQ/HowTo/Video detected automatically', 'hack-the-seo' ); ?></div>
        </div>

        <!-- Product fields -->
        <div class="hts-sp-fields" id="hts-sp-Product">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Product name', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[product_name]" value="<?php echo esc_attr( $data['product_name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. iPhone 15 Pro', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Brand', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[product_brand]" value="<?php echo esc_attr( $data['product_brand'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Price (€)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[product_price]" value="<?php echo esc_attr( $data['product_price'] ?? '' ); ?>" placeholder="99.90"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Availability', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[product_availability]">
                    <?php foreach ( array( 'InStock' => __( 'In stock', 'hack-the-seo' ), 'OutOfStock' => __( 'Out of stock', 'hack-the-seo' ), 'PreOrder' => __( 'Pre-order', 'hack-the-seo' ), 'Discontinued' => __( 'Discontinued', 'hack-the-seo' ) ) as $av => $al ) : ?>
                        <option value="<?php echo esc_attr( $av ); ?>" <?php selected( $data['product_availability'] ?? 'InStock', $av ); ?>><?php echo esc_html( $al ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Reference (SKU, MPN)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[product_sku]" value="<?php echo esc_attr( $data['product_sku'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Optional', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Barcode (GTIN, EAN, UPC)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[product_gtin]" value="<?php echo esc_attr( $data['product_gtin'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Optional', 'hack-the-seo' ); ?>"></div>
            <?php $this->render_gtin_hint( $post, $data ); ?>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Rating (/5)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[product_rating]" value="<?php echo esc_attr( $data['product_rating'] ?? '' ); ?>" placeholder="4.5"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Review count', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[product_review_count]" value="<?php echo esc_attr( $data['product_review_count'] ?? '' ); ?>" placeholder="42"></div>
            <?php self::render_rating_hint( $data, 'product' ); ?>
        </div>

        <!-- LocalBusiness fields -->
        <div class="hts-sp-fields" id="hts-sp-LocalBusiness">
 <div class="hts-sp-hint"><?php esc_html_e( 'Global info (name, address, phone) is in HTS Settings → Local Schema.', 'hack-the-seo' ); ?><br><?php esc_html_e( 'Fields below = per-page override.', 'hack-the-seo' ); ?></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Subtype', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[local_subtype]">
                    <?php foreach ( array( 'LocalBusiness', 'Restaurant', 'Store', 'MedicalBusiness', 'LegalService', 'FinancialService', 'RealEstateAgent', 'AutoRepair', 'HealthAndBeautyBusiness', 'HomeAndConstructionBusiness' ) as $sub ) : ?>
                        <option value="<?php echo esc_attr( $sub ); ?>" <?php selected( $data['local_subtype'] ?? 'LocalBusiness', $sub ); ?>><?php echo esc_html( $sub ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Name (override)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[local_name]" value="<?php echo esc_attr( $data['local_name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty = global', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Address (override)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[local_address]" value="<?php echo esc_attr( $data['local_address'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Phone (override)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[local_phone]" value="<?php echo esc_attr( $data['local_phone'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label>Latitude</label><input type="text" name="hts_sp[local_lat]" value="<?php echo esc_attr( $data['local_lat'] ?? '' ); ?>" placeholder="48.8566"></div>
            <div class="hts-sp-row"><label>Longitude</label><input type="text" name="hts_sp[local_lng]" value="<?php echo esc_attr( $data['local_lng'] ?? '' ); ?>" placeholder="2.3522"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Price range', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[local_price_range]" value="<?php echo esc_attr( $data['local_price_range'] ?? '' ); ?>" placeholder="€€"></div>
        </div>

        <!-- Event fields -->
        <div class="hts-sp-fields" id="hts-sp-Event">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Event name', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[event_name]" value="<?php echo esc_attr( $data['event_name'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Start date', 'hack-the-seo' ); ?></label><input type="datetime-local" name="hts_sp[event_start]" value="<?php echo esc_attr( $data['event_start'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'End date', 'hack-the-seo' ); ?></label><input type="datetime-local" name="hts_sp[event_end]" value="<?php echo esc_attr( $data['event_end'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Venue', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[event_location]" value="<?php echo esc_attr( $data['event_location'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Venue name', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Venue address', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[event_address]" value="<?php echo esc_attr( $data['event_address'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Status', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[event_status]">
                    <?php foreach ( array( 'EventScheduled' => __( 'Scheduled', 'hack-the-seo' ), 'EventPostponed' => __( 'Postponed', 'hack-the-seo' ), 'EventCancelled' => __( 'Cancelled', 'hack-the-seo' ), 'EventMovedOnline' => __( 'Online', 'hack-the-seo' ) ) as $es => $el ) : ?>
                        <option value="<?php echo esc_attr( $es ); ?>" <?php selected( $data['event_status'] ?? 'EventScheduled', $es ); ?>><?php echo esc_html( $el ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Price (€)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[event_price]" value="<?php echo esc_attr( $data['event_price'] ?? '' ); ?>" placeholder="<?php esc_attr_e( '0 = free', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Ticketing URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[event_url]" value="<?php echo esc_attr( $data['event_url'] ?? '' ); ?>"></div>
        </div>

        <!-- Course fields -->
        <div class="hts-sp-fields" id="hts-sp-Course">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Course name', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[course_name]" value="<?php echo esc_attr( $data['course_name'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Provider', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[course_provider]" value="<?php echo esc_attr( $data['course_provider'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. HackTheSEO Academy', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Mode', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[course_mode]">
                    <?php foreach ( array( 'Online' => __( 'Online', 'hack-the-seo' ), 'Onsite' => __( 'In person', 'hack-the-seo' ), 'Blended' => __( 'Blended', 'hack-the-seo' ) ) as $cm => $cl ) : ?>
                        <option value="<?php echo esc_attr( $cm ); ?>" <?php selected( $data['course_mode'] ?? 'Online', $cm ); ?>><?php echo esc_html( $cl ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Language', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[course_language]" value="<?php echo esc_attr( $data['course_language'] ?? 'fr' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Price (€)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[course_price]" value="<?php echo esc_attr( $data['course_price'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Rating (/5)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[course_rating]" value="<?php echo esc_attr( $data['course_rating'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Review count', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[course_review_count]" value="<?php echo esc_attr( $data['course_review_count'] ?? '' ); ?>"></div>
            <?php self::render_rating_hint( $data, 'course' ); ?>
        </div>

        <!-- Recipe fields -->
        <div class="hts-sp-fields" id="hts-sp-Recipe">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Recipe name', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[recipe_name]" value="<?php echo esc_attr( $data['recipe_name'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Prep time (min)', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[recipe_prep_time]" value="<?php echo esc_attr( $data['recipe_prep_time'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Cook time (min)', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[recipe_cook_time]" value="<?php echo esc_attr( $data['recipe_cook_time'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Servings', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[recipe_yield]" value="<?php echo esc_attr( $data['recipe_yield'] ?? '' ); ?>" placeholder="<?php esc_attr_e( '4 servings', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Category', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[recipe_category]" value="<?php echo esc_attr( $data['recipe_category'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Main course', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Cuisine', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[recipe_cuisine]" value="<?php echo esc_attr( $data['recipe_cuisine'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'French', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Calories (kcal)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[recipe_calories]" value="<?php echo esc_attr( $data['recipe_calories'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Ingredients (1 per line)', 'hack-the-seo' ); ?></label><textarea name="hts_sp[recipe_ingredients]" rows="4" placeholder="<?php echo esc_attr( __( "200g flour\n3 eggs\n100ml milk", 'hack-the-seo' ) ); ?>"><?php echo esc_textarea( $data['recipe_ingredients'] ?? '' ); ?></textarea></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Rating (/5)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[recipe_rating]" value="<?php echo esc_attr( $data['recipe_rating'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Review count', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[recipe_review_count]" value="<?php echo esc_attr( $data['recipe_review_count'] ?? '' ); ?>"></div>
            <?php self::render_rating_hint( $data, 'recipe' ); ?>
        </div>

        <!-- JobPosting fields -->
        <div class="hts-sp-fields" id="hts-sp-JobPosting">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Job title', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[job_title]" value="<?php echo esc_attr( $data['job_title'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Company', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[job_company]" value="<?php echo esc_attr( $data['job_company'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Location', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[job_location]" value="<?php echo esc_attr( $data['job_location'] ?? '' ); ?>" placeholder="Paris, France"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Employment type', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[job_type]">
                    <?php foreach ( array( 'FULL_TIME' => __( 'Full-time', 'hack-the-seo' ), 'PART_TIME' => __( 'Part-time', 'hack-the-seo' ), 'CONTRACTOR' => __( 'Freelance', 'hack-the-seo' ), 'TEMPORARY' => __( 'Fixed-term', 'hack-the-seo' ), 'INTERN' => __( 'Internship', 'hack-the-seo' ) ) as $jt => $jl ) : ?>
                        <option value="<?php echo esc_attr( $jt ); ?>" <?php selected( $data['job_type'] ?? 'FULL_TIME', $jt ); ?>><?php echo esc_html( $jl ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Salary (€/year)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[job_salary]" value="<?php echo esc_attr( $data['job_salary'] ?? '' ); ?>" placeholder="45000"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Max salary (€/year)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[job_salary_max]" value="<?php echo esc_attr( $data['job_salary_max'] ?? '' ); ?>" placeholder="60000"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Remote work', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[job_remote]">
                    <option value="" <?php selected( $data['job_remote'] ?? '', '' ); ?>><?php esc_html_e( 'Not specified', 'hack-the-seo' ); ?></option>
                    <option value="TELECOMMUTE" <?php selected( $data['job_remote'] ?? '', 'TELECOMMUTE' ); ?>><?php esc_html_e( 'Remote possible', 'hack-the-seo' ); ?></option>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Application deadline', 'hack-the-seo' ); ?></label><input type="date" name="hts_sp[job_valid_through]" value="<?php echo esc_attr( $data['job_valid_through'] ?? '' ); ?>"></div>
        </div>

        <!-- Book fields -->
        <div class="hts-sp-fields" id="hts-sp-Book">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Book title', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[book_title]" value="<?php echo esc_attr( $data['book_title'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Author', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[book_author]" value="<?php echo esc_attr( $data['book_author'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label>ISBN</label><input type="text" name="hts_sp[book_isbn]" value="<?php echo esc_attr( $data['book_isbn'] ?? '' ); ?>" placeholder="978-2-10-XXXXX-X"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Publisher', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[book_publisher]" value="<?php echo esc_attr( $data['book_publisher'] ?? '' ); ?>" placeholder="Dunod"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Publication date', 'hack-the-seo' ); ?></label><input type="date" name="hts_sp[book_date]" value="<?php echo esc_attr( $data['book_date'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Language', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[book_language]" value="<?php echo esc_attr( $data['book_language'] ?? 'fr' ); ?>" placeholder="fr"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Number of pages', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[book_pages]" value="<?php echo esc_attr( $data['book_pages'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Genre', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[book_genre]" value="<?php echo esc_attr( $data['book_genre'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Digital marketing', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Cover URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[book_image]" value="<?php echo esc_attr( $data['book_image'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Average rating (1-5)', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[book_rating]" value="<?php echo esc_attr( $data['book_rating'] ?? '' ); ?>" min="1" max="5" step="0.1"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Number of reviews', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[book_review_count]" value="<?php echo esc_attr( $data['book_review_count'] ?? '' ); ?>"></div>
            <?php self::render_rating_hint( $data, 'book' ); ?>
        </div>

        <!-- Review fields -->
        <div class="hts-sp-fields" id="hts-sp-Review">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Review subject', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[review_item_name]" value="<?php echo esc_attr( $data['review_item_name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Product/service name', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Subject type', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[review_item_type]">
                    <?php foreach ( array( 'Product' => __( 'Product', 'hack-the-seo' ), 'Book' => __( 'Book', 'hack-the-seo' ), 'Movie' => __( 'Movie', 'hack-the-seo' ), 'Restaurant' => __( 'Restaurant', 'hack-the-seo' ), 'SoftwareApplication' => __( 'Software', 'hack-the-seo' ), 'LocalBusiness' => __( 'Business', 'hack-the-seo' ), 'Course' => __( 'Course', 'hack-the-seo' ), 'Thing' => __( 'Other', 'hack-the-seo' ) ) as $rt => $rl ) : ?>
                        <option value="<?php echo esc_attr( $rt ); ?>" <?php selected( $data['review_item_type'] ?? 'Thing', $rt ); ?>><?php echo esc_html( $rl ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Rating (1-5)', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[review_rating]" value="<?php echo esc_attr( $data['review_rating'] ?? '' ); ?>" min="1" max="5" step="0.1"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Max rating', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[review_best_rating]" value="<?php echo esc_attr( $data['review_best_rating'] ?? '5' ); ?>" min="1" max="10"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Review author', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[review_author]" value="<?php echo esc_attr( $data['review_author'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty = article author', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Review body', 'hack-the-seo' ); ?></label><textarea name="hts_sp[review_body]" rows="3" class="hts-w-full"><?php echo esc_textarea( $data['review_body'] ?? '' ); ?></textarea></div>
        </div>

        <!-- SoftwareApplication fields -->
        <div class="hts-sp-fields" id="hts-sp-SoftwareApplication">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Software name', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[soft_name]" value="<?php echo esc_attr( $data['soft_name'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Description', 'hack-the-seo' ); ?></label><textarea name="hts_sp[soft_description]" rows="2" class="hts-w-full"><?php echo esc_textarea( $data['soft_description'] ?? '' ); ?></textarea></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Category', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[soft_category]">
                    <?php foreach ( array( 'BusinessApplication' => __( 'Business', 'hack-the-seo' ), 'DeveloperApplication' => __( 'Development', 'hack-the-seo' ), 'DesignApplication' => __( 'Design', 'hack-the-seo' ), 'EducationApplication' => __( 'Education', 'hack-the-seo' ), 'GameApplication' => __( 'Game', 'hack-the-seo' ), 'HealthApplication' => __( 'Health', 'hack-the-seo' ), 'WebApplication' => __( 'Web App', 'hack-the-seo' ), 'BrowserApplication' => __( 'Browser', 'hack-the-seo' ), 'SecurityApplication' => __( 'Security', 'hack-the-seo' ), '' => __( 'Other', 'hack-the-seo' ) ) as $sc => $sl ) : ?>
                        <option value="<?php echo esc_attr( $sc ); ?>" <?php selected( $data['soft_category'] ?? '', $sc ); ?>><?php echo esc_html( $sl ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Operating system', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[soft_os]" value="<?php echo esc_attr( $data['soft_os'] ?? '' ); ?>" placeholder="Windows, macOS, Linux, Android, iOS"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Screenshot URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[soft_screenshot]" value="<?php echo esc_attr( $data['soft_screenshot'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Download URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[soft_download_url]" value="<?php echo esc_attr( $data['soft_download_url'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Price (€)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[soft_price]" value="<?php echo esc_attr( $data['soft_price'] ?? '' ); ?>" placeholder="<?php esc_attr_e( '0 = free', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Currency', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[soft_currency]" value="<?php echo esc_attr( $data['soft_currency'] ?? 'EUR' ); ?>" placeholder="EUR"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Rating (1-5)', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[soft_rating]" value="<?php echo esc_attr( $data['soft_rating'] ?? '' ); ?>" min="1" max="5" step="0.1"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Number of reviews', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[soft_review_count]" value="<?php echo esc_attr( $data['soft_review_count'] ?? '' ); ?>"></div>
            <?php self::render_rating_hint( $data, 'soft' ); ?>
        </div>

        <!-- v4.1.30 — Types RankMath opt-in manuels -->

        <!-- NewsArticle / BlogPosting : réutilisent l'Article (auteur, dates, image). Aucun champ requis. -->
        <div class="hts-sp-fields" id="hts-sp-NewsArticle">
            <div class="hts-sp-hint"><?php
            /* translators: %s: schema @type token (bold), e.g. NewsArticle. */
            printf( esc_html__( 'Emits an Article of type %s (author, dates and article image reused automatically).', 'hack-the-seo' ), '<b>NewsArticle</b>' ); ?></div>
        </div>
        <div class="hts-sp-fields" id="hts-sp-BlogPosting">
            <div class="hts-sp-hint"><?php
            /* translators: %s: schema @type token (bold), e.g. BlogPosting. */
            printf( esc_html__( 'Emits an Article of type %s (author, dates and article image reused automatically).', 'hack-the-seo' ), '<b>BlogPosting</b>' ); ?></div>
        </div>

        <!-- Restaurant fields -->
        <div class="hts-sp-fields" id="hts-sp-Restaurant">
            <div class="hts-sp-hint"><?php esc_html_e( 'Global address/phone/hours = HTS Settings → Local Schema. Fields below = restaurant-specific.', 'hack-the-seo' ); ?></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Cuisines (comma-separated)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[resto_cuisine]" value="<?php echo esc_attr( $data['resto_cuisine'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'French, Italian', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Menu URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[resto_menu]" value="<?php echo esc_attr( $data['resto_menu'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Online reservations', 'hack-the-seo' ); ?></label>
                <select name="hts_sp[resto_accepts]">
                    <option value="" <?php selected( $data['resto_accepts'] ?? '', '' ); ?>><?php esc_html_e( 'Not specified', 'hack-the-seo' ); ?></option>
                    <option value="1" <?php selected( $data['resto_accepts'] ?? '', '1' ); ?>><?php esc_html_e( 'Yes', 'hack-the-seo' ); ?></option>
                </select>
            </div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Rating (/5)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[resto_rating]" value="<?php echo esc_attr( $data['resto_rating'] ?? '' ); ?>" placeholder="4.6"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Review count', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[resto_review_count]" value="<?php echo esc_attr( $data['resto_review_count'] ?? '' ); ?>"></div>
            <?php if ( ! empty( $data['resto_rating'] ) ) : ?>
            <div class="hts-sp-hint" style="color:#b45309"><?php esc_html_e( 'This rating is not sent to Google: it is about your own business, and Google does not accept ratings that a business publishes about itself.', 'hack-the-seo' ); ?></div>
            <?php endif; ?>
        </div>

        <!-- QAPage fields -->
        <div class="hts-sp-fields" id="hts-sp-QAPage">
            <div class="hts-sp-hint"><?php esc_html_e( 'For a page focused on ONE question (forum, support). Different from FAQ (several auto-detected Q&As).', 'hack-the-seo' ); ?></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Question', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[qa_question]" value="<?php echo esc_attr( $data['qa_question'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty = page title', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Accepted answer', 'hack-the-seo' ); ?></label><textarea name="hts_sp[qa_answer]" rows="3"><?php echo esc_textarea( $data['qa_answer'] ?? '' ); ?></textarea></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Number of answers', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[qa_answer_count]" value="<?php echo esc_attr( $data['qa_answer_count'] ?? '' ); ?>" placeholder="1"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Upvotes (accepted answer)', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[qa_upvotes]" value="<?php echo esc_attr( $data['qa_upvotes'] ?? '' ); ?>"></div>
        </div>

        <!-- Dataset fields -->
        <div class="hts-sp-fields" id="hts-sp-Dataset">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Dataset name', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[dataset_name]" value="<?php echo esc_attr( $data['dataset_name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty = title', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Description', 'hack-the-seo' ); ?></label><textarea name="hts_sp[dataset_description]" rows="2"><?php echo esc_textarea( $data['dataset_description'] ?? '' ); ?></textarea></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Keywords (comma-separated)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[dataset_keywords]" value="<?php echo esc_attr( $data['dataset_keywords'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'License (URL)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[dataset_license]" value="<?php echo esc_attr( $data['dataset_license'] ?? '' ); ?>" placeholder="https://creativecommons.org/licenses/by/4.0/"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Creator', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[dataset_creator]" value="<?php echo esc_attr( $data['dataset_creator'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Temporal coverage', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[dataset_temporal]" value="<?php echo esc_attr( $data['dataset_temporal'] ?? '' ); ?>" placeholder="2020-01-01/2024-12-31"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Spatial coverage', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[dataset_spatial]" value="<?php echo esc_attr( $data['dataset_spatial'] ?? '' ); ?>" placeholder="France"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Download URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[dataset_download]" value="<?php echo esc_attr( $data['dataset_download'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Format', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[dataset_format]" value="<?php echo esc_attr( $data['dataset_format'] ?? '' ); ?>" placeholder="text/csv"></div>
        </div>

        <!-- Movie fields -->
        <div class="hts-sp-fields" id="hts-sp-Movie">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Movie title', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[movie_name]" value="<?php echo esc_attr( $data['movie_name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty = title', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Director', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[movie_director]" value="<?php echo esc_attr( $data['movie_director'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Actors (comma-separated)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[movie_actors]" value="<?php echo esc_attr( $data['movie_actors'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Release date', 'hack-the-seo' ); ?></label><input type="date" name="hts_sp[movie_date]" value="<?php echo esc_attr( $data['movie_date'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Duration', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[movie_duration]" value="<?php echo esc_attr( $data['movie_duration'] ?? '' ); ?>" placeholder="<?php esc_attr_e( '1h52 or 112 min', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Genres (comma-separated)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[movie_genre]" value="<?php echo esc_attr( $data['movie_genre'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Poster URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[movie_image]" value="<?php echo esc_attr( $data['movie_image'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty = featured image', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Trailer URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[movie_trailer]" value="<?php echo esc_attr( $data['movie_trailer'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Rating (/5)', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[movie_rating]" value="<?php echo esc_attr( $data['movie_rating'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Review count', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[movie_review_count]" value="<?php echo esc_attr( $data['movie_review_count'] ?? '' ); ?>"></div>
            <?php self::render_rating_hint( $data, 'movie' ); ?>
        </div>

        <!-- Music fields -->
        <div class="hts-sp-fields" id="hts-sp-MusicRecording">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Track title', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[music_name]" value="<?php echo esc_attr( $data['music_name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty = title', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Artist', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[music_artist]" value="<?php echo esc_attr( $data['music_artist'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Album', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[music_album]" value="<?php echo esc_attr( $data['music_album'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Duration', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[music_duration]" value="<?php echo esc_attr( $data['music_duration'] ?? '' ); ?>" placeholder="<?php esc_attr_e( '3 min 45 or 3m45', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Genre', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[music_genre]" value="<?php echo esc_attr( $data['music_genre'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Release date', 'hack-the-seo' ); ?></label><input type="date" name="hts_sp[music_date]" value="<?php echo esc_attr( $data['music_date'] ?? '' ); ?>"></div>
        </div>

        <!-- PodcastEpisode fields -->
        <div class="hts-sp-fields" id="hts-sp-PodcastEpisode">
            <div class="hts-sp-row"><label><?php esc_html_e( 'Episode title', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[podcast_name]" value="<?php echo esc_attr( $data['podcast_name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty = title', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Series / show', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[podcast_series]" value="<?php echo esc_attr( $data['podcast_series'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Episode number', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[podcast_number]" value="<?php echo esc_attr( $data['podcast_number'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Description', 'hack-the-seo' ); ?></label><textarea name="hts_sp[podcast_description]" rows="2"><?php echo esc_textarea( $data['podcast_description'] ?? '' ); ?></textarea></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Publication date', 'hack-the-seo' ); ?></label><input type="date" name="hts_sp[podcast_date]" value="<?php echo esc_attr( $data['podcast_date'] ?? '' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Duration', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[podcast_duration]" value="<?php echo esc_attr( $data['podcast_duration'] ?? '' ); ?>" placeholder="42 min"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Audio file URL', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[podcast_audio]" value="<?php echo esc_attr( $data['podcast_audio'] ?? '' ); ?>"></div>
        </div>

        <!-- ClaimReview (FactCheck) fields -->
        <div class="hts-sp-fields" id="hts-sp-ClaimReview">
            <div class="hts-sp-hint"><?php esc_html_e( 'Fact check. The reviewer = your site. For genuine fact-checking pages only.', 'hack-the-seo' ); ?></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Reviewed claim', 'hack-the-seo' ); ?></label><textarea name="hts_sp[claim_reviewed]" rows="2" placeholder="<?php esc_attr_e( 'Leave empty = title', 'hack-the-seo' ); ?>"><?php echo esc_textarea( $data['claim_reviewed'] ?? '' ); ?></textarea></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Verdict (/5: 1=false, 5=true)', 'hack-the-seo' ); ?></label><input type="number" name="hts_sp[claim_rating]" value="<?php echo esc_attr( $data['claim_rating'] ?? '' ); ?>" min="1" max="5" step="1"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Verdict label', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[claim_rating_name]" value="<?php echo esc_attr( $data['claim_rating_name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'False, Misleading, True…', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Claim author', 'hack-the-seo' ); ?></label><input type="text" name="hts_sp[claim_author]" value="<?php echo esc_attr( $data['claim_author'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Who made the claim', 'hack-the-seo' ); ?>"></div>
            <div class="hts-sp-row"><label><?php esc_html_e( 'Claim source (URL)', 'hack-the-seo' ); ?></label><input type="url" name="hts_sp[claim_source]" value="<?php echo esc_attr( $data['claim_source'] ?? '' ); ?>"></div>
        </div>

        <?php
        $hts_sp_js = <<<'HTSJS'
        function htsSPToggle(val) {
            document.querySelectorAll('.hts-sp-fields').forEach(function(el) { el.classList.remove('active'); });
            var target = document.getElementById('hts-sp-' + val);
            if (target) target.classList.add('active');
        }
        htsSPToggle('__HTS_SP_TYPE__');

        /* ── AJAX auto-save Schema (works in Classic + Gutenberg) ── */
        (function(){
            var postId = __HTS_SP_POST_ID__;
            var saving = false;
            var statusEl = null;

            function htsSPSave() {
                if (saving) return;
                saving = true;

                // Collect all hts_sp fields
                var spData = {};
                document.querySelectorAll('[name^="hts_sp["]').forEach(function(el) {
                    var match = el.name.match(/hts_sp\[(\w+)\]/);
                    if (match) spData[match[1]] = el.value;
                });

                var type = document.getElementById('hts_sp_schema_type').value;

                // Show saving indicator
                if (!statusEl) {
                    statusEl = document.createElement('span');
                    statusEl.style.cssText = 'font-size:11px;margin-left:8px;';
                    var sel = document.getElementById('hts_sp_schema_type');
                    sel.parentNode.appendChild(statusEl);
                }
 statusEl.textContent = ' …';
                statusEl.style.color = '#6b7280';

                var fd = new FormData();
                fd.append('action', 'htsfree_schema_pro_save');
                fd.append('nonce', '__HTS_SP_NONCE__');
                fd.append('post_id', postId);
                fd.append('schema_type', type);
                fd.append('schema_data', JSON.stringify(spData));

                fetch(ajaxurl, { method: 'POST', body: fd })
                    .then(function(r) { return r.json(); })
                    .then(function(data) {
                        saving = false;
                        if (data.success) {
 statusEl.textContent = '';
                            statusEl.style.color = '#10b981';
                        } else {
 statusEl.textContent = ' ' + (data.data && data.data.message || '');
                            statusEl.style.color = '#ef4444';
                        }
                        setTimeout(function() { statusEl.textContent = ''; }, 2000);
                    })
                    .catch(function() {
                        saving = false;
 statusEl.textContent = ' __HTS_SP_ERROR__';
                        statusEl.style.color = '#ef4444';
                    });
            }

            // Save on type change (v4.0.148 : plus de sync — le select dupliqué de
            // l'onglet Avancé a été supprimé, cette UI est le seul écrivain du type)
            document.getElementById('hts_sp_schema_type').addEventListener('change', function() {
                htsSPToggle(this.value);
                htsSPSave();
            });

            // Save on any field blur within Schema
            document.querySelectorAll('.hts-sp-fields input, .hts-sp-fields select, .hts-sp-fields textarea').forEach(function(el) {
                el.addEventListener('change', htsSPSave);
            });

            // Gutenberg: also save when post is saved (deferred to let store init)
            if (typeof wp !== 'undefined' && wp.data && wp.data.subscribe) {
                var wasSaving = false;
                setTimeout(function() {
                    try {
                        wp.data.subscribe(function() {
                            try {
                                var s = wp.data.select('core/editor');
                                if (!s || !s.isSavingPost) return;
                                var isSaving = s.isSavingPost();
                                if (wasSaving && !isSaving) {
                                    setTimeout(htsSPSave, 200);
                                }
                                wasSaving = isSaving;
                            } catch(e) {}
                        });
                    } catch(e) {}
                }, 3000);
            }
        })();
HTSJS;
        $hts_sp_js = strtr(
            $hts_sp_js,
            array(
                '__HTS_SP_TYPE__'    => esc_js( $type ),
                '__HTS_SP_POST_ID__' => (string) (int) $post->ID,
                '__HTS_SP_NONCE__'   => esc_js( wp_create_nonce( 'htsfree_schema_pro_ajax' ) ),
                '__HTS_SP_ERROR__'   => esc_js( __( 'error', 'hack-the-seo' ) ),
            )
        );
        // Ce code lit et écoute le DOM de la boîte : il doit tourner APRÈS elle.
        // Le coeur l'imprime dans le pied de page, ce qui est toujours le cas.
        // htsSPToggle est aussi appelée par un attribut onchange, qui ne se
        // déclenche qu'à l'interaction, donc bien après.
        htsfree_inline_js( $hts_sp_js );
    }

    /**
     * AJAX save Schema meta (primary save method — works in all editors).
     */
    public function ajax_save_schema_pro() {
        check_ajax_referer( 'htsfree_schema_pro_ajax', 'nonce' );

        $post_id = absint( $_POST['post_id'] ?? 0 );
        if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'hack-the-seo' ) ) );
        }

        $type = sanitize_text_field( wp_unslash( $_POST['schema_type'] ?? 'auto' ) );
        if ( ! array_key_exists( $type, self::PRO_TYPES ) ) $type = 'auto';
        update_post_meta( $post_id, self::META_TYPE, $type );

        $raw = json_decode( wp_unslash( $_POST['schema_data'] ?? '{}' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitizing the raw JSON string would corrupt it. The decoded array is sanitized immediately below: map_deep() applies sanitize_text_field() to every LEAF at any depth, sanitize_key() normalises the keys, and non-scalar values are dropped.
        $data = array();
        if ( is_array( $raw ) ) {
            // map_deep() assainit chaque FEUILLE a n'importe quelle profondeur :
            // sanitize_text_field() recevant un tableau leve une TypeError fatale
            // sous PHP 8 (500 a l'enregistrement). Les cles du premier niveau
            // passent par sanitize_key(), celles des sous-tableaux ne sont jamais
            // reemises.
            foreach ( map_deep( $raw, 'sanitize_text_field' ) as $k => $v ) {
                // register_post_meta() declare ce champ en objet de CHAINES
                // (show_in_rest, additionalProperties => string). map_deep()
                // conserve la structure : un sous-tableau serait donc persiste
                // en contradiction avec le contrat REST annonce, et l'API
                // refuserait ensuite de lire le post. Aucun generateur de schema
                // n'itere ce tableau — tous lisent des cles ecrites en dur — donc
                // rien d'utile n'est jete ici.
                if ( is_array( $v ) ) {
                    continue;
                }
                $data[ sanitize_key( $k ) ] = $v;
            }
        }
        update_post_meta( $post_id, self::META_DATA, $data );

        wp_send_json_success( array( 'type' => $type, 'fields' => count( $data ) ) );
    }

    /**
     * Fallback save via save_post (Classic Editor).
     */
    public function save_schema_pro_metabox( $post_id, $post ) {
        // Skip revisions and autosaves
        if ( wp_is_post_revision( $post_id ) ) return;
        if ( wp_is_post_autosave( $post_id ) ) return;
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( ! isset( $_POST['htsfree_schema_pro_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['htsfree_schema_pro_nonce'] ) ), 'htsfree_schema_pro_save' ) ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        // v4.1.21 — Garde anti-fuite $_POST : n'appliquer le formulaire que si save_post concerne le post
        // soumis (un wp_update_post programmatique sur une autre page redéclenche ce handler — cf. incident 08/07).
        if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id ) return;

        $type = sanitize_text_field( wp_unslash( $_POST['hts_sp_schema_type'] ?? 'auto' ) );
        if ( ! array_key_exists( $type, self::PRO_TYPES ) ) $type = 'auto';
        update_post_meta( $post_id, self::META_TYPE, $type );

        // Jumeau du chemin AJAX (ajax_save_schema_pro) : il doit assainir de la
        // meme facon. map_deep() descend dans les sous-tableaux — array_map ne
        // traite qu'un niveau et laisse passer un tableau imbrique, ce qui leve
        // une TypeError fatale sous PHP 8 dans sanitize_text_field().
        $raw  = map_deep( wp_unslash( $_POST['hts_sp'] ?? array() ), 'sanitize_text_field' );
        $data = array();
        foreach ( (array) $raw as $k => $v ) {
            // Meme filtre que le chemin AJAX : le contrat REST du champ annonce
            // des chaines, on ne persiste que des feuilles scalaires.
            if ( is_array( $v ) ) {
                continue;
            }
            $data[ sanitize_key( $k ) ] = $v;
        }
        update_post_meta( $post_id, self::META_DATA, $data );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  SCHEMA PRO — Global LocalBusiness settings
     * ═══════════════════════════════════════════════════════════════ */

    public static function get_local_settings() {
        return wp_parse_args( get_option( self::OPT_LOCAL, array() ), array(
            'name'         => '',
            'address'      => '',
            'city'         => '',
            'postal_code'  => '',
            'country'      => 'FR',
            'phone'        => '',
            'email'        => '',
            'url'          => '',
            'lat'          => '',
            'lng'          => '',
            'price_range'  => '',
            'opening_hours'=> '', // "Mo-Fr 09:00-18:00, Sa 09:00-12:00"
            'area_served'  => '', // v4.0.25 (LOT 1) — zone(s) desservie(s), separees par des virgules
        ) );
    }

    public function ajax_save_local_settings() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();
        $data = array();
        foreach ( array( 'name', 'address', 'city', 'postal_code', 'country', 'phone', 'email', 'url', 'lat', 'lng', 'price_range', 'opening_hours', 'area_served' ) as $k ) {
            $data[ $k ] = sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) );
        }
        update_option( self::OPT_LOCAL, $data, false );
        wp_send_json_success( array( 'message' => __( 'Local Business settings saved.', 'hack-the-seo' ) ) );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  SCHEMA PRO — Build methods (6 new types)
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * Extract product data from WooCommerce for auto-schema.
     * Returns an array matching the Schema fields format.
     *
     * @param int $post_id
     * @return array
     */
    private function get_wc_product_data( $post_id ) {
        $data = array();

        if ( ! function_exists( 'wc_get_product' ) ) return $data;

        $product = wc_get_product( $post_id );
        if ( ! $product ) return $data;

        $data['product_name'] = $product->get_name();

        // Brand: try WooCommerce Brands plugin taxonomy, then pa_marque, then fallback
        // v1.1.24 : marque lue aussi dans Perfect Brands (pwb-brand), YITH Brands et l'attribut
        // pa_brand, puis dans un attribut produit simple « Marque » / « Brand » a une seule valeur.
        foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'pa_marque', 'pa_brand' ) as $tax_marque ) {
            if ( ! taxonomy_exists( $tax_marque ) ) {
                continue;
            }
            $brands = wp_get_post_terms( $post_id, $tax_marque, array( 'fields' => 'names' ) );
            if ( ! is_wp_error( $brands ) && ! empty( $brands ) && '' !== trim( (string) $brands[0] ) ) {
                $data['product_brand'] = $this->decode_schema_text( $brands[0] );
                break;
            }
        }
        if ( empty( $data['product_brand'] ) && method_exists( $product, 'get_attribute' ) ) {
            foreach ( array( 'marque', 'brand' ) as $attr_marque ) {
                $val = trim( (string) $product->get_attribute( $attr_marque ) );
                if ( '' !== $val && false === strpos( $val, ',' ) ) {
                    $data['product_brand'] = $this->decode_schema_text( $val );
                    break;
                }
            }
        }

        // Price
        // v1.1.18 : le prix balise est celui que le client VOIT (report du payant 4.1.263 /
        // ECOM-03). get_price() rend le prix saisi : hors taxe sur une boutique qui saisit HT et
        // affiche TTC (100 balise, 120 affiche). wc_get_price_to_display() applique la regle
        // d'affichage de la boutique, comme get_variation_prices( true ) plus bas.
        $price = function_exists( 'wc_get_price_to_display' )
            ? wc_get_price_to_display( $product )
            : $product->get_price();
        if ( $price !== '' && $price !== null ) {
            $data['product_price'] = $price;
        }
        // v1.1.18 : fiche epuisee sans prix courant -> prix REGULIER, celui que la boutique
        // affiche. Sans lui, pas d'offers, donc plus de Product
        // (SCH-13), alors que Google veut le Product avec availability = OutOfStock.
        if ( empty( $data['product_price'] ) && method_exists( $product, 'get_regular_price' ) ) {
            $prix_regulier = $product->get_regular_price();
            if ( $prix_regulier !== '' && $prix_regulier !== null && floatval( $prix_regulier ) > 0 ) {
                // Meme regle d'affichage (TTC/HT) que le prix courant ci-dessus.
                $data['product_price'] = function_exists( 'wc_get_price_to_display' )
                    ? wc_get_price_to_display( $product, array( 'price' => $prix_regulier ) )
                    : $prix_regulier;
            }
        }
        // v3.51.0 (GEO-01): devise WC native (sinon l'Offer reste hardcode EUR sur une
        // boutique USD/GBP/CHF — prix correct mais devise fausse pour Merchant listings).
        if ( function_exists( 'get_woocommerce_currency' ) ) {
            $data['product_currency'] = get_woocommerce_currency();
        }

        // v3.64.10 (BLOC-4): produit variable => fourchette de prix pour AggregateOffer.
        // $product->get_price() ne renvoie qu'un seul prix (le min) pour un variable : on
        // capture lowPrice/highPrice/offerCount depuis les prix de variations afin que
        // build_product_schema emette un AggregateOffer correct au lieu d'un Offer tronque.
        // Strictement additif : les produits simples ne passent jamais ici.
        if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_variation_prices' ) ) {
            $variation_prices = $product->get_variation_prices( true );
            if ( ! empty( $variation_prices['price'] ) && is_array( $variation_prices['price'] ) ) {
                $prices = array_map( 'floatval', $variation_prices['price'] );
                $prices = array_filter( $prices, function( $p ) { return $p > 0; } );
                if ( ! empty( $prices ) ) {
                    $data['product_price_low']    = min( $prices );
                    $data['product_price_high']   = max( $prices );
                    $data['product_offer_count']  = count( $prices );
                }
            }

            // v1.1.18 : meme repli pour un produit variable dont plus aucune variation n'est
            // achetable : les prix REGULIERS des variations restent connus (payant 4.1.219).
            if ( empty( $data['product_price_low'] ) && method_exists( $product, 'get_variation_regular_price' ) ) {
                $min_regulier = floatval( $product->get_variation_regular_price( 'min', true ) ); // true : prix affiches, comme get_variation_prices( true ).
                $max_regulier = floatval( $product->get_variation_regular_price( 'max', true ) );
                if ( $min_regulier > 0 && $max_regulier > 0 ) {
                    $data['product_price_low']  = $min_regulier;
                    $data['product_price_high'] = $max_regulier;
                    if ( empty( $data['product_offer_count'] ) ) {
                        $enfants = method_exists( $product, 'get_children' ) ? $product->get_children() : array();
                        $data['product_offer_count'] = max( 1, count( $enfants ) );
                    }
                }
            }
        }

        // Availability
        $stock = $product->get_stock_status();
        $avail_map = array(
            'instock'     => 'InStock',
            'outofstock'  => 'OutOfStock',
            // v1.1.18 : « BackOrder », pas « PreOrder » (report du payant 4.1.263 / SCH-09). Une
            // precommande designe un article pas encore sorti ; ici l'article existe et attend
            // son reapprovisionnement.
            'onbackorder' => 'BackOrder',
        );
        $data['product_availability'] = isset( $avail_map[ $stock ] ) ? $avail_map[ $stock ] : 'InStock';

        // v1.1.18 : produit VARIABLE dont toutes les variations sont epuisees (report du payant
        // 4.1.219). get_stock_status() et is_in_stock() lisent le PARENT, reste « instock » ;
        // seul child_is_in_stock() (WC_Product_Variable) regarde les enfants. On ne s'en sert
        // que pour RETIRER un InStock injustifie, jamais pour en ajouter un.
        if ( 'InStock' === $data['product_availability']
            && method_exists( $product, 'child_is_in_stock' ) && ! $product->child_is_in_stock() ) {
            $data['product_availability'] = 'OutOfStock';
        }

        // SKU / GTIN
        $sku = $product->get_sku();
        if ( $sku ) {
            $data['product_sku'] = $sku;
        }

        // v3.54.0 (GEO-07): GTIN fiable depuis WooCommerce 9.2+ (Global Unique ID natif),
        // plus sur que l'heuristique sur le SKU. Additif, lecture locale only.
        if ( method_exists( $product, 'get_global_unique_id' ) ) {
            $guid = $product->get_global_unique_id();
            if ( $guid !== '' && $guid !== null ) {
                $data['product_gtin'] = $guid;
            }
        }

        // v3.54.0 (GEO-07): MPN (Manufacturer Part Number). Jamais fabrique — lu depuis
        // les metas usuelles des plugins GTIN/Marque si presentes. brand + (gtin|mpn) =
        // identification produit complete pour Merchant listings / GEO 2026.
        foreach ( array( '_hts_product_mpn', '_mpn', '_wpm_mpn_code', '_global_unique_id_mpn' ) as $mpn_key ) {
            $mpn_val = get_post_meta( $post_id, $mpn_key, true );
            if ( $mpn_val !== '' && $mpn_val !== false && $mpn_val !== null ) {
                $data['product_mpn'] = (string) $mpn_val;
                break;
            }
        }

        // Rating — WooCommerce natif uniquement (avis WC réels, jamais fabriqués).
        $rating = (float) $product->get_average_rating();
        $count  = (int)   $product->get_review_count();

        if ( $rating > 0 && $count > 0 ) {
            $data['product_rating']       = $rating;
            $data['product_review_count'] = $count;
        }

        // Currency (WooCommerce store currency)
        // v1.1.18 : plus d'euro suppose sans WooCommerce (report du payant 4.1.263 / SCH-08).
        $data['product_currency'] = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : $this->get_default_currency();

        return $data;
    }

    /**
     * v1.1.18 : fusion des donnees WooCommerce et de la saisie du panneau Schema d'une fiche
     * produit (audit 2, P1).
     *
     * Le panneau enregistre TOUS ses champs, y compris ceux des types masques : la
     * disponibilite y vaut « InStock » par defaut. Fusionnee telle quelle par-dessus
     * WooCommerce, cette valeur declarait « en stock » un produit en rupture. Prix, devise
     * et disponibilite sont donc TOUJOURS ceux que WooCommerce affiche ; la saisie ne comble
     * que ce que WooCommerce ne renseigne pas. Les autres champs (marque, SKU, note...)
     * gardent la priorite de la saisie, comme avant.
     *
     * @param array $wc_data  Donnees vivantes (get_wc_product_data).
     * @param mixed $pro_data Meta du panneau Schema.
     * @return array
     */
    private static function merge_wc_product_data( $wc_data, $pro_data ) {
        $wc_data = is_array( $wc_data ) ? $wc_data : array();
        $saisie  = array_filter( is_array( $pro_data ) ? $pro_data : array() );
        foreach ( array( 'product_price', 'product_currency', 'product_availability' ) as $cle ) {
            if ( ! empty( $wc_data[ $cle ] ) ) {
                unset( $saisie[ $cle ] );
            }
        }
        return array_merge( $wc_data, $saisie );
    }

    /**
     * v1.1.18 : ce noeud est-il ACCEPTABLE pour Google ? (report du payant 4.1.173 / SCH-13)
     *
     * Sans offers, aggregateRating ni review, la Search Console signale « Il faut indiquer
     * offers, review ou aggregateRating » sur chaque fiche, qui n'obtient aucun resultat
     * enrichi. On ne fabrique pas de prix : on n'emet simplement pas un noeud qui sera
     * rejete. Sert aussi au SoftwareApplication auto, soumis a la meme exigence.
     * Methode pure.
     *
     * @param mixed $schema Le schema construit.
     * @return bool
     */
    public static function produit_publiable( $schema ) {
        if ( ! is_array( $schema ) ) {
            return false;
        }
        foreach ( array( 'offers', 'aggregateRating', 'review' ) as $cle ) {
            if ( ! isset( $schema[ $cle ] ) ) {
                continue;
            }
            $v = $schema[ $cle ];
            // Une cle presente mais VIDE ne vaut rien : Google la refuserait aussi.
            if ( is_array( $v ) && ! empty( $v ) ) {
                return true;
            }
            if ( ! is_array( $v ) && '' !== $v && null !== $v ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build Product schema.
     * @param WP_Post $post
     * @param array   $data  Schema fields from meta.
     * @return array|null  v1.1.18 : null quand le noeud serait rejete (SCH-13).
     */
    private function build_product_schema( $post, $data ) {
        $name = $this->decode_schema_text( ! empty( $data['product_name'] ) ? $data['product_name'] : get_the_title( $post ) );
        $schema = array(
            '@context'    => 'https://schema.org',
            '@type'       => 'Product',
            'name'        => $name,
            'url'         => get_permalink( $post ),
            'description' => $this->get_best_description( $post ),
        );

        if ( ! empty( $data['product_brand'] ) ) {
            $schema['brand'] = array( '@type' => 'Brand', 'name' => $data['product_brand'] );
        }

        // 1.1.22 : le SKU est toujours balise en sku. Un SKU de 8 a 14 chiffres
        // n'est pas forcement un code-barres : le deviner en gtin envoyait a
        // Google un faux code produit. Le gtin ne vient que du vrai champ
        // code-barres (product_gtin, WooCommerce 9.2+, ci-dessous).
        if ( ! empty( $data['product_sku'] ) ) {
            $schema['sku'] = $data['product_sku'];
        }

        // v3.54.0 (GEO-07): GTIN explicite (champ Code-barres, WC 9.2+), seule source du gtin.
        // 1.1.22 : publie seulement si la cle de controle GS1 est juste, quelle que soit
        // la source (saisie, WooCommerce). Sinon rien, et le panneau Schema dit pourquoi.
        if ( ! empty( $data['product_gtin'] ) ) {
            $g    = self::gtin_digits( $data['product_gtin'] );
            $gkey = self::gtin_key( $g );
            if ( null !== $gkey ) {
                $schema[ $gkey ] = $g;
            }
        }

        // v3.54.0 (GEO-07): MPN. Jamais fabrique — meta dediee ou filtre uniquement.
        $mpn = ! empty( $data['product_mpn'] ) ? (string) $data['product_mpn'] : '';
        $mpn = (string) apply_filters( 'htsfree_product_mpn', $mpn, $post, $data );
        if ( $mpn !== '' ) {
            $schema['mpn'] = $mpn;
        }

        // Offer
        // v3.64.10 (BLOC-4): produit variable => AggregateOffer (lowPrice/highPrice/offerCount),
        // produit simple => Offer (inchange, anti-regression). La devise, la dispo, l'enrichissement
        // GEO (priceValidUntil/itemCondition/seller) et les blocs livraison/retour sont communs.
        $is_aggregate = ( ! empty( $data['product_price_low'] ) && ! empty( $data['product_price_high'] ) );
        if ( $is_aggregate || ! empty( $data['product_price'] ) ) {
            $currency = ! empty( $data['product_currency'] ) ? $data['product_currency'] : $this->get_default_currency(); // v1.1.18 (SCH-08)
            if ( $is_aggregate ) {
                $offer = array(
                    '@type'         => 'AggregateOffer',
                    'lowPrice'      => floatval( $data['product_price_low'] ),
                    'highPrice'     => floatval( $data['product_price_high'] ),
                    'offerCount'    => ! empty( $data['product_offer_count'] ) ? (int) $data['product_offer_count'] : 1,
                    'priceCurrency' => $currency,
                    'url'           => get_permalink( $post ),
                    'availability'  => 'https://schema.org/' . ( ! empty( $data['product_availability'] ) ? $data['product_availability'] : 'InStock' ),
                );
            } else {
                $offer = array(
                    '@type'         => 'Offer',
                    'price'         => floatval( str_replace( ',', '.', $data['product_price'] ) ),
                    'priceCurrency' => $currency,
                    'url'           => get_permalink( $post ),
                    'availability'  => 'https://schema.org/' . ( ! empty( $data['product_availability'] ) ? $data['product_availability'] : 'InStock' ),
                );
                // v1.1.24 : priceValidUntil seulement quand le produit est en promotion avec une date
                // de fin posee dans WooCommerce (la vraie date de fin du prix), plus de « un an » invente.
                $valide_jusqu = $this->prix_valide_jusqu_au( $post );
                if ( '' !== $valide_jusqu ) {
                    $offer['priceValidUntil'] = $valide_jusqu;
                }
            }
            // v1.1.24 : l'etat (neuf, occasion, reconditionne) vient de l'attribut du produit
            // (« etat » ou « condition ») ; inconnu, il n'est pas dit plutot qu'impose « neuf ».
            $etat = $this->etat_du_produit( $post );
            if ( '' !== $etat ) {
                $offer['itemCondition'] = 'https://schema.org/' . $etat;
            }
            $offer['seller']          = array( '@type' => 'Organization', 'name' => $this->decode_schema_text( get_bloginfo( 'name' ) ) ); // v1.1.18 : entites decodees.

            // v3.54.0 (GEO-01): politique de retour + livraison pour Merchant listings 2026.
            // v1.1.18 : retour comme livraison, on n'emet QUE ce que le marchand a renseigne
            // (report du payant 4.1.263 / SCH-07). Voir build_merchant_return_policy().
            $return_policy = $this->build_merchant_return_policy();
            if ( ! empty( $return_policy ) ) {
                $offer['hasMerchantReturnPolicy'] = $return_policy;
            }
            $shipping = $this->build_offer_shipping_details(
                ! empty( $offer['priceCurrency'] ) ? $offer['priceCurrency'] : $this->get_default_currency() // v1.1.18 (SCH-08)
            );
            if ( ! empty( $shipping ) ) {
                $offer['shippingDetails'] = $shipping;
            }

            $schema['offers'] = apply_filters( 'htsfree_product_offer_schema', $offer, $post, $data );
        }

        // Rating — v2.10.62: auto-use WooCommerce native meta, fallback to manual
        // 1.1.22 (TA-3) : les vrais avis WooCommerce passent d'abord. Une note
        // saisie n'est balisee qu'avec son vrai nombre d'avis, jamais « 1 avis »
        // par defaut.
        $rv = null; $rc = null;
        if ( function_exists( 'wc_get_product' ) ) {
            $wr = get_post_meta( $post->ID, '_wc_average_rating', true );
            $wc = get_post_meta( $post->ID, '_wc_review_count', true );
            if ( $wr && $wc && floatval( $wr ) >= 1 && intval( $wc ) >= 1 ) {
                $rv = floatval( $wr ); $rc = intval( $wc );
            }
        }
        if ( ! $rc && self::has_real_reviews( $data, 'product' ) ) {
            $rv = floatval( $data['product_rating'] );
            $rc = intval( $data['product_review_count'] );
        }
        if ( $rv && $rc ) {
            $schema['aggregateRating'] = array( '@type' => 'AggregateRating', 'ratingValue' => $rv, 'bestRating' => 5, 'worstRating' => 1, 'reviewCount' => $rc );
        }

        // Image — v3.54.0 (GEO-09): tableau (image mise en avant + galerie WC) au lieu
        // d'une seule URL. Google recommande plusieurs images produit (carrousel/Lens).
        // Lecture via meta _product_image_gallery (pas de dependance objet WC).
        $images = array();
        if ( has_post_thumbnail( $post->ID ) ) {
            $featured = wp_get_attachment_image_url( get_post_thumbnail_id( $post->ID ), 'full' );
            if ( $featured ) {
                $images[] = $featured;
            }
        }
        $gallery = get_post_meta( $post->ID, '_product_image_gallery', true );
        if ( ! empty( $gallery ) ) {
            $gallery_ids = array_filter( array_map( 'absint', explode( ',', (string) $gallery ) ) );
            foreach ( $gallery_ids as $gid ) {
                $gurl = wp_get_attachment_image_url( $gid, 'full' );
                if ( $gurl && ! in_array( $gurl, $images, true ) ) {
                    $images[] = $gurl;
                }
            }
        }
        if ( count( $images ) === 1 ) {
            $schema['image'] = $images[0]; // une seule image => string (schema.org valide)
        } elseif ( ! empty( $images ) ) {
            $schema['image'] = $images;
        }

        // v3.54.0 (GEO-08): isPartOf — rattache le produit a sa categorie (CollectionPage).
        // Reciproque de l'ItemList de build_product_category_schema (categorie -> produits).
        // Etablit le graphe produit <-> categorie pour les moteurs GEO 2026. Additif.
        if ( taxonomy_exists( 'product_cat' ) ) {
            $cats = get_the_terms( $post->ID, 'product_cat' );
            if ( $cats && ! is_wp_error( $cats ) ) {
                $primary_cat = null;
                foreach ( $cats as $cat ) {
                    if ( in_array( $cat->slug, array( 'uncategorized', 'non-classe', 'non-classe-2' ), true ) ) {
                        continue;
                    }
                    $primary_cat = $cat;
                    break;
                }
                if ( $primary_cat ) {
                    $cat_link = get_term_link( $primary_cat );
                    if ( ! is_wp_error( $cat_link ) ) {
                        $cat_url = untrailingslashit( $cat_link );
                        // v1.1.19 : 'url' = l'adresse EXACTE de la categorie. Sans la barre finale,
                        // chaque moteur qui la suivait recevait une redirection 301 (mesure sur les
                        // 4 reglages de permaliens). L'identifiant '@id' ne change pas.
                        $schema['isPartOf'] = array(
                            '@type' => 'CollectionPage',
                            '@id'   => $cat_url . '#collection',
                            'url'   => $cat_link,
                            'name'  => $this->decode_schema_text( $primary_cat->name ), // v1.1.18 : entites decodees.
                        );
                    }
                }
            }
        }

        // v1.1.18 : pas de noeud que Google rejettera (report du payant 4.1.173 / SCH-13).
        // Rendre null est neutre ; emettre un Product sans offers, note ni avis est nuisible.
        if ( ! self::produit_publiable( $schema ) ) {
            $this->debug_log( 'post', 'SCH-13 : Product NON emis pour #' . ( is_object( $post ) ? $post->ID : 0 )
                . ' (ni offers, ni aggregateRating, ni review).' );
            return null;
        }

        return $schema;
    }

    /**
     * v3.54.0 (GEO-01): pays de base de la boutique (ISO-2) pour les regions de retour /
     * livraison. WooCommerce d'abord, sinon derive de la locale, sinon 'FR'.
     *
     * @return string Code pays ISO-2.
     */
    private function get_store_country() {
        if ( function_exists( 'wc_get_base_location' ) ) {
            $loc = wc_get_base_location();
            if ( ! empty( $loc['country'] ) ) {
                return $loc['country'];
            }
        }
        $locale = get_locale();
        if ( strpos( $locale, '_' ) !== false ) {
            $parts = explode( '_', $locale );
            if ( ! empty( $parts[1] ) ) {
                return strtoupper( substr( $parts[1], 0, 2 ) );
            }
        }
        return 'FR';
    }

    /**
     * v1.1.18 : ON N'INVENTE PLUS LA POLITIQUE DE RETOUR DU MARCHAND (report du payant
     * 4.1.263 / SCH-07).
     *
     * Chaque fiche annoncait « retours sous 14 jours, par voie postale, frais a la charge du
     * client » : une politique FABRIQUEE, identique pour tous, absurde pour des produits
     * numeriques, desservant le marchand qui offre 30 jours et le retour gratuit, et
     * contredisant ses conditions generales (signale par Merchant Center). Meme regle que
     * build_offer_shipping_details() : rien tant que le marchand n'a rien renseigne
     * (options htsfree_schema_return_* ou filtre htsfree_schema_merchant_return_policy).
     *
     * @return array|null
     */
    private function build_merchant_return_policy() {
        $jours   = get_option( 'htsfree_schema_return_days', '' );
        $methode = get_option( 'htsfree_schema_return_method', '' );
        $frais   = get_option( 'htsfree_schema_return_fees', '' );
        $policy  = null;

        if ( '' !== $jours && false !== $jours && is_numeric( $jours ) ) {
            $policy = array(
                '@type'                => 'MerchantReturnPolicy',
                'applicableCountry'    => $this->get_store_country(),
                'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
                'merchantReturnDays'   => (int) $jours,
            );
            // Valeurs schema.org attendues ; toute autre saisie est ignoree plutot que publiee.
            $methodes = array( 'ReturnByMail', 'ReturnInStore', 'ReturnAtKiosk' );
            if ( in_array( (string) $methode, $methodes, true ) ) {
                $policy['returnMethod'] = 'https://schema.org/' . $methode;
            }
            $frais_ok = array( 'FreeReturn', 'ReturnShippingFees', 'RestockingFees' );
            if ( in_array( (string) $frais, $frais_ok, true ) ) {
                $policy['returnFees'] = 'https://schema.org/' . $frais;
                if ( 'ReturnShippingFees' === $frais ) {
                    // Google reclame le MONTANT quand des frais sont annonces : sans lui,
                    // l'offre est rejetee. On ne pose la mention que si le montant existe.
                    $montant = get_option( 'htsfree_schema_return_fees_amount', '' );
                    if ( '' !== $montant && is_numeric( $montant ) ) {
                        $policy['returnShippingFeesAmount'] = array(
                            '@type'    => 'MonetaryAmount',
                            'currency' => $this->get_default_currency(),
                            'value'    => floatval( $montant ),
                        );
                    } else {
                        unset( $policy['returnFees'] );
                    }
                }
            }
        }
        return apply_filters( 'htsfree_schema_merchant_return_policy', $policy );
    }

    /**
     * v1.1.18 : LA DEVISE N'EST PLUS « EUR » EN DUR (report du payant 4.1.263 / SCH-08).
     *
     * Un site suisse, anglais ou canadien voyait son prix de formation, de billet ou de
     * produit annonce en euros alors que sa page affiche autre chose. Meme cascade que
     * get_store_country() : WooCommerce, puis un reglage global, puis le pays du site,
     * et EUR seulement en dernier recours.
     *
     * @return string Code ISO 4217.
     */
    private function get_default_currency() {
        if ( function_exists( 'get_woocommerce_currency' ) ) {
            $wc = get_woocommerce_currency();
            if ( is_string( $wc ) && 3 === strlen( $wc ) ) { return strtoupper( $wc ); }
        }
        $opt = get_option( 'htsfree_schema_default_currency', '' );
        if ( is_string( $opt ) && 3 === strlen( $opt ) ) { return strtoupper( $opt ); }
        $par_pays = array(
            'CH' => 'CHF', 'GB' => 'GBP', 'US' => 'USD', 'CA' => 'CAD', 'AU' => 'AUD',
            'JP' => 'JPY', 'MA' => 'MAD', 'TN' => 'TND', 'SE' => 'SEK', 'NO' => 'NOK',
            'DK' => 'DKK', 'PL' => 'PLN', 'CZ' => 'CZK', 'BR' => 'BRL', 'MX' => 'MXN',
        );
        $pays = $this->get_store_country();
        if ( isset( $par_pays[ $pays ] ) ) { return $par_pays[ $pays ]; }
        return 'EUR';
    }

    /**
     * v3.54.0 (GEO-01): OfferShippingDetails. Emis UNIQUEMENT si le marchand a configure un
     * tarif (option hts_schema_default_shipping_rate ou filtre hts_schema_shipping_rate) :
     * on ne fabrique jamais une fausse "livraison gratuite". Retourne null si non configure.
     *
     * @param string $currency Devise de l'Offer.
     * @return array|null
     */
    private function build_offer_shipping_details( $currency ) {
        $rate = apply_filters( 'htsfree_schema_shipping_rate', null, $currency );
        if ( $rate === null ) {
            $rate = get_option( 'htsfree_schema_default_shipping_rate', '' );
        }
        $details = null;
        if ( $rate !== '' && $rate !== false && is_numeric( $rate ) ) {
            $details = array(
                '@type'        => 'OfferShippingDetails',
                'shippingRate' => array(
                    '@type'    => 'MonetaryAmount',
                    'value'    => (float) $rate,
                    'currency' => $currency ? $currency : $this->get_default_currency(), // v1.1.18 (SCH-08)
                ),
                'shippingDestination' => array(
                    '@type'          => 'DefinedRegion',
                    'addressCountry' => $this->get_store_country(),
                ),
                'deliveryTime' => array(
                    '@type'        => 'ShippingDeliveryTime',
                    'handlingTime' => array( '@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 2, 'unitCode' => 'DAY' ),
                    'transitTime'  => array( '@type' => 'QuantitativeValue', 'minValue' => 1, 'maxValue' => 5, 'unitCode' => 'DAY' ),
                ),
            );
        }
        return apply_filters( 'htsfree_schema_offer_shipping_details', $details, $currency );
    }

    /**
     * v3.51.0 (GEO-02): CollectionPage + ItemList JSON-LD for a WooCommerce product
     * category archive. Aide les moteurs GEO/Google a comprendre la categorie comme une
     * liste curee de produits (eligible carrousel). Additif : product_cat n'emettait aucun
     * schema avant. Reutilise la main query si dispo (0 requete supplementaire en prod),
     * sinon fallback get_posts borne (max 30).
     *
     * @param WP_Term $term  product_cat term (queried object sur l'archive).
     * @return array|null    Schema CollectionPage avec mainEntity ItemList, ou null.
     */
    private function build_product_category_schema( $term ) {
        if ( ! ( $term instanceof \WP_Term ) ) return null;
        $term_link = get_term_link( $term );
        if ( is_wp_error( $term_link ) ) return null;

        // 1) Reutilise la main query de l'archive si disponible (aucune requete sup. en prod).
        $products = array();
        global $wp_query;
        if ( isset( $wp_query->posts ) && is_array( $wp_query->posts ) ) {
            foreach ( $wp_query->posts as $p ) {
                $po = is_object( $p ) ? $p : get_post( $p );
                if ( $po && $po->post_type === 'product' && $po->post_status === 'publish' ) {
                    $products[] = $po;
                }
            }
        }
        // 2) Fallback borne (isolation / themes atypiques qui vident la main query).
        if ( empty( $products ) ) {
            $products = get_posts( array(
                'post_type'        => 'product',
                'post_status'      => 'publish',
                'posts_per_page'   => 30,
                'orderby'          => 'menu_order title',
                'order'            => 'ASC',
                'no_found_rows'    => true,
                'suppress_filters' => false,
                'tax_query'        => array( array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Bounded fallback (posts_per_page 30, no_found_rows) enumerating one category's products for ItemList schema; there is no non-taxonomy way to select them.
                    'taxonomy' => 'product_cat',
                    'field'    => 'term_id',
                    'terms'    => (int) $term->term_id,
                ) ),
            ) );
        }

        $items = array();
        $pos   = 0;
        foreach ( $products as $po ) {
            $pos++;
            $items[] = array(
                '@type'    => 'ListItem',
                'position' => $pos,
                'url'      => get_permalink( $po ),
                'name'     => $this->schema_title( $po ),
            );
            if ( $pos >= 30 ) break;
        }

        $schema = array(
            '@context'   => 'https://schema.org',
            '@type'      => 'CollectionPage',
            'name'       => $this->decode_schema_text( $term->name ), // v1.1.18 : entites decodees.
            'url'        => $term_link, // v1.1.19 : adresse exacte (sans la barre finale : 301).
            'mainEntity' => array(
                '@type'           => 'ItemList',
                'numberOfItems'   => count( $items ),
                'itemListElement' => $items,
            ),
        );
        if ( ! empty( $term->description ) ) {
            $schema['description'] = wp_strip_all_tags( $term->description );
        }
        return $schema;
    }

    /**
     * Build LocalBusiness schema.
     * Merges global settings with per-page overrides.
     */
    private function build_local_business_schema( $post, $data ) {
        $global  = self::get_local_settings();
        // v2.10.65: Use selected subtype from per-post > global option > fallback
        $subtype = ! empty( $data['local_subtype'] ) ? $data['local_subtype'] : get_option( 'htsfree_schema_local_subtype', 'LocalBusiness' );
        if ( ! isset( self::LOCAL_SUBTYPES[ $subtype ] ) ) $subtype = 'LocalBusiness';
        $name    = ! empty( $data['local_name'] )    ? $data['local_name']    : ( $global['name'] ?: $this->decode_schema_text( get_bloginfo( 'name' ) ) ); // v1.1.18 : entites decodees.

        $schema = array(
            '@context' => 'https://schema.org',
            '@type'    => $subtype,
            '@id'      => home_url( '/#localbusiness' ),
            'name'     => $name,
            'url'      => ! empty( $global['url'] ) ? $global['url'] : home_url( '/' ),
        );

        // Address
        $addr_street = ! empty( $data['local_address'] ) ? $data['local_address'] : $global['address'];
        if ( $addr_street ) {
            $schema['address'] = array(
                '@type'           => 'PostalAddress',
                'streetAddress'   => $addr_street,
                'addressLocality' => $global['city'] ?: '',
                'postalCode'      => $global['postal_code'] ?: '',
                'addressCountry'  => $global['country'] ?: 'FR',
            );
        }

        // Phone
        $phone = ! empty( $data['local_phone'] ) ? $data['local_phone'] : $global['phone'];
        if ( $phone ) $schema['telephone'] = $phone;
        if ( ! empty( $global['email'] ) ) $schema['email'] = $global['email'];

        // Geo
        $lat = ! empty( $data['local_lat'] ) ? $data['local_lat'] : $global['lat'];
        $lng = ! empty( $data['local_lng'] ) ? $data['local_lng'] : $global['lng'];
        if ( $lat && $lng ) {
            $schema['geo'] = array( '@type' => 'GeoCoordinates', 'latitude' => floatval( $lat ), 'longitude' => floatval( $lng ) );
        }

        // Price range
        $pr = ! empty( $data['local_price_range'] ) ? $data['local_price_range'] : $global['price_range'];
        if ( $pr ) $schema['priceRange'] = $pr;

        // Opening hours
        if ( ! empty( $global['opening_hours'] ) ) {
            $schema['openingHours'] = $global['opening_hours'];
        }

        // v4.0.25 (LOT 1) — areaServed (zones desservies). Per-post override > global.
        $area = ! empty( $data['local_area_served'] ) ? $data['local_area_served'] : ( $global['area_served'] ?? '' );
        $area_list = self::parse_area_served( $area );
        if ( ! empty( $area_list ) ) {
            $schema['areaServed'] = count( $area_list ) === 1 ? $area_list[0] : $area_list;
        }

        // Logo + Image
        $custom_logo_id = get_theme_mod( 'custom_logo' );
        if ( $custom_logo_id ) {
            $logo_url = wp_get_attachment_image_url( $custom_logo_id, 'full' );
            if ( $logo_url ) $schema['logo'] = $logo_url;
        }
        if ( has_post_thumbnail( $post->ID ) ) {
            $schema['image'] = wp_get_attachment_image_url( get_post_thumbnail_id( $post->ID ), 'full' );
        }

        // Description
        $desc = $this->get_best_description( $post );
        if ( $desc ) $schema['description'] = $desc;

        return $schema;
    }

    /**
     * v1.0.15 — Convertit une date/heure du site en chaine ISO 8601 correcte.
     *
     * BUG CORRIGE : « wp_date( 'c', strtotime( $v ) ) » interpretait $v dans le fuseau
     * de PHP (UTC sous WordPress) puis le RE-formatait dans le fuseau du site. Une heure
     * locale « 19:00 » ressortait donc « 21:00+02:00 » sur un site Europe/Paris en ete
     * (decalage = offset UTC du site), et une date seule reculait d'un jour sur un site
     * en fuseau negatif. Or toutes les sources sont en heure LOCALE : champ
     * datetime-local de la meta box, _EventStartDate (The Events Calendar),
     * _event_start_date (Events Manager), mec_start_date (MEC), job_valid_through.
     *
     * Une chaine qui porte DEJA un fuseau (EventOn passe par gmdate( 'c' ), qui suffixe
     * +00:00) garde le sien : DateTime n'applique le fuseau fourni que lorsque la chaine
     * n'en contient aucun. L'instant reste donc identique pour cette source.
     *
     * @param  string $value Date/heure telle que saisie ou stockee.
     * @return string        Chaine ISO 8601, ou '' si la valeur est inexploitable.
     */
    private static function schema_local_datetime_iso( $value ) {
        $value = trim( (string) $value );
        if ( '' === $value ) {
            return '';
        }
        // Date « zero » MySQL : ni exploitable ni convertible (DateTime en ferait l'an -001).
        if ( 0 === strpos( $value, '0000-00-00' ) ) {
            return '';
        }
        $tz = wp_timezone();
        try {
            $dt = new \DateTime( $value, $tz );
        } catch ( \Exception $e ) {
            return '';
        }
        return $dt->setTimezone( $tz )->format( 'c' );
    }

    /**
     * Build Event schema.
     */
    private function build_event_schema( $post, $data ) {
        // v4.1.34 — startDate est REQUIS pour un Event valide (Google). Les branches plugin de
        // detect_event (Tribe/EventsManager/EventOn/MEC) peuvent renvoyer un event sans date
        // (lieu/prix seuls) → sans cette garde on émettait un Event invalide (startDate manquant).
        // On n'émet RIEN plutôt qu'un schéma invalide (array vide = filtré par output_graph).
        // Vaut aussi pour un type manuel « Event » dont la date n'est pas encore renseignée.
        if ( empty( $data['event_start'] ) ) {
            return array();
        }
        // v1.0.15 — Meme regle pour une date de debut ILLISIBLE : l'ancien code emettait
        // « 1970-01-01 » (wp_date sur un strtotime a false). On n'emet rien plutot qu'un
        // Event date au 1er janvier 1970.
        $start_iso = self::schema_local_datetime_iso( $data['event_start'] );
        if ( '' === $start_iso ) {
            return array();
        }
        $name = $this->decode_schema_text( ! empty( $data['event_name'] ) ? $data['event_name'] : get_the_title( $post ) );

        $schema = array(
            '@context'    => 'https://schema.org',
            '@type'       => 'Event',
            'name'        => $name,
            'url'         => get_permalink( $post ),
            'description' => $this->get_best_description( $post ),
            'eventStatus' => 'https://schema.org/' . ( $data['event_status'] ?? 'EventScheduled' ),
        );

        // v1.0.15 — Dates interpretees dans le fuseau du site (cf. schema_local_datetime_iso).
        $schema['startDate'] = $start_iso;
        if ( ! empty( $data['event_end'] ) ) {
            $end_iso = self::schema_local_datetime_iso( $data['event_end'] );
            if ( '' !== $end_iso ) $schema['endDate'] = $end_iso;
        }

        // Location
        if ( ! empty( $data['event_location'] ) ) {
            $location = array( '@type' => 'Place', 'name' => $this->decode_schema_text( $data['event_location'] ) );
            if ( ! empty( $data['event_address'] ) ) {
                $location['address'] = array( '@type' => 'PostalAddress', 'streetAddress' => $data['event_address'] );
            }
            $schema['location'] = $location;
        }

        // Attendance mode
        $status = $data['event_status'] ?? 'EventScheduled';
        if ( $status === 'EventMovedOnline' ) {
            $schema['eventAttendanceMode'] = 'https://schema.org/OnlineEventAttendanceMode';
            $schema['location'] = array( '@type' => 'VirtualLocation', 'url' => get_permalink( $post ) );
        } else {
            $schema['eventAttendanceMode'] = 'https://schema.org/OfflineEventAttendanceMode';
        }

        // Offer (ticket)
        if ( isset( $data['event_price'] ) && $data['event_price'] !== '' ) {
            $offer = array( '@type' => 'Offer', 'price' => floatval( $data['event_price'] ), 'priceCurrency' => $this->get_default_currency(), 'availability' => 'https://schema.org/InStock' ); // v1.1.18 (SCH-08)
            if ( ! empty( $data['event_url'] ) ) $offer['url'] = $data['event_url'];
            $schema['offers'] = $offer;
        }

        // Image
        if ( has_post_thumbnail( $post->ID ) ) {
            $schema['image'] = wp_get_attachment_image_url( get_post_thumbnail_id( $post->ID ), 'full' );
        }

        // Organizer
        $schema['organizer'] = array( '@type' => 'Organization', 'name' => $this->decode_schema_text( get_bloginfo( 'name' ) ), 'url' => home_url( '/' ) ); // v1.1.18 : entites decodees.

        return $schema;
    }

    /**
     * Build Course schema.
     */
    private function build_course_schema( $post, $data ) {
        $name = $this->decode_schema_text( ! empty( $data['course_name'] ) ? $data['course_name'] : get_the_title( $post ) );

        $schema = array(
            '@context'    => 'https://schema.org',
            '@type'       => 'Course',
            'name'        => $name,
            'url'         => get_permalink( $post ),
            'description' => $this->get_best_description( $post ),
        );

        if ( ! empty( $data['course_provider'] ) ) {
            $schema['provider'] = array( '@type' => 'Organization', 'name' => $data['course_provider'], 'sameAs' => home_url( '/' ) );
        }

        // CourseInstance with mode
        $instance = array( '@type' => 'CourseInstance' );
        $mode_map = array( 'Online' => 'https://schema.org/OnlineCourseModeEnum', 'Onsite' => 'https://schema.org/OnsiteCourseModeEnum', 'Blended' => 'https://schema.org/BlendedCourseModeEnum' );
        $mode = $data['course_mode'] ?? 'Online';
        // Use courseMode as simple string for broader compatibility
        $instance['courseMode'] = $mode;

        if ( ! empty( $data['course_language'] ) ) {
            $schema['inLanguage'] = $data['course_language'];
            $instance['inLanguage'] = $data['course_language'];
        }

        // v2.10.59: Instructor (from post meta or WP author)
        $instructor = get_post_meta( $post->ID, '_hts_course_instructor', true );
        if ( ! $instructor ) {
            $author = get_the_author_meta( 'display_name', $post->post_author );
            if ( $author ) $instructor = $author;
        }
        if ( $instructor ) $instance['instructor'] = array( '@type' => 'Person', 'name' => $instructor );

        // v2.10.59: Duration (ISO 8601)
        $duration = get_post_meta( $post->ID, '_hts_course_duration', true );
        if ( $duration ) $instance['courseWorkload'] = $duration;

        $schema['hasCourseInstance'] = $instance;

        // Offer
        if ( ! empty( $data['course_price'] ) ) {
            $schema['offers'] = array( '@type' => 'Offer', 'price' => floatval( str_replace( ',', '.', $data['course_price'] ) ), 'priceCurrency' => $this->get_default_currency(), 'availability' => 'https://schema.org/InStock' ); // v1.1.18 (SCH-08)
        }

        // Rating — per-post ONLY. Do NOT inherit the site-wide Organization
        // AggregateRating: a site-wide rating does not describe this Course and
        // attaching it produces misleading review markup (GSC spam risk).
        if ( self::has_real_reviews( $data, 'course' ) ) {
            $schema['aggregateRating'] = array( '@type' => 'AggregateRating', 'ratingValue' => floatval( $data['course_rating'] ), 'bestRating' => 5, 'reviewCount' => (int) $data['course_review_count'] );
        }

        // Image
        if ( has_post_thumbnail( $post->ID ) ) {
            $schema['image'] = wp_get_attachment_image_url( get_post_thumbnail_id( $post->ID ), 'full' );
        }

        return $schema;
    }

    /**
     * Build Recipe schema.
     */
    private function build_recipe_schema( $post, $data ) {
        $name = $this->decode_schema_text( ! empty( $data['recipe_name'] ) ? $data['recipe_name'] : get_the_title( $post ) );

        $schema = array(
            '@context'    => 'https://schema.org',
            '@type'       => 'Recipe',
            'name'        => $name,
            'url'         => get_permalink( $post ),
            'description' => $this->get_best_description( $post ),
            'datePublished' => get_the_date( 'c', $post ),
        );

        // Author
        $author = get_userdata( $post->post_author );
        if ( $author ) $schema['author'] = array( '@type' => 'Person', 'name' => $author->display_name );

        // Times (ISO 8601 duration)
        if ( ! empty( $data['recipe_prep_time'] ) ) $schema['prepTime'] = 'PT' . intval( $data['recipe_prep_time'] ) . 'M';
        if ( ! empty( $data['recipe_cook_time'] ) ) $schema['cookTime'] = 'PT' . intval( $data['recipe_cook_time'] ) . 'M';
        $total = intval( $data['recipe_prep_time'] ?? 0 ) + intval( $data['recipe_cook_time'] ?? 0 );
        if ( $total > 0 ) $schema['totalTime'] = 'PT' . $total . 'M';

        if ( ! empty( $data['recipe_yield'] ) )    $schema['recipeYield']    = $data['recipe_yield'];
        if ( ! empty( $data['recipe_category'] ) ) $schema['recipeCategory'] = $data['recipe_category'];
        if ( ! empty( $data['recipe_cuisine'] ) )  $schema['recipeCuisine']  = $data['recipe_cuisine'];

        // Ingredients
        if ( ! empty( $data['recipe_ingredients'] ) ) {
            $lines = array_filter( array_map( 'trim', explode( "\n", $data['recipe_ingredients'] ) ) );
            if ( ! empty( $lines ) ) $schema['recipeIngredient'] = array_values( $lines );
        }

        // Instructions from content H2/H3 steps (auto-detect)
        $content = self::contenu_pour_balisage( $post ); // v1.1.24 : vide si reserve aux membres
        $howto = $this->detect_howto( $content, $post );
        if ( ! empty( $howto ) ) {
            $instructions = array();
            foreach ( $howto as $i => $s ) {
                $instructions[] = array( '@type' => 'HowToStep', 'position' => $i + 1, 'text' => $s['name'] . ( $s['text'] ? ': ' . $s['text'] : '' ) );
            }
            $schema['recipeInstructions'] = $instructions;
        }

        // Nutrition
        if ( ! empty( $data['recipe_calories'] ) ) {
            $schema['nutrition'] = array( '@type' => 'NutritionInformation', 'calories' => $data['recipe_calories'] . ' calories' );
        }

        // Rating — saisie manuelle uniquement (jamais de note fabriquée).
        if ( self::has_real_reviews( $data, 'recipe' ) ) {
            $schema['aggregateRating'] = array( '@type' => 'AggregateRating', 'ratingValue' => floatval( $data['recipe_rating'] ), 'bestRating' => 5, 'reviewCount' => (int) $data['recipe_review_count'] );
        }

        // Image
        if ( has_post_thumbnail( $post->ID ) ) {
            $schema['image'] = wp_get_attachment_image_url( get_post_thumbnail_id( $post->ID ), 'full' );
        }

        return $schema;
    }

    /**
     * Build JobPosting schema.
     */
    private function build_job_posting_schema( $post, $data ) {
        $title = $this->decode_schema_text( ! empty( $data['job_title'] ) ? $data['job_title'] : get_the_title( $post ) );

        $schema = array(
            '@context'      => 'https://schema.org',
            '@type'         => 'JobPosting',
            'title'         => $title,
            'url'           => get_permalink( $post ),
            'description'   => $this->get_best_description( $post ),
            'datePosted'    => get_the_date( 'c', $post ),
            'employmentType'=> $data['job_type'] ?? 'FULL_TIME',
        );

        // Hiring organization
        $company = ! empty( $data['job_company'] ) ? $data['job_company'] : $this->decode_schema_text( get_bloginfo( 'name' ) ); // v1.1.18 : entites decodees.
        $schema['hiringOrganization'] = array( '@type' => 'Organization', 'name' => $company, 'sameAs' => home_url( '/' ) );
        $custom_logo_id = get_theme_mod( 'custom_logo' );
        if ( $custom_logo_id ) {
            $logo_url = wp_get_attachment_image_url( $custom_logo_id, 'full' );
            if ( $logo_url ) $schema['hiringOrganization']['logo'] = $logo_url;
        }

        // Location
        if ( ! empty( $data['job_location'] ) ) {
            $parts = array_map( 'trim', explode( ',', $data['job_location'] ) );
            $loc = array( '@type' => 'Place', 'address' => array( '@type' => 'PostalAddress', 'addressLocality' => $parts[0] ) );
            if ( isset( $parts[1] ) ) $loc['address']['addressCountry'] = $parts[1];
            $schema['jobLocation'] = $loc;
        }

        // Remote
        if ( ! empty( $data['job_remote'] ) ) {
            $schema['jobLocationType'] = $data['job_remote'];
            $schema['applicantLocationRequirements'] = array( '@type' => 'Country', 'name' => 'France' );
        }

        // Salary
        if ( ! empty( $data['job_salary'] ) ) {
            $salary = array(
                '@type'    => 'MonetaryAmount',
                'currency' => $this->get_default_currency(), // v1.1.18 (SCH-08)
                'value'    => array( '@type' => 'QuantitativeValue', 'unitText' => 'YEAR' ),
            );
            if ( ! empty( $data['job_salary_max'] ) ) {
                $salary['value']['minValue'] = floatval( $data['job_salary'] );
                $salary['value']['maxValue'] = floatval( $data['job_salary_max'] );
            } else {
                $salary['value']['value'] = floatval( $data['job_salary'] );
            }
            $schema['baseSalary'] = $salary;
        }

        // Valid through
        if ( ! empty( $data['job_valid_through'] ) ) {
            // v1.0.15 — Date limite interpretee dans le fuseau du site : sur un site UTC-5,
            // « 2026-09-30 » ressortait « 2026-09-29T19:00:00-05:00 » (offre expiree un jour trop tot).
            $valid_iso = self::schema_local_datetime_iso( $data['job_valid_through'] );
            if ( '' !== $valid_iso ) $schema['validThrough'] = $valid_iso;
        }

        return $schema;
    }

    /**
     * Schema: Book (Livre)
     * Fields: book_title, book_author, book_isbn, book_publisher, book_date,
     *         book_language, book_pages, book_genre, book_image, book_rating, book_review_count
     */
    private function build_book_schema( $post, $data ) {
        $schema = array(
            '@context' => 'https://schema.org',
            '@type'    => 'Book',
            'name'     => $this->decode_schema_text( ! empty( $data['book_title'] ) ? $data['book_title'] : get_the_title( $post ) ),
            'url'      => get_permalink( $post ),
        );

        if ( ! empty( $data['book_author'] ) )    $schema['author']        = array( '@type' => 'Person', 'name' => $data['book_author'] );
        if ( ! empty( $data['book_isbn'] ) )      $schema['isbn']          = $data['book_isbn'];
        if ( ! empty( $data['book_publisher'] ) ) $schema['publisher']     = array( '@type' => 'Organization', 'name' => $data['book_publisher'] );
        if ( ! empty( $data['book_date'] ) )      $schema['datePublished'] = $data['book_date'];
        if ( ! empty( $data['book_language'] ) )  $schema['inLanguage']    = $data['book_language'];
        if ( ! empty( $data['book_pages'] ) )     $schema['numberOfPages'] = (int) $data['book_pages'];
        if ( ! empty( $data['book_genre'] ) )     $schema['genre']         = $data['book_genre'];

        // Image: explicit or featured image
        if ( ! empty( $data['book_image'] ) ) {
            $schema['image'] = $data['book_image'];
        } elseif ( $thumb = get_the_post_thumbnail_url( $post->ID, 'full' ) ) {
            $schema['image'] = $thumb;
        }

        if ( self::has_real_reviews( $data, 'book' ) ) {
            $schema['aggregateRating'] = array(
                '@type'       => 'AggregateRating',
                'ratingValue' => (float) $data['book_rating'],
                'bestRating'  => 5,
                'reviewCount' => (int) $data['book_review_count'],
            );
        }

        return $schema;
    }

    /**
     * Schema: Review (Avis)
     * Fields: review_item_name, review_item_type, review_rating, review_best_rating,
     *         review_author, review_body
     */
    private function build_review_schema( $post, $data ) {
        // v4.0.142 (SEO §2.1 — P1) : sans nom d'item explicite, itemReviewed retomberait sur le
        // titre de la page et author sur l'auteur de la page = self-review (un site qui s'auto-évalue),
        // pénalisé par Google (avis trompeurs). On préfère NE PAS émettre de Review (retour null,
        // filtré dans output_graph) plutôt qu'un self-review. Un vrai avis doit nommer l'item évalué.
        if ( empty( $data['review_item_name'] ) ) {
            return null;
        }
        $schema = array(
            '@context'      => 'https://schema.org',
            '@type'         => 'Review',
            'url'           => get_permalink( $post ),
            'datePublished' => get_the_date( 'c', $post ),
        );

        $schema['itemReviewed'] = array(
            '@type' => ! empty( $data['review_item_type'] ) ? $data['review_item_type'] : 'Thing',
            'name'  => $this->decode_schema_text( ! empty( $data['review_item_name'] ) ? $data['review_item_name'] : get_the_title( $post ) ),
        );

        if ( ! empty( $data['review_rating'] ) ) {
            $schema['reviewRating'] = array(
                '@type'       => 'Rating',
                'ratingValue' => (float) $data['review_rating'],
                'bestRating'  => (int) ( $data['review_best_rating'] ?? 5 ),
            );
        }

        $author_name = ! empty( $data['review_author'] ) ? $data['review_author'] : get_the_author_meta( 'display_name', $post->post_author );
        $schema['author'] = array( '@type' => 'Person', 'name' => $author_name );

        if ( ! empty( $data['review_body'] ) ) {
            $schema['reviewBody'] = $data['review_body'];
        }

        return $schema;
    }

    /**
     * Schema: SoftwareApplication (Logiciel)
     * Fields: soft_name, soft_description, soft_category, soft_os, soft_screenshot,
     *         soft_download_url, soft_price, soft_currency, soft_rating, soft_review_count
     */
    private function build_software_schema( $post, $data ) {
        $schema = array(
            '@context'    => 'https://schema.org',
            '@type'       => 'SoftwareApplication',
            'name'        => $this->decode_schema_text( ! empty( $data['soft_name'] ) ? $data['soft_name'] : get_the_title( $post ) ),
            'description' => ! empty( $data['soft_description'] ) ? $data['soft_description'] : $this->get_best_description( $post ),
            'url'         => get_permalink( $post ),
        );

        // v4.1.37 — TOUJOURS émettre applicationCategory + operatingSystem (défaut si vides).
        // Google exige ≥2 propriétés parmi offers/aggregateRating/applicationCategory/operatingSystem :
        // un SoftwareApplication MANUEL (type Schema choisi sur la page) dont ces champs n'étaient
        // pas remplis sortait invalide (cas « Plugin WordPress SEO » sur /fr/). Le chemin AUTO les
        // fournissait déjà (v4.1.31) ; on couvre désormais aussi le manuel.
        $schema['applicationCategory'] = ! empty( $data['soft_category'] ) ? $data['soft_category'] : 'BusinessApplication';
        $schema['operatingSystem']     = ! empty( $data['soft_os'] )       ? $data['soft_os']       : 'Web';
        if ( ! empty( $data['soft_screenshot'] ) )   $schema['screenshot']          = $data['soft_screenshot'];
        if ( ! empty( $data['soft_download_url'] ) ) $schema['downloadUrl']         = $data['soft_download_url'];

        if ( isset( $data['soft_price'] ) && $data['soft_price'] !== '' ) {
            $schema['offers'] = array(
                '@type'         => 'Offer',
                'price'         => (float) $data['soft_price'],
                'priceCurrency' => ! empty( $data['soft_currency'] ) ? $data['soft_currency'] : $this->get_default_currency(), // v1.1.18 (SCH-08)
            );
        }

        if ( self::has_real_reviews( $data, 'soft' ) ) {
            $schema['aggregateRating'] = array(
                '@type'       => 'AggregateRating',
                'ratingValue' => (float) $data['soft_rating'],
                'bestRating'  => 5,
                'reviewCount' => (int) $data['soft_review_count'],
            );
        }

        return $schema;
    }

    // ═══════════════════════════════════════════════════════════════
    //  v2.10.59 — SERVICE SCHEMA
    // ═══════════════════════════════════════════════════════════════

    private function detect_service( $post, $content ) {
        if ( ! $post || $post->post_type === 'product' ) return null;

        // Opt-in MANUEL explicite (sélecteur « Type de Schema » / meta) — inchangé.
        if ( get_post_meta( $post->ID, '_hts_is_service', true ) === '1' ) return array( 'manual' => true );

        // v4.1.85 — BUG faux positif massif (spam-policy « misleading structured
        // data ») : un SEUL mot éditorial du titre/slug (« atelier », « cours »,
        // « conseil », « formation »…) suffisait à fabriquer un Service +
        // serviceType + areaServed sur une immense part des pages éditoriales FR
        // (ON par défaut). Même famille que les faux Recipe/FAQ/Event fermés en
        // v4.1.30-.37 ; Service n'avait reçu que le fix \b, jamais le durcissement.
        // Aligné sur la décision post-incident (Recipe = opt-in ; JobPosting
        // v4.0.114 = champ requis) : l'auto-détection exige désormais AU MOINS
        // DEUX signaux, le mot-clé seul ne suffit plus. Signaux vérifiables sans
        // requête ni scraping :
        //   (fort)  prix de service explicite   → meta _hts_service_price
        //   (fort)  type de contenu « service » → post_type service/services
        //   (faible) mot-clé service dans titre/slug (limites de mot \b, v4.1.30)
        // Émission SEULEMENT si (>= 2 signaux). Un article dont le seul indice est
        // « atelier » n'émet donc plus rien ; l'opt-in manuel reste disponible.
        $signals = 0;

        // Signal fort 1 : prix de service posé manuellement.
        if ( '' !== (string) get_post_meta( $post->ID, '_hts_service_price', true ) ) {
            $signals++;
        }

        // Signal fort 2 : type de contenu dédié aux services.
        if ( in_array( $post->post_type, array( 'service', 'services' ), true ) ) {
            $signals++;
        }

        // Signal faible : mot-clé service dans le titre OU le slug. Le slug
        // (tirets) est converti en mots pour que \b s'applique aux segments.
        $matched  = '';
        $slug     = $post->post_name;
        $title    = mb_strtolower( get_the_title( $post ) );
        $patterns = array( 'cours', 'service', 'prestation', 'formation', 'coaching', 'accompagnement', 'consultation', 'conseil', 'atelier' );
        $hay      = ' ' . str_replace( '-', ' ', $slug ) . ' ' . $title . ' ';
        foreach ( $patterns as $p ) {
            if ( preg_match( '/\b' . preg_quote( $p, '/' ) . '\b/iu', $hay ) ) {
                $matched = $p;
                $signals++;
                break;
            }
        }

        if ( $signals >= 2 ) {
            $out = array( 'auto' => true );
            if ( '' !== $matched ) $out['matched'] = $matched;
            return $out;
        }
        return null;
    }

    private function build_service_schema( $post, $data ) {
        $schema = array(
            '@context' => 'https://schema.org',
            '@type'    => 'Service',
            '@id'      => get_permalink( $post ) . '#service',
            'name'     => $this->schema_title( $post ),
            'url'      => get_permalink( $post ),
            'provider' => array( '@id' => home_url( '/#organization' ) ),
        );
        $desc = $this->get_best_description( $post );
        if ( $desc ) $schema['description'] = $desc;

        $local = self::get_local_settings();
        if ( ! empty( $local['country'] ) ) {
            $schema['areaServed'] = array( '@type' => 'Country', 'name' => $local['country'] );
        }

        $price = get_post_meta( $post->ID, '_hts_service_price', true );
        if ( $price ) {
            $schema['offers'] = array(
                '@type' => 'Offer', 'price' => (string) $price,
                'priceCurrency' => get_post_meta( $post->ID, '_hts_service_currency', true ) ?: $this->get_default_currency(), // v1.1.18 (SCH-08)
                'availability' => 'https://schema.org/InStock',
            );
        }

        if ( isset( $data['matched'] ) ) {
            $schema['serviceType'] = ucfirst( $data['matched'] );
        }

        // Do NOT inherit the site-wide Organization AggregateRating here: a
        // global business rating does not describe this specific Service and
        // attaching it produces misleading review markup (GSC spam risk).
        // A per-service rating would need its own reviews to be attached.

        return $schema;
    }

    /* ═══════════════════════════════════════════════════════════════
     *  SCHEMA PRO — Builders types RankMath (v4.1.30)
     *  Opt-in MANUEL uniquement (sélecteur « Type de Schema »). Jamais
     *  auto-émis : décision post-incident autodétection Recipe (une
     *  heuristique de contenu ne doit plus fabriquer ces types seule).
     * ═══════════════════════════════════════════════════════════════ */

    /** NewsArticle — réutilise l'Article complet en changeant le @type. */
    private function build_newsarticle_schema( $post, $data ) {
        $s = $this->build_article_schema( $post );
        $s['@type'] = 'NewsArticle';
        return $s;
    }

    /** BlogPosting — réutilise l'Article complet en changeant le @type. */
    private function build_blogposting_schema( $post, $data ) {
        $s = $this->build_article_schema( $post );
        $s['@type'] = 'BlogPosting';
        return $s;
    }

    /** Restaurant — sous-type LocalBusiness enrichi (cuisine, menu, réservations). */
    private function build_restaurant_schema( $post, $data ) {
        $data = is_array( $data ) ? $data : array();
        $data['local_subtype'] = 'Restaurant';
        $schema = $this->build_local_business_schema( $post, $data );
        $schema['@type'] = 'Restaurant';
        $schema['@id']   = get_permalink( $post ) . '#restaurant';
        if ( empty( $schema['name'] ) ) $schema['name'] = $this->schema_title( $post );
        if ( ! empty( $data['resto_cuisine'] ) ) {
            $schema['servesCuisine'] = array_values( array_filter( array_map( 'trim', explode( ',', $data['resto_cuisine'] ) ) ) );
        }
        if ( ! empty( $data['resto_menu'] ) )   $schema['hasMenu'] = esc_url_raw( $data['resto_menu'] );
        if ( ! empty( $data['resto_accepts'] ) && $data['resto_accepts'] === '1' ) $schema['acceptsReservations'] = true;
        // 1.1.22 (decision 41) : le Restaurant est l'entreprise du site elle-meme,
        // il ne porte plus de note. Les champs resto_rating et resto_review_count
        // restent saisis en base mais ne sont plus emis.
        return $schema;
    }

    /** QAPage — une question + sa réponse acceptée (support / forum). */
    private function build_qapage_schema( $post, $data ) {
        $data     = is_array( $data ) ? $data : array();
        $question = $this->decode_schema_text( ! empty( $data['qa_question'] ) ? $data['qa_question'] : get_the_title( $post ) );
        $answer   = ! empty( $data['qa_answer'] )   ? $data['qa_answer']   : $this->get_best_description( $post );
        $main = array(
            '@type'       => 'Question',
            'name'        => wp_strip_all_tags( $question ),
            'text'        => wp_strip_all_tags( $question ),
            'answerCount' => ! empty( $data['qa_answer_count'] ) ? (int) $data['qa_answer_count'] : 1,
        );
        if ( ! empty( $answer ) ) {
            $accepted = array( '@type' => 'Answer', 'text' => wp_strip_all_tags( $answer ), 'url' => get_permalink( $post ) );
            if ( ! empty( $data['qa_upvotes'] ) ) $accepted['upvoteCount'] = (int) $data['qa_upvotes'];
            $main['acceptedAnswer'] = $accepted;
        }
        return array(
            '@context'   => 'https://schema.org',
            '@type'      => 'QAPage',
            '@id'        => get_permalink( $post ) . '#qapage',
            'url'        => get_permalink( $post ),
            'mainEntity' => $main,
        );
    }

    /** Dataset — jeu de données (parité RankMath PRO). */
    private function build_dataset_schema( $post, $data ) {
        $data = is_array( $data ) ? $data : array();
        $schema = array(
            '@context'    => 'https://schema.org',
            '@type'       => 'Dataset',
            '@id'         => get_permalink( $post ) . '#dataset',
            'name'        => $this->decode_schema_text( ! empty( $data['dataset_name'] ) ? $data['dataset_name'] : get_the_title( $post ) ),
            'description' => ! empty( $data['dataset_description'] ) ? $data['dataset_description'] : $this->get_best_description( $post ),
            'url'         => get_permalink( $post ),
        );
        if ( ! empty( $data['dataset_keywords'] ) ) $schema['keywords'] = array_values( array_filter( array_map( 'trim', explode( ',', $data['dataset_keywords'] ) ) ) );
        if ( ! empty( $data['dataset_license'] ) )  $schema['license'] = $data['dataset_license'];
        if ( ! empty( $data['dataset_creator'] ) )  $schema['creator'] = array( '@type' => 'Organization', 'name' => $data['dataset_creator'] );
        if ( ! empty( $data['dataset_temporal'] ) ) $schema['temporalCoverage'] = $data['dataset_temporal'];
        if ( ! empty( $data['dataset_spatial'] ) )  $schema['spatialCoverage'] = $data['dataset_spatial'];
        if ( ! empty( $data['dataset_download'] ) ) {
            $schema['distribution'] = array( array(
                '@type'          => 'DataDownload',
                'contentUrl'     => esc_url_raw( $data['dataset_download'] ),
                'encodingFormat' => ! empty( $data['dataset_format'] ) ? $data['dataset_format'] : 'text/csv',
            ) );
        }
        return $schema;
    }

    /** Movie — film. */
    private function build_movie_schema( $post, $data ) {
        $data = is_array( $data ) ? $data : array();
        $schema = array(
            '@context' => 'https://schema.org',
            '@type'    => 'Movie',
            '@id'      => get_permalink( $post ) . '#movie',
            'name'     => $this->decode_schema_text( ! empty( $data['movie_name'] ) ? $data['movie_name'] : get_the_title( $post ) ),
            'url'      => get_permalink( $post ),
        );
        $desc = ! empty( $data['movie_description'] ) ? $data['movie_description'] : $this->get_best_description( $post );
        if ( $desc ) $schema['description'] = $desc;
        if ( ! empty( $data['movie_image'] ) )        $schema['image'] = esc_url_raw( $data['movie_image'] );
        elseif ( has_post_thumbnail( $post->ID ) )    $schema['image'] = get_the_post_thumbnail_url( $post->ID, 'full' );
        if ( ! empty( $data['movie_director'] ) )     $schema['director'] = array( '@type' => 'Person', 'name' => $data['movie_director'] );
        if ( ! empty( $data['movie_date'] ) )         $schema['dateCreated'] = $data['movie_date'];
        if ( ! empty( $data['movie_duration'] ) )     $schema['duration'] = $this->iso8601_duration( $data['movie_duration'] );
        if ( ! empty( $data['movie_genre'] ) )        $schema['genre'] = array_values( array_filter( array_map( 'trim', explode( ',', $data['movie_genre'] ) ) ) );
        if ( ! empty( $data['movie_trailer'] ) )      $schema['trailer'] = array( '@type' => 'VideoObject', 'name' => $this->schema_title( $post ) . ' — bande-annonce', 'url' => esc_url_raw( $data['movie_trailer'] ) );
        if ( ! empty( $data['movie_actors'] ) ) {
            $schema['actor'] = array_values( array_map(
                function( $n ) { return array( '@type' => 'Person', 'name' => trim( $n ) ); },
                array_filter( array_map( 'trim', explode( ',', $data['movie_actors'] ) ) )
            ) );
        }
        if ( self::has_real_reviews( $data, 'movie' ) ) {
            $schema['aggregateRating'] = array(
                '@type' => 'AggregateRating', 'ratingValue' => (float) $data['movie_rating'], 'bestRating' => 5,
                'reviewCount' => (int) $data['movie_review_count'],
            );
        }
        return $schema;
    }

    /** Music — enregistrement musical (MusicRecording). */
    private function build_music_schema( $post, $data ) {
        $data = is_array( $data ) ? $data : array();
        $schema = array(
            '@context' => 'https://schema.org',
            '@type'    => 'MusicRecording',
            '@id'      => get_permalink( $post ) . '#music',
            'name'     => $this->decode_schema_text( ! empty( $data['music_name'] ) ? $data['music_name'] : get_the_title( $post ) ),
            'url'      => get_permalink( $post ),
        );
        if ( ! empty( $data['music_artist'] ) )   $schema['byArtist'] = array( '@type' => 'MusicGroup', 'name' => $data['music_artist'] );
        if ( ! empty( $data['music_album'] ) )    $schema['inAlbum']  = array( '@type' => 'MusicAlbum', 'name' => $data['music_album'] );
        if ( ! empty( $data['music_duration'] ) ) $schema['duration'] = $this->iso8601_duration( $data['music_duration'] );
        if ( ! empty( $data['music_genre'] ) )    $schema['genre'] = $data['music_genre'];
        if ( ! empty( $data['music_date'] ) )     $schema['datePublished'] = $data['music_date'];
        return $schema;
    }

    /** PodcastEpisode — épisode de podcast (parité RankMath PRO). */
    private function build_podcast_schema( $post, $data ) {
        $data = is_array( $data ) ? $data : array();
        $schema = array(
            '@context' => 'https://schema.org',
            '@type'    => 'PodcastEpisode',
            '@id'      => get_permalink( $post ) . '#podcast',
            'name'     => $this->decode_schema_text( ! empty( $data['podcast_name'] ) ? $data['podcast_name'] : get_the_title( $post ) ),
            'url'      => get_permalink( $post ),
        );
        $desc = ! empty( $data['podcast_description'] ) ? $data['podcast_description'] : $this->get_best_description( $post );
        if ( $desc ) $schema['description'] = $desc;
        if ( ! empty( $data['podcast_series'] ) )   $schema['partOfSeries']  = array( '@type' => 'PodcastSeries', 'name' => $data['podcast_series'] );
        if ( ! empty( $data['podcast_number'] ) )   $schema['episodeNumber'] = (int) $data['podcast_number'];
        if ( ! empty( $data['podcast_date'] ) )     $schema['datePublished'] = $data['podcast_date'];
        if ( ! empty( $data['podcast_duration'] ) ) $schema['timeRequired']  = $this->iso8601_duration( $data['podcast_duration'] );
        if ( ! empty( $data['podcast_audio'] ) )    $schema['associatedMedia'] = array( '@type' => 'MediaObject', 'contentUrl' => esc_url_raw( $data['podcast_audio'] ) );
        return $schema;
    }

    /** ClaimReview — fact-check (RankMath PRO « FactCheck »). Auteur = le site. */
    private function build_claimreview_schema( $post, $data ) {
        $data  = is_array( $data ) ? $data : array();
        $claim = $this->decode_schema_text( ! empty( $data['claim_reviewed'] ) ? $data['claim_reviewed'] : get_the_title( $post ) );
        $rating = array(
            '@type' => 'Rating',
            'ratingValue' => ! empty( $data['claim_rating'] ) ? (int) $data['claim_rating'] : 1,
            'bestRating'  => 5,
            'worstRating' => 1,
        );
        if ( ! empty( $data['claim_rating_name'] ) ) $rating['alternateName'] = $data['claim_rating_name'];
        $item = array( '@type' => 'Claim' );
        if ( ! empty( $data['claim_author'] ) ) $item['author']     = array( '@type' => 'Organization', 'name' => $data['claim_author'] );
        if ( ! empty( $data['claim_source'] ) ) $item['appearance'] = array( '@type' => 'CreativeWork', 'url' => esc_url_raw( $data['claim_source'] ) );
        return array(
            '@context'      => 'https://schema.org',
            '@type'         => 'ClaimReview',
            '@id'           => get_permalink( $post ) . '#claimreview',
            'url'           => get_permalink( $post ),
            'claimReviewed' => wp_strip_all_tags( $claim ),
            'author'        => array( '@type' => 'Organization', 'name' => $this->decode_schema_text( get_bloginfo( 'name' ) ), 'url' => home_url( '/' ) ), // v1.1.18 : entites decodees.
            'reviewRating'  => $rating,
            'itemReviewed'  => $item,
        );
    }

    /**
     * Helper : durée libre → ISO 8601. Accepte « 1h52 », « 1:52:00 », « 3:45 »,
     * « 3m45 », « 42 min », « 90 », « PT1H52M ». Renvoie '' si non parsable.
     */
    private function iso8601_duration( $raw ) {
        $raw = trim( (string) $raw );
        if ( $raw === '' ) return '';
        if ( stripos( $raw, 'PT' ) === 0 ) return strtoupper( preg_replace( '/\s+/', '', $raw ) );
        $h = 0; $m = 0; $s = 0;
        if ( strpos( $raw, ':' ) !== false ) {
            // 1:52:30 = h:m:s ; 3:45 = m:s
            $p = array_map( 'intval', explode( ':', $raw ) );
            if ( count( $p ) === 3 )     { list( $h, $m, $s ) = $p; }
            elseif ( count( $p ) === 2 ) { list( $m, $s ) = $p; }
        } else {
            if ( preg_match( '/(\d+)\s*(?:h|heures?|hours?)/i', $raw, $x ) ) $h = (int) $x[1];
            if ( preg_match( '/(\d+)\s*(?:min|minutes?)\b/i', $raw, $x ) )   $m = (int) $x[1];
            // « 1h52 » = heures + minutes nues ; « 3m45 » = minutes compactes + secondes nues.
            if ( $h && ! $m && preg_match( '/\dh\s*(\d{1,2})\b/i', $raw, $x ) )              $m = (int) $x[1];
            if ( ! $m && preg_match( '/(\d+)\s*m(?!in)(?:\s*(\d{1,2}))?\b/i', $raw, $x ) )   { $m = (int) $x[1]; if ( ! empty( $x[2] ) ) $s = (int) $x[2]; }
            if ( ! $h && ! $m && ! $s && ctype_digit( $raw ) )                              $m = (int) $raw; // nombre nu = minutes
        }
        $out = 'PT' . ( $h ? $h . 'H' : '' ) . ( $m ? $m . 'M' : '' ) . ( $s ? $s . 'S' : '' );
        return $out === 'PT' ? '' : $out;
    }

    /**
     * v4.1.85 — BUG entités JSON-LD : get_the_title() traverse les filtres
     * `the_title` (wptexturize/convert_chars) qui encodent « & » en &#038; et
     * « - » en &#8211;. Ces entités littérales polluaient headline/name du
     * JSON-LD → un consommateur du JSON brut (Google, LLM/GEO) lit un nom
     * corrompu, là où le BreadcrumbList (post_title brut) et les Q/R FAQ
     * (html_entity_decode déjà utilisé plus haut) sont propres. On décode
     * systématiquement avant de poser le titre dans le graphe. Le rendu final
     * ré-échappe via wp_json_encode( …, JSON_HEX_TAG|AMP|APOS|QUOT ) → aucun
     * risque de sortie du bloc de script.
     *
     * @param WP_Post|int|null $post
     * @return string Titre décodé prêt pour le JSON-LD.
     */
    private function schema_title( $post ) {
        return $this->decode_schema_text( get_the_title( $post ) );
    }

    /**
     * v4.1.85 — décode les entités HTML d'une valeur texte destinée au JSON-LD
     * (name/headline/title issus de get_the_title OU d'une meta utilisateur).
     * Même motif que les Q/R FAQ (ENT_QUOTES, UTF-8).
     *
     * @param string $text
     * @return string
     */
    private function decode_schema_text( $text ) {
        return html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' );
    }

    /**
     * v4.1.85 — BUG perf (chemin wp_head, prio 5) : ne PLUS appeler
     * get_the_excerpt() pour la description des schémas. Quand l'extrait manuel
     * est vide, get_the_excerpt() déclenche wp_trim_excerpt() qui rejoue TOUT le
     * filtre `the_content` (rendu builder Elementor, autoembed, filtres tiers…)
     * une 2e fois par vue non cachée.
     *
     * Source de remplacement : l'extrait manuel brut s'il existe, sinon un extrait
     * dérivé du post_content brut (strip_shortcodes + strip_tags + trim), EXACTEMENT
     * comme les fallbacks voisins déjà en place (:1896/:2310/:4618). On n'utilise
     * PAS HTS_Content_Extractor ici : il rend le template single du thème et ramène
     * du chrome (« Écrit par… », « Plus de publications… » = BUG-4) → ce serait une
     * régression de la description. Sur un post_content vide (site builder), on
     * renvoie '' et le chemin appelant retombe sur SON fallback existant
     * (HTS_Content_Extractor, déjà invoqué pour wordCount et mis en cache) : le
     * comportement final est donc identique à get_the_excerpt(), sans la 2e passe
     * the_content.
     *
     * @param WP_Post|int|null $post
     * @return string
     */
    private function get_schema_excerpt( $post ) {
        if ( ! ( $post instanceof WP_Post ) ) {
            $post = get_post( $post );
        }
        if ( ! $post ) {
            return '';
        }
        if ( '' !== trim( (string) $post->post_excerpt ) ) {
            return $post->post_excerpt;
        }
        // v1.1.24 : respecte la page reservee aux membres : seul un extrait saisi est repris.
        if ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $post ) ) {
            return '';
        }
        $texte = strip_shortcodes( (string) $post->post_content );
        // v1.1.24 : codes courts d'un constructeur absent ou non rendu ([vc_row]...) : WordPress
        // ne retire que les codes enregistres ; plus aucun crochet de code court ici.
        if ( false !== strpos( $texte, '[' ) ) {
            $texte = (string) preg_replace( '/\[\/?[a-z][a-z0-9_-]*(?:\s[^\]]*)?\]/i', ' ', $texte );
        }
        return wp_trim_words( wp_strip_all_tags( $texte ), 30, '…' );
    }

    /**
     * v1.1.24 : le texte d'ou le balisage tire questions-reponses, etapes, listes et
     * description automatique. Vide pour un contenu reserve aux membres : le balisage
     * part dans le code de la page que tout visiteur recoit.
     *
     * @param  WP_Post $post Contenu.
     * @return string
     */
    private static function contenu_pour_balisage( $post ) {
        if ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $post ) ) {
            return '';
        }
        return (string) HTSFree_Content_Extractor::get_content( $post->ID );
    }

    /**
     * v1.1.24 : date de fin du prix : la fin de la promotion posee dans WooCommerce, si le
     * produit est en promotion et que cette date est a venir. Sinon ''.
     *
     * @param  WP_Post|int $post Produit.
     * @return string Date Y-m-d ou ''.
     */
    private function prix_valide_jusqu_au( $post ) {
        $id = is_object( $post ) ? (int) $post->ID : (int) $post;
        if ( $id <= 0 || ! function_exists( 'wc_get_product' ) ) {
            return '';
        }
        $produit = wc_get_product( $id );
        if ( ! $produit || ! method_exists( $produit, 'is_on_sale' ) || ! $produit->is_on_sale() ) {
            return '';
        }
        $fin = method_exists( $produit, 'get_date_on_sale_to' ) ? $produit->get_date_on_sale_to() : null;
        if ( ! $fin || ! method_exists( $fin, 'getTimestamp' ) || (int) $fin->getTimestamp() < time() ) {
            return '';
        }
        return gmdate( 'Y-m-d', (int) $fin->getTimestamp() );
    }

    /**
     * v1.1.24 : etat du produit pour itemCondition : attribut du produit nomme « etat » ou
     * « condition ». Rien de connu : '' (l'etat n'est pas dit plutot qu'invente).
     *
     * @param  WP_Post|int $post Produit.
     * @return string NewCondition, UsedCondition, RefurbishedCondition, DamagedCondition ou ''.
     */
    private function etat_du_produit( $post ) {
        $id = is_object( $post ) ? (int) $post->ID : (int) $post;
        if ( $id <= 0 || ! function_exists( 'wc_get_product' ) ) {
            return '';
        }
        $produit = wc_get_product( $id );
        if ( ! $produit || ! method_exists( $produit, 'get_attributes' ) ) {
            return '';
        }
        foreach ( (array) $produit->get_attributes() as $cle => $attr ) {
            $nom = strtolower( remove_accents( str_replace( 'pa_', '', (string) $cle ) ) );
            if ( ! in_array( $nom, array( 'etat', 'condition', 'etat-du-produit', 'etat_du_produit' ), true ) ) {
                continue;
            }
            $valeur = strtolower( remove_accents( (string) $produit->get_attribute( $cle ) ) );
            if ( preg_match( '/reconditionn|refurbish|remis a neuf/', $valeur ) ) {
                return 'RefurbishedCondition';
            }
            if ( preg_match( '/occasion|used|seconde main|deja porte/', $valeur ) ) {
                return 'UsedCondition';
            }
            if ( preg_match( '/abim|endommag|damag|defectu/', $valeur ) ) {
                return 'DamagedCondition';
            }
            if ( preg_match( '/\bneu[fv]|\bnew\b/', $valeur ) ) {
                return 'NewCondition';
            }
        }
        return '';
    }

    /**
     * Helper: get best description for a post (HTS meta → excerpt → content).
     */
    private function get_best_description( $post ) {
        $desc = get_post_meta( $post->ID, '_hts_meta_description', true );
        if ( ! $desc ) $desc = $this->get_schema_excerpt( $post );
        if ( ! $desc ) $desc = wp_trim_words( htsfree_html_to_text( self::contenu_pour_balisage( $post ) ), 30, '…' ); // v1.1.18 : sans mots colles ; v1.1.24 : rien d'un contenu reserve.
        return $desc ?: '';
    }

    /* ═══════════════════════════════════════════════════════════════
     *  AJAX — Preview
     * ═══════════════════════════════════════════════════════════════ */

    public function ajax_preview() {
        check_ajax_referer( 'htsfree_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();
        $post = get_post( absint( $_POST['post_id'] ?? 0 ) );
        if ( ! $post ) wp_send_json_error( array( 'message' => __( 'Post not found.', 'hack-the-seo' ) ) );

        $content  = HTSFree_Content_Extractor::get_content( $post->ID );
        $detected = array();

        // Schema manual type
        $manual_type = get_post_meta( $post->ID, self::META_TYPE, true ) ?: 'auto';
        if ( $manual_type !== 'auto' && isset( self::PRO_TYPES[ $manual_type ] ) ) {
            $info = self::PRO_TYPES[ $manual_type ];
            /* translators: %s: schema @type token, e.g. Product. */
            $detected[] = array( 'type' => $manual_type, 'count' => 1, 'detail' => trim( $info['icon'] . ' ' . __( 'Manual schema', 'hack-the-seo' ) ), 'impact' => sprintf( __( 'Rich snippet %s', 'hack-the-seo' ), $manual_type ), 'source' => 'manual' );
        }

        $detected[] = array( 'type' => 'Article', 'count' => 1, 'detail' => __( 'Full Article schema (author, dates, image, publisher)', 'hack-the-seo' ), 'impact' => __( 'Rich snippet + Knowledge Graph', 'hack-the-seo' ), 'source' => 'auto' );
        $faq = $this->detect_faq( $content );
        /* translators: %d: number of questions detected. */
        if ( ! empty( $faq ) ) $detected[] = array( 'type' => 'FAQPage', 'count' => count( $faq ), 'detail' => sprintf( _n( '%d question', '%d questions', count( $faq ), 'hack-the-seo' ), count( $faq ) ), 'impact' => __( 'FAQ rich snippet + AI citations', 'hack-the-seo' ) );
        $howto = $this->detect_howto( $content, $post );
        /* translators: %d: number of steps detected. */
        if ( ! empty( $howto ) ) $detected[] = array( 'type' => 'HowTo', 'count' => count( $howto ), 'detail' => sprintf( _n( '%d step', '%d steps', count( $howto ), 'hack-the-seo' ), count( $howto ) ), 'impact' => __( 'HowTo rich snippet', 'hack-the-seo' ) );
        $videos = $this->detect_videos( $content );
        /* translators: %d: number of videos detected. */
        if ( ! empty( $videos ) ) $detected[] = array( 'type' => 'VideoObject', 'count' => count( $videos ), 'detail' => sprintf( _n( '%d video', '%d videos', count( $videos ), 'hack-the-seo' ), count( $videos ) ), 'impact' => __( 'Video thumbnail in SERP', 'hack-the-seo' ) );
        $items = $this->detect_itemlist( $content, $post );
        /* translators: %d: number of list items detected. */
        if ( ! empty( $items ) ) $detected[] = array( 'type' => 'ItemList', 'count' => count( $items ), 'detail' => sprintf( _n( '%d item', '%d items', count( $items ), 'hack-the-seo' ), count( $items ) ), 'impact' => __( 'Google carousel', 'hack-the-seo' ) );
        $detected[] = array( 'type' => 'Speakable', 'count' => 1, 'detail' => __( 'Voice + AI', 'hack-the-seo' ), 'impact' => 'Google Assistant + ChatGPT/Perplexity' );

        wp_send_json_success( array( 'post_title' => $post->post_title, 'schemas' => $detected, 'total' => count( $detected ) ) );
    }

    /* ═══════════════════════════════════════════════════════════════
     *  PUBLIC API
     * ═══════════════════════════════════════════════════════════════ */

    /**
     * Diagnostic: verify hooks are registered and module is active.
     * Called by Health Check to provide precise error messages.
     */
    public function get_diagnostic() {
        $mod = get_option( 'htsfree_module_schema', '1' );
        $hooks_global = has_action( 'wp_head', array( $this, 'inject_global_schemas' ) );
        $hooks_page   = has_action( 'wp_head', array( $this, 'inject_page_schemas' ) );

        return array(
            'module_option_raw'  => $mod,
            'module_option_type' => gettype( $mod ),
            'module_active'      => ( $mod !== '0' && $mod !== 0 && $mod !== false ),
            'hook_global'        => $hooks_global !== false ? (int) $hooks_global : false,
            'hook_page'          => $hooks_page !== false   ? (int) $hooks_page   : false,
            'hooks_registered'   => ( $hooks_global !== false && $hooks_page !== false ),
        );
    }

    public function get_detected_schemas( $post_id ) {
        return get_post_meta( $post_id, '_hts_schemas_detected', true ) ?: array();
    }

    public function get_schema_stats() {
        $posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 50, 'meta_key' => '_hts_schemas_count', 'orderby' => 'meta_value_num', 'order' => 'DESC' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded admin stats query (50 posts) ordering by the plugin's own _hts_schemas_count meta; the meta_key is required to sort by schema count.
        $stats = array( 'total_posts' => 0, 'article_count' => 0, 'faq_count' => 0, 'howto_count' => 0, 'video_count' => 0, 'itemlist_count' => 0, 'posts' => array() );
        foreach ( $posts as $p ) {
            $d = get_post_meta( $p->ID, '_hts_schemas_detected', true ) ?: array();
            $c = (int) get_post_meta( $p->ID, '_hts_schemas_count', true );
            if ( $c > 0 ) $stats['total_posts']++;
            if ( in_array( 'Article', $d ) ) $stats['article_count']++;
            if ( in_array( 'FAQPage', $d ) ) $stats['faq_count']++;
            if ( in_array( 'HowTo', $d ) ) $stats['howto_count']++;
            if ( in_array( 'VideoObject', $d ) ) $stats['video_count']++;
            if ( in_array( 'ItemList', $d ) ) $stats['itemlist_count']++;
            $stats['posts'][] = array( 'id' => $p->ID, 'title' => $p->post_title, 'schemas' => $d, 'count' => $c, 'edit_url' => get_edit_post_link( $p->ID, 'raw' ) );
        }
        return $stats;
    }
}

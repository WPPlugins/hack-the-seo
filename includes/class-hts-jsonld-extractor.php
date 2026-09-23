<?php
defined( 'ABSPATH' ) || exit;
/**
 * HTS JSON-LD Extractor — Parse le HTML d'une page pour extraire les blocs JSON-LD
 * et en déduire les structures LocalBusiness / Organization / FAQPage / Offer / AggregateRating
 * réutilisables par HTS.
 *
 * Utilisé par la migration concurrent (v3.33.0) : si le concurrent n'expose pas d'options
 * propres pour LocalBusiness/Organization (cas fréquent — schéma injecté par le thème,
 * Elementor, ou un plugin third-party comme Trustindex), on parse le rendu HTML
 * existant AVANT désactivation pour pré-remplir les réglages HTS et garantir
 * « zéro perte de schema » à la désactivation.
 *
 * Règle d'or réseau (CLAUDE.md) : ce helper ne doit JAMAIS être appelé depuis le code
 * de rendu admin. Il vit uniquement dans des handlers AJAX (action user explicite).
 *
 * @package    Hack_The_SEO_Light
 * @since      3.33.0
 */

class HTSFree_JSONLD_Extractor {

    /**
     * Récupère le HTML d'une URL DU SITE LUI-MÊME (timeout court).
     * Réutilise wp_remote_get (n'est appelé que depuis un AJAX user-triggered).
     *
     * Périmètre volontairement fermé au LOOPBACK : les deux appelants passent
     * déjà une URL du site — get_permalink() (class-hts-schema-markup.php) et
     * home_url() (class-hts-migration-wizard.php). Sans la garde ci-dessous la
     * signature accepterait n'importe quelle URL : un lecteur — reviewer
     * wordpress.org compris — y lirait un fetcher d'URL arbitraire, et le
     * readme (« aucune requête sortante hors IndexNow ») ne serait plus
     * démontrable par simple lecture. La garde rend la promesse vérifiable.
     *
     * @param string $url URL à fetch. DOIT être sur l'hôte du site.
     * @return string|null HTML body, ou null en cas d'échec ou d'hôte étranger.
     */
    public static function fetch_html( $url ) {
        if ( empty( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
            return null;
        }

        // Assert same-host. On compare les HÔTES seuls : le schéma (http/https)
        // et le port peuvent légitimement différer entre home_url() et une
        // permalink (proxy, TLS terminé en amont, dev local sur port).
        $hts_target_host = wp_parse_url( $url, PHP_URL_HOST );
        $hts_home_host   = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
        if ( empty( $hts_target_host ) || empty( $hts_home_host )
            || 0 !== strcasecmp( $hts_target_host, $hts_home_host ) ) {
            return null;
        }

        /*
         * v1.1.18 : les redirections sont suivies A LA MAIN (3 au plus), chacune controlee :
         * la garde « meme hote » ne portait que sur la premiere adresse, et un accueil qui
         * redirige vers un autre domaine emmenait la requete ailleurs.
         */
        $sauts = 0;
        while ( true ) {
            $res = wp_remote_get( $url, array(
                'timeout'     => 5,
                'redirection' => 0,
                'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtre du COEUR de WordPress (wp-includes/class-wp-http.php) : on l'applique pour ne pas exiger un certificat valide sur une boucle locale.
                'headers'     => array( 'Accept' => 'text/html' ),
                'user-agent'  => 'Hack The SEO/JSON-LD-Extractor',
            ) );
            if ( is_wp_error( $res ) ) {
                return null;
            }
            $code_saut = (int) wp_remote_retrieve_response_code( $res );
            if ( ! in_array( $code_saut, array( 301, 302, 303, 307, 308 ), true ) || $sauts >= 3 ) {
                break;
            }
            $suivante = (string) wp_remote_retrieve_header( $res, 'location' );
            if ( '' === $suivante ) {
                return null;
            }
            $url   = WP_Http::make_absolute_url( $suivante, $url );
            $hote  = wp_parse_url( $url, PHP_URL_HOST );
            if ( empty( $hote ) || 0 !== strcasecmp( $hote, $hts_home_host ) ) {
                return null;
            }
            $sauts++;
        }
        $code = (int) wp_remote_retrieve_response_code( $res );
        if ( $code < 200 || $code >= 300 ) {
            return null;
        }
        $body = (string) wp_remote_retrieve_body( $res );
        return $body !== '' ? $body : null;
    }

    /**
     * Extrait tous les blocs JSON-LD du HTML.
     * Robuste : prend en compte les types/format variations + tableaux @graph.
     *
     * @param string $html HTML source.
     * @return array Liste des objets décodés (chaque élément = array décodé).
     */
    public static function extract_blocks( $html ) {
        $blocks = array();
        if ( empty( $html ) || stripos( $html, 'application/ld+json' ) === false ) {
            return $blocks;
        }
        // Capture chaque bloc JSON-LD (balise de script de type application/ld+json).
        if ( ! preg_match_all( '#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m ) ) {
            return $blocks;
        }
        foreach ( $m[1] as $raw ) {
            $clean = trim( $raw );
            if ( $clean === '' ) continue;
            // Décode "best-effort" : si le bloc contient un BOM ou commentaires, on tente d'isoler le JSON.
            $clean = preg_replace( '/^\xEF\xBB\xBF/', '', $clean );
            $clean = preg_replace( '#<!--.*?-->#s', '', $clean );
            $decoded = json_decode( $clean, true );
            if ( ! is_array( $decoded ) ) continue;

            // Si @graph : on aplatit
            if ( isset( $decoded['@graph'] ) && is_array( $decoded['@graph'] ) ) {
                foreach ( $decoded['@graph'] as $node ) {
                    if ( is_array( $node ) ) $blocks[] = $node;
                }
            } elseif ( isset( $decoded[0] ) && is_array( $decoded[0] ) ) {
                // Array de blocs (rare mais possible)
                foreach ( $decoded as $node ) {
                    if ( is_array( $node ) ) $blocks[] = $node;
                }
            } else {
                $blocks[] = $decoded;
            }
        }
        return $blocks;
    }

    /**
     * Trouve le premier bloc dont @type matche $type (ou est inclus dans une liste @type array).
     * Gère les sous-types : 'LocalBusiness' matche 'CoworkingSpace' / 'Restaurant' / etc.
     * via la liste donnée.
     *
     * @param array $blocks Blocs JSON-LD décodés.
     * @param string|array $types Type ou liste de types acceptés (ex: 'LocalBusiness' ou ['LocalBusiness','CoworkingSpace']).
     * @return array|null Le premier bloc matché, ou null.
     */
    public static function find_by_type( $blocks, $types ) {
        $accept = is_array( $types ) ? $types : array( $types );
        foreach ( $blocks as $b ) {
            if ( ! isset( $b['@type'] ) ) continue;
            $btypes = is_array( $b['@type'] ) ? $b['@type'] : array( $b['@type'] );
            foreach ( $btypes as $t ) {
                if ( in_array( $t, $accept, true ) ) {
                    return $b;
                }
            }
        }
        return null;
    }

    /**
     * Liste exhaustive des sous-types LocalBusiness reconnus (alignée sur HTSFree_Schema_Markup::LOCAL_SUBTYPES).
     * @return string[]
     */
    public static function local_business_subtypes() {
        // v1.1.18 (report du payant SCH-12) : union avec les sous-types du module Schema.
        // Les deux listes avaient derive : un « Attorney » code en dur n'etait pas reconnu
        // ici, et le site recevait un second LocalBusiness.
        $schema = ( class_exists( 'HTSFree_Schema_Markup' ) && defined( 'HTSFree_Schema_Markup::LOCAL_SUBTYPES' ) )
            ? array_keys( (array) constant( 'HTSFree_Schema_Markup::LOCAL_SUBTYPES' ) )
            : array();
        return array_values( array_unique( array_merge( self::sous_types_connus(), $schema ) ) );
    }

    /**
     * v1.1.18 : la liste historique, completee par local_business_subtypes().
     *
     * @return string[]
     */
    private static function sous_types_connus() {
        return array(
            'LocalBusiness', 'Store', 'Restaurant', 'CafeOrCoffeeShop', 'BarOrPub',
            'FastFoodRestaurant', 'Bakery', 'Hotel', 'BedAndBreakfast', 'CoworkingSpace',
            'HealthAndBeautyBusiness', 'BeautySalon', 'HairSalon', 'NailSalon', 'DaySpa',
            'MedicalClinic', 'Dentist', 'Physician', 'Optician', 'AutomotiveBusiness',
            'CarRepair', 'GasStation', 'AutoRental', 'ProfessionalService', 'LegalService',
            'AccountingService', 'RealEstateAgent', 'TravelAgency', 'EmploymentAgency',
            'FinancialService', 'BankOrCreditUnion', 'InsuranceAgency', 'EntertainmentBusiness',
            'NightClub', 'MovieTheater', 'TouristAttraction', 'SportsActivityLocation', 'GymOrFitnessCenter',
            'StadiumOrArena', 'EducationalOrganization', 'CollegeOrUniversity', 'School',
            'ChildCare', 'ArtGallery', 'Museum', 'Library', 'Church', 'PlaceOfWorship',
            'ShoppingCenter', 'ConvenienceStore', 'ClothingStore', 'ElectronicsStore',
            'GroceryStore', 'JewelryStore', 'ShoeStore', 'SportingGoodsStore', 'ToyStore',
            'HomeAndConstructionBusiness', 'Plumber', 'Electrician', 'Locksmith', 'MovingCompany',
            'HousePainter', 'GeneralContractor', 'Roofing', 'HVACBusiness',
        );
    }

    /**
     * Mappe un bloc LocalBusiness JSON-LD vers la structure d'option HTS `hts_schema_local_business`.
     * Retourne null si le bloc ne contient pas assez d'infos (name minimum).
     *
     * @param array $block Bloc JSON-LD type LocalBusiness ou sous-type.
     * @return array|null { name, address, city, postal_code, country, phone, email, url, lat, lng,
     *                     price_range, opening_hours, subtype }
     */
    public static function map_local_business( $block ) {
        if ( ! is_array( $block ) || empty( $block['name'] ) ) return null;

        $out = array(
            'name'         => self::str( $block['name'] ?? '' ),
            'address'      => '',
            'city'         => '',
            'postal_code'  => '',
            'country'      => '',
            'phone'        => self::str( $block['telephone'] ?? '' ),
            'email'        => self::email( $block['email'] ?? '' ),
            'url'          => self::str( $block['url'] ?? '' ),
            'lat'          => '',
            'lng'          => '',
            'price_range'  => self::str( $block['priceRange'] ?? '' ),
            'opening_hours'=> '',
            'subtype'      => '',
            'logo'         => '',
            'sameAs'       => array(),
            'aggregateRating' => null,
        );

        // Sous-type (CoworkingSpace, Restaurant…) — préférer un sous-type SPÉCIFIQUE
        // (ex. "CoworkingSpace") sur le générique "LocalBusiness" quand le @type contient les deux.
        if ( isset( $block['@type'] ) ) {
            $types = is_array( $block['@type'] ) ? $block['@type'] : array( $block['@type'] );
            $valid = self::local_business_subtypes();
            $specific = '';
            $generic  = '';
            foreach ( $types as $t ) {
                if ( ! in_array( $t, $valid, true ) ) continue;
                if ( $t === 'LocalBusiness' ) {
                    $generic = 'LocalBusiness';
                } elseif ( $specific === '' ) {
                    $specific = $t;
                }
            }
            $out['subtype'] = $specific !== '' ? $specific : ( $generic !== '' ? $generic : 'LocalBusiness' );
        }

        // Address (objet ou string)
        if ( isset( $block['address'] ) ) {
            $addr = $block['address'];
            if ( is_string( $addr ) ) {
                $out['address'] = self::str( $addr );
            } elseif ( is_array( $addr ) ) {
                $out['address']     = self::str( $addr['streetAddress']    ?? '' );
                $out['city']        = self::str( $addr['addressLocality']  ?? '' );
                $out['postal_code'] = self::str( $addr['postalCode']       ?? '' );
                $out['country']     = self::str( $addr['addressCountry']   ?? '' );
                // addressCountry peut être un objet { @type: Country, name: 'FR' }
                if ( is_array( $addr['addressCountry'] ?? null ) ) {
                    $out['country'] = self::str( $addr['addressCountry']['name'] ?? '' );
                }
            }
        }

        // Geo
        if ( isset( $block['geo'] ) && is_array( $block['geo'] ) ) {
            $out['lat'] = self::str( $block['geo']['latitude']  ?? '' );
            $out['lng'] = self::str( $block['geo']['longitude'] ?? '' );
        }

        // openingHoursSpecification → format compact HTS "Mo-Fr 09:00-18:00, Sa 09:00-12:00"
        if ( isset( $block['openingHoursSpecification'] ) && is_array( $block['openingHoursSpecification'] ) ) {
            $out['opening_hours'] = self::map_opening_hours( $block['openingHoursSpecification'] );
        } elseif ( isset( $block['openingHours'] ) ) {
            // Format string déjà compact (rare)
            $out['opening_hours'] = is_array( $block['openingHours'] )
                ? implode( ', ', array_map( 'strval', $block['openingHours'] ) )
                : self::str( $block['openingHours'] );
        }

        // Logo
        if ( isset( $block['logo'] ) ) {
            if ( is_string( $block['logo'] ) ) {
                $out['logo'] = esc_url_raw( $block['logo'] );
            } elseif ( is_array( $block['logo'] ) && ! empty( $block['logo']['url'] ) ) {
                $out['logo'] = esc_url_raw( $block['logo']['url'] );
            }
        }

        // sameAs
        if ( isset( $block['sameAs'] ) ) {
            $sa = is_array( $block['sameAs'] ) ? $block['sameAs'] : array( $block['sameAs'] );
            $out['sameAs'] = array_values( array_filter( array_map( 'esc_url_raw', $sa ) ) );
        }

        // AggregateRating
        if ( isset( $block['aggregateRating'] ) && is_array( $block['aggregateRating'] ) ) {
            $ar = $block['aggregateRating'];
            $rv = $ar['ratingValue'] ?? null;
            $rc = $ar['reviewCount'] ?? ( $ar['ratingCount'] ?? null );
            if ( $rv && $rc ) {
                $out['aggregateRating'] = array(
                    'rating_value' => (string) $rv,
                    'review_count' => (int) $rc,
                );
            }
        }

        return $out;
    }

    /**
     * Mappe un bloc Organization JSON-LD vers la structure simple HTS.
     *
     * @param array $block
     * @return array|null { name, logo, sameAs, founding_date, num_employees, slogan }
     */
    public static function map_organization( $block ) {
        if ( ! is_array( $block ) || empty( $block['name'] ) ) return null;
        $out = array(
            'name'           => self::str( $block['name'] ),
            'logo'           => '',
            'sameAs'         => array(),
            'founding_date'  => self::str( $block['foundingDate']  ?? '' ),
            'num_employees'  => 0,
            'slogan'         => self::str( $block['slogan']        ?? '' ),
        );
        if ( isset( $block['logo'] ) ) {
            if ( is_string( $block['logo'] ) ) {
                $out['logo'] = esc_url_raw( $block['logo'] );
            } elseif ( is_array( $block['logo'] ) && ! empty( $block['logo']['url'] ) ) {
                $out['logo'] = esc_url_raw( $block['logo']['url'] );
            }
        }
        if ( isset( $block['sameAs'] ) ) {
            $sa = is_array( $block['sameAs'] ) ? $block['sameAs'] : array( $block['sameAs'] );
            $out['sameAs'] = array_values( array_filter( array_map( 'esc_url_raw', $sa ) ) );
        }
        if ( isset( $block['numberOfEmployees'] ) ) {
            $ne = $block['numberOfEmployees'];
            if ( is_numeric( $ne ) ) {
                $out['num_employees'] = (int) $ne;
            } elseif ( is_array( $ne ) && isset( $ne['value'] ) ) {
                $out['num_employees'] = (int) $ne['value'];
            }
        }
        return $out;
    }

    /**
     * Compte les blocs FAQPage présents (utile pour décider d'activer le toggle auto-FAQ).
     *
     * @param array $blocks
     * @return int Nombre de FAQPage trouvés.
     */
    public static function count_faqpage( $blocks ) {
        $n = 0;
        foreach ( $blocks as $b ) {
            if ( ! isset( $b['@type'] ) ) continue;
            $types = is_array( $b['@type'] ) ? $b['@type'] : array( $b['@type'] );
            if ( in_array( 'FAQPage', $types, true ) ) $n++;
        }
        return $n;
    }

    /**
     * Mappe les openingHoursSpecification JSON-LD vers la string compact HTS.
     * Ex: [ {dayOfWeek:[Mo,Tu,..Fr],opens:"09:00",closes:"18:00"}, … ]
     *   → "Mo-Fr 09:00-18:00, Sa 09:00-12:00"
     *
     * @param array $list
     * @return string
     */
    private static function map_opening_hours( $list ) {
        $day_map = array(
            'Monday' => 'Mo', 'Tuesday' => 'Tu', 'Wednesday' => 'We', 'Thursday' => 'Th',
            'Friday' => 'Fr', 'Saturday' => 'Sa', 'Sunday' => 'Su',
            'Mo' => 'Mo', 'Tu' => 'Tu', 'We' => 'We', 'Th' => 'Th',
            'Fr' => 'Fr', 'Sa' => 'Sa', 'Su' => 'Su',
        );
        $parts = array();
        foreach ( $list as $spec ) {
            if ( ! is_array( $spec ) ) continue;
            $dow = $spec['dayOfWeek'] ?? array();
            if ( ! is_array( $dow ) ) $dow = array( $dow );
            $codes = array();
            foreach ( $dow as $d ) {
                // d peut être "http://schema.org/Monday" ou "Monday" ou "Mo"
                $name = is_string( $d ) ? trim( $d ) : '';
                if ( strpos( $name, '/' ) !== false ) {
                    $name = substr( $name, strrpos( $name, '/' ) + 1 );
                }
                $code = $day_map[ $name ] ?? '';
                if ( $code ) $codes[] = $code;
            }
            if ( empty( $codes ) ) continue;
            $opens  = self::str( $spec['opens']  ?? '' );
            $closes = self::str( $spec['closes'] ?? '' );
            if ( ! $opens || ! $closes ) continue;
            $range = self::compact_day_range( $codes ) . ' ' . $opens . '-' . $closes;
            $parts[] = $range;
        }
        return implode( ', ', $parts );
    }

    /**
     * Compacte une liste de jours consécutifs en range "Mo-Fr".
     * Si non-consécutifs : "Mo,We,Fr".
     *
     * @param string[] $codes
     * @return string
     */
    private static function compact_day_range( $codes ) {
        $order = array( 'Mo' => 1, 'Tu' => 2, 'We' => 3, 'Th' => 4, 'Fr' => 5, 'Sa' => 6, 'Su' => 7 );
        $codes = array_values( array_unique( $codes ) );
        usort( $codes, function( $a, $b ) use ( $order ) {
            return ( $order[ $a ] ?? 99 ) - ( $order[ $b ] ?? 99 );
        } );
        if ( count( $codes ) === 1 ) return $codes[0];
        // Vérifie consécutifs
        $consecutive = true;
        for ( $i = 1; $i < count( $codes ); $i++ ) {
            if ( ( $order[ $codes[ $i ] ] ?? 0 ) - ( $order[ $codes[ $i - 1 ] ] ?? 0 ) !== 1 ) {
                $consecutive = false;
                break;
            }
        }
        if ( $consecutive ) {
            return $codes[0] . '-' . $codes[ count( $codes ) - 1 ];
        }
        return implode( ',', $codes );
    }

    /** Utility : safe string cast + sanitize. */
    private static function str( $v ) {
        if ( is_array( $v ) || is_object( $v ) ) return '';
        return trim( (string) $v );
    }

    /** Utility : sanitize email. */
    private static function email( $v ) {
        $s = self::str( $v );
        // schema.org peut avoir "mailto:foo@bar"
        if ( stripos( $s, 'mailto:' ) === 0 ) $s = substr( $s, 7 );
        return is_email( $s ) ? $s : '';
    }
}

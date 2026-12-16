<?php
/**
 * Hack The SEO — mot-cle honnete, donnees Search Console importees, titres a revoir.
 *
 * v1.1.24. Trois services, 100 % locaux (aucune requete sortante) :
 *
 * 1. resolve_keyword() : le mot-cle principal d'une page ET sa provenance. Avant, faute de
 *    mot-cle declare, le score fabriquait un « mot-cle » avec les premiers mots du titre, puis
 *    verifiait qu'il etait... dans le titre (toujours vrai). Desormais : mot-cle declare (Hack
 *    The SEO, Rank Math, Yoast, SEOPress), sinon requete principale importee de la Search
 *    Console, sinon AUCUN mot-cle. Une expression du titre confirmee par le contenu est donnee a
 *    titre d'indice seulement : aucun controle ne se fonde dessus.
 *
 * 2. Import d'un export de la Search Console (le fichier ZIP ou CSV que Google donne dans
 *    Performances > Exporter), envoye par l'administrateur lui-meme. Le fichier est lu puis
 *    oublie ; seuls les chiffres par page restent, dans la meta _htsfree_sc. Le plugin ne se
 *    connecte jamais a Google.
 *
 * 3. review_list() : les pages dont le titre ou la description merite d'etre retravaille,
 *    classees par gain possible. Marche sans donnees Google (longueurs, doublons, mot-cle) et
 *    devient plus precis avec (pages vues dans Google mais peu cliquees, requete principale
 *    absente du titre).
 *
 * @package HackTheSEO
 */

defined( 'ABSPATH' ) || exit;

class HTSFree_Search_Data {

	/** Meta par page : chiffres Search Console importes. */
	const META = '_htsfree_sc';

	/** Option (non chargee d'office) : resume du dernier import. */
	const OPTION = 'htsfree_sc_import';

	/** Cache de la liste « titres a revoir ». */
	const CACHE = 'htsfree_titles_review';

	/** Taille maximale du fichier envoye (octets). */
	const MAX_BYTES = 8388608;

	/** Lignes lues au plus, tous fichiers confondus. */
	const MAX_ROWS = 60000;

	/** Seuil d'impressions pour qu'une requete devienne un mot-cle. */
	const KW_MIN_IMPRESSIONS = 10;

	/** Sources de mot-cle jugees fiables (un controle peut se fonder dessus). */
	const RELIABLE = array( 'hts', 'api', 'rank_math', 'yoast', 'seopress', 'search_console' );

	/**
	 * Accroches (administration seulement).
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_htsfree_sc_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_htsfree_sc_forget', array( __CLASS__, 'handle_forget' ) );
		add_action( 'save_post', array( __CLASS__, 'flush_cache' ) );
		add_action( 'deleted_post', array( __CLASS__, 'flush_cache' ) );
	}

	/**
	 * Vide le cache de la liste.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		delete_transient( self::CACHE );
	}

	/* ═══════════════════════════════════════════════════════════════
	 *  1. MOT-CLE PRINCIPAL
	 * ═══════════════════════════════════════════════════════════════ */

	/**
	 * Mot-cle principal et provenance.
	 *
	 * @param int         $post_id Page.
	 * @param string|null $content Texte brut deja extrait (sinon extrait a la demande pour l'indice).
	 * @return array { keyword: string, source: string, reliable: bool, label: string }
	 */
	public static function resolve_keyword( $post_id, $content = null ) {
		$post_id  = (int) $post_id;
		$declared = array(
			'_hts_focus_keyword'           => 'hts',
			'_hts_api_keyword'             => 'api',
			'rank_math_focus_keyword'      => 'rank_math',
			'_yoast_wpseo_focuskw'         => 'yoast',
			'_seopress_analysis_target_kw' => 'seopress',
		);
		foreach ( $declared as $key => $source ) {
			$kw = self::clean( get_post_meta( $post_id, $key, true ) );
			// Rank Math et SEOPress rangent plusieurs mots-cles separes par des virgules : le premier est le principal.
			if ( in_array( $source, array( 'rank_math', 'seopress' ), true ) && false !== strpos( $kw, ',' ) ) {
				$kw = trim( strtok( $kw, ',' ) );
			}
			if ( '' !== $kw ) {
				return self::kw( $kw, $source );
			}
		}

		$sc = self::page_data( $post_id );
		if ( ! empty( $sc['query'] ) && (int) ( $sc['query_impressions'] ?? 0 ) >= self::KW_MIN_IMPRESSIONS && self::usable_query( $sc['query'] ) ) {
			return self::kw( $sc['query'], 'search_console' );
		}

		$hint = self::title_hint( $post_id, $content );
		if ( '' !== $hint ) {
			return self::kw( $hint, 'title_hint' );
		}
		return self::kw( '', 'none' );
	}

	/**
	 * Mot-cle fiable seul ('' sinon).
	 *
	 * @param int $post_id Page.
	 * @return string
	 */
	public static function reliable_keyword( $post_id ) {
		$k = self::resolve_keyword( $post_id, '' );
		return $k['reliable'] ? $k['keyword'] : '';
	}

	/**
	 * @param string $keyword Mot-cle.
	 * @param string $source  Provenance.
	 * @return array
	 */
	private static function kw( $keyword, $source ) {
		$labels = array(
			'hts'            => __( 'focus keyword set in Hack The SEO', 'hack-the-seo' ),
			'api'            => __( 'keyword targeted when the article was created', 'hack-the-seo' ),
			'rank_math'      => __( 'focus keyword set in Rank Math', 'hack-the-seo' ),
			'yoast'          => __( 'focus keyphrase set in Yoast SEO', 'hack-the-seo' ),
			'seopress'       => __( 'target keyword set in SEOPress', 'hack-the-seo' ),
			'search_console' => __( 'main Google search of the page (imported Search Console data)', 'hack-the-seo' ),
			'title_hint'     => __( 'phrase from the title, repeated in the content (hint only)', 'hack-the-seo' ),
			'none'           => __( 'no keyword yet', 'hack-the-seo' ),
		);
		return array(
			'keyword'  => (string) $keyword,
			'source'   => (string) $source,
			'reliable' => '' !== (string) $keyword && in_array( $source, self::RELIABLE, true ),
			'label'    => isset( $labels[ $source ] ) ? $labels[ $source ] : (string) $source,
		);
	}

	/**
	 * Nettoie un mot-cle saisi (balises, entites, espaces insecables).
	 *
	 * @param mixed $value Valeur brute.
	 * @return string
	 */
	public static function clean( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' );
		$value = str_replace( array( "\xC2\xA0", "\xEF\xBB\xBF" ), ' ', $value );
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Texte replie pour comparer : minuscules, sans accents, ponctuation remplacee par une espace.
	 *
	 * @param string $text Texte.
	 * @return string
	 */
	public static function fold( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' );
		$text = remove_accents( mb_strtolower( $text, 'UTF-8' ) );
		$text = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
		return trim( $text );
	}

	/**
	 * Termes significatifs d'une expression (repliee, sans mots vides).
	 *
	 * @param string $text Expression.
	 * @return string[]
	 */
	public static function terms( $text ) {
		static $stops = null;
		if ( null === $stops ) {
			$stops = array();
			$list  = function_exists( 'htsfree_get_stopwords' ) ? htsfree_get_stopwords() : array();
			foreach ( $list as $w ) {
				$stops[ self::fold( $w ) ] = true;
			}
		}
		$out = array();
		foreach ( explode( ' ', self::fold( $text ) ) as $t ) {
			if ( strlen( $t ) > 1 && ! isset( $stops[ $t ] ) ) {
				$out[] = $t;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Presence terme a terme d'un mot-cle dans un texte (accents ignores, pluriel s/x tolere).
	 *
	 * @param string $text    Texte.
	 * @param string $keyword Mot-cle.
	 * @return array { found: int, total: int, first_pos: int }
	 */
	public static function match_terms( $text, $keyword ) {
		$terms = self::terms( $keyword );
		if ( empty( $terms ) ) {
			$terms = array_values( array_filter( explode( ' ', self::fold( $keyword ) ), 'strlen' ) );
		}
		$hay   = self::fold( $text );
		$found = 0;
		$first = -1;
		foreach ( $terms as $t ) {
			$stem = strlen( $t ) > 4 ? (string) preg_replace( '/[sx]$/', '', $t ) : $t;
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $stem, '/' ) . '(?:s|x)?(?![\p{L}\p{N}])/u', $hay, $m, PREG_OFFSET_CAPTURE ) ) {
				$found++;
				$pos = mb_strlen( substr( $hay, 0, (int) $m[0][1] ), 'UTF-8' );
				if ( $first < 0 || $pos < $first ) {
					$first = $pos;
				}
			}
		}
		return array( 'found' => $found, 'total' => count( $terms ), 'first_pos' => $first );
	}

	/**
	 * Indice : 2 ou 3 termes consecutifs du titre, repetes au moins 2 fois dans le contenu.
	 *
	 * @param int         $post_id Page.
	 * @param string|null $content Texte brut ('' : ne pas extraire).
	 * @return string
	 */
	private static function title_hint( $post_id, $content ) {
		$title = (string) get_the_title( $post_id );
		if ( '' === $title ) {
			return '';
		}
		if ( null === $content ) {
			$content = class_exists( 'HTSFree_Content_Extractor' )
				? wp_strip_all_tags( HTSFree_Content_Extractor::get_content( $post_id ) )
				: wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) );
		}
		if ( '' === (string) $content ) {
			return '';
		}
		$terms = self::terms( $title );
		$hay   = ' ' . self::fold( $content ) . ' ';
		$n     = count( $terms );
		foreach ( array( 3, 2 ) as $len ) {
			for ( $i = 0; $i + $len <= $n; $i++ ) {
				$phrase = implode( ' ', array_slice( $terms, $i, $len ) );
				if ( substr_count( $hay, ' ' . $phrase . ' ' ) >= 2 ) {
					return $phrase;
				}
			}
		}
		return '';
	}

	/**
	 * Une requete peut-elle servir de mot-cle ? Au moins 2 termes significatifs, ni marque ni
	 * navigation (contact, connexion, avis...), pas d'operateur de recherche.
	 *
	 * @param string $query Requete.
	 * @return bool
	 */
	public static function usable_query( $query ) {
		$q = self::fold( $query );
		if ( '' === $q || preg_match( '/\b(site|inurl|intitle|cache)\b/', $q ) ) {
			return false;
		}
		$terms = self::terms( $q );
		if ( count( $terms ) < 2 ) {
			return false;
		}
		$nav = array( 'contact', 'contacter', 'login', 'connexion', 'compte', 'account', 'avis', 'reviews', 'review', 'adresse', 'address', 'horaires', 'hours', 'telephone', 'phone', 'recrutement', 'emploi', 'jobs', 'careers', 'kontakt', 'anmelden' );
		foreach ( $terms as $t ) {
			if ( in_array( $t, $nav, true ) || in_array( $t, self::brand_terms(), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Termes de marque : racine du domaine (exemple.com → exemple) et nom du site s'il tient en un mot.
	 *
	 * @return string[]
	 */
	private static function brand_terms() {
		static $brand = null;
		if ( null !== $brand ) {
			return $brand;
		}
		$brand = array();
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host  = preg_replace( '/^www\./', '', strtolower( $host ) );
		$parts = explode( '.', $host );
		if ( count( $parts ) >= 2 ) {
			$brand[] = self::fold( $parts[ count( $parts ) - 2 ] );
		}
		$name = self::terms( (string) get_bloginfo( 'name' ) );
		if ( 1 === count( $name ) ) {
			$brand[] = $name[0];
		}
		$brand = array_values( array_filter( array_unique( $brand ) ) );
		return $brand;
	}

	/* ═══════════════════════════════════════════════════════════════
	 *  2. DONNEES SEARCH CONSOLE IMPORTEES
	 * ═══════════════════════════════════════════════════════════════ */

	/**
	 * Chiffres importes d'une page ('' si aucun).
	 *
	 * @param int $post_id Page.
	 * @return array
	 */
	public static function page_data( $post_id ) {
		$d = get_post_meta( (int) $post_id, self::META, true );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Resume du dernier import (tableau vide si aucun).
	 *
	 * @return array
	 */
	public static function summary() {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Taux de clic moyen attendu a une position (moyennes publiques arrondies, prudentes).
	 *
	 * @param float $position Position moyenne.
	 * @return float Entre 0 et 1.
	 */
	public static function expected_ctr( $position ) {
		$p     = max( 1, (int) round( (float) $position ) );
		$curve = array( 1 => 0.27, 2 => 0.15, 3 => 0.10, 4 => 0.07, 5 => 0.055, 6 => 0.045, 7 => 0.035, 8 => 0.03, 9 => 0.025, 10 => 0.02 );
		if ( isset( $curve[ $p ] ) ) {
			return $curve[ $p ];
		}
		return $p <= 20 ? 0.01 : 0.004;
	}

	/**
	 * Envoi du fichier (admin-post).
	 *
	 * @return void
	 */
	public static function handle_import() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'hack-the-seo' ), 403 );
		}
		check_admin_referer( 'htsfree_sc_import' );

		$back = admin_url( 'admin.php?page=htsfree-titles' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tableau de fichier envoye : chaque champ est verifie ci-dessous (is_uploaded_file, taille, extension).
		$file = isset( $_FILES['htsfree_sc_file'] ) ? $_FILES['htsfree_sc_file'] : null;
		$res  = self::import_uploaded( $file );
		set_transient( 'htsfree_sc_notice_' . get_current_user_id(), $res, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Efface les donnees importees (admin-post).
	 *
	 * @return void
	 */
	public static function handle_forget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'hack-the-seo' ), 403 );
		}
		check_admin_referer( 'htsfree_sc_forget' );
		self::forget();
		set_transient(
			'htsfree_sc_notice_' . get_current_user_id(),
			array( 'ok' => true, 'message' => __( 'The imported Search Console data has been deleted from this site.', 'hack-the-seo' ) ),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'admin.php?page=htsfree-titles' ) );
		exit;
	}

	/**
	 * Efface toutes les donnees importees.
	 *
	 * @return void
	 */
	public static function forget() {
		delete_post_meta_by_key( self::META );
		delete_option( self::OPTION );
		self::flush_cache();
	}

	/**
	 * Lit un fichier envoye et enregistre les chiffres.
	 *
	 * @param array|null $file Entree de $_FILES.
	 * @return array { ok: bool, message: string }
	 */
	public static function import_uploaded( $file ) {
		$fail = function ( $msg ) {
			return array( 'ok' => false, 'message' => $msg );
		};
		if ( ! is_array( $file ) || empty( $file['tmp_name'] ) || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return $fail( __( 'No file was received. Choose the file exported from Search Console, then try again.', 'hack-the-seo' ) );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return $fail( __( 'The file is too large (8 MB maximum).', 'hack-the-seo' ) );
		}
		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'csv', 'zip', 'txt', 'tsv' ), true ) ) {
			return $fail( __( 'Send the ZIP or CSV file exactly as Search Console gives it.', 'hack-the-seo' ) );
		}

		$texts = array();
		if ( 'zip' === $ext ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				return $fail( __( 'This server cannot open ZIP files. Unzip the file on your computer and send "Pages.csv" (and "Queries.csv" if you like).', 'hack-the-seo' ) );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $file['tmp_name'] ) ) {
				return $fail( __( 'The ZIP file could not be opened.', 'hack-the-seo' ) );
			}
			for ( $i = 0; $i < min( 20, $zip->numFiles ); $i++ ) {
				$name = (string) $zip->getNameIndex( $i );
				if ( ! preg_match( '/\.(csv|tsv|txt)$/i', $name ) ) {
					continue;
				}
				$stat = $zip->statIndex( $i );
				if ( ! is_array( $stat ) || (int) $stat['size'] > self::MAX_BYTES ) {
					continue;
				}
				$texts[ $name ] = (string) $zip->getFromIndex( $i );
			}
			$zip->close();
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- lecture du fichier local tout juste envoye (is_uploaded_file verifie), aucune requete distante.
			$texts[ (string) $file['name'] ] = (string) file_get_contents( $file['tmp_name'] );
		}

		$pages   = array(); // url => chiffres
		$pairs   = array(); // url => [ requete => chiffres ]
		$queries = array(); // requete => chiffres (site entier)
		$rows    = 0;
		foreach ( $texts as $text ) {
			$parsed = self::parse_csv( $text );
			if ( empty( $parsed ) ) {
				continue;
			}
			$map = self::detect_columns( $parsed );
			if ( null === $map ) {
				continue;
			}
			foreach ( array_slice( $parsed, 1 ) as $row ) {
				if ( ++$rows > self::MAX_ROWS ) {
					break 2;
				}
				$m = self::row_metrics( $row, $map );
				if ( null === $m ) {
					continue;
				}
				$url = null !== $map['page'] ? trim( (string) ( $row[ $map['page'] ] ?? '' ) ) : '';
				$q   = null !== $map['query'] ? self::clean( (string) ( $row[ $map['query'] ] ?? '' ) ) : '';
				if ( '' !== $url && '' !== $q ) {
					$pairs[ $url ][ $q ] = $m;
				} elseif ( '' !== $url ) {
					$pages[ $url ] = $m;
				} elseif ( '' !== $q ) {
					$queries[ $q ] = $m;
				}
			}
		}

		if ( empty( $pages ) && empty( $pairs ) && empty( $queries ) ) {
			return $fail( __( 'No Search Console figures were found in this file. In Search Console, open Performance, click Export, then Download CSV, and send that file.', 'hack-the-seo' ) );
		}

		// Une requete x page donne aussi les chiffres de la page quand le fichier « Pages » manque.
		foreach ( $pairs as $url => $qs ) {
			if ( ! isset( $pages[ $url ] ) ) {
				$agg = array( 'clicks' => 0, 'impressions' => 0, 'pos_sum' => 0.0 );
				foreach ( $qs as $m ) {
					$agg['clicks']      += $m['clicks'];
					$agg['impressions'] += $m['impressions'];
					$agg['pos_sum']     += $m['position'] * max( 1, $m['impressions'] );
				}
				$pages[ $url ] = array(
					'clicks'      => $agg['clicks'],
					'impressions' => $agg['impressions'],
					'ctr'         => $agg['impressions'] > 0 ? $agg['clicks'] / $agg['impressions'] : 0,
					'position'    => $agg['impressions'] > 0 ? $agg['pos_sum'] / $agg['impressions'] : 0,
				);
			}
		}

		self::forget();

		$home_host = self::host( home_url() );
		$matched   = 0;
		$unmatched = array();
		$ids_seen  = array();
		$now       = time();
		foreach ( $pages as $url => $m ) {
			if ( self::host( $url ) !== $home_host ) {
				continue;
			}
			$pid = self::url_to_post( $url );
			if ( ! $pid || isset( $ids_seen[ $pid ] ) ) {
				if ( ! $pid && count( $unmatched ) < 50 ) {
					$unmatched[] = array( 'url' => esc_url_raw( $url ), 'impressions' => $m['impressions'], 'clicks' => $m['clicks'] );
				}
				continue;
			}
			$ids_seen[ $pid ] = true;
			$data = array(
				'clicks'      => (int) $m['clicks'],
				'impressions' => (int) $m['impressions'],
				'ctr'         => round( (float) $m['ctr'], 4 ),
				'position'    => round( (float) $m['position'], 1 ),
				'imported_at' => $now,
			);
			if ( ! empty( $pairs[ $url ] ) ) {
				$qs = $pairs[ $url ];
				uasort(
					$qs,
					function ( $a, $b ) {
						return $b['impressions'] <=> $a['impressions'];
					}
				);
				$top = array();
				foreach ( $qs as $q => $qm ) {
					if ( ! isset( $data['query'] ) && self::usable_query( $q ) ) {
						$data['query']             = $q;
						$data['query_impressions'] = (int) $qm['impressions'];
						$data['query_position']    = round( (float) $qm['position'], 1 );
					}
					if ( count( $top ) < 5 ) {
						$top[] = array( 'q' => $q, 'i' => (int) $qm['impressions'], 'c' => (int) $qm['clicks'], 'p' => round( (float) $qm['position'], 1 ) );
					}
				}
				$data['queries'] = $top;
			}
			update_post_meta( $pid, self::META, $data );
			$matched++;
		}

		uasort(
			$queries,
			function ( $a, $b ) {
				return $b['impressions'] <=> $a['impressions'];
			}
		);
		$top_queries = array();
		foreach ( array_slice( $queries, 0, 200, true ) as $q => $m ) {
			$top_queries[] = array( 'q' => $q, 'i' => (int) $m['impressions'], 'c' => (int) $m['clicks'], 'p' => round( (float) $m['position'], 1 ) );
		}

		update_option(
			self::OPTION,
			array(
				'imported_at' => $now,
				'pages'       => count( $pages ),
				'matched'     => $matched,
				'pairs'       => count( $pairs ),
				'queries'     => $top_queries,
				'unmatched'   => $unmatched,
			),
			false
		);
		self::flush_cache();

		if ( 0 === $matched && empty( $top_queries ) ) {
			return $fail( __( 'The file was read, but none of its addresses belong to this site. Check that you exported the right Search Console property.', 'hack-the-seo' ) );
		}
		return array(
			'ok'      => true,
			'message' => sprintf(
				/* translators: %s: number of pages matched. */
				_n( 'Imported: Google figures for %s page of this site.', 'Imported: Google figures for %s pages of this site.', $matched, 'hack-the-seo' ),
				number_format_i18n( $matched )
			) . ( empty( $top_queries ) ? '' : ' ' . sprintf(
				/* translators: %s: number of Google searches. */
				_n( '%s Google search kept.', '%s Google searches kept.', count( $top_queries ), 'hack-the-seo' ),
				number_format_i18n( count( $top_queries ) )
			) ) . ' ' . __( 'Nothing was sent anywhere. A new import replaces this one.', 'hack-the-seo' ),
		);
	}

	/**
	 * Hote sans « www. », en minuscules.
	 *
	 * @param string $url Adresse.
	 * @return string
	 */
	private static function host( $url ) {
		$h = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return (string) preg_replace( '/^www\./', '', $h );
	}

	/**
	 * Adresse → contenu (accueil statique compris).
	 *
	 * @param string $url Adresse.
	 * @return int
	 */
	private static function url_to_post( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === trim( $path, '/' ) && '' === (string) wp_parse_url( $url, PHP_URL_QUERY ) ) {
			return 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		}
		$pid = function_exists( 'htsfree_url_to_postid' ) ? (int) htsfree_url_to_postid( $url ) : (int) url_to_postid( $url );
		return ( $pid && 'publish' === get_post_status( $pid ) ) ? $pid : 0;
	}

	/**
	 * Texte CSV → lignes (separateur et encodage detectes).
	 *
	 * @param string $text Contenu du fichier.
	 * @return array[]
	 */
	public static function parse_csv( $text ) {
		$text = (string) $text;
		if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		} elseif ( 0 === strpos( $text, "\xFF\xFE" ) || 0 === strpos( $text, "\xFE\xFF" ) ) {
			$text = (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-16' );
		}
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = (string) mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
		}
		$lines = preg_split( '/\r\n|\r|\n/', $text );
		$lines = array_values( array_filter( (array) $lines, 'strlen' ) );
		if ( count( $lines ) < 2 ) {
			return array();
		}
		$head  = $lines[0];
		$delim = ',';
		$best  = substr_count( $head, ',' );
		foreach ( array( ';', "\t" ) as $d ) {
			if ( substr_count( $head, $d ) > $best ) {
				$best  = substr_count( $head, $d );
				$delim = $d;
			}
		}
		$out = array();
		foreach ( $lines as $line ) {
			$out[] = array_map( 'trim', str_getcsv( $line, $delim, '"', '\\' ) );
		}
		return $out;
	}

	/**
	 * Repere les colonnes : page (adresse), requete, clics, impressions, CTR, position.
	 * Les en-tetes de la Search Console sont traduits : on lit d'abord les mots connus, puis
	 * le contenu (une colonne d'adresses est la colonne « page »).
	 *
	 * @param array[] $rows Lignes, en-tete compris.
	 * @return array|null
	 */
	public static function detect_columns( $rows ) {
		$head = array_map(
			function ( $h ) {
				return self::fold( $h );
			},
			(array) $rows[0]
		);
		$map  = array( 'page' => null, 'query' => null, 'clicks' => null, 'impressions' => null, 'ctr' => null, 'position' => null );
		foreach ( $head as $i => $h ) {
			if ( null === $map['clicks'] && preg_match( '/^(clicks?|clics?|klicks?|clic|clique|cliques|klikken)$/', $h ) ) {
				$map['clicks'] = $i;
			} elseif ( null === $map['impressions'] && preg_match( '/^(impr|impressions?|impressionen|impresiones|impressioni|vertoningen|impressoes)/', $h ) ) {
				$map['impressions'] = $i;
			} elseif ( null === $map['ctr'] && preg_match( '/^(ctr|taux de clics?)/', $h ) ) {
				$map['ctr'] = $i;
			} elseif ( null === $map['position'] && preg_match( '/^(position|posicion|posizione|positie|posicao)/', $h ) ) {
				$map['position'] = $i;
			} elseif ( null === $map['query'] && preg_match( '/(quer|requete|suchanfrage|consulta|zoekopdracht|search term|keyword|mot cle)/', $h ) ) {
				$map['query'] = $i;
			} elseif ( null === $map['page'] && preg_match( '/(page|pagina|seite|landing|url|adresse|address)/', $h ) ) {
				$map['page'] = $i;
			}
		}
		// Colonne d'adresses reconnue au contenu.
		$sample = isset( $rows[1] ) ? (array) $rows[1] : array();
		foreach ( $sample as $i => $v ) {
			if ( preg_match( '#^https?://#i', (string) $v ) ) {
				if ( null === $map['page'] || $map['page'] !== $i ) {
					if ( $map['query'] === $i ) {
						$map['query'] = null;
					}
					$map['page'] = $i;
				}
				break;
			}
		}
		// Une colonne « page » qui ne contient pas d'adresse n'en est pas une (ex. « Apparence dans les résultats »).
		if ( null !== $map['page'] && isset( $sample[ $map['page'] ] ) && ! preg_match( '#^https?://#i', (string) $sample[ $map['page'] ] ) ) {
			$map['page'] = null;
		}
		if ( null === $map['impressions'] || ( null === $map['page'] && null === $map['query'] ) ) {
			return null;
		}
		return $map;
	}

	/**
	 * Chiffres d'une ligne.
	 *
	 * @param array $row Ligne.
	 * @param array $map Colonnes.
	 * @return array|null
	 */
	private static function row_metrics( $row, $map ) {
		$int = function ( $v ) {
			return (int) preg_replace( '/\D/', '', (string) $v );
		};
		$num = function ( $v ) {
			$v = str_replace( array( '%', ' ', "\xC2\xA0", "\xE2\x80\xAF" ), '', (string) $v );
			$v = str_replace( ',', '.', $v );
			return (float) $v;
		};
		$impr = $int( $row[ $map['impressions'] ] ?? '' );
		if ( $impr <= 0 ) {
			return null;
		}
		$clicks = null !== $map['clicks'] ? $int( $row[ $map['clicks'] ] ?? '' ) : 0;
		$pos    = null !== $map['position'] ? $num( $row[ $map['position'] ] ?? '' ) : 0.0;
		return array(
			'clicks'      => $clicks,
			'impressions' => $impr,
			'ctr'         => $clicks / $impr,
			'position'    => $pos,
		);
	}

	/* ═══════════════════════════════════════════════════════════════
	 *  3. TITRES ET DESCRIPTIONS A REVOIR
	 * ═══════════════════════════════════════════════════════════════ */

	/**
	 * Liste des pages a revoir, la plus utile d'abord.
	 *
	 * @param bool $use_cache Lire le cache (6 h).
	 * @return array { items: array[], scanned: int, with_data: bool }
	 */
	public static function review_list( $use_cache = true ) {
		if ( $use_cache ) {
			$c = get_transient( self::CACHE );
			if ( is_array( $c ) && isset( $c['items'] ) ) {
				return $c;
			}
		}
		$types = function_exists( 'htsfree_get_seo_post_types' ) ? htsfree_get_seo_post_types() : array( 'post', 'page' );
		$ids   = get_posts(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => 1500,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		update_meta_cache( 'post', $ids );
		_prime_post_caches( $ids, false, false );

		$mt       = class_exists( 'HTSFree_Meta_Tags' ) ? new HTSFree_Meta_Tags() : null;
		$sep      = ' – ';
		$site     = (string) get_bloginfo( 'name' );
		$rows     = array();
		$by_title = array();
		$by_desc  = array();
		$has_data = false;

		foreach ( $ids as $pid ) {
			$pid = (int) $pid;
			if ( post_password_required( $pid ) || '' !== (string) get_post_field( 'post_password', $pid ) ) {
				continue;
			}
			if ( function_exists( 'htsfree_is_utility_page' ) && htsfree_is_utility_page( $pid ) ) {
				continue;
			}
			if ( class_exists( 'HTSFree_Robots' ) && HTSFree_Robots::is_noindex( $pid ) ) {
				continue;
			}
			if ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $pid ) ) {
				continue;
			}
			$custom_t = $mt ? (string) $mt->get_meta_title( $pid ) : (string) get_post_meta( $pid, '_hts_meta_title', true );
			$title    = '' !== $custom_t ? $custom_t : wp_strip_all_tags( (string) get_the_title( $pid ) ) . ( '' !== $site ? $sep . $site : '' );
			$desc     = $mt && method_exists( $mt, 'get_stored_meta_description' ) ? (string) $mt->get_stored_meta_description( $pid ) : (string) get_post_meta( $pid, '_hts_meta_description', true );
			$sc       = self::page_data( $pid );
			if ( ! empty( $sc ) ) {
				$has_data = true;
			}
			$rows[ $pid ] = array(
				'title'    => html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ),
				'auto_t'   => '' === $custom_t,
				'desc'     => html_entity_decode( $desc, ENT_QUOTES, 'UTF-8' ),
				'sc'       => $sc,
			);
			$by_title[ self::fold( $title ) ][] = $pid;
			if ( '' !== $desc ) {
				$by_desc[ self::fold( $desc ) ][] = $pid;
			}
		}

		$items = array();
		foreach ( $rows as $pid => $r ) {
			$issues = array();
			$gain   = 0;
			$tlen   = mb_strlen( $r['title'], 'UTF-8' );
			$dlen   = mb_strlen( $r['desc'], 'UTF-8' );
			$sc     = $r['sc'];
			$impr   = (int) ( $sc['impressions'] ?? 0 );

			// Donnees Google : vue mais peu cliquee.
			if ( $impr >= 100 && ! empty( $sc['position'] ) ) {
				$exp = self::expected_ctr( $sc['position'] );
				if ( (float) $sc['ctr'] < $exp * 0.5 ) {
					$missed   = (int) round( $impr * $exp - (int) $sc['clicks'] );
					$issues[] = array(
						'type' => 'low_ctr',
						'sev'  => 3,
						'text' => sprintf(
							/* translators: 1: impressions, 2: clicks, 3: average position. */
							_n(
								'Google showed this page %1$s times but only %2$s person clicked (average position %3$s). A clearer title and description that answer the search can win more clicks.',
								'Google showed this page %1$s times but only %2$s people clicked (average position %3$s). A clearer title and description that answer the search can win more clicks.',
								(int) $sc['clicks'],
								'hack-the-seo'
							),
							number_format_i18n( $impr ),
							number_format_i18n( (int) $sc['clicks'] ),
							number_format_i18n( (float) $sc['position'], 1 )
						),
					);
					$gain += max( 10, $missed );
				}
			}
			// Requete principale absente du titre.
			if ( ! empty( $sc['query'] ) ) {
				$m = self::match_terms( $r['title'], $sc['query'] );
				if ( $m['total'] > 0 && $m['found'] < $m['total'] ) {
					$issues[] = array(
						'type' => 'query_not_in_title',
						'sev'  => 3,
						'text' => sprintf(
							/* translators: %s: the Google search. */
							__( 'People find this page by searching "%s", but those words are not all in the title.', 'hack-the-seo' ),
							$sc['query']
						),
					);
					$gain += max( 5, (int) round( (int) ( $sc['query_impressions'] ?? 0 ) / 20 ) );
				}
			}
			// Proche de la premiere page.
			if ( $impr >= 50 && ! empty( $sc['position'] ) && $sc['position'] > 8 && $sc['position'] <= 20 ) {
				$issues[] = array(
					'type' => 'near_page_one',
					'sev'  => 2,
					'text' => sprintf(
						/* translators: %s: average position. */
						__( 'Average position %s: just below or at the bottom of the first page. A sharper title and a richer page can move it up.', 'hack-the-seo' ),
						number_format_i18n( (float) $sc['position'], 1 )
					),
				);
				$gain += (int) round( $impr / 50 );
			}

			// Sans donnees Google.
			if ( count( $by_title[ self::fold( $r['title'] ) ] ) > 1 ) {
				$issues[] = array(
					'type' => 'dup_title',
					'sev'  => 2,
					'text' => sprintf(
						/* translators: %d: number of other pages. */
						_n( 'Same title as %d other page: Google may hesitate between them.', 'Same title as %d other pages: Google may hesitate between them.', count( $by_title[ self::fold( $r['title'] ) ] ) - 1, 'hack-the-seo' ),
						count( $by_title[ self::fold( $r['title'] ) ] ) - 1
					),
				);
				$gain += 6;
			}
			if ( $tlen > 65 ) {
				$issues[] = array(
					'type' => 'title_long',
					'sev'  => 1,
					/* translators: %d: number of characters. */
					'text' => sprintf( __( 'Title of %d characters: Google will likely cut it. Keep the important words in the first 55.', 'hack-the-seo' ), $tlen ),
				);
				$gain += 3;
			} elseif ( $tlen < 25 ) {
				$issues[] = array(
					'type' => 'title_short',
					'sev'  => 1,
					/* translators: %d: number of characters. */
					'text' => sprintf( __( 'Title of only %d characters: say what the page offers and for whom.', 'hack-the-seo' ), $tlen ),
				);
				$gain += 3;
			}
			if ( '' === $r['desc'] ) {
				$issues[] = array(
					'type' => 'desc_auto',
					'sev'  => 1,
					'text' => __( 'No meta description written: an extract of the content is used. A description written for the searcher gets more clicks.', 'hack-the-seo' ),
				);
				$gain += 2;
			} else {
				if ( count( $by_desc[ self::fold( $r['desc'] ) ] ) > 1 ) {
					$issues[] = array(
						'type' => 'dup_desc',
						'sev'  => 2,
						'text' => __( 'Same meta description as another page.', 'hack-the-seo' ),
					);
					$gain += 4;
				}
				if ( $dlen > 165 ) {
					$issues[] = array(
						'type' => 'desc_long',
						'sev'  => 1,
						/* translators: %d: number of characters. */
						'text' => sprintf( __( 'Description of %d characters: Google cuts it around 155.', 'hack-the-seo' ), $dlen ),
					);
					$gain += 1;
				} elseif ( $dlen < 70 ) {
					$issues[] = array(
						'type' => 'desc_short',
						'sev'  => 1,
						/* translators: %d: number of characters. */
						'text' => sprintf( __( 'Description of only %d characters: add the benefit and a reason to click.', 'hack-the-seo' ), $dlen ),
					);
					$gain += 1;
				}
			}
			$kw = self::resolve_keyword( $pid, '' );
			if ( $kw['reliable'] && 'search_console' !== $kw['source'] ) {
				$m = self::match_terms( $r['title'], $kw['keyword'] );
				if ( $m['total'] > 0 && $m['found'] < $m['total'] ) {
					$issues[] = array(
						'type' => 'kw_not_in_title',
						'sev'  => 2,
						/* translators: %s: focus keyword. */
						'text' => sprintf( __( 'Your focus keyword "%s" is not fully in the title.', 'hack-the-seo' ), $kw['keyword'] ),
					);
					$gain += 4;
				}
			}

			if ( empty( $issues ) ) {
				continue;
			}
			usort(
				$issues,
				function ( $a, $b ) {
					return $b['sev'] <=> $a['sev'];
				}
			);
			$items[] = array(
				'post_id'     => $pid,
				'name'        => wp_strip_all_tags( (string) get_the_title( $pid ) ),
				'url'         => (string) get_permalink( $pid ),
				'edit'        => (string) get_edit_post_link( $pid, 'raw' ),
				'title'       => $r['title'],
				'auto_title'  => $r['auto_t'],
				'desc'        => $r['desc'],
				'issues'      => $issues,
				'gain'        => $gain,
				'impressions' => $impr,
				'clicks'      => (int) ( $sc['clicks'] ?? 0 ),
				'position'    => (float) ( $sc['position'] ?? 0 ),
				'query'       => (string) ( $sc['query'] ?? '' ),
			);
		}
		usort(
			$items,
			function ( $a, $b ) {
				if ( $a['gain'] === $b['gain'] ) {
					return $b['impressions'] <=> $a['impressions'];
				}
				return $b['gain'] <=> $a['gain'];
			}
		);
		$out = array(
			'items'     => $items,
			'scanned'   => count( $rows ),
			'with_data' => $has_data,
			'built_at'  => time(),
		);
		set_transient( self::CACHE, $out, 6 * HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Requetes importees sans page qui les vise clairement : idees de contenu.
	 *
	 * @param int $limit Nombre maximal.
	 * @return array[] { q, i, c, p }
	 */
	public static function uncovered_queries( $limit = 15 ) {
		$s = self::summary();
		if ( empty( $s['queries'] ) ) {
			return array();
		}
		global $wpdb;
		$types = function_exists( 'htsfree_get_seo_post_types' ) ? htsfree_get_seo_post_types() : array( 'post', 'page' );
		$ph    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- lecture seule des titres publies ; la liste IN() est faite de jetons %s generes ici, chaque valeur passe par prepare().
		$titles = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($ph) ORDER BY post_modified DESC LIMIT 3000", ...$types ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$folded = array_map( array( __CLASS__, 'fold' ), $titles );
		$out    = array();
		foreach ( $s['queries'] as $q ) {
			if ( ! self::usable_query( $q['q'] ) || (int) $q['i'] < 20 ) {
				continue;
			}
			$covered = false;
			foreach ( $folded as $t ) {
				$m = self::match_terms( $t, $q['q'] );
				if ( $m['total'] > 0 && $m['found'] === $m['total'] ) {
					$covered = true;
					break;
				}
			}
			if ( ! $covered ) {
				$out[] = $q;
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}
}

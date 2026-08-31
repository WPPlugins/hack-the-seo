<?php
/**
 * HTS Reviews Detector (free) - porte du plugin payant.
 *
 * Detecte automatiquement une note agregee (AggregateRating) depuis 15+ plugins
 * d'avis WordPress, en lisant UNIQUEMENT des donnees locales : post_meta,
 * comment_meta, tables des plugins et API locales. AUCUNE requete sortante
 * (wp_remote_*, curl, fsockopen) n'est jamais emise.
 *
 * Contrat : get_rating_for_post( $post_id ) rend
 *   array( 'rating_value' => float, 'review_count' => int, 'source' => string )
 * ou null si la page n'a pas d'avis exploitable.
 *
 * Le module NE produit PAS de JSON-LD : il FOURNIT une note que
 * HTS_Schema_Markup consomme comme UNE source d'AggregateRating, avec une
 * priorite explicite (WooCommerce natif / saisie manuelle d'abord, puis ce
 * detecteur en dernier recours) - une SEULE AggregateRating par page.
 *
 * FR-2 (cohabitation) : le plugin payant declare une classe HTS_Reviews_Detector
 * (superset). La garde class_exists evite tout "Cannot redeclare" si, par un
 * chemin exotique, les deux mains se croisaient.
 *
 * PHP 7.4 strict : pas de match/enum/nullsafe/named-args.
 *
 * @package Hack_The_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HTSFree_Reviews_Detector' ) ) {

	class HTSFree_Reviews_Detector {

		/**
		 * Prefixe des transients de cache (FR : cle hts_free_*).
		 */
		const CACHE_PREFIX = 'htsfree_reviews_';

		/**
		 * Duree de cache d'une note par page (bornee : les avis bougent peu).
		 */
		const CACHE_TTL = 6 * HOUR_IN_SECONDS; // 6 heures.

		/**
		 * Fournisseurs lus via post_meta : [ cle_nombre, cle_note, source ].
		 *
		 * Couvre (produits) Judge.me, Yotpo (2 variantes), Stamped (2 variantes),
		 * Loox, Reviews.io, Trustpilot, Rate My Post ; (recettes) WP Recipe Maker,
		 * Tasty Recipes, WP Ultimate Recipe, Cooked, Mediavine Create.
		 *
		 * @return array
		 */
		private static function meta_providers() {
			return array(
				array( 'judgeme_product_reviews_count', 'judgeme_product_rating', 'judge-me' ),
				array( 'yotpo_bottomline_num_reviews', 'yotpo_bottomline_score', 'yotpo' ),
				array( '_yotpo_reviews_count', '_yotpo_average_score', 'yotpo' ),
				array( 'stamped_reviews_count', 'stamped_ratings', 'stamped' ),
				array( '_stamped_reviews_count', '_stamped_rating', 'stamped' ),
				array( 'loox_num_reviews', 'loox_rating', 'loox' ),
				array( 'reviewsio_rating_count', 'reviewsio_rating_avg', 'reviews-io' ),
				array( 'tp_num_reviews', 'tp_bottomline_score', 'trustpilot' ),
				array( 'rmp_vote_count', 'rmp_avg_rating', 'rate-my-post' ),
				array( 'wprm_rating_count', 'wprm_rating_average', 'wp-recipe-maker' ),
				array( 'tasty_recipes_rating_count', 'tasty_recipes_rating_average', 'tasty-recipes' ),
				array( 'wpurp_rating_count', 'wpurp_rating_average', 'wp-ultimate-recipe' ),
				array( 'cooked_rating_count', 'cooked_rating_average', 'cooked' ),
				array( 'mv_create_rating_count', 'mv_create_rating_average', 'mediavine-create' ),
			);
		}

		/**
		 * Cles de note (meta_key) scannees dans wp_commentmeta (catch-all,
		 * immunise aux renommages de classe). Couvre WC natif, Customer Reviews
		 * for WC, YITH, WP Customer Reviews, WooCommerce Photo Reviews, Comments
		 * Rating, et les recettes a notation par commentaire.
		 *
		 * @return array
		 */
		private static function comment_rating_keys() {
			return array(
				'rating',
				'ivole_rating',
				'cr_rating',
				'wpcr3_rating',
				'wcpr_rating',
				'yith-wcar-rating',
				'review_rating',
				'recipe_rating',
				'wprm_rating',
				'tasty_recipes_rating',
			);
		}

		/**
		 * Types de commentaires scannes (catch-all).
		 *
		 * @return array
		 */
		private static function comment_types() {
			return array(
				'review',
				'ivole_review',
				'yith_review',
				'',
				'wpcr3_review',
				'cr_review',
				'comment',
				'recipe_review',
			);
		}

		/* ══════════════════════════════════════════════════════════════
		 *  API PUBLIQUE
		 * ══════════════════════════════════════════════════════════════ */

		/**
		 * Note agregee detectee pour une page donnee.
		 *
		 * 100% local. Ordre de detection :
		 *   1. post_meta des 14 fournisseurs (produits + recettes) ;
		 *   2. API locale Site Reviews (GeminiLabs), si presente ;
		 *   3. catch-all wp_commentmeta (une requete bornee, preparee).
		 *
		 * @param  int $post_id ID du contenu.
		 * @return array|null   array( rating_value, review_count, source ) ou null.
		 */
		public static function get_rating_for_post( $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 ) {
				return null;
			}

			$cache_key = self::CACHE_PREFIX . $post_id;
			$cached    = get_transient( $cache_key );
			if ( false !== $cached ) {
				// Un tableau vide = "deja scanne, rien trouve" (evite de re-scanner).
				return ( is_array( $cached ) && ! empty( $cached ) ) ? $cached : null;
			}

			$result = self::scan_post( $post_id );

			set_transient( $cache_key, $result ? $result : array(), self::CACHE_TTL );
			return $result;
		}

		/**
		 * Resume site (lecture seule, optionnel) pour un eventuel affichage
		 * "Avis detectes : N (plugin X)". Borne + cache 12 h. N'est JAMAIS appele
		 * pendant le rendu front.
		 *
		 * @return array|null array( count, source ) ou null.
		 */
		public static function get_site_summary() {
			$cache = get_transient( self::CACHE_PREFIX . 'summary' );
			if ( false !== $cache ) {
				return ( is_array( $cache ) && ! empty( $cache ) ) ? $cache : null;
			}

			global $wpdb;
			$summary = null;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Read-only counts on core postmeta/commentmeta for an optional admin summary; table names come from $wpdb->postmeta / $wpdb->commentmeta and every user value is bound via $wpdb->prepare() (the IN() list is only generated "%s,%s,..." placeholders, no user data). No core API returns these aggregates, and the result is cached in a transient by the caller, so per-row caching is not applicable.
			// 1) Un des fournisseurs post_meta a-t-il des donnees ? (LIMIT 1, borne)
			foreach ( self::meta_providers() as $p ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$one = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value > 0",
						$p[0]
					)
				);
				if ( (int) $one > 0 ) {
					$summary = array( 'count' => (int) $one, 'source' => $p[2] );
					break;
				}
			}

			// 2) Sinon, avis stockes en commentmeta (catch-all, borne).
			if ( ! $summary ) {
				$keys    = self::comment_rating_keys();
				$ph_keys = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$cnt = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->commentmeta} WHERE meta_key IN ( {$ph_keys} ) AND CAST( meta_value AS DECIMAL(3,2) ) BETWEEN 1 AND 5",
						$keys
					)
				);
				if ( (int) $cnt > 0 ) {
					$summary = array( 'count' => (int) $cnt, 'source' => 'wp-commentmeta' );
				}
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			set_transient( self::CACHE_PREFIX . 'summary', $summary ? $summary : array(), 12 * HOUR_IN_SECONDS );
			return $summary;
		}

		/* ══════════════════════════════════════════════════════════════
		 *  DETECTION INTERNE
		 * ══════════════════════════════════════════════════════════════ */

		/**
		 * Scan reel d'une page (sans cache).
		 *
		 * @param  int $post_id ID du contenu (deja valide > 0).
		 * @return array|null
		 */
		private static function scan_post( $post_id ) {
			// TIER 1 - fournisseurs post_meta (aucune dependance de classe).
			foreach ( self::meta_providers() as $p ) {
				$cnt = (int) get_post_meta( $post_id, $p[0], true );
				$avg = (float) get_post_meta( $post_id, $p[1], true );
				$r   = self::make( $avg, $cnt, $p[2] );
				if ( $r ) {
					return $r;
				}
			}

			// TIER 2 - API locale Site Reviews (GeminiLabs). Lecture locale pure.
			if ( function_exists( 'glsr_get_ratings' ) ) {
				try {
					$rr = glsr_get_ratings( array( 'assigned_posts' => $post_id ) );
					if ( $rr && isset( $rr->reviews ) && (int) $rr->reviews > 0 && isset( $rr->average ) ) {
						$r = self::make( (float) $rr->average, (int) $rr->reviews, 'site-reviews' );
						if ( $r ) {
							return $r;
						}
					}
				} catch ( \Throwable $e ) {
					// fail-open : on continue vers le catch-all.
					unset( $e );
				}
			}

			// TIER 3 - catch-all wp_commentmeta (une requete bornee, preparee).
			return self::scan_commentmeta( $post_id );
		}

		/**
		 * Catch-all wp_commentmeta pour une page : moyenne + nombre des notes
		 * approuvees, toutes cles/types confondus. Immunise aux renommages.
		 *
		 * @param  int $post_id ID du contenu.
		 * @return array|null
		 */
		private static function scan_commentmeta( $post_id ) {
			global $wpdb;

			$rating_keys   = self::comment_rating_keys();
			$comment_types = self::comment_types();

			$ph_keys  = implode( ',', array_fill( 0, count( $rating_keys ), '%s' ) );
			$ph_types = implode( ',', array_fill( 0, count( $comment_types ), '%s' ) );

			$sql = "SELECT AVG( CAST( cm.meta_value AS DECIMAL(3,2) ) ) AS avg_rating,
			               COUNT( DISTINCT c.comment_ID ) AS cnt
			        FROM {$wpdb->commentmeta} cm
			        INNER JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
			        WHERE cm.meta_key IN ( {$ph_keys} )
			          AND c.comment_post_ID = %d
			          AND c.comment_approved = '1'
			          AND c.comment_type IN ( {$ph_types} )
			          AND CAST( cm.meta_value AS DECIMAL(3,2) ) BETWEEN 1 AND 5";

			$args = array_merge( $rating_keys, array( $post_id ), $comment_types );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Read-only catch-all across core commentmeta/comments; $sql is built just above with table names from $wpdb->commentmeta / $wpdb->comments (safe) and the {$ph_keys}/{$ph_types} fragments are only generated "%s,%s,..." placeholders (no user data). Every value is bound via $wpdb->prepare( $sql, $args ). The result is cached in a transient by get_rating_for_post(), so per-row caching is not applicable and no core API exposes this aggregate.
			try {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql est construit juste au-dessus : tables via $wpdb->{commentmeta,comments} (noms surs), les fragments {$ph_keys}/{$ph_types} ne sont QUE des placeholders "%s,%s,..." (aucune donnee utilisateur), et toutes les valeurs passent par $wpdb->prepare( $sql, $args ).
				$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ) );
				if ( $row && (int) $row->cnt > 0 && (float) $row->avg_rating > 0 ) {
					return self::make( (float) $row->avg_rating, (int) $row->cnt, 'wp-commentmeta' );
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // fail-open.
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			return null;
		}

		/**
		 * Normalise une note en sortie de contrat, ou null si invalide.
		 * Garde-fous : nombre > 0, note dans ]0 ; 5].
		 *
		 * @param  float  $avg    Note moyenne.
		 * @param  int    $cnt    Nombre d'avis.
		 * @param  string $source Slug de la source (judge-me, yotpo, ...).
		 * @return array|null
		 */
		private static function make( $avg, $cnt, $source ) {
			$avg = (float) $avg;
			$cnt = (int) $cnt;
			if ( $cnt > 0 && $avg > 0 && $avg <= 5 ) {
				return array(
					'rating_value' => round( $avg, 1 ),
					'review_count' => $cnt,
					'source'       => (string) $source,
				);
			}
			return null;
		}

		/* ══════════════════════════════════════════════════════════════
		 *  CACHE : invalidation sur ajout/edition/suppression d'avis
		 * ══════════════════════════════════════════════════════════════ */

		/**
		 * Purge la note en cache d'une page.
		 *
		 * @param int $post_id ID du contenu.
		 */
		public static function clear_cache( $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id > 0 ) {
				delete_transient( self::CACHE_PREFIX . $post_id );
			}
		}

		/**
		 * Accroche l'invalidation du cache au cycle de vie des commentaires.
		 * Appelee une fois depuis le loader (hts_free_init_modules).
		 */
		public static function register_cache_hooks() {
			add_action(
				'wp_insert_comment',
				function ( $id, $comment ) {
					unset( $id );
					if ( ! empty( $comment->comment_post_ID ) ) {
						self::clear_cache( $comment->comment_post_ID );
					}
				},
				10,
				2
			);
			add_action(
				'edit_comment',
				function ( $id ) {
					$c = get_comment( $id );
					if ( $c && ! empty( $c->comment_post_ID ) ) {
						self::clear_cache( $c->comment_post_ID );
					}
				}
			);
			add_action(
				'deleted_comment',
				function ( $id, $comment ) {
					unset( $id );
					if ( ! empty( $comment->comment_post_ID ) ) {
						self::clear_cache( $comment->comment_post_ID );
					}
				},
				10,
				2
			);
			// Meta produit (Judge.me/Yotpo/... rafraichissent des post_meta).
			add_action(
				'updated_post_meta',
				function ( $meta_id, $object_id, $meta_key ) {
					unset( $meta_id );
					if ( self::is_provider_meta_key( (string) $meta_key ) ) {
						self::clear_cache( $object_id );
					}
				},
				10,
				3
			);
			add_action(
				'added_post_meta',
				function ( $meta_id, $object_id, $meta_key ) {
					unset( $meta_id );
					if ( self::is_provider_meta_key( (string) $meta_key ) ) {
						self::clear_cache( $object_id );
					}
				},
				10,
				3
			);
		}

		/**
		 * La cle post_meta appartient-elle a un fournisseur d'avis suivi ?
		 *
		 * @param  string $key meta_key.
		 * @return bool
		 */
		private static function is_provider_meta_key( $key ) {
			foreach ( self::meta_providers() as $p ) {
				if ( $p[0] === $key || $p[1] === $key ) {
					return true;
				}
			}
			return false;
		}
	}
}

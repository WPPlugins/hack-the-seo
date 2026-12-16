<?php
/**
 * HTS QAPage Detector (free) - porte du plugin payant.
 *
 * Detecte des sections question/reponse dans le contenu (titres H2/H3 en
 * question suivis d'une reponse, blocs <details><summary>) et FOURNIT une
 * structure QAPage. QAPage est particulierement utile en 2026 pour le GEO
 * (citations ChatGPT / Perplexity). 100% LOCAL : lecture du post_content,
 * aucune requete sortante.
 *
 * DISCIPLINE "UNE SEULE SOURCE" (identique au Reviews Detector) : ce module
 * NE produit PAS de JSON-LD par lui-meme et n'accroche AUCUN hook front. Il
 * expose une detection que HTS_Schema_Markup consomme comme UNE source, via un
 * point d'integration unique (maybe_attach_detected_qapage) place avant
 * output_graph. Ainsi il n'y a jamais deux QAPage, ni un QAPage en doublon
 * d'une FAQPage : le graphe schema.org de la page reste unique.
 *
 * FR-2 (cohabitation) : le plugin payant declare une classe HTS_QAPage_Detector
 * (superset, qui elle emet son propre bloc via wp_head). La garde class_exists
 * evite tout "Cannot redeclare". Le free ne charge ses modules que payant
 * inactif : dans le free, l'unique emetteur reste HTS_Schema_Markup.
 *
 * PHP 7.4 strict : pas de match/enum/nullsafe/named-args.
 *
 * @package Hack_The_SEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HTSFree_QAPage_Detector' ) ) {

	class HTSFree_QAPage_Detector {

		/** @var array<int,bool> v1.1.18 : contenus dont la FAQPage est deja emise (requete en cours). */
		private static $faqpage_injected = array();

		/**
		 * v1.1.18 : note qu'une FAQPage vient d'etre emise pour ce contenu.
		 *
		 * @param int $post_id ID du contenu.
		 * @return void
		 */
		public static function mark_faqpage_injected( $post_id ) {
			self::$faqpage_injected[ (int) $post_id ] = true;
		}

		/**
		 * Detecte les paires question/reponse d'un contenu.
		 *
		 * @param  int $post_id ID du contenu.
		 * @return array Liste de paires ; array() si rien d'exploitable.
		 */
		public static function detect_qa_sections( $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post || 'publish' !== $post->post_status ) {
				return array();
			}
			// v1.1.24 : respecte la page reservee aux membres (meme regle que le balisage
			// principal) : ses reponses ne partent pas dans le code de la page.
			if ( function_exists( 'htsfree_contenu_reserve' ) && htsfree_contenu_reserve( $post ) ) {
				return array();
			}

			$content        = $post->post_content;
			$qa_pairs       = array();
			$seen_questions = array(); // Dedup normalise entre les deux boucles.

			// Boucle 1 : H2/H3 finissant par "?" (format historique).
			preg_match_all( '/<h[23][^>]*>(.*?)<\/h[23]>(.*?)(?=<h[23]|$)/si', $content, $matches, PREG_SET_ORDER );

			foreach ( $matches as $m ) {
				$heading = wp_strip_all_tags( $m[1] );
				if ( ! self::is_question( $heading ) ) {
					continue;
				}

				$body       = $m[2];
				$first_para = '';
				if ( preg_match( '/<p[^>]*>(.*?)<\/p>/si', $body, $pm ) ) {
					$first_para = wp_strip_all_tags( $pm[1] );
				} else {
					$first_para = wp_trim_words( htsfree_html_to_text( $body ), 40 ); // v1.1.18 : sans mots colles.
				}

				if ( ! empty( $first_para ) && mb_strlen( $first_para ) > 20 ) {
					$q_clean = self::clean_question( $heading );
					$q_key   = mb_strtolower( trim( $q_clean ) );
					if ( isset( $seen_questions[ $q_key ] ) ) {
						continue;
					}
					$seen_questions[ $q_key ] = true;
					$qa_pairs[]               = array(
						'question'      => $q_clean,
						'answer'        => $first_para,
						'answer_length' => mb_strlen( $first_para ),
						'quality_score' => self::score_qa_pair( $heading, $first_para ),
						'source'        => 'heading',
					);
				}
			}

			// Boucle 2 : <details><summary>Q</summary>R</details>. Certains
			// generateurs produisent la FAQ dans ce format au lieu de <h2>?<p>.
			preg_match_all(
				'/<details[^>]*>\s*<summary[^>]*>(.*?)<\/summary>(.*?)<\/details>/si',
				$content,
				$details_matches,
				PREG_SET_ORDER
			);
			foreach ( $details_matches as $dm ) {
				$heading = wp_strip_all_tags( $dm[1] );
				if ( ! self::is_question( $heading ) ) {
					continue;
				}
				$body_raw   = $dm[2];
				$first_para = '';
				if ( preg_match( '/<p[^>]*>(.*?)<\/p>/si', $body_raw, $pm ) ) {
					$first_para = wp_strip_all_tags( $pm[1] );
				} else {
					$first_para = wp_trim_words( htsfree_html_to_text( $body_raw ), 40 ); // v1.1.18 : sans mots colles.
				}
				if ( ! empty( $first_para ) && mb_strlen( $first_para ) > 20 ) {
					$q_clean = self::clean_question( $heading );
					$q_key   = mb_strtolower( trim( $q_clean ) );
					if ( isset( $seen_questions[ $q_key ] ) ) {
						continue; // Dedup vs format heading.
					}
					$seen_questions[ $q_key ] = true;
					$qa_pairs[]               = array(
						'question'      => $q_clean,
						'answer'        => $first_para,
						'answer_length' => mb_strlen( $first_para ),
						'quality_score' => self::score_qa_pair( $heading, $first_para ),
						'source'        => 'details_summary',
					);
				}
			}

			return $qa_pairs;
		}

		/**
		 * Construit le noeud QAPage d'un contenu, ou null si moins de 2 paires.
		 *
		 * Regle : un QAPage n'est JAMAIS emis avec 0 (ni 1) paire question/reponse.
		 * Chaque paire = une entite Question distincte avec sa acceptedAnswer.
		 *
		 * @param  int $post_id ID du contenu.
		 * @return array|null   Noeud QAPage, ou null.
		 */
		public static function build_qapage_jsonld( $post_id ) {
			// v1.1.18 : pas de FAQ sans section FAQ. Deux intertitres qui finissent par
			// « ? » dans un article ordinaire ne font pas une FAQ.
			$post = get_post( $post_id );
			if ( ! $post || ! self::has_faq_marker( $post->post_title, $post->post_content ) ) {
				return null;
			}
			$qa_pairs = self::detect_qa_sections( $post_id );
			if ( count( $qa_pairs ) < 2 ) {
				return null;
			}

			$post = get_post( $post_id );
			if ( ! $post ) {
				return null;
			}

			$author_name = get_the_author_meta( 'display_name', $post->post_author );
			$main_entity = array();
			foreach ( $qa_pairs as $pair ) {
				$main_entity[] = array(
					'@type'          => 'Question',
					'name'           => $pair['question'],
					'text'           => $pair['question'],
					'acceptedAnswer' => array(
						'@type'  => 'Answer',
						'text'   => $pair['answer'],
						'author' => array( '@type' => 'Person', 'name' => $author_name ),
					),
				);
			}

			return array(
				'@context'      => 'https://schema.org',
				'@type'         => 'QAPage',
				'mainEntity'    => $main_entity,
				'url'           => get_permalink( $post_id ),
				'name'          => $post->post_title,
				'datePublished' => get_the_date( 'c', $post ),
				'dateModified'  => get_the_modified_date( 'c', $post ),
			);
		}

		/**
		 * Une FAQPage est-elle deja injectee/presente pour ce contenu ?
		 *
		 * Publique (le payant la garde privee) : elle est consommee par le point
		 * d'integration de HTS_Schema_Markup pour eviter un QAPage en doublon.
		 *
		 * @param  int $post_id ID du contenu.
		 * @return bool
		 */
		public static function has_faqpage_injected( $post_id ) {
			// Drapeau interne (pose par HTS_Schema_Markup quand une FAQPage est detectee).
			// v1.1.18 : drapeau de la requete en cours, plus un transient ecrit en base a
			// chaque page vue.
			if ( isset( self::$faqpage_injected[ (int) $post_id ] ) ) {
				return true;
			}
			// Plugins FAQ tiers.
			if ( class_exists( 'WPSEO_FAQ_Block' ) ) {
				return true; // Bloc FAQ Yoast.
			}
			if ( function_exists( 'faq_schema_init' ) ) {
				return true; // Plugin FAQ Schema.
			}
			// FAQPage JSON-LD inline (contenu manuel / widget builder rendu dans
			// post_content). On exige que "FAQPage" apparaisse A L'INTERIEUR d'un
			// bloc JSON-LD structure, pas juste en prose : un article de blog
			// qui *mentionne* FAQPage/ld+json en texte ne doit PAS voir son QAPage
			// supprime a tort (sur-suppression).
			$post = get_post( $post_id );
			if ( $post && false !== stripos( $post->post_content, 'application/ld+json' )
				&& preg_match_all( '#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $post->post_content, $m ) ) {
				foreach ( $m[1] as $block ) {
					if ( false !== stripos( $block, 'FAQPage' ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * Un texte ressemble-t-il a une question ?
		 *
		 * @param  string $text Libelle brut.
		 * @return bool
		 */
		/**
		 * v1.1.18 : le contenu annonce-t-il une FAQ ? Titre du contenu, ou un
		 * intertitre, qui nomme la FAQ (FAQ, questions frequentes, frequently asked
		 * questions... dans les langues livrees).
		 *
		 * @param string $title   Titre du contenu.
		 * @param string $content HTML du contenu.
		 * @return bool
		 */
		public static function has_faq_marker( $title, $content ) {
			$re = '/(?<![\p{L}\p{N}])(faq|frequently\s+asked|questions?\s+(?:fr[ée]quentes?|et\s+r[ée]ponses?|and\s+answers)|q\s*&(?:amp;)?\s*a|h[äa]ufig\s+gestellte|h[äa]ufige\s+fragen|preguntas\s+frecuentes|domande\s+frequenti|perguntas\s+frequentes)(?![\p{L}\p{N}])/iu';
			if ( preg_match( $re, wp_strip_all_tags( (string) $title ) ) ) {
				return true;
			}
			if ( preg_match_all( '/<h[1-6][^>]*>(.*?)<\/h[1-6]>/si', (string) $content, $h ) ) {
				foreach ( $h[1] as $titre ) {
					if ( preg_match( $re, wp_strip_all_tags( $titre ) ) ) {
						return true;
					}
				}
			}
			return false;
		}

		private static function is_question( $text ) {
			if ( '?' === substr( trim( $text ), -1 ) ) {
				return true;
			}
			if ( preg_match( '/^(q\s*[:.]\s*|question\s*[:.]\s*)/i', $text ) ) {
				return true;
			}
			$qw    = array( 'comment ', 'pourquoi ', 'quelle ', 'quel ', 'que ', 'quand ', 'how ', 'why ', 'what ', 'when ', 'where ', 'who ' );
			$lower = mb_strtolower( trim( $text ) );
			foreach ( $qw as $w ) {
				if ( 0 === strpos( $lower, $w ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Nettoie un libelle de question (retire "Q:" et garantit le "?").
		 *
		 * @param  string $text Libelle brut.
		 * @return string
		 */
		private static function clean_question( $text ) {
			$text = preg_replace( '/^(q\s*[:.]\s*|question\s*[:.]\s*)/i', '', $text );
			$text = trim( $text );
			if ( '?' !== substr( $text, -1 ) ) {
				$text .= ' ?';
			}
			return $text;
		}

		/**
		 * Score heuristique d'une paire question/reponse (0-100).
		 *
		 * @param  string $q Question.
		 * @param  string $a Reponse.
		 * @return int
		 */
		private static function score_qa_pair( $q, $a ) {
			$score = 50;
			if ( mb_strlen( $q ) >= 30 && mb_strlen( $q ) <= 120 ) {
				$score += 15;
			}
			if ( mb_strlen( $a ) >= 50 && mb_strlen( $a ) <= 500 ) {
				$score += 20;
			}
			if ( substr_count( $a, '.' ) >= 2 ) {
				$score += 10;
			}
			if ( false !== strpos( $q, '?' ) ) {
				$score += 5;
			}
			return min( 100, $score );
		}
	}
}

<?php
/**
 * HTS Term Meta — édition du Meta Title / Meta Description sur les écrans
 * d'édition de CATÉGORIE, ÉTIQUETTE et toute taxonomie publique.
 *
 * Le chemin de LECTURE existe déjà : class-hts-meta-tags.php sort le title et la
 * description des archives de terme depuis get_term_meta( $id, '_hts_meta_title' )
 * et '_hts_meta_description' (avec repli sur la description du terme). Ce module
 * n'ajoute QUE le chemin d'écriture : deux champs sur l'écran d'édition du terme
 * et leur sauvegarde. Aucune sortie front n'est modifiée.
 *
 * Clés de term meta (identiques à celles déjà lues par le front, prefixe _hts_) :
 *   _hts_meta_title
 *   _hts_meta_description
 *
 * 100 % local. Écran WordPress natif (table d'édition de terme), pas de nouvelle
 * page ni d'AJAX.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Term_Meta {

	const META_TITLE = '_hts_meta_title';
	const META_DESC  = '_hts_meta_description';
	const NONCE      = 'htsfree_term_meta_save';

	/**
	 * Longueurs de référence (indicatives, non contraignantes) pour les compteurs.
	 */
	const TITLE_MAX = 60;
	const DESC_MAX  = 160;

	public function init() {
		// Les taxonomies personnalisées ne sont enregistrées qu'au hook `init`.
		// On branche donc nos hooks une fois toutes les taxonomies connues.
		add_action( 'init', array( $this, 'register_taxonomy_hooks' ), 20 );
	}

	/**
	 * Accroche les champs (rendu) et la sauvegarde sur chaque taxonomie publique
	 * dotée d'une UI. La sauvegarde `edited_{taxonomy}` reste branchée hors admin
	 * par sécurité (mises à jour programmatiques), mais elle est gardée par nonce
	 * + capability, donc inerte sans soumission légitime du formulaire.
	 */
	public function register_taxonomy_hooks() {
		$taxonomies = get_taxonomies( array( 'public' => true ), 'objects' );
		foreach ( $taxonomies as $tax ) {
			if ( empty( $tax->show_ui ) ) {
				continue;
			}
			add_action( "{$tax->name}_edit_form_fields", array( $this, 'render_fields' ), 20, 2 );
			add_action( "edited_{$tax->name}", array( $this, 'save_fields' ), 10, 2 );
		}
	}

	/**
	 * Rend les champs Meta Title / Meta Description sous le formulaire d'édition
	 * du terme (table WP native : lignes <tr class="form-field">).
	 *
	 * @param WP_Term $term     Terme en cours d'édition.
	 * @param string  $taxonomy Slug de la taxonomie.
	 */
	public function render_fields( $term, $taxonomy ) {
		if ( ! ( $term instanceof WP_Term ) ) {
			return;
		}
		$title = (string) get_term_meta( $term->term_id, self::META_TITLE, true );
		$desc  = (string) get_term_meta( $term->term_id, self::META_DESC, true );

		wp_nonce_field( self::NONCE, 'htsfree_term_meta_nonce' );
		?>
		<tr class="form-field">
			<th scope="row" colspan="2" style="padding-bottom:0">
				<h2 style="margin:18px 0 0;font-size:14px"><?php esc_html_e( 'Hack The SEO', 'hack-the-seo' ); ?></h2>
				<p class="description" style="font-weight:400">
					<?php esc_html_e( 'How this archive page appears in search results and to AI assistants. Leave empty to use the term name and description.', 'hack-the-seo' ); ?>
				</p>
			</th>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="hts_term_meta_title"><?php esc_html_e( 'Meta title', 'hack-the-seo' ); ?></label></th>
			<td>
				<input name="hts_term_meta_title" id="hts_term_meta_title" type="text" value="<?php echo esc_attr( $title ); ?>" class="regular-text" style="width:95%" maxlength="200" data-hts-count="<?php echo (int) self::TITLE_MAX; ?>">
				<p class="description">
					<?php
					printf(
						/* translators: %d: recommended maximum number of characters. */
						esc_html__( 'Recommended: up to %d characters. Empty falls back to the term name.', 'hack-the-seo' ),
						(int) self::TITLE_MAX
					);
					?>
					<span class="hts-term-count" data-for="hts_term_meta_title"></span>
				</p>
			</td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="hts_term_meta_description"><?php esc_html_e( 'Meta description', 'hack-the-seo' ); ?></label></th>
			<td>
				<textarea name="hts_term_meta_description" id="hts_term_meta_description" rows="3" class="large-text" maxlength="320" data-hts-count="<?php echo (int) self::DESC_MAX; ?>"><?php echo esc_textarea( $desc ); ?></textarea>
				<p class="description">
					<?php
					printf(
						/* translators: %d: recommended maximum number of characters. */
						esc_html__( 'Recommended: up to %d characters. Empty falls back to the term description.', 'hack-the-seo' ),
						(int) self::DESC_MAX
					);
					?>
					<span class="hts-term-count" data-for="hts_term_meta_description"></span>
				</p>
			</td>
		</tr>
		<tr class="form-field">
			<td colspan="2" style="padding-top:0">
				<?php
				$hts_term_meta_js = <<<'HTSJS'
				( function () {
					function bind( id ) {
						var el = document.getElementById( id );
						if ( ! el ) { return; }
						var out = document.querySelector( '.hts-term-count[data-for="' + id + '"]' );
						if ( ! out ) { return; }
						var rec = parseInt( el.getAttribute( 'data-hts-count' ), 10 ) || 0;
						function upd() {
							var n = el.value.length;
							out.textContent = ' — ' + n + ( rec ? ' / ' + rec : '' );
							out.style.color = ( rec && n > rec ) ? '#b32d2e' : '#646970';
						}
						el.addEventListener( 'input', upd );
						upd();
					}
					bind( 'hts_term_meta_title' );
					bind( 'hts_term_meta_description' );
				} )();
HTSJS;
				htsfree_inline_js( $hts_term_meta_js );
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Sauvegarde les champs. Gardé par nonce + capability `edit_term`.
	 *
	 * @param int $term_id ID du terme.
	 * @param int $tt_id   Term taxonomy ID (non utilisé).
	 */
	public function save_fields( $term_id, $tt_id = 0 ) {
		unset( $tt_id );
		// Nonce : la présence du champ est la preuve d'une soumission de NOTRE
		// formulaire. Absent = mise à jour programmatique / autre écran → on sort.
		if ( ! isset( $_POST['htsfree_term_meta_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['htsfree_term_meta_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}

		// Meta title.
		if ( isset( $_POST['hts_term_meta_title'] ) ) {
			$title = sanitize_text_field( wp_unslash( $_POST['hts_term_meta_title'] ) );
			if ( '' === $title ) {
				delete_term_meta( $term_id, self::META_TITLE );
			} else {
				update_term_meta( $term_id, self::META_TITLE, $title );
			}
		}

		// Meta description.
		if ( isset( $_POST['hts_term_meta_description'] ) ) {
			$desc = sanitize_textarea_field( wp_unslash( $_POST['hts_term_meta_description'] ) );
			if ( '' === $desc ) {
				delete_term_meta( $term_id, self::META_DESC );
			} else {
				update_term_meta( $term_id, self::META_DESC, $desc );
			}
		}
	}
}

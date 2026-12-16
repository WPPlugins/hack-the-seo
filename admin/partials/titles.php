<?php
/*
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
 *
 * Ce fichier n'est JAMAIS charge a la portee globale : il est inclus par
 * htsfree_render_partial() (hack-the-seo.php), depuis l'interieur d'une fonction.
 * Ses variables sont locales a cet appel.
 */

/**
 * Hack The SEO — ecran « Titres et descriptions » (v1.1.24).
 *
 * Les pages dont le titre ou la description peut gagner des clics, la plus utile d'abord.
 * Marche sans Google (longueurs, doublons, mot-cle declare). Avec un export de la Search
 * Console envoye ici par l'administrateur, la liste se fonde sur les vraies recherches :
 * pages vues mais peu cliquees, requete principale absente du titre, pages proches de la
 * premiere page. Le fichier est lu sur le site et n'est envoye nulle part.
 *
 * @package HackTheSEO
 */

defined( 'ABSPATH' ) || exit;

if ( ! current_user_can( 'manage_options' ) ) {
	wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hack-the-seo' ) );
}
if ( ! class_exists( 'HTSFree_DS' ) || ! class_exists( 'HTSFree_Search_Data' ) ) {
	echo '<div class="wrap"><p>' . esc_html__( 'This screen is not available.', 'hack-the-seo' ) . '</p></div>';
	return;
}
if ( ! wp_style_is( 'htsfree-ds-tokens', 'enqueued' ) ) {
	HTSFree_DS::css();
}

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture d'un filtre d'affichage, aucune action.
$hts_refresh = isset( $_GET['refresh'] ) && '1' === sanitize_key( wp_unslash( $_GET['refresh'] ) );
$hts_list    = HTSFree_Search_Data::review_list( ! $hts_refresh );
$hts_items   = $hts_list['items'];
$hts_summary = HTSFree_Search_Data::summary();
$hts_notice  = get_transient( 'htsfree_sc_notice_' . get_current_user_id() );
if ( $hts_notice ) {
	delete_transient( 'htsfree_sc_notice_' . get_current_user_id() );
}
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- lecture d'un filtre d'affichage, aucune action.
$hts_filter = isset( $_GET['filtre'] ) ? sanitize_key( wp_unslash( $_GET['filtre'] ) ) : 'all';
if ( 'google' === $hts_filter ) {
	$hts_items = array_values(
		array_filter(
			$hts_items,
			function ( $i ) {
				return $i['impressions'] > 0;
			}
		)
	);
} elseif ( 'dup' === $hts_filter ) {
	$hts_items = array_values(
		array_filter(
			$hts_items,
			function ( $i ) {
				foreach ( $i['issues'] as $is ) {
					if ( in_array( $is['type'], array( 'dup_title', 'dup_desc' ), true ) ) {
						return true;
					}
				}
				return false;
			}
		)
	);
}
$hts_per    = 30;
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- pagination d'affichage.
$hts_paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
$hts_total  = count( $hts_items );
$hts_pages  = max( 1, (int) ceil( $hts_total / $hts_per ) );
$hts_paged  = min( $hts_paged, $hts_pages );
$hts_slice  = array_slice( $hts_items, ( $hts_paged - 1 ) * $hts_per, $hts_per );
$hts_base   = admin_url( 'admin.php?page=htsfree-titles' );
$hts_uncov  = HTSFree_Search_Data::uncovered_queries( 12 );

$hts_css = <<<'HTSCSS'
.hts-tt-row{padding:16px 18px;border-bottom:1px solid var(--hts-border)}
.hts-tt-row:last-child{border-bottom:0}
.hts-tt-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px}
.hts-tt-name{font-weight:600;font-size:14px;color:var(--hts-text)}
.hts-tt-serp{margin:8px 0 6px;padding:10px 12px;border-radius:8px;background:var(--hts-surface);font-family:arial,sans-serif}
.hts-tt-serp-t{color:#1a0dab;font-size:16px;line-height:1.3}
.hts-tt-serp-d{color:#4d5156;font-size:13px;line-height:1.45;margin-top:3px}
.hts-tt-issues{margin:6px 0 0;padding-left:18px;font-size:13px;color:var(--hts-text-2);line-height:1.5}
.hts-tt-kpis{display:flex;gap:14px;font-size:12px;color:var(--hts-text-3);margin-top:6px;flex-wrap:wrap}
.hts-tt-filters{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px}
.hts-tt-filters a{padding:6px 12px;border-radius:20px;font-size:12px;font-weight:600;text-decoration:none;border:1.5px solid var(--hts-border);color:var(--hts-text-2)}
.hts-tt-filters a.on{background:var(--hts-accent);border-color:transparent;color:#fff}
.hts-tt-steps{margin:8px 0 12px 18px;font-size:13px;line-height:1.6;color:var(--hts-text-2)}
/* Ecart entre les cartes de l'ecran : card_section() n'en pose aucun. */
.hts-ds-page > .hts-ds-card + .hts-ds-card{margin-top:20px}
HTSCSS;
htsfree_inline_css( $hts_css );

HTSFree_DS::out( HTSFree_DS::page_open( true ) );
HTSFree_DS::out(
	HTSFree_DS::hero(
		__( 'Titles & descriptions', 'hack-the-seo' ),
		__( 'Your title and description are what people read in Google before they click. Here are the pages where a better one can bring more visits, the most useful first.', 'hack-the-seo' )
	)
);

if ( is_array( $hts_notice ) && ! empty( $hts_notice['message'] ) ) {
	HTSFree_DS::out( HTSFree_DS::alert( esc_html( $hts_notice['message'] ), ! empty( $hts_notice['ok'] ) ? 'success' : 'warning' ) );
}

/* ── Donnees de la Search Console (facultatif) ── */
ob_start();
if ( ! empty( $hts_summary['imported_at'] ) ) {
	$hts_age = (int) floor( ( time() - (int) $hts_summary['imported_at'] ) / DAY_IN_SECONDS );
	echo '<p style="margin:0 0 10px;font-size:13px">';
	echo esc_html(
		sprintf(
			/* translators: %s: number of pages. */
			_n( 'Google figures for %s page of this site.', 'Google figures for %s pages of this site.', (int) $hts_summary['matched'], 'hack-the-seo' ),
			number_format_i18n( (int) $hts_summary['matched'] )
		)
	);
	echo ' ' . esc_html(
		0 === $hts_age
			? __( 'Imported today.', 'hack-the-seo' )
			/* translators: %s: number of days. */
			: sprintf( _n( 'Imported %s day ago.', 'Imported %s days ago.', $hts_age, 'hack-the-seo' ), number_format_i18n( $hts_age ) )
	);
	if ( $hts_age > 35 ) {
		echo ' ' . esc_html__( 'Send a fresh export to keep the list accurate.', 'hack-the-seo' );
	}
	echo '</p>';
} else {
	echo '<p style="margin:0 0 6px;font-size:13px">' . esc_html__( 'Optional. The list already works without it. With your Search Console figures, it shows which pages Google displays but people skip, and the searches each page really appears for.', 'hack-the-seo' ) . '</p>';
}
echo '<ol class="hts-tt-steps">';
echo '<li>' . esc_html__( 'In Google Search Console, open Performance (Search results), choose the last 3 months.', 'hack-the-seo' ) . '</li>';
echo '<li>' . esc_html__( 'Click Export, then Download CSV. Google gives you a ZIP file.', 'hack-the-seo' ) . '</li>';
echo '<li>' . esc_html__( 'Send that ZIP file here, as it is. A CSV with a search and a page column (from Looker Studio or a spreadsheet add-on) also works and gives the main search of each page.', 'hack-the-seo' ) . '</li>';
echo '</ol>';
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
	<input type="hidden" name="action" value="htsfree_sc_import">
	<?php wp_nonce_field( 'htsfree_sc_import' ); ?>
	<input type="file" name="htsfree_sc_file" accept=".zip,.csv,.tsv,.txt" required>
	<?php HTSFree_DS::out( HTSFree_DS::button( __( 'Import the file', 'hack-the-seo' ), 'primary', 'sm', array( 'type' => 'submit' ) ) ); ?>
</form>
<p style="margin:10px 0 0;font-size:12px;color:var(--hts-text-3)"><?php esc_html_e( 'The file is read on your site, then discarded. Only the figures per page are kept. Nothing is sent to Hack The SEO or anyone else.', 'hack-the-seo' ); ?></p>
<?php if ( ! empty( $hts_summary['imported_at'] ) ) : ?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px">
	<input type="hidden" name="action" value="htsfree_sc_forget">
	<?php wp_nonce_field( 'htsfree_sc_forget' ); ?>
	<?php HTSFree_DS::out( HTSFree_DS::button( __( 'Delete the imported data', 'hack-the-seo' ), 'ghost', 'sm', array( 'type' => 'submit' ) ) ); ?>
</form>
<?php endif; ?>
<?php
$hts_sc_body = (string) ob_get_clean();
HTSFree_DS::out( HTSFree_DS::card_section( __( 'Your Google figures (Search Console)', 'hack-the-seo' ), $hts_sc_body ) );

/* ── La liste ── */
ob_start();
echo '<div class="hts-tt-filters" style="padding:14px 18px 0">';
$hts_filters = array(
	'all'    => __( 'All', 'hack-the-seo' ),
	'google' => __( 'Seen in Google', 'hack-the-seo' ),
	'dup'    => __( 'Duplicates', 'hack-the-seo' ),
);
foreach ( $hts_filters as $hts_k => $hts_l ) {
	printf(
		'<a href="%s" class="%s">%s</a>',
		esc_url( add_query_arg( 'filtre', $hts_k, $hts_base ) ),
		$hts_k === $hts_filter ? 'on' : '',
		esc_html( $hts_l )
	);
}
echo '</div>';

if ( empty( $hts_slice ) ) {
	HTSFree_DS::out(
		HTSFree_DS::empty_state(
			__( 'Nothing to review here', 'hack-the-seo' ),
			__( 'Every page checked has a title and description of the right length, with no duplicate.', 'hack-the-seo' )
		)
	);
}
foreach ( $hts_slice as $hts_it ) {
	echo '<div class="hts-tt-row">';
	echo '<div class="hts-tt-head"><div><div class="hts-tt-name">' . esc_html( $hts_it['name'] ) . '</div>';
	echo '<a href="' . esc_url( $hts_it['url'] ) . '" target="_blank" rel="noopener" style="font-size:12px;color:var(--hts-text-3);text-decoration:none">' . esc_html( $hts_it['url'] ) . '</a></div>';
	if ( '' !== $hts_it['edit'] ) {
		echo '<a class="hts-ds-btn hts-ds-btn--sm" href="' . esc_url( $hts_it['edit'] ) . '">' . esc_html__( 'Edit title and description', 'hack-the-seo' ) . '</a>';
	}
	echo '</div>';
	echo '<div class="hts-tt-serp"><div class="hts-tt-serp-t">' . esc_html( mb_strimwidth( $hts_it['title'], 0, 70, '…', 'UTF-8' ) ) . '</div>';
	echo '<div class="hts-tt-serp-d">' . ( '' !== $hts_it['desc'] ? esc_html( mb_strimwidth( $hts_it['desc'], 0, 165, '…', 'UTF-8' ) ) : '<em>' . esc_html__( '(extract of the page)', 'hack-the-seo' ) . '</em>' ) . '</div></div>';
	echo '<ul class="hts-tt-issues">';
	foreach ( $hts_it['issues'] as $hts_is ) {
		echo '<li>' . esc_html( $hts_is['text'] ) . '</li>';
	}
	echo '</ul>';
	if ( $hts_it['impressions'] > 0 ) {
		echo '<div class="hts-tt-kpis">';
		/* translators: %s: number of views in Google. */
		echo '<span>' . esc_html( sprintf( _n( '%s view in Google', '%s views in Google', (int) $hts_it['impressions'], 'hack-the-seo' ), number_format_i18n( $hts_it['impressions'] ) ) ) . '</span>';
		/* translators: %s: number of clicks. */
		echo '<span>' . esc_html( sprintf( _n( '%s click', '%s clicks', (int) $hts_it['clicks'], 'hack-the-seo' ), number_format_i18n( $hts_it['clicks'] ) ) ) . '</span>';
		/* translators: %s: average position. */
		echo '<span>' . esc_html( sprintf( __( 'position %s', 'hack-the-seo' ), number_format_i18n( $hts_it['position'], 1 ) ) ) . '</span>';
		if ( '' !== $hts_it['query'] ) {
			/* translators: %s: main Google search. */
			echo '<span>' . esc_html( sprintf( __( 'main search: "%s"', 'hack-the-seo' ), $hts_it['query'] ) ) . '</span>';
		}
		echo '</div>';
	}
	echo '</div>';
}
if ( $hts_pages > 1 ) {
	echo '<div style="padding:12px 18px;display:flex;gap:8px;align-items:center;font-size:13px">';
	if ( $hts_paged > 1 ) {
		echo '<a href="' . esc_url( add_query_arg( array( 'filtre' => $hts_filter, 'paged' => $hts_paged - 1 ), $hts_base ) ) . '">' . esc_html__( 'Previous page', 'hack-the-seo' ) . '</a>';
	}
	/* translators: 1: current page, 2: number of pages. */
	echo '<span>' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'hack-the-seo' ), $hts_paged, $hts_pages ) ) . '</span>';
	if ( $hts_paged < $hts_pages ) {
		echo '<a href="' . esc_url( add_query_arg( array( 'filtre' => $hts_filter, 'paged' => $hts_paged + 1 ), $hts_base ) ) . '">' . esc_html__( 'Next page', 'hack-the-seo' ) . '</a>';
	}
	echo '</div>';
}
$hts_list_body = (string) ob_get_clean();
HTSFree_DS::out(
	HTSFree_DS::card_section(
		/* translators: %s: number of pages to review. */
		sprintf( _n( '%s page to review', '%s pages to review', $hts_total, 'hack-the-seo' ), number_format_i18n( $hts_total ) ),
		$hts_list_body,
		sprintf(
			/* translators: %s: number of pages checked. */
			__( '%s published pages checked (pages hidden from Google and members-only pages are left out).', 'hack-the-seo' ),
			number_format_i18n( (int) $hts_list['scanned'] )
		),
		'<a class="hts-ds-btn hts-ds-btn--sm hts-ds-btn--ghost" href="' . esc_url( add_query_arg( 'refresh', '1', $hts_base ) ) . '">' . esc_html__( 'Check again', 'hack-the-seo' ) . '</a>'
	)
);

/* ── Recherches sans page dediee ── */
if ( ! empty( $hts_uncov ) ) {
	$hts_rows = array();
	foreach ( $hts_uncov as $hts_q ) {
		$hts_rows[] = array(
			esc_html( $hts_q['q'] ),
			esc_html( number_format_i18n( (int) $hts_q['i'] ) ),
			esc_html( number_format_i18n( (int) $hts_q['c'] ) ),
			esc_html( number_format_i18n( (float) $hts_q['p'], 1 ) ),
		);
	}
	HTSFree_DS::out(
		HTSFree_DS::card_section(
			__( 'Searches with no page of their own', 'hack-the-seo' ),
			HTSFree_DS::table(
				array( __( 'Google search', 'hack-the-seo' ), __( 'Views', 'hack-the-seo' ), __( 'Clicks', 'hack-the-seo' ), __( 'Position', 'hack-the-seo' ) ),
				$hts_rows,
				array( 'left', 'right', 'right', 'right' )
			),
			__( 'Google already shows your site for these searches, but no page title contains all their words. Each one is an idea for a page, or for a section of an existing page.', 'hack-the-seo' )
		)
	);
}

HTSFree_DS::out( HTSFree_DS::footer() );
HTSFree_DS::out( HTSFree_DS::page_close() );

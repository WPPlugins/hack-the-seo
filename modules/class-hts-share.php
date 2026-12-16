<?php
/**
 * Partager ses chiffres de robots IA — v1.1.24.
 *
 * Une carte de l'ecran « Visites IA » propose de publier ses propres chiffres
 * sur LinkedIn ou X, de copier le texte, ou de telecharger une image prete a
 * poster. C'est le levier de bouche-a-oreille du gratuit : presque personne ne
 * sait que GPTBot ou ClaudeBot lisent son site, et un chiffre reel, publie par
 * le proprietaire du site, interpelle ses lecteurs.
 *
 * Conformite wordpress.org : RIEN ne part du site. Les boutons sont de simples
 * liens que l'administrateur choisit de suivre ; l'image est dessinee dans son
 * navigateur (canvas) et enregistree sur son poste. Aucune requete sortante,
 * aucun lien ajoute au site public, aucune sollicitation hors de nos ecrans.
 * Le texte reste modifiable avant publication.
 *
 * @package HackTheSEO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HTSFree_Share {

	/**
	 * Carte de partage.
	 *
	 * @param int    $passages Passages de robots IA sur la periode.
	 * @param string $periode  Libelle de la periode (« 30 days »...).
	 * @param array  $robots   Robots IA de la periode : slug => array{count,label}.
	 */
	public static function carte( $passages, $periode, $robots ) {
		$passages = (int) $passages;
		if ( $passages < 1 ) {
			return;
		}

		// Trois robots au plus, du plus actif au moins actif.
		$robots = is_array( $robots ) ? $robots : array();
		uasort(
			$robots,
			function ( $a, $b ) {
				return (int) ( $b['count'] ?? 0 ) - (int) ( $a['count'] ?? 0 );
			}
		);
		$top = array();
		foreach ( array_slice( $robots, 0, 3, true ) as $robot ) {
			$label = trim( (string) ( $robot['label'] ?? '' ) );
			if ( '' !== $label ) {
				$top[] = array(
					'label' => $label,
					'count' => (int) ( $robot['count'] ?? 0 ),
				);
			}
		}
		$noms = implode( ', ', wp_list_pluck( $top, 'label' ) );

		$texte = sprintf(
			/* translators: 1: number of AI crawler passages, 2: period (30 days...). */
			_n(
				'AI crawlers read my site %1$s time in the last %2$s.',
				'AI crawlers read my site %1$s times in the last %2$s.',
				$passages,
				'hack-the-seo'
			),
			number_format_i18n( $passages ),
			$periode
		);
		if ( '' !== $noms ) {
			/* translators: %s: comma-separated names of AI crawlers (GPTBot, ClaudeBot...). */
			$texte .= ' ' . sprintf( __( 'Top readers: %s.', 'hack-the-seo' ), $noms );
		}
		$texte .= ' ' . __( 'My analytics saw none of it: these bots do not run JavaScript.', 'hack-the-seo' );
		$texte .= "\n\n" . __( 'Measured with Hack The SEO, a free WordPress plugin:', 'hack-the-seo' );

		$liens = array();
		foreach ( array( 'linkedin', 'x', 'copy' ) as $canal ) {
			$liens[ $canal ] = class_exists( 'HTSFree_Recommend' )
				? HTSFree_Recommend::page_du_plugin( 'share', $canal )
				: 'https://hacktheseo.com/free-wordpress-seo-plugin/';
		}

		$hote = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		// Donnees de l'image : tout est texte, relu par le JS via des attributs.
		$image = array(
			'hote'     => $hote,
			'nombre'   => number_format_i18n( $passages ),
			'titre'    => __( 'AI crawler visits', 'hack-the-seo' ),
			/* translators: %s: period (30 days...). */
			'periode'  => sprintf( __( 'last %s', 'hack-the-seo' ), $periode ),
			'robots'   => array_map(
				function ( $r ) {
					return array( 'label' => $r['label'], 'count' => $r['count'], 'n' => number_format_i18n( $r['count'] ) );
				},
				$top
			),
			'invisible' => __( 'Invisible to JavaScript analytics', 'hack-the-seo' ),
			'pied'     => __( 'Measured with Hack The SEO, free WordPress plugin', 'hack-the-seo' ),
		);

		htsfree_inline_css( self::css() );
		htsfree_inline_js( self::js() );
		?>
		<div class="hts-ds-card hts-share" id="hts-share"
			data-liens="<?php echo esc_attr( wp_json_encode( $liens ) ); ?>"
			data-image="<?php echo esc_attr( wp_json_encode( $image ) ); ?>">
			<div class="hts-share__tete">
				<span class="hts-share__icone" aria-hidden="true"><?php HTSFree_DS::out( HTSFree_DS::icon( 'send', 16, 'var(--hts-geo)' ) ); ?></span>
				<div>
					<p class="hts-share__titre"><?php esc_html_e( 'Share what AI crawlers read on your site', 'hack-the-seo' ); ?></p>
					<p class="hts-share__sous"><?php esc_html_e( 'Most site owners have no idea ChatGPT, Claude or Perplexity read their pages. Your own numbers make a post people stop on. Edit the text, then pick where to post it.', 'hack-the-seo' ); ?></p>
				</div>
			</div>
			<label class="screen-reader-text" for="hts-share-texte"><?php esc_html_e( 'Text of your post', 'hack-the-seo' ); ?></label>
			<textarea id="hts-share-texte" class="hts-share__texte" rows="4"><?php echo esc_textarea( $texte ); ?></textarea>
			<p class="hts-share__lien"><?php esc_html_e( 'A link to the plugin page is added at the end.', 'hack-the-seo' ); ?></p>
			<div class="hts-share__actions">
				<a href="#" class="hts-ds-btn hts-ds-btn--primary hts-share__btn" data-canal="linkedin" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Post on LinkedIn', 'hack-the-seo' ); ?></a>
				<a href="#" class="hts-ds-btn hts-share__btn" data-canal="x" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Post on X', 'hack-the-seo' ); ?></a>
				<button type="button" class="hts-ds-btn hts-share__btn" data-canal="copy"><?php esc_html_e( 'Copy text', 'hack-the-seo' ); ?></button>
				<button type="button" class="hts-ds-btn hts-share__btn" data-canal="image"><?php HTSFree_DS::out( HTSFree_DS::icon( 'download', 14, 'currentColor' ) ); ?> <?php esc_html_e( 'Download image', 'hack-the-seo' ); ?></button>
				<span class="hts-share__statut" role="status" aria-live="polite" data-copie="<?php esc_attr_e( 'Copied. Paste it wherever you like.', 'hack-the-seo' ); ?>" data-image="<?php esc_attr_e( 'Image saved. Attach it to your post.', 'hack-the-seo' ); ?>"></span>
			</div>
			<p class="hts-share__note"><?php esc_html_e( 'Nothing is sent from your site: these buttons open the network in a new tab, and the image is drawn in your browser.', 'hack-the-seo' ); ?></p>
		</div>
		<?php
	}

	/** Styles de la carte. */
	private static function css() {
		return '.hts-share{padding:20px 24px;margin-bottom:20px}'
			. '.hts-share p{margin:0}'
			. '.hts-share__tete{display:flex;gap:12px;align-items:flex-start;margin-bottom:14px}'
			. '.hts-share__icone{flex:none;display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:9px;background:var(--hts-geo-soft)}'
			. '.hts-share__titre{font-size:14px;font-weight:700;color:var(--hts-text);margin-bottom:4px}'
			. '.hts-share__sous{font-size:12px;line-height:1.55;color:var(--hts-text-3)}'
			. '.hts-share__texte{width:100%;box-sizing:border-box;font-size:13px;line-height:1.5;padding:10px 12px;border:1px solid var(--hts-border,#e2e4e7);border-radius:10px;resize:vertical;font-family:inherit}'
			. '.hts-share__lien{font-size:11px;color:var(--hts-text-3);margin-top:6px}'
			. '.hts-share__actions{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-top:14px}'
			. '.hts-share__btn{text-decoration:none;display:inline-flex;align-items:center;gap:6px}'
			. 'a.hts-share__btn.hts-ds-btn--primary,a.hts-share__btn.hts-ds-btn--primary:hover,a.hts-share__btn.hts-ds-btn--primary:focus{color:#fff}'
			. '.hts-share__statut{font-size:12px;color:var(--hts-success)}'
			. '.hts-share__note{font-size:11px;color:var(--hts-text-3);margin-top:12px}';
	}

	/** Comportement : liens de partage, copie, image (canvas). Statique. */
	private static function js() {
		return <<<'HTSJS'
(function(){
	var carte = document.getElementById('hts-share');
	if (!carte) { return; }
	var liens = {}, img = {};
	try { liens = JSON.parse(carte.getAttribute('data-liens') || '{}'); } catch (e) {}
	try { img = JSON.parse(carte.getAttribute('data-image') || '{}'); } catch (e) {}
	var zone = document.getElementById('hts-share-texte');
	var statut = carte.querySelector('.hts-share__statut');

	function texte(canal) { return (zone ? zone.value : '').replace(/\s+$/, '') + ' ' + (liens[canal] || ''); }
	function dire(cle) {
		if (!statut) { return; }
		statut.textContent = statut.getAttribute('data-' + cle) || '';
		setTimeout(function(){ statut.textContent = ''; }, 4000);
	}
	function copier(t) {
		if (navigator.clipboard && window.isSecureContext) { return navigator.clipboard.writeText(t); }
		var ta = document.createElement('textarea');
		ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0';
		document.body.appendChild(ta); ta.select();
		try { document.execCommand('copy'); } catch (e) {}
		document.body.removeChild(ta);
		return Promise.resolve();
	}
	function ligne(ctx, t, x, y, max) { ctx.fillText(String(t || ''), x, y, max); }

	function image() {
		var c = document.createElement('canvas');
		c.width = 1200; c.height = 630;
		var ctx = c.getContext('2d');
		if (!ctx) { return; }
		var police = '-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif';
		var g = ctx.createLinearGradient(0, 0, 1200, 630);
		g.addColorStop(0, '#0b1020'); g.addColorStop(1, '#1b1446');
		ctx.fillStyle = g; ctx.fillRect(0, 0, 1200, 630);
		ctx.fillStyle = 'rgba(139,92,246,.18)';
		ctx.beginPath(); ctx.arc(1080, 90, 260, 0, Math.PI * 2); ctx.fill();

		ctx.textBaseline = 'alphabetic';
		ctx.fillStyle = 'rgba(255,255,255,.55)';
		ctx.font = '600 26px ' + police;
		ligne(ctx, img.hote, 80, 110, 1040);
		ctx.fillStyle = '#ffffff';
		ctx.font = '800 150px ' + police;
		ligne(ctx, img.nombre, 74, 270, 700);
		ctx.font = '700 44px ' + police;
		ligne(ctx, img.titre, 80, 335, 640);
		ctx.fillStyle = 'rgba(255,255,255,.55)';
		ctx.font = '500 28px ' + police;
		ligne(ctx, img.periode + '  ·  ' + img.invisible, 80, 382, 1040);

		var robots = img.robots || [], max = 1, i;
		for (i = 0; i < robots.length; i++) { max = Math.max(max, robots[i].count || 0); }
		var couleurs = ['#8b5cf6', '#2d7ff9', '#22c55e'];
		for (i = 0; i < robots.length; i++) {
			var y = 450 + i * 46;
			ctx.fillStyle = 'rgba(255,255,255,.85)';
			ctx.font = '600 24px ' + police;
			ligne(ctx, robots[i].label, 80, y + 8, 240);
			ctx.fillStyle = 'rgba(255,255,255,.08)';
			ctx.fillRect(340, y - 12, 640, 22);
			ctx.fillStyle = couleurs[i % couleurs.length];
			ctx.fillRect(340, y - 12, Math.max(8, Math.round(640 * (robots[i].count || 0) / max)), 22);
			ctx.fillStyle = 'rgba(255,255,255,.85)';
			ctx.fillText(robots[i].n, 1000, y + 8, 120);
		}
		ctx.fillStyle = 'rgba(255,255,255,.45)';
		ctx.font = '500 22px ' + police;
		ligne(ctx, img.pied, 80, 600, 760);
		ctx.textAlign = 'right';
		ctx.fillStyle = 'rgba(255,255,255,.8)';
		ctx.font = '700 24px ' + police;
		ligne(ctx, 'hacktheseo.com', 1120, 600, 300);
		ctx.textAlign = 'left';

		var nom = 'ai-crawlers-' + String(img.hote || 'site').replace(/[^a-z0-9.-]/gi, '') + '.png';
		var poser = function(url) {
			var a = document.createElement('a');
			a.href = url; a.download = nom;
			document.body.appendChild(a); a.click(); document.body.removeChild(a);
		};
		if (c.toBlob) {
			c.toBlob(function(b){ if (!b) { return; } var u = URL.createObjectURL(b); poser(u); setTimeout(function(){ URL.revokeObjectURL(u); }, 2000); });
		} else {
			poser(c.toDataURL('image/png'));
		}
		dire('image');
	}

	carte.addEventListener('click', function(e){
		var b = e.target.closest ? e.target.closest('.hts-share__btn') : null;
		if (!b) { return; }
		var canal = b.getAttribute('data-canal');
		if (canal === 'linkedin') {
			b.href = 'https://www.linkedin.com/feed/?shareActive=true&text=' + encodeURIComponent(texte('linkedin'));
		} else if (canal === 'x') {
			b.href = 'https://x.com/intent/post?text=' + encodeURIComponent(texte('x'));
		} else if (canal === 'copy') {
			e.preventDefault();
			copier(texte('copy')).then(function(){ dire('copie'); });
		} else if (canal === 'image') {
			e.preventDefault();
			image();
		}
	});
})();
HTSJS;
	}
}

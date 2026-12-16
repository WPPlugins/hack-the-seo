<?php
/**
 * Désinstallation de Hack The SEO (version gratuite).
 *
 * FR-5 — Par défaut, la désinstallation CONSERVE les données : options,
 * tables et métadonnées restent en place ; seuls les transients et les
 * tâches planifiées sont nettoyés. Motif : une purge inconditionnelle
 * détruirait les redirections 301 d'un utilisateur qui désinstalle puis
 * réinstalle - des dégâts SEO réels. La suppression totale n'est pas une
 * exigence de wordpress.org.
 *
 * La suppression complète est opt-in : elle n'a lieu que si l'option
 * hts_delete_data_on_uninstall vaut 1 (réglage avancé). Aucune case dédiée
 * n'est encore livrée dans l'écran Réglages du gratuit ; en attendant, l'option
 * se pose à la main. Voir la note "roadmap" du rapport d'audit (U38).
 *
 * Gap M2 — Les clés hts_* (options, tables, métadonnées, crons ET transients :
 * locks/caches/compteurs) sont partagées avec la version complète. Si celle-ci
 * est présente sur le disque (active OU inactive), le gratuit reste hands-off
 * sur cette infrastructure partagée : la purge est annulée, les crons partagés
 * ne sont pas déprogrammés et les transients ne sont pas supprimés. Sans cette
 * garde, désinstaller le gratuit pendant la conversion casserait les tâches
 * planifiées et l'état runtime d'un client payant en pleine activité.
 * defined() ne suffit pas - un plugin installé mais inactif n'est pas chargé -
 * d'où le test file_exists().
 *
 * @package Hack_The_SEO
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	die;
}

global $wpdb;

/*
 * Le payant est-il présent sur le disque (actif OU inactif) ? Détermine si le
 * gratuit doit rester hands-off sur toute l'infrastructure hts_* partagée.
 */
$htsfree_paid_present = file_exists( WP_PLUGIN_DIR . '/hacktheseo/hack-the-seo-light.php' );

/*
 * Tâches planifiées du plugin gratuit - copie locale de hts_free_cron_hooks() :
 * le fichier principal n'est pas chargé en contexte de désinstallation.
 */
$htsfree_crons = array(
	'htsfree_weekly_report', // v1.1.18 : manquait a la liste.
	'htsfree_crawls_rotate',
	'htsfree_redirects_cleanup',
	'htsfree_sitemap_cron',
	'htsfree_sitemap_first_generation',
	'htsfree_global_score_weekly_snapshot',
	'htsfree_llmstxt_refabriquer', // v1.1.24
);

/*
 * Crons dont le NOM est partagé avec le payant (miroir de hts_free_deactivate()).
 * Tant que le payant est présent, ils lui appartiennent : ne pas les toucher.
 */
// v1.1.18 : depuis le passage au prefixe htsfree_, AUCUN nom de cron n'est
// commun avec le payant (qui garde ses hts_*). La liste gardait les crons du
// gratuit en place des que le payant etait present, et ils restaient orphelins.
$htsfree_shared_crons = array();

/*
 * Réglages de COMPORTEMENT propres au gratuit (jamais lus par le payant -
 * règle : le gratuit n'écrit jamais une option que le payant lit).
 */
$htsfree_options = array(
	'htsfree_version',
	'htsfree_flush_needed',
	'htsfree_impact_table_version',
	'htsfree_needs_onboarding',
	'hts_delete_data_on_uninstall',
	'htsfree_activity_logs',
	'hts_api_key',
	'hts_shared_host_mode',
	'htsfree_llmstxt_enabled',
	'htsfree_llmstxt_copie_prete', // v1.1.24 : derniere version prete de llms.txt
	'htsfree_indexnow_enabled',
	'htsfree_module_meta_tags',
	'htsfree_module_schema',
	'htsfree_module_sitemap',
	'htsfree_module_breadcrumbs',
	'htsfree_module_robots',
	'htsfree_module_canonical',
	'htsfree_module_toc',
	'htsfree_setup_dismissed',
	'hts_free_setup_manual',
	'hts_free_announcements_enabled',
	'hts_free_announcements_data',
	'hts_free_ann_dismissed',
	// Rapport hebdomadaire. Options purement gratuites : le payant ne les
	// partage pas, elles peuvent donc partir sans precaution supplementaire.
	'htsfree_wr_enabled',
	'htsfree_wr_last',
	'htsfree_wr_ledger',
	'htsfree_wr_token',
);

/**
 * Nettoyage d'UN site (le site courant). En multisite, appelé une fois par
 * sous-site : les crons, les transients et l'opt-in de purge sont per-blog.
 *
 * @param bool  $paid_present  Le payant est-il présent sur le disque.
 * @param array $shared_crons  Crons partagés à préserver si le payant est là.
 * @param array $free_crons    Tous les crons du gratuit.
 * @param array $free_options  Options de comportement du gratuit à purger.
 * @return bool True si une purge complète a été effectuée sur ce site.
 */
if ( ! function_exists( 'htsfree_uninstall_site' ) ) {
	function htsfree_uninstall_site( $paid_present, $shared_crons, $free_crons, $free_options ) {
		global $wpdb;

		// Tâches planifiées (per-blog). On préserve les crons partagés tant que
		// le payant est présent.
		foreach ( $free_crons as $htsfree_hook ) {
			if ( $paid_present && in_array( $htsfree_hook, $shared_crons, true ) ) {
				continue;
			}
			wp_clear_scheduled_hook( $htsfree_hook );
		}

		// Transients (per-blog). Si le payant est présent, on n'y touche PAS : le
		// gratuit partage des noms de transients bruts hts_* (locks, compteurs,
		// caches) avec le payant en fonctionnement - les supprimer casserait son
		// état runtime. En install gratuite seule, on les nettoie (réinstallation
		// propre).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall cleanup of the plugin's own data: table names come from an internal array built on $wpdb->prefix (not user input) and each WHERE uses literal hts_ LIKE patterns, so there are no user values to prepare. No core API performs bulk option/meta/table removal on uninstall, and object caching is irrelevant while the plugin is being deleted.
		if ( ! $paid_present ) {
			$wpdb->query(
				"DELETE FROM {$wpdb->options}
				 WHERE option_name LIKE '_transient_hts\_%'
				    OR option_name LIKE '_transient_timeout_hts\_%'
				    OR option_name LIKE '_transient_htsfree\_%'
				    OR option_name LIKE '_transient_timeout_htsfree\_%'"
			);
		}

		/*
		 * Suppression des données : trois conditions cumulatives.
		 */

		// 1. L'utilisateur l'a explicitement demandé (per-blog).
		if ( ! get_option( 'hts_delete_data_on_uninstall' ) ) {
			return false;
		}

		// 2. Garde M2 - la version complète est présente : purge annulée.
		if ( $paid_present ) {
			$htsfree_logs = get_option( 'htsfree_activity_logs' );
			if ( ! is_array( $htsfree_logs ) ) {
				$htsfree_logs = array();
			}
			array_unshift(
				$htsfree_logs,
				array(
					'message' => 'Désinstallation de la version gratuite : suppression des données annulée, la version complète est installée et partage ces données.',
					'type'    => 'warn',
					'source'  => 'uninstall',
					'time'    => current_time( 'Y-m-d H:i:s' ),
				)
			);
			update_option( 'htsfree_activity_logs', array_slice( $htsfree_logs, 0, 200 ), false );
			return false;
		}

		// 3. Purge effective (per-blog).
		foreach ( $free_options as $htsfree_option ) {
			delete_option( $htsfree_option );
		}

		// Options restantes du plugin (préfixe hts_), hors clés du payant déjà
		// exclues par la garde M2 ci-dessus.
		// Depuis la 1.0.22 les options du gratuit portent le prefixe long ; on
		// purge les DEUX graphies, une installation ancienne pouvant encore
		// porter des cles « hts_ » si la migration n'a jamais tourne.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'hts\_%' OR option_name LIKE 'htsfree\_%'" );

		// Métadonnées de contenu produites par le plugin.
		// v1.1.24 : et les chiffres importes de la Search Console (_htsfree_sc).
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_hts\_%' OR meta_key LIKE '\_htsfree\_%'" );

		// Métadonnées d'auteur (profil SEO) : le module Author Schema écrit des
		// clés usermeta NON préfixées underscore (hts_job_title, hts_linkedin,
		// hts_author_*...). RGPD : la purge "complète" doit les retirer aussi.
		// v1.1.18 : la table usermeta est COMMUNE a tout le reseau. En multisite, elle
		// n'est purgee qu'une fois, et seulement si TOUS les sites ont demande la purge
		// (voir la boucle en fin de fichier) : un sous-site ne vide pas les profils des autres.
		if ( ! is_multisite() ) {
			htsfree_uninstall_usermeta();
		}

		// Tables du plugin gratuit.
		$htsfree_tables = array(
			$wpdb->prefix . 'hts_redirects',
			$wpdb->prefix . 'hts_404_log',
			$wpdb->prefix . 'hts_crawls',
			$wpdb->prefix . 'hts_visits', // Visites humaines (impact tracker).
		);
		foreach ( $htsfree_tables as $htsfree_table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$htsfree_table}`" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return true;
	}
}

/*
 * Fichiers cache du sitemap sur disque. Le chemin est résolu par wp_upload_dir()
 * et non écrit en dur : un site qui déplace ses téléversements (constante
 * UPLOADS, filtre upload_dir, multisite) rangerait son cache ailleurs, et une
 * désinstallation viserait alors le mauvais dossier — voire aucun.
 * On ne supprime qu'après une purge réelle (payant absent ET opt-in demandé).
 * Le robots.txt, lui, reste VIRTUEL (filtre 'robots_txt' du cœur) : rien à
 * supprimer de ce côté.
 *
 * L'ancien emplacement « hts-cache » est nettoyé aussi : des installations
 * antérieures au changement de chemin peuvent en avoir laissé.
 *
 * Appelé DEPUIS la boucle multisite, sous switch_to_blog() : wp_upload_dir()
 * dépend du site courant. Appelé après restore_current_blog(), il ne rendait
 * que le dossier du site principal et laissait le cache de tous les autres
 * sous-sites sur le disque.
 */
function htsfree_uninstall_files() {
	$htsfree_up      = wp_upload_dir();
	$htsfree_up_base = ( empty( $htsfree_up['error'] ) && ! empty( $htsfree_up['basedir'] ) ) ? trailingslashit( $htsfree_up['basedir'] ) : '';
	if ( '' === $htsfree_up_base ) {
		return;
	}
	$htsfree_sitemap_dir = $htsfree_up_base . 'hack-the-seo/sitemaps/';
	$htsfree_legacy_dir  = $htsfree_up_base . 'hts-cache/sitemaps/';
	foreach ( array( $htsfree_sitemap_dir, $htsfree_legacy_dir ) as $htsfree_dir_to_clean ) {
		foreach ( (array) glob( $htsfree_dir_to_clean . '*.xml' ) as $htsfree_sitemap_file ) {
			wp_delete_file( $htsfree_sitemap_file );
		}
	}
	// Retire les répertoires devenus vides (silencieux s'ils contiennent autre chose).
	// wp.org exige WP_Filesystem plutôt qu'un rmdir() direct. Le transport
	// 'direct' est garanti disponible : le module Sitemap vient d'écrire dans ce
	// dossier avec le même utilisateur web. rmdir() non récursif conserve le
	// comportement d'origine (échec silencieux si le répertoire n'est pas vide).
	require_once ABSPATH . 'wp-admin/includes/file.php';
	global $wp_filesystem;
	if ( WP_Filesystem() && $wp_filesystem ) {
		$wp_filesystem->rmdir( $htsfree_sitemap_dir );
		$wp_filesystem->rmdir( $htsfree_up_base . 'hack-the-seo/' );
		$wp_filesystem->rmdir( $htsfree_legacy_dir );
		$wp_filesystem->rmdir( $htsfree_up_base . 'hts-cache/' );
	}
}

/*
 * Exécution : par sous-site en multisite (les tables/options/crons sont créés
 * par site via $wpdb->prefix), sinon sur le site courant uniquement.
 */
/**
 * v1.1.18 : purge des métadonnées d'auteur du plugin (table commune au réseau).
 *
 * @return void
 */
function htsfree_uninstall_usermeta() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of the plugin's own user meta (literal LIKE patterns, no user input).
	$wpdb->query(
		"DELETE FROM {$wpdb->usermeta}
		 WHERE meta_key LIKE 'hts\\_%'
		    OR meta_key LIKE '\\_hts\\_%'
		    OR meta_key LIKE '\\_htsfree\\_%'"
	);
}

$htsfree_any_purge = false;
if ( is_multisite() ) {
	$htsfree_all_purge = true;
	// v1.1.18 : 'number' => 0, sinon get_sites() s'arrete aux 100 premiers sites.
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $htsfree_blog_id ) {
		switch_to_blog( $htsfree_blog_id );
		if ( htsfree_uninstall_site( $htsfree_paid_present, $htsfree_shared_crons, $htsfree_crons, $htsfree_options ) ) {
			$htsfree_any_purge = true;
			htsfree_uninstall_files();
		} else {
			$htsfree_all_purge = false;
		}
		restore_current_blog();
	}
	if ( $htsfree_all_purge && $htsfree_any_purge ) {
		htsfree_uninstall_usermeta();
	}
} else {
	$htsfree_any_purge = htsfree_uninstall_site( $htsfree_paid_present, $htsfree_shared_crons, $htsfree_crons, $htsfree_options );
	if ( $htsfree_any_purge ) {
		htsfree_uninstall_files();
	}
}

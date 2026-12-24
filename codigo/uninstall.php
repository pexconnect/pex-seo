<?php
/**
 * Removes the plugin's data, only when the site owner asked for that in the settings.
 *
 * @package PexSeo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$pex_seo_options = get_option( 'pex_seo', array() );
if ( ! empty( $pex_seo_options['delete_data'] ) ) {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	foreach ( array( 'redirects', '404', 'index', 'links' ) as $pex_seo_table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'pex_seo_' . $pex_seo_table ) );
	}
	$pex_seo_like = $wpdb->esc_like( '_pex_seo_' ) . '%';
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->postmeta WHERE meta_key LIKE %s", $pex_seo_like ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->termmeta WHERE meta_key LIKE %s", $pex_seo_like ) );
	// phpcs:enable
	delete_option( 'pex_seo' );
	delete_option( 'pex_seo_db' );
	delete_option( 'pex_seo_regex' );
	delete_option( 'pex_seo_audited' );
	delete_option( 'pex_seo_audit' );
	delete_option( 'pex_seo_history' );
	delete_option( 'pex_seo_broken_shortcodes' );
	delete_option( 'pex_seo_google' );
	delete_option( 'pex_seo_google_data' );
	delete_option( 'pex_seo_report' );
	delete_option( 'pex_seo_network' );
	delete_transient( 'pex_seo_google_token' );
}

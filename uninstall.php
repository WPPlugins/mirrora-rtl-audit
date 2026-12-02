<?php
/**
 * Remove Mirrora RTL Audit data on uninstall.
 *
 * @package Mirrora_RTL_Audit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

if ( is_multisite() ) {
	// Each site stores its own report.
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $rtld_site_id ) {
		delete_blog_option( $rtld_site_id, 'rtld_report' );
		// Per-site user option (user_meta key is prefixed per site).
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix( $rtld_site_id ) . 'rtld_prefs', '', true );
	}
} else {
	delete_option( 'rtld_report' );
	delete_metadata( 'user', 0, $wpdb->prefix . 'rtld_prefs', '', true );
}
// Unprefixed key written by earlier builds.
delete_metadata( 'user', 0, 'rtld_prefs', '', true );

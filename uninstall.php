<?php
/**
 * Fires when the user deletes the plugin from the Plugins screen.
 * Drops DB tables and options. Keeps generated .webp/.avif files on disk
 * (removing them would break the site; user can delete them via Tools tab
 * while the plugin is still installed).
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$tables = [
	$wpdb->prefix . 'image_optim_queue',
	$wpdb->prefix . 'image_optim_log',
];
foreach ( $tables as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
}

delete_site_option( 'image_optim_settings' );
delete_site_option( 'image_optim_active' );
delete_site_option( 'image_optim_db_version' );
delete_site_option( 'image_optim_capabilities' );

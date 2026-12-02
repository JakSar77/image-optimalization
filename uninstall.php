<?php
/**
 * Fires when the user deletes the plugin from the Plugins screen.
 * Drops DB tables and options. Keeps generated .webp/.avif files on disk
 * (removing them would break the site; user can delete them via Tools tab
 * while the plugin is still installed).
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Removing the tables of the plugin, core has no function for that.
$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}lighter_images_queue`" );
$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}lighter_images_log`" );
// phpcs:enable

delete_option( 'lighter_images_paused' );
delete_option( 'lighter_images_browser_seen' );
delete_option( 'lighter_images_browser_row' );
delete_site_option( 'lighter_images_settings' );
delete_site_option( 'lighter_images_active' );
delete_site_option( 'lighter_images_db_version' );
delete_site_option( 'lighter_images_rules_version' );
delete_site_option( 'lighter_images_capabilities' );

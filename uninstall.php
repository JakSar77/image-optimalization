<?php
/**
 * Fires when the user deletes the plugin from the Plugins screen.
 * Drops DB tables and options. Keeps generated .webp/.avif files on disk on
 * purpose: with "Delete originals" switched on they may be the only copies of an
 * image. The Tools tab can remove them before the plugin is deleted.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Removing the tables of the plugin, core has no function for that.
$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}jaksar_converter_queue`" );
$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}jaksar_converter_log`" );
// phpcs:enable

delete_option( 'jaksar_converter_paused' );
delete_option( 'jaksar_converter_browser_seen' );
delete_option( 'jaksar_converter_browser_row' );
delete_site_option( 'jaksar_converter_settings' );
delete_site_option( 'jaksar_converter_active' );
delete_site_option( 'jaksar_converter_db_version' );
delete_site_option( 'jaksar_converter_rules_version' );
delete_site_option( 'jaksar_converter_capabilities' );
delete_site_option( 'jaksar_converter_serving_check' );

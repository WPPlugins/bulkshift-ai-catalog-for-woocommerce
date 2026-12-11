<?php
/**
 * Uninstall routine for BulkShift AI Catalog for WooCommerce.
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes plugin table, options, metadata, and cached data for the current site when opted in.
 *
 * @return void
 */
function bulkshift_ai_uninstall_site() {
	$bulkshift_ai_settings = get_option( 'bulkshift_ai_settings', array() );

	if ( ! is_array( $bulkshift_ai_settings ) || empty( $bulkshift_ai_settings['delete_on_uninstall'] ) ) {
		return;
	}

	global $wpdb;

	$bulkshift_ai_table = $wpdb->prefix . 'bulkshift_ai_snapshots';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup of plugin snapshots table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $bulkshift_ai_table ) );

	delete_post_meta_by_key( '_bulkshift_product_faqs' );
	delete_option( 'bulkshift_ai_settings' );
	delete_option( 'bulkshift_ai_db_version' );
	wp_cache_delete( 'audit_summary', 'bulkshift_ai' );
	wp_cache_delete( 'audit_summary_version', 'bulkshift_ai' );
	wp_cache_delete( 'referenced_image_lookup', 'bulkshift_ai' );
}

if ( is_multisite() ) {
	$bulkshift_ai_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $bulkshift_ai_site_ids as $bulkshift_ai_site_id ) {
		switch_to_blog( absint( $bulkshift_ai_site_id ) );
		bulkshift_ai_uninstall_site();
		restore_current_blog();
	}
} else {
	bulkshift_ai_uninstall_site();
}

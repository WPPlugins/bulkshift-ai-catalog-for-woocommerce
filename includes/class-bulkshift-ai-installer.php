<?php
/**
 * Installation, database schema, and lifecycle handler.
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin activation, deactivation, and schema upgrades.
 */
class Bulkshift_AI_Installer {

	/**
	 * Option name for stored DB schema version.
	 */
	const DB_VERSION_OPTION = 'bulkshift_ai_db_version';

	/**
	 * Option name for plugin settings.
	 */
	const SETTINGS_OPTION = 'bulkshift_ai_settings';

	/**
	 * Runs on plugin activation.
	 *
	 * @return void
	 */
	public static function activate() {
		self::maybe_install_schema();
		self::ensure_default_settings();
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		// Nothing destructive on deactivation; cleanup happens only in uninstall.php when opted in.
		do_action( 'bulkshift_ai_deactivated' );
	}

	/**
	 * Ensures schema is installed and up to date.
	 *
	 * @return void
	 */
	public static function maybe_install_schema() {
		$installed_version = get_option( self::DB_VERSION_OPTION, '' );
		if ( BULKSHIFT_AI_DB_VERSION === $installed_version ) {
			return;
		}

		global $wpdb;

		$table_name      = self::get_snapshots_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			batch_id varchar(64) NOT NULL,
			item_type varchar(32) NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			field_key varchar(64) NOT NULL,
			old_value longtext NULL,
			new_value longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'applied',
			provider_model varchar(128) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			reverted_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_batch_id (batch_id),
			KEY idx_object_lookup (item_type, object_id),
			KEY idx_status_created (status, created_at)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_VERSION_OPTION, BULKSHIFT_AI_DB_VERSION );
	}

	/**
	 * Returns the snapshots table name with prefix.
	 *
	 * @return string
	 */
	public static function get_snapshots_table_name() {
		global $wpdb;

		return $wpdb->prefix . 'bulkshift_ai_snapshots';
	}

	/**
	 * Seeds default settings without overwriting existing values.
	 *
	 * @return void
	 */
	public static function ensure_default_settings() {
		$existing = get_option( self::SETTINGS_OPTION, null );
		if ( is_array( $existing ) ) {
			return;
		}

		add_option( self::SETTINGS_OPTION, self::get_default_settings() );
	}

	/**
	 * Returns default plugin settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_settings() {
		return array(
			'max_alt_length'      => 125,
			'brand_tone'          => 'concise, descriptive, natural SEO',
			'language_hint'       => '',
			'skip_decorative'     => false,
			'model_preference'    => '',
			'delete_on_uninstall' => false,
		);
	}

	/**
	 * Returns sanitized runtime settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings() {
		$defaults = self::get_default_settings();
		$saved    = get_option( self::SETTINGS_OPTION, array() );

		if ( ! is_array( $saved ) ) {
			return $defaults;
		}

		return wp_parse_args( $saved, $defaults );
	}
}

<?php
/**
 * Plugin Name:       BulkShift AI Catalog for WooCommerce
 * Description:       Audit WooCommerce product catalog and store Media Library readiness locally, preview editable AI diffs via WordPress Connectors (BYOK), and roll back in 1 click.
 * Version:           1.0.0
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            CodeClove
 * Author URI:        https://codeclove.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bulkshift-ai-catalog-for-woocommerce
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BULKSHIFT_AI_VERSION', '1.0.0' );
define( 'BULKSHIFT_AI_DB_VERSION', '1.0.0' );
define( 'BULKSHIFT_AI_FILE', __FILE__ );
define( 'BULKSHIFT_AI_DIR', plugin_dir_path( __FILE__ ) );
define( 'BULKSHIFT_AI_URL', plugin_dir_url( __FILE__ ) );

require_once BULKSHIFT_AI_DIR . 'includes/class-bulkshift-ai-installer.php';
require_once BULKSHIFT_AI_DIR . 'includes/class-bulkshift-ai-gateway.php';
require_once BULKSHIFT_AI_DIR . 'includes/class-bulkshift-ai-readiness-service.php';
require_once BULKSHIFT_AI_DIR . 'includes/class-bulkshift-ai-rest-controller.php';
require_once BULKSHIFT_AI_DIR . 'includes/class-bulkshift-ai-abilities.php';
require_once BULKSHIFT_AI_DIR . 'includes/class-bulkshift-ai-admin.php';
require_once BULKSHIFT_AI_DIR . 'includes/class-bulkshift-ai-plugin.php';

register_activation_hook( __FILE__, array( 'Bulkshift_AI_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Bulkshift_AI_Installer', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

Bulkshift_AI_Plugin::instance()->init();

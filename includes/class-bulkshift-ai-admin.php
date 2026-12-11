<?php
/**
 * WordPress Admin UI and Settings API registration.
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders native wp-admin dashboard and registers Settings API options.
 */
class Bulkshift_AI_Admin {

	/**
	 * Admin page hook suffix.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Shared domain service.
	 *
	 * @var Bulkshift_AI_Readiness_Service
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param Bulkshift_AI_Readiness_Service $service Shared domain service.
	 */
	public function __construct( Bulkshift_AI_Readiness_Service $service ) {
		$this->service = $service;
	}

	/**
	 * Hooks admin menu, settings registration, and assets.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Registers top-level admin page under wp-admin.
	 *
	 * @return void
	 */
	public function register_menu() {
		$this->hook_suffix = add_menu_page(
			__( 'BulkShift AI Catalog for WooCommerce', 'bulkshift-ai-catalog-for-woocommerce' ),
			__( 'BulkShift AI', 'bulkshift-ai-catalog-for-woocommerce' ),
			$this->get_menu_capability(),
			'bulkshift-ai-catalog',
			array( $this, 'render_page' ),
			'dashicons-images-alt2',
			58
		);
	}

	/**
	 * Registers settings via WordPress Settings API.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			'bulkshift_ai_settings_group',
			Bulkshift_AI_Installer::SETTINGS_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => Bulkshift_AI_Installer::get_default_settings(),
			)
		);
	}

	/**
	 * Sanitizes plugin settings array.
	 *
	 * @param mixed $input Raw option input.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $input ) {
		$defaults = Bulkshift_AI_Installer::get_default_settings();
		if ( ! is_array( $input ) ) {
			return $defaults;
		}

		return array(
			'max_alt_length'      => isset( $input['max_alt_length'] ) ? max( 40, min( 250, absint( $input['max_alt_length'] ) ) ) : $defaults['max_alt_length'],
			'brand_tone'          => isset( $input['brand_tone'] ) ? sanitize_text_field( (string) $input['brand_tone'] ) : $defaults['brand_tone'],
			'language_hint'       => isset( $input['language_hint'] ) ? sanitize_text_field( (string) $input['language_hint'] ) : '',
			'skip_decorative'     => ! empty( $input['skip_decorative'] ),
			'model_preference'    => isset( $input['model_preference'] ) ? sanitize_text_field( (string) $input['model_preference'] ) : '',
			'delete_on_uninstall' => ! empty( $input['delete_on_uninstall'] ),
		);
	}

	/**
	 * Enqueues admin scripts and styles strictly on the plugin's own admin page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( empty( $this->hook_suffix ) || $this->hook_suffix !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'wp-theme' );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'bulkshift-ai-admin',
			BULKSHIFT_AI_URL . 'assets/css/admin-app.css',
			array( 'wp-components', 'wp-theme' ),
			BULKSHIFT_AI_VERSION
		);

		wp_enqueue_script(
			'bulkshift-ai-admin',
			BULKSHIFT_AI_URL . 'assets/js/admin-app.js',
			array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'wp-hooks' ),
			BULKSHIFT_AI_VERSION,
			true
		);

		wp_set_script_translations( 'bulkshift-ai-admin', 'bulkshift-ai-catalog-for-woocommerce' );

		$gateway = Bulkshift_AI_Plugin::instance()->get_gateway();
		$boot    = array(
			'restNamespace'     => 'bulkshift-ai/v1',
			'environment'       => $gateway->get_environment_status(),
			'summary'           => $this->service->get_audit_summary(),
			'settings'          => Bulkshift_AI_Installer::get_settings(),
			'canManageSettings' => current_user_can( 'manage_options' ),
			'canUploadFiles'    => current_user_can( 'upload_files' ),
			'canEditProducts'   => current_user_can( 'edit_products' ),
		);

		wp_add_inline_script(
			'bulkshift-ai-admin',
			'window.bulkshiftAiConfig = ' . wp_json_encode( $boot ) . ';',
			'before'
		);

		/**
		 * Allows Pro or companion add-ons to enqueue extension scripts after the Free admin bundle.
		 *
		 * @since 1.0.0
		 *
		 * @param string $hook_suffix Current admin hook suffix.
		 */
		do_action( 'bulkshift_ai_enqueue_pro_assets', $hook_suffix );
	}

	/**
	 * Resolves the required capability for accessing the admin dashboard.
	 *
	 * @return string
	 */
	private function get_menu_capability() {
		if ( current_user_can( 'edit_products' ) ) {
			return 'edit_products';
		}

		if ( current_user_can( 'upload_files' ) ) {
			return 'upload_files';
		}

		return 'edit_products';
	}

	/**
	 * Renders the React application mount container.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( $this->get_menu_capability() ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'bulkshift-ai-catalog-for-woocommerce' ) );
		}
		?>
		<div class="wrap bulkshift-ai-wrap">
			<div id="bulkshift-ai-admin-root">
				<p><?php esc_html_e( 'Loading BulkShift AI Catalog for WooCommerce...', 'bulkshift-ai-catalog-for-woocommerce' ); ?></p>
			</div>
		</div>
		<?php
	}
}

<?php
/**
 * Main plugin coordinator.
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates plugin services, REST endpoints, Abilities API, and Admin UI.
 */
final class Bulkshift_AI_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Bulkshift_AI_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether hooks have already been registered.
	 *
	 * @var bool
	 */
	private $initialized = false;

	/**
	 * AI Gateway instance.
	 *
	 * @var Bulkshift_AI_Gateway
	 */
	private $gateway;

	/**
	 * Readiness domain service.
	 *
	 * @var Bulkshift_AI_Readiness_Service
	 */
	private $service;

	/**
	 * REST controller instance.
	 *
	 * @var Bulkshift_AI_REST_Controller
	 */
	private $rest_controller;

	/**
	 * Abilities API registrar.
	 *
	 * @var Bulkshift_AI_Abilities
	 */
	private $abilities;

	/**
	 * Admin UI handler.
	 *
	 * @var Bulkshift_AI_Admin
	 */
	private $admin;

	/**
	 * Returns the singleton plugin instance.
	 *
	 * @return Bulkshift_AI_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {
		$this->gateway         = new Bulkshift_AI_Gateway();
		$this->service         = new Bulkshift_AI_Readiness_Service( $this->gateway );
		$this->rest_controller = new Bulkshift_AI_REST_Controller( $this->service );
		$this->abilities       = new Bulkshift_AI_Abilities( $this->service );
		$this->admin           = new Bulkshift_AI_Admin( $this->service );
	}

	/**
	 * Registers WordPress hooks.
	 *
	 * @return void
	 */
	public function init() {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		add_action( 'init', array( $this, 'on_init' ) );
		add_action( 'rest_api_init', array( $this->rest_controller, 'register_routes' ) );

		add_action( 'add_attachment', array( $this, 'invalidate_audit_cache' ) );
		add_action( 'edit_attachment', array( $this, 'invalidate_audit_cache' ) );
		add_action( 'delete_attachment', array( $this, 'invalidate_audit_cache' ) );
		add_action( 'save_post_product', array( $this, 'invalidate_audit_cache' ) );
		add_action( 'wp_trash_post', array( $this, 'maybe_invalidate_audit_cache_on_post' ) );
		add_action( 'untrashed_post', array( $this, 'maybe_invalidate_audit_cache_on_post' ) );
		add_action( 'delete_post', array( $this, 'maybe_invalidate_audit_cache_on_post' ) );
		add_action( 'added_post_meta', array( $this, 'maybe_invalidate_audit_cache_on_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'maybe_invalidate_audit_cache_on_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'maybe_invalidate_audit_cache_on_meta' ), 10, 3 );
		add_action( 'add_option_' . Bulkshift_AI_Installer::SETTINGS_OPTION, array( $this, 'invalidate_audit_cache' ) );
		add_action( 'update_option_' . Bulkshift_AI_Installer::SETTINGS_OPTION, array( $this, 'invalidate_audit_cache' ) );

		$this->abilities->init();
		$this->admin->init();

		/**
		 * Fires once the Free core services are wired so add-ons (such as Pro) can register extensions.
		 *
		 * @since 1.0.0
		 *
		 * @param Bulkshift_AI_Plugin $plugin Main plugin coordinator.
		 */
		do_action( 'bulkshift_ai_loaded', $this );
	}

	/**
	 * Increments the cached audit summary version so per-user summary caches invalidate cleanly.
	 *
	 * @return void
	 */
	public static function bump_summary_cache_version() {
		$current = wp_cache_get( 'audit_summary_version', 'bulkshift_ai' );
		$next    = is_numeric( $current ) ? (int) $current + 1 : 2;
		wp_cache_set( 'audit_summary_version', $next, 'bulkshift_ai', DAY_IN_SECONDS );
		wp_cache_delete( 'audit_summary', 'bulkshift_ai' );
	}

	/**
	 * Invalidates cached audit summary counts and optional referenced-image map.
	 *
	 * @param bool $clear_referenced_lookup Whether to also purge the referenced-image lookup cache.
	 * @return void
	 */
	public function invalidate_audit_cache( $clear_referenced_lookup = true ) {
		self::bump_summary_cache_version();

		if ( $clear_referenced_lookup ) {
			wp_cache_delete( 'referenced_image_lookup', 'bulkshift_ai' );
		}
	}

	/**
	 * Invalidates audit summary cache when relevant post types are trashed, untrashed, or deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function maybe_invalidate_audit_cache_on_post( $post_id ) {
		$post_id   = absint( $post_id );
		$post_type = get_post_type( $post_id );
		if ( in_array( $post_type, array( 'attachment', 'product' ), true ) || '' !== (string) get_post_meta( $post_id, '_thumbnail_id', true ) ) {
			$this->invalidate_audit_cache( true );
		}
	}

	/**
	 * Invalidates audit summary cache when readiness-relevant post meta changes.
	 *
	 * @param int|array<int, int> $meta_id   Meta ID(s).
	 * @param int                 $object_id Post ID.
	 * @param string              $meta_key  Meta key.
	 * @return void
	 */
	public function maybe_invalidate_audit_cache_on_meta( $meta_id, $object_id, $meta_key ) {
		unset( $meta_id, $object_id );

		$is_image_ref = in_array( $meta_key, array( '_thumbnail_id', '_product_image_gallery' ), true );
		if ( $is_image_ref || in_array( $meta_key, array( '_wp_attachment_image_alt', '_global_unique_id' ), true ) ) {
			$this->invalidate_audit_cache( $is_image_ref );
		}
	}

	/**
	 * Runs on WordPress init.
	 *
	 * @return void
	 */
	public function on_init() {
		Bulkshift_AI_Installer::maybe_install_schema();
		Bulkshift_AI_Installer::ensure_default_settings();
	}

	/**
	 * Returns the AI gateway service.
	 *
	 * @return Bulkshift_AI_Gateway
	 */
	public function get_gateway() {
		return $this->gateway;
	}

	/**
	 * Returns the readiness domain service.
	 *
	 * @return Bulkshift_AI_Readiness_Service
	 */
	public function get_service() {
		return $this->service;
	}
}

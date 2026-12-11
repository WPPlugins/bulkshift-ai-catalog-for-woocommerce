<?php
/**
 * WordPress REST API controller for BulkShift AI Catalog & Alt Text.
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exposes readiness audit, AI proposal previews, batch apply, snapshots, and settings endpoints.
 */
class Bulkshift_AI_REST_Controller extends WP_REST_Controller {

	/**
	 * Namespace for routes.
	 *
	 * @var string
	 */
	protected $namespace = 'bulkshift-ai/v1';

	/**
	 * Domain readiness service.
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
	 * Registers all plugin REST routes on rest_api_init.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/status',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_status' ),
					'permission_callback' => array( $this, 'check_media_or_product_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/audit',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_audit' ),
					'permission_callback' => array( $this, 'check_audit_permission' ),
					'args'                => $this->get_audit_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/preview',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_preview' ),
					'permission_callback' => array( $this, 'check_preview_permission' ),
					'args'                => array(
						'type' => array(
							'type'              => 'string',
							'enum'              => array( 'media', 'product' ),
							'default'           => 'media',
							'sanitize_callback' => 'sanitize_key',
						),
						'ids'  => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/apply',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply_changes' ),
					'permission_callback' => array( $this, 'check_apply_permission' ),
					'args'                => array(
						'type'           => array(
							'type'              => 'string',
							'enum'              => array( 'media', 'product' ),
							'default'           => 'media',
							'sanitize_callback' => 'sanitize_key',
						),
						'items'          => $this->get_apply_items_arg_schema(),
						'provider_model' => array(
							'type'              => 'string',
							'default'           => 'wp-ai-client',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/snapshots',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_snapshots' ),
					'permission_callback' => array( $this, 'check_media_or_product_permission' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/snapshots/(?P<batch_id>[a-zA-Z0-9_-]+)/rollback',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rollback_snapshot' ),
					'permission_callback' => array( $this, 'check_rollback_permission' ),
					'args'                => array(
						'batch_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'check_manage_options' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'check_manage_options' ),
					'args'                => array(
						'max_alt_length'      => array(
							'type'              => 'integer',
							'minimum'           => 40,
							'maximum'           => 250,
							'sanitize_callback' => 'absint',
						),
						'brand_tone'          => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'language_hint'       => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'model_preference'    => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'skip_decorative'     => array(
							'type' => 'boolean',
						),
						'delete_on_uninstall' => array(
							'type' => 'boolean',
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback for users with media upload or WooCommerce product edit capability.
	 *
	 * @return bool
	 */
	public function check_media_or_product_permission() {
		return current_user_can( 'upload_files' ) || current_user_can( 'edit_products' );
	}

	/**
	 * Permission callback scoped to requested target type ('media' vs 'product').
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool
	 */
	public function check_audit_permission( WP_REST_Request $request ) {
		$type = sanitize_key( (string) $request->get_param( 'type' ) );
		if ( 'product' === $type ) {
			return current_user_can( 'edit_products' );
		}

		return current_user_can( 'upload_files' );
	}

	/**
	 * Permission callback for preview requests enforcing type and per-object edit permissions.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool
	 */
	public function check_preview_permission( WP_REST_Request $request ) {
		$type = sanitize_key( (string) $request->get_param( 'type' ) );
		$ids  = $request->get_param( 'ids' );
		return $this->service->can_preview_items_request( $type, is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Permission callback for apply requests enforcing item edit permissions and featured attachment rights.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool
	 */
	public function check_apply_permission( WP_REST_Request $request ) {
		$type  = sanitize_key( (string) $request->get_param( 'type' ) );
		$items = $request->get_param( 'items' );
		return $this->service->can_apply_changes_request( $type, is_array( $items ) ? $items : array() );
	}

	/**
	 * Permission callback for batch rollback enforcing item-type and per-object permissions.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool
	 */
	public function check_rollback_permission( WP_REST_Request $request ) {
		return $this->service->can_rollback_batch( sanitize_key( (string) $request->get_param( 'batch_id' ) ) );
	}

	/**
	 * Permission callback for admin settings.
	 *
	 * @return bool
	 */
	public function check_manage_options() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Returns environment status and readiness summary counts.
	 *
	 * @return WP_REST_Response
	 */
	public function get_status() {
		$gateway = Bulkshift_AI_Plugin::instance()->get_gateway();

		return rest_ensure_response(
			array(
				'environment' => $gateway->get_environment_status(),
				'summary'     => $this->service->get_audit_summary(),
			)
		);
	}

	/**
	 * Returns paginated readiness items and summary metrics.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_audit( WP_REST_Request $request ) {
		$data = $this->service->query_items(
			array(
				'type'     => $request->get_param( 'type' ),
				'filter'   => $request->get_param( 'filter' ),
				'search'   => $request->get_param( 'search' ),
				'page'     => $request->get_param( 'page' ),
				'per_page' => $request->get_param( 'per_page' ),
			)
		);

		$response = new WP_REST_Response(
			array(
				'summary' => $this->service->get_audit_summary(),
				'data'    => $data,
			),
			200
		);

		$response->header( 'X-WP-Total', (string) $data['total'] );
		$response->header( 'X-WP-TotalPages', (string) $data['total_pages'] );

		return $response;
	}

	/**
	 * Generates non-destructive AI diff proposals for selected IDs.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_preview( WP_REST_Request $request ) {
		$type = sanitize_key( (string) $request->get_param( 'type' ) );
		$ids  = $request->get_param( 'ids' );
		if ( ! is_array( $ids ) ) {
			$ids = array();
		}

		$result = $this->service->preview_items( $type, $ids );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Applies approved changes and writes rollback snapshots.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function apply_changes( WP_REST_Request $request ) {
		$type           = sanitize_key( (string) $request->get_param( 'type' ) );
		$items          = $request->get_param( 'items' );
		$provider_model = sanitize_text_field( (string) $request->get_param( 'provider_model' ) );

		if ( ! is_array( $items ) ) {
			$items = array();
		}

		$result = $this->service->apply_changes( $type, $items, '', $provider_model );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Lists snapshot batches for rollback.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_snapshots( WP_REST_Request $request ) {
		$data = $this->service->list_snapshots(
			absint( $request->get_param( 'page' ) ),
			absint( $request->get_param( 'per_page' ) )
		);

		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'X-WP-Total', (string) $data['total'] );
		$response->header( 'X-WP-TotalPages', (string) $data['total_pages'] );

		return $response;
	}

	/**
	 * Restores a snapshot batch by ID.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rollback_snapshot( WP_REST_Request $request ) {
		$batch_id = sanitize_key( (string) $request->get_param( 'batch_id' ) );
		$result   = $this->service->rollback_batch( $batch_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Returns sanitized plugin settings.
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings() {
		return rest_ensure_response( Bulkshift_AI_Installer::get_settings() );
	}

	/**
	 * Updates plugin settings via Settings API option storage.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function update_settings( WP_REST_Request $request ) {
		$current = Bulkshift_AI_Installer::get_settings();

		if ( null !== $request->get_param( 'max_alt_length' ) ) {
			$current['max_alt_length'] = max( 40, min( 250, absint( $request->get_param( 'max_alt_length' ) ) ) );
		}
		if ( null !== $request->get_param( 'brand_tone' ) ) {
			$current['brand_tone'] = sanitize_text_field( (string) $request->get_param( 'brand_tone' ) );
		}
		if ( null !== $request->get_param( 'language_hint' ) ) {
			$current['language_hint'] = sanitize_text_field( (string) $request->get_param( 'language_hint' ) );
		}
		if ( null !== $request->get_param( 'model_preference' ) ) {
			$current['model_preference'] = sanitize_text_field( (string) $request->get_param( 'model_preference' ) );
		}
		if ( null !== $request->get_param( 'skip_decorative' ) ) {
			$current['skip_decorative'] = (bool) $request->get_param( 'skip_decorative' );
		}
		if ( null !== $request->get_param( 'delete_on_uninstall' ) ) {
			$current['delete_on_uninstall'] = (bool) $request->get_param( 'delete_on_uninstall' );
		}

		update_option( Bulkshift_AI_Installer::SETTINGS_OPTION, $current );

		return rest_ensure_response( Bulkshift_AI_Installer::get_settings() );
	}

	/**
	 * Returns nested schema definition for the /apply `items` argument.
	 *
	 * @return array<string, mixed>
	 */
	private function get_apply_items_arg_schema() {
		return array(
			'type'     => 'array',
			'required' => true,
			'items'    => array(
				'type'       => 'object',
				'required'   => array( 'id', 'changes' ),
				'properties' => array(
					'id'      => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'changes' => array(
						'type'       => 'object',
						'properties' => array(
							'alt_text'          => array( 'type' => 'string' ),
							'title'             => array( 'type' => 'string' ),
							'caption'           => array( 'type' => 'string' ),
							'short_description' => array( 'type' => 'string' ),
							'featured_alt_text' => array( 'type' => 'string' ),
							'faqs'              => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'required'   => array( 'question', 'answer' ),
									'properties' => array(
										'question' => array( 'type' => 'string' ),
										'answer'   => array( 'type' => 'string' ),
									),
								),
							),
							'attributes'        => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'required'   => array( 'name', 'value' ),
									'properties' => array(
										'name'  => array( 'type' => 'string' ),
										'value' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Returns argument definitions for the /audit route.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_audit_args() {
		return array(
			'type'     => array(
				'type'              => 'string',
				'enum'              => array( 'media', 'product' ),
				'default'           => 'media',
				'sanitize_callback' => 'sanitize_key',
			),
			'filter'   => array(
				'type'              => 'string',
				'enum'              => array( 'all', 'needs_work', 'missing_alt', 'weak_alt', 'attached', 'unattached', 'missing_copy', 'ready' ),
				'default'           => 'needs_work',
				'sanitize_callback' => 'sanitize_key',
			),
			'search'   => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'page'     => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
			'per_page' => array(
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
			),
		);
	}
}

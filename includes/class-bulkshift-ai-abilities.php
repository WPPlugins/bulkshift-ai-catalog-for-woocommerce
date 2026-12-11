<?php
/**
 * WordPress Abilities API registrations for BulkShift AI Catalog & Alt Text.
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers BulkShift AI abilities as thin adapters over the shared Readiness Service.
 */
class Bulkshift_AI_Abilities {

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
	 * Hooks category and ability registration onto Abilities API lifecycle hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the plugin's ability category.
	 *
	 * @return void
	 */
	public function register_categories() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			'bulkshift-ai',
			array(
				'label'       => __( 'BulkShift AI Catalog & Media', 'bulkshift-ai-catalog-for-woocommerce' ),
				'description' => __( 'Audit Media Library alt text and WooCommerce product catalog readiness, preview AI proposals, apply updates, and roll back batches.', 'bulkshift-ai-catalog-for-woocommerce' ),
			)
		);
	}

	/**
	 * Registers core plugin abilities.
	 *
	 * @return void
	 */
	public function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'bulkshift-ai/get-readiness-audit',
			array(
				'label'               => __( 'Get Media and Catalog Readiness Audit', 'bulkshift-ai-catalog-for-woocommerce' ),
				'description'         => __( 'Returns summary readiness scores and paginated Media Library or WooCommerce product items needing alt text or catalog copy.', 'bulkshift-ai-catalog-for-woocommerce' ),
				'category'            => 'bulkshift-ai',
				'execute_callback'    => array( $this, 'execute_get_readiness_audit' ),
				'permission_callback' => array( $this, 'permission_for_type' ),
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'type'     => array(
							'type'        => 'string',
							'enum'        => array( 'media', 'product' ),
							'default'     => 'media',
							'description' => __( 'Whether to audit Media Library images or WooCommerce products.', 'bulkshift-ai-catalog-for-woocommerce' ),
						),
						'filter'   => array(
							'type'        => 'string',
							'enum'        => array( 'all', 'needs_work', 'missing_alt', 'weak_alt', 'attached', 'unattached', 'missing_copy', 'ready' ),
							'default'     => 'needs_work',
							'description' => __( 'Readiness filter bucket.', 'bulkshift-ai-catalog-for-woocommerce' ),
						),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'summary' => array(
							'type'       => 'object',
							'properties' => array(
								'media'       => array( 'type' => 'object' ),
								'woocommerce' => array( 'type' => 'object' ),
							),
						),
						'data'    => array(
							'type'       => 'object',
							'properties' => array(
								'type'               => array( 'type' => 'string' ),
								'woocommerce_active' => array( 'type' => 'boolean' ),
								'items'              => array(
									'type'  => 'array',
									'items' => array( 'type' => 'object' ),
								),
								'total'              => array( 'type' => 'integer' ),
								'total_pages'        => array( 'type' => 'integer' ),
								'page'               => array( 'type' => 'integer' ),
								'per_page'           => array( 'type' => 'integer' ),
							),
						),
					),
				),
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array(
						'public' => true,
					),
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'bulkshift-ai/preview-enrichment',
			array(
				'label'               => __( 'Preview AI Enrichment Proposals', 'bulkshift-ai-catalog-for-woocommerce' ),
				'description'         => __( 'Generates non-destructive side-by-side AI proposals for Media Library items or WooCommerce products without modifying database state.', 'bulkshift-ai-catalog-for-woocommerce' ),
				'category'            => 'bulkshift-ai',
				'execute_callback'    => array( $this, 'execute_preview_enrichment' ),
				'permission_callback' => array( $this, 'permission_for_preview' ),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'ids' ),
					'properties' => array(
						'type' => array(
							'type'    => 'string',
							'enum'    => array( 'media', 'product' ),
							'default' => 'media',
						),
						'ids'  => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Object IDs to preview.', 'bulkshift-ai-catalog-for-woocommerce' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'type'  => array( 'type' => 'string' ),
						'items' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'             => array( 'type' => 'integer' ),
									'type'           => array( 'type' => 'string' ),
									'title'          => array( 'type' => 'string' ),
									'provider_model' => array( 'type' => 'string' ),
									'notes'          => array( 'type' => 'string' ),
									'error'          => array( 'type' => 'string' ),
									'proposals'      => array(
										'type'  => 'array',
										'items' => array(
											'type'       => 'object',
											'properties' => array(
												'field_key' => array( 'type' => 'string' ),
												'label' => array( 'type' => 'string' ),
												'old_value' => array( 'type' => 'string' ),
												'new_value' => array( 'type' => 'string' ),
											),
										),
									),
									'attributes'     => array(
										'type'  => 'array',
										'items' => array( 'type' => 'object' ),
									),
									'faqs'           => array(
										'type'  => 'array',
										'items' => array(
											'type'       => 'object',
											'properties' => array(
												'question' => array( 'type' => 'string' ),
												'answer'   => array( 'type' => 'string' ),
											),
										),
									),
								),
							),
						),
					),
				),
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array(
						'public' => true,
					),
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);

		wp_register_ability(
			'bulkshift-ai/apply-enrichment',
			array(
				'label'               => __( 'Apply Approved Enrichment With Snapshot', 'bulkshift-ai-catalog-for-woocommerce' ),
				'description'         => __( 'Applies approved metadata or catalog copy updates and saves a reversible snapshot batch ID.', 'bulkshift-ai-catalog-for-woocommerce' ),
				'category'            => 'bulkshift-ai',
				'execute_callback'    => array( $this, 'execute_apply_enrichment' ),
				'permission_callback' => array( $this, 'permission_for_apply' ),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'items' ),
					'properties' => array(
						'type'  => array(
							'type'    => 'string',
							'enum'    => array( 'media', 'product' ),
							'default' => 'media',
						),
						'items' => $this->get_apply_items_schema(),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'batch_id'      => array( 'type' => 'string' ),
						'type'          => array( 'type' => 'string' ),
						'applied_count' => array( 'type' => 'integer' ),
						'errors'        => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'      => array( 'type' => 'integer' ),
									'message' => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array(
						'public' => true,
					),
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);

		wp_register_ability(
			'bulkshift-ai/rollback-batch',
			array(
				'label'               => __( 'Rollback Enrichment Batch', 'bulkshift-ai-catalog-for-woocommerce' ),
				'description'         => __( 'Restores original Media Library or WooCommerce product values from a snapshot batch ID.', 'bulkshift-ai-catalog-for-woocommerce' ),
				'category'            => 'bulkshift-ai',
				'execute_callback'    => array( $this, 'execute_rollback_batch' ),
				'permission_callback' => array( $this, 'permission_for_rollback' ),
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'batch_id' ),
					'properties' => array(
						'batch_id' => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'Snapshot batch ID to revert.', 'bulkshift-ai-catalog-for-woocommerce' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'batch_id'        => array( 'type' => 'string' ),
						'reverted_fields' => array( 'type' => 'integer' ),
					),
				),
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array(
						'public' => true,
					),
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Returns nested JSON Schema definition for apply-enrichment `items`.
	 *
	 * @return array<string, mixed>
	 */
	private function get_apply_items_schema() {
		return array(
			'type'        => 'array',
			'description' => __( 'Array of { id, changes } objects.', 'bulkshift-ai-catalog-for-woocommerce' ),
			'items'       => array(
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
	 * Permission callback enforcing media vs product capabilities.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public function permission_for_type( $input = null ) {
		$type = is_array( $input ) && isset( $input['type'] ) ? sanitize_key( (string) $input['type'] ) : 'media';
		if ( 'product' === $type ) {
			return current_user_can( 'edit_products' );
		}

		return current_user_can( 'upload_files' );
	}

	/**
	 * Permission callback for preview-enrichment enforcing per-object edit rights.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public function permission_for_preview( $input = null ) {
		$type = is_array( $input ) && isset( $input['type'] ) ? sanitize_key( (string) $input['type'] ) : 'media';
		$ids  = is_array( $input ) && isset( $input['ids'] ) && is_array( $input['ids'] ) ? $input['ids'] : array();
		return $this->service->can_preview_items_request( $type, $ids );
	}

	/**
	 * Permission callback for apply-enrichment enforcing item edit and featured attachment rights.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public function permission_for_apply( $input = null ) {
		$type  = is_array( $input ) && isset( $input['type'] ) ? sanitize_key( (string) $input['type'] ) : 'media';
		$items = is_array( $input ) && isset( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : array();
		return $this->service->can_apply_changes_request( $type, $items );
	}

	/**
	 * Permission callback for snapshot rollback enforcing batch item capabilities.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public function permission_for_rollback( $input = null ) {
		$batch_id = is_array( $input ) && isset( $input['batch_id'] ) ? sanitize_key( (string) $input['batch_id'] ) : '';
		return $this->service->can_rollback_batch( $batch_id );
	}

	/**
	 * Execute callback: get-readiness-audit.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>
	 */
	public function execute_get_readiness_audit( $input = null ) {
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$type     = ! empty( $input['type'] ) ? sanitize_key( (string) $input['type'] ) : 'media';
		$filter   = ! empty( $input['filter'] ) ? sanitize_key( (string) $input['filter'] ) : 'needs_work';
		$page     = isset( $input['page'] ) && null !== $input['page'] ? max( 1, absint( $input['page'] ) ) : 1;
		$per_page = isset( $input['per_page'] ) && null !== $input['per_page'] ? max( 1, min( 100, absint( $input['per_page'] ) ) ) : 20;

		return array(
			'summary' => $this->service->get_audit_summary(),
			'data'    => $this->service->query_items(
				array(
					'type'     => $type,
					'filter'   => $filter,
					'page'     => $page,
					'per_page' => $per_page,
				)
			),
		);
	}

	/**
	 * Execute callback: preview-enrichment.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_preview_enrichment( $input = null ) {
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$type = ! empty( $input['type'] ) ? sanitize_key( (string) $input['type'] ) : 'media';
		$ids  = ! empty( $input['ids'] ) && is_array( $input['ids'] ) ? $input['ids'] : array();

		return $this->service->preview_items( $type, $ids );
	}

	/**
	 * Execute callback: apply-enrichment.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_apply_enrichment( $input = null ) {
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$type  = ! empty( $input['type'] ) ? sanitize_key( (string) $input['type'] ) : 'media';
		$items = ! empty( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : array();

		return $this->service->apply_changes( $type, $items );
	}

	/**
	 * Execute callback: rollback-batch.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_rollback_batch( $input = null ) {
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$batch_id = ! empty( $input['batch_id'] ) ? sanitize_key( (string) $input['batch_id'] ) : '';

		return $this->service->rollback_batch( $batch_id );
	}
}

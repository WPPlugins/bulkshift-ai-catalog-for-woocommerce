<?php
/**
 * Core domain service for readiness auditing, AI diff previews, mutations, and rollback snapshots.
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared domain service consumed by REST endpoints, Abilities API, Admin UI, and Pro add-on.
 */
class Bulkshift_AI_Readiness_Service {

	/**
	 * Gateway for AI model invocations.
	 *
	 * @var Bulkshift_AI_Gateway
	 */
	private $gateway;

	/**
	 * Constructor.
	 *
	 * @param Bulkshift_AI_Gateway $gateway AI Gateway service.
	 */
	public function __construct( Bulkshift_AI_Gateway $gateway ) {
		$this->gateway = $gateway;
	}

	/**
	 * Computes readiness summary counts across Media Library and WooCommerce products.
	 *
	 * @return array<string, mixed>
	 */
	public function get_audit_summary() {
		$is_background = $this->is_background_context();
		$can_media     = $is_background || current_user_can( 'upload_files' );
		$can_products  = class_exists( 'WooCommerce' ) && ( $is_background || current_user_can( 'edit_products' ) );
		$user_scope    = $is_background ? 0 : get_current_user_id();
		$cache_key     = sprintf(
			'audit_summary_%d_%d_%d_v%d',
			$user_scope,
			(int) $can_media,
			(int) $can_products,
			$this->get_summary_cache_version()
		);

		$cached = wp_cache_get( $cache_key, 'bulkshift_ai' );
		if ( is_array( $cached ) ) {
			return apply_filters( 'bulkshift_ai_audit_summary', $cached );
		}

		$total_media      = 0;
		$missing_alt      = 0;
		$weak_alt         = 0;
		$unattached_media = 0;

		if ( $can_media ) {
			$media_rows  = $this->fetch_media_classification_rows();
			$total_media = count( $media_rows );

			foreach ( $media_rows as $row ) {
				if ( $row['missing_alt'] ) {
					++$missing_alt;
				} elseif ( $row['weak_alt'] ) {
					++$weak_alt;
				}

				if ( ! empty( $row['unattached'] ) ) {
					++$unattached_media;
				}
			}
		}

		$ready_media   = $can_media ? max( 0, $total_media - $missing_alt - $weak_alt ) : 0;
		$media_percent = $total_media > 0 ? (int) round( ( $ready_media / $total_media ) * 100 ) : 100;

		$summary = array(
			'media'       => array(
				'total'           => $total_media,
				'missing_alt'     => $missing_alt,
				'weak_alt'        => $weak_alt,
				'ready'           => $ready_media,
				'unattached'      => $unattached_media,
				'attached'        => $can_media ? max( 0, $total_media - $unattached_media ) : 0,
				'readiness_score' => $media_percent,
			),
			'woocommerce' => array(
				'active'               => class_exists( 'WooCommerce' ),
				'hpos_enabled'         => $this->is_hpos_enabled(),
				'total'                => 0,
				'missing_short_desc'   => 0,
				'missing_featured_alt' => 0,
				'missing_gtin'         => 0,
				'readiness_score'      => 100,
			),
		);

		if ( $can_products ) {
			$product_rows         = $this->fetch_product_classification_rows();
			$total_products       = count( $product_rows );
			$missing_short        = 0;
			$missing_featured_alt = 0;
			$missing_gtin         = 0;
			$needs_work           = 0;

			foreach ( $product_rows as $row ) {
				if ( $row['missing_copy'] ) {
					++$missing_short;
				}
				if ( $row['missing_alt'] ) {
					++$missing_featured_alt;
				}
				if ( $row['missing_gtin'] ) {
					++$missing_gtin;
				}
				if ( ! $row['ready'] ) {
					++$needs_work;
				}
			}

			$ready_products  = max( 0, $total_products - $needs_work );
			$product_percent = $total_products > 0 ? (int) round( ( $ready_products / $total_products ) * 100 ) : 100;

			$summary['woocommerce'] = array(
				'active'               => true,
				'hpos_enabled'         => $this->is_hpos_enabled(),
				'total'                => $total_products,
				'missing_short_desc'   => $missing_short,
				'missing_featured_alt' => $missing_featured_alt,
				'missing_gtin'         => $missing_gtin,
				'readiness_score'      => $product_percent,
			);
		}

		wp_cache_set( $cache_key, $summary, 'bulkshift_ai', 60 );

		/**
		 * Filters the readiness summary payload.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $summary Computed readiness audit counts.
		 */
		return apply_filters( 'bulkshift_ai_audit_summary', $summary );
	}

	/**
	 * Queries paginated Media Library or WooCommerce product readiness items.
	 *
	 * @param array<string, mixed> $args Query arguments (`type`, `filter`, `search`, `page`, `per_page`).
	 * @return array<string, mixed>
	 */
	public function query_items( array $args = array() ) {
		$type     = isset( $args['type'] ) && 'product' === $args['type'] ? 'product' : 'media';
		$filter   = isset( $args['filter'] ) && '' !== (string) $args['filter'] ? sanitize_key( (string) $args['filter'] ) : 'needs_work';
		$search   = isset( $args['search'] ) ? sanitize_text_field( (string) $args['search'] ) : '';
		$page     = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, absint( $args['per_page'] ) ) ) : 20;

		if ( 'product' === $type ) {
			return $this->query_product_items( $filter, $search, $page, $per_page );
		}

		return $this->query_media_items( $filter, $search, $page, $per_page );
	}

	/**
	 * Generates non-destructive AI proposals for a list of item IDs.
	 *
	 * @param string               $type Item type ('media' or 'product').
	 * @param array<int, int>      $ids  Target object IDs.
	 * @param array<string, mixed> $args Optional execution arguments.
	 * @return array<string, mixed>|WP_Error
	 */
	public function preview_items( $type, array $ids, array $args = array() ) {
		$type = 'product' === $type ? 'product' : 'media';
		$ids  = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

		if ( empty( $ids ) ) {
			return new WP_Error(
				'bulkshift_empty_selection',
				__( 'Select at least one item to generate AI proposals.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$max_batch = (int) apply_filters( 'bulkshift_ai_max_interactive_batch', 20 );
		if ( empty( $args['bypass_batch_cap'] ) && count( $ids ) > $max_batch ) {
			return new WP_Error(
				'bulkshift_batch_limit_exceeded',
				sprintf(
					/* translators: %d: Maximum interactive items per batch. */
					__( 'Interactive previews are limited to %d items per batch to prevent API timeouts. Run another batch for additional items.', 'bulkshift-ai-catalog-for-woocommerce' ),
					$max_batch
				),
				array( 'status' => 400 )
			);
		}

		$results = array();

		foreach ( $ids as $object_id ) {
			if ( ! $this->can_edit_target_object( $object_id, $type ) ) {
				$results[] = array(
					'id'    => $object_id,
					'type'  => $type,
					'error' => __( 'Insufficient permissions to preview this item.', 'bulkshift-ai-catalog-for-woocommerce' ),
				);
				continue;
			}

			if ( 'media' === $type ) {
				$results[] = $this->build_media_preview_row( $object_id, $args );
			} else {
				$results[] = $this->build_product_preview_row( $object_id, $args );
			}
		}

		return array(
			'type'  => $type,
			'items' => $results,
		);
	}

	/**
	 * Applies approved changes and stores full before/after snapshots for 1-click rollback.
	 *
	 * @param string            $type           'media' or 'product'.
	 * @param array<int, array> $items          Array of `{ id, changes: { field_key => new_value } }`.
	 * @param string            $batch_id       Optional batch ID.
	 * @param string            $provider_model Optional model identifier.
	 * @return array<string, mixed>|WP_Error
	 */
	public function apply_changes( $type, array $items, $batch_id = '', $provider_model = 'wp-ai-client' ) {
		$type           = 'product' === $type ? 'product' : 'media';
		$batch_id       = '' !== $batch_id ? sanitize_key( $batch_id ) : sanitize_key( 'bs_' . gmdate( 'Ymd_His' ) . '_' . wp_generate_password( 6, false, false ) );
		$provider_model = sanitize_text_field( $provider_model );

		if ( empty( $items ) ) {
			return new WP_Error(
				'bulkshift_no_changes',
				__( 'No approved changes were submitted.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$applied_count = 0;
		$errors        = array();

		foreach ( $items as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['id'] ) || empty( $entry['changes'] ) || ! is_array( $entry['changes'] ) ) {
				continue;
			}

			$object_id = absint( $entry['id'] );
			if ( ! $this->can_edit_target_object( $object_id, $type ) ) {
				$errors[] = array(
					'id'      => $object_id,
					'message' => __( 'Insufficient permissions to edit this item.', 'bulkshift-ai-catalog-for-woocommerce' ),
				);
				continue;
			}

			if ( 'media' === $type ) {
				$result = $this->apply_media_item_changes( $object_id, $entry['changes'], $batch_id, $provider_model );
			} else {
				$result = $this->apply_product_item_changes( $object_id, $entry['changes'], $batch_id, $provider_model );
			}

			if ( is_wp_error( $result ) ) {
				$errors[] = array(
					'id'      => $object_id,
					'message' => $result->get_error_message(),
				);
				continue;
			}

			$applied_count += (int) $result;

			/**
			 * Fires after a single object's AI changes are persisted and snapshotted.
			 *
			 * @since 1.0.0
			 *
			 * @param string               $type      Item type ('media' or 'product').
			 * @param int                  $object_id Object ID.
			 * @param array<string, mixed> $changes   Applied changes map.
			 * @param string               $batch_id  Snapshot batch ID.
			 */
			do_action( 'bulkshift_ai_item_applied', $type, $object_id, $entry['changes'], $batch_id );
		}

		Bulkshift_AI_Plugin::bump_summary_cache_version();

		return array(
			'batch_id'      => $batch_id,
			'type'          => $type,
			'applied_count' => $applied_count,
			'errors'        => $errors,
		);
	}

	/**
	 * Lists recent snapshot batches with rollback state scoped to the caller's permissions.
	 *
	 * @param int $page     Page number.
	 * @param int $per_page Items per page.
	 * @return array<string, mixed>
	 */
	public function list_snapshots( $page = 1, $per_page = 20 ) {
		global $wpdb;

		$table_name    = Bulkshift_AI_Installer::get_snapshots_table_name();
		$page          = max( 1, absint( $page ) );
		$per_page      = max( 1, min( 100, absint( $per_page ) ) );
		$offset        = ( $page - 1 ) * $per_page;
		$allowed_types = $this->get_allowed_snapshot_types();

		if ( empty( $allowed_types ) ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => $page,
				'per_page'    => $per_page,
				'total_pages' => 1,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom snapshots table listing.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT batch_id, item_type, object_id, field_key, status, provider_model, created_by, created_at, reverted_at
				FROM %i
				ORDER BY created_at DESC, id DESC',
				$table_name
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => $page,
				'per_page'    => $per_page,
				'total_pages' => 1,
			);
		}

		$object_ids = array_values( array_unique( array_filter( array_map( 'absint', wp_list_pluck( $rows, 'object_id' ) ) ) ) );
		if ( ! empty( $object_ids ) ) {
			_prime_post_caches( $object_ids, false, true );
		}

		$batches = array();
		foreach ( $rows as $row ) {
			$bid = sanitize_key( (string) $row['batch_id'] );
			if ( '' === $bid ) {
				continue;
			}

			if ( ! isset( $batches[ $bid ] ) ) {
				$batches[ $bid ] = array(
					'batch_id'       => $bid,
					'types'          => array(),
					'object_ids'     => array(),
					'field_count'    => 0,
					'statuses'       => array(),
					'provider_model' => (string) $row['provider_model'],
					'created_at'     => (string) $row['created_at'],
					'reverted_at'    => $row['reverted_at'],
					'authorized'     => true,
				);
			}

			if ( $batches[ $bid ]['authorized'] && ! $this->can_view_snapshot_row( $row ) ) {
				$batches[ $bid ]['authorized'] = false;
			}

			$item_type                                       = 'product' === $row['item_type'] ? 'product' : 'media';
			$row_object_id                                   = absint( $row['object_id'] );
			$batches[ $bid ]['types'][ $item_type ]          = true;
			$batches[ $bid ]['object_ids'][ $row_object_id ] = true;
			++$batches[ $bid ]['field_count'];
			$batches[ $bid ]['statuses'][ (string) $row['status'] ] = true;
			if ( '' !== (string) $row['provider_model'] && strcmp( (string) $row['provider_model'], $batches[ $bid ]['provider_model'] ) > 0 ) {
				$batches[ $bid ]['provider_model'] = (string) $row['provider_model'];
			}
			if ( strcmp( (string) $row['created_at'], $batches[ $bid ]['created_at'] ) > 0 ) {
				$batches[ $bid ]['created_at'] = (string) $row['created_at'];
			}
			if ( null !== $row['reverted_at'] && ( null === $batches[ $bid ]['reverted_at'] || strcmp( (string) $row['reverted_at'], (string) $batches[ $bid ]['reverted_at'] ) > 0 ) ) {
				$batches[ $bid ]['reverted_at'] = $row['reverted_at'];
			}
		}

		$authorized_items = array();
		foreach ( $batches as $batch ) {
			if ( ! $batch['authorized'] ) {
				continue;
			}

			$types    = array_keys( $batch['types'] );
			$statuses = array_keys( $batch['statuses'] );
			sort( $statuses );

			$authorized_items[] = array(
				'batch_id'       => $batch['batch_id'],
				'item_type'      => count( $types ) > 1 ? 'mixed' : ( $types[0] ?? 'media' ),
				'field_count'    => $batch['field_count'],
				'object_count'   => count( $batch['object_ids'] ),
				'status'         => ! empty( $statuses ) ? $statuses[0] : 'applied',
				'provider_model' => $batch['provider_model'],
				'created_at'     => $batch['created_at'],
				'reverted_at'    => $batch['reverted_at'],
			);
		}

		$total       = count( $authorized_items );
		$total_pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 1;
		$page_items  = array_slice( $authorized_items, $offset, $per_page );

		return array(
			'items'       => $page_items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => max( 1, $total_pages ),
		);
	}

	/**
	 * Restores original values for all applied rows in a snapshot batch.
	 *
	 * @param string $batch_id Batch identifier.
	 * @return array<string, mixed>|WP_Error
	 */
	public function rollback_batch( $batch_id ) {
		global $wpdb;

		$batch_id   = sanitize_key( $batch_id );
		$table_name = Bulkshift_AI_Installer::get_snapshots_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom snapshots table rollback read.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE batch_id = %s AND status = %s ORDER BY id DESC',
				$table_name,
				$batch_id,
				'applied'
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return new WP_Error(
				'bulkshift_batch_not_found',
				__( 'No active applied snapshots found for that batch.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		$reverted_fields    = 0;
		$unauthorized_count = 0;

		foreach ( $rows as $row ) {
			$item_type = 'product' === (string) $row['item_type'] ? 'product' : 'media';
			$object_id = absint( $row['object_id'] );
			$field_key = (string) $row['field_key'];

			if ( ! $this->is_background_context() ) {
				$type_cap = 'product' === $item_type ? 'edit_products' : 'upload_files';
				if ( ! current_user_can( $type_cap ) || ! $this->can_edit_target_object( $object_id, $item_type ) ) {
					++$unauthorized_count;
					continue;
				}
				if ( 'product' === $item_type && 'featured_alt_text' === $field_key ) {
					$image_id = $this->resolve_product_featured_image_id( $object_id );
					if ( ! current_user_can( 'upload_files' ) || ( $image_id > 0 && ! $this->can_edit_target_object( $image_id, 'media' ) ) ) {
						++$unauthorized_count;
						continue;
					}
				}
			}

			$old_value = null !== $row['old_value'] ? (string) $row['old_value'] : '';
			$restored  = 'media' === $item_type
				? $this->restore_media_field( $object_id, $field_key, $old_value )
				: $this->restore_product_field( $object_id, $field_key, $old_value );

			if ( ! $restored ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom snapshots table status update.
			$wpdb->update(
				$table_name,
				array(
					'status'      => 'reverted',
					'reverted_at' => current_time( 'mysql', true ),
				),
				array( 'id' => absint( $row['id'] ) ),
				array( '%s', '%s' ),
				array( '%d' )
			);

			++$reverted_fields;
		}

		if ( 0 === $reverted_fields && $unauthorized_count > 0 ) {
			return new WP_Error(
				'bulkshift_forbidden',
				__( 'Insufficient permissions to revert this snapshot batch.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		Bulkshift_AI_Plugin::bump_summary_cache_version();

		return array(
			'batch_id'        => $batch_id,
			'reverted_fields' => $reverted_fields,
		);
	}

	/**
	 * Determines whether existing alt text appears auto-generated, filename-based, or too weak.
	 *
	 * @param string $alt Alt text value.
	 * @return bool
	 */
	public function is_weak_alt_text( $alt ) {
		$alt = trim( (string) $alt );
		if ( '' === $alt ) {
			return false;
		}

		$settings   = Bulkshift_AI_Installer::get_settings();
		$max_length = isset( $settings['max_alt_length'] ) ? absint( $settings['max_alt_length'] ) : 125;
		$length     = function_exists( 'mb_strlen' ) ? mb_strlen( $alt ) : strlen( $alt );

		if ( $length < 5 || $length > $max_length ) {
			return true;
		}

		if ( preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|heic)$/i', $alt ) ) {
			return true;
		}

		if ( preg_match( '/^(img|dsc|pxl|screenshot|screen[\s_-]?shot|photo|image|untitled)[_-]?\d*/i', $alt ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Converts an attachment filename into a clean, readable alt-text candidate.
	 *
	 * @param string $filename Attachment basename.
	 * @return string
	 */
	public function humanize_filename_for_alt( $filename ) {
		$base = (string) pathinfo( (string) $filename, PATHINFO_FILENAME );
		$base = (string) preg_replace( '/-(?:scaled|rotated|e\d{10,})$/i', '', $base );
		$text = trim( (string) preg_replace( '/[-_+]+/', ' ', $base ) );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		if ( '' === $text ) {
			return '';
		}

		return sanitize_text_field( ucfirst( $text ) );
	}

	/**
	 * Returns a lookup map of attachment IDs referenced as featured images or WooCommerce galleries.
	 *
	 * @return array<int, bool>
	 */
	private function get_referenced_image_id_lookup() {
		$cached = wp_cache_get( 'referenced_image_lookup', 'bulkshift_ai' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$lookup = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Single indexed read of featured/gallery attachment references; cached immediately below.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT pm.meta_value
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key IN (%s, %s)
				AND pm.meta_value <> ''
				AND p.post_status NOT IN ('trash', 'auto-draft')",
				'_thumbnail_id',
				'_product_image_gallery'
			)
		);

		foreach ( (array) $rows as $row ) {
			foreach ( explode( ',', (string) $row->meta_value ) as $part ) {
				$id = absint( trim( $part ) );
				if ( $id > 0 ) {
					$lookup[ $id ] = true;
				}
			}
		}

		wp_cache_set( 'referenced_image_lookup', $lookup, 'bulkshift_ai', 60 );

		return $lookup;
	}

	/**
	 * Builds a normalized readiness and attachment-usage classification row.
	 *
	 * @param int             $attachment_id     Attachment ID.
	 * @param int             $post_parent       Attachment parent post ID.
	 * @param string          $alt_text          Current alt text.
	 * @param array<int,bool> $referenced_lookup Featured/gallery attachment ID lookup.
	 * @return array<string, mixed>
	 */
	private function build_media_classification_entry( $attachment_id, $post_parent, $alt_text, array $referenced_lookup ) {
		$is_missing  = '' === trim( $alt_text );
		$is_weak     = ! $is_missing && $this->is_weak_alt_text( $alt_text );
		$is_attached = $post_parent > 0 || ! empty( $referenced_lookup[ $attachment_id ] );

		return array(
			'id'          => $attachment_id,
			'alt_text'    => $alt_text,
			'missing_alt' => $is_missing,
			'weak_alt'    => $is_weak,
			'ready'       => ! $is_missing && ! $is_weak,
			'attached'    => $is_attached,
			'unattached'  => ! $is_attached,
		);
	}

	/**
	 * Fetches ordered media readiness classifications across all matching image attachments.
	 *
	 * @param string $search Optional search term.
	 * @return array<int, array<string, mixed>>
	 */
	private function fetch_media_classification_rows( $search = '' ) {
		if ( ! $this->is_background_context() && ! current_user_can( 'upload_files' ) ) {
			return array();
		}

		$entries           = array();
		$referenced_lookup = $this->get_referenced_image_id_lookup();

		if ( '' !== $search ) {
			$search_query = new WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_mime_type' => 'image',
					'post_status'    => array( 'inherit', 'publish' ),
					's'              => $search,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				)
			);

			$candidate_ids = array_values( array_unique( array_filter( array_map( 'absint', $search_query->posts ) ) ) );
			if ( empty( $candidate_ids ) ) {
				return array();
			}

			_prime_post_caches( $candidate_ids, false, true );

			foreach ( $candidate_ids as $attachment_id ) {
				if ( ! $this->can_audit_or_edit_object( $attachment_id, 'media' ) ) {
					continue;
				}
				$alt_text    = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
				$post_parent = absint( get_post_field( 'post_parent', $attachment_id ) );
				$entries[]   = $this->build_media_classification_entry( $attachment_id, $post_parent, $alt_text, $referenced_lookup );
			}

			return $entries;
		}

		global $wpdb;

		$image_like = $wpdb->esc_like( 'image/' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Single indexed readiness scan across attachments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, pm.meta_value AS alt_text
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} pm
					ON p.ID = pm.post_id AND pm.meta_key = %s
				WHERE p.post_type = %s
				AND p.post_mime_type LIKE %s
				AND p.post_status IN ('inherit', 'publish')
				ORDER BY p.ID DESC, pm.meta_id ASC",
				'_wp_attachment_image_alt',
				'attachment',
				$image_like
			)
		);

		$prime_ids = array();
		foreach ( (array) $rows as $row ) {
			$aid = absint( $row->ID );
			$pid = absint( $row->post_parent );
			if ( $aid > 0 ) {
				$prime_ids[ $aid ] = true;
			}
			if ( $pid > 0 ) {
				$prime_ids[ $pid ] = true;
			}
		}
		if ( ! empty( $prime_ids ) ) {
			_prime_post_caches( array_keys( $prime_ids ), false, false );
		}

		$seen = array();
		foreach ( (array) $rows as $row ) {
			$attachment_id = absint( $row->ID );
			if ( $attachment_id <= 0 || isset( $seen[ $attachment_id ] ) ) {
				continue;
			}
			$seen[ $attachment_id ] = true;

			if ( ! $this->can_audit_or_edit_object( $attachment_id, 'media' ) ) {
				continue;
			}

			$alt_text    = null !== $row->alt_text ? (string) $row->alt_text : '';
			$post_parent = null !== $row->post_parent ? absint( $row->post_parent ) : 0;
			$entries[]   = $this->build_media_classification_entry( $attachment_id, $post_parent, $alt_text, $referenced_lookup );
		}

		return $entries;
	}

	/**
	 * Fetches ordered WooCommerce product readiness classifications.
	 *
	 * @param string $search Optional search term.
	 * @return array<int, array<string, mixed>>
	 */
	private function fetch_product_classification_rows( $search = '' ) {
		if ( ! $this->is_background_context() && ! current_user_can( 'edit_products' ) ) {
			return array();
		}

		$entries = array();

		if ( '' !== $search ) {
			$search_query = new WP_Query(
				array(
					'post_type'      => 'product',
					'post_status'    => array( 'publish', 'draft', 'pending' ),
					's'              => $search,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				)
			);

			$candidate_ids = array_values( array_unique( array_filter( array_map( 'absint', $search_query->posts ) ) ) );
			if ( empty( $candidate_ids ) ) {
				return array();
			}

			_prime_post_caches( $candidate_ids, false, true );

			$thumb_ids = array();
			foreach ( $candidate_ids as $product_id ) {
				$thumb_id = absint( get_post_meta( $product_id, '_thumbnail_id', true ) );
				if ( $thumb_id > 0 ) {
					$thumb_ids[] = $thumb_id;
				}
			}
			if ( ! empty( $thumb_ids ) ) {
				$unique_thumbs = array_values( array_unique( $thumb_ids ) );
				_prime_post_caches( $unique_thumbs, false, true );
			}

			foreach ( $candidate_ids as $product_id ) {
				if ( ! $this->can_audit_or_edit_object( $product_id, 'product' ) ) {
					continue;
				}

				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
				if ( ! $product ) {
					continue;
				}

				$short_desc   = (string) $product->get_short_description();
				$image_id     = absint( $product->get_image_id() );
				$can_read_img = $image_id > 0 && $this->can_read_object( $image_id );
				$featured_alt = $can_read_img ? (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true ) : '';
				$gtin         = (string) get_post_meta( $product_id, '_global_unique_id', true );
				$missing_copy = '' === trim( wp_strip_all_tags( $short_desc ) );
				$missing_alt  = $can_read_img && '' === trim( $featured_alt );

				$entries[] = array(
					'id'           => $product_id,
					'missing_copy' => $missing_copy,
					'missing_alt'  => $missing_alt,
					'missing_gtin' => '' === trim( $gtin ),
					'ready'        => ! $missing_copy && ! $missing_alt,
				);
			}

			return $entries;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Single indexed readiness scan across WooCommerce products.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID,
					p.post_excerpt,
					thumb.meta_value AS image_id,
					alt.meta_value AS featured_alt,
					gtin.meta_value AS gtin
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} thumb
					ON p.ID = thumb.post_id AND thumb.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} alt
					ON thumb.meta_value REGEXP '^[1-9][0-9]*$'
					AND CAST(thumb.meta_value AS UNSIGNED) = alt.post_id
					AND alt.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} gtin
					ON p.ID = gtin.post_id AND gtin.meta_key = %s
				WHERE p.post_type = %s
				AND p.post_status IN ('publish', 'draft', 'pending')
				ORDER BY p.ID DESC, thumb.meta_id ASC, alt.meta_id ASC, gtin.meta_id ASC",
				'_thumbnail_id',
				'_wp_attachment_image_alt',
				'_global_unique_id',
				'product'
			)
		);

		$prime_ids = array();
		foreach ( (array) $rows as $row ) {
			$pid = absint( $row->ID );
			$iid = null !== $row->image_id ? absint( $row->image_id ) : 0;
			if ( $pid > 0 ) {
				$prime_ids[ $pid ] = true;
			}
			if ( $iid > 0 ) {
				$prime_ids[ $iid ] = true;
			}
		}
		if ( ! empty( $prime_ids ) ) {
			_prime_post_caches( array_keys( $prime_ids ), false, false );
		}

		$seen = array();
		foreach ( (array) $rows as $row ) {
			$product_id = absint( $row->ID );
			if ( $product_id <= 0 || isset( $seen[ $product_id ] ) ) {
				continue;
			}
			$seen[ $product_id ] = true;

			if ( ! $this->can_audit_or_edit_object( $product_id, 'product' ) ) {
				continue;
			}

			$short_desc   = (string) $row->post_excerpt;
			$image_id     = null !== $row->image_id ? absint( $row->image_id ) : 0;
			$can_read_img = $image_id > 0 && $this->can_read_object( $image_id );
			$featured_alt = ( $can_read_img && null !== $row->featured_alt ) ? (string) $row->featured_alt : '';
			$gtin         = null !== $row->gtin ? (string) $row->gtin : '';
			$missing_copy = '' === trim( wp_strip_all_tags( $short_desc ) );
			$missing_alt  = $can_read_img && '' === trim( $featured_alt );

			$entries[] = array(
				'id'           => $product_id,
				'missing_copy' => $missing_copy,
				'missing_alt'  => $missing_alt,
				'missing_gtin' => '' === trim( $gtin ),
				'ready'        => ! $missing_copy && ! $missing_alt,
			);
		}

		return $entries;
	}

	/**
	 * Queries Media Library items with readiness flags and accurate pre-slice pagination.
	 *
	 * @param string $filter   Filter key.
	 * @param string $search   Search term.
	 * @param int    $page     Page number.
	 * @param int    $per_page Items per page.
	 * @return array<string, mixed>
	 */
	private function query_media_items( $filter, $search, $page, $per_page ) {
		$candidates = $this->fetch_media_classification_rows( $search );
		$matching   = array();

		foreach ( $candidates as $entry ) {
			switch ( $filter ) {
				case 'needs_work':
					$matches = $entry['missing_alt'] || $entry['weak_alt'];
					break;
				case 'missing_alt':
					$matches = $entry['missing_alt'];
					break;
				case 'weak_alt':
					$matches = $entry['weak_alt'];
					break;
				case 'attached':
					$matches = ! empty( $entry['attached'] );
					break;
				case 'unattached':
					$matches = ! empty( $entry['unattached'] );
					break;
				case 'ready':
					$matches = $entry['ready'];
					break;
				case 'all':
					$matches = true;
					break;
				default:
					$matches = false;
					break;
			}

			if ( $matches ) {
				$matching[] = $entry;
			}
		}

		$total       = count( $matching );
		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 0;
		$offset      = ( $page - 1 ) * $per_page;
		$page_slice  = array_slice( $matching, $offset, $per_page );
		$page_ids    = wp_list_pluck( $page_slice, 'id' );

		if ( ! empty( $page_ids ) ) {
			_prime_post_caches( $page_ids, false, true );
		}

		$items = array();
		foreach ( $page_slice as $entry ) {
			$post = get_post( $entry['id'] );
			if ( ! $post ) {
				continue;
			}

			$attached_file   = (string) get_attached_file( $post->ID );
			$filename        = '' !== $attached_file ? wp_basename( $attached_file ) : '';
			$file_size_bytes = ( '' !== $attached_file && is_readable( $attached_file ) ) ? (int) filesize( $attached_file ) : 0;
			$file_size       = $file_size_bytes > 0 ? (string) size_format( $file_size_bytes ) : '';
			$meta            = wp_get_attachment_metadata( $post->ID );
			$dimensions      = ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) ? absint( $meta['width'] ) . '×' . absint( $meta['height'] ) : '';
			$thumb           = wp_get_attachment_image_url( $post->ID, 'thumbnail' );
			$edit_link       = get_edit_post_link( $post->ID, 'raw' );

			$items[] = array(
				'id'                 => (int) $post->ID,
				'type'               => 'media',
				'title'              => sanitize_text_field( $post->post_title ? $post->post_title : $filename ),
				'filename'           => sanitize_text_field( $filename ),
				'humanized_filename' => $this->humanize_filename_for_alt( $filename ),
				'file_size'          => sanitize_text_field( $file_size ),
				'file_size_bytes'    => $file_size_bytes,
				'dimensions'         => sanitize_text_field( $dimensions ),
				'is_unattached'      => ! empty( $entry['unattached'] ),
				'is_attached'        => ! empty( $entry['attached'] ),
				'thumbnail_url'      => $thumb ? esc_url_raw( $thumb ) : '',
				'edit_url'           => esc_url_raw( $edit_link ? $edit_link : '' ),
				'status_flags'       => array(
					'missing_alt' => $entry['missing_alt'],
					'weak_alt'    => $entry['weak_alt'],
					'ready'       => $entry['ready'],
					'unattached'  => ! empty( $entry['unattached'] ),
				),
				'current_values'     => array(
					'alt_text' => $entry['alt_text'],
					'title'    => sanitize_text_field( $post->post_title ),
					'caption'  => sanitize_textarea_field( $post->post_excerpt ),
				),
				'parent_context'     => ( $post->post_parent > 0 && $this->can_read_object( $post->post_parent ) ) ? sanitize_text_field( get_the_title( $post->post_parent ) ) : '',
			);
		}

		return array(
			'type'        => 'media',
			'items'       => $items,
			'total'       => $total,
			'total_pages' => $total_pages,
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}

	/**
	 * Queries WooCommerce product items with catalog readiness flags and accurate pre-slice pagination.
	 *
	 * @param string $filter   Filter key.
	 * @param string $search   Search term.
	 * @param int    $page     Page number.
	 * @param int    $per_page Items per page.
	 * @return array<string, mixed>
	 */
	private function query_product_items( $filter, $search, $page, $per_page ) {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) {
			return array(
				'type'               => 'product',
				'woocommerce_active' => false,
				'items'              => array(),
				'total'              => 0,
				'total_pages'        => 0,
				'page'               => $page,
				'per_page'           => $per_page,
			);
		}

		$candidates = $this->fetch_product_classification_rows( $search );
		$matching   = array();

		foreach ( $candidates as $entry ) {
			switch ( $filter ) {
				case 'needs_work':
					$matches = ! $entry['ready'];
					break;
				case 'missing_copy':
					$matches = $entry['missing_copy'];
					break;
				case 'missing_alt':
					$matches = $entry['missing_alt'];
					break;
				case 'ready':
					$matches = $entry['ready'];
					break;
				case 'all':
					$matches = true;
					break;
				default:
					$matches = false;
					break;
			}

			if ( $matches ) {
				$matching[] = $entry;
			}
		}

		$total       = count( $matching );
		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 0;
		$offset      = ( $page - 1 ) * $per_page;
		$page_slice  = array_slice( $matching, $offset, $per_page );
		$page_ids    = wp_list_pluck( $page_slice, 'id' );

		if ( ! empty( $page_ids ) ) {
			_prime_post_caches( $page_ids, false, true );
		}

		$items = array();
		foreach ( $page_slice as $entry ) {
			$product = wc_get_product( $entry['id'] );
			if ( ! $product ) {
				continue;
			}

			$short_desc     = (string) $product->get_short_description();
			$image_id       = absint( $product->get_image_id() );
			$can_read_image = $image_id > 0 && $this->can_read_object( $image_id );
			$can_edit_image = $image_id > 0 && $this->can_edit_target_object( $image_id, 'media' );
			$featured_alt   = $can_read_image ? (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true ) : '';
			$thumb          = $can_read_image ? wp_get_attachment_image_url( $image_id, 'thumbnail' ) : '';
			$edit_link      = get_edit_post_link( $product->get_id(), 'raw' );

			$items[] = array(
				'id'                    => (int) $product->get_id(),
				'type'                  => 'product',
				'title'                 => sanitize_text_field( $product->get_name() ),
				'thumbnail_url'         => $thumb ? esc_url_raw( $thumb ) : '',
				'edit_url'              => esc_url_raw( $edit_link ? $edit_link : '' ),
				'can_edit_featured_alt' => $can_edit_image,
				'status_flags'          => array(
					'missing_copy' => $entry['missing_copy'],
					'missing_alt'  => $entry['missing_alt'],
					'ready'        => $entry['ready'],
				),
				'current_values'        => array(
					'short_description' => $short_desc,
					'featured_alt_text' => $featured_alt,
					'sku'               => sanitize_text_field( (string) $product->get_sku() ),
				),
			);
		}

		return array(
			'type'               => 'product',
			'woocommerce_active' => true,
			'items'              => $items,
			'total'              => $total,
			'total_pages'        => $total_pages,
			'page'               => $page,
			'per_page'           => $per_page,
		);
	}

	/**
	 * Builds a single Media preview diff row.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $args          Execution args.
	 * @return array<string, mixed>
	 */
	private function build_media_preview_row( $attachment_id, array $args ) {
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return array(
				'id'    => $attachment_id,
				'type'  => 'media',
				'error' => __( 'Attachment not found.', 'bulkshift-ai-catalog-for-woocommerce' ),
			);
		}

		$proposal = $this->gateway->generate_media_proposal( $attachment_id, $args );
		if ( is_wp_error( $proposal ) ) {
			return array(
				'id'    => $attachment_id,
				'type'  => 'media',
				'title' => sanitize_text_field( $post->post_title ),
				'error' => $proposal->get_error_message(),
			);
		}

		$current_alt     = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		$current_title   = sanitize_text_field( $post->post_title );
		$current_caption = sanitize_textarea_field( $post->post_excerpt );

		return array(
			'id'             => $attachment_id,
			'type'           => 'media',
			'title'          => $current_title,
			'provider_model' => $proposal['provider_model'],
			'notes'          => $proposal['notes'],
			'proposals'      => array(
				array(
					'field_key' => 'alt_text',
					'label'     => __( 'Alt Text', 'bulkshift-ai-catalog-for-woocommerce' ),
					'old_value' => $current_alt,
					'new_value' => $proposal['alt_text'],
				),
				array(
					'field_key' => 'title',
					'label'     => __( 'Media Title', 'bulkshift-ai-catalog-for-woocommerce' ),
					'old_value' => $current_title,
					'new_value' => $proposal['title'],
				),
				array(
					'field_key' => 'caption',
					'label'     => __( 'Caption', 'bulkshift-ai-catalog-for-woocommerce' ),
					'old_value' => $current_caption,
					'new_value' => $proposal['caption'],
				),
			),
		);
	}

	/**
	 * Builds a single WooCommerce product preview diff row.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $args       Execution args.
	 * @return array<string, mixed>
	 */
	private function build_product_preview_row( $product_id, array $args ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array(
				'id'    => $product_id,
				'type'  => 'product',
				'error' => __( 'WooCommerce is not active.', 'bulkshift-ai-catalog-for-woocommerce' ),
			);
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return array(
				'id'    => $product_id,
				'type'  => 'product',
				'error' => __( 'Product not found.', 'bulkshift-ai-catalog-for-woocommerce' ),
			);
		}

		$proposal = $this->gateway->generate_product_proposal( $product_id, $args );
		if ( is_wp_error( $proposal ) ) {
			return array(
				'id'    => $product_id,
				'type'  => 'product',
				'title' => sanitize_text_field( $product->get_name() ),
				'error' => $proposal->get_error_message(),
			);
		}

		$proposals = array(
			array(
				'field_key' => 'short_description',
				'label'     => __( 'Short Description', 'bulkshift-ai-catalog-for-woocommerce' ),
				'old_value' => (string) $product->get_short_description(),
				'new_value' => $proposal['short_description'],
			),
		);

		$image_id = absint( $product->get_image_id() );
		if ( $image_id > 0 && $this->can_edit_target_object( $image_id, 'media' ) ) {
			$featured_alt = (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true );
			$proposals[]  = array(
				'field_key' => 'featured_alt_text',
				'label'     => __( 'Featured Image Alt Text', 'bulkshift-ai-catalog-for-woocommerce' ),
				'old_value' => $featured_alt,
				'new_value' => $proposal['featured_alt_text'],
			);
		}

		return array(
			'id'             => $product_id,
			'type'           => 'product',
			'title'          => sanitize_text_field( $product->get_name() ),
			'provider_model' => $proposal['provider_model'],
			'notes'          => $proposal['notes'],
			'attributes'     => $proposal['attributes'],
			'faqs'           => $proposal['faqs'],
			'proposals'      => $proposals,
		);
	}

	/**
	 * Applies media fields and writes snapshot entries.
	 *
	 * @param int                  $attachment_id  Attachment ID.
	 * @param array<string, mixed> $changes        Changes map.
	 * @param string               $batch_id       Batch ID.
	 * @param string               $provider_model Provider label.
	 * @return int|WP_Error Count of applied fields.
	 */
	private function apply_media_item_changes( $attachment_id, array $changes, $batch_id, $provider_model ) {
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'bulkshift_invalid_attachment', __( 'Attachment not found.', 'bulkshift-ai-catalog-for-woocommerce' ) );
		}

		$applied      = 0;
		$post_updates = array( 'ID' => $attachment_id );

		if ( array_key_exists( 'alt_text', $changes ) ) {
			$old_alt = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
			$new_alt = sanitize_text_field( (string) $changes['alt_text'] );
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $new_alt );
			$this->record_snapshot( $batch_id, 'media', $attachment_id, 'alt_text', $old_alt, $new_alt, $provider_model );
			++$applied;
		}

		if ( array_key_exists( 'title', $changes ) ) {
			$old_title                  = (string) $post->post_title;
			$new_title                  = sanitize_text_field( (string) $changes['title'] );
			$post_updates['post_title'] = $new_title;
			$this->record_snapshot( $batch_id, 'media', $attachment_id, 'title', $old_title, $new_title, $provider_model );
			++$applied;
		}

		if ( array_key_exists( 'caption', $changes ) ) {
			$old_caption                  = (string) $post->post_excerpt;
			$new_caption                  = sanitize_textarea_field( (string) $changes['caption'] );
			$post_updates['post_excerpt'] = $new_caption;
			$this->record_snapshot( $batch_id, 'media', $attachment_id, 'caption', $old_caption, $new_caption, $provider_model );
			++$applied;
		}

		if ( count( $post_updates ) > 1 ) {
			wp_update_post( $post_updates );
		}

		return $applied;
	}

	/**
	 * Applies WooCommerce product fields via WC_Product CRUD and writes snapshot entries.
	 *
	 * @param int                  $product_id     Product ID.
	 * @param array<string, mixed> $changes        Changes map.
	 * @param string               $batch_id       Batch ID.
	 * @param string               $provider_model Provider label.
	 * @return int|WP_Error Count of applied fields.
	 */
	private function apply_product_item_changes( $product_id, array $changes, $batch_id, $provider_model ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return new WP_Error( 'bulkshift_woocommerce_inactive', __( 'WooCommerce is not active.', 'bulkshift-ai-catalog-for-woocommerce' ) );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return new WP_Error( 'bulkshift_invalid_product', __( 'Product not found.', 'bulkshift-ai-catalog-for-woocommerce' ) );
		}

		if ( array_key_exists( 'featured_alt_text', $changes ) ) {
			if ( ! $this->is_background_context() && ! current_user_can( 'upload_files' ) ) {
				return new WP_Error(
					'bulkshift_forbidden_featured_image',
					__( 'Insufficient permissions to edit Media Library alt text.', 'bulkshift-ai-catalog-for-woocommerce' ),
					array( 'status' => rest_authorization_required_code() )
				);
			}

			$check_image_id = absint( $product->get_image_id() );
			if ( $check_image_id > 0 && ! $this->can_edit_target_object( $check_image_id, 'media' ) ) {
				return new WP_Error(
					'bulkshift_forbidden_featured_image',
					__( 'Insufficient permissions to edit the featured image alt text.', 'bulkshift-ai-catalog-for-woocommerce' ),
					array( 'status' => rest_authorization_required_code() )
				);
			}
		}

		$applied    = 0;
		$needs_save = false;

		if ( array_key_exists( 'short_description', $changes ) ) {
			$old_short = (string) $product->get_short_description();
			$new_short = wp_kses_post( (string) $changes['short_description'] );
			$product->set_short_description( $new_short );
			$this->record_snapshot( $batch_id, 'product', $product_id, 'short_description', $old_short, $new_short, $provider_model );
			$needs_save = true;
			++$applied;
		}

		if ( array_key_exists( 'featured_alt_text', $changes ) ) {
			$image_id = absint( $product->get_image_id() );
			if ( $image_id > 0 && $this->can_edit_target_object( $image_id, 'media' ) ) {
				$old_alt = (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true );
				$new_alt = sanitize_text_field( (string) $changes['featured_alt_text'] );
				update_post_meta( $image_id, '_wp_attachment_image_alt', $new_alt );
				$this->record_snapshot( $batch_id, 'product', $product_id, 'featured_alt_text', $old_alt, $new_alt, $provider_model );
				++$applied;
			}
		}

		if ( array_key_exists( 'faqs', $changes ) && is_array( $changes['faqs'] ) ) {
			$old_faqs       = get_post_meta( $product_id, '_bulkshift_product_faqs', true );
			$sanitized_old  = is_array( $old_faqs ) ? $this->sanitize_faqs_list( $old_faqs ) : array();
			$sanitized_faqs = $this->sanitize_faqs_list( $changes['faqs'] );
			$new_faqs       = wp_json_encode( $sanitized_faqs );
			update_post_meta( $product_id, '_bulkshift_product_faqs', $sanitized_faqs );
			$this->record_snapshot( $batch_id, 'product', $product_id, 'faqs', ! empty( $sanitized_old ) ? (string) wp_json_encode( $sanitized_old ) : '', (string) $new_faqs, $provider_model );
			++$applied;
		}

		if ( $needs_save ) {
			$product->save();
		}

		/**
		 * Allows extensions (like Pro attribute extraction) to persist extra product fields safely.
		 *
		 * @since 1.0.0
		 *
		 * @param WC_Product           $product        WooCommerce product object.
		 * @param array<string, mixed> $changes        Submitted changes map.
		 * @param string               $batch_id       Batch ID.
		 * @param string               $provider_model Provider label.
		 */
		do_action( 'bulkshift_ai_apply_extra_product_changes', $product, $changes, $batch_id, $provider_model );

		return $applied;
	}

	/**
	 * Restores a single Media Library field from a snapshot.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $field_key     Field name.
	 * @param string $old_value     Original value.
	 * @return bool Whether the field was restored.
	 */
	private function restore_media_field( $attachment_id, $field_key, $old_value ) {
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return false;
		}

		if ( 'alt_text' === $field_key ) {
			if ( '' === $old_value ) {
				delete_post_meta( $attachment_id, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $old_value ) );
			}
			return true;
		}

		if ( 'title' === $field_key ) {
			$updated = wp_update_post(
				array(
					'ID'         => $attachment_id,
					'post_title' => sanitize_text_field( $old_value ),
				)
			);
			return ! is_wp_error( $updated ) && $updated > 0;
		}

		if ( 'caption' === $field_key ) {
			$updated = wp_update_post(
				array(
					'ID'           => $attachment_id,
					'post_excerpt' => sanitize_textarea_field( $old_value ),
				)
			);
			return ! is_wp_error( $updated ) && $updated > 0;
		}

		return false;
	}

	/**
	 * Restores a single WooCommerce product field from a snapshot.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $field_key  Field name.
	 * @param string $old_value  Original value.
	 * @return bool Whether the field was restored.
	 */
	private function restore_product_field( $product_id, $field_key, $old_value ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return false;
		}

		if ( 'short_description' === $field_key ) {
			$product->set_short_description( wp_kses_post( $old_value ) );
			$product->save();
			return true;
		}

		if ( 'featured_alt_text' === $field_key ) {
			$image_id = absint( $product->get_image_id() );
			if ( $image_id <= 0 || ! $this->can_edit_target_object( $image_id, 'media' ) ) {
				return false;
			}
			if ( '' === $old_value ) {
				delete_post_meta( $image_id, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $image_id, '_wp_attachment_image_alt', sanitize_text_field( $old_value ) );
			}
			return true;
		}

		if ( 'faqs' === $field_key ) {
			$decoded        = json_decode( $old_value, true );
			$sanitized_faqs = $this->sanitize_faqs_list( $decoded );
			if ( empty( $sanitized_faqs ) ) {
				delete_post_meta( $product_id, '_bulkshift_product_faqs' );
			} else {
				update_post_meta( $product_id, '_bulkshift_product_faqs', $sanitized_faqs );
			}
			return true;
		}

		$has_extra_handler = (bool) has_action( 'bulkshift_ai_restore_extra_product_field' );
		do_action( 'bulkshift_ai_restore_extra_product_field', $product, $field_key, $old_value );

		return $has_extra_handler;
	}

	/**
	 * Inserts a snapshot row into the audit table.
	 *
	 * @param string $batch_id       Batch ID.
	 * @param string $item_type      Item type.
	 * @param int    $object_id      Object ID.
	 * @param string $field_key      Field key.
	 * @param string $old_value      Old value.
	 * @param string $new_value      New value.
	 * @param string $provider_model Model identifier.
	 * @return void
	 */
	public function record_snapshot( $batch_id, $item_type, $object_id, $field_key, $old_value, $new_value, $provider_model = 'wp-ai-client' ) {
		global $wpdb;

		$table_name = Bulkshift_AI_Installer::get_snapshots_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom snapshots table insert.
		$wpdb->insert(
			$table_name,
			array(
				'batch_id'       => sanitize_key( $batch_id ),
				'item_type'      => sanitize_key( $item_type ),
				'object_id'      => absint( $object_id ),
				'field_key'      => sanitize_key( $field_key ),
				'old_value'      => $old_value,
				'new_value'      => $new_value,
				'status'         => 'applied',
				'provider_model' => sanitize_text_field( $provider_model ),
				'created_by'     => get_current_user_id(),
				'created_at'     => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
	}

	/**
	 * Sanitizes a list of product FAQ entries.
	 *
	 * @param mixed $faqs Raw FAQ list payload.
	 * @return array<int, array{question: string, answer: string}>
	 */
	private function sanitize_faqs_list( $faqs ) {
		if ( ! is_array( $faqs ) ) {
			return array();
		}

		$sanitized = array();
		foreach ( $faqs as $faq ) {
			if ( ! is_array( $faq ) ) {
				continue;
			}

			$question = isset( $faq['question'] ) ? sanitize_text_field( (string) $faq['question'] ) : '';
			$answer   = isset( $faq['answer'] ) ? sanitize_textarea_field( (string) $faq['answer'] ) : '';

			if ( '' === $question || '' === $answer ) {
				continue;
			}

			$sanitized[] = array(
				'question' => $question,
				'answer'   => $answer,
			);
		}

		return $sanitized;
	}

	/**
	 * Checks whether WooCommerce HPOS (custom order tables) is active.
	 *
	 * @return bool
	 */
	private function is_hpos_enabled() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
			return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}

		return false;
	}

	/**
	 * Checks whether execution is in an unauthenticated background context (cron or CLI without --user).
	 *
	 * @return bool
	 */
	private function is_background_context() {
		return wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI && ! is_user_logged_in() );
	}

	/**
	 * Returns the current cache version integer for per-user summary caches.
	 *
	 * @return int
	 */
	private function get_summary_cache_version() {
		$version = wp_cache_get( 'audit_summary_version', 'bulkshift_ai' );
		if ( is_numeric( $version ) && (int) $version > 0 ) {
			return (int) $version;
		}

		wp_cache_set( 'audit_summary_version', 1, 'bulkshift_ai', DAY_IN_SECONDS );
		return 1;
	}

	/**
	 * Checks whether the current caller may read metadata for a post or attachment.
	 *
	 * @param int $object_id Post or attachment ID.
	 * @return bool
	 */
	private function can_read_object( $object_id ) {
		$post = get_post( absint( $object_id ) );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}

		if ( $this->is_background_context() ) {
			return true;
		}

		if ( ! post_type_exists( $post->post_type ) ) {
			return 'product' === $post->post_type && current_user_can( 'edit_products' );
		}

		return current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Checks whether the current caller is authorized to preview or modify a target post object.
	 *
	 * @param int    $object_id     Post or attachment ID.
	 * @param string $expected_type Optional expected logical type ('media' or 'product').
	 * @return bool
	 */
	private function can_edit_target_object( $object_id, $expected_type = '' ) {
		$post = get_post( absint( $object_id ) );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}

		if ( '' !== $expected_type ) {
			$required_post_type = 'product' === $expected_type ? 'product' : 'attachment';
			if ( $required_post_type !== $post->post_type ) {
				return false;
			}
		}

		if ( $this->is_background_context() ) {
			return true;
		}

		$required_cap = 'product' === $post->post_type ? 'edit_products' : 'upload_files';
		if ( ! current_user_can( $required_cap ) ) {
			return false;
		}

		if ( ! post_type_exists( $post->post_type ) ) {
			return 'product' === $post->post_type;
		}

		return current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Checks whether the current caller can view and edit an object in readiness audit listings.
	 *
	 * @param int    $object_id     Post or attachment ID.
	 * @param string $expected_type Logical type ('media' or 'product').
	 * @return bool
	 */
	private function can_audit_or_edit_object( $object_id, $expected_type ) {
		return $this->can_read_object( $object_id ) && $this->can_edit_target_object( $object_id, $expected_type );
	}

	/**
	 * Resolves a WooCommerce product's featured image attachment ID.
	 *
	 * @param int $product_id Product ID.
	 * @return int
	 */
	private function resolve_product_featured_image_id( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return 0;
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				return absint( $product->get_image_id() );
			}
		}

		return absint( get_post_meta( $product_id, '_thumbnail_id', true ) );
	}

	/**
	 * Checks REST/Ability permission for preview requests across every requested object ID.
	 *
	 * @param string          $type Target type ('media' or 'product').
	 * @param array<int, int> $ids  Requested object IDs.
	 * @return bool
	 */
	public function can_preview_items_request( $type, array $ids ) {
		$type = 'product' === $type ? 'product' : 'media';

		if ( ! $this->is_background_context() ) {
			$base_cap = 'product' === $type ? 'edit_products' : 'upload_files';
			if ( ! current_user_can( $base_cap ) ) {
				return false;
			}
		}

		$normalized_ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		foreach ( $normalized_ids as $object_id ) {
			if ( get_post( $object_id ) && ! $this->can_edit_target_object( $object_id, $type ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Checks REST/Ability permission for apply requests, including featured image alt mutations.
	 *
	 * @param string            $type  Target type ('media' or 'product').
	 * @param array<int, mixed> $items Submitted items list.
	 * @return bool
	 */
	public function can_apply_changes_request( $type, array $items ) {
		$type = 'product' === $type ? 'product' : 'media';

		if ( ! $this->is_background_context() ) {
			$base_cap = 'product' === $type ? 'edit_products' : 'upload_files';
			if ( ! current_user_can( $base_cap ) ) {
				return false;
			}
		}

		foreach ( $items as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
				continue;
			}

			$object_id = absint( $entry['id'] );
			if ( get_post( $object_id ) && ! $this->can_edit_target_object( $object_id, $type ) ) {
				return false;
			}

			if ( 'product' === $type && ! empty( $entry['changes'] ) && is_array( $entry['changes'] ) && array_key_exists( 'featured_alt_text', $entry['changes'] ) ) {
				if ( ! $this->is_background_context() && ! current_user_can( 'upload_files' ) ) {
					return false;
				}
				$image_id = $this->resolve_product_featured_image_id( $object_id );
				if ( $image_id > 0 && get_post( $image_id ) && ! $this->can_edit_target_object( $image_id, 'media' ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Checks REST/Ability permission to roll back a specific snapshot batch ID.
	 *
	 * @param string $batch_id Batch identifier.
	 * @return bool
	 */
	public function can_rollback_batch( $batch_id ) {
		if ( $this->is_background_context() ) {
			return true;
		}

		if ( ! current_user_can( 'upload_files' ) && ! current_user_can( 'edit_products' ) ) {
			return false;
		}

		$batch_id = sanitize_key( (string) $batch_id );
		if ( '' === $batch_id ) {
			return true;
		}

		global $wpdb;

		$table_name = Bulkshift_AI_Installer::get_snapshots_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Permission check inspects snapshot rows for target capabilities.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT item_type, object_id, field_key, created_by FROM %i WHERE batch_id = %s',
				$table_name,
				$batch_id
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return true;
		}

		foreach ( $rows as $row ) {
			if ( ! $this->can_view_snapshot_row( $row ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Checks whether the current caller is authorized to view or revert a snapshot row.
	 *
	 * @param array<string, mixed> $row Snapshot row.
	 * @return bool
	 */
	private function can_view_snapshot_row( array $row ) {
		if ( $this->is_background_context() ) {
			return true;
		}

		$item_type = 'product' === (string) $row['item_type'] ? 'product' : 'media';
		$object_id = absint( $row['object_id'] );
		$type_cap  = 'product' === $item_type ? 'edit_products' : 'upload_files';

		if ( ! current_user_can( $type_cap ) ) {
			return false;
		}

		if ( 'product' === $item_type && 'featured_alt_text' === (string) $row['field_key'] ) {
			if ( ! current_user_can( 'upload_files' ) ) {
				return false;
			}
			$image_id = $this->resolve_product_featured_image_id( $object_id );
			if ( $image_id > 0 && get_post( $image_id ) && ! $this->can_edit_target_object( $image_id, 'media' ) ) {
				return false;
			}
		}

		if ( get_post( $object_id ) ) {
			return $this->can_edit_target_object( $object_id, $item_type );
		}

		$others_cap = 'product' === $item_type ? 'edit_others_products' : 'edit_others_posts';
		$created_by = isset( $row['created_by'] ) ? absint( $row['created_by'] ) : 0;
		return ( $created_by > 0 && get_current_user_id() === $created_by ) || current_user_can( $others_cap );
	}

	/**
	 * Returns snapshot item types visible to the current caller based on capabilities.
	 *
	 * @return array<int, string>
	 */
	private function get_allowed_snapshot_types() {
		if ( $this->is_background_context() ) {
			return array( 'media', 'product' );
		}

		$allowed_types = array();
		if ( current_user_can( 'upload_files' ) ) {
			$allowed_types[] = 'media';
		}
		if ( current_user_can( 'edit_products' ) ) {
			$allowed_types[] = 'product';
		}

		return $allowed_types;
	}
}

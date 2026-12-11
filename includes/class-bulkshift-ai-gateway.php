<?php
/**
 * WordPress 7.0+ AI Client and Connectors gateway.
 *
 * @package BulkShift_AI_Catalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps wp_ai_client_prompt() and wp_get_connectors() with safe error handling and filters.
 */
class Bulkshift_AI_Gateway {

	/**
	 * Returns environment capability and AI connector diagnostics (without exposing secret values).
	 *
	 * @return array<string, mixed>
	 */
	public function get_environment_status() {
		$supports_ai      = function_exists( 'wp_supports_ai' ) ? wp_supports_ai() : false;
		$has_prompt_api   = function_exists( 'wp_ai_client_prompt' );
		$is_text_ready    = false;
		$ai_connectors    = array();
		$configured_count = 0;

		if ( function_exists( 'wp_get_connectors' ) ) {
			$all_connectors = wp_get_connectors();
			$ai_registry    = ( $supports_ai && class_exists( '\WordPress\AiClient\AiClient' ) )
				? \WordPress\AiClient\AiClient::defaultRegistry()
				: null;

			foreach ( $all_connectors as $connector_id => $connector ) {
				if ( empty( $connector['type'] ) || 'ai_provider' !== $connector['type'] ) {
					continue;
				}

				$connector_key = (string) $connector_id;
				$is_configured = false;
				if ( $ai_registry && $ai_registry->hasProvider( $connector_key ) ) {
					try {
						$is_configured = (bool) $ai_registry->isProviderConfigured( $connector_key );
					} catch ( \Throwable $e ) {
						$is_configured = false;
					}
				}

				if ( $is_configured ) {
					++$configured_count;
				}

				$plugin_active = true;
				if ( isset( $connector['plugin']['is_active'] ) && is_callable( $connector['plugin']['is_active'] ) ) {
					$plugin_active = (bool) call_user_func( $connector['plugin']['is_active'] );
				}

				$ai_connectors[] = array(
					'id'            => sanitize_key( $connector_id ),
					'name'          => isset( $connector['name'] ) ? sanitize_text_field( $connector['name'] ) : sanitize_key( $connector_id ),
					'plugin_active' => $plugin_active,
					'is_configured' => $is_configured,
				);
			}
		}

		if ( $supports_ai && $has_prompt_api ) {
			$probe         = wp_ai_client_prompt( 'Health check' );
			$is_text_ready = is_object( $probe ) && is_callable( array( $probe, 'is_supported_for_text_generation' ) ) && $probe->is_supported_for_text_generation();
		}

		/**
		 * Filters whether the AI gateway is considered ready for generation.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $is_text_ready Detected readiness from WP AI Client.
		 */
		$is_text_ready = (bool) apply_filters( 'bulkshift_ai_gateway_is_ready', $is_text_ready );

		return array(
			'wp_version'         => get_bloginfo( 'version' ),
			'supports_ai'        => $supports_ai,
			'has_prompt_api'     => $has_prompt_api,
			'is_ready'           => $is_text_ready,
			'configured_count'   => $configured_count,
			'connectors'         => $ai_connectors,
			'connectors_url'     => admin_url( 'options-connectors.php' ),
			'woocommerce_active' => class_exists( 'WooCommerce' ),
			'pro_active'         => defined( 'BULKSHIFT_AI_PRO_VERSION' ),
		);
	}

	/**
	 * Generates AI metadata proposals (alt text, title, caption) for an image attachment.
	 *
	 * @param int                  $attachment_id Media attachment ID.
	 * @param array<string, mixed> $context       Optional context overrides.
	 * @return array<string, mixed>|WP_Error
	 */
	public function generate_media_proposal( $attachment_id, array $context = array() ) {
		$attachment_id = absint( $attachment_id );
		$post          = get_post( $attachment_id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error(
				'bulkshift_invalid_attachment',
				__( 'Attachment not found.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		$mime_type = get_post_mime_type( $attachment_id );
		if ( ! is_string( $mime_type ) || 0 !== strpos( $mime_type, 'image/' ) ) {
			return new WP_Error(
				'bulkshift_unsupported_mime',
				__( 'Only image attachments can be processed for alt text.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$file_path = get_attached_file( $attachment_id );
		if ( ! $file_path || ! file_exists( $file_path ) ) {
			return new WP_Error(
				'bulkshift_missing_file',
				__( 'The image file could not be located on disk.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		/**
		 * Short-circuit filter allowing automated tests or custom providers to supply media proposals.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed>|WP_Error|null $pre_result    Null to proceed with WP AI Client.
		 * @param int                                $attachment_id Attachment ID.
		 * @param array<string, mixed>               $context       Context args.
		 */
		$pre_result = apply_filters( 'bulkshift_ai_pre_generate_media', null, $attachment_id, $context );
		if ( null !== $pre_result ) {
			return $pre_result;
		}

		$ready_check = $this->assert_ai_ready();
		if ( is_wp_error( $ready_check ) ) {
			return $ready_check;
		}

		$settings        = Bulkshift_AI_Installer::get_settings();
		$max_length      = isset( $settings['max_alt_length'] ) ? max( 40, min( 250, absint( $settings['max_alt_length'] ) ) ) : 125;
		$brand_tone      = ! empty( $settings['brand_tone'] ) ? sanitize_text_field( $settings['brand_tone'] ) : 'concise, descriptive, natural SEO';
		$language_hint   = ! empty( $settings['language_hint'] ) ? sanitize_text_field( $settings['language_hint'] ) : '';
		$skip_decorative = ! empty( $settings['skip_decorative'] );

		$parent_title = '';
		$product_sku  = '';
		if ( $post->post_parent > 0 && $this->can_read_object_in_context( $post->post_parent ) ) {
			$parent_post = get_post( $post->post_parent );
			if ( $parent_post ) {
				$parent_title = sanitize_text_field( $parent_post->post_title );
				if ( 'product' === $parent_post->post_type && function_exists( 'wc_get_product' ) ) {
					$wc_product = wc_get_product( $parent_post->ID );
					if ( $wc_product ) {
						$product_sku = sanitize_text_field( (string) $wc_product->get_sku() );
					}
				}
			}
		}

		$prompt_lines = array(
			'Analyze the attached image and generate accessible WordPress Media Library metadata.',
			sprintf( 'Current attachment filename: %s', basename( $file_path ) ),
			sprintf( 'Current attachment title: %s', sanitize_text_field( $post->post_title ) ),
		);
		if ( '' !== $parent_title ) {
			$prompt_lines[] = sprintf( 'Attached to content titled: %s', $parent_title );
		}
		if ( '' !== $product_sku ) {
			$prompt_lines[] = sprintf( 'Related WooCommerce product SKU: %s', $product_sku );
		}
		if ( '' !== $language_hint ) {
			$prompt_lines[] = sprintf( 'Output language: %s', $language_hint );
		}

		$system_instruction = sprintf(
			'You are a WCAG 2.2 accessibility and e-commerce SEO specialist. Write objective alt text under %d characters. Never start with "Image of" or "Picture of". Tone: %s. %s Return valid JSON matching the requested schema.',
			$max_length,
			$brand_tone,
			$skip_decorative ? 'If the image is purely a background divider or decorative flourish, set is_decorative=true and alt_text="".' : 'Always provide descriptive alt_text unless truly blank.'
		);

		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'alt_text'      => array( 'type' => 'string' ),
				'title'         => array( 'type' => 'string' ),
				'caption'       => array( 'type' => 'string' ),
				'is_decorative' => array( 'type' => 'boolean' ),
				'notes'         => array( 'type' => 'string' ),
			),
			'required'             => array( 'alt_text', 'title', 'caption', 'is_decorative', 'notes' ),
			'additionalProperties' => false,
		);

		$builder = wp_ai_client_prompt( implode( "\n", $prompt_lines ) )
			->using_system_instruction( $system_instruction )
			->with_file( $file_path, $mime_type )
			->using_temperature( 0.2 )
			->using_max_tokens( 350 )
			->as_json_response( $schema );

		$builder = $this->apply_model_preference( $builder, $settings );

		/**
		 * Filters the WP_AI_Client_Prompt_Builder before executing a media request.
		 *
		 * @since 1.0.0
		 *
		 * @param WP_AI_Client_Prompt_Builder $builder       Prompt builder instance.
		 * @param int                         $attachment_id Attachment ID.
		 * @param array<string, mixed>        $context       Request context.
		 */
		$builder = apply_filters(
			'bulkshift_ai_prompt_builder',
			$builder,
			array(
				'type'    => 'media',
				'id'      => $attachment_id,
				'context' => $context,
			)
		);

		if ( ! is_object( $builder ) || ! is_callable( array( $builder, 'is_supported_for_text_generation' ) ) || ! $builder->is_supported_for_text_generation() ) {
			return new WP_Error(
				'bulkshift_ai_unsupported',
				__( 'No configured AI Connector supports vision/text generation. Configure a provider in Settings > Connectors.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 424 )
			);
		}

		$raw_text = $builder->generate_text();
		if ( is_wp_error( $raw_text ) ) {
			return $raw_text;
		}

		$decoded = $this->decode_json_payload( $raw_text );
		if ( is_wp_error( $decoded ) ) {
			return $decoded;
		}

		$is_decorative = ! empty( $decoded['is_decorative'] );
		$alt_text      = $is_decorative ? '' : $this->truncate_on_word( sanitize_text_field( (string) ( $decoded['alt_text'] ?? '' ) ), $max_length );

		return array(
			'alt_text'       => $alt_text,
			'title'          => sanitize_text_field( (string) ( $decoded['title'] ?? '' ) ),
			'caption'        => sanitize_textarea_field( (string) ( $decoded['caption'] ?? '' ) ),
			'is_decorative'  => $is_decorative,
			'notes'          => sanitize_text_field( (string) ( $decoded['notes'] ?? '' ) ),
			'provider_model' => $this->resolve_model_label( $settings ),
		);
	}

	/**
	 * Generates structured catalog enrichment proposals for a WooCommerce product.
	 *
	 * @param int                  $product_id WooCommerce product ID.
	 * @param array<string, mixed> $context    Optional context overrides.
	 * @return array<string, mixed>|WP_Error
	 */
	public function generate_product_proposal( $product_id, array $context = array() ) {
		$product_id = absint( $product_id );

		if ( ! function_exists( 'wc_get_product' ) ) {
			return new WP_Error(
				'bulkshift_woocommerce_inactive',
				__( 'WooCommerce must be active to enrich product records.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return new WP_Error(
				'bulkshift_invalid_product',
				__( 'WooCommerce product not found.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		/**
		 * Short-circuit filter allowing automated tests or custom providers to supply product proposals.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed>|WP_Error|null $pre_result Null to proceed with WP AI Client.
		 * @param int                                $product_id Product ID.
		 * @param array<string, mixed>               $context    Context args.
		 */
		$pre_result = apply_filters( 'bulkshift_ai_pre_generate_product', null, $product_id, $context );
		if ( null !== $pre_result ) {
			return $pre_result;
		}

		$ready_check = $this->assert_ai_ready();
		if ( is_wp_error( $ready_check ) ) {
			return $ready_check;
		}

		$settings      = Bulkshift_AI_Installer::get_settings();
		$max_length    = isset( $settings['max_alt_length'] ) ? max( 40, min( 250, absint( $settings['max_alt_length'] ) ) ) : 125;
		$brand_tone    = ! empty( $settings['brand_tone'] ) ? sanitize_text_field( $settings['brand_tone'] ) : 'concise, descriptive, natural SEO';
		$language_hint = ! empty( $settings['language_hint'] ) ? sanitize_text_field( $settings['language_hint'] ) : '';

		$category_names = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'names' ) );
		if ( is_wp_error( $category_names ) ) {
			$category_names = array();
		}

		$prompt_lines = array(
			'Analyze this WooCommerce product and propose accurate catalog enrichment.',
			sprintf( 'Product Name: %s', sanitize_text_field( $product->get_name() ) ),
			sprintf( 'SKU: %s', sanitize_text_field( (string) $product->get_sku() ) ),
			sprintf( 'Categories: %s', implode( ', ', array_map( 'sanitize_text_field', $category_names ) ) ),
			sprintf( 'Price: %s', sanitize_text_field( (string) $product->get_price() ) ),
			sprintf( 'Existing Short Description: %s', wp_strip_all_tags( (string) $product->get_short_description() ) ),
			sprintf( 'Existing Full Description: %s', wp_trim_words( wp_strip_all_tags( (string) $product->get_description() ), 220 ) ),
		);
		if ( '' !== $language_hint ) {
			$prompt_lines[] = sprintf( 'Output language: %s', $language_hint );
		}

		$system_instruction = sprintf(
			'You are an e-commerce catalog merchandiser and accessibility specialist. Do not invent technical specs, dimensions, certifications, or GTIN numbers not supported by the product title, text, or image. Keep image alt text under %d characters. Tone: %s. Return valid JSON matching the schema.',
			$max_length,
			$brand_tone
		);

		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'short_description' => array( 'type' => 'string' ),
				'featured_alt_text' => array( 'type' => 'string' ),
				'attributes'        => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'name'  => array( 'type' => 'string' ),
							'value' => array( 'type' => 'string' ),
						),
						'required'             => array( 'name', 'value' ),
						'additionalProperties' => false,
					),
				),
				'faqs'              => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'question' => array( 'type' => 'string' ),
							'answer'   => array( 'type' => 'string' ),
						),
						'required'             => array( 'question', 'answer' ),
						'additionalProperties' => false,
					),
				),
				'notes'             => array( 'type' => 'string' ),
			),
			'required'             => array( 'short_description', 'featured_alt_text', 'attributes', 'faqs', 'notes' ),
			'additionalProperties' => false,
		);

		$builder = wp_ai_client_prompt( implode( "\n", $prompt_lines ) )
			->using_system_instruction( $system_instruction )
			->using_temperature( 0.25 )
			->using_max_tokens( 700 )
			->as_json_response( $schema );

		$image_id = absint( $product->get_image_id() );
		if ( $image_id > 0 && $this->can_read_object_in_context( $image_id ) ) {
			$image_file = get_attached_file( $image_id );
			$image_mime = get_post_mime_type( $image_id );
			if ( $image_file && file_exists( $image_file ) && is_string( $image_mime ) && 0 === strpos( $image_mime, 'image/' ) ) {
				$builder = $builder->with_file( $image_file, $image_mime );
			}
		}

		$builder = $this->apply_model_preference( $builder, $settings );
		$builder = apply_filters(
			'bulkshift_ai_prompt_builder',
			$builder,
			array(
				'type'    => 'product',
				'id'      => $product_id,
				'context' => $context,
			)
		);

		if ( ! is_object( $builder ) || ! is_callable( array( $builder, 'is_supported_for_text_generation' ) ) || ! $builder->is_supported_for_text_generation() ) {
			return new WP_Error(
				'bulkshift_ai_unsupported',
				__( 'No configured AI Connector supports generation. Configure a provider in Settings > Connectors.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 424 )
			);
		}

		$raw_text = $builder->generate_text();
		if ( is_wp_error( $raw_text ) ) {
			return $raw_text;
		}

		$decoded = $this->decode_json_payload( $raw_text );
		if ( is_wp_error( $decoded ) ) {
			return $decoded;
		}

		$attributes = array();
		if ( ! empty( $decoded['attributes'] ) && is_array( $decoded['attributes'] ) ) {
			foreach ( $decoded['attributes'] as $attr ) {
				if ( ! empty( $attr['name'] ) && ! empty( $attr['value'] ) ) {
					$attributes[] = array(
						'name'  => sanitize_text_field( (string) $attr['name'] ),
						'value' => sanitize_text_field( (string) $attr['value'] ),
					);
				}
			}
		}

		$faqs = array();
		if ( ! empty( $decoded['faqs'] ) && is_array( $decoded['faqs'] ) ) {
			foreach ( $decoded['faqs'] as $faq ) {
				if ( ! empty( $faq['question'] ) && ! empty( $faq['answer'] ) ) {
					$faqs[] = array(
						'question' => sanitize_text_field( (string) $faq['question'] ),
						'answer'   => sanitize_textarea_field( (string) $faq['answer'] ),
					);
				}
			}
		}

		return array(
			'short_description' => wp_kses_post( (string) ( $decoded['short_description'] ?? '' ) ),
			'featured_alt_text' => $this->truncate_on_word( sanitize_text_field( (string) ( $decoded['featured_alt_text'] ?? '' ) ), $max_length ),
			'attributes'        => $attributes,
			'faqs'              => $faqs,
			'notes'             => sanitize_text_field( (string) ( $decoded['notes'] ?? '' ) ),
			'provider_model'    => $this->resolve_model_label( $settings ),
		);
	}

	/**
	 * Verifies WordPress AI Client availability and enabled support.
	 *
	 * @return true|WP_Error
	 */
	private function assert_ai_ready() {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! function_exists( 'wp_supports_ai' ) ) {
			return new WP_Error(
				'bulkshift_wp_version_unsupported',
				__( 'WordPress 7.0 or newer with WP AI Client is required.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 500 )
			);
		}

		if ( ! wp_supports_ai() ) {
			return new WP_Error(
				'bulkshift_ai_disabled',
				__( 'AI features are disabled on this site via WP_AI_SUPPORT or wp_supports_ai filter.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 424 )
			);
		}

		return true;
	}

	/**
	 * Checks whether the current context may read metadata/files for a related post or attachment.
	 *
	 * @param int $object_id Target post or attachment ID.
	 * @return bool
	 */
	private function can_read_object_in_context( $object_id ) {
		$post = get_post( absint( $object_id ) );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}

		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI && ! is_user_logged_in() ) ) {
			return true;
		}

		if ( ! post_type_exists( $post->post_type ) ) {
			return 'product' === $post->post_type && current_user_can( 'edit_products' );
		}

		return current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Applies optional comma-separated preferred models to the prompt builder.
	 *
	 * @param WP_AI_Client_Prompt_Builder $builder  Prompt builder.
	 * @param array<string, mixed>        $settings Plugin settings.
	 * @return WP_AI_Client_Prompt_Builder
	 */
	private function apply_model_preference( $builder, array $settings ) {
		if ( ! is_object( $builder ) ) {
			return $builder;
		}

		if ( class_exists( '\WordPress\AiClient\Providers\Http\DTO\RequestOptions' ) && is_callable( array( $builder, 'using_request_options' ) ) ) {
			/**
			 * Filters the HTTP timeout (in seconds) used for WP AI Client requests.
			 *
			 * Keeping this safely below PHP's default 30-second execution limit ensures
			 * slow upstream providers surface structured WP_Error notices instead of HTTP 500 fatals.
			 *
			 * @since 1.0.0
			 *
			 * @param float $timeout Timeout in seconds.
			 */
			$timeout = (float) apply_filters( 'bulkshift_ai_request_timeout', 18.0 );
			if ( $timeout > 0 ) {
				$request_options = new \WordPress\AiClient\Providers\Http\DTO\RequestOptions();
				$request_options->setConnectTimeout( min( 5.0, $timeout ) );
				$request_options->setTimeout( $timeout );
				$builder = $builder->using_request_options( $request_options );
			}
		}

		if ( ! is_callable( array( $builder, 'using_model_preference' ) ) ) {
			return $builder;
		}

		if ( ! empty( $settings['model_preference'] ) ) {
			$models = array_values(
				array_filter(
					array_map( 'trim', explode( ',', (string) $settings['model_preference'] ) )
				)
			);
			if ( ! empty( $models ) ) {
				$builder = $builder->using_model_preference( ...array_values( $models ) );
			}
			return $builder;
		}

		$default_models = array(
			array( 'anthropic', 'claude-sonnet-5' ),
			array( 'google', 'gemini-3.6-flash' ),
			array( 'google', 'gemini-3.5-flash-lite' ),
			array( 'google', 'gemini-4-carbon' ),
			array( 'openai', 'gpt-5.6-luna' ),
			array( 'openai', 'gpt-5.4-mini' ),
		);

		/**
		 * Filters the default model preference fallback order used when settings leave it blank.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, string|array{0: string, 1: string}> $default_models Preferred provider/model list.
		 */
		$default_models = array_values( (array) apply_filters( 'bulkshift_ai_default_model_preference', $default_models ) );
		if ( ! empty( $default_models ) ) {
			$builder = $builder->using_model_preference( ...array_values( $default_models ) );
		}

		return $builder;
	}

	/**
	 * Resolves a human-readable model label for snapshot auditing.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return string
	 */
	private function resolve_model_label( array $settings ) {
		if ( ! empty( $settings['model_preference'] ) ) {
			return sanitize_text_field( (string) $settings['model_preference'] );
		}

		return 'wp-ai-client-auto';
	}

	/**
	 * Parses a JSON payload string cleanly even if wrapped in markdown fences.
	 *
	 * @param string $raw_text Raw model output.
	 * @return array<string, mixed>|WP_Error
	 */
	private function decode_json_payload( $raw_text ) {
		$trimmed = trim( (string) $raw_text );
		if ( preg_match( '/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $matches ) ) {
			$trimmed = trim( $matches[1] );
		}

		$decoded = json_decode( $trimmed, true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error(
				'bulkshift_invalid_ai_json',
				__( 'The AI provider returned an unexpected response format.', 'bulkshift-ai-catalog-for-woocommerce' ),
				array( 'status' => 502 )
			);
		}

		return $decoded;
	}

	/**
	 * Truncates text cleanly on a word boundary to fit max character constraints.
	 *
	 * @param string $text       Input string.
	 * @param int    $max_length Maximum length.
	 * @return string
	 */
	private function truncate_on_word( $text, $max_length ) {
		if ( function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $text ) <= $max_length ) {
				return $text;
			}
			$slice = mb_substr( $text, 0, $max_length );
		} else {
			if ( strlen( $text ) <= $max_length ) {
				return $text;
			}
			$slice = substr( $text, 0, $max_length );
		}

		$last_space = strrpos( $slice, ' ' );
		if ( false !== $last_space && $last_space > (int) ( $max_length * 0.6 ) ) {
			$slice = substr( $slice, 0, $last_space );
		}

		return rtrim( $slice, " \t\n\r\0\x0B,.;:-" );
	}
}

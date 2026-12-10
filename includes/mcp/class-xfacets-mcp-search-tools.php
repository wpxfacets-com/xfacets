<?php
/**
 * The three Elasticsearch-backed abilities of the site MCP server.
 *
 * @package XFacets/MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only abilities answered from the managed index: facet counts of a category and selection,
 * facet candidates of a category, and one product's indexed facet values.
 *
 * Each validates its input with `XFacets_Site_Input`, then spends one unit of the per-user budget
 * (`XFacets_MCP_Rate_Limiter`) before any gateway contact, calls one reader and returns the
 * `XFacets_MCP_Envelope` with the engine that answered. A gateway that cannot answer is reported
 * as `source: unavailable` with a fixed reason, never as zero counts. Every query is plugin-owned:
 * no input becomes a field, index, alias or clause.
 */
final class XFacets_MCP_Search_Tools {

	const TOOL_VERSION = 1;

	/**
	 * Ability name => `wp_register_ability()` arguments.
	 *
	 * @return array<string, array>
	 */
	public static function definitions(): array {
		$language = array(
			'type'        => 'string',
			'pattern'     => XFacets_Site_Input::LANGUAGE_PATTERN,
			'maxLength'   => 12,
			'description' => __( 'Catalogue language code, e.g. "en".', 'xfacets' ),
		);
		$category = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 2147483647,
			'description' => __( 'Product category term ID in that language.', 'xfacets' ),
		);

		return array(
			'xfacets/get-facet-counts'     => self::ability(
				__( 'Get facet counts', 'xfacets' ),
				__( 'The values and product counts shoppers would see for each facet of this site’s Filters in one category, optionally with facet values selected and a keyword, computed by the same engine the storefront uses now. Reports the engine and why WordPress served it when it did; when the managed index cannot answer, reports it as unavailable rather than zero counts.', 'xfacets' ),
				array(
					'language'    => $language,
					'category_id' => $category,
					'filters'     => array(
						'type'                 => 'object',
						'maxProperties'        => XFacets_Site_Input::MAX_FILTERS,
						'propertyNames'        => array( 'pattern' => XFacets_Site_Input::SLUG_PATTERN ),
						'additionalProperties' => array(
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => XFacets_Site_Input::MAX_VALUES,
							'items'    => array(
								'type'      => 'string',
								'minLength' => 1,
								'maxLength' => XFacets_Site_Input::MAX_TEXT,
							),
						),
						'description'          => __( 'Selected values by facet slug, e.g. {"color": ["red"]}. Facet slugs come from list-filters; the category is its own input.', 'xfacets' ),
					),
					'search'      => array(
						'type'        => 'string',
						'maxLength'   => XFacets_Site_Input::MAX_TEXT,
						'description' => __( 'Optional keyword, as typed in the storefront search.', 'xfacets' ),
					),
				),
				array( 'language', 'category_id' ),
				self::counts_schema(),
				'get_facet_counts'
			),
			'xfacets/get-facet-candidates' => self::ability(
				__( 'Get facet candidates', 'xfacets' ),
				__( 'For up to 30 product taxonomies: how many products of one category have a value in the managed index, how many distinct values there are and the most frequent ones, and whether the Filters already use the taxonomy. For choosing new facets.', 'xfacets' ),
				array(
					'language'    => $language,
					'category_id' => $category,
				),
				array( 'language', 'category_id' ),
				self::candidates_schema(),
				'get_facet_candidates'
			),
			'xfacets/inspect-product'      => self::ability(
				__( 'Inspect indexed product', 'xfacets' ),
				__( 'Whether one published product is in the managed index of its language and, per facet of the Filters, the values the index holds against the values WordPress would index now. Facet values only.', 'xfacets' ),
				array(
					'product_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 2147483647,
						'description' => __( 'Product ID (not a variation).', 'xfacets' ),
					),
					'language'   => $language,
				),
				array( 'product_id', 'language' ),
				self::product_schema(),
				'inspect_product'
			),
		);
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array|WP_Error
	 */
	public static function get_facet_counts( $input = null ) {
		$input = is_array( $input ) ? $input : array();
		$scope = self::scope( $input );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		list( $language, $category ) = $scope;

		$facets    = XFacets_Facet_Count_Reader::form_facets();
		$selection = XFacets_Site_Input::selection( is_array( $input['filters'] ?? null ) ? $input['filters'] : array(), $facets );
		if ( is_wp_error( $selection ) ) {
			return $selection;
		}
		if ( null === XFacets_Facet_Count_Reader::scope_facet( $facets ) ) {
			return XFacets_Site_Input::error( 'no_category_facet' );
		}
		$search = XFacets_Site_Input::search_text( isset( $input['search'] ) ? (string) $input['search'] : null );

		$admitted = XFacets_MCP_Rate_Limiter::consume();
		$payload  = is_wp_error( $admitted )
			? XFacets_Facet_Count_Reader::unavailable( 'rate_limited', array() === self::storefront_warnings() ? 'managed' : 'wordpress' )
			: XFacets_Facet_Count_Reader::read( $language, $category, $selection, $search, $facets );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$warnings = $payload['warnings'];
		if ( 'unavailable' !== $payload['source'] && has_filter( 'xfacets_page_request' ) ) {
			$warnings[] = 'page_request_filter_not_applied';
		}
		if ( $payload['labels_truncated'] ) {
			$warnings[] = 'labels_truncated';
		}

		return self::wrap( 'xfacets/get-facet-counts', $payload, $language, $payload['engine'], $warnings, $admitted );
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array|WP_Error
	 */
	public static function get_facet_candidates( $input = null ) {
		$input = is_array( $input ) ? $input : array();
		$scope = self::scope( $input );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		list( $language, $category ) = $scope;

		$facets = XFacets_Facet_Count_Reader::form_facets();
		if ( null === XFacets_Facet_Count_Reader::scope_facet( $facets ) ) {
			return XFacets_Site_Input::error( 'no_category_facet' );
		}

		$admitted = XFacets_MCP_Rate_Limiter::consume();
		$payload  = is_wp_error( $admitted )
			? XFacets_Facet_Candidate_Reader::unavailable( 'rate_limited' )
			: XFacets_Facet_Candidate_Reader::read( $language, $category, $facets );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$warnings = self::storefront_warnings();
		if ( $payload['labels_truncated'] ) {
			$warnings[] = 'labels_truncated';
		}

		return self::wrap( 'xfacets/get-facet-candidates', $payload, $language, 'managed', $warnings, $admitted );
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array|WP_Error
	 */
	public static function inspect_product( $input = null ) {
		$input    = is_array( $input ) ? $input : array();
		$language = XFacets_Site_Input::language( (string) ( $input['language'] ?? '' ) );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$product = XFacets_Site_Input::product( (int) ( $input['product_id'] ?? 0 ), $language );
		if ( is_wp_error( $product ) ) {
			return $product;
		}

		$admitted = XFacets_MCP_Rate_Limiter::consume();
		$payload  = is_wp_error( $admitted )
			? XFacets_Indexed_Product_Reader::unavailable( 'rate_limited' )
			: XFacets_Indexed_Product_Reader::read( $product, $language );

		return self::wrap( 'xfacets/inspect-product', $payload, $language, 'managed', self::storefront_warnings(), $admitted );
	}

	/**
	 * @return array|WP_Error `[ language, category ]`.
	 */
	private static function scope( array $input ) {
		$language = XFacets_Site_Input::language( (string) ( $input['language'] ?? '' ) );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$category = XFacets_Site_Input::category( (int) ( $input['category_id'] ?? 0 ), $language );

		return is_wp_error( $category ) ? $category : array( $language, $category );
	}

	/** The managed index is read directly; say when the storefront does not use it. */
	private static function storefront_warnings(): array {
		$settings = XFacets_Admin_Settings::get_settings();

		return 'elastic-search' === ( $settings['general']['product']['filter_mode'] ?? '' ) ? array() : array( 'filter_mode_wordpress' );
	}

	/**
	 * The envelope: `source`, `unavailable_reason` and the engine move from the payload to it.
	 *
	 * @param true|WP_Error $admitted The rate limiter's verdict.
	 */
	private static function wrap( string $tool, array $payload, string $language, string $engine, array $warnings, $admitted ): array {
		$meta = array(
			'source'    => $payload['source'],
			'engine'    => $engine,
			'language'  => $language,
			'truncated' => $payload['truncated'],
			'warnings'  => $warnings,
		);
		if ( 'unavailable' === $payload['source'] ) {
			$meta['unavailable_reason'] = $payload['unavailable_reason'];
			if ( is_wp_error( $admitted ) ) {
				$meta['retry_after_s'] = XFacets_MCP_Rate_Limiter::retry_after( $admitted );
			}
		}

		return XFacets_MCP_Envelope::wrap( $tool, self::TOOL_VERSION, array_diff_key( $payload, array_flip( array( 'source', 'unavailable_reason', 'engine', 'warnings', 'labels_truncated' ) ) ), $meta );
	}

	/**
	 * Arguments common to every xFacets ability (as `XFacets_MCP_Local_Tools`).
	 */
	private static function ability( string $label, string $description, array $properties, array $required, array $payload_schema, string $method ): array {
		return array(
			'label'               => $label,
			'description'         => $description,
			'category'            => XFacets_MCP_Server::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => $properties,
				'required'             => $required,
			),
			'output_schema'       => XFacets_MCP_Envelope::schema( $payload_schema ),
			'execute_callback'    => array( __CLASS__, $method ),
			'permission_callback' => array( 'XFacets_MCP_Access', 'ability_permission' ),
			// `public` is deliberately absent: WordPress maps it to REST exposure.
			'meta'                => array(
				'show_in_rest' => false,
				'mcp'          => array( 'public' => false ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		);
	}

	private static function counts_schema(): array {
		$count  = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$bucket = XFacets_MCP_Envelope::object(
			array(
				'value' => array(
					'type'      => 'string',
					'maxLength' => XFacets_Facet_Count_Reader::MAX_VALUE,
				),
				'label' => array(
					'type'      => 'string',
					'maxLength' => XFacets_Facet_Count_Reader::MAX_LABEL,
				),
				'count' => $count,
			)
		);

		return XFacets_MCP_Envelope::object(
			array(
				'fallback_reason' => array(
					'type'      => 'string',
					'maxLength' => 32,
				),
				'total'           => array(
					'type'    => array( 'integer', 'null' ),
					'minimum' => 0,
				),
				'total_relation'  => array(
					'type' => array( 'string', 'null' ),
					'enum' => array( 'eq', 'gte', null ),
				),
				'facets'          => XFacets_MCP_Envelope::list_of(
					XFacets_MCP_Envelope::object(
						array(
							'slug'      => array(
								'type'      => 'string',
								'maxLength' => 128,
							),
							'type'      => array(
								'type'      => 'string',
								'maxLength' => 32,
							),
							'buckets'   => XFacets_MCP_Envelope::list_of( $bucket, XFacets_Facet_Count_Reader::MAX_BUCKETS ),
							'range'     => array( 'type' => array( 'object', 'null' ) ) + XFacets_MCP_Envelope::object(
								array(
									'min' => array( 'type' => 'number' ),
									'max' => array( 'type' => 'number' ),
								)
							),
							'truncated' => array( 'type' => 'boolean' ),
						)
					),
					XFacets_Facet_Count_Reader::MAX_FACETS
				),
				'truncated'       => array( 'type' => 'boolean' ),
			)
		);
	}

	private static function candidates_schema(): array {
		$count = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$text  = array(
			'type'      => 'string',
			'maxLength' => XFacets_Facet_Candidate_Reader::MAX_LABEL,
		);

		return XFacets_MCP_Envelope::object(
			array(
				'products_in_category' => array(
					'type'    => array( 'integer', 'null' ),
					'minimum' => 0,
				),
				'candidates'           => XFacets_MCP_Envelope::list_of(
					XFacets_MCP_Envelope::object(
						array(
							'taxonomy'                    => array(
								'type'      => 'string',
								'maxLength' => 64,
							),
							'label'                       => $text,
							'configured'                  => array( 'type' => 'boolean' ),
							'facet_slug'                  => array(
								'type'      => array( 'string', 'null' ),
								'maxLength' => 128,
							),
							'products_with_value'         => $count,
							'coverage'                    => array(
								'type'    => 'number',
								'minimum' => 0,
								'maximum' => 1,
							),
							'distinct_values'             => $count,
							'distinct_values_approximate' => array( 'type' => 'boolean' ),
							'top_values'                  => XFacets_MCP_Envelope::list_of(
								XFacets_MCP_Envelope::object(
									array(
										'value' => array(
											'type'      => 'string',
											'maxLength' => XFacets_Facet_Candidate_Reader::MAX_VALUE,
										),
										'label' => $text,
										'count' => $count,
									)
								),
								XFacets_Facet_Candidate_Reader::TOP_VALUES
							),
						)
					),
					XFacets_Facet_Candidate_Reader::MAX_TAXONOMIES
				),
				'truncated'            => array( 'type' => 'boolean' ),
			)
		);
	}

	private static function product_schema(): array {
		$values = XFacets_MCP_Envelope::list_of(
			array(
				'type'      => 'string',
				'maxLength' => XFacets_Indexed_Product_Reader::MAX_VALUE,
			),
			XFacets_Indexed_Product_Reader::MAX_VALUES
		);

		return XFacets_MCP_Envelope::object(
			array(
				'indexed'   => array( 'type' => array( 'boolean', 'null' ) ),
				'facets'    => XFacets_MCP_Envelope::list_of(
					XFacets_MCP_Envelope::object(
						array(
							'slug'             => array(
								'type'      => 'string',
								'maxLength' => 128,
							),
							'wordpress_values' => $values,
							'indexed_values'   => $values,
							'match'            => array( 'type' => 'boolean' ),
						)
					),
					XFacets_Indexed_Product_Reader::MAX_FACETS
				),
				'truncated' => array( 'type' => 'boolean' ),
			)
		);
	}
}

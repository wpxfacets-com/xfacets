<?php
/**
 * The five WordPress-local abilities of the site MCP server.
 *
 * @package XFacets/MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only abilities answered from this site's own database: overview, Filters configuration,
 * category facet order, synonym state and Popular Facets. Only the overview may contact the
 * managed gateway (one cached status request, spent from the per-user budget).
 *
 * Every ability validates its input with `XFacets_Site_Input`, calls one reader and returns the
 * `XFacets_MCP_Envelope`. No callback writes options, tables or analytics.
 */
final class XFacets_MCP_Local_Tools {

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
			'xfacets/get-site-overview'         => self::ability(
				__( 'Get xFacets site overview', 'xfacets' ),
				__( 'Plugin version, filter engine, catalogue languages, managed environment slot and role, sync and stale-index state, and optionally the managed index status (cached for 60 seconds).', 'xfacets' ),
				array(
					'include_gateway' => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => __( 'Also report the managed index status. Default true.', 'xfacets' ),
					),
				),
				array(),
				self::overview_schema(),
				'get_site_overview'
			),
			'xfacets/list-filters'              => self::ability(
				__( 'List xFacets filters', 'xfacets' ),
				__( 'The facets of this site’s Filters in configured order, with labels in the requested language. Configuration only, no values or counts.', 'xfacets' ),
				array( 'language' => $language ),
				array( 'language' ),
				self::filters_schema(),
				'list_filters'
			),
			'xfacets/get-category-filter-order' => self::ability(
				__( 'Get category filter order', 'xfacets' ),
				__( 'The facet order shoppers get in one product category: whether the category can have its own order, the effective order and its source, pins, and facets hidden there because no product has a value for them.', 'xfacets' ),
				array(
					'language'    => $language,
					'category_id' => $category,
				),
				array( 'language', 'category_id' ),
				self::category_order_schema(),
				'get_category_filter_order'
			),
			'xfacets/get-synonym-state'         => self::ability(
				__( 'Get synonym state', 'xfacets' ),
				__( 'Synonym rule counts, revisions and deploy state per language, as recorded by this site. Not verified against Elasticsearch.', 'xfacets' ),
				array( 'language' => $language ),
				array(),
				self::synonyms_schema(),
				'get_synonym_state'
			),
			'xfacets/get-popular-facets'        => self::ability(
				__( 'Get Popular Facets', 'xfacets' ),
				__( 'Aggregated facet usage of one category (or pages without a category) over 7, 30 or 90 days, from this site’s own Popular Facets tables, with the suggested order when there is enough data.', 'xfacets' ),
				array(
					'language'    => $language,
					'category_id' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => 2147483647,
						'default'     => 0,
						'description' => __( 'Product category term ID; 0 or absent for pages without a category.', 'xfacets' ),
					),
					'period_days' => array(
						'type'        => 'integer',
						'enum'        => XFacets_Site_Input::PERIODS,
						'default'     => 30,
						'description' => __( 'Report period in days. Default 30.', 'xfacets' ),
					),
				),
				array( 'language' ),
				self::popular_facets_schema(),
				'get_popular_facets'
			),
		);
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array
	 */
	public static function get_site_overview( $input = null ): array {
		$input    = is_array( $input ) ? $input : array();
		$overview = XFacets_Site_Overview_Reader::read();
		$warnings = array();
		if ( null !== $overview['assignment'] && $overview['assignment']['full_sync_required'] ) {
			$warnings[] = 'full_sync_required';
		}
		if ( $overview['sync']['stale'] ) {
			$warnings[] = 'index_stale';
		}

		$meta                = array(
			'source'    => 'wordpress',
			'warnings'  => $warnings,
			'truncated' => $overview['languages']['truncated'],
		);
		$overview['gateway'] = null;
		if ( false !== ( $input['include_gateway'] ?? true ) ) {
			$status = XFacets_Gateway_Status_Projection::get( null, null, array( 'XFacets_MCP_Rate_Limiter', 'consume' ) );
			$meta   = array(
				'source'      => $status['source'],
				'observed_at' => $status['observed_at'],
				'cache_age_s' => $status['cache_age_s'],
			) + $meta;
			if ( 'gateway' === $status['source'] ) {
				$overview['gateway'] = array_diff_key( $status, array_flip( array( 'source', 'observed_at', 'cache_age_s' ) ) );
				$meta['truncated']   = $meta['truncated'] || $status['languages_truncated'];
			} else {
				$meta['unavailable_reason'] = $status['unavailable_reason'];
				if ( isset( $status['retry_after_s'] ) ) {
					$meta['retry_after_s'] = $status['retry_after_s'];
				}
			}
			if ( 0 < $status['cache_age_s'] ) {
				$meta['warnings'][] = 'status_cached';
			}
		}

		return XFacets_MCP_Envelope::wrap( 'xfacets/get-site-overview', self::TOOL_VERSION, $overview, $meta );
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array|WP_Error
	 */
	public static function list_filters( $input = null ) {
		$language = XFacets_Site_Input::language( (string) ( is_array( $input ) ? ( $input['language'] ?? '' ) : '' ) );
		if ( is_wp_error( $language ) ) {
			return $language;
		}

		$payload = XFacets_Filter_Config_Reader::read( $language );

		return XFacets_MCP_Envelope::wrap(
			'xfacets/list-filters',
			self::TOOL_VERSION,
			$payload,
			array(
				'source'    => 'wordpress',
				'language'  => $language,
				'truncated' => $payload['truncated'],
				'warnings'  => $payload['labels_truncated'] ? array( 'labels_truncated' ) : array(),
			)
		);
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array|WP_Error
	 */
	public static function get_category_filter_order( $input = null ) {
		$input    = is_array( $input ) ? $input : array();
		$language = XFacets_Site_Input::language( (string) ( $input['language'] ?? '' ) );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$category = XFacets_Site_Input::category( (int) ( $input['category_id'] ?? 0 ), $language );
		if ( is_wp_error( $category ) ) {
			return $category;
		}

		$payload = XFacets_Category_Order_Reader::read( $language, $category );

		return XFacets_MCP_Envelope::wrap(
			'xfacets/get-category-filter-order',
			self::TOOL_VERSION,
			$payload,
			array(
				'source'         => 'wordpress',
				'language'       => $language,
				'local_revision' => $payload['version'],
			)
		);
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array|WP_Error
	 */
	public static function get_synonym_state( $input = null ) {
		$input    = is_array( $input ) ? $input : array();
		$language = null;
		if ( isset( $input['language'] ) ) {
			$language = XFacets_Site_Input::language( (string) $input['language'] );
			if ( is_wp_error( $language ) ) {
				return $language;
			}
		}

		$payload = XFacets_Synonym_State_Reader::read( $language );

		return XFacets_MCP_Envelope::wrap(
			'xfacets/get-synonym-state',
			self::TOOL_VERSION,
			$payload,
			array(
				'source'    => 'wordpress',
				'language'  => $language ?? '',
				'truncated' => $payload['truncated'],
				'warnings'  => array( 'local_record_only' ),
			)
		);
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array|WP_Error
	 */
	public static function get_popular_facets( $input = null ) {
		$input    = is_array( $input ) ? $input : array();
		$language = XFacets_Site_Input::language( (string) ( $input['language'] ?? '' ) );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$period = XFacets_Site_Input::period( (int) ( $input['period_days'] ?? 30 ) );
		if ( is_wp_error( $period ) ) {
			return $period;
		}
		$category_id = (int) ( $input['category_id'] ?? 0 );
		if ( XFacets_Facet_Scope::NO_CATEGORY !== $category_id ) {
			$category = XFacets_Site_Input::category( $category_id, $language );
			if ( is_wp_error( $category ) ) {
				return $category;
			}
		}

		$result = XFacets_Facet_Usage_Report_Reader::read( $language, $category_id, $period );
		if ( is_wp_error( $result ) ) {
			return XFacets_Site_Input::error( 'read_failed' );
		}

		$payload = self::project_report( $result, $category_id, $period );

		return XFacets_MCP_Envelope::wrap(
			'xfacets/get-popular-facets',
			self::TOOL_VERSION,
			$payload,
			array(
				'source'    => 'wordpress',
				'language'  => $language,
				'truncated' => $payload['truncated'],
				'warnings'  => 'disabled' === $payload['state'] ? array( 'popular_facets_disabled' ) : array(),
			)
		);
	}

	/**
	 * Aggregates only: facet slugs, labels, counts, rates, positions and the suggested order.
	 */
	private static function project_report( array $result, int $category_id, int $period ): array {
		$payload = array(
			'state'       => (string) $result['state'],
			'period_days' => $period,
			'truncated'   => false,
		);
		if ( 'disabled' === $result['state'] ) {
			return $payload;
		}

		$payload['category'] = array(
			'id'   => $category_id,
			'name' => XFacets_MCP_Envelope::text( (string) ( $result['context']['category'] ?? '' ), 120 ),
		);
		if ( 'ready' !== $result['state'] ) {
			return $payload;
		}

		$slugs = array();
		foreach ( xfacets_get_filter_form( (int) xfacets_get_default_filter_form_id() )->get_facets() as $facet ) {
			$slugs[ (int) $facet->get_id() ] = (string) $facet->get_slug();
		}
		$report = $result['report'];
		$rows   = array();
		foreach ( array_slice( $report['rows'], 0, XFacets_Filter_Config_Reader::MAX_FACETS ) as $row ) {
			$rows[] = array(
				'facet'              => $slugs[ (int) $row['facet_id'] ] ?? '',
				'label'              => XFacets_MCP_Envelope::text( (string) $row['title'], XFacets_Filter_Config_Reader::MAX_LABEL ),
				'used_sessions'      => (int) $row['used_sessions'],
				'eligible_sessions'  => (int) $row['eligible_sessions'],
				'rate_bp'            => null === $row['rate_bp'] ? null : (int) $row['rate_bp'],
				'status'             => (string) $row['status'],
				'partial'            => (bool) $row['partial'],
				'hidden'             => (bool) $row['hidden'],
				'current_position'   => null === $row['current_position'] ? null : (int) $row['current_position'],
				'suggested_position' => null === $row['suggested_position'] ? null : (int) $row['suggested_position'],
			);
		}
		$suggested = is_array( $report['suggested_order'] ) ? array_values( array_filter( array_map( static fn( $id ) => $slugs[ (int) $id ] ?? '', $report['suggested_order'] ) ) ) : null;

		return array(
			'report_state'      => (string) $report['state'],
			'window'            => array(
				'start' => (string) ( $report['window']['start'] ?? '' ),
				'end'   => (string) ( $report['window']['end'] ?? '' ),
			),
			'through'           => null === $report['through'] ? null : (string) $report['through'],
			'coverage'          => $report['coverage'],
			'eligible_sessions' => (int) $report['eligible_sessions'],
			'revisions'         => (int) $report['revisions'],
			'min_sessions'      => (int) $report['min_sessions'],
			'suggest'           => (bool) $report['suggest'],
			'facets'            => $rows,
			'suggested_order'   => null === $suggested ? null : array_slice( $suggested, 0, XFacets_Filter_Config_Reader::MAX_FACETS ),
			'truncated'         => XFacets_Filter_Config_Reader::MAX_FACETS < count( $report['rows'] ),
		) + $payload;
	}

	/**
	 * Arguments common to every xFacets ability.
	 */
	private static function ability( string $label, string $description, array $properties, array $required, array $payload_schema, string $method ): array {
		$input = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $properties,
		);
		if ( array() !== $required ) {
			$input['required'] = $required;
		}

		return array(
			'label'               => $label,
			'description'         => $description,
			'category'            => XFacets_MCP_Server::CATEGORY,
			'input_schema'        => $input,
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

	private static function overview_schema(): array {
		$string = array(
			'type'      => 'string',
			'maxLength' => 64,
		);
		$bool   = array( 'type' => 'boolean' );
		$count  = array(
			'type'    => 'integer',
			'minimum' => 0,
		);

		return XFacets_MCP_Envelope::object(
			array(
				'plugin_version' => $string,
				'engine_mode'    => array(
					'type' => 'string',
					'enum' => array( 'managed', 'wordpress' ),
				),
				'languages'      => XFacets_MCP_Envelope::object(
					array(
						'adapter'   => array(
							'type' => 'string',
							'enum' => array( 'site', 'polylang', 'wpml', 'custom', 'unresolved' ),
						),
						'active'    => XFacets_MCP_Envelope::list_of( $string, XFacets_Site_Overview_Reader::MAX_LANGUAGES ),
						'default'   => $string,
						'truncated' => $bool,
					)
				),
				'assignment'     => array( 'type' => array( 'object', 'null' ) ) + XFacets_MCP_Envelope::object(
					array(
						'slot'               => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 3,
						),
						'role'               => array(
							'type' => 'string',
							'enum' => array( 'main', 'secondary' ),
						),
						'index_mode'         => $string,
						'full_sync_required' => $bool,
					)
				),
				'sync'           => XFacets_MCP_Envelope::object(
					array(
						'last_sync_end_gmt'        => $string,
						'last_sync_remaining_only' => $bool,
						'running'                  => $bool,
						'stale'                    => $bool,
						'stale_since_gmt'          => $string,
						'stale_affected'           => $count,
						'stale_reasons'            => XFacets_MCP_Envelope::list_of(
							array(
								'type' => 'string',
								'enum' => XFacets_Site_Overview_Reader::STALE_REASON_CODES,
							),
							1
						),
					)
				),
				'gateway'        => array( 'type' => array( 'object', 'null' ) ) + XFacets_MCP_Envelope::object(
					array(
						'status'                        => $string,
						'mapping_compatible'            => $bool,
						'write_reconciliation_required' => $bool,
						'products_state'                => $string,
						'document_count'                => $count,
						'languages'                     => XFacets_MCP_Envelope::list_of(
							XFacets_MCP_Envelope::object(
								array(
									'language'       => $string,
									'state'          => $string,
									'document_count' => array(
										'type'    => array( 'integer', 'null' ),
										'minimum' => 0,
									),
								)
							),
							XFacets_Gateway_Status_Projection::MAX_LANGUAGES
						),
						'languages_truncated'           => $bool,
					)
				),
			)
		);
	}

	private static function filters_schema(): array {
		$string = array(
			'type'      => 'string',
			'maxLength' => 128,
		);
		$bool   = array( 'type' => 'boolean' );

		return XFacets_MCP_Envelope::object(
			array(
				'form_id'          => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'form_exists'      => $bool,
				'facets'           => XFacets_MCP_Envelope::list_of(
					XFacets_MCP_Envelope::object(
						array(
							'slug'               => $string,
							'label'              => array(
								'type'      => 'string',
								'maxLength' => XFacets_Filter_Config_Reader::MAX_LABEL,
							),
							'type'               => $string,
							'display_type'       => $string,
							'source'             => $string,
							'source_key'         => $string,
							'show_when'          => $string,
							'order'              => array( 'type' => 'integer' ),
							'visible_term_limit' => array( 'type' => array( 'integer', 'null' ) ),
							'value_layout'       => array(
								'type' => 'string',
								'enum' => array( 'list', 'buttons' ),
							),
							'flags'              => XFacets_MCP_Envelope::object(
								array(
									'see_more'            => $bool,
									'exclude'             => $bool,
									'swatches'            => $bool,
									'include_descendants' => $bool,
									'contextual'          => $bool,
								)
							),
						)
					),
					XFacets_Filter_Config_Reader::MAX_FACETS
				),
				'truncated'        => $bool,
				'labels_truncated' => $bool,
			)
		);
	}

	private static function category_order_schema(): array {
		$slug  = array(
			'type'      => 'string',
			'maxLength' => 128,
		);
		$slugs = XFacets_MCP_Envelope::list_of( $slug, XFacets_Filter_Config_Reader::MAX_FACETS );

		return XFacets_MCP_Envelope::object(
			array(
				'category'     => XFacets_MCP_Envelope::object(
					array(
						'id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'name' => array(
							'type'      => 'string',
							'maxLength' => 120,
						),
					)
				),
				'scoped'       => array( 'type' => 'boolean' ),
				'reason'       => array(
					'type' => 'string',
					'enum' => array( 'scoped', 'unscopable_form', 'unknown_form', 'unknown_category' ),
				),
				'order'        => $slugs,
				'source'       => array(
					'type'      => 'string',
					'maxLength' => 32,
				),
				'mode'         => array(
					'type'      => 'string',
					'maxLength' => 32,
				),
				'version'      => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'pins'         => XFacets_MCP_Envelope::list_of(
					XFacets_MCP_Envelope::object(
						array(
							'facet'    => $slug,
							'position' => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						)
					),
					XFacets_Filter_Config_Reader::MAX_FACETS
				),
				'hidden'       => $slugs,
				'hidden_known' => array( 'type' => 'boolean' ),
			)
		);
	}

	private static function synonyms_schema(): array {
		$count = array(
			'type'    => 'integer',
			'minimum' => 0,
		);

		return XFacets_MCP_Envelope::object(
			array(
				'languages' => XFacets_MCP_Envelope::list_of(
					XFacets_MCP_Envelope::object(
						array(
							'language'                  => array(
								'type'      => 'string',
								'maxLength' => 20,
							),
							'counts'                    => XFacets_MCP_Envelope::object(
								array(
									'all'      => $count,
									'active'   => $count,
									'pending'  => $count,
									'rejected' => $count,
									'disabled' => $count,
								)
							),
							'revision'                  => $count,
							'deployed_revision'         => $count,
							'deployed_at'               => array(
								'type'      => 'string',
								'maxLength' => 32,
							),
							'deploy_state'              => array(
								'type' => 'string',
								'enum' => array( 'live', 'pending', 'failed', 'never' ),
							),
							'verified_in_elasticsearch' => array(
								'type' => 'boolean',
								'enum' => array( false ),
							),
						)
					),
					XFacets_Synonym_State_Reader::MAX_LANGUAGES
				),
				'truncated' => array( 'type' => 'boolean' ),
			)
		);
	}

	private static function popular_facets_schema(): array {
		$count    = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$position = array(
			'type'    => array( 'integer', 'null' ),
			'minimum' => 1,
		);
		$slug     = array(
			'type'      => 'string',
			'maxLength' => 128,
		);
		$date     = array(
			'type'      => 'string',
			'maxLength' => 32,
		);

		return XFacets_MCP_Envelope::object(
			array(
				'state'             => array(
					'type' => 'string',
					'enum' => array( 'disabled', 'form_missing', 'no_facets', 'ready' ),
				),
				'period_days'       => array(
					'type' => 'integer',
					'enum' => XFacets_Site_Input::PERIODS,
				),
				'truncated'         => array( 'type' => 'boolean' ),
				'category'          => XFacets_MCP_Envelope::object(
					array(
						'id'   => $count,
						'name' => array(
							'type'      => 'string',
							'maxLength' => 120,
						),
					)
				),
				'report_state'      => array(
					'type'      => 'string',
					'maxLength' => 32,
				),
				'window'            => XFacets_MCP_Envelope::object(
					array(
						'start' => $date,
						'end'   => $date,
					)
				),
				'through'           => array(
					'type'      => array( 'string', 'null' ),
					'maxLength' => 32,
				),
				'coverage'          => XFacets_MCP_Envelope::object(
					array(
						'complete_days'     => $count,
						'partial_days'      => $count,
						'provisional_today' => array( 'type' => 'boolean' ),
						'missing_days'      => $count,
					)
				),
				'eligible_sessions' => $count,
				'revisions'         => $count,
				'min_sessions'      => $count,
				'suggest'           => array( 'type' => 'boolean' ),
				'facets'            => XFacets_MCP_Envelope::list_of(
					XFacets_MCP_Envelope::object(
						array(
							'facet'              => $slug,
							'label'              => array(
								'type'      => 'string',
								'maxLength' => XFacets_Filter_Config_Reader::MAX_LABEL,
							),
							'used_sessions'      => $count,
							'eligible_sessions'  => $count,
							'rate_bp'            => array(
								'type'    => array( 'integer', 'null' ),
								'minimum' => 0,
							),
							'status'             => array(
								'type'      => 'string',
								'maxLength' => 32,
							),
							'partial'            => array( 'type' => 'boolean' ),
							'hidden'             => array( 'type' => 'boolean' ),
							'current_position'   => $position,
							'suggested_position' => $position,
						)
					),
					XFacets_Filter_Config_Reader::MAX_FACETS
				),
				'suggested_order'   => array(
					'type'     => array( 'array', 'null' ),
					'maxItems' => XFacets_Filter_Config_Reader::MAX_FACETS,
					'items'    => $slug,
				),
			),
			array( 'category', 'report_state', 'window', 'through', 'coverage', 'eligible_sessions', 'revisions', 'min_sessions', 'suggest', 'facets', 'suggested_order' )
		);
	}
}

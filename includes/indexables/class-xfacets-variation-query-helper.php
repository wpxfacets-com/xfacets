<?php
/**
 * Variation-level product attribute and stock matching for managed ES and WordPress fallback.
 *
 * @package XFacets/Indexables
 */

namespace XFacets\Indexables;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Shared rule set for opt-in variation matching (`match_variations`).
 *
 * When enabled, active product attribute inclusions (`pa_*`) and stock constraints (`stock` facet
 * or WooCommerce `woocommerce_hide_out_of_stock_items`) require one visible, purchasable variation
 * to satisfy them together on variable products, while simple products (`children_count = 0`) keep
 * matching on root fields. Wildcard ("Any value" / `*`) variations and non-variation parent
 * attributes are handled consistently on both Elasticsearch (`children.attribute_pairs`) and
 * WordPress SQL (`product_variation` + `wp_postmeta`).
 *
 * @since Unknown
 */
final class XFacets_Variation_Query_Helper {

	/** Key used inside `$req->filter['bool']['must']` so per-facet aggs can rebuild it cleanly. */
	public const FILTER_KEY = '__xfacets_variation_match';

	/** Suffix for the sibling direct-root aggregation paired with a nested variation aggregation. */
	public const DIRECT_AGG_SUFFIX = '__xf_var_direct';

	/** Maximum facet buckets returned by variation-aware aggregations (matches gateway cap). */
	private const MAX_BUCKETS = 1000;

	/**
	 * Whether variation-level attribute/stock matching is active for this request.
	 *
	 * @param XFacets_Cache_Server_Req|object $req Product query request.
	 * @return bool
	 */
	public static function is_enabled( $req ): bool {
		if ( is_object( $req ) && property_exists( $req, 'match_variations' ) && is_bool( $req->match_variations ) ) {
			return $req->match_variations;
		}

		if ( class_exists( '\XFacets_Admin_Settings' ) ) {
			return \XFacets_Admin_Settings::match_variations_enabled();
		}

		return false;
	}

	/**
	 * Whether a facet represents a WooCommerce product attribute (`pa_*`) eligible for variation matching.
	 *
	 * @param XFacets_Facet $facet Facet model.
	 * @return bool
	 */
	public static function is_attribute_facet( XFacets_Facet $facet ): bool {
		if ( XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE !== $facet->get_source() ) {
			return false;
		}
		if ( (int) $facet->get_context_source_facet() > 0 ) {
			return false;
		}

		$tax = $facet->get_source_value();
		return is_string( $tax ) && '' !== self::normalize_taxonomy( $tax );
	}

	/**
	 * Whether a facet is the WooCommerce "In stock" toggle.
	 *
	 * @param XFacets_Facet $facet Facet model.
	 * @return bool
	 */
	public static function is_stock_facet( XFacets_Facet $facet ): bool {
		return XFacets_Enum_Facet_Source::WOOCOMMERCE === $facet->get_source()
			&& XFacets_Enum_Facet_Source_Value::STOCK === $facet->get_source_value();
	}

	/**
	 * Collect active attribute inclusions and stock requirement from the request's facets,
	 * optionally excluding one facet slug (for disjunctive per-facet aggregation scoping).
	 *
	 * @param XFacets_Facet[] $facets       Request facets.
	 * @param string|null     $exclude_slug Facet slug to exclude from active constraints.
	 * @return array{attributes: array<int, array{slug: string, taxonomy: string, values: string[]}>, need_stock: bool}
	 */
	public static function collect_active_state( array $facets, ?string $exclude_slug = null ): array {
		$attributes = array();
		$need_stock = 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' );

		foreach ( $facets as $facet ) {
			if ( ! $facet instanceof XFacets_Facet ) {
				continue;
			}
			$slug = (string) $facet->get_slug();
			if ( null !== $exclude_slug && $slug === $exclude_slug ) {
				continue;
			}
			if ( empty( $facet->selected_values ) ) {
				continue;
			}

			if ( self::is_stock_facet( $facet ) ) {
				$need_stock = true;
				continue;
			}

			if ( ! self::is_attribute_facet( $facet ) ) {
				continue;
			}

			$values = self::normalize_values( $facet->selected_values );
			$tax    = self::normalize_taxonomy( (string) $facet->get_source_value() );
			if ( empty( $values ) || '' === $tax ) {
				continue;
			}

			$attributes[] = array(
				'slug'     => $slug,
				'taxonomy' => $tax,
				'values'   => $values,
			);
		}

		return array(
			'attributes' => $attributes,
			'need_stock' => $need_stock,
		);
	}

	/**
	 * Build the Elasticsearch parent-level `post_filter` clause requiring either a simple product
	 * (`children_count = 0`) or a matching nested child variation.
	 *
	 * Returns null when no product attribute is actively included: stock alone is already enforced
	 * at root level by WooCommerce's aggregate `stock.in_stock`.
	 *
	 * @param array<int, array{slug: string, taxonomy: string, values: string[]}> $attributes Active attribute inclusions.
	 * @param bool                                                                $need_stock Whether variation must be in stock.
	 * @return array|null
	 */
	public static function build_es_product_filter( array $attributes, bool $need_stock ): ?array {
		if ( empty( $attributes ) ) {
			return null;
		}

		return array(
			'bool' => array(
				'should'               => array(
					array(
						'term' => array( 'children_count' => 0 ),
					),
					array(
						'nested' => array(
							'path'  => 'children',
							'query' => self::build_es_child_query( $attributes, $need_stock ),
						),
					),
				),
				'minimum_should_match' => 1,
			),
		);
	}

	/**
	 * Build the Elasticsearch query evaluated on a single nested `children` document.
	 *
	 * @param array<int, array{slug: string, taxonomy: string, values: string[]}> $attributes Active attribute inclusions.
	 * @param bool                                                                $need_stock Whether variation must be in stock.
	 * @param array                                                               $extra_must Additional child-level `must` clauses.
	 * @return array
	 */
	public static function build_es_child_query( array $attributes, bool $need_stock, array $extra_must = array() ): array {
		$must = array(
			array( 'term' => array( 'children.visible' => true ) ),
			array( 'term' => array( 'children.purchasable' => true ) ),
		);

		if ( $need_stock ) {
			$must[] = array( 'term' => array( 'children.stock.in_stock' => true ) );
		}

		foreach ( $attributes as $attr ) {
			$tax   = $attr['taxonomy'];
			$pairs = array();
			foreach ( $attr['values'] as $value ) {
				$pairs[] = $tax . '=' . $value;
			}
			$pairs[] = $tax . '=*';

			// Match a variation carrying one of the selected values (or `*` Any value), OR a
			// variation that does not vary on `$tax` (parent-only attribute already checked at root).
			$must[] = array(
				'bool' => array(
					'should'               => array(
						array(
							'terms' => array( 'children.attribute_pairs' => $pairs ),
						),
						array(
							'bool' => array(
								'must_not' => array(
									array(
										'prefix' => array( 'children.attribute_pairs' => $tax . '=' ),
									),
								),
							),
						),
					),
					'minimum_should_match' => 1,
				),
			);
		}

		foreach ( $extra_must as $clause ) {
			$must[] = $clause;
		}

		return array(
			'bool' => array(
				'must' => $must,
			),
		);
	}

	/**
	 * Build disjoint ES aggregations for a `PRODUCT_ATTRIBUTE` facet when sibling variation
	 * constraints (`other attributes` or `stock`) apply.
	 *
	 * Returns `[ $slug => <nested reverse_nested agg>, $slug . DIRECT_AGG_SUFFIX => <direct root terms agg> ]`,
	 * or null when no sibling variation constraint applies and the normal root `terms` agg suffices.
	 *
	 * @param XFacets_Facet                                                       $facet              Attribute facet being aggregated.
	 * @param array<int, array{slug: string, taxonomy: string, values: string[]}> $sibling_attributes Active attribute inclusions excluding `$facet`.
	 * @param bool                                                                $need_stock         Whether matching variation must be in stock.
	 * @return array<string, array>|null
	 */
	public static function build_es_attribute_aggs( XFacets_Facet $facet, array $sibling_attributes, bool $need_stock ): ?array {
		if ( ! self::is_attribute_facet( $facet ) || ( empty( $sibling_attributes ) && ! $need_stock ) ) {
			return null;
		}

		$slug = (string) $facet->get_slug();
		$tax  = self::normalize_taxonomy( (string) $facet->get_source_value() );
		if ( '' === $tax ) {
			return null;
		}

		// Variable products whose sibling-valid variation accepts any value of `$tax` (either `*`
		// or non-variation parent attribute) resolve their `$tax` terms from root `post_tax`.
		$direct_child_query = self::build_es_child_query(
			$sibling_attributes,
			$need_stock,
			array(
				array(
					'bool' => array(
						'should'               => array(
							array(
								'term' => array( 'children.attribute_pairs' => $tax . '=*' ),
							),
							array(
								'bool' => array(
									'must_not' => array(
										array(
											'prefix' => array( 'children.attribute_pairs' => $tax . '=' ),
										),
									),
								),
							),
						),
						'minimum_should_match' => 1,
					),
				),
			)
		);

		$direct_parent_filter = array(
			'bool' => array(
				'should'               => array(
					array(
						'term' => array( 'children_count' => 0 ),
					),
					array(
						'nested' => array(
							'path'  => 'children',
							'query' => $direct_child_query,
						),
					),
				),
				'minimum_should_match' => 1,
			),
		);

		// Branch 1: simple products + variable products with a wildcard/non-variation matching child.
		$direct_agg = array(
			'filter' => $direct_parent_filter,
			'aggs'   => array(
				'values' => array(
					'terms' => array(
						'field' => 'post_tax.' . $tax . '.slug',
						'size'  => self::MAX_BUCKETS,
					),
				),
			),
		);

		// Branch 2 (strictly disjoint from Branch 1 via `must_not`): variable products whose
		// `$tax` values come exclusively from matching nested child variations.
		$variation_agg = array(
			'filter' => array(
				'bool' => array(
					'must'     => array(
						array(
							'range' => array(
								'children_count' => array( 'gt' => 0 ),
							),
						),
					),
					'must_not' => array(
						$direct_parent_filter,
					),
				),
			),
			'aggs'   => array(
				'children' => array(
					'nested' => array( 'path' => 'children' ),
					'aggs'   => array(
						'matched' => array(
							'filter' => self::build_es_child_query( $sibling_attributes, $need_stock ),
							'aggs'   => array(
								'values' => array(
									'terms' => array(
										'field'   => 'children.attribute_pairs',
										'include' => $tax . '=.*',
										'exclude' => $tax . '=\\*',
										'size'    => self::MAX_BUCKETS,
									),
									'aggs'  => array(
										'parents' => array(
											'reverse_nested' => new \stdClass(),
										),
									),
								),
							),
						),
					),
				),
			),
		);

		return array(
			$slug                          => $variation_agg,
			$slug . self::DIRECT_AGG_SUFFIX => $direct_agg,
		);
	}

	/**
	 * Build a variation-aware Stock facet aggregation when product attributes are actively selected.
	 *
	 * Returns a single `filter` aggregation whose `doc_count` is the exact count of products
	 * carrying an in-stock simple root or an in-stock matching variation.
	 *
	 * @param array<int, array{slug: string, taxonomy: string, values: string[]}> $attributes Active attribute inclusions.
	 * @return array|null
	 */
	public static function build_es_stock_agg( array $attributes ): ?array {
		if ( empty( $attributes ) ) {
			return null;
		}

		return array(
			'filter' => array(
				'bool' => array(
					'should'               => array(
						array(
							'bool' => array(
								'must' => array(
									array( 'term' => array( 'children_count' => 0 ) ),
									array( 'term' => array( 'stock.in_stock' => true ) ),
								),
							),
						),
						array(
							'nested' => array(
								'path'  => 'children',
								'query' => self::build_es_child_query( $attributes, true ),
							),
						),
					),
					'minimum_should_match' => 1,
				),
			),
		);
	}

	/**
	 * Remap variation-aware ES aggregation results inside one aggregation container
	 * (`not_filtered` or per-facet `$slug`) back into standard `buckets: [{key, doc_count}]`.
	 *
	 * @param XFacets_Facet $facet     Facet being remapped.
	 * @param array         $container Aggregation container array (modified in place).
	 * @return void
	 */
	public static function remap_es_container( XFacets_Facet $facet, array &$container ): void {
		$slug = (string) $facet->get_slug();
		if ( ! isset( $container[ $slug ] ) || ! is_array( $container[ $slug ] ) ) {
			return;
		}

		// Stock variation filter agg has `doc_count` without `buckets`.
		if ( self::is_stock_facet( $facet ) && ! isset( $container[ $slug ]['buckets'] ) && isset( $container[ $slug ]['doc_count'] ) ) {
			$doc_count          = (int) $container[ $slug ]['doc_count'];
			$container[ $slug ] = array(
				'buckets' => $doc_count > 0
					? array(
						array(
							'key'       => 1,
							'doc_count' => $doc_count,
						),
					)
					: array(),
			);
			return;
		}

		// Attribute variation agg pair: `$slug` (nested reverse_nested) + `$slug . DIRECT_AGG_SUFFIX`.
		$direct_key = $slug . self::DIRECT_AGG_SUFFIX;
		if ( ! self::is_attribute_facet( $facet ) || ! isset( $container[ $direct_key ] ) ) {
			return;
		}

		$tax    = self::normalize_taxonomy( (string) $facet->get_source_value() );
		$prefix = $tax . '=';
		$counts = array();

		$direct_buckets = $container[ $direct_key ]['values']['buckets'] ?? array();
		foreach ( is_array( $direct_buckets ) ? $direct_buckets : array() as $bucket ) {
			if ( ! is_array( $bucket ) || ! isset( $bucket['key'] ) ) {
				continue;
			}
			$key   = (string) $bucket['key'];
			$count = (int) ( $bucket['doc_count'] ?? 0 );
			if ( '' !== $key && $count > 0 ) {
				$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + $count;
			}
		}

		$nested_buckets = $container[ $slug ]['children']['matched']['values']['buckets'] ?? array();
		foreach ( is_array( $nested_buckets ) ? $nested_buckets : array() as $bucket ) {
			if ( ! is_array( $bucket ) || ! isset( $bucket['key'] ) ) {
				continue;
			}
			$raw_key = (string) $bucket['key'];
			if ( ! str_starts_with( $raw_key, $prefix ) ) {
				continue;
			}
			$val_slug = substr( $raw_key, strlen( $prefix ) );
			if ( '' === $val_slug || '*' === $val_slug ) {
				continue;
			}
			$count = (int) ( $bucket['parents']['doc_count'] ?? 0 );
			if ( $count > 0 ) {
				$counts[ $val_slug ] = ( $counts[ $val_slug ] ?? 0 ) + $count;
			}
		}

		unset( $container[ $direct_key ] );
		$container[ $slug ] = array(
			'buckets' => self::counts_to_sorted_buckets( $counts ),
		);
	}

	/**
	 * Build the WordPress SQL `AND (...)` clause enforcing variation-level attribute/stock matching.
	 *
	 * Mirrors `build_es_product_filter()` identically: products with no published variation pass via
	 * root filters; variable products require one published variation satisfying all active attribute
	 * inclusions (allowing empty-string wildcard or missing non-variation meta) and stock status.
	 *
	 * @param array<int, array{slug: string, taxonomy: string, values: string[]}> $attributes Active attribute inclusions.
	 * @param bool                                                                $need_stock Whether matching variation must be in stock.
	 * @return string SQL fragment beginning with ` AND `, or empty string when not applicable.
	 */
	public static function build_wp_product_where( array $attributes, bool $need_stock ): string {
		global $wpdb;

		if ( empty( $attributes ) ) {
			return '';
		}

		$child_conds = self::build_wp_child_conditions( $attributes, $need_stock, 'xfv' );

		return " AND ( NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} xfv_any WHERE xfv_any.post_parent = p.ID AND xfv_any.post_type = 'product_variation' AND xfv_any.post_status = 'publish' )"
			. " OR EXISTS ( SELECT 1 FROM {$wpdb->posts} xfv WHERE xfv.post_parent = p.ID AND {$child_conds} ) )";
	}

	/**
	 * Build SQL predicates evaluated on a single `product_variation` row (`$var_alias`).
	 *
	 * @param array<int, array{slug: string, taxonomy: string, values: string[]}> $attributes Active attribute inclusions.
	 * @param bool                                                                $need_stock Whether variation must be in stock.
	 * @param string                                                              $var_alias  Code-owned alphanumeric table alias.
	 * @return string
	 */
	public static function build_wp_child_conditions( array $attributes, bool $need_stock, string $var_alias = 'xfv' ): string {
		global $wpdb;

		$clauses = array(
			"{$var_alias}.post_type = 'product_variation'",
			"{$var_alias}.post_status = 'publish'",
		);

		if ( $need_stock ) {
			$clauses[] = $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $var_alias is a code-owned alphanumeric alias.
				"NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} {$var_alias}_st WHERE {$var_alias}_st.post_id = {$var_alias}.ID AND {$var_alias}_st.meta_key = '_stock_status' AND {$var_alias}_st.meta_value = %s )",
				'outofstock'
			);
		}

		$idx = 0;
		foreach ( $attributes as $attr ) {
			$meta_key     = 'attribute_' . $attr['taxonomy'];
			$a_match      = $var_alias . '_a' . $idx;
			$a_any        = $var_alias . '_e' . $idx;
			$placeholders = implode( ', ', array_fill( 0, count( $attr['values'] ), '%s' ) );

			$clauses[] = '( '
				. $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Code-owned alias; dynamic %s placeholders match values.
					"EXISTS ( SELECT 1 FROM {$wpdb->postmeta} {$a_match} WHERE {$a_match}.post_id = {$var_alias}.ID AND {$a_match}.meta_key = %s AND ( BINARY {$a_match}.meta_value IN ( {$placeholders} ) OR {$a_match}.meta_value = '' ) )",
					array_merge( array( $meta_key ), $attr['values'] )
				)
				. ' OR '
				. $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-owned alias.
					"NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} {$a_any} WHERE {$a_any}.post_id = {$var_alias}.ID AND {$a_any}.meta_key = %s )",
					$meta_key
				)
				. ' )';
			++$idx;
		}

		return implode( ' AND ', $clauses );
	}

	/**
	 * Compute variation-aware aggregation buckets for one `PRODUCT_ATTRIBUTE` facet in WordPress SQL.
	 *
	 * Splits `$post_ids` into two disjoint sets (direct root vs variation-driven), counts each
	 * without double-counting parent products, and merges them in canonical bucket order.
	 *
	 * @param string                                                              $taxonomy           Attribute taxonomy (`pa_*`).
	 * @param array<int, mixed>                                                   $post_ids           Matched parent product IDs under sibling filters.
	 * @param array<int, array{slug: string, taxonomy: string, values: string[]}> $sibling_attributes Active attribute inclusions excluding this facet.
	 * @param bool                                                                $need_stock         Whether matching variation must be in stock.
	 * @return array<int, array{key: string, doc_count: int}>
	 */
	public static function get_wp_attribute_buckets( string $taxonomy, array $post_ids, array $sibling_attributes, bool $need_stock ): array {
		global $wpdb;

		$taxonomy = self::normalize_taxonomy( $taxonomy );
		$post_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
		if ( '' === $taxonomy || empty( $post_ids ) ) {
			return array();
		}

		$id_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
		$meta_key        = 'attribute_' . $taxonomy;
		$child_conds     = self::build_wp_child_conditions( $sibling_attributes, $need_stock, 'xfvd' );

		// Branch 1 parents: simple products OR variable products that have a sibling-valid variation
		// accepting any value of `$taxonomy` (empty string wildcard or missing attribute meta).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic %d placeholders match $post_ids plus two %s meta keys; $child_conds is pre-prepared.
		$direct_sql = $wpdb->prepare(
			"SELECT p.ID AS id FROM {$wpdb->posts} p WHERE p.ID IN ( {$id_placeholders} )"
			. " AND ( NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} xfv_any WHERE xfv_any.post_parent = p.ID AND xfv_any.post_type = 'product_variation' AND xfv_any.post_status = 'publish' )"
			. " OR EXISTS ( SELECT 1 FROM {$wpdb->posts} xfvd WHERE xfvd.post_parent = p.ID AND {$child_conds}"
			. " AND ( NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} xfvd_k WHERE xfvd_k.post_id = xfvd.ID AND xfvd_k.meta_key = %s )"
			. " OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} xfvd_w WHERE xfvd_w.post_id = xfvd.ID AND xfvd_w.meta_key = %s AND xfvd_w.meta_value = '' ) ) ) )",
			array_merge( $post_ids, array( $meta_key, $meta_key ) )
		);
		// phpcs:enable
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Pre-prepared dynamic variation bucket split query.
		$direct_rows = $wpdb->get_results( $direct_sql );
		$direct_ids  = array_values( array_unique( array_filter( array_map( 'absint', is_array( $direct_rows ) ? wp_list_pluck( $direct_rows, 'id' ) : array() ) ) ) );

		$var_only_ids = array_values( array_diff( $post_ids, $direct_ids ) );
		$counts       = array();

		if ( ! empty( $direct_ids ) ) {
			$d_placeholders = implode( ', ', array_fill( 0, count( $direct_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic %d placeholders match $direct_ids plus %s taxonomy.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.slug AS slug, COUNT( DISTINCT tr.object_id ) AS doc_count FROM {$wpdb->term_relationships} tr"
					. " INNER JOIN {$wpdb->term_taxonomy} tt ON ( tr.term_taxonomy_id = tt.term_taxonomy_id )"
					. " INNER JOIN {$wpdb->terms} t ON ( tt.term_id = t.term_id )"
					. " WHERE tt.taxonomy = %s AND tr.object_id IN ( {$d_placeholders} )"
					. ' GROUP BY t.slug',
					array_merge( array( $taxonomy ), $direct_ids )
				)
			);
			// phpcs:enable
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$slug_val = (string) $row->slug;
				$cnt      = (int) $row->doc_count;
				if ( '' !== $slug_val && $cnt > 0 ) {
					$counts[ $slug_val ] = ( $counts[ $slug_val ] ?? 0 ) + $cnt;
				}
			}
		}

		if ( ! empty( $var_only_ids ) ) {
			$v_placeholders = implode( ', ', array_fill( 0, count( $var_only_ids ), '%d' ) );
			$var_conds      = self::build_wp_child_conditions( $sibling_attributes, $need_stock, 'xfvb' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic %d placeholders match $var_only_ids plus %s meta key; $var_conds is pre-prepared.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT MIN( xfv_attr.meta_value ) AS slug, COUNT( DISTINCT xfvb.post_parent ) AS doc_count FROM {$wpdb->posts} xfvb"
					. " INNER JOIN {$wpdb->postmeta} xfv_attr ON ( xfv_attr.post_id = xfvb.ID AND xfv_attr.meta_key = %s AND xfv_attr.meta_value != '' )"
					. " WHERE xfvb.post_parent IN ( {$v_placeholders} ) AND {$var_conds}"
					. ' GROUP BY BINARY xfv_attr.meta_value',
					array_merge( array( $meta_key ), $var_only_ids )
				)
			);
			// phpcs:enable
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$slug_val = (string) $row->slug;
				$cnt      = (int) $row->doc_count;
				if ( '' !== $slug_val && '*' !== $slug_val && $cnt > 0 ) {
					$counts[ $slug_val ] = ( $counts[ $slug_val ] ?? 0 ) + $cnt;
				}
			}
		}

		return self::counts_to_sorted_buckets( $counts );
	}

	/**
	 * Compute the variation-aware Stock facet bucket (`In stock`) in WordPress SQL when product
	 * attributes are actively selected.
	 *
	 * @param array<int, mixed>                                                   $post_ids   Matched parent product IDs under active non-stock filters.
	 * @param array<int, array{slug: string, taxonomy: string, values: string[]}> $attributes Active attribute inclusions.
	 * @return array<int, array{key: int, doc_count: int}>
	 */
	public static function get_wp_stock_buckets( array $post_ids, array $attributes ): array {
		global $wpdb;

		$post_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
		if ( empty( $post_ids ) || empty( $attributes ) ) {
			return array();
		}

		$id_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
		$child_conds     = self::build_wp_child_conditions( $attributes, true, 'xfvs' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic %d placeholders match $post_ids plus %s stock value; $child_conds is pre-prepared.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT p.ID ) FROM {$wpdb->posts} p WHERE p.ID IN ( {$id_placeholders} )"
				. " AND ( ( NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} xfv_any WHERE xfv_any.post_parent = p.ID AND xfv_any.post_type = 'product_variation' AND xfv_any.post_status = 'publish' )"
				. " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} xf_root_st WHERE xf_root_st.post_id = p.ID AND xf_root_st.meta_key = '_stock_status' AND xf_root_st.meta_value = %s ) )"
				. " OR EXISTS ( SELECT 1 FROM {$wpdb->posts} xfvs WHERE xfvs.post_parent = p.ID AND {$child_conds} ) )",
				array_merge( $post_ids, array( 'outofstock' ) )
			)
		);
		// phpcs:enable

		return $count > 0
			? array(
				array(
					'key'       => 1,
					'doc_count' => $count,
				),
			)
			: array();
	}

	/**
	 * Sanitize a product attribute taxonomy name into a strict identifier matching `prepare_children()`.
	 *
	 * @param string $taxonomy Raw taxonomy name.
	 * @return string
	 */
	private static function normalize_taxonomy( string $taxonomy ): string {
		$normalized = strtolower( trim( $taxonomy ) );
		return 1 === preg_match( '/^[a-z0-9_-]+$/', $normalized ) ? $normalized : '';
	}

	/**
	 * Filter selected facet values while preserving literal `'0'`.
	 *
	 * @param array<int|string, mixed> $values Selected values.
	 * @return string[]
	 */
	private static function normalize_values( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$str = (string) $value;
			if ( '' !== $str ) {
				$out[ $str ] = $str;
			}
		}

		return array_values( $out );
	}

	/**
	 * Convert a `slug => count` map into sorted, bounded ES/WP aggregation buckets.
	 *
	 * @param array<string, int> $counts Distinct parent counts per slug.
	 * @return array<int, array{key: string, doc_count: int}>
	 */
	private static function counts_to_sorted_buckets( array $counts ): array {
		$buckets = array();
		foreach ( $counts as $slug => $count ) {
			if ( $count > 0 ) {
				$buckets[] = array(
					'key'       => (string) $slug,
					'doc_count' => (int) $count,
				);
			}
		}

		usort(
			$buckets,
			static fn( $a, $b ) => ( $b['doc_count'] <=> $a['doc_count'] ) ?: strcmp( $a['key'], $b['key'] )
		);

		return array_slice( $buckets, 0, self::MAX_BUCKETS );
	}
}

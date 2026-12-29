<?php
/**
 * Range facet query builder.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Handles META_FIELD facets with type=range (e.g. price, numeric meta).
 * Also handles WOOCOMMERCE + PRICE via the same range logic.
 *
 * @since 1.0.0
 */
class XFacets_Range_Facet_Builder extends XFacets_Abstract_Facet_Builder {

	public function supports( XFacets_Facet $facet ): bool {
		return $facet->get_type() === XFacets_Enum_Facet_Type::RANGE
			&& in_array(
				$facet->get_source(),
				array(
					XFacets_Enum_Facet_Source::META_FIELD,
					XFacets_Enum_Facet_Source::WOOCOMMERCE,
				)
			);
	}

	public function build_es_filter( XFacets_Facet $facet ): array {
		$key = $facet->get_source_value();
		return array(
			'range' => array(
				// `.double` so decimal prices/values are not truncated (19.99 stays 19.99).
				'meta.' . $key . '.double' => array(
					'gte' => $facet->selected_values[0],
					'lte' => $facet->selected_values[1],
				),
			),
		);
	}

	/** Range facets are not excluded — return empty (no must_not needed). */
	public function build_es_filter_excluded( XFacets_Facet $facet ): array {
		return array();
	}

	/** Range facets are not excluded on the fallback either. */
	public function build_wp_filter_excluded( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		return new XFacets_WP_Facet_Query();
	}

	public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array {
		global $wpdb;
		$post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
		if ( empty( $post_ids ) ) {
			return array();
		}
		$key          = $facet->get_source_value();
		$placeholders = $this->sql_placeholders( $post_ids, '%d' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic per-request min/max range aggregation on filtered product IDs.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic %d placeholders match $post_ids.
				"SELECT MIN(CAST(meta_value AS DECIMAL(10,4))) AS min_val, MAX(CAST(meta_value AS DECIMAL(10,4))) AS max_val FROM {$wpdb->postmeta} WHERE post_id IN ( {$placeholders} ) AND meta_key = %s",
				array_merge( $post_ids, array( $key ) )
			)
		);
		if ( ! $row || $row->min_val === null ) {
			return array();
		}
		return array(
			array(
				'key'       => (float) $row->min_val,
				'doc_count' => 1,
			),
			array(
				'key'       => (float) $row->max_val,
				'doc_count' => 1,
			),
		);
	}

	public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		global $wpdb;
		$q     = new XFacets_WP_Facet_Query();
		$key   = $facet->get_source_value();
		$slug  = $facet->get_slug();
		$alias = 'p_meta_' . $this->sql_identifier( $key );

		// A single correlated EXISTS avoids self-joining wp_postmeta twice (which multiplied
		// multi-valued keys such as variable-product `_price`) and matches Elasticsearch range
		// semantics by requiring one meta row to fall inside both bounds.
		$q->where[ $slug ] = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Alias is sanitized by sql_identifier().
			" AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} {$alias} WHERE {$alias}.post_id = p.ID AND {$alias}.meta_key = %s AND CAST( {$alias}.meta_value AS DECIMAL(10,4) ) >= %f AND CAST( {$alias}.meta_value AS DECIMAL(10,4) ) <= %f )",
			$key,
			$facet->selected_values[0],
			$facet->selected_values[1]
		);
		return $q;
	}
}

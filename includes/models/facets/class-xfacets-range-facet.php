<?php
/**
 * Range facet (e.g. price slider).
 *
 * @package XFacets/Models/Facets
 */

namespace XFacets\Models\Facets;

use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

defined( 'ABSPATH' ) || exit;

/**
 * A numeric range facet, rendered as a min/max slider (e.g. price).
 * `$values` holds the `[min, max]` bounds derived from the aggregation, not a list of terms.
 *
 * @since 1.0.0
 */
class XFacets_Range_Facet extends XFacets_Facet {
	public $type = 'range';

	/**
	 * A range selection is exactly two numeric bounds in request order, so any other shape leaves
	 * this facet unselected instead of reaching the builders.
	 *
	 * The range builders read `[0]` and `[1]` directly. A single value, a longer list, a sparse or
	 * associative array, or a non-numeric bound would raise a PHP diagnostic and emit a partial
	 * range clause. Sparse and associative shapes are rejected rather than reindexed because which
	 * member is the lower bound would have to be guessed. A reversed pair is kept as written: it
	 * matches nothing, which is a narrower result rather than an accidentally unfiltered one.
	 *
	 * @param string|int|float|array $facet_selected_value Raw value from `$_REQUEST` or a query var.
	 *
	 * @return array
	 */
	protected function parse_request_facet_value_to_array( $facet_selected_value ) {
		// Validate the original shape before the shared parser removes empty selections and
		// reindexes them. Reindexing cannot establish which sparse member was the lower bound.
		if ( is_array( $facet_selected_value ) && array_keys( $facet_selected_value ) !== array( 0, 1 ) ) {
			return array();
		}

		$values = parent::parse_request_facet_value_to_array( $facet_selected_value );

		if ( 2 !== count( $values ) || array_keys( $values ) !== array( 0, 1 ) ) {
			return array();
		}

		foreach ( $values as $bound ) {
			if ( ! is_numeric( $bound ) ) {
				return array();
			}
		}

		return $values;
	}

	/**
	 * Derive the `[min, max]` bounds for this facet from the Elasticsearch aggregation buckets.
	 * Defaults to `[0, 0]` when there is no data (e.g. no matching products).
	 *
	 * @param XFacets_Cache_Server_Res $server_result
	 *
	 * @return void
	 */
	public function set_facet_items( $server_result ) {
		$this->values = array( 0, 0 );
		$slug         = $this->get_slug();
		$aggs         = $server_result->aggregations;
		$buckets      = $aggs[ $slug ][ $slug ]['buckets'] ?? $aggs['not_filtered'][ $slug ]['buckets'] ?? array();
		// Numeric bounds must remain values: PHP truncates float keys in a term-count map.
		$values = array_map( static fn( $value ) => +$value, array_column( $buckets, 'key' ) );

		if ( ! empty( $values ) ) {
			$this->values = array( min( $values ), max( $values ) );
		}
	}
}

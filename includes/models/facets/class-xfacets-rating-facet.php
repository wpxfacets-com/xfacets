<?php
/**
 * Product rating facet.
 *
 * @package XFacets/Models/Facets
 */

namespace XFacets\Models\Facets;

use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

defined( 'ABSPATH' ) || exit;

/**
 * Renders as a refinement list of the 5 fixed star-rating buckets (1 to 5 stars),
 * each with the count of matching products, highest rating first.
 *
 * @since 1.0.0
 */
class XFacets_Rating_Facet extends XFacets_Refinement_List_Facet {
	public $type = 'refinement-list';

	/**
	 * Build the 5 star-rating values (5 down to 1) with their counts from the
	 * `rated-1` .. `rated-5` aggregation buckets.
	 *
	 * @param XFacets_Cache_Server_Res $server_result
	 *
	 * @return void
	 */
	public function set_facet_items( $server_result ) {

		$aggs = xfacets_map_cache_server_aggs_to_facet_counts( $this->get_slug(), $server_result->aggregations );

		$this->values = array();

		// @todo: if the product is a variable product (it will have multiple indexes), each variation will have the review rating
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->values[] = array(
				'slug'  => $i,
				'label' => $i . ' ' . __( 'star(s)', 'xfacets' ),
				'count' => ! empty( $aggs ) && isset( $aggs[ 'rated-' . $i ] ) ? $aggs[ 'rated-' . $i ] : 0,
			);
		}
		$this->values = array_reverse( $this->values );
	}
}

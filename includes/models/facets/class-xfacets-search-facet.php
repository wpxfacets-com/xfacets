<?php
/**
 * Free-text search facet.
 *
 * @package XFacets/Models/Facets
 */

namespace XFacets\Models\Facets;

use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

defined( 'ABSPATH' ) || exit;

/**
 * The free-text search box facet. It has no selectable term values — matching
 * is handled entirely by the search query itself, not by an aggregation.
 *
 * @since 1.0.0
 */
class XFacets_Search_Facet extends XFacets_Facet {
	public $type = 'search';

	/**
	 * No-op: a search facet has no term values to derive from the aggregation response.
	 *
	 * @param XFacets_Cache_Server_Res $server_result
	 *
	 * @return void
	 */
	public function set_facet_items( $server_result ) {
		$this->values = array();
	}
}

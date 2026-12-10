<?php
/**
 * Query builder (read-side) contract.
 *
 * @package XFacets/Indexables
 */

namespace XFacets\Indexables;

defined( 'ABSPATH' ) || exit;

/**
 * Contract for the read side of an indexable: turning a `XFacets_Cache_Server_Req` into an
 * Elasticsearch query and running it. Implemented by `XFacets_Product_Query_Builder`;
 * instantiate via `xfacets_factory_create_query_builder()`.
 *
 * @since 1.0.0
 */
interface XFacets_Abstract_Query_Builder {
	/**
	 * Add each facet's ES filter/aggregation to the request (`$req->filter`/`$req->aggs`),
	 * based on its selected values.
	 *
	 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Req $req
	 *
	 * @return \XFacets\Models\CacheServers\XFacets_Cache_Server_Req
	 */
	public function map_facets_to_server_req( &$req );

	/**
	 * Add the ES aggregation definitions needed to compute facet term counts to `$req->aggs`.
	 *
	 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Req $req
	 *
	 * @return \XFacets\Models\CacheServers\XFacets_Cache_Server_Req
	 */
	public function map_aggs_for_server( &$req );

	/**
	 * Run the built request against Elasticsearch.
	 *
	 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Req $req
	 * @param string|null                                           $diagnostic_id Correlation id
	 *        from `XFacets_Search_Diagnostics::new_id()`. Optional: a call site that does not
	 *        pass one produces no diagnostics rather than silently attaching to another search.
	 *
	 * @return \XFacets\Models\CacheServers\XFacets_Cache_Server_Res
	 */
	public function query( $req, $diagnostic_id = null );
}

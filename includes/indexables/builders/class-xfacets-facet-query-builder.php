<?php
/**
 * Per-facet-type query builder contract.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Contract for turning a single facet's selected values into filters/aggregations, for both
 * the Elasticsearch query path and the `XFacets_WP_Query` SQL fallback path. One implementation
 * per facet source/type (taxonomy, product attribute, rating, range, …), resolved at runtime
 * via `XFacets_Facet_Builder_Registry::resolve()`. Most builders extend
 * `XFacets_Abstract_Facet_Builder` rather than implementing this directly.
 *
 * @since 1.0.0
 */
interface XFacets_Facet_Query_Builder {

	/**
	 * Whether this builder handles the given facet (based on its source/source_value/type).
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return bool
	 */
	public function supports( XFacets_Facet $facet ): bool;

	/**
	 * Returns the ES post_filter clause for selected values.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return array
	 */
	public function build_es_filter( XFacets_Facet $facet ): array;

	/**
	 * Returns the ES post_filter clause for excluded values (placed in must_not by caller).
	 * The fallback counterpart is `XFacets_Facet_WP_Exclusion_Builder::build_wp_filter_excluded()`.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return array
	 */
	public function build_es_filter_excluded( XFacets_Facet $facet ): array;

	/**
	 * Returns the ES field path for this facet's terms aggregation, or null if no agg applies.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return string|null
	 */
	public function get_es_agg_field( XFacets_Facet $facet ): ?string;

	/**
	 * Returns SQL fragments for WP Query fallback filter.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return XFacets_WP_Facet_Query
	 */
	public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query;

	/**
	 * Returns WP Query agg buckets [['key'=>..., 'doc_count'=>...], ...], or [] if not applicable.
	 *
	 * @param XFacets_Facet $facet
	 * @param array         $post_ids Post IDs matching the query, minus this facet's own filter.
	 *
	 * @return array
	 */
	public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array;
}

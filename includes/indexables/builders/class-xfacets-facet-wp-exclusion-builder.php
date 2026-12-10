<?php
/**
 * WordPress fallback exclusion contract for facet query builders.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * The `XFacets_WP_Query` counterpart of `XFacets_Facet_Query_Builder::build_es_filter_excluded()`.
 *
 * Kept separate from `XFacets_Facet_Query_Builder` so a custom builder registered through
 * `XFacets_Facet_Builder_Registry::register()` that implements only that interface keeps loading.
 * Every built-in builder implements it through `XFacets_Abstract_Facet_Builder`. For a builder
 * without it, the fallback cannot know which products the managed exclusion removes, so it
 * removes every product instead of silently ignoring the exclusion (see `XFacets_WP_Query`).
 *
 * @since 0.1.15
 */
interface XFacets_Facet_WP_Exclusion_Builder {

	/**
	 * Returns SQL fragments matching the products that carry any of the facet's excluded values,
	 * built like `build_wp_filter()` builds an inclusion.
	 *
	 * The caller removes every matching product as a whole (`p.ID NOT IN ( … )`), so a product
	 * carrying an excluded value is removed even when another of its rows carries a permitted
	 * one — the same product-level meaning as the managed `must_not` clause. An empty query means
	 * the facet has no exclusion semantics, mirroring an empty `build_es_filter_excluded()`.
	 *
	 * @param XFacets_Facet $facet Facet with `selected_values_excluded`.
	 *
	 * @return XFacets_WP_Facet_Query
	 */
	public function build_wp_filter_excluded( XFacets_Facet $facet ): XFacets_WP_Facet_Query;
}

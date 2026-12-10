<?php
/**
 * Search facet query builder.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Search facets modify req->query (multi_match), not post_filter.
 * ES filter/agg methods are intentionally no-ops — the indexable handles
 * search separately via map_facet_to_search_req().
 *
 * For WP Query the full-text search is also handled in XFacets_WP_Query directly.
 *
 * @since 1.0.0
 */
class XFacets_Search_Facet_Builder extends XFacets_Abstract_Facet_Builder {

	public function supports( XFacets_Facet $facet ): bool {
		return $facet->get_type() === XFacets_Enum_Facet_Type::SEARCH;
	}

	public function build_es_filter( XFacets_Facet $facet ): array {
		return array();
	}

	public function build_es_filter_excluded( XFacets_Facet $facet ): array {
		return array();
	}

	/** Search exclusion has no defined contract (XFT-132); the fallback adds none either. */
	public function build_wp_filter_excluded( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		return new XFacets_WP_Facet_Query();
	}

	public function get_es_agg_field( XFacets_Facet $facet ): ?string {
		return null;
	}

	public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		return new XFacets_WP_Facet_Query();
	}
}

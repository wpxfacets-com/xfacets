<?php
/**
 * Facet behavioral type enum.
 *
 * @package XFacets/Enums
 */

namespace XFacets\Enums;

defined( 'ABSPATH' ) || exit;

/**
 * How a facet behaves/filters, independent of its display: a multi-select checkbox/radio
 * list, a numeric min/max range, or free-text search. Derived from the admin-facing
 * `display_type` via `xfacets_map_display_type_to_ui_facet_type()`.
 */
class XFacets_Enum_Facet_Type extends XFacets_Abstract_SPLEnum {
	const REFINEMENT_LIST = 'refinement_list';
	const RANGE           = 'range';
	const SEARCH          = 'search';
}

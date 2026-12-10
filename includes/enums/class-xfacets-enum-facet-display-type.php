<?php
/**
 * Facet display type enum.
 *
 * @package XFacets/Enums
 */

namespace XFacets\Enums;

defined( 'ABSPATH' ) || exit;

/**
 * The admin-facing "Display type" a facet is configured with (drives the UI widget rendered
 * on the frontend, and — via `xfacets_map_display_type_to_ui_facet_type()` — its behavioral
 * `XFacets_Enum_Facet_Type`).
 */
class XFacets_Enum_Facet_Display_Type extends XFacets_Abstract_SPLEnum {
	const SLIDER       = 'slider';
	const CHECKBOX     = 'checkbox';
	const RADIO        = 'radio';
	const SINGLE_RANGE = 'single_range';
	const SEARCH       = 'search';
	const RATING       = 'rating';
}

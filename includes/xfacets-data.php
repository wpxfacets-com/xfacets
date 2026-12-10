<?php
/**
 * Admin dropdown option lists.
 *
 * @package XFacets
 */

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Models\XFacets_Item;

defined( 'ABSPATH' ) || exit;

/**
 * Get the facet source options for the "Source" dropdown in the filter form editor.
 *
 * @return XFacets_Item[]
 */
function xfacets_get_facet_sources_list() {
	return array(
		new Xfacets_Item( XFacets_Enum_Facet_Source::SEARCH_FIELDS, __( 'Search Fields', 'xfacets' ) ),
		new Xfacets_Item( XFacets_Enum_Facet_Source::TAXONOMY, __( 'Taxonomy', 'xfacets' ) ),
		new Xfacets_Item( XFacets_Enum_Facet_Source::META_FIELD, __( 'Post Meta Keys', 'xfacets' ) ),
		// new Xfacets_Item( XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION, __( 'Item specifications', 'xfacets' ) ),
					new Xfacets_Item( XFacets_Enum_Facet_Source::WOOCOMMERCE, __( 'WooCommerce', 'xfacets' ) ),
		new Xfacets_Item( XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, __( 'Product attributes', 'xfacets' ) ),
	);
}

/**
 * Get the source value options for the WooCommerce source in the filter form editor.
 *
 * @return XFacets_Item[]
 */
function xfacets_get_facet_source_value_woocommerce_meta() {
	return array(
		new Xfacets_Item( XFacets_Enum_Facet_Source_Value::PRICE, __( 'Price', 'xfacets' ) ),
		new Xfacets_Item( XFacets_Enum_Facet_Source_Value::RATING, __( 'Rating', 'xfacets' ) ),
		new Xfacets_Item( XFacets_Enum_Facet_Source_Value::ON_SALE, __( 'On sale', 'xfacets' ) ),
		new Xfacets_Item( XFacets_Enum_Facet_Source_Value::FAVORITES, __( 'Favorites', 'xfacets' ) ),
		new Xfacets_Item( XFacets_Enum_Facet_Source_Value::STOCK, __( 'Stock', 'xfacets' ) ),

	);
}

/**
 * Get the display type options for the "Display type" dropdown in the filter form editor.
 *
 * @return XFacets_Item[]
 */
function xfacets_get_facet_display_type_list() {
	return array(
		// new Xfacets_Item( XFacets_Facet_Type_Enum::REFINEMENT_LIST, __( 'Refinement list', 'xfacets' ) ),
		// new Xfacets_Item( XFacets_Facet_Type_Enum::RANGE, __( 'Range', 'xfacets' ) ),
		// new Xfacets_Item( XFacets_Facet_Type_Enum::SEARCH, __( 'Search text', 'xfacets' ) ),

			new Xfacets_Item( 'slider', __( 'Slider', 'xfacets' ) ),
		new Xfacets_Item( 'checkbox', __( 'Checkbox', 'xfacets' ) ),
		new Xfacets_Item( 'radio', __( 'Radio', 'xfacets' ) ),
		new Xfacets_Item( 'single_range', __( 'Single custom range  (min/max inputs)', 'xfacets' ) ),
		new Xfacets_Item( 'search', __( 'Search field', 'xfacets' ) ),
		new Xfacets_Item( 'rating', __( 'Rating', 'xfacets' ) ),
	);
}

<?php
/**
 * WooCommerce facet source value enum.
 *
 * @package XFacets/Enums
 */

namespace XFacets\Enums;

defined( 'ABSPATH' ) || exit;

/**
 * Valid `source_value`s for a facet whose `source` is `XFacets_Enum_Facet_Source::WOOCOMMERCE`
 * (see `xfacets_get_facet_source_value_woocommerce_meta()` for the admin-facing labels).
 *
 * `PRODUCT_CAT`, `PRODUCT_TAG`, `META_VALUE`, `ARRAY_TITLE_CONTENT`, and `PRODUCT_ATTRIBUTE`
 * below are unused placeholders (never referenced anywhere in the plugin) — three of them
 * share the identical value `'[user_input]'`, which would break `toString()` lookups
 * (`array_search()` only ever resolves the first match) if anything ever did use them.
 */
class XFacets_Enum_Facet_Source_Value extends XFacets_Abstract_SPLEnum {
	const PRICE     = '_price';
	const RATING    = 'rating';
	const ON_SALE   = 'on-sale';
	const FAVORITES = 'favorites';
	const STOCK     = 'stock';


	const PRODUCT_CAT         = 'product_cat';
	const PRODUCT_TAG         = 'product_tag';
	const META_VALUE          = '[user_input]';
	const ARRAY_TITLE_CONTENT = '[user_input]';
	const PRODUCT_ATTRIBUTE   = '[user_input]';
}

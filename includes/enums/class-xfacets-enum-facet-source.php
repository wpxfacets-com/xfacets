<?php
/**
 * Facet source enum.
 *
 * @package XFacets/Enums
 */

namespace XFacets\Enums;

defined( 'ABSPATH' ) || exit;

/**
 * Where a facet's data comes from: the global search Fields configuration, a WP taxonomy,
 * a raw post meta key, the `product_specifications` taxonomy, a WooCommerce-specific value
 * (see `XFacets_Enum_Facet_Source_Value`), or a WooCommerce product attribute.
 *
 * `POST_CONTENT` remains the source identifier for individual WordPress fields inside the
 * global Elastic Server -> Fields configuration. It is not exposed as a facet source.
 */
class XFacets_Enum_Facet_Source extends XFacets_Abstract_SPLEnum {
	const SEARCH_FIELDS         = 'search_fields';
	const TAXONOMY              = 'taxonomy';
	const META_FIELD            = 'meta_field';
	const PRODUCT_SPECIFICATION = 'product_specification';
	const POST_CONTENT          = 'post_content';
	const WOOCOMMERCE           = 'woocommerce';
	const PRODUCT_ATTRIBUTE     = 'product_attribute';
}

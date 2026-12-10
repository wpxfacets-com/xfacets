<?php
/**
 * Facet <-> UI/server mapping helpers.
 *
 * @package XFacets/Mappings
 */

use XFacets\Enums\XFacets_Enum_Facet_Display_Type;
use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Get server aggs for this facet
 * Each facet can have its values from the global aggs (if user doesn't select any value from it),
 * or from the specific aggs
 *
 * @param string $facet_slug
 * @param array  $server_aggs Raw ES/WP_Query aggregations (see `XFacets_Cache_Server_Res::$aggregations`).
 *
 * @return array [ key => count ]
 */
function xfacets_map_cache_server_aggs_to_facet_counts( $facet_slug, $server_aggs ) {
	$aggs   = array();
	$counts = array();
	if ( isset( $server_aggs[ $facet_slug ][ $facet_slug ] ) ) {
		$aggs = $server_aggs[ $facet_slug ][ $facet_slug ];
	} elseif ( isset( $server_aggs['not_filtered'][ $facet_slug ] ) ) {
		$aggs = $server_aggs['not_filtered'][ $facet_slug ];
	}
	if ( ! empty( $aggs ) ) {
		$counts = array();
		foreach ( $aggs['buckets'] as $bucket ) {
			$counts[ $bucket['key'] ] = $bucket['doc_count'];
		}
	}
	return $counts;
}

/**
 * @param XFacets_Facet $facet
 * @param $key
 * @param $count
 *
 * @return array|false
 * [
 *      $slug
 *      $label
 *      $count
 * ]
 */
function xfacets_map_server_term_to_wp( $facet, $key, $count ) {
	if ( in_array( $facet->get_source(), array( XFacets_Enum_Facet_Source::TAXONOMY ) ) ) {
		$row = xfacets_map_tax_facet_to_ui( $facet->get_source_value(), $key, $count );
		// A contextual facet keeps a row for a deleted or unknown selected slug, labelled with the
		// slug, so a filter that can no longer match anything can still be cleared. Other facets
		// keep dropping it, as they always have.
		if ( false === $row && (int) $facet->get_context_source_facet() > 0 && ( is_string( $key ) || is_int( $key ) ) && '' !== (string) $key ) {
			$row = array(
				'slug'  => (string) $key,
				'label' => (string) $key,
				'count' => $count,
			);
		}
		return $row;
	} elseif ( in_array( $facet->get_source(), array( XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE ) ) ) {
		return xfacets_map_tax_facet_to_ui( $facet->get_source_value(), $key, $count );
	} elseif ( in_array( $facet->get_source(), array( XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION ) ) ) {
		return xfacets_map_tax_facet_to_ui( 'product_specifications', $key, $count );
	} else {
		return array(
			'slug'  => $key,
			'label' => $key,
			'count' => $count,
		);
	}
}

/**
 * Map a taxonomy term slug + count to the UI value shape, resolving the term's display name.
 *
 * The row also carries the resolved `term_id`: the exact term whose name labels it. The facet
 * model moves it out of the row before the row is sent anywhere (see
 * `XFacets_Facet::take_term_identity()`), so the storefront shape stays slug/label/count.
 *
 * @param string $tax
 * @param string $slug
 * @param int    $count
 *
 * @return array|false False if the term no longer exists.
 */
function xfacets_map_tax_facet_to_ui( $tax, $slug, $count ) {
	$term = get_term_by( 'slug', $slug, $tax );

	if ( $term ) {
		return array(
			'slug'    => $term->slug,
			'label'   => $term->name,
			'count'   => $count,
			'term_id' => (int) $term->term_id,
		);
	}
	return false;
}

/**
 * Get facet items and URL selected values
 *
 * @param $facet
 *
 * @return array
 */
function xfacets_map_facet_to_ui( $facet ) {
	return array(
		'values'                   => $facet->values,
		'selected_values'          => $facet->selected_values,
		'selected_values_excluded' => $facet->selected_values_excluded,
	);
}

/**
 * Key a list of facets by their UI payload, for both the REST search response and the
 * `xfacets_search_data.initial_facets` object printed after a server-side render.
 *
 * Both producers must agree exactly: the Vue store hydrates from the printed object on first
 * paint and from the REST response on every interaction after it, so a difference between the
 * two shows up as facet counts that change when nothing was clicked.
 *
 * @param XFacets_Facet[] $facets
 *
 * @return array Facet UI payloads keyed by slug.
 */
function xfacets_map_facets_to_ui( $facets ) {
	$ui_facets = array();

	foreach ( $facets as $facet ) {
		$ui_facets[ $facet->get_slug() ] = xfacets_map_facet_to_ui( $facet );
	}

	return $ui_facets;
}

/**
 * Key a list of facets by slug, for the initial Vue app state (`data-state` on `.xfacets-form-app`).
 *
 * @param XFacets_Facet[] $facets
 *
 * @return array XFacets_Facet[] keyed by slug.
 */
function xfacets_map_facets_to_app_state( $facets ) {
	$ui_items = array();
	foreach ( $facets as $facet ) {
		$ui_items[ $facet->get_slug() ] = $facet;
	}

	return $ui_items;
}

/**
 * Map a facet's admin-configured `display_type` (checkbox, radio, slider, …) to its
 * behavioral `XFacets_Enum_Facet_Type` (refinement_list, range, search) — the type used to
 * pick which `XFacets_Facet` subclass/query-builder logic applies.
 *
 * @param string $display_type
 *
 * @return string|null Null for an unrecognized display type.
 */
function xfacets_map_display_type_to_ui_facet_type( $display_type ) {
	switch ( $display_type ) {
		case XFacets_Enum_Facet_Display_Type::CHECKBOX:
		case XFacets_Enum_Facet_Display_Type::RADIO:
		case XFacets_Enum_Facet_Display_Type::RATING:
			return XFacets_Enum_Facet_Type::REFINEMENT_LIST;

		case XFacets_Enum_Facet_Display_Type::SLIDER:
		case XFacets_Enum_Facet_Display_Type::SINGLE_RANGE:
			return XFacets_Enum_Facet_Type::RANGE;

		case XFacets_Enum_Facet_Display_Type::SEARCH:
			return XFacets_Enum_Facet_Type::SEARCH;
	}
	return null;
}

/**
 * @param XFacets_Facet $facet
 *
 * @return string
 */
function xfacets_map_facet_source_value_to_key( $facet ) {
	if ( $facet->get_source() == XFacets_Enum_Facet_Source::WOOCOMMERCE && in_array( $facet->get_source_value(), array( XFacets_Enum_Facet_Source_Value::RATING, XFacets_Enum_Facet_Source_Value::FAVORITES ) ) ) {
		$key = 'product_visibility';
	} else {
		$key = $facet->get_source_value();
	}

	return $key;
}

/**
 * Get the admin-selectable display types allowed for a given facet source (+ source value,
 * for WooCommerce sources). Used by the filter form admin UI to restrict the "Display type"
 * dropdown to combinations that make sense — e.g. post content search can only ever be a
 * search field; price can only be a slider or range; taxonomies/meta fields can only be
 * checkbox/radio.
 *
 * @param string $source
 * @param string $source_value
 *
 * @return array
 */
function xfacets_map_facet_source_to_display_type( $source, $source_value ) {
	$display_types = array();
	switch ( $source ) {
		case XFacets_Enum_Facet_Source::SEARCH_FIELDS:
			$display_types = array( XFacets_Enum_Facet_Display_Type::SEARCH );
			break;
		case XFacets_Enum_Facet_Source::META_FIELD:
			$display_types = array_values( array_diff( XFacets_Enum_Facet_Display_Type::getConstants(), array( XFacets_Enum_Facet_Display_Type::SEARCH ) ) );
			break;
		case XFacets_Enum_Facet_Source::TAXONOMY:
		case XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION:
		case XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE:
			$display_types = array( XFacets_Enum_Facet_Display_Type::CHECKBOX, XFacets_Enum_Facet_Display_Type::RADIO );
			break;
		case XFacets_Enum_Facet_Source::WOOCOMMERCE:
			switch ( $source_value ) {
				case XFacets_Enum_Facet_Source_Value::PRICE:
					$display_types = array( XFacets_Enum_Facet_Display_Type::SLIDER, XFacets_Enum_Facet_Display_Type::SINGLE_RANGE );
					break;
				case XFacets_Enum_Facet_Source_Value::RATING:
					$display_types = array( XFacets_Enum_Facet_Display_Type::RATING, XFacets_Enum_Facet_Display_Type::SINGLE_RANGE );
					break;
				case XFacets_Enum_Facet_Source_Value::ON_SALE:
				case XFacets_Enum_Facet_Source_Value::FAVORITES:
					$display_types = array( XFacets_Enum_Facet_Display_Type::CHECKBOX );
					break;
				case XFacets_Enum_Facet_Source_Value::STOCK:
					$display_types = array( XFacets_Enum_Facet_Display_Type::CHECKBOX, XFacets_Enum_Facet_Display_Type::SINGLE_RANGE );
					break;
			}
			break;
	}
	// $display_types[] =  XFacets_Enum_Facet_Display_Type::SEARCH;
	return $display_types;
}
/**
 * The inverse of `xfacets_map_facet_source_to_display_type()`: given a display type, get the
 * source/source_value combinations that are allowed to use it.
 *
 * @param string $display_type
 *
 * @return array List of `['source' => string[], 'source_value' => array]`.
 */
function xfacets_map_facet_display_type_to_source( $display_type ) {

	switch ( $display_type ) {
		case XFacets_Enum_Facet_Display_Type::SEARCH:
			return array(
				array(
					'source'       => array( XFacets_Enum_Facet_Source::SEARCH_FIELDS ),
					'source_value' => array(),
				),
			);
		case XFacets_Enum_Facet_Display_Type::SLIDER:
		case XFacets_Enum_Facet_Display_Type::SINGLE_RANGE:
			return array(
				array(
					'source'       => array( XFacets_Enum_Facet_Source::WOOCOMMERCE ),
					'source_value' => array( XFacets_Enum_Facet_Source_Value::PRICE, XFacets_Enum_Facet_Source_Value::RATING, XFacets_Enum_Facet_Source_Value::STOCK ),
				),
				array(
					'source'       => array( XFacets_Enum_Facet_Source::META_FIELD ),
					'source_value' => array(),
				),
			);
		case XFacets_Enum_Facet_Display_Type::CHECKBOX:
			return array(
				array(
					'source'       => array( XFacets_Enum_Facet_Source::TAXONOMY, XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION, XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, XFacets_Enum_Facet_Source::META_FIELD ),
					'source_value' => array(),
				),
				array(
					'source'       => array( XFacets_Enum_Facet_Source::WOOCOMMERCE ),
					'source_value' => array( XFacets_Enum_Facet_Source_Value::FAVORITES, XFacets_Enum_Facet_Source_Value::STOCK, XFacets_Enum_Facet_Source_Value::ON_SALE ),
				),
			);
		case XFacets_Enum_Facet_Display_Type::RADIO:
			return array(
				array(
					'source'       => array( XFacets_Enum_Facet_Source::TAXONOMY, XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION, XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, XFacets_Enum_Facet_Source::META_FIELD ),
					'source_value' => array(),
				),
			);
		case XFacets_Enum_Facet_Display_Type::RATING:
			return array(
				array(
					'source'       => array( XFacets_Enum_Facet_Source::WOOCOMMERCE ),
					'source_value' => XFacets_Enum_Facet_Source_Value::RATING,
				),
				array(
					'source'       => array( XFacets_Enum_Facet_Source::META_FIELD ),
					'source_value' => array(),
				),
			);
		default:
			return array();
	}
}

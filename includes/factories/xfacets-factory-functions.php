<?php
/**
 * Object factories.
 *
 * @package XFacets/Factories
 */

use XFacets\Indexables\XFacets_Product_Indexable;
use XFacets\Indexables\XFacets_Product_Query_Builder;
use XFacets\Models\Facets\XFacets_Facet;
use XFacets\Models\XFacets_Filter_Form;

defined( 'ABSPATH' ) || exit;

/**
 * The factory for creating indexables (write-side).
 * Only 'product' indexable for now.
 *
 * @param string $type
 *
 * @return XFacets_Product_Indexable|null
 */
function xfacets_factory_create_indexable( $type ) {
	$indexables = array(
		'product' => XFacets_Product_Indexable::class,
	);

	$classname = $indexables[ strtolower( $type ) ] ?? null;
	if ( ! $classname ) {
		return null;
	}

	return new $classname();
}

/**
 * The factory for creating query builders (read-side).
 * Only 'product' query builder for now.
 *
 * @param string $type
 *
 * @return XFacets_Product_Query_Builder|null
 */
function xfacets_factory_create_query_builder( $type ) {
	$query_builders = array(
		'product' => XFacets_Product_Query_Builder::class,
	);

	$classname = $query_builders[ strtolower( $type ) ] ?? null;
	if ( ! $classname ) {
		return null;
	}

	return new $classname();
}

/**
 * Instantiate the right `XFacets_Facet` subclass for a saved facet, resolving the class from
 * its `display_type` first, falling back to its `type` (both post meta, read from `$post_id`
 * unless passed explicitly), and finally to the base `XFacets_Facet` if neither resolves to a
 * known subclass.
 *
 * @param int|null    $post_id
 * @param string|null $type
 * @param string|null $display_type
 *
 * @return XFacets_Facet
 */
function xfacets_factory_create_facet( $post_id = null, $type = null, $display_type = null ) {
	if ( empty( $type ) ) {
		$type = get_post_meta( $post_id, '_type', true );
	}
	if ( empty( $display_type ) ) {
		$display_type = get_post_meta( $post_id, '_display_type', true );
	}

	$type         = str_replace( '-', '_', $type );
	$display_type = str_replace( '-', '_', $display_type );

	// try to generate from display type
	$classname = 'XFacets\Models\Facets\XFacets_' . $display_type . '_Facet';

	// fallback to facet type
	if ( ! class_exists( $classname ) ) {
		$classname = 'XFacets\Models\Facets\XFacets_' . $type . '_Facet';
	}
	if ( is_subclass_of( $classname, XFacets_Facet::class ) ) {
		// $args['type'] = $type;
		try {
			return new $classname( $post_id );
		} catch ( Exception $ex ) {
			return new $classname();
		}
	}

	try {
		return new XFacets_Facet( $post_id );
	} catch ( Exception $ex ) {
		return new XFacets_Facet();
	}
}

/**
 * Load a filter form by ID, falling back to a new, empty `XFacets_Filter_Form` if the ID
 * doesn't resolve to a saved one.
 *
 * @param int $id
 *
 * @return XFacets_Filter_Form
 */
function xfacets_get_filter_form( $id ) {
	try {
		$form = new XFacets_Filter_Form( $id );
		if ( ! $form->get_id() ) {
			return new XFacets_Filter_Form();
		}

		return $form;
	} catch ( Exception $ex ) {
		return new XFacets_Filter_Form();
	}
}

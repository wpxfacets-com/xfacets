<?php
/**
 * XFT-213: export/import keeps contextual links portable.
 *
 * Runs the real `import_filter_forms()` handler and the production facet model and datastore
 * against an in-memory store. A link names a facet of the file by its file ID; import creates every
 * facet unlinked, then links through the file-ID → new-ID map only, so it never binds to a facet of
 * this site the file did not create. Every link is validated before the destructive delete.
 *
 * Run with: php tests/test-admin-contextual-facet-import.php
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/admin-contextual-facet-store.php';

/** An export file of form 7 with these facets (as exported: `to_admin_array()` shapes). */
function xft213i_file( array $facets ) {
	return array(
		7 => array(
			'id'     => 7,
			'name'   => 'Imported',
			'facets' => $facets,
		),
	);
}

/** A file facet: the editor shape plus the exported keys. */
function xft213i_facet( $id, array $overrides = array() ) {
	return array_merge( xft213a_post( $overrides ), array( 'id' => $id ) );
}

/** The site's Filters with one existing facet, plus a facet of another form under file ID 100. */
function xft213i_site() {
	xft213a_reset();
	$existing = xft213a_save( xft213a_post( array( 'title' => 'Existing', 'slug' => 'existing' ) ) );
	$foreign  = xft213a_save( xft213a_pin( array( 'title' => 'Other form pin', 'slug' => 'pinned-category' ) ), 8 );
	xfacets_same( 100, $existing, 'Fixture: the existing facet must take ID 100.' );

	return array( $existing, $foreign );
}

/** Facets of form 7 by title. */
function xft213i_by_title() {
	$facets = array();
	foreach ( xfacets_get_filter_form( 7 )->get_facets() as $facet ) {
		$facets[ $facet->get_title() ] = $facet;
	}

	return $facets;
}

$tests = array(
	'links are remapped to the facets the file created, never to IDs of this site' => function () {
		list( $existing, $foreign ) = xft213i_site();
		// The pin's file ID (100) is the ID of a facet already on this site.
		$died = xft213a_import(
			xft213i_file(
				array(
					xft213i_facet( 102, array( 'context_source_facet' => 100 ) ),
					xft213i_facet( 100, array( 'title' => 'Pinned category', 'slug' => 'pinned-category', 'show_when' => 'hidden', 'include_descendants' => true ) ),
				)
			)
		);
		xfacets_same( null, $died, 'The import must succeed.' );
		$facets = xft213i_by_title();
		xfacets_same( array( 'Subcategories', 'Pinned category' ), array_keys( $facets ), 'The form must hold exactly the imported facets.' );
		$pin    = $facets['Pinned category'];
		$linked = $facets['Subcategories'];
		xfacets_not_same( 100, $pin->get_id(), 'The pin must be created anew.' );
		xfacets_same( $pin->get_id(), $linked->get_context_source_facet(), 'The link must name the pin the file created.' );
		xfacets_true( $pin->get_include_descendants(), 'Include descendants must import.' );
		xfacets_same( null, get_post( $existing ), 'The replaced facet must be deleted.' );
		xfacets_true( null !== get_post( $foreign ), 'A facet of another form must stay.' );
		xfacets_same( array(), XFacets_Admin_Filter_Forms::context_problems( 7 ), 'The imported link must be valid.' );
	},
	'a slug collision renames the pin and keeps the link (by ID)' => function () {
		xft213i_site();
		// `pinned-category` is taken by the other form's facet, so the imported pin gets `-2`.
		$died = xft213a_import(
			xft213i_file(
				array(
					xft213i_facet( 5, array( 'title' => 'Pinned category', 'slug' => 'pinned-category', 'show_when' => 'hidden', 'include_descendants' => 'true' ) ),
					xft213i_facet( 6, array( 'context_source_facet' => '5' ) ),
				)
			)
		);
		xfacets_same( null, $died, 'The import must succeed.' );
		$facets = xft213i_by_title();
		xfacets_same( 'pinned-category-2', $facets['Pinned category']->get_slug(), 'The colliding slug must be renamed.' );
		xfacets_same( $facets['Pinned category']->get_id(), $facets['Subcategories']->get_context_source_facet(), 'The link must survive the rename.' );
	},
	'unresolved, foreign or ambiguous targets are refused with nothing changed' => function () {
		foreach ( array(
			'a target not in the file'        => array( xft213i_facet( 6, array( 'context_source_facet' => 9999 ) ) ),
			'a target that is a site ID only' => array( xft213i_facet( 6, array( 'context_source_facet' => 100 ) ) ),
			'a target ID used twice'          => array(
				xft213i_facet( 5, array( 'slug' => 'pin-a', 'show_when' => 'hidden' ) ),
				xft213i_facet( 5, array( 'slug' => 'pin-b', 'show_when' => 'hidden' ) ),
				xft213i_facet( 6, array( 'context_source_facet' => 5 ) ),
			),
		) as $case => $facets ) {
			list( $existing ) = xft213i_site();
			$before           = array( $GLOBALS['xft213a_posts'], $GLOBALS['xft213a_meta'], $GLOBALS['xft213a_form'] );
			$died             = xft213a_import( xft213i_file( $facets ) );
			xfacets_true( is_string( $died ) && str_contains( $died, 'is linked to a facet that is not in the file. Nothing was changed.' ), "$case must be refused: " . var_export( $died, true ) );
			xfacets_same( $before, array( $GLOBALS['xft213a_posts'], $GLOBALS['xft213a_meta'], $GLOBALS['xft213a_form'] ), "$case must change nothing." );
			xfacets_true( null !== get_post( $existing ), "$case must keep the existing facet." );
		}
	},
	'links that break the rules on this site are refused with nothing changed' => function () {
		$pin = array( 'title' => 'Pinned category', 'slug' => 'pin', 'show_when' => 'hidden' );
		foreach ( array(
			'taxonomy missing here'  => array( array( 'taxonomy' => 'gone_taxonomy' ), array( 'taxonomy' => 'gone_taxonomy' ), 'not hierarchical, is not supported, or does not exist' ),
			'taxonomy not hierarchical here' => array( array( 'taxonomy' => 'product_tag' ), array( 'taxonomy' => 'product_tag' ), 'not hierarchical, is not supported, or does not exist' ),
			'different taxonomy'     => array( array(), array( 'taxonomy' => 'xft213_collection' ), 'uses a different taxonomy' ),
			'displayed target'       => array( array( 'show_when' => 'always' ), array(), 'must not be displayed' ),
			'chained target'         => array( array( 'show_when' => 'always', 'context_source_facet' => 7 ), array(), 'is itself linked' ),
			'self reference'         => array( array(), array( 'context_source_facet' => 6 ), 'cannot be linked to itself' ),
			'unsupported linked facet' => array( array(), array( 'display_type' => 'range' ), 'Only a checkbox or radio list' ),
		) as $case => list( $pin_overrides, $linked_overrides, $expected ) ) {
			xft213i_site();
			$before = array( $GLOBALS['xft213a_posts'], $GLOBALS['xft213a_meta'], $GLOBALS['xft213a_form'] );
			$died   = xft213a_import(
				xft213i_file(
					array(
						xft213i_facet( 5, array_merge( $pin, $pin_overrides ) ),
						xft213i_facet( 6, array_merge( array( 'context_source_facet' => 5 ), $linked_overrides ) ),
						xft213i_facet( 7, array( 'slug' => 'other-pin', 'show_when' => 'hidden' ) ),
					)
				)
			);
			xfacets_true( is_string( $died ) && str_contains( $died, $expected ) && str_contains( $died, 'Nothing was changed.' ), "$case must be refused: " . var_export( $died, true ) );
			xfacets_same( $before, array( $GLOBALS['xft213a_posts'], $GLOBALS['xft213a_meta'], $GLOBALS['xft213a_form'] ), "$case must change nothing." );
		}
	},
	'a file from before the feature imports with the defaults' => function () {
		xft213i_site();
		$legacy = xft213a_post( array( 'title' => 'Legacy pin', 'slug' => 'legacy-pin', 'show_when' => 'hidden' ) );
		$legacy['id'] = 40;
		$died   = xft213a_import( xft213i_file( array( $legacy, xft213i_facet( 41, array( 'title' => 'Legacy list', 'slug' => 'legacy-list' ) ) ) ) );
		xfacets_same( null, $died, 'A legacy file must import.' );
		foreach ( xft213i_by_title() as $title => $facet ) {
			xfacets_false( $facet->get_include_descendants(), "$title must import off." );
			xfacets_same( 0, $facet->get_context_source_facet(), "$title must import unlinked." );
		}
	},
	'an export round-trips the link through a fresh import' => function () {
		xft213a_reset();
		$pin    = xft213a_save( xft213a_pin() );
		$linked = xft213a_save( xft213a_post( array( 'context_source_facet' => (string) $pin ) ) );
		$export = ( new ReflectionMethod( XFacets_Admin_Filter_Forms::class, 'facets_to_admin_arrays' ) )->invoke( null, xfacets_get_filter_form( 7 )->get_facets() );
		xfacets_same( true, $export[ $pin ]['include_descendants'], 'The export must carry Include descendants.' );
		xfacets_same( $pin, $export[ $linked ]['context_source_facet'], 'The export must carry the link by file ID.' );

		$died = xft213a_import( xft213i_file( array_values( json_decode( (string) json_encode( $export ), true ) ) ) );
		xfacets_same( null, $died, 'The exported file must import.' );
		$facets = xft213i_by_title();
		xfacets_same( $facets['Pinned category']->get_id(), $facets['Subcategories']->get_context_source_facet(), 'The re-imported link must name the re-imported pin.' );
		xfacets_not_same( $pin, $facets['Pinned category']->get_id(), 'The re-imported pin must be a new facet.' );
	},
);

xfacets_run( $tests, 'admin contextual facet import tests' );

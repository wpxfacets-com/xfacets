<?php
/**
 * XFT-213 hydration of a contextual facet: the children rows come from the branch buckets, the
 * original selection stays in the facet state, and every selected or excluded value keeps a
 * removable row — an out-of-branch term with count 0, and a deleted or unknown slug through a
 * contextual-only fallback row (label = slug). `xfacets_facet_values` keeps re-appending selected
 * rows. Unlinked facets keep today's behaviour, where an unknown slug has no row.
 *
 * Run with: php tests/test-search-contextual-facet-hydration.php
 *
 * @package XFacets/Tests
 */

require_once __DIR__ . '/lib/contextual-facet-fixture.php';
require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-facet-values-filter.php';

use XFacets\Models\XFacets_Facet_Values_Filter;

xft213_install_catalogue();

/** Hydrate one facet from the fallback result of its recipe; returns [slug => [label, count]]. */
function xft213_rows( array $facets, string $slug = 'sub' ): array {
	$result = xft213_fallback( $facets );
	$facets[ $slug ]->set_facet_items( $result['res'] );
	$rows = array();
	foreach ( $facets[ $slug ]->values as $row ) {
		$rows[ (string) $row['slug'] ] = array( $row['label'], $row['count'] );
	}
	return $rows;
}

$tests = array(
	'the children of the pin are the rows, with distinct branch counts' => function () {
		xfacets_same( array( 'a' => array( 'A', 5 ), 'b' => array( 'B', 1 ) ), xft213_rows( xft213_recipe( 'product_cat', array( 'p' ) ) ), 'Wrong child rows.' );
		xfacets_same( array( 'a' => array( 'A', 5 ), 'b' => array( 'B', 1 ) ), xft213_rows( xft213_recipe( 'xft213_collection', array( 'p' ), array( 'in' => array( 'a' ) ) ) ), 'Wrong rows with A selected.' );
	},

	'the facet state keeps the original selection and no runtime prop is serialized' => function () {
		$f      = xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a', 'q' ), 'out' => array( 'b' ) ) );
		$keys   = array_keys( $f['sub']->jsonSerialize() );
		xft213_rows( $f );
		$state  = $f['sub']->jsonSerialize();
		xfacets_same( $keys, array_keys( $state ), 'The serialized keys changed.' );
		xfacets_same( array( 'a', 'q' ), $state['selected_values'], 'The selection was rewritten.' );
		xfacets_same( array( 'b' ), $state['selected_values_excluded'], 'The exclusion was rewritten.' );
		xfacets_same( array( 'p' ), $f['pin']->jsonSerialize()['selected_values'], 'The pin was rewritten with its branch.' );
		$ui = xfacets_map_facets_to_ui( array( $f['pin'], $f['sub'] ) );
		xfacets_same( array( 'p' ), $ui['pin']['selected_values'], 'The UI payload carries the expanded pin.' );
		xfacets_same( array( 'values', 'selected_values', 'selected_values_excluded' ), array_keys( $ui['sub'] ), 'The UI payload shape changed.' );
	},

	'an out-of-branch selection keeps a removable row with count 0' => function () {
		$rows = xft213_rows( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a1' ) ) ) );
		xfacets_same( array( 'A1', 0 ), $rows['a1'] ?? null, 'The grandchild selection has no removable row.' );
		$rows = xft213_rows( xft213_recipe( 'product_cat', array( 'p' ), array( 'out' => array( 'q' ) ) ) );
		xfacets_same( array( 'Q', 0 ), $rows['q'] ?? null, 'The out-of-branch exclusion has no removable row.' );
	},

	'a deleted or unknown slug keeps a removable fallback row on a contextual facet only' => function () {
		$rows = xft213_rows( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'gone' ), 'out' => array( 'lost' ) ) ) );
		xfacets_same( array( 'gone', 0 ), $rows['gone'] ?? null, 'The deleted selection cannot be cleared.' );
		xfacets_same( array( 'lost', 0 ), $rows['lost'] ?? null, 'The deleted exclusion cannot be cleared.' );

		$rows = xft213_rows( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'gone' ) ), array(), array( 'context_source_facet' => 0 ) ) );
		xfacets_false( isset( $rows['gone'] ), 'An unlinked facet changed its unknown-slug behaviour.' );
	},

	'an inert facet offers only its removable selections' => function () {
		$rows = xft213_rows( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ) ), array(), array( 'context_source_facet' => 99 ) ) );
		xfacets_same( array( 'a' => array( 'A', 0 ) ), $rows, 'An inert facet offered options.' );
		$rows = xft213_rows( xft213_recipe( 'product_cat', array( 'q' ) ) );
		xfacets_same( array(), $rows, 'A pin without children offered options.' );
	},

	'xfacets_facet_values can hide and relabel children, and selected rows come back' => function () {
		$GLOBALS['xft213_filters']['xfacets_facet_values'] = static function ( $values, $facet ) {
			if ( 'sub' !== $facet['slug'] ) {
				return $values;
			}
			$kept = array();
			foreach ( $values as $row ) {
				if ( 'a' === $row['slug'] ) {
					continue;
				}
				if ( 'b' === $row['slug'] ) {
					$row['label'] = 'Bee';
				}
				$kept[] = $row;
			}
			return $kept;
		};
		try {
			$f = xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ) ) );
			xft213_rows( $f );
			XFacets_Facet_Values_Filter::apply( $f['sub'], array() );
			$rows = array();
			foreach ( $f['sub']->values as $row ) {
				$rows[ $row['slug'] ] = array( $row['label'], $row['count'] );
			}
			xfacets_same( array( 'b' => array( 'Bee', 1 ), 'a' => array( 'A', 5 ) ), $rows, 'The hidden selected child was not re-appended, or the relabel was lost.' );
		} finally {
			unset( $GLOBALS['xft213_filters'] );
		}
	},
);

xfacets_run( $tests, 'XFT-213 contextual facet hydration' );

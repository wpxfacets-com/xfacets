<?php
/**
 * XFT-213 contextual children on the WordPress fallback: the real `XFacets_WP_Query` and the real
 * builders run against the shared SQLite fixture (see `lib/contextual-facet-fixture.php`), so the
 * assertions are on product IDs, totals and buckets. The rows follow the plan's validation matrix:
 * legacy, descendant pin, child selection, OR, AND with an attribute, branch exclusion, invalid
 * values, inert links and a hierarchy move. Products 8 (hidden) and 9 (draft) never appear.
 *
 * Run with: php tests/test-search-contextual-facet-wp-fallback.php
 *
 * @package XFacets/Tests
 */

require_once __DIR__ . '/lib/contextual-facet-fixture.php';

xft213_install_catalogue();

function xft213_expect( array $facets, array $ids, array $buckets, string $message ): void {
	$result = xft213_fallback( $facets );
	xfacets_same( $ids, $result['ids'], $message . ' (products)' );
	xfacets_same( count( $ids ), $result['count'], $message . ' (total)' );
	foreach ( $buckets as $slug => $expected ) {
		$actual = $result['buckets'][ $slug ] ?? array();
		ksort( $actual );
		ksort( $expected );
		xfacets_same( $expected, $actual, $message . ' (' . $slug . ' buckets)' );
	}
	xfacets_same( array(), $result['notices'], $message . ' (PHP diagnostics)' );
}

$tests = array(
	'row 1: a legacy form (no opt-in, no link) keeps the exact pin and its SQL' => function () {
		$f = xft213_recipe( 'product_cat', array( 'p' ), array(), array( 'include_descendants' => false ), array( 'context_source_facet' => 0 ) );
		$GLOBALS['wpdb']->log = array();
		xft213_expect( $f, array( 1 ), array( 'sub' => array( 'p' => 1 ) ), 'Legacy exact pin' );
		$sql = implode( "\n", $GLOBALS['wpdb']->log );
		xfacets_contains( 'slug IN', $sql, 'The legacy pin no longer uses the slug clause.' );
		xfacets_not_contains( 'p.ID IN ( SELECT object_id', $sql, 'The legacy form got an expanded clause.' );
	},

	'rows 2-4: pin with descendants, children with distinct branch counts, OR across children' => function () {
		foreach ( array_keys( XFT213_TAXONOMIES ) as $taxonomy ) {
			xft213_expect( xft213_recipe( $taxonomy, array( 'p' ) ), array( 1, 2, 3, 4, 5, 6 ), array( 'sub' => array( 'a' => 5, 'b' => 1 ) ), $taxonomy . ' row 2' );
			xft213_expect( xft213_recipe( $taxonomy, array( 'p' ), array( 'in' => array( 'a' ) ) ), array( 2, 3, 4, 5, 6 ), array( 'sub' => array( 'a' => 5, 'b' => 1 ) ), $taxonomy . ' row 3' );
			xft213_expect( xft213_recipe( $taxonomy, array( 'p' ), array( 'in' => array( 'a', 'b' ) ) ), array( 2, 3, 4, 5, 6 ), array( 'sub' => array( 'a' => 5, 'b' => 1 ) ), $taxonomy . ' row 4' );
			xft213_expect( xft213_recipe( $taxonomy, array( 'p' ), array( 'in' => array( 'b' ) ) ), array( 6 ), array( 'sub' => array( 'a' => 5, 'b' => 1 ) ), $taxonomy . ' B only' );
		}
	},

	'the pin stays applied to the contextual counts when the pin is exact' => function () {
		// Exact pin P: only product 1 carries P itself, and it is in no child branch.
		xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array(), array( 'include_descendants' => false ) ), array( 1 ), array( 'sub' => array() ), 'Exact pin' );
	},

	'row 5: a child AND an attribute intersect, each facet counted under the other' => function () {
		xft213_expect(
			xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ) ), array(), array(), array( 'red' ) ),
			array( 2, 3, 6 ),
			array(
				'sub'   => array( 'a' => 3, 'b' => 1 ),
				'color' => array( 'red' => 3, 'blue' => 2 ),
			),
			'A AND red'
		);
	},

	'row 6: excluding a child removes its whole branch, including multi-branch products' => function () {
		foreach ( array_keys( XFT213_TAXONOMIES ) as $taxonomy ) {
			xft213_expect( xft213_recipe( $taxonomy, array( 'p' ), array( 'out' => array( 'a' ) ) ), array( 1 ), array( 'sub' => array( 'a' => 5, 'b' => 1 ) ), $taxonomy . ' exclude A' );
			xft213_expect( xft213_recipe( $taxonomy, array( 'p' ), array( 'out' => array( 'b' ) ) ), array( 1, 2, 3, 4, 5 ), array(), $taxonomy . ' exclude B (product 6 is in A1 and B)' );
		}
	},

	'row 7: grandchild, out-of-branch and unknown values match nothing and exclude nothing' => function () {
		foreach ( array( 'a1', 'q', 'nope' ) as $value ) {
			xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( $value ) ) ), array(), array( 'sub' => array( 'a' => 5, 'b' => 1 ) ), 'Include ' . $value );
			xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array( 'out' => array( $value ) ) ), array( 1, 2, 3, 4, 5, 6 ), array(), 'Exclude ' . $value );
		}
		xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'b', 'q' ) ) ), array( 6 ), array(), 'A valid child OR an invalid value adds nothing' );
	},

	'row 8: two pin values, no pin value or an unknown pin make the linked facet inert' => function () {
		xft213_expect( xft213_recipe( 'product_cat', array( 'p', 'q' ) ), array( 1, 2, 3, 4, 5, 6, 7 ), array( 'sub' => array() ), 'Two pin values' );
		xft213_expect( xft213_recipe( 'product_cat', array( 'p', 'q' ), array( 'in' => array( 'a' ) ) ), array(), array(), 'Two pin values with a selection' );
		xft213_expect( xft213_recipe( 'product_cat', array(), array( 'in' => array( 'a' ) ) ), array(), array( 'sub' => array() ), 'No pin value with a selection' );
		xft213_expect( xft213_recipe( 'product_cat', array( 'nope' ) ), array(), array( 'sub' => array() ), 'Unknown pin' );
	},

	'row 9: a broken link is inert at runtime and never widens' => function () {
		foreach ( array(
			'missing'   => array( array( 'context_source_facet' => 99 ), array() ),
			'self'      => array( array( 'context_source_facet' => 12 ), array() ),
			'visible'   => array( array(), array( 'show_when' => 'always' ) ),
			'other tax' => array( array(), array( 'source_value' => 'product_brand' ) ),
		) as $label => list( $sub_config, $pin_config ) ) {
			// A visible pin is not a descendant pin, so it stays exact; the brand pin keeps its own
			// (identical) branch.
			$pinned = array_key_exists( 'show_when', $pin_config ) ? array( 1 ) : array( 1, 2, 3, 4, 5, 6 );
			xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array(), $pin_config, $sub_config ), $pinned, array( 'sub' => array() ), $label . ' without selection' );
			xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ) ), $pin_config, $sub_config ), array(), array(), $label . ' with selection' );
			xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array( 'out' => array( 'a' ) ), $pin_config, $sub_config ), $pinned, array(), $label . ' with exclusion' );
		}
	},

	'a pin exclusion removes the whole excluded branch' => function () {
		$f = xft213_recipe( 'product_cat', array( 'p' ) );
		$f['pin']->selected_values_excluded = array( 'a1' );
		xft213_expect( $f, array( 1, 2 ), array(), 'Pin P minus A1 (product 5 carries A1 too)' );
	},

	'row 13: a hierarchy move is reflected immediately' => function () {
		xft213_move_term( 'product_cat', 'a1', 'b' );
		try {
			xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ) ) ), array( 2, 5 ), array( 'sub' => array( 'a' => 2, 'b' => 4 ) ), 'A1 moved under B' );
		} finally {
			xft213_restore_term( 'product_cat', 'a1' );
		}
		xft213_expect( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ) ) ), array( 2, 3, 4, 5, 6 ), array( 'sub' => array( 'a' => 5, 'b' => 1 ) ), 'A1 moved back' );
	},
);

xfacets_run( $tests, 'XFT-213 contextual facet WordPress fallback' );

<?php
/**
 * XFT-213 query-time resolver: a hidden pin with Include descendants expands to its whole branch,
 * and a facet linked to that pin resolves the pin's direct children with their branches — only
 * on runtime props. The selections, the serialized facet state and unlinked facets never change,
 * and every invalid link is inert (matches nothing, offers nothing) instead of widening.
 *
 * Run with: php tests/test-search-contextual-facet-resolver.php
 *
 * @package XFacets/Tests
 */

require_once __DIR__ . '/lib/contextual-facet-fixture.php';

xft213_install_catalogue();

/** Branch slugs per child of an active contextual facet, sorted for comparison. */
function xft213_children( XFT213_Facet $facet ): array {
	$children = array();
	foreach ( $facet->context_children as $slug => $branch ) {
		$slugs = $branch['slugs'];
		sort( $slugs );
		$children[ $slug ] = $slugs;
	}
	ksort( $children );
	return $children;
}

function xft213_sorted( ?array $values ): ?array {
	if ( null === $values ) {
		return null;
	}
	sort( $values );
	return $values;
}

$tests = array(
	'a descendant pin expands to the term and every descendant, on runtime props only' => function () {
		foreach ( array_keys( XFT213_TAXONOMIES ) as $taxonomy ) {
			$f      = xft213_recipe( $taxonomy, array( 'p' ) );
			$before = $f['pin']->jsonSerialize();
			XFacets_Facet_Context::resolve( array_values( $f ) );
			xfacets_same( array( 'a', 'a1', 'a1a', 'b', 'c', 'p' ), xft213_sorted( $f['pin']->query_values ), $taxonomy . ': the pin did not expand to its branch.' );
			$base = XFT213_TAXONOMIES[ $taxonomy ];
			xfacets_same( range( $base, $base + 5 ), xft213_sorted( $f['pin']->query_tt_ids ), $taxonomy . ': the pin tt_ids are not the branch.' );
			xfacets_same( array( 'p' ), $f['pin']->selected_values, $taxonomy . ': the original selection changed.' );
			xfacets_same( $before, $f['pin']->jsonSerialize(), $taxonomy . ': the serialized pin state changed.' );
			xfacets_same( '', $f['pin']->context_state, $taxonomy . ': a pin is not contextual.' );
		}
	},

	'a pin without the opt-in, or not hidden, is never expanded' => function () {
		$f = xft213_recipe( 'product_cat', array( 'p' ), array(), array( 'include_descendants' => false ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( null, $f['pin']->query_values, 'An opted-out pin was expanded.' );
		xfacets_same( null, $f['pin']->query_tt_ids, 'An opted-out pin got tt_ids.' );

		$f = xft213_recipe( 'product_cat', array( 'p' ), array(), array( 'show_when' => 'always' ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( null, $f['pin']->query_values, 'A visible facet with the opt-in was expanded.' );

		$flat = new XFT213_Facet( array( 'id' => 20, 'source' => 'product_attribute', 'source_value' => 'pa_color', 'show_when' => 'hidden', 'include_descendants' => true ), array( 'red' ) );
		XFacets_Facet_Context::resolve( array( $flat ) );
		xfacets_same( null, $flat->query_values, 'A flat attribute pin was expanded.' );
	},

	'an unresolvable pin value keeps today\'s exact semantics, never a wider set' => function () {
		$f = xft213_recipe( 'product_cat', array( 'nope', 'q' ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( array( 'nope', 'q' ), xft213_sorted( $f['pin']->query_values ), 'An unknown pin value was dropped or widened.' );
		xfacets_same( array( 16 ), $f['pin']->query_tt_ids, 'The unknown value added terms.' );
	},

	'pin exclusions expand to whole branches too' => function () {
		$f = xft213_recipe( 'product_cat', array( 'p' ) );
		$f['pin']->selected_values_excluded = array( 'a1' );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( array( 'a1', 'a1a' ), xft213_sorted( $f['pin']->query_values_excluded ), 'The excluded pin value did not expand.' );
		xfacets_same( array( 12, 13 ), xft213_sorted( $f['pin']->query_tt_ids_excluded ), 'The excluded pin tt_ids are not the branch.' );
	},

	'a linked facet resolves the pin\'s direct children with their branches on every taxonomy' => function () {
		foreach ( array_keys( XFT213_TAXONOMIES ) as $taxonomy ) {
			$f      = xft213_recipe( $taxonomy, array( 'p' ), array( 'in' => array( 'a' ), 'out' => array( 'b' ) ) );
			$before = $f['sub']->jsonSerialize();
			XFacets_Facet_Context::resolve( array_values( $f ) );
			xfacets_same( 'active', $f['sub']->context_state, $taxonomy . ': the link did not resolve.' );
			xfacets_same( array( 'a' => array( 'a', 'a1', 'a1a' ), 'b' => array( 'b' ), 'c' => array( 'c' ) ), xft213_children( $f['sub'] ), $taxonomy . ': wrong children.' );
			xfacets_same( array( 'a', 'a1', 'a1a' ), xft213_sorted( $f['sub']->query_values ), $taxonomy . ': the selected child did not expand.' );
			xfacets_same( array( 'b' ), $f['sub']->query_values_excluded, $taxonomy . ': the excluded child did not expand.' );
			xfacets_same( array( 'a' ), $f['sub']->selected_values, $taxonomy . ': the selection changed.' );
			xfacets_same( array( 'b' ), $f['sub']->selected_values_excluded, $taxonomy . ': the exclusion changed.' );
			xfacets_same( $before, $f['sub']->jsonSerialize(), $taxonomy . ': the serialized state changed.' );
		}
	},

	'the link works whether or not the pin includes descendants' => function () {
		$f = xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'b' ) ), array( 'include_descendants' => false ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( 'active', $f['sub']->context_state, 'An exact pin broke the link.' );
		xfacets_same( null, $f['pin']->query_values, 'An exact pin was expanded.' );
	},

	'selected values outside the direct children match nothing and never widen' => function () {
		$f = xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a1', 'q', 'nope' ), 'out' => array( 'a1a', 'nope' ) ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( 'active', $f['sub']->context_state, 'The link should still be active.' );
		xfacets_same( array(), $f['sub']->query_values, 'An out-of-branch inclusion matched something.' );
		xfacets_same( array(), $f['sub']->query_tt_ids, 'An out-of-branch inclusion got tt_ids.' );
		xfacets_same( array(), $f['sub']->query_tt_ids_excluded, 'An invalid exclusion removes something.' );
		xfacets_same( array( 'a1', 'q', 'nope' ), $f['sub']->selected_values, 'Invalid selections must stay, so they can be removed.' );

		$f = xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'b', 'q' ) ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( array( 'b' ), $f['sub']->query_values, 'A valid child plus an invalid value must be the valid branch only.' );
	},

	'every invalid link or pin is inert with an explicit reason' => function () {
		$cases = array(
			'missing_source'      => array( array( 'p' ), array( 'context_source_facet' => 99 ), array() ),
			'self_reference'      => array( array( 'p' ), array( 'context_source_facet' => 12 ), array() ),
			'source_not_hidden'   => array( array( 'p' ), array(), array( 'show_when' => 'always' ) ),
			'taxonomy_mismatch'   => array( array( 'p' ), array(), array( 'source_value' => 'product_brand' ) ),
			'other_form'          => array( array( 'p' ), array(), array( 'form_id' => 2 ) ),
			'chained_source'      => array( array( 'p' ), array(), array( 'context_source_facet' => 13 ) ),
			'unsupported_facet'   => array( array( 'p' ), array( 'display_type' => 'slider' ), array() ),
			'pin_selection'       => array( array(), array(), array() ),
			'unknown_pin_term'    => array( array( 'nope' ), array(), array() ),
		);
		foreach ( $cases as $reason => list( $pin, $sub_config, $pin_config ) ) {
			$f = xft213_recipe( 'product_cat', $pin, array( 'in' => array( 'a' ), 'out' => array( 'b' ) ), $pin_config, $sub_config );
			XFacets_Facet_Context::resolve( array_values( $f ) );
			xfacets_same( 'inert:' . $reason, $f['sub']->context_state, $reason . ': wrong state.' );
			xfacets_same( array(), $f['sub']->context_children, $reason . ': an inert facet offers children.' );
			xfacets_same( array(), $f['sub']->query_tt_ids, $reason . ': an inert inclusion must match nothing.' );
			xfacets_same( array(), $f['sub']->query_tt_ids_excluded, $reason . ': an inert exclusion must remove nothing.' );
			xfacets_same( array( 'a' ), $f['sub']->selected_values, $reason . ': the selection must stay removable.' );
		}

		$f = xft213_recipe( 'product_cat', array( 'p', 'q' ), array( 'in' => array( 'a' ) ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( 'inert:pin_selection', $f['sub']->context_state, 'Two pin values must be inert.' );

		foreach ( array( 'pa_color' => 'product_attribute', 'product_specifications' => 'taxonomy' ) as $taxonomy => $source ) {
			$pin = new XFT213_Facet( array( 'id' => 11, 'slug' => 'pin', 'source' => $source, 'source_value' => $taxonomy, 'show_when' => 'hidden' ), array( 'red' ) );
			$sub = new XFT213_Facet( array( 'id' => 12, 'slug' => 'sub', 'source' => $source, 'source_value' => $taxonomy, 'context_source_facet' => 11 ), array( 'red' ) );
			XFacets_Facet_Context::resolve( array( $pin, $sub ) );
			xfacets_true( str_starts_with( $sub->context_state, 'inert:' ), $taxonomy . ' must not be eligible in v1.' );
			xfacets_same( array(), $sub->query_tt_ids, $taxonomy . ': an ineligible link must match nothing.' );
		}
	},

	'a pin with no children leaves an active facet with nothing to offer' => function () {
		$f = xft213_recipe( 'product_cat', array( 'q' ), array( 'in' => array( 'a' ) ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( 'active', $f['sub']->context_state, 'A leaf pin is a valid context.' );
		xfacets_same( array(), $f['sub']->context_children, 'A leaf pin has no children.' );
		xfacets_same( array(), $f['sub']->query_tt_ids, 'A selection under a leaf pin must match nothing.' );
	},

	'unlinked facets are untouched (legacy forms stay byte-identical)' => function () {
		$brand  = new XFT213_Facet( array( 'id' => 30, 'slug' => 'brand', 'source_value' => 'product_brand' ), array( 'a' ), array( 'b' ) );
		$hidden = new XFT213_Facet( array( 'id' => 31, 'slug' => 'cat', 'show_when' => 'hidden' ), array( 'p' ) );
		$before = array( serialize( $brand ), serialize( $hidden ) );
		XFacets_Facet_Context::resolve( array( $brand, $hidden ) );
		xfacets_same( $before, array( serialize( $brand ), serialize( $hidden ) ), 'The resolver changed a facet without the feature.' );
	},

	'resolving is idempotent, memoized per request and invalidated by a hierarchy change' => function () {
		$f = xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ) ) );
		XFacets_Facet_Context::resolve( array_values( $f ) );
		$first                              = array( $f['pin']->query_values, $f['sub']->context_children, $f['sub']->query_values );
		$GLOBALS['xft213_get_terms_calls'] = 0;
		XFacets_Facet_Context::resolve( array_values( $f ) );
		xfacets_same( $first, array( $f['pin']->query_values, $f['sub']->context_children, $f['sub']->query_values ), 'A second resolve changed the result.' );
		xfacets_same( 0, $GLOBALS['xft213_get_terms_calls'], 'A second resolve in the same request queried the tree again.' );

		// Move A1 under B: A's branch shrinks and B's grows, with no stale memo.
		xft213_move_term( 'product_cat', 'a1', 'b' );
		try {
			XFacets_Facet_Context::resolve( array_values( $f ) );
			xfacets_same( array( 'a' => array( 'a' ), 'b' => array( 'a1', 'a1a', 'b' ), 'c' => array( 'c' ) ), xft213_children( $f['sub'] ), 'The moved subtree was not reflected.' );
			xfacets_same( array( 'a' ), $f['sub']->query_values, 'The selected branch kept the moved subtree.' );
		} finally {
			xft213_restore_term( 'product_cat', 'a1' );
		}
	},

	'the pin resolves in the catalogue language for a translated taxonomy' => function () {
		$GLOBALS['xft213_adapter']    = 'polylang';
		$GLOBALS['xft213_translated'] = array( 'product_cat' );
		try {
			$GLOBALS['xft213_language'] = 'en';
			$f = xft213_recipe( 'product_cat', array( 'p-de' ), array( 'in' => array( 'a-de' ) ) );
			XFacets_Facet_Context::resolve( array_values( $f ) );
			xfacets_same( 'inert:unknown_pin_term', $f['sub']->context_state, 'An other-language pin resolved.' );
			xfacets_same( array( 'p-de' ), $f['pin']->query_values, 'An other-language pin must keep its exact semantics.' );

			$GLOBALS['xft213_language'] = 'de';
			$f = xft213_recipe( 'product_cat', array( 'p-de' ), array( 'in' => array( 'a-de' ) ) );
			XFacets_Facet_Context::resolve( array_values( $f ) );
			xfacets_same( 'active', $f['sub']->context_state, 'The German pin did not resolve in German.' );
			xfacets_same( array( 'a-de' ), array_keys( $f['sub']->context_children ), 'Wrong German children.' );

			// An untranslated taxonomy resolves without a language.
			$f = xft213_recipe( 'xft213_collection', array( 'p' ), array( 'in' => array( 'a' ) ) );
			XFacets_Facet_Context::resolve( array_values( $f ) );
			xfacets_same( 'active', $f['sub']->context_state, 'An untranslated taxonomy needs no language.' );
		} finally {
			unset( $GLOBALS['xft213_adapter'], $GLOBALS['xft213_translated'], $GLOBALS['xft213_language'] );
		}
	},
);

xfacets_run( $tests, 'XFT-213 contextual facet resolver' );

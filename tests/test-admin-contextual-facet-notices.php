<?php
/**
 * XFT-213 scope addition: the filter-form editor's `query_budget` notice, its support diagnostic and
 * its clear action, plus the broken-link notice data.
 *
 * Phase B's `XFacets_Query_Budget_Log` is stubbed with the agreed interface
 * (`entries_for_form()`, `clear_for_form()`) in the shared fixture.
 *
 * Run with: php tests/test-admin-contextual-facet-notices.php
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/admin-contextual-facet-store.php';

/** A recorded entry in the agreed shape. */
function xft213n_entry( $facet_id, array $overrides = array() ) {
	return array_merge(
		array(
			'facet_id'   => $facet_id,
			'pin_term'   => 'a',
			'count'      => 3,
			'first_seen' => 1760000000,
			'last_seen'  => 1760400000,
			'metrics'    => array( 'nodes' => 2580, 'bytes' => 120000, 'aggregations' => 40, 'depth' => 9 ),
			'limits'     => array( 'nodes' => 2000, 'bytes' => 262144, 'aggregations' => 100, 'depth' => 20 ),
		),
		$overrides
	);
}

$tests = array(
	'no records means no notice' => function () {
		xft213a_reset();
		xfacets_same( array( 'entries' => array(), 'diagnostic' => '' ), XFacets_Admin_Filter_Forms::query_budget_state( 7 ), 'Without records the notice must be empty.' );
		xfacets_same( array( 'entries' => array(), 'diagnostic' => '' ), XFacets_Admin_Filter_Forms::query_budget_state( 0 ), 'An unsaved form must have no notice.' );
	},
	'each record names the facet, the term, the count and the last time' => function () {
		xft213a_reset();
		$pin    = xft213a_save( xft213a_pin() );
		$linked = xft213a_save( xft213a_post( array( 'context_source_facet' => (string) $pin ) ) );
		$GLOBALS['xft213a_budget'][7] = array( xft213n_entry( $linked ), xft213n_entry( 4242, array( 'pin_term' => 'gone', 'count' => 1 ) ) );

		$state = XFacets_Admin_Filter_Forms::query_budget_state( 7 );
		xfacets_count( 2, $state['entries'], 'Every record must be listed, newest first as given.' );
		xfacets_same(
			'“Subcategories” on the term “A” exceeded the managed search limits 3 times (last: 2025-10-14 00:00) and was served by WordPress.',
			$state['entries'][0]['message'],
			'The message must name the facet, the term name, the count and the last time.'
		);
		xfacets_contains( '“Deleted facet #4242” on the term “gone” exceeded the managed search limits 1 time', $state['entries'][1]['message'], 'A deleted facet and an unknown term must still be reported.' );
	},
	'the diagnostic carries everything support needs as plain text' => function () {
		xft213a_reset();
		$linked = xft213a_save( xft213a_post() );
		$GLOBALS['xft213a_budget'][7] = array( xft213n_entry( $linked ) );

		$diagnostic = XFacets_Admin_Filter_Forms::query_budget_state( 7 )['diagnostic'];
		foreach ( array(
			'Form: 7 (Filters)',
			'XFacets: 9.9.9-test, WordPress: 6.8, WooCommerce: 9.0.0',
			"Facet: $linked (Subcategories)",
			'Pin term: a',
			'Count: 3',
			'First seen: 2025-10-09T08:53:20+00:00',
			'Last seen: 2025-10-14T00:00:00+00:00',
			'Nodes: 2580 / limit 2000',
			'Bytes: 120000 / limit 262144',
			'Aggregations: 40 / limit 100',
			'Depth: 9 / limit 20',
		) as $line ) {
			xfacets_contains( $line, $diagnostic, "The diagnostic must contain “{$line}”." );
		}
		xfacets_same( $diagnostic, strip_tags( $diagnostic ), 'The diagnostic must be plain text.' );
	},
	'clearing checks capability, nonce and form, then clears the form records' => function () {
		xft213a_reset();
		$GLOBALS['xft213a_budget'][7] = array( xft213n_entry( 1 ) );

		$GLOBALS['xft213a_cap'] = false;
		$response               = xft213a_call( 'ajax_clear_query_budget', array( '_xfacets_nonce' => 'ok', 'form_id' => '7' ) );
		xfacets_true( $response['err'], 'A user without the capability must be refused.' );
		$GLOBALS['xft213a_cap'] = true;

		$response = xft213a_call( 'ajax_clear_query_budget', array( '_xfacets_nonce' => 'bad', 'form_id' => '7' ) );
		xfacets_true( $response['err'], 'A bad nonce must be refused.' );
		$response = xft213a_call( 'ajax_clear_query_budget', array( '_xfacets_nonce' => 'ok', 'form_id' => '8' ) );
		xfacets_true( $response['err'], 'Another form must be refused.' );
		xfacets_same( array(), $GLOBALS['xft213a_cleared'], 'Nothing may be cleared by a refused request.' );

		$response = xft213a_call( 'ajax_clear_query_budget', array( '_xfacets_nonce' => 'ok', 'form_id' => '7' ) );
		xfacets_false( $response['err'], 'The clear must succeed.' );
		xfacets_same( array( 7 ), $GLOBALS['xft213a_cleared'], 'Exactly the site form must be cleared.' );
		xfacets_same( array(), XFacets_Admin_Filter_Forms::query_budget_state( 7 )['entries'], 'The notice must be empty afterwards.' );
	},
	'the save response reports broken links of the form' => function () {
		xft213a_reset();
		$pin    = xft213a_save( xft213a_pin() );
		$linked = xft213a_save( xft213a_post( array( 'context_source_facet' => (string) $pin ) ) );
		// The dependent is made unsupported behind the editor's back (e.g. an old row): reported, never hidden.
		update_post_meta( $linked, '_show_when', 'search_only' );

		$response = xft213a_call(
			'ajax_filter_forms_edit_facet',
			array(
				'action'         => 'xfacets-filter-forms-edit-facet',
				'_xfacets_nonce' => 'ok',
				'filter_form_id' => '7',
				'facet'          => xft213a_post( array( 'title' => 'Brand', 'slug' => 'brand' ) ),
			)
		);
		$problems = (array) $response['context_problems'];
		xfacets_same( array( $linked ), array_keys( $problems ), 'The broken dependent must be listed.' );
		xfacets_same( 'unsupported_facet', $problems[ $linked ]['reason'], 'The reason must be reported.' );
	},
);

xfacets_run( $tests, 'admin contextual facet notice tests' );

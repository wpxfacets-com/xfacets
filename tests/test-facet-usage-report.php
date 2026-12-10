<?php
/**
 * XFT-143 report and suggested-order preview against the shared R01–R06 fixtures.
 *
 * The fixtures' expected reports are the reference model's output, which is exactly the gateway
 * `facets` view the plugin receives; the plugin's job is the state, the rates it may show, the
 * current and suggested positions, and the CSV of those aggregates.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-revision.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-suggester.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-resolver.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-manager.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-report.php';
require_once __DIR__ . '/lib/assertions.php';

const XFACETS_USAGE_FIXTURES_SHA256 = '238992a459f09260fd61067ea4f2c847319b1a6366b697b7c63d3713a7842966';

function xf_report_fixtures(): array {
	$raw = (string) file_get_contents( __DIR__ . '/fixtures/facet-usage-v1.json' );
	if ( XFACETS_USAGE_FIXTURES_SHA256 !== hash( 'sha256', $raw ) ) {
		throw new RuntimeException( 'The facet-usage fixtures differ from the XFT-140 source of truth.' );
	}

	return json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
}

/** Fixture facets as form rows, with a synthetic title. */
function xf_report_rows( array $facets ): array {
	return array_map(
		static function ( array $facet ): array {
			return array(
				'id'           => $facet['id'],
				'type'         => $facet['type'],
				'display_type' => $facet['display_type'],
				'source'       => $facet['source'],
				'source_value' => $facet['source_value'],
				'show_when'    => $facet['show_when'],
				'order'        => $facet['order'],
				'title'        => ucfirst( $facet['slug'] ),
			);
		},
		$facets
	);
}

/** The gateway `facets` response for an R case: its expected report, rows in requested order. */
function xf_gateway_response( array $case, array $rows ): array {
	$expected = $case['expect']['report'];
	$end      = gmdate( 'Y-m-d', strtotime( $case['today'] . ' -2 days' ) );
	$start    = gmdate( 'Y-m-d', strtotime( $end . ' -' . ( $case['range'] - 1 ) . ' days' ) );
	$rows_out = array();
	foreach ( XFacets_Facet_Usage_Revision::available_facet_ids( $rows ) as $id ) {
		$rows_out[] = array( 'facet_id' => $id ) + $expected['rows'][ (string) $id ];
	}

	return array(
		'view'              => 'facets',
		'range'             => $case['range'],
		'window'            => array( 'start' => $start, 'end' => $end ),
		'through'           => $expected['through'],
		'missing_days'      => $expected['missing_days'],
		'stale'             => $expected['stale'],
		'status'            => $expected['status'],
		'eligible_sessions' => $expected['eligible_sessions'],
		'revisions'         => $expected['revisions'],
		'suggest'           => $expected['suggest'],
		'rows'              => $rows_out,
	);
}

function xf_case( string $prefix ): array {
	foreach ( xf_report_fixtures()['report'] as $case ) {
		if ( str_starts_with( $case['id'], $prefix . ' ' ) ) {
			return $case;
		}
	}
	throw new RuntimeException( 'Missing fixture ' . $prefix );
}

function xf_prepare( string $prefix ): array {
	$fixtures = xf_report_fixtures();
	$case     = xf_case( $prefix );
	$form     = $case['facets_override'] ?? (string) $case['form_id'];
	$rows     = xf_report_rows( $fixtures['site']['forms'][ $form ]['facets'] );

	return array( $case, $rows, XFacets_Facet_Usage_Report::prepare( $rows, xf_gateway_response( $case, $rows ), $case['pins'] ?? array() ) );
}

function xf_row( array $report, int $facet_id ): array {
	foreach ( $report['rows'] as $row ) {
		if ( $facet_id === $row['facet_id'] ) {
			return $row;
		}
	}
	throw new RuntimeException( 'Missing row ' . $facet_id );
}

$tests = array();

$tests['every_R_case_reproduces_the_reference_suggestion'] = static function (): void {
	$checked = 0;
	foreach ( xf_report_fixtures()['report'] as $case ) {
		list( , , $report ) = xf_prepare( strtok( $case['id'], ' ' ) );
		xfacets_same( $case['expect']['suggestion'], $report['suggested_order'], $case['id'] );
		xfacets_same( null !== $case['expect']['suggestion'], $report['suggest'], $case['id'] . ': suggest flag' );
		++$checked;
	}
	xfacets_same( 8, $checked, 'Every R fixture (R01, R01b, R01c, R02–R06) must be replayed.' );
};

$tests['R01_rates_ties_and_the_search_slot'] = static function (): void {
	list( , , $report ) = xf_prepare( 'R01' );
	xfacets_same( 'ok', $report['state'], 'R01 is a fresh, consistent report with enough sessions.' );
	xfacets_same( array( 168, 167, 111, 169, 170, 171, 172, 193, 194 ), $report['current_order'], 'The current order is the configured rendered order, category facet excluded.' );
	xfacets_same( 3050, xf_row( $report, 171 )['rate_bp'], 'Color 61/200 must be 30.50%.' );
	xfacets_same( 0, xf_row( $report, 170 )['rate_bp'], 'A measured zero stays a measured 0, not "not measured".' );
	xfacets_same( 'measured', xf_row( $report, 170 )['status'], 'A zero-use facet is still measured.' );
	xfacets_same( array( 171, 111, 167, 172, 193, 169, 194, 170 ), array_column( $report['rows'], 'facet_id' ), 'Rows sort by rate descending, ties by current position.' );
	xfacets_same( 1, $report['facets'][0]['fixed'] ? 1 : 0, 'The Search facet is marked as fixed in the preview.' );
	xfacets_same( 2, xf_row( $report, 111 )['suggested_position'], 'Brand is suggested at position 2.' );
	xfacets_same( 3, xf_row( $report, 111 )['current_position'], 'Brand is currently at position 3.' );
};

$tests['R02_low_volume_reports_measures_without_a_suggestion'] = static function (): void {
	list( , , $report ) = xf_prepare( 'R02' );
	xfacets_same( 'insufficient', $report['state'], '99 eligible sessions are insufficient.' );
	xfacets_same( null, $report['suggested_order'], 'No suggestion below 100 sessions.' );
	xfacets_same( 5050, xf_row( $report, 111 )['rate_bp'], 'Measures remain visible.' );
	xfacets_same( 'insufficient', xf_row( $report, 111 )['status'], 'A facet under 100 sessions is flagged.' );
	xfacets_same( null, xf_row( $report, 111 )['suggested_position'], 'No suggested position without a suggestion.' );
};

$tests['R03_a_new_facet_is_measured_over_part_of_the_period_and_stays_unranked'] = static function (): void {
	list( , , $report ) = xf_prepare( 'R03' );
	xfacets_same( 'ok', $report['state'], 'R03 suggests.' );
	xfacets_same( 2, $report['revisions'], 'Two revisions are reported, not merged away.' );
	$row = xf_row( $report, 195 );
	xfacets_same( array( 30, 60, 5000, 'insufficient', true ), array( $row['used_sessions'], $row['eligible_sessions'], $row['rate_bp'], $row['status'], $row['partial'] ), 'The new facet keeps its own denominator.' );
	xfacets_same( 10, $row['suggested_position'], 'The insufficient new facet is appended last.' );
};

$tests['R04_inconsistent_rows_keep_raw_counts_without_a_rate_or_suggestion'] = static function (): void {
	list( , , $report ) = xf_prepare( 'R04' );
	xfacets_same( 'inconsistent', $report['state'], 'used > eligible must be inconsistent.' );
	xfacets_same( false, $report['suggest'], 'No suggestion for an inconsistent report.' );
	$row = xf_row( $report, 111 );
	xfacets_same( array( 160, 150, null, 'inconsistent' ), array( $row['used_sessions'], $row['eligible_sessions'], $row['rate_bp'], $row['status'] ), 'Raw counts stay; the gateway rate 10666 is not shown or clamped.' );
	xfacets_same( 111, $report['rows'][0]['facet_id'], 'The inconsistent row is listed first.' );
	xfacets_same( 2000, xf_row( $report, 171 )['rate_bp'], 'Consistent rows keep their rate.' );
};

$tests['R05_stale_and_R06_gap_day'] = static function (): void {
	list( , , $stale ) = xf_prepare( 'R05' );
	xfacets_same( array( 'stale', true, 3, null ), array( $stale['state'], $stale['stale'], $stale['missing_days'], $stale['suggested_order'] ), 'A stale report shows freshness and withholds the suggestion.' );
	list( , , $gap ) = xf_prepare( 'R06' );
	xfacets_same( array( 'ok', 1, '2026-09-25' ), array( $gap['state'], $gap['missing_days'], $gap['through'] ), 'A missing day is disclosed without blocking a fresh report.' );
};

$tests['no_data_is_never_a_measured_zero'] = static function (): void {
	$fixtures = xf_report_fixtures();
	$rows     = xf_report_rows( $fixtures['site']['forms']['84']['facets'] );
	$response = xf_gateway_response( xf_case( 'R01' ), $rows );
	$response = array_merge( $response, array( 'through' => null, 'missing_days' => 30, 'stale' => true, 'eligible_sessions' => 0, 'revisions' => 0, 'suggest' => false ) );
	foreach ( $response['rows'] as $index => $row ) {
		$response['rows'][ $index ] = array_merge( $row, array( 'used_sessions' => 0, 'eligible_sessions' => 0, 'rate_bp' => null, 'sufficient' => false ) );
	}
	$report = XFacets_Facet_Usage_Report::prepare( $rows, $response );
	xfacets_same( 'no_data', $report['state'], 'Zero eligible sessions is the no-data state, before staleness.' );
	xfacets_same( array( null ), array_values( array_unique( array_column( $report['rows'], 'rate_bp' ) ) ), 'No rate is shown without eligible sessions.' );
	xfacets_same( array( 'not_measured' ), array_values( array_unique( array_column( $report['rows'], 'status' ) ) ), 'Every facet is "not measured", not 0%.' );
	xfacets_false( in_array( 'no_data', XFacets_Facet_Usage_Report::EXPORTABLE_STATES, true ), 'No-data is not exportable.' );
};

$tests['a_gateway_suggest_false_is_never_overridden'] = static function (): void {
	$fixtures = xf_report_fixtures();
	$case     = xf_case( 'R01' );
	$rows     = xf_report_rows( $fixtures['site']['forms']['84']['facets'] );
	$response = array_merge( xf_gateway_response( $case, $rows ), array( 'suggest' => false ) );
	xfacets_same( null, XFacets_Facet_Usage_Report::prepare( $rows, $response )['suggested_order'], 'The plugin must not suggest when the gateway withholds.' );
};

$tests['preview_is_pure_and_does_not_reorder_the_input'] = static function (): void {
	$fixtures = xf_report_fixtures();
	$rows     = xf_report_rows( $fixtures['site']['forms']['84']['facets'] );
	$before   = $rows;
	$report   = XFacets_Facet_Usage_Report::prepare( $rows, xf_gateway_response( xf_case( 'R01' ), $rows ) );
	xfacets_same( $before, $rows, 'Preparing a preview must not change the form rows.' );
	xfacets_same( XFacets_Facet_Usage_Revision::revision( $rows ), $report['revision'], 'The revision is the current form revision.' );
	xfacets_same( '8fb9d8f3f7ec4dc8', $report['revision'], 'Form 84 keeps its golden revision.' );
};

$tests['suggester_matches_the_reference_for_pins_and_collisions'] = static function (): void {
	$fixtures = xf_report_fixtures();
	$rows     = xf_report_rows( $fixtures['site']['forms']['84']['facets'] );
	$usage    = array();
	foreach ( xf_gateway_response( xf_case( 'R01' ), $rows )['rows'] as $row ) {
		$usage[ $row['facet_id'] ] = $row;
	}
	xfacets_same( array( 172, 168, 111, 171, 167, 193, 169, 194, 170 ), XFacets_Facet_Order_Suggester::suggest( $rows, $usage, array( 172 => 1 ) ), 'An explicit pin at 1 moves the Search slot to the next free position.' );
	xfacets_same( array( 168, 111, 171, 167, 172, 193, 169, 194, 170 ), XFacets_Facet_Order_Suggester::suggest( $rows, $usage, array( 999 => 1 ) ), 'A pin for a facet that is not rendered is ignored.' );
	xfacets_same( array( 168, 111, 171, 167, 172, 193, 169, 194, 170 ), XFacets_Facet_Order_Suggester::suggest( array_reverse( $rows ), $usage ), 'Input order never changes the suggestion.' );
	xfacets_same( array(), XFacets_Facet_Order_Suggester::suggest( array(), array() ), 'An empty form yields an empty order.' );
};

$tests['ties_follow_configured_order_not_facet_id'] = static function (): void {
	$fixtures = xf_report_fixtures();
	$rows     = xf_report_rows( $fixtures['site']['forms']['84']['facets'] );
	foreach ( $rows as $index => $row ) {
		// Swap rating (172) and stock (193): both are in the 10% bucket in R01.
		if ( 172 === $row['id'] || 193 === $row['id'] ) {
			$rows[ $index ]['order'] = 172 === $row['id'] ? 8 : 7;
		}
	}
	$report = XFacets_Facet_Usage_Report::prepare( $rows, xf_gateway_response( xf_case( 'R01' ), $rows ) );
	xfacets_same( array( 168, 111, 171, 167, 193, 172, 169, 194, 170 ), $report['suggested_order'], 'An equal bucket keeps the configured order, whatever the facet IDs.' );
	xfacets_same( '8fb9d8f3f7ec4dc8', $report['revision'], 'A position-only change keeps the revision.' );
};

$tests['csv_exports_the_visible_aggregates_safely'] = static function (): void {
	list( , , $report ) = xf_prepare( 'R04' );
	$report['rows'][1]['title'] = '=HYPERLINK("http://example.invalid")';
	$csv   = XFacets_Facet_Usage_Report::csv( $report, array( 'lang' => 'en', 'form_id' => 84, 'form' => '+Default', 'category_id' => 21, 'category' => 'Phones, "new"' ) );
	$lines = array_map( 'str_getcsv', explode( "\n", trim( $csv ) ) );
	xfacets_same( XFacets_Facet_Usage_Report::CSV_COLUMNS, $lines[0], 'The header is the documented column list.' );
	xfacets_same( 1 + count( $report['rows'] ), count( $lines ), 'One line per visible facet row.' );
	$first = array_combine( XFacets_Facet_Usage_Report::CSV_COLUMNS, $lines[1] );
	xfacets_same( array( '111', '160', '150', '', 'inconsistent', '' ), array( $first['facet_id'], $first['used_sessions'], $first['eligible_sessions'], $first['usage_rate_percent'], $first['row_status'], $first['suggested_position'] ), 'The inconsistent row exports raw counts, no rate and no suggestion.' );
	xfacets_same( array( "'+Default", 'Phones, "new"', 'inconsistent', '2026-09-25', 'no' ), array( $first['form'], $first['category'], $first['report_status'], $first['data_through'], $first['stale'] ), 'Context cells are exported and neutralized.' );
	$second = array_combine( XFacets_Facet_Usage_Report::CSV_COLUMNS, $lines[2] );
	xfacets_same( "'=HYPERLINK(\"http://example.invalid\")", $second['facet'], 'A formula-like title is neutralized.' );
	xfacets_same( '20.00', $second['usage_rate_percent'], 'Rates export with two decimals from basis points.' );
};

xfacets_run( $tests, 'facet usage report' );

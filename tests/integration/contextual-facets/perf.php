<?php
/**
 * XFT-213 performance gate (plan §3.4, decision Q3) on a FRESH facet-usage runtime:
 *
 *   tests/integration/facet-usage/runtime.sh up
 *   tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/contextual-facets/perf.php
 *
 * Builds a synthetic `product_cat` tree (PERF → 30 children → 49 leaves each: 1500 branch terms
 * under the pin) with 5000 products (every 7th in two branches), connects the runtime to its
 * gateway and runs one full sync. Then, with a search query active (`xfacets_q`), it measures
 * real REST refinements (`rest_do_request()`, object cache flushed before each, so no response
 * or term cache is reused):
 *
 *   A  over budget, managed configured: pin PERF  → WordPress with `query_budget`
 *   A2 over budget, a child selected               → WordPress with `query_budget`
 *   B  the same queries on a WordPress-mode site  (the fallback engine alone)
 *   C  plain WordPress baseline: the search without any pin
 *   D  just under budget: pin one child (50 terms) → managed, compared with WordPress
 *
 * Gate: p95 of A and A2 below 1.0 s for the time the REST circuit measures (`XFacets_Page_Facets::query()`,
 * the controller's `$elapsed`; the full `rest_do_request()` time, HTML included, is reported too), and D identical (count, first page by price, contextual
 * rows) on both engines. Writes `perf.json` to `$XFT213_EVIDENCE_DIR` when set.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Facet_Context' ) ) {
	fwrite( STDERR, "Run this through runtime.sh wp eval-file in the integration runtime.\n" );
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

const XFT213_PERF_CHILDREN = 30;
const XFT213_PERF_LEAVES   = 49;
const XFT213_PERF_PRODUCTS = 5000;
const XFT213_PERF_RUNS     = 15;

add_filter( 'xfacets_search_products_rate_limit', static fn() => array( 'limit' => 100000, 'window' => 60 ) );
add_action(
	'xfacets_after_product_search',
	static function ( $search ) {
		$GLOBALS['xft213_search']    = $search;
		// The last step of `XFacets_Page_Facets::query()`: hydration and analytics included.
		$GLOBALS['xft213_t']['done'] = microtime( true );
	},
	PHP_INT_MAX
);

add_filter(
	'rest_request_before_callbacks',
	static function ( $response ) {
		$GLOBALS['xft213_t']['start'] = microtime( true );
		return $response;
	}
);

// Split point: the engine query is done; facet hydration, the values filter and analytics follow.
add_action(
	'xfacets_after_page_facets_query',
	static function () {
		$GLOBALS['xft213_t']['engine'] = microtime( true );
	}
);

wp_set_current_user( (int) get_user_by( 'login', 'xft141-admin' )->ID );
xfacets_true( ! get_option( 'xft213_int_fixture' ), 'Run the performance gate on a fresh runtime, not next to the scenario fixture.' );
$xft213_resume = get_option( 'xft213_perf_fixture' );

$xft213_started = microtime( true );
if ( ! $xft213_resume ) :
wp_defer_term_counting( true );
$xft213_root   = (int) wp_insert_term( 'XFT-213 PERF', 'product_cat', array( 'slug' => 'xft213-perf' ) )['term_id'];
$xft213_leaves = array();
for ( $c = 0; $c < XFT213_PERF_CHILDREN; $c++ ) {
	$child = (int) wp_insert_term( 'XFT-213 perf ' . $c, 'product_cat', array( 'slug' => 'xft213-perf-c' . $c, 'parent' => $xft213_root ) )['term_id'];
	for ( $l = 0; $l < XFT213_PERF_LEAVES; $l++ ) {
		$xft213_leaves[ $c ][] = (int) wp_insert_term( 'XFT-213 perf ' . $c . '-' . $l, 'product_cat', array( 'slug' => 'xft213-perf-c' . $c . '-' . $l, 'parent' => $child ) )['term_id'];
	}
}
for ( $n = 0; $n < XFT213_PERF_PRODUCTS; $n++ ) {
	$c       = $n % XFT213_PERF_CHILDREN;
	$terms   = array( $xft213_leaves[ $c ][ intdiv( $n, XFT213_PERF_CHILDREN ) % XFT213_PERF_LEAVES ] );
	if ( 0 === $n % 7 ) {
		$terms[] = $xft213_leaves[ ( $c + 1 ) % XFT213_PERF_CHILDREN ][ $n % XFT213_PERF_LEAVES ];
	}
	$product = new WC_Product_Simple();
	$product->set_name( 'XFT213 Perf xftperf ' . $n );
	$product->set_sku( 'xft213-perf-' . $n );
	$product->set_regular_price( (string) ( $n + 1 ) );
	$product->set_status( 'publish' );
	$product->set_category_ids( $terms );
	$product->save();
}
wp_defer_term_counting( false );
endif;
$xft213_fixture_seconds = microtime( true ) - $xft213_started;

if ( $xft213_resume ) {
	$xft213_form = (int) $xft213_resume['form'];
	$xft213_pin  = (int) $xft213_resume['pin'];
	$xft213_sub  = (int) $xft213_resume['sub'];
} else {
$xft213_form = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'XFT-213 perf' ), true );
$xft213_facet = static function ( string $slug, array $meta ) use ( $xft213_form ): int {
	$id = (int) wp_insert_post( array( 'post_type' => 'xfacets_facet', 'post_status' => 'publish', 'post_title' => $slug, 'post_name' => $slug ), true );
	foreach ( $meta + array( '_form_id' => $xft213_form ) as $key => $value ) {
		update_post_meta( $id, $key, $value );
	}
	return $id;
};
$xft213_pin = $xft213_facet( 'xft213-perf-pin', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'taxonomy', '_source_value' => 'product_cat', '_show_when' => 'hidden', '_order' => '0', '_include_descendants' => '1' ) );
$xft213_sub = $xft213_facet( 'xft213-perf-sub', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'taxonomy', '_source_value' => 'product_cat', '_show_when' => 'always', '_order' => '1', '_context_source_facet' => (string) $xft213_pin ) );
update_option( 'xft213_perf_fixture', array( 'form' => $xft213_form, 'pin' => $xft213_pin, 'sub' => $xft213_sub ), false );
}
update_option( 'xfacets_default_filter_form_id', $xft213_form );
update_option( 'xfacets_initial_form_setup', true );

// Managed Main through the simulated control plane, then one full sync.
xft_int_update_boundary_state( array( 'slot' => 1, 'revision' => 7, 'dpa_status' => 'accepted_current', 'gateway_fault' => null, 'control_plane_fault' => null, 'product_limit' => 10000 ) );
$xft213_settings         = get_option( 'xfacets_settings', array() );
$xft213_settings         = is_array( $xft213_settings ) ? $xft213_settings : array();
$xft213_settings['auth'] = array( 'licence_key' => 'synthetic-licence-key', 'licence_secret' => 'synthetic-licence-secret' );
$xft213_settings['general']['product']['filter_mode'] = 'elastic-search';
update_option( 'xfacets_settings', $xft213_settings );
update_option( XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION, 'synthetic-installation-xft213-perf1', false );
$xft213_slots = XFacets_Index_Slot_Datastore::instance();
xfacets_true( $xft213_slots->acquire_lock(), 'The index-slot lock is held elsewhere.' );
try {
	$xft213_slots->create( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION, \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xft_int_assignment_payload( 1, 7 ) )->serialized() );
} finally {
	$xft213_slots->release_lock();
}
xfacets()->gateway_client->flush_entitlement();
$xft213_sync = microtime( true );
if ( ! get_option( 'xft213_perf_synced' ) ) {
	WP_CLI::runcommand( 'xfacets index rebuild --yes --force', array( 'launch' => false, 'exit_error' => true ) );
	update_option( 'xft213_perf_synced', 1, false );
}
$xft213_sync_seconds = microtime( true ) - $xft213_sync;

function xft213_mode( string $mode ): void {
	$settings = get_option( 'xfacets_settings' );
	$settings['general']['product']['filter_mode'] = $mode;
	update_option( 'xfacets_settings', $settings );
}

/** One REST refinement, cold object cache; returns timing, engine, count, page-1 IDs and rows. */
function xft213_perf_refine( array $query ): array {
	// A cold object cache, as a site without a persistent one starts each request, with the
	// autoloaded options primed as bootstrap would have loaded them.
	wp_cache_flush();
	wp_load_alloptions();
	$_GET     = $query;
	$_REQUEST = $query;
	$GLOBALS['xft213_search'] = null;
	$GLOBALS['xft213_t']      = array();
	$request  = new WP_REST_Request( 'GET', '/xfacets/v1/search/products' );
	$request->set_query_params( $query );
	$started  = microtime( true );
	$response = rest_do_request( $request );
	$elapsed  = microtime( true ) - $started;
	xfacets_same( 200, $response->get_status(), 'REST refinement failed: ' . wp_json_encode( $response->get_data() ) );
	$data = (array) $response->get_data();
	preg_match_all( '/\bpost-(\d+)\b/', (string) ( $data['html'] ?? '' ), $ids );
	$rows = array();
	foreach ( (array) ( $data['facets']['xft213-perf-sub']['values'] ?? array() ) as $row ) {
		$rows[ (string) $row['slug'] ] = (int) $row['count'];
	}
	ksort( $rows );
	return array(
		'seconds' => $elapsed,
		// What the REST circuit times (the controller's `$elapsed` around `XFacets_Page_Facets::query()`),
		// bounded from above: from the controller callback's start to the end of the query.
		'query_seconds' => ( $GLOBALS['xft213_t']['done'] ?? $started + $elapsed ) - ( $GLOBALS['xft213_t']['start'] ?? $started ),
		'engine_seconds' => ( $GLOBALS['xft213_t']['engine'] ?? $started + $elapsed ) - ( $GLOBALS['xft213_t']['start'] ?? $started ),
		'engine'  => $GLOBALS['xft213_search']['engine'] ?? null,
		'reason'  => $GLOBALS['xft213_search']['fallback_reason'] ?? null,
		'count'   => (int) ( $data['count'] ?? -1 ),
		'ids'     => array_values( array_unique( array_map( 'intval', $ids[1] ) ) ),
		'rows'    => $rows,
	);
}

/** Two warm-up runs, then XFT213_PERF_RUNS measured; p50/p95 in ms and the last result. */
function xft213_perf_measure( string $label, array $query, string $engine, string $reason ): array {
	$times   = array();
	$circuit = array();
	$engine_ms = array();
	$last    = null;
	for ( $i = 0; $i < XFT213_PERF_RUNS + 2; $i++ ) {
		$last = xft213_perf_refine( $query );
		xfacets_same( array( $engine, $reason ), array( $last['engine'], $last['reason'] ), "$label: engine and reason." );
		if ( $i >= 2 ) {
			$times[]   = $last['seconds'] * 1000;
			$circuit[] = $last['query_seconds'] * 1000;
			$engine_ms[] = $last['engine_seconds'] * 1000;
		}
	}
	sort( $times );
	sort( $circuit );
	sort( $engine_ms );
	$pick = static fn( array $list, float $q ) => round( $list[ (int) min( count( $list ) - 1, ceil( $q * count( $list ) ) - 1 ) ], 1 );
	return array(
		'label'          => $label,
		'engine'         => $engine,
		'reason'         => $reason,
		'p50_ms'         => $pick( $circuit, 0.5 ),
		'p95_ms'         => $pick( $circuit, 0.95 ),
		'engine_p50_ms'  => $pick( $engine_ms, 0.5 ),
		'engine_p95_ms'  => $pick( $engine_ms, 0.95 ),
		'rest_p50_ms'    => $pick( $times, 0.5 ),
		'rest_p95_ms'    => $pick( $times, 0.95 ),
		'rest_max_ms'    => round( end( $times ), 1 ),
		'runs'           => count( $times ),
		'count'          => $last['count'],
		'rows'           => count( $last['rows'] ),
		'result'         => $last,
	);
}

$search = array( 'xfacets_q' => 'xftperf', 'f_sort' => 'price-asc' );
$over   = $search + array( 'f_xft213-perf-pin' => array( 'xft213-perf' ) );
$over2  = $over + array( 'f_xft213-perf-sub' => array( 'xft213-perf-c0' ) );
$under  = $search + array( 'f_xft213-perf-pin' => array( 'xft213-perf-c0' ) );

// The over-budget metrics, from the client-side replica on the exact final body.
$req = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
$req->limit = 16;
$req->search = 'xftperf';
$pin = xfacets_factory_create_facet( $xft213_pin );
$sub = xfacets_factory_create_facet( $xft213_sub );
$pin->selected_values = array( 'xft213-perf' );
$req->facets = array( $pin, $sub );
( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $req );
$over_metrics = XFacets_Query_DSL_Budget::check( xfacets()->gateway_client->encode_search_envelope( $req->query_dsl_body, xfacets_get_current_catalog_language() ) );
$req2 = clone $req;
$pin2 = xfacets_factory_create_facet( $xft213_pin );
$pin2->selected_values = array( 'xft213-perf-c0' );
$req2->facets = array( $pin2, xfacets_factory_create_facet( $xft213_sub ) );
$req2->query_dsl_body = array();
( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $req2 );
$under_metrics = XFacets_Query_DSL_Budget::check( xfacets()->gateway_client->encode_search_envelope( $req2->query_dsl_body, xfacets_get_current_catalog_language() ) );

$results = array();
$results['A']  = xft213_perf_measure( 'A over budget (pin PERF), managed configured', $over, 'wordpress', 'query_budget' );
$results['A2'] = xft213_perf_measure( 'A2 over budget, child c0 selected', $over2, 'wordpress', 'query_budget' );
$results['D_managed'] = xft213_perf_measure( 'D just under budget (pin c0), managed', $under, 'managed', 'none' );
xft213_mode( 'wp-query' );
$results['B']  = xft213_perf_measure( 'B pin PERF on a WordPress-mode site', $over, 'wordpress', 'filter_mode' );
$results['B2'] = xft213_perf_measure( 'B2 child c0 selected on a WordPress-mode site', $over2, 'wordpress', 'filter_mode' );
$results['C']  = xft213_perf_measure( 'C plain WordPress search, no pin', $search, 'wordpress', 'filter_mode' );
$results['D_wordpress'] = xft213_perf_measure( 'D just under budget (pin c0), WordPress', $under, 'wordpress', 'filter_mode' );
xft213_mode( 'elastic-search' );

$tests = array(
	'fixture size and the over-budget verdict' => function () use ( $over_metrics, $under_metrics, $results ) {
		xfacets_same( XFT213_PERF_CHILDREN * ( 1 + XFT213_PERF_LEAVES ), count( get_term_children( (int) get_term_by( 'slug', 'xft213-perf', 'product_cat' )->term_id, 'product_cat' ) ), 'Branch terms under the pin.' );
		xfacets_same( XFT213_PERF_PRODUCTS, $results['C']['count'], 'Products matched by the search.' );
		xfacets_same( array( false, 'budget' ), array( $over_metrics['fits'], $over_metrics['kind'] ), 'The PERF pin must be over budget.' );
		xfacets_true( $under_metrics['fits'], 'The c0 pin must fit.' );
	},
	'the over-budget fallback equals the WordPress engine' => function () use ( $results ) {
		foreach ( array( array( 'A', 'B' ), array( 'A2', 'B2' ) ) as list( $fallback, $wp ) ) {
			foreach ( array( 'count', 'ids', 'rows' ) as $key ) {
				xfacets_same( $results[ $wp ]['result'][ $key ], $results[ $fallback ]['result'][ $key ], "$fallback vs $wp: $key." );
			}
		}
	},
	'just under budget, managed and WordPress agree' => function () use ( $results ) {
		foreach ( array( 'count', 'ids', 'rows' ) as $key ) {
			xfacets_same( $results['D_wordpress']['result'][ $key ], $results['D_managed']['result'][ $key ], "D: $key." );
		}
	},
	'gate: over-budget REST p95 below 1.0 s' => function () use ( $results ) {
		xfacets_true( $results['A']['p95_ms'] < 1000, 'A p95 is ' . $results['A']['p95_ms'] . ' ms.' );
		xfacets_true( $results['A2']['p95_ms'] < 1000, 'A2 p95 is ' . $results['A2']['p95_ms'] . ' ms.' );
	},
);

register_shutdown_function(
	static function () use ( $results, $over_metrics, $under_metrics, $xft213_fixture_seconds, $xft213_sync_seconds ) {
		$dir = getenv( 'XFT213_EVIDENCE_DIR' );
		$summary = array();
		foreach ( $results as $key => $result ) {
			unset( $result['result']['ids'] );
			$summary[ $key ] = $result;
		}
		$evidence = array(
			'fixture'        => array( 'branch_terms' => XFT213_PERF_CHILDREN * ( 1 + XFT213_PERF_LEAVES ), 'products' => XFT213_PERF_PRODUCTS, 'search' => 'xftperf', 'build_seconds' => round( $xft213_fixture_seconds, 1 ), 'sync_seconds' => round( $xft213_sync_seconds, 1 ) ),
			'over_budget'    => $over_metrics,
			'under_budget'   => $under_metrics,
			'results'        => $summary,
		);
		foreach ( $summary as $key => $r ) {
			printf( "%-12s engine p50 %6.1f p95 %6.1f | query p50 %7.1f p95 %7.1f | REST p50 %7.1f p95 %7.1f | count %d rows %d\n", $key, $r['engine_p50_ms'], $r['engine_p95_ms'], $r['p50_ms'], $r['p95_ms'], $r['rest_p50_ms'], $r['rest_p95_ms'], $r['count'], $r['rows'] );
		}
		if ( is_string( $dir ) && '' !== $dir && is_dir( $dir ) ) {
			file_put_contents( $dir . '/perf.json', wp_json_encode( $evidence, JSON_PRETTY_PRINT ) . "\n" );
		}
	}
);

xfacets_run( $tests, 'XFT-213 performance gate' );

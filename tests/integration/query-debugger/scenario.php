<?php
/**
 * XFT-81 Query Debugger in a real WordPress runtime: capture, Run, Check product, access, failure
 * paths and side effects, against the real gateway client, es-gateway and Elasticsearch.
 *
 * Run on a fresh facet-usage runtime (see README.md in this directory):
 *
 *   tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/query-debugger/scenario.php
 *
 * Real: WordPress, WooCommerce products and variations, the facet storage, the page and REST
 * listings, the Query Debugger route, the gateway client, full sync and es-gateway on a throwaway
 * Elasticsearch. Simulated: the control plane and DNS/TLS (network-boundary.php). All data is
 * synthetic with `xft81-` names. The run leaves the fixture for `browser.mjs`.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Query_Debugger' ) ) {
	fwrite( STDERR, "Run this through runtime.sh wp eval-file in the integration runtime.\n" );
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

const XFT81_ATTRIBUTES = array(
	'color' => array( 'Colour', array( 'Blue', 'Red' ) ),
	'brand' => array( 'Brand', array( 'Acme', 'Zeta' ) ),
);

function xft81_register_attributes(): void {
	foreach ( XFT81_ATTRIBUTES as $key => list( $label ) ) {
		$taxonomy = 'pa_xft81-' . $key;
		if ( ! taxonomy_exists( $taxonomy ) ) {
			register_taxonomy( $taxonomy, array( 'product' ), array( 'hierarchical' => false, 'label' => $label, 'query_var' => true, 'public' => true ) );
		}
	}
}

function xft81_term( string $key, string $value ): int {
	$taxonomy = 'pa_xft81-' . $key;
	$term     = get_term_by( 'name', $value, $taxonomy );
	return $term instanceof WP_Term ? (int) $term->term_id : (int) wp_insert_term( $value, $taxonomy )['term_id'];
}

function xft81_attribute( string $key, array $values, bool $variation = false ): WC_Product_Attribute {
	$taxonomy = 'pa_xft81-' . $key;
	$object   = new WC_Product_Attribute();
	$object->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
	$object->set_name( $taxonomy );
	$object->set_options( array_map( static fn( $value ) => xft81_term( $key, $value ), $values ) );
	$object->set_visible( true );
	$object->set_variation( $variation );
	return $object;
}

function xft81_simple( string $sku, string $name, float $price, string $color, string $brand, int $category, array $changes = array() ): int {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_sku( $sku );
	$product->set_regular_price( (string) $price );
	$product->set_status( $changes['status'] ?? 'publish' );
	$product->set_catalog_visibility( $changes['visibility'] ?? 'visible' );
	$product->set_category_ids( array( $category ) );
	$product->set_attributes( array( xft81_attribute( 'color', array( $color ) ), xft81_attribute( 'brand', array( $brand ) ) ) );
	return (int) $product->save();
}

function xft81_facet( int $form, string $slug, string $title, array $meta ): int {
	$id = wp_insert_post( array( 'post_type' => 'xfacets_facet', 'post_status' => 'publish', 'post_title' => $title, 'post_name' => $slug ), true );
	xfacets_false( is_wp_error( $id ), 'A facet fixture could not be created.' );
	foreach ( $meta + array( '_form_id' => $form ) as $key => $value ) {
		update_post_meta( (int) $id, $key, $value );
	}
	return (int) $id;
}

/** The synthetic catalogue, form, pages and users; idempotent per runtime. */
function xft81_fixture(): array {
	$existing = get_option( 'xft81_int_fixture' );
	if ( is_array( $existing ) ) {
		xft81_register_attributes();
		return $existing;
	}
	foreach ( XFT81_ATTRIBUTES as $key => list( $label ) ) {
		$created = wc_create_attribute( array( 'name' => $label, 'slug' => 'xft81-' . $key, 'type' => 'select', 'order_by' => 'menu_order', 'has_archives' => false ) );
		xfacets_false( is_wp_error( $created ), 'An attribute could not be created.' );
	}
	delete_transient( 'wc_attribute_taxonomies' );
	WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
	xft81_register_attributes();
	$category = (int) wp_insert_term( 'XFT-81 shirts', 'product_cat', array( 'slug' => 'xft81-shirts' ) )['term_id'];

	$ids = array();
	for ( $i = 1; $i <= 14; $i++ ) {
		$sku         = sprintf( 'XFT81-B%02d', $i );
		$ids[ $sku ] = xft81_simple( $sku, 'XFT-81 blue shirt ' . $i, 9.0 + $i, 'Blue', 'Zeta', $category );
	}
	$ids['XFT81-RED-ACME']  = xft81_simple( 'XFT81-RED-ACME', 'XFT-81 red acme shirt', 11.5, 'Red', 'Acme', $category );
	$ids['XFT81-BLUE-ACME'] = xft81_simple( 'XFT81-BLUE-ACME', 'XFT-81 blue acme shirt', 12.5, 'Blue', 'Acme', $category );
	$ids['XFT81-DRAFT']     = xft81_simple( 'XFT81-DRAFT', 'XFT-81 draft shirt', 13.5, 'Blue', 'Zeta', $category, array( 'status' => 'draft' ) );
	$ids['XFT81-STALE']     = xft81_simple( 'XFT81-STALE', 'XFT-81 later hidden shirt', 9.5, 'Blue', 'Zeta', $category );

	$variable = new WC_Product_Variable();
	$variable->set_name( 'XFT-81 variable shirt' );
	$variable->set_sku( 'XFT81-VAR' );
	$variable->set_status( 'publish' );
	$variable->set_category_ids( array( $category ) );
	$variable->set_attributes( array( xft81_attribute( 'color', array( 'Blue', 'Red' ), true ), xft81_attribute( 'brand', array( 'Zeta' ) ) ) );
	$ids['XFT81-VAR'] = (int) $variable->save();
	foreach ( array( 'XFT81-VAR-BLUE' => array( 'blue', 'publish' ), 'XFT81-VAR-RED' => array( 'red', 'publish' ), 'XFT81-VAR-OFF' => array( 'red', 'private' ) ) as $sku => list( $color, $status ) ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $ids['XFT81-VAR'] );
		$variation->set_sku( $sku );
		$variation->set_regular_price( '14.75' );
		$variation->set_status( $status );
		$variation->set_attributes( array( 'pa_xft81-color' => $color ) );
		$ids[ $sku ] = (int) $variation->save();
	}
	WC_Product_Variable::sync( $ids['XFT81-VAR'] );

	$form   = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'XFT-81 Filters' ), true );
	$facets = array(
		'color' => xft81_facet( $form, 'xft81-color', 'Colour', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'product_attribute', '_source_value' => 'pa_xft81-color', '_show_when' => 'always', '_order' => '0' ) ),
		'brand' => xft81_facet( $form, 'xft81-brand', 'Brand', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'product_attribute', '_source_value' => 'pa_xft81-brand', '_show_when' => 'always', '_order' => '1' ) ),
	);
	update_option( 'xfacets_default_filter_form_id', $form );
	update_option( 'xfacets_initial_form_setup', true );
	update_option( 'woocommerce_catalog_columns', 4 );
	update_option( 'woocommerce_catalog_rows', 3 );

	$page = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'xft81-listing', 'post_name' => 'xft81-listing', 'post_content' => '[xfacets_filter_form][xfacets_search_results]' ), true );
	$shop = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Shop', 'post_name' => 'shop' ), true );
	update_option( 'woocommerce_shop_page_id', $shop );

	$users = array();
	foreach ( array( 'xft81-manager' => 'shop_manager', 'xft81-subscriber' => 'subscriber' ) as $login => $role ) {
		$users[ $login ] = (int) wp_insert_user( array( 'user_login' => $login, 'user_pass' => 'synthetic-xft81-password', 'user_email' => $login . '@xft81.invalid', 'role' => $role ) );
	}

	$fixture = array( 'ids' => $ids, 'form' => $form, 'facets' => $facets, 'page' => $page, 'shop' => $shop, 'category' => $category, 'users' => $users );
	update_option( 'xft81_int_fixture', $fixture, false );
	return $fixture;
}

/** A temporary must-use plugin in this runtime only: a final filter switched by an option. */
function xft81_install_hook(): void {
	$path = WP_CONTENT_DIR . '/mu-plugins/xft81-dsl-hook.php';
	if ( is_file( $path ) ) {
		return;
	}
	// Written after this process loaded its must-use plugins, so it is also included below.
	file_put_contents(
		$path,
		"<?php\n// XFT-81 runtime-only fixture: a customer final filter switched by an option. Never install on a real site.\n"
		. "add_filter( 'xfacets_search_query_dsl', static function ( \$body ) {\n"
		. "\tif ( 'custom' !== get_option( 'xft81_dsl_hook' ) ) { return \$body; }\n"
		. "\t\$body['post_filter']['bool']['must'][] = array( 'range' => array( 'price.current' => array( 'lte' => 20 ) ) );\n"
		. "\treturn \$body;\n} );\n"
	);
	include $path;
}

function xft81_mode( string $mode ): void {
	$settings = get_option( 'xfacets_settings', array() );
	$settings['general']['product']['filter_mode'] = $mode;
	update_option( 'xfacets_settings', $settings );
}

function xft81_as( string $login ): void {
	$user = get_user_by( 'login', $login );
	wp_set_current_user( $user ? (int) $user->ID : 0 );
}

/** One REST refinement, as the Vue app sends it on an enabled page. */
function xft81_refine( array $query, bool $debug = true ): array {
	XFacets_Query_Debugger::reset();
	$query   = $query + ( $debug ? array( 'xfacets_debug' => '1' ) : array() );
	$_GET    = $query;
	$_REQUEST = $query;
	$request = new WP_REST_Request( 'GET', '/xfacets/v1/search/products' );
	$request->set_query_params( $query );
	$response = rest_do_request( $request );
	return array( 'status' => $response->get_status(), 'data' => (array) $response->get_data(), 'headers' => $response->get_headers() );
}

/** One Query Debugger action through the real route. */
function xft81_action( array $payload, ?string $nonce = null ): array {
	$_GET     = array( 'xfacets_debug' => '1' );
	$_REQUEST = $_GET;
	$request  = new WP_REST_Request( 'POST', '/xfacets/v1/debug/query' );
	$request->set_query_params( $_GET );
	$request->set_header( 'X-WP-Nonce', $nonce ?? wp_create_nonce( 'wp_rest' ) );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( (string) wp_json_encode( $payload ) );
	$response = rest_do_request( $request );
	return array( 'status' => $response->get_status(), 'data' => $response->get_data(), 'headers' => $response->get_headers() );
}

function xft81_sealed( array $receipt ): array {
	return array( 'payload' => $receipt['payload'], 'proof' => $receipt['proof'] );
}

/** Gateway exchanges recorded by the network boundary since a given line. */
function xft81_http( int $from = 0 ): array {
	$lines = file( XFT_INT_STATE_DIR . '/http.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ?: array();
	return array_map( static fn( $line ) => json_decode( $line, true ), array_slice( $lines, $from ) );
}

function xft81_http_count(): int {
	return count( file( XFT_INT_STATE_DIR . '/http.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ?: array() );
}

/** Reset the per-minute action budget between scenarios (a runtime-only shortcut). */
function xft81_reset_rate(): void {
	delete_transient( 'xfacets_debug_rate_' . get_current_blog_id() . '_' . get_current_user_id() );
}

function xft81_evidence( string $name, $data ): void {
	$dir = getenv( 'XFT81_EVIDENCE_DIR' );
	if ( $dir && is_dir( $dir ) ) {
		file_put_contents( rtrim( $dir, '/' ) . '/' . $name . '.json', wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

xft81_as( 'xft141-admin' );
$GLOBALS['xft81'] = xft81_fixture();
xft81_install_hook();
update_option( 'xft81_dsl_hook', 'none' );

// Managed Main through the simulated control plane, then the real full sync.
if ( ! get_option( 'xft81_int_synced' ) ) {
	xft_int_update_boundary_state( array( 'slot' => 1, 'revision' => 7, 'dpa_status' => 'accepted_current', 'gateway_fault' => null, 'control_plane_fault' => null ) );
	$settings         = get_option( 'xfacets_settings', array() );
	$settings         = is_array( $settings ) ? $settings : array();
	$settings['auth'] = array( 'licence_key' => 'synthetic-licence-key', 'licence_secret' => 'synthetic-licence-secret' );
	update_option( 'xfacets_settings', $settings );
	update_option( XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION, 'synthetic-installation-xft81-0001', false );
	// One fenced create of the assignment bytes, as the coordinated environment action stores them.
	$slots = XFacets_Index_Slot_Datastore::instance();
	xfacets_true( $slots->acquire_lock(), 'The index-slot lock is held elsewhere.' );
	try {
		$stored = $slots->create( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION, \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xft_int_assignment_payload( 1, 7 ) )->serialized() );
	} finally {
		$slots->release_lock();
	}
	xfacets_true( in_array( $stored, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true ), 'The Main assignment fixture was rejected: ' . $stored );
	xfacets()->gateway_client->flush_entitlement();
	xft81_mode( 'elastic-search' );
	WP_CLI::runcommand( 'xfacets index rebuild --yes --force', array( 'launch' => false, 'exit_error' => true ) );
	// Hidden after the sync, without processing the queued resync: the index still lists it.
	$stale = wc_get_product( $GLOBALS['xft81']['ids']['XFT81-STALE'] );
	$stale->set_catalog_visibility( 'hidden' );
	$stale->save();
	update_option( 'xft81_int_synced', true );
}
xft81_mode( 'elastic-search' );

$GLOBALS['xft81_capture'] = null;
$selection = array( 'f_xft81-color' => array( 'blue' ), 'f_xft81-brand_excluded' => array( 'acme' ), 'f_limit' => '12', 'f_page' => '1', 'f_sort' => 'price' );

$tests = array();

$tests['an_enabled_refinement_captures_the_exact_transmitted_body'] = static function () use ( $selection ): void {
	xft81_as( 'xft141-admin' );
	$before   = xft81_http_count();
	$response = xft81_refine( $selection );
	$receipt  = $response['data']['debugger'] ?? null;
	xfacets_same( 200, $response['status'], 'The refinement failed.' );
	xfacets_true( is_array( $receipt ) && is_string( $receipt['proof'] ?? null ), 'An enabled refinement carried no signed capture.' );
	$capture = $receipt['capture'];
	$GLOBALS['xft81_capture'] = $receipt;
	xft81_evidence( 'capture-refinement', $capture );

	xfacets_same( array( 'gateway', 'managed', 'rest', 1, 'Main', xfacets_get_current_catalog_language(), false ), array( $capture['execution']['path'], $capture['execution']['served_by'], $capture['surface'], $capture['slot'], $capture['slot_label'], $capture['language'], $capture['customized'] ), 'The capture provenance is wrong.' );
	xfacets_true( 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{7,63}$/', (string) $capture['execution']['request_id'] ), 'No gateway request ID was recorded.' );
	$searches = array_values( array_filter( xft81_http( $before ), static fn( $e ) => 'gateway' === $e['kind'] && '/api/v1/search' === $e['path'] ) );
	xfacets_count( 1, $searches, 'The refinement did not transmit exactly one search.' );
	xfacets_same( $searches[0]['body']['body'], json_decode( $capture['final'], true ), 'The captured final body differs from the transmitted body.' );
	xfacets_same( array( 'blue' ), $capture['selection']['facets']['xft81-color']['include'], 'The selection was not normalized.' );
	xfacets_same( array( 'acme' ), $capture['selection']['facets']['xft81-brand']['exclude'], 'The exclusion was not normalized.' );
	xfacets_true( $capture['render']['observed'], 'The rendered products were not observed.' );
	// The product hidden after the sync is still returned by the index but never rendered.
	$stale = $GLOBALS['xft81']['ids']['XFT81-STALE'];
	xfacets_true( in_array( $stale, $capture['result']['ids'], true ) && in_array( $stale, $capture['render']['loop_ids'], true ), 'The stale product was not returned and looped.' );
	xfacets_same( array_values( array_diff( $capture['result']['ids'], array( $stale ) ) ), $capture['render']['rendered_ids'], 'Rendered products differ from the returned visible ones.' );
	xfacets_same( 'private, no-store', $response['headers']['Cache-Control'] ?? '', 'The private refinement was cacheable.' );
};

$tests['anonymous_and_unprivileged_refinements_carry_no_debugger_data'] = static function () use ( $selection ): void {
	foreach ( array( '' => 'anonymous', 'xft81-manager' => 'shop manager', 'xft81-subscriber' => 'subscriber' ) as $login => $label ) {
		xft81_as( $login );
		$response = xft81_refine( $selection );
		xfacets_same( 200, $response['status'], $label . ': the refinement failed.' );
		xfacets_false( array_key_exists( 'debugger', $response['data'] ), $label . ': debugger data leaked.' );
		xfacets_false( false !== strpos( wp_json_encode( $response['data'] ), 'post_filter' ), $label . ': DSL leaked.' );
		xfacets_false( isset( $response['headers']['Cache-Control'] ), $label . ': the public refinement changed its caching.' );
		$action = xft81_action( array( 'action' => 'run', 'receipt' => xft81_sealed( $GLOBALS['xft81_capture'] ), 'body' => '{"size":1}' ) );
		xfacets_true( in_array( $action['status'], array( 401, 403 ), true ), $label . ': the action route did not refuse (' . $action['status'] . ').' );
	}
	xft81_as( 'xft141-admin' );
	xfacets_false( array_key_exists( 'debugger', xft81_refine( $selection, false )['data'] ), 'A refinement without the explicit flag was captured.' );
};

$tests['run_executes_the_displayed_body_once_through_the_gateway_without_the_hook'] = static function () use ( $selection ): void {
	xft81_as( 'xft141-admin' );
	xft81_reset_rate();
	update_option( 'xft81_dsl_hook', 'custom' );
	$before = xft81_http_count();
	$text   = "{\"query\": {\"match_all\": {}}, \"post_filter\": {\"term\": {\"post_tax.pa_xft81-brand.slug\": \"acme\"}}, \"aggs\": {\"colours\": {\"terms\": {\"field\": \"post_tax.pa_xft81-color.slug\", \"size\": 5}}}, \"size\": 5, \"_source\": {\"includes\": [\"post_id\"]}}";
	$run    = xft81_action( array( 'action' => 'run', 'receipt' => xft81_sealed( $GLOBALS['xft81_capture'] ), 'body' => $text ) );
	update_option( 'xft81_dsl_hook', 'none' );
	xft81_evidence( 'run-experiment', array_diff_key( $run['data'], array( 'receipt' => 1 ) ) );

	xfacets_same( 200, $run['status'], 'Run failed.' );
	xfacets_same( 'executed', $run['data']['outcome'], 'Run was not executed.' );
	$searches = array_values( array_filter( xft81_http( $before ), static fn( $e ) => 'gateway' === $e['kind'] && '/api/v1/search' === $e['path'] ) );
	xfacets_count( 1, $searches, 'Run was not transmitted exactly once.' );
	xfacets_same( '{"query":{"match_all":{}},"post_filter":{"term":{"post_tax.pa_xft81-brand.slug":"acme"}},"aggs":{"colours":{"terms":{"field":"post_tax.pa_xft81-color.slug","size":5}}},"size":5,"_source":{"includes":["post_id"]}}', $run['data']['executed_body'], 'The executed body was not the displayed one, or the hook was reapplied.' );
	$ids = array_map( static fn( $hit ) => $hit['_source']['post_id'], $run['data']['result']['hits']['hits'] );
	sort( $ids );
	$expected = array( $GLOBALS['xft81']['ids']['XFT81-BLUE-ACME'], $GLOBALS['xft81']['ids']['XFT81-RED-ACME'] );
	sort( $expected );
	xfacets_same( $expected, $ids, 'The experiment result is not the gateway result for the edited body.' );
	xfacets_true( isset( $run['data']['result']['aggregations']['colours']['buckets'] ), 'The custom aggregation was not returned.' );
	xfacets_false( false !== strpos( wp_json_encode( $run['data'] ), 'xfs-516' ), 'Physical identity reached the browser.' );
	$GLOBALS['xft81_experiment'] = $run['data']['receipt'];
};

$tests['check_product_explains_exclusions_pagination_variations_and_wordpress_rendering'] = static function () use ( $selection ): void {
	xft81_as( 'xft141-admin' );
	$ids     = $GLOBALS['xft81']['ids'];
	$capture = xft81_sealed( $GLOBALS['xft81_capture'] );
	$check   = static function ( string $kind, string $value, array $receipt ) {
		xft81_reset_rate();
		$out = xft81_action( array( 'action' => 'check', 'receipt' => $receipt, 'kind' => $kind, 'value' => $value ) );
		xfacets_same( 200, $out['status'], 'Check failed for ' . $value . ': ' . wp_json_encode( $out['data'] ) );
		xft81_evidence( 'check-' . strtolower( $value ), $out['data'] );
		return $out['data'];
	};

	$both = $check( 'sku', 'XFT81-RED-ACME', $capture );
	xfacets_same( array( 'query_excluded', array( 'Colour', 'Brand' ), true ), array( $both['verdict'], $both['failures'], $both['complete'] ), 'Simultaneous failures were not all reported.' );
	$one = $check( 'sku', 'XFT81-BLUE-ACME', $capture );
	xfacets_same( array( 'query_excluded', array( 'Brand' ) ), array( $one['verdict'], $one['failures'] ), 'The exclude clause was not attributed.' );
	$draft = $check( 'sku', 'XFT81-DRAFT', $capture );
	xfacets_same( 'index_absent', $draft['verdict'], 'An unpublished product was not proven absent from the index.' );
	$page2 = $check( 'sku', 'XFT81-B14', $capture );
	xfacets_same( array( 'eligible_other_page', 2, false ), array( $page2['verdict'], $page2['fresh']['position']['page'], $page2['original']['in_results'] ), 'Pagination was not identified.' );
	$shown = $check( 'id', (string) $ids['XFT81-B01'], $capture );
	xfacets_same( array( 'eligible_in_page', 'rendered' ), array( $shown['verdict'], $shown['original']['rendering'] ), 'A displayed product was not confirmed.' );
	$stale = $check( 'sku', 'XFT81-STALE', $capture );
	xfacets_same( array( 'wordpress_excluded', 'excluded_by_template', false ), array( $stale['verdict'], $stale['original']['rendering'], $stale['identity']['visible_now'] ), 'A returned but unrendered product was not a WordPress exclusion.' );
	$variation = $check( 'sku', 'XFT81-VAR-RED', $capture );
	xfacets_same( array( $ids['XFT81-VAR'], 'present', true ), array( $variation['identity']['root_id'], $variation['fresh']['variation_presence'], $variation['identity']['variation'] ), 'The variation was not resolved to its indexed parent.' );
	$off = $check( 'sku', 'XFT81-VAR-OFF', $capture );
	xfacets_same( 'absent', $off['fresh']['variation_presence'], 'An unpublished variation was reported as indexed.' );
	xfacets_same( 'not_found', $check( 'sku', 'XFT81-NOPE', $capture )['verdict'], 'A missing SKU was not explicit.' );
	$experiment = $check( 'sku', 'XFT81-RED-ACME', xft81_sealed( $GLOBALS['xft81_experiment'] ) );
	xfacets_same( array( 'experiment', 'eligible_in_page', 'not_rendered_experiment' ), array( $experiment['context'], $experiment['verdict'], $experiment['original']['rendering'] ), 'The experiment context was not used.' );
};

$tests['a_customized_body_is_captured_after_the_hook_and_custom_clauses_are_labeled'] = static function () use ( $selection ): void {
	xft81_as( 'xft141-admin' );
	update_option( 'xft81_dsl_hook', 'custom' );
	$response = xft81_refine( $selection );
	update_option( 'xft81_dsl_hook', 'none' );
	$capture  = $response['data']['debugger']['capture'];
	xft81_evidence( 'capture-customized', $capture );
	xfacets_true( $capture['customized'], 'The customized body was not reported.' );
	xfacets_false( false !== strpos( $capture['generated'], '"range":{"price.current"' ), 'The generated body contains the hook clause.' );
	xfacets_true( false !== strpos( $capture['final'], '"range":{"price.current":{"lte":20}}' ), 'The final body lacks the hook clause.' );
	xft81_reset_rate();
	$check = xft81_action( array( 'action' => 'check', 'receipt' => xft81_sealed( $response['data']['debugger'] ), 'kind' => 'sku', 'value' => 'XFT81-B14' ) )['data'];
	xft81_evidence( 'check-customized-b14', $check );
	$labels = array_column( $check['fresh']['conditions'], 'role', 'location' );
	xfacets_same( array( 'query_excluded', array( 'post_filter.bool.must[2]' ) ), array( $check['verdict'], $check['failures'] ), 'The custom clause was not the attributed failure.' );
	xfacets_same( 'custom', $labels['post_filter.bool.must[2]'] ?? null, 'The hook clause was attributed to a facet.' );
};

$tests['transport_failure_fallback_and_unavailable_paths_are_truthful'] = static function () use ( $selection ): void {
	xft81_as( 'xft141-admin' );
	xft_int_update_boundary_state( array( 'gateway_fault' => 'transport' ) );
	$fallback = xft81_refine( $selection )['data']['debugger']['capture'];
	xft81_reset_rate();
	$check = xft81_action( array( 'action' => 'check', 'receipt' => xft81_sealed( $GLOBALS['xft81_capture'] ), 'kind' => 'sku', 'value' => 'XFT81-RED-ACME' ) )['data'];
	xft_int_update_boundary_state( array( 'gateway_fault' => null ) );
	xft81_evidence( 'capture-transport-fallback', $fallback );
	xft81_evidence( 'check-transport-failure', $check );
	xfacets_same( array( 'gateway_failed_fallback', 'wordpress', 'xfacets_gateway_transport_failed' ), array( $fallback['execution']['path'], $fallback['execution']['served_by'], $fallback['execution']['error']['code'] ), 'A transport failure was not labeled as a fallback.' );
	xfacets_false( $fallback['execution']['accepted'], 'A failed transmission was accepted.' );
	xfacets_same( array( 'unknown', 'unknown' ), array( $check['verdict'], $check['fresh']['presence'] ), 'A transport failure became evidence.' );
	xfacets_same( 'stopped', $check['probes'][1]['reason'] ?? null, 'Probes continued after a transport failure.' );

	xft81_mode( 'wp-query' );
	$wordpress = xft81_refine( $selection )['data']['debugger']['capture'];
	xft81_mode( 'elastic-search' );
	xft81_evidence( 'capture-wordpress-configured', $wordpress );
	xfacets_same( array( 'wordpress_configured', null, null ), array( $wordpress['execution']['path'], $wordpress['final'], $wordpress['execution']['request_id'] ), 'A WordPress listing claimed gateway execution.' );
	xfacets_true( is_string( $wordpress['generated'] ), 'The WordPress listing lost its generated body.' );

	// Expired negotiated evidence: the tool reports it and never renegotiates.
	delete_transient( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT );
	$before = xft81_http_count();
	xft81_reset_rate();
	$run = xft81_action( array( 'action' => 'run', 'receipt' => xft81_sealed( $GLOBALS['xft81_capture'] ), 'body' => '{"size":1}' ) )['data'];
	xfacets_same( array( 'not_sent', 'xfacets_gateway_debug_evidence_expired', null ), array( $run['outcome'], $run['error']['code'], $run['receipt'] ), 'Expired evidence was not reported.' );
	xfacets_same( array(), xft81_http( $before ), 'The tool contacted the gateway status or control plane.' );
	xft81_refine( $selection );
};

$tests['actions_are_rate_limited_and_receipts_are_bound'] = static function (): void {
	xft81_as( 'xft141-admin' );
	xft81_reset_rate();
	$receipt = xft81_sealed( $GLOBALS['xft81_capture'] );
	for ( $i = 0; $i < XFacets_Query_Debugger_Controller::ACTIONS_PER_MINUTE; $i++ ) {
		xft81_action( array( 'action' => 'check', 'receipt' => $receipt, 'kind' => 'sku', 'value' => 'XFT81-NOPE' ) );
	}
	$limited = xft81_action( array( 'action' => 'check', 'receipt' => $receipt, 'kind' => 'sku', 'value' => 'XFT81-NOPE' ) );
	xfacets_same( array( 429, 'xfacets_debug_rate_limited' ), array( $limited['status'], $limited['data']['code'] ), 'The seventh action was allowed.' );
	xft81_reset_rate();

	$forged = $receipt;
	$forged['payload'] = str_replace( '"kind":"capture"', '"kind":"experiment"', $forged['payload'] );
	xfacets_same( 'xfacets_debug_receipt_invalid', xft81_action( array( 'action' => 'check', 'receipt' => $forged, 'kind' => 'sku', 'value' => 'XFT81-B01' ) )['data']['code'], 'A forged experiment receipt was accepted.' );
	xfacets_same( 'xfacets_debug_forbidden', xft81_action( array( 'action' => 'run', 'receipt' => $receipt, 'body' => '{}' ), 'invalid-nonce' )['data']['code'] ?? 'rest_cookie_invalid_nonce', 'An invalid nonce was accepted.' );
	$other = get_user_by( 'login', 'xft81-manager' );
	$other->add_cap( 'manage_options' );
	xft81_as( 'xft81-manager' );
	xfacets_same( 'xfacets_debug_receipt_foreign', xft81_action( array( 'action' => 'run', 'receipt' => $receipt, 'body' => '{}' ) )['data']['code'], "Another administrator used this administrator's receipt." );
	$other->remove_cap( 'manage_options' );
	xft81_as( 'xft141-admin' );
};

$tests['tools_write_no_configuration_history_or_analytics'] = static function (): void {
	global $wpdb;
	xft81_as( 'xft141-admin' );
	$options = static fn() => $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' ORDER BY option_name" );
	$hashes  = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'xfacets%' AND option_name NOT LIKE '\\_transient%' ORDER BY option_name", ARRAY_A ) ) );
	$posts   = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) . ':' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" );
	$tables  = $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}xfacets%'" );
	$rows    = static function () use ( $wpdb, $tables ) {
		$counts = array();
		foreach ( $tables as $table ) {
			$counts[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		}
		return $counts;
	};
	$before = array( $options(), $hashes(), $posts(), $rows() );
	$http   = xft81_http_count();
	xft81_reset_rate();
	$run = xft81_action( array( 'action' => 'run', 'receipt' => xft81_sealed( $GLOBALS['xft81_capture'] ), 'body' => '{"query":{"match_all":{}},"size":2}' ) );
	xft81_action( array( 'action' => 'check', 'receipt' => xft81_sealed( $run['data']['receipt'] ), 'kind' => 'sku', 'value' => 'XFT81-B01' ) );
	xfacets_same( $before, array( $options(), $hashes(), $posts(), $rows() ), 'A tool action changed options, configuration, posts or plugin tables.' );
	$paths = array_unique( array_map( static fn( $e ) => $e['kind'] . ' ' . ( $e['path'] ?? '' ), xft81_http( $http ) ) );
	xfacets_same( array( 'gateway /api/v1/search' ), array_values( $paths ), 'A tool action used another route than the fixed search.' );
	xfacets_same( array( 'xfacets_debug_rate_1_' . get_current_user_id() ), $wpdb->get_col( "SELECT REPLACE(option_name, '_transient_', '') FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_xfacets\\_debug%'" ), 'The tool stored something other than its rate counter.' );
};

xfacets_run( $tests, 'XFT-81 Query Debugger runtime' );

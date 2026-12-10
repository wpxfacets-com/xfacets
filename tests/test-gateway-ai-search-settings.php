<?php
/** Persisted preference through the actual Main composition and transport negotiation. */
require __DIR__ . '/test-gateway-submitted-listing.php';

define( 'XFacets_ABSPATH', dirname( __DIR__ ) . '/' );
// The production constructor creates this port; tests replace its I/O before any operation.
final class XFacets_Index_Slot_API_Client {}
require_once dirname( __DIR__ ) . '/includes/class-xfacets-main.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-ai-search-settings.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-control-plane-client.php';

function home_url( $path = '' ): string { return 'https://shop.example' . $path; }
function apply_filters( $hook, $value ) { return $value; }
function add_filter( ...$args ) {}

$tests = array();

/** A confirmed local record bound to the synthetic authority, installation and slot. */
function activation_state( bool $enabled = true, string $operation = '11111111-2222-4333-8444-555555555555' ): array {
	return array(
		'schema_version' => 1,
		'operation' => $operation,
		'enabled' => $enabled,
		'pending' => false,
		'attempt' => 0,
		'context' => array(
			'authority' => hash( 'sha256', "https://www.wpxfacets.com/wp-json/xfacets/v1.0\nsynthetic-license" ),
			'site_url' => home_url( '/' ),
			'identity_hash' => hash( 'sha256', 'synthetic-installation' ),
			'cache_server_id' => 516,
			'slot' => 1,
		),
	);
}

/** Actual composition, replacing only outbound transport, clock and CP ports. */
function activation_app( $stored, array &$calls, $capability = true ): XFacets {
	$harness = xfacets_submitted_harness( $capability, $calls, 'listing_lexical_reply' );
	$GLOBALS['xfacets_gateway_options']['xfacets_settings']['auth']['licence_key'] = 'synthetic-license';
	$GLOBALS['xfacets_gateway_options'][ XFacets_Index_Slot_Datastore::IDENTITY_OPTION ] = 'synthetic-installation';
	$GLOBALS['xfacets_gateway_options'][ XFacets_AI_Search_Settings::OPTION ] = $stored;
	$reflection = new ReflectionClass( XFacets::class );
	$app = $reflection->newInstanceWithoutConstructor();
	$reflection->getMethod( 'compose_product_transport' )->invoke( $app );
	// A normal gateway only returns optional features that this client requested.
	$transport_property = new ReflectionProperty( XFacets_Gateway_Client::class, 'transport' );
	$transport = $transport_property->getValue( $harness );
	$transport_property->setValue( $harness, static function ( $url, $args ) use ( $transport ) {
		$response = $transport( $url, $args );
		if ( str_ends_with( $url, '/api/v1/status' ) && ! str_contains( $args['headers'][ XFacets_Gateway_Client::STATUS_FEATURES_HEADER ] ?? '', 'submitted_hybrid' ) ) {
			$body = json_decode( $response['body'], true );
			unset( $body['capabilities']['submitted_hybrid_v1'] );
			$response['body'] = json_encode( $body );
		}
		return $response;
	} );
	foreach ( array( 'transport', 'clock', 'control_plane' ) as $field ) {
		$property = new ReflectionProperty( XFacets_Gateway_Client::class, $field );
		$property->setValue( $app->gateway_client, $property->getValue( $harness ) );
	}
	return $app;
}

$tests['missing_and_malformed_site_preferences_leave_both_main_gates_off'] = static function (): void {
	foreach ( array( null, false, '1', true, array(), array( 'enabled' => true ), array( 'enabled' => 'true' ), array( 'enabled' => 1 ), array( 'enabled' => true, 'unknown' => true ), array( 'enabled' => false ) ) as $stored ) {
		$calls = array();
		$app = activation_app( $stored, $calls );
		xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Malformed preference enabled the site.' );
		$request = listing_request();
		$result = $app->gateway_product_adapter->search( $request );
		xfacets_false( is_wp_error( $result ), 'Off preference broke ordinary lexical search: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
		xfacets_false( $request->submitted_search_attempted, 'Off preference dispatched semantics.' );
		xfacets_same( null, $result->submitted_search, 'Off preference gained submitted metadata.' );
		xfacets_count( 2, $calls, 'Off preference added a status or search request.' );
		foreach ( $calls as $call ) {
			xfacets_false( str_contains( $call['args']['headers'][ XFacets_Gateway_Client::STATUS_FEATURES_HEADER ] ?? '', 'submitted_hybrid' ), 'Off composition requested AI capability.' );
		}
		xfacets_same( 1, json_decode( end( $calls )['args']['body'], true )['query_contract_version'], 'Off composition sent v2.' );
	}
};

$tests['confirmed_current_consent_reaches_v2_and_disable_restores_v1_on_next_composition'] = static function (): void {
	$calls = array();
	$app = activation_app( activation_state(), $calls );
	$request = listing_request();
	$result = $app->gateway_product_adapter->search( $request );
	xfacets_false( is_wp_error( $result ), 'Actual enabled composition failed.' );
	xfacets_true( $request->submitted_search_attempted, 'Negotiated v2 was not tracked.' );
	xfacets_same( 2, json_decode( end( $calls )['args']['body'], true )['query_contract_version'], 'Strict true did not compose both gates.' );
	// A fresh normal request reads the stored switch again; no entitlement rewrite is needed.
	$calls = array();
	$app = activation_app( activation_state( false ), $calls );
	$request = listing_request();
	$result = $app->gateway_product_adapter->search( $request );
	xfacets_false( is_wp_error( $result ), 'Disable broke ordinary lexical search: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
	xfacets_false( $request->submitted_search_attempted, 'Disabled site retained semantic dispatch.' );
	xfacets_same( 1, json_decode( end( $calls )['args']['body'], true )['query_contract_version'], 'Disable did not restore v1.' );
};

$tests['enabled_preference_cannot_replace_unavailable_gateway_readiness'] = static function (): void {
	foreach ( array( 'absent', false ) as $capability ) {
		$calls = array();
		$app = activation_app( activation_state(), $calls, $capability );
		$request = listing_request();
		$result = $app->gateway_product_adapter->search( $request );
		xfacets_false( is_wp_error( $result ), 'Unready gateway broke lexical search.' );
		xfacets_false( $request->submitted_search_attempted, 'Preference became readiness.' );
		xfacets_same( 1, json_decode( end( $calls )['args']['body'], true )['query_contract_version'], 'Unready gateway received v2.' );
	}
};

$tests['already_composed_main_reads_fresh_sql_and_fences_off_on_operation'] = static function (): void {
	foreach ( array( activation_state( false ), activation_state( true, '22222222-3333-4444-8555-666666666666' ) ) as $changed ) {
		$calls = array();
		$app = activation_app( activation_state(), $calls );
		$GLOBALS['xfacets_gateway_options'][ XFacets_AI_Search_Settings::OPTION ] = $changed;
		$request = listing_request();
		$result = $app->gateway_product_adapter->search( $request );
		xfacets_false( is_wp_error( $result ), 'A stale composition lost lexical search.' );
		xfacets_false( $request->submitted_search_attempted, 'A stale consent operation sent v2.' );
		xfacets_same( 1, json_decode( end( $calls )['args']['body'], true )['query_contract_version'], 'Fresh SQL consent was ignored.' );
	}
};

$tests['main_captured_operation_preserves_valid_lexical_v2_success_after_off_on'] = static function (): void {
	$calls = array();
	$app = activation_app( activation_state(), $calls );
	$property = new ReflectionProperty( XFacets_Gateway_Client::class, 'transport' );
	$transport = $property->getValue( $app->gateway_client );
	$property->setValue( $app->gateway_client, static function ( $url, $args ) use ( $transport ) {
		$response = $transport( $url, $args );
		if ( 'POST' === $args['method'] ) {
			$GLOBALS['xfacets_gateway_options'][ XFacets_AI_Search_Settings::OPTION ] = activation_state( true, '22222222-3333-4444-8555-666666666666' );
		}
		return $response;
	} );
	$request = listing_request();
	$result = $app->gateway_product_adapter->search( $request );
	xfacets_false( is_wp_error( $result ), 'Valid lexical success was lost after preference change.' );
	xfacets_same( 'lexical', $result->submitted_search['mode'], 'Lexical success changed mode.' );
	xfacets_true( $request->submitted_search_attempted, 'Old on-wire operation permitted automatic fallback.' );
	xfacets_count( 1, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'Consent change retried the search.' );
};

xfacets_run( $tests, 'AI site preference composition' );

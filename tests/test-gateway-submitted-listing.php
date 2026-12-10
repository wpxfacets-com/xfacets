<?php
/** Explicit public-listing composition; reuses the exact provider/client fixtures without rerunning their suite. */
require __DIR__ . '/test-gateway-client.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';

$tests = array();

function listing_request(): \XFacets\Models\CacheServers\XFacets_Cache_Server_Req {
	$request = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
	$request->search = 'red trail shoes';
	$request->submitted_search = $request->search;
	$request->query_dsl_body = xfacets_submitted_body();
	$GLOBALS['xfacets_test_language_context'] = array( 'language' => 'de', 'locale' => 'de_DE' );
	return $request;
}

function listing_lexical_reply( array $payload ): array {
	$response = xfacets_gateway_search_response();
	$response['language'] = 'de';
	$response['query_contract_version'] = $payload['query_contract_version'];
	if ( 2 === $payload['query_contract_version'] ) {
		$response['result']['hits']['total']['relation'] = 'gte';
		$response['search'] = array( 'mode' => 'lexical', 'reason' => 'unsupported_profile', 'window' => null );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
}

$tests['reused_attempt_marker_is_cleared_before_a_local_preparation_failure'] = static function (): void {
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls, 'listing_lexical_reply' );
	$request = listing_request();
	$request->submitted_search_attempted = true;
	$request->query_dsl_body = array();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
	xfacets_error( $result, 'xfacets_gateway_query_builder_unavailable', 'Local preparation failure was changed.' );
	xfacets_false( $request->submitted_search_attempted, 'Stale attempt marker survived a new preparation failure.' );
	xfacets_same( array(), $calls, 'Local preparation failure caused I/O.' );
};

$tests['default_listing_stays_v1_even_with_policy_client_and_server_text'] = static function (): void {
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls, 'listing_lexical_reply' );
	$request = listing_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client ) )->search( $request );
	xfacets_false( is_wp_error( $result ), 'Default listing failed.' );
	xfacets_false( $request->submitted_search_attempted, 'Default composition attempted submitted operation.' );
	xfacets_same( null, $result->submitted_search, 'Default v1 gained mode metadata.' );
	xfacets_same( 1, json_decode( end( $calls )['args']['body'], true )['query_contract_version'], 'Default listing enabled v2.' );
};

$tests['optin_lexical_preserves_original_body_relations_and_public_result'] = static function (): void {
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls, 'listing_lexical_reply' );
	$request = listing_request();
	$request->query_dsl_body['post_filter'] = array( 'term' => array( 'post_status' => 'publish' ) );
	$request->query_dsl_body['sort'] = array( array( 'post_id' => 'asc' ) );
	$request->query_dsl_body['from'] = 20;
	$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
	xfacets_false( is_wp_error( $result ), 'Opt-in lexical listing failed.' );
	xfacets_true( $request->submitted_search_attempted, 'Explicit composition did not attempt submitted operation.' );
	xfacets_same( 'lexical', $result->submitted_search['mode'], 'Validated lexical metadata was lost.' );
	xfacets_same( 'gte', $result->count_rel, 'Lexical total relation was rewritten.' );
	xfacets_same( 20, $result->submitted_search_offset, 'Final-hook slice offset was relabeled as the URL page.' );
	xfacets_same( xfacets_gateway_search_response()['result']['hits']['total']['value'], $result->count, 'Lexical total changed.' );
	xfacets_same( $request->query_dsl_body, json_decode( end( $calls )['args']['body'], true )['body'], 'Final lexical body changed.' );
	xfacets_same( $request->submitted_search, json_decode( end( $calls )['args']['body'], true )['semantic']['expression'], 'Wrong submitted text.' );
};

$tests['absent_false_readiness_keeps_optin_listing_v1'] = static function (): void {
	foreach ( array( 'absent', false ) as $capability ) {
		$calls = array();
		$client = xfacets_submitted_harness( $capability, $calls, 'listing_lexical_reply' );
		$request = listing_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
		xfacets_false( $request->submitted_search_attempted, 'Unnegotiated preference suppressed native fallback.' );
		xfacets_false( is_wp_error( $result ), 'Non-ready provider broke lexical listing.' );
		xfacets_same( null, $result->submitted_search, 'V1 listing gained mode metadata.' );
		xfacets_same( 1, json_decode( end( $calls )['args']['body'], true )['query_contract_version'], 'Unready provider activated v2.' );
	}
};

$tests['facet_only_and_changed_global_text_never_attempt_submitted_operation'] = static function (): void {
	foreach ( array( null, '', 'a different server expression' ) as $selected ) {
		$calls = array();
		$client = xfacets_submitted_harness( true, $calls, 'listing_lexical_reply' );
		$request = listing_request();
		$request->submitted_search = $selected;
		$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
		xfacets_false( is_wp_error( $result ), 'Ordinary listing failed.' );
		xfacets_false( $request->submitted_search_attempted, 'A non-global or changed expression chose submitted operation.' );
		xfacets_same( 1, json_decode( end( $calls )['args']['body'], true )['query_contract_version'], 'Non-global text activated v2.' );
	}
};

$tests['valid_hybrid_is_refused_before_legacy_count_facet_analytics_DTO'] = static function (): void {
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls );
	$request = listing_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
	xfacets_error( $result, 'xfacets_gateway_submitted_listing_unsupported', 'Hybrid ranking entered the legacy listing DTO.' );
	xfacets_true( $request->submitted_search_attempted, 'Refused operation lost its attempted marker.' );
	xfacets_count( 1, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'Hybrid refusal retried transport.' );
};

$tests['optin_provider_errors_return_once_without_downgrade'] = static function (): void {
	foreach ( array( 400, 403, 409, 503 ) as $code ) {
		$calls = array();
		$client = xfacets_submitted_harness( true, $calls, static fn() => array( 'response' => array( 'code' => $code ), 'body' => '{"error":{"code":"fixture_refused"}}' ) );
		$request = listing_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
		xfacets_error( $result, 'xfacets_gateway_fixture_refused', 'Provider refusal was changed.' );
		xfacets_true( $request->submitted_search_attempted, 'Provider failure lost its attempted marker.' );
		xfacets_count( 1, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'Provider error retried transport.' );
	}
};

$tests['uncertain_v2_transport_outcome_remains_attempted_without_retry'] = static function (): void {
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls, static fn() => new WP_Error( 'offline', 'Unknown outcome.' ) );
	$request = listing_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
	xfacets_error( $result, 'xfacets_gateway_transport_failed', 'Uncertain outcome changed.' );
	xfacets_true( $request->submitted_search_attempted, 'Uncertain v2 dispatch lost the no-retry fence.' );
	xfacets_count( 1, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'Uncertain v2 retried.' );
};

$tests['unavailable_capability_provider_error_preserves_native_fallback_marker'] = static function (): void {
	foreach ( array( 'absent', false ) as $capability ) {
		$calls = array();
		$client = xfacets_submitted_harness( $capability, $calls, static fn() => array( 'response' => array( 'code' => 503 ), 'body' => '{"error":{"code":"fixture_refused"}}' ) );
		$request = listing_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
		xfacets_error( $result, 'xfacets_gateway_fixture_refused', 'V1 refusal changed.' );
		xfacets_false( $request->submitted_search_attempted, 'V1 error suppressed ordinary native fallback.' );
		xfacets_count( 1, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'V1 error retried inside the adapter.' );
	}
};

$tests['missing_assignment_never_marks_a_semantic_dispatch'] = static function (): void {
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls );
	unset( $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] );
	$request = listing_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, null, null, null, null, null, true ) )->search( $request );
	xfacets_true( is_wp_error( $result ), 'Missing assignment was accepted.' );
	xfacets_false( $request->submitted_search_attempted, 'Pre-dispatch error suppressed native fallback.' );
	xfacets_same( array(), $calls, 'Missing assignment caused remote I/O.' );
};

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	xfacets_run( $tests, 'submitted public-listing composition' );
}

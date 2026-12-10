<?php
/** Negotiated storefront windows through the actual client with synthetic transport only. */
require __DIR__ . '/test-gateway-client.php';

/** Captured standard builder body; pagination alone varies. */
function extended_window_body( int $from = 0, int $size = 48 ): array {
	$body = json_decode( file_get_contents( __DIR__ . '/fixtures/submitted-storefront-body-v1.json' ), true );
	$body['from'] = $from;
	$body['size'] = $size;
	return $body;
}

/** Deterministic public candidates using the existing response contract. */
function extended_window_response( array $body, int $available = 100 ): array {
	$response = json_decode( file_get_contents( __DIR__ . '/fixtures/submitted-search-hybrid-v2.json' ), true );
	$from = $body['from'] ?? 0;
	$size = $body['size'] ?? 10;
	$returned = min( $size, max( 0, $available - $from ) );
	$response['result']['hits'] = array( 'total' => array( 'value' => $available, 'relation' => 'gte' ), 'hits' => array() );
	for ( $i = 0; $i < $returned; ++$i ) {
		$response['result']['hits']['hits'][] = array( '_score' => 0.1, '_source' => array( 'post_id' => $from + $i + 1 ) );
	}
	$response['search']['window'] = array( 'limit' => 100, 'available' => $available, 'returned' => $returned, 'has_more' => $from + $returned < $available, 'catalogue_total' => null );
	return $response;
}

/** Preserve the provider's JSON object shape for empty aggregations. */
function extended_window_wire( array $response ): string {
	$response['result']['aggregations'] = (object) $response['result']['aggregations'];
	return json_encode( $response );
}

/** Actual client with fixed synthetic authority, status and response ports; no sockets. */
function extended_window_client( array &$calls, array $flags, ?callable $reply = null ): XFacets_Gateway_Client {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$transport = static function ( $url, $args ) use ( &$calls, $flags, $reply ) {
		$calls[] = array( 'url' => $url, 'args' => $args );
		if ( 'GET' === $args['method'] ) {
			$status = xfacets_gateway_committed_status();
			$status['capabilities'] = array_merge( $status['capabilities'], $flags );
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
		}
		$payload = json_decode( $args['body'], true );
		if ( null !== $reply ) {
			return $reply( $payload );
		}
		if ( 2 === $payload['query_contract_version'] && 2 === $payload['semantic']['contract_version'] ) {
			$response = extended_window_response( $payload['body'] );
		} else {
			$response = xfacets_gateway_search_response();
			$response['language'] = 'de';
			$response['result']['hits'] = array( 'total' => array( 'value' => 0, 'relation' => 'eq' ), 'hits' => array() );
			if ( 2 === $payload['query_contract_version'] ) {
				$response['query_contract_version'] = 2;
				$response['search'] = array( 'mode' => 'lexical', 'reason' => 'unsupported_window', 'window' => null );
			}
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => extended_window_wire( $response ) );
	};
	return new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true, new XFacets_Submitted_Search_Adapter(), static fn() => 0.0 );
}

$tests = array();
$tests['extension_requires_both_strict_flags_and_is_selected_only_for_wider_storefront'] = static function (): void {
	$policy = new XFacets_Submitted_Search_Adapter();
	foreach ( array( array(), array( 'submitted_hybrid_v1' => false, 'submitted_hybrid_window_v2' => true ), array( 'submitted_hybrid_v1' => 1, 'submitted_hybrid_window_v2' => true ) ) as $flags ) {
		$envelope = array( 'query_contract_version' => 1, 'body' => extended_window_body() );
		xfacets_same( $envelope, $policy->envelope( $envelope, array( 'capabilities' => $flags ), 'red trail shoes' ), 'Non-true base enabled semantic transport.' );
	}
	foreach ( array( array(), array( 'submitted_hybrid_window_v2' => false ), array( 'submitted_hybrid_window_v2' => 1 ), array( 'submitted_hybrid_window_v2' => 'true' ), array( 'submitted_hybrid_window_v2' => null ) ) as $extension ) {
		$flags = array_merge( array( 'submitted_hybrid_v1' => true ), $extension );
		$sent = $policy->envelope( array( 'body' => extended_window_body() ), array( 'capabilities' => $flags ), 'red trail shoes' );
		xfacets_same( 1, $sent['semantic']['contract_version'], 'Absent or malformed extension selected v2.' );
	}
	$status = array( 'capabilities' => array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => true ) );
	foreach ( array( array( extended_window_body(), 2 ), array( extended_window_body( 0, 10 ), 1 ), array( extended_window_body( 1, 48 ), 1 ), array( xfacets_submitted_body(), 1 ) ) as list( $body, $version ) ) {
		$sent = $policy->envelope( array( 'body' => $body ), $status, 'red trail shoes' );
		xfacets_same( $version, $sent['semantic']['contract_version'], 'Wrong semantic profile selected.' );
		xfacets_same( 'submitted_global_v1', $sent['semantic']['surface'], 'Semantic surface changed.' );
		xfacets_same( $body, $sent['body'], 'Negotiation rewrote the original DSL or opaque aggregations.' );
	}
};
$tests['extended_profile_accepts_aligned_final_slices_and_rejects_invalid_windows'] = static function (): void {
	$policy = new XFacets_Submitted_Search_Adapter();
	foreach ( array( 1, 3, 12, 17, 20, 48 ) as $size ) {
		$from = intdiv( 99, $size ) * $size;
		$body = extended_window_body( $from, $size );
		xfacets_true( $policy->recognizes_storefront( $body, 'red trail shoes', 2 ), 'Valid extended final slice refused.' );
		xfacets_true( $policy->valid_response( extended_window_response( $body ), $body, 'red trail shoes', 2 ), 'Valid extended response refused.' );
	}
	foreach ( array( array( -1, 48 ), array( 1, 48 ), array( 100, 1 ), array( 144, 48 ), array( 0, 49 ), array( 0, 0 ), array( PHP_INT_MAX, 48 ), array( '0', 48 ), array( 0, '48' ), array( 0, 48.0 ), array( null, 48 ), array( 0, null ) ) as list( $from, $size ) ) {
		$body = extended_window_body(); $body['from'] = $from; $body['size'] = $size;
		xfacets_false( $policy->recognizes_storefront( $body, 'red trail shoes', 2 ), 'Invalid typed window accepted.' );
	}
	foreach ( array( 0, 3, 99 ) as $version ) {
		$body = extended_window_body();
		xfacets_false( $policy->valid_response( extended_window_response( $body ), $body, 'red trail shoes', $version ), 'Unknown semantic contract accepted.' );
	}
	$defaults = extended_window_body(); unset( $defaults['from'], $defaults['size'] );
	xfacets_true( $policy->recognizes_storefront( $defaults, 'red trail shoes', 2 ), 'Absent pagination lost its v2 defaults.' );
	xfacets_true( $policy->valid_response( extended_window_response( $defaults ), $defaults, 'red trail shoes', 2 ), 'Absent defaults refused a valid v2 response.' );
	$legacy = extended_window_body( 0, 10 ); $legacy['from'] = null; $legacy['size'] = null;
	xfacets_true( $policy->valid_response( extended_window_response( $legacy ), $legacy, 'red trail shoes', 1 ), 'Existing v1 null-default compatibility changed.' );
	$synthetic = xfacets_submitted_body();
	xfacets_false( $policy->valid_response( extended_window_response( $synthetic ), $synthetic, 'red trail shoes', 2 ), 'Synthetic body entered storefront-only v2.' );
};
$tests['selected_v1_cannot_accept_an_extended_hybrid_response'] = static function (): void {
	$policy = new XFacets_Submitted_Search_Adapter();
	foreach ( array( 12, 17, 48 ) as $size ) {
		$body = extended_window_body( 0, $size );
		xfacets_false( $policy->valid_response( extended_window_response( $body ), $body, 'red trail shoes', 1 ), 'V1 request accepted wider hybrid.' );
	}
	$body = extended_window_body( 96, 48 );
	foreach ( array( 100, 99, 96, 0 ) as $available ) {
		$response = extended_window_response( $body, $available );
		xfacets_true( $policy->valid_response( $response, $body, 'red trail shoes', 2 ), 'Truthful partial/empty slice refused.' );
		$response['search']['window']['returned'] = 48;
		xfacets_false( $policy->valid_response( $response, $body, 'red trail shoes', 2 ), 'Oversized final slice accepted.' );
	}
};
$tests['actual_client_negotiates_three_size48_pages_and_keeps_exact_lexical_facets'] = static function (): void {
	$union = array();
	foreach ( array( 0, 48, 96 ) as $from ) {
		$calls = array();
		$client = extended_window_client( $calls, array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => true ) );
		$body = extended_window_body( $from );
		$pair = $client->search_submitted_listing( $body, 'de', 'red trail shoes' );
		xfacets_false( is_wp_error( $pair ), 'Actual client refused selected v2: ' . ( is_wp_error( $pair ) ? $pair->get_error_code() : '' ) );
		$posts = array_values( array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ) );
		xfacets_count( 2, $posts, 'Wide listing changed planned operation count.' );
		$ranking = json_decode( $posts[0]['args']['body'], true );
		xfacets_same( 2, $ranking['semantic']['contract_version'], 'Actual client did not select v2.' );
		xfacets_same( $body, $ranking['body'], 'Ranking body changed.' );
		$exact = $body; $exact['from'] = 0; $exact['size'] = 0; $exact['track_total_hits'] = true;
		$facets = json_decode( $posts[1]['args']['body'], true );
		xfacets_same( 1, $facets['query_contract_version'], 'Facet operation activated semantic work.' );
		xfacets_same( $exact, $facets['body'], 'Original lexical facet scope changed.' );
		xfacets_same( min( 48, 100 - $from ), $pair['ranking']['search']['window']['returned'], 'Final slice length changed.' );
		xfacets_same( null, $pair['ranking']['search']['window']['catalogue_total'], 'Candidate count became catalogue total.' );
		foreach ( $pair['ranking']['result']['hits']['hits'] as $hit ) { $union[] = $hit['_source']['post_id']; }
		$gets = array_values( array_filter( $calls, static fn( $call ) => 'GET' === $call['args']['method'] ) );
		xfacets_contains( 'submitted_hybrid_window_v2', $gets[0]['args']['headers'][ XFacets_Gateway_Client::STATUS_FEATURES_HEADER ], 'Extension was not requested through existing opt-in header.' );
	}
	xfacets_same( range( 1, 100 ), $union, 'Three pages lost, repeated or reordered a candidate.' );
};
$tests['older_provider_and_false_or_malformed_extension_keep_lexical_without_retry'] = static function (): void {
	foreach ( array( array(), array( 'submitted_hybrid_v1' => true ), array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => false ), array( 'submitted_hybrid_v1' => false, 'submitted_hybrid_window_v2' => true ), array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => 1 ) ) as $flags ) {
		$calls = array(); $client = extended_window_client( $calls, $flags );
		$pair = $client->search_submitted_listing( extended_window_body(), 'de', 'red trail shoes' );
		xfacets_false( is_wp_error( $pair ), 'Older/disabled provider lost lexical behavior.' );
		$posts = array_values( array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ) );
		xfacets_count( 1, $posts, 'Lexical outcome dispatched a retry or facet operation.' );
		$sent = json_decode( $posts[0]['args']['body'], true );
		xfacets_true( ! isset( $sent['semantic'] ) || 1 === $sent['semantic']['contract_version'], 'Older provider received semantic v2.' );
	}
};
$tests['unnegotiated_wide_hybrid_is_refused_before_facets_without_retry'] = static function (): void {
	$calls = array();
	$client = extended_window_client( $calls, array( 'submitted_hybrid_v1' => true ), static fn( $payload ) => array( 'response' => array( 'code' => 200 ), 'body' => extended_window_wire( extended_window_response( $payload['body'] ) ) ) );
	xfacets_error( $client->search_submitted_listing( extended_window_body(), 'de', 'red trail shoes' ), 'xfacets_gateway_invalid_response', 'Unnegotiated wide hybrid was accepted.' );
	xfacets_count( 1, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'Rejected response triggered a second product operation.' );
};
$tests['wide_transport_error_keeps_single_attempt'] = static function (): void {
	$calls = array();
	$client = extended_window_client( $calls, array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => true ), static fn() => array( 'response' => array( 'code' => 503 ), 'body' => '{"error":{"code":"fixture_refused"}}' ) );
	xfacets_error( $client->search_submitted_listing( extended_window_body(), 'de', 'red trail shoes' ), 'xfacets_gateway_fixture_refused', 'Transport error was hidden.' );
	xfacets_count( 1, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'Transport error triggered retry.' );
};
$tests['v2_does_not_accept_customized_fields_predicates_or_ordering'] = static function (): void {
	$policy = new XFacets_Submitted_Search_Adapter();
	foreach ( array(
		static function ( &$body ) { $body['sort'] = array( array( 'price.current' => 'asc' ) ); },
		static function ( &$body ) { $body['query']['bool']['should'][0]['multi_match']['fields'][] = 'sku'; },
		static function ( &$body ) { $body['post_filter']['bool']['must'][] = array( 'term' => array( 'post_status' => 'draft' ) ); },
		static function ( &$body ) { $body['query']['bool']['should'][0]['multi_match']['query'] = 'changed text'; },
	) as $mutate ) {
		$body = extended_window_body(); $mutate( $body );
		xfacets_false( $policy->recognizes_storefront( $body, 'red trail shoes', 2 ), 'Customized source entered v2 storefront.' );
	}
};
$tests['selected_v2_lexical_fallback_preserves_original_body_and_single_operation'] = static function (): void {
	$calls = array();
	$client = extended_window_client( $calls, array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => true ), static function ( $payload ) {
		$response = xfacets_gateway_search_response(); $response['language'] = 'de'; $response['query_contract_version'] = 2;
		$response['search'] = array( 'mode' => 'lexical', 'reason' => 'coverage_incomplete', 'window' => null );
		return array( 'response' => array( 'code' => 200 ), 'body' => extended_window_wire( $response ) );
	} );
	$body = extended_window_body( 96 );
	$pair = $client->search_submitted_listing( $body, 'de', 'red trail shoes' );
	xfacets_false( is_wp_error( $pair ), 'Selected v2 refused legitimate lexical fallback.' );
	xfacets_same( 'lexical', $pair['ranking']['search']['mode'], 'Lexical fallback changed mode.' );
	xfacets_same( null, $pair['facets'], 'Lexical fallback performed extra facet work.' );
	$posts = array_values( array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ) );
	xfacets_count( 1, $posts, 'Lexical fallback dispatched another operation.' );
	xfacets_same( $body, json_decode( $posts[0]['args']['body'], true )['body'], 'Fallback body was truncated.' );
};
$tests['selected_v2_facet_failure_refuses_partial_result_without_third_operation'] = static function (): void {
	$calls = array();
	$client = extended_window_client( $calls, array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => true ), static function ( $payload ) {
		return 2 === $payload['query_contract_version']
			? array( 'response' => array( 'code' => 200 ), 'body' => extended_window_wire( extended_window_response( $payload['body'] ) ) )
			: array( 'response' => array( 'code' => 503 ), 'body' => '{"error":{"code":"fixture_refused"}}' );
	} );
	xfacets_error( $client->search_submitted_listing( extended_window_body( 96 ), 'de', 'red trail shoes' ), 'xfacets_gateway_fixture_refused', 'Facet error published a partial wide ranking.' );
	xfacets_count( 2, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'Facet failure triggered a third operation.' );
};
$tests['provider_produced_extended_final_slice_requires_selected_v2'] = static function (): void {
	$fixture = json_decode( file_get_contents( __DIR__ . '/fixtures/submitted-search-extended-window-v2.json' ), true );
	$body = extended_window_body( 96, 48 ); $policy = new XFacets_Submitted_Search_Adapter();
	xfacets_true( $policy->valid_response( $fixture, $body, 'red trail shoes', 2 ), 'Actual provider final slice was refused.' );
	xfacets_false( $policy->valid_response( $fixture, $body, 'red trail shoes', 1 ), 'Provider fixture bypassed actual selected v1.' );
	xfacets_same( 4, $fixture['search']['window']['returned'], 'Provider fixture no longer proves final partial slice.' );
	xfacets_count( 4, $fixture['result']['hits']['hits'], 'Provider fixture final slice changed.' );
};
xfacets_run( $tests, 'extended storefront window tests' );

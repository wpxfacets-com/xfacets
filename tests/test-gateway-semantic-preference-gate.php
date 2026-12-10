<?php
/** Fresh consent fences around the real transport and final public listing; no network. */
require __DIR__ . '/test-gateway-hybrid-listing.php';

$tests = array();

/** Attach a mutable authoritative preference port to the actual client fixture. */
function preference_client( array &$calls, object $preference, ?callable $ranking = null, ?callable $facets = null ): XFacets_Gateway_Client {
	$time = (object) array( 'now' => 0.0 );
	$preference->time = $time;
	$client = hybrid_listing_client( $calls, $time, $ranking, $facets );
	$captured = $preference->token;
	$gate = static function () use ( $preference, $captured ): bool {
		if ( ! empty( $preference->throws ) ) {
			throw new RuntimeException( 'Unavailable preference storage.' );
		}
		return is_string( $preference->token ) && hash_equals( $captured, $preference->token );
	};
	( new ReflectionProperty( XFacets_Gateway_Client::class, 'semantic_gate' ) )->setValue( $client, $gate );
	return $client;
}

function preference_request(): \XFacets\Models\CacheServers\XFacets_Cache_Server_Req {
	$request = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
	$request->search = 'red trail shoes';
	$request->submitted_search = $request->search;
	$request->query_dsl_body = hybrid_listing_body();
	$GLOBALS['xfacets_test_language_context'] = array( 'language' => 'de', 'locale' => 'de_DE' );
	return $request;
}

function preference_posts( array $calls ): array {
	return array_values( array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ) );
}

$tests['off_or_unreadable_before_dispatch_sends_one_original_lexical_operation'] = static function (): void {
	foreach ( array( false, true ) as $throws ) {
		$calls = array();
		$preference = (object) array( 'token' => 'confirmed-operation' );
		$client = preference_client( $calls, $preference );
		$preference->token = null;
		$preference->throws = $throws;
		$request = preference_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
		xfacets_false( is_wp_error( $result ), 'Off preference broke lexical search.' );
		xfacets_false( $request->submitted_search_attempted, 'An unsent semantic operation was marked attempted.' );
		$posts = preference_posts( $calls );
		xfacets_count( 1, $posts, 'Off preference sent another search.' );
		$payload = json_decode( $posts[0]['args']['body'], true );
		xfacets_same( 1, $payload['query_contract_version'], 'Off preference sent semantic work.' );
		xfacets_same( hybrid_listing_body(), $payload['body'], 'Downgrade changed the original lexical body.' );
	}
};

$tests['off_during_capability_negotiation_downgrades_only_the_unsent_envelope'] = static function (): void {
	$calls = array();
	$preference = (object) array( 'token' => 'confirmed-operation' );
	$client = preference_client( $calls, $preference );
	$property = new ReflectionProperty( XFacets_Gateway_Client::class, 'transport' );
	$transport = $property->getValue( $client );
	$property->setValue( $client, static function ( $url, $args ) use ( $transport, $preference ) {
		$response = $transport( $url, $args );
		if ( 'GET' === $args['method'] ) { $preference->token = null; }
		return $response;
	} );
	$request = preference_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
	xfacets_false( is_wp_error( $result ), 'Pre-dispatch OFF rejected lexical search.' );
	xfacets_false( $request->submitted_search_attempted, 'Pre-dispatch OFF marked v2 sent.' );
	$posts = preference_posts( $calls );
	xfacets_count( 1, $posts, 'Capability race retried search.' );
	xfacets_same( 1, json_decode( $posts[0]['args']['body'], true )['query_contract_version'], 'Capability race escaped the fresh dispatch gate.' );
};

$tests['off_in_last_entitlement_refresh_preserves_once_only_lexical_dispatch'] = static function (): void {
	$calls = array();
	$preference = (object) array( 'token' => 'confirmed-operation' );
	$client = preference_client( $calls, $preference );
	$transport_property = new ReflectionProperty( XFacets_Gateway_Client::class, 'transport' );
	$transport = $transport_property->getValue( $client );
	$transport_property->setValue( $client, static function ( $url, $args ) use ( $transport ) {
		$response = $transport( $url, $args );
		if ( 'GET' === $args['method'] ) { delete_transient( XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT ); }
		return $response;
	} );
	$control = new class( $preference ) {
		public int $calls = 0;
		public function __construct( private object $preference ) {}
		public function issue_gateway_entitlement( $assignment ) {
			if ( ++$this->calls > 1 ) { $this->preference->token = null; }
			return xfacets_gateway_entitlement( 1700000300 );
		}
	};
	( new ReflectionProperty( XFacets_Gateway_Client::class, 'control_plane' ) )->setValue( $client, $control );
	$request = preference_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
	xfacets_false( is_wp_error( $result ), 'Entitlement race lost the original lexical operation.' );
	xfacets_false( $request->submitted_search_attempted, 'Entitlement race dispatched v2.' );
	$posts = preference_posts( $calls );
	xfacets_count( 1, $posts, 'Entitlement race retried search.' );
	xfacets_same( 1, json_decode( $posts[0]['args']['body'], true )['query_contract_version'], 'Last entitlement callback escaped the fresh dispatch fence.' );
	xfacets_same( 30, $posts[0]['args']['timeout'], 'Unsent v2 retained the semantic timeout.' );
};

$tests['off_or_off_on_after_valid_hybrid_continues_once_with_original_lexical_body'] = static function (): void {
	foreach ( array( null, 'new-confirmed-operation' ) as $replacement ) {
		$calls = array();
		$preference = (object) array( 'token' => 'confirmed-operation' );
		$client = preference_client( $calls, $preference, static function () use ( $preference, $replacement ) { $preference->token = $replacement; } );
		$request = preference_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
		xfacets_false( is_wp_error( $result ), 'Known hybrid success did not retain lexical search.' );
		xfacets_false( $result instanceof \XFacets\Models\XFacets_Submitted_Listing, 'An old operation published hybrid.' );
		xfacets_true( $request->submitted_search_attempted, 'The on-wire operation lost its no-retry marker.' );
		$posts = preference_posts( $calls );
		xfacets_count( 2, $posts, 'Known success used more than one lexical continuation.' );
		xfacets_same( array( 2, 1 ), array_map( static fn( $post ) => json_decode( $post['args']['body'], true )['query_contract_version'], $posts ), 'Continuation repeated semantic work.' );
		xfacets_same( hybrid_listing_body(), json_decode( $posts[1]['args']['body'], true )['body'], 'Continuation changed original constraints.' );
	}
};

$tests['off_during_the_planned_facet_read_suppresses_hybrid_without_replacement'] = static function (): void {
	$calls = array();
	$preference = (object) array( 'token' => 'confirmed-operation' );
	$client = preference_client( $calls, $preference, null, static function () use ( $preference ) {
		$preference->token = null;
		$reply = xfacets_gateway_search_response();
		$reply['language'] = 'de';
		$reply['result']['hits'] = array( 'total' => array( 'value' => 0, 'relation' => 'eq' ), 'hits' => array() );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $reply ) );
	} );
	$request = preference_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
	xfacets_false( is_wp_error( $result ), 'OFF during facets lost lexical search.' );
	xfacets_false( $result instanceof \XFacets\Models\XFacets_Submitted_Listing, 'OFF during facets published hybrid.' );
	xfacets_true( $request->submitted_search_attempted, 'OFF during facets lost the no-retry marker.' );
	$posts = preference_posts( $calls );
	xfacets_count( 3, $posts, 'The planned pair used more than one continuation.' );
	xfacets_same( hybrid_listing_body(), json_decode( $posts[2]['args']['body'], true )['body'], 'Continuation reused zero-size facets as a listing.' );
};

$tests['off_during_local_product_validation_cannot_publish_a_hybrid_DTO'] = static function (): void {
	$calls = array();
	$preference = (object) array( 'token' => 'confirmed-operation' );
	$client = preference_client( $calls, $preference );
	$GLOBALS['hybrid_local_product_hook'] = static function () use ( $preference ) { $preference->token = null; };
	try {
		$request = preference_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
		xfacets_false( is_wp_error( $result ), 'Final OFF lost lexical search.' );
		xfacets_false( $result instanceof \XFacets\Models\XFacets_Submitted_Listing, 'Final publication ignored OFF.' );
		xfacets_true( $request->submitted_search_attempted, 'Publication rejection lost the on-wire marker.' );
		$posts = preference_posts( $calls );
		xfacets_count( 3, $posts, 'Final OFF used more than one continuation.' );
		xfacets_same( hybrid_listing_body(), json_decode( $posts[2]['args']['body'], true )['body'], 'Final OFF changed the lexical request.' );
	} finally {
		unset( $GLOBALS['hybrid_local_product_hook'] );
	}
};

$tests['ambiguous_transport_fault_keeps_existing_error_and_never_retries'] = static function (): void {
	$calls = array();
	$preference = (object) array( 'token' => 'confirmed-operation' );
	$client = preference_client( $calls, $preference );
	$property = new ReflectionProperty( XFacets_Gateway_Client::class, 'transport' );
	$transport = $property->getValue( $client );
	$property->setValue( $client, static function ( $url, $args ) use ( $transport, $preference ) {
		if ( 'POST' === $args['method'] ) {
			$transport( $url, $args );
			$preference->token = null;
			return new WP_Error( 'fixture_timeout', 'Unknown outcome.' );
		}
		return $transport( $url, $args );
	} );
	$request = preference_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
	xfacets_error( $result, 'xfacets_gateway_transport_failed', 'Preference change hid the ambiguous transport outcome.' );
	xfacets_true( $request->submitted_search_attempted, 'Ambiguous v2 outcome permitted fallback.' );
	xfacets_count( 1, preference_posts( $calls ), 'Ambiguous v2 failure was retried.' );
};

$tests['invalid_or_rejected_v2_after_off_never_gets_a_lexical_continuation'] = static function (): void {
	foreach ( array( 200, 503 ) as $status ) {
		$calls = array();
		$preference = (object) array( 'token' => 'confirmed-operation' );
		$client = preference_client( $calls, $preference );
		$property = new ReflectionProperty( XFacets_Gateway_Client::class, 'transport' );
		$transport = $property->getValue( $client );
		$property->setValue( $client, static function ( $url, $args ) use ( $transport, $preference, $status ) {
			$response = $transport( $url, $args );
			if ( 'POST' === $args['method'] ) {
				$preference->token = null;
				$response = array( 'response' => array( 'code' => $status ), 'body' => 200 === $status ? '{"result":{}}' : '{"error":{"code":"fixture_refused"}}' );
			}
			return $response;
		} );
		$request = preference_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
		xfacets_error( $result, 200 === $status ? 'xfacets_gateway_invalid_response' : 'xfacets_gateway_fixture_refused', 'OFF converted a failed response into success.' );
		xfacets_true( $request->submitted_search_attempted, 'Failed response lost its no-retry marker.' );
		xfacets_count( 1, preference_posts( $calls ), 'Failed response caused a lexical retry.' );
	}
};

$tests['known_success_continuation_uses_remaining_time_and_frozen_assignment'] = static function (): void {
	foreach ( array( 'late', 'expired', 'assignment' ) as $change ) {
		$calls = array();
		$preference = (object) array( 'token' => 'confirmed-operation' );
		$client = preference_client( $calls, $preference, static function () use ( $preference, $change ) {
			$preference->token = null;
			$preference->time->now = 'late' === $change ? 37.0 : ( 'expired' === $change ? 41.0 : 1.0 );
			if ( 'assignment' === $change ) {
				$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment( 2 );
			}
		} );
		$request = preference_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
		$posts = preference_posts( $calls );
		if ( 'late' === $change ) {
			xfacets_false( is_wp_error( $result ), 'Remaining continuation budget was discarded.' );
			xfacets_count( 2, $posts, 'Remaining budget caused repeated continuation.' );
			xfacets_same( 3.0, $posts[1]['args']['timeout'], 'Continuation reset the forty-second deadline.' );
		} else {
			xfacets_error( $result, 'assignment' === $change ? 'xfacets_gateway_assignment_changed' : 'xfacets_gateway_listing_budget', 'Continuation crossed its frozen context.' );
			xfacets_count( 1, $posts, 'Expired or changed assignment dispatched continuation.' );
		}
	}
};

$tests['failed_lexical_continuation_is_not_repeated'] = static function (): void {
	$calls = array();
	$preference = (object) array( 'token' => 'confirmed-operation' );
	$client = preference_client( $calls, $preference, static function () use ( $preference ) { $preference->token = null; }, static fn() => new WP_Error( 'fixture_timeout', 'Unknown outcome.' ) );
	$request = preference_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
	xfacets_error( $result, 'xfacets_gateway_transport_failed', 'Continuation failure was hidden.' );
	xfacets_true( $request->submitted_search_attempted, 'Continuation failure enabled native retry.' );
	xfacets_count( 2, preference_posts( $calls ), 'Failed continuation was repeated.' );
};

$tests['assignment_change_in_continuation_entitlement_refresh_stops_before_wire'] = static function (): void {
	$calls = array();
	$preference = (object) array( 'token' => 'confirmed-operation' );
	$client = preference_client( $calls, $preference, static function () use ( $preference ) {
		$preference->token = null;
		delete_transient( XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT );
	} );
	$control = new class {
		private int $calls = 0;
		public function issue_gateway_entitlement( $assignment ) {
			if ( ++$this->calls > 1 ) {
				$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment( 2 );
			}
			return xfacets_gateway_entitlement( 1700000300 );
		}
	};
	( new ReflectionProperty( XFacets_Gateway_Client::class, 'control_plane' ) )->setValue( $client, $control );
	$request = preference_request();
	$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
	xfacets_error( $result, 'xfacets_gateway_assignment_changed', 'Continuation crossed an assignment change during entitlement I/O.' );
	xfacets_count( 1, preference_posts( $calls ), 'Changed assignment continuation reached the wire.' );
};

$tests['off_during_late_local_validation_cannot_reset_the_finished_listing_budget'] = static function (): void {
	$calls = array();
	$preference = (object) array( 'token' => 'confirmed-operation' );
	$client = preference_client( $calls, $preference );
	$GLOBALS['hybrid_local_product_hook'] = static function () use ( $preference ) {
		$preference->token = null;
		$preference->time->now = 41.0;
	};
	try {
		$request = preference_request();
		$result = ( new XFacets_Gateway_Product_Adapter( $client, submitted_listings: true ) )->search( $request );
		xfacets_error( $result, 'xfacets_gateway_listing_budget', 'Late local validation reset the listing deadline.' );
		xfacets_count( 2, preference_posts( $calls ), 'Expired local validation dispatched continuation.' );
	} finally {
		unset( $GLOBALS['hybrid_local_product_hook'] );
	}
};

xfacets_run( $tests, 'fresh semantic preference gate' );

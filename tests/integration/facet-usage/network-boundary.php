<?php
/**
 * Plugin Name: XFT-141 integration network boundary (test runtime only)
 * Description: Replaces the network for the facet-usage integration runtime. Never install on a real site.
 *
 * Loaded as a must-use plugin only by runtime.sh, and inert unless wp-config.php defines
 * XFT_INT_STATE_DIR. It is the one simulated layer of the harness:
 *
 * - The managed gateway host `es-example.wpxfacets.com` is forwarded, byte for byte, to the real
 *   gateway container. The plugin's own URL/TLS validation is unchanged; only name resolution is
 *   replaced. A scenario can also cut that link (`gateway_fault: transport`).
 * - The WPXFacets control plane is simulated. Entitlements are signed by the real control-plane
 *   issuer class (`XFS_Gateway_Entitlement_Issuer`) with a per-runtime key whose public half is
 *   the only key the gateway trusts.
 * - Every other outbound request, and all email, is refused and recorded.
 *
 * Each exchange is appended to `http.jsonl` in the state directory: method, host, path, status
 * and, for gateway calls, the JSON request body. Tokens and headers are never recorded.
 *
 * @package XFacets/Tests
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! defined( 'XFT_INT_GATEWAY_ORIGIN' ) ) {
	return;
}

const XFT_INT_GATEWAY_HOST = 'es-example.wpxfacets.com';

/** Scenario-controlled boundary state (assignment, DPA, faults). */
function xft_int_boundary_state(): array {
	$state = json_decode( (string) file_get_contents( XFT_INT_STATE_DIR . '/boundary.json' ), true );

	return array_replace(
		array(
			'slot'                => 1,
			'revision'            => 7,
			'dpa_status'          => 'accepted_current',
			'facet_usage_covered' => true,
			'gateway_fault'       => null,
			'control_plane_fault' => null,
			// Changed only by the product-sync routes below (XFT-144 managed parity).
			'index_mode'          => 'legacy_v1',
			'manifest_revision'   => null,
		),
		is_array( $state ) ? $state : array()
	);
}

function xft_int_update_boundary_state( array $changes ): void {
	file_put_contents( XFT_INT_STATE_DIR . '/boundary.json', wp_json_encode( array_replace( xft_int_boundary_state(), $changes ) ) );
}

function xft_int_log( array $entry ): void {
	file_put_contents( XFT_INT_STATE_DIR . '/http.jsonl', wp_json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
}

function xft_int_json_response( int $status, array $body ): array {
	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => (string) wp_json_encode( $body ),
		'response' => array( 'code' => $status, 'message' => get_status_header_desc( $status ) ),
		'cookies'  => array(),
		'filename' => null,
	);
}

/** The assignment payload the real control plane returns for a slot of cache server 516. */
function xft_int_assignment_payload( int $slot, int $revision ): array {
	$state   = xft_int_boundary_state();
	$main    = 1 === $slot;
	$product = sprintf( 'xfs-516-slot-%d-products', $slot );

	return array(
		'schema_version'              => 1,
		'assignment_revision'         => $revision,
		'cache_server_id'             => 516,
		'slot'                        => $slot,
		'role'                        => $main ? 'main' : 'secondary',
		'label'                       => $main ? 'Main' : 'Environment ' . $slot,
		'product_index'               => $product,
		'analytics_index'             => $main ? $product . '-search-analytics-v1' : null,
		'analytics_eligible'          => $main,
		'requires_full_sync'          => false,
		'index_mode'                  => $state['index_mode'],
		'committed_manifest_revision' => $state['manifest_revision'],
	);
}

/** Load the real control-plane issuer from the xfacets-server checkout (read only). */
function xft_int_issuer(): XFS_Gateway_Entitlement_Issuer {
	$includes = rtrim( XFT_INT_SERVER_ROOT, '/' ) . '/includes';
	require_once $includes . '/models/class-xfs-index-slot-catalog.php';
	require_once $includes . '/services/class-xfs-index-slot-service.php';
	require_once $includes . '/services/class-xfs-gateway-entitlement-issuer.php';
	$key = json_decode( (string) file_get_contents( XFT_INT_STATE_DIR . '/issuer.json' ), true );

	return new XFS_Gateway_Entitlement_Issuer( array( $key['kid'] => $key['secret'] ), $key['kid'] );
}

/** Simulated control plane. Answers only the routes this harness needs. */
function xft_int_control_plane( string $method, string $path, array $args ): array {
	$state = xft_int_boundary_state();
	if ( null !== $state['control_plane_fault'] ) {
		return xft_int_json_response( 503, array( 'code' => 'unavailable', 'message' => 'Simulated control-plane outage.' ) );
	}
	$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ) );
	if ( empty( $headers['authorization'] ) || empty( $headers['x-facets-signature'] ) ) {
		return xft_int_json_response( 401, array( 'code' => 'unauthenticated', 'message' => 'Unsigned request.' ) );
	}
	$body = json_decode( (string) ( $args['body'] ?? '' ), true );

	if ( 'POST' === $method && '/index-slots/entitlement' === $path ) {
		if ( ! is_array( $body ) || ( $body['slot'] ?? null ) !== $state['slot'] || ( $body['expected_revision'] ?? null ) !== $state['revision']
			|| 3 !== ( $body['entitlement_contract_version'] ?? null )
		) {
			return xft_int_json_response( 409, array( 'code' => 'stale_assignment', 'message' => 'The assignment changed.' ) );
		}
		$issued = xft_int_issuer()->issue(
			array(
				'cache_server_id'             => 516,
				'committed_manifest_revision' => $state['manifest_revision'],
				'dpa_current'                 => 'accepted_current' === $state['dpa_status'],
				'index_mode'                  => $state['index_mode'],
				'installation_id'             => (string) $body['installation_id'],
				// 1000 unless a scenario raises it (the XFT-213 performance gate syncs 5000 products).
				'product_limit'               => (int) ( $state['product_limit'] ?? 1000 ),
				'revision'                    => $state['revision'],
				'slot'                        => $state['slot'],
			),
			3
		);

		return is_wp_error( $issued )
			? xft_int_json_response( 500, array( 'code' => $issued->get_error_code(), 'message' => 'Issuer failure.' ) )
			: xft_int_json_response( 200, $issued + array( 'gateway_url' => 'https://' . XFT_INT_GATEWAY_HOST ) );
	}

	if ( 'GET' === $method && '/index-slots' === $path ) {
		$rows = array();
		foreach ( array( 1, 2, 3 ) as $slot ) {
			$rows[] = array(
				'slot'                        => $slot,
				'role'                        => 1 === $slot ? 'main' : 'secondary',
				'label'                       => 1 === $slot ? 'Main' : 'Environment ' . $slot,
				'site_url'                    => $slot === $state['slot'] ? home_url( '/' ) : '',
				'connection_state'            => $slot === $state['slot'] ? 'connected' : 'unassigned',
				'analytics_eligible'          => 1 === $slot,
				'index_mode'                  => 'legacy_v1',
				'committed_manifest_revision' => null,
			);
		}

		return xft_int_json_response(
			200,
			array(
				'schema_version'       => 1,
				'max_slots'            => 3,
				'revision'             => $state['revision'],
				'slots'                => $rows,
				// The current control-plane shape: exactly status, version and accept_url.
				'search_analytics_dpa' => array(
					'status'     => $state['dpa_status'],
					'version'    => '2026-09',
					'accept_url' => 'https://www.wpxfacets.com/dpa/',
				),
			)
		);
	}

	if ( 'POST' === $method && '/index-slots/switch' === $path ) {
		if ( ! is_array( $body ) || ( $body['from_slot'] ?? null ) !== $state['slot'] || ( $body['expected_revision'] ?? null ) !== $state['revision'] ) {
			return xft_int_json_response( 409, array( 'code' => 'stale_assignment', 'message' => 'The assignment changed.' ) );
		}
		$slot     = (int) $body['slot'];
		$revision = $state['revision'] + 1;
		xft_int_update_boundary_state( array( 'slot' => $slot, 'revision' => $revision ) );

		return xft_int_json_response( 200, xft_int_assignment_payload( $slot, $revision ) );
	}

	// Product sync (XFT-144 managed parity): an unlimited plan, no index reset needed on the
	// throwaway node, and the connected acknowledgement. The revision never moves here.
	if ( 'POST' === $method && in_array( $path, array( '/index-slots/quota', '/index-slots/connected', '/index-slots/reset-product', '/index-slots/mode' ), true ) ) {
		if ( ! is_array( $body ) || ( $body['slot'] ?? null ) !== $state['slot'] || ( $body['expected_revision'] ?? null ) !== $state['revision'] ) {
			return xft_int_json_response( 409, array( 'code' => 'stale_assignment', 'message' => 'The assignment changed.' ) );
		}
		if ( '/index-slots/quota' === $path ) {
			return xft_int_json_response(
				200,
				array(
					'schema_version' => 1, 'quota_revision' => 0, 'assignment_revision' => $state['revision'], 'slot' => $state['slot'],
					'operation' => (string) $body['operation'], 'limited' => false, 'total_limit' => 0, 'used_total' => null,
					'slot_used' => null, 'other_slots_committed' => null, 'slot_capacity' => 0, 'available_additions' => null,
					'over_limit' => false, 'lease_expires_gmt' => '',
				)
			);
		}

		if ( '/index-slots/mode' === $path ) {
			xft_int_update_boundary_state( array( 'index_mode' => (string) $body['index_mode'] ) );
		}
		if ( '/index-slots/connected' === $path && array_key_exists( 'committed_manifest_revision', $body ) ) {
			xft_int_update_boundary_state( array( 'manifest_revision' => $body['committed_manifest_revision'] ) );
		}

		return xft_int_json_response( 200, xft_int_assignment_payload( $state['slot'], $state['revision'] ) );
	}

	return xft_int_json_response( 404, array( 'code' => 'not_simulated', 'message' => 'This control-plane route is not simulated.' ) );
}

add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		$parts  = wp_parse_url( $url );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path   = (string) ( $parts['path'] ?? '/' );
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$origin = wp_parse_url( XFT_INT_GATEWAY_ORIGIN );

		// The forwarded request itself.
		if ( '127.0.0.1' === $host && (int) ( $parts['port'] ?? 0 ) === (int) $origin['port'] ) {
			return $preempt;
		}

		if ( XFT_INT_GATEWAY_HOST === $host && 'https' === ( $parts['scheme'] ?? '' ) ) {
			$fault = xft_int_boundary_state()['gateway_fault'];
			$entry = array( 'kind' => 'gateway', 'method' => $method, 'path' => $path, 'body' => json_decode( (string) ( $args['body'] ?? '' ), true ) );
			if ( 'transport' === $fault ) {
				xft_int_log( $entry + array( 'status' => 'transport_fault' ) );
				return new WP_Error( 'http_request_failed', 'Simulated gateway network failure.' );
			}
			// The plugin validated the public HTTPS URL; only this loopback hop skips the check, because
			// the harness stands in for DNS and TLS. No lookup of the public name is performed.
			$forward                       = $args;
			$forward['reject_unsafe_urls'] = false;
			$response = wp_remote_request( rtrim( XFT_INT_GATEWAY_ORIGIN, '/' ) . $path . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ), $forward );
			xft_int_log( $entry + array( 'status' => is_wp_error( $response ) ? $response->get_error_code() : wp_remote_retrieve_response_code( $response ) ) );

			return $response;
		}

		$api = wp_parse_url( XFACETS_API_BASE );
		if ( strtolower( (string) $api['host'] ) === $host && str_starts_with( $path, (string) $api['path'] ) ) {
			$route    = substr( $path, strlen( (string) $api['path'] ) );
			$response = xft_int_control_plane( $method, $route, (array) $args );
			xft_int_log( array( 'kind' => 'control_plane', 'method' => $method, 'path' => $route, 'status' => $response['response']['code'] ) );

			return $response;
		}

		xft_int_log( array( 'kind' => 'blocked', 'method' => $method, 'host' => $host, 'path' => $path ) );

		return new WP_Error( 'xft_int_external_blocked', 'External HTTP is disabled in the integration runtime.' );
	},
	PHP_INT_MAX,
	3
);

add_filter(
	'pre_wp_mail',
	static function () {
		xft_int_log( array( 'kind' => 'mail_blocked' ) );

		return false;
	},
	PHP_INT_MAX
);

<?php
/** Focused Phase C tests for signed slot transport, protected storage and transitions. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code = (string) $code;
		$this->message = (string) $message;
		$this->data = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

$GLOBALS['xfacets_phase_c_options'] = array(
	'xfacets_settings' => array(
		'auth' => array( 'licence_key' => 'license-key', 'licence_secret' => 'license-secret' ),
	),
);
$GLOBALS['xfacets_phase_c_http'] = null;
$GLOBALS['xfacets_phase_c_http_response'] = null;
$GLOBALS['xfacets_phase_c_api_base'] = null;

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function add_action() {}
function add_filter() {}
function xfacets_is_on_localhost(): bool { return false; }
function apply_filters( $hook, $value ) {
	if ( 'xfacets_api_base' === $hook && is_string( $GLOBALS['xfacets_phase_c_api_base'] ) ) {
		return $GLOBALS['xfacets_phase_c_api_base'];
	}

	return $value;
}
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_phase_c_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) {
	$changed = ! array_key_exists( $name, $GLOBALS['xfacets_phase_c_options'] ) || $GLOBALS['xfacets_phase_c_options'][ $name ] !== $value;
	$GLOBALS['xfacets_phase_c_options'][ $name ] = $value;
	return $changed;
}
function wp_generate_uuid4(): string { return '11111111-2222-4333-8444-555555555555'; }
function home_url( $path = '' ): string { return 'https://shop.example' . $path; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_parse_args( $args, $defaults = array() ): array { return array_merge( $defaults, $args ); }
function wp_remote_request( $url, $args = array() ) {
	$GLOBALS['xfacets_phase_c_http'] = array( 'url' => $url, 'args' => $args );
	return $GLOBALS['xfacets_phase_c_http_response'] ?? array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
}
function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
// The assignment is read through the authoritative SQL barrier; bridge it to this file's option stubs.
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-control-plane-client.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-dpa-cache.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-index-slot-api-client.php';

function xfacets_phase_c_assignment( int $slot, int $revision = 1, bool $requires_sync = true ): array {
	$main = 1 === $slot;
	$product = sprintf( 'xfs-516-slot-%d-products', $slot );
	return array(
		'schema_version' => 1,
		'assignment_revision' => $revision,
		'cache_server_id' => 516,
		'slot' => $slot,
		'role' => $main ? 'main' : 'secondary',
		'label' => $main ? 'Main' : 'Environment ' . $slot,
		'product_index' => $product,
		'analytics_index' => $main ? $product . '-search-analytics-v1' : null,
		'analytics_eligible' => $main,
		'requires_full_sync' => $requires_sync,
		'index_mode'           => 'language_partitions_v1',
		'committed_manifest_revision' => null,
	);
}

function xfacets_phase_c_partition_assignment( int $slot, int $revision = 2, ?int $manifest_revision = null ): array {
	$payload = xfacets_phase_c_assignment( $slot, $revision, true );
	$payload['index_mode'] = 'language_partitions_v1';
	$payload['committed_manifest_revision'] = $manifest_revision;

	return $payload;
}

/**
 * Exact control-plane REST responses to this client's index-slot commands, captured from the
 * control-plane REST controller once new and newly claimed slots default to language partitions
 * (XFT-173 E4). Every assignment is the 12-field envelope: a fresh target is a waiting partition
 * with no manifest, a retained or committed binding keeps its manifest, and an owner stored before
 * partition mode keeps `legacy_v1`. Refusals are the WordPress REST error bodies. Cache server 516.
 */
function xfacets_phase_c_provider( string $scenario ): array {
	$responses = array(
		'fresh_claim' => array( 200, '{"schema_version":1,"assignment_revision":1,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":null}' ),
		'fresh_claim_replay' => array( 200, '{"schema_version":1,"assignment_revision":1,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":null}' ),
		'fresh_negotiation' => array( 200, '{"schema_version":1,"assignment_revision":1,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":null}' ),
		'partition_ack_without_manifest' => array( 400, '{"code":"xfs_index_slot_invalid_manifest_revision","message":"A positive committed manifest revision is required.","data":{"status":400}}' ),
		'partition_ack' => array( 200, '{"schema_version":1,"assignment_revision":2,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":false,"index_mode":"language_partitions_v1","committed_manifest_revision":9}' ),
		'switch_to_fresh_target' => array( 200, '{"schema_version":1,"assignment_revision":3,"cache_server_id":516,"slot":2,"role":"secondary","label":"Environment 2","product_index":"xfs-516-slot-2-products","analytics_index":null,"analytics_eligible":false,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":null}' ),
		'slot_occupied' => array( 409, '{"code":"xfs_index_slot_slot_occupied","message":"The selected index slot is already assigned.","data":{"status":409}}' ),
		'stale_revision' => array( 409, '{"code":"xfs_index_slot_revision_conflict","message":"The index-slot assignment changed. Refresh and try again.","data":{"status":409,"current_revision":3}}' ),
		'reclaim_retained_binding' => array( 200, '{"schema_version":1,"assignment_revision":4,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":9}' ),
		'reconnect_to_fresh_target' => array( 200, '{"schema_version":1,"assignment_revision":2,"cache_server_id":516,"slot":3,"role":"secondary","label":"Environment 3","product_index":"xfs-516-slot-3-products","analytics_index":null,"analytics_eligible":false,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":null}' ),
		'reconnect_to_committed_partition' => array( 200, '{"schema_version":1,"assignment_revision":5,"cache_server_id":516,"slot":2,"role":"secondary","label":"Environment 2","product_index":"xfs-516-slot-2-products","analytics_index":null,"analytics_eligible":false,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":22}' ),
		'legacy_owner_claim_replay' => array( 200, '{"schema_version":1,"assignment_revision":1,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":true,"index_mode":"legacy_v1","committed_manifest_revision":null}' ),
		'legacy_owner_ack' => array( 200, '{"schema_version":1,"assignment_revision":2,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":false,"index_mode":"legacy_v1","committed_manifest_revision":null}' ),
		'legacy_owner_negotiation' => array( 200, '{"schema_version":1,"assignment_revision":2,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":null}' ),
		'legacy_owner_partition_ack' => array( 200, '{"schema_version":1,"assignment_revision":3,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":false,"index_mode":"language_partitions_v1","committed_manifest_revision":9}' ),
		'partition_reset' => array( 200, '{"schema_version":1,"assignment_revision":3,"cache_server_id":516,"slot":1,"role":"main","label":"Main","product_index":"xfs-516-slot-1-products","analytics_index":"xfs-516-slot-1-products-search-analytics-v1","analytics_eligible":true,"requires_full_sync":true,"index_mode":"language_partitions_v1","committed_manifest_revision":null}' ),
		// XFT-197 release, captured from the control-plane REST controller and slot service of
		// candidate patch c897c5d7 with the real request HMAC over xfacets_phase_c_release_body().
		// Slot 2 is owned at revision 5; errors are WordPress REST error bodies.
		'release_released' => array( 200, '{"schema_version":1,"outcome":"released","slot":2,"assignment_revision":6}' ),
		'release_not_assigned_replay' => array( 200, '{"schema_version":1,"outcome":"not_assigned","slot":2,"assignment_revision":6}' ),
		'release_not_assigned_never_claimed' => array( 200, '{"schema_version":1,"outcome":"not_assigned","slot":2,"assignment_revision":5}' ),
		'release_revision_conflict' => array( 409, '{"code":"xfs_index_slot_revision_conflict","message":"The index-slot assignment changed. Refresh and try again.","data":{"status":409,"current_revision":5}}' ),
		'release_site_url_mismatch' => array( 409, '{"code":"xfs_index_slot_site_url_mismatch","message":"This installation is a copy of another site. Its source slot cannot be released here.","data":{"status":409}}' ),
		'release_source_assignment_mismatch' => array( 409, '{"code":"xfs_index_slot_source_assignment_mismatch","message":"The installation is not assigned to the declared slot.","data":{"status":409}}' ),
		'release_revision_invalid' => array( 409, '{"code":"xfs_index_slot_release_revision_invalid","message":"The index-slot registry revision is invalid.","data":{"status":409}}' ),
		'release_registry_upgrade_required' => array( 409, '{"code":"xfs_index_slot_registry_upgrade_required","message":"The index-slot registry must be upgraded first. Refresh the environments and try again.","data":{"status":409}}' ),
		'release_cache_server_unavailable' => array( 409, '{"code":"xfs_index_slot_cache_server_unavailable","message":"No managed Elasticsearch server is available for this license.","data":{"status":409}}' ),
		'release_invalid_signature' => array( 401, '{"code":"xfs_index_slot_invalid_signature","message":"The request signature is invalid.","data":{"status":401}}' ),
		'release_inactive_subscription' => array( 401, '{"code":"xfs_index_slot_inactive_subscription","message":"The license is not entitled to managed index slots.","data":{"status":401}}' ),
		'release_corrupt_state' => array( 500, '{"code":"xfs_index_slot_corrupt_state","message":"The stored index-slot registry is invalid.","data":{"status":500}}' ),
		// Not produced by the control-plane controller: rest_authorization_required_code() answers
		// 403 for a logged-in request, and WordPress core answers 404 where the route is absent
		// (a control plane without XFT-197). A proxy may answer with a non-JSON page.
		'release_forbidden' => array( 403, '{"code":"xfs_index_slot_inactive_subscription","message":"The license is not entitled to managed index slots.","data":{"status":403}}' ),
		'release_no_route' => array( 404, '{"code":"rest_no_route","message":"No route was found matching the URL and request method.","data":{"status":404}}' ),
		'release_gateway_unavailable' => array( 503, '<html><body>Service Unavailable</body></html>' ),
	);

	return array( 'response' => array( 'code' => $responses[ $scenario ][0] ), 'body' => $responses[ $scenario ][1] );
}

/** The decoded body of one exact control-plane response. */
function xfacets_phase_c_provider_body( string $scenario ): array {
	return json_decode( xfacets_phase_c_provider( $scenario )['body'], true );
}

/** A transport answering successive requests with the named exact responses and recording them. */
function xfacets_phase_c_provider_transport( array $scenarios, ?array &$requests ): callable {
	$requests = array();

	return static function ( $path, $args ) use ( &$scenarios, &$requests ) {
		$requests[] = array( 'path' => $path, 'body' => json_decode( $args['body'], true ) );

		return xfacets_phase_c_provider( array_shift( $scenarios ) );
	};
}

/** The protected assignment this test process has persisted. */
function xfacets_phase_c_stored_assignment() {
	return $GLOBALS['xfacets_phase_c_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] ?? null;
}

/** The current control-plane list: every row carries its partition state, and the DPA status is present. */
function xfacets_phase_c_registry(): array {
	return array(
		'schema_version' => 1,
		'max_slots' => 3,
		'revision' => 0,
		'slots' => array(
			array( 'slot' => 1, 'role' => 'main', 'label' => 'Main', 'site_url' => '', 'connection_state' => 'unassigned', 'analytics_eligible' => true, 'index_mode' => 'language_partitions_v1', 'committed_manifest_revision' => null ),
			array( 'slot' => 2, 'role' => 'secondary', 'label' => 'Environment 2', 'site_url' => '', 'connection_state' => 'unassigned', 'analytics_eligible' => false, 'index_mode' => 'language_partitions_v1', 'committed_manifest_revision' => null ),
			array( 'slot' => 3, 'role' => 'secondary', 'label' => 'Environment 3', 'site_url' => '', 'connection_state' => 'unassigned', 'analytics_eligible' => false, 'index_mode' => 'language_partitions_v1', 'committed_manifest_revision' => null ),
		),
		'search_analytics_dpa' => array(
			'status'     => 'accepted_current',
			'version'    => '2026-08',
			'accept_url' => 'https://www.wpxfacets.com/dpa/',
		),
	);
}

function xfacets_phase_c_quota( string $operation = 'full_sync' ): array {
	return array(
		'schema_version'        => 1,
		'quota_revision'        => 2,
		'assignment_revision'   => 1,
		'slot'                  => 1,
		'operation'             => $operation,
		'limited'               => true,
		'total_limit'           => 1000,
		'used_total'            => 420,
		'slot_used'             => 20,
		'other_slots_committed' => 400,
		'slot_capacity'         => 600,
		'available_additions'   => 580,
		'over_limit'            => false,
		'lease_expires_gmt'     => '2026-08-19 16:00:00',
	);
}

function xfacets_phase_c_gateway_entitlement(): array {
	return array(
		'contract_version' => 3,
		'token_type'       => 'Bearer',
		'expires_in'       => 300,
		'expires_at'       => 1787130300,
		'gateway_url'      => 'https://es-example.wpxfacets.com',
		'token'            => 'header.payload.signature',
	);
}

/** The exact release body the control-plane candidate verified for the captured release responses. */
function xfacets_phase_c_release_body(): string {
	return '{"schema_version":1,"slot":2,"installation_id":"synthetic-installation-0001","site_url":"https://shop.example/","expected_revision":5,"confirmation":"release_slot_v1"}';
}

/** The request HMAC the control-plane candidate accepted for that body under the synthetic license secret. */
function xfacets_phase_c_release_signature(): string {
	return 'a9ca5052b771fd66cb2f03dca250a293cc3d63a11c03b3944e1184e47bb3226e';
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['shared_transport_signs_the_exact_json_body_without_url_credentials'] = static function (): void {
	$body = '{"schema_version":1,"slot":1}';
	XFacets_Control_Plane_Client::authenticated_api_request(
		'/index-slots/claim',
		array( 'method' => 'POST', 'body' => $body, 'headers' => array( 'Content-Type' => 'application/json' ) )
	);
	$request = $GLOBALS['xfacets_phase_c_http'];
	$data = array(
		'host' => 'www.wpxfacets.com',
		'request_uri' => '/wp-json/xfacets/v1.0/index-slots/claim',
		'method' => 'POST',
		'body' => $body,
	);
	xfacets_same(  hash_hmac( 'sha256', json_encode( $data ), 'license-secret' ), $request['args']['headers']['X-Facets-Signature'], 'The exact JSON body was not covered by the HMAC.' );
	xfacets_same(  'Bearer license-key', $request['args']['headers']['Authorization'], 'The bearer token was not sent in the header.' );
	xfacets_true(  false === strpos( $request['url'], 'license-key' ), 'License credentials leaked into the request URL.' );
	xfacets_error(  XFacets_Control_Plane_Client::authenticated_api_request( 'https://evil.example/', array() ), 'xfacets_invalid_api_path', 'An absolute external API URL was accepted.' );
};

$tests['list_requires_exactly_three_structural_slots_and_no_protected_fields'] = static function (): void {
	$registry = xfacets_phase_c_registry();
	$client = new XFacets_Index_Slot_API_Client( static function () use ( &$registry ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $registry ) );
	} );
	xfacets_same(  $registry, $client->list_slots(), 'A valid three-slot list did not round-trip.' );

	$registry['slots'][1]['analytics_eligible'] = true;
	xfacets_error(  $client->list_slots(), 'xfacets_index_slot_invalid_list', 'A second analytics-eligible slot was accepted.' );
	$registry = xfacets_phase_c_registry();
	$registry['slots'][] = $registry['slots'][2];
	xfacets_error(  $client->list_slots(), 'xfacets_index_slot_invalid_list', 'A fourth slot was accepted.' );
};

/**
 * search_analytics_dpa is the object shape frozen in
 * work/search-analytics-dpa-onboarding.md's "Read state" API contract. It must round-trip exactly
 * like the rest of the browser-safe registry; malformed state, unknown fields, or a token-bearing
 * accept_url fail the whole list closed.
 */
$tests['list_requires_the_exact_dpa_status_object_and_rejects_a_foreign_accept_url'] = static function (): void {
	$registry = xfacets_phase_c_registry();
	$client = new XFacets_Index_Slot_API_Client( static function () use ( &$registry ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $registry ) );
	} );
	xfacets_same(  $registry, $client->list_slots(), 'A valid DPA status object did not round-trip.' );
	xfacets_same(  $registry['search_analytics_dpa'], ( new XFacets_Search_Analytics_Dpa_Cache() )->get(), 'The validated DPA status was not mirrored into the cache.' );
	xfacets_same(
		array( 'status', 'version', 'accept_url', 'fetched_gmt' ),
		array_keys( $GLOBALS['xfacets_phase_c_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ] ),
		'The DPA cache stored a field outside the three-field shape and its fetch stamp.'
	);

	$registry = xfacets_phase_c_registry();
	$registry['search_analytics_dpa']['status'] = 'not_a_real_status';
	xfacets_error(  $client->list_slots(), 'xfacets_index_slot_invalid_list', 'An unrecognised DPA status was accepted.' );

	$registry = xfacets_phase_c_registry();
	$registry['search_analytics_dpa']['accept_url'] = 'https://attacker.example/my-account/dpa/';
	xfacets_error(  $client->list_slots(), 'xfacets_index_slot_invalid_list', 'A DPA accept_url outside wpxfacets.com was accepted.' );

	$registry = xfacets_phase_c_registry();
	$registry['search_analytics_dpa']['accept_url'] = 'https://www.wpxfacets.com/my-account/dpa/?token=leaked';
	xfacets_error(  $client->list_slots(), 'xfacets_index_slot_invalid_list', 'A DPA accept_url carrying a query string was accepted.' );

	$registry = xfacets_phase_c_registry();
	$registry['search_analytics_dpa']['version'] = null;
	xfacets_same(  $registry, $client->list_slots(), 'A null DPA version (nothing published yet) was rejected.' );
};

/**
 * Only the current control-plane list is accepted. The former pre-DPA list and rows without their
 * partition state fail closed and never reach the DPA cache. Every row uses language partitions,
 * including an unassigned row with a null manifest.
 */
$tests['legacy_list_and_row_shapes_are_refused_without_caching'] = static function (): void {
	$registry = xfacets_phase_c_registry();
	$client   = new XFacets_Index_Slot_API_Client( static function () use ( &$registry ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $registry ) );
	} );
	( new XFacets_Search_Analytics_Dpa_Cache( static fn(): int => 1787130000 ) )->store( xfacets_phase_c_registry()['search_analytics_dpa'] );
	$cached = $GLOBALS['xfacets_phase_c_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ];

	$legacy_row = static function ( array $row ): array {
		unset( $row['index_mode'], $row['committed_manifest_revision'] );
		return $row;
	};
	$cases = array(
		'pre-DPA list'               => static function ( array $list ): array { unset( $list['search_analytics_dpa'] ); return $list; },
		'pre-DPA list, legacy rows'  => static function ( array $list ) use ( $legacy_row ): array { unset( $list['search_analytics_dpa'] ); $list['slots'] = array_map( $legacy_row, $list['slots'] ); return $list; },
		'all legacy rows'            => static function ( array $list ) use ( $legacy_row ): array { $list['slots'] = array_map( $legacy_row, $list['slots'] ); return $list; },
		'one legacy row'             => static function ( array $list ) use ( $legacy_row ): array { $list['slots'][2] = $legacy_row( $list['slots'][2] ); return $list; },
		'row without manifest field' => static function ( array $list ): array { unset( $list['slots'][1]['committed_manifest_revision'] ); return $list; },
		'legacy_v1 with a manifest'  => static function ( array $list ): array { $list['slots'][0]['index_mode'] = 'legacy_v1'; $list['slots'][0]['committed_manifest_revision'] = 3; return $list; },
		'unassigned legacy mode'      => static function ( array $list ): array { $list['slots'][2]['index_mode'] = 'legacy_v1'; return $list; },
		'unknown index mode'         => static function ( array $list ): array { $list['slots'][0]['index_mode'] = 'legacy'; return $list; },
		'unknown list field'         => static function ( array $list ): array { $list['unknown'] = true; return $list; },
	);
	foreach ( $cases as $label => $mutate ) {
		$registry = $mutate( xfacets_phase_c_registry() );
		xfacets_error( $client->list_slots(), 'xfacets_index_slot_invalid_list', 'A ' . $label . ' was accepted.' );
		xfacets_same( $cached, $GLOBALS['xfacets_phase_c_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ], 'A refused ' . $label . ' changed the DPA cache.' );
	}

	$registry = xfacets_phase_c_registry();
	$registry['slots'][0]['index_mode'] = 'language_partitions_v1';
	$registry['slots'][0]['committed_manifest_revision'] = 4;
	$registry['slots'][1]['index_mode'] = 'language_partitions_v1';
	xfacets_same( $registry, $client->list_slots(), 'Current partition rows, including an unassigned null-manifest row, did not round-trip.' );
};

/**
 * The retired managed Facet Usage purpose's fourth DPA field is now an unknown field: it, any other
 * extra field and a missing field fail the whole list, and nothing reaches the DPA cache.
 */
$tests['the_retired_fourth_dpa_field_and_incomplete_shapes_are_refused_without_caching'] = static function (): void {
	$registry = xfacets_phase_c_registry();
	$client   = new XFacets_Index_Slot_API_Client( static function () use ( &$registry ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $registry ) );
	} );
	( new XFacets_Search_Analytics_Dpa_Cache( static fn(): int => 1787130000 ) )->store( xfacets_phase_c_registry()['search_analytics_dpa'] );
	$cached = $GLOBALS['xfacets_phase_c_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ];

	$variants = array(
		'retired field false'  => static function ( array $dpa ): array { return $dpa + array( 'facet_usage_eligible' => false ); },
		'retired field true'   => static function ( array $dpa ): array { return $dpa + array( 'facet_usage_eligible' => true ); },
		'unknown field'        => static function ( array $dpa ): array { return $dpa + array( 'purpose' => 'search_analytics' ); },
		'missing version'      => static function ( array $dpa ): array { unset( $dpa['version'] ); return $dpa; },
		'missing accept_url'   => static function ( array $dpa ): array { unset( $dpa['accept_url'] ); return $dpa; },
	);
	foreach ( $variants as $label => $mutate ) {
		$registry                         = xfacets_phase_c_registry();
		$registry['search_analytics_dpa'] = $mutate( $registry['search_analytics_dpa'] );
		xfacets_error( $client->list_slots(), 'xfacets_index_slot_invalid_list', 'A DPA object with ' . $label . ' was accepted.' );
		xfacets_same( $cached, $GLOBALS['xfacets_phase_c_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ], 'A refused DPA object (' . $label . ') changed the cache.' );
	}

	foreach ( array( 'dpa_required', 'accepted_current', 'accepted_outdated', 'unavailable' ) as $status ) {
		$registry                                   = xfacets_phase_c_registry();
		$registry['search_analytics_dpa']['status'] = $status;
		if ( 'unavailable' === $status ) {
			$registry['search_analytics_dpa']['version'] = null;
		}
		xfacets_same( $registry, $client->list_slots(), 'The exact three-field ' . $status . ' object was rejected.' );
		xfacets_same( $registry['search_analytics_dpa'], ( new XFacets_Search_Analytics_Dpa_Cache() )->get(), 'The ' . $status . ' object was not cached exactly.' );
	}
};

/**
 * An option written while the purpose existed still holds the fourth field. It is projected to the
 * three-field shape without a migration, keeping its status, fetch stamp and staleness.
 */
$tests['a_cached_option_with_the_retired_field_projects_to_three_fields'] = static function (): void {
	$GLOBALS['xfacets_phase_c_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ] = array(
		'status'               => 'accepted_current',
		'version'              => '2026-08',
		'accept_url'           => 'https://www.wpxfacets.com/dpa/',
		'facet_usage_eligible' => true,
		'fetched_gmt'          => 1787130000,
	);
	$stored = $GLOBALS['xfacets_phase_c_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ];
	$cache  = new XFacets_Search_Analytics_Dpa_Cache( static fn(): int => 1787130030 );

	xfacets_same(
		array( 'status' => 'accepted_current', 'version' => '2026-08', 'accept_url' => 'https://www.wpxfacets.com/dpa/' ),
		$cache->get(),
		'A historical cached object was not projected to the three-field shape.'
	);
	xfacets_same( 1787130000, $cache->fetched_at(), 'The historical fetch stamp was lost.' );
	xfacets_false( $cache->is_stale(), 'A fresh historical object was treated as stale.' );
	xfacets_true( ( new XFacets_Search_Analytics_Dpa_Cache( static fn(): int => 1787130060 ) )->is_stale(), 'The TTL no longer applies to a historical object.' );
	xfacets_same( $stored, $GLOBALS['xfacets_phase_c_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ], 'Reading the cache rewrote the stored option.' );
};

$tests['local_dpa_url_is_pinned_to_the_configured_control_plane_site'] = static function (): void {
	$GLOBALS['xfacets_phase_c_api_base'] = 'http://localhost/wpxfacets.com/wp-json/xfacets/v1.0';
	$registry = xfacets_phase_c_registry();
	$registry['search_analytics_dpa']['accept_url'] = 'http://localhost/wpxfacets.com/dpa/';
	$client = new XFacets_Index_Slot_API_Client( static function () use ( &$registry ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $registry ) );
	} );

	xfacets_same(  $registry, $client->list_slots(), 'The configured local DPA page was rejected.' );

	$registry['search_analytics_dpa']['accept_url'] = 'http://localhost/another-site/dpa/';
	xfacets_error(  $client->list_slots(), 'xfacets_index_slot_invalid_list', 'A different localhost site path was accepted.' );

	$registry['search_analytics_dpa']['accept_url'] = 'http://localhost:8080/wpxfacets.com/dpa/';
	xfacets_error(  $client->list_slots(), 'xfacets_index_slot_invalid_list', 'A different localhost port was accepted.' );

	$GLOBALS['xfacets_phase_c_api_base'] = null;
};

$tests['claim_sends_only_slot_context_and_persists_protected_assignment'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'fresh_claim' ), $requests ) );
	$assignment = $client->claim( 1, 0 );
	xfacets_true(  $assignment instanceof \XFacets\Indexables\XFacets_Index_Slot_Assignment, 'A valid protected assignment was rejected.' );
	xfacets_same(  '/index-slots/claim', $requests[0]['path'], 'The claim used the wrong endpoint.' );
	xfacets_same(  array( 'schema_version', 'slot', 'installation_id', 'site_url', 'expected_revision' ), array_keys( $requests[0]['body'] ), 'Claim sent fields outside the allowlist.' );
	xfacets_true(  false === strpos( json_encode( $requests[0]['body'] ), 'product_index' ), 'Claim submitted a physical index name.' );
	xfacets_true(  $assignment->uses_language_partitions(), 'A fresh claim was not a partition assignment.' );
	xfacets_same(  null, $assignment->committed_manifest_revision(), 'A fresh claim invented a committed manifest.' );
	xfacets_true(  $assignment->requires_full_sync(), 'A fresh claim did not wait for its full sync.' );
	// Persistence now belongs to the coordinator; the stored exact response must round-trip through the barrier.
	$GLOBALS['xfacets_phase_c_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $assignment->to_array();
	xfacets_same(  $assignment->to_array(), \XFacets\Indexables\XFacets_Index_Slot_Assignment::current()->to_array(), 'The validated assignment did not round-trip through the authoritative barrier.' );
	xfacets_same(  xfacets_phase_c_provider_body( 'fresh_claim' ), xfacets_phase_c_stored_assignment(), 'The persisted assignment differs from the exact control-plane response.' );
	$browser = $assignment->to_browser_array();
	xfacets_true(  ! isset( $browser['product_index'], $browser['analytics_index'], $browser['cache_server_id'] ), 'The browser projection leaked protected identity.' );
};

/**
 * A fresh claim is already a waiting partition: its replay and the bootstrap mode negotiation that
 * precedes a full sync return the same exact assignment, which persists unchanged.
 */
$tests['fresh_claim_replay_and_bootstrap_negotiation_keep_the_exact_waiting_partition'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'fresh_claim', 'fresh_claim_replay', 'fresh_negotiation' ), $requests ) );
	$claimed = $client->claim( 1, 0 );
	$replayed = $client->claim( 1, 0 );
	$negotiated = $client->negotiate_language_partitions( $replayed );

	xfacets_same( $claimed->to_array(), $replayed->to_array(), 'A claim replay changed the assignment.' );
	xfacets_same( '/index-slots/mode', $requests[2]['path'], 'Bootstrap negotiation used the wrong endpoint.' );
	xfacets_same( 'language_partitions_v1', $requests[2]['body']['index_mode'], 'Bootstrap negotiation omitted its one-way mode.' );
	xfacets_same( 1, $requests[2]['body']['expected_revision'], 'Bootstrap negotiation did not bind the claimed revision.' );
	xfacets_same( xfacets_phase_c_provider_body( 'fresh_claim' ), $negotiated->to_array(), 'Bootstrap negotiation changed a waiting partition.' );
	$GLOBALS['xfacets_phase_c_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $negotiated->to_array();
	xfacets_same( xfacets_phase_c_provider_body( 'fresh_claim' ), xfacets_phase_c_stored_assignment(), 'The persisted waiting partition drifted.' );
};

/** A claimant of a released partition slot is bound to the manifest the slot still serves. */
$tests['reclaimed_slot_assignment_keeps_its_retained_manifest_binding'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'reclaim_retained_binding' ), $requests ) );
	$claimed = $client->claim( 1, 3 );

	xfacets_true( $claimed->uses_language_partitions(), 'A reclaimed partition slot was not a partition assignment.' );
	xfacets_same( 9, $claimed->committed_manifest_revision(), 'The retained manifest binding was lost.' );
	xfacets_true( $claimed->requires_full_sync(), 'A reclaimed slot did not wait for its own full sync.' );
	xfacets_same( xfacets_phase_c_provider_body( 'reclaim_retained_binding' ), $claimed->to_array(), 'The retained binding was not kept exactly.' );
};

/** Control-plane ownership and revision refusals reach the caller with their exact code and status. */
$tests['control_plane_slot_refusals_keep_their_exact_code_and_status'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'slot_occupied', 'stale_revision' ), $requests ) );
	$occupied = $client->claim( 2, 3 );
	xfacets_error( $occupied, 'xfacets_index_slot_control_plane_xfs_index_slot_slot_occupied', 'An occupied slot was assigned.' );
	xfacets_same( 409, $occupied->get_error_data()['status'] ?? null, 'The occupied-slot status was lost.' );
	$stale = $client->claim( 3, 1 );
	xfacets_error( $stale, 'xfacets_index_slot_control_plane_xfs_index_slot_revision_conflict', 'A stale claim was assigned.' );
	xfacets_same( 409, $stale->get_error_data()['status'] ?? null, 'The revision-conflict status was lost.' );
};

$tests['switch_and_connected_ack_use_current_identity_and_revalidate_response'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'switch_to_fresh_target', 'partition_ack_without_manifest' ), $requests ) );
	$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_provider_body( 'partition_ack' ) );
	$switched = $client->switch_slot( $current, 2, 2 );
	xfacets_same(  '/index-slots/switch', $requests[0]['path'], 'The switch used the wrong endpoint.' );
	xfacets_same(  1, $requests[0]['body']['from_slot'], 'The switch did not bind the current slot.' );
	xfacets_same(  2, $requests[0]['body']['slot'], 'The switch did not bind the selected slot.' );
	xfacets_true(  ! $switched->analytics_eligible(), 'A secondary switch enabled analytics.' );
	xfacets_true(  $switched->uses_language_partitions(), 'A fresh switch target was not a partition assignment.' );
	xfacets_same(  null, $switched->committed_manifest_revision(), 'A fresh switch target invented a manifest.' );
	xfacets_same(  xfacets_phase_c_provider_body( 'switch_to_fresh_target' ), $switched->to_array(), 'The switched assignment differs from the exact response.' );

	// A waiting partition acknowledges only with its committed manifest; the provider refuses null.
	$refused = $client->mark_connected( $switched );
	xfacets_same(  '/index-slots/connected', $requests[1]['path'], 'The sync acknowledgement used the wrong endpoint.' );
	xfacets_same(  array( 'schema_version', 'slot', 'installation_id', 'expected_revision', 'committed_manifest_revision' ), array_keys( $requests[1]['body'] ), 'A partition acknowledgement omitted its manifest field.' );
	xfacets_error( $refused, 'xfacets_index_slot_control_plane_xfs_index_slot_invalid_manifest_revision', 'A partition connected without a committed manifest.' );
	xfacets_same(  400, $refused->get_error_data()['status'] ?? null, 'The refused acknowledgement lost its status.' );
};

/** A retired provider response is refused even when the outgoing binding is current. */
$tests['retired_owner_acknowledgement_response_is_refused'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'legacy_owner_ack' ), $requests ) );
	$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_partition_assignment( 1, 1, 11 ) );
	$before = $current->to_array();
	$connected = $client->mark_connected( $current, 11 );
	xfacets_same( array( 'schema_version', 'slot', 'installation_id', 'expected_revision', 'committed_manifest_revision' ), array_keys( $requests[0]['body'] ), 'Current acknowledgement omitted its manifest.' );
	xfacets_error( $connected, 'xfacets_index_slot_invalid_index_mode', 'The retired provider response reopened a legacy assignment.' );
	xfacets_same( $before, $current->to_array(), 'Refusal changed the current binding.' );
};

$tests['database_copy_reconnect_sends_distinct_source_and_new_installation_id'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'reconnect_to_fresh_target', 'reconnect_to_committed_partition' ), $requests ) );
	$result = $client->reconnect_copy( 1, 3, 1, 'source-installation', 'new-local-installation' );

	xfacets_true( $result instanceof \XFacets\Indexables\XFacets_Index_Slot_Assignment, 'The copied-site assignment was rejected.' );
	xfacets_same( '/index-slots/reconnect-copy', $requests[0]['path'], 'The reconnection used the wrong endpoint.' );
	xfacets_same( array( 'schema_version', 'source_slot', 'slot', 'source_installation_id', 'new_installation_id', 'site_url', 'expected_revision' ), array_keys( $requests[0]['body'] ), 'The reconnection sent fields outside its exact allowlist.' );
	xfacets_same( 'source-installation', $requests[0]['body']['source_installation_id'], 'The source installation identity was lost.' );
	xfacets_same( 'new-local-installation', $requests[0]['body']['new_installation_id'], 'The copy did not use a distinct identity.' );
	xfacets_true( $result->uses_language_partitions() && null === $result->committed_manifest_revision(), 'A fresh reconnection target was not a waiting partition.' );
	xfacets_same( xfacets_phase_c_provider_body( 'reconnect_to_fresh_target' ), $result->to_array(), 'The reconnected assignment differs from the exact response.' );

	// Reconnecting onto the copy's own committed partition keeps the manifest it still serves.
	$retained = $client->reconnect_copy( 1, 2, 4, 'source-installation', 'second-local-installation' );
	xfacets_same( 22, $retained->committed_manifest_revision(), 'The reconnected copy lost its committed manifest binding.' );
	xfacets_true( $retained->requires_full_sync(), 'A reconnected copy did not wait for its own full sync.' );
	xfacets_same( xfacets_phase_c_provider_body( 'reconnect_to_committed_partition' ), $retained->to_array(), 'The retained reconnection differs from the exact response.' );
};

$tests['partition_mode_and_manifest_acknowledgement_are_explicit'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'legacy_owner_negotiation', 'legacy_owner_partition_ack' ), $requests ) );
	// An owner stored before partition mode negotiates it explicitly before its first partition sync.
	$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_assignment( 1 ) );
	$partitioned = $client->negotiate_language_partitions( $current );
	$connected = $client->mark_connected( $partitioned, 9 );

	xfacets_same( '/index-slots/mode', $requests[0]['path'], 'Partition negotiation used the wrong endpoint.' );
	xfacets_same( 'language_partitions_v1', $requests[0]['body']['index_mode'], 'Partition negotiation omitted its one-way mode.' );
	xfacets_same( xfacets_phase_c_provider_body( 'legacy_owner_negotiation' ), $partitioned->to_array(), 'The negotiated partition differs from the exact response.' );
	xfacets_same( '/index-slots/connected', $requests[1]['path'], 'Manifest acknowledgement used the wrong endpoint.' );
	xfacets_same( 9, $requests[1]['body']['committed_manifest_revision'], 'Manifest acknowledgement changed its committed revision.' );
	xfacets_same( 9, $connected->committed_manifest_revision(), 'The acknowledged manifest was not retained.' );
	xfacets_same( xfacets_phase_c_provider_body( 'legacy_owner_partition_ack' ), $connected->to_array(), 'The manifest acknowledgement differs from the exact response.' );
};

$tests['product_reset_uses_the_confirmed_logical_control_plane_contract'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'partition_reset' ), $requests ) );
	$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_provider_body( 'partition_ack' ) );
	$reset = $client->reset_product_index( $current );

	xfacets_same(  '/index-slots/reset-product', $requests[0]['path'], 'Product reset used the wrong control-plane endpoint.' );
	xfacets_same(
		array( 'schema_version', 'slot', 'installation_id', 'expected_revision', 'confirmation' ),
		array_keys( $requests[0]['body'] ),
		'Product reset sent fields outside its exact logical command.'
	);
	xfacets_same(  'reset_product_index_v1', $requests[0]['body']['confirmation'], 'Product reset lost its versioned confirmation.' );
	xfacets_true(  false === strpos( json_encode( $requests[0]['body'] ), 'xfs-516-slot' ), 'Product reset sent a physical target.' );
	xfacets_true(  $reset instanceof \XFacets\Indexables\XFacets_Index_Slot_Assignment && $reset->requires_full_sync(), 'A valid reset assignment was rejected.' );
	xfacets_same(  null, $reset->committed_manifest_revision(), 'A reset kept the removed manifest binding.' );
	xfacets_true(  $reset->uses_language_partitions(), 'A reset changed the partition mode.' );
	xfacets_same(  xfacets_phase_c_provider_body( 'partition_reset' ), $reset->to_array(), 'The reset assignment differs from the exact response.' );
};

$tests['quota_sends_only_protected_context_and_rejects_inconsistent_capacity'] = static function (): void {
	$captured = null;
	$response = xfacets_phase_c_quota();
	$client = new XFacets_Index_Slot_API_Client( static function ( $path, $args ) use ( &$captured, &$response ) {
		$captured = array( 'path' => $path, 'body' => json_decode( $args['body'], true ) );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	} );
	// A refresh replaces only the exact stored bytes it read, so the caller holds a stored snapshot.
	$GLOBALS['xfacets_phase_c_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_phase_c_assignment( 1 );
	$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
	$quota = $client->reserve_quota( $assignment, 'full_sync', 800 );

	xfacets_same(  '/index-slots/quota', $captured['path'], 'Quota used the wrong endpoint.' );
	xfacets_same( 
		array( 'schema_version', 'slot', 'installation_id', 'expected_revision', 'operation', 'desired_products' ),
		array_keys( $captured['body'] ),
		'Quota sent fields outside the exact command allowlist.'
	);
	xfacets_same(  800, $captured['body']['desired_products'], 'Quota did not send the requested absolute slot size.' );
	xfacets_true(  false === strpos( json_encode( $captured['body'] ), 'xfs-516-slot' ), 'Quota leaked a physical index name to the command.' );
	xfacets_same(  600, $quota['slot_capacity'], 'A valid subscription-wide capacity was rejected.' );

	$response['assignment_revision'] = 3;
	$refreshed = $client->reserve_quota( $assignment, 'full_sync', 800 );
	xfacets_same(  3, $refreshed['assignment_revision'], 'A harmless shared-registry advance was rejected.' );
	xfacets_same(  3, \XFacets\Indexables\XFacets_Index_Slot_Assignment::current()->revision(), 'The protected local assignment did not adopt the newer shared revision.' );

	$response['available_additions'] = 581;
	xfacets_error(  $client->reserve_quota( $assignment, 'full_sync', 800 ), 'xfacets_index_slot_invalid_quota', 'An inconsistent quota response was accepted.' );
	$response = xfacets_phase_c_quota();
	$response['physical_index'] = 'xfs-516-slot-1-products';
	xfacets_error(  $client->reserve_quota( $assignment, 'full_sync', 800 ), 'xfacets_index_slot_invalid_quota', 'An unknown physical-name field was accepted in quota output.' );
};

$tests['gateway_entitlement_uses_only_logical_assignment_context_and_exact_output'] = static function (): void {
	$captured = null;
	$response = xfacets_phase_c_gateway_entitlement();
	$client = new XFacets_Index_Slot_API_Client( static function ( $path, $args ) use ( &$captured, &$response ) {
		$captured = array( 'path' => $path, 'body' => json_decode( $args['body'], true ) );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	} );
	$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_assignment( 1 ) );
	$entitlement = $client->issue_gateway_entitlement( $assignment );

	xfacets_same(  '/index-slots/entitlement', $captured['path'], 'Gateway entitlement used the wrong endpoint.' );
	xfacets_same( 
		array( 'schema_version', 'slot', 'installation_id', 'expected_revision', 'entitlement_contract_version' ),
		array_keys( $captured['body'] ),
		'Gateway entitlement sent fields outside the exact logical assignment context.'
	);
	xfacets_same(  3, $captured['body']['entitlement_contract_version'], 'Local Popular Facets must not require the undeployed v4 entitlement contract.' );
	xfacets_true(  false === strpos( json_encode( $captured['body'] ), 'xfs-516-slot' ), 'Gateway entitlement sent a physical target.' );
	xfacets_same(  $response, $entitlement, 'A valid gateway entitlement envelope was rejected.' );

	$response['physical_index'] = 'xfs-516-slot-1-products';
	xfacets_error( 
		$client->issue_gateway_entitlement( $assignment ),
		'xfacets_index_slot_invalid_gateway_entitlement',
		'Gateway entitlement accepted an unknown physical-target field.'
	);
};

$tests['deployed_v3_provider_accepts_the_request_without_managed_facet_usage'] = static function (): void {
	$client = new XFacets_Index_Slot_API_Client( static function ( $path, $args ) {
		$body = json_decode( $args['body'], true );
		$keys = array_keys( $body );
		sort( $keys );
		if ( '/index-slots/entitlement' !== $path
			|| array( 'entitlement_contract_version', 'expected_revision', 'installation_id', 'schema_version', 'slot' ) !== $keys
			|| 3 !== $body['entitlement_contract_version'] ) {
			return array( 'response' => array( 'code' => 400 ), 'body' => json_encode( array( 'code' => 'xfs_index_slot_invalid_fields', 'message' => 'The index-slot request fields are invalid.' ) ) );
		}

		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_phase_c_gateway_entitlement() ) );
	} );
	$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_partition_assignment( 1, 2, 14 ) );

	xfacets_same( xfacets_phase_c_gateway_entitlement(), $client->issue_gateway_entitlement( $assignment ), 'The deployed product/suggestions entitlement provider rejected the client request.' );
};

/**
 * The client requests the index-binding contract 3 and accepts only that integer answer, on a
 * `legacy_v1` and a partition assignment alike. The former contracts 1 and 2, the retired managed
 * Facet Usage contract 4 and malformed versions fail closed.
 */
$tests['gateway_entitlement_envelope_accepts_only_integer_contract_3'] = static function (): void {
	$response = xfacets_phase_c_gateway_entitlement();
	$client   = new XFacets_Index_Slot_API_Client( static function () use ( &$response ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	} );
	foreach ( array( 'legacy_v1' => xfacets_phase_c_assignment( 1 ), 'partition' => xfacets_phase_c_partition_assignment( 1, 2, 14 ) ) as $label => $payload ) {
		$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $payload );
		$response   = xfacets_phase_c_gateway_entitlement();
		xfacets_same( $response, $client->issue_gateway_entitlement( $assignment ), 'A valid v3 entitlement envelope was rejected for a ' . $label . ' assignment.' );
		foreach ( array( 1, 2, 4, '3', '1', 0, 5, null ) as $version ) {
			$response = array_merge( xfacets_phase_c_gateway_entitlement(), array( 'contract_version' => $version ) );
			xfacets_error( $client->issue_gateway_entitlement( $assignment ), 'xfacets_index_slot_invalid_gateway_entitlement', 'Entitlement contract ' . var_export( $version, true ) . ' was accepted for a ' . $label . ' assignment.' );
		}
	}
};

$tests['unknown_or_tampered_assignment_fields_fail_closed'] = static function (): void {
	$unknown = xfacets_phase_c_assignment( 1 );
	$unknown['physical_alias'] = '*';
	xfacets_error(  \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $unknown ), 'xfacets_index_slot_invalid_schema', 'An unknown protected-assignment field was accepted.' );
	$tampered = xfacets_phase_c_assignment( 2 );
	$tampered['analytics_eligible'] = true;
	$tampered['analytics_index'] = 'xfs-516-slot-2-products-search-analytics-v1';
	xfacets_error(  \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $tampered ), 'xfacets_index_slot_assignment_mismatch', 'A secondary assignment received analytics.' );
};

/**
 * XFT-197 release: one confirmed context is sent exactly, through the real signed updater
 * transport, and produces the byte-identical body and HMAC the control-plane candidate accepted.
 * The release uses the captured identity, not the stored one, and writes no option.
 */
$tests['release_sends_the_exact_signed_command_the_control_plane_accepted'] = static function (): void {
	$GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] = 'stored-installation-differs';
	$GLOBALS['xfacets_phase_c_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_phase_c_partition_assignment( 2, 5, 6 );
	$options = $GLOBALS['xfacets_phase_c_options'];
	$GLOBALS['xfacets_phase_c_http_response'] = xfacets_phase_c_provider( 'release_released' );

	$result = ( new XFacets_Index_Slot_API_Client() )->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' );
	$request = $GLOBALS['xfacets_phase_c_http'];
	$GLOBALS['xfacets_phase_c_http_response'] = null;

	xfacets_same( 'https://www.wpxfacets.com/wp-json/xfacets/v1.0/index-slots/release', $request['url'], 'The release used the wrong endpoint or leaked credentials into the URL.' );
	xfacets_same( 'POST', $request['args']['method'], 'The release was not a POST.' );
	xfacets_same( xfacets_phase_c_release_body(), $request['args']['body'], 'The release body differs from the exact six-key command the control plane accepted.' );
	xfacets_same( xfacets_phase_c_release_signature(), $request['args']['headers']['X-Facets-Signature'], 'The release HMAC differs from the one the control plane verified.' );
	xfacets_same( 'Bearer license-key', $request['args']['headers']['Authorization'], 'The release did not authenticate with the license bearer.' );
	xfacets_same( 'application/json', $request['args']['headers']['Content-Type'], 'The release was not sent as JSON.' );
	xfacets_same( xfacets_phase_c_provider_body( 'release_released' ), $result, 'The exact released envelope was not returned.' );
	xfacets_same( $options, $GLOBALS['xfacets_phase_c_options'], 'A release changed an option, the assignment or the installation identity.' );
};

/**
 * A current `not_assigned` observation stays an observation even when its revision equals the one a
 * successful release would report. A retry resends the original revision unchanged.
 */
$tests['release_keeps_released_and_a_current_not_assigned_observation_distinct'] = static function (): void {
	$options = $GLOBALS['xfacets_phase_c_options'];
	$client  = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array( 'release_released', 'release_not_assigned_replay', 'release_not_assigned_never_claimed', 'release_not_assigned_never_claimed' ), $requests ) );

	xfacets_same( xfacets_phase_c_provider_body( 'release_released' ), $client->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' ), 'The released envelope was not returned exactly.' );
	$replay = $client->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' );
	xfacets_same( 'not_assigned', $replay['outcome'] ?? null, 'A retry observation was reported as a release.' );
	xfacets_same( xfacets_phase_c_provider_body( 'release_not_assigned_replay' ), $replay, 'The replay observation was changed.' );
	xfacets_same( $requests[0], $requests[1], 'A retry did not resend the original confirmed command.' );
	xfacets_same( 5, $requests[1]['body']['expected_revision'], 'A retry advanced the confirmed revision.' );

	xfacets_same( xfacets_phase_c_provider_body( 'release_not_assigned_never_claimed' ), $client->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' ), 'An observation at the confirmed revision was refused.' );
	xfacets_same( xfacets_phase_c_provider_body( 'release_not_assigned_never_claimed' ), $client->release_slot( 2, 1, 'https://shop.example/', 'synthetic-installation-0001' ), 'An observation after the confirmed revision was refused.' );
	foreach ( $requests as $request ) {
		xfacets_same( '/index-slots/release', $request['path'], 'The release used the wrong endpoint.' );
		xfacets_same( array( 'schema_version', 'slot', 'installation_id', 'site_url', 'expected_revision', 'confirmation' ), array_keys( $request['body'] ), 'The release sent fields outside its exact command.' );
		xfacets_same( 'release_slot_v1', $request['body']['confirmation'], 'The release lost its versioned confirmation.' );
	}
	xfacets_same( 4, count( $requests ), 'The client retried, listed or refreshed on its own.' );
	xfacets_same( $options, $GLOBALS['xfacets_phase_c_options'], 'A release outcome wrote an option.' );
};

/** Every refusal keeps request()'s exact typed code and HTTP status; none becomes an outcome. */
$tests['release_refusals_keep_their_exact_typed_code_and_status'] = static function (): void {
	$cases = array(
		'release_revision_conflict'          => array( 'xfacets_index_slot_control_plane_xfs_index_slot_revision_conflict', 409 ),
		'release_site_url_mismatch'          => array( 'xfacets_index_slot_control_plane_xfs_index_slot_site_url_mismatch', 409 ),
		'release_source_assignment_mismatch' => array( 'xfacets_index_slot_control_plane_xfs_index_slot_source_assignment_mismatch', 409 ),
		'release_revision_invalid'           => array( 'xfacets_index_slot_control_plane_xfs_index_slot_release_revision_invalid', 409 ),
		'release_registry_upgrade_required'  => array( 'xfacets_index_slot_control_plane_xfs_index_slot_registry_upgrade_required', 409 ),
		'release_cache_server_unavailable'   => array( 'xfacets_index_slot_control_plane_xfs_index_slot_cache_server_unavailable', 409 ),
		'release_invalid_signature'          => array( 'xfacets_index_slot_control_plane_xfs_index_slot_invalid_signature', 401 ),
		'release_inactive_subscription'      => array( 'xfacets_index_slot_control_plane_xfs_index_slot_inactive_subscription', 401 ),
		'release_forbidden'                  => array( 'xfacets_index_slot_control_plane_xfs_index_slot_inactive_subscription', 403 ),
		'release_no_route'                   => array( 'xfacets_index_slot_control_plane_rest_no_route', 404 ),
		'release_corrupt_state'              => array( 'xfacets_index_slot_control_plane_xfs_index_slot_corrupt_state', 500 ),
		'release_gateway_unavailable'        => array( 'xfacets_index_slot_control_plane_request_failed', 503 ),
	);
	$options = $GLOBALS['xfacets_phase_c_options'];
	$client  = new XFacets_Index_Slot_API_Client( xfacets_phase_c_provider_transport( array_keys( $cases ), $requests ) );
	foreach ( $cases as $scenario => list( $code, $status ) ) {
		$result = $client->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' );
		xfacets_error( $result, $code, 'The ' . $scenario . ' answer lost its typed code or became an outcome.' );
		xfacets_same( array( 'status' => $status ), $result->get_error_data(), 'The ' . $scenario . ' answer lost its HTTP status.' );
	}
	xfacets_same( count( $cases ), count( $requests ), 'A refusal triggered a retry, list or refresh.' );
	xfacets_same( $options, $GLOBALS['xfacets_phase_c_options'], 'A refused release wrote an option.' );
};

/** A transport failure is returned unchanged, and a missing license sends nothing. */
$tests['release_transport_failure_and_missing_license_are_returned_unchanged'] = static function (): void {
	$options = $GLOBALS['xfacets_phase_c_options'];
	$failure = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	$calls   = 0;
	$client  = new XFacets_Index_Slot_API_Client( static function () use ( $failure, &$calls ) {
		++$calls;
		return $failure;
	} );
	xfacets_same( $failure, $client->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' ), 'A transport failure was rewritten or classified.' );
	xfacets_same( 1, $calls, 'A transport failure was retried automatically.' );

	$GLOBALS['xfacets_phase_c_http'] = null;
	unset( $GLOBALS['xfacets_phase_c_options']['xfacets_settings']['auth'] );
	xfacets_error( ( new XFacets_Index_Slot_API_Client() )->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' ), 'authentication', 'A release without license credentials was not refused locally.' );
	xfacets_same( null, $GLOBALS['xfacets_phase_c_http'], 'A release without license credentials reached HTTP.' );
	$GLOBALS['xfacets_phase_c_options'] = $options;
};

/** A 200 that is not exactly the accepted four-key envelope for this command is never an outcome. */
$tests['release_rejects_malformed_mismatched_or_coerced_success_bodies'] = static function (): void {
	$valid    = xfacets_phase_c_provider_body( 'release_released' );
	$observed = xfacets_phase_c_provider_body( 'release_not_assigned_never_claimed' );
	$bodies   = array(
		'extra field'                     => json_encode( $valid + array( 'installation_id' => 'synthetic-installation-0001' ) ),
		'physical name'                   => json_encode( $valid + array( 'product_index' => 'xfs-516-slot-2-products' ) ),
		'missing revision'                => json_encode( array_diff_key( $valid, array( 'assignment_revision' => true ) ) ),
		'missing outcome'                 => json_encode( array_diff_key( $valid, array( 'outcome' => true ) ) ),
		'schema version 2'                => json_encode( array_merge( $valid, array( 'schema_version' => 2 ) ) ),
		'string schema version'           => json_encode( array_merge( $valid, array( 'schema_version' => '1' ) ) ),
		'boolean schema version'          => json_encode( array_merge( $valid, array( 'schema_version' => true ) ) ),
		'other slot'                      => json_encode( array_merge( $valid, array( 'slot' => 3 ) ) ),
		'string slot'                     => json_encode( array_merge( $valid, array( 'slot' => '2' ) ) ),
		'unknown outcome'                 => json_encode( array_merge( $valid, array( 'outcome' => 'reset' ) ) ),
		'outcome case'                    => json_encode( array_merge( $valid, array( 'outcome' => 'Released' ) ) ),
		'null outcome'                    => json_encode( array_merge( $valid, array( 'outcome' => null ) ) ),
		'string revision'                 => json_encode( array_merge( $valid, array( 'assignment_revision' => '6' ) ) ),
		'float revision'                  => '{"schema_version":1,"outcome":"released","slot":2,"assignment_revision":6.0}',
		'released without advancing'     => json_encode( array_merge( $valid, array( 'assignment_revision' => 5 ) ) ),
		'released past the next revision' => json_encode( array_merge( $valid, array( 'assignment_revision' => 7 ) ) ),
		'observation before confirmation' => json_encode( array_merge( $observed, array( 'assignment_revision' => 4 ) ) ),
		'list instead of object'          => '[]',
	);
	$options = $GLOBALS['xfacets_phase_c_options'];
	$body    = '';
	$client  = new XFacets_Index_Slot_API_Client( static function () use ( &$body ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => $body );
	} );
	foreach ( $bodies as $label => $body ) {
		xfacets_error( $client->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' ), 'xfacets_index_slot_invalid_release_response', 'A success body with ' . $label . ' was accepted.' );
	}
	foreach ( array( 'not json' => 'released', 'json null' => 'null' ) as $label => $body ) {
		xfacets_error( $client->release_slot( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' ), 'xfacets_index_slot_invalid_response', 'An unreadable success body (' . $label . ') was accepted.' );
	}
	xfacets_same( $options, $GLOBALS['xfacets_phase_c_options'], 'A refused success body wrote an option.' );
};

/** Invalid captured context is refused before any HTTP and never creates an installation identity. */
$tests['release_refuses_invalid_captured_context_without_http_or_identity'] = static function (): void {
	unset( $GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] );
	$options = $GLOBALS['xfacets_phase_c_options'];
	$calls   = 0;
	$client  = new XFacets_Index_Slot_API_Client( static function () use ( &$calls ) {
		++$calls;
		return xfacets_phase_c_provider( 'release_released' );
	} );
	$valid = array( 2, 5, 'https://shop.example/', 'synthetic-installation-0001' );
	$cases = array(
		'slot 0'                 => array( 0 => 0 ),
		'slot 4'                 => array( 0 => 4 ),
		'string slot'            => array( 0 => '2' ),
		'null slot'              => array( 0 => null ),
		'negative revision'      => array( 1 => -1 ),
		'string revision'        => array( 1 => '5' ),
		'float revision'         => array( 1 => 5.0 ),
		'empty URL'              => array( 2 => '' ),
		'non-web URL'            => array( 2 => 'ftp://shop.example/' ),
		'relative URL'           => array( 2 => '/shop' ),
		'URL with credentials'   => array( 2 => 'https://user:pass@shop.example/' ),
		'URL with fragment'      => array( 2 => 'https://shop.example/#top' ),
		'non-string URL'         => array( 2 => 123 ),
		'short identity'         => array( 3 => 'short' ),
		'padded identity'        => array( 3 => ' synthetic-installation-0001 ' ),
		'long identity'          => array( 3 => str_repeat( 'a', 201 ) ),
		'control character'      => array( 3 => "synthetic\ninstallation" ),
		'empty identity'         => array( 3 => '' ),
		'non-string identity'    => array( 3 => 12345678 ),
	);
	foreach ( $cases as $label => $override ) {
		$arguments = array_replace( $valid, $override );
		xfacets_error( $client->release_slot( ...$arguments ), 'xfacets_index_slot_invalid_release_context', 'A release with ' . $label . ' was accepted.' );
	}
	xfacets_same( 0, $calls, 'Invalid release context reached HTTP.' );
	xfacets_same( $options, $GLOBALS['xfacets_phase_c_options'], 'Invalid release context created or changed an option.' );
	xfacets_true( ! isset( $GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] ), 'A release generated an installation identity.' );

	xfacets_same( xfacets_phase_c_provider_body( 'release_released' ), $client->release_slot( ...$valid ), 'The valid captured context was refused.' );
	xfacets_true( ! isset( $GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] ), 'A successful release generated an installation identity.' );
};

/** Owner consent uses the actual signer; all values are synthetic and no option is written. */
$tests['semantic_consent_read_and_write_sign_exact_context_without_local_mutation'] = static function (): void {
	$GLOBALS['xfacets_phase_c_api_base'] = null;
	$GLOBALS['xfacets_phase_c_options']['xfacets_settings'] = array( 'auth' => array( 'licence_key' => 'license-key', 'licence_secret' => 'license-secret' ) );
	$GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] = 'synthetic-installation-0001';
	$GLOBALS['xfacets_phase_c_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_phase_c_partition_assignment( 2, 5 );
	$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
	$before = $GLOBALS['xfacets_phase_c_options'];
	$client = new XFacets_Index_Slot_API_Client();
	foreach ( array( false, true ) as $write ) {
		$reply = array( 'schema_version' => 1, 'assignment_revision' => 5, 'enabled' => $write, 'consent_revision' => $write ? 1 : 0 );
		$GLOBALS['xfacets_phase_c_http_response'] = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $reply ) );
		$result = $write ? $client->set_semantic_search_consent( $current, true, 0 ) : $client->semantic_search_consent( $current );
		xfacets_same( $reply, $result, 'Valid consent reply was refused.' );
		$request = $GLOBALS['xfacets_phase_c_http'];
		$payload = array( 'action' => 'semantic_search_consent', 'schema_version' => 1, 'slot' => 2, 'installation_id' => 'synthetic-installation-0001', 'expected_revision' => 5 );
		if ( $write ) { $payload['enabled'] = true; $payload['expected_consent_revision'] = 0; }
		xfacets_same( json_encode( $payload, JSON_UNESCAPED_SLASHES ), $request['args']['body'], 'Consent command changed its exact field set.' );
		xfacets_same( 'https://www.wpxfacets.com/wp-json/xfacets/v1.0/index-slots/semantic-search-consent', $request['url'], 'Wrong consent endpoint.' );
		$data = array( 'host' => 'www.wpxfacets.com', 'request_uri' => '/wp-json/xfacets/v1.0/index-slots/semantic-search-consent', 'method' => 'POST', 'body' => $request['args']['body'] );
		xfacets_same( hash_hmac( 'sha256', json_encode( $data ), 'license-secret' ), $request['args']['headers']['X-Facets-Signature'], 'Consent body was not signed by the existing transport.' );
		xfacets_same( 'Bearer license-key', $request['args']['headers']['Authorization'], 'Consent lost owner authentication.' );
		xfacets_same( $before, $GLOBALS['xfacets_phase_c_options'], 'Consent transport changed local state.' );
	}
};

$tests['semantic_consent_missing_or_invalid_identity_never_creates_or_sends'] = static function (): void {
	$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_partition_assignment( 2, 5 ) );
	$calls = 0;
	$client = new XFacets_Index_Slot_API_Client( static function () use ( &$calls ) { ++$calls; return array(); } );
	foreach ( array( null, '', 'short', ' synthetic-installation-0001', "synthetic\nidentity" ) as $identity ) {
		unset( $GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] );
		if ( null !== $identity ) { $GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] = $identity; }
		$before = $GLOBALS['xfacets_phase_c_options'];
		xfacets_error( $client->semantic_search_consent( $current ), 'xfacets_index_slot_invalid_semantic_search_consent_context', 'Invalid saved identity was used.' );
		xfacets_error( $client->set_semantic_search_consent( $current, false, 0 ), 'xfacets_index_slot_invalid_semantic_search_consent_context', 'Disable created a missing identity.' );
		xfacets_same( $before, $GLOBALS['xfacets_phase_c_options'], 'Consent generated or changed an identity.' );
	}
	xfacets_same( 0, $calls, 'Missing identity reached transport.' );
};

$tests['semantic_consent_strict_write_fields_and_response_fences'] = static function (): void {
	$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_partition_assignment( 2, 5 ) );
	$GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] = 'synthetic-installation-0001';
	$calls = 0;
	$reply = array( 'schema_version' => 1, 'assignment_revision' => 5, 'enabled' => true, 'consent_revision' => 4 );
	$client = new XFacets_Index_Slot_API_Client( static function () use ( &$calls, &$reply ) { ++$calls; return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $reply ) ); } );
	foreach ( array( array( 'true', 0 ), array( 1, 0 ), array( null, 0 ), array( true, '0' ), array( true, -1 ), array( false, 2147483648 ) ) as $invalid ) {
		xfacets_error( $client->set_semantic_search_consent( $current, ...$invalid ), 'xfacets_index_slot_invalid_semantic_search_consent', 'Invalid mutation value reached transport.' );
	}
	xfacets_same( 0, $calls, 'Invalid mutation performed I/O.' );
	$valid = $reply;
	$cases = array( array( 'schema_version' => '1' ), array( 'assignment_revision' => 6 ), array( 'assignment_revision' => 4 ), array( 'enabled' => 1 ), array( 'consent_revision' => 0 ), array( 'consent_revision' => -1 ), array( 'consent_revision' => '4' ), array( 'consent_revision' => 2147483647 ), array( 'consent_revision' => 2147483648 ), array( 'unexpected' => true ) );
	foreach ( $cases as $change ) {
		$reply = array_merge( $valid, $change );
		xfacets_error( $client->semantic_search_consent( $current ), 'xfacets_index_slot_invalid_semantic_search_consent_response', 'Malformed or wrong-binding reply was accepted.' );
	}
	$reply = $valid;
	unset( $reply['enabled'] );
	xfacets_error( $client->semantic_search_consent( $current ), 'xfacets_index_slot_invalid_semantic_search_consent_response', 'Missing response field was accepted.' );
	$reply = $valid;
	xfacets_error( $client->set_semantic_search_consent( $current, false, 3 ), 'xfacets_index_slot_invalid_semantic_search_consent_response', 'Write acknowledged the wrong requested state.' );
	xfacets_error( $client->set_semantic_search_consent( $current, true, 4 ), 'xfacets_index_slot_invalid_semantic_search_consent_response', 'Consent revision did not advance.' );
	xfacets_error( $client->set_semantic_search_consent( $current, true, 2 ), 'xfacets_index_slot_invalid_semantic_search_consent_response', 'Consent revision skipped the expected successor.' );
	xfacets_error( $client->set_semantic_search_consent( $current, true, 5 ), 'xfacets_index_slot_invalid_semantic_search_consent_response', 'Consent revision regressed.' );
};

$tests['semantic_consent_uncertainty_and_refusal_are_returned_once_without_writes'] = static function (): void {
	$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_phase_c_partition_assignment( 2, 5 ) );
	$GLOBALS['xfacets_phase_c_options'][ XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION ] = 'synthetic-installation-0001';
	$before = $GLOBALS['xfacets_phase_c_options'];
	foreach ( array( 403, 409, 503, 'lost_ack' ) as $status ) {
		$calls = 0;
		$error = new WP_Error( 'synthetic_lost_ack', 'Unknown outcome.' );
		$client = new XFacets_Index_Slot_API_Client( static function () use ( &$calls, $status, $error ) { ++$calls; return 'lost_ack' === $status ? $error : array( 'response' => array( 'code' => $status ), 'body' => '{"code":"synthetic_refused"}' ); } );
		$result = $client->set_semantic_search_consent( $current, true, 0 );
		if ( 'lost_ack' === $status ) { xfacets_same( $error, $result, 'Lost acknowledgement was reinterpreted.' ); }
		else { xfacets_error( $result, 'xfacets_index_slot_control_plane_synthetic_refused', 'CP refusal changed.' ); xfacets_same( array( 'status' => $status ), $result->get_error_data(), 'HTTP status was lost.' ); }
		xfacets_same( 1, $calls, 'Consent mutation was retried.' );
		xfacets_same( $before, $GLOBALS['xfacets_phase_c_options'], 'Failed consent mutated local state.' );
	}
};

xfacets_run( $tests, 'Phase C index-slot tests' );

<?php
/** Cutover reconciliation tests for XFacets_Gateway_Client (shared_trial -> dedicated). */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

$GLOBALS['xf_cutover_options']    = array();
$GLOBALS['xf_cutover_transients'] = array();

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['xf_cutover_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ): bool { $GLOBALS['xf_cutover_options'][ $name ] = $value; return true; }
function get_transient( $name ) { return $GLOBALS['xf_cutover_transients'][ $name ] ?? false; }
function set_transient( $name, $value, $expiration ): bool { $GLOBALS['xf_cutover_transients'][ $name ] = $value; return true; }
function delete_transient( $name ): bool { unset( $GLOBALS['xf_cutover_transients'][ $name ] ); return true; }
function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }
function wp_remote_retrieve_header( $response, $name ): string { return ''; }
function wp_generate_uuid4(): string { return '11111111-2222-4333-8444-555555555555'; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-client.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

const XF_CUTOVER_NOW = 1790640000;

function xf_cutover_assignment_data( int $revision = 5, ?int $manifest = 2, bool $requires_sync = false ): array {
	return array(
		'schema_version'              => 1,
		'assignment_revision'         => $revision,
		'cache_server_id'             => 516,
		'slot'                        => 1,
		'role'                        => 'main',
		'label'                       => 'Main',
		'product_index'               => 'xfs-516-slot-1-products',
		'analytics_index'             => 'xfs-516-slot-1-products-search-analytics-v1',
		'analytics_eligible'          => true,
		'requires_full_sync'          => $requires_sync,
		'index_mode'                  => 'language_partitions_v1',
		'committed_manifest_revision' => $manifest,
	);
}

function xf_cutover_status_json( int $revision, ?int $manifest, bool $analytics ): string {
	return (string) json_encode(
		array(
			'api_version'                 => 1,
			'capabilities'                => array(
				'analytics'              => $analytics,
				'analytics_read_main'    => true,
				'products'               => true,
				'query_dsl_v1'           => true,
				'suggestions'            => true,
				'language_partitions_v1' => true,
				'suggestion_matches_v1'  => true,
			),
			'contract_version'            => 3,
			'limits'                      => array(
				'delete_batch_documents' => 50,
				'index_batch_documents'  => 50,
			),
			'products'                    => array(
				'compatible'                    => null !== $manifest,
				'document_count'                => null !== $manifest ? 40 : 0,
				'exists'                        => null !== $manifest,
				'mapping_version'               => null !== $manifest ? 'products-v1' : null,
				'supported_mapping_version'     => 'products-v1',
				'write_reconciliation_required' => false,
				'state'                         => null !== $manifest ? 'connected' : 'sync_required',
				'committed_manifest_searchable' => null !== $manifest,
				'languages'                     => null !== $manifest
					? array(
						array(
							'language'         => 'en',
							'analyzer_profile' => 'en',
							'state'            => 'connected',
							'document_count'   => 40,
						),
					)
					: array(),
			),
			'product_limit'               => 10000,
			'revision'                    => $revision,
			'slot'                        => 1,
			'status'                      => null !== $manifest ? 'ready' : 'degraded',
			'transport_ready'             => true,
			'index_mode'                  => 'language_partitions_v1',
			'committed_manifest_revision' => $manifest,
		)
	);
}

function xf_cutover_list_slots_payload( int $revision, string $connection_state = 'sync_required', ?int $manifest = null ): array {
	return array(
		'schema_version'       => 1,
		'max_slots'            => 3,
		'revision'             => $revision,
		'slots'                => array(
			array(
				'slot'                        => 1,
				'role'                        => 'main',
				'label'                       => 'Main',
				'site_url'                    => 'https://shop.example.com/',
				'connection_state'            => $connection_state,
				'analytics_eligible'          => true,
				'index_mode'                  => 'language_partitions_v1',
				'committed_manifest_revision' => $manifest,
			),
			array(
				'slot'                        => 2,
				'role'                        => 'secondary',
				'label'                       => 'Staging',
				'site_url'                    => '',
				'connection_state'            => 'unassigned',
				'analytics_eligible'          => false,
				'index_mode'                  => 'language_partitions_v1',
				'committed_manifest_revision' => null,
			),
			array(
				'slot'                        => 3,
				'role'                        => 'secondary',
				'label'                       => 'Dev',
				'site_url'                    => '',
				'connection_state'            => 'unassigned',
				'analytics_eligible'          => false,
				'index_mode'                  => 'language_partitions_v1',
				'committed_manifest_revision' => null,
			),
		),
		'search_analytics_dpa' => array(
			'status'     => 'accepted_current',
			'version'    => '2026-10-15-v2',
			'accept_url' => 'https://www.wpxfacets.com/dpa/',
		),
	);
}

function xf_cutover_seed_cached_shared_trial( int $revision = 5, ?int $manifest = 2 ): void {
	$GLOBALS['xf_cutover_options']    = array(
		XFacets_Index_Slot_Assignment::OPTION_NAME => xf_cutover_assignment_data( $revision, $manifest, false ),
	);
	$GLOBALS['xf_cutover_transients'] = array();
	XFacets_Index_Slot_Datastore::reset_memo();

	$assignment = XFacets_Index_Slot_Assignment::current();
	xfacets_true( $assignment instanceof XFacets_Index_Slot_Assignment, 'Fixture assignment did not load.' );

	XFacets_Gateway_Entitlement_Cache::store_entitlement(
		$assignment,
		array(
			'token'      => 'oldhdr.oldpay.oldsig',
			'expires_at' => XF_CUTOVER_NOW + 300,
		),
		'https://trial-es-eu-1.wpxfacets.com',
		XF_CUTOVER_NOW
	);
	XFacets_Gateway_Entitlement_Cache::cache_search_capabilities( $assignment, XF_CUTOVER_NOW, true, true, true );
	XFacets_Gateway_Entitlement_Cache::cache_analytics_capability( $assignment, XF_CUTOVER_NOW, false );
}

function xf_cutover_search_body(): array {
	return array(
		'from'             => 0,
		'size'             => 12,
		'sort'             => array( array( '_score' => array( 'order' => 'desc' ) ) ),
		'_source'          => array( 'includes' => array( 'post_id' ) ),
		'query'            => array( 'match_all' => new stdClass() ),
		'track_total_hits' => true,
	);
}

$tests = array();

$tests['status_reconciles_and_retries_once_on_403_tenant_fenced_cutover'] = static function (): void {
	xf_cutover_seed_cached_shared_trial( 5, 2 );

	$cp = new class() {
		public array $entitlement_revisions = array();
		public int $list_calls             = 0;

		public function issue_gateway_entitlement( XFacets_Index_Slot_Assignment $assignment ): array {
			$this->entitlement_revisions[] = $assignment->revision();
			return array(
				'contract_version' => 3,
				'token_type'       => 'Bearer',
				'expires_in'       => 300,
				'expires_at'       => XF_CUTOVER_NOW + 300,
				'gateway_url'      => 'https://es-516.wpxfacets.com',
				'token'            => 'newhdr.newpay.newsig',
			);
		}

		public function list_slots(): array {
			++$this->list_calls;
			return xf_cutover_list_slots_payload( 6, 'sync_required', null );
		}
	};

	$urls      = array();
	$transport = static function ( string $url, array $args ) use ( &$urls ): array {
		$urls[] = $url;
		if ( str_starts_with( $url, 'https://trial-es-eu-1.wpxfacets.com/' ) ) {
			return array(
				'response' => array( 'code' => 403 ),
				'body'     => json_encode(
					array(
						'error' => array(
							'code'    => 'tenant_fenced',
							'message' => 'This tenant is fenced on this shared host.',
						),
					)
				),
			);
		}
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => xf_cutover_status_json( 6, null, true ),
		);
	};

	$client = new XFacets_Gateway_Client( $transport, $cp, static fn(): int => XF_CUTOVER_NOW, true );
	$status = $client->status();

	xfacets_true( is_array( $status ), 'status() did not recover after 403 tenant_fenced cutover.' );
	xfacets_same( 'degraded', $status['status'], 'Recovered dedicated status should be degraded awaiting full sync.' );
	xfacets_same( 6, $status['revision'], 'Recovered status did not carry the new control-plane revision.' );
	xfacets_same( null, $status['committed_manifest_revision'], 'Recovered status did not clear committed manifest.' );
	xfacets_same(
		array(
			'https://trial-es-eu-1.wpxfacets.com/api/v1/status',
			'https://es-516.wpxfacets.com/api/v1/status',
		),
		$urls,
		'status() did not failover from fenced shared host to dedicated VPS in exactly one retry.'
	);
	xfacets_same( 1, $cp->list_calls, 'Control-plane list_slots() was not called exactly once.' );
	xfacets_same( array( 6 ), $cp->entitlement_revisions, 'Fresh entitlement was not requested at reconciled revision 6.' );
	xfacets_same( true, $client->cached_analytics_capability(), 'Dedicated analytics capability was not cached as true.' );

	$updated = XFacets_Index_Slot_Assignment::current();
	xfacets_true( $updated instanceof XFacets_Index_Slot_Assignment, 'Reconciled assignment disappeared.' );
	xfacets_same( 6, $updated->revision(), 'Local assignment revision was not updated.' );
	xfacets_same( true, $updated->requires_full_sync(), 'Local assignment was not marked requires_full_sync=true.' );
	xfacets_same( null, $updated->committed_manifest_revision(), 'Local assignment committed_manifest_revision was not cleared.' );
};

$tests['status_reconciles_and_retries_once_on_409_stale_manifest_revision'] = static function (): void {
	xf_cutover_seed_cached_shared_trial( 5, 2 );

	$cp = new class() {
		public int $list_calls = 0;

		public function issue_gateway_entitlement( XFacets_Index_Slot_Assignment $assignment ): array {
			return array(
				'contract_version' => 3,
				'token_type'       => 'Bearer',
				'expires_in'       => 300,
				'expires_at'       => XF_CUTOVER_NOW + 300,
				'gateway_url'      => 'https://es-516.wpxfacets.com',
				'token'            => 'newhdr.newpay.newsig',
			);
		}

		public function list_slots(): array {
			++$this->list_calls;
			return xf_cutover_list_slots_payload( 6, 'sync_required', null );
		}
	};

	$calls     = 0;
	$transport = static function ( string $url, array $args ) use ( &$calls ): array {
		++$calls;
		if ( 1 === $calls ) {
			return array(
				'response' => array( 'code' => 409 ),
				'body'     => json_encode(
					array(
						'error' => array(
							'code'    => 'stale_manifest_revision',
							'message' => 'The committed language manifest has changed.',
						),
					)
				),
			);
		}
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => xf_cutover_status_json( 6, null, true ),
		);
	};

	$client = new XFacets_Gateway_Client( $transport, $cp, static fn(): int => XF_CUTOVER_NOW, true );
	$status = $client->status();

	xfacets_true( is_array( $status ), 'status() did not recover after 409 stale_manifest_revision.' );
	xfacets_same( 2, $calls, 'Expected initial 409 plus exactly one retry.' );
	xfacets_same( 1, $cp->list_calls, 'Expected exactly one list_slots reconciliation call.' );
	xfacets_same( 6, XFacets_Index_Slot_Assignment::current()->revision(), 'Local revision was not reconciled.' );
};

$tests['status_reconciles_when_cold_cache_hits_new_dedicated_gateway_with_null_manifest'] = static function (): void {
	$GLOBALS['xf_cutover_options']    = array(
		XFacets_Index_Slot_Assignment::OPTION_NAME => xf_cutover_assignment_data( 5, 2, false ),
	);
	$GLOBALS['xf_cutover_transients'] = array();
	XFacets_Index_Slot_Datastore::reset_memo();

	$cp = new class() {
		public array $revisions = array();
		public int $list_calls  = 0;

		public function issue_gateway_entitlement( XFacets_Index_Slot_Assignment $assignment ): array {
			$this->revisions[] = $assignment->revision();
			return array(
				'contract_version' => 3,
				'token_type'       => 'Bearer',
				'expires_in'       => 300,
				'expires_at'       => XF_CUTOVER_NOW + 300,
				'gateway_url'      => 'https://es-516.wpxfacets.com',
				'token'            => 'hdr.pay.' . $assignment->revision(),
			);
		}

		public function list_slots(): array {
			++$this->list_calls;
			return xf_cutover_list_slots_payload( 6, 'sync_required', null );
		}
	};

	$calls     = 0;
	$transport = static function ( string $url, array $args ) use ( &$calls ): array {
		++$calls;
		$rev = 1 === $calls ? 5 : 6;
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => xf_cutover_status_json( $rev, null, true ),
		);
	};

	$client = new XFacets_Gateway_Client( $transport, $cp, static fn(): int => XF_CUTOVER_NOW, true );
	$status = $client->status();

	xfacets_true( is_array( $status ), 'Cold-cache cutover status() did not reconcile.' );
	xfacets_same( 6, $status['revision'], 'Cold-cache status did not converge on revision 6.' );
	xfacets_same( array( 5, 6 ), $cp->revisions, 'Expected entitlement issuance at stale revision 5 then reconciled revision 6.' );
	xfacets_same( 1, $cp->list_calls, 'Expected one list_slots call.' );
	xfacets_same( true, XFacets_Index_Slot_Assignment::current()->requires_full_sync(), 'Cold-cache cutover did not mark requires_full_sync.' );
};

$tests['status_does_not_retry_when_trial_is_fenced_without_cutover'] = static function (): void {
	xf_cutover_seed_cached_shared_trial( 5, 2 );

	$cp = new class() {
		public int $list_calls = 0;
		public function issue_gateway_entitlement( XFacets_Index_Slot_Assignment $assignment ): array {
			throw new RuntimeException( 'Should not re-issue entitlement when no cutover occurred.' );
		}
		public function list_slots(): array {
			++$this->list_calls;
			// Control plane still shows revision 5 (e.g., cancelled/expired trial fenced in place).
			return xf_cutover_list_slots_payload( 5, 'connected', 2 );
		}
	};

	$calls     = 0;
	$transport = static function ( string $url, array $args ) use ( &$calls ): array {
		++$calls;
		return array(
			'response' => array( 'code' => 403 ),
			'body'     => json_encode( array( 'error' => array( 'code' => 'tenant_fenced', 'message' => 'Fenced.' ) ) ),
		);
	};

	$client = new XFacets_Gateway_Client( $transport, $cp, static fn(): int => XF_CUTOVER_NOW, true );
	$status = $client->status();

	xfacets_error( $status, 'xfacets_gateway_request_failed', 'Fenced non-cutover trial must return gateway request_failed error.' );
	xfacets_same( 403, $status->get_error_data()['status'] ?? null, 'HTTP 403 status was lost.' );
	xfacets_same( 1, $calls, 'Fenced non-cutover trial must not retry gateway status.' );
	xfacets_same( 1, $cp->list_calls, 'Expected one list_slots check.' );
	xfacets_false( isset( $GLOBALS['xf_cutover_transients'][ XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT ] ), 'Cached entitlement was not flushed on tenant_fenced.' );
	xfacets_same( 5, XFacets_Index_Slot_Assignment::current()->revision(), 'Local assignment should remain unchanged when revision did not advance.' );
};

$tests['search_reconciles_on_403_tenant_fenced_and_returns_wp_error_for_storefront_fallback'] = static function (): void {
	xf_cutover_seed_cached_shared_trial( 5, 2 );

	$cp = new class() {
		public int $list_calls = 0;
		public function issue_gateway_entitlement( XFacets_Index_Slot_Assignment $assignment ): array {
			throw new RuntimeException( 'Storefront search must not retry entitlement after tenant_fenced.' );
		}
		public function list_slots(): array {
			++$this->list_calls;
			return xf_cutover_list_slots_payload( 6, 'sync_required', null );
		}
	};

	$calls     = 0;
	$transport = static function ( string $url, array $args ) use ( &$calls ): array {
		++$calls;
		return array(
			'response' => array( 'code' => 403 ),
			'body'     => json_encode( array( 'error' => array( 'code' => 'tenant_fenced', 'message' => 'Fenced.' ) ) ),
		);
	};

	$client = new XFacets_Gateway_Client( $transport, $cp, static fn(): int => XF_CUTOVER_NOW, true );
	$result = $client->search_products( xf_cutover_search_body(), 'en' );

	xfacets_error( $result, 'xfacets_gateway_tenant_fenced', 'Storefront search must return WP_Error for native WooCommerce fallback.' );
	xfacets_same( 1, $calls, 'Storefront search must not loop/retry after tenant_fenced.' );
	xfacets_same( 1, $cp->list_calls, 'Storefront search did not reconcile local assignment via list_slots.' );
	xfacets_same( 6, XFacets_Index_Slot_Assignment::current()->revision(), 'Local assignment revision did not advance on search tenant_fenced.' );
	xfacets_same( true, XFacets_Index_Slot_Assignment::current()->requires_full_sync(), 'Local assignment requires_full_sync was not set.' );
	xfacets_false( isset( $GLOBALS['xf_cutover_transients'][ XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT ] ), 'Entitlement cache was not flushed.' );
};

$tests['query_debugger_flushes_cache_on_403_tenant_fenced_without_calling_control_plane'] = static function (): void {
	xf_cutover_seed_cached_shared_trial( 5, 2 );

	$cp = new class() {
		public int $list_calls = 0;
		public function issue_gateway_entitlement( XFacets_Index_Slot_Assignment $assignment ): array {
			throw new RuntimeException( 'Query Debugger must not issue entitlements.' );
		}
		public function list_slots(): array {
			++$this->list_calls;
			return xf_cutover_list_slots_payload( 6, 'sync_required', null );
		}
	};

	$transport = static function ( string $url, array $args ): array {
		return array(
			'response' => array( 'code' => 403 ),
			'body'     => json_encode( array( 'error' => array( 'code' => 'tenant_fenced', 'message' => 'Fenced.' ) ) ),
		);
	};

	$client = new XFacets_Gateway_Client( $transport, $cp, static fn(): int => XF_CUTOVER_NOW, true );
	$result = $client->debug_search( xf_cutover_search_body(), 'en', 2.0 );

	xfacets_error( $result, 'xfacets_gateway_tenant_fenced', 'Query Debugger did not return tenant_fenced.' );
	xfacets_same( 0, $cp->list_calls, 'Query Debugger violated its no-control-plane-I/O invariant.' );
	xfacets_false( isset( $GLOBALS['xf_cutover_transients'][ XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT ] ), 'Query Debugger did not flush stale entitlement.' );
	xfacets_same( 5, XFacets_Index_Slot_Assignment::current()->revision(), 'Query Debugger mutated local assignment.' );
};

$tests['capabilities_transient_keeps_exact_7_keys_and_analytics_uses_separate_transient'] = static function (): void {
	xf_cutover_seed_cached_shared_trial( 5, 2 );

	$caps = $GLOBALS['xf_cutover_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ] ?? null;
	xfacets_true( is_array( $caps ), 'Search capabilities transient missing.' );
	$cap_keys = array_keys( $caps );
	sort( $cap_keys );
	xfacets_same(
		array( 'cache_server_id', 'expires_at', 'query_dsl_v1', 'revision', 'slot', 'suggestion_matches', 'suggestions' ),
		$cap_keys,
		'CAPABILITIES_TRANSIENT changed its exact 7-key schema.'
	);

	$analytics = $GLOBALS['xf_cutover_transients'][ XFacets_Gateway_Client::ANALYTICS_CAPABILITY_TRANSIENT ] ?? null;
	xfacets_true( is_array( $analytics ), 'Analytics capability transient missing.' );
	$analytics_keys = array_keys( $analytics );
	sort( $analytics_keys );
	xfacets_same(
		array( 'analytics', 'cache_server_id', 'expires_at', 'revision', 'slot' ),
		$analytics_keys,
		'ANALYTICS_CAPABILITY_TRANSIENT does not have the exact 5-key schema.'
	);
	xfacets_same( false, $analytics['analytics'], 'Analytics transient value mismatch.' );

	XFacets_Gateway_Entitlement_Cache::flush();
	xfacets_false( isset( $GLOBALS['xf_cutover_transients'][ XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT ] ), 'Entitlement transient not flushed.' );
	xfacets_false( isset( $GLOBALS['xf_cutover_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ] ), 'Capabilities transient not flushed.' );
	xfacets_false( isset( $GLOBALS['xf_cutover_transients'][ XFacets_Gateway_Client::ANALYTICS_CAPABILITY_TRANSIENT ] ), 'Analytics capability transient not flushed.' );
};

xfacets_run( $tests, 'Gateway cutover reconciliation tests' );

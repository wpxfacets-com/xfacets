<?php
/** Shared-trial Search Analytics capability gating tests (bootstrap + fail-closed enable). */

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

final class XFacets_Analytics_Gate_Response extends RuntimeException {
	public bool $success;
	public array $data;
	public int $status;

	public function __construct( bool $success, array $data, int $status ) {
		parent::__construct( (string) ( $data['message'] ?? '' ) );
		$this->success = $success;
		$this->data    = $data;
		$this->status  = $status;
	}
}

$GLOBALS['xf_ag_options']       = array();
$GLOBALS['xf_ag_transients']    = array();
$GLOBALS['xf_ag_app']           = null;
$GLOBALS['xf_ag_lifecycle']     = array();
$GLOBALS['xf_ag_capability']    = true;
$GLOBALS['xf_ag_nonce']         = true;

function __( $text, $domain = null ) { return $text; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( $capability ): bool { return $GLOBALS['xf_ag_capability']; }
function wp_verify_nonce( $nonce, $action ): bool { return $GLOBALS['xf_ag_nonce']; }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_send_json_error( $data, $status = 200 ): void { throw new XFacets_Analytics_Gate_Response( false, $data, (int) $status ); }
function wp_send_json_success( $data, $status = 200 ): void { throw new XFacets_Analytics_Gate_Response( true, $data, (int) $status ); }
function get_option( $name, $default = false ) { return $GLOBALS['xf_ag_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ): bool { $GLOBALS['xf_ag_options'][ $name ] = $value; return true; }
function get_transient( $name ) { return $GLOBALS['xf_ag_transients'][ $name ] ?? false; }
function set_transient( $name, $value, $expiration ): bool { $GLOBALS['xf_ag_transients'][ $name ] = $value; return true; }
function delete_transient( $name ): bool { unset( $GLOBALS['xf_ag_transients'][ $name ] ); return true; }
function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }
function wp_remote_retrieve_header( $response, $name ): string { return ''; }
function wp_generate_uuid4(): string { return '11111111-2222-4333-8444-555555555555'; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function xfacets_get_search_bar_languages(): array { return array( 'en' ); }
function xfacets() { return $GLOBALS['xf_ag_app']; }

final class XFacets_Search_Analytics_Lifecycle {
	public function enable() {
		$GLOBALS['xf_ag_lifecycle'][] = 'enable';
		return ( new XFacets_Search_Analytics_State() )->update(
			array(
				'enabled'        => true,
				'enabled_at_gmt' => '2026-12-21T10:00:00Z',
				'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION,
			)
		);
	}
	public function disable() {
		$GLOBALS['xf_ag_lifecycle'][] = 'disable';
		return ( new XFacets_Search_Analytics_State() )->update( array( 'enabled' => false ) );
	}
	public function delete_now() {
		$GLOBALS['xf_ag_lifecycle'][] = 'delete';
		return ( new XFacets_Search_Analytics_State() )->get();
	}
}

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-client.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-state.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-dpa-cache.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-search-analytics.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

function xf_ag_status_body( bool $analytics, int $revision = 5, ?int $manifest = 2 ): string {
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
				'document_count'                => null !== $manifest ? 15 : 0,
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
							'document_count'   => 15,
						),
					)
					: array(),
			),
			'product_limit'               => 1000,
			'revision'                    => $revision,
			'slot'                        => 1,
			'status'                      => null !== $manifest ? 'ready' : 'degraded',
			'transport_ready'             => true,
			'index_mode'                  => 'language_partitions_v1',
			'committed_manifest_revision' => $manifest,
		)
	);
}

function xf_ag_setup( bool $analytics_supported, string $gateway_url = 'https://trial-es-eu-1.wpxfacets.com', int &$status_calls = 0 ): XFacets_Gateway_Client {
	$GLOBALS['xf_ag_options']    = array(
		XFacets_Index_Slot_Assignment::OPTION_NAME   => array(
			'schema_version'              => 1,
			'assignment_revision'         => 5,
			'cache_server_id'             => 516,
			'slot'                        => 1,
			'role'                        => 'main',
			'label'                       => 'Main',
			'product_index'               => 'xfs-516-slot-1-products',
			'analytics_index'             => 'xfs-516-slot-1-products-search-analytics-v1',
			'analytics_eligible'          => true,
			'requires_full_sync'          => false,
			'index_mode'                  => 'language_partitions_v1',
			'committed_manifest_revision' => 2,
		),
		XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME => array(
			'status'      => 'accepted_current',
			'version'     => '2026-10-15-v2',
			'accept_url'  => 'https://www.wpxfacets.com/dpa/',
			'fetched_gmt' => 1790640000,
		),
	);
	$GLOBALS['xf_ag_transients'] = array();
	$GLOBALS['xf_ag_lifecycle']  = array();
	$GLOBALS['xf_ag_capability'] = true;
	$GLOBALS['xf_ag_nonce']      = true;

	$control_plane = new class( $gateway_url ) {
		public function __construct( private string $gateway_url ) {}
		public function issue_gateway_entitlement( $assignment ): array {
			return array(
				'contract_version' => 3,
				'token_type'       => 'Bearer',
				'expires_in'       => 300,
				'expires_at'       => 1790640300,
				'gateway_url'      => $this->gateway_url,
				'token'            => 'hdr.pay.sig',
			);
		}
	};

	$transport = static function ( string $url, array $args ) use ( $analytics_supported, &$status_calls ): array {
		++$status_calls;
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => xf_ag_status_body( $analytics_supported ),
		);
	};

	$client = new XFacets_Gateway_Client( $transport, $control_plane, static fn(): int => 1790640000, true );
	$GLOBALS['xf_ag_app'] = (object) array(
		'product_transport' => new class() {
			public function uses_gateway(): bool { return true; }
		},
		'gateway_client'    => $client,
	);
	XFacets_Index_Slot_Datastore::reset_memo();

	return $client;
}

$tests = array();

$tests['shared_trial_analytics_false_marks_bootstrap_ineligible_even_when_dpa_accepted'] = static function (): void {
	$calls  = 0;
	$client = xf_ag_setup( false, 'https://trial-es-eu-1.wpxfacets.com', $calls );

	// Query-free bootstrap before status() has cached analytics stays non-blocking (0 gateway calls).
	$before = XFacets_Admin_Search_Analytics::get_bootstrap_state();
	xfacets_same( 0, $calls, 'Bootstrap contacted the gateway.' );
	xfacets_same( null, $client->cached_analytics_capability(), 'Analytics capability should be uncached before status().' );
	xfacets_same( true, $before['analytics_supported'], 'Uncached bootstrap must not fabricate unsupported state.' );

	// Once status() runs, capabilities.analytics=false is cached and disables eligibility immediately.
	$status = $client->status();
	xfacets_true( is_array( $status ), 'Shared trial status did not succeed.' );
	xfacets_same( false, $client->cached_analytics_capability(), 'Shared trial analytics capability was not cached as false.' );

	$after = XFacets_Admin_Search_Analytics::get_bootstrap_state();
	xfacets_same( false, $after['analytics_supported'], 'Bootstrap did not expose analytics_supported=false.' );
	xfacets_same( false, $after['eligible'], 'Shared trial stayed eligible for Search Analytics despite capabilities.analytics=false.' );
};

$tests['ajax_enable_fails_closed_409_when_analytics_capability_is_false_even_if_uncached'] = static function (): void {
	$calls = 0;
	xf_ag_setup( false, 'https://trial-es-eu-1.wpxfacets.com', $calls );
	$_POST = array(
		'_xfacets_nonce' => 'valid',
		'confirmation'   => XFacets_Admin_Search_Analytics::ENABLE_CONFIRMATION,
	);

	try {
		XFacets_Admin_Search_Analytics::ajax_enable();
		throw new RuntimeException( 'ajax_enable returned without a JSON response.' );
	} catch ( XFacets_Analytics_Gate_Response $response ) {
		xfacets_same( false, $response->success, 'Shared trial enable succeeded unexpectedly.' );
		xfacets_same( 409, $response->status, 'Shared trial enable did not fail closed with 409.' );
		xfacets_same( 'xfacets_search_analytics_not_allowed', $response->data['code'] ?? '', 'Wrong error code for shared trial enable refusal.' );
		xfacets_same( 1, $calls, 'ajax_enable did not verify live gateway analytics capability when uncached.' );
		xfacets_same( array(), $GLOBALS['xf_ag_lifecycle'], 'Lifecycle enable() was invoked on a shared trial host.' );
	}
};

$tests['dedicated_gateway_with_analytics_true_allows_bootstrap_and_enable'] = static function (): void {
	$calls  = 0;
	$client = xf_ag_setup( true, 'https://es-516.wpxfacets.com', $calls );

	xfacets_same( true, $client->analytics_available(), 'Dedicated gateway analytics capability should be true.' );
	$bootstrap = XFacets_Admin_Search_Analytics::get_bootstrap_state();
	xfacets_same( true, $bootstrap['analytics_supported'], 'Dedicated bootstrap did not expose analytics_supported=true.' );
	xfacets_same( true, $bootstrap['eligible'], 'Dedicated Main with accepted DPA should be eligible.' );

	$_POST = array(
		'_xfacets_nonce' => 'valid',
		'confirmation'   => XFacets_Admin_Search_Analytics::ENABLE_CONFIRMATION,
	);
	try {
		XFacets_Admin_Search_Analytics::ajax_enable();
		throw new RuntimeException( 'ajax_enable returned without a JSON response.' );
	} catch ( XFacets_Analytics_Gate_Response $response ) {
		xfacets_same( true, $response->success, 'Dedicated Main enable failed.' );
		xfacets_same( array( 'enable' ), $GLOBALS['xf_ag_lifecycle'], 'Dedicated Main enable did not reach lifecycle.' );
	}
};

xfacets_run( $tests, 'Search Analytics capability gate tests' );

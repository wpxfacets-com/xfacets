<?php
/**
 * XFT-154: one subscription-level DPA status for the DPA and Zero Results tabs. Popular Facets
 * is local to the site since XFT-166 and takes no part in it.
 *
 * Uses the real DPA cache, slot assignment, Search Analytics and Facet Usage state, lifecycle gate
 * and admin bootstrap classes over an in-memory option store. Only WordPress, the transport
 * selector, the gateway client and the control-plane client are stubbed.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

final class XF_Dpa_Response extends RuntimeException {
	public function __construct( public bool $success, public array $data, public int $status ) {
		parent::__construct( (string) ( $data['message'] ?? '' ) );
	}
}

$GLOBALS['xf_dpa_options']    = array();
$GLOBALS['xf_dpa_writes']     = array();
$GLOBALS['xf_dpa_capability'] = true;
$GLOBALS['xf_dpa_nonce']      = true;
$GLOBALS['xf_dpa_app']        = null;
$GLOBALS['xf_dpa_remote']     = null;
$GLOBALS['xf_dpa_reads']      = 0;

function __( $text, $domain = null ) { return $text; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( $capability ): bool { return $GLOBALS['xf_dpa_capability']; }
function wp_verify_nonce( $nonce, $action ) { return $GLOBALS['xf_dpa_nonce'] ? 1 : false; }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_send_json_error( $data, $status = 200 ): void { throw new XF_Dpa_Response( false, $data, (int) $status ); }
function wp_send_json_success( $data, $status = 200 ): void { throw new XF_Dpa_Response( true, $data, (int) $status ); }
function get_option( $name, $default = false ) { return $GLOBALS['xf_dpa_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['xf_dpa_writes'][]          = $name;
	$GLOBALS['xf_dpa_options'][ $name ] = $value;
	return true;
}
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function xfacets_get_search_bar_languages(): array { return array( 'en' ); }
function xfacets() { return $GLOBALS['xf_dpa_app']; }

/** The gate checks these exact classes, so the managed runtime is expressed by their names. */
class XFacets_Product_Transport_Selector {
	public function __construct( private bool $gateway = true ) {}
	public function uses_gateway(): bool { return $this->gateway; }
}
class XFacets_Gateway_Client {
	public function is_enabled(): bool { return true; }
}

/** Control-plane read: stores what the validated response would store, or fails. */
final class XFacets_Index_Slot_API_Client {
	public function list_slots() {
		++$GLOBALS['xf_dpa_reads'];
		$remote = $GLOBALS['xf_dpa_remote'];
		if ( $remote instanceof WP_Error ) {
			return $remote;
		}
		( new XFacets_Search_Analytics_Dpa_Cache( static fn () => 1790726400 ) )->store( $remote );

		return array( 'search_analytics_dpa' => $remote );
	}
}

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
// The assignment is read through the authoritative SQL barrier; bridge it to this file's option stubs.
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-state.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-dpa-cache.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-search-analytics.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-dpa.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

const XF_DPA_VERSION = '2026-10-15-v2';
const XF_DPA_URL     = 'https://www.wpxfacets.com/dpa/';

function xf_dpa_assignment( int $slot ): array {
	return array(
		'schema_version'      => 1,
		'assignment_revision' => 7,
		'cache_server_id'     => 516,
		'slot'                => $slot,
		'role'                => 1 === $slot ? 'main' : 'secondary',
		'label'               => 1 === $slot ? 'Main' : 'Staging',
		'product_index'       => XFacets_Index_Slot_Assignment::product_index_name( 516, $slot ),
		'analytics_index'     => 1 === $slot ? XFacets_Index_Slot_Assignment::product_index_name( 516, 1 ) . '-search-analytics-v1' : null,
		'analytics_eligible'  => 1 === $slot,
		'requires_full_sync'  => false,
		'index_mode'           => 'language_partitions_v1',
		'committed_manifest_revision' => null,
	);
}

/**
 * @param int|null    $slot    Assigned slot, or null for no assignment.
 * @param string|null $status  Cached DPA status, or null when the control plane was never read.
 * @param bool        $managed Managed gateway transport.
 */
function xf_dpa_site( ?int $slot, ?string $status, bool $managed = true ): void {
	$GLOBALS['xf_dpa_options'] = array();
	$GLOBALS['xf_dpa_writes']  = array();
	$GLOBALS['xf_dpa_reads']   = 0;
	$GLOBALS['xf_dpa_remote']  = null;
	$GLOBALS['xf_dpa_app']     = (object) array(
		'product_transport' => new XFacets_Product_Transport_Selector( $managed ),
		'gateway_client'    => new XFacets_Gateway_Client(),
	);
	if ( null !== $slot ) {
		$GLOBALS['xf_dpa_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ] = xf_dpa_assignment( $slot );
	}
	if ( null !== $status ) {
		// Seeded as an option written while the retired Facet Usage purpose existed, including its
		// extra field, so every read below also proves the three-field projection.
		$GLOBALS['xf_dpa_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ] = array(
			'status'      => $status,
			'version'     => 'unavailable' === $status ? null : XF_DPA_VERSION,
			'accept_url'  => XF_DPA_URL,
			'facet_usage_eligible' => 'accepted_current' === $status,
			'fetched_gmt' => 1790640000,
		);
	}
}

function xf_dpa_call( callable $handler, array $post = array( '_xfacets_nonce' => 'n' ) ): XF_Dpa_Response {
	$_POST = $post;
	try {
		$handler();
	} catch ( XF_Dpa_Response $response ) {
		return $response;
	}
	throw new RuntimeException( 'The handler returned without a JSON response.' );
}

$tests = array();

$tests['a_secondary_slot_with_a_current_dpa_is_never_told_the_dpa_is_missing'] = static function (): void {
	foreach ( array( 2, 3 ) as $slot ) {
		xf_dpa_site( $slot, 'accepted_current' );
		$dpa   = XFacets_Admin_Dpa::get_bootstrap_state();
		$sa    = XFacets_Admin_Search_Analytics::get_bootstrap_state();

		xfacets_same( 'accepted_current', $dpa['dpa']['status'], 'The DPA tab lost the subscription status on slot ' . $slot );
		xfacets_same( 'secondary', $dpa['environment'], 'The DPA tab mislabeled slot ' . $slot );
		xfacets_same( true, $sa['data_from_main'], 'Zero Results lost its read-only Main view on slot ' . $slot );
		xfacets_same( 'accepted_current', $sa['dpa']['status'], 'Zero Results saw another DPA status on slot ' . $slot );
	}
};

$tests['dpa_tab_bootstrap_exposes_only_the_server_derived_state'] = static function (): void {
	xf_dpa_site( null, null );
	xfacets_same(
		array( 'dpa' => null, 'checked_at_gmt' => null, 'environment' => 'none' ),
		XFacets_Admin_Dpa::get_bootstrap_state(),
		'A never-read status must stay unknown, not look accepted or required.'
	);

	foreach ( array( 'accepted_current', 'dpa_required', 'accepted_outdated', 'unavailable' ) as $status ) {
		xf_dpa_site( 1, $status );
		$state = XFacets_Admin_Dpa::get_bootstrap_state();
		xfacets_same( array( 'status', 'version', 'accept_url' ), array_keys( $state['dpa'] ), 'The browser received more than the frozen DPA shape.' );
		xfacets_same( $status, $state['dpa']['status'], 'The cached status changed for ' . $status );
		xfacets_same( 'unavailable' === $status ? null : XF_DPA_VERSION, $state['dpa']['version'], 'The version changed for ' . $status );
		xfacets_same( '2026-09-29T00:00:00Z', $state['checked_at_gmt'], 'The last check time is wrong for ' . $status );
		xfacets_same( 'main', $state['environment'], 'Main is mislabeled.' );
	}
};

$tests['refresh_requires_manage_options_and_a_nonce_before_any_remote_read'] = static function (): void {
	xf_dpa_site( 1, 'dpa_required' );
	$GLOBALS['xf_dpa_capability'] = false;
	xfacets_same( 403, xf_dpa_call( array( 'XFacets_Admin_Dpa', 'ajax_refresh' ) )->status, 'A non-administrator refreshed the DPA.' );
	$GLOBALS['xf_dpa_capability'] = true;
	$GLOBALS['xf_dpa_nonce']      = false;
	xfacets_same( 403, xf_dpa_call( array( 'XFacets_Admin_Dpa', 'ajax_refresh' ) )->status, 'An invalid nonce refreshed the DPA.' );
	$GLOBALS['xf_dpa_nonce'] = true;
	xfacets_same( 403, xf_dpa_call( array( 'XFacets_Admin_Dpa', 'ajax_refresh' ), array() )->status, 'A missing nonce refreshed the DPA.' );
	xfacets_same( 403, xf_dpa_call( array( 'XFacets_Admin_Dpa', 'ajax_refresh' ), array( '_xfacets_nonce' => array( 'n' ) ) )->status, 'A non-string nonce refreshed the DPA.' );
	xfacets_same( 0, $GLOBALS['xf_dpa_reads'], 'An unauthorized refresh reached the control plane.' );
};

$tests['refresh_after_acceptance_updates_every_tab_but_enables_nothing'] = static function (): void {
	xf_dpa_site( 1, 'dpa_required' );
	$GLOBALS['xf_dpa_remote'] = array( 'status' => 'accepted_current', 'version' => XF_DPA_VERSION, 'accept_url' => XF_DPA_URL );

	$response = xf_dpa_call(
		array( 'XFacets_Admin_Dpa', 'ajax_refresh' ),
		array( '_xfacets_nonce' => 'n', 'status' => 'dpa_required', 'version' => 'browser-version', 'enabled' => '1' )
	);

	xfacets_true( $response->success, 'The authorized refresh failed.' );
	xfacets_same( 1, $GLOBALS['xf_dpa_reads'], 'The refresh did not make exactly one control-plane read.' );
	xfacets_same( 'accepted_current', $response->data['state']['dpa']['status'], 'Browser input or a stale cache decided the status.' );
	xfacets_same( XF_DPA_VERSION, $response->data['state']['dpa']['version'], 'Browser input altered the version.' );
	xfacets_same( '2026-09-30T00:00:00Z', $response->data['state']['checked_at_gmt'], 'The new check time was not reported.' );
	xfacets_same( true, $response->data['analytics']['eligible'], 'Zero Results did not see the new status.' );
	xfacets_same( false, $response->data['analytics']['enabled'], 'Acceptance enabled Search Analytics.' );
	xfacets_same( array( 'state', 'analytics' ), array_keys( $response->data ), 'The DPA refresh still answers for the local Popular Facets feature.' );
	xfacets_same( array( XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ), array_values( array_unique( $GLOBALS['xf_dpa_writes'] ) ), 'The refresh wrote something other than the DPA mirror.' );
	xfacets_same( false, isset( $GLOBALS['xf_dpa_options'][ XFacets_Search_Analytics_State::OPTION_NAME ] ), 'The refresh created Search Analytics state.' );
	xfacets_same( false, isset( $GLOBALS['xf_dpa_options']['xfacets_facet_usage_state'] ), 'The refresh created Popular Facets state.' );
	xfacets_same(
		array( 'status', 'version', 'accept_url', 'fetched_gmt' ),
		array_keys( $GLOBALS['xf_dpa_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ] ),
		'The refresh did not rewrite a historical cached object to the three-field shape.'
	);
};

$tests['refresh_reports_outdated_and_unavailable_states_as_reasons'] = static function (): void {
	foreach ( array( 'accepted_outdated' => 'dpa_outdated', 'unavailable' => 'dpa_unavailable', 'dpa_required' => 'dpa_required' ) as $status => $reason ) {
		xf_dpa_site( 1, 'accepted_current' );
		$GLOBALS['xf_dpa_remote'] = array( 'status' => $status, 'version' => 'unavailable' === $status ? null : '2026-10-15-v2', 'accept_url' => XF_DPA_URL );
		$response = xf_dpa_call( array( 'XFacets_Admin_Dpa', 'ajax_refresh' ) );

		xfacets_same( $status, $response->data['state']['dpa']['status'], 'The refreshed status was not returned for ' . $status );
		xfacets_same( false, $response->data['analytics']['eligible'], 'Zero Results stayed eligible for ' . $status );
	}
};

$tests['a_v1_acceptance_keeps_search_analytics_eligible'] = static function (): void {
	xf_dpa_site( 1, 'dpa_required' );
	$GLOBALS['xf_dpa_remote'] = array( 'status' => 'accepted_current', 'version' => '2026-08-25-v1', 'accept_url' => XF_DPA_URL );
	$response = xf_dpa_call( array( 'XFacets_Admin_Dpa', 'ajax_refresh' ) );
	xfacets_same( true, $response->data['analytics']['eligible'], 'Search Analytics lost v1 eligibility.' );
};

$tests['control_plane_failure_keeps_the_last_validated_status_and_fails_the_request'] = static function (): void {
	xf_dpa_site( 1, 'accepted_current' );
	$GLOBALS['xf_dpa_remote'] = new WP_Error( 'xfacets_index_slot_control_plane_unavailable', 'Synthetic outage' );
	$response = xf_dpa_call( array( 'XFacets_Admin_Dpa', 'ajax_refresh' ) );

	xfacets_same( false, $response->success, 'A failed control-plane read looked successful.' );
	xfacets_same( 502, $response->status, 'A failed control-plane read did not return 502.' );
	xfacets_same( 'xfacets_dpa_refresh_failed', $response->data['code'], 'The failure code is not stable.' );
	xfacets_same( false, str_contains( wp_json_encode( $response->data ), 'Synthetic outage' ), 'The remote error message reached the browser.' );
	xfacets_same( 'accepted_current', $response->data['state']['dpa']['status'], 'A failure replaced the last validated status.' );
	xfacets_same( '2026-09-29T00:00:00Z', $response->data['state']['checked_at_gmt'], 'A failure moved the last check time.' );
	xfacets_same( array(), $GLOBALS['xf_dpa_writes'], 'A failed refresh wrote an option.' );
};

$tests['every_dpa_notice_key_is_registered_for_translation'] = static function (): void {
	// The i18n coverage test sees only literal t( '…' ) calls. These keys are passed to t() by
	// variable, so they are checked against the registered DPA strings directly.
	$root    = dirname( __DIR__ ) . '/assets/vue/src/apps/admin/elastic-server/';
	$sources = (string) file_get_contents( $root . 'dpa-status.js' ) . (string) file_get_contents( $root . 'DpaTab.vue' );
	preg_match_all( "/(?:title|detail|[a-z_]+): '((?:[^'\\\\]|\\\\.)+)'/", $sources, $matches );
	$keys = array_filter(
		array_unique( $matches[1] ),
		static fn ( string $key ): bool => 1 === preg_match( '/[A-Z]/', $key ) && str_contains( $key, ' ' ) || in_array( $key, array( 'Accepted', 'Unavailable' ), true )
	);

	xfacets_true( 12 <= count( $keys ), 'The notice keys were not found; the check would pass vacuously.' );
	$registered = XFacets_Admin_Dpa::get_i18n();
	foreach ( $keys as $key ) {
		xfacets_true( isset( $registered[ $key ] ), 'DPA notice key is not registered: ' . $key );
	}
};

xfacets_run( $tests, 'DPA tab tests' );

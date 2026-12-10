<?php
/** Focused validation and authorization tests for the bounded Search Analytics admin report. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	public function __construct( $code = '', $message = '' ) { $this->code = (string) $code; $this->message = (string) $message; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

final class XFacets_Admin_Report_Response extends RuntimeException {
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

$GLOBALS['xfacets_admin_report_capability'] = false;
$GLOBALS['xfacets_admin_report_nonce']      = false;
$GLOBALS['xfacets_admin_report_options']    = array();
$GLOBALS['xfacets_admin_report_app']        = null;
$GLOBALS['xfacets_admin_lifecycle_calls']   = array();
$GLOBALS['xfacets_admin_report_reads']       = array();

function __( $text, $domain = null ) { return $text; }
function add_action( $hook, $callback ) {}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( $capability ): bool { return $GLOBALS['xfacets_admin_report_capability']; }
function wp_verify_nonce( $nonce, $action ): bool { return $GLOBALS['xfacets_admin_report_nonce']; }
function wp_unslash( $value ) { return $value; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_send_json_error( $data, $status = 200 ): void { throw new XFacets_Admin_Report_Response( false, $data, (int) $status ); }
function wp_send_json_success( $data, $status = 200 ): void { throw new XFacets_Admin_Report_Response( true, $data, (int) $status ); }
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_admin_report_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['xfacets_admin_report_options'][ $name ] = $value; return true; }
function xfacets_get_search_bar_languages(): array { return array( 'en_US' ); }
function xfacets() { return $GLOBALS['xfacets_admin_report_app']; }

final class XFacets_Gateway_Search_Analytics_Adapter {
	public function __construct( $client ) {}
	public function report( array $filters ): array {
		$GLOBALS['xfacets_admin_report_reads'][] = $filters;
		return array( 'slot' => 1, 'rows' => array(), 'summary' => array(), 'pagination' => array() );
	}
}

final class XFacets_Search_Analytics_Lifecycle {
	public function enable() {
		$GLOBALS['xfacets_admin_lifecycle_calls'][] = 'enable';
		return ( new XFacets_Search_Analytics_State() )->update( array( 'enabled' => true, 'enabled_at_gmt' => '2026-08-20T14:00:00Z', 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION ) );
	}
	public function disable() {
		$GLOBALS['xfacets_admin_lifecycle_calls'][] = 'disable';
		return ( new XFacets_Search_Analytics_State() )->update( array( 'enabled' => false, 'disabled_at_gmt' => '2026-08-20T15:00:00Z' ) );
	}
	public function delete_now() {
		$GLOBALS['xfacets_admin_lifecycle_calls'][] = 'delete';
		return ( new XFacets_Search_Analytics_State() )->update( array( 'last_delete_at_gmt' => '2026-08-20T16:00:00Z' ) );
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

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['bootstrap_resolves_the_namespaced_main_assignment_without_a_remote_read'] = static function (): void {
	$GLOBALS['xfacets_admin_report_options'] = array(
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME => array(
			'schema_version'       => 1,
			'assignment_revision'  => 4,
			'cache_server_id'      => 516,
			'slot'                 => 1,
			'role'                 => 'main',
			'label'                => 'Main',
			'product_index'        => 'xfs-516-slot-1-products',
			'analytics_index'      => 'xfs-516-slot-1-products-search-analytics-v1',
			'analytics_eligible'   => true,
			'requires_full_sync'   => false,
			'index_mode'           => 'language_partitions_v1',
			'committed_manifest_revision' => null,
		),
		XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME => array(
			'status'      => 'accepted_current',
			'version'     => '2026-08',
			'accept_url'  => 'https://www.wpxfacets.com/dpa/',
			'fetched_gmt' => 1700000000,
		),
	);
	$GLOBALS['xfacets_admin_report_app'] = (object) array(
		'product_transport' => new class() {
			public function uses_gateway(): bool { return true; }
		},
		'gateway_client' => new class() {
			public function is_enabled(): bool { return true; }
		},
	);

	$state = XFacets_Admin_Search_Analytics::get_bootstrap_state();
	xfacets_same(  true, $state['eligible'], 'The valid namespaced Main assignment was not recognized.' );
	xfacets_same(  true, $state['report_eligible'], 'Main did not receive the separate report-read state.' );
	xfacets_same(  false, $state['data_from_main'], 'Main was mislabeled as a secondary report reader.' );
	xfacets_same(  false, $state['enabled'], 'Bootstrap changed the disabled-by-default state.' );
	xfacets_same(  array( 'en_US' ), $state['languages'], 'Bootstrap changed the language allowlist.' );
	xfacets_same(  'accepted_current', $state['dpa']['status'], 'The cached DPA status did not reach the bootstrap payload.' );
};

/**
 * Structurally eligible (Main, valid assignment) is not enough by itself — see the "Two independent
 * gates" table in work/search-analytics-dpa-onboarding.md. Without this, get_bootstrap_state() would
 * stay blind to DPA state entirely: XFacets_Index_Slot_Assignment::analytics_eligible() is structural
 * only (Main vs. secondary), never derived from the control plane's DPA service.
 */
$tests['main_without_a_current_dpa_acceptance_is_not_eligible_even_though_structurally_main'] = static function (): void {
	$GLOBALS['xfacets_admin_report_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ] = array(
		'status'      => 'dpa_required',
		'version'     => null,
		'accept_url'  => 'https://www.wpxfacets.com/dpa/',
		'fetched_gmt' => 1700000000,
	);

	$state = XFacets_Admin_Search_Analytics::get_bootstrap_state();
	xfacets_same(  false, $state['eligible'], 'A structurally-Main assignment without a current DPA acceptance was reported eligible.' );
	xfacets_same(  true, $state['report_eligible'], 'DPA status must not affect the separate report-read state.' );
	xfacets_same(  'dpa_required', $state['dpa']['status'], 'The dpa_required status did not reach the bootstrap payload.' );

	// A never-cached status (fresh install, or the very first admin page view before the control
	// plane has been queried) must fail closed the same way, not read as implicitly eligible.
	unset( $GLOBALS['xfacets_admin_report_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ] );
	$state = XFacets_Admin_Search_Analytics::get_bootstrap_state();
	xfacets_same(  false, $state['eligible'], 'A missing DPA cache was treated as eligible instead of failing closed.' );
	xfacets_same(  null, $state['dpa'], 'A missing DPA cache should surface as null, not a fabricated status.' );

	// Restore for the tests that follow, which assume the accepted_current fixture from the first test.
	$GLOBALS['xfacets_admin_report_options'][ XFacets_Search_Analytics_Dpa_Cache::OPTION_NAME ] = array(
		'status'      => 'accepted_current',
		'version'     => '2026-08',
		'accept_url'  => 'https://www.wpxfacets.com/dpa/',
		'fetched_gmt' => 1700000000,
	);
};

$tests['valid_selection_is_canonical_and_bounded'] = static function (): void {
	$result = XFacets_Admin_Search_Analytics::normalize_report_args(
		array(
			'range_days' => '30',
			'view'       => 'zero',
			'language'   => 'en_US',
			'sort'       => 'searches_desc',
			'page'       => '40',
			'per_page'   => '25',
		),
		array( 'en_US', 'ro_RO' )
	);
	xfacets_same( 
		array( 'range_days' => 30, 'view' => 'zero', 'language' => 'en_US', 'sort' => 'searches_desc', 'page' => 40, 'per_page' => 25 ),
		$result,
		'A valid report selection was not normalized exactly.'
	);
};

$tests['unknown_language_and_page_past_the_1000_bucket_window_fail_closed'] = static function (): void {
	$unknown = XFacets_Admin_Search_Analytics::normalize_report_args(
		array( 'range_days' => '30', 'view' => 'zero', 'language' => 'fr_FR', 'sort' => 'searches_desc', 'page' => '1', 'per_page' => '25' ),
		array( 'en_US' )
	);
	if ( ! is_wp_error( $unknown ) ) { throw new RuntimeException( 'An unknown language was accepted.' ); }

	$past_window = XFacets_Admin_Search_Analytics::normalize_report_args(
		array( 'range_days' => '30', 'view' => 'zero', 'language' => 'all', 'sort' => 'searches_desc', 'page' => '41', 'per_page' => '25' ),
		array( 'en_US' )
	);
	if ( ! is_wp_error( $past_window ) ) { throw new RuntimeException( 'A page beyond the bounded 1,000-bucket window was accepted.' ); }

	$coerced = XFacets_Admin_Search_Analytics::normalize_report_args(
		array( 'range_days' => '30', 'view' => 'zero', 'language' => 'en_US<script>', 'sort' => 'searches_desc', 'page' => '1', 'per_page' => '25' ),
		array( 'en_US' )
	);
	if ( ! is_wp_error( $coerced ) ) { throw new RuntimeException( 'A malformed language was sanitized into an allowed value instead of rejected.' ); }
};

$tests['ajax_requires_manage_options_and_a_valid_nonce'] = static function (): void {
	$_POST = array( '_xfacets_nonce' => 'nonce' );
	$GLOBALS['xfacets_admin_report_capability'] = false;
	$GLOBALS['xfacets_admin_report_nonce']      = true;
	try {
		XFacets_Admin_Search_Analytics::ajax_report();
		throw new RuntimeException( 'An unauthorized report request returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  false, $response->success, 'An unauthorized request returned success.' );
		xfacets_same(  403, $response->status, 'An unauthorized request did not return 403.' );
	}
	try {
		XFacets_Admin_Search_Analytics::ajax_enable();
		throw new RuntimeException( 'An unauthorized lifecycle request returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  403, $response->status, 'An unauthorized lifecycle request did not return 403.' );
	}

	$GLOBALS['xfacets_admin_report_capability'] = true;
	$GLOBALS['xfacets_admin_report_nonce']      = false;
	try {
		XFacets_Admin_Search_Analytics::ajax_report();
		throw new RuntimeException( 'A report request with an invalid nonce returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  403, $response->status, 'An invalid nonce did not return 403.' );
	}
	try {
		XFacets_Admin_Search_Analytics::ajax_disable();
		throw new RuntimeException( 'A lifecycle request with an invalid nonce returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  403, $response->status, 'A lifecycle request with an invalid nonce did not return 403.' );
	}
	xfacets_same(  array(), $GLOBALS['xfacets_admin_lifecycle_calls'], 'Unauthorized lifecycle requests reached the orchestrator.' );
};

$tests['lifecycle_actions_require_main_authorization_and_delete_confirmation'] = static function (): void {
	$GLOBALS['xfacets_admin_report_capability'] = true;
	$GLOBALS['xfacets_admin_report_nonce'] = true;
	$GLOBALS['xfacets_admin_lifecycle_calls'] = array();
	$_POST = array( '_xfacets_nonce' => 'nonce' );

	try {
		XFacets_Admin_Search_Analytics::ajax_enable();
		throw new RuntimeException( 'Unconfirmed enable returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  422, $response->status, 'Enable without the exact disclosure confirmation was accepted.' );
	}
	$_POST['confirmation'] = XFacets_Admin_Search_Analytics::ENABLE_CONFIRMATION;
	try {
		XFacets_Admin_Search_Analytics::ajax_enable();
		throw new RuntimeException( 'Confirmed enable returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  true, $response->success, 'Authorized Main enable failed.' );
		xfacets_same(  true, $response->data['state']['enabled'], 'Enable response did not expose the persisted state.' );
	}

	try {
		XFacets_Admin_Search_Analytics::ajax_delete();
		throw new RuntimeException( 'Unconfirmed delete returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  422, $response->status, 'Delete without exact confirmation was accepted.' );
	}
	$_POST['confirmation'] = XFacets_Admin_Search_Analytics::DELETE_CONFIRMATION;
	try {
		XFacets_Admin_Search_Analytics::ajax_delete();
		throw new RuntimeException( 'Confirmed delete returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  true, $response->success, 'Confirmed Main delete failed.' );
	}
	xfacets_same(  array( 'enable', 'delete' ), $GLOBALS['xfacets_admin_lifecycle_calls'], 'Lifecycle actions escaped their fixed methods.' );
};

$tests['secondary_slots_can_disable_locally_but_cannot_enable_or_delete'] = static function (): void {
	$assignment = $GLOBALS['xfacets_admin_report_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ];
	$assignment['slot'] = 2;
	$assignment['role'] = 'secondary';
	$assignment['product_index'] = 'xfs-516-slot-2-products';
	$assignment['analytics_index'] = null;
	$assignment['analytics_eligible'] = false;
	$GLOBALS['xfacets_admin_report_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $assignment;
	$GLOBALS['xfacets_admin_lifecycle_calls'] = array();
	$GLOBALS['xfacets_admin_report_reads'] = array();
	$GLOBALS['xfacets_admin_report_capability'] = true;
	$GLOBALS['xfacets_admin_report_nonce'] = true;
	$_POST = array( '_xfacets_nonce' => 'nonce' );

	try {
		XFacets_Admin_Search_Analytics::ajax_enable();
		throw new RuntimeException( 'Secondary enable returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  409, $response->status, 'Secondary enable was not rejected.' );
	}
	try {
		XFacets_Admin_Search_Analytics::ajax_disable();
		throw new RuntimeException( 'Secondary disable returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  true, $response->success, 'Local disable was blocked after assignment drift.' );
	}

	$_POST = array(
		'_xfacets_nonce' => 'nonce',
		'range_days' => '30',
		'view' => 'zero',
		'language' => 'all',
		'sort' => 'searches_desc',
		'page' => '1',
		'per_page' => '25',
	);
	try {
		XFacets_Admin_Search_Analytics::ajax_report();
		throw new RuntimeException( 'Secondary report returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  true, $response->success, 'Secondary could not read the Main report.' );
		xfacets_same(  'ready', $response->data['state'], 'Secondary report did not return the ready read model.' );
	}
	$bootstrap = XFacets_Admin_Search_Analytics::get_bootstrap_state();
	xfacets_same(  true, $bootstrap['report_eligible'], 'Secondary did not receive report-read eligibility.' );
	xfacets_same(  true, $bootstrap['data_from_main'], 'Secondary report was not labeled as Main data.' );
	xfacets_same(  1, count( $GLOBALS['xfacets_admin_report_reads'] ), 'Secondary report did not perform exactly one bounded read.' );

	$_POST = array( '_xfacets_nonce' => 'nonce', 'confirmation' => XFacets_Admin_Search_Analytics::DELETE_CONFIRMATION );
	try {
		XFacets_Admin_Search_Analytics::ajax_delete();
		throw new RuntimeException( 'Secondary delete returned normally.' );
	} catch ( XFacets_Admin_Report_Response $response ) {
		xfacets_same(  409, $response->status, 'Secondary delete was not rejected.' );
	}
	xfacets_same(  array( 'disable' ), $GLOBALS['xfacets_admin_lifecycle_calls'], 'A secondary slot reached a remote lifecycle action.' );
};

$tests['vue_renders_queries_as_text_and_has_no_free_text_filter'] = static function (): void {
	$source = file_get_contents( dirname( __DIR__ ) . '/assets/vue/src/apps/admin/elastic-server/ZeroResultsTab.vue' );
	if ( false === $source || false === strpos( $source, '{{ row.query }}' ) ) {
		throw new RuntimeException( 'The report no longer renders the query through Vue text interpolation.' );
	}
	if ( false !== strpos( $source, 'v-html' ) || false !== strpos( $source, 'type="search"' ) ) {
		throw new RuntimeException( 'The report introduced raw HTML rendering or an unbounded free-text filter.' );
	}
	if ( false === strpos( $source, "confirmation: 'delete_search_analytics'" ) || false === strpos( $source, 'window.confirm' ) ) {
		throw new RuntimeException( 'The destructive analytics action lost its browser and server confirmation contract.' );
	}
	if ( false === strpos( $source, "confirmation: 'enable_search_analytics_v1'" ) || false === strpos( $source, 'This does not share data with other stores.' ) ) {
		throw new RuntimeException( 'Enable lost its versioned disclosure or single-store boundary.' );
	}
	if ( false === strpos( $source, "operation !== 'disable' && ! analytics.eligible" ) ) {
		throw new RuntimeException( 'Disable is no longer available after Main eligibility is lost.' );
	}
	if ( false === strpos( $source, "t( 'Data from Main' )" ) || false === strpos( $source, 'analytics.data_from_main' ) ) {
		throw new RuntimeException( 'The secondary read-only report lost its clear Main data-source marker.' );
	}
	if ( false === strpos( $source, 'v-if="analytics.eligible" class="xkit-zero-results__actions"' ) ) {
		throw new RuntimeException( 'The secondary Analytics UI exposes lifecycle actions instead of remaining read-only.' );
	}
	if ( false === strpos( $source, 'type="checkbox"' ) || false === strpos( $source, '@change="toggleCollection"' ) ) {
		throw new RuntimeException( 'Search Analytics no longer uses the explicit activation switch.' );
	}
	$dpa_tab = (string) file_get_contents( dirname( __DIR__ ) . '/assets/vue/src/apps/admin/elastic-server/DpaTab.vue' );
	if ( false === strpos( $dpa_tab, "'xfacets_dpa_refresh'" ) || false === strpos( $dpa_tab, "window.addEventListener( 'focus', refreshAfterReview )" ) ) {
		throw new RuntimeException( 'Returning from the DPA page no longer rechecks server-derived acceptance state.' );
	}
	if ( false === strpos( $source, ':disabled="Boolean( lifecycleBusy ) || ( ! analytics.eligible && ! analytics.enabled )"' ) ) {
		throw new RuntimeException( 'The activation switch no longer stays disabled until DPA eligibility while preserving local disable.' );
	}
	if ( false === strpos( $source, 'v-if="analytics.enabled || ( analytics.report_eligible && ! analytics.data_from_main )"' ) ) {
		throw new RuntimeException( 'An already-enabled installation can no longer reach the switch to stop collection after assignment or eligibility drift.' );
	}
};

xfacets_run( $tests, 'Search Analytics admin report tests' );

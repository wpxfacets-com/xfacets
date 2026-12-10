<?php
/**
 * Popular Facets state and lifecycle: off by default, a merchant activation bound to one site
 * address, deletion, bounded retention, and no managed-service dependency of any kind.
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
}

$GLOBALS['xf_options']   = array();
$GLOBALS['xf_persist']   = true;
$GLOBALS['xf_home']      = 'https://shop.test';
$GLOBALS['xf_scheduled'] = array();

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function add_action() {}
function home_url( $path = '' ) { return $GLOBALS['xf_home'] . '/de/'; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function get_option( $name, $default = false ) { return 'home' === $name ? $GLOBALS['xf_home'] : ( $GLOBALS['xf_options'][ $name ] ?? $default ); }
function update_option( $name, $value, $autoload = null ) {
	if ( $GLOBALS['xf_persist'] ) {
		$GLOBALS['xf_options'][ $name ] = $value;
	}
	return $GLOBALS['xf_persist'];
}
function as_has_scheduled_action( $hook, $args = array(), $group = '' ) { return isset( $GLOBALS['xf_scheduled'][ $group . '/' . $hook ] ); }
function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $group = '', $unique = false ) {
	$GLOBALS['xf_scheduled'][ $group . '/' . $hook ] = $interval;
	return 1;
}
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) { unset( $GLOBALS['xf_scheduled'][ $group . '/' . $hook ] ); }

/** Double of the local store: records what the lifecycle asks of it. */
class XFacets_Facet_Usage_Store {
	public static bool $ready = false;
	/** @var true|WP_Error */
	public static $install = true;
	public static int $installs = 0;
	public array $calls = array();
	/** @var true|WP_Error */
	public $delete = true;
	public static function ready(): bool { return self::$ready; }
	public static function install() {
		++self::$installs;
		if ( true === self::$install ) {
			self::$ready = true;
		}
		return self::$install;
	}
	public function mark_active_day( int $now ): void { $this->calls[] = 'active:' . gmdate( 'Y-m-d', $now ); }
	public function flag_partial( int $now ): void { $this->calls[] = 'partial:' . gmdate( 'Y-m-d', $now ); }
	public function delete_all() { $this->calls[] = 'delete'; return $this->delete; }
	public function cleanup( int $now ): array { $this->calls[] = 'cleanup:' . gmdate( 'Y-m-d', $now ); return array( 'marks' => 3, 'daily' => 2, 'revisions' => 1, 'complete' => true ); }
}

require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-state.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-lifecycle.php';
require_once __DIR__ . '/lib/assertions.php';

const XF_NOW   = 1790596800; // 2026-09-28T12:00:00Z
const XF_TOKEN = XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION;

/** @return object{lifecycle: XFacets_Facet_Usage_Lifecycle, store: XFacets_Facet_Usage_Store, state: XFacets_Facet_Usage_State, now: int} */
function xf_lifecycle( bool $ready = true ): object {
	$GLOBALS['xf_options']              = array();
	$GLOBALS['xf_persist']              = true;
	$GLOBALS['xf_home']                 = 'https://shop.test';
	$GLOBALS['xf_scheduled']            = array();
	XFacets_Facet_Usage_Store::$ready    = $ready;
	XFacets_Facet_Usage_Store::$install  = true;
	XFacets_Facet_Usage_Store::$installs = 0;

	$harness        = new stdClass();
	$harness->now   = XF_NOW;
	$harness->store = new XFacets_Facet_Usage_Store();
	$harness->state = new XFacets_Facet_Usage_State();
	$harness->lifecycle = new XFacets_Facet_Usage_Lifecycle( $harness->store, $harness->state, static function () use ( $harness ): int { return $harness->now; } );

	return $harness;
}

$tests = array();

$tests['disabled_by_default_without_creating_the_option'] = static function (): void {
	$harness = xf_lifecycle();
	xfacets_same( false, $harness->state->is_enabled(), 'Collection is on by default.' );
	xfacets_same( XFacets_Facet_Usage_State::defaults(), $harness->state->get(), 'A fresh site has a non-default state.' );
	xfacets_same( array(), $GLOBALS['xf_options'], 'Reading the state created an option.' );
	XFacets_Facet_Usage_Lifecycle::ensure_scheduled();
	xfacets_same( array(), $GLOBALS['xf_scheduled'], 'A site that never enabled collection got a scheduled job.' );
};

$tests['a_managed_era_activation_is_not_carried_over'] = static function (): void {
	$harness = xf_lifecycle();
	// The retired managed collector stored schema 1 with its own notice version.
	$GLOBALS['xf_options'][ XFacets_Facet_Usage_State::OPTION_NAME ] = array(
		'enabled'        => true,
		'schema_version' => 1,
		'notice_version' => 'facet-usage-v1-2026-09-27',
		'enabled_at_gmt' => '2026-09-27T00:00:00Z',
	);
	xfacets_same( false, $harness->state->is_enabled(), 'A managed-era activation enabled local collection.' );
	xfacets_same( '', $harness->state->get()['enabled_at_gmt'], 'A managed-era timestamp leaked into the local state.' );

	$GLOBALS['xf_options'][ XFacets_Facet_Usage_State::OPTION_NAME ] = array( 'enabled' => true, 'schema_version' => 2, 'notice_version' => 'older', 'origin' => 'shop.test' );
	xfacets_same( false, $harness->state->is_enabled(), 'An activation under an older notice still collects.' );
	xfacets_error( $harness->state->update( array( 'slot' => 1 ) ), 'xfacets_facet_usage_unknown_state_field', 'A foreign field was stored.' );
};

$tests['enable_requires_the_exact_disclosure_token'] = static function (): void {
	$harness = xf_lifecycle();
	foreach ( array( '', '1', 'true', 'enable_facet_usage_v1', strtoupper( XF_TOKEN ) ) as $token ) {
		xfacets_error( $harness->lifecycle->enable( $token ), 'xfacets_facet_usage_disclosure_required', 'Enabled without the confirmation: ' . $token );
	}
	xfacets_same( array(), $GLOBALS['xf_options'], 'A refused activation wrote state.' );
	xfacets_same( array(), $harness->store->calls, 'A refused activation touched the store.' );
};

$tests['enable_is_local_creates_the_tables_and_marks_the_day_partial'] = static function (): void {
	$harness = xf_lifecycle( false );
	$state   = $harness->lifecycle->enable( XF_TOKEN );

	xfacets_true( is_array( $state ) && true === $state['enabled'], 'Enable did not turn collection on.' );
	xfacets_same( 1, XFacets_Facet_Usage_Store::$installs, 'Enable did not create the missing tables.' );
	xfacets_same( 'shop.test', $state['origin'], 'The activation is not bound to this site address.' );
	xfacets_same( '2026-09-28T12:00:00Z', $state['enabled_at_gmt'], 'Wrong activation time.' );
	xfacets_same( true, $harness->state->is_enabled(), 'The stored state does not collect.' );
	// Activation starts mid-day: the day is active, and never counted as a complete day.
	xfacets_same( array( 'active:2026-09-28', 'partial:2026-09-28' ), $harness->store->calls, 'The activation day is not flagged partial.' );
	xfacets_same( array( 'xfacets-facet-usage/xfacets_facet_usage_cleanup_daily' => DAY_IN_SECONDS ), $GLOBALS['xf_scheduled'], 'The daily cleanup is not scheduled.' );
	xfacets_same( array( XFacets_Facet_Usage_State::OPTION_NAME ), array_keys( $GLOBALS['xf_options'] ), 'Enable wrote an unexpected option.' );
};

$tests['enable_fails_closed_when_tables_or_state_cannot_be_written'] = static function (): void {
	$harness = xf_lifecycle( false );
	XFacets_Facet_Usage_Store::$install = new WP_Error( 'xfacets_facet_usage_schema_failed' );
	xfacets_error( $harness->lifecycle->enable( XF_TOKEN ), 'xfacets_facet_usage_schema_failed', 'Enabled without transactional tables.' );
	xfacets_same( false, $harness->state->is_enabled(), 'Collection is on without tables.' );

	$harness               = xf_lifecycle();
	$GLOBALS['xf_persist'] = false;
	xfacets_error( $harness->lifecycle->enable( XF_TOKEN ), 'xfacets_facet_usage_state_not_persisted', 'A failed save looked enabled.' );
	xfacets_same( array(), $harness->store->calls, 'A failed save still marked the day.' );
};

$tests['a_copied_database_does_not_inherit_the_activation'] = static function (): void {
	$harness = xf_lifecycle();
	$harness->lifecycle->enable( XF_TOKEN );

	$GLOBALS['xf_home'] = 'https://staging.shop.test';
	xfacets_same( false, $harness->state->is_enabled(), 'A copy on another address collects.' );
	xfacets_same( true, $harness->state->is_foreign_origin(), 'The copy is not reported as foreign.' );

	// Enabling on the copy is a new, explicit decision for that address.
	$state = $harness->lifecycle->enable( XF_TOKEN );
	xfacets_same( 'staging.shop.test', $state['origin'], 'The copy was not re-bound.' );
	xfacets_same( true, $harness->state->is_enabled(), 'The copy cannot be enabled.' );
	$GLOBALS['xf_home'] = 'https://shop.test';
	xfacets_same( false, $harness->state->is_enabled(), 'One activation serves two addresses.' );
};

$tests['disable_stops_at_once_keeps_data_and_flags_the_day'] = static function (): void {
	$harness = xf_lifecycle();
	$harness->lifecycle->enable( XF_TOKEN );
	$harness->store->calls = array();
	$harness->now         += HOUR_IN_SECONDS;
	$state                 = $harness->lifecycle->disable();

	xfacets_same( false, $state['enabled'], 'Disable left collection on.' );
	xfacets_same( '2026-09-28T13:00:00Z', $state['disabled_at_gmt'], 'Wrong stop time.' );
	xfacets_same( array( 'partial:2026-09-28' ), $harness->store->calls, 'Disable must flag the day and delete nothing.' );
	xfacets_same( '2026-09-28T12:00:00Z', $state['enabled_at_gmt'], 'Disable erased the activation history that keeps reports and cleanup available.' );

	$harness->store->calls = array();
	$harness->lifecycle->disable();
	xfacets_same( array(), $harness->store->calls, 'Disabling an already disabled site flagged another day.' );
};

$tests['delete_empties_the_store_and_restarts_an_enabled_day_as_partial'] = static function (): void {
	$harness = xf_lifecycle();
	$harness->lifecycle->enable( XF_TOKEN );
	$harness->store->calls = array();
	$state                 = $harness->lifecycle->delete_now();
	xfacets_same( array( 'delete', 'active:2026-09-28', 'partial:2026-09-28' ), $harness->store->calls, 'Delete while enabled did not restart the day as partial.' );
	xfacets_same( '2026-09-28T12:00:00Z', $state['last_delete_at_gmt'], 'The deletion time was not recorded.' );
	xfacets_same( true, $state['enabled'], 'Delete changed the activation.' );

	$harness->lifecycle->disable();
	$harness->store->calls = array();
	$harness->lifecycle->delete_now();
	xfacets_same( array( 'delete' ), $harness->store->calls, 'Delete while disabled marked a day as collecting.' );

	$harness->store->delete = new WP_Error( 'xfacets_facet_usage_delete_failed' );
	$harness->now          += DAY_IN_SECONDS;
	xfacets_error( $harness->lifecycle->delete_now(), 'xfacets_facet_usage_delete_failed', 'A failed deletion looked successful.' );
	xfacets_same( '2026-09-28T12:00:00Z', $harness->state->get()['last_delete_at_gmt'], 'A failed deletion recorded a deletion time.' );
};

$tests['cleanup_runs_daily_also_after_disabling_and_catches_up_when_late'] = static function (): void {
	$harness = xf_lifecycle();
	xfacets_same( array(), ( $harness->lifecycle->cleanup_if_late() ?? array() ), 'cleanup_if_late returned a value.' );
	xfacets_same( array(), $harness->store->calls, 'A site that never collected ran a cleanup.' );

	$harness->lifecycle->enable( XF_TOKEN );
	$harness->store->calls = array();
	$result                = $harness->lifecycle->cleanup();
	xfacets_same( array( 'marks' => 3, 'daily' => 2, 'revisions' => 1, 'complete' => true ), $result, 'The cleanup result was not returned.' );
	xfacets_same( array( 'cleanup:2026-09-28', 'active:2026-09-28' ), $harness->store->calls, 'An enabled day without events must still be recorded as collecting.' );
	xfacets_same( '2026-09-28T12:00:00Z', $harness->state->get()['last_cleanup_at_gmt'], 'The cleanup time was not recorded.' );

	// Disabled: retention still applies, and the day is not recorded as collecting.
	$harness->lifecycle->disable();
	$harness->store->calls = array();
	$harness->now         += DAY_IN_SECONDS;
	$harness->lifecycle->cleanup();
	xfacets_same( array( 'cleanup:2026-09-29' ), $harness->store->calls, 'Retention stopped with collection, or a disabled day was marked active.' );
	XFacets_Facet_Usage_Lifecycle::ensure_scheduled();
	xfacets_true( isset( $GLOBALS['xf_scheduled']['xfacets-facet-usage/xfacets_facet_usage_cleanup_daily'] ), 'The cleanup is no longer scheduled after disabling.' );

	// The admin report catches up when the scheduler is more than 36 hours late, not before.
	$harness->store->calls = array();
	$harness->now         += 36 * HOUR_IN_SECONDS;
	$harness->lifecycle->cleanup_if_late();
	xfacets_same( array(), $harness->store->calls, 'A cleanup exactly 36 hours old was repeated.' );
	$harness->now += 1;
	$harness->lifecycle->cleanup_if_late();
	xfacets_same( array( 'cleanup:2026-10-01' ), $harness->store->calls, 'A late cleanup was not caught up.' );

	XFacets_Facet_Usage_Store::$ready = false;
	xfacets_error( $harness->lifecycle->cleanup(), 'xfacets_facet_usage_not_installed', 'Cleanup ran without tables.' );
};

$tests['the_retired_managed_schedules_are_removed'] = static function (): void {
	xf_lifecycle();
	$GLOBALS['xf_scheduled'] = array(
		'xfacets-facet-usage/xfacets_facet_usage_maintain_daily' => DAY_IN_SECONDS,
		'xfacets-facet-usage/xfacets_facet_usage_maintain_retry' => 900,
		'xfacets-facet-usage/xfacets_facet_usage_cleanup_daily'  => DAY_IN_SECONDS,
		'xfacets-search-analytics/other'                         => DAY_IN_SECONDS,
	);
	XFacets_Facet_Usage_Lifecycle::unschedule_legacy();
	xfacets_same( array( 'xfacets-facet-usage/xfacets_facet_usage_cleanup_daily', 'xfacets-search-analytics/other' ), array_keys( $GLOBALS['xf_scheduled'] ), 'The legacy schedules were not removed, or another one was.' );
};

$tests['search_analytics_and_the_managed_connection_are_never_touched'] = static function (): void {
	$harness = xf_lifecycle();
	$GLOBALS['xf_options']['xfacets_search_analytics_state'] = array( 'enabled' => true, 'marker' => 'untouched' );
	$harness->lifecycle->enable( XF_TOKEN );
	$harness->lifecycle->cleanup();
	$harness->lifecycle->delete_now();
	$harness->lifecycle->disable();

	xfacets_same( array( 'enabled' => true, 'marker' => 'untouched' ), get_option( 'xfacets_search_analytics_state' ), 'Popular Facets changed Search Analytics.' );
	xfacets_same( array( 'xfacets_search_analytics_state', XFacets_Facet_Usage_State::OPTION_NAME ), array_keys( $GLOBALS['xf_options'] ), 'Popular Facets wrote an unexpected option.' );

	// No plan, slot, agreement or gateway: the lifecycle source names none of them, and the
	// connection screens no longer stop or gate it.
	$root = dirname( __DIR__ ) . '/includes/';
	foreach ( array( 'facet-usage/class-xfacets-facet-usage-lifecycle.php', 'facet-usage/class-xfacets-facet-usage-state.php', 'facet-usage/class-xfacets-facet-usage-store.php', 'controllers/class-xfacets-rest-facet-usage-controller.php', 'admin/class-xfacets-admin-facet-usage.php', 'facet-usage/class-xfacets-facet-usage-report-reader.php' ) as $file ) {
		$source = (string) file_get_contents( $root . $file );
		xfacets_same( 0, preg_match( '/gateway_client|Gateway_|Index_Slot|Dpa_Cache|wp_remote_|product_transport|elasticsearch/i', $source ), $file . ' depends on the managed service.' );
	}
	$uninstall = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
	foreach ( array( 'xfacets_facet_usage_marks', 'xfacets_facet_usage_daily', 'xfacets_facet_usage_revisions', "delete_option( 'xfacets_facet_usage_state' )" ) as $owned ) {
		xfacets_contains( $owned, $uninstall, 'Deleting the plugin leaves Popular Facets data behind: ' . $owned );
	}
	$settings = (string) file_get_contents( $root . 'admin/class-xfacets-admin-settings.php' );
	xfacets_same( 0, preg_match( '/prepare_facet_usage_/', $settings ), 'Disconnecting or switching environments still stops local Popular Facets.' );
};

xfacets_run( $tests, 'Facet usage lifecycle tests' );

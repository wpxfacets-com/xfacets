<?php
/** Focused Phase E retention scheduling and bounded-retry contract. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
	public function __construct(
		private string $code = '',
		private string $message = '',
		private $data = null
	) {
	}

	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

$GLOBALS['xfacets_lifecycle_options'] = array();
$GLOBALS['xfacets_lifecycle_actions'] = array();
$GLOBALS['xfacets_lifecycle_scheduled'] = array();
$GLOBALS['xfacets_lifecycle_persist'] = true;

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_lifecycle_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) {
	if ( ! $GLOBALS['xfacets_lifecycle_persist'] ) {
		return false;
	}
	$GLOBALS['xfacets_lifecycle_options'][ $name ] = $value;
	return true;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['xfacets_lifecycle_actions'][ $hook ] = array( $callback, $priority, $accepted_args );
}
function as_has_scheduled_action( $hook, $args = null, $group = '' ) {
	foreach ( $GLOBALS['xfacets_lifecycle_scheduled'] as $action ) {
		if ( $hook === $action['hook'] && $group === $action['group'] ) {
			return 1;
		}
	}
	return false;
}
function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $group = '', $unique = false ) {
	$GLOBALS['xfacets_lifecycle_scheduled'][] = compact( 'timestamp', 'interval', 'hook', 'args', 'group', 'unique' );
	return count( $GLOBALS['xfacets_lifecycle_scheduled'] );
}

require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-state.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-lifecycle.php';

function xfacets_lifecycle_reset(): XFacets_Search_Analytics_State {
	$GLOBALS['xfacets_lifecycle_options'] = array();
	$GLOBALS['xfacets_lifecycle_scheduled'] = array();
	$GLOBALS['xfacets_lifecycle_persist'] = true;
	$state = new XFacets_Search_Analytics_State();
	$state->update( array( 'enabled' => true, 'enabled_at_gmt' => '2026-08-20T10:00:00Z', 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION ) );

	return $state;
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['cutoff_keeps_exactly_the_current_ninety_utc_calendar_days'] = static function (): void {
	xfacets_same( 
		'2026-05-23',
		XFacets_Search_Analytics_Lifecycle::cutoff_day( strtotime( '2026-08-20T23:59:59Z' ) ),
		'The retention cutoff does not preserve the current 90 UTC calendar days.'
	);
};

$tests['success_updates_only_sanitized_operational_state'] = static function (): void {
	$state = xfacets_lifecycle_reset();
	$cutoffs = array();
	$schedules = array();
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		static function ( string $cutoff ) use ( &$cutoffs ) {
			$cutoffs[] = $cutoff;
			return array( 'result' => 'complete', 'deleted_documents' => 4 );
		},
		static fn(): int => strtotime( '2026-08-20T12:34:56Z' ),
		static function ( ...$args ) use ( &$schedules ) { $schedules[] = $args; },
		$state
	);

	$result = $lifecycle->execute( '2026-05-23' );
	$stored = $state->get();

	xfacets_same(  array( '2026-05-23' ), $cutoffs, 'Cleanup did not receive only the stored cutoff.' );
	xfacets_same(  'complete', $result['result'], 'A successful cleanup result was changed.' );
	xfacets_same(  '2026-08-20T12:34:56Z', $stored['last_cleanup_at_gmt'], 'Cleanup success time was not recorded.' );
	xfacets_same(  '', $stored['last_error_code'], 'A stale failure code survived cleanup success.' );
	xfacets_same(  array(), $schedules, 'A successful cleanup scheduled a retry.' );
	xfacets_same(  XFacets_Search_Analytics_State::FIELDS, array_keys( $stored ), 'Lifecycle state escaped its fixed allowlist.' );
};

$tests['transient_failures_retry_three_times_with_query_free_metadata'] = static function (): void {
	$state = xfacets_lifecycle_reset();
	$schedules = array();
	$now = strtotime( '2026-08-20T12:00:00Z' );
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		static fn() => new WP_Error( 'xfacets_gateway_transport_failed', 'Unavailable.' ),
		static function () use ( &$now ): int { return $now; },
		static function ( ...$args ) use ( &$schedules ) { $schedules[] = $args; },
		$state
	);

	$lifecycle->execute( '2026-05-23', 0 );
	$lifecycle->execute( '2026-05-23', 1 );
	$lifecycle->execute( '2026-05-23', 2 );
	$lifecycle->execute( '2026-05-23', 3 );

	xfacets_same(  3, count( $schedules ), 'Cleanup retry count is not bounded at three.' );
	xfacets_same(  $now + 300, $schedules[0][0], 'The first retry delay is incorrect.' );
	xfacets_same(  $now + 1800, $schedules[1][0], 'The second retry delay is incorrect.' );
	xfacets_same(  $now + 7200, $schedules[2][0], 'The third retry delay is incorrect.' );
	xfacets_same( 
		array( '2026-05-23', 1 ),
		$schedules[0][2],
		'Retry metadata contains more than cutoff and attempt.'
	);
	xfacets_true(  false === strpos( json_encode( $schedules ), 'query' ), 'Retry scheduling persisted query data.' );
	xfacets_same(  'xfacets_gateway_transport_failed', $state->get()['last_error_code'], 'The sanitized failure code was not recorded.' );
};

$tests['permanent_or_invalid_jobs_never_retry_or_call_the_gateway'] = static function (): void {
	$state = xfacets_lifecycle_reset();
	$calls = 0;
	$schedules = array();
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		static function () use ( &$calls ) { ++$calls; return new WP_Error( 'xfacets_gateway_invalid_response', 'Invalid.' ); },
		static fn(): int => strtotime( '2026-08-20T12:00:00Z' ),
		static function ( ...$args ) use ( &$schedules ) { $schedules[] = $args; },
		$state
	);

	$lifecycle->execute( '2026-05-23', 0 );
	$invalid = $lifecycle->execute( '2026-02-30', 0 );

	xfacets_same(  1, $calls, 'Invalid job metadata reached cleanup.' );
	xfacets_same(  array(), $schedules, 'A permanent cleanup failure scheduled a retry.' );
	xfacets_true(  $invalid instanceof WP_Error, 'Invalid cleanup job metadata was accepted.' );
};

$tests['daily_action_is_scheduled_once_only_after_enablement'] = static function (): void {
	$GLOBALS['xfacets_lifecycle_options'] = array();
	$GLOBALS['xfacets_lifecycle_scheduled'] = array();
	XFacets_Search_Analytics_Lifecycle::ensure_scheduled();
	xfacets_same(  0, count( $GLOBALS['xfacets_lifecycle_scheduled'] ), 'Disabled analytics scheduled retention work.' );

	$state = new XFacets_Search_Analytics_State();
	$state->update( array( 'enabled' => true, 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION ) );
	XFacets_Search_Analytics_Lifecycle::ensure_scheduled();
	XFacets_Search_Analytics_Lifecycle::ensure_scheduled();

	xfacets_same(  1, count( $GLOBALS['xfacets_lifecycle_scheduled'] ), 'The recurring cleanup was missing or duplicated.' );
	$action = $GLOBALS['xfacets_lifecycle_scheduled'][0];
	xfacets_same(  XFacets_Search_Analytics_Lifecycle::DAILY_HOOK, $action['hook'], 'The wrong daily hook was scheduled.' );
	xfacets_same(  array(), $action['args'], 'The daily action persisted request data.' );
};

$tests['enable_persists_only_after_verified_setup_and_schedules_retention'] = static function (): void {
	$GLOBALS['xfacets_lifecycle_options'] = array();
	$GLOBALS['xfacets_lifecycle_scheduled'] = array();
	$GLOBALS['xfacets_lifecycle_persist'] = true;
	$state = new XFacets_Search_Analytics_State();
	$observed_enabled = null;
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		null,
		static fn(): int => strtotime( '2026-08-20T14:00:00Z' ),
		null,
		$state,
		static function () use ( $state, &$observed_enabled ) {
			$observed_enabled = $state->is_enabled();
			return array( 'state' => 'created' );
		}
	);

	$result = $lifecycle->enable();
	xfacets_same(  false, $observed_enabled, 'Enablement became visible before remote setup completed.' );
	xfacets_same(  true, $result['enabled'], 'Verified setup did not enable collection.' );
	xfacets_same(  '2026-08-20T14:00:00Z', $state->get()['enabled_at_gmt'], 'Enable audit time was not stored.' );
	xfacets_same(  XFacets_Search_Analytics_State::NOTICE_VERSION, $state->get()['notice_version'], 'Enable did not persist the reviewed disclosure version.' );
	xfacets_same(  1, count( $GLOBALS['xfacets_lifecycle_scheduled'] ), 'Enable did not schedule retention.' );
};

$tests['enable_failure_or_unpersisted_state_remains_disabled'] = static function (): void {
	$GLOBALS['xfacets_lifecycle_options'] = array();
	$GLOBALS['xfacets_lifecycle_scheduled'] = array();
	$GLOBALS['xfacets_lifecycle_persist'] = true;
	$state = new XFacets_Search_Analytics_State();
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		null,
		static fn(): int => strtotime( '2026-08-20T14:00:00Z' ),
		null,
		$state,
		static fn() => new WP_Error( 'xfacets_gateway_service_unavailable', 'Unavailable.' )
	);
	$result = $lifecycle->enable();
	xfacets_true(  $result instanceof WP_Error, 'A failed setup enabled collection.' );
	xfacets_same(  false, $state->is_enabled(), 'Setup failure changed enabled state.' );
	xfacets_same(  'xfacets_gateway_service_unavailable', $state->get()['last_error_code'], 'Setup failure was not recorded safely.' );

	$GLOBALS['xfacets_lifecycle_options'] = array();
	$GLOBALS['xfacets_lifecycle_persist'] = false;
	$state = new XFacets_Search_Analytics_State();
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		null,
		static fn(): int => strtotime( '2026-08-20T14:00:00Z' ),
		null,
		$state,
		static fn() => array( 'state' => 'created' )
	);
	$result = $lifecycle->enable();
	xfacets_true(  $result instanceof WP_Error, 'An unpersisted enabled state was reported as successful.' );
	xfacets_same(  false, $state->is_enabled(), 'A failed local write exposed collection as enabled.' );
	$GLOBALS['xfacets_lifecycle_persist'] = true;
};

$tests['disable_stops_collection_and_unschedules_the_whole_group'] = static function (): void {
	$state = xfacets_lifecycle_reset();
	$unscheduled = array();
	$flushes = 0;
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		null,
		static fn(): int => strtotime( '2026-08-20T15:00:00Z' ),
		null,
		$state,
		null,
		null,
		static function ( ...$args ) use ( &$unscheduled ) { $unscheduled[] = $args; },
		static function () use ( &$flushes ) { ++$flushes; }
	);

	$result = $lifecycle->disable();
	xfacets_same(  false, $result['enabled'], 'Disable did not stop collection immediately.' );
	xfacets_same(  '2026-08-20T15:00:00Z', $state->get()['disabled_at_gmt'], 'Disable audit time was not stored.' );
	xfacets_same(  array( array( '', array(), XFacets_Search_Analytics_Lifecycle::ACTION_GROUP ) ), $unscheduled, 'Disable did not cancel the complete lifecycle group.' );
	xfacets_same(  1, $flushes, 'Disable did not invalidate the cached gateway entitlement.' );
};

$tests['disconnect_is_local_non_destructive_and_precedes_credential_removal'] = static function (): void {
	$state = xfacets_lifecycle_reset();
	$deletes = 0;
	$flushes = 0;
	$unscheduled = array();
	$now = strtotime( '2026-08-20T17:00:00Z' );
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		static fn() => array( 'result' => 'complete' ),
		static function () use ( &$now ): int { return $now; },
		null,
		$state,
		static fn() => array( 'result' => 'ready' ),
		static function () use ( &$deletes ) { ++$deletes; return array( 'result' => 'deleted' ); },
		static function ( ...$args ) use ( &$unscheduled ) { $unscheduled[] = $args; },
		static function () use ( &$flushes ) { ++$flushes; }
	);

	$result = $lifecycle->disconnect();
	xfacets_same(  false, $result['enabled'], 'Disconnect left collection enabled.' );
	xfacets_same(  '2026-08-20T17:00:00Z', $result['disabled_at_gmt'], 'Disconnect did not record when collection stopped.' );
	xfacets_same(  '2026-08-20T17:00:00Z', $result['last_disconnect_at_gmt'], 'Disconnect did not record its audit timestamp.' );
	xfacets_same(  1, $flushes, 'Disconnect did not invalidate the short-lived entitlement.' );
	xfacets_same(  array( array( '', array(), XFacets_Search_Analytics_Lifecycle::ACTION_GROUP ) ), $unscheduled, 'Disconnect did not cancel the complete analytics group.' );
	xfacets_same(  0, $deletes, 'Disconnect attempted a remote destructive delete.' );

	$GLOBALS['xfacets_lifecycle_persist'] = false;
	$now = strtotime( '2026-08-20T18:00:00Z' );
	$flushes = 0;
	$unscheduled = array();
	$failed = $lifecycle->disconnect();
	xfacets_true(  is_wp_error( $failed ), 'Disconnect continued after fail-closed state persistence failed.' );
	xfacets_same(  0, $flushes, 'A failed disconnect invalidated credentials before state was durable.' );
	xfacets_same(  array(), $unscheduled, 'A failed disconnect changed scheduler state before persistence.' );
};

$tests['delete_preserves_enablement_and_requests_recreation_only_when_needed'] = static function (): void {
	$state = xfacets_lifecycle_reset();
	$recreate = array();
	$lifecycle = new XFacets_Search_Analytics_Lifecycle(
		null,
		static fn(): int => strtotime( '2026-08-20T16:00:00Z' ),
		null,
		$state,
		null,
		static function ( bool $value ) use ( &$recreate ) { $recreate[] = $value; return array( 'result' => $value ? 'recreated' : 'deleted' ); },
		null,
		static function () {}
	);
	$result = $lifecycle->delete_now();
	xfacets_same(  array( true ), $recreate, 'Enabled delete did not request verified recreation.' );
	xfacets_same(  true, $result['enabled'], 'Enabled delete changed the collection preference.' );
	xfacets_same(  '2026-08-20T16:00:00Z', $state->get()['last_delete_at_gmt'], 'Delete audit time was not stored.' );

	$lifecycle->disable();
	$lifecycle->delete_now();
	xfacets_same(  array( true, false ), $recreate, 'Disabled delete requested recreation.' );
};

xfacets_run( $tests, 'Search Analytics lifecycle tests' );

<?php
/** Actual local lock/CAS, scope guard, signed client contract and scheduler ports. */
require __DIR__ . '/test-index-slot-coordinator.php';
use XFacets\Indexables\XFacets_Index_Slot_Assignment as Assignment;
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-ai-search-settings.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-ai-search-lifecycle.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-ai-search-admin.php';

function wp_generate_uuid4(): string { return sprintf( '%08d-0000-4000-8000-000000000000', ++$GLOBALS['xf_co_uuid'] ); }
function current_user_can( $cap ): bool { return $GLOBALS['ai_admin'] ?? false; }
function wp_verify_nonce( $nonce, $scope ): bool { return 'valid' === $nonce && XFacets_AI_Search_Admin::NONCE === $scope; }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_send_json_error( $value, $status = 200 ): void { $GLOBALS['ai_ajax'] = array( 'error', $status, $value ); }
function wp_send_json_success( $value ): void { $GLOBALS['ai_ajax'] = array( 'success', 200, $value ); }
function delete_transient( $name ): bool { return true; }
function esc_html__( $text, $domain = null ) { return $text; }
function wp_die( $message ): void { throw new RuntimeException( $message ); }
function shortcode_atts( $defaults, $values ) { return array_merge( $defaults, $values ); }
function absint( $value ): int { return abs( (int) $value ); }
function xfacets() { return (object) array( 'product_transport' => new class() { public function flush_connection_cache(): void {} } ); }
function is_multisite(): bool { return false; }
function remove_role( $name ): void {}
function wp_roles() { return (object) array( 'roles' => array() ); }
function as_unschedule_all_actions( ...$args ): void { $GLOBALS['ai_jobs'] = array(); }
final class XFacets_Indexer_Controller { const DEFAULT_BATCH_SIZE = 300; }
function as_has_scheduled_action( ...$args ): bool { return false; }
function as_schedule_single_action( ...$args ): int { $GLOBALS['ai_jobs'][] = $args; return 1; }

function ai_reset(): array {
	$wpdb = xf_co_reset();
	$GLOBALS['ai_remote'] = array( 'enabled' => false, 'revision' => 0 );
	$GLOBALS['ai_jobs'] = array(); $GLOBALS['ai_calls'] = array(); $GLOBALS['ai_during'] = null;
	$GLOBALS['ai_outage'] = false; $GLOBALS['ai_lost_ack'] = false; $GLOBALS['ai_registry_revision'] = 5; $GLOBALS['ai_registry_url'] = XF_CO_URL;
	$GLOBALS['ai_schedule_ok'] = true;
	$GLOBALS['ai_flushes'] = 0;
	$api = new XFacets_Index_Slot_API_Client( static function ( $path, $args ) {
		$GLOBALS['ai_calls'][] = array( $path, json_decode( $args['body'] ?? '{}', true ) );
		// Every first CP request sees already durable local-off plus pending withdrawal.
		$state = ai_state();
		if ( $state['enabled'] || ! $state['pending'] ) { throw new RuntimeException( 'Remote I/O preceded local-off durability.' ); }
		if ( is_callable( $GLOBALS['ai_during'] ) ) { ( $GLOBALS['ai_during'] )( $path, $args ); }
		if ( $GLOBALS['ai_outage'] ) { return new WP_Error( 'synthetic_offline' ); }
		if ( '/index-slots' === $path ) { return xf_co_list( $GLOBALS['ai_registry_revision'], 'connected', $GLOBALS['ai_registry_url'] ); }
		if ( '/index-slots/semantic-search-consent' !== $path ) { throw new RuntimeException( 'Unexpected endpoint.' ); }
		$p = json_decode( $args['body'], true );
		if ( $p['expected_revision'] !== $GLOBALS['ai_registry_revision'] ) { return xf_co_err( 409, 'assignment_changed', 'stale' ); }
		if ( array_key_exists( 'enabled', $p ) ) {
			if ( $p['expected_consent_revision'] !== $GLOBALS['ai_remote']['revision'] ) { return xf_co_err( 409, 'consent_conflict', 'stale' ); }
			$GLOBALS['ai_remote']['enabled'] = $p['enabled']; ++$GLOBALS['ai_remote']['revision'];
			if ( $GLOBALS['ai_lost_ack'] ) { return new WP_Error( 'synthetic_lost_ack' ); }
		}
		return xf_co_ok( array( 'schema_version' => 1, 'assignment_revision' => $GLOBALS['ai_registry_revision'], 'enabled' => $GLOBALS['ai_remote']['enabled'], 'consent_revision' => $GLOBALS['ai_remote']['revision'] ) );
	} );
	$store = new XFacets_Index_Slot_Datastore( $wpdb );
	$coordinator = xf_co_coordinator( $wpdb, array( 'api' => $api, 'store' => $store ) );
	$lifecycle = new XFacets_AI_Search_Lifecycle( array( 'api' => $api, 'store' => $store, 'coordinator' => $coordinator,
		'schedule' => static function ( ...$args ) { $GLOBALS['ai_jobs'][] = $args; return $GLOBALS['ai_schedule_ok']; },
		'flush_entitlement' => static function (): void { ++$GLOBALS['ai_flushes']; } ) );
	return array( $lifecycle, $wpdb );
}
function ai_state(): array { return XFacets_AI_Search_Settings::decode( XFacets_Index_Slot_Datastore::instance()->read( XFacets_AI_Search_Settings::OPTION )['value'] ); }

$tests = array();
$tests['explicit_enable_confirms_cp_then_disables_locally_before_withdrawal'] = static function (): void {
	list( $l ) = ai_reset();
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Missing state enabled.' );
	xfacets_false( is_wp_error( $l->request( true ) ), 'Enable failed.' );
	xfacets_true( XFacets_AI_Search_Settings::enabled(), 'Confirmed enable stayed off.' );
	$old_op = ai_state()['operation'];
	xfacets_false( is_wp_error( $l->request( false ) ), 'Disable failed.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Disable did not close local gate.' );
	xfacets_false( ai_state()['pending'], 'Confirmed withdrawal remained pending.' );
	xfacets_false( $GLOBALS['ai_remote']['enabled'], 'CP was not withdrawn.' );
	$count = count( $GLOBALS['ai_calls'] ); $l->retry( $old_op, 0 );
	xfacets_same( $count, count( $GLOBALS['ai_calls'] ), 'Stale callback caused I/O.' );
};
$tests['ambiguous_enable_stays_off_and_compensation_runs_while_off'] = static function (): void {
	list( $l ) = ai_reset(); $GLOBALS['ai_lost_ack'] = true;
	xfacets_true( is_wp_error( $l->request( true ) ), 'Lost ACK became local enable.' );
	xfacets_true( $GLOBALS['ai_remote']['enabled'], 'Fixture did not apply uncertain enable.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Uncertain enable opened local gate.' );
	$s = ai_state(); xfacets_true( $s['pending'], 'Compensation was not durable.' );
	$GLOBALS['ai_lost_ack'] = false; $l->retry( $s['operation'], 0 );
	xfacets_false( $GLOBALS['ai_remote']['enabled'], 'Compensation did not withdraw.' );
	xfacets_false( ai_state()['pending'], 'Compensation did not settle.' );
};
$tests['withdrawal_at_already_off_advances_revision_and_bounds_outage_retries'] = static function (): void {
	list( $l ) = ai_reset();
	$l->request( false ); xfacets_same( 1, $GLOBALS['ai_remote']['revision'], 'An already-off read did not fence delayed enable.' );
	$GLOBALS['ai_outage'] = true; $l->request( false ); $s = ai_state();
	for ( $i = 0; $i < 5; ++$i ) { $l->retry( $s['operation'] ); }
	xfacets_same( 3, ai_state()['attempt'], 'Retry admission was not bounded.' );
	xfacets_true( $l->projection()['retry_exhausted'], 'Exhausted withdrawal was hidden.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Outage reopened gate.' );
};
$tests['stale_retry_attempt_cannot_consume_a_new_retry_stage'] = static function (): void {
	list( $l ) = ai_reset(); $GLOBALS['ai_outage'] = true; $l->request( false ); $op = ai_state()['operation'];
	$l->retry( $op, 0 ); $calls = count( $GLOBALS['ai_calls'] ); $l->retry( $op, 0 );
	xfacets_same( $calls, count( $GLOBALS['ai_calls'] ), 'Duplicate callback consumed another retry stage.' );
	xfacets_same( 1, ai_state()['attempt'], 'Duplicate callback advanced attempts.' );
};
$tests['ephemeral_registry_revision_unblocks_unrelated_slot_updates_without_local_write'] = static function (): void {
	list( $l, $db ) = ai_reset(); $raw = $db->server->rows[ Assignment::OPTION_NAME ]; $GLOBALS['ai_registry_revision'] = 8;
	xfacets_false( is_wp_error( $l->request( true ) ), 'New shared revision trapped consent.' );
	xfacets_same( $raw, $db->server->rows[ Assignment::OPTION_NAME ], 'Consent refreshed local assignment.' );
	$commands = array_values( array_filter( $GLOBALS['ai_calls'], static fn( $c ) => '/index-slots/semantic-search-consent' === $c[0] ) );
	xfacets_same( 8, $commands[0][1]['expected_revision'], 'Read used stale local revision.' );
	xfacets_same( 8, $commands[1][1]['expected_revision'], 'Write replaced ephemeral revision with stale local revision.' );
};
$tests['scheduler_failure_never_sends_enable_and_missing_connection_off_creates_no_intent'] = static function (): void {
	list( $l ) = ai_reset(); $GLOBALS['ai_schedule_ok'] = false;
	xfacets_true( is_wp_error( $l->request( true ) ), 'Missing compensation scheduler accepted enable.' );
	xfacets_same( array(), $GLOBALS['ai_calls'], 'Scheduler failure sent remote enable.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Scheduler failure opened gate.' );
	list( $l, $db ) = ai_reset(); unset( $db->server->rows[ Assignment::OPTION_NAME ] );
	$l->request( false ); xfacets_false( isset( $db->server->rows[ XFacets_AI_Search_Settings::OPTION ] ), 'Unconnected default-off site gained an unresolvable intent.' );
};
$tests['copy_and_scope_changes_never_dispatch_for_another_installation'] = static function (): void {
	foreach ( array( 'license', 'node', 'slot', 'identity', 'url', 'copy' ) as $change ) {
		list( $l, $db ) = ai_reset(); $GLOBALS['ai_outage'] = true; $l->request( false ); $op = ai_state()['operation']; $GLOBALS['ai_outage'] = false;
		if ( 'license' === $change ) { $GLOBALS['xf_co_options']['xfacets_settings']['auth']['licence_key'] = 'other-license'; }
		if ( 'identity' === $change ) { $db->server->rows['xfacets_installation_id'] = 'other-installation'; }
		if ( 'url' === $change ) { $GLOBALS['xf_co_site_url'] = 'https://copy.example/'; }
		if ( 'copy' === $change ) { $GLOBALS['ai_registry_url'] = 'https://source.example/'; }
		if ( 'node' === $change || 'slot' === $change ) { $a = xf_co_assignment( 5 ); if ( 'node' === $change ) { $a['cache_server_id'] = 517; $a['product_index'] = 'xfs-517-slot-2-products'; } else { $a['slot'] = 3; $a['product_index'] = 'xfs-516-slot-3-products'; } $db->server->rows[ Assignment::OPTION_NAME ] = serialize( $a ); }
		$GLOBALS['ai_calls'] = array(); $l->retry( $op, 0 );
		$commands = array_filter( $GLOBALS['ai_calls'], static fn( $c ) => '/index-slots/semantic-search-consent' === $c[0] );
		xfacets_same( array(), $commands, 'Changed ' . $change . ' dispatched consent.' );
		xfacets_true( ai_state()['pending'], 'Changed scope discarded pending withdrawal.' );
	}
};
$tests['lost_fence_after_cp_enable_never_publishes_local_enable'] = static function (): void {
	list( $l, $db ) = ai_reset();
	$GLOBALS['ai_during'] = static function ( $path, $args ) use ( $db ): void {
		$p = json_decode( $args['body'] ?? '{}', true );
		if ( true === ( $p['enabled'] ?? null ) ) { $db->server->kill( $db->connection ); }
	};
	xfacets_true( is_wp_error( $l->request( true ) ), 'Actor without its fence published enable.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Lost fence opened local gate.' );
	xfacets_true( ai_state()['pending'], 'Lost fence discarded compensation.' );
};
$tests['admin_entry_point_rejects_privilege_nonce_and_malformed_input_before_io'] = static function (): void {
	ai_reset();
	foreach ( array( array( false, 'valid', '1' ), array( true, 'wrong', '1' ), array( true, 'valid', 'true' ), array( true, 'valid', array( '1' ) ) ) as $case ) {
		$GLOBALS['ai_admin'] = $case[0]; $_POST = array( 'action' => XFacets_AI_Search_Admin::ACTION, '_xfacets_nonce' => $case[1], 'enabled' => $case[2] );
		XFacets_AI_Search_Admin::handle(); xfacets_same( 'error', $GLOBALS['ai_ajax'][0], 'Invalid admin action succeeded.' );
		xfacets_same( array(), $GLOBALS['ai_calls'], 'Rejected action caused I/O.' );
	}
	$_POST = array( '_xfacets_nonce' => 'wrong' );
	XFacets_AI_Search_Admin::status();
	xfacets_same( array( 'error', 403, array( 'code' => 'forbidden' ) ), $GLOBALS['ai_ajax'], 'The observation did not require its scoped nonce.' );
};
$tests['admin_observation_reads_signed_pre_enable_eligibility_without_consent_or_scheduling'] = static function (): void {
	ai_reset();
	$GLOBALS['ai_admin'] = true;
	$_POST = array( 'action' => XFacets_AI_Search_Admin::STATUS_ACTION, '_xfacets_nonce' => 'valid' );
	$reply = array( 'schema_version' => 1, 'assignment_revision' => 5, 'enabled' => false, 'consent_revision' => 0, 'available_to_enable' => true );
	$GLOBALS['xf_co_script'] = array( array( '', xf_co_list( 5 ) ), array( '', xf_co_ok( $reply ) ) );
	XFacets_AI_Search_Admin::status();
	xfacets_same( array( 'success', 200, array( 'enabled' => false, 'withdrawal_pending' => false, 'retry_exhausted' => false, 'available_to_enable' => true, 'coverage' => null ) ),
		$GLOBALS['ai_ajax'], 'The off site did not project valid eligibility independently of readiness.' );
	xfacets_same( array( true, true ), array_column( $GLOBALS['xf_co_requests'], 'signed' ), 'Availability bypassed the real signer.' );
	xfacets_same( array(), $GLOBALS['ai_jobs'], 'A read scheduled work.' );
	xfacets_same( XFacets_AI_Search_Settings::initial(), ai_state(), 'A read changed local consent.' );
	$reply['available_to_enable'] = 'true';
	$GLOBALS['xf_co_script'] = array( array( '', xf_co_list( 5 ) ), array( '', xf_co_ok( $reply ) ) );
	XFacets_AI_Search_Admin::status();
	xfacets_same( null, $GLOBALS['ai_ajax'][2]['available_to_enable'], 'Malformed availability enabled the checkbox.' );
};
$tests['normal_admin_action_and_scheduler_use_real_default_composition_and_signer'] = static function (): void {
	ai_reset(); $GLOBALS['ai_admin'] = true;
	$_POST = array( 'action' => XFacets_AI_Search_Admin::ACTION, '_xfacets_nonce' => 'valid', 'enabled' => '1' );
	$reply = static fn( bool $enabled, int $revision ) => xf_co_ok( array( 'schema_version' => 1, 'assignment_revision' => 5, 'enabled' => $enabled, 'consent_revision' => $revision ) );
	$GLOBALS['xf_co_script'] = array( array( '', xf_co_list( 5 ) ), array( '', $reply( false, 0 ) ), array( '', $reply( true, 1 ) ) );
	XFacets_AI_Search_Admin::handle();
	xfacets_same( 'success', $GLOBALS['ai_ajax'][0], 'Normal administrator action did not complete.' );
	xfacets_true( XFacets_AI_Search_Settings::enabled(), 'Actual normal action did not enable after CP confirmation.' );
	xfacets_same( array( true, true, true ), array_column( $GLOBALS['xf_co_requests'], 'signed' ), 'Normal action bypassed the real signer.' );
	$_POST['enabled'] = '0'; $GLOBALS['xf_co_script'] = array( array( '', new WP_Error( 'offline' ) ) );
	XFacets_AI_Search_Admin::handle();
	xfacets_same( 'error', $GLOBALS['ai_ajax'][0], 'Remote outage was hidden.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Outage failed to persist local off.' );
	$pending = ai_state();
	$GLOBALS['xf_co_script'] = array( array( '', xf_co_list( 5 ) ), array( '', $reply( true, 1 ) ), array( '', $reply( false, 2 ) ) );
	XFacets_AI_Search_Lifecycle::run_retry( $pending['operation'], 0 );
	xfacets_false( ai_state()['pending'], 'Default scheduler callback did not settle the withdrawal.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Default callback enabled the plugin.' );
};
$tests['lost_disable_ack_reconciles_without_ever_reenabling'] = static function (): void {
	list( $l ) = ai_reset(); $l->request( true ); $GLOBALS['ai_lost_ack'] = true;
	xfacets_true( is_wp_error( $l->request( false ) ), 'Lost withdrawal ACK was hidden.' );
	xfacets_false( $GLOBALS['ai_remote']['enabled'], 'Fixture withdrawal was not applied.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Unknown withdrawal reopened local gate.' );
	$op = ai_state()['operation']; $GLOBALS['ai_lost_ack'] = false; $l->retry( $op, 0 );
	xfacets_false( ai_state()['pending'], 'Withdrawal did not settle on retry.' );
	xfacets_same( 3, $GLOBALS['ai_remote']['revision'], 'Retry did not seal another revisioned false decision.' );
};
$tests['reinstall_or_deleted_intent_makes_old_job_a_noop_and_keeps_default_off'] = static function (): void {
	list( $l, $db ) = ai_reset(); $GLOBALS['ai_outage'] = true; $l->request( false ); $op = ai_state()['operation'];
	unset( $db->server->rows[ XFacets_AI_Search_Settings::OPTION ] );
	$count = count( $GLOBALS['ai_calls'] ); $l->retry( $op, 0 );
	xfacets_same( $count, count( $GLOBALS['ai_calls'] ), 'Deleted operation caused a retry on reinstall.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Reinstall did not default off.' );
};
$tests['local_stop_inside_existing_slot_lock_keeps_outer_fence_and_sends_nothing'] = static function (): void {
	list( $l, $db ) = ai_reset(); $l->request( true );
	$store = new XFacets_Index_Slot_Datastore( $db ); $store->acquire_lock(); $calls = count( $GLOBALS['ai_calls'] );
	try {
		$l->stop_locally( true );
		xfacets_true( $store->owns_lock(), 'Nested local stop released the environment actor fence.' );
		xfacets_same( $calls, count( $GLOBALS['ai_calls'] ), 'Local credential-loss stop made a remote request.' );
		xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Local stop remained enabled.' );
		xfacets_true( ai_state()['pending'], 'Local stop lost remote withdrawal context.' );
	} finally { $store->release_lock(); }
};

$tests['confirmed_switch_and_return_clear_local_receipt_without_token_revival'] = static function (): void {
	list( $l, $db ) = ai_reset(); $l->request( true ); $op = ai_state()['operation'];
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5, 'connected', XF_CO_URL, 'unassigned' ) ), array( '/index-slots/switch', xf_co_ok( xf_co_slot3( 6 ) ) ) );
	$coordinator = xf_co_coordinator( $db );
	xfacets_false( is_wp_error( $coordinator->switch_slot( 3, 5 ) ), 'Switch failed.' );
	xfacets_false( ai_state()['pending'], 'Confirmed source removal left unresolvable withdrawal.' );
	xfacets_false( ai_state()['enabled'], 'Switch retained local enable.' );
	$reg = json_decode( xf_co_list( 6, 'unassigned' )['body'], true ); $reg['slots'][2]['site_url'] = XF_CO_URL;
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_ok( $reg ) ), array( '/index-slots/switch', xf_co_ok( xf_co_assignment( 7 ) ) ) );
	xfacets_false( is_wp_error( $coordinator->switch_slot( 2, 6 ) ), 'Return switch failed.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Returning to same slot revived stale consent.' );
	$count = count( $GLOBALS['ai_calls'] ); $l->retry( $op, 0 ); xfacets_same( $count, count( $GLOBALS['ai_calls'] ), 'Old retry reached the new ownership.' );
};
$tests['confirmed_release_settles_only_matching_withdrawal'] = static function (): void {
	list( $l, $db ) = ai_reset(); $l->request( true );
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', xf_co_release( 'released', 6 ) ) );
	xfacets_false( is_wp_error( xf_co_coordinator( $db )->disconnect( 2, 5 ) ), 'Disconnect failed.' );
	xfacets_false( ai_state()['enabled'], 'Release retained enable.' );
	xfacets_false( ai_state()['pending'], 'Confirmed release retained impossible scoped withdrawal.' );
};
$tests['confirmed_copy_reconnect_discards_only_inherited_local_preference'] = static function (): void {
	list( $l, $db ) = ai_reset(); $l->request( true );
	$GLOBALS['xf_co_site_url'] = 'https://copy.example/';
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5, 'connected', XF_CO_URL, 'unassigned' ) ), array( '/index-slots/reconnect-copy', xf_co_ok( xf_co_slot3( 6 ) ) ) );
	$count = count( $GLOBALS['ai_calls'] );
	xfacets_false( is_wp_error( xf_co_coordinator( $db )->reconnect_copy( 3, 5 ) ), 'Copy reconnect failed.' );
	xfacets_same( XFacets_AI_Search_Settings::initial(), ai_state(), 'Copy inherited source preference or pending intent.' );
	xfacets_same( $count, count( $GLOBALS['ai_calls'] ), 'Copy tried withdrawing source consent.' );
	xfacets_true( $GLOBALS['ai_remote']['enabled'], 'Copy modified original remote consent.' );
};
$tests['definite_pre_enable_failures_do_not_strand_a_previously_off_site'] = static function (): void {
	foreach ( array( 'schedule', 'scope', 'read' ) as $failure ) {
		list( $l ) = ai_reset();
		if ( 'schedule' === $failure ) { $GLOBALS['ai_schedule_ok'] = false; }
		if ( 'scope' === $failure ) { $GLOBALS['ai_registry_url'] = 'https://foreign.example/'; }
		if ( 'read' === $failure ) { $GLOBALS['ai_outage'] = true; }
		xfacets_true( is_wp_error( $l->request( true ) ), 'Pre-enable failure was hidden.' );
		xfacets_false( ai_state()['pending'], 'No-dispatch failure stranded compensation.' );
		xfacets_false( XFacets_AI_Search_Settings::enabled(), 'No-dispatch failure enabled.' );
	}
};

$tests['auth_write_holds_same_fence_until_credentials_are_changed'] = static function (): void {
	require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-settings.php';
	list( $l, $db ) = ai_reset(); $l->request( true );
	$db->server->rows['xfacets_settings'] = serialize( $GLOBALS['xf_co_options']['xfacets_settings'] );
	$other_db = new XFacets_Test_Index_Slot_Wpdb( $db->server );
	$other_store = new XFacets_Index_Slot_Datastore( $other_db );
	$other = new XFacets_AI_Search_Lifecycle( array( 'store' => $other_store, 'coordinator' => xf_co_coordinator( $other_db, array( 'store' => $other_store ) ) ) );
	$attempted = false;
	$db->server->before_write = static function ( $sql, $args ) use ( $other, &$attempted ): void {
		if ( XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED === $sql && 'xfacets_settings' === $args[1] ) {
			$attempted = true;
			xfacets_error( $other->request( true ), 'xfacets_ai_consent_busy', 'Concurrent enable entered the old-authority gap.' );
		}
	};
	XFacets_Admin_Settings::update_xfacets_settings( array( 'auth' => array( 'licence_key' => 'new-key', 'licence_secret' => 'new-secret' ) ) );
	xfacets_true( $attempted, 'Race interleaving did not run.' );
	xfacets_false( ai_state()['enabled'], 'Auth mutation retained local enable.' );
	xfacets_true( ai_state()['pending'], 'Auth mutation lost old-authority withdrawal.' );
	$settings = unserialize( $db->server->rows['xfacets_settings'] );
	xfacets_same( 'new-key', $settings['auth']['licence_key'], 'Fenced auth write failed.' );
};
$tests['normal_deactivation_attempts_remote_withdrawal_before_credentials_disappear'] = static function (): void {
	list( $l ) = ai_reset(); $l->request( true );
	$reply = static fn( bool $on, int $rev ) => xf_co_ok( array( 'schema_version' => 1, 'assignment_revision' => 5, 'enabled' => $on, 'consent_revision' => $rev ) );
	$GLOBALS['xf_co_script'] = array( array( '', xf_co_list( 5 ) ), array( '', $reply( true, 1 ) ), array( '', $reply( false, 2 ) ) );
	XFacets_AI_Search_Lifecycle::deactivate();
	xfacets_false( ai_state()['pending'], 'Reachable deactivation did not finish withdrawal.' );
	xfacets_false( ai_state()['enabled'], 'Deactivation retained local enable.' );
	xfacets_same( 3, count( $GLOBALS['xf_co_requests'] ), 'Deactivation did not use the actual signed withdrawal path.' );
};
$tests['uninstall_retains_failed_withdrawal_for_reinstall_without_local_enable'] = static function (): void {
	list( $l, $db ) = ai_reset(); $l->request( true );
	$GLOBALS['xf_co_script'] = array( array( '', new WP_Error( 'offline' ) ) );
	XFacets_AI_Search_Lifecycle::deactivate(); $pending = ai_state();
	xfacets_true( $pending['pending'], 'Offline deactivation erased remote uncertainty.' );
	define( 'WP_UNINSTALL_PLUGIN', true );
	require dirname( __DIR__ ) . '/uninstall.php';
	xfacets_same( $pending, ai_state(), 'Uninstall erased the only remote-withdrawal receipt.' );
	xfacets_false( XFacets_AI_Search_Settings::enabled(), 'Reinstall could resume local enable.' );
};

$tests['terminal_disabled_revision_settles_without_impossible_successor_write'] = static function (): void {
	list( $l ) = ai_reset(); $GLOBALS['ai_outage'] = true; $l->request( false );
	$op = ai_state()['operation']; $GLOBALS['ai_outage'] = false; $GLOBALS['ai_remote'] = array( 'enabled' => false, 'revision' => 2147483647 );
	$GLOBALS['ai_calls'] = array(); $l->retry( $op, 0 );
	xfacets_false( ai_state()['pending'], 'Terminal withdrawal remained pending.' );
	$writes = array_filter( $GLOBALS['ai_calls'], static fn( $c ) => array_key_exists( 'enabled', $c[1] ) );
	xfacets_same( array(), $writes, 'Terminal disabled revision attempted an impossible successor.' );
};

$tests['toggle_and_stop_locally_immediately_flush_gateway_entitlement_cache'] = static function (): void {
	list( $l ) = ai_reset();
	xfacets_same( 0, $GLOBALS['ai_flushes'], 'Fresh fixture already flushed.' );
	xfacets_false( is_wp_error( $l->request( true ) ), 'Enable failed.' );
	xfacets_true( $GLOBALS['ai_flushes'] >= 2, 'Enable did not flush cached entitlement before/after CP confirmation.' );
	$after_enable = $GLOBALS['ai_flushes'];
	xfacets_false( is_wp_error( $l->request( false ) ), 'Disable failed.' );
	xfacets_true( $GLOBALS['ai_flushes'] > $after_enable, 'Disable did not flush cached entitlement immediately.' );
	$l->request( true );
	$before_stop = $GLOBALS['ai_flushes'];
	xfacets_false( is_wp_error( $l->stop_locally() ), 'stop_locally failed.' );
	xfacets_true( $GLOBALS['ai_flushes'] > $before_stop, 'stop_locally did not flush cached entitlement.' );
};

xfacets_run( $tests, 'AI consent lifecycle' );

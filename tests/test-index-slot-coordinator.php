<?php
/**
 * XFT-197 coordinator: disconnect, claim with identity rotation, dispositions, recovery and fencing.
 *
 * The real API client validates exact control-plane envelopes (shapes captured from the accepted
 * CP candidate c897c5d7 controller/service with synthetic keys); the real datastore runs on the
 * MySQL-semantics double. No WordPress, database, network or gateway is involved.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

$GLOBALS['xf_co_options'] = array();

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['xf_co_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['xf_co_options'][ $name ] = $value; return true; }
function delete_option( $name ) { unset( $GLOBALS['xf_co_options'][ $name ] ); return true; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function apply_filters( $hook, $value ) {
	if ( 'xfacets_api_base' !== $hook ) {
		return $value;
	}
	++$GLOBALS['xf_co_base_reads'];
	// A stateful filter: each evaluation may answer another origin.
	if ( ! empty( $GLOBALS['xf_co_base_sequence'] ) ) {
		return array_shift( $GLOBALS['xf_co_base_sequence'] );
	}

	return $GLOBALS['xf_co_api_base'] ?? $value;
}
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, (array) $args ); }
/** Only the real signer path reaches this; it records what would have left the site. */
function wp_remote_request( $url, $args ) {
	$path = (string) parse_url( $url, PHP_URL_PATH );
	$GLOBALS['xf_co_requests'][] = array( 'path' => $path, 'body' => $args['body'] ?? null, 'signed' => isset( $args['headers']['X-Facets-Signature'] ), 'leaked' => array_key_exists( 'xfacets_expected_authority', $args ), 'host' => parse_url( $url, PHP_URL_HOST ) );
	$next = array_shift( $GLOBALS['xf_co_script'] );
	if ( null === $next ) {
		throw new RuntimeException( 'Unexpected signed request ' . $path );
	}

	return $next[1];
}
function add_filter() {}
function home_url( $path = '' ): string { return $GLOBALS['xf_co_site_url'] ?? 'https://shop.example/'; }
function add_action() {}
function xfacets_is_on_localhost(): bool { return false; }

require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-intent.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-control-plane-client.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-dpa-cache.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-index-slot-api-client.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-index-slot-coordinator.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Assignment as Assignment;
use XFacets\Indexables\XFacets_Index_Slot_Intent as Intent;

const XF_CO_OLD_ID = 'synthetic-installation-0001';
const XF_CO_URL    = 'https://shop.example/';

function xf_co_assignment( int $revision, bool $sync = false ): array {
	return array(
		'schema_version' => 1, 'assignment_revision' => $revision, 'cache_server_id' => 516, 'slot' => 2, 'role' => 'secondary',
		'label' => 'Environment 2', 'product_index' => 'xfs-516-slot-2-products', 'analytics_index' => null, 'analytics_eligible' => false,
		'requires_full_sync' => $sync, 'index_mode' => 'language_partitions_v1', 'committed_manifest_revision' => 6,
	);
}

/** The current CP list envelope; slot 2's state and URL vary. */
function xf_co_list( int $revision, string $slot2_state = 'connected', string $slot2_url = XF_CO_URL, string $slot3_state = 'connected' ): array {
	$row = static fn( int $slot, string $label, string $url, string $state ) => array( 'slot' => $slot, 'role' => 1 === $slot ? 'main' : 'secondary', 'label' => $label, 'site_url' => $url, 'connection_state' => $state, 'analytics_eligible' => 1 === $slot, 'index_mode' => 'language_partitions_v1', 'committed_manifest_revision' => 'unassigned' === $state ? 6 : 4 );
	return xf_co_ok( array(
		'schema_version' => 1, 'max_slots' => 3, 'revision' => $revision,
		'slots' => array( $row( 1, 'Main', 'https://main.example/', 'connected' ), $row( 2, 'Environment 2', 'unassigned' === $slot2_state ? '' : $slot2_url, $slot2_state ), $row( 3, 'Environment 3', 'unassigned' === $slot3_state ? '' : 'https://third.example/', $slot3_state ) ),
		'search_analytics_dpa' => array( 'status' => 'accepted_current', 'version' => '2026-08', 'accept_url' => 'https://www.wpxfacets.com/dpa/' ),
	) );
}

function xf_co_ok( array $body ): array {
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $body ) );
}

/** Exact WordPress REST error bodies as the CP candidate returns them. */
function xf_co_err( int $status, string $code, string $message, array $extra = array() ): array {
	return array( 'response' => array( 'code' => $status ), 'body' => json_encode( array( 'code' => $code, 'message' => $message, 'data' => array( 'status' => $status ) + $extra ) ) );
}

function xf_co_release( string $outcome, int $revision ): array {
	return xf_co_ok( array( 'schema_version' => 1, 'outcome' => $outcome, 'slot' => 2, 'assignment_revision' => $revision ) );
}

function xf_co_revision_conflict( int $current ): array {
	return xf_co_err( 409, 'xfs_index_slot_revision_conflict', 'The index-slot assignment changed. Refresh and try again.', array( 'current_revision' => $current ) );
}

function xf_co_slot_occupied(): array {
	return xf_co_err( 409, 'xfs_index_slot_slot_occupied', 'The selected index slot is already assigned.' );
}

/** A fresh registry: slot 2 assigned to this site under the old identity. */
function xf_co_reset( bool $assigned = true ): XFacets_Test_Index_Slot_Wpdb {
	XFacets_Index_Slot_Datastore::reset_memo();
	$GLOBALS['xf_co_options']     = array( 'xfacets_settings' => array( 'auth' => array( 'licence_key' => 'license-key', 'licence_secret' => 'license-secret' ) ) );
	$GLOBALS['xf_co_script']      = array();
	$GLOBALS['xf_co_requests']    = array();
	$GLOBALS['xf_co_events']      = array();
	$GLOBALS['xf_co_uuid']        = 0;
	$GLOBALS['xf_co_site_url']    = XF_CO_URL;
	$GLOBALS['xf_co_sync']        = array( 'running' => false );
	$GLOBALS['xf_co_cancel']      = null;
	$GLOBALS['xf_co_on_request']  = null;
	$GLOBALS['xf_co_analytics']   = array( 'enabled' => false );
	$GLOBALS['xf_co_api_base']    = 'https://cp.example/wp-json/xfacets/v1';
	$GLOBALS['xf_co_base_sequence'] = array();
	$GLOBALS['xf_co_base_reads']  = 0;
	$wpdb = new XFacets_Test_Index_Slot_Wpdb();
	$wpdb->server->rows['xfacets_installation_id'] = XF_CO_OLD_ID;
	if ( $assigned ) {
		$wpdb->server->rows[ Assignment::OPTION_NAME ] = serialize( xf_co_assignment( 5 ) );
	}
	$wpdb->server->before_write = static function ( string $q, array $a ) {
		$GLOBALS['xf_co_events'][] = 'write:' . $a[ XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED === $q ? 1 : 0 ];
	};
	$GLOBALS['wpdb'] = $wpdb;

	return $wpdb;
}

function xf_co_coordinator( XFacets_Test_Index_Slot_Wpdb $wpdb, array $overrides = array() ): XFacets_Index_Slot_Coordinator {
	$transport = static function ( $path, $args ) {
		$GLOBALS['xf_co_requests'][] = array( 'path' => $path, 'body' => $args['body'] ?? null );
		$GLOBALS['xf_co_events'][]   = 'request:' . $path;
		if ( is_callable( $GLOBALS['xf_co_on_request'] ) ) {
			( $GLOBALS['xf_co_on_request'] )( $path, $args );
		}
		$next = array_shift( $GLOBALS['xf_co_script'] );
		if ( null === $next || $next[0] !== $path ) {
			throw new RuntimeException( 'Unexpected control-plane request ' . $path );
		}

		return $next[1];
	};

	return new XFacets_Index_Slot_Coordinator(
		$overrides + array(
			'api'            => new XFacets_Index_Slot_API_Client( $transport ),
			'store'          => new XFacets_Index_Slot_Datastore( $wpdb ),
			'clock'          => static fn(): string => '2026-10-10 12:00:00',
			'uuid'           => static fn(): string => sprintf( '%08d-0000-4000-8000-000000000000', ++$GLOBALS['xf_co_uuid'] ),
			'site_url'       => static fn(): string => $GLOBALS['xf_co_site_url'],
			'stop_analytics' => static function () {
				$GLOBALS['xf_co_events'][] = 'analytics_stopped';
				return $GLOBALS['xf_co_analytics'];
			},
			'flush_bearer'   => static function (): void { $GLOBALS['xf_co_events'][] = 'bearer_flushed'; },
			'sync_log'       => static fn() => $GLOBALS['xf_co_sync'],
			'cancel_session' => static function ( string $id ) {
				$GLOBALS['xf_co_events'][] = 'cancel:' . $id;
				return $GLOBALS['xf_co_cancel'];
			},
		)
	);
}

function xf_co_intent( XFacets_Test_Index_Slot_Wpdb $wpdb ): ?Intent {
	$raw = $wpdb->server->rows['xfacets_index_slot_intent'] ?? null;
	return null === $raw ? null : Intent::from_raw( $raw );
}

function xf_co_release_body( int $revision, string $identity = XF_CO_OLD_ID ): string {
	return json_encode( array( 'schema_version' => 1, 'slot' => 2, 'installation_id' => $identity, 'site_url' => XF_CO_URL, 'expected_revision' => $revision, 'confirmation' => 'release_slot_v1' ), JSON_UNESCAPED_SLASHES );
}

function xf_co_paths(): array {
	return array_column( $GLOBALS['xf_co_requests'], 'path' );
}

/** Disconnect slot 2 at revision 5 with a definitive released answer. */
function xf_co_disconnected(): XFacets_Test_Index_Slot_Wpdb {
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', xf_co_release( 'released', 6 ) ) );
	xf_co_coordinator( $wpdb )->disconnect( 2, 5 );
	$GLOBALS['xf_co_requests'] = array();
	$GLOBALS['xf_co_events']   = array();

	return $wpdb;
}

$tests = array();

$tests['disconnect_stops_analytics_writes_ahead_releases_and_keeps_the_fallback_persistently'] = static function (): void {
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', xf_co_release( 'released', 6 ) ) );
	$result = xf_co_coordinator( $wpdb )->disconnect( 2, 5 );

	xfacets_same( array( 'state' => 'disconnected' ), $result, 'A confirmed release did not end disconnected.' );
	xfacets_same( array( '/index-slots', '/index-slots/release' ), xf_co_paths(), 'Disconnect sent anything but a list and one release (no reset, sync or claim).' );
	xfacets_same( xf_co_release_body( 5 ), $GLOBALS['xf_co_requests'][1]['body'], 'The release body is not the exact captured command.' );
	$events = $GLOBALS['xf_co_events'];
	$stop   = array_search( 'analytics_stopped', $events, true );
	$intent = array_search( 'write:xfacets_index_slot_intent', $events, true );
	$send   = array_search( 'request:/index-slots/release', $events, true );
	xfacets_true( false !== $stop && false !== $intent && false !== $send && $stop < $intent && $intent < $send, 'Analytics stop, durable intent and send are out of order.' );
	xfacets_true( in_array( 'bearer_flushed', $events, true ), 'The cached bearer was not forgotten.' );
	xfacets_same( false, isset( $wpdb->server->rows[ Assignment::OPTION_NAME ] ), 'The local assignment survived a confirmed release.' );
	xfacets_same( 'disconnected', xf_co_intent( $wpdb )->state(), 'No persistent disconnected intent was kept.' );
	foreach ( range( 1, 3 ) as $later_request ) {
		XFacets_Index_Slot_Datastore::reset_memo();
		xfacets_same( null, Assignment::current(), 'A later request resumed managed use.' );
	}
	xfacets_same( XF_CO_OLD_ID, $wpdb->server->rows['xfacets_installation_id'], 'Disconnect changed the installation identity.' );
};

$tests['a_lost_release_reply_keeps_the_context_refuses_keep_and_retries_the_same_bytes'] = static function (): void {
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', new WP_Error( 'http_request_failed', 'cURL error 28' ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	xfacets_error( $coordinator->disconnect( 2, 5 ), 'http_request_failed', 'A lost reply was not reported.' );
	$pending = $coordinator->projection();
	xfacets_same( array( 'pending', true, false, 'uncertain' ), array( $pending['state'], $pending['ambiguous'], $pending['may_keep'], $pending['last_result'] ), 'A possibly sent release was not kept as ambiguous.' );
	xfacets_same( null, Assignment::current(), 'Managed use resumed while the release is uncertain.' );
	xfacets_error( $coordinator->keep(), 'xfacets_index_slot_keep_unavailable', 'Keep was allowed after a possible send.' );
	$GLOBALS['xf_co_script'] = array( array( '/index-slots/release', xf_co_release( 'not_assigned', 6 ) ) );
	xfacets_same( array( 'state' => 'disconnected' ), $coordinator->retry(), 'A not_assigned observation did not settle the retry.' );
	xfacets_same( $GLOBALS['xf_co_requests'][1]['body'], $GLOBALS['xf_co_requests'][2]['body'], 'The retry changed the confirmed command.' );
};

$tests['after_a_refusal_only_a_warned_new_confirmation_at_a_fresh_revision_is_sent'] = static function (): void {
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', xf_co_err( 401, 'xfs_index_slot_invalid_signature', 'The request signature is invalid.' ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	xfacets_error( $coordinator->disconnect( 2, 5 ), 'xfacets_index_slot_control_plane_xfs_index_slot_invalid_signature', 'A refusal was not reported.' );
	xfacets_error( $coordinator->keep(), 'xfacets_index_slot_keep_unavailable', 'A refusal re-enabled Keep.' );

	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 8 ) ) );
	xfacets_error( $coordinator->reconfirm( 7 ), 'xfacets_index_slot_revision_conflict', 'A re-confirmation at a stale revision was sent.' );
	xfacets_same( array( '/index-slots', '/index-slots/release', '/index-slots' ), xf_co_paths(), 'A stale re-confirmation reached the release route.' );

	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 8 ) ), array( '/index-slots/release', xf_co_release( 'released', 9 ) ) );
	$intent_before = xf_co_intent( $wpdb );
	xfacets_same( array( 'state' => 'disconnected' ), $coordinator->reconfirm( 8 ), 'The warned new confirmation did not release.' );
	xfacets_same( xf_co_release_body( 8 ), $GLOBALS['xf_co_requests'][4]['body'], 'The new confirmation did not use its own fresh revision.' );
	$history = xf_co_intent( $wpdb )->history();
	xfacets_same( array( $intent_before->operation_id(), 5, 'refused', 401 ), array( $history[0]['operation_id'], $history[0]['revision'], $history[0]['result'], $history[0]['status'] ), 'The refused operation was not retained in the chain.' );
	xfacets_true( xf_co_intent( $wpdb )->may_have_sent_release(), 'The chain forgot it may have sent a release.' );
};

$tests['keep_is_available_only_when_no_request_ever_left_and_it_restores_nothing_else'] = static function (): void {
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	// The database is copied after the intent is stored but before the send: the binding refuses
	// before any HTTP.
	$wpdb->server->before_write = static function ( string $q, array $a ) {
		if ( XFacets_Index_Slot_Datastore::SQL_CREATE === $q && 'xfacets_index_slot_intent' === $a[0] ) {
			$GLOBALS['xf_co_site_url'] = 'https://copy.example/';
		}
	};
	xfacets_error( $coordinator->disconnect( 2, 5 ), 'xfacets_index_slot_copy_context', 'A copied context was sent.' );
	xfacets_same( array( '/index-slots' ), xf_co_paths(), 'A release left a copied context.' );
	$GLOBALS['xf_co_site_url'] = XF_CO_URL;
	xfacets_true( $coordinator->projection()['may_keep'], 'Keep was refused although nothing was sent.' );
	xfacets_same( array( 'state' => 'assigned', 'slot' => 2 ), $coordinator->keep(), 'Keep did not restore the environment.' );
	xfacets_same( serialize( xf_co_assignment( 5 ) ), Assignment::current()->raw(), 'Keep changed the assignment.' );
	xfacets_same( 1, count( array_keys( $GLOBALS['xf_co_events'], 'analytics_stopped', true ) ), 'Analytics was restarted or stopped again.' );
};

$tests['disconnect_preconditions_refuse_before_any_state_or_release'] = static function (): void {
	$cases = array(
		'copied site'            => array( array( array( '/index-slots', xf_co_list( 5, 'connected', 'https://source.example/' ) ) ), static function () {}, 'xfacets_index_slot_copied_site' ),
		'stale revision'         => array( array( array( '/index-slots', xf_co_list( 6 ) ) ), static function () {}, 'xfacets_index_slot_revision_conflict' ),
		'running sync'           => array( array(), static function () { $GLOBALS['xf_co_sync'] = array( 'running' => true ); }, 'xfacets_index_slot_sync_running' ),
		'uncancelled session'    => array( array(), static function () {
			$GLOBALS['xf_co_sync']   = array( 'running' => false, 'index_mode' => 'language_partitions_v1', 'gateway_session_id' => str_repeat( 'a', 32 ), 'done' => false );
			$GLOBALS['xf_co_cancel'] = new WP_Error( 'xfacets_gateway_stale_assignment_revision', 'Refused.', array( 'status' => 409 ) );
		}, 'xfacets_index_slot_sync_session_unresolved' ),
		'gateway outage'         => array( array(), static function () {
			$GLOBALS['xf_co_sync']   = array( 'running' => false, 'index_mode' => 'language_partitions_v1', 'gateway_session_id' => str_repeat( 'a', 32 ), 'done' => true, 'totals' => array( 'errors' => array( 'x' ) ) );
			$GLOBALS['xf_co_cancel'] = new WP_Error( 'xfacets_gateway_transport_failed', 'Unavailable.' );
		}, 'xfacets_index_slot_sync_session_unresolved' ),
		'analytics cannot stop'  => array( array( array( '/index-slots', xf_co_list( 5 ) ) ), static function () { $GLOBALS['xf_co_analytics'] = new WP_Error( 'state_failed', 'No.' ); }, 'xfacets_index_slot_analytics_stop_failed' ),
	);
	foreach ( $cases as $label => list( $script, $arrange, $code ) ) {
		$wpdb = xf_co_reset();
		$arrange();
		$GLOBALS['xf_co_script'] = $script;
		xfacets_error( xf_co_coordinator( $wpdb )->disconnect( 2, 5 ), $code, 'The ' . $label . ' guard did not refuse.' );
		xfacets_same( null, xf_co_intent( $wpdb ), 'The ' . $label . ' refusal stored an intent.' );
		xfacets_same( serialize( xf_co_assignment( 5 ) ), $wpdb->server->rows[ Assignment::OPTION_NAME ], 'The ' . $label . ' refusal changed the assignment.' );
		xfacets_false( in_array( '/index-slots/release', xf_co_paths(), true ), 'The ' . $label . ' refusal sent a release.' );
	}
	foreach ( array( 'cancelled' => array( 'state' => 'cancelled' ), 'already gone' => new WP_Error( 'xfacets_gateway_stale_sync_session', 'Gone.', array( 'status' => 409 ) ) ) as $label => $answer ) {
		$wpdb = xf_co_reset();
		$GLOBALS['xf_co_sync']   = array( 'running' => false, 'index_mode' => 'language_partitions_v1', 'gateway_session_id' => str_repeat( 'b', 32 ), 'done' => false, 'start_time' => 1 );
		$GLOBALS['xf_co_cancel'] = $answer;
		$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', xf_co_release( 'released', 6 ) ) );
		xfacets_same( array( 'state' => 'disconnected' ), xf_co_coordinator( $wpdb )->disconnect( 2, 5 ), 'A definitive "' . $label . '" session answer did not allow the disconnect.' );
	}
};

$tests['a_claim_after_disconnect_rotates_the_identity_once_persists_it_first_and_commits_last'] = static function (): void {
	$wpdb = xf_co_disconnected();
	$seen = null;
	$GLOBALS['xf_co_on_request'] = static function ( $path, $args ) use ( $wpdb, &$seen ) {
		if ( '/index-slots/claim' === $path ) {
			$seen = array( 'intent' => xf_co_intent( $wpdb ), 'identity' => $wpdb->server->rows['xfacets_installation_id'], 'body' => json_decode( $args['body'], true ) );
		}
	};
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ) );
	$result = xf_co_coordinator( $wpdb )->claim( 2, 6 );

	$rotated = $seen['body']['installation_id'];
	xfacets_true( XF_CO_OLD_ID !== $rotated, 'The claim after a disconnect reused the old identity.' );
	xfacets_same( $rotated, $seen['intent']->claim()['installation_id'], 'The new identity was not persisted before the claim was sent.' );
	xfacets_true( $seen['intent']->claim()['rotated'] && $seen['intent']->may_have_sent_claim(), 'The claim was sent without its write-ahead record.' );
	xfacets_same( XF_CO_OLD_ID, $seen['identity'], 'The new identity was stored before the claim was accepted.' );
	xfacets_same( array( 'state' => 'assigned', 'slot' => 2 ), $result, 'The accepted claim did not commit.' );
	xfacets_same( $rotated, $wpdb->server->rows['xfacets_installation_id'], 'The accepted identity was not committed.' );
	xfacets_same( xf_co_assignment( 7, true ), Assignment::current()->to_array(), 'The accepted assignment was not stored exactly.' );
	xfacets_same( null, xf_co_intent( $wpdb ), 'The intent survived the commit.' );
	xfacets_false( in_array( 'analytics_stopped', $GLOBALS['xf_co_events'], true ), 'Reconnect touched Search Analytics.' );
};

$tests['a_generic_409_from_a_losing_cas_keeps_the_sent_claim_and_a_same_context_replay_recovers_it'] = static function (): void {
	$wpdb = xf_co_disconnected();
	// The winning same-context request landed; this one lost the CP compare-and-swap.
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', xf_co_revision_conflict( 7 ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	xfacets_error( $coordinator->claim( 2, 6 ), 'xfacets_index_slot_control_plane_xfs_index_slot_revision_conflict', 'The CAS loss was not reported.' );
	$intent = xf_co_intent( $wpdb );
	xfacets_same( array( 'claiming', true, 2, 6 ), array( $intent->state(), $intent->may_have_sent_claim(), $intent->claim()['target_slot'], $intent->claim()['expected_revision'] ), 'A generic 409 disposed of the sent claim.' );
	xfacets_error( $coordinator->cancel_claim(), 'xfacets_index_slot_cancel_unavailable', 'A sent claim was cancelled after a 409.' );
	$identity = $intent->claim()['installation_id'];
	$GLOBALS['xf_co_script'] = array( array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ) );
	xfacets_same( array( 'state' => 'assigned', 'slot' => 2 ), $coordinator->retry(), 'The same-context replay did not recover the claim.' );
	xfacets_same( $identity, json_decode( end( $GLOBALS['xf_co_requests'] )['body'], true )['installation_id'], 'The retry changed the captured identity.' );
	xfacets_same( 6, json_decode( end( $GLOBALS['xf_co_requests'] )['body'], true )['expected_revision'], 'The retry silently advanced the revision.' );
	xfacets_same( $identity, $wpdb->server->rows['xfacets_installation_id'], 'The recovered claim committed another identity.' );
};

$tests['refusals_transport_and_malformed_claim_answers_never_discard_the_sent_context'] = static function (): void {
	foreach ( array(
		'401'       => xf_co_err( 401, 'xfs_index_slot_invalid_signature', 'The request signature is invalid.' ),
		'404'       => xf_co_err( 404, 'rest_no_route', 'No route was found matching the URL and request method.' ),
		'500'       => xf_co_err( 500, 'xfs_index_slot_corrupt_state', 'The stored index-slot registry is invalid.' ),
		'transport' => new WP_Error( 'http_request_failed', 'cURL error 28' ),
		'malformed' => xf_co_ok( array( 'schema_version' => 1 ) ),
		'wrong slot' => xf_co_ok( array_merge( xf_co_assignment( 7, true ), array( 'slot' => 3, 'label' => 'Environment 3', 'product_index' => 'xfs-516-slot-3-products' ) ) ),
	) as $label => $answer ) {
		$wpdb = xf_co_disconnected();
		$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', $answer ) );
		$coordinator = xf_co_coordinator( $wpdb );
		xfacets_true( is_wp_error( $coordinator->claim( 2, 6 ) ), 'A ' . $label . ' claim answer was treated as success.' );
		$intent = xf_co_intent( $wpdb );
		xfacets_same( array( 'claiming', true ), array( $intent->state(), $intent->may_have_sent_claim() ), 'A ' . $label . ' answer discarded the sent claim.' );
		xfacets_same( XF_CO_OLD_ID, $wpdb->server->rows['xfacets_installation_id'], 'A ' . $label . ' answer committed the new identity.' );
		xfacets_same( null, Assignment::current(), 'A ' . $label . ' answer exposed an assignment.' );
	}
};

$tests['slot_occupied_disposes_only_a_claim_whose_target_was_unassigned_at_its_revision'] = static function (): void {
	$wpdb = xf_co_disconnected();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', xf_co_slot_occupied() ) );
	$coordinator = xf_co_coordinator( $wpdb );
	xfacets_error( $coordinator->claim( 2, 6 ), 'xfacets_index_slot_control_plane_xfs_index_slot_slot_occupied', 'slot_occupied was not reported.' );
	xfacets_same( array( 'state' => 'disconnected' ), $coordinator->projection(), 'slot_occupied did not dispose of the claim.' );
	xfacets_same( XF_CO_OLD_ID, $wpdb->server->rows['xfacets_installation_id'], 'A disposed claim committed its identity.' );
	xfacets_same( 'claim', xf_co_intent( $wpdb )->history()[1]['kind'], 'The disposed claim was not archived.' );

	// A claim is never confirmed against a list that did not show the target unassigned.
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6 ) ) );
	xfacets_error( $coordinator->claim( 2, 6 ), 'xfacets_index_slot_target_unavailable', 'A claim was confirmed against an occupied target.' );
	xfacets_same( array( '/index-slots', '/index-slots/claim', '/index-slots' ), xf_co_paths(), 'An occupied target was claimed.' );
};

$tests['the_ownership_probe_is_frozen_non_mutating_and_disposes_only_above_the_captured_revision'] = static function (): void {
	$wpdb = xf_co_disconnected();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', new WP_Error( 'http_request_failed', 'cURL error 28' ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	$coordinator->claim( 2, 6 );
	$identity = xf_co_intent( $wpdb )->claim()['installation_id'];
	$probe    = json_encode( array( 'schema_version' => 1, 'slot' => 2, 'installation_id' => $identity, 'site_url' => XF_CO_URL, 'expected_revision' => 0, 'confirmation' => 'release_slot_v1' ), JSON_UNESCAPED_SLASHES );
	foreach ( array(
		'not_assigned at R'   => xf_co_release( 'not_assigned', 6 ),
		'not_assigned below R' => xf_co_release( 'not_assigned', 4 ),
		'owned: 409'          => xf_co_revision_conflict( 7 ),
		'copy URL: 409'       => xf_co_err( 409, 'xfs_index_slot_site_url_mismatch', 'This installation is a copy of another site. Its source slot cannot be released here.' ),
		'transport'           => new WP_Error( 'http_request_failed', 'cURL error 28' ),
		'malformed'           => xf_co_ok( array( 'outcome' => 'not_assigned' ) ),
	) as $label => $answer ) {
		$GLOBALS['xf_co_script'] = array( array( '/index-slots/release', $answer ) );
		$coordinator->check_claim_ownership();
		xfacets_same( $probe, end( $GLOBALS['xf_co_requests'] )['body'], 'The probe did not use the frozen target, URL, identity and revision 0 (' . $label . ').' );
		$intent = xf_co_intent( $wpdb );
		xfacets_same( array( 'claiming', true, $identity ), array( $intent->state(), $intent->may_have_sent_claim(), $intent->claim()['installation_id'] ), 'A ' . $label . ' probe answer disposed of the claim.' );
	}
	$GLOBALS['xf_co_script'] = array( array( '/index-slots/release', xf_co_release( 'not_assigned', 7 ) ) );
	xfacets_same( array( 'state' => 'disconnected' ), $coordinator->check_claim_ownership(), 'not_assigned above the captured revision did not dispose.' );
	xfacets_false( in_array( '/index-slots/claim', array_slice( xf_co_paths(), 2 ), true ), 'A probe resent the claim or refreshed its revision.' );
};

$tests['a_database_copy_may_probe_but_never_sends_a_copied_claim'] = static function (): void {
	$wpdb = xf_co_disconnected();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', new WP_Error( 'http_request_failed', 'cURL error 28' ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	$coordinator->claim( 2, 6 );
	$GLOBALS['xf_co_site_url'] = 'https://copy.example/';
	$sent = count( $GLOBALS['xf_co_requests'] );
	xfacets_error( $coordinator->retry(), 'xfacets_index_slot_copy_context', 'A copy resent the copied claim.' );
	xfacets_same( $sent, count( $GLOBALS['xf_co_requests'] ), 'A copied claim left the copy.' );
	xfacets_true( $coordinator->projection()['copy_context'], 'The copy was not flagged.' );
	$GLOBALS['xf_co_script'] = array( array( '/index-slots/release', xf_co_release( 'not_assigned', 7 ) ) );
	xfacets_same( array( 'state' => 'disconnected' ), $coordinator->check_claim_ownership(), 'A copy could not settle a claim that can never land.' );
};

$tests['an_accepted_claim_recovers_from_a_crash_at_every_commit_phase_without_mixed_exposure'] = static function (): void {
	$phases = array(
		'provider success' => array( 'xfacets_index_slot_intent', 2 ),
		'accepted result'  => array( 'xfacets_installation_id', 1 ),
		'identity written' => array( 'xfacets_index_slot_intent', 3 ),
		'assignment'       => array( 'xfacets_index_slot_intent', 4 ),
		'intent removal'   => array( 'xfacets_index_slot_intent', 5 ),
	);
	foreach ( $phases as $label => list( $option, $nth ) ) {
		$wpdb = xf_co_disconnected();
		$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ), array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ) );
		$seen = 0;
		$wpdb->server->before_write = static function ( string $q, array $a ) use ( $wpdb, $option, $nth, &$seen ) {
			$name = $a[ XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED === $q ? 1 : 0 ];
			if ( $name === $option && ++$seen === $nth ) {
				$wpdb->server->fail_statements = 1; // The process dies at this write.
			}
		};
		$coordinator = xf_co_coordinator( $wpdb );
		xfacets_true( is_wp_error( $coordinator->claim( 2, 6 ) ), 'The crash at "' . $label . '" was not reported.' );
		xfacets_same( null, Assignment::current(), 'A half-committed claim was exposed after a crash at "' . $label . '".' );
		$wpdb->server->before_write = null;
		$recovered = xf_co_coordinator( $wpdb )->retry();
		if ( is_wp_error( $recovered ) ) {
			$recovered = xf_co_coordinator( $wpdb )->projection();
		}
		$identity = $wpdb->server->rows['xfacets_installation_id'];
		xfacets_same( array( 'state' => 'assigned', 'slot' => 2 ), xf_co_coordinator( $wpdb )->projection(), 'Recovery after "' . $label . '" did not converge.' );
		xfacets_true( XF_CO_OLD_ID !== $identity, 'Recovery after "' . $label . '" left the old identity.' );
		xfacets_same( xf_co_assignment( 7, true ), Assignment::current()->to_array(), 'Recovery after "' . $label . '" stored another assignment.' );
		xfacets_same( null, xf_co_intent( $wpdb ), 'Recovery after "' . $label . '" kept the intent.' );
	}
};

$tests['a_stale_actor_that_lost_its_lock_cannot_change_a_newer_operation'] = static function (): void {
	$wpdb = xf_co_disconnected();
	$other = new XFacets_Test_Index_Slot_Wpdb( $wpdb->server );
	$GLOBALS['xf_co_script'] = array(
		array( '/index-slots', xf_co_list( 6, 'unassigned' ) ),
		array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ), // Actor B's same-context replay.
		array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ), // Actor A's original, answered late.
	);
	$actor_a = xf_co_coordinator( $wpdb );
	$GLOBALS['xf_co_on_request'] = static function ( $path ) use ( $wpdb, $other ) {
		static $done = false;
		if ( '/index-slots/claim' !== $path || $done ) {
			return;
		}
		$done = true;
		// A's DB connection dies while its claim is on the wire; B takes the lock and recovers.
		$wpdb->server->kill( $wpdb->connection );
		$result = xf_co_coordinator( $other )->retry();
		xfacets_same( array( 'state' => 'assigned', 'slot' => 2 ), $result, 'Actor B could not recover the claim.' );
	};
	xfacets_error( $actor_a->claim( 2, 6 ), 'xfacets_index_slot_fence_lost', 'The stale actor did not stop.' );
	xfacets_same( null, xf_co_intent( $wpdb ), 'The stale actor recreated an intent.' );
	xfacets_same( xf_co_assignment( 7, true ), Assignment::current()->to_array(), 'The stale actor changed the committed assignment.' );
	xfacets_same( 1, $wpdb->replays, 'The reconnect-and-replay path was not exercised.' );
};

$tests['explicit_actions_refuse_while_another_connection_holds_the_lock_with_no_takeover'] = static function (): void {
	$wpdb  = xf_co_reset();
	$other = new XFacets_Index_Slot_Datastore( new XFacets_Test_Index_Slot_Wpdb( $wpdb->server ) );
	xfacets_true( $other->acquire_lock(), 'The competing action could not take the lock.' );
	$coordinator = xf_co_coordinator( $wpdb );
	foreach ( array( 'disconnect' => static fn() => $coordinator->disconnect( 2, 5 ), 'claim' => static fn() => $coordinator->claim( 2, 5 ), 'switch' => static fn() => $coordinator->switch_slot( 3, 5 ), 'retry' => static fn() => $coordinator->retry() ) as $label => $action ) {
		xfacets_error( $action(), 'xfacets_index_slot_action_in_progress', 'A concurrent ' . $label . ' was not refused.' );
	}
	xfacets_same( array(), xf_co_paths(), 'A refused action reached the control plane.' );
	xfacets_same( serialize( xf_co_assignment( 5 ) ), $wpdb->server->rows[ Assignment::OPTION_NAME ], 'A refused action changed the assignment.' );
};

$tests['refresh_writers_racing_a_release_or_a_new_claim_are_dropped'] = static function (): void {
	$wpdb  = xf_co_reset();
	$stale = Assignment::current();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', xf_co_release( 'released', 6 ) ) );
	xf_co_coordinator( $wpdb )->disconnect( 2, 5 );
	xfacets_error( Assignment::replace( $stale, $stale->with_revision( 9 ) ), 'xfacets_index_slot_assignment_changed', 'A late refresh recreated the released assignment.' );
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ) );
	xf_co_coordinator( $wpdb )->claim( 2, 6 );
	xfacets_error( Assignment::replace( $stale, $stale->with_revision( 9 ) ), 'xfacets_index_slot_assignment_changed', 'A late refresh overwrote the new claim.' );
	xfacets_same( xf_co_assignment( 7, true ), Assignment::current()->to_array(), 'The new claim was overwritten.' );
};

$tests['switch_and_copy_reconnect_write_only_under_the_fence_and_never_during_an_intent'] = static function (): void {
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5, 'connected', XF_CO_URL, 'unassigned' ) ), array( '/index-slots/switch', xf_co_ok( array_merge( xf_co_assignment( 6, true ), array( 'slot' => 3, 'label' => 'Environment 3', 'product_index' => 'xfs-516-slot-3-products' ) ) ) ) );
	$switched = xf_co_coordinator( $wpdb )->switch_slot( 3, 5 );
	xfacets_same( 3, $switched['assignment']['slot'], 'The switch did not store the new slot.' );
	xfacets_same( 3, Assignment::current()->slot(), 'The switched assignment is not current.' );

	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5, 'connected', 'https://source.example/', 'unassigned' ) ), array( '/index-slots/reconnect-copy', xf_co_ok( array_merge( xf_co_assignment( 6, true ), array( 'slot' => 3, 'label' => 'Environment 3', 'product_index' => 'xfs-516-slot-3-products' ) ) ) ) );
	$reconnected = xf_co_coordinator( $wpdb )->reconnect_copy( 3, 5 );
	xfacets_same( array( 'state' => 'assigned', 'slot' => 3 ), $reconnected, 'The copy did not reconnect.' );
	$body = json_decode( end( $GLOBALS['xf_co_requests'] )['body'], true );
	xfacets_same( array( XF_CO_OLD_ID, $body['new_installation_id'] ), array( $body['source_installation_id'], $wpdb->server->rows['xfacets_installation_id'] ), 'The copy did not take its own identity under the fence.' );

	$wpdb = xf_co_disconnected();
	foreach ( array( 'switch' => static fn( $c ) => $c->switch_slot( 3, 6 ), 'reconnect' => static fn( $c ) => $c->reconnect_copy( 3, 6 ) ) as $label => $action ) {
		xfacets_true( is_wp_error( $action( xf_co_coordinator( $wpdb ) ) ), 'A ' . $label . ' ran during a disconnect intent.' );
	}
	xfacets_same( array(), xf_co_paths(), 'An action during an intent reached the control plane.' );
};

$tests['projection_is_read_only_browser_safe_and_initial_cancel_needs_no_call'] = static function (): void {
	$wpdb = xf_co_reset();
	$before = $wpdb->server->rows;
	$view   = xf_co_coordinator( $wpdb )->projection();
	xfacets_same( array( 'state' => 'assigned', 'slot' => 2 ), $view, 'An untouched site changed state (the modal Cancel makes no call).' );
	xfacets_same( $before, $wpdb->server->rows, 'Reading the projection wrote state.' );
	xfacets_same( array(), xf_co_paths(), 'Reading the projection reached the control plane.' );

	$wpdb = xf_co_disconnected();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', new WP_Error( 'http_request_failed', 'cURL error 28' ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	$coordinator->claim( 2, 6 );
	$json = json_encode( $coordinator->projection() );
	foreach ( array( 'installation', 'identity', 'sha256', 'xfs-516', 'product_index', 'raw', 'operation_id', XF_CO_OLD_ID ) as $private ) {
		xfacets_false( str_contains( $json, $private ), 'The browser projection exposed ' . $private . '.' );
	}
};

$tests['sync_admission_shares_the_lock_and_releases_it_on_every_path'] = static function (): void {
	$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php' );
	$start  = strpos( $source, 'public function start_sync(' );
	$body   = substr( $source, $start, strpos( $source, 'private function start_admitted_sync(' ) - $start );
	xfacets_true( str_contains( $body, '$store->acquire_lock()' ) && str_contains( $body, 'finally {' ) && str_contains( $body, '$store->release_lock();' ), 'Product sync admission no longer takes and always releases the environment lock.' );
	xfacets_true( strpos( $body, 'reset_memo()' ) > strpos( $body, '$store->acquire_lock()' ) && strpos( $body, 'reset_memo()' ) < strrpos( $body, 'start_admitted_sync(' ), 'Sync admission no longer re-reads the barrier under the lock.' );
	xfacets_false( str_contains( $source, 'XFacets_Index_Slot_Assignment::store(' ), 'An unfenced assignment creator came back.' );
};

/* ---------------------------------------------------------------- XFT-197 root/QA corrections */

function xf_co_slot3( int $revision ): array {
	return array_merge( xf_co_assignment( $revision, true ), array( 'slot' => 3, 'label' => 'Environment 3', 'product_index' => 'xfs-516-slot-3-products' ) );
}

/** The list a copy of https://source.example/ sees, with slot 3 free. */
function xf_co_copy_list( int $revision ): array {
	return xf_co_list( $revision, 'connected', 'https://source.example/', 'unassigned' );
}

/** A competing actor takes the lock after this actor's connection died. */
function xf_co_steal_lock( XFacets_Test_Index_Slot_Wpdb $wpdb ): XFacets_Index_Slot_Datastore {
	$wpdb->server->kill( $wpdb->connection );
	$store = new XFacets_Index_Slot_Datastore( new XFacets_Test_Index_Slot_Wpdb( $wpdb->server ) );
	if ( ! $store->acquire_lock() ) {
		throw new RuntimeException( 'The competing actor could not take the lock.' );
	}

	return $store;
}

/** Crash (process death) at the `$nth` write of `$option`. */
function xf_co_crash_at( XFacets_Test_Index_Slot_Wpdb $wpdb, string $option, int $nth ): void {
	$seen = 0;
	$wpdb->server->before_write = static function ( string $q, array $a ) use ( $option, $nth, &$seen ): void {
		$name = $a[ XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED === $q ? 1 : 0 ];
		if ( $name === $option && ++$seen === $nth ) {
			throw new RuntimeException( 'Process died at ' . $option . ' #' . $nth );
		}
	};
}

function xf_co_set_license( string $key, string $secret = 'license-secret' ): void {
	$GLOBALS['xf_co_options']['xfacets_settings']['auth'] = array( 'licence_key' => $key, 'licence_secret' => $secret );
}

$tests['c1_a_lost_fence_is_never_success_and_the_stale_actor_sends_nothing'] = static function (): void {
	// Root repro: the newer actor stores exactly the bytes of the stale actor's write-ahead.
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', new WP_Error( 'http_request_failed', 'Synthetic lost reply' ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	$coordinator->disconnect( 2, 5 );
	$GLOBALS['xf_co_requests'] = array();
	$GLOBALS['xf_co_script']   = array( array( '/index-slots/release', xf_co_release( 'not_assigned', 6 ) ) );
	$newer = null;
	$wpdb->server->before_write = static function ( string $q, array $a ) use ( $wpdb, &$newer ): void {
		if ( XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED !== $q || Intent::OPTION_NAME !== $a[1] ) {
			return;
		}
		$wpdb->server->before_write = null;
		$newer = xf_co_steal_lock( $wpdb )->replace_fenced( $a[1], $a[2], $a[0] );
	};
	xfacets_error( $coordinator->retry(), 'xfacets_index_slot_fence_lost', 'A stale actor accepted a lost fence as success.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, $newer, 'The newer actor did not store the identical write-ahead.' );
	xfacets_same( array(), xf_co_paths(), 'The stale actor sent a release after losing its lock.' );
	xfacets_same( 1, $wpdb->replays, 'The reconnect-and-replay path was not exercised.' );
	xfacets_same( Intent::STATE_PENDING, xf_co_intent( $wpdb )->state(), 'The pending release context was lost.' );

	// Every other path that reaches the control plane stops when the lock is lost before it.
	$reconfirm = static function (): XFacets_Test_Index_Slot_Wpdb {
		$wpdb = xf_co_reset();
		$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', xf_co_revision_conflict( 6 ) ) );
		xf_co_coordinator( $wpdb )->disconnect( 2, 5 );
		return $wpdb;
	};
	$cases = array(
		'disconnect' => array( 'xf_co_reset', xf_co_list( 5 ), static fn( $c ) => $c->disconnect( 2, 5 ) ),
		'claim'      => array( 'xf_co_disconnected', xf_co_list( 6, 'unassigned' ), static fn( $c ) => $c->claim( 2, 6 ) ),
		'switch'     => array( 'xf_co_reset', xf_co_list( 5, 'connected', XF_CO_URL, 'unassigned' ), static fn( $c ) => $c->switch_slot( 3, 5 ) ),
		'reconnect'  => array( 'xf_co_reset', xf_co_copy_list( 5 ), static fn( $c ) => $c->reconnect_copy( 3, 5 ) ),
		'reconfirm'  => array( $reconfirm, xf_co_list( 6 ), static fn( $c ) => $c->reconfirm( 6 ) ),
	);
	foreach ( $cases as $label => list( $setup, $list, $action ) ) {
		$wpdb   = $setup();
		$before = $wpdb->server->rows;
		$GLOBALS['xf_co_requests']   = array();
		$GLOBALS['xf_co_script']     = array( array( '/index-slots', $list ) );
		$GLOBALS['xf_co_on_request'] = static function ( $path ) use ( $wpdb ): void {
			if ( '/index-slots' === $path ) {
				xf_co_steal_lock( $wpdb );
			}
		};
		xfacets_error( $action( xf_co_coordinator( $wpdb ) ), 'xfacets_index_slot_fence_lost', 'A ' . $label . ' continued after losing its lock.' );
		xfacets_same( array( '/index-slots' ), xf_co_paths(), 'A ' . $label . ' sent a mutating request after losing its lock.' );
		xfacets_same( $before, $wpdb->server->rows, 'A ' . $label . ' that lost its lock changed local state.' );
		$GLOBALS['xf_co_on_request'] = null;
	}

	// The ownership probe: the lock is lost after the authority check, just before the request.
	$wpdb = xf_co_disconnected();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', new WP_Error( 'http_request_failed', 'Synthetic lost reply' ) ) );
	xf_co_coordinator( $wpdb )->claim( 2, 6 );
	$GLOBALS['xf_co_requests'] = array();
	$before = $wpdb->server->rows;
	$armed  = false;
	$probe  = xf_co_coordinator( $wpdb, array( 'authority' => static function () use ( $wpdb, &$armed ) {
		if ( $armed ) {
			$armed = false;
			xf_co_steal_lock( $wpdb );
		}
		return XFacets_Control_Plane_Client::api_authority();
	} ) );
	$armed = true;
	xfacets_error( $probe->check_claim_ownership(), 'xfacets_index_slot_fence_lost', 'The ownership probe ran without the lock.' );
	xfacets_same( array(), xf_co_paths(), 'The ownership probe was sent without the lock.' );
	xfacets_same( $before, $wpdb->server->rows, 'The probe without the lock changed local state.' );
};

$tests['c3_a_copy_reconnection_recovers_idempotently_from_a_crash_at_every_boundary'] = static function (): void {
	$boundaries = array(
		// Root repro first: the process dies after the identity write, before the assignment write.
		'assignment'       => array( Assignment::OPTION_NAME, 1 ),
		'write-ahead'      => array( Intent::OPTION_NAME, 2 ),
		'accepted result'  => array( Intent::OPTION_NAME, 3 ),
		'identity'         => array( 'xfacets_installation_id', 1 ),
		'identity phase'   => array( Intent::OPTION_NAME, 4 ),
		'assignment phase' => array( Intent::OPTION_NAME, 5 ),
		'intent removal'   => array( Intent::OPTION_NAME, 6 ),
	);
	foreach ( $boundaries as $label => list( $option, $nth ) ) {
		foreach ( array( 'retry', 'same reconnect' ) as $resume ) {
			$wpdb = xf_co_reset();
			$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_copy_list( 5 ) ), array( '/index-slots/reconnect-copy', xf_co_ok( xf_co_slot3( 6 ) ) ), array( '/index-slots/reconnect-copy', xf_co_ok( xf_co_slot3( 6 ) ) ) );
			xf_co_crash_at( $wpdb, $option, $nth );
			$died = false;
			try {
				xf_co_coordinator( $wpdb )->reconnect_copy( 3, 5 );
			} catch ( RuntimeException $e ) {
				$died = true;
			}
			$wpdb->server->before_write = null;
			xfacets_true( $died, 'The crash at "' . $label . '" was not reached.' );
			XFacets_Index_Slot_Datastore::reset_memo();
			xfacets_same( null, Assignment::current(), 'A half-reconnected copy exposed a binding after a crash at "' . $label . '".' );
			xfacets_same( 'reconnecting', xf_co_coordinator( $wpdb )->projection()['state'], 'The reconnection context was lost at "' . $label . '".' );

			$coordinator = xf_co_coordinator( $wpdb );
			$result      = 'retry' === $resume ? $coordinator->retry() : $coordinator->reconnect_copy( 3, 5 );
			$where       = '"' . $label . '" (' . $resume . ')';
			xfacets_same( array( 'state' => 'assigned', 'slot' => 3 ), $result, 'Recovery after ' . $where . ' did not converge.' );
			$bodies = array_values( array_unique( array_column( array_filter( $GLOBALS['xf_co_requests'], static fn( $r ) => '/index-slots/reconnect-copy' === $r['path'] ), 'body' ) ) );
			xfacets_same( 1, count( $bodies ), 'A resent reconnection changed its frozen context after ' . $where . '.' );
			$body = json_decode( $bodies[0], true );
			xfacets_same( array( 2, 3, XF_CO_OLD_ID ), array( $body['source_slot'], $body['slot'], $body['source_installation_id'] ), 'The source/target context drifted after ' . $where . '.' );
			xfacets_same( $body['new_installation_id'], $wpdb->server->rows['xfacets_installation_id'], 'The copy did not keep its frozen new identity after ' . $where . '.' );
			xfacets_same( serialize( xf_co_slot3( 6 ) ), $wpdb->server->rows[ Assignment::OPTION_NAME ], 'The copy stored another assignment after ' . $where . '.' );
			xfacets_same( null, xf_co_intent( $wpdb ), 'Recovery after ' . $where . ' kept the intent.' );
		}
	}
};

$tests['c3_a_reconnection_that_lost_its_lock_or_changed_url_or_identity_stops_without_writes'] = static function (): void {
	// Lost lock while the reconnection is on the wire: the newer actor completes it, the stale one stops.
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_copy_list( 5 ) ), array( '/index-slots/reconnect-copy', xf_co_ok( xf_co_slot3( 6 ) ) ), array( '/index-slots/reconnect-copy', xf_co_ok( xf_co_slot3( 6 ) ) ) );
	$other = new XFacets_Test_Index_Slot_Wpdb( $wpdb->server );
	$GLOBALS['xf_co_on_request'] = static function ( $path ) use ( $wpdb, $other ): void {
		static $done = false;
		if ( '/index-slots/reconnect-copy' !== $path || $done ) {
			return;
		}
		$done = true;
		$wpdb->server->kill( $wpdb->connection );
		xfacets_same( array( 'state' => 'assigned', 'slot' => 3 ), xf_co_coordinator( $other )->retry(), 'The newer actor could not complete the reconnection.' );
	};
	xfacets_error( xf_co_coordinator( $wpdb )->reconnect_copy( 3, 5 ), 'xfacets_index_slot_fence_lost', 'The stale reconnection did not stop.' );
	xfacets_same( serialize( xf_co_slot3( 6 ) ), $wpdb->server->rows[ Assignment::OPTION_NAME ], 'The stale actor changed the committed assignment.' );
	xfacets_same( null, xf_co_intent( $wpdb ), 'The stale actor recreated an intent.' );

	// A copy of the half-reconnected database at another URL neither sends nor commits it.
	foreach ( array( 'lost reply' => null, 'accepted, crash at identity' => array( 'xfacets_installation_id', 1 ) ) as $label => $crash ) {
		$wpdb = xf_co_reset();
		$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_copy_list( 5 ) ), array( '/index-slots/reconnect-copy', null === $crash ? new WP_Error( 'http_request_failed', 'Synthetic lost reply' ) : xf_co_ok( xf_co_slot3( 6 ) ) ) );
		if ( null !== $crash ) {
			xf_co_crash_at( $wpdb, $crash[0], $crash[1] );
		}
		try {
			xf_co_coordinator( $wpdb )->reconnect_copy( 3, 5 );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		$wpdb->server->before_write = null;
		$before = $wpdb->server->rows;
		$GLOBALS['xf_co_requests'] = array();
		$GLOBALS['xf_co_site_url'] = 'https://other-copy.example/';
		foreach ( array( 'retry' => static fn( $c ) => $c->retry(), 'reconnect' => static fn( $c ) => $c->reconnect_copy( 3, 5 ) ) as $action => $run ) {
			xfacets_error( $run( xf_co_coordinator( $wpdb ) ), 'xfacets_index_slot_copy_context', 'A ' . $action . ' from another URL continued the reconnection (' . $label . ').' );
		}
		xfacets_same( array(), xf_co_paths(), 'A reconnection was sent from another URL (' . $label . ').' );
		xfacets_same( $before, $wpdb->server->rows, 'Another URL changed the reconnection state (' . $label . ').' );
	}

	// An unexpected identity or a newer assignment is never used as the frozen expectation.
	foreach ( array( 'identity' => array( 'xfacets_installation_id', 'unrelated-identity-0009', 'xfacets_installation_id', 1 ), 'assignment' => array( Assignment::OPTION_NAME, serialize( xf_co_assignment( 9 ) ), Assignment::OPTION_NAME, 1 ) ) as $label => list( $row, $bytes, $crash_option, $crash_nth ) ) {
		$wpdb = xf_co_reset();
		$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_copy_list( 5 ) ), array( '/index-slots/reconnect-copy', xf_co_ok( xf_co_slot3( 6 ) ) ) );
		xf_co_crash_at( $wpdb, $crash_option, $crash_nth );
		try {
			xf_co_coordinator( $wpdb )->reconnect_copy( 3, 5 );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		$wpdb->server->before_write = null;
		$wpdb->server->rows[ $row ] = $bytes;
		$before = $wpdb->server->rows;
		xfacets_error( xf_co_coordinator( $wpdb )->retry(), 'xfacets_index_slot_needs_support', 'A changed ' . $label . ' was overwritten as if it were the frozen expectation.' );
		xfacets_same( $before, $wpdb->server->rows, 'A changed ' . $label . ' led to a local write.' );
	}
};

$tests['retired_pending_reconnection_is_preserved_and_refused_before_any_send'] = static function (): void {
	foreach ( array( 'valid old row' => serialize( array( 'source_slot' => 2, 'target_slot' => 3, 'site_url' => XF_CO_URL, 'source_installation_id' => XF_CO_OLD_ID, 'new_installation_id' => 'legacy-new-identity-0003' ) ), 'corrupt old row' => 'not serialized' ) as $label => $raw ) {
		$wpdb = xf_co_reset();
		$wpdb->server->rows[ XFacets_Index_Slot_Coordinator::PENDING_RECONNECT_OPTION ] = $raw;
		$wpdb->server->rows['xfacets_installation_id'] = 'legacy-new-identity-0003';
		$before = $wpdb->server->rows;
		$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'connected', 'https://source.example/', 'connected' ) ), array( '/index-slots/reconnect-copy', xf_co_ok( xf_co_slot3( 6 ) ) ) );
		xfacets_error( xf_co_coordinator( $wpdb )->reconnect_copy( 3, 5 ), 'xfacets_index_slot_invalid_pending', 'The retired reconnection was adopted (' . $label . ').' );
		xfacets_same( array(), xf_co_paths(), 'A retired pending row caused an external request (' . $label . ').' );
		xfacets_same( $before, $wpdb->server->rows, 'Refusing a retired reconnection changed identity, assignment or retained bytes (' . $label . ').' );
	}
};

$tests['c4_a_pending_release_is_bound_to_its_authority_and_allows_a_same_authority_secret_refresh'] = static function (): void {
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', new WP_Error( 'http_request_failed', 'Synthetic lost reply' ) ) );
	xf_co_coordinator( $wpdb )->disconnect( 2, 5 );
	$intent = $wpdb->server->rows[ Intent::OPTION_NAME ];
	foreach ( array( 'another license' => static fn() => xf_co_set_license( 'different-subscription-key', 'different-secret' ), 'another origin' => static function (): void { $GLOBALS['xf_co_api_base'] = 'https://other-cp.example/wp-json/xfacets/v1'; } ) as $label => $drift ) {
		$drift();
		$GLOBALS['xf_co_requests'] = array();
		$coordinator = xf_co_coordinator( $wpdb );
		xfacets_error( $coordinator->retry(), 'xfacets_index_slot_authority_changed', 'A pending release was resent under ' . $label . '.' );
		xfacets_error( $coordinator->reconfirm( 6 ), 'xfacets_index_slot_authority_changed', 'A pending release was re-confirmed under ' . $label . '.' );
		xfacets_true( $coordinator->projection()['authority_changed'], 'The projection did not flag ' . $label . '.' );
		xfacets_same( array(), xf_co_paths(), 'A request left under ' . $label . '.' );
		xfacets_same( $intent, $wpdb->server->rows[ Intent::OPTION_NAME ], 'The recovery context changed under ' . $label . '.' );
		xf_co_set_license( 'license-key' );
		$GLOBALS['xf_co_api_base'] = 'https://cp.example/wp-json/xfacets/v1';
	}
	xf_co_set_license( 'license-key', 'refreshed-secret' );
	$GLOBALS['xf_co_script'] = array( array( '/index-slots/release', xf_co_release( 'not_assigned', 6 ) ) );
	xfacets_same( array( 'state' => 'disconnected' ), xf_co_coordinator( $wpdb )->retry(), 'A same-authority secret refresh blocked the pending release.' );
	xfacets_same( xf_co_release_body( 5 ), end( $GLOBALS['xf_co_requests'] )['body'], 'The refreshed retry changed the captured release.' );
};

$tests['c4_an_uncertain_claim_its_probe_and_its_commit_stay_with_the_captured_authority'] = static function (): void {
	// Root repro: after a license change the probe must not dispose the original claim.
	$wpdb = xf_co_disconnected();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', new WP_Error( 'http_request_failed', 'Synthetic lost reply' ) ) );
	xf_co_coordinator( $wpdb )->claim( 2, 6 );
	$intent = $wpdb->server->rows[ Intent::OPTION_NAME ];
	xf_co_set_license( 'different-subscription-key', 'different-secret' );
	$GLOBALS['xf_co_requests'] = array();
	$GLOBALS['xf_co_script']   = array( array( '/index-slots/release', xf_co_release( 'not_assigned', 99 ) ), array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ) );
	$coordinator = xf_co_coordinator( $wpdb );
	xfacets_error( $coordinator->check_claim_ownership(), 'xfacets_index_slot_authority_changed', 'Another license probed and disposed the claim.' );
	xfacets_error( $coordinator->retry(), 'xfacets_index_slot_authority_changed', 'Another license resent the claim.' );
	xfacets_error( $coordinator->cancel_claim(), 'xfacets_index_slot_cancel_unavailable', 'A sent claim was cancelled after the license changed.' );
	xfacets_same( array(), xf_co_paths(), 'A request left under another license.' );
	xfacets_same( $intent, $wpdb->server->rows[ Intent::OPTION_NAME ], 'The claim context changed under another license.' );
	xf_co_set_license( 'license-key' );
	xfacets_same( 'disconnected', xf_co_coordinator( $wpdb )->check_claim_ownership()['state'], 'The restored authority could not settle the claim.' );

	// Accepted by the original authority, then the process died before its local commit.
	$wpdb = xf_co_disconnected();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', xf_co_ok( xf_co_assignment( 7, true ) ) ) );
	xf_co_crash_at( $wpdb, 'xfacets_installation_id', 1 );
	try {
		xf_co_coordinator( $wpdb )->claim( 2, 6 );
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	$wpdb->server->before_write = null;
	$before = $wpdb->server->rows;
	xf_co_set_license( 'different-subscription-key' );
	$GLOBALS['xf_co_requests'] = array();
	foreach ( array( 'retry' => static fn( $c ) => $c->retry(), 'claim' => static fn( $c ) => $c->claim( 3, 7 ), 'disconnect' => static fn( $c ) => $c->disconnect( 2, 7 ) ) as $label => $action ) {
		xfacets_error( $action( xf_co_coordinator( $wpdb ) ), 'xfacets_index_slot_authority_changed', 'An accepted claim was committed through ' . $label . ' under another license.' );
	}
	xfacets_same( $before, $wpdb->server->rows, 'The accepted claim was committed under another license.' );
	xfacets_same( array(), xf_co_paths(), 'A request left while the commit was blocked.' );
	xf_co_set_license( 'license-key', 'renewed-secret' );
	xfacets_same( array( 'state' => 'assigned', 'slot' => 2 ), xf_co_coordinator( $wpdb )->retry(), 'The restored authority could not finish the commit.' );

	// An answer for another cache server does not belong to the captured authority.
	$wpdb = xf_co_disconnected();
	$foreign = array_merge( xf_co_assignment( 7, true ), array( 'cache_server_id' => 999, 'product_index' => 'xfs-999-slot-2-products' ) );
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 6, 'unassigned' ) ), array( '/index-slots/claim', xf_co_ok( $foreign ) ) );
	xfacets_error( xf_co_coordinator( $wpdb )->claim( 2, 6 ), 'xfacets_index_slot_invalid_claim_response', 'An assignment from another cache server was accepted.' );
	xfacets_false( isset( $wpdb->server->rows[ Assignment::OPTION_NAME ] ), 'A foreign assignment was stored.' );
	xfacets_same( array( Intent::PHASE_SENDING, true ), array( xf_co_intent( $wpdb )->claim()['phase'], xf_co_intent( $wpdb )->may_have_sent_claim() ), 'The sent claim context was not kept.' );
};

$tests['c4_the_signer_refuses_a_request_for_another_authority_and_never_transmits_the_binding'] = static function (): void {
	$wpdb = xf_co_reset();
	$GLOBALS['xf_co_script'] = array( array( '/index-slots', xf_co_list( 5 ) ), array( '/index-slots/release', new WP_Error( 'http_request_failed', 'Synthetic lost reply' ) ) );
	xf_co_coordinator( $wpdb )->disconnect( 2, 5 );
	$captured = hash( 'sha256', $GLOBALS['xf_co_api_base'] . "\n" . 'license-key' ); // The documented fingerprint.
	// The settings change after the coordinator's own check passed (modelled by a stale answer).
	xf_co_set_license( 'different-subscription-key', 'different-secret' );
	$GLOBALS['xf_co_requests'] = array();
	$GLOBALS['xf_co_script']   = array( array( '/index-slots/release', xf_co_release( 'not_assigned', 6 ) ) );
	$raced = xf_co_coordinator( $wpdb, array( 'api' => new XFacets_Index_Slot_API_Client(), 'authority' => static fn() => $captured ) );
	xfacets_error( $raced->retry(), 'xfacets_api_authority_changed', 'The signer signed a bound request with another license.' );
	xfacets_same( array(), xf_co_paths(), 'A request for another authority reached the transport.' );
	xfacets_same( Intent::STATE_PENDING, xf_co_intent( $wpdb )->state(), 'The refused request changed the pending release.' );

	xf_co_set_license( 'license-key', 'refreshed-secret' );
	$signed = xf_co_coordinator( $wpdb, array( 'api' => new XFacets_Index_Slot_API_Client() ) );
	xfacets_same( array( 'state' => 'disconnected' ), $signed->retry(), 'The signer refused a same-authority secret refresh.' );
	$request = end( $GLOBALS['xf_co_requests'] );
	xfacets_same( array( '/wp-json/xfacets/v1/index-slots/release', xf_co_release_body( 5 ), true, false ), array( $request['path'], $request['body'], $request['signed'], $request['leaked'] ), 'The signed release was not the exact six-key body, or the binding was transmitted.' );
};

$tests['c4_a_bound_request_is_signed_only_for_the_exact_origin_snapshot_it_is_sent_to'] = static function (): void {
	xf_co_reset();
	$origin   = 'https://cp.example/wp-json/xfacets/v1';
	$other    = 'https://other-cp.example/wp-json/xfacets/v1';
	$captured = hash( 'sha256', $origin . "\n" . 'license-key' ); // The documented fingerprint.
	$bound    = ( new XFacets_Index_Slot_API_Client() )->with_expected_authority( $captured );

	// QA repro (actual-signed-origin.php): the URL is built for another origin, a later evaluation
	// answers the captured one.
	$GLOBALS['xf_co_base_sequence'] = array( $other, $origin );
	$GLOBALS['xf_co_script']        = array( array( 'unused', xf_co_release( 'not_assigned', 6 ) ) );
	xfacets_error( $bound->release_slot( 2, 5, XF_CO_URL, XF_CO_OLD_ID ), 'xfacets_api_authority_changed', 'A bound request was signed for an origin other than the one it is sent to.' );
	xfacets_same( array(), xf_co_paths(), 'A bound request reached the transport for another origin.' );

	// The captured origin for the URL: exactly one evaluation, sent there, nothing else consulted.
	$GLOBALS['xf_co_base_sequence'] = array( $origin, $other );
	$GLOBALS['xf_co_base_reads']    = 0;
	$result = $bound->release_slot( 2, 5, XF_CO_URL, XF_CO_OLD_ID );
	xfacets_same( 'not_assigned', is_array( $result ) ? $result['outcome'] : $result, 'A bound request to its own origin was refused.' );
	$request = end( $GLOBALS['xf_co_requests'] );
	xfacets_same( array( 1, 'cp.example', xf_co_release_body( 5 ), true, false ), array( $GLOBALS['xf_co_base_reads'], $request['host'], $request['body'], $request['signed'], $request['leaked'] ), 'The bound request did not use one origin snapshot, the exact body and an untransmitted binding.' );

	// A stable origin with a refreshed secret, and an unbound default caller, both still send.
	$GLOBALS['xf_co_base_sequence'] = array();
	xf_co_set_license( 'license-key', 'refreshed-secret' );
	$GLOBALS['xf_co_script'] = array( array( 'unused', xf_co_release( 'not_assigned', 6 ) ), array( 'unused', xf_co_release( 'not_assigned', 6 ) ) );
	$GLOBALS['xf_co_requests'] = array();
	xfacets_true( is_array( $bound->release_slot( 2, 5, XF_CO_URL, XF_CO_OLD_ID ) ), 'A stable origin with a refreshed secret was refused.' );
	xfacets_true( is_array( ( new XFacets_Index_Slot_API_Client() )->release_slot( 2, 5, XF_CO_URL, XF_CO_OLD_ID ) ), 'An unbound default caller was refused.' );
	xfacets_same( array( 'cp.example', 'cp.example' ), array_column( $GLOBALS['xf_co_requests'], 'host' ), 'The stable-origin requests were not sent.' );
};

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	xfacets_run( $tests, 'XFT-197 index-slot coordinator tests' );
}

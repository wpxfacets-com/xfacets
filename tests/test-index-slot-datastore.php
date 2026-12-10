<?php
/** XFT-197 index-slot barrier and fenced storage, on a MySQL-semantics wpdb double. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

/** A poisoned persistent object cache: whatever it holds, the barrier must not read it. */
$GLOBALS['xfacets_ds_cache']     = array();
$GLOBALS['xfacets_ds_cache_ops'] = array();

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_ds_cache'][ $name ] ?? $default; }
function wp_cache_delete( $key, $group = '' ) { $GLOBALS['xfacets_ds_cache_ops'][] = array( 'delete', $key ); unset( $GLOBALS['xfacets_ds_cache'][ $key ] ); return true; }
function wp_cache_get( $key, $group = '' ) { return $GLOBALS['xfacets_ds_cache'][ $key ] ?? false; }
function wp_cache_set( $key, $value, $group = '' ) { $GLOBALS['xfacets_ds_cache_ops'][] = array( 'set', $key ); $GLOBALS['xfacets_ds_cache'][ $key ] = $value; return true; }

require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Assignment as Assignment;

function xfacets_ds_assignment( int $revision = 5 ): array {
	return array(
		'schema_version' => 1, 'assignment_revision' => $revision, 'cache_server_id' => 516, 'slot' => 2, 'role' => 'secondary',
		'label' => 'Environment 2', 'product_index' => 'xfs-516-slot-2-products', 'analytics_index' => null, 'analytics_eligible' => false,
		'requires_full_sync' => false, 'index_mode' => 'language_partitions_v1', 'committed_manifest_revision' => 6,
	);
}

/** A fresh server with the assignment stored, and the global wpdb as one connection to it. */
function xfacets_ds_fixture(): XFacets_Test_Index_Slot_Wpdb {
	XFacets_Index_Slot_Datastore::reset_memo();
	$GLOBALS['xfacets_ds_cache']     = array();
	$GLOBALS['xfacets_ds_cache_ops'] = array();
	$wpdb = new XFacets_Test_Index_Slot_Wpdb();
	$wpdb->server->rows[ Assignment::OPTION_NAME ] = serialize( xfacets_ds_assignment() );
	$GLOBALS['wpdb'] = $wpdb;

	return $wpdb;
}

$tests = array();

$tests['the_barrier_reads_both_rows_and_any_intent_closes_managed_use'] = static function (): void {
	$wpdb = xfacets_ds_fixture();
	xfacets_same( xfacets_ds_assignment(), Assignment::current()->to_array(), 'An assigned site lost its exact assignment.' );
	xfacets_same( serialize( xfacets_ds_assignment() ), Assignment::current()->raw(), 'The stored bytes were not kept.' );

	$wpdb->server->rows['xfacets_index_slot_intent'] = 'any bytes, even corrupt';
	xfacets_same( null, Assignment::current(), 'An intent row (even corrupt) did not close managed use.' );
	unset( $wpdb->server->rows['xfacets_index_slot_intent'] );

	$wpdb->server->fail_reads = true;
	xfacets_same( null, Assignment::current(), 'A failed barrier read did not fail closed.' );
	$wpdb->server->fail_reads = false;

	$wpdb->server->rows[ Assignment::OPTION_NAME ] = 'not serialized';
	xfacets_same( null, Assignment::current(), 'A corrupt assignment was used.' );
	$GLOBALS['wpdb'] = null;
	xfacets_same( null, Assignment::current(), 'A missing database connection did not fail closed.' );
};

$tests['poisoned_positive_and_negative_option_caches_cannot_reopen_a_later_request'] = static function (): void {
	$wpdb = xfacets_ds_fixture();
	// A slow request filled the cache with "no intent" and the released assignment after the commit.
	$wpdb->server->rows['xfacets_index_slot_intent'] = 'disconnected';
	unset( $wpdb->server->rows[ Assignment::OPTION_NAME ] );
	$GLOBALS['xfacets_ds_cache']['notoptions']         = array( 'xfacets_index_slot_intent' => true );
	$GLOBALS['xfacets_ds_cache'][ Assignment::OPTION_NAME ] = xfacets_ds_assignment();
	for ( $request = 0; $request < 50; ++$request ) {
		XFacets_Index_Slot_Datastore::reset_memo();
		xfacets_same( null, Assignment::current(), 'A poisoned option cache reopened managed use in a later request.' );
	}
};

$tests['only_a_web_request_reuses_its_first_barrier_read'] = static function (): void {
	$wpdb  = xfacets_ds_fixture();
	$web   = new XFacets_Index_Slot_Datastore( $wpdb, static fn(): bool => true );
	$cli   = new XFacets_Index_Slot_Datastore( $wpdb, static fn(): bool => false );
	$first = $web->read_barrier();
	$wpdb->server->rows['xfacets_index_slot_intent'] = 'pending';
	xfacets_same( $first, $web->read_barrier(), 'An in-flight web request did not keep its memo (the explicit residual).' );
	xfacets_same( 'pending', $cli->read_barrier()['intent'], 'CLI/cron re-read was memoized.' );
	xfacets_same( 'pending', $web->read_barrier( true )['intent'], 'A fresh admission read used the memo.' );
	XFacets_Index_Slot_Datastore::reset_memo();
	xfacets_same( 'pending', $web->read_barrier()['intent'], 'The memo survived its reset.' );
	xfacets_false( XFacets_Index_Slot_Datastore::is_web_request(), 'A CLI process was treated as a web request.' );
};

$tests['fenced_writes_classify_every_outcome_and_compare_exact_bytes'] = static function (): void {
	$wpdb  = xfacets_ds_fixture();
	$store = new XFacets_Index_Slot_Datastore( $wpdb );
	$name  = 'xfacets_index_slot_intent';

	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_LOST_FENCE, $store->create( $name, 'v1' ), 'A write without the lock was not refused as a lost fence.' );
	xfacets_same( array(), array_values( array_filter( $GLOBALS['xfacets_ds_cache_ops'] ) ), 'A refused write invalidated caches.' );
	xfacets_true( $store->acquire_lock(), 'The free lock was not acquired.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, $store->create( $name, 'v1' ), 'A fenced create failed.' );
	xfacets_same( array( 'delete', $name ), $GLOBALS['xfacets_ds_cache_ops'][0], 'A committed write did not invalidate the cache.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_ALREADY, $store->create( $name, 'v1' ), 'An idempotent repeat was not recognized.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_CONFLICT, $store->create( $name, 'v2' ), 'A create over different bytes was not a conflict.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_CONFLICT, $store->replace_fenced( $name, 'V1', 'v2' ), 'A case-different expectation replaced the row (collation, not bytes).' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_CONFLICT, $store->replace_fenced( $name, 'v1 ', 'v2' ), 'A trailing-space expectation replaced the row (PAD SPACE).' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, $store->replace_fenced( $name, 'v1', 'v2' ), 'An exact replacement failed.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_ALREADY, $store->replace_fenced( $name, 'v1', 'v2' ), 'A completed phase was not recognized on retry.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_CONFLICT, $store->delete_fenced( $name, 'v1' ), 'A stale delete removed a newer value.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, $store->delete_fenced( $name, 'v2' ), 'An exact delete failed.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_ALREADY, $store->delete_fenced( $name, 'v2' ), 'A repeated delete was not idempotent.' );
	$wpdb->server->fail_statements = 1;
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_FAILED, $store->create( $name, 'v3' ), 'A server error was not a failure.' );
	$store->release_lock();
};

$tests['stored_raw_bytes_not_a_normalized_rebuild_govern_a_refresh'] = static function (): void {
	$wpdb      = xfacets_ds_fixture();
	$stored    = xfacets_ds_assignment();
	$retired   = serialize( array_diff_key( $stored, array( 'index_mode' => 1, 'committed_manifest_revision' => 1 ) ) );
	$wpdb->server->rows[ Assignment::OPTION_NAME ] = $retired;
	XFacets_Index_Slot_Datastore::reset_memo();
	xfacets_same( null, Assignment::current(), 'A retired ten-key row reopened managed use.' );
	xfacets_same( $retired, $wpdb->server->rows[ Assignment::OPTION_NAME ], 'Reading a retired row changed its stored bytes.' );
	$variants  = array(
		'numeric strings' => array_merge( $stored, array( 'assignment_revision' => '5', 'slot' => '2', 'cache_server_id' => '516' ) ),
		'reordered keys'  => array_reverse( $stored, true ),
	);
	foreach ( $variants as $label => $shape ) {
		$wpdb->server->rows[ Assignment::OPTION_NAME ] = serialize( $shape );
		XFacets_Index_Slot_Datastore::reset_memo();
		$read     = Assignment::current();
		$rebuilt  = Assignment::from_array( $shape );
		$next     = $read->with_revision( 9 );
		xfacets_error( Assignment::replace( $rebuilt, $next ), 'xfacets_index_slot_assignment_changed', 'A refresh built from a normalized rebuild replaced the ' . $label . ' row.' );
		$replaced = Assignment::replace( $read, $next );
		xfacets_same( 9, $replaced->revision(), 'A refresh from the exact stored ' . $label . ' bytes failed.' );
		xfacets_same( $next->serialized(), $wpdb->server->rows[ Assignment::OPTION_NAME ], 'The refreshed bytes are not the canonical value.' );
	}
};

$tests['a_refresh_writer_can_never_create_or_overwrite_a_newer_assignment'] = static function (): void {
	$wpdb = xfacets_ds_fixture();
	$read = Assignment::current();
	unset( $wpdb->server->rows[ Assignment::OPTION_NAME ] ); // Released meanwhile.
	xfacets_error( Assignment::replace( $read, $read->with_revision( 7 ) ), 'xfacets_index_slot_assignment_changed', 'A late refresh recreated a released assignment.' );
	xfacets_same( false, isset( $wpdb->server->rows[ Assignment::OPTION_NAME ] ), 'A refresh writer created a row.' );
	$wpdb->server->rows[ Assignment::OPTION_NAME ] = serialize( xfacets_ds_assignment( 11 ) ); // A newer claim.
	xfacets_error( Assignment::replace( $read, $read->with_revision( 7 ) ), 'xfacets_index_slot_assignment_changed', 'A late refresh overwrote a newer claim.' );
	xfacets_same( serialize( xfacets_ds_assignment( 11 ) ), $wpdb->server->rows[ Assignment::OPTION_NAME ], 'The newer claim changed.' );
};

$tests['a_statement_replayed_after_reconnect_cannot_act_without_the_lock'] = static function (): void {
	$wpdb   = xfacets_ds_fixture();
	$server = $wpdb->server;
	$actor  = new XFacets_Index_Slot_Datastore( $wpdb );
	xfacets_true( $actor->acquire_lock(), 'Actor A could not take the lock.' );
	xfacets_true( $actor->owns_lock(), 'Actor A does not own its lock.' );
	unset( $server->rows[ Assignment::OPTION_NAME ] );
	// A's connection dies mid-action; B takes the lock and finishes a newer operation.
	$server->kill( $wpdb->connection );
	$other = new XFacets_Test_Index_Slot_Wpdb( $server );
	$b     = new XFacets_Index_Slot_Datastore( $other );
	xfacets_true( $b->acquire_lock(), 'The lock of a dead connection was not released by the server.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, $b->create( 'xfacets_index_slot_intent', 'op2' ), 'Actor B could not write under its lock.' );
	// A resumes: wpdb reconnects and replays its INSERT on a new connection.
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_LOST_FENCE, $actor->create( Assignment::OPTION_NAME, 'stale op1 assignment' ), 'A replayed statement acted without the lock.' );
	xfacets_same( 1, $wpdb->replays, 'The reconnect-and-replay path was not exercised.' );
	xfacets_same( false, isset( $server->rows[ Assignment::OPTION_NAME ] ), 'A stale actor resurrected an assignment (ABA).' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_LOST_FENCE, $actor->replace_fenced( 'xfacets_index_slot_intent', 'op2', 'stale' ), 'A stale actor replaced a newer intent.' );
	xfacets_same( 'op2', $server->rows['xfacets_index_slot_intent'], 'The newer operation changed.' );
	xfacets_false( $actor->acquire_lock(), 'A live holder\'s lock was taken over (no TTL takeover).' );
};

$tests['a_lost_fence_is_reported_even_when_a_newer_actor_already_stored_the_same_bytes'] = static function (): void {
	$wpdb = xfacets_ds_fixture();
	$raw  = serialize( xfacets_ds_assignment() );
	$next = serialize( xfacets_ds_assignment( 6 ) );
	$mine = new XFacets_Index_Slot_Datastore( $wpdb );
	xfacets_true( $mine->acquire_lock(), 'The first actor could not take the lock.' );
	$newer = null;
	$wpdb->server->before_write = static function ( string $q, array $a, int $connection ) use ( $wpdb, &$newer ): void {
		$wpdb->server->before_write = null;
		// This actor's connection dies; a newer actor takes the lock and writes the very same bytes.
		$wpdb->server->kill( $connection );
		$store = new XFacets_Index_Slot_Datastore( new XFacets_Test_Index_Slot_Wpdb( $wpdb->server ) );
		$store->acquire_lock();
		$newer = $store->replace_fenced( $a[1], $a[2], $a[0] );
	};
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_LOST_FENCE, $mine->replace_fenced( Assignment::OPTION_NAME, $raw, $next ), 'A replayed zero-row write that found its own target bytes was accepted as success.' );
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, $newer, 'The newer actor did not commit.' );
	xfacets_same( 1, $wpdb->replays, 'The reconnect-and-replay path was not exercised.' );

	// The statement commits, then the connection dies before its verification read.
	$wpdb = xfacets_ds_fixture();
	$mine = new XFacets_Index_Slot_Datastore( $wpdb );
	$mine->acquire_lock();
	$wpdb->server->after_write = static function ( string $q, array $a, int $connection ) use ( $wpdb ): void {
		$wpdb->server->after_write = null;
		$wpdb->server->kill( $connection );
	};
	xfacets_same( XFacets_Index_Slot_Datastore::RESULT_LOST_FENCE, $mine->replace_fenced( Assignment::OPTION_NAME, $raw, $next ), 'A write verified on a reconnected connection was accepted as a usable success.' );
	xfacets_same( $next, $wpdb->server->rows[ Assignment::OPTION_NAME ], 'The committed bytes were not kept for the next actor to resume from.' );

	foreach ( array( 'create' => static fn( $s ) => $s->create( 'xfacets_ds_probe', 'x' ), 'delete' => static fn( $s ) => $s->delete_fenced( 'xfacets_ds_absent', 'x' ), 'delete by name' => static fn( $s ) => $s->delete_by_name_fenced( 'xfacets_ds_absent' ) ) as $label => $write ) {
		if ( 'create' === $label ) {
			$wpdb->server->rows['xfacets_ds_probe'] = 'x';
		}
		xfacets_same( XFacets_Index_Slot_Datastore::RESULT_LOST_FENCE, $write( $mine ), 'A fenced ' . $label . ' without the lock reported an idempotent success.' );
	}
};

xfacets_run( $tests, 'XFT-197 index-slot datastore tests' );

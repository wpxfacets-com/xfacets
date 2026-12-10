<?php
/**
 * XFT-197: a product sync is admitted under the environment lock, and an admission that lost
 * that lock (a killed or reconnected database connection during the quota call) stops before it
 * cancels, clears, overwrites or prepares anything that now belongs to a newer actor.
 *
 * The real engine, sync state, API client and datastore run unmodified over the calling file's
 * option store and the MySQL-semantics wpdb double in bridge mode. No WordPress, database,
 * network or gateway is involved.
 *
 * Run with: php tests/test-sync-admission-fence.php
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

$GLOBALS['xfacets_test_options'] = array();
$GLOBALS['xf_sa_writes']         = array();

function add_action( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}
function add_filter( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }
function __( $text, $domain = null ) { return $text; }
function number_format_i18n( $number, $decimals = 0 ) { return (string) $number; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_date( $format, $timestamp = null ) { return gmdate( $format, $timestamp ?: time() ); }
function maybe_unserialize( $value ) {
	if ( ! is_string( $value ) ) {
		return $value;
	}
	$data = @unserialize( $value, array( 'allowed_classes' => false ) );

	return false === $data && 'b:0;' !== $value ? $value : $data;
}
function absint( $value ) { return abs( (int) $value ); }
function wc_string_to_bool( $value ) { return is_bool( $value ) ? $value : ( 'yes' === $value || 1 === $value || 'true' === $value || '1' === $value ); }
function home_url( $path = '' ) { return 'https://shop.example/'; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code']; }
function wp_remote_retrieve_body( $response ) { return $response['body']; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['xfacets_test_options'] ) ? $GLOBALS['xfacets_test_options'][ $name ] : $default;
}

/** Every option write is recorded with whether a newer actor held the environment lock then. */
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['xfacets_test_options'][ $name ] = $value;
	$GLOBALS['xf_sa_writes'][]                = array( $name, isset( $GLOBALS['xf_sa_newer'] ) && $GLOBALS['xf_sa_newer']->owns_lock() );

	return true;
}

function add_option( $name, $value, $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $name, $GLOBALS['xfacets_test_options'] ) ) {
		return false;
	}

	return update_option( $name, $value );
}

function delete_option( $name ) {
	if ( ! array_key_exists( $name, $GLOBALS['xfacets_test_options'] ) ) {
		return false;
	}
	unset( $GLOBALS['xfacets_test_options'][ $name ] );
	$GLOBALS['xf_sa_writes'][] = array( $name, isset( $GLOBALS['xf_sa_newer'] ) && $GLOBALS['xf_sa_newer']->owns_lock() );

	return true;
}

function wp_parse_args( $args, $defaults = array() ) {
	return array_merge( $defaults, (array) $args );
}

function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	$out = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, (array) $atts ) ? $atts[ $name ] : $default;
	}

	return $out;
}

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

/** The entitlement lookup is a remote call in production; here it is a constant. */
class XFacets_Control_Plane_Client {
	public static function get_max_indexed_products( $refresh = false ) { return 0; }
}

class XFacets_Test_Indexable {
	public function get_items_to_sync( $args = null ) { return array( 'items' => array(), 'total' => 10000 ); }
	public function generate_mapping() {
		return array(
			'settings' => array( 'analysis' => array( 'analyzer' => array( 'default' => array() ) ) ),
			'mappings' => array( '_meta' => array( 'mapping_version' => 'test' ), 'properties' => array() ),
		);
	}
}

/** Records the gateway operations a start may perform. */
class XFacets_Test_Product_Transport {
	public $prepare_calls      = 0;
	public $cancelled_sessions = array();
	/** @var callable|null Answers the preparation; true when unset. */
	public $on_prepare = null;
	public function uses_gateway() { return true; }
	public function prepare_full_sync( $indexable ) { ++$this->prepare_calls; return $this->on_prepare ? ( $this->on_prepare )() : array( 'index_mode' => 'language_partitions_v1', 'manifest_revision' => 7, 'gateway_session_id' => str_repeat( 'b', 32 ), 'language_manifest' => $GLOBALS['xf_sa_manifest'] ); }
	public function cancel_full_sync( $session_id ) { $this->cancelled_sessions[] = $session_id; return true; }
	public function extract_index_errors( $result ) { return array(); }
}

$GLOBALS['xfacets_test_indexable'] = new XFacets_Test_Indexable();
function xfacets_factory_create_indexable( $type ) { return $GLOBALS['xfacets_test_indexable']; }
function xfacets() { return (object) array( 'product_transport' => $GLOBALS['xf_sa_transport'] ); }

/** Language catalogue seams of a partitioned session; each test scripts the product IDs. */
function xfacets_get_catalog_language_adapter() { return new stdClass(); }

/**
 * The complete catalogue manifest a product start sums before it reserves quota. The fixture's
 * catalogue is the same 10000 products the indexable reports, all in English; a test may script
 * another answer, including an error.
 */
function xfacets_get_catalog_language_manifest( $eligible_product_ids = null ) {
	return $GLOBALS['xf_sa_manifest'];
}
function xfacets_get_catalog_language_product_ids( $language, $adapter ) {
	if ( is_callable( $GLOBALS['xf_sa_ids'] ?? null ) ) { return ( $GLOBALS['xf_sa_ids'] )( $language ); }
	foreach ( $GLOBALS['xf_sa_manifest'] as $entry ) {
		if ( $entry['language'] === $language ) { return $entry['eligible_products'] > 0 ? range( 1, $entry['eligible_products'] ) : array(); }
	}
	return array();
}

require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-sync-batch-result.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-sync-state.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-index-slot-api-client.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Assignment as Assignment;

const XF_SA_PREVIOUS = array( 'indexable' => 'product', 'running' => false, 'done' => true, 'offset' => 77, 'owner' => 'cli:1', 'index_mode' => 'language_partitions_v1', 'gateway_session_id' => 'previous-session' );

function xf_sa_quota(): array {
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'schema_version' => 1, 'quota_revision' => 0, 'assignment_revision' => 5, 'slot' => 2, 'operation' => 'full_sync', 'limited' => false, 'total_limit' => 0, 'used_total' => null, 'slot_used' => null, 'other_slots_committed' => null, 'slot_capacity' => 0, 'available_additions' => null, 'over_limit' => false, 'lease_expires_gmt' => '' ) ) );
}

/**
 * An assigned site with a finished previous session and a held batch lock. `$lose_lock` makes the
 * quota call outlive the environment lock: this connection dies, a newer actor takes the lock,
 * installs a disconnect intent and removes the assignment.
 *
 * @return array{0:XFacets_Indexer_Controller,1:XFacets_Test_Index_Slot_Wpdb}
 */
function xf_sa_fixture( bool $lose_lock ): array {
	XFacets_Index_Slot_Datastore::reset_memo();
	unset( $GLOBALS['xf_sa_newer'] );
	$GLOBALS['xf_sa_writes']         = array();
	$GLOBALS['xf_sa_transport']      = new XFacets_Test_Product_Transport();
	$GLOBALS['xf_sa_ids'] = null;
	$GLOBALS['xf_sa_manifest']       = array( array( 'language' => 'en', 'locale' => 'en_US', 'eligible_products' => 10000, 'analyzer_profile' => 'en', 'analyzer_resolution' => 'derived' ) );
	$GLOBALS['xf_sa_quota_requests'] = array();
	$GLOBALS['xfacets_test_options'] = array(
		'xfacets_installation_id'      => 'synthetic-sync-identity',
		Assignment::OPTION_NAME        => array( 'schema_version' => 1, 'assignment_revision' => 5, 'cache_server_id' => 516, 'slot' => 2, 'role' => 'secondary', 'label' => 'Environment 2', 'product_index' => 'xfs-516-slot-2-products', 'analytics_index' => null, 'analytics_eligible' => false, 'requires_full_sync' => false, 'index_mode' => 'language_partitions_v1', 'committed_manifest_revision' => 6 ),
		'xfacets_sync'                 => XF_SA_PREVIOUS,
		XFacets_Indexer_Controller::LOCK_OPTION => array( 'owner' => 'cli:1', 'time' => time() ),
	);
	$wpdb            = new XFacets_Test_Index_Slot_Wpdb( null, true );
	$GLOBALS['wpdb'] = $wpdb;
	$api = new XFacets_Index_Slot_API_Client(
		static function ( $path, $args = array() ) use ( $wpdb, $lose_lock ) {
			$GLOBALS['xf_sa_quota_requests'][] = json_decode( (string) ( $args['body'] ?? '' ), true );
			if ( $lose_lock ) {
				$wpdb->server->kill( $wpdb->connection );
				$newer = new XFacets_Index_Slot_Datastore( new XFacets_Test_Index_Slot_Wpdb( $wpdb->server ) );
				if ( ! $newer->acquire_lock() ) {
					throw new RuntimeException( 'The newer actor could not take the lock.' );
				}
				$GLOBALS['xf_sa_newer'] = $newer;
				$GLOBALS['xfacets_test_options']['xfacets_index_slot_intent'] = serialize( array( 'state' => 'disconnected' ) );
				unset( $GLOBALS['xfacets_test_options'][ Assignment::OPTION_NAME ] );
				$GLOBALS['xf_sa_writes'] = array();
			}

			return xf_sa_quota();
		}
	);

	return array( new XFacets_Indexer_Controller( $api, $GLOBALS['xf_sa_transport'] ), $wpdb );
}

/** A partitioned preparation answer: no eligible English product, so the cursor first moves to French. */
function xf_sa_partitioned(): array {
	return array( 'index_mode' => 'language_partitions_v1', 'manifest_revision' => 7, 'gateway_session_id' => 'admitted-session', 'language_manifest' => array( array( 'language' => 'en', 'eligible_products' => 0 ), array( 'language' => 'fr', 'eligible_products' => 1 ) ) );
}

/**
 * This start's connection dies while a slow call is in flight; a successor takes the environment
 * lock and stores its own running session under it.
 */
function xf_sa_successor( XFacets_Test_Index_Slot_Wpdb $wpdb ): array {
	$wpdb->server->kill( $wpdb->connection );
	$newer = new XFacets_Index_Slot_Datastore( new XFacets_Test_Index_Slot_Wpdb( $wpdb->server ) );
	if ( ! $newer->acquire_lock() ) {
		throw new RuntimeException( 'The successor could not take the lock.' );
	}
	$GLOBALS['xf_sa_newer'] = $newer;
	$session = array( 'indexable' => 'product', 'running' => true, 'done' => false, 'owner' => 'cli:successor', 'offset' => 99, 'index_mode' => 'language_partitions_v1', 'gateway_session_id' => 'successor-session', 'totals' => array( 'total' => 10000, 'errors' => array() ) );
	$status  = $newer->replace_fenced( 'xfacets_sync', (string) $newer->read( 'xfacets_sync' )['value'], serialize( $session ) );
	if ( XFacets_Index_Slot_Datastore::RESULT_COMMITTED !== $status ) {
		throw new RuntimeException( 'The successor could not store its session: ' . $status );
	}
	$GLOBALS['xf_sa_writes'] = array();

	return $session;
}

/** The successor's exact session survives, it still holds the lock, and the stale start wrote nothing. */
function xf_sa_assert_successor_kept( $result, array $successor, string $where ): void {
	xfacets_same( $successor, $GLOBALS['xfacets_test_options']['xfacets_sync'], 'The successor\'s running session was changed ' . $where . '.' );
	xfacets_same( array(), $GLOBALS['xf_sa_writes'], 'A start that lost its lock ' . $where . ' wrote options the successor owns.' );
	xfacets_same( array(), $GLOBALS['xf_sa_transport']->cancelled_sessions, 'A start that lost its lock ' . $where . ' cancelled a gateway session.' );
	xfacets_true( $GLOBALS['xf_sa_newer']->owns_lock(), 'The successor lost its lock ' . $where . '.' );
	xfacets_same( 'xfacets_index_slot_fence_lost', is_wp_error( $result ) ? $result->get_error_code() : $result, 'A start that lost its lock ' . $where . ' did not stop with fence_lost.' );
}

$tests = array();

$tests['an_admission_that_lost_the_lock_during_the_quota_call_writes_and_prepares_nothing'] = static function (): void {
	// Root repro (sync-lock-loss.php): previously the stale start wrote a running session and prepared.
	list( $engine, $wpdb ) = xf_sa_fixture( true );
	$lock_before           = $GLOBALS['xfacets_test_options'][ XFacets_Indexer_Controller::LOCK_OPTION ];
	xfacets_same( 'xfacets_index_slot_fence_lost', is_wp_error( $result = $engine->start_sync( 'product' ) ) ? $result->get_error_code() : $result, 'A start that lost the environment lock continued.' );
	xfacets_same( array(), $GLOBALS['xf_sa_writes'], 'A stale start wrote options a newer actor owns.' );
	xfacets_same( XF_SA_PREVIOUS, $GLOBALS['xfacets_test_options']['xfacets_sync'], 'A stale start cleared or overwrote the sync log.' );
	xfacets_same( $lock_before, $GLOBALS['xfacets_test_options'][ XFacets_Indexer_Controller::LOCK_OPTION ], 'A stale start dropped the batch lock.' );
	xfacets_same( 0, $GLOBALS['xf_sa_transport']->prepare_calls, 'A stale start prepared the managed index.' );
	xfacets_true( $GLOBALS['xf_sa_newer']->owns_lock(), 'The newer actor lost its lock.' );
	xfacets_same( 1, $wpdb->replays, 'The reconnect-and-replay path was not exercised.' );
};

$tests['a_forced_takeover_that_lost_the_lock_cancels_no_gateway_session'] = static function (): void {
	list( $engine ) = xf_sa_fixture( true );
	$result = $engine->start_sync( 'product', array( 'force' => true ) );
	xfacets_same( 'xfacets_index_slot_fence_lost', is_wp_error( $result ) ? $result->get_error_code() : $result, 'A forced stale start continued.' );
	xfacets_same( array(), $GLOBALS['xf_sa_transport']->cancelled_sessions, 'A stale forced start cancelled a gateway session.' );
	xfacets_same( array(), $GLOBALS['xf_sa_writes'], 'A stale forced start wrote options.' );
};

$tests['an_admission_holding_the_lock_persists_the_running_session_under_it_and_releases_it'] = static function (): void {
	list( $engine, $wpdb ) = xf_sa_fixture( false );
	xfacets_same( true, $engine->start_sync( 'product', array( 'driver' => 'cli', 'owner' => 'cli:4242' ) ), 'An admitted start failed.' );
	$session = $engine->get_sync_log( true );
	xfacets_same( array( true, 0, 'cli:4242', 10000 ), array( $session['running'], $session['offset'], $session['owner'], $session['totals']['total'] ), 'The fresh running session was not stored.' );
	xfacets_same( 1, $GLOBALS['xf_sa_transport']->prepare_calls, 'The admitted start did not prepare exactly once.' );
	xfacets_false( isset( $GLOBALS['xfacets_test_options'][ XFacets_Indexer_Controller::LOCK_OPTION ] ), 'The previous batch lock was not released after the fenced start.' );
	xfacets_same( array(), $wpdb->server->locks, 'The environment lock was not released.' );
	$fenced = array_filter( $wpdb->server->log, static fn( $s ) => in_array( $s[0], array( XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED, XFacets_Index_Slot_Datastore::SQL_CREATE ), true ) && in_array( 'xfacets_sync', $s[1], true ) );
	// The current preparation also persists its manifest/session and the selected language.
	xfacets_same( 4, count( $fenced ), 'The running session, manifest, current language and totals were not all written under the fence.' );
};

$tests['a_failed_preparation_that_outlived_the_lock_does_not_stop_the_successor'] = static function (): void {
	// Root repro (prepare-loss-abort.php): the stale start's abort stopped the successor's session.
	list( $engine, $wpdb ) = xf_sa_fixture( false );
	$successor = null;
	$GLOBALS['xf_sa_transport']->on_prepare = static function () use ( $wpdb, &$successor ) {
		$successor = xf_sa_successor( $wpdb );
		return new WP_Error( 'xfacets_gateway_request_failed', 'Synthetic failed preparation reply' );
	};
	xf_sa_assert_successor_kept( $engine->start_sync( 'product' ), $successor, 'during a failed preparation' );
};

$tests['a_retired_preparation_after_lock_loss_preserves_the_successor'] = static function (): void {
	list( $engine, $wpdb ) = xf_sa_fixture( false );
	$successor = null;
	$GLOBALS['xf_sa_transport']->on_prepare = static function () use ( $wpdb, &$successor ) {
		$successor = xf_sa_successor( $wpdb );
		return array( 'index_mode' => 'legacy_v1' );
	};
	xf_sa_assert_successor_kept( $engine->start_sync( 'product' ), $successor, 'during a retired preparation' );
};

$tests['a_failed_preparation_still_records_the_stop_while_the_lock_is_held'] = static function (): void {
	list( $engine ) = xf_sa_fixture( false );
	$GLOBALS['xf_sa_transport']->on_prepare = static fn() => new WP_Error( 'xfacets_gateway_request_failed', 'Synthetic failed preparation reply' );
	xfacets_same( 'xfacets_gateway_request_failed', $engine->start_sync( 'product' )->get_error_code(), 'The preparation error was not returned.' );
	$session = $engine->get_sync_log( true );
	xfacets_same( array( false, true ), array( $session['running'], $session['done'] ), 'The failed preparation did not stop the session it owns.' );
	xfacets_contains( '[xfacets_gateway_request_failed]', implode( ' ', $session['totals']['errors'] ), 'The stop reason was not recorded.' );
};

$tests['a_partition_preparation_that_outlived_the_lock_writes_no_partition_state'] = static function (): void {
	list( $engine, $wpdb ) = xf_sa_fixture( false );
	$successor = null;
	$GLOBALS['xf_sa_ids'] = static function () { throw new RuntimeException( 'The stale start queried the catalogue.' ); };
	$GLOBALS['xf_sa_transport']->on_prepare = static function () use ( $wpdb, &$successor ) {
		$successor = xf_sa_successor( $wpdb );
		return xf_sa_partitioned();
	};
	xf_sa_assert_successor_kept( $engine->start_sync( 'product' ), $successor, 'during a partition preparation' );
};

foreach ( array(
	'catalogue error' => static fn() => new WP_Error( 'xfacets_language_catalogue_failed', 'Synthetic catalogue failure' ),
	'cursor advance'  => static fn() => array(),
	'corpus change'   => static fn() => array( 1, 2, 3, 4 ),
) as $xf_sa_label => $xf_sa_answer ) {
	$tests[ 'a_' . str_replace( ' ', '_', $xf_sa_label ) . '_after_a_lost_lock_leaves_the_successor_alone' ] = static function () use ( $xf_sa_label, $xf_sa_answer ): void {
		$label  = $xf_sa_label;
		$answer = $xf_sa_answer;
		list( $engine, $wpdb ) = xf_sa_fixture( false );
		$GLOBALS['xf_sa_transport']->on_prepare = static fn() => xf_sa_partitioned();
		$successor = null;
		$GLOBALS['xf_sa_ids'] = static function () use ( $wpdb, &$successor, $answer ) {
			if ( null === $successor ) {
				$successor = xf_sa_successor( $wpdb );
			}
			return $answer();
		};
		xf_sa_assert_successor_kept( $engine->start_sync( 'product' ), $successor, 'at a ' . $label );
	};
}

$tests['a_partitioned_start_that_keeps_its_lock_stops_or_completes_under_the_fence'] = static function (): void {
	// With the lock held, a catalogue error still cancels the admitted session and records the stop.
	list( $engine ) = xf_sa_fixture( false );
	$GLOBALS['xf_sa_transport']->on_prepare = static fn() => xf_sa_partitioned();
	$GLOBALS['xf_sa_ids'] = static fn() => new WP_Error( 'xfacets_language_catalogue_failed', 'Synthetic catalogue failure' );
	xfacets_same( 'xfacets_language_catalogue_failed', $engine->start_sync( 'product' )->get_error_code(), 'The catalogue error was not returned.' );
	xfacets_same( array( 'admitted-session' ), $GLOBALS['xf_sa_transport']->cancelled_sessions, 'The admitted gateway session was not cancelled.' );
	xfacets_same( false, $engine->get_sync_log( true )['running'], 'The admitted session was not stopped.' );

	// And a partitioned start that keeps its lock stores the cursor and totals under the fence.
	list( $engine ) = xf_sa_fixture( false );
	$GLOBALS['xf_sa_transport']->on_prepare = static fn() => xf_sa_partitioned();
	$GLOBALS['xf_sa_ids'] = static fn( $language ) => 'en' === $language ? array() : array( 7 );
	xfacets_same( true, $engine->start_sync( 'product' ), 'A partitioned start that kept its lock failed.' );
	$session = $engine->get_sync_log( true );
	xfacets_same( array( true, 1, 'fr', 'admitted-session', 1 ), array( $session['running'], $session['language_cursor'], $session['current_language'], $session['gateway_session_id'], $session['totals']['total'] ), 'The partitioned session was not stored.' );
};

$tests['a_catalogue_manifest_error_stops_before_quota_cancellation_preparation_and_writes'] = static function (): void {
	list( $engine, $wpdb ) = xf_sa_fixture( false );
	$GLOBALS['xf_sa_manifest'] = new WP_Error( 'xfacets_missing_product_language', 'Eligible product 7 has no catalogue language.' );
	$result = $engine->start_sync( 'product', array( 'force' => true ) );
	xfacets_same( 'xfacets_missing_product_language', is_wp_error( $result ) ? $result->get_error_code() : $result, 'The catalogue error was not returned.' );
	xfacets_same( array(), $GLOBALS['xf_sa_quota_requests'], 'Quota was reserved for a catalogue that could not be attributed.' );
	xfacets_same( array(), $GLOBALS['xf_sa_transport']->cancelled_sessions, 'A forced start cancelled the previous gateway session before its catalogue was known.' );
	xfacets_same( 0, $GLOBALS['xf_sa_transport']->prepare_calls, 'A start with an unattributable catalogue prepared the managed index.' );
	xfacets_same( array(), $GLOBALS['xf_sa_writes'], 'A start with an unattributable catalogue wrote options.' );
	xfacets_same( XF_SA_PREVIOUS, $GLOBALS['xfacets_test_options']['xfacets_sync'], 'A start with an unattributable catalogue changed the sync log.' );
	xfacets_same( array(), $wpdb->server->locks, 'The environment lock was not released.' );
};

$tests['the_full_sync_quota_reserves_every_catalogue_language'] = static function (): void {
	list( $engine ) = xf_sa_fixture( false );
	$GLOBALS['xf_sa_manifest'] = array(
		array( 'language' => 'de', 'locale' => 'de_DE', 'eligible_products' => 6000, 'analyzer_profile' => 'de', 'analyzer_resolution' => 'derived' ),
		array( 'language' => 'en', 'locale' => 'en_US', 'eligible_products' => 4000, 'analyzer_profile' => 'en', 'analyzer_resolution' => 'derived' ),
	);
	xfacets_same( true, $engine->start_sync( 'product' ), 'A multilingual start failed.' );
	xfacets_same( array( array( 'full_sync', 10000 ) ), array_map( static fn( $body ) => array( $body['operation'], $body['desired_products'] ), $GLOBALS['xf_sa_quota_requests'] ), 'The full sync did not reserve the whole multilingual catalogue exactly once.' );
};

xfacets_run( $tests, 'XFT-197 sync admission fence tests' );

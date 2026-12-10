<?php
/**
 * Guards session ownership and the batch lock.
 *
 * A reindex session used to be a boolean plus an offset, with the batch lock living inside the
 * AJAX controller. Only that one driver honoured it, and `ajax_start_sync_items()` deleted the
 * lock unconditionally before starting — so a second tab, or a shell once the CLI driver lands,
 * would call `put_mapping()` and delete the index out from under a running reindex. Both writers
 * then advanced the same session at different offsets, and the result looked healthy.
 *
 * The lock now lives in the engine, and a session records who owns it and when it was last heard
 * from. These checks pin that.
 *
 * The engine is exercised unmodified: its collaborators are stubbed rather than its own methods
 * overridden, so nothing here depends on production visibility being relaxed for tests.
 *
 * Run with: php tests/test-sync-session-ownership.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	/* ------------------------------------------------------------- WP stand-ins */

	$GLOBALS['xfacets_test_options'] = array();

	function add_action( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}
	function add_filter( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}
	function apply_filters( $hook, $value, ...$args ) { return $value; }
	function __( $text, $domain = null ) { return $text; }
	function number_format_i18n( $number, $decimals = 0 ) { return (string) $number; }
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
	function wp_date( $format, $timestamp = null ) { return gmdate( $format, $timestamp ?: time() ); }
	function maybe_unserialize( $value ) { return $value; }
	function absint( $value ) { return abs( (int) $value ); }
	function xfacets_get_catalog_language_adapter() { return 'site'; }
	function xfacets_get_catalog_language_product_ids( $language, $adapter ) { return array(); }
	function wc_string_to_bool( $value ) { return is_bool( $value ) ? $value : ( 'yes' === $value || 1 === $value || 'true' === $value || '1' === $value ); }

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['xfacets_test_options'] )
			? $GLOBALS['xfacets_test_options'][ $name ]
			: $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	/** Atomic insert: fails when the row already exists. This is what makes the lock a lock. */
	function add_option( $name, $value, $deprecated = '', $autoload = null ) {
		if ( array_key_exists( $name, $GLOBALS['xfacets_test_options'] ) ) {
			return false;
		}
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	function delete_option( $name ) {
		if ( ! array_key_exists( $name, $GLOBALS['xfacets_test_options'] ) ) {
			return false;
		}
		unset( $GLOBALS['xfacets_test_options'][ $name ] );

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

	class WP_Error {
		public $code;
		public $message;
		public $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}

	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

	/** `get_sync_log( true )` reads the option table directly to dodge a stale object cache. */
	class XFacets_Test_Wpdb {
		public $options = 'wp_options';

		public function get_col( $query ) {
			return array_key_exists( 'xfacets_sync', $GLOBALS['xfacets_test_options'] )
				? array( $GLOBALS['xfacets_test_options']['xfacets_sync'] )
				: array();
		}
	}

	$GLOBALS['wpdb'] = new XFacets_Test_Wpdb();

	/** The entitlement lookup is a remote call in production; here it is a constant. */
	class XFacets_Control_Plane_Client {
		public static function get_max_indexed_products( $refresh = false ) { return 0; }
	}

	/** Retains former direct methods only to prove the gateway-owned engine never invokes them. */
	class XFacets_Test_Indexable {
		public $put_mapping_calls  = 0;
		public $delete_index_calls = 0;

		public function get_items_to_sync( $args = null ) {
			return array( 'items' => array(), 'total' => 10000 );
		}

		public function delete_index() { $this->delete_index_calls++; return true; }

		/**
		 * The engine builds and validates the mapping before it deletes anything, so a stand-in
		 * indexable has to offer that step too. The shape only needs to satisfy the engine's
		 * structural checks; `test-indexer-mapping-order.php` owns the ordering assertions.
		 */
		public function generate_mapping() {
			return array(
				'settings' => array( 'analysis' => array( 'analyzer' => array( 'default' => array() ) ) ),
				'mappings' => array(
					'_meta'      => array( 'mapping_version' => 'test' ),
					'properties' => array(),
				),
			);
		}

		public function put_mapping( $mapping = null ) { $this->put_mapping_calls++; return true; }
	}

	/** Records the one semantic preparation operation owned by the managed gateway. */
	class XFacets_Test_Product_Transport {
		public $prepare_calls = 0;
		public $cancelled_sessions = array();
		public function uses_gateway() { return true; }
		public function prepare_full_sync( $indexable ) { ++$this->prepare_calls; return array( 'index_mode' => 'language_partitions_v1', 'manifest_revision' => 4, 'gateway_session_id' => str_repeat( 'b', 32 ), 'language_manifest' => array( array( 'language' => 'en', 'eligible_products' => 0 ) ) ); }
		public function complete_full_sync( $context ) { return true; }
		public function cancel_full_sync( $session_id ) { $this->cancelled_sessions[] = $session_id; return true; }
		public function extract_index_errors( $result ) { return array(); }
	}

	$GLOBALS['xfacets_test_indexable'] = new XFacets_Test_Indexable();
	$GLOBALS['xfacets_test_transport'] = new XFacets_Test_Product_Transport();
	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => $GLOBALS['xfacets_test_transport'] );

	function xfacets_factory_create_indexable( $type ) {
		return $GLOBALS['xfacets_test_indexable'];
	}

	function xfacets() { return $GLOBALS['xfacets_test_app']; }

	// Autoloaded in production; required explicitly here because these tests bootstrap by hand.
	require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-sync-batch-result.php';
	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-sync-state.php';
	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php';

	/* ---------------------------------------------------------------- assertions */

	$failures = 0;

	$check = static function ( $condition, $message ) use ( &$failures ) {
		if ( $condition ) {
			echo "PASS {$message}\n";

			return;
		}

		++$failures;
		echo "FAIL {$message}\n";
	};

	/** Reach the engine's private lock helpers without widening them in production code. */
	$invoke = static function ( $engine, $method, ...$args ) {
		$reflection = new ReflectionMethod( 'XFacets_Indexer_Controller', $method );

		return $reflection->invoke( $engine, ...$args );
	};

	$reset = static function () {
		$GLOBALS['xfacets_test_options']   = array();
		$GLOBALS['xfacets_test_indexable'] = new XFacets_Test_Indexable();
		$GLOBALS['xfacets_test_transport'] = new XFacets_Test_Product_Transport();
		$GLOBALS['xfacets_test_app']       = (object) array( 'product_transport' => $GLOBALS['xfacets_test_transport'] );

		return new XFacets_Indexer_Controller( null, $GLOBALS['xfacets_test_transport'] );
	};

	/* --------------------------------------------------- 1. a session records its owner */

	$engine  = $reset();
	$started = $engine->start_sync( 'product', array( 'driver' => 'cli', 'owner' => 'cli:4242' ) );
	$session = $engine->get_sync_log();

	$check( true === $started, 'starting a session with no other session running succeeds' );
	$check( 'cli' === $session['driver'], 'the session records which driver started it' );
	$check( 'cli:4242' === $session['owner'], 'the session records the owning process' );
	$check( $session['heartbeat'] > 0, 'the session starts with a heartbeat' );

	/* ------------------------------------------- 2. a live session refuses a second start */

	$preparations_before = $GLOBALS['xfacets_test_transport']->prepare_calls;
	$second          = $engine->start_sync( 'product', array( 'driver' => 'ajax', 'owner' => 'ajax:1' ) );

	$check( is_wp_error( $second ), 'a second start is refused while a session is live' );
	$check(
		is_wp_error( $second ) && 'sync_already_running' === $second->get_error_code(),
		'the refusal is reported as sync_already_running'
	);
	$check(
		$GLOBALS['xfacets_test_transport']->prepare_calls === $preparations_before,
		'the refused start never asks the gateway to reset the live index'
	);
	$check( 'cli:4242' === $engine->get_sync_log()['owner'], 'the refused start leaves the original owner intact' );

	/* ---------------------------------------------------------- 3. force takes over */

	$forced = $engine->start_sync( 'product', array( 'driver' => 'ajax', 'owner' => 'ajax:1', 'force' => true ) );

	$check( true === $forced, 'force overrides a live session' );
	$check( 'ajax:1' === $engine->get_sync_log()['owner'], 'the forced start takes ownership' );
	$check(
		$GLOBALS['xfacets_test_transport']->prepare_calls > $preparations_before,
		'the forced start asks the gateway to prepare a fresh index'
	);

	/* ------------------------ 3b. force closes a staged language session before takeover */

	$engine = $reset();
	$engine->start_sync( 'product', array( 'driver' => 'cli', 'owner' => 'cli:partitioned' ) );
	$engine->set_sync_log(
		array(
			'index_mode'        => 'language_partitions_v1',
			'gateway_session_id' => 'sync_previous',
		)
	);
	$forced = $engine->start_sync( 'product', array( 'driver' => 'ajax', 'owner' => 'ajax:partitioned', 'force' => true ) );

	$check( true === $forced, 'force can replace a staged language sync after cancelling it' );
	$check(
		array( 'sync_previous' ) === $GLOBALS['xfacets_test_transport']->cancelled_sessions,
		'the old staged gateway session is cancelled before its local token is cleared'
	);

	/* ------------------------------------------ 4. an abandoned session stops blocking */

	$engine = $reset();
	$engine->start_sync( 'product', array( 'driver' => 'cli', 'owner' => 'cli:9' ) );

	// Simulate a killed process: still flagged running, but silent for longer than the TTL.
	$engine->set_sync_log( array( 'heartbeat' => time() - ( XFacets_Indexer_Controller::LOCK_MIN_TTL + 60 ) ) );

	$check( false === $engine->get_live_session(), 'a session past its heartbeat window is not live' );
	$check(
		true === $engine->start_sync( 'product', array( 'driver' => 'ajax' ) ),
		'an abandoned session does not block a new one'
	);

	/* ------------------------------------------------------------ 5. the lock is a lock */

	$engine = $reset();

	$check( true === $invoke( $engine, 'acquire_batch_lock', 'cli:1' ), 'the batch lock can be taken when free' );
	$check( false === $invoke( $engine, 'acquire_batch_lock', 'ajax:1' ), 'a second holder is refused while the lock is fresh' );

	// Age the lock past the TTL; it should be reclaimable.
	$GLOBALS['xfacets_test_options'][ XFacets_Indexer_Controller::LOCK_OPTION ] = array(
		'at'    => time() - ( XFacets_Indexer_Controller::LOCK_MIN_TTL + 60 ),
		'owner' => 'cli:1',
	);

	$check( true === $invoke( $engine, 'acquire_batch_lock', 'ajax:1' ), 'a stale lock is reclaimed' );

	/* ------------------------------------------------- 6. the lock window is adaptive */

	$engine = $reset();
	$engine->start_sync( 'product', array( 'driver' => 'cli' ) );

	$check(
		XFacets_Indexer_Controller::LOCK_MIN_TTL === $invoke( $engine, 'get_lock_ttl', null ),
		'with no batch timing yet the TTL is the floor'
	);

	$engine->set_sync_log( array( 'last_batch_duration' => 90.0 ) );

	$check( 270 === $invoke( $engine, 'get_lock_ttl', null ), 'a slow batch widens the TTL to three times its duration' );

	/* --------------------------------------- 7. a batch cannot run while one is locked */

	$engine = $reset();
	$engine->start_sync( 'product', array( 'driver' => 'cli', 'owner' => 'cli:1' ) );
	$invoke( $engine, 'acquire_batch_lock', 'cli:1' );

	$blocked = $engine->sync_next_batch_to_cache_server( 'product', 'ajax:1' );

	$check(
		is_wp_error( $blocked ) && 'locked' === $blocked->get_error_code(),
		'a batch requested while another holds the lock reports `locked` rather than running'
	);

	/* -------------------------------- 8. a completed batch releases the lock and beats */

	$engine = $reset();
	$engine->start_sync( 'product', array( 'driver' => 'cli', 'owner' => 'cli:1' ) );
	$engine->set_sync_log( array( 'heartbeat' => time() - 30 ) );

	$engine->sync_next_batch_to_cache_server( 'product', 'cli:1' );

	$check(
		false === get_option( XFacets_Indexer_Controller::LOCK_OPTION, false ),
		'a finished batch releases the lock'
	);
	$check( $engine->get_sync_log()['heartbeat'] >= time() - 1, 'a finished batch refreshes the heartbeat' );

	/* --------------------------------------------- 9. cancelling stops the session */

	$engine = $reset();
	$engine->start_sync( 'product', array( 'driver' => 'cli' ) );
	$cancelled = $engine->cancel_sync();

	$check( empty( $cancelled['running'] ), 'cancel_sync() clears the running flag' );
	$check( false === $engine->get_live_session(), 'a cancelled session is no longer live' );

	echo "\n" . ( $failures > 0 ? "{$failures} failing checks\n" : "all checks passed\n" );

	exit( $failures > 0 ? 1 : 0 );
}

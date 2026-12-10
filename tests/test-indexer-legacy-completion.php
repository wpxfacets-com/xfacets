<?php
/**
 * Retired full-sync sessions are refused without writes, migration or acknowledgement.
 *
 * The running log, stale marker, protected assignment and retained data remain unchanged.
 * Current language sessions still complete through their manifest commit. Doubles replace
 * WordPress storage, the control-plane client, the indexable and the gateway transport.
 *
 * Run with: php tests/test-indexer-legacy-completion.php
 */

namespace XFacets\Indexables {
	/** Protected-assignment double: configurable mode and state; replace() stores the next one, as the real one does. */
	final class XFacets_Index_Slot_Assignment {
		public static $current = null;
		public static $replaced = array();
		public $partitioned = false;
		public $full_sync = true;

		public static function current() { return self::$current; }
		public static function replace( self $read, $next ) {
			self::$replaced[] = array( $read, $next );
			self::$current    = $next;

			return $next;
		}
		public function requires_full_sync() { return $this->full_sync; }
		public function uses_language_partitions() { return $this->partitioned; }
	}
}

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	/* ------------------------------------------------------------- WP stand-ins */

	$GLOBALS['xfacets_test_options'] = array();
	function xfacets_get_catalog_language_adapter() { return 'site'; }
	function xfacets_get_catalog_language_product_ids( $language, $adapter ) { return array(); }

	function add_action( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}
	function add_filter( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}
	function apply_filters( $hook, $value, ...$args ) { return $value; }
	function __( $text, $domain = null ) { return $text; }
	function number_format_i18n( $number, $decimals = 0 ) { return (string) $number; }
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
	function wp_date( $format, $timestamp = null ) { return gmdate( $format, $timestamp ?: time() ); }
	function maybe_unserialize( $value ) { return $value; }
	function absint( $value ) { return abs( (int) $value ); }
	function get_post_meta( $id, $key, $single = false ) { return ''; }
	function update_post_meta( $id, $key, $value ) { return true; }

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['xfacets_test_options'] )
			? $GLOBALS['xfacets_test_options'][ $name ]
			: $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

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

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_messages() { return array( $this->message ); }
	}

	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

	class XFacets_Test_Wpdb {
		public $options = 'wp_options';

		public function get_col( $query ) {
			return array_key_exists( 'xfacets_sync', $GLOBALS['xfacets_test_options'] )
				? array( $GLOBALS['xfacets_test_options']['xfacets_sync'] )
				: array();
		}
	}

	$GLOBALS['wpdb'] = new XFacets_Test_Wpdb();

	class XFacets_Control_Plane_Client {
		public static function get_max_indexed_products( $refresh = false ) { return 0; }
	}

	/** Signed control-plane double: records every connected acknowledgement it receives. */
	class XFacets_Index_Slot_API_Client {
		public static $calls  = array();
		public static $answer = 'connected';

		public function mark_connected( $assignment, $committed_manifest_revision = null ) {
			self::$calls[] = array( $assignment, $committed_manifest_revision );
			if ( 'connected' !== self::$answer ) {
				return new WP_Error( self::$answer, 'The control plane refused the acknowledgement.' );
			}
			$next            = new \XFacets\Indexables\XFacets_Index_Slot_Assignment();
			$next->full_sync = false;

			return $next;
		}
	}

	/** Scripted indexable: a fixed catalogue whose writes either succeed or are refused. */
	class XFacets_Test_Indexable {
		public $total   = 0;
		public $outcome = 'ok';
		public $writes  = 0;

		public function get_items_to_sync( $args = null ) {
			$items = array();
			for ( $i = (int) $args['offset'] + 1; $i <= min( (int) $args['offset'] + (int) $args['limit'], $this->total ); $i++ ) {
				$items[] = $i;
			}

			return array( 'items' => $items, 'total' => $this->total );
		}

		public function index_items( $ids ) {
			++$this->writes;

			return 'error' === $this->outcome
				? new WP_Error( 'xfacets_gateway_request_failed', 'The managed gateway refused the batch.' )
				: array( 'items' => $ids );
		}

		public function normalize_item_ids( $ids ) { return array_values( array_map( 'absint', (array) $ids ) ); }
	}

	class XFacets_Test_Product_Transport {
		public $complete_calls = 0;

		public function uses_gateway() { return true; }
		public function complete_full_sync( array $context ) { ++$this->complete_calls; return true; }
		public function cancel_full_sync( $session_id ) { return true; }
		public function extract_index_errors( $response ) { return array(); }
	}

	$GLOBALS['xfacets_test_indexable'] = new XFacets_Test_Indexable();
	$GLOBALS['xfacets_test_runtime']   = new stdClass();

	function xfacets_factory_create_indexable( $type ) {
		return $GLOBALS['xfacets_test_indexable'];
	}

	function xfacets() {
		return $GLOBALS['xfacets_test_runtime'];
	}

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

	/**
	 * Drive one in-flight session, as another client version wrote it, to the end.
	 *
	 * @return array{assignment:?object,indexable:XFacets_Test_Indexable,transport:XFacets_Test_Product_Transport,sync:array,batches:int}
	 */
	$run = static function ( array $session, $total, $assignment, $write_outcome = 'ok', $cp_answer = 'connected' ) {
		$GLOBALS['xfacets_test_options'] = array(
			'xfacets_settings'    => array( 'es' => array( 'sync_batch_size' => 100 ) ),
			'xfacets_index_stale' => array( 'stale' => true, 'since' => 1, 'affected' => 3, 'reason' => 'mapping' ),
		);
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::$replaced = array();
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::$current  = $assignment;
		XFacets_Index_Slot_API_Client::$calls  = array();
		XFacets_Index_Slot_API_Client::$answer = $cp_answer;

		$indexable          = new XFacets_Test_Indexable();
		$indexable->total   = $total;
		$indexable->outcome = $write_outcome;
		$transport          = new XFacets_Test_Product_Transport();
		$GLOBALS['xfacets_test_indexable'] = $indexable;
		$GLOBALS['xfacets_test_runtime']   = new stdClass();
		$GLOBALS['xfacets_test_runtime']->product_transport = $transport;

		$engine = new XFacets_Indexer_Controller();
		$engine->set_sync_log( $session, false );
		$before_options = $GLOBALS['xfacets_test_options'];
		$batches = 0;
		do {
			$result = $engine->sync_next_batch_to_cache_server( 'product', 'ajax:1' );
			++$batches;
			$sync = $engine->get_sync_log( true );
		} while ( ! is_wp_error( $result ) && empty( $sync['done'] ) && ! empty( $sync['running'] ) && $batches < 10 );

		return array( 'assignment' => $assignment, 'indexable' => $indexable, 'transport' => $transport, 'sync' => $sync, 'batches' => $batches, 'result' => $result, 'before_options' => $before_options, 'after_options' => $GLOBALS['xfacets_test_options'] );
	};

	$assignment = static function ( $partitioned, $full_sync ) {
		$stored              = new \XFacets\Indexables\XFacets_Index_Slot_Assignment();
		$stored->partitioned = $partitioned;
		$stored->full_sync   = $full_sync;

		return $stored;
	};

	$stale_cleared = static function () {
		$state = get_option( 'xfacets_index_stale', array() );

		return empty( $state['stale'] );
	};

	$legacy = array( 'indexable' => 'product', 'running' => true, 'done' => false, 'driver' => 'ajax', 'owner' => 'ajax:1', 'offset' => 0, 'limit' => 100, 'index_mode' => 'legacy_v1' );
	$no_mode = $legacy;
	unset( $no_mode['index_mode'] );
	$partition = array_merge(
		$legacy,
		array( 'index_mode' => 'language_partitions_v1', 'manifest_revision' => 3, 'gateway_session_id' => str_repeat( 'b', 32 ), 'language_manifest' => array( array( 'language' => 'en', 'eligible_products' => 0 ) ), 'language_cursor' => 0 )
	);

	/* Retired sessions keep their exact log, stale marker, identity and data; no batch is attempted. */
	foreach ( array( $legacy, $no_mode ) as $session ) {
		foreach ( array( 0, 150 ) as $total ) {
			foreach ( array( $assignment( false, true ), $assignment( false, false ), null ) as $stored ) {
				$r = $run( $session, $total, $stored );
				$check( is_wp_error( $r['result'] ) && 'xfacets_sync_upgrade_required' === $r['result']->get_error_code(), 'a retired or missing session mode is refused before indexing' );
				$check( 0 === $r['indexable']->writes && 0 === $r['transport']->complete_calls, 'a refused session writes and commits nothing' );
				$check( true === $r['sync']['running'] && false === $r['sync']['done'] && 0 === $r['sync']['offset'], 'refusal preserves the running session rather than completing or migrating it' );
				$check( ! $stale_cleared(), 'refusal preserves the stale marker' );
				$check( $r['before_options'] === $r['after_options'], 'refusal preserves the exact stored options and releases only its own lock' );
				$check( array() === XFacets_Index_Slot_API_Client::$calls && array() === \XFacets\Indexables\XFacets_Index_Slot_Assignment::$replaced, 'refusal makes no acknowledgement or assignment write' );
				$check( $stored === \XFacets\Indexables\XFacets_Index_Slot_Assignment::current(), 'refusal preserves the stored assignment' );
			}
		}
	}

	/* ------------------------- 8. a partition session keeps its language commit */

	$stored = $assignment( true, true );
	$r      = $run( $partition, 0, $stored );
	$check( true === (bool) $r['sync']['done'] && 1 === $r['transport']->complete_calls, 'a partition session still completes through its single language commit' );
	$check( array() === XFacets_Index_Slot_API_Client::$calls && array() === \XFacets\Indexables\XFacets_Index_Slot_Assignment::$replaced, 'the engine itself sends no partition acknowledgement; the commit path owns it' );
	$check( $stale_cleared(), 'a clean partition completion still clears the stale marker' );

	/* ------------------------------ 9. the shared acknowledgement stays available */

	// The manifest acknowledgement of a committed partition sync still goes through the signed
	// control-plane client and the byte-read assignment replace; only the engine's legacy
	// completion call is gone.
	$gateway_client = file_get_contents( dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-client.php' );
	$check(
		false !== strpos( $gateway_client, '->mark_connected( $assignment, $manifest_revision )' )
			&& false !== strpos( $gateway_client, 'XFacets_Index_Slot_Assignment::replace( $assignment, $updated )' ),
		'the partition manifest acknowledgement keeps mark_connected() and replace()'
	);
	$engine_source = preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', file_get_contents( dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php' ) );
	$check( false === strpos( $engine_source, 'mark_connected' ), 'the indexing engine no longer acknowledges a slot itself' );

	echo "\n" . ( $failures > 0 ? "{$failures} failing checks\n" : "all checks passed\n" );

	exit( $failures > 0 ? 1 : 0 );
}

<?php
/**
 * Guards the batch result contract between the indexing engine and its drivers.
 *
 * `sync_next_batch_to_cache_server()` used to return Elasticsearch's raw `_bulk` payload — or
 * `false`, or a `WP_Error` — and the wp-admin driver then re-read the session separately to work
 * out what had happened and phrase it. Two consequences: the interesting numbers were buried in a
 * vendor-shaped array only that driver knew how to read, and the engine grew translated status
 * strings that a CLI driver has no use for.
 *
 * Run with: php tests/test-sync-batch-result.php
 */

namespace XFacets\Indexables {
	/** Minimal protected assignment used by the engine's managed-quota path. */
	final class XFacets_Index_Slot_Assignment {
		public static function current() { return new self(); }
		public function requires_full_sync() { return false; }
		public function uses_language_partitions() { return false; }
	}
}

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	/* ------------------------------------------------------------- WP stand-ins */

	$GLOBALS['xfacets_test_options'] = array();
	$GLOBALS['xfacets_test_language_products'] = array();
	$GLOBALS['xfacets_test_manifest_total'] = null;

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
	function xfacets_get_catalog_language_adapter() { return 'polylang'; }
	function xfacets_get_catalog_language_product_ids( $language, $adapter ) { return $GLOBALS['xfacets_test_language_products'][ $language ] ?? array(); }
	function xfacets_get_catalog_language_manifest() {
		$total = null === $GLOBALS['xfacets_test_manifest_total']
			? (int) $GLOBALS['xfacets_test_indexable']->total
			: (int) $GLOBALS['xfacets_test_manifest_total'];

		return array( array( 'language' => 'en', 'eligible_products' => $total ) );
	}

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
		public static $limit = 0;

		public static function get_max_indexed_products( $refresh = false ) { return self::$limit; }
	}

	/** Control-plane stand-in: returns a slot share derived from the aggregate entitlement. */
	class XFacets_Index_Slot_API_Client {
		public static $capacity = null;
		public static $last_desired = null;
		public static $operations = array();

		public function reserve_quota( $assignment, $operation, $desired_products ) {
			self::$last_desired = (int) $desired_products;
			self::$operations[] = $operation;
			$limit = XFacets_Control_Plane_Client::$limit;
			if ( 0 === $limit ) {
				return array( 'limited' => false, 'total_limit' => 0, 'slot_capacity' => 0, 'available_additions' => null );
			}

			$current = $GLOBALS['xfacets_test_indexable']->indexed_count;
			$current = false === $current ? 0 : (int) $current;
			$available = null === self::$capacity ? $limit : (int) self::$capacity;
			$capacity = 'full_sync' === $operation
				? min( (int) $desired_products, $available )
				: min( max( (int) $desired_products, $current ), $available );

			return array(
				'limited'             => true,
				'total_limit'          => $limit,
				'slot_capacity'        => $capacity,
				'available_additions'  => max( 0, $capacity - $current ),
			);
		}
	}

	/** Scripted indexable: decides how many items exist and how the bulk write turns out. */
	class XFacets_Test_Indexable {
		public $total   = 0;
		public $outcome = 'ok';   // ok | partial | error | limit | unavailable

		/** Documents already in the index, for the entitlement checks. */
		public $indexed_count = 0;

		public $indexed_ids = array();

		/** Write attempts that reached the indexable. */
		public $index_calls = 0;

		public function normalize_item_ids( $ids ) { return array_values( array_map( 'absint', (array) $ids ) ); }

		public function get_items_count_indexed() { return $this->indexed_count; }

		public function get_items_to_sync( $args = null ) {
			$offset = (int) $args['offset'];
			$limit  = (int) $args['limit'];
			$items  = array();
			for ( $i = $offset + 1; $i <= min( $offset + $limit, $this->total ); $i++ ) {
				$items[] = $i;
			}

			return array( 'items' => $items, 'total' => $this->total );
		}

		public function index_items( $items_ids ) {
			++$this->index_calls;
			if ( 'error' === $this->outcome ) {
				return new WP_Error( 'http_failure', 'Connection refused' );
			}
			// Exactly what the client receives when the gateway answers 503 `service_unavailable`
			// (an unreadable existence or count, a pending journal or a transport failure).
			if ( 'unavailable' === $this->outcome ) {
				return new WP_Error( 'xfacets_gateway_service_unavailable', 'The managed gateway rejected the request.' );
			}
			array_push( $this->indexed_ids, ...$items_ids );

			return array( 'items' => $items_ids );
		}

		public function delete_index() { return true; }

		/**
		 * The engine builds and validates the mapping before deleting anything, and the write
		 * guard compares this `_meta` against what the live index reports.
		 */
		public function generate_mapping() {
			return array(
				'settings' => array( 'analysis' => array( 'analyzer' => array( 'default' => array() ) ) ),
				'mappings' => array(
					'_meta'      => array(
						'mapping_version'    => '8-2.php',
						'analyzer_profile'   => 'en',
						'analyzer_artifacts' => '',
						'synonyms_enabled'   => false,
					),
					'properties' => array(),
				),
			);
		}

		public function put_mapping( $mapping = null ) { return true; }

		public function get_index_name() { return 'demo-products'; }
	}

	/** An installed product transport that is not the managed gateway. */
	class XFacets_Test_Non_Gateway_Transport {
		public function uses_gateway() { return false; }
		public function extract_index_errors( $response ) { return array(); }
	}

	/** Managed transport reports semantic item failures for the `partial` outcome. */
	class XFacets_Test_Product_Transport {
		public $indexable;
		public $complete_calls = 0;
		public $completed_context = array();
		public $prepare_result = true;

		public function uses_gateway() { return true; }
		public function prepare_full_sync( $indexable ) {
			if ( true !== $this->prepare_result ) { return $this->prepare_result; }
			$total = null === $GLOBALS['xfacets_test_manifest_total'] ? (int) $indexable->total : (int) $GLOBALS['xfacets_test_manifest_total'];
			$GLOBALS['xfacets_test_language_products']['en'] = 0 < $total ? range( 1, $total ) : array();
			return array( 'index_mode' => 'language_partitions_v1', 'manifest_revision' => 4, 'gateway_session_id' => str_repeat( 'b', 32 ), 'language_manifest' => array( array( 'language' => 'en', 'eligible_products' => $total ) ) );
		}
		public function complete_full_sync( array $context ) { ++$this->complete_calls; $this->completed_context = $context; return true; }
		public function cancel_full_sync( $session_id ) { return true; }

		public function extract_index_errors( $response ) {
			if ( 'limit' === $this->indexable->outcome ) {
				return array_map(
					static fn( $id ) => array( 'id' => $id, 'type' => 'product_limit_reached', 'reason' => 'The shared product limit was reached.' ),
					array_slice( $response['items'], 1 )
				);
			}

			if ( 'partial' !== $this->indexable->outcome ) {
				return array();
			}

			$ids = array_slice( $response['items'], 0, 2 );

			return array_map(
				static fn( $id ) => array( 'id' => $id, 'type' => 'mapper_parsing_exception', 'reason' => 'bad field' ),
				$ids
			);
		}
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

	use XFacets\Models\XFacets_Sync_Batch_Result;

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

	$reset = static function ( $total, $outcome = 'ok', $manifest_total = null, $prepare_result = true ) {
		$GLOBALS['xfacets_test_options'] = array( 'xfacets_settings' => array( 'es' => array( 'sync_batch_size' => 100 ) ) );
		$GLOBALS['xfacets_test_manifest_total'] = $manifest_total;
		XFacets_Index_Slot_API_Client::$last_desired = null;
		XFacets_Index_Slot_API_Client::$operations   = array();

		$indexable          = new XFacets_Test_Indexable();
		$indexable->total   = $total;
		$indexable->outcome = $outcome;

		$product_transport            = new XFacets_Test_Product_Transport();
		$product_transport->indexable = $indexable;
		$product_transport->prepare_result = $prepare_result;

		$GLOBALS['xfacets_test_indexable']       = $indexable;
		$GLOBALS['xfacets_test_runtime']         = new stdClass();
		$GLOBALS['xfacets_test_runtime']->product_transport = $product_transport;

		$engine = new XFacets_Indexer_Controller();
		$engine->start_sync( 'product', array( 'driver' => 'cli' ) );

		return $engine;
	};

	$engine = $reset( 1, 'ok', null, new WP_Error( 'xfacets_gateway_staging_creation_failed', 'The managed gateway rejected the request.' ) );
	$failed_sync = $engine->get_sync_log();
	$check( false === $failed_sync['running'] && true === $failed_sync['done'], 'a gateway preparation error stops the sync' );
	$check(
		str_contains( $failed_sync['totals']['errors'][0], '[xfacets_gateway_staging_creation_failed]' ),
		'a validated gateway error code survives in the sync log'
	);

	$engine = $reset( 1, 'ok', null, new WP_Error( 'xfacets_gateway_bad<script>', 'The managed gateway rejected the request.' ) );
	$failed_sync = $engine->get_sync_log();
	$check(
		! str_contains( $failed_sync['totals']['errors'][0], '<script>' ),
		'an invalid gateway error code is not displayed'
	);

	foreach ( array( false, null, array( 'index_mode' => 'legacy_v1' ), array( 'index_mode' => 'language_partitions_v1', 'manifest_revision' => 0, 'gateway_session_id' => 'synthetic', 'language_manifest' => array() ) ) as $retired_preparation ) {
		$engine = $reset( 5, 'ok', null, $retired_preparation );
		$refused = $engine->get_sync_log();
		$check( false === $refused['running'] && true === $refused['done'], 'a retired or malformed preparation cannot start a batch' );
		$check( 0 === $GLOBALS['xfacets_test_indexable']->index_calls, 'a refused preparation writes no products' );
		$check( str_contains( $refused['totals']['errors'][0], '[xfacets_gateway_invalid_sync_preparation]' ), 'the typed current preparation refusal remains visible' );
	}

	/* ------------------------------------------------- 1. a clean batch reports itself */

	$engine = $reset( 250 );
	$result = $engine->sync_next_batch_to_cache_server( 'product' );

	$check( $result instanceof XFacets_Sync_Batch_Result, 'a batch returns a result object, not a raw bulk payload' );
	$check( 100 === $result->processed, 'the result reports how many items it attempted' );
	$check( 100 === $result->succeeded, 'a clean batch reports every item as succeeded' );
	$check( 0 === $result->failed, 'a clean batch reports no failures' );
	$check( 100 === $result->offset, 'the result carries the session offset after the batch' );
	$check( 250 === $result->total, 'the result carries the session total' );
	$check( false === $result->done, 'a batch with work remaining is not done' );
	$check( false === $result->has_failures(), 'has_failures() is false for a clean batch' );

	// Asserting `duration > 0` looked reasonable and was flaky: against stubbed collaborators a
	// batch can finish inside the clock's resolution. What actually matters is that the timing is
	// measured and is the same value the adaptive lock TTL reads back.
	$check( is_float( $result->duration ) && $result->duration >= 0, 'the result carries a batch duration' );
	$check(
		abs( (float) $engine->get_sync_log()['last_batch_duration'] - $result->duration ) < 0.000001,
		'the duration in the result is the one the session recorded for the lock TTL'
	);

	/* ----------------------------------------------- 2. partial failures are itemised */

	$engine = $reset( 250, 'partial' );
	$result = $engine->sync_next_batch_to_cache_server( 'product' );

	$check( 2 === $result->failed, 'per-item bulk failures are counted' );
	$check( 98 === $result->succeeded, 'the rest of the batch still counts as succeeded' );
	$check( count( $result->errors ) === 2, 'each failure carries a description' );
	$check(
		false !== strpos( (string) reset( $result->errors ), 'mapper_parsing_exception' ),
		'failure descriptions keep the reason Elasticsearch gave'
	);
	$check( true === $result->has_failures(), 'has_failures() is true when items failed' );

	/* ------------------------------------ 3. errors are per batch, totals are per session */

	$second = $engine->sync_next_batch_to_cache_server( 'product' );

	$check( count( $second->errors ) === 2, 'the second batch reports only its own errors' );
	$check(
		count( $engine->get_sync_log()['totals']['errors'] ) === 4,
		'the session keeps the running total of errors'
	);

	/* --------------------------------------------- 4. a failed request fails the batch */

	$engine = $reset( 250, 'error' );
	$result = $engine->sync_next_batch_to_cache_server( 'product' );

	$check( 100 === $result->failed, 'a failed bulk request marks the whole batch as failed' );
	$check( 0 === $result->succeeded, 'a failed bulk request claims no successes' );
	$check(
		in_array( 'Connection refused', $result->errors, true ),
		'the transport error survives into the result'
	);

	/* --------------------------------------------------------- 5. the last batch is done */

	$engine = $reset( 150 );
	$engine->sync_next_batch_to_cache_server( 'product' );
	$last = $engine->sync_next_batch_to_cache_server( 'product' );

	$check( 50 === $last->processed, 'the final batch processes only what is left' );
	$check( true === $last->done, 'the final batch is marked done' );
	$check( empty( $engine->get_sync_log()['running'] ), 'finishing clears the running flag' );

	/* ---------------------- 5b. language cursors survive a multi-batch transition */

	$engine = $reset( 0 );
	$GLOBALS['xfacets_test_language_products'] = array( 'de' => array( 101 ), 'en' => array( 201, 202 ) );
	$engine->set_sync_log( array(
		'index_mode' => 'language_partitions_v1',
		'manifest_revision' => 4,
		'language_manifest' => array(
			array( 'language' => 'de', 'eligible_products' => 1 ),
			array( 'language' => 'en', 'eligible_products' => 2 ),
		),
		'language_cursor' => 0,
		'language_offset' => 0,
		'gateway_session_id' => str_repeat( 'b', 32 ),
		'offset' => 0,
		'limit' => 1,
		'running' => true,
		'totals' => array( 'total' => 3, 'synced' => 0, 'skipped' => 0, 'failed' => 0, 'total_time' => 0, 'errors' => array() ),
	) );
	$first_language = $engine->sync_next_batch_to_cache_server( 'product' );
	$transport = $GLOBALS['xfacets_test_runtime']->product_transport;
	$check( 1 === $first_language->processed && ! $first_language->done, 'a short first language advances without committing the manifest' );
	$check( 0 === $transport->complete_calls, 'the manifest does not commit before all language corpora finish' );
	$second_language = $engine->sync_next_batch_to_cache_server( 'product' );
	$after_transition = $engine->get_sync_log();
	$check( 1 === $second_language->processed && ! $second_language->done, 'the first batch of the next language does not finish the session' );
	$check( 1 === $after_transition['language_cursor'] && 1 === $after_transition['language_offset'], 'the second language cursor and offset survive the batch' );
	$last_language = $engine->sync_next_batch_to_cache_server( 'product' );
	$check( 1 === $last_language->processed && $last_language->done, 'the final language completes the aggregate session' );
	$check( array( 101, 201, 202 ) === $GLOBALS['xfacets_test_indexable']->indexed_ids, 'each language product is indexed exactly once in manifest order' );
	$check( 1 === $transport->complete_calls, 'the complete manifest commits exactly once' );

	/* ------------------------------------------- 6. nothing left is a result, not `false` */

	$engine = $reset( 0 );
	$empty  = $engine->sync_next_batch_to_cache_server( 'product' );

	$check( $empty instanceof XFacets_Sync_Batch_Result, 'an empty session still returns a result object' );
	$check( 0 === $empty->processed, 'an empty session processes nothing' );
	$check( true === $empty->done, 'an empty session is immediately done' );

	/* ------------------ 7. a full sync uses its slot share, not the aggregate limit */

	XFacets_Control_Plane_Client::$limit              = 120;
	XFacets_Index_Slot_API_Client::$capacity    = 60;
	$engine                                     = $reset( 250, 'ok', null, new WP_Error( 'xfacets_gateway_product_limit_reached', 'The complete language manifest exceeds the reserved slot capacity.' ) );
	$session                                    = $engine->get_sync_log();

	$check( 120 === $session['max_indexed_products'], 'the session retains the subscription-wide limit for display' );
	$check( 60 === $session['index_capacity'], 'the session stores only the capacity reserved for its slot' );
	$check( true === $session['quota_limited'], 'the session distinguishes a zero capacity from unlimited' );
	$check( false === $session['running'] && true === $session['done'], 'an over-capacity complete manifest is refused instead of publishing a truncated language corpus' );
	$check( 0 === $GLOBALS['xfacets_test_indexable']->index_calls, 'a capacity refusal writes no products' );
	$check( 250 === XFacets_Index_Slot_API_Client::$last_desired, 'capacity is reserved for the complete explicit corpus' );

	XFacets_Index_Slot_API_Client::$capacity = null;

	/* ------------------ 7b. aggregate quota uses the ambient-free manifest preflight */

	$reset( 250, 'ok', 3 );
	$check(
		3 === XFacets_Index_Slot_API_Client::$last_desired,
		'full-sync quota reserves the explicit manifest population rather than an ambient product query'
	);

	/* ------------------- 8. incremental indexing reports the same shape as a reindex */

	// `sync_incremental_items()` is the sync-on-save path and what `wp xfacets index item` calls.
	// It used to return the raw bulk payload, so neither caller could say what had happened.
	XFacets_Control_Plane_Client::$limit = 0;

	$engine      = $reset( 0 );
	$incremental = $engine->sync_incremental_items( array( 11, 12, 13 ) );

	$check( $incremental instanceof XFacets_Sync_Batch_Result, 'an incremental sync returns a result object' );
	$check( 3 === $incremental->succeeded, 'an incremental sync counts what it indexed' );
	$check( 0 === $incremental->blocked, 'nothing is blocked when the plan has no limit' );
	$check( true === $incremental->done, 'an incremental sync is done when it returns' );

	$empty = $engine->sync_incremental_items( array() );
	$check( 0 === $empty->processed, 'an empty incremental sync processes nothing' );

	/* ------------------- 9. plan limits produce `blocked`, which is not `failed` */

	// The gateway enforces the subscription-wide limit atomically across all slots. Reporting its
	// semantic refusal as a failure would send someone debugging transport instead of the plan.
	$engine = $reset( 0, 'limit' );

	$limited = $engine->sync_incremental_items( array( 11, 12, 13 ) );

	$check( 2 === $limited->blocked, 'new products over the plan limit are blocked' );
	$check( 1 === $limited->succeeded, 'an update to an already-indexed product still goes through' );
	$check( 0 === $limited->failed, 'blocked is not reported as failed' );
	$check( false === $limited->has_failures(), 'being at the plan limit is not a failure' );

	/* --------------------------- 10. unverifiable shared quota fails closed at the gateway */

	// An unreadable existence or count makes the gateway refuse the whole request (503
	// `service_unavailable`); the plugin never guesses from a local count and reports that
	// retryable refusal without writing a success.
	$engine = $reset( 0, 'unavailable' );

	$fail_closed = $engine->sync_incremental_items( array( 11, 12, 13 ) );

	$check( 3 === $fail_closed->failed, 'an unreadable limited-slot count fails the batch closed' );
	$check( 0 === $fail_closed->succeeded, 'an unreadable limited-slot count writes nothing' );
	$check( 0 === $fail_closed->blocked, 'an unverifiable quota is a failure, not a plan-limit block' );
	$check( array( 'The managed gateway rejected the request.' ) === $fail_closed->errors, 'the gateway refusal is reported as given' );
	$check( ! in_array( 'incremental', XFacets_Index_Slot_API_Client::$operations, true ), 'an incremental sync reserves no control-plane quota of its own' );

	/* ------------------------ 10b. without the semantic gateway transport nothing is written */

	$transport_missing = static function ( $result, $indexable, $label ) use ( $check ) {
		$check(
			3 === $result->processed && 0 === $result->succeeded && 3 === $result->failed && 0 === $result->blocked
				&& array( 'The managed gateway transport is unavailable.' ) === $result->errors && true === $result->done,
			"{$label}: the batch fails closed with the transport refusal"
		);
		$check( 0 === $indexable->index_calls, "{$label}: nothing is written" );
		$check( ! in_array( 'incremental', XFacets_Index_Slot_API_Client::$operations, true ), "{$label}: no control-plane quota is reserved" );
	};

	// The installed product transport is not the managed gateway.
	$reset( 0 );
	$GLOBALS['xfacets_test_runtime']->product_transport = new XFacets_Test_Non_Gateway_Transport();
	$transport_missing( ( new XFacets_Indexer_Controller() )->sync_incremental_items( array( 11, 12, 13 ) ), $GLOBALS['xfacets_test_indexable'], 'a non-gateway transport' );

	// No product transport is wired at all.
	$reset( 0 );
	$GLOBALS['xfacets_test_runtime'] = new stdClass();
	$transport_missing( ( new XFacets_Indexer_Controller() )->sync_incremental_items( array( 11, 12, 13 ) ), $GLOBALS['xfacets_test_indexable'], 'a missing transport' );

	// The engine was given a non-gateway transport while the plugin itself is wired to the gateway.
	// The engine refuses on its own transport; it never falls back to a client-side quota decision.
	$reset( 0 );
	$transport_missing(
		( new XFacets_Indexer_Controller( null, new XFacets_Test_Non_Gateway_Transport() ) )->sync_incremental_items( array( 11, 12, 13 ) ),
		$GLOBALS['xfacets_test_indexable'],
		'an engine given a non-gateway transport'
	);

	XFacets_Control_Plane_Client::$limit = 0;

	/* -------------------------------------- 11. the engine phrases nothing for humans */

	// Translated status strings belong to whichever driver has an audience. Errors returned to a
	// driver (`not_running`, `locked`) are fair game; per-batch progress text is not.
	$source = preg_replace(
		'#/\*.*?\*/|//[^\n]*#s',
		'',
		file_get_contents( dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php' )
	);

	$check(
		false === strpos( $source, "'incremental'" ) && false === strpos( $source, 'mark_items_blocked_by_limit' ) && false === strpos( $source, 'is_item_indexed' ),
		'the engine keeps no client-side incremental quota, single-document lookup or local limit marking'
	);
	$check(
		false === strpos( $source, 'Done processing products' ),
		'the engine no longer composes batch progress messages'
	);
	$check(
		false === strpos( $source, 'newly updated products' ),
		'the only_remaining message that reported a filter that never ran is gone'
	);

	echo "\n" . ( $failures > 0 ? "{$failures} failing checks\n" : "all checks passed\n" );

	exit( $failures > 0 ? 1 : 0 );
}

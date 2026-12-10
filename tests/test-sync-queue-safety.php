<?php
/**
 * Guards the three limits that keep sync-on-save from taking a site down.
 *
 * The queue is filled during a request and flushed once, on `shutdown`. Nothing bounded how much
 * could end up in it:
 *
 * - the flush sent every queued product in a single `_bulk` body, so a few thousand queued
 *   products exhausted PHP's memory limit or blew past `http.max_content_length`;
 * - editing a term enumerated every product using it, at three or four queries each, inside one
 *   wp-admin request;
 * - there was no way for a migration or import to opt out of any of it.
 *
 * Run with: php tests/test-sync-queue-safety.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	/* ------------------------------------------------------------- WP stand-ins */

	$GLOBALS['xfacets_test_options'] = array();
	$GLOBALS['xfacets_test_defer']   = false;

	function add_action( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}
	function add_filter( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {}

	function apply_filters( $hook, $value, ...$args ) {
		if ( 'xfacets_defer_sync_on_save' === $hook ) {
			return $GLOBALS['xfacets_test_defer'];
		}

		return $value;
	}

	function get_option( $name, $default = false ) {
		return $GLOBALS['xfacets_test_options'][ $name ] ?? $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	function delete_option( $name ) {
		unset( $GLOBALS['xfacets_test_options'][ $name ] );

		return true;
	}

	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, (array) $args );
	}

	function get_term( $term_id, $taxonomy = '' ) {
		return (object) array( 'name' => 'Power tools', 'term_id' => $term_id );
	}

	function is_wp_error( $thing ) {
		return false;
	}

	function __( $text, $domain = null ) {
		return $text;
	}

	function wp_list_pluck( $list, $field ) {
		return array_map( static fn( $item ) => is_object( $item ) ? $item->$field : $item[ $field ], $list );
	}

	/** Records what the term fan-out asked the database for. */
	class XFacets_Test_Wpdb {
		public $term_relationships = 'wp_term_relationships';
		public $options            = 'wp_options';
		public $queries            = array();
		public $row_count          = 0;

		public function prepare( $query, ...$args ) {
			return vsprintf( str_replace( array( '%d', '%s' ), array( '%d', '%s' ), $query ), $args );
		}

		public function get_var( $query ) {
			$this->queries[] = $query;

			return $this->row_count;
		}

		public function get_col( $query ) {
			$this->queries[] = $query;

			return range( 1, $this->row_count );
		}
	}

	$GLOBALS['wpdb'] = new XFacets_Test_Wpdb();

	spl_autoload_register( static function ( $class ) {
		if ( 'XFacets\Indexables\XFacets_Product_Indexable' === $class ) {
			eval( 'namespace XFacets\Indexables; class XFacets_Product_Indexable {
				public $deleted = array();
				public function get_root_product_id( $post ) { return is_numeric( $post ) ? (int) $post : 0; }
				public function is_indexable( $id ) { return true; }
				public function get_indexable_post_taxonomies( $id ) { return array( (object) array( "name" => "product_cat" ) ); }
				public function delete_items( $ids ) { $this->deleted[] = $ids; return true; }
			}' );
		}
	} );

	function xfacets_factory_create_indexable( $type ) {
		return new \XFacets\Indexables\XFacets_Product_Indexable();
	}

	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-sync-state.php';
	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php';
	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-hooks.php';

	/** Stands in for the engine so the flush can be observed without touching Elasticsearch. */
	class XFacets_Test_Engine extends XFacets_Indexer_Controller {
		public $batches = array();

		public function sync_incremental_items( $items_ids ) {
			$this->batches[] = $items_ids;

			return true;
		}
	}

	/** @return XFacets_Test_Engine */
	function xfacets_test_install_engine() {
		$engine     = new XFacets_Test_Engine();
		$reflection = new ReflectionClass( 'XFacets_Indexer_Controller' );
		$instance   = $reflection->getProperty( '_instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $engine );

		return $engine;
	}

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

	/* ----------------------------------------------------- 1. the flush is batched */

	$GLOBALS['xfacets_test_options']['xfacets_index_slot_assignment'] = array( 'slot' => 1 );

	$engine    = xfacets_test_install_engine();
	$indexable = xfacets_factory_create_indexable( 'product' );
	$hooks     = new XFacets_Indexer_Hooks( $indexable );

	$queued = 1000;
	for ( $id = 1; $id <= $queued; $id++ ) {
		$hooks->add_to_sync_queue( $id );
	}
	$hooks->sync_queue();

	$batch_size   = XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE;
	$sizes        = array_map( 'count', $engine->batches );
	$total_sent   = array_sum( $sizes );
	$oversized    = array_filter( $sizes, static fn( $size ) => $size > $batch_size );

	$check(
		count( $engine->batches ) === (int) ceil( $queued / $batch_size ),
		sprintf( '%d queued products flush as %d batches, not one bulk body', $queued, (int) ceil( $queued / $batch_size ) )
	);
	$check( empty( $oversized ), 'no batch exceeds the configured batch size' );
	$check( $total_sent === $queued, 'batching loses no products' );
	$check( array_sum( array_map( 'count', array( $hooks->sync_queue ) ) ) === 0, 'the queue is emptied by the flush' );

	/* ------------------------------------------- 2. a second flush sends nothing again */

	$engine->batches = array();
	$hooks->sync_queue();
	$check( empty( $engine->batches ), 'flushing twice does not re-send the same products' );

	/* --------------------------------------------------------- 3. the kill switch works */

	$engine = xfacets_test_install_engine();
	$hooks  = new XFacets_Indexer_Hooks( $indexable );

	$GLOBALS['xfacets_test_defer'] = true;
	$hooks->add_to_sync_queue( 42 );
	$hooks->update_post__sync( 42 );
	$hooks->sync_queue();
	$GLOBALS['xfacets_test_defer'] = false;

	$check( empty( $engine->batches ), 'xfacets_defer_sync_on_save suppresses queueing entirely' );

	$hooks->add_to_sync_queue( 42 );
	$hooks->sync_queue();
	$check( ! empty( $engine->batches ), 'clearing the filter restores normal queueing' );

	/* ------------------------------------------------- 4. the term fan-out is capped */

	$sync_state = new XFacets_Sync_State();
	$sync_state->clear_index_stale();

	$engine          = xfacets_test_install_engine();
	$hooks           = new XFacets_Indexer_Hooks( $indexable );
	$wpdb            = $GLOBALS['wpdb'];
	$wpdb->queries   = array();
	$wpdb->row_count = XFacets_Indexer_Hooks::TERM_FANOUT_LIMIT + 1;

	$hooks->update_term__sync_posts( 7, 7, 'product_cat' );

	$enumerated = array_filter( $wpdb->queries, static fn( $q ) => false !== stripos( $q, 'SELECT object_id' ) );
	$state      = $sync_state->get_stale_state();

	$check( count( $wpdb->queries ) === 1, 'an oversized term edit costs exactly one query' );
	$check( empty( $enumerated ), 'an oversized term edit never enumerates the products' );
	$check( empty( $hooks->sync_queue ), 'an oversized term edit queues nothing' );
	$check( ! empty( $state['stale'] ), 'an oversized term edit marks the index stale' );
	$check(
		(int) $state['affected'] === XFacets_Indexer_Hooks::TERM_FANOUT_LIMIT + 1,
		'the stale marker records how many products were left behind'
	);

	/* ------------------------------------- 5. below the cap, behaviour is unchanged */

	$sync_state->clear_index_stale();
	$hooks           = new XFacets_Indexer_Hooks( $indexable );
	$wpdb->queries   = array();
	$wpdb->row_count = 10;

	$hooks->update_term__sync_posts( 7, 7, 'product_cat' );

	$check( count( $hooks->sync_queue ) === 10, 'a small term edit still queues every affected product' );
	$check( empty( $sync_state->get_stale_state()['stale'] ), 'a small term edit does not mark the index stale' );

	/* ----------------------------- 6. Free (wp-query, no slot) skips sync completely */

	$sync_state->clear_index_stale();
	$GLOBALS['xfacets_test_options'] = array(
		'xfacets_settings' => array(
			'general' => array(
				'product' => array(
					'is_enabled'  => true,
					'filter_mode' => 'wp-query',
				),
			),
		),
	);
	$engine          = xfacets_test_install_engine();
	$hooks           = new XFacets_Indexer_Hooks( $indexable );
	$wpdb->queries   = array();
	$wpdb->row_count = XFacets_Indexer_Hooks::TERM_FANOUT_LIMIT + 5;

	$check( ! XFacets_Indexer_Hooks::has_managed_sync_target(), 'Free mode without a slot has no managed sync target' );
	$check( false === $hooks->add_to_sync_queue( 42 ), 'Free mode declines queueing products for sync' );
	$check( false === $hooks->add_to_delete_sync_queue( 42 ), 'Free mode declines queueing deletes for sync' );
	$hooks->update_term__sync_posts( 7, 7, 'product_cat' );
	$hooks->sync_queue();

	$check( empty( $wpdb->queries ), 'Free mode runs zero term fan-out SQL queries' );
	$check( empty( $sync_state->get_stale_state()['stale'] ), 'Free mode never marks an ES index stale' );
	$check( empty( $engine->batches ), 'Free mode never flushes incremental batches' );

	echo "\n" . ( $failures > 0 ? "{$failures} failing checks\n" : "all checks passed\n" );

	exit( $failures > 0 ? 1 : 0 );
}

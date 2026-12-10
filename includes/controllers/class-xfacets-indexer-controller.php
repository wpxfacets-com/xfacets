<?php

use XFacets\Indexables\XFacets_Product_Indexable;
use XFacets\Models\XFacets_Sync_Batch_Result;

defined( 'ABSPATH' ) || exit;

/**
 * The product indexing/reindexing engine.
 *
 * Owns the reindex session: starting it, advancing it one batch at a time, and persisting its
 * progress through `XFacets_Sync_State` (the `xfacets_sync` option).
 *
 * Constructing this class has no side effects — no WP hooks, no `wp_ajax_*` actions, no HTTP.
 * That is deliberate and load-bearing: the drivers are wired in `XFacets::includes()` and call
 * into the engine, never the reverse. Today the drivers are `XFacets_Indexer_Hooks` (sync on
 * save) and `XFacets_Sync_Ajax_Controller` (the wp-admin Sync screen); a WP-CLI driver is next.
 *
 * Two rules keep that workable, and breaking either forces `defined( 'WP_CLI' )` special cases
 * into the middle of the engine:
 *
 * - No capability or nonce checks here. Under WP-CLI there is no current user and
 *   `manage_options` is false; authorisation belongs to whichever driver has a request to
 *   authorise.
 * - No user-facing strings here. The engine returns data; drivers translate for their own
 *   audience (wp-admin does, CLI output does not).
 */
class XFacets_Indexer_Controller {
	/**
	 * Number of items indexed per batch when the site has no stored `es.sync_batch_size`.
	 *
	 * Batch size is a property of the indexing engine, not of the settings screen, so this
	 * constant is the single source every caller reads — the settings defaults, the settings
	 * form fallback, the disconnect/deactivate resets, the Sync page, and the admin JS. It used
	 * to be seven separate `100` literals that drifted independently.
	 *
	 * The AJAX driver processes one batch per `admin-ajax.php` request, so a batch has to finish
	 * inside the host's `max_execution_time`; the CLI driver has no such ceiling. If those two
	 * requirements ever stop agreeing on one number, split this into a per-driver default rather
	 * than picking a value that is wrong for both.
	 *
	 * @var int
	 */
	const DEFAULT_BATCH_SIZE = 300;

	/**
	 * Option guarding "only one batch runs at a time".
	 *
	 * Inserted with `add_option()`, which is atomic, so two processes cannot both believe they
	 * hold it. It used to live in `XFacets_Sync_Ajax_Controller`, which meant only that driver
	 * respected it; the moment a second driver existed, the guarantee was gone.
	 *
	 * @var string
	 */
	const LOCK_OPTION = '_xfacets_sync_batch_lock';

	/**
	 * Floor for how long a held lock is trusted before it is treated as abandoned.
	 *
	 * The real TTL scales with observed batch duration — see `get_lock_ttl()`. A fixed window is
	 * wrong in both directions: too long and a crashed process wedges the site until someone
	 * deletes an option by hand; too short and a legitimately slow batch has its lock stolen
	 * mid-write, which is how two workers end up at the same offset.
	 *
	 * @var int
	 */
	const LOCK_MIN_TTL = 120;

	/**
	 * The single instance of the class.
	 *
	 * @var XFacets_Indexer_Controller
	 */
	protected static $_instance = null;

	/** @var XFacets_Product_Indexable  */
	private $product_indexable;

	/** @var XFacets_Sync_State */
	private $sync_state;

	/** @var XFacets_Index_Slot_API_Client|null */
	private $slot_api_client;

	/** @var XFacets_Product_Transport_Selector|null */
	private $product_transport;

	/**
	 * Main XFacets Instance.
	 *
	 * Ensures only one instance of XFacets_Indexer_Controller is loaded or can be loaded.
	 *
	 * @static
	 * @return XFacets_Indexer_Controller - Main instance.
	 */
	public static function instance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	public function __construct( $slot_api_client = null, $product_transport = null ) {
		$this->product_indexable = xfacets_factory_create_indexable( 'product' );
		$this->sync_state        = new XFacets_Sync_State();
		$this->slot_api_client   = $slot_api_client;
		$this->product_transport = $product_transport;
	}

	/** Resolve the selector lazily so constructing the engine remains side-effect free. */
	private function product_transport() {
		if ( null === $this->product_transport && function_exists( 'xfacets' ) ) {
			$app       = xfacets();
			$services  = is_object( $app ) ? get_object_vars( $app ) : array();
			$transport = $services['product_transport'] ?? null;
			if ( is_object( $transport ) ) {
				$this->product_transport = $transport;
			}
		}

		return $this->product_transport;
	}

	/** Build the signed control-plane client only when a product operation needs it. */
	private function slot_api_client() {
		if ( null === $this->slot_api_client ) {
			$this->slot_api_client = new XFacets_Index_Slot_API_Client();
		}

		return $this->slot_api_client;
	}

	/**
	 * Index products queued by save/update hooks through the managed gateway.
	 *
	 * The gateway decides plan limits inside its quota transaction: an existing document may always
	 * be updated, a new document over the subscription-wide limit is refused per item, and a count
	 * it cannot read fails the whole request closed. Without the semantic gateway transport nothing
	 * is written.
	 *
	 * Returns the same `XFacets_Sync_Batch_Result` a full-reindex batch does, so `wp xfacets index
	 * item` can report an outcome the same way the reindex does. Items refused by the plan limit
	 * come back as `blocked`, not `failed`: nothing went wrong, the site is at its entitlement.
	 *
	 * @param int[] $items_ids Product IDs queued for incremental indexing.
	 * @return XFacets_Sync_Batch_Result
	 */
	public function sync_incremental_items( $items_ids ) {
		$items_ids = $this->product_indexable->normalize_item_ids( $items_ids );
		if ( empty( $items_ids ) ) {
			return new XFacets_Sync_Batch_Result( array( 'done' => true ) );
		}

		// Gateway writes are guarded by its mapping contract and quota transaction on the VPS.
		// Running the direct `_meta`, `_count` and single-document probes here would both mix
		// transports and duplicate a weaker client-side quota decision.
		$transport = $this->product_transport();
		if ( $transport && $transport->uses_gateway() ) {
			$outcome = $this->summarise_gateway_incremental(
				$items_ids,
				$this->product_indexable->index_items( $items_ids )
			);

			return new XFacets_Sync_Batch_Result(
				array(
					'processed' => count( $items_ids ),
					'succeeded' => $outcome['succeeded'],
					'failed'    => $outcome['failed'],
					'blocked'   => $outcome['blocked'],
					'errors'    => $outcome['errors'],
					'done'      => true,
				)
			);
		}

		return $this->incremental_failure( $items_ids, __( 'The managed gateway transport is unavailable.', 'xfacets' ) );
	}

	/**
	 * Preserve plan-limit refusals as a non-failure after the gateway enforces shared quota.
	 *
	 * @param int[]          $items_ids IDs submitted to the semantic gateway.
	 * @param array|WP_Error $return    Semantic index response.
	 * @return array{succeeded:int,failed:int,blocked:int,errors:string[]}
	 */
	private function summarise_gateway_incremental( array $items_ids, $return ) {
		if ( is_wp_error( $return ) ) {
			return array(
				'succeeded' => 0,
				'failed'    => count( $items_ids ),
				'blocked'   => 0,
				'errors'    => $return->get_error_messages(),
			);
		}

		$failed_objects = $this->product_transport()->extract_index_errors( $return );
		$blocked        = 0;
		$errors         = array();
		foreach ( $failed_objects as $object ) {
			if ( 'product_limit_reached' === (string) ( $object['type'] ?? '' ) ) {
				++$blocked;
				continue;
			}
			$errors[] = $object['id'] . ' (product): [' . $object['type'] . '] ' . $object['reason'];
		}

		$failed = count( $errors );
		return array(
			'succeeded' => count( $items_ids ) - $blocked - $failed,
			'failed'    => $failed,
			'blocked'   => $blocked,
			'errors'    => $errors,
		);
	}

	/** Convert a fail-closed refusal into the normal incremental batch contract. */
	private function incremental_failure( array $items_ids, $message ) {
		return new XFacets_Sync_Batch_Result(
			array(
				'processed' => count( $items_ids ),
				'failed'    => count( $items_ids ),
				'errors'    => array( (string) $message ),
				'done'      => true,
			)
		);
	}

	/**
	 * Get the current sync/reindex progress. Proxies to `XFacets_Sync_State::get_sync_log()`.
	 *
	 * @param bool $force_db Bypass any in-memory/object cache and read straight from `wp_options`.
	 *
	 * @return array
	 */
	public function get_sync_log( $force_db = false ) {
		return $this->sync_state->get_sync_log( $force_db );
	}

	/**
	 * Persist sync/reindex progress. Proxies to `XFacets_Sync_State::set_sync_log()`.
	 *
	 * @param array $data   Sync log data to store.
	 * @param bool  $append Merge with the existing log instead of replacing it. Default true.
	 *
	 * @return void
	 */
	public function set_sync_log( $data, $append = true ) {
		$this->sync_state->set_sync_log( $data, $append );
	}

	/**
	 * Clear the stored sync/reindex progress. Proxies to `XFacets_Sync_State::clear_sync_log()`.
	 *
	 * @return bool
	 */
	public function clear_sync_log() {
		return $this->sync_state->clear_sync_log();
	}

	/**
	 * Start a fresh reindex: resets the sync log, deletes and recreates the ES index
	 * (`put_mapping()`), and records the total item count to sync.
	 *
	 * Refuses when another session is already live, unless `force` is passed. This used to be the
	 * opposite: the AJAX driver deleted the batch lock unconditionally and started over, so a
	 * second browser tab — or, once CLI exists, an operator at a shell — would call
	 * `put_mapping()`, which deletes the index out from under the running reindex. Both drivers
	 * then wrote to the same session at different offsets and the result looked healthy.
	 *
	 * @param string     $indexable Indexable type key (e.g. `'product'`).
	 * @param array|bool $args {
	 *    Optional. A bool is accepted as `only_remaining` for older callers.
	 *
	 *     @type string $driver         `ajax` or `cli`. Recorded on the session.
	 *     @type string $owner          Identifies the process, e.g. `cli:12345`.
	 *     @type bool   $force          Take over a session that still looks live. Default false.
	 *     @type bool   $only_remaining Currently has no effect; see `get_items_to_sync()`.
	 * }
	 *
	 * @return true|\WP_Error True once the session is started, `WP_Error` when one is already live.
	 */
	public function start_sync( $indexable, $args = array() ) {
		if ( 'product' !== strtolower( (string) $indexable ) || ! class_exists( 'XFacets_Index_Slot_Datastore' ) ) {
			return $this->start_admitted_sync( $indexable, $args );
		}

		// A product reindex is admitted under the same lock as explicit environment actions, so a
		// disconnect either sees this session running or wins first and this start finds no slot.
		$store = XFacets_Index_Slot_Datastore::instance();
		if ( ! $store->acquire_lock() ) {
			return new WP_Error(
				'xfacets_index_slot_action_in_progress',
				__( 'An environment change is in progress. Try again when it has finished.', 'xfacets' ),
				array( 'status' => 409 )
			);
		}
		try {
			XFacets_Index_Slot_Datastore::reset_memo();

			return $this->start_admitted_sync( $indexable, $args, $store );
		} finally {
			$store->release_lock();
		}
	}

	/**
	 * Start a reindex once admitted. See start_sync().
	 *
	 * Under the environment lock (`$store`), every step that could disturb a newer actor first
	 * verifies that this one still holds the lock: quota and catalogue calls can outlive it. The
	 * running session is written in one fenced statement before anything else is reset, so an
	 * actor that lost the lock neither cancels, clears or overwrites a newer session nor prepares
	 * the index.
	 *
	 * @param string                            $indexable Indexable type key.
	 * @param array|bool                        $args      See start_sync().
	 * @param XFacets_Index_Slot_Datastore|null $store     Environment lock this start holds, if any.
	 *
	 * @return true|\WP_Error
	 */
	private function start_admitted_sync( $indexable, $args, $store = null ) {
		if ( ! is_array( $args ) ) {
			$args = array( 'only_remaining' => (bool) $args );
		}

		$is_product              = 'product' === strtolower( (string) $indexable );
		$assignment_class_loaded = class_exists( '\\XFacets\\Indexables\\XFacets_Index_Slot_Assignment' );
		$assignment              = $is_product && $assignment_class_loaded
			? \XFacets\Indexables\XFacets_Index_Slot_Assignment::current()
			: null;
		if ( $is_product && $assignment_class_loaded && ! $assignment ) {
			return new WP_Error(
				'xfacets_index_slot_assignment_required',
				__( 'Select an Environment / Index slot in XFacets Settings before rebuilding the product index.', 'xfacets' )
			);
		}

		$args          = wp_parse_args(
			$args,
			array(
				'driver'         => 'ajax',
				'owner'          => '',
				'force'          => false,
				'only_remaining' => false,
			)
		);
		$previous_sync = $this->get_sync_log( true );

		if ( empty( $args['force'] ) ) {
			$live = $this->get_live_session();
			if ( $live ) {
				return new WP_Error(
					'sync_already_running',
					sprintf(
						/* translators: 1: driver name, 2: number of products already processed. */
						__( 'A re-index started by %1$s is still running (%2$s products processed). Wait for it to finish, cancel it, or force a restart.', 'xfacets' ),
						$live['driver'] ?: __( 'another process', 'xfacets' ),
						number_format_i18n( (int) $live['offset'] )
					),
					array( 'session' => $live )
				);
			}
		}

		// The stale marker is deliberately *not* cleared here. It used to be, on the reasoning
		// that a full reindex is exactly the work it was asking for — but starting that work is
		// not finishing it. A mapping rejected two lines below, or a batch that fails halfway,
		// left the marker gone and the index empty or half-populated, with nothing left to say
		// so. It is cleared when the session actually completes without errors.
		$now_time = date_create( 'now', wp_timezone() );
		$settings = get_option( 'xfacets_settings' );
		$limit    = $settings['es']['sync_batch_size'] ?? self::DEFAULT_BATCH_SIZE;

		/**
		 * Filters the batch size of one full-sync session.
		 *
		 * Read once when a session starts, so a driver can override the stored setting for one run
		 * (`wp xfacets index rebuild --batch-size=50` on a memory-starved host) without writing to
		 * `xfacets_settings`. The result is cast to int with a minimum of 1. The product transport still
		 * splits each batch into smaller gateway write requests.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 0.1.0 10f30eb4
		 *
		 * @param int    $limit  Items per batch. Default: the stored setting, else 300.
		 * @param string $driver Driver starting the session: `ajax` or `cli`.
		 * @return int Items per batch.
		 */
		$limit = max( 1, (int) apply_filters( 'xfacets_sync_batch_size', (int) $limit, $args['driver'] ) );
		// Deliberately not forced. Forcing here fired a `wp_remote_request` with a 30-second
		// timeout inside `start_sync()`, so on a host with restricted outbound HTTP, clicking
		// Start hung for half a minute before anything happened — and a CLI run stalled the same
		// way with no explanation. It also deleted the transient that the Sync screen's own
		// `xfacets_get_index_entitlement` call had just refreshed, making that call pointless.
		//
		// Refreshing the entitlement is a driver's job: the Sync screen does it once the page is
		// interactive, and `wp xfacets index rebuild` does it before starting, where the wait can
		// be explained. The engine reads the last known value.
		$max_indexed_products = XFacets_Control_Plane_Client::get_max_indexed_products();
		$index_capacity       = 0;
		$quota_limited        = false;
		$language_manifest    = null;
		if ( $is_product && $assignment_class_loaded ) {
			// Discover and attribute the complete catalogue before reserving quota or making the
			// one-way mode transition. Ambient admin/CLI language must never shrink this total.
			$language_manifest = xfacets_get_catalog_language_manifest();
			if ( is_wp_error( $language_manifest ) ) {
				return $language_manifest;
			}
			if ( ! class_exists( 'XFacets_Index_Slot_API_Client' ) ) {
				return new WP_Error(
					'xfacets_index_quota_client_unavailable',
					__( 'The managed index quota client is unavailable.', 'xfacets' )
				);
			}

			$desired_products = array_sum( array_map( static fn( $entry ) => (int) ( $entry['eligible_products'] ?? 0 ), $language_manifest ) );
			$quota            = $this->slot_api_client()->reserve_quota( $assignment, 'full_sync', max( 0, $desired_products ) );
			if ( is_wp_error( $quota ) ) {
				return $quota;
			}

			$max_indexed_products = (int) $quota['total_limit'];
			$quota_limited        = (bool) $quota['limited'];
			$index_capacity       = $quota_limited ? (int) $quota['slot_capacity'] : 0;
		}

		if ( $store && ! $store->owns_lock() ) {
			return $this->environment_lock_lost();
		}

		// A forced takeover must close the previous staged gateway session before erasing its
		// identifier locally. Otherwise the next `sync/start` is refused as a conflicting live
		// session while WordPress has already forgotten the only token capable of cancelling it.
		if (
			! empty( $args['force'] )
			&& 'language_partitions_v1' === ( $previous_sync['index_mode'] ?? '' )
			&& ! empty( $previous_sync['gateway_session_id'] )
		) {
			$transport = $this->product_transport();
			if ( ! $transport || ! method_exists( $transport, 'cancel_full_sync' ) ) {
				return new WP_Error( 'xfacets_language_sync_cancel_unavailable', __( 'The previous language sync session could not be cancelled.', 'xfacets' ) );
			}
			$cancelled = $transport->cancel_full_sync( $previous_sync['gateway_session_id'] );
			if ( is_wp_error( $cancelled ) ) {
				return $cancelled;
			}
		}

		// Taking over means the previous holder's lock is meaningless. This is the only place
		// that may drop someone else's lock, and only behind an explicit `force`. Quota is
		// authorized first so a control-plane outage cannot destroy a live session or index.
		// Under the environment lock the fresh session is written fenced first, below.
		if ( ! $store ) {
			$this->release_batch_lock();
			$this->clear_sync_log();
		}

		$sync['offset']               = 0;
		$sync['limit']                = $limit;
		$sync['indexable']            = $indexable;
		$sync['only_remaining']       = $args['only_remaining'];
		$sync['running']              = true;
		$sync['max_indexed_products'] = $max_indexed_products;
		$sync['index_capacity']       = $index_capacity;
		$sync['quota_limited']        = $quota_limited;
		$sync['driver']               = (string) $args['driver'];
		$sync['owner']                = (string) $args['owner'];
		$sync['heartbeat']            = time();
		if ( is_array( $language_manifest ) ) {
			$sync['language_manifest'] = $language_manifest;
		}

		$sync['start_time']      = microtime( true );
		$sync['start_date_time'] = $now_time->format( DATE_ATOM );

		$sync = shortcode_atts( $this->sync_state->get_default_sync_args(), $sync );

		if ( $store ) {
			if ( ! $this->sync_state->set_sync_log_fenced( $store, $sync, false ) ) {
				return $this->environment_lock_lost();
			}
			$this->release_batch_lock();
		} else {
			$this->set_sync_log( $sync, false );
		}

		if ( $store && ! $store->owns_lock() ) {
			return $this->environment_lock_lost();
		}
		$prepared = $this->put_mapping( $store );

		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		if ( is_array( $prepared ) && 'language_partitions_v1' === ( $prepared['index_mode'] ?? '' ) ) {
			$partitioned = array(
				'index_mode'         => 'language_partitions_v1',
				'manifest_revision'  => (int) $prepared['manifest_revision'],
				'language_manifest'  => $prepared['language_manifest'],
				'language_cursor'    => 0,
				'language_offset'    => 0,
				'gateway_session_id' => $prepared['gateway_session_id'],
			);
			if ( ! $this->write_sync_log( $partitioned, $store ) ) {
				return $this->environment_lock_lost();
			}
		}
		$sync = $this->get_sync_log();

		$query = $this->get_items_to_sync( $store );
		// A partition query may advance the language cursor before returning its first batch.
		$sync = $this->get_sync_log( true );
		if ( isset( $query['error'] ) && is_wp_error( $query['error'] ) ) {
			// A start that lost the lock leaves the session, and its gateway staging, to its successor.
			if ( $store && ! $store->owns_lock() ) {
				return $this->environment_lock_lost();
			}
			if ( 'language_partitions_v1' === ( $sync['index_mode'] ?? '' ) && ! empty( $sync['gateway_session_id'] ) ) {
				$transport = $this->product_transport();
				if ( $transport && method_exists( $transport, 'cancel_full_sync' ) ) {
					$transport->cancel_full_sync( $sync['gateway_session_id'] );
				}
			}
			if ( ! $this->abort_sync( $query['error']->get_error_message(), $store ) ) {
				return $this->environment_lock_lost();
			}
			return $query['error'];
		}
		if ( $query['total'] > 0 ) {
			$sync['totals']['total'] = $query['total'];
		}
		if ( ! $this->write_sync_log( $sync, $store ) ) {
			return $this->environment_lock_lost();
		}

		return true;
	}

	/**
	 * Merge into the sync log. Inside a start admission (`$store`) the write is fenced and refused
	 * once the environment lock is lost, so a successor's session is never touched; every other
	 * caller keeps the ordinary option write.
	 *
	 * @param array                             $data  Sync log data to merge.
	 * @param XFacets_Index_Slot_Datastore|null $store Environment lock of the admitting start, if any.
	 * @return bool Whether the data was written.
	 */
	private function write_sync_log( $data, $store = null ) {
		if ( ! $store ) {
			$this->set_sync_log( $data );
			return true;
		}

		return $this->sync_state->set_sync_log_fenced( $store, $data );
	}

	/** A product start that lost the environment lock stops before touching a newer actor's state. */
	private function environment_lock_lost() {
		return new WP_Error(
			'xfacets_index_slot_fence_lost',
			__( 'The product sync start lost its environment lock and stopped. Reload and start it again.', 'xfacets' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Stop the running session after the current batch finishes.
	 *
	 * The in-flight batch is deliberately allowed to complete: interrupting a `_bulk` write mid
	 * flight would leave the session's offset disagreeing with what is actually in the index.
	 *
	 * @return array The updated session.
	 */
	public function cancel_sync() {
		$current = $this->get_sync_log();
		if ( 'language_partitions_v1' === ( $current['index_mode'] ?? '' ) && ! empty( $current['gateway_session_id'] ) ) {
			$transport = $this->product_transport();
			if ( $transport && method_exists( $transport, 'cancel_full_sync' ) ) {
				$transport->cancel_full_sync( $current['gateway_session_id'] );
			}
		}
		$this->set_sync_log( array( 'running' => false ) );

		return $this->get_sync_log( true );
	}

	/**
	 * Return the running session if it still looks alive, or false.
	 *
	 * "Alive" means flagged as running *and* recently heard from. A session whose heartbeat has
	 * been quiet for longer than the lock TTL is assumed abandoned — a killed CLI process, or a
	 * browser tab closed mid-reindex — and must not block the next attempt forever.
	 *
	 * @return array|false
	 */
	public function get_live_session() {
		$sync = $this->get_sync_log( true );

		if ( empty( $sync['running'] ) ) {
			return false;
		}

		$heartbeat = (int) $sync['heartbeat'];

		// Sessions written before ownership existed have no heartbeat. Treat them as live so an
		// upgrade mid-reindex does not silently allow a second one.
		if ( ! $heartbeat ) {
			return $sync;
		}

		return ( $heartbeat > time() - $this->get_lock_ttl( $sync ) ) ? $sync : false;
	}

	/**
	 * How long a lock or heartbeat is trusted, in seconds.
	 *
	 * Three times the last observed batch duration, floored at `LOCK_MIN_TTL`. A 300-product
	 * batch against a cold Elasticsearch can comfortably exceed a fixed two-minute window, and a
	 * lock that expires while its owner is still writing is worse than no lock at all.
	 *
	 * @param array|null $sync Session to read the batch duration from. Fetched when omitted.
	 *
	 * @return int
	 */
	private function get_lock_ttl( $sync = null ) {
		$sync     = is_array( $sync ) ? $sync : $this->get_sync_log();
		$observed = (int) ceil( (float) ( $sync['last_batch_duration'] ?? 0 ) * 3 );

		return max( self::LOCK_MIN_TTL, $observed );
	}

	/**
	 * Take the batch lock, or fail if someone else holds a fresh one.
	 *
	 * `add_option()` is the atomic part: it fails if the row already exists, so two processes
	 * racing here cannot both succeed.
	 *
	 * @param string $owner Identifies the caller, for the error message when it is refused.
	 *
	 * @return bool
	 */
	private function acquire_batch_lock( $owner = '' ) {
		$lock = get_option( self::LOCK_OPTION, false );

		if ( $lock ) {
			$held_at = is_array( $lock ) ? (int) ( $lock['at'] ?? 0 ) : (int) $lock;

			if ( $held_at && $held_at > time() - $this->get_lock_ttl() ) {
				return false;
			}

			// Stale. The holder is gone or wedged; reclaim it.
			delete_option( self::LOCK_OPTION );
		}

		return add_option(
			self::LOCK_OPTION,
			array(
				'at'    => time(),
				'owner' => (string) $owner,
			),
			'',
			false
		);
	}

	/**
	 * Release the batch lock.
	 *
	 * @return bool
	 */
	private function release_batch_lock() {
		return delete_option( self::LOCK_OPTION );
	}

	/**
	 * Sync the next batch of items to Elasticsearch, advancing the sync log's offset.
	 * Called repeatedly (via AJAX polling from `sync.js`) until the reindex is done.
	 *
	 * The batch lock is taken and released here rather than by the caller. Drivers poll this from
	 * separate processes — two browser tabs, or a shell alongside an open Sync screen — and a
	 * guarantee that each driver has to remember to honour is not a guarantee.
	 *
	 * Returns a `XFacets_Sync_Batch_Result` rather than Elasticsearch's raw `_bulk` payload, so
	 * callers do not have to re-read the session to find out what happened, and the engine does
	 * not have to know how any particular driver wants to phrase it.
	 *
	 * @param string $indexable Indexable type key that must match the one `start_sync()` was called with.
	 * @param string $owner     Optional. Identifies the caller for lock diagnostics.
	 *
	 * @return XFacets_Sync_Batch_Result|\WP_Error Batch outcome, or a `WP_Error` if no sync is
	 *                                running, a different indexable is already syncing, or
	 *                                another process is mid-batch (code `locked` — retry).
	 */
	public function sync_next_batch_to_cache_server( $indexable, $owner = '' ) {

		$current_sync = $this->get_sync_log();
		if ( ! $current_sync['running'] ) {
			return new WP_Error( 'not_running', __( 'Please start the sync before.', 'xfacets' ) );
		} elseif ( $current_sync['indexable'] != $indexable ) {
			/* translators: %s: indexable type name (e.g. product). */
			return new WP_Error( 'already_running', sprintf( __( 'There is a sync running for %s. Please wait for it to finish or abort it before you start a new sync.', 'xfacets' ), $indexable ) );
		}

		if ( ! $this->acquire_batch_lock( $owner ) ) {
			return new WP_Error( 'locked', __( 'Another process is already indexing a batch.', 'xfacets' ) );
		}

		$batch_started = microtime( true );

		try {
			// Re-read after taking the lock: whoever held it may have advanced the offset while
			// this process was waiting, and working from the pre-lock copy would redo their batch.
			$current_sync = $this->get_sync_log( true );
			if ( 'language_partitions_v1' !== ( $current_sync['index_mode'] ?? '' ) ) {
				return new WP_Error( 'xfacets_sync_upgrade_required', __( 'Start a new full sync before continuing this saved session.', 'xfacets' ) );
			}

			$query = $this->get_items_to_sync();
			// Preserve a language transition persisted while selecting the next batch.
			$current_sync = $this->get_sync_log( true );
			if ( isset( $query['error'] ) && is_wp_error( $query['error'] ) ) {
				if ( 'language_partitions_v1' === ( $current_sync['index_mode'] ?? '' ) && ! empty( $current_sync['gateway_session_id'] ) ) {
					$transport = $this->product_transport();
					if ( $transport && method_exists( $transport, 'cancel_full_sync' ) ) {
						$transport->cancel_full_sync( $current_sync['gateway_session_id'] );
					}
				}
				$this->abort_sync( $query['error']->get_error_message() );
				return $query['error'];
			}
			if ( $query['total'] > 0 ) {
				$current_sync['totals']['total'] = $query['total'];
			}
			$this->set_sync_log( $current_sync );

			$outcome      = $query['items']
				? $this->sync_items( $query['items'] )
				: array(
					'succeeded' => 0,
					'failed'    => 0,
					'errors'    => array(),
				);
			$current_sync = $this->get_sync_log( true );

			$done     = empty( $query['items'] ) || (int) $current_sync['offset'] >= (int) $current_sync['totals']['total'];
			$duration = microtime( true ) - $batch_started;

			$this->set_sync_log(
				array(
					'heartbeat'           => time(),
					'last_batch_duration' => $duration,
				)
			);

			if ( $done && 'language_partitions_v1' === ( $current_sync['index_mode'] ?? '' ) ) {
				$transport = $this->product_transport();
				if ( empty( $current_sync['totals']['errors'] ) ) {
					$completed = $transport && method_exists( $transport, 'complete_full_sync' )
						? $transport->complete_full_sync( $current_sync )
						: new WP_Error( 'xfacets_language_sync_commit_unavailable', __( 'The language sync commit operation is unavailable.', 'xfacets' ) );
					if ( is_wp_error( $completed ) ) {
						$current_sync['totals']['errors'][] = $completed->get_error_message();
						$this->set_sync_log( $current_sync );
						if ( $transport && method_exists( $transport, 'cancel_full_sync' ) ) {
							$transport->cancel_full_sync( $current_sync['gateway_session_id'] );
						}
					}
				} elseif ( $transport && method_exists( $transport, 'cancel_full_sync' ) ) {
					$transport->cancel_full_sync( $current_sync['gateway_session_id'] );
				}
			}

			$after = $this->sync_state->update_sync_log_time_spent( $done );

			// The one point at which the index is known to be both complete and built from the
			// current mapping. Clearing the marker any earlier — at the start of the reindex,
			// where it used to happen — meant a run that died halfway left no trace that the
			// index still needed rebuilding.
			if ( $done && empty( $after['totals']['errors'] ) ) {
				$this->sync_state->clear_index_stale();
			}

			return new XFacets_Sync_Batch_Result(
				array(
					'processed' => count( $query['items'] ),
					'succeeded' => $outcome['succeeded'],
					'failed'    => $outcome['failed'],
					'errors'    => $outcome['errors'],
					'offset'    => (int) $after['offset'],
					'total'     => (int) $after['totals']['total'],
					'done'      => (bool) $done,
					'duration'  => $duration,
				)
			);
		} finally {
			// Released even when a batch throws, otherwise one fatal wedges every future reindex
			// until the lock ages out.
			$this->release_batch_lock();
		}
	}

	/**
	 * Select the next bounded batch from the saved language manifest, cursor and language offset.
	 *
	 * @param XFacets_Index_Slot_Datastore|null $store Environment lock of an admitting start, if any.
	 *
	 * @return array Items, aggregate manifest total and an optional typed error.
	 */
	private function get_items_to_sync( $store = null ) {
		$current_sync = $this->get_sync_log();
		if ( 'language_partitions_v1' !== ( $current_sync['index_mode'] ?? '' ) ) {
			return array(
				'items' => array(),
				'total' => 0,
				'error' => new WP_Error( 'xfacets_sync_upgrade_required', __( 'Start a new full sync before continuing this saved session.', 'xfacets' ) ),
			);
		}
		$manifest        = is_array( $current_sync['language_manifest'] ?? null ) ? array_values( $current_sync['language_manifest'] ) : array();
		$cursor          = (int) ( $current_sync['language_cursor'] ?? 0 );
		$language_offset = (int) ( $current_sync['language_offset'] ?? 0 );
		$limit           = (int) $current_sync['limit'];
		while ( isset( $manifest[ $cursor ] ) ) {
			$language = $manifest[ $cursor ]['language'] ?? '';
			$adapter  = xfacets_get_catalog_language_adapter();
			if ( is_wp_error( $adapter ) ) {
				return array(
					'items' => array(),
					'total' => 0,
					'error' => $adapter,
				);
			}
			$ids = xfacets_get_catalog_language_product_ids( $language, $adapter );
			if ( is_wp_error( $ids ) ) {
				return array(
					'items' => array(),
					'total' => 0,
					'error' => $ids,
				);
			}
			if ( count( $ids ) !== (int) ( $manifest[ $cursor ]['eligible_products'] ?? -1 ) ) {
				return array(
					'items' => array(),
					'total' => 0,
					'error' => new WP_Error( 'xfacets_language_corpus_changed', __( 'The language corpus changed after full-sync preflight. Start the sync again.', 'xfacets' ) ),
				);
			}
			$items = array_slice( $ids, $language_offset, $limit );
			if ( ! empty( $items ) ) {
				if ( ! $this->write_sync_log( array( 'current_language' => $language ), $store ) ) {
					return array(
						'items' => array(),
						'total' => 0,
						'error' => $this->environment_lock_lost(),
					);
				}
				return array(
					'items' => $items,
					'total' => array_sum( array_column( $manifest, 'eligible_products' ) ),
				);
			}
			++$cursor;
			$language_offset = 0;
			if ( ! $this->write_sync_log(
				array(
					'language_cursor' => $cursor,
					'language_offset' => 0,
				),
				$store
			) ) {
				return array(
					'items' => array(),
					'total' => 0,
					'error' => $this->environment_lock_lost(),
				);
			}
		}

		return array(
			'items' => array(),
			'total' => array_sum( array_column( $manifest, 'eligible_products' ) ),
		);
	}

	/**
	 * Bulk-index a batch of items, retrying up to 3 times if any items in the batch failed,
	 * then update the sync log's synced/failed/error totals and advance its offset.
	 *
	 * @param array $items_ids Item IDs to index.
	 *
	 * @return array {
	 *     Outcome for this batch alone; the session's running totals are updated separately.
	 *
	 *     @type int      $succeeded
	 *     @type int      $failed
	 *     @type string[] $errors
	 * }
	 */
	private function sync_items( $items_ids ) {
		$current_sync   = $this->get_sync_log();
		$indexable      = xfacets_factory_create_indexable( $current_sync['indexable'] );
		$total_attempts = 3;

		for ( $attempts = 1; $attempts <= $total_attempts; $attempts++ ) {

			$return = $indexable->index_items( $items_ids );

			$failed_objects = is_wp_error( $return ) ? array() : xfacets()->product_transport->extract_index_errors( $return );

			// If all items were indexed, we don't need to retry
			if ( ! is_wp_error( $return ) && ! count( $failed_objects ) ) {
				break;
			}
		}

		$outcome = $this->summarise_bulk( $items_ids, $return );

		$current_sync['totals']['synced'] += $outcome['succeeded'];
		$current_sync['totals']['failed'] += $outcome['failed'];
		$current_sync['totals']['errors']  = array_merge( $current_sync['totals']['errors'], $outcome['errors'] );
		$current_sync['offset']           += count( $items_ids );
		if ( 'language_partitions_v1' === ( $current_sync['index_mode'] ?? '' ) ) {
			$current_sync['language_offset'] = (int) ( $current_sync['language_offset'] ?? 0 ) + count( $items_ids );
		}
		$this->set_sync_log( $current_sync );

		return $outcome;
	}

	/**
	 * Turn one `index_items()` call into counts both sync paths can report.
	 *
	 * Shared by the full reindex and the incremental path so a bulk failure is described the same
	 * way whichever route produced it — the two used to disagree, and only the reindex counted
	 * per-item failures at all.
	 *
	 * @param array           $items_ids Items that were sent.
	 * @param array|\WP_Error $return    What `index_items()` gave back.
	 *
	 * @return array {
	 *     @type int      $succeeded
	 *     @type int      $failed
	 *     @type string[] $errors
	 * }
	 */
	private function summarise_bulk( $items_ids, $return ) {
		if ( is_wp_error( $return ) ) {
			// The whole request failed, so every item in it is unaccounted for.
			return array(
				'succeeded' => 0,
				'failed'    => count( $items_ids ),
				'errors'    => $return->get_error_messages(),
			);
		}

		$failed_objects = xfacets()->product_transport->extract_index_errors( $return );

		if ( empty( $failed_objects ) ) {
			return array(
				'succeeded' => count( $items_ids ),
				'failed'    => 0,
				'errors'    => array(),
			);
		}

		$errors = array();
		foreach ( $failed_objects as $object ) {
			$errors[] = $object['id'] . ' (product): [' . $object['type'] . '] ' . $object['reason'];
		}

		return array(
			'succeeded' => count( $items_ids ) - count( $failed_objects ),
			'failed'    => count( $failed_objects ),
			'errors'    => $errors,
		);
	}

	/**
	 * Ask the gateway to perform the separately authorized reset and semantic sync preparation.
	 * Mapping, synonym target, deletion order, and physical identity stay server-side.
	 *
	 * @param XFacets_Index_Slot_Datastore|null $store Environment lock of the admitting start, if any.
	 *
	 * @return true|\WP_Error True once the new mapping is in place, or the first failure.
	 */
	private function put_mapping( $store = null ) {
		$current_sync = $this->get_sync_log();
		$indexable    = xfacets_factory_create_indexable( $current_sync['indexable'] );
		$transport    = $this->product_transport();
		$result       = $transport
			? $transport->prepare_full_sync( $indexable )
			: new WP_Error( 'xfacets_gateway_transport_missing', __( 'The managed gateway transport is unavailable.', 'xfacets' ) );

		if ( ! is_wp_error( $result ) && ( ! is_array( $result )
			|| 'language_partitions_v1' !== ( $result['index_mode'] ?? null )
			|| ! is_int( $result['manifest_revision'] ?? null ) || 1 > $result['manifest_revision']
			|| ! is_array( $result['language_manifest'] ?? null ) || empty( $result['language_manifest'] ) || ! array_is_list( $result['language_manifest'] )
			|| ! is_string( $result['gateway_session_id'] ?? null ) || '' === $result['gateway_session_id']
		) ) {
			$result = new WP_Error( 'xfacets_gateway_invalid_sync_preparation', __( 'The managed gateway returned an invalid language sync preparation.', 'xfacets' ) );
		}

		if ( is_wp_error( $result ) ) {
			$reason = $result->get_error_message();
			$code   = (string) $result->get_error_code();
			if ( 1 === preg_match( '/^xfacets_gateway_[a-z][a-z0-9_]{0,63}$/', $code ) ) {
				$reason .= ' [' . $code . ']';
			}
			// The preparation may have outlived the environment lock; a successor's session stays.
			if ( ! $this->abort_sync( $reason, $store ) ) {
				return $this->environment_lock_lost();
			}
		}

		return $result;
	}

	/**
	 * Stop a sync that cannot produce a usable index, leaving the reason on the Sync screen.
	 *
	 * @param string                            $reason Message to surface.
	 * @param XFacets_Index_Slot_Datastore|null $store  Environment lock of an admitting start, if any.
	 * @return bool Whether the stop was recorded (false only when an admission lost its lock).
	 */
	private function abort_sync( $reason, $store = null ) {
		$current_sync = $this->get_sync_log( (bool) $store );

		$current_sync['running']            = false;
		$current_sync['done']               = true;
		$current_sync['totals']['errors'][] = sprintf(
			/* translators: %s: reason the index could not be prepared. */
			__( 'Sync stopped: the index could not be prepared. %s', 'xfacets' ),
			$reason
		);

		return $this->write_sync_log( $current_sync, $store );
	}
}

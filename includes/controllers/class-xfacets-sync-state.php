<?php
/**
 * Sync/reindex progress persistence.
 *
 * @package XFacets/Controllers
 */

defined( 'ABSPATH' ) || exit;

/**
 * A small repository over the sync-related options.
 *
 * Two distinct pieces of state live here:
 *
 * - `xfacets_sync` — progress of the currently running (or last completed) full reindex: which
 *   indexable, offset/limit, timing, and running totals (synced/skipped/failed/errors).
 * - `xfacets_index_stale` — a marker that the index is known to be out of date because a change
 *   affected more products than sync-on-save is willing to process inline. See
 *   `XFacets_Indexer_Hooks::update_term__sync_posts()`.
 *
 * @since 1.0.0
 */
class XFacets_Sync_State {

	/**
	 * Option holding the "index is known stale" marker.
	 *
	 * @var string
	 */
	const STALE_OPTION = 'xfacets_index_stale';

	/**
	 * Default/empty sync log shape, merged into whatever is read from/written to the option
	 * so callers always get every key even before a sync has ever run.
	 *
	 * @var array
	 */
	private $default_sync_args = array(
		'indexable'            => false,
		'only_remaining'       => false,
		'running'              => false,
		// Which driver started this session and who is running it — `ajax:<user_id>` or
		// `cli:<pid>`. Without an owner, a session is just a boolean and any driver can trample
		// any other. See `XFacets_Indexer_Controller::start_sync()`.
		'driver'               => '',
		'owner'                => '',
		// Refreshed after every batch. A session whose heartbeat has gone quiet for longer than
		// the lock TTL is treated as abandoned, which is how a killed CLI process or a closed
		// browser tab stops blocking the next reindex.
		'heartbeat'            => 0,
		// Seconds the last batch took. Feeds the adaptive lock TTL: a fixed 120s window is fine
		// for small AJAX batches and far too short for large CLI ones.
		'last_batch_duration'  => 0,
		'put_mapping'          => '',
		'offset'               => 0,
		'limit'                => 0,
		// The entitlement spans all slots; capacity is the share reserved for this index.
		'max_indexed_products' => 0,
		'index_capacity'       => 0,
		'quota_limited'        => false,
		// No mode is inferred for a missing or pre-partition saved log. Preparation binds it.
		'index_mode'           => '',
		'manifest_revision'    => 0,
		'language_manifest'    => array(),
		'language_cursor'      => 0,
		'language_offset'      => 0,
		'gateway_session_id'   => '',
		'start_time'           => 0,
		'start_date_time'      => 0,
		'end_time'             => 0,
		'end_date_time'        => 0,
		'end_time_gmt'         => 0,
		'total_time'           => 0,
		'done'                 => false,
		'totals'               => array(
			'total'      => 0,
			'synced'     => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'total_time' => 0,
			'errors'     => array(),
		),
	);

	/**
	 * Delete the stored sync log entirely.
	 *
	 * @return bool
	 */
	public function clear_sync_log() {
		return delete_option( 'xfacets_sync' );
	}

	/**
	 * Get the current sync log, merged with `$default_sync_args` so every key is always present.
	 *
	 * @param bool $force_db Read the option straight from the DB instead of the object cache
	 *                        (used while polling a running sync, to avoid stale cached values).
	 *
	 * @return array
	 */
	public function get_sync_log( $force_db = false ) {
		$data = array();
		if ( ! $force_db ) {
			$data = get_option( 'xfacets_sync', false );
		} else {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deliberately bypasses options cache while polling a live background sync.
			$res = $wpdb->get_col( "SELECT option_value FROM $wpdb->options WHERE option_name = 'xfacets_sync'" );
			if ( $res ) {
				$data = maybe_unserialize( $res[0] );
			}
		}

		$data = wp_parse_args( $data, $this->default_sync_args );

		return $data;
	}

	/**
	 * Persist sync log data.
	 *
	 * @param array $data   Sync log data to store.
	 * @param bool  $append Merge `$data` into the existing log (default). When false, the
	 *                      existing log is cleared first and `$data` is merged into
	 *                      `$default_sync_args` instead — used by `start_sync()` to begin fresh.
	 *
	 * @return void
	 */
	public function set_sync_log( $data, $append = true ) {

		$existing_data = null;
		if ( ! $append ) {
			delete_option( 'xfacets_sync' );
			$existing_data = $this->default_sync_args;
		} else {
			$existing_data = $this->get_sync_log();
		}

		$data = wp_parse_args( $data, $existing_data );

		update_option( 'xfacets_sync', $data );
	}

	/**
	 * Persist sync log data only while the caller still holds the environment lock.
	 *
	 * Used where a product session is admitted under that lock: the stored bytes the caller read
	 * are replaced in one fenced statement, so an actor that lost the lock (a killed or reconnected
	 * connection) neither starts a session nor overwrites a newer one.
	 *
	 * @param XFacets_Index_Slot_Datastore $store  Datastore whose lock the caller holds.
	 * @param array                        $data   Sync log data to store.
	 * @param bool                         $append Merge into the stored log (default) instead of
	 *                                             the default shape.
	 *
	 * @return bool Whether exactly this log is now stored under the caller's lock.
	 */
	public function set_sync_log_fenced( $store, $data, $append = true ) {
		$row = $store->read( 'xfacets_sync' );
		if ( ! $row['ok'] ) {
			return false;
		}
		$existing = $append && null !== $row['value'] ? @unserialize( $row['value'], array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A corrupt log is replaced by the defaults, as get_sync_log() reads it.
		$value    = serialize( wp_parse_args( $data, wp_parse_args( is_array( $existing ) ? $existing : array(), $this->default_sync_args ) ) );
		$result   = null === $row['value']
			? $store->create( 'xfacets_sync', $value )
			: $store->replace_fenced( 'xfacets_sync', $row['value'], $value );

		return in_array( $result, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true );
	}

	/**
	 * Get the default/empty sync log shape.
	 *
	 * @return array
	 */
	public function get_default_sync_args() {
		return $this->default_sync_args;
	}

	/**
	 * Update the sync log's timing fields (end time, total time spent) after processing a
	 * batch, and mark it done/not-running when the whole sync has completed.
	 *
	 * @param bool $completed Whether the sync has fully finished (no more items to process).
	 *
	 * @return array The updated sync log.
	 */
	public function update_sync_log_time_spent( $completed ) {
		$current_sync = $this->get_sync_log();
		$start_time   = $current_sync['start_time'];

		$end_date_time  = date_create( 'now', wp_timezone() );
		$start_time_sec = (int) $start_time;

		$current_sync['end_date_time']   = $end_date_time->format( DATE_ATOM );
		$current_sync['start_date_time'] = wp_date( DATE_ATOM, $start_time_sec );

		$current_sync['end_time_gmt'] = time();
		$current_sync['total_time']   = microtime( true ) - $start_time;

		if ( $completed ) {
			$current_sync['done']    = true;
			$current_sync['running'] = false;
		}
		$this->set_sync_log( $current_sync );
		return $current_sync;
	}

	/**
	 * Record that the index is known to be out of date.
	 *
	 * Called when a single edit affects more products than sync-on-save will process inline —
	 * renaming a term used by tens of thousands of products, for example. Enumerating those
	 * products would cost more queries than the request can afford, so the work is declined and
	 * the operator is told to run a reindex instead. Silently skipping would leave a stale index
	 * that looks healthy.
	 *
	 * Reasons accumulate rather than overwrite: several large terms may be edited before anyone
	 * gets round to reindexing, and the notice should reflect all of them.
	 *
	 * @param string $reason         Human-readable cause, e.g. a term name.
	 * @param int    $affected_count Number of products left unsynced.
	 *
	 * @return void
	 */
	public function mark_index_stale( $reason, $affected_count ) {
		$state = $this->get_stale_state();

		$state['stale']    = true;
		$state['since']    = $state['since'] ?: time();
		$state['affected'] = (int) $state['affected'] + (int) $affected_count;

		$state['reasons'][] = array(
			'reason'   => (string) $reason,
			'affected' => (int) $affected_count,
			'at'       => time(),
		);

		// The notice only ever shows a summary plus the most recent causes; an unbounded list
		// would grow the option without making the message any more useful.
		$state['reasons'] = array_slice( $state['reasons'], -10 );

		update_option( self::STALE_OPTION, $state, false );
	}

	/**
	 * Get the stale-index marker, always with every key present.
	 *
	 * @return array
	 */
	public function get_stale_state() {
		return wp_parse_args(
			get_option( self::STALE_OPTION, array() ),
			array(
				'stale'    => false,
				'since'    => 0,
				'affected' => 0,
				'reasons'  => array(),
			)
		);
	}

	/**
	 * Clear the stale-index marker. Called when a full reindex starts, since that is exactly the
	 * work the marker was asking for.
	 *
	 * @return bool
	 */
	public function clear_index_stale() {
		return delete_option( self::STALE_OPTION );
	}
}

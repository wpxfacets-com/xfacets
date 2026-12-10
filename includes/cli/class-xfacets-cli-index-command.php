<?php
/**
 * WP-CLI driver for the product reindex.
 *
 * @package XFacets/CLI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage the XFacets product index.
 *
 * The counterpart to `XFacets_Sync_Ajax_Controller`: same engine, same persisted session, driven
 * from a shell instead of a browser. A reindex started here is visible on the wp-admin Sync
 * screen while it runs, and one started there can be finished from here with `--force`.
 *
 * `index` is the noun and the subcommands are the verbs — `wp xfacets index rebuild`, `... status`,
 * `... cancel` — matching `wp post list` / `wp post delete` rather than making `index` itself do
 * something destructive. This class must **not** define `__invoke()`: WP-CLI treats a class with
 * one as a single leaf command and then refuses to route subcommands, which is exactly how
 * `wp xfacets index item 999999` came back with "Too many positional arguments".
 *
 * Output is deliberately **not** translated. WP-CLI core does not translate its output either, and
 * for good reasons that apply doubly to a commercial plugin: a German error string is unsearchable
 * against English documentation, and localised text breaks `grep` in deploy logs. The engine
 * returns data; wp-admin translates it, this does not.
 *
 * @since 1.0.0
 */
class XFacets_CLI_Index_Command {

	/**
	 * Seconds to wait between retries when another process holds the batch lock.
	 *
	 * @var int
	 */
	const LOCK_RETRY_DELAY = 2;

	/**
	 * How many times to retry a locked batch before giving up.
	 *
	 * Generous on purpose: the holder is usually a wp-admin tab mid-batch, and the right response
	 * is to wait it out rather than abandon a reindex that is making progress.
	 *
	 * @var int
	 */
	const LOCK_RETRY_LIMIT = 90;

	/**
	 * Delete the product index and rebuild it from scratch.
	 *
	 * ## OPTIONS
	 *
	 * [--batch-size=<number>]
	 * : Products per batch for this run only. Does not change the stored setting.
	 *
	 * [--force]
	 * : Take over a session that is still running. Destroys its progress and starts again.
	 *
	 * [--show-errors]
	 * : Print every failed product as it happens, instead of a summary at the end.
	 *
	 * [--allow-failures]
	 * : Exit 0 even when products failed to index. By default a run with failures exits non-zero
	 * so a deploy pipeline notices.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     # Rebuild the index, no prompt.
	 *     $ wp xfacets index rebuild --yes
	 *
	 *     # Smaller batches on a memory-starved host.
	 *     $ wp xfacets index rebuild --batch-size=50 --yes
	 *
	 *     # Take over a reindex left running by a closed browser tab.
	 *     $ wp xfacets index rebuild --force --yes
	 *
	 * @subcommand rebuild
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function rebuild( $args, $assoc_args ) {
		$batch_size     = (int) WP_CLI\Utils\get_flag_value( $assoc_args, 'batch-size', 0 );
		$force          = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
		$show_errors    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'show-errors', false );
		$allow_failures = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'allow-failures', false );

		WP_CLI::confirm(
			'This deletes the existing product index and rebuilds it. Searching and filtering will be degraded until it finishes. Continue?',
			$assoc_args
		);

		if ( $batch_size > 0 ) {
			add_filter(
				'xfacets_sync_batch_size',
				static function () use ( $batch_size ) {
					return $batch_size;
				}
			);
		}

		$engine = XFacets_Indexer_Controller::instance();
		$owner  = 'cli:' . getmypid();

		$this->refresh_entitlement();

		$started = $engine->start_sync(
			'product',
			array(
				'driver' => 'cli',
				'owner'  => $owner,
				'force'  => $force,
			)
		);

		if ( is_wp_error( $started ) ) {
			// `--force` only takes over another live local session. It cannot change a refusal
			// from the control plane or gateway, so it is not suggested for those.
			WP_CLI::error(
				'sync_already_running' === $started->get_error_code()
					? $started->get_error_message() . ' Use --force to take it over.'
					: $started->get_error_message()
			);
		}

		$session = $engine->get_sync_log( true );
		$total   = (int) $session['totals']['total'];

		if ( 0 === $total ) {
			WP_CLI::success( 'No products to index. The index was rebuilt empty.' );

			return;
		}

		WP_CLI::log( sprintf( 'Indexing %d products in batches of %d.', $total, (int) $session['limit'] ) );

		$progress  = WP_CLI\Utils\make_progress_bar( 'Indexing', $total );
		$failed    = 0;
		$succeeded = 0;
		$errors    = array();
		$retries   = 0;

		while ( true ) {
			$result = $engine->sync_next_batch_to_cache_server( 'product', $owner );

			if ( is_wp_error( $result ) ) {
				if ( 'locked' === $result->get_error_code() ) {
					if ( ++$retries > self::LOCK_RETRY_LIMIT ) {
						$progress->finish();
						WP_CLI::error( 'Another process has held the batch lock for too long. Aborting.' );
					}

					sleep( self::LOCK_RETRY_DELAY );
					continue;
				}

				// `not_running` here means someone cancelled from wp-admin, or forced a new
				// session on top of this one. Either way this run no longer owns the reindex.
				$progress->finish();

				if ( 'not_running' === $result->get_error_code() ) {
					WP_CLI::error( 'The re-index was cancelled or taken over by another process. The index is incomplete.' );
				}

				WP_CLI::error( $result->get_error_message() );
			}

			$retries    = 0;
			$failed    += $result->failed;
			$succeeded += $result->succeeded;

			if ( $result->errors ) {
				if ( $show_errors ) {
					foreach ( $result->errors as $error ) {
						WP_CLI::warning( $error );
					}
				} else {
					// Keep a bounded sample. A broken mapping fails every product in the
					// catalogue, and printing 50,000 identical lines at the end helps nobody.
					$errors = array_slice( array_merge( $errors, $result->errors ), 0, 10 );
				}
			}

			$progress->tick( $result->processed );

			if ( $result->done ) {
				break;
			}

			// A batch that processed nothing but is not done would spin forever. This should be
			// unreachable; if it happens, stopping beats looping.
			if ( 0 === $result->processed ) {
				$progress->finish();
				WP_CLI::error( 'A batch returned no products but the re-index did not finish. Aborting to avoid a loop.' );
			}

			$this->free_memory();
		}

		$progress->finish();
		$session        = $engine->get_sync_log( true );
		$session_errors = (array) ( $session['totals']['errors'] ?? array() );
		if ( 0 === $failed && $session_errors ) {
			WP_CLI::error( 'All products were processed, but the re-index did not complete. Check `wp xfacets index status` and the sync log.' );
		}

		if ( $errors ) {
			WP_CLI::log( 'First failures:' );
			foreach ( $errors as $error ) {
				WP_CLI::log( '  ' . $error );
			}
			WP_CLI::log( 'Run again with --show-errors to see all of them.' );
		}

		$summary = sprintf( '%d indexed, %d failed.', $succeeded, $failed );

		if ( $failed > 0 && ! $allow_failures ) {
			// Non-zero on purpose. A re-index that "finished" with thousands of failed products
			// must not report success to a deploy pipeline.
			WP_CLI::error( $summary . ' Use --allow-failures to exit 0 anyway.' );
		}

		if ( $failed > 0 ) {
			WP_CLI::warning( $summary );

			return;
		}

		WP_CLI::success( $summary );
	}

	/**
	 * Show the current or last re-index session.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp xfacets index status
	 *     $ wp xfacets index status --format=json
	 *
	 * @subcommand status
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		$engine  = XFacets_Indexer_Controller::instance();
		$session = $engine->get_sync_log( true );
		$live    = $engine->get_live_session();

		if ( ! $session['indexable'] ) {
			WP_CLI::log( 'No re-index has been run on this site yet.' );

			return;
		}

		$total  = (int) $session['totals']['total'];
		$offset = min( (int) $session['offset'], $total );

		$rows = array(
			array(
				'field' => 'state',
				'value' => $this->describe_state( $session, $live ),
			),
			array(
				'field' => 'driver',
				'value' => $session['driver'] ?: 'unknown',
			),
			array(
				'field' => 'owner',
				'value' => $session['owner'] ?: 'unknown',
			),
			array(
				'field' => 'processed',
				'value' => sprintf( '%d / %d', $offset, $total ),
			),
			array(
				'field' => 'indexed',
				'value' => (int) $session['totals']['synced'],
			),
			array(
				'field' => 'failed',
				'value' => (int) $session['totals']['failed'],
			),
			array(
				'field' => 'started',
				'value' => $session['start_date_time'] ?: '-',
			),
			array(
				'field' => 'finished',
				'value' => $session['done'] ? ( $session['end_date_time'] ?: '-' ) : '-',
			),
			array(
				'field' => 'elapsed',
				'value' => sprintf( '%.1fs', (float) $session['total_time'] ),
			),
			array(
				'field' => 'batch_size',
				'value' => (int) $session['limit'],
			),
			array(
				'field' => 'errors',
				'value' => count( (array) $session['totals']['errors'] ),
			),
		);

		WP_CLI\Utils\format_items(
			WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ),
			$rows,
			array( 'field', 'value' )
		);
	}

	/**
	 * Stop a running re-index after its current batch.
	 *
	 * The in-flight batch is allowed to finish. Interrupting a bulk write halfway would leave the
	 * session's offset disagreeing with what is actually in the index.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp xfacets index cancel
	 *
	 * @subcommand cancel
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments (unused).
	 *
	 * @return void
	 */
	public function cancel( $args, $assoc_args ) {
		$engine = XFacets_Indexer_Controller::instance();

		if ( ! $engine->get_live_session() ) {
			WP_CLI::warning( 'No re-index is running.' );

			return;
		}

		$session = $engine->cancel_sync();

		WP_CLI::success(
			sprintf(
				'Re-index cancelled after %d of %d products. The index is incomplete until you run it again.',
				min( (int) $session['offset'], (int) $session['totals']['total'] ),
				(int) $session['totals']['total']
			)
		);
	}

	/**
	 * Index specific products, without rebuilding the whole index.
	 *
	 * Uses the same path as sync-on-save, so the plan's indexed-product entitlement applies:
	 * products that would exceed it are reported as blocked rather than failed.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more product IDs.
	 *
	 * [--show-errors]
	 * : Print every failure instead of a summary.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp xfacets index item 412 918
	 *
	 * @subcommand item
	 *
	 * @param array $args       Product IDs.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function item( $args, $assoc_args ) {
		$ids = array_values( array_filter( array_map( 'absint', $args ) ) );

		if ( empty( $ids ) ) {
			WP_CLI::error( 'Give at least one numeric product ID.' );
		}

		$result = XFacets_Indexer_Controller::instance()->sync_incremental_items( $ids );

		if ( $result->errors ) {
			$shown = WP_CLI\Utils\get_flag_value( $assoc_args, 'show-errors', false )
				? $result->errors
				: array_slice( $result->errors, 0, 10 );

			foreach ( $shown as $error ) {
				WP_CLI::warning( $error );
			}
		}

		if ( $result->blocked > 0 ) {
			WP_CLI::warning(
				sprintf(
					'%d product(s) were not indexed because this site is at its plan limit.',
					$result->blocked
				)
			);
		}

		if ( 0 === $result->processed && 0 === $result->blocked ) {
			WP_CLI::warning( 'None of those IDs resolved to an indexable product.' );

			return;
		}

		$summary = sprintf( '%d indexed, %d failed.', $result->succeeded, $result->failed );

		if ( $result->has_failures() ) {
			WP_CLI::error( $summary );
		}

		WP_CLI::success( $summary );
	}

	/**
	 * Refuse direct product-index deletion.
	 *
	 * The managed gateway owns the product index and exposes no direct delete. The command stays
	 * registered so existing scripts get an explicit error that names the supported confirmed
	 * reset instead of an unknown-command failure.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Accepted so existing scripts reach the explicit refusal. Nothing is deleted.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp xfacets index delete
	 *
	 * @subcommand delete
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments (unused).
	 *
	 * @return void
	 */
	public function delete( $args, $assoc_args ) {
		if ( XFacets_Indexer_Controller::instance()->get_live_session() ) {
			WP_CLI::error( 'A re-index is running. Cancel it first with: wp xfacets index cancel' );
		}

		WP_CLI::error( 'The managed gateway does not allow direct index deletion. Use the confirmed reset action in the WPXFacets dashboard.' );
	}

	/**
	 * Refresh the indexed-product entitlement before starting, and say what it is.
	 *
	 * The engine reads the last known value rather than asking wpxfacets.com, because that call
	 * carries a 30-second timeout and blocking `start_sync()` on it made both drivers appear to
	 * hang. Doing it here instead means the wait is announced, and a stale cap does not silently
	 * decide how much of the catalogue gets indexed.
	 *
	 * Never fatal. A subscriptions API that cannot be reached leaves the stored value in place;
	 * an unknown entitlement must not stop someone re-indexing their own products.
	 *
	 * @return void
	 */
	private function refresh_entitlement() {
		WP_CLI::log( 'Checking the plan entitlement...' );

		$limit = XFacets_Control_Plane_Client::get_max_indexed_products( true );

		if ( 0 < $limit ) {
			WP_CLI::log( sprintf( 'This site may index up to %d products.', $limit ) );

			return;
		}

		// Zero is "no code-enforced cap". That is the correct reading both for an unlimited plan
		// and for a site that has never had a valid response, so it cannot be reported as either
		// one specifically without lying about the other.
		WP_CLI::log( 'No indexed-product limit applies.' );
	}

	/**
	 * Describe a session's state in one word.
	 *
	 * `running` in the stored session only means "was not finished or cancelled". A process that
	 * died leaves that flag set forever, so the heartbeat is what decides whether it is actually
	 * still going — which is the same call `start_sync()` makes when it refuses a second run.
	 *
	 * @param array       $session Stored session.
	 * @param array|false $live    Result of `get_live_session()`.
	 *
	 * @return string
	 */
	private function describe_state( $session, $live ) {
		if ( $live ) {
			return 'running';
		}

		if ( ! empty( $session['done'] ) ) {
			return empty( $session['totals']['failed'] ) ? 'completed' : 'completed with failures';
		}

		return ! empty( $session['running'] ) ? 'abandoned' : 'cancelled';
	}

	/**
	 * Drop the per-request caches WordPress accumulates while looping.
	 *
	 * A web request is short and then dies; a CLI reindex is one PHP process walking the whole
	 * catalogue, and the object cache plus the query log grow with every batch. Without this a
	 * large re-index runs out of memory well before it finishes — which is exactly the failure the
	 * CLI driver exists to avoid.
	 *
	 * @return void
	 */
	private function free_memory() {
		WP_CLI\Utils\wp_clear_object_cache();

		global $wpdb;

		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES && isset( $wpdb->queries ) ) {
			$wpdb->queries = array();
		}
	}
}

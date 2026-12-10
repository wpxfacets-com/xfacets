<?php
/**
 * Sync AJAX/admin-screen controller.
 *
 * @package XFacets/Controllers
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles the AJAX/admin-screen requests that drive a full reindex from wp-admin.
 * Delegates all actual sync work to XFacets_Indexer_Controller.
 *
 * @since 1.0.0
 */
class XFacets_Sync_Ajax_Controller {

	public function __construct() {
		add_action( 'wp_ajax_xfacets_start_sync_items', array( __CLASS__, 'ajax_start_sync_items' ), 10 );
		add_action( 'wp_ajax_xfacets_cancel_sync_items', array( __CLASS__, 'cancel_sync_items' ), 10 );
		add_action( 'wp_ajax_xfacets_sync_items', array( __CLASS__, 'ajax_sync_items' ), 10 );
		add_action( 'wp_ajax_xfacets_get_index_entitlement', array( __CLASS__, 'ajax_get_index_entitlement' ), 10 );
	}

	/**
	 * Refresh the product-index entitlement after the Sync screen is interactive.
	 *
	 * Keeping this request separate from page rendering means a slow subscriptions API cannot
	 * delay wp-admin. The updater's existing transient still avoids unnecessary remote calls.
	 *
	 * @return void
	 */
	public static function ajax_get_index_entitlement() {
		if ( ! self::valid_request() ) {
			wp_send_json_error( array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ), 403 );
		}

		wp_send_json_success(
			array(
				'max_indexed_products' => XFacets_Control_Plane_Client::get_max_indexed_products( true ),
			)
		);
	}

	/**
	 * Handle the `xfacets_start_sync_items` AJAX action fired from the sync admin page
	 * to begin a full reindex.
	 *
	 * @return void
	 */
	public static function ajax_start_sync_items() {
		if ( ! self::valid_request() ) {
			wp_send_json_error( array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ), 403 );
		}

		// Deliberately not forced. An earlier version passed `force` here on the reasoning that
		// the Sync screen shows the running session, so anyone clicking Start has seen it. That
		// is wrong: `useSyncRunner` auto-resumes a running session on mount, so a second tab is
		// already driving the same reindex without anyone clicking anything, and its Start button
		// looks just as available. Forcing meant that click silently deleted the index and
		// restarted from zero underneath the other tab.
		//
		// Refusing is safe because a genuinely abandoned session stops counting as live once its
		// heartbeat ages out, so a stuck reindex still unblocks itself without manual cleanup.
		$started = XFacets_Indexer_Controller::instance()->start_sync(
			'product',
			array(
				'driver' => 'ajax',
				'owner'  => 'ajax:' . get_current_user_id(),
			)
		);

		if ( is_wp_error( $started ) ) {
			wp_send_json_error( array( 'message' => $started->get_error_message() ), 409 );
		}

		$current_sync = XFacets_Indexer_Controller::instance()->get_sync_log();
		wp_send_json_success(
			array(
				'message'      => __( 'Starting products re-index.', 'xfacets' ),
				'current_sync' => $current_sync,
			)
		);
	}

	/**
	 * Handle the `xfacets_cancel_sync_items` AJAX action, flagging the running sync to stop
	 * (the currently in-flight batch still finishes; no new batch is requested afterward).
	 *
	 * @return void
	 */
	public static function cancel_sync_items() {
		if ( ! self::valid_request() ) {
			wp_send_json_error( array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ), 403 );
		}

		$current_sync = XFacets_Indexer_Controller::instance()->cancel_sync();
		wp_send_json_success(
			array(
				'message'      => __( 'Requested to stop indexing.', 'xfacets' ),
				'current_sync' => $current_sync,
			)
		);
	}
	/**
	 * Handle the `xfacets_sync_items` AJAX action polled by the Vue runner to advance a running
	 * reindex one batch at a time.
	 *
	 * @return void
	 */
	public static function ajax_sync_items() {
		if ( ! self::valid_request() ) {
			wp_send_json_error( array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ), 403 );
		}

		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}

		$current_sync = XFacets_Indexer_Controller::instance()->get_sync_log();

		$message = '';
		if ( $current_sync['running'] ) {
			// The engine takes the batch lock itself and reports `locked` when another process
			// holds it, so this driver no longer manages the lock at all.
			$sync_res = XFacets_Indexer_Controller::instance()->sync_next_batch_to_cache_server(
				'product',
				'ajax:' . get_current_user_id()
			);

			// make sure we refresh, due to concurrency
			$current_sync = XFacets_Indexer_Controller::instance()->get_sync_log( true );

			if ( is_wp_error( $sync_res ) && 'locked' === $sync_res->get_error_code() ) {
				// Not an error for the poller: another tab is mid-batch. Report progress and let
				// it try again on the next tick.
				wp_send_json_success(
					array(
						'current_sync' => $current_sync,
						'message'      => __( 'Waiting for the current indexing batch to finish.', 'xfacets' ),
					)
				);
			}

			if ( is_wp_error( $sync_res ) ) {
				$message = $sync_res->get_error_message();
			} else {
				$message = self::describe_batch( $sync_res );
			}
		} else {
			/* translators: %s: number of processed products. */
			$message = sprintf( __( 'Done processing products %s.', 'xfacets' ), min( $current_sync['offset'], $current_sync['totals']['total'] ) );
		}

		$response = array(
			'current_sync' => $current_sync,
			'message'      => wp_strip_all_tags( $message ),
		);
		if ( ! empty( $current_sync['done'] ) ) {
			$indexable                 = xfacets_factory_create_indexable( 'Product' );
			$response['indexed_items'] = (int) ( $indexable->get_items_count_indexed() ?: 0 );
		}

		wp_send_json_success( $response );
	}

	/**
	 * Turn a batch result into the line shown in the Sync screen's log.
	 *
	 * Phrasing lives here, not in the engine. wp-admin wants a translated sentence; the CLI
	 * driver wants untranslated output it can grep and paste into a support ticket. An engine
	 * that formats messages can only ever serve one of them.
	 *
	 * @param \XFacets\Models\XFacets_Sync_Batch_Result $result Batch outcome from the engine.
	 *
	 * @return string
	 */
	private static function describe_batch( $result ) {
		if ( 0 === $result->processed ) {
			return __( 'Nothing left to index.', 'xfacets' );
		}

		$message = sprintf(
			/* translators: 1: products processed so far, 2: total products to process. */
			__( 'Done processing products %1$s of %2$s.', 'xfacets' ),
			number_format_i18n( min( $result->offset, $result->total ) ),
			number_format_i18n( $result->total )
		);

		if ( $result->has_failures() ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of products that failed in this batch. */
				_n( '%s product failed.', '%s products failed.', $result->failed, 'xfacets' ),
				number_format_i18n( $result->failed )
			);
		}

		return $message;
	}

	/** Validate capability and nonce for every sync mutation/poll request. */
	private static function valid_request() {
		return current_user_can( 'manage_options' )
			&& isset( $_POST['_xfacets_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets' );
	}
}

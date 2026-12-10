<?php
/**
 * Managed index-slot AJAX handlers for the Settings / Connection admin screens.
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles the authenticated administrator AJAX actions that list, claim, switch,
 * reconnect, disconnect, retry, reconfirm, keep, check, or cancel managed
 * Elasticsearch index-slot assignments via `XFacets_Index_Slot_Coordinator`.
 */
class XFacets_Admin_Index_Slots_Ajax {

	/**
	 * Register the index-slot AJAX hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_ajax_xfacets_list_index_slots', array( __CLASS__, 'ajax_list_index_slots' ) );
		add_action( 'wp_ajax_xfacets_claim_index_slot', array( __CLASS__, 'ajax_claim_index_slot' ) );
		add_action( 'wp_ajax_xfacets_switch_index_slot', array( __CLASS__, 'ajax_switch_index_slot' ) );
		add_action( 'wp_ajax_xfacets_reconnect_index_slot_copy', array( __CLASS__, 'ajax_reconnect_index_slot_copy' ) );
		add_action( 'wp_ajax_xfacets_disconnect_index_slot', array( __CLASS__, 'ajax_disconnect_index_slot' ) );
		add_action( 'wp_ajax_xfacets_retry_index_slot_action', array( __CLASS__, 'ajax_retry_index_slot_action' ) );
		add_action( 'wp_ajax_xfacets_reconfirm_index_slot_disconnect', array( __CLASS__, 'ajax_reconfirm_index_slot_disconnect' ) );
		add_action( 'wp_ajax_xfacets_keep_index_slot_environment', array( __CLASS__, 'ajax_keep_index_slot_environment' ) );
		add_action( 'wp_ajax_xfacets_check_index_slot_claim', array( __CLASS__, 'ajax_check_index_slot_claim' ) );
		add_action( 'wp_ajax_xfacets_cancel_index_slot_claim', array( __CLASS__, 'ajax_cancel_index_slot_claim' ) );
	}

	/** Return the three browser-safe environments from the authenticated control plane. */
	public static function ajax_list_index_slots() {
		self::verify_ajax_request();

		$result = ( new XFacets_Index_Slot_API_Client() )->list_slots();
		if ( is_wp_error( $result ) ) {
			self::send_index_slot_error( $result );
		}

		$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
		$source     = $assignment ? self::copied_site_source( $result, $assignment ) : null;
		wp_send_json_success(
			array(
				'registry'         => $result,
				'assignment'       => $assignment ? $assignment->to_browser_array() : null,
				'copied_site'      => null !== $source,
				'current_site_url' => home_url( '/' ),
				'environment'      => self::coordinator()->projection(),
			)
		);
	}

	/** Claim an environment through the coordinator; a claim after a disconnect uses a new identity. */
	public static function ajax_claim_index_slot() {
		self::verify_ajax_request();
		self::ensure_slot_change_allowed();

		$input = self::read_slot_mutation();
		if ( is_wp_error( $input ) ) {
			self::send_index_slot_error( $input );
		}

		self::send_environment_result( self::coordinator()->claim( $input['slot'], $input['revision'] ) );
	}

	/** Switch an existing assignment only after the browser submits the explicit confirmation. */
	public static function ajax_switch_index_slot() {
		self::verify_ajax_request();
		self::ensure_slot_change_allowed();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::verify_ajax_request() above.
		$confirmation = isset( $_POST['confirmation'] ) ? sanitize_key( wp_unslash( $_POST['confirmation'] ) ) : '';
		if ( 'switch-and-full-sync' !== $confirmation ) {
			self::send_index_slot_error( new WP_Error( 'xfacets_index_slot_confirmation_required', __( 'Confirm that switching environments requires a full product sync.', 'xfacets' ), array( 'status' => 422 ) ) );
		}

		$current = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
		if ( ! $current ) {
			self::send_index_slot_error( new WP_Error( 'xfacets_index_slot_missing_assignment', __( 'No current environment is assigned.', 'xfacets' ), array( 'status' => 409 ) ) );
		}

		$input = self::read_slot_mutation();
		if ( is_wp_error( $input ) ) {
			self::send_index_slot_error( $input );
		}
		if ( $current->slot() === $input['slot'] ) {
			self::send_index_slot_error( new WP_Error( 'xfacets_index_slot_same_slot', __( 'Choose a different environment.', 'xfacets' ), array( 'status' => 422 ) ) );
		}
		self::prepare_search_analytics_slot_switch( $current, $input['slot'] );

		self::send_environment_result( self::coordinator()->switch_slot( $input['slot'], $input['revision'] ) );
	}

	/** Rebind this DB copy to its own URL without releasing the original site's slot. */
	public static function ajax_reconnect_index_slot_copy() {
		self::verify_ajax_request();
		self::ensure_slot_change_allowed();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::verify_ajax_request() above.
		$confirmation = isset( $_POST['confirmation'] ) ? sanitize_key( wp_unslash( $_POST['confirmation'] ) ) : '';
		if ( 'reconnect-copy-and-full-sync' !== $confirmation ) {
			self::send_index_slot_error( new WP_Error( 'xfacets_index_slot_confirmation_required', __( 'Confirm that reconnecting this copy requires a full product sync.', 'xfacets' ), array( 'status' => 422 ) ) );
		}
		$input = self::read_slot_mutation();
		if ( is_wp_error( $input ) ) {
			self::send_index_slot_error( $input );
		}

		self::send_environment_result( self::coordinator()->reconnect_copy( $input['slot'], $input['revision'] ) );
	}

	/**
	 * Disconnect this installation's own environment after the explicit modal confirmation. The
	 * slot becomes available to another installation; this site uses the WordPress fallback.
	 */
	public static function ajax_disconnect_index_slot() {
		self::verify_ajax_request();
		self::ensure_slot_change_allowed();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::verify_ajax_request() above.
		$confirmation = isset( $_POST['confirmation'] ) ? sanitize_key( wp_unslash( $_POST['confirmation'] ) ) : '';
		if ( 'disconnect-environment' !== $confirmation ) {
			self::send_index_slot_error( new WP_Error( 'xfacets_index_slot_confirmation_required', __( 'Confirm the environment disconnect.', 'xfacets' ), array( 'status' => 422 ) ) );
		}
		$input = self::read_slot_mutation();
		if ( is_wp_error( $input ) ) {
			self::send_index_slot_error( $input );
		}

		self::send_environment_result( self::coordinator()->disconnect( $input['slot'], $input['revision'] ) );
	}

	/** Resend the pending disconnect or claim with exactly its captured context. */
	public static function ajax_retry_index_slot_action() {
		self::verify_ajax_request();

		self::send_environment_result( self::coordinator()->retry() );
	}

	/**
	 * A new disconnect confirmation at a freshly listed revision. The browser must show, and the
	 * merchant confirm, that an earlier attempt may already have released the slot and that a
	 * same-identity claim made meanwhile (for example by a database copy) would be released too.
	 */
	public static function ajax_reconfirm_index_slot_disconnect() {
		self::verify_ajax_request();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::verify_ajax_request() above.
		$confirmation = isset( $_POST['confirmation'] ) ? sanitize_key( wp_unslash( $_POST['confirmation'] ) ) : '';
		if ( 'reconfirm-disconnect-with-warning' !== $confirmation ) {
			self::send_index_slot_error( new WP_Error( 'xfacets_index_slot_confirmation_required', __( 'Confirm the disconnect again after reading the warning.', 'xfacets' ), array( 'status' => 422 ) ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::verify_ajax_request() above; validated by digit regex below.
		$revision = isset( $_POST['revision'] ) && is_string( $_POST['revision'] ) ? sanitize_text_field( wp_unslash( $_POST['revision'] ) ) : null;
		if ( ! is_string( $revision ) || 1 !== preg_match( '/^(0|[1-9][0-9]*)$/', $revision ) ) {
			self::send_index_slot_error( new WP_Error( 'xfacets_index_slot_invalid_selection', __( 'Refresh the environments before confirming again.', 'xfacets' ), array( 'status' => 422 ) ) );
		}

		self::send_environment_result( self::coordinator()->reconfirm( (int) $revision ) );
	}

	/** Keep the environment when the disconnect never sent a request. */
	public static function ajax_keep_index_slot_environment() {
		self::verify_ajax_request();

		self::send_environment_result( self::coordinator()->keep() );
	}

	/** Ask the control plane, without changing anything, whether a sent claim may still be pending. */
	public static function ajax_check_index_slot_claim() {
		self::verify_ajax_request();

		self::send_environment_result( self::coordinator()->check_claim_ownership() );
	}

	/** Leave a claim that was never sent. */
	public static function ajax_cancel_index_slot_claim() {
		self::verify_ajax_request();

		self::send_environment_result( self::coordinator()->cancel_claim() );
	}

	private static function coordinator(): XFacets_Index_Slot_Coordinator {
		return new XFacets_Index_Slot_Coordinator();
	}

	/**
	 * Send a coordinator result. Only typed browser-safe projections leave PHP: never an identity,
	 * a physical index name, a revision snapshot or stored bytes.
	 *
	 * @param mixed $result Coordinator result or WP_Error.
	 * @return void
	 */
	private static function send_environment_result( $result ) {
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 502;
			wp_send_json_error(
				array(
					'code'        => $result->get_error_code(),
					'message'     => $result->get_error_message(),
					'environment' => self::coordinator()->projection(),
				),
				$status
			);
		}
		$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
		wp_send_json_success(
			array(
				'assignment'  => $assignment ? $assignment->to_browser_array() : null,
				'environment' => self::coordinator()->projection(),
			)
		);
	}

	/**
	 * A copied assignment is identified by the source slot's registered URL, not its label.
	 *
	 * @param array                                             $registry   Control-plane slot registry payload.
	 * @param \XFacets\Indexables\XFacets_Index_Slot_Assignment $assignment Current local assignment.
	 * @return array|null
	 */
	private static function copied_site_source( array $registry, $assignment ) {
		$row = $registry['slots'][ $assignment->slot() - 1 ] ?? null;
		return is_array( $row ) && '' !== $row['site_url'] && ! self::same_site_url( $row['site_url'], home_url( '/' ) ) ? $row : null;
	}

	/**
	 * Compare two site URLs ignoring case and trailing slash.
	 *
	 * @param mixed $left  First URL.
	 * @param mixed $right Second URL.
	 * @return bool
	 */
	private static function same_site_url( $left, $right ): bool {
		return untrailingslashit( strtolower( (string) $left ) ) === untrailingslashit( strtolower( (string) $right ) );
	}

	/**
	 * Stop Main-only collection locally before relinquishing Main to another installation.
	 *
	 * @param mixed $current     Current slot assignment.
	 * @param int   $target_slot Requested target slot number.
	 * @return void
	 */
	private static function prepare_search_analytics_slot_switch( $current, int $target_slot ): void {
		if (
			! $current instanceof \XFacets\Indexables\XFacets_Index_Slot_Assignment
			|| \XFacets\Indexables\XFacets_Index_Slot_Assignment::MAIN_SLOT !== $current->slot()
			|| \XFacets\Indexables\XFacets_Index_Slot_Assignment::MAIN_SLOT === $target_slot
		) {
			return;
		}

		$result = class_exists( 'XFacets_Search_Analytics_Lifecycle' )
			? ( new XFacets_Search_Analytics_Lifecycle() )->disconnect()
			: new WP_Error( 'xfacets_search_analytics_lifecycle_unavailable' );
		if ( is_wp_error( $result ) ) {
			self::send_index_slot_error(
				new WP_Error(
					'xfacets_search_analytics_disconnect_failed',
					__( 'Search Analytics could not be stopped safely, so the environment was not changed.', 'xfacets' ),
					array( 'status' => 500 )
				)
			);
		}
	}

	/** Validate the local administrator request shared by index-slot AJAX actions. */
	private static function verify_ajax_request() {
		if (
			! current_user_can( 'manage_options' )
			|| ! isset( $_POST['_xfacets_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets' )
		) {
			wp_send_json_error( array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ), 403 );
		}
	}

	/** Refuse assignment changes while a product reindex is already mutating an index. */
	private static function ensure_slot_change_allowed() {
		$sync = XFacets_Indexer_Controller::instance()->get_sync_log();
		if ( ! empty( $sync['running'] ) ) {
			self::send_index_slot_error( new WP_Error( 'xfacets_index_slot_sync_running', __( 'Wait for the current product sync to finish before changing environments.', 'xfacets' ), array( 'status' => 409 ) ) );
		}
	}

	/** @return array|WP_Error */
	private static function read_slot_mutation() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by caller via self::verify_ajax_request(); validated by strict regex below.
		$slot     = isset( $_POST['slot'] ) && is_string( $_POST['slot'] ) ? sanitize_text_field( wp_unslash( $_POST['slot'] ) ) : null;
		$revision = isset( $_POST['revision'] ) && is_string( $_POST['revision'] ) ? sanitize_text_field( wp_unslash( $_POST['revision'] ) ) : null;
		// phpcs:enable
		if ( ! is_string( $slot ) || 1 !== preg_match( '/^[1-3]$/', $slot )
			|| ! is_string( $revision ) || 1 !== preg_match( '/^(0|[1-9][0-9]*)$/', $revision )
		) {
			return new WP_Error( 'xfacets_index_slot_invalid_selection', __( 'Choose a valid environment and refresh the list before trying again.', 'xfacets' ), array( 'status' => 422 ) );
		}

		return array(
			'slot'     => (int) $slot,
			'revision' => (int) $revision,
		);
	}

	/**
	 * Send a bounded error shape without leaking signed payloads or physical index names.
	 *
	 * @param WP_Error $error Error to report to the browser.
	 * @return void
	 */
	private static function send_index_slot_error( $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 502;
		wp_send_json_error(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			),
			$status
		);
	}
}

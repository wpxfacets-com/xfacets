<?php
/**
 * Bounded Search Analytics report and lifecycle admin endpoints.
 *
 * @package XFacets/Admin
 */

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

defined( 'ABSPATH' ) || exit;

/** Keeps report selection, lifecycle actions, and authorization out of the page controller. */
final class XFacets_Admin_Search_Analytics {

	const ACTION              = 'xfacets_search_analytics_report';
	const ACTION_ENABLE       = 'xfacets_search_analytics_enable';
	const ACTION_DISABLE      = 'xfacets_search_analytics_disable';
	const ACTION_DELETE       = 'xfacets_search_analytics_delete';
	const ENABLE_CONFIRMATION = 'enable_search_analytics_v1';
	const DELETE_CONFIRMATION = 'delete_search_analytics';

	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax_report' ) );
		add_action( 'wp_ajax_' . self::ACTION_ENABLE, array( __CLASS__, 'ajax_enable' ) );
		add_action( 'wp_ajax_' . self::ACTION_DISABLE, array( __CLASS__, 'ajax_disable' ) );
		add_action( 'wp_ajax_' . self::ACTION_DELETE, array( __CLASS__, 'ajax_delete' ) );
	}

	/**
	 * Query-free bootstrap data. Never contacts the gateway or includes a physical index name.
	 *
	 * "Query-free" is about the gateway (the customer's assigned Elasticsearch node) — this still
	 * reads the local XFacets_Search_Analytics_Dpa_Cache mirror of the control plane's DPA status,
	 * which XFacets_Admin_Elastic_Server::render_page() refreshes from wpxfacets.com (a control-plane
	 * call, not a gateway call) before this runs. See work/search-analytics-dpa-onboarding.md's
	 * "Two independent gates" table: eligible requires BOTH the structural Main-slot condition and a
	 * current DPA acceptance — analytics_eligible() on the assignment is structural only (it comes
	 * from the claim/switch response, not from the control plane's DPA service), so without the DPA
	 * cache check here this method would stay entirely blind to DPA state.
	 */
	public static function get_bootstrap_state(): array {
		$state           = ( new XFacets_Search_Analytics_State() )->get();
		$assignment      = XFacets_Index_Slot_Assignment::current();
		$dpa             = ( new XFacets_Search_Analytics_Dpa_Cache() )->get();
		$app             = xfacets();
		$services        = is_object( $app ) ? get_object_vars( $app ) : array();
		$transport       = $services['product_transport'] ?? null;
		$client          = $services['gateway_client'] ?? null;
		$managed              = is_object( $transport )
			&& method_exists( $transport, 'uses_gateway' )
			&& $transport->uses_gateway()
			&& is_object( $client )
			&& method_exists( $client, 'is_enabled' )
			&& $client->is_enabled();
		$analytics_capability = $managed && method_exists( $client, 'cached_analytics_capability' )
			? $client->cached_analytics_capability()
			: null;
		$analytics_supported  = false !== $analytics_capability;
		$eligible             = $managed
			&& $assignment
			&& XFacets_Index_Slot_Assignment::MAIN_SLOT === $assignment->slot()
			&& $assignment->analytics_eligible()
			&& $analytics_supported
			&& 'accepted_current' === ( $dpa['status'] ?? null );
		$report_eligible      = $managed && $assignment;
		$data_from_main       = $report_eligible
			&& XFacets_Index_Slot_Assignment::MAIN_SLOT !== $assignment->slot();

		return array(
			'enabled'             => ( new XFacets_Search_Analytics_State() )->is_enabled(),
			'eligible'            => $eligible,
			'analytics_supported' => $analytics_supported,
			'report_eligible'     => (bool) $report_eligible,
			'data_from_main'      => (bool) $data_from_main,
			'managed'            => $managed,
			'dpa'                => $dpa,
			'retention_days'     => (int) $state['retention_days'],
			'enabled_at_gmt'     => $state['enabled_at_gmt'],
			'notice_version'     => $state['notice_version'],
			'disabled_at_gmt'    => $state['disabled_at_gmt'],
			'last_delete_at_gmt' => $state['last_delete_at_gmt'],
			'last_error_code'    => $state['last_error_code'],
			'languages'          => array_values( xfacets_get_search_bar_languages() ),
		);
	}

	public static function ajax_enable(): void {
		self::ajax_lifecycle( 'enable' );
	}

	public static function ajax_disable(): void {
		self::ajax_lifecycle( 'disable' );
	}

	public static function ajax_delete(): void {
		self::ajax_lifecycle( 'delete' );
	}

	/** Return one validated report page for authorized administrators. */
	public static function ajax_report(): void {
		if ( ! self::authorized_request() ) {
			wp_send_json_error(
				array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ),
				403
			);
		}

		$bootstrap = self::get_bootstrap_state();
		if ( ! $bootstrap['report_eligible'] ) {
			wp_send_json_error(
				array(
					'code'    => 'xfacets_search_analytics_read_not_allowed',
					'message' => __( 'The Main Search Analytics report is not available for this managed assignment.', 'xfacets' ),
				),
				409
			);
		}
		if ( ! $bootstrap['enabled'] && ! $bootstrap['data_from_main'] ) {
			wp_send_json_success( array( 'state' => 'disabled' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in self::authorized_request() above; normalize_report_args() validates every field.
		$filters = self::normalize_report_args( $_POST, $bootstrap['languages'] );
		if ( is_wp_error( $filters ) ) {
			wp_send_json_error(
				array(
					'code'    => $filters->get_error_code(),
					'message' => $filters->get_error_message(),
				),
				422
			);
		}

		$adapter = new XFacets_Gateway_Search_Analytics_Adapter( xfacets()->gateway_client );
		$report  = $adapter->report( $filters );
		if ( is_wp_error( $report ) ) {
			$error_data = $report->get_error_data();
			$status     = is_array( $error_data ) ? (int) ( $error_data['status'] ?? 0 ) : 0;
			$status     = 404 === $status || 409 === $status ? 409 : 502;
			wp_send_json_error(
				array(
					'code'    => $report->get_error_code(),
					'message' => __( 'The Search Analytics report is temporarily unavailable.', 'xfacets' ),
				),
				$status
			);
		}

		wp_send_json_success(
			array(
				'state'  => 'ready',
				'report' => $report,
			)
		);
	}

	/**
	 * Validate the complete browser selection without silently coercing unsupported values.
	 *
	 * @return array|WP_Error
	 */
	public static function normalize_report_args( array $input, ?array $languages = null ) {
		$languages = null === $languages ? xfacets_get_search_bar_languages() : $languages;
		$range     = self::integer_input( $input['range_days'] ?? null );
		$page      = self::integer_input( $input['page'] ?? null );
		$per_page  = self::integer_input( $input['per_page'] ?? null );
		$view      = self::scalar_input( $input['view'] ?? null );
		$language  = self::scalar_input( $input['language'] ?? null );
		$sort      = self::scalar_input( $input['sort'] ?? null );

		if ( ! in_array( $range, array( 7, 30, 90 ), true )
			|| ! in_array( $view, array( 'zero', 'filtered-zero' ), true )
			|| ( 'all' !== $language && ! in_array( $language, $languages, true ) )
			|| ! in_array( $sort, array( 'searches_desc', 'recent_desc', 'query_asc' ), true )
			|| null === $page || 1 > $page || 100 < $page
			|| ! in_array( $per_page, array( 10, 25, 50 ), true )
			|| ( $page - 1 ) * $per_page >= 1000
		) {
			return new WP_Error(
				'xfacets_search_analytics_invalid_report',
				__( 'The Search Analytics report selection is invalid.', 'xfacets' )
			);
		}

		return array(
			'range_days' => $range,
			'view'       => $view,
			'language'   => $language,
			'sort'       => $sort,
			'page'       => $page,
			'per_page'   => $per_page,
		);
	}

	private static function authorized_request(): bool {
		return current_user_can( 'manage_options' )
			&& isset( $_POST['_xfacets_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets' );
	}

	private static function ajax_lifecycle( string $operation ): void {
		if ( ! self::authorized_request() ) {
			wp_send_json_error(
				array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ),
				403
			);
		}

		$bootstrap = self::get_bootstrap_state();
		if ( 'disable' !== $operation && ! $bootstrap['eligible'] ) {
			$message = false === ( $bootstrap['analytics_supported'] ?? true )
				? __( 'Search Analytics requires a dedicated Elasticsearch server and is not available on the shared trial server.', 'xfacets' )
				: __( 'Search Analytics lifecycle actions are available only for the managed Main environment.', 'xfacets' );
			wp_send_json_error(
				array(
					'code'    => 'xfacets_search_analytics_not_allowed',
					'message' => $message,
				),
				409
			);
		}
		if ( 'enable' === $operation ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in self::authorized_request() above.
			$confirmation = isset( $_POST['confirmation'] ) && is_scalar( $_POST['confirmation'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['confirmation'] ) )
				: '';
			// phpcs:enable
			if ( self::ENABLE_CONFIRMATION !== $confirmation ) {
				wp_send_json_error(
					array(
						'code'    => 'xfacets_search_analytics_disclosure_required',
						'message' => __( 'Review and confirm the Search Analytics data notice before enabling collection.', 'xfacets' ),
					),
					422
				);
			}
			$app    = xfacets();
			$client = is_object( $app ) ? ( get_object_vars( $app )['gateway_client'] ?? null ) : null;
			if ( is_object( $client ) && method_exists( $client, 'analytics_available' ) && ! $client->analytics_available() ) {
				wp_send_json_error(
					array(
						'code'    => 'xfacets_search_analytics_not_allowed',
						'message' => __( 'Search Analytics requires a dedicated Elasticsearch server and is not available on the shared trial server.', 'xfacets' ),
					),
					409
				);
			}
		}
		if ( 'delete' === $operation ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in self::authorized_request() above.
			$confirmation = isset( $_POST['confirmation'] ) && is_scalar( $_POST['confirmation'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['confirmation'] ) )
				: '';
			// phpcs:enable
			if ( self::DELETE_CONFIRMATION !== $confirmation ) {
				wp_send_json_error(
					array(
						'code'    => 'xfacets_search_analytics_confirmation_required',
						'message' => __( 'Confirm the permanent Search Analytics deletion before continuing.', 'xfacets' ),
					),
					422
				);
			}
		}

		$lifecycle = new XFacets_Search_Analytics_Lifecycle();
		$result    = match ( $operation ) {
			'enable' => $lifecycle->enable(),
			'disable' => $lifecycle->disable(),
			'delete' => $lifecycle->delete_now(),
			default => new WP_Error( 'xfacets_search_analytics_invalid_lifecycle_action', __( 'The Search Analytics lifecycle action is invalid.', 'xfacets' ) ),
		};
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => __( 'The Search Analytics lifecycle action could not be completed.', 'xfacets' ),
				),
				502
			);
		}

		$messages = array(
			'enable'  => __( 'Search Analytics is now collecting eligible searches.', 'xfacets' ),
			'disable' => __( 'Search Analytics collection has stopped. Existing data remains until retention or deletion.', 'xfacets' ),
			'delete'  => true === $result['enabled']
				? __( 'Search Analytics data was deleted and empty verified storage was recreated.', 'xfacets' )
				: __( 'Search Analytics data was deleted.', 'xfacets' ),
		);
		wp_send_json_success(
			array(
				'message' => $messages[ $operation ],
				'state'   => self::get_bootstrap_state(),
			)
		);
	}

	private static function scalar_input( $value ): string {
		return is_scalar( $value ) ? (string) wp_unslash( $value ) : '';
	}

	private static function integer_input( $value ): ?int {
		$value = self::scalar_input( $value );

		return 1 === preg_match( '/^(0|[1-9][0-9]*)$/', $value ) ? (int) $value : null;
	}
}

XFacets_Admin_Search_Analytics::init();

<?php
/**
 * Sync admin page and shared sync bootstrap data.
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

class XFacets_Admin_Sync_Page {

	/** Render the Vue Sync screen for connected and disconnected states. */
	public static function render_page() {
		$indexable  = xfacets_factory_create_indexable( 'Product' );
		$sync_state = self::get_sync_state();

		// Neither Elasticsearch call belongs at render time. `is_the_server_live()` can
		// block for the full connection timeout, and `get_items_count_indexed()` is a
		// second, uncached `_count` request on top of it. The browser asks for both via
		// `xfacets_check_es_status` once the page is interactive.
		$es_status = xfacets()->product_transport->cached_connection_status();

		$state = array(
			'sync'                    => $sync_state,
			'total_items'             => (int) $indexable->get_items_count_total(),
			'max_indexed_products'    => XFacets_Control_Plane_Client::get_stored_max_indexed_products(),
			// Null, not 0: "we have not asked yet" is not "the index is empty".
			'indexed_items'           => null,
			'last_indexed'            => self::format_last_indexed( $sync_state ),
			'semantic_search_enabled' => class_exists( 'XFacets_AI_Search_Settings' ) && XFacets_AI_Search_Settings::enabled(),
			'es'                      => array(
				// Tri-state. Null keeps the screen from claiming "not connected" before
				// anyone has checked — which would hide the re-index button on a
				// perfectly healthy server.
				'connected' => is_array( $es_status ) ? ! empty( $es_status['ok'] ) : null,
				'message'   => is_array( $es_status ) ? (string) ( $es_status['message'] ?? '' ) : '',
			),
		);

		xfacets()->get_template(
			'admin/sync',
			array(
				'state'  => $state,
				'config' => self::get_sync_config(),
			)
		);
	}

	/** Return the normalized sync state shared by the page and global status bar. */
	public static function get_sync_state() {
		$state                         = XFacets_Indexer_Controller::instance()->get_sync_log();
		$state['offset']               = (int) ( $state['offset'] ?? 0 );
		$state['limit']                = (int) ( $state['limit'] ?? 0 );
		$state['max_indexed_products'] = (int) ( $state['max_indexed_products'] ?? 0 );
		$state['total_time']           = (float) ( $state['total_time'] ?? 0 );
		$state['running']              = ! empty( $state['running'] );
		$state['done']                 = ! empty( $state['done'] );
		$state['totals']               = wp_parse_args(
			$state['totals'] ?? array(),
			array(
				'total'  => 0,
				'synced' => 0,
				'failed' => 0,
				'errors' => array(),
			)
		);
		$state['totals']['total']      = (int) $state['totals']['total'];
		$state['totals']['synced']     = (int) $state['totals']['synced'];
		$state['totals']['failed']     = (int) $state['totals']['failed'];
		$state['totals']['errors']     = array_values( (array) $state['totals']['errors'] );

		return $state;
	}

	/** Configuration shared by all Vue sync runners. */
	public static function get_sync_config() {
		$settings = XFacets_Admin_Settings::get_settings();
		$urls     = XFacets_Admin_Navigation::get_urls();

		return array(
			'ajax_url'   => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'xfacets' ),
			'batch_size' => (int) ( $settings['es']['sync_batch_size'] ?? XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE ),
			'version'    => XFacets_VERSION,
			'urls'       => array_merge(
				$urls,
				array( 'search_bar' => admin_url( 'admin.php?page=xfacets-elastic-server&tab=search-bar' ) )
			),
			'navigation' => XFacets_Admin_Navigation::get_state(),
			'i18n'       => self::get_i18n(),
		);
	}

	/** Format the last completed/started full sync for the page header. */
	private static function format_last_indexed( $state ) {
		$date = ( $state['end_date_time'] ?? '' ) ?: ( $state['start_date_time'] ?? '' );
		if ( empty( $date ) ) {
			return __( 'Never', 'xfacets' );
		}

		$timestamp = strtotime( $date );
		return $timestamp ? wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $timestamp ) : __( 'Never', 'xfacets' );
	}

	/** Strings used by the Sync page and global runner. */
	private static function get_i18n() {
		return array_merge(
			XFacets_Admin_Navigation::get_free_plan_i18n(),
			require dirname( __DIR__ ) . '/i18n/admin-sync.php'
		);
	}
}

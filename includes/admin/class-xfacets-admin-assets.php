<?php
/**
 * Load assets
 *
 * @package     XFacets/Admin
 * @version     1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and enqueues admin CSS/JS for the plugin's own admin screens (product edit,
 * filter forms, settings, sync), and localizes the shared `xfacets_params`/`xkit_i18n` JS
 * globals those screens' Vue apps and vanilla scripts depend on.
 */
class XFacets_Admin_Assets {

	/**
	 * Register hooks
	 */
	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_styles' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
	}

	/**
	 * Enqueue styles.
	 */
	public function admin_styles() {
		$current_screen  = get_current_screen();
		$screen_id       = $current_screen->id;
		$xfacets_screens = array(
			'xfacets_page_xfacets-filter-forms',
			'xfacets_page_xfacets-elastic-server',
			'xfacets_page_xfacets-sync',
			'xfacets_page_xfacets-settings',
		);

		if ( in_array( $screen_id, $xfacets_screens, true ) ) {
			wp_enqueue_style( 'xfacets-admin', xfacets()->plugin_url() . '/assets/admin/css/xfacets-admin.css', array(), XFacets_VERSION );
		}

		if ( 'product' === $screen_id ) {
			wp_enqueue_style( 'xfacets-jquery-ui', xfacets()->plugin_url() . '/assets/admin/css/jquery-ui.css', array(), XFacets_VERSION );
			wp_enqueue_style( 'xfacets-style', xfacets()->plugin_url() . '/assets/admin/css/admin-style.css', array(), XFacets_VERSION );
		}

		$current_sync = XFacets_Admin_Sync_Page::get_sync_state();
		if ( current_user_can( 'manage_options' ) && $current_sync['running'] && 'xfacets_page_xfacets-sync' !== $screen_id ) {
			wp_enqueue_style( 'xfacets-sync-status-admin', xfacets()->plugin_url() . '/assets/admin/css/sync-status-admin.css', array(), XFacets_VERSION );
		}
	}
	/**
	 * Enqueue scripts, and localize `xfacets_params` (admin URL/nonce/sync batch size) and,
	 * via the `xfacets_i18n` filter, the shared `xkit_i18n` translation strings used by
	 * `XKIT_Utils` (toasts, confirms) across the admin JS.
	 */
	public function admin_scripts() {

		$current_screen        = get_current_screen();
		$filter_forms_screen   = 'xfacets_page_xfacets-filter-forms';
		$settings_screen       = 'xfacets_page_xfacets-settings';
		$elastic_server_screen = 'xfacets_page_xfacets-elastic-server';
		$sync_screen           = 'xfacets_page_xfacets-sync';
		$screen_id             = $current_screen->id;
		$current_sync          = XFacets_Admin_Sync_Page::get_sync_state();
		$show_global_sync      = current_user_can( 'manage_options' ) && $current_sync['running'] && $sync_screen !== $screen_id;
		$plugin_screens        = array( $filter_forms_screen, $elastic_server_screen, $sync_screen, $settings_screen, 'product' );

		if ( ! in_array( $screen_id, $plugin_screens, true ) && ! $show_global_sync ) {
			return;
		}

		wp_register_script( 'xfacets_admin_scripts', xfacets()->plugin_url() . '/assets/admin/js/admin-scripts.min.js', array( 'xfacets-utils', 'jquery-ui-core', 'jquery-ui-tabs', 'jquery-ui-progressbar', 'jquery-ui-checkboxradio', 'jquery-ui-controlgroup', 'jquery-ui-dialog', 'jquery-ui-sortable' ), XFacets_VERSION, true );

		// Filter-form editor: the Vite-built SFC app (bundles its own Vue) — see assets/vue.
		// Loaded in the footer so the `#xfacets-admin-filter-form` mount point exists when it runs.
		// Depends on `xfacets-utils` for the `xkit_params` inline script the app's AJAX reads,
		// and on jQuery for `jQuery.ajax` itself (assets/vue/src/api/admin-api.js).
		wp_register_script( 'xfacets-filter-forms', xfacets()->plugin_url() . '/assets/vue/dist/filter-forms-admin.min.js', array( 'jquery', 'xfacets-utils' ), XFacets_VERSION, true );
		wp_register_script( 'xfacets-settings', xfacets()->plugin_url() . '/assets/vue/dist/settings-admin.min.js', array(), XFacets_VERSION, true );
		wp_register_script( 'xfacets-elastic-server-admin', xfacets()->plugin_url() . '/assets/vue/dist/elastic-server-admin.min.js', array(), XFacets_VERSION, true );
		wp_register_script( 'xfacets-sync-admin', xfacets()->plugin_url() . '/assets/vue/dist/sync-admin.min.js', array(), XFacets_VERSION, true );
		wp_register_script( 'xfacets-sync-status-admin', xfacets()->plugin_url() . '/assets/vue/dist/sync-status-admin.min.js', array(), XFacets_VERSION, true );
		wp_register_script( 'xfacets-edit-product', xfacets()->plugin_url() . '/assets/vue/dist/edit-product-admin.min.js', array( 'jquery', 'xfacets-utils' ), XFacets_VERSION, true );

		if ( 'product' === $current_screen->id ) {
			wp_enqueue_script( 'jquery-ui-core' );
			wp_enqueue_script( 'jquery-ui-tabs' );
			wp_enqueue_script( 'jquery-ui-tooltip' );
			wp_enqueue_script( 'jquery-ui-progressbar' );
			wp_enqueue_script( 'jquery-ui-checkboxradio' );
			wp_enqueue_script( 'jquery-ui-controlgroup' );
			wp_enqueue_script( 'jquery-ui-dialog' );
			wp_enqueue_script( 'jquery-ui-sortable' );
		}

		if ( 'product' === $screen_id ) {
			$settings = get_option( 'xfacets_settings' );
			wp_localize_script(
				'xfacets_admin_scripts',
				'xfacets_params',
				array(
					'admin_url'  => admin_url( 'admin.php' ),
					'sync_batch' => $settings['es']['sync_batch_size'] ?? XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE,
					'nonce'      => wp_create_nonce( 'xfacets' ),
				)
			);
		}

		add_filter(
			'xfacets_i18n',
			function ( $params ) {
				$params = array_merge(
					$params,
					array(
						'close'               => __( 'close', 'xfacets' ),
						'confirm'             => __( 'confirm', 'xfacets' ),
						'Notice'              => __( 'Notice', 'xfacets' ),
						'invalid_form_fields' => __( 'Invalid form fields', 'xfacets' ),
						'notice_delete_facet' => __( 'Are you sure you want to delete this facet?', 'xfacets' ),
					)
				);

				return $params;
			},
			10,
			1
		);

		if ( 'product' === $screen_id ) {
			wp_enqueue_script( 'jquery-blockui' );
		}

		if ( 'product' === $screen_id ) {
			wp_enqueue_script( 'xfacets_admin_scripts' );
		}

		if ( $screen_id === $filter_forms_screen ) {
			// The Swatches tab picks and uploads swatch images through the WordPress media modal.
			wp_enqueue_media();
			wp_enqueue_script( 'xfacets-filter-forms' );
		}
		if ( 'product' === $screen_id ) {
			wp_enqueue_script( 'xfacets-edit-product' );
		}
		if ( $sync_screen === $screen_id ) {
			wp_enqueue_script( 'xfacets-sync-admin' );
		}
		if ( $screen_id === $settings_screen ) {
			wp_enqueue_script( 'xfacets-settings' );
		}
		if ( $elastic_server_screen === $screen_id ) {
			wp_enqueue_script( 'xfacets-elastic-server-admin' );
		}

		// Filter Forms, Elastic Server and Settings mount the shared status bar from their existing
		// bundle. Every other wp-admin screen gets the standalone status-bar entry while sync is active.
		$status_bar_bundle_screens = array( $filter_forms_screen, $elastic_server_screen, $settings_screen );
		if ( $show_global_sync && ! in_array( $screen_id, $status_bar_bundle_screens, true ) ) {
			wp_enqueue_script( 'xfacets-sync-status-admin' );
		}

		// Register the shared AJAX client globals without loading the plugin's front-end CSS.
		// The Settings bundle uses a native form POST and intentionally has no AJAX dependencies.
		if ( in_array( $screen_id, array( $filter_forms_screen, 'product' ), true ) ) {
			xfacets()->register_scripts( false );
		}
	}
}


return new XFacets_Admin_Assets();

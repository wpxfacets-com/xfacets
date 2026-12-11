<?php
/**
 * Setup menus in WP admin.
 *
 * @package XFacets\Admin
 * @version 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * XFacets_Admin_Menus Class.
 */
class XFacets_Admin_Menus {

	/**
	 * Hook in tabs.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 8 );
		add_action( 'admin_head', array( __CLASS__, 'menu_order_count' ) );
		add_action( 'admin_init', array( XFacets_Admin_Navigation::class, 'redirect_legacy_urls' ) );
	}

	/**
	 * Add menu items.
	 *
	 * The order matches the in-app navigation (`AppBar.vue`): Filters, Elastic Server, Sync,
	 * Settings. Elastic Server is always listed — it hosts the connection settings, so it must be
	 * reachable before a connection exists and while the managed service is unavailable.
	 */
	public static function admin_menu() {
		add_menu_page( __( 'XFacets', 'xfacets' ), __( 'XFacets', 'xfacets' ), 'manage_options', 'xfacets', '', '', 58 );

		add_submenu_page( 'xfacets', __( 'Filters', 'xfacets' ), __( 'Filters', 'xfacets' ), 'manage_options', 'xfacets-filter-forms', array( XFacets_Admin_Filter_Forms::class, 'filter_forms_page' ) );
		add_submenu_page( 'xfacets', __( 'Elastic Server', 'xfacets' ), __( 'Elastic Server', 'xfacets' ), 'manage_options', 'xfacets-elastic-server', array( XFacets_Admin_Elastic_Server::class, 'render_page' ) );
		add_submenu_page( 'xfacets', __( 'Sync', 'xfacets' ), __( 'Sync', 'xfacets' ), 'manage_options', 'xfacets-sync', array( XFacets_Admin_Sync_Page::class, 'render_page' ) );
		add_submenu_page( 'xfacets', __( 'Settings', 'xfacets' ), __( 'Settings', 'xfacets' ), 'manage_options', 'xfacets-settings', array( XFacets_Admin_Settings::class, 'settings_page' ) );
	}

	/**
	 * Drop the parent duplicate WordPress inserts at the top of the XFacets submenu.
	 *
	 * Index 0 is safe to hardcode: `add_submenu_page()` copies the parent entry into
	 * `$submenu['xfacets'][0]` the first time it runs for this parent, and every later call
	 * appends, so index 0 is always that duplicate.
	 *
	 * @return void
	 */
	public static function menu_order_count() {
		global $submenu;

		if ( isset( $submenu['xfacets'] ) ) {
			// Remove 'WooCommerce' sub menu item.
			unset( $submenu['xfacets'][0] );
		}
	}
}

XFacets_Admin_Menus::init();

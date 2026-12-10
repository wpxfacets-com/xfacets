<?php
/**
 * WPXFacets menu in the WordPress toolbar.
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds a WPXFacets dropdown to the native toolbar, in wp-admin and on the front-end, with
 * shortcuts to the plugin's admin screens.
 *
 * Loaded on every request rather than through `XFacets_Admin`, which only loads behind
 * `is_admin()`: the toolbar is also rendered on the front-end. WordPress fires `admin_bar_menu`
 * only while the toolbar is showing, and keys nodes by ID, so a hidden toolbar gets no nodes and
 * a repeated call cannot add a second menu.
 *
 * The destinations come from `XFacets_Admin_Navigation::get_urls()`, which only builds admin
 * URLs. Nothing here reads the connection state or calls a remote service, so Elastic Server
 * stays reachable before a connection exists and while the managed service is down.
 */
class XFacets_Admin_Bar {

	/**
	 * ID of the top-level node; the shortcuts use it as their prefix.
	 */
	const NODE_ID = 'xfacets';

	/**
	 * Capability of every destination, as `XFacets_Admin_Menus::admin_menu()` registers them.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Hook into the toolbar.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'add_menu' ), 100 );
	}

	/**
	 * Add the WPXFacets menu for users who can open its screens.
	 *
	 * The parent opens Filters; Popular Facets opens its tab of Filters.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Toolbar being built.
	 * @return void
	 */
	public static function add_menu( WP_Admin_Bar $wp_admin_bar ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$urls = XFacets_Admin_Navigation::get_urls();

		$wp_admin_bar->add_node(
			array(
				'id'    => self::NODE_ID,
				'title' => esc_html__( 'WPXFacets', 'xfacets' ),
				'href'  => $urls['filter_forms'],
			)
		);

		$shortcuts = array(
			'filter-forms'   => array( esc_html__( 'Filters', 'xfacets' ), $urls['filter_forms'] ),
			'popular-facets' => array( esc_html__( 'Popular Facets', 'xfacets' ), $urls['popular_facets'] ),
			'elastic-server' => array( esc_html__( 'Elastic Server', 'xfacets' ), $urls['elastic_server'] ),
			'sync'           => array( esc_html__( 'Sync', 'xfacets' ), $urls['sync'] ),
			'settings'       => array( esc_html__( 'Settings', 'xfacets' ), $urls['settings'] ),
		);
		foreach ( $shortcuts as $id => $shortcut ) {
			$wp_admin_bar->add_node(
				array(
					'parent' => self::NODE_ID,
					'id'     => self::NODE_ID . '-' . $id,
					'title'  => $shortcut[0],
					'href'   => $shortcut[1],
				)
			);
		}
	}
}

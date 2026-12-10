<?php
/**
 * Plugin Name: XFacets - Advanced Product Filters for WooCommerce
 * Plugin URI: https://www.wpxfacets.com
 * Description: Product filters, facets, and search for WooCommerce. Works out of the box on WordPress with optional managed Elasticsearch acceleration.
 * Author: wpxfacets.com
 * Author URI: https://www.wpxfacets.com
 * Version: 0.2.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * Text Domain: xfacets
 * Domain Path: /languages/
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 *
 * @package XFacets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'XFacets_PLUGIN_FILE' ) ) {
	define( 'XFacets_PLUGIN_FILE', __FILE__ );
}

// Include the main XFacets class.
if ( ! class_exists( 'XFacets' ) ) {
	include_once __DIR__ . '/includes/class-xfacets-main.php';
}

/**
 * Main instance of XFacets.
 *
 * Returns the main instance of XFacets to prevent the need to use globals.
 *
 * @since  1.0
 * @return XFacets
 */
function XFacets() {
	return XFacets::instance();
}
XFacets();

spl_autoload_register( array( XFacets::instance(), 'autoload' ) );
// We can't include this file inside the XFacets instance because register_hooks() is called only after plugins_loaded().
require_once XFacets_ABSPATH . 'includes/class-xfacets-install.php';
register_activation_hook( XFacets_PLUGIN_FILE, array( 'XFacets_Install', 'install' ) );

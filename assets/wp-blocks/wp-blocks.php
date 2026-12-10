<?php
/**
 * Registers the `xfacets/filter-form` and `xfacets/search-results` blocks via the
 * WP 6.7+/6.8+ block-metadata-collection API (falls back to per-folder register_block_type()
 * on older WP — see xfacets_wp_blocks_block_init() below).
 *
 * @see https://make.wordpress.org/core/2025/03/13/more-efficient-block-type-registration-in-6-8/
 * @see https://make.wordpress.org/core/2024/10/17/new-block-type-registration-apis-to-improve-performance-in-wordpress-6-7/
 * @package XFacets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
/**
 * Registers the block using a `blocks-manifest.php` file, which improves the performance of block type registration.
 * Behind the scenes, it also registers all assets so they can be enqueued
 * through the block editor in the corresponding context.
 *
 * @see https://make.wordpress.org/core/2025/03/13/more-efficient-block-type-registration-in-6-8/
 * @see https://make.wordpress.org/core/2024/10/17/new-block-type-registration-apis-to-improve-performance-in-wordpress-6-7/
 */
function xfacets_wp_blocks_block_init() {
	/**
	 * Registers the block(s) metadata from the `blocks-manifest.php` and registers the block type(s)
	 * based on the registered block metadata.
	 * Added in WordPress 6.8 to simplify the block metadata registration process added in WordPress 6.7.
	 *
	 * @see https://make.wordpress.org/core/2025/03/13/more-efficient-block-type-registration-in-6-8/
	 */
	if ( function_exists( 'wp_register_block_types_from_metadata_collection' ) ) {
		wp_register_block_types_from_metadata_collection( __DIR__ . '/build', __DIR__ . '/build/blocks-manifest.php' );
		return;
	}

	/**
	 * Registers the block(s) metadata from the `blocks-manifest.php` file.
	 * Added to WordPress 6.7 to improve the performance of block type registration.
	 *
	 * @see https://make.wordpress.org/core/2024/10/17/new-block-type-registration-apis-to-improve-performance-in-wordpress-6-7/
	 */
	if ( function_exists( 'wp_register_block_metadata_collection' ) ) {
		wp_register_block_metadata_collection( __DIR__ . '/build', __DIR__ . '/build/blocks-manifest.php' );
	}
	/**
	 * Registers the block type(s) in the `blocks-manifest.php` file.
	 *
	 * @see https://developer.wordpress.org/reference/functions/register_block_type/
	 */
	$manifest_data = require __DIR__ . '/build/blocks-manifest.php';
	foreach ( array_keys( $manifest_data ) as $block_type ) {
		register_block_type( __DIR__ . "/build/{$block_type}" );
	}
}
add_action( 'init', 'xfacets_wp_blocks_block_init' );

/** Supply the global Search Bar preview and configuration warning to its editor script. */
function xfacets_search_bar_block_editor_state() {
	$handle = 'xfacets-search-bar-editor-script';
	if ( ! wp_script_is( $handle, 'registered' ) ) {
		return;
	}

	$runtime   = xfacets_get_search_bar_runtime_config();
	$status    = xfacets_get_search_bar_results_page_status();
	$available = xfacets_search_bar_is_available();

	wp_add_inline_script(
		$handle,
		'window.xfacetsSearchBarEditor = ' . wp_json_encode(
			array(
				'placeholder'  => $runtime['placeholder'],
				'available'    => $available,
				'configured'   => $status['configured'],
				// `valid` and `warning` are deliberately overridden while the bar is gated off.
				// The editor script already renders its warning from exactly these two keys, so
				// folding the unavailable state into them puts the explanation on the canvas
				// without rebuilding the block bundle. `available` is the key to read directly
				// once that bundle is rebuilt; until then it is carried for forward compatibility
				// and neither key contradicts the other.
				'valid'        => $available && $status['valid'],
				'warning'      => $available ? $status['warning'] : xfacets_get_search_bar_unavailable_reason(),
				// Always the Search Bar tab, including when the bar is gated off: the editor
				// script labels this link "Open Search Bar settings", and that tab is where the
				// admin notice explaining the requirement lives and links on to filter mode.
				'settings_url' => admin_url( 'admin.php?page=xfacets-elastic-server&tab=search-bar' ),
			)
		) . ';',
		'before'
	);
}
add_action( 'enqueue_block_editor_assets', 'xfacets_search_bar_block_editor_state' );

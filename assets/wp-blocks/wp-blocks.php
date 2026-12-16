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

/**
 * Build the read-only editor preview payload for `xfacets/filter-form`.
 *
 * Uses the site's shared Filters configuration without running any live product
 * or Elasticsearch queries inside the block editor.
 *
 * @return array<string, mixed>
 */
function xfacets_get_filter_form_block_editor_state() {
	$facets  = array();
	$form_id = function_exists( 'xfacets_get_site_filter_form_id' )
		? xfacets_get_site_filter_form_id()
		: absint( xfacets_get_default_filter_form_id() );

	if ( $form_id > 0 && function_exists( 'xfacets_get_filter_form' ) ) {
		$filter_form = xfacets_get_filter_form( $form_id );
		if ( $filter_form && $filter_form->get_id() ) {
			foreach ( $filter_form->get_facets() as $facet ) {
				$source       = (string) $facet->get_source();
				$source_value = (string) $facet->get_source_value();
				$facets[]     = array(
					'id'           => (int) $facet->get_id(),
					'title'        => (string) $facet->get_title(),
					'display_type' => (string) $facet->get_display_type(),
					'show_when'    => (string) $facet->get_show_when(),
					'value_layout' => method_exists( $facet, 'get_effective_value_layout' )
						? (string) $facet->get_effective_value_layout()
						: 'list',
					'use_swatches' => method_exists( $facet, 'is_swatches_enabled' )
						&& (bool) $facet->is_swatches_enabled(),
					'is_toggle'    => 'woocommerce' === $source
						&& in_array( $source_value, array( 'on-sale', 'stock', 'favorites' ), true ),
				);
			}
		}
	}

	$filter_mode = 'wp-query';
	if ( class_exists( 'XFacets_Admin_Settings' ) ) {
		$settings    = XFacets_Admin_Settings::get_settings();
		$filter_mode = (string) ( $settings['general']['product']['filter_mode'] ?? 'wp-query' );
	}

	return array(
		'facets'      => $facets,
		'engine'      => 'elastic-search' === $filter_mode ? 'elasticsearch' : 'wordpress',
		'filters_url' => admin_url( 'admin.php?page=xfacets-filter-forms' ),
	);
}

/** Supply the site's configured facets summary to the Filter Form block editor script. */
function xfacets_filter_form_block_editor_state() {
	$handle = 'xfacets-filter-form-editor-script';
	if ( ! wp_script_is( $handle, 'registered' ) ) {
		return;
	}

	wp_add_inline_script(
		$handle,
		'window.xfacetsFilterFormEditor = ' . wp_json_encode( xfacets_get_filter_form_block_editor_state() ) . ';',
		'before'
	);
}
add_action( 'enqueue_block_editor_assets', 'xfacets_filter_form_block_editor_state' );

/**
 * Build the read-only editor preview payload for `xfacets/search-results`.
 *
 * Reads the store's WooCommerce archive grid defaults without querying products.
 *
 * @return array<string, mixed>
 */
function xfacets_get_search_results_block_editor_state() {
	$columns = function_exists( 'wc_get_default_products_per_row' )
		? max( 1, (int) wc_get_default_products_per_row() )
		: 4;
	$rows    = function_exists( 'wc_get_default_product_rows_per_page' )
		? max( 1, (int) wc_get_default_product_rows_per_page() )
		: 4;

	return array(
		'columns'              => $columns,
		'rows'                 => $rows,
		'per_page'             => $columns * $rows,
		'filters_url'          => admin_url( 'admin.php?page=xfacets-filter-forms' ),
		'catalog_settings_url' => admin_url( 'customize.php?autofocus[section]=woocommerce_product_catalog' ),
	);
}

/** Supply WooCommerce grid defaults and admin links to the Search Results block editor script. */
function xfacets_search_results_block_editor_state() {
	$handle = 'xfacets-search-results-editor-script';
	if ( ! wp_script_is( $handle, 'registered' ) ) {
		return;
	}

	wp_add_inline_script(
		$handle,
		'window.xfacetsSearchResultsEditor = ' . wp_json_encode( xfacets_get_search_results_block_editor_state() ) . ';',
		'before'
	);
}
add_action( 'enqueue_block_editor_assets', 'xfacets_search_results_block_editor_state' );

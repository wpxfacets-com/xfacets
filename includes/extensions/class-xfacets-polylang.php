<?php
/**
 * Polylang string-translation integration.
 *
 * @package XFacets/Extensions
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers user-defined facet titles with Polylang and translates them on the storefront.
 */
class XFacets_Polylang {

	/**
	 * Register the integration hooks when Polylang is active.
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! function_exists( 'pll_register_string' ) || ! function_exists( 'pll__' ) ) {
			return;
		}

		add_action( 'admin_init', array( __CLASS__, 'register_strings' ) );
		add_filter( 'woocommerce_xfacets_facet_get_title', array( __CLASS__, 'translate_facet_title' ) );
		add_filter( 'xfacets_search_bar_runtime_config', array( __CLASS__, 'translate_search_bar_config' ) );
	}

	/**
	 * Expose user-defined storefront labels in Languages > Translations.
	 *
	 * @return void
	 */
	public static function register_strings() {
		$facets = get_posts(
			array(
				'post_type'        => 'xfacets_facet',
				'post_status'      => 'publish',
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Intentional: register every facet title regardless of current Polylang language.
			)
		);

		foreach ( $facets as $facet ) {
			$title = trim( (string) $facet->post_title );
			if ( '' === $title ) {
				continue;
			}

			pll_register_string( 'facet-title-' . (int) $facet->ID, $title, 'XFacets' );
		}

		$config      = ( new XFacets_Search_Config_Repository() )->get();
		$placeholder = trim( (string) ( $config['search_bar']['placeholder'] ?? '' ) );
		if ( '' !== $placeholder ) {
			pll_register_string( 'search-bar-placeholder', $placeholder, 'XFacets' );
		}
	}

	/**
	 * Translate a facet title only on public requests. The form editor must retain source values.
	 *
	 * @param string $title Facet title stored in WordPress.
	 * @return string
	 */
	public static function translate_facet_title( $title ) {
		if ( is_admin() ) {
			return $title;
		}

		return pll__( $title );
	}

	/**
	 * Translate the user-defined Search Bar placeholder without changing its saved value.
	 *
	 * @param array $config Runtime Search Bar configuration.
	 * @return array
	 */
	public static function translate_search_bar_config( $config ) {
		if ( ! is_admin() && isset( $config['placeholder'] ) ) {
			$config['placeholder'] = pll__( $config['placeholder'] );
		}

		return $config;
	}
}

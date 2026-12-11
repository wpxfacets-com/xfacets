<?php
/**
 * Frontend page integration for the facet search.
 *
 * @package XFacets/Controllers
 */

use XFacets\Models\XFacets_Page_Facets;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the facet search into a rendered page: enqueues the Vue app and its vendor libs,
 * injects the initial `xfacets_search_data` JS object into `<head>`, and republishes the counts
 * and URL facets once the server-side product query has run.
 *
 * It owns the page, not the search transport. Subsequent searches from the Vue app go to
 * `XFacets_REST_Search_Controller` (`GET /xfacets/v1/search/products`); this class was named
 * `XFacets_Search_Controller` while it also carried the `admin-ajax` handler, which made it look
 * like the search entry point it never really was.
 *
 * @since 1.0
 */
class XFacets_Search_Page_Controller {

	/**
	 * The single instance of the class.
	 *
	 * @var XFacets_Search_Page_Controller
	 * @since 1.0
	 */
	protected static $_instance = null;

	/**
	 * Hydration scripts emitted before `wp_enqueue_scripts` (for example in WordPress block
	 * themes where block templates render before `wp_head()`). Flushed once `xfacets-utils`
	 * is registered.
	 *
	 * @var string[]
	 */
	protected array $pending_hydration_scripts = array();

	/**
	 * Main XFacets_Search_Page_Controller Instance.
	 *
	 * Ensures only one instance of XFacets_Search_Page_Controller is loaded or can be loaded.
	 *
	 * @return XFacets_Search_Page_Controller - Main instance.
	 * @since 1.0
	 * @static
	 */
	public static function instance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	public function __construct() {
		$this->register_hooks();
	}

	/**
	 * Register all WordPress hooks this controller responds to.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ), 10 );

		add_action( 'wp', array( $this, 'loaded' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'print_search_data_json' ), 20 );

		add_action( 'xfacets_after_display_results', array( $this, 'xfacets_after_display_results' ), 10, 2 );
	}

	/**
	 * Fires on the `wp` hook, once the main query is resolved.
	 *
	 * @return void
	 */
	public function loaded() {
		$this->check_facets_sc_used();
	}

	/**
	 * Check if we've used the [xfacets_filter_form] or [xfacets_search_results] shortcodes
	 *
	 * @return void
	 */
	public function check_facets_sc_used() {
		global $post;

		// `is_singular()` matters: on an archive `$post` is whichever product the loop happens to
		// start with, so without this a product whose description quotes the shortcode would make
		// the whole archive look like an XFacets page. `is_product_category()` was once considered
		// here and is deliberately absent — see `xfacets_owns_catalog_query()`.
		if ( ! is_singular() || empty( $post ) ) {
			return;
		}

		if (
			has_shortcode( $post->post_content, 'xfacets_filter_form' )
			|| has_shortcode( $post->post_content, 'xfacets_search_results' )
		) {
			$GLOBALS['xfacets_used_search_facets'] = true;
		}
	}

	/**
	 * Register/enqueue the frontend facet search assets (Vue app + its vendor libs).
	 *
	 * @return void
	 */
	public function enqueue_scripts() {
		wp_register_style( 'xfacets-noui-slider', xfacets()->plugin_url() . '/assets/vendor/noUiSlider/nouislider.css', array(), XFacets_VERSION );
		wp_register_script(
			'xfacets-noui-slider',
			xfacets()->plugin_url() . '/assets/vendor/noUiSlider/nouislider.min.js',
			array(
				'jquery',
				'xfacets-utils',
			),
			XFacets_VERSION,
			true
		);

		// wp_register_script( 'xfacets-search-app-vendor', xfacets()->plugin_url() . '/assets/vue/dist/vendor.min.js', array( 'jquery', 'xfacets-utils' ), XFacets_VERSION, true );
		// `wp-hooks` makes the `xfacets_facet_usage_consent` JavaScript filter reliably available.
		wp_register_script(
			'xfacets-search-app-facets',
			xfacets()->plugin_url() . '/assets/vue/dist/facets.min.js',
			array(
				'jquery',
				'xfacets-utils',
				'xfacets-noui-slider',
				'wp-hooks',
			),
			XFacets_VERSION,
			true
		);

		// The Search Bar's styles live in the shared `assets/css/style.css`; only its bundle is
		// conditional, so pages without the bar do not download the Vue app.
		wp_register_script(
			'xfacets-search-bar',
			xfacets()->plugin_url() . '/assets/vue/dist/search-bar.min.js',
			array(),
			XFacets_VERSION,
			true
		);

		// Always the minified file, like the Vue bundles above: the release package ships no
		// unminified JS outside block builds, so following SCRIPT_DEBUG would 404 the drawer.
		wp_register_script(
			'xfacets-filter-drawer',
			xfacets()->plugin_url() . '/assets/js/filter-drawer.min.js',
			array(),
			XFacets_VERSION,
			true
		);
	}

	/**
	 * Print the initial `xfacets_search_data` JS object (page/limit/sort/prefix) into `<head>`.
	 * `count` and `initial_facets` start empty here and are filled in later by
	 * `xfacets_after_display_results()`, once the product query has actually run.
	 *
	 * @return void
	 */
	public function print_search_data_json() {
		$per_page         = xfacets_get_products_per_page();
		$requested_sort   = xfacets_get_requested_sort();
		$analytics_marker = XFacets_Search_Analytics_Candidate::MARKER_PARAM;
		$rest_language    = xfacets_get_current_catalog_rest_language();
		$rest_language    = is_wp_error( $rest_language ) ? '' : $rest_language;

		$xfacets_search_data = array(
			'facets_prefix'       => xfacets_get_facet_prefix(),
			// Polylang resolves REST language from `lang`; it cannot infer the storefront page.
			'rest_language'       => $rest_language,
			'page'                => xfacets_get_requested_page(),
			'limit'               => $per_page,
			'sort'                => '' !== $requested_sort ? $requested_sort : 'relevance',
			'price_format'        => '0,0',
			'decimal_separator'   => wc_get_price_decimal_separator(),
			'thousands_separator' => wc_get_price_thousand_separator(),
			'count'               => 0,
			// Search mode is stated explicitly rather than inferred from page markup, so PHP and
			// Vue apply `show_when` from the same definition.
			'is_search_mode'      => xfacets_is_search_mode(),
			// Every facet of the current page's form(s), not only the ones the URL filters on:
			// the Vue store hydrates its first paint from this, so a partial payload would make
			// facets appear only after the follow-up AJAX round trip.
			'initial_facets'      => array(),
		);
		if ( class_exists( 'XFacets_Query_Debugger' ) && XFacets_Query_Debugger::enabled() ) {
			// Refinements of an enabled page carry the flag and REST nonce, so they are captured too.
			$xfacets_search_data['debugger'] = array( 'nonce' => wp_create_nonce( 'wp_rest' ) );
		}
		$script_flags   = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		$bootstrap_json = wp_json_encode( $xfacets_search_data, $script_flags );
		if ( false === $bootstrap_json ) {
			$bootstrap_json = '{}';
		}
		$marker_json = wp_json_encode( $analytics_marker, $script_flags );
		if ( false === $marker_json ) {
			$marker_json = '""';
		}

		// Consume the browser-visible commit marker before Vue hydration/history listeners can
		// propagate it into filtering, sorting, pagination, refresh, or back/forward requests.
		$inline_script = sprintf(
			"try {\n\tconst xfacetsUrl = new URL(window.location.href);\n\tif (xfacetsUrl.searchParams.has(%1\$s)) {\n\t\txfacetsUrl.searchParams.delete(%1\$s);\n\t\twindow.history.replaceState(window.history.state, '', xfacetsUrl.toString());\n\t}\n} catch (xfacetsMarkerError) {}\nvar xfacets_search_data = %2\$s;",
			$marker_json,
			$bootstrap_json
		);

		$version = defined( 'XFacets_VERSION' ) ? XFacets_VERSION : false;
		wp_register_script( 'xfacets-search-bootstrap', false, array(), $version, false );
		wp_enqueue_script( 'xfacets-search-bootstrap' );
		wp_add_inline_script( 'xfacets-search-bootstrap', $inline_script );

		if ( ! empty( $this->pending_hydration_scripts ) ) {
			wp_enqueue_script( 'xfacets-utils' );
			foreach ( $this->pending_hydration_scripts as $pending_script ) {
				wp_add_inline_script( 'xfacets-utils', $pending_script, 'after' );
			}
			$this->pending_hydration_scripts = array();
		}
	}


	/**
	 * Make sure we print the results so that the app can initially load them
	 * This hook is trigger when printing the shortcode or when doing the wc_query
	 *
	 * `facet_usage` is added only when this request is eligible for facet-usage collection. It is
	 * printed here rather than in `print_search_data_json()` because the category scope needs the
	 * page's resolved forms and the selection the product query actually used.
	 *
	 * @param $result
	 * @param XFacets_Page_Facets $page_facets
	 *
	 * @return void
	 */
	public function xfacets_after_display_results( $result, $page_facets ) {
		$script_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		$ui_facets    = xfacets_map_facets_to_ui( $page_facets->get_facets() );
		$facets_json  = wp_json_encode( $ui_facets, $script_flags );
		if ( false === $facets_json ) {
			$facets_json = '{}';
		}
		$facet_usage      = $page_facets instanceof XFacets_Page_Facets && class_exists( 'XFacets_Facet_Usage_Context' )
			? XFacets_Facet_Usage_Context::bootstrap( $page_facets )
			: null;
		$facet_usage_json = null === $facet_usage ? false : wp_json_encode( $facet_usage, $script_flags );
		$submitted_json   = null === $result->submitted_search ? false : wp_json_encode( $result->submitted_search, $script_flags );

		$lines   = array();
		$lines[] = 'window.xfacets_search_data = window.xfacets_search_data || {};';
		$lines[] = 'xfacets_search_data.count = ' . ( $result instanceof \XFacets\Models\XFacets_Submitted_Listing ? 'null' : absint( $result->count ) ) . ';';
		$lines[] = 'xfacets_search_data.initial_facets = ' . $facets_json . ';';
		if ( false !== $submitted_json ) {
			$lines[] = 'xfacets_search_data.search = ' . $submitted_json . ';';
			$lines[] = 'xfacets_search_data.offset = ' . absint( $result->submitted_search_offset ) . ';';
			if ( $result instanceof \XFacets\Models\XFacets_Submitted_Listing ) {
				$lines[] = "xfacets_search_data.facet_scope = 'lexical';";
			}
		}
		if ( false !== $facet_usage_json ) {
			$lines[] = 'xfacets_search_data.facet_usage = ' . $facet_usage_json . ';';
		}
		$lines[] = "jQuery(document).ready(function() {\n\tjQuery(window).trigger('xfacets_initial_load_data_from_server');\n});";
		$script  = implode( "\n", $lines );

		if ( function_exists( 'wp_script_is' ) && ! wp_script_is( 'xfacets-utils', 'registered' ) ) {
			$this->pending_hydration_scripts[] = $script;
			return;
		}

		wp_enqueue_script( 'xfacets-utils' );
		wp_add_inline_script( 'xfacets-utils', $script, 'after' );
	}
}
return XFacets_Search_Page_Controller::instance();

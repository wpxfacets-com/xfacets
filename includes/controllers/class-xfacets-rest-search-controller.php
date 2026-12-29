<?php
/**
 * Public REST product search endpoint.
 *
 * @package XFacets/Controllers
 */

use XFacets\Models\XFacets_Page_Facets;

defined( 'ABSPATH' ) || exit;

// Declared here rather than relying on `XFacets::includes()` ordering, so requiring this file
// directly — as the contract tests do — gives a working class.
if ( ! class_exists( 'XFacets_REST_Traffic_Guard' ) ) {
	require_once __DIR__ . '/class-xfacets-rest-traffic-guard.php';
}

/**
 * Serves the faceted product search the Vue app calls on every filter, sort and page change.
 *
 * Replaces the `xfacets-search-products` action on `admin-ajax.php`. Three reasons, in order of
 * how much they actually matter:
 *
 * 1. `admin-ajax.php` runs the request through the admin bootstrap — `is_admin()` is true and
 *    admin-only hooks load — on every facet click by every anonymous visitor.
 * 2. The old handler had no rate limit and no circuit breaker. It was already public: the
 *    `_xfacets_nonce` the frontend attached was never verified server-side, so the protection
 *    was decorative. This route is honest about being public and defends itself accordingly.
 * 3. A `GET` route can eventually be cached. Note *eventually*: the `html` field renders the
 *    WooCommerce product loop, whose prices depend on the customer's tax/currency context, so
 *    caching it by URL alone would serve one shopper's prices to another. Transport is fixed
 *    here; cacheability is a separate problem in the response shape.
 *
 * No nonce and no capability. The endpoint returns exactly what the shop page already shows to
 * anyone who loads it, so requiring a token would add friction without adding a boundary — and
 * a per-session token would make the response uncacheable forever.
 *
 * @since 1.0.0
 */
class XFacets_REST_Search_Controller {

	const REST_NAMESPACE    = 'xfacets/v1';
	const REST_ROUTE        = '/search/products';
	const CACHE_GROUP       = 'xfacets_search_products';
	const CIRCUIT_TRANSIENT = 'xfacets_search_products_circuit';

	/** @var XFacets_REST_Search_Controller|null */
	private static $instance = null;

	/** @var XFacets_REST_Traffic_Guard|null */
	private $traffic_guard = null;

	/** @return XFacets_REST_Search_Controller */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_request' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Rate limiting and circuit breaking with a budget of this route's own.
	 *
	 * Separate from autosuggest deliberately: browsing facets produces a handful of requests per
	 * minute per shopper, typing into a search bar produces one per keystroke. A shared counter
	 * would have to be tuned for the noisier of the two and would then be useless for the other.
	 *
	 * @return XFacets_REST_Traffic_Guard
	 */
	private function guard() {
		if ( null === $this->traffic_guard ) {
			$this->traffic_guard = new XFacets_REST_Traffic_Guard(
				self::CACHE_GROUP,
				self::CIRCUIT_TRANSIENT,
				'xfacets_search_products_rate_limit',
				'xfacets_search_products_circuit_breaker',
				array(
					'limit'  => 90,
					'window' => MINUTE_IN_SECONDS,
				),
				array(
					'failures'     => 3,
					'cooldown'     => 30,
					'slow_seconds' => 2.5,
				)
			);
		}

		return $this->traffic_guard;
	}

	/**
	 * Run the search for the current request and return facets, count, offset and grid HTML.
	 *
	 * The response shape is the one the Vue store already consumes. Facet state, sort, limit and
	 * page still arrive as prefixed query parameters, because `XFacets_Page_Facets` reads them
	 * from `$_REQUEST` — the same code path a server-side page render uses. Keeping one reader
	 * is what stops the first paint and the first interaction from disagreeing.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_REST_Response
	 */
	public function handle_request( $request ) {
		$guard = $this->guard();

		$rate = $guard->consume_request_budget( $request );
		if ( is_wp_error( $rate ) ) {
			$data = $rate->get_error_data();

			return $this->service_response( 429, 'rate_limited', (int) ( $data['retry_after'] ?? 0 ) );
		}

		$circuit_retry = $guard->get_circuit_retry_after();
		if ( $circuit_retry > 0 ) {
			return $this->service_response( 503, 'search_unavailable', $circuit_retry );
		}

		$GLOBALS['xfacets_used_search_facets'] = true;

		$prefix = xfacets_get_facet_prefix();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only storefront search pagination parameter.
		$page     = isset( $_REQUEST[ $prefix . 'page' ] ) ? max( 1, absint( wp_unslash( $_REQUEST[ $prefix . 'page' ] ) ) ) : 1;
		$per_page = xfacets_get_products_per_page();

		$started     = microtime( true );
		$page_facets = new XFacets_Page_Facets();
		$result      = $page_facets->query( array( 'analytics_rest_request' => true ) );
		$elapsed     = microtime( true ) - $started;

		if ( is_wp_error( $result ) ) {
			$guard->record_circuit_failure();

			return $this->with_debugger( $this->service_response( 503, 'search_unavailable', $guard->get_circuit_retry_after() ), null );
		}

		$guard->record_timing( $elapsed );
		if ( ! $result instanceof \XFacets\Models\XFacets_Submitted_Listing && class_exists( 'XFacets_Query_Debugger' ) ) {
			XFacets_Query_Debugger::displaying( $result, 'rest' );
		}

		$response = new WP_REST_Response(
			array(
				'facets'              => xfacets_map_facets_to_ui( $page_facets->get_facets() ),
				'offset'              => ( $page - 1 ) * $per_page,
				'count'               => $result instanceof \XFacets\Models\XFacets_Submitted_Listing ? null : (int) $result->count,
				'html'                => $this->render_results( $result ),
				'facet_usage_context' => $this->facet_usage_context( $page_facets ),
			),
			200
		);

		if ( null !== $result->submitted_search ) {
			$data           = $response->get_data();
			$data['search'] = $result->submitted_search;
			$data['offset'] = $result->submitted_search_offset;
			if ( $result instanceof \XFacets\Models\XFacets_Submitted_Listing ) {
				$data['facet_scope'] = 'lexical';
			}
			$response->set_data( $data );
		}

		return $result instanceof \XFacets\Models\XFacets_Submitted_Listing ? $response : $this->with_debugger( $response, $result );
	}

	/**
	 * Add the Query Debugger receipt of this refinement for an authorized, enabled request.
	 *
	 * Such a response is private: it must never be stored by a shared cache or reused for the
	 * public refinement it otherwise matches.
	 *
	 * @param WP_REST_Response                                           $response Response.
	 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Res|null $result   Listing, or null when both engines failed.
	 * @return WP_REST_Response
	 */
	private function with_debugger( $response, $result ) {
		if ( ! class_exists( 'XFacets_Query_Debugger' ) || ! XFacets_Query_Debugger::enabled() ) {
			return $response;
		}
		$data             = $response->get_data();
		$data['debugger'] = null === $result ? XFacets_Query_Debugger::export_last() : XFacets_Query_Debugger::export_result( $result );
		$response->set_data( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'Vary', 'Cookie' );

		return $response;
	}

	/**
	 * The collection context this refinement resolved to, as `lang|form|term|revision`, or null.
	 *
	 * Additive and informational: the browser counts a manual facet change as use only when the
	 * latest successful refinement confirms the page's own context. It never changes the results.
	 *
	 * @param XFacets_Page_Facets $page_facets
	 *
	 * @return string|null
	 */
	private function facet_usage_context( $page_facets ) {
		if ( ! class_exists( 'XFacets_Facet_Usage_Context' ) ) {
			return null;
		}
		$context = XFacets_Facet_Usage_Context::for_page_facets( $page_facets );

		return null === $context ? null : XFacets_Facet_Usage_Context::key( $context );
	}

	/**
	 * Render the product grid for a result set.
	 *
	 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Res $result
	 *
	 * @return string
	 */
	private function render_results( $result ) {
		$product_ids = wp_list_pluck( $result->items, 'post_id' );
		if ( ! empty( $product_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_map( 'absint', $product_ids ), true, true );
		}
		$switched_locale = false;
		$locale          = xfacets_get_current_catalog_locale();
		if ( ! is_wp_error( $locale ) && get_locale() !== $locale ) {
			$switched_locale = switch_to_locale( $locale );
		}

		$has_woo        = class_exists( 'XFacets_Woocommerce' );
		$scoped         = $has_woo && ( $result instanceof \XFacets\Models\XFacets_Submitted_Listing || XFacets_Woocommerce::has_submitted_listing() );
		$render_context = $scoped ? XFacets_Woocommerce::begin_submitted_render( $result instanceof \XFacets\Models\XFacets_Submitted_Listing ? $result : null ) : null;
		if ( $scoped && ! $result instanceof \XFacets\Models\XFacets_Submitted_Listing ) {
			XFacets_Woocommerce::set_woocommerce_loop_from_page_facets( $result );
		}
		ob_start();
		try {
			xfacets()->get_template( 'shortcodes/search-results', array( 'product_ids' => $product_ids ) );
		} finally {
			$html = (string) ob_get_clean();
			if ( null !== $render_context ) {
				XFacets_Woocommerce::restore_submitted_render( $render_context );
			}
			if ( $switched_locale ) {
				restore_previous_locale();
			}
		}
		return $html;
	}

	/**
	 * A refusal the frontend can act on, with no detail about why Elasticsearch is unhappy.
	 *
	 * @param int    $status
	 * @param string $code
	 * @param int    $retry_after Seconds.
	 *
	 * @return WP_REST_Response
	 */
	private function service_response( $status, $code, $retry_after ) {
		$response = new WP_REST_Response(
			array(
				'code'        => $code,
				'retry_after' => max( 0, (int) $retry_after ),
			),
			$status
		);

		if ( $retry_after > 0 ) {
			$response->header( 'Retry-After', (string) max( 1, (int) $retry_after ) );
		}

		return $response;
	}
}

return XFacets_REST_Search_Controller::instance();

<?php
/**
 * Shared rate limiting and circuit breaking for the public REST endpoints.
 *
 * @package XFacets/Controllers
 */

defined( 'ABSPATH' ) || exit;

/**
 * Per-IP request budget plus an Elasticsearch circuit breaker, for REST routes that anyone can
 * call without authentication.
 *
 * Both public routes — autosuggest and product search — turn one anonymous HTTP request into one
 * Elasticsearch query. Without a nonce there is nothing making a caller a browser, so the
 * endpoint itself has to be the thing that refuses to amplify. Each route gets its own instance
 * with its own budget: facet navigation and keystroke suggestions have very different traffic
 * shapes, and one shared counter would either throttle browsing or leave suggestions wide open.
 *
 * Extracted from the autosuggest controller unchanged. The filter names, transient keys, cache
 * group and defaults it is constructed with in that controller are identical to the values that
 * were hard-coded there, so existing sites keep their tuning and their live transients.
 *
 * @since 1.0.0
 */
class XFacets_REST_Traffic_Guard {

	/** @var string Object-cache group, also used for rate-limit counters. */
	private $cache_group;

	/** @var string Transient key holding the circuit state. */
	private $circuit_transient;

	/** @var string Filter name for the rate-limit policy. */
	private $rate_filter;

	/** @var string Filter name for the circuit-breaker policy. */
	private $circuit_filter;

	/** @var array Default rate-limit policy. */
	private $rate_defaults;

	/** @var array Default circuit-breaker policy. */
	private $circuit_defaults;

	/**
	 * @param string $cache_group
	 * @param string $circuit_transient
	 * @param string $rate_filter
	 * @param string $circuit_filter
	 * @param array  $rate_defaults    Keys: limit, window.
	 * @param array  $circuit_defaults Keys: failures, cooldown, slow_seconds.
	 */
	public function __construct(
		$cache_group,
		$circuit_transient,
		$rate_filter,
		$circuit_filter,
		array $rate_defaults = array(),
		array $circuit_defaults = array()
	) {
		$this->cache_group       = (string) $cache_group;
		$this->circuit_transient = (string) $circuit_transient;
		$this->rate_filter       = (string) $rate_filter;
		$this->circuit_filter    = (string) $circuit_filter;

		// `array_merge` rather than `wp_parse_args`: this class is constructed inside the
		// focused test harnesses, which load a controller file and a handful of stubs rather
		// than WordPress, and there is nothing here worth a dependency on WordPress for.
		$this->rate_defaults = array_merge(
			array(
				'limit'  => 120,
				'window' => MINUTE_IN_SECONDS,
			),
			$rate_defaults
		);

		$this->circuit_defaults = array_merge(
			array(
				'failures'     => 3,
				'cooldown'     => 30,
				'slow_seconds' => 1.5,
			),
			$circuit_defaults
		);
	}

	/**
	 * Spend one unit of this caller's budget.
	 *
	 * @param mixed       $request Passed to the policy filter so a site can vary limits per route.
	 * @param string|null $subject Who spends the budget. Null keeps the per-IP counter of the
	 *                             public routes; an authenticated caller passes e.g. `user:<id>`.
	 *
	 * @return true|WP_Error `xfacets_rate_limited` with a `retry_after` in the error data.
	 */
	public function consume_request_budget( $request, ?string $subject = null ) {
		/**
		 * Filters the per-visitor request budget of one public REST route.
		 *
		 * The hook name is fixed by the route's controller when it constructs this guard. Read once
		 * per request, when the route spends the caller's budget. The result is cast to an array and
		 * clamped: `limit` 1–600 requests per `window` of 10–300 seconds; a missing key keeps the
		 * route default.
		 *
		 * @hook xfacets_search_products_rate_limit Product refinement route. Default 90 requests per 60 seconds.
		 * @hook xfacets_search_suggest_rate_limit Autosuggest route. Default 120 requests per 60 seconds.
		 * @hook xfacets_facet_usage_events_rate_limit Facet usage events route. Default 30 requests per 60 seconds.
		 * @hook xfacets_mcp_rate_limit Gateway-backed site MCP tools, counted per WordPress user. Default 20 calls per 60 seconds.
		 * @xfacets-dynamic-source XFacets_REST_Traffic_Guard::__construct() $rate_filter
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend none
		 * @xfacets-surface rest
		 * @xfacets-source-since 0.1.0 42f5d5d3 xfacets_search_suggest_rate_limit
		 * @xfacets-source-since 0.1.0 b2ae8794 xfacets_search_products_rate_limit
		 * @xfacets-source-since 0.1.9 8f7de271 xfacets_facet_usage_events_rate_limit
		 *
		 * @param array $policy  Route defaults: `limit` and `window` in seconds.
		 * @param mixed $request Current REST request.
		 * @return array Policy.
		 */
		$policy = (array) apply_filters( $this->rate_filter, $this->rate_defaults, $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Route-specific xfacets_* filter names set in constructor.
		$limit  = max( 1, min( 600, (int) ( $policy['limit'] ?? $this->rate_defaults['limit'] ) ) );
		$window = max( 10, min( 300, (int) ( $policy['window'] ?? $this->rate_defaults['window'] ) ) );
		$now    = time();
		$bucket = (int) floor( $now / $window );
		$ip     = null !== $subject ? $subject : ( isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown' );

		// The IP is hashed with a rotating salt rather than stored: the counter needs to tell
		// callers apart, not to record who visited the shop.
		$salt  = wp_salt( 'nonce' ) . gmdate( 'Y-m-d-H', $now );
		$key   = 'xfacets_rl_' . hash_hmac( 'sha256', $this->cache_group . '|' . $ip . '|' . $bucket, $salt );
		$retry = $window - ( $now % $window );

		if ( wp_using_ext_object_cache() ) {
			if ( wp_cache_add( $key, 1, $this->cache_group, $retry + 1 ) ) {
				return true;
			}

			$count = wp_cache_incr( $key, 1, $this->cache_group );
			if ( false === $count ) {
				wp_cache_set( $key, 1, $this->cache_group, $retry + 1 );
				$count = 1;
			}

			return $count <= $limit
				? true
				: new WP_Error( 'xfacets_rate_limited', '', array( 'retry_after' => max( 1, $retry ) ) );
		}

		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return new WP_Error( 'xfacets_rate_limited', '', array( 'retry_after' => max( 1, $retry ) ) );
		}

		set_transient( $key, $count + 1, $retry + 1 );

		return true;
	}

	/**
	 * @return array
	 */
	public function get_circuit_policy() {
		/**
		 * Filters the backend circuit-breaker policy of one public REST route.
		 *
		 * The hook name is fixed by the route's controller when it constructs this guard. Read whenever
		 * the route evaluates its circuit breaker: backend failures and slow responses. The result is
		 * cast to an array and clamped: `failures` 1–10, `cooldown` 5–300 seconds, `slow_seconds`
		 * 0.1–10; a missing key keeps the route default.
		 *
		 * @hook xfacets_search_products_circuit_breaker Product refinement route. Defaults: 3 failures, 30 s cooldown, 2.5 s slow threshold.
		 * @hook xfacets_search_suggest_circuit_breaker Autosuggest route. Defaults: 3 failures, 30 s cooldown, 1.5 s slow threshold.
		 * @hook xfacets_facet_usage_events_circuit_breaker Facet usage events route. Defaults: 3 failures, 30 s cooldown, 1.5 s slow threshold.
		 * @hook xfacets_mcp_circuit_breaker Gateway-backed site MCP tools. Defaults: 3 failures, 30 s cooldown, 1.5 s slow threshold.
		 * @xfacets-dynamic-source XFacets_REST_Traffic_Guard::__construct() $circuit_filter
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-stability xfacets_facet_usage_events_circuit_breaker legacy
		 * @xfacets-inactive xfacets_facet_usage_events_circuit_breaker The facet usage events route only spends the request budget; it never records failures or timings, so this policy is never read.
		 * @xfacets-stability xfacets_mcp_circuit_breaker legacy
		 * @xfacets-inactive xfacets_mcp_circuit_breaker The site MCP tools only spend the per-user request budget; they never record failures or timings, so this policy is never read.
		 * @xfacets-backend none
		 * @xfacets-surface rest
		 * @xfacets-source-since 0.1.0 42f5d5d3 xfacets_search_suggest_circuit_breaker
		 * @xfacets-source-since 0.1.0 b2ae8794 xfacets_search_products_circuit_breaker
		 * @xfacets-source-since 0.1.9 8f7de271 xfacets_facet_usage_events_circuit_breaker
		 *
		 * @param array $policy Route defaults: `failures`, `cooldown` and `slow_seconds`.
		 * @return array Policy.
		 */
		$policy = (array) apply_filters( $this->circuit_filter, $this->circuit_defaults ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Route-specific xfacets_* filter names set in constructor.

		return array(
			'failures'     => max( 1, min( 10, (int) ( $policy['failures'] ?? $this->circuit_defaults['failures'] ) ) ),
			'cooldown'     => max( 5, min( 300, (int) ( $policy['cooldown'] ?? $this->circuit_defaults['cooldown'] ) ) ),
			// Cast after clamping: `min()` returns the argument it picked, so an out-of-range
			// value clamped against the integer literal would come back as an int.
			'slow_seconds' => (float) max( 0.1, min( 10, (float) ( $policy['slow_seconds'] ?? $this->circuit_defaults['slow_seconds'] ) ) ),
		);
	}

	/**
	 * @return int Seconds until the circuit closes, 0 when it is closed.
	 */
	public function get_circuit_retry_after() {
		$state = get_transient( $this->circuit_transient );

		if ( ! is_array( $state ) || empty( $state['open_until'] ) ) {
			return 0;
		}

		return max( 0, (int) $state['open_until'] - time() );
	}

	/**
	 * @return void
	 */
	public function record_circuit_failure() {
		$policy = $this->get_circuit_policy();
		$state  = get_transient( $this->circuit_transient );
		$state  = is_array( $state ) ? $state : array(
			'failures'   => 0,
			'open_until' => 0,
		);

		$state['failures'] = (int) $state['failures'] + 1;

		if ( $state['failures'] >= $policy['failures'] ) {
			$state['open_until'] = time() + $policy['cooldown'];
		}

		set_transient( $this->circuit_transient, $state, $policy['cooldown'] );
	}

	/**
	 * @return void
	 */
	public function reset_circuit() {
		delete_transient( $this->circuit_transient );
	}

	/**
	 * Record the outcome of one Elasticsearch call.
	 *
	 * A slow success counts as a failure on purpose: an Elasticsearch node that answers in three
	 * seconds is failing the storefront just as surely as one that refuses the connection, and
	 * waiting for it to time out completely is the expensive way to find out.
	 *
	 * @param float $elapsed_seconds
	 *
	 * @return void
	 */
	public function record_timing( $elapsed_seconds ) {
		if ( $elapsed_seconds >= $this->get_circuit_policy()['slow_seconds'] ) {
			$this->record_circuit_failure();

			return;
		}

		$this->reset_circuit();
	}
}

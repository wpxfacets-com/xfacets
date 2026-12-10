<?php
/**
 * Query-free request budgets for semantic Search Analytics delivery.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Bounds anonymous write amplification without persisting search terms or term hashes locally. */
final class XFacets_Search_Analytics_Budget {

	const CACHE_GROUP       = 'xfacets_search_analytics_budget';
	const CALLER_LIMIT      = 30;
	const CALLER_WINDOW     = 60;
	const DAILY_WRITE_LIMIT = 50000;

	/** Spend one query-free caller and site-wide write unit before deferring an event. */
	public function consume_request() {
		$policy = $this->policy();
		$now    = time();
		$window = $policy['caller_window'];
		$bucket = (int) floor( $now / $window );
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: 'unknown';
		$salt   = wp_salt( 'nonce' ) . gmdate( 'Y-m-d-H', $now );
		$caller = 'caller_' . hash_hmac( 'sha256', $ip . '|' . $bucket, $salt );
		$retry  = $window - ( $now % $window );

		if ( ! $this->consume_counter( $caller, $policy['caller_limit'], $retry + 1 ) ) {
			return $this->error( 'caller_budget_exhausted' );
		}

		$daily = 'daily_' . gmdate( 'Ymd', $now );
		if ( ! $this->consume_counter( $daily, $policy['daily_write_limit'], DAY_IN_SECONDS + HOUR_IN_SECONDS ) ) {
			return $this->error( 'daily_write_budget_exhausted' );
		}

		return true;
	}

	private function policy(): array {
		/**
		 * Filters the Search Analytics write budget.
		 *
		 * Read each time a search event is about to be recorded. The result is clamped: `caller_limit`
		 * 1–300 per `caller_window` of 10–300 seconds, and `daily_write_limit` 100–1,000,000.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend none
		 * @xfacets-surface page
		 * @xfacets-source-since 0.1.0 89a4a498
		 *
		 * @param array $policy `caller_limit` 30, `caller_window` 60 and `daily_write_limit` 50000.
		 * @return array Policy.
		 */
		$policy = (array) apply_filters(
			'xfacets_search_analytics_budget_policy',
			array(
				'caller_limit'      => self::CALLER_LIMIT,
				'caller_window'     => self::CALLER_WINDOW,
				'daily_write_limit' => self::DAILY_WRITE_LIMIT,
			)
		);

		return array(
			'caller_limit'      => max( 1, min( 300, (int) ( $policy['caller_limit'] ?? self::CALLER_LIMIT ) ) ),
			'caller_window'     => max( 10, min( 300, (int) ( $policy['caller_window'] ?? self::CALLER_WINDOW ) ) ),
			'daily_write_limit' => max( 100, min( 1000000, (int) ( $policy['daily_write_limit'] ?? self::DAILY_WRITE_LIMIT ) ) ),
		);
	}

	private function consume_counter( string $key, int $limit, int $ttl ): bool {
		if ( wp_using_ext_object_cache() ) {
			if ( wp_cache_add( $key, 1, self::CACHE_GROUP, $ttl ) ) {
				return true;
			}
			$count = wp_cache_incr( $key, 1, self::CACHE_GROUP );

			return false !== $count && $count <= $limit;
		}

		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, $ttl );

		return true;
	}

	private function error( string $suffix ): WP_Error {
		return new WP_Error(
			'xfacets_search_analytics_' . $suffix,
			__( 'The search analytics budget is exhausted.', 'xfacets' )
		);
	}
}

<?php
/**
 * Per-user budget of the gateway-backed site MCP tools.
 *
 * @package XFacets/MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Twenty gateway-backed calls per user per minute by default, through the same counter the public
 * REST routes use, keyed by WordPress user instead of IP. Spent only by tools that may contact the
 * managed gateway; WordPress-local tools never spend it.
 */
final class XFacets_MCP_Rate_Limiter {

	/**
	 * Spend one unit of the current user's budget.
	 *
	 * @return true|WP_Error `xfacets_rate_limited` with `retry_after` in the error data.
	 */
	public static function consume(): true|WP_Error {
		$guard = new XFacets_REST_Traffic_Guard(
			'xfacets_mcp',
			'xfacets_mcp_circuit',
			'xfacets_mcp_rate_limit',
			'xfacets_mcp_circuit_breaker',
			array(
				'limit'  => 20,
				'window' => 60,
			)
		);

		return $guard->consume_request_budget( null, 'user:' . get_current_user_id() );
	}

	/** Seconds to wait from a refusal of `consume()`. */
	public static function retry_after( WP_Error $error ): int {
		$data = $error->get_error_data();

		return max( 1, (int) ( is_array( $data ) ? ( $data['retry_after'] ?? 60 ) : 60 ) );
	}
}

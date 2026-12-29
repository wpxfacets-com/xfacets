<?php
/**
 * Short-lived transient cache for gateway entitlements and negotiated search capabilities.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

/**
 * Reads, validates, stores, and flushes the short-lived gateway entitlement and
 * search-capability transients bound to an exact `XFacets_Index_Slot_Assignment`.
 */
final class XFacets_Gateway_Entitlement_Cache {

	/** Drop the short-lived entitlement token and capabilities cache. */
	public static function flush(): void {
		delete_transient( XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT );
		delete_transient( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT );
		delete_transient( XFacets_Gateway_Client::ANALYTICS_CAPABILITY_TRANSIENT );
	}

	/**
	 * Read the cached entitlement transient if it is still valid for `$assignment` at `$now`.
	 *
	 * @param XFacets_Index_Slot_Assignment $assignment Active slot assignment.
	 * @param int                           $now        Current Unix timestamp.
	 * @return array|null
	 */
	public static function read_entitlement( XFacets_Index_Slot_Assignment $assignment, int $now ): ?array {
		$cached = get_transient( XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT );
		return self::valid_cached_entitlement( $cached, $assignment, $now ) ? $cached : null;
	}

	/**
	 * Persist a validated newly issued entitlement bound to `$assignment`.
	 *
	 * @param XFacets_Index_Slot_Assignment $assignment  Active slot assignment.
	 * @param array                         $issued      Control-plane response (`token`, `expires_at`).
	 * @param string                        $gateway_url Normalized HTTPS gateway base URL.
	 * @param int                           $now         Current Unix timestamp.
	 * @return array{token:string,gateway_url:string}
	 */
	public static function store_entitlement( XFacets_Index_Slot_Assignment $assignment, array $issued, string $gateway_url, int $now ): array {
		$stored = array(
			'cache_server_id'             => $assignment->cache_server_id(),
			'slot'                        => $assignment->slot(),
			'revision'                    => $assignment->revision(),
			'index_mode'                  => $assignment->index_mode(),
			'committed_manifest_revision' => $assignment->committed_manifest_revision(),
			'expires_at'                  => $issued['expires_at'],
			'gateway_url'                 => $gateway_url,
			'token'                       => $issued['token'],
		);
		set_transient(
			XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT,
			$stored,
			max( 1, min( 300, $stored['expires_at'] - $now ) )
		);

		return array(
			'token'       => $stored['token'],
			'gateway_url' => $stored['gateway_url'],
		);
	}

	/**
	 * Validate a cached entitlement transient against the active assignment and clock.
	 *
	 * @param mixed                         $cached     Raw transient value.
	 * @param XFacets_Index_Slot_Assignment $assignment Active slot assignment.
	 * @param int                           $now        Current Unix timestamp.
	 * @return bool
	 */
	public static function valid_cached_entitlement( $cached, XFacets_Index_Slot_Assignment $assignment, int $now ): bool {
		$keys        = array( 'cache_server_id', 'slot', 'revision', 'index_mode', 'committed_manifest_revision', 'expires_at', 'gateway_url', 'token' );
		$actual_keys = is_array( $cached ) ? array_keys( $cached ) : array();
		sort( $keys );
		sort( $actual_keys );

		$url_check = XFacets_Gateway_Payload_Validator::validate_base_url( $cached['gateway_url'] ?? null );

		return $keys === $actual_keys
			&& $assignment->cache_server_id() === ( $cached['cache_server_id'] ?? null )
			&& $assignment->slot() === ( $cached['slot'] ?? null )
			&& $assignment->revision() === ( $cached['revision'] ?? null )
			&& $assignment->index_mode() === ( $cached['index_mode'] ?? null )
			&& $assignment->committed_manifest_revision() === ( $cached['committed_manifest_revision'] ?? null )
			&& is_int( $cached['expires_at'] ?? null )
			&& $cached['expires_at'] > $now
			&& $cached['expires_at'] <= $now + XFacets_Gateway_Client::ENTITLEMENT_MAX_TTL
			&& is_string( $cached['token'] ?? null )
			&& 4096 >= strlen( $cached['token'] )
			&& 1 === preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $cached['token'] )
			&& true === $url_check['ok'];
	}

	/**
	 * Cache negotiated search capabilities for `$assignment`.
	 *
	 * @param XFacets_Index_Slot_Assignment $assignment         Active slot assignment.
	 * @param mixed                         $now                Current Unix timestamp from clock.
	 * @param bool                          $suggestions        Whether suggestions are enabled.
	 * @param bool                          $query_dsl_v1       Whether Query DSL v1 is enabled.
	 * @param bool                          $suggestion_matches Whether suggestion match modes are enabled.
	 * @return void
	 */
	public static function cache_search_capabilities( XFacets_Index_Slot_Assignment $assignment, $now, bool $suggestions, bool $query_dsl_v1, bool $suggestion_matches ): void {
		if ( ! is_int( $now ) || 0 > $now ) {
			return;
		}
		set_transient(
			XFacets_Gateway_Client::CAPABILITIES_TRANSIENT,
			array(
				'cache_server_id'    => $assignment->cache_server_id(),
				'slot'               => $assignment->slot(),
				'revision'           => $assignment->revision(),
				'expires_at'         => $now + XFacets_Gateway_Client::CAPABILITIES_TTL,
				'query_dsl_v1'       => $query_dsl_v1,
				'suggestions'        => $suggestions,
				'suggestion_matches' => $suggestion_matches,
			),
			XFacets_Gateway_Client::CAPABILITIES_TTL
		);
	}

	/**
	 * Read and validate cached search capabilities for `$assignment`.
	 *
	 * @param XFacets_Index_Slot_Assignment $assignment Active slot assignment.
	 * @param mixed                         $now        Current Unix timestamp from clock.
	 * @return array|null
	 */
	public static function read_search_capabilities( XFacets_Index_Slot_Assignment $assignment, $now ): ?array {
		$cached = get_transient( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT );
		return self::valid_cached_search_capabilities( $cached, $assignment, $now ) ? $cached : null;
	}

	/**
	 * Validate a cached capabilities transient against `$assignment` and `$now`.
	 *
	 * @param mixed                         $cached     Raw transient value.
	 * @param XFacets_Index_Slot_Assignment $assignment Active slot assignment.
	 * @param mixed                         $now        Current Unix timestamp from clock.
	 * @return bool
	 */
	public static function valid_cached_search_capabilities( $cached, XFacets_Index_Slot_Assignment $assignment, $now ): bool {
		return is_int( $now )
			&& 0 <= $now
			&& is_array( $cached )
			&& XFacets_Gateway_Payload_Validator::has_exact_keys( $cached, array( 'cache_server_id', 'slot', 'revision', 'expires_at', 'query_dsl_v1', 'suggestions', 'suggestion_matches' ) )
			&& $assignment->cache_server_id() === ( $cached['cache_server_id'] ?? null )
			&& $assignment->slot() === ( $cached['slot'] ?? null )
			&& $assignment->revision() === ( $cached['revision'] ?? null )
			&& is_int( $cached['expires_at'] ?? null )
			&& $cached['expires_at'] > $now
			&& $cached['expires_at'] <= $now + XFacets_Gateway_Client::CAPABILITIES_TTL
			&& is_bool( $cached['query_dsl_v1'] ?? null )
			&& is_bool( $cached['suggestions'] ?? null )
			&& is_bool( $cached['suggestion_matches'] ?? null );
	}

	/**
	 * Cache the negotiated gateway Search Analytics capability separately from search capabilities
	 * so existing search-capability transient consumers keep their exact 7-key contract.
	 *
	 * @param XFacets_Index_Slot_Assignment $assignment Active slot assignment.
	 * @param mixed                         $now        Current Unix timestamp from clock.
	 * @param bool                          $analytics  Whether gateway Search Analytics is supported.
	 * @return void
	 */
	public static function cache_analytics_capability( XFacets_Index_Slot_Assignment $assignment, $now, bool $analytics ): void {
		if ( ! is_int( $now ) || 0 > $now ) {
			return;
		}
		set_transient(
			XFacets_Gateway_Client::ANALYTICS_CAPABILITY_TRANSIENT,
			array(
				'cache_server_id' => $assignment->cache_server_id(),
				'slot'            => $assignment->slot(),
				'revision'        => $assignment->revision(),
				'expires_at'      => $now + XFacets_Gateway_Client::CAPABILITIES_TTL,
				'analytics'       => $analytics,
			),
			XFacets_Gateway_Client::CAPABILITIES_TTL
		);
	}

	/**
	 * Read the cached gateway Search Analytics capability for `$assignment`, or null if stale/missing.
	 *
	 * @param XFacets_Index_Slot_Assignment $assignment Active slot assignment.
	 * @param mixed                         $now        Current Unix timestamp from clock.
	 * @return bool|null
	 */
	public static function read_analytics_capability( XFacets_Index_Slot_Assignment $assignment, $now ): ?bool {
		$cached = get_transient( XFacets_Gateway_Client::ANALYTICS_CAPABILITY_TRANSIENT );
		if ( ! self::valid_cached_analytics_capability( $cached, $assignment, $now ) ) {
			return null;
		}

		return $cached['analytics'];
	}

	/**
	 * Validate a cached analytics capability transient against `$assignment` and `$now`.
	 *
	 * @param mixed                         $cached     Raw transient value.
	 * @param XFacets_Index_Slot_Assignment $assignment Active slot assignment.
	 * @param mixed                         $now        Current Unix timestamp from clock.
	 * @return bool
	 */
	public static function valid_cached_analytics_capability( $cached, XFacets_Index_Slot_Assignment $assignment, $now ): bool {
		return is_int( $now )
			&& 0 <= $now
			&& is_array( $cached )
			&& XFacets_Gateway_Payload_Validator::has_exact_keys( $cached, array( 'cache_server_id', 'slot', 'revision', 'expires_at', 'analytics' ) )
			&& $assignment->cache_server_id() === ( $cached['cache_server_id'] ?? null )
			&& $assignment->slot() === ( $cached['slot'] ?? null )
			&& $assignment->revision() === ( $cached['revision'] ?? null )
			&& is_int( $cached['expires_at'] ?? null )
			&& $cached['expires_at'] > $now
			&& $cached['expires_at'] <= $now + XFacets_Gateway_Client::CAPABILITIES_TTL
			&& is_bool( $cached['analytics'] ?? null );
	}
}

<?php
/**
 * Query-free local mirror of the control plane's subscription-level DPA status.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Caches the {status, version, accept_url} object frozen in
 * work/search-analytics-dpa-onboarding.md's "Read state" API contract, so
 * XFacets_Admin_Search_Analytics::get_bootstrap_state() can render it without contacting
 * wpxfacets.com on every admin page load — the object itself is only ever written from a value
 * XFacets_Index_Slot_API_Client::list_slots() already validated, never from browser input.
 *
 * A short TTL keeps the DPA and analytics tabs close to authoritative after the merchant returns
 * from accepting the agreement, without adding a network round trip to every settings-page render:
 * the cache is refreshed opportunistically whenever the settings page is viewed and the cache has
 * gone stale, not on every single page load.
 */
final class XFacets_Search_Analytics_Dpa_Cache {

	const OPTION_NAME = 'xfacets_search_analytics_dpa_status';
	const TTL_SECONDS = 60;

	/** @var callable(): int */
	private $now;

	/** @param callable|null $now Defaults to time(). Tests inject a fixed clock. */
	public function __construct( ?callable $now = null ) {
		$this->now = null !== $now ? $now : 'time';
	}

	/**
	 * Store a freshly validated DPA status object with the current time as its fetch stamp.
	 *
	 * @param array $dpa {status, version, accept_url} — already validated by the API client.
	 */
	public function store( array $dpa ): void {
		update_option(
			self::OPTION_NAME,
			array(
				'status'      => (string) ( $dpa['status'] ?? 'unavailable' ),
				'version'     => isset( $dpa['version'] ) ? $dpa['version'] : null,
				'accept_url'  => (string) ( $dpa['accept_url'] ?? '' ),
				'fetched_gmt' => ( $this->now )(),
			),
			false
		);
	}

	/**
	 * The cached object in the browser-safe {status, version, accept_url} shape, or null if never
	 * cached. An option written while the retired Facet Usage purpose existed may still hold its
	 * extra field; it is not projected, and the next refresh rewrites the option without it.
	 */
	public function get(): ?array {
		$stored = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $stored ) || ! isset( $stored['status'], $stored['accept_url'] ) ) {
			return null;
		}

		return array(
			'status'     => (string) $stored['status'],
			'version'    => array_key_exists( 'version', $stored ) ? $stored['version'] : null,
			'accept_url' => (string) $stored['accept_url'],
		);
	}

	/** When the cached status was last read from the control plane, or null if never. */
	public function fetched_at(): ?int {
		$stored = get_option( self::OPTION_NAME, null );

		return is_array( $stored ) && isset( $stored['status'], $stored['accept_url'], $stored['fetched_gmt'] ) && is_int( $stored['fetched_gmt'] )
			? $stored['fetched_gmt']
			: null;
	}

	/** Whether the cache is missing or old enough that a page view should trigger a refresh. */
	public function is_stale(): bool {
		$stored = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $stored ) || ! isset( $stored['fetched_gmt'] ) ) {
			return true;
		}

		return ( ( $this->now )() - (int) $stored['fetched_gmt'] ) >= self::TTL_SECONDS;
	}
}

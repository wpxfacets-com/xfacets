<?php
/**
 * Search analytics request eligibility and request-local marker consumption.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Applies fail-closed eligibility gates without contacting Elasticsearch. */
final class XFacets_Search_Analytics_Policy {

	private XFacets_Search_Analytics_State $state;

	/** @var array<string, true> */
	private array $consumed_markers = array();

	public function __construct( ?XFacets_Search_Analytics_State $state = null ) {
		$this->state = $state ?: new XFacets_Search_Analytics_State();
	}

	/** @return true|WP_Error */
	public function check( XFacets_Search_Analytics_Candidate $candidate ) {
		if ( ! $this->state->is_enabled() ) {
			return $this->error( 'disabled' );
		}

		if ( defined( 'XFACETS_DISABLE_SEARCH_ANALYTICS' ) && XFACETS_DISABLE_SEARCH_ANALYTICS ) {
			return $this->error( 'suppressed' );
		}

		$assignment = class_exists( '\\XFacets\\Indexables\\XFacets_Index_Slot_Assignment' )
			? \XFacets\Indexables\XFacets_Index_Slot_Assignment::current()
			: null;
		if ( ! $assignment || ! $assignment->analytics_eligible() || $assignment->requires_full_sync() ) {
			return $this->error( 'managed_main_required' );
		}

		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_woocommerce' ) ) {
			return $this->error( 'merchant_user' );
		}

		if ( $candidate->is_rest_request() ) {
			return $this->error( 'rest_request' );
		}

		if ( 1 !== $candidate->page() || 0 !== $candidate->offset() ) {
			return $this->error( 'not_first_page' );
		}

		if ( $candidate->has_search_facet() ) {
			return $this->error( 'active_search_facet' );
		}

		if ( ! $this->is_valid_marker( $candidate->event_id() ) ) {
			return $this->error( 'invalid_marker' );
		}

		if ( ! self::visitor_consent() ) {
			return $this->error( 'no_consent' );
		}

		// The suppression seam is intentionally query-free. A site may disable collection for
		// maintenance/tests, but the privacy boundary does not hand raw terms to callbacks.
		/**
		 * Filters whether an otherwise eligible search is recorded by Search Analytics.
		 *
		 * Runs after every built-in eligibility check passed, on a first-paint storefront search. It
		 * deliberately receives no search terms. Only an exact `true` allows recording.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend none
		 * @xfacets-surface page
		 * @xfacets-source-since 0.1.0 89a4a498
		 *
		 * @param bool $allowed Whether to record. Default true.
		 * @return bool Exactly true to record.
		 */
		$allowed = function_exists( 'apply_filters' )
			? apply_filters( 'xfacets_search_analytics_should_record', true )
			: true;
		if ( true !== $allowed ) {
			return $this->error( 'suppressed' );
		}

		return true;
	}

	/**
	 * Consume the marker after direct Elasticsearch success, immediately before building a delta.
	 *
	 * @return true|WP_Error
	 */
	public function consume( XFacets_Search_Analytics_Candidate $candidate ) {
		$eligible = $this->check( $candidate );
		if ( is_wp_error( $eligible ) ) {
			return $eligible;
		}

		$marker = strtolower( $candidate->event_id() );
		if ( isset( $this->consumed_markers[ $marker ] ) ) {
			return $this->error( 'duplicate_marker' );
		}

		$this->consumed_markers[ $marker ] = true;

		return true;
	}

	/**
	 * Whether visitor consent allows recording the current storefront search request.
	 *
	 * When the WP Consent API plugin is active, its `statistics` category decides via
	 * `wp_has_consent( 'statistics' )`. Sites using another consent tool may refuse collection
	 * for a visitor by returning false from `xfacets_search_analytics_visitor_consent`.
	 * Both checks are vetoes: either one refuses, and the filter cannot override an API refusal.
	 *
	 * @return bool
	 */
	public static function visitor_consent(): bool {
		$api     = function_exists( 'wp_has_consent' );
		$consent = self::integration_allows( $api, $api ? wp_has_consent( 'statistics' ) : null );

		/**
		 * Filters whether the current storefront visitor may be included in Search Analytics.
		 *
		 * Runs on an otherwise eligible first-paint storefront search before any term leaves the
		 * site. Deliberately receives no search terms. Return false to refuse a visitor your
		 * consent tool has not cleared; the filter cannot override a WP Consent API refusal.
		 *
		 * @since 0.2.0
		 * @xfacets-stability public
		 * @xfacets-backend none
		 * @xfacets-surface page
		 * @xfacets-source-since 0.2.0 897d997e
		 *
		 * @param bool $consent The WP Consent API's statistics answer, or true when it is absent.
		 * @return bool False to refuse.
		 */
		$filtered = function_exists( 'apply_filters' )
			? apply_filters( 'xfacets_search_analytics_visitor_consent', $consent )
			: $consent;

		return $consent && false !== $filtered;
	}

	/**
	 * Pure WP Consent API decision: without the API nothing refuses; with it, `statistics`
	 * consent must be explicitly granted (`true`).
	 *
	 * @param bool  $api_present Whether `wp_has_consent()` exists.
	 * @param mixed $native      Result of `wp_has_consent( 'statistics' )` when present.
	 * @return bool
	 */
	public static function integration_allows( bool $api_present, $native ): bool {
		return ! $api_present || true === $native;
	}

	private function is_valid_marker( string $marker ): bool {
		return 1 === preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
			$marker
		);
	}

	private function error( string $suffix ): WP_Error {
		return new WP_Error(
			'xfacets_search_analytics_' . $suffix,
			__( 'The search request is not eligible for analytics.', 'xfacets' )
		);
	}
}

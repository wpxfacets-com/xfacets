<?php
/**
 * Search-flow integration for one request-local Search Analytics event.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Keeps candidate preparation and result recording transport-neutral and fail-closed. */
final class XFacets_Search_Analytics_Runtime {

	private static ?self $instance = null;

	private XFacets_Search_Analytics_Policy $policy;
	private ?XFacets_Search_Analytics_Recorder $recorder;

	public function __construct(
		?XFacets_Search_Analytics_Recorder $recorder = null,
		?XFacets_Search_Analytics_Policy $policy = null
	) {
		$this->policy   = $policy ?: new XFacets_Search_Analytics_Policy();
		$this->recorder = $recorder;
	}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Build a preliminary candidate only when the query-free policy already permits the request.
	 * The query builder later replaces it with the finalized facet context.
	 */
	public function candidate_from_request(
		?string $query,
		int $page,
		int $offset,
		bool $rest_request = false
	): ?XFacets_Search_Analytics_Candidate {
		if ( null === $query || '' === $query ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront search request; marker only excludes synthetic traffic.
		if ( isset( $_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] ) && ! is_scalar( $_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront search request; marker only excludes synthetic traffic.
		$raw_marker = isset( $_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront search request; marker only excludes synthetic traffic.
			? sanitize_text_field( wp_unslash( (string) $_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] ) )
			: '';

		$language  = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$candidate = new XFacets_Search_Analytics_Candidate(
			$query,
			is_string( $language ) ? $language : '',
			$raw_marker,
			$page,
			$offset,
			false,
			false,
			$rest_request
		);

		return is_wp_error( $this->policy->check( $candidate ) ) ? null : $candidate;
	}

	/**
	 * Defer one aggregate only for an exact result from the managed transport.
	 *
	 * The caller intentionally ignores errors: analytics cannot alter the functional search.
	 *
	 * @return array|true|WP_Error
	 */
	public function record_response( $response ) {
		if (
			! $response instanceof \XFacets\Models\CacheServers\XFacets_Cache_Server_Res
			|| ! $response->managed_transport
			|| ! $response->analytics_exact_total
			|| ! ( $response->analytics_candidate instanceof XFacets_Search_Analytics_Candidate )
			|| 'gateway' !== $response->product_transport
			|| '' !== $response->analytics_product_index
		) {
			return true;
		}

		$candidate = $response->analytics_candidate;
		$final     = (int) $response->count;
		$scope     = $candidate->has_non_search_filters()
			? $response->analytics_keyword_scope_count
			: $final;

		if ( 'eq' !== $response->count_rel || $final < 0 || null === $scope || $scope < 0 ) {
			return $this->error( 'invalid_result_metadata' );
		}

		return $this->recorder()->record_gateway( $candidate, $final, $scope );
	}

	private function recorder(): XFacets_Search_Analytics_Recorder {
		if ( null === $this->recorder ) {
			$app             = function_exists( 'xfacets' ) ? xfacets() : null;
			$services        = is_object( $app ) ? get_object_vars( $app ) : array();
			$client          = $services['gateway_client'] ?? null;
			$gateway_adapter = $client instanceof XFacets_Gateway_Client
				? new XFacets_Gateway_Search_Analytics_Adapter( $client )
				: null;
			$dispatcher      = new XFacets_Search_Analytics_Dispatcher( null, null, null, $gateway_adapter );
			$this->recorder  = new XFacets_Search_Analytics_Recorder(
				$dispatcher,
				$this->policy
			);
		}

		return $this->recorder;
	}

	private function error( string $suffix ): WP_Error {
		return new WP_Error(
			'xfacets_search_analytics_' . $suffix,
			__( 'The managed search result is not eligible for analytics.', 'xfacets' )
		);
	}
}

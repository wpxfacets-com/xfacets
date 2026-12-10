<?php
/**
 * Transport-neutral orchestration boundary for a validated search analytics event.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Converts one valid managed search outcome into one best-effort aggregate update. */
final class XFacets_Search_Analytics_Recorder {

	private XFacets_Search_Analytics_Policy $policy;
	private XFacets_Search_Analytics_Normalizer $normalizer;
	private XFacets_Search_Analytics_Scrubber $scrubber;
	private XFacets_Search_Analytics_Dispatcher $dispatcher;

	public function __construct(
		XFacets_Search_Analytics_Dispatcher $dispatcher,
		?XFacets_Search_Analytics_Policy $policy = null,
		?XFacets_Search_Analytics_Normalizer $normalizer = null,
		?XFacets_Search_Analytics_Scrubber $scrubber = null
	) {
		$this->dispatcher = $dispatcher;
		$this->policy     = $policy ?: new XFacets_Search_Analytics_Policy();
		$this->normalizer = $normalizer ?: new XFacets_Search_Analytics_Normalizer();
		$this->scrubber   = $scrubber ?: new XFacets_Search_Analytics_Scrubber();
	}

	/** Record through the semantic gateway without deriving or carrying a physical target. */
	public function record_gateway(
		XFacets_Search_Analytics_Candidate $candidate,
		int $final_count,
		int $keyword_scope_count,
		?string $day = null
	) {
		$delta = $this->prepare_delta( $candidate, $final_count, $keyword_scope_count, $day );
		if ( is_wp_error( $delta ) ) {
			return $delta;
		}

		return $this->dispatcher->defer_gateway( $delta );
	}

	/** @return XFacets_Search_Analytics_Delta|WP_Error */
	private function prepare_delta(
		XFacets_Search_Analytics_Candidate $candidate,
		int $final_count,
		int $keyword_scope_count,
		?string $day
	) {
		$eligible = $this->policy->consume( $candidate );
		if ( is_wp_error( $eligible ) ) {
			return $eligible;
		}

		$normalized = $this->normalizer->normalize( $candidate->query(), $candidate->language(), $day );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		$accepted = $this->scrubber->accept( $normalized['query_text'] );
		if ( is_wp_error( $accepted ) ) {
			return $accepted;
		}

		return XFacets_Search_Analytics_Delta::from_normalized( $normalized, $final_count, $keyword_scope_count );
	}
}

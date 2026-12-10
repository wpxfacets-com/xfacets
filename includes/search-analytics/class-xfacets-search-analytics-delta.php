<?php
/**
 * Allowlisted daily search analytics delta.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Builds the exact document fields a future Elasticsearch scripted upsert may consume. */
final class XFacets_Search_Analytics_Delta {

	const SCHEMA_VERSION = 1;

	private string $document_id;
	private array $document;

	private function __construct( string $document_id, array $document ) {
		$this->document_id = $document_id;
		$this->document    = $document;
	}

	/**
	 * Build one counter delta from a normalized term and authoritative result totals.
	 *
	 * @param array $normalized          Output from XFacets_Search_Analytics_Normalizer::normalize().
	 * @param int   $final_count        Exact hits.total.value after post_filter.
	 * @param int   $keyword_scope_count Exact keyword scope total before visitor facet filters.
	 * @return self|WP_Error
	 */
	public static function from_normalized( array $normalized, int $final_count, int $keyword_scope_count ) {
		$required = array( 'day', 'lang', 'query_hash', 'query_text', 'query_norm', 'document_id' );
		foreach ( $required as $field ) {
			if ( ! isset( $normalized[ $field ] ) || ! is_string( $normalized[ $field ] ) || '' === $normalized[ $field ] ) {
				return new WP_Error(
					'xfacets_search_analytics_invalid_normalized_term',
					__( 'The normalized search analytics term is incomplete.', 'xfacets' )
				);
			}
		}

		if ( $final_count < 0 || $keyword_scope_count < 0 || $final_count > $keyword_scope_count ) {
			return new WP_Error(
				'xfacets_search_analytics_invalid_result_counts',
				__( 'The search analytics result counts are invalid.', 'xfacets' )
			);
		}

		$document = array(
			'day'                        => $normalized['day'],
			'lang'                       => $normalized['lang'],
			'query_hash'                 => $normalized['query_hash'],
			'query_text'                 => $normalized['query_text'],
			'query_norm'                 => $normalized['query_norm'],
			'search_count'               => 1,
			'zero_result_count'          => 0 === $keyword_scope_count ? 1 : 0,
			'filtered_zero_result_count' => $keyword_scope_count > 0 && 0 === $final_count ? 1 : 0,
			'result_count_sum'           => $final_count,
			'result_count_min'           => $final_count,
			'result_count_max'           => $final_count,
			'schema_version'             => self::SCHEMA_VERSION,
		);

		return new self( $normalized['document_id'], $document );
	}

	public function document_id(): string {
		return $this->document_id;
	}

	/** @return array<string, int|string> */
	public function document(): array {
		return $this->document;
	}
}

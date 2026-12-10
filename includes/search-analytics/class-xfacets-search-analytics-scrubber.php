<?php
/**
 * Conservative reject-not-mask privacy scrubber for search analytics.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Rejects complete events that contain an obvious personal-data pattern. */
final class XFacets_Search_Analytics_Scrubber {

	/** @return true|WP_Error */
	public function accept( string $query ) {
		$patterns = array(
			'email'            => '/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/iu',
			'iban'             => '/\b[A-Z]{2}\s?\d{2}(?:[\s-]?[A-Z0-9]){11,30}\b/iu',
			'order_or_account' => '/\b(?:order|comand(?:a|ă)|account|cont|customer|client)\s*(?:id|nr\.?|number|#)?\s*[:#-]?\s*[A-Z0-9][A-Z0-9-]{3,}\b/iu',
			'address'          => '/\b(?:strada|str\.|street|st\.|road|rd\.|avenue|ave\.|calea|bulevard(?:ul)?|bd\.|straße|strasse|weg|platz)\s+[\p{L}\p{M} .\'’-]{2,}\s+\d{1,5}\b/iu',
		);

		foreach ( $patterns as $code => $pattern ) {
			if ( 1 === preg_match( $pattern, $query ) ) {
				return $this->error( $code );
			}
		}

		$digits_only = preg_replace( '/\D+/', '', $query );
		if ( is_string( $digits_only ) && strlen( $digits_only ) >= 13 ) {
			return $this->error( 'long_digit_sequence' );
		}

		if ( 1 === preg_match( '/(?<![\p{L}\p{N}])(?:\+|00)?\d(?:[\s().-]*\d){7,14}(?![\p{L}\p{N}])/u', $query ) ) {
			return $this->error( 'phone' );
		}

		return true;
	}

	private function error( string $code ): WP_Error {
		return new WP_Error(
			'xfacets_search_analytics_rejected_' . $code,
			__( 'The search term is not eligible for analytics.', 'xfacets' )
		);
	}
}

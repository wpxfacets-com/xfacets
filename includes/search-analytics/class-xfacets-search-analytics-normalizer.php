<?php
/**
 * Deterministic search analytics term normalization.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Produces the bounded, language-aware daily aggregation key without changing search meaning. */
final class XFacets_Search_Analytics_Normalizer {

	const MIN_CODEPOINTS     = 2;
	const MAX_CODEPOINTS     = 100;
	const MAX_LANGUAGE_BYTES = 20;

	/**
	 * @param mixed       $query    The same query text the product search executed.
	 * @param mixed       $language Server-side language candidate; resolved through the allowlist.
	 * @param string|null $day      UTC Y-m-d, injectable for deterministic tests.
	 * @return array|WP_Error
	 */
	public function normalize( $query, $language, ?string $day = null ) {
		if ( ! is_string( $query ) && ! is_int( $query ) && ! is_float( $query ) ) {
			return $this->error( 'invalid_query_type', 'Search analytics accepts scalar text only.' );
		}

		$query = (string) $query;
		$query = function_exists( 'wp_unslash' ) ? wp_unslash( $query ) : stripslashes( $query );
		$query = function_exists( 'sanitize_text_field' )
			? sanitize_text_field( $query )
			: trim( wp_strip_all_tags( $query ) );

		// Preserve word boundaries carried by common whitespace controls before removing the rest.
		$query = preg_replace( '/[\r\n\t\f\v]+/u', ' ', $query );
		// Cc removes remaining control characters; Cf includes zero-width and bidi formatting.
		$query = preg_replace( '/[\p{Cc}\p{Cf}]+/u', '', $query );
		if ( null === $query ) {
			return $this->error( 'invalid_utf8', 'The search analytics term is not valid UTF-8.' );
		}

		if ( class_exists( '\\Normalizer' ) ) {
			$normalized = \Normalizer::normalize( $query, \Normalizer::FORM_C );
			if ( false !== $normalized ) {
				$query = $normalized;
			}
		}

		$query = preg_replace( '/[\p{Z}\s]+/u', ' ', trim( $query ) );
		if ( null === $query || '' === $query ) {
			return $this->error( 'empty_query', 'The search analytics term is empty after normalization.' );
		}

		$length = $this->codepoint_length( $query );
		if ( $length < self::MIN_CODEPOINTS || $length > self::MAX_CODEPOINTS ) {
			return $this->error( 'invalid_query_length', 'The search analytics term length is outside the accepted range.' );
		}

		$query_norm = $this->unicode_lowercase( $query );
		if ( is_wp_error( $query_norm ) ) {
			return $query_norm;
		}

		$resolved_language = function_exists( 'xfacets_resolve_search_bar_language' )
			? xfacets_resolve_search_bar_language( $language )
			: $this->fallback_language( $language );
		if ( '' === $resolved_language || strlen( $resolved_language ) > self::MAX_LANGUAGE_BYTES ) {
			return $this->error( 'invalid_language', 'The search analytics language is invalid.' );
		}

		$day = null === $day ? gmdate( 'Y-m-d' ) : $day;
		if ( ! $this->is_valid_day( $day ) ) {
			return $this->error( 'invalid_day', 'The search analytics UTC day is invalid.' );
		}

		return array(
			'day'         => $day,
			'lang'        => $resolved_language,
			'query_hash'  => hash( 'sha256', $query_norm ),
			'query_text'  => $query,
			'query_norm'  => $query_norm,
			'document_id' => hash( 'sha256', $day . "\n" . $resolved_language . "\n" . $query_norm ),
		);
	}

	private function unicode_lowercase( string $query ) {
		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( $query, 'UTF-8' );
		}

		// ASCII remains deterministic without mbstring. Reject non-ASCII uppercase rather than
		// silently split one term into different daily keys on a reduced PHP build.
		if ( preg_match( '/[^\x00-\x7F]/', $query ) && preg_match( '/\p{Lu}/u', $query ) ) {
			return $this->error( 'unicode_lowercase_unavailable', 'Unicode lowercase support is unavailable.' );
		}

		return strtolower( $query );
	}

	private function codepoint_length( string $value ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $value, 'UTF-8' );
		}

		$count = preg_match_all( '/./us', $value, $matches );

		return false === $count ? 0 : $count;
	}

	private function fallback_language( $value ): string {
		$value = is_scalar( $value ) ? str_replace( '-', '_', (string) $value ) : '';
		$value = preg_replace( '/[^A-Za-z0-9_]/', '', $value );

		return substr( (string) $value, 0, self::MAX_LANGUAGE_BYTES );
	}

	private function is_valid_day( string $day ): bool {
		$date = \DateTimeImmutable::createFromFormat(
			'!Y-m-d',
			$day,
			new \DateTimeZone( 'UTC' )
		);

		return false !== $date && $date->format( 'Y-m-d' ) === $day;
	}

	private function error( string $suffix, string $message ): WP_Error {
		return new WP_Error( 'xfacets_search_analytics_' . $suffix, $message );
	}
}

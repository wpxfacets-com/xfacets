<?php
/**
 * Strict parsing of a Query Debugger Playground body.
 *
 * @package XFacets/Debug
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns the JSON text an administrator edited into the exact `_search` body to transmit.
 *
 * JSON objects stay `stdClass`, so `{}` and `[]` keep their meaning on the wire. Text whose
 * meaning would be silently changed by decoding — a duplicated key, where only the last value
 * survives — is refused, as is anything the managed contract would refuse anyway, with a reason
 * an administrator can act on. The gateway remains the authority: these checks only fail earlier
 * and more clearly. Nothing here applies `xfacets_search_query_dsl`.
 */
final class XFacets_Query_Debugger_Body {

	/** Encoded bytes of the managed search request, measured on the compact body. */
	const MAX_BYTES = 262144;

	/** Edited text, indentation included: formatted bodies are several times their encoded size. */
	const MAX_TEXT_BYTES = 1048576;

	/** Nesting the plugin client accepts. */
	const MAX_DEPTH = 32;

	/** Request nodes the gateway accepts. */
	const MAX_NODES = 2000;

	/** Top-level keys of the managed Query DSL v1 body. */
	const ALLOWED_KEYS = array( '_source', 'aggs', 'aggregations', 'from', 'min_score', 'post_filter', 'query', 'size', 'sort', 'track_scores', 'track_total_hits' );

	/** Keys the managed contract refuses at any depth, as the plugin client and the gateway list them. */
	const FORBIDDEN_KEYS = array( '_index', '_id', '_routing', 'collapse', 'docvalue_fields', 'explain', 'highlight', 'index', 'indices', 'indices_boost', 'knn', 'pit', 'profile', 'rank', 'rescore', 'runtime_mappings', 'script', 'script_fields', 'search_after', 'seq_no_primary_term', 'stats', 'stored_fields', 'version' );

	/**
	 * Parse and validate one body.
	 *
	 * @param mixed $text JSON text as submitted.
	 * @return array|WP_Error Top-level body keys; nested objects remain `stdClass`.
	 */
	public static function parse( $text ) {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return self::invalid( 'xfacets_debug_body_empty', __( 'Enter a Query DSL body as a JSON object.', 'xfacets' ) );
		}
		if ( self::MAX_TEXT_BYTES < strlen( $text ) ) {
			return self::invalid( 'xfacets_debug_body_too_large', __( 'The Query DSL body is larger than the 256 KiB managed search limit.', 'xfacets' ) );
		}

		// Decoded deeper than the limit so that the depth check below can name the problem.
		$decoded = json_decode( $text, false, 512 );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return self::invalid(
				'xfacets_debug_body_json',
				/* translators: %s: JSON parser message. */
				sprintf( __( 'The body is not valid JSON: %s.', 'xfacets' ), json_last_error_msg() )
			);
		}
		if ( ! $decoded instanceof stdClass ) {
			return self::invalid( 'xfacets_debug_body_shape', __( 'The body must be a JSON object, for example {"query": {"match_all": {}}}.', 'xfacets' ) );
		}

		$scan = self::scan( $text );
		if ( null === $scan ) {
			// Fail closed: an unchecked body could silently drop a repeated key.
			return self::invalid( 'xfacets_debug_body_unchecked', __( 'The body could not be checked for repeated keys. Shorten long string values and try again.', 'xfacets' ) );
		}
		if ( null !== $scan['number'] ) {
			return self::invalid(
				'xfacets_debug_body_number',
				/* translators: %s: JSON number as written. */
				sprintf( __( 'The number %s would change when sent: managed search can only send numbers that a 64-bit value represents exactly. Write it as a string if the field is text or a keyword.', 'xfacets' ), $scan['number'] )
			);
		}
		$encoded = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) || self::MAX_BYTES < strlen( $encoded ) ) {
			return self::invalid( 'xfacets_debug_body_too_large', __( 'The Query DSL body is larger than the 256 KiB managed search limit.', 'xfacets' ) );
		}

		$duplicate = $scan['duplicate'];
		if ( null !== $duplicate ) {
			return self::invalid(
				'xfacets_debug_body_duplicate_key',
				/* translators: %s: JSON object key. */
				sprintf( __( 'The key "%s" appears twice in one object. Only one value would be sent; remove the duplicate.', 'xfacets' ), $duplicate )
			);
		}

		$body = get_object_vars( $decoded );
		foreach ( array_keys( $body ) as $key ) {
			if ( ! in_array( (string) $key, self::ALLOWED_KEYS, true ) ) {
				return self::invalid(
					'xfacets_debug_body_key',
					/* translators: 1: rejected key, 2: allowed keys. */
					sprintf( __( 'The top-level key "%1$s" is not part of the managed search contract. Allowed keys: %2$s.', 'xfacets' ), (string) $key, implode( ', ', self::ALLOWED_KEYS ) )
				);
			}
		}
		if ( isset( $body['aggs'], $body['aggregations'] ) ) {
			return self::invalid( 'xfacets_debug_body_key', __( 'Use either "aggs" or "aggregations", not both.', 'xfacets' ) );
		}
		$from = $body['from'] ?? 0;
		$size = $body['size'] ?? 10;
		if ( ! is_int( $from ) || 0 > $from || ! is_int( $size ) || 0 > $size || 10000 < $from + $size ) {
			return self::invalid( 'xfacets_debug_body_window', __( '"from" and "size" must be whole numbers of at least 0, and together at most 10,000.', 'xfacets' ) );
		}

		$nodes  = 0;
		$reason = self::walk( $decoded, 0, $nodes );
		if ( null !== $reason ) {
			return $reason;
		}

		return $body;
	}

	/**
	 * Depth, node and forbidden-key checks over the decoded tree.
	 *
	 * @param mixed $value Decoded value.
	 * @param int   $depth Current depth.
	 * @param int   $nodes Running node count.
	 * @return WP_Error|null
	 */
	private static function walk( $value, int $depth, int &$nodes ) {
		if ( self::MAX_DEPTH < $depth ) {
			return self::invalid( 'xfacets_debug_body_depth', __( 'The body is nested more than 32 levels deep.', 'xfacets' ) );
		}
		if ( self::MAX_NODES < ++$nodes ) {
			return self::invalid( 'xfacets_debug_body_nodes', __( 'The body has more than 2,000 values, the managed search limit.', 'xfacets' ) );
		}
		if ( is_string( $value ) && in_array( $value, array( '_index', '_id', '_routing' ), true ) ) {
			return self::invalid( 'xfacets_debug_body_identity', __( 'Physical document identity (_index, _id, _routing) cannot be used.', 'xfacets' ) );
		}
		if ( $value instanceof stdClass || is_array( $value ) ) {
			foreach ( ( $value instanceof stdClass ? get_object_vars( $value ) : $value ) as $key => $child ) {
				if ( is_string( $key ) && in_array( strtolower( $key ), self::FORBIDDEN_KEYS, true ) ) {
					return self::invalid(
						'xfacets_debug_body_forbidden',
						/* translators: %s: JSON object key. */
						sprintf( __( '"%s" is not allowed by the managed search contract.', 'xfacets' ), $key )
					);
				}
				$reason = self::walk( $child, $depth + 1, $nodes );
				if ( null !== $reason ) {
					return $reason;
				}
			}
		}

		return null;
	}

	/**
	 * Scan already-valid JSON text for the first key repeated inside one object and the first
	 * number whose decimal value decoding and re-encoding would change.
	 *
	 * @param string $text Valid JSON.
	 * @return array{duplicate:string|null,number:string|null}|null Null when the text could not be scanned.
	 */
	private static function scan( string $text ): ?array {
		// Possessive runs keep the scan linear and within the PCRE stack for long string values.
		if ( false === preg_match_all( '/"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]:]|-?\d++(?:\.\d++)?+(?:[eE][+-]?+\d++)?+/s', $text, $matches ) ) {
			return null;
		}
		$found  = array(
			'duplicate' => null,
			'number'    => null,
		);
		$stack  = array();
		$tokens = $matches[0];
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( '{' === $token ) {
				$stack[] = array();
			} elseif ( '[' === $token ) {
				$stack[] = null;
			} elseif ( '}' === $token || ']' === $token ) {
				array_pop( $stack );
			} elseif ( '"' === $token[0] ) {
				if ( null === $found['duplicate'] && ':' === ( $tokens[ $i + 1 ] ?? '' ) && array() !== $stack && is_array( end( $stack ) ) ) {
					$key = (string) json_decode( $token );
					$top = count( $stack ) - 1;
					if ( isset( $stack[ $top ][ $key ] ) ) {
						$found['duplicate'] = $key;
					}
					$stack[ $top ][ $key ] = true;
				}
			} elseif ( ':' !== $token && null === $found['number'] && ! self::exact_number( $token ) ) {
				$found['number'] = $token;
			}
		}

		return $found;
	}

	/**
	 * Whether a JSON number is transmitted with the decimal value it was written with.
	 *
	 * The number is decoded and re-encoded exactly as the gateway client will do it, and the two
	 * texts are compared as canonical decimals (sign, significant digits, power of ten). Any
	 * difference — an integer beyond the 64-bit range, rounding to the nearest double, underflow
	 * to zero, overflow — refuses the number. Only the sign of zero is ignored.
	 *
	 * @param string $token JSON number token.
	 * @return bool
	 */
	private static function exact_number( string $token ): bool {
		$decoded = json_decode( $token );
		if ( ! is_int( $decoded ) && ! ( is_float( $decoded ) && is_finite( $decoded ) ) ) {
			return false;
		}
		$encoded  = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$original = self::canonical_decimal( $token );

		return is_string( $encoded ) && null !== $original && $original === self::canonical_decimal( $encoded );
	}

	/**
	 * A JSON number as `[-]digits e exponent` with no leading or trailing zero digits.
	 *
	 * @param string $number JSON number text.
	 * @return string|null Null when the text is not a plain JSON number or its exponent is unbounded.
	 */
	private static function canonical_decimal( string $number ): ?string {
		if ( 1 !== preg_match( '/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?)(\d{1,9}))?$/', $number, $parts ) ) {
			return null;
		}
		$fraction = $parts[3] ?? '';
		$exponent = (int) ( ( $parts[4] ?? '' ) . ( $parts[5] ?? '0' ) ) - strlen( $fraction );
		$digits   = ltrim( $parts[2] . $fraction, '0' );
		if ( '' === $digits ) {
			return '0';
		}
		$significant = rtrim( $digits, '0' );
		$exponent   += strlen( $digits ) - strlen( $significant );

		return $parts[1] . $significant . 'e' . $exponent;
	}

	/**
	 * @param string $code    Stable error code.
	 * @param string $message Translated reason.
	 * @return WP_Error
	 */
	private static function invalid( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}

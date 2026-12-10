<?php
/**
 * Output envelope of the site MCP tools.
 *
 * @package XFacets/MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * One output shape for every xFacets ability: which tool and version answered, when, from which
 * source, how fresh, whether anything was cut, fixed warning codes and the payload under `data`.
 *
 * Warnings and unavailable reasons are codes from `CODES` only, never free text, so no gateway
 * error message, host or token can reach an agent through them.
 */
final class XFacets_MCP_Envelope {

	/** Every warning or unavailable-reason code a tool may report. */
	const CODES = array(
		'gateway_unreachable',
		'gateway_rejected',
		'gateway_invalid_response',
		'gateway_error',
		'query_dsl_unavailable',
		'missing_assignment',
		'partition_sync_required',
		'rate_limited',
		'query_budget',
		'filter_mode_wordpress',
		'full_sync_required',
		'index_stale',
		'local_record_only',
		'popular_facets_disabled',
		'page_request_filter_not_applied',
		'labels_truncated',
		'status_cached',
	);

	const SOURCES = array( 'wordpress', 'gateway', 'unavailable' );

	const ENGINES = array( 'managed', 'wordpress' );

	/**
	 * Wrap one tool payload.
	 *
	 * @param array $meta `source` (wordpress|gateway|unavailable, default wordpress), and optional
	 *                    `engine`, `language`, `observed_at`, `cache_age_s`, `local_revision`,
	 *                    `truncated`, `warnings`, `unavailable_reason`, `retry_after_s`.
	 */
	public static function wrap( string $tool, int $tool_version, array $payload, array $meta ): array {
		$generated = gmdate( 'Y-m-d\TH:i:s\Z' );
		$source    = in_array( $meta['source'] ?? null, self::SOURCES, true ) ? $meta['source'] : 'wordpress';
		$envelope  = array(
			'tool'         => $tool,
			'tool_version' => $tool_version,
			'generated_at' => $generated,
			'source'       => $source,
		);
		if ( in_array( $meta['engine'] ?? null, self::ENGINES, true ) ) {
			$envelope['engine'] = $meta['engine'];
		}
		if ( isset( $meta['language'] ) && is_string( $meta['language'] ) && '' !== $meta['language'] ) {
			$envelope['language'] = $meta['language'];
		}
		$envelope['freshness'] = array(
			'observed_at'    => isset( $meta['observed_at'] ) && is_string( $meta['observed_at'] ) ? $meta['observed_at'] : $generated,
			'cache_age_s'    => max( 0, (int) ( $meta['cache_age_s'] ?? 0 ) ),
			'local_revision' => isset( $meta['local_revision'] ) ? (int) $meta['local_revision'] : null,
		);
		$envelope['truncated'] = (bool) ( $meta['truncated'] ?? ( $payload['truncated'] ?? false ) );
		$envelope['warnings']  = array_values( array_unique( array_intersect( array_map( 'strval', (array) ( $meta['warnings'] ?? array() ) ), self::CODES ) ) );
		if ( 'unavailable' === $source ) {
			$reason                         = (string) ( $meta['unavailable_reason'] ?? '' );
			$envelope['unavailable_reason'] = in_array( $reason, self::CODES, true ) ? $reason : 'gateway_error';
			if ( isset( $meta['retry_after_s'] ) ) {
				$envelope['retry_after_s'] = max( 1, (int) $meta['retry_after_s'] );
			}
		}
		$envelope['data'] = $payload;

		return $envelope;
	}

	/**
	 * Display text as data: tags stripped, entities decoded, whitespace trimmed, cut to `$max`
	 * characters.
	 */
	public static function text( string $value, int $max ): string {
		$text = trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return mb_substr( $text, 0, max( 0, $max ) );
	}

	/** Whether `text()` would cut this value. */
	public static function exceeds( string $value, int $max ): bool {
		return mb_strlen( trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) > $max;
	}

	/**
	 * Output schema of the envelope around one payload schema.
	 */
	public static function schema( array $payload_schema ): array {
		$code = array(
			'type' => 'string',
			'enum' => self::CODES,
		);

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'tool', 'tool_version', 'generated_at', 'source', 'freshness', 'truncated', 'warnings', 'data' ),
			'properties'           => array(
				'tool'               => array(
					'type'      => 'string',
					'maxLength' => 64,
				),
				'tool_version'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'generated_at'       => array(
					'type'      => 'string',
					'maxLength' => 20,
				),
				'source'             => array(
					'type' => 'string',
					'enum' => self::SOURCES,
				),
				'engine'             => array(
					'type' => 'string',
					'enum' => self::ENGINES,
				),
				'language'           => array(
					'type'      => 'string',
					'maxLength' => 20,
				),
				'freshness'          => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'observed_at', 'cache_age_s', 'local_revision' ),
					'properties'           => array(
						'observed_at'    => array(
							'type'      => 'string',
							'maxLength' => 20,
						),
						'cache_age_s'    => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'local_revision' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
				'truncated'          => array( 'type' => 'boolean' ),
				'warnings'           => array(
					'type'     => 'array',
					'maxItems' => count( self::CODES ),
					'items'    => $code,
				),
				'unavailable_reason' => $code,
				'retry_after_s'      => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'data'               => $payload_schema,
			),
		);
	}

	/** Output schema helpers for payload definitions. */
	public static function list_of( array $items, int $max ): array {
		return array(
			'type'     => 'array',
			'maxItems' => $max,
			'items'    => $items,
		);
	}

	/** An object schema whose every listed property is required and nothing else is allowed. */
	public static function object( array $properties, array $optional = array() ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array_values( array_diff( array_keys( $properties ), $optional ) ),
			'properties'           => $properties,
		);
	}
}

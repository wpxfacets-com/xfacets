<?php
/**
 * Client-side replica of the managed gateway's Query DSL bounds.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks the exact encoded `/api/v1/search` envelope against the bounds the gateway enforces
 * (`QueryDslSearchRequest::fromPayload()` in es-gateway), before anything is sent.
 *
 * The check runs on the bytes the client is about to transmit: the envelope built by
 * `XFacets_Gateway_Client::build_search_envelope()` around the final body (after the public
 * `xfacets_search_query_dsl` filter), encoded with the client's flags, then decoded the way the
 * gateway decodes it (objects, depth 64). Every limit, forbidden key and forbidden value below
 * mirrors the gateway constant of the same name; `tests/test-gateway-query-dsl-budget-drift.php`
 * parses the gateway source and fails when they diverge.
 *
 * Not replicated, because the client validates them itself before sending: the contract and
 * mapping versions and the canonical form of the language.
 *
 * Violations come in two kinds:
 * - budget: the body is valid but too large (bytes, nodes, depth, list length, aggregation count
 *   or depth, string length). A large contextual tree, many facets or a big search can get here;
 *   the listing is served by WordPress with the non-incident reason `query_budget`.
 * - policy: the body is not allowed at all (an unsupported body option, a forbidden key or value,
 *   an invalid result window, sort, total-hits bound or terms size). That is a defect, typically a
 *   `xfacets_search_query_dsl` callback, and keeps today's incident classification.
 *
 * Either way nothing is sent and nothing is truncated.
 *
 * @since Unknown
 */
final class XFacets_Query_DSL_Budget {

	/** Code of the `WP_Error` a refused product search returns; it carries no HTTP status. */
	const ERROR_CODE = 'xfacets_query_dsl_budget_exceeded';

	const MAX_REQUEST_BYTES     = 262144;
	const MAX_RESULTS           = 10000;
	const MAX_TERMS_SIZE        = 1000;
	const MAX_NODES             = 2000;
	const MAX_AGGREGATIONS      = 100;
	const MAX_AGGREGATION_DEPTH = 8;

	/** Deepest node, root body = 0 (`32 < $depth` in the gateway). */
	const MAX_DEPTH = 32;

	/** Longest string value, in bytes. */
	const MAX_STRING_BYTES = 65536;

	/** Longest `sort` list. */
	const MAX_SORT = 10;

	/** `json_decode()` depth of the gateway's search middleware. */
	const JSON_DEPTH = 64;

	const ALLOWED_BODY_KEYS = array(
		'_source',
		'aggs',
		'aggregations',
		'from',
		'min_score',
		'post_filter',
		'query',
		'size',
		'sort',
		'track_scores',
		'track_total_hits',
	);

	/** Compared lowercase. */
	const FORBIDDEN_KEYS = array(
		'_index',
		'_id',
		'_routing',
		'collapse',
		'docvalue_fields',
		'explain',
		'highlight',
		'index',
		'indices',
		'indices_boost',
		'knn',
		'pit',
		'profile',
		'rank',
		'rescore',
		'runtime_mappings',
		'script',
		'script_fields',
		'scripted_metric',
		'init_script',
		'map_script',
		'combine_script',
		'reduce_script',
		'search_after',
		'seq_no_primary_term',
		'stats',
		'stored_fields',
		'version',
	);

	/** Exact string values the gateway refuses anywhere in the body. */
	const FORBIDDEN_VALUES = array( '_index', '_id', '_routing' );

	/** Envelope keys that would select a target. */
	const FORBIDDEN_TARGET_KEYS = array(
		'alias',
		'index',
		'indices',
		'path',
		'physical_index',
		'product_index',
		'target',
		'wildcard',
	);

	/** Violations that mean "valid but too large". Every other violation is a policy violation. */
	const BUDGET_VIOLATIONS = array( 'bytes', 'json_depth', 'depth', 'nodes', 'list_length', 'string_length', 'aggregations', 'aggregation_depth' );

	/** Hard stop for the metrics walk, far above any accepted body. */
	const WALK_CAP = 1000000;

	/**
	 * Check one encoded envelope.
	 *
	 * @param string $encoded The exact request body the client would send.
	 *
	 * @return array{fits: bool, kind: string, violation: string, metrics: array{nodes: int, bytes: int, aggregations: int, depth: int}, limits: array{nodes: int, bytes: int, aggregations: int, depth: int}}
	 *         `kind` is '' when it fits, else `budget` or `policy`; `violation` names the first
	 *         bound hit in the gateway's own order. Metrics are complete even past a limit (the
	 *         walk stops at `WALK_CAP` nodes); `depth` is the deepest body node.
	 */
	public static function check( string $encoded ): array {
		$state = array(
			'nodes'        => 0,
			'aggregations' => 0,
			'depth'        => 0,
			'violation'    => '',
		);
		$bytes = strlen( $encoded );

		// The gateway's order: decode (depth 64), the target keys, then the size and the envelope.
		$payload = json_decode( $encoded, false, self::JSON_DEPTH );
		if ( JSON_ERROR_DEPTH === json_last_error() ) {
			return self::result( 'json_depth', $state, $bytes );
		}
		if ( ! $payload instanceof stdClass ) {
			return self::result( self::MAX_REQUEST_BYTES < $bytes ? 'bytes' : 'envelope', $state, $bytes );
		}
		$values = get_object_vars( $payload );
		self::first( $state, array() !== array_intersect( array_keys( $values ), self::FORBIDDEN_TARGET_KEYS ) ? 'envelope' : '' );
		self::first( $state, ( $bytes < 2 || self::MAX_REQUEST_BYTES < $bytes ) ? 'bytes' : '' );
		$body = $values['body'] ?? null;
		if ( ! $body instanceof stdClass ) {
			self::first( $state, 'envelope' );
			return self::result( $state['violation'], $state, $bytes );
		}

		$body_values = get_object_vars( $body );
		self::first( $state, array() !== array_diff( array_keys( $body_values ), self::ALLOWED_BODY_KEYS ) ? 'body_option' : '' );
		self::first( $state, isset( $body_values['aggs'], $body_values['aggregations'] ) ? 'aggregation_roots' : '' );

		$from = $body_values['from'] ?? 0;
		$size = $body_values['size'] ?? 10;
		self::first( $state, ( ! is_int( $from ) || 0 > $from || ! is_int( $size ) || 0 > $size || self::MAX_RESULTS < $size || self::MAX_RESULTS < $from + $size ) ? 'result_window' : '' );
		self::first( $state, ( isset( $body_values['sort'] ) && ( ! is_array( $body_values['sort'] ) || ! array_is_list( $body_values['sort'] ) || self::MAX_SORT < count( $body_values['sort'] ) ) ) ? 'sort' : '' );
		$track = $body_values['track_total_hits'] ?? false;
		self::first( $state, ( ! is_bool( $track ) && ( ! is_int( $track ) || 0 > $track || self::MAX_RESULTS < $track ) ) ? 'track_total_hits' : '' );

		self::walk( $body, 0, 0, $state );

		return self::result( $state['violation'], $state, $bytes );
	}

	/**
	 * The gateway's limits, in the shape of `metrics`.
	 *
	 * @return array{nodes: int, bytes: int, aggregations: int, depth: int}
	 */
	public static function limits(): array {
		return array(
			'nodes'        => self::MAX_NODES,
			'bytes'        => self::MAX_REQUEST_BYTES,
			'aggregations' => self::MAX_AGGREGATIONS,
			'depth'        => self::MAX_DEPTH,
		);
	}

	/**
	 * `validateNode()`: same counting, same order of checks, but it records the first violation
	 * and keeps measuring instead of throwing.
	 *
	 * @param mixed $value
	 * @param int   $depth
	 * @param int   $aggregation_depth
	 * @param array $state
	 *
	 * @return void
	 */
	private static function walk( $value, int $depth, int $aggregation_depth, array &$state ): void {
		if ( self::WALK_CAP <= $state['nodes'] ) {
			return;
		}
		++$state['nodes'];
		$state['depth'] = max( $state['depth'], $depth );
		if ( self::MAX_DEPTH < $depth ) {
			self::first( $state, 'depth' );
		}
		if ( self::MAX_NODES < $state['nodes'] ) {
			self::first( $state, 'nodes' );
		}

		if ( is_string( $value ) ) {
			if ( self::MAX_STRING_BYTES < strlen( $value ) ) {
				self::first( $state, 'string_length' );
			}
			if ( in_array( $value, self::FORBIDDEN_VALUES, true ) ) {
				self::first( $state, 'forbidden_value' );
			}
			return;
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return;
		}
		if ( is_array( $value ) ) {
			if ( ! array_is_list( $value ) || self::MAX_NODES < count( $value ) ) {
				self::first( $state, 'list_length' );
			}
			foreach ( $value as $item ) {
				self::walk( $item, $depth + 1, $aggregation_depth, $state );
			}
			return;
		}
		if ( ! $value instanceof stdClass ) {
			self::first( $state, 'envelope' );
			return;
		}

		foreach ( get_object_vars( $value ) as $key => $item ) {
			$key = (string) $key;
			if ( in_array( strtolower( $key ), self::FORBIDDEN_KEYS, true ) ) {
				self::first( $state, 'forbidden_key' );
			}
			$next_aggregation_depth = $aggregation_depth;
			if ( 'aggs' === $key || 'aggregations' === $key ) {
				if ( ! $item instanceof stdClass ) {
					self::first( $state, 'aggregations_shape' );
				} else {
					++$next_aggregation_depth;
					$state['aggregations'] += count( get_object_vars( $item ) );
					if ( self::MAX_AGGREGATIONS < $state['aggregations'] ) {
						self::first( $state, 'aggregations' );
					}
					if ( self::MAX_AGGREGATION_DEPTH < $next_aggregation_depth ) {
						self::first( $state, 'aggregation_depth' );
					}
				}
			}
			if ( 'terms' === $key && $item instanceof stdClass ) {
				$terms_size = get_object_vars( $item )['size'] ?? null;
				if ( null !== $terms_size && ( ! is_int( $terms_size ) || 1 > $terms_size || self::MAX_TERMS_SIZE < $terms_size ) ) {
					self::first( $state, 'terms_size' );
				}
			}
			self::walk( $item, $depth + 1, $next_aggregation_depth, $state );
		}
	}

	/** Keep only the first violation. */
	private static function first( array &$state, string $violation ): void {
		if ( '' === $state['violation'] && '' !== $violation ) {
			$state['violation'] = $violation;
		}
	}

	private static function result( string $violation, array $state, int $bytes ): array {
		$kind = '';
		if ( '' !== $violation ) {
			$kind = in_array( $violation, self::BUDGET_VIOLATIONS, true ) ? 'budget' : 'policy';
		}

		return array(
			'fits'      => '' === $violation,
			'kind'      => $kind,
			'violation' => $violation,
			'metrics'   => array(
				'nodes'        => (int) $state['nodes'],
				'bytes'        => $bytes,
				'aggregations' => (int) $state['aggregations'],
				'depth'        => (int) $state['depth'],
			),
			'limits'    => self::limits(),
		);
	}
}

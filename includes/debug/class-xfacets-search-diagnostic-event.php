<?php
/**
 * Sanitized diagnostic event for a single XFacets search operation.
 *
 * @package XFacets/Debug
 */

namespace XFacets\Debug;

defined( 'ABSPATH' ) || exit;

/**
 * One search operation — an Elasticsearch `_search` call or the WordPress SQL fallback that
 * replaced it — reduced to the fields that are safe to show an administrator.
 *
 * The allowlist lives in `create()` rather than in the renderer on purpose. Sanitizing at
 * render time only hides a credential in one output; sanitizing at construction means the
 * credential never enters the object, so a second outputter, a `var_export()` in a test, or a
 * future "copy report" button cannot leak what was never collected.
 *
 * @since 1.0.0
 */
final class XFacets_Search_Diagnostic_Event {

	/** Engine that executed the operation. */
	const ENGINE_ELASTICSEARCH = 'elasticsearch';
	const ENGINE_WORDPRESS     = 'wordpress';

	/** Overall outcome, used for the panel's warning state. */
	const STATUS_SUCCESS = 'success';
	const STATUS_WARNING = 'warning';
	const STATUS_ERROR   = 'error';

	/**
	 * Why the WordPress fallback ran. Stable enum — the panel and the AJAX headers both
	 * depend on these exact strings, and `filter_mode_wordpress`/`force_wp` are deliberate
	 * engine choices that must never be presented as incidents.
	 */
	const FALLBACK_NONE            = 'none';
	const FALLBACK_FILTER_MODE     = 'filter_mode_wordpress';
	const FALLBACK_FORCE_WP        = 'force_wp';
	const FALLBACK_TRANSPORT_ERROR = 'es_transport_error';
	const FALLBACK_HTTP_ERROR      = 'es_http_error';
	const FALLBACK_PAYLOAD_ERROR   = 'es_payload_error';

	/**
	 * The final Query DSL exceeds the managed gateway's bounds (nodes, bytes, aggregations or
	 * depth), so the request was not sent and WordPress served the listing. A deliberate engine
	 * choice for an oversized query, not an incident.
	 */
	const FALLBACK_QUERY_BUDGET = 'query_budget';

	/**
	 * Fallback reasons that represent a failure rather than a configuration choice.
	 *
	 * @var string[]
	 */
	const INCIDENT_FALLBACKS = array(
		self::FALLBACK_TRANSPORT_ERROR,
		self::FALLBACK_HTTP_ERROR,
		self::FALLBACK_PAYLOAD_ERROR,
	);

	/** @var string Correlation id shared by an ES failure and the fallback that replaced it. */
	public $id = '';

	/** @var int Per-request sequence number, for stable ordering in the panel. */
	public $sequence = 0;

	/** @var float Seconds since the request started, for ordering only. */
	public $captured_at = 0.0;

	/** @var string html|ajax|rest|cli */
	public $channel = 'html';

	/** @var string elasticsearch|wordpress */
	public $engine = self::ENGINE_ELASTICSEARCH;

	/** @var string product_search|wordpress_fallback */
	public $operation = 'product_search';

	/** @var string HTTP method, Elasticsearch only. */
	public $method = '';

	/** @var string Path only, no scheme/host/userinfo/query string. */
	public $endpoint = '';

	/** @var string Scheme and host only, userinfo already stripped. */
	public $host = '';

	/** @var string success|warning|error */
	public $status = self::STATUS_SUCCESS;

	/** @var int HTTP status, 0 when the request never got a response. */
	public $http_status = 0;

	/** @var float Blocking time seen by PHP, milliseconds. */
	public $duration_ms = 0.0;

	/** @var float Elasticsearch's own `took`, milliseconds. Null when not reported. */
	public $elasticsearch_took_ms = null;

	/** @var float|null Approximate serialization + DNS + TLS + proxy + transfer cost. */
	public $transport_overhead_ms = null;

	/** @var bool Elasticsearch's `timed_out` flag — a partial result, not a failed request. */
	public $timed_out = false;

	/** @var int */
	public $hits_total = 0;

	/** @var string eq|gte */
	public $hits_relation = 'eq';

	/** @var array Page/sort/facet semantics. Never HTTP arguments. */
	public $request_summary = array();

	/** @var array The WordPress fallback's bounded SQL text under `sql`; empty for Elasticsearch. */
	public $request_body = array();

	/** @var array Counts and sizes only — never `_source`, hits or aggregation buckets. */
	public $response_summary = array();

	/** @var array Allowlisted error code/message/type/reason. */
	public $error = array();

	/** @var bool */
	public $fallback_triggered = false;

	/** @var string One of the FALLBACK_* constants. */
	public $fallback_reason = self::FALLBACK_NONE;

	/** @var bool Set when a size limit forced structural truncation. */
	public $truncated = false;

	/**
	 * The only keys allowed in `$request_summary`.
	 *
	 * A closed list, not a deny list. Filtering out today's known-bad keys would let the next
	 * caller that passes a cookie, a nonce or an `Authorization` value through by accident —
	 * anything not named here simply never becomes part of the event.
	 *
	 * @var string[]
	 */
	const REQUEST_SUMMARY_KEYS = array(
		'page',
		'offset',
		'limit',
		'sort',
		'facet_count',
		'facet_slugs',
		'facet_values',
		'search_term',
		'search_term_length',
		'force_wp',
		'filter_mode',
		'request_body_bytes',
		'query_dsl_customized',
		'managed_request_sent',
	);

	/**
	 * The only keys allowed in `$response_summary` — counts and sizes, never content.
	 *
	 * @var string[]
	 */
	const RESPONSE_SUMMARY_KEYS = array(
		'http_status',
		'response_bytes',
		'aggregation_count',
		'suggestion_count',
		'rows_returned',
	);

	/**
	 * Build an event, keeping only known keys.
	 *
	 * Anything the caller did not have to pass is dropped silently: an accidental
	 * `headers`, `cookies` or `body` key cannot survive this method.
	 *
	 * @param array $fields Candidate field values.
	 *
	 * @return self
	 */
	public static function create( array $fields ) {
		$event = new self();

		$event->id            = self::text( $fields['id'] ?? '' );
		$event->sequence      = (int) ( $fields['sequence'] ?? 0 );
		$event->captured_at   = (float) ( $fields['captured_at'] ?? 0.0 );
		$event->channel       = self::enum(
			$fields['channel'] ?? 'html',
			array( 'html', 'ajax', 'rest', 'cli' ),
			'html'
		);
		$event->engine        = self::enum(
			$fields['engine'] ?? self::ENGINE_ELASTICSEARCH,
			array( self::ENGINE_ELASTICSEARCH, self::ENGINE_WORDPRESS ),
			self::ENGINE_ELASTICSEARCH
		);
		$event->operation     = self::text( $fields['operation'] ?? 'product_search' );
		$event->method        = self::enum(
			strtoupper( (string) ( $fields['method'] ?? '' ) ),
			array( 'GET', 'POST', 'PUT', 'DELETE', 'HEAD', '' ),
			''
		);
		$event->endpoint      = self::text( $fields['endpoint'] ?? '' );
		$event->host          = self::text( $fields['host'] ?? '' );
		$event->http_status   = (int) ( $fields['http_status'] ?? 0 );
		$event->duration_ms   = self::milliseconds( $fields['duration_ms'] ?? 0.0 );
		$event->timed_out     = ! empty( $fields['timed_out'] );
		$event->hits_total    = max( 0, (int) ( $fields['hits_total'] ?? 0 ) );
		$event->hits_relation = self::enum( $fields['hits_relation'] ?? 'eq', array( 'eq', 'gte' ), 'eq' );

		if ( isset( $fields['elasticsearch_took_ms'] ) ) {
			$event->elasticsearch_took_ms = self::milliseconds( $fields['elasticsearch_took_ms'] );

			// Never negative: a cached or clock-skewed `took` larger than the blocking time
			// would otherwise render as a nonsensical negative overhead.
			$event->transport_overhead_ms = self::milliseconds(
				max( 0.0, $event->duration_ms - $event->elasticsearch_took_ms )
			);
		}

		$event->request_summary  = self::scalar_map( $fields['request_summary'] ?? array(), self::REQUEST_SUMMARY_KEYS );
		$event->response_summary = self::scalar_map( $fields['response_summary'] ?? array(), self::RESPONSE_SUMMARY_KEYS );
		$event->request_body     = is_array( $fields['request_body'] ?? null ) ? $fields['request_body'] : array();
		$event->error            = self::error_map( $fields['error'] ?? array() );
		$event->truncated        = ! empty( $fields['truncated'] );

		$event->fallback_reason    = self::enum(
			$fields['fallback_reason'] ?? self::FALLBACK_NONE,
			array(
				self::FALLBACK_NONE,
				self::FALLBACK_FILTER_MODE,
				self::FALLBACK_FORCE_WP,
				self::FALLBACK_TRANSPORT_ERROR,
				self::FALLBACK_HTTP_ERROR,
				self::FALLBACK_PAYLOAD_ERROR,
				self::FALLBACK_QUERY_BUDGET,
			),
			self::FALLBACK_NONE
		);
		$event->fallback_triggered = self::FALLBACK_NONE !== $event->fallback_reason;

		$event->status = self::resolve_status( $event, $fields['status'] ?? null );

		return $event;
	}

	/**
	 * Decide the badge colour for an event.
	 *
	 * A deliberate WordPress-mode run is a success, not a degraded state — flagging it would
	 * train administrators to ignore the warning colour on the runs that matter.
	 *
	 * @param self        $event
	 * @param string|null $explicit Caller-provided status, used only when it is a valid enum.
	 *
	 * @return string
	 */
	private static function resolve_status( self $event, $explicit ) {
		if ( null !== $explicit ) {
			$status = self::enum( $explicit, array( self::STATUS_SUCCESS, self::STATUS_WARNING, self::STATUS_ERROR ), '' );
			if ( '' !== $status ) {
				return $status;
			}
		}

		if ( ! empty( $event->error ) ) {
			return self::STATUS_ERROR;
		}

		if ( in_array( $event->fallback_reason, self::INCIDENT_FALLBACKS, true ) ) {
			return self::STATUS_ERROR;
		}

		if ( $event->timed_out ) {
			return self::STATUS_WARNING;
		}

		if ( $event->http_status > 0 && ( $event->http_status < 200 || $event->http_status > 299 ) ) {
			return self::STATUS_ERROR;
		}

		return self::STATUS_SUCCESS;
	}

	/**
	 * Whether this event should push the Query Monitor menu into its warning state.
	 *
	 * @return bool
	 */
	public function is_incident() {
		return self::STATUS_SUCCESS !== $this->status;
	}

	/**
	 * @return array
	 */
	public function to_array() {
		return get_object_vars( $this );
	}

	/**
	 * Collapse a value to a single-line string with a hard length cap.
	 *
	 * @param mixed $value
	 * @param int   $max_length
	 *
	 * @return string
	 */
	private static function text( $value, $max_length = 512 ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = str_replace( array( "\r", "\n", "\0" ), ' ', (string) $value );

		if ( strlen( $value ) > $max_length ) {
			$value = substr( $value, 0, $max_length ) . '…';
		}

		return $value;
	}

	/**
	 * @param mixed    $value
	 * @param string[] $allowed
	 * @param string   $default
	 *
	 * @return string
	 */
	private static function enum( $value, array $allowed, $default ) {
		$value = is_scalar( $value ) ? (string) $value : '';

		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	/**
	 * Round milliseconds to a precision that stays readable at both ends of the range:
	 * sub-millisecond calls keep two decimals, multi-second calls do not carry noise.
	 *
	 * @param mixed $value
	 *
	 * @return float
	 */
	private static function milliseconds( $value ) {
		$value = is_numeric( $value ) ? (float) $value : 0.0;

		return $value < 100 ? round( $value, 2 ) : round( $value, 1 );
	}

	/**
	 * Keep only allowlisted keys with scalar leaves, one level of nesting deep.
	 *
	 * Objects are the interesting case: a caller that accidentally passes
	 * `XFacets_Cache_Server_Req` or a `WP_Error` gets an empty map instead of a serialized
	 * dump of whatever those objects happen to hold.
	 *
	 * @param mixed    $value
	 * @param string[] $allowed_keys Closed list of permitted keys.
	 *
	 * @return array
	 */
	private static function scalar_map( $value, array $allowed_keys ) {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$clean = array();

		foreach ( $value as $key => $item ) {
			$key = self::text( $key, 64 );

			if ( '' === $key || ! in_array( $key, $allowed_keys, true ) ) {
				continue;
			}

			if ( is_scalar( $item ) || null === $item ) {
				$clean[ $key ] = is_string( $item ) ? self::text( $item ) : $item;
				continue;
			}

			if ( is_array( $item ) ) {
				$nested = array();
				foreach ( $item as $nested_key => $nested_item ) {
					if ( is_scalar( $nested_item ) || null === $nested_item ) {
						$nested[ self::text( $nested_key, 64 ) ] = is_string( $nested_item )
							? self::text( $nested_item )
							: $nested_item;
					}
				}
				$clean[ $key ] = $nested;
			}
		}

		return $clean;
	}

	/**
	 * Allowlist the error shape.
	 *
	 * `WP_Error::$error_data` is deliberately absent because managed transport errors may carry
	 * upstream response metadata that must not enter Query Monitor diagnostics.
	 *
	 * @param mixed $value
	 *
	 * @return array
	 */
	private static function error_map( $value ) {
		if ( ! is_array( $value ) || array() === $value ) {
			return array();
		}

		$error = array(
			'code'    => self::text( $value['code'] ?? '' ),
			'message' => self::text( $value['message'] ?? '', 1024 ),
			'type'    => self::text( $value['type'] ?? '', 128 ),
			'reason'  => self::text( $value['reason'] ?? '', 1024 ),
		);

		$root_causes = array();
		if ( is_array( $value['root_cause'] ?? null ) ) {
			foreach ( array_slice( $value['root_cause'], 0, 3 ) as $cause ) {
				if ( ! is_array( $cause ) ) {
					continue;
				}
				$root_causes[] = array(
					'type'   => self::text( $cause['type'] ?? '', 128 ),
					'reason' => self::text( $cause['reason'] ?? '', 512 ),
				);
			}
		}

		if ( $root_causes ) {
			$error['root_cause'] = $root_causes;
		}

		return array_filter(
			$error,
			static function ( $item ) {
				return '' !== $item && array() !== $item;
			}
		);
	}
}

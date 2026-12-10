<?php
/**
 * Collects sanitized diagnostics for XFacets product searches.
 *
 * @package XFacets/Debug
 */

namespace XFacets\Debug;

defined( 'ABSPATH' ) || exit;

/**
 * Request-scoped diagnostics for XFacets product searches.
 *
 * Search call sites talk to this service, never to Query Monitor. That keeps the plugin
 * working identically when Query Monitor is absent, and it means "is this administrator
 * allowed to see diagnostics?" is answered in exactly one place.
 *
 * Collection is off unless Query Monitor is loaded *and* the current user passes its own
 * `view_query_monitor` check. Query Monitor maps that capability through a `user_has_cap`
 * filter, so honouring it also honours Query Monitor's authentication-cookie mode — which a
 * bare `is_user_logged_in()` check would not.
 *
 * @since 1.0.0
 */
class XFacets_Search_Diagnostics {

	/**
	 * Current-request event cap.
	 *
	 * A page with many shortcodes can issue a surprising number of searches; the panel stops
	 * being readable long before memory becomes a problem, so this is a usability limit as
	 * much as a safety one.
	 */
	const MAX_EVENTS = 20;

	/** Fallback SQL text kept per event, in bytes. Text only — never result rows. */
	const MAX_SQL_BYTES = 8192;

	/** @var self|null */
	private static $instance = null;

	/** @var bool|null Memoized authorization result. */
	private $enabled = null;

	/** @var array<string, array> Open correlation contexts, keyed by correlation id. */
	private $contexts = array();

	/** @var XFacets_Search_Diagnostic_Event[] */
	private $events = array();

	/** @var int Monotonically increasing sequence for stable ordering. */
	private $sequence = 0;

	/** @var int Number of events dropped because MAX_EVENTS was reached. */
	private $dropped = 0;

	/** @var float Reference point for `captured_at`. */
	private $started_at = 0.0;

	/**
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Replace the shared instance. Tests only.
	 *
	 * @param self|null $instance
	 *
	 * @return void
	 */
	public static function set_instance( $instance = null ) {
		self::$instance = $instance;
	}

	public function __construct() {
		$this->started_at = self::now();
	}

	/**
	 * Force the authorization decision. Tests only; production always resolves it lazily.
	 *
	 * @param bool|null $enabled
	 *
	 * @return void
	 */
	public function set_enabled( $enabled ) {
		$this->enabled = null === $enabled ? null : (bool) $enabled;
	}

	/**
	 * Whether anything at all may be collected during this request.
	 *
	 * Call sites should check this before doing the work of building a summary, not just
	 * before handing it over — the point is that an anonymous shop visitor pays nothing.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		if ( null !== $this->enabled ) {
			return $this->enabled;
		}

		$this->enabled = false;

		// No Query Monitor, no diagnostics. There is no XFacets-owned UI to show them in and
		// no reason to hold search responses in memory.
		if ( ! class_exists( '\QM_Collectors' ) ) {
			return $this->enabled;
		}

		if ( ! function_exists( 'current_user_can' ) ) {
			return $this->enabled;
		}

		$this->enabled = (bool) current_user_can( 'view_query_monitor' );

		return $this->enabled;
	}

	/**
	 * Issue a correlation id for one logical search.
	 *
	 * Always cheap and always issued, so the functional path through the datastore does not
	 * branch on whether diagnostics happen to be enabled. The id is passed explicitly down
	 * the call chain rather than stashed in a global, so two searches in the same request —
	 * or a nested one — cannot merge their events.
	 *
	 * @return string
	 */
	public function new_id() {
		++$this->sequence;

		return 'xf' . $this->sequence . '-' . substr( md5( uniqid( '', true ) ), 0, 8 );
	}

	/**
	 * Open a correlation context with what only the orchestrating call site knows.
	 *
	 * @param string $id            Correlation id from `new_id()`.
	 * @param array  $orchestration Keys: filter_mode, force_wp.
	 *
	 * @return void
	 */
	public function open( $id, array $orchestration = array() ) {
		if ( ! $this->is_enabled() || '' === (string) $id ) {
			return;
		}

		$this->contexts[ $id ] = array(
			'channel'         => self::channel(),
			'filter_mode'     => (string) ( $orchestration['filter_mode'] ?? '' ),
			'force_wp'        => ! empty( $orchestration['force_wp'] ),
			'request_summary' => array(),
			'fallback_reason' => XFacets_Search_Diagnostic_Event::FALLBACK_NONE,
		);
	}

	/**
	 * Attach the semantic summary of the request — the part a human recognizes.
	 *
	 * Only the body's size is kept. The standalone Query Debugger owns the exact Query DSL
	 * capture and its inspection; holding a second copy here would only duplicate it.
	 *
	 * @param string $id
	 * @param array  $summary Page/offset/limit/sort/facets, already reduced to scalars.
	 * @param array  $es_body Elasticsearch query body as built by the query builder.
	 *
	 * @return void
	 */
	public function set_request_summary( $id, array $summary, array $es_body = array() ) {
		if ( ! isset( $this->contexts[ $id ] ) ) {
			return;
		}

		$this->contexts[ $id ]['request_summary'] = $summary;

		if ( $es_body ) {
			$encoded = wp_json_encode( $es_body );

			$this->contexts[ $id ]['request_summary']['request_body_bytes'] = false === $encoded ? 0 : strlen( $encoded );
		}
	}

	/**
	 * Record the transport half of an Elasticsearch search.
	 *
	 * @param string $id
	 * @param array  $fields Keys: url, method, duration_ms, http_status, took_ms, timed_out,
	 *                       hits_total, hits_relation, aggregation_count, suggestion_count,
	 *                       body_bytes, error, failure.
	 *
	 * @return void
	 */
	public function record_elasticsearch( $id, array $fields ) {
		if ( ! isset( $this->contexts[ $id ] ) ) {
			return;
		}

		$context = $this->contexts[ $id ];
		$parts   = self::split_url( (string) ( $fields['url'] ?? '' ) );

		$failure = (string) ( $fields['failure'] ?? '' );
		if ( '' !== $failure ) {
			$this->contexts[ $id ]['fallback_reason'] = $failure;
		}

		$response_summary = array(
			'http_status'       => (int) ( $fields['http_status'] ?? 0 ),
			'response_bytes'    => (int) ( $fields['body_bytes'] ?? 0 ),
			'aggregation_count' => (int) ( $fields['aggregation_count'] ?? 0 ),
			'suggestion_count'  => (int) ( $fields['suggestion_count'] ?? 0 ),
		);

		$this->push(
			XFacets_Search_Diagnostic_Event::create(
				array(
					'id'                    => $id,
					'channel'               => $context['channel'],
					'engine'                => XFacets_Search_Diagnostic_Event::ENGINE_ELASTICSEARCH,
					'operation'             => 'product_search',
					'method'                => $fields['method'] ?? 'POST',
					'host'                  => $parts['host'],
					'endpoint'              => $parts['endpoint'],
					'http_status'           => $fields['http_status'] ?? 0,
					'duration_ms'           => $fields['duration_ms'] ?? 0.0,
					'elasticsearch_took_ms' => $fields['took_ms'] ?? null,
					'timed_out'             => ! empty( $fields['timed_out'] ),
					'hits_total'            => $fields['hits_total'] ?? 0,
					'hits_relation'         => $fields['hits_relation'] ?? 'eq',
					'request_summary'       => $context['request_summary'],
					'response_summary'      => $response_summary,
					'error'                 => is_array( $fields['error'] ?? null ) ? $fields['error'] : array(),
				)
			)
		);
	}

	/**
	 * Record the WordPress SQL fallback that served the same logical search.
	 *
	 * @param string $id
	 * @param array  $fields Keys: duration_ms, hits_total, sql, reason.
	 *
	 * @return void
	 */
	public function record_wordpress_fallback( $id, array $fields ) {
		if ( ! isset( $this->contexts[ $id ] ) ) {
			return;
		}

		$context = $this->contexts[ $id ];
		$reason  = (string) ( $fields['reason'] ?? '' );

		// The transport layer knows precisely why Elasticsearch failed; the datastore only
		// knows that it did. Prefer the specific reason when one was recorded.
		if ( '' === $reason || XFacets_Search_Diagnostic_Event::FALLBACK_NONE === $reason
			|| ( XFacets_Search_Diagnostic_Event::FALLBACK_TRANSPORT_ERROR === $reason
				&& XFacets_Search_Diagnostic_Event::FALLBACK_NONE !== $context['fallback_reason'] ) ) {
			$reason = $context['fallback_reason'];
		}

		$sql           = (string) ( $fields['sql'] ?? '' );
		$sql_truncated = false;
		if ( strlen( $sql ) > self::MAX_SQL_BYTES ) {
			$sql           = substr( $sql, 0, self::MAX_SQL_BYTES );
			$sql_truncated = true;
		}

		$summary                = $context['request_summary'];
		$summary['filter_mode'] = $context['filter_mode'];
		$summary['force_wp']    = $context['force_wp'];

		$this->push(
			XFacets_Search_Diagnostic_Event::create(
				array(
					'id'               => $id,
					'channel'          => $context['channel'],
					'engine'           => XFacets_Search_Diagnostic_Event::ENGINE_WORDPRESS,
					'operation'        => 'wordpress_fallback',
					'duration_ms'      => $fields['duration_ms'] ?? 0.0,
					'hits_total'       => $fields['hits_total'] ?? 0,
					'hits_relation'    => 'eq',
					'request_summary'  => $summary,
					'request_body'     => '' !== $sql ? array( 'sql' => $sql ) : array(),
					'response_summary' => array( 'rows_returned' => (int) ( $fields['rows_returned'] ?? 0 ) ),
					'fallback_reason'  => $reason,
					'truncated'        => $sql_truncated,
				)
			)
		);
	}

	/**
	 * Close a correlation context.
	 *
	 * @param string $id
	 *
	 * @return void
	 */
	public function close( $id ) {
		unset( $this->contexts[ $id ] );
	}

	/**
	 * Read-only copy of everything collected during this request.
	 *
	 * @return array[]
	 */
	public function events() {
		return array_map(
			static function ( XFacets_Search_Diagnostic_Event $event ) {
				return $event->to_array();
			},
			$this->events
		);
	}

	/**
	 * Aggregate figures for the top of the panel and for the menu badge.
	 *
	 * @return array
	 */
	public function summary() {
		$summary = array(
			'total'                 => count( $this->events ),
			'elasticsearch'         => 0,
			'wordpress_fallback'    => 0,
			'errors'                => 0,
			'total_duration_ms'     => 0.0,
			'elasticsearch_took_ms' => 0.0,
			'transport_overhead_ms' => 0.0,
			'has_incident'          => false,
			'dropped'               => $this->dropped,
		);

		foreach ( $this->events as $event ) {
			$summary['total_duration_ms'] += $event->duration_ms;

			if ( XFacets_Search_Diagnostic_Event::ENGINE_ELASTICSEARCH === $event->engine ) {
				++$summary['elasticsearch'];
				$summary['elasticsearch_took_ms'] += (float) $event->elasticsearch_took_ms;
				$summary['transport_overhead_ms'] += (float) $event->transport_overhead_ms;
			} else {
				++$summary['wordpress_fallback'];
			}

			if ( $event->is_incident() ) {
				++$summary['errors'];
				$summary['has_incident'] = true;
			}
		}

		$summary['total_duration_ms']     = round( $summary['total_duration_ms'], 2 );
		$summary['elasticsearch_took_ms'] = round( $summary['elasticsearch_took_ms'], 2 );
		$summary['transport_overhead_ms'] = round( $summary['transport_overhead_ms'], 2 );

		return $summary;
	}

	/**
	 * Compact per-request summary for the AJAX response headers.
	 *
	 * Deliberately tiny and free of hostnames, query bodies and search terms: these values
	 * travel in plain response headers that anyone with the browser open can read, and they
	 * exist to answer "which engine, how slow, did it fall back" and nothing else.
	 *
	 * @return array<string, scalar>
	 */
	public function headers_summary() {
		if ( ! $this->events ) {
			return array();
		}

		$last    = end( $this->events );
		$summary = $this->summary();

		$headers = array(
			'Engine'         => $last->engine,
			'Status'         => $last->status,
			'Duration-Ms'    => $summary['total_duration_ms'],
			'Fallback'       => $last->fallback_reason,
			'Correlation-Id' => $last->id,
		);

		if ( $summary['elasticsearch'] > 0 ) {
			$headers['ES-Took-Ms'] = $summary['elasticsearch_took_ms'];
		}

		return $headers;
	}

	/**
	 * Sanitized report for pasting into a support ticket.
	 *
	 * Stricter than the panel on purpose. The panel is read by the administrator who already
	 * has access to this data; the report leaves the building, so the search term is reduced
	 * to its length and an internal hostname to a marker.
	 *
	 * @param array $versions Environment versions supplied by the caller.
	 *
	 * @return array
	 */
	public function report( array $versions = array() ) {
		$events = array();

		foreach ( $this->events as $event ) {
			$row = $event->to_array();

			// Search terms and facet values are commercial data: which products a shop's
			// customers look for is not something to paste into a third-party ticket.
			unset( $row['request_body'] );

			if ( isset( $row['request_summary']['search_term'] ) ) {
				$row['request_summary']['search_term'] = '[redacted]';
			}
			if ( isset( $row['request_summary']['facet_values'] ) ) {
				$row['request_summary']['facet_values'] = '[redacted]';
			}

			$row['host'] = self::mask_private_host( $row['host'] );

			$events[] = $row;
		}

		return array(
			'report_version' => 1,
			'generated_by'   => 'XFacets Search Diagnostics',
			'redaction'      => 'Credentials, headers, cookies, nonces, raw responses, query bodies, '
				. 'search terms and facet values are excluded by design.',
			'versions'       => self::scalars( $versions ),
			'summary'        => $this->summary(),
			'events'         => $events,
		);
	}

	/**
	 * Store an event, dropping the oldest once the cap is reached.
	 *
	 * @param XFacets_Search_Diagnostic_Event $event
	 *
	 * @return void
	 */
	private function push( XFacets_Search_Diagnostic_Event $event ) {
		$event->sequence    = count( $this->events ) + $this->dropped + 1;
		$event->captured_at = round( self::now() - $this->started_at, 4 );

		$this->events[] = $event;

		while ( count( $this->events ) > self::MAX_EVENTS ) {
			array_shift( $this->events );
			++$this->dropped;
		}
	}

	/**
	 * Split a URL into a displayable host and path, dropping anything that could carry a
	 * secret: userinfo, query string and fragment.
	 *
	 * @param string $url
	 *
	 * @return array{host: string, endpoint: string}
	 */
	public static function split_url( $url ) {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) ) {
			return array(
				'host'     => '',
				'endpoint' => '',
			);
		}

		$host = '';
		if ( ! empty( $parts['host'] ) ) {
			$host = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'];
			if ( ! empty( $parts['port'] ) ) {
				$host .= ':' . (int) $parts['port'];
			}
		}

		return array(
			'host'     => $host,
			'endpoint' => (string) ( $parts['path'] ?? '' ),
		);
	}

	/**
	 * Replace internal or private hosts with a marker, keeping only the scheme.
	 *
	 * @param string $host
	 *
	 * @return string
	 */
	public static function mask_private_host( $host ) {
		if ( '' === (string) $host ) {
			return '';
		}

		$parts    = wp_parse_url( $host );
		$scheme   = $parts['scheme'] ?? 'https';
		$hostname = $parts['host'] ?? '';

		if ( '' === $hostname ) {
			return '';
		}

		$is_private = false;

		if ( filter_var( $hostname, FILTER_VALIDATE_IP ) ) {
			$is_private = ! filter_var(
				$hostname,
				FILTER_VALIDATE_IP,
				FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			);
		} elseif ( false === strpos( $hostname, '.' ) ) {
			// A bare label such as `elasticsearch` is a container or LAN name.
			$is_private = true;
		} else {
			foreach ( array( '.local', '.internal', '.test', '.localhost' ) as $suffix ) {
				if ( substr( $hostname, -strlen( $suffix ) ) === $suffix ) {
					$is_private = true;
					break;
				}
			}
		}

		return $is_private ? $scheme . '://private-host' : $scheme . '://' . $hostname;
	}

	/**
	 * Which Query Monitor dispatcher will present this request.
	 *
	 * @return string
	 */
	public static function channel() {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return 'ajax';
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}

		return 'html';
	}

	/**
	 * Monotonic where available: `microtime()` follows wall-clock adjustments, which can make
	 * a fast query look negative.
	 *
	 * @return float Seconds.
	 */
	public static function now() {
		if ( function_exists( 'hrtime' ) ) {
			return hrtime( true ) / 1e9;
		}

		return microtime( true );
	}

	/**
	 * @param array $values
	 *
	 * @return array
	 */
	private static function scalars( array $values ) {
		return array_filter(
			$values,
			static function ( $value ) {
				return is_scalar( $value );
			}
		);
	}
}

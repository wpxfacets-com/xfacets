<?php
/**
 * Public REST endpoint receiving browser facet-usage events.
 *
 * @package XFacets/Controllers
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'XFacets_REST_Traffic_Guard' ) ) {
	require_once __DIR__ . '/class-xfacets-rest-traffic-guard.php';
}

/**
 * `POST /xfacets/v1/facet-usage/events` — accepts 1–20 `visit`/`use` events from the storefront
 * and records the validated ones in this site's own database (`XFacets_Facet_Usage_Store`)
 * before it answers. Nothing is forwarded to any other system.
 *
 * Public by design, like the product search route: there is no visitor to authenticate and a
 * nonce would make cached pages unusable. Client events are untrusted and cannot prove a human
 * action; they are bounded instead. The body is capped at 8 KiB, each caller has its own budget
 * (30 requests per minute), the site has a daily event budget, and every event needs a context
 * token this site signed within 7 days for the form's current revision. A `use` must name a
 * facet that revision makes available. Category, form and language come only from the token.
 *
 * The body is read raw rather than through REST JSON parsing, so `navigator.sendBeacon()` can
 * send it as `text/plain` without a CORS preflight. Only the random session value of the
 * first-party `xfacets_pf_session` cookie, the token and facet IDs arrive; the value is hashed
 * into a short-lived deduplication mark and is itself never logged or stored.
 *
 * 202 means the batch is stored (or was already stored: a repeat is a no-op). A storage failure
 * answers 503 so the browser keeps the batch and retries; a batch over the daily site budget is
 * dropped with 202 and the day is flagged partial. Any 4xx is final for the browser, and 403
 * tells it that collection is off or that a consent integration refuses this visitor.
 */
class XFacets_REST_Facet_Usage_Controller {

	const REST_NAMESPACE    = 'xfacets/v1';
	const REST_ROUTE        = '/facet-usage/events';
	const CACHE_GROUP       = 'xfacets_facet_usage_events';
	const CIRCUIT_TRANSIENT = 'xfacets_facet_usage_events_circuit';
	const MAX_BODY_BYTES    = 8192;
	const MAX_EVENTS        = 20;
	const DAILY_EVENT_LIMIT = 100000;
	const BUDGET_GROUP      = 'xfacets_facet_usage_budget';

	/** @var XFacets_REST_Facet_Usage_Controller|null */
	private static $instance = null;

	/** @var XFacets_REST_Traffic_Guard|null */
	private $traffic_guard = null;

	/** @var XFacets_Facet_Usage_Store|null */
	private $store = null;

	/** @return XFacets_REST_Facet_Usage_Controller */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/** @var callable(): int */
	private $clock;

	/** @var callable( array ): (int[]|WP_Error) Facets a signed context's revision makes available now. */
	private $available_for;

	/**
	 * @param XFacets_Facet_Usage_Store|null $store         Test seam.
	 * @param callable|null                  $clock         Test seam.
	 * @param callable|null                  $available_for Test seam.
	 */
	public function __construct( $store = null, ?callable $clock = null, ?callable $available_for = null ) {
		$this->store         = $store instanceof XFacets_Facet_Usage_Store ? $store : null;
		$this->clock         = $clock ?: 'time';
		$this->available_for = $available_for ?: array( 'XFacets_Facet_Usage_Context', 'available_facets_for' );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** @return void */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_request' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public function handle_request( $request ) {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY_BYTES ) {
			return $this->response( 413, 'payload_too_large' );
		}
		// Site gates first: a disabled site writes nothing, not even a rate-limit counter.
		if ( ! XFacets_Facet_Usage_Context::collection_open() ) {
			return $this->response( 403, 'facet_usage_unavailable' );
		}
		if ( XFacets_Facet_Usage_Context::request_is_synthetic() ) {
			return $this->response( 403, 'facet_usage_excluded' );
		}
		if ( ! XFacets_Facet_Usage_Context::server_consent() ) {
			return $this->response( 403, 'facet_usage_no_consent' );
		}
		$rate = $this->guard()->consume_request_budget( $request );
		if ( is_wp_error( $rate ) ) {
			$data     = $rate->get_error_data();
			$response = $this->response( 429, 'rate_limited' );
			$response->header( 'Retry-After', (string) max( 1, (int) ( $data['retry_after'] ?? 1 ) ) );

			return $response;
		}

		$events = self::parse_events( $body );
		if ( is_wp_error( $events ) ) {
			return $this->response( 400, 'invalid_facet_usage_events' );
		}
		$now      = (int) ( $this->clock )();
		$secret   = XFacets_Facet_Usage_Context::secret();
		$accepted = self::prepare_events( $events, $now, $secret, $this->available_for );
		if ( array() === $accepted ) {
			return new WP_REST_Response( array( 'accepted' => 0 ), 202 );
		}

		$store = $this->store();
		if ( ! $this->consume_daily( count( $accepted ), $now ) ) {
			// Over the site's daily budget: dropped for good, and the day is no longer complete.
			$store->flag_partial( $now );

			return new WP_REST_Response( array( 'accepted' => 0 ), 202 );
		}

		// Stored before the answer: an acknowledged batch is a persisted batch.
		$result = $store->record( $accepted, $now, $secret );
		if ( is_wp_error( $result ) ) {
			$store->flag_partial( $now );
			$response = $this->response( 503, 'facet_usage_storage_unavailable' );
			$response->header( 'Retry-After', '30' );

			return $response;
		}

		return new WP_REST_Response( array( 'accepted' => count( $accepted ) ), 202 );
	}

	/**
	 * Strictly parse the request body. Any shape error rejects the whole batch.
	 *
	 * @return array|WP_Error List of `{ type, key, token[, facet_id] }`.
	 */
	public static function parse_events( string $body ) {
		$invalid = new WP_Error( 'xfacets_facet_usage_invalid_events', __( 'The facet usage events are invalid.', 'xfacets' ) );
		if ( '' === $body || strlen( $body ) > self::MAX_BODY_BYTES ) {
			return $invalid;
		}
		try {
			$data = json_decode( $body, true, 4, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			return $invalid;
		}
		if ( ! is_array( $data ) || array( 'events' ) !== array_keys( $data ) || ! is_array( $data['events'] ) ) {
			return $invalid;
		}
		$events = $data['events'];
		if ( array() === $events || self::MAX_EVENTS < count( $events ) || ! array_is_list( $events ) ) {
			return $invalid;
		}
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				return $invalid;
			}
			$keys = array_keys( $event );
			sort( $keys );
			$type     = $event['type'] ?? null;
			$expected = 'use' === $type ? array( 'facet_id', 'key', 'token', 'type' ) : array( 'key', 'token', 'type' );
			if ( ! in_array( $type, array( 'visit', 'use' ), true )
				|| $expected !== $keys
				|| ! is_string( $event['key'] ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $event['key'] )
				|| ! is_string( $event['token'] ) || strlen( $event['token'] ) > XFacets_Facet_Usage_Context::MAX_TOKEN_BYTES
				|| ( 'use' === $type && ( ! is_int( $event['facet_id'] ) || $event['facet_id'] < 1 || $event['facet_id'] > 9007199254740991 ) )
			) {
				return $invalid;
			}
		}

		return $events;
	}

	/**
	 * Turn parsed browser events into store events, dropping any whose token is invalid, expired
	 * or stale, or whose facet the context's current revision does not make available.
	 *
	 * @param callable $available_for fn( array $context ): int[]|WP_Error
	 * @return array Store `visit`/`use` events.
	 */
	public static function prepare_events( array $events, int $now, string $secret, callable $available_for ): array {
		$contexts  = array();
		$available = array();
		$prepared  = array();
		foreach ( $events as $event ) {
			if ( ! array_key_exists( $event['token'], $contexts ) ) {
				$context                      = XFacets_Facet_Usage_Context::verify( $event['token'], $now, $secret );
				$facets                       = is_wp_error( $context ) ? $context : $available_for( $context );
				$contexts[ $event['token'] ]  = is_wp_error( $facets ) ? null : $context;
				$available[ $event['token'] ] = is_wp_error( $facets ) ? array() : $facets;
			}
			$context = $contexts[ $event['token'] ];
			if ( null === $context ) {
				continue;
			}
			$base = array(
				'type'                => $event['type'],
				'key'                 => $event['key'],
				'lang'                => $context['lang'],
				'form_id'             => $context['form_id'],
				'category_id'         => $context['category_id'],
				'revision'            => $context['revision'],
				// A use may be the first event the store sees of a visit, so it carries them too.
				'available_facet_ids' => $available[ $event['token'] ],
			);
			if ( 'visit' === $event['type'] ) {
				$prepared[] = $base;
			} elseif ( in_array( $event['facet_id'], $available[ $event['token'] ], true ) ) {
				$prepared[] = $base + array( 'facet_id' => $event['facet_id'] );
			}
		}

		return $prepared;
	}

	/** Its own budget: facet usage must never spend the product search's or autosuggest's. */
	private function guard(): XFacets_REST_Traffic_Guard {
		if ( null === $this->traffic_guard ) {
			$this->traffic_guard = new XFacets_REST_Traffic_Guard(
				self::CACHE_GROUP,
				self::CIRCUIT_TRANSIENT,
				'xfacets_facet_usage_events_rate_limit',
				'xfacets_facet_usage_events_circuit_breaker',
				array(
					'limit'  => 30,
					'window' => MINUTE_IN_SECONDS,
				)
			);
		}

		return $this->traffic_guard;
	}

	private function store(): XFacets_Facet_Usage_Store {
		if ( null === $this->store ) {
			$this->store = new XFacets_Facet_Usage_Store();
		}

		return $this->store;
	}

	/** Spend `$count` units of the site-wide UTC-day budget; counts only, never identities. */
	private function consume_daily( int $count, int $now ): bool {
		$key = 'xfacets_fu_daily_' . gmdate( 'Ymd', $now );
		$ttl = DAY_IN_SECONDS + HOUR_IN_SECONDS;

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::BUDGET_GROUP, $ttl );
			$total = wp_cache_incr( $key, $count, self::BUDGET_GROUP );

			return false !== $total && $total <= self::DAILY_EVENT_LIMIT;
		}

		$total = (int) get_transient( $key );
		if ( $total + $count > self::DAILY_EVENT_LIMIT ) {
			return false;
		}
		set_transient( $key, $total + $count, $ttl );

		return true;
	}

	private function response( int $status, string $code ): WP_REST_Response {
		return new WP_REST_Response( array( 'code' => $code ), $status );
	}
}

return XFacets_REST_Facet_Usage_Controller::instance();

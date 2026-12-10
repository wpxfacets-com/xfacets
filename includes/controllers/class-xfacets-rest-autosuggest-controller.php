<?php
/**
 * Public REST autosuggest endpoint.
 *
 * @package XFacets/Controllers
 */

use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;

defined( 'ABSPATH' ) || exit;

// Declared here rather than relying on `XFacets::includes()` ordering, so requiring this file
// directly — as the contract test does — gives a working class.
if ( ! class_exists( 'XFacets_REST_Traffic_Guard' ) ) {
	require_once __DIR__ . '/class-xfacets-rest-traffic-guard.php';
}

/**
 * Serves a bounded, cacheable catalog suggestion payload without exposing Elasticsearch details.
 */
class XFacets_REST_Autosuggest_Controller {

	const REST_NAMESPACE = 'xfacets/v1';
	const REST_ROUTE     = '/search/suggest';
	const CACHE_GROUP    = 'xfacets_search_suggest';
	const CACHE_VERSION  = 4;

	/**
	 * Configuration states that make Search Bar suggestions unavailable until an administrator
	 * acts. They are not transport failures, so they never open the circuit breaker.
	 */
	const UNSUPPORTED_CONFIGURATION_CODES = array(
		'xfacets_search_bar_fields_unavailable',
		'xfacets_gateway_suggestion_matches_unsupported',
	);
	const CIRCUIT_TRANSIENT               = 'xfacets_search_suggest_circuit';

	/** @var XFacets_REST_Autosuggest_Controller|null */
	private static $instance = null;

	/** @var XFacets_REST_Traffic_Guard|null */
	private $traffic_guard = null;

	/** @var float Duration of the most recent Elasticsearch request. */
	private $last_es_elapsed = 0.0;

	/** @return XFacets_REST_Autosuggest_Controller */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** Register the public, read-only suggest route. */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_suggestions' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'    => array(
						'default'           => '',
						'type'              => 'string',
						'sanitize_callback' => array( $this, 'sanitize_query_argument' ),
						'validate_callback' => array( $this, 'validate_query_argument' ),
					),
					'lang' => array(
						'default'           => '',
						'type'              => 'string',
						'sanitize_callback' => array( $this, 'sanitize_language_argument' ),
					),
				),
			)
		);
	}

	/** @param mixed $value @return string */
	public function sanitize_query_argument( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
		$value = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		$value = preg_replace( '/\s+/u', ' ', trim( $value ) );

		return $this->unicode_substr( $value, 0, 100 );
	}

	/** @param mixed $value @return bool|WP_Error */
	public function validate_query_argument( $value ) {
		if ( ! is_string( $value ) ) {
			return new WP_Error( 'xfacets_invalid_query', __( 'The search query must be text.', 'xfacets' ) );
		}

		if ( $this->unicode_strlen( $value ) > 100 ) {
			return new WP_Error( 'xfacets_query_too_long', __( 'The search query may not exceed 100 characters.', 'xfacets' ) );
		}

		return true;
	}

	/**
	 * Resolve `lang` against the site's allowlist.
	 *
	 * Anything unrecognised collapses to the default language rather than passing through. The
	 * value is part of the response cache key, so an open parameter would let a single visitor
	 * mint unlimited cache entries and uncached Elasticsearch requests.
	 *
	 * @param mixed $value Requested language.
	 * @return string
	 */
	public function sanitize_language_argument( $value ) {
		return xfacets_resolve_search_bar_language( $value );
	}

	/**
	 * Return query suggestions, product rows and zero-state metadata.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_suggestions( WP_REST_Request $request ) {
		// Ahead of the cache, the rate limiter and the circuit breaker on purpose. None of the
		// three should spend budget or record a failure for a feature this site has not enabled:
		// a WordPress-mode store would otherwise sit behind a permanently open circuit, which
		// reads in the diagnostics panel as an Elasticsearch incident rather than a setting.
		if ( ! xfacets_search_bar_is_available() ) {
			return $this->service_response( 503, 'elasticsearch_required' );
		}

		$query = $this->sanitize_query_argument( $request->get_param( 'q' ) );
		$lang  = function_exists( 'xfacets_get_current_catalog_language' )
			? xfacets_get_current_catalog_language()
			: $this->sanitize_language_argument( $request->get_param( 'lang' ) );
		if ( is_wp_error( $lang ) ) {
			return $this->service_response( 503, 'language_unavailable' );
		}
		$runtime = $this->get_runtime_config();
		$key     = $this->get_cache_key( $query, $lang, $runtime );
		$zero    = '' === $query;
		$found   = false;
		$cached  = $this->cache_get( $key, $found, $zero );

		if ( $found && is_array( $cached ) ) {
			return $this->payload_response( $cached, 'HIT', 0 );
		}

		$rate = $this->consume_request_budget( $request );
		if ( is_wp_error( $rate ) ) {
			$rate_data = $rate->get_error_data();
			return $this->service_response( 429, 'rate_limited', (int) ( $rate_data['retry_after'] ?? 0 ) );
		}

		$circuit_retry = $this->get_circuit_retry_after();
		if ( $circuit_retry > 0 ) {
			return $this->service_response( 503, 'circuit_open', $circuit_retry );
		}

		$started = microtime( true );
		$payload = $this->build_payload( $query, $lang, $runtime );
		$elapsed = microtime( true ) - $started;

		if ( is_wp_error( $payload ) ) {
			if ( in_array( $payload->get_error_code(), self::UNSUPPORTED_CONFIGURATION_CODES, true ) ) {
				return $this->service_response( 503, 'suggestions_unsupported' );
			}
			$this->record_circuit_failure();

			return $this->service_response( 503, 'search_unavailable', $this->get_circuit_retry_after() );
		}

		if ( $elapsed >= $this->get_circuit_policy()['slow_seconds'] ) {
			$this->record_circuit_failure();
		} else {
			$this->reset_circuit();
		}

		// Local catalogue work must not be recorded as a gateway circuit failure.
		$payload['taxonomy_groups'] = class_exists( 'XFacets_Search_Taxonomy_Provider' )
			? ( new XFacets_Search_Taxonomy_Provider() )->suggest( $query, $lang, $runtime, $payload['products'] )
			: array();

		$this->cache_set( $key, $payload, $zero ? $runtime['zero_ttl'] : $runtime['query_ttl'], $zero );

		return $this->payload_response( $payload, 'MISS', $this->last_es_elapsed, $elapsed );
	}

	/** @return array */
	private function get_runtime_config() {
		return xfacets_get_search_bar_runtime_config();
	}

	/** @return array|WP_Error */
	private function build_payload( $query, $lang, $runtime ) {
		$app       = function_exists( 'xfacets' ) ? xfacets() : null;
		$services  = is_object( $app ) ? get_object_vars( $app ) : array();
		$transport = $services['product_transport'] ?? null;
		if ( ! is_object( $transport ) || ! method_exists( $transport, 'suggest' ) ) {
			return new WP_Error( 'xfacets_search_unavailable' );
		}
		return $this->build_gateway_payload( $transport, $query, $lang, $runtime );
	}

	/**
	 * Build the unchanged public payload from the dedicated semantic gateway projection.
	 * Trending and correction selection remain store-local presentation policy.
	 *
	 * @return array|WP_Error
	 */
	private function build_gateway_payload( $transport, $query, $lang, $runtime ) {
		$is_query              = $this->unicode_strlen( $query ) >= $runtime['minimum_characters'];
		$gateway_started       = microtime( true );
		$result                = $transport->suggest( $query, $runtime );
		$this->last_es_elapsed = microtime( true ) - $gateway_started;
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$completions = $is_query
			? $this->map_gateway_completion_options( $result['completions'] ?? array(), $runtime['completion_limit'] )
			: array();
		$fuzzy       = $is_query
			? $this->map_gateway_completion_options( $result['correction_candidates'] ?? array(), $runtime['completion_limit'] )
			: array();
		$correction  = null;
		if ( $is_query && empty( $completions ) && $runtime['show_correction'] ) {
			$correction = $this->choose_correction( $query, $fuzzy );
		}

		return array(
			'query'             => $query,
			'completions'       => $completions,
			'correction'        => $correction,
			'products'          => $is_query ? $this->published_gateway_products( $result['products'] ?? array() ) : array(),
			'total'             => $is_query ? (int) ( $result['total'] ?? 0 ) : 0,
			'trending'          => ! $is_query ? ( new XFacets_Search_Config_Repository() )->get_resolved_trending( $lang ) : array(),
			'featured_products' => ! $is_query ? $this->published_gateway_products( $result['featured_products'] ?? array() ) : array(),
			'catalog_total'     => (int) ( $result['catalog_total'] ?? 0 ),
			'lang'              => $lang,
		);
	}

	/** @return array */
	private function map_gateway_completion_options( $values, $limit ) {
		$options = array();
		$seen    = array();
		foreach ( (array) $values as $value ) {
			$label = $this->sanitize_query_argument( $value );
			$key   = $this->normalize_text( $label );
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$options[]    = array(
				'label' => $label,
				'query' => $label,
			);
			if ( count( $options ) >= $limit ) {
				break;
			}
		}

		return $options;
	}

	/** Keep WordPress publication state authoritative between syncs. */
	private function published_gateway_products( $products ) {
		$published = array();
		foreach ( (array) $products as $product ) {
			if ( is_array( $product ) && 'publish' === get_post_status( (int) ( $product['id'] ?? 0 ) ) ) {
				$published[] = $product;
			}
		}

		return $published;
	}

	/** @return array|null */
	private function choose_correction( $query, $options ) {
		$query_normalized = $this->normalize_text( $query );
		$allowed          = $this->unicode_strlen( $query_normalized ) < 3 ? 0 : ( $this->unicode_strlen( $query_normalized ) <= 5 ? 1 : 2 );

		foreach ( $options as $option ) {
			$candidate = $this->normalize_text( $option['query'] );
			if ( $candidate === $query_normalized || false !== strpos( $candidate, ' ' ) ) {
				continue;
			}

			if ( levenshtein( remove_accents( $query_normalized ), remove_accents( $candidate ) ) <= $allowed ) {
				return $option;
			}
		}

		return null;
	}

	/** @return string */
	private function get_cache_key( $query, $lang, $runtime ) {
		$config    = ( new XFacets_Search_Config_Repository() )->get();
		$sync      = get_option( 'xfacets_sync', array() );
		$transport = array( 'mode' => 'gateway' );
		$app       = function_exists( 'xfacets' ) ? xfacets() : null;
		$services  = is_object( $app ) ? get_object_vars( $app ) : array();
		$selector  = $services['product_transport'] ?? null;
		if ( is_object( $selector ) ) {
			$assignment = class_exists( 'XFacets\\Indexables\\XFacets_Index_Slot_Assignment' )
				? \XFacets\Indexables\XFacets_Index_Slot_Assignment::current()
				: null;
			if ( $assignment ) {
				$transport['cache_server_id'] = $assignment->cache_server_id();
				$transport['slot']            = $assignment->slot();
				$transport['revision']        = $assignment->revision();
			}
		}
		$parts = array(
			'q'                 => $this->normalize_text( $query ),
			'lang'              => $lang,
			'config'            => array(
				'schema_version' => (int) ( $config['schema_version'] ?? 0 ),
				'updated_at'     => (string) ( $config['updated_at'] ?? '' ),
				'fields'         => $config['search_bar']['fields'] ?? array(),
			),
			'taxonomy_revision' => class_exists( 'XFacets_Search_Taxonomy_Cache' ) ? XFacets_Search_Taxonomy_Cache::revision() : '',
			'generation'        => (int) ( $sync['end_time_gmt'] ?? 0 ),
			'transport'         => $transport,
			'runtime'           => $runtime,
			'plugin'            => XFacets_VERSION,
			'contract'          => self::CACHE_VERSION,
		);

		return 'response_' . hash( 'sha256', wp_json_encode( $parts ) );
	}

	/**
	 * Read from the object cache, with a bounded transient fallback.
	 *
	 * @param string $key        Cache key.
	 * @param bool   $found      Populated by reference.
	 * @param bool   $zero_state Whether this is the empty-query response.
	 * @return mixed
	 */
	private function cache_get( $key, &$found, $zero_state ) {
		$cache_found = null;
		$value       = wp_cache_get( $key, self::CACHE_GROUP, false, $cache_found );
		$found       = (bool) $cache_found;
		if ( $found || ! $this->uses_transient_fallback( $zero_state ) ) {
			return $value;
		}

		$value = get_transient( 'xfacets_suggest_' . $key );
		$found = false !== $value;

		return $value;
	}

	/**
	 * Persist one response in the object cache, and in a transient only when that is safe.
	 *
	 * @param string $key        Cache key.
	 * @param array  $payload    Response payload.
	 * @param int    $ttl        Lifetime in seconds.
	 * @param bool   $zero_state Whether this is the empty-query response.
	 */
	private function cache_set( $key, $payload, $ttl, $zero_state ) {
		wp_cache_set( $key, $payload, self::CACHE_GROUP, $ttl );
		if ( $this->uses_transient_fallback( $zero_state ) ) {
			set_transient( 'xfacets_suggest_' . $key, $payload, $ttl );
		}
	}

	/**
	 * Whether a response may be mirrored into a transient.
	 *
	 * Without a persistent object cache, transients land in `wp_options`. The zero state has one
	 * key per language, so it is safe and it is also the highest-traffic response — every focus of
	 * every search bar. Query responses have unbounded key cardinality: a stream of unique random
	 * queries would write two rows per request until the daily expired-transient cleanup runs.
	 * Those responses stay memory-only, which costs a cache miss and leaves Elasticsearch
	 * protected by the rate limiter and circuit breaker instead of the database.
	 *
	 * @param bool $zero_state Whether this is the empty-query response.
	 * @return bool
	 */
	private function uses_transient_fallback( $zero_state ) {
		return $zero_state && ! wp_using_ext_object_cache();
	}

	/**
	 * Rate limiting and circuit breaking, shared with the product-search route.
	 *
	 * The filter names, transient key and defaults below are the ones this class used when the
	 * implementation lived here, so a site that already tunes
	 * `xfacets_search_suggest_rate_limit` keeps its tuning.
	 *
	 * @return XFacets_REST_Traffic_Guard
	 */
	private function guard() {
		if ( null === $this->traffic_guard ) {
			$this->traffic_guard = new XFacets_REST_Traffic_Guard(
				self::CACHE_GROUP,
				self::CIRCUIT_TRANSIENT,
				'xfacets_search_suggest_rate_limit',
				'xfacets_search_suggest_circuit_breaker',
				array(
					'limit'  => 120,
					'window' => MINUTE_IN_SECONDS,
				),
				array(
					'failures'     => 3,
					'cooldown'     => 30,
					'slow_seconds' => 1.5,
				)
			);
		}

		return $this->traffic_guard;
	}

	/** @return true|WP_Error */
	private function consume_request_budget( $request ) {
		return $this->guard()->consume_request_budget( $request );
	}

	/** @return array */
	private function get_circuit_policy() {
		return $this->guard()->get_circuit_policy();
	}

	/** @return int */
	private function get_circuit_retry_after() {
		return $this->guard()->get_circuit_retry_after();
	}

	private function record_circuit_failure() {
		$this->guard()->record_circuit_failure();
	}

	private function reset_circuit() {
		$this->guard()->reset_circuit();
	}

	/** @return WP_REST_Response */
	private function payload_response( $payload, $cache_status, $es_elapsed, $origin_elapsed = 0 ) {
		$response = new WP_REST_Response( $payload, 200 );
		$response->header( 'X-XFacets-Cache', $cache_status );
		$response->header( 'X-XFacets-ES-Time', number_format( $es_elapsed * 1000, 2, '.', '' ) );
		$response->header( 'X-XFacets-Origin-Time', number_format( $origin_elapsed * 1000, 2, '.', '' ) );

		return $response;
	}

	/** @return WP_REST_Response */
	private function service_response( $status, $code, $retry_after = 0 ) {
		if ( 429 === $status ) {
			$message = __( 'Too many search requests. Please try again shortly.', 'xfacets' );
		} elseif ( 'suggestions_unsupported' === $code ) {
			// Deliberately no `Retry-After`: this resolves only when the Search Bar fields or the
			// managed gateway change, not after a cooldown.
			$message = __( 'Search suggestions are unavailable for the current Search Bar fields. Submitting the search still shows results.', 'xfacets' );
		} elseif ( 'elasticsearch_required' === $code ) {
			// Not "temporarily": nothing about this resolves on its own, and no `Retry-After` is
			// sent, so a client that polls on 503 stops instead of hammering an endpoint that
			// will keep refusing until the site changes filter mode.
			$message = __( 'Search suggestions require managed Elasticsearch and are not enabled on this site.', 'xfacets' );
		} else {
			$message = __( 'Search suggestions are temporarily unavailable.', 'xfacets' );
		}

		$response = new WP_REST_Response(
			array(
				'code'    => 'xfacets_' . $code,
				'message' => $message,
			),
			$status
		);
		if ( $retry_after > 0 ) {
			$response->header( 'Retry-After', (string) $retry_after );
		}

		return $response;
	}

	/** @return string */
	private function normalize_text( $value ) {
		$value = $this->sanitize_query_argument( $value );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/** @return int */
	private function unicode_strlen( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
	}

	/** @return string */
	private function unicode_substr( $value, $start, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $value, $start, $length, 'UTF-8' ) : substr( (string) $value, $start, $length );
	}
}

return XFacets_REST_Autosuggest_Controller::instance();

<?php
/**
 * Focused tests for the public autosuggest REST boundary.
 *
 * Run with: php tests/test-search-suggest-rest-contract.php
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'XFacets_VERSION', 'test' );

$GLOBALS['xfacets_test_filters']     = array();
$GLOBALS['xfacets_test_options']     = array();
$GLOBALS['xfacets_test_transients']  = array();
$GLOBALS['xfacets_test_cache']       = array();
$GLOBALS['xfacets_test_app']         = (object) array( 'cache_server' => true );
$GLOBALS['xfacets_test_post_status'] = array();

class WP_Error {
	private $code;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code = $code;
		$this->data = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_data( $key = '' ) {
		return $key && is_array( $this->data ) ? ( $this->data[ $key ] ?? null ) : $this->data;
	}
}

class WP_REST_Server {
	const READABLE = 'GET';
}

class WP_REST_Request {
	private $params;

	public function __construct( array $params = array() ) {
		$this->params = $params;
	}

	public function get_param( $name ) {
		return $this->params[ $name ] ?? null;
	}
}

class WP_REST_Response {
	public $data;
	public $status;
	public $headers = array();

	public function __construct( $data, $status ) {
		$this->data   = $data;
		$this->status = $status;
	}

	public function header( $name, $value ) {
		$this->headers[ $name ] = $value;
	}
}

function add_action() {}
function register_rest_route() {}
function __return_true() { return true; }
function __( $value ) { return $value; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function determine_locale() { return 'en_US'; }
function get_locale() { return 'en_US'; }
function remove_accents( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function esc_url_raw( $value ) { return (string) $value; }
function absint( $value ) { return abs( (int) $value ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_post_status( $id = 0 ) { return $GLOBALS['xfacets_test_post_status'][ (int) $id ] ?? 'publish'; }
function wp_salt() { return 'unit-test-secret'; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_using_ext_object_cache() { return false; }
function xfacets_search_bar_is_available() { return true; }
function xfacets_get_current_catalog_language() { return $GLOBALS['xfacets_test_current_catalog_language'] ?? 'en'; }

function apply_filters( $name, $value, ...$args ) {
	return isset( $GLOBALS['xfacets_test_filters'][ $name ] )
		? call_user_func( $GLOBALS['xfacets_test_filters'][ $name ], $value, ...$args )
		: $value;
}

function get_option( $name, $default = false ) {
	return $GLOBALS['xfacets_test_options'][ $name ] ?? $default;
}

function get_transient( $name ) {
	return $GLOBALS['xfacets_test_transients'][ $name ] ?? false;
}

function set_transient( $name, $value, $ttl ) {
	$GLOBALS['xfacets_test_transients'][ $name ] = $value;
	return true;
}

function delete_transient( $name ) {
	unset( $GLOBALS['xfacets_test_transients'][ $name ] );
	return true;
}

function wp_cache_get( $key, $group, $force = false, &$found = null ) {
	$cache_key = $group . ':' . $key;
	$found     = array_key_exists( $cache_key, $GLOBALS['xfacets_test_cache'] );
	return $found ? $GLOBALS['xfacets_test_cache'][ $cache_key ] : false;
}

function wp_cache_set( $key, $value, $group, $ttl ) {
	$GLOBALS['xfacets_test_cache'][ $group . ':' . $key ] = $value;
	return true;
}

/**
 * Minimal stand-in for the product query builder.
 *
 * The suggest endpoint must be testable without Elasticsearch, otherwise the only coverage of
 * `build_payload()` is the manual ES harness and payload-shaping regressions stay invisible.
 */
class XFacets_Test_Query_Builder {
	/** @var \XFacets\Models\CacheServers\XFacets_Cache_Server_Res */
	public $result;

	/** @var \XFacets\Models\CacheServers\XFacets_Cache_Server_Req|null Last request received. */
	public $received = null;

	public function map_facets_to_server_req( &$req ) {
		return $req;
	}

	public function get_catalog_visibility_filter_for_server() {
		return array( 'bool' => array( 'must' => array( array( 'term' => array( 'post_status' => 'publish' ) ) ) ) );
	}

	public function query( $req ) {
		$this->received = $req;

		return $this->result;
	}
}

/** Stubbed so `build_payload()` can run without the plugin container. */
function xfacets_factory_create_query_builder( $indexable ) {
	return $GLOBALS['xfacets_test_query_builder'] ?? null;
}

function xfacets() { return $GLOBALS['xfacets_test_app']; }

class XFacets_Test_Gateway_Suggestion_Transport {
	public $result;
	public $received = null;
	public $calls = 0;
	public function __construct( $result ) { $this->result = $result; }
	public function uses_gateway() { return true; }
	public function suggest( $query, array $runtime ) {
		++$this->calls;
		$this->received = array( 'query' => $query, 'runtime' => $runtime );
		return $this->result;
	}
}

function xfacets_get_search_bar_runtime_config() {
	return $GLOBALS['xfacets_test_runtime'];
}

class XFacets_Search_Config_Repository {
	public function get() {
		return array( 'schema_version' => 3, 'updated_at' => '', 'search_bar' => array( 'fields' => $GLOBALS['xfacets_test_bar_fields'] ?? array() ) );
	}

	public function get_resolved_trending( $language ) {
		$GLOBALS['xfacets_test_trending_language'] = $language;
		return $GLOBALS['xfacets_test_trending'] ?? array();
	}
}

require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once dirname( __DIR__ ) . '/includes/search/xfacets-search-bar-language.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-rest-autosuggest-controller.php';

/** Build a runtime config matching the shipped defaults. */
function xfacets_test_runtime_config( array $overrides = array() ) {
	return $overrides + array(
		'results_page_id'    => 0,
		'placeholder'        => 'Search the store…',
		'minimum_characters' => 3,
		'completion_limit'   => 6,
		'product_limit'      => 5,
		'featured_limit'     => 4,
		'show_correction'    => true,
		'show_recent'        => true,
		'query_ttl'          => 30,
		'zero_ttl'           => 300,
	);
}

/** Build an Elasticsearch response with the given hits and completion sections. */
function xfacets_test_result( $count, array $items, array $prefix_options, array $fuzzy_options ) {
	$result               = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
	$result->count        = $count;
	$result->items        = $items;
	$result->aggregations = array();
	$result->suggestions  = array(
		'catalog_prefix' => array( array( 'options' => $prefix_options ) ),
		'catalog_fuzzy'  => array( array( 'options' => $fuzzy_options ) ),
	);

	return $result;
}

function xfacets_test_gateway_product( $id, $title ) {
	return array(
		'id'                => $id,
		'title'             => $title,
		'url'               => 'https://example.test/product/' . $id,
		'image'             => array( 'src' => '', 'alt' => '', 'width' => 0, 'height' => 0 ),
		'price'             => array( 'current' => 10, 'regular' => 10, 'sale' => null, 'on_sale' => false ),
		'stock'             => array( 'status' => 'instock', 'in_stock' => true ),
		'matched_fragments' => array( $title ),
	);
}

function xfacets_test_invoke( $object, $method, ...$args ) {
	$reflection = new ReflectionMethod( $object, $method );
	return $reflection->invokeArgs( $object, $args );
}

$controller = XFacets_REST_Autosuggest_Controller::instance();
require_once __DIR__ . '/lib/assertions.php';

$tests      = array();

$tests['query_sanitizer_is_scalar_bounded_and_whitespace_stable'] = static function () use ( $controller ) {
	xfacets_same(  'Samsung Galaxy', $controller->sanitize_query_argument( "  Samsung\n\tGalaxy  " ), 'Whitespace must collapse.' );
	xfacets_same(  '', $controller->sanitize_query_argument( array( 'Samsung' ) ), 'Arrays must never reach Elasticsearch.' );
	xfacets_same(  100, strlen( $controller->sanitize_query_argument( str_repeat( 'a', 120 ) ) ), 'Sanitized input must be bounded to 100 characters.' );
	xfacets_true(  is_wp_error( $controller->validate_query_argument( str_repeat( 'a', 101 ) ) ), 'The REST validator must reject overlong raw input.' );
};

$tests['language_is_single_site_and_falls_back'] = static function () use ( $controller ) {
	xfacets_same(  'en_US', $controller->sanitize_language_argument( 'en-US' ), 'Equivalent locale separators must normalize.' );
	xfacets_same(  'en_US', $controller->sanitize_language_argument( 'ro_RO' ), 'An unindexed language must fall back to the site locale.' );
};

$tests['public_request_uses_the_current_canonical_language_not_the_client_parameter'] = static function () use ( $controller ) {
	$GLOBALS['xfacets_test_current_catalog_language'] = 'de';
	$GLOBALS['xfacets_test_runtime']                  = xfacets_test_runtime_config();
	$GLOBALS['xfacets_test_trending']                 = array( array( 'label' => 'Deutsch', 'query' => 'deutsch' ) );
	$GLOBALS['xfacets_test_transients']               = array();
	$GLOBALS['xfacets_test_cache']                    = array();
	$GLOBALS['xfacets_test_app']                      = (object) array(
		'product_transport' => new XFacets_Test_Gateway_Suggestion_Transport(
			array(
				'query' => null, 'total' => 0, 'catalog_total' => 1,
				'completions' => array(), 'correction_candidates' => array(),
				'products' => array(), 'featured_products' => array(),
			)
		),
	);

	$response = $controller->get_suggestions( new WP_REST_Request( array( 'q' => '', 'lang' => 'en_US' ) ) );

	xfacets_same( 200, $response->status, 'A valid canonical language must be served.' );
	xfacets_same( 'de', $GLOBALS['xfacets_test_trending_language'], 'The untrusted client language must not select a different catalog partition or cache projection.' );

	$GLOBALS['xfacets_test_current_catalog_language'] = 'en';
	$GLOBALS['xfacets_test_trending']                 = array();
};

$tests['public_request_fails_closed_when_the_current_language_is_not_canonical'] = static function () use ( $controller ) {
	$GLOBALS['xfacets_test_current_catalog_language'] = new WP_Error( 'xfacets_catalog_language_unavailable' );
	$response = $controller->get_suggestions( new WP_REST_Request( array( 'q' => 'phone', 'lang' => 'en_US' ) ) );

	xfacets_same( 503, $response->status, 'An invalid runtime language must not query or cache another partition.' );
	xfacets_same( 'xfacets_language_unavailable', $response->data['code'], 'The public error must describe the fail-closed language boundary.' );

	$GLOBALS['xfacets_test_current_catalog_language'] = 'en';
};

$tests['query_cache_is_partitioned_by_the_canonical_language_only'] = static function () use ( $controller ) {
	$GLOBALS['xfacets_test_runtime']    = xfacets_test_runtime_config();
	$GLOBALS['xfacets_test_transients'] = array();
	$GLOBALS['xfacets_test_cache']      = array();
	$transport                          = new XFacets_Test_Gateway_Suggestion_Transport(
		array(
			'query' => null, 'total' => 0, 'catalog_total' => 1,
			'completions' => array(), 'correction_candidates' => array(),
			'products' => array(), 'featured_products' => array(),
		)
	);
	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => $transport );

	$served = array();
	foreach ( array( array( 'de', 'de' ), array( 'en', 'en' ), array( 'de', 'de_DE' ), array( 'pt-br', 'pt_br' ), array( 'de', 'xx_XX' ) ) as $request ) {
		$GLOBALS['xfacets_test_current_catalog_language'] = $request[0];
		$response = $controller->get_suggestions( new WP_REST_Request( array( 'q' => 'Pixel', 'lang' => $request[1] ) ) );
		$served[] = array( $response->data['lang'], $response->headers['X-XFacets-Cache'] );
	}

	xfacets_same(
		array( array( 'de', 'MISS' ), array( 'en', 'MISS' ), array( 'de', 'HIT' ), array( 'pt-br', 'MISS' ), array( 'de', 'HIT' ) ),
		$served,
		'Each canonical language must own its cached response; the client parameter must not select or mint one.'
	);
	xfacets_same( 3, $transport->calls, 'Only a new canonical language may reach the gateway.' );
	xfacets_same( 3, count( $GLOBALS['xfacets_test_cache'] ), 'Client language spellings must not add cache keys.' );

	$GLOBALS['xfacets_test_current_catalog_language'] = 'en';
};

$tests['unsupported_search_bar_fields_answer_503_without_opening_the_circuit'] = static function () use ( $controller ) {
	foreach ( array( 'xfacets_gateway_suggestion_matches_unsupported', 'xfacets_search_bar_fields_unavailable' ) as $code ) {
		$GLOBALS['xfacets_test_runtime']    = xfacets_test_runtime_config();
		$GLOBALS['xfacets_test_transients'] = array();
		$GLOBALS['xfacets_test_cache']      = array();
		$transport                          = new XFacets_Test_Gateway_Suggestion_Transport( new WP_Error( $code ) );
		$GLOBALS['xfacets_test_app']        = (object) array( 'product_transport' => $transport );

		for ( $attempt = 0; $attempt < 4; $attempt++ ) {
			$response = $controller->get_suggestions( new WP_REST_Request( array( 'q' => '3-IMP-8C' ) ) );
			xfacets_same( 503, $response->status, "{$code}: the bounded unsupported response must be 503." );
			xfacets_same( 'xfacets_suggestions_unsupported', $response->data['code'], "{$code}: the response must say suggestions are unsupported, not failing." );
			xfacets_same( false, isset( $response->headers['Retry-After'] ), "{$code}: no cooldown applies to a configuration state." );
		}
		xfacets_same( 4, $transport->calls, "{$code}: a configuration state must neither open the circuit nor be cached." );
	}
};

$tests['cache_key_follows_the_search_bar_fields_and_modes'] = static function () use ( $controller ) {
	$runtime = xfacets_test_runtime_config();
	$GLOBALS['xfacets_test_bar_fields'] = array( array( 'source' => 'meta_field', 'source_value' => '_sku', 'weight' => 6.0, 'match' => 'exact' ) );
	$exact = xfacets_test_invoke( $controller, 'get_cache_key', 'fk79', 'en', $runtime );
	$GLOBALS['xfacets_test_bar_fields'][0]['match'] = 'prefix';
	$prefix = xfacets_test_invoke( $controller, 'get_cache_key', 'fk79', 'en', $runtime );
	$GLOBALS['xfacets_test_bar_fields'][0]['weight'] = 7.0;
	$weight = xfacets_test_invoke( $controller, 'get_cache_key', 'fk79', 'en', $runtime );

	xfacets_true( $exact !== $prefix, 'Changing a matching mode must not reuse a cached suggestion response.' );
	xfacets_true( $prefix !== $weight, 'Changing a weight must not reuse a cached suggestion response.' );
	unset( $GLOBALS['xfacets_test_bar_fields'] );
};

$tests['correction_requires_a_credible_single_term_distance'] = static function () use ( $controller ) {
	$options = array( array( 'label' => 'Samsung', 'query' => 'Samsung' ) );
	xfacets_same(  $options[0], xfacets_test_invoke( $controller, 'choose_correction', 'samsng', $options ), 'One-edit typo must be corrected.' );
	xfacets_same(  $options[0], xfacets_test_invoke( $controller, 'choose_correction', 'samzng', $options ), 'Six-character two-edit typo must be corrected.' );
	xfacets_same(  null, xfacets_test_invoke( $controller, 'choose_correction', 'smzng', $options ), 'A five-character two-edit typo must stay outside AUTO.' );
	xfacets_same(  null, xfacets_test_invoke( $controller, 'choose_correction', 'samsng phone', array( array( 'label' => 'Samsung Phone', 'query' => 'Samsung Phone' ) ) ), 'V1 correction must not invent a multi-word rewrite.' );
};

$tests['rate_bucket_uses_remote_addr_not_forwarded_headers'] = static function () use ( $controller ) {
	$GLOBALS['xfacets_test_transients'] = array();
	$GLOBALS['xfacets_test_filters']['xfacets_search_suggest_rate_limit'] = static fn() => array( 'limit' => 1, 'window' => 60 );
	$_SERVER['REMOTE_ADDR']          = '192.0.2.10';
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';

	$first = xfacets_test_invoke( $controller, 'consume_request_budget', new WP_REST_Request() );
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.20';
	$second = xfacets_test_invoke( $controller, 'consume_request_budget', new WP_REST_Request() );

	xfacets_same(  true, $first, 'The first request must fit the bounded budget.' );
	xfacets_true(  is_wp_error( $second ), 'Spoofing a forwarded header must not create a fresh client bucket.' );
	xfacets_true(  false === strpos( implode( ' ', array_keys( $GLOBALS['xfacets_test_transients'] ) ), '192.0.2.10' ), 'The raw address must never appear in persisted bucket keys.' );
	unset( $GLOBALS['xfacets_test_filters']['xfacets_search_suggest_rate_limit'] );
};

$tests['correction_survives_a_typo_that_returns_no_products'] = static function () use ( $controller ) {
	// The regression this locks down: `build_payload()` used to require `$result->count > 0`
	// before offering a correction, so a typo the completion suggester could fix but the product
	// query could not match produced an empty dropdown and no way forward.
	$transport = new XFacets_Test_Gateway_Suggestion_Transport(
		array(
			'query' => 'samsng', 'total' => 0, 'catalog_total' => 20,
			'completions' => array(), 'correction_candidates' => array( 'Samsung' ),
			'products' => array(), 'featured_products' => array(),
		)
	);
	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => $transport );

	$payload = xfacets_test_invoke( $controller, 'build_payload', 'samsng', 'en_US', xfacets_test_runtime_config() );

	xfacets_true(  is_array( $payload ), 'A zero-hit query must still return a payload, not an error.' );
	xfacets_same(  0, $payload['total'], 'The typo must keep its honest zero total.' );
	xfacets_same(  array(), $payload['products'], 'No products may be invented for a zero-hit query.' );
	xfacets_same(  array(), $payload['completions'], 'A typo has no prefix completions.' );
	xfacets_true(  is_array( $payload['correction'] ), 'A credible correction must be offered precisely when nothing matched.' );
	xfacets_same(  'Samsung', $payload['correction']['label'], 'The correction must carry the suggested term.' );
	xfacets_same(  'samsng', $payload['query'], 'The original typo must be preserved for See all.' );
};

$tests['prefix_completions_suppress_the_correction_bar'] = static function () use ( $controller ) {
	$transport = new XFacets_Test_Gateway_Suggestion_Transport(
		array(
			'query' => 'sams', 'total' => 4, 'catalog_total' => 20,
			'completions' => array( 'samsung' ),
			'correction_candidates' => array( 'samsung' ),
			'products' => array(), 'featured_products' => array(),
		)
	);
	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => $transport );

	$payload = xfacets_test_invoke( $controller, 'build_payload', 'sams', 'en_US', xfacets_test_runtime_config() );

	xfacets_same(  null, $payload['correction'], 'A query that already completes must not be second-guessed with a correction.' );
	xfacets_same(  'samsung', $payload['completions'][0]['label'], 'Prefix completions must reach the public payload.' );
};

$tests['zero_state_skips_the_query_sections_and_returns_trending'] = static function () use ( $controller ) {
	$transport = new XFacets_Test_Gateway_Suggestion_Transport(
		array(
			'query' => null, 'total' => 0, 'catalog_total' => 20,
			'completions' => array(), 'correction_candidates' => array(),
			'products' => array(), 'featured_products' => array(),
		)
	);
	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => $transport );
	$GLOBALS['xfacets_test_trending']      = array( array( 'label' => 'Samsung', 'query' => 'samsung' ) );

	$payload = xfacets_test_invoke( $controller, 'build_payload', '', 'en_US', xfacets_test_runtime_config() );

	xfacets_same(  array(), $payload['completions'], 'The zero state has no completions.' );
	xfacets_same(  0, $payload['total'], 'The zero state reports no query total.' );
	xfacets_same(  array( array( 'label' => 'Samsung', 'query' => 'samsung' ) ), $payload['trending'], 'Configured Trending entries must reach the zero state.' );
	xfacets_same(  '', $transport->received['query'], 'The zero state changed before reaching the gateway.' );
	$GLOBALS['xfacets_test_trending'] = array();
};

$tests['a_query_below_the_minimum_is_served_as_the_zero_state'] = static function () use ( $controller ) {
	$transport = new XFacets_Test_Gateway_Suggestion_Transport(
		array(
			'query' => null, 'total' => 0, 'catalog_total' => 20,
			'completions' => array(), 'correction_candidates' => array(),
			'products' => array(), 'featured_products' => array(),
		)
	);
	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => $transport );

	$payload = xfacets_test_invoke( $controller, 'build_payload', 'sa', 'en_US', xfacets_test_runtime_config() );

	xfacets_same(  array(), $payload['completions'], 'Below the minimum length no completions may be returned.' );
	xfacets_same(  null, $payload['correction'], 'Below the minimum length no correction may be returned.' );
	xfacets_same(  'sa', $transport->received['query'], 'The bounded query changed before reaching the gateway.' );
};

$tests['gateway_query_preserves_public_payload_policy_without_direct_es'] = static function () use ( $controller ) {
	$runtime = xfacets_test_runtime_config();
	$result  = array(
		'query' => 'samsng',
		'total' => 2,
		'catalog_total' => 20,
		'completions' => array(),
		'correction_candidates' => array( 'Samsung' ),
		'products' => array( xfacets_test_gateway_product( 41, 'Samsung Phone' ), xfacets_test_gateway_product( 42, 'Draft Phone' ) ),
		'featured_products' => array(),
	);
	$transport = new XFacets_Test_Gateway_Suggestion_Transport( $result );
	$GLOBALS['xfacets_test_app'] = (object) array( 'cache_server' => false, 'product_transport' => $transport );
	$GLOBALS['xfacets_test_query_builder'] = null;
	$GLOBALS['xfacets_test_post_status'] = array( 41 => 'publish', 42 => 'draft' );

	$payload = xfacets_test_invoke( $controller, 'build_payload', 'samsng', 'en_US', $runtime );

	xfacets_same(  'samsng', $transport->received['query'], 'The controller changed the semantic suggestion query.' );
	xfacets_same(  2, $payload['total'], 'The managed exact total was lost.' );
	xfacets_same(  array( 41 ), array_column( $payload['products'], 'id' ), 'WordPress publication state did not filter a stale managed row.' );
	xfacets_same(  'Samsung', $payload['correction']['label'], 'The existing local correction policy was not applied to gateway candidates.' );
	xfacets_same(  array(), $payload['completions'], 'A typo unexpectedly acquired a prefix completion.' );

	$GLOBALS['xfacets_test_app'] = (object) array( 'cache_server' => true );
	$GLOBALS['xfacets_test_post_status'] = array();
};

$tests['gateway_zero_state_keeps_local_trending_and_managed_featured_rows'] = static function () use ( $controller ) {
	$runtime  = xfacets_test_runtime_config();
	$featured = xfacets_test_gateway_product( 51, 'Featured Phone' );
	$transport = new XFacets_Test_Gateway_Suggestion_Transport(
		array(
			'query' => null,
			'total' => 0,
			'catalog_total' => 20,
			'completions' => array(),
			'correction_candidates' => array(),
			'products' => array(),
			'featured_products' => array( $featured ),
		)
	);
	$GLOBALS['xfacets_test_app'] = (object) array( 'cache_server' => false, 'product_transport' => $transport );
	$GLOBALS['xfacets_test_trending'] = array( array( 'label' => 'Samsung', 'query' => 'samsung' ) );

	$payload = xfacets_test_invoke( $controller, 'build_payload', '', 'en_US', $runtime );

	xfacets_same(  array( $featured ), $payload['featured_products'], 'Managed Featured products did not reach the zero state.' );
	xfacets_same(  $GLOBALS['xfacets_test_trending'], $payload['trending'], 'Store-local Trending policy was replaced by the gateway.' );
	xfacets_same(  20, $payload['catalog_total'], 'The managed catalog total was lost.' );

	$GLOBALS['xfacets_test_app'] = (object) array( 'cache_server' => true );
	$GLOBALS['xfacets_test_trending'] = array();
};

$tests['only_the_zero_state_may_reach_the_transient_fallback'] = static function () use ( $controller ) {
	// `wp_using_ext_object_cache()` is stubbed false, i.e. the install profile most likely to be
	// under-provisioned. Query responses have unbounded key cardinality, so mirroring them into
	// `wp_options` lets a stream of random queries bloat the database two rows at a time.
	$GLOBALS['xfacets_test_transients'] = array();
	$GLOBALS['xfacets_test_cache']      = array();

	xfacets_test_invoke( $controller, 'cache_set', 'query_key', array( 'query' => 'samsung' ), 30, false );
	xfacets_same(  array(), $GLOBALS['xfacets_test_transients'], 'A query response must never be written to the transient fallback.' );

	xfacets_test_invoke( $controller, 'cache_set', 'zero_key', array( 'query' => '' ), 300, true );
	xfacets_same(  array( 'xfacets_suggest_zero_key' ), array_keys( $GLOBALS['xfacets_test_transients'] ), 'The bounded zero state must still survive without a persistent object cache.' );
	xfacets_same(  array( 'query' => '' ), get_transient( 'xfacets_suggest_zero_key' ), 'The zero state must be readable back from the transient fallback.' );

	xfacets_same(  false, xfacets_test_invoke( $controller, 'uses_transient_fallback', false ), 'Query responses stay memory-only.' );
	xfacets_same(  true, xfacets_test_invoke( $controller, 'uses_transient_fallback', true ), 'The zero state keeps its durable fallback.' );
};

$tests['circuit_breaker_opens_and_recovers'] = static function () use ( $controller ) {
	$GLOBALS['xfacets_test_transients'] = array();
	$GLOBALS['xfacets_test_filters']['xfacets_search_suggest_circuit_breaker'] = static fn() => array( 'failures' => 1, 'cooldown' => 5, 'slow_seconds' => 1 );

	xfacets_test_invoke( $controller, 'record_circuit_failure' );
	xfacets_true(  xfacets_test_invoke( $controller, 'get_circuit_retry_after' ) > 0, 'One configured failure must open the circuit.' );
	xfacets_test_invoke( $controller, 'reset_circuit' );
	xfacets_same(  0, xfacets_test_invoke( $controller, 'get_circuit_retry_after' ), 'The circuit must recover after a successful probe.' );
	unset( $GLOBALS['xfacets_test_filters']['xfacets_search_suggest_circuit_breaker'] );
};

xfacets_run( $tests, 'search suggest rest contract tests' );

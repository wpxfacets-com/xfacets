<?php
/**
 * Focused tests for the Search Bar availability gate.
 *
 * The bar is Elasticsearch-only end to end, so every surface that can render it — the shortcode,
 * the block, the block editor state and the public autosuggest route — is gated on one function.
 * These tests pin that gate and the two behaviours that make it honest rather than merely quiet:
 * an editor is told why nothing rendered, and the endpoint refuses before it can spend the rate
 * limiter's budget or trip its own circuit breaker.
 *
 * Run with: php tests/test-search-bar-availability.php
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

$GLOBALS['xfacets_test_filters']    = array();
$GLOBALS['xfacets_test_transients'] = array();
$GLOBALS['xfacets_test_enqueued']   = array();
$GLOBALS['xfacets_test_can_edit']   = false;
$GLOBALS['xfacets_test_settings']   = array( 'general' => array( 'product' => array( 'filter_mode' => 'wp-query' ) ) );
$GLOBALS['xfacets_test_app']        = null;

class WP_Error {}

class WP_REST_Server {
	const READABLE = 'GET';
}

class WP_REST_Request {}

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

/** Stands in for the real settings store; the gate reads exactly one key out of it. */
class XFacets_Admin_Settings {
	public static function get_settings() {
		return $GLOBALS['xfacets_test_settings'];
	}
}

class XFacets_Test_Search_Bar_Transport {
	private $gateway;
	private $suggestions;
	public function __construct( $gateway, $suggestions ) { $this->gateway = $gateway; $this->suggestions = $suggestions; }
	public function uses_gateway() { return $this->gateway; }
	public function supports_suggestions() { return $this->suggestions; }
}

$GLOBALS['xfacets_test_app'] = (object) array(
	'product_transport' => new XFacets_Test_Search_Bar_Transport( true, true ),
);

function xfacets() { return $GLOBALS['xfacets_test_app']; }

function apply_filters( $name, $value, ...$args ) {
	return isset( $GLOBALS['xfacets_test_filters'][ $name ] )
		? call_user_func( $GLOBALS['xfacets_test_filters'][ $name ], $value, ...$args )
		: $value;
}

function add_action() {}
function add_shortcode() {}
function register_rest_route() {}
function __return_true() { return true; }
function __( $value ) { return $value; }
function _x( $value ) { return $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url_raw( $value ) { return (string) $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function current_user_can( $capability ) { return (bool) $GLOBALS['xfacets_test_can_edit']; }
function wp_enqueue_script( $handle ) { $GLOBALS['xfacets_test_enqueued'][] = $handle; }
function wp_enqueue_style( $handle ) { $GLOBALS['xfacets_test_enqueued'][] = $handle; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function get_transient( $name ) { return $GLOBALS['xfacets_test_transients'][ $name ] ?? false; }
function set_transient( $name, $value, $ttl ) { $GLOBALS['xfacets_test_transients'][ $name ] = $value; return true; }
function delete_transient( $name ) { unset( $GLOBALS['xfacets_test_transients'][ $name ] ); return true; }

require_once dirname( __DIR__ ) . '/includes/xfacets-functions.php';
require_once dirname( __DIR__ ) . '/includes/xfacets-shortcode-functions.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-rest-autosuggest-controller.php';

function xfacets_test_set_filter_mode( $mode ) {
	$GLOBALS['xfacets_test_settings']['general']['product']['filter_mode'] = $mode;
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['gate_follows_filter_mode'] = static function () {
	xfacets_test_set_filter_mode( 'wp-query' );
	xfacets_same(  false, xfacets_search_bar_is_available(), 'WordPress filter mode cannot serve suggestions and must gate the bar off.' );

	xfacets_test_set_filter_mode( 'elastic-search' );
	xfacets_same(  true, xfacets_search_bar_is_available(), 'Elasticsearch filter mode must leave the bar available.' );
};

$tests['gate_defaults_closed_on_a_malformed_setting'] = static function () {
	$GLOBALS['xfacets_test_settings'] = array( 'general' => array( 'product' => array() ) );
	xfacets_same(  false, xfacets_search_bar_is_available(), 'A missing filter mode must read as WordPress mode, not as permission to render.' );

	$GLOBALS['xfacets_test_settings'] = array( 'general' => array( 'product' => array( 'filter_mode' => 'wp-query' ) ) );
};

$tests['managed_gateway_requires_the_explicit_suggestion_capability'] = static function () {
	xfacets_test_set_filter_mode( 'elastic-search' );
	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => new XFacets_Test_Search_Bar_Transport( true, false ) );
	xfacets_same(  false, xfacets_search_bar_is_available(), 'A pre-suggestion gateway must keep the Search Bar hidden.' );

	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => new XFacets_Test_Search_Bar_Transport( true, true ) );
	xfacets_same(  true, xfacets_search_bar_is_available(), 'The explicit managed suggestion capability must unlock the Search Bar.' );

	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => new XFacets_Test_Search_Bar_Transport( true, true ) );
};

$tests['filter_is_the_seam_for_a_site_serving_its_own_suggestions'] = static function () {
	xfacets_test_set_filter_mode( 'wp-query' );
	$GLOBALS['xfacets_test_filters']['xfacets_search_bar_is_available'] = static fn() => true;
	xfacets_same(  true, xfacets_search_bar_is_available(), 'The filter must be able to force the bar on.' );

	$GLOBALS['xfacets_test_filters']['xfacets_search_bar_is_available'] = static fn() => false;
	xfacets_test_set_filter_mode( 'elastic-search' );
	xfacets_same(  false, xfacets_search_bar_is_available(), 'The filter must be able to force the bar off.' );

	unset( $GLOBALS['xfacets_test_filters']['xfacets_search_bar_is_available'] );
};

$tests['reason_is_empty_only_while_the_bar_works'] = static function () {
	xfacets_test_set_filter_mode( 'elastic-search' );
	xfacets_same(  '', xfacets_get_search_bar_unavailable_reason(), 'An available bar has nothing to explain.' );

	xfacets_test_set_filter_mode( 'wp-query' );
	xfacets_true(  '' !== xfacets_get_search_bar_unavailable_reason(), 'A gated bar must carry a reason for the surfaces that display one.' );
};

$tests['visitor_gets_nothing_and_pays_for_nothing'] = static function () {
	xfacets_test_set_filter_mode( 'wp-query' );
	$GLOBALS['xfacets_test_can_edit'] = false;
	$GLOBALS['xfacets_test_enqueued'] = array();

	xfacets_same(  '', xfacets_render_search_bar(), 'A visitor must not be shown a control that cannot work.' );
	xfacets_same(  array(), $GLOBALS['xfacets_test_enqueued'], 'A gated bar must not enqueue its Vue bundle or stylesheet.' );
};

$tests['editor_is_told_why_the_bar_is_missing'] = static function () {
	xfacets_test_set_filter_mode( 'wp-query' );
	$GLOBALS['xfacets_test_can_edit'] = true;
	$GLOBALS['xfacets_test_enqueued'] = array();

	$markup = xfacets_render_search_bar();

	xfacets_true(  str_contains( $markup, 'xfacets-search-bar__configuration-message' ), 'The explanation must reuse the existing configuration-message treatment.' );
	xfacets_true(  str_contains( $markup, 'managed Elasticsearch' ), 'The explanation must name the actual requirement.' );
	xfacets_true(  ! str_contains( $markup, '<input' ), 'A gated bar must not render an input that leads nowhere useful.' );
	xfacets_same(  array(), $GLOBALS['xfacets_test_enqueued'], 'Explaining the gate must not enqueue the bundle either.' );

	$GLOBALS['xfacets_test_can_edit'] = false;
};

$tests['suggest_route_refuses_before_spending_anything'] = static function () {
	xfacets_test_set_filter_mode( 'wp-query' );
	$GLOBALS['xfacets_test_transients'] = array();

	$response = XFacets_REST_Autosuggest_Controller::instance()->get_suggestions( new WP_REST_Request() );

	xfacets_same(  503, $response->status, 'A site without Elasticsearch must refuse the suggest route.' );
	xfacets_same(  'xfacets_elasticsearch_required', $response->data['code'], 'The refusal must be distinguishable from an Elasticsearch incident.' );
	xfacets_true(  ! str_contains( $response->data['message'], 'temporarily' ), 'Nothing about this resolves on its own; the message must not promise that it will.' );
	xfacets_true(  ! isset( $response->headers['Retry-After'] ), 'No Retry-After: a polling client would hammer an endpoint that will keep refusing.' );

	// The circuit breaker and the rate limiter both persist through transients. An untouched
	// transient store is what proves the gate ran ahead of them, so a WordPress-mode store never
	// shows up in the diagnostics panel as an Elasticsearch failure.
	xfacets_same(  array(), $GLOBALS['xfacets_test_transients'], 'The gate must run before the rate limiter and the circuit breaker.' );
};

xfacets_run( $tests, 'search bar availability tests' );

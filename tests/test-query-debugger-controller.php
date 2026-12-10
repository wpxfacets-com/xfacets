<?php
/**
 * Query Debugger action route: authorization, strict input, receipts, exactly-once Run without
 * the final filter, executed-experiment receipts, Check context, the per-user rate limit and the
 * absence of persistence and Analytics side effects.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

final class WP_REST_Server {
	const CREATABLE = 'POST';
}

final class WP_REST_Request {
	private string $body;
	private array $headers;
	public function __construct( string $body, array $headers = array() ) {
		$this->body    = $body;
		$this->headers = $headers;
	}
	public function get_body() { return $this->body; }
	public function get_header( $name ) { return $this->headers[ strtolower( $name ) ] ?? null; }
}

final class WP_REST_Response {
	public $data;
	public int $status;
	public array $headers = array();
	public function __construct( $data, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function header( $name, $value ) { $this->headers[ $name ] = $value; }
	public function get_data() { return $this->data; }
}

/** Analytics must never be reached from a tool action. */
final class XFacets_Search_Analytics_Runtime {
	public static function instance() { throw new RuntimeException( 'Analytics was reached from the Query Debugger.' ); }
}

/** Advisory-lock and prepare surface of wpdb the rate limiter uses. */
final class XF_Lock_Wpdb {
	public string $prefix = 'wp_';
	public array $statements = array();
	public function prepare( $query, ...$args ) { return vsprintf( str_replace( '%s', "'%s'", $query ), $args ); }
	public function get_var( $sql ) {
		$this->statements[] = $sql;
		if ( str_starts_with( $sql, 'SELECT GET_LOCK' ) ) {
			if ( ! empty( $GLOBALS['xf_lock_null'] ) ) {
				return null;
			}
			return empty( $GLOBALS['xf_lock_busy'] ) ? '1' : '0';
		}
		return '1';
	}
}

$GLOBALS['wpdb']        = new XF_Lock_Wpdb();
$GLOBALS['xf_state']    = array();
$GLOBALS['xf_filters']  = array();
$GLOBALS['xf_hook_runs'] = 0;

function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_strip_all_tags( $text ) { return strip_tags( (string) $text ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function wp_unslash( $value ) { return $value; }
function add_action( ...$args ) {}
function register_rest_route( ...$args ) { $GLOBALS['xf_routes'][] = $args; }
function is_user_logged_in() { return 0 < $GLOBALS['xf_state']['user']; }
function current_user_can( $capability ) { return 'manage_options' === $capability && ! empty( $GLOBALS['xf_state']['admin'] ); }
function is_admin() { return $GLOBALS['xf_state']['is_admin'] ?? false; }
function is_admin_bar_showing() { return $GLOBALS['xf_state']['bar_showing'] ?? true; }
function did_action( $hook ) { return $GLOBALS['xf_state']['bar_rendered'] ?? 1; }
function xfacets_owns_catalog_query() { return $GLOBALS['xf_state']['owns_catalog'] ?? false; }
function esc_url_raw( $url ) { return $url; }
function add_query_arg( $key, $value ) { return '/?f_brand=apple&' . $key . '=' . $value; }
function wp_enqueue_script( $handle ) { $GLOBALS['xf_state']['enqueued'][] = $handle; }
function wp_add_inline_script( $handle, $script, $position = 'after' ) { $GLOBALS['xf_state']['inline'][] = array( $handle, $script, $position ); }

final class XFacets_Admin_Bar {
	const NODE_ID = 'xfacets';
}
function get_current_user_id() { return $GLOBALS['xf_state']['user']; }
function get_current_blog_id() { return 1; }
function wp_verify_nonce( $nonce, $action ) { return 'wp_rest' === $action && 'nonce-ok' === $nonce ? 1 : false; }
function wp_get_session_token() { return 'session-' . $GLOBALS['xf_state']['user']; }
function wp_salt( $scheme = 'auth' ) { return 'salt'; }
function wp_generate_uuid4() { return '00000000-0000-4000-8000-' . str_pad( (string) ++$GLOBALS['xf_state']['uuid'], 12, '0', STR_PAD_LEFT ); }
function xfacets_get_site_filter_form_id() { return 12; }
function xfacets_get_current_catalog_language() { return $GLOBALS['xf_state']['language']; }
function get_transient( $key ) { return $GLOBALS['xf_state']['transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['xf_state']['transients'][ $key ] = $value; return true; }
function has_filter( $hook ) { return ! empty( $GLOBALS['xf_filters'][ $hook ] ); }
function add_filter( $hook, $callback ) { $GLOBALS['xf_filters'][ $hook ][] = $callback; }
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['xf_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function get_post_stati() { return array( 'publish' => 1 ); }
function wc_get_product_types() { return array( 'simple' => 'Simple' ); }
function wc_get_products( $args ) { return array(); }
function wc_get_product( $id ) {
	return 41 === (int) $id ? new class() {
		public function get_id() { return 41; }
		public function get_name( $c = 'view' ) { return 'Synthetic 41'; }
		public function get_type() { return 'simple'; }
		public function is_type( $t ) { return 'simple' === $t; }
		public function get_parent_id() { return 0; }
		public function get_status( $c = 'view' ) { return 'publish'; }
		public function get_catalog_visibility( $c = 'view' ) { return 'visible'; }
		public function get_stock_status( $c = 'view' ) { return 'instock'; }
		public function is_visible() { return true; }
	} : false;
}

require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-query-debugger.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-query-debugger-body.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-product-diagnostics.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-query-debugger-controller.php';
require_once __DIR__ . '/lib/assertions.php';

/** Gateway-client double: records each search and answers or fails as configured. */
final class XF_Run_Client {
	public array $sent = array();
	public $observer = null;
	public $answer = null;
	public function observe_search( ?callable $observer ): ?callable {
		$previous       = $this->observer;
		$this->observer = $observer;
		return $previous;
	}
	public function debug_search( array $body, $language, float $seconds ) {
		$this->sent[] = array( 'body' => $body, 'language' => $language, 'seconds' => $seconds );
		if ( $this->answer instanceof WP_Error && 'xfacets_gateway_query_dsl_unavailable' === $this->answer->get_error_code() ) {
			return $this->answer;
		}
		( $this->observer )( 'sent', array( 'body' => json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 'language' => $language, 'request_id' => 'gw-run-000' . count( $this->sent ) ) );
		if ( $this->answer instanceof WP_Error ) {
			( $this->observer )( 'received', array( 'status' => 400, 'request_id' => 'gw-run-000' . count( $this->sent ) ) );
			return $this->answer;
		}
		( $this->observer )( 'received', array( 'status' => 200, 'request_id' => 'gw-run-000' . count( $this->sent ) ) );
		return $this->answer ?? array(
			'result' => array(
				'took'         => 5,
				'timed_out'    => false,
				'hits'         => array( 'total' => array( 'value' => 2, 'relation' => 'eq' ), 'hits' => array( array( '_source' => array( 'post_id' => 41 ) ), array( '_source' => array( 'post_id' => 42 ) ) ) ),
				'aggregations' => array( 'brands' => array( 'buckets' => array() ) ),
			),
		);
	}
}

function xf_reset_state(): void {
	$GLOBALS['xf_state'] = array( 'user' => 7, 'admin' => true, 'language' => 'en', 'transients' => array(), 'uuid' => 0 );
	$GLOBALS['xf_filters']   = array();
	$GLOBALS['xf_lock_busy'] = false;
	$GLOBALS['xf_lock_null'] = false;
	$GLOBALS['wpdb']->statements = array();
	$_GET                    = array( 'xfacets_debug' => '1' );
	XFacets_Query_Debugger::reset();
	XFacets_Query_Debugger::set_gate( array( 'XFacets_Query_Debugger_Controller', 'active' ) );
}

/** A signed capture receipt the way the storefront exports it. */
function xf_capture_receipt( array $overrides = array() ): array {
	$record = array_replace(
		XFacets_Query_Debugger::context(),
		array(
			'kind'       => 'capture',
			'id'         => 'cap-1',
			'language'   => 'en',
			'selection'  => array( 'facets' => array(), 'keyword' => '', 'sort' => '', 'offset' => 0, 'limit' => 12, 'page' => 1 ),
			'generated'  => '{"query":{"match_all":{}},"size":12}',
			'final'      => '{"query":{"match_all":{}},"size":12}',
			'customized' => false,
			'provenance' => array(),
			'execution'  => array( 'path' => 'gateway', 'served_by' => 'managed', 'sent' => true ),
			'result'     => array( 'count' => 2, 'relation' => 'eq', 'ids' => array( 41, 42 ), 'ids_complete' => true ),
			'render'     => array( 'observed' => true, 'loop_ids' => array( 41, 42 ), 'rendered_ids' => array( 41, 42 ) ),
		),
		$overrides
	);
	$sealed = XFacets_Query_Debugger::seal( $record );
	return array( 'payload' => $sealed['payload'], 'proof' => $sealed['proof'] );
}

function xf_post( XFacets_Query_Debugger_Controller $controller, array $data, string $nonce = 'nonce-ok' ) {
	return $controller->handle( new WP_REST_Request( json_encode( $data ), array( 'x-wp-nonce' => $nonce ) ) );
}

$tests = array();

$tests['a_listing_rendered_after_the_toolbar_gets_an_authorized_late_shortcut'] = static function (): void {
	xf_reset_state();
	$_GET = array();
	$controller = new XFacets_Query_Debugger_Controller();
	$bar = new class() {
		public array $nodes = array();
		public function add_node( $node ) { $this->nodes[] = $node; }
	};
	$controller->toolbar( $bar );
	$controller->toolbar_footer();
	xfacets_same( array(), $bar->nodes, 'No listing was known when the toolbar rendered.' );
	xfacets_same( array(), $GLOBALS['xf_state']['inline'] ?? array(), 'A non-listing received the launcher.' );

	// The theme's content hook renders a filter helper after wp_body_open.
	$GLOBALS['xf_state']['owns_catalog'] = true;
	$controller->toolbar_footer();
	$script = $GLOBALS['xf_state']['inline'][0];
	xfacets_same( 'xfacets-utils', $script[0], 'The late launcher is not attached to the shared footer script.' );
	preg_match( '/\}\)\((\{.*\})\);$/s', $script[1], $match );
	$node = json_decode( $match[1], true );
	xfacets_same( 'Enable Query Debugger', $node['title'], 'The disabled debugger needs an enable shortcut.' );
	xfacets_same( '/?f_brand=apple&xfacets_debug=1#xfacets-query-debugger', $node['href'], 'Existing filters or the URL ampersand were corrupted.' );
	xfacets_false( XFacets_Query_Debugger::enabled(), 'Adding a shortcut enabled query capture.' );

	$_GET = array( 'xfacets_debug' => '1' );
	$controller->toolbar_footer();
	xfacets_contains( 'Open Query Debugger', $GLOBALS['xf_state']['inline'][1][1], 'An enabled listing needs an open shortcut.' );
};

$tests['late_shortcuts_respect_authorization_toolbar_visibility_and_native_footer_rendering'] = static function (): void {
	foreach ( array( 'admin' => false, 'is_admin' => true, 'bar_showing' => false, 'bar_rendered' => 0 ) as $key => $value ) {
		xf_reset_state();
		$GLOBALS['xf_state']['owns_catalog'] = true;
		$GLOBALS['xf_state'][ $key ] = $value;
		( new XFacets_Query_Debugger_Controller() )->toolbar_footer();
		xfacets_same( array(), $GLOBALS['xf_state']['inline'] ?? array(), 'A late launcher bypassed ' . $key . '.' );
	}

	xf_reset_state();
	$GLOBALS['xf_state']['owns_catalog'] = true;
	$controller = new XFacets_Query_Debugger_Controller();
	$bar = new class() {
		public array $nodes = array();
		public function add_node( $node ) { $this->nodes[] = $node; }
	};
	$controller->toolbar( $bar );
	$controller->toolbar_footer();
	xfacets_count( 1, $bar->nodes, 'An early known listing lost its native shortcut.' );
	xfacets_same( array(), $GLOBALS['xf_state']['inline'] ?? array(), 'An early native shortcut received a duplicate late launcher.' );
};

$tests['the_route_requires_capability_explicit_enablement_and_a_rest_nonce'] = static function (): void {
	$controller = new XFacets_Query_Debugger_Controller( new XF_Run_Client() );
	$request    = new WP_REST_Request( '{}', array( 'x-wp-nonce' => 'nonce-ok' ) );

	xf_reset_state();
	xfacets_true( true === $controller->permission( $request ), 'An enabled administrator was refused.' );
	xf_reset_state();
	$_GET = array();
	xfacets_error( $controller->permission( $request ), 'xfacets_debug_forbidden', 'A request without the explicit flag was allowed.' );
	xf_reset_state();
	$GLOBALS['xf_state']['admin'] = false;
	xfacets_error( $controller->permission( $request ), 'xfacets_debug_forbidden', 'A user without manage_options was allowed.' );
	xf_reset_state();
	$GLOBALS['xf_state']['user'] = 0;
	xfacets_error( $controller->permission( $request ), 'xfacets_debug_forbidden', 'An anonymous visitor was allowed.' );
	xf_reset_state();
	xfacets_error( $controller->permission( new WP_REST_Request( '{}', array( 'x-wp-nonce' => 'stale' ) ) ), 'xfacets_debug_forbidden', 'An invalid nonce was accepted.' );
	xfacets_error( $controller->permission( new WP_REST_Request( '{}' ) ), 'xfacets_debug_forbidden', 'A missing nonce was accepted.' );
	xfacets_same( 403, $controller->permission( new WP_REST_Request( '{}' ) )->get_error_data()['status'], 'The refusal was not 403.' );
	$_GET = array( 'xfacets_debug' => array( '1' ) );
	xfacets_false( XFacets_Query_Debugger_Controller::active(), 'A non-scalar flag enabled the debugger.' );
};

$tests['malformed_requests_are_refused_before_any_search'] = static function (): void {
	xf_reset_state();
	$client     = new XF_Run_Client();
	$controller = new XFacets_Query_Debugger_Controller( $client );

	xfacets_error( $controller->handle( new WP_REST_Request( 'not json', array( 'x-wp-nonce' => 'nonce-ok' ) ) ), 'xfacets_debug_input', 'Invalid JSON was accepted.' );
	xfacets_error( xf_post( $controller, array( 'action' => 'delete', 'receipt' => xf_capture_receipt() ) ), 'xfacets_debug_input', 'An unknown action was accepted.' );
	xfacets_error( xf_post( $controller, array( 'action' => 'run', 'body' => '{}' ) ), 'xfacets_debug_input', 'A request without a receipt was accepted.' );
	xfacets_error( $controller->handle( new WP_REST_Request( str_repeat( ' ', XFacets_Query_Debugger_Controller::MAX_INPUT_BYTES + 1 ), array( 'x-wp-nonce' => 'nonce-ok' ) ) ), 'xfacets_debug_input', 'An oversized request was accepted.' );
	xfacets_error( xf_post( $controller, array( 'action' => 'check', 'receipt' => xf_capture_receipt(), 'kind' => array( 'id' ), 'value' => '41' ) ), 'xfacets_debug_identity', 'A non-string identity kind was accepted.' );
	xfacets_count( 0, $client->sent, 'A malformed request reached the gateway.' );
};

$tests['receipts_from_other_users_tampered_or_other_language_are_refused'] = static function (): void {
	xf_reset_state();
	$client     = new XF_Run_Client();
	$controller = new XFacets_Query_Debugger_Controller( $client );
	$receipt    = xf_capture_receipt();

	$tampered            = $receipt;
	$tampered['payload'] = str_replace( '"kind":"capture"', '"kind":"experiment"', $receipt['payload'] );
	xfacets_error( xf_post( $controller, array( 'action' => 'check', 'receipt' => $tampered, 'kind' => 'id', 'value' => '41' ) ), 'xfacets_debug_receipt_invalid', 'A capture relabeled as an executed experiment was accepted.' );

	$GLOBALS['xf_state']['user'] = 8;
	xfacets_error( xf_post( $controller, array( 'action' => 'run', 'receipt' => $receipt, 'body' => '{}' ) ), 'xfacets_debug_receipt_foreign', "Another administrator's receipt was accepted." );

	$GLOBALS['xf_state']['user']     = 7;
	$GLOBALS['xf_state']['language'] = 'de';
	xfacets_error( xf_post( $controller, array( 'action' => 'run', 'receipt' => $receipt, 'body' => '{}' ) ), 'xfacets_debug_language', 'A capture ran in another catalogue language.' );
	xfacets_count( 0, $client->sent, 'A refused receipt reached the gateway.' );
};

$tests['run_sends_the_displayed_body_once_exactly_without_the_final_filter'] = static function (): void {
	xf_reset_state();
	add_filter( 'xfacets_search_query_dsl', static function ( $body ) { ++$GLOBALS['xf_hook_runs']; return array( 'size' => 0 ); } );
	$client     = new XF_Run_Client();
	$controller = new XFacets_Query_Debugger_Controller( $client );
	$text       = "{\n  \"query\": {\"match_all\": {}},\n  \"aggs\": {\"brands\": {\"terms\": {\"field\": \"post_tax.pa_brand.slug\", \"size\": 5}}},\n  \"sort\": [],\n  \"size\": 3\n}";
	$response   = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => $text ) );

	xfacets_count( 1, $client->sent, 'Run did not submit exactly once.' );
	xfacets_same( 0, $GLOBALS['xf_hook_runs'], 'Run reapplied xfacets_search_query_dsl.' );
	xfacets_same( '{"query":{"match_all":{}},"aggs":{"brands":{"terms":{"field":"post_tax.pa_brand.slug","size":5}}},"sort":[],"size":3}', $response->data['executed_body'], 'The executed body differs from the displayed one ({} or [] changed).' );
	xfacets_same( 'executed', $response->data['outcome'], 'A successful Run was not labeled as executed.' );
	xfacets_same( 'gw-run-0001', $response->data['request_id'], 'The Run request ID was lost.' );
	xfacets_same( 'en', $client->sent[0]['language'], 'Run left the capture language.' );
	xfacets_same( 20.0, $client->sent[0]['seconds'], 'Run was not bounded by its time budget.' );
	xfacets_same( 'private, no-store', $response->headers['Cache-Control'], 'A tool response was cacheable.' );

	$receipt = $response->data['receipt'];
	$record  = XFacets_Query_Debugger::verify( $receipt['payload'], $receipt['proof'] );
	xfacets_same( array( 'experiment', 'cap-1', $response->data['executed_body'] ), array( $record['kind'], $record['parent'], $record['final'] ), 'The executed-experiment receipt does not describe the executed body.' );
	xfacets_same( array( 41, 42 ), $record['result']['ids'], 'The experiment result was not recorded.' );
	xfacets_same( array(), $record['render']['rendered_ids'], 'An experiment claimed rendering evidence.' );
};

$tests['run_refuses_bodies_outside_the_contract_with_actionable_reasons'] = static function (): void {
	xf_reset_state();
	$client     = new XF_Run_Client();
	$controller = new XFacets_Query_Debugger_Controller( $client );
	$cases      = array(
		'{"query":{"match_all":{}},"query":{"term":{"a":1}}}' => 'xfacets_debug_body_duplicate_key',
		'{"query":{"script":{"script":"1"}}}'                  => 'xfacets_debug_body_forbidden',
		'{"index":"products"}'                                => 'xfacets_debug_body_key',
		'{"from":9990,"size":20}'                             => 'xfacets_debug_body_window',
		'[1,2]'                                               => 'xfacets_debug_body_shape',
		'{"query":'                                           => 'xfacets_debug_body_json',
		''                                                    => 'xfacets_debug_body_empty',
		'{"query":{"term":{"_id":"x"}}}'                      => 'xfacets_debug_body_forbidden',
	);
	foreach ( $cases as $text => $code ) {
		$response = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => $text ) );
		xfacets_error( $response, $code, 'Body refusal changed for ' . $text );
		xfacets_true( '' !== $response->get_error_message(), 'A refusal has no readable reason.' );
	}
	$deep = str_repeat( '{"bool":{"must":[', 12 ) . '{"match_all":{}}' . str_repeat( ']}}', 12 );
	xfacets_error( xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"query":' . $deep . '}' ) ), 'xfacets_debug_body_depth', 'An over-deep body was accepted.' );
	xfacets_count( 0, $client->sent, 'A refused body reached the gateway.' );
	xfacets_same( array(), $GLOBALS['xf_state']['transients'], 'A refused body consumed the action budget.' );
};

$tests['a_rejected_or_unsent_run_never_yields_an_executed_receipt'] = static function (): void {
	xf_reset_state();
	$client         = new XF_Run_Client();
	$client->answer = new WP_Error( 'xfacets_gateway_invalid_request', 'The managed gateway rejected the request.', array( 'status' => 400, 'request_id' => 'gw-run-0001' ) );
	$controller     = new XFacets_Query_Debugger_Controller( $client );
	$rejected       = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) );
	xfacets_same( array( 'rejected', null, 'xfacets_gateway_invalid_request', 400 ), array( $rejected->data['outcome'], $rejected->data['receipt'], $rejected->data['error']['code'], $rejected->data['error']['status'] ), 'A rejection was not reported as such.' );

	$client->answer = new WP_Error( 'xfacets_gateway_query_dsl_unavailable', 'x' );
	$unsent         = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) );
	xfacets_same( array( 'not_sent', null, null, null ), array( $unsent->data['outcome'], $unsent->data['receipt'], $unsent->data['executed_body'], $unsent->data['request_id'] ), 'An unsent Run claimed execution.' );
};

$tests['an_oversized_experiment_result_is_summarized_explicitly'] = static function (): void {
	xf_reset_state();
	$client = new XF_Run_Client();
	$hits   = array();
	for ( $i = 1; $i <= 1200; $i++ ) {
		$hits[] = array( '_source' => array( 'post_id' => $i, 'blob' => str_repeat( 'x', 900 ) ) );
	}
	$client->answer = array( 'result' => array( 'took' => 9, 'timed_out' => false, 'hits' => array( 'total' => array( 'value' => 1200, 'relation' => 'eq' ), 'hits' => $hits ), 'aggregations' => array() ) );
	$response       = xf_post( new XFacets_Query_Debugger_Controller( $client ), array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1200}' ) );
	xfacets_true( $response->data['result_truncated'], 'A large result was not marked as summarized.' );
	xfacets_count( XFacets_Query_Debugger_Controller::MAX_SUMMARY_IDS, $response->data['result']['hits']['ids'], 'The summary hit IDs are not bounded.' );
	xfacets_same( 1200, $response->data['result']['hits']['total']['value'], 'The summary lost the total.' );
};

$tests['check_uses_the_executed_experiment_body_when_asked'] = static function (): void {
	xf_reset_state();
	$client     = new XF_Run_Client();
	$controller = new XFacets_Query_Debugger_Controller( $client );
	$run        = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"post_filter":{"term":{"post_tax.pa_color.slug":"experiment-marker"}},"size":2}' ) );
	$client->sent = array();
	$check      = xf_post( $controller, array( 'action' => 'check', 'receipt' => $run->data['receipt'], 'kind' => 'id', 'value' => ' 41 ' ) );

	xfacets_same( 'experiment', $check->data['context'], 'The check did not name the experiment context.' );
	xfacets_same( 'executed_experiment', $check->data['body_source'], 'The check did not use the executed experiment body.' );
	xfacets_true( false !== strpos( json_encode( $client->sent[1]['body'] ), 'experiment-marker' ), 'The eligibility probe did not use the experiment body.' );
	xfacets_same( 41, $check->data['identity']['id'], 'The trimmed exact ID was not resolved.' );
	$missing = xf_post( $controller, array( 'action' => 'check', 'receipt' => xf_capture_receipt(), 'kind' => 'id', 'value' => '999' ) );
	xfacets_same( 'not_found', $missing->data['verdict'], 'A missing product was not explicit.' );
};

$tests['actions_are_rate_limited_per_user_and_serialized'] = static function (): void {
	xf_reset_state();
	$client     = new XF_Run_Client();
	$controller = new XFacets_Query_Debugger_Controller( $client );
	$receipt    = xf_capture_receipt();
	for ( $i = 0; $i < XFacets_Query_Debugger_Controller::ACTIONS_PER_MINUTE; $i++ ) {
		xfacets_true( $controller->handle( new WP_REST_Request( json_encode( array( 'action' => 'run', 'receipt' => $receipt, 'body' => '{"size":1}' ) ), array( 'x-wp-nonce' => 'nonce-ok' ) ) ) instanceof WP_REST_Response, 'An action inside the budget was refused.' );
	}
	$limited = xf_post( $controller, array( 'action' => 'run', 'receipt' => $receipt, 'body' => '{"size":1}' ) );
	xfacets_error( $limited, 'xfacets_debug_rate_limited', 'The seventh action in one minute was allowed.' );
	xfacets_same( 429, $limited->get_error_data()['status'], 'The rate limit was not 429.' );
	xfacets_true( 0 < $limited->get_error_data()['retry_after'], 'The rate limit gave no retry hint.' );
	xfacets_count( XFacets_Query_Debugger_Controller::ACTIONS_PER_MINUTE, $client->sent, 'A rate-limited action reached the gateway.' );

	$GLOBALS['xf_state']['user']       = 9;
	$GLOBALS['xf_state']['transients'] = $GLOBALS['xf_state']['transients'];
	xfacets_true( xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) ) instanceof WP_REST_Response, "One administrator's budget limited another." );

	$GLOBALS['xf_lock_busy'] = true;
	xfacets_error( xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) ), 'xfacets_debug_busy', 'A concurrent counter update was not serialized.' );
	$releases = array_filter( $GLOBALS['wpdb']->statements, static fn( $sql ) => str_starts_with( $sql, 'SELECT RELEASE_LOCK' ) );
	xfacets_count( XFacets_Query_Debugger_Controller::ACTIONS_PER_MINUTE + 2, $releases, 'A counter lock was not released.' );
};

$tests['tool_actions_persist_nothing_but_the_rate_counter'] = static function (): void {
	xf_reset_state();
	$controller = new XFacets_Query_Debugger_Controller( new XF_Run_Client() );
	$run        = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) );
	xf_post( $controller, array( 'action' => 'check', 'receipt' => $run->data['receipt'], 'kind' => 'id', 'value' => '41' ) );
	xfacets_same( array( 'xfacets_debug_rate_1_7' ), array_keys( $GLOBALS['xf_state']['transients'] ), 'A tool action stored something other than its rate counter.' );
	$counter = $GLOBALS['xf_state']['transients']['xfacets_debug_rate_1_7'];
	xfacets_true( array_is_list( $counter ) && 2 === count( $counter ) && array() === array_filter( $counter, static fn( $at ) => ! is_int( $at ) ), 'The rate counter holds more than action times.' );
};

$tests['the_rate_window_slides_and_survives_databases_without_advisory_locks'] = static function (): void {
	xf_reset_state();
	$controller = new XFacets_Query_Debugger_Controller( new XF_Run_Client() );
	// Six actions in the last minute, split across a minute boundary, still fill the window.
	$GLOBALS['xf_state']['transients']['xfacets_debug_rate_1_7'] = array( time() - 50, time() - 40, time() - 30, time() - 20, time() - 10 );
	xfacets_true( xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) ) instanceof WP_REST_Response, 'The sixth action in the window was refused.' );
	$limited = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) );
	xfacets_error( $limited, 'xfacets_debug_rate_limited', 'A seventh action within 60 seconds was allowed.' );
	xfacets_true( $limited->get_error_data()['retry_after'] <= 10, 'The retry hint ignores the oldest action.' );

	xf_reset_state();
	$GLOBALS['xf_lock_null'] = true;
	xfacets_true( xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) ) instanceof WP_REST_Response, 'A database without advisory locks made the tool unusable.' );
	xfacets_count( 1, $GLOBALS['xf_state']['transients']['xfacets_debug_rate_1_7'], 'The action was not counted without a lock.' );
};

$tests['body_size_is_the_encoded_size_and_long_strings_cannot_hide_duplicate_keys'] = static function (): void {
	xf_reset_state();
	$client     = new XF_Run_Client();
	$controller = new XFacets_Query_Debugger_Controller( $client );
	// 120 KiB encoded, but over 256 KiB as edited text once indentation is added.
	$compact = json_encode( array( 'size' => 1, 'query' => array( 'terms' => array( 'post_tax.pa_x.slug' => array_map( static fn( $i ) => str_repeat( 'v', 400 ) . $i, range( 1, 300 ) ) ) ) ) );
	$pretty  = str_replace( ',', ",\n" . str_repeat( ' ', 600 ), $compact );
	xfacets_true( XFacets_Query_Debugger_Body::MAX_BYTES < strlen( $pretty ) && XFacets_Query_Debugger_Body::MAX_BYTES > strlen( $compact ), 'The fixture does not exercise the formatted-size case.' );
	$run    = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => $pretty ) );
	xfacets_true( $run instanceof WP_REST_Response && 'executed' === $run->data['outcome'], 'A formatted body within the encoded limit was refused: ' . ( $run instanceof WP_Error ? $run->get_error_code() : '' ) );

	$big = '{"query":{"term":{"a":"' . str_repeat( 'x', XFacets_Query_Debugger_Body::MAX_BYTES ) . '"}}}';
	xfacets_error( xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => $big ) ), 'xfacets_debug_body_too_large', 'An oversized encoded body was accepted.' );

	$duplicate = '{"query":{"term":{"a":"' . str_repeat( 'x', 40000 ) . '"}},"query":{"match_all":{}}}';
	xfacets_error( xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => $duplicate ) ), 'xfacets_debug_body_duplicate_key', 'A long string hid a duplicate key.' );
};

$tests['a_late_run_reply_never_yields_an_executed_receipt'] = static function (): void {
	xf_reset_state();
	$now            = 1000.0;
	$client         = new XF_Run_Client();
	$client->answer = null;
	$controller     = new XFacets_Query_Debugger_Controller( $client, static function () use ( &$now ) { return $now += 21.0; } );
	$run            = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"size":1}' ) );
	xfacets_same( array( 'failed', null, null, 'xfacets_debug_budget' ), array( $run->data['outcome'], $run->data['receipt'], $run->data['result'], $run->data['error']['code'] ), 'A reply outside the Run budget was presented as executed.' );
	xfacets_same( array( 'gw-run-0001', '{"size":1}' ), array( $run->data['request_id'], $run->data['executed_body'] ), 'The observed transmission was lost.' );
};

$tests['numbers_that_cannot_be_sent_exactly_are_refused_and_others_are_preserved'] = static function (): void {
	xf_reset_state();
	$client     = new XF_Run_Client();
	$controller = new XFacets_Query_Debugger_Controller( $client );
	// Out of range, rounded to the nearest double (also at 17 digits or fewer), underflow, overflow.
	foreach ( array( '9223372036854775809', '-9223372036854775809', '1e400', '-1e400', '1e-400', '-1e-400', '0.10000000000000001', '-0.10000000000000001', '0.12345678901234567891', '1.0000000000000000000000001e5', '4.9e-325' ) as $number ) {
		$refused = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"query":{"term":{"meta.catalog_code.keyword":' . $number . '}},"size":1}' ) );
		xfacets_error( $refused, 'xfacets_debug_body_number', 'An inexact number was accepted: ' . $number );
		xfacets_true( false !== strpos( $refused->get_error_message(), $number ), 'The refusal does not name the number.' );
		xfacets_false( false !== strpos( $refused->get_error_message(), '17' ), 'The refusal blames the digit count.' );
	}
	xfacets_count( 0, $client->sent, 'A refused number reached the gateway.' );

	// Zero in any spelling, ordinary decimals, exponents and the 64-bit integer bounds are sent with their value.
	foreach ( array( '0', '-0', '0.0', '0e7', '1.5', '2.50', '-2', '1e3', '1E-7', '-3.25e+2', '0.1', '1.2345678901234567', '9223372036854775807', '-9223372036854775808' ) as $number ) {
		$client->sent = array();
		unset( $GLOBALS['xf_state']['transients']['xfacets_debug_rate_1_7'] );
		$run          = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => '{"query":{"term":{"price":' . $number . '}},"size":1}' ) );
		xfacets_true( $run instanceof WP_REST_Response && 'executed' === $run->data['outcome'], 'A representable number was refused: ' . $number );
		$sent = json_decode( $run->data['executed_body'] )->query->term->price;
		xfacets_true( $sent == json_decode( $number ), 'The value of ' . $number . ' changed on the way out.' ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 1e3 is sent as the equal float 1000.0.
		xfacets_count( 1, $client->sent, 'A representable number was not sent once: ' . $number );
	}
	xf_reset_state();

	$text = '{"size":3,"from":0,"min_score":0.5,"query":{"range":{"price.current":{"gte":-2,"lte":1.25}}},"post_filter":{"bool":{"must":[{"term":{"code":"9223372036854775809"}},{"term":{"id":9223372036854775807}}]}},"aggs":{"x":{"filter":{"match_all":{}}}},"sort":[]}';
	$run  = xf_post( $controller, array( 'action' => 'run', 'receipt' => xf_capture_receipt(), 'body' => $text ) );
	xfacets_same( $text, $run->data['executed_body'], 'Representable numbers, strings, {} or [] changed on the way out.' );
};

xfacets_run( $tests, 'Query Debugger actions' );

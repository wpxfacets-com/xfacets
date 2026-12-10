<?php
/**
 * The public refinement route carries a Query Debugger receipt only for an enabled administrator,
 * marks that response private, and leaves every other response byte-for-byte as before.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

final class WP_Error {
	private string $code;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code = (string) $code;
		$this->data = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return ''; }
	public function get_error_data() { return $this->data; }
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
	public function set_data( $data ) { $this->data = $data; }
}

function __( $text, $domain = null ) { return $text; }
function add_action( ...$args ) {}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_generate_uuid4() { return '00000000-0000-4000-8000-000000000001'; }
function get_current_user_id() { return 7; }
function wp_get_session_token() { return 'session'; }
function xfacets_get_site_filter_form_id() { return 12; }
function wp_salt( $scheme = 'auth' ) { return 'salt'; }

require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-query-debugger.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-rest-search-controller.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

/** Run one captured listing and return its result. */
function xf_privacy_listing(): XFacets_Cache_Server_Res {
	$req = new XFacets_Cache_Server_Req();
	XFacets_Query_Debugger::begin( $req );
	$res                  = new XFacets_Cache_Server_Res();
	$res->search_engine   = 'wordpress';
	$res->search_language = 'en';
	$res->items           = array( array( 'post_id' => 5 ) );
	XFacets_Query_Debugger::finish( $req, $res, 'filter_mode_wordpress', null );
	return $res;
}

function xf_privacy_with_debugger( WP_REST_Response $response, $result ): WP_REST_Response {
	$method = new ReflectionMethod( XFacets_REST_Search_Controller::class, 'with_debugger' );
	return $method->invoke( XFacets_REST_Search_Controller::instance(), $response, $result );
}

$tests = array();

$tests['an_anonymous_or_disabled_refinement_is_unchanged'] = static function (): void {
	XFacets_Query_Debugger::reset();
	XFacets_Query_Debugger::set_gate( static fn() => false );
	$result   = xf_privacy_listing();
	$response = xf_privacy_with_debugger( new WP_REST_Response( array( 'count' => 1, 'html' => '<li></li>' ) ), $result );

	xfacets_same( array( 'count' => 1, 'html' => '<li></li>' ), $response->data, 'A disabled refinement carried debugger data.' );
	xfacets_same( array(), $response->headers, 'A public refinement became private.' );
	xfacets_same( '', $result->debugger_id, 'A disabled listing was captured.' );
};

$tests['an_enabled_refinement_is_private_and_carries_its_own_receipt'] = static function (): void {
	XFacets_Query_Debugger::reset();
	XFacets_Query_Debugger::set_gate( static fn() => true );
	$result   = xf_privacy_listing();
	$response = xf_privacy_with_debugger( new WP_REST_Response( array( 'count' => 1 ) ), $result );

	xfacets_same( $result->debugger_id, $response->data['debugger']['capture']['id'], 'The refinement carried another capture.' );
	xfacets_same( 'private, no-store', $response->headers['Cache-Control'], 'A debugger response was cacheable.' );
	xfacets_same( 'Cookie', $response->headers['Vary'], 'A debugger response did not vary by cookie.' );
};

$tests['a_refinement_that_failed_on_both_engines_reports_its_failed_capture'] = static function (): void {
	XFacets_Query_Debugger::reset();
	XFacets_Query_Debugger::set_gate( static fn() => true );
	$req = new XFacets_Cache_Server_Req();
	XFacets_Query_Debugger::begin( $req );
	XFacets_Query_Debugger::finish( $req, new WP_Error( 'xfacets_wp_query_failed', 'x' ), 'es_transport_error', new WP_Error( 'xfacets_gateway_transport_failed', 'x' ) );
	$response = xf_privacy_with_debugger( new WP_REST_Response( array( 'code' => 'search_unavailable', 'retry_after' => 30 ), 503 ), null );

	xfacets_same( 'failed', $response->data['debugger']['capture']['execution']['path'], 'A failed refinement was not labeled failed.' );
	xfacets_same( 'xfacets_gateway_transport_failed', $response->data['debugger']['capture']['execution']['error']['code'], 'The managed failure was lost.' );
	xfacets_same( 'search_unavailable', $response->data['code'], 'The public failure body changed.' );
};

xfacets_run( $tests, 'Query Debugger REST privacy' );

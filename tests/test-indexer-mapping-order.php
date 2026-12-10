<?php
/** Pins gateway-owned full-sync preparation in the indexing engine. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

$GLOBALS['xfacets_indexer_options'] = array();

function __( $text, $domain = null ) { return $text; }
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_indexer_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['xfacets_indexer_options'][ $name ] = $value; return true; }
function delete_option( $name ) { unset( $GLOBALS['xfacets_indexer_options'][ $name ] ); return true; }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, (array) $args ); }
function maybe_unserialize( $value ) { return $value; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

final class WP_Error {
	private string $code;
	private string $message;
	public function __construct( $code = '', $message = '' ) { $this->code = (string) $code; $this->message = (string) $message; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

final class XFacets_Test_Indexer_Wpdb {
	public string $options = 'wp_options';
	public function get_col( $query ): array { return array(); }
}
$GLOBALS['wpdb'] = new XFacets_Test_Indexer_Wpdb();

final class XFacets_Test_Indexable {
	public array $direct_calls = array();
	public function generate_mapping() { $this->direct_calls[] = 'generate_mapping'; return array(); }
	public function delete_index() { $this->direct_calls[] = 'delete_index'; return true; }
	public function put_mapping( $mapping ) { $this->direct_calls[] = 'put_mapping'; return true; }
}

$GLOBALS['xfacets_indexer_indexable'] = new XFacets_Test_Indexable();
function xfacets_factory_create_indexable( $type ) { return $GLOBALS['xfacets_indexer_indexable']; }

final class XFacets_Test_Indexer_Transport {
	public int $calls = 0;
	public $result;
	public function __construct( $result ) { $this->result = $result; }
	public function prepare_full_sync( $indexable ) { ++$this->calls; return $this->result; }
}

require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-sync-state.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php';

function xfacets_indexer_prepare( XFacets_Indexer_Controller $controller ) {
	return ( new ReflectionMethod( $controller, 'put_mapping' ) )->invoke( $controller );
}
function xfacets_indexer_reset(): void {
	$GLOBALS['xfacets_indexer_options']  = array();
	$GLOBALS['xfacets_indexer_indexable'] = new XFacets_Test_Indexable();
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['full sync preparation crosses the semantic gateway exactly once'] = static function (): void {
	xfacets_indexer_reset();
	$prepared = array( 'index_mode' => 'language_partitions_v1', 'manifest_revision' => 4, 'gateway_session_id' => str_repeat( 'b', 32 ), 'language_manifest' => array( array( 'language' => 'en', 'eligible_products' => 0 ) ) );
	$transport  = new XFacets_Test_Indexer_Transport( $prepared );
	$controller = new XFacets_Indexer_Controller( null, $transport );
	$controller->set_sync_log( array( 'indexable' => 'product', 'running' => true ), false );

	xfacets_same( $prepared, xfacets_indexer_prepare( $controller ), 'Gateway preparation changed the current language-session result.' );
	xfacets_same(  1, $transport->calls, 'The gateway was not called exactly once.' );
	xfacets_same(  array(), $GLOBALS['xfacets_indexer_indexable']->direct_calls, 'The customer plugin executed a direct mapping operation.' );
};

$tests['gateway preparation failure aborts the session with its reason'] = static function (): void {
	xfacets_indexer_reset();
	$error      = new WP_Error( 'xfacets_gateway_sync_failed', 'The managed sync could not start.' );
	$transport  = new XFacets_Test_Indexer_Transport( $error );
	$controller = new XFacets_Indexer_Controller( null, $transport );
	$controller->set_sync_log( array( 'indexable' => 'product', 'running' => true ), false );
	$result = xfacets_indexer_prepare( $controller );
	$sync   = $controller->get_sync_log();

	xfacets_same(  $error, $result, 'The original gateway error was swallowed.' );
	xfacets_same(  false, $sync['running'], 'A failed preparation left the session running.' );
	xfacets_same(  true, $sync['done'], 'A failed preparation did not close the session.' );
	if ( false === strpos( implode( ' ', $sync['totals']['errors'] ), 'managed sync could not start' ) ) {
		xfacets_fail(  'The gateway reason did not reach the sync log.' );
	}
};

$tests['missing gateway transport fails closed without touching mapping code'] = static function (): void {
	xfacets_indexer_reset();
	$controller = new XFacets_Indexer_Controller();
	$controller->set_sync_log( array( 'indexable' => 'product', 'running' => true ), false );
	$result = xfacets_indexer_prepare( $controller );

	if ( ! $result instanceof WP_Error ) {
		xfacets_fail(  'A missing gateway transport was accepted.' );
	}
	xfacets_same(  'xfacets_gateway_transport_missing', $result->get_error_code(), 'Missing transport returned an unstable error code.' );
	xfacets_same(  array(), $GLOBALS['xfacets_indexer_indexable']->direct_calls, 'The missing gateway fell back to direct mapping code.' );
};

xfacets_run( $tests, 'indexer mapping order tests' );

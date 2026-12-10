<?php
/**
 * Verifies the control-plane subscription/entitlement client and enforces that WordPress.org-
 * prohibited private updater hooks, `Update URI`, and global SSL overrides are absent.
 *
 * Run with: php tests/test-updater-release-contract.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/assertions.php';

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

/* ------------------------------------------------------------- WP stand-ins */

$GLOBALS['xf_options']    = array();
$GLOBALS['xf_transients'] = array();
$GLOBALS['xf_http']       = array();
$GLOBALS['xf_http_calls'] = 0;

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function apply_filters( $hook, $value ) { return $value; }
function __( $text, $domain = null ) { return $text; }
function absint( $value ) { return abs( (int) $value ); }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( (array) $defaults, (array) $args ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_option( $name, $default = false ) { return $GLOBALS['xf_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['xf_options'][ $name ] = $value; return true; }
function get_transient( $name ) { return $GLOBALS['xf_transients'][ $name ] ?? false; }
function set_transient( $name, $value, $ttl = 0 ) { $GLOBALS['xf_transients'][ $name ] = $value; return true; }
function delete_transient( $name ) { unset( $GLOBALS['xf_transients'][ $name ] ); return true; }

function wp_remote_request( $url, $args = array() ) {
	++$GLOBALS['xf_http_calls'];
	$path = (string) parse_url( $url, PHP_URL_PATH );
	foreach ( $GLOBALS['xf_http'] as $suffix => $response ) {
		if ( str_ends_with( $path, $suffix ) ) {
			return $response;
		}
	}

	return new WP_Error( 'http_request_failed', 'No route.' );
}

function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) ? $response['response']['code'] : '';
}

function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) ? $response['body'] : '';
}

require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-control-plane-client.php';

function xf_reset_cp( array $auth = array() ): void {
	$GLOBALS['xf_options']    = array( 'xfacets_settings' => array( 'auth' => $auth ) );
	$GLOBALS['xf_transients'] = array();
	$GLOBALS['xf_http']       = array();
	$GLOBALS['xf_http_calls'] = 0;
}

$tests = array();

$tests['free_install_makes_zero_outbound_http_calls'] = static function (): void {
	xf_reset_cp();

	xfacets_same( false, XFacets_Control_Plane_Client::get_subscription_data(), 'Unconfigured site must return false.' );
	xfacets_same( 0, XFacets_Control_Plane_Client::get_max_indexed_products(), 'Unconfigured site must report 0 quota.' );
	xfacets_same( null, XFacets_Control_Plane_Client::api_authority(), 'Unconfigured site must have null authority.' );
	xfacets_same( 0, $GLOBALS['xf_http_calls'], 'Free site without credentials must never phone home.' );
};

$tests['active_subscription_caches_data_and_persists_quota'] = static function (): void {
	xf_reset_cp(
		array(
			'licence_key'    => 'XFCT-KEY',
			'licence_secret' => 'XFCT-SECRET',
		)
	);
	$GLOBALS['xf_http']['/subscriptions'] = array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode(
			array(
				'active'               => true,
				'max_indexed_products' => 20000,
			)
		),
	);

	$data = XFacets_Control_Plane_Client::get_subscription_data();
	xfacets_true( is_array( $data ) && ! empty( $data['active'] ), 'Active subscription payload was not returned.' );
	xfacets_same( 20000, XFacets_Control_Plane_Client::get_stored_max_indexed_products(), 'Stored quota was not updated.' );
	xfacets_same( 20000, XFacets_Control_Plane_Client::get_max_indexed_products(), 'Max indexed products did not use stored quota.' );
	xfacets_same( 1, $GLOBALS['xf_http_calls'], 'Cached subscription read hit the network twice.' );
};

$tests['zero_quota_is_preserved_for_unlimited_custom_plans'] = static function (): void {
	xf_reset_cp(
		array(
			'licence_key'    => 'XFCT-KEY',
			'licence_secret' => 'XFCT-SECRET',
		)
	);
	$GLOBALS['xf_http']['/subscriptions'] = array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode(
			array(
				'active'               => true,
				'max_indexed_products' => 0,
			)
		),
	);

	XFacets_Control_Plane_Client::get_subscription_data( true );
	xfacets_same( 0, XFacets_Control_Plane_Client::get_stored_max_indexed_products(), 'Explicit zero quota was not stored.' );
};

$tests['wordpress_org_updater_and_ssl_override_prohibitions_hold'] = static function (): void {
	$plugin_root = dirname( __DIR__ );
	$main_file   = (string) file_get_contents( $plugin_root . '/xfacets.php' );
	$client_file = (string) file_get_contents( $plugin_root . '/includes/controllers/class-xfacets-control-plane-client.php' );

	xfacets_false( file_exists( $plugin_root . '/includes/controllers/class-xfacets-plugin-updater.php' ), 'Legacy private updater file must stay removed.' );
	xfacets_not_contains( 'Update URI:', $main_file, 'xfacets.php must not declare Update URI for WordPress.org.' );
	xfacets_not_contains( 'site_transient_update_plugins', $client_file, 'Control-plane client must not hook plugin update transients.' );
	xfacets_not_contains( 'plugins_api', $client_file, 'Control-plane client must not hook plugins_api.' );
	xfacets_not_contains( 'upgrader_pre_download', $client_file, 'Control-plane client must not hook upgrader_pre_download.' );
	xfacets_not_contains( 'https_ssl_verify', $client_file, 'Control-plane client must never disable WordPress SSL verification.' );
	xfacets_contains( "\$args['redirection'] = 0;", $client_file, 'Control-plane signed requests must disable HTTP redirects.' );
	xfacets_contains( 'is_valid_api_base', $client_file, 'Control-plane client must validate the configured API base origin.' );
};

xfacets_run( $tests, 'Control-plane client and WordPress.org updater removal' );

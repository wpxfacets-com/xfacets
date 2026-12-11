<?php
/**
 * Site MCP server gate and bootstrap (XFT-229, AC1): every gate code in its order, canonical
 * adapter provenance and the tested version range, nothing registered while the gate is closed,
 * the server created with the pinned arguments when it is open, and the admin notice.
 *
 * The adapter class is declared mid-run (classes cannot be undeclared), so the cases run in the
 * order a site would meet them: no adapter, then a loaded adapter without canonical provenance,
 * then the canonical plugin.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'XFacets_VERSION', '0.1.23' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
}

$GLOBALS['xf_options']   = array();
$GLOBALS['xf_hooks']     = array();
$GLOBALS['xf_abilities'] = array();
$GLOBALS['xf_category']  = array();
$GLOBALS['xf_multisite'] = false;
$GLOBALS['xf_screen']    = 'xfacets_page_xfacets-settings';
$GLOBALS['xf_caps']      = array( 'manage_options' => true );

function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['xf_hooks'][ $hook ][] = $callback; }
function get_option( $name, $default = false ) { return $GLOBALS['xf_options'][ $name ] ?? $default; }
function is_multisite() { return $GLOBALS['xf_multisite']; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['xf_caps'][ $cap ] ); }
function get_current_screen() { return (object) array( 'id' => $GLOBALS['xf_screen'] ); }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
function xf_has_abilities_api(): void {
	eval( 'final class WP_Ability {}' );
	function wp_register_ability( $name, $args ) { $GLOBALS['xf_abilities'][ $name ] = $args; return new WP_Ability(); }
	function wp_register_ability_category( $slug, $args ) { $GLOBALS['xf_category'][ $slug ] = $args; return true; }
	function wp_has_ability( $name ) { return isset( $GLOBALS['xf_abilities'][ $name ] ); }
}

final class XFacets_Index_Slot_Assignment {
	public static bool $assigned = true;
	public static function current(): ?self { return self::$assigned ? new self() : null; }
}
// The real class lives in this namespace; the readers import it from there.
class_alias( 'XFacets_Index_Slot_Assignment', 'XFacets\\Indexables\\XFacets_Index_Slot_Assignment' );

/** Records the one call the server makes. */
final class XF_Adapter {
	public array $calls = array();
	public function create_server( ...$args ) { $this->calls[] = $args; return true; }
}

final class XFacets_MCP_Local_Tools {
	public static function definitions(): array {
		return array( 'xfacets/a' => array( 'label' => 'A' ), 'xfacets/b' => array( 'label' => 'B' ) );
	}
}

require_once dirname( __DIR__ ) . '/includes/mcp/class-xfacets-mcp-settings.php';
require_once dirname( __DIR__ ) . '/includes/mcp/class-xfacets-mcp-gate.php';
require_once dirname( __DIR__ ) . '/includes/mcp/class-xfacets-mcp-server.php';
require_once __DIR__ . '/lib/assertions.php';

function xf_enable( bool $enabled = true ): void {
	$GLOBALS['xf_options']['xfacets_mcp_settings'] = array( 'enabled' => $enabled );
}

/** Fire one registered hook the way WordPress would. */
function xf_fire( string $hook, ...$args ): void {
	foreach ( $GLOBALS['xf_hooks'][ $hook ] ?? array() as $callback ) {
		call_user_func_array( $callback, $args );
	}
}

function xf_notice(): string {
	ob_start();
	xf_fire( 'admin_notices' );

	return (string) ob_get_clean();
}

/** Registration of one request: categories, abilities and the server. */
function xf_bootstrap(): XF_Adapter {
	$GLOBALS['xf_abilities'] = array();
	$GLOBALS['xf_category']  = array();
	$adapter                 = new XF_Adapter();
	if ( function_exists( 'wp_register_ability' ) ) {
		xf_fire( 'wp_abilities_api_categories_init' );
		xf_fire( 'wp_abilities_api_init' );
	}
	xf_fire( 'mcp_adapter_init', $adapter );

	return $adapter;
}

XFacets_MCP_Server::init();

$tests = array();

$tests['the_server_hooks_are_cheap_and_registered_once'] = static function (): void {
	xfacets_same( array( 'wp_abilities_api_categories_init', 'wp_abilities_api_init', 'mcp_adapter_init', 'admin_notices' ), array_keys( $GLOBALS['xf_hooks'] ), 'The server hooks changed.' );
};

$tests['setting_and_multisite_come_first_and_free_sites_are_not_blocked'] = static function (): void {
	xfacets_same( 'disabled', XFacets_MCP_Gate::evaluate(), 'The default is not disabled.' );
	xfacets_same( '', xf_notice(), 'A notice was shown while agent access is off.' );
	xf_enable( false );
	xfacets_same( 'disabled', XFacets_MCP_Gate::evaluate(), 'A stored false enabled the gate.' );
	$GLOBALS['xf_options']['xfacets_mcp_settings'] = array( 'enabled' => '1' );
	xfacets_same( 'disabled', XFacets_MCP_Gate::evaluate(), 'A non-boolean stored value enabled the gate.' );
	xf_enable();
	$GLOBALS['xf_multisite'] = true;
	xfacets_same( 'multisite', XFacets_MCP_Gate::evaluate(), 'Multisite is not refused.' );
	$GLOBALS['xf_multisite'] = false;
	XFacets_Index_Slot_Assignment::$assigned = false;
	xfacets_same( 'abilities_missing', XFacets_MCP_Gate::evaluate(), 'A Free site without a managed assignment must not be blocked behind a plan gate.' );
	XFacets_Index_Slot_Assignment::$assigned = true;
	xfacets_same( 'abilities_missing', XFacets_MCP_Gate::evaluate(), 'A WordPress without the Abilities API is not refused.' );
	xfacets_same( array(), xf_bootstrap()->calls, 'A server was created while the gate is closed.' );
};

$tests['no_adapter_registers_nothing'] = static function (): void {
	xf_enable();
	xf_has_abilities_api();
	xfacets_same( 'adapter_missing', XFacets_MCP_Gate::evaluate(), 'A missing adapter is not refused.' );
	$adapter = xf_bootstrap();
	xfacets_same( array( array(), array(), array() ), array( $GLOBALS['xf_category'], $GLOBALS['xf_abilities'], $adapter->calls ), 'Something was registered without the adapter.' );
	xfacets_contains( 'MCP Adapter plugin', xf_notice(), 'The xFacets screen does not name the missing adapter.' );
	$GLOBALS['xf_screen'] = 'dashboard';
	xfacets_same( '', xf_notice(), 'The notice is shown outside xFacets screens.' );
	$GLOBALS['xf_screen'] = 'toplevel_page_xfacets';
	$GLOBALS['xf_caps']   = array();
	xfacets_same( '', xf_notice(), 'The notice is shown to a user who cannot change the setting.' );
	$GLOBALS['xf_caps'] = array( 'manage_options' => true );
};

$tests['adapter_provenance_and_version_range'] = static function (): void {
	$canonical = '/var/www/wp-content/plugins/mcp-adapter/';
	$inside    = '/var/www/wp-content/plugins/mcp-adapter/includes/Core';
	$cases     = array(
		// WooCommerce's bundled 0.1.0 has no DIR constant and no canonical plugin.
		array( '0.1.0', null, null, 'adapter_bundled_only' ),
		// A bundled 0.7 copy defines its own constants but does not live under WP_MCP_DIR.
		array( '0.7.1', '/var/www/wp-content/plugins/woocommerce/vendor/wordpress/mcp-adapter/includes/Core', $canonical, 'adapter_bundled_only' ),
		array( '0.7.1', $inside, null, 'adapter_bundled_only' ),
		array( '0.7.0', $inside, $canonical, 'adapter_version_unsupported' ),
		array( '0.7.1', $inside, $canonical, 'ok' ),
		array( '0.7.9', $inside, $canonical, 'ok' ),
		array( '0.8.0', $inside, $canonical, 'adapter_version_unsupported' ),
		array( '1.0.0', $inside, $canonical, 'adapter_version_unsupported' ),
		array( null, $inside, $canonical, 'adapter_version_unsupported' ),
		array( '0.7.1', 'C:\\wp\\plugins\\mcp-adapter\\includes\\Core', 'C:/wp/plugins/mcp-adapter/', 'ok' ),
	);
	foreach ( $cases as $case ) {
		xfacets_same( $case[3], XFacets_MCP_Gate::adapter_state( $case[0], $case[1], $case[2] ), 'Adapter ' . json_encode( $case ) . ' gets the wrong verdict.' );
	}
};

$tests['a_loaded_adapter_without_the_canonical_plugin_is_refused'] = static function (): void {
	xf_enable();
	eval( 'namespace WP\MCP\Core; final class McpAdapter { const VERSION = "0.7.1"; const DIR = "/var/www/wp-content/plugins/mcp-adapter/includes/Core"; }' );
	xfacets_same( 'adapter_bundled_only', XFacets_MCP_Gate::evaluate(), 'An adapter without WP_MCP_DIR was accepted.' );
	xfacets_same( array( array(), array() ), array( $GLOBALS['xf_abilities'], xf_bootstrap()->calls ), 'A bundled adapter got the server.' );
	xfacets_contains( 'bundled inside another plugin', xf_notice(), 'The notice does not explain a bundled copy.' );
};

$tests['the_canonical_adapter_opens_the_gate_and_gets_one_pinned_server'] = static function (): void {
	xf_enable();
	define( 'WP_MCP_DIR', '/var/www/wp-content/plugins/mcp-adapter/' );
	xfacets_same( array( 'ok', true ), array( XFacets_MCP_Gate::evaluate(), XFacets_MCP_Gate::is_open() ), 'The canonical adapter does not open the gate.' );
	$adapter = xf_bootstrap();
	xfacets_same( array( 'xfacets' ), array_keys( $GLOBALS['xf_category'] ), 'The ability category is missing.' );
	xfacets_same( array( 'xfacets/a', 'xfacets/b' ), array_keys( $GLOBALS['xf_abilities'] ), 'The local abilities are not registered.' );
	xfacets_same( array( 'xfacets/a', 'xfacets/b' ), XFacets_MCP_Server::tool_names(), 'tool_names() is not the registered set.' );
	xfacets_count( 1, $adapter->calls, 'Not exactly one server was created.' );
	$args = $adapter->calls[0];
	xfacets_same(
		array( 'xfacets', 'mcp', 'xfacets', '0.1.23', array( 'WP\\MCP\\Transport\\HttpTransport' ), 'WP\\MCP\\Infrastructure\\ErrorHandling\\NullMcpErrorHandler', 'WP\\MCP\\Infrastructure\\Observability\\NullMcpObservabilityHandler', array( 'xfacets/a', 'xfacets/b' ), array(), array(), array( 'XFacets_MCP_Access', 'transport_permission' ) ),
		array( $args[0], $args[1], $args[2], $args[5], $args[6], $args[7], $args[8], $args[9], $args[10], $args[11], $args[12] ),
		'The server is not created with the pinned arguments.'
	);
	xfacets_same( '', xf_notice(), 'A notice is shown while agent access runs.' );

	// An ability that failed to register is not offered to the server.
	unset( $GLOBALS['xf_abilities']['xfacets/b'] );
	xfacets_same( array( 'xfacets/a' ), XFacets_MCP_Server::tool_names(), 'An unregistered ability is listed as a tool.' );

	// Switching the setting off closes everything again on the next request.
	xf_enable( false );
	xfacets_same( array( array(), array() ), array( $GLOBALS['xf_abilities'] = array(), xf_bootstrap()->calls ), 'The server survived the setting being turned off.' );
	xfacets_same( array(), $GLOBALS['xf_abilities'], 'Abilities survived the setting being turned off.' );
};

$tests['every_code_has_a_fixed_sentence'] = static function (): void {
	foreach ( array( 'ok', 'disabled', 'multisite', 'abilities_missing', 'adapter_missing', 'adapter_bundled_only', 'adapter_version_unsupported' ) as $code ) {
		xfacets_true( '' !== XFacets_MCP_Gate::message( $code ), $code . ' has no sentence.' );
	}
};

xfacets_run( $tests, 'site MCP gate' );

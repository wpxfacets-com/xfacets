<?php
/** Actual bootstrap registers its local-off hook even when WooCommerce is absent. */
require __DIR__ . '/test-gateway-client.php';

define( 'XFacets_PLUGIN_FILE', dirname( __DIR__ ) . '/xfacets.php' );
function get_file_data( $path, $headers ): array { return array( 'Version' => 'synthetic' ); }
function plugin_basename( $path ): string { return basename( $path ); }
function add_action( $hook, $callback, ...$args ): void { $GLOBALS['ai_bootstrap_hooks'][ $hook ][] = $callback; }
function add_filter( $hook, $callback, ...$args ): void { $GLOBALS['ai_bootstrap_filters'][ $hook ][] = $callback; }
function register_deactivation_hook( $file, $callback ): void { $GLOBALS['ai_bootstrap_deactivation'][] = $callback; }
function esc_html__( $message, $domain = '' ): string { return $message; }
function wp_die( $message ): void { throw new RuntimeException( $message ); }

require_once dirname( __DIR__ ) . '/includes/class-xfacets-main.php';

$tests = array();
$tests['missing_woocommerce_still_has_one_independent_deactivation_stop'] = static function (): void {
	$GLOBALS['ai_bootstrap_hooks'] = array();
	$GLOBALS['ai_bootstrap_deactivation'] = array();
	new XFacets();
	xfacets_count( 1, $GLOBALS['ai_bootstrap_deactivation'], 'Local-off hook was not registered before dependency bootstrap.' );
	( $GLOBALS['ai_bootstrap_hooks']['plugins_loaded'][0] )();
	xfacets_false( class_exists( 'XFacets_AI_Search_Lifecycle', false ), 'Missing WooCommerce bootstrapped optional runtime code.' );
	xfacets_false( class_exists( 'XFacets_Index_Slot_API_Client', false ), 'Missing WooCommerce created a remote API client.' );
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options']['xfacets_ai_search_settings'] = array(
		'schema_version' => 1,
		'operation' => '11111111-2222-4333-8444-555555555555',
		'enabled' => true,
		'pending' => false,
		'attempt' => 0,
		'context' => array( 'authority' => str_repeat( 'a', 64 ), 'identity_hash' => str_repeat( 'b', 64 ), 'site_url' => 'https://synthetic.example/', 'cache_server_id' => 516, 'slot' => 1 ),
	);
	( $GLOBALS['ai_bootstrap_deactivation'][0] )();
	$row = XFacets_Index_Slot_Datastore::instance()->read( XFacets_AI_Search_Settings::OPTION );
	$state = XFacets_AI_Search_Settings::decode( $row['value'] );
	xfacets_false( $state['enabled'], 'Dependency failure retained a local enable.' );
	xfacets_true( $state['pending'], 'Dependency failure discarded durable remote withdrawal.' );
	xfacets_false( class_exists( 'XFacets_Index_Slot_API_Client', false ), 'Dependency-free deactivation loaded a network client.' );
};

xfacets_run( $tests, 'dependency-independent consent deactivation' );

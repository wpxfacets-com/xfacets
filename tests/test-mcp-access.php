<?php
/**
 * Site MCP server access (XFT-229, AC3): the transport and ability permission callbacks, the
 * read-only agent role and the administrator grant from the v6 migration (idempotent, nothing
 * else granted), and uninstall removing the role, the capability, the option and the cache.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'XFacets_ABSPATH', dirname( __DIR__ ) . '/' );
define( 'WP_UNINSTALL_PLUGIN', 'xfacets/xfacets.php' );

final class WP_REST_Request {}

final class XF_Role {
	public function __construct( public array $capabilities = array() ) {}
	public function has_cap( $cap ): bool { return ! empty( $this->capabilities[ $cap ] ); }
	public function add_cap( $cap, $grant = true ): void { $GLOBALS['xf_role_writes'][] = 'add:' . $cap; $this->capabilities[ $cap ] = $grant; }
	public function remove_cap( $cap ): void { $GLOBALS['xf_role_writes'][] = 'remove:' . $cap; unset( $this->capabilities[ $cap ] ); }
}

/** Uninstall's other work, recorded so the test can tell it apart from the MCP cleanup. */
final class XF_WPDB {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	// This MCP-only fixture has no AI record; the new removal guard reads absence under a lock.
	public function prepare( $sql, ...$args ) { return $sql; }
	public function get_results( $sql, $mode ) { return array(); }
	public function get_var( $sql ) { return '1'; }
	public array $queries = array();
	public function query( $sql ) { $this->queries[] = $sql; return true; }
}

$GLOBALS['xf_roles']       = array();
$GLOBALS['xf_role_writes'] = array();
$GLOBALS['xf_deleted']     = array();
$GLOBALS['xf_user_caps']   = array();
$GLOBALS['xf_gate']        = 'ok';

function __( $text, $domain = null ) { return $text; }
function get_role( $name ) { return $GLOBALS['xf_roles'][ $name ] ?? null; }
function add_role( $name, $label, $caps ) { $GLOBALS['xf_role_writes'][] = 'add_role:' . $name . ':' . $label; return $GLOBALS['xf_roles'][ $name ] = new XF_Role( $caps ); }
function remove_role( $name ) { $GLOBALS['xf_role_writes'][] = 'remove_role:' . $name; unset( $GLOBALS['xf_roles'][ $name ] ); }
function wp_roles() { return (object) array( 'roles' => array_map( static fn( $role ) => array( 'capabilities' => $role->capabilities ), $GLOBALS['xf_roles'] ) ); }
function current_user_can( $cap ) { return ! empty( $GLOBALS['xf_user_caps'][ $cap ] ); }
function is_multisite() { return false; }
function delete_option( $name ) { $GLOBALS['xf_deleted'][] = 'option:' . $name; return true; }
function delete_transient( $name ) { $GLOBALS['xf_deleted'][] = 'transient:' . $name; return true; }

final class XFacets_MCP_Gate {
	public static function is_open(): bool { return 'ok' === $GLOBALS['xf_gate']; }
}

require_once dirname( __DIR__ ) . '/includes/mcp/class-xfacets-mcp-access.php';
require_once dirname( __DIR__ ) . '/includes/class-xfacets-install.php';
require_once __DIR__ . '/lib/assertions.php';

function xf_site_roles(): void {
	$GLOBALS['xf_roles'] = array(
		'administrator' => new XF_Role( array( 'read' => true, 'manage_options' => true ) ),
		'editor'        => new XF_Role( array( 'read' => true, 'edit_posts' => true ) ),
		'subscriber'    => new XF_Role( array( 'read' => true ) ),
	);
	$GLOBALS['xf_role_writes'] = array();
}

$tests = array();

$tests['both_callbacks_require_the_capability_and_the_transport_also_the_gate'] = static function (): void {
	$request = new WP_REST_Request();
	foreach ( array( array( array(), 'ok', false, false ), array( array( 'read' => true ), 'ok', false, false ), array( array( 'manage_options' => true ), 'ok', false, false ), array( array( 'xfacets_read_site_config' => true ), 'ok', true, true ), array( array( 'xfacets_read_site_config' => true ), 'disabled', false, true ) ) as $case ) {
		$GLOBALS['xf_user_caps'] = $case[0];
		$GLOBALS['xf_gate']      = $case[1];
		xfacets_same(
			array( $case[2], $case[3] ),
			array( XFacets_MCP_Access::transport_permission( $request ), XFacets_MCP_Access::ability_permission() ),
			'Caps ' . json_encode( $case[0] ) . ' with gate ' . $case[1] . ' got the wrong verdict.'
		);
	}
};

$tests['the_v6_migration_creates_a_read_only_role_and_grants_administrators_only'] = static function (): void {
	xf_site_roles();
	xfacets_same( true, XFacets_Install::upgrade_to_6(), 'The migration did not succeed.' );
	xfacets_same( array( 'read' => true, 'xfacets_read_site_config' => true ), $GLOBALS['xf_roles']['xfacets_agent']->capabilities, 'The agent role has other capabilities.' );
	xfacets_same( array( 'read' => true, 'manage_options' => true, 'xfacets_read_site_config' => true ), $GLOBALS['xf_roles']['administrator']->capabilities, 'Administrators gained more or less than the capability.' );
	xfacets_same( array( array( 'read' => true, 'edit_posts' => true ), array( 'read' => true ) ), array( $GLOBALS['xf_roles']['editor']->capabilities, $GLOBALS['xf_roles']['subscriber']->capabilities ), 'Another role was changed.' );
	xfacets_same( array( 'add_role:xfacets_agent:xFacets agent (read-only)', 'add:xfacets_read_site_config' ), $GLOBALS['xf_role_writes'], 'The migration made unexpected role writes.' );

	// Idempotent: a second run writes nothing; a role stripped by hand gets its capability back.
	$GLOBALS['xf_role_writes'] = array();
	XFacets_Install::upgrade_to_6();
	xfacets_same( array(), $GLOBALS['xf_role_writes'], 'A repeated migration wrote again.' );
	$GLOBALS['xf_roles']['xfacets_agent']->remove_cap( 'xfacets_read_site_config' );
	XFacets_Install::upgrade_to_6();
	xfacets_true( $GLOBALS['xf_roles']['xfacets_agent']->has_cap( 'xfacets_read_site_config' ), 'A repeated migration did not restore the agent capability.' );
	xfacets_same( 6, XFacets_Install::DB_VERSION, 'The schema version was not bumped for the role.' );
};

$tests['uninstall_removes_the_role_the_capability_the_option_and_the_cache'] = static function (): void {
	xf_site_roles();
	XFacets_MCP_Access::install_roles();
	$GLOBALS['xf_roles']['shop_manager'] = new XF_Role( array( 'read' => true, 'xfacets_read_site_config' => true ) );
	$GLOBALS['wpdb']       = new XF_WPDB();
	$GLOBALS['xf_deleted'] = array();
	require dirname( __DIR__ ) . '/uninstall.php';
	xfacets_false( isset( $GLOBALS['xf_roles']['xfacets_agent'] ), 'The agent role survived uninstall.' );
	foreach ( $GLOBALS['xf_roles'] as $name => $role ) {
		xfacets_false( $role->has_cap( 'xfacets_read_site_config' ), $name . ' kept the capability.' );
	}
	xfacets_same( array( 'manage_options' => true, 'read' => true ), array( 'manage_options' => $GLOBALS['xf_roles']['administrator']->has_cap( 'manage_options' ), 'read' => $GLOBALS['xf_roles']['administrator']->has_cap( 'read' ) ), 'Uninstall removed an unrelated capability.' );
	xfacets_same( array( 'option:xfacets_mcp_settings', 'transient:xfacets_mcp_status_v1' ), array_values( array_intersect( $GLOBALS['xf_deleted'], array( 'option:xfacets_mcp_settings', 'transient:xfacets_mcp_status_v1' ) ) ), 'The MCP option or cache survived uninstall.' );
	xfacets_count( 5, $GLOBALS['wpdb']->queries, 'Uninstall dropped another set of tables.' );
};

xfacets_run( $tests, 'site MCP access' );

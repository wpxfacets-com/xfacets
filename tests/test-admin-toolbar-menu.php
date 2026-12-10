<?php
/**
 * XFT-199 toolbar contracts: the WPXFacets menu, its ordered shortcuts and their canonical
 * destinations, the capability gate, escaping, one registration, no connection-state read or
 * remote call, and loading outside wp-admin.
 *
 * WordPress is stubbed; nothing here touches a database, an option store or a remote service.
 * That the toolbar hides the menu when it is not showing is WordPress' own `admin_bar_menu`
 * behavior and is checked against a real runtime, not here.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

/** Mirrors the core toolbar: nodes are keyed by ID, so adding an ID again updates that node. */
final class WP_Admin_Bar {
	public array $nodes = array();

	public function add_node( array $args ): void {
		$this->nodes[ $args['id'] ] = array_merge( $this->nodes[ $args['id'] ] ?? array(), $args );
	}
}

function xf_bar_reset(): void {
	$GLOBALS['xf_bar_actions']      = array();
	$GLOBALS['xf_bar_capabilities'] = array();
	$GLOBALS['xf_bar_can']          = true;
	$GLOBALS['xf_bar_side_effects'] = array();
	$GLOBALS['xf_bar_translations'] = array();
}
xf_bar_reset();

/** Records a call that the toolbar must never make while it is built. */
function xf_bar_side_effect( string $name ) {
	$GLOBALS['xf_bar_side_effects'][] = $name;
	return false;
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ): void {
	$GLOBALS['xf_bar_actions'][] = array( $hook, $callback, $priority );
}
function current_user_can( $capability ): bool {
	$GLOBALS['xf_bar_capabilities'][] = $capability;
	return 'manage_options' === $capability && $GLOBALS['xf_bar_can'];
}
function admin_url( $path = '' ): string { return 'https://shop.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function esc_html__( $text, $domain = 'default' ): string {
	$GLOBALS['xf_bar_domains'][] = $domain;
	return htmlspecialchars( $GLOBALS['xf_bar_translations'][ $text ] ?? $text, ENT_QUOTES );
}
function get_option( $name, $default = false ) { return xf_bar_side_effect( 'get_option' ); }
function update_option( ...$args ) { return xf_bar_side_effect( 'update_option' ); }
function delete_option( ...$args ) { return xf_bar_side_effect( 'delete_option' ); }
function get_transient( ...$args ) { return xf_bar_side_effect( 'get_transient' ); }
function set_transient( ...$args ) { return xf_bar_side_effect( 'set_transient' ); }
function wp_remote_request( ...$args ) { return xf_bar_side_effect( 'wp_remote_request' ); }
function wp_remote_get( ...$args ) { return xf_bar_side_effect( 'wp_remote_get' ); }
function wp_remote_post( ...$args ) { return xf_bar_side_effect( 'wp_remote_post' ); }
function wp_safe_remote_request( ...$args ) { return xf_bar_side_effect( 'wp_safe_remote_request' ); }
function wp_safe_remote_get( ...$args ) { return xf_bar_side_effect( 'wp_safe_remote_get' ); }
function wp_safe_remote_post( ...$args ) { return xf_bar_side_effect( 'wp_safe_remote_post' ); }
function xfacets() { return xf_bar_side_effect( 'xfacets' ); }

require_once __DIR__ . '/lib/assertions.php';

// Only these two files: the toolbar must work without the admin page handlers `XFacets_Admin` loads.
$root = dirname( __DIR__ );
require_once $root . '/includes/admin/class-xfacets-admin-navigation.php';
require_once $root . '/includes/admin/class-xfacets-admin-bar.php';

function xf_bar_build(): WP_Admin_Bar {
	$bar = new WP_Admin_Bar();
	XFacets_Admin_Bar::add_menu( $bar );
	return $bar;
}

/** The expected menu: parent first, then the shortcuts in order. */
function xf_bar_expected(): array {
	$admin = 'https://shop.test/wp-admin/admin.php?page=';
	return array(
		'xfacets'                => array( null, 'WPXFacets', $admin . 'xfacets-filter-forms' ),
		'xfacets-filter-forms'   => array( 'xfacets', 'Filters', $admin . 'xfacets-filter-forms' ),
		'xfacets-popular-facets' => array( 'xfacets', 'Popular Facets', $admin . 'xfacets-filter-forms&tab=popular-facets' ),
		'xfacets-elastic-server' => array( 'xfacets', 'Elastic Server', $admin . 'xfacets-elastic-server' ),
		'xfacets-sync'           => array( 'xfacets', 'Sync', $admin . 'xfacets-sync' ),
		'xfacets-settings'       => array( 'xfacets', 'Settings', $admin . 'xfacets-settings' ),
	);
}

function xf_bar_shape( WP_Admin_Bar $bar ): array {
	$shape = array();
	foreach ( $bar->nodes as $id => $node ) {
		$shape[ $id ] = array( $node['parent'] ?? null, $node['title'], $node['href'] );
	}
	return $shape;
}

$tests = array();

$tests['an_administrator_gets_the_menu_with_its_shortcuts_in_order'] = static function (): void {
	xf_bar_reset();
	$GLOBALS['xf_bar_domains'] = array();
	xfacets_same( xf_bar_expected(), xf_bar_shape( xf_bar_build() ), 'The toolbar menu, its order or a destination changed.' );
	xfacets_same( array( 'xfacets' ), array_values( array_unique( $GLOBALS['xf_bar_domains'] ) ), 'A label left the xfacets text domain.' );
};

$tests['the_destinations_are_the_shared_navigation_urls'] = static function (): void {
	xf_bar_reset();
	$urls  = XFacets_Admin_Navigation::get_urls();
	$nodes = xf_bar_build()->nodes;
	xfacets_same(
		array( $urls['filter_forms'], $urls['filter_forms'], $urls['popular_facets'], $urls['elastic_server'], $urls['sync'], $urls['settings'] ),
		array_values( array_column( $nodes, 'href' ) ),
		'A shortcut no longer opens the canonical navigation URL.'
	);
};

$tests['users_without_the_capability_get_no_node'] = static function (): void {
	xf_bar_reset();
	$GLOBALS['xf_bar_can'] = false;
	xfacets_same( array(), xf_bar_build()->nodes, 'An unauthorized user received a shortcut.' );
	xfacets_same( array( 'manage_options' ), $GLOBALS['xf_bar_capabilities'], 'The menu is not gated by the capability of the screens it links to.' );
};

$tests['labels_are_escaped_for_html'] = static function (): void {
	xf_bar_reset();
	$GLOBALS['xf_bar_translations'] = array(
		'WPXFacets' => '<img src=x onerror=alert(1)>',
		'Sync'      => 'Sync & "index"',
	);
	$nodes = xf_bar_build()->nodes;
	xfacets_same( '&lt;img src=x onerror=alert(1)&gt;', $nodes['xfacets']['title'], 'The menu title is not escaped.' );
	xfacets_same( 'Sync &amp; &quot;index&quot;', $nodes['xfacets-sync']['title'], 'A shortcut title is not escaped.' );
};

$tests['building_the_menu_reads_no_state_and_calls_no_remote_service'] = static function (): void {
	xf_bar_reset();
	xf_bar_build();
	xfacets_same( array(), $GLOBALS['xf_bar_side_effects'], 'Building the toolbar read connection state, wrote settings or made a request.' );
};

$tests['the_menu_is_registered_once_and_never_duplicated'] = static function (): void {
	xf_bar_reset();
	XFacets_Admin_Bar::init();
	xfacets_same(
		array( array( 'admin_bar_menu', array( XFacets_Admin_Bar::class, 'add_menu' ), 100 ) ),
		$GLOBALS['xf_bar_actions'],
		'init() must register exactly the toolbar hook.'
	);

	$bar = new WP_Admin_Bar();
	XFacets_Admin_Bar::add_menu( $bar );
	XFacets_Admin_Bar::add_menu( $bar );
	xfacets_same( xf_bar_expected(), xf_bar_shape( $bar ), 'A second toolbar pass added or changed a node.' );
};

$tests['loading_the_component_registers_nothing_by_itself'] = static function (): void {
	$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-bar.php' );
	$tokens = token_get_all( $source );
	$depth  = 0;
	foreach ( $tokens as $token ) {
		if ( '{' === $token || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			++$depth;
		} elseif ( '}' === $token ) {
			--$depth;
		} elseif ( 0 === $depth && is_array( $token ) && T_STRING === $token[0] && in_array( $token[1], array( 'add_action', 'add_filter', 'init' ), true ) ) {
			xfacets_fail( 'The toolbar file calls ' . $token[1] . ' at file scope; registration belongs to the bootstrap.' );
		}
	}
	xfacets_same( 0, $depth, 'The toolbar file could not be scanned.' );
};

$tests['the_bootstrap_loads_and_registers_the_toolbar_on_every_request'] = static function (): void {
	$main = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-xfacets-main.php' );

	xfacets_true(
		1 === preg_match( '/private function init\(\) \{[^}]*XFacets_Admin_Bar::init\(\);[^}]*\}/', $main ),
		'XFacets::init() does not register the toolbar menu.'
	);

	// Inside includes(), both files must be included outside any conditional block, otherwise
	// the toolbar is missing on the front-end (is_admin() false) or wherever the condition fails.
	$start = strpos( $main, 'public function includes()' );
	xfacets_true( false !== $start, 'XFacets::includes() was not found.' );
	$body  = substr( $main, (int) strpos( $main, '{', (int) $start ) + 1 );
	$depth = 0;
	$found = array();
	foreach ( preg_split( '/\R/', $body ) as $line ) {
		foreach ( array( 'class-xfacets-admin-navigation.php', 'class-xfacets-admin-bar.php' ) as $file ) {
			if ( str_contains( $line, "include_once XFacets_ABSPATH . 'includes/admin/" . $file . "'" ) ) {
				$found[ $file ] = $depth;
			}
		}
		$depth += substr_count( $line, '{' ) - substr_count( $line, '}' );
		if ( $depth < 0 ) {
			break;
		}
	}
	xfacets_same(
		array( 'class-xfacets-admin-navigation.php' => 0, 'class-xfacets-admin-bar.php' => 0 ),
		$found,
		'The toolbar files are not included unconditionally by XFacets::includes().'
	);
};

xfacets_run( $tests, 'admin toolbar menu tests' );

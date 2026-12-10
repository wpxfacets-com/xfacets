<?php
/**
 * The filter drawer must register a script file that the distributed package actually contains.
 *
 * The release packager (`ops/build-xfacets.sh`) deletes every non-minified JavaScript file outside
 * `assets/wp-blocks/build/`, so an installed plugin ships `assets/js/filter-drawer.min.js` only.
 * Sites commonly run with SCRIPT_DEBUG enabled on staging; if the drawer followed SCRIPT_DEBUG to
 * the unminified name, its script would 404 there and the drawer would never open.
 *
 * SCRIPT_DEBUG is a constant, so each mode runs `enqueue_scripts()` in its own child process
 * against a plugin root laid out like the package. The registered URL is mapped back to that root
 * and the file must exist; the cache version must stay the plugin release version.
 *
 * Set XFACETS_PACKAGE_ROOT to an unpacked local package candidate to run the same check against
 * its own controller and assets instead of the synthetic fixture.
 */

declare(strict_types=1);

const XFACETS_DRAWER_TEST_URL = 'https://shop.example/wp-content/plugins/xfacets';
const XFACETS_DRAWER_TEST_VERSION = '0.0.0-test';

if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
	xfacets_drawer_child( '1' === $argv[2], $argv[3], $argv[4] );
	exit( 0 );
}

require_once __DIR__ . '/lib/assertions.php';

/**
 * Child process: run the real `enqueue_scripts()` with the given SCRIPT_DEBUG and print what it
 * registered as JSON.
 *
 * @param bool   $script_debug    Value for the SCRIPT_DEBUG constant.
 * @param string $controller_root Plugin root the controller is loaded from.
 * @param string $asset_root      Plugin root `xfacets()->plugin_path()` reports.
 */
function xfacets_drawer_child( bool $script_debug, string $controller_root, string $asset_root ): void {
	define( 'ABSPATH', '/' );
	define( 'SCRIPT_DEBUG', $script_debug );
	define( 'XFacets_VERSION', XFACETS_DRAWER_TEST_VERSION );

	$GLOBALS['xfacets_drawer_test'] = array(
		'path'    => $asset_root,
		'scripts' => array(),
	);

	// Declared here, not at file scope, so the parent process never sees these WordPress stubs.
	function add_action() {}

	function wp_register_style() {}

	function wp_register_script( $handle, $src, $deps = array(), $ver = false, $in_footer = false ) {
		$GLOBALS['xfacets_drawer_test']['scripts'][ $handle ] = compact( 'src', 'deps', 'ver', 'in_footer' );
	}

	function xfacets() {
		return new class() {
			public function plugin_path() {
				return $GLOBALS['xfacets_drawer_test']['path'];
			}

			public function plugin_url() {
				return XFACETS_DRAWER_TEST_URL;
			}
		};
	}

	require_once $controller_root . '/includes/controllers/class-xfacets-search-page-controller.php';

	XFacets_Search_Page_Controller::instance()->enqueue_scripts();

	echo json_encode( $GLOBALS['xfacets_drawer_test']['scripts'], JSON_THROW_ON_ERROR );
}

/**
 * Run the child for one SCRIPT_DEBUG mode and return the registered scripts.
 *
 * @return array<string, array{src:string,deps:array,ver:mixed,in_footer:bool}>
 */
function xfacets_drawer_registered( bool $script_debug, string $controller_root, string $asset_root ): array {
	$command = array( PHP_BINARY, __FILE__, '--child', $script_debug ? '1' : '0', $controller_root, $asset_root );
	$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );

	if ( ! is_resource( $process ) ) {
		xfacets_fail( 'Could not start the enqueue child process.' );
	}

	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$exit = proc_close( $process );

	xfacets_same( 0, $exit, "The enqueue child failed:\n" . $stdout . $stderr );

	return json_decode( (string) $stdout, true, 512, JSON_THROW_ON_ERROR );
}

/**
 * Build a plugin root holding only what the package keeps of the drawer: its minified script.
 */
function xfacets_drawer_package_fixture(): string {
	$root = sys_get_temp_dir() . '/xfacets-drawer-' . bin2hex( random_bytes( 6 ) );

	if ( ! mkdir( $root . '/assets/js', 0700, true ) ) {
		xfacets_fail( "Could not create {$root}." );
	}

	$script = $root . '/assets/js/filter-drawer.min.js';
	if ( ! copy( dirname( __DIR__ ) . '/assets/js/filter-drawer.min.js', $script ) ) {
		xfacets_fail( 'The source tree has no assets/js/filter-drawer.min.js to distribute.' );
	}
	// A fixed timestamp ensures the asset version is independent of file modification time.
	touch( $script, 1700000000 );

	register_shutdown_function(
		static function () use ( $root, $script ): void {
			@unlink( $script );
			@rmdir( $root . '/assets/js' );
			@rmdir( $root . '/assets' );
			@rmdir( $root );
		}
	);

	return $root;
}

$package_root = getenv( 'XFACETS_PACKAGE_ROOT' );
if ( is_string( $package_root ) && '' !== $package_root ) {
	$controller_root = rtrim( $package_root, '/' );
	$asset_root      = $controller_root;
} else {
	$controller_root = dirname( __DIR__ );
	$asset_root      = xfacets_drawer_package_fixture();
}

$assert_drawer = static function ( bool $script_debug ) use ( $controller_root, $asset_root ): void {
	xfacets_false(
		file_exists( $asset_root . '/assets/js/filter-drawer.js' ),
		'The plugin root must have the packaged layout, without the unminified drawer script.'
	);

	$scripts = xfacets_drawer_registered( $script_debug, $controller_root, $asset_root );
	xfacets_true( isset( $scripts['xfacets-filter-drawer'] ), 'The drawer script handle was not registered.' );
	$drawer = $scripts['xfacets-filter-drawer'];

	xfacets_same( XFACETS_DRAWER_TEST_URL . '/assets/js/filter-drawer.min.js', $drawer['src'], 'Unexpected drawer script URL.' );

	$path = $asset_root . substr( $drawer['src'], strlen( XFACETS_DRAWER_TEST_URL ) );
	xfacets_true( is_file( $path ), "The drawer script URL points at a file the package does not contain: {$path}" );
	xfacets_same( XFACETS_DRAWER_TEST_VERSION, $drawer['ver'], 'The drawer cache version must be the plugin release version.' );
	xfacets_same( array(), $drawer['deps'], 'The drawer script must keep no dependencies.' );
	xfacets_same( true, $drawer['in_footer'], 'The drawer script must stay in the footer.' );
};

xfacets_run(
	array(
		'facets_app_declares_wp_hooks_for_the_consent_filter'       => static function () use ( $controller_root, $asset_root ): void {
			$scripts = xfacets_drawer_registered( false, $controller_root, $asset_root );
			xfacets_same(
				array( 'jquery', 'xfacets-utils', 'xfacets-noui-slider', 'wp-hooks' ),
				$scripts['xfacets-search-app-facets']['deps'] ?? null,
				'The facets app does not declare exactly its dependencies, including wp-hooks.'
			);
			xfacets_same( true, $scripts['xfacets-search-app-facets']['in_footer'], 'The facets app must stay in the footer.' );
			foreach ( $scripts as $handle => $script ) {
				xfacets_same( XFACETS_DRAWER_TEST_VERSION, $script['ver'], "{$handle} must use the plugin release version." );
			}
		},
		'drawer_registers_the_packaged_script_with_script_debug_on'  => static function () use ( $assert_drawer ): void {
			$assert_drawer( true );
		},
		'drawer_registers_the_packaged_script_with_script_debug_off' => static function () use ( $assert_drawer ): void {
			$assert_drawer( false );
		},
	),
	'filter drawer asset'
);

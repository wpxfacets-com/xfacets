<?php
/**
 * Guards the separation between the indexing engine and its drivers.
 *
 * `XFacets_Indexer_Controller` used to construct `XFacets_Indexer_Hooks` and
 * `XFacets_Sync_Ajax_Controller` in its own constructor, so the engine built its own drivers.
 * Merely touching the engine — from a WP-CLI command, or from a test like this one — registered
 * a dozen WordPress hooks and four `wp_ajax_*` actions as a side effect, and pulled the whole
 * WP/WooCommerce object graph in with them.
 *
 * The drivers are now wired in `XFacets::includes()` and call into the engine, never the reverse.
 * These checks pin that direction. If one fails, a driver has leaked back into the engine and the
 * WP-CLI command will need `defined( 'WP_CLI' )` special cases in the middle of the sync loop to
 * work around it.
 *
 * Run with: php tests/test-indexer-engine-isolation.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	/* ------------------------------------------------------------- WP stand-ins */

	$GLOBALS['xfacets_test_registered'] = array();

	function add_action( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['xfacets_test_registered'][] = "action:{$tag}";
	}

	function add_filter( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['xfacets_test_registered'][] = "filter:{$tag}";
	}

	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}

	function get_option( $name, $default = false ) {
		return $default;
	}

	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, (array) $args );
	}

	// The engine only ever holds the indexable; nothing here calls into it.
	spl_autoload_register( static function ( $class ) {
		if ( 'XFacets\Indexables\XFacets_Product_Indexable' === $class ) {
			eval( 'namespace XFacets\Indexables; class XFacets_Product_Indexable {}' );
		}
	} );

	function xfacets_factory_create_indexable( $type ) {
		return new \XFacets\Indexables\XFacets_Product_Indexable();
	}

	/* ---------------------------------------------------------------- assertions */

	$failures = 0;

	$check = static function ( $condition, $message ) use ( &$failures ) {
		if ( $condition ) {
			echo "PASS {$message}\n";

			return;
		}

		++$failures;
		echo "FAIL {$message}\n";
	};

	/* ----------------------------------------------- 1. constructing has no side effects */

	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-sync-state.php';
	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php';

	$before = count( $GLOBALS['xfacets_test_registered'] );
	$engine  = \XFacets_Indexer_Controller::instance();
	$after   = count( $GLOBALS['xfacets_test_registered'] );

	$check(
		$after === $before,
		'constructing the engine registers no hooks or ajax actions'
	);

	if ( $after > $before ) {
		echo '     leaked: ' . implode( ', ', array_slice( $GLOBALS['xfacets_test_registered'], $before ) ) . "\n";
	}

	/* ------------------------------------------------------- 2. it owns only its own state */

	$reflection = new \ReflectionClass( '\XFacets_Indexer_Controller' );

	$properties = array_map(
		static fn( $property ) => $property->getName(),
		$reflection->getProperties( \ReflectionProperty::IS_PRIVATE )
	);
	sort( $properties );

	// These are collaborators, not drivers: the quota client reserves capacity, and the transport
	// selector atomically chooses the already-wired product adapter. They know nothing about hooks
	// or output, so check 1 remains the side-effect boundary.
	$check(
		array( 'product_indexable', 'product_transport', 'slot_api_client', 'sync_state' ) === $properties,
		'the engine holds no driver references'
	);

	$check(
		! $reflection->hasMethod( 'update_post__sync' ),
		'the sync-on-save proxy is gone (callers use xfacets()->indexer_hooks)'
	);

	/* --------------------------------------------------- 3. no authorisation, no HTTP, no i18n */

	// Under WP-CLI there is no current user and `manage_options` is false, so a capability check
	// inside the engine would make every CLI reindex fail. Authorisation belongs to the driver
	// that has a request to authorise. Comments are stripped so doc-blocks discussing these rules
	// do not trip the check.
	$source = preg_replace(
		'#/\*.*?\*/|//[^\n]*#s',
		'',
		file_get_contents( dirname( __DIR__ ) . '/includes/controllers/class-xfacets-indexer-controller.php' )
	);

	$forbidden = array();
	foreach ( array( 'current_user_can', 'wp_verify_nonce', 'check_ajax_referer', 'wp_send_json' ) as $function ) {
		if ( false !== strpos( $source, $function . '(' ) ) {
			$forbidden[] = $function;
		}
	}

	$check(
		empty( $forbidden ),
		'the engine performs no capability, nonce, or HTTP-response work'
	);

	if ( $forbidden ) {
		echo '     found: ' . implode( ', ', $forbidden ) . "\n";
	}

	/* ------------------------------------------------------- 4. batch size has one source */

	$check(
		300 === \XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE,
		'the default batch size is defined once, on the engine'
	);

	echo "\n" . ( $failures > 0 ? "{$failures} failing checks\n" : "all checks passed\n" );

	exit( $failures > 0 ? 1 : 0 );
}

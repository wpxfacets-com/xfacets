<?php
/**
 * The product edit screen keeps its Specifications tab and loses the "ElasticSearch" sidebar box.
 *
 * That box asked the gateway-only transport for a single indexed document, which the managed
 * gateway deliberately does not expose, so it reported "not synced" for every product. The box,
 * its callback and the document-read wrappers behind it are gone. The Specifications tab, its
 * panel and its save handler register exactly as before.
 *
 * Loads the real metabox file (which registers its hooks at load) and the real product indexable
 * with its interface and trait. WordPress hook registration and translation are recorded stand-ins.
 *
 * Run with: php tests/test-admin-product-specifications-metabox.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	$GLOBALS['xfacets_test_hooks']      = array();
	$GLOBALS['xfacets_test_meta_boxes'] = array();

	function add_filter( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['xfacets_test_hooks'][] = array( 'filter', $tag, $callback, $priority, $accepted_args );

		return true;
	}

	function add_action( $tag, $callback = null, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['xfacets_test_hooks'][] = array( 'action', $tag, $callback, $priority, $accepted_args );

		return true;
	}

	function add_meta_box( $id, $title, $callback = null, $screen = null, $context = 'advanced', $priority = 'default' ) {
		$GLOBALS['xfacets_test_meta_boxes'][] = $id;
	}

	function _x( $text, $context, $domain = null ) { return $text; }
	function __( $text, $domain = null ) { return $text; }

	require_once dirname( __DIR__ ) . '/includes/admin/metaboxes/class-xfacets-meta-box-product-specifications.php';
	require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-indexable.php';
	require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
	require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-indexable.php';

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

	$class = 'XFacets_Meta_Box_Product_Specifications';

	/* ------------------------------- 1. exactly the Specifications hooks register */

	$check(
		array(
			array( 'filter', 'woocommerce_product_data_tabs', array( $class, 'product_data_tabs' ), 10, 1 ),
			array( 'action', 'woocommerce_product_data_panels', array( $class, 'product_data_panels' ), 10, 1 ),
			array( 'action', 'save_post', array( $class, 'save' ), 20, 2 ),
		) === $GLOBALS['xfacets_test_hooks'],
		'loading the metabox registers exactly the Specifications tab, panel and save_post( 20, 2 ) hooks'
	);

	$sidebar = array_filter( $GLOBALS['xfacets_test_hooks'], static fn( $hook ) => 'add_meta_boxes' === $hook[1] );
	$check( array() === $sidebar, 'nothing is hooked to add_meta_boxes' );

	// What WordPress would do on the product edit screen: run every registered add_meta_boxes callback.
	foreach ( $sidebar as $hook ) {
		call_user_func( $hook[2], 'product' );
	}
	$check( array() === $GLOBALS['xfacets_test_meta_boxes'], 'the product edit screen gets no xfacets-elasticsearch sidebar box' );

	/* ------------------------------------------- 2. the sidebar callbacks are gone */

	$check( ! method_exists( $class, 'add_meta_boxes' ), 'the sidebar box registrar is gone' );
	$check( ! method_exists( $class, 'product_sync_status_metabox' ), 'the always-false sync-status callback is gone' );

	foreach ( array( 'init', 'product_data_tabs', 'product_data_panels', 'save' ) as $method ) {
		$reflection = new ReflectionMethod( $class, $method );
		$check( $reflection->isPublic() && $reflection->isStatic(), "{$method}() is still a public static callback" );
	}

	/* --------------------------------------------- 3. the Specifications tab itself */

	$existing = array( 'general' => array( 'label' => 'General' ) );
	$check(
		array(
			'general'    => array( 'label' => 'General' ),
			'xfacets-ps' => array(
				'label'    => 'Specifications',
				'target'   => 'product_specifications_container',
				'class'    => array(),
				'priority' => 1000,
			),
		) === call_user_func( array( $class, 'product_data_tabs' ), $existing ),
		'the Specifications tab is added unchanged and existing tabs are kept'
	);

	/* --------------------------- 4. no document-read method on the product indexable */

	$indexable = new ReflectionClass( '\\XFacets\\Indexables\\XFacets_Product_Indexable' );
	$check( ! $indexable->hasMethod( 'get_document' ), 'the product indexable no longer offers a single-document read' );
	$check( $indexable->implementsInterface( '\\XFacets\\Indexables\\XFacets_Abstract_Indexable' ), 'the product indexable still implements its indexable interface' );
	foreach ( array( 'get_items_count_indexed', 'index_items', 'delete_items' ) as $method ) {
		$check( $indexable->hasMethod( $method ) && $indexable->getMethod( $method )->isPublic(), "the product indexable keeps {$method}()" );
	}

	echo "\n" . ( $failures > 0 ? "{$failures} failing checks\n" : "all checks passed\n" );

	exit( $failures > 0 ? 1 : 0 );
}

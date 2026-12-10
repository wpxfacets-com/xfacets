<?php
/** Regression coverage for storefront locale while rendering REST product results. */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

function add_action() {}

function wp_list_pluck( $items, $key ) {
	return array_column( $items, $key );
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function xfacets_get_current_catalog_locale() { return $GLOBALS['xfacets_test_catalog_locale']; }

class WP_Error {}

function get_locale() {
	return $GLOBALS['xfacets_test_locale'];
}

function switch_to_locale( $locale ) {
	$GLOBALS['xfacets_test_locale_stack'][] = $GLOBALS['xfacets_test_locale'];
	$GLOBALS['xfacets_test_locale']         = $locale;
	return true;
}

function restore_previous_locale() {
	$GLOBALS['xfacets_test_locale'] = array_pop( $GLOBALS['xfacets_test_locale_stack'] );
}

class XFacets_REST_Locale_Template_Probe {
	public $throw = false;

	public function get_template( $name, $args ) {
		echo get_locale() . ':' . implode( ',', $args['product_ids'] );
		if ( $this->throw ) {
			throw new RuntimeException( 'render failed' );
		}
	}
}

function xfacets() {
	return $GLOBALS['xfacets_test_template'];
}

require_once __DIR__ . '/lib/assertions.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-rest-search-controller.php';

$render = new ReflectionMethod( XFacets_REST_Search_Controller::class, 'render_results' );
$result = (object) array( 'items' => array( array( 'post_id' => 123 ) ) );

$reset = static function() {
	$GLOBALS['xfacets_test_catalog_locale'] = 'de_DE';
	$GLOBALS['xfacets_test_locale']         = 'en_US';
	$GLOBALS['xfacets_test_locale_stack']   = array();
	$GLOBALS['xfacets_test_template']       = new XFacets_REST_Locale_Template_Probe();
};

$tests = array(
	'german_rest_grid_uses_provider_locale_then_restores_request_locale' => static function() use ( $reset, $render, $result ) {
		$reset();
		$html = $render->invoke( XFacets_REST_Search_Controller::instance(), $result );
		xfacets_same( 'de_DE:123', $html, 'The grid was rendered in the REST request locale.' );
		xfacets_same( 'en_US', get_locale(), 'The REST request locale was not restored.' );
		xfacets_same( array(), $GLOBALS['xfacets_test_locale_stack'], 'The locale stack was not cleared.' );
	},
	'matching_catalogue_locale_does_not_switch_locale' => static function() use ( $reset, $render, $result ) {
		$reset();
		$GLOBALS['xfacets_test_catalog_locale'] = 'en_US';
		$html = $render->invoke( XFacets_REST_Search_Controller::instance(), $result );
		xfacets_same( 'en_US:123', $html, 'A site-language request unexpectedly switched locale.' );
		xfacets_same( array(), $GLOBALS['xfacets_test_locale_stack'], 'A matching catalogue locale was switched.' );
	},
	'invalid_catalogue_locale_does_not_switch_locale' => static function() use ( $reset, $render, $result ) {
		$reset();
		$GLOBALS['xfacets_test_catalog_locale'] = new WP_Error();
		$html = $render->invoke( XFacets_REST_Search_Controller::instance(), $result );
		xfacets_same( 'en_US:123', $html, 'An invalid catalogue locale changed the render locale.' );
		xfacets_same( array(), $GLOBALS['xfacets_test_locale_stack'], 'An invalid catalogue locale was switched.' );
	},
	'failed_render_restores_locale_and_output_buffer' => static function() use ( $reset, $render, $result ) {
		$reset();
		$GLOBALS['xfacets_test_template']->throw = true;
		$buffer_level = ob_get_level();
		try {
			$render->invoke( XFacets_REST_Search_Controller::instance(), $result );
			xfacets_fail( 'The render exception was swallowed.' );
		} catch ( RuntimeException $error ) {
			xfacets_same( 'render failed', $error->getMessage(), 'The wrong render exception escaped.' );
		}
		xfacets_same( 'en_US', get_locale(), 'A failed render left the locale switched.' );
		xfacets_same( $buffer_level, ob_get_level(), 'A failed render leaked its output buffer.' );
	},
);

xfacets_run( $tests, 'REST product-grid locale tests' );

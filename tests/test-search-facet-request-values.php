<?php
/**
 * Request-shape regression for public facet selections.
 *
 * Run with: php tests/test-search-facet-request-values.php
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

class WC_Data {}

function xfacets_get_facet_prefix() {
	return 'f_';
}

function get_query_var( $name ) {
	return $GLOBALS['xfacets_query_vars'][ $name ] ?? null;
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function xfacets_map_server_term_to_wp( $facet, $key, $count ) {
	return array( 'slug' => $key, 'label' => $key, 'count' => $count );
}

require_once __DIR__ . '/lib/assertions.php';
require_once dirname( __DIR__ ) . '/includes/models/facets/class-xfacets-facet.php';
require_once dirname( __DIR__ ) . '/includes/models/facets/class-xfacets-range-facet.php';

class XFacets_Test_Request_Facet extends \XFacets\Models\Facets\XFacets_Facet {
	public function __construct() {
		( new ReflectionProperty( \XFacets\Models\Facets\XFacets_Facet::class, 'prefix' ) )->setValue( $this, 'f_' );
	}

	public function get_slug( $context = 'view' ) {
		return 'color';
	}

	public function hydrate_selected_counts( $aggs ) {
		$this->set_facets_selected_values_counts( $aggs );
	}
}

class XFacets_Test_Range_Input_Facet extends \XFacets\Models\Facets\XFacets_Range_Facet {
	public function __construct() {}
}

$tests = array(
	'explicit input uses the request parser' => function () {
		$_REQUEST = array( 'f_color' => 'ignored' );
		$GLOBALS['xfacets_query_vars'] = array();
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_input( array( 'red', 'blue' ), array( 'green' ) );
		xfacets_same( array( 'red', 'blue' ), $facet->selected_values, 'Explicit included values changed.' );
		xfacets_same( array( 'green' ), $facet->selected_values_excluded, 'Explicit excluded values changed.' );
		$facet->set_selected_values_from_input( array() );
		xfacets_same( array( array(), array() ), array( $facet->selected_values, $facet->selected_values_excluded ), 'An empty input kept a previous selection.' );
		$facet->set_selected_values_from_input( array( 'red', array( 'nested' ) ) );
		xfacets_same( array(), $facet->selected_values, 'A nested explicit value was accepted.' );
	},
	'explicit range input keeps the range rule' => function () {
		$request = new XFacets_Test_Range_Input_Facet();
		$parse   = new ReflectionMethod( $request, 'parse_request_facet_value_to_array' );
		foreach ( array( array( '10', '50' ), array( '10' ), array( '10', 'x' ), array( '1', '2', '3' ) ) as $input ) {
			$facet = new XFacets_Test_Range_Input_Facet();
			$facet->set_selected_values_from_input( $input );
			xfacets_same( $parse->invoke( $request, $input ), $facet->selected_values, 'Range input ' . json_encode( $input ) . ' differs from the request path.' );
		}
		$facet = new XFacets_Test_Range_Input_Facet();
		$facet->set_selected_values_from_input( array( 'a' => '10', 'b' => '50' ) );
		xfacets_same( array( '10', '50' ), $facet->selected_values, 'A keyed range input was not reindexed before parsing.' );
	},
	'comma-separated scalar and unslash' => function () {
		$_REQUEST                        = array( 'f_color' => 'red,bl\\ue' );
		$GLOBALS['xfacets_query_vars']  = array();
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_request();
		xfacets_same( array( 'red', 'blue' ), $facet->selected_values, 'Scalar URL values changed.' );
	},
	'flat included and excluded arrays' => function () {
		$_REQUEST = array( 'f_color' => array( 'red', 'blue' ), 'f_color_excluded' => array( 'green' ) );
		$GLOBALS['xfacets_query_vars'] = array();
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_request();
		$facet->hydrate_selected_counts( array( 'red' => 2, 'blue' => 1, 'green' => 0 ) );
		xfacets_same( array( 'red', 'blue' ), $facet->selected_values, 'Flat included values changed.' );
		xfacets_same( array( 'green' ), $facet->selected_values_excluded, 'Flat excluded values changed.' );
	},
	'nested and mixed input is ignored before hydration' => function () {
		foreach ( array( array( array( 'red' ) ), array( 'red', array( 'blue' ) ) ) as $input ) {
			$_REQUEST = array( 'f_color' => $input, 'f_color_excluded' => $input );
			$GLOBALS['xfacets_query_vars'] = array();
			$facet = new XFacets_Test_Request_Facet();
			$facet->set_selected_values_from_request();
			$facet->hydrate_selected_counts( array( 'red' => 1 ) );
			xfacets_same( array(), $facet->selected_values, 'Malformed included values reached hydration.' );
			xfacets_same( array(), $facet->selected_values_excluded, 'Malformed excluded values reached hydration.' );
		}
	},
	'nested query var is ignored' => function () {
		$_REQUEST = array( 'f_color' => 'red' );
		$GLOBALS['xfacets_query_vars'] = array( 'f_color' => array( array( 'blue' ) ) );
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_request();
		$facet->hydrate_selected_counts( array( 'red' => 1 ) );
		xfacets_same( array(), $facet->selected_values, 'Malformed rewrite query var reached hydration.' );
	},
	'zero and empty request values' => function () {
		$_REQUEST = array( 'f_color' => '0', 'f_color_excluded' => '0' );
		$GLOBALS['xfacets_query_vars'] = array();
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_request();
		xfacets_same( array( '0' ), $facet->selected_values, 'Included zero was ignored.' );
		xfacets_same( array( '0' ), $facet->selected_values_excluded, 'Excluded zero was ignored.' );
		$_REQUEST = array( 'f_color' => '', 'f_color_excluded' => '' );
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_request();
		xfacets_same( array(), $facet->selected_values, 'Empty included value was selected.' );
		xfacets_same( array(), $facet->selected_values_excluded, 'Empty excluded value was selected.' );
	},
	'cleared array selections match empty scalar requests' => function () {
		$_REQUEST = array( 'f_color' => array( '' ), 'f_color_excluded' => array( '' ) );
		$GLOBALS['xfacets_query_vars'] = array();
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_request();
		xfacets_same( array(), $facet->selected_values, 'A cleared array input stayed selected.' );
		xfacets_same( array(), $facet->selected_values_excluded, 'An empty exclusion stayed selected.' );
		$_REQUEST = array( 'f_color' => array( '', '0', 'red', '' ), 'f_color_excluded' => array( '', 'blue' ) );
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_request();
		xfacets_same( array( '0', 'red' ), $facet->selected_values, 'Removing blanks changed zero or valid selections.' );
		xfacets_same( array( 'blue' ), $facet->selected_values_excluded, 'Removing blanks changed valid exclusions.' );
	},
	'numeric rewrite query vars' => function () {
		$_REQUEST = array();
		$GLOBALS['xfacets_query_vars'] = array( 'f_color' => 0, 'f_color_excluded' => 19.99 );
		$facet = new XFacets_Test_Request_Facet();
		$facet->set_selected_values_from_request();
		xfacets_same( array( '0' ), $facet->selected_values, 'Numeric zero query var was ignored.' );
		xfacets_same( array( '19.99' ), $facet->selected_values_excluded, 'Numeric query var changed.' );
	},
);

xfacets_run( $tests, 'facet request values' );

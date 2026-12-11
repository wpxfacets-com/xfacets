<?php
/**
 * Focused request-sort and inline-script regression for the facet bootstrap.
 *
 * Run with: php tests/test-facet-bootstrap.php
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

function apply_filters( $hook, $value ) {
	return $value;
}

function add_action() {}

$GLOBALS['xf_inline_scripts']    = array();
$GLOBALS['xf_registered_utils']  = true;

function wp_register_script( $handle, $src, $deps = array(), $ver = false, $in_footer = false ) {
	return true;
}

function wp_script_is( $handle, $status = 'enqueued' ) {
	return 'xfacets-utils' === $handle ? (bool) $GLOBALS['xf_registered_utils'] : true;
}

function wp_enqueue_script( $handle ) {
	return true;
}

function wp_add_inline_script( $handle, $data, $position = 'after' ) {
	$GLOBALS['xf_inline_scripts'][ $handle ] = $data;
	return true;
}

function wp_unslash( $value ) {
	return stripslashes( $value );
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function absint( $value ) {
	return abs( (int) $value );
}

function wc_get_default_products_per_row() {
	return 4;
}

function wc_get_default_product_rows_per_page() {
	return 3;
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function xfacets_get_current_catalog_rest_language() { return ''; }

class WP_Error {}

function wc_get_price_decimal_separator() {
	return "</script>'&\"";
}

function wc_get_price_thousand_separator() {
	return ',';
}

function xfacets_map_facets_to_ui() {
	return array( 'color' => array( 'label' => '</script>"&' ) );
}

class XFacets_Search_Analytics_Candidate {
	const MARKER_PARAM = 'xfacets_analytics_commit';
}

require_once dirname( __DIR__ ) . '/includes/xfacets-functions.php';
require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-page-facets.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-search-page-controller.php';

function assert_bootstrap_equal( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
	}
}

foreach (
	array(
		array( 'price-desc', 'price-desc' ),
		array( 'price', 'price' ),
		array( 'relevance', 'relevance' ),
		array( 'a\'b', 'relevance' ),
		array( '</script>', 'relevance' ),
		array( array( 'price-desc' ), 'relevance' ),
	) as $case
) {
	$_REQUEST                     = array( 'f_sort' => $case[0] );
	$GLOBALS['xf_inline_scripts'] = array();
	XFacets_Search_Page_Controller::instance()->print_search_data_json();
	$script = $GLOBALS['xf_inline_scripts']['xfacets-search-bootstrap'] ?? '';
	if ( ! preg_match( '/xfacets_search_data = (\{[^\n]*\});/', $script, $matches ) ) {
		throw new RuntimeException( 'Bootstrap object was not emitted.' );
	}
	$data = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
	assert_bootstrap_equal( $case[1], $data['sort'], 'Unexpected normalized bootstrap sort' );
	assert_bootstrap_equal( 0, substr_count( $script, '</script>' ), 'A dynamic value contained a closing script tag' );
	if ( ! str_contains( $script, '\\u003C' ) ) {
		throw new RuntimeException( 'Script-delimiter data was not hex-encoded.' );
	}
}

$_REQUEST = array( 'f_sort' => 'price' );
$page_facets = ( new ReflectionClass( \XFacets\Models\XFacets_Page_Facets::class ) )->newInstanceWithoutConstructor();
$method = new ReflectionMethod( $page_facets, 'map_url_sort_to_server' );
assert_bootstrap_equal( 'price-asc', $method->invoke( $page_facets, true ), 'A valid deep-link sort was lost' );
$_REQUEST = array( 'f_sort' => 'a\'b' );
assert_bootstrap_equal( 'relevance-desc', $method->invoke( $page_facets, true ), 'Invalid sort reached the query' );

$result = (object) array( 'count' => 4, 'submitted_search' => null );
$facets = new class() {
	public function get_facets() {
		return array();
	}
};
$GLOBALS['xf_inline_scripts'] = array();
XFacets_Search_Page_Controller::instance()->xfacets_after_display_results( $result, $facets );
$script = $GLOBALS['xf_inline_scripts']['xfacets-utils'] ?? '';
assert_bootstrap_equal( 0, substr_count( $script, '</script>' ), 'A facet label contained a closing script tag' );
if ( ! str_contains( $script, '\\u003C' ) ) {
	throw new RuntimeException( 'Facet label was not hex-encoded.' );
}

// Block-theme order: results block renders BEFORE wp_enqueue_scripts registers xfacets-utils.
$GLOBALS['xf_inline_scripts']   = array();
$GLOBALS['xf_registered_utils'] = false;
XFacets_Search_Page_Controller::instance()->xfacets_after_display_results( $result, $facets );
assert_bootstrap_equal( '', $GLOBALS['xf_inline_scripts']['xfacets-utils'] ?? '', 'Unregistered handle should buffer hydration script instead of dropping it' );
$GLOBALS['xf_registered_utils'] = true;
XFacets_Search_Page_Controller::instance()->print_search_data_json();
$flushed = $GLOBALS['xf_inline_scripts']['xfacets-utils'] ?? '';
if ( ! str_contains( $flushed, 'xfacets_search_data.count = 4;' ) || ! str_contains( $flushed, 'xfacets_initial_load_data_from_server' ) ) {
	throw new RuntimeException( 'Buffered block-theme hydration script was not flushed on wp_enqueue_scripts.' );
}

echo "PASS facet bootstrap sorts and script boundaries\n";

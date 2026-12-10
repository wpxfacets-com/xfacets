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
	$_REQUEST = array( 'f_sort' => $case[0] );
	ob_start();
	XFacets_Search_Page_Controller::instance()->print_search_data_json();
	$html = ob_get_clean();
	if ( ! preg_match( '/xfacets_search_data = (\{[^\n]*\});/', $html, $matches ) ) {
		throw new RuntimeException( 'Bootstrap object was not emitted.' );
	}
	$data = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
	assert_bootstrap_equal( $case[1], $data['sort'], 'Unexpected normalized bootstrap sort' );
	assert_bootstrap_equal( 1, substr_count( $html, '</script>' ), 'A dynamic value closed the script' );
	if ( ! str_contains( $html, '\\u003C' ) ) {
		throw new RuntimeException( 'Script-delimiter data was not hex-encoded.' );
	}
}

$_REQUEST = array( 'f_sort' => 'price' );
$page_facets = ( new ReflectionClass( \XFacets\Models\XFacets_Page_Facets::class ) )->newInstanceWithoutConstructor();
$method = new ReflectionMethod( $page_facets, 'map_url_sort_to_server' );
assert_bootstrap_equal( 'price-asc', $method->invoke( $page_facets, true ), 'A valid deep-link sort was lost' );
$_REQUEST = array( 'f_sort' => 'a\'b' );
assert_bootstrap_equal( 'relevance-desc', $method->invoke( $page_facets, true ), 'Invalid sort reached the query' );

$result = (object) array( 'count' => 4 );
$facets = new class() {
	public function get_facets() {
		return array();
	}
};
ob_start();
XFacets_Search_Page_Controller::instance()->xfacets_after_display_results( $result, $facets );
$html = ob_get_clean();
assert_bootstrap_equal( 1, substr_count( $html, '</script>' ), 'A facet label closed the results script' );
if ( ! str_contains( $html, '\\u003C' ) ) {
	throw new RuntimeException( 'Facet label was not hex-encoded.' );
}

echo "PASS facet bootstrap sorts and script boundaries\n";

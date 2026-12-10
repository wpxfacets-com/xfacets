<?php
/** REST language may differ from WordPress's implicit local-query language. */
require_once __DIR__ . '/lib/assertions.php';
define( 'ABSPATH', __DIR__ );
class WP_Error {}
class XFacets_Search_Taxonomy_Cache { public static function revision() { return 'test'; } }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function get_transient( $key ) { return false; }
function set_transient( $key, $value, $ttl ) { return true; }
function get_option( $name ) { return 'no'; }
function get_terms( $args ) {
	$lang = $args['lang'] ?? 'en';
	return array( (object) array( 'term_id' => 'de' === $lang ? 2 : 1, 'name' => 'de' === $lang ? 'FORM' : 'Apple' ) );
}
class Taxonomy_Test_Product {
	private $language;
	public function __construct( $language ) { $this->language = $language; }
	public function get_catalog_visibility() { return 'visible'; }
	public function is_in_stock() { return true; }
	public function get_id() { return 'de' === $this->language ? 2 : 1; }
}
function wc_get_products( $args ) {
	$lang = $args['lang'] ?? 'en';
	return array_fill( 0, 'de' === $lang ? 3 : 4, new Taxonomy_Test_Product( $lang ) );
}
function get_post_field( $field, $id ) { return ''; }
function xfacets_get_catalog_product_languages( $id, $adapter ) { return array( 2 === $id ? 'de' : 'en' ); }
function xfacets_normalize_catalog_language( $language ) { return $language; }
function wp_get_object_terms( $id, $taxonomy, $args ) { return array( $id ); }
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-taxonomy-provider.php';
$tests = array();
$tests['explicit_de_snapshot_overrides_implicit_english_wordpress_queries'] = static function () {
	$method = new ReflectionMethod( XFacets_Search_Taxonomy_Provider::class, 'snapshot' );
	$rows = $method->invoke( new XFacets_Search_Taxonomy_Provider(), 'product_brand', 'de', 'polylang' );
	xfacets_same( array( array( 'term_id' => 2, 'label' => 'FORM' ) ), $rows, 'DE term names must use the explicit German context.' );
};
$tests['english_and_single_language_snapshots_keep_their_corpus'] = static function () {
	$method = new ReflectionMethod( XFacets_Search_Taxonomy_Provider::class, 'snapshot' );
	foreach ( array( 'polylang', 'site' ) as $adapter ) {
		$rows = $method->invoke( new XFacets_Search_Taxonomy_Provider(), 'product_brand', 'en', $adapter );
		xfacets_same( array( array( 'term_id' => 1, 'label' => 'Apple' ) ), $rows, 'English remains isolated.' );
	}
};
exit( xfacets_run( $tests, 'taxonomy language context' ) );

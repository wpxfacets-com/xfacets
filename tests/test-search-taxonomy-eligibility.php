<?php
/** Count-free candidate lookup, short-circuiting, cache and language contracts. */
require_once __DIR__ . '/lib/assertions.php';
define( 'ABSPATH', __DIR__ );
class WP_Error {}
class XFacets_Search_Taxonomy_Cache { public static function revision() { return $GLOBALS['revision']; } }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function get_transient( $key ) { return $GLOBALS['cache'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['cache'][ $key ] = $value; return true; }
function get_option( $name ) { return $GLOBALS['hide_stock']; }
function wc_get_products( $args ) {
	$GLOBALS['queries'][] = $args;
	if ( $GLOBALS['throw'] ) { throw new RuntimeException( 'query failed' ); }
	return $GLOBALS['pages'][ $args['page'] ] ?? array();
}
function xfacets_get_catalog_product_languages( $id, $adapter ) { return $GLOBALS['languages'][ $id ] ?? 'en'; }
function xfacets_normalize_catalog_language( $value ) { return strtolower( (string) $value ); }
function apply_filters( $hook, $value ) { return 'wpml_current_language' === $hook ? 'fr' : $value; }
function do_action( $hook, $value ) { $GLOBALS['actions'][] = array( $hook, $value ); }
function get_terms( $args ) { return array( (object) array( 'term_id' => 12, 'name' => 'Alpha' ) ); }
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-taxonomy-provider.php';
function eligibility_fixture() {
	$GLOBALS['revision'] = '3:test'; $GLOBALS['cache'] = array(); $GLOBALS['queries'] = array();
	$GLOBALS['pages'] = array( 1 => array( 31 ), 2 => array( 32 ) );
	$GLOBALS['languages'] = array(); $GLOBALS['hide_stock'] = 'yes'; $GLOBALS['actions'] = array(); $GLOBALS['throw'] = false;
}
function candidate_eligible( $adapter = 'site', $language = 'en', $descendants = true ) {
	$method = new ReflectionMethod( XFacets_Search_Taxonomy_Provider::class, 'has_product' );
	return $method->invoke( new XFacets_Search_Taxonomy_Provider(), (object) array( 'term_id' => 12, 'taxonomy' => 'product_cat' ), $language, $adapter, $descendants );
}
$tests = array();
$tests['term_names_do_not_query_products_or_contain_totals'] = static function () {
	eligibility_fixture();
	$method = new ReflectionMethod( XFacets_Search_Taxonomy_Provider::class, 'snapshot' );
	$rows = $method->invoke( new XFacets_Search_Taxonomy_Provider(), 'product_cat', 'en', 'site' );
	xfacets_same( array( array( 'term_id' => 12, 'label' => 'Alpha' ) ), $rows, 'Names only.' );
	xfacets_same( array(), $GLOBALS['queries'], 'Listing names never scans products.' );
};
$tests['existence_stops_at_first_product_and_never_requests_counts_or_objects'] = static function () {
	eligibility_fixture();
	xfacets_true( candidate_eligible(), 'First product qualifies.' );
	xfacets_count( 1, $GLOBALS['queries'], 'No later products read.' );
	$args = $GLOBALS['queries'][0];
	xfacets_same( 1, $args['limit'], 'One ID, not a catalogue page.' );
	xfacets_same( 'ids', $args['return'], 'No product hydration.' );
	xfacets_false( $args['paginate'], 'WooCommerce disables total-row calculation.' );
	xfacets_same( 'publish', $args['status'], 'Published only.' );
	xfacets_same( 'visible', $args['visibility'], 'Catalogue and search visibility required.' );
	xfacets_false( $args['has_password'], 'Password protected products excluded.' );
	xfacets_same( array( 'outofstock' ), $args['tax_query'][1]['terms'], 'Stock exclusion leaves backorders eligible.' );
	xfacets_true( $args['tax_query'][0]['include_children'], 'Archive children included.' );
	xfacets_true( candidate_eligible(), 'Cached positive result.' );
	xfacets_count( 1, $GLOBALS['queries'], 'Warm result performs no product query.' );
};
$tests['negative_cache_and_revision_changes_are_not_confused_with_misses'] = static function () {
	eligibility_fixture(); $GLOBALS['pages'] = array();
	xfacets_false( candidate_eligible(), 'Empty destination excluded.' );
	xfacets_false( candidate_eligible(), 'Cached negative excluded.' );
	xfacets_count( 1, $GLOBALS['queries'], 'Negative result cached.' );
	$GLOBALS['revision'] = '3:new'; $GLOBALS['pages'] = array( 1 => array( 31 ) );
	xfacets_true( candidate_eligible(), 'New eligible product appears after invalidation.' );
	xfacets_count( 2, $GLOBALS['queries'], 'Changed source rechecked.' );
};
$tests['policy_language_and_descendants_have_separate_cache_entries'] = static function () {
	eligibility_fixture(); candidate_eligible();
	candidate_eligible( 'site', 'en', false );
	xfacets_false( $GLOBALS['queries'][1]['tax_query'][0]['include_children'], 'Direct mapped facet excludes children.' );
	$GLOBALS['hide_stock'] = 'no'; $GLOBALS['revision'] = '3:stock'; candidate_eligible();
	xfacets_count( 1, $GLOBALS['queries'][2]['tax_query'], 'Stock policy removes only the stock exclusion.' );
	$GLOBALS['pages'] = array( 1 => array( 41 ) ); $GLOBALS['languages'][41] = 'de';
	xfacets_true( candidate_eligible( 'polylang', 'de' ), 'Explicit German candidate qualifies.' );
	xfacets_same( 'de', $GLOBALS['queries'][3]['lang'], 'WooCommerce query receives validated REST language.' );
};
$tests['attribution_veto_continues_only_within_the_candidate_term'] = static function () {
	eligibility_fixture(); $GLOBALS['languages'] = array( 31 => new WP_Error(), 32 => array( 'en' ) );
	xfacets_true( candidate_eligible(), 'Later unambiguous product qualifies.' );
	xfacets_count( 2, $GLOBALS['queries'], 'Only necessary candidate IDs checked.' );
	xfacets_same( $GLOBALS['queries'][0]['tax_query'], $GLOBALS['queries'][1]['tax_query'], 'Term restriction preserved on continuation.' );
};
$tests['wpml_context_is_restored_even_on_query_failure'] = static function () {
	eligibility_fixture(); $GLOBALS['throw'] = true;
	try { candidate_eligible( 'wpml', 'de' ); } catch ( RuntimeException $e ) {}
	xfacets_same( array( array( 'wpml_switch_language', 'de' ), array( 'wpml_switch_language', 'fr' ) ), $GLOBALS['actions'], 'Exact previous language restored.' );
	xfacets_same( array(), $GLOBALS['cache'], 'Failures are not cached as empty eligibility.' );
};
exit( xfacets_run( $tests, 'count-free taxonomy eligibility' ) );

<?php
/** Run only against a disposable WordPress: wp eval-file .../scenario.php. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! str_contains( home_url(), '127.0.0.1:18277' ) ) {
	throw new RuntimeException( 'Disposable XFT-277 runtime required.' );
}
require_once XFacets_ABSPATH . 'tests/lib/assertions.php';
if ( ! xfacets_get_site_filter_form_id() ) {
	$form = new \XFacets\Models\XFacets_Filter_Form();
	$form->set_name( 'XFT277 Filters' );
	$form->save();
	update_option( 'xfacets_default_filter_form_id', $form->get_id() );
}
$repository = new XFacets_Search_Config_Repository();
$provider = new XFacets_Search_Taxonomy_Provider();
$group = array( 'title' => 'Categories', 'taxonomy' => 'product_cat', 'enabled' => true, 'limit' => 6, 'destination' => 'archive', 'facet_id' => 0, 'show_on_focus' => true );
$parent = wp_insert_term( 'Alpha', 'product_cat' );
$child = wp_insert_term( 'Alpha Child', 'product_cat', array( 'parent' => $parent['term_id'] ) );
$empty = wp_insert_term( 'Empty', 'product_cat' );
function xft277_product( $name, $terms, $visibility = 'visible', $status = 'publish', $stock = 'instock' ) {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_status( $status );
	$product->set_regular_price( '10' );
	$product->set_catalog_visibility( $visibility );
	$product->set_stock_status( $stock );
	$product->set_category_ids( $terms );
	$product->save();
	return $product;
}
$p = xft277_product( 'Eligible', array( $parent['term_id'], $child['term_id'] ) );
xft277_product( 'Hidden', array( $child['term_id'] ), 'hidden' );
xft277_product( 'Search only', array( $child['term_id'] ), 'search' );
xft277_product( 'Draft', array( $child['term_id'] ), 'visible', 'draft' );
$out = xft277_product( 'Out of stock', array( $child['term_id'] ), 'visible', 'publish', 'outofstock' );
update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
$settings = XFacets_Search_Config_Repository::get_search_bar_defaults();
$settings['taxonomy_groups'] = array( $group );
$saved = $repository->save_search_bar( $settings );
xfacets_false( is_wp_error( $saved ), 'Configuration saves.' );
xfacets_same( array( $group ), $repository->get()['search_bar']['taxonomy_groups'], 'Groups survive reload.' );
$runtime = xfacets_get_search_bar_runtime_config();
$rows = $provider->suggest( 'Alpha', 'en', $runtime )[0]['items'];
xfacets_count( 2, $rows, 'Eligible parent and child appear.' );
foreach ( $rows as $row ) { xfacets_false( array_key_exists( 'count', $row ), 'Taxonomy item has no count.' ); }
xfacets_same( 'Alpha', $rows[0]['label'], 'Exact before prefix.' );
xfacets_same( array(), $provider->suggest( 'Al', 'en', $runtime ), 'Common minimum characters applies.' );
xfacets_count( 1, $provider->suggest( '', 'en', $runtime ), 'Before typing enabled.' );
$queries = get_num_queries();
$provider->suggest( 'Child', 'en', $runtime );
$delta = get_num_queries() - $queries;
xfacets_true( $delta < 8, 'Repeated typing reuses eligibility: ' . $delta . ' queries.' );
$new = wp_insert_term( 'Alpha New', 'product_cat' );
$new_product = xft277_product( 'New', array( $new['term_id'] ) );
xfacets_count( 3, $provider->suggest( 'Alpha', 'en', $runtime )[0]['items'], 'New eligible term appears without resaving configuration.' );
$new_product->set_status( 'draft' );
$new_product->save();
xfacets_count( 2, $provider->suggest( 'Alpha', 'en', $runtime )[0]['items'], 'Publication changes invalidate eligibility.' );
wp_update_term( $child['term_id'], 'product_cat', array( 'name' => 'Alpha Renamed' ) );
xfacets_same( 'Alpha Renamed', $provider->suggest( 'Renamed', 'en', $runtime )[0]['items'][0]['label'], 'Term edits invalidate labels.' );
$p = new WC_Product_Simple( $p->get_id() );
$p->set_category_ids( array( $parent['term_id'] ) );
$p->save();
xfacets_count( 1, $provider->suggest( 'Alpha', 'en', $runtime )[0]['items'], 'Removing an assignment makes an empty term disappear.' );
$p = new WC_Product_Simple( $p->get_id() );
$p->set_category_ids( array( $parent['term_id'], $child['term_id'] ) );
$p->save();
$new_product = new WC_Product_Simple( $new_product->get_id() );
$new_product->set_status( 'publish' );
$new_product->save();
xfacets_count( 3, $provider->suggest( 'Alpha', 'en', $runtime )[0]['items'], 'Restoring eligibility appears automatically.' );
wp_delete_term( $new['term_id'], 'product_cat' );
xfacets_count( 2, $provider->suggest( 'Alpha', 'en', $runtime )[0]['items'], 'Deleting an eligible term invalidates suggestions.' );
update_option( 'woocommerce_hide_out_of_stock_items', 'no' );
xfacets_count( 2, $provider->suggest( 'Alpha', 'en', $runtime )[0]['items'], 'Stock policy preserves eligible suggestions without totals.' );
$runtime['taxonomy_groups'][0]['show_on_focus'] = false;
xfacets_same( array(), $provider->suggest( '', 'en', $runtime ), 'Before typing disabled.' );
$runtime['taxonomy_groups'][0]['limit'] = 1;
xfacets_count( 1, $provider->suggest( 'Alpha', 'en', $runtime )[0]['items'], 'Per-group limit.' );
$runtime['taxonomy_groups'][0]['enabled'] = false;
xfacets_same( array(), $provider->suggest( 'Alpha', 'en', $runtime ), 'Disabled groups hidden.' );
xfacets_same( array(), $provider->suggest( 'Empty', 'en', xfacets_get_search_bar_runtime_config() ), 'Empty groups hidden.' );
// Exercise the published facet model and fresh filtered URL.
$facet = new \XFacets\Models\Facets\XFacets_Facet();
$facet->set_title( 'Category' ); $facet->set_slug( 'category' ); $facet->set_type( 'refinement_list' );
$facet->set_source( 'taxonomy' ); $facet->set_source_value( 'product_cat' );
$facet->set_form_id( xfacets_get_site_filter_form_id() ); $facet->set_include_descendants( true ); $facet->save();
wp_update_post( array( 'ID' => $facet->get_id(), 'post_status' => 'publish' ) );
$group['destination'] = 'filtered'; $group['facet_id'] = (int) $facet->get_id();
$settings['taxonomy_groups'] = array( $group );
xfacets_false( is_wp_error( $repository->save_search_bar( $settings ) ), 'Mapped filter validated.' );
$_GET = array( 'xfacets_q' => 'stale', 'f_other' => 'old', 'f_page' => 5 );
$url = $provider->suggest( 'Alpha', 'en', xfacets_get_search_bar_runtime_config() )[0]['items'][0]['url'];
parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $params );
xfacets_same( 'alpha', $params['f_category'], 'Correct mapped facet value.' );
xfacets_false( isset( $params['xfacets_q'], $params['f_other'], $params['f_page'] ), 'Fresh destination ignores request state.' );
$group['facet_id'] = 999999;
xfacets_true( is_wp_error( XFacets_Search_Taxonomy_Groups::normalize( array( $group ) ) ), 'Invalid mapping rejected.' );
// Same attribution seam as indexing; wrong-language products cannot make a term eligible.
add_filter( 'xfacets_catalog_product_languages', static function ( $value, $id ) use ( $p ) { return $id === $p->get_id() ? 'de' : $value; }, 10, 2 );
XFacets_Search_Taxonomy_Cache::invalidate();
xfacets_count( 2, $provider->suggest( 'Alpha', 'en', xfacets_get_search_bar_runtime_config() )[0]['items'], 'Remaining in-stock-policy eligible product keeps parent and child available.' );
add_filter( 'xfacets_search_bar_taxonomy_destination_url', static function ( $url, $term, $group, $language ) { return home_url( '/' . $language . '/cat/' . $term->slug . '/' ); }, 10, 4 );
$url = $provider->suggest( 'Alpha', 'en', xfacets_get_search_bar_runtime_config() )[0]['items'][0]['url'];
xfacets_contains( '/en/cat/alpha/', $url, 'Supported custom route receives language.' );
$request = new WP_REST_Request( 'GET', '/xfacets/v1/search/suggest' );
$request->set_param( 'q', 'Alpha' );
add_filter( 'xfacets_search_bar_is_available', '__return_false', PHP_INT_MAX );
$response = XFacets_REST_Autosuggest_Controller::instance()->get_suggestions( $request );
xfacets_same( 503, $response->get_status(), 'Local taxonomy terms do not bypass availability.' );
WP_CLI::success( 'XFT-277 configuration/provider/navigation/eligibility/cache assertions passed; warm query delta=' . $delta );

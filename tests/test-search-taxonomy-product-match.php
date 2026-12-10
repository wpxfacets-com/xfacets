<?php
/** Product-derived taxonomy suggestions through the public provider. */
require_once __DIR__ . '/lib/assertions.php';

define( 'ABSPATH', __DIR__ );
class WP_Error {}

function __( $value, $domain = '' ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function xfacets_get_catalog_language_adapter() { return 'polylang'; }
function xfacets_get_catalog_product_languages( $id, $adapter ) { return $GLOBALS['languages'][ $id ] ?? array( 'en' ); }
function xfacets_normalize_catalog_language( $value ) { return strtolower( $value ); }
function wc_get_product_id_by_sku( $query ) { return $GLOBALS['skus'][ strtolower( $query ) ] ?? 0; }
function get_option( $name ) { return 'default_product_cat' === $name ? 99 : 'yes'; }
function get_post_field( $name, $id, $context ) { return $GLOBALS['passwords'][ $id ] ?? ''; }
function pll_is_translated_taxonomy( $taxonomy ) { return $GLOBALS['translated_categories']; }
function pll_get_term_language( $id, $field ) { return $GLOBALS['term_languages'][ $id ] ?? 'en'; }
function get_the_terms( $id, $taxonomy ) { return $GLOBALS['categories'][ $id ] ?? false; }
function get_ancestors( $id, $taxonomy, $type ) { return $GLOBALS['ancestors'][ $id ] ?? array(); }
function get_term_link( $term ) { return 'https://example.test/product-category/' . $term->slug . '/'; }
function apply_filters( $hook, $url, $term, $group, $language ) {
	xfacets_same( 'xfacets_search_bar_taxonomy_destination_url', $hook, 'The supported hook supplies the site destination.' );
	xfacets_same( 'archive', $group['destination'], 'A site without category groups uses the archive resolver.' );
	return $GLOBALS['route'] ? $GLOBALS['route'] . $term->slug . '/' : $url;
}
function esc_url_raw( $url, $protocols ) { return $url; }

function wc_get_product( $id ) {
	$GLOBALS['reads'][] = $id;
	$row = $GLOBALS['products'][ $id ] ?? null;
	return $row ? new class( $row ) {
		public function __construct( private array $row ) {}
		public function get_name() { return $this->row['title']; }
		public function get_sku() { return $this->row['sku'] ?? ''; }
		public function get_parent_id() { return 0; }
		public function get_status() { return 'publish'; }
		public function get_catalog_visibility() { return $this->row['visibility'] ?? 'visible'; }
		public function is_in_stock() { return $this->row['stock'] ?? true; }
	} : false;
}

require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-taxonomy-destination.php';
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-taxonomy-provider.php';

function product_match_term( $id, $name, $slug ) {
	return (object) array( 'term_id' => $id, 'name' => $name, 'slug' => $slug, 'taxonomy' => 'product_cat' );
}

function product_match_fixture() {
	$GLOBALS['ancestors'] = array( 3 => array( 2, 1 ), 2 => array( 1 ), 4 => array( 2, 1 ) );
	$GLOBALS['categories'] = array(
		10 => array(
			product_match_term( 99, 'Uncategorized', 'uncategorized' ),
			product_match_term( 2, 'Cartridges', 'cartridges' ),
			product_match_term( 3, 'Single Lever', 'single-lever' ),
		),
		11 => array( product_match_term( 4, 'Diverters', 'diverters' ) ),
	);
	$GLOBALS['products'] = array(
		10 => array( 'id' => 10, 'title' => 'Single Lever Cartridge Fits Moen 1222 Posi Temp', 'sku' => 'FK-10' ),
		11 => array( 'id' => 11, 'title' => 'Adapter for Moen 1222A', 'sku' => 'FK-11' ),
	);
	$GLOBALS['skus'] = array( 'fk-10' => 10, 'fk-11' => 11 );
	$GLOBALS['languages'] = array();
	$GLOBALS['term_languages'] = array();
	$GLOBALS['translated_categories'] = false;
	$GLOBALS['passwords'] = array();
	$GLOBALS['reads'] = array();
	$GLOBALS['route'] = 'https://example.test/cat/';
}

function product_match_suggestions( $query, $language = 'en' ) {
	return ( new XFacets_Search_Taxonomy_Provider() )->suggest(
		$query,
		$language,
		array( 'minimum_characters' => 3 ),
		array_reverse( array_values( $GLOBALS['products'] ) )
	);
}

$tests = array();
$tests['model_returns_one_deepest_count_free_category_via_site_route'] = static function () {
	product_match_fixture();
	xfacets_same(
		array(
			array(
				'id' => 'matched-product-category',
				'title' => 'Category for this match',
				'items' => array(
					array(
						'term_id' => 3, 'label' => 'Single Lever', 'kind' => 'taxonomy',
						'taxonomy' => 'product_cat', 'url' => 'https://example.test/cat/single-lever/',
					),
				),
			),
		),
		product_match_suggestions( 'moen 1222' ),
		'A broad/fuzzy top row does not supply the matched category.'
	);
	xfacets_same( array( 10 ), $GLOBALS['reads'], 'Only the eligible title candidate was hydrated.' );
};
$tests['zero_generic_prefix_and_wrong_model_emit_no_category'] = static function () {
	product_match_fixture();
	foreach ( array( '', 'moen', 'moen 122', 'moen 1223' ) as $query ) {
		xfacets_same( array(), product_match_suggestions( $query ), 'No category for query ' . $query );
	}
	xfacets_same( array(), $GLOBALS['reads'], 'Unqualified queries hydrate no products.' );
};
$tests['ambiguous_matches_are_suppressed_and_sku_gets_priority'] = static function () {
	product_match_fixture();
	$GLOBALS['products'][11]['title'] = 'Adapter for Moen 1222';
	xfacets_same( array(), product_match_suggestions( 'Moen 1222' ), 'Different categories suppress the group.' );
	$GLOBALS['products'][10]['sku'] = 'Moen 1222';
	$GLOBALS['skus']['moen 1222'] = 10;
	$groups = product_match_suggestions( 'Moen 1222' );
	xfacets_same( 3, $groups[0]['items'][0]['term_id'] ?? 0, 'An exact SKU is stronger than a title match.' );
	$GLOBALS['route'] = '';
	$groups = product_match_suggestions( 'FK-11' );
	xfacets_same( 'https://example.test/product-category/diverters/', $groups[0]['items'][0]['url'] ?? '', 'Archive works without the site hook.' );
};
$tests['foreign_language_categories_do_not_override_the_local_term'] = static function () {
	product_match_fixture();
	$GLOBALS['translated_categories'] = true;
	$GLOBALS['term_languages'][4] = 'de';
	$GLOBALS['ancestors'][4] = array( 3, 2, 1 );
	$GLOBALS['categories'][10][] = product_match_term( 4, 'Foreign category', 'foreign-category' );

	$groups = product_match_suggestions( 'FK-10' );
	xfacets_same( 3, $groups[0]['items'][0]['term_id'] ?? 0, 'A deeper category from another language is excluded.' );
};
$tests['equally_specific_categories_and_ineligible_products_are_omitted'] = static function () {
	product_match_fixture();
	$GLOBALS['categories'][10][] = product_match_term( 4, 'Diverters', 'diverters' );
	xfacets_same( array(), product_match_suggestions( 'FK-10' ), 'Two equally deep categories are ambiguous.' );

	product_match_fixture();
	$GLOBALS['languages'][10] = array( 'de' );
	xfacets_same( array(), product_match_suggestions( 'FK-10' ), 'Cross-language suggestions are omitted.' );
	xfacets_count( 1, product_match_suggestions( 'FK-10', 'de' ), 'The correct language can use the match.' );

	product_match_fixture();
	$GLOBALS['products'][10]['visibility'] = 'search';
	xfacets_same( array(), product_match_suggestions( 'FK-10' ), 'Search-only products are absent from category browsing.' );

	product_match_fixture();
	$GLOBALS['products'][10]['stock'] = false;
	xfacets_same( array(), product_match_suggestions( 'FK-10' ), 'The store hides out-of-stock products.' );
};
exit( xfacets_run( $tests, 'matched product category' ) );

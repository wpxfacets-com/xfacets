<?php
/**
 * Product indexing batch cache-priming regression checks:
 * verifies `XFacets_Product_Indexable::prepare_gateway_documents()` primes parent posts,
 * published variations, thumbnails and `term_order` rows in batch, loads each parent product
 * through `wc_get_product()` once, and resets batch-scoped Search Bar field caching after finish.
 *
 * Run with: php tests/test-index-batch-priming.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
require_once __DIR__ . '/lib/assertions.php';
require_once __DIR__ . '/lib/wp-sanitize-stubs.php';
require_once __DIR__ . '/lib/class-wpdb-sqlite-stub.php';

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

final class WP_Post {
	public int $ID;
	public int $post_parent = 0;
	public int $post_author = 0;
	public string $post_date = '2026-12-23 10:00:00';
	public string $post_date_gmt = '2026-12-23 10:00:00';
	public string $post_title;
	public string $post_excerpt = '';
	public string $post_content = '';
	public string $post_status = 'publish';
	public string $post_name;
	public string $post_modified = '2026-12-23 10:00:00';
	public string $post_modified_gmt = '2026-12-23 10:00:00';
	public string $post_type = 'product';
	public string $post_mime_type = '';
	public int $comment_count = 0;
	public string $comment_status = 'closed';
	public int $menu_order = 0;
	public string $guid = 'https://synthetic.test/product';
	public string $post_password = '';

	public function __construct( int $id, string $title ) {
		$this->ID         = $id;
		$this->post_title = $title;
		$this->post_name  = 'product-' . $id;
	}
}

class WC_Product {
	protected int $id;
	protected string $type;
	/** @var int[] */
	protected array $children;

	/** @param int[] $children */
	public function __construct( int $id, string $type = 'simple', array $children = array() ) {
		$this->id       = $id;
		$this->type     = $type;
		$this->children = $children;
	}

	public function get_id(): int { return $this->id; }
	public function get_type(): string { return $this->type; }
	public function is_type( string $type ): bool { return $this->type === $type; }
	public function get_status(): string { return 'publish'; }
	public function get_sku(): string { return 'SKU-' . $this->id; }
	public function is_on_sale(): bool { return false; }
	public function get_price(): string { return '49.90'; }
	public function get_regular_price(): string { return '49.90'; }
	public function get_sale_price(): string { return ''; }
	public function get_stock_status(): string { return 'instock'; }
	public function is_in_stock(): bool { return true; }
	public function get_catalog_visibility(): string { return 'visible'; }
	/** @return int[] */
	public function get_children(): array { return $this->children; }
}

final class WC_Product_Variation extends WC_Product {
	public function __construct( int $id ) {
		parent::__construct( $id, 'variation' );
	}

	public function get_menu_order(): int { return 0; }
	public function variation_is_visible(): bool { return true; }
	public function is_purchasable(): bool { return true; }
	public function is_virtual(): bool { return false; }
	public function is_downloadable(): bool { return false; }
	public function is_sold_individually(): bool { return false; }
	public function get_image_id(): int { return 0; }
	public function get_tax_class(): string { return ''; }
	/** @return array<string, string> */
	public function get_variation_attributes( bool $with_prefix = true ): array { return array( 'pa_color' => 'black' ); }
	public function get_date_on_sale_from() { return null; }
	public function get_date_on_sale_to() { return null; }
	public function get_manage_stock(): bool { return false; }
	public function get_stock_quantity() { return null; }
	public function get_backorders(): string { return 'no'; }
	public function backorders_allowed(): bool { return false; }
	public function get_weight(): string { return ''; }
	public function get_shipping_class_id(): int { return 0; }
	public function get_shipping_class(): string { return ''; }
	public function get_length(): string { return ''; }
	public function get_width(): string { return ''; }
	public function get_height(): string { return ''; }
}

final class XFacets_Batch_Priming_WPDB extends WPDB_SQLite_Stub {
	public $posts              = 'wp_posts';
	public $term_relationships = 'wp_term_relationships';
	/** @var string[] */
	public array $log = array();

	public function get_results( $sql, $output = null ) {
		$this->log[] = (string) $sql;
		return parent::get_results( $sql, $output );
	}

	public function get_col( $sql ) {
		$this->log[] = (string) $sql;
		return array_map( static fn( $row ) => reset( $row ), parent::get_results( $sql ) );
	}
}

$GLOBALS['batch_priming'] = array(
	'posts'           => array(),
	'products'        => array(),
	'thumbs'          => array(),
	'cache'           => array(),
	'primed_calls'    => array(),
	'wc_get_calls'    => array(),
	'terms_by_post'   => array(),
);

function _prime_post_caches( $ids, $update_term_cache = true, $update_meta_cache = true ) {
	$GLOBALS['batch_priming']['primed_calls'][] = array(
		'ids'   => array_values( array_map( 'intval', (array) $ids ) ),
		'terms' => (bool) $update_term_cache,
		'meta'  => (bool) $update_meta_cache,
	);
}
function get_post( $id ) { return $GLOBALS['batch_priming']['posts'][ (int) $id ] ?? null; }
function wc_get_product( $id ) {
	$id = (int) $id;
	$GLOBALS['batch_priming']['wc_get_calls'][ $id ] = ( $GLOBALS['batch_priming']['wc_get_calls'][ $id ] ?? 0 ) + 1;
	return $GLOBALS['batch_priming']['products'][ $id ] ?? false;
}
function wc_clean( $value ) { return trim( (string) $value ); }
function get_userdata( $id ) { return false; }
function get_permalink( $id ) { return 'https://synthetic.test/product/' . (int) $id; }
function get_post_meta( $id, $key = '', $single = false ) { return '' === $key ? array() : ''; }
function get_post_thumbnail_id( $post ) {
	$id = is_object( $post ) ? (int) $post->ID : (int) $post;
	return $GLOBALS['batch_priming']['thumbs'][ $id ] ?? 0;
}
function wp_get_attachment_image_src( $id, $size ) { return array( 'https://synthetic.test/img/' . (int) $id . '.jpg', 300, 300 ); }
function get_object_taxonomies( $type, $output ) {
	return array( new WP_Taxonomy( 'product_brand' ) );
}
function taxonomy_exists( $name ) { return 'product_brand' === $name; }
function get_the_terms( $post_id, $taxonomy ) { return $GLOBALS['batch_priming']['terms_by_post'][ (int) $post_id ] ?? false; }
function get_term( $term_id, $taxonomy ) { return false; }
function wp_cache_get( $key, $group = '' ) { return $GLOBALS['batch_priming']['cache'][ $group . ':' . $key ] ?? false; }
function wp_cache_set( $key, $value, $group = '' ) {
	$GLOBALS['batch_priming']['cache'][ $group . ':' . $key ] = $value;
	return true;
}
function date_i18n( $format, $timestamp ) { return gmdate( $format, $timestamp ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_list_pluck( $rows, $field ) { return array_map( static fn( $row ) => is_object( $row ) ? $row->$field : $row[ $field ], $rows ); }
function is_wp_error( $value ) { return false; }
function apply_filters( $name, $value ) { return $value; }

class WP_Taxonomy {
	public string $name;
	public bool $public = true;
	public bool $publicly_queryable = true;
	public function __construct( string $name ) { $this->name = $name; }
}

require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-indexable.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-indexable.php';

$wpdb = new XFacets_Batch_Priming_WPDB();
$wpdb->query( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_parent INTEGER )' );
$wpdb->query( 'CREATE TABLE wp_term_relationships ( object_id INTEGER, term_taxonomy_id INTEGER, term_order INTEGER )' );
foreach ( array(
	array( 10, 'product', 'publish', 0 ),
	array( 11, 'product', 'publish', 0 ),
	array( 12, 'product', 'publish', 0 ),
	array( 101, 'product_variation', 'publish', 10 ),
	array( 102, 'product_variation', 'publish', 10 ),
	array( 103, 'product_variation', 'draft', 10 ),
) as list( $id, $type, $status, $parent ) ) {
	$wpdb->insert( 'wp_posts', array( 'ID' => $id, 'post_type' => $type, 'post_status' => $status, 'post_parent' => $parent ) );
}
foreach ( array(
	array( 10, 500, 2 ),
	array( 11, 500, 7 ),
) as list( $oid, $tt_id, $ord ) ) {
	$wpdb->insert( 'wp_term_relationships', array( 'object_id' => $oid, 'term_taxonomy_id' => $tt_id, 'term_order' => $ord ) );
}
$GLOBALS['wpdb'] = $wpdb;

// Override taxonomy stub to return a real WP_Taxonomy instance so get_indexable_post_taxonomies accepts it.
$GLOBALS['batch_priming']['posts'] = array(
	10 => new WP_Post( 10, 'Variable Jacket' ),
	11 => new WP_Post( 11, 'Simple Shirt' ),
	12 => new WP_Post( 12, 'Simple Hat' ),
);
$GLOBALS['batch_priming']['products'] = array(
	10  => new WC_Product( 10, 'variable', array( 101, 102 ) ),
	11  => new WC_Product( 11, 'simple' ),
	12  => new WC_Product( 12, 'simple' ),
	101 => new WC_Product_Variation( 101 ),
	102 => new WC_Product_Variation( 102 ),
);
$GLOBALS['batch_priming']['thumbs'] = array( 10 => 901, 11 => 902 );

$brand_term = (object) array(
	'term_id'          => 500,
	'slug'             => 'acme',
	'name'             => 'Acme',
	'parent'           => 0,
	'term_taxonomy_id' => 500,
);
$GLOBALS['batch_priming']['terms_by_post'] = array(
	10 => array( $brand_term ),
	11 => array( $brand_term ),
);

$tests = array(
	'prepare_gateway_documents primes parents, variations, thumbnails and term_order in batch without duplicate parent wc_get_product or search-bar field reads' => static function (): void {
		$repo = new class() {
			public int $calls  = 0;
			public array $rows = array();
			public function get_search_bar_fields(): array {
				++$this->calls;
				return $this->rows;
			}
		};

		$indexable = new \XFacets\Indexables\XFacets_Product_Indexable( $repo );
		$GLOBALS['wpdb']->log = array();
		$GLOBALS['batch_priming']['primed_calls'] = array();
		$GLOBALS['batch_priming']['wc_get_calls'] = array();
		$GLOBALS['batch_priming']['cache']        = array();

		$docs = $indexable->prepare_gateway_documents( array( 10, 11, 12 ) );

		xfacets_count( 3, $docs, 'Expected three prepared documents.' );
		xfacets_same( 2, $docs[0]['document']['children_count'], 'Published variations of product 10 must be prepared.' );
		xfacets_same( 1, $repo->calls, 'Search Bar fields must be read once per batch, not once per product.' );

		// Parent products loaded once via wc_get_product(), never duplicated by prepare_children().
		xfacets_same( 1, $GLOBALS['batch_priming']['wc_get_calls'][10] ?? 0, 'Parent product 10 was loaded more than once.' );
		xfacets_same( 1, $GLOBALS['batch_priming']['wc_get_calls'][11] ?? 0, 'Parent product 11 was loaded more than once.' );
		xfacets_same( 1, $GLOBALS['batch_priming']['wc_get_calls'][12] ?? 0, 'Parent product 12 was loaded more than once.' );

		// Published variations (101, 102 — not draft 103) and thumbnails (901, 902) were primed in batch.
		$primed_id_sets = array_map( static fn( $c ) => $c['ids'], $GLOBALS['batch_priming']['primed_calls'] );
		xfacets_true( in_array( array( 10, 11, 12 ), $primed_id_sets, true ), 'Parent batch was not primed.' );
		xfacets_true( in_array( array( 101, 102 ), $primed_id_sets, true ), 'Published variations were not primed in batch.' );
		xfacets_true( in_array( array( 901, 902 ), $primed_id_sets, true ), 'Thumbnails were not primed in batch.' );

		// Batch term_order preload must execute one IN (...) query and zero per-product object_id = %d queries.
		$term_order_queries = array_values(
			array_filter(
				$GLOBALS['wpdb']->log,
				static fn( $sql ) => str_contains( (string) $sql, 'term_relationships' )
			)
		);
		xfacets_count( 1, $term_order_queries, 'term_order must be preloaded in one batch query per chunk.' );
		xfacets_contains( 'object_id IN', $term_order_queries[0], 'term_order preload did not use a batch IN clause.' );
		xfacets_same( array( 500 => 2 ), wp_cache_get( 'xfacets_term_order_10', 'xfacets' ), 'Cached term_order for product 10 mismatch.' );
		xfacets_same( array( 500 => 7 ), wp_cache_get( 'xfacets_term_order_11', 'xfacets' ), 'Cached term_order for product 11 mismatch.' );
		xfacets_same( array(), wp_cache_get( 'xfacets_term_order_12', 'xfacets' ), 'Product without terms should cache an empty map.' );

		// Batch search-bar cache must reset after the batch finishes so later config updates take effect.
		$repo->rows = array(
			array(
				'source'       => 'meta_field',
				'source_value' => '_sku',
			),
		);
		$docs2 = $indexable->prepare_gateway_documents( array( 11 ) );
		xfacets_same( 2, $repo->calls, 'Batch-scoped Search Bar field cache must reset between calls.' );
		$suggest_inputs = array_column( $docs2[0]['document']['search_suggest'], 'input' );
		xfacets_true( in_array( 'SKU-11', $suggest_inputs, true ), 'Updated Search Bar fields were not picked up on the next batch.' );
	},
);

xfacets_run( $tests, 'product index batch priming' );

<?php
/**
 * Opt-in variation-level product attribute and stock matching (`match_variations`):
 *
 * 1. Default-off invariant: when disabled, managed ES DSL and WordPress SQL fallback emit no
 *    nested variation filters/aggregations and preserve legacy parent-level matching.
 * 2. Managed ES Query DSL & Budget: verifies `post_filter`, disjunctive per-facet aggs,
 *    disjoint direct+nested aggregation branches, stock filter agg, `remap_es_buckets()`, and
 *    full compliance with `XFacets_Query_DSL_Budget::check()`.
 * 3. WordPress SQL fallback parity: runs real `XFacets_WP_Query::query()` and real facet
 *    builders against an in-memory SQLite WordPress catalog covering simple products, valid
 *    variations, cross-variation traps, wildcard ("Any value") variations without double-counting,
 *    disabled/private variations, non-variation parent attributes, WooCommerce's
 *    `woocommerce_hide_out_of_stock_items` option, and product-level exclusions.
 *
 * Run with: php tests/test-search-variation-matching.php
 *
 * @package XFacets/Tests
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

class WC_Data {}

$GLOBALS['xf_options'] = array(
	'woocommerce_hide_out_of_stock_items' => 'no',
);

function xfacets_get_facet_prefix() {
	return 'f_';
}

function get_query_var( $name ) {
	return null;
}

function wp_unslash( $value ) {
	return $value;
}

function apply_filters( $hook, $value ) {
	return $value;
}

function has_filter( $hook ) {
	return false;
}

function is_wp_error( $value ) {
	return false;
}

function absint( $value ) {
	return abs( (int) $value );
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['xf_options'] ) ? $GLOBALS['xf_options'][ $name ] : $default;
}

function wp_list_pluck( $rows, $field ) {
	return array_map( static fn( $row ) => is_object( $row ) ? $row->$field : $row[ $field ], $rows );
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function xfacets_get_current_catalog_language_context() {
	return array(
		'adapter'           => 'site',
		'language'          => 'en',
		'provider_language' => 'en',
	);
}

function wc_get_product_visibility_term_ids() {
	return array(
		'exclude-from-catalog' => 100,
		'exclude-from-search'  => 0,
		'outofstock'           => 102,
		'featured'             => 101,
	);
}

function wc_get_product_ids_on_sale() {
	return array();
}

function wp_get_post_parent_id( $id ) {
	return 0;
}

function get_term_by( $field, $value, $taxonomy ) {
	global $wpdb;
	$row = $wpdb->get_row(
		$wpdb->prepare(
			'SELECT t.term_id, tt.term_taxonomy_id FROM wp_terms t JOIN wp_term_taxonomy tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy = %s',
			$value,
			$taxonomy
		)
	);
	return $row ?: false;
}

function get_terms( $args ) {
	return array();
}

require_once __DIR__ . '/lib/assertions.php';
require_once __DIR__ . '/lib/class-wpdb-sqlite-stub.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-type.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source-value.php';
require_once dirname( __DIR__ ) . '/includes/models/facets/class-xfacets-facet.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostic-event.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostics.php';
require_once dirname( __DIR__ ) . '/includes/mappings/xfacets-map-functions.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-query-dsl-budget.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-query-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-variation-query-helper.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-query-builder.php';

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'XFacets\\Indexables\\Builders\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = dirname( __DIR__ ) . '/includes/indexables/builders/class-' . str_replace( '_', '-', strtolower( substr( $class, strlen( $prefix ) ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once dirname( __DIR__ ) . '/includes/cacheserver/class-xfacets-wp-query.php';

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Indexables\XFacets_Product_Query_Builder;
use XFacets\Indexables\XFacets_Variation_Query_Helper;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;
use XFacets\Models\Facets\XFacets_Facet;

/** `$wpdb` rows as objects accepting MySQL's `BINARY` operator on SQLite. */
class XFacets_Variation_WPDB extends WPDB_SQLite_Stub {
	public $posts                  = 'wp_posts';
	public $postmeta               = 'wp_postmeta';
	public $terms                  = 'wp_terms';
	public $term_taxonomy          = 'wp_term_taxonomy';
	public $term_relationships     = 'wp_term_relationships';
	public $wc_product_meta_lookup = 'wp_wc_product_meta_lookup';

	public function get_results( $sql, $output = null ) {
		return array_map(
			static fn( $row ) => (object) ( $row + array_change_key_case( $row ) ),
			parent::get_results( self::sqlite( $sql ) )
		);
	}

	public function query( $sql ) {
		return parent::query( self::sqlite( $sql ) );
	}

	public function get_row( $sql, $output = null ) {
		$rows = $this->get_results( $sql );
		return $rows ? $rows[0] : null;
	}

	public function get_var( $sql ) {
		$rows = parent::get_results( self::sqlite( $sql ) );
		return $rows ? reset( $rows[0] ) : null;
	}

	private static function sqlite( $sql ) {
		return preg_replace( '/\bBINARY\s+(?=[a-z_(])/i', '', $sql );
	}
}

$wpdb = new XFacets_Variation_WPDB();
$GLOBALS['wpdb'] = $wpdb;

/**
 * Install a 7-product WooCommerce catalog covering simple, valid variable, cross-variation trap,
 * wildcard ("Any Size"), disabled variation, simple out-of-stock, and multi-color variable cases.
 */
function xft_var_install_catalog(): void {
	global $wpdb;

	$wpdb->query( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_parent INTEGER DEFAULT 0, post_title TEXT DEFAULT "", post_password TEXT DEFAULT "", post_date TEXT DEFAULT "2026-01-01 00:00:00", post_modified TEXT DEFAULT "2026-01-01 00:00:00", menu_order INTEGER DEFAULT 0 )' );
	$wpdb->query( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$wpdb->query( 'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, slug TEXT, name TEXT )' );
	$wpdb->query( 'CREATE TABLE wp_term_taxonomy ( term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT, parent INTEGER DEFAULT 0, count INTEGER DEFAULT 0 )' );
	$wpdb->query( 'CREATE TABLE wp_term_relationships ( object_id INTEGER, term_taxonomy_id INTEGER )' );
	$wpdb->query( 'CREATE TABLE wp_wc_product_meta_lookup ( product_id INTEGER PRIMARY KEY, min_price REAL DEFAULT 10, max_price REAL DEFAULT 10, total_sales INTEGER DEFAULT 0, average_rating REAL DEFAULT 0, rating_count INTEGER DEFAULT 0 )' );

	$terms = array(
		10 => array( 'pa_color', 'black' ),
		11 => array( 'pa_color', 'white' ),
		20 => array( 'pa_size', 's' ),
		21 => array( 'pa_size', 'm' ),
		22 => array( 'pa_size', 'l' ),
		30 => array( 'pa_material', 'cotton' ),
		31 => array( 'pa_material', 'wool' ),
		40 => array( 'product_brand', 'acme' ),
		41 => array( 'product_brand', 'zeta' ),
		102 => array( 'product_visibility', 'outofstock' ),
	);
	foreach ( $terms as $id => list( $tax, $slug ) ) {
		$wpdb->insert( 'wp_terms', array( 'term_id' => $id, 'slug' => $slug, 'name' => ucfirst( $slug ) ) );
		$wpdb->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => $id, 'term_id' => $id, 'taxonomy' => $tax, 'parent' => 0, 'count' => 1 ) );
	}

	$add_product = static function ( int $id, array $tt_ids, string $stock_status, array $variations = array() ) use ( $wpdb ): void {
		$wpdb->insert(
			'wp_posts',
			array(
				'ID'          => $id,
				'post_type'   => 'product',
				'post_status' => 'publish',
				'post_parent' => 0,
				'post_title'  => 'Product ' . $id,
			)
		);
		$wpdb->insert( 'wp_wc_product_meta_lookup', array( 'product_id' => $id, 'min_price' => 25 + $id, 'max_price' => 25 + $id ) );
		$wpdb->insert( 'wp_postmeta', array( 'post_id' => $id, 'meta_key' => '_stock_status', 'meta_value' => $stock_status ) );
		if ( 'outofstock' === $stock_status ) {
			$tt_ids[] = 102;
		}
		foreach ( array_unique( $tt_ids ) as $tt_id ) {
			$wpdb->insert( 'wp_term_relationships', array( 'object_id' => $id, 'term_taxonomy_id' => $tt_id ) );
		}
		foreach ( $variations as $var ) {
			$wpdb->insert(
				'wp_posts',
				array(
					'ID'          => $var['id'],
					'post_type'   => 'product_variation',
					'post_status' => $var['status'] ?? 'publish',
					'post_parent' => $id,
					'post_title'  => 'Variation ' . $var['id'],
				)
			);
			$wpdb->insert( 'wp_postmeta', array( 'post_id' => $var['id'], 'meta_key' => '_stock_status', 'meta_value' => $var['stock'] ) );
			foreach ( $var['attrs'] as $meta_key => $meta_val ) {
				$wpdb->insert( 'wp_postmeta', array( 'post_id' => $var['id'], 'meta_key' => $meta_key, 'meta_value' => $meta_val ) );
			}
		}
	};

	// P1: Simple product (black, m, cotton, acme, instock).
	$add_product( 1, array( 10, 21, 30, 40 ), 'instock' );

	// P2: Valid variable (V21 black+m instock, V22 white+s instock; non-variation attr cotton, acme).
	$add_product(
		2,
		array( 10, 11, 20, 21, 30, 40 ),
		'instock',
		array(
			array( 'id' => 21, 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'black', 'attribute_pa_size' => 'm' ) ),
			array( 'id' => 22, 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'white', 'attribute_pa_size' => 's' ) ),
		)
	);

	// P3: Cross-variation trap (black+l instock, white+m instock, black+m outofstock; cotton, zeta).
	$add_product(
		3,
		array( 10, 11, 21, 22, 30, 41 ),
		'instock',
		array(
			array( 'id' => 31, 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'black', 'attribute_pa_size' => 'l' ) ),
			array( 'id' => 32, 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'white', 'attribute_pa_size' => 'm' ) ),
			array( 'id' => 33, 'stock' => 'outofstock', 'attrs' => array( 'attribute_pa_color' => 'black', 'attribute_pa_size' => 'm' ) ),
		)
	);

	// P4: Wildcard ("Any Size" '') + explicit `s` variation on parent with `s, m` (NOT `l`), wool, acme.
	$add_product(
		4,
		array( 10, 20, 21, 31, 40 ),
		'instock',
		array(
			array( 'id' => 41, 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'black', 'attribute_pa_size' => '' ) ),
			array( 'id' => 42, 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'black', 'attribute_pa_size' => 's' ) ),
		)
	);

	// P5: Disabled (private) `black+m` variation, published `white+l` variation, cotton, zeta.
	$add_product(
		5,
		array( 10, 11, 21, 22, 30, 41 ),
		'instock',
		array(
			array( 'id' => 51, 'status' => 'private', 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'black', 'attribute_pa_size' => 'm' ) ),
			array( 'id' => 52, 'status' => 'publish', 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'white', 'attribute_pa_size' => 'l' ) ),
		)
	);

	// P6: Simple out-of-stock (black, m, cotton, acme).
	$add_product( 6, array( 10, 21, 30, 40 ), 'outofstock' );

	// P7: Variable with both `black+m` and `white+m` in stock, wool, zeta.
	$add_product(
		7,
		array( 10, 11, 21, 31, 41 ),
		'instock',
		array(
			array( 'id' => 71, 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'black', 'attribute_pa_size' => 'm' ) ),
			array( 'id' => 72, 'stock' => 'instock', 'attrs' => array( 'attribute_pa_color' => 'white', 'attribute_pa_size' => 'm' ) ),
		)
	);
}

/** Minimal `XFacets_Facet` subclass carrying fixed properties without WooCommerce's `WC_Data` store. */
class XFacets_Variation_Test_Facet extends XFacets_Facet {
	private $test_slug;
	private $test_type;
	private $test_source;
	private $test_source_value;

	public function __construct( string $slug, string $source, string $source_value, array $selected = array(), array $excluded = array() ) {
		$this->test_slug                 = $slug;
		$this->test_type                 = XFacets_Enum_Facet_Type::REFINEMENT_LIST;
		$this->test_source               = $source;
		$this->test_source_value         = $source_value;
		$this->selected_values           = $selected;
		$this->selected_values_excluded  = $excluded;
	}

	public function get_slug( $context = 'view' ) {
		return $this->test_slug;
	}

	public function get_type( $context = 'view' ) {
		return $this->test_type;
	}

	public function get_source( $context = 'view' ) {
		return $this->test_source;
	}

	public function get_source_value( $context = 'view' ) {
		return $this->test_source_value;
	}

	public function get_context_source_facet( $context = 'view' ) {
		return 0;
	}
}

/** Build a product facet model for tests. */
function xft_var_facet( string $slug, string $source, string $source_value, array $selected = array(), array $excluded = array() ): XFacets_Facet {
	return new XFacets_Variation_Test_Facet( $slug, $source, $source_value, $selected, $excluded );
}

/** Build the standard 5-facet set (color, size, material, brand, stock). */
function xft_var_facets( array $selected = array(), array $excluded = array() ): array {
	return array(
		xft_var_facet( 'color', XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, 'pa_color', $selected['color'] ?? array(), $excluded['color'] ?? array() ),
		xft_var_facet( 'size', XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, 'pa_size', $selected['size'] ?? array(), $excluded['size'] ?? array() ),
		xft_var_facet( 'material', XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, 'pa_material', $selected['material'] ?? array(), $excluded['material'] ?? array() ),
		xft_var_facet( 'brand', XFacets_Enum_Facet_Source::TAXONOMY, 'product_brand', $selected['brand'] ?? array(), $excluded['brand'] ?? array() ),
		xft_var_facet( 'stock', XFacets_Enum_Facet_Source::WOOCOMMERCE, XFacets_Enum_Facet_Source_Value::STOCK, $selected['stock'] ?? array(), $excluded['stock'] ?? array() ),
	);
}

/** Execute the WordPress fallback and return sorted IDs and key=>count maps per facet. */
function xft_var_run_wp( array $facets, ?bool $match_variations ): array {
	$req                   = new XFacets_Cache_Server_Req();
	$req->facets           = $facets;
	$req->limit            = 50;
	$req->offset           = 0;
	$req->match_variations = $match_variations;

	$query = new XFacets_WP_Query( new stdClass(), new stdClass() );
	$res   = $query->query( $req );

	$ids = array_map( static fn( $item ) => (int) $item['post_id'], $res->items );
	sort( $ids );

	$buckets = array();
	foreach ( $facets as $facet ) {
		$slug             = $facet->get_slug();
		$buckets[ $slug ] = xfacets_map_cache_server_aggs_to_facet_counts( $slug, $res->aggregations );
	}

	return array(
		'count'   => (int) $res->count,
		'ids'     => $ids,
		'buckets' => $buckets,
	);
}

/** Build the managed ES query body and envelope. */
function xft_var_build_es( array $facets, ?bool $match_variations ): array {
	$req                   = new XFacets_Cache_Server_Req();
	$req->facets           = $facets;
	$req->limit            = 24;
	$req->offset           = 0;
	$req->match_variations = $match_variations;

	$builder = new XFacets_Product_Query_Builder( new stdClass(), new stdClass() );
	$builder->map_facets_to_server_req( $req );
	$builder->map_aggs_for_server( $req );
	$body = $builder->generate_query_dsl_body( $req );

	$envelope = json_encode(
		array(
			'query_contract_version' => 1,
			'mapping_version'        => 'products-v1',
			'language'               => 'en',
			'body'                   => $body,
		),
		JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
	);

	return array(
		'req'      => $req,
		'builder'  => $builder,
		'body'     => $body,
		'envelope' => $envelope,
	);
}

xft_var_install_catalog();

$tests = array(
	'default-off keeps legacy ES DSL without nested variation clauses' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'color' => array( 'black' ),
				'size'  => array( 'm' ),
				'stock' => array( 'yes' ),
			)
		);
		$es = xft_var_build_es( $facets, false );

		xfacets_false(
			isset( $es['req']->filter['bool']['must'][ XFacets_Variation_Query_Helper::FILTER_KEY ] ),
			'Disabled variation matching must not attach __xfacets_variation_match.'
		);
		xfacets_not_contains(
			'"nested"',
			$es['envelope'],
			'Disabled variation matching must not emit nested queries or aggregations.'
		);
		xfacets_not_contains(
			XFacets_Variation_Query_Helper::DIRECT_AGG_SUFFIX,
			$es['envelope'],
			'Disabled variation matching must not emit direct/variation split aggregations.'
		);
	},

	'managed ES DSL builds nested filter, disjoint aggs, stock agg and fits gateway budget' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'color' => array( 'black' ),
				'size'  => array( 'm' ),
				'stock' => array( 'yes' ),
			)
		);
		$es = xft_var_build_es( $facets, true );

		// 1. Product post_filter includes nested variation constraint.
		$var_filter = $es['req']->filter['bool']['must'][ XFacets_Variation_Query_Helper::FILTER_KEY ] ?? null;
		xfacets_true( is_array( $var_filter ), 'Variation post_filter must be present.' );
		xfacets_same( array( 'term' => array( 'children_count' => 0 ) ), $var_filter['bool']['should'][0], 'Simple products pass via children_count = 0.' );
		$nested_must = $var_filter['bool']['should'][1]['nested']['query']['bool']['must'];
		xfacets_same( array( 'term' => array( 'children.visible' => true ) ), $nested_must[0], 'Nested variation requires visible=true.' );
		xfacets_same( array( 'term' => array( 'children.purchasable' => true ) ), $nested_must[1], 'Nested variation requires purchasable=true.' );
		xfacets_same( array( 'term' => array( 'children.stock.in_stock' => true ) ), $nested_must[2], 'Nested variation requires stock.in_stock=true.' );
		xfacets_same(
			array( 'pa_color=black', 'pa_color=*' ),
			$nested_must[3]['bool']['should'][0]['terms']['children.attribute_pairs'],
			'Nested color clause matches selected value or wildcard.'
		);
		xfacets_same(
			array( 'pa_size=m', 'pa_size=*' ),
			$nested_must[4]['bool']['should'][0]['terms']['children.attribute_pairs'],
			'Nested size clause matches selected value or wildcard.'
		);

		// 2. Selected variation-scoped facets are omitted from `not_filtered` to save budget.
		$nf_aggs = $es['req']->aggs['not_filtered']['aggs'];
		xfacets_false( isset( $nf_aggs['color'] ), 'Selected color agg should not duplicate in not_filtered.' );
		xfacets_false( isset( $nf_aggs['size'] ), 'Selected size agg should not duplicate in not_filtered.' );
		xfacets_false( isset( $nf_aggs['stock'] ), 'Selected stock agg should not duplicate in not_filtered.' );
		xfacets_true( isset( $nf_aggs['brand'] ), 'Unselected non-attribute facet remains in not_filtered.' );
		xfacets_true( isset( $nf_aggs['material'], $nf_aggs['material__xf_var_direct'] ), 'Unselected attribute facet gets disjoint variation+direct aggs.' );

		// 3. Per-facet `size` agg excludes `pa_size` from its sibling variation filter, keeping `pa_color=black` + `in_stock`.
		$size_wrapper = $es['req']->aggs['size'];
		xfacets_true( isset( $size_wrapper['aggs']['size'], $size_wrapper['aggs']['size__xf_var_direct'] ), 'Per-facet size agg has disjoint branches.' );
		$size_filter_json = (string) json_encode( $size_wrapper['filter'] );
		xfacets_contains( 'pa_color=black', $size_filter_json, 'Size sibling filter keeps pa_color=black.' );
		xfacets_not_contains( 'pa_size=m', $size_filter_json, 'Size sibling filter omits pa_size=m.' );
		xfacets_contains( 'children.stock.in_stock', $size_filter_json, 'Size sibling filter keeps variation stock.' );

		// 4. Per-facet `stock` agg excludes `in_stock` from its wrapper filter and uses variation stock filter agg.
		$stock_wrapper     = $es['req']->aggs['stock'];
		$stock_filter_json = (string) json_encode( $stock_wrapper['filter'] );
		xfacets_not_contains( 'stock.in_stock', $stock_filter_json, 'Stock wrapper filter drops root and variation stock constraints.' );
		xfacets_true( isset( $stock_wrapper['aggs']['stock']['filter']['bool']['should'] ), 'Stock sub-agg uses variation-aware filter agg.' );

		// 5. Gateway Query DSL budget & policy check passes cleanly.
		$budget = XFacets_Query_DSL_Budget::check( $es['envelope'] );
		xfacets_same( true, $budget['fits'], 'Variation-matching ES envelope must fit gateway Query DSL budget: ' . json_encode( $budget ) );
		xfacets_same( '', $budget['violation'], 'Budget check must report zero violations.' );
	},

	'remap_es_buckets merges direct and nested variation counts and maps stock filter doc_count' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'color' => array( 'black' ),
				'size'  => array( 'm' ),
				'stock' => array( 'yes' ),
			)
		);
		$es = xft_var_build_es( $facets, true );

		$res               = new XFacets_Cache_Server_Res();
		$res->aggregations = array(
			'not_filtered' => array(
				'material'               => array(
					'children' => array(
						'matched' => array(
							'values' => array(
								'buckets' => array(
									array( 'key' => 'pa_material=silk', 'doc_count' => 3, 'parents' => array( 'doc_count' => 1 ) ),
									array( 'key' => 'pa_material=*', 'doc_count' => 5, 'parents' => array( 'doc_count' => 5 ) ),
								),
							),
						),
					),
				),
				'material__xf_var_direct' => array(
					'values' => array(
						'buckets' => array(
							array( 'key' => 'cotton', 'doc_count' => 2 ),
							array( 'key' => 'wool', 'doc_count' => 2 ),
						),
					),
				),
			),
			'size'         => array(
				'size'               => array(
					'children' => array(
						'matched' => array(
							'values' => array(
								'buckets' => array(
									array( 'key' => 'pa_size=m', 'doc_count' => 4, 'parents' => array( 'doc_count' => 2 ) ),
									array( 'key' => 'pa_size=l', 'doc_count' => 1, 'parents' => array( 'doc_count' => 1 ) ),
								),
							),
						),
					),
				),
				'size__xf_var_direct' => array(
					'values' => array(
						'buckets' => array(
							array( 'key' => 'm', 'doc_count' => 2 ),
							array( 'key' => 's', 'doc_count' => 1 ),
						),
					),
				),
			),
			'stock'        => array(
				'stock' => array(
					'doc_count' => 4,
				),
			),
		);

		$es['builder']->remap_es_buckets( $es['req'], $res );

		xfacets_false( isset( $res->aggregations['size']['size__xf_var_direct'] ), 'Direct helper key must be removed after merge.' );
		xfacets_same(
			array( 'm' => 4, 'l' => 1, 's' => 1 ),
			xfacets_map_cache_server_aggs_to_facet_counts( 'size', $res->aggregations ),
			'Merged size counts combine direct root and reverse_nested parent counts.'
		);
		xfacets_same(
			array( 'cotton' => 2, 'wool' => 2, 'silk' => 1 ),
			xfacets_map_cache_server_aggs_to_facet_counts( 'material', $res->aggregations ),
			'Merged material counts drop wildcard * and combine direct + nested counts.'
		);
		xfacets_same(
			array( 1 => 4 ),
			xfacets_map_cache_server_aggs_to_facet_counts( 'stock', $res->aggregations ),
			'Stock filter doc_count maps to key 1.'
		);
	},

	'WP fallback default-off preserves legacy parent-level matching including cross-variation trap' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'color' => array( 'black' ),
				'size'  => array( 'm' ),
				'stock' => array( 'yes' ),
			)
		);
		$result = xft_var_run_wp( $facets, false );

		xfacets_same( array( 1, 2, 3, 4, 5, 7 ), $result['ids'], 'Legacy mode matches parent terms (P3 trap and P5 private variation included).' );
		xfacets_same( 6, $result['count'], 'Legacy mode total hit count.' );
	},

	'WP fallback match_variations rejects cross-variation traps and disabled variations while keeping simple and wildcard hits' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'color' => array( 'black' ),
				'size'  => array( 'm' ),
				'stock' => array( 'yes' ),
			)
		);
		$result = xft_var_run_wp( $facets, true );

		// P1 (simple), P2 (V21 black+m instock), P4 (wildcard Any Size + black instock), P7 (V71 black+m instock).
		// Excluded: P3 (black+m is OOS; black+l and white+m are separate), P5 (V51 private), P6 (simple OOS).
		xfacets_same( array( 1, 2, 4, 7 ), $result['ids'], 'Exact variation-matched product IDs.' );
		xfacets_same( 4, $result['count'], 'Exact variation-matched hit count.' );

		// Sidebar counts: disjoint variation + direct root, zero double-counting on P4 wildcard+explicit.
		xfacets_same( array( 'm' => 4, 'l' => 1, 's' => 1 ), $result['buckets']['size'], 'Size counts under black + instock.' );
		xfacets_same( array( 'black' => 4, 'white' => 2 ), $result['buckets']['color'], 'Color counts under size=m + instock.' );
		xfacets_same( array( 1 => 4 ), $result['buckets']['stock'], 'Stock count under color=black + size=m.' );
		xfacets_same( array( 'cotton' => 2, 'wool' => 2 ), $result['buckets']['material'], 'Non-variation parent attribute counts across matched parents.' );
		xfacets_same( array( 'acme' => 3, 'zeta' => 1 ), $result['buckets']['brand'], 'Non-attribute taxonomy counts across matched parents.' );
	},

	'WP fallback wildcard variation does not match attribute values missing from parent product' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'color' => array( 'black' ),
				'size'  => array( 'l' ),
			)
		);
		$result = xft_var_run_wp( $facets, true );

		// Only P3 (V31 black+l). P4 has wildcard size='' but parent P4 only carries `s, m`, never `l`.
		xfacets_same( array( 3 ), $result['ids'], 'Wildcard size does not match size absent from parent.' );
		xfacets_same( 1, $result['count'], 'Exact count for black+l.' );
	},

	'WP fallback honors woocommerce_hide_out_of_stock_items automatically without explicit stock facet' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'yes';
		$facets = xft_var_facets(
			array(
				'color' => array( 'black' ),
				'size'  => array( 'm' ),
			)
		);
		$result = xft_var_run_wp( $facets, true );
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';

		xfacets_same( array( 1, 2, 4, 7 ), $result['ids'], 'Hidden OOS shop setting enforces variation-level stock.' );
		xfacets_same( array( 'm' => 4, 'l' => 1, 's' => 1 ), $result['buckets']['size'], 'Size counts reflect hidden OOS stock.' );
	},

	'WP fallback mixes variation attributes with non-variation parent attributes accurately' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'color'    => array( 'black' ),
				'material' => array( 'cotton' ),
				'stock'    => array( 'yes' ),
			)
		);
		$result = xft_var_run_wp( $facets, true );

		// P1 (simple black+cotton instock), P2 (V21 black instock + parent cotton), P3 (V31 black+l instock + parent cotton).
		xfacets_same( array( 1, 2, 3 ), $result['ids'], 'Mixed variation + parent-only attributes match exact parents.' );
		xfacets_same( 3, $result['count'], 'Exact count for black+cotton+instock.' );
	},

	'WP fallback keeps attribute exclusions product-level when match_variations is enabled' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'color' => array( 'black' ),
				'size'  => array( 'm' ),
				'stock' => array( 'yes' ),
			),
			array(
				'color' => array( 'white' ),
			)
		);
		$result = xft_var_run_wp( $facets, true );

		// P2 and P7 carry white on parent and are removed whole; P1 and P4 stay.
		xfacets_same( array( 1, 4 ), $result['ids'], 'Excluded attribute removes parent product whole.' );
		xfacets_same( 2, $result['count'], 'Exact count with exclusion.' );
	},

	'WP fallback stock-only selection counts only colors that have an in-stock variation' => function () {
		$GLOBALS['xf_options']['woocommerce_hide_out_of_stock_items'] = 'no';
		$facets = xft_var_facets(
			array(
				'stock' => array( 'yes' ),
			)
		);
		$result = xft_var_run_wp( $facets, true );

		// All 6 in-stock parents pass; P5's black variation is private so only P1, P2, P3, P4, P7 count under black (5).
		xfacets_same( array( 1, 2, 3, 4, 5, 7 ), $result['ids'], 'Stock-only selection keeps all in-stock parents.' );
		xfacets_same( array( 'black' => 5, 'white' => 4 ), $result['buckets']['color'], 'Color buckets under stock-only omit private/OOS-only color variations.' );
	},
);

xfacets_run( $tests, 'variation matching tests' );

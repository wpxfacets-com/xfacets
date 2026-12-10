<?php
/**
 * XFT-133: excluded facet values on the WordPress fallback mean what they mean on the managed
 * path — every product carrying any excluded value is removed, a product without the field is
 * kept, `0` is a value, and a facet's own exclusion does not narrow its own counts.
 *
 * The real `XFacets_WP_Query::query()` and the real builders run their SQL against a WordPress-
 * shaped SQLite schema, so the assertions are on returned product IDs, totals and buckets, not
 * on SQL text. The expected sets are the managed `must_not` semantics worked out by hand for the
 * synthetic catalogue below; the isolated WordPress/gateway fixture compares both paths on real
 * MariaDB and Elasticsearch. SQLite already compares strings byte by byte, which is what MySQL's
 * `BINARY` operator asks for, so the adapter below drops that operator; byte-exact comparison on
 * MySQL's case-insensitive collations is verified by the fixture, not here.
 *
 * Run with: php tests/test-search-wp-fallback-exclusions.php
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

class WC_Data {}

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

function get_option( $name ) {
	return 'no';
}

function wp_list_pluck( $rows, $field ) {
	return array_map( static fn( $row ) => is_object( $row ) ? $row->$field : $row[ $field ], $rows );
}

function xfacets_get_current_catalog_language_context() {
	$GLOBALS['xf_language_calls'] = ( $GLOBALS['xf_language_calls'] ?? 0 ) + 1;

	return $GLOBALS['xf_language_context'] ?? array( 'adapter' => 'site', 'language' => 'en', 'provider_language' => 'en' );
}

function wc_get_product_visibility_term_ids() {
	return array( 'exclude-from-catalog' => 100, 'exclude-from-search' => 0, 'outofstock' => 0, 'featured' => 101 );
}

function wc_get_product_ids_on_sale() {
	return $GLOBALS['xf_on_sale'];
}

function wp_get_post_parent_id( $id ) {
	return 0;
}

function get_term_by( $field, $value, $taxonomy ) {
	global $wpdb;
	$row = $wpdb->get_row(
		$wpdb->prepare(
			'SELECT t.term_id FROM wp_terms t JOIN wp_term_taxonomy tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy = %s',
			$value,
			$taxonomy
		)
	);
	return $row ?: false;
}

/** `get_terms()` for the direct children of one parent, as `id=>slug`. */
function get_terms( $args ) {
	global $wpdb;
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT t.term_id, t.slug FROM wp_terms t JOIN wp_term_taxonomy tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND tt.parent = %d ORDER BY t.slug',
			$args['taxonomy'],
			$args['parent']
		)
	);
	$children = array();
	foreach ( $rows as $row ) {
		$children[ (int) $row->term_id ] = (string) $row->slug;
	}
	return $children;
}

/**
 * `wp_get_object_terms()` as WordPress answers it: one row per term, carrying the term's
 * catalogue-wide `count`. The corrected builders count in SQL; this keeps the same file runnable
 * against sources that still read bucket counts from here, so it can show them failing.
 */
function wp_get_object_terms( $object_ids, $taxonomy, $args = array() ) {
	global $wpdb;
	$ids    = implode( ',', array_map( 'intval', (array) $object_ids ) );
	$parent = isset( $args['parent'] ) ? $wpdb->prepare( ' AND tt.parent = %d', $args['parent'] ) : '';
	$sql    = $wpdb->prepare(
		'SELECT t.term_id, t.slug, tt.count, tr.object_id FROM wp_terms t'
		. ' JOIN wp_term_taxonomy tt ON tt.term_id = t.term_id'
		. ' JOIN wp_term_relationships tr ON tr.term_taxonomy_id = tt.term_taxonomy_id'
		. " WHERE tt.taxonomy = %s AND tr.object_id IN ($ids)" . $parent,
		$taxonomy
	);
	$rows   = $wpdb->get_results( $sql );
	$unique = array();
	foreach ( $rows as $row ) {
		unset( $row->object_id );
		$unique[ $row->term_id ] = $row;
	}
	return array_values( $unique );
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
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostics.php';
require_once dirname( __DIR__ ) . '/includes/mappings/xfacets-map-functions.php';
// The plugin autoloader's builder mapping: `XFacets_Foo_Bar` → `class-xfacets-foo-bar.php`.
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

use XFacets\Indexables\Builders\XFacets_Facet_Builder_Registry;
use XFacets\Indexables\Builders\XFacets_Facet_Query_Builder;
use XFacets\Indexables\Builders\XFacets_WP_Facet_Query;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\Facets\XFacets_Facet;

/** `$wpdb` rows as objects, like WordPress returns them, accepting MySQL's `BINARY` operator. */
class XFacets_Exclusions_WPDB extends WPDB_SQLite_Stub {
	public $posts                  = 'wp_posts';
	public $postmeta               = 'wp_postmeta';
	public $terms                  = 'wp_terms';
	public $term_taxonomy          = 'wp_term_taxonomy';
	public $term_relationships     = 'wp_term_relationships';
	public $wc_product_meta_lookup = 'wp_wc_product_meta_lookup';

	/** SQLite names `p.id` after the declared `ID` column; MySQL keeps the spelling of the query. */
	public function get_results( $sql, $output = null ) {
		return array_map( static fn( $row ) => (object) ( $row + array_change_key_case( $row ) ), parent::get_results( self::sqlite( $sql ) ) );
	}

	public function query( $sql ) {
		return parent::query( self::sqlite( $sql ) );
	}

	private static function sqlite( $sql ) {
		return preg_replace( '/\bBINARY\s+(?=[a-z_(])/i', '', $sql );
	}

	public function get_row( $sql, $output = null ) {
		$rows = $this->get_results( $sql );
		return $rows ? $rows[0] : null;
	}

	public function get_var( $sql ) {
		$rows = parent::get_results( self::sqlite( $sql ) );
		return $rows ? reset( $rows[0] ) : null;
	}
}

/**
 * Synthetic catalogue. Products 1–5 are visible; 6 is hidden from the catalogue and 7 is a
 * draft, so neither may ever appear.
 *
 * | ID | brand | pa_color  | material      | fabric spec  | other                          |
 * |----|-------|-----------|---------------|--------------|--------------------------------|
 * | 1  | acme  | red, blue | cotton, wool  | linen        | on sale, in stock, featured, 4★ |
 * | 2  | acme  | red       | cotton        | silk         | out of stock, 5★                |
 * | 3  | zeta  | blue      | 0             | linen, silk  | in stock                        |
 * | 4  | 0     | —         | wool          | —            | in stock; red in `paxcolor`     |
 * | 5  | —     | —         | —             | —            | no stock status (= in stock)    |
 * | 6  | zeta  | blue      | cotton        | —            | hidden, in stock                |
 * | 7  | zeta  | —         | —             | —            | draft                           |
 */
function xf_install_catalogue() {
	$wpdb = new XFacets_Exclusions_WPDB();
	foreach ( array(
		'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT, post_parent INTEGER, post_title TEXT )',
		'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT )',
		'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, slug TEXT, name TEXT )',
		'CREATE TABLE wp_term_taxonomy ( term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT, parent INTEGER, count INTEGER )',
		'CREATE TABLE wp_term_relationships ( object_id INTEGER, term_taxonomy_id INTEGER )',
		'CREATE TABLE wp_wc_product_meta_lookup ( product_id INTEGER, min_price REAL )',
	) as $ddl ) {
		$wpdb->query( $ddl );
	}

	foreach ( array( 1 => 'Alpha', 2 => 'Beta', 3 => 'Gamma', 4 => 'Delta', 5 => 'Epsilon', 6 => 'Hidden', 7 => 'Draft' ) as $id => $title ) {
		$wpdb->insert( 'wp_posts', array( 'ID' => $id, 'post_type' => 'product', 'post_status' => 7 === $id ? 'draft' : 'publish', 'post_password' => '', 'post_parent' => 0, 'post_title' => $title ) );
	}

	// term_taxonomy_id => [ taxonomy, slug, parent term_taxonomy_id, object IDs ].
	$terms = array(
		10  => array( 'product_brand', 'acme', 0, array( 1, 2 ) ),
		11  => array( 'product_brand', 'zeta', 0, array( 3, 6, 7 ) ),
		12  => array( 'product_brand', '0', 0, array( 4 ) ),
		20  => array( 'pa_color', 'red', 0, array( 1, 2 ) ),
		21  => array( 'pa_color', 'blue', 0, array( 1, 3, 6 ) ),
		// `_` is a LIKE wildcard: `pa_color` must not match this unrelated taxonomy.
		22  => array( 'paxcolor', 'red', 0, array( 4 ) ),
		// Product 4 carries the parent term itself, which is not one of its child values.
		30  => array( 'product_specifications', 'fabric', 0, array( 4 ) ),
		31  => array( 'product_specifications', 'linen', 30, array( 1, 3 ) ),
		32  => array( 'product_specifications', 'silk', 30, array( 2, 3 ) ),
		100 => array( 'product_visibility', 'exclude-from-catalog', 0, array( 6 ) ),
		101 => array( 'product_visibility', 'featured', 0, array( 1 ) ),
		102 => array( 'product_visibility', 'rated-4', 0, array( 1 ) ),
		103 => array( 'product_visibility', 'rated-5', 0, array( 2 ) ),
	);
	foreach ( $terms as $tt_id => list( $taxonomy, $slug, $parent, $objects ) ) {
		$wpdb->insert( 'wp_terms', array( 'term_id' => $tt_id, 'slug' => $slug, 'name' => $slug ) );
		// WordPress counts every published object carrying the term, whatever is filtered.
		$published = array_diff( $objects, array( 7 ) );
		$wpdb->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => $tt_id, 'term_id' => $tt_id, 'taxonomy' => $taxonomy, 'parent' => $parent, 'count' => count( $published ) ) );
		foreach ( $objects as $object_id ) {
			$wpdb->insert( 'wp_term_relationships', array( 'object_id' => $object_id, 'term_taxonomy_id' => $tt_id ) );
		}
	}

	$meta = array(
		array( 1, 'material', 'cotton' ),
		array( 1, 'material', 'wool' ),
		array( 2, 'material', 'cotton' ),
		array( 3, 'material', '0' ),
		array( 4, 'material', 'wool' ),
		array( 6, 'material', 'cotton' ),
		array( 1, '_stock_status', 'instock' ),
		array( 2, '_stock_status', 'outofstock' ),
		array( 3, '_stock_status', 'instock' ),
		array( 4, '_stock_status', 'instock' ),
		array( 6, '_stock_status', 'instock' ),
	);
	foreach ( $meta as list( $post_id, $key, $value ) ) {
		$wpdb->insert( 'wp_postmeta', array( 'post_id' => $post_id, 'meta_key' => $key, 'meta_value' => $value ) );
	}

	$GLOBALS['wpdb']       = $wpdb;
	$GLOBALS['xf_on_sale'] = array( 1 );
}

/** A facet whose identity is fixed, so its selections are the only variable. */
class XFacets_Exclusions_Facet extends XFacets_Facet {

	private array $identity;

	public function __construct( string $slug, string $source, string $source_value, string $type = 'refinement_list', array $selected = array(), array $excluded = array() ) {
		$this->identity                 = array( $slug, $source, $source_value, $type );
		$this->selected_values          = $selected;
		$this->selected_values_excluded = $excluded;
	}

	public function get_slug( $context = 'view' ) {
		return $this->identity[0];
	}

	public function get_source( $context = 'view' ) {
		return $this->identity[1];
	}

	public function get_source_value( $context = 'view' ) {
		return $this->identity[2];
	}

	public function get_type( $context = 'view' ) {
		return $this->identity[3];
	}

	public function get_context_source_facet( $context = 'view' ) {
		return 0;
	}
}

function xf_facet( string $family, array $selected = array(), array $excluded = array() ) {
	$families = array(
		'brand'    => array( 'taxonomy', 'product_brand' ),
		'color'    => array( 'product_attribute', 'pa_color' ),
		'material' => array( 'meta_field', 'material' ),
		'fabric'   => array( 'product_specification', 'fabric' ),
		'on-sale'  => array( 'woocommerce', 'on-sale' ),
		'stock'    => array( 'woocommerce', 'stock' ),
		'favorite' => array( 'woocommerce', 'favorites' ),
		'rating'   => array( 'woocommerce', 'rating' ),
		'price'    => array( 'meta_field', '_price', 'range' ),
	);
	$family_definition = $families[ $family ];

	return new XFacets_Exclusions_Facet( $family, $family_definition[0], $family_definition[1], $family_definition[2] ?? 'refinement_list', $selected, $excluded );
}

/** Run the real fallback and return sorted IDs, total, buckets by facet and PHP diagnostics. */
function xf_fallback( array $facets ): array {
	$req         = new XFacets_Cache_Server_Req();
	$req->sort   = 'relevance-desc';
	$req->limit  = 50;
	$req->facets = $facets;

	$notices = array();
	set_error_handler(
		static function ( $number, $message ) use ( &$notices ) {
			$notices[] = $message;
			return true;
		}
	);
	try {
		$res = ( new XFacets_WP_Query( new stdClass(), new stdClass() ) )->query( $req, 'xft133-unopened' );
	} finally {
		restore_error_handler();
	}

	$ids = array_map( static fn( $item ) => (int) $item['post_id'], $res->items );
	sort( $ids );

	$buckets = array();
	foreach ( $res->aggregations['not_filtered'] ?? array() as $slug => $agg ) {
		foreach ( $agg['buckets'] as $bucket ) {
			$buckets[ $slug ][ (string) $bucket['key'] ] = (int) $bucket['doc_count'];
		}
		ksort( $buckets[ $slug ] );
	}

	return array( 'ids' => $ids, 'count' => (int) $res->count, 'buckets' => $buckets, 'notices' => $notices );
}

function xf_same_ids( array $expected, array $facets, string $message ) {
	$result = xf_fallback( $facets );
	xfacets_same( $expected, $result['ids'], $message );
	xfacets_same( count( $expected ), $result['count'], $message . ' (total count)' );
	xfacets_same( array(), $result['notices'], $message . ' (PHP diagnostics)' );
}

xf_install_catalogue();

$tests = array(
	'taxonomy: included-only baseline is unchanged' => function () {
		xf_same_ids( array( 1, 2 ), array( xf_facet( 'brand', array( 'acme' ) ) ), 'An included brand changed meaning.' );
	},

	'taxonomy: an excluded-only value removes its products and keeps products without the field' => function () {
		xf_same_ids( array( 3, 4, 5 ), array( xf_facet( 'brand', array(), array( 'acme' ) ) ), 'Excluding acme did not remove exactly products 1 and 2.' );
	},

	'taxonomy: included and excluded values on one facet are a conjunction' => function () {
		xf_same_ids( array( 1, 2 ), array( xf_facet( 'brand', array( 'acme', 'zeta' ), array( 'zeta' ) ) ), 'Include acme/zeta minus zeta is not acme.' );
		xf_same_ids( array(), array( xf_facet( 'brand', array( 'acme' ), array( 'acme' ) ) ), 'Including and excluding the same value kept products.' );
	},

	'taxonomy: multiple exclusions remove products carrying any of them' => function () {
		xf_same_ids( array( 4, 5 ), array( xf_facet( 'brand', array(), array( 'acme', 'zeta' ) ) ), 'Two excluded brands did not both apply.' );
	},

	'taxonomy: the literal value 0 is excluded like any other value' => function () {
		xf_same_ids( array( 1, 2, 3, 5 ), array( xf_facet( 'brand', array(), array( '0' ) ) ), 'Excluding brand 0 did not remove product 4.' );
	},

	'taxonomy: empty and unknown excluded values remove nothing' => function () {
		xf_same_ids( array( 1, 2, 3, 4, 5 ), array( xf_facet( 'brand', array(), array( '', '' ) ) ), 'Empty excluded values were treated as a selection.' );
		xf_same_ids( array( 1, 2, 3, 4, 5 ), array( xf_facet( 'brand', array(), array( 'nope' ) ) ), 'An unknown excluded value changed the result.' );
	},

	'attribute: a multi-valued product is removed when any of its values is excluded' => function () {
		// Product 1 is red and blue: a row-level NOT IN would keep it through its blue row.
		xf_same_ids( array( 3, 4, 5 ), array( xf_facet( 'color', array(), array( 'red' ) ) ), 'Excluding red kept a product that is also red.' );
		xf_same_ids( array( 2, 4, 5 ), array( xf_facet( 'color', array(), array( 'blue' ) ) ), 'Excluding blue kept a product that is also blue.' );
		xf_same_ids( array( 3 ), array( xf_facet( 'color', array( 'blue' ), array( 'red' ) ) ), 'Blue minus red is not product 3.' );
	},

	'attribute: a value in an unrelated taxonomy with a similar name neither matches nor excludes' => function () {
		xf_same_ids( array( 1, 2 ), array( xf_facet( 'color', array( 'red' ) ) ), 'Including pa_color red selected red in paxcolor.' );
		xf_same_ids( array( 3, 4, 5 ), array( xf_facet( 'color', array(), array( 'red' ) ) ), 'Excluding pa_color red removed a product red only in paxcolor.' );
	},

	'meta: multi-valued, missing and literal 0 values follow the managed meaning' => function () {
		xf_same_ids( array( 1, 4 ), array( xf_facet( 'material', array( 'wool' ) ) ), 'An included meta value changed meaning.' );
		xf_same_ids( array( 3, 4, 5 ), array( xf_facet( 'material', array(), array( 'cotton' ) ) ), 'Excluding cotton kept product 1 through its wool row, or dropped products without the field.' );
		xf_same_ids( array( 1, 2, 4, 5 ), array( xf_facet( 'material', array(), array( '0' ) ) ), 'Excluding material 0 did not remove exactly product 3.' );
		xf_same_ids( array( 3, 5 ), array( xf_facet( 'material', array(), array( 'cotton', 'wool' ) ) ), 'Two excluded meta values did not both apply.' );
		// The include clause and the exclusion share the facet slug; neither may replace the other.
		xf_same_ids( array( 4 ), array( xf_facet( 'material', array( 'wool' ), array( 'cotton' ) ) ), 'Wool minus cotton is not product 4.' );
	},

	'specification: a product with several child values is removed by any excluded one' => function () {
		xf_same_ids( array( 2, 4, 5 ), array( xf_facet( 'fabric', array(), array( 'linen' ) ) ), 'Excluding linen kept a product that is also linen.' );
		xf_same_ids( array( 2 ), array( xf_facet( 'fabric', array( 'silk' ), array( 'linen' ) ) ), 'Silk minus linen is not product 2.' );
	},

	'specification: an unknown parent has no children to select, remove or count' => function () {
		$missing = static fn( array $selected, array $excluded ) => new XFacets_Exclusions_Facet( 'missing', 'product_specification', 'missing', 'refinement_list', $selected, $excluded );
		// `fabric` is a top-level term carried by product 4; it is not a child of `missing`.
		xf_same_ids( array(), array( $missing( array( 'fabric' ), array() ) ), 'An unknown parent selected a top-level term.' );
		xf_same_ids( array( 1, 2, 3, 4, 5 ), array( $missing( array(), array( 'fabric' ) ) ), 'An unknown parent removed products.' );
		$result = xf_fallback( array( $missing( array(), array() ), xf_facet( 'fabric' ) ) );
		xfacets_same( null, $result['buckets']['missing'] ?? null, 'An unknown parent produced buckets.' );
		xfacets_same( array( 'linen' => 2, 'silk' => 2 ), $result['buckets']['fabric'] ?? null, 'The parent term itself was counted as a child value.' );
	},

	'specification: the managed filter and aggregation keep only the parent\'s children' => function () {
		$builder = new \XFacets\Indexables\Builders\XFacets_Product_Specification_Facet_Builder();
		$facet   = xf_facet( 'fabric', array( 'linen', 'fabric', 'nope' ), array( 'silk' ) );
		xfacets_same( array( 'terms' => array( 'post_tax.product_specifications.term_id' => array( 31 ) ) ), $builder->build_es_filter( $facet ), 'The managed inclusion did not resolve only child term IDs.' );
		xfacets_same( array( 'terms' => array( 'post_tax.product_specifications.term_id' => array( 32 ) ) ), $builder->build_es_filter_excluded( $facet ), 'The managed exclusion did not resolve only child term IDs.' );
		xfacets_same( 'post_tax.product_specifications.slug', $builder->get_es_agg_field( $facet ), 'The managed aggregation does not read the indexed taxonomy.' );
		xfacets_same( array( 'include' => array( 'linen', 'silk' ) ), $builder->get_es_agg_options( $facet ), 'The managed aggregation is not limited to the parent\'s children.' );
		$missing = new XFacets_Exclusions_Facet( 'missing', 'product_specification', 'missing', 'refinement_list', array( 'fabric' ) );
		xfacets_same( array( 'terms' => array( 'post_tax.product_specifications.term_id' => array() ) ), $builder->build_es_filter( $missing ), 'An unknown parent did not match nothing on the managed path.' );
		xfacets_same( null, $builder->get_es_agg_field( $missing ), 'An unknown parent kept a managed aggregation.' );
	},

	'on sale: an excluded-only selection removes on-sale products instead of selecting them' => function () {
		xf_same_ids( array( 1 ), array( xf_facet( 'on-sale', array( '1' ) ) ), 'The on-sale inclusion changed meaning.' );
		xf_same_ids( array( 2, 3, 4, 5 ), array( xf_facet( 'on-sale', array(), array( '1' ) ) ), 'Excluding on-sale did not remove product 1.' );
		$GLOBALS['xf_on_sale'] = array();
		try {
			xf_same_ids( array( 1, 2, 3, 4, 5 ), array( xf_facet( 'on-sale', array(), array( '1' ) ) ), 'With nothing on sale, the exclusion removed products.' );
		} finally {
			$GLOBALS['xf_on_sale'] = array( 1 );
		}
	},

	'stock and favorites: excluded-only selections remove the matching products' => function () {
		// WooCommerce reads a missing `_stock_status` as `instock`, so product 5 is in stock.
		xf_same_ids( array( 1, 3, 4, 5 ), array( xf_facet( 'stock', array( '1' ) ) ), 'The in-stock inclusion is not "anything but outofstock".' );
		xf_same_ids( array( 2 ), array( xf_facet( 'stock', array(), array( '1' ) ) ), 'Excluding in-stock did not keep only the out-of-stock product.' );
		xf_same_ids( array( 2, 3, 4, 5 ), array( xf_facet( 'favorite', array(), array( '1' ) ) ), 'Excluding featured did not remove product 1.' );
	},

	'stock: a backordered product is in stock, as is_in_stock() indexes it' => function () {
		global $wpdb;
		$wpdb->query( "UPDATE wp_postmeta SET meta_value = 'onbackorder' WHERE post_id = 3 AND meta_key = '_stock_status'" );
		try {
			xf_same_ids( array( 1, 3, 4, 5 ), array( xf_facet( 'stock', array( '1' ) ) ), 'A backordered product was not in stock.' );
			xf_same_ids( array( 2 ), array( xf_facet( 'stock', array(), array( '1' ) ) ), 'Excluding in-stock kept a backordered product.' );
			$result = xf_fallback( array( xf_facet( 'stock' ) ) );
			xfacets_same( array( '1' => 4 ), $result['buckets']['stock'] ?? null, 'The in-stock bucket did not count backordered and status-less products.' );
		} finally {
			$wpdb->query( "UPDATE wp_postmeta SET meta_value = 'instock' WHERE post_id = 3 AND meta_key = '_stock_status'" );
		}
	},

	'favorites: the featured bucket counts matched featured products' => function () {
		$result = xf_fallback( array( xf_facet( 'favorite' ), xf_facet( 'brand', array( 'acme' ) ) ) );
		xfacets_same( array( 'featured' => 1 ), $result['buckets']['favorite'] ?? null, 'Favorites had no featured bucket on the fallback.' );
		$result = xf_fallback( array( xf_facet( 'favorite' ), xf_facet( 'brand', array( 'zeta' ) ) ) );
		xfacets_same( null, $result['buckets']['favorite'] ?? null, 'A featured bucket appeared without featured products.' );
	},

	'rating, specification and favorites match their taxonomy name exactly' => function () {
		global $wpdb;
		// Underscores are LIKE wildcards; these near-names must never be read as the real taxonomies.
		foreach ( array( 40 => array( 'productXvisibility', 'rated-4' ), 41 => array( 'productXvisibility', 'featured' ), 42 => array( 'productXspecifications', 'linen' ) ) as $tt_id => list( $taxonomy, $slug ) ) {
			$wpdb->insert( 'wp_terms', array( 'term_id' => $tt_id, 'slug' => $slug, 'name' => $slug ) );
			$wpdb->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => $tt_id, 'term_id' => $tt_id, 'taxonomy' => $taxonomy, 'parent' => 42 === $tt_id ? 30 : 0, 'count' => 1 ) );
			$wpdb->insert( 'wp_term_relationships', array( 'object_id' => 4, 'term_taxonomy_id' => $tt_id ) );
		}
		try {
			xf_same_ids( array( 2, 3, 4, 5 ), array( xf_facet( 'rating', array(), array( '4' ) ) ), 'A rating term in another taxonomy was excluded.' );
			xf_same_ids( array( 2, 3, 4, 5 ), array( xf_facet( 'favorite', array(), array( '1' ) ) ), 'A featured term in another taxonomy was excluded.' );
			xf_same_ids( array( 2, 4, 5 ), array( xf_facet( 'fabric', array(), array( 'linen' ) ) ), 'A specification term in another taxonomy was excluded.' );
		} finally {
			$wpdb->query( 'DELETE FROM wp_term_relationships WHERE term_taxonomy_id IN ( 40, 41, 42 )' );
			$wpdb->query( 'DELETE FROM wp_term_taxonomy WHERE term_taxonomy_id IN ( 40, 41, 42 )' );
			$wpdb->query( 'DELETE FROM wp_terms WHERE term_id IN ( 40, 41, 42 )' );
		}
	},

	'rating: an excluded rating removes its products and 0 maps to no rating term' => function () {
		xf_same_ids( array( 2, 3, 4, 5 ), array( xf_facet( 'rating', array(), array( '4' ) ) ), 'Excluding 4 stars did not remove product 1.' );
		// The managed clause for `0` is an empty terms list, which removes nothing.
		xf_same_ids( array( 1, 2, 3, 4, 5 ), array( xf_facet( 'rating', array(), array( '0' ) ) ), 'Excluding rating 0 removed products.' );
	},

	'range: excluded values have no meaning on either path and raise no diagnostics' => function () {
		xf_same_ids( array( 1, 2, 3, 4, 5 ), array( xf_facet( 'price', array(), array( '10', '100' ) ) ), 'A range exclusion changed the result.' );
	},

	'exclusions combine with other facets and keep the catalogue scope' => function () {
		xf_same_ids( array( 3 ), array( xf_facet( 'brand', array(), array( 'acme' ) ), xf_facet( 'color', array( 'blue' ) ) ), 'Blue minus acme is not product 3.' );
		// Products 6 (hidden) and 7 (draft) carry zeta and cotton but never appear.
		xf_same_ids( array( 4, 5 ), array( xf_facet( 'brand', array(), array( 'acme' ) ), xf_facet( 'material', array(), array( '0' ) ) ), 'Two facets\' exclusions did not both apply within the visible catalogue.' );
	},

	'buckets count matched products; a facet ignores only its own exclusion' => function () {
		$result = xf_fallback( array( xf_facet( 'brand', array(), array( 'acme' ) ), xf_facet( 'color', array( 'blue' ) ), xf_facet( 'material' ), xf_facet( 'fabric' ) ) );
		xfacets_same( array( 3 ), $result['ids'], 'The combined selection changed.' );
		// Brand ignores its own exclusion but keeps blue: products 1 and 3.
		xfacets_same( array( 'acme' => 1, 'zeta' => 1 ), $result['buckets']['brand'] ?? null, 'Brand buckets are not counted among blue products.' );
		// Color ignores its own inclusion but keeps "not acme": products 3, 4 and 5.
		xfacets_same( array( 'blue' => 1 ), $result['buckets']['color'] ?? null, 'Color buckets did not apply the brand exclusion.' );
		// Unselected facets count the final result: product 3 only.
		xfacets_same( array( '0' => 1 ), $result['buckets']['material'] ?? null, 'Meta buckets did not count the final result.' );
		xfacets_same( array( 'linen' => 1, 'silk' => 1 ), $result['buckets']['fabric'] ?? null, 'Specification buckets did not count the final result.' );
	},

	'taxonomy buckets count matched products, not the whole catalogue' => function () {
		// Without any exclusion: wool selects products 1 and 4; acme has two catalogue products.
		$result = xf_fallback( array( xf_facet( 'material', array( 'wool' ) ), xf_facet( 'brand' ), xf_facet( 'color' ) ) );
		xfacets_same( array( 1, 4 ), $result['ids'], 'The wool selection changed.' );
		xfacets_same( array( '0' => 1, 'acme' => 1 ), $result['buckets']['brand'] ?? null, 'Brand buckets used catalogue-wide term counts.' );
		xfacets_same( array( 'blue' => 1, 'red' => 1 ), $result['buckets']['color'] ?? null, 'Attribute buckets used catalogue-wide term counts.' );
	},

	'meta buckets stop at the managed size of 1000, most products first, then by value' => function () {
		global $wpdb;
		for ( $i = 1; $i <= 1005; $i++ ) {
			$wpdb->insert( 'wp_postmeta', array( 'post_id' => 5, 'meta_key' => 'many', 'meta_value' => sprintf( 'v%04d', $i ) ) );
		}
		$wpdb->insert( 'wp_postmeta', array( 'post_id' => 4, 'meta_key' => 'many', 'meta_value' => 'v1005' ) );
		try {
			$result  = xf_fallback( array( new XFacets_Exclusions_Facet( 'many', 'meta_field', 'many' ) ) );
			$buckets = $result['buckets']['many'] ?? array();
			xfacets_same( 1000, count( $buckets ), 'The fallback did not return the managed bucket count.' );
			xfacets_same( 2, $buckets['v1005'] ?? null, 'The value with most products was cut off.' );
			xfacets_true( isset( $buckets['v0999'] ) && ! isset( $buckets['v1000'] ), 'Equal counts were not cut in value order.' );
		} finally {
			$wpdb->query( "DELETE FROM wp_postmeta WHERE meta_key = 'many'" );
		}
	},

	'a meta bucket counts a product once even with repeated values' => function () {
		global $wpdb;
		$wpdb->insert( 'wp_postmeta', array( 'post_id' => 4, 'meta_key' => 'material', 'meta_value' => 'wool' ) );
		try {
			$result = xf_fallback( array( xf_facet( 'material' ) ) );
			xfacets_same( array( '0' => 1, 'cotton' => 2, 'wool' => 2 ), $result['buckets']['material'] ?? null, 'A repeated meta row was counted as a second product.' );
		} finally {
			$wpdb->query( "DELETE FROM wp_postmeta WHERE meta_id = {$wpdb->insert_id}" );
		}
	},

	'a registered subclass can still count buckets through the inherited terms_to_buckets()' => function () {
		$builder = new class() extends \XFacets\Indexables\Builders\XFacets_Taxonomy_Facet_Builder {
			public function supports( XFacets_Facet $facet ): bool {
				return 'legacy' === $facet->get_slug();
			}
			public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array {
				return $this->terms_to_buckets( wp_get_object_terms( $post_ids, 'product_brand' ) );
			}
		};
		XFacets_Facet_Builder_Registry::register( $builder, true );
		$result = xf_fallback( array( new XFacets_Exclusions_Facet( 'legacy', 'taxonomy', 'product_brand', 'refinement_list', array(), array( 'acme' ) ) ) );
		xfacets_same( array( 3, 4, 5 ), $result['ids'], 'The legacy subclass lost the inherited fallback exclusion.' );
		// The helper keeps its documented meaning: the term's catalogue-wide count.
		xfacets_same( array( '0' => 1, 'acme' => 2, 'zeta' => 2 ), $result['buckets']['legacy'] ?? null, 'The inherited terms_to_buckets() changed behaviour.' );
	},

	'a builder without the fallback contract fails closed when the managed path would exclude' => function () {
		$builder = new class() implements XFacets_Facet_Query_Builder {
			public $managed_exclusion = array( 'terms' => array( 'custom.slug' => array( 'x' ) ) );
			public function supports( XFacets_Facet $facet ): bool { return 'custom' === $facet->get_slug(); }
			public function build_es_filter( XFacets_Facet $facet ): array { return array(); }
			public function build_es_filter_excluded( XFacets_Facet $facet ): array { return $this->managed_exclusion; }
			public function get_es_agg_field( XFacets_Facet $facet ): ?string { return null; }
			public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query { return new XFacets_WP_Facet_Query(); }
			public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array { return array(); }
		};
		XFacets_Facet_Builder_Registry::register( $builder, true );
		$facet = new XFacets_Exclusions_Facet( 'custom', 'meta_field', 'custom', 'refinement_list', array(), array( 'x' ) );

		xf_same_ids( array(), array( $facet ), 'An unsupported exclusion was ignored and widened the fallback.' );
		$builder->managed_exclusion = array();
		xf_same_ids( array( 1, 2, 3, 4, 5 ), array( $facet ), 'An exclusion the managed path ignores removed products.' );
	},

	'the result records the language the fallback restricted itself to, resolved once' => function () {
		$run = static function (): XFacets\Models\CacheServers\XFacets_Cache_Server_Res {
			$req         = new XFacets_Cache_Server_Req();
			$req->sort   = 'relevance-desc';
			$req->limit  = 50;
			$req->facets = array();

			return ( new XFacets_WP_Query( new stdClass(), new stdClass() ) )->query( $req, 'xft194-language' );
		};

		try {
			$GLOBALS['xf_language_context'] = array( 'adapter' => 'site', 'language' => 'ro', 'provider_language' => 'ro', 'locale' => 'ro_RO' );
			$GLOBALS['xf_language_calls']   = 0;
			$result                         = $run();
			// The ambient language changes after the query; the recorded one must not.
			$GLOBALS['xf_language_context'] = array( 'adapter' => 'site', 'language' => 'en', 'provider_language' => 'en', 'locale' => 'en_US' );
			xfacets_same( array( 'ro', 'ro_RO' ), array( $result->search_language, $result->search_locale ), 'The fallback did not record the language it executed with.' );
			xfacets_same( 1, $GLOBALS['xf_language_calls'], 'The fallback resolved the language more than once.' );

			$GLOBALS['xf_language_context'] = array( 'adapter' => 'site', 'language' => 'en', 'provider_language' => 'en' );
			$result                         = $run();
			xfacets_same( array( 'en', '' ), array( $result->search_language, $result->search_locale ), 'A locale the context does not carry was invented.' );
		} finally {
			unset( $GLOBALS['xf_language_context'] );
		}
	},
);

xfacets_run( $tests, 'XFT-133 WordPress fallback exclusions' );

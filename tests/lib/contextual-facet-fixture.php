<?php
/**
 * shared fixture for the contextual-children unit suites: the WordPress functions the
 * resolver, the taxonomy builders, the fallback query and hydration call, answered from a
 * WordPress-shaped SQLite schema, and the synthetic hierarchy below on three hierarchical
 * taxonomies plus one flat attribute.
 *
 * Tree, identical on `product_cat`, `product_brand` and the custom `xft213_collection`:
 *
 *     P ─┬─ A ── A1 ── A1a
 *        ├─ B
 *        └─ C (no products)
 *     Q
 *
 * | ID | terms            | pa_color | other                      |
 * |----|------------------|----------|----------------------------|
 * | 1  | P                | —        |                            |
 * | 2  | A                | red      |                            |
 * | 3  | A1               | red      |                            |
 * | 4  | A1a              | blue     |                            |
 * | 5  | A, A1            | blue     |                            |
 * | 6  | A1, B            | red      |                            |
 * | 7  | Q                | —        |                            |
 * | 8  | A                | red      | hidden from the catalogue  |
 * | 9  | A1               | —        | draft                      |
 *
 * Requiring this file defines `ABSPATH`, the stubs, the plugin classes under test and
 * `XFT213_Facet`; each test file then calls `xft213_install_catalogue()`.
 *
 * @package XFacets/Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 5 ) . '/' );
}

if ( ! class_exists( 'WC_Data' ) ) {
	class WC_Data {}
}

const XFT213_TAXONOMIES = array(
	'product_cat'       => 10,
	'product_brand'     => 40,
	'xft213_collection' => 70,
);

/** term slug => [ offset from the taxonomy base, parent slug or '', product IDs ]. */
const XFT213_TREE = array(
	'p'   => array( 0, '', array( 1 ) ),
	'a'   => array( 1, 'p', array( 2, 5, 8 ) ),
	'a1'  => array( 2, 'a', array( 3, 5, 6, 9 ) ),
	'a1a' => array( 3, 'a1', array( 4 ) ),
	'b'   => array( 4, 'p', array( 6 ) ),
	'c'   => array( 5, 'p', array() ),
	'q'   => array( 6, '', array( 7 ) ),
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

/** Filters registered by a test in `$GLOBALS['xft213_filters'][ $hook ]`; otherwise a no-op. */
function apply_filters( $hook, $value, ...$args ) {
	$callback = $GLOBALS['xft213_filters'][ $hook ] ?? null;
	return $callback ? $callback( $value, ...$args ) : $value;
}

function has_filter( $hook ) {
	return false;
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function absint( $value ) {
	return abs( (int) $value );
}

function get_option( $name, $default = false ) {
	return 'no';
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function wp_strip_all_tags( $text ) {
	return trim( strip_tags( (string) $text ) );
}

function wp_list_pluck( $rows, $field ) {
	return array_map( static fn( $row ) => is_object( $row ) ? $row->$field : $row[ $field ], $rows );
}

function wc_get_product_visibility_term_ids() {
	return array( 'exclude-from-catalog' => 900, 'exclude-from-search' => 0, 'outofstock' => 0, 'featured' => 0 );
}

function xfacets_get_current_catalog_language_context() {
	return array( 'adapter' => 'site', 'language' => 'en', 'provider_language' => 'en' );
}

function xfacets_get_catalog_language_adapter() {
	return $GLOBALS['xft213_adapter'] ?? 'site';
}

function xfacets_get_current_catalog_language( $adapter = null ) {
	return $GLOBALS['xft213_language'] ?? 'en';
}

function xfacets_normalize_catalog_language( $value ) {
	return is_string( $value ) ? strtolower( $value ) : '';
}

function pll_is_translated_taxonomy( $taxonomy ) {
	return in_array( $taxonomy, $GLOBALS['xft213_translated'] ?? array(), true );
}

function pll_get_term_language( $term_id, $field = 'slug' ) {
	return $GLOBALS['xft213_term_language'][ (int) $term_id ] ?? 'en';
}

function is_taxonomy_hierarchical( $taxonomy ) {
	return isset( XFT213_TAXONOMIES[ $taxonomy ] );
}

/** Core bumps this whenever a term changes; the resolver keys its memo on it. */
function wp_cache_get_last_changed( $group ) {
	return (string) ( $GLOBALS['xft213_terms_changed'] ?? '1' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {}
}

/** `WP_Term`-like rows for one SQL condition on `t`/`tt`. */
function xft213_term_rows( string $where, array $args ): array {
	global $wpdb;
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT t.term_id, t.slug, t.name, tt.term_taxonomy_id, tt.taxonomy, tt.parent FROM wp_terms t'
			. ' JOIN wp_term_taxonomy tt ON tt.term_id = t.term_id WHERE ' . $where . ' ORDER BY t.term_id',
			...$args
		)
	);
	return array_map(
		static function ( $row ) {
			return (object) array(
				'term_id'          => (int) $row->term_id,
				'slug'             => (string) $row->slug,
				'name'             => (string) $row->name,
				'term_taxonomy_id' => (int) $row->term_taxonomy_id,
				'taxonomy'         => (string) $row->taxonomy,
				'parent'           => (int) $row->parent,
			);
		},
		$rows
	);
}

function get_term_by( $field, $value, $taxonomy ) {
	$GLOBALS['xft213_get_term_by_calls'] = ( $GLOBALS['xft213_get_term_by_calls'] ?? 0 ) + 1;
	$rows = xft213_term_rows( 't.slug = %s AND tt.taxonomy = %s', array( (string) $value, $taxonomy ) );
	return $rows ? $rows[0] : false;
}

/**
 * The `get_terms()` argument shapes the plugin uses: `parent`, `slug` and `include`, with
 * `fields` `ids` or objects. `lang` is accepted and ignored, as with no language plugin.
 */
function get_terms( $args ) {
	$GLOBALS['xft213_get_terms_calls'] = ( $GLOBALS['xft213_get_terms_calls'] ?? 0 ) + 1;
	$where = array( 'tt.taxonomy = %s' );
	$vals  = array( (string) $args['taxonomy'] );
	if ( isset( $args['parent'] ) ) {
		$where[] = 'tt.parent = %d';
		$vals[]  = (int) $args['parent'];
	}
	if ( isset( $args['slug'] ) ) {
		if ( is_array( $args['slug'] ) ) {
			$slugs = array_values( array_filter( array_map( 'strval', $args['slug'] ), static fn( $s ) => '' !== $s ) );
			if ( empty( $slugs ) ) {
				return array();
			}
			$where[] = 't.slug IN ( ' . implode( ', ', array_fill( 0, count( $slugs ), '%s' ) ) . ' )';
			$vals    = array_merge( $vals, $slugs );
		} else {
			$where[] = 't.slug = %s';
			$vals[]  = (string) $args['slug'];
		}
	}
	if ( isset( $args['include'] ) ) {
		$ids = array_map( 'intval', (array) $args['include'] );
		if ( empty( $ids ) ) {
			return array();
		}
		$where[] = 't.term_id IN ( ' . implode( ',', $ids ) . ' )';
	}
	$rows = xft213_term_rows( implode( ' AND ', $where ), $vals );
	if ( 'ids' === ( $args['fields'] ?? 'all' ) ) {
		return array_map( static fn( $row ) => $row->term_id, $rows );
	}
	return $rows;
}

function get_term_children( $term_id, $taxonomy ) {
	$children = array();
	foreach ( xft213_term_rows( 'tt.taxonomy = %s AND tt.parent = %d', array( $taxonomy, (int) $term_id ) ) as $row ) {
		$children[] = $row->term_id;
		$children   = array_merge( $children, get_term_children( $row->term_id, $taxonomy ) );
	}
	return $children;
}

require_once __DIR__ . '/assertions.php';
require_once __DIR__ . '/class-wpdb-sqlite-stub.php';

/** `$wpdb` rows as objects, like WordPress returns them, accepting MySQL's `BINARY` operator. */
class XFT213_WPDB extends WPDB_SQLite_Stub {
	public $posts                  = 'wp_posts';
	public $postmeta               = 'wp_postmeta';
	public $terms                  = 'wp_terms';
	public $term_taxonomy          = 'wp_term_taxonomy';
	public $term_relationships     = 'wp_term_relationships';
	public $wc_product_meta_lookup = 'wp_wc_product_meta_lookup';

	/** @var string[] Every statement run, for assertions on query count. */
	public array $log = array();

	public function get_results( $sql, $output = null ) {
		$this->log[] = $sql;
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

function xft213_install_catalogue(): void {
	$wpdb = new XFT213_WPDB();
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

	for ( $id = 1; $id <= 9; $id++ ) {
		$wpdb->insert( 'wp_posts', array( 'ID' => $id, 'post_type' => 'product', 'post_status' => 9 === $id ? 'draft' : 'publish', 'post_password' => '', 'post_parent' => 0, 'post_title' => 'p' . $id ) );
	}

	foreach ( XFT213_TAXONOMIES as $taxonomy => $base ) {
		foreach ( XFT213_TREE as $slug => list( $offset, $parent, $objects ) ) {
			$id = $base + $offset;
			$wpdb->insert( 'wp_terms', array( 'term_id' => $id, 'slug' => $slug, 'name' => strtoupper( $slug ) ) );
			$wpdb->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => $id, 'term_id' => $id, 'taxonomy' => $taxonomy, 'parent' => '' === $parent ? 0 : $base + XFT213_TREE[ $parent ][0], 'count' => count( $objects ) ) );
			foreach ( $objects as $object_id ) {
				$wpdb->insert( 'wp_term_relationships', array( 'object_id' => $object_id, 'term_taxonomy_id' => $id ) );
			}
		}
	}

	// A German translation of P with one child, for the language checks (Polylang adapter only).
	foreach ( array( 100 => array( 'p-de', 0, array() ), 101 => array( 'a-de', 100, array() ) ) as $id => list( $slug, $parent, $objects ) ) {
		$wpdb->insert( 'wp_terms', array( 'term_id' => $id, 'slug' => $slug, 'name' => strtoupper( $slug ) ) );
		$wpdb->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => $id, 'term_id' => $id, 'taxonomy' => 'product_cat', 'parent' => $parent, 'count' => 0 ) );
	}
	$GLOBALS['xft213_term_language'] = array( 100 => 'de', 101 => 'de' );

	// A flat attribute, so AND across facets can be checked.
	foreach ( array( 200 => array( 'red', array( 2, 3, 6, 8 ) ), 201 => array( 'blue', array( 4, 5 ) ) ) as $id => list( $slug, $objects ) ) {
		$wpdb->insert( 'wp_terms', array( 'term_id' => $id, 'slug' => $slug, 'name' => ucfirst( $slug ) ) );
		$wpdb->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => $id, 'term_id' => $id, 'taxonomy' => 'pa_color', 'parent' => 0, 'count' => count( $objects ) ) );
		foreach ( $objects as $object_id ) {
			$wpdb->insert( 'wp_term_relationships', array( 'object_id' => $object_id, 'term_taxonomy_id' => $id ) );
		}
	}

	// Product 8 is hidden from the catalogue.
	$wpdb->insert( 'wp_terms', array( 'term_id' => 900, 'slug' => 'exclude-from-catalog', 'name' => 'exclude-from-catalog' ) );
	$wpdb->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => 900, 'term_id' => 900, 'taxonomy' => 'product_visibility', 'parent' => 0, 'count' => 1 ) );
	$wpdb->insert( 'wp_term_relationships', array( 'object_id' => 8, 'term_taxonomy_id' => 900 ) );

	$GLOBALS['wpdb'] = $wpdb;
}

/** Move a term under a new parent, as `wp_update_term()` would, and bump the terms cache key. */
function xft213_move_term( string $taxonomy, string $slug, string $new_parent ): void {
	global $wpdb;
	$base = XFT213_TAXONOMIES[ $taxonomy ];
	$wpdb->query( 'UPDATE wp_term_taxonomy SET parent = ' . ( $base + XFT213_TREE[ $new_parent ][0] ) . ' WHERE term_taxonomy_id = ' . ( $base + XFT213_TREE[ $slug ][0] ) );
	$GLOBALS['xft213_terms_changed'] = (string) ( (int) ( $GLOBALS['xft213_terms_changed'] ?? '1' ) + 1 );
}

/** Undo `xft213_move_term()`. */
function xft213_restore_term( string $taxonomy, string $slug ): void {
	global $wpdb;
	$base   = XFT213_TAXONOMIES[ $taxonomy ];
	$parent = XFT213_TREE[ $slug ][1];
	$wpdb->query( 'UPDATE wp_term_taxonomy SET parent = ' . ( '' === $parent ? 0 : $base + XFT213_TREE[ $parent ][0] ) . ' WHERE term_taxonomy_id = ' . ( $base + XFT213_TREE[ $slug ][0] ) );
	$GLOBALS['xft213_terms_changed'] = (string) ( (int) ( $GLOBALS['xft213_terms_changed'] ?? '1' ) + 1 );
}

$xft213_plugin = dirname( __DIR__, 2 );
require_once $xft213_plugin . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once $xft213_plugin . '/includes/enums/class-xfacets-enum-facet-type.php';
require_once $xft213_plugin . '/includes/enums/class-xfacets-enum-facet-display-type.php';
require_once $xft213_plugin . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once $xft213_plugin . '/includes/enums/class-xfacets-enum-facet-source-value.php';
require_once $xft213_plugin . '/includes/models/facets/class-xfacets-facet.php';
require_once $xft213_plugin . '/includes/models/facets/class-xfacets-refinement-list-facet.php';
require_once $xft213_plugin . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
require_once $xft213_plugin . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once $xft213_plugin . '/includes/debug/class-xfacets-search-diagnostics.php';
require_once $xft213_plugin . '/includes/mappings/xfacets-map-functions.php';
require_once $xft213_plugin . '/includes/facet-order/class-xfacets-facet-scope.php';
require_once $xft213_plugin . '/includes/search/class-xfacets-facet-context.php';
// The plugin autoloader's builder mapping: `XFacets_Foo_Bar` → `class-xfacets-foo-bar.php`.
spl_autoload_register(
	static function ( $class ) use ( $xft213_plugin ) {
		$prefix = 'XFacets\\Indexables\\Builders\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $xft213_plugin . '/includes/indexables/builders/class-' . str_replace( '_', '-', strtolower( substr( $class, strlen( $prefix ) ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $xft213_plugin . '/includes/cacheserver/class-xfacets-wp-query.php';

/**
 * A refinement-list facet whose configuration is fixed in the constructor, so the selections and
 * the contextual props are the only variables. Defaults: a visible checkbox list on `product_cat`.
 */
class XFT213_Facet extends XFacets\Models\Facets\XFacets_Refinement_List_Facet {

	private array $config;

	public function __construct( array $config, array $selected = array(), array $excluded = array() ) {
		$this->config = $config + array(
			'id'                   => 0,
			'slug'                 => 'facet',
			'type'                 => 'refinement_list',
			'display_type'         => 'checkbox',
			'source'               => 'taxonomy',
			'source_value'         => 'product_cat',
			'form_id'              => 1,
			'show_when'            => 'always',
			'include_descendants'  => false,
			'context_source_facet' => 0,
			'value_layout'         => 'list',
		);
		$this->selected_values          = $selected;
		$this->selected_values_excluded = $excluded;
	}

	public function get_id() {
		return $this->config['id'];
	}

	public function get_slug( $context = 'view' ) {
		return $this->config['slug'];
	}

	public function get_type( $context = 'view' ) {
		return $this->config['type'];
	}

	public function get_display_type( $context = 'view' ) {
		return $this->config['display_type'];
	}

	public function get_source( $context = 'view' ) {
		return $this->config['source'];
	}

	public function get_source_value( $context = 'view' ) {
		return $this->config['source_value'];
	}

	public function get_form_id( $context = 'view' ) {
		return $this->config['form_id'];
	}

	public function get_show_when( $context = 'view' ) {
		return $this->config['show_when'];
	}

	public function get_include_descendants( $context = 'view' ) {
		return $this->config['include_descendants'];
	}

	public function get_context_source_facet( $context = 'view' ) {
		return $this->config['context_source_facet'];
	}

	public function get_value_layout( $context = 'view' ) {
		return $this->config['value_layout'];
	}

	public function get_order( $context = 'view' ) {
		return 0;
	}

	public function get_show_see_more( $context = 'view' ) {
		return false;
	}

	public function get_limit_visible_terms( $context = 'view' ) {
		return null;
	}

	public function get_title( $context = 'view' ) {
		return $this->config['slug'];
	}

	public function is_value_exclusion_enabled() {
		return false;
	}

	public function is_swatches_enabled() {
		return false;
	}
}

/**
 * The recipe on one taxonomy: a hidden pin (id 11, descendants on unless told otherwise) and a
 * linked visible facet (id 12), plus an optional colour attribute facet.
 *
 * @return XFT213_Facet[] keyed `pin`, `sub`, `color`.
 */
function xft213_recipe( string $taxonomy = 'product_cat', array $pin = array(), array $sub = array(), array $pin_config = array(), array $sub_config = array(), array $color = array() ): array {
	return array(
		'pin'   => new XFT213_Facet( $pin_config + array( 'id' => 11, 'slug' => 'pin', 'source_value' => $taxonomy, 'show_when' => 'hidden', 'include_descendants' => true ), $pin ),
		'sub'   => new XFT213_Facet( $sub_config + array( 'id' => 12, 'slug' => 'sub', 'source_value' => $taxonomy, 'context_source_facet' => 11 ), $sub['in'] ?? array(), $sub['out'] ?? array() ),
		'color' => new XFT213_Facet( array( 'id' => 13, 'slug' => 'color', 'source' => 'product_attribute', 'source_value' => 'pa_color' ), $color ),
	);
}

/** Resolve the facets, run the real fallback, and return sorted IDs, total and buckets by facet. */
function xft213_fallback( array $facets ): array {
	XFacets_Facet_Context::resolve( array_values( $facets ) );
	$req         = new XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
	$req->sort   = 'relevance-desc';
	$req->limit  = 50;
	$req->facets = array_values( $facets );

	$notices = array();
	set_error_handler(
		static function ( $number, $message ) use ( &$notices ) {
			$notices[] = $message;
			return true;
		}
	);
	try {
		$res = ( new XFacets_WP_Query( new stdClass(), new stdClass() ) )->query( $req, 'xft213-unopened' );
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
	}

	return array( 'ids' => $ids, 'count' => (int) $res->count, 'buckets' => $buckets, 'notices' => $notices, 'res' => $res );
}

<?php
/**
 * XFT-213 contextual child terms in a real WordPress runtime: a hidden pin with Include
 * descendants and a visible facet linked to it, on `product_cat`, `product_brand` and the
 * hierarchical custom taxonomy `xft213_collection`, checked through a real page render and real
 * REST refinements (`rest_do_request()`).
 *
 * Run on a fresh facet-usage runtime (see README.md in this directory):
 *
 *   tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/contextual-facets/scenario.php wp
 *
 * Modes: `wp` runs every row on the WordPress engine (`filter_mode = wp-query`) and once through
 * `force_wp`. `managed` runs the same rows, with the same expectations, on the managed engine (the
 * real es-gateway and Elasticsearch of the runtime, after a full sync) and asserts every listing
 * was served by it; then reserved slugs, the Query DSL budget (`query_budget` fallback, nothing
 * sent, no incident, the local record) and the preflight's tightness against the real gateway at
 * each bound.
 *
 * Fixture, identical on the three taxonomies (all names `xft213-`):
 *
 *   P → { A → { A1 → A1a }, B, C (empty) },  Q
 *   p1 P · p2 A · p3 A1 · p4 A1a · p5 A+A1 · p6 A1+B · p7 Q · hidden (A, hidden from the catalogue)
 *   Colour attribute: red p2 p3 p6 hidden · blue p4 p5
 *
 * The run restores the site's Filters and filter mode, and leaves the fixture in the runtime for
 * later phases; `runtime.sh down` removes it with the runtime.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Facet_Context' ) ) {
	fwrite( STDERR, "Run this through runtime.sh wp eval-file in the integration runtime.\n" );
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

$xft213_mode = $args[0] ?? 'wp';
if ( ! in_array( $xft213_mode, array( 'wp', 'managed' ), true ) ) {
	fwrite( STDERR, "Unknown mode '$xft213_mode' (wp|managed).\n" );
	exit( 2 );
}
$GLOBALS['xft213_mode'] = $xft213_mode;

const XFT213_TAXONOMIES = array(
	'cat'        => 'product_cat',
	'brand'      => 'product_brand',
	'collection' => 'xft213_collection',
);

/** term => parent ('' for a root). */
const XFT213_TREE = array(
	'p'   => '',
	'a'   => 'p',
	'a1'  => 'a',
	'a1a' => 'a1',
	'b'   => 'p',
	'c'   => 'p',
	'q'   => '',
);

/** product => terms, colour. */
const XFT213_PRODUCTS = array(
	'p1'     => array( array( 'p' ), '' ),
	'p2'     => array( array( 'a' ), 'red' ),
	'p3'     => array( array( 'a1' ), 'red' ),
	'p4'     => array( array( 'a1a' ), 'blue' ),
	'p5'     => array( array( 'a', 'a1' ), 'blue' ),
	'p6'     => array( array( 'a1', 'b' ), 'red' ),
	'p7'     => array( array( 'q' ), '' ),
	'hidden' => array( array( 'a' ), 'red' ),
);

/** The custom taxonomy, registered now and on every later request through a runtime mu-plugin. */
function xft213_register_collection(): void {
	$path = WP_CONTENT_DIR . '/mu-plugins/xft213-collection.php';
	if ( ! is_file( $path ) ) {
		file_put_contents(
			$path,
			"<?php\n// XFT-213 harness fixture: a hierarchical custom product taxonomy.\nadd_action( 'init', static function () {\n\tregister_taxonomy( 'xft213_collection', array( 'product' ), array( 'hierarchical' => true, 'label' => 'XFT-213 collection', 'public' => true, 'query_var' => true ) );\n}, 5 );\n"
		);
	}
	if ( ! taxonomy_exists( 'xft213_collection' ) ) {
		register_taxonomy( 'xft213_collection', array( 'product' ), array( 'hierarchical' => true, 'label' => 'XFT-213 collection', 'public' => true, 'query_var' => true ) );
	}
}

function xft213_color_taxonomy(): void {
	if ( ! wc_attribute_taxonomy_id_by_name( 'pa_xft213-color' ) ) {
		$created = wc_create_attribute( array( 'name' => 'XFT-213 colour', 'slug' => 'xft213-color', 'type' => 'select', 'order_by' => 'menu_order', 'has_archives' => false ) );
		xfacets_false( is_wp_error( $created ), 'The colour attribute could not be created.' );
		delete_transient( 'wc_attribute_taxonomies' );
		WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
	}
	if ( ! taxonomy_exists( 'pa_xft213-color' ) ) {
		register_taxonomy( 'pa_xft213-color', array( 'product' ), array( 'hierarchical' => false, 'label' => 'XFT-213 colour', 'public' => true ) );
	}
}

function xft213_facet( int $form, string $slug, array $meta ): int {
	$id = wp_insert_post( array( 'post_type' => 'xfacets_facet', 'post_status' => 'publish', 'post_title' => $slug, 'post_name' => $slug ), true );
	xfacets_false( is_wp_error( $id ), 'A facet fixture could not be created.' );
	foreach ( $meta + array( '_form_id' => $form ) as $key => $value ) {
		update_post_meta( (int) $id, $key, $value );
	}
	return (int) $id;
}

/** Terms, products, the form and a listing page; idempotent per runtime. */
function xft213_fixture(): array {
	xft213_register_collection();
	xft213_color_taxonomy();
	$existing = get_option( 'xft213_int_fixture' );
	if ( is_array( $existing ) ) {
		return $existing;
	}

	$terms = array();
	foreach ( XFT213_TAXONOMIES as $key => $taxonomy ) {
		foreach ( XFT213_TREE as $term => $parent ) {
			$created = wp_insert_term( 'XFT-213 ' . strtoupper( $term ), $taxonomy, array( 'slug' => 'xft213-' . $term, 'parent' => '' === $parent ? 0 : $terms[ $key ][ $parent ] ) );
			xfacets_false( is_wp_error( $created ), 'Term ' . $term . ' could not be created in ' . $taxonomy . '.' );
			$terms[ $key ][ $term ] = (int) $created['term_id'];
		}
	}
	$colors = array();
	foreach ( array( 'red', 'blue' ) as $color ) {
		$colors[ $color ] = (int) wp_insert_term( ucfirst( $color ), 'pa_xft213-color', array( 'slug' => 'xft213-' . $color ) )['term_id'];
	}

	$products = array();
	foreach ( XFT213_PRODUCTS as $key => list( $product_terms, $color ) ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'XFT-213 ' . $key );
		$product->set_sku( 'xft213-' . $key );
		$product->set_regular_price( '10' );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'hidden' === $key ? 'hidden' : 'visible' );
		$product->set_category_ids( array_map( static fn( $t ) => $terms['cat'][ $t ], $product_terms ) );
		if ( '' !== $color ) {
			$attribute = new WC_Product_Attribute();
			$attribute->set_id( wc_attribute_taxonomy_id_by_name( 'pa_xft213-color' ) );
			$attribute->set_name( 'pa_xft213-color' );
			$attribute->set_options( array( $colors[ $color ] ) );
			$attribute->set_visible( true );
			$product->set_attributes( array( $attribute ) );
		}
		$id = (int) $product->save();
		foreach ( array( 'brand', 'collection' ) as $tax_key ) {
			wp_set_object_terms( $id, array_map( static fn( $t ) => $terms[ $tax_key ][ $t ], $product_terms ), XFT213_TAXONOMIES[ $tax_key ] );
		}
		$products[ $key ] = $id;
	}

	$form   = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'XFT-213 filters' ), true );
	$facets = array();
	$order  = 0;
	foreach ( XFT213_TAXONOMIES as $key => $taxonomy ) {
		$pin                      = xft213_facet( $form, 'xft213-' . $key . '-pin', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'taxonomy', '_source_value' => $taxonomy, '_show_when' => 'hidden', '_order' => (string) $order++, '_include_descendants' => '1' ) );
		$facets[ $key . '-pin' ]  = $pin;
		$facets[ $key . '-sub' ]  = xft213_facet( $form, 'xft213-' . $key . '-sub', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'taxonomy', '_source_value' => $taxonomy, '_show_when' => 'always', '_order' => (string) $order++, '_context_source_facet' => (string) $pin, '_enable_exclude' => '1' ) );
	}
	$facets['color'] = xft213_facet( $form, 'xft213-color', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'product_attribute', '_source_value' => 'pa_xft213-color', '_show_when' => 'always', '_order' => (string) $order ) );

	$page    = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'xft213-listing', 'post_name' => 'xft213-listing', 'post_content' => '[xfacets_filter_form][xfacets_search_results]' ), true );
	$fixture = array( 'terms' => $terms, 'products' => $products, 'form' => $form, 'facets' => $facets, 'page' => $page );
	update_option( 'xft213_int_fixture', $fixture, false );

	return $fixture;
}

function xft213_request( array $query ): void {
	$_GET                       = $query;
	$_REQUEST                   = $query;
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0 Safari/537.36';
}

/** Why the last managed attempt fell back: the preflight verdict and the gateway's answer. */
function xft213_why(): string {
	$body = $GLOBALS['xft213_last_body'] ?? null;
	if ( 'managed' !== $GLOBALS['xft213_mode'] || ! is_array( $body ) ) {
		return '';
	}
	$client   = xfacets()->gateway_client;
	$language = xfacets_get_current_catalog_language();
	$verdict  = XFacets_Query_DSL_Budget::check( $client->encode_search_envelope( $body, $language ) );
	$answer   = $client->search_products( $body, $language );
	return ' Preflight: ' . wp_json_encode( $verdict ) . ' Gateway: ' . ( is_wp_error( $answer ) ? $answer->get_error_code() . ' ' . wp_json_encode( $answer->get_error_data() ) : 'accepted' );
}

/** Value rows as slug => count, with the `xft213-` prefix dropped. */
function xft213_rows( $values ): array {
	$rows = array();
	foreach ( (array) $values as $row ) {
		$rows[ str_replace( 'xft213-', '', (string) ( $row['slug'] ?? '' ) ) ] = (int) ( $row['count'] ?? -1 );
	}
	ksort( $rows );
	return $rows;
}

/** Product IDs back to fixture keys. */
function xft213_keys( array $ids ): array {
	$by_id = array_flip( $GLOBALS['xft213_fixture']['products'] );
	$keys  = array_map( static fn( $id ) => $by_id[ $id ] ?? 'other:' . $id, $ids );
	sort( $keys );
	return $keys;
}

/** A page render and a REST refinement of the same query; both must agree. */
function xft213_listing( array $query ): array {
	xft213_request( $query );
	$GLOBALS['xft213_search'] = null;
	$GLOBALS['post'] = get_post( $GLOBALS['xft213_fixture']['page'] );
	$html            = do_shortcode( $GLOBALS['post']->post_content );
	$page_search     = $GLOBALS['xft213_search'];
	unset( $GLOBALS['post'] );
	preg_match( '/xfacets_search_data\.count = (\d+);/', $html, $count );
	preg_match( '/xfacets_search_data\.initial_facets = (\{.*\});/', $html, $initial );
	preg_match_all( '/\bpost-(\d+)\b/', $html, $ids );
	$page = array(
		'count'  => isset( $count[1] ) ? (int) $count[1] : null,
		'ids'    => xft213_keys( array_values( array_unique( array_map( 'intval', $ids[1] ) ) ) ),
		'facets' => (array) json_decode( $initial[1] ?? '{}', true ),
		'search' => $page_search,
	);

	xft213_request( $query );
	$GLOBALS['xft213_search'] = null;
	$request = new WP_REST_Request( 'GET', '/xfacets/v1/search/products' );
	$request->set_query_params( $query );
	$response = rest_do_request( $request );
	xfacets_same( 200, $response->get_status(), 'The REST refinement failed: ' . wp_json_encode( $response->get_data() ) );
	$data = (array) $response->get_data();
	preg_match_all( '/\bpost-(\d+)\b/', (string) ( $data['html'] ?? '' ), $ids );
	$rest = array(
		'count'  => isset( $data['count'] ) ? (int) $data['count'] : null,
		'ids'    => xft213_keys( array_values( array_unique( array_map( 'intval', $ids[1] ) ) ) ),
		'facets' => (array) ( $data['facets'] ?? array() ),
		'search' => $GLOBALS['xft213_search'],
	);

	return array( 'page' => $page, 'rest' => $rest );
}

/**
 * One matrix row on one taxonomy: products and total on page and REST, the selections echoed
 * unchanged on both, and the contextual (and optionally colour) rows.
 */
function xft213_row( string $label, string $tax, array $query, array $expected_ids, ?array $expected_sub, ?array $expected_color = null ): void {
	$listing = xft213_listing( $query );
	if ( null !== $expected_sub ) {
		ksort( $expected_sub );
	}
	if ( null !== $expected_color ) {
		ksort( $expected_color );
	}
	foreach ( array( 'page', 'rest' ) as $surface ) {
		$result = $listing[ $surface ];
		xfacets_same( $expected_ids, $result['ids'], "$label [$tax/$surface]: products." );
		xfacets_same( count( $expected_ids ), $result['count'], "$label [$tax/$surface]: total." );
		// Every row must be served by the engine under test: managed rows never pass by falling back.
		xfacets_same(
			'managed' === $GLOBALS['xft213_mode'] ? array( 'managed', 'none' ) : array( 'wordpress', 'filter_mode' ),
			array( $result['search']['engine'] ?? null, $result['search']['fallback_reason'] ?? null ),
			"$label [$tax/$surface]: engine." . xft213_why()
		);
		foreach ( $query as $param => $value ) {
			$excluded = str_ends_with( $param, '_excluded' );
			$slug     = substr( $excluded ? substr( $param, 0, -9 ) : $param, 2 );
			$state    = $result['facets'][ $slug ] ?? null;
			xfacets_same( array_values( (array) $value ), $state[ $excluded ? 'selected_values_excluded' : 'selected_values' ] ?? null, "$label [$tax/$surface]: $param was not echoed unchanged." );
		}
		if ( null !== $expected_sub ) {
			xfacets_same( $expected_sub, xft213_rows( $result['facets'][ 'xft213-' . $tax . '-sub' ]['values'] ?? array() ), "$label [$tax/$surface]: contextual rows." );
		}
		if ( null !== $expected_color ) {
			xfacets_same( $expected_color, xft213_rows( $result['facets']['xft213-color']['values'] ?? array() ), "$label [$tax/$surface]: colour rows." );
		}
	}
	$GLOBALS['xft213_evidence'][] = array( 'row' => $label, 'taxonomy' => $tax, 'query' => $query, 'engine' => $listing['rest']['search']['engine'] ?? null, 'products' => $listing['rest']['ids'], 'total' => $listing['rest']['count'], 'sub' => xft213_rows( $listing['rest']['facets'][ 'xft213-' . $tax . '-sub' ]['values'] ?? array() ) );
}

function xft213_q( string $tax, $pin, $sub = null, $sub_excluded = null, $color = null ): array {
	$query = array();
	if ( null !== $pin ) {
		$query[ 'f_xft213-' . $tax . '-pin' ] = array_map( static fn( $v ) => 'xft213-' . $v, (array) $pin );
	}
	if ( null !== $sub ) {
		$query[ 'f_xft213-' . $tax . '-sub' ] = array_map( static fn( $v ) => 'xft213-' . $v, (array) $sub );
	}
	if ( null !== $sub_excluded ) {
		$query[ 'f_xft213-' . $tax . '-sub_excluded' ] = array_map( static fn( $v ) => 'xft213-' . $v, (array) $sub_excluded );
	}
	if ( null !== $color ) {
		$query['f_xft213-color'] = array( 'xft213-' . $color );
	}
	return $query;
}

/** Run $callback with temporary facet meta, restored afterwards. */
function xft213_with_meta( int $facet, array $meta, callable $callback ): void {
	$saved = array();
	foreach ( $meta as $key => $value ) {
		$saved[ $key ] = get_post_meta( $facet, $key, true );
		update_post_meta( $facet, $key, $value );
	}
	clean_post_cache( $facet );
	try {
		$callback();
	} finally {
		foreach ( $saved as $key => $value ) {
			update_post_meta( $facet, $key, $value );
		}
		clean_post_cache( $facet );
	}
}

// The matrix sends far more refinements per minute than one visitor's default budget.
add_filter( 'xfacets_search_products_rate_limit', static fn() => array( 'limit' => 6000, 'window' => 60 ) );
add_filter(
	'xfacets_search_query_dsl',
	static function ( $body ) {
		$GLOBALS['xft213_last_body'] = $body;
		return $body;
	},
	PHP_INT_MAX
);
// Which engine served each listing, and why, as public hook consumers see it.
add_action(
	'xfacets_after_product_search',
	static function ( $search ) {
		$GLOBALS['xft213_search'] = $search;
	}
);

$GLOBALS['xft213_fixture']  = xft213_fixture();
$GLOBALS['xft213_evidence'] = array();
$xft213_f                   = $GLOBALS['xft213_fixture'];
$xft213_settings            = get_option( 'xfacets_settings', array() );
$xft213_previous_form       = (int) get_option( 'xfacets_default_filter_form_id' );
update_option( 'xfacets_default_filter_form_id', $xft213_f['form'] );
update_option( 'xfacets_initial_form_setup', true );
$xft213_wp                                          = $xft213_settings;
$xft213_wp['general']['product']['filter_mode']    = 'wp-query';
update_option( 'xfacets_settings', $xft213_wp );
$xft213_original = $xft213_settings;
if ( 'managed' === $xft213_mode ) {
	require __DIR__ . '/managed.php';
	$xft213_settings = xft213_managed_setup( $xft213_settings );
}

$xft213_all   = array( 'p1', 'p2', 'p3', 'p4', 'p5', 'p6' );
$xft213_a     = array( 'p2', 'p3', 'p4', 'p5', 'p6' );
$xft213_rows2 = array( 'a' => 5, 'b' => 1 );

$tests = array(
	'row 1: no opt-in and no link keep today\'s exact pin and generic list' => function () use ( $xft213_f ) {
		xft213_with_meta(
			$xft213_f['facets']['cat-pin'],
			array( '_include_descendants' => '' ),
			static function () use ( $xft213_f ) {
				xft213_with_meta(
					$xft213_f['facets']['cat-sub'],
					array( '_context_source_facet' => '0' ),
					static function () {
						xft213_row( 'row 1', 'cat', xft213_q( 'cat', 'p' ), array( 'p1' ), array( 'p' => 1 ) );
					}
				);
			}
		);
	},

	'rows 2-7 on product_cat, product_brand and xft213_collection' => function () use ( $xft213_all, $xft213_a, $xft213_rows2 ) {
		foreach ( array_keys( XFT213_TAXONOMIES ) as $tax ) {
			xft213_row( 'row 2', $tax, xft213_q( $tax, 'p' ), $xft213_all, $xft213_rows2 );
			xft213_row( 'row 3', $tax, xft213_q( $tax, 'p', 'a' ), $xft213_a, $xft213_rows2 );
			xft213_row( 'row 4', $tax, xft213_q( $tax, 'p', array( 'a', 'b' ) ), $xft213_a, $xft213_rows2 );
			xft213_row( 'row 5', $tax, xft213_q( $tax, 'p', 'a', null, 'red' ), array( 'p2', 'p3', 'p6' ), array( 'a' => 3, 'b' => 1 ), array( 'blue' => 2, 'red' => 3 ) );
			xft213_row( 'row 6', $tax, xft213_q( $tax, 'p', null, 'a' ), array( 'p1' ), $xft213_rows2 );
			xft213_row( 'row 6 (B, multi-branch p6)', $tax, xft213_q( $tax, 'p', null, 'b' ), array( 'p1', 'p2', 'p3', 'p4', 'p5' ), $xft213_rows2 );
			xft213_row( 'row 7 grandchild', $tax, xft213_q( $tax, 'p', 'a1' ), array(), $xft213_rows2 + array( 'a1' => 0 ) );
			xft213_row( 'row 7 other branch', $tax, xft213_q( $tax, 'p', 'q' ), array(), $xft213_rows2 + array( 'q' => 0 ) );
			xft213_row( 'row 7 unknown', $tax, xft213_q( $tax, 'p', 'gone' ), array(), $xft213_rows2 + array( 'gone' => 0 ) );
			xft213_row( 'row 7 invalid exclusion', $tax, xft213_q( $tax, 'p', null, 'a1a' ), $xft213_all, $xft213_rows2 + array( 'a1a' => 0 ) );
		}
	},

	'row 8: two pin values, no pin and an unknown pin' => function () use ( $xft213_all ) {
		xft213_row( 'row 8 two pins', 'cat', xft213_q( 'cat', array( 'p', 'q' ) ), array_merge( $xft213_all, array( 'p7' ) ), array() );
		xft213_row( 'row 8 two pins + child', 'cat', xft213_q( 'cat', array( 'p', 'q' ), 'a' ), array(), array( 'a' => 0 ) );
		xft213_row( 'row 8 no pin + child', 'cat', xft213_q( 'cat', null, 'a' ), array(), array( 'a' => 0 ) );
		xft213_row( 'row 8 unknown pin', 'cat', xft213_q( 'cat', 'nope' ), array(), array() );
	},

	'row 9: broken links are inert, removable and never widen' => function () use ( $xft213_f, $xft213_all ) {
		$sub   = $xft213_f['facets']['cat-sub'];
		$cases = array(
			'deleted source' => array( $sub, array( '_context_source_facet' => '999999' ) ),
			'self'           => array( $sub, array( '_context_source_facet' => (string) $sub ) ),
			'other taxonomy' => array( $sub, array( '_context_source_facet' => (string) $xft213_f['facets']['brand-pin'] ) ),
			'chain'          => array( $sub, array( '_context_source_facet' => (string) $xft213_f['facets']['brand-sub'] ) ),
			'flat attribute' => array( $sub, array( '_context_source_facet' => (string) $xft213_f['facets']['color'] ) ),
		);
		foreach ( $cases as $label => list( $facet, $meta ) ) {
			xft213_with_meta(
				$facet,
				$meta,
				static function () use ( $label, $xft213_all ) {
					xft213_row( 'row 9 ' . $label, 'cat', xft213_q( 'cat', 'p' ), $xft213_all, array() );
					xft213_row( 'row 9 ' . $label . ' + child', 'cat', xft213_q( 'cat', 'p', 'a' ), array(), array( 'a' => 0 ) );
					xft213_row( 'row 9 ' . $label . ' + exclusion', 'cat', xft213_q( 'cat', 'p', null, 'a' ), $xft213_all, array( 'a' => 0 ) );
				}
			);
		}
		// A visible source: the pin is no longer a descendant pin, so it is exact (p1 only).
		xft213_with_meta(
			$xft213_f['facets']['cat-pin'],
			array( '_show_when' => 'always' ),
			static function () {
				xft213_row( 'row 9 visible source + child', 'cat', xft213_q( 'cat', 'p', 'a' ), array(), null );
			}
		);
	},

	'row 11: xfacets_facet_values hides A while selected; it comes back, relabels hold' => function () use ( $xft213_a ) {
		$callback = static function ( $values, $facet ) {
			if ( 'xft213-cat-sub' !== $facet['slug'] ) {
				return $values;
			}
			$kept = array();
			foreach ( $values as $row ) {
				if ( 'xft213-a' === $row['slug'] ) {
					continue;
				}
				$row['label'] = 'Relabelled ' . $row['slug'];
				$kept[]       = $row;
			}
			return $kept;
		};
		add_filter( 'xfacets_facet_values', $callback, 10, 2 );
		try {
			$listing = xft213_listing( xft213_q( 'cat', 'p', 'a' ) );
			foreach ( array( 'page', 'rest' ) as $surface ) {
				$values = $listing[ $surface ]['facets']['xft213-cat-sub']['values'] ?? array();
				xfacets_same( array( 'a' => 5, 'b' => 1 ), xft213_rows( $values ), "row 11 [$surface]: counts or slugs changed." );
				$labels = array_column( $values, 'label', 'slug' );
				xfacets_same( 'Relabelled xft213-b', $labels['xft213-b'] ?? null, "row 11 [$surface]: relabel lost." );
				xfacets_same( $xft213_a, $listing[ $surface ]['ids'], "row 11 [$surface]: products changed." );
			}
		} finally {
			remove_filter( 'xfacets_facet_values', $callback, 10 );
		}
	},

	'row 13: moving A1 under B is reflected immediately, without reindex or stale context' => function () use ( $xft213_f, $xft213_a, $xft213_rows2 ) {
		foreach ( array( 'cat', 'collection' ) as $tax ) {
			$taxonomy = XFT213_TAXONOMIES[ $tax ];
			$terms    = $xft213_f['terms'][ $tax ];
			xft213_row( 'row 13 before', $tax, xft213_q( $tax, 'p', 'a' ), $xft213_a, $xft213_rows2 );
			wp_update_term( $terms['a1'], $taxonomy, array( 'parent' => $terms['b'] ) );
			try {
				xft213_row( 'row 13 moved', $tax, xft213_q( $tax, 'p', 'a' ), array( 'p2', 'p5' ), array( 'a' => 2, 'b' => 4 ) );
			} finally {
				wp_update_term( $terms['a1'], $taxonomy, array( 'parent' => $terms['a'] ) );
			}
			xft213_row( 'row 13 restored', $tax, xft213_q( $tax, 'p', 'a' ), $xft213_a, $xft213_rows2 );
		}
	},

	'force_wp on a managed-configured site runs the same resolution' => function () use ( $xft213_f, $xft213_settings ) {
		$req          = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$req->force_wp = true;
		$req->limit    = 50;
		$pin           = xfacets_factory_create_facet( $xft213_f['facets']['cat-pin'] );
		$sub           = xfacets_factory_create_facet( $xft213_f['facets']['cat-sub'] );
		$pin->selected_values = array( 'xft213-p' );
		$sub->selected_values = array( 'xft213-a' );
		$req->facets   = array( $pin, $sub );
		$managed       = $xft213_settings;
		$managed['general']['product']['filter_mode'] = 'elastic-search';
		update_option( 'xfacets_settings', $managed );
		try {
			$res = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $req );
		} finally {
			$wp = $xft213_settings;
			$wp['general']['product']['filter_mode'] = 'managed' === $GLOBALS['xft213_mode'] ? 'elastic-search' : 'wp-query';
			update_option( 'xfacets_settings', $wp );
		}
		xfacets_same( 'wordpress', $res->search_engine, 'force_wp did not use the WordPress engine.' );
		xfacets_same( 5, (int) $res->count, 'force_wp: wrong total.' );
		xfacets_same( array( 'xft213-p' ), $pin->selected_values, 'force_wp rewrote the pin selection.' );
		xfacets_same( 'active', $sub->context_state, 'force_wp: the context did not resolve.' );
	},
);

if ( 'managed' === $xft213_mode ) {
	$tests += xft213_managed_tests();
}

// `xfacets_run()` exits, so the restore runs on shutdown.
register_shutdown_function(
	static function () use ( $xft213_original, $xft213_previous_form, $xft213_mode ) {
		update_option( 'xfacets_settings', $xft213_original );
		update_option( 'xfacets_default_filter_form_id', $xft213_previous_form );
		$evidence_dir = getenv( 'XFT213_EVIDENCE_DIR' );
		if ( is_string( $evidence_dir ) && '' !== $evidence_dir && is_dir( $evidence_dir ) ) {
			file_put_contents( $evidence_dir . '/harness-' . $xft213_mode . '.json', wp_json_encode( $GLOBALS['xft213_evidence'], JSON_PRETTY_PRINT ) . "\n" );
			if ( 'managed' === $xft213_mode ) {
				$extra = array(
					'query_budget_record' => $GLOBALS['xft213_budget_metrics'] ?? null,
					'tightness'           => $GLOBALS['xft213_tightness'] ?? null,
					'language'            => $GLOBALS['xft213_language'] ?? null,
				);
				file_put_contents( $evidence_dir . '/harness-managed-budget.json', wp_json_encode( $extra, JSON_PRETTY_PRINT ) . "\n" );
			}
		}
	}
);

xfacets_run( $tests, 'XFT-213 contextual facets (' . $xft213_mode . ')' );

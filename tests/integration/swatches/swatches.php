<?php
/**
 * XFT-188 swatches in a real WordPress runtime.
 *
 * Run on a fresh facet-usage runtime (tests/integration/facet-usage/README.md):
 *
 *     XFT_INT_DIR=… tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/swatches/swatches.php
 *
 * Real here: WordPress, WooCommerce global attributes, terms and products, MariaDB (the swatch
 * option's guarded INSERT/UPDATE, the suggestion scan with EXPLAIN and handler counters), the
 * admin-ajax endpoints with real nonces and capabilities, Media Library attachments and their
 * deletion, the filter-form CRUD and import handler, the REST product route, the full sync and
 * es-gateway on a throwaway Elasticsearch node. Simulated: the control plane and DNS/TLS
 * (network-boundary.php). All data is synthetic, with `xft188` names. Polylang/WPML are not
 * installed here, so translated terms are not covered.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Swatch_Repository' ) ) {
	fwrite( STDERR, "Run this through runtime.sh wp eval-file in the integration runtime.\n" );
	exit( 1 );
}

require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-filter-forms.php';
require_once XFacets_ABSPATH . 'includes/swatches/class-xfacets-swatch-value-provider.php';
require_once XFacets_ABSPATH . 'includes/swatches/class-xfacets-swatch-import.php';
require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-swatches.php';
require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

$GLOBALS['xfs188_transports'] = array();
add_action(
	'xfacets_after_page_facets_query',
	static function ( $result ): void {
		$GLOBALS['xfs188_transports'][] = is_object( $result ) ? (string) ( $result->product_transport ?? 'wordpress' ) : '';
	}
);

class XFS188_Ajax_Done extends Exception {}

/**
 * Call an admin-ajax action as the browser would; returns [status, decoded body]. The status is
 * observable only until the first line of test output: after that PHP reports headers as sent and
 * `wp_send_json()` skips `status_header()`. The stubbed suite asserts every status; this runtime
 * asserts the body's `success` and `code`.
 */
function xfs188_ajax( string $action, array $post, ?string $nonce = null ): array {
	$_POST    = array_map( static fn( $v ) => is_string( $v ) ? wp_slash( $v ) : $v, $post + array( '_xfacets_nonce' => $nonce ?? wp_create_nonce( 'xfacets-swatches' ) ) );
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true' );
	$die = static fn() => static function () {
		throw new XFS188_Ajax_Done();
	};
	add_filter( 'wp_die_ajax_handler', $die );
	$GLOBALS['xfs188_status'] = 200;
	$status = static function ( $header, $code ) {
		$GLOBALS['xfs188_status'] = (int) $code;

		return $header;
	};
	add_filter( 'status_header', $status, 10, 2 );
	ob_start();
	try {
		do_action( 'wp_ajax_' . $action );
	} catch ( XFS188_Ajax_Done $done ) {
		// wp_send_json_*() ended the request.
	}
	$body = ob_get_clean();
	remove_filter( 'wp_die_ajax_handler', $die );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	remove_filter( 'status_header', $status, 10 );

	return array( $GLOBALS['xfs188_status'], json_decode( (string) $body, true ) );
}

function xfs188_mode( string $mode ): void {
	$settings = get_option( 'xfacets_settings', array() );
	$settings['general']['product']['filter_mode'] = $mode;
	update_option( 'xfacets_settings', $settings );
}

/** One REST refinement; returns the facets payload. */
function xfs188_refine( array $query = array() ): array {
	$_GET     = $query;
	$_REQUEST = $query;
	$request  = new WP_REST_Request( 'GET', '/xfacets/v1/search/products' );
	$request->set_query_params( $query );
	XFacets_Swatch_Repository::reset();
	XFacets_Swatch_Resolver::reset();

	return (array) ( (array) rest_do_request( $request )->get_data() )['facets'];
}

function xfs188_row( array $facets, string $slug, string $value ) {
	foreach ( $facets[ $slug ]['values'] ?? array() as $row ) {
		if ( (string) $row['slug'] === $value ) {
			return $row;
		}
	}

	return null;
}

function xfs188_without_swatches( array $facets ): array {
	foreach ( $facets as &$facet ) {
		foreach ( $facet['values'] as &$row ) {
			unset( $row['swatch'] );
		}
	}

	return $facets;
}

/** A real PNG in the Media Library; returns its attachment ID. */
function xfs188_image( string $name ): int {
	$image = imagecreatetruecolor( 300, 300 );
	imagefill( $image, 0, 0, imagecolorallocate( $image, 200, 180, 140 ) );
	ob_start();
	imagepng( $image );
	$bits   = wp_upload_bits( $name . '.png', null, (string) ob_get_clean() );
	$id     = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit' ), $bits['file'] );
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $bits['file'] ) );

	return (int) $id;
}

function xfs188_fixture(): array {
	$created = wc_create_attribute( array( 'name' => 'XFT188 Color', 'slug' => 'xft188color', 'type' => 'select', 'order_by' => 'menu_order', 'has_archives' => false ) );
	xfacets_false( is_wp_error( $created ), 'The attribute fixture could not be created.' );
	delete_transient( 'wc_attribute_taxonomies' );
	WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
	register_taxonomy( 'pa_xft188color', array( 'product' ), array( 'hierarchical' => false, 'label' => 'XFT188 Color', 'query_var' => true, 'public' => true ) );

	$terms = array();
	foreach ( array( 'black' => 'Black', 'white' => 'White', 'burgundy' => 'Burgundy' ) as $slug => $name ) {
		$terms[ $slug ] = (int) wp_insert_term( $name, 'pa_xft188color', array( 'slug' => $slug ) )['term_id'];
	}
	$products = array(
		array( 'black', 'Black' ),
		array( 'black', 'black' ),
		array( 'white', '0' ),
		array( 'burgundy', 'Burgundy' ),
		array( 'white', 'White' ),
	);
	foreach ( $products as $i => list( $term, $meta ) ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'XFT188 product ' . $i );
		$product->set_sku( 'xft188-' . $i );
		$product->set_regular_price( (string) ( 10 + $i ) );
		$product->set_status( 'publish' );
		$attribute = new WC_Product_Attribute();
		$attribute->set_id( wc_attribute_taxonomy_id_by_name( 'pa_xft188color' ) );
		$attribute->set_name( 'pa_xft188color' );
		$attribute->set_options( array( $terms[ $term ] ) );
		$attribute->set_visible( true );
		$product->set_attributes( array( $attribute ) );
		$product->update_meta_data( 'xft188_color', $meta );
		$product->save();
	}

	$form = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'XFT-188 swatches' ), true );
	update_option( 'xfacets_default_filter_form_id', $form );
	$facets = array();
	foreach ( array(
		'xft188-color' => array( 'product_attribute', 'pa_xft188color', 'checkbox', 'true', 'true' ),
		'xft188-tone'  => array( 'product_attribute', 'pa_xft188color', 'radio', 'true', 'false' ),
		'xft188-meta'  => array( 'meta_field', 'xft188_color', 'checkbox', 'true', 'false' ),
		'xft188-plain' => array( 'meta_field', 'xft188_color', 'checkbox', 'false', 'false' ),
	) as $slug => list( $source, $value, $display, $swatches, $exclude ) ) {
		$facet           = XFacets_Admin_Filter_Forms::save_posted_facet(
			array(
				'id' => 0, 'title' => $slug, 'slug' => $slug, 'source' => $source, 'display_type' => $display, 'show_when' => 'always',
				'show_see_more' => 'false', 'limit_visible_terms' => '20', 'order' => (string) count( $facets ),
				'source_value' => array( $source => $value ), 'use_swatches' => $swatches, 'enable_exclude' => $exclude,
			),
			$form
		);
		$facets[ $slug ] = $facet->get_id();
	}

	return array( 'terms' => $terms, 'form' => $form, 'facets' => $facets, 'cotton' => xfs188_image( 'xft188-cotton' ), 'linen' => xfs188_image( 'xft188-linen' ) );
}

$admin = (int) get_user_by( 'login', 'xft141-admin' )->ID;
wp_set_current_user( $admin );
delete_option( XFacets_Swatch_Repository::OPTION );
$GLOBALS['xfs188'] = xfs188_fixture();

$tests = array();

$tests['endpoints require the capability and a valid nonce'] = static function () use ( $admin ): void {
	$subscriber = wp_insert_user( array( 'user_login' => 'xft188-shopper', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	wp_set_current_user( $subscriber );
	list( $status, $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => '0', 'id' => '0', 'swatch' => '{}' ) );
	xfacets_same( array( 403, 'forbidden' ), array( $status, $body['data']['code'] ?? null ), 'A subscriber is refused.' );
	wp_set_current_user( $admin );
	list( $status, $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => '0', 'id' => '0', 'swatch' => '{}' ), 'not-a-nonce' );
	xfacets_same( array( 403, 'forbidden' ), array( $status, $body['data']['code'] ?? null ), 'A wrong nonce is refused.' );
	list( $status, $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => '0', 'id' => '0', 'swatch' => '{}' ), wp_create_nonce( 'xfacets-filter-forms-edit' ) );
	xfacets_same( array( 403, 'forbidden' ), array( $status, $body['data']['code'] ?? null ), "The facet editor's nonce does not authorize swatch writes." );
	xfacets_same( false, get_option( XFacets_Swatch_Repository::OPTION ), 'Nothing was stored.' );
};

$tests['saves land in one non-autoloaded option through the guarded writer'] = static function (): void {
	$f = $GLOBALS['xfs188'];
	list( $status, $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => '0', 'id' => '0', 'swatch' => wp_json_encode( array(
		'name' => 'Black', 'type' => 'color', 'color' => '#222222', 'mappings' => array(
			array( 'source' => 'product_attribute', 'field' => 'pa_xft188color', 'term_id' => $f['terms']['black'] ),
			array( 'source' => 'meta_field', 'field' => 'xft188_color', 'value' => 'Black' ),
		),
	) ) ) );
	xfacets_same( array( true, 1 ), array( $body['success'], $body['data']['library']['revision'] ), 'The first save inserts revision 1.' );
	global $wpdb;
	xfacets_same( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", XFacets_Swatch_Repository::OPTION ) ), 'The option is not autoloaded.' );
	list( , $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => '1', 'id' => '0', 'swatch' => wp_json_encode( array(
		'name' => 'Zero', 'type' => 'color', 'color' => '#00FF00', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'xft188_color', 'value' => '0' ) ),
	) ) ) );
	xfacets_same( '#00ff00', $body['data']['library']['swatches'][1]['color'], 'Colors are stored lower-case.' );
	list( , $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => '2', 'id' => '0', 'swatch' => wp_json_encode( array(
		'name' => 'Cotton', 'type' => 'image', 'attachment_id' => $f['cotton'], 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'xft188_color', 'value' => 'White' ) ),
	) ) ) );
	xfacets_same( 3, $body['data']['library']['revision'], 'An image swatch saves.' );
	xfacets_contains( 'xft188-cotton', $body['data']['library']['swatches'][2]['image']['thumb'], 'The admin view lists the Media Library thumbnail.' );
	list( $status, $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => '3', 'id' => '0', 'swatch' => wp_json_encode( array(
		'name' => 'Clash', 'type' => 'color', 'color' => '#111111', 'mappings' => array( array( 'source' => 'product_attribute', 'field' => 'pa_xft188color', 'term_id' => $f['terms']['black'] ) ),
	) ) ) );
	xfacets_same( array( false, 'conflict' ), array( $body['success'], $body['data']['code'] ), 'A mapped term cannot take a second swatch.' );
	list( $status, $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => '1', 'id' => '0', 'swatch' => wp_json_encode( array( 'name' => 'Late', 'type' => 'color', 'color' => '#123456', 'mappings' => array() ) ) ) );
	xfacets_same( array( false, 'stale_revision', 3 ), array( $body['success'], $body['data']['code'], $body['data']['library']['revision'] ), 'A stale editor is refused with the fresh library.' );
};

$tests['MariaDB: a concurrent writer at the same revision loses, and a racing first INSERT never upserts'] = static function (): void {
	$current = XFacets_Swatch_Repository::read_fresh();
	$add     = static fn( string $name, string $value ) => static fn( array $library ) => XFacets_Swatch_Library::with_swatch( $library, XFacets_Swatch_Library::normalize_swatch( array( 'name' => $name, 'type' => 'color', 'color' => '#abcdef', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'xft188_race', 'value' => $value ) ) ) ) );
	$inner   = null;
	$outer   = XFacets_Swatch_Repository::compare_and_write(
		$current['revision'],
		static function ( array $library ) use ( $current, $add, &$inner ) {
			// Another request commits while this one is between its read and its write.
			$inner = XFacets_Swatch_Repository::compare_and_write( $current['revision'], $add( 'Inner', 'inner' ) );

			return $add( 'Outer', 'outer' )( $library );
		}
	);
	xfacets_false( is_wp_error( $inner ), 'The inner writer committed.' );
	xfacets_same( 'xfacets_swatches_stale_revision', is_wp_error( $outer ) ? $outer->get_error_code() : 'committed', 'The outer guarded UPDATE matched no row.' );
	$stored = XFacets_Swatch_Repository::read_fresh();
	xfacets_same( array( 'Black', 'Zero', 'Cotton', 'Inner' ), array_column( $stored['swatches'], 'name' ), 'Nothing was overwritten or lost.' );
	xfacets_same( count( array_unique( array_column( $stored['swatches'], 'id' ) ) ), count( $stored['swatches'] ), 'IDs are unique.' );

	$backup = get_option( XFacets_Swatch_Repository::OPTION );
	delete_option( XFacets_Swatch_Repository::OPTION );
	$first = XFacets_Swatch_Repository::compare_and_write(
		0,
		static function ( array $library ) use ( $add ) {
			$theirs = XFacets_Swatch_Repository::compare_and_write( 0, $add( 'Theirs', 'theirs' ) );
			xfacets_false( is_wp_error( $theirs ), 'The concurrent first write committed.' );

			return $add( 'Mine', 'mine' )( $library );
		}
	);
	xfacets_same( 'xfacets_swatches_stale_revision', is_wp_error( $first ) ? $first->get_error_code() : 'committed', 'The losing first INSERT reports stale.' );
	xfacets_same( array( 'Theirs' ), array_column( XFacets_Swatch_Repository::read_fresh()['swatches'], 'name' ), 'The winner was not upserted over.' );
	delete_option( XFacets_Swatch_Repository::OPTION );
	add_option( XFacets_Swatch_Repository::OPTION, $backup, '', false );
	wp_cache_delete( XFacets_Swatch_Repository::OPTION, 'options' );
	xfacets_same( $stored['revision'], XFacets_Swatch_Repository::read_fresh()['revision'], 'Fixture restored.' );
};

$tests['MariaDB: suggestions are exact and the candidate window reads by primary key'] = static function (): void {
	global $wpdb;
	$all = array();
	$cursor = 0;
	do {
		$page   = XFacets_Swatch_Value_Provider::meta_values( 'xft188_color', '', $cursor );
		$all    = array_merge( $all, $page['values'] );
		$cursor = $page['cursor'];
	} while ( ! $page['complete'] );
	sort( $all, SORT_STRING );
	xfacets_same( array( '0', 'Black', 'Burgundy', 'White', 'black' ), $all, 'Byte-exact distinct values, including case variants and literal 0, under the real collation.' );
	$explain = $wpdb->get_row( $wpdb->prepare( "EXPLAIN SELECT meta_id, post_id, meta_key FROM {$wpdb->postmeta} WHERE meta_id > %d ORDER BY meta_id ASC LIMIT %d", 0, XFacets_Swatch_Value_Provider::WINDOW ), ARRAY_A );
	xfacets_same( array( 'range', 'PRIMARY' ), array( $explain['type'], $explain['key'] ), 'The candidate window is a primary-key range: ' . wp_json_encode( $explain ) );
	// A table larger than one request's budget (4 windows × 500 candidates): unrelated rows first,
	// then the swatch values, so one request must stop at its budget instead of reading the table.
	$post   = (int) get_posts( array( 'post_type' => 'product', 'numberposts' => 1, 'fields' => 'ids' ) )[0];
	$values = implode( ', ', array_fill( 0, 1000, $wpdb->prepare( '( %d, %s, %s )', $post, 'xft188_noise', 'x' ) ) );
	for ( $i = 0; $i < 5; $i++ ) {
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) VALUES {$values}" );
	}
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_id = meta_id + %d WHERE meta_key = 'xft188_color'", 100000 ) );
	$rows    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" );
	$counter = static fn() => array_sum( array_map( 'intval', $wpdb->get_col( "SHOW SESSION STATUS WHERE Variable_name IN ( 'Handler_read_first', 'Handler_read_key', 'Handler_read_next', 'Handler_read_rnd_next' )", 1 ) ) );
	$before  = $counter();
	$page    = XFacets_Swatch_Value_Provider::meta_values( 'xft188_color', '', 0 );
	$reads   = $counter() - $before;
	fwrite( STDERR, 'RECEIPT suggestions: EXPLAIN ' . wp_json_encode( $explain ) . "; one request: {$page['rows_examined']} candidates, $reads handler reads over $rows postmeta rows, complete=" . var_export( $page['complete'], true ) . "\n" );
	xfacets_same( array( array(), 2000, false ), array( $page['values'], $page['rows_examined'], $page['complete'] ), 'The first request stops at its budget inside the noise, honestly incomplete.' );
	xfacets_true( $reads < 2300, "Handler reads $reads stay near the 2,000-candidate budget, not the $rows-row table." );
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = 'xft188_noise'" );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_id = meta_id - %d WHERE meta_key = 'xft188_color'", 100000 ) );
	wp_cache_flush();
};

$tests['the WordPress fallback decorates first-paint and REST payloads identically'] = static function (): void {
	xfs188_mode( 'wp-query' );
	$GLOBALS['xfs188_transports'] = array();
	$facets = xfs188_refine();
	xfacets_same( array( 'type' => 'color', 'color' => '#222222' ), xfs188_row( $facets, 'xft188-color', 'black' )['swatch'] ?? null, 'Attribute term swatch.' );
	xfacets_false( isset( xfs188_row( $facets, 'xft188-color', 'white' )['swatch'] ), 'Unmapped term stays plain.' );
	xfacets_same( '#222222', xfs188_row( $facets, 'xft188-meta', 'Black' )['swatch']['color'] ?? null, 'Exact meta value.' );
	xfacets_false( isset( xfs188_row( $facets, 'xft188-meta', 'black' )['swatch'] ), 'Another case is another value.' );
	xfacets_same( '#00ff00', xfs188_row( $facets, 'xft188-meta', '0' )['swatch']['color'] ?? null, 'Literal 0.' );
	xfacets_same( 'image', xfs188_row( $facets, 'xft188-meta', 'White' )['swatch']['type'] ?? null, 'Image swatch.' );
	xfacets_contains( 'xft188-cotton', xfs188_row( $facets, 'xft188-meta', 'White' )['swatch']['src'] ?? '', 'From the Media Library.' );
	xfacets_same( array(), array_values( array_filter( $facets['xft188-plain']['values'], static fn( $r ) => isset( $r['swatch'] ) ) ), 'The opted-out facet has no swatch.' );
	xfacets_false( str_contains( wp_json_encode( $facets ), 'term_id' ), 'No term ID in the payload.' );
	xfacets_false( in_array( 'gateway', $GLOBALS['xfs188_transports'], true ), 'Answered by the WordPress engine, never the gateway.' );

	// First paint runs the same query outside REST and prints the same payload.
	$_GET = $_REQUEST = array();
	XFacets_Swatch_Repository::reset();
	$page = new \XFacets\Models\XFacets_Page_Facets();
	$page->query();
	$first_paint = json_decode( wp_json_encode( xfacets_map_facets_to_ui( $page->get_facets() ) ), true );
	xfacets_same( $facets, $first_paint, 'First paint and REST agree, swatches included.' );

	$filtered = xfs188_refine( array( 'f_xft188-color' => 'white', 'f_xft188-color_excluded' => 'black' ) );
	xfacets_same( array( 'white' ), $filtered['xft188-color']['selected_values'], 'Selections are untouched.' );
	xfacets_same( '#222222', xfs188_row( $filtered, 'xft188-color', 'black' )['swatch']['color'] ?? null, 'An excluded value keeps its swatch.' );
};

$tests['managed Elasticsearch decorates the same rows as the fallback'] = static function (): void {
	xfs188_mode( 'wp-query' );
	$fallback = xfs188_refine( array( 'f_xft188-meta' => 'Black' ) );
	xfs188_mode( 'elastic-search' );
	$GLOBALS['xfs188_transports'] = array();
	$managed = xfs188_refine( array( 'f_xft188-meta' => 'Black' ) );
	xfacets_same( array( 'gateway' ), array_values( array_unique( $GLOBALS['xfs188_transports'] ) ), 'Answered by the gateway.' );
	foreach ( array( 'xft188-color', 'xft188-meta', 'xft188-plain' ) as $slug ) {
		$swatches = static fn( $facets ) => array_column( array_map( static fn( $r ) => array( (string) $r['slug'], $r['swatch'] ?? null ), $facets[ $slug ]['values'] ), 1, 0 );
		xfacets_same( $swatches( $fallback ), $swatches( $managed ), "$slug: same swatch per value on both engines." );
	}
	xfs188_mode( 'wp-query' );
};

$tests['turning the facet option off restores the exact feature-off payload'] = static function (): void {
	xfs188_mode( 'wp-query' );
	$on = xfs188_refine();
	foreach ( array( 'xft188-color', 'xft188-tone', 'xft188-meta' ) as $slug ) {
		$facet = xfacets_factory_create_facet( $GLOBALS['xfs188']['facets'][ $slug ] );
		$facet->set_use_swatches( false );
		$facet->save();
	}
	$off = xfs188_refine();
	xfacets_same( xfs188_without_swatches( $on ), $off, 'Labels, counts, order and selections are unchanged.' );
	foreach ( array( 'xft188-color', 'xft188-tone', 'xft188-meta' ) as $slug ) {
		$facet = xfacets_factory_create_facet( $GLOBALS['xfs188']['facets'][ $slug ] );
		$facet->set_use_swatches( true );
		$facet->save();
	}
};

$tests['a deleted attachment or term falls back; deleting a swatch keeps the catalog'] = static function (): void {
	$f      = $GLOBALS['xfs188'];
	$linen  = $f['linen'];
	$lib    = XFacets_Swatch_Repository::read_fresh();
	list( , $body ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => (string) $lib['revision'], 'id' => '0', 'swatch' => wp_json_encode( array(
		'name' => 'Linen', 'type' => 'image', 'attachment_id' => $linen, 'mappings' => array( array( 'source' => 'product_attribute', 'field' => 'pa_xft188color', 'term_id' => $f['terms']['burgundy'] ) ),
	) ) ) );
	xfacets_same( 'image', xfs188_row( xfs188_refine(), 'xft188-color', 'burgundy' )['swatch']['type'] ?? null, 'Fixture: burgundy shows linen.' );
	wp_delete_attachment( $linen, true );
	xfacets_same( array( 'slug' => 'burgundy', 'label' => 'Burgundy', 'count' => 1 ), xfs188_row( xfs188_refine(), 'xft188-color', 'burgundy' ), 'A deleted image falls back to the plain value.' );
	$view = XFacets_Admin_Swatches::admin_view( XFacets_Swatch_Repository::read_fresh() );
	xfacets_true( end( $view['swatches'] )['image']['missing'], 'The admin flags the missing image.' );

	$id = end( $body['data']['library']['swatches'] )['id'];
	$revision = XFacets_Swatch_Repository::read_fresh()['revision'];
	list( , $deleted ) = xfs188_ajax( 'xfacets_swatches_delete', array( 'revision' => (string) $revision, 'id' => (string) $id ) );
	xfacets_true( $deleted['success'], 'Deleted.' );
	xfacets_false( in_array( $id, array_column( XFacets_Swatch_Repository::read_fresh()['swatches'], 'id' ), true ), 'The swatch and its mapping are gone.' );
	xfacets_true( get_term( $f['terms']['burgundy'], 'pa_xft188color' ) instanceof WP_Term, 'The term remains.' );
	xfacets_same( 5, (int) ( new WP_Query( array( 'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids', 's' => 'XFT188 product' ) ) )->found_posts, 'Products remain.' );
	xfacets_true( get_post( $f['cotton'] ) instanceof WP_Post, 'Other attachments remain.' );

	wp_update_term( $f['terms']['black'], 'pa_xft188color', array( 'slug' => 'black-renamed' ) );
	xfacets_same( '#222222', xfs188_row( xfs188_refine(), 'xft188-color', 'black-renamed' )['swatch']['color'] ?? null, 'A renamed slug keeps its mapping by term ID.' );
	wp_update_term( $f['terms']['black'], 'pa_xft188color', array( 'slug' => 'black' ) );
};

$tests['export then import on this site changes nothing; a conflicting file changes nothing either'] = static function (): void {
	$form = $GLOBALS['xfs188']['form'];
	// An entry without values, and an image swatch whose attachment is then deleted.
	$gone = xfs188_image( 'xft188-gone' );
	foreach ( array(
		array( 'name' => 'Palette', 'type' => 'color', 'color' => '#445566', 'mappings' => array() ),
		array( 'name' => 'Gone image', 'type' => 'image', 'attachment_id' => $gone, 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'xft188_color', 'value' => 'Gone' ) ) ),
	) as $swatch ) {
		list( , $saved ) = xfs188_ajax( 'xfacets_swatches_save', array( 'revision' => (string) XFacets_Swatch_Repository::read_fresh()['revision'], 'id' => '0', 'swatch' => wp_json_encode( $swatch ) ) );
		xfacets_true( $saved['success'], 'Fixture entry saved: ' . $swatch['name'] );
	}
	wp_delete_attachment( $gone, true );
	$library = XFacets_Swatch_Repository::read_fresh();
	$export  = array(
		$form => array(
			'id'             => $form,
			'name'           => 'XFT-188 swatches',
			'facets'         => array_map( static fn( $facet ) => $facet->to_admin_array(), xfacets_get_filter_form( $form )->get_facets() ),
			'swatch_library' => XFacets_Swatch_Import::export_library( $library ),
		),
	);
	$import = static function ( array $file ): ?string {
		$path = wp_tempnam( 'xft188-import' );
		file_put_contents( $path, wp_json_encode( $file ) );
		$_POST  = array( 'action' => 'xfacets-import-forms', '_xfacets_nonce' => wp_create_nonce( 'xfacets-import-forms' ) );
		$_FILES = array( 'file' => array( 'tmp_name' => $path, 'size' => filesize( $path ) ) );
		$died   = null;
		$handler = static function () use ( &$died ) {
			return static function ( $message ) use ( &$died ) {
				$died = is_string( $message ) ? $message : 'died';
				throw new XFS188_Ajax_Done();
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			XFacets_Admin_Filter_Forms::import_filter_forms();
		} catch ( XFS188_Ajax_Done $done ) {
			// Refused.
		}
		remove_filter( 'wp_die_handler', $handler );

		return $died;
	};
	$exported_gone = array_values( array_filter( $export[ $form ]['swatch_library']['swatches'], static fn( $s ) => 'Gone image' === $s['name'] ) )[0];
	xfacets_same( array( 'missing' => true ), $exported_gone['image'], 'The deleted image exports as missing, with no URL.' );
	xfacets_same( null, $import( json_decode( wp_json_encode( $export ), true ) ), 'The export imports cleanly.' );
	$after = XFacets_Swatch_Repository::read_fresh();
	xfacets_same( $library['swatches'], $after['swatches'], 'Re-importing the same library adds nothing, the missing image and the empty entry included.' );

	// The same file restores everything into an empty library.
	delete_option( XFacets_Swatch_Repository::OPTION );
	wp_cache_delete( XFacets_Swatch_Repository::OPTION, 'options' );
	xfacets_same( null, $import( json_decode( wp_json_encode( $export ), true ) ), 'The export restores an empty library.' );
	$restored = XFacets_Swatch_Repository::read_fresh();
	xfacets_same( array_column( $library['swatches'], 'name' ), array_column( $restored['swatches'], 'name' ), 'Every entry is back, including Palette and Gone image.' );
	$restored_gone = array_values( array_filter( $restored['swatches'], static fn( $s ) => 'Gone image' === $s['name'] ) )[0];
	xfacets_same( array( 0, '', array( array( 'source' => 'meta_field', 'field' => 'xft188_color', 'value' => 'Gone' ) ) ), array( $restored_gone['attachment_id'], $restored_gone['pending_url'], $restored_gone['mappings'] ), 'The missing image waits for a choice; its value is kept.' );
	xfacets_same( null, $import( json_decode( wp_json_encode( $export ), true ) ), 'A second restore is accepted.' );
	xfacets_same( $restored['swatches'], XFacets_Swatch_Repository::read_fresh()['swatches'], 'And adds nothing.' );
	$after = XFacets_Swatch_Repository::read_fresh();
	xfacets_contains( (string) $GLOBALS['xfs188']['cotton'], wp_json_encode( array_column( $after['swatches'], 'attachment_id' ) ), 'The image resolved to the same local attachment by its URL.' );
	$facets_before = array_map( static fn( $facet ) => $facet->get_id(), xfacets_get_filter_form( $form )->get_facets() );

	$conflict = $export;
	$conflict[ $form ]['swatch_library']['swatches'][0]['color'] = '#000000';
	$died = $import( $conflict );
	xfacets_contains( 'Nothing was changed', (string) $died, 'A conflicting file is refused.' );
	xfacets_same( $facets_before, array_map( static fn( $facet ) => $facet->get_id(), xfacets_get_filter_form( $form )->get_facets() ), 'The form facets were not deleted.' );
	xfacets_same( $after, XFacets_Swatch_Repository::read_fresh(), 'The library is unchanged.' );

	$foreign = $export;
	$foreign[ $form ]['swatch_library']['swatches'] = array( array(
		'name' => 'Foreign', 'type' => 'image', 'image' => array( 'url' => 'https://other.invalid/wp-content/uploads/xft188-cotton.png', 'attachment_id' => $GLOBALS['xfs188']['cotton'] ),
		'mappings' => array( array( 'source' => 'meta_field', 'field' => 'xft188_color', 'value' => 'Burgundy' ) ),
	) );
	xfacets_same( null, $import( $foreign ), 'A foreign image imports as awaiting selection.' );
	$pending = end( XFacets_Swatch_Repository::read_fresh()['swatches'] );
	xfacets_same( array( 0, 'https://other.invalid/wp-content/uploads/xft188-cotton.png' ), array( $pending['attachment_id'], $pending['pending_url'] ), 'The exported ID of a real local image was not trusted.' );
	xfacets_false( isset( xfs188_row( xfs188_refine(), 'xft188-meta', 'Burgundy' )['swatch'] ), 'The storefront shows the plain value.' );
	xfacets_false( str_contains( wp_json_encode( xfs188_refine() ), 'other.invalid' ), 'The pending URL is never sent to shoppers.' );
};

$tests['the form data-state carries the effective flags'] = static function (): void {
	$state = json_decode( wp_json_encode( xfacets_map_facets_to_app_state( xfacets_get_filter_form( $GLOBALS['xfs188']['form'] )->get_facets() ) ), true );
	xfacets_same( array( true, true, true, false ), array( $state['xft188-color']['use_swatches'], $state['xft188-tone']['use_swatches'], $state['xft188-meta']['use_swatches'], $state['xft188-plain']['use_swatches'] ), 'Effective use_swatches.' );
	xfacets_same( array( true, false ), array( $state['xft188-color']['enable_exclude'], $state['xft188-tone']['enable_exclude'] ), 'Exclusion stays checkbox-only.' );
};

// Managed Main through the simulated control plane, then the real full sync.
xft_int_update_boundary_state( array( 'slot' => 1, 'revision' => 7, 'dpa_status' => 'accepted_current', 'gateway_fault' => null, 'control_plane_fault' => null ) );
$xfs188_settings         = get_option( 'xfacets_settings', array() );
$xfs188_settings         = is_array( $xfs188_settings ) ? $xfs188_settings : array();
$xfs188_settings['auth'] = array( 'licence_key' => 'synthetic-licence-key', 'licence_secret' => 'synthetic-licence-secret' );
update_option( 'xfacets_settings', $xfs188_settings );
update_option( XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION, 'synthetic-installation-xft188-0001', false );
xfacets_false( is_wp_error( \XFacets\Indexables\XFacets_Index_Slot_Assignment::store( \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xft_int_assignment_payload( 1, 7 ) ) ) ), 'The Main assignment fixture was rejected.' );
xfacets()->gateway_client->flush_entitlement();
xfs188_mode( 'elastic-search' );
WP_CLI::runcommand( 'xfacets index rebuild --yes --force', array( 'launch' => false, 'exit_error' => true ) );

fwrite( STDERR, 'RECEIPT runtime: WordPress ' . get_bloginfo( 'version' ) . ', WooCommerce ' . WC()->version . ', ' . $GLOBALS['wpdb']->db_server_info() . ', PHP ' . PHP_VERSION . "\n" );
xfacets_run( $tests, 'XFT-188 swatches integration' );

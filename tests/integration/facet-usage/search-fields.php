<?php
/**
 * XFT-169 independent search fields and Text/Exact/Prefix matching in a real WordPress runtime.
 * Run with `runtime.sh search-fields` on a fresh runtime (`runtime.sh up`).
 *
 * Real here: WordPress, WooCommerce products and tags, the facet CRUD path
 * (`XFacets_Admin_Filter_Forms::save_posted_facet()`), the Search Bar repository, the REST product
 * and suggestion routes, the gateway client, the full sync and es-gateway on a throwaway
 * Elasticsearch node built from `XFT_INT_SERVER_ROOT`. Every managed listing is checked to have
 * used the gateway; the same checks then run on the WordPress fallback. Simulated: the control
 * plane and DNS/TLS (network-boundary.php). All data is synthetic, with `xft169-` names.
 *
 * The run leaves the form as the default form with a SKU-only Exact facet, a descriptive Text
 * facet and a mixed Search Bar, for `search-fields-browser.mjs`.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Search_Config_Repository' ) ) {
	fwrite( STDERR, "Run this through runtime.sh search-fields in the integration runtime.\n" );
	exit( 1 );
}

require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-filter-forms.php';
require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

$GLOBALS['xfs169_transports'] = array();
add_action(
	'xfacets_after_page_facets_query',
	static function ( $result ): void {
		$GLOBALS['xfs169_transports'][] = is_object( $result ) ? (string) ( $result->product_transport ?? 'wordpress' ) : '';
	}
);

const XFS169_PRODUCTS = array(
	'3-IMP-8C'   => array( 'Imperial cartridge 3 position', 'delta' ),
	'3-IMP-8CX'  => array( 'Imperial cartridge extended', 'delta' ),
	'13-IMP-8C'  => array( 'Imperial thirteen cartridge', 'delta' ),
	'3-IMP-8'    => array( 'Imperial short cartridge', 'kohler' ),
	'FK79'       => array( 'Faucet knob 79', 'kohler' ),
	'FK790'      => array( 'Faucet knob 790', 'kohler' ),
	'XFK79'      => array( 'Extra faucet knob', 'moen' ),
	'FK79-B'     => array( 'Faucet knob 79 black', 'kohler' ),
	'18.30.082'  => array( 'Valve seat 18 30', 'moen' ),
	'18.30.0821' => array( 'Valve seat long', 'moen' ),
	'18-30-082'  => array( 'Valve seat hyphen', 'moen' ),
	'BR-16'      => array( 'Broach adapter 16 point', 'delta' ),
	'CT-1'       => array( 'Cartrige for Imperial', 'delta' ),
);

function xfs169_field( string $source, string $value, $weight, string $match ): array {
	return array( 'source' => $source, 'source_value' => $value, 'weight' => (string) $weight, 'match' => $match );
}

function xfs169_descriptive(): array {
	return array(
		xfs169_field( 'post_content', 'post_title', 5, 'text' ),
		xfs169_field( 'post_content', 'post_excerpt', 2, 'text' ),
		xfs169_field( 'post_content', 'post_content', 2, 'text' ),
	);
}

/** Save one Search facet through the admin CRUD path, as the editor posts it. */
function xfs169_save_facet( int $id, string $slug, array $fields, int $form, int $order ) {
	return XFacets_Admin_Filter_Forms::save_posted_facet(
		array(
			'id' => $id, 'title' => $slug, 'slug' => $slug, 'source' => 'search_fields', 'display_type' => 'search',
			'source_value' => array(), 'show_when' => 'always', 'show_see_more' => 'false', 'limit_visible_terms' => '',
			'order' => $order, 'search_fields' => $fields,
		),
		$form
	);
}

function xfs169_fixture(): array {
	$existing = get_option( 'xft169_int_fixture' );
	if ( is_array( $existing ) ) {
		return $existing;
	}

	$ids = array();
	foreach ( XFS169_PRODUCTS as $sku => list( $title, $brand ) ) {
		$product = new WC_Product_Simple();
		$product->set_name( $title );
		$product->set_sku( $sku );
		$product->set_regular_price( '10' );
		$product->set_status( 'publish' );
		$product->set_short_description( 'Synthetic xft169 fixture.' );
		$ids[ $sku ] = $product->save();
		wp_set_object_terms( $ids[ $sku ], array( 'xft169-' . $brand ), 'product_tag' );
	}

	$form = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'XFT-169 form' ), true );
	$code = xfs169_save_facet( 0, 'xft169-code', array( xfs169_field( 'meta_field', '_sku', 6, 'exact' ) ), $form, 0 );
	$desc = xfs169_save_facet( 0, 'xft169-desc', xfs169_descriptive(), $form, 1 );
	xfacets_false( is_wp_error( $code ) || is_wp_error( $desc ), 'The Search facets could not be saved through CRUD.' );

	// A facet saved before facets owned fields: the CRUD path no longer allows it, so remove the
	// field list the way an older plugin version would have left the post.
	$legacy = xfs169_save_facet( 0, 'xft169-legacy', xfs169_descriptive(), $form, 2 );
	delete_post_meta( $legacy->get_id(), '_search_fields' );

	$page = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'xft169-search', 'post_name' => 'xft169-search', 'post_content' => '[xfacets_filter_form form-id="' . $form . '"][xfacets_search_results]' ), true );
	update_option( 'xfacets_default_filter_form_id', $form );
	update_option( 'xfacets_initial_form_setup', true );

	$fixture = array( 'ids' => $ids, 'form' => $form, 'page' => $page, 'code' => $code->get_id(), 'desc' => $desc->get_id(), 'legacy' => $legacy->get_id() );
	update_option( 'xft169_int_fixture', $fixture, false );

	return $fixture;
}

function xfs169_save_search_bar( array $fields, int $results_page ): array {
	$settings                    = ( new XFacets_Search_Config_Repository() )->get()['search_bar'];
	$settings['fields']          = $fields;
	$settings['results_page_id'] = $results_page;
	$saved                       = ( new XFacets_Search_Config_Repository() )->save_search_bar( $settings, get_current_user_id() );
	xfacets_false( is_wp_error( $saved ), 'The Search Bar could not be saved.' );

	return $saved;
}

function xfs169_mode( string $mode ): void {
	$settings = get_option( 'xfacets_settings', array() );
	$settings['general']['product']['filter_mode'] = $mode;
	update_option( 'xfacets_settings', $settings );
}

/** One REST refinement, as the Vue app sends it; returns the SKUs of the listing. */
function xfs169_refine( array $query ): array {
	$_GET     = $query;
	$_REQUEST = $query;
	$request  = new WP_REST_Request( 'GET', '/xfacets/v1/search/products' );
	$request->set_query_params( $query );
	$data = (array) rest_do_request( $request )->get_data();
	preg_match_all( '/\bpost-(\d+)\b/', (string) ( $data['html'] ?? '' ), $matches );
	$skus = array();
	foreach ( array_unique( array_map( 'intval', $matches[1] ) ) as $id ) {
		$skus[] = (string) get_post_meta( $id, '_sku', true );
	}
	sort( $skus );

	return array( 'count' => (int) ( $data['count'] ?? -1 ), 'skus' => $skus );
}

function xfs169_suggest( string $query ): array {
	$request = new WP_REST_Request( 'GET', '/xfacets/v1/search/suggest' );
	$request->set_query_params( array( 'q' => $query ) );
	$response = rest_do_request( $request );
	$data     = (array) $response->get_data();
	$skus     = array_map( static fn( $product ) => (string) get_post_meta( (int) $product['id'], '_sku', true ), (array) ( $data['products'] ?? array() ) );
	sort( $skus );

	return array( 'status' => $response->get_status(), 'skus' => $skus, 'cache' => $response->get_headers()['X-XFacets-Cache'] ?? '' );
}

/** The checks shared by managed Elasticsearch and the WordPress fallback. */
function xfs169_matching_checks( string $label ): void {
	$expect = static function ( array $query, array $skus, string $why ) use ( $label ): void {
		$result = xfs169_refine( $query );
		xfacets_same( $skus, $result['skus'], "{$label}: {$why}" );
		xfacets_same( count( $skus ), $result['count'], "{$label}: count for {$why}" );
	};

	$expect( array( 'f_xft169-code' => '3-IMP-8C' ), array( '3-IMP-8C' ), 'Exact 3-IMP-8C returns only that SKU (not 3-IMP-8CX, 13-IMP-8C, 3-IMP-8).' );
	$expect( array( 'f_xft169-code' => '3-imp-8c' ), array( '3-IMP-8C' ), 'Exact is case-insensitive.' );
	$expect( array( 'f_xft169-code' => 'FK79' ), array( 'FK79' ), 'Exact FK79 excludes FK790, XFK79 and FK79-B.' );
	$expect( array( 'f_xft169-code' => '18.30.082' ), array( '18.30.082' ), 'Exact keeps dots: not 18.30.0821 or 18-30-082.' );
	$expect( array( 'f_xft169-code' => '18-30-082' ), array( '18-30-082' ), 'Exact keeps hyphens distinct from dots.' );
	$expect( array( 'f_xft169-code' => '3-IMP-8D' ), array(), 'Exact has no typo tolerance: zero results.' );
	// Text keeps its documented semantics: Elasticsearch tolerates the "Cartrige" typo; the
	// WordPress fallback is word search without relevance or typo tolerance.
	$descriptive = array( '13-IMP-8C', '3-IMP-8', '3-IMP-8C', '3-IMP-8CX' );
	$expect( array( 'f_xft169-desc' => 'cartridge' ), 'managed' === $label ? array_merge( $descriptive, array( 'CT-1' ) ) : $descriptive, 'Descriptive Text search.' );
	$expect( array( 'f_xft169-code' => '3-IMP-8C', 'f_xft169-desc' => 'cartridge' ), array( '3-IMP-8C' ), 'Two populated search inputs intersect.' );
	$expect( array( 'f_xft169-code' => 'FK79', 'f_xft169-desc' => 'broach' ), array(), 'Intersecting inputs with no common product return zero.' );
	$expect( array( 'f_xft169-legacy' => 'cartridge' ), array(), 'A facet without its own fields matches nothing, never a shared corpus.' );
}

wp_set_current_user( (int) get_user_by( 'login', 'xft141-admin' )->ID );
$GLOBALS['xfs169'] = xfs169_fixture();

// Managed Main through the simulated control plane, then the real full sync.
xft_int_update_boundary_state( array( 'slot' => 1, 'revision' => 7, 'dpa_status' => 'accepted_current', 'gateway_fault' => null, 'control_plane_fault' => null ) );
$xfs169_settings         = get_option( 'xfacets_settings', array() );
$xfs169_settings         = is_array( $xfs169_settings ) ? $xfs169_settings : array();
$xfs169_settings['auth'] = array( 'licence_key' => 'synthetic-licence-key', 'licence_secret' => 'synthetic-licence-secret' );
update_option( 'xfacets_settings', $xfs169_settings );
update_option( XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION, 'synthetic-installation-xft169-0001', false );
xfacets_false( is_wp_error( \XFacets\Indexables\XFacets_Index_Slot_Assignment::store( \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xft_int_assignment_payload( 1, 7 ) ) ) ), 'The Main assignment fixture was rejected.' );
xfacets()->gateway_client->flush_entitlement();
xfs169_save_search_bar( array( xfs169_field( 'post_content', 'post_title', 5, 'text' ), xfs169_field( 'meta_field', '_sku', 6, 'exact' ) ), $GLOBALS['xfs169']['page'] );
xfs169_mode( 'elastic-search' );
WP_CLI::runcommand( 'xfacets index rebuild --yes --force', array( 'launch' => false, 'exit_error' => true ) );

$tests = array();

$tests['managed_matching_modes_use_the_gateway'] = static function (): void {
	xfs169_mode( 'elastic-search' );
	$GLOBALS['xfs169_transports'] = array();
	xfs169_matching_checks( 'managed' );
	xfacets_same( array( 'gateway' ), array_values( array_unique( $GLOBALS['xfs169_transports'] ) ), 'Every managed listing must be answered by the gateway, never the fallback.' );
};

$tests['managed_prefix_change_through_crud_stays_isolated'] = static function (): void {
	$f        = $GLOBALS['xfs169'];
	$bar      = get_option( XFacets_Search_Config_Repository::OPTION_NAME );
	$desc     = get_post_meta( $f['desc'], '_search_fields', true );
	$saved    = xfs169_save_facet( $f['code'], 'xft169-code', array( xfs169_field( 'meta_field', '_sku', 6, 'prefix' ) ), $f['form'], 0 );
	xfacets_false( is_wp_error( $saved ), 'Switching the code facet to Prefix failed.' );
	xfacets_same( $bar, get_option( XFacets_Search_Config_Repository::OPTION_NAME ), 'Saving a facet must not change the Search Bar.' );
	xfacets_same( $desc, get_post_meta( $f['desc'], '_search_fields', true ), 'Saving a facet must not change another facet.' );
	xfacets_same( 'prefix', ( new \XFacets\Models\Facets\XFacets_Facet( $f['code'] ) )->get_search_fields()[0]['match'], 'The facet must reload its own mode.' );

	xfs169_mode( 'elastic-search' );
	xfacets_same( array( '3-IMP-8', '3-IMP-8C', '3-IMP-8CX' ), xfs169_refine( array( 'f_xft169-code' => '3-IMP' ) )['skus'], 'Prefix 3-IMP includes only whole-value prefixes, not 13-IMP-8C.' );
	xfacets_same( array( 'FK79', 'FK79-B', 'FK790' ), xfs169_refine( array( 'f_xft169-code' => 'fk79' ) )['skus'], 'Prefix fk79 excludes XFK79.' );
	xfacets_same( array(), xfs169_refine( array( 'f_xft169-code' => '8C' ) )['skus'], 'Prefix never matches a substring.' );
	xfs169_mode( 'wp-query' );
	xfacets_same( array( '3-IMP-8', '3-IMP-8C', '3-IMP-8CX' ), xfs169_refine( array( 'f_xft169-code' => '3-IMP' ) )['skus'], 'The WordPress fallback keeps Prefix strict.' );

	$restored = xfs169_save_facet( $f['code'], 'xft169-code', array( xfs169_field( 'meta_field', '_sku', 6, 'exact' ) ), $f['form'], 0 );
	xfacets_false( is_wp_error( $restored ), 'Restoring Exact failed.' );
	xfs169_mode( 'elastic-search' );
};

$tests['invalid_crud_save_changes_nothing'] = static function (): void {
	$f      = $GLOBALS['xfs169'];
	$before = get_post_meta( $f['code'], '_search_fields', true );
	xfacets_true( is_wp_error( xfs169_save_facet( $f['code'], 'xft169-code', array( xfs169_field( 'post_content', 'post_content', 2, 'exact' ) ), $f['form'], 0 ) ), 'Exact content must be rejected.' );
	xfacets_same( $before, get_post_meta( $f['code'], '_search_fields', true ), 'A rejected save must leave the stored fields untouched.' );
};

$tests['search_bar_results_and_suggestions_use_its_own_fields'] = static function (): void {
	xfs169_mode( 'elastic-search' );
	$result = xfs169_refine( array( 'xfacets_q' => '18.30.082' ) );
	xfacets_true( in_array( '18.30.082', $result['skus'], true ), 'The Search Bar results contain the exact SKU.' );
	xfacets_false( in_array( '18.30.0821', $result['skus'], true ), 'The strict SKU field must not admit 18.30.0821 through the SKU field.' );

	$suggest = xfs169_suggest( '18.30.082' );
	xfacets_same( 200, $suggest['status'], 'Suggestions must be served by a capable gateway.' );
	xfacets_true( in_array( '18.30.082', $suggest['skus'], true ), 'Product suggestions contain the exact SKU.' );
	xfacets_same( array_values( array_intersect( $suggest['skus'], $result['skus'] ) ), $suggest['skus'], 'Every suggested product is also a submitted result.' );

	// A SKU-only Search Bar: suggestions and results are exactly the SKU.
	xfs169_save_search_bar( array( xfs169_field( 'meta_field', '_sku', 6, 'exact' ) ), $GLOBALS['xfs169']['page'] );
	xfacets_same( array( 'FK79' ), xfs169_refine( array( 'xfacets_q' => 'FK79' ) )['skus'], 'SKU-only Search Bar results.' );
	$first = xfs169_suggest( 'FK79' );
	xfacets_same( array( 'FK79' ), $first['skus'], 'SKU-only Search Bar suggestions.' );
	xfacets_same( 'MISS', $first['cache'], 'A Search Bar change must not reuse an earlier cached response.' );
	xfacets_same( 'HIT', xfs169_suggest( 'FK79' )['cache'], 'An unchanged configuration is served from cache.' );

	xfs169_save_search_bar( array( xfs169_field( 'meta_field', '_sku', 6, 'prefix' ) ), $GLOBALS['xfs169']['page'] );
	$prefix = xfs169_suggest( 'FK79' );
	xfacets_same( 'MISS', $prefix['cache'], 'Changing the matching mode invalidates cached suggestions.' );
	xfacets_same( array( 'FK79', 'FK79-B', 'FK790' ), $prefix['skus'], 'Prefix Search Bar suggestions.' );

	$http = array_map( 'json_decode', array_filter( explode( "\n", (string) file_get_contents( XFT_INT_STATE_DIR . '/http.jsonl' ) ) ) );
	$sent = array_values( array_filter( $http, static fn( $entry ) => isset( $entry->path ) && '/api/v1/search/suggest' === $entry->path ) );
	xfacets_same( 'prefix', end( $sent )->body->fields[0]->match ?? null, 'The suggestion request must carry the Search Bar matching mode.' );

	xfs169_save_search_bar( array( xfs169_field( 'post_content', 'post_title', 5, 'text' ), xfs169_field( 'meta_field', '_sku', 6, 'exact' ) ), $GLOBALS['xfs169']['page'] );
};

$tests['wordpress_fallback_keeps_strict_modes_and_isolation'] = static function (): void {
	xfs169_mode( 'wp-query' );
	$GLOBALS['xfs169_transports'] = array();
	xfs169_matching_checks( 'fallback' );
	xfacets_false( in_array( 'gateway', $GLOBALS['xfs169_transports'], true ), 'The fallback run must not use the gateway.' );
	xfs169_mode( 'elastic-search' );
};

xfacets_run( $tests, 'XFT-169 search field integration' );

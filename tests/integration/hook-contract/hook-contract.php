<?php
/**
 * XFT-194 extension contracts in a real WordPress/WooCommerce runtime, over real HTTP.
 *
 * Run through tests/integration/hook-contract/run.sh, which builds a fresh disposable runtime with
 * runtime.sh, links fixture-plugin.php as a must-use plugin, starts `runtime.sh serve` and then
 * calls `runtime.sh wp eval-file` on this file.
 *
 * Real here: WordPress, WooCommerce products, global attributes, terms and meta, the swatch
 * library, the facet CRUD path, the Shop main query (`posts_pre_query`), the results shortcode, the
 * filter-form and search-results blocks, the REST product refinement and autosuggest routes, the
 * gateway client and es-gateway on a throwaway Elasticsearch node (the catalogue is synced through
 * the real sync), and the WordPress fallback on MariaDB. Every listing is a real HTTP request to
 * the runtime's PHP server; every callback is an ordinary `add_filter()`/`add_action()` in the
 * fixture must-use plugin. Simulated: the control plane and DNS/TLS (network-boundary.php), and
 * one managed transport failure (its `gateway_fault`). The facet-order visibility probe, an admin
 * computation, is called directly in this process. All data is synthetic, named `xft194-`.
 *
 * Optional: XFT194_EVIDENCE_DIR receives `php-receipts.json`, the sanitized receipts of each check.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Search_Config_Repository' ) ) {
	fwrite( STDERR, "Run this through tests/integration/hook-contract/run.sh.\n" );
	exit( 1 );
}

require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-filter-forms.php';
require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

const XFT194_OBSERVER_KEYS = array( 'contract', 'surface', 'engine', 'fallback_reason', 'count', 'count_relation', 'page', 'per_page', 'sort', 'language', 'search_active' );
const XFT194_CONTEXT_KEYS  = array( 'contract', 'surface', 'engine', 'language', 'locale', 'search_active' );
const XFT194_FACET_KEYS    = array( 'id', 'form_id', 'slug', 'type', 'display_type', 'source', 'source_value' );
const XFT194_PER_PAGE      = 4;

// name, colour, gift wrap, price.
const XFT194_PRODUCTS = array(
	'xft194-alpha'   => array( 'XFT194 Alpha mug', 'red', 'yes', 10 ),
	'xft194-beta'    => array( 'XFT194 Beta mug', 'red', 'no', 20 ),
	'xft194-gamma'   => array( 'XFT194 Gamma bowl', 'green', 'yes', 30 ),
	'xft194-delta'   => array( 'XFT194 Delta bowl', 'blue', 'no', 40 ),
	'xft194-epsilon' => array( 'XFT194 Epsilon plate', 'blue', 'yes', 50 ),
	'xft194-zeta'    => array( 'XFT194 Zeta plate', 'black', 'no', 60 ),
);

$GLOBALS['xft194_evidence'] = array();

// --- Fixture --------------------------------------------------------------------------------

/** The synthetic catalogue, form, swatches and pages; idempotent per runtime. */
function xft194_fixture(): array {
	$existing = get_option( 'xft194_int_fixture' );
	if ( is_array( $existing ) ) {
		return $existing;
	}

	$created = wc_create_attribute( array( 'name' => 'XFT194 Colour', 'slug' => 'xft194colour', 'type' => 'select', 'order_by' => 'menu_order', 'has_archives' => false ) );
	xfacets_false( is_wp_error( $created ), 'The attribute could not be created.' );
	delete_transient( 'wc_attribute_taxonomies' );
	WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
	register_taxonomy( 'pa_xft194colour', array( 'product' ), array( 'hierarchical' => false, 'label' => 'XFT194 Colour', 'query_var' => true, 'public' => true ) );
	$terms = array();
	foreach ( array( 'red' => 'Red', 'green' => 'Green', 'blue' => 'Blue', 'black' => 'Black' ) as $slug => $name ) {
		$terms[ $slug ] = (int) wp_insert_term( $name, 'pa_xft194colour', array( 'slug' => $slug ) )['term_id'];
	}
	$category = (int) wp_insert_term( 'XFT194 Tableware', 'product_cat', array( 'slug' => 'xft194-tableware' ) )['term_id'];

	$ids = array();
	foreach ( XFT194_PRODUCTS as $sku => list( $name, $colour, $wrap, $price ) ) {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_sku( $sku );
		$product->set_regular_price( (string) $price );
		$product->set_status( 'publish' );
		$product->set_category_ids( array( $category ) );
		$attribute = new WC_Product_Attribute();
		$attribute->set_id( wc_attribute_taxonomy_id_by_name( 'pa_xft194colour' ) );
		$attribute->set_name( 'pa_xft194colour' );
		$attribute->set_options( array( $terms[ $colour ] ) );
		$attribute->set_visible( true );
		$product->set_attributes( array( $attribute ) );
		$product->update_meta_data( 'gift_wrap', $wrap );
		$ids[ $sku ] = $product->save();
	}

	// Colour swatches for three of the four colours, through the swatch library's own writer.
	$library = XFacets_Swatch_Repository::read_fresh();
	$written = XFacets_Swatch_Repository::compare_and_write(
		$library['revision'],
		static function ( array $current ) use ( $terms ): array {
			foreach ( array( 'red' => '#cc0000', 'green' => '#00aa00', 'blue' => '#0000cc' ) as $slug => $color ) {
				$current = XFacets_Swatch_Library::with_swatch(
					$current,
					XFacets_Swatch_Library::normalize_swatch( array( 'name' => 'XFT194 ' . $slug, 'type' => 'color', 'color' => $color, 'mappings' => array( array( 'source' => 'product_attribute', 'field' => 'pa_xft194colour', 'term_id' => $terms[ $slug ] ) ) ) )
				);
			}

			return $current;
		}
	);
	xfacets_false( is_wp_error( $written ), 'The swatches could not be saved.' );

	$form   = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'XFT194 contracts' ), true );
	$facets = array();
	foreach ( array(
		'xft194-colour' => array( 'product_attribute', 'pa_xft194colour', 'checkbox', 'true', 'true' ),
		'xft194-wrap'   => array( 'meta_field', 'gift_wrap', 'checkbox', 'false', 'false' ),
		'xft194-cat'    => array( 'taxonomy', 'product_cat', 'checkbox', 'false', 'false' ),
	) as $slug => list( $source, $value, $display, $swatches, $exclude ) ) {
		$facet = XFacets_Admin_Filter_Forms::save_posted_facet(
			array(
				'id' => 0, 'title' => $slug, 'slug' => $slug, 'source' => $source, 'display_type' => $display, 'show_when' => 'always',
				'show_see_more' => 'false', 'limit_visible_terms' => '20', 'order' => (string) count( $facets ),
				'source_value' => array( $source => $value ), 'use_swatches' => $swatches, 'enable_exclude' => $exclude,
			),
			$form
		);
		xfacets_false( is_wp_error( $facet ), 'The facet ' . $slug . ' could not be saved.' );
		$facets[ $slug ] = $facet->get_id();
	}
	$search = XFacets_Admin_Filter_Forms::save_posted_facet(
		array(
			'id' => 0, 'title' => 'xft194-q', 'slug' => 'xft194-q', 'source' => 'search_fields', 'display_type' => 'search',
			'source_value' => array(), 'show_when' => 'always', 'show_see_more' => 'false', 'limit_visible_terms' => '',
			'order' => (string) count( $facets ), 'search_fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => '5', 'match' => 'text' ) ),
		),
		$form
	);
	xfacets_false( is_wp_error( $search ), 'The Search facet could not be saved.' );
	$facets['xft194-q'] = $search->get_id();
	// A price range, stored as the editor stores range facets.
	$range = (int) wp_insert_post( array( 'post_type' => 'xfacets_facet', 'post_status' => 'publish', 'post_title' => 'xft194-price', 'post_name' => 'xft194-price' ), true );
	foreach ( array( '_form_id' => $form, '_type' => 'range', '_display_type' => 'slider', '_source' => 'woocommerce', '_source_value' => '_price', '_show_when' => 'always', '_order' => '4' ) as $key => $value ) {
		update_post_meta( $range, $key, $value );
	}
	$facets['xft194-price'] = $range;
	update_option( 'xfacets_default_filter_form_id', $form );
	update_option( 'xfacets_initial_form_setup', true );

	$sc    = '[xfacets_filter_form form-id="' . $form . '"]';
	$pages = array();
	foreach ( array(
		'shortcode' => $sc . '[xfacets_search_results]',
		'block'     => '<!-- wp:xfacets/filter-form /--><!-- wp:xfacets/search-results /-->',
		// Two form apps and two results containers, for the browser.
		'browser'   => '<p class="my-product-counter"></p>' . $sc . $sc . '[xfacets_search_results][xfacets_search_results]',
	) as $key => $content ) {
		$pages[ $key ] = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'xft194-' . $key, 'post_name' => 'xft194-' . $key, 'post_content' => $content ), true );
	}

	$fixture = array( 'ids' => $ids, 'terms' => $terms, 'category' => $category, 'form' => $form, 'facets' => $facets, 'pages' => $pages );
	update_option( 'xft194_int_fixture', $fixture, false );

	return $fixture;
}

/** A connected Main assignment, as the control plane would leave it, then a real gateway sync. */
function xft194_managed(): void {
	xft_int_update_boundary_state( array( 'slot' => 1, 'revision' => 7, 'dpa_status' => 'accepted_current', 'gateway_fault' => null, 'control_plane_fault' => null ) );
	$settings         = (array) get_option( 'xfacets_settings', array() );
	$settings['auth'] = array( 'licence_key' => 'synthetic-licence-key', 'licence_secret' => 'synthetic-licence-secret' );
	update_option( 'xfacets_settings', $settings );
	update_option( XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION, 'synthetic-installation-xft194-0001', false );
	xfacets_false( is_wp_error( XFacets_Index_Slot_Assignment::store( XFacets_Index_Slot_Assignment::from_array( xft_int_assignment_payload( 1, 7 ) ) ) ), 'The Main assignment fixture was rejected.' );
	xfacets()->gateway_client->flush_entitlement();
	xft194_mode( 'elastic-search' );
	WP_CLI::runcommand( 'xfacets index rebuild --yes --force', array( 'launch' => false, 'exit_error' => true ) );
}

function xft194_mode( string $mode ): void {
	$settings = (array) get_option( 'xfacets_settings', array() );
	$settings['general']['product']['filter_mode'] = $mode;
	update_option( 'xfacets_settings', $settings );
}

// --- HTTP and receipts ----------------------------------------------------------------------

/**
 * One real HTTP GET to the runtime's PHP server under a scenario, with this request's receipts
 * and the gateway exchanges it caused.
 *
 * @param string $target  `shop`, `shortcode`, `block`, `browser`, `rest` or `suggest`.
 * @param array  $query   Query parameters.
 * @param array  $headers Extra request headers.
 */
function xft194_get( string $target, array $query, string $scenario, array $headers = array() ): array {
	$f    = $GLOBALS['xft194_fixture'];
	$base = array(
		'shop'    => array( 'post_type' => 'product' ),
		'rest'    => array( 'rest_route' => '/xfacets/v1/search/products' ),
		'suggest' => array( 'rest_route' => '/xfacets/v1/search/suggest' ),
	)[ $target ] ?? array( 'page_id' => $f['pages'][ $target ] );
	$url  = home_url( '/' ) . '?' . http_build_query( $base + $query );
	xfacets_true( str_starts_with( $url, 'http://127.0.0.1:' ), 'The runtime home is not the loopback server.' );

	file_put_contents( XFT_INT_STATE_DIR . '/xft194-scenario.json', wp_json_encode( array( 'scenario' => $scenario ) ) );
	file_put_contents( XFT_INT_STATE_DIR . '/xft194-receipts.jsonl', '' );
	$http_offset = filesize( XFT_INT_STATE_DIR . '/http.jsonl' );
	clearstatcache();

	$context = stream_context_create( array( 'http' => array( 'method' => 'GET', 'ignore_errors' => true, 'timeout' => 60, 'header' => implode( "\r\n", $headers ) ) ) );
	$body    = (string) file_get_contents( $url, false, $context );
	$status  = 0;
	foreach ( $http_response_header ?? array() as $line ) {
		if ( preg_match( '#^HTTP/\S+ (\d{3})#', $line, $match ) ) {
			$status = (int) $match[1];
		}
	}

	$receipts = array();
	foreach ( file( XFT_INT_STATE_DIR . '/xft194-receipts.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ?: array() as $line ) {
		$receipts[] = json_decode( $line, true );
	}
	$gateway = array();
	foreach ( explode( "\n", (string) substr( (string) file_get_contents( XFT_INT_STATE_DIR . '/http.jsonl' ), $http_offset ) ) as $line ) {
		$entry = json_decode( $line, true );
		if ( is_array( $entry ) && 'gateway' === ( $entry['kind'] ?? '' ) ) {
			$gateway[] = array( $entry['path'], $entry['status'] );
		}
	}

	return array(
		'target'   => $target,
		'status'   => $status,
		'body'     => $body,
		'receipts' => $receipts,
		'gateway'  => $gateway,
		'requests' => array_values( array_unique( array_column( $receipts, 'request' ) ) ),
	);
}

function xft194_of( array $response, string $kind ): array {
	return array_values( array_filter( $response['receipts'], static fn( array $r ): bool => $kind === $r['kind'] ) );
}

/** Facet rows and listing facts a page or REST response delivered to the storefront. */
function xft194_listing( array $response ): array {
	if ( 'rest' === $response['target'] ) {
		$data = (array) json_decode( $response['body'], true );
		$html = (string) ( $data['html'] ?? '' );
		$facets = (array) ( $data['facets'] ?? array() );
		$count  = $data['count'] ?? null;
	} else {
		$html = $response['body'];
		preg_match_all( '/xfacets_search_data\.initial_facets = (\{.*\});/', $html, $initial );
		preg_match( '/xfacets_search_data\.count = (\d+);/', $html, $count_match );
		$facets = (array) json_decode( $initial[1][0] ?? '{}', true );
		$count  = isset( $count_match[1] ) ? (int) $count_match[1] : null;
	}
	preg_match_all( '/<li class="[^"]*\bproduct\b[^"]*\bpost-(\d+)\b/', $html, $ids );
	$rows = array();
	foreach ( $facets as $slug => $facet ) {
		// Refinement lists carry rows; a range carries `[ min, max ]`, kept as it is.
		$values        = array_values( (array) ( $facet['values'] ?? array() ) );
		$rows[ $slug ] = array_map(
			static fn( $row ) => is_array( $row ) ? array_intersect_key( $row, array_flip( array( 'slug', 'label', 'count', 'swatch' ) ) ) : $row,
			$values
		);
	}

	return array( 'count' => $count, 'ids' => array_map( 'intval', $ids[1] ), 'rows' => $rows );
}

/** Keep a sanitized trace of a check for the evidence: no body, cookies or nonces. */
function xft194_trace( string $check, array $response, array $extra = array() ): void {
	$GLOBALS['xft194_evidence'][ $check ][] = array(
		'target'   => $response['target'],
		'status'   => $response['status'],
		'gateway'  => $response['gateway'],
		'receipts' => array_map( static fn( array $r ): array => array_diff_key( $r, array( 'request' => true ) ), $response['receipts'] ),
	) + $extra;
}

/** Assert one successful listing query: exactly one observer, with a well-formed payload. */
function xft194_assert_observer( array $response, string $engine, string $reason, string $label ): array {
	$observers = xft194_of( $response, 'observer' );
	xfacets_count( 1, $observers, $label . ': expected exactly one xfacets_after_product_search.' );
	$payload = $observers[0]['payload'];
	xfacets_same( XFT194_OBSERVER_KEYS, array_keys( $payload ), $label . ': the observer payload keys changed.' );
	foreach ( $payload as $key => $value ) {
		xfacets_true( is_scalar( $value ), $label . ': ' . $key . ' is not a scalar.' );
	}
	xfacets_same( array( 1, 'rest' === $response['target'] ? 'rest' : 'page', $engine, $reason ), array( $payload['contract'], $payload['surface'], $payload['engine'], $payload['fallback_reason'] ), $label . ': contract, surface, engine or fallback reason.' );
	xfacets_true( is_int( $payload['count'] ) && is_int( $payload['page'] ) && is_int( $payload['per_page'] ) && is_bool( $payload['search_active'] ), $label . ': scalar types.' );
	// No search text, selections, product IDs, URL, marker or internal identifiers.
	$encoded = (string) wp_json_encode( $payload );
	foreach ( array_merge( array( 'xft194', 'http', '/', 'red', 'black', 'gift', 'xfacets_q', 'xfacets_sa' ), array_map( 'strval', array_values( $GLOBALS['xft194_fixture']['ids'] ) ) ) as $forbidden ) {
		xfacets_true( ! preg_match( '/(^|[^0-9a-z])' . preg_quote( $forbidden, '/' ) . '([^0-9a-z]|$)/i', implode( ' ', array_map( 'strval', array_diff_key( $payload, array_flip( array( 'count', 'page', 'per_page', 'contract' ) ) ) ) ) ), $label . ': the payload carries ' . $forbidden . ': ' . $encoded );
	}

	return $payload;
}

/** Refinement-list facet slugs of the form, in form order. */
function xft194_refinement_slugs(): array {
	return array( 'xft194-colour', 'xft194-wrap', 'xft194-cat' );
}

function xft194_engines(): array {
	return array(
		'managed'   => array( 'elastic-search', 'none' ),
		'wordpress' => array( 'wp-query', 'filter_mode' ),
	);
}

/** Assert that a response was answered by the real gateway (managed) or never touched it. */
function xft194_assert_transport( array $response, string $engine, string $label ): void {
	$after = xft194_of( $response, 'after_query' );
	if ( 'managed' === $engine ) {
		xfacets_same( array( 'gateway' ), array_values( array_unique( array_column( $after, 'transport' ) ) ), $label . ': the managed listing did not use the gateway.' );
		xfacets_true( in_array( array( '/api/v1/search', 200 ), $response['gateway'], true ), $label . ': no successful gateway search: ' . wp_json_encode( $response['gateway'] ) );
	} else {
		xfacets_same( array(), array_values( array_filter( $response['gateway'], static fn( $g ) => '/api/v1/search' === $g[0] ) ), $label . ': the WordPress fallback called the gateway.' );
	}
}

// --- Setup ----------------------------------------------------------------------------------

wp_set_current_user( (int) get_user_by( 'login', 'xft141-admin' )->ID );
$GLOBALS['xft194_fixture'] = xft194_fixture();
xft194_managed();
wp_set_current_user( 0 );
xfacets_same( 'en_US', get_locale(), 'The runtime site locale is not en_US.' );

$tests = array();

$tests['every_listing_path_runs_values_and_observer_once_on_both_engines'] = static function (): void {
	foreach ( xft194_engines() as $engine => list( $mode, $reason ) ) {
		xft194_mode( $mode );
		foreach ( array( 'shop', 'shortcode', 'block', 'rest' ) as $target ) {
			$label    = $engine . ' ' . $target;
			$response = xft194_get( $target, array(), 'probe' );
			xft194_trace( 'paths', $response );
			xfacets_same( 200, $response['status'], $label . ': HTTP status.' );
			xfacets_count( 1, $response['requests'], $label . ': receipts from more than one PHP request.' );
			$payload = xft194_assert_observer( $response, $engine, $reason, $label );
			xft194_assert_transport( $response, $engine, $label );
			$listing = xft194_listing( $response );
			xfacets_same( array( 6, 6, 'eq', 1, XFT194_PER_PAGE ), array( $listing['count'], $payload['count'], $payload['count_relation'], $payload['page'], $payload['per_page'] ), $label . ': listing count, relation, page or page size.' );
			xfacets_count( XFT194_PER_PAGE, $listing['ids'], $label . ': the first page has another number of products.' );

			// The values filter: once per refinement-list facet, never for range or Search facets.
			$values = xft194_of( $response, 'values' );
			xfacets_same( xft194_refinement_slugs(), array_map( static fn( $v ) => $v['facet']['slug'], $values ), $label . ': the values filter ran for other facets.' );
			foreach ( $values as $call ) {
				xfacets_same( XFT194_FACET_KEYS, array_keys( $call['facet'] ), $label . ': facet descriptor keys.' );
				xfacets_same( XFT194_CONTEXT_KEYS, array_keys( $call['context'] ), $label . ': context keys.' );
				xfacets_same( array( 1, $payload['surface'], $engine, 'en', 'en_US', false ), array_values( $call['context'] ), $label . ': context values.' );
				xfacets_same( 'refinement_list', $call['facet']['type'], $label . ': facet type.' );
			}
		}
	}
};

$tests['zero_matches_still_notify_once_on_page_and_rest'] = static function (): void {
	foreach ( xft194_engines() as $engine => list( $mode, $reason ) ) {
		xft194_mode( $mode );
		foreach ( array( 'shortcode', 'rest' ) as $target ) {
			$response = xft194_get( $target, array( 'f_xft194-colour' => array( 'black' ), 'f_xft194-wrap' => array( 'yes' ) ), 'baseline' );
			xft194_trace( 'zero', $response );
			xfacets_same( 200, $response['status'], $engine . ' ' . $target . ': HTTP status.' );
			$payload = xft194_assert_observer( $response, $engine, $reason, $engine . ' zero ' . $target );
			xfacets_same( array( 0, 0, array() ), array( $payload['count'], xft194_listing( $response )['count'], xft194_listing( $response )['ids'] ), $engine . ' ' . $target . ': not a zero-match listing.' );
		}
	}
};

$tests['observer_reports_the_effective_request_and_each_fallback_reason'] = static function (): void {
	foreach ( xft194_engines() as $engine => list( $mode, $reason ) ) {
		xft194_mode( $mode );
		$response = xft194_get( 'rest', array( 'f_page' => '2', 'f_sort' => 'price-asc' ), 'baseline' );
		xft194_trace( 'effective', $response );
		$payload = xft194_assert_observer( $response, $engine, $reason, $engine . ' page 2' );
		xfacets_same( array( 2, XFT194_PER_PAGE, 'price-asc', 6 ), array( $payload['page'], $payload['per_page'], $payload['sort'], $payload['count'] ), $engine . ': page, page size, sort or count.' );
		xfacets_same( array( $GLOBALS['xft194_fixture']['ids']['xft194-epsilon'], $GLOBALS['xft194_fixture']['ids']['xft194-zeta'] ), xft194_listing( $response )['ids'], $engine . ': page 2 by price.' );

		$search = xft194_get( 'rest', array( 'f_xft194-q' => 'plate' ), 'baseline' );
		xft194_trace( 'effective', $search );
		$payload = xft194_assert_observer( $search, $engine, $reason, $engine . ' search facet' );
		xfacets_same( array( true, 2 ), array( $payload['search_active'], $payload['count'] ), $engine . ': a Search facet keyword is not reported as active.' );
	}

	// A managed transport failure falls back to WordPress (simulated by the boundary).
	xft194_mode( 'elastic-search' );
	xft_int_update_boundary_state( array( 'gateway_fault' => 'transport' ) );
	try {
		$response = xft194_get( 'rest', array(), 'baseline' );
	} finally {
		xft_int_update_boundary_state( array( 'gateway_fault' => null ) );
	}
	xft194_trace( 'effective', $response );
	xfacets_same( 6, xft194_assert_observer( $response, 'wordpress', 'transport_error', 'transport fault' )['count'], 'The fallback listing is incomplete.' );

	// `force-wp` from a shop manager on the Shop page (a logged-in cookie, never stored).
	$admin  = (int) get_user_by( 'login', 'xft141-admin' )->ID;
	$cookie = LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $admin, time() + 600, 'logged_in' ) );
	$forced = xft194_get( 'shop', array( 'force-wp' => '1' ), 'baseline', array( 'Cookie: ' . $cookie ) );
	xft194_trace( 'effective', $forced );
	xft194_assert_observer( $forced, 'wordpress', 'force_wp', 'force-wp' );
	xft194_assert_transport( $forced, 'wordpress', 'force-wp' );
};

$tests['row_contract_is_the_same_on_page_and_rest_and_protects_engine_data'] = static function (): void {
	$query = array( 'f_xft194-colour' => array( 'red' ), 'f_xft194-colour_excluded' => array( 'black' ) );
	foreach ( xft194_engines() as $engine => list( $mode ) ) {
		xft194_mode( $mode );
		$baseline = array();
		foreach ( array( 'shortcode', 'rest' ) as $target ) {
			$response            = xft194_get( $target, $query, 'baseline' );
			$baseline[ $target ] = xft194_listing( $response )['rows'];
			xfacets_same( array(), xft194_of( $response, 'doing_it_wrong' ), $engine . ' ' . $target . ': a notice without a callback.' );
		}
		xfacets_same( $baseline['shortcode'], $baseline['rest'], $engine . ': page and REST rows differ without a callback.' );
		$colour = array_column( $baseline['rest']['xft194-colour'], null, 'slug' );
		$slugs = array_keys( $colour );
		sort( $slugs );
		xfacets_same( array( 'black', 'blue', 'green', 'red' ), $slugs, $engine . ': the baseline colour rows changed; review the fixture.' );
		xfacets_true( isset( $colour['red']['swatch'], $colour['green']['swatch'] ) && ! isset( $colour['black']['swatch'] ), $engine . ': the swatch fixture is not on the rows.' );
		$wrap = array_column( $baseline['rest']['xft194-wrap'], null, 'slug' );

		$expected = $baseline['rest'];
		// Blue keeps its label (the callback's was not a string), green takes only the cleaned
		// label, purple, the duplicate and malformed rows are dropped, and the selected red and
		// excluded black rows come back in their original order.
		$active                    = array_values( array_filter( $baseline['rest']['xft194-colour'], static fn( array $row ): bool => in_array( $row['slug'], array( 'red', 'black' ), true ) ) );
		$expected['xft194-colour'] = array_merge( array( $colour['blue'], array_merge( $colour['green'], array( 'label' => 'Forest green' ) ) ), $active );
		$expected['xft194-wrap']   = array( $wrap['no'], array_merge( $wrap['yes'], array( 'label' => str_repeat( 'L', 200 ) ) ) );

		$changed = array();
		foreach ( array( 'shortcode', 'rest' ) as $target ) {
			$response           = xft194_get( $target, $query, 'rows' );
			$changed[ $target ] = xft194_listing( $response )['rows'];
			xft194_trace( 'rows', $response, array( 'rows' => $changed[ $target ] ) );
			xfacets_same( array(), xft194_of( $response, 'doing_it_wrong' ), $engine . ' ' . $target . ': a valid list raised a notice.' );
		}
		xfacets_same( $expected, $changed['rest'], $engine . ': REST rows do not follow the row contract.' );
		xfacets_same( $changed['rest'], $changed['shortcode'], $engine . ': page and REST disagree on the filtered rows.' );

		foreach ( array( 'shortcode', 'rest' ) as $target ) {
			$response = xft194_get( $target, $query, 'wrong-values' );
			xft194_trace( 'rows', $response );
			xfacets_same( $baseline[ $target ], xft194_listing( $response )['rows'], $engine . ' ' . $target . ': a non-array return changed the rows.' );
			xfacets_same( array( 'xfacets_facet_values' ), array_column( xft194_of( $response, 'doing_it_wrong' ), 'function' ), $engine . ' ' . $target . ': the invalid return was not reported exactly once.' );
		}
	}
};

$tests['request_filter_guard_keeps_a_valid_subclass_or_the_edited_original'] = static function (): void {
	$ids = $GLOBALS['xft194_fixture']['ids'];
	foreach ( xft194_engines() as $engine => list( $mode, $reason ) ) {
		xft194_mode( $mode );
		foreach ( array( 'shortcode', 'rest' ) as $target ) {
			$label    = $engine . ' ' . $target;
			$response = xft194_get( $target, array(), 'request-subclass' );
			xft194_trace( 'request', $response );
			$payload = xft194_assert_observer( $response, $engine, $reason, $label . ' subclass' );
			xfacets_same( array( 2, 1, 6 ), array( $payload['per_page'], $payload['page'], $payload['count'] ), $label . ': the subclass page size was not executed.' );
			xfacets_count( 2, xft194_listing( $response )['ids'], $label . ': the subclass page size did not reach the grid.' );
			xfacets_same( array(), xft194_of( $response, 'doing_it_wrong' ), $label . ': a subclass raised a notice.' );
			xft194_assert_transport( $response, $engine, $label . ' subclass' );

			$response = xft194_get( $target, array(), 'request-inplace' );
			xft194_trace( 'request', $response );
			$payload = xft194_assert_observer( $response, $engine, $reason, $label . ' in place' );
			xfacets_same( 'price-desc', $payload['sort'], $label . ': the in-place edit was not kept.' );
			xfacets_same( array( $ids['xft194-zeta'], $ids['xft194-epsilon'], $ids['xft194-delta'], $ids['xft194-gamma'] ), xft194_listing( $response )['ids'], $label . ': the grid is not sorted by the edited request.' );
			xfacets_same( array( 'xfacets_page_request' ), array_column( xft194_of( $response, 'doing_it_wrong' ), 'function' ), $label . ': the wrong return was not reported exactly once.' );
		}
	}
};

$tests['executed_language_survives_a_legacy_listener_and_the_recipe_labels_stay_english'] = static function (): void {
	foreach ( xft194_engines() as $engine => list( $mode, $reason ) ) {
		xft194_mode( $mode );
		foreach ( array( 'shop', 'rest' ) as $target ) {
			$label    = $engine . ' ' . $target;
			$response = xft194_get( $target, array(), 'legacy-ambient' );
			xft194_trace( 'language', $response );
			$payload = xft194_assert_observer( $response, $engine, $reason, $label );
			xfacets_same( array( 'en', 'ro_RO' ), array( $payload['language'], xft194_of( $response, 'observer' )[0]['ambient_locale'] ), $label . ': the observer language followed the ambient locale.' );
			xfacets_same( array( array( 'en', 'en_US' ) ), array_values( array_unique( array_map( static fn( $r ) => array( $r['language'], $r['locale'] ), xft194_of( $response, 'after_query' ) ), SORT_REGULAR ) ), $label . ': the query did not execute in en_US.' );
			foreach ( xft194_of( $response, 'values' ) as $call ) {
				xfacets_same( array( 'en', 'en_US', 'ro_RO' ), array( $call['context']['language'], $call['context']['locale'], $call['ambient_locale'] ), $label . ': the values context followed the ambient locale.' );
			}
			$rows = array_column( xft194_listing( $response )['rows']['xft194-wrap'], 'label', 'slug' );
			xfacets_same( array( 'no' => 'No gift wrap', 'yes' => 'Gift wrap available' ), array( 'no' => $rows['no'], 'yes' => $rows['yes'] ), $label . ': the recipe labels are not the fixed English ones.' );
		}

		$recipe = xft194_get( 'rest', array(), 'recipe' );
		$base   = xft194_get( 'rest', array(), 'baseline' );
		xft194_trace( 'language', $recipe );
		xfacets_same( xft194_listing( $base )['rows']['xft194-colour'], xft194_listing( $recipe )['rows']['xft194-colour'], $engine . ': the recipe changed another facet.' );
		$labels = array_column( xft194_listing( $recipe )['rows']['xft194-wrap'], 'label', 'slug' );
		xfacets_same( array( 'Gift wrap available', 'No gift wrap' ), array( $labels['yes'] ?? null, $labels['no'] ?? null ), $engine . ': the recipe alone did not relabel.' );
	}
};

$tests['failures_probe_and_autosuggest_produce_no_listing_receipts'] = static function (): void {
	foreach ( xft194_engines() as $engine => list( $mode ) ) {
		xft194_mode( $mode );
		$failed = xft194_get( 'rest', array(), 'final-error' );
		delete_transient( XFacets_REST_Search_Controller::CIRCUIT_TRANSIENT );
		xft194_trace( 'failures', $failed );
		xfacets_same( array( 503, 'search_unavailable' ), array( $failed['status'], json_decode( $failed['body'], true )['code'] ?? null ), $engine . ': both engines failing is not a 503.' );
		xfacets_same( array( array(), array() ), array( xft194_of( $failed, 'observer' ), xft194_of( $failed, 'values' ) ), $engine . ': a final error produced listing receipts.' );

		$shop = xft194_get( 'shop', array(), 'final-error' );
		xft194_trace( 'failures', $shop );
		xfacets_same( 200, $shop['status'], $engine . ': the Shop page failed to render without results.' );
		xfacets_same( array( array(), array() ), array( xft194_of( $shop, 'observer' ), xft194_of( $shop, 'values' ) ), $engine . ': a final Shop error produced listing receipts.' );

		xft194_get( 'rest', array(), 'rate-limit' ); // Spends the one-request budget.
		$limited = xft194_get( 'rest', array(), 'rate-limit' );
		xft194_trace( 'failures', $limited );
		xfacets_same( array( 429, 'rate_limited' ), array( $limited['status'], json_decode( $limited['body'], true )['code'] ?? null ), $engine . ': the one-request budget was not enforced.' );
		xfacets_same( array(), array_values( array_filter( $limited['receipts'], static fn( $r ) => 'doing_it_wrong' !== $r['kind'] ) ), $engine . ': a refused request produced listing receipts.' );

		$suggest = xft194_get( 'suggest', array( 'q' => 'plate' ), 'probe' );
		xft194_trace( 'failures', $suggest );
		xfacets_same( array( array(), array() ), array( xft194_of( $suggest, 'observer' ), xft194_of( $suggest, 'values' ) ), $engine . ': autosuggest produced listing receipts.' );
	}

	// The facet-order visibility probe, an admin computation, runs the storefront query on the
	// WordPress engine; neither contract may run for it. Called with the rows the order editor
	// passes it.
	$f      = $GLOBALS['xft194_fixture'];
	$seen   = array();
	$record = static function ( $value ) use ( &$seen ) {
		$seen[] = current_filter();

		return $value;
	};
	add_filter( 'xfacets_facet_values', $record );
	add_action( 'xfacets_after_product_search', $record );
	XFacets_Facet_Order_Visibility::reset();
	$hidden = XFacets_Facet_Order_Visibility::hidden( array( 'lang' => 'en', 'form_id' => $f['form'], 'category_id' => $f['category'] ), XFacets_Facet_Order_Manager::form_rows( xfacets_get_filter_form( $f['form'] ) ) );
	remove_filter( 'xfacets_facet_values', $record );
	remove_action( 'xfacets_after_product_search', $record );
	xfacets_false( is_wp_error( $hidden ), 'The visibility probe could not run.' );
	xfacets_same( array(), $seen, 'The visibility probe ran a listing contract.' );
	$GLOBALS['xft194_evidence']['failures'][] = array( 'target' => 'facet-order visibility probe (direct call)', 'hidden' => $hidden, 'contract_calls' => $seen );
};

// `xfacets_run()` exits: the evidence and the browser handoff are written on shutdown.
register_shutdown_function(
	static function (): void {
		$evidence = getenv( 'XFT194_EVIDENCE_DIR' );
		if ( is_string( $evidence ) && '' !== $evidence && is_dir( $evidence ) ) {
			file_put_contents( $evidence . '/php-receipts.json', wp_json_encode( $GLOBALS['xft194_evidence'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
		}
		// The browser scenario starts from managed search, with no scenario callbacks.
		xft194_mode( 'elastic-search' );
		file_put_contents( XFT_INT_STATE_DIR . '/xft194-scenario.json', wp_json_encode( array( 'scenario' => 'baseline' ) ) );
		file_put_contents( XFT_INT_STATE_DIR . '/xft194-fixture.json', wp_json_encode( array( 'pages' => $GLOBALS['xft194_fixture']['pages'], 'ids' => $GLOBALS['xft194_fixture']['ids'] ) ) );
	}
);

xfacets_run( $tests, 'XFT-194 hook contracts' );

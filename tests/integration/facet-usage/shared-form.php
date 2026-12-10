<?php
/**
 * One shared filter form, two categories, two orders (XFT-165). Run with
 * `runtime.sh shared-form` after `runtime.sh up`; it needs no managed service.
 *
 * The acceptance fixture, all synthetic: one form holds every store facet (a hidden category
 * facet, Preț, Umplutură, Material, Greutate umplutură, Mărime, Culoare). Upper → Geci iarnă
 * has products with every attribute; Lower → Pantaloni has none with Umplutură or Greutate
 * umplutură, so those two facets are not rendered there and positions close up. A category is
 * the exact term of the hidden category facet: Lower has one product of its own and shares
 * nothing with Pantaloni.
 *
 * Real here: WordPress, WooCommerce products, attributes and terms, term meta, the shortcodes,
 * the admin AJAX handlers with real nonces, the storefront product query that decides which
 * facets have values, and local Popular Facets data for Apply. The run ends with Pantaloni
 * ordered Preț, Mărime, Material, Culoare and Geci iarnă in the configured order, ready for
 * `shared-form-browser.mjs`.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Facet_Order_Visibility' ) ) {
	fwrite( STDERR, "Run this through runtime.sh shared-form in the integration runtime.\n" );
	exit( 1 );
}

require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-facet-usage.php';
require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-facet-order.php';
// The editor's shared-order handler is loaded for admin requests only.
require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-filter-forms.php';
require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

final class XFS_Ajax_Response extends RuntimeException {
	public function __construct( public array $payload ) {
		parent::__construct( 'ajax response' );
	}
}

/** Call a registered admin AJAX handler as WordPress would, capturing its JSON response. */
function xfs_ajax( string $action, array $post ): array {
	$_POST    = $post + array( 'action' => $action, '_xfacets_nonce' => wp_create_nonce( 'xfacets' ) );
	$_REQUEST = $_POST;
	$handler  = static function () {
		return static function () {
			throw new XFS_Ajax_Response( (array) json_decode( (string) ob_get_clean(), true ) );
		};
	};
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $handler );
	ob_start();
	try {
		do_action( 'wp_ajax_' . $action );
	} catch ( XFS_Ajax_Response $response ) {
		return $response->payload;
	} finally {
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $handler );
		$_POST    = array();
		$_REQUEST = array();
	}
	ob_end_clean();
	xfacets_fail( $action . ' returned without a JSON response.' );
}

function xfs_facet( int $form_id, string $slug, string $title, array $meta ): int {
	$id = wp_insert_post( array( 'post_type' => 'xfacets_facet', 'post_status' => 'publish', 'post_title' => $title, 'post_name' => $slug ), true );
	xfacets_false( is_wp_error( $id ), 'A facet fixture could not be created.' );
	foreach ( $meta + array( '_form_id' => $form_id ) as $key => $value ) {
		update_post_meta( (int) $id, $key, $value );
	}

	return (int) $id;
}

const XFS_ATTRIBUTES = array(
	'umplutura' => array( 'Umplutură', array( 'Puf', 'Sintetic' ) ),
	'material'  => array( 'Material', array( 'Nailon', 'Bumbac' ) ),
	'greutate'  => array( 'Greutate umplutură', array( '200 g', '400 g' ) ),
	'marime'    => array( 'Mărime', array( 'M', 'L' ) ),
	'culoare'   => array( 'Culoare', array( 'Negru', 'Albastru' ) ),
);

/** Attribute taxonomies exist for the rest of this request, as WooCommerce registers them on init. */
function xfs_register_attributes(): void {
	foreach ( XFS_ATTRIBUTES as $key => list( $label ) ) {
		$taxonomy = 'pa_xft165-' . $key;
		if ( ! taxonomy_exists( $taxonomy ) ) {
			register_taxonomy( $taxonomy, array( 'product' ), array( 'hierarchical' => false, 'label' => $label, 'query_var' => true, 'public' => true ) );
		}
	}
}

/** One product in a category, with one term of each listed attribute. */
function xfs_product( string $name, string $sku, int $price, int $category, array $attributes ): int {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_sku( $sku );
	$product->set_regular_price( (string) $price );
	$product->set_status( 'publish' );
	$product->set_category_ids( array( $category ) );
	$objects = array();
	foreach ( $attributes as $key => $value ) {
		$taxonomy = 'pa_xft165-' . $key;
		$term     = get_term_by( 'name', $value, $taxonomy );
		$term     = $term instanceof WP_Term ? $term->term_id : (int) wp_insert_term( $value, $taxonomy )['term_id'];
		$object   = new WC_Product_Attribute();
		$object->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
		$object->set_name( $taxonomy );
		$object->set_options( array( (int) $term ) );
		$object->set_visible( true );
		$objects[] = $object;
	}
	$product->set_attributes( $objects );

	return $product->save();
}

/** The acceptance fixture; idempotent per runtime through an option. */
function xfs_fixture(): array {
	$existing = get_option( 'xft165_int_fixture' );
	if ( is_array( $existing ) ) {
		xfs_register_attributes();

		return $existing;
	}
	foreach ( XFS_ATTRIBUTES as $key => list( $label ) ) {
		$created = wc_create_attribute( array( 'name' => $label, 'slug' => 'xft165-' . $key, 'type' => 'select', 'order_by' => 'menu_order', 'has_archives' => false ) );
		xfacets_false( is_wp_error( $created ), 'An attribute fixture could not be created.' );
	}
	delete_transient( 'wc_attribute_taxonomies' );
	WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
	xfs_register_attributes();

	$terms = array();
	foreach ( array( 'upper' => array( 'Upper', 0 ), 'geci' => array( 'Geci iarnă', 'upper' ), 'lower' => array( 'Lower', 0 ), 'pantaloni' => array( 'Pantaloni', 'lower' ) ) as $key => list( $name, $parent ) ) {
		$term          = wp_insert_term( $name, 'product_cat', array( 'slug' => 'xft165-' . $key, 'parent' => $parent ? $terms[ $parent ] : 0 ) );
		$terms[ $key ] = (int) $term['term_id'];
	}

	$form   = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'XFT-165 shared store filters' ), true );
	$facets = array(
		'cat'  => xfs_facet( $form, 'xft165-cat', 'Categorie', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'taxonomy', '_source_value' => 'product_cat', '_show_when' => 'hidden', '_order' => '0' ) ),
		'pret' => xfs_facet( $form, 'xft165-pret', 'Preț', array( '_type' => 'range', '_display_type' => 'slider', '_source' => 'woocommerce', '_source_value' => '_price', '_show_when' => 'always', '_order' => '1' ) ),
	);
	$order = 2;
	foreach ( XFS_ATTRIBUTES as $key => list( $label ) ) {
		$facets[ $key ] = xfs_facet( $form, 'xft165-' . $key, $label, array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'product_attribute', '_source_value' => 'pa_xft165-' . $key, '_show_when' => 'always', '_order' => (string) $order++ ) );
	}

	// Jackets carry every attribute; trousers have no filling and no filling weight.
	xfs_product( 'XFT-165 geacă puf', 'xft165-geaca-1', 400, $terms['geci'], array( 'umplutura' => 'Puf', 'material' => 'Nailon', 'greutate' => '200 g', 'marime' => 'M', 'culoare' => 'Negru' ) );
	xfs_product( 'XFT-165 geacă sintetică', 'xft165-geaca-2', 300, $terms['geci'], array( 'umplutura' => 'Sintetic', 'material' => 'Nailon', 'greutate' => '400 g', 'marime' => 'L', 'culoare' => 'Albastru' ) );
	xfs_product( 'XFT-165 pantaloni bumbac', 'xft165-pantaloni-1', 150, $terms['pantaloni'], array( 'material' => 'Bumbac', 'marime' => 'M', 'culoare' => 'Negru' ) );
	xfs_product( 'XFT-165 pantaloni nailon', 'xft165-pantaloni-2', 200, $terms['pantaloni'], array( 'material' => 'Nailon', 'marime' => 'L', 'culoare' => 'Albastru' ) );
	// One product filed directly under the parent, so the parent has a page of its own to order.
	xfs_product( 'XFT-165 curea', 'xft165-curea-1', 50, $terms['lower'], array( 'material' => 'Bumbac', 'culoare' => 'Negru' ) );

	$page    = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'xft165-shop', 'post_name' => 'xft165-shop', 'post_content' => '[xfacets_filter_form form-id="' . $form . '"][xfacets_search_results]' ), true );
	$fixture = array( 'lang' => xfacets_get_default_catalog_language(), 'terms' => $terms, 'form' => array( 'id' => $form ) + $facets, 'page' => $page, 'param' => 'f_xft165-cat' );
	update_option( 'xft165_int_fixture', $fixture, false );

	return $fixture;
}

/** Facet keys in the order a shopper sees them on a category page: rendered, and with values. */
function xfs_seen( array $f, string $category ): array {
	$query           = array( $f['param'] => 'xft165-' . $category );
	$_GET            = $query;
	$_REQUEST        = $query;
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0 Safari/537.36';
	$GLOBALS['post'] = get_post( $f['page'] );
	$html            = do_shortcode( $GLOBALS['post']->post_content );
	unset( $GLOBALS['post'] );
	preg_match( '/data-state="([^"]*)"/', $html, $state );
	preg_match( '/xfacets_search_data\.initial_facets = (\{.*\});/', $html, $initial );
	$state   = json_decode( html_entity_decode( $state[1], ENT_QUOTES ), true );
	$initial = (array) json_decode( $initial[1] ?? '{}', true );
	$keys    = array_flip( array_diff_key( $f['form'], array( 'id' => 1 ) ) );
	$seen    = array();
	$facets  = array();
	foreach ( xfacets_get_filter_form( $f['form']['id'] )->get_facets() as $facet ) {
		$facets[ (int) $facet->get_id() ] = $facet;
	}
	foreach ( $state['facet_order'] as $id ) {
		$key   = $keys[ $id ] ?? ( 'facet-' . $id );
		$facet = $facets[ $id ];
		$type  = (string) $facet->get_type();
		if ( 'always' !== $facet->get_show_when() ) {
			continue;
		}
		if ( XFacets_Facet_Order_Visibility::has_options( $type, $initial[ $facet->get_slug() ]['values'] ?? array() ) ) {
			$seen[] = $key;
		}
	}
	$_GET     = array();
	$_REQUEST = array();

	return array( 'seen' => $seen, 'source' => $state['facet_order_source'] );
}

function xfs_scope( array $f, string $category, array $extra = array() ): array {
	$entry = ( new XFacets_Facet_Order_Store() )->get( $f['terms'][ $category ], $f['form']['id'] );

	return $extra + array( 'lang' => $f['lang'], 'form_id' => (string) $f['form']['id'], 'category_id' => (string) $f['terms'][ $category ], 'range' => '7', 'version' => (string) ( null === $entry ? 0 : $entry['version'] ) );
}

/** Keys of the facets an order state shows, in order. */
function xfs_shown( array $f, array $order ): array {
	$keys = array_flip( array_diff_key( $f['form'], array( 'id' => 1 ) ) );

	return array_map( static fn( $id ) => $keys[ $id ] ?? ( 'facet-' . $id ), array_values( array_diff( $order['order'], $order['hidden'] ) ) );
}

function xfs_form_orders( array $f ): array {
	return array_map( static fn( $id ) => get_post_meta( $id, '_order', true ), array_diff_key( $f['form'], array( 'id' => 1 ) ) );
}

wp_set_current_user( (int) get_user_by( 'login', 'xft141-admin' )->ID );
$GLOBALS['xfs_fixture'] = xfs_fixture();
foreach ( $GLOBALS['xfs_fixture']['terms'] as $xfs_term ) {
	delete_term_meta( $xfs_term, XFacets_Facet_Order_Store::META_KEY );
}
// Free and local: the WordPress engine, no managed assignment, and collection off to begin with.
delete_option( \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME );
$xfs_settings = (array) get_option( 'xfacets_settings', array() );
$xfs_settings['general']['product']['filter_mode'] = 'wp-query';
update_option( 'xfacets_settings', $xfs_settings );
if ( XFacets_Facet_Usage_Store::ready() ) {
	( new XFacets_Facet_Usage_Lifecycle() )->disable();
}
$GLOBALS['xfs_orders'] = xfs_form_orders( $GLOBALS['xfs_fixture'] );
// One set of Filters per site (XFT-146): the shared form is the site's Filters for this run, as on
// a store where one form holds every facet. The previous default is put back when the run ends.
$GLOBALS['xfs_previous_default'] = (int) get_option( 'xfacets_default_filter_form_id' );
update_option( 'xfacets_default_filter_form_id', $GLOBALS['xfs_fixture']['form']['id'] );
register_shutdown_function(
	static function (): void {
		update_option( 'xfacets_default_filter_form_id', $GLOBALS['xfs_previous_default'] );
	}
);

$tests = array();

$tests['one_form_two_categories_empty_facets_are_not_rendered'] = static function (): void {
	$f = $GLOBALS['xfs_fixture'];
	xfacets_same( array( 'seen' => array( 'pret', 'umplutura', 'material', 'greutate', 'marime', 'culoare' ), 'source' => 'configured' ), xfs_seen( $f, 'geci' ), 'Geci iarnă does not show the six facets in form order.' );
	// No override yet: trousers follow the shared form order, minus the two facets without values.
	xfacets_same( array( 'seen' => array( 'pret', 'material', 'marime', 'culoare' ), 'source' => 'configured' ), xfs_seen( $f, 'pantaloni' ), 'Pantaloni shows a facet without values, or not the form order.' );
};

$tests['the_admin_orders_a_category_by_hand_with_collection_off_and_no_stats'] = static function (): void {
	$f = $GLOBALS['xfs_fixture'];
	xfacets_same( false, XFacets_Facet_Usage_Context::collection_open(), 'Collection is on; the scenario would not prove the manual path.' );
	$state = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_STATE, xfs_scope( $f, 'pantaloni' ) )['data'];
	xfacets_same( array( $f['form']['umplutura'], $f['form']['greutate'] ), $state['order']['hidden'], 'The editor does not know which facets trousers lack.' );
	xfacets_same( array( true, 'configured' ), array( $state['order']['hidden_known'], $state['order']['source'] ), 'Wrong starting state.' );
	xfacets_same( array( 'pret', 'material', 'marime', 'culoare' ), xfs_shown( $f, $state['order'] ), 'The editor lists other facets than shoppers see.' );
	xfacets_same( array( array(), true ), array( xfs_ajax( XFacets_Admin_Facet_Order::ACTION_STATE, xfs_scope( $f, 'geci' ) )['data']['order']['hidden'], true ), 'Jackets hide a facet.' );

	// Mărime one place up: Preț, Mărime, Material, Culoare — the acceptance order for trousers.
	$moved = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_MOVE, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['marime'], 'direction' => 'up' ) ) );
	xfacets_same( array( true, array( 'pret', 'marime', 'material', 'culoare' ) ), array( $moved['success'], xfs_shown( $f, $moved['data']['order'] ) ), 'The move did not swap shown neighbours.' );
	xfacets_same( array( 'seen' => array( 'pret', 'marime', 'material', 'culoare' ), 'source' => 'manual' ), xfs_seen( $f, 'pantaloni' ), 'The storefront does not render the trousers order.' );
	xfacets_same( array( 'seen' => array( 'pret', 'umplutura', 'material', 'greutate', 'marime', 'culoare' ), 'source' => 'configured' ), xfs_seen( $f, 'geci' ), 'The trousers order changed jackets.' );
	xfacets_same( $GLOBALS['xfs_orders'], xfs_form_orders( $f ), 'The shared form order was rewritten.' );
};

$tests['a_pin_is_the_position_shoppers_see_and_survives_moves'] = static function (): void {
	$f      = $GLOBALS['xfs_fixture'];
	// Culoare is fourth of the four facets trousers show; pin it second.
	$pinned = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_PIN, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['culoare'], 'position' => '2' ) ) );
	xfacets_same( array( true, array( 'pret', 'culoare', 'marime', 'material' ), array( $f['form']['culoare'] => 2 ) ), array( $pinned['success'], xfs_shown( $f, $pinned['data']['order'] ), $pinned['data']['order']['pins'] ), 'A pin at shown position 2 is elsewhere.' );
	xfacets_same( array( 'pret', 'culoare', 'marime', 'material' ), xfs_seen( $f, 'pantaloni' )['seen'], 'Shoppers do not see the pinned facet second.' );

	// A position that exists only among the form's six facets, not among the four shown, is refused.
	$beyond = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_PIN, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['material'], 'position' => '5' ) ) );
	xfacets_same( array( false, 'xfacets_facet_order_invalid_pin' ), array( $beyond['success'], $beyond['data']['code'] ?? null ), 'A pin beyond the shown facets was stored.' );
	$hidden = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_PIN, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['umplutura'], 'position' => '1' ) ) );
	xfacets_same( false, $hidden['success'], 'A facet shoppers do not see was pinned.' );

	// Moving Material up skips the pin: Culoare stays second.
	$moved = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_MOVE, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['material'], 'direction' => 'up' ) ) );
	xfacets_same( array( 'pret', 'culoare', 'material', 'marime' ), xfs_shown( $f, $moved['data']['order'] ), 'A move shifted the pin.' );
	$unpinned = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_UNPIN, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['culoare'] ) ) );
	xfacets_same( array( array(), array( 'pret', 'culoare', 'material', 'marime' ) ), array( $unpinned['data']['order']['pins'], xfs_shown( $f, $unpinned['data']['order'] ) ), 'Unpin moved a facet.' );
};

$tests['a_drag_stores_one_whole_order_per_category_and_nothing_else'] = static function (): void {
	$f    = $GLOBALS['xfs_fixture'];
	$ids  = static fn( array $keys ): string => implode( ',', array_map( static fn( string $key ): int => (int) $f['form'][ $key ], $keys ) );
	$drag = static fn( string $category, $order, array $extra = array() ): array => xfs_ajax( XFacets_Admin_Facet_Order::ACTION_REORDER, xfs_scope( $f, $category, $extra + array( 'order' => $order ) ) );
	$was  = xfs_seen( $f, 'pantaloni' )['seen'];

	// Jackets show all six facets: Culoare is dropped first. Trousers keep their own order.
	$jackets = $drag( 'geci', $ids( array( 'culoare', 'pret', 'umplutura', 'material', 'greutate', 'marime' ) ) );
	xfacets_same( array( true, 'manual', array( 'culoare', 'pret', 'umplutura', 'material', 'greutate', 'marime' ) ), array( $jackets['success'], $jackets['data']['order']['source'], xfs_shown( $f, $jackets['data']['order'] ) ), 'The dropped jackets order is not stored.' );
	xfacets_same( array( 'seen' => array( 'culoare', 'pret', 'umplutura', 'material', 'greutate', 'marime' ), 'source' => 'manual' ), xfs_seen( $f, 'geci' ), 'The storefront does not render the dropped jackets order.' );
	xfacets_same( $was, xfs_seen( $f, 'pantaloni' )['seen'], 'Dragging jackets changed trousers.' );

	// Trousers show four: the drag names exactly those, and the two they lack stay after them.
	$trousers = $drag( 'pantaloni', $ids( array( 'marime', 'pret', 'culoare', 'material' ) ) );
	xfacets_same( array( true, array( 'marime', 'pret', 'culoare', 'material' ) ), array( $trousers['success'], xfs_shown( $f, $trousers['data']['order'] ) ), 'The dropped trousers order is not stored.' );
	xfacets_same( array( $f['form']['umplutura'], $f['form']['greutate'] ), array_slice( $trousers['data']['order']['order'], -2 ), 'The facets trousers lack are not kept last.' );
	xfacets_same( array( 'marime', 'pret', 'culoare', 'material' ), xfs_seen( $f, 'pantaloni' )['seen'], 'The storefront does not render the dropped trousers order.' );
	xfacets_same( array( 'culoare', 'pret', 'umplutura', 'material', 'greutate', 'marime' ), xfs_seen( $f, 'geci' )['seen'], 'Dragging trousers changed jackets.' );
	xfacets_same( $GLOBALS['xfs_orders'], xfs_form_orders( $f ), 'A drag rewrote the shared form order.' );

	// A pin holds its place through a drag.
	$pinned = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_PIN, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['pret'], 'position' => '2' ) ) );
	$around = $drag( 'pantaloni', $ids( array( 'material', 'marime', 'pret', 'culoare' ) ) );
	xfacets_same( array( 'material', 'pret', 'marime', 'culoare' ), xfs_shown( $f, $around['data']['order'] ), 'A drag moved a pinned facet.' );
	xfs_ajax( XFacets_Admin_Facet_Order::ACTION_UNPIN, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['pret'] ) ) );

	// Refused, and nothing written: a facet the category lacks, a missing or repeated facet,
	// a malformed list, another language, another form's category, a stale version.
	$stored = ( new XFacets_Facet_Order_Store() )->get( $f['terms']['pantaloni'], $f['form']['id'] );
	$other  = 'de' === $f['lang'] ? 'en' : 'de';
	foreach ( array(
		array( $ids( array( 'pret', 'umplutura', 'marime', 'culoare', 'material' ) ), array() ),
		array( $ids( array( 'pret', 'marime', 'culoare' ) ), array() ),
		array( $ids( array( 'pret', 'pret', 'marime', 'culoare', 'material' ) ), array() ),
		array( '1 OR 1=1', array() ),
		array( array( $f['form']['pret'] ), array() ),
		array( $ids( array( 'pret', 'marime', 'culoare', 'material' ) ), array( 'lang' => $other ) ),
		array( $ids( array( 'pret', 'marime', 'culoare', 'material' ) ), array( 'category_id' => '0' ) ),
		array( $ids( array( 'pret', 'marime', 'culoare', 'material' ) ), array( 'form_id' => '999999' ) ),
		array( $ids( array( 'pret', 'marime', 'culoare', 'material' ) ), array( 'version' => '0' ) ),
	) as list( $order, $extra ) ) {
		$refused = $drag( 'pantaloni', $order, $extra );
		xfacets_same( false, $refused['success'], 'Accepted ' . wp_json_encode( array( $order, $extra ) ) );
	}
	xfacets_same( $stored, ( new XFacets_Facet_Order_Store() )->get( $f['terms']['pantaloni'], $f['form']['id'] ), 'A refused drag wrote an order.' );

	// Restore returns only jackets to the form order; trousers go back to where this test began.
	xfs_ajax( XFacets_Admin_Facet_Order::ACTION_RESTORE, xfs_scope( $f, 'geci' ) );
	xfacets_same( array( 'seen' => array( 'pret', 'umplutura', 'material', 'greutate', 'marime', 'culoare' ), 'source' => 'configured' ), xfs_seen( $f, 'geci' ), 'Restore did not return jackets to the form order.' );
	$back = $drag( 'pantaloni', implode( ',', array_map( static fn( string $key ): int => (int) $f['form'][ $key ], $was ) ) );
	xfacets_same( array( true, $was ), array( $back['success'], xfs_seen( $f, 'pantaloni' )['seen'] ), 'Trousers did not return to their order.' );
};

$tests['popular_facets_apply_writes_only_the_selected_category_form_and_language'] = static function (): void {
	$f = $GLOBALS['xfs_fixture'];
	if ( ! XFacets_Facet_Usage_Store::ready() ) {
		XFacets_Facet_Usage_Store::install();
	}
	( new XFacets_Facet_Usage_Lifecycle() )->enable( XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION );
	$rows      = XFacets_Facet_Usage_Revision::rows_from_form( xfacets_get_filter_form( $f['form']['id'] ) );
	$available = XFacets_Facet_Usage_Revision::available_facet_ids( $rows );
	$context   = array( 'lang' => $f['lang'], 'form_id' => $f['form']['id'], 'category_id' => $f['terms']['geci'], 'revision' => XFacets_Facet_Usage_Revision::revision( $rows ) );
	// 120 jacket sessions: 90 use Culoare, 60 Mărime, 30 Umplutură. The same visitors in another
	// language of the same category are another context and must not count here.
	$events = array();
	for ( $i = 0; $i < 120; $i++ ) {
		foreach ( array( $f['lang'], 'de' === $f['lang'] ? 'en' : 'de' ) as $lang ) {
			$shared   = array( 'key' => substr( hash( 'sha256', 'xft165|' . $i ), 0, 32 ), 'available_facet_ids' => $available ) + array( 'lang' => $lang ) + $context;
			$events[] = array( 'type' => 'visit' ) + $shared;
			foreach ( $lang === $f['lang'] ? array( 'culoare' => 90, 'marime' => 60, 'umplutura' => 30 ) : array( 'greutate' => 120 ) as $facet => $count ) {
				if ( $i < $count ) {
					$events[] = array( 'type' => 'use', 'facet_id' => $f['form'][ $facet ] ) + $shared;
				}
			}
		}
	}
	foreach ( array_chunk( $events, 20 ) as $batch ) {
		xfacets_false( is_wp_error( ( new XFacets_Facet_Usage_Store() )->record( $batch, time(), XFacets_Facet_Usage_Context::secret() ) ), 'Synthetic usage was not stored.' );
	}

	$before  = xfs_seen( $f, 'pantaloni' );
	$report  = xfs_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, xfs_scope( $f, 'geci' ) )['data'];
	$keys    = array_flip( array_diff_key( $f['form'], array( 'id' => 1 ) ) );
	$preview = array_map( static fn( $id ) => $keys[ $id ], $report['report']['suggested_order'] );
	xfacets_same( array( 120, array( 'culoare', 'marime', 'umplutura', 'pret', 'material', 'greutate' ) ), array( $report['report']['eligible_sessions'], $preview ), 'The suggestion is not this language\'s usage (75%, 50%, 25%, then form order).' );
	$applied = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_APPLY, xfs_scope( $f, 'geci' ) );
	xfacets_same( array( true, $preview ), array( $applied['success'], xfs_shown( $f, $applied['data']['order'] ) ), 'Apply did not store the previewed order.' );
	xfacets_same( array( 'seen' => $preview, 'source' => 'manual' ), xfs_seen( $f, 'geci' ), 'Shoppers do not see the applied jackets order.' );
	xfacets_same( $before, xfs_seen( $f, 'pantaloni' ), 'Applying to jackets changed trousers.' );
	xfacets_same( $GLOBALS['xfs_orders'], xfs_form_orders( $f ), 'Apply rewrote the shared form.' );
	xfacets_same( array( $f['terms']['pantaloni'], $f['terms']['geci'] ) === array_keys( array_filter( array( $f['terms']['pantaloni'] => get_term_meta( $f['terms']['pantaloni'], XFacets_Facet_Order_Store::META_KEY, true ), $f['terms']['geci'] => get_term_meta( $f['terms']['geci'], XFacets_Facet_Order_Store::META_KEY, true ), $f['terms']['upper'] => get_term_meta( $f['terms']['upper'], XFacets_Facet_Order_Store::META_KEY, true ), $f['terms']['lower'] => get_term_meta( $f['terms']['lower'], XFacets_Facet_Order_Store::META_KEY, true ) ) ) ), true, 'An order was written for a category nobody selected.' );

	// The same category under another language is not a scope: nothing can be applied to it.
	$foreign = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_APPLY, array( 'lang' => 'de' === $f['lang'] ? 'en' : 'de' ) + xfs_scope( $f, 'geci' ) );
	xfacets_same( array( false, 'xfacets_facet_order_unknown_category' ), array( $foreign['success'], $foreign['data']['code'] ?? null ), 'An order was applied across languages.' );

	// Trousers have usage of their own form too, but no suggestion without enough sessions.
	$quiet = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_APPLY, xfs_scope( $f, 'pantaloni' ) );
	xfacets_same( array( false, 'xfacets_facet_order_no_suggestion' ), array( $quiet['success'], $quiet['data']['code'] ?? null ), 'Trousers got a suggestion from jackets\' sessions.' );
};

$tests['a_parent_category_order_is_not_inherited'] = static function (): void {
	$f      = $GLOBALS['xfs_fixture'];
	$before = array( xfs_seen( $f, 'geci' ), xfs_seen( $f, 'pantaloni' ) );
	$pinned = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_PIN, xfs_scope( $f, 'lower', array( 'facet_id' => (string) $f['form']['culoare'], 'position' => '1' ) ) );
	xfacets_same( true, $pinned['success'], 'The parent category could not be ordered.' );
	xfacets_same( array( 'culoare', 'pret', 'material' ), xfs_seen( $f, 'lower' )['seen'], 'The parent category does not render its own order, or shows its children\'s facets.' );
	xfacets_same( $before, array( xfs_seen( $f, 'geci' ), xfs_seen( $f, 'pantaloni' ) ), 'A child category inherited its parent\'s order.' );
	xfs_ajax( XFacets_Admin_Facet_Order::ACTION_RESTORE, xfs_scope( $f, 'lower' ) );
};

$tests['a_new_facet_is_appended_and_a_deleted_one_is_ignored'] = static function (): void {
	$f     = $GLOBALS['xfs_fixture'];
	$geci  = xfs_seen( $f, 'geci' )['seen'];
	$pants = xfs_seen( $f, 'pantaloni' )['seen'];
	// A seventh facet joins the shared form in second place: a second Material facet, so it has
	// values in both categories.
	$added = xfs_facet( $f['form']['id'], 'xft165-material-2', 'Material (nou)', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'product_attribute', '_source_value' => 'pa_xft165-material', '_show_when' => 'always', '_order' => '1' ) );
	wp_cache_flush();
	XFacets_Facet_Order_Visibility::reset();
	try {
		// Categories with their own order keep it and get the new facet last.
		xfacets_same( array_merge( $geci, array( 'facet-' . $added ) ), xfs_seen( $f, 'geci' )['seen'], 'A new facet disturbed the jackets order.' );
		xfacets_same( array_merge( $pants, array( 'facet-' . $added ) ), xfs_seen( $f, 'pantaloni' )['seen'], 'A new facet disturbed the trousers order.' );
		// A category without an override follows the form, where the new facet is early.
		xfacets_same( 'facet-' . $added, xfs_seen( $f, 'lower' )['seen'][1], 'A category without an order does not follow the form.' );
		$state = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_STATE, xfs_scope( $f, 'pantaloni' ) )['data']['order'];
		xfacets_same( $added, array_values( array_diff( $state['order'], $state['hidden'] ) )[4], 'The editor does not list the new facet last among the shown.' );
	} finally {
		wp_delete_post( $added, true );
		wp_cache_flush();
		XFacets_Facet_Order_Visibility::reset();
	}
	// Deleted again: stored orders that never named it, and those that would have, ignore it.
	xfacets_same( array( $geci, $pants ), array( xfs_seen( $f, 'geci' )['seen'], xfs_seen( $f, 'pantaloni' )['seen'] ), 'A deleted facet left a trace in a category order.' );
};

$tests['the_results_shortcode_does_not_render_inside_itself'] = static function (): void {
	// A WooCommerce product archive renders the shop page's content in its header. When that
	// content holds the results shortcode, the results template used to start itself again
	// without end. Reproduced with the same hook the template fires.
	$f       = $GLOBALS['xfs_fixture'];
	$queries = 0;
	$count   = static function () use ( &$queries ): void {
		++$queries;
	};
	$nested  = static function (): void {
		echo '<!--nested-->' . do_shortcode( '[xfacets_search_results]' ) . '<!--/nested-->';
	};
	add_action( 'xfacets_after_page_facets_query', $count );
	add_action( 'woocommerce_shop_loop_header', $nested );
	$_GET            = array( $f['param'] => 'xft165-pantaloni' );
	$_REQUEST        = $_GET;
	$GLOBALS['post'] = get_post( $f['page'] );
	try {
		$html = do_shortcode( '[xfacets_search_results]' );
	} finally {
		remove_action( 'woocommerce_shop_loop_header', $nested );
		remove_action( 'xfacets_after_page_facets_query', $count );
		unset( $GLOBALS['post'] );
		$_GET     = array();
		$_REQUEST = array();
	}
	xfacets_same( 1, $queries, 'The results were queried again from inside their own rendering.' );
	xfacets_contains( '<!--nested--><!--/nested-->', $html, 'The inner occurrence rendered something.' );
	xfacets_true( str_contains( $html, 'XFT-165 pantaloni' ), 'The outer results are missing.' );
	// And the next, separate rendering works again.
	$_GET = $_REQUEST = array( $f['param'] => 'xft165-geci' );
	$GLOBALS['post'] = get_post( $f['page'] );
	$again           = do_shortcode( '[xfacets_search_results]' );
	unset( $GLOBALS['post'] );
	$_GET = $_REQUEST = array();
	xfacets_true( str_contains( $again, 'XFT-165 geac' ), 'The guard stayed closed after the first rendering.' );
};

$tests['restore_returns_only_the_selected_category_to_the_form_order'] = static function (): void {
	$f        = $GLOBALS['xfs_fixture'];
	$geci     = xfs_seen( $f, 'geci' );
	$restored = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_RESTORE, xfs_scope( $f, 'pantaloni' ) );
	xfacets_same( array( true, 'configured', array() ), array( $restored['success'], $restored['data']['order']['source'], $restored['data']['order']['pins'] ), 'Restore failed.' );
	xfacets_same( array( 'seen' => array( 'pret', 'material', 'marime', 'culoare' ), 'source' => 'configured' ), xfs_seen( $f, 'pantaloni' ), 'Trousers did not return to the form order.' );
	xfacets_same( $geci, xfs_seen( $f, 'geci' ), 'Restoring trousers changed jackets.' );
	xfacets_same( 'manual', $geci['source'], 'Jackets lost their own order.' );
	xfacets_same( $GLOBALS['xfs_orders'], xfs_form_orders( $f ), 'The shared form order was rewritten.' );

	// Leave the acceptance state for the browser: jackets in form order, trousers with Mărime
	// before Material, collection off.
	xfs_ajax( XFacets_Admin_Facet_Order::ACTION_RESTORE, xfs_scope( $f, 'geci' ) );
	xfs_ajax( XFacets_Admin_Facet_Order::ACTION_MOVE, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['marime'], 'direction' => 'up' ) ) );
	( new XFacets_Facet_Usage_Lifecycle() )->disable();
	xfacets_same( array( 'pret', 'umplutura', 'material', 'greutate', 'marime', 'culoare' ), xfs_seen( $f, 'geci' )['seen'], 'Geci iarnă does not end in the acceptance order.' );
	xfacets_same( array( 'pret', 'marime', 'material', 'culoare' ), xfs_seen( $f, 'pantaloni' )['seen'], 'Pantaloni does not end in the acceptance order.' );
};

$tests['no_cat_applies_its_suggestion_to_the_shared_default_order_all_or_nothing'] = static function (): void {
	global $wpdb;
	$f        = $GLOBALS['xfs_fixture'];
	$form     = (int) $f['form']['id'];
	$keys     = array_flip( array_diff_key( $f['form'], array( 'id' => 1 ) ) );
	$previous = (int) $GLOBALS['xfs_previous_default'];
	// Stored facet IDs of the form in configured order, read straight from the database.
	$stored = static function ( $db ) use ( $form ): array {
		$rows = $db->get_results( $db->prepare( "SELECT o.post_id, o.meta_value FROM {$db->postmeta} f JOIN {$db->postmeta} o ON o.post_id = f.post_id AND o.meta_key = '_order' WHERE f.meta_key = '_form_id' AND f.meta_value = %s", (string) $form ), ARRAY_A );
		usort( $rows, static fn( $l, $r ) => ( (int) $l['meta_value'] <=> (int) $r['meta_value'] ) ?: ( (int) $l['post_id'] <=> (int) $r['post_id'] ) );

		return array_map( 'intval', array_column( $rows, 'post_id' ) );
	};
	$named   = static fn( array $ids ): array => array_map( static fn( $id ) => $keys[ $id ] ?? 'cat', $ids );
	$fresh   = static function () use ( $stored, $wpdb ): void {
		// What the next admin request sees: nothing cached from this process.
		foreach ( $stored( $wpdb ) as $id ) {
			clean_post_cache( $id );
		}
	};
	$input   = static function () use ( $f, $form ): array {
		$report = xfs_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, array( 'lang' => $f['lang'], 'form_id' => (string) $form, 'category_id' => '0', 'range' => '7' ) )['data'];

		return array( 'lang' => $f['lang'], 'form_id' => (string) $form, 'range' => '7', 'version' => $report['order']['default_version'] );
	};
	$apply   = static fn( array $post ): array => xfs_ajax( XFacets_Admin_Facet_Order::ACTION_DEFAULT, $post );
	$results = static function ( string $category ) use ( $f ): array {
		$_GET = $_REQUEST = array( $f['param'] => 'xft165-' . $category );
		$GLOBALS['post'] = get_post( $f['page'] );
		$html = do_shortcode( $GLOBALS['post']->post_content );
		unset( $GLOBALS['post'] );
		$_GET = $_REQUEST = array();
		preg_match_all( '/\bpost-(\d+)\b/', $html, $ids );
		preg_match( '/xfacets_search_data\.count = (\d+)/', $html, $count );
		$ids = array_values( array_unique( $ids[1] ) );
		sort( $ids );

		return array( $ids, $count[1] ?? null );
	};

	// Starting point left by the tests above: trousers have a manual order, jackets none.
	$original = $stored( $wpdb );
	xfacets_same( array( 'cat', 'pret', 'umplutura', 'material', 'greutate', 'marime', 'culoare' ), $named( $original ), 'The shared order is not the fixture order.' );
	xfacets_same( array( 'manual', 'configured' ), array( xfs_seen( $f, 'pantaloni' )['source'], xfs_seen( $f, 'geci' )['source'] ), 'Wrong starting state.' );
	$trousers = xfs_seen( $f, 'pantaloni' );
	$products = array( $results( 'pantaloni' ), $results( 'geci' ) );
	$entry    = ( new XFacets_Facet_Order_Store() )->get( $f['terms']['pantaloni'], $form );

	// Usage without a fixed category is measured for the default form: the shared form, here.
	update_option( 'xfacets_default_filter_form_id', $form );
	( new XFacets_Facet_Usage_Lifecycle() )->enable( XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION );
	$rows      = XFacets_Facet_Usage_Revision::rows_from_form( xfacets_get_filter_form( $form ) );
	$revision  = XFacets_Facet_Usage_Revision::revision( $rows );
	$available = XFacets_Facet_Usage_Revision::available_facet_ids( $rows );
	$events    = array();
	for ( $i = 0; $i < 120; $i++ ) {
		$shared   = array( 'key' => substr( hash( 'sha256', 'xft165-nocat|' . $i ), 0, 32 ), 'available_facet_ids' => $available, 'lang' => $f['lang'], 'form_id' => $form, 'category_id' => 0, 'revision' => $revision );
		$events[] = array( 'type' => 'visit' ) + $shared;
		foreach ( array( 'culoare' => 90, 'marime' => 60 ) as $facet => $count ) {
			if ( $i < $count ) {
				$events[] = array( 'type' => 'use', 'facet_id' => $f['form'][ $facet ] ) + $shared;
			}
		}
	}
	foreach ( array_chunk( $events, 20 ) as $batch ) {
		xfacets_false( is_wp_error( ( new XFacets_Facet_Usage_Store() )->record( $batch, time(), XFacets_Facet_Usage_Context::secret() ) ), 'Synthetic No cat usage was not stored.' );
	}
	$report = xfs_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, array( 'lang' => $f['lang'], 'form_id' => (string) $form, 'category_id' => '0', 'range' => '7' ) )['data'];
	xfacets_same( array( 120, array( 'culoare', 'marime', 'pret', 'umplutura', 'material', 'greutate' ), true ), array( $report['report']['eligible_sessions'], $named( $report['report']['suggested_order'] ), $report['order']['default_applicable'] ), 'No cat does not suggest by usage (75%, 50%, then form order).' );
	$target = array( 'cat', 'culoare', 'marime', 'pret', 'umplutura', 'material', 'greutate' );

	// 1. Another writer holds the rows (an editor in the middle of saving): Apply cannot lock
	//    them, gives up, and has written nothing.
	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$other->set_prefix( $wpdb->prefix );
	$other->query( 'START TRANSACTION' );
	xfacets_same( count( $original ), count( $other->get_col( "SELECT post_id FROM {$other->postmeta} WHERE meta_key = '_order' AND post_id IN ( " . implode( ',', $original ) . ' ) FOR UPDATE' ) ), 'The second connection did not lock the order rows.' );
	$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
	$wpdb->suppress_errors( true );
	$read    = $input();
	$blocked = $apply( $read );
	xfacets_same( array( false, 'xfacets_facet_order_failed' ), array( $blocked['success'], $blocked['data']['code'] ?? null ), 'Apply wrote, or claimed success, while another writer held the order.' );

	// 2. That writer stores its own complete order and commits. Apply still names the form state
	//    it read before: under the lock it no longer matches, and the editor's order survives whole.
	$concurrent = array_merge( array( $original[0], $original[2], $original[1] ), array_slice( $original, 3 ) );
	foreach ( $concurrent as $position => $id ) {
		$other->update( $other->postmeta, array( 'meta_value' => (string) $position ), array( 'post_id' => $id, 'meta_key' => '_order' ) );
	}
	$other->query( 'COMMIT' );
	$conflict = $apply( $read );
	xfacets_same( array( false, 'xfacets_facet_order_conflict', $concurrent ), array( $conflict['success'], $conflict['data']['code'] ?? null, $stored( $other ) ), 'A concurrent complete order was overwritten, or the stale Apply was accepted.' );

	// 3. A write that fails part way (the third row here) is rolled back as a whole.
	$fresh();
	$updates = 0;
	$break   = static function ( string $query ) use ( &$updates, $wpdb ): string {
		return 0 === strpos( $query, "UPDATE `{$wpdb->postmeta}`" ) && 3 === ++$updates ? 'UPDATE xft165_no_such_table SET a = 1' : $query;
	};
	add_filter( 'query', $break );
	$failed = $apply( $input() );
	remove_filter( 'query', $break );
	xfacets_same( array( false, 'xfacets_facet_order_failed', $concurrent, true ), array( $failed['success'], $failed['data']['code'] ?? null, $stored( $other ), 3 <= $updates ), 'A write that failed part way left a partial order.' );
	$fresh();
	xfacets_same( $named( $concurrent ), array_map( static fn( $facet ) => $keys[ (int) $facet->get_id() ] ?? 'cat', array_values( xfacets_get_filter_form( $form )->get_facets() ) ), 'A rolled-back order is served from cache.' );
	$wpdb->suppress_errors( false );
	$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 50' );

	// 3b. The form's meaning changes elsewhere after Apply's own check: a facet is hidden, which
	//     leaves every facet ID and position as they were. This process still holds the old
	//     form in its cache, as a request that started earlier would. Under the lock the form is
	//     read again and its measurement revision no longer matches: nothing is written.
	xfacets_same( true, xfacets_save_facets_order( $original, $form ), 'The editor write path failed.' );
	$read = $input();
	$other->update( $other->postmeta, array( 'meta_value' => 'hidden' ), array( 'post_id' => $f['form']['greutate'], 'meta_key' => '_show_when' ) );
	$semantic = $apply( $read );
	xfacets_same( array( false, 'xfacets_facet_order_conflict', $original ), array( $semantic['success'], $semantic['data']['code'] ?? null, $stored( $other ) ), 'A suggestion made before a facet was hidden was applied.' );
	$other->update( $other->postmeta, array( 'meta_value' => 'always' ), array( 'post_id' => $f['form']['greutate'], 'meta_key' => '_show_when' ) );
	$fresh();

	// 3c. The editor's drag goes through the same writer, which takes nothing on trust: the list
	//     must be exactly this form's facets, each once.
	$drag  = static fn( $list, $id ): array => xfs_ajax( 'xfacets_update_facets_order', array( 'facets_order' => $list, 'form_id' => $id ) );
	$alien = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_form_id' AND meta_value <> %s LIMIT 1", (string) $form ) );
	$strs  = array_map( 'strval', $original );
	xfacets_true( 0 < $alien, 'The runtime has no facet of another form to test with.' );
	foreach ( array(
		'a repeated facet'          => array( array_merge( $strs, array( $strs[0] ) ), (string) $form ),
		'a missing facet'           => array( array_slice( $strs, 1 ), (string) $form ),
		'a facet of another form'   => array( array_merge( array_slice( $strs, 1 ), array( (string) $alien ) ), (string) $form ),
		'a post that is not a facet' => array( array_merge( array_slice( $strs, 1 ), array( (string) $f['page'] ) ), (string) $form ),
		'a padded number'           => array( array_merge( array( '0' . $strs[0] ), array_slice( $strs, 1 ) ), (string) $form ),
		'text'                      => array( array_merge( array( $strs[0] . ' OR 1=1' ), array_slice( $strs, 1 ) ), (string) $form ),
		'a nested list'             => array( array( $strs ), (string) $form ),
		'no list'                   => array( 'x', (string) $form ),
		'another form'              => array( array_reverse( $strs ), (string) $previous ),
		'no form'                   => array( array_reverse( $strs ), '' ),
	) as $label => list( $list, $id ) ) {
		$refused = $drag( $list, $id );
		xfacets_same( array( true, $original ), array( $refused['data']['err'] ?? null, $stored( $other ) ), 'The editor saved ' . $label . '.' );
	}
	xfacets_same( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_order'", $f['page'] ) ), 'An order was created for a post that is not a facet.' );
	$moved = array_merge( array( $strs[1], $strs[0] ), array_slice( $strs, 2 ) );
	$saved = $drag( $moved, (string) $form );
	xfacets_same( array( false, array_map( 'intval', $moved ) ), array( $saved['data']['error'] ?? null, $stored( $other ) ), 'A valid drag was not saved as one whole order.' );
	xfacets_same( true, xfacets_save_facets_order( $original, $form ), 'The editor write path failed.' );
	xfacets_same( $original, $stored( $other ), 'The editor write path did not commit the whole order.' );

	// 3d. Without transactions (MyISAM) the conditional write is refused rather than run row by
	//     row; nothing changes. The throwaway table is put back to InnoDB.
	$wpdb->query( "ALTER TABLE {$wpdb->postmeta} ENGINE = MyISAM" );
	xfacets_false( xfacets_postmeta_is_transactional(), 'The table is still transactional.' );
	$unsafe = $apply( $input() );
	$wpdb->query( "ALTER TABLE {$wpdb->postmeta} ENGINE = InnoDB" );
	xfacets_same( array( true, false, 'xfacets_facet_order_failed', $original ), array( xfacets_postmeta_is_transactional(), $unsafe['success'], $unsafe['data']['code'] ?? null, $stored( $other ) ), 'Apply ran without transactions.' );

	// 4. Apply for real: one complete order, the hidden category facet in its slot, caches cleared.
	$applied = $apply( $input() );
	xfacets_same( array( true, true, $target ), array( $applied['success'], $applied['data']['default']['changed'] ?? null, $named( $stored( $other ) ) ), 'The suggestion was not committed as the default order.' );
	xfacets_same( $target, array_map( static fn( $facet ) => $keys[ (int) $facet->get_id() ] ?? 'cat', array_values( xfacets_get_filter_form( $form )->get_facets() ) ), 'The form still serves the old order after the commit.' );
	xfacets_same( $revision, XFacets_Facet_Usage_Revision::revision( XFacets_Facet_Usage_Revision::rows_from_form( xfacets_get_filter_form( $form ) ) ), 'Reordering changed the measurement revision.' );

	// Jackets have no order of their own and follow the new default; trousers keep theirs.
	xfacets_same( array( 'seen' => array( 'culoare', 'marime', 'pret', 'umplutura', 'material', 'greutate' ), 'source' => 'configured' ), xfs_seen( $f, 'geci' ), 'A category without its own order does not follow the new default.' );
	xfacets_same( array( $trousers, $entry ), array( xfs_seen( $f, 'pantaloni' ), ( new XFacets_Facet_Order_Store() )->get( $f['terms']['pantaloni'], $form ) ), 'A saved category order or its entry changed.' );
	xfacets_same( $products, array( $results( 'pantaloni' ), $results( 'geci' ) ), 'Reordering changed the products found.' );

	// Applied again: nothing is written. The old form state is refused.
	$again = $apply( $input() );
	xfacets_same( array( true, false ), array( $again['success'], $again['data']['default']['changed'] ?? null ), 'A repeated apply wrote again.' );
	$stale = $apply( $read );
	xfacets_same( array( false, 'xfacets_facet_order_conflict', $target ), array( $stale['success'], $stale['data']['code'] ?? null, $named( $stored( $other ) ) ), 'A stale apply was accepted.' );

	// Restore for trousers returns to the current default (without the facets trousers lack).
	$restored = xfs_ajax( XFacets_Admin_Facet_Order::ACTION_RESTORE, xfs_scope( $f, 'pantaloni' ) );
	xfacets_same( array( 'seen' => array( 'culoare', 'marime', 'pret', 'material' ), 'source' => 'configured' ), xfs_seen( $f, 'pantaloni' ), 'Restore does not return to the current default order.' );

	// Collection off: the manual configured order stays usable, and Apply has nothing to read.
	( new XFacets_Facet_Usage_Lifecycle() )->disable();
	xfacets_same( true, xfacets_save_facets_order( $original, $form ), 'The configured order cannot be set by hand with collection off.' );
	xfacets_same( $GLOBALS['xfs_orders'], xfs_form_orders( $f ), 'The fixture order was not put back.' );

	// Back to the acceptance state for the browser: jackets configured, trousers with Mărime
	// before Material. The previous default form is restored when the run ends.
	xfs_ajax( XFacets_Admin_Facet_Order::ACTION_MOVE, xfs_scope( $f, 'pantaloni', array( 'facet_id' => (string) $f['form']['marime'], 'direction' => 'up' ) ) );
	xfacets_same( array( 'pret', 'umplutura', 'material', 'greutate', 'marime', 'culoare' ), xfs_seen( $f, 'geci' )['seen'], 'Geci iarnă does not end in the acceptance order.' );
	xfacets_same( array( 'pret', 'marime', 'material', 'culoare' ), xfs_seen( $f, 'pantaloni' )['seen'], 'Pantaloni does not end in the acceptance order.' );
};

xfacets_run( $tests, 'XFT-165 shared form, two categories' );

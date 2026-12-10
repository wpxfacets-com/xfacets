<?php
/**
 * XFT-144 manual per-category order in a real WordPress runtime. Run with `runtime.sh order`
 * after `runtime.sh popular`, whose synthetic local usage (collection on, a busy category with a
 * suggestion) it reuses for Apply. This scenario connects the runtime to managed Main itself, to
 * compare managed and WordPress filtering; Popular Facets stays local either way.
 *
 * Real here: WordPress, WooCommerce products and terms, term meta, the plugin's shortcodes, the
 * admin AJAX handlers with real nonces and capabilities, the REST refinement route, the gateway
 * client and es-gateway on a throwaway Elasticsearch node. The scenario builds the product index
 * through the real sync (`wp xfacets index rebuild`), so managed search is answered by
 * Elasticsearch; every managed query is checked to have used the gateway, never the fallback.
 * Simulated: the control plane and DNS/TLS (network-boundary.php). All data is synthetic, with
 * `xft143-`/`xft144-` names. The run ends with the busy category's order applied, ready for
 * `order-browser.mjs`.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Facet_Order_Resolver' ) ) {
	fwrite( STDERR, "Run this through runtime.sh order in the integration runtime.\n" );
	exit( 1 );
}

// WP-CLI is not an admin request; load and register the handlers as the admin bootstrap does.
require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-facet-usage.php';
require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-facet-order.php';
require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

final class XFO_Ajax_Response extends RuntimeException {
	public function __construct( public array $payload ) {
		parent::__construct( 'ajax response' );
	}
}

$GLOBALS['xfo_changes']    = array();
$GLOBALS['xfo_transports'] = array();
// Which transport answered each listing query: `gateway` only when Elasticsearch did.
add_action(
	'xfacets_after_page_facets_query',
	static function ( $result ): void {
		$GLOBALS['xfo_transports'][] = is_object( $result ) ? (string) ( $result->product_transport ?? '' ) : '';
	}
);
add_action(
	'xfacets_facet_order_changed',
	static function ( $term_id, $form_id, $language ): void {
		$GLOBALS['xfo_changes'][] = array( $term_id, $form_id, $language );
	},
	10,
	3
);

/** Call a registered admin AJAX handler as WordPress would, capturing its JSON response. */
function xfo_ajax( string $action, array $post ): array {
	$_POST    = $post + array( 'action' => $action, '_xfacets_nonce' => wp_create_nonce( 'xfacets' ) );
	$_REQUEST = $_POST;
	$handler  = static function () {
		return static function () {
			throw new XFO_Ajax_Response( (array) json_decode( (string) ob_get_clean(), true ) );
		};
	};
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $handler );
	ob_start();
	try {
		do_action( 'wp_ajax_' . $action );
	} catch ( XFO_Ajax_Response $response ) {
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

/** Storefront pages over the synthetic catalogue of `popular.php`; idempotent. */
function xfo_fixture(): array {
	$existing = get_option( 'xft144_int_fixture' );
	if ( is_array( $existing ) ) {
		return $existing;
	}
	$report = get_option( 'xft143_int_fixture' );
	if ( ! is_array( $report ) ) {
		xfacets_fail( 'Run `runtime.sh popular` first: its synthetic usage is reused here.' );
	}
	// The synthetic catalogue (five products with a brand, a supplement form and a price) is
	// created by `popular.php`, which this scenario follows.
	if ( ! wc_get_product_id_by_sku( 'xft144-1' ) ) {
		xfacets_fail( 'Run `runtime.sh popular` first: its synthetic catalogue is reused here.' );
	}
	$form    = $report['form']['id'];
	$second  = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'XFT-144 second form' ), true );
	$content = '[xfacets_filter_form form-id="' . $form . '"][xfacets_search_results]';
	$pages   = array();
	foreach ( array( 'shop' => $content, 'two' => '[xfacets_filter_form form-id="' . $form . '"][xfacets_filter_form form-id="' . $second . '"][xfacets_search_results]' ) as $key => $body ) {
		$pages[ $key ] = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'xft144-' . $key, 'post_name' => 'xft144-' . $key, 'post_content' => $body ), true );
	}
	$fixture = array( 'report' => $report, 'pages' => $pages, 'param' => 'f_xft143-cat' );
	update_option( 'xft144_int_fixture', $fixture, false );

	return $fixture;
}

/**
 * Facet values as (slug, count) pairs sorted by slug. The WordPress fallback returns terms with
 * equal counts in no stable order, so value order is not part of the parity check.
 */
function xfo_values( $values ): array {
	$pairs = array_map( static fn( $v ) => array( $v['slug'] ?? null, $v['count'] ?? null ), array_values( (array) $values ) );
	usort( $pairs, static fn( $a, $b ) => strcmp( (string) $a[0], (string) $b[0] ) );

	return $pairs;
}

function xfo_request( array $query ): void {
	$_GET     = $query;
	$_REQUEST = $query;
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0 Safari/537.36';
}

/** Render a page as a page load would: the form's data-state and the listing. */
function xfo_render( int $page, array $query ): array {
	xfo_request( $query );
	$GLOBALS['post'] = get_post( $page );
	$html            = do_shortcode( $GLOBALS['post']->post_content );
	unset( $GLOBALS['post'] );
	preg_match_all( '/data-state="([^"]*)"/', $html, $states );
	preg_match( '/xfacets_search_data\.count = (\d+);/', $html, $count );
	preg_match( '/xfacets_search_data\.initial_facets = (\{.*\});/', $html, $initial );
	preg_match_all( '/\bpost-(\d+)\b/', $html, $ids );
	$ids = array_values( array_unique( array_map( 'intval', $ids[1] ) ) );
	sort( $ids );
	$selected = array();
	foreach ( (array) json_decode( $initial[1] ?? '{}', true ) as $slug => $facet ) {
		$selected[ $slug ] = array( $facet['selected_values'] ?? null, $facet['selected_values_excluded'] ?? null, xfo_values( $facet['values'] ?? array() ) );
	}

	return array(
		'states'  => array_map( static fn( $s ) => json_decode( html_entity_decode( $s, ENT_QUOTES ), true ), $states[1] ),
		'listing' => array( 'count' => isset( $count[1] ) ? (int) $count[1] : null, 'ids' => $ids, 'facets' => $selected ),
	);
}

/** One REST refinement, as the Vue app sends it. */
function xfo_refine( array $query ): array {
	xfo_request( $query );
	$request = new WP_REST_Request( 'GET', '/xfacets/v1/search/products' );
	$request->set_query_params( $query );
	$data = (array) rest_do_request( $request )->get_data();
	preg_match_all( '/\bpost-(\d+)\b/', (string) ( $data['html'] ?? '' ), $ids );
	$ids = array_values( array_unique( array_map( 'intval', $ids[1] ) ) );
	sort( $ids );
	$facets = array();
	foreach ( (array) ( $data['facets'] ?? array() ) as $slug => $facet ) {
		$facets[ $slug ] = array( $facet['selected_values'], $facet['selected_values_excluded'], xfo_values( $facet['values'] ) );
	}

	return array( 'count' => $data['count'] ?? null, 'ids' => $ids, 'facets' => $facets, 'keys' => array_keys( (array) ( $data['facets'] ?? array() ) ) );
}

/** Listing and refinement for one category on WordPress and on managed Elasticsearch. */
function xfo_listings( array $f, string $category ): array {
	$query    = array( $f['param'] => 'xft143-' . $category );
	$refine   = array( $f['param'] => array( 'xft143-' . $category ), 'f_xft143-brand' => array( 'xft144-acme' ) );
	$settings = get_option( 'xfacets_settings', array() );
	$result   = array();
	foreach ( array( 'wp-query', 'elastic-search' ) as $mode ) {
		$changed = $settings;
		$changed['general']['product']['filter_mode'] = $mode;
		update_option( 'xfacets_settings', $changed );
		$GLOBALS['xfo_transports'] = array();
		$result[ $mode ] = array( 'page' => xfo_render( $f['pages']['shop'], $query )['listing'], 'refine' => xfo_refine( $refine ) );
		$expected        = 'elastic-search' === $mode ? 'gateway' : '';
		xfacets_same( array( $expected ), array_values( array_unique( $GLOBALS['xfo_transports'] ) ), $mode . ' listing for ' . $category . ' used another transport.' );
	}
	update_option( 'xfacets_settings', $settings );

	return $result;
}

function xfo_scope( array $f, string $category ): array {
	return array( 'lang' => $f['report']['lang'], 'form_id' => (string) $f['report']['form']['id'], 'category_id' => (string) $f['report']['terms'][ $category ], 'range' => '7' );
}

function xfo_version( array $f, string $category ): int {
	$entry = ( new XFacets_Facet_Order_Store() )->get( $f['report']['terms'][ $category ], $f['report']['form']['id'] );

	return null === $entry ? 0 : $entry['version'];
}

function xfo_configured( array $f ): array {
	$form = $f['report']['form'];

	return array( $form['search'], $form['price'], $form['brand'], $form['form'], $form['cat'] );
}

/** A connected Main assignment, as the control plane would leave it, for the managed half. */
function xfo_fixture_main(): void {
	// This current-client scenario starts in partition mode; the shared historical default stays legacy.
	xft_int_update_boundary_state( array( 'slot' => 1, 'revision' => 7, 'index_mode' => 'language_partitions_v1', 'dpa_status' => 'accepted_current', 'gateway_fault' => null, 'control_plane_fault' => null ) );
	$settings         = get_option( 'xfacets_settings', array() );
	$settings         = is_array( $settings ) ? $settings : array();
	$settings['auth'] = array( 'licence_key' => 'synthetic-licence-key', 'licence_secret' => 'synthetic-licence-secret' );
	update_option( 'xfacets_settings', $settings );
	update_option( XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION, 'synthetic-installation-xft143-0001', false );
	$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xft_int_assignment_payload( 1, 7 ) );
	xfacets_false( is_wp_error( $assignment ), 'The Main assignment payload was rejected.' );
	// One fenced create of the assignment bytes, as the coordinated environment action stores them
	// (`XFacets_Index_Slot_Assignment::store()` no longer exists). The identical row of an earlier
	// run on the same runtime is accepted; any other row is a failure, never overwritten.
	$slots = XFacets_Index_Slot_Datastore::instance();
	xfacets_true( $slots->acquire_lock(), 'The index-slot lock is held elsewhere.' );
	try {
		$stored = $slots->create( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION, $assignment->serialized() );
	} finally {
		$slots->release_lock();
	}
	xfacets_true( in_array( $stored, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true ), 'The Main assignment fixture was rejected: ' . $stored );
	xfacets_true( null !== \XFacets\Indexables\XFacets_Index_Slot_Assignment::current(), 'The Main assignment fixture is not readable.' );
	xfacets()->gateway_client->flush_entitlement();
}

wp_set_current_user( (int) get_user_by( 'login', 'xft141-admin' )->ID );
$GLOBALS['xfo_fixture'] = xfo_fixture();
xfo_fixture_main();
// REST refinements resolve only the default form (XFT-146), so the synthetic form is the default.
// The first wp-admin visit would otherwise run the initial form setup and pick another default.
update_option( 'xfacets_default_filter_form_id', $GLOBALS['xfo_fixture']['report']['form']['id'] );
update_option( 'xfacets_initial_form_setup', true );
foreach ( $GLOBALS['xfo_fixture']['report']['terms'] as $term ) {
	delete_term_meta( $term, XFacets_Facet_Order_Store::META_KEY );
}
// Index the catalogue through the real gateway sync so managed search answers from Elasticsearch.
$xfo_settings = get_option( 'xfacets_settings', array() );
$xfo_managed  = $xfo_settings;
$xfo_managed['general']['product']['filter_mode'] = 'elastic-search';
update_option( 'xfacets_settings', $xfo_managed );
WP_CLI::runcommand( 'xfacets index rebuild --yes --force', array( 'launch' => false, 'exit_error' => true ) );
update_option( 'xfacets_settings', $xfo_settings );
$GLOBALS['xfo_orders'] = array_map( static fn( $id ) => get_post_meta( $id, '_order', true ), $GLOBALS['xfo_fixture']['report']['form'] );

$tests = array();

$tests['without_an_override_every_page_renders_the_configured_order'] = static function (): void {
	$f = $GLOBALS['xfo_fixture'];
	foreach ( array( 'busy', 'quiet' ) as $category ) {
		$state = xfo_render( $f['pages']['shop'], array( $f['param'] => 'xft143-' . $category ) )['states'][0];
		xfacets_same( array( 'configured', xfo_configured( $f ) ), array( $state['facet_order_source'], $state['facet_order'] ), $category . ' must render the configured order.' );
	}
	$GLOBALS['xfo_baseline'] = array( 'busy' => xfo_listings( $f, 'busy' ), 'quiet' => xfo_listings( $f, 'quiet' ) );
	xfacets_same( 3, $GLOBALS['xfo_baseline']['busy']['wp-query']['page']['count'], 'The busy category lists its three synthetic products.' );
	xfacets_same( 2, $GLOBALS['xfo_baseline']['busy']['wp-query']['refine']['count'], 'Acme narrows the busy category to two.' );
};

$tests['apply_through_the_real_handler_changes_only_that_category'] = static function (): void {
	$f        = $GLOBALS['xfo_fixture'];
	$form     = $f['report']['form'];
	$response = xfo_ajax( XFacets_Admin_Facet_Order::ACTION_APPLY, xfo_scope( $f, 'busy' ) + array( 'version' => '0', 'order' => '1,2,3' ) );
	xfacets_same( array( true, 'manual' ), array( $response['success'] ?? null, $response['data']['order']['source'] ?? null ), 'Apply failed: ' . wp_json_encode( $response ) );
	$expected = array( $form['search'], $form['brand'], $form['price'], $form['form'], $form['cat'] );
	$busy     = xfo_render( $f['pages']['shop'], array( $f['param'] => 'xft143-busy' ) )['states'][0];
	$quiet    = xfo_render( $f['pages']['shop'], array( $f['param'] => 'xft143-quiet' ) )['states'][0];
	xfacets_same( array( 'manual', $expected ), array( $busy['facet_order_source'], $busy['facet_order'] ), 'Busy renders the applied suggestion.' );
	xfacets_same( array( 'configured', xfo_configured( $f ) ), array( $quiet['facet_order_source'], $quiet['facet_order'] ), 'Quiet shares the form and keeps the configured order.' );
	xfacets_same( $GLOBALS['xfo_orders'], array_map( static fn( $id ) => get_post_meta( $id, '_order', true ), $form ), 'The shared form was rewritten.' );
	xfacets_same( array( array( $f['report']['terms']['busy'], $form['id'], $f['report']['lang'] ) ), $GLOBALS['xfo_changes'], 'The change action names the term, form and language.' );
	$report = XFacets_Admin_Facet_Usage::build_report( xfo_scope( $f, 'busy' ) );
	xfacets_same( array( $expected[0], $expected[1], $expected[2], $expected[3] ), $report['report']['current_order'], 'The report shows the applied order at once.' );
};

$tests['products_counts_and_selections_are_unchanged_on_managed_elasticsearch_and_wordpress'] = static function (): void {
	$f = $GLOBALS['xfo_fixture'];
	$with = array( 'busy' => xfo_listings( $f, 'busy' ), 'quiet' => xfo_listings( $f, 'quiet' ) );
	xfacets_same( $GLOBALS['xfo_baseline'], $with, 'An override changed products, counts or selections.' );
	xfacets_same( $with['busy']['wp-query']['page']['ids'], $with['busy']['elastic-search']['page']['ids'], 'Managed Elasticsearch and WordPress list different products.' );
	xfacets_same( $with['busy']['wp-query']['refine']['ids'], $with['busy']['elastic-search']['refine']['ids'], 'Managed Elasticsearch and WordPress refine to different products.' );
	xfacets_same( array( 'xft143-cat', 'xft143-search', 'xft143-price', 'xft143-brand', 'xft143-form' ), $with['busy']['wp-query']['refine']['keys'], 'A refinement response must keep the form order: it never reorders.' );
};

$tests['pin_unpin_and_restore_through_the_real_handlers'] = static function (): void {
	$f    = $GLOBALS['xfo_fixture'];
	$form = $f['report']['form'];
	$pin  = xfo_ajax( XFacets_Admin_Facet_Order::ACTION_PIN, xfo_scope( $f, 'busy' ) + array( 'version' => (string) xfo_version( $f, 'busy' ), 'facet_id' => (string) $form['form'], 'position' => '1' ) );
	xfacets_same( array( true, $form['form'] ), array( $pin['success'] ?? null, $pin['data']['order']['order'][0] ?? null ), 'The pin did not take position 1.' );
	xfacets_same( $form['form'], xfo_render( $f['pages']['shop'], array( $f['param'] => 'xft143-busy' ) )['states'][0]['facet_order'][0], 'The storefront ignores the pin.' );
	$stale = xfo_ajax( XFacets_Admin_Facet_Order::ACTION_UNPIN, xfo_scope( $f, 'busy' ) + array( 'version' => '1', 'facet_id' => (string) $form['form'] ) );
	xfacets_same( array( false, 'xfacets_facet_order_conflict' ), array( $stale['success'] ?? null, $stale['data']['code'] ?? null ), 'A stale version must conflict.' );
	$unpin = xfo_ajax( XFacets_Admin_Facet_Order::ACTION_UNPIN, xfo_scope( $f, 'busy' ) + array( 'version' => (string) xfo_version( $f, 'busy' ), 'facet_id' => (string) $form['form'] ) );
	xfacets_same( array( true, array() ), array( $unpin['success'] ?? null, $unpin['data']['order']['pins'] ?? null ), 'Unpin failed.' );
	$restore = xfo_ajax( XFacets_Admin_Facet_Order::ACTION_RESTORE, xfo_scope( $f, 'busy' ) + array( 'version' => (string) xfo_version( $f, 'busy' ) ) );
	xfacets_same( array( true, 'configured', 'configured' ), array( $restore['success'] ?? null, $restore['data']['order']['mode'] ?? null, $restore['data']['order']['source'] ?? null ), 'Restore failed.' );
	xfacets_same( xfo_configured( $f ), xfo_render( $f['pages']['shop'], array( $f['param'] => 'xft143-busy' ) )['states'][0]['facet_order'], 'Restore did not return the storefront to configured.' );
	$list = xfo_ajax( XFacets_Admin_Facet_Order::ACTION_LIST, array( 'page' => '1' ) );
	// Other scenarios keep their own overrides on their own forms; this form has exactly one.
	$mine = array_values( array_filter( $list['data']['items'] ?? array(), static fn( $i ) => (int) $i['form_id'] === (int) $form['id'] ) );
	xfacets_same( array( array( $f['report']['terms']['busy'], 'configured' ) ), array_map( static fn( $i ) => array( $i['category_id'], $i['mode'] ), $mine ), 'The override list is wrong.' );
	$denied = xfo_ajax( XFacets_Admin_Facet_Order::ACTION_RESTORE, xfo_scope( $f, 'busy' ) + array( 'version' => '9', '_xfacets_nonce' => 'forged' ) );
	xfacets_same( false, $denied['success'] ?? null, 'A forged nonce was accepted.' );
};

$tests['unscoped_contexts_and_bad_data_fall_back_to_configured'] = static function (): void {
	$f = $GLOBALS['xfo_fixture'];
	xfo_ajax( XFacets_Admin_Facet_Order::ACTION_APPLY, xfo_scope( $f, 'busy' ) + array( 'version' => (string) xfo_version( $f, 'busy' ) ) );
	$cases = array(
		'no category'   => array( $f['pages']['shop'], array() ),
		'two categories' => array( $f['pages']['shop'], array( $f['param'] => 'xft143-busy,xft143-quiet' ) ),
		'search mode'   => array( $f['pages']['shop'], array( $f['param'] => 'xft143-busy', 'xfacets_q' => 'synthetic' ) ),
		'unknown slug'  => array( $f['pages']['shop'], array( $f['param'] => 'xft143-missing' ) ),
	);
	foreach ( $cases as $label => list( $page, $query ) ) {
		$state = xfo_render( $page, $query )['states'][0];
		xfacets_same( 'configured', $state['facet_order_source'], $label . ' must render the configured order.' );
	}
	xfacets_same( 'manual', xfo_render( $f['pages']['shop'], array( $f['param'] => 'xft143-busy' ) )['states'][0]['facet_order_source'], 'The busy override is back.' );
	// One set of Filters (XFT-146): a page that also names another form renders the Filters once,
	// with the category's own order; the other placement renders nothing for a visitor.
	// Only filter-form mounts carry `facets`; the applied-filters mount carries just `form_id`.
	$two = array_filter( xfo_render( $f['pages']['two'], array( $f['param'] => 'xft143-busy' ) )['states'], static fn( $s ) => isset( $s['facets'] ) );
	xfacets_same( array( array( (int) $f['report']['form']['id'], 'manual' ) ), array_values( array_map( static fn( $s ) => array( (int) $s['form_id'], $s['facet_order_source'] ), $two ) ), 'A page naming another form did not render only the Filters with their category order.' );
	$term = $f['report']['terms']['busy'];
	$good = get_term_meta( $term, XFacets_Facet_Order_Store::META_KEY, true );
	update_term_meta( $term, XFacets_Facet_Order_Store::META_KEY, array( (string) $f['report']['form']['id'] => array( 'mode' => 'manual', 'order' => 'broken' ) ) );
	try {
		xfacets_same( 'configured', xfo_render( $f['pages']['shop'], array( $f['param'] => 'xft143-busy' ) )['states'][0]['facet_order_source'], 'A corrupt entry must render configured, not fail.' );
	} finally {
		update_term_meta( $term, XFacets_Facet_Order_Store::META_KEY, $good );
	}
	xfacets_same( 'manual', xfo_render( $f['pages']['shop'], array( $f['param'] => 'xft143-busy' ) )['states'][0]['facet_order_source'], 'The busy override stays applied for the browser run.' );
};

// XFT-213 AC11: the probe gives the term to the pin only, never to a contextual-children facet
// linked to it. Temporary child term and facet, removed afterwards so the run stays repeatable.
$tests['xft213_probe_tells_the_pin_from_a_linked_contextual_facet'] = static function (): void {
	$f       = $GLOBALS['xfo_fixture'];
	$scope   = xfo_scope( $f, 'busy' );
	$context = array( 'lang' => $scope['lang'], 'form_id' => (int) $scope['form_id'], 'category_id' => (int) $scope['category_id'] );
	$form_id = (int) $f['report']['form']['id'];
	// A contextual facet links only to a hidden source (XFT-213 D1); the fixture pin is search-only.
	$pin       = (int) $f['report']['form']['cat'];
	$pin_shown = get_post_meta( $pin, '_show_when', true );
	update_post_meta( $pin, '_show_when', 'hidden' );
	XFacets_Facet_Order_Visibility::reset();
	$baseline = XFacets_Facet_Order_Visibility::hidden( $context, XFacets_Facet_Order_Manager::scope_rows( $context ) );
	xfacets_false( is_wp_error( $baseline ), 'The baseline probe failed.' );

	$product = get_posts( array( 'post_type' => 'product', 'fields' => 'ids', 'numberposts' => 1, 'tax_query' => array( array( 'taxonomy' => 'product_cat', 'terms' => $context['category_id'] ) ) ) )[0] ?? 0; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- synthetic fixture.
	xfacets_true( $product > 0, 'No busy product to put under the child term.' );
	$child = wp_insert_term( 'XFT-213 probe child', 'product_cat', array( 'slug' => 'xft213-probe-child', 'parent' => $context['category_id'] ) );
	xfacets_false( is_wp_error( $child ), 'The child term could not be created.' );
	$child = (int) $child['term_id'];
	$facet = wp_insert_post( array( 'post_type' => 'xfacets_facet', 'post_status' => 'publish', 'post_title' => 'XFT-213 subcategories', 'post_name' => 'xft213-subcat' ), true );
	xfacets_false( is_wp_error( $facet ), 'The contextual facet could not be created.' );
	foreach ( array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'taxonomy', '_source_value' => 'product_cat', '_show_when' => 'always', '_order' => '5', '_context_source_facet' => (string) $f['report']['form']['cat'], '_form_id' => $form_id ) as $key => $value ) {
		update_post_meta( (int) $facet, $key, $value );
	}
	try {
		wp_set_object_terms( $product, array( $child ), 'product_cat', true );
		$rows = XFacets_Facet_Order_Manager::scope_rows( $context );
		xfacets_false( is_wp_error( $rows ), 'The pin with a linked facet is unscopable: ' . ( is_wp_error( $rows ) ? $rows->get_error_code() : '' ) );
		xfacets_true( in_array( (int) $facet, XFacets_Facet_Order_Suggester::configured_ids( $rows ), true ), 'The contextual facet is not orderable.' );
		xfacets_false( in_array( (int) $facet, XFacets_Facet_Usage_Revision::available_facet_ids( $rows ), true ), 'The contextual facet is measured.' );

		XFacets_Facet_Order_Visibility::reset();
		$hidden = XFacets_Facet_Order_Visibility::hidden( $context, $rows );
		xfacets_false( is_wp_error( $hidden ), 'The probe failed with a linked facet.' );
		xfacets_same( $baseline, $hidden, 'The probe did not keep the pin, or hid the contextual facet that has a child with products.' );

		wp_remove_object_terms( $product, array( $child ), 'product_cat' );
		XFacets_Facet_Order_Visibility::reset();
		xfacets_same( array_merge( $baseline, array( (int) $facet ) ), XFacets_Facet_Order_Visibility::hidden( $context, $rows ), 'A contextual facet without children with products is not hidden, or the pin moved.' );
	} finally {
		update_post_meta( $pin, '_show_when', $pin_shown );
		wp_remove_object_terms( $product, array( $child ), 'product_cat' );
		wp_delete_post( (int) $facet, true );
		wp_delete_term( $child, 'product_cat' );
		XFacets_Facet_Order_Visibility::reset();
	}
};

xfacets_run( $tests, 'XFT-144 order' );

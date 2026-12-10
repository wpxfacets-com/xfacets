<?php
/**
 * Local Popular Facets in a real WordPress + MariaDB runtime (XFT-163/164/165/166). Run with
 * `runtime.sh popular` after `runtime.sh up`.
 *
 * Real here: WordPress, the schema migration, the three InnoDB tables, the public REST endpoint
 * with signed context tokens, the lifecycle and admin AJAX handlers with real nonces, the report
 * and CSV, retention, and overlapping database clients (worker processes). The site has no
 * managed assignment, license or agreement at any point: the feature is local on every plan, and
 * the run proves that it makes no HTTP request at all (network-boundary.php logs every one).
 *
 * All data is synthetic, with `xft143-` names so `order.php` and the browser scripts reuse the
 * fixture. The run ends with collection enabled and a busy category that has a suggestion.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Facet_Usage_Store' ) ) {
	fwrite( STDERR, "Run this through runtime.sh popular in the integration runtime.\n" );
	exit( 1 );
}

// WP-CLI is not an admin request; load and register the handlers as the admin bootstrap does.
require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-facet-usage.php';
require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-facet-order.php';
require_once dirname( __DIR__, 2 ) . '/lib/assertions.php';

const XFP_DAY = 86400;

final class XFP_Ajax_Response extends RuntimeException {
	public function __construct( public array $payload ) {
		parent::__construct( 'ajax response' );
	}
}

/** Call a registered admin AJAX handler as WordPress would, capturing its JSON response. */
function xfp_ajax( string $action, array $post = array() ): array {
	$_POST    = $post + array( 'action' => $action, '_xfacets_nonce' => wp_create_nonce( 'xfacets' ) );
	$_REQUEST = $_POST;
	$handler  = static function () {
		return static function () {
			throw new XFP_Ajax_Response( (array) json_decode( (string) ob_get_clean(), true ) );
		};
	};
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $handler );
	ob_start();
	try {
		do_action( 'wp_ajax_' . $action );
	} catch ( XFP_Ajax_Response $response ) {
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

function xfp_facet( int $form_id, string $slug, string $title, array $meta ): int {
	$id = wp_insert_post( array( 'post_type' => 'xfacets_facet', 'post_status' => 'publish', 'post_title' => $title, 'post_name' => $slug ), true );
	xfacets_false( is_wp_error( $id ), 'A facet fixture could not be created.' );
	foreach ( $meta + array( '_form_id' => $form_id ) as $key => $value ) {
		update_post_meta( (int) $id, $key, $value );
	}

	return (int) $id;
}

/** Synthetic categories and one form; idempotent per runtime through an option. */
function xfp_fixture(): array {
	$existing = get_option( 'xft143_int_fixture' );
	if ( is_array( $existing ) ) {
		return $existing;
	}
	$terms = array();
	foreach ( array( 'busy' => 'Synthetic vitamins & supplements', 'quiet' => 'Synthetic magnesium', 'empty' => 'Synthetic empty category' ) as $key => $name ) {
		$term          = wp_insert_term( $name, 'product_cat', array( 'slug' => 'xft143-' . $key ) );
		$terms[ $key ] = (int) $term['term_id'];
	}
	$form   = (int) wp_insert_post( array( 'post_type' => 'xfacets_filter_form', 'post_status' => 'publish', 'post_title' => 'Synthetic supplement filters' ), true );
	$facets = array(
		'cat'    => xfp_facet( $form, 'xft143-cat', 'Category', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'taxonomy', '_source_value' => 'product_cat', '_show_when' => 'search_only', '_order' => '0' ) ),
		'search' => xfp_facet( $form, 'xft143-search', 'Search', array( '_type' => 'search', '_display_type' => 'search', '_source' => 'search_fields', '_source_value' => '', '_show_when' => 'always', '_order' => '1' ) ),
		'price'  => xfp_facet( $form, 'xft143-price', 'Price', array( '_type' => 'range', '_display_type' => 'slider', '_source' => 'woocommerce', '_source_value' => '_price', '_show_when' => 'always', '_order' => '2' ) ),
		'brand'  => xfp_facet( $form, 'xft143-brand', 'Brand', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'taxonomy', '_source_value' => 'product_brand', '_show_when' => 'always', '_order' => '3' ) ),
		'form'   => xfp_facet( $form, 'xft143-form', '=Supplement form', array( '_type' => 'refinement_list', '_display_type' => 'checkbox', '_source' => 'product_attribute', '_source_value' => 'pa_form', '_show_when' => 'always', '_order' => '4' ) ),
	);
	$fixture = array( 'lang' => xfacets_get_default_catalog_language(), 'terms' => $terms, 'form' => array( 'id' => $form ) + $facets );
	update_option( 'xft143_int_fixture', $fixture, false );

	return $fixture;
}

/**
 * Five synthetic products in the busy and quiet categories, each with a brand, a supplement
 * form and a price, so every facet of the synthetic form has values there. `order.php` reuses
 * them. Idempotent through the first SKU.
 */
function xfp_catalogue( array $fixture ): void {
	if ( ! taxonomy_exists( 'pa_form' ) ) {
		if ( ! wc_attribute_taxonomy_id_by_name( 'pa_form' ) ) {
			wc_create_attribute( array( 'name' => 'Supplement form', 'slug' => 'form', 'type' => 'select', 'order_by' => 'menu_order', 'has_archives' => false ) );
			delete_transient( 'wc_attribute_taxonomies' );
			WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		}
		register_taxonomy( 'pa_form', array( 'product' ), array( 'hierarchical' => false, 'label' => 'Supplement form', 'public' => true ) );
	}
	if ( wc_get_product_id_by_sku( 'xft144-1' ) ) {
		return;
	}
	$brands = array();
	foreach ( array( 'xft144-acme' => 'Acme', 'xft144-zeta' => 'Zeta' ) as $slug => $name ) {
		$term            = wp_insert_term( $name, 'product_brand', array( 'slug' => $slug ) );
		$brands[ $slug ] = (int) $term['term_id'];
	}
	$forms = array();
	foreach ( array( 'xft144-capsule' => 'Capsule', 'xft144-powder' => 'Powder' ) as $slug => $name ) {
		$term           = wp_insert_term( $name, 'pa_form', array( 'slug' => $slug ) );
		$forms[ $slug ] = (int) $term['term_id'];
	}
	$catalogue = array( array( 'busy', 'xft144-acme', 10, 'xft144-capsule' ), array( 'busy', 'xft144-acme', 20, 'xft144-powder' ), array( 'busy', 'xft144-zeta', 30, 'xft144-capsule' ), array( 'quiet', 'xft144-acme', 40, 'xft144-capsule' ), array( 'quiet', 'xft144-zeta', 50, 'xft144-powder' ) );
	foreach ( $catalogue as $number => list( $category, $brand, $price, $form ) ) {
		$attribute = new WC_Product_Attribute();
		$attribute->set_id( wc_attribute_taxonomy_id_by_name( 'pa_form' ) );
		$attribute->set_name( 'pa_form' );
		$attribute->set_options( array( $forms[ $form ] ) );
		$attribute->set_visible( true );
		$product = new WC_Product_Simple();
		$product->set_name( 'Synthetic XFT-144 product ' . ( $number + 1 ) );
		$product->set_sku( 'xft144-' . ( $number + 1 ) );
		$product->set_regular_price( (string) $price );
		$product->set_status( 'publish' );
		$product->set_category_ids( array( $fixture['terms'][ $category ] ) );
		$product->set_attributes( array( $attribute ) );
		$id = $product->save();
		wp_set_object_terms( $id, array( $brands[ $brand ] ), 'product_brand' );
	}
}

/** The signed context of a fixture category, as an eligible page would hand it to the browser. */
function xfp_context( array $fixture, string $category, ?string $lang = null ): array {
	return array(
		'lang'        => $lang ?? $fixture['lang'],
		'form_id'     => $fixture['form']['id'],
		'category_id' => $fixture['terms'][ $category ],
		'revision'    => XFacets_Facet_Usage_Context::current_revision( $fixture['form']['id'] ),
	);
}

function xfp_token( array $context ): string {
	return XFacets_Facet_Usage_Context::issue( $context, time(), XFacets_Facet_Usage_Context::secret() );
}

function xfp_key( string $label ): string {
	return substr( hash( 'sha256', 'xft-popular|' . $label ), 0, 32 );
}

/** POST a batch to the real public REST route. */
function xfp_post( array $events ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', '/xfacets/v1/facet-usage/events' );
	$request->set_body( (string) wp_json_encode( array( 'events' => $events ) ) );

	return rest_ensure_response( rest_do_request( $request ) );
}

/** Store events of `$visits` sessions, the first `$uses[facet]` of which use that facet. */
function xfp_seed( array $context, string $label, int $visits, array $uses, ?int $now = null ): void {
	$available = XFacets_Facet_Usage_Context::available_facets_for( $context );
	$events    = array();
	for ( $i = 0; $i < $visits; $i++ ) {
		$shared   = array( 'key' => xfp_key( $label . '|' . $i ) ) + $context + array( 'available_facet_ids' => $available );
		$events[] = array( 'type' => 'visit' ) + $shared;
		foreach ( $uses as $facet_id => $count ) {
			if ( $i < $count ) {
				$events[] = array( 'type' => 'use' ) + $shared + array( 'facet_id' => $facet_id );
			}
		}
	}
	foreach ( array_chunk( $events, 20 ) as $batch ) {
		$result = ( new XFacets_Facet_Usage_Store() )->record( $batch, $now ?? time(), XFacets_Facet_Usage_Context::secret() );
		xfacets_false( is_wp_error( $result ), 'A synthetic batch was not stored.' );
	}
}

/** Counter of one (day, context, facet); facet 0 is the eligible-session row. */
function xfp_count( array $context, int $facet_id, ?string $day = null ): int {
	global $wpdb;
	$daily = XFacets_Facet_Usage_Store::daily_table();
	$where = null === $day ? '' : $wpdb->prepare( ' AND day = %s', $day );

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(count), 0) FROM {$daily} WHERE lang = %s AND form_id = %d AND category_id = %d AND revision = %s AND facet_id = %d", $context['lang'], $context['form_id'], $context['category_id'], $context['revision'], $facet_id ) . $where ); // phpcs:ignore
}

function xfp_http_calls(): int {
	return count( array_filter( explode( "\n", (string) file_get_contents( XFT_INT_STATE_DIR . '/http.jsonl' ) ) ) );
}

/** Start a worker process; returns its handle and pipes. */
function xfp_worker( array $job ) {
	$command = array( 'wp', '--path=' . ABSPATH, 'eval-file', __DIR__ . '/popular-worker.php' );
	$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, null, array( 'XFT_POPULAR_JOB' => (string) wp_json_encode( $job ) ) + getenv() );
	xfacets_true( is_resource( $process ), 'A worker process could not be started.' );

	return array( $process, $pipes );
}

function xfp_join( array $worker ): string {
	list( $process, $pipes ) = $worker;
	$output                  = (string) stream_get_contents( $pipes[1] );
	$errors                  = (string) stream_get_contents( $pipes[2] );
	xfacets_same( 0, proc_close( $process ), 'A worker failed: ' . $errors );

	return trim( $output );
}

// ---------------------------------------------------------------------------------------------
// Clean start: this feature's option and tables only, and no managed connection of any kind.
// ---------------------------------------------------------------------------------------------

global $wpdb;
wp_set_current_user( (int) get_user_by( 'login', 'xft141-admin' )->ID );
delete_option( XFacets_Facet_Usage_State::OPTION_NAME );
delete_option( \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME );
XFacets_Facet_Usage_Store::drop();
// A real storefront visitor: WP-CLI has no user agent and is not behind a consent tool.
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0';
$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
// The scenario sends far more than one visitor's 30 requests a minute.
add_filter( 'xfacets_facet_usage_events_rate_limit', static fn( array $policy ): array => array( 'limit' => $GLOBALS['xfp_rate_limit'] ?? 100000 ) + $policy );

$GLOBALS['xfp_fixture'] = xfp_fixture();
xfp_catalogue( $GLOBALS['xfp_fixture'] );
// REST events resolve only the default form (XFT-146), so the synthetic form is the default.
update_option( 'xfacets_default_filter_form_id', $GLOBALS['xfp_fixture']['form']['id'] );
update_option( 'xfacets_initial_form_setup', true );
// A repeated run starts like a first one: no category order and no license left by `order.php`.
foreach ( $GLOBALS['xfp_fixture']['terms'] as $xfp_term ) {
	delete_term_meta( $xfp_term, XFacets_Facet_Order_Store::META_KEY );
}
$xfp_settings = (array) get_option( 'xfacets_settings', array() );
unset( $xfp_settings['auth'] );
update_option( 'xfacets_settings', $xfp_settings );
$GLOBALS['xfp_http'] = xfp_http_calls();
$marks_table         = XFacets_Facet_Usage_Store::marks_table();
$daily_table         = XFacets_Facet_Usage_Store::daily_table();
$revisions_table     = XFacets_Facet_Usage_Store::revisions_table();

$tests = array();

$tests['the_migration_is_additive_idempotent_and_transactional'] = static function () use ( $wpdb, $marks_table, $daily_table, $revisions_table ): void {
	xfacets_same( false, XFacets_Facet_Usage_Store::ready(), 'The store is ready without tables.' );
	xfacets_same( true, XFacets_Install::upgrade_to_4(), 'The migration failed.' );
	xfacets_same( true, XFacets_Install::upgrade_to_4(), 'A repeated migration failed.' );
	$engines = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME', $wpdb->esc_like( $wpdb->prefix . 'xfacets_facet_usage_' ) . '%' ), ARRAY_A );
	xfacets_same( array( $daily_table => 'InnoDB', $marks_table => 'InnoDB', $revisions_table => 'InnoDB' ), array_column( $engines, 'engine', 'name' ), 'The migration did not create exactly three InnoDB tables.' );
	xfacets_same( true, XFacets_Facet_Usage_Store::ready(), 'The store is not ready after the migration.' );
	xfacets_same( false, ( new XFacets_Facet_Usage_State() )->is_enabled(), 'The migration turned collection on.' );
	xfacets_same( false, get_option( XFacets_Facet_Usage_State::OPTION_NAME, false ), 'The migration wrote the activation option.' );

	// A table on a non-transactional engine keeps the store closed until install() repairs it.
	$wpdb->query( "ALTER TABLE {$marks_table} ENGINE=MyISAM" ); // phpcs:ignore
	$fresh = new ReflectionProperty( 'XFacets_Facet_Usage_Store', 'ready' );
	$fresh->setAccessible( true );
	$fresh->setValue( null, null );
	xfacets_same( false, XFacets_Facet_Usage_Store::ready(), 'A MyISAM ledger was accepted.' );
	xfacets_same( true, XFacets_Facet_Usage_Store::install(), 'install() did not repair the engine.' );
	xfacets_same( 'InnoDB', $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $marks_table ) ), 'The ledger is still not InnoDB.' );
};

$tests['off_by_default_the_endpoint_refuses_and_stores_nothing'] = static function () use ( $wpdb, $marks_table, $daily_table ): void {
	$f        = $GLOBALS['xfp_fixture'];
	$response = xfp_post( array( array( 'type' => 'visit', 'key' => xfp_key( 'off' ), 'token' => xfp_token( xfp_context( $f, 'busy' ) ) ) ) );
	xfacets_same( array( 403, array( 'code' => 'facet_usage_unavailable' ) ), array( $response->get_status(), $response->get_data() ), 'A site that never enabled collection accepted events.' );
	xfacets_same( array( 0, 0 ), array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$marks_table}" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$daily_table}" ) ), 'A disabled site stored something.' ); // phpcs:ignore
	xfacets_same( array( 'state' => 'disabled' ), xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, array( 'range' => '7', 'lang' => $f['lang'], 'form_id' => (string) $f['form']['id'], 'category_id' => (string) $f['terms']['busy'] ) )['data'], 'A disabled site returned a report.' );
};

$tests['the_checkbox_enables_collection_for_this_site_address_only'] = static function () use ( $wpdb, $daily_table ): void {
	$refused = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_ENABLE, array( 'confirmation' => '1' ) );
	xfacets_same( array( false, 'xfacets_facet_usage_disclosure_required' ), array( $refused['success'], $refused['data']['code'] ), 'A bare checkbox enabled collection without the notice confirmation.' );
	xfacets_same( false, XFacets_Facet_Usage_Context::collection_open(), 'Collection opened without confirmation.' );

	$enabled = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_ENABLE, array( 'confirmation' => XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION ) );
	xfacets_same( array( true, true, true, false ), array( $enabled['success'], $enabled['data']['state']['enabled'], $enabled['data']['state']['readable'], $enabled['data']['state']['foreign_origin'] ), 'Enable failed.' );
	xfacets_same( true, XFacets_Facet_Usage_Context::collection_open(), 'Collection is not open after enabling.' );
	xfacets_same( array( '[]', '[partial]' ), $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT('[', revision, ']') FROM {$daily_table} WHERE day = %s AND lang = '' ORDER BY revision", gmdate( 'Y-m-d' ) ) ), 'The activation day is not recorded as active and partial.' ); // phpcs:ignore
	xfacets_true( false !== as_next_scheduled_action( XFacets_Facet_Usage_Lifecycle::CLEANUP_HOOK, array(), XFacets_Facet_Usage_Lifecycle::ACTION_GROUP ), 'The daily cleanup is not scheduled.' );

	// The same database on another address (a staging copy) does not inherit the activation.
	$home = get_option( 'home' );
	update_option( 'home', 'http://copy.xft141.localhost' );
	xfacets_same( false, XFacets_Facet_Usage_Context::collection_open(), 'A copied database collects on another address.' );
	xfacets_same( true, XFacets_Admin_Facet_Usage::get_bootstrap_state()['foreign_origin'], 'The copy is not flagged.' );
	update_option( 'home', $home );
	xfacets_same( true, XFacets_Facet_Usage_Context::collection_open(), 'The original address stopped collecting.' );
};

$tests['an_accepted_event_is_stored_once_and_retries_change_nothing'] = static function () use ( $wpdb, $marks_table, $daily_table, $revisions_table ): void {
	$f       = $GLOBALS['xfp_fixture'];
	$context = xfp_context( $f, 'quiet' );
	$token   = xfp_token( $context );
	$key     = xfp_key( 'once' );
	$batch   = array(
		array( 'type' => 'visit', 'key' => $key, 'token' => $token ),
		array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => $f['form']['brand'] ),
		array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => $f['form']['search'] ), // Search never counts as use
		array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => $f['form']['cat'] ),    // nor the hidden category facet
	);
	$first = xfp_post( $batch );
	xfacets_same( array( 202, array( 'accepted' => 2 ) ), array( $first->get_status(), $first->get_data() ), 'A valid batch was not accepted.' );
	// Stored when the answer was produced: nothing is deferred to after the response.
	xfacets_same( array( 1, 1 ), array( xfp_count( $context, 0 ), xfp_count( $context, $f['form']['brand'] ) ), 'The acknowledged batch is not in the database.' );
	xfacets_same( 0, xfp_count( $context, $f['form']['search'] ) + xfp_count( $context, $f['form']['cat'] ), 'A non-rankable facet was counted.' );

	for ( $retry = 0; $retry < 3; $retry++ ) {
		xfacets_same( 202, xfp_post( $batch )->get_status(), 'A retry was refused.' );
	}
	xfacets_same( array( 1, 1 ), array( xfp_count( $context, 0 ), xfp_count( $context, $f['form']['brand'] ) ), 'A retried batch was counted again.' );

	// Only keyed hashes are stored: the session value is in no column of any table.
	xfacets_same( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$marks_table} WHERE HEX(mark) = %s OR mark = %s", strtoupper( $key ), $key ) ), 'The session value was stored as a mark.' ); // phpcs:ignore
	xfacets_same( array( 'mark', 'day' ), $wpdb->get_col( "SHOW COLUMNS FROM {$marks_table}" ), 'The ledger has an unexpected column.' ); // phpcs:ignore
	xfacets_same( array( 'day', 'lang', 'form_id', 'category_id', 'revision', 'facet_id', 'count' ), $wpdb->get_col( "SHOW COLUMNS FROM {$daily_table}" ), 'The aggregate has an unexpected column.' ); // phpcs:ignore
	xfacets_same( array( 'form_id', 'revision', 'facet_ids', 'first_day' ), $wpdb->get_col( "SHOW COLUMNS FROM {$revisions_table}" ), 'The revisions table has an unexpected column.' ); // phpcs:ignore

	// Forged, stale and foreign tokens store nothing.
	$stale  = XFacets_Facet_Usage_Context::issue( array( 'revision' => 'ffffffffffffffff' ) + $context, time(), XFacets_Facet_Usage_Context::secret() );
	$forged = XFacets_Facet_Usage_Context::issue( $context, time(), 'another-site-secret' );
	$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$marks_table}" ); // phpcs:ignore
	foreach ( array( $stale, $forged ) as $bad ) {
		xfacets_same( array( 'accepted' => 0 ), xfp_post( array( array( 'type' => 'visit', 'key' => xfp_key( 'bad' ), 'token' => $bad ) ) )->get_data(), 'An invalid token was accepted.' );
	}
	xfacets_same( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$marks_table}" ), 'An invalid token left a mark.' ); // phpcs:ignore
};

$tests['category_form_revision_and_language_are_isolated'] = static function (): void {
	$f     = $GLOBALS['xfp_fixture'];
	$key   = xfp_key( 'isolation' );
	$brand = $f['form']['brand'];
	$quiet = xfp_context( $f, 'quiet' );
	$empty = xfp_context( $f, 'empty' );
	$other = xfp_context( $f, 'empty', 'de' === $f['lang'] ? 'en' : 'de' );
	$base  = array( xfp_count( $quiet, 0 ), xfp_count( $quiet, $brand ) );

	// One session visits the same category in two languages and uses a facet in one of them.
	foreach ( array( $empty, $other ) as $context ) {
		xfacets_same( 202, xfp_post( array( array( 'type' => 'visit', 'key' => $key, 'token' => xfp_token( $context ) ) ) )->get_status(), 'A visit was refused.' );
	}
	xfp_post( array( array( 'type' => 'use', 'key' => $key, 'token' => xfp_token( $other ), 'facet_id' => $brand ) ) );
	xfacets_same( array( 1, 0 ), array( xfp_count( $empty, 0 ), xfp_count( $empty, $brand ) ), 'The default-language context took the other language\'s use.' );
	xfacets_same( array( 1, 1 ), array( xfp_count( $other, 0 ), xfp_count( $other, $brand ) ), 'The other language is not counted on its own.' );
	xfacets_same( $base, array( xfp_count( $quiet, 0 ), xfp_count( $quiet, $brand ) ), 'Another category changed.' );

	// Another form of the same category is another context (stored directly: REST refinements
	// resolve only the default form until XFT-146).
	$second = array( 'form_id' => $f['form']['id'] + 100000 ) + $empty;
	( new XFacets_Facet_Usage_Store() )->record( array( array( 'type' => 'visit', 'key' => $key, 'available_facet_ids' => array( $brand ) ) + $second ), time(), XFacets_Facet_Usage_Context::secret() );
	xfacets_same( array( 1, 1 ), array( xfp_count( $second, 0 ), xfp_count( $empty, 0 ) ), 'Two forms share a counter.' );

	// A changed form is a new revision with its own denominator.
	$moved = array( 'revision' => 'aaaaaaaaaaaaaaaa' ) + $empty;
	( new XFacets_Facet_Usage_Store() )->record( array( array( 'type' => 'visit', 'key' => $key, 'available_facet_ids' => array( $brand ) ) + $moved ), time(), XFacets_Facet_Usage_Context::secret() );
	$report = ( new XFacets_Facet_Usage_Store() )->facets( 7, $empty['lang'], $empty['form_id'], $empty['category_id'], array( $brand, $f['form']['price'] ), time() );
	xfacets_same( array( 2, 2 ), array( $report['eligible_sessions'], $report['revisions'] ), 'Revisions of one context are not reported together.' );
	xfacets_same( array( 2, 1 ), array_column( $report['rows'], 'eligible_sessions' ), 'A facet was measured over sessions of a revision that did not offer it.' );
};

$tests['pages_without_a_fixed_category_count_under_no_cat_per_language'] = static function () use ( $wpdb ): void {
	$f     = $GLOBALS['xfp_fixture'];
	$brand = $f['form']['brand'];
	$forms = $f['form']['form'];
	$en    = array_replace( xfp_context( $f, 'busy' ), array( 'category_id' => 0 ) );
	$de    = array_replace( $en, array( 'lang' => 'de' === $f['lang'] ? 'en' : 'de' ) );
	// The pinned category of this test is the one the earlier tests count relatively.
	$busy  = xfp_context( $f, 'empty' );
	$base  = array( xfp_count( $busy, 0 ), xfp_count( $busy, $brand ) );
	$key   = xfp_key( 'no-cat' );

	// One session on the global store page uses two Brand values and a Supplement form value:
	// the browser reports each facet once, and a retry of everything changes nothing.
	$batch = array(
		array( 'type' => 'visit', 'key' => $key, 'token' => xfp_token( $en ) ),
		array( 'type' => 'use', 'key' => $key, 'token' => xfp_token( $en ), 'facet_id' => $brand ),
		array( 'type' => 'use', 'key' => $key, 'token' => xfp_token( $en ), 'facet_id' => $brand ),
		array( 'type' => 'use', 'key' => $key, 'token' => xfp_token( $en ), 'facet_id' => $forms ),
	);
	xfacets_same( array( 202, array( 'accepted' => 4 ) ), array( ( $first = xfp_post( $batch ) )->get_status(), $first->get_data() ), 'No cat events were refused.' );
	xfp_post( $batch );
	xfacets_same( array( 1, 1, 1 ), array( xfp_count( $en, 0 ), xfp_count( $en, $brand ), xfp_count( $en, $forms ) ), 'No cat is not one session with each facet used once.' );
	// The same session in the other language, and on a pinned category, are other contexts.
	xfp_post( array( array( 'type' => 'visit', 'key' => $key, 'token' => xfp_token( $de ) ) ) );
	xfp_post( array( array( 'type' => 'visit', 'key' => $key, 'token' => xfp_token( $busy ) ), array( 'type' => 'use', 'key' => $key, 'token' => xfp_token( $busy ), 'facet_id' => $brand ) ) );
	xfacets_same( array( 1, 0 ), array( xfp_count( $de, 0 ), xfp_count( $de, $brand ) ), 'The other language shares the No cat counters.' );
	xfacets_same( array( $base[0] + 1, $base[1] + 1 ), array( xfp_count( $busy, 0 ), xfp_count( $busy, $brand ) ), 'The pinned category did not count on its own.' );
	xfacets_same( array( 1, 1, 1 ), array( xfp_count( $en, 0 ), xfp_count( $en, $brand ), xfp_count( $en, $forms ) ), 'A pinned category visit was charged to No cat.' );
	xfacets_same( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE name = 'No cat' OR slug = 'no-cat'" ), 'A category term was created for No cat.' ); // phpcs:ignore

	// A browser cannot claim No cat: only this site's signature makes a category-0 token.
	$forged = str_replace( '|' . $busy['category_id'] . '|', '|0|', xfp_token( $busy ) );
	xfacets_same( array( 'accepted' => 0 ), xfp_post( array( array( 'type' => 'visit', 'key' => xfp_key( 'no-cat-forged' ), 'token' => $forged ) ) )->get_data(), 'A rewritten token was counted as No cat.' );
	xfacets_same( 1, xfp_count( $en, 0 ), 'A forged No cat visit was stored.' );

	// The real report, context list and CSV name it plainly. One session is far below the
	// threshold: no order is suggested for the default order, as for a category.
	$input    = array( 'range' => '7', 'lang' => $en['lang'], 'form_id' => (string) $en['form_id'], 'category_id' => '0' );
	$report   = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, $input )['data'];
	xfacets_same( array( 'ready', 'No cat', 'insufficient', 1, null, true, false ), array( $report['state'], $report['context']['category'], $report['report']['state'], $report['report']['eligible_sessions'], $report['report']['suggested_order'], $report['order']['no_category'], $report['order']['editable'] ), 'The No cat report is wrong.' );
	$contexts = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_CONTEXTS, array( 'range' => '7', 'page' => '1', 'page_size' => '50' ) )['data']['contexts']['items'];
	$labels   = array_map( static fn( $i ) => $i['category'] . ' · ' . $i['lang'], array_values( array_filter( $contexts, static fn( $i ) => 0 === $i['category_id'] ) ) );
	sort( $labels );
	xfacets_same( array( 'No cat · ' . min( $en['lang'], $de['lang'] ), 'No cat · ' . max( $en['lang'], $de['lang'] ) ), $labels, 'The two No cat contexts are not listed per language.' );
	$_GET     = $input + array( '_xfacets_nonce' => wp_create_nonce( 'xfacets' ) );
	$rows     = XFacets_Facet_Order_Manager::form_rows( xfacets_get_filter_form( $en['form_id'] ) );
	$csv      = XFacets_Facet_Usage_Report::csv( XFacets_Admin_Facet_Usage::build_report( $_GET )['report'], XFacets_Admin_Facet_Usage::build_report( $_GET )['context'] );
	$_GET     = array();
	xfacets_contains( ',0,"No cat",7,', $csv, 'The CSV does not name No cat.' );
	xfacets_same( 0, preg_match( '/Deleted/', $csv ), 'The CSV calls No cat a deleted category.' );
	xfacets_same( 1, preg_match( '/,' . $brand . ',[^\n]*,1,1,100\.00,insufficient,[0-9]+,\n/', $csv ), 'The CSV line of Brand is wrong: its default-order position, and no suggested one.' );
	// Nothing to apply to the default order from one session, and nothing is written.
	$orders  = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_order' ORDER BY post_id", ARRAY_A );
	$refused = xfp_ajax( XFacets_Admin_Facet_Order::ACTION_DEFAULT, array( 'version' => $report['order']['default_version'] ) + $input );
	xfacets_same( array( false, 'xfacets_facet_order_no_suggestion', $orders ), array( $refused['success'], $refused['data']['code'] ?? null, $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_order' ORDER BY post_id", ARRAY_A ) ), 'A default order was applied from one session.' );

	// Every order action on No cat is refused by the real handlers, and no order changes.
	$meta = $wpdb->get_results( $wpdb->prepare( "SELECT term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_key = %s ORDER BY term_id", XFacets_Facet_Order_Store::META_KEY ), ARRAY_A );
	foreach ( array( 'xfacets_facet_order_state' => array(), 'xfacets_facet_order_apply' => array(), 'xfacets_facet_order_pin' => array( 'facet_id' => (string) $brand, 'position' => '1' ), 'xfacets_facet_order_move' => array( 'facet_id' => (string) $brand, 'direction' => 'up' ), 'xfacets_facet_order_restore' => array() ) as $action => $extra ) {
		$refused = xfp_ajax( $action, $extra + array( 'version' => '0' ) + $input );
		xfacets_same( array( false, 'xfacets_facet_order_invalid' ), array( $refused['success'], $refused['data']['code'] ?? null ), $action . ' accepted No cat.' );
	}
	xfacets_same( $meta, $wpdb->get_results( $wpdb->prepare( "SELECT term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_key = %s ORDER BY term_id", XFacets_Facet_Order_Store::META_KEY ), ARRAY_A ), 'A No cat action changed a stored order.' );
};

$tests['a_storage_failure_is_503_rolls_back_and_the_retry_is_counted_once'] = static function () use ( $wpdb, $marks_table, $daily_table, $revisions_table ): void {
	$f       = $GLOBALS['xfp_fixture'];
	$context = xfp_context( $f, 'quiet' );
	$token   = xfp_token( $context );
	$key     = xfp_key( 'failure' );
	$batch   = array( array( 'type' => 'visit', 'key' => $key, 'token' => $token ), array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => $f['form']['price'] ) );
	// A new revision makes the visit write the revisions table, which is taken away.
	$orders = array( $f['form']['price'] => get_post_meta( $f['form']['price'], '_order', true ) );
	update_post_meta( $f['form']['price'], '_order', '9' );
	clean_post_cache( $f['form']['price'] );
	$context = xfp_context( $f, 'quiet' );
	$token   = xfp_token( $context );
	$batch   = array( array( 'type' => 'visit', 'key' => $key, 'token' => $token ), array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => $f['form']['price'] ) );
	$before  = array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$marks_table}" ), xfp_count( $context, 0 ) ); // phpcs:ignore

	$wpdb->query( "RENAME TABLE {$revisions_table} TO {$revisions_table}_gone" ); // phpcs:ignore
	$wpdb->suppress_errors( true );
	$failed = xfp_post( $batch );
	$read   = ( new XFacets_Facet_Usage_Store() )->facets( 7, $context['lang'], $context['form_id'], $context['category_id'], array( $f['form']['price'] ), time() );
	$ajax   = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, array( 'range' => '7', 'lang' => $context['lang'], 'form_id' => (string) $context['form_id'], 'category_id' => (string) $context['category_id'] ) );
	$wpdb->suppress_errors( false );
	$wpdb->query( "RENAME TABLE {$revisions_table}_gone TO {$revisions_table}" ); // phpcs:ignore

	xfacets_same( array( 503, array( 'code' => 'facet_usage_storage_unavailable' ), '30' ), array( $failed->get_status(), $failed->get_data(), $failed->get_headers()['Retry-After'] ?? null ), 'A failed write was acknowledged.' );
	xfacets_same( $before, array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$marks_table}" ), xfp_count( $context, 0 ) ), 'A failed batch left a mark or a counter behind.' ); // phpcs:ignore
	xfacets_error( $read, 'xfacets_facet_usage_read_failed', 'A broken table read as an empty report.' );
	xfacets_same( array( false, 'xfacets_facet_usage_read_failed' ), array( $ajax['success'], $ajax['data']['code'] ?? null ), 'The admin report hid a failed read.' );
	xfacets_false( str_contains( (string) wp_json_encode( $ajax ), $revisions_table ), 'A table name reached the browser.' );
	xfacets_same( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$daily_table} WHERE day = %s AND lang = '' AND revision = 'partial'", gmdate( 'Y-m-d' ) ) ), 'The failure did not flag the day partial.' ); // phpcs:ignore

	// The browser kept the batch: the identical retry is stored, once.
	xfacets_same( 202, xfp_post( $batch )->get_status(), 'The retry was refused.' );
	xfp_post( $batch );
	xfacets_same( array( $before[1] + 1, 1 ), array( xfp_count( $context, 0 ), xfp_count( $context, $f['form']['price'] ) ), 'The retried batch was not counted exactly once.' );

	update_post_meta( $f['form']['price'], '_order', $orders[ $f['form']['price'] ] );
	clean_post_cache( $f['form']['price'] );
};

$tests['overlapping_requests_count_once_and_a_use_joins_its_visit_day_across_midnight'] = static function () use ( $wpdb ): void {
	$f         = $GLOBALS['xfp_fixture'];
	$context   = xfp_context( $f, 'empty' );
	$secret    = XFacets_Facet_Usage_Context::secret();
	$available = XFacets_Facet_Usage_Context::available_facets_for( $context );
	$now       = time();
	$base      = array( xfp_count( $context, 0 ), xfp_count( $context, $f['form']['brand'] ) );

	// Six clients send the same 20 events at once (ten sessions, each with one use).
	$events = array();
	for ( $i = 0; $i < 10; $i++ ) {
		$shared   = array( 'key' => xfp_key( 'parallel|' . $i ) ) + $context + array( 'available_facet_ids' => $available );
		$events[] = array( 'type' => 'visit' ) + $shared;
		$events[] = array( 'type' => 'use', 'facet_id' => $f['form']['brand'] ) + $shared;
	}
	$workers = array();
	for ( $i = 0; $i < 6; $i++ ) {
		$workers[] = xfp_worker( array( 'op' => 'record', 'events' => $events, 'now' => $now, 'secret' => $secret ) );
	}
	$recorded = array( 'visits' => 0, 'uses' => 0, 'errors' => 0 );
	foreach ( $workers as $worker ) {
		$result              = (array) json_decode( xfp_join( $worker ), true );
		$recorded['visits'] += (int) ( $result['visits'] ?? 0 );
		$recorded['uses']   += (int) ( $result['uses'] ?? 0 );
		$recorded['errors'] += isset( $result['error'] ) ? 1 : 0;
	}
	// A deadlock victim is rolled back and reports an error (503 → the browser retries); what
	// was committed is exactly what the counters show, and never more than the ten sessions.
	xfacets_same( array( $base[0] + $recorded['visits'], $base[1] + $recorded['uses'] ), array( xfp_count( $context, 0 ), xfp_count( $context, $f['form']['brand'] ) ), 'The counters differ from the committed marks.' );
	xfacets_true( $recorded['visits'] <= 10 && $recorded['uses'] <= 10, 'An overlapping duplicate was counted.' );
	( new XFacets_Facet_Usage_Store() )->record( $events, $now, $secret );
	xfacets_same( array( $base[0] + 10, $base[1] + 10 ), array( xfp_count( $context, 0 ), xfp_count( $context, $f['form']['brand'] ) ), 'After the retry the ten sessions are not counted exactly once.' );

	// Midnight: request A captured yesterday and holds the visit mark uncommitted; request B
	// captured today and sends the same visit plus a use. B waits on the mark, then must see
	// A's committed day rather than its own snapshot, and count the use on the visit's day.
	$key       = xfp_key( 'midnight' );
	$yesterday = gmdate( 'Y-m-d', $now - XFP_DAY );
	$today     = gmdate( 'Y-m-d', $now );
	$flag      = XFT_INT_STATE_DIR . '/popular-hold.flag';
	@unlink( $flag );
	$holder = xfp_worker( array( 'op' => 'hold_visit', 'mark' => XFacets_Facet_Usage_Store::mark_id( $key, $context, null, $secret ), 'day' => $yesterday, 'event' => $context, 'flag' => $flag, 'hold_ms' => 1500 ) );
	for ( $wait = 0; $wait < 200 && ! file_exists( $flag ); $wait++ ) {
		usleep( 50000 );
	}
	xfacets_true( file_exists( $flag ), 'The overlapping request never took its lock.' );
	$started = microtime( true );
	$shared  = array( 'key' => $key ) + $context + array( 'available_facet_ids' => $available );
	$result  = ( new XFacets_Facet_Usage_Store() )->record( array( array( 'type' => 'visit' ) + $shared, array( 'type' => 'use', 'facet_id' => $f['form']['brand'] ) + $shared ), $now, $secret );
	$waited  = microtime( true ) - $started;
	xfacets_same( 'committed', xfp_join( $holder ), 'The overlapping request did not commit.' );
	@unlink( $flag );

	xfacets_true( $waited > 0.5, 'The second request did not overlap the first (' . round( $waited, 2 ) . 's).' );
	xfacets_same( array( 'visits' => 0, 'uses' => 1, 'duplicates' => 1 ), $result, 'The overlapping visit was counted twice or the use was lost.' );
	xfacets_same( array( 1, 1 ), array( xfp_count( $context, 0, $yesterday ), xfp_count( $context, $f['form']['brand'], $yesterday ) ), 'The use did not join its visit\'s day.' );
	xfacets_same( array( $base[0] + 10, $base[1] + 10 ), array( xfp_count( $context, 0, $today ), xfp_count( $context, $f['form']['brand'], $today ) ), 'Today took a use whose visit was yesterday.' );
	xfacets_same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . XFacets_Facet_Usage_Store::daily_table() . " WHERE day < '2000-01-01'" ), 'A use was written to an empty day.' ); // phpcs:ignore
};

$tests['volume_writes_are_bounded_and_reports_use_the_indexes'] = static function () use ( $wpdb, $marks_table, $daily_table ): void {
	$f       = $GLOBALS['xfp_fixture'];
	$context = xfp_context( $f, 'busy' );
	$queries = $wpdb->num_queries;
	$started = microtime( true );
	// 2,000 sessions; 1,200 use Brand, 600 use Supplement form, 100 use Price.
	xfp_seed( $context, 'volume', 2000, array( $f['form']['brand'] => 1200, $f['form']['form'] => 600, $f['form']['price'] => 100 ) );
	$elapsed = microtime( true ) - $started;
	$events  = 2000 + 1200 + 600 + 100;
	$batches = (int) ceil( $events / 20 );
	$per     = ( $wpdb->num_queries - $queries ) / $batches;

	xfacets_same( array( 2000, 1200, 600, 100 ), array( xfp_count( $context, 0 ), xfp_count( $context, $f['form']['brand'] ), xfp_count( $context, $f['form']['form'] ), xfp_count( $context, $f['form']['price'] ) ), 'The volume run was not counted exactly.' );
	// One batch of 20 events: transaction, day marker, and at most three statements per event.
	xfacets_true( $per <= 3 + 20 * 3, 'A batch used ' . round( $per, 1 ) . ' queries.' );
	// Aggregates stay tiny: one row per (day, context, revision, facet), whatever the traffic.
	$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$daily_table} WHERE category_id = %d", $context['category_id'] ) ); // phpcs:ignore
	xfacets_same( 4, $rows, 'The aggregate grew with traffic instead of with contexts.' );
	$wpdb->query( "ANALYZE TABLE {$marks_table}, {$daily_table}" ); // phpcs:ignore
	$size = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(DATA_LENGTH + INDEX_LENGTH) AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s)', $marks_table, $daily_table ), ARRAY_A );

	foreach ( array(
		$wpdb->prepare( "SELECT revision, facet_id, SUM(count) AS total FROM {$daily_table} WHERE lang = %s AND form_id = %d AND category_id = %d AND day BETWEEN %s AND %s GROUP BY revision, facet_id", $context['lang'], $context['form_id'], $context['category_id'], gmdate( 'Y-m-d', time() - 89 * XFP_DAY ), gmdate( 'Y-m-d' ) ),
		$wpdb->prepare( "SELECT day, revision FROM {$daily_table} WHERE form_id = 0 AND facet_id = 0 AND lang = '' AND day BETWEEN %s AND %s", gmdate( 'Y-m-d', time() - 89 * XFP_DAY ), gmdate( 'Y-m-d' ) ),
		$wpdb->prepare( "SELECT day FROM {$marks_table} WHERE mark = UNHEX(%s)", str_repeat( 'ab', 16 ) ),
		$wpdb->prepare( "DELETE FROM {$marks_table} WHERE day < %s LIMIT 5000", gmdate( 'Y-m-d' ) ),
	) as $sql ) {
		$plan = $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ); // phpcs:ignore
		xfacets_true( ! empty( $plan[0]['key'] ) || 'Impossible WHERE noticed after reading const tables' === ( $plan[0]['Extra'] ?? '' ), 'No index is used by: ' . $sql );
	}
	WP_CLI::log( sprintf( 'volume: %d events in %d batches, %.2fs (%.1f ms/batch, %.1f queries/batch); marks+daily = %d KiB for %d marks', $events, $batches, $elapsed, 1000 * $elapsed / $batches, $per, (int) $size['bytes'] / 1024, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$marks_table}" ) ) ); // phpcs:ignore
};

$tests['the_report_is_stable_provisional_today_and_suggests_from_enough_sessions'] = static function (): void {
	$f     = $GLOBALS['xfp_fixture'];
	$input = array( 'range' => '7', 'lang' => $f['lang'], 'form_id' => (string) $f['form']['id'], 'category_id' => (string) $f['terms']['busy'] );
	$first = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, $input );
	xfacets_same( array( true, 'ready', 'ok' ), array( $first['success'], $first['data']['state'], $first['data']['report']['state'] ), 'The busy category has no report.' );
	$report = $first['data']['report'];
	xfacets_same( array( 2000, true, 1 ), array( $report['eligible_sessions'], $report['suggest'], $report['revisions'] ), 'Wrong context totals.' );
	// Collection started today: nothing is a complete day yet, and the report says so.
	xfacets_same( array( 'complete_days' => 0, 'partial_days' => 0, 'provisional_today' => true, 'missing_days' => 6 ), $report['coverage'], 'The report does not disclose that it stands on today only.' );
	$rates = array_column( $report['rows'], 'rate_bp', 'facet_id' );
	xfacets_same( array( 6000, 3000, 500 ), array( $rates[ $f['form']['brand'] ], $rates[ $f['form']['form'] ], $rates[ $f['form']['price'] ] ), 'Wrong usage rates.' );
	xfacets_same( array( $f['form']['search'], $f['form']['brand'], $f['form']['form'], $f['form']['price'] ), $report['suggested_order'], 'The suggestion is not Search fixed, then by usage.' );
	xfacets_same( $first['data'], xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, $input )['data'], 'Two reads of unchanged data differ.' );

	$contexts = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_CONTEXTS, array( 'range' => '7', 'page' => '1', 'page_size' => '10' ) )['data']['contexts'];
	xfacets_same( array( $f['terms']['busy'], 2000, 'Synthetic vitamins & supplements' ), array( $contexts['items'][0]['category_id'], $contexts['items'][0]['eligible_sessions'], $contexts['items'][0]['category'] ), 'The busiest context is not first.' );
	xfacets_true( $contexts['total'] >= 3, 'The context list lost contexts.' );

	// Below 100 sessions: measured, never ranked.
	$quiet = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, array( 'category_id' => (string) $f['terms']['quiet'] ) + $input )['data']['report'];
	xfacets_same( array( 'insufficient', null ), array( $quiet['state'], $quiet['suggested_order'] ), 'A quiet category got a suggestion.' );

	// Apply stores the server's suggestion for this category only; Restore removes it.
	$scope   = array( 'lang' => $f['lang'], 'form_id' => (string) $f['form']['id'], 'category_id' => (string) $f['terms']['busy'], 'range' => '7' );
	$scope  += array( 'version' => (string) $first['data']['order']['version'] );
	$applied = xfp_ajax( 'xfacets_facet_order_apply', $scope );
	xfacets_same( array( true, $report['suggested_order'] ), array( $applied['success'], array_slice( $applied['data']['order']['order'], 0, 4 ) ), 'Apply did not store the suggestion.' );
	xfacets_same( 'manual', xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, $input )['data']['order']['source'], 'The report does not show the applied order.' );
	xfacets_same( 'configured', xfp_ajax( 'xfacets_facet_order_state', array( 'category_id' => (string) $f['terms']['quiet'] ) + $scope )['data']['order']['source'], 'Another category changed.' );
	$restored = xfp_ajax( 'xfacets_facet_order_restore', array( 'version' => (string) $applied['data']['order']['version'] ) + $scope );
	xfacets_same( array( true, 'configured' ), array( $restored['success'], $restored['data']['order']['source'] ), 'Restore failed.' );
};

$tests['coverage_tells_complete_partial_missing_and_stale_days_apart'] = static function () use ( $wpdb, $daily_table ): void {
	$f     = $GLOBALS['xfp_fixture'];
	$store = new XFacets_Facet_Usage_Store();
	$now   = time();
	// Two days ago complete, yesterday switched off mid-day.
	$store->mark_active_day( $now - 2 * XFP_DAY );
	$store->mark_active_day( $now - XFP_DAY );
	$store->flag_partial( $now - XFP_DAY );
	$window = $store->window( 7, $now );
	xfacets_same( array( 1, 1, true, 4, false ), array( $window['complete_days'], $window['partial_days'], $window['provisional_today'], $window['missing_days'], $window['stale'] ), 'Wrong coverage.' );

	// Four days later with collection off since: the data is stale and suggests nothing.
	$later = $store->facets( 7, $f['lang'], $f['form']['id'], $f['terms']['busy'], array( $f['form']['brand'] ), $now + 4 * XFP_DAY );
	xfacets_same( array( true, false, 2000 ), array( $later['stale'], $later['suggest'], $later['eligible_sessions'] ), 'Old data still produced a suggestion, or was hidden.' );
	xfacets_same( 0, $store->facets( 7, $f['lang'], $f['form']['id'], $f['terms']['busy'], array( $f['form']['brand'] ), $now + 30 * XFP_DAY )['eligible_sessions'], 'Data outside the window was reported.' );
};

$tests['retention_is_bounded_idempotent_and_runs_while_disabled'] = static function () use ( $wpdb, $marks_table, $daily_table, $revisions_table ): void {
	$now   = time();
	$day   = static fn( int $ago ): string => gmdate( 'Y-m-d', $now - $ago * XFP_DAY );
	$store = new XFacets_Facet_Usage_Store();
	// Aggregates at the edge of the 92-day report retention and marks at the 2-day edge.
	foreach ( array( 91, 92, 200 ) as $ago ) {
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$daily_table} (day, lang, form_id, category_id, revision, facet_id, count) VALUES (%s, 'en', 777, 777, 'cccccccccccccccc', 0, 5)", $day( $ago ) ) ); // phpcs:ignore
	}
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$revisions_table} (form_id, revision, facet_ids, first_day) VALUES (777, 'cccccccccccccccc', '1,2', %s), (778, 'dddddddddddddddd', '3', %s)", $day( 200 ), $day( 200 ) ) ); // phpcs:ignore
	foreach ( array( 1 => 'aa', 2 => 'bb', 9 => 'cc' ) as $ago => $byte ) {
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$marks_table} (mark, day) VALUES (UNHEX(%s), %s)", str_repeat( $byte, 16 ), $day( $ago ) ) ); // phpcs:ignore
	}

	( new XFacets_Facet_Usage_Lifecycle() )->disable();
	$result = ( new XFacets_Facet_Usage_Lifecycle() )->cleanup();
	xfacets_same( array( 2, 2, 1, true ), array( $result['marks'], $result['daily'], $result['revisions'], $result['complete'] ), 'Retention removed the wrong rows.' );
	xfacets_same( array( $day( 91 ) ), $wpdb->get_col( "SELECT day FROM {$daily_table} WHERE form_id = 777" ), 'The 92-day boundary is wrong.' ); // phpcs:ignore
	xfacets_same( array( 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA' ), $wpdb->get_col( "SELECT HEX(mark) FROM {$marks_table} WHERE HEX(mark) IN ('" . str_repeat( 'AA', 16 ) . "', '" . str_repeat( 'BB', 16 ) . "', '" . str_repeat( 'CC', 16 ) . "')" ), 'Marks older than two UTC days were kept, or newer ones removed.' ); // phpcs:ignore
	xfacets_same( array( '777' ), $wpdb->get_col( "SELECT form_id FROM {$revisions_table} WHERE form_id IN (777, 778)" ), 'An unreferenced revision was kept, or a referenced one removed.' ); // phpcs:ignore
	$again = ( new XFacets_Facet_Usage_Lifecycle() )->cleanup();
	xfacets_same( array( 0, 0, 0 ), array( $again['marks'], $again['daily'], $again['revisions'] ), 'A second cleanup removed more.' );
	xfacets_same( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$daily_table} WHERE day = %s AND lang = '' AND revision = '' AND count > 1", $day( 0 ) ) ), 'Cleanup while disabled recorded collection.' ); // phpcs:ignore

	// Disabled: the endpoint is closed again, the data stays readable.
	$f = $GLOBALS['xfp_fixture'];
	xfacets_same( 403, xfp_post( array( array( 'type' => 'visit', 'key' => xfp_key( 'disabled' ), 'token' => xfp_token( xfp_context( $f, 'busy' ) ) ) ) )->get_status(), 'A disabled site accepted an event.' );
	xfacets_same( 'ready', xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, array( 'range' => '7', 'lang' => $f['lang'], 'form_id' => (string) $f['form']['id'], 'category_id' => (string) $f['terms']['busy'] ) )['data']['state'], 'Disabling hid the stored data.' );
	$wpdb->query( "DELETE FROM {$daily_table} WHERE form_id = 777" ); // phpcs:ignore
	$wpdb->query( "DELETE FROM {$revisions_table} WHERE form_id = 777" ); // phpcs:ignore
};

$tests['a_visitor_is_rate_limited_and_the_site_has_a_daily_budget'] = static function () use ( $wpdb, $daily_table ): void {
	$f = $GLOBALS['xfp_fixture'];
	xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_ENABLE, array( 'confirmation' => XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION ) );
	$context = xfp_context( $f, 'quiet' );
	$before  = xfp_count( $context, 0 );

	// The site's budget of 100,000 events per UTC day: an over-budget batch is dropped, not stored.
	$budget = 'xfacets_fu_daily_' . gmdate( 'Ymd' );
	$spent  = get_transient( $budget );
	set_transient( $budget, XFacets_REST_Facet_Usage_Controller::DAILY_EVENT_LIMIT, DAY_IN_SECONDS );
	$dropped = xfp_post( array( array( 'type' => 'visit', 'key' => xfp_key( 'budget' ), 'token' => xfp_token( $context ) ) ) );
	xfacets_same( array( 202, array( 'accepted' => 0 ), $before ), array( $dropped->get_status(), $dropped->get_data(), xfp_count( $context, 0 ) ), 'A batch over the daily budget was stored.' );
	set_transient( $budget, (int) $spent, DAY_IN_SECONDS );

	// One visitor: 30 requests a minute, then 429 with Retry-After and nothing stored.
	$GLOBALS['xfp_rate_limit'] = 30;
	// A visitor address of its own per run, so a repeated run starts with a fresh minute.
	$_SERVER['REMOTE_ADDR']    = '198.51.100.' . ( time() % 250 );
	$statuses                  = array();
	for ( $i = 0; $i < 32; $i++ ) {
		$response   = xfp_post( array( array( 'type' => 'visit', 'key' => xfp_key( 'rate|' . $i ), 'token' => xfp_token( $context ) ) ) );
		$statuses[] = $response->get_status();
	}
	$GLOBALS['xfp_rate_limit'] = 100000;
	$_SERVER['REMOTE_ADDR']    = '203.0.113.7';
	xfacets_same( array( 202 => 30, 429 => 2 ), array_count_values( $statuses ), 'The per-visitor limit is not 30 requests a minute.' );
	xfacets_true( (int) ( $response->get_headers()['Retry-After'] ?? 0 ) >= 1, 'A rate-limited answer has no Retry-After.' );
	xfacets_same( $before + 30, xfp_count( $context, 0 ), 'A rate-limited request was stored.' );
};

$tests['delete_empties_the_tables_and_reports_start_again'] = static function () use ( $wpdb, $marks_table, $daily_table, $revisions_table ): void {
	$f       = $GLOBALS['xfp_fixture'];
	$deleted = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_DELETE );
	xfacets_same( true, $deleted['success'], 'Delete failed.' );
	xfacets_same( array( 0, 0 ), array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$marks_table}" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$revisions_table}" ) ), 'Delete left marks or revisions.' ); // phpcs:ignore
	// Only today's day rows remain, because collection is still on: active, and partial.
	xfacets_same( array( '[]', '[partial]' ), $wpdb->get_col( "SELECT CONCAT('[', revision, ']') FROM {$daily_table} ORDER BY revision" ), 'Delete left aggregates, or did not restart the day as partial.' ); // phpcs:ignore
	$report = xfp_ajax( XFacets_Admin_Facet_Usage::ACTION_REPORT, array( 'range' => '7', 'lang' => $f['lang'], 'form_id' => (string) $f['form']['id'], 'category_id' => (string) $f['terms']['busy'] ) )['data'];
	xfacets_same( array( 'ready', 'no_data', null ), array( $report['state'], $report['report']['state'], $report['report']['suggested_order'] ), 'A deleted report is not "no data".' );
	xfacets_true( '' !== $deleted['data']['state']['last_delete_at_gmt'], 'The deletion time was not recorded.' );
};

$tests['nothing_left_the_site_and_no_managed_connection_exists'] = static function (): void {
	xfacets_same( $GLOBALS['xfp_http'], xfp_http_calls(), 'Popular Facets made an HTTP request.' );
	xfacets_same( null, \XFacets\Indexables\XFacets_Index_Slot_Assignment::current(), 'The run needed a managed assignment.' );
	$settings = (array) get_option( 'xfacets_settings', array() );
	xfacets_true( empty( $settings['auth']['licence_key'] ), 'The run needed a license.' );

	// Leave a busy category with a suggestion for the order and browser scenarios.
	$f = $GLOBALS['xfp_fixture'];
	xfp_seed( xfp_context( $f, 'busy' ), 'final', 200, array( $f['form']['brand'] => 120, $f['form']['price'] => 60, $f['form']['form'] => 10 ) );
	xfp_seed( xfp_context( $f, 'quiet' ), 'final-quiet', 40, array( $f['form']['price'] => 4 ) );
	xfacets_same( true, XFacets_Facet_Usage_Context::collection_open(), 'The run does not end with collection on.' );
};

xfacets_run( $tests, 'Popular Facets local runtime' );

<?php
/**
 * XFT-213 phase B: the managed half of `scenario.php` (mode `managed`). Loaded by the scenario
 * only; it adds two fixtures under `product_cat`, connects the runtime to its gateway, runs a full
 * sync, and defines the managed-only checks.
 *
 *   R → { script, index, aggs, terms, size, filters, xfs-x, _id }   one product per child
 *   BIG → 700 children (one branch term each)                        five products
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

const XFT213_RESERVED = array( 'script', 'index', 'aggs', 'terms', 'size', 'filters', 'xfs-x', '_id' );

/** Fixtures, the Main assignment, managed mode and a full sync. */
function xft213_managed_setup( array $settings ): array {
	wp_set_current_user( (int) get_user_by( 'login', 'xft141-admin' )->ID );
	xft213_managed_fixture();

	xft_int_update_boundary_state( array( 'slot' => 1, 'revision' => 7, 'dpa_status' => 'accepted_current', 'gateway_fault' => null, 'control_plane_fault' => null ) );
	$settings['auth'] = array( 'licence_key' => 'synthetic-licence-key', 'licence_secret' => 'synthetic-licence-secret' );
	$settings['general']['product']['filter_mode'] = 'elastic-search';
	update_option( 'xfacets_settings', $settings );
	update_option( XFacets_Index_Slot_API_Client::INSTALLATION_ID_OPTION, 'synthetic-installation-xft213-0001', false );
	$slots = XFacets_Index_Slot_Datastore::instance();
	xfacets_true( $slots->acquire_lock(), 'The index-slot lock is held elsewhere.' );
	try {
		$stored = $slots->create( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION, \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xft_int_assignment_payload( 1, 7 ) )->serialized() );
	} finally {
		$slots->release_lock();
	}
	xfacets_true( in_array( $stored, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true ), 'The Main assignment fixture was rejected: ' . $stored );
	xfacets()->gateway_client->flush_entitlement();
	// One full sync per runtime: the fixture is created once, and a second reset of the same slot
	// is refused by the simulated control plane.
	if ( ! get_option( 'xft213_int_managed_synced' ) ) {
		WP_CLI::runcommand( 'xfacets index rebuild --yes --force', array( 'launch' => false, 'exit_error' => true ) );
		update_option( 'xft213_int_managed_synced', 1, false );
	}

	return $settings;
}

function xft213_managed_product( string $key, array $term_ids ): int {
	$product = new WC_Product_Simple();
	$product->set_name( 'XFT-213 ' . $key );
	$product->set_sku( 'xft213-' . $key );
	$product->set_regular_price( '10' );
	$product->set_status( 'publish' );
	$product->set_category_ids( $term_ids );
	return (int) $product->save();
}

function xft213_managed_fixture(): array {
	$existing = get_option( 'xft213_int_managed_fixture' );
	if ( is_array( $existing ) ) {
		return $GLOBALS['xft213_managed'] = $existing;
	}
	$root     = (int) wp_insert_term( 'XFT-213 R', 'product_cat', array( 'slug' => 'xft213-r' ) )['term_id'];
	$reserved = array();
	foreach ( XFT213_RESERVED as $slug ) {
		$term = wp_insert_term( 'XFT-213 reserved ' . $slug, 'product_cat', array( 'slug' => $slug, 'parent' => $root ) );
		xfacets_false( is_wp_error( $term ), "The reserved term $slug could not be created." );
		xfacets_same( $slug, get_term( (int) $term['term_id'] )->slug, "WordPress changed the reserved slug $slug." );
		$reserved[ $slug ] = xft213_managed_product( 'r-' . $slug, array( (int) $term['term_id'] ) );
	}

	$big      = (int) wp_insert_term( 'XFT-213 BIG', 'product_cat', array( 'slug' => 'xft213-big' ) )['term_id'];
	$children = array();
	for ( $i = 0; $i < 700; $i++ ) {
		$children[] = (int) wp_insert_term( 'XFT-213 big ' . $i, 'product_cat', array( 'slug' => 'xft213-big-' . $i, 'parent' => $big ) )['term_id'];
	}
	$big_products = array();
	foreach ( array( 0, 1, 2, 350, 699 ) as $i ) {
		$big_products[ 'big-' . $i ] = xft213_managed_product( 'big-' . $i, array( $children[ $i ] ) );
	}

	$fixture = array( 'reserved' => $reserved, 'big' => $big_products );
	update_option( 'xft213_int_managed_fixture', $fixture, false );
	return $GLOBALS['xft213_managed'] = $fixture;
}

/** Run $callback on the WordPress engine (filter mode), then restore managed mode. */
function xft213_on_wordpress( callable $callback ): void {
	$settings = get_option( 'xfacets_settings' );
	$wp       = $settings;
	$wp['general']['product']['filter_mode'] = 'wp-query';
	update_option( 'xfacets_settings', $wp );
	$GLOBALS['xft213_mode'] = 'wp';
	try {
		$callback();
	} finally {
		update_option( 'xfacets_settings', $settings );
		$GLOBALS['xft213_mode'] = 'managed';
	}
}

/** Product IDs of the managed fixture back to keys (the main fixture's are known already). */
function xft213_managed_keys( array $ids ): array {
	$GLOBALS['xft213_fixture']['products'] += $GLOBALS['xft213_managed']['reserved'] ? array_combine( array_map( static fn( $s ) => 'r-' . $s, array_keys( $GLOBALS['xft213_managed']['reserved'] ) ), $GLOBALS['xft213_managed']['reserved'] ) : array();
	$GLOBALS['xft213_fixture']['products'] += $GLOBALS['xft213_managed']['big'];
	return xft213_keys( $ids );
}

/** A request for the cat pin and its linked facet, as `get_products()` receives it. */
function xft213_managed_req( array $pin, array $sub = array() ): \XFacets\Models\CacheServers\XFacets_Cache_Server_Req {
	$f                    = $GLOBALS['xft213_fixture'];
	$req                  = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
	$req->limit           = 50;
	$pin_facet            = xfacets_factory_create_facet( $f['facets']['cat-pin'] );
	$sub_facet            = xfacets_factory_create_facet( $f['facets']['cat-sub'] );
	$pin_facet->selected_values = $pin;
	$sub_facet->selected_values = $sub;
	$req->facets          = array( $pin_facet, $sub_facet );
	return $req;
}

/** Count managed transmissions while $callback runs. */
function xft213_count_sent( callable $callback ): int {
	$sent     = 0;
	$client   = xfacets()->gateway_client;
	$previous = $client->observe_search(
		static function ( string $event ) use ( &$sent ) {
			if ( 'sent' === $event ) {
				$sent++;
			}
		}
	);
	try {
		$callback();
	} finally {
		$client->observe_search( $previous );
	}
	return $sent;
}

/**
 * POST an envelope straight to the runtime gateway over HTTP, bypassing the preflight and the
 * client's own size guard: the same entitlement, URL and headers the client would use.
 *
 * @return WP_Error|array WP_Error carrying the HTTP status when the gateway refuses.
 */
function xft213_direct_post( array $body ) {
	$client      = xfacets()->gateway_client;
	$assignment  = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
	$entitlement = new ReflectionMethod( $client, 'entitlement' );
	$entitlement->setAccessible( true );
	$granted = $entitlement->invoke( $client, $assignment, true );
	$base    = new ReflectionMethod( $client, 'base_url' );
	$base->setAccessible( true );
	$url      = $base->invoke( $client, $granted['gateway_url'] );
	$response = wp_remote_request(
		$url . '/api/v1/search',
		array(
			'method'  => 'POST',
			'timeout' => 30,
			'headers' => array( 'Accept' => 'application/json', 'Authorization' => 'Bearer ' . $granted['token'], 'Content-Type' => 'application/json' ),
			'body'    => $client->encode_search_envelope( $body, xfacets_get_current_catalog_language() ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$status  = (int) wp_remote_retrieve_response_code( $response );
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	return 200 === $status ? $decoded : new WP_Error( (string) ( $decoded['error']['code'] ?? 'http' ), 'refused', array( 'status' => $status ) );
}

/** A valid body with exactly $nodes nodes (>= 12): lists of term taxonomy IDs in a bool filter. */
function xft213_nodes_body( int $nodes ): array {
	// Root, size, query, bool, filter list = 5 nodes; each clause is {terms: {field: [ids]}} = 3 + ids.
	$left    = $nodes - 5;
	$clauses = array();
	while ( $left > 0 ) {
		$ids       = min( 900, $left - 3 );
		$clauses[] = array( 'terms' => array( 'post_tax.product_cat.term_taxonomy_id' => range( 1, max( 1, $ids ) ) ) );
		$left     -= 3 + max( 1, $ids );
	}
	return array( 'size' => 0, 'query' => array( 'bool' => array( 'filter' => $clauses ) ) );
}

function xft213_aggs_body( int $count ): array {
	$aggs = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$aggs[ 'a' . $i ] = array( 'max' => array( 'field' => 'price.current' ) );
	}
	return array( 'size' => 0, 'aggs' => $aggs );
}

/** A valid nested bool query whose deepest node is at exactly $depth. */
function xft213_depth_body( int $depth ): array {
	foreach ( array( array( 'match_all' => new stdClass() ), array( 'match_all' => array( 'boost' => 1 ) ), array( 'terms' => array( 'post_id' => array( 1 ) ) ) ) as $leaf ) {
		$query = $leaf;
		for ( $k = 0; $k < 20; $k++ ) {
			$body = array( 'size' => 0, 'query' => $query );
			$got  = XFacets_Query_DSL_Budget::check( wp_json_encode( array( 'body' => $body ), XFacets_Gateway_Client::JSON_FLAGS ) )['metrics']['depth'];
			if ( $got === $depth ) {
				return $body;
			}
			$query = array( 'bool' => array( 'filter' => array( $query ) ) );
		}
	}
	xfacets_fail( "No body of depth $depth." );
}

/** A valid body whose envelope is exactly $bytes long, with few nodes. */
function xft213_bytes_body( int $bytes ): array {
	$body    = array( 'size' => 0, '_source' => array_fill( 0, 5, str_repeat( 'x', intdiv( $bytes, 5 ) - 300 ) ), 'query' => array( 'match_all' => new stdClass() ) );
	$client  = xfacets()->gateway_client;
	$current = strlen( $client->encode_search_envelope( $body, xfacets_get_current_catalog_language() ) );
	$body['_source'][4] .= str_repeat( 'x', $bytes - $current );
	xfacets_same( $bytes, strlen( $client->encode_search_envelope( $body, xfacets_get_current_catalog_language() ) ), 'The byte fixture is not exact.' );
	return $body;
}

function xft213_managed_tests(): array {
	return array(
		'managed: reserved child slugs work on both engines (rows, selection, exclusion)' => function () {
			$rows = array_fill_keys( array_map( static fn( $s ) => str_replace( 'xft213-', '', $s ), XFT213_RESERVED ), 1 );
			ksort( $rows );
			$all = array_map( static fn( $s ) => 'r-' . $s, XFT213_RESERVED );
			sort( $all );
			xft213_managed_keys( array() );
			$cases = array(
				array( 'reserved pin', array( 'f_xft213-cat-pin' => array( 'xft213-r' ) ), $all ),
				array( 'reserved _id selected', array( 'f_xft213-cat-pin' => array( 'xft213-r' ), 'f_xft213-cat-sub' => array( '_id' ) ), array( 'r-_id' ) ),
				array( 'reserved script+aggs selected', array( 'f_xft213-cat-pin' => array( 'xft213-r' ), 'f_xft213-cat-sub' => array( 'script', 'aggs' ) ), array( 'r-aggs', 'r-script' ) ),
				array( 'reserved xfs-x excluded', array( 'f_xft213-cat-pin' => array( 'xft213-r' ), 'f_xft213-cat-sub_excluded' => array( 'xfs-x' ) ), array_values( array_diff( $all, array( 'r-xfs-x' ) ) ) ),
			);
			foreach ( $cases as list( $label, $query, $ids ) ) {
				xft213_row( $label, 'cat', $query, $ids, $rows );
				xft213_on_wordpress( static fn() => xft213_row( $label . ' (WordPress)', 'cat', $query, $ids, $rows ) );
			}
		},

		'managed: an over-budget listing is served by WordPress as query_budget; nothing sent, no incident, recorded locally' => function () {
			$f    = $GLOBALS['xft213_fixture'];
			$big  = array( 'big-0', 'big-1', 'big-2', 'big-350', 'big-699' );
			xft213_managed_keys( array() );
			$rows = array( 'big-0' => 1, 'big-1' => 1, 'big-2' => 1, 'big-350' => 1, 'big-699' => 1 );
			ksort( $rows );
			XFacets_Query_Budget_Log::clear_for_form( (int) $f['form'] );
			delete_transient( 'xfacets_search_products_circuit' );
			$listing = null;
			$sent    = xft213_count_sent(
				static function () use ( &$listing ) {
					$listing = xft213_listing( array( 'f_xft213-cat-pin' => array( 'xft213-big' ) ) );
				}
			);
			xfacets_same( 0, $sent, 'An over-budget listing must not be sent.' );
			foreach ( array( 'page', 'rest' ) as $surface ) {
				xfacets_same( array( 'wordpress', 'query_budget' ), array( $listing[ $surface ]['search']['engine'] ?? null, $listing[ $surface ]['search']['fallback_reason'] ?? null ), "$surface: engine and reason." );
				xfacets_same( $big, $listing[ $surface ]['ids'], "$surface: products." );
				xfacets_same( $rows, xft213_rows( $listing[ $surface ]['facets']['xft213-cat-sub']['values'] ?? array() ), "$surface: contextual rows." );
			}
			xfacets_false( in_array( \XFacets\Debug\XFacets_Search_Diagnostic_Event::FALLBACK_QUERY_BUDGET, \XFacets\Debug\XFacets_Search_Diagnostic_Event::INCIDENT_FALLBACKS, true ), 'query_budget must not be an incident.' );
			xfacets_false( get_transient( 'xfacets_search_products_circuit' ), 'The REST circuit recorded a failure.' );

			$entries = XFacets_Query_Budget_Log::entries_for_form( (int) $f['form'] );
			xfacets_same( 1, count( $entries ), 'One local record was expected.' );
			xfacets_same( array( (int) $f['facets']['cat-sub'], 'xft213-big' ), array( $entries[0]['facet_id'], $entries[0]['pin_term'] ), 'The record names the wrong facet or pin.' );
			xfacets_true( $entries[0]['metrics']['nodes'] > $entries[0]['limits']['nodes'], 'The record does not show the overrun.' );
			$GLOBALS['xft213_budget_metrics'] = $entries[0];

			// The same body sent directly is refused by the gateway itself.
			$req = xft213_managed_req( array( 'xft213-big' ) );
			$res = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $req );
			xfacets_same( 'query_budget', $res->search_fallback_reason, 'The datastore reason is not query_budget.' );
			$direct = xft213_direct_post( $req->query_dsl_body );
			xfacets_true( is_wp_error( $direct ), 'The gateway accepted the over-budget listing body.' );
			xfacets_same( 400, (int) ( $direct->get_error_data()['status'] ?? 0 ), 'The gateway did not answer 400 to the over-budget listing body.' );
		},

		'managed: preflight is tight at every bound (fits => gateway 200, over => not sent, gateway 400)' => function () {
			$language = xfacets_get_current_catalog_language();
			$client   = xfacets()->gateway_client;
			$bounds   = array(
				'nodes'        => array( xft213_nodes_body( 2000 ), xft213_nodes_body( 2001 ) ),
				'aggregations' => array( xft213_aggs_body( 100 ), xft213_aggs_body( 101 ) ),
				'depth'        => array( xft213_depth_body( 32 ), xft213_depth_body( 33 ) ),
				'bytes'        => array( xft213_bytes_body( 262144 ), xft213_bytes_body( 262145 ) ),
			);
			$evidence = array();
			foreach ( $bounds as $bound => list( $at, $over ) ) {
				$fits = XFacets_Query_DSL_Budget::check( $client->encode_search_envelope( $at, $language ) );
				xfacets_true( $fits['fits'], "$bound: the at-limit body must fit." );
				$ok   = null;
				$sent = xft213_count_sent(
					static function () use ( $client, $at, $language, &$ok ) {
						$ok = $client->search_products( $at, $language );
					}
				);
				xfacets_true( is_array( $ok ), "$bound: the gateway refused a body the preflight accepted: " . ( is_wp_error( $ok ) ? $ok->get_error_code() . ' ' . wp_json_encode( $ok->get_error_data() ) : '' ) );
				xfacets_same( 1, $sent, "$bound: the at-limit body was not sent once." );

				$verdict = XFacets_Query_DSL_Budget::check( $client->encode_search_envelope( $over, $language ) );
				xfacets_same( array( false, 'budget', $bound ), array( $verdict['fits'], $verdict['kind'], $verdict['violation'] ), "$bound: the over-limit verdict." );
				$refused = null;
				$sent    = xft213_count_sent(
					static function () use ( $client, $over, $language, &$refused ) {
						$refused = $client->search_products( $over, $language );
					}
				);
				xfacets_error( $refused, XFacets_Query_DSL_Budget::ERROR_CODE, "$bound: the over-limit body was not refused by the preflight." );
				xfacets_same( 0, $sent, "$bound: the over-limit body was sent." );
				$direct = xft213_direct_post( $over );
				xfacets_same( 400, is_wp_error( $direct ) ? (int) ( $direct->get_error_data()['status'] ?? 0 ) : 200, "$bound: the gateway did not refuse the over-limit body." );
				$evidence[ $bound ] = array( 'at' => $fits['metrics'], 'over' => $verdict['metrics'], 'gateway_at' => 200, 'gateway_over' => 400, 'gateway_over_code' => $direct->get_error_code() );
			}
			$GLOBALS['xft213_tightness'] = $evidence;
		},

		'managed: the catalogue language partition is the one searched (single-language runtime)' => function () {
			$res = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( xft213_managed_req( array( 'xft213-p' ), array( 'xft213-a' ) ) );
			xfacets_same( 'managed', $res->search_engine, 'The language check did not run managed.' );
			xfacets_same( xfacets_get_current_catalog_language(), $res->search_language, 'The managed search used another language partition.' );
			xfacets_same( 5, (int) $res->count, 'The partition search returned the wrong total.' );
			$GLOBALS['xft213_language'] = array( 'language' => $res->search_language, 'locale' => $res->search_locale, 'languages_in_runtime' => 1, 'gap' => 'No Polylang in the runtime: one partition only; a second language cannot be checked here.' );
		},
	);
}

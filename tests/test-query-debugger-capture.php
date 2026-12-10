<?php
/**
 * Query Debugger capture: enablement, the generated body frozen before `xfacets_search_query_dsl`,
 * the exact body at the gateway client's HTTP seam, truthful execution paths, nested searches,
 * rendering evidence of the displayed listing and signed receipts.
 *
 * Runs the real query builder, product adapter and gateway client over a recording transport.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

$GLOBALS['xfacets_gateway_options']    = array();
$GLOBALS['xfacets_gateway_transients'] = array();
$GLOBALS['xf_filters']                 = array();
$GLOBALS['xf_user']                    = 7;
$GLOBALS['xf_session']                 = 'session-a';
$GLOBALS['xf_form']                    = 12;
$GLOBALS['xf_uuid']                    = 0;

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_gateway_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['xfacets_gateway_options'][ $name ] = $value;
	return true;
}
function get_transient( $name ) { return $GLOBALS['xfacets_gateway_transients'][ $name ] ?? false; }
function set_transient( $name, $value, $expiration ) {
	$GLOBALS['xfacets_gateway_transients'][ $name ] = $value;
	return true;
}
function delete_transient( $name ) {
	unset( $GLOBALS['xfacets_gateway_transients'][ $name ] );
	return true;
}
function xfacets_is_on_localhost(): bool { return false; }
function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }
function wp_remote_retrieve_header( $response, $name ) {
	return $response['headers'][ strtolower( (string) $name ) ] ?? '';
}
function wp_generate_uuid4(): string { return sprintf( '00000000-0000-4000-8000-%012d', ++$GLOBALS['xf_uuid'] ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function absint( $value ) { return abs( (int) $value ); }
function get_current_user_id() { return $GLOBALS['xf_user']; }
function wp_get_session_token() { return $GLOBALS['xf_session']; }
function xfacets_get_site_filter_form_id() { return $GLOBALS['xf_form']; }
function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['xf_filters'][ $hook ][] = $callback; }
function has_filter( $hook ) { return ! empty( $GLOBALS['xf_filters'][ $hook ] ); }
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['xf_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function get_the_ID() { return $GLOBALS['xf_loop_post'] ?? 0; }
function xfacets_get_current_catalog_language_context() {
	return array( 'language' => 'en', 'locale' => 'en_US' );
}

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-query-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-query-builder.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-client.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-sync-metadata.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-product-adapter.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-query-debugger.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Assignment;
use XFacets\Indexables\XFacets_Product_Query_Builder;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

/** Facet double with the getters the capture reads. */
final class XF_Debug_Facet {
	public $selected_values;
	public $selected_values_excluded;
	private string $slug;
	private string $title;
	private string $type;

	public function __construct( string $slug, string $title, string $type, array $include, array $exclude = array() ) {
		$this->slug                     = $slug;
		$this->title                    = $title;
		$this->type                     = $type;
		$this->selected_values          = $include;
		$this->selected_values_excluded = $exclude;
	}
	public function get_slug(): string { return $this->slug; }
	public function get_title(): string { return $this->title; }
	public function get_type(): string { return $this->type; }
}

/** Search configuration doubles: the builder is only asked to assemble an already mapped request. */
final class XF_Debug_Config {}

const XF_NOW = 1700000000;

function xf_debug_reset( bool $enabled = true ): void {
	$GLOBALS['xfacets_gateway_options'] = array(
		XFacets_Index_Slot_Assignment::OPTION_NAME => array(
			'schema_version'              => 1,
			'assignment_revision'         => 7,
			'cache_server_id'             => 516,
			'slot'                        => 1,
			'role'                        => 'main',
			'label'                       => 'Main',
			'product_index'               => 'xfs-516-slot-1-products',
			'analytics_index'             => 'xfs-516-slot-1-products-search-analytics-v1',
			'analytics_eligible'          => true,
			'requires_full_sync'          => false,
			'index_mode'                  => 'language_partitions_v1',
			'committed_manifest_revision' => 11,
		),
	);
	$GLOBALS['xfacets_gateway_transients'] = array(
		XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT  => array(
			'cache_server_id'             => 516,
			'slot'                        => 1,
			'revision'                    => 7,
			'index_mode'                  => 'language_partitions_v1',
			'committed_manifest_revision' => 11,
			'expires_at'                  => XF_NOW + 300,
			'gateway_url'                 => 'https://es-example.wpxfacets.com',
			'token'                       => 'header.payload.signature',
		),
		XFacets_Gateway_Client::CAPABILITIES_TRANSIENT => array(
			'cache_server_id'    => 516,
			'slot'               => 1,
			'revision'           => 7,
			'expires_at'         => XF_NOW + 300,
			'query_dsl_v1'       => true,
			'suggestions'        => true,
			'suggestion_matches' => false,
		),
	);
	$GLOBALS['xf_filters'] = array();
	$GLOBALS['xf_user']    = 7;
	$GLOBALS['xf_session'] = 'session-a';
	$GLOBALS['xf_form']    = 12;
	unset( $GLOBALS['xf_loop_post'], $GLOBALS['product'] );
	XFacets_Query_Debugger::reset();
	XFacets_Query_Debugger::set_gate( static fn() => $enabled );
}

/** A gateway search envelope in the exact v1 shape. */
function xf_debug_search_response( array $ids, int $total = null ): array {
	return array(
		'api_version'            => 1,
		'query_contract_version' => 1,
		'mapping_version'        => 'products-v1',
		'slot'                   => 1,
		'language'               => 'en',
		'result'                 => array(
			'took'         => 3,
			'timed_out'    => false,
			'hits'         => array(
				'total' => array( 'relation' => 'eq', 'value' => $total ?? count( $ids ) ),
				'hits'  => array_map( static fn( $id ) => array( '_source' => array( 'post_id' => $id ) ), $ids ),
			),
			'aggregations' => array(),
		),
	);
}

/** Recording transport: answers each search from a queue and keeps the exact HTTP bodies. */
function xf_debug_transport( array &$sent, array $answers ): callable {
	return static function ( $url, $args ) use ( &$sent, &$answers ) {
		$sent[] = array( 'url' => $url, 'body' => $args['body'], 'headers' => $args['headers'] );
		$answer = array_shift( $answers ) ?? array( 'code' => 500, 'body' => array( 'error' => array( 'code' => 'unexpected' ) ) );
		if ( $answer instanceof WP_Error ) {
			return $answer;
		}
		return array(
			'response' => array( 'code' => $answer['code'] ),
			'headers'  => array( 'x-xfacets-request-id' => $answer['request_id'] ?? 'gw-request-0001' ),
			'body'     => json_encode( $answer['body'] ),
		);
	};
}

/** A mapped storefront request: two facet clauses, one exclusion, base rules and one keyword. */
function xf_debug_request(): XFacets_Cache_Server_Req {
	$req          = new XFacets_Cache_Server_Req();
	$req->offset  = 12;
	$req->limit   = 12;
	$req->sort    = 'price-asc';
	$req->search  = 'blue shirt';
	$req->fields  = 'ids';
	$req->facets  = array(
		new XF_Debug_Facet( 'color', 'Colour', 'refinement-list', array( 'blue' ) ),
		new XF_Debug_Facet( 'brand', 'Brand', 'refinement-list', array(), array( 'acme' ) ),
	);
	$req->filter  = array(
		'bool' => array(
			'must'     => array(
				'__catalog_status' => array( 'term' => array( 'post_status' => 'publish' ) ),
				'color'            => array( 'terms' => array( 'post_tax.pa_color.slug' => array( 'blue' ) ) ),
			),
			'must_not' => array(
				'__catalog_visibility' => array( 'terms' => array( 'post_tax.product_visibility.slug' => array( 'exclude-from-catalog' ) ) ),
				'brand'                => array( 'terms' => array( 'post_tax.pa_brand.slug' => array( 'acme' ) ) ),
			),
		),
	);
	$req->query = array( 'bool' => array( 'should' => array( array( 'multi_match' => array( 'query' => 'blue shirt', 'fields' => array( 'post_title^5' ) ) ) ), 'minimum_should_match' => 1 ) );
	$req->aggs  = array( 'not_filtered' => array( 'filter' => array( 'match_all' => new stdClass() ) ) );
	return $req;
}

function xf_debug_client( callable $transport ): XFacets_Gateway_Client {
	return new XFacets_Gateway_Client( $transport, new XF_Debug_Control_Plane(), static fn() => XF_NOW, true );
}

/** Control plane that must never be contacted by these flows. */
final class XF_Debug_Control_Plane {
	public int $calls = 0;
	public function issue_gateway_entitlement( $assignment ) {
		++$this->calls;
		return new WP_Error( 'unexpected', 'The control plane was contacted.' );
	}
}

/** One storefront search the way the datastore runs it on the managed engine. */
function xf_debug_search( XFacets_Cache_Server_Req $req, XFacets_Gateway_Client $client ) {
	XFacets_Query_Debugger::begin( $req );
	$builder = new XFacets_Product_Query_Builder( new XF_Debug_Config(), new XF_Debug_Config() );
	$req->query_dsl_body = $builder->prepare_query_dsl_body( $req );
	$adapter = new XFacets_Gateway_Product_Adapter( $client );
	$result  = $adapter->search( $req );
	if ( is_wp_error( $result ) ) {
		XFacets_Query_Debugger::finish( $req, xf_debug_wordpress_result( array( 9 ) ), 'es_http_error', $result );
		return $result;
	}
	$result->search_engine = 'managed';
	XFacets_Query_Debugger::finish( $req, $result, 'none', null );
	return $result;
}

function xf_debug_wordpress_result( array $ids ): XFacets_Cache_Server_Res {
	$res                  = new XFacets_Cache_Server_Res();
	$res->items           = array_map( static fn( $id ) => array( 'post_id' => $id ), $ids );
	$res->count           = count( $ids );
	$res->count_rel       = 'eq';
	$res->search_engine   = 'wordpress';
	$res->search_language = 'en';
	return $res;
}

$tests = array();

$tests['disabled_requests_capture_nothing_and_transmit_unchanged'] = static function (): void {
	xf_debug_reset( false );
	$sent   = array();
	$client = xf_debug_client( xf_debug_transport( $sent, array( array( 'code' => 200, 'body' => xf_debug_search_response( array( 41 ) ) ) ) ) );
	$req    = xf_debug_request();
	$result = xf_debug_search( $req, $client );

	xfacets_same( '', $req->debugger_id, 'A disabled request was given a capture.' );
	xfacets_same( '', $result->debugger_id, 'A disabled result carried a capture.' );
	xfacets_same( null, XFacets_Query_Debugger::observer( $req ), 'A disabled request installed an observer.' );
	xfacets_same( null, XFacets_Query_Debugger::export_displayed(), 'A disabled request exported a receipt.' );
	xfacets_count( 1, $sent, 'The storefront search was not sent exactly once.' );
};

$tests['generated_body_is_frozen_before_the_hook_and_final_body_is_the_transmitted_bytes'] = static function (): void {
	xf_debug_reset();
	add_filter(
		'xfacets_search_query_dsl',
		static function ( $body ) {
			// In-place mutation of an object shared with the request, plus an added clause.
			$body['aggs']['not_filtered']['filter']['match_all']->boost = 2;
			$body['post_filter']['bool']['must'][] = array( 'term' => array( 'catalog_visibility' => 'visible' ) );
			return $body;
		}
	);
	$sent   = array();
	$client = xf_debug_client( xf_debug_transport( $sent, array( array( 'code' => 200, 'request_id' => 'gw-echoed-1234', 'body' => xf_debug_search_response( array( 41, 42 ), 30 ) ) ) ) );
	$req    = xf_debug_request();
	$result = xf_debug_search( $req, $client );
	XFacets_Query_Debugger::displaying( $result, 'rest' );
	$capture = XFacets_Query_Debugger::export_result( $result )['capture'];

	xfacets_true( false !== strpos( $capture['generated'], '"match_all":{}' ), 'The generated body was not frozen before the in-place hook mutation.' );
	xfacets_true( false === strpos( $capture['generated'], 'catalog_visibility' ), 'The generated body contains the hook-added clause.' );
	xfacets_true( false !== strpos( $capture['final'], '"match_all":{"boost":2}' ), 'The final body lost the hook mutation.' );
	xfacets_true( false !== strpos( $sent[0]['body'], '"body":' . $capture['final'] . ',' ), 'The final body is not byte-identical to the transmitted body.' );
	xfacets_true( $capture['customized'], 'A customized body was not reported as customized.' );
	xfacets_same( 'gateway', $capture['execution']['path'], 'A successful gateway search was not labeled as gateway execution.' );
	xfacets_same( 'gw-echoed-1234', $capture['execution']['request_id'], 'The gateway-echoed request ID was not kept.' );
	xfacets_same( 3, $capture['execution']['took_ms'], 'Elasticsearch timing was not recorded.' );
	xfacets_same( 'en', $capture['language'], 'The transmitted catalogue language was not recorded.' );
	xfacets_same( 1, $capture['slot'], 'The logical slot was not recorded.' );
	xfacets_same( 'Main', $capture['slot_label'], 'The assignment display label was not recorded.' );
	xfacets_false( false !== strpos( json_encode( $capture ), 'xfs-516' ), 'A physical index name reached the capture.' );
	xfacets_same( array( 41, 42 ), $capture['result']['ids'], 'The returned products were not recorded.' );
	xfacets_same( 2, $capture['selection']['page'], 'The normalized page was wrong.' );
	xfacets_same( array( 'title' => 'Brand', 'include' => array(), 'exclude' => array( 'acme' ) ), $capture['selection']['facets']['brand'], 'The normalized exclusion was not captured.' );
	xfacets_false( false !== strpos( json_encode( $capture ), 'header.payload.signature' ), 'The entitlement token reached the capture.' );
	xfacets_false( false !== strpos( json_encode( $capture ), 'es-example' ), 'The gateway origin reached the capture.' );
};

$tests['provenance_keeps_each_standard_clause_whole_with_its_facet_or_base_rule'] = static function (): void {
	xf_debug_reset();
	$sent   = array();
	$client = xf_debug_client( xf_debug_transport( $sent, array( array( 'code' => 200, 'body' => xf_debug_search_response( array( 41 ) ) ) ) ) );
	$result = xf_debug_search( xf_debug_request(), $client );
	$rows   = XFacets_Query_Debugger::export_result( $result )['capture']['provenance'];
	$by     = array();
	foreach ( $rows as $row ) {
		$by[ $row['label'] ] = $row;
	}

	xfacets_same( array( '__catalog_status', 'Colour', '__catalog_visibility', 'Brand', 'keyword' ), array_keys( $by ), 'The provenance rows changed.' );
	xfacets_same( 'base_rule', $by['__catalog_status']['role'], 'Publication was not a base rule.' );
	xfacets_same( 'exclude', $by['Brand']['role'], 'The exclusion lost its polarity.' );
	xfacets_same( 'post_filter.must_not', $by['Brand']['location'], 'The exclusion lost its location.' );
	xfacets_same( 'search_input', $by['keyword']['role'], 'The keyword was not a search input.' );
	xfacets_true( false !== strpos( $by['keyword']['clause'], '"minimum_should_match":1' ), 'The keyword alternatives were split.' );
	xfacets_false( $by['Colour']['clause'] === '' , 'A clause was empty.' );
	xfacets_same( false, XFacets_Query_Debugger::export_result( $result )['capture']['customized'], 'An unfiltered body was reported as customized.' );
};

$tests['a_gateway_rejection_is_a_fallback_not_an_execution'] = static function (): void {
	xf_debug_reset();
	$sent   = array();
	$client = xf_debug_client( xf_debug_transport( $sent, array( array( 'code' => 400, 'request_id' => 'gw-rejected-1', 'body' => array( 'error' => array( 'code' => 'invalid_request' ) ) ) ) ) );
	$req    = xf_debug_request();
	xf_debug_search( $req, $client );
	$capture = XFacets_Query_Debugger::export_displayed()['capture'];

	xfacets_same( 'gateway_failed_fallback', $capture['execution']['path'], 'A rejected search was not labeled as a failed attempt with fallback.' );
	xfacets_same( 'wordpress', $capture['execution']['served_by'], 'The serving engine was wrong.' );
	xfacets_same( 'xfacets_gateway_invalid_request', $capture['execution']['error']['code'], 'The stable rejection code was lost.' );
	xfacets_same( 400, $capture['execution']['error']['status'], 'The rejection status was lost.' );
	xfacets_same( 'gw-rejected-1', $capture['execution']['request_id'], 'The rejected request ID was lost.' );
	xfacets_false( $capture['execution']['accepted'], 'A rejected search was marked accepted.' );
	xfacets_true( is_string( $capture['final'] ), 'The attempted body was not kept.' );
};

$tests['an_attempt_that_never_reached_the_gateway_keeps_no_request_id'] = static function (): void {
	xf_debug_reset();
	$sent   = array();
	$client = xf_debug_client( xf_debug_transport( $sent, array( array( 'code' => 200, 'request_id' => 'gw-previous-1', 'body' => xf_debug_search_response( array( 41 ) ) ) ) ) );
	xf_debug_search( xf_debug_request(), $client );
	// The negotiated capability now says no Query DSL: nothing may be sent.
	$GLOBALS['xfacets_gateway_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ]['query_dsl_v1'] = false;
	XFacets_Query_Debugger::reset();
	$req = xf_debug_request();
	xf_debug_search( $req, $client );
	$capture = XFacets_Query_Debugger::export_displayed()['capture'];

	xfacets_count( 1, $sent, 'A search without the capability was transmitted.' );
	xfacets_same( 'not_sent_fallback', $capture['execution']['path'], 'An unsent attempt was not labeled as such.' );
	xfacets_same( null, $capture['final'], 'An unsent attempt has a final body.' );
	xfacets_true( is_string( $capture['filtered'] ), 'The prepared but unsent body was not kept apart.' );
	xfacets_same( false, $capture['customized'], 'An unfiltered unsent body was reported as customized.' );
	xfacets_same( null, $capture['execution']['request_id'], 'The previous request ID was attributed to an unsent attempt.' );
	xfacets_same( null, $capture['execution']['error']['request_id'], 'The error carried a stale request ID.' );
	xfacets_true( is_string( $capture['generated'] ), 'The generated body was lost.' );
};

$tests['wordpress_configured_listing_shows_a_generated_only_body'] = static function (): void {
	xf_debug_reset();
	$req = xf_debug_request();
	XFacets_Query_Debugger::begin( $req );
	$builder = new XFacets_Product_Query_Builder( new XF_Debug_Config(), new XF_Debug_Config() );
	add_filter( 'xfacets_search_query_dsl', static fn() => array( 'size' => 0 ) );
	XFacets_Query_Debugger::generated( $req, $builder->generate_query_dsl_body( $req ) );
	XFacets_Query_Debugger::finish( $req, xf_debug_wordpress_result( array( 5, 6 ) ), 'filter_mode_wordpress', null );
	$capture = XFacets_Query_Debugger::export_displayed()['capture'];

	xfacets_same( 'wordpress_configured', $capture['execution']['path'], 'The configured WordPress engine was mislabeled.' );
	xfacets_same( null, $capture['final'], 'A WordPress listing claims a transmitted body.' );
	xfacets_true( false !== strpos( (string) $capture['generated'], '"from":12' ), 'The generated-only body is missing.' );
	xfacets_same( array(), $req->query_dsl_body, 'Generating the debugger body changed the request.' );
	xfacets_false( $req->query_dsl_customized, 'Generating the debugger body changed the customized flag.' );
};

$tests['nested_searches_keep_separate_captures_and_the_displayed_one_is_exported'] = static function (): void {
	xf_debug_reset();
	$sent    = array();
	$client  = xf_debug_client( xf_debug_transport( $sent, array( array( 'code' => 200, 'request_id' => 'gw-inner-0001', 'body' => xf_debug_search_response( array( 77 ) ) ), array( 'code' => 200, 'request_id' => 'gw-outer-0001', 'body' => xf_debug_search_response( array( 41 ) ) ) ) ) );
	$outer   = xf_debug_request();
	$inner   = xf_debug_request();
	$inner->search = null;
	$inner->query  = array();
	// The outer listing's hook triggers a nested search before its own transmission.
	add_filter(
		'xfacets_search_query_dsl',
		static function ( $body, $req ) use ( $inner, $client ) {
			static $nested = false;
			if ( ! $nested && '' !== $req->debugger_id ) {
				$nested = true;
				xf_debug_search( $inner, $client );
			}
			return $body;
		}
	);
	$result = xf_debug_search( $outer, $client );
	XFacets_Query_Debugger::displaying( $result, 'page' );
	$capture = XFacets_Query_Debugger::export_displayed()['capture'];

	xfacets_same( 'gw-outer-0001', $capture['execution']['request_id'], 'The nested search overwrote the displayed capture.' );
	xfacets_same( array( 41 ), $capture['result']['ids'], 'The displayed capture has the nested result.' );
	xfacets_true( false !== strpos( $capture['final'], 'blue shirt' ), 'The displayed capture holds the nested body.' );
	xfacets_same( 'page', $capture['surface'], 'The displayed surface was lost.' );
	xfacets_count( 2, $sent, 'Both searches were not sent once each.' );
};

$tests['rendering_evidence_belongs_to_the_displayed_listing_only'] = static function (): void {
	xf_debug_reset();
	$sent   = array();
	$client = xf_debug_client( xf_debug_transport( $sent, array( array( 'code' => 200, 'body' => xf_debug_search_response( array( 41, 42, 43 ) ) ) ) ) );
	$result = xf_debug_search( xf_debug_request(), $client );
	XFacets_Query_Debugger::displaying( $result, 'rest' );
	foreach ( array( 41, 42, 43, 99 ) as $id ) {
		$GLOBALS['xf_loop_post'] = $id;
		XFacets_Query_Debugger::observe_loop_item();
		if ( 42 !== $id ) {
			$GLOBALS['product'] = new class( $id ) {
				private int $id;
				public function __construct( int $id ) { $this->id = $id; }
				public function get_id(): int { return $this->id; }
			};
			XFacets_Query_Debugger::observe_rendered_item();
		}
	}
	$render = XFacets_Query_Debugger::export_result( $result )['capture']['render'];

	xfacets_true( $render['observed'], 'Rendering was not observed.' );
	xfacets_same( array( 41, 42, 43 ), $render['loop_ids'], 'A product outside the listing entered the loop evidence.' );
	xfacets_same( array( 41, 43 ), $render['rendered_ids'], 'The template-skipped product was recorded as rendered.' );

	// A later loop on the same page (a widget or upsells) is not evidence about the listing.
	XFacets_Query_Debugger::observe_loop_end();
	$GLOBALS['product'] = new class() { public function get_id(): int { return 42; } };
	XFacets_Query_Debugger::observe_rendered_item();
	xfacets_same( array( 41, 43 ), XFacets_Query_Debugger::export_result( $result )['capture']['render']['rendered_ids'], 'A later loop changed the rendering evidence.' );
};

$tests['receipts_are_signed_and_bound_to_user_session_form_assignment_and_ttl'] = static function (): void {
	xf_debug_reset();
	$sent    = array();
	$client  = xf_debug_client( xf_debug_transport( $sent, array( array( 'code' => 200, 'body' => xf_debug_search_response( array( 41 ) ) ) ) ) );
	$receipt = XFacets_Query_Debugger::export_result( xf_debug_search( xf_debug_request(), $client ) );

	xfacets_same( 'capture', XFacets_Query_Debugger::verify( $receipt['payload'], $receipt['proof'] )['kind'], 'A valid receipt was refused.' );
	xfacets_error( XFacets_Query_Debugger::verify( str_replace( '"path":"gateway"', '"path":"gatewax"', $receipt['payload'] ), $receipt['proof'] ), 'xfacets_debug_receipt_invalid', 'A tampered receipt was accepted.' );
	xfacets_error( XFacets_Query_Debugger::verify( $receipt['payload'], str_repeat( '0', 64 ) ), 'xfacets_debug_receipt_invalid', 'A forged proof was accepted.' );

	$GLOBALS['xf_user'] = 8;
	xfacets_error( XFacets_Query_Debugger::verify( $receipt['payload'], $receipt['proof'] ), 'xfacets_debug_receipt_foreign', 'Another administrator used the receipt.' );
	$GLOBALS['xf_user']    = 7;
	$GLOBALS['xf_session'] = 'session-b';
	xfacets_error( XFacets_Query_Debugger::verify( $receipt['payload'], $receipt['proof'] ), 'xfacets_debug_receipt_foreign', 'Another login session used the receipt.' );
	$GLOBALS['xf_session'] = 'session-a';
	$GLOBALS['xf_form']    = 13;
	xfacets_error( XFacets_Query_Debugger::verify( $receipt['payload'], $receipt['proof'] ), 'xfacets_debug_context_changed', 'A receipt survived a Filters change.' );
	$GLOBALS['xf_form'] = 12;
	$GLOBALS['xfacets_gateway_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ]['assignment_revision'] = 8;
	xfacets_error( XFacets_Query_Debugger::verify( $receipt['payload'], $receipt['proof'] ), 'xfacets_debug_context_changed', 'A receipt survived an assignment change.' );
	$GLOBALS['xfacets_gateway_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ]['assignment_revision'] = 7;

	$record            = json_decode( $receipt['payload'], true );
	$record['created'] = time() - XFacets_Query_Debugger::TTL - 1;
	$old               = XFacets_Query_Debugger::seal( $record );
	xfacets_error( XFacets_Query_Debugger::verify( $old['payload'], $old['proof'] ), 'xfacets_debug_receipt_expired', 'An expired receipt was accepted.' );

	// A fresh experiment cannot keep an old capture's context alive.
	$record['created']        = time();
	$record['origin_created'] = time() - XFacets_Query_Debugger::LINEAGE_TTL - 1;
	$chained                  = XFacets_Query_Debugger::seal( $record );
	xfacets_error( XFacets_Query_Debugger::verify( $chained['payload'], $chained['proof'] ), 'xfacets_debug_receipt_expired', 'A chained experiment outlived its lineage.' );
};

$tests['an_oversized_capture_is_unavailable_never_shortened'] = static function (): void {
	xf_debug_reset();
	$record = array( 'kind' => 'capture', 'id' => 'x', 'execution' => array( 'path' => 'gateway' ), 'final' => str_repeat( 'a', XFacets_Query_Debugger::MAX_RECEIPT_BYTES ) );
	$sealed = XFacets_Query_Debugger::seal( $record );

	xfacets_same( null, $sealed['payload'], 'An oversized capture was carried.' );
	xfacets_same( null, $sealed['proof'], 'An oversized capture was signed.' );
	xfacets_same( 'too_large', $sealed['capture']['unavailable'], 'An oversized capture was not reported as unavailable.' );
	xfacets_false( isset( $sealed['capture']['final'] ), 'A shortened body was exposed.' );
};

$tests['captures_are_bounded_per_request'] = static function (): void {
	xf_debug_reset();
	for ( $i = 0; $i < XFacets_Query_Debugger::MAX_CAPTURES + 3; $i++ ) {
		$req = new XFacets_Cache_Server_Req();
		XFacets_Query_Debugger::begin( $req );
		$last = $req;
	}
	xfacets_same( '', $last->debugger_id, 'Captures were not bounded.' );
};

$tests['the_client_does_not_return_a_debug_reply_received_after_its_budget'] = static function (): void {
	xf_debug_reset();
	$events    = array();
	$transport = static function ( $url, $args ) {
		usleep( 120000 );
		return array( 'response' => array( 'code' => 200 ), 'headers' => array( 'x-xfacets-request-id' => 'gw-late-00001' ), 'body' => json_encode( xf_debug_search_response( array( 41 ) ) ) );
	};
	$client = xf_debug_client( $transport );
	$client->observe_search( static function ( string $event, array $data ) use ( &$events ) { $events[ $event ] = $data; } );
	xfacets_error( $client->debug_search( array( 'size' => 1 ), 'en', 0.05 ), 'xfacets_gateway_debug_budget', 'A late debug reply was returned as a result.' );
	xfacets_same( array( 'gw-late-00001', 200 ), array( $events['received']['request_id'], $events['received']['status'] ), 'The late transmission was not observed.' );
	xfacets_true( is_array( $client->debug_search( array( 'size' => 1 ), 'en', 5.0 ) ), 'A reply within the budget was refused.' );
};

$tests['the_slot_label_is_the_assignment_display_label_and_not_part_of_the_binding'] = static function (): void {
	xf_debug_reset();
	$main = XFacets_Query_Debugger::context();
	$GLOBALS['xfacets_gateway_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ] = array_merge(
		$GLOBALS['xfacets_gateway_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ],
		array( 'slot' => 2, 'role' => 'secondary', 'label' => 'Staging copy', 'product_index' => 'xfs-516-slot-2-products', 'analytics_index' => null, 'analytics_eligible' => false )
	);
	$other = XFacets_Query_Debugger::context();
	xfacets_same( array( 1, 'Main' ), array( $main['slot'], $main['slot_label'] ), 'The Main assignment label was not used.' );
	xfacets_same( array( 2, 'Staging copy' ), array( $other['slot'], $other['slot_label'] ), 'Another slot was not shown with its own label.' );
	xfacets_false( false !== strpos( json_encode( $other ), 'xfs-516' ), 'A physical index name reached the context.' );

	$GLOBALS['xfacets_gateway_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ]['label'] = 'Renamed';
	$GLOBALS['xfacets_gateway_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ]['slot']  = 2;
	xfacets_same( $other['binding'], XFacets_Query_Debugger::context()['binding'], 'The display label changed the receipt binding.' );

	unset( $GLOBALS['xfacets_gateway_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ] );
	$none = XFacets_Query_Debugger::context();
	xfacets_same( array( null, '' ), array( $none['slot'], $none['slot_label'] ), 'A missing assignment was given a slot or label.' );
};

xfacets_run( $tests, 'Query Debugger capture' );

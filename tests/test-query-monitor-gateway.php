<?php
/**
 * Query Monitor diagnostics at the managed search seam: what one storefront search through the
 * real query builder, transport selector, product adapter and gateway client records for the
 * panel, over a recording HTTP transport.
 *
 * The panel and report tests feed `record_elasticsearch()` directly. This file proves the
 * managed path actually calls it: request-wide counts, blocking time, Elasticsearch "took" and
 * transport overhead are only real when the gateway search itself is recorded.
 *
 * Run with: php tests/test-query-monitor-gateway.php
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
$GLOBALS['xf_uuid']                    = 0;
$GLOBALS['xf_can_view_qm']             = true;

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
function get_current_user_id() { return 7; }
function wp_get_session_token() { return 'session-a'; }
function xfacets_get_site_filter_form_id() { return 12; }
function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
function wp_doing_ajax() { return false; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['xf_filters'][ $hook ][] = $callback; }
function has_filter( $hook ) { return ! empty( $GLOBALS['xf_filters'][ $hook ] ); }
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['xf_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function xfacets_get_current_catalog_language_context() {
	return array( 'language' => 'en', 'locale' => 'en_US' );
}
function current_user_can( $capability ) {
	return 'view_query_monitor' === $capability && ! empty( $GLOBALS['xf_can_view_qm'] );
}
/** The plugin singleton, as far as the query builder reaches into it. */
function xfacets() {
	return $GLOBALS['xf_plugin'];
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
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-product-transport-selector.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-query-debugger.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostic-event.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostics.php';
require_once __DIR__ . '/lib/class-query-monitor-stubs.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Debug\XFacets_Search_Diagnostics;
use XFacets\Indexables\XFacets_Index_Slot_Assignment;
use XFacets\Indexables\XFacets_Product_Query_Builder;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;

const XF_NOW   = 1700000000;
const XF_TOKEN = 'header.payload.signature';

/** Facet double with the getters the builder and the diagnostics summary read. */
final class XF_Seam_Facet {
	public $selected_values;
	public $selected_values_excluded = array();
	private string $slug;

	public function __construct( string $slug, array $include ) {
		$this->slug            = $slug;
		$this->selected_values = $include;
	}
	public function get_slug(): string { return $this->slug; }
	public function get_title(): string { return ucfirst( $this->slug ); }
	public function get_type(): string { return 'refinement-list'; }
}

/** Search configuration double: the builder only assembles an already mapped request. */
final class XF_Seam_Config {}

/** Control plane that must never be contacted: the entitlement is already cached. */
final class XF_Seam_Control_Plane {
	public function issue_gateway_entitlement( $assignment ) {
		return new WP_Error( 'unexpected', 'The control plane was contacted.' );
	}
}

/** The wiring `XFacets::includes()` builds, over a recording HTTP transport. */
final class XF_Seam_Plugin {
	public $gateway_client;
	public $gateway_product_adapter;
	public $product_transport;

	public function __construct( XFacets_Gateway_Client $client ) {
		$this->gateway_client          = $client;
		$this->gateway_product_adapter = new XFacets_Gateway_Product_Adapter( $client );
		$this->product_transport       = new XFacets_Product_Transport_Selector( $client, $this->gateway_product_adapter );
	}
}

function xf_seam_reset( bool $debugger = false, bool $query_monitor = true ): void {
	// Query Monitor is declared from the first test that needs it on; it cannot be undeclared.
	if ( $query_monitor ) {
		xfacets_declare_query_monitor_stubs();
	}
	$GLOBALS['xfacets_gateway_options']    = array(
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
			'token'                       => XF_TOKEN,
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
	$GLOBALS['xf_filters']     = array();
	$GLOBALS['xf_uuid']        = 0;
	$GLOBALS['xf_can_view_qm'] = true;
	XFacets_Query_Debugger::reset();
	XFacets_Query_Debugger::set_gate( static fn() => $debugger );
}

/** A gateway search envelope in the exact v1 shape. */
function xf_seam_response( array $ids, int $took = 3 ): array {
	return array(
		'api_version'            => 1,
		'query_contract_version' => 1,
		'mapping_version'        => 'products-v1',
		'slot'                   => 1,
		'language'               => 'en',
		'result'                 => array(
			'took'         => $took,
			'timed_out'    => false,
			'hits'         => array(
				'total' => array( 'relation' => 'eq', 'value' => count( $ids ) ),
				'hits'  => array_map( static fn( $id ) => array( '_source' => array( 'post_id' => $id ) ), $ids ),
			),
			'aggregations' => array(),
		),
	);
}

/** Recording HTTP transport: answers from a queue and keeps the exact transmitted bodies. */
function xf_seam_transport( array &$sent, array $answers ): callable {
	return static function ( $url, $args ) use ( &$sent, &$answers ) {
		$sent[] = $args['body'];
		$answer = array_shift( $answers );
		if ( $answer instanceof Closure ) {
			$answer = $answer();
		}
		if ( $answer instanceof WP_Error ) {
			return $answer;
		}
		return array(
			'response' => array( 'code' => $answer['code'] ),
			'headers'  => array( 'x-xfacets-request-id' => 'gw-request-0001' ),
			'body'     => json_encode( $answer['body'] ),
		);
	};
}

function xf_seam_request(): XFacets_Cache_Server_Req {
	$req          = new XFacets_Cache_Server_Req();
	$req->offset  = 0;
	$req->limit   = 12;
	$req->sort    = 'price-asc';
	$req->search  = 'blue shirt';
	$req->fields  = 'ids';
	$req->facets  = array( new XF_Seam_Facet( 'color', array( 'blue' ) ) );
	$req->filter  = array( 'bool' => array( 'must' => array( 'color' => array( 'terms' => array( 'post_tax.pa_color.slug' => array( 'blue' ) ) ) ) ) );
	$req->query   = array( 'multi_match' => array( 'query' => 'blue shirt', 'fields' => array( 'post_title^5' ) ) );
	$req->aggs    = array();
	return $req;
}

/**
 * One storefront search the way the datastore runs the managed attempt: open a correlation
 * context, start a debugger capture when enabled, and let the query builder do the rest.
 *
 * @return array{result: mixed, id: string, diagnostics: XFacets_Search_Diagnostics, client: XFacets_Gateway_Client, request: XFacets_Cache_Server_Req}
 */
function xf_seam_search( array &$sent, array $answers, ?bool $qm_enabled = true ): array {
	$client                = new XFacets_Gateway_Client( xf_seam_transport( $sent, $answers ), new XF_Seam_Control_Plane(), static fn() => XF_NOW, true );
	$GLOBALS['xf_plugin'] = new XF_Seam_Plugin( $client );

	$diagnostics = new XFacets_Search_Diagnostics();
	if ( null !== $qm_enabled ) {
		$diagnostics->set_enabled( $qm_enabled );
	}
	XFacets_Search_Diagnostics::set_instance( $diagnostics );

	return xf_seam_run( $diagnostics, $client );
}

/** Run one more search on the current wiring, sharing the request's diagnostics. */
function xf_seam_run( XFacets_Search_Diagnostics $diagnostics, XFacets_Gateway_Client $client ): array {
	$req = xf_seam_request();
	$id  = $diagnostics->new_id();
	$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search', 'force_wp' => false ) );
	XFacets_Query_Debugger::begin( $req );

	$builder = new XFacets_Product_Query_Builder( new XF_Seam_Config(), new XF_Seam_Config() );
	$result  = $builder->query( $req, $id );

	return array( 'result' => $result, 'id' => $id, 'diagnostics' => $diagnostics, 'client' => $client, 'request' => $req );
}

/** Everything Query Monitor could render or export for the request, as one string. */
function xf_seam_outputs( XFacets_Search_Diagnostics $diagnostics ): string {
	return var_export( $diagnostics->events(), true )
		. var_export( $diagnostics->headers_summary(), true )
		. (string) json_encode( $diagnostics->report() );
}

$tests = array();

$tests['query_monitor_absent_records_nothing_and_debugger_still_captures'] = static function (): void {
	xfacets_false( class_exists( 'QM_Collectors' ), 'This test must run before Query Monitor is declared.' );
	xf_seam_reset( true, false );
	$sent = array();
	$run  = xf_seam_search( $sent, array( array( 'code' => 200, 'body' => xf_seam_response( array( 41 ), 4 ) ) ), null );

	xfacets_same( array(), $run['diagnostics']->events(), 'A search was recorded without Query Monitor.' );
	xfacets_same( array( 41 ), array_column( $run['result']->items, 'post_id' ), 'No Query Monitor changed the result.' );

	XFacets_Query_Debugger::finish( $run['request'], $run['result'], 'none', null );
	$capture = XFacets_Query_Debugger::export_result( $run['result'] )['capture'] ?? null;
	xfacets_true( is_array( $capture ), 'The debugger depends on Query Monitor.' );
	xfacets_same( 4, $capture['execution']['took_ms'], 'The debugger lost "took" without Query Monitor.' );
	xfacets_true( false !== strpos( $sent[0], '"body":' . $capture['final'] . ',' ), 'The debugger final body is not the transmitted body.' );
	xfacets_same( null, $run['client']->observe_search( null ), 'An observer was left on the gateway client.' );
};

$tests['managed_search_records_one_bounded_elasticsearch_event'] = static function (): void {
	xf_seam_reset();
	$sent = array();
	$run  = xf_seam_search( $sent, array( array( 'code' => 200, 'body' => xf_seam_response( array( 41, 42 ), 3 ) ) ) );

	xfacets_false( is_wp_error( $run['result'] ), 'The managed search failed.' );
	xfacets_count( 1, $sent, 'The search was not sent exactly once.' );

	$events = $run['diagnostics']->events();
	xfacets_count( 1, $events, 'A managed search did not record exactly one Query Monitor event.' );

	$event = $events[0];
	xfacets_same( 'elasticsearch', $event['engine'], 'The managed search was not recorded as Elasticsearch.' );
	xfacets_same( $run['id'], $event['id'], 'The event lost the datastore correlation id.' );
	xfacets_same( 'success', $event['status'], 'A successful managed search is not a success.' );
	xfacets_same( 200, $event['http_status'], 'The gateway HTTP status was not recorded.' );
	xfacets_same( 2, $event['hits_total'], 'The result count was not recorded.' );
	xfacets_same(
		strlen( (string) json_encode( xf_seam_response( array( 41, 42 ), 3 ) ) ),
		$event['response_summary']['response_bytes'] ?? null,
		'The gateway response size was not recorded.'
	);
	xfacets_same( 3.0, $event['elasticsearch_took_ms'], 'Elasticsearch "took" was not recorded.' );
	xfacets_true( $event['duration_ms'] > 0.0, 'The blocking time of the gateway call was not measured.' );
	xfacets_same(
		round( max( 0.0, $event['duration_ms'] - 3.0 ), 2 ),
		$event['transport_overhead_ms'],
		'Transport overhead is not blocking time minus "took".'
	);
	xfacets_same( 12, $event['request_summary']['limit'] ?? null, 'The request summary was not recorded.' );
	xfacets_same( array(), $event['request_body'], 'Query Monitor kept the Query DSL body.' );

	$summary = $run['diagnostics']->summary();
	xfacets_same( 1, $summary['elasticsearch'], 'The request-wide Elasticsearch count is wrong.' );
	xfacets_same( 3.0, $summary['elasticsearch_took_ms'], 'The request-wide Elasticsearch time is wrong.' );

	$output = xf_seam_outputs( $run['diagnostics'] );
	xfacets_false( false !== strpos( $output, 'multi_match' ), 'Query DSL reached a Query Monitor output.' );
	xfacets_false( false !== strpos( $output, XF_TOKEN ), 'The gateway entitlement token reached a Query Monitor output.' );
	xfacets_false( false !== strpos( $output, 'xfs-516' ), 'A physical index name reached a Query Monitor output.' );
};

$tests['transmitted_body_size_is_kept_without_the_body'] = static function (): void {
	// The size is the only trace of the body Query Monitor keeps: it explains a slow request
	// without duplicating the debugger's exact capture.
	xf_seam_reset();
	$sent = array();
	$run  = xf_seam_search( $sent, array( array( 'code' => 200, 'body' => xf_seam_response( array( 41 ) ) ) ) );
	$event = $run['diagnostics']->events()[0] ?? array();

	// Re-encoded from the transmitted envelope the way the gateway client encodes it.
	$transmitted = json_decode( $sent[0] )->body;

	xfacets_same(
		strlen( (string) json_encode( $transmitted, XFacets_Query_Debugger::JSON_FLAGS ) ),
		$event['request_summary']['request_body_bytes'] ?? null,
		'The transmitted query body size was not recorded.'
	);
	xfacets_same( true, $event['request_summary']['managed_request_sent'] ?? null, 'A transmitted search was not marked as sent.' );
	xfacets_same( array(), $event['request_body'] ?? null, 'Query Monitor kept the Query DSL body.' );
};

$tests['gateway_http_failure_is_recorded_as_an_incident'] = static function (): void {
	xf_seam_reset();
	$sent = array();
	$run  = xf_seam_search( $sent, array( array( 'code' => 503, 'body' => array( 'error' => array( 'code' => 'unavailable' ) ) ) ) );

	xfacets_true( is_wp_error( $run['result'] ), 'A gateway 503 did not fail the managed attempt.' );

	$events = $run['diagnostics']->events();
	xfacets_count( 1, $events, 'A failed managed search was not recorded.' );
	xfacets_same( 'elasticsearch', $events[0]['engine'], 'The failed attempt was not recorded as Elasticsearch.' );
	xfacets_same( 'error', $events[0]['status'], 'A gateway 503 is not an incident.' );
	xfacets_same( 503, $events[0]['http_status'], 'The gateway HTTP status was not recorded.' );
	xfacets_true( $run['diagnostics']->summary()['has_incident'], 'A gateway 503 did not flag the panel.' );

	$run['diagnostics']->record_wordpress_fallback( $run['id'], array( 'duration_ms' => 10.0, 'reason' => 'es_http_error' ) );
	xfacets_same( 'es_http_error', $run['diagnostics']->events()[1]['fallback_reason'], 'The fallback lost the HTTP-error reason.' );
};

$tests['gateway_transport_failure_is_recorded_as_an_incident'] = static function (): void {
	xf_seam_reset();
	$sent = array();
	$run  = xf_seam_search( $sent, array( new WP_Error( 'http_request_failed', 'cURL error 28: timeout' ) ) );

	xfacets_true( is_wp_error( $run['result'] ), 'A transport failure did not fail the managed attempt.' );

	$events = $run['diagnostics']->events();
	xfacets_count( 1, $events, 'A transport failure was not recorded.' );
	xfacets_same( 'error', $events[0]['status'], 'A transport failure is not an incident.' );
	xfacets_same( 0, $events[0]['http_status'], 'A request without a response reported an HTTP status.' );
	xfacets_false( false !== strpos( xf_seam_outputs( $run['diagnostics'] ), 'cURL error' ), 'A raw transport error reached Query Monitor.' );
};

$tests['disabled_or_anonymous_requests_record_nothing_and_transmit_the_same_bytes'] = static function (): void {
	xf_seam_reset();
	$enabled_sent = array();
	xf_seam_search( $enabled_sent, array( array( 'code' => 200, 'body' => xf_seam_response( array( 41 ) ) ) ) );

	foreach ( array( 'disabled' => false, 'anonymous' => null ) as $case => $qm_enabled ) {
		xf_seam_reset();
		// Anonymous: Query Monitor is active, authorization is resolved from the user.
		$GLOBALS['xf_can_view_qm'] = false;

		$sent = array();
		$run  = xf_seam_search( $sent, array( array( 'code' => 200, 'body' => xf_seam_response( array( 41 ) ) ) ), $qm_enabled );

		xfacets_false( $run['diagnostics']->is_enabled(), $case . ': diagnostics were enabled.' );
		xfacets_same( array(), $run['diagnostics']->events(), $case . ': a search was recorded.' );
		xfacets_same( array(), $run['diagnostics']->headers_summary(), $case . ': diagnostic headers were produced.' );
		xfacets_same( $enabled_sent, $sent, $case . ': diagnostics changed the transmitted search.' );
		xfacets_same( null, $run['client']->observe_search( null ), $case . ': an observer was left on the gateway client.' );
		xfacets_same( array( 41 ), array_column( $run['result']->items, 'post_id' ), $case . ': diagnostics changed the result.' );
	}
};

$tests['query_debugger_and_query_monitor_both_see_the_same_search'] = static function (): void {
	// The product adapter installs the debugger's observer on the gateway client for the one
	// search it captures. Query Monitor must not lose the search on exactly those requests.
	xf_seam_reset( true );
	$sent = array();
	$run  = xf_seam_search( $sent, array( array( 'code' => 200, 'body' => xf_seam_response( array( 41, 42 ), 5 ) ) ) );

	$events = $run['diagnostics']->events();
	xfacets_count( 1, $events, 'An enabled Query Debugger hid the search from Query Monitor.' );
	xfacets_same( 5.0, $events[0]['elasticsearch_took_ms'], 'Query Monitor lost "took" on a debugger request.' );

	XFacets_Query_Debugger::finish( $run['request'], $run['result'], 'none', null );
	$capture = XFacets_Query_Debugger::export_result( $run['result'] )['capture'] ?? null;

	xfacets_true( is_array( $capture ), 'Query Monitor recording broke the debugger capture.' );
	xfacets_same( 5, $capture['execution']['took_ms'], 'The debugger lost "took".' );
	xfacets_true( false !== strpos( $sent[0], '"body":' . $capture['final'] . ',' ), 'The debugger final body is not the transmitted body.' );
	xfacets_same( null, $run['client']->observe_search( null ), 'An observer was left on the gateway client.' );
};

$tests['invalid_200_payload_is_recorded_with_its_actual_status'] = static function (): void {
	xf_seam_reset();
	$sent = array();
	$run  = xf_seam_search( $sent, array( array( 'code' => 200, 'body' => array( 'unexpected' => true ) ) ) );

	xfacets_true( is_wp_error( $run['result'] ), 'An unreadable 200 was accepted as a search result.' );

	$events = $run['diagnostics']->events();
	xfacets_count( 1, $events, 'An unreadable 200 was not recorded.' );
	xfacets_same( 'error', $events[0]['status'], 'An unreadable 200 is not an incident.' );
	xfacets_same( 200, $events[0]['http_status'], 'The actual HTTP status of an unreadable 200 was not recorded.' );
	xfacets_same( null, $events[0]['elasticsearch_took_ms'], 'An unreadable 200 reported Elasticsearch time.' );
	xfacets_same( 0, $events[0]['hits_total'], 'An unreadable 200 reported results.' );

	// The datastore only knows the gateway call failed without a status; the panel must still
	// tell the fallback's story with the precise reason the transport seam observed.
	$run['diagnostics']->record_wordpress_fallback( $run['id'], array( 'duration_ms' => 10.0, 'reason' => 'es_transport_error' ) );
	xfacets_same( 'es_payload_error', $run['diagnostics']->events()[1]['fallback_reason'], 'The fallback lost the payload-error reason.' );
};

$tests['preflight_failure_is_recorded_without_a_status_or_transmission'] = static function (): void {
	xf_seam_reset();
	// No cached entitlement, and the control plane refuses one: nothing can be sent.
	unset( $GLOBALS['xfacets_gateway_transients'][ XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT ] );
	$sent = array();
	$run  = xf_seam_search( $sent, array() );

	xfacets_true( is_wp_error( $run['result'] ), 'A search without an entitlement succeeded.' );
	xfacets_count( 0, $sent, 'A search was transmitted without an entitlement.' );

	$events = $run['diagnostics']->events();
	xfacets_count( 1, $events, 'A preflight failure was not recorded.' );
	xfacets_same( 'error', $events[0]['status'], 'A preflight failure is not an incident.' );
	xfacets_same( 0, $events[0]['http_status'], 'A search that was never sent reported an HTTP status.' );
	xfacets_same( false, $events[0]['request_summary']['managed_request_sent'] ?? null, 'An untransmitted search was marked as sent.' );
	xfacets_same( 0, $events[0]['request_summary']['request_body_bytes'] ?? null, 'An untransmitted search reported a body size.' );

	// A preflight failure is a transport failure: nothing reached the gateway.
	$run['diagnostics']->record_wordpress_fallback( $run['id'], array( 'duration_ms' => 10.0, 'reason' => 'es_transport_error' ) );
	xfacets_same( 'es_transport_error', $run['diagnostics']->events()[1]['fallback_reason'], 'A preflight failure was misclassified.' );
	xfacets_same( null, $run['client']->observe_search( null ), 'An observer was left on the gateway client.' );
};

$tests['nested_searches_keep_separate_events_and_restore_observers'] = static function (): void {
	// A second search started while the first one is in flight — the worst case for a single
	// observer slot on the client. Each search must keep its own status and timing.
	xf_seam_reset();
	$sent  = array();
	$inner = null;
	$run   = xf_seam_search(
		$sent,
		array(
			static function () use ( &$inner ) {
				$inner = xf_seam_run( XFacets_Search_Diagnostics::instance(), xfacets()->gateway_client );
				return array( 'code' => 200, 'body' => xf_seam_response( array( 41, 42 ), 7 ) );
			},
			array( 'code' => 503, 'body' => array( 'error' => array( 'code' => 'unavailable' ) ) ),
		)
	);

	xfacets_true( is_wp_error( $inner['result'] ), 'The inner search did not fail.' );
	xfacets_false( is_wp_error( $run['result'] ), 'The inner failure leaked into the outer search.' );

	$events = array_column( $run['diagnostics']->events(), null, 'id' );
	xfacets_count( 2, $events, 'Nested searches did not record one event each.' );
	xfacets_same( 503, $events[ $inner['id'] ]['http_status'] ?? null, 'The inner search lost its own status.' );
	xfacets_same( 'error', $events[ $inner['id'] ]['status'] ?? null, 'The inner search is not an incident.' );
	xfacets_same( 200, $events[ $run['id'] ]['http_status'] ?? null, 'The outer search took the inner status.' );
	xfacets_same( 7.0, $events[ $run['id'] ]['elasticsearch_took_ms'] ?? null, 'The outer search lost "took".' );
	xfacets_same( 'success', $events[ $run['id'] ]['status'] ?? null, 'The outer search inherited the inner incident.' );
	xfacets_same( null, $run['client']->observe_search( null ), 'An observer was left on the gateway client.' );
};

xfacets_run( $tests, 'Query Monitor gateway seam' );

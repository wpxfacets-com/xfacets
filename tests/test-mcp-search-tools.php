<?php
/**
 * Site MCP server, Elasticsearch tools (XFT-229): ability arguments, input and output schemas,
 * fixed error codes, truncation, engine/fallback mapping, the failure matrix through the gateway
 * client's transport seam, the per-user budget, the leak scan and the write/side-effect audit.
 *
 * Synthetic data only. The gateway client, the slot assignment, the readers, the envelope and the
 * rate limiter run for real; the gateway is a transport-seam fixture, the control plane a stub.
 * The products datastore is a double (its fallback chain has its own suites) that reports the
 * engine and fallback reason the real one would; facet builders are doubles that derive the field
 * from the facet source the way the real builders do (the real chain is checked on the demo).
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'XFacets_VERSION', '0.1.23' );
const XF_NOW = 1700000000;

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

final class WP_Term {
	public function __construct( public int $term_id, public string $slug, public string $name ) {}
}

final class WP_Post {
	public function __construct( public int $ID, public string $post_type, public string $post_status, public int $post_parent = 0 ) {}
}

class WC_Product {
	public function __construct( private string $visibility ) {}
	public function get_catalog_visibility(): string { return $this->visibility; }
}

$GLOBALS['xf_options']    = array();
$GLOBALS['xf_transients'] = array();
$GLOBALS['xf_writes']     = array();
$GLOBALS['xf_actions']    = array();
$GLOBALS['xf_filters']    = array();
$GLOBALS['xf_caps']       = array( 'xfacets_read_site_config' => true );
$GLOBALS['xf_terms']      = array( 21 => array( 'phones', 'Phones', 'en' ), 31 => array( 'telefone', 'Telefone', 'de' ) );
$GLOBALS['xf_posts']      = array( 41 => array( 'product', 'publish', 0, 'visible', 'en' ), 42 => array( 'product', 'draft', 0, 'visible', 'en' ), 43 => array( 'product_variation', 'publish', 41, 'visible', 'en' ), 44 => array( 'product', 'publish', 0, 'hidden', 'en' ), 45 => array( 'product', 'publish', 0, 'visible', 'de' ), 46 => array( 'page', 'publish', 0, 'visible', 'en' ) );

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['xf_filters'][ $hook ][ $priority ][] = $callback; return true; }
function remove_filter( $hook, $callback, $priority = 10 ) {
	foreach ( $GLOBALS['xf_filters'][ $hook ][ $priority ] ?? array() as $index => $registered ) {
		if ( $registered === $callback ) {
			unset( $GLOBALS['xf_filters'][ $hook ][ $priority ][ $index ] );
		}
	}
	if ( array() === ( $GLOBALS['xf_filters'][ $hook ][ $priority ] ?? null ) ) {
		unset( $GLOBALS['xf_filters'][ $hook ][ $priority ] );
	}
	if ( array() === ( $GLOBALS['xf_filters'][ $hook ] ?? null ) ) {
		unset( $GLOBALS['xf_filters'][ $hook ] );
	}
	return true;
}
function has_filter( $hook, $callback = false ) { return ! empty( $GLOBALS['xf_filters'][ $hook ] ); }
function apply_filters( $hook, $value, ...$args ) {
	$callbacks = $GLOBALS['xf_filters'][ $hook ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $priority ) {
		foreach ( $priority as $callback ) {
			$value = $callback( $value, ...$args );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) { $GLOBALS['xf_actions'][] = $hook; }
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
function wp_specialchars_decode( $value, $quotes = 0 ): string { return html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function current_user_can( $cap ): bool { return ! empty( $GLOBALS['xf_caps'][ $cap ] ); }
function get_current_user_id(): int { return 7; }
function wp_salt( $scheme = '' ) { return 'salt'; }
function wp_using_ext_object_cache() { return false; }
function wp_has_ability( $name ) { return true; }
function get_option( $name, $default = false ) { return $GLOBALS['xf_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['xf_writes'][] = 'option:' . $name; $GLOBALS['xf_options'][ $name ] = $value; return true; }
function add_option( $name, $value = '', $deprecated = '', $autoload = null ) { $GLOBALS['xf_writes'][] = 'option:' . $name; return true; }
function delete_option( $name ) { $GLOBALS['xf_writes'][] = 'delete:' . $name; return true; }
function get_transient( $key ) { return $GLOBALS['xf_transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['xf_writes'][] = 'transient:' . $key; $GLOBALS['xf_transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { $GLOBALS['xf_writes'][] = 'delete-transient:' . $key; unset( $GLOBALS['xf_transients'][ $key ] ); return true; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_remote_retrieve_response_code( $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $response ): string { return (string) ( $response['body'] ?? '' ); }
function wp_remote_retrieve_header( $response, $name ) { return ''; }
function wp_generate_uuid4(): string { return '11111111-2222-4333-8444-555555555555'; }
function get_term( $id, $taxonomy ) {
	$term = $GLOBALS['xf_terms'][ $id ] ?? null;
	return 'product_cat' === $taxonomy && $term ? new WP_Term( (int) $id, $term[0], $term[1] ) : null;
}
function get_post( $id ) {
	$post = $GLOBALS['xf_posts'][ $id ] ?? null;
	return $post ? new WP_Post( (int) $id, $post[0], $post[1], $post[2] ) : null;
}
function wc_get_product( $id ) { return isset( $GLOBALS['xf_posts'][ $id ] ) ? new WC_Product( $GLOBALS['xf_posts'][ $id ][3] ) : false; }
// A Polylang catalogue with English (default) and German.
function pll_languages_list( $args = array() ) { return 'locale' === ( $args['fields'] ?? '' ) ? array( 'en_US', 'de_DE' ) : array( 'en', 'de' ); }
function pll_get_post_language( $id, $field = 'slug' ) { return $GLOBALS['xf_posts'][ $id ][4] ?? false; }
function pll_get_term_language( $term_id, $field = 'slug' ) { return $GLOBALS['xf_terms'][ $term_id ][2] ?? false; }
function pll_default_language( $field = 'slug' ) { return 'en'; }
function pll_translate_string( $string, $language ) { return $string; }
function xfacets_get_default_filter_form_id() { return 84; }
function xfacets_get_filter_form( $id ) { return 84 === (int) $id ? $GLOBALS['xf_form'] : new XF_Form( 0, array() ); }
function xfacets_map_facet_source_value_to_key( $facet ) { return $facet->get_source_value(); }
function xfacets() { return $GLOBALS['xf_app']; }
function get_object_taxonomies( $type, $output = 'names' ) { return 'product' === $type ? $GLOBALS['xf_taxonomies'] : array(); }
function get_terms( $args ) {
	$GLOBALS['xf_term_queries'][] = $args;
	$names = array( 'red' => 'Red', 'blue' => '<b>Blue</b> &amp; navy ' . str_repeat( 'x', 90 ), 'acme' => 'Acme' );
	$terms = array();
	foreach ( (array) $args['slug'] as $slug ) {
		if ( isset( $names[ $slug ] ) ) {
			$terms[] = new WP_Term( 100 + count( $terms ), $slug, $names[ $slug ] );
		}
	}
	return $terms;
}
function xfacets_factory_create_query_builder( $type ) { return new XF_Query_Builder(); }
function xfacets_factory_create_indexable( $type ) { return new XF_Indexable(); }

final class XF_Query_Builder {
	public function get_catalog_visibility_filter_for_server() {
		return array( 'bool' => array( 'must' => array( array( 'term' => array( 'post_status' => 'publish' ) ) ), 'must_not' => array( array( 'terms' => array( 'post_tax.product_visibility.slug' => array( 'exclude-from-catalog', 'exclude-from-search' ) ) ) ) ) );
	}
}

/** The canonical document of product 41, with fields that must never reach an agent. */
final class XF_Indexable {
	public static array $calls = array();
	public function prepare_gateway_documents( $ids ) {
		self::$calls[] = $ids;
		return array(
			array(
				'id'       => 41,
				'document' => array(
					'post_id'    => 41,
					'post_title' => 'Secret Product Title',
					'post_tax'   => array(
						'product_cat'   => array( array( 'slug' => 'phones', 'term_taxonomy_id' => 9 ) ),
						'pa_color'      => array( array( 'slug' => 'red' ), array( 'slug' => 'blue' ) ),
						'product_brand' => array( array( 'slug' => 'acme' ) ),
						'product_visibility' => array( array( 'slug' => 'featured' ), array( 'slug' => 'rated-4' ), array( 'slug' => 'outofstock' ) ),
					),
					'meta'       => array( '_price' => array( array( 'raw' => '20.00', 'double' => 20.0 ) ), '_sku' => array( array( 'raw' => 'SKU-SECRET-1' ) ) ),
					'on_sale'    => true,
				),
			),
		);
	}
}

final class XF_Facet {
	public $values                   = array();
	public $selected_values          = array();
	public $selected_values_excluded = array();
	public function __construct( private array $row ) {}
	public function __call( $name, $args ) { return $this->row[ substr( $name, 4 ) ] ?? null; }
	public function set_selected_values_from_input( array $values, array $excluded = array() ): void { $this->selected_values = $values; }
	/** As the real facets: rows keyed by slug, a range as [min, max]. */
	public function set_facet_items( $res ): void {
		$this->values = $res->aggregations[ $this->row['slug'] ] ?? ( 'range' === $this->row['type'] ? array( 0, 0 ) : array() );
	}
}

final class XF_Form {
	public function __construct( private int $id, private array $facets ) {}
	public function get_id() { return $this->id; }
	public function get_facets() { return $this->facets; }
}

function xf_facet( int $order, string $slug, string $source, string $value, string $type = 'refinement-list' ): XF_Facet {
	return new XF_Facet( array( 'id' => $order, 'order' => $order, 'slug' => $slug, 'source' => $source, 'source_value' => $value, 'type' => $type, 'context_source_facet' => 0 ) );
}

final class XFacets_Facet_Usage_Report { const RANGES = array( 7, 30, 90 ); }

final class XFacets_Admin_Settings {
	public static string $mode = 'elastic-search';
	public static function get_settings() { return array( 'general' => array( 'product' => array( 'filter_mode' => self::$mode ) ) ); }
}

final class XFacets_Facet_Context {
	public static int $calls = 0;
	public static function resolve( array $facets ) { ++self::$calls; }
}

eval(
	'namespace XFacets\Enums;
	final class XFacets_Enum_Facet_Source { const TAXONOMY = "taxonomy"; const PRODUCT_ATTRIBUTE = "product_attribute"; const WOOCOMMERCE = "woocommerce"; const META = "meta"; }

	namespace XFacets\Models\Facets;
	final class XFacets_Refinement_List_Facet {
		private array $props = array();
		public function set_source( $value ) { $this->props["source"] = $value; }
		public function set_source_value( $value ) { $this->props["source_value"] = $value; }
		public function get_source() { return $this->props["source"] ?? ""; }
		public function get_source_value() { return $this->props["source_value"] ?? ""; }
		public function get_context_source_facet() { return 0; }
	}

	namespace XFacets\Indexables\Builders;
	/** Fields as the real builders derive them: post_tax.<taxonomy>.slug, meta.<key>.double, on_sale. */
	abstract class XFacets_Abstract_Facet_Builder {
		public function get_es_agg_options( $facet ): array { return array(); }
	}
	final class XF_Builder extends XFacets_Abstract_Facet_Builder {
		public function get_es_agg_field( $facet ): ?string {
			$source = $facet->get_source();
			if ( "taxonomy" === $source || "product_attribute" === $source ) { return "post_tax." . \xfacets_map_facet_source_value_to_key( $facet ) . ".slug"; }
			if ( "meta" === $source ) { return "meta." . $facet->get_source_value() . ".double"; }
			if ( "woocommerce" === $source ) { return $facet->get_source_value(); }
			return null;
		}
		public function build_es_filter( $facet ): array { return array( "terms" => array( "post_tax." . $facet->get_source_value() . ".slug" => $facet->selected_values ) ); }
	}
	/** The rating facet aggregates product_visibility, as the real rating builder does. */
	final class XFacets_Rating_Facet_Builder extends XFacets_Abstract_Facet_Builder {
		public function get_es_agg_field( $facet ): ?string { return "post_tax.product_visibility.slug"; }
	}
	final class XFacets_Facet_Builder_Registry {
		public static function resolve( $facet ) {
			if ( "woocommerce" === $facet->get_source() && "rating" === $facet->get_source_value() ) { return new XFacets_Rating_Facet_Builder(); }
			return "search" === $facet->get_source() ? null : new XF_Builder();
		}
	}

	namespace XFacets\Models;
	/** The storefront keyword normalizer (its own suite covers it), as it behaves for these inputs. */
	final class XFacets_Page_Facets {
		public static function normalize_search_text( string $raw ): ?string {
			$search = preg_replace( "/\\s+/u", " ", trim( strip_tags( $raw ) ) );
			return "" === $search ? null : mb_substr( $search, 0, 100 );
		}
	}

	namespace XFacets\Datastores;
	/** Records what it was asked and answers as configured; emits the transmission events. */
	final class XFacets_Products_Datastore {
		public static array $requests = array();
		public static array $events = array();
		public static $result;
		public function get_products( $req ) {
			self::$requests[] = array( "language" => \apply_filters( "xfacets_current_catalog_language", "ambient" ), "budget_log" => $req->record_budget_log, "limit" => $req->limit, "sort" => $req->sort, "search" => $req->search, "selected" => array_map( static fn( $f ) => $f->selected_values, $req->facets ) );
			$client = \xfacets()->gateway_client;
			$observer = $client->observe_search( null );
			$client->observe_search( $observer );
			foreach ( self::$events as $event ) {
				if ( is_callable( $observer ) ) { $observer( $event[0], $event[1] ); }
			}
			return self::$result;
		}
	}'
);

require_once dirname( __DIR__ ) . '/includes/search/xfacets-catalog-language.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-scope.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-rest-traffic-guard.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostic-event.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
// The assignment is read through the authoritative SQL barrier; bridge it to this file's option stubs.
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-client.php';
foreach ( array( 'site-input', 'site-overview-reader', 'gateway-status-projection', 'filter-config-reader', 'category-order-reader', 'synonym-state-reader', 'facet-count-reader', 'facet-candidate-reader', 'indexed-product-reader' ) as $file ) {
	require_once dirname( __DIR__ ) . '/includes/site-readers/class-xfacets-' . $file . '.php';
}
foreach ( array( 'settings', 'gate', 'access', 'envelope', 'rate-limiter', 'local-tools', 'search-tools', 'server' ) as $file ) {
	require_once dirname( __DIR__ ) . '/includes/mcp/class-xfacets-mcp-' . $file . '.php';
}
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Datastores\XFacets_Products_Datastore;
use XFacets\Indexables\XFacets_Index_Slot_Assignment;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

const XF_SEARCH_TOOLS = array( 'xfacets/get-facet-counts', 'xfacets/get-facet-candidates', 'xfacets/inspect-product' );

final class XF_Control_Plane {
	public int $calls = 0;
	public function issue_gateway_entitlement( $assignment ) {
		++$this->calls;
		return array( 'contract_version' => 3, 'token_type' => 'Bearer', 'expires_in' => 300, 'expires_at' => XF_NOW + 300, 'gateway_url' => 'https://es-example.wpxfacets.com', 'token' => 'header.payload.signature' );
	}
}

/** The gateway as a transport-seam fixture: one scenario for `/api/v1/search`, a valid status. */
final class XF_Gateway {
	public array $urls        = array();
	public array $bodies      = array();
	public string $scenario   = 'ok';
	public array $aggregations = array();
	public int $total         = 12;

	public function __invoke( string $url, array $args ) {
		$this->urls[] = $url;
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => XF_STATUS );
		}
		$payload        = json_decode( $args['body'], true );
		$this->bodies[] = $payload;
		switch ( $this->scenario ) {
			case 'down':
				return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to es-example.wpxfacets.com' );
			case '401':
			case '403':
			case '500':
				return array( 'response' => array( 'code' => (int) $this->scenario ), 'body' => json_encode( array( 'error' => array( 'code' => '500' === $this->scenario ? 'internal_error' : 'unauthorized', 'message' => 'raw gateway failure at https://es-example.wpxfacets.com with Bearer header.payload.signature' ) ) ) );
			case 'invalid':
				return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'api_version' => 1, 'result' => array( 'hits' => 'nope' ) ) ) );
		}
		$response = array(
			'api_version' => 1, 'query_contract_version' => 1, 'mapping_version' => 'products-v1', 'slot' => 1, 'language' => $payload['language'],
			'result'      => array( 'took' => 3, 'timed_out' => false, 'hits' => array( 'total' => array( 'relation' => 'eq', 'value' => $this->total ), 'hits' => array() ), 'aggregations' => $this->aggregations ),
		);
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	}
}

const XF_STATUS = '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false,"state":"connected","committed_manifest_searchable":true,"languages":[{"language":"de","analyzer_profile":"neutral","state":"empty","document_count":0},{"language":"en","analyzer_profile":"neutral","state":"connected","document_count":20}]},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true,"index_mode":"language_partitions_v1","committed_manifest_revision":11}';

function xf_assignment( string $mode = 'language_partitions_v1' ): array {
	return array(
		'schema_version' => 1, 'assignment_revision' => 7, 'cache_server_id' => 516, 'slot' => 1, 'role' => 'main', 'label' => 'Main',
		'product_index' => 'xfs-516-slot-1-products', 'analytics_index' => 'xfs-516-slot-1-products-search-analytics-v1', 'analytics_eligible' => true,
		'requires_full_sync' => false, 'index_mode' => $mode, 'committed_manifest_revision' => 'language_partitions_v1' === $mode ? 11 : null,
	);
}

function xf_capabilities( bool $query_dsl ): array {
	return array( 'cache_server_id' => 516, 'slot' => 1, 'revision' => 7, 'expires_at' => XF_NOW + 300, 'query_dsl_v1' => $query_dsl, 'suggestions' => true, 'suggestion_matches' => false );
}

function xf_reset(): void {
	$GLOBALS['xf_options']      = array( XFacets_Index_Slot_Assignment::OPTION_NAME => xf_assignment() );
	$GLOBALS['xf_transients']   = array( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT => xf_capabilities( true ) );
	$GLOBALS['xf_writes']       = array();
	$GLOBALS['xf_actions']      = array();
	$GLOBALS['xf_filters']      = array();
	$GLOBALS['xf_caps']         = array( 'xfacets_read_site_config' => true );
	$GLOBALS['xf_term_queries'] = array();
	$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
	XFacets_Index_Slot_Datastore::reset_memo();
	XFacets_Admin_Settings::$mode      = 'elastic-search';
	XFacets_Facet_Context::$calls      = 0;
	XF_Indexable::$calls               = array();
	XFacets_Products_Datastore::$requests = array();
	XFacets_Products_Datastore::$events   = array( array( 'sent', array( 'body' => '{}' ) ), array( 'received', array( 'status' => 200 ) ) );
	XFacets_Products_Datastore::$result   = xf_result( 'managed', 'none' );
	$GLOBALS['xf_form'] = new XF_Form(
		84,
		array(
			xf_facet( 5, 'on-sale', 'woocommerce', 'on_sale' ),
			xf_facet( 1, 'cat', 'taxonomy', 'product_cat' ),
			xf_facet( 2, 'search', 'search', '', 'search' ),
			xf_facet( 3, 'price', 'meta', '_price', 'range' ),
			xf_facet( 4, 'color', 'product_attribute', 'pa_color' ),
			xf_facet( 6, 'brand', 'taxonomy', 'product_brand' ),
		)
	);
	$GLOBALS['xf_taxonomies'] = array(
		'product_cat'        => (object) array( 'name' => 'product_cat', 'label' => 'Categories', 'public' => true ),
		'product_visibility' => (object) array( 'name' => 'product_visibility', 'label' => 'Visibility', 'public' => false ),
		'language'           => (object) array( 'name' => 'language', 'label' => 'Languages', 'public' => true ),
		'product_tag'        => (object) array( 'name' => 'product_tag', 'label' => 'Tags', 'public' => true ),
		'pa_color'           => (object) array( 'name' => 'pa_color', 'label' => 'Colour', 'public' => false ),
		'product_brand'      => (object) array( 'name' => 'product_brand', 'label' => '<i>Brands</i>', 'public' => true ),
		'internal_flags'     => (object) array( 'name' => 'internal_flags', 'label' => 'Internal', 'public' => false ),
	);
	$gateway = new XF_Gateway();
	$GLOBALS['xf_gateway'] = $gateway;
	$GLOBALS['xf_control'] = new XF_Control_Plane();
	$GLOBALS['xf_app']     = (object) array( 'gateway_client' => new XFacets_Gateway_Client( $gateway, $GLOBALS['xf_control'], static fn() => XF_NOW, true ) );
}

function xf_result( string $engine, string $reason ): XFacets_Cache_Server_Res {
	$res                         = new XFacets_Cache_Server_Res();
	$res->search_engine          = $engine;
	$res->search_fallback_reason = $reason;
	$res->count                  = 12;
	$res->count_rel              = 'managed' === $engine ? 'gte' : '';
	$res->items                  = array( 9001 );
	$res->aggregations           = array(
		'cat'     => array( 'phones' => array( 'slug' => 'phones', 'label' => 'Phones', 'count' => 12 ) ),
		'color'   => array( 'red' => array( 'slug' => 'red', 'label' => '<b>Red</b> &amp; wine', 'count' => 7 ), 'blue' => array( 'slug' => 'blue', 'label' => 'Blue', 'count' => 5 ) ),
		'price'   => array( 9.5, 120 ),
		'on-sale' => array( array( 'slug' => 'yes', 'label' => 'Yes', 'count' => 3 ) ),
	);
	return $res;
}

/** Inspect-product aggregations: the index has red but not blue, and the other facets match. */
function xf_product_aggregations(): array {
	return array(
		'f0' => array( 'buckets' => array( array( 'key' => 'phones', 'doc_count' => 1 ) ) ),
		'f1' => array( 'buckets' => array( array( 'key' => 20.0, 'doc_count' => 1 ) ) ),
		'f2' => array( 'buckets' => array( array( 'key' => 'red', 'doc_count' => 1 ) ) ),
		'f3' => array( 'buckets' => array( array( 'key' => 1, 'key_as_string' => 'true', 'doc_count' => 1 ) ) ),
		'f4' => array( 'buckets' => array( array( 'key' => 'acme', 'doc_count' => 1 ) ) ),
	);
}

/** Candidate aggregations for the three candidates (pa_color, product_brand, product_tag). */
function xf_candidate_aggregations(): array {
	return array(
		'c0_v' => array( 'buckets' => array( array( 'key' => 'red', 'doc_count' => 7 ), array( 'key' => 'blue', 'doc_count' => 5 ) ) ), 'c0_d' => array( 'value' => 2 ), 'c0_m' => array( 'doc_count' => 2 ),
		'c1_v' => array( 'buckets' => array( array( 'key' => 'acme', 'doc_count' => 12 ) ) ), 'c1_d' => array( 'value' => 1 ), 'c1_m' => array( 'doc_count' => 0 ),
		'c2_v' => array( 'buckets' => array() ), 'c2_d' => array( 'value' => 1500 ), 'c2_m' => array( 'doc_count' => 12 ),
	);
}

/** Execute one ability the way WordPress would after validating the input against its schema. */
function xf_call( string $name, array $input ) {
	$definition = XFacets_MCP_Server::definitions()[ $name ];
	$errors     = xf_schema_errors( $input, $definition['input_schema'] );
	if ( array() !== $errors ) {
		return new WP_Error( 'ability_invalid_input', implode( '; ', $errors ) );
	}
	xfacets_true( call_user_func( $definition['permission_callback'], $input ), 'The permission callback refused a capable user.' );
	$output = call_user_func( $definition['execute_callback'], $input );
	if ( ! is_wp_error( $output ) ) {
		xfacets_same( array(), xf_schema_errors( $output, $definition['output_schema'] ), $name . ' output does not match its output_schema.' );
		xfacets_same( array(), xf_schema_errors( json_decode( (string) json_encode( $output ), true ), $definition['output_schema'] ), $name . ' output does not survive JSON.' );
	}

	return $output;
}

/**
 * The JSON-schema subset the abilities declare: type (incl. lists), enum, required, properties,
 * additionalProperties (bool or schema), propertyNames, items, minItems, maxItems, minLength,
 * maxLength, pattern, minimum, maximum, maxProperties.
 *
 * @return string[] One line per violation.
 */
function xf_schema_errors( $value, array $schema, string $path = '$' ): array {
	$types = (array) ( $schema['type'] ?? array() );
	$match = array() === $types;
	foreach ( $types as $type ) {
		$match = $match || match ( $type ) {
			'object'  => is_array( $value ) && ( array() === $value || ! array_is_list( $value ) ),
			'array'   => is_array( $value ) && array_is_list( $value ),
			'string'  => is_string( $value ),
			'integer' => is_int( $value ),
			'number'  => is_int( $value ) || is_float( $value ),
			'boolean' => is_bool( $value ),
			'null'    => null === $value,
		};
	}
	if ( ! $match ) {
		return array( $path . ' is not ' . implode( '|', $types ) );
	}
	$errors = array();
	if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
		$errors[] = $path . ' is not in enum';
	}
	if ( is_string( $value ) ) {
		if ( isset( $schema['maxLength'] ) && mb_strlen( $value ) > $schema['maxLength'] ) {
			$errors[] = $path . ' is longer than ' . $schema['maxLength'];
		}
		if ( isset( $schema['minLength'] ) && mb_strlen( $value ) < $schema['minLength'] ) {
			$errors[] = $path . ' is shorter than ' . $schema['minLength'];
		}
		if ( isset( $schema['pattern'] ) && 1 !== preg_match( '/' . $schema['pattern'] . '/', $value ) ) {
			$errors[] = $path . ' does not match ' . $schema['pattern'];
		}
	}
	if ( is_int( $value ) || is_float( $value ) ) {
		if ( isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
			$errors[] = $path . ' is below ' . $schema['minimum'];
		}
		if ( isset( $schema['maximum'] ) && $value > $schema['maximum'] ) {
			$errors[] = $path . ' is above ' . $schema['maximum'];
		}
	}
	if ( is_array( $value ) && array_is_list( $value ) && in_array( 'array', $types, true ) ) {
		if ( ! isset( $schema['maxItems'] ) ) {
			$errors[] = $path . ' has no maxItems';
		} elseif ( count( $value ) > $schema['maxItems'] ) {
			$errors[] = $path . ' has more than ' . $schema['maxItems'] . ' items';
		}
		if ( isset( $schema['minItems'] ) && count( $value ) < $schema['minItems'] ) {
			$errors[] = $path . ' has fewer than ' . $schema['minItems'] . ' items';
		}
		foreach ( $value as $index => $item ) {
			$errors = array_merge( $errors, xf_schema_errors( $item, (array) ( $schema['items'] ?? array() ), $path . '[' . $index . ']' ) );
		}
	} elseif ( is_array( $value ) && in_array( 'object', $types, true ) ) {
		if ( isset( $schema['maxProperties'] ) && count( $value ) > $schema['maxProperties'] ) {
			$errors[] = $path . ' has too many properties';
		}
		foreach ( (array) ( $schema['required'] ?? array() ) as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				$errors[] = $path . '.' . $key . ' is required';
			}
		}
		foreach ( $value as $key => $item ) {
			if ( isset( $schema['propertyNames']['pattern'] ) && 1 !== preg_match( '/' . $schema['propertyNames']['pattern'] . '/', (string) $key ) ) {
				$errors[] = $path . '.' . $key . ' is not an allowed name';
			}
			if ( isset( $schema['properties'][ $key ] ) ) {
				$errors = array_merge( $errors, xf_schema_errors( $item, $schema['properties'][ $key ], $path . '.' . $key ) );
			} elseif ( is_array( $schema['additionalProperties'] ?? null ) ) {
				$errors = array_merge( $errors, xf_schema_errors( $item, $schema['additionalProperties'], $path . '.' . $key ) );
			} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
				$errors[] = $path . '.' . $key . ' is not allowed';
			}
		}
	}

	return $errors;
}

/**
 * AC6: keys and strings that must never reach an agent.
 *
 * @return string[] Findings.
 */
function xf_leaks( $value, string $path = '$' ): array {
	$keys     = array( '_source', '_index', '_id', 'token', 'bearer', 'gateway_url', 'url', 'nonce', 'licence_key', 'licence_secret', 'password', 'post_id', 'items', 'post_title', 'sku' );
	$patterns = array( '/xfs-\d+-slot-\d/', '/https?:\/\//', '/Bearer /', '/wpxfacets\.com/', '/header\.payload\.signature/', '/raw gateway failure/', '/Secret Product Title/', '/SKU-SECRET/', '/cURL error/', '/^9001$/' );
	$found    = array();
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			if ( in_array( strtolower( (string) $key ), $keys, true ) ) {
				$found[] = $path . '.' . $key;
			}
			$found = array_merge( $found, xf_leaks( $item, $path . '.' . $key ) );
		}
	} elseif ( is_string( $value ) || is_int( $value ) ) {
		foreach ( $patterns as $pattern ) {
			if ( 1 === preg_match( $pattern, (string) $value ) ) {
				$found[] = $path . ' matches ' . $pattern;
			}
		}
	}

	return $found;
}

/** Every tool, successfully and through every failure scenario. */
function xf_run_all(): array {
	$outputs = array();
	foreach ( array( 'ok', 'down', '401', '403', '500', 'invalid' ) as $scenario ) {
		$GLOBALS['xf_gateway']->scenario     = $scenario;
		$GLOBALS['xf_gateway']->aggregations = xf_candidate_aggregations();
		$outputs[ 'candidates-' . $scenario ] = xf_call( 'xfacets/get-facet-candidates', array( 'language' => 'en', 'category_id' => 21 ) );
		$GLOBALS['xf_gateway']->aggregations = xf_product_aggregations();
		$GLOBALS['xf_gateway']->total        = 1;
		$outputs[ 'product-' . $scenario ]    = xf_call( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 41 ) );
		$GLOBALS['xf_gateway']->total        = 12;
	}
	$outputs['counts'] = xf_call( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'filters' => array( 'color' => array( 'red' ) ), 'search' => 'phone' ) );
	XFacets_Products_Datastore::$result = xf_result( 'wordpress', 'es_http_error' );
	$outputs['counts-failed'] = xf_call( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21 ) );

	return $outputs;
}

$tests = array();

$tests['abilities_are_private_read_only_capability_gated_and_registered_with_the_server'] = static function (): void {
	xf_reset();
	$definitions = XFacets_MCP_Search_Tools::definitions();
	xfacets_same( XF_SEARCH_TOOLS, array_keys( $definitions ), 'The search tool set changed.' );
	foreach ( $definitions as $name => $args ) {
		xfacets_same( 'xfacets', $args['category'], $name . ' is outside the xfacets category.' );
		xfacets_same(
			array( 'show_in_rest' => false, 'mcp' => array( 'public' => false ), 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
			$args['meta'],
			$name . ' meta flags changed.'
		);
		xfacets_same( array( 'XFacets_MCP_Access', 'ability_permission' ), $args['permission_callback'], $name . ' has another permission callback.' );
		xfacets_same( array( 'object', false ), array( $args['input_schema']['type'], $args['input_schema']['additionalProperties'] ), $name . ' accepts unknown input properties.' );
		xfacets_same( array( 'object', false ), array( $args['output_schema']['type'], $args['output_schema']['additionalProperties'] ), $name . ' output is not a closed envelope.' );
		xfacets_same( array( 'object', false ), array( $args['output_schema']['properties']['data']['type'], $args['output_schema']['properties']['data']['additionalProperties'] ), $name . ' payload is not closed.' );
	}
	xfacets_same( 8, count( XFacets_MCP_Server::tool_names() ), 'The server does not carry eight tools.' );
	xfacets_same( XF_SEARCH_TOOLS, array_slice( XFacets_MCP_Server::tool_names(), 5 ), 'The search tools are not registered through the server.' );
	$GLOBALS['xf_caps'] = array( 'read' => true );
	xfacets_false( XFacets_MCP_Access::ability_permission(), 'A user without the capability passed the ability permission.' );
};

$tests['invalid_input_is_rejected_by_schema_or_fixed_codes_before_any_budget_or_gateway_use'] = static function (): void {
	xf_reset();
	$schema_cases = array(
		array( 'xfacets/get-facet-counts', array( 'language' => 'en' ) ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'index' => 'xfs-1-slot-1-products' ) ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'search' => str_repeat( 'a', 101 ) ) ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'filters' => array( 'Color' => array( 'red' ) ) ) ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'filters' => array( 'color' => array_fill( 0, 21, 'red' ) ) ) ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'filters' => array( 'color' => array( str_repeat( 'r', 101 ) ) ) ) ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'filters' => array_fill_keys( range( 'a', 'k' ), array( 'x' ) ) ) ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'query' => array( 'match_all' => array() ) ) ),
		array( 'xfacets/get-facet-candidates', array( 'language' => 'en', 'category_id' => 0 ) ),
		array( 'xfacets/get-facet-candidates', array( 'language' => 'en', 'category_id' => 21, 'field' => 'post_tax.pa_secret.slug' ) ),
		array( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 2147483648 ) ),
		array( 'xfacets/inspect-product', array( 'language' => 'EN', 'product_id' => 41 ) ),
		array( 'xfacets/inspect-product', array( 'product_id' => 41 ) ),
	);
	foreach ( $schema_cases as $case ) {
		xfacets_error( xf_call( $case[0], $case[1] ), 'ability_invalid_input', $case[0] . ' accepted ' . json_encode( $case[1] ) . '.' );
	}

	$domain_cases = array(
		array( 'xfacets/get-facet-counts', array( 'language' => 'fr', 'category_id' => 21 ), 'xfacets_site_unknown_language' ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 31 ), 'xfacets_site_unknown_category' ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'filters' => array( 'cat' => array( 'phones' ) ) ), 'xfacets_site_invalid_selection' ),
		array( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'filters' => array( 'unknown' => array( 'x' ) ) ), 'xfacets_site_invalid_selection' ),
		array( 'xfacets/get-facet-candidates', array( 'language' => 'de', 'category_id' => 21 ), 'xfacets_site_unknown_category' ),
		array( 'xfacets/get-facet-candidates', array( 'language' => 'en', 'category_id' => 999 ), 'xfacets_site_unknown_category' ),
		array( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 42 ), 'xfacets_site_unknown_product' ), // draft
		array( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 43 ), 'xfacets_site_unknown_product' ), // variation
		array( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 44 ), 'xfacets_site_unknown_product' ), // hidden
		array( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 45 ), 'xfacets_site_unknown_product' ), // other language
		array( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 46 ), 'xfacets_site_unknown_product' ), // not a product
		array( 'xfacets/inspect-product', array( 'language' => 'it', 'product_id' => 41 ), 'xfacets_site_unknown_language' ),
	);
	foreach ( $domain_cases as $case ) {
		$error = xf_call( $case[0], $case[1] );
		xfacets_error( $error, $case[2], $case[0] . ' did not refuse ' . json_encode( $case[1] ) . '.' );
	}

	// A form without a scope category facet cannot pin a category.
	$GLOBALS['xf_form'] = new XF_Form( 84, array( xf_facet( 1, 'color', 'product_attribute', 'pa_color' ) ) );
	xfacets_error( xf_call( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21 ) ), 'xfacets_site_no_category_facet', 'Counts ran without a category facet.' );
	xfacets_error( xf_call( 'xfacets/get-facet-candidates', array( 'language' => 'en', 'category_id' => 21 ) ), 'xfacets_site_no_category_facet', 'Candidates ran without a category facet.' );

	xfacets_same( array(), $GLOBALS['xf_gateway']->urls, 'Invalid input reached the gateway.' );
	xfacets_same( array(), XFacets_Products_Datastore::$requests, 'Invalid input reached the datastore.' );
	xfacets_same( array(), array_filter( $GLOBALS['xf_writes'], static fn( $write ) => str_starts_with( $write, 'transient:xfacets_rl_' ) ), 'Invalid input spent the budget.' );
};

$tests['facet_counts_run_the_storefront_query_in_the_requested_language_and_report_the_engine'] = static function (): void {
	xf_reset();
	add_filter( 'xfacets_current_catalog_language', static fn() => 'de', 10 );
	$out = xf_call( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21, 'filters' => array( 'color' => array( 'red' ) ), 'search' => "  big   <b>phone</b> " ) );
	$request = XFacets_Products_Datastore::$requests[0];
	xfacets_same( array( 'en', false, 1, 'relevance-desc', 'big phone' ), array( $request['language'], $request['budget_log'], $request['limit'], $request['sort'], $request['search'] ), 'The query ran in another language, recorded the budget log, asked for products or read the keyword differently.' );
	xfacets_same( array( 'phones' ), $request['selected']['cat'], 'The category was not pinned in the scope facet.' );
	xfacets_same( array( 'red' ), $request['selected']['color'], 'The selection was not applied.' );
	xfacets_same( array(), $GLOBALS['xf_form']->get_facets()[4]->selected_values, 'The form\'s own facet was changed instead of a copy.' );
	xfacets_same( 1, count( $GLOBALS['xf_filters']['xfacets_current_catalog_language'] ), 'The forced language filter was not removed.' );
	xfacets_same( array( 'gateway', 'managed', 'en', 12, 'gte', 'none' ), array( $out['source'], $out['engine'], $out['language'], $out['data']['total'], $out['data']['total_relation'], $out['data']['fallback_reason'] ), 'The managed result is not reported.' );
	xfacets_same( array( 'cat', 'search', 'price', 'color', 'on-sale', 'brand' ), array_column( $out['data']['facets'], 'slug' ), 'Facets are not in configured order.' );
	$color = $out['data']['facets'][3];
	xfacets_same( array( array( 'value' => 'red', 'label' => 'Red & wine', 'count' => 7 ), array( 'value' => 'blue', 'label' => 'Blue', 'count' => 5 ) ), $color['buckets'], 'Buckets are not plain value/label/count rows.' );
	xfacets_same( array( 'min' => 9.5, 'max' => 120 ), $out['data']['facets'][2]['range'], 'A range facet lost its bounds.' );
	xfacets_same( array( array(), null ), array( $out['data']['facets'][1]['buckets'], $out['data']['facets'][1]['range'] ), 'The search facet reported values.' );
	xfacets_same( array(), $out['warnings'], 'A clean managed result carries warnings.' );
	xfacets_false( str_contains( (string) json_encode( $out ), '9001' ), 'A product ID of the result was returned.' );

	// The storefront's page-request filter does not apply here, and the agent is told so.
	add_filter( 'xfacets_page_request', static fn( $request ) => $request );
	xfacets_same( array( 'page_request_filter_not_applied' ), xf_call( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21 ) )['warnings'], 'The page-request warning is missing.' );
};

$tests['facet_counts_map_every_engine_and_fallback_outcome'] = static function (): void {
	$cases = array(
		// [ engine, fallback, events, expected source, expected reason or warning ]
		array( 'wordpress', 'filter_mode_wordpress', array(), 'wordpress', 'filter_mode_wordpress', 'wordpress' ),
		array( 'wordpress', 'query_budget', array(), 'wordpress', 'query_budget', 'elastic-search' ),
		array( 'wordpress', 'es_http_error', array( array( 'sent', array() ), array( 'received', array( 'status' => 403 ) ) ), 'unavailable', 'gateway_rejected', 'elastic-search' ),
		array( 'wordpress', 'es_transport_error', array( array( 'sent', array() ), array( 'received', array( 'status' => 0 ) ) ), 'unavailable', 'gateway_unreachable', 'elastic-search' ),
		array( 'wordpress', 'es_transport_error', array( array( 'sent', array() ), array( 'received', array( 'status' => 200 ) ) ), 'unavailable', 'gateway_invalid_response', 'elastic-search' ),
		array( 'wordpress', 'es_payload_error', array( array( 'sent', array() ), array( 'received', array( 'status' => 200 ) ) ), 'unavailable', 'gateway_invalid_response', 'elastic-search' ),
		array( 'wordpress', 'es_transport_error', array(), 'unavailable', 'gateway_error', 'elastic-search' ),
	);
	foreach ( $cases as $case ) {
		xf_reset();
		XFacets_Admin_Settings::$mode         = $case[5];
		XFacets_Products_Datastore::$result   = xf_result( $case[0], $case[1] );
		XFacets_Products_Datastore::$events   = $case[2];
		$out = xf_call( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21 ) );
		xfacets_same( array( $case[3], 'wordpress', $case[1] ), array( $out['source'], $out['engine'], $out['data']['fallback_reason'] ), $case[1] . ' is reported wrongly.' );
		if ( 'unavailable' === $case[3] ) {
			xfacets_same( array( $case[4], array(), null, null ), array( $out['unavailable_reason'], $out['data']['facets'], $out['data']['total'], $out['data']['total_relation'] ), $case[1] . ' returned the WordPress fallback buckets as if they were the managed counts.' );
		} else {
			xfacets_same( array( array( $case[4] ), 12, 'eq' ), array( $out['warnings'], $out['data']['total'], $out['data']['total_relation'] ), $case[1] . ' lost its warning or the WordPress counts.' );
		}
	}

	// Refused before asking: no assignment (a stored legacy assignment is not a current one either),
	// no Query DSL contract, a status request that cannot reach the gateway.
	foreach ( array( 'missing_assignment', 'query_dsl_unavailable', 'gateway_unreachable' ) as $reason ) {
		xf_reset();
		if ( 'missing_assignment' === $reason ) {
			unset( $GLOBALS['xf_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ] );
		} elseif ( 'query_dsl_unavailable' === $reason ) {
			$GLOBALS['xf_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ] = xf_capabilities( false );
		} else {
			// No cached capability and the status request cannot reach the gateway.
			unset( $GLOBALS['xf_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ] );
			$GLOBALS['xf_app'] = (object) array( 'gateway_client' => new XFacets_Gateway_Client( static fn() => new WP_Error( 'http_request_failed', 'down' ), $GLOBALS['xf_control'], static fn() => XF_NOW, true ) );
		}
		XFacets_Index_Slot_Datastore::reset_memo();
		$out = xf_call( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21 ) );
		xfacets_same( array( 'unavailable', $reason, 'wordpress', 'es_transport_error' ), array( $out['source'], $out['unavailable_reason'], $out['engine'], $out['data']['fallback_reason'] ), $reason . ' was not reported before the query.' );
		xfacets_same( array(), XFacets_Products_Datastore::$requests, $reason . ' still ran the query and its WordPress fallback.' );
	}
};

$tests['candidates_measure_builder_fields_in_the_category_and_label_top_values'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_gateway']->aggregations = xf_candidate_aggregations();
	$out  = xf_call( 'xfacets/get-facet-candidates', array( 'language' => 'en', 'category_id' => 21 ) );
	$sent = $GLOBALS['xf_gateway']->bodies[0];
	xfacets_same( array( 'en', 0, true ), array( $sent['language'], $sent['body']['size'], $sent['body']['track_total_hits'] ), 'The candidate query is not aggregation-only in the requested partition.' );
	xfacets_false( isset( $sent['body']['_source'] ), 'The candidate query asked for _source.' );
	xfacets_same( array( 'terms' => array( 'post_tax.product_cat.slug' => array( 'phones' ) ) ), $sent['body']['query']['bool']['filter'][0], 'The category clause is not the scope facet builder\'s.' );
	xfacets_same( 'exclude-from-catalog', $sent['body']['query']['bool']['filter'][1]['bool']['must_not'][0]['terms']['post_tax.product_visibility.slug'][0], 'The catalogue visibility clause is missing.' );
	xfacets_same( 1, XFacets_Facet_Context::$calls, 'Descendant pins of the category were not resolved.' );
	xfacets_same(
		array( 'c0_v' => array( 'terms' => array( 'field' => 'post_tax.pa_color.slug', 'size' => 10 ) ), 'c0_d' => array( 'cardinality' => array( 'field' => 'post_tax.pa_color.slug', 'precision_threshold' => 1000 ) ), 'c0_m' => array( 'missing' => array( 'field' => 'post_tax.pa_color.slug' ) ) ),
		array_slice( $sent['body']['aggs'], 0, 3 ),
		'The aggregations are not the plan\'s terms/cardinality/missing triple.'
	);
	xfacets_same( array( 'pa_color', 'product_brand', 'product_tag' ), array_column( $out['data']['candidates'], 'taxonomy' ), 'Candidates are not the public and attribute taxonomies, sorted, minus the excluded ones.' );
	xfacets_same( array( 'gateway', 'managed', 12, false ), array( $out['source'], $out['engine'], $out['data']['products_in_category'], $out['truncated'] ), 'The candidate envelope is wrong.' );
	$color = $out['data']['candidates'][0];
	xfacets_same( array( true, 'color', 10, 0.833, 2, false ), array( $color['configured'], $color['facet_slug'], $color['products_with_value'], $color['coverage'], $color['distinct_values'], $color['distinct_values_approximate'] ), 'The colour candidate is measured wrongly.' );
	xfacets_same( array( 'value' => 'red', 'label' => 'Red', 'count' => 7 ), $color['top_values'][0], 'Top values lost their label.' );
	xfacets_same( 80, mb_strlen( $color['top_values'][1]['label'] ), 'A long term label was not capped at 80.' );
	xfacets_true( in_array( 'labels_truncated', $out['warnings'], true ), 'A cut label was not flagged.' );
	xfacets_same( 'en', $GLOBALS['xf_term_queries'][0]['lang'], 'Term labels were not read in the requested language.' );
	$tag = $out['data']['candidates'][2];
	xfacets_same( array( false, null, 0, 0.0, true, 'Brands' ), array( $tag['configured'], $tag['facet_slug'], $tag['products_with_value'], $tag['coverage'], $tag['distinct_values_approximate'], $out['data']['candidates'][1]['label'] ), 'An unused taxonomy is measured or labelled wrongly.' );

	// More than 30 candidates are cut and flagged; the body stays inside the gateway budget.
	for ( $i = 0; $i < 35; $i++ ) {
		$name                               = sprintf( 'pa_extra_%02d_with_a_long_name_x', $i );
		$GLOBALS['xf_taxonomies'][ $name ] = (object) array( 'name' => $name, 'label' => 'Extra ' . $i, 'public' => false );
	}
	$body   = XFacets_Facet_Candidate_Reader::body( array( 'term_id' => 21, 'slug' => 'phones', 'name' => 'Phones' ), XFacets_Facet_Count_Reader::form_facets() );
	$budget = XFacets_Query_DSL_Budget::check( $GLOBALS['xf_app']->gateway_client->encode_search_envelope( $body['body'], 'en' ) );
	xfacets_same( array( 30, true, 90, true ), array( count( $body['candidates'] ), $body['truncated'], count( $body['body']['aggs'] ), $budget['fits'] ), 'Thirty candidates are not cut, or do not fit the gateway budget.' );
	xfacets_true( $budget['metrics']['aggregations'] <= 90 && $budget['metrics']['depth'] < XFacets_Query_DSL_Budget::MAX_DEPTH, 'The candidate body is near a gateway bound.' );
};

$tests['inspect_product_compares_index_and_document_values_without_source'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_gateway']->aggregations = xf_product_aggregations();
	$GLOBALS['xf_gateway']->total        = 1;
	$out  = xf_call( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 41 ) );
	$sent = $GLOBALS['xf_gateway']->bodies[0];
	xfacets_same( array( 'term' => array( 'post_id' => 41 ) ), $sent['body']['query'], 'The product query is not one post_id term.' );
	xfacets_same( array( 0, true, false ), array( $sent['body']['size'], $sent['body']['track_total_hits'], isset( $sent['body']['_source'] ) ), 'The product query is not aggregation-only.' );
	xfacets_same( array( 'field' => 'meta._price.double', 'size' => 50 ), $sent['body']['aggs']['f1']['terms'], 'A facet field is not the builder\'s.' );
	xfacets_same( array( array( 41 ) ), XF_Indexable::$calls, 'The canonical document was not built for the product.' );
	xfacets_same( array( 'gateway', 'managed', true ), array( $out['source'], $out['engine'], $out['data']['indexed'] ), 'The product envelope is wrong.' );
	$rows = array_column( $out['data']['facets'], null, 'slug' );
	xfacets_same( array( 'cat', 'price', 'color', 'on-sale', 'brand' ), array_keys( $rows ), 'Facets without a field were inspected or the order changed.' );
	xfacets_same( array( 'wordpress_values' => array( 'blue', 'red' ), 'indexed_values' => array( 'red' ), 'match' => false ), array_diff_key( $rows['color'], array( 'slug' => 1 ) ), 'A stale value was not reported.' );
	xfacets_same( array( true, array( '20' ), true, array( 'true' ) ), array( $rows['price']['match'], $rows['price']['indexed_values'], $rows['on-sale']['match'], $rows['on-sale']['wordpress_values'] ), 'Numbers or booleans do not compare as the index stores them.' );

	$GLOBALS['xf_gateway']->total        = 0;
	$GLOBALS['xf_gateway']->aggregations = array_map( static fn() => array( 'buckets' => array() ), xf_product_aggregations() );
	$missing = xf_call( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 41 ) );
	xfacets_same( array( false, array(), false ), array( $missing['data']['indexed'], $missing['data']['facets'][2]['indexed_values'], $missing['data']['facets'][2]['match'] ), 'A product missing from the index is not reported.' );
};

$tests['inspect_product_compares_only_rating_terms_for_the_rating_facet'] = static function (): void {
	xf_reset();
	// The facet is recognised by its builder, whatever its slug.
	$GLOBALS['xf_form'] = new XF_Form( 84, array( xf_facet( 1, 'cat', 'taxonomy', 'product_cat' ), xf_facet( 2, 'stars', 'woocommerce', 'rating' ) ) );
	$GLOBALS['xf_gateway']->total        = 1;
	$GLOBALS['xf_gateway']->aggregations = array(
		'f0' => array( 'buckets' => array( array( 'key' => 'phones', 'doc_count' => 1 ) ) ),
		'f1' => array( 'buckets' => array( array( 'key' => 'featured', 'doc_count' => 1 ), array( 'key' => 'outofstock', 'doc_count' => 1 ), array( 'key' => 'rated-4', 'doc_count' => 1 ) ) ),
	);
	$out = xf_call( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 41 ) );
	xfacets_same( 'post_tax.product_visibility.slug', $GLOBALS['xf_gateway']->bodies[0]['body']['aggs']['f1']['terms']['field'], 'The rating facet does not aggregate its builder field.' );
	xfacets_same( array( 'slug' => 'stars', 'wordpress_values' => array( 'rated-4' ), 'indexed_values' => array( 'rated-4' ), 'match' => true ), $out['data']['facets'][1], 'Visibility terms leaked into the rating comparison.' );

	// A stale rating still shows as a mismatch, and only as rating terms.
	$GLOBALS['xf_gateway']->aggregations['f1']['buckets'][2]['key'] = 'rated-3';
	$stale = xf_call( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 41 ) );
	xfacets_same( array( array( 'rated-4' ), array( 'rated-3' ), false ), array( $stale['data']['facets'][1]['wordpress_values'], $stale['data']['facets'][1]['indexed_values'], $stale['data']['facets'][1]['match'] ), 'A stale rating is not reported.' );
	// Other facets keep every value.
	xfacets_same( array( 'phones' ), $stale['data']['facets'][0]['wordpress_values'], 'A non-rating facet was filtered.' );
};

$tests['gateway_failures_are_unavailable_with_fixed_reasons_never_zero_counts'] = static function (): void {
	$expected = array( 'down' => 'gateway_unreachable', '401' => 'gateway_rejected', '403' => 'gateway_rejected', '500' => 'gateway_rejected', 'invalid' => 'gateway_invalid_response' );
	foreach ( $expected as $scenario => $reason ) {
		xf_reset();
		$GLOBALS['xf_gateway']->scenario = (string) $scenario;
		$candidates = xf_call( 'xfacets/get-facet-candidates', array( 'language' => 'en', 'category_id' => 21 ) );
		$product    = xf_call( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 41 ) );
		xfacets_same( array( 'unavailable', $reason, null, array() ), array( $candidates['source'], $candidates['unavailable_reason'], $candidates['data']['products_in_category'], $candidates['data']['candidates'] ), "Candidates on $scenario." );
		xfacets_same( array( 'unavailable', $reason, null, array() ), array( $product['source'], $product['unavailable_reason'], $product['data']['indexed'], $product['data']['facets'] ), "Inspect on $scenario." );
	}

	// Refusals before transport: Query DSL contract off, no assignment, a stored legacy assignment, budget.
	$refusals = array(
		'query_dsl_unavailable'   => static function (): void { $GLOBALS['xf_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ] = xf_capabilities( false ); },
		'missing_assignment'      => static function (): void { unset( $GLOBALS['xf_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ] ); },
		'missing_assignment '     => static function (): void { $GLOBALS['xf_options'][ XFacets_Index_Slot_Assignment::OPTION_NAME ] = xf_assignment( 'legacy_v1' ); },
	);
	foreach ( $refusals as $reason => $arrange ) {
		xf_reset();
		$arrange();
		XFacets_Index_Slot_Datastore::reset_memo();
		$product = xf_call( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 41 ) );
		xfacets_same( array( 'unavailable', trim( $reason ) ), array( $product['source'], $product['unavailable_reason'] ), "Inspect did not report $reason." );
		xfacets_same( array(), $GLOBALS['xf_gateway']->bodies, "$reason still sent a search." );
	}

	xf_reset();
	$GLOBALS['xf_form'] = new XF_Form( 84, array_merge( array( xf_facet( 0, 'cat', 'taxonomy', 'product_cat' ) ), array_map( static fn( $i ) => xf_facet( $i, 'f' . $i, 'taxonomy', 'pa_f' . $i ), range( 1, 120 ) ) ) );
	$GLOBALS['xf_gateway']->aggregations = array_fill_keys( array_map( static fn( $i ) => 'f' . $i, range( 0, 63 ) ), array( 'buckets' => array() ) );
	$capped = XFacets_Indexed_Product_Reader::read( 41, 'en' );
	xfacets_same( array( 'gateway', 64, true, 64 ), array( $capped['source'], count( $capped['facets'] ), $capped['truncated'], count( $GLOBALS['xf_gateway']->bodies[0]['body']['aggs'] ) ), 'Over 64 facets are not capped before the query.' );
	$GLOBALS['xf_gateway']->bodies = array();
	xfacets_same( 'query_budget', XFacets_Facet_Candidate_Reader::error_reason( new WP_Error( XFacets_Query_DSL_Budget::ERROR_CODE, 'too big' ) ), 'A budget refusal is not query_budget.' );
	$huge = XFacets_Facet_Candidate_Reader::search( array( 'size' => 0, 'aggs' => array_fill_keys( array_map( static fn( $i ) => 'a' . $i, range( 1, 101 ) ), array( 'terms' => array( 'field' => 'f' ) ) ) ), 'en' );
	xfacets_same( 'query_budget', $huge, 'An over-budget body was not refused as query_budget.' );
	xfacets_same( array(), $GLOBALS['xf_gateway']->bodies, 'An over-budget body was sent.' );
};

$tests['the_per_user_budget_is_spent_once_per_call_and_refuses_call_n_plus_one'] = static function (): void {
	xf_reset();
	add_filter( 'xfacets_mcp_rate_limit', static fn() => array( 'limit' => 3 ) );
	$GLOBALS['xf_gateway']->aggregations = xf_candidate_aggregations();
	$first  = xf_call( 'xfacets/get-facet-counts', array( 'language' => 'en', 'category_id' => 21 ) );
	$second = xf_call( 'xfacets/get-facet-candidates', array( 'language' => 'en', 'category_id' => 21 ) );
	$GLOBALS['xf_gateway']->aggregations = xf_product_aggregations();
	$third  = xf_call( 'xfacets/inspect-product', array( 'language' => 'en', 'product_id' => 41 ) );
	xfacets_same( array( 'gateway', 'gateway', 'gateway' ), array( $first['source'], $second['source'], $third['source'] ), 'A call inside the budget was refused.' );
	$sent = count( $GLOBALS['xf_gateway']->bodies );
	foreach ( XF_SEARCH_TOOLS as $tool ) {
		$input   = 'xfacets/inspect-product' === $tool ? array( 'language' => 'en', 'product_id' => 41 ) : array( 'language' => 'en', 'category_id' => 21 );
		$refused = xf_call( $tool, $input );
		xfacets_same( array( 'unavailable', 'rate_limited' ), array( $refused['source'], $refused['unavailable_reason'] ), "$tool call N+1 was not refused." );
		xfacets_true( is_int( $refused['retry_after_s'] ) && 1 <= $refused['retry_after_s'] && 60 >= $refused['retry_after_s'], "$tool refusal has no retry_after_s." );
	}
	xfacets_same( array( $sent, 1 ), array( count( $GLOBALS['xf_gateway']->bodies ), count( XFacets_Products_Datastore::$requests ) ), 'A refused call still queried.' );
};

$tests['the_status_projection_fetches_through_the_seam_once_per_ttl'] = static function (): void {
	xf_reset();
	delete_transient( XFacets_Gateway_Status_Projection::TRANSIENT );
	$now   = XF_NOW;
	$clock = static function () use ( &$now ): int { return $now; };
	$client = $GLOBALS['xf_app']->gateway_client;
	$status = static fn() => count( array_filter( $GLOBALS['xf_gateway']->urls, static fn( $url ) => str_ends_with( $url, '/api/v1/status' ) ) );
	$first  = XFacets_Gateway_Status_Projection::get( $client, $clock );
	$now   += 59;
	$second = XFacets_Gateway_Status_Projection::get( $client, $clock );
	xfacets_same( array( 1, 'gateway', 'ready', 59 ), array( $status(), $first['source'], $first['status'], $second['cache_age_s'] ), 'The status was fetched more than once inside the TTL.' );
	$now += 1;
	XFacets_Gateway_Status_Projection::get( $client, $clock );
	xfacets_same( 2, $status(), 'An expired status was not fetched again.' );
};

$tests['no_output_leaks_infrastructure_identifiers_or_product_fields'] = static function (): void {
	xf_reset();
	foreach ( xf_run_all() as $name => $output ) {
		xfacets_same( array(), xf_leaks( $output ), $name . ' leaks.' );
	}
	xfacets_count( 5, xf_leaks( array( '_source' => array( 'post_title' => 'Secret Product Title' ), 'a' => 'https://es-example.wpxfacets.com' ) ), 'The leak scan misses a planted leak.' );
};

$tests['tools_write_only_allowlisted_transients_and_fire_no_storefront_side_effects'] = static function (): void {
	xf_reset();
	xf_run_all();
	$allowed = array( 'transient:' . XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT, 'transient:' . XFacets_Gateway_Client::CAPABILITIES_TRANSIENT, 'transient:' . XFacets_Gateway_Status_Projection::TRANSIENT );
	$writes  = array_values( array_filter( $GLOBALS['xf_writes'], static fn( $write ) => ! in_array( $write, $allowed, true ) && ! str_starts_with( $write, 'transient:xfacets_rl_' ) ) );
	xfacets_same( array(), $writes, 'A tool wrote outside the allowlist.' );
	xfacets_same( array(), $GLOBALS['xf_actions'], 'A tool fired an action (xfacets_after_* or other).' );
	xfacets_same( array(), array_filter( $GLOBALS['xf_gateway']->urls, static fn( $url ) => str_contains( $url, '/analytics' ) ), 'A tool reached Search Analytics.' );
	xfacets_same( array( false ), array_values( array_unique( array_column( XFacets_Products_Datastore::$requests, 'budget_log' ) ) ), 'Facet counts allowed a budget-log record.' );
	xfacets_false( isset( $GLOBALS['xf_filters']['xfacets_current_catalog_language'] ), 'A forced language filter outlived its call.' );
};

xfacets_run( $tests, 'site MCP search tools' );

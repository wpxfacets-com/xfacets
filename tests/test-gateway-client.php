<?php
/** Focused customer-plugin contract tests for gateway entitlement caching and protected status. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code = (string) $code;
		$this->message = (string) $message;
		$this->data = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

$GLOBALS['xfacets_gateway_options'] = array();
$GLOBALS['xfacets_gateway_transients'] = array();
$GLOBALS['xfacets_gateway_product_languages'] = array();
$GLOBALS['xfacets_gateway_product_meta'] = array();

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
	$headers = $response['headers'] ?? array();
	return is_array( $headers ) ? ( $headers[ strtolower( (string) $name ) ] ?? '' ) : '';
}
function wp_generate_uuid4(): string { return $GLOBALS['xfacets_gateway_uuid'] ?? '11111111-2222-4333-8444-555555555555'; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
function xfacets_resolve_analyzer() {
	return array( 'profile' => 'ro', 'locale' => 'ro_RO', 'resolution' => 'derived' );
}
function xfacets_get_catalog_language_adapter() { return 'polylang'; }
function xfacets_get_catalog_product_languages( $id, $adapter ) { return $GLOBALS['xfacets_gateway_product_languages'][ $id ] ?? ''; }
function xfacets_normalize_catalog_language( $value ) { return is_string( $value ) && 1 === preg_match( '/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,2}$/', $value ) ? $value : ''; }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['xfacets_gateway_product_meta'][ $id ][ $key ] ?? ''; }

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
// The assignment is read through the authoritative SQL barrier; bridge it to this file's option stubs.
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-indexable.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-indexable.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-delta.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-client.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-sync-metadata.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-search-analytics-adapter.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-product-adapter.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-product-transport-selector.php';
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-synonym-deployer.php';
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-field-registry.php';

final class XFacets_Test_Gateway_Control_Plane {
	public int $calls = 0;
	public int $reset_calls = 0;
	public $response;
	public $reset_response = null;

	public function __construct( $response ) {
		$this->response = $response;
	}

	public function issue_gateway_entitlement( $assignment ) {
		++$this->calls;
		return $this->response;
	}

	public function reset_product_index( $assignment ) {
		++$this->reset_calls;
		if ( null !== $this->reset_response ) {
			return $this->reset_response;
		}

		$payload = xfacets_gateway_assignment( $assignment->slot(), $assignment->revision() + 1 );
		$payload['requires_full_sync'] = true;
		return \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $payload );
	}
}

final class XFacets_Test_Gateway_Synonyms {
	public function to_synonyms_set(): array {
		return array(
			'synonyms_set' => array(
				array( 'id' => 'xf-41', 'synonyms' => 'far, faruri' ),
			),
		);
	}
}

/** Synonym provider double that records whether configuration was resolved at all. */
final class XFacets_Test_Gateway_Counting_Synonyms {
	public int $set_calls = 0;

	public function language(): string { return 'de'; }

	public function to_synonyms_set(): array {
		++$this->set_calls;
		return array( 'synonyms_set' => array( array( 'id' => 'xf-41', 'synonyms' => 'far, faruri' ) ) );
	}
}

/** The deployer's datastore surface: language, revision, rules and its deploy bookkeeping. */
final class XFacets_Test_Gateway_Deploy_Store {
	public array $deployed = array();
	public array $failed = array();

	public function language(): string { return 'de'; }
	public function get_state(): array { return array( 'revision' => 4 ); }
	public function to_synonyms_set(): array {
		return array( 'synonyms_set' => array( array( 'id' => 'xf-4', 'synonyms' => 'schuhe, schuh' ) ) );
	}
	public function mark_deployed( $revision ): array {
		$this->deployed[] = $revision;
		return array( 'deployed_revision' => $revision );
	}
	public function mark_deploy_failed( $message ): void { $this->failed[] = $message; }
	public function get_deploy_state( $state = null ): array { return array( 'state' => $state ); }
}

/** The plugin's composition root as the deployer reads it: only `product_transport` matters here. */
function xfacets() {
	return $GLOBALS['xfacets_test_app'] ?? null;
}

/** Real client, adapter and selector over a recording transport; returns the parts a test inspects. */
function xfacets_gateway_synonym_chain( ?array $assignment, array &$calls ): array {
	xfacets_gateway_reset();
	if ( null === $assignment ) {
		unset( $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] );
	} else {
		$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $assignment;
	}
	$control   = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$transport = static function ( $url, $args ) use ( &$calls ) {
		$calls[] = array( 'url' => $url, 'body' => json_decode( $args['body'], true ) );
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'api_version'              => 1,
				'slot'                     => 1,
				'state'                    => 'deployed',
				'synonym_contract_version' => 1,
				'language'                 => 'de',
				'manifest_revision'        => 11,
				'synonym_revision'         => '4',
				'rule_count'               => 1,
			) ),
		);
	};
	$client   = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$synonyms = new XFacets_Test_Gateway_Counting_Synonyms();
	$adapter  = new XFacets_Gateway_Product_Adapter( $client, $synonyms, null, null, null, new XFacets_Test_Gateway_Sync_Metadata() );
	$selector = new XFacets_Product_Transport_Selector( $client, $adapter );
	$GLOBALS['xfacets_test_app'] = (object) array( 'product_transport' => $selector );

	return array( 'control' => $control, 'synonyms' => $synonyms, 'adapter' => $adapter, 'selector' => $selector );
}

final class XFacets_Test_Gateway_Sync_Metadata {
	public function build( $synonyms, $synonym_rule_count ): array {
		return xfacets_gateway_sync_metadata();
	}
}

final class XFacets_Test_Query_Dsl_Builder {
	public function prepare_query_dsl_body( $request ): array {
		return array(
			'from'             => (int) $request->offset,
			'size'             => (int) $request->limit,
			'sort'             => array( array( '_score' => array( 'order' => 'desc' ) ) ),
			'_source'          => array( 'includes' => array( 'post_id' ) ),
			'query'            => array( 'multi_match' => array( 'query' => $request->search, 'fields' => array( 'post_title^5' ) ) ),
			'post_filter'      => array( 'term' => array( 'post_tax.product_brand.slug' => 'acme' ) ),
			'aggs'             => array(
				'not_filtered' => array( 'filter' => array( 'match_all' => new stdClass() ), 'aggs' => array( 'brand' => array( 'terms' => array( 'field' => 'post_tax.product_brand.slug', 'size' => 1000 ) ) ) ),
				'brand' => array( 'filter' => array( 'match_all' => new stdClass() ), 'aggs' => array( 'brand' => array( 'terms' => array( 'field' => 'post_tax.product_brand.slug', 'size' => 1000 ) ) ) ),
				'__xfacets_analytics_keyword_scope' => array( 'filter' => array( 'match_all' => new stdClass() ) ),
			),
			'track_total_hits' => true,
		);
	}
}

final class XFacets_Test_Gateway_Indexable {
	public array $received = array();

	public function prepare_gateway_documents( $ids ): array {
		$this->received = $ids;
		return xfacets_gateway_documents();
	}
}

final class XFacets_Test_Gateway_Search_Config {
	private array $fields;

	public function __construct( ?array $fields = null ) {
		$this->fields = $fields ?? array(
			array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5, 'match' => 'text' ),
			array( 'source' => 'taxonomy', 'source_value' => 'product_brand', 'weight' => 2, 'match' => 'text' ),
		);
	}

	public function get(): array {
		return array( 'search_bar' => array( 'fields' => $this->fields ) );
	}
}

final class XFacets_Test_Gateway_Search_Registry {
	public function validate( $source, $value ) { return true; }
	public function validate_match( $source, $value, $match ) {
		return in_array( $match, array( 'text', 'exact', 'prefix' ), true ) ? true : new WP_Error( 'invalid_search_field_match', 'Invalid mode.' );
	}
}

/** The deployed gateway's exact opt-in status, with the opt-in capability and suggestions set. */
function xfacets_gateway_status_with_matches( $matches, bool $suggestions = true ): array {
	$status = xfacets_gateway_committed_status();
	$status['capabilities']['suggestions'] = $suggestions;
	$status['capabilities']['suggestion_matches_v1'] = $matches;

	return $status;
}

/** The exact committed-partition opt-in status, with the opt-in capability and suggestions set. */
function xfacets_gateway_committed_status_with_matches( $matches, bool $suggestions = true ): array {
	$status = xfacets_gateway_committed_status( '0.25.11' );
	$status['capabilities']['suggestions'] = $suggestions;
	$status['capabilities']['suggestion_matches_v1'] = $matches;

	return $status;
}

/**
 * One adapter/client pair recording every gateway call. With an assignment, that assignment is
 * stored and the suggestion response echoes the language these tests request (`de`).
 */
function xfacets_gateway_match_harness( array $status, array $fields, array &$calls, ?array $assignment = null ): XFacets_Gateway_Product_Adapter {
	xfacets_gateway_reset();
	$suggestion = xfacets_gateway_suggestion_response();
	if ( null !== $assignment ) {
		$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $assignment;
		$suggestion['language'] = 'de';
	}
	$control   = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$transport = static function ( $url, $args ) use ( $status, $suggestion, &$calls ) {
		$calls[] = array( 'url' => $url, 'args' => $args );
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $suggestion ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );

	return new XFacets_Gateway_Product_Adapter(
		$client,
		new XFacets_Test_Gateway_Synonyms(),
		new XFacets_Test_Gateway_Search_Config( $fields ),
		new XFacets_Test_Gateway_Search_Registry()
	);
}

final class XFacets_Test_Gateway_Facet {
	public array $selected_values;
	public array $selected_values_excluded;
	private string $slug;
	private string $type;
	private string $source;
	private string $source_value;

	public function __construct( string $slug, string $type, string $source, string $source_value, array $selected = array(), array $excluded = array() ) {
		$this->slug                     = $slug;
		$this->type                     = $type;
		$this->source                   = $source;
		$this->source_value             = $source_value;
		$this->selected_values          = $selected;
		$this->selected_values_excluded = $excluded;
	}
	public function get_slug(): string { return $this->slug; }
	public function get_type(): string { return $this->type; }
	public function get_source(): string { return $this->source; }
	public function get_source_value(): string { return $this->source_value; }
}

function xfacets_gateway_assignment( int $slot = 1, int $revision = 7 ): array {
	$main = 1 === $slot;
	$product = sprintf( 'xfs-516-slot-%d-products', $slot );
	return array(
		'schema_version'       => 1,
		'assignment_revision'  => $revision,
		'cache_server_id'      => 516,
		'slot'                 => $slot,
		'role'                 => $main ? 'main' : 'secondary',
		'label'                => $main ? 'Main' : 'Environment ' . $slot,
		'product_index'        => $product,
		'analytics_index'      => $main ? $product . '-search-analytics-v1' : null,
		'analytics_eligible'   => $main,
		'requires_full_sync'   => false,
		'index_mode'           => 'language_partitions_v1',
		'committed_manifest_revision' => 11,
	);
}

function xfacets_gateway_partition_assignment( int $revision = 8, ?int $manifest_revision = null ): array {
	$payload = xfacets_gateway_assignment( 1, $revision );
	$payload['index_mode'] = 'language_partitions_v1';
	$payload['committed_manifest_revision'] = $manifest_revision;

	return $payload;
}

/**
 * A committed language-partition assignment for any slot, bound to the provider bodies' committed
 * manifest 11. Managed indexing, search and suggestions run only on language partitions.
 */
function xfacets_gateway_committed_assignment( int $slot = 1, int $revision = 7 ): array {
	$payload = xfacets_gateway_assignment( $slot, $revision );
	$payload['index_mode'] = 'language_partitions_v1';
	$payload['committed_manifest_revision'] = 11;

	return $payload;
}

/** The 12-key `legacy_v1` shape the control plane returns for a slot that has not run a full sync. */
function xfacets_gateway_legacy_mode_assignment( int $slot = 1, int $revision = 7 ): array {
	$payload = xfacets_gateway_assignment( $slot, $revision );
	$payload['index_mode'] = 'legacy_v1';
	$payload['committed_manifest_revision'] = null;

	return $payload;
}

function xfacets_gateway_sync_metadata(): array {
	$facets = array(
		array(
			'source_type' => 'product_attribute',
			'source_key'  => 'pa_material',
			'facet_type'  => 'refinement_list',
			'label'       => 'Material',
		),
	);

	return array(
		'metadata_schema_version' => 1,
		'plugin_version'          => '0.1.1',
		'facet_revision'          => hash( 'sha256', json_encode( $facets, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
		'facet_published_at'      => '2026-09-07T12:00:00Z',
		'facet_definitions'       => $facets,
		'synonym_revision'        => '7',
		'synonym_published_at'    => '2026-09-07T12:00:00Z',
		'synonym_rule_count'      => 1,
	);
}

/**
 * Exact `/api/v1/status` bodies from the gateway's StatusController, signed and verified with the
 * real entitlement verifier (XFT-173 E3 characterization). `0.25.11` is the deployed release
 * (b8dc1a72) answering this client's opt-in request; current gateway source returns the same 200
 * bodies. `0.25.10` is the retained recovery release (a99a170), which predates the opt-in
 * capability. Bodies are for assignment revision 7 and the Main slot unless the name says otherwise;
 * v3 partitions commit manifest 11. The v1/v2 bodies answer tokens this client can no longer hold.
 */
function xfacets_gateway_provider_body( string $scenario, string $release = '0.25.11' ): string {
	$bodies = array(
		'0.25.11' => array(
			'v3_legacy_main_ready' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_legacy_main_dpa_lapsed' => '{"api_version":1,"capabilities":{"analytics":false,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_legacy_secondary_ready' => '{"api_version":1,"capabilities":{"analytics":false,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":2,"status":"ready","transport_ready":true,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_legacy_main_index_missing' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":false,"document_count":0,"exists":false,"mapping_version":null,"supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"degraded","transport_ready":true,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_legacy_main_transport_unavailable' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":false,"document_count":null,"exists":false,"mapping_version":null,"supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"degraded","transport_ready":false,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_legacy_main_pending_write' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":true},"product_limit":1000,"revision":7,"slot":1,"status":"degraded","transport_ready":true,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_partition_waiting_null_manifest' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":true,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":false,"document_count":0,"exists":false,"mapping_version":null,"supported_mapping_version":"products-v1","write_reconciliation_required":false,"state":"sync_required","committed_manifest_searchable":false,"languages":[]},"product_limit":1000,"revision":7,"slot":1,"status":"degraded","transport_ready":true,"index_mode":"language_partitions_v1","committed_manifest_revision":null}',
			'v3_partition_committed_ready' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":true,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false,"state":"connected","committed_manifest_searchable":true,"languages":[{"language":"de","analyzer_profile":"neutral","state":"empty","document_count":0},{"language":"en","analyzer_profile":"neutral","state":"connected","document_count":20}]},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true,"index_mode":"language_partitions_v1","committed_manifest_revision":11}',
			'v3_partition_committed_all_empty' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":true,"suggestion_matches_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":0,"exists":false,"mapping_version":null,"supported_mapping_version":"products-v1","write_reconciliation_required":false,"state":"connected","committed_manifest_searchable":true,"languages":[{"language":"de","analyzer_profile":"neutral","state":"empty","document_count":0},{"language":"en","analyzer_profile":"neutral","state":"empty","document_count":0}]},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true,"index_mode":"language_partitions_v1","committed_manifest_revision":11}',
			'v3_partition_stale_manifest' => '{"error":{"code":"stale_manifest_revision","message":"The committed language manifest has changed."},"meta":{"api_version":1,"request_id":"characterization-0001"}}',
			'v3_legacy_token_on_committed_partition' => '{"error":{"code":"index_mode_mismatch","message":"The product request does not match the committed index mode."},"meta":{"api_version":1,"request_id":"characterization-0001"}}',
			'v2_main_ready' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"suggestion_matches_v1":true},"contract_version":2,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true}',
			'v1_main_ready' => '{"api_version":1,"capabilities":{"analytics":true,"products":true,"query_dsl_v1":true,"suggestions":true,"suggestion_matches_v1":true},"contract_version":1,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true}',
		),
		'0.25.10' => array(
			'v3_legacy_main_ready' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_legacy_main_dpa_lapsed' => '{"api_version":1,"capabilities":{"analytics":false,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_legacy_secondary_ready' => '{"api_version":1,"capabilities":{"analytics":false,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":false},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":2,"status":"ready","transport_ready":true,"index_mode":"legacy_v1","committed_manifest_revision":null}',
			'v3_partition_committed_ready' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true,"language_partitions_v1":true},"contract_version":3,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false,"state":"connected","committed_manifest_searchable":true,"languages":[{"language":"de","analyzer_profile":"neutral","state":"empty","document_count":0},{"language":"en","analyzer_profile":"neutral","state":"connected","document_count":20}]},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true,"index_mode":"language_partitions_v1","committed_manifest_revision":11}',
			'v2_main_ready' => '{"api_version":1,"capabilities":{"analytics":true,"analytics_read_main":true,"products":true,"query_dsl_v1":true,"suggestions":true},"contract_version":2,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true}',
			'v1_main_ready' => '{"api_version":1,"capabilities":{"analytics":true,"products":true,"query_dsl_v1":true,"suggestions":true},"contract_version":1,"limits":{"delete_batch_documents":50,"index_batch_documents":50},"products":{"compatible":true,"document_count":20,"exists":true,"mapping_version":"products-v1","supported_mapping_version":"products-v1","write_reconciliation_required":false},"product_limit":1000,"revision":7,"slot":1,"status":"ready","transport_ready":true}',
		),
		'master' => array(
			'v3_partition_stale_manifest' => '{"error":{"code":"stale_manifest_revision","message":"The committed language manifest has changed."},"meta":{"api_version":1,"request_id":"characterization-0001","committed_manifest_revision":11}}',
		),
	);

	return $bodies[ $release ][ $scenario ];
}

/** One exact provider status; the gateway echoes the token's assignment revision. */
function xfacets_gateway_provider_status( string $scenario, string $release = '0.25.11', int $revision = 7 ): array {
	$status = json_decode( xfacets_gateway_provider_body( $scenario, $release ), true );
	$status['revision'] = $revision;

	return $status;
}

/**
 * The exact v3 `legacy_v1` status a ready slot returns without the opt-in capability: what recovery
 * 0.25.10 answers this client, byte-identical to the deployed release's projection without opt-in.
 */
function xfacets_gateway_status( int $slot = 1, int $revision = 7 ): array {
	return xfacets_gateway_provider_status( 1 === $slot ? 'v3_partition_committed_ready' : 'v3_legacy_secondary_ready', '0.25.10', $revision );
}

/** The exact committed-partition status (manifest 11) for the Main slot; recovery 0.25.10 by default. */
function xfacets_gateway_committed_status( string $release = '0.25.10', int $revision = 7 ): array {
	return xfacets_gateway_provider_status( 'v3_partition_committed_ready', $release, $revision );
}

function xfacets_gateway_entitlement( int $expires_at ): array {
	return array(
		'contract_version' => 3,
		'token_type'       => 'Bearer',
		'expires_in'       => 300,
		'expires_at'       => $expires_at,
		'gateway_url'      => 'https://es-example.wpxfacets.com',
		'token'            => 'header.payload.signature',
	);
}

function xfacets_gateway_index_response( int $slot = 1 ): array {
	return array(
		'api_version'    => 1,
		'errors'         => true,
		'items'          => array(
			array( 'id' => 41, 'result' => 'updated', 'status' => 200 ),
			array(
				'error'  => array(
					'code'    => 'product_limit_reached',
					'message' => 'The product document could not be indexed.',
				),
				'id'     => 42,
				'status' => 409,
			),
		),
		'mapping_version' => 'products-v1',
		'product_limit'   => 1000,
		'slot'            => $slot,
		'used_total'      => 1000,
	);
}

function xfacets_gateway_documents(): array {
	return array(
		array(
			'id'       => 41,
			'document' => array( 'ID' => 41, 'post_id' => 41, 'post_parent' => 41, 'post_title' => 'Product 41' ),
		),
		array(
			'id'       => 42,
			'document' => array( 'ID' => 42, 'post_id' => 42, 'post_parent' => 42, 'post_title' => 'Product 42' ),
		),
	);
}

function xfacets_gateway_delete_response(): array {
	return array(
		'api_version'     => 1,
		'errors'          => false,
		'items'           => array(
			array( 'id' => 41, 'result' => 'deleted', 'status' => 200 ),
			array( 'id' => 42, 'result' => 'not_found', 'status' => 404 ),
		),
		'mapping_version' => 'products-v1',
		'slot'            => 1,
	);
}

function xfacets_gateway_search_response(): array {
	return array(
		'api_version'           => 1,
		'query_contract_version' => 1,
		'mapping_version'       => 'products-v1',
		'result'                => array(
			'took'         => 4,
			'timed_out'    => false,
			'hits'         => array(
				'total' => array( 'relation' => 'eq', 'value' => 12 ),
				'hits'  => array(
					array( '_source' => array( 'post_id' => 41 ) ),
					array( '_source' => array( 'post_id' => 42 ) ),
				),
			),
			'aggregations' => array(
				'not_filtered' => array( 'doc_count' => 12, 'brand' => array( 'buckets' => array( array( 'key' => 'acme', 'doc_count' => 7 ) ) ) ),
				'brand' => array( 'doc_count' => 12, 'brand' => array( 'buckets' => array( array( 'key' => 'acme', 'doc_count' => 7 ) ) ) ),
				'price' => array( 'doc_count' => 12, 'price' => array( 'buckets' => array( array( 'key' => 10.5, 'doc_count' => 1 ), array( 'key' => 99.9, 'doc_count' => 1 ) ) ) ),
				'custom_price_avg' => array( 'value' => 55.2 ),
				'__xfacets_analytics_keyword_scope' => array( 'doc_count' => 18 ),
			),
		),
		'slot'                  => 1,
	);
}

function xfacets_gateway_suggestion_response( ?string $query = 'pixel' ): array {
	$product = array(
		'id'                => 41,
		'title'             => 'Pixel Camera',
		'url'               => 'https://shop.example/products/pixel-camera',
		'image'             => array( 'src' => '', 'alt' => '', 'width' => 0, 'height' => 0 ),
		'price'             => array( 'current' => 199, 'regular' => 249, 'sale' => 199, 'on_sale' => true ),
		'stock'             => array( 'status' => 'instock', 'in_stock' => true ),
		'matched_fragments' => null === $query ? array() : array( 'Pixel Camera' ),
	);

	return array(
		'api_version'          => 1,
		'catalog_total'        => 20,
		'completions'          => null === $query ? array() : array( 'Pixel Camera' ),
		'correction_candidates' => null === $query ? array() : array( 'Pixels' ),
		'featured_products'    => null === $query ? array( $product ) : array(),
		'mapping_version'      => 'products-v1',
		'products'             => null === $query ? array() : array( $product ),
		'query'                => $query,
		'slot'                 => 1,
		'total'                => null === $query ? 0 : 12,
	);
}

function xfacets_gateway_search_request(): object {
	$request                   = new stdClass();
	$request->offset           = 0;
	$request->limit            = 20;
	$request->sort             = 'relevance-desc';
	$request->search           = 'pixel';
	$request->track_total_hits = true;
	$request->facets           = array(
		new XFacets_Test_Gateway_Facet( 'brand', 'refinement_list', 'taxonomy', 'product_brand', array( 'acme' ) ),
		new XFacets_Test_Gateway_Facet( 'price', 'range', 'woocommerce', '_price' ),
	);
	return $request;
}

function xfacets_gateway_analytics_payload(): array {
	$day        = '2026-08-20';
	$lang       = 'en_US';
	$query_norm = 'winter jacket';
	return array(
		'document_id' => hash( 'sha256', $day . "\n" . $lang . "\n" . $query_norm ),
		'delta'       => array(
			'day'                        => $day,
			'lang'                       => $lang,
			'query_hash'                 => hash( 'sha256', $query_norm ),
			'query_text'                 => 'Winter Jacket',
			'query_norm'                 => $query_norm,
			'search_count'               => 1,
			'zero_result_count'          => 1,
			'filtered_zero_result_count' => 0,
			'result_count_sum'           => 0,
			'result_count_min'           => 0,
			'result_count_max'           => 0,
			'schema_version'             => 1,
		),
	);
}

function xfacets_gateway_analytics_report(): array {
	return array(
		'api_version'    => 1,
		'schema_version' => 1,
		'slot'           => 1,
		'range'          => array( 'days' => 30, 'from' => '2026-07-22', 'to' => '2026-08-20' ),
		'filters'        => array( 'view' => 'zero', 'language' => 'all', 'sort' => 'searches_desc' ),
		'summary'        => array(
			'searches'                      => 100,
			'zero_result_searches'          => 20,
			'zero_result_rate_bps'          => 2000,
			'filtered_zero_result_searches' => 5,
			'distinct_zero_queries'         => 1,
		),
		'rows'           => array(
			array(
				'query'     => '<winter jacket>',
				'language'  => 'en_US',
				'searches'  => 20,
				'days_seen' => 4,
				'last_seen' => '2026-08-20',
			),
		),
		'pagination'     => array(
			'page'            => 1,
			'per_page'        => 25,
			'total_items'     => 1,
			'available_items' => 1,
			'total_pages'     => 1,
			'truncated'       => false,
		),
	);
}

function xfacets_gateway_analytics_cleanup(): array {
	return array(
		'api_version'       => 1,
		'schema_version'    => 1,
		'slot'              => 1,
		'cutoff_day'        => '2026-05-23',
		'result'            => 'complete',
		'deleted_documents' => 17,
	);
}

function xfacets_gateway_analytics_delete( bool $recreate ): array {
	return array(
		'api_version'    => 1,
		'schema_version' => 1,
		'slot'           => 1,
		'recreate'       => $recreate,
		'result'         => $recreate ? 'recreated' : 'deleted',
	);
}

/** The catalogue-language context the adapter resolves; null by default, as if unavailable. Counted. */
function xfacets_get_current_catalog_language_context() {
	$GLOBALS['xfacets_test_language_calls'] = ( $GLOBALS['xfacets_test_language_calls'] ?? 0 ) + 1;

	return $GLOBALS['xfacets_test_language_context'] ?? null;
}

/** The current catalogue language the adapter sends with suggestions; null by default, as if unavailable. */
function xfacets_get_current_catalog_language() {
	return $GLOBALS['xfacets_test_current_language'] ?? null;
}

function xfacets_gateway_reset(): void {
	$GLOBALS['xfacets_gateway_options'] = array(
		'xfacets_settings' => array(
			'es' => array(
				'url'  => 'https://es-example.wpxfacets.com/',
				'user' => 'legacy-user',
				'pass' => 'legacy-password',
			),
		),
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME => xfacets_gateway_assignment(),
	);
	$GLOBALS['xfacets_gateway_transients'] = array();
	$GLOBALS['xfacets_test_current_language'] = null;
}

/** The refusal a stored `legacy_v1` assignment receives instead of a managed product operation. */
function xfacets_gateway_assert_partition_sync_required( $result, string $label, string $code = 'missing_assignment' ): void {
	xfacets_error( $result, 'xfacets_gateway_' . $code, $label . ': a retired assignment was not refused.' );
}

/** Valid legacy responses for every route, so an unrefused legacy operation would succeed. */
function xfacets_gateway_legacy_transport( array &$urls ): callable {
	return static function ( $url ) use ( &$urls ) {
		$urls[] = $url;
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			$response = xfacets_gateway_status();
		} elseif ( str_ends_with( $url, '/api/v1/index' ) ) {
			$response = xfacets_gateway_index_response();
		} elseif ( str_ends_with( $url, '/api/v1/delete' ) ) {
			$response = xfacets_gateway_delete_response();
		} elseif ( str_ends_with( $url, '/api/v1/search' ) ) {
			$response = xfacets_gateway_search_response();
		} else {
			$response = xfacets_gateway_suggestion_response();
		}

		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
}

/** A search-capability verdict cached for the stored assignment revision. */
function xfacets_gateway_cache_capabilities( int $revision ): void {
	set_transient( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT, array(
		'cache_server_id' => 516, 'slot' => 1, 'revision' => $revision, 'expires_at' => 1700000300,
		'query_dsl_v1' => true, 'suggestions' => true, 'suggestion_matches' => false,
	), 300 );
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['transport_is_gateway_only_by_default'] = static function (): void {
	xfacets_gateway_reset();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$http_calls = 0;
	$client = new XFacets_Gateway_Client(
		static function () use ( &$http_calls ) {
			++$http_calls;
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_status() ) );
		},
		$control,
		static fn() => 1700000000
	);
	xfacets_same(  xfacets_gateway_status(), $client->status(), 'The default client did not use the gateway.' );
	xfacets_same(  1, $control->calls, 'The default client did not request an entitlement.' );
	xfacets_same(  1, $http_calls, 'The default client did not reach the managed node.' );
};

$tests['status_uses_bearer_only_and_validates_the_exact_semantic_projection'] = static function (): void {
	xfacets_gateway_reset();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured ) {
		$captured = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_status() ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$status = $client->status();

	xfacets_same(  xfacets_gateway_status(), $status, 'A valid protected gateway status was rejected.' );
	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/status', $captured['url'], 'Status used the wrong managed semantic path.' );
	xfacets_same(  'Bearer header.payload.signature', $captured['args']['headers']['Authorization'], 'Status did not use the issued bearer token.' );
	xfacets_true(  false === strpos( json_encode( $captured ), 'legacy-password' ), 'Legacy Elasticsearch credentials leaked into gateway transport.' );
	xfacets_same(  0, $captured['args']['redirection'], 'Gateway transport allowed redirects.' );
};

/**
 * The managed Facet Usage contract 4 is retired. Contract 3 stays exact: a `facet_usage`
 * capability is now an unknown key on any contract, and contract 4 itself is refused. A Main slot
 * without a current DPA keeps a valid status (and so working product operations).
 */
$tests['retired_v4_contract_and_facet_usage_capability_fail_closed'] = static function (): void {
	xfacets_gateway_reset();
	$status = xfacets_gateway_status();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$body = $status;
	$client = new XFacets_Gateway_Client( static function () use ( &$body ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $body ) );
	}, $control, static fn() => 1700000000, true );
	xfacets_same( $status, $client->status(), 'A valid v3 status was rejected.' );

	$body = $status;
	$body['capabilities']['analytics'] = false;
	xfacets_same( $body, $client->status(), 'A v3 Main status without a current DPA was rejected, which would stop product operations.' );

	$v2 = xfacets_gateway_provider_status( 'v2_main_ready', '0.25.10' );
	$cases = array(
		'v3 with facet_usage false' => array_replace_recursive( $status, array( 'capabilities' => array( 'facet_usage' => false ) ) ),
		'v3 with facet_usage true'  => array_replace_recursive( $status, array( 'capabilities' => array( 'facet_usage' => true ) ) ),
		'v4 with its capability'    => array_replace_recursive( $status, array( 'contract_version' => 4, 'capabilities' => array( 'facet_usage' => false ) ) ),
		'v4 without it'             => array_replace( $status, array( 'contract_version' => 4 ) ),
		'v3 as a string'            => array_replace( $status, array( 'contract_version' => '3' ) ),
		'v2 with facet_usage'       => array_replace_recursive( $v2, array( 'capabilities' => array( 'facet_usage' => false ) ) ),
	);
	foreach ( $cases as $label => $case ) {
		$body = $case;
		xfacets_error( $client->status(), 'xfacets_gateway_invalid_response', 'A status with ' . $label . ' was accepted.' );
	}
};

$tests['false_suggestions_capability_stays_valid_but_does_not_unlock_suggestions'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$http_calls = 0;
	$transport = static function () use ( &$http_calls ) {
		++$http_calls;
		$status = xfacets_gateway_committed_status();
		$status['capabilities']['suggestions'] = false;
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );

	xfacets_true(  is_array( $client->status() ), 'A status with suggestions switched off was rejected.' );
	xfacets_same(  false, $client->suggestions_available(), 'A status without the suggestions capability unlocked suggestions.' );
	$request = array(
		'query' => 'pixel',
		'fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5 ) ),
		'limits' => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ),
		'catalog' => array( 'hide_out_of_stock' => false ),
	);
	xfacets_error(  $client->suggest_products( $request, 'de' ), 'xfacets_gateway_suggestions_unavailable', 'A gateway without suggestions reached the suggestion route.' );
	xfacets_same(  1, $http_calls, 'The cached capability verdict was not reused.' );
};

$tests['suggestion_capability_and_semantic_projection_are_strict'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options']['woocommerce_hide_out_of_stock_items'] = 'yes';
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$GLOBALS['xfacets_test_current_language'] = 'de';
	$response = xfacets_gateway_suggestion_response();
	$response['language'] = 'de';
	$control  = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured, $response ) {
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_committed_status() ) );
		}
		$captured = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client  = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$adapter = new XFacets_Gateway_Product_Adapter(
		$client,
		new XFacets_Test_Gateway_Synonyms(),
		new XFacets_Test_Gateway_Search_Config(),
		new XFacets_Test_Gateway_Search_Registry()
	);
	$runtime = array( 'minimum_characters' => 3, 'product_limit' => 5, 'completion_limit' => 6, 'featured_limit' => 4 );
	$result  = $adapter->suggest( 'pixel', $runtime );
	$body    = json_decode( $captured['args']['body'], true );

	xfacets_same(  $response, $result, 'A valid semantic suggestion response was rejected.' );
	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/search/suggest', $captured['url'], 'Suggestions used the wrong semantic path.' );
	xfacets_same(  array( 'mapping_version', 'query', 'fields', 'limits', 'catalog', 'language' ), array_keys( $body ), 'Suggestions sent fields outside the semantic envelope.' );
	xfacets_same(  'de', $body['language'], 'Suggestions lost the current catalogue language.' );
	xfacets_same(  true, $body['catalog']['hide_out_of_stock'], 'The local catalog stock policy was not preserved.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'xfs-516-slot' ), 'A physical target reached suggestions.' );
	xfacets_true(  false === strpos( $captured['args']['body'], '_source' ), 'An Elasticsearch source selector reached suggestions.' );

	$zero = $adapter->prepare_suggestion_request( 'pi', $runtime );
	xfacets_same(  null, $zero['query'], 'A query below the configured threshold reached semantic search.' );
	xfacets_same(
		array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5 ), array( 'source' => 'taxonomy', 'source_value' => 'product_brand', 'weight' => 2 ) ),
		$body['fields'],
		'Without the opt-in capability an all-Text Search Bar keeps the original field shape.'
	);
};

$tests['status_requests_the_opt_in_capability_and_validates_it'] = static function (): void {
	$calls   = array();
	$adapter = xfacets_gateway_match_harness( xfacets_gateway_status_with_matches( true ), array(), $calls );
	$client  = new XFacets_Gateway_Client(
		static function ( $url, $args ) use ( &$calls ) {
			$calls[] = array( 'url' => $url, 'args' => $args );
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_status_with_matches( true ) ) );
		},
		new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ),
		static fn() => 1700000000,
		true
	);
	xfacets_true( ! is_wp_error( $client->status() ), 'A status carrying the requested opt-in capability was rejected.' );
	xfacets_same( 'suggestion_matches_v1', $calls[0]['args']['headers']['X-XFacets-Status-Features'] ?? null, 'The status request must name the opt-in capability.' );
	xfacets_true( $client->suggestion_matches_available(), 'An advertised capability was not reported.' );

	foreach ( array( 'invalid type' => xfacets_gateway_status_with_matches( 'yes' ), 'matches without suggestions' => xfacets_gateway_status_with_matches( true, false ) ) as $label => $status ) {
		xfacets_gateway_reset();
		$bad = new XFacets_Gateway_Client(
			static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) ),
			new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ),
			static fn() => 1700000000,
			true
		);
		xfacets_error( $bad->status(), 'xfacets_gateway_invalid_response', "A {$label} capability was accepted." );
		xfacets_false( $bad->suggestion_matches_available(), "A {$label} capability unlocked matching modes." );
	}

	xfacets_gateway_reset();
	$old = new XFacets_Gateway_Client(
		static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_status() ) ),
		new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ),
		static fn() => 1700000000,
		true
	);
	xfacets_true( ! is_wp_error( $old->status() ), 'Recovery 0.25.10, which predates the opt-in capability, must stay valid.' );
	xfacets_true( $old->suggestions_available(), 'Suggestions stay available on an older gateway.' );
	xfacets_false( $old->suggestion_matches_available(), 'An older gateway must not be assumed to support matching modes.' );
};

$tests['strict_search_bar_fields_send_modes_only_to_a_capable_gateway'] = static function (): void {
	$runtime = array( 'minimum_characters' => 3, 'product_limit' => 5, 'completion_limit' => 6, 'featured_limit' => 4 );
	$fields  = array(
		array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5, 'match' => 'text' ),
		array( 'source' => 'meta_field', 'source_value' => '_sku', 'weight' => 6, 'match' => 'exact' ),
	);

	$calls   = array();
	$adapter = xfacets_gateway_match_harness( xfacets_gateway_committed_status_with_matches( true ), $fields, $calls, xfacets_gateway_committed_assignment() );
	$GLOBALS['xfacets_test_current_language'] = 'de';
	$result  = $adapter->suggest( 'pixel', $runtime );
	$suggest = array_values( array_filter( $calls, static fn( $call ) => str_ends_with( $call['url'], '/api/v1/search/suggest' ) ) );
	xfacets_true( ! is_wp_error( $result ), 'A capable gateway rejected matching modes.' );
	xfacets_same(
		array(
			array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5, 'match' => 'text' ),
			array( 'source' => 'meta_field', 'source_value' => '_sku', 'weight' => 6, 'match' => 'exact' ),
		),
		json_decode( $suggest[0]['args']['body'], true )['fields'],
		'Every field must carry its own matching mode to a capable gateway.'
	);

	foreach ( array( 'recovery 0.25.10 gateway' => xfacets_gateway_committed_status(), 'capability false' => xfacets_gateway_committed_status_with_matches( false ) ) as $label => $status ) {
		$calls   = array();
		$adapter = xfacets_gateway_match_harness( $status, $fields, $calls, xfacets_gateway_committed_assignment() );
		$GLOBALS['xfacets_test_current_language'] = 'de';
		foreach ( array( '3-IMP-8C', '' ) as $query ) {
			xfacets_error( $adapter->suggest( $query, $runtime ), 'xfacets_gateway_suggestion_matches_unsupported', "{$label}: a strict field must not be sent as Text." );
		}
		xfacets_same( array(), array_values( array_filter( $calls, static fn( $call ) => str_contains( $call['url'], '/search/suggest' ) ) ), "{$label}: no suggestion request may leave WordPress." );
	}
};

$tests['search_bar_without_valid_fields_never_uses_default_fields'] = static function (): void {
	$calls   = array();
	$adapter = xfacets_gateway_match_harness( xfacets_gateway_status_with_matches( true ), array(), $calls );
	xfacets_error(
		$adapter->suggest( 'pixel', array( 'minimum_characters' => 3, 'product_limit' => 5, 'completion_limit' => 6, 'featured_limit' => 4 ) ),
		'xfacets_search_bar_fields_unavailable',
		'An empty Search Bar field list must not fall back to Title/Excerpt/Content.'
	);
	xfacets_same( array(), array_values( array_filter( $calls, static fn( $call ) => str_contains( $call['url'], '/search/suggest' ) ) ), 'No suggestion request may leave WordPress.' );
};

$tests['client_rejects_unsupported_suggestion_modes_before_network'] = static function (): void {
	$calls   = array();
	$adapter = xfacets_gateway_match_harness( xfacets_gateway_status_with_matches( true ), array(), $calls );
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$client  = new XFacets_Gateway_Client(
		static function ( $url, $args ) use ( &$calls ) {
			$calls[] = $url;
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( str_ends_with( $url, '/api/v1/status' ) ? xfacets_gateway_committed_status_with_matches( false ) : xfacets_gateway_suggestion_response() ) );
		},
		new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ),
		static fn() => 1700000000,
		true
	);
	$request = array(
		'query'   => 'pixel',
		'fields'  => array( array( 'source' => 'post_content', 'source_value' => 'post_content', 'weight' => 5, 'match' => 'exact' ) ),
		'limits'  => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ),
		'catalog' => array( 'hide_out_of_stock' => false ),
	);
	xfacets_error( $client->suggest_products( $request, 'de' ), 'xfacets_gateway_invalid_suggestion_request', 'Exact content must be rejected client-side.' );
	$request['fields'] = array( array( 'source' => 'meta_field', 'source_value' => '_sku', 'weight' => 5, 'match' => 'exact' ) );
	xfacets_error( $client->suggest_products( $request, 'de' ), 'xfacets_gateway_suggestion_matches_unsupported', 'Modes must not be sent without the capability.' );
	$request['fields'] = array( array( 'source' => 'meta_field', 'source_value' => '_sku', 'weight' => 5, 'match' => 'exact' ), array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5 ) );
	xfacets_error( $client->suggest_products( $request, 'de' ), 'xfacets_gateway_invalid_suggestion_request', 'A mixed wire shape must be rejected.' );
	xfacets_same( 0, count( array_filter( $calls, static fn( $url ) => str_contains( $url, '/search/suggest' ) ) ), 'No invalid request may reach the gateway.' );
};

$tests['suggestions_reject_unknown_product_projection_fields'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$control  = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$response = xfacets_gateway_suggestion_response();
	$response['language'] = 'de';
	$response['products'][0]['_source'] = array( 'private' => true );
	$transport = static function ( $url ) use ( &$response ) {
		$body = str_ends_with( $url, '/api/v1/status' ) ? xfacets_gateway_committed_status() : $response;
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $body ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$request = array(
		'query' => 'pixel',
		'fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5 ) ),
		'limits' => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ),
		'catalog' => array( 'hide_out_of_stock' => false ),
	);
	xfacets_error(  $client->suggest_products( $request, 'de' ), 'xfacets_gateway_invalid_response', 'An unknown raw product field crossed the plugin boundary.' );
};

$tests['fresh_entitlement_is_cached_and_refresh_failure_uses_only_its_remaining_lifetime'] = static function (): void {
	xfacets_gateway_reset();
	$now = 1700000000;
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( $now + 300 ) );
	$transport = static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_status() ) );
	$client = new XFacets_Gateway_Client( $transport, $control, static function () use ( &$now ) { return $now; }, true );

	xfacets_true(  is_array( $client->status() ), 'The first status request failed.' );
	xfacets_true(  is_array( $client->status() ), 'A cached entitlement could not be reused.' );
	xfacets_same(  1, $control->calls, 'A fresh cached entitlement was unnecessarily refreshed.' );

	$now = 1700000250;
	$control->response = new WP_Error( 'control_plane_down', 'Unavailable.' );
	xfacets_true(  is_array( $client->status() ), 'A refresh failure discarded a still-valid signed token.' );
	xfacets_same(  2, $control->calls, 'The client did not attempt refresh inside the lead window.' );

	$now = 1700000301;
	xfacets_error(  $client->status(), 'control_plane_down', 'An expired token survived a control-plane failure.' );
};

$tests['assignment_revision_change_invalidates_the_cached_entitlement'] = static function (): void {
	xfacets_gateway_reset();
	$now = 1700000000;
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( $now + 300 ) );
	$responses = array( xfacets_gateway_status( 1, 7 ), xfacets_gateway_status( 1, 8 ) );
	$transport = static function () use ( &$responses ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array_shift( $responses ) ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	xfacets_true(  is_array( $client->status() ), 'Initial gateway status failed.' );
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_assignment( 1, 8 );
	xfacets_true(  is_array( $client->status() ), 'Gateway status failed after a protected assignment revision change.' );
	xfacets_same(  2, $control->calls, 'A token from an older assignment revision was reused.' );
};

$tests['status_rejects_unknown_physical_fields_and_secondary_analytics_escalation'] = static function (): void {
	xfacets_gateway_reset();
	$now = 1700000000;
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( $now + 300 ) );
	$status = xfacets_gateway_status();
	$status['physical_index'] = 'xfs-516-slot-1-products';
	$transport = static function () use ( &$status ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	xfacets_error(  $client->status(), 'xfacets_gateway_invalid_response', 'Status accepted an unknown physical target.' );

	$client->flush_entitlement();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_assignment( 2, 7 );
	$status = xfacets_gateway_status( 2, 7 );
	$status['capabilities']['analytics'] = true;
	xfacets_error(  $client->status(), 'xfacets_gateway_invalid_response', 'A secondary gateway status enabled analytics.' );

	$client->flush_entitlement();
	$status = xfacets_gateway_status( 2, 7 );
	$status['capabilities']['analytics_read_main'] = false;
	xfacets_error(  $client->status(), 'xfacets_gateway_invalid_response', 'A secondary gateway status dropped the separate Main report capability.' );
};

/**
 * XFacets_Index_Slot_Assignment::analytics_eligible() is structural (Main-slot only) — it comes
 * from the claim/switch/reset response, not from a DPA-aware source. The gateway's own capabilities
 * are DPA-aware since the control plane started gating `analytics` on subscription-level DPA
 * acceptance: a Main slot without a current acceptance still reports analytics_eligible() === true
 * but the gateway now correctly returns capabilities.analytics === false for it. status() must
 * accept that combination rather than treating it as a tampered response — otherwise a merchant who
 * has simply not accepted the DPA yet would see their entire managed connection report as broken,
 * which would also silently stop product sync. Only a secondary slot claiming analytics === true
 * stays impossible (covered above).
 */
$tests['main_status_without_a_current_dpa_stays_valid_and_keeps_product_sync_working'] = static function (): void {
	xfacets_gateway_reset();
	$now = 1700000000;
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( $now + 300 ) );
	$status = xfacets_gateway_status();
	$status['capabilities']['analytics'] = false;
	$transport = static function () use ( &$status ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$result = $client->status();

	xfacets_true(  is_array( $result ), 'A Main status without a current DPA acceptance was rejected — this would also break product sync.' );
	xfacets_same(  false, $result['capabilities']['analytics'], 'The DPA-gated analytics capability did not survive validation.' );
	xfacets_true(  $result['capabilities']['analytics_read_main'], 'Read-only Main report access was lost alongside collection.' );
	xfacets_true(  $result['products']['compatible'], 'Product capability drifted alongside the unrelated DPA gate.' );
};

/**
 * The client only presents contract 3 entitlements, so a v1 or v2 status is never a valid answer.
 * The exact projections both retained gateway releases return for those tokens fail closed and leave
 * no capability verdict behind.
 */
$tests['exact_v1_and_v2_provider_statuses_are_refused_without_caching_capabilities'] = static function (): void {
	foreach ( array( '0.25.11', '0.25.10' ) as $release ) {
		foreach ( array( 'v1_main_ready', 'v2_main_ready' ) as $scenario ) {
			xfacets_gateway_reset();
			$body = xfacets_gateway_provider_body( $scenario, $release );
			$client = new XFacets_Gateway_Client(
				static fn() => array( 'response' => array( 'code' => 200 ), 'body' => $body ),
				new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ),
				static fn() => 1700000000,
				true
			);
			$label = $release . ' ' . $scenario;
			xfacets_error( $client->status(), 'xfacets_gateway_invalid_response', $label . ' was accepted.' );
			xfacets_true( ! isset( $GLOBALS['xfacets_gateway_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ] ), $label . ' cached a capability verdict.' );
			xfacets_false( $client->query_dsl_available(), $label . ' unlocked Query DSL search.' );
			xfacets_false( $client->suggestions_available(), $label . ' unlocked suggestions.' );
		}
	}
};

/** One status verdict from an exact response body for the given stored assignment. */
function xfacets_gateway_status_verdict( array $assignment, string $body, int $code = 200 ): array {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $assignment;
	$client = new XFacets_Gateway_Client(
		static fn() => array( 'response' => array( 'code' => $code ), 'body' => $body ),
		new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ),
		static fn() => 1700000000,
		true
	);

	return array( $client, $client->status() );
}

/**
 * Every exact v3 projection of both retained gateway releases is valid for its binding: `legacy_v1`
 * (fresh slots) and language partitions, Main and secondary, a Main slot without a current DPA,
 * degraded writes or a missing index, a waiting partition and an all-empty committed manifest.
 */
$tests['exact_retired_mode_statuses_are_refused_without_capability_caching'] = static function (): void {
	foreach ( array( 'v3_legacy_main_ready', 'v3_legacy_main_dpa_lapsed', 'v3_legacy_secondary_ready', 'v3_legacy_main_index_missing', 'v3_legacy_main_pending_write' ) as $scenario ) {
		$slot = 'v3_legacy_secondary_ready' === $scenario ? 2 : 1;
		list( $client, $status ) = xfacets_gateway_status_verdict( xfacets_gateway_committed_assignment( $slot ), xfacets_gateway_provider_body( $scenario ) );
		xfacets_error( $status, 'xfacets_gateway_invalid_response', 'A retired mode status was accepted: ' . $scenario );
		xfacets_same( false, isset( $GLOBALS['xfacets_gateway_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ] ), 'A refused status cached capabilities.' );
	}
};

$tests['exact_v3_partition_statuses_are_accepted'] = static function (): void {
	$waiting   = xfacets_gateway_partition_assignment( 7, null );
	$committed = xfacets_gateway_partition_assignment( 7, 11 );
	$cases = array(
		array( 'v3_partition_waiting_null_manifest', $waiting ),
		array( 'v3_partition_committed_ready', $committed ),
		array( 'v3_partition_committed_all_empty', $committed ),
	);
	foreach ( array( '0.25.11', '0.25.10' ) as $release ) {
		foreach ( $cases as list( $scenario, $assignment ) ) {
			if ( '0.25.10' === $release && ! in_array( $scenario, array( 'v3_legacy_main_ready', 'v3_legacy_main_dpa_lapsed', 'v3_legacy_secondary_ready', 'v3_partition_committed_ready' ), true ) ) {
				continue;
			}
			$body = xfacets_gateway_provider_body( $scenario, $release );
			list( $client, $status ) = xfacets_gateway_status_verdict( $assignment, $body );
			$label = $release . ' ' . $scenario;
			xfacets_same( json_decode( $body, true ), $status, $label . ' was not accepted unchanged.' );
			xfacets_true( $client->query_dsl_available(), $label . ' did not enable Query DSL search.' );
			xfacets_true( $client->suggestions_available(), $label . ' did not enable suggestions.' );
			xfacets_same( '0.25.11' === $release, $client->suggestion_matches_available(), $label . ' reported the wrong matching-mode support.' );
		}
	}
};

/**
 * Baseline, deliberately unchanged here: a `legacy_v1` slot whose index is unreachable is reported
 * by the gateway with `document_count: null`, which the client refuses rather than accepting as
 * degraded. A separate follow-up owns that mismatch; this slice must not coerce it.
 */
$tests['baseline_legacy_transport_down_status_stays_refused'] = static function (): void {
	list( $client, $status ) = xfacets_gateway_status_verdict( xfacets_gateway_assignment(), xfacets_gateway_provider_body( 'v3_legacy_main_transport_unavailable' ) );
	xfacets_error( $status, 'xfacets_gateway_invalid_response', 'The baseline transport-down projection changed behaviour.' );
};

/** The fenced 409 refusals keep their HTTP status and never read as a contract drift. */
$tests['stale_manifest_and_index_mode_mismatch_keep_the_provider_status'] = static function (): void {
	$cases = array(
		'deployed stale manifest'     => array( xfacets_gateway_partition_assignment( 7, 10 ), xfacets_gateway_provider_body( 'v3_partition_stale_manifest' ) ),
		'current stale manifest'      => array( xfacets_gateway_partition_assignment( 7, 10 ), xfacets_gateway_provider_body( 'v3_partition_stale_manifest', 'master' ) ),
		'legacy token after a commit' => array( xfacets_gateway_assignment(), xfacets_gateway_provider_body( 'v3_legacy_token_on_committed_partition' ) ),
	);
	foreach ( $cases as $label => list( $assignment, $body ) ) {
		list( $client, $status ) = xfacets_gateway_status_verdict( $assignment, $body, 409 );
		xfacets_error( $status, 'xfacets_gateway_request_failed', $label . ' changed its error.' );
		xfacets_same( 409, $status->get_error_data()['status'] ?? null, $label . ' lost its HTTP status.' );
	}
};

/**
 * Only the exact integer contract 3 projection is valid. Every other version, type, unknown or
 * missing field and every missing mandatory capability fails closed without caching a capability
 * verdict; the false capability values and the optional matching-mode key stay valid fallbacks.
 */
$tests['status_accepts_only_the_exact_integer_v3_contract_and_shape'] = static function (): void {
	$bases = array(
		'partition committed' => array( xfacets_gateway_partition_assignment( 7, 11 ), xfacets_gateway_provider_body( 'v3_partition_committed_ready' ) ),
	);
	$set = static fn( string $key, $value ): callable => static function ( array $status ) use ( $key, $value ): array {
		$status[ $key ] = $value;
		return $status;
	};
	$without = static fn( string $key ): callable => static function ( array $status ) use ( $key ): array {
		unset( $status[ $key ] );
		return $status;
	};
	$capability = static fn( string $key, $value ): callable => static function ( array $status ) use ( $key, $value ): array {
		$status['capabilities'][ $key ] = $value;
		return $status;
	};
	$without_capability = static fn( string $key ): callable => static function ( array $status ) use ( $key ): array {
		unset( $status['capabilities'][ $key ] );
		return $status;
	};
	$refused = array(
		'omitted contract'          => $without( 'contract_version' ),
		'contract 1'                => $set( 'contract_version', 1 ),
		'contract 2'                => $set( 'contract_version', 2 ),
		'contract 4'                => $set( 'contract_version', 4 ),
		'contract 5'                => $set( 'contract_version', 5 ),
		'contract 0'                => $set( 'contract_version', 0 ),
		'contract "3"'              => $set( 'contract_version', '3' ),
		'contract null'             => $set( 'contract_version', null ),
		'contract true'             => $set( 'contract_version', true ),
		'contract array'            => $set( 'contract_version', array( 3 ) ),
		'unknown field'             => $set( 'unknown', true ),
		'missing index_mode'        => $without( 'index_mode' ),
		'missing manifest revision' => $without( 'committed_manifest_revision' ),
		'unknown capability'        => $capability( 'facet_usage', false ),
		'analytics "yes"'           => $capability( 'analytics', 'yes' ),
		'analytics 1'               => $capability( 'analytics', 1 ),
		'analytics null'            => $capability( 'analytics', null ),
		'query_dsl_v1 1'            => $capability( 'query_dsl_v1', 1 ),
	);
	foreach ( array( 'analytics', 'analytics_read_main', 'products', 'query_dsl_v1', 'suggestions', 'language_partitions_v1' ) as $key ) {
		$refused[ 'missing ' . $key ] = $without_capability( $key );
	}
	foreach ( $bases as $base => list( $assignment, $body ) ) {
		foreach ( $refused as $label => $mutate ) {
			list( $client, $status ) = xfacets_gateway_status_verdict( $assignment, json_encode( $mutate( json_decode( $body, true ) ) ) );
			xfacets_error( $status, 'xfacets_gateway_invalid_response', "{$base}: a status with {$label} was accepted." );
			xfacets_true( ! isset( $GLOBALS['xfacets_gateway_transients'][ XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ] ), "{$base}: {$label} cached a capability verdict." );
		}
		// A float is re-encoded as an integer by PHP, so it is injected as the gateway would send it.
		list( $client, $status ) = xfacets_gateway_status_verdict( $assignment, str_replace( '"contract_version":3,', '"contract_version":3.0,', $body ) );
		xfacets_error( $status, 'xfacets_gateway_invalid_response', "{$base}: a float contract was accepted." );

		// Valid fallbacks: capability values may switch features off, and the opt-in key is optional.
		$recovery = 'legacy_v1' === $base ? xfacets_gateway_provider_body( 'v3_legacy_main_ready', '0.25.10' ) : xfacets_gateway_provider_body( 'v3_partition_committed_ready', '0.25.10' );
		$accepted = array(
			'suggestions false'        => array( $recovery, $capability( 'suggestions', false ), array( false, false, true ) ),
			'query_dsl_v1 false'       => array( $body, $capability( 'query_dsl_v1', false ), array( true, true, false ) ),
			'matches absent'           => array( $recovery, static fn( array $status ): array => $status, array( true, false, true ) ),
			'matches false'            => array( $body, $capability( 'suggestion_matches_v1', false ), array( true, false, true ) ),
			'Main analytics false'     => array( $body, $capability( 'analytics', false ), array( true, true, true ) ),
		);
		foreach ( $accepted as $label => list( $source, $mutate, $expected ) ) {
			$sent = $mutate( json_decode( $source, true ) );
			list( $client, $status ) = xfacets_gateway_status_verdict( $assignment, json_encode( $sent ) );
			xfacets_same( $sent, $status, "{$base}: a status with {$label} was rejected." );
			xfacets_same(
				$expected,
				array( $client->suggestions_available(), $client->suggestion_matches_available(), $client->query_dsl_available() ),
				"{$base}: {$label} reported the wrong capabilities."
			);
		}
	}

	$secondary = json_encode( xfacets_gateway_status( 2 ) );
	foreach ( array( 'analytics true' => true, 'analytics "yes"' => 'yes' ) as $label => $value ) {
		$status = json_decode( $secondary, true );
		$status['capabilities']['analytics'] = $value;
		list( $client, $result ) = xfacets_gateway_status_verdict( xfacets_gateway_assignment( 2, 7 ), json_encode( $status ) );
		xfacets_error( $result, 'xfacets_gateway_invalid_response', "A secondary status with {$label} was accepted." );
	}
};

$tests['unsafe_control_plane_gateway_url_fails_before_gateway_http'] = static function (): void {
	xfacets_gateway_reset();
	$entitlement = xfacets_gateway_entitlement( 1700000300 );
	$entitlement['gateway_url'] = 'https://user:pass@evil.example/path';
	$control = new XFacets_Test_Gateway_Control_Plane( $entitlement );
	$http_calls = 0;
	$client = new XFacets_Gateway_Client( static function () use ( &$http_calls ) { ++$http_calls; }, $control, static fn() => 1700000000, true );
	xfacets_error(  $client->status(), 'xfacets_gateway_invalid_base_url', 'A credentialed/pathful gateway URL was accepted.' );
	xfacets_same(  1, $control->calls, 'The client did not obtain the authoritative endpoint envelope.' );
	xfacets_same(  0, $http_calls, 'An invalid control-plane endpoint reached the gateway transport.' );
};

// Synonyms deploy only per language against a committed manifest. A slot that is still `legacy_v1`,
// or that has no assignment, is refused locally: no configuration, entitlement, reset, gateway call
// or assignment change. Claims now bind language partitions, and a full sync moves an older legacy
// slot there, so the merchant's remedy is a full sync rather than an unpartitioned prepare.
$tests['synonym_deploy_refuses_a_legacy_slot_before_any_configuration_control_plane_or_gateway_work'] = static function (): void {
	$calls  = array();
	$chain  = xfacets_gateway_synonym_chain( xfacets_gateway_legacy_mode_assignment( 1 ), $calls );
	$stored = $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ];
	$rules  = array( array( 'id' => 'xf-4', 'expression' => 'schuhe, schuh' ) );

	foreach ( array( $chain['adapter']->deploy_synonyms( 'de', 4, $rules ), $chain['selector']->deploy_language_synonyms( 'de', 4, $rules ) ) as $result ) {
		xfacets_error( $result, 'xfacets_gateway_missing_assignment', 'A retired slot was not refused before deployment.' );
		xfacets_same( 'A managed Environment / Index slot is required.', $result->get_error_message(), 'The legacy refusal lost its merchant message.' );
	}
	xfacets_same( 0, $chain['synonyms']->set_calls, 'A legacy refusal resolved synonym configuration.' );
	xfacets_same( 0, $chain['control']->calls, 'A legacy refusal requested a gateway entitlement.' );
	xfacets_same( 0, $chain['control']->reset_calls, 'A legacy refusal reset the product index.' );
	xfacets_same( array(), $calls, 'A legacy refusal reached the gateway (for example the unpartitioned sync/start).' );
	xfacets_same( $stored, $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ], 'A legacy refusal changed the stored assignment.' );
};

$tests['synonym_deploy_refuses_a_missing_assignment_without_side_effects'] = static function (): void {
	$calls = array();
	$chain = xfacets_gateway_synonym_chain( null, $calls );

	xfacets_error( $chain['selector']->deploy_language_synonyms( 'de', 4, array() ), 'xfacets_gateway_missing_assignment', 'A missing assignment was not refused with its typed error.' );
	xfacets_same( 0, $chain['synonyms']->set_calls, 'A missing-assignment refusal resolved synonym configuration.' );
	xfacets_same( 0, $chain['control']->calls + $chain['control']->reset_calls, 'A missing-assignment refusal reached the control plane.' );
	xfacets_same( array(), $calls, 'A missing-assignment refusal reached the gateway.' );
	xfacets_true( ! isset( $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] ), 'A missing-assignment refusal stored an assignment.' );
};

$tests['synonym_deploy_keeps_waiting_partitions_and_typed_input_refusals'] = static function (): void {
	$calls = array();
	$chain = xfacets_gateway_synonym_chain( xfacets_gateway_partition_assignment( 8, null ), $calls );
	$rules = array( array( 'id' => 'xf-4', 'expression' => 'schuhe, schuh' ) );

	xfacets_error( $chain['selector']->deploy_language_synonyms( 'de', 4, $rules ), 'xfacets_gateway_sync_required', 'A waiting partition slot did not require its first full sync.' );
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 11 );
	xfacets_error( $chain['adapter']->deploy_synonyms( 'not a language', 4, $rules ), 'xfacets_gateway_invalid_synonyms', 'An invalid language was deployed.' );
	xfacets_error( $chain['adapter']->deploy_synonyms( 'de', '4', $rules ), 'xfacets_gateway_invalid_synonyms', 'A non-integer synonym revision was deployed.' );
	xfacets_error( $chain['adapter']->deploy_synonyms( 'de', 4, 'rules' ), 'xfacets_gateway_invalid_synonyms', 'Non-array rules were deployed.' );
	xfacets_same( array(), $calls, 'A refused partition deployment reached the gateway.' );
	xfacets_same( 0, $chain['control']->calls + $chain['control']->reset_calls, 'A refused partition deployment reached the control plane.' );
};

// The production path: deployer -> selector -> adapter -> typed client -> the gateway's own response.
$tests['synonym_deployer_crosses_selector_and_adapter_to_the_typed_partition_deploy'] = static function (): void {
	$calls    = array();
	$chain    = xfacets_gateway_synonym_chain( xfacets_gateway_partition_assignment( 8, 11 ), $calls );
	$store    = new XFacets_Test_Gateway_Deploy_Store();
	$deployer = new XFacets_Synonym_Deployer( $store );

	xfacets_same( array( 'state' => array( 'deployed_revision' => 4 ) ), $deployer->deploy(), 'The deployer did not record the deployed revision.' );
	xfacets_same( array( 4 ), $store->deployed, 'The captured synonym revision was not marked deployed.' );
	xfacets_same( array(), $store->failed, 'A successful deployment was marked failed.' );
	xfacets_same( 1, count( $calls ), 'Synonym deployment made other than exactly one gateway call.' );
	xfacets_same( 'https://es-example.wpxfacets.com/api/v1/synonyms/deploy', $calls[0]['url'], 'Synonyms did not use the typed language endpoint.' );
	xfacets_same(
		array(
			'assignment_revision'      => 8,
			'language'                 => 'de',
			'manifest_revision'        => 11,
			'synonym_contract_version' => 1,
			'synonym_revision'         => '4',
			'synonym_rules'            => array( array( 'id' => 'xf-4', 'expression' => 'schuhe, schuh' ) ),
		),
		$calls[0]['body'],
		'The typed synonym deployment lost its language, revision, rules or committed manifest.'
	);
	xfacets_same( 0, $chain['synonyms']->set_calls, 'A language deployment resolved the full-sync configuration.' );
	xfacets_same( 0, $chain['control']->reset_calls, 'Synonym deployment reset the product index.' );
	xfacets_same( 1, $chain['control']->calls, 'Synonym deployment did not use exactly one entitlement.' );
};

$tests['synonym_deployer_records_refusals_and_a_missing_transport_as_failures'] = static function (): void {
	$calls = array();
	xfacets_gateway_synonym_chain( xfacets_gateway_legacy_mode_assignment( 1 ), $calls );
	$store = new XFacets_Test_Gateway_Deploy_Store();

	xfacets_error( ( new XFacets_Synonym_Deployer( $store ) )->deploy(), 'xfacets_gateway_missing_assignment', 'The deployer hid the retired assignment refusal.' );
	xfacets_same( array( 'A managed Environment / Index slot is required.' ), $store->failed, 'The deployer did not record the refusal.' );
	xfacets_same( array(), $store->deployed, 'A refused deployment was marked deployed.' );
	xfacets_same( array(), $calls, 'A refused deployment reached the gateway.' );

	$GLOBALS['xfacets_test_app'] = (object) array();
	$store = new XFacets_Test_Gateway_Deploy_Store();
	xfacets_error( ( new XFacets_Synonym_Deployer( $store ) )->deploy(), 'xfacets_gateway_transport_missing', 'A missing transport was not a typed error.' );
	xfacets_same( 1, count( $store->failed ), 'A missing transport was not recorded as a failed deployment.' );
	unset( $GLOBALS['xfacets_test_app'] );
};

// The explicit control-plane product reset stays the recovery operation; its failure is preserved.
$tests['explicit_product_reset_failure_preserves_the_error_without_gateway_traffic'] = static function (): void {
	xfacets_gateway_reset();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$control->reset_response = new WP_Error( 'xfacets_index_slot_control_plane_reset_failed', 'Reset failed.' );
	$network_calls = 0;
	$client = new XFacets_Gateway_Client(
		static function () use ( &$network_calls ) {
			++$network_calls;
			return null;
		},
		$control,
		static fn() => 1700000000,
		true
	);

	xfacets_error(  $client->reset_product_index(), 'xfacets_index_slot_control_plane_reset_failed', 'Reset failure was replaced by a generic error.' );
	xfacets_same(  1, $control->reset_calls, 'The failed reset was not attempted exactly once.' );
	xfacets_same(  0, $control->calls, 'A gateway entitlement was issued after reset failed.' );
	xfacets_same(  0, $network_calls, 'Gateway traffic followed a failed reset.' );

	$control->reset_response = null;
	xfacets_same(  true, $client->reset_product_index(), 'A confirmed reset did not succeed.' );
	xfacets_same(
		8,
		$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ]['assignment_revision'],
		'The confirmed reset did not persist the returned assignment.'
	);
};

// A full sync always negotiates language partitions: it never resets the product index or reaches
// the unpartitioned `sync/start`, even before a manifest exists.
$tests['full_sync_never_resets_or_uses_the_unpartitioned_sync_start'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 7, null );
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ]['requires_full_sync'] = true;
	$GLOBALS['xfacets_gateway_options']['xfacets_sync'] = array(
		'language_manifest' => array( array( 'language' => 'en', 'locale' => 'en_US', 'analyzer_profile' => 'en', 'analyzer_resolution' => 'derived', 'eligible_products' => 2 ) ),
	);
	// This double offers entitlement and reset but no mode negotiation, so the only way forward is
	// the partition path; a legacy fallback would instead reset and call sync/start.
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$urls = array();
	$client = new XFacets_Gateway_Client(
		static function ( $url ) use ( &$urls ) {
			$urls[] = $url;
			return null;
		},
		$control,
		static fn() => 1700000000,
		true
	);
	$adapter = new XFacets_Gateway_Product_Adapter( $client, new XFacets_Test_Gateway_Synonyms(), null, null, null, new XFacets_Test_Gateway_Sync_Metadata() );

	xfacets_error(  $adapter->start_sync(), 'xfacets_gateway_partition_mode_unavailable', 'A full sync did not require language-partition negotiation.' );
	xfacets_same(  0, $control->reset_calls, 'A full sync reset the product index.' );
	xfacets_same(  0, $control->calls, 'A full sync requested an entitlement before partition negotiation.' );
	xfacets_same(  array(), $urls, 'A full sync reached the gateway (for example the unpartitioned sync/start).' );
};

$tests['index_sends_semantic_documents_and_retains_strict_ordered_results'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$GLOBALS['xfacets_gateway_options'][ XFacets_Gateway_Product_Adapter::MANIFEST_OPTION ] = array( array( 'language' => 'de' ) );
	$languages = $GLOBALS['xfacets_gateway_product_languages'];
	$meta      = $GLOBALS['xfacets_gateway_product_meta'];
	$GLOBALS['xfacets_gateway_product_languages'] = array( 41 => 'de', 42 => 'de' );
	$GLOBALS['xfacets_gateway_product_meta']      = array();
	$response = xfacets_gateway_index_response();
	$response['language'] = 'de';
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured, $response ) {
		$captured = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$adapter = new XFacets_Gateway_Product_Adapter( $client, new XFacets_Test_Gateway_Synonyms() );
	$indexable = new XFacets_Test_Gateway_Indexable();
	try {
		$result = $adapter->index_items( $indexable, array( 41, 42 ) );
	} finally {
		$GLOBALS['xfacets_gateway_product_languages'] = $languages;
		$GLOBALS['xfacets_gateway_product_meta']      = $meta;
	}

	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/index', $captured['url'], 'Index used the wrong semantic path.' );
	$body = json_decode( $captured['args']['body'], true );
	xfacets_same(  array( 'mapping_version', 'documents', 'language' ), array_keys( $body ), 'Index sent fields outside the semantic envelope.' );
	xfacets_same(  'de', $body['language'], 'Index lost the products\' partition language.' );
	xfacets_same(  array( 41, 42 ), $indexable->received, 'The adapter did not use the product indexable document boundary.' );
	xfacets_true(  false === strpos( $captured['args']['body'], '"index":{"_id"' ), 'An Elasticsearch bulk action reached the gateway.' );
	// Partition writes are grouped by language, so the adapter returns their aggregate: the gateway's
	// own per-item results, in order, with its error flag.
	xfacets_same(  array( 'errors' => true, 'items' => $response['items'] ), $result, 'The adapter rewrote the strict semantic gateway response.' );
};

$tests['index_accepts_the_exact_assigned_secondary_slot'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment( 2 );
	$response = xfacets_gateway_index_response( 2 );
	$response['language'] = 'de';
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$transport = static function () use ( $response ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );

	xfacets_same( 
		$response,
		$client->index_documents( xfacets_gateway_documents(), 'de' ),
		'A valid index response for the assigned secondary slot was rejected.'
	);
};

$tests['invalid_document_identity_and_response_order_fail_closed'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$http_calls = 0;
	$response = xfacets_gateway_index_response();
	$response['language'] = 'de';
	$transport = static function () use ( &$http_calls, &$response ) {
		++$http_calls;
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$invalid = xfacets_gateway_documents();
	$invalid[0]['document']['post_parent'] = 99;
	xfacets_error(  $client->index_documents( $invalid, 'de' ), 'xfacets_gateway_invalid_documents', 'A mismatched root-product identity reached HTTP.' );
	xfacets_same(  0, $http_calls, 'Invalid documents reached gateway transport.' );

	$response['items'] = array_reverse( $response['items'] );
	xfacets_error(  $client->index_documents( xfacets_gateway_documents(), 'de' ), 'xfacets_gateway_invalid_response', 'An out-of-order gateway result was accepted.' );
};

$tests['delete_uses_exact_ids_and_treats_not_found_as_idempotent_success'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$meta = $GLOBALS['xfacets_gateway_product_meta'];
	$GLOBALS['xfacets_gateway_product_meta'] = array(
		41 => array( '_xfacets_sync_status' => array( 'indexed_language' => 'de' ) ),
		42 => array( '_xfacets_sync_status' => array( 'indexed_language' => 'de' ) ),
	);
	$response = xfacets_gateway_delete_response();
	$response['language'] = 'de';
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured, $response ) {
		$captured = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$adapter = new XFacets_Gateway_Product_Adapter( $client, new XFacets_Test_Gateway_Synonyms() );
	try {
		$deleted = $adapter->delete_items( array( 41, '42', 42 ) );
	} finally {
		$GLOBALS['xfacets_gateway_product_meta'] = $meta;
	}

	xfacets_same(  true, $deleted, 'An idempotent semantic delete did not succeed.' );
	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/delete', $captured['url'], 'Delete used the wrong semantic path.' );
	xfacets_same( 
		array( 'mapping_version' => 'products-v1', 'ids' => array( 41, 42 ), 'language' => 'de' ),
		json_decode( $captured['args']['body'], true ),
		'Delete did not send only the exact unique root IDs.'
	);
	xfacets_true(  false === strpos( $captured['args']['body'], 'delete_by_query' ), 'Delete-by-query leaked into the gateway request.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'xfs-516-slot' ), 'A physical target leaked into the delete request.' );
};

$tests['partition_delete_uses_the_language_captured_before_post_meta_disappears'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 1 );
	$control  = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured ) {
		$captured = array( 'url' => $url, 'body' => json_decode( $args['body'], true ) );
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'api_version' => 1,
				'errors' => false,
				'items' => array( array( 'id' => 41, 'result' => 'not_found', 'status' => 404 ) ),
				'mapping_version' => 'products-v1',
				'slot' => 1,
				'language' => 'de',
			) ),
		);
	};
	$client  = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$adapter = new XFacets_Gateway_Product_Adapter( $client, new XFacets_Test_Gateway_Synonyms() );

	\XFacets\Indexables\XFacets_Product_Indexable::capture_indexed_language( 41, 'de' );
	$GLOBALS['xfacets_gateway_product_meta'][41] = array();

	xfacets_same( true, $adapter->delete_items( array( 41 ) ), 'A partition delete did not remain idempotent.' );
	xfacets_same( 'https://es-example.wpxfacets.com/api/v1/delete', $captured['url'], 'Partition delete used the wrong semantic route.' );
	xfacets_same(
		array( 'mapping_version' => 'products-v1', 'ids' => array( 41 ), 'language' => 'de' ),
		$captured['body'],
		'Partition delete did not preserve the language captured before WordPress removed post meta.'
	);
};

$tests['search_sends_query_dsl_and_restores_the_internal_result_shape'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options']['woocommerce_hide_out_of_stock_items'] = 'yes';
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$response = xfacets_gateway_search_response();
	$response['language'] = 'de';
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured, $response ) {
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_committed_status() ) );
		}
		$captured = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$adapter = new XFacets_Gateway_Product_Adapter(
		$client,
		new XFacets_Test_Gateway_Synonyms(),
		new XFacets_Test_Gateway_Search_Config(),
		new XFacets_Test_Gateway_Search_Registry(),
		new XFacets_Test_Query_Dsl_Builder()
	);
	try {
		$GLOBALS['xfacets_test_language_context'] = array( 'adapter' => 'polylang', 'language' => 'de', 'provider_language' => 'de', 'locale' => 'de_DE' );
		$result = $adapter->search( xfacets_gateway_search_request() );
	} finally {
		$GLOBALS['xfacets_test_language_context'] = null;
	}
	$body = json_decode( $captured['args']['body'], true );

	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/search', $captured['url'], 'Search used the wrong Query DSL path.' );
	xfacets_same(  array( 'query_contract_version', 'mapping_version', 'body', 'language' ), array_keys( $body ), 'Search sent fields outside the Query DSL envelope.' );
	xfacets_same(  'de', $body['language'], 'Search lost the current catalogue language.' );
	xfacets_same(  1, $body['query_contract_version'], 'Search sent the wrong query contract version.' );
	xfacets_same(  'pixel', $body['body']['query']['multi_match']['query'], 'The generated standard query was lost.' );
	xfacets_same(  'post_tax.product_brand.slug', $body['body']['aggs']['brand']['aggs']['brand']['terms']['field'], 'The exact facet aggregation did not reach the gateway.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'xfs-516-slot' ), 'A physical target leaked into Query DSL transport.' );
	xfacets_true(  $result instanceof \XFacets\Models\CacheServers\XFacets_Cache_Server_Res, 'Search did not restore the plugin response DTO.' );
	xfacets_same(  array( array( 'post_id' => 41 ), array( 'post_id' => 42 ) ), $result->items, 'Gateway IDs were not restored for WordPress hydration.' );
	xfacets_same(  7, $result->aggregations['brand']['brand']['buckets'][0]['doc_count'], 'Gateway facet counts were not restored for the existing facet mapper.' );
	xfacets_same(  55.2, $result->aggregations['custom_price_avg']['value'], 'A custom aggregation was not preserved.' );
	xfacets_same(  18, $result->analytics_keyword_scope_count, 'The exact keyword scope total was lost.' );
	xfacets_true(  $result->managed_transport && $result->analytics_exact_total, 'A valid exact gateway search was not marked as managed.' );
};

$tests['search_records_the_language_it_resolved_once_and_keeps_language_errors'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$control   = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$searches  = 0;
	$transport = static function ( $url ) use ( &$searches ) {
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_committed_status() ) );
		}
		++$searches;
		$response = xfacets_gateway_search_response();
		$response['language'] = 'de';
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$adapter   = new XFacets_Gateway_Product_Adapter(
		new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true ),
		new XFacets_Test_Gateway_Synonyms(),
		new XFacets_Test_Gateway_Search_Config(),
		new XFacets_Test_Gateway_Search_Registry(),
		new XFacets_Test_Query_Dsl_Builder()
	);

	try {
		$GLOBALS['xfacets_test_language_context'] = array( 'adapter' => 'polylang', 'language' => 'de', 'provider_language' => 'de', 'locale' => 'de_DE' );
		$GLOBALS['xfacets_test_language_calls']   = 0;
		$result = $adapter->search( xfacets_gateway_search_request() );
		$GLOBALS['xfacets_test_language_context'] = array( 'adapter' => 'polylang', 'language' => 'ro', 'provider_language' => 'ro', 'locale' => 'ro_RO' );
		xfacets_same( array( 'de', 'de_DE' ), array( $result->search_language, $result->search_locale ), 'Search did not record the language it ran with.' );
		xfacets_same( 1, $GLOBALS['xfacets_test_language_calls'], 'Search resolved the language more than once.' );

		$GLOBALS['xfacets_test_language_context'] = new WP_Error( 'xfacets_invalid_current_catalog_language', 'Unresolved.' );
		xfacets_error( $adapter->search( xfacets_gateway_search_request() ), 'xfacets_invalid_current_catalog_language', 'A language error did not stop the search unchanged.' );

		// A partition search without a resolved language fails closed instead of inventing one.
		$GLOBALS['xfacets_test_language_context'] = null;
		$before = $searches;
		xfacets_error( $adapter->search( xfacets_gateway_search_request() ), 'xfacets_gateway_invalid_language', 'Search invented a language it did not have.' );
		xfacets_same( $before, $searches, 'A search without a language reached the gateway.' );
	} finally {
		$GLOBALS['xfacets_test_language_context'] = null;
	}
};

$tests['delete_and_query_dsl_responses_fail_closed_on_contract_drift'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$response = xfacets_gateway_delete_response();
	$response['language'] = 'de';
	$transport = static function ( $url ) use ( &$response ) {
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_committed_status() ) );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$response['items'] = array_reverse( $response['items'] );
	xfacets_error(  $client->delete_documents( array( 41, 42 ), 'de' ), 'xfacets_gateway_invalid_response', 'An out-of-order delete response was accepted.' );

	$client->flush_entitlement();
	$response = xfacets_gateway_search_response();
	$response['language'] = 'de';
	$response['result']['hits']['hits'][0]['_index'] = 'xfs-516-slot-1-products';
	$adapter = new XFacets_Gateway_Product_Adapter(
		$client,
		new XFacets_Test_Gateway_Synonyms(),
		new XFacets_Test_Gateway_Search_Config(),
		new XFacets_Test_Gateway_Search_Registry(),
		new XFacets_Test_Query_Dsl_Builder()
	);
	try {
		$GLOBALS['xfacets_test_language_context'] = array( 'adapter' => 'polylang', 'language' => 'de', 'provider_language' => 'de', 'locale' => 'de_DE' );
		xfacets_error(  $adapter->search( xfacets_gateway_search_request() ), 'xfacets_gateway_invalid_response', 'Search accepted physical identity in a Query DSL result.' );
	} finally {
		$GLOBALS['xfacets_test_language_context'] = null;
	}
};

/**
 * Query DSL search is used only for an explicit `query_dsl_v1: true`. A valid status that switches it
 * off, and a status without the capability (refused as outside the v3 contract), both select the
 * WordPress fallback without a search request.
 */
$tests['query_dsl_off_or_missing_uses_wordpress_fallback_without_a_search_call'] = static function (): void {
	$off = xfacets_gateway_committed_status();
	$off['capabilities']['query_dsl_v1'] = false;
	$missing = xfacets_gateway_committed_status();
	unset( $missing['capabilities']['query_dsl_v1'] );
	foreach ( array( 'capability false' => $off, 'capability missing' => $missing ) as $label => $status ) {
		xfacets_gateway_reset();
		$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
		$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
		$urls = array();
		$transport = static function ( $url ) use ( &$urls, $status ) {
			$urls[] = $url;
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
		};
		$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
		$adapter = new XFacets_Gateway_Product_Adapter(
			$client,
			new XFacets_Test_Gateway_Synonyms(),
			new XFacets_Test_Gateway_Search_Config(),
			new XFacets_Test_Gateway_Search_Registry(),
			new XFacets_Test_Query_Dsl_Builder()
		);

		xfacets_error( $adapter->search( xfacets_gateway_search_request() ), 'xfacets_gateway_query_dsl_unavailable', $label . ': WordPress fallback was not selected.' );
		xfacets_same( array( 'https://es-example.wpxfacets.com/api/v1/status' ), $urls, $label . ': a search request reached the gateway.' );
	}
};

$tests['analytics_commit_is_main_only_semantic_and_uses_the_short_timeout'] = static function (): void {
	xfacets_gateway_reset();
	$control  = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured ) {
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_status() ) );
		}
		$captured = array( 'url' => $url, 'args' => $args );
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'api_version' => 1, 'result' => 'created', 'schema_version' => 1, 'slot' => 1 ) ),
		);
	};
	$client  = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$payload = xfacets_gateway_analytics_payload();
	xfacets_true(  is_array( $client->status() ), 'The successful managed search token precondition could not be established.' );
	$result  = $client->commit_search_analytics( $payload['document_id'], $payload['delta'] );
	$body    = json_decode( $captured['args']['body'], true );

	xfacets_true(  is_array( $result ), 'A valid Main analytics commit failed.' );
	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/analytics/commit', $captured['url'], 'Analytics used the wrong semantic path.' );
	xfacets_same(  1.0, $captured['args']['timeout'], 'Analytics did not use its isolated short timeout.' );
	xfacets_same(  array( 'document_id', 'delta' ), array_keys( $body ), 'Analytics sent fields outside the semantic envelope.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'xfs-516-slot' ), 'A physical analytics target left the plugin.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'scripted_upsert' ), 'An Elasticsearch upsert primitive left the plugin.' );
	xfacets_same(  1, $control->calls, 'Post-response analytics refreshed entitlement through the control plane.' );

	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_assignment( 2, 7 );
	$client->flush_entitlement();
	$http_calls = 0;
	$secondary_client = new XFacets_Gateway_Client(
		static function () use ( &$http_calls ) { ++$http_calls; return array(); },
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error( 
		$secondary_client->commit_search_analytics( $payload['document_id'], $payload['delta'] ),
		'xfacets_gateway_analytics_not_allowed',
		'A secondary slot reached the analytics gateway.'
	);
	xfacets_same(  0, $http_calls, 'A secondary analytics commit reached HTTP.' );
};

$tests['analytics_setup_is_explicit_main_only_and_semantic'] = static function (): void {
	xfacets_gateway_reset();
	$control  = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured ) {
		$captured = array( 'url' => $url, 'args' => $args );
		return array(
			'response' => array( 'code' => 201 ),
			'body'     => json_encode( array( 'api_version' => 1, 'schema_version' => 1, 'slot' => 1, 'state' => 'created' ) ),
		);
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$result = ( new XFacets_Gateway_Search_Analytics_Adapter( $client ) )->setup();
	$body   = json_decode( $captured['args']['body'], true );

	xfacets_true(  is_array( $result ), 'A valid Main analytics setup failed.' );
	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/analytics/setup', $captured['url'], 'Analytics setup used the wrong semantic path.' );
	xfacets_same(  array( 'schema_version' => 1 ), $body, 'Analytics setup sent fields outside its semantic envelope.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'xfs-516-slot' ), 'A physical analytics target left the plugin during setup.' );
	xfacets_same(  1, $control->calls, 'Administrative analytics setup did not obtain its entitlement normally.' );

	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_assignment( 2, 7 );
	$http_calls = 0;
	$secondary = new XFacets_Gateway_Client(
		static function () use ( &$http_calls ) { ++$http_calls; return array(); },
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error( 
		$secondary->setup_search_analytics(),
		'xfacets_gateway_analytics_not_allowed',
		'A secondary slot reached Search Analytics setup.'
	);
	xfacets_same(  0, $http_calls, 'A secondary Search Analytics setup reached HTTP.' );
};

$tests['analytics_report_is_bounded_and_secondary_reads_main_semantically'] = static function (): void {
	xfacets_gateway_reset();
	$control  = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured ) {
		$captured = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_analytics_report() ) );
	};
	$filters = array(
		'range_days' => 30,
		'view'       => 'zero',
		'language'   => 'all',
		'sort'       => 'searches_desc',
		'page'       => 1,
		'per_page'   => 25,
	);
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$result = ( new XFacets_Gateway_Search_Analytics_Adapter( $client ) )->report( $filters );
	$body   = json_decode( $captured['args']['body'], true );

	xfacets_same(  xfacets_gateway_analytics_report(), $result, 'A valid bounded report projection was rejected.' );
	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/analytics/report', $captured['url'], 'The report used the wrong semantic path.' );
	xfacets_same(  15, $captured['args']['timeout'], 'The report did not use its isolated bounded timeout.' );
	xfacets_same(  array_merge( array( 'schema_version' => 1 ), $filters ), $body, 'The report sent fields outside its semantic envelope.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'xfs-516-slot' ), 'A physical report target left the plugin.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'aggs' ), 'Elasticsearch aggregation DSL left the plugin.' );

	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_assignment( 2, 7 );
	$http_calls = 0;
	$secondary = new XFacets_Gateway_Client(
		static function ( $url, $args ) use ( &$http_calls ) {
			++$http_calls;
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_analytics_report() ) );
		},
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_same(  xfacets_gateway_analytics_report(), $secondary->search_analytics_report( $filters ), 'A secondary assignment could not read the same-VPS Main report.' );
	xfacets_same(  1, $http_calls, 'A secondary Main-report read did not use exactly one gateway request.' );
};

$tests['analytics_report_rejects_unbounded_requests_and_physical_response_fields'] = static function (): void {
	xfacets_gateway_reset();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$http_calls = 0;
	$client = new XFacets_Gateway_Client(
		static function () use ( &$http_calls ) { ++$http_calls; return array(); },
		$control,
		static fn() => 1700000000,
		true
	);
	$invalid = array( 'range_days' => 365, 'view' => 'zero', 'language' => 'all', 'sort' => 'searches_desc', 'page' => 1, 'per_page' => 25 );
	xfacets_error(  $client->search_analytics_report( $invalid ), 'xfacets_gateway_invalid_analytics_report', 'An unbounded report request was accepted.' );
	xfacets_same(  0, $http_calls, 'An invalid report request reached HTTP.' );

	$response = xfacets_gateway_analytics_report();
	$response['physical_index'] = 'xfs-516-slot-1-products-search-analytics-v1';
	$transport = static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$filters = array( 'range_days' => 30, 'view' => 'zero', 'language' => 'all', 'sort' => 'searches_desc', 'page' => 1, 'per_page' => 25 );
	xfacets_error(  $client->search_analytics_report( $filters ), 'xfacets_gateway_invalid_response', 'A physical target in the report response was accepted.' );

	$response = xfacets_gateway_analytics_report();
	$response['slot'] = 2;
	$client = new XFacets_Gateway_Client(
		static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) ),
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error(  $client->search_analytics_report( $filters ), 'xfacets_gateway_invalid_response', 'The report accepted a secondary data-source slot.' );
};

$tests['analytics_cleanup_is_bounded_main_only_and_semantic'] = static function (): void {
	xfacets_gateway_reset();
	$control  = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured ) {
		$captured = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_analytics_cleanup() ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$result = ( new XFacets_Gateway_Search_Analytics_Adapter( $client ) )->cleanup( '2026-05-23' );
	$body   = json_decode( $captured['args']['body'], true );

	xfacets_same(  xfacets_gateway_analytics_cleanup(), $result, 'A valid retention cleanup response was rejected.' );
	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/analytics/cleanup', $captured['url'], 'Cleanup used the wrong semantic path.' );
	xfacets_same(  35, $captured['args']['timeout'], 'Cleanup did not use its isolated lifecycle timeout.' );
	xfacets_same(  array( 'schema_version' => 1, 'cutoff_day' => '2026-05-23' ), $body, 'Cleanup sent fields outside its semantic envelope.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'xfs-516-slot' ), 'A physical analytics target left the plugin during cleanup.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'delete_by_query' ), 'An Elasticsearch delete primitive left the plugin.' );

	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_assignment( 2, 7 );
	$http_calls = 0;
	$secondary = new XFacets_Gateway_Client(
		static function () use ( &$http_calls ) { ++$http_calls; return array(); },
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error( 
		$secondary->cleanup_search_analytics( '2026-05-23' ),
		'xfacets_gateway_analytics_not_allowed',
		'A secondary slot reached Search Analytics cleanup.'
	);
	xfacets_same(  0, $http_calls, 'A secondary Search Analytics cleanup reached HTTP.' );
};

$tests['analytics_cleanup_rejects_invalid_cutoff_and_physical_response_fields'] = static function (): void {
	xfacets_gateway_reset();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$http_calls = 0;
	$client = new XFacets_Gateway_Client(
		static function () use ( &$http_calls ) { ++$http_calls; return array(); },
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error( 
		$client->cleanup_search_analytics( '2026-02-30' ),
		'xfacets_gateway_invalid_analytics_cutoff',
		'An invalid cleanup day reached the gateway.'
	);
	xfacets_same(  0, $http_calls, 'An invalid cleanup day reached HTTP.' );

	$response = xfacets_gateway_analytics_cleanup();
	$response['physical_index'] = 'xfs-516-slot-1-products-search-analytics-v1';
	$client = new XFacets_Gateway_Client(
		static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) ),
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error( 
		$client->cleanup_search_analytics( '2026-05-23' ),
		'xfacets_gateway_invalid_response',
		'A physical target in the cleanup response was accepted.'
	);
};

$tests['analytics_delete_is_exact_main_only_and_semantic'] = static function (): void {
	xfacets_gateway_reset();
	$control  = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured ) {
		$captured = array( 'url' => $url, 'args' => $args );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_analytics_delete( true ) ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$result = ( new XFacets_Gateway_Search_Analytics_Adapter( $client ) )->delete( true );
	$body   = json_decode( $captured['args']['body'], true );

	xfacets_same(  xfacets_gateway_analytics_delete( true ), $result, 'A valid analytics delete/recreate response was rejected.' );
	xfacets_same(  'https://es-example.wpxfacets.com/api/v1/analytics/delete', $captured['url'], 'Delete used the wrong semantic path.' );
	xfacets_same(  35, $captured['args']['timeout'], 'Delete did not use the lifecycle timeout.' );
	xfacets_same(  array( 'schema_version' => 1, 'recreate' => true ), $body, 'Delete sent fields outside its semantic envelope.' );
	xfacets_true(  false === strpos( $captured['args']['body'], 'xfs-516-slot' ), 'A physical analytics target left the plugin during delete.' );

	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_assignment( 2, 7 );
	$http_calls = 0;
	$secondary = new XFacets_Gateway_Client(
		static function () use ( &$http_calls ) { ++$http_calls; return array(); },
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error(  $secondary->delete_search_analytics( false ), 'xfacets_gateway_analytics_not_allowed', 'A secondary slot reached analytics delete.' );
	xfacets_same(  0, $http_calls, 'A secondary analytics delete reached HTTP.' );
};

$tests['analytics_delete_rejects_state_drift_and_physical_response_fields'] = static function (): void {
	xfacets_gateway_reset();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$response = xfacets_gateway_analytics_delete( true );
	$response['physical_index'] = 'xfs-516-slot-1-products-search-analytics-v1';
	$client = new XFacets_Gateway_Client(
		static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) ),
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error(  $client->delete_search_analytics( true ), 'xfacets_gateway_invalid_response', 'A physical target in delete response was accepted.' );

	$wrong_state = xfacets_gateway_analytics_delete( false );
	$client = new XFacets_Gateway_Client(
		static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $wrong_state ) ),
		$control,
		static fn() => 1700000000,
		true
	);
	xfacets_error(  $client->delete_search_analytics( true ), 'xfacets_gateway_invalid_response', 'Delete accepted a response that did not preserve enabled state.' );
};

$tests['analytics_without_the_search_cached_entitlement_drops_before_network'] = static function (): void {
	xfacets_gateway_reset();
	$payload = xfacets_gateway_analytics_payload();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$http_calls = 0;
	$client = new XFacets_Gateway_Client(
		static function () use ( &$http_calls ) { ++$http_calls; return array(); },
		$control,
		static fn() => 1700000000,
		true
	);

	xfacets_error( 
		$client->commit_search_analytics( $payload['document_id'], $payload['delta'] ),
		'xfacets_gateway_analytics_entitlement_unavailable',
		'Analytics without a token from the successful managed search did not fail closed.'
	);
	xfacets_same(  0, $control->calls, 'Post-response analytics contacted the control plane.' );
	xfacets_same(  0, $http_calls, 'Post-response analytics contacted the gateway without a cached entitlement.' );
};

$tests['language_partition_sync_uses_staged_typed_envelopes'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment();
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$calls = array();
	$session = str_repeat( 'a', 32 );
	$transport = static function ( $url, $args ) use ( &$calls, $session ) {
		$body = json_decode( $args['body'], true );
		$calls[] = array( 'url' => $url, 'body' => $body );
		if ( str_ends_with( $url, '/sync/start' ) ) {
			$response = array( 'api_version' => 1, 'sync_contract_version' => 1, 'slot' => 1, 'state' => 'started', 'session_id' => $session, 'manifest_revision' => 1, 'reserved_products' => 2, 'languages' => array( 'de' => 1, 'en' => 1 ) );
			return array( 'response' => array( 'code' => 201 ), 'body' => json_encode( $response ) );
		}
		if ( str_ends_with( $url, '/sync/index' ) ) {
			$response = array( 'api_version' => 1, 'sync_contract_version' => 1, 'slot' => 1, 'state' => 'accepted', 'accepted_documents' => 2 );
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
		}
		if ( str_ends_with( $url, '/sync/commit' ) ) {
			$response = array( 'api_version' => 1, 'sync_contract_version' => 1, 'slot' => 1, 'state' => 'committed', 'manifest_revision' => 1, 'document_count' => 2, 'cleanup_pending' => 0 );
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
		}
		$response = array( 'api_version' => 1, 'sync_contract_version' => 1, 'slot' => 1, 'state' => 'reconciled', 'id' => 41, 'language' => 'de' );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$config = array( 'analyzer' => array( 'locale' => 'en_US', 'profile' => 'en', 'resolution' => 'derived' ), 'metadata' => xfacets_gateway_sync_metadata(), 'synonym_rules' => array() );
	$config['metadata']['synonym_rule_count'] = 0;
	$languages = array(
		array( 'language' => 'de', 'eligible_products' => 1, 'configuration' => array_replace_recursive( $config, array( 'analyzer' => array( 'locale' => 'de_DE', 'profile' => 'de' ) ) ) ),
		array( 'language' => 'en', 'eligible_products' => 1, 'configuration' => $config ),
	);
	$documents = xfacets_gateway_documents();

	xfacets_true( is_array( $client->language_sync_start( $languages, 1 ) ), 'Partition sync start was rejected.' );
	xfacets_true( is_array( $client->language_sync_index( $session, 'en', $documents ) ), 'A homogeneous partition batch was rejected.' );
	xfacets_true( is_array( $client->language_sync_commit( $session, 1 ) ), 'Partition manifest commit was rejected.' );
	xfacets_true( is_array( $client->reconcile_product_language( 'de', $documents[0] ) ), 'A product language move was rejected.' );
	xfacets_same( 'en', $calls[1]['body']['language'], 'The staging batch omitted its canonical language.' );
	xfacets_same( 1, $calls[2]['body']['manifest_revision'], 'Commit changed the manifest revision.' );
	xfacets_same( array( 'document', 'language', 'mapping_version', 'sync_contract_version' ), array_keys( $calls[3]['body'] ), 'Reconcile escaped its exact semantic envelope.' );
	xfacets_true( false === strpos( json_encode( $calls ), 'xfs-516-slot' ), 'A physical index leaked through a partition lifecycle envelope.' );
};

$tests['language_synonym_deploy_binds_language_and_committed_manifest_revision'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 11 );
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$captured = null;
	$transport = static function ( $url, $args ) use ( &$captured ) {
		$captured = array( 'url' => $url, 'body' => json_decode( $args['body'], true ) );
		return array(
			'response' => array( 'code' => 200 ),
			'body' => json_encode( array(
				'api_version' => 1,
				'slot' => 1,
				'state' => 'deployed',
				'synonym_contract_version' => 1,
				'language' => 'de',
				'manifest_revision' => 11,
				'synonym_revision' => '4',
				'rule_count' => 1,
			) ),
		);
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$result = $client->deploy_language_synonyms( 'de', 11, 4, array( array( 'id' => 'xf-4', 'expression' => 'schuhe, schuh' ) ) );

	xfacets_true( is_array( $result ), 'A valid language synonym deploy was rejected.' );
	xfacets_same( 'https://es-example.wpxfacets.com/api/v1/synonyms/deploy', $captured['url'], 'Synonyms used the wrong typed endpoint.' );
	xfacets_same( 11, $captured['body']['manifest_revision'], 'Synonym deploy was not bound to the committed manifest.' );
	xfacets_same( 'de', $captured['body']['language'], 'Synonym deploy lost its canonical language.' );
	xfacets_true( false === strpos( json_encode( $captured ), 'xfs-516-slot' ), 'A managed target leaked into synonym deployment.' );
};

$tests['incremental_partition_writes_reconcile_moves_and_group_stable_languages'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 1 );
	$GLOBALS['xfacets_gateway_options'][ XFacets_Gateway_Product_Adapter::MANIFEST_OPTION ] = array(
		array( 'language' => 'de' ), array( 'language' => 'en' ),
	);
	$GLOBALS['xfacets_gateway_product_languages'] = array( 41 => 'de', 42 => 'en' );
	$GLOBALS['xfacets_gateway_product_meta'] = array(
		41 => array( '_xfacets_sync_status' => array( 'indexed_language' => 'en' ) ),
		42 => array( '_xfacets_sync_status' => array( 'indexed_language' => 'en' ) ),
	);
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$calls = array();
	$transport = static function ( $url, $args ) use ( &$calls ) {
		$body = json_decode( $args['body'], true );
		$calls[] = array( 'url' => $url, 'body' => $body );
		if ( str_ends_with( $url, '/reconcile-language' ) ) {
			$response = array( 'api_version' => 1, 'sync_contract_version' => 1, 'slot' => 1, 'state' => 'reconciled', 'id' => 41, 'language' => 'de' );
		} else {
			$response = array( 'api_version' => 1, 'errors' => false, 'items' => array( array( 'id' => 42, 'result' => 'updated', 'status' => 200 ) ), 'mapping_version' => 'products-v1', 'product_limit' => 1000, 'slot' => 1, 'used_total' => 2, 'language' => 'en' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$adapter = new XFacets_Gateway_Product_Adapter( $client, new XFacets_Test_Gateway_Synonyms() );
	$result = $adapter->index_items( new XFacets_Test_Gateway_Indexable(), array( 41, 42 ) );

	xfacets_same( 2, count( $result['items'] ?? array() ), 'Incremental partition results lost a product.' );
	xfacets_true( str_ends_with( $calls[0]['url'], '/reconcile-language' ), 'A product language move did not use atomic reconcile.' );
	xfacets_same( 'de', $calls[0]['body']['language'], 'Reconcile targeted the wrong canonical language.' );
	xfacets_true( str_ends_with( $calls[1]['url'], '/api/v1/index' ), 'A stable-language update did not use normal indexing.' );
	xfacets_same( 'en', $calls[1]['body']['language'], 'The stable-language batch omitted its partition.' );
};

$tests['partition_search_and_suggest_put_language_outside_existing_dsl'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 1 );
	set_transient( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT, array(
		'cache_server_id' => 516, 'slot' => 1, 'revision' => 8, 'expires_at' => 1700000300,
		'query_dsl_v1' => true, 'suggestions' => true, 'suggestion_matches' => false,
	), 300 );
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$calls = array();
	$transport = static function ( $url, $args ) use ( &$calls ) {
		$calls[] = array( 'url' => $url, 'body' => json_decode( $args['body'], true ) );
		$response = str_ends_with( $url, '/search/suggest' ) ? xfacets_gateway_suggestion_response() : xfacets_gateway_search_response();
		$response['language'] = 'de';
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$body = ( new XFacets_Test_Query_Dsl_Builder() )->prepare_query_dsl_body( xfacets_gateway_search_request() );
	$suggest = array( 'query' => 'pixel', 'fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5.0 ) ), 'limits' => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ), 'catalog' => array( 'hide_out_of_stock' => false ) );

	xfacets_true( is_array( $client->search_products( $body, 'de' ) ), 'A partition search with a canonical language failed.' );
	xfacets_true( is_array( $client->suggest_products( $suggest, 'de' ) ), 'A partition suggestion with a canonical language failed.' );
	xfacets_same( json_decode( wp_json_encode( $body ), true ), $calls[0]['body']['body'], 'Adding a language changed the existing Query DSL.' );
	xfacets_same( 'de', $calls[0]['body']['language'], 'Search omitted its canonical language envelope.' );
	xfacets_same( 'de', $calls[1]['body']['language'], 'Suggestions omitted their canonical language envelope.' );
	$before = count( $calls );
	xfacets_error( $client->search_products( $body, '../de' ), 'xfacets_gateway_invalid_language', 'An invalid current language reached search.' );
	xfacets_same( $before, count( $calls ), 'Invalid-language search reached gateway HTTP.' );
};

$tests['partition_responses_require_the_requested_language_echo'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 1 );
	set_transient( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT, array(
		'cache_server_id' => 516, 'slot' => 1, 'revision' => 8, 'expires_at' => 1700000300,
		'query_dsl_v1' => true, 'suggestions' => true, 'suggestion_matches' => false,
	), 300 );
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$echo = 'de';
	$transport = static function ( $url ) use ( &$echo ) {
		if ( str_ends_with( $url, '/search/suggest' ) ) {
			$response = xfacets_gateway_suggestion_response();
		} elseif ( str_ends_with( $url, '/search' ) ) {
			$response = xfacets_gateway_search_response();
		} elseif ( str_ends_with( $url, '/delete' ) ) {
			$response = xfacets_gateway_delete_response();
		} else {
			$response = xfacets_gateway_index_response();
		}
		if ( null !== $echo ) {
			$response['language'] = $echo;
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$body = ( new XFacets_Test_Query_Dsl_Builder() )->prepare_query_dsl_body( xfacets_gateway_search_request() );
	$suggest = array( 'query' => 'pixel', 'fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5.0 ) ), 'limits' => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ), 'catalog' => array( 'hide_out_of_stock' => false ) );
	$operations = array(
		static fn() => $client->index_documents( xfacets_gateway_documents(), 'de' ),
		static fn() => $client->delete_documents( array( 41, 42 ), 'de' ),
		static fn() => $client->search_products( $body, 'de' ),
		static fn() => $client->suggest_products( $suggest, 'de' ),
	);
	foreach ( $operations as $operation ) {
		xfacets_true( is_array( $operation() ), 'A matching partition response language was rejected.' );
	}
	foreach ( array( 'en', null ) as $echo ) {
		foreach ( $operations as $operation ) {
			xfacets_error( $operation(), 'xfacets_gateway_invalid_response', 'A missing or wrong partition response language was accepted.' );
		}
	}
};

$tests['partition_status_binds_manifest_and_bounded_language_rows'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 7, 11 );
	$status = xfacets_gateway_provider_status( 'v3_partition_committed_ready' );
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$transport = static function () use ( &$status ) { return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) ); };
	$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );

	xfacets_same( $status, $client->status(), 'A valid partition-aware status projection was rejected.' );
	$status['products']['languages'][0]['physical_index'] = 'forbidden';
	$client->flush_entitlement();
	xfacets_error( $client->status(), 'xfacets_gateway_invalid_response', 'A physical field in a language status row was accepted.' );
};

$tests['requests_carry_a_correlation_id_the_gateway_accepts'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 1 );
	$GLOBALS['xfacets_gateway_uuid'] = '11111111-2222-4333-8444-555555555555';
	$sent = array();
	$transport = static function ( $url, $args ) use ( &$sent ) {
		$sent[] = $args['headers']['X-XFacets-Request-Id'] ?? null;
		$response = xfacets_gateway_index_response();
		$response['language'] = 'de';
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true );

	xfacets_true( is_array( $client->index_documents( xfacets_gateway_documents(), 'de' ) ), 'The indexing request failed.' );
	xfacets_count( 1, $sent, 'The client sent an unexpected number of gateway requests.' );
	xfacets_same( '11111111-2222-4333-8444-555555555555', $sent[0], 'The client did not send its correlation identifier.' );
	xfacets_true(
		1 === preg_match( XFacets_Gateway_Client::REQUEST_ID_PATTERN, (string) $sent[0] ),
		'The correlation identifier does not match the shape the gateway accepts.'
	);
};

$tests['gateway_failures_report_the_identifier_the_gateway_recorded'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 1 );
	$transport = static function () {
		return array(
			'response' => array( 'code' => 503 ),
			'headers'  => array( 'x-xfacets-request-id' => 'gateway-chosen-id-9' ),
			'body'     => json_encode( array(
				'error' => array( 'code' => 'service_unavailable', 'message' => 'The gateway could not complete the request.' ),
				'meta'  => array( 'api_version' => 1, 'request_id' => 'gateway-chosen-id-9' ),
			) ),
		);
	};
	$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true );

	$result = $client->index_documents( xfacets_gateway_documents(), 'de' );
	xfacets_error( $result, 'xfacets_gateway_service_unavailable', 'The gateway error code was not preserved.' );
	$data = $result->get_error_data();
	xfacets_same( 'gateway-chosen-id-9', $data['request_id'] ?? null, 'The identifier the gateway recorded was discarded.' );
	xfacets_same( 503, $data['status'] ?? null, 'The gateway status was discarded.' );
};

$tests['a_failure_before_the_gateway_reports_the_identifier_we_sent'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 1 );
	$GLOBALS['xfacets_gateway_uuid'] = '99999999-8888-4777-8666-555555555555';
	$transport = static function () {
		return new WP_Error( 'http_request_failed', 'Connection timed out.' );
	};
	$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true );

	$result = $client->index_documents( xfacets_gateway_documents(), 'de' );
	xfacets_error( $result, 'xfacets_gateway_transport_failed', 'A transport failure changed its error code.' );
	// The gateway may hold no record of this request; the identifier is still the one to search for.
	xfacets_same( '99999999-8888-4777-8666-555555555555', $result->get_error_data()['request_id'] ?? null, 'A pre-gateway failure lost its identifier.' );
};

/** Records the control-plane refresh of a waiting partition binding before a full sync. */
final class XFacets_Test_Gateway_Reuse_Control_Plane {
	public int $negotiations = 0;
	public array $assignment;

	public function __construct( array $assignment ) {
		$this->assignment = $assignment;
	}

	public function issue_gateway_entitlement( $assignment ) {
		return xfacets_gateway_entitlement( 1700000300 );
	}

	public function negotiate_language_partitions( $assignment ) {
		++$this->negotiations;

		return \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $this->assignment );
	}
}

/** @param array<int, array{0:string,1:string,2:int}> $rows Language, state and document count. */
function xfacets_gateway_partition_status( int $revision, ?int $manifest, array $rows ): array {
	$status = xfacets_gateway_provider_status( 'v3_partition_committed_ready', '0.25.11', $revision );
	$status['committed_manifest_revision'] = $manifest;
	$status['products']['state'] = 'sync_required';
	$status['products']['committed_manifest_searchable'] = true;
	$status['products']['languages'] = array();
	foreach ( $rows as list( $language, $state, $count ) ) {
		$status['products']['languages'][] = array( 'language' => $language, 'analyzer_profile' => 'de' === $language ? 'de' : 'en', 'state' => $state, 'document_count' => $count );
	}

	return $status;
}

/** Run one staged start through the real adapter and return the gateway requests it made. */
function xfacets_gateway_reuse_start( array $stored, array $refreshed, $status, ?XFacets_Test_Gateway_Reuse_Control_Plane &$control = null, array $catalogue = array( 'en' => 2 ) ) {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $stored;
	// This database's own record of an older manifest: a copy's or a former installation's.
	$GLOBALS['xfacets_gateway_options'][ XFacets_Gateway_Product_Adapter::MANIFEST_OPTION ] = array( array( 'language' => 'fr' ), array( 'language' => 'en' ) );
	$control = new XFacets_Test_Gateway_Reuse_Control_Plane( $refreshed );
	$calls   = array();
	$transport = static function ( $url, $args ) use ( &$calls, $status ) {
		$calls[] = array( 'url' => $url, 'body' => isset( $args['body'] ) ? json_decode( $args['body'], true ) : null );
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			return $status instanceof WP_Error ? $status : array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
		}
		$body = json_decode( $args['body'], true );
		$languages = array();
		foreach ( $body['languages'] as $entry ) {
			$languages[ $entry['language'] ] = $entry['eligible_products'];
		}

		return array( 'response' => array( 'code' => 201 ), 'body' => json_encode( array( 'api_version' => 1, 'sync_contract_version' => 1, 'slot' => 1, 'state' => 'started', 'session_id' => str_repeat( 'b', 32 ), 'manifest_revision' => $body['manifest_revision'], 'reserved_products' => array_sum( $languages ), 'languages' => $languages ) ) );
	};
	$client  = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$adapter = new XFacets_Gateway_Product_Adapter( $client, new XFacets_Test_Gateway_Synonyms(), null, null, null, new XFacets_Test_Gateway_Sync_Metadata() );
	$start   = new ReflectionMethod( XFacets_Gateway_Product_Adapter::class, 'start_language_sync' );
	$manifest = array();
	foreach ( $catalogue as $language => $eligible ) {
		$manifest[] = array( 'language' => $language, 'locale' => 'de' === $language ? 'de_DE' : 'en_US', 'analyzer_profile' => 'de' === $language ? 'de' : 'en', 'analyzer_resolution' => 'derived', 'eligible_products' => $eligible );
	}
	$result  = $start->invoke( $adapter, $manifest );

	return array( $result, $calls );
}

$tests['waiting_partition_refreshes_its_binding_and_retires_from_the_served_manifest'] = static function (): void {
	// The stored assignment predates reconciliation; the control plane now binds retained manifest 2.
	$refreshed = xfacets_gateway_partition_assignment( 9, 2 );
	$refreshed['requires_full_sync'] = true;
	$stored = xfacets_gateway_partition_assignment( 8, null );
	$stored['requires_full_sync'] = true;
	$status = xfacets_gateway_partition_status( 9, 2, array( array( 'de', 'connected', 4 ), array( 'en', 'connected', 1791 ), array( 'ro', 'empty', 0 ) ) );

	list( $result, $calls ) = xfacets_gateway_reuse_start( $stored, $refreshed, $status, $control );

	xfacets_true( is_array( $result ), 'A reclaimed slot could not start its staged replacement.' );
	xfacets_same( 1, $control->negotiations, 'A waiting partition binding was not refreshed before the full sync.' );
	xfacets_same( 2, \XFacets\Indexables\XFacets_Index_Slot_Assignment::current()->committed_manifest_revision(), 'The refreshed binding was not stored.' );
	xfacets_same( 2, count( $calls ), 'The start made unexpected gateway requests.' );
	xfacets_true( str_ends_with( $calls[0]['url'], '/api/v1/status' ), 'Retirements were not read from the served manifest.' );
	xfacets_same( 9, $calls[1]['body']['assignment_revision'], 'The start used the stale assignment revision.' );
	xfacets_same( 3, $calls[1]['body']['manifest_revision'], 'The replacement does not supersede the retained manifest.' );
	xfacets_same( array( 'de' ), $calls[1]['body']['retired_languages'], 'Retirements came from the local record instead of the served manifest.' );
	xfacets_same( 'retire_languages_v1', $calls[1]['body']['retirement_confirmation'], 'A retirement was sent without its confirmation.' );
};

$tests['served_positive_languages_that_become_empty_are_retired_in_place'] = static function (): void {
	$bound = xfacets_gateway_partition_assignment( 9, 2 );
	$bound['requires_full_sync'] = true;
	$cases = array(
		// [served rows, replacement catalogue, expected retirements]
		'reclaimed populated en now empty' => array( array( array( 'en', 'connected', 4 ) ), array( 'en' => 0 ), array( 'en' ) ),
		'same owner de positive to empty'  => array( array( array( 'de', 'connected', 2 ), array( 'en', 'connected', 3 ) ), array( 'de' => 0, 'en' => 2 ), array( 'de' ) ),
		'all-empty catalogue'              => array( array( array( 'de', 'sync_required', 2 ), array( 'en', 'connected', 3 ) ), array( 'de' => 0, 'en' => 0 ), array( 'de', 'en' ) ),
		'empty language recovers'          => array( array( array( 'de', 'empty', 0 ), array( 'en', 'connected', 3 ) ), array( 'de' => 2, 'en' => 3 ), array() ),
		'removed and empty both retire'    => array( array( array( 'de', 'connected', 2 ), array( 'en', 'connected', 3 ), array( 'ro', 'empty', 0 ) ), array( 'en' => 0 ), array( 'de', 'en' ) ),
	);
	foreach ( $cases as $label => list( $rows, $catalogue, $expected ) ) {
		$status = xfacets_gateway_partition_status( 9, 2, $rows );
		list( $result, $calls ) = xfacets_gateway_reuse_start( $bound, $bound, $status, $control, $catalogue );
		xfacets_true( is_array( $result ), $label . ': the replacement could not start.' );
		$start = end( $calls );
		xfacets_same( $expected, $start['body']['retired_languages'], $label . ': retirements were derived from names, not eligible counts.' );
		xfacets_same( empty( $expected ) ? null : 'retire_languages_v1', $start['body']['retirement_confirmation'], $label . ': wrong retirement confirmation.' );
		xfacets_same( array_sum( $catalogue ), $start['body']['quota_reservation']['reserved_products'], $label . ': wrong reservation.' );
	}
};

$tests['only_a_zero_eligible_language_may_also_be_retired'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 2 );
	$sent = array();
	$transport = static function ( $url, $args ) use ( &$sent ) {
		$body = json_decode( $args['body'], true );
		$sent[] = $body;
		return array( 'response' => array( 'code' => 201 ), 'body' => json_encode( array( 'api_version' => 1, 'sync_contract_version' => 1, 'slot' => 1, 'state' => 'started', 'session_id' => str_repeat( 'c', 32 ), 'manifest_revision' => 3, 'reserved_products' => 1, 'languages' => array( 'de' => 0, 'en' => 1 ) ) ) );
	};
	$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true );
	$config = array( 'analyzer' => array( 'locale' => 'en_US', 'profile' => 'en', 'resolution' => 'derived' ), 'metadata' => xfacets_gateway_sync_metadata(), 'synonym_rules' => array() );
	$config['metadata']['synonym_rule_count'] = 0;
	$languages = array(
		array( 'language' => 'de', 'eligible_products' => 0, 'configuration' => array_replace_recursive( $config, array( 'analyzer' => array( 'locale' => 'de_DE', 'profile' => 'de' ) ) ) ),
		array( 'language' => 'en', 'eligible_products' => 1, 'configuration' => $config ),
	);

	xfacets_true( is_array( $client->language_sync_start( $languages, 3, array( 'de' ) ) ), 'An emptied language could not be retired in place.' );
	xfacets_same( array( 'de' ), $sent[0]['retired_languages'] ?? null, 'The emptied retirement was not sent.' );
	xfacets_error( $client->language_sync_start( $languages, 3, array( 'en' ) ), 'xfacets_gateway_invalid_language_manifest', 'A language was both rebuilt and retired.' );
	xfacets_same( 1, count( $sent ), 'An invalid overlap reached the gateway.' );
};

$tests['unbound_partition_retires_nothing_and_status_failure_stops_the_start'] = static function (): void {
	$unbound = xfacets_gateway_partition_assignment( 9, null );
	$unbound['requires_full_sync'] = true;
	list( $result, $calls ) = xfacets_gateway_reuse_start( $unbound, $unbound, new WP_Error( 'unused', 'unused' ) );
	xfacets_true( is_array( $result ), 'An unbound bootstrap start failed.' );
	xfacets_same( 1, count( $calls ), 'An unbound bootstrap read a manifest it does not have.' );
	xfacets_same( array(), $calls[0]['body']['retired_languages'], 'A local record retired languages the slot never committed.' );
	xfacets_same( null, $calls[0]['body']['retirement_confirmation'], 'A bootstrap carried a retirement confirmation.' );

	$bound = xfacets_gateway_partition_assignment( 9, 2 );
	$bound['requires_full_sync'] = true;
	list( $failed, $failed_calls ) = xfacets_gateway_reuse_start( $bound, $bound, new WP_Error( 'http_request_failed', 'Connection timed out.' ) );
	xfacets_error( $failed, 'xfacets_gateway_transport_failed', 'An unreadable served manifest did not stop the start.' );
	xfacets_same( 1, count( $failed_calls ), 'A start was sent without verified retirements.' );
};

$tests['connected_partition_keeps_its_binding_without_a_control_plane_call'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 4 );
	$control = new XFacets_Test_Gateway_Reuse_Control_Plane( xfacets_gateway_partition_assignment( 9, 7 ) );
	$client  = new XFacets_Gateway_Client( static fn() => new WP_Error( 'unused', 'unused' ), $control, static fn() => 1700000000, true );

	$assignment = $client->enable_language_partitions();
	xfacets_same( 4, $assignment->committed_manifest_revision(), 'A connected binding was replaced before its own acknowledgement.' );
	xfacets_same( 0, $control->negotiations, 'A connected partition contacted the control plane.' );
};

$tests['partition_status_accepts_only_document_free_empty_languages'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 1 );
	$status = xfacets_gateway_partition_status( 8, 1, array( array( 'de', 'empty', 0 ), array( 'en', 'connected', 12 ) ) );
	$status['products']['state'] = 'connected';
	$transport = static function () use ( &$status ) { return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) ); };
	$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true );

	xfacets_same( $status, $client->status(), 'The gateway projection of an empty committed language was rejected.' );
	$status['products']['languages'][0]['document_count'] = 3;
	$client->flush_entitlement();
	xfacets_error( $client->status(), 'xfacets_gateway_invalid_response', 'An empty language claiming documents was accepted.' );
};

$tests['an_all_empty_committed_manifest_is_a_valid_connected_status'] = static function (): void {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_partition_assignment( 8, 5 );
	// The exact projection gateway status returned for an all-empty manifest in the real runtime.
	$status = xfacets_gateway_partition_status( 8, 5, array( array( 'de', 'empty', 0 ), array( 'en', 'empty', 0 ) ) );
	$status['products'] = array_merge( $status['products'], array( 'state' => 'connected', 'exists' => false, 'compatible' => true, 'mapping_version' => null, 'document_count' => 0 ) );
	$transport = static function () use ( &$status ) { return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) ); };
	$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true );

	xfacets_same( $status, $client->status(), 'An all-empty committed manifest was rejected, so it could never sync back.' );
	foreach ( array(
		'documents in an empty catalogue' => array( 'document_count', 3 ),
		'an index in an empty catalogue'  => array( 'exists', true ),
		'not searchable but ready'        => array( 'committed_manifest_searchable', false ),
		'not connected but ready'         => array( 'state', 'syncing' ),
	) as $label => list( $key, $value ) ) {
		$changed = $status;
		$changed['products'][ $key ] = $value;
		$transport_changed = static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $changed ) );
		$other = new XFacets_Gateway_Client( $transport_changed, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true );
		xfacets_error( $other->status(), 'xfacets_gateway_invalid_response', $label );
	}
	$mixed = xfacets_gateway_partition_status( 8, 5, array( array( 'de', 'empty', 0 ), array( 'en', 'connected', 2 ) ) );
	$mixed['products'] = array_merge( $mixed['products'], array( 'state' => 'connected', 'exists' => false, 'compatible' => true, 'mapping_version' => null, 'document_count' => 0 ) );
	$mixed_client = new XFacets_Gateway_Client( static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $mixed ) ), new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true );
	xfacets_error( $mixed_client->status(), 'xfacets_gateway_invalid_response', 'A populated manifest kept the legacy readiness invariants.' );
};

/**
 * XFT-173 E6: managed indexing, search and suggestions run only on language partitions. A stored
 * `legacy_v1` assignment, in the 10-key shape from before partitions or the 12-key `legacy_v1`
 * shape, is refused with one typed error before any control-plane or gateway request, whether or
 * not search capabilities are cached. Stored retired assignments do not reopen status or reset.
 */
$tests['legacy_assignments_refuse_direct_managed_operations_before_any_request'] = static function (): void {
	$body    = ( new XFacets_Test_Query_Dsl_Builder() )->prepare_query_dsl_body( xfacets_gateway_search_request() );
	$suggest = array( 'query' => 'pixel', 'fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5 ) ), 'limits' => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ), 'catalog' => array( 'hide_out_of_stock' => false ) );
	foreach ( array( '10-key' => array_diff_key( xfacets_gateway_legacy_mode_assignment(), array_flip( array( 'index_mode', 'committed_manifest_revision' ) ) ), '12-key legacy_v1' => xfacets_gateway_legacy_mode_assignment() ) as $shape => $stored ) {
		foreach ( array( 'cached capabilities' => true, 'no capabilities' => false ) as $caps => $cached ) {
			foreach ( array( 'de', null ) as $language ) {
				$operations = array(
					'status' => static fn( $client ) => $client->status(),
					'reset' => static fn( $client ) => $client->reset_product_index(),
					're-bind' => static fn( $client ) => $client->enable_language_partitions(),
					'index'   => static fn( $client ) => $client->index_documents( xfacets_gateway_documents(), $language ),
					'delete'  => static fn( $client ) => $client->delete_documents( array( 41, 42 ), $language ),
					'search'  => static fn( $client ) => $client->search_products( $body, $language ),
					'suggest' => static fn( $client ) => $client->suggest_products( $suggest, $language ),
				);
				foreach ( $operations as $name => $operation ) {
					$label = sprintf( '%s, %s, %s, %s', $shape, $caps, $language ?? 'no language', $name );
					xfacets_gateway_reset();
					$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $stored;
					if ( $cached ) {
						xfacets_gateway_cache_capabilities( 7 );
					}
					$transients = $GLOBALS['xfacets_gateway_transients'];
					$control    = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
					$urls       = array();
					$client     = new XFacets_Gateway_Client( xfacets_gateway_legacy_transport( $urls ), $control, static fn() => 1700000000, true );
					$result     = $operation( $client );

					xfacets_gateway_assert_partition_sync_required( $result, $label, array( 'search' => 'query_dsl_unavailable', 'suggest' => 'suggestions_unavailable' )[ $name ] ?? 'missing_assignment' );
					xfacets_same( null, $result->get_error_data(), $label . ': a refusal before any request carried request data.' );
					xfacets_same( array(), $urls, $label . ': a legacy assignment reached the gateway.' );
					xfacets_same( 0, $control->calls, $label . ': a legacy assignment requested an entitlement.' );
					xfacets_same( 0, $control->reset_calls, $label . ': a legacy assignment reset the product index.' );
					xfacets_same( $stored, $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ], $label . ': the refusal changed the stored assignment.' );
					xfacets_same( $transients, $GLOBALS['xfacets_gateway_transients'], $label . ': the refusal changed cached capabilities or entitlement.' );
				}
			}
		}
	}
};

/**
 * The real adapter paths the indexer and storefront use reach the same refusal. Suggestions resolve
 * the Search Bar matching modes first through the existing status read, which remains available to
 * a legacy assignment: without cached capabilities that is one status request, never a suggestion.
 */
$tests['legacy_assignments_refuse_the_real_adapter_operations'] = static function (): void {
	$runtime = array( 'minimum_characters' => 3, 'product_limit' => 5, 'completion_limit' => 6, 'featured_limit' => 4 );
	$operations = array(
		'index_items'  => static fn( $adapter ) => $adapter->index_items( new XFacets_Test_Gateway_Indexable(), array( 41, 42 ) ),
		'delete_items' => static fn( $adapter ) => $adapter->delete_items( array( 41, '42', 42 ) ),
		'search'       => static fn( $adapter ) => $adapter->search( xfacets_gateway_search_request() ),
		'suggest'      => static fn( $adapter ) => $adapter->suggest( 'pixel', $runtime ),
	);
	foreach ( array( '10-key' => array_diff_key( xfacets_gateway_legacy_mode_assignment(), array_flip( array( 'index_mode', 'committed_manifest_revision' ) ) ), '12-key legacy_v1' => xfacets_gateway_legacy_mode_assignment() ) as $shape => $stored ) {
		foreach ( array( 'cached capabilities' => true, 'no capabilities' => false ) as $caps => $cached ) {
			foreach ( $operations as $name => $operation ) {
				$label = sprintf( '%s, %s, %s', $shape, $caps, $name );
				xfacets_gateway_reset();
				$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $stored;
				if ( $cached ) {
					xfacets_gateway_cache_capabilities( 7 );
				}
				$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
				$urls    = array();
				$client  = new XFacets_Gateway_Client( xfacets_gateway_legacy_transport( $urls ), $control, static fn() => 1700000000, true );
				$adapter = new XFacets_Gateway_Product_Adapter(
					$client,
					new XFacets_Test_Gateway_Synonyms(),
					new XFacets_Test_Gateway_Search_Config(),
					new XFacets_Test_Gateway_Search_Registry(),
					new XFacets_Test_Query_Dsl_Builder()
				);
				try {
					$GLOBALS['xfacets_test_language_context'] = array( 'adapter' => 'polylang', 'language' => 'de', 'provider_language' => 'de', 'locale' => 'de_DE' );
					$GLOBALS['xfacets_test_current_language'] = 'de';
					$result = $operation( $adapter );
				} finally {
					$GLOBALS['xfacets_test_language_context'] = null;
				}
				$status_read = false;

				xfacets_gateway_assert_partition_sync_required( $result, $label, array( 'search' => 'query_dsl_unavailable', 'suggest' => 'suggestions_unavailable' )[ $name ] ?? 'missing_assignment' );
				xfacets_same( $status_read ? array( 'https://es-example.wpxfacets.com/api/v1/status' ) : array(), $urls, $label . ': a legacy assignment reached a managed product operation.' );
				xfacets_same( $status_read ? 1 : 0, $control->calls, $label . ': a legacy assignment requested an unexpected entitlement.' );
				xfacets_same( 0, $control->reset_calls, $label . ': a legacy assignment reset the product index.' );
				xfacets_same( $stored, $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ], $label . ': the refusal changed the stored assignment.' );
			}
		}
	}
};

/** Disabled transport, invalid input and a missing assignment keep their existing errors first. */
$tests['legacy_refusal_keeps_disabled_invalid_and_missing_assignment_precedence'] = static function (): void {
	$body    = ( new XFacets_Test_Query_Dsl_Builder() )->prepare_query_dsl_body( xfacets_gateway_search_request() );
	$suggest = array( 'query' => 'pixel', 'fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5 ) ), 'limits' => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ), 'catalog' => array( 'hide_out_of_stock' => false ) );
	$invalid = xfacets_gateway_documents();
	$invalid[0]['document']['post_parent'] = 99;
	$valid = array(
		'index'   => static fn( $client ) => $client->index_documents( xfacets_gateway_documents(), 'de' ),
		'delete'  => static fn( $client ) => $client->delete_documents( array( 41, 42 ), 'de' ),
		'search'  => static fn( $client ) => $client->search_products( $body, 'de' ),
		'suggest' => static fn( $client ) => $client->suggest_products( $suggest, 'de' ),
	);
	$invalid_operations = array(
		'xfacets_gateway_invalid_documents'          => static fn( $client ) => $client->index_documents( $invalid, 'de' ),
		'xfacets_gateway_invalid_delete_ids'         => static fn( $client ) => $client->delete_documents( array(), 'de' ),
		'xfacets_gateway_invalid_search_request'     => static fn( $client ) => $client->search_products( array( 'script' => 'x' ), 'de' ),
		'xfacets_gateway_invalid_suggestion_request' => static fn( $client ) => $client->suggest_products( array( 'query' => 'pixel' ), 'de' ),
	);
	foreach ( array( '10-key' => array_diff_key( xfacets_gateway_legacy_mode_assignment(), array_flip( array( 'index_mode', 'committed_manifest_revision' ) ) ), '12-key legacy_v1' => xfacets_gateway_legacy_mode_assignment() ) as $shape => $stored ) {
		foreach ( $valid as $name => $operation ) {
			xfacets_gateway_reset();
			$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $stored;
			$urls    = array();
			$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
			$client  = new XFacets_Gateway_Client( xfacets_gateway_legacy_transport( $urls ), $control, static fn() => 1700000000, false );
			xfacets_error( $operation( $client ), 'xfacets_gateway_disabled', "{$shape}, {$name}: a disabled transport did not report itself first." );
			xfacets_same( array(), $urls, "{$shape}, {$name}: a disabled transport reached the gateway." );
			xfacets_same( 0, $control->calls, "{$shape}, {$name}: a disabled transport requested an entitlement." );
		}
		foreach ( $invalid_operations as $code => $operation ) {
			xfacets_gateway_reset();
			$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $stored;
			$urls    = array();
			$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
			$client  = new XFacets_Gateway_Client( xfacets_gateway_legacy_transport( $urls ), $control, static fn() => 1700000000, true );
			xfacets_error( $operation( $client ), $code, "{$shape}: invalid input did not keep its own error." );
			xfacets_same( array(), $urls, "{$shape}: invalid input reached the gateway." );
			xfacets_same( 0, $control->calls, "{$shape}: invalid input requested an entitlement." );
		}
	}

	$missing = array( 'index' => 'xfacets_gateway_missing_assignment', 'delete' => 'xfacets_gateway_missing_assignment', 'search' => 'xfacets_gateway_query_dsl_unavailable', 'suggest' => 'xfacets_gateway_suggestions_unavailable' );
	foreach ( $valid as $name => $operation ) {
		xfacets_gateway_reset();
		unset( $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] );
		$urls    = array();
		$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
		$client  = new XFacets_Gateway_Client( xfacets_gateway_legacy_transport( $urls ), $control, static fn() => 1700000000, true );
		xfacets_error( $operation( $client ), $missing[ $name ], "{$name}: a missing assignment changed its error." );
		xfacets_same( array(), $urls, "{$name}: a missing assignment reached the gateway." );
		xfacets_same( 0, $control->calls, "{$name}: a missing assignment requested an entitlement." );
	}
};

/**
 * Capability resolution can observe a different stored assignment than the operation then uses.
 * The refusal binds the assignment the operation actually selects: one reread after resolution.
 */
$tests['an_assignment_that_turns_legacy_during_capability_resolution_is_refused'] = static function (): void {
	$body    = ( new XFacets_Test_Query_Dsl_Builder() )->prepare_query_dsl_body( xfacets_gateway_search_request() );
	$suggest = array( 'query' => 'pixel', 'fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5 ) ), 'limits' => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ), 'catalog' => array( 'hide_out_of_stock' => false ) );
	$operations = array(
		'search'  => static fn( $client ) => $client->search_products( $body, 'de' ),
		'suggest' => static fn( $client ) => $client->suggest_products( $suggest, 'de' ),
	);
	foreach ( array( '10-key' => array_diff_key( xfacets_gateway_legacy_mode_assignment(), array_flip( array( 'index_mode', 'committed_manifest_revision' ) ) ), '12-key legacy_v1' => xfacets_gateway_legacy_mode_assignment() ) as $shape => $legacy ) {
		foreach ( $operations as $name => $operation ) {
			xfacets_gateway_reset();
			$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
			$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
			$urls    = array();
			$legacy_routes = xfacets_gateway_legacy_transport( $urls );
			$transport = static function ( $url, $args ) use ( &$urls, $legacy, $legacy_routes ) {
				if ( ! str_ends_with( $url, '/api/v1/status' ) ) {
					return $legacy_routes( $url, $args );
				}
				$urls[] = $url;
				// Another process stores a legacy assignment while this status is in flight.
				$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $legacy;
				return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( xfacets_gateway_committed_status() ) );
			};
			$client = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );

			xfacets_gateway_assert_partition_sync_required( $operation( $client ), "{$shape}, {$name}" );
			xfacets_same( array( 'https://es-example.wpxfacets.com/api/v1/status' ), $urls, "{$shape}, {$name}: the reread legacy assignment reached a managed operation." );
			xfacets_same( 1, $control->calls, "{$shape}, {$name}: capability resolution was not the only entitlement." );
			xfacets_same( 0, $control->reset_calls, "{$shape}, {$name}: the refusal reset the product index." );
			xfacets_same( $legacy, $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ], "{$shape}, {$name}: the refusal changed the stored assignment." );
		}
	}
};

/** Q2 stays deferred: a waiting partition keeps its retained reads while a full sync is required. */
$tests['waiting_partition_reads_are_not_refused_while_a_full_sync_is_required'] = static function (): void {
	xfacets_gateway_reset();
	$waiting = xfacets_gateway_partition_assignment( 8, null );
	$waiting['requires_full_sync'] = true;
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $waiting;
	xfacets_gateway_cache_capabilities( 8 );
	$control = new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) );
	$urls    = array();
	$transport = static function ( $url ) use ( &$urls ) {
		$urls[] = $url;
		$response = str_ends_with( $url, '/search/suggest' ) ? xfacets_gateway_suggestion_response() : xfacets_gateway_search_response();
		$response['language'] = 'de';
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	$client  = new XFacets_Gateway_Client( $transport, $control, static fn() => 1700000000, true );
	$body    = ( new XFacets_Test_Query_Dsl_Builder() )->prepare_query_dsl_body( xfacets_gateway_search_request() );
	$suggest = array( 'query' => 'pixel', 'fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5 ) ), 'limits' => array( 'products' => 5, 'completions' => 6, 'featured' => 4 ), 'catalog' => array( 'hide_out_of_stock' => false ) );

	xfacets_true( is_array( $client->search_products( $body, 'de' ) ), 'A waiting partition lost its retained search.' );
	xfacets_true( is_array( $client->suggest_products( $suggest, 'de' ) ), 'A waiting partition lost its retained suggestions.' );
	xfacets_same( array( 'https://es-example.wpxfacets.com/api/v1/search', 'https://es-example.wpxfacets.com/api/v1/search/suggest' ), $urls, 'Waiting partition reads used unexpected requests.' );
	xfacets_same( 0, $control->reset_calls, 'A waiting partition read reset the product index.' );
	xfacets_same( $waiting, $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ], 'A waiting partition read changed the stored assignment.' );
};


/** Real client transport harness for the explicitly injected inactive submitted-query policy. */
function xfacets_submitted_harness( $capability, array &$calls, ?callable $reply = null, bool $injected = true ): XFacets_Gateway_Client {
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$transport = static function ( $url, $args ) use ( $capability, &$calls, $reply ) {
		$calls[] = array( 'url' => $url, 'args' => $args );
		if ( str_ends_with( $url, '/api/v1/status' ) ) {
			$status = xfacets_gateway_committed_status();
			if ( 'absent' !== $capability ) {
				$status['capabilities']['submitted_hybrid_v1'] = $capability;
			}
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
		}
		$payload = json_decode( $args['body'], true );
		if ( null !== $reply ) {
			return $reply( $payload );
		}
		if ( 2 === $payload['query_contract_version'] ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => file_get_contents( __DIR__ . '/fixtures/submitted-search-hybrid-v2.json' ) );
		}
		$response = xfacets_gateway_search_response();
		$response['language'] = 'de';
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $response ) );
	};
	return new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true, $injected ? new XFacets_Submitted_Search_Adapter() : null );
}

$tests['admin_semantic_progress_requires_opt_in_and_exact_fresh_catalogue'] = static function (): void {
	xfacets_gateway_reset();
	$option = \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME;
	$GLOBALS['xfacets_gateway_options'][ $option ] = xfacets_gateway_committed_assignment();
	$projection = array(
		'schema_version' => 1, 'available_to_enable' => null, 'enabled' => true,
		'state' => 'preparing', 'coverage_observation' => 'advisory', 'committed_manifest_revision' => 11,
		'languages' => array(
			array( 'language' => 'de', 'eligible_products' => 12, 'coverage' => 'complete' ),
			array( 'language' => 'en', 'eligible_products' => 8, 'coverage' => 'not_proven' ),
		),
	);
	$calls = 0;
	$allowed = true;
	$race = false;
	$transit = static function ( $url, $args ) use ( &$projection, &$calls, &$race, $option ) {
		++$calls;
		$status = xfacets_gateway_committed_status();
		if ( null !== $projection && str_contains( $args['headers'][ XFacets_Gateway_Client::STATUS_FEATURES_HEADER ], XFacets_Gateway_Client::SEMANTIC_STATUS_FEATURE ) ) {
			$status['semantic_search'] = $projection;
		}
		if ( $race ) {
			$GLOBALS['xfacets_gateway_options'][ $option ] = xfacets_gateway_committed_assignment( 1, 8 );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
	};
	$client = new XFacets_Gateway_Client( $transit, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000,
		true, new XFacets_Submitted_Search_Adapter(), semantic_gate: static function () use ( &$allowed ): bool { return $allowed; } );
	xfacets_same( xfacets_gateway_committed_status(), $client->status(), 'Ordinary status requested the admin projection.' );
	xfacets_same( array( 'state' => 'preparing', 'languages' => array( 'de' => 'complete', 'en' => 'not_proven' ) ),
		$client->semantic_search_status(), 'Valid partial language coverage was not retained.' );
	$original = $projection;
	$projection['committed_manifest_revision'] = 12;
	xfacets_same( null, $client->semantic_search_status(), 'Different generation coverage was accepted.' );
	$projection = $original;
	$projection['languages'][1]['language'] = 'de';
	xfacets_same( null, $client->semantic_search_status(), 'Duplicate language coverage was accepted.' );
	$projection = null;
	xfacets_same( null, $client->semantic_search_status(), 'A gateway without this observation implied readiness.' );
	$projection = $original;
	$race = true;
	xfacets_same( null, $client->semantic_search_status(), 'A changed assignment published old coverage.' );
	$before = $calls;
	$allowed = false;
	xfacets_same( null, $client->semantic_search_status(), 'Withdrawn consent published coverage.' );
	xfacets_same( $before, $calls, 'The local-off observation called the gateway.' );
};

$tests['semantic_search_status_requests_and_validates_opt_in_progress_counts'] = static function (): void {
	xfacets_gateway_reset();
	$option = \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME;
	$GLOBALS['xfacets_gateway_options'][ $option ] = xfacets_gateway_committed_assignment();
	$last_features = '';
	$projection = array(
		'schema_version' => 1, 'available_to_enable' => null, 'enabled' => true, 'state' => 'preparing',
		'coverage_observation' => 'advisory', 'committed_manifest_revision' => 11,
		'languages' => array(
			array( 'language' => 'de', 'eligible_products' => 12, 'coverage' => 'complete', 'covered_products' => 11, 'total_products' => 12 ),
			array( 'language' => 'en', 'eligible_products' => 8, 'coverage' => 'not_proven', 'covered_products' => 3, 'total_products' => 8 ),
		),
	);
	$transit = static function ( $url, $args ) use ( &$projection, &$last_features ) {
		$last_features = (string) ( $args['headers'][ XFacets_Gateway_Client::STATUS_FEATURES_HEADER ] ?? '' );
		$status = xfacets_gateway_committed_status();
		if ( str_contains( $last_features, XFacets_Gateway_Client::SEMANTIC_PROGRESS_FEATURE ) ) {
			$status['semantic_search'] = $projection;
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $status ) );
	};
	$client = new XFacets_Gateway_Client( $transit, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000,
		true, new XFacets_Submitted_Search_Adapter(), semantic_gate: static fn(): bool => true );
	$observed = $client->semantic_search_status();
	xfacets_contains( XFacets_Gateway_Client::SEMANTIC_PROGRESS_FEATURE, $last_features, 'Semantic status did not opt into progress counts.' );
	xfacets_same(
		array(
			'state'     => 'preparing',
			'languages' => array( 'de' => 'complete', 'en' => 'not_proven' ),
			'progress'  => array(
				'de' => array( 'covered' => 11, 'total' => 12 ),
				'en' => array( 'covered' => 3, 'total' => 8 ),
			),
		),
		$observed,
		'Validated progress counts (including complete-with-incremental-edit) were not preserved.'
	);
	$valid = $projection;
	$projection['languages'][1]['covered_products'] = 9;
	xfacets_same( null, $client->semantic_search_status(), 'Progress with covered > total was accepted.' );
	$projection = $valid;
	unset( $projection['languages'][1]['total_products'] );
	xfacets_same( null, $client->semantic_search_status(), 'Half-present progress keys were accepted.' );
	$projection = $valid;
	$projection['languages'][1]['extra_field'] = 1;
	xfacets_same( null, $client->semantic_search_status(), 'Unknown extra key on progress row was accepted.' );
	$projection = $valid;
	$projection['languages'][1]['covered_products'] = -1;
	xfacets_same( null, $client->semantic_search_status(), 'Negative covered_products was accepted.' );
};

/** Exact local_global_text_v1 fixture; deliberately not the storefront builder profile. */
function xfacets_submitted_body(): array {
	return array( 'query' => array( 'multi_match' => array( 'query' => 'red trail shoes', 'fields' => array( 'post_title^5', 'post_excerpt^2', 'post_content^2' ) ) ), 'from' => 0, 'size' => 10, 'track_total_hits' => true );
}

$tests['submitted_negotiation_defaults_to_v1_for_old_false_and_unknown_capability'] = static function (): void {
	foreach ( array( 'absent', false, 'true', 1, null ) as $capability ) {
		$calls = array();
		$client = xfacets_submitted_harness( $capability, $calls );
		$result = $client->search_submitted_products( xfacets_submitted_body(), 'de', 'red trail shoes' );
		xfacets_false( is_wp_error( $result ), 'A non-ready capability broke existing lexical search.' );
		$posts = array_values( array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ) );
		xfacets_count( 1, $posts, 'Negotiation sent more than one search.' );
		$envelope = json_decode( $posts[0]['args']['body'], true );
		xfacets_same( 1, $envelope['query_contract_version'], 'Unproven capability enabled v2.' );
		xfacets_false( isset( $envelope['semantic'] ), 'A v1 request carried semantic data.' );
		xfacets_same( 30, $posts[0]['args']['timeout'], 'Negotiated v1 changed its transport timeout.' );
	}
};

$tests['submitted_policy_is_inactive_and_regular_search_stays_v1_even_when_injected'] = static function (): void {
	foreach ( array( false, true ) as $injected ) {
		$calls = array();
		$client = xfacets_submitted_harness( 'absent', $calls, null, $injected );
		$result = $client->search_products( xfacets_submitted_body(), 'de' );
		xfacets_false( is_wp_error( $result ), 'Regular lexical search failed.' );
		foreach ( $calls as $call ) {
			if ( 'GET' === $call['args']['method'] ) {
				xfacets_same( $injected, str_contains( $call['args']['headers'][ XFacets_Gateway_Client::STATUS_FEATURES_HEADER ], 'submitted_hybrid_v1' ), 'Status opt-in escaped explicit composition.' );
			} else {
				xfacets_same( 1, json_decode( $call['args']['body'], true )['query_contract_version'], 'Generic facet search became semantic.' );
			}
		}
	}
};

$tests['submitted_provider_produced_hybrid_fixture_is_accepted_without_catalogue_count'] = static function (): void {
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls );
	$adapter = new XFacets_Gateway_Product_Adapter( $client );
	$result = $adapter->search_submitted( (object) array( 'query_dsl_body' => xfacets_submitted_body() ), 'de', 'red trail shoes' );
	xfacets_false( is_wp_error( $result ), 'Actual provider fusion/outcome JSON was refused.' );
	xfacets_same( null, $result['count'], 'Hybrid candidates were presented as a catalogue count.' );
	xfacets_same( 'gte', $result['count_rel'], 'Hybrid lower bound relation was lost.' );
	xfacets_same( 2, $result['search']['window']['available'], 'Window was lost.' );
	$bad = xfacets_submitted_body();
	$bad['post_filter'] = array( 'term' => array( 'post_status' => 'publish' ) );
	$policy = new XFacets_Submitted_Search_Adapter();
	$fixture = json_decode( file_get_contents( __DIR__ . '/fixtures/submitted-search-hybrid-v2.json' ), true );
	xfacets_false( $policy->valid_response( $fixture, $bad, 'red trail shoes' ), 'Hybrid output bypassed an unsupported predicate.' );
	xfacets_false( $policy->valid_response( $fixture, xfacets_submitted_body(), 'different query' ), 'Hybrid output mismatched the submitted expression.' );
	foreach ( array( '', '<b></b>', str_repeat( 'ă', 101 ) ) as $expression ) {
		$body = xfacets_submitted_body();
		$body['query']['multi_match']['query'] = $expression;
		xfacets_false( $policy->valid_response( $fixture, $body, $expression ), 'Semantically ineligible expression accepted as hybrid.' );
	}
	xfacets_same( array(), $result['aggregations'], 'Hybrid unexpectedly populated facet counts.' );
	xfacets_same( array( array( 'post_id' => 41 ), array( 'post_id' => 42 ) ), $result['items'], 'Public ranking IDs were lost.' );
	xfacets_same( 40, end( $calls )['args']['timeout'], 'Local v2 transport cannot accommodate gateway deadline.' );
	$envelope = json_decode( end( $calls )['args']['body'], true );
	xfacets_same( xfacets_submitted_body(), $envelope['body'], 'Adapter rewrote the lexical body.' );
	xfacets_same( array( 'contract_version' => 1, 'surface' => 'submitted_global_v1', 'expression' => 'red trail shoes' ), $envelope['semantic'], 'Wrong submitted contract.' );
};

$tests['submitted_custom_dsl_and_lexical_errors_are_preserved_without_retry'] = static function (): void {
	$body = xfacets_submitted_body();
	$body['query'] = array( 'bool' => array( 'must' => array( $body['query'] ) ) );
	$body['post_filter'] = array( 'term' => array( 'post_status' => 'publish' ) );
	$body['aggs'] = array( 'brands' => array( 'terms' => array( 'field' => 'post_tax.product_brand.slug' ) ) );
	$body['_source'] = array( 'post_id', 'post_title' );
	$body['sort'] = array( array( 'post_id' => 'asc' ) );
	$calls = array();
	$expected = xfacets_gateway_search_response();
	$expected['language'] = 'de';
	$expected['query_contract_version'] = 2;
	$expected['search'] = array( 'mode' => 'lexical', 'reason' => 'unsupported_profile', 'window' => null );
	$client = xfacets_submitted_harness( true, $calls, static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $expected ) ) );
	$result = $client->search_submitted_products( $body, 'de', 'red trail shoes' );
	xfacets_same( $expected, $result, 'Original lexical result/aggregations were changed.' );
	xfacets_same( $body, json_decode( end( $calls )['args']['body'], true )['body'], 'Hook-customized DSL was rewritten.' );
	$expected['result']['hits']['total']['relation'] = 'gte';
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls, static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $expected ) ) );
	xfacets_same( $expected, $client->search_submitted_products( $body, 'de', 'red trail shoes' ), 'V2 lexical lower-bound result was changed.' );
	foreach ( array( 400, 403, 409, 503 ) as $code ) {
		$calls = array();
		$client = xfacets_submitted_harness( true, $calls, static fn() => array( 'response' => array( 'code' => $code ), 'body' => '{"error":{"code":"fixture_refused"}}' ) );
		xfacets_error( $client->search_submitted_products( $body, 'de', 'red trail shoes' ), 'xfacets_gateway_fixture_refused', 'Remote error was hidden.' );
		xfacets_count( 1, array_filter( $calls, static fn( $call ) => 'POST' === $call['args']['method'] ), 'Protocol error caused a duplicate or downgrade retry.' );
	}
};

$tests['submitted_malformed_modes_echoes_windows_and_public_results_fail_closed'] = static function (): void {
	$fixture = json_decode( file_get_contents( __DIR__ . '/fixtures/submitted-search-hybrid-v2.json' ), true );
	$mutations = array(
		static function ( &$r ) { $r['query_contract_version'] = 1; },
		static function ( &$r ) { $r['slot'] = 2; },
		static function ( &$r ) { $r['language'] = 'en'; },
		static function ( &$r ) { $r['mapping_version'] = 'products-v2'; },
		static function ( &$r ) { $r['search']['mode'] = 'semantic'; },
		static function ( &$r ) { $r['search']['reason'] = 'debug error'; },
		static function ( &$r ) { $r['search']['window']['available'] = 101; },
		static function ( &$r ) { $r['search']['window']['available'] = '2'; },
		static function ( &$r ) { $r['search']['window']['returned'] = 1; },
		static function ( &$r ) { $r['search']['window']['has_more'] = true; },
		static function ( &$r ) { $r['search']['window']['catalogue_total'] = 2; },
		static function ( &$r ) { $r['search']['window']['extra'] = true; },
		static function ( &$r ) { $r['result']['hits']['total']['relation'] = 'eq'; },
		static function ( &$r ) { $r['result']['hits']['hits'][1]['_source']['post_id'] = 41; },
		static function ( &$r ) { $r['result']['hits']['hits'][0]['_index'] = 'private'; },
		static function ( &$r ) { $r['result']['timed_out'] = true; },
		static function ( &$r ) { $r['result']['hits']['hits'][0]['_source']['xfs_ai_search_vector_v1'] = array( 1, 0 ); },
		static function ( &$r ) { $r['result']['hits']['hits'][0]['_source']['nested'] = array( array( 'xfs_ai_embedding_v1.vector' => array( 1, 0 ) ) ); },
		static function ( &$r ) { $r['result']['hits']['hits'][0]['_source']['public.xfs_ai_search_identity_v1.hash'] = 'private'; },
		static function ( &$r ) { $r['search']['mode'] = 'lexical'; $r['search']['reason'] = 'unknown'; $r['search']['window'] = null; },
	);
	foreach ( $mutations as $index => $mutate ) {
		$r = $fixture;
		$mutate( $r );
		$r['result']['aggregations'] = (object) $r['result']['aggregations'];
		$calls = array();
		$client = xfacets_submitted_harness( true, $calls, static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $r ) ) );
		xfacets_error( $client->search_submitted_products( xfacets_submitted_body(), 'de', 'red trail shoes' ), 'xfacets_gateway_invalid_response', 'Malformed v2 response accepted: ' . $index );
	}
	// An array aggregation is not the required empty JSON object.
	$calls = array();
	$client = xfacets_submitted_harness( true, $calls, static fn() => array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $fixture ) ) );
	xfacets_error( $client->search_submitted_products( xfacets_submitted_body(), 'de', 'red trail shoes' ), 'xfacets_gateway_invalid_response', 'JSON array replaced aggregation object.' );
};

$tests['submitted_window_zero_page_and_expression_bounds_are_validated'] = static function (): void {
	$policy = new XFacets_Submitted_Search_Adapter();
	$r = json_decode( file_get_contents( __DIR__ . '/fixtures/submitted-search-hybrid-v2.json' ), true );
	$r['result']['hits']['hits'] = array();
	$r['result']['hits']['total']['value'] = 0;
	$r['search']['window']['available'] = 0;
	$r['search']['window']['returned'] = 0;
	xfacets_true( $policy->valid_response( $r, xfacets_submitted_body(), 'red trail shoes' ), 'Empty hybrid window was refused.' );
	$r['result']['hits']['total']['value'] = 2;
	$r['search']['window']['available'] = 2;
	$body = xfacets_submitted_body();
	$body['from'] = 10;
	xfacets_true( $policy->valid_response( $r, $body, 'red trail shoes' ), 'Empty page beyond retained candidates was refused.' );
	$body['from'] = 99;
	xfacets_false( $policy->valid_response( $r, $body, 'red trail shoes' ), 'Hybrid request exceeded the bounded window.' );
	foreach ( array( str_repeat( 'a', 65537 ), "\xff" ) as $expression ) {
		$calls = array();
		$client = xfacets_submitted_harness( true, $calls );
		xfacets_error( $client->search_submitted_products( xfacets_submitted_body(), 'de', $expression ), 'xfacets_gateway_invalid_search_request', 'Invalid expression reached negotiation.' );
		xfacets_same( array(), $calls, 'Invalid expression caused I/O.' );
	}
};

// The explicit cross-repository tool reuses these stubs/fixtures and runs both test sets.
if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	xfacets_run( $tests, 'gateway client tests' );
}

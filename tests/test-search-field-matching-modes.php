<?php
/**
 * Per-input search fields and Text/Exact/Prefix matching in the managed result query.
 *
 * Uses the real registry, repository and query builder with synthetic SKU/title fixtures. The
 * Elasticsearch semantics of the emitted clauses (normalized keyword subfields, punctuation,
 * prefix boundaries) were checked separately against a throwaway synthetic node.
 *
 * Run with: php tests/test-search-field-matching-modes.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	$GLOBALS['xfacets_test_options'] = array();

	class WP_Error {
		private string $code;
		private string $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}

		public function add_data( $data ) {
			$this->data = $data;
		}
	}

	function __( $text, $domain = null ) {
		return $text;
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}

	function sanitize_key( $value ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
	}

	function absint( $value ) {
		return abs( (int) $value );
	}

	function apply_filters( $hook, $value, ...$args ) {
		return isset( $GLOBALS['xfacets_test_filters'][ $hook ] ) ? $GLOBALS['xfacets_test_filters'][ $hook ]( $value, ...$args ) : $value;
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function get_object_taxonomies( $object_type, $output = 'names' ) {
		return array( 'product_tag' => (object) array( 'name' => 'product_tag', 'labels' => (object) array( 'singular_name' => 'Tag' ) ) );
	}

	function wc_get_attribute_taxonomies() {
		return array();
	}

	function get_option( $name, $default = false ) {
		return $GLOBALS['xfacets_test_options'][ $name ] ?? $default;
	}

	function add_option( $name, $value ) {
		$GLOBALS['xfacets_test_options'][ $name ] ??= $value;
		return true;
	}

	function update_option( $name, $value ) {
		$GLOBALS['xfacets_test_options'][ $name ] = $value;
		return true;
	}

	function get_current_user_id() {
		return 1;
	}

	function get_locale() {
		return 'en_US';
	}

	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}

namespace XFacets\Enums {

	class XFacets_Enum_Facet_Source {
		const TAXONOMY          = 'taxonomy';
		const META_FIELD        = 'meta_field';
		const POST_CONTENT      = 'post_content';
		const PRODUCT_ATTRIBUTE = 'product_attribute';
	}

	class XFacets_Enum_Facet_Type {
		const SEARCH = 'search';
	}
}

namespace XFacets\Indexables {

	interface XFacets_Abstract_Query_Builder {}

	trait XFacets_Has_Index_Name {}
}

namespace XFacets\Tests {

	use XFacets\Indexables\XFacets_Product_Query_Builder;

	require_once __DIR__ . '/lib/assertions.php';
	require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-submitted-search-adapter.php';
	require_once dirname( __DIR__ ) . '/includes/search/xfacets-search-bar-language.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-field-registry.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-config-repository.php';
	require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
	require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-query-builder.php';

	/** Accepts `_sku` and public keys, like the indexer's meta contract for these fixtures. */
	final class Fake_Indexable {
		public function prepare_meta( $meta ) {
			$result = array();
			foreach ( array_keys( $meta ) as $key ) {
				if ( '_sku' === $key || ! str_starts_with( $key, '_' ) ) {
					$result[ $key ] = array( array( 'value' => 'probe' ) );
				}
			}

			return $result;
		}
	}

	final class Fake_Search_Facet {
		public array $selected_values;
		public array $selected_values_excluded = array();
		private string $slug;
		private array $fields;

		public function __construct( string $slug, array $fields, string $term ) {
			$this->slug            = $slug;
			$this->fields          = $fields;
			$this->selected_values = array( $term );
		}

		public function get_slug() {
			return $this->slug;
		}

		public function get_type() {
			return 'search';
		}

		public function get_search_fields() {
			return $this->fields;
		}
	}

	function field( string $source, string $value, $weight, string $match ): array {
		return array( 'source' => $source, 'source_value' => $value, 'weight' => $weight, 'match' => $match );
	}

	function sku( string $match, $weight = 6 ): array {
		return field( 'meta_field', '_sku', $weight, $match );
	}

	function descriptive(): array {
		return array(
			field( 'post_content', 'post_title', 5, 'text' ),
			field( 'post_content', 'post_excerpt', 2, 'text' ),
			field( 'post_content', 'post_content', 2, 'text' ),
		);
	}

	function builder( ?array $bar_fields = null ): XFacets_Product_Query_Builder {
		$registry   = new \XFacets_Search_Field_Registry( new Fake_Indexable() );
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$GLOBALS['xfacets_test_options'] = array();
		if ( null !== $bar_fields ) {
			$config                         = \XFacets_Search_Config_Repository::get_defaults();
			$config['search_bar']['fields'] = $bar_fields;
			$GLOBALS['xfacets_test_options'][ \XFacets_Search_Config_Repository::OPTION_NAME ] = $config;
		}

		return new XFacets_Product_Query_Builder( $repository, $registry );
	}

	function facet_query( array $fields, string $term ): array {
		$req = new \stdClass();
		builder()->map_facet_to_search_req( $req, new Fake_Search_Facet( 'code', $fields, $term ) );

		return $req->query;
	}

	/** Count nodes like the gateway's QueryDslSearchRequest validator. */
	function dsl_nodes( $value, int $depth = 0, ?array &$state = null ): array {
		$state ??= array( 'nodes' => 0, 'depth' => 0 );
		$state['nodes']++;
		$state['depth'] = max( $state['depth'], $depth );
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $item ) {
				dsl_nodes( $item, $depth + 1, $state );
			}
		}

		return $state;
	}

	$tests = array();

	$tests['exact_sku_facet_is_one_keyword_term_without_text_or_fuzzy_clauses'] = static function (): void {
		$query = facet_query( array( sku( 'exact' ) ), ' 3-IMP-8C ' );
		xfacets_same(
			array(
				'bool' => array(
					'should'               => array(
						array( 'term' => array( 'meta._sku.value.sortable' => array( 'value' => '3-imp-8c', 'boost' => 24.0 ) ) ),
					),
					'minimum_should_match' => 1,
				),
			),
			$query,
			'A SKU-only Exact facet must emit exactly one normalized term query.'
		);
		$json = json_encode( $query );
		xfacets_not_contains( 'fuzziness', $json, 'Exact must never use fuzziness.' );
		xfacets_not_contains( 'multi_match', $json, 'Exact must never use analyzed, stemmed or synonym-expanded matching.' );
	};

	$tests['prefix_keeps_punctuation_and_is_case_insensitive'] = static function (): void {
		$query = facet_query( array( sku( 'prefix', 2 ) ), '18.30.082' );
		xfacets_same(
			array( 'value' => '18.30.082', 'case_insensitive' => true, 'boost' => 3.0 ),
			$query['bool']['should'][0]['prefix']['meta._sku.value.sortable'],
			'Prefix must keep dots and compare the whole value from its start.'
		);
	};

	$tests['strict_title_and_taxonomy_use_their_keyword_subfields'] = static function (): void {
		$query = facet_query( array( field( 'post_content', 'post_title', 1, 'exact' ), field( 'taxonomy', 'product_tag', 1, 'prefix' ) ), 'Delta' );
		xfacets_same( 'delta', $query['bool']['should'][0]['term']['post_title.sortable']['value'], 'Exact Title uses post_title.sortable.' );
		xfacets_same( 'delta', $query['bool']['should'][1]['prefix']['post_tax.product_tag.name.sortable']['value'], 'Prefix taxonomy uses name.sortable.' );
	};

	$tests['weight_changes_ranking_boost_only'] = static function (): void {
		$light = facet_query( array( sku( 'exact', 0.1 ) ), 'FK79' );
		$heavy = facet_query( array( sku( 'exact', 100 ) ), 'FK79' );
		xfacets_same( 0.4, $light['bool']['should'][0]['term']['meta._sku.value.sortable']['boost'], 'Light weight boost.' );
		xfacets_same( 400.0, $heavy['bool']['should'][0]['term']['meta._sku.value.sortable']['boost'], 'Heavy weight boost.' );
		unset( $light['bool']['should'][0]['term']['meta._sku.value.sortable']['boost'], $heavy['bool']['should'][0]['term']['meta._sku.value.sortable']['boost'] );
		xfacets_same( $light, $heavy, 'A weight must not change which products are eligible.' );
	};

	$tests['mixed_input_keeps_strict_fields_out_of_the_text_group'] = static function (): void {
		$query = facet_query( array_merge( descriptive(), array( sku( 'exact' ) ) ), 'FK79' );
		$text  = array_slice( $query['bool']['should'], 0, 3 );
		foreach ( $text as $clause ) {
			xfacets_same( array( 'post_title^5', 'post_excerpt^2', 'post_content^2' ), $clause['multi_match']['fields'], 'Only Text fields join the analyzed group.' );
		}
		xfacets_same( 1, $text[2]['multi_match']['fuzziness'], 'A Search facet keeps its edit distance of one for Text.' );
		xfacets_same( 'fk79', $query['bool']['should'][3]['term']['meta._sku.value.sortable']['value'], 'The strict SKU is a separate alternative.' );
		xfacets_same( 4, count( $query['bool']['should'] ), 'Three Text clauses plus one strict clause.' );
	};

	$tests['unconfigured_or_invalid_facet_fields_match_nothing'] = static function (): void {
		xfacets_same( '{"match_none":{}}', json_encode( facet_query( array(), 'odyssey' ) ), 'A facet saved before it owned fields must match nothing, not a shared corpus.' );
		xfacets_same( '{"match_none":{}}', json_encode( facet_query( array( field( 'post_content', 'post_content', 2, 'exact' ) ), 'odyssey' ) ), 'A stored unsupported combination must match nothing.' );
		xfacets_same( '{"match_none":{}}', json_encode( facet_query( array( array( 'source' => 'meta_field', 'source_value' => '_sku', 'weight' => 6 ) ), 'fk79' ) ), 'A row without a mode is never treated as Text.' );
		xfacets_same( '{"match_none":{}}', json_encode( facet_query( array( sku( 'exact' ) ), '   ' ) ), 'A blank strict term matches nothing.' );
	};

	$tests['search_bar_uses_its_own_fields_and_separate_inputs_intersect'] = static function (): void {
		$req         = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$req->search = 'cartridge';
		$req->facets = array( new Fake_Search_Facet( 'code', array( sku( 'prefix' ) ), '3-IMP' ) );
		$req->filter = array();
		builder( descriptive() )->map_facets_to_server_req( $req );

		$must = $req->query['bool']['must'];
		xfacets_same( 2, count( $must ), 'The Search Bar input and the Search facet input must combine with AND.' );
		xfacets_same( 4, count( $must[0]['bool']['should'] ), 'The Search Bar keeps phrase, all-terms, phrase_prefix and AUTO fuzzy Text clauses.' );
		xfacets_same( 'AUTO', $must[0]['bool']['should'][3]['multi_match']['fuzziness'], 'The Search Bar Text fuzziness stays AUTO.' );
		xfacets_not_contains( '_sku', json_encode( $must[0] ), 'The Search Bar must not inherit the facet SKU field.' );
		xfacets_same( array( 'prefix' ), array_keys( $must[1]['bool']['should'][0] ), 'The facet input uses only its own strict field.' );
	};

	$tests['search_bar_invalid_fields_match_nothing_and_admin_override_is_used'] = static function (): void {
		$req         = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$req->search = 'cartridge';
		$req->facets = array();
		builder( array( field( 'taxonomy', 'missing_taxonomy', 2, 'text' ) ) )->map_facets_to_server_req( $req );
		xfacets_same( '{"match_none":{}}', json_encode( $req->query ), 'An invalid stored Search Bar list must not fall back to Title/Excerpt/Content.' );

		$req                    = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$req->search            = 'FK79';
		$req->facets            = array();
		$req->search_bar_fields = array( sku( 'exact' ) );
		builder( descriptive() )->map_facets_to_server_req( $req );
		xfacets_same( array( 'term' ), array_keys( $req->query['bool']['should'][0] ), 'The submitted Search Bar fields override the saved ones for admin verification.' );
	};

	$tests['text_filter_receives_text_paths_and_cannot_widen_strict_fields'] = static function (): void {
		$received = null;
		$GLOBALS['xfacets_test_filters']['xfacets_search_fields'] = static function ( $paths, $facet, $context ) use ( &$received ) {
			$received = $context;
			return $paths;
		};
		facet_query( array( sku( 'exact' ) ), 'FK79' );
		xfacets_same( null, $received, 'An input without Text fields never invokes the Text path filter.' );
		facet_query( array_merge( descriptive(), array( sku( 'exact' ) ) ), 'FK79' );
		xfacets_same( 'facet', $received['surface'], 'The filter context names the surface.' );
		xfacets_same( 3, count( $received['fields'] ), 'The filter receives the Text rows only.' );
		unset( $GLOBALS['xfacets_test_filters'] );
	};

	$tests['worst_case_inputs_stay_inside_the_gateway_query_dsl_budget'] = static function (): void {
		$mixed = array();
		for ( $index = 0; $index < 20; $index++ ) {
			$mixed[] = 0 === $index % 2
				? field( 'meta_field', 'public_key_' . $index, 1.5, 'text' )
				: field( 'meta_field', 'public_key_' . $index, 1.5, 0 === $index % 3 ? 'exact' : 'prefix' );
		}
		$req         = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$req->search = str_repeat( 'x', 100 );
		$req->facets = array();
		for ( $facet = 0; $facet < 5; $facet++ ) {
			$req->facets[] = new Fake_Search_Facet( 'search_' . $facet, $mixed, str_repeat( 'y', 100 ) );
		}
		$req->filter = array();
		builder( $mixed )->map_facets_to_server_req( $req );
		$state = dsl_nodes( $req->query );

		xfacets_true( $state['nodes'] < 2000, 'Six 20-field inputs must stay under the gateway node limit; used ' . $state['nodes'] . '.' );
		xfacets_true( $state['depth'] < 24, 'The query must stay well under the gateway depth limit; used ' . $state['depth'] . '.' );
		xfacets_true( strlen( json_encode( $req->query ) ) < 262144, 'The query must stay under the gateway request-size limit.' );
	};

	$tests['real_storefront_factory_matches_frozen_body_and_aggregation_only_hook_is_not_ranking'] = static function (): void {
		$req = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$req->search = 'red trail shoes'; $req->sort = 'relevance-desc'; $req->limit = 10; $req->fields = 'ids';
		$builder = builder( descriptive() ); $builder->map_facets_to_server_req( $req ); $builder->map_aggs_for_server( $req );
		$body = $builder->prepare_query_dsl_body( $req );
		xfacets_same( json_decode( file_get_contents( __DIR__ . '/fixtures/submitted-storefront-body-v1.json' ), true ), $body, 'Actual builder drifted from the negotiated fixture.' );
		xfacets_true( ( new \XFacets_Submitted_Search_Adapter() )->recognizes_storefront( $body, $req->search ), 'Actual builder is not eligible.' );
		$GLOBALS['xfacets_test_filters']['xfacets_search_query_dsl'] = static function ( $body ) { $body['aggs'] = array( 'custom' => array( 'terms' => array( 'field' => 'post_tax.product_brand.slug' ) ) ); return $body; };
		try { $builder->prepare_query_dsl_body( $req ); xfacets_true( $req->query_dsl_customized, 'Aggregation hook was not preserved.' ); xfacets_false( $req->query_dsl_ranking_customized, 'Aggregation-only work changed ranking eligibility.' ); }
		finally { unset( $GLOBALS['xfacets_test_filters'] ); }
	};

	$tests['submitted_envelope_preserves_real_builder_and_final_hook_without_profile_rewrite'] = static function (): void {
		$req = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$req->search = 'red trail shoes';
		$req->sort = '';
		$req->limit = 10;
		$req->fields = 'ids';
		$req->track_total_hits = true;
		$builder = builder( descriptive() );
		$builder->map_facets_to_server_req( $req );
		$generated = $builder->prepare_query_dsl_body( $req );
		xfacets_true( isset( $generated['query']['bool'] ), 'Real global builder profile changed.' );
		xfacets_true( isset( $generated['post_filter'], $generated['_source'], $generated['sort'] ), 'Real visibility/source/sort restrictions disappeared.' );
		$policy = new \XFacets_Submitted_Search_Adapter();
		$status = array( 'capabilities' => array( 'submitted_hybrid_v1' => true ) );
		$envelope = array( 'query_contract_version' => 1, 'mapping_version' => 'products-v1', 'body' => $generated, 'language' => 'en' );
		xfacets_same( $generated, $policy->envelope( $envelope, $status, $req->search )['body'], 'Submitted adapter rewrote real builder semantics.' );
		$GLOBALS['xfacets_test_filters']['xfacets_search_query_dsl'] = static function ( $body ) {
			$body['min_score'] = 0.125;
			$body['aggs'] = array( 'brands' => array( 'terms' => array( 'field' => 'post_tax.product_brand.slug' ) ) );
			return $body;
		};
		try {
			$custom = $builder->prepare_query_dsl_body( $req );
			$envelope['body'] = $custom;
			xfacets_same( $custom, $policy->envelope( $envelope, $status, $req->search )['body'], 'Final hook customizations were changed.' );
			xfacets_true( $req->query_dsl_customized, 'The real final hook did not run.' );
		} finally {
			unset( $GLOBALS['xfacets_test_filters'] );
		}
	};

	xfacets_run( $tests, 'search field matching mode tests' );
}

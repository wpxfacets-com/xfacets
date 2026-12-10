<?php
/**
 * Focused regression tests for the Elasticsearch meta-field contract.
 *
 * Run with: php tests/test-meta-field-contract.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	function apply_filters( $hook, $value, ...$args ) {
		if ( 'xfacets_allowed_meta_keys' === $hook ) {
			$value[] = '_catalog_code';
		}
		if ( 'xfacets_search_fields' === $hook && is_callable( $GLOBALS['xfacets_search_fields_filter'] ?? null ) ) {
			return call_user_func( $GLOBALS['xfacets_search_fields_filter'], $value, ...$args );
		}
		if ( 'xfacets_search_query_dsl' === $hook && is_callable( $GLOBALS['xfacets_query_dsl_filter'] ?? null ) ) {
			return call_user_func( $GLOBALS['xfacets_query_dsl_filter'], $value, ...$args );
		}

		return $value;
	}

	function is_wp_error( $value ) {
		return $value instanceof \WP_Error;
	}

	class WP_Error {}

	// The mapping resolves its analyzer chain from the site locale before it builds anything.
	function get_locale() {
		return $GLOBALS['xfacets_test_locale'] ?? 'en_US';
	}

	function is_protected_meta( $meta_key ) {
		return str_starts_with( (string) $meta_key, '_' );
	}

	function get_option( $option ) {
		if ( 'woocommerce_hide_out_of_stock_items' === $option ) {
			return $GLOBALS['xfacets_hide_out_of_stock'] ?? 'no';
		}

		return false;
	}

	function wp_timezone(): \DateTimeZone {
		return new \DateTimeZone( 'UTC' );
	}

	function wp_strip_all_tags( $value ) {
		return strip_tags( (string) $value );
	}

	function wp_unslash( $value ) {
		return stripslashes( (string) $value );
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}

	function __( $value ) {
		return $value;
	}

	function wc_clean( $value ) {
		return is_scalar( $value ) ? trim( strip_tags( (string) $value ) ) : '';
	}

	function wc_get_var( &$value, $default = '' ) {
		return isset( $value ) ? $value : $default;
	}

	function absint( $value ) {
		return abs( (int) $value );
	}
}

namespace XFacets\Enums {

	class XFacets_Enum_Facet_Source {
		const META_FIELD        = 'meta_field';
		const POST_CONTENT      = 'post_content';
		const TAXONOMY          = 'taxonomy';
		const PRODUCT_ATTRIBUTE = 'product_attribute';
	}

	class XFacets_Enum_Facet_Type {
		const SEARCH = 'search';
	}
}

namespace XFacets\Indexables {

	interface XFacets_Abstract_Query_Builder {}
	interface XFacets_Abstract_Indexable {}

	trait XFacets_Has_Index_Name {}
}

namespace XFacets\Tests {

	use RuntimeException;
	use Throwable;
	use XFacets\Enums\XFacets_Enum_Facet_Source;
	use XFacets\Indexables\XFacets_Product_Indexable;
	use XFacets\Indexables\XFacets_Product_Query_Builder;

	require_once dirname( __DIR__ ) . '/includes/xfacets-functions.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-field-registry.php';
	require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
	require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-query-builder.php';
	require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-indexable.php';
	require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-page-facets.php';

	final class Fake_Meta_Search_Facet {

		public array $selected_values = array( 'odyssey' );

		private array $fields;

		public function __construct( array $fields ) {
			$this->fields = $fields;
		}

		public function get_search_fields(): array {
			return $this->fields;
		}

		public function get_source(): string {
			throw new RuntimeException( 'The field resolver must not read the facet source.' );
		}

		public function get_source_value(): string {
			throw new RuntimeException( 'The field resolver must not read legacy facet source values.' );
		}

		public function get_type(): string {
			return \XFacets\Enums\XFacets_Enum_Facet_Type::SEARCH;
		}
	}

	final class Fake_Search_Config_Repository {
		private array $fields;

		public function __construct( array $fields ) {
			$this->fields = $fields;
		}

		public function get_search_bar_fields(): array {
			return $this->fields;
		}

		public function canonicalize_fields( $fields ): array {
			return $fields;
		}
	}

	/** Canonical rows: Text unless a mode is given. */
	function rows( array $fields ): array {
		return array_map( static fn( $field ) => $field + array( 'match' => 'text' ), $fields );
	}

	final class Fake_Product {
		public function get_sku(): string {
			return 'SM-S938B';
		}
	}

	final class Fake_Search_Field_Registry {
		public function to_es_fields( $fields ): array {
			$result = array();
			foreach ( $fields as $field ) {
				$path = XFacets_Enum_Facet_Source::META_FIELD === $field['source']
					? 'meta.' . $field['source_value'] . '.value'
					: $field['source_value'];
				$result[] = $path . '^' . rtrim( rtrim( number_format( (float) $field['weight'], 4, '.', '' ), '0' ), '.' );
			}

			return $result;
		}
	}

	function configured_builder( array $fields ): XFacets_Product_Query_Builder {
		return new XFacets_Product_Query_Builder(
			new Fake_Search_Config_Repository( rows( $fields ) ),
			new Fake_Search_Field_Registry()
		);
	}

	function search_facet( array $fields ): Fake_Meta_Search_Facet {
		return new Fake_Meta_Search_Facet( rows( $fields ) );
	}

	function assert_same( $expected, $actual, string $message ): void {
		if ( $expected !== $actual ) {
			throw new RuntimeException(
				$message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true )
			);
		}
	}

	function assert_true( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	/**
	 * Golden hash of the managed gateway's products-v1 English mapping, from its own `ProductsV1MappingFactoryTest`.
	 *
	 * Held here rather than read from the snapshot, so a snapshot whose mapping and recorded hash were edited together
	 * is still rejected. The gateway owns the mapping; the plugin never builds or sends one.
	 */
	const PRODUCER_MAPPING_HASH = '72d44873fafc71b0f9ac7b27f8d01d6764f54fb287887f576e43ede263f0ec20';

	/** Hash a mapping the way the producer test does: object keys sorted recursively, lists kept in order. */
	function canonical_mapping_hash( array $mapping ): string {
		$canonical = static function ( $value ) use ( &$canonical ) {
			if ( ! is_array( $value ) ) {
				return $value;
			}
			$value = array_map( $canonical, $value );
			if ( ! array_is_list( $value ) ) {
				ksort( $value, SORT_STRING );
			}

			return $value;
		};

		return hash( 'sha256', (string) json_encode( $canonical( $mapping ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/** The gateway-produced mapping from its pinned test snapshot; any unusable snapshot is a reported failure. */
	function producer_mapping(): array {
		$path = __DIR__ . '/fixtures/gateway-products-v1-mapping-en.json';
		$raw  = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false;
		if ( false === $raw ) {
			throw new RuntimeException( 'The gateway mapping snapshot is missing or unreadable.' );
		}
		$fixture = json_decode( $raw, true );
		$mapping = is_array( $fixture ) ? ( $fixture['mapping'] ?? null ) : null;
		if ( ! is_array( $mapping ) ) {
			throw new RuntimeException( 'The gateway mapping snapshot is malformed.' );
		}
		if ( PRODUCER_MAPPING_HASH !== canonical_mapping_hash( $mapping ) ) {
			throw new RuntimeException( 'The gateway mapping snapshot does not match the pinned producer contract.' );
		}

		return $mapping;
	}

	function test_facet_meta_search_field_uses_value_contract(): void {
		$builder = configured_builder( array() );
		$facet   = search_facet(
			array(
				array( 'source' => XFacets_Enum_Facet_Source::META_FIELD, 'source_value' => 'author', 'weight' => 4 ),
			)
		);
		$request = new \stdClass();

		$builder->map_facet_to_search_req( $request, $facet );

		assert_same(
			array( 'meta.author.value^4' ),
			$request->query['bool']['should'][0]['multi_match']['fields'],
			'A Text META_FIELD on the facet must resolve to weighted meta.<key>.value.'
		);
	}

	function test_facet_fields_reach_every_multi_match_clause(): void {
		$builder = configured_builder(
			array(
				array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_excerpt', 'weight' => 9 ),
			)
		);
		$facet   = search_facet(
			array(
				array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_title', 'weight' => 5 ),
				array( 'source' => XFacets_Enum_Facet_Source::META_FIELD, 'source_value' => 'author', 'weight' => 4 ),
			)
		);
		$request = new \stdClass();

		$builder->map_facet_to_search_req( $request, $facet );

		$clauses = $request->query['bool']['should'];
		assert_same( 3, count( $clauses ), 'The search query must retain all three multi_match clauses.' );
		assert_same( 'phrase', $clauses[0]['multi_match']['type'], 'The first clause must remain the phrase query.' );
		assert_same( 4, $clauses[0]['multi_match']['boost'], 'Phrase boost must remain 4.' );
		assert_same( 0, $clauses[1]['multi_match']['fuzziness'], 'The exact all-terms clause must retain fuzziness 0.' );
		assert_same( 'and', $clauses[1]['multi_match']['operator'], 'The exact clause must still require every term.' );
		assert_same( 2, $clauses[1]['multi_match']['boost'], 'Exact all-terms boost must remain 2.' );
		assert_same( 1, $clauses[2]['multi_match']['fuzziness'], 'The final loose clause must retain fuzziness 1.' );

		foreach ( $clauses as $clause ) {
			assert_same(
				array( 'post_title^5', 'meta.author.value^4' ),
				$clause['multi_match']['fields'],
				'Only the facet own weighted fields, never the Search Bar fields, may reach every multi_match clause.'
			);
		}

		assert_same( $facet->get_search_fields(), $request->search_fields, 'Active canonical fields must be available for query diagnostics.' );
	}

	function test_legacy_search_fields_filter_is_preserved(): void {
		$GLOBALS['xfacets_search_fields_filter'] = static function ( $fields ) {
			$fields[] = 'legacy_extension^3';
			return $fields;
		};

		$builder = configured_builder( array() );
		$request = new \stdClass();
		$builder->map_facet_to_search_req(
			$request,
			search_facet( array( array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_title', 'weight' => 5 ) ) )
		);

		assert_same(
			array( 'post_title^5', 'legacy_extension^3' ),
			$request->query['bool']['should'][0]['multi_match']['fields'],
			'The existing xfacets_search_fields filter must still receive and override the Text path list.'
		);

		unset( $GLOBALS['xfacets_search_fields_filter'] );
	}

	function test_global_and_sidebar_searches_are_combined(): void {
		$builder = configured_builder(
			array(
				array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_title', 'weight' => 5 ),
			)
		);
		$request = (object) array(
			'search' => 'samzng',
			'search_bar_fields' => null,
			'facets' => array( search_facet( array( array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_content', 'weight' => 2 ) ) ) ),
			'query'  => array(),
			'filter' => array(),
		);

		$builder->map_facets_to_server_req( $request );

		assert_same( 2, count( $request->query['bool']['must'] ), 'The global query and saved Search facet must be combined with bool.must.' );

		$global_clauses = $request->query['bool']['must'][0]['bool']['should'];
		$facet_clauses  = $request->query['bool']['must'][1]['bool']['should'];

		assert_same( 4, count( $global_clauses ), 'The global query must include phrase, exact, prefix, and fuzzy clauses.' );
		assert_same( 'phrase_prefix', $global_clauses[2]['multi_match']['type'], 'Incomplete global terms must use a prefix-aware clause.' );
		assert_same( 'AUTO', $global_clauses[3]['multi_match']['fuzziness'], 'The global query must exercise Elasticsearch AUTO fuzziness.' );
		assert_same( 3, count( $facet_clauses ), 'The saved Search facet must retain its three existing clauses.' );
		assert_same( 1, $facet_clauses[2]['multi_match']['fuzziness'], 'The saved Search facet must retain fixed fuzziness 1.' );
	}

	function test_reserved_global_query_is_sanitized_and_bounded(): void {
		$page_facets = ( new \ReflectionClass( \XFacets\Models\XFacets_Page_Facets::class ) )->newInstanceWithoutConstructor();
		$method      = new \ReflectionMethod( $page_facets, 'get_global_search_from_request' );

		$_REQUEST['xfacets_q'] = "  samsng \n phone  ";
		assert_same( 'samsng phone', $method->invoke( $page_facets ), 'The reserved global query must collapse whitespace.' );

		$_REQUEST['xfacets_q'] = str_repeat( 'a', 120 );
		assert_same( 100, strlen( $method->invoke( $page_facets ) ), 'The reserved global query must be capped at 100 characters.' );

		$_REQUEST['xfacets_q'] = array( 'not', 'scalar' );
		assert_same( null, $method->invoke( $page_facets ), 'Array input must not enter the global search request.' );
		unset( $_REQUEST['xfacets_q'] );
	}

	function test_search_text_normalizer_matches_the_request_path(): void {
		$page_facets = ( new \ReflectionClass( \XFacets\Models\XFacets_Page_Facets::class ) )->newInstanceWithoutConstructor();
		$method      = new \ReflectionMethod( $page_facets, 'get_global_search_from_request' );
		$vectors     = array( "  samsng \n phone  ", '<b>bold</b> shoe', '   ', '', str_repeat( 'ä', 130 ), "tab\tsplit\t" );
		foreach ( $vectors as $vector ) {
			$_REQUEST['xfacets_q'] = $vector;
			assert_same( $method->invoke( $page_facets ), \XFacets\Models\XFacets_Page_Facets::normalize_search_text( $vector ), 'The shared normalizer differs from the storefront request path for ' . json_encode( $vector ) . '.' );
		}
		assert_same( null, \XFacets\Models\XFacets_Page_Facets::normalize_search_text( ' <i></i> ' ), 'Markup-only text must normalize to null.' );
		assert_same( 100, mb_strlen( (string) \XFacets\Models\XFacets_Page_Facets::normalize_search_text( str_repeat( 'ä', 130 ) ) ), 'The shared normalizer must cut at 100 characters.' );
		unset( $_REQUEST['xfacets_q'] );
	}

	function test_show_when_controls_rendering_and_fails_open(): void {
		assert_same( 'always', \xfacets_sanitize_show_when( 'always' ), 'Known values must survive unchanged.' );
		assert_same( 'hidden', \xfacets_sanitize_show_when( 'hidden' ), 'Known values must survive unchanged.' );
		assert_same( 'search_only', \xfacets_sanitize_show_when( 'search_only' ), 'Known values must survive unchanged.' );

		// A facet saved before the boolean `hide` was replaced has no `_show_when` meta at all.
		// It must reappear rather than vanish — an invisible facet is far harder to notice than
		// one that shows when it should not.
		assert_same( 'always', \xfacets_sanitize_show_when( '' ), 'A missing value must fail open to always.' );
		assert_same( 'always', \xfacets_sanitize_show_when( true ), 'A legacy boolean must fail open to always.' );
		assert_same( 'always', \xfacets_sanitize_show_when( array( 'x' ) ), 'Non-scalar input must fail open to always.' );

		assert_true( \xfacets_should_render_facet( 'always', false ), 'always renders on archives.' );
		assert_true( \xfacets_should_render_facet( 'always', true ), 'always renders in search mode.' );
		assert_true( ! \xfacets_should_render_facet( 'hidden', false ), 'hidden never renders.' );
		assert_true( ! \xfacets_should_render_facet( 'hidden', true ), 'hidden never renders, search mode included.' );
		assert_true( ! \xfacets_should_render_facet( 'search_only', false ), 'search_only stays hidden on archives.' );
		assert_true( \xfacets_should_render_facet( 'search_only', true ), 'search_only renders in search mode.' );
	}

	function test_search_mode_defaults_sorting_to_relevance(): void {
		$page_facets = ( new \ReflectionClass( \XFacets\Models\XFacets_Page_Facets::class ) )->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod( $page_facets, 'map_url_sort_to_server' );

		unset( $_REQUEST['f_sort'] );
		assert_same( '', $method->invoke( $page_facets, false ), 'Outside search mode an absent sort stays empty, as archives expect.' );
		assert_same( 'relevance-desc', $method->invoke( $page_facets, true ), 'Entering search mode must default to relevance.' );

		// An explicit choice always wins: typing a query must not silently undo the visitor's sort.
		$_REQUEST['f_sort'] = 'price';
		assert_same( 'price-asc', $method->invoke( $page_facets, true ), 'An explicit sort must survive search mode.' );
		unset( $_REQUEST['f_sort'] );
	}

	function test_empty_sort_does_not_break_the_order_clause(): void {
		$builder = configured_builder(
			array( array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_title', 'weight' => 5 ) )
		);
		$method = new \ReflectionMethod( $builder, 'prepare_query_dsl_body' );
		$req    = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();

		// `explode( '-', '' )` returns one element, so `list()` used to leave `$order` undefined
		// and warn on every archive request without an explicit sort.
		$req->sort = '';
		$args = $method->invoke( $builder, $req );
		assert_same( array(), $args['sort'], 'An empty sort must mean no explicit ES sort, without warnings.' );

		$req->sort = 'relevance-desc';
		$args = $method->invoke( $builder, $req );
		assert_same( 'desc', $args['sort'][0]['_score']['order'], 'Relevance sorting must still reach Elasticsearch.' );
	}

	function test_price_sort_uses_the_mapped_numeric_current_price(): void {
		$builder = configured_builder(
			array( array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_title', 'weight' => 5 ) )
		);
		$mapping = producer_mapping();
		$req     = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();

		foreach ( array( 'asc', 'desc' ) as $order ) {
			$req->sort = 'price-' . $order;
			$body      = $builder->prepare_query_dsl_body( $req );
			assert_same( array( array( 'price.current' => array( 'order' => $order ) ) ), $body['sort'], 'Price sorting must address the numeric current price, never the price object.' );
		}
		assert_same( 'double', $mapping['mappings']['properties']['price']['properties']['current']['type'], 'Price sorting must retain decimal precision.' );
	}

	function test_final_query_dsl_filter_receives_and_can_extend_the_exact_body(): void {
		$builder = configured_builder(
			array( array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_title', 'weight' => 5 ) )
		);
		$req = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$req->limit = 20;
		$req->offset = 0;
		$req->sort = '';
		$req->aggs = array( 'empty_scope' => array( 'filter' => array( 'match_all' => new \stdClass() ) ) );
		$GLOBALS['xfacets_query_dsl_filter'] = static function ( array $body, $received ) use ( $req ): array {
			assert_true( $received === $req, 'The final Query DSL filter did not receive the internal request context.' );
			$body['aggs']['custom_price_avg'] = array( 'avg' => array( 'field' => 'price' ) );
			return $body;
		};

		$body = $builder->prepare_query_dsl_body( $req );
		unset( $GLOBALS['xfacets_query_dsl_filter'] );

		assert_same( 'price', $body['aggs']['custom_price_avg']['avg']['field'], 'A custom aggregation did not survive the final filter.' );
		assert_true( $body['aggs']['empty_scope']['filter']['match_all'] instanceof \stdClass, 'An empty JSON object became a list before transport.' );
	}

	function test_catalog_visibility_filter_is_always_present(): void {
		$builder = configured_builder(
			array(
				array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_title', 'weight' => 5 ),
			)
		);

		$GLOBALS['xfacets_hide_out_of_stock'] = 'yes';
		$filter = $builder->get_catalog_visibility_filter();
		unset( $GLOBALS['xfacets_hide_out_of_stock'] );

		assert_same(
			array( 'post_status' => 'publish' ),
			$filter['bool']['must']['__catalog_status']['term'],
			'Elasticsearch reads must defensively require published products.'
		);
		assert_same(
			array( 'exclude-from-catalog', 'exclude-from-search', 'outofstock' ),
			$filter['bool']['must_not']['__catalog_visibility']['terms']['post_tax.product_visibility.slug'],
			'The ES visibility predicate must mirror WooCommerce catalog/search and stock exclusions.'
		);
	}

	function test_every_permitted_meta_value_uses_the_value_contract(): void {
		$indexable = new XFacets_Product_Indexable();
		$prepared  = $indexable->prepare_meta(
			array(
				'author'         => array( 'Homer' ),
				'edition'        => array( 'First', 'Revised' ),
				'_thumbnail_id'  => array( '42' ),
				'_catalog_code'  => array( 'OD-001' ),
				'_private_note'  => array( 'not indexed' ),
				'api_token'      => array( 'not indexed' ),
			)
		);

		$expected_keys = array( 'author', 'edition', '_thumbnail_id', '_catalog_code' );
		assert_same( $expected_keys, array_keys( $prepared ), 'Only permitted meta keys should be indexed.' );

		foreach ( $prepared as $meta_key => $values ) {
			assert_true( is_array( $values ) && array_is_list( $values ), "Meta field {$meta_key} must contain a list of typed values." );

			foreach ( $values as $value ) {
				assert_true( is_array( $value ) && array_key_exists( 'value', $value ), "Meta field {$meta_key} must expose its searchable value under .value." );
			}
		}
	}

	function test_completion_inputs_are_bounded_and_public_safe(): void {
		$indexable = new XFacets_Product_Indexable(
			new Fake_Search_Config_Repository(
				array(
					array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_title', 'weight' => 5 ),
					array( 'source' => XFacets_Enum_Facet_Source::POST_CONTENT, 'source_value' => 'post_content', 'weight' => 2 ),
					array( 'source' => XFacets_Enum_Facet_Source::TAXONOMY, 'source_value' => 'product_brand', 'weight' => 4 ),
					array( 'source' => XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, 'source_value' => 'pa_color', 'weight' => 1 ),
					array( 'source' => XFacets_Enum_Facet_Source::META_FIELD, 'source_value' => '_sku', 'weight' => 3 ),
				)
			)
		);
		$method = new \ReflectionMethod( $indexable, 'prepare_search_suggest' );
		$inputs = $method->invoke(
			$indexable,
			(object) array( 'post_title' => 'Galaxy S25 Ultra' ),
			new Fake_Product(),
			array(
				'product_brand' => array( array( 'name' => 'Samsung', 'checked' => true ) ),
				'pa_color'      => array( array( 'name' => 'Blue', 'checked' => true ) ),
			)
		);

		assert_same(
			array( 'Galaxy S25 Ultra', 'SM-S938B', 'Samsung', 'Samsung Galaxy S25 Ultra', 'Blue' ),
			array_column( $inputs, 'input' ),
			'Completion inputs must contain only the controlled title, configured SKU/terms, and brand-title composite.'
		);
		assert_true( ! in_array( 'post_content', array_column( $inputs, 'input' ), true ), 'Full content must never become a completion input.' );
	}

	function test_mapping_declares_meta_value_as_text(): void {
		$mapping = producer_mapping();
		$templates = $mapping['mappings']['dynamic_templates'];
		$meta_template = null;

		foreach ( $templates as $template ) {
			if ( isset( $template['template_meta_types'] ) ) {
				$meta_template = $template['template_meta_types'];
				break;
			}
		}

		assert_true( null !== $meta_template, 'The mapping must define the meta object dynamic template.' );
		assert_same( '(.*\\.)?meta\\..*', $meta_template['path_match'], 'The meta template must match every meta.<key> object.' );
		assert_same( 'text', $meta_template['mapping']['properties']['value']['type'], 'meta.<key>.value must be mapped as text.' );
	}

	function test_mapping_declares_explicit_autosuggest_contract(): void {
		$mapping    = producer_mapping();
		$properties = $mapping['mappings']['properties'];

		assert_same( 'completion', $properties['search_suggest']['type'], 'The root suggestion field must use the completion mapping.' );
		assert_same( 100, $properties['search_suggest']['max_input_length'], 'Completion inputs must share the write-side 100 character cap.' );
		assert_same(
			array( 'catalog_state' ),
			array_column( $properties['search_suggest']['contexts'], 'name' ),
			'Completion suggestions must use one conjunctive catalog/stock context.'
		);
		assert_same( 'keyword', $properties['catalog_visibility']['type'], 'Completion visibility context must have a stable keyword path.' );
		assert_same( 'keyword', $properties['search_suggest_context']['type'], 'The combined completion context must have a stable keyword path.' );
		assert_same( 'double', $properties['price']['properties']['current']['type'], 'The root current price must have a stable numeric mapping.' );
		assert_same( 'boolean', $properties['stock']['properties']['in_stock']['type'], 'The root stock contract must expose an in-stock boolean.' );

		foreach ( $mapping['mappings']['dynamic_templates'] as $template ) {
			assert_true( ! isset( $template['term_suggest'] ), 'The unused term_suggest_* dynamic mapping must not remain alongside the explicit field.' );
		}
	}

	$tests = array(
		'test_facet_meta_search_field_uses_value_contract',
		'test_facet_fields_reach_every_multi_match_clause',
		'test_legacy_search_fields_filter_is_preserved',
		'test_global_and_sidebar_searches_are_combined',
		'test_reserved_global_query_is_sanitized_and_bounded',
		'test_search_text_normalizer_matches_the_request_path',
		'test_catalog_visibility_filter_is_always_present',
		'test_every_permitted_meta_value_uses_the_value_contract',
		'test_completion_inputs_are_bounded_and_public_safe',
		'test_mapping_declares_meta_value_as_text',
		'test_mapping_declares_explicit_autosuggest_contract',
		'test_show_when_controls_rendering_and_fails_open',
		'test_search_mode_defaults_sorting_to_relevance',
		'test_empty_sort_does_not_break_the_order_clause',
		'test_price_sort_uses_the_mapped_numeric_current_price',
		'test_final_query_dsl_filter_receives_and_can_extend_the_exact_body',
	);

	$failures = 0;
	foreach ( $tests as $test ) {
		try {
			call_user_func( __NAMESPACE__ . '\\' . $test );
			echo "PASS {$test}\n";
		} catch ( Throwable $error ) {
			++$failures;
			echo "FAIL {$test}: {$error->getMessage()}\n";
		}
	}

	exit( $failures > 0 ? 1 : 0 );
}

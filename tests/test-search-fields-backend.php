<?php
/**
 * Focused tests for the Fields registry and versioned repository.
 *
 * Run with: php tests/test-search-fields-backend.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	$GLOBALS['xfacets_test_options'] = array();
	$GLOBALS['xfacets_test_posts']   = array();
	$GLOBALS['xfacets_test_terms']   = array(
		'product_cat:10' => (object) array( 'term_id' => 10, 'name' => 'Phones' ),
		'product_cat:11' => (object) array( 'term_id' => 11, 'name' => 'Laptops' ),
	);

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

	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function get_object_taxonomies( $object_type, $output = 'names' ) {
		return array(
			'product_cat' => (object) array(
				'name'   => 'product_cat',
				'labels' => (object) array( 'singular_name' => 'Category' ),
			),
			'product_visibility' => (object) array(
				'name'   => 'product_visibility',
				'labels' => (object) array( 'singular_name' => 'Visibility' ),
			),
			'pa_color' => (object) array(
				'name'   => 'pa_color',
				'labels' => (object) array( 'singular_name' => 'Color' ),
			),
		);
	}

	function wc_get_attribute_taxonomies() {
		return array(
			(object) array(
				'attribute_name'  => 'color',
				'attribute_label' => 'Color',
			),
		);
	}

	function wc_attribute_taxonomy_name( $name ) {
		return 'pa_' . $name;
	}

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['xfacets_test_options'] )
			? $GLOBALS['xfacets_test_options'][ $name ]
			: $default;
	}

	function add_option( $name, $value, $deprecated = '', $autoload = null ) {
		if ( array_key_exists( $name, $GLOBALS['xfacets_test_options'] ) ) {
			return false;
		}
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	function get_current_user_id() {
		return 77;
	}

	function determine_locale() {
		return 'en_US';
	}

	function get_locale() {
		return 'en_US';
	}

	function taxonomy_exists( $taxonomy ) {
		return in_array( $taxonomy, array( 'product_cat', 'pa_color' ), true );
	}

	function is_object_in_taxonomy( $object_type, $taxonomy ) {
		return 'product' === $object_type && taxonomy_exists( $taxonomy );
	}

	function get_taxonomy( $taxonomy ) {
		return taxonomy_exists( $taxonomy ) ? (object) array( 'public' => true ) : false;
	}

	function get_term( $term_id, $taxonomy ) {
		return $GLOBALS['xfacets_test_terms'][ $taxonomy . ':' . (int) $term_id ] ?? null;
	}

	function get_post( $post_id ) {
		return $GLOBALS['xfacets_test_posts'][ (int) $post_id ] ?? null;
	}

	function xfacets_get_current_catalog_page_id( $page_id ) { return $GLOBALS['xfacets_test_page_translation'] ?? $page_id; }
	function get_permalink( $page_id ) { return '/page/' . $page_id; }
	function get_the_title( $page_id ) { return 'Page ' . $page_id; }

	function has_shortcode( $content, $shortcode ) {
		return false !== strpos( (string) $content, '[' . $shortcode );
	}

	function has_block( $block_name, $content ) {
		return false !== strpos( (string) $content, 'wp:' . $block_name );
	}
}

namespace XFacets\Enums {

	class XFacets_Enum_Facet_Source {
		const TAXONOMY         = 'taxonomy';
		const META_FIELD       = 'meta_field';
		const POST_CONTENT     = 'post_content';
		const WOOCOMMERCE      = 'woocommerce';
		const PRODUCT_ATTRIBUTE = 'product_attribute';
	}
}

namespace XFacets\Tests {

	use RuntimeException;
	use WP_Error;
	use XFacets\Enums\XFacets_Enum_Facet_Source;

	require_once dirname( __DIR__ ) . '/includes/search/xfacets-search-bar-language.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-field-registry.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-config-repository.php';

	final class Fake_Product_Indexable {
		public function prepare_meta( $meta ) {
			$result = array();
			foreach ( $meta as $key => $values ) {
				$denied   = str_contains( strtolower( $key ), 'token' ) || str_contains( strtolower( $key ), 'password' );
				$protected = str_starts_with( $key, '_' );
				if ( $denied || ( $protected && '_catalog_code' !== $key ) ) {
					continue;
				}
				$result[ $key ] = array( array( 'value' => reset( $values ) ) );
			}

			return $result;
		}
	}

	function fail( string $message ): void {
		throw new RuntimeException( $message );
	}

	function assert_same( $expected, $actual, string $message ): void {
		if ( $expected !== $actual ) {
			fail( $message . '\nExpected: ' . var_export( $expected, true ) . '\nActual: ' . var_export( $actual, true ) );
		}
	}

	function assert_error( $actual, string $code, string $message ): void {
		if ( ! $actual instanceof WP_Error || $code !== $actual->get_error_code() ) {
			fail( $message . '\nExpected WP_Error: ' . $code . '\nActual: ' . var_export( $actual, true ) );
		}
	}

	function field( $source, $source_value, $weight, $match = 'text' ): array {
		return compact( 'source', 'source_value', 'weight', 'match' );
	}

	function search_bar_with_fields( array $fields ): array {
		$settings           = \XFacets_Search_Config_Repository::get_search_bar_defaults();
		$settings['fields'] = $fields;

		return $settings;
	}

	$registry = new \XFacets_Search_Field_Registry( new Fake_Product_Indexable() );

	$tests = array();

	$tests['registry_resolves_deterministic_paths'] = static function () use ( $registry ): void {
		assert_same( 'post_title', $registry->resolve_es_path( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title' ), 'WP Title path must be deterministic.' );
		assert_same( 'meta.author.value', $registry->resolve_es_path( XFacets_Enum_Facet_Source::META_FIELD, 'author' ), 'Meta path must end in .value.' );
		assert_same( 'post_tax.product_cat.name', $registry->resolve_es_path( XFacets_Enum_Facet_Source::TAXONOMY, 'product_cat' ), 'Taxonomy path must use post_tax.<taxonomy>.name.' );
		assert_same( 'post_tax.pa_color.name', $registry->resolve_es_path( XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, 'pa_color' ), 'Attribute path must use its pa_* taxonomy.' );
	};

	$tests['registry_resolves_strict_modes_to_normalized_keyword_subfields'] = static function () use ( $registry ): void {
		assert_same( 'post_title.sortable', $registry->resolve_es_path( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 'exact' ), 'Exact Title must use the normalized keyword subfield.' );
		assert_same( 'meta.author.value.sortable', $registry->resolve_es_path( XFacets_Enum_Facet_Source::META_FIELD, 'author', 'prefix' ), 'Prefix meta must use value.sortable.' );
		assert_same( 'post_tax.product_cat.name.sortable', $registry->resolve_es_path( XFacets_Enum_Facet_Source::TAXONOMY, 'product_cat', 'exact' ), 'Exact taxonomy must use name.sortable.' );
		assert_same( 'post_tax.pa_color.name.sortable', $registry->resolve_es_path( XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, 'pa_color', 'prefix' ), 'Prefix attribute must use name.sortable.' );
	};

	$tests['registry_rejects_unsupported_or_unknown_matching_modes'] = static function () use ( $registry ): void {
		foreach ( array( 'post_excerpt', 'post_content' ) as $value ) {
			foreach ( array( 'exact', 'prefix' ) as $match ) {
				assert_error( $registry->validate_match( XFacets_Enum_Facet_Source::POST_CONTENT, $value, $match ), 'unsupported_search_field_match', "{$value} must reject {$match}." );
				assert_error( $registry->resolve_es_path( XFacets_Enum_Facet_Source::POST_CONTENT, $value, $match ), 'unsupported_search_field_match', "{$value} must not resolve a {$match} path." );
			}
		}
		foreach ( array( 'wildcard', 'substring', 'TEXT', '', null, 1 ) as $match ) {
			assert_error( $registry->validate_match( XFacets_Enum_Facet_Source::META_FIELD, 'author', $match ), 'invalid_search_field_match', 'Unknown mode must be rejected: ' . var_export( $match, true ) );
		}
		assert_same( array( 'text' ), $registry->get_supported_matches( 'extension_source', 'x' ), 'Extension sources have no keyword contract and support Text only.' );
	};

	$tests['registry_exposes_match_support_to_the_editor'] = static function () use ( $registry ): void {
		$values = $registry->get_values( XFacets_Enum_Facet_Source::POST_CONTENT );
		assert_same( array( 'text', 'exact', 'prefix' ), $values[0]['matches'], 'Title supports every mode.' );
		assert_same( array( 'text' ), $values[1]['matches'], 'Excerpt supports Text only.' );
		assert_same( array( 'text' ), $values[2]['matches'], 'Content supports Text only.' );
		assert_same( array( 'text', 'exact', 'prefix' ), array_column( $registry->get_matches(), 'value' ), 'Modes must be listed in display order.' );
	};

	$tests['registry_normalizes_strict_values_without_touching_punctuation'] = static function (): void {
		assert_same( '3-imp-8c', \XFacets_Search_Field_Registry::normalize_strict_value( ' 3-IMP-8C ' ), 'Case folds, hyphens stay.' );
		assert_same( '18.30.082', \XFacets_Search_Field_Registry::normalize_strict_value( '18.30.082' ), 'Dots stay.' );
	};

	$tests['registry_rejects_unsupported_or_missing_sources'] = static function () use ( $registry ): void {
		assert_error( $registry->validate( XFacets_Enum_Facet_Source::WOOCOMMERCE, '_price' ), 'invalid_search_field_source', 'Numeric WooCommerce sources must be rejected.' );
		assert_error( $registry->validate( XFacets_Enum_Facet_Source::TAXONOMY, 'missing_taxonomy' ), 'invalid_taxonomy', 'Unknown taxonomies must be rejected.' );
		assert_error( $registry->validate( XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, 'pa_missing' ), 'invalid_product_attribute', 'Unknown attributes must be rejected.' );
	};

	$tests['registry_uses_indexer_meta_contract'] = static function () use ( $registry ): void {
		$meta_source = array_values(
			array_filter(
				$registry->get_sources(),
				static fn( $source ) => XFacets_Enum_Facet_Source::META_FIELD === $source['value']
			)
		)[0];
		assert_same( 'input', $meta_source['value_mode'], 'Meta keys must use a free text input; autocomplete is deferred.' );
		assert_same( true, $registry->validate( XFacets_Enum_Facet_Source::META_FIELD, 'author' ), 'Public meta must be accepted.' );
		assert_same( true, $registry->validate( XFacets_Enum_Facet_Source::META_FIELD, 'custom_catalog_note' ), 'A public meta key does not need to exist in a suggestion catalog.' );
		assert_same( true, $registry->validate( XFacets_Enum_Facet_Source::META_FIELD, '_catalog_code' ), 'Whitelisted protected meta must be accepted.' );
		assert_error( $registry->validate( XFacets_Enum_Facet_Source::META_FIELD, '_private' ), 'meta_key_not_indexable', 'Non-whitelisted protected meta must be rejected.' );
		assert_error( $registry->validate( XFacets_Enum_Facet_Source::META_FIELD, 'api_token' ), 'meta_key_not_indexable', 'Denied public meta must be rejected.' );
		assert_error( $registry->validate( XFacets_Enum_Facet_Source::META_FIELD, 'author.name' ), 'invalid_meta_key_format', 'Unsafe mapping characters must be rejected.' );
	};

	$tests['registry_formats_weighted_es_fields_for_text_rows_only'] = static function () use ( $registry ): void {
		$actual = $registry->to_es_fields(
			array(
				field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 5.0 ),
				field( XFacets_Enum_Facet_Source::META_FIELD, 'author', 4.5 ),
			)
		);
		assert_same( array( 'post_title^5', 'meta.author.value^4.5' ), $actual, 'Canonical fields must produce stable weighted ES expressions.' );
		assert_error(
			$registry->to_es_fields( array( field( XFacets_Enum_Facet_Source::META_FIELD, 'author', 4.5, 'exact' ) ) ),
			'strict_search_field',
			'An Exact row must never be folded into a full-text multi_match.'
		);
	};

	$tests['registry_builds_wp_fallback_descriptors'] = static function () use ( $registry ): void {
		$actual = $registry->to_wp_descriptors(
			array(
				field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_excerpt', 2 ),
				field( XFacets_Enum_Facet_Source::META_FIELD, 'author', 4, 'exact' ),
				field( XFacets_Enum_Facet_Source::TAXONOMY, 'product_cat', 3, 'prefix' ),
				field( XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE, 'pa_color', 1.5 ),
			)
		);

		assert_same(
			array(
				array( 'type' => 'post_field', 'field' => 'post_excerpt', 'weight' => 2.0, 'match' => 'text' ),
				array( 'type' => 'meta', 'key' => 'author', 'weight' => 4.0, 'match' => 'exact' ),
				array( 'type' => 'taxonomy', 'taxonomy' => 'product_cat', 'weight' => 3.0, 'match' => 'prefix' ),
				array( 'type' => 'taxonomy', 'taxonomy' => 'pa_color', 'weight' => 1.5, 'match' => 'text' ),
			),
			$actual,
			'Every field must expose an equivalent WP fallback descriptor with its matching mode.'
		);
	};

	$tests['repository_initializes_defaults_idempotently'] = static function () use ( $registry ): void {
		$GLOBALS['xfacets_test_options'] = array();
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$first      = $repository->get();
		$second     = $repository->get();

		assert_same( 3, $first['schema_version'], 'Search Bar-owned fields are schema 3.' );
		assert_same( array( 5.0, 2.0, 2.0 ), array_column( $first['search_bar']['fields'], 'weight' ), 'Defaults must preserve the 5:2:2 ratio.' );
		assert_same( array( 'text', 'text', 'text' ), array_column( $first['search_bar']['fields'], 'match' ), 'Default fields are Text.' );
		assert_same( false, array_key_exists( 'search', $first ), 'There is no global field list any more.' );
		assert_same( $first, $second, 'Repeated initialization must be idempotent.' );
		assert_same( $first, $GLOBALS['xfacets_test_options'][ \XFacets_Search_Config_Repository::OPTION_NAME ], 'Missing option must be initialized defensively.' );
	};

	$tests['repository_saves_search_bar_fields_in_the_same_snapshot'] = static function () use ( $registry ): void {
		$GLOBALS['xfacets_test_options'] = array();
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$saved      = $repository->save_search_bar(
			search_bar_with_fields(
				array(
					field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', '6' ),
					field( XFacets_Enum_Facet_Source::META_FIELD, 'author', '3.5', 'exact' ),
				)
			),
			42
		);

		assert_same( 3, $saved['schema_version'], 'The option schema must be versioned.' );
		assert_same( 42, $saved['updated_by'], 'The save audit must record the explicit user.' );
		assert_same( 6.0, $saved['search_bar']['fields'][0]['weight'], 'Numeric strings must be canonicalized to floats.' );
		assert_same( 'exact', $saved['search_bar']['fields'][1]['match'], 'The matching mode is stored per field.' );
		assert_same( $saved, $repository->get(), 'The repository must return the complete saved snapshot.' );
		assert_same( $saved['search_bar']['fields'], $repository->get_search_bar_fields(), 'The Search Bar reads its own fields.' );
	};

	$tests['repository_refuses_unsupported_schemas_without_inference_or_writes'] = static function () use ( $registry ): void {
		$legacy_analyzer = array( 'tokenizer' => 'standard', 'filters' => array( 'lowercase' ) );
		foreach ( array( 1, 2, 4, '3', null ) as $schema ) {
			$legacy = array(
				'schema_version' => $schema,
				'search'         => array( 'fields' => array( array( 'source' => 'meta_field', 'source_value' => 'author', 'weight' => 7 ) ) ),
				'analyzer'       => $legacy_analyzer,
				'updated_at'     => '2026-08-01T12:00:00Z',
				'updated_by'     => 41,
			);
			if ( 2 === $schema ) {
				$legacy['search_bar'] = array_merge(
					\XFacets_Search_Config_Repository::get_search_bar_defaults(),
					array( 'placeholder' => 'Find parts', 'minimum_characters' => 2 )
				);
				unset( $legacy['search_bar']['fields'] );
			}
			$GLOBALS['xfacets_test_options'] = array( \XFacets_Search_Config_Repository::OPTION_NAME => $legacy );

			$config = ( new \XFacets_Search_Config_Repository( $registry ) )->get();

			assert_same( array(), $config['search_bar']['fields'], "Schema {$schema}: unsupported fields must not be inferred from defaults or the global list." );
			assert_same( true, '' !== $config['search_bar_warning'], 'Unsupported stored schema must explain its refusal.' );
			assert_same( $legacy_analyzer, $config['analyzer'], "Schema {$schema}: Analyzer data must be preserved." );
			assert_same( $legacy, $GLOBALS['xfacets_test_options'][ \XFacets_Search_Config_Repository::OPTION_NAME ], "Schema {$schema}: reading must not rewrite the stored option." );
			if ( 2 === $schema ) {
				assert_same( 'Find parts', $config['search_bar']['placeholder'], 'Schema 2 Search Bar settings must be kept.' );
				assert_same( 2, $config['search_bar']['minimum_characters'], 'Schema 2 Search Bar settings must be kept.' );
			}
		}
	};

	$tests['repository_canonicalizes_search_bar_and_preserves_other_sections'] = static function () use ( $registry ): void {
		$GLOBALS['xfacets_test_options'] = array(
			\XFacets_Search_Config_Repository::OPTION_NAME => array_merge(
				\XFacets_Search_Config_Repository::get_defaults(),
				array( 'analyzer' => array( 'kept' => true ) )
			),
		);
		$GLOBALS['xfacets_test_posts'][21] = (object) array(
			'ID'           => 21,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_content' => '<!-- wp:xfacets/search-results /-->',
		);
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$saved      = $repository->save_search_bar(
			array(
				'results_page_id'    => 21,
				'placeholder'        => 'Find products',
				'minimum_characters' => 2,
				'completion_limit'   => 7,
				'product_limit'      => 4,
				'trending'           => array(
					array( 'type' => 'text', 'query' => ' galaxy ', 'label' => 'Galaxy phones', 'lang' => 'en_US', 'position' => 99 ),
					array( 'type' => 'term', 'taxonomy' => 'product_cat', 'term_id' => 10, 'label' => '', 'lang' => 'en_US', 'position' => 42 ),
				),
				'fields'             => array( field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 9 ) ),
			),
			88
		);

		assert_same( array( 'kept' => true ), $saved['analyzer'], 'Search Bar saves must preserve Analyzer.' );
		assert_same( 88, $saved['updated_by'], 'Search Bar saves must update the audit user.' );
		assert_same( 'galaxy', $saved['search_bar']['trending'][0]['query'], 'Text queries must be sanitized.' );
		assert_same( array( 0, 1 ), array_column( $saved['search_bar']['trending'], 'position' ), 'Submitted positions must be replaced by canonical order.' );
		assert_same( array( field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 9.0 ) ), $saved['search_bar']['fields'], 'Fields are saved with the other Search Bar settings.' );
	};

	$tests['repository_rejects_a_search_bar_without_valid_fields'] = static function () use ( $registry ): void {
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$settings   = \XFacets_Search_Config_Repository::get_search_bar_defaults();
		unset( $settings['fields'] );
		assert_error( $repository->canonicalize_search_bar( $settings ), 'empty_search_fields', 'A Search Bar without fields must be rejected.' );
		assert_error(
			$repository->canonicalize_search_bar( search_bar_with_fields( array( field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_content', 2, 'exact' ) ) ) ),
			'unsupported_search_field_match',
			'Exact content must be rejected, not reinterpreted as Text.'
		);
	};

	$tests['repository_rejects_invalid_search_bar_values_and_duplicates'] = static function () use ( $registry ): void {
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$defaults   = \XFacets_Search_Config_Repository::get_search_bar_defaults();

		$invalid_number = $defaults;
		$invalid_number['minimum_characters'] = 11;
		assert_error( $repository->canonicalize_search_bar( $invalid_number ), 'invalid_search_bar_number', 'Out-of-range behavior settings must be rejected.' );

		$duplicate = $defaults;
		$duplicate['trending'] = array(
			array( 'type' => 'text', 'query' => 'Phones', 'lang' => 'en_US' ),
			array( 'type' => 'text', 'query' => 'phones', 'lang' => 'en_US' ),
		);
		assert_error( $repository->canonicalize_search_bar( $duplicate ), 'duplicate_trending_entry', 'Case-insensitive duplicates in one language must be rejected.' );

		$bad_term = $defaults;
		$bad_term['trending'] = array( array( 'type' => 'term', 'taxonomy' => 'product_cat', 'term_id' => 999, 'lang' => 'en_US' ) );
		assert_error( $repository->canonicalize_search_bar( $bad_term ), 'invalid_trending_term', 'Missing terms must be rejected at save time.' );

		$GLOBALS['xfacets_test_posts'][22] = (object) array( 'ID' => 22, 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => 'No results block' );
		$bad_page = $defaults;
		$bad_page['results_page_id'] = 22;
		assert_error( $repository->canonicalize_search_bar( $bad_page ), 'missing_search_results_block', 'A destination without Search Results must be rejected.' );
	};

	$tests['repository_does_not_persist_always_on_frontend_behavior'] = static function () use ( $registry ): void {
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$settings   = \XFacets_Search_Config_Repository::get_search_bar_defaults();

		assert_same(
			array( 'results_page_id', 'placeholder', 'minimum_characters', 'completion_limit', 'product_limit', 'taxonomy_groups', 'trending', 'fields' ),
			array_keys( $settings ),
			'Correction, recent searches and Featured products are always-on runtime behavior and must not be persisted as settings.'
		);

		// A snapshot written before those keys were dropped must not carry them forward.
		$legacy = $settings + array( 'show_correction' => false, 'show_recent' => false, 'show_featured_products' => false );
		$canonical = $repository->canonicalize_search_bar( $legacy, false );

		assert_same( array_keys( $settings ), array_keys( $canonical ), 'Canonicalization must drop unknown legacy toggle keys instead of re-persisting them.' );
	};

	$tests['repository_stores_trending_under_an_allowed_language_only'] = static function () use ( $registry ): void {
		$GLOBALS['xfacets_test_options'] = array();
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$settings   = \XFacets_Search_Config_Repository::get_search_bar_defaults();

		// `de_DE` is what `determine_locale()` used to return for an editor whose *profile*
		// language differed from the site's. The entry was stored under a language the public
		// endpoint never asks for, so it was accepted, validated and then never rendered.
		$settings['trending'] = array(
			array( 'type' => 'text', 'query' => 'samsung', 'label' => 'Samsung', 'position' => 0, 'lang' => 'de_DE' ),
		);
		$saved = $repository->save_search_bar( $settings, 1 );

		assert_same( 'en_US', $saved['search_bar']['trending'][0]['lang'], 'An entry submitted under an unserved language must collapse to the site language.' );
		assert_same(
			array( array( 'label' => 'Samsung', 'query' => 'samsung' ) ),
			$repository->get_resolved_trending( 'en_US' ),
			'The stored entry must be reachable by the language the public endpoint resolves to.'
		);
		assert_same(
			array( array( 'label' => 'Samsung', 'query' => 'samsung' ) ),
			$repository->get_resolved_trending( 'de_DE' ),
			'A request for an unserved language must resolve to the default rather than return nothing.'
		);
	};

	$tests['repository_resolves_current_term_names_and_omits_deleted_terms'] = static function () use ( $registry ): void {
		$GLOBALS['xfacets_test_options'] = array();
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$settings   = \XFacets_Search_Config_Repository::get_search_bar_defaults();
		$settings['trending'] = array(
			array( 'type' => 'term', 'taxonomy' => 'product_cat', 'term_id' => 10, 'query' => '', 'label' => '', 'position' => 0, 'lang' => 'en_US' ),
			array( 'type' => 'term', 'taxonomy' => 'product_cat', 'term_id' => 11, 'query' => '', 'label' => 'Portable computers', 'position' => 1, 'lang' => 'en_US' ),
		);
		$repository->save_search_bar( $settings, 1 );
		$GLOBALS['xfacets_test_terms']['product_cat:10']->name = 'Smartphones';
		unset( $GLOBALS['xfacets_test_terms']['product_cat:11'] );

		assert_same(
			array( array( 'label' => 'Smartphones', 'query' => 'Smartphones' ) ),
			$repository->get_resolved_trending( 'en_US' ),
			'Resolved Trending data must follow term renames and omit deleted terms.'
		);
		$admin = $repository->get_search_bar_for_admin();
		assert_same( false, $admin['trending'][1]['valid'], 'Deleted terms must remain visible and flagged in admin state.' );
	};

	$tests['results_page_translation_preserves_admin_and_validates_frontend'] = static function () use ( $registry ): void {
		$config = \XFacets_Search_Config_Repository::get_defaults();
		$config['search_bar']['results_page_id'] = 21;
		$GLOBALS['xfacets_test_options'] = array( \XFacets_Search_Config_Repository::OPTION_NAME => $config );
		foreach ( array( 21, 29 ) as $id ) {
			$GLOBALS['xfacets_test_posts'][ $id ] = (object) array( 'ID' => $id, 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '[xfacets_search_results]' );
		}
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$GLOBALS['xfacets_test_page_translation'] = 29;
		assert_same( '/page/21', $repository->get_results_page_status()['url'], 'Admin keeps the configured original page.' );
		assert_same( '/page/29', $repository->get_results_page_status( true )['url'], 'Frontend submits to the translated page.' );
		$GLOBALS['xfacets_test_posts'][ 29 ]->post_status = 'draft';
		assert_same( '', $repository->get_results_page_status( true )['url'], 'An unpublished translated results page cannot be used.' );
		$GLOBALS['xfacets_test_page_translation'] = new WP_Error( 'missing_translation', 'Missing translation' );
		assert_same( '', $repository->get_results_page_status( true )['url'], 'Missing translations cannot fall back to another language.' );
		unset( $GLOBALS['xfacets_test_page_translation'] );
	};

	$tests['repository_fails_closed_when_stored_search_bar_fields_are_invalid'] = static function () use ( $registry ): void {
		$stored = \XFacets_Search_Config_Repository::get_defaults();
		$stored['search_bar']['placeholder'] = 'Kept placeholder';
		$stored['search_bar']['fields']      = array( field( XFacets_Enum_Facet_Source::TAXONOMY, 'missing_taxonomy', 8 ) );
		$GLOBALS['xfacets_test_options'] = array( \XFacets_Search_Config_Repository::OPTION_NAME => $stored );

		$repository = new \XFacets_Search_Config_Repository( $registry );
		$config     = $repository->get();
		assert_same( array(), $config['search_bar']['fields'], 'An invalid stored list must not fall back to the default corpus.' );
		assert_same( 'The taxonomy is not available for indexed products.', $config['search_bar_warning'], 'The reason must be visible to the admin.' );
		assert_same( 'Kept placeholder', $config['search_bar']['placeholder'], 'Unrelated Search Bar settings survive.' );
		assert_same( 'The taxonomy is not available for indexed products.', $repository->get_search_bar_for_admin()['fields_warning'], 'The admin state carries the warning.' );
	};

	$tests['repository_fails_closed_on_a_newer_schema'] = static function () use ( $registry ): void {
		$stored                   = \XFacets_Search_Config_Repository::get_defaults();
		$stored['schema_version'] = 4;
		$GLOBALS['xfacets_test_options'] = array( \XFacets_Search_Config_Repository::OPTION_NAME => $stored );

		$config = ( new \XFacets_Search_Config_Repository( $registry ) )->get();
		assert_same( array(), $config['search_bar']['fields'], 'Fields written by a newer version must not be replaced by the defaults.' );
		assert_same( true, '' !== $config['search_bar_warning'], 'The admin must see why the Search Bar matches nothing.' );
	};

	$tests['repository_rejects_malformed_fields'] = static function () use ( $registry ): void {
		$repository = new \XFacets_Search_Config_Repository( $registry );
		assert_error( $repository->canonicalize_fields( array() ), 'empty_search_fields', 'An empty corpus must be rejected.' );
		assert_error( $repository->canonicalize_fields( null ), 'empty_search_fields', 'A missing list must be rejected.' );
		assert_error( $repository->canonicalize_fields( array( 'a' => field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 5 ) ) ), 'empty_search_fields', 'A keyed object is not a list.' );
		assert_error(
			$repository->canonicalize_fields(
				array(
					field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 5 ),
					field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 2, 'exact' ),
				)
			),
			'duplicate_search_field',
			'The same field with another mode is still a duplicate.'
		);

		foreach ( array( 0, -1, INF, NAN, 'arbitrary', 100.1, null, true ) as $weight ) {
			assert_error(
				$repository->canonicalize_fields( array( field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', $weight ) ) ),
				'invalid_search_field_weight',
				'Invalid weight must be rejected: ' . var_export( $weight, true )
			);
		}

		$missing = field( XFacets_Enum_Facet_Source::META_FIELD, 'author', 2 );
		unset( $missing['match'] );
		assert_error( $repository->canonicalize_fields( array( $missing ) ), 'invalid_search_field_keys', 'A row without a matching mode must be rejected.' );
		$path = field( XFacets_Enum_Facet_Source::META_FIELD, 'author', 2 ) + array( 'path' => 'meta.author.value.sortable' );
		assert_error( $repository->canonicalize_fields( array( $path ) ), 'invalid_search_field_keys', 'A caller-supplied Elasticsearch path must be rejected.' );
		assert_error( $repository->canonicalize_fields( array( field( XFacets_Enum_Facet_Source::META_FIELD, 'author', 2, 'wildcard' ) ) ), 'invalid_search_field_match', 'Unknown modes must be rejected.' );
		assert_error( $repository->canonicalize_fields( array( field( XFacets_Enum_Facet_Source::META_FIELD, array( 'x' ), 2 ) ) ), 'invalid_search_field', 'Non-string values must be rejected.' );
		assert_error( $repository->canonicalize_fields( array( field( XFacets_Enum_Facet_Source::META_FIELD, '_private', 2, 'exact' ) ) ), 'meta_key_not_indexable', 'The meta allowlist applies to strict fields too.' );
		assert_error( $repository->canonicalize_fields( array_fill( 0, 21, field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 1 ) ) ), 'too_many_search_fields', 'At most 20 fields.' );
	};

	$tests['repository_is_last_write_wins'] = static function () use ( $registry ): void {
		$GLOBALS['xfacets_test_options'] = array();
		$repository = new \XFacets_Search_Config_Repository( $registry );
		$repository->save_search_bar( search_bar_with_fields( array( field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_title', 5 ) ) ), 1 );
		$last = $repository->save_search_bar( search_bar_with_fields( array( field( XFacets_Enum_Facet_Source::POST_CONTENT, 'post_content', 8 ) ) ), 2 );

		assert_same( $last, $repository->get(), 'The latest valid snapshot must replace the previous snapshot.' );
		assert_same( 2, $last['updated_by'], 'Last-write-wins must keep the latest audit user.' );
	};

	$failures = 0;
	foreach ( $tests as $name => $test ) {
		try {
			$test();
			echo "PASS {$name}\n";
		} catch ( \Throwable $error ) {
			$failures++;
			echo "FAIL {$name}: {$error->getMessage()}\n";
		}
	}

	exit( $failures > 0 ? 1 : 0 );
}

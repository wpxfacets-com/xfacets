<?php
/**
 * Search facet CRUD validates its own fields through the shared Search Bar validation before
 * anything is saved, and every other facet type stores none.
 *
 * Run with: php tests/test-admin-search-facet-fields.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	$GLOBALS['xfacets_test_created'] = array();
	$GLOBALS['xfacets_test_filters'] = array();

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

	function add_action() {}

	function __( $text, $domain = null ) {
		return $text;
	}

	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['xfacets_test_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}

		return $value;
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function wp_unslash( $value ) {
		return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
	}

	function sanitize_title( $value ) {
		return strtolower( (string) $value );
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}

	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}

	function absint( $value ) {
		return abs( (int) $value );
	}

	function wp_unique_post_slug( $slug ) {
		return $slug;
	}

	function get_object_taxonomies() {
		return array();
	}

	function wc_get_attribute_taxonomies() {
		return array();
	}

	function xfacets_map_display_type_to_ui_facet_type( $display_type ) {
		return 'search' === $display_type ? 'search' : 'refinement_list';
	}

	/** Records every facet the save path builds; a rejected save must not create one. */
	final class XFacets_Test_Facet {
		public array $props = array();

		public function __call( $name, $args ) {
			if ( str_starts_with( $name, 'set_' ) ) {
				$this->props[ substr( $name, 4 ) ] = $args[0];
			}
			if ( 'get_id' === $name ) {
				return 0;
			}

			return null;
		}

		public function save() {
			$this->props['saved'] = true;
		}
	}

	function xfacets_factory_create_facet( $id ) {
		$facet                            = new XFacets_Test_Facet();
		$GLOBALS['xfacets_test_created'][] = $facet;

		return $facet;
	}
}

namespace XFacets\Tests {

	require_once __DIR__ . '/lib/assertions.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-display-type.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-field-registry.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-config-repository.php';
	require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-filter-forms.php';

	function posted( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'                  => 0,
				'title'               => 'Code',
				'slug'                => 'code',
				'source'              => 'search_fields',
				'display_type'        => 'search',
				'source_value'        => array(),
				'show_when'           => 'always',
				'show_see_more'       => 'false',
				'limit_visible_terms' => '',
				// Form-encoded AJAX posts every scalar as a string.
				'search_fields'       => array(
					array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => '5', 'match' => 'text' ),
					array( 'source' => 'post_content', 'source_value' => 'post_excerpt', 'weight' => '2', 'match' => 'text' ),
				),
			),
			$overrides
		);
	}

	$tests = array();

	$tests['valid_search_facet_saves_its_canonical_fields'] = static function (): void {
		$GLOBALS['xfacets_test_created'] = array();
	$GLOBALS['xfacets_test_filters'] = array();
		$facet = \XFacets_Admin_Filter_Forms::save_posted_facet( posted(), 7 );

		xfacets_false( is_wp_error( $facet ), 'A valid Search facet was rejected.' );
		xfacets_same( 5.0, $facet->props['search_fields'][0]['weight'], 'Posted string weights are canonicalized.' );
		xfacets_same( 'text', $facet->props['search_fields'][1]['match'], 'The matching mode is kept per field.' );
		xfacets_same( '', $facet->props['source_value'], 'A Search facet never stores a source value.' );
		xfacets_true( $facet->props['saved'] ?? false, 'The facet must be saved through the existing CRUD path.' );
	};

	$tests['invalid_search_fields_are_rejected_before_any_facet_is_built'] = static function (): void {
		$cases = array(
			'missing list'      => array( 'search_fields' => null ),
			'empty list'        => array( 'search_fields' => array() ),
			'unsupported mode'  => array( 'search_fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_content', 'weight' => '2', 'match' => 'exact' ) ) ),
			'missing key'       => array( 'search_fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => '2' ) ) ),
			'invalid weight'    => array( 'search_fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => '0', 'match' => 'text' ) ) ),
			'duplicate'         => array( 'search_fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => '2', 'match' => 'text' ), array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => '3', 'match' => 'exact' ) ) ),
			'client path'       => array( 'search_fields' => array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => '2', 'match' => 'text', 'es_path' => 'post_title.sortable' ) ) ),
			'display type only' => array( 'source' => 'taxonomy', 'search_fields' => array() ),
		);
		foreach ( $cases as $label => $overrides ) {
			$GLOBALS['xfacets_test_created'] = array();
	$GLOBALS['xfacets_test_filters'] = array();
			xfacets_true( is_wp_error( \XFacets_Admin_Filter_Forms::save_posted_facet( posted( $overrides ), 7 ) ), "{$label}: the invalid Search facet was accepted." );
			xfacets_same( array(), $GLOBALS['xfacets_test_created'], "{$label}: nothing may be built or saved." );
		}
	};

	$tests['other_facet_types_store_no_search_fields'] = static function (): void {
		$GLOBALS['xfacets_test_created'] = array();
	$GLOBALS['xfacets_test_filters'] = array();
		$facet = \XFacets_Admin_Filter_Forms::save_posted_facet(
			posted( array( 'source' => 'taxonomy', 'display_type' => 'checkbox', 'source_value' => array( 'taxonomy' => 'product_cat' ) ) ),
			7
		);

		xfacets_same( array(), $facet->props['search_fields'], 'A non-Search facet clears any field list.' );
		xfacets_same( 'product_cat', $facet->props['source_value'], 'Its source value is saved as before.' );
	};

	$tests['unsanitized_search_fields_are_rejected_before_extension_filter'] = static function (): void {
		$filter_calls = 0;
		$GLOBALS['xfacets_test_filters']['xfacets_validate_search_field'] = array(
			static function ( $result, $source, $source_value ) use ( &$filter_calls ) {
				++$filter_calls;

				return 'custom_source' === $source && 'supplier_code' === $source_value ? true : $result;
			},
		);

		$hostile_cases = array(
			'html source'       => array( 'source' => '<script>x</script>', 'source_value' => 'supplier_code', 'weight' => '2', 'match' => 'text' ),
			'uppercase source'  => array( 'source' => 'Custom_Source', 'source_value' => 'supplier_code', 'weight' => '2', 'match' => 'text' ),
			'script value'      => array( 'source' => 'custom_source', 'source_value' => '<script>alert(1)</script>', 'weight' => '2', 'match' => 'text' ),
			'html in value'     => array( 'source' => 'custom_source', 'source_value' => 'supplier<b>code</b>', 'weight' => '2', 'match' => 'text' ),
			'uppercase match'   => array( 'source' => 'custom_source', 'source_value' => 'supplier_code', 'weight' => '2', 'match' => 'TEXT' ),
		);
		foreach ( $hostile_cases as $label => $row ) {
			$GLOBALS['xfacets_test_created'] = array();
			$result                          = \XFacets_Admin_Filter_Forms::save_posted_facet( posted( array( 'search_fields' => array( $row ) ) ), 7 );
			xfacets_true( is_wp_error( $result ), "{$label}: unsanitized search field was accepted." );
			xfacets_same( array(), $GLOBALS['xfacets_test_created'], "{$label}: unsanitized search field created a facet." );
		}
		xfacets_same( 0, $filter_calls, 'Hostile search field inputs must be rejected before reaching xfacets_validate_search_field.' );

		// A clean extension source/value reaches the filter and saves cleanly.
		$GLOBALS['xfacets_test_created'] = array();
		$clean                           = \XFacets_Admin_Filter_Forms::save_posted_facet(
			posted(
				array(
					'search_fields' => array(
						array( 'source' => 'custom_source', 'source_value' => 'supplier_code', 'weight' => '3', 'match' => 'text' ),
					),
				)
			),
			7
		);
		xfacets_false( is_wp_error( $clean ), 'A clean extension search field was rejected.' );
		xfacets_same( 1, $filter_calls, 'A clean extension source must invoke xfacets_validate_search_field.' );
		xfacets_same( 'supplier_code', $clean->props['search_fields'][0]['source_value'], 'The sanitized extension source value must be saved.' );

		$GLOBALS['xfacets_test_filters'] = array();
	};

	xfacets_run( $tests, 'admin Search facet field tests' );
}

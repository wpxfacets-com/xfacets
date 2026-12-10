<?php
/**
 * Focused regression tests for the global Search Fields facet source.
 *
 * Run with: php tests/test-search-facet-source.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	function __( $text, $domain = null ) {
		return $text;
	}
}

namespace XFacets\Tests {

	use RuntimeException;
	use XFacets\Enums\XFacets_Enum_Facet_Display_Type;
	use XFacets\Enums\XFacets_Enum_Facet_Source;

	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source-value.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-type.php';
	require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-display-type.php';
	require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-item.php';
	require_once dirname( __DIR__ ) . '/includes/xfacets-data.php';
	require_once dirname( __DIR__ ) . '/includes/mappings/xfacets-map-functions.php';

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

	$sources       = xfacets_get_facet_sources_list();
	$source_labels = array();
	foreach ( $sources as $source ) {
		$source_labels[ $source->get_id() ] = $source->get_name();
	}

	assert_same(
		'Search Fields',
		$source_labels[ XFacets_Enum_Facet_Source::SEARCH_FIELDS ] ?? null,
		'The facet editor must expose the global Search Fields source.'
	);
	assert_same(
		'Post Meta Keys',
		$source_labels[ XFacets_Enum_Facet_Source::META_FIELD ] ?? null,
		'The free-text postmeta source must have an explicit label.'
	);
	assert_true(
		! isset( $source_labels[ XFacets_Enum_Facet_Source::POST_CONTENT ] ),
		'POST_CONTENT belongs to the global Fields registry and must not appear as a facet source.'
	);

	assert_same(
		array( XFacets_Enum_Facet_Display_Type::SEARCH ),
		xfacets_map_facet_source_to_display_type( XFacets_Enum_Facet_Source::SEARCH_FIELDS, '' ),
		'Search Fields must allow only the Search display type.'
	);

	$meta_types = xfacets_map_facet_source_to_display_type( XFacets_Enum_Facet_Source::META_FIELD, 'author' );
	assert_true( in_array( XFacets_Enum_Facet_Display_Type::CHECKBOX, $meta_types, true ), 'Post Meta Keys must retain filtering display types.' );
	assert_true( ! in_array( XFacets_Enum_Facet_Display_Type::SEARCH, $meta_types, true ), 'Post Meta Keys must not define a local Search corpus.' );

	assert_same(
		array(
			array(
				'source'       => array( XFacets_Enum_Facet_Source::SEARCH_FIELDS ),
				'source_value' => array(),
			),
		),
		xfacets_map_facet_display_type_to_source( XFacets_Enum_Facet_Display_Type::SEARCH ),
		'The inverse display-type map must accept Search Fields exclusively.'
	);

	echo "Search facet source tests passed.\n";
}

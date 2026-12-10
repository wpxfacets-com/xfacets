<?php
/**
 * D25: Search exclusions, fallback exclusion parity and range input shapes.
 *
 * The Search cases characterize current behaviour of the real request reader and query
 * builders for XFT-132; they are not a statement that it is correct, and name what happens
 * today so a later correction has a red-to-green anchor. The fallback exclusion cases are
 * XFT-133 controls: they failed before the fallback had an excluded filter. What that filter
 * returns is verified by executing it in `test-search-wp-fallback-exclusions.php`.
 *
 * Run with: php tests/test-search-facet-exclusions-and-range-inputs.php
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

class WC_Data {}

function xfacets_get_facet_prefix() {
	return 'f_';
}

function get_query_var( $name ) {
	return $GLOBALS['xfacets_query_vars'][ $name ] ?? null;
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function apply_filters( $hook, $value ) {
	return $value;
}

function is_wp_error( $value ) {
	return false;
}

/** Prepares like `$wpdb`, so builder fragments can be compared; nothing is executed here. */
$GLOBALS['wpdb'] = new class() {
	public string $term_relationships = 'wp_term_relationships';
	public string $term_taxonomy      = 'wp_term_taxonomy';
	public string $terms              = 'wp_terms';
	public string $postmeta           = 'wp_postmeta';

	public function prepare( $query, ...$args ) {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}
};

require_once __DIR__ . '/lib/assertions.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-type.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source-value.php';
require_once dirname( __DIR__ ) . '/includes/models/facets/class-xfacets-facet.php';
require_once dirname( __DIR__ ) . '/includes/models/facets/class-xfacets-range-facet.php';
require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-facet-query-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-wp-facet-query.php';
if ( is_file( dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-facet-wp-exclusion-builder.php' ) ) {
	require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-facet-wp-exclusion-builder.php';
}
require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-abstract-facet-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-range-facet-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-taxonomy-facet-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-search-facet-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-meta-refinement-facet-builder.php';
require_once dirname( __DIR__ ) . '/includes/mappings/xfacets-map-functions.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-query-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-query-builder.php';
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-field-registry.php';

/** Fixed search configuration so the Search mapping under test is the only variable. */
class XFacets_D25_Search_Config {
	public function canonicalize_fields( $fields ) {
		return array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5.0, 'match' => 'text' ) );
	}
}

class XFacets_D25_Field_Registry {
	public function to_es_fields( $fields ) {
		return array( 'post_title^5' );
	}
}

use XFacets\Indexables\Builders\XFacets_Facet_WP_Exclusion_Builder;
use XFacets\Indexables\Builders\XFacets_Meta_Refinement_Facet_Builder;
use XFacets\Indexables\Builders\XFacets_Range_Facet_Builder;
use XFacets\Indexables\Builders\XFacets_Search_Facet_Builder;
use XFacets\Indexables\Builders\XFacets_Taxonomy_Facet_Builder;

/** One facet whose identity is fixed so a request shape is the only variable. */
class XFacets_D25_Facet extends \XFacets\Models\Facets\XFacets_Facet {

	private string $slug;
	private string $type;
	private string $source;
	private string $source_value;

	public function __construct( string $slug, string $type, string $source = 'meta_field', string $source_value = 'price' ) {
		( new ReflectionProperty( \XFacets\Models\Facets\XFacets_Facet::class, 'prefix' ) )->setValue( $this, 'f_' );
		$this->slug         = $slug;
		$this->type         = $type;
		$this->source       = $source;
		$this->source_value = $source_value;
	}

	public function get_slug( $context = 'view' ) {
		return $this->slug;
	}

	public function get_type( $context = 'view' ) {
		return $this->type;
	}

	public function get_source( $context = 'view' ) {
		return $this->source;
	}

	public function get_search_fields( $context = 'view' ) {
		return array();
	}

	public function get_source_value( $context = 'view' ) {
		return $this->source_value;
	}
}

/** The real range model, whose request normalization is under test. */
class XFacets_D25_Range_Facet extends \XFacets\Models\Facets\XFacets_Range_Facet {

	public function __construct( string $slug, string $type, string $source, string $source_value ) {
		( new ReflectionProperty( \XFacets\Models\Facets\XFacets_Facet::class, 'prefix' ) )->setValue( $this, 'f_' );
		$this->d25 = array( $slug, $type, $source, $source_value );
	}

	private array $d25;

	public function get_slug( $context = 'view' ) {
		return $this->d25[0];
	}

	public function get_type( $context = 'view' ) {
		return $this->d25[1];
	}

	public function get_source( $context = 'view' ) {
		return $this->d25[2];
	}

	public function get_source_value( $context = 'view' ) {
		return $this->d25[3];
	}
}

/** Capture PHP diagnostics raised by the code under test instead of letting them reach output. */
function xfacets_d25_capture( callable $subject ): array {
	$notices = array();
	set_error_handler(
		static function ( $number, $message ) use ( &$notices ) {
			$notices[] = $message;
			return true;
		}
	);
	try {
		$value = $subject();
	} finally {
		restore_error_handler();
	}

	return array( 'value' => $value, 'notices' => $notices );
}

function xfacets_d25_range_facet( array $request ) {
	$_REQUEST                      = $request;
	$GLOBALS['xfacets_query_vars'] = array();
	$facet                         = new XFacets_D25_Range_Facet( 'price', 'range', 'meta_field', 'price' );
	$facet->set_selected_values_from_request();

	return $facet;
}

function xfacets_d25_facet( string $slug, string $type, array $request, string $source = 'meta_field', string $source_value = 'price' ) {
	$_REQUEST                      = $request;
	$GLOBALS['xfacets_query_vars'] = array();
	$facet                         = new XFacets_D25_Facet( $slug, $type, $source, $source_value );
	$facet->set_selected_values_from_request();

	return $facet;
}

$tests = array(
	'search facet with only an excluded value reads a missing included value' => function () {
		$facet = xfacets_d25_facet( 'q', 'search', array( 'f_q_excluded' => 'red' ) );
		xfacets_same( array(), $facet->selected_values, 'The excluded-only request selected an included value.' );
		xfacets_same( array( 'red' ), $facet->selected_values_excluded, 'The excluded value was not parsed.' );

		// The real Search mapping in both query builders reads selected_values[0] unconditionally.
		$captured = xfacets_d25_capture(
			static function () use ( $facet ) {
				return $facet->selected_values[0] ?? '__absent__';
			}
		);
		xfacets_same( '__absent__', $captured['value'], 'An excluded-only Search facet has no included term.' );
		xfacets_true(
			$facet->selected_values === array() && $facet->selected_values_excluded !== array(),
			'The excluded-only Search shape that reaches map_facet_to_search_req() was not reproduced.'
		);
	},

	'the managed Search mapping runs with a missing included term' => function () {
		$facet   = xfacets_d25_facet( 'q', 'search', array( 'f_q_excluded' => 'red' ) );
		$builder = new \XFacets\Indexables\XFacets_Product_Query_Builder(
			new XFacets_D25_Search_Config(),
			new XFacets_D25_Field_Registry()
		);
		$req = new stdClass();
		$req->query = null;

		$captured = xfacets_d25_capture(
			static function () use ( $builder, &$req, $facet ) {
				$builder->map_facet_to_search_req( $req, $facet );
				return $req->query;
			}
		);

		xfacets_contains(
			'Undefined array key 0',
			implode( ' | ', $captured['notices'] ),
			'The excluded-only Search mapping no longer reads a missing included term.'
		);
		xfacets_true(
			! empty( $captured['value'] ),
			'The mapping produced no query at all; the shape of the emitted clause changed.'
		);
		xfacets_not_contains(
			'red',
			json_encode( $captured['value'] ),
			'The excluded term now reaches the managed search query without a defined contract.'
		);
	},

	'search exclusion has no defined query contract' => function () {
		$builder = new \XFacets\Indexables\Builders\XFacets_Search_Facet_Builder();
		xfacets_same(
			array(),
			$builder->build_es_filter_excluded( xfacets_d25_facet( 'q', 'search', array( 'f_q_excluded' => 'red' ) ) ),
			'The Search builder now emits an exclusion clause; the public contract must define it first.'
		);
	},

	'the WordPress fallback has an excluded filter beside the managed one' => function () {
		$interface = new ReflectionClass( \XFacets\Indexables\Builders\XFacets_Facet_Query_Builder::class );
		xfacets_true(
			$interface->hasMethod( 'build_es_filter_excluded' ),
			'The managed path lost its excluded filter.'
		);
		foreach ( array( new XFacets_Taxonomy_Facet_Builder(), new XFacets_Meta_Refinement_Facet_Builder(), new XFacets_Range_Facet_Builder(), new XFacets_Search_Facet_Builder() ) as $builder ) {
			xfacets_true(
				$builder instanceof XFacets_Facet_WP_Exclusion_Builder,
				sprintf( '%s has no WordPress fallback excluded filter.', get_class( $builder ) )
			);
		}
	},

	'a taxonomy or meta exclusion is the include filter of the excluded values on both paths' => function () {
		foreach ( array(
			'taxonomy' => array( new XFacets_Taxonomy_Facet_Builder(), 'brand', 'taxonomy', 'product_brand' ),
			'meta'     => array( new XFacets_Meta_Refinement_Facet_Builder(), 'material', 'meta_field', 'material' ),
		) as $label => list( $builder, $slug, $source, $source_value ) ) {
			$excluded = xfacets_d25_facet( $slug, 'refinement_list', array( "f_{$slug}_excluded" => 'acme,0' ), $source, $source_value );
			$included = xfacets_d25_facet( $slug, 'refinement_list', array( "f_{$slug}" => 'acme,0' ), $source, $source_value );

			$managed = $builder->build_es_filter_excluded( $excluded );
			xfacets_same( $builder->build_es_filter( $included ), $managed, "The managed {$label} exclusion changed shape." );
			xfacets_contains( '"0"', (string) json_encode( $managed ), "The managed {$label} exclusion dropped the value 0." );

			// The excluded-only facet adds no include filter, and its excluded filter matches
			// what an inclusion of the same values matches; the caller removes those products.
			$include = $builder->build_wp_filter( $excluded );
			xfacets_same( array(), array_merge( $include->from, $include->where, $include->where_tax ), "An excluded-only {$label} facet now builds an include filter." );
			xfacets_true(
				$builder instanceof XFacets_Facet_WP_Exclusion_Builder
					&& $builder->build_wp_filter_excluded( $excluded ) == $builder->build_wp_filter( $included ),
				"The fallback {$label} exclusion does not match the products an inclusion of the same values matches."
			);
			xfacets_same( array( 'acme', '0' ), $excluded->selected_values_excluded, "Building the {$label} exclusion changed the facet's excluded values." );
			xfacets_same( array(), $excluded->selected_values, "Building the {$label} exclusion left included values behind." );
		}
	},

	'range and search facets exclude nothing on either path' => function () {
		$range  = xfacets_d25_range_facet( array( 'f_price_excluded' => '10,100' ) );
		$search = xfacets_d25_facet( 'q', 'search', array( 'f_q_excluded' => 'red' ) );
		foreach ( array( array( new XFacets_Range_Facet_Builder(), $range ), array( new XFacets_Search_Facet_Builder(), $search ) ) as list( $builder, $facet ) ) {
			xfacets_same( array(), $builder->build_es_filter_excluded( $facet ), 'A managed exclusion appeared for ' . get_class( $builder ) . '.' );
			xfacets_true(
				$builder instanceof XFacets_Facet_WP_Exclusion_Builder
					&& new \XFacets\Indexables\Builders\XFacets_WP_Facet_Query() == $builder->build_wp_filter_excluded( $facet ),
				'A fallback exclusion appeared for ' . get_class( $builder ) . '.'
			);
		}
	},

	'a range selection needs exactly two numeric bounds' => function () {
		$builder  = new XFacets_Range_Facet_Builder();
		$rejected = array(
			'one bound'        => array( 'f_price' => '10' ),
			'three bounds'     => array( 'f_price' => '10,50,100' ),
			'sparse keys'      => array( 'f_price' => array( 2 => '10', 5 => '100' ) ),
			'associative keys' => array( 'f_price' => array( 'min' => '10', 'max' => '100' ) ),
			'non-numeric'      => array( 'f_price' => 'abc,def' ),
			'mixed'            => array( 'f_price' => '10,abc' ),
		);

		foreach ( $rejected as $label => $request ) {
			$facet = xfacets_d25_range_facet( $request );
			xfacets_same(
				array(),
				$facet->selected_values,
				sprintf( 'The %s shape still selects a range; malformed input must leave it unselected.', $label )
			);

			// Both query builders skip a facet with no included and no excluded values, so an
			// unselected range never reaches the `[0]`/`[1]` reads that used to warn.
			xfacets_true(
				empty( $facet->selected_values ) && empty( $facet->selected_values_excluded ),
				sprintf( 'The %s shape would still reach the range builder.', $label )
			);
		}
	},


	'range aggregation bounds preserve decimal values on both result shapes' => function () {
		$facet = xfacets_d25_range_facet( array() );
		$buckets = array( 'buckets' => array(
			array( 'key' => 19.99, 'doc_count' => 1 ),
			array( 'key' => 9.5, 'doc_count' => 1 ),
			array( 'key' => 20, 'doc_count' => 1 ),
		) );
		foreach ( array(
			array( 'price' => array( 'price' => $buckets ) ),
			array( 'not_filtered' => array( 'price' => $buckets ) ),
		) as $aggregations ) {
			$facet->set_facet_items( (object) array( 'aggregations' => $aggregations ) );
			xfacets_same( array( 9.5, 20 ), $facet->values, 'Decimal lower bound was truncated by a term-map key.' );
		}
		$facet->set_facet_items( (object) array( 'aggregations' => array( 'price' => array( 'price' => array( 'buckets' => array(
			array( 'key' => '10', 'doc_count' => 1 ),
			array( 'key' => '90', 'doc_count' => 1 ),
		) ) ) ) ) );
		xfacets_same( array( 10, 90 ), $facet->values, 'Integer-string bucket bounds must retain numeric output.' );
		$facet->set_facet_items( (object) array( 'aggregations' => array() ) );
		xfacets_same( array( 0, 0 ), $facet->values, 'An empty result must clear earlier bounds.' );
	},

	'valid two-bound ranges keep working' => function () {
		$builder = new XFacets_Range_Facet_Builder();
		$flat = xfacets_d25_range_facet( array( 'f_price' => '10,100' ) );
		xfacets_same( array( '10', '100' ), $flat->selected_values, 'A valid flat range stopped selecting.' );
		$clause = $builder->build_es_filter( $flat );
		xfacets_same( '10', $clause['range']['meta.price.double']['gte'], 'The lower bound changed.' );
		xfacets_same( '100', $clause['range']['meta.price.double']['lte'], 'The upper bound changed.' );

		$decimals = xfacets_d25_range_facet( array( 'f_price' => '19.99,24.50' ) );
		xfacets_same( array( '19.99', '24.50' ), $decimals->selected_values, 'Decimal bounds stopped selecting.' );

		// A reversed pair stays as written: it matches nothing, which is not a widened query.
		$reversed = xfacets_d25_range_facet( array( 'f_price' => '100,10' ) );
		xfacets_same( array( '100', '10' ), $reversed->selected_values, 'Reversed bounds changed meaning.' );
	},

);

xfacets_run( $tests, 'D25 exclusions and range inputs' );

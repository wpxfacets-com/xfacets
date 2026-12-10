<?php
/**
 * Focused regression tests for the stock facet query builder.
 *
 * The bug this guards: `WOOCOMMERCE + STOCK` had no builder, `XFacets_Facet_Builder_Registry`
 * resolved it to `null`, and every call site in `XFacets_Product_Query_Builder` skips a null
 * builder with `continue`. A stock facet produced no aggregation and no filter clause, hid
 * itself for having no values, and told the visitor the shop had nothing in stock.
 *
 * Run with: php tests/test-stock-facet-builder.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	function __( $text, $domain = null ) {
		return $text;
	}
}

namespace XFacets\Models\Facets {

	/**
	 * Minimal stand-in for the real facet model, which extends `WC_Data` and needs WordPress.
	 * The builders only ever read these four accessors plus the selection arrays.
	 */
	class XFacets_Facet {

		public $values                   = array();
		public $selected_values          = array();
		public $selected_values_excluded = array();

		private $props;

		public function __construct( array $props = array() ) {
			$this->props = $props;
		}

		public function get_source() {
			return $this->props['source'] ?? '';
		}

		public function get_source_value() {
			return $this->props['source_value'] ?? '';
		}

		public function get_type() {
			return $this->props['type'] ?? '';
		}

		public function get_slug() {
			return $this->props['slug'] ?? '';
		}

		public function get_context_source_facet() {
			return (int) ( $this->props['context_source_facet'] ?? 0 );
		}
	}
}

namespace XFacets\Tests {

	use RuntimeException;
	use XFacets\Enums\XFacets_Enum_Facet_Source;
	use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
	use XFacets\Enums\XFacets_Enum_Facet_Type;
	use XFacets\Indexables\Builders\XFacets_Facet_Builder_Registry;
	use XFacets\Indexables\Builders\XFacets_On_Sale_Facet_Builder;
	use XFacets\Indexables\Builders\XFacets_Stock_Facet_Builder;
	use XFacets\Models\Facets\XFacets_Facet;

	$root = dirname( __DIR__ );

	require_once $root . '/includes/enums/class-xfacets-abstract-splenum.php';
	require_once $root . '/includes/enums/class-xfacets-enum-facet-source.php';
	require_once $root . '/includes/enums/class-xfacets-enum-facet-source-value.php';
	require_once $root . '/includes/enums/class-xfacets-enum-facet-type.php';
	require_once $root . '/includes/enums/class-xfacets-enum-facet-display-type.php';

	require_once $root . '/includes/indexables/builders/class-xfacets-facet-query-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-facet-wp-exclusion-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-abstract-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-search-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-rating-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-on-sale-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-stock-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-favorites-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-product-specification-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-taxonomy-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-contextual-taxonomy-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-range-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-meta-refinement-facet-builder.php';
	require_once $root . '/includes/indexables/builders/class-xfacets-facet-builder-registry.php';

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

	function stock_facet(): XFacets_Facet {
		return new XFacets_Facet(
			array(
				'slug'         => 'in-stock',
				'type'         => XFacets_Enum_Facet_Type::REFINEMENT_LIST,
				'source'       => XFacets_Enum_Facet_Source::WOOCOMMERCE,
				'source_value' => XFacets_Enum_Facet_Source_Value::STOCK,
			)
		);
	}

	$builder = new XFacets_Stock_Facet_Builder();
	$facet   = stock_facet();

	assert_true( $builder->supports( $facet ), 'The stock builder must claim WooCommerce + stock facets.' );

	assert_true(
		! $builder->supports(
			new XFacets_Facet(
				array(
					'source'       => XFacets_Enum_Facet_Source::WOOCOMMERCE,
					'source_value' => XFacets_Enum_Facet_Source_Value::ON_SALE,
				)
			)
		),
		'The stock builder must not claim other WooCommerce source values.'
	);

	// The default `get_es_agg_field()` would compose `meta.stock.raw` from the source — a field
	// the mapping does not define. The override is the point of this builder.
	assert_same(
		'stock.in_stock',
		$builder->get_es_agg_field( $facet ),
		'Stock must aggregate on the indexed root-level boolean.'
	);

	assert_same(
		array( 'term' => array( 'stock.in_stock' => true ) ),
		$builder->build_es_filter( $facet ),
		'Selecting the toggle must filter to buyable products.'
	);

	// The toggle carries one option, so the clause never depends on which values are selected —
	// the caller places the identical clause in `must_not` for an exclusion.
	$facet->selected_values          = array( 'yes' );
	$facet->selected_values_excluded = array( 'yes' );
	assert_same(
		array( 'term' => array( 'stock.in_stock' => true ) ),
		$builder->build_es_filter_excluded( $facet ),
		'The excluded clause must mirror the include clause.'
	);
	assert_same(
		array( 'yes' ),
		$facet->selected_values,
		'Building the excluded clause must restore the facet selection it swapped out.'
	);

	// The regression itself: resolution, and resolution order against the generic builders.
	$resolved = XFacets_Facet_Builder_Registry::resolve( stock_facet() );
	assert_true( $resolved instanceof XFacets_Stock_Facet_Builder, 'The registry must resolve a stock facet to the stock builder, not null.' );

	$on_sale = XFacets_Facet_Builder_Registry::resolve(
		new XFacets_Facet(
			array(
				'type'         => XFacets_Enum_Facet_Type::REFINEMENT_LIST,
				'source'       => XFacets_Enum_Facet_Source::WOOCOMMERCE,
				'source_value' => XFacets_Enum_Facet_Source_Value::ON_SALE,
			)
		)
	);
	assert_true( $on_sale instanceof XFacets_On_Sale_Facet_Builder, 'Inserting the stock builder must not shadow the on-sale builder.' );

	echo "Stock facet builder tests passed.\n";
}

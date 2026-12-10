<?php
/**
 * Storefront configured order must not inherit the subset used for category ranking.
 */

declare( strict_types=1 );

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class XFacets_Facet_Scope {

	public static function for_current_request(): array {
		if ( $GLOBALS['xf_order_scope'] instanceof Throwable ) {
			throw $GLOBALS['xf_order_scope'];
		}
		return $GLOBALS['xf_order_scope'];
	}
}

final class XFacets_Facet_Order_Store {

	public function get( int $category_id, int $form_id ): ?array {
		$GLOBALS['xf_order_reads'][] = array( $category_id, $form_id );
		return $GLOBALS['xf_order_manual'];
	}
}

require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-revision.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-suggester.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-resolver.php';
require_once __DIR__ . '/lib/assertions.php';

/** Small form adapter exercising the real form-row normalization and render resolver. */
function xf_order_form( array $rows, array|Throwable $scope, ?array $manual = null ): object {
	$GLOBALS['xf_order_scope']  = $scope;
	$GLOBALS['xf_order_manual'] = $manual;
	$GLOBALS['xf_order_reads']  = array();
	$facets = array_map(
		static function ( array $row ): object {
			return new class( $row ) {
				public function __construct( private array $row ) {}
				public function get_id() { return $this->row['id']; }
				public function get_type() { return $this->row['type']; }
				public function get_display_type() { return 'checkbox'; }
				public function get_source() { return $this->row['source']; }
				public function get_source_value() { return $this->row['source_value']; }
				public function get_show_when() { return $this->row['show_when']; }
				public function get_context_source_facet() { return (int) ( $this->row['context_source_facet'] ?? 0 ); }
				public function get_order() { return (string) $this->row['order']; }
			};
		},
		$rows
	);
	return new class( $facets ) {
		public function __construct( private array $facets ) {}
		public function get_id(): int { return 84; }
		public function get_facets(): array { return $this->facets; }
	};
}

function xf_order_row( int $id, int $order, string $show_when = 'always', string $source_value = 'product_brand' ): array {
	return array(
		'id'           => $id,
		'order'        => $order,
		'show_when'    => $show_when,
		'source'       => 'taxonomy',
		'source_value' => $source_value,
		'type'         => 'refinement_list',
	);
}

$tests = array();

$tests['visible_category_keeps_its_saved_position_before_other_filters'] = static function (): void {
	$rows = array( xf_order_row( 3, 2 ), xf_order_row( 1, 0, 'always', 'product_cat' ), xf_order_row( 2, 1 ) );
	$form = xf_order_form( $rows, array( 'unscoped' => 'category_facet_visible' ) );
	xfacets_same( array( 'source' => 'configured', 'order' => array( 1, 2, 3 ) ), XFacets_Facet_Order_Resolver::for_render( $form ), 'The visible category belongs first, as saved in the editor.' );
	xfacets_same( array(), $GLOBALS['xf_order_reads'], 'An unscoped request must not read a category override.' );
};

$tests['search_only_category_keeps_its_saved_position_in_search_results'] = static function (): void {
	$form = xf_order_form( array( xf_order_row( 181, 0, 'search_only', 'product_cat' ), xf_order_row( 168, 1 ) ), array( 'unscoped' => 'search_mode' ) );
	xfacets_same( array( 181, 168 ), XFacets_Facet_Order_Resolver::for_render( $form )['order'], 'Search-only categories must not move below the other filters.' );
};

$tests['search_only_noncategory_keeps_its_saved_middle_position'] = static function (): void {
	$form = xf_order_form( array( xf_order_row( 1, 0 ), xf_order_row( 2, 1, 'search_only' ), xf_order_row( 3, 2 ) ), array( 'unscoped' => 'search_mode' ) );
	xfacets_same( array( 1, 2, 3 ), XFacets_Facet_Order_Resolver::for_render( $form )['order'], 'The fix also covers conditional filters that are not categories.' );
};

$tests['hidden_pin_and_visible_category_keep_configured_order_when_scope_is_ambiguous'] = static function (): void {
	$form = xf_order_form( array( xf_order_row( 1, 0, 'hidden', 'product_cat' ), xf_order_row( 2, 1, 'always', 'product_cat' ), xf_order_row( 3, 2 ) ), array( 'unscoped' => 'ambiguous_category_facet' ) );
	xfacets_same( array( 1, 2, 3 ), XFacets_Facet_Order_Resolver::for_render( $form )['order'], 'A hidden pin must not push the visible category to the end.' );
};

$tests['missing_and_restored_overrides_use_the_complete_configured_order'] = static function (): void {
	$rows  = array( xf_order_row( 1, 0, 'search_only', 'product_cat' ), xf_order_row( 2, 1, 'search_only' ), xf_order_row( 3, 2 ) );
	$scope = array( 'scope' => array( 'form_id' => 84, 'category_id' => 21 ) );
	foreach ( array( null, array( 'mode' => 'configured' ) ) as $manual ) {
		$form = xf_order_form( $rows, $scope, $manual );
		xfacets_same( array( 'source' => 'configured', 'order' => array( 1, 2, 3 ) ), XFacets_Facet_Order_Resolver::for_render( $form ), 'No effective manual override means the complete configured order.' );
	}
};

$tests['scope_failure_and_other_form_scope_fall_back_to_saved_order'] = static function (): void {
	$rows = array( xf_order_row( 1, 0, 'always', 'product_cat' ), xf_order_row( 2, 1 ) );
	foreach ( array( new RuntimeException( 'Synthetic scope failure.' ), array( 'scope' => array( 'form_id' => 85, 'category_id' => 21 ) ) ) as $scope ) {
		$form = xf_order_form( $rows, $scope, array( 'mode' => 'manual', 'order' => array( 2 ), 'pins' => array() ) );
		xfacets_same( array( 1, 2 ), XFacets_Facet_Order_Resolver::for_render( $form )['order'], 'Fallback must preserve the visible category position.' );
	}
};

$tests['equal_positions_use_facet_id_as_tie_break'] = static function (): void {
	$form = xf_order_form( array( xf_order_row( 3, 1 ), xf_order_row( 2, 0 ), xf_order_row( 1, 0, 'always', 'product_cat' ) ), array( 'unscoped' => 'category_facet_visible' ) );
	xfacets_same( array( 1, 2, 3 ), XFacets_Facet_Order_Resolver::for_render( $form )['order'], 'The saved-order ID tie-break applies to category facets too.' );
};

$tests['manual_order_and_ranking_eligibility_are_unchanged'] = static function (): void {
	$rows   = array( xf_order_row( 1, 0, 'hidden', 'product_cat' ), xf_order_row( 2, 1 ), xf_order_row( 3, 2 ), xf_order_row( 4, 3, 'search_only' ) );
	$manual = array( 'mode' => 'manual', 'order' => array( 3, 2 ), 'pins' => array( 3 => 1 ) );
	$form   = xf_order_form( $rows, array( 'scope' => array( 'form_id' => 84, 'category_id' => 21 ) ), $manual );
	xfacets_same( array( 'source' => 'manual', 'order' => array( 3, 2, 1, 4 ) ), XFacets_Facet_Order_Resolver::for_render( $form ), 'Manual orders and pins still precede non-rendered page-context filters.' );
	xfacets_same( array( 2, 3 ), XFacets_Facet_Order_Suggester::configured_ids( $rows ), 'Category ranking eligibility must not change with storefront ordering.' );
	xfacets_same( $manual, $GLOBALS['xf_order_manual'], 'Rendering must not modify the stored override.' );
};

xfacets_run( $tests, 'facet render order' );

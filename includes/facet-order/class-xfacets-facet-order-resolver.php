<?php
/**
 * Effective facet order of one rendered filter form.
 *
 * @package XFacets/FacetOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Port of the XFT-140 `reconcile` and `effectiveOrder` reference model (fixtures O01–O09,
 * K01–K09), plus the render-time wiring.
 *
 * The order depends only on the category scope and the stored entry for that (term, form): never
 * on plan, collection, consent or visitor role, so a manual order applies on Free, with
 * collection disabled and for managers. Precedence:
 * 1. no scope → configured;
 * 2. `configured` marker (restore) → configured;
 * 3. `manual` → the stored order, reconciled;
 * 4. automation on, collection on, and a fresh snapshot of the current revision → the snapshot;
 * 5. otherwise → configured.
 *
 * Automation (step 4) belongs to XFT-145: until then the render path passes it as off and reads
 * no snapshot, so step 4 is reachable only through the pure function and its fixtures.
 */
final class XFacets_Facet_Order_Resolver {

	/** A snapshot computed for a day older than today minus this many days is stale. */
	const SNAPSHOT_MAX_AGE_DAYS = 2;

	/**
	 * Reconcile a stored order with the current form: drop deleted or no longer rendered facets,
	 * append new ones in configured order, then re-apply the pins.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @param int[]                            $stored
	 * @param array<int|string, int|string>    $pins
	 * @return int[] Rendered facet IDs.
	 */
	public static function reconcile( array $rows, array $stored, array $pins ): array {
		$ids      = XFacets_Facet_Order_Suggester::configured_ids( $rows );
		$kept     = array_values( array_intersect( array_map( 'intval', $stored ), $ids ) );
		$appended = array_values( array_diff( $ids, $kept ) );
		$fixed    = XFacets_Facet_Order_Suggester::explicit_pins( $ids, $pins );
		$flow     = array_values( array_diff( array_merge( $kept, $appended ), array_column( $fixed, 0 ) ) );

		return XFacets_Facet_Order_Suggester::place( count( $ids ), $fixed, $flow );
	}

	/**
	 * Pure precedence over normalized inputs.
	 *
	 * @param array<int, array<string, mixed>> $rows   Form facet rows.
	 * @param bool                             $scoped Whether the request has this form's category scope.
	 * @param array|null                       $manual Valid stored entry for the scope.
	 * @param array|null                       $auto   Automatic snapshot `{revision, computed_for_day, order, pins}`.
	 * @return array{source: string, order: int[]} Rendered facet IDs.
	 */
	public static function effective( array $rows, bool $scoped, ?array $manual, ?array $auto, bool $automation_enabled, bool $collection_enabled, string $today ): array {
		$configured = array(
			'source' => 'configured',
			'order'  => XFacets_Facet_Order_Suggester::configured_ids( $rows ),
		);
		if ( ! $scoped ) {
			return $configured;
		}
		if ( null !== $manual && 'configured' === $manual['mode'] ) {
			return $configured;
		}
		if ( null !== $manual && 'manual' === $manual['mode'] ) {
			return array(
				'source' => 'manual',
				'order'  => self::reconcile( $rows, $manual['order'], $manual['pins'] ),
			);
		}
		if ( $automation_enabled && $collection_enabled && null !== $auto
			&& XFacets_Facet_Usage_Revision::revision( $rows ) === ( $auto['revision'] ?? null )
			&& is_string( $auto['computed_for_day'] ?? null )
			&& $auto['computed_for_day'] >= gmdate( 'Y-m-d', strtotime( $today . ' -' . self::SNAPSHOT_MAX_AGE_DAYS . ' days UTC' ) )
		) {
			return array(
				'source' => 'automatic',
				'order'  => self::reconcile( $rows, (array) ( $auto['order'] ?? array() ), (array) ( $auto['pins'] ?? array() ) ),
			);
		}

		return $configured;
	}

	/**
	 * Every facet of the form: the effective rendered order, then the facets that are not
	 * rendered on a category page (hidden, `search_only`, the category facet) in configured order.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @param int[]                            $rendered_order
	 * @return int[]
	 */
	public static function full_order( array $rows, array $rendered_order ): array {
		$all = array_map(
			static function ( array $row ): int {
				return (int) $row['id'];
			},
			XFacets_Facet_Order_Suggester::configured( $rows )
		);

		return array_merge( $rendered_order, array_values( array_diff( $all, $rendered_order ) ) );
	}

	/**
	 * Order for rendering one form on the current page request, computed once per render.
	 *
	 * Refinement requests never reorder: the browser keeps this order for the page's lifetime.
	 * Any failure, an unscoped request or a page scoped to another form renders configured order.
	 * Configured rendering includes every facet in its saved position. The ranking subset omits
	 * categories and search-only facets, which can still be visible on an unscoped search page.
	 *
	 * @param object $form An `XFacets_Filter_Form`.
	 * @return array{source: string, order: int[]} Every facet ID of the form.
	 */
	public static function for_render( $form ): array {
		$rows = XFacets_Facet_Usage_Revision::rows_from_form( $form );
		try {
			$scope  = XFacets_Facet_Scope::for_current_request();
			$scoped = isset( $scope['scope'] ) && (int) $scope['scope']['form_id'] === (int) $form->get_id();
			$manual = $scoped ? ( new XFacets_Facet_Order_Store() )->get( (int) $scope['scope']['category_id'], (int) $form->get_id() ) : null;
			// XFT-145 adds automation; until then no snapshot is read.
			$effective = self::effective( $rows, $scoped, $manual, null, false, false, gmdate( 'Y-m-d' ) );
		} catch ( Throwable $error ) {
			$effective = self::effective( $rows, false, null, null, false, false, gmdate( 'Y-m-d' ) );
		}

		if ( 'configured' === $effective['source'] ) {
			return array(
				'source' => 'configured',
				'order'  => array_map(
					static function ( array $row ): int {
						return (int) $row['id'];
					},
					XFacets_Facet_Order_Suggester::configured( $rows )
				),
			);
		}

		return array(
			'source' => $effective['source'],
			'order'  => self::full_order( $rows, $effective['order'] ),
		);
	}
}

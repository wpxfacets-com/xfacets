<?php
/**
 * Transport-neutral read of one Popular Facets report.
 *
 * @package XFacets/FacetUsage
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Popular Facets report of one language, category (or "No cat") and period, read from this
 * site's own tables. Shared by the admin endpoints (`XFacets_Admin_Facet_Usage`, admin requests
 * only) and the site MCP tools (REST requests), so it holds no superglobals, sends no response
 * and registers no hook. Input arrives already validated by its caller.
 */
final class XFacets_Facet_Usage_Report_Reader {

	/**
	 * Report of a validated selection over the site's default form unless `$form_id` names another.
	 *
	 * @return array|WP_Error See `build()`; `{state: disabled}` while nothing may be read.
	 */
	public static function read( string $language, int $category_id, int $range, ?int $form_id = null ) {
		$gate = self::gate();
		if ( null !== $gate ) {
			return $gate;
		}

		return self::build(
			array(
				'range'       => $range,
				'lang'        => $language,
				'form_id'     => null === $form_id ? (int) xfacets_get_default_filter_form_id() : $form_id,
				'category_id' => $category_id,
			)
		);
	}

	/**
	 * Read the local aggregates of a validated selection and prepare the merchant view.
	 *
	 * @param array $selection `range`, `lang`, `form_id`, `category_id`, in this order.
	 * @return array|WP_Error `{state, context}` for form_missing/no_facets, otherwise `{state:
	 *                        ready, context, report, order}`. A failed database read is an error,
	 *                        never an empty report.
	 */
	public static function build( array $selection ) {
		$form    = xfacets_get_filter_form( $selection['form_id'] );
		$context = array_merge( $selection, self::labels( $selection['form_id'], $selection['category_id'] ) );
		// Only the site's Filters (the default form) is reported (XFT-146). Usage stored for
		// another form is kept, not read.
		if ( ! $form->get_id() || (int) xfacets_get_default_filter_form_id() !== $selection['form_id'] ) {
			return array(
				'state'   => 'form_missing',
				'context' => $context,
			);
		}

		$rows      = XFacets_Facet_Order_Manager::form_rows( $form );
		$available = XFacets_Facet_Usage_Revision::available_facet_ids( $rows );
		if ( array() === $available ) {
			return array(
				'state'   => 'no_facets',
				'context' => $context,
			);
		}

		$response = ( new XFacets_Facet_Usage_Store() )->facets( $selection['range'], $selection['lang'], $selection['form_id'], $selection['category_id'], $available, time() );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// The report shows and suggests from the scope's effective order and pins (XFT-144), and
		// counts positions over the facets shoppers see in this category.
		$no_category = XFacets_Facet_Scope::NO_CATEGORY === $selection['category_id'];
		$order       = $no_category
			// "No cat" has no order of its own: its report is read against, and may be applied
			// to, the shared default order of the form. No category entry or pin is read.
			? array(
				'mode'       => 'none',
				'version'    => 0,
				'updated_at' => '',
				'source'     => 'configured',
				'order'      => XFacets_Facet_Order_Suggester::configured_ids( $rows ),
				'pins'       => array(),
			)
			: ( new XFacets_Facet_Order_Manager() )->state( $rows, $selection );
		$editable = ! $no_category && ! is_wp_error( XFacets_Facet_Order_Manager::scope_rows( $selection ) );
		// Every rendered facet counts for "No cat": no single category decides which have values.
		$visibility   = $no_category ? array() : ( $editable ? XFacets_Facet_Order_Visibility::hidden( $selection, $rows ) : new WP_Error( 'xfacets_facet_order_visibility_unknown' ) );
		$hidden_known = ! is_wp_error( $visibility );
		$hidden       = $hidden_known ? $visibility : array();

		// The same suggestion rules for a category and for "No cat": enough eligible sessions,
		// fresh and consistent data.
		$report = XFacets_Facet_Usage_Report::prepare( $rows, $response, $order['pins'], $order['order'], $hidden ) + array( 'coverage' => self::coverage( $response ) );
		$order += array(
			'editable'     => $editable,
			'hidden'       => $hidden,
			'hidden_known' => $hidden_known,
			'no_category'  => $no_category,
		);
		if ( $no_category ) {
			// What "Apply to default order" must name: the form state this report was made from.
			// Usage without a fixed category is measured for the default form only.
			$order['default_version']    = XFacets_Facet_Order_Manager::default_version( $rows );
			$order['default_applicable'] = (int) xfacets_get_default_filter_form_id() === $selection['form_id'];
		}

		return array(
			'state'   => 'ready',
			'context' => $context,
			'report'  => $report,
			'order'   => $order,
		);
	}

	/** `{state: disabled}` while there is nothing to report from, otherwise null. */
	public static function gate(): ?array {
		// The same rule as `readable` of the admin bootstrap state: stored data may be reported
		// once collection was enabled, also after it was turned off again.
		$saved = ( new XFacets_Facet_Usage_State() )->get();

		return XFacets_Facet_Usage_Store::ready() && '' !== $saved['enabled_at_gmt'] ? null : array( 'state' => 'disabled' );
	}

	/** How much of the window the counts stand on; today is always still counting. */
	public static function coverage( array $response ): array {
		return array(
			'complete_days'     => (int) $response['complete_days'],
			'partial_days'      => (int) $response['partial_days'],
			'provisional_today' => (bool) $response['provisional_today'],
			'missing_days'      => (int) $response['missing_days'],
		);
	}

	/** Display labels; empty when the form or term no longer exists. */
	public static function labels( int $form_id, int $category_id ): array {
		$form = xfacets_get_filter_form( $form_id );
		$name = $form->get_id() ? wp_specialchars_decode( (string) $form->get_name(), ENT_QUOTES ) : '';
		if ( XFacets_Facet_Scope::NO_CATEGORY === $category_id ) {
			// Not a deleted category: pages of this language and form without a fixed category.
			return array(
				'form'        => $name,
				'category'    => __( 'No cat', 'xfacets' ),
				'no_category' => true,
			);
		}
		$term = get_term( $category_id, 'product_cat' );

		return array(
			'form'        => $name,
			'category'    => $term instanceof WP_Term ? wp_specialchars_decode( (string) $term->name, ENT_QUOTES ) : '',
			'no_category' => false,
		);
	}
}

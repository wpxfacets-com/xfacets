<?php
/**
 * Which facets of a form a category page actually shows.
 *
 * @package XFacets/FacetOrder
 */

use XFacets\Datastores\XFacets_Products_Datastore;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;

defined( 'ABSPATH' ) || exit;

/**
 * The storefront does not render a facet that has no values on the page: a jackets filter such
 * as "Filling" simply is not there on a trousers category. The order editor and the suggestion
 * preview need the same knowledge, or their positions would count facets no shopper sees.
 *
 * This asks the storefront's own product query, for the category alone and in the category's
 * language, which facets come back with values, and applies the rule the storefront applies
 * (`facet_has_options` in `search-store.js`). It always runs on the WordPress engine: that works
 * on every plan, needs no managed service from an admin screen, and records no search analytics.
 * Nothing is stored; the answer is computed when an administrator opens or changes a scope.
 */
final class XFacets_Facet_Order_Visibility {

	/** @var array<string, int[]|WP_Error> Request-local results by scope. */
	private static $cache = array();

	/**
	 * Rendered facets of the scope that have no values there, so shoppers do not see them.
	 *
	 * @param array                            $context `lang`, `form_id`, `category_id`.
	 * @param array<int, array<string, mixed>> $rows    Current form facet rows.
	 * @return int[]|WP_Error Facet IDs in configured order; an error when it cannot be told.
	 */
	public static function hidden( array $context, array $rows ) {
		$key = $context['lang'] . '|' . (int) $context['form_id'] . '|' . (int) $context['category_id'];
		if ( ! array_key_exists( $key, self::$cache ) ) {
			try {
				self::$cache[ $key ] = self::probe( $context, $rows );
			} catch ( Throwable $error ) {
				self::$cache[ $key ] = self::unknown();
			}
		}

		return self::$cache[ $key ];
	}

	/** The same as `hidden()`, with "cannot be told" as "none": nothing is claimed to be hidden. */
	public static function hidden_ids( array $context, array $rows ): array {
		$hidden = self::hidden( $context, $rows );

		return is_wp_error( $hidden ) ? array() : $hidden;
	}

	/**
	 * The storefront's rule for one facet's UI payload: a Search facet is always usable, a range
	 * needs a non-zero [ min, max ], and any other facet needs at least one value.
	 *
	 * @param mixed $values The facet's `values` after the query.
	 */
	public static function has_options( string $type, $values ): bool {
		if ( 'search' === $type ) {
			return true;
		}
		$values = is_array( $values ) ? array_values( $values ) : array();
		if ( 'range' === $type ) {
			return 2 <= count( $values ) && ! ( 0 == $values[0] && 0 == $values[1] ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- as the storefront compares: numeric strings count.
		}

		return array() !== $values;
	}

	/** Forget the request-local results (after a change that could alter them, and in tests). */
	public static function reset(): void {
		self::$cache = array();
	}

	/** @return int[]|WP_Error */
	private static function probe( array $context, array $rows ) {
		$term = get_term( (int) $context['category_id'], 'product_cat' );
		$form = xfacets_get_filter_form( (int) $context['form_id'] );
		if ( ! $term instanceof WP_Term || ! $form->get_id() ) {
			return self::unknown();
		}
		$rendered = XFacets_Facet_Order_Suggester::configured_ids( $rows );
		$types    = array_column( $rows, 'type', 'id' );

		// Copies: the query fills in selections and values, and the form's own facets stay as read.
		$facets   = array();
		$category = null;
		foreach ( $form->get_facets() as $facet ) {
			$copy = clone $facet;
			// Only the pin takes the term: a contextual facet linked to it shows its children.
			$row = array(
				'source'               => $copy->get_source(),
				'source_value'         => $copy->get_source_value(),
				'context_source_facet' => $copy->get_context_source_facet(),
			);
			if ( null === $category && XFacets_Facet_Scope::is_scope_category_row( $row ) ) {
				$copy->selected_values = array( $term->slug );
				$category              = $copy;
			}
			$facets[ $copy->get_slug() ] = $copy;
		}
		if ( null === $category ) {
			return self::unknown();
		}

		$request                      = new XFacets_Cache_Server_Req();
		$request->force_wp            = true;
		$request->offset              = 0;
		$request->limit               = 1;
		$request->sort                = '';
		$request->search              = null;
		$request->analytics_candidate = null;
		$request->facets              = $facets;

		// The category's language, whatever language the administrator is working in.
		$language = static function () use ( $context ): string {
			return (string) $context['lang'];
		};
		add_filter( 'xfacets_current_catalog_language', $language, PHP_INT_MAX );
		try {
			$result = ( new XFacets_Products_Datastore() )->get_products( $request );
			if ( ! is_object( $result ) || is_wp_error( $result ) ) {
				return self::unknown();
			}
			$hidden = array();
			foreach ( $facets as $facet ) {
				$id = (int) $facet->get_id();
				if ( ! in_array( $id, $rendered, true ) ) {
					continue;
				}
				$facet->set_facet_items( $result );
				if ( ! self::has_options( (string) ( $types[ $id ] ?? '' ), $facet->values ) ) {
					$hidden[] = $id;
				}
			}
		} finally {
			remove_filter( 'xfacets_current_catalog_language', $language, PHP_INT_MAX );
		}

		return array_values( array_intersect( $rendered, $hidden ) );
	}

	private static function unknown(): WP_Error {
		return new WP_Error( 'xfacets_facet_order_visibility_unknown', __( 'The facets shown in this category could not be determined.', 'xfacets' ) );
	}
}

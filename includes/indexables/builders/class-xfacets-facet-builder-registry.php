<?php
/**
 * Facet query builder registry.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the ordered list of facet query builders.
 * More-specific builders (WC source values) must be registered before generic ones.
 *
 * @since 1.0.0
 */
class XFacets_Facet_Builder_Registry {

	private static ?array $builders = null;

	/**
	 * Lazily build the ordered, built-in list of facet query builders. Order matters: the
	 * first builder whose `supports()` returns true wins, so more-specific builders (e.g.
	 * WooCommerce-source ones) must come before generic ones (e.g. taxonomy).
	 *
	 * @return XFacets_Facet_Query_Builder[]
	 */
	private static function builders(): array {
		if ( self::$builders === null ) {
			self::$builders = array(
				new XFacets_Search_Facet_Builder(),
				new XFacets_Rating_Facet_Builder(),
				new XFacets_On_Sale_Facet_Builder(),
				new XFacets_Stock_Facet_Builder(),
				new XFacets_Favorites_Facet_Builder(),
				new XFacets_Product_Specification_Facet_Builder(),
				// Before the generic taxonomy builder: a linked facet is a taxonomy facet too.
				new XFacets_Contextual_Taxonomy_Facet_Builder(),
				new XFacets_Taxonomy_Facet_Builder(),
				new XFacets_Range_Facet_Builder(),
				new XFacets_Meta_Refinement_Facet_Builder(),
			);
		}
		return self::$builders;
	}

	/**
	 * Find the first registered builder that supports the given facet.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return XFacets_Facet_Query_Builder|null
	 */
	public static function resolve( XFacets_Facet $facet ): ?XFacets_Facet_Query_Builder {
		foreach ( self::builders() as $builder ) {
			if ( $builder->supports( $facet ) ) {
				return $builder;
			}
		}
		return null;
	}

	/**
	 * Register a custom builder. Pass $prepend = true to give it priority.
	 *
	 * @param XFacets_Facet_Query_Builder $builder
	 * @param bool                        $prepend Register before the built-in builders instead of after.
	 *
	 * @return void
	 */
	public static function register( XFacets_Facet_Query_Builder $builder, bool $prepend = false ): void {
		self::builders(); // ensure initialized
		if ( $prepend ) {
			array_unshift( self::$builders, $builder );
		} else {
			self::$builders[] = $builder;
		}
	}
}

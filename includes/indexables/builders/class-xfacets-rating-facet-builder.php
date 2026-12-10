<?php
/**
 * Rating facet query builder.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * `WOOCOMMERCE` source + `RATING` source value. Ratings are stored as `product_visibility`
 * terms with slugs `rated-1` .. `rated-5` (WooCommerce's own convention), so filtering/
 * aggregating is just a taxonomy lookup on that term slug pattern.
 *
 * @since 1.0.0
 */
class XFacets_Rating_Facet_Builder extends XFacets_Abstract_Facet_Builder {

	public function supports( XFacets_Facet $facet ): bool {
		return $facet->get_source() === XFacets_Enum_Facet_Source::WOOCOMMERCE
			&& $facet->get_source_value() === XFacets_Enum_Facet_Source_Value::RATING;
	}

	public function build_es_filter( XFacets_Facet $facet ): array {
		return $this->terms_filter(
			'post_tax.product_visibility.slug',
			$this->to_rated_slugs( $facet->selected_values )
		);
	}

	public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		global $wpdb;
		$q      = new XFacets_WP_Facet_Query();
		$values = $this->to_rated_slugs( $facet->selected_values );

		$slug = $facet->get_slug();
		$a    = $this->wp_taxonomy_aliases( $slug );

		if ( empty( $values ) ) {
			return $q;
		}

		$placeholders                = $this->sql_placeholders( $values );
		$q->from[ 'terms_' . $slug ] = $this->wp_taxonomy_join( $slug );
		$q->where_tax[ $slug ]       = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table aliases from wp_taxonomy_aliases(); dynamic %s placeholders match $values.
			"{$a['tt']}.taxonomy = %s AND BINARY {$a['terms']}.slug IN ( $placeholders )",
			array_merge( array( 'product_visibility' ), $values )
		);
		return $q;
	}

	public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array {
		return array_values(
			array_filter(
				$this->wp_taxonomy_buckets( 'product_visibility', $post_ids ),
				fn( $bucket ) => str_starts_with( $bucket['key'], 'rated-' )
			)
		);
	}

	/**
	 * Map raw rating values (e.g. `4`) to their `product_visibility` term slugs (`rated-4`).
	 *
	 * @param array $values
	 *
	 * @return array
	 */
	private function to_rated_slugs( array $values ): array {
		return array_map( fn( $v ) => 'rated-' . $v, array_values( array_filter( $values ) ) );
	}
}

<?php
/**
 * On-sale facet query builder.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * `WOOCOMMERCE` source + `ON_SALE` source value — WooCommerce's canonical current-sale
 * state, including scheduled sale windows and variable products with an on-sale variation.
 *
 * @since 1.0.0
 */
class XFacets_On_Sale_Facet_Builder extends XFacets_Abstract_Facet_Builder {

	public function supports( XFacets_Facet $facet ): bool {
		return $facet->get_source() === XFacets_Enum_Facet_Source::WOOCOMMERCE
			&& $facet->get_source_value() === XFacets_Enum_Facet_Source_Value::ON_SALE;
	}

	public function get_es_agg_field( XFacets_Facet $facet ): ?string {
		return 'on_sale';
	}

	public function build_es_filter( XFacets_Facet $facet ): array {
		return array( 'term' => array( 'on_sale' => true ) );
	}

	public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		global $wpdb;
		$q           = new XFacets_WP_Facet_Query();
		$slug        = $facet->get_slug();
		$product_ids = $this->get_on_sale_product_ids();

		if ( empty( $product_ids ) ) {
			$q->where[ $slug ] = ' AND 1 = 0';
			return $q;
		}

		$placeholders      = $this->sql_placeholders( $product_ids, '%d' );
		$q->where[ $slug ] = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders match $product_ids.
			" AND p.ID IN ({$placeholders})",
			$product_ids
		);
		return $q;
	}

	/**
	 * Build the fallback aggregation bucket for the boolean "Yes" option.
	 *
	 * @param XFacets_Facet $facet
	 * @param array         $post_ids Product IDs matched by all other filters.
	 *
	 * @return array
	 */
	public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array {
		$count = count( array_intersect( $post_ids, $this->get_on_sale_product_ids() ) );

		return $count ? array(
			array(
				'key'       => 1,
				'doc_count' => $count,
			),
		) : array();
	}

	/**
	 * Return unique root product IDs currently considered on sale by WooCommerce.
	 *
	 * `wc_get_product_ids_on_sale()` also returns variation IDs; these are folded into their
	 * parent product so the WP fallback matches the one-root-document Elasticsearch model.
	 *
	 * @return int[]
	 */
	private function get_on_sale_product_ids(): array {
		$root_ids = array();

		foreach ( (array) wc_get_product_ids_on_sale() as $product_id ) {
			$product_id = absint( $product_id );
			$parent_id  = wp_get_post_parent_id( $product_id );
			$root_id    = $parent_id ?: $product_id;

			if ( $root_id ) {
				$root_ids[ $root_id ] = $root_id;
			}
		}

		return array_values( $root_ids );
	}
}

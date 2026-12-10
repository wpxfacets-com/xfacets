<?php
/**
 * Stock facet query builder.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * `WOOCOMMERCE` source + `STOCK` source value — the "In stock only" toggle.
 *
 * Until this builder existed the registry resolved a stock facet to `null`, and all three call
 * sites in `XFacets_Product_Query_Builder` skip a null builder with `continue`. A stock facet
 * therefore produced no aggregation and no filter clause: it silently hid itself for having no
 * values, and a visitor reading an empty sidebar concluded the shop had nothing in stock. The
 * source was offered in the admin dropdown the whole time.
 *
 * Modelled on `XFacets_On_Sale_Facet_Builder`: one boolean state, rendered as a single "Yes"
 * option rather than a list (see `XFacets_Refinement_List_Facet::set_facet_items()`), so the
 * facet reads as a toggle. Selecting it means "only what I can buy right now". Nothing here
 * offers "out of stock" as a positive choice — that is what `must_not` is for, and no shop wants
 * it as a visible option.
 *
 * @since 1.0.0
 */
class XFacets_Stock_Facet_Builder extends XFacets_Abstract_Facet_Builder {

	/**
	 * The one `_stock_status` value `WC_Product::is_in_stock()` treats as not buyable.
	 */
	private const OUT_OF_STOCK = 'outofstock';

	/**
	 * Elasticsearch field holding the root product's aggregate stock state.
	 *
	 * `stock.in_stock`, not `stock.status`: WooCommerce computes `is_in_stock()` from the status
	 * *and* the backorder policy, so a backorderable product reads as buyable here and as
	 * `onbackorder` there. The toggle means "can I buy this now", which is the first of the two.
	 */
	private const ES_FIELD = 'stock.in_stock';

	public function supports( XFacets_Facet $facet ): bool {
		return $facet->get_source() === XFacets_Enum_Facet_Source::WOOCOMMERCE
			&& $facet->get_source_value() === XFacets_Enum_Facet_Source_Value::STOCK;
	}

	/**
	 * Aggregate on the boolean itself. Elasticsearch returns `0`/`1` buckets with
	 * `key_as_string` of `false`/`true`; the facet model reads either shape.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return string|null
	 */
	public function get_es_agg_field( XFacets_Facet $facet ): ?string {
		return self::ES_FIELD;
	}

	/**
	 * The selected values are not read: this facet has exactly one option, so its presence in
	 * the request is the whole signal — same contract as the on-sale builder.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return array
	 */
	public function build_es_filter( XFacets_Facet $facet ): array {
		return array( 'term' => array( self::ES_FIELD => true ) );
	}

	/**
	 * WP_Query fallback (free tier, no Elasticsearch).
	 *
	 * `_stock_status` is maintained on the parent product by WooCommerce — a variable product
	 * reads `instock` while any purchasable variation is — so a single meta lookup matches the
	 * one-root-document model Elasticsearch uses, without touching the variations table.
	 *
	 * In stock means what `is_in_stock()` indexes as `stock.in_stock`: any status other than
	 * `outofstock`, so `onbackorder` counts, and so does a product without the meta, which
	 * WooCommerce reads as `instock`. The `woocommerce_product_is_in_stock` filter is not applied.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return XFacets_WP_Facet_Query
	 */
	public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		global $wpdb;

		$q = new XFacets_WP_Facet_Query();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only; the value is prepared.
		$q->where[ $facet->get_slug() ] = $wpdb->prepare(
			" AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} xf_stock"
			. " WHERE xf_stock.post_id = p.ID AND xf_stock.meta_key = '_stock_status'"
			. ' AND xf_stock.meta_value = %s )',
			self::OUT_OF_STOCK
		);

		return $q;
	}

	/**
	 * Build the fallback aggregation bucket for the single "Yes" option.
	 *
	 * @param XFacets_Facet $facet
	 * @param array         $post_ids Product IDs matched by all other filters.
	 *
	 * @return array
	 */
	public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array {
		global $wpdb;

		$post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );

		if ( empty( $post_ids ) ) {
			return array();
		}

		$placeholders = $this->sql_placeholders( $post_ids, '%d' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic per-request stock facet count on filtered product IDs.
		$out_of_stock = (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic %d placeholders match $post_ids plus OUT_OF_STOCK.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic %d placeholders generated by sql_placeholders().
				"SELECT COUNT( DISTINCT post_id ) FROM {$wpdb->postmeta} WHERE meta_key = '_stock_status' AND meta_value = %s AND post_id IN ({$placeholders})",
				array_merge( array( self::OUT_OF_STOCK ), $post_ids )
			)
		);
		$count = count( array_unique( $post_ids ) ) - $out_of_stock;

		return $count ? array(
			array(
				'key'       => 1,
				'doc_count' => $count,
			),
		) : array();
	}
}

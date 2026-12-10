<?php
/**
 * Taxonomy / product attribute facet query builder.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * `TAXONOMY` and `PRODUCT_ATTRIBUTE` sources — the generic case of filtering/aggregating
 * on any WordPress taxonomy's terms (the taxonomy name is the facet's `source_value`).
 * This is a generic builder and is registered near the end of `XFacets_Facet_Builder_Registry`
 * so more specific builders (rating, favorites, …) get a chance to match first.
 *
 * @since 1.0.0
 */
class XFacets_Taxonomy_Facet_Builder extends XFacets_Abstract_Facet_Builder {

	public function supports( XFacets_Facet $facet ): bool {
		return in_array(
			$facet->get_source(),
			array(
				XFacets_Enum_Facet_Source::TAXONOMY,
				XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE,
			)
		);
	}

	public function build_es_filter( XFacets_Facet $facet ): array {
		// A descendant pin matches its expanded branches (see `XFacets_Facet_Context`) by term
		// taxonomy ID, like the fallback; nothing resolved matches nothing.
		if ( null !== $facet->query_tt_ids ) {
			return empty( $facet->query_tt_ids )
				? array( 'match_none' => new \stdClass() )
				: $this->tt_ids_filter( $facet, $facet->query_tt_ids );
		}
		return $this->terms_filter( 'post_tax.' . xfacets_map_facet_source_value_to_key( $facet ) . '.slug', $facet->selected_values );
	}

	/**
	 * A descendant pin excludes its expanded branches; any other facet excludes its values as
	 * the include filter would match them.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return array
	 */
	public function build_es_filter_excluded( XFacets_Facet $facet ): array {
		if ( null === $facet->query_tt_ids_excluded ) {
			return parent::build_es_filter_excluded( $facet );
		}
		if ( empty( $facet->query_tt_ids_excluded ) ) {
			return array();
		}
		return $this->tt_ids_filter( $facet, $facet->query_tt_ids_excluded );
	}

	/**
	 * Managed clause for resolved term taxonomy IDs: the indexed `term_taxonomy_id` of the
	 * product's assigned terms. Integers keep the body free of term slugs, so a slug such as
	 * `_id` or `_index` (a value the gateway refuses) never reaches it, and they are the same IDs
	 * the fallback matches.
	 *
	 * @param XFacets_Facet $facet
	 * @param array         $tt_ids Resolved, non-empty term taxonomy IDs.
	 *
	 * @return array
	 */
	protected function tt_ids_filter( XFacets_Facet $facet, array $tt_ids ): array {
		return array( 'terms' => array( 'post_tax.' . xfacets_map_facet_source_value_to_key( $facet ) . '.term_taxonomy_id' => $this->tt_ids( $tt_ids ) ) );
	}

	/**
	 * @param array $tt_ids
	 *
	 * @return int[] Positive, unique, in input order.
	 */
	protected function tt_ids( array $tt_ids ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', $tt_ids ) ) ) );
	}

	/**
	 * @param XFacets_Facet $facet
	 *
	 * @return XFacets_WP_Facet_Query
	 */
	public function build_wp_filter_excluded( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		if ( null === $facet->query_tt_ids_excluded ) {
			return parent::build_wp_filter_excluded( $facet );
		}
		return $this->wp_tt_ids_filter( $facet, $facet->query_tt_ids_excluded, false );
	}

	public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		global $wpdb;
		if ( null !== $facet->query_tt_ids ) {
			return $this->wp_tt_ids_filter( $facet, $facet->query_tt_ids, true );
		}

		$q        = new XFacets_WP_Facet_Query();
		$taxonomy = xfacets_map_facet_source_value_to_key( $facet );
		$values   = $this->non_empty_values( $facet->selected_values );
		$slug     = $facet->get_slug();
		$a        = $this->wp_taxonomy_aliases( $slug );

		if ( empty( $values ) ) {
			return $q;
		}

		$placeholders                = $this->sql_placeholders( $values );
		$q->from[ 'terms_' . $slug ] = $this->wp_taxonomy_join( $slug );
		$q->where_tax[ $slug ]       = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table aliases from wp_taxonomy_aliases(); dynamic %s placeholders match $values.
			"{$a['tt']}.taxonomy = %s AND BINARY {$a['terms']}.slug IN ( $placeholders )",
			array_merge( array( $taxonomy ), $values )
		);
		return $q;
	}

	public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array {
		return $this->wp_taxonomy_buckets( xfacets_map_facet_source_value_to_key( $facet ), $post_ids );
	}

	/**
	 * Fallback clause for a resolved set of term taxonomy IDs (an expanded pin or a contextual
	 * branch union): the products carrying any of them. Integer IDs resolved in the catalogue
	 * language, so no slug join and no cross-language match.
	 *
	 * Keyed in `where_tax` by the facet slug, like the slug clause, so the facet's own
	 * aggregation drops it and every other facet keeps it.
	 *
	 * @param XFacets_Facet $facet
	 * @param int[]         $tt_ids    Resolved term taxonomy IDs.
	 * @param bool          $inclusion An empty inclusion matches nothing (`1 = 0`); an empty
	 *                                 exclusion removes nothing (an empty query).
	 *
	 * @return XFacets_WP_Facet_Query
	 */
	protected function wp_tt_ids_filter( XFacets_Facet $facet, array $tt_ids, bool $inclusion ): XFacets_WP_Facet_Query {
		global $wpdb;
		$q      = new XFacets_WP_Facet_Query();
		$tt_ids = array_values( array_unique( array_filter( array_map( 'absint', $tt_ids ) ) ) );

		if ( empty( $tt_ids ) ) {
			if ( $inclusion ) {
				$q->where_tax[ $facet->get_slug() ] = '1 = 0';
			}
			return $q;
		}

		$placeholders                       = $this->sql_placeholders( $tt_ids, '%d' );
		$q->where_tax[ $facet->get_slug() ] = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders match $tt_ids.
			"p.ID IN ( SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ( {$placeholders} ) )",
			$tt_ids
		);
		return $q;
	}
}

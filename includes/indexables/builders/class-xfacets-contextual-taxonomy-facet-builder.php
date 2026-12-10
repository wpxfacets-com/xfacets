<?php
/**
 * Contextual (linked) taxonomy facet query builder.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * A taxonomy facet linked to a hidden pin (`context_source_facet` > 0). It offers the pinned
 * term's direct children, and each selected child matches its whole branch. Everything it needs
 * is resolved beforehand by `XFacets_Facet_Context::resolve()` on the facet's runtime props:
 *
 * - inclusion: the union of the selected allowed children's branches; nothing valid selected, an
 *   inert link or an unresolved facet matches nothing;
 * - exclusion: the union of the excluded allowed children's branches; an invalid exclusion
 *   removes nothing;
 * - counts: per child, the distinct matched products in its branch, zero rows dropped.
 *
 * Managed filters and the `filters` aggregation match the indexed `term_taxonomy_id`, never a
 * slug, so both engines match the same resolved IDs.
 *
 * Registered before `XFacets_Taxonomy_Facet_Builder` so a linked facet never falls back to the
 * generic term list. A link on an attribute facet is never valid; it is still claimed here so the
 * facet stays inert instead of silently filtering by its raw values.
 *
 * @since Unknown
 */
class XFacets_Contextual_Taxonomy_Facet_Builder extends XFacets_Taxonomy_Facet_Builder {

	/** Prefix of the internal `filters` bucket keys: `b0`, `b1`, … */
	const BUCKET_PREFIX = 'b';

	public function supports( XFacets_Facet $facet ): bool {
		return (int) $facet->get_context_source_facet() > 0
			&& in_array( $facet->get_source(), array( XFacets_Enum_Facet_Source::TAXONOMY, XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE ), true );
	}

	public function build_es_filter( XFacets_Facet $facet ): array {
		if ( empty( $facet->query_tt_ids ) ) {
			return array( 'match_none' => new \stdClass() );
		}
		return $this->tt_ids_filter( $facet, $facet->query_tt_ids );
	}

	public function build_es_filter_excluded( XFacets_Facet $facet ): array {
		if ( empty( $facet->query_tt_ids_excluded ) ) {
			return array();
		}
		return $this->tt_ids_filter( $facet, $facet->query_tt_ids_excluded );
	}

	public function build_wp_filter( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		return $this->wp_tt_ids_filter( $facet, (array) $facet->query_tt_ids, true );
	}

	public function build_wp_filter_excluded( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		return $this->wp_tt_ids_filter( $facet, (array) $facet->query_tt_ids_excluded, false );
	}

	/**
	 * One `filters` bucket per allowed child, each matching the child's whole branch, so a product
	 * carried by several terms of one branch counts once under that child. Bucket keys are internal
	 * (`b0`, `b1`, … in `context_children` order), never slugs: a slug such as `script`, `index`,
	 * `aggs`, `terms`, `size`, `_id` or `xfs-x` would otherwise be read as a forbidden option, an
	 * aggregation root or a terms size by the gateway, or stripped from the response.
	 * `remap_es_buckets()` maps them back to child slugs after transport. No allowed child (an inert
	 * link, a pin without children) aggregates nothing.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return array
	 */
	public function get_es_aggregation( XFacets_Facet $facet ): ?array {
		$filters = array();
		foreach ( array_values( (array) $facet->context_children ) as $index => $branch ) {
			$tt_ids                                  = $this->tt_ids( (array) ( $branch['tt_ids'] ?? array() ) );
			$filters[ self::BUCKET_PREFIX . $index ] = empty( $tt_ids )
				? array( 'match_none' => new \stdClass() )
				: $this->tt_ids_filter( $facet, $tt_ids );
		}
		if ( empty( $filters ) ) {
			return array( 'filter' => array( 'match_none' => new \stdClass() ) );
		}

		return array( 'filters' => array( 'filters' => $filters ) );
	}

	/**
	 * Turn this facet's `filters` aggregation result back into the terms shape hydration reads:
	 * `buckets: [ { key: child slug, doc_count } ]`, zero counts dropped, ordered like
	 * `get_wp_agg_buckets()`. Accepts the keyed object Elasticsearch returns by default and the
	 * `keyed: false` list. An unknown key, a malformed bucket or a missing result yields no row
	 * rather than a guessed one.
	 *
	 * @param XFacets_Facet $facet
	 * @param mixed         $result The facet's aggregation result.
	 *
	 * @return array{buckets: array<int, array{key: string, doc_count: int}>}
	 */
	public function remap_es_buckets( XFacets_Facet $facet, $result ): array {
		$children = array_keys( (array) $facet->context_children );
		$raw      = is_array( $result ) && is_array( $result['buckets'] ?? null ) ? $result['buckets'] : array();
		$counts   = array();
		foreach ( $raw as $key => $bucket ) {
			if ( ! is_array( $bucket ) ) {
				continue;
			}
			if ( is_int( $key ) ) {
				$key = $bucket['key'] ?? null;
			}
			if ( ! is_string( $key ) || 1 !== preg_match( '/^' . self::BUCKET_PREFIX . '(0|[1-9][0-9]*)$/', $key, $match ) ) {
				continue;
			}
			$child = $children[ (int) $match[1] ] ?? null;
			$count = $bucket['doc_count'] ?? null;
			if ( null === $child || ! is_int( $count ) || $count <= 0 ) {
				continue;
			}
			$counts[ (string) $child ] = $count;
		}

		$buckets = array();
		foreach ( $counts as $child => $count ) {
			$buckets[] = array(
				'key'       => (string) $child,
				'doc_count' => $count,
			);
		}
		usort(
			$buckets,
			static fn( $a, $b ) => ( $b['doc_count'] <=> $a['doc_count'] ) ?: strcmp( $a['key'], $b['key'] )
		);

		return array( 'buckets' => array_slice( $buckets, 0, self::MAX_BUCKETS ) );
	}

	/**
	 * Distinct matched products per allowed child branch: one query for every branch term, then
	 * one set of product IDs per child, so a product carried by a child and its descendant, or by
	 * several descendants, counts once under that child. Ordered like `wp_taxonomy_buckets()`.
	 *
	 * @param XFacets_Facet $facet
	 * @param array         $post_ids Product IDs matched by all other filters (the pin included).
	 *
	 * @return array
	 */
	public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array {
		global $wpdb;

		$post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
		if ( empty( $post_ids ) || empty( $facet->context_children ) ) {
			return array();
		}

		$child_of = array();
		foreach ( $facet->context_children as $child => $branch ) {
			foreach ( $branch['tt_ids'] as $tt_id ) {
				$child_of[ (int) $tt_id ][] = (string) $child;
			}
		}
		if ( empty( $child_of ) ) {
			return array();
		}

		$tt_ids          = array_keys( $child_of );
		$tt_placeholders = $this->sql_placeholders( $tt_ids, '%d' );
		$id_placeholders = $this->sql_placeholders( $post_ids, '%d' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic per-request contextual taxonomy bucket query on filtered product IDs.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated by sql_placeholders().
				"SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ( {$tt_placeholders} ) AND object_id IN ( {$id_placeholders} )",
				array_merge( $tt_ids, $post_ids )
			)
		);

		$products = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			foreach ( $child_of[ (int) $row->term_taxonomy_id ] ?? array() as $child ) {
				$products[ $child ][ (int) $row->object_id ] = true;
			}
		}

		$buckets = array();
		foreach ( $products as $child => $ids ) {
			$buckets[] = array(
				'key'       => (string) $child,
				'doc_count' => count( $ids ),
			);
		}
		usort(
			$buckets,
			static fn( $a, $b ) => ( $b['doc_count'] <=> $a['doc_count'] ) ?: strcmp( $a['key'], $b['key'] )
		);

		return array_slice( $buckets, 0, self::MAX_BUCKETS );
	}
}

<?php
/**
 * Base facet query builder implementation.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Default implementations of `XFacets_Facet_Query_Builder` shared by most concrete builders:
 * deriving the ES field path from a facet's source, building excluded-value filters from the
 * include-value filter on both query paths, and SQL taxonomy helpers for the WP_Query fallback.
 * Concrete builders (see `builders/class-xfacets-*-facet-builder.php`) extend this and implement
 * at least `supports()`, `build_es_filter()`, and `build_wp_filter()`.
 *
 * @since 1.0.0
 */
abstract class XFacets_Abstract_Facet_Builder implements XFacets_Facet_Query_Builder, XFacets_Facet_WP_Exclusion_Builder {

	/**
	 * Fallback bucket cap per facet: the managed terms aggregation's `size`, ordered the same way
	 * (most products first, then by key) so a truncated list keeps the same buckets.
	 */
	protected const MAX_BUCKETS = 1000;

	/**
	 * By default the excluded filter uses the same clause as the include filter.
	 * The caller places it in must_not.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return array
	 */
	public function build_es_filter_excluded( XFacets_Facet $facet ): array {
		$saved                  = $facet->selected_values;
		$facet->selected_values = $facet->selected_values_excluded;
		$clause                 = $this->build_es_filter( $facet );
		$facet->selected_values = $saved;
		return $clause;
	}

	/**
	 * By default the fallback excluded filter is the include filter built for the excluded
	 * values, as `build_es_filter_excluded()` does. The caller removes the matching products.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return XFacets_WP_Facet_Query
	 */
	public function build_wp_filter_excluded( XFacets_Facet $facet ): XFacets_WP_Facet_Query {
		$saved                  = $facet->selected_values;
		$facet->selected_values = $facet->selected_values_excluded;
		try {
			return $this->build_wp_filter( $facet );
		} finally {
			$facet->selected_values = $saved;
		}
	}

	/**
	 * Returns the full ES field path: source_root.source_value_key.type_suffix
	 * Used for both filter and agg field.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return string|null
	 */
	public function get_es_agg_field( XFacets_Facet $facet ): ?string {
		return $this->es_source_root( $facet )
			. '.' . xfacets_map_facet_source_value_to_key( $facet )
			. $this->es_key_type_suffix( $facet );
	}

	/**
	 * Extra options for this facet's managed terms aggregation (for example `include`), merged
	 * next to `field` and `size`. Empty by default.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return array
	 */
	public function get_es_agg_options( XFacets_Facet $facet ): array {
		return array();
	}

	/**
	 * A complete managed aggregation body for this facet, used instead of the default terms
	 * aggregation on `get_es_agg_field()`. `null` (the default) keeps the terms aggregation.
	 *
	 * The aggregation name stays the facet slug. A builder returning a body whose buckets are not
	 * keyed by value slug must also map the response back to slug buckets.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return array|null
	 */
	public function get_es_aggregation( XFacets_Facet $facet ): ?array {
		return null;
	}

	/**
	 * Top-level ES document key for this facet's source.
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return string
	 */
	protected function es_source_root( XFacets_Facet $facet ): string {
		$source       = $facet->get_source();
		$source_value = $facet->get_source_value();

		if ( $source === XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION ) {
			return 'product_specifications';
		}
		if ( in_array( $source, array( XFacets_Enum_Facet_Source::TAXONOMY, XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE ) ) ) {
			return 'post_tax';
		}
		if ( $source === XFacets_Enum_Facet_Source::WOOCOMMERCE
			&& in_array( $source_value, array( XFacets_Enum_Facet_Source_Value::RATING, XFacets_Enum_Facet_Source_Value::FAVORITES ) ) ) {
			return 'post_tax';
		}
		return 'meta';
	}

	/**
	 * Type suffix appended to the field path (.slug / .double / .raw).
	 *
	 * @param XFacets_Facet $facet
	 *
	 * @return string
	 */
	protected function es_key_type_suffix( XFacets_Facet $facet ): string {
		$root = $this->es_source_root( $facet );
		if ( in_array( $root, array( 'post_tax', 'product_specifications' ) ) ) {
			return '.slug';
		}
		if ( $facet->get_source_value() === XFacets_Enum_Facet_Source_Value::PRICE ) {
			// `.double`, not `.long`: `long` truncates decimals, so 19.99 would collapse to 19.
			return '.double';
		}
		return '.raw';
	}

	/**
	 * Shared helper: builds a terms filter for any set of values.
	 *
	 * @param string $field
	 * @param array  $values
	 *
	 * @return array
	 */
	protected function terms_filter( string $field, array $values ): array {
		return array( 'terms' => array( $field => $this->non_empty_values( $values ) ) );
	}

	/**
	 * Remove empty selections while keeping the valid string value `0`.
	 *
	 * @param array $values Selected facet values.
	 * @return array
	 */
	protected function non_empty_values( array $values ): array {
		return array_values( array_filter( $values, static fn( $value ) => '' !== $value ) );
	}

	/**
	 * Builds a comma-separated list of `$wpdb->prepare` placeholders for a value set,
	 * e.g. three values → "%s, %s, %s". Use it inside a single `prepare()` call together
	 * with the value array so `IN ( ... )` lists are parameterized instead of being
	 * string-interpolated from request-controlled selected values.
	 *
	 * @param array  $values
	 * @param string $placeholder
	 *
	 * @return string
	 */
	protected function sql_placeholders( array $values, string $placeholder = '%s' ): string {
		return implode( ', ', array_fill( 0, count( $values ), $placeholder ) );
	}

	/**
	 * Sanitizes an arbitrary string into a safe SQL identifier fragment (a table/column
	 * alias): every non-alphanumeric character becomes an underscore. Never interpolate a
	 * raw meta key or slug as an identifier — values still go through `prepare()`.
	 *
	 * @param string $value
	 *
	 * @return string
	 */
	protected function sql_identifier( string $value ): string {
		return preg_replace( '/[^a-z0-9]/i', '_', $value );
	}

	/**
	 * Returns ['tr'=>..., 'tt'=>..., 'terms'=>...] alias names for a given facet slug.
	 * Sanitizes the slug so it is safe as a SQL identifier (hyphens → underscores).
	 *
	 * @param string $suffix Usually the facet slug, to keep aliases unique per facet.
	 *
	 * @return array
	 */
	protected function wp_taxonomy_aliases( string $suffix = '' ): array {
		$s = $suffix ? '_' . preg_replace( '/[^a-z0-9]/i', '_', $suffix ) : '';
		return array(
			'tr'    => 'tr' . $s,
			'tt'    => 'tt' . $s,
			'terms' => 'terms' . $s,
		);
	}

	/**
	 * Builds a per-facet taxonomy JOIN using unique aliases derived from $suffix.
	 * Each taxonomy facet must pass its own slug so that multiple taxonomy facets
	 * in the same query each get independent JOIN sets instead of sharing one row.
	 *
	 * @param string $suffix Usually the facet slug, passed through to `wp_taxonomy_aliases()`.
	 *
	 * @return string SQL `LEFT JOIN` fragments.
	 */
	protected function wp_taxonomy_join( string $suffix = '' ): string {
		global $wpdb;
		$a = $this->wp_taxonomy_aliases( $suffix );
		return 'LEFT JOIN ' . $wpdb->term_relationships . ' ' . $a['tr'] . ' ON ( p.id = ' . $a['tr'] . '.object_id )'
			. ' LEFT JOIN ' . $wpdb->term_taxonomy . ' ' . $a['tt'] . ' ON ( ' . $a['tr'] . '.term_taxonomy_id = ' . $a['tt'] . '.term_taxonomy_id )'
			. ' LEFT JOIN ' . $wpdb->terms . ' ' . $a['terms'] . ' ON ( ' . $a['tt'] . '.term_id = ' . $a['terms'] . '.term_id )';
	}

	/**
	 * Default: no WP agg buckets. Override in builders that support agg counting.
	 *
	 * @param XFacets_Facet $facet
	 * @param array         $post_ids
	 *
	 * @return array
	 */
	public function get_wp_agg_buckets( XFacets_Facet $facet, array $post_ids ): array {
		return array();
	}

	/**
	 * Maps WP_Term objects to the standard bucket format.
	 *
	 * Kept for subclasses: `doc_count` is `WP_Term::$count`, the term's catalogue-wide count, not
	 * its count among matched products. The built-in builders use `wp_taxonomy_buckets()`.
	 *
	 * @param \WP_Term[] $terms
	 *
	 * @return array
	 */
	protected function terms_to_buckets( array $terms ): array {
		return array_map(
			fn( $term ) => array(
				'key'       => $term->slug,
				'doc_count' => $term->count,
			),
			$terms
		);
	}

	/**
	 * Fallback aggregation buckets for one taxonomy: per term slug, the number of distinct matched
	 * products carrying the term, which is what a managed terms aggregation's `doc_count` counts.
	 * `WP_Term::$count` is not usable here: it counts the term's products in the whole catalogue.
	 *
	 * @param string   $taxonomy Taxonomy name.
	 * @param array    $post_ids Product IDs matched by all other filters.
	 * @param int|null $parent   Only child terms of this term ID, or null for every term.
	 *
	 * @return array
	 */
	protected function wp_taxonomy_buckets( string $taxonomy, array $post_ids, ?int $parent = null ): array {
		global $wpdb;

		$post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
		if ( empty( $post_ids ) ) {
			return array();
		}

		$sql  = "SELECT t.slug AS slug, COUNT( DISTINCT tr.object_id ) AS doc_count FROM {$wpdb->term_relationships} tr"
			. " INNER JOIN {$wpdb->term_taxonomy} tt ON ( tr.term_taxonomy_id = tt.term_taxonomy_id )"
			. " INNER JOIN {$wpdb->terms} t ON ( tt.term_id = t.term_id )"
			. ' WHERE tt.taxonomy = %s AND tr.object_id IN ( ' . $this->sql_placeholders( $post_ids, '%d' ) . ' )';
		$args = array_merge( array( $taxonomy ), $post_ids );
		if ( null !== $parent ) {
			$sql   .= ' AND tt.parent = %d';
			$args[] = $parent;
		}

		$sql   .= ' GROUP BY t.slug ORDER BY doc_count DESC, BINARY t.slug ASC LIMIT %d';
		$args[] = self::MAX_BUCKETS;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic per-request taxonomy facet aggregation on filtered product IDs.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic IN (%d,...) placeholders match $args.
			$wpdb->prepare( $sql, $args )
		);
		return array_map(
			fn( $row ) => array(
				'key'       => (string) $row->slug,
				'doc_count' => (int) $row->doc_count,
			),
			is_array( $rows ) ? $rows : array()
		);
	}
}

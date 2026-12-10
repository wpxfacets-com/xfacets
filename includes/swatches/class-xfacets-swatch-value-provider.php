<?php
/**
 * Admin value suggestions for swatch mappings.
 *
 * @package XFacets/Swatches
 */

defined( 'ABSPATH' ) || exit;

/**
 * Suggests catalog values a merchant can map, independent of any storefront query.
 *
 * Suggestions help pick a value; they are never presented as the complete list. Exact manual
 * entry stays available for meta values, including the literal `0`.
 *
 * Meta values are discovered by a cursor scan over fixed primary-key windows of `postmeta`, read
 * before any key filter, so the rows examined per request are bounded by the window size whatever
 * the key's density:
 *
 * 1. A window of the next `WINDOW` rows by `meta_id`: IDs and keys only, no value column.
 * 2. In PHP, the rows whose key is exactly the requested key (a differently-cased key is a gap).
 * 3. Which of their posts are products: one primary-key lookup per candidate.
 * 4. Their values, projected to at most `MAX_VALUE_BYTES`: a longer value transfers only its
 *    length and is rejected. The database still reads such a value to measure it; the transfer
 *    and PHP memory stay bounded.
 *
 * The cursor is the last candidate actually processed. `complete` is true only when the last
 * window was short (the end of the table) **and** every candidate of it was processed; a request
 * that stops early at `PAGE_VALUES` values reports `complete: false`, and the next request
 * continues from its cursor.
 *
 * Products are WordPress posts and WooCommerce has no API that lists the distinct meta values of a
 * catalog, so this is a narrow read-only `postmeta` read like the meta facets' own WordPress path.
 */
final class XFacets_Swatch_Value_Provider {

	const WINDOW              = 500;
	const WINDOWS_PER_REQUEST = 4;
	const PAGE_VALUES         = 25;
	const MAX_SEARCH_CHARS    = 100;
	const TERM_PAGE           = 25;

	/**
	 * Suggested exact values of a meta key, starting after `$cursor`.
	 *
	 * @param string $meta_key Exact meta key.
	 * @param string $search   Optional case-insensitive substring.
	 * @param int    $cursor   Last processed `meta_id`, 0 to start.
	 * @return array|WP_Error {values: string[], cursor: int, rows_examined: int, complete: bool}
	 */
	public static function meta_values( $meta_key, $search, $cursor ) {
		global $wpdb;

		$values   = array();
		$seen     = array();
		$examined = 0;
		$complete = false;
		$cursor   = max( 0, (int) $cursor );

		for ( $window = 0; $window < self::WINDOWS_PER_REQUEST; $window++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor-windowed admin postmeta scan for swatch value suggestions.
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT meta_id, post_id, meta_key FROM {$wpdb->postmeta} WHERE meta_id > %d ORDER BY meta_id ASC LIMIT %d", $cursor, self::WINDOW ),
				ARRAY_A
			);
			if ( self::query_failed( $rows ) ) {
				return new WP_Error( 'xfacets_swatches_suggestions_failed', __( 'Values could not be read. Enter the exact value instead.', 'xfacets' ) );
			}
			if ( ! $rows ) {
				$complete = true;
				break;
			}

			$accepted = self::window_values( $rows, $meta_key );
			if ( is_wp_error( $accepted ) ) {
				return $accepted;
			}

			$stopped = false;
			$last    = count( $rows ) - 1;
			foreach ( $rows as $position => $row ) {
				++$examined;
				$cursor = (int) $row['meta_id'];
				$value  = $accepted[ $cursor ] ?? null;
				if ( null !== $value && ( '' === $search || false !== mb_stripos( $value, $search, 0, 'UTF-8' ) ) ) {
					$identity = XFacets_Swatch_Library::identity( XFacets_Swatch_Library::SOURCE_META, $meta_key, $value );
					if ( ! isset( $seen[ $identity ] ) ) {
						$seen[ $identity ] = true;
						$values[]          = $value;
					}
				}
				if ( count( $values ) >= self::PAGE_VALUES ) {
					$stopped = $position < $last;
					break;
				}
			}

			if ( $stopped ) {
				break;
			}
			if ( count( $rows ) < self::WINDOW ) {
				// The end of the table, and every row of this last window was processed.
				$complete = true;
				break;
			}
			if ( count( $values ) >= self::PAGE_VALUES ) {
				break;
			}
		}

		return array(
			'values'        => $values,
			'cursor'        => $cursor,
			'rows_examined' => $examined,
			'complete'      => $complete,
		);
	}

	/**
	 * The mappable value of each row in one window that has the exact key and belongs to a
	 * product, keyed by `meta_id`.
	 *
	 * @param array  $rows     Window rows: meta_id, post_id, meta_key.
	 * @param string $meta_key Exact meta key.
	 * @return array<int, string>|WP_Error
	 */
	private static function window_values( array $rows, $meta_key ) {
		global $wpdb;

		$candidates = array();
		foreach ( $rows as $row ) {
			if ( $meta_key === (string) $row['meta_key'] ) {
				$candidates[ (int) $row['meta_id'] ] = (int) $row['post_id'];
			}
		}
		if ( ! $candidates ) {
			return array();
		}

		$post_ids = array_values( array_unique( $candidates ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Windowed product ID filter for admin swatch suggestions.
		$products = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) ) . " ) AND post_type = 'product'",
				$post_ids
			)
		);
		if ( self::query_failed( $products ) ) {
			return new WP_Error( 'xfacets_swatches_suggestions_failed', __( 'Values could not be read. Enter the exact value instead.', 'xfacets' ) );
		}
		$products = array_fill_keys( array_map( 'intval', $products ), true );

		$meta_ids = array();
		foreach ( $candidates as $meta_id => $post_id ) {
			if ( isset( $products[ $post_id ] ) ) {
				$meta_ids[] = $meta_id;
			}
		}
		if ( ! $meta_ids ) {
			return array();
		}

		$limit = XFacets_Swatch_Library::MAX_VALUE_BYTES;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded byte-length meta value read for admin swatch suggestions.
		$values = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic placeholder count matches $meta_ids plus $limit.
			$wpdb->prepare(
				"SELECT meta_id, LENGTH( meta_value ) AS value_bytes, CASE WHEN LENGTH( meta_value ) BETWEEN 1 AND %d THEN meta_value ELSE NULL END AS value FROM {$wpdb->postmeta} WHERE meta_id IN ( " . implode( ', ', array_fill( 0, count( $meta_ids ), '%d' ) ) . ' )',
				array_merge( array( $limit ), $meta_ids )
			),
			ARRAY_A
		);
		if ( self::query_failed( $values ) ) {
			return new WP_Error( 'xfacets_swatches_suggestions_failed', __( 'Values could not be read. Enter the exact value instead.', 'xfacets' ) );
		}

		$accepted = array();
		foreach ( $values as $row ) {
			$value = $row['value'];
			if ( null !== $value && XFacets_Swatch_Library::is_mappable_meta_value( (string) $value ) ) {
				$accepted[ (int) $row['meta_id'] ] = (string) $value;
			}
		}

		return $accepted;
	}

	/**
	 * Whether the last `$wpdb` read failed: no array, or an error reported for it.
	 *
	 * @param mixed $result Result of the read.
	 * @return bool
	 */
	private static function query_failed( $result ) {
		global $wpdb;

		return ! is_array( $result ) || '' !== (string) $wpdb->last_error;
	}

	/**
	 * Terms of a global attribute, all languages, searchable and paged.
	 *
	 * @param string $taxonomy Attribute taxonomy.
	 * @param string $search   Optional search.
	 * @param int    $page     1-based page.
	 * @return array|WP_Error {terms: array, more: bool}
	 */
	public static function attribute_terms( $taxonomy, $search, $page ) {
		if ( ! XFacets_Swatch_Library::is_attribute_taxonomy( $taxonomy ) ) {
			return new WP_Error( 'xfacets_swatches_invalid_attribute', __( 'Choose a global product attribute.', 'xfacets' ) );
		}
		$args = array(
			'taxonomy'               => $taxonomy,
			'hide_empty'             => false,
			'number'                 => self::TERM_PAGE + 1,
			'offset'                 => ( max( 1, (int) $page ) - 1 ) * self::TERM_PAGE,
			'orderby'                => 'name',
			'order'                  => 'ASC',
			'update_term_meta_cache' => false,
			// Polylang: an explicit empty language lifts its current-language filter.
			'lang'                   => '',
		);
		if ( '' !== $search ) {
			$args['search'] = $search;
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return new WP_Error( 'xfacets_swatches_suggestions_failed', __( 'Values could not be read.', 'xfacets' ) );
		}

		$rows = array();
		foreach ( array_slice( $terms, 0, self::TERM_PAGE ) as $term ) {
			$rows[] = self::term_row( $term );
		}

		return array(
			'terms' => $rows,
			'more'  => count( $terms ) > self::TERM_PAGE,
		);
	}

	/**
	 * The admin description of a term: ID, slug, name and language when a provider knows it.
	 *
	 * @param WP_Term $term Term.
	 * @return array
	 */
	public static function term_row( $term ) {
		$lang = '';
		if ( function_exists( 'pll_get_term_language' ) ) {
			$lang = (string) pll_get_term_language( $term->term_id );
		}

		return array(
			'term_id' => (int) $term->term_id,
			'slug'    => (string) $term->slug,
			'name'    => (string) $term->name,
			'lang'    => $lang,
		);
	}

	/**
	 * Normalize a search string: at most 100 characters of valid UTF-8, never trimmed into a value.
	 *
	 * @param mixed $search Raw search.
	 * @return string
	 */
	public static function normalize_search( $search ) {
		if ( ! is_string( $search ) || ! mb_check_encoding( $search, 'UTF-8' ) ) {
			return '';
		}

		return mb_substr( $search, 0, self::MAX_SEARCH_CHARS, 'UTF-8' );
	}
}

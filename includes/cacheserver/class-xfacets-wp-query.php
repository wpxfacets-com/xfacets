<?php
/**
 * WP_Query (raw SQL) fallback for product search/filtering.
 *
 * @package XFacets/CacheServer
 */

use XFacets\Debug\XFacets_Search_Diagnostics;
use XFacets\Indexables\Builders\XFacets_Facet_Builder_Registry;
use XFacets\Indexables\Builders\XFacets_Facet_Query_Builder;
use XFacets\Indexables\Builders\XFacets_Facet_WP_Exclusion_Builder;
use XFacets\Indexables\XFacets_Variation_Query_Helper;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( XFacets_Variation_Query_Helper::class ) ) {
	require_once dirname( __DIR__ ) . '/indexables/class-xfacets-variation-query-helper.php';
}

/**
 * Fallback used when Elasticsearch querying is disabled or fails. Builds a raw SQL query
 * against `$wpdb` (via `XFacets_Facet_Builder_Registry` builders for facet filters/aggs)
 * that mirrors the managed product-search response — same `XFacets_Cache_Server_Res` shape,
 * but slower and without managed relevance scoring.
 *
 * @since 1.0.0
 */
class XFacets_WP_Query {

	/** @var XFacets_Search_Config_Repository */
	private $search_config_repository;

	/** @var XFacets_Search_Field_Registry */
	private $search_field_registry;

	/**
	 * @param object|null $search_config_repository Injectable repository for focused tests.
	 * @param object|null $search_field_registry    Injectable registry for focused tests.
	 */
	public function __construct( $search_config_repository = null, $search_field_registry = null ) {
		$this->search_config_repository = $search_config_repository ?: new XFacets_Search_Config_Repository();
		$this->search_field_registry    = $search_field_registry ?: new XFacets_Search_Field_Registry();
	}

	/**
	 * Build and run the SQL query equivalent of an Elasticsearch product search: applies
	 * sort, visibility exclusions, each facet's selected values as SQL `JOIN`/`WHERE` clauses
	 * and its excluded values as a product-level `NOT IN` (via the matching
	 * `XFacets_Facet_Builder_Registry` builder), then computes per-facet aggregation counts
	 * with `set_aggs_from_wp_query()`.
	 *
	 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Req $req
	 * @param string|null                                           $diagnostic_id   Correlation id
	 *        shared with the Elasticsearch attempt this run replaces, when there was one.
	 * @param string                                                $fallback_reason One of the
	 *        `XFacets_Search_Diagnostic_Event::FALLBACK_*` constants.
	 *
	 * @return \XFacets\Models\CacheServers\XFacets_Cache_Server_Res|WP_Error
	 */
	public function query( $req, $diagnostic_id = null, $fallback_reason = 'none' ) {
		global $wpdb;

		// Timed from here, not from `get_results()`: the aggregation queries built below are
		// part of what the visitor waits for, and measuring only the product query would
		// understate the cost of the fallback by most of its actual runtime.
		$fallback_started = XFacets_Search_Diagnostics::now();

		$select[]   = 'SELECT DISTINCT p.id';
		$base_from  = array(
			"FROM {$wpdb->posts} p",
			"LEFT JOIN {$wpdb->wc_product_meta_lookup} p_meta_lookup ON p.id = p_meta_lookup.product_id",
		);
		$facet_from = array();
		$where[]    = "WHERE post_type='product' AND p.post_status = 'publish'";
		$where_tax  = array();
		// One product-level exclusion per facet slug, kept apart from `$where` because a facet
		// can have both: a meta facet's include clause is also keyed by its slug there.
		$where_excluded = array();

		// Restrict to the sync corpus of the current catalogue language, so fallback hits and
		// facet aggregations cannot include products from another active language.
		$language_context = null;
		$language_clause  = $this->catalog_language_clause( $language_context );
		if ( is_wp_error( $language_clause ) ) {
			return $language_clause;
		}
		$where[] = $language_clause;

		$exclude_term_ids            = array();
		$product_visibility_term_ids = wc_get_product_visibility_term_ids();
		if ( $product_visibility_term_ids['exclude-from-catalog'] ) {
			$exclude_term_ids[] = $product_visibility_term_ids['exclude-from-catalog'];
		}
		if ( $product_visibility_term_ids['exclude-from-search'] ) {
			$exclude_term_ids[] = $product_visibility_term_ids['exclude-from-search'];
		}

		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) && $product_visibility_term_ids['outofstock'] ) {
			$exclude_term_ids[] = $product_visibility_term_ids['outofstock'];
		}
		if ( count( $exclude_term_ids ) ) {
			$base_from[] = "LEFT JOIN ( SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ( " . implode( ',', array_map( 'absint', $exclude_term_ids ) ) . ' ) ) AS exclude_join ON exclude_join.object_id = p.ID';
			$where[]     = 'AND exclude_join.object_id IS NULL';
		}

		$order = $this->build_order_clause( (string) $req->sort );

		if ( ! empty( $req->search ) ) {
			$search_descriptors               = is_array( $req->search_bar_fields ?? null )
				? $this->to_search_descriptors( $req->search_bar_fields, null )
				: $this->get_search_descriptors();
			$search                           = $this->build_search_clauses( '__xfacets_global_search', $req->search, $search_descriptors, $base_from );
			$req->search_fields               = $search_descriptors;
			$where['__xfacets_global_search'] = ' AND ( ' . implode( ' OR ', $search ) . ')';
		}

		/** @var XFacets_Facet $facet */
		foreach ( $req->facets as $facet ) {
			if ( empty( $facet->selected_values ) && empty( $facet->selected_values_excluded ) ) {
				continue;
			}

			if ( 'search' === $facet->get_type() ) {
				$facet_slug           = $facet->get_slug();
				$search_term          = $facet->selected_values[0];
				$descriptors          = $this->get_search_descriptors( $facet );
				$search               = $this->build_search_clauses( $facet_slug, $search_term, $descriptors, $base_from );
				$req->search_fields   = $descriptors;
				$where[ $facet_slug ] = ' AND ( ' . implode( ' OR ', $search ) . ')';
				continue;
			}

			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			if ( ! $builder ) {
				continue;
			}

			// Like the managed path, the include filter is built only from included values:
			// the on-sale, stock and favorites builders ignore the values they receive, so an
			// excluded-only selection would otherwise apply as an inclusion.
			if ( ! empty( $facet->selected_values ) ) {
				$wp_filter = $builder->build_wp_filter( $facet );
				if ( ! empty( $wp_filter->from ) ) {
					$facet_from[ $facet->get_slug() ] = $wp_filter->from;
				}
				$where     = array_merge( $where, $wp_filter->where );
				$where_tax = array_merge( $where_tax, $wp_filter->where_tax );
			}

			if ( ! empty( $facet->selected_values_excluded ) ) {
				$excluded = $this->excluded_products_clause( $builder, $facet );
				if ( '' !== $excluded ) {
					$where_excluded[ $facet->get_slug() ] = $excluded;
				}
			}
		}

		$match_variations = XFacets_Variation_Query_Helper::is_enabled( $req );
		if ( $match_variations ) {
			$variation_state  = XFacets_Variation_Query_Helper::collect_active_state( (array) $req->facets );
			$variation_clause = XFacets_Variation_Query_Helper::build_wp_product_where(
				$variation_state['attributes'],
				$variation_state['need_stock']
			);
			if ( '' !== $variation_clause ) {
				$where[ XFacets_Variation_Query_Helper::FILTER_KEY ] = $variation_clause;
			}
		}

		// create the aggregation key in the array for each facet based on source
		$all_matched_ids = null;
		$aggs            = $this->set_aggs_from_wp_query( $req->facets, $select, $base_from, $facet_from, $where, $where_tax, $where_excluded, $all_matched_ids, $match_variations );

		$limit    = $wpdb->prepare( ' LIMIT %d OFFSET %d', $req->limit, $req->offset );
		$select_s = implode( ' ', $select );
		$from_s   = ' ' . implode( ' ', $this->flatten_from_clauses( $base_from, $facet_from ) );
		$where_s  = ' ' . implode( ' ', array_merge( $where, array_values( $where_excluded ) ) );
		if ( ! empty( $where_tax ) ) {
			$where_s .= ' AND ' . implode( ' AND ', $where_tax ) . ' ';
		}
		$sql = $select_s . $from_s . $where_s . $order . $limit;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic faceted catalog query composed from pre-prepared fragments.
		$rows = $wpdb->get_results( $sql );

		if ( is_array( $all_matched_ids ) ) {
			$total_hits = count( $all_matched_ids );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic faceted catalog hit count composed from pre-prepared fragments.
			$total_hits = (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT(ID)) ' . $from_s . $where_s );
		}

		XFacets_Search_Diagnostics::instance()->record_wordpress_fallback(
			$diagnostic_id,
			array(
				'duration_ms'   => ( XFacets_Search_Diagnostics::now() - $fallback_started ) * 1000,
				'hits_total'    => (int) $total_hits,
				'rows_returned' => is_array( $rows ) ? count( $rows ) : 0,
				// The statement text only. Result rows stay out of the diagnostic entirely, and
				// per-query timings are Query Monitor's own Database Queries panel's job.
				'sql'           => $sql,
				'reason'        => $fallback_reason,
			)
		);

		// map to array [ post_id => x ], just like ES
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'post_id' => $row->id,
			);
		}

		$res               = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
		$res->count        = $total_hits;
		$res->count_rel    = 'eq';
		$res->items        = $items;
		$res->aggregations = $aggs;
		// The language this query was restricted to, as `catalog_language_clause()` resolved it.
		$res->search_language = is_string( $language_context['language'] ?? null ) ? $language_context['language'] : '';
		$res->search_locale   = is_string( $language_context['locale'] ?? null ) ? $language_context['locale'] : '';

		return $res;
	}

	/**
	 * Build an allowlisted SQL ORDER BY clause for WordPress fallback queries.
	 *
	 * Every supported sort key maps to fixed table columns and a strict ASC/DESC direction so an
	 * empty or unrecognized sort never produces invalid SQL or interpolates raw request values.
	 *
	 * @param string $sort Sort parameter such as `relevance`, `price-asc`, or `latest`.
	 * @return string SQL ORDER BY clause with a leading space.
	 */
	public function build_order_clause( $sort ) {
		list( $orderby, $raw_direction ) = array_pad( explode( '-', strtolower( trim( (string) $sort ) ) ), 2, '' );

		$direction = '';
		if ( 'asc' === $raw_direction ) {
			$direction = 'ASC';
		} elseif ( 'desc' === $raw_direction ) {
			$direction = 'DESC';
		}

		switch ( $orderby ) {
			case 'price':
				$resolved_direction = '' !== $direction ? $direction : 'ASC';
				$clause             = 'p_meta_lookup.min_price ' . $resolved_direction . ', p.ID ' . $resolved_direction;
				break;

			case 'latest':
			case 'published':
			case 'date':
				$resolved_direction = '' !== $direction ? $direction : 'DESC';
				$clause             = 'p.post_date ' . $resolved_direction . ', p.ID ' . $resolved_direction;
				break;

			case 'modified':
				$clause = 'p.post_modified ' . ( '' !== $direction ? $direction : 'DESC' );
				break;

			case 'menu_order':
				$clause = 'p.menu_order ' . ( '' !== $direction ? $direction : 'ASC' ) . ', p.post_title ASC';
				break;

			case 'popularity':
				$clause = 'p_meta_lookup.total_sales ' . ( '' !== $direction ? $direction : 'DESC' ) . ', p.ID DESC';
				break;

			case 'rating':
				$clause = 'p_meta_lookup.average_rating ' . ( '' !== $direction ? $direction : 'DESC' ) . ', p_meta_lookup.rating_count DESC';
				break;

			case 'title':
				$clause = 'p.post_title ' . ( '' !== $direction ? $direction : 'ASC' );
				break;

			case 'relevance':
			default:
				$clause = 'p.post_parent ASC, p.post_title ASC';
				break;
		}

		return ' ORDER BY ' . $clause;
	}

	/**
	 * The fallback counterpart of the managed `must_not` clause for one facet's excluded values.
	 *
	 * The builder returns fragments matching the products that carry any excluded value; they are
	 * evaluated in their own subquery and those products are removed whole. Removing rows instead
	 * (`meta_value NOT IN …` on a join) would keep a product through another of its rows, and an
	 * inner join would drop products that have no value at all; the managed path does neither.
	 * The subquery reads only the facet's own fragments, so language, visibility, other facets
	 * and the global search stay in the outer query and are not repeated here.
	 *
	 * A builder without `XFacets_Facet_WP_Exclusion_Builder` gets `1 = 0` whenever its managed
	 * exclusion is not empty: the fallback cannot tell which products that clause removes, and
	 * removing none would silently widen the result.
	 *
	 * @param XFacets_Facet_Query_Builder $builder
	 * @param XFacets_Facet               $facet
	 *
	 * @return string `AND …` clause, or '' when the facet excludes nothing.
	 */
	private function excluded_products_clause( XFacets_Facet_Query_Builder $builder, XFacets_Facet $facet ) {
		global $wpdb;

		if ( ! $builder instanceof XFacets_Facet_WP_Exclusion_Builder ) {
			return empty( $builder->build_es_filter_excluded( $facet ) ) ? '' : 'AND 1 = 0';
		}

		$match = $builder->build_wp_filter_excluded( $facet );
		if ( empty( $match->from ) && empty( $match->where ) && empty( $match->where_tax ) ) {
			return '';
		}

		$sql = "SELECT p.ID FROM {$wpdb->posts} p " . implode( ' ', $match->from )
			. " WHERE p.post_type = 'product' " . implode( ' ', $match->where );
		if ( ! empty( $match->where_tax ) ) {
			$sql .= ' AND ' . implode( ' AND ', $match->where_tax );
		}

		return 'AND p.ID NOT IN ( ' . $sql . ' )';
	}

	/**
	 * SQL restricting the fallback to the same corpus a full sync indexes for the current
	 * catalogue language (`xfacets_get_catalog_language_product_ids()`).
	 *
	 * The clause lands in `$where`, which the product query, the count and every facet
	 * aggregation reuse, so it must stay small: listing the corpus as `p.ID IN (…)` meant one
	 * unbounded ID query per request plus the whole language catalogue inlined into 2 + N
	 * statements. Where the corpus has a cheap exact SQL form it is used instead:
	 *
	 * - `site`: one language owns every product, so only the corpus's own conditions remain.
	 * - `polylang`: the product carries the language term, which is how Polylang's own `lang`
	 *   query filters.
	 *
	 * WPML (which may display untranslated originals), custom providers, and any site that
	 * narrows the corpus through `xfacets_catalog_language_product_query_args` keep the
	 * explicit ID list, because only the provider's query defines their corpus exactly.
	 *
	 * @param array|null $resolved Receives the resolved language context, or null on error.
	 * @return string|WP_Error
	 */
	private function catalog_language_clause( &$resolved = null ) {
		global $wpdb;

		$resolved         = null;
		$language_context = xfacets_get_current_catalog_language_context();
		if ( is_wp_error( $language_context ) ) {
			return $language_context;
		}
		$resolved = $language_context;
		$adapter  = $language_context['adapter'];
		$language = $language_context['language'];

		if ( in_array( $adapter, array( 'site', 'polylang' ), true ) && ! has_filter( 'xfacets_catalog_language_product_query_args' ) ) {
			// The corpus query's own conditions: publish status is already in the base WHERE,
			// and the base FROM reads only the `product` post type.
			/** This filter is documented in includes/indexables/class-xfacets-product-indexable.php */
			$types = (array) apply_filters( 'xfacets_indexable_product_types', array( 'product' ) );
			if ( ! in_array( 'product', $types, true ) ) {
				return 'AND 1 = 0';
			}
			$clause = "AND p.post_password = ''";
			if ( 'site' === $adapter ) {
				return $clause;
			}

			$term = get_term_by( 'slug', $language_context['provider_language'], 'language' );
			if ( ! $term instanceof WP_Term ) {
				return new WP_Error(
					'xfacets_invalid_current_catalog_language',
					__( 'The current request does not resolve to one active catalogue language.', 'xfacets' )
				);
			}

			return $clause . $wpdb->prepare(
				" AND EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} xfacets_language WHERE xfacets_language.object_id = p.ID AND xfacets_language.term_taxonomy_id = %d )",
				(int) $term->term_taxonomy_id
			);
		}

		$product_ids = xfacets_get_catalog_language_product_ids( $language, $adapter );
		if ( is_wp_error( $product_ids ) ) {
			return $product_ids;
		}
		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );

		return $product_ids ? 'AND p.ID IN (' . implode( ',', $product_ids ) . ')' : 'AND 1 = 0';
	}

	/**
	 * Resolve one search input's own fields to WordPress search descriptors: the Search Bar's
	 * list when `$facet` is null, otherwise the Search facet's list.
	 *
	 * There is no default corpus. An unconfigured or invalid list yields no descriptors, which
	 * `build_search_clauses()` turns into a clause that matches nothing.
	 *
	 * @param XFacets_Facet|null $facet Search facet, or null for the Search Bar.
	 * @return array
	 */
	public function get_search_descriptors( $facet = null ) {
		if ( null === $facet ) {
			$fields = $this->search_config_repository->get_search_bar_fields();
		} else {
			$fields = $this->search_config_repository->canonicalize_fields( $facet->get_search_fields() );
			$fields = is_wp_error( $fields ) ? array() : $fields;
		}

		return $this->to_search_descriptors( $fields, $facet );
	}

	/**
	 * Convert canonical rows to descriptors and apply the public descriptor filter.
	 *
	 * @param array              $fields Canonical field rows.
	 * @param XFacets_Facet|null $facet  Search facet, or null for the Search Bar.
	 * @return array
	 */
	private function to_search_descriptors( $fields, $facet ) {
		$descriptors = empty( $fields ) ? array() : $this->search_field_registry->to_wp_descriptors( $fields );
		if ( is_wp_error( $descriptors ) || empty( $descriptors ) ) {
			return array();
		}

		/**
		 * Filters the WordPress fallback descriptors of one search input.
		 *
		 * Runs when the WordPress fallback builds the keyword clause of the Search Bar query or of one
		 * Search facet. An empty or non-array return keeps the original descriptors; descriptor types and
		 * modes are validated again when the SQL is built, and unknown types are skipped. The managed
		 * engine uses `xfacets_search_fields` instead.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend wordpress
		 * @xfacets-surface page,rest
		 * @xfacets-source-since 0.1.0 39038d81
		 *
		 * @param array $descriptors `post_field`, `meta` or `taxonomy` descriptors with `weight` and `match`.
		 * @param array $context     `surface` (`search_bar` or `facet`), canonical `fields` and `facet`.
		 * @return array Descriptors.
		 */
		$filtered = apply_filters(
			'xfacets_wp_search_fields',
			$descriptors,
			array(
				'surface' => null === $facet ? 'search_bar' : 'facet',
				'fields'  => $fields,
				'facet'   => $facet,
			)
		);

		return is_array( $filtered ) && ! empty( $filtered ) ? array_values( $filtered ) : array_values( $descriptors );
	}

	/**
	 * Build safe SQL search clauses for post, meta, taxonomy, and attribute descriptors.
	 *
	 * Text descriptors keep the existing word search. Exact compares the whole value and Prefix
	 * its beginning, both through `LOWER()` so letter case is ignored explicitly and punctuation
	 * is kept. A descriptor with an unknown matching mode is skipped rather than widened to Text;
	 * the clauses of one input are ORed and an input without usable clauses matches nothing.
	 *
	 * @param string $facet_slug  Search facet slug.
	 * @param string $search_term Search phrase.
	 * @param array  $descriptors The input's own search descriptors.
	 * @param array  $from        SQL JOIN fragments, updated by reference.
	 * @return array
	 */
	private function build_search_clauses( $facet_slug, $search_term, $descriptors, &$from ) {
		global $wpdb;

		$search       = array();
		$post_columns = array();
		$prefix       = 'xfs_s_' . substr( md5( (string) $facet_slug ), 0, 8 );
		$strict_term  = trim( (string) $search_term );

		foreach ( array_values( $descriptors ) as $index => $descriptor ) {
			$type  = (string) ( $descriptor['type'] ?? '' );
			$match = (string) ( $descriptor['match'] ?? XFacets_Search_Field_Registry::MATCH_TEXT );
			if ( ! in_array( $match, XFacets_Search_Field_Registry::get_match_ids(), true ) ) {
				continue;
			}
			$strict = XFacets_Search_Field_Registry::MATCH_TEXT !== $match;
			if ( $strict && '' === $strict_term ) {
				continue;
			}

			if ( 'post_field' === $type ) {
				$field = (string) ( $descriptor['field'] ?? '' );
				if ( ! in_array( $field, array( 'post_title', 'post_excerpt', 'post_content' ), true ) ) {
					continue;
				}
				if ( $strict ) {
					$search[ $prefix . '_post_' . $index ] = $this->strict_clause( 'p.' . $field, $match, $strict_term );
				} else {
					$post_columns[] = $field;
				}
				continue;
			}

			if ( 'meta' === $type ) {
				$key = (string) ( $descriptor['key'] ?? '' );
				if ( '' === $key ) {
					continue;
				}

				$alias          = $prefix . '_meta_' . $index;
				$from[ $alias ] = $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $alias is a code-owned alphanumeric table alias.
					"LEFT JOIN {$wpdb->postmeta} {$alias} ON ( p.id = {$alias}.post_id AND {$alias}.meta_key = %s )",
					$key
				);
				$search[ $alias ] = $strict
					? $this->strict_clause( $alias . '.meta_value', $match, $strict_term )
					: xfacets_mysql_search_by_words( $search_term, $alias, array( 'meta_value' ) );
				continue;
			}

			if ( 'taxonomy' === $type ) {
				$taxonomy = (string) ( $descriptor['taxonomy'] ?? '' );
				if ( '' === $taxonomy ) {
					continue;
				}

				$relationship_alias          = $prefix . '_tr_' . $index;
				$taxonomy_alias              = $prefix . '_tt_' . $index;
				$term_alias                  = $prefix . '_t_' . $index;
				$from[ $relationship_alias ] = "LEFT JOIN {$wpdb->term_relationships} {$relationship_alias} ON p.id = {$relationship_alias}.object_id";
				$from[ $taxonomy_alias ]     = $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Join aliases are code-owned alphanumeric identifiers.
					"LEFT JOIN {$wpdb->term_taxonomy} {$taxonomy_alias} ON ( {$relationship_alias}.term_taxonomy_id = {$taxonomy_alias}.term_taxonomy_id AND {$taxonomy_alias}.taxonomy = %s )",
					$taxonomy
				);
				$from[ $term_alias ]   = "LEFT JOIN {$wpdb->terms} {$term_alias} ON {$taxonomy_alias}.term_id = {$term_alias}.term_id";
				$search[ $term_alias ] = $strict
					? $this->strict_clause( $term_alias . '.name', $match, $strict_term )
					: xfacets_mysql_search_by_words( $search_term, $term_alias, array( 'name' ) );
			}
		}

		if ( ! empty( $post_columns ) ) {
			array_unshift( $search, xfacets_mysql_search_by_words( $search_term, 'p', array_values( array_unique( $post_columns ) ) ) );
		}

		return empty( $search ) ? array( '0 = 1' ) : $search;
	}

	/**
	 * One case-insensitive whole-value comparison for an Exact or Prefix descriptor.
	 *
	 * @param string $column Code-owned qualified column.
	 * @param string $match  `exact` or `prefix`.
	 * @param string $term   Trimmed search phrase.
	 * @return string
	 */
	private function strict_clause( $column, $match, $term ) {
		global $wpdb;

		if ( XFacets_Search_Field_Registry::MATCH_EXACT === $match ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $column is a code-owned qualified column reference.
			return $wpdb->prepare( "LOWER( {$column} ) = LOWER( %s )", $term );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $column is a code-owned qualified column reference.
		return $wpdb->prepare( "LOWER( {$column} ) LIKE LOWER( %s )", $wpdb->esc_like( $term ) . '%' );
	}

	/**
	 * Combine base FROM/JOIN fragments with per-facet JOIN fragments, optionally omitting one facet.
	 *
	 * Dropping a facet's own JOINs alongside its WHERE clauses prevents unconstrained LEFT/INNER
	 * JOINs from creating Cartesian row explosions during per-facet aggregation queries.
	 *
	 * @param array<int|string, string>                $base_from    Base FROM and non-facet JOINs.
	 * @param array<string, array<int|string, string>> $facet_from   Per-facet JOIN fragments keyed by facet slug.
	 * @param string|null                              $exclude_slug Optional facet slug whose JOINs should be omitted.
	 *
	 * @return array<int|string, string>
	 */
	private function flatten_from_clauses( array $base_from, array $facet_from, ?string $exclude_slug = null ): array {
		$from = $base_from;
		foreach ( $facet_from as $slug => $clauses ) {
			if ( null !== $exclude_slug && $slug === $exclude_slug ) {
				continue;
			}
			$from = array_merge( $from, $clauses );
		}

		return $from;
	}

	/**
	 * Create the aggregations we need based on the inputted facets. For each facet, re-runs
	 * the base query with that facet's own filter and JOINs excluded (so its aggregation reflects
	 * every other active filter, but not itself), then asks the matching builder to turn the
	 * resulting rows into ES-like aggregation buckets. Unselected facets reuse a single base ID
	 * query instead of repeating identical catalog scans.
	 *
	 * @param XFacets_Facet[]                          $facets          Active filter form facets.
	 * @param array                                    $select          SQL `SELECT` clause fragments.
	 * @param array<int|string, string>                $base_from       Base SQL `FROM`/`JOIN` fragments.
	 * @param array<string, array<int|string, string>> $facet_from      Per-facet SQL `JOIN` fragments keyed by facet slug.
	 * @param array                                    $where           SQL `WHERE` clause fragments, keyed by facet slug.
	 * @param array                                    $where_tax       Taxonomy-style conditions, keyed by facet slug.
	 * @param array                                    $where_excluded  Product-level exclusions keyed by facet slug.
	 * @param array|null                               $all_matched_ids  Populated with the fully filtered product IDs when computed.
	 * @param bool                                     $match_variations Whether variation-level attribute/stock matching is active.
	 * @param-out array|null                           $all_matched_ids
	 *
	 * @return array Aggregation buckets shaped like an ES response, keyed by facet slug under `not_filtered`.
	 */
	private function set_aggs_from_wp_query( $facets, $select, $base_from, $facet_from, $where, $where_tax = array(), $where_excluded = array(), &$all_matched_ids = null, $match_variations = false ) {
		global $wpdb;
		$aggs = array();

		foreach ( $facets as $facet ) {
			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			if ( ! $builder ) {
				continue;
			}

			$facet_slug             = $facet->get_slug();
			$is_var_attr            = $match_variations && XFacets_Variation_Query_Helper::is_attribute_facet( $facet );
			$is_var_stock           = $match_variations && XFacets_Variation_Query_Helper::is_stock_facet( $facet );
			$sibling_state          = ( $is_var_attr || $is_var_stock )
				? XFacets_Variation_Query_Helper::collect_active_state( $facets, $facet_slug )
				: null;
			$is_constrained_by_self = isset( $facet_from[ $facet_slug ] )
				|| isset( $where[ $facet_slug ] )
				|| isset( $where_tax[ $facet_slug ] )
				|| isset( $where_excluded[ $facet_slug ] );

			if ( ! $is_constrained_by_self ) {
				if ( null === $all_matched_ids ) {
					$full_from = $this->flatten_from_clauses( $base_from, $facet_from );
					// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic base product ID query composed from pre-prepared fragments.
					$rows = $wpdb->get_results(
						implode( ' ', $select )
						. ' ' . implode( ' ', $full_from )
						. ' ' . implode( ' ', array_merge( $where, array_values( $where_excluded ) ) )
						. ( empty( $where_tax ) ? '' : ' AND ' . implode( ' AND ', $where_tax ) )
					);
					// phpcs:enable
					$all_matched_ids = empty( $rows ) ? array() : wp_list_pluck( $rows, 'id' );
				}
				$matched_ids = $all_matched_ids;
			} else {
				$scoped_from = $this->flatten_from_clauses( $base_from, $facet_from, $facet_slug );
				$facet_where = $where;
				unset( $facet_where[ $facet_slug ] );
				if ( null !== $sibling_state ) {
					$sibling_clause = XFacets_Variation_Query_Helper::build_wp_product_where(
						$sibling_state['attributes'],
						$sibling_state['need_stock']
					);
					if ( '' !== $sibling_clause ) {
						$facet_where[ XFacets_Variation_Query_Helper::FILTER_KEY ] = $sibling_clause;
					} else {
						unset( $facet_where[ XFacets_Variation_Query_Helper::FILTER_KEY ] );
					}
				}
				$facet_where_tax = $where_tax;
				unset( $facet_where_tax[ $facet_slug ] );
				$facet_where_excluded = $where_excluded;
				unset( $facet_where_excluded[ $facet_slug ] );

				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic per-facet fallback aggregation query composed from pre-prepared fragments.
				$rows = $wpdb->get_results(
					implode( ' ', $select )
					. ' ' . implode( ' ', $scoped_from )
					. ' ' . implode( ' ', array_merge( $facet_where, array_values( $facet_where_excluded ) ) )
					. ( empty( $facet_where_tax ) ? '' : ' AND ' . implode( ' AND ', $facet_where_tax ) )
				);
				// phpcs:enable
				$matched_ids = empty( $rows ) ? array() : wp_list_pluck( $rows, 'id' );
			}

			if ( empty( $matched_ids ) ) {
				continue;
			}

			if ( $is_var_attr && null !== $sibling_state && ( ! empty( $sibling_state['attributes'] ) || $sibling_state['need_stock'] ) ) {
				$aggs_buckets = XFacets_Variation_Query_Helper::get_wp_attribute_buckets(
					(string) $facet->get_source_value(),
					$matched_ids,
					$sibling_state['attributes'],
					$sibling_state['need_stock']
				);
			} elseif ( $is_var_stock && null !== $sibling_state && ! empty( $sibling_state['attributes'] ) ) {
				$aggs_buckets = XFacets_Variation_Query_Helper::get_wp_stock_buckets(
					$matched_ids,
					$sibling_state['attributes']
				);
			} else {
				$aggs_buckets = $builder->get_wp_agg_buckets( $facet, $matched_ids );
			}

			if ( ! empty( $aggs_buckets ) ) {
				$aggs['not_filtered'][ $facet_slug ]['buckets'] = $aggs_buckets;
			}
		}

		return $aggs;
	}
}

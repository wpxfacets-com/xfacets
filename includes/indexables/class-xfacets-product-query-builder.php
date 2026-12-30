<?php
/**
 * Product search/filter/aggregation query builder.
 *
 * @package XFacets/Indexables
 */

namespace XFacets\Indexables;

use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Debug\XFacets_Search_Diagnostic_Event;
use XFacets\Debug\XFacets_Search_Diagnostics;
use XFacets\Indexables\Builders\XFacets_Abstract_Facet_Builder;
use XFacets\Indexables\Builders\XFacets_Facet_Builder_Registry;
use XFacets\Indexables\Builders\XFacets_Facet_Query_Builder;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\XFacets_Variation_Query_Helper' ) ) {
	require_once __DIR__ . '/class-xfacets-variation-query-helper.php';
}

/**
 * Builds ES search/filter/aggregation requests for the Product Post Type. The read-side
 * counterpart to `XFacets_Product_Indexable` (which handles writes); both share the same ES
 * index name via `XFacets_Has_Index_Name`. Instantiated via `xfacets_factory_create_query_builder()`.
 *
 * @since 1.0.0
 */
class XFacets_Product_Query_Builder implements XFacets_Abstract_Query_Builder {

	use XFacets_Has_Index_Name;

	/** Exact keyword matches rank like a phrase match (the Text phrase clause boost). */
	const EXACT_MATCH_BOOST = 4;

	/** Prefix keyword matches rank like the Search Bar's Text `phrase_prefix` clause. */
	const PREFIX_MATCH_BOOST = 1.5;

	public $slug = 'product';

	/** @var \XFacets_Search_Config_Repository */
	private $search_config_repository;

	/** @var \XFacets_Search_Field_Registry */
	private $search_field_registry;

	/**
	 * @param object|null $search_config_repository Injectable repository for focused tests.
	 * @param object|null $search_field_registry    Injectable registry for focused tests.
	 */
	public function __construct( $search_config_repository = null, $search_field_registry = null ) {
		$this->search_config_repository = $search_config_repository ?: new \XFacets_Search_Config_Repository();
		$this->search_field_registry    = $search_field_registry ?: new \XFacets_Search_Field_Registry();
	}

	/**
	 * Assemble the generated Elasticsearch `_search` request body: pagination, sort, requested
	 * `_source` fields, and the `post_filter`/`aggs`/`query` already computed by
	 * `map_facets_to_server_req()`/`map_aggs_for_server()`.
	 *
	 * Pure: it neither applies `xfacets_search_query_dsl` nor records anything on the request, so
	 * the Query Debugger can show what a WordPress-served listing would have sent.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 *
	 * @return array
	 */
	public function generate_query_dsl_body( $req ) {

		// `?? ` does not catch an empty string, and an empty `sort` is the normal archive case —
		// `explode( '-', '' )` returns one element, so `list()` left `$order` undefined and warned
		// on every request without an explicit sort.
		list( $orderby, $order ) = array_pad( explode( '-', (string) $req->sort ), 2, '' );
		$cache_server_args       = array(
			'size' => ! empty( $req->limit ) && $req->limit > 0 ? absint( $req->limit ) : 10000,
			'from' => $req->offset,
			'sort' => $this->parse_order( $orderby, $order, $req->sort_meta_key ),
		);

		if ( isset( $req->fields ) ) {
			switch ( $req->fields ) {
				case 'ids':
					$cache_server_args['_source'] = array(
						'includes' => array(
							'post_id',
						),
					);
					break;

				case 'id=>parent':
					$cache_server_args['_source'] = array(
						'includes' => array(
							'post_id',
							'post_parent',
						),
					);
					break;

				case 'autosuggest':
					$cache_server_args['_source'] = array(
						'includes' => array(
							'post_id',
							'post_title',
							'permalink',
							'thumbnail',
							'price',
							'stock',
							'catalog_visibility',
							'post_tax',
							'search_suggest',
						),
					);
					break;
			}
		}

		if ( ! empty( $req->filter ) ) {
			$filter                           = $this->normalize_post_filter_bool( $req->filter );
			$cache_server_args['post_filter'] = $filter;
		}
		if ( $req->aggs ) {
			$cache_server_args['aggs'] = $req->aggs;
		}
		if ( ! empty( $req->query ) ) {
			$cache_server_args['query'] = $req->query;
		}
		if ( ! empty( $req->suggest ) ) {
			$cache_server_args['suggest'] = $req->suggest;
		}
		if ( ! empty( $req->track_total_hits ) ) {
			$cache_server_args['track_total_hits'] = true;
		}

		return $cache_server_args;
	}

	/**
	 * Assemble the generated body and apply the final managed-search filter to it.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 *
	 * @return array Final Query DSL body.
	 */
	public function prepare_query_dsl_body( $req ) {
		$cache_server_args = $this->generate_query_dsl_body( $req );

		// Frozen before any callback runs: a filter can mutate objects shared with the request.
		if ( class_exists( 'XFacets_Query_Debugger' ) ) {
			\XFacets_Query_Debugger::generated( $req, $cache_server_args );
		}

		/**
		 * Filters the final Elasticsearch `_search` body immediately before managed-gateway transport.
		 *
		 * Managed search only: it is not applied when the WordPress fallback serves, whatever the reason
		 * (configuration, `force-wp`, gateway or payload error). It also runs for the admin Trending
		 * verification. A non-array return keeps the generated body. The gateway still enforces its fixed
		 * target and bounded Query DSL policy. The returned body is checked against those bounds before
		 * transport: a body over the size bounds (nodes, bytes, aggregations, depth) is not sent and
		 * WordPress serves the listing with the fallback reason `query_budget`; a body outside the policy
		 * (for example a forbidden option) is not sent either. A callback can remove the
		 * catalog-visibility `post_filter`; that is unsupported.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed
		 * @xfacets-surface page,rest,admin
		 * @xfacets-source-since 0.1.1 732e6fcb
		 *
		 * @param array $cache_server_args Generated Query DSL body.
		 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Req $req Internal, mutable request object.
		 * @return array Query DSL body.
		 */
		$filtered                  = apply_filters( 'xfacets_search_query_dsl', $cache_server_args, $req );
		$final                     = is_array( $filtered ) ? $filtered : $cache_server_args;
		$req->query_dsl_body       = $final;
		$req->query_dsl_customized = $final !== $cache_server_args;
		$ranking_final             = $final;
		$ranking_generated         = $cache_server_args;
		unset( $ranking_final['aggs'], $ranking_generated['aggs'] );
		$req->query_dsl_ranking_customized = $ranking_final !== $ranking_generated;

		return $final;
	}

	/**
	 * Build `$req->filter` (an ES `post_filter` bool query) from every facet's selected/excluded
	 * values, via each facet's `XFacets_Facet_Query_Builder`. Search facets are handled
	 * separately (`map_facet_to_search_req()`) since they affect `$req->query`, not `$req->filter`.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 *
	 * @return XFacets_Cache_Server_Req
	 */
	public function map_facets_to_server_req( &$req ) {
		$filter                 = $this->get_catalog_visibility_filter();
		$has_non_search_filters = false;
		$has_search_facet       = false;

		if ( ! empty( $req->search ) ) {
			$search_fields      = is_array( $req->search_bar_fields ?? null ) ? $req->search_bar_fields : $this->get_search_fields( null );
			$req->search_fields = $search_fields;
			$this->append_search_query(
				$req,
				$this->build_search_query( $req->search, $search_fields, 'global', null )
			);
		}

		foreach ( $req->facets as $facet ) {
			if ( empty( $facet->selected_values ) && empty( $facet->selected_values_excluded ) ) {
				continue;
			}

			// Search modifies req->query, not post_filter.
			if ( $facet->get_type() === XFacets_Enum_Facet_Type::SEARCH ) {
				$has_search_facet = true;
				$this->map_facet_to_search_req( $req, $facet );
				continue;
			}

			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			if ( ! $builder ) {
				continue;
			}

			if ( ! empty( $facet->selected_values ) ) {
				$clause = $builder->build_es_filter( $facet );
				if ( ! empty( $clause ) ) {
					$filter['bool']['must'][ $facet->get_slug() ] = $clause;
					$has_non_search_filters                       = true;
				}
			}
			if ( ! empty( $facet->selected_values_excluded ) ) {
				$clause = $builder->build_es_filter_excluded( $facet );
				if ( ! empty( $clause ) ) {
					$filter['bool']['must_not'][ $facet->get_slug() ] = $clause;
					$has_non_search_filters                           = true;
				}
			}
		}

		if ( XFacets_Variation_Query_Helper::is_enabled( $req ) ) {
			$variation_state  = XFacets_Variation_Query_Helper::collect_active_state( (array) $req->facets );
			$variation_clause = XFacets_Variation_Query_Helper::build_es_product_filter(
				$variation_state['attributes'],
				$variation_state['need_stock']
			);
			if ( null !== $variation_clause ) {
				$filter['bool']['must'][ XFacets_Variation_Query_Helper::FILTER_KEY ] = $variation_clause;
				$has_non_search_filters = true;
			}
		}

		$req->filter = $filter;
		if ( isset( $req->analytics_candidate ) && $req->analytics_candidate instanceof \XFacets_Search_Analytics_Candidate ) {
			$req->analytics_candidate = $req->analytics_candidate->with_facet_context(
				$has_non_search_filters,
				$has_search_facet
			);
		}
		return $req;
	}

	/**
	 * Append the facet's own search input (see `build_search_query()`), over the fields saved on
	 * that Search facet only.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 * @param XFacets_Facet            $facet
	 *
	 * @return void
	 */
	public function map_facet_to_search_req( &$req, $facet ) {
		$search_term        = $facet->selected_values[0];
		$search_fields      = $this->get_search_fields( $facet );
		$req->search_fields = $search_fields;

		$query = $this->build_search_query( $search_term, $search_fields, 'facet', $facet );

		$this->append_search_query( $req, $query );
	}

	/**
	 * Build one search input without deciding how it combines with other search inputs.
	 *
	 * The input's fields are alternatives (`bool.should`, at least one must match):
	 *
	 * - Text fields share one analyzed group: phrase (boost 4), all terms without fuzziness
	 *   (boost 2), for the Search Bar a `phrase_prefix` (boost 1.5), and a fuzzy clause — AUTO for
	 *   the Search Bar, an edit distance of one for a Search facet.
	 * - Each Exact field adds one `term` query and each Prefix field one `prefix` query on its
	 *   normalized keyword subfield. They never join the fuzzy, stemmed, synonym-expanded or
	 *   token-level OR text clauses, so a strict field cannot admit a loose match.
	 *
	 * Weights only boost ranking. An input without valid fields matches nothing (`match_none`):
	 * an unconfigured or invalid field list never falls back to another corpus.
	 *
	 * @param string             $search_term   Search phrase.
	 * @param array              $search_fields Canonical field rows.
	 * @param string             $mode          `global` (Search Bar) or `facet`.
	 * @param XFacets_Facet|null $facet         The Search facet, or null for the Search Bar.
	 * @return array
	 */
	private function build_search_query( $search_term, $search_fields, $mode, $facet ) {
		$text_rows   = array();
		$strict_rows = array();
		foreach ( (array) $search_fields as $row ) {
			if ( \XFacets_Search_Field_Registry::MATCH_TEXT === ( $row['match'] ?? '' ) ) {
				$text_rows[] = $row;
			} else {
				$strict_rows[] = $row;
			}
		}

		$clauses    = array();
		$text_paths = $this->get_text_paths( $text_rows, $mode, $facet );
		if ( ! empty( $text_paths ) ) {
			$clauses[] = array(
				'multi_match' => array(
					'query'  => $search_term,
					'type'   => 'phrase',
					'fields' => $text_paths,
					'boost'  => 4,
				),
			);
			$clauses[] = array(
				'multi_match' => array(
					'query'     => $search_term,
					'fields'    => $text_paths,
					'boost'     => 2,
					'fuzziness' => 0,
					'operator'  => 'and',
				),
			);

			if ( 'global' === $mode ) {
				$clauses[] = array(
					'multi_match' => array(
						'query'          => $search_term,
						'type'           => 'phrase_prefix',
						'fields'         => $text_paths,
						'boost'          => 1.5,
						'max_expansions' => 50,
					),
				);
			}

			$clauses[] = array(
				'multi_match' => array(
					'fields'    => $text_paths,
					'query'     => $search_term,
					'fuzziness' => 'global' === $mode ? 'AUTO' : 1,
				),
			);
		}

		$strict_value = \XFacets_Search_Field_Registry::normalize_strict_value( $search_term );
		foreach ( $strict_rows as $row ) {
			$path = $this->search_field_registry->resolve_es_path( $row['source'] ?? '', $row['source_value'] ?? '', $row['match'] ?? '' );
			if ( is_wp_error( $path ) || '' === $strict_value ) {
				continue;
			}

			$weight = (float) ( $row['weight'] ?? 1 );
			if ( \XFacets_Search_Field_Registry::MATCH_EXACT === $row['match'] ) {
				$clauses[] = array(
					'term' => array(
						$path => array(
							'value' => $strict_value,
							'boost' => $weight * self::EXACT_MATCH_BOOST,
						),
					),
				);
			} else {
				$clauses[] = array(
					'prefix' => array(
						$path => array(
							'value'            => $strict_value,
							'case_insensitive' => true,
							'boost'            => $weight * self::PREFIX_MATCH_BOOST,
						),
					),
				);
			}
		}

		if ( empty( $clauses ) ) {
			return array( 'match_none' => new \stdClass() );
		}

		return array(
			'bool' => array(
				'should'               => $clauses,
				'minimum_should_match' => 1,
			),
		);
	}

	/**
	 * Weighted `path^weight` expressions for one input's Text fields, after the public filter.
	 *
	 * @param array              $text_rows Canonical Text rows.
	 * @param string             $mode      `global` or `facet`.
	 * @param XFacets_Facet|null $facet     The Search facet, or null for the Search Bar.
	 * @return string[]
	 */
	private function get_text_paths( $text_rows, $mode, $facet ) {
		if ( empty( $text_rows ) ) {
			return array();
		}

		$paths = $this->search_field_registry->to_es_fields( $text_rows );
		if ( is_wp_error( $paths ) || empty( $paths ) ) {
			return array();
		}

		/**
		 * Filters the weighted Text paths of one search input in managed queries.
		 *
		 * Runs when the managed query builder handles the Search Bar keyword or one Search facet. Exact
		 * and Prefix fields are not part of this list and cannot be added through it. An empty or
		 * non-array return keeps the original paths. The WordPress fallback uses
		 * `xfacets_wp_search_fields` instead.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend managed
		 * @xfacets-surface page,rest,admin
		 * @xfacets-source-since 1.0.0 bd2cc1ae
		 *
		 * @param string[] $paths `path^weight` expressions for the input's Text fields.
		 * @param \XFacets\Models\Facets\XFacets_Facet|null $facet The Search facet, or null for the Search Bar.
		 * @param array $context `surface` (`search_bar` or `facet`) and canonical `fields`.
		 * @return string[] `path^weight` expressions.
		 */
		$filtered = apply_filters(
			'xfacets_search_fields',
			array_values( $paths ),
			$facet,
			array(
				'surface' => 'global' === $mode ? 'search_bar' : 'facet',
				'fields'  => $text_rows,
			)
		);

		return is_array( $filtered ) && ! empty( $filtered ) ? array_values( $filtered ) : array_values( $paths );
	}

	/**
	 * Combine independent search inputs with AND semantics.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 * @param array                    $query
	 * @return void
	 */
	private function append_search_query( &$req, $query ) {
		if ( empty( $req->query ) ) {
			$req->query = $query;
			return;
		}

		if ( isset( $req->query['bool']['must'] ) && is_array( $req->query['bool']['must'] ) ) {
			$req->query['bool']['must'][] = $query;
			return;
		}

		$req->query = array(
			'bool' => array(
				'must' => array( $req->query, $query ),
			),
		);
	}

	/**
	 * Build the WooCommerce catalog visibility predicate shared by hits and aggregations.
	 *
	 * @return array Elasticsearch bool post-filter.
	 */
	public function get_catalog_visibility_filter() {
		$excluded_slugs = array( 'exclude-from-catalog', 'exclude-from-search' );

		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$excluded_slugs[] = 'outofstock';
		}

		return array(
			'bool' => array(
				'must'     => array(
					'__catalog_status' => array(
						'term' => array( 'post_status' => 'publish' ),
					),
				),
				'must_not' => array(
					'__catalog_visibility' => array(
						'terms' => array( 'post_tax.product_visibility.slug' => $excluded_slugs ),
					),
				),
			),
		);
	}

	/**
	 * Return the catalog predicate in the list form Elasticsearch expects on the wire.
	 *
	 * The keyed form returned by `get_catalog_visibility_filter()` is retained internally so
	 * facet clauses can be removed by slug. Read-only endpoints use this normalized variant in
	 * global aggregations and must share the exact same visibility rules as product hits.
	 *
	 * @return array
	 */
	public function get_catalog_visibility_filter_for_server() {
		return $this->normalize_post_filter_bool( $this->get_catalog_visibility_filter() );
	}

	/**
	 * Canonical fields of one search input: the Search Bar's own list (`$facet` null) or the
	 * Search facet's own list.
	 *
	 * There is no shared or default fallback. A facet saved before it owned fields, or a stored
	 * list that no longer validates, yields an empty list, which `build_search_query()` turns
	 * into a query that matches nothing.
	 *
	 * @param XFacets_Facet|null $facet
	 *
	 * @return array
	 */
	public function get_search_fields( $facet ) {
		if ( null === $facet ) {
			return $this->search_config_repository->get_search_bar_fields();
		}

		$fields = $this->search_config_repository->canonicalize_fields( $facet->get_search_fields() );

		return is_wp_error( $fields ) ? array() : $fields;
	}

	/**
	 * Tell ES what aggregations we need based on the inputted facets. Builds one top-level
	 * `not_filtered` aggregation (counts against the full filter, used as a fallback/baseline),
	 * plus one aggregation per facet that has selected values, each computed with that facet's
	 * own filter excluded — so a facet's term counts reflect every other active filter, but
	 * selecting one of its own values never zeroes out its other options.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 *
	 * @return XFacets_Cache_Server_Req
	 */
	public function map_aggs_for_server( &$req ) {
		$aggs              = array();
		$aggs_not_filtered = array();
		$match_variations  = XFacets_Variation_Query_Helper::is_enabled( $req );
		$full_var_state    = $match_variations ? XFacets_Variation_Query_Helper::collect_active_state( (array) $req->facets ) : null;

		foreach ( $req->facets as $facet ) {
			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			if ( ! $builder ) {
				continue;
			}
			$slug            = $facet->get_slug();
			$has_own_filter  = ! empty( $facet->selected_values ) || ! empty( $facet->selected_values_excluded );

			// When variation matching is enabled, compute variation-aware aggs on unselected attribute/stock
			// facets under `not_filtered` (selected facets get their own scoped agg right below, avoiding
			// duplicate heavy nested aggregations in the same query budget).
			if ( $match_variations && ! $has_own_filter && null !== $full_var_state ) {
				if ( XFacets_Variation_Query_Helper::is_attribute_facet( $facet ) ) {
					$var_aggs = XFacets_Variation_Query_Helper::build_es_attribute_aggs(
						$facet,
						$full_var_state['attributes'],
						$full_var_state['need_stock']
					);
					if ( null !== $var_aggs ) {
						foreach ( $var_aggs as $agg_name => $agg_body ) {
							$aggs_not_filtered['aggs'][ $agg_name ] = $agg_body;
						}
						continue;
					}
				} elseif ( XFacets_Variation_Query_Helper::is_stock_facet( $facet ) ) {
					$stock_agg = XFacets_Variation_Query_Helper::build_es_stock_agg( $full_var_state['attributes'] );
					if ( null !== $stock_agg ) {
						$aggs_not_filtered['aggs'][ $slug ] = $stock_agg;
						continue;
					}
				}
			} elseif ( $match_variations && $has_own_filter && ( XFacets_Variation_Query_Helper::is_attribute_facet( $facet ) || XFacets_Variation_Query_Helper::is_stock_facet( $facet ) ) ) {
				// Selected variation-scoped facets read `$aggs[$slug][$slug]` exclusively.
				continue;
			}

			$aggregation = $this->facet_aggregation( $builder, $facet );
			if ( null === $aggregation ) {
				continue;
			}
			$aggs_not_filtered['aggs'][ $slug ] = $aggregation;
		}

		$aggs_not_filtered['filter'] = empty( $req->filter )
			? array( 'match_all' => new \stdClass() )
			: $this->normalize_post_filter_bool( $req->filter );

		$aggs['not_filtered'] = $aggs_not_filtered;

		// Per-facet agg: excludes the facet's own filter so counts stay accurate.
		foreach ( $req->facets as $facet ) {
			if ( empty( $facet->selected_values ) && empty( $facet->selected_values_excluded ) ) {
				continue;
			}

			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			if ( ! $builder ) {
				continue;
			}

			$slug   = $facet->get_slug();
			$filter = $req->filter;
			unset( $filter['bool']['must'][ $slug ] );
			unset( $filter['bool']['must_not'][ $slug ] );

			$sub_aggs = null;
			if ( $match_variations && ( XFacets_Variation_Query_Helper::is_attribute_facet( $facet ) || XFacets_Variation_Query_Helper::is_stock_facet( $facet ) ) ) {
				// Rebuild the variation clause without this facet's own attribute/stock selection.
				$sibling_state  = XFacets_Variation_Query_Helper::collect_active_state( (array) $req->facets, $slug );
				$sibling_clause = XFacets_Variation_Query_Helper::build_es_product_filter(
					$sibling_state['attributes'],
					$sibling_state['need_stock']
				);
				if ( null !== $sibling_clause ) {
					$filter['bool']['must'][ XFacets_Variation_Query_Helper::FILTER_KEY ] = $sibling_clause;
				} else {
					unset( $filter['bool']['must'][ XFacets_Variation_Query_Helper::FILTER_KEY ] );
				}

				if ( XFacets_Variation_Query_Helper::is_attribute_facet( $facet ) ) {
					$sub_aggs = XFacets_Variation_Query_Helper::build_es_attribute_aggs(
						$facet,
						$sibling_state['attributes'],
						$sibling_state['need_stock']
					);
				} elseif ( XFacets_Variation_Query_Helper::is_stock_facet( $facet ) ) {
					$stock_agg = XFacets_Variation_Query_Helper::build_es_stock_agg( $sibling_state['attributes'] );
					if ( null !== $stock_agg ) {
						$sub_aggs = array( $slug => $stock_agg );
					}
				}
			}

			if ( null === $sub_aggs ) {
				$aggregation = $this->facet_aggregation( $builder, $facet );
				if ( null === $aggregation ) {
					continue;
				}
				$sub_aggs = array( $slug => $aggregation );
			}

			// One sub-aggregation scope per wrapper: only `aggs[slug][slug]` is read back, so carrying the
			// previous facets' aggregations along (as this loop once did) only cost DSL budget.
			$aggs[ $slug ] = array(
				'filter' => ( empty( $filter['bool']['must'] ) && empty( $filter['bool']['must_not'] ) )
					? array( 'match_all' => new \stdClass() )
					: $this->normalize_post_filter_bool( $filter ),
				'aggs'   => $sub_aggs,
			);
		}

		if ( isset( $req->analytics_candidate ) && $req->analytics_candidate instanceof \XFacets_Search_Analytics_Candidate ) {
			$eligible = ( new \XFacets_Search_Analytics_Policy() )->check( $req->analytics_candidate );
			if ( ! is_wp_error( $eligible ) ) {
				$req->track_total_hits = true;
				if ( $req->analytics_candidate->has_non_search_filters() ) {
					$aggs[ XFacets_Cache_Server_Res::ANALYTICS_KEYWORD_SCOPE_AGG ] = array(
						'filter' => $this->normalize_post_filter_bool( $this->get_catalog_visibility_filter() ),
					);
				}
			}
		}

		$req->aggs = $aggs;
		return $req;
	}

	/**
	 * One facet's aggregation body: the builder's own (`get_es_aggregation()`, for example the
	 * contextual facet's `filters` over child branches), else the terms aggregation on its field.
	 * `null` when the facet aggregates nothing.
	 *
	 * @param XFacets_Facet_Query_Builder $builder
	 * @param XFacets_Facet               $facet
	 *
	 * @return array|null
	 */
	private function facet_aggregation( $builder, $facet ) {
		if ( $builder instanceof XFacets_Abstract_Facet_Builder ) {
			$aggregation = $builder->get_es_aggregation( $facet );
			if ( null !== $aggregation ) {
				return $aggregation;
			}
		}
		$field = $builder->get_es_agg_field( $facet );

		return $field ? array( 'terms' => $this->terms_aggregation( $builder, $facet, $field ) ) : null;
	}

	/**
	 * Map builder-specific aggregation results (internal bucket keys) back to the slug buckets
	 * hydration reads, once, right after a successful transport. Both places a facet's result can
	 * be: `not_filtered.<slug>` and `<slug>.<slug>`.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 * @param XFacets_Cache_Server_Res $res
	 *
	 * @return void
	 */
	public function remap_es_buckets( $req, $res ) {
		$match_variations = XFacets_Variation_Query_Helper::is_enabled( $req );
		foreach ( (array) $req->facets as $facet ) {
			if ( ! $facet instanceof XFacets_Facet ) {
				continue;
			}
			$slug = $facet->get_slug();
			if ( $match_variations ) {
				if ( isset( $res->aggregations['not_filtered'] ) && is_array( $res->aggregations['not_filtered'] ) ) {
					XFacets_Variation_Query_Helper::remap_es_container( $facet, $res->aggregations['not_filtered'] );
				}
				if ( isset( $res->aggregations[ $slug ] ) && is_array( $res->aggregations[ $slug ] ) ) {
					XFacets_Variation_Query_Helper::remap_es_container( $facet, $res->aggregations[ $slug ] );
				}
			}
			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			if ( ! $builder || ! method_exists( $builder, 'remap_es_buckets' ) ) {
				continue;
			}
			if ( isset( $res->aggregations['not_filtered'][ $slug ] ) ) {
				$res->aggregations['not_filtered'][ $slug ] = $builder->remap_es_buckets( $facet, $res->aggregations['not_filtered'][ $slug ] );
			}
			if ( isset( $res->aggregations[ $slug ][ $slug ] ) ) {
				$res->aggregations[ $slug ][ $slug ] = $builder->remap_es_buckets( $facet, $res->aggregations[ $slug ][ $slug ] );
			}
		}
	}

	/**
	 * One facet's terms aggregation: its field, the gateway's maximum size, and any options its
	 * builder adds (a specification facet keeps only its parent's child values).
	 *
	 * @param XFacets_Facet_Query_Builder $builder
	 * @param XFacets_Facet               $facet
	 * @param string                      $field
	 *
	 * @return array
	 */
	private function terms_aggregation( $builder, $facet, $field ) {
		$options = $builder instanceof XFacets_Abstract_Facet_Builder
			? $builder->get_es_agg_options( $facet )
			: array();

		return array(
			'size'  => 1000,
			'field' => $field,
		) + $options;
	}

	/**
	 * ES requires bool clauses to be arrays of objects, not associative arrays. Re-indexes
	 * `must`/`must_not` (which callers key by facet slug, to support targeted `unset()`)
	 * into plain numeric arrays before the filter is sent to Elasticsearch.
	 *
	 * @param array $filter
	 *
	 * @return array
	 */
	private function normalize_post_filter_bool( $filter ) {
		if ( ! empty( $filter['bool'] ) ) {
			if ( ! empty( $filter['bool']['must'] ) ) {
				$filter['bool']['must'] = array_values( $filter['bool']['must'] );
			}
			if ( ! empty( $filter['bool']['must_not'] ) ) {
				$filter['bool']['must_not'] = array_values( $filter['bool']['must_not'] );
			}
		}
		return $filter;
	}

	/**
	 * Map a `<orderby>-<order>` sort pair to an ES `sort` clause. `'rand'` and an empty
	 * `$orderby` both mean "no explicit sort" (relevance/index order).
	 *
	 * @param string      $orderby  e.g. `relevance`, `price`, `date`, `meta_value`, `meta_value_num`.
	 * @param string      $order    `asc` or `desc`.
	 * @param string|null $meta_key Required when `$orderby` is `meta_value`/`meta_value_num`.
	 *
	 * @return array
	 */
	private function parse_order( $orderby, $order, $meta_key ) {
		$sort = array();

		if ( ! empty( $orderby ) && 'rand' !== $orderby ) {
			if ( 'relevance' === $orderby ) {
				$sort[] = array(
					'_score' => array(
						'order' => $order,
					),
				);
			} elseif ( 'price' === $orderby ) {
				$sort[] = array(
					'price.current' => array(
						'order' => $order,
					),
				);
			} elseif ( in_array( $orderby, array( 'date', 'published', 'latest' ), true ) ) {
				$sort[] = array(
					'post_date' => array(
						'order' => $order,
					),
				);
			} elseif ( 'type' === $orderby ) {
				$sort[] = array(
					'post_type.raw' => array(
						'order' => $order,
					),
				);
			} elseif ( 'modified' === $orderby ) {
				$sort[] = array(
					'post_modified' => array(
						'order' => $order,
					),
				);
			} elseif ( 'name' === $orderby ) {
				$sort[] = array(
					'post_' . $orderby . '.raw' => array(
						'order' => $order,
					),
				);
			} elseif ( 'title' === $orderby ) {
				$sort[] = array(
					'post_' . $orderby . '.sortable' => array(
						'order' => $order,
					),
				);
			} elseif ( 'meta_value' === $orderby ) {
				if ( ! empty( $meta_key ) ) {
					$sort[] = array(
						'meta.' . $meta_key . '.raw' => array(
							'order' => $order,
						),
					);
				}
			} elseif ( 'meta_value_num' === $orderby ) {
				if ( ! empty( $meta_key ) ) {
					$sort[] = array(
						// `.double` so numeric sort respects decimals instead of truncating.
						'meta.' . $meta_key . '.double' => array(
							'order' => $order,
						),
					);
				}
			} else {
				$sort[] = array(
					$orderby => array(
						'order' => $order,
					),
				);
			}
		}

		return $sort;
	}

	/**
	 * Execute the final Query DSL product-search request through the managed gateway boundary.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 * @param string|null              $diagnostic_id Request-scoped Query Monitor correlation.
	 *
	 * @return \WP_Error|\XFacets\Models\CacheServers\XFacets_Cache_Server_Res|\XFacets\Models\XFacets_Submitted_Listing
	 */
	public function query( $req, $diagnostic_id = null ) {
		$diagnostics = XFacets_Search_Diagnostics::instance();
		$this->prepare_query_dsl_body( $req );
		$enabled     = null !== $diagnostic_id && $diagnostics->is_enabled();
		$observation = array();
		$observer    = null;
		if ( $enabled ) {
			$summary                         = self::describe_request( $req );
			$summary['query_dsl_customized'] = ! empty( $req->query_dsl_customized );
			$diagnostics->set_request_summary( $diagnostic_id, $summary );
			$observer = static function ( string $event, array $data ) use ( &$observation ): void {
				if ( 'sent' === $event ) {
					$observation['sent']               = true;
					$observation['request_body_bytes'] = strlen( (string) ( $data['body'] ?? '' ) );
				} elseif ( 'received' === $event ) {
					$observation['http_status'] = (int) ( $data['status'] ?? 0 );
					$observation['body_bytes']  = (int) ( $data['response_bytes'] ?? 0 );
				} elseif ( 'accepted' === $event ) {
					$observation['took_ms']           = $data['took'];
					$observation['timed_out']         = $data['timed_out'];
					$observation['hits_total']        = $data['hits_total'];
					$observation['hits_relation']     = $data['hits_relation'];
					$observation['aggregation_count'] = $data['aggregation_count'];
				}
			};
		}
		$started  = $enabled ? XFacets_Search_Diagnostics::now() : 0.0;
		$client   = $enabled ? xfacets()->gateway_client : null;
		$previous = $enabled ? $client->observe_search( $observer ) : null;
		try {
			$res = xfacets()->product_transport->search( $req );
		} finally {
			if ( $enabled ) {
				$client->observe_search( $previous );
			}
		}
		if ( $enabled ) {
			$summary['managed_request_sent'] = ! empty( $observation['sent'] );
			$summary['request_body_bytes']   = (int) ( $observation['request_body_bytes'] ?? 0 );
			$diagnostics->set_request_summary( $diagnostic_id, $summary );
			$observation['duration_ms'] = ( XFacets_Search_Diagnostics::now() - $started ) * 1000;
			$observation['url']         = '/api/v1/search';
			if ( is_wp_error( $res ) ) {
				$observation['failure'] = XFacets_Search_Diagnostic_Event::FALLBACK_TRANSPORT_ERROR;
				if ( class_exists( 'XFacets_Query_DSL_Budget' ) && \XFacets_Query_DSL_Budget::ERROR_CODE === $res->get_error_code() ) {
					$observation['failure'] = XFacets_Search_Diagnostic_Event::FALLBACK_QUERY_BUDGET;
				} elseif ( 200 === ( $observation['http_status'] ?? 0 ) ) {
					$observation['failure'] = XFacets_Search_Diagnostic_Event::FALLBACK_PAYLOAD_ERROR;
				} elseif ( 0 < ( $observation['http_status'] ?? 0 ) ) {
					$observation['failure'] = XFacets_Search_Diagnostic_Event::FALLBACK_HTTP_ERROR;
				}
				if ( XFacets_Search_Diagnostic_Event::FALLBACK_QUERY_BUDGET !== $observation['failure'] ) {
					// A query refused by the budget was never sent: not an error, so no incident.
					$observation['error'] = array(
						'code'    => $res->get_error_code(),
						'message' => $res->get_error_message(),
					);
				}
			}
			$diagnostics->record_elasticsearch( $diagnostic_id, $observation );
		}

		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( $res instanceof XFacets_Cache_Server_Res ) {
			$this->remap_es_buckets( $req, $res );
		} elseif ( $res instanceof \XFacets\Models\XFacets_Submitted_Listing ) {
			$this->remap_es_buckets( $req, $res->lexical_facets );
		}
		return $res;
	}

	/**
	 * Reduce a request to the handful of values that identify it in a diagnostics panel.
	 *
	 * Only built when diagnostics are enabled: walking every facet to collect slugs and
	 * selected values is real work, and an anonymous shop visitor must not pay for it.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 *
	 * @return array
	 */
	public static function describe_request( $req ) {
		$limit  = (int) $req->limit;
		$offset = (int) $req->offset;

		$slugs    = array();
		$selected = array();
		$active   = 0;

		foreach ( $req->facets as $facet ) {
			if ( ! is_object( $facet ) || ! method_exists( $facet, 'get_slug' ) ) {
				continue;
			}

			$slug    = (string) $facet->get_slug();
			$slugs[] = $slug;

			$values   = (array) $facet->selected_values;
			$excluded = (array) $facet->selected_values_excluded;

			if ( ! $values && ! $excluded ) {
				continue;
			}

			++$active;

			$pairs = array();
			foreach ( $values as $value ) {
				if ( is_scalar( $value ) ) {
					$pairs[] = (string) $value;
				}
			}
			foreach ( $excluded as $value ) {
				if ( is_scalar( $value ) ) {
					$pairs[] = '-' . (string) $value;
				}
			}

			$selected[] = $slug . ': ' . implode( ', ', $pairs );
		}

		$search = (string) ( $req->search ?? '' );

		return array(
			'page'               => $limit > 0 ? (int) floor( $offset / $limit ) + 1 : 1,
			'offset'             => $offset,
			'limit'              => $limit,
			'sort'               => (string) $req->sort,
			'facet_count'        => $active,
			'facet_slugs'        => implode( ', ', $slugs ),
			'facet_values'       => implode( ' · ', $selected ),
			'search_term'        => $search,
			'search_term_length' => strlen( $search ),
			'force_wp'           => ! empty( $req->force_wp ),
		);
	}
}

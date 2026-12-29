<?php
/**
 * Product query request DTO.
 *
 * @package XFacets/Models/CacheServers
 */

namespace XFacets\Models\CacheServers;

use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Describes a product search/filter request, built by `XFacets_Page_Facets` from the current
 * URL and passed to `XFacets_Product_Query_Builder::query()` (via `XFacets_Products_Datastore`)
 * to build the actual Elasticsearch query.
 *
 * `$aggs`, `$filter`, and `$query` start empty and are filled in by the query builder itself —
 * callers only need to set the request-level properties above them.
 *
 * @since 1.0.0
 */
class XFacets_Cache_Server_Req {

	/**
	 * When true, bypass Elasticsearch and fall back to a regular `WP_Query`.
	 *
	 * @var bool
	 */
	public $force_wp = false;

	/**
	 * When true, require one visible purchasable variation to satisfy selected product attributes
	 * and stock status together on variable products. Null falls back to the saved plugin setting.
	 *
	 * @var bool|null
	 */
	public $match_variations = null;

	/**
	 * Pagination offset (number of products to skip).
	 *
	 * @var int
	 */
	public $offset = 0;

	/**
	 * Max number of products to return.
	 *
	 * @var int
	 */
	public $limit = 20;

	/**
	 * Sort order, e.g. `author-asc`, `price-asc`, `date-desc`.
	 *
	 * @var string
	 */
	public $sort = 'author-asc';

	/**
	 * Meta key to sort by, when `$sort` refers to a meta-field sort.
	 *
	 * @var string|null
	 */
	public $sort_meta_key = null;

	/**
	 * Global catalog search term from the reserved `xfacets_q` request parameter.
	 *
	 * Saved Search facets remain in `$facets`; keeping the two inputs separate lets the query
	 * builder combine them with AND semantics instead of one search overwriting the other.
	 *
	 * @var string|null
	 */
	public $search = null;

	/** @var string|null Server-selected global text for the explicit local listing composition. */
	public $submitted_search = null;

	/** @var bool Whether this listing attempted the opt-in submitted operation; never a URL flag. */
	public bool $submitted_search_attempted = false;

	/**
	 * All UI facets for the current page — needed so the query builder can compute
	 * aggregations for each one, not just the ones the user has filtered by.
	 *
	 * @var XFacets_Facet[]
	 */
	public $facets = array();

	/**
	 * Restrict results to a single product SKU, or null for no restriction.
	 *
	 * @var string|null
	 */
	public $sku = null;

	/**
	 * Catalog visibility to filter by (WooCommerce `visibility` taxonomy term).
	 *
	 * @var string
	 */
	public $visibility = 'visible';

	/**
	 * Which fields Elasticsearch should return, e.g. `'ids'` for an ID-only query, or null for the default.
	 *
	 * @var string|null
	 */
	public $fields = null;

	/**
	 * Elasticsearch aggregations to request, built by the query builder from `$facets`.
	 *
	 * @var array
	 */
	public $aggs = array();

	/**
	 * Elasticsearch `post_filter` bool query, built by the query builder from selected facet values.
	 *
	 * @var array
	 */
	public $filter = array();

	/**
	 * Elasticsearch `query` clause (e.g. `multi_match` for `$search`), built by the query builder.
	 *
	 * @var array
	 */
	public $query = array();

	/**
	 * Optional Elasticsearch suggest clauses attached by read-only catalog endpoints.
	 *
	 * @var array
	 */
	public $suggest = array();

	/**
	 * Ask Elasticsearch for an exact total even when the result set exceeds its default threshold.
	 *
	 * @var bool
	 */
	public $track_total_hits = false;

	/**
	 * Canonical fields of the most recently applied search input, exposed for query diagnostics.
	 *
	 * Both Elasticsearch and the WP fallback store the canonical `source`, `source_value`,
	 * `weight` and `match` rows here.
	 *
	 * @var array
	 */
	public $search_fields = array();

	/**
	 * Canonical Search Bar fields to use for `$search` instead of the saved configuration.
	 *
	 * Set only by the Search Bar admin save, which verifies Trending queries against the fields
	 * being submitted before they are stored. Null means "use the saved Search Bar fields".
	 *
	 * @var array|null
	 */
	public $search_bar_fields = null;

	/**
	 * Internal Search Analytics context for one deliberate full-page search commit.
	 *
	 * Never serialized to Elasticsearch or a public response. The query builder replaces the
	 * preliminary candidate with an immutable copy carrying the facet clauses it actually added.
	 *
	 * @var \XFacets_Search_Analytics_Candidate|null
	 */
	public $analytics_candidate = null;

	/** Final post-hook `_search` body, prepared once and reused by diagnostics and transport. */
	public array $query_dsl_body = array();

	/** Whether the final public Query DSL filter changed the generated standard body. */
	public bool $query_dsl_customized = false;

	/** Whether the final hook changed hit/ranking semantics rather than only lexical aggregations. */
	public bool $query_dsl_ranking_customized = false;

	/** Request-scoped debugger correlation, never transported. */
	public string $debugger_id = '';

	/**
	 * Whether a Query DSL budget refusal of this request is added to the admin budget log.
	 *
	 * True for storefront and REST listings. Read-only diagnostic callers that only report the
	 * outcome (the site MCP facet counts) set it to false, so asking leaves no record behind.
	 */
	public bool $record_budget_log = true;
}

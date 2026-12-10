<?php
/**
 * Product query response DTO.
 *
 * @package XFacets/Models/CacheServers
 */

namespace XFacets\Models\CacheServers;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps a managed-gateway (or WP_Query fallback) product search response consumed by
 * `XFacets_Page_Facets` and `XFacets_Search_Page_Controller`.
 *
 * @since 1.0.0
 */
class XFacets_Cache_Server_Res {

	const ANALYTICS_KEYWORD_SCOPE_AGG = '__xfacets_analytics_keyword_scope';

	/**
	 * Total number of matching products (see `$count_rel` for whether this is exact).
	 *
	 * @var int
	 */
	public $count = 0;

	/** @var array|null Validated lexical submitted metadata only; never a hybrid window. */
	public ?array $submitted_search = null;

	/** @var int|null Actual final lexical slice offset when submitted metadata is present. */
	public ?int $submitted_search_offset = null;

	/** Request-scoped debugger correlation, never public without authorization. */
	public string $debugger_id = '';

	/**
	 * Matching products for the current page, each an array with (at least) a `post_id` key.
	 *
	 * @var array
	 */
	public array $items = array();

	/**
	 * Whether `$count` is exact (`'eq'`) or a lower bound (`'gte'`) — mirrors Elasticsearch's
	 * `hits.total.relation`.
	 *
	 * @var string
	 */
	public string $count_rel = '';

	/**
	 * Facet aggregation buckets, keyed by facet slug, used to populate term counts.
	 *
	 * @var array
	 */
	public array $aggregations = array();

	/**
	 * Raw Elasticsearch suggest sections. Consumers must map these to public primitives.
	 *
	 * @var array
	 */
	public array $suggestions = array();

	/**
	 * Set when Elasticsearch answered 2xx with a body that does not describe a search result:
	 * a top-level `error`, unparseable JSON, or no `hits` section at all.
	 *
	 * Reported rather than thrown so the decision stays with the caller. The datastore treats
	 * it as a reason to fall back to SQL; the autosuggest REST endpoint and the admin verifier
	 * have no fallback to offer and keep behaving as they did — an empty result set rather
	 * than a hard error in the storefront search bar.
	 *
	 * An empty result set is NOT a payload error: `hits.hits: []` with `hits.total.value: 0`
	 * is a perfectly valid answer and leaves this empty.
	 *
	 * @var string One of the `es_payload_error` sub-reasons, or '' when the payload was valid.
	 */
	public string $payload_error = '';

	/** True only for a validated 2xx managed-search payload; every WP fallback leaves it false. */
	public bool $managed_transport = false;

	/** Internal product transport origin: `gateway`, or empty for WordPress fallback. */
	public string $product_transport = '';

	/** True only when `hits.total` is an exact, validated object requested with track_total_hits. */
	public bool $analytics_exact_total = false;

	/** Reserved aggregation count removed from the public/facet aggregation collection. */
	public ?int $analytics_keyword_scope_count = null;

	/** @var \XFacets_Search_Analytics_Candidate|null Internal request context; never serialized. */
	public $analytics_candidate = null;

	/** Exact managed product index used for this result; never serialized to storefront output. */
	public string $analytics_product_index = '';

	/**
	 * Engine that produced this result, set by `XFacets_Products_Datastore`: `managed` or
	 * `wordpress`. Internal; empty when the result did not come from the datastore.
	 *
	 * @var string
	 */
	public string $search_engine = '';

	/**
	 * Why the WordPress fallback served, as an `XFacets_Search_Diagnostic_Event::FALLBACK_*` value
	 * (`none` for managed results). Set by the datastore whether or not diagnostics are recorded.
	 *
	 * @var string
	 */
	public string $search_fallback_reason = '';

	/**
	 * Canonical catalogue language the engine that produced this result resolved and searched
	 * with, captured where it resolved it. Internal; '' when that engine had none.
	 *
	 * @var string
	 */
	public string $search_language = '';

	/**
	 * Catalogue locale of `$search_language`, captured with it. Internal; '' when unavailable.
	 *
	 * @var string
	 */
	public string $search_locale = '';
}

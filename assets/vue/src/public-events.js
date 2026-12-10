// Native DOM events for integrations (quick view, lazy images, analytics tags, custom counters).
//
// Unlike the legacy jQuery names in `enums/events.js`, these are plain `CustomEvent`s, so
// `document.addEventListener()` receives them. Each is dispatched on every `.xfacets-search-results`
// element with `bubbles: true`, `cancelable: false` and `composed: false`; a listener on `document`
// therefore hears one event per results container and can deduplicate on `detail.requestId` when
// its effect belongs to the listing rather than to a container. `detail` is a frozen object of
// scalars, built once per result: a listener that starts another search cannot change what the
// next container receives. The values are what the browser requested, not what the server may
// have changed through `xfacets_page_request`; use the PHP action `xfacets_after_product_search`
// for executed server metadata.
import { SOURCES } from './facet-usage/classifier.js'

/** Sort tokens the server accepts (`xfacets_get_requested_sort()`); anything else reads as `relevance`. */
const SORTS = Object.freeze( [
	'relevance', 'relevance-asc', 'relevance-desc', 'price', 'price-asc', 'price-desc', 'published',
	'published-asc', 'published-desc', 'latest', 'latest-asc', 'latest-desc', 'menu_order',
	'popularity', 'rating', 'date',
] )

export const PublicEvents = Object.freeze( {
	/**
	 * Fired on every `.xfacets-search-results` element after a successful search replaced the
	 * product grid HTML and Vue re-rendered the facets. The inactive submitted-hybrid bridge
	 * omits this exact-count event because its catalogue count is unknown; the existing jQuery
	 * search-complete signal still fires after replacement. Ordinary lexical behavior is unchanged.
	 *
	 * Fires for refinements, sorting, paging, Back/Forward and Clear all, including searches with
	 * zero matches. On page load it fires once, after the first Vue render, with `source`
	 * `hydration` and `requestId` 0 — unless the page needs a follow-up search to complete its
	 * facets, in which case that search's update is the first event, or a newer search started
	 * first. A response superseded by a newer search fires nothing, also when it is superseded
	 * while Vue renders. Bubbles to `document`; not cancelable.
	 *
	 * @xfacets-event xfacets:results-updated
	 * @xfacets-kind dom-event
	 * @since 0.1.18
	 * @xfacets-stability public
	 * @property {number} detail.contract Always 1.
	 * @property {number} detail.requestId Per-page search sequence number; 0 for the page-load notification.
	 * @property {string} detail.source `hydration`, `manual`, `search`, `sort`, `page`, `popstate`, `clear_all` or `programmatic`.
	 * @property {number} detail.count Matching products the response reported, a nonnegative integer.
	 * @property {number} detail.page Requested page, a positive integer.
	 * @property {number} detail.perPage Requested page size; -1 would mean every product.
	 * @property {string} detail.sort Requested sort token, for example `price-asc`; an unsupported token reads as `relevance`.
	 * @xfacets-limit Client request metadata: server-side changes made through `xfacets_page_request` are not reflected.
	 * @xfacets-limit One event per results container; deduplicate on `requestId` for once-per-listing effects.
	 * @xfacets-limit No search text, selections, URL, product or customer identifiers.
	 */
	RESULTS_UPDATED: 'xfacets:results-updated',
	/**
	 * Fired on every `.xfacets-search-results` element when a current search failed, after the
	 * existing error message. The previous product grid stays in place and no
	 * `xfacets:results-updated` follows.
	 *
	 * Also fires, with `request_failed`, when a successful response carried no usable results
	 * fragment, because the grid was not replaced. A failure superseded by a newer search fires
	 * nothing. Bubbles to `document`; not cancelable.
	 *
	 * @xfacets-event xfacets:search-failed
	 * @xfacets-kind dom-event
	 * @since 0.1.18
	 * @xfacets-stability public
	 * @property {number} detail.contract Always 1.
	 * @property {number} detail.requestId Per-page search sequence number.
	 * @property {string} detail.source `manual`, `search`, `sort`, `page`, `popstate`, `clear_all`, `hydration` or `programmatic`.
	 * @property {string} detail.code Machine reason, for example `rate_limited` or `search_unavailable`; `request_failed` otherwise.
	 * @property {number} detail.retryAfter Seconds the server asked to wait, a nonnegative integer; 0 when none.
	 * @xfacets-limit No error text or response body.
	 * @xfacets-limit A response that cannot be read at all (no facets object) rejects the search before any event, as the legacy signal does not fire either.
	 */
	SEARCH_FAILED: 'xfacets:search-failed',
} )

/**
 * @param {*} value
 * @returns {number} A finite integer, or 0.
 */
function integer( value ) {
	const number = Number( value )

	return Number.isFinite( number ) ? Math.trunc( number ) : 0
}

/**
 * The client request a search was sent with, captured when it starts.
 *
 * @param {Object} request
 * @param {number} request.requestId
 * @param {string} request.source
 * @param {*} request.page
 * @param {*} request.limit
 * @param {*} request.sort
 * @returns {Readonly<{requestId: number, source: string, page: number, perPage: number, sort: string}>}
 */
export function captureRequest( { requestId, source, page, limit, sort } ) {
	return Object.freeze( {
		requestId: Math.max( 0, integer( requestId ) ),
		source: Object.values( SOURCES ).includes( source ) ? source : SOURCES.PROGRAMMATIC,
		page: Math.max( 1, integer( page ) ),
		perPage: integer( limit ),
		sort: SORTS.includes( sort ) ? sort : 'relevance',
	} )
}

/**
 * @param {Object} request From `captureRequest()`.
 * @param {*} count Count the response reported.
 * @returns {Readonly<Object>} `xfacets:results-updated` detail.
 */
export function resultsUpdatedDetail( request, count ) {
	return Object.freeze( {
		contract: 1,
		requestId: request.requestId,
		source: request.source,
		count: Math.max( 0, integer( count ) ),
		page: request.page,
		perPage: request.perPage,
		sort: request.sort,
	} )
}

/**
 * @param {Object} request From `captureRequest()`.
 * @param {*} code Error code from the API wrapper.
 * @param {*} retryAfter Retry hint from the API wrapper.
 * @returns {Readonly<Object>} `xfacets:search-failed` detail.
 */
export function searchFailedDetail( request, code, retryAfter ) {
	return Object.freeze( {
		contract: 1,
		requestId: request.requestId,
		source: request.source,
		code: 'string' === typeof code && /^[a-z][a-z0-9_]{0,63}$/.test( code ) ? code : 'request_failed',
		retryAfter: Math.max( 0, integer( retryAfter ) ),
	} )
}

/**
 * Dispatch one public event on every current results container, with the same detail.
 *
 * @param {string} name One of `PublicEvents`.
 * @param {Readonly<Object>} detail
 * @returns {void}
 */
export function dispatchToResults( name, detail ) {
	const doc = globalThis.document
	if ( ! doc || 'function' !== typeof doc.querySelectorAll || 'function' !== typeof globalThis.CustomEvent ) {
		return
	}

	// A static list: containers a listener adds or replaces do not change who receives this one.
	for ( const container of Array.from( doc.querySelectorAll( '.xfacets-search-results' ) ) ) {
		container.dispatchEvent( new CustomEvent( name, { detail, bubbles: true, cancelable: false, composed: false } ) )
	}
}

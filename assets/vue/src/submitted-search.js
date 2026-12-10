// Optional submitted-search metadata, supplied only by explicit server-side composition.
// Candidate-window size is never a catalogue count or a facet aggregation.
const LEXICAL_REASONS = Object.freeze( [
	'unsupported_profile', 'unsupported_window', 'mapping_unavailable', 'coverage_incomplete',
	'semantic_unavailable', 'identity_changed',
] )

/** @param {*} value @returns {boolean} Whether this is a JSON object, not an array. */
function object( value ) {
	return null !== value && 'object' === typeof value && ! Array.isArray( value )
}

/** @param {Object} value @param {Array<string>} keys @returns {boolean} */
function exact_keys( value, keys ) {
	return object( value ) && Object.keys( value ).length === keys.length && keys.every( ( key ) => Object.hasOwn( value, key ) )
}

/** @param {*} value @returns {*} A consistently ordered JSON value for context comparison. */
function ordered( value ) {
	if ( Array.isArray( value ) ) return value.map( ordered )
	if ( object( value ) ) return Object.fromEntries( Object.keys( value ).sort().map( ( key ) => [ key, ordered( value[key] ) ] ) )
	return value
}

/**
 * Capture every input that owns this ranking, excluding pagination. Copy request facets before
 * transport so later changes cannot mutate a request already dispatched by the shared store.
 *
 * @param {Object} store
 * @returns {{key: string, page: number, limit: number, sort: string, facets: Object}}
 */
export function captureSearchContext( store ) {
	const url = new URL( window.location.href )
	const prefix = xfacets_search_data.facets_prefix
	url.searchParams.delete( prefix + 'page' )
	url.searchParams.delete( prefix + 'paged' )
	url.searchParams.delete( prefix + 'sort' )
	url.hash = ''
	const facets = JSON.parse( JSON.stringify( store.facets ) )
	// History may first serialize these on a paging click. Their explicit store values below
	// already own the ranking; an equivalent URL encoding must not invalidate bootstrap.
	for ( const facet of Object.values( facets ) ) {
		url.searchParams.delete( prefix + facet.slug )
		url.searchParams.delete( prefix + facet.slug + '_excluded' )
	}
	url.searchParams.sort()
	const selections = Object.fromEntries( Object.entries( facets ).map( ( [ key, facet ] ) => [ key, {
		slug: facet.slug,
		selected_values: facet.selected_values,
		selected_values_excluded: facet.selected_values_excluded,
	} ] ) )
	return {
		key: JSON.stringify( ordered( {
			url: url.href,
			language: xfacets_search_data.rest_language || '',
			prefix,
			endpoint: xkit_params.search_url,
			sort: store.sort,
			limit: store.limit,
			facets: selections,
			page_context: store.page_context,
		} ) ),
		page: store.page,
		limit: store.limit,
		sort: store.sort,
		facets,
	}
}

/**
 * Validate the optional bridge before any store/DOM writes. No metadata preserves the v1 path.
 * A lexical fallback may use ordinary pagination beyond the hybrid window.
 *
 * @param {Object} data REST payload.
 * @param {Object} request Captured context.
 * @param {boolean} [controlled=false] Whether a controlled result is already displayed.
 * @returns {?Object} Normalized mode state, or null for malformed metadata.
 */
export function submittedSearchState( data, request, controlled = false ) {
	if ( ! object( data ) ) return null
	const metadata = Object.hasOwn( data, 'search' )
	const lexical = { mode: 'lexical', window: null, facet_scope: null, metadata }
	if ( ! metadata && ! controlled ) return lexical
	const search = data.search
	const from = ( request.page - 1 ) * request.limit
	if ( ! object( data.facets ) || 'string' !== typeof data.html
		|| ! Number.isSafeInteger( request.page ) || request.page < 1
		|| ! Number.isSafeInteger( request.limit ) || request.limit < 1
		|| ! Number.isSafeInteger( data.offset ) || data.offset !== from ) return null
	const exact_count = Number.isSafeInteger( data.count ) && data.count >= 0
	if ( ! metadata ) return exact_count ? lexical : null
	if ( ! exact_keys( search, [ 'mode', 'reason', 'window' ] ) ) return null

	if ( 'lexical' === search.mode ) {
		return null === search.window && LEXICAL_REASONS.includes( search.reason )
			&& exact_count ? lexical : null
	}
	const window = search.window
	if ( 'hybrid' !== search.mode || null !== search.reason || null !== data.count
		|| 'lexical' !== data.facet_scope
		|| request.limit > 48 || from >= 100
		|| ! exact_keys( window, [ 'limit', 'available', 'returned', 'has_more', 'catalogue_total' ] )
		|| 100 !== window.limit || null !== window.catalogue_total
		|| ! Number.isSafeInteger( window.available ) || window.available < 0 || window.available > 100
		|| ! Number.isSafeInteger( window.returned ) || window.returned < 0
		|| window.returned !== Math.min( request.limit, Math.max( 0, window.available - from ) )
		|| 'boolean' !== typeof window.has_more
		|| window.has_more !== ( from + window.returned < window.available ) ) return null

	return { mode: 'hybrid', window: { ...window }, facet_scope: 'lexical', metadata: true }
}

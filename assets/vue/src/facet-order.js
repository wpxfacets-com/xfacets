// Explicit facet order for one filter form (XFT-144).
//
// The server computes the order once per page render (`data-state.facet_order`, facet IDs) and
// the widget renders in exactly that order for the page's lifetime. Refinement responses only
// update values, so nothing moves while the shopper interacts. Object-key order is never used:
// integer-like slugs would reorder in JavaScript.

/**
 * @param {Object} facets Facets of one form keyed by slug, each with its `id`.
 * @param {Array<number>} order Facet IDs in render order; may be empty or missing.
 * @returns {Array<Object>} The facets in `order`, then any facet it does not list in their
 *          original order.
 */
export function orderFacets( facets, order ) {
	const list = Object.values( facets || {} )
	const position = new Map( ( Array.isArray( order ) ? order : [] ).map( ( id, index ) => [ Number( id ), index ] ) )
	return list
		.map( ( facet, index ) => ( { facet, index, rank: position.has( Number( facet.id ) ) ? position.get( Number( facet.id ) ) : Infinity } ) )
		.sort( ( a, b ) => ( a.rank - b.rank ) || ( a.index - b.index ) )
		.map( ( item ) => item.facet )
}

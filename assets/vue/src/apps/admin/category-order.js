// Pure helpers of the filter form editor's one facet list, which shows either the shared form
// order or a single category's order. No network request or storage happens here.
import { pinsMap } from './elastic-server/facet-usage-report.js'

/**
 * Rows of the list. Without a category every facet is a row in the shared order. With one, the
 * facets shoppers see in that category come first, in its order; the others follow in the shared
 * order and take no position: `empty` ones have no values in the category, the rest are never
 * rendered as filters (a hidden or search-only facet).
 *
 * @param {Object[]}    facets Facets in the shared order.
 * @param {Object|null} order  A category's state: `order`, `pins`, `hidden`.
 */
export function editorRows( facets, order ) {
	if ( ! order ) return facets.map( ( facet ) => ( { facet, shown: true, pinned: false, empty: false } ) )
	const byId = new Map( facets.map( ( facet ) => [ Number( facet.id ), facet ] ) )
	const hidden = new Set( ( order.hidden || [] ).map( Number ) )
	const pins = pinsMap( order.pins )
	const ids = ( order.order || [] ).map( Number ).filter( ( id ) => ! hidden.has( id ) && byId.has( id ) )
	const taken = new Set( ids )
	return [
		...ids.map( ( id ) => ( { facet: byId.get( id ), shown: true, pinned: undefined !== pins[ id ], empty: false } ) ),
		...facets.filter( ( facet ) => ! taken.has( Number( facet.id ) ) ).map( ( facet ) => ( { facet, shown: false, pinned: false, empty: hidden.has( Number( facet.id ) ) } ) ),
	]
}

/** IDs of the rows shoppers see, in list order: what a category reorder stores. */
export function shownIds( rows ) {
	return rows.filter( ( row ) => row.shown ).map( ( row ) => Number( row.facet.id ) )
}

/** Whether an unpinned shown row has an unpinned shown neighbour in that direction to swap with. */
export function canMove( rows, index, step ) {
	if ( ! rows[ index ]?.shown || rows[ index ].pinned ) return false
	for ( let target = index + step; target >= 0 && target < rows.length && rows[ target ].shown; target += step ) {
		if ( ! rows[ target ].pinned ) return true
	}
	return false
}

/** The IDs with one of them moved a place up (-1) or down (1). */
export function swapped( ids, index, step ) {
	const next = [ ...ids ]
	const target = index + step
	if ( target < 0 || target >= next.length ) return next
	next[ index ] = ids[ target ]
	next[ target ] = ids[ index ]
	return next
}

/** Whether a category may be selected in an editor working in `language` ('' = every language). */
export function inLanguage( item, language ) {
	return !! item?.lang && ( '' === language || item.lang === language )
}

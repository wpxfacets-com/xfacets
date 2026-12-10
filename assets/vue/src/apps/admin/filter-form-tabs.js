// The tabs of the Filter forms page: the facet editor, the Popular Facets report of the same
// default form, and the site's shared swatch library. All stay mounted, so switching never discards
// editor state; what one tab writes to the stored order the other shows the next time it is read.

export const FILTER_FORM_TABS = [ 'facets', 'popular-facets', 'swatches' ]

/** The tab to show: `popular-facets` or `swatches` when named, otherwise the editor. */
export function normalizeFilterFormTab( tab ) {
	return FILTER_FORM_TABS.includes( tab ) ? tab : 'facets'
}

/** URL parameters of a tab. The editor is the bare page URL, so its `tab` is removed. */
export function filterFormTabParams( tab ) {
	return { tab: 'facets' === tab ? null : tab }
}

/**
 * The request config of the Popular Facets endpoints on this page. They verify the `xfacets`
 * nonce, which the editor already carries for the order endpoints, not the editor's own nonce.
 */
export function reportRequestConfig( config ) {
	return { ajax_url: config.ajax_url, nonce: config.order_nonce }
}

/**
 * Take over the stored order of the form's facets after the report wrote the default order.
 *
 * `order` is every facet ID of the form in stored order. Each listed facet the editor holds gets
 * its position. Returns false — and changes nothing — when the stored facets are not exactly the
 * ones the editor holds, because then no position the editor could show would be the stored one.
 *
 * @param {Object<string, Object>} facets Editor facets keyed by ID; each has `order`.
 * @param {Array<number>}          order  Stored facet IDs in order.
 * @returns {boolean} Whether the editor now shows the stored order.
 */
export function applyStoredOrder( facets, order ) {
	if ( ! Array.isArray( order ) ) return false
	const ids = order.map( Number )
	const held = Object.keys( facets ).map( Number )
	if ( ids.length !== held.length || new Set( ids ).size !== ids.length || ! ids.every( ( id ) => held.includes( id ) ) ) {
		return false
	}
	ids.forEach( ( id, index ) => {
		facets[ id ].order = index
	} )
	return true
}

/**
 * Show in the editor what the Popular Facets report just stored.
 *
 * A default-order change replaces the editor's shared positions and is read again for an open
 * category, because a category without its own order shows the default one and its stored
 * version does not change with it: the old list would otherwise stay on screen and a drag would
 * store it as that category's own order. A category-order change is read again for the open
 * category and the list of own orders. The category stays locked while it is read
 * (`useCategoryOrder` sets `loading`); nothing else of the editor is touched.
 *
 * @param {{ scope: { category_id: number }, result: Object }} change    The report's `order-changed` event.
 * @param {Object<string, Object>}                              facets    Editor facets keyed by ID.
 * @param {{ refresh: Function, refreshOverrides: Function }}   category  The editor's category order.
 * @returns {boolean} False when a stored default order could not be taken over.
 */
export function adoptReportOrder( { scope, result }, facets, category ) {
	if ( 0 === Number( scope.category_id ) ) {
		const adopted = applyStoredOrder( facets, result?.default?.form_order )
		category.refresh()
		return adopted
	}
	category.refresh()
	category.refreshOverrides()
	return true
}

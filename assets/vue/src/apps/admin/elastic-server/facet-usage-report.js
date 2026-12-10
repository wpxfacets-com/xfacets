// Pure view helpers for the Popular Facets tab (XFT-143, local since XFT-165). No request,
// storage or order mutation happens here; FacetUsageTab.vue renders what the server prepared.

/** Report states that show measured rows and can be exported. */
export const EXPORTABLE_STATES = [ 'ok', 'insufficient', 'stale', 'inconsistent' ]

/**
 * A rate in basis points as a percentage with two decimals, or null when there is no rate.
 * Integer arithmetic only, so 2950 bp is always "29.50%".
 */
export function formatRate( basisPoints ) {
	if ( ! Number.isInteger( basisPoints ) || basisPoints < 0 ) return null
	return `${ Math.floor( basisPoints / 100 ) }.${ String( basisPoints % 100 ).padStart( 2, '0' ) }%`
}

/**
 * What the rate cell shows. A used > eligible row keeps its raw counts elsewhere and never gets a
 * rate or a bar; a facet without eligible sessions is "not measured", never 0%.
 */
export function rateCell( row ) {
	if ( 'inconsistent' === row.status ) return { label: 'Used exceeds eligible', rate: null, width: 0 }
	const rate = formatRate( row.rate_bp )
	if ( null === rate ) return { label: 'Not measured', rate: null, width: 0 }
	return { label: '', rate, width: Math.min( 100, row.rate_bp / 100 ) }
}

/** Status banner for a prepared report: tone plus translatable title and detail keys. */
export function reportStatus( report, noCategory = false ) {
	switch ( report.state ) {
		case 'ok':
			return { tone: 'success', title: 'Report is up to date', detail: '' }
		case 'insufficient':
			return { tone: 'warning', title: 'Not enough eligible sessions', detail: 'At least 100 eligible sessions are needed before an order is suggested.' }
		case 'stale':
			return { tone: 'warning', title: 'Report is stale', detail: 'Collection has not been active since before yesterday. Measures are shown, but no order is suggested from old data.' }
		case 'inconsistent':
			return { tone: 'error', title: 'Report needs attention', detail: 'A used-session count exceeds its eligible-session count. Raw counts are shown without a rate, and no suggestion is made.' }
		default:
			return { tone: 'info', title: 'No measured data', detail: noCategory ? 'No eligible sessions in this period.' : 'This category has no eligible sessions in this period.' }
	}
}

/** Movement of one facet from its current to its suggested position (positive = up). */
export function movement( currentOrder, suggestedOrder, facetId ) {
	const from = currentOrder.indexOf( facetId )
	const to = suggestedOrder.indexOf( facetId )
	if ( from < 0 || to < 0 ) return 0
	return from - to
}

/** GET link for the CSV of the selected context and period, with the admin nonce. */
export function exportUrl( baseUrl, nonce, range, context ) {
	const url = new URL( baseUrl, 'http://placeholder.invalid' )
	url.searchParams.set( '_xfacets_nonce', nonce )
	url.searchParams.set( 'range', String( range ) )
	url.searchParams.set( 'lang', context.lang )
	url.searchParams.set( 'form_id', String( context.form_id ) )
	url.searchParams.set( 'category_id', String( context.category_id ) )
	return 'http://placeholder.invalid' === url.origin ? `${ url.pathname }${ url.search }` : url.toString()
}

/**
 * What the tab shows first: "No cat" (category 0) of the default filter form in the catalogue's
 * default language, never the busiest measured context, unless the page URL names another
 * report. Null without such a language.
 */
export function initialSelection( config, noCategoryLabel ) {
	const known = ( lang ) => !! lang && ( config.languages || [] ).some( ( item ) => item.language === lang )
	// A view named by the page URL, validated by the server, comes before the default.
	const asked = config.selection
	if ( asked && known( asked.lang ) && asked.category_id > 0 ) {
		return { lang: asked.lang, form_id: config.form_id, category_id: asked.category_id, category: asked.category }
	}
	const lang = asked && known( asked.lang ) ? asked.lang : config.default_language
	if ( ! known( lang ) ) return null
	return { lang, form_id: config.form_id, category_id: 0, category: noCategoryLabel }
}

/** URL parameters of a selection; a default value removes its key, so the default URL is bare. */
export function selectionParams( config, selected, range ) {
	const keys = config.url_keys
	return {
		[ keys.category ]: selected.category_id > 0 ? selected.category_id : null,
		[ keys.lang ]: selected.lang === config.default_language ? null : selected.lang,
		[ keys.range ]: 30 === range ? null : range,
	}
}

/**
 * Categories the selector offers for the selected language. A term of another language is never
 * offered, and the selected category stays listed while a search or page does not include it.
 */
export function categoryOptions( items, selected ) {
	const options = ( items || [] ).filter( ( item ) => item.lang === selected?.lang )
	if ( selected?.category_id && ! options.some( ( item ) => item.category_id === selected.category_id ) ) {
		options.unshift( { category_id: selected.category_id, category: selected.category, lang: selected.lang } )
	}
	return options
}

/** Stable identity of a (language, form, category) context. */
export function contextKey( context ) {
	return context ? `${ context.lang }|${ context.form_id }|${ context.category_id }` : ''
}

/** Pins as a plain `{ facetId: position }` map; PHP encodes an empty map as `[]`. */
export function pinsMap( pins ) {
	return pins && ! Array.isArray( pins ) && 'object' === typeof pins ? pins : {}
}

/** Whether two facet ID lists name the same order. */
export function sameOrder( left, right ) {
	return Array.isArray( left ) && Array.isArray( right ) && left.length === right.length && left.every( ( id, index ) => Number( id ) === Number( right[ index ] ) )
}

/** Translatable title for a failed order action. */
export function orderErrorTitle( error ) {
	switch ( error?.data?.code ) {
		case 'xfacets_facet_order_conflict':
			return 'The order was changed elsewhere and has been reloaded. Review it and try again.'
		case 'xfacets_facet_order_no_suggestion':
			return 'There is no suggested order for this category and period.'
		default:
			return 'The facet order could not be changed.'
	}
}

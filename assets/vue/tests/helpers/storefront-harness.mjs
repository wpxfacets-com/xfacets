// Shared stubbed storefront browser, Pinia store, vue-i18n and SSR render harness used by
// storefront SFC tests (`swatches.test.mjs`, `value-exclusion.test.mjs`).
import assert from 'node:assert/strict'
import { registerSfcLoader } from './sfc-loader.mjs'

registerSfcLoader( 'inline' )

const SEARCH_URL = 'https://shop.test/wp-json/xfacets/v1/search/products'
const chain = { trigger: () => chain, unblock: () => chain, on: () => chain, find: () => chain, html: () => chain, each: () => chain }
globalThis.jQuery = () => chain
globalThis.XKIT_Utils = { blockUI() {}, toast() {} }
// Mirrors `assets/js/utils.js`, which WordPress loads before every facet bundle.
if ( ! Object.prototype.hasOwnProperty.call( String.prototype, 'capitalize' ) ) {
	Object.defineProperty( String.prototype, 'capitalize', {
		value() { return this.charAt( 0 ).toUpperCase() + this.slice( 1 ) },
		enumerable: false,
	} )
}
globalThis.xkit_params = { search_url: SEARCH_URL, ajax_failed: 'failed' }
const storeItems = new Map()
globalThis.localStorage = {
	getItem: ( key ) => storeItems.get( key ) ?? null,
	setItem: ( key, value ) => storeItems.set( key, String( value ) ),
	removeItem: ( key ) => storeItems.delete( key ),
}
// One registered translation proves the server string is used; "Exclude {value}" is left
// unregistered to prove the English fallback still interpolates.
globalThis.window = {
	performance: globalThis.performance,
	xkit_i18n: { facets: { 'Excluded: {value}': 'Ausgeschlossen: {value}' } },
}

export const browser = { requests: [], entries: [], index: 0, listeners: [], responder: null }

export function resetBrowser( href ) {
	browser.requests = []
	browser.listeners = []
	browser.responder = null
	browser.entries = [ { state: null, url: href } ]
	browser.index = 0
	const win = globalThis.window
	win.location = new URL( href )
	win.navigator = { webdriver: false }
	win.addEventListener = ( type, listener ) => { if ( 'popstate' === type ) browser.listeners.push( listener ) }
	win.document = { addEventListener() {}, visibilityState: 'visible' }
	win.setTimeout = () => 0
	const go = ( delta ) => {
		browser.index += delta
		const entry = browser.entries[ browser.index ]
		win.location = new URL( entry.url )
		browser.listeners.forEach( ( listener ) => listener( { state: structuredClone( entry.state ) } ) )
	}
	globalThis.history = {
		get state() { return structuredClone( browser.entries[ browser.index ].state ) },
		get length() { return browser.entries.length },
		pushState( state, title, url ) {
			browser.entries.splice( browser.index + 1, Infinity, { state: structuredClone( state ), url: String( url ) } )
			browser.index++
			win.location = new URL( url )
		},
		replaceState( state, title, url ) {
			browser.entries[ browser.index ] = { state: structuredClone( state ), url: String( url ) }
			win.location = new URL( url )
		},
		back: () => go( -1 ),
		forward: () => go( 1 ),
	}
	globalThis.xfacets_search_data = win.xfacets_search_data = {
		facets_prefix: 'f_', limit: 12, page: 1, count: 20, rest_language: '', is_search_mode: false, sort: 'relevance',
		initial_facets: {},
	}
}

export const BUCKETS = {
	brand: [ { slug: 'acme', label: 'Acme', count: 4 }, { slug: 'zeta', label: 'Zeta', count: 3 } ],
	code: [ { slug: 0, label: '0', count: 2 }, { slug: 7, label: '7', count: 1 } ],
	pin: [ { slug: 'outlet', label: 'Outlet', count: 9 } ],
}

/** The REST route's answer for one request: the facet state it received, plus fixed buckets. */
export function respond( params ) {
	const facets = {}
	for ( const slug of Object.keys( BUCKETS ) ) {
		facets[ slug ] = {
			values: BUCKETS[ slug ],
			selected_values: params.getAll( 'f_' + slug + '[]' ),
			selected_values_excluded: params.getAll( 'f_' + slug + '_excluded[]' ),
		}
	}
	return { facets, count: params.getAll( 'f_brand_excluded[]' ).length ? 0 : 7, offset: 0, html: '' }
}

globalThis.fetch = async ( url ) => {
	const params = new URL( url ).searchParams
	browser.requests.push( params )
	const body = browser.responder ? await browser.responder( params ) : respond( params )
	return { ok: true, status: 200, json: async () => body }
}

export const settle = async () => { for ( let i = 0; i < 5; i++ ) await new Promise( ( resolve ) => setImmediate( resolve ) ) }

const { createPinia, setActivePinia } = await import( 'pinia' )
const { createSSRApp } = await import( 'vue' )
const { renderToString } = await import( 'vue/server-renderer' )
const { default: i18n } = await import( '../../src/i18n.js' )
// Keep English fallback behaviour intact while suppressing noisy missing-key console warnings in tests.
i18n.global.silentTranslationWarn = true
i18n.global.silentFallbackWarn = true
i18n.global.missingWarn = false
i18n.global.fallbackWarn = false

export const { useSearchStore } = await import( '../../src/stores/search-store.js' )
export const { SOURCES } = await import( '../../src/facet-usage/classifier.js' )
export const { offersValueExclusion, offersSwatches, isRenderableSwatch } = await import( '../../src/facet-display.js' )
export const { default: useRefinementListFacet } = await import( '../../src/components/composable/useRefinementListFacet.js' )
export const { default: useAppliedFacet } = await import( '../../src/components/composable/useAppliedFacet.js' )
export const { default: RefinementListFacet } = await import( '../../src/components/facets/RefinementListFacet.vue' )
export const { default: AppliedFilters } = await import( '../../src/apps/AppliedFilters.vue' )
export const { exclusionChipPosition, restoreExclusionChipFocus } = await import( '../../src/applied-filter-focus.js' )

export function facet( id, slug, extra = {} ) {
	return {
		id, slug, title: slug[ 0 ].toUpperCase() + slug.slice( 1 ), form_id: 84, type: 'refinement_list', display_type: 'checkbox',
		source: 'taxonomy', source_value: { taxonomy: 'pa_' + slug }, show_when: 'always', show_see_more: false, limit_visible_terms: 20,
		enable_exclude: true, values: [], selected_values: [], selected_values_excluded: [], ...extra,
	}
}

/**
 * Load one page the way `facets.js` does: the form app's facets from `data-state`, the server's
 * hydration payload, then hydration. Every page gets its own Pinia store.
 */
export async function page( { href = 'https://shop.test/shop/', facets, hydrated = {} } ) {
	resetBrowser( href )
	const pinia = createPinia()
	setActivePinia( pinia )
	const store = useSearchStore()
	store.facets = Object.fromEntries( facets.map( ( item ) => [ item.slug, item ] ) )
	for ( const item of facets ) {
		xfacets_search_data.initial_facets[ item.slug ] = {
			values: BUCKETS[ item.slug ] || [],
			selected_values: [ ...( hydrated[ item.slug ]?.[ 0 ] || [] ) ],
			selected_values_excluded: [ ...( hydrated[ item.slug ]?.[ 1 ] || [] ) ],
		}
	}
	store.initial_load_data_from_server()
	// The store binds `popstate` once per module, i.e. for the first page only. Every later page in
	// this process stands for a fresh document, so rebind this page's store the same way.
	browser.listeners = []
	window.addEventListener( 'popstate', () => store.restore_history_entry( window.location.href ) )
	await settle()
	return { store, pinia }
}

export async function render( component, props, pinia ) {
	const app = createSSRApp( component, props )
	app.use( pinia )
	app.use( i18n )
	return renderToString( app )
}

/** Every button of a rendered facet, as attribute maps. */
export function buttons( html ) {
	return [ ...html.matchAll( /<button([^>]*)>/g ) ].map( ( match ) => Object.fromEntries(
		[ ...match[ 1 ].matchAll( /([\w-]+)="([^"]*)"/g ) ].map( ( attr ) => [ attr[ 1 ], attr[ 2 ] ] )
	) )
}

export const excludeButtons = ( html ) => buttons( html ).filter( ( button ) => /\bfacet-exclude\b/.test( button.class || '' ) )

/** Every chip of a rendered Active filters bar: element, attributes and visible text. */
export function chipsOf( html ) {
	return [ ...html.matchAll( /<(div|button)([^>]*\bclass="filter-chip[^"]*"[^>]*)>\s*([^<]*?)\s*<span class="chip-x"[^>]*>/g ) ].map( ( match ) => ( {
		tag: match[ 1 ],
		text: match[ 3 ],
		...Object.fromEntries( [ ...match[ 2 ].matchAll( /([\w-]+)="([^"]*)"/g ) ].map( ( attr ) => [ attr[ 1 ], attr[ 2 ] ] ) ),
	} ) )
}

export const state = ( store, slug ) => [ [ ...store.facets[ slug ].selected_values ], [ ...store.facets[ slug ].selected_values_excluded ] ]
export const lastRequest = () => browser.requests[ browser.requests.length - 1 ]
export const url = () => new URL( window.location.href ).searchParams

export function assertDisjoint( store ) {
	for ( const item of Object.values( store.facets ) ) {
		const both = item.selected_values.filter( ( value ) => item.selected_values_excluded.includes( value ) )
		assert.deepEqual( both, [], item.slug + ' has a value both included and excluded' )
	}
}

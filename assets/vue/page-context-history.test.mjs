// XFT-180: page-defined facet context survives Clear all and browser history navigation, while
// visitor filters stay clearable. The real Pinia store and API client run against a stubbed browser
// whose history keeps entries, state objects and `popstate` like a real one.
// Run: node --test assets/vue/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'

const SEARCH_URL = 'https://shop.test/wp-json/xfacets/v1/search/products'
const PIN = [ 'compression-stems', 'stem-kits' ]

// --- Stubbed browser ------------------------------------------------------------------------

const chain = { trigger: () => chain, unblock: () => chain, on: () => chain, find: () => chain, html: () => chain }
globalThis.jQuery = () => chain
globalThis.XKIT_Utils = { blockUI() {}, toast() {} }
globalThis.xkit_params = { search_url: SEARCH_URL, ajax_failed: 'failed' }

const browser = { requests: [], entries: [], index: 0, listeners: [] }

/**
 * A history that behaves like the browser's: push truncates forward entries, state objects are
 * cloned, and back/forward move the location before dispatching `popstate`.
 */
function resetBrowser( { href, state, searchMode = false, sort } ) {
	browser.requests = []
	browser.listeners = []
	browser.entries = [ { state: structuredClone( state ), url: href } ]
	browser.index = 0
	const win = {
		location: new URL( href ),
		navigator: { webdriver: false },
		addEventListener: ( type, listener ) => { if ( 'popstate' === type ) browser.listeners.push( listener ) },
		document: { addEventListener() {}, visibilityState: 'visible' },
		setTimeout: () => 0,
	}
	globalThis.window = win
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
		facets_prefix: 'f_', limit: 12, page: 1, count: 673, rest_language: '', is_search_mode: searchMode, sort,
		initial_facets: {},
	}
}

// The server echoes the facet state it received, like the REST route.
globalThis.fetch = async ( url ) => {
	const params = new URL( url ).searchParams
	browser.requests.push( params )
	const facets = {}
	for ( const slug of [ 'category-pin', 'cat', 'brand', 'color' ] ) {
		facets[ slug ] = {
			values: [ { slug: 'x' } ],
			selected_values: params.getAll( 'f_' + slug + '[]' ),
			selected_values_excluded: params.getAll( 'f_' + slug + '_excluded[]' ),
		}
	}
	const pinned = params.getAll( 'f_category-pin[]' ).length > 0
	return { ok: true, status: 200, json: async () => ( { facets, count: pinned ? 673 : 1791, offset: 0, html: '' } ) }
}

const settle = async () => { for ( let i = 0; i < 5; i++ ) await new Promise( ( resolve ) => setImmediate( resolve ) ) }

let instance = 0
/**
 * Load one page: a fresh store module, the form app's facets, the server's hydration payload,
 * then hydration once per form app.
 */
async function page( { href, state = null, searchMode = false, sort, hydrated = {}, apps = 1 } ) {
	resetBrowser( { href, state, searchMode, sort } )
	const { createPinia, setActivePinia } = await import( 'pinia' )
	setActivePinia( createPinia() )
	const { useSearchStore } = await import( './src/stores/search-store.js?page=' + ( ++instance ) )
	const { SOURCES } = await import( './src/facet-usage/classifier.js' )
	const store = useSearchStore()
	const facet = ( id, slug, show_when ) => ( { id, slug, show_when, type: 'refinement_list', form_id: 84, values: [], selected_values: [], selected_values_excluded: [] } )
	store.facets = {
		'category-pin': facet( 7771, 'category-pin', 'hidden' ),
		cat: facet( 181, 'cat', 'search_only' ),
		brand: facet( 111, 'brand', 'always' ),
		color: facet( 171, 'color', 'always' ),
	}
	for ( const slug of Object.keys( store.facets ) ) {
		xfacets_search_data.initial_facets[ slug ] = {
			values: [ { slug: 'x' } ],
			selected_values: [ ...( hydrated[ slug ]?.[0] || [] ) ],
			selected_values_excluded: [ ...( hydrated[ slug ]?.[1] || [] ) ],
		}
	}
	for ( let i = 0; i < apps; i++ ) {
		store.initial_load_data_from_server()
	}
	await settle()
	return { store, SOURCES }
}

/** Commit a visitor change the way a facet component does. */
async function commit( store, SOURCES, change, args = { source: SOURCES.MANUAL } ) {
	change()
	await store.search_products( args )
	await settle()
}

async function back() { history.back(); await settle() }
async function forward() { history.forward(); await settle() }

// Page-context entries that pin something; a non-rendered facet with no selection pins nothing.
const pinning = ( store ) => Object.fromEntries( Object.entries( store.page_context ).filter( ( [ slug, context ] ) => context.selected_values.length || context.selected_values_excluded.length ) )
const selection = ( store ) => Object.fromEntries( Object.values( store.facets ).map( ( facet ) => [ facet.slug, [ facet.selected_values, facet.selected_values_excluded ] ] ) )
const lastRequest = () => browser.requests[ browser.requests.length - 1 ]
const requested = ( slug ) => lastRequest().getAll( 'f_' + slug + '[]' )

// --- Scenarios ------------------------------------------------------------------------------

test( 'a clean URL keeps its hydrated hidden pin through refinements, Back/Forward, reset and history state', async () => {
	const { store, SOURCES } = await page( {
		href: 'https://shop.test/compression-stems-search/',
		state: { wpInteractivityId: 'router-session', owner: { nested: true } },
		hydrated: { 'category-pin': [ PIN ] },
		apps: 2,
	} )

	assert.deepEqual( pinning( store ), { 'category-pin': { selected_values: PIN, selected_values_excluded: [] } }, 'Only the non-rendered facet is page context.' )
	assert.equal( history.length, 1, 'Hydration added a history entry.' )
	assert.deepEqual( history.state, { wpInteractivityId: 'router-session', owner: { nested: true }, href: 'https://shop.test/compression-stems-search/' } )
	assert.equal( browser.listeners.length, 1, 'Two form apps bound two popstate listeners.' )

	await commit( store, SOURCES, () => store.add_facet_value( 'brand', 'stem-length' ), { source: SOURCES.MANUAL, facet: 'brand' } )
	await commit( store, SOURCES, () => store.add_excluded_facet_value( 'color', 'red' ), { source: SOURCES.MANUAL, facet: 'color' } )
	await commit( store, SOURCES, () => store.change_sorting( 'price-desc' ), { source: SOURCES.SORT } )
	await commit( store, SOURCES, () => store.goto_page( 2 ), { source: SOURCES.PAGE } )
	assert.equal( history.length, 5 )
	assert.equal( history.state.wpInteractivityId, 'router-session', 'A pushed entry dropped another owner\'s state.' )
	assert.deepEqual( history.state.owner, { nested: true } )
	assert.equal( history.state.href, window.location.href )

	await back() // sorted, page 1
	assert.deepEqual( [ store.sort, store.page ], [ 'price-desc', 1 ] )
	assert.deepEqual( selection( store ).color, [ [], [ 'red' ] ] )
	assert.equal( lastRequest().get( 'f_page' ), '1' )

	await back() // unsorted: the URL has `f_sort=relevance` from the first push
	await back() // brand only
	assert.deepEqual( selection( store ).brand, [ [ 'stem-length' ], [] ] )
	assert.deepEqual( selection( store ).color, [ [], [] ], 'An exclusion absent from the entry was kept.' )

	await back() // the clean initial entry
	assert.equal( window.location.search, '' )
	assert.deepEqual( selection( store ), {
		'category-pin': [ PIN, [] ],
		cat: [ [], [] ],
		brand: [ [], [] ],
		color: [ [], [] ],
	} )
	assert.deepEqual( [ store.sort, store.page ], [ 'relevance', 1 ] )
	assert.deepEqual( requested( 'category-pin' ), PIN, 'Returning to the clean URL widened the page.' )
	assert.equal( store.count, 673 )
	assert.equal( history.length, 5, 'Back/Forward added a history entry.' )

	await forward()
	await forward()
	await forward()
	await forward() // page 2 again
	assert.deepEqual( [ store.sort, store.page ], [ 'price-desc', 2 ] )
	assert.deepEqual( selection( store ).brand, [ [ 'stem-length' ], [] ] )
	assert.deepEqual( selection( store ).color, [ [], [ 'red' ] ] )
	assert.deepEqual( requested( 'category-pin' ), PIN )
	assert.equal( history.length, 5 )

	const before = browser.requests.length
	await store.clear_all_filters( 84 )
	await settle()
	assert.equal( browser.requests.length, before + 1 )
	assert.deepEqual( selection( store )[ 'category-pin' ], [ PIN, [] ], 'Clear all removed the page context.' )
	assert.deepEqual( selection( store ).brand, [ [], [] ] )
	assert.equal( store.page, 1 )
	assert.deepEqual( requested( 'category-pin' ), PIN )
	assert.equal( store.count, 673 )
	assert.equal( history.length, 6, 'Clear all is a new history entry, like any filter change.' )
	assert.equal( history.state.wpInteractivityId, 'router-session' )

	await back() // before Clear all
	assert.deepEqual( selection( store ).brand, [ [ 'stem-length' ], [] ] )
	await forward()
	assert.deepEqual( selection( store ).brand, [ [], [] ] )
	assert.deepEqual( requested( 'category-pin' ), PIN )
} )

test( 'visible filters supplied by the entry URL stay removable and are not page context', async () => {
	const { store, SOURCES } = await page( {
		href: 'https://shop.test/compression-stems-search/?f_brand=stem-length&f_color_excluded=red',
		hydrated: { 'category-pin': [ PIN ], brand: [ [ 'stem-length' ] ], color: [ [], [ 'red' ] ] },
	} )
	assert.deepEqual( Object.keys( pinning( store ) ), [ 'category-pin' ] )
	assert.ok( ! ( 'brand' in store.page_context ) && ! ( 'color' in store.page_context ), 'An entry-URL visitor filter became page context.' )

	await commit( store, SOURCES, () => store.remove_facet_value( 'brand', 'stem-length' ), { source: SOURCES.MANUAL, facet: 'brand' } )
	assert.deepEqual( requested( 'brand' ), [] )
	assert.equal( lastRequest().get( 'f_brand' ), '' )
	assert.ok( ! new URL( window.location ).searchParams.has( 'f_brand' ) )

	await back() // the entry URL's own refinements come back from the URL
	assert.deepEqual( selection( store ).brand, [ [ 'stem-length' ], [] ] )
	assert.deepEqual( selection( store ).color, [ [], [ 'red' ] ] )

	await forward() // and the entry where the visitor removed brand stays without it
	assert.deepEqual( selection( store ).brand, [ [], [] ] )
	assert.deepEqual( requested( 'category-pin' ), PIN )

	await store.clear_all_filters( 84 )
	await settle()
	assert.deepEqual( selection( store ).brand, [ [], [] ] )
	assert.deepEqual( selection( store )[ 'category-pin' ], [ PIN, [] ] )
} )

test( 'search_only is page context outside search mode and a clearable filter in search mode', async () => {
	const archive = await page( {
		href: 'https://shop.test/shop/phones/',
		hydrated: { cat: [ [ 'phones' ] ] },
	} )
	assert.deepEqual( Object.keys( pinning( archive.store ) ), [ 'cat' ] )
	await commit( archive.store, archive.SOURCES, () => archive.store.add_facet_value( 'brand', 'apple' ) )
	await archive.store.clear_all_filters( 84 )
	await settle()
	assert.deepEqual( requested( 'cat' ), [ 'phones' ], 'Clear all removed a non-rendered search_only pin.' )
	await back()
	await back() // the rewrite-only clean URL
	assert.equal( window.location.search, '' )
	assert.deepEqual( requested( 'cat' ), [ 'phones' ], 'Back to the clean URL lost a rewrite-only pin.' )

	const search = await page( {
		href: 'https://shop.test/?xfacets_q=phone&f_cat=phones',
		searchMode: true,
		hydrated: { cat: [ [ 'phones' ] ] },
	} )
	assert.ok( ! ( 'cat' in search.store.page_context ), 'A rendered search_only facet became page context.' )
	await search.store.clear_all_filters( 84 )
	await settle()
	assert.deepEqual( requested( 'cat' ), [], 'Clear all kept a rendered search_only filter.' )
	assert.equal( lastRequest().get( 'xfacets_q' ), 'phone', 'Clear all changed the global query.' )
	assert.equal( new URL( window.location ).searchParams.get( 'xfacets_q' ), 'phone' )
	await back()
	assert.deepEqual( requested( 'cat' ), [ 'phones' ] )
	assert.equal( lastRequest().get( 'xfacets_q' ), 'phone' )
	await forward()
	assert.deepEqual( requested( 'cat' ), [], 'Forward restored a search_only filter the visitor cleared.' )
} )

test( 'null and non-object history state is replaced safely without extra entries', async () => {
	for ( const state of [ null, undefined, 'legacy', 42, [ 'a' ] ] ) {
		await page( { href: 'https://shop.test/compression-stems-search/', state, hydrated: { 'category-pin': [ PIN ] } } )
		assert.equal( history.length, 1 )
		assert.deepEqual( history.state, { href: 'https://shop.test/compression-stems-search/' }, 'State ' + JSON.stringify( state ) )
	}
} )

test( 'a reload keeps the requested sort for the next refinement', async () => {
	const { store, SOURCES } = await page( {
		href: 'https://shop.test/compression-stems-search/?f_sort=price-desc',
		sort: 'price-desc',
		hydrated: { 'category-pin': [ PIN ] },
	} )
	assert.equal( store.sort, 'price-desc' )
	await commit( store, SOURCES, () => store.add_facet_value( 'brand', 'stem-length' ) )
	assert.equal( lastRequest().get( 'f_sort' ), 'price-desc' )
	assert.equal( new URL( window.location ).searchParams.get( 'f_sort' ), 'price-desc' )

	await back() // the reloaded entry, whose URL carries the sort
	assert.equal( store.sort, 'price-desc' )
} )

test( 'a page number from server-rendered pagination links is restored like the server reads it', async () => {
	const { store } = await page( {
		href: 'https://shop.test/compression-stems-search/?f_paged=3',
		hydrated: { 'category-pin': [ PIN ] },
	} )
	await store.restore_history_entry( 'https://shop.test/compression-stems-search/?f_paged=3' )
	assert.equal( store.page, 3 )
	await store.restore_history_entry( 'https://shop.test/compression-stems-search/?f_page=0' )
	assert.equal( store.page, 1 )
	assert.equal( history.length, 1, 'Restoring an entry added one.' )
} )

// --- Review XFT180-REVIEW-CLEAR-EXCLUSIONS-20261005 -------------------------------------------

const requestedExcluded = ( slug ) => lastRequest().getAll( 'f_' + slug + '_excluded[]' )

test( 'Clear all removes visible selections and exclusions; hidden context, sort and query stay', async () => {
	const { store } = await page( {
		href: 'https://shop.test/compression-stems-search/?f_brand=apple&f_color_excluded=red&f_sort=price-desc&xfacets_q=stem',
		sort: 'price-desc',
		hydrated: { 'category-pin': [ PIN, [ 'legacy-dimensions' ] ], brand: [ [ 'apple' ] ], color: [ [], [ 'red' ] ] },
	} )
	assert.deepEqual( pinning( store ), { 'category-pin': { selected_values: PIN, selected_values_excluded: [ 'legacy-dimensions' ] } } )
	assert.equal( store.visitor_filter_count( 84 ), 2 )

	await store.clear_all_filters( 84 )
	await settle()
	assert.deepEqual( selection( store ), {
		'category-pin': [ PIN, [ 'legacy-dimensions' ] ],
		cat: [ [], [] ],
		brand: [ [], [] ],
		color: [ [], [] ],
	}, 'Clear all left a visitor exclusion or touched the hidden context.' )
	assert.equal( store.visitor_filter_count( 84 ), 0 )
	assert.deepEqual( requested( 'category-pin' ), PIN )
	assert.deepEqual( requestedExcluded( 'category-pin' ), [ 'legacy-dimensions' ] )
	assert.equal( lastRequest().get( 'f_color_excluded' ), '' )
	assert.deepEqual( [ store.sort, lastRequest().get( 'f_sort' ) ], [ 'price-desc', 'price-desc' ] )
	assert.equal( lastRequest().get( 'xfacets_q' ), 'stem' )
	const params = new URL( window.location ).searchParams
	assert.ok( ! params.has( 'f_color_excluded' ) && ! params.has( 'f_brand' ) )
	assert.equal( params.get( 'f_category-pin_excluded' ), 'legacy-dimensions' )
	assert.equal( params.get( 'xfacets_q' ), 'stem' )

	await back() // the entry before Clear all: its exclusion comes back with it
	assert.deepEqual( selection( store ).color, [ [], [ 'red' ] ] )
	assert.deepEqual( selection( store ).brand, [ [ 'apple' ], [] ] )
	assert.deepEqual( requestedExcluded( 'category-pin' ), [ 'legacy-dimensions' ] )

	await forward() // and stays gone after it
	assert.deepEqual( selection( store ).color, [ [], [] ] )
	assert.deepEqual( selection( store )[ 'category-pin' ], [ PIN, [ 'legacy-dimensions' ] ] )
	assert.equal( history.length, 2 )
} )

test( 'an exclusion alone is a visitor filter that Clear all offers and removes', async () => {
	const pinned = await page( { href: 'https://shop.test/compression-stems-search/', hydrated: { 'category-pin': [ PIN, [ 'legacy-dimensions' ] ] } } )
	assert.equal( pinned.store.visitor_filter_count( 84 ), 0, 'Hidden page context offered Clear all.' )

	const { store } = await page( {
		href: 'https://shop.test/compression-stems-search/?f_color_excluded=red',
		hydrated: { 'category-pin': [ PIN ], color: [ [], [ 'red' ] ] },
	} )
	assert.equal( store.visitor_filter_count( 84 ), 1, 'An exclusion-only filter hid Clear all.' )
	assert.equal( store.visitor_filter_count( 85 ), 0, 'Another form counted this form\'s filter.' )

	store.facets.price = { id: 167, slug: 'price', type: 'range', show_when: 'always', form_id: 84, values: [ 10, 90 ], selected_values: [ 10, 90 ], selected_values_excluded: [] }
	assert.equal( store.visitor_filter_count( 84 ), 1, 'A range at its full extent counted as a filter.' )
	store.facets.price.selected_values = [ 20, 90 ]
	assert.equal( store.visitor_filter_count( 84 ), 2 )
	delete store.facets.price

	await store.clear_all_filters( 84 )
	await settle()
	assert.deepEqual( selection( store ).color, [ [], [] ] )
	assert.equal( store.visitor_filter_count( 84 ), 0 )
	assert.deepEqual( requested( 'category-pin' ), PIN )
} )

test( 'search_only exclusions: cleared when rendered in search mode, kept as context otherwise', async () => {
	const search = await page( {
		href: 'https://shop.test/?xfacets_q=phone&f_cat=phones&f_cat_excluded=tablets',
		searchMode: true,
		hydrated: { cat: [ [ 'phones' ], [ 'tablets' ] ] },
	} )
	assert.equal( search.store.visitor_filter_count( 84 ), 1 )
	await search.store.clear_all_filters( 84 )
	await settle()
	assert.deepEqual( selection( search.store ).cat, [ [], [] ], 'A rendered search_only exclusion survived Clear all.' )
	assert.equal( lastRequest().get( 'xfacets_q' ), 'phone', 'Clear all changed the global query.' )
	assert.equal( new URL( window.location ).searchParams.get( 'xfacets_q' ), 'phone' )
	await back()
	assert.deepEqual( selection( search.store ).cat, [ [ 'phones' ], [ 'tablets' ] ] )
	assert.equal( lastRequest().get( 'xfacets_q' ), 'phone' )
	await forward()
	assert.deepEqual( selection( search.store ).cat, [ [], [] ] )

	const archive = await page( {
		href: 'https://shop.test/shop/phones/?f_brand_excluded=apple',
		hydrated: { cat: [ [ 'phones' ], [ 'tablets' ] ], brand: [ [], [ 'apple' ] ] },
	} )
	assert.equal( archive.store.visitor_filter_count( 84 ), 1, 'A non-rendered search_only facet counted as a visitor filter.' )
	await archive.store.clear_all_filters( 84 )
	await settle()
	assert.deepEqual( selection( archive.store ).cat, [ [ 'phones' ], [ 'tablets' ] ], 'Clear all removed non-rendered search_only context.' )
	assert.deepEqual( selection( archive.store ).brand, [ [], [] ] )
	assert.deepEqual( requestedExcluded( 'cat' ), [ 'tablets' ] )
} )

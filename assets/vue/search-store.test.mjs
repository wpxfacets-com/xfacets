// XFT-142 store integration: request sequencing, explicit sources, and identical filtering with
// facet usage on or off. The real Pinia store, API client and facet-usage modules run against a
// stubbed browser (jQuery, history, fetch).
// Run: node --test assets/vue/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'

const REV = '8fb9d8f3f7ec4dc8'
const CONTEXT = 'en|84|21|' + REV
const SEARCH_URL = 'https://shop.test/wp-json/xfacets/v1/search/products'
const EVENTS_URL = 'https://shop.test/wp-json/xfacets/v1/facet-usage/events'

// --- Stubbed browser ------------------------------------------------------------------------

const dom = { html: '' }
const chain = {
	trigger() { return chain },
	unblock() { return chain },
	block() { return chain },
	on() { return chain },
	find() { return chain },
	html( value ) {
		if ( undefined !== value ) { dom.html = value; return chain }
		return dom.last_fragment
	},
}
globalThis.jQuery = ( selector ) => {
	if ( 'string' === typeof selector && selector.startsWith( '<div>' ) ) {
		dom.last_fragment = selector.slice( 5, -6 )
	}
	return chain
}
globalThis.XKIT_Utils = { blockUI() {}, toast() {} }
globalThis.xkit_params = { search_url: SEARCH_URL, ajax_failed: 'failed' }

const storage = new Map()
const browser = {
	requests: [],
	posts: [],
	responder: null,
}
function resetBrowser( { usage } ) {
	storage.clear()
	browser.requests = []
	browser.posts = []
	globalThis.xfacets_search_data = {
		facets_prefix: 'f_', limit: 12, page: 1, count: 20, rest_language: '',
		initial_facets: {
			cat: { values: [], selected_values: [ 'phones' ], selected_values_excluded: [] },
			brand: { values: [ { slug: 'apple' } ], selected_values: [], selected_values_excluded: [] },
			color: { values: [ { slug: 'red' } ], selected_values: [], selected_values_excluded: [] },
		},
		facet_usage: usage ? { context: CONTEXT, token: 'signed-token', endpoint: EVENTS_URL, facet_ids: [ 111, 167, 171 ] } : undefined,
	}
	const win = {
		location: new URL( 'https://shop.test/shop/phones/' ),
		xfacets_search_data: globalThis.xfacets_search_data,
		xfacets_facet_usage_consent: true,
		navigator: { webdriver: false },
		crypto: { getRandomValues: ( bytes ) => { for ( let i = 0; i < bytes.length; i++ ) bytes[ i ] = ( Math.random() * 256 ) | 0; return bytes } },
		sessionStorage: {
			getItem: ( key ) => ( storage.has( key ) ? storage.get( key ) : null ),
			setItem: ( key, value ) => storage.set( key, String( value ) ),
			removeItem: ( key ) => storage.delete( key ),
		},
		setTimeout: () => 0,
		addEventListener() {},
		document: { addEventListener() {}, visibilityState: 'visible' },
		fetch: ( url, init = {} ) => globalThis.fetch( url, init ),
	}
	globalThis.window = win
	globalThis.history = {
		pushState: ( state, title, url ) => { win.location = new URL( url ) },
		replaceState: ( state, title, url ) => { win.location = new URL( url ) },
	}
}

/** Deferred search responses, resolved by the test in any order. */
globalThis.fetch = ( url, init = {} ) => {
	if ( 'POST' === init.method ) {
		browser.posts.push( JSON.parse( init.body ) )
		return Promise.resolve( { status: 202 } )
	}
	return new Promise( ( resolve ) => {
		browser.requests.push( { url: String( url ), resolve, headers: init.headers ?? {} } )
	} )
}

const response = ( { count, context = CONTEXT, ok = true, brand = [], color = [] } ) => ( ok
	? { ok: true, status: 200, json: async () => ( {
		facets: {
			cat: { values: [], selected_values: [ 'phones' ], selected_values_excluded: [] },
			brand: { values: [ { slug: 'apple' } ], selected_values: brand, selected_values_excluded: [] },
			color: { values: [ { slug: 'red' } ], selected_values: color, selected_values_excluded: [] },
		},
		count, offset: 0, html: '<div class="xfacets-search-results">' + count + ' products</div>', facet_usage_context: context,
	} ) }
	: { ok: false, status: 503, json: async () => ( { code: 'search_unavailable', retry_after: 30 } ) } )

const settle = async () => { for ( let i = 0; i < 5; i++ ) await new Promise( ( resolve ) => setImmediate( resolve ) ) }

// The store keeps its tracker and sequence at module level, like one page load: each scenario
// imports a fresh module instance.
let instance = 0
async function page( { usage, bootstrap = {} } ) {
	resetBrowser( { usage } )
	Object.assign( globalThis.xfacets_search_data, bootstrap )
	const { createPinia, setActivePinia } = await import( 'pinia' )
	setActivePinia( createPinia() )
	const { useSearchStore } = await import( './src/stores/search-store.js?page=' + ( ++instance ) )
	const { SOURCES } = await import( './src/facet-usage/classifier.js' )
	const store = useSearchStore()
	store.facets = {
		cat: { id: 181, slug: 'cat', type: 'refinement_list', show_when: 'search_only', form_id: 84, values: [], selected_values: [], selected_values_excluded: [] },
		brand: { id: 111, slug: 'brand', type: 'refinement_list', show_when: 'always', form_id: 84, values: [], selected_values: [], selected_values_excluded: [] },
		color: { id: 171, slug: 'color', type: 'refinement_list', show_when: 'always', form_id: 84, values: [], selected_values: [], selected_values_excluded: [] },
	}
	store.initial_load_data_from_server()
	await settle()
	return { store, SOURCES }
}

const uses = () => browser.posts.flatMap( ( body ) => body.events ).filter( ( event ) => 'use' === event.type ).map( ( event ) => event.facet_id )
const visits = () => browser.posts.flatMap( ( body ) => body.events ).filter( ( event ) => 'visit' === event.type )

test( 'hydration alone sends one eligible visit and no search', async () => {
	await page( { usage: true } )
	assert.equal( visits().length, 1 )
	assert.equal( visits()[0].token, 'signed-token' )
	assert.equal( browser.requests.length, 0 )
} )

test( 'a superseded response is ignored and its manual change counts with the latest one', async () => {
	const { store, SOURCES } = await page( { usage: true } )
	store.add_facet_value( 'brand', 'apple' )
	const first = store.search_products( { source: SOURCES.MANUAL, facet: 'brand' } )
	store.add_facet_value( 'color', 'red' )
	const second = store.search_products( { source: SOURCES.MANUAL, facet: 'color' } )

	browser.requests[1].resolve( response( { count: 3, brand: [ 'apple' ], color: [ 'red' ] } ) )
	await second
	browser.requests[0].resolve( response( { count: 9, brand: [ 'apple' ] } ) )
	await first
	await settle()

	assert.equal( store.count, 3, 'The older response overwrote the newer result.' )
	assert.deepEqual( store.facets.color.selected_values, [ 'red' ], 'The older response overwrote the newer selection.' )
	assert.match( dom.html, />3 products</, 'The older response replaced the newer results HTML.' )
	assert.deepEqual( uses().sort(), [ 111, 171 ] )
} )

test( 'a failed latest request discards pending uses; a zero-result success counts', async () => {
	const { store, SOURCES } = await page( { usage: true } )
	store.add_facet_value( 'brand', 'apple' )
	const failed = store.search_products( { source: SOURCES.MANUAL, facet: 'brand' } )
	browser.requests[0].resolve( response( { ok: false } ) )
	await failed
	await settle()
	assert.deepEqual( uses(), [] )

	store.add_facet_value( 'color', 'red' )
	const zero = store.search_products( { source: SOURCES.MANUAL, facet: 'color' } )
	browser.requests[1].resolve( response( { count: 0, brand: [ 'apple' ], color: [ 'red' ] } ) )
	await zero
	await settle()
	assert.deepEqual( uses(), [ 171 ] )
	assert.equal( store.count, 0 )
} )

test( 'non-manual sources, the category facet and a lost context never count', async () => {
	const { store, SOURCES } = await page( { usage: true } )
	const sources = [ SOURCES.SORT, SOURCES.PAGE, SOURCES.POPSTATE, SOURCES.CLEAR_ALL, SOURCES.HYDRATION, SOURCES.PROGRAMMATIC, SOURCES.SEARCH ]
	for ( const [ index, source ] of sources.entries() ) {
		const done = store.search_products( { source, facet: 'brand' } )
		browser.requests[ index ].resolve( response( { count: 5 } ) )
		await done
	}
	const category = store.search_products( { source: SOURCES.MANUAL, facet: 'cat' } )
	browser.requests[ sources.length ].resolve( response( { count: 5 } ) )
	await category
	const lost = store.search_products( { source: SOURCES.MANUAL, facet: 'brand' } )
	browser.requests[ sources.length + 1 ].resolve( response( { count: 5, context: null } ) )
	await lost
	await settle()
	assert.deepEqual( uses(), [] )
	assert.equal( visits().length, 1 )
} )

test( 'filtering is identical with facet usage on and off', async () => {
	const script = async ( usage ) => {
		const { store, SOURCES } = await page( { usage } )
		const steps = [
			[ () => store.add_facet_value( 'brand', 'apple' ), { source: SOURCES.MANUAL, facet: 'brand' }, { count: 4, brand: [ 'apple' ] } ],
			[ () => store.change_sorting( 'price-desc' ), { source: SOURCES.SORT }, { count: 4, brand: [ 'apple' ] } ],
			[ () => store.goto_page( 2 ), { source: SOURCES.PAGE }, { count: 4, brand: [ 'apple' ] } ],
			[ () => store.remove_facet_value( 'brand', 'apple' ), { source: SOURCES.MANUAL, facet: 'brand' }, { count: 0, context: null } ],
		]
		for ( const [ index, [ change, args, reply ] ] of steps.entries() ) {
			change()
			const done = store.search_products( args )
			browser.requests[ index ].resolve( response( reply ) )
			await done
		}
		await settle()
		return {
			requests: browser.requests.map( ( request ) => request.url ),
			url: window.location.href,
			count: store.count,
			selected: Object.fromEntries( Object.entries( store.facets ).map( ( [ slug, facet ] ) => [ slug, [ facet.selected_values, facet.selected_values_excluded ] ] ) ),
			html: dom.html,
			posts: browser.posts.length,
		}
	}
	const on = await script( true )
	const off = await script( false )
	assert.ok( on.posts > 0, 'The enabled run should have sent events.' )
	assert.equal( off.posts, 0, 'The disabled run sent events.' )
	delete on.posts
	delete off.posts
	assert.deepEqual( on, off )
	assert.ok( on.requests.every( ( url ) => ! url.includes( 'facet' + '_usage' ) && ! url.includes( 'signed-token' ) ), 'The product request carries facet-usage data.' )
} )

test( 'XFT-144: the rendered order is stable across refinements and never changes the request', async () => {
	const run = async ( order ) => {
		const { store, SOURCES } = await page( { usage: false } )
		store.facet_orders = { 84: order }
		const before = store.get_ordered_facets( 84 ).map( ( facet ) => facet.id )
		store.add_facet_value( 'brand', 'apple' )
		const done = store.search_products( { source: SOURCES.MANUAL, facet: 'brand' } )
		browser.requests[0].resolve( response( { count: 4, brand: [ 'apple' ] } ) )
		await done
		await settle()
		return {
			before,
			after: store.get_ordered_facets( 84 ).map( ( facet ) => facet.id ),
			request: browser.requests[0].url,
			selected: store.facets.brand.selected_values,
			count: store.count,
		}
	}
	const manual = await run( [ 171, 111, 181 ] )
	const configured = await run( [] )
	assert.deepEqual( manual.before, [ 171, 111, 181 ] )
	assert.deepEqual( manual.after, manual.before, 'A refinement moved a control.' )
	assert.deepEqual( configured.before, [ 181, 111, 171 ] )
	assert.equal( manual.request, configured.request, 'The product request depends on the order.' )
	assert.deepEqual( [ manual.selected, manual.count ], [ configured.selected, configured.count ] )
} )

test( 'XFT-81: the Query Debugger follows only the newest refinement, and only on an enabled page', async () => {
	const { store, SOURCES } = await page( { usage: false } )
	const events = []
	window.xfacets_debugger = {
		searchStarted: ( seq ) => events.push( [ 'started', seq ] ),
		searchSettled: ( seq, outcome ) => events.push( [ 'settled', seq, outcome.ok, outcome.replaced, outcome.receipt, outcome.code ] ),
	}
	xfacets_search_data.debugger = { nonce: 'rest-nonce' }

	const first = store.search_products( { source: SOURCES.MANUAL, facet: 'brand' } )
	const second = store.search_products( { source: SOURCES.MANUAL, facet: 'color' } )
	const receipt = { capture: { id: 'cap-2' }, payload: '{}', proof: 'p' }
	browser.requests[1].resolve( { ok: true, status: 200, json: async () => ( { ...await response( { count: 2 } ).json(), debugger: receipt } ) } )
	await second
	browser.requests[0].resolve( { ok: true, status: 200, json: async () => ( { ...await response( { count: 9 } ).json(), debugger: { capture: { id: 'cap-1' } } } ) } )
	await first
	await settle()

	assert.deepEqual( events, [ [ 'started', 1 ], [ 'started', 2 ], [ 'settled', 2, true, true, receipt, null ] ], 'A superseded response reached the debugger.' )
	assert.match( browser.requests[0].url, /[?&]xfacets_debug=1(&|$)/, 'An enabled refinement did not ask for its capture.' )
	assert.equal( browser.requests[0].headers['X-WP-Nonce'], 'rest-nonce', 'An enabled refinement did not authenticate.' )

	const failed = store.search_products( { source: SOURCES.MANUAL, facet: 'brand' } )
	browser.requests[2].resolve( { ok: false, status: 503, json: async () => ( { code: 'search_unavailable', retry_after: 30, debugger: { capture: { id: 'cap-3' } } } ) } )
	await failed
	await settle()
	assert.deepEqual( events.at( -1 ), [ 'settled', 3, false, false, { capture: { id: 'cap-3' } }, 'search_unavailable' ], 'A failed refinement was not reported truthfully.' )
	assert.match( dom.html, />2 products</, 'A failed refinement replaced the grid.' )

	delete window.xfacets_debugger
	delete xfacets_search_data.debugger
	const plain = store.search_products( { source: SOURCES.MANUAL, facet: 'brand' } )
	browser.requests[3].resolve( response( { count: 1 } ) )
	await plain
	assert.doesNotMatch( browser.requests[3].url, /xfacets_debug/, 'A normal page asked for a capture.' )
	assert.equal( browser.requests[3].headers['X-WP-Nonce'], undefined, 'A normal page sent a REST nonce.' )
} )

test( 'XFT-81: an expired debug nonce falls back to the public refinement instead of failing', async () => {
	const { store, SOURCES } = await page( { usage: false } )
	const events = []
	window.xfacets_debugger = { searchStarted() {}, searchSettled: ( seq, outcome ) => events.push( outcome ) }
	xfacets_search_data.debugger = { nonce: 'expired-nonce' }

	const done = store.search_products( { source: SOURCES.MANUAL, facet: 'brand' } )
	browser.requests[0].resolve( { ok: false, status: 403, json: async () => ( { code: 'rest_cookie_invalid_nonce' } ) } )
	for ( let i = 0; i < 20 && browser.requests.length < 2; i++ ) await settle()
	assert.equal( browser.requests.length, 2, 'The refinement was not retried.' )
	assert.doesNotMatch( browser.requests[1].url, /xfacets_debug/, 'The retry still asked for a capture.' )
	assert.equal( browser.requests[1].headers['X-WP-Nonce'], undefined, 'The retry still sent the expired nonce.' )
	browser.requests[1].resolve( response( { count: 5 } ) )
	await done
	await settle()
	assert.equal( store.count, 5, 'The storefront did not show the public result.' )
	assert.deepEqual( [ events[0].ok, events[0].replaced, events[0].receipt ], [ true, true, null ], 'The debugger was not told that no capture exists.' )
	delete window.xfacets_debugger
	delete xfacets_search_data.debugger
} )


test( 'explicit lexical bootstrap hydrates once without a second search and captures final facet context', async () => {
	const search = { mode: 'lexical', reason: 'unsupported_profile', window: null }
	const { store } = await page( { usage: false, bootstrap: { search, offset: 0 } } )
	assert.equal( store.search_metadata, true )
	assert.equal( store.search_mode, 'lexical' )
	assert.equal( store.search_window, null )
	assert.equal( store.count, 20 )
	const { captureSearchContext } = await import( './src/submitted-search.js' )
	assert.equal( store.search_context, captureSearchContext( store ).key )
	assert.equal( browser.requests.length, 0 )
	xfacets_search_data.count = 99
	// A second widget can register its facets after the first widget's bootstrap handshake.
	store.facets.extra = { id: 200, slug: 'extra', type: 'refinement_list', show_when: 'always', values: [], selected_values: [], selected_values_excluded: [] }
	xfacets_search_data.initial_facets.extra = { values: [ { slug: 'late' } ], selected_values: [], selected_values_excluded: [] }
	store.initial_load_data_from_server()
	assert.equal( store.facets.extra.values[0].slug, 'late' )
	assert.equal( store.count, 20 )
	assert.equal( browser.requests.length, 0 )
} )

test( 'malformed or unsupported first-render metadata fails closed without a fetch', async () => {
	for ( const search of [
		{ mode: 'lexical', reason: 'unknown', window: null },
		{ mode: 'lexical', reason: 'unsupported_profile', window: {} },
		{ mode: 'hybrid', reason: null, window: { limit: 100, available: 0, returned: 0, has_more: false, catalogue_total: null } },
	] ) {
		const { store } = await page( { usage: false, bootstrap: { search, offset: 0, count: search.mode === 'hybrid' ? null : 20 } } )
		assert.equal( store.search_metadata, false )
		assert.equal( store.search_mode, null )
		assert.equal( store.count, null )
		assert.equal( browser.requests.length, 0 )
	}
} )


test( 'a hook-changed first-render offset cannot relabel the requested page or trigger a retry', async () => {
	const { store } = await page( { usage: false, bootstrap: {
		search: { mode: 'lexical', reason: 'unsupported_profile', window: null }, offset: 20,
	} } )
	assert.equal( store.search_metadata, false )
	assert.equal( store.count, null )
	assert.equal( browser.requests.length, 0 )
} )

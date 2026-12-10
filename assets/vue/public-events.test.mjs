// XFT-194 Batch C: `xfacets:results-updated` and `xfacets:search-failed` from the real Pinia store,
// API client and public-events module, against a stubbed browser: two results containers that are
// real `EventTarget`s, a jQuery stand-in that replaces their HTML, and deferred fetch responses.
// Node's EventTarget has no DOM tree, so propagation to `document` is asserted by the event's
// flags here and observed for real in tests/integration/browser-events/results-events-browser.mjs.
// Run: node --test assets/vue/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'

const SEARCH_URL = 'https://shop.test/wp-json/xfacets/v1/search/products'

// --- Stubbed browser ------------------------------------------------------------------------

class Container extends EventTarget {
	constructor( id ) {
		super()
		this.id = id
		this.innerHTML = 'initial grid'
	}
}

const log = []
let containers = []

// Vue's DOM runtime probes `document.createElement` when it loads; nothing here renders.
globalThis.document = {
	querySelectorAll: ( selector ) => ( '.xfacets-search-results' === selector ? containers : [] ),
	createElement: () => ( {} ),
}

function wrap( elements, fragment ) {
	const api = {
		trigger( name ) { log.push( 'jquery:' + name ); return api },
		unblock() { return api },
		on() { return api },
		find( selector ) {
			if ( undefined === fragment ) return wrap( [] )
			const match = fragment.match( /<div class="xfacets-search-results">([\s\S]*)<\/div>/ )
			return wrap( [], match && '.xfacets-search-results' === selector ? match[ 1 ] : undefined )
		},
		html( value ) {
			if ( undefined === value ) return fragment
			elements.forEach( ( element ) => { element.innerHTML = value } )
			log.push( 'html' )
			return api
		},
	}
	return api
}
globalThis.jQuery = ( selector ) => {
	if ( 'string' === typeof selector && selector.startsWith( '<div>' ) ) {
		return wrap( [], selector.slice( 5, -6 ) )
	}
	return wrap( '.xfacets-search-results' === selector ? containers : [] )
}
globalThis.XKIT_Utils = { blockUI() {}, toast() { log.push( 'toast' ) } }
globalThis.xkit_params = { search_url: SEARCH_URL, ajax_failed: 'failed' }

const requests = []
globalThis.fetch = ( url, init = {} ) => {
	if ( 'POST' === init.method ) return Promise.resolve( { status: 202 } )
	return new Promise( ( resolve ) => requests.push( { url: String( url ), resolve } ) )
}

function resetBrowser( { initial = true, href = 'https://shop.test/shop/' } = {} ) {
	log.length = 0
	requests.length = 0
	containers = [ new Container( 'top' ), new Container( 'bottom' ) ]
	globalThis.xfacets_search_data = {
		facets_prefix: 'f_', limit: 12, page: 2, count: 20, sort: 'price-asc', rest_language: '',
		initial_facets: initial
			? { brand: { values: [ { slug: 'apple' } ], selected_values: [], selected_values_excluded: [] }, find: { values: [], selected_values: [ 'secret term' ], selected_values_excluded: [] } }
			: { brand: { values: [ { slug: 'apple' } ], selected_values: [], selected_values_excluded: [] } },
	}
	const win = {
		location: new URL( href ),
		xfacets_search_data: globalThis.xfacets_search_data,
		navigator: { webdriver: false },
		sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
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

const ok = ( count, html = '<div class="xfacets-search-results">' + count + ' products</div>' ) => ( {
	ok: true, status: 200,
	json: async () => ( { facets: { brand: { values: [ { slug: 'apple' } ], selected_values: [], selected_values_excluded: [] } }, count, offset: 0, html } ),
} )
const refused = ( body ) => ( { ok: false, status: 503, json: async () => body } )

const settle = async () => { for ( let i = 0; i < 6; i++ ) await new Promise( ( resolve ) => setImmediate( resolve ) ) }

/** Native events received, per container. */
function listen( names = [ 'xfacets:results-updated', 'xfacets:search-failed' ] ) {
	const received = []
	for ( const container of containers ) {
		for ( const name of names ) {
			container.addEventListener( name, ( event ) => {
				received.push( { name, target: container.id, detail: event.detail, bubbles: event.bubbles, cancelable: event.cancelable, composed: event.composed, html: container.innerHTML } )
				log.push( 'native:' + name + ':' + container.id )
			} )
		}
	}
	return received
}

let instance = 0
async function page( { initial = true, apps = 1, href } = {} ) {
	resetBrowser( { initial, href } )
	const { createPinia, setActivePinia } = await import( 'pinia' )
	setActivePinia( createPinia() )
	const { useSearchStore } = await import( './src/stores/search-store.js?events=' + ( ++instance ) )
	const { SOURCES } = await import( './src/facet-usage/classifier.js' )
	const store = useSearchStore()
	store.page = 2
	store.facets = {
		brand: { id: 111, slug: 'brand', type: 'refinement_list', show_when: 'always', form_id: 84, values: [], selected_values: [], selected_values_excluded: [] },
		find: { id: 112, slug: 'find', type: 'search', show_when: 'always', form_id: 84, values: [], selected_values: [], selected_values_excluded: [] },
	}
	const received = listen()
	for ( let i = 0; i < apps; i++ ) {
		store.initial_load_data_from_server()
	}
	return { store, SOURCES, received }
}

const KEYS = [ 'contract', 'requestId', 'source', 'count', 'page', 'perPage', 'sort' ]

test( 'a successful search notifies every container once, after the HTML swap and the legacy signal', async () => {
	const { store, SOURCES, received } = await page()
	await settle()
	received.length = 0
	log.length = 0

	// A real Vue post-flush watcher: the native event must come after Vue's flush.
	const { watch } = await import( 'vue' )
	const stop = watch( () => store.count, () => log.push( 'vue-flush' ), { flush: 'post' } )
	const done = store.search_products( { source: SOURCES.MANUAL } )
	requests[ 0 ].resolve( ok( 7 ) )
	await done
	await settle()
	stop()

	assert.deepEqual( received.map( ( r ) => r.target ), [ 'top', 'bottom' ] )
	assert.equal( received[ 0 ].detail, received[ 1 ].detail, 'Containers received different detail objects.' )
	assert.deepEqual( received[ 0 ].detail, { contract: 1, requestId: 1, source: 'manual', count: 7, page: 2, perPage: 12, sort: 'price-asc' } )
	assert.deepEqual( Object.keys( received[ 0 ].detail ), KEYS )
	assert.ok( Object.isFrozen( received[ 0 ].detail ) )
	assert.deepEqual( [ received[ 0 ].bubbles, received[ 0 ].cancelable, received[ 0 ].composed ], [ true, false, false ] )
	assert.deepEqual( received.map( ( r ) => r.html ), [ '7 products', '7 products' ], 'The grid was not replaced before the event.' )
	assert.deepEqual( log, [ 'html', 'jquery:xfacets-facets.search-done', 'vue-flush', 'native:xfacets:results-updated:top', 'native:xfacets:results-updated:bottom' ] )
} )

test( 'a failed search notifies failure only, keeps the grid and still fires the legacy signal', async () => {
	const { store, SOURCES, received } = await page()
	await settle()
	received.length = 0
	log.length = 0

	const done = store.search_products( { source: SOURCES.SORT } )
	requests[ 0 ].resolve( refused( { code: 'search_unavailable', retry_after: 30, message: 'Elasticsearch is down at 10.0.0.5' } ) )
	await done
	await settle()

	assert.deepEqual( received.map( ( r ) => [ r.name, r.target ] ), [ [ 'xfacets:search-failed', 'top' ], [ 'xfacets:search-failed', 'bottom' ] ] )
	assert.deepEqual( received[ 0 ].detail, { contract: 1, requestId: 1, source: 'sort', code: 'search_unavailable', retryAfter: 30 } )
	assert.ok( Object.isFrozen( received[ 0 ].detail ) )
	assert.deepEqual( received.map( ( r ) => r.html ), [ 'initial grid', 'initial grid' ] )
	assert.deepEqual( log, [ 'toast', 'jquery:xfacets-facets.search-done', 'native:xfacets:search-failed:top', 'native:xfacets:search-failed:bottom' ] )
	assert.equal( store.count, 20, 'A failure changed the count.' )
} )

test( 'failure codes and retry hints are bounded; text never leaks', async () => {
	for ( const [ body, code, retry ] of [
		[ { code: 'rate_limited', retry_after: 12.7 }, 'rate_limited', 12 ],
		[ { code: 'Bad Code!', retry_after: -5 }, 'request_failed', 0 ],
		[ { code: '<script>', retry_after: 'soon' }, 'request_failed', 0 ],
		[ {}, 'request_failed', 0 ],
	] ) {
		const { store, received } = await page()
		await settle()
		received.length = 0
		const done = store.search_products()
		requests[ 0 ].resolve( refused( body ) )
		await done
		assert.deepEqual( [ received[ 0 ].detail.code, received[ 0 ].detail.retryAfter ], [ code, retry ] )
		assert.equal( received[ 0 ].detail.source, 'programmatic' )
	}
} )

test( 'zero matches is a successful update', async () => {
	const { store, received } = await page()
	await settle()
	received.length = 0
	const done = store.search_products()
	requests[ 0 ].resolve( ok( 0, '<div class="xfacets-search-results"><p>No products</p></div>' ) )
	await done
	await settle()
	assert.deepEqual( received.map( ( r ) => [ r.name, r.detail.count ] ), [ [ 'xfacets:results-updated', 0 ], [ 'xfacets:results-updated', 0 ] ] )
} )

test( 'an unusable success fragment does not claim an update', async () => {
	const { store, received } = await page()
	await settle()
	received.length = 0
	const done = store.search_products()
	requests[ 0 ].resolve( ok( 9, '<p>maintenance page</p>' ) )
	await done
	await settle()
	assert.deepEqual( received.map( ( r ) => [ r.name, r.detail.code ] ), [ [ 'xfacets:search-failed', 'request_failed' ], [ 'xfacets:search-failed', 'request_failed' ] ] )
	assert.deepEqual( received.map( ( r ) => r.html ), [ 'initial grid', 'initial grid' ] )
} )

test( 'superseded responses and failures emit nothing, in either arrival order', async () => {
	for ( const order of [ [ 1, 0 ], [ 0, 1 ] ] ) {
		const { store, received } = await page()
		await settle()
		received.length = 0
		const first = store.search_products()
		const second = store.search_products()
		const replies = [ refused( { code: 'search_unavailable' } ), ok( 5 ) ]
		for ( const index of order ) {
			requests[ index ].resolve( replies[ index ] )
			await settle()
		}
		await Promise.all( [ first, second ] )
		await settle()
		assert.deepEqual( received.map( ( r ) => [ r.name, r.detail.requestId ] ), [ [ 'xfacets:results-updated', 2 ], [ 'xfacets:results-updated', 2 ] ], 'order ' + order )
	}
} )

test( 'a search started while Vue flushes cancels the pending receipt', async () => {
	const { store, received } = await page()
	await settle()
	received.length = 0
	// A component reacting to the new count starts another search during Vue's flush.
	const { watch } = await import( 'vue' )
	let started = false
	const stop = watch( () => store.count, () => {
		if ( ! started ) {
			started = true
			store.search_products()
		}
	}, { flush: 'post' } )
	const first = store.search_products()
	requests[ 0 ].resolve( ok( 3 ) )
	await first
	await settle()
	stop()
	assert.equal( started, true, 'The fixture did not start a search during the flush.' )
	assert.deepEqual( received, [], 'A response superseded during the flush still notified.' )
	requests[ 1 ].resolve( ok( 4 ) )
	await settle()
	assert.deepEqual( received.map( ( r ) => r.detail.requestId ), [ 2, 2 ] )
} )

test( 'a listener starting another search cannot change what the next container receives', async () => {
	const { store, received } = await page()
	await settle()
	received.length = 0
	let mutated = null
	containers[ 0 ].addEventListener( 'xfacets:results-updated', ( event ) => {
		store.search_products()
		try {
			event.detail.count = 999
		} catch ( error ) {
			mutated = error instanceof TypeError
		}
	} )
	const done = store.search_products()
	requests[ 0 ].resolve( ok( 6 ) )
	await done
	await settle()
	assert.equal( received.filter( ( r ) => 1 === r.detail.requestId ).length, 2, 'The second container lost its receipt.' )
	assert.equal( received[ 0 ].detail, received[ 1 ].detail )
	assert.equal( received[ 1 ].detail.count, 6 )
	assert.equal( mutated, true, 'The detail was writable.' )
	assert.equal( store.count, 6, 'A listener changed the store through the detail.' )
} )

test( 'hydration from a complete bootstrap notifies once, however many form apps hydrate', async () => {
	const { received } = await page( { apps: 3 } )
	await settle()
	assert.deepEqual( received.map( ( r ) => r.target ), [ 'top', 'bottom' ] )
	assert.deepEqual( received[ 0 ].detail, { contract: 1, requestId: 0, source: 'hydration', count: 20, page: 2, perPage: 12, sort: 'price-asc' } )
	assert.equal( requests.length, 0, 'Hydration started a request.' )
} )

test( 'missing bootstrap data lets the follow-up search supply the first update', async () => {
	const { received } = await page( { initial: false, apps: 2 } )
	await settle()
	assert.deepEqual( received, [], 'A premature page-load event fired.' )
	assert.equal( requests.length, 2, 'Hydration requests changed (one per form app, as before).' )
	requests[ 0 ].resolve( ok( 8 ) )
	requests[ 1 ].resolve( ok( 9 ) )
	await settle()
	assert.deepEqual( received.map( ( r ) => [ r.detail.requestId, r.detail.source, r.detail.count ] ), [ [ 2, 'hydration', 9 ], [ 2, 'hydration', 9 ] ] )
} )

test( 'a search starting before the page-load event dispatches cancels it', async () => {
	resetBrowser()
	const { createPinia, setActivePinia } = await import( 'pinia' )
	setActivePinia( createPinia() )
	const { useSearchStore } = await import( './src/stores/search-store.js?events=' + ( ++instance ) )
	const store = useSearchStore()
	store.facets = { brand: { id: 111, slug: 'brand', type: 'refinement_list', show_when: 'always', form_id: 84, values: [], selected_values: [], selected_values_excluded: [] } }
	const received = listen()
	store.initial_load_data_from_server()
	store.search_products()
	await settle()
	assert.deepEqual( received, [] )
	requests[ 0 ].resolve( ok( 1 ) )
	await settle()
	assert.deepEqual( received.map( ( r ) => r.detail.requestId ), [ 1, 1 ] )
} )

test( 'details carry only scalars: no keyword, selection or URL, and normalized source and sort', async () => {
	const { store, received } = await page( { href: 'https://shop.test/shop/?xfacets_q=secret+phrase&f_brand=apple&mk=abc123' } )
	await settle()
	store.facets.find.selected_values = [ 'hidden term' ]
	store.facets.brand.selected_values = [ 'apple' ]
	store.sort = 'cheapest-first'
	received.length = 0
	const done = store.search_products( { source: 'weird' } )
	requests[ 0 ].resolve( ok( 2 ) )
	await done
	await settle()
	const detail = received[ 0 ].detail
	const json = JSON.stringify( detail )
	for ( const needle of [ 'secret', 'hidden', 'apple', 'shop.test', 'abc123', 'xfacets_q' ] ) {
		assert.equal( json.includes( needle ), false, needle + ' leaked into the detail.' )
	}
	assert.deepEqual( [ detail.source, detail.sort ], [ 'programmatic', 'relevance' ] )
	for ( const key of [ 'contract', 'requestId', 'count', 'page', 'perPage' ] ) {
		assert.ok( Number.isInteger( detail[ key ] ), key + ' is not an integer.' )
	}
	assert.ok( requests[ 0 ].url.includes( 'f_sort=cheapest-first' ), 'The functional request sort was changed.' )
} )

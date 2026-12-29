// Optional submitted-search consumer: actual Pinia actions/API, deferred fetch and synthetic DOM.
// Run: node --test assets/vue/tests/submitted-search.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'
import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'

let html = 'initial grid'
let requests = []
let events = []
let legacy = []
let legacy_handler
const container = { dispatchEvent: ( event ) => events.push( event ) }
globalThis.document = { createElement: () => ( {} ), querySelectorAll: () => [ container ] }
globalThis.jQuery = ( selector ) => {
	const fragment = 'string' === typeof selector && selector.startsWith( '<div>' ) ? selector.slice( 5, -6 ) : undefined
	const wrap = ( content ) => ( {
		trigger( name ) { legacy.push( name ); legacy_handler?.( name ); return this }, unblock() { return this }, on() { return this },
		find() { return wrap( content?.match( /<div class="xfacets-search-results">([\s\S]*)<\/div>/ )?.[1] ) },
		html( value ) { if ( undefined === value ) return content; html = value; return this },
	} )
	return wrap( fragment )
}
globalThis.XKIT_Utils = { blockUI() {}, toast() {} }
globalThis.xkit_params = { search_url: 'https://shop.test/wp-json/xfacets/v1/search/products', ajax_failed: 'failed' }
globalThis.fetch = ( url ) => new Promise( ( resolve ) => requests.push( { url: String( url ), resolve } ) )

let instance = 0
async function page() {
	html = 'initial grid'; requests = []; events = []; legacy = []; legacy_handler = undefined
	globalThis.xfacets_search_data = {
		facets_prefix: 'f_', limit: 20, page: 1, count: 800, rest_language: 'en', initial_facets: {},
	}
	globalThis.window = { location: new URL( 'https://shop.test/shop/?xfacets_q=book' ), addEventListener() {} }
	globalThis.history = {
		pushState( state, title, url ) { window.location = new URL( url ) },
		replaceState( state, title, url ) { window.location = new URL( url ) },
	}
	const { createPinia, setActivePinia } = await import( 'pinia' )
	setActivePinia( createPinia() )
	const { useSearchStore } = await import( '../src/stores/search-store.js?submitted=' + ++instance )
	const store = useSearchStore()
	store.count = 800
	store.facets = {
		brand: { id: 1, slug: 'brand', form_id: 1, type: 'refinement_list', values: [ { slug: 'a', count: 80 } ], selected_values: [], selected_values_excluded: [] },
		pin: { id: 2, slug: 'pin', form_id: 2, type: 'refinement_list', show_when: 'hidden', values: [], selected_values: [ 'books' ], selected_values_excluded: [] },
	}
	store.page_context = { pin: { selected_values: [ 'books' ], selected_values_excluded: [] } }
	return { store, useSearchStore }
}

function payload( { available = 100, page = 1, size = 20, mode = 'hybrid', metadata = true, label = 'new grid' } = {} ) {
	const offset = ( page - 1 ) * size
	const returned = Math.min( size, Math.max( 0, available - offset ) )
	return {
		count: 'hybrid' === mode ? null : 800,
		...( 'hybrid' === mode ? { facet_scope: 'lexical' } : {} ),
		offset,
		html: '<div class="xfacets-search-results">' + label + '</div>',
		facets: { brand: { values: [ { slug: 'a', count: 9 } ], selected_values: [], selected_values_excluded: [] } },
		...( metadata ? { search: {
			mode, reason: 'hybrid' === mode ? null : 'unsupported_profile',
			window: 'hybrid' === mode ? { limit: 100, available, returned, has_more: offset + returned < available, catalogue_total: null } : null,
		} } : {} ),
	}
}

async function reply( promise, data, index = requests.length - 1 ) {
	requests[index].resolve( { ok: true, status: 200, json: async () => data } )
	await promise
	await new Promise( ( resolve ) => setImmediate( resolve ) )
}

test( 'hybrid windows preserve null totals, exact facets and legacy notification, without native count events', async () => {
	for ( const available of [ 0, 7, 100 ] ) {
		const { store, useSearchStore } = await page()
		assert.equal( useSearchStore(), store, 'Widgets must share one store.' )
		await reply( store.search_products(), payload( { available } ) )
		assert.equal( store.count, null )
		assert.equal( store.search_mode, 'hybrid' )
		assert.equal( store.search_window.available, available )
		assert.equal( store.pagination_pages, Math.ceil( available / 20 ) )
		assert.equal( store.facets.brand.values[0].count, 9 )
		assert.equal( store.facet_scope, 'lexical' )
		assert.equal( html, 'new grid' )
		assert.deepEqual( events, [] )
		assert.deepEqual( legacy, [ 'xfacets-facets.search-done' ] )
	}
} )

test( 'stable hybrid context accepts bounded pages including the final page', async () => {
	const { store } = await page()
	await reply( store.search_products(), payload( { available: 43 } ) )
	store.goto_page( 2 )
	await reply( store.search_products(), payload( { available: 43, page: 2, label: 'page 2' } ) )
	assert.equal( store.offset, 20 )
	assert.equal( store.search_window.has_more, true )
	assert.equal( html, 'page 2' )
	store.goto_page( 3 )
	await reply( store.search_products(), payload( { available: 43, page: 3, label: 'last page' } ) )
	assert.equal( store.search_window.returned, 3 )
	assert.equal( store.search_window.has_more, false )
	assert.equal( store.pagination_pages, 3 )
	assert.equal( store.count, null )
	assert.deepEqual( events, [] )
} )

test( 'the gateway-produced hybrid fixture supplies the exact public window without a catalogue total', async () => {
	const { store } = await page()
	const fixture = JSON.parse( readFileSync( new URL( '../../../tests/fixtures/submitted-search-hybrid-v2.json', import.meta.url ), 'utf8' ) )
	const data = payload( { available: 2 } )
	data.search = fixture.search
	await reply( store.search_products(), data )
	assert.deepEqual( JSON.parse( JSON.stringify( store.search_window ) ), fixture.search.window )
	assert.equal( store.count, null )
	assert.equal( store.pagination_pages, 1 )
	assert.deepEqual( events, [] )
} )

test( 'aligned page sizes reach the complete bounded window including final partial slices', async () => {
	for ( const size of [ 1, 2, 3, 4, 5, 10, 12, 17, 20, 48 ] ) {
		const { store } = await page()
		store.limit = size
		await reply( store.search_products(), payload( { size } ) )
		const pages = Math.ceil( 100 / size )
		assert.equal( store.pagination_pages, pages )
		store.goto_page( pages )
		await reply( store.search_products(), payload( { size, page: pages, label: 'last window' } ) )
		assert.equal( store.offset, ( pages - 1 ) * size )
		assert.equal( store.search_window.returned, 100 - ( pages - 1 ) * size )
		assert.equal( store.search_window.has_more, false )
		assert.equal( html, 'last window' )
	}
	for ( const size of [ 49, 100, 101 ] ) {
		const { store } = await page()
		store.limit = size
		await reply( store.search_products(), payload( { size } ) )
		assert.equal( html, 'initial grid' )
		assert.equal( store.search_mode, null )
		assert.equal( store.offset, 0 )
		assert.equal( events.at( -1 ).detail.code, 'request_failed' )
	}
} )

test( 'size48 renders all three slices and refuses responses past the bounded window', async () => {
	const { store } = await page()
	store.limit = 48
	for ( const [ page_number, returned ] of [ [ 1, 48 ], [ 2, 48 ], [ 3, 4 ] ] ) {
		if ( page_number > 1 ) store.goto_page( page_number )
		await reply( store.search_products(), payload( { size: 48, page: page_number, label: 'wide ' + page_number } ) )
		assert.equal( store.search_window.returned, returned )
		assert.equal( store.search_window.has_more, page_number < 3 )
		assert.equal( store.pagination_pages, 3 )
		assert.equal( store.count, null )
		assert.equal( html, 'wide ' + page_number )
	}
	const calls = requests.length
	store.goto_page( 4 )
	await reply( store.search_products(), payload( { size: 48, page: 4, label: 'outside window' } ) )
	assert.equal( html, 'wide 3' )
	assert.equal( requests.length, calls + 1 )
	assert.equal( events.at( -1 ).detail.code, 'request_failed' )
} )

test( 'wide windows preserve final partial, empty slice and empty-universe semantics', async () => {
	for ( const [ available, page_number, returned, pages ] of [ [ 99, 3, 3, 3 ], [ 96, 3, 0, 2 ], [ 0, 1, 0, 0 ] ] ) {
		const { store } = await page()
		store.limit = 48
		if ( page_number > 1 ) {
			await reply( store.search_products(), payload( { size: 48, available } ) )
			store.goto_page( page_number )
		}
		await reply( store.search_products(), payload( { size: 48, available, page: page_number } ) )
		assert.equal( store.search_window.returned, returned )
		assert.equal( store.search_window.has_more, false )
		assert.equal( store.pagination_pages, pages )
		assert.equal( store.count, null )
	}
} )

test( 'actual provider extended fixture supplies the final four candidates metadata', async () => {
	const { store } = await page()
	store.limit = 48
	await reply( store.search_products(), payload( { size: 48 } ) )
	store.goto_page( 3 )
	const fixture = JSON.parse( readFileSync( new URL( '../../../tests/fixtures/submitted-search-extended-window-v2.json', import.meta.url ), 'utf8' ) )
	const data = payload( { size: 48, page: 3 } ); data.search = fixture.search
	await reply( store.search_products(), data )
	assert.equal( store.offset, 96 )
	assert.equal( store.search_window.returned, fixture.result.hits.hits.length )
	assert.equal( store.search_window.returned, 4 )
	assert.equal( store.pagination_pages, 3 )
	assert.equal( store.count, null )
} )

test( 'malformed metadata fails before any result, count or facet write', async () => {
	const mutations = [
		( d ) => { d.search = null }, ( d ) => { d.search = [] },
		( d ) => { d.search.extra = 1 }, ( d ) => { d.search.mode = 'semantic' },
		( d ) => { d.search.reason = 'private failure details' },
		( d ) => { d.search.window = [] }, ( d ) => { d.search.window = null },
		( d ) => { d.search.window.extra = true }, ( d ) => { d.search.window.limit = 99 },
		( d ) => { d.search.window.available = 101 }, ( d ) => { d.search.window.available = -1 },
		( d ) => { d.search.window.available = '100' }, ( d ) => { d.search.window.available = 1.2 },
		( d ) => { d.search.window.returned = 19 }, ( d ) => { d.search.window.returned = null },
		( d ) => { d.search.window.has_more = 1 }, ( d ) => { d.search.window.has_more = null },
		( d ) => { d.search.window.has_more = false }, ( d ) => { d.search.window.catalogue_total = 100 },
		( d ) => { d.count = 100 }, ( d ) => { d.offset = 1 }, ( d ) => { d.offset = '0' },
		( d ) => { d.facets = [] }, ( d ) => { d.html = null },
		( d ) => { delete d.facet_scope }, ( d ) => { d.facet_scope = 'hybrid' },
		( d ) => { d.facet_scope = null }, ( d ) => { d.facet_scope = [ 'lexical' ] },
		( d ) => { d.offset = -1 }, ( d ) => { d.search.window.returned = 21 },
		( d ) => { d.search.mode = 'lexical'; d.search.reason = null; d.search.window = null; d.count = 2 },
		( d ) => { d.search.mode = 'lexical'; d.search.reason = 'semantic_unavailable'; d.search.window = null; d.count = null },
	]
	for ( const mutate of mutations ) {
		const { store } = await page()
		const data = payload()
		mutate( data )
		await reply( store.search_products(), data )
		assert.equal( store.count, 800 )
		assert.equal( store.offset, 0 )
		assert.equal( store.facets.brand.values[0].count, 80 )
		assert.equal( html, 'initial grid' )
		assert.equal( events.at( -1 ).detail.code, 'request_failed' )
	}
} )

test( 'hybrid metadata refuses invalid page/size types and range', async () => {
	for ( const [ page_number, size ] of [ [ 0, 20 ], [ 1.5, 20 ], [ '1', 20 ], [ 1, 0 ], [ 1, 49 ], [ 1, '20' ] ] ) {
		const { store } = await page()
		store.page = page_number; store.limit = size
		await reply( store.search_products(), payload() )
		assert.equal( html, 'initial grid' )
		assert.equal( events.at( -1 ).detail.code, 'request_failed' )
	}
} )

test( 'later-page mode changes clear rankings, window and pagination without retry or count update', async () => {
	for ( const first of [ 'hybrid', 'lexical' ] ) {
		for ( const metadata of [ true, false ] ) {
			if ( 'lexical' === first && ! metadata ) continue
			const { store } = await page()
			await reply( store.search_products(), payload( { mode: first } ) )
			events = []
			store.goto_page( 2 )
			await reply( store.search_products(), payload( { mode: 'hybrid' === first ? 'lexical' : 'hybrid', page: 2, metadata } ) )
			assert.equal( requests.length, 2 )
			assert.equal( html, '' )
			assert.equal( store.page, 1 )
			assert.equal( store.offset, 0 )
			assert.equal( store.count, null )
			assert.equal( store.search_window, null )
			assert.equal( store.pagination_pages, 0 )
			assert.equal( window.location.searchParams.get( 'f_page' ), '1' )
			assert.deepEqual( events.map( ( e ) => e.type ), [ 'xfacets:search-failed' ] )
		}
	}
} )

test( 'hybrid candidate-set drift on a later page resets instead of relabelling the old window', async () => {
	const { store } = await page()
	await reply( store.search_products(), payload() )
	store.goto_page( 2 )
	await reply( store.search_products(), payload( { available: 80, page: 2 } ) )
	assert.equal( html, '' )
	assert.equal( store.page, 1 )
	assert.equal( requests.length, 2 )
} )

test( 'context changes clear controlled results and request the first page once', async () => {
	for ( const mutate of [
		( s ) => { window.location.searchParams.set( 'xfacets_q', 'new query' ) },
		( s ) => { window.location.pathname = '/other/' },
		( s ) => { window.location.searchParams.set( 'unknown_context', 'new' ) },
		( s ) => { window.location.searchParams.set( 'f_unregistered', 'new' ) },
		( s ) => { s.facets.brand.selected_values = [ 'a' ] },
		( s ) => { xfacets_search_data.rest_language = 'de' },
		( s ) => { s.facets.pin.selected_values = [ 'other' ] },
		( s ) => { s.page_context.pin.selected_values = [ 'other' ] },
		( s ) => { s.sort = 'price' },
		( s ) => { s.limit = 10 },
	] ) {
		const { store } = await page()
		await reply( store.search_products(), payload() )
		store.goto_page( 2 )
		mutate( store )
		const done = store.search_products()
		assert.equal( html, '' )
		assert.equal( store.page, 1 )
		assert.equal( new URL( requests[1].url ).searchParams.get( 'f_page' ), '1' )
		await reply( done, payload( { size: store.limit, label: 'new context' } ) )
		assert.equal( html, 'new context' )
		assert.equal( requests.length, 2 )
	}
} )

test( 'unsent query/language/facet/hidden context/sort/limit/page edits make responses stale', async () => {
	for ( const mutate of [
		( s ) => { window.location.searchParams.set( 'xfacets_q', 'unsent query' ) },
		( s ) => { window.location.pathname = '/other/' },
		( s ) => { xfacets_search_data.rest_language = 'de' },
		( s ) => { s.facets.brand.selected_values.push( 'b' ) },
		( s ) => { s.page_context.pin.selected_values.push( 'other' ) },
		( s ) => { s.sort = 'rating' }, ( s ) => { s.limit = 10 }, ( s ) => { s.page = 2 },
	] ) {
		const { store } = await page()
		const done = store.search_products()
		const request_url = requests[0].url
		mutate( store )
		await reply( done, payload() )
		assert.equal( html, 'initial grid' )
		assert.equal( store.count, 800 )
		assert.deepEqual( events, [] )
		assert.deepEqual( legacy, [] )
		assert.equal( requests[0].url, request_url )
	}
} )

test( 'latest-request and snapshot checks prevent out-of-order DOM/state/events', async () => {
	const { store } = await page()
	const first = store.search_products()
	store.facets.brand.selected_values.push( 'b' )
	const second = store.search_products()
	const latest = payload( { label: 'latest' } )
	latest.facets.brand.selected_values = [ 'b' ]
	await reply( second, latest, 1 )
	await reply( first, payload( { label: 'stale' } ), 0 )
	assert.equal( html, 'latest' )
	assert.deepEqual( legacy, [ 'xfacets-facets.search-done' ] )
	assert.deepEqual( store.facets.brand.selected_values, [ 'b' ] )
	assert.deepEqual( events, [] )
} )

test( 'independent Pinia stores accept their simultaneous requests without sharing mode or cancellation', async () => {
	const { store: first_store, useSearchStore } = await page()
	const { createPinia, setActivePinia } = await import( 'pinia' )
	setActivePinia( createPinia() )
	const second_store = useSearchStore()
	second_store.facets = JSON.parse( JSON.stringify( first_store.facets ) )
	second_store.page_context = JSON.parse( JSON.stringify( first_store.page_context ) )
	const first = first_store.search_products()
	const second = second_store.search_products()
	await reply( second, payload( { mode: 'lexical' } ), 1 )
	await reply( first, payload(), 0 )
	assert.equal( first_store.search_mode, 'hybrid' )
	assert.equal( first_store.count, null )
	assert.equal( second_store.search_mode, 'lexical' )
	assert.equal( second_store.search_window, null )
	assert.equal( second_store.count, 800 )
	assert.equal( legacy.length, 2 )
} )

test( 'an unsent context edit invalidates accepted hybrid state when an in-flight response settles', async () => {
	const { store } = await page()
	await reply( store.search_products(), payload() )
	store.goto_page( 2 )
	const done = store.search_products()
	window.location.searchParams.set( 'xfacets_q', 'unsent' )
	await reply( done, payload( { page: 2, label: 'stale' } ) )
	assert.equal( html, '' )
	assert.equal( store.search_mode, null )
	assert.equal( store.search_window, null )
	assert.equal( store.offset, 0 )
	assert.equal( store.page, 1 )
	assert.deepEqual( events, [] )
	assert.equal( legacy.length, 1 )
	assert.equal( requests.length, 2 )
} )

test( 'repeated widget hydration cannot replace the controlled result with bootstrap totals', async () => {
	const { store } = await page()
	await reply( store.search_products(), payload() )
	store.initial_load_data_from_server()
	assert.equal( store.count, null )
	assert.equal( store.search_window.available, 100 )
	assert.equal( html, 'new grid' )
	assert.equal( requests.length, 1 )
	assert.deepEqual( events, [] )
} )

test( 'an unsent context edit during the Vue flush suppresses the legacy native count event', async () => {
	const { store } = await page()
	const { watch } = await import( 'vue' )
	const stop = watch( () => store.count, () => { window.location.searchParams.set( 'xfacets_q', 'unsent' ) }, { flush: 'post' } )
	const data = payload( { mode: 'lexical', metadata: false } )
	data.count = 5
	await reply( store.search_products(), data )
	stop()
	assert.deepEqual( events, [] )
} )

test( 'a synchronous legacy listener cannot relabel the accepted context for the native count event', async () => {
	const { store } = await page()
	legacy_handler = () => { window.location.searchParams.set( 'xfacets_q', 'unsent' ) }
	await reply( store.search_products(), payload( { mode: 'lexical', metadata: false } ) )
	assert.deepEqual( events, [] )
} )

test( 'a missing replacement fragment cannot relabel an accepted hybrid ranking as lexical', async () => {
	const { store } = await page()
	await reply( store.search_products(), payload() )
	const data = payload( { mode: 'lexical', metadata: false } )
	data.html = '<p>not a results fragment</p>'
	await reply( store.search_products(), data )
	assert.equal( html, 'new grid' )
	assert.equal( store.search_mode, 'hybrid' )
	assert.equal( store.count, null )
	assert.equal( store.search_window.available, 100 )
	assert.equal( events.at( -1 ).type, 'xfacets:search-failed' )
} )

test( 'missing metadata after a controlled result still requires a truthful lexical payload', async () => {
	for ( const mutate of [
		( d ) => { d.count = null }, ( d ) => { d.count = -1 }, ( d ) => { d.count = '5' },
		( d ) => { d.offset = 1 }, ( d ) => { d.facets = [] }, ( d ) => { d.html = null },
	] ) {
		const { store } = await page()
		await reply( store.search_products(), payload() )
		const data = payload( { mode: 'lexical', metadata: false } )
		mutate( data )
		await reply( store.search_products(), data )
		assert.equal( store.search_mode, 'hybrid' )
		assert.equal( store.count, null )
		assert.equal( html, 'new grid' )
		assert.equal( events.at( -1 ).type, 'xfacets:search-failed' )
	}
} )

test( 'an initial later-page hybrid response cannot relabel the server-rendered lexical ranking', async () => {
	const { store } = await page()
	store.goto_page( 2 )
	await reply( store.search_products(), payload( { page: 2 } ) )
	assert.equal( html, '' )
	assert.equal( store.count, null )
	assert.equal( store.page, 1 )
	assert.equal( requests.length, 1 )
	assert.equal( events.at( -1 ).type, 'xfacets:search-failed' )
} )

test( 'transport receives a defensive facet copy and cannot mutate submitted store inputs', async () => {
	const { store } = await page()
	const { default: api } = await import( '../src/api.js' )
	const original = api.search_products
	let captured
	api.search_products = ( args ) => {
		captured = args
		args.facets.brand.values[0].count = 999
		return original( args )
	}
	try {
		const done = store.search_products()
		assert.notEqual( captured.facets, store.facets )
		assert.equal( store.facets.brand.values[0].count, 80 )
		store.facets.brand.selected_values.push( 'later' )
		assert.deepEqual( captured.facets.brand.selected_values, [] )
		await reply( done, payload() )
		assert.equal( html, 'initial grid' )
	} finally { api.search_products = original }
} )

test( 'ordinary v1 retains exact facets/count/offset/native event and unrestricted lexical pagination', async () => {
	for ( const metadata of [ false, true ] ) {
		const { store } = await page()
		store.limit = 24; store.page = 9
		const data = payload( { mode: 'lexical', metadata, page: 9, size: 24 } )
		if ( metadata ) data.search.reason = 'unsupported_window'
		await reply( store.search_products(), data )
		assert.equal( store.count, 800 )
		assert.equal( store.offset, 192 )
		assert.equal( store.facets.brand.values[0].count, 9 )
		assert.equal( store.pagination_pages, 34 )
		assert.equal( html, 'new grid' )
		assert.deepEqual( events.map( ( e ) => e.detail ), [ { contract: 1, requestId: 1, source: 'programmatic', count: 800, page: 9, perPage: 24, sort: 'relevance' } ] )
	}
} )

test( 'a first-page mode switch replaces the ranking, and no-metadata never reuses a hybrid count', async () => {
	const { store } = await page()
	await reply( store.search_products(), payload() )
	await reply( store.search_products(), payload( { mode: 'lexical', metadata: false, label: 'lexical' } ) )
	assert.equal( store.search_window, null )
	assert.equal( store.facet_scope, null )
	assert.equal( store.count, 800 )
	assert.equal( html, 'lexical' )
	assert.deepEqual( events.map( ( e ) => e.detail.count ), [ 800 ] )
	await reply( store.search_products(), payload( { label: 'hybrid again' } ) )
	assert.equal( store.count, null )
	assert.equal( html, 'hybrid again' )
	assert.deepEqual( events.map( ( e ) => e.detail.count ), [ 800 ] )
} )


test( 'hybrid bootstrap hydrates exact keyword facets and a nullable total without fetch or exact-count notification', async () => {
	for ( const available of [ 0, 7, 100 ] ) {
		const { store } = await page()
		const data = payload( { available } )
		Object.assign( xfacets_search_data, { count: null, offset: 0, search: data.search, facet_scope: 'lexical', initial_facets: data.facets } )
		// The hidden pin is absent: hybrid bootstrap must not issue a hydration query.
		store.initial_load_data_from_server()
		await new Promise( ( resolve ) => setImmediate( resolve ) )
		assert.equal( store.count, null )
		assert.equal( store.search_mode, 'hybrid' )
		assert.equal( store.facet_scope, 'lexical' )
		assert.equal( store.search_window.available, available )
		assert.equal( store.pagination_pages, Math.ceil( available / 20 ) )
		assert.equal( store.facets.brand.values[0].count, 9 )
		assert.equal( requests.length, 0 )
		assert.deepEqual( events, [] )
		assert.equal( html, 'initial grid' )
		store.initial_load_data_from_server()
		assert.equal( store.count, null )
		assert.equal( store.search_window.available, available )
		assert.equal( requests.length, 0 )
	}
} )

test( 'hybrid bootstrap rejects missing or incompatible lexical facet scope before hydration', async () => {
	for ( const scope of [ undefined, null, 'hybrid', [ 'lexical' ] ] ) {
		const { store } = await page()
		const data = payload()
		Object.assign( xfacets_search_data, { count: null, offset: 0, search: data.search, initial_facets: data.facets } )
		if ( undefined !== scope ) xfacets_search_data.facet_scope = scope
		store.initial_load_data_from_server()
		assert.equal( store.search_mode, null )
		assert.equal( store.facet_scope, null )
		assert.equal( store.facets.brand.values[0].count, 80 )
		assert.equal( requests.length, 0 )
	}
} )


test( 'missing hybrid keyword aggregations clear stale facet counts without a follow-up query', async () => {
	for ( const bootstrap of [ false, true ] ) {
		const { store } = await page()
		store.facets.brand.selected_values = [ 'a' ]
		store.facets_ever_available.brand = true
		const data = payload()
		data.facets = {}
		if ( bootstrap ) {
			Object.assign( xfacets_search_data, { count: null, offset: 0, search: data.search, facet_scope: 'lexical', initial_facets: {} } )
			store.initial_load_data_from_server()
		} else {
			await reply( store.search_products(), data )
		}
		assert.deepEqual( store.facets.brand.values, [] )
		assert.deepEqual( store.facets.brand.selected_values, [ 'a' ] )
		assert.equal( store.facet_was_ever_available( 'brand' ), false )
		assert.equal( store.count, null )
		assert.equal( requests.length, bootstrap ? 0 : 1 )
	}
} )


test( 'first Next after hybrid bootstrap preserves the ranking when history serializes sort and hidden context', async () => {
	for ( const sort of [ 'relevance', 'relevance-desc' ] ) {
		const { store } = await page()
		store.limit = 10
		store.sort = sort
		const data = payload( { available: 12, size: 10 } )
		Object.assign( xfacets_search_data, { count: null, offset: 0, search: data.search, facet_scope: 'lexical', initial_facets: data.facets } )
		store.initial_load_data_from_server()
		assert.equal( requests.length, 0 )
		store.goto_page( 2 )
		const done = store.search_products()
		assert.equal( store.page, 2 )
		assert.equal( new URL( requests[0].url ).searchParams.get( 'f_page' ), '2' )
		await reply( done, payload( { available: 12, size: 10, page: 2, label: 'last two products' } ) )
		assert.equal( store.offset, 10 )
		assert.equal( store.search_window.returned, 2 )
		assert.equal( store.search_window.has_more, false )
		assert.equal( store.count, null )
		assert.equal( html, 'last two products' )
		assert.equal( requests.length, 1 )
		assert.deepEqual( events, [] )
	}
} )


test( 'the actual facets component binds Next to the hydrated shared store and requests page two', async () => {
	const { store } = await page()
	store.limit = 10
	const data = payload( { available: 12, size: 10 } )
	Object.assign( xfacets_search_data, { limit: 10, count: null, offset: 0, search: data.search, facet_scope: 'lexical', initial_facets: data.facets } )
	store.initial_load_data_from_server()
	const handlers = []
	// Run the component's actual setup/binding code with its imports supplied explicitly.
	// The synthetic DOM only records delegated listeners; the Pinia actions/API remain real.
	const source = readFileSync( new URL( '../src/apps/Facets.vue', import.meta.url ), 'utf8' )
	const setup = source.split( '<script setup>' )[1].split( '</script>' )[0].replace( /^import .*$/gm, '' )
	runInNewContext( setup, {
		jQuery: ( selector ) => ( { trigger() {}, on( event, delegated, handler ) { handlers.push( { selector, event, delegated, handler } ) } } ),
		defineProps: () => ( { form_id: 1 } ), useFacetComponent: () => ( {} ), useSearchStore: () => store,
		computed: ( callback ) => callback, nextTick: ( callback ) => callback(), xfacets_search_data,
		Events: { RESULTS_MOUNTED: 'xfacets-facets.mounted' }, SOURCES: { PAGE: 'page', SORT: 'sort' },
	} )
	const next = handlers.find( ( binding ) => binding.selector === '.xfacets-search-results' && binding.event === 'click' && binding.delegated.trim() === 'a.page-numbers' )
	assert.ok( next, 'The pagination listener must be bound during component setup.' )
	let prevented = false
	const done = new Promise( ( resolve ) => store.$onAction( ( { name, after } ) => { if ( name === 'search_products' ) after( resolve ) } ) )
	next.handler.call( { getAttribute: () => 'https://shop.test/shop/?xfacets_q=book&lang=en&f_paged=2' }, { preventDefault() { prevented = true } } )
	assert.equal( prevented, true )
	assert.equal( requests.length, 1 )
	assert.equal( store.page, 2 )
	await reply( done, payload( { available: 12, size: 10, page: 2, label: 'component last two' } ) )
	assert.equal( store.offset, 10 )
	assert.equal( store.search_window.returned, 2 )
	assert.equal( html, 'component last two' )
} )

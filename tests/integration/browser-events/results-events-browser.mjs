// XFT-194 Batch C browser smoke: `xfacets:results-updated` and `xfacets:search-failed` from the
// built `assets/vue/dist/facets.min.js` in a real headless Chrome, driven over CDP.
//
//   node tests/integration/browser-events/results-events-browser.mjs [receipts.json]
//
// Same approach as tests/integration/swatches/storefront-browser.mjs: the page, the bundle and
// every REST refinement are answered from this process through CDP request interception; no HTTP
// server, no network, synthetic data only. The page has two mounted copies of one filter form and
// two results containers; a listener on `document` records every native event with its target,
// flags, detail, the container HTML and the facet counter Vue rendered at that moment, and a
// legacy `xfacets-facets.search-done` handler records what it saw.
//
// Proves in the real Vue/Pinia runtime: native bubbling to `document` from each container, event
// flags, frozen identical detail per container, HTML replaced and Vue flushed before the native
// event while the legacy signal still fires earlier, one page-load event for two form apps,
// failure-only events that keep the grid, and no receipt for a superseded response. It does not
// exercise WordPress, PHP, the real REST route, real jQuery or other browsers.
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = join( dirname( fileURLToPath( import.meta.url ) ), '..', '..', '..' )
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const ORIGIN = 'https://shop.test'
const RECEIPTS = process.argv[ 2 ] || ''
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )
const BUNDLE = readFileSync( process.env.XFT_INT_BUNDLE || join( ROOT, 'assets/vue/dist/facets.min.js' ) )

const FACET = {
	id: 1, slug: 'color', title: 'Color', form_id: 84, type: 'refinement_list', display_type: 'checkbox', source: 'meta_field',
	source_value: { meta_field: 'color' }, show_when: 'always', show_see_more: false, limit_visible_terms: 20, order: 1,
	enable_exclude: false, use_swatches: false, values: [], selected_values: [], selected_values_excluded: [],
}
const STATE = { form_id: 84, facets: { color: FACET }, facet_order: [ 1 ], facet_order_source: 'configured' }

/** Rows whose counts change with every answered request, so a flushed render is observable. */
const rows = ( n, selected = [] ) => ( { values: [ { slug: 'black', label: 'Black', count: 100 + n }, { slug: 'white', label: 'White', count: 200 + n } ], selected_values: selected, selected_values_excluded: [] } )

// What the next REST requests answer, in order: { status, delay, body }.
const plan = []
let answered = 0
function nextReply( params ) {
	const step = plan.shift() || { status: 200, delay: 30 }
	const n = ++answered
	if ( 200 !== step.status ) {
		return { ...step, body: step.body }
	}
	const count = step.count ?? n
	return { ...step, body: { facets: { color: rows( n, params.getAll( 'f_color[]' ) ) }, count, offset: 0, html: '<div class="xfacets-search-results">grid ' + n + ' with ' + count + ' products</div>' } }
}

const PAGE = `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body>
<div class="xfacets-search-facets">
<div class="xfacets-form-app form-id-84" id="copy-a" data-state='${ JSON.stringify( STATE ) }'></div>
<div class="xfacets-form-app form-id-84" id="copy-b" data-state='${ JSON.stringify( STATE ) }'></div>
</div>
<div class="xfacets-search-results" id="results-top">server grid</div>
<main><div class="xfacets-search-results" id="results-bottom">server grid</div></main>
<script>
(function () {
	var handlers = {};
	function wrap( elements ) {
		var api = {
			length: elements.length,
			each: function ( fn ) { elements.forEach( function ( el, i ) { fn.call( el, i, el ) } ); return api },
			data: function ( key ) { var raw = elements[ 0 ] && elements[ 0 ].getAttribute( 'data-' + key ); try { return JSON.parse( raw ) } catch ( e ) { return raw } },
			on: function ( name, fn ) { ( handlers[ name ] = handlers[ name ] || [] ).push( fn ); return api },
			trigger: function ( name ) { ( handlers[ name ] || [] ).forEach( function ( fn ) { fn() } ); return api },
			find: function ( selector ) { var found = []; elements.forEach( function ( el ) { found.push.apply( found, el.querySelectorAll( selector ) ) } ); return wrap( found ) },
			html: function ( value ) { if ( undefined === value ) return elements[ 0 ] ? elements[ 0 ].innerHTML : undefined; elements.forEach( function ( el ) { el.innerHTML = value } ); return api },
			unblock: function () { return api },
		};
		elements.forEach( function ( el, i ) { api[ i ] = el } );
		return api;
	}
	window.jQuery = function ( arg ) {
		if ( 'string' === typeof arg && '<' === arg.trim()[ 0 ] ) { var box = document.createElement( 'div' ); box.innerHTML = arg; return wrap( [].slice.call( box.children ) ) }
		if ( 'string' === typeof arg ) return wrap( [].slice.call( document.querySelectorAll( arg ) ) );
		return wrap( [ arg ] );
	};
	window.XKIT_Utils = { blockUI: function () {}, toast: function () { window.__log.push( 'toast' ) } };
	window.xkit_params = { search_url: '${ ORIGIN }/wp-json/xfacets/v1/search/products', ajax_failed: 'failed' };
	window.xkit_i18n = { facets: {} };
	window.xfacets_search_data = { facets_prefix: 'f_', limit: 12, page: 1, count: 42, offset: 0, rest_language: '', is_search_mode: false, sort: 'price-asc',
		initial_facets: { color: ${ JSON.stringify( rows( 0 ) ) } } };
	String.prototype.capitalize = function () { return this.charAt( 0 ).toUpperCase() + this.slice( 1 ) };

	// What integrations see: native events at document, and the legacy jQuery signal.
	window.__events = [];
	window.__log = [];
	var counter = function () { var el = document.querySelector( '#copy-b .facet-row:has(input[value="black"]) .facet-counter' ); return el ? el.textContent : null };
	[ 'xfacets:results-updated', 'xfacets:search-failed' ].forEach( function ( name ) {
		document.addEventListener( name, function ( event ) {
			var frozen = Object.isFrozen( event.detail );
			window.__events.push( { type: event.type, target: event.target.id, phase: event.eventPhase, bubbles: event.bubbles, cancelable: event.cancelable, composed: event.composed,
				frozen: frozen, detail: JSON.parse( JSON.stringify( event.detail ) ), same: window.__lastDetail === event.detail, html: event.target.innerHTML, counter: counter() } );
			window.__lastDetail = event.detail;
			window.__log.push( 'native:' + event.target.id );
		} );
	} );
	window.jQuery( '.xfacets-search-results' ).on( 'xfacets-facets.search-done', function () { window.__log.push( 'legacy:counter=' + counter() ) } );
})();
</script>
<script src="/facets.min.js"></script>
<script>jQuery( window ).trigger( 'xfacets_initial_load_data_from_server' )</script>
</body></html>`

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xft194-chrome-' ) )
	const proc = spawn( CHROME, [ '--headless=new', '--remote-debugging-port=0', '--user-data-dir=' + profile, '--no-first-run', '--no-default-browser-check', '--disable-extensions', 'about:blank' ], { stdio: [ 'ignore', 'ignore', 'pipe' ] } )
	const url = await new Promise( ( resolve, reject ) => {
		let buffer = ''
		proc.stderr.on( 'data', ( chunk ) => {
			buffer += chunk
			const match = buffer.match( /DevTools listening on (ws:\/\/\S+)/ )
			if ( match ) resolve( match[ 1 ] )
		} )
		proc.on( 'exit', () => reject( new Error( 'Chrome exited: ' + buffer ) ) )
		setTimeout( () => reject( new Error( 'Chrome did not start' ) ), 20000 )
	} )
	const socket = new WebSocket( url )
	await new Promise( ( resolve, reject ) => { socket.onopen = resolve; socket.onerror = reject } )
	let id = 0
	const pending = new Map()
	const listeners = []
	socket.onmessage = ( message ) => {
		const data = JSON.parse( message.data )
		if ( data.id && pending.has( data.id ) ) {
			const { resolve, reject } = pending.get( data.id )
			pending.delete( data.id )
			data.error ? reject( new Error( JSON.stringify( data.error ) ) ) : resolve( data.result )
		} else if ( data.method ) {
			listeners.forEach( ( listener ) => listener( data ) )
		}
	}
	const send = ( method, params = {}, sessionId ) => new Promise( ( resolve, reject ) => {
		pending.set( ++id, { resolve, reject } )
		socket.send( JSON.stringify( { id, method, params, sessionId } ) )
	} )
	const close = async () => {
		socket.close()
		const exited = new Promise( ( resolve ) => proc.once( 'exit', resolve ) )
		proc.kill()
		await exited
		await sleep( 500 )
		rmSync( profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 } )
	}
	return { send, listen: ( listener ) => listeners.push( listener ), close }
}

async function openPage( chrome ) {
	const { targetId } = await chrome.send( 'Target.createTarget', { url: 'about:blank' } )
	const { sessionId } = await chrome.send( 'Target.attachToTarget', { targetId, flatten: true } )
	const send = ( method, params ) => chrome.send( method, params, sessionId )
	const exceptions = []
	chrome.listen( async ( event ) => {
		if ( event.sessionId !== sessionId ) return
		if ( 'Runtime.exceptionThrown' === event.method ) {
			exceptions.push( event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text )
		}
		if ( 'Fetch.requestPaused' !== event.method ) return
		const url = new URL( event.params.request.url )
		const reply = ( status, type, body ) => send( 'Fetch.fulfillRequest', {
			requestId: event.params.requestId, responseCode: status,
			responseHeaders: [ { name: 'Content-Type', value: type } ], body: Buffer.from( body ).toString( 'base64' ),
		} )
		if ( url.origin !== ORIGIN ) return reply( 404, 'text/plain', 'offline' )
		if ( '/shop/' === url.pathname ) return reply( 200, 'text/html; charset=utf-8', PAGE )
		if ( '/facets.min.js' === url.pathname ) return reply( 200, 'application/javascript', BUNDLE )
		if ( '/wp-json/xfacets/v1/search/products' === url.pathname ) {
			const step = nextReply( url.searchParams )
			await sleep( step.delay ?? 30 )
			return reply( step.status, 'application/json', JSON.stringify( step.body ) )
		}
		return reply( 404, 'text/plain', 'not found' )
	} )
	await send( 'Fetch.enable', { patterns: [ { urlPattern: '*' } ] } )
	await send( 'Runtime.enable' )
	await send( 'Page.enable' )
	await send( 'Page.navigate', { url: ORIGIN + '/shop/' } )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	for ( let i = 0; i < 100; i++ ) {
		if ( await evaluate( 'document.querySelectorAll( "#copy-b input.facet-input" ).length' ).catch( () => 0 ) >= 2 ) break
		await sleep( 50 )
	}
	await sleep( 300 )
	const click = async ( selector ) => {
		const { x, y } = await evaluate( `( () => { const r = document.querySelector( ${ JSON.stringify( selector ) } ).getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 } } )()` )
		for ( const type of [ 'mouseMoved', 'mousePressed', 'mouseReleased' ] ) {
			await send( 'Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 } )
		}
	}
	return { evaluate, click, exceptions }
}

const receipts = []
const chrome = await launchChrome()
let failed = false
try {
	const { evaluate, click, exceptions } = await openPage( chrome )
	const take = async () => {
		const value = await evaluate( 'JSON.stringify( { events: window.__events, log: window.__log } )' )
		await evaluate( 'window.__events = []; window.__log = []; true' )
		return JSON.parse( value )
	}
	const label = ( value ) => `#copy-a .facet-row:has(input[value="${ value }"]) .facet-label`
	const step = async ( name, fn ) => {
		await fn()
		receipts.push( name )
		console.log( 'PASS', name )
	}

	await step( 'page load: one hydration event per container for two form apps, after the first render', async () => {
		const { events, log } = await take()
		assert.deepEqual( events.map( ( e ) => [ e.type, e.target ] ), [ [ 'xfacets:results-updated', 'results-top' ], [ 'xfacets:results-updated', 'results-bottom' ] ] )
		assert.deepEqual( events[ 0 ].detail, { contract: 1, requestId: 0, source: 'hydration', count: 42, page: 1, perPage: 12, sort: 'price-asc' } )
		assert.equal( events[ 0 ].counter, '100', 'Vue had not rendered the facets.' )
		assert.equal( events[ 1 ].same, true, 'Containers received different detail objects.' )
		assert.deepEqual( log, [ 'native:results-top', 'native:results-bottom' ] )
	} )

	await step( 'success: HTML swapped and Vue flushed before each native event; legacy signal fired first, before the flush', async () => {
		await click( label( 'white' ) )
		await sleep( 500 )
		const { events, log } = await take()
		assert.deepEqual( events.map( ( e ) => e.target ), [ 'results-top', 'results-bottom' ] )
		for ( const event of events ) {
			assert.deepEqual( [ event.type, event.phase, event.bubbles, event.cancelable, event.composed, event.frozen ], [ 'xfacets:results-updated', 3, true, false, false, true ] )
			assert.deepEqual( event.detail, { contract: 1, requestId: 1, source: 'manual', count: 1, page: 1, perPage: 12, sort: 'price-asc' } )
			assert.equal( event.html, 'grid 1 with 1 products', 'The grid was not replaced before the event.' )
			assert.equal( event.counter, '101', 'Vue had not flushed the new counts before the event.' )
		}
		assert.equal( events[ 1 ].same, true )
		assert.deepEqual( log, [ 'legacy:counter=100', 'native:results-top', 'native:results-bottom' ], 'The legacy signal moved, or ran after the flush.' )
	} )

	await step( 'zero matches is an update', async () => {
		plan.push( { status: 200, delay: 30, count: 0 } )
		await click( label( 'white' ) )
		await sleep( 500 )
		const { events } = await take()
		assert.deepEqual( events.map( ( e ) => [ e.type, e.detail.count ] ), [ [ 'xfacets:results-updated', 0 ], [ 'xfacets:results-updated', 0 ] ] )
	} )

	await step( 'failure: only search-failed, bounded detail, grid kept, legacy signal still fires', async () => {
		plan.push( { status: 429, delay: 30, body: { code: 'rate_limited', retry_after: 9, message: 'Too many requests from 203.0.113.9' } } )
		const before = await evaluate( 'document.getElementById( "results-top" ).innerHTML' )
		await click( label( 'black' ) )
		await sleep( 500 )
		const { events, log } = await take()
		assert.deepEqual( events.map( ( e ) => [ e.type, e.target ] ), [ [ 'xfacets:search-failed', 'results-top' ], [ 'xfacets:search-failed', 'results-bottom' ] ] )
		assert.deepEqual( events[ 0 ].detail, { contract: 1, requestId: 3, source: 'manual', code: 'rate_limited', retryAfter: 9 } )
		assert.equal( events[ 0 ].html, before, 'A failure replaced the grid.' )
		assert.equal( JSON.stringify( events ).includes( '203.0.113.9' ), false, 'Error text leaked.' )
		assert.deepEqual( log.slice( 0, 2 ), [ 'toast', 'legacy:counter=102' ] )
	} )

	await step( 'a superseded response emits nothing; only the latest search notifies', async () => {
		plan.push( { status: 200, delay: 700 }, { status: 200, delay: 30 } )
		await click( label( 'black' ) )
		await sleep( 100 )
		await click( label( 'white' ) )
		await sleep( 1200 )
		const { events } = await take()
		assert.deepEqual( events.map( ( e ) => [ e.type, e.target, e.detail.requestId ] ), [ [ 'xfacets:results-updated', 'results-top', 5 ], [ 'xfacets:results-updated', 'results-bottom', 5 ] ] )
	} )

	assert.deepEqual( exceptions, [], 'The page threw.' )
} catch ( error ) {
	failed = true
	console.error( 'FAIL', error.message )
} finally {
	await chrome.close()
}

if ( RECEIPTS ) {
	writeFileSync( RECEIPTS, JSON.stringify( { chrome: CHROME, passed: receipts, failed }, null, 2 ) + '\n' )
}
console.log( failed ? 'Browser events smoke failed.' : `All ${ receipts.length } browser event checks passed.` )
process.exit( failed ? 1 : 0 )

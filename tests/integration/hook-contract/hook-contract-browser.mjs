// XFT-194 browser contracts on the real runtime page, in a real headless Chrome over CDP.
//
//   XFT_INT_DIR=… node tests/integration/hook-contract/hook-contract-browser.mjs <managed|wordpress> [out-dir]
//
// Run by run.sh after hook-contract.php, while `runtime.sh serve` is up. Unlike the Batch C smoke
// (tests/integration/browser-events/), nothing is intercepted: the page, WordPress's own jQuery
// and `wp-hooks`, the built `facets.min.js` and every REST refinement come from the runtime's PHP
// server, and refinements run the real REST route on the engine the runtime is set to (the real
// gateway and Elasticsearch for `managed`). Failures and response races are produced by the
// fixture must-use plugin through public PHP filters (a catalogue language no engine accepts, a
// one-request budget, a slower refinement), never by rewriting a response.
//
// The page has two filter form apps and two results containers. A listener on `document`, added
// before any page script, records every native event with its target, flags, detail, the grid and
// the facet counters at that moment; a legacy `xfacets-facets.search-done` handler records what it
// saw. The published results-counter recipe and a `wp.hooks` consent filter are printed by the
// fixture plugin as inline scripts around the real script handles.
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

const [ , , ENGINE, OUT = '' ] = process.argv
if ( ! [ 'managed', 'wordpress' ].includes( ENGINE ) || ! process.env.XFT_INT_DIR ) {
	console.error( 'Usage: XFT_INT_DIR=… node hook-contract-browser.mjs <managed|wordpress> [out-dir]' )
	process.exit( 2 )
}
const STATE = join( process.env.XFT_INT_DIR, 'state' )
const ORIGIN = 'http://127.0.0.1:' + ( process.env.XFT_INT_WEB_PORT || '19243' )
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const FIXTURE = JSON.parse( readFileSync( join( STATE, 'xft194-fixture.json' ), 'utf8' ) )
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )

/** Choose the fixture plugin's callbacks for the following requests. */
function scenario( name ) {
	writeFileSync( join( STATE, 'xft194-scenario.json' ), JSON.stringify( { scenario: name, browser: true } ) )
	writeFileSync( join( STATE, 'xft194-receipts.jsonl' ), '' )
}

/** What PHP recorded since the last `scenario()` call. */
function receipts() {
	return readFileSync( join( STATE, 'xft194-receipts.jsonl' ), 'utf8' ).split( '\n' ).filter( Boolean ).map( ( line ) => JSON.parse( line ) )
}

const INSTRUMENT = `( () => {
	window.__events = []
	window.__log = []
	const counters = () => [ ...document.querySelectorAll( '.xfacets-form-app' ) ].map( ( app ) => {
		// Gift wrap "yes": 3 products, 1 once red is selected, so a flushed render is visible.
		const el = app.querySelector( '.facet-row:has(input[value="yes"]) .facet-counter' )
		return el ? el.textContent.trim() : null
	} )
	const grid = ( el ) => [ ...el.querySelectorAll( 'li.product' ) ].map( ( li ) => ( li.className.match( /\\bpost-(\\d+)\\b/ ) || [] )[ 1 ] ).map( Number )
	for ( const name of [ 'xfacets:results-updated', 'xfacets:search-failed' ] ) {
		document.addEventListener( name, ( event ) => {
			const containers = [ ...document.querySelectorAll( '.xfacets-search-results' ) ]
			window.__events.push( {
				type: event.type, target: containers.indexOf( event.target ), phase: event.eventPhase, bubbles: event.bubbles,
				cancelable: event.cancelable, composed: event.composed, frozen: Object.isFrozen( event.detail ),
				detail: JSON.parse( JSON.stringify( event.detail ) ), same: window.__lastDetail === event.detail,
				grid: grid( event.target ), html: event.target.innerHTML.length, counters: counters(),
			} )
			window.__lastDetail = event.detail
			window.__log.push( 'native:' + containers.indexOf( event.target ) )
		} )
	}
	document.addEventListener( 'DOMContentLoaded', () => {
		window.__jquery = window.jQuery ? window.jQuery.fn.jquery : null
		window.__scripts = [ ...document.querySelectorAll( 'script[src]' ) ].map( ( s ) => s.id )
		if ( window.jQuery ) {
			window.jQuery( document ).on( 'xfacets-facets.search-done', () => window.__log.push( 'legacy:' + counters().join( ',' ) ) )
		}
	} )
} )()`

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xft194-e-chrome-' ) )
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
	const requests = []
	chrome.listen( ( event ) => {
		if ( event.sessionId !== sessionId ) return
		if ( 'Runtime.exceptionThrown' === event.method ) {
			exceptions.push( event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text )
		}
		if ( 'Network.responseReceived' === event.method ) {
			const url = new URL( event.params.response.url )
			requests.push( { origin: url.origin, rest: url.searchParams.get( 'rest_route' ), status: event.params.response.status } )
		}
	} )
	await send( 'Runtime.enable' )
	await send( 'Page.enable' )
	await send( 'Network.enable' )
	await send( 'Emulation.setDeviceMetricsOverride', { width: 1280, height: 1000, deviceScaleFactor: 1, mobile: false } )
	await send( 'Page.addScriptToEvaluateOnNewDocument', { source: INSTRUMENT } )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	const navigate = async ( query = '' ) => {
		await send( 'Page.navigate', { url: ORIGIN + '/?page_id=' + FIXTURE.pages.browser + query } )
		await sleep( 300 )
		for ( let i = 0; i < 200; i++ ) {
			if ( await evaluate( 'document.readyState === "complete" && document.querySelectorAll( ".xfacets-form-app input.facet-input" ).length >= 2' ).catch( () => false ) ) break
			await sleep( 50 )
		}
		await sleep( 600 )
	}
	await navigate()
	const point = async ( selector ) => evaluate( `( () => { const el = document.querySelector( ${ JSON.stringify( selector ) } ); el.scrollIntoView( { block: 'center' } ); const r = el.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 } } )()` )
	const click = async ( selector ) => {
		const { x, y } = await point( selector )
		for ( const type of [ 'mouseMoved', 'mousePressed', 'mouseReleased' ] ) {
			await send( 'Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 } )
		}
	}
	const type = async ( selector, text ) => {
		await click( selector )
		// Replace whatever the field holds, as select-all and typing would.
		await evaluate( `( () => { const el = document.querySelector( ${ JSON.stringify( selector ) } ); el.value = ''; el.dispatchEvent( new Event( 'input' ) ); return true } )()` )
		if ( '' !== text ) {
			await send( 'Input.insertText', { text } )
		}
		for ( const kind of [ 'keyDown', 'keyUp' ] ) {
			await send( 'Input.dispatchKeyEvent', { type: kind, key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, nativeVirtualKeyCode: 13 } )
		}
	}
	const shot = async ( name ) => {
		if ( ! OUT ) return
		const { data } = await send( 'Page.captureScreenshot', { format: 'png' } )
		writeFileSync( join( OUT, name ), Buffer.from( data, 'base64' ) )
	}
	return { evaluate, click, type, shot, navigate, exceptions, requests }
}

const label = ( value ) => `.xfacets-form-app .facet-row:has(input[value="${ value }"]) .facet-label`
const passed = []
let failed = false
let page = null
const record = { engine: ENGINE }

scenario( 'baseline' )
const chrome = await launchChrome()
try {
	page = await openPage( chrome )
	const { evaluate, click, type, shot, navigate } = page
	const take = async () => {
		const value = await evaluate( 'JSON.stringify( { events: window.__events, log: window.__log } )' )
		await evaluate( 'window.__events = []; window.__log = []; true' )
		return JSON.parse( value )
	}
	const counterText = () => evaluate( 'document.querySelector( ".my-product-counter" ).textContent' )
	const step = async ( name, fn ) => {
		await fn()
		passed.push( name )
		console.log( 'PASS', ENGINE, name )
	}

	await step( 'page load: real jQuery and wp-hooks, consent filter before the bundle, one hydration event per container', async () => {
		const boot = await evaluate( 'JSON.stringify( { jquery: window.__jquery, scripts: window.__scripts, order: window.__xft194Order, consent: window.__xft194Consent, apps: document.querySelectorAll( ".xfacets-form-app" ).length, containers: document.querySelectorAll( ".xfacets-search-results" ).length } )' ).then( JSON.parse )
		record.boot = boot
		assert.match( String( boot.jquery ), /^3\./, 'WordPress jQuery is not on the page.' )
		assert.deepEqual( [ boot.apps, boot.containers ], [ 2, 2 ], 'The page does not have two form apps and two results containers.' )
		const hooks = boot.scripts.indexOf( 'wp-hooks-js' )
		const facets = boot.scripts.indexOf( 'xfacets-search-app-facets-js' )
		const jquery = boot.scripts.indexOf( 'jquery-core-js' )
		assert.ok( hooks >= 0 && facets > hooks && jquery >= 0 && jquery < facets, 'Script order: ' + boot.scripts.join( ', ' ) )
		assert.deepEqual( boot.order, [ 'wp-hooks', 'consent-filter', 'facets-before', 'facets-after:filter-present' ] )
		const { events, log } = await take()
		record.load = events
		assert.deepEqual( events.map( ( e ) => [ e.type, e.target ] ), [ [ 'xfacets:results-updated', 0 ], [ 'xfacets:results-updated', 1 ] ], 'Not one page-load event per container.' )
		assert.deepEqual( events[ 0 ].detail, { contract: 1, requestId: 0, source: 'hydration', count: 6, page: 1, perPage: 4, sort: 'relevance' } )
		assert.deepEqual( [ events[ 0 ].frozen, events[ 1 ].same, events[ 0 ].bubbles, events[ 0 ].cancelable, events[ 0 ].phase ], [ true, true, true, false, 3 ] )
		assert.deepEqual( events[ 0 ].counters, [ '3', '3' ], 'Vue had not rendered both form apps.' )
		assert.deepEqual( log, [ 'native:0', 'native:1' ] )
		assert.equal( await counterText(), '6 products', 'The results-counter recipe did not run.' )
		await shot( ENGINE + '-load.png' )
	} )

	await step( 'refinement on the real REST route: grid replaced and Vue flushed before each native event, legacy signal earlier', async () => {
		scenario( 'baseline' )
		await click( label( 'red' ) )
		await sleep( 1500 )
		const { events, log } = await take()
		const php = receipts().filter( ( r ) => 'observer' === r.kind )
		record.refine = { events, log, php }
		assert.deepEqual( php.map( ( r ) => [ r.rest, r.payload.surface, r.payload.engine, r.payload.count ] ), [ [ true, 'rest', ENGINE, 2 ] ], 'The refinement did not run once on the real REST route and engine.' )
		if ( 'managed' === ENGINE ) {
			assert.deepEqual( receipts().filter( ( r ) => 'after_query' === r.kind ).map( ( r ) => r.transport ), [ 'gateway' ] )
		}
		assert.deepEqual( events.map( ( e ) => e.target ), [ 0, 1 ] )
		for ( const event of events ) {
			assert.deepEqual( [ event.type, event.phase, event.bubbles, event.cancelable, event.composed, event.frozen ], [ 'xfacets:results-updated', 3, true, false, false, true ] )
			assert.deepEqual( event.detail, { contract: 1, requestId: 1, source: 'manual', count: 2, page: 1, perPage: 4, sort: 'relevance' } )
			assert.deepEqual( event.grid.sort(), [ FIXTURE.ids[ 'xft194-alpha' ], FIXTURE.ids[ 'xft194-beta' ] ].sort(), 'The grid was not replaced before the event.' )
			assert.deepEqual( event.counters, [ '1', '1' ], 'Vue had not flushed the new counts before the event.' )
		}
		assert.equal( events[ 1 ].same, true, 'Containers received different detail objects.' )
		// Real jQuery triggers the legacy signal once per results container, before the Vue flush.
		assert.deepEqual( log, [ 'legacy:3,3', 'legacy:3,3', 'native:0', 'native:1' ], 'The legacy signal moved, or ran after the flush.' )
		assert.equal( await counterText(), '2 products' )
		await shot( ENGINE + '-refined.png' )
	} )

	await step( 'zero matches from a Search facet keyword is an update', async () => {
		scenario( 'baseline' )
		await type( '.xfacets-form-app .search-input', 'nomatchxyz' )
		await sleep( 1500 )
		const { events } = await take()
		record.zero = events
		assert.deepEqual( events.map( ( e ) => [ e.type, e.detail.count, e.detail.source, e.grid.length ] ), [ [ 'xfacets:results-updated', 0, 'search', 0 ], [ 'xfacets:results-updated', 0, 'search', 0 ] ] )
		assert.deepEqual( receipts().filter( ( r ) => 'observer' === r.kind ).map( ( r ) => [ r.payload.count, r.payload.search_active ] ), [ [ 0, true ] ] )
		assert.equal( await counterText(), 'No products match' )
		// Observation only (Search facet behavior, not an XFT-194 contract): submitting the field
		// empty sends an empty keyword; record what each engine answers.
		await type( '.xfacets-form-app .search-input', '' )
		await sleep( 1500 )
		record.emptyKeywordCounts = ( await take() ).events.map( ( e ) => e.detail.count )
	} )

	const gridIds = () => evaluate( '[ ...document.querySelectorAll( ".xfacets-search-results" ) ].map( ( c ) => [ ...c.querySelectorAll( "li.product" ) ].map( ( li ) => li.className.match( /\\bpost-(\\d+)\\b/ )[ 1 ] ).join( "," ) )' )

	await step( 'real failures keep the grid: both engines failing (503) and the request budget (429)', async () => {
		// A fresh page listing the two red products, so a kept grid is recognizable.
		scenario( 'baseline' )
		await navigate( '&f_xft194-colour%5B%5D=red' )
		await take()
		const before = await gridIds()
		assert.deepEqual( before.map( ( ids ) => ids.split( ',' ).map( Number ).sort() ), [ 0, 1 ].map( () => [ FIXTURE.ids[ 'xft194-alpha' ], FIXTURE.ids[ 'xft194-beta' ] ].sort() ), 'The red listing did not render in both containers.' )
		record.failures = []
		for ( const [ name, code, status ] of [ [ 'final-error', 'search_unavailable', 503 ], [ 'rate-limit', 'rate_limited', 429 ] ] ) {
			scenario( name )
			if ( 'rate-limit' === name ) {
				// Spend the one-request budget outside the store, so the click below is refused.
				await evaluate( `fetch( '/?rest_route=/xfacets/v1/search/products' ).then( ( r ) => r.status )` )
				scenario( name )
			}
			await click( label( 'blue' ) )
			await sleep( 1500 )
			const { events, log } = await take()
			record.failures.push( { name, events, log } )
			assert.deepEqual( events.map( ( e ) => [ e.type, e.target ] ), [ [ 'xfacets:search-failed', 0 ], [ 'xfacets:search-failed', 1 ] ], name + ': not only search-failed per container.' )
			assert.deepEqual( Object.keys( events[ 0 ].detail ), [ 'contract', 'requestId', 'source', 'code', 'retryAfter' ] )
			assert.equal( events[ 0 ].detail.code, code )
			assert.ok( Number.isInteger( events[ 0 ].detail.retryAfter ) && events[ 0 ].detail.retryAfter >= 0 )
			assert.ok( 'rate-limit' !== name || events[ 0 ].detail.retryAfter > 0, 'A rate limit without a retry hint.' )
			assert.deepEqual( await gridIds(), before, name + ': the failure replaced the grid.' )
			assert.ok( log.some( ( entry ) => entry.startsWith( 'legacy:' ) ), name + ': the legacy signal did not fire.' )
			assert.deepEqual( receipts().filter( ( r ) => 'observer' === r.kind ), [], name + ': PHP notified a failed listing.' )
			assert.ok( page.requests.some( ( r ) => '/xfacets/v1/search/products' === r.rest && status === r.status ), name + ': no real ' + status + ' from the REST route.' )
			// Undo the toggled checkbox on a working request before the next failure.
			scenario( 'baseline' )
			await click( label( 'blue' ) )
			await sleep( 1500 )
			await take()
		}
		await shot( ENGINE + '-after-failures.png' )
	} )

	await step( 'a superseded response emits nothing; only the latest search notifies', async () => {
		scenario( 'slow' )
		await click( label( 'yes' ) )
		await sleep( 150 )
		await click( label( 'yes' ) )
		await sleep( 2500 )
		const { events } = await take()
		const php = receipts().filter( ( r ) => 'observer' === r.kind )
		record.race = { events, php }
		assert.equal( php.length, 2, 'The server did not answer both refinements.' )
		const ids = [ ...new Set( events.map( ( e ) => e.detail.requestId ) ) ]
		assert.equal( ids.length, 1, 'More than one search notified: ' + JSON.stringify( events.map( ( e ) => e.detail ) ) )
		assert.deepEqual( events.map( ( e ) => [ e.type, e.target ] ), [ [ 'xfacets:results-updated', 0 ], [ 'xfacets:results-updated', 1 ] ] )
		assert.equal( events[ 0 ].detail.count, 2, 'The latest (fast) search is not the one that notified.' )
	} )

	assert.deepEqual( page.exceptions, [], 'The page threw.' )
	const foreign = page.requests.filter( ( r ) => r.origin !== ORIGIN )
	assert.deepEqual( foreign, [], 'The page loaded a non-local resource.' )
	record.requests = { total: page.requests.length, rest: page.requests.filter( ( r ) => r.rest ).map( ( r ) => r.status ) }
} catch ( error ) {
	failed = true
	console.error( 'FAIL', ENGINE, error.message )
} finally {
	await chrome.close()
	scenario( 'baseline' )
}

if ( OUT ) {
	writeFileSync( join( OUT, 'browser-' + ENGINE + '.json' ), JSON.stringify( { chrome: CHROME, passed, failed, record }, null, 2 ) + '\n' )
}
console.log( failed ? `Browser contracts failed on ${ ENGINE }.` : `All ${ passed.length } browser contract checks passed on ${ ENGINE }.` )
process.exit( failed ? 1 : 0 )

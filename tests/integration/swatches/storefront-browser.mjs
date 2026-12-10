// XFT-188 browser scenarios: the built storefront bundle in a real headless Chrome, driven by
// trusted CDP input (mouse clicks on labels, Space, Tab, arrow keys).
//
//   node tests/integration/swatches/storefront-browser.mjs [receipts.json]
//
// The page, `assets/vue/dist/facets.min.js`, `assets/css/style.css`, one swatch image and every
// REST refinement are answered from this process through CDP request interception (`Fetch`): no
// HTTP server, no file:// URL and no network. Every facet, value and count is synthetic. The REST
// stand-in echoes the facet state it receives and lists selected and excluded values first, like
// the real route, so rows move after a refinement.
//
// Proves what helper tests cannot: native checkbox/radio events, one request per activation,
// selected-radio toggle-off by pointer and Space, arrow-key selection, independent radio groups of
// two mounted copies of one form, focus kept on the activated value after the rows reorder, the
// exclusion button outside the label, swatch rendering and broken-image fallback, the keyboard
// focus ring, and a 390 px layout without horizontal overflow. It does not prove real touch input,
// screen-reader output, Firefox or Safari behaviour.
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

// Overridable only to run a negative control against another build.
const BUNDLE = readFileSync( process.env.XFT_INT_BUNDLE || join( ROOT, 'assets/vue/dist/facets.min.js' ) )
const CSS = readFileSync( process.env.XFT_INT_CSS || join( ROOT, 'assets/css/style.css' ) )
// A 2×2 opaque PNG.
const PNG = Buffer.from( 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8z8DAwMDAxMDAwMDAAAANAQIBrXcAAAAASUVORK5CYII=', 'base64' )

const BLACK = { type: 'color', color: '#222222' }
const WHITE = { type: 'color', color: '#ffffff' }
const BUCKETS = {
	color: [
		{ slug: 'black', label: 'Black', count: 24, swatch: BLACK },
		{ slug: 'white', label: 'White', count: 18, swatch: WHITE },
		{ slug: 'burgundy', label: 'Burgundy', count: 7 },
	],
	tone: [
		{ slug: 'black', label: 'Black', count: 24, swatch: BLACK },
		{ slug: 'blue', label: 'Blue', count: 12, swatch: { type: 'color', color: '#52718c' } },
		{ slug: 'burgundy', label: 'Burgundy', count: 7 },
	],
	material: [
		{ slug: 'Cotton', label: 'Cotton', count: 32, swatch: { type: 'image', src: ORIGIN + '/wp-content/uploads/cotton-150x150.png', width: 150, height: 150 } },
		{ slug: 'Linen', label: 'Linen', count: 16, swatch: { type: 'image', src: ORIGIN + '/wp-content/uploads/missing-150x150.png', width: 150, height: 150 } },
		{ slug: '0', label: '0', count: 2 },
	],
}

function facet( id, slug, extra ) {
	return {
		id, slug, title: slug[ 0 ].toUpperCase() + slug.slice( 1 ), form_id: 84, type: 'refinement_list', display_type: 'checkbox',
		source: 'product_attribute', source_value: { product_attribute: 'pa_' + slug }, show_when: 'always', show_see_more: false,
		limit_visible_terms: 20, order: id, enable_exclude: false, use_swatches: true, values: [], selected_values: [], selected_values_excluded: [], ...extra,
	}
}

const FACETS = {
	color: facet( 1, 'color', { enable_exclude: true } ),
	tone: facet( 2, 'tone', { display_type: 'radio' } ),
	material: facet( 3, 'material', { source: 'meta_field', source_value: { meta_field: 'material' } } ),
}
const STATE = { form_id: 84, facets: FACETS, facet_order: [ 1, 2, 3 ], facet_order_source: 'configured' }

/** The REST route stand-in: echo the state, list selected/excluded values first. */
function respond( params ) {
	const facets = {}
	for ( const slug of Object.keys( BUCKETS ) ) {
		const selected = params.getAll( 'f_' + slug + '[]' )
		const excluded = params.getAll( 'f_' + slug + '_excluded[]' )
		const first = BUCKETS[ slug ].filter( ( row ) => selected.includes( row.slug ) || excluded.includes( row.slug ) )
		const rest = BUCKETS[ slug ].filter( ( row ) => ! first.includes( row ) )
		facets[ slug ] = { values: [ ...first, ...rest ], selected_values: selected, selected_values_excluded: excluded }
	}
	return { facets, count: 7, offset: 0, html: '<div class="xfacets-search-results">results</div>' }
}

const PAGE = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/style.css"><style>body{margin:0;font:16px/1.4 sans-serif;background:#fff;color:#222}.xfacets-search-facets{max-width:320px;padding:8px 16px}</style></head><body>
<button id="before">Before</button>
<div class="xfacets-search-facets">
<div class="xfacets-form-app form-id-84" id="copy-a" data-state='${ JSON.stringify( STATE ).replace( /'/g, '&#39;' ) }'></div>
<div class="xfacets-form-app form-id-84" id="copy-b" data-state='${ JSON.stringify( STATE ).replace( /'/g, '&#39;' ) }'></div>
</div>
<div class="xfacets-search-results"></div>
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
	window.XKIT_Utils = { blockUI: function () {}, toast: function () {} };
	window.xkit_params = { search_url: '${ ORIGIN }/wp-json/xfacets/v1/search/products', ajax_failed: 'failed' };
	window.xkit_i18n = { facets: {} };
	window.xfacets_search_data = { facets_prefix: 'f_', limit: 12, page: 1, count: 20, offset: 0, rest_language: '', is_search_mode: false, sort: 'relevance',
		initial_facets: ${ JSON.stringify( respond( new URLSearchParams() ).facets ) } };
	String.prototype.capitalize = function () { return this.charAt( 0 ).toUpperCase() + this.slice( 1 ) };
})();
</script>
<script src="/facets.min.js"></script>
<script>jQuery( window ).trigger( 'xfacets_initial_load_data_from_server' )</script>
</body></html>`

// --- Chrome ----------------------------------------------------------------------------------

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xft188-chrome-' ) )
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
	return { send, listen: ( listener ) => listeners.push( listener ), close, profile }
}

async function openPage( chrome, { width = 1280, height = 1000 } = {} ) {
	const { targetId } = await chrome.send( 'Target.createTarget', { url: 'about:blank' } )
	const { sessionId } = await chrome.send( 'Target.attachToTarget', { targetId, flatten: true } )
	const send = ( method, params ) => chrome.send( method, params, sessionId )
	const requests = []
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
		if ( '/style.css' === url.pathname ) return reply( 200, 'text/css', CSS )
		if ( '/wp-content/uploads/cotton-150x150.png' === url.pathname ) return reply( 200, 'image/png', PNG )
		if ( '/wp-json/xfacets/v1/search/products' === url.pathname ) {
			requests.push( url.searchParams )
			await sleep( 30 )
			return reply( 200, 'application/json', JSON.stringify( respond( url.searchParams ) ) )
		}
		return reply( 404, 'text/plain', 'not found' )
	} )
	await send( 'Fetch.enable', { patterns: [ { urlPattern: '*' } ] } )
	await send( 'Runtime.enable' )
	await send( 'Page.enable' )
	await send( 'Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 600 } )
	await send( 'Page.navigate', { url: ORIGIN + '/shop/' } )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	for ( let i = 0; i < 100; i++ ) {
		if ( await evaluate( 'document.querySelectorAll( "#copy-a input.facet-input" ).length' ).catch( () => 0 ) >= 9 ) break
		await sleep( 50 )
	}
	const settle = async () => {
		for ( let i = 0; i < 20; i++ ) {
			await sleep( 50 )
			if ( await evaluate( 'document.readyState' ) === 'complete' ) break
		}
		await sleep( 250 )
	}
	await settle()
	const keyDown = ( name, code, keyCode, extra = {} ) => send( 'Input.dispatchKeyEvent', { type: 'keyDown', key: name, code, windowsVirtualKeyCode: keyCode, ...extra } )
	const keyUp = ( name, code, keyCode ) => send( 'Input.dispatchKeyEvent', { type: 'keyUp', key: name, code, windowsVirtualKeyCode: keyCode } )
	const key = async ( name, code, keyCode, extra = {} ) => {
		await keyDown( name, code, keyCode, extra )
		await keyUp( name, code, keyCode )
	}
	const center = async ( selector ) => evaluate( `( () => { const r = document.querySelector( ${ JSON.stringify( selector ) } ).getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 } } )()` )
	const click = async ( selector ) => {
		const { x, y } = await center( selector )
		for ( const type of [ 'mouseMoved', 'mousePressed', 'mouseReleased' ] ) {
			await send( 'Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 } )
		}
	}
	return { send, evaluate, settle, key, keyDown, keyUp, click, requests, exceptions }
}

// --- Scenarios -------------------------------------------------------------------------------

const row = ( copy, slug, value ) => `#${ copy } .facet-${ slug } .facet-row:has(input[value="${ value }"])`
const receipts = []
function check( name, fn ) {
	return async ( page ) => {
		await fn( page )
		receipts.push( name )
		console.log( 'PASS', name )
	}
}

const chrome = await launchChrome()
let failed = false
try {
	const page = await openPage( chrome )
	const { evaluate, settle, key, keyDown, keyUp, click, requests } = page
	const count = () => requests.length
	const state = ( slug ) => evaluate( `( () => { const u = new URL( location.href ); return [ u.searchParams.getAll( 'f_${ slug }' ).join(), u.searchParams.getAll( 'f_${ slug }_excluded' ).join() ] } )()` )
	const checked = ( copy, slug ) => evaluate( `[ ...document.querySelectorAll( '#${ copy } .facet-${ slug } input.facet-input' ) ].filter( ( i ) => i.checked ).map( ( i ) => i.value ).join()` )
	const active = () => evaluate( `( () => { const a = document.activeElement; return a ? a.tagName + '.' + a.className + '[' + ( a.dataset.value ?? '' ) + ']' + ( a.closest( '.xfacets-form-app' )?.id || '' ) : '' } )()` )

	const steps = [
		check( 'swatches render for mapped values only; labels and counts unchanged', async () => {
			const rows = await evaluate( `[ ...document.querySelectorAll( '#copy-a .facet-color .facet-row' ) ].map( ( r ) => [ r.querySelector( '.facet-label' ).textContent, r.querySelector( '.facet-counter' )?.textContent, r.querySelector( '.facet-swatch' ) ? getComputedStyle( r.querySelector( '.facet-swatch' ) ).backgroundColor : null ] )` )
			assert.deepEqual( rows, [ [ 'Black', '24', 'rgb(34, 34, 34)' ], [ 'White', '18', 'rgb(255, 255, 255)' ], [ 'Burgundy', '7', null ] ] )
			assert.equal( await evaluate( `document.querySelector( '${ row( 'copy-a', 'color', 'black' ) } .facet-swatch' ).getAttribute( 'aria-hidden' )` ), 'true' )
		} ),
		check( 'a loaded image swatch shows; a broken image falls back to the plain value', async () => {
			for ( let i = 0; i < 20 && ! await evaluate( `!! document.querySelector( '${ row( 'copy-a', 'material', 'Cotton' ) } img' )?.complete` ); i++ ) await sleep( 50 )
			assert.deepEqual( await evaluate( `( () => { const img = document.querySelector( '${ row( 'copy-a', 'material', 'Cotton' ) } img' ); return [ img.naturalWidth, img.getAttribute( 'alt' ), img.closest( '.facet-swatch' ).getAttribute( 'aria-hidden' ) ] } )()` ), [ 2, '', 'true' ] )
			assert.equal( await evaluate( `!! document.querySelector( '${ row( 'copy-a', 'material', 'Linen' ) } .facet-swatch' )` ), false, 'The 404 image disappeared.' )
			assert.equal( await evaluate( `document.querySelector( '${ row( 'copy-a', 'material', 'Linen' ) } .facet-label' ).textContent` ), 'Linen' )
		} ),
		check( 'a pointer click on a checkbox label sends one request and checks it in both copies', async () => {
			const before = count()
			await click( `${ row( 'copy-a', 'color', 'white' ) } .facet-label` )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'color' ), [ 'white', '' ] )
			assert.equal( await checked( 'copy-a', 'color' ), 'white' )
			assert.equal( await checked( 'copy-b', 'color' ), 'white', 'The other copy follows the shared store.' )
		} ),
		check( 'clicking the count also toggles once; clicking again unchecks once', async () => {
			let before = count()
			await click( `${ row( 'copy-a', 'color', 'white' ) } .facet-counter` )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'color' ), [ '', '' ] )
			assert.equal( await checked( 'copy-a', 'color' ), '' )
		} ),
		check( 'Tab reaches the include input with a visible focus ring; Space toggles once and keeps focus after the reorder', async () => {
			await evaluate( `document.getElementById( 'before' ).focus()` )
			await key( 'Tab', 'Tab', 9 )
			assert.match( await active(), /^BUTTON\.facet-toggle\[\]copy-a$/, 'The facet header toggle comes first.' )
			await key( 'Tab', 'Tab', 9 )
			assert.match( await active(), /^INPUT\.facet-input\[black\]copy-a$/ )
			await sleep( 250 ) // the icon's `transition: all` animates the outline in
			assert.deepEqual( await evaluate( `( () => { const s = getComputedStyle( document.querySelector( '${ row( 'copy-a', 'color', 'black' ) } .xfacets-refinement-list-icon' ) ); return [ s.outlineStyle, s.outlineWidth ] } )()` ), [ 'solid', '2px' ] )
			await key( 'ArrowDown', 'ArrowDown', 40 )
			await key( 'Tab', 'Tab', 9 )
			await key( 'Tab', 'Tab', 9 )
			assert.match( await active(), /^INPUT\.facet-input\[white\]copy-a$/, 'Tab order: include, exclude, next include.' )
			const before = count()
			await key( ' ', 'Space', 32 )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'color' ), [ 'white', '' ] )
			// The response moved "white" first; focus stayed on the same value's input.
			assert.equal( await evaluate( `document.querySelector( '#copy-a .facet-color .facet-row input' ).value` ), 'white' )
			assert.match( await active(), /^INPUT\.facet-input\[white\]copy-a$/ )
		} ),
		check( 'the exclusion button sits outside the label and never includes', async () => {
			assert.equal( await evaluate( `!! document.querySelector( '#copy-a .facet-color label button' )` ), false )
			const before = count()
			await click( `${ row( 'copy-a', 'color', 'white' ) } button.facet-exclude` )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'color' ), [ '', 'white' ], 'Excluding removed the inclusion.' )
			assert.equal( await checked( 'copy-a', 'color' ), '' )
			assert.deepEqual( await evaluate( `( () => { const r = document.querySelector( '${ row( 'copy-a', 'color', 'white' ) }' ); return [ r.classList.contains( 'excluded' ), r.querySelector( 'button.facet-exclude' ).getAttribute( 'aria-pressed' ), getComputedStyle( r.querySelector( '.facet-label' ) ).textDecorationLine ] } )()` ), [ true, 'true', 'line-through' ] )
			await click( `${ row( 'copy-a', 'color', 'white' ) } button.facet-exclude` )
			await settle()
			assert.deepEqual( await state( 'color' ), [ '', '' ] )
		} ),
		check( 'radio: a label click selects once; clicking the selected value turns it off once', async () => {
			let before = count()
			await click( `${ row( 'copy-a', 'tone', 'blue' ) } .facet-label` )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'tone' ), [ 'blue', '' ] )
			assert.equal( await checked( 'copy-a', 'tone' ), 'blue' )
			assert.equal( await checked( 'copy-b', 'tone' ), 'blue', 'The other copy is not unchecked by a shared native group.' )
			before = count()
			await click( `${ row( 'copy-a', 'tone', 'blue' ) } .facet-label` )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'tone' ), [ '', '' ] )
			assert.equal( await checked( 'copy-a', 'tone' ), '' )
		} ),
		check( 'radio groups are per mounted copy', async () => {
			const names = await evaluate( `[ 'copy-a', 'copy-b' ].map( ( id ) => [ ...new Set( [ ...document.querySelectorAll( '#' + id + ' .facet-tone input' ) ].map( ( i ) => i.name ) ) ] )` )
			assert.equal( names[ 0 ].length, 1 )
			assert.equal( names[ 1 ].length, 1 )
			assert.notEqual( names[ 0 ][ 0 ], names[ 1 ][ 0 ] )
		} ),
		check( 'radio by keyboard: Space selects and toggles off; an arrow key selects the next value with one request', async () => {
			await evaluate( `document.querySelector( '${ row( 'copy-a', 'tone', 'black' ) } input' ).focus()` )
			let before = count()
			await key( ' ', 'Space', 32 )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'tone' ), [ 'black', '' ] )
			assert.match( await active(), /^INPUT\.facet-input\[black\]copy-a$/ )
			before = count()
			await key( 'ArrowDown', 'ArrowDown', 40 )
			await settle()
			assert.equal( count() - before, 1, 'One request per arrow move.' )
			const after_arrow = await state( 'tone' )
			assert.equal( after_arrow[ 1 ], '' )
			assert.notEqual( after_arrow[ 0 ], 'black' )
			const moved = after_arrow[ 0 ]
			assert.match( await active(), new RegExp( '^INPUT\\.facet-input\\[' + moved + '\\]copy-a$' ), 'Focus follows the selected radio.' )
			before = count()
			await key( ' ', 'Space', 32 )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'tone' ), [ '', '' ], 'Space on the selected radio turns it off.' )
			assert.equal( await checked( 'copy-a', 'tone' ), '', 'The native radio is unchecked too: DOM and store agree.' )
			assert.equal( await checked( 'copy-b', 'tone' ), '' )
			before = count()
			await key( ' ', 'Space', 32 )
			await settle()
			assert.equal( count() - before, 1, 'The next Space selects again: nothing stayed suppressed.' )
			assert.deepEqual( await state( 'tone' ), [ moved, '' ] )
			assert.equal( await checked( 'copy-a', 'tone' ), moved )
			await key( ' ', 'Space', 32 )
			await settle()
			assert.deepEqual( await state( 'tone' ), [ '', '' ] )
		} ),
		check( 'a radio Space press that loses its keyup never blocks the facet', async () => {
			// Select black, then press Space on it and Tab away before releasing Space.
			await click( `${ row( 'copy-a', 'tone', 'black' ) } .facet-label` )
			await settle()
			assert.deepEqual( await state( 'tone' ), [ 'black', '' ] )
			await evaluate( `document.querySelector( '${ row( 'copy-a', 'tone', 'black' ) } input' ).focus()` )
			let before = count()
			await keyDown( ' ', 'Space', 32 )
			await settle()
			assert.equal( count() - before, 1, 'Space turned black off.' )
			await key( 'Tab', 'Tab', 9 )
			await keyUp( ' ', 'Space', 32 )
			assert.notEqual( await evaluate( `document.activeElement.value ?? ''` ), 'black', 'Focus left black before Space was released.' )
			await settle()
			assert.deepEqual( await state( 'tone' ), [ '', '' ], 'Releasing Space on another control selected nothing.' )
			assert.equal( count() - before, 1 )
			before = count()
			await click( `${ row( 'copy-a', 'tone', 'blue' ) } .facet-label` )
			await settle()
			assert.equal( count() - before, 1, 'A pointer click still refines.' )
			assert.deepEqual( await state( 'tone' ), [ 'blue', '' ] )
			// Space held on the selected value while the pointer picks another one.
			await evaluate( `document.querySelector( '${ row( 'copy-a', 'tone', 'blue' ) } input' ).focus()` )
			before = count()
			await keyDown( ' ', 'Space', 32 )
			await settle()
			await click( `${ row( 'copy-a', 'tone', 'burgundy' ) } .facet-label` )
			await settle()
			await keyUp( ' ', 'Space', 32 )
			await settle()
			assert.equal( count() - before, 2, 'Space off, then the pointer selection: one request each.' )
			assert.deepEqual( await state( 'tone' ), [ 'burgundy', '' ] )
			assert.equal( await checked( 'copy-a', 'tone' ), 'burgundy' )
			// Auto-repeated keydowns of one held Space: one request.
			await evaluate( `document.querySelector( '${ row( 'copy-a', 'tone', 'burgundy' ) } input' ).focus()` )
			before = count()
			await keyDown( ' ', 'Space', 32 )
			await keyDown( ' ', 'Space', 32, { autoRepeat: true } )
			await keyDown( ' ', 'Space', 32, { autoRepeat: true } )
			await keyUp( ' ', 'Space', 32 )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'tone' ), [ '', '' ] )
			assert.equal( await checked( 'copy-a', 'tone' ), '' )
			// The keyboard still works afterwards: Space selects, an arrow moves, Space turns off.
			before = count()
			await key( ' ', 'Space', 32 )
			await settle()
			await key( 'ArrowDown', 'ArrowDown', 40 )
			await settle()
			assert.equal( count() - before, 2 )
			const moved = ( await state( 'tone' ) )[ 0 ]
			assert.notEqual( moved, 'burgundy' )
			await key( ' ', 'Space', 32 )
			await settle()
			assert.deepEqual( await state( 'tone' ), [ '', '' ] )
			assert.equal( count() - before, 3 )
		} ),
		check( 'a literal 0 value is a normal selectable value', async () => {
			const before = count()
			await click( `${ row( 'copy-a', 'material', '0' ) } .facet-label` )
			await settle()
			assert.equal( count() - before, 1 )
			assert.deepEqual( await state( 'material' ), [ '0', '' ] )
			await click( `${ row( 'copy-a', 'material', '0' ) } .facet-label` )
			await settle()
		} ),
		check( 'an unselected swatch has no ring, a selected swatch ring contrasts with the page, and rows are at least 24 px tall', async () => {
			// Design decision (2026-10-15): the unselected swatch carries no ring; only the checked state draws one.
			const swatch = `${ row( 'copy-a', 'color', 'white' ) } .facet-swatch`
			const ring = ( prop ) => evaluate( `( () => { const s = getComputedStyle( document.querySelector( '${ swatch }' ) ); return { style: s[ '${ prop }Style' ], width: parseFloat( s[ '${ prop }Width' ] ), color: s[ '${ prop }Color' ] } } )()` )
			const parse = ( color ) => {
				const [ r, g, b, a = 1 ] = ( color.match( /rgba?\(([^)]+)\)/ )?.[ 1 ] ?? '' ).split( /[\s,/]+/ ).filter( Boolean ).map( Number )
				assert.ok( [ r, g, b, a ].every( Number.isFinite ), 'Parsable ring colour ' + color )
				return [ r, g, b, a ]
			}
			const contrastOnWhite = ( color ) => {
				const [ r, g, b, a ] = parse( color )
				const mix = ( c ) => c * a + 255 * ( 1 - a )
				const lum = ( v ) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ( ( v + 0.055 ) / 1.055 ) ** 2.4 }
				const L = 0.2126 * lum( mix( r ) ) + 0.7152 * lum( mix( g ) ) + 0.0722 * lum( mix( b ) )
				return 1.05 / ( L + 0.05 )
			}
			assert.deepEqual( await state( 'color' ), [ '', '' ] )
			const border = await ring( 'borderTop' )
			assert.ok( border.style === 'none' || border.width === 0, 'Unselected swatch border ' + JSON.stringify( border ) )
			const outline = await ring( 'outline' )
			assert.ok( outline.style === 'none' || outline.width === 0, 'Unselected swatch outline ' + JSON.stringify( outline ) )
			// Select white, measure the checked ring, then restore the unselected state.
			await click( `${ row( 'copy-a', 'color', 'white' ) } .facet-label` )
			await settle()
			assert.deepEqual( await state( 'color' ), [ 'white', '' ] )
			const selected = { border: await ring( 'borderTop' ), outline: await ring( 'outline' ) }
			await click( `${ row( 'copy-a', 'color', 'white' ) } .facet-label` )
			await settle()
			assert.deepEqual( await state( 'color' ), [ '', '' ] )
			const rings = Object.values( selected ).filter( ( r ) => r.style !== 'none' && r.width > 0 )
			assert.ok( rings.length > 0, 'The selected swatch draws a ring: ' + JSON.stringify( selected ) )
			for ( const r of rings ) {
				const contrast = contrastOnWhite( r.color )
				assert.ok( contrast >= 3, 'Selected ring contrast against white ' + contrast.toFixed( 2 ) + ' (' + r.color + ')' )
			}
			const heights = await evaluate( `[ ...document.querySelectorAll( '#copy-a label.facet-checkbox, #copy-a label.facet-radio' ) ].map( ( l ) => l.getBoundingClientRect().height )` )
			assert.ok( Math.min( ...heights ) >= 24, 'Smallest label ' + Math.min( ...heights ) )
		} ),
	]
	for ( const step of steps ) {
		await step( page )
	}
	assert.deepEqual( page.exceptions, [], 'No page exception.' )

	// 390 px: no horizontal overflow, and with touch emulation the larger targets apply.
	const narrow = await openPage( chrome, { width: 390, height: 844 } )
	await narrow.send( 'Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 } )
	await narrow.send( 'Emulation.setEmulatedMedia', { features: [ { name: 'pointer', value: 'coarse' }, { name: 'hover', value: 'none' } ] } ).catch( () => null )
	await sleep( 300 )
	const layout = await narrow.evaluate( `( () => ( {
		overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
		coarse: matchMedia( '(pointer: coarse)' ).matches,
		label: Math.min( ...[ ...document.querySelectorAll( '#copy-a label.facet-checkbox' ) ].map( ( l ) => l.getBoundingClientRect().height ) ),
		exclude: document.querySelector( '#copy-a button.facet-exclude' ).getBoundingClientRect().width,
	} ) )()` )
	assert.equal( layout.overflow, 0, 'No horizontal overflow at 390 px.' )
	if ( layout.coarse ) {
		assert.ok( layout.label >= 36, 'Coarse-pointer label height ' + layout.label )
		assert.ok( layout.exclude >= 36, 'Coarse-pointer exclude width ' + layout.exclude )
	}
	receipts.push( '390px: no overflow; coarse-pointer media ' + ( layout.coarse ? 'emulated: label ' + layout.label + 'px, exclude ' + layout.exclude + 'px' : 'not emulated' ) )
	console.log( 'PASS', receipts[ receipts.length - 1 ] )
	assert.deepEqual( narrow.exceptions, [], 'No page exception at 390 px.' )
} catch ( error ) {
	failed = true
	console.error( 'FAIL', error )
} finally {
	const version = await chrome.send( 'Browser.getVersion' ).catch( () => ( {} ) )
	await chrome.close()
	if ( RECEIPTS ) {
		writeFileSync( RECEIPTS, JSON.stringify( { browser: version.product, passed: receipts, failed }, null, 2 ) )
	}
	console.log( ( failed ? 'FAILED' : 'OK' ) + ' ' + receipts.length + ' browser checks in ' + ( version.product || 'Chrome' ) )
	process.exitCode = failed ? 1 : 0
}

// Storefront thin E2E browser suite: exercises the real built `assets/vue/dist/facets.min.js`
// bundle in headless Google Chrome over CDP (zero extra npm dependencies).
//
//   node tests/integration/storefront-e2e/storefront-flow-browser.mjs
//
// Verifies 5 critical visitor journeys end-to-end in a real browser DOM + real window.history:
//   1. Initial hydration with hidden category preset + checkbox filter click -> URL sync, grid swap, active chips
//   2. Checkbox value exclusion -> exclusion URL param, exclusion chip, single-chip removal keeping include active
//   3. Browser Back & Forward (real history.back / history.forward + popstate) -> URL, checkboxes, grid stay synced
//   4. Clear all on a pre-filtered page -> clears visitor filters while preserving hidden category preset
//   5. REST 503 failure & recovery -> keeps existing product grid, emits xfacets:search-failed, recovers on next click
//
// Scope limit: answers REST requests via CDP Fetch interception with synthetic data; does not
// exercise WordPress PHP, WooCommerce HPOS, or a live Elasticsearch gateway.
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = join( dirname( fileURLToPath( import.meta.url ) ), '..', '..', '..' )
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const ORIGIN = 'https://shop.test'
const BUNDLE = readFileSync( process.env.XFT_INT_BUNDLE || join( ROOT, 'assets/vue/dist/facets.min.js' ) )
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )

const CAT_FACET = {
	id: 1, slug: 'cat', title: 'Category', form_id: 84, type: 'refinement_list', display_type: 'checkbox', source: 'taxonomy',
	source_value: { taxonomy: 'product_cat' }, show_when: 'hidden', show_see_more: false, limit_visible_terms: 20, order: 1,
	enable_exclude: false, use_swatches: false, values: [], selected_values: [ 'shoes' ], selected_values_excluded: [],
}

const COLOR_FACET = {
	id: 2, slug: 'color', title: 'Color', form_id: 84, type: 'refinement_list', display_type: 'checkbox', source: 'meta_field',
	source_value: { meta_field: 'color' }, show_when: 'always', show_see_more: false, limit_visible_terms: 20, order: 2,
	enable_exclude: true, use_swatches: false, values: [], selected_values: [], selected_values_excluded: [],
}

const STATE = {
	form_id: 84,
	facets: { cat: CAT_FACET, color: COLOR_FACET },
	facet_order: [ 1, 2 ],
	facet_order_source: 'configured',
}

const INITIAL_FACETS = {
	cat: { values: [ { slug: 'shoes', label: 'Shoes', count: 24 } ], selected_values: [ 'shoes' ], selected_values_excluded: [] },
	color: {
		values: [
			{ slug: 'black', label: 'Black', count: 14 },
			{ slug: 'white', label: 'White', count: 10 },
		],
		selected_values: [],
		selected_values_excluded: [],
	},
}

const requests = []
let nextStatusOverride = null

function buildSearchReply( params ) {
	const cats = params.getAll( 'f_cat[]' )
	const colors = params.getAll( 'f_color[]' )
	const excludedColors = params.getAll( 'f_color_excluded[]' )
	requests.push( { cats, colors, excludedColors, raw: params.toString() } )

	if ( nextStatusOverride ) {
		const status = nextStatusOverride
		nextStatusOverride = null
		return { status, body: { code: 'xfacets_gateway_unavailable', message: 'Temporary outage' } }
	}

	const seq = requests.length
	const label = `grid#${ seq } cat=[${ cats.join( ',' ) }] color=[${ colors.join( ',' ) }] excl=[${ excludedColors.join( ',' ) }]`
	const count = colors.includes( 'black' ) ? ( excludedColors.includes( 'white' ) ? 9 : 14 ) : 24
	return {
		status: 200,
		body: {
			facets: {
				cat: {
					values: [ { slug: 'shoes', label: 'Shoes', count } ],
					selected_values: cats,
					selected_values_excluded: [],
				},
				color: {
					values: [
						{ slug: 'black', label: 'Black', count: 14 },
						{ slug: 'white', label: 'White', count: 10 },
					],
					selected_values: colors,
					selected_values_excluded: excludedColors,
				},
			},
			count,
			offset: 0,
			html: `<div class="xfacets-search-results" data-grid-seq="${ seq }">${ label }</div>`,
		},
	}
}

const PAGE = `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body>
<div class="xfacets-applied-filters-app" data-state='{"form_id":84}'></div>
<div class="xfacets-search-facets">
	<div class="xfacets-form-app form-id-84" id="sidebar-form" data-state='${ JSON.stringify( STATE ) }'></div>
</div>
<div class="xfacets-search-results" id="shop-results">initial server grid (shoes)</div>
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
	window.XKIT_Utils = { blockUI: function () {}, toast: function () { window.__toasts.push( true ) } };
	window.xkit_params = { search_url: '${ ORIGIN }/wp-json/xfacets/v1/search/products', ajax_failed: 'Search failed' };
	window.xkit_i18n = { facets: { Active: 'Active', 'Clear all': 'Clear all' } };
	window.xfacets_search_data = {
		facets_prefix: 'f_', limit: 12, page: 1, count: 24, offset: 0, rest_language: '', is_search_mode: false, sort: 'popularity',
		initial_facets: ${ JSON.stringify( INITIAL_FACETS ) },
	};
	String.prototype.capitalize = function () { return this.charAt( 0 ).toUpperCase() + this.slice( 1 ) };

	window.__events = [];
	window.__toasts = [];
	[ 'xfacets:results-updated', 'xfacets:search-failed' ].forEach( function ( name ) {
		document.addEventListener( name, function ( event ) {
			window.__events.push( { type: event.type, source: event.detail && event.detail.source } );
		} );
	} );
})();
</script>
<script src="/facets.min.js"></script>
<script>jQuery( window ).trigger( 'xfacets_initial_load_data_from_server' )</script>
</body></html>`

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xfacets-e2e-chrome-' ) )
	const proc = spawn(
		CHROME,
		[ '--headless=new', '--remote-debugging-port=0', '--user-data-dir=' + profile, '--no-first-run', '--no-default-browser-check', '--disable-extensions', 'about:blank' ],
		{ stdio: [ 'ignore', 'ignore', 'pipe' ] }
	)
	const wsUrl = await new Promise( ( resolve, reject ) => {
		let buffer = ''
		proc.stderr.on( 'data', ( chunk ) => {
			buffer += chunk
			const match = buffer.match( /DevTools listening on (ws:\/\/\S+)/ )
			if ( match ) resolve( match[ 1 ] )
		} )
		proc.on( 'exit', () => reject( new Error( 'Chrome exited: ' + buffer ) ) )
		setTimeout( () => reject( new Error( 'Chrome did not start within 20s' ) ), 20000 )
	} )
	const socket = new WebSocket( wsUrl )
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
		await sleep( 300 )
		rmSync( profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 } )
	}
	return { send, listen: ( fn ) => listeners.push( fn ), close }
}

async function openStorefront( chrome ) {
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
			requestId: event.params.requestId,
			responseCode: status,
			responseHeaders: [ { name: 'Content-Type', value: type } ],
			body: Buffer.from( body ).toString( 'base64' ),
		} )
		if ( url.origin !== ORIGIN ) return reply( 404, 'text/plain', 'offline' )
		if ( '/shop/shoes/' === url.pathname ) return reply( 200, 'text/html; charset=utf-8', PAGE )
		if ( '/facets.min.js' === url.pathname ) return reply( 200, 'application/javascript', BUNDLE )
		if ( '/wp-json/xfacets/v1/search/products' === url.pathname ) {
			const res = buildSearchReply( url.searchParams )
			await sleep( 20 )
			return reply( res.status, 'application/json', JSON.stringify( res.body ) )
		}
		return reply( 404, 'text/plain', 'not found' )
	} )
	await send( 'Fetch.enable', { patterns: [ { urlPattern: '*' } ] } )
	await send( 'Runtime.enable' )
	await send( 'Page.enable' )
	await send( 'Page.navigate', { url: ORIGIN + '/shop/shoes/' } )

	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	const waitFor = async ( expression, label, timeoutMs = 5000 ) => {
		const start = Date.now()
		while ( Date.now() - start < timeoutMs ) {
			if ( await evaluate( expression ).catch( () => false ) ) return
			await sleep( 40 )
		}
		throw new Error( 'Timed out waiting for: ' + label )
	}
	const click = async ( selector ) => {
		await waitFor( `Boolean( document.querySelector( ${ JSON.stringify( selector ) } ) )`, selector )
		const { x, y } = await evaluate( `( () => { const el = document.querySelector( ${ JSON.stringify( selector ) } ); el.scrollIntoView(); const r = el.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 } } )()` )
		for ( const type of [ 'mouseMoved', 'mousePressed', 'mouseReleased' ] ) {
			await send( 'Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 } )
		}
	}

	await waitFor( 'document.querySelectorAll( "#sidebar-form input.facet-input" ).length >= 2', 'initial checkboxes' )
	await sleep( 150 )
	return { evaluate, waitFor, click, exceptions }
}

const chrome = await launchChrome()
let failed = false
try {
	const { evaluate, waitFor, click, exceptions } = await openStorefront( chrome )
	const step = async ( name, fn ) => {
		await fn()
		console.log( 'PASS', name )
	}

	await step( '1. Checkbox filter click syncs URL, preserves hidden category preset, updates grid & renders Clear all', async () => {
		// Hidden category facet must not render in the sidebar.
		assert.equal( await evaluate( 'Boolean( document.querySelector( "#sidebar-form input[value=shoes]" ) )' ), false )
		await click( '#sidebar-form .facet-row:has(input[value="black"]) .facet-label' )
		await waitFor( 'document.querySelector( "#shop-results" ).textContent.includes( "grid#1" )', 'grid#1 after clicking Black' )

		const url = await evaluate( 'window.location.href' )
		const params = new URL( url ).searchParams
		assert.equal( params.get( 'f_color' ), 'black' )
		assert.deepEqual( requests[ 0 ].cats, [ 'shoes' ], 'Hidden category preset must accompany REST search' )
		assert.deepEqual( requests[ 0 ].colors, [ 'black' ] )
		assert.equal( await evaluate( 'Boolean( document.querySelector( ".clear-all-btn" ) )' ), true )
	} )

	await step( '2. Exclusion toggle adds excluded param & chip, and single-chip click removes only exclusion', async () => {
		await click( '#sidebar-form button.facet-exclude[data-value="white"]' )
		await waitFor( 'document.querySelector( "#shop-results" ).textContent.includes( "grid#2" )', 'grid#2 after excluding White' )

		const urlWithExcl = new URL( await evaluate( 'window.location.href' ) )
		assert.equal( urlWithExcl.searchParams.get( 'f_color' ), 'black' )
		assert.equal( urlWithExcl.searchParams.get( 'f_color_excluded' ), 'white' )
		assert.equal( await evaluate( 'document.querySelectorAll( "button.filter-chip--excluded" ).length' ), 1 )

		await click( 'button.filter-chip--excluded' )
		await waitFor( 'document.querySelector( "#shop-results" ).textContent.includes( "grid#3" )', 'grid#3 after removing exclusion chip' )

		const urlAfterChip = new URL( await evaluate( 'window.location.href' ) )
		assert.equal( urlAfterChip.searchParams.get( 'f_color' ), 'black' )
		assert.equal( urlAfterChip.searchParams.get( 'f_color_excluded' ), null )
		assert.equal( await evaluate( 'document.querySelectorAll( "button.filter-chip--excluded" ).length' ), 0 )
	} )

	await step( '3. Browser Back and Forward restore URL, exclusion state, and grid via real popstate', async () => {
		await evaluate( 'window.history.back(); true' )
		await waitFor( 'document.querySelector( "#shop-results" ).textContent.includes( "grid#4" )', 'grid#4 after history.back()' )
		const backParams = new URL( await evaluate( 'window.location.href' ) ).searchParams
		assert.equal( backParams.get( 'f_color' ), 'black' )
		assert.equal( backParams.get( 'f_color_excluded' ), 'white' )
		assert.deepEqual( requests.at( -1 ).cats, [ 'shoes' ] )

		await evaluate( 'window.history.forward(); true' )
		await waitFor( 'document.querySelector( "#shop-results" ).textContent.includes( "grid#5" )', 'grid#5 after history.forward()' )
		const fwdParams = new URL( await evaluate( 'window.location.href' ) ).searchParams
		assert.equal( fwdParams.get( 'f_color' ), 'black' )
		assert.equal( fwdParams.get( 'f_color_excluded' ), null )
	} )

	await step( '4. Clear all clears visitor filter while keeping hidden category preset', async () => {
		await click( '.clear-all-btn' )
		await waitFor( 'document.querySelector( "#shop-results" ).textContent.includes( "grid#6" )', 'grid#6 after Clear all' )
		const clearedParams = new URL( await evaluate( 'window.location.href' ) ).searchParams
		assert.equal( clearedParams.get( 'f_color' ), null )
		assert.equal( clearedParams.get( 'f_color_excluded' ), null )
		assert.deepEqual( requests.at( -1 ).cats, [ 'shoes' ], 'Clear all must preserve hidden category preset' )
		assert.deepEqual( requests.at( -1 ).colors, [] )
		assert.equal( await evaluate( 'Boolean( document.querySelector( ".clear-all-btn" ) )' ), false )
	} )

	await step( '5. REST 503 preserves existing grid, emits xfacets:search-failed, and recovers on next click', async () => {
		const gridBefore = await evaluate( 'document.querySelector( "#shop-results" ).textContent' )
		await evaluate( 'window.__events = []; true' )
		nextStatusOverride = 503

		await click( '#sidebar-form .facet-row:has(input[value="white"]) .facet-label' )
		await waitFor( 'window.__events.some( e => e.type === "xfacets:search-failed" )', 'xfacets:search-failed on 503' )

		assert.equal( await evaluate( 'document.querySelector( "#shop-results" ).textContent' ), gridBefore, '503 must preserve existing grid' )
		const events = await evaluate( 'window.__events' )
		assert.equal( events.some( ( e ) => 'xfacets:results-updated' === e.type ), false, '503 must not emit results-updated' )

		// Next click recovers cleanly.
		await click( '#sidebar-form .facet-row:has(input[value="black"]) .facet-label' )
		await waitFor( 'document.querySelector( "#shop-results" ).textContent.includes( "grid#8" )', 'grid#8 after recovery' )
		assert.deepEqual( requests.at( -1 ).cats, [ 'shoes' ] )
		assert.equal( requests.at( -1 ).colors.includes( 'black' ), true )
	} )

	assert.deepEqual( exceptions, [], 'Zero uncaught browser runtime exceptions expected' )
	console.log( 'All 5 storefront E2E browser journeys passed.' )
} catch ( error ) {
	failed = true
	console.error( error )
} finally {
	await chrome.close()
	if ( failed ) process.exit( 1 )
}

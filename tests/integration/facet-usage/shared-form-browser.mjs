// One shared form, two categories, two orders, in a real Chrome (XFT-165).
//
//   XFT_INT_DIR=… runtime.sh shared-form       # leaves Pantaloni ordered, Geci iarnă configured
//   XFT_INT_DIR=… runtime.sh serve &
//   XFT_INT_DIR=… node tests/integration/facet-usage/shared-form-browser.mjs [screenshot-dir]
//
// The storefront runs in a fresh anonymous browser context, the admin logged in. Collection is
// off and there is no managed connection: this is the manual path. All data is synthetic. Uses
// the Chrome DevTools Protocol over Node's built-in WebSocket.
import assert from 'node:assert/strict'
import { execFileSync, spawn } from 'node:child_process'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = dirname( fileURLToPath( import.meta.url ) )
const RUNTIME = join( HERE, 'runtime.sh' )
const ORIGIN = process.env.XFT_INT_WEB_ORIGIN || 'http://127.0.0.1:19243'
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const SHOTS = process.argv[ 2 ] || ''
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )
const wpEval = ( code ) => execFileSync( RUNTIME, [ 'wp', 'eval', code ], { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim()

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xft165-chrome-' ) )
	const proc = spawn( CHROME, [ '--headless=new', '--remote-debugging-port=0', '--user-data-dir=' + profile, '--no-first-run', '--no-default-browser-check', '--disable-extensions', 'about:blank' ], { stdio: [ 'ignore', 'ignore', 'pipe' ] } )
	const url = await new Promise( ( resolve, reject ) => {
		let buffer = ''
		proc.stderr.on( 'data', ( chunk ) => {
			buffer += chunk
			const match = buffer.match( /DevTools listening on (ws:\/\/\S+)/ )
			if ( match ) resolve( match[1] )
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
		// Chrome's helper processes can still write briefly after the browser process exits.
		await sleep( 500 )
		rmSync( profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 } )
	}
	return { send, listen: ( listener ) => listeners.push( listener ), close }
}

async function openTab( chrome, { width = 1280, height = 1600, mobile = false, anonymous = false } = {} ) {
	const params = { url: 'about:blank' }
	if ( anonymous ) params.browserContextId = ( await chrome.send( 'Target.createBrowserContext' ) ).browserContextId
	const { targetId } = await chrome.send( 'Target.createTarget', params )
	const { sessionId } = await chrome.send( 'Target.attachToTarget', { targetId, flatten: true } )
	const send = ( method, p ) => chrome.send( method, p, sessionId )
	const exceptions = []
	const warnings = []
	let intercepted = null
	chrome.listen( ( event ) => {
		if ( event.sessionId !== sessionId ) return
		if ( 'Runtime.exceptionThrown' === event.method ) {
			exceptions.push( event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text )
		} else if ( 'Runtime.consoleAPICalled' === event.method && [ 'warning', 'error' ].includes( event.params.type ) ) {
			warnings.push( event.params.args.map( ( arg ) => arg.value ?? arg.description ?? '' ).join( ' ' ) )
		} else if ( 'Input.dragIntercepted' === event.method && intercepted ) {
			intercepted( event.params.data )
		}
	} )
	await send( 'Page.enable' )
	await send( 'Runtime.enable' )
	await send( 'Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile } )
	// Confirmation dialogs would block the protocol; accept them and count them instead.
	await send( 'Page.addScriptToEvaluateOnNewDocument', { source: 'window.__confirms = []; window.confirm = ( message ) => { window.__confirms.push( String( message ) ); return true };' } )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	const waitFor = ( condition, label, timeout = 15000 ) => evaluate( `new Promise( ( resolve, reject ) => { const end = Date.now() + ${ timeout }; const tick = () => { let ok = false; try { ok = ( ${ condition } ) } catch ( e ) {} ok ? resolve( true ) : ( Date.now() > end ? reject( new Error( ${ JSON.stringify( 'Timed out waiting for ' + label + ': ' ) } + document.body.innerText.slice( 0, 300 ) ) ) : setTimeout( tick, 50 ) ) }; tick() } )` )
	const go = async ( url ) => {
		await send( 'Page.navigate', { url } )
		await sleep( 300 )
		await waitFor( '"complete" === document.readyState', 'page load' )
	}
	const key = async ( name, code, keyCode, modifiers = 0 ) => {
		// Enter activates a focused button only when the key event carries its text.
		await send( 'Input.dispatchKeyEvent', { type: 'keyDown', key: name, code, windowsVirtualKeyCode: keyCode, modifiers, ...( 'Enter' === name ? { text: '\r' } : {} ) } )
		await send( 'Input.dispatchKeyEvent', { type: 'keyUp', key: name, code, windowsVirtualKeyCode: keyCode, modifiers } )
	}
	const shot = async ( name ) => {
		if ( ! SHOTS ) return
		const { data } = await send( 'Page.captureScreenshot', { format: 'png', captureBeyondViewport: true } )
		writeFileSync( join( SHOTS, name + '.png' ), Buffer.from( data, 'base64' ) )
	}
	// A real drag and drop with the mouse: press on the source, move, and let the browser start
	// its native drag, then drag over the target's upper or lower half and drop there.
	const drag = async ( from, to, half = 'upper' ) => {
		await evaluate( `document.querySelector( ${ JSON.stringify( from ) } ).scrollIntoView( { block: 'center' } )` )
		const point = ( selector, ratio ) => evaluate( `( () => { const r = document.querySelector( ${ JSON.stringify( selector ) } ).getBoundingClientRect(); return { x: Math.round( r.x + Math.min( r.width / 2, 40 ) ), y: Math.round( r.y + r.height * ${ ratio } ) } } )()` )
		const start = await point( from, 0.5 )
		const end = await point( to, 'upper' === half ? 0.25 : 0.75 )
		await send( 'Input.setInterceptDrags', { enabled: true } )
		const started = new Promise( ( resolve, reject ) => {
			intercepted = resolve
			setTimeout( () => reject( new Error( 'The browser did not start a drag from ' + from ) ), 5000 )
		} )
		await send( 'Input.dispatchMouseEvent', { type: 'mouseMoved', x: start.x, y: start.y } )
		await send( 'Input.dispatchMouseEvent', { type: 'mousePressed', x: start.x, y: start.y, button: 'left', buttons: 1, clickCount: 1 } )
		await send( 'Input.dispatchMouseEvent', { type: 'mouseMoved', x: start.x, y: start.y + 8, button: 'left', buttons: 1 } )
		await send( 'Input.dispatchMouseEvent', { type: 'mouseMoved', x: start.x, y: start.y + 16, button: 'left', buttons: 1 } )
		const data = await started
		intercepted = null
		const steps = 8
		await send( 'Input.dispatchDragEvent', { type: 'dragEnter', x: start.x, y: start.y + 16, data } )
		for ( let i = 1; i <= steps; i++ ) {
			await send( 'Input.dispatchDragEvent', { type: 'dragOver', x: end.x, y: Math.round( start.y + ( end.y - start.y ) * i / steps ), data } )
			await sleep( 40 )
		}
		await send( 'Input.dispatchDragEvent', { type: 'drop', x: end.x, y: end.y, data } )
		await send( 'Input.dispatchMouseEvent', { type: 'mouseReleased', x: end.x, y: end.y, button: 'left', buttons: 0, clickCount: 1 } )
		await send( 'Input.setInterceptDrags', { enabled: false } )
	}
	return { evaluate, waitFor, go, key, shot, drag, exceptions, warnings }
}

let failures = 0
async function step( name, run ) {
	try {
		await run()
		console.log( 'PASS ' + name )
	} catch ( error ) {
		failures++
		console.log( 'FAIL ' + name + '\n  ' + ( error?.message || error ) )
	}
}

const fixture = JSON.parse( wpEval( 'echo wp_json_encode( get_option( "xft165_int_fixture" ) );' ) )
const form = fixture.form
const names = Object.fromEntries( Object.entries( form ).filter( ( [ key ] ) => 'id' !== key ).map( ( [ key, id ] ) => [ id, key ] ) )
const shopUrl = ( category ) => ORIGIN + '/?page_id=' + fixture.page + '&f_xft165-cat=xft165-' + category
// Facets in DOM order, by fixture key: exactly what a shopper sees, top to bottom.
const seen = `[ ...document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ) ].map( ( el ) => Number( el.dataset.facetId ) )`
const mounted = `document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ).length >= 3`
const keys = ( ids ) => ids.map( ( id ) => names[ id ] || 'facet-' + id )
const titles = `[ ...document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ) ].map( ( el ) => ( el.querySelector( '.xfacets-facet--header' )?.innerText || '' ).replace( /[−+]/g, '' ).trim() )`
const JACKETS = [ 'pret', 'umplutura', 'material', 'greutate', 'marime', 'culoare' ]
const TROUSERS = [ 'pret', 'marime', 'material', 'culoare' ]

// REST refinements resolve only the default form (XFT-146): the shared form is the default one
// for this run, as it is on a store where one form holds every facet. Collection stays off.
const previousDefault = wpEval( 'echo (int) get_option( "xfacets_default_filter_form_id" );' )
wpEval( `update_option( "xfacets_default_filter_form_id", ${ form.id } ); update_option( "xfacets_initial_form_setup", true ); echo "default";` )
// No stats, for real: `shared-form.php` seeded synthetic usage for its Apply test. This runtime
// holds only synthetic data, so all of it is deleted, and collection is off.
const usage = JSON.parse( wpEval( '$l = new XFacets_Facet_Usage_Lifecycle(); $l->disable(); $l->delete_now(); global $wpdb; echo wp_json_encode( array( "collecting" => XFacets_Facet_Usage_Context::collection_open(), "marks" => (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . XFacets_Facet_Usage_Store::marks_table() ), "daily" => (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . XFacets_Facet_Usage_Store::daily_table() ) ) );' ) )
assert.deepEqual( usage, { collecting: false, marks: 0, daily: 0 }, 'The run does not start without collection and without stats.' )

const chrome = await launchChrome()
try {
	const shop = await openTab( chrome, { anonymous: true } )
	await step( 'jackets and trousers share one form and each shows its own facets in its own order', async () => {
		await shop.go( shopUrl( 'geci' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), JACKETS, 'Geci iarnă' )
		assert.deepEqual( await shop.evaluate( titles ), [ 'Preț', 'Umplutură', 'Material', 'Greutate umplutură', 'Mărime', 'Culoare' ], 'Geci iarnă titles' )
		await shop.shot( 'shared-form-geci-iarna' )

		await shop.go( shopUrl( 'pantaloni' ) )
		await shop.waitFor( mounted, 'the facet app' )
		// Four facets, in the trousers order; the two filling facets are not in the page at all,
		// so nothing is left where they would have been.
		assert.deepEqual( keys( await shop.evaluate( seen ) ), TROUSERS, 'Pantaloni' )
		assert.deepEqual( await shop.evaluate( titles ), [ 'Preț', 'Mărime', 'Material', 'Culoare' ], 'Pantaloni titles' )
		assert.equal( await shop.evaluate( `/Umplutură/.test( document.querySelector( '.xfacets-form-app' ).innerText )` ), false, 'A facet without values is visible on trousers.' )
		const gaps = await shop.evaluate( `[ ...document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ) ].filter( ( el ) => 0 === el.getBoundingClientRect().height ).length` )
		assert.equal( gaps, 0, 'An empty facet container is left in the page.' )
		await shop.shot( 'shared-form-pantaloni' )
	} )

	await step( 'refining keeps the order and the positions of the facets shown', async () => {
		const before = await shop.evaluate( seen )
		const count = await shop.evaluate( 'document.querySelector( ".xfacets-search-results" ).innerText' )
		await shop.evaluate( `[ ...document.querySelectorAll( '[data-facet-id="${ form.marime }"] .facet-checkbox' ) ].find( ( el ) => el.innerText.trim().startsWith( 'M' ) ).click()` )
		await shop.waitFor( `document.querySelector( '.xfacets-search-results' ).innerText !== ${ JSON.stringify( count ) }`, 'the refined results' )
		await sleep( 400 )
		assert.deepEqual( await shop.evaluate( seen ), before, 'A refinement reordered or removed a facet.' )
		// One trouser is left (M, bumbac, negru): Material and Culoare narrow, and stay in place.
		await shop.evaluate( `[ ...document.querySelectorAll( '[data-facet-id="${ form.culoare }"] .facet-checkbox' ) ].find( ( el ) => /Negru/.test( el.innerText ) ).click()` )
		await sleep( 1200 )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), TROUSERS, 'A second refinement changed the order.' )
		assert.equal( await shop.evaluate( 'JSON.parse( document.querySelector( ".xfacets-form-app" ).dataset.state ).facet_order_source' ), 'manual' )
	} )

	const admin = await openTab( chrome )
	// The one facet list of the editor: "All categories" is the shared form order, a selected
	// category shows that category's own order over the facets shoppers see there.
	const EDITOR = ORIGIN + '/wp-admin/admin.php?page=xfacets-filter-forms'
	const app = '.xkit-app'
	const list = '.xkit-facet-list'
	const select = '#xfacets-order-category'
	const rows = () => admin.evaluate( `[ ...document.querySelectorAll( '${ list } article[data-shown="1"]' ) ].map( ( el ) => Number( el.dataset.facetId ) )` )
	const row = ( id ) => `${ list } article[data-facet-id="${ id }"]`
	const button = ( id, label ) => `[ ...document.querySelectorAll( '${ row( id ) } button' ) ].find( ( b ) => ( b.getAttribute( 'aria-label' ) || '' ).startsWith( ${ JSON.stringify( label ) } ) )`
	const mode = () => admin.evaluate( `document.querySelector( '${ list }' ).dataset.order` )
	const settled = `! document.querySelector( '${ select }' ).disabled && ! /Loading…/.test( document.querySelector( '.xkit-filterbar__hint' ).innerText )`
	const pick = async ( name ) => {
		const option = `[ ...document.querySelector( '${ select }' ).options ].find( ( o ) => o.text.startsWith( ${ JSON.stringify( name ) } ) )`
		await admin.waitFor( `${ settled } && !! ${ option }`, 'the category ' + name + ' in the selector' )
		await admin.evaluate( `( () => { const el = document.querySelector( '${ select }' ); el.value = ${ option }.value; el.dispatchEvent( new Event( 'change', { bubbles: true } ) ) } )()` )
		if ( 'All categories' === name ) {
			await admin.waitFor( `'shared' === document.querySelector( '${ list }' ).dataset.order`, 'the shared order' )
			return
		}
		await admin.waitFor( `'category' === document.querySelector( '${ list }' ).dataset.order && ${ settled } && document.querySelector( '.xkit-filterbar__hint' ).innerText.startsWith( ${ JSON.stringify( name ) } ) && document.querySelectorAll( '${ list } article[data-shown="1"]' ).length > 0`, 'the order of ' + name )
	}
	// What is stored: each category's entry for this form, and the shared order of the form.
	const stored = () => JSON.parse( wpEval( `$f = get_option( "xft165_int_fixture" ); $s = new XFacets_Facet_Order_Store(); $out = array(); foreach ( $f["terms"] as $key => $term ) { $e = $s->get( (int) $term, (int) $f["form"]["id"] ); $out[ $key ] = null === $e ? null : array( $e["mode"], $e["order"], $e["pins"] ); } $out["shared"] = array_map( static fn( $facet ) => (int) $facet->get_id(), array_values( xfacets_get_filter_form( (int) $f["form"]["id"] )->get_facets() ) ); echo wp_json_encode( $out );` ) )
	const except = ( state, key ) => JSON.stringify( Object.fromEntries( Object.entries( state ).filter( ( [ name ] ) => name !== key ) ) )

	await step( 'admin, collection off and no stats: the editor lists what shoppers see and reorders it', async () => {
		await admin.go( ORIGIN + '/wp-login.php' )
		await admin.evaluate( `( () => { document.getElementById( 'user_login' ).value = 'xft141-admin'; document.getElementById( 'user_pass' ).value = 'synthetic-admin-password'; document.getElementById( 'loginform' ).submit() } )()` )
		await sleep( 1500 )
		// The Popular Facets tab agrees: the switch is off and there is nothing measured.
		await admin.go( ORIGIN + '/wp-admin/admin.php?page=xfacets-filter-forms&tab=popular-facets' )
		await admin.waitFor( `document.querySelector( '#xfacets-panel-popular-facets #xfacets-fu-enabled' )`, 'the activation checkbox' )
		assert.equal( await admin.evaluate( `document.querySelector( '#xfacets-panel-popular-facets #xfacets-fu-enabled' ).checked` ), false, 'Collection is on.' )
		await admin.waitFor( `/No measured data/.test( document.querySelector( '#xfacets-panel-popular-facets' ).innerText )`, 'the empty report' )
		assert.equal( await admin.evaluate( `document.querySelector( '#xfacets-panel-popular-facets #xfacets-fu-category' ).value` ), '0', 'The empty tab is not on No cat.' )
		assert.equal( await admin.evaluate( `!! document.querySelector( '#xfacets-panel-popular-facets [data-order="suggested"]' )` ), false, 'A suggestion exists.' )
		await admin.shot( 'shared-form-no-stats' )

		// One list, opening on the shared order of every facet; no second "Order by category" list.
		await admin.go( EDITOR )
		await admin.waitFor( `document.querySelector( '${ list }' ) && ${ settled }`, 'the facet list' )
		assert.deepEqual( [ await mode(), await admin.evaluate( `document.querySelector( '${ select }' ).value` ), await admin.evaluate( `document.querySelectorAll( '${ list }' ).length` ), await admin.evaluate( `!! document.querySelector( '.xkit-category-order' )` ) ], [ 'shared', '', 1, false ], 'The editor does not open on one shared list.' )
		assert.deepEqual( await admin.evaluate( `[ ...document.querySelectorAll( '${ list } article' ) ].map( ( el ) => Number( el.dataset.facetId ) )` ), stored().shared, 'All categories is not the shared form order.' )
		assert.equal( await admin.evaluate( `!! document.querySelector( '[data-note="category-order"]' )` ), false )

		await pick( 'Pantaloni' )
		// Four placed rows, the trousers order; the two filling facets follow without a position.
		assert.deepEqual( keys( await rows() ), TROUSERS, 'The editor does not list what trousers show.' )
		assert.deepEqual( await admin.evaluate( `[ ...document.querySelectorAll( '${ list } article[data-shown="0"]' ) ].filter( ( el ) => /Not shown in this category/i.test( el.innerText ) ).map( ( el ) => Number( el.dataset.facetId ) ).sort()` ), [ form.umplutura, form.greutate ].sort(), 'The editor does not mark the facets trousers lack.' )
		assert.equal( await admin.evaluate( `[ ...document.querySelectorAll( '${ list } article[data-shown="0"]' ) ].some( ( el ) => el.querySelector( '.xkit-facet__drag' ) || [ ...el.querySelectorAll( 'button' ) ].some( ( b ) => /Move|Pin/.test( b.getAttribute( 'aria-label' ) || '' ) ) )` ), false, 'A facet the category does not show can be placed.' )
		assert.equal( await admin.evaluate( `document.querySelector( '[data-note="category-order"]' ).innerText` ), 'Sorting changes only this category. Facet settings remain shared.' )
		assert.match( await admin.evaluate( 'location.search' ), new RegExp( 'page=xfacets-filter-forms.*xfacets_category=' + fixture.terms.pantaloni + '$' ), 'The category is not in the URL.' )
		await admin.shot( 'shared-form-editor-pantaloni' )

		// Pin Culoare where it is, fourth of four: the label says 4, not its slot in the form.
		await admin.evaluate( `${ button( form.culoare, 'Pin at this position' ) }.click()` )
		await admin.waitFor( `document.querySelector( '${ row( form.culoare ) } .is-pinned' )`, 'the pin' )
		assert.match( await admin.evaluate( `document.querySelector( '${ row( form.culoare ) } .is-pinned' ).innerText` ), /4$/, 'The pin label is not the position shoppers see.' )
		assert.equal( await admin.evaluate( `!! document.querySelector( '${ row( form.culoare ) } .xkit-facet__drag' )` ), false, 'A pinned facet can be dragged.' )
		await admin.waitFor( settled, 'the pin to settle' )
		await admin.evaluate( `${ button( form.culoare, 'Unpin' ) }.click()` )
		await admin.waitFor( `! document.querySelector( '${ list } .is-pinned' ) && ${ settled }`, 'the unpin' )

		// Keyboard: Material up one place, and back down, leaves the acceptance order.
		await admin.evaluate( `${ button( form.material, 'Move up' ) }.focus()` )
		await admin.key( 'Enter', 'Enter', 13 )
		await admin.waitFor( `/moved for this category/.test( document.querySelector( '${ app }' ).innerText ) && ${ settled }`, 'the move notice' )
		assert.deepEqual( keys( await rows() ), [ 'pret', 'material', 'marime', 'culoare' ] )
		await shop.go( shopUrl( 'pantaloni' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), [ 'pret', 'material', 'marime', 'culoare' ], 'The storefront does not follow the editor.' )
		await admin.evaluate( `${ button( form.material, 'Move down' ) }.click()` )
		await admin.waitFor( `document.querySelectorAll( '${ list } article[data-shown="1"]' )[ 1 ].dataset.facetId === '${ form.marime }' && ${ settled }`, 'the move back' )
		assert.deepEqual( keys( await rows() ), TROUSERS )

		// Jackets list all six and hide none; they are untouched by any of this.
		await pick( 'Geci iarnă' )
		assert.deepEqual( keys( await rows() ), JACKETS, 'Jackets changed, or lost a facet.' )
		assert.equal( await admin.evaluate( `[ ...document.querySelectorAll( '${ list } article' ) ].some( ( el ) => /Not shown in this category/i.test( el.innerText ) )` ), false, 'Jackets are told a facet is hidden.' )
		await admin.shot( 'shared-form-editor-geci-iarna' )
	} )

	await step( 'restore returns only that category to the form order', async () => {
		await pick( 'Pantaloni' )
		await admin.evaluate( `document.querySelector( '[data-action="restore-category-order"]' ).click()` )
		await admin.waitFor( `/configured order is restored/.test( document.querySelector( '${ app }' ).innerText ) && ${ settled }`, 'the restore notice' )
		assert.deepEqual( keys( await rows() ), [ 'pret', 'material', 'marime', 'culoare' ], 'Restore is not the form order minus the facets trousers lack.' )
		assert.equal( await admin.evaluate( `!! document.querySelector( '[data-action="restore-category-order"]' )` ), false, 'Restore is offered for a category without its own order.' )
		await shop.go( shopUrl( 'pantaloni' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), [ 'pret', 'material', 'marime', 'culoare' ] )
		assert.equal( await shop.evaluate( 'JSON.parse( document.querySelector( ".xfacets-form-app" ).dataset.state ).facet_order_source' ), 'configured' )
		await shop.go( shopUrl( 'geci' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), JACKETS, 'Restoring trousers changed jackets.' )

		// Back to the acceptance order for trousers.
		await admin.evaluate( `${ button( form.marime, 'Move up' ) }.click()` )
		await admin.waitFor( `/moved for this category/.test( document.querySelector( '${ app }' ).innerText ) && ${ settled }`, 'the move notice' )
		await shop.go( shopUrl( 'pantaloni' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), TROUSERS )
	} )

	await step( 'a drag and drop saves only the selected category, and All categories only the shared order', async () => {
		const handle = ( id ) => `${ row( id ) } .xkit-facet__drag`
		// Trousers: drag Culoare, last of four, above Mărime. One request stores the whole order.
		await pick( 'Pantaloni' )
		const before = stored()
		await admin.evaluate( 'window.__posts = []; window.__fetch = window.__fetch || window.fetch; window.fetch = ( url, init ) => { window.__posts.push( String( init?.body ) ); return window.__fetch( url, init ) }' )
		await admin.drag( handle( form.culoare ), row( form.marime ), 'upper' )
		await admin.waitFor( `/order is saved for this category/.test( document.querySelector( '${ app }' ).innerText ) && ${ settled }`, 'the saved drag' )
		assert.deepEqual( keys( await rows() ), [ 'pret', 'culoare', 'marime', 'material' ], 'The list does not show the dropped order.' )
		const writes = ( await admin.evaluate( 'window.__posts' ) ).filter( ( body ) => /action=xfacets_facet_order_(reorder|move)|xfacets_update_facets_order/.test( body ) )
		assert.equal( writes.length, 1, 'A drag is not one request: ' + writes.join( ' | ' ) )
		assert.match( decodeURIComponent( writes[ 0 ] ), new RegExp( 'action=xfacets_facet_order_reorder.*category_id=' + fixture.terms.pantaloni + '.*order=' + [ form.pret, form.culoare, form.marime, form.material ].join( ',' ) + '$' ) )
		const after = stored()
		assert.deepEqual( [ after.pantaloni[ 0 ], keys( after.pantaloni[ 1 ].slice( 0, 4 ) ) ], [ 'manual', [ 'pret', 'culoare', 'marime', 'material' ] ], 'The dropped order is not what was stored.' )
		assert.equal( except( after, 'pantaloni' ), except( before, 'pantaloni' ), 'The drag changed the shared order or another category.' )
		await shop.go( shopUrl( 'pantaloni' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), [ 'pret', 'culoare', 'marime', 'material' ], 'The storefront does not show the dropped order.' )
		await shop.go( shopUrl( 'geci' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), JACKETS, 'Dragging trousers changed jackets.' )

		// A refresh, or the copied link, opens the same category and order; nothing is written.
		const link = await admin.evaluate( 'location.href' )
		await admin.go( link )
		await admin.waitFor( `'category' === document.querySelector( '${ list }' )?.dataset.order && ${ settled } && document.querySelectorAll( '${ list } article[data-shown="1"]' ).length === 4`, 'the restored category' )
		assert.deepEqual( [ await admin.evaluate( `document.querySelector( '${ select }' ).value` ), keys( await rows() ) ], [ String( fixture.terms.pantaloni ), [ 'pret', 'culoare', 'marime', 'material' ] ], 'A refresh lost the category or its order.' )
		// A link naming a category that does not exist opens the shared order and selects nothing.
		await admin.go( EDITOR + '&xfacets_category=999999999' )
		await admin.waitFor( `document.querySelector( '${ list }' ) && /not available in this language/.test( document.querySelector( '${ app }' ).innerText )`, 'the notice for a bad link' )
		assert.deepEqual( [ await mode(), await admin.evaluate( `document.querySelector( '${ select }' ).value` ), /xfacets_category/.test( await admin.evaluate( 'location.search' ) ) ], [ 'shared', '', false ], 'A bad link selected a category.' )
		assert.equal( JSON.stringify( stored() ), JSON.stringify( after ), 'Opening a link wrote an order.' )

		// A save the server refuses: the order changed elsewhere. The list shows what is stored,
		// not what was dropped.
		await pick( 'Pantaloni' )
		wpEval( `$f = get_option( "xft165_int_fixture" ); $c = array( "lang" => $f["lang"], "form_id" => (int) $f["form"]["id"], "category_id" => (int) $f["terms"]["pantaloni"] ); $rows = XFacets_Facet_Order_Manager::scope_rows( $c ); $m = new XFacets_Facet_Order_Manager(); $h = XFacets_Facet_Order_Visibility::hidden_ids( $c, $rows ); $s = $m->state( $rows, $c ); $s = $m->pin( $rows, $c, ${ form.pret }, 1, $s["version"], $h ); $m->unpin( $rows, $c, ${ form.pret }, $s["version"], $h ); echo "changed";` )
		await admin.drag( handle( form.material ), row( form.pret ), 'upper' )
		await admin.waitFor( `/changed elsewhere and has been reloaded/.test( document.querySelector( '${ app }' ).innerText ) && ${ settled }`, 'the conflict notice' )
		assert.deepEqual( keys( await rows() ), [ 'pret', 'culoare', 'marime', 'material' ], 'A refused drop is still shown.' )
		assert.deepEqual( keys( stored().pantaloni[ 1 ].slice( 0, 4 ) ), [ 'pret', 'culoare', 'marime', 'material' ], 'A refused drop was stored.' )
		// Back to the acceptance order, by dragging Culoare below Material.
		await admin.drag( handle( form.culoare ), row( form.material ), 'lower' )
		await admin.waitFor( `/order is saved for this category/.test( document.querySelector( '${ app }' ).innerText ) && ${ settled }`, 'the drag back' )
		assert.deepEqual( keys( await rows() ), TROUSERS )

		// All categories: the same drag saves the shared form order through its own path, and
		// no category's stored order changes.
		await pick( 'All categories' )
		const shared = stored()
		const first = shared.shared[ 0 ]
		const second = shared.shared[ 1 ]
		await admin.evaluate( 'window.__posts = []; window.__sent = 0; window.__fetch = window.__fetch || window.fetch; window.fetch = ( url, init ) => { window.__posts.push( String( init?.body ) ); return window.__fetch( url, init ) }; jQuery( document ).on( "ajaxComplete", () => { window.__sent++ } )' )
		await admin.drag( handle( second ), row( first ), 'upper' )
		await admin.waitFor( 'window.__sent >= 1', 'the shared order to be saved' )
		const moved = stored()
		assert.deepEqual( moved.shared.slice( 0, 2 ), [ second, first ], 'The shared order was not saved.' )
		assert.equal( except( moved, 'shared' ), except( shared, 'shared' ), 'Dragging the shared order changed a category.' )
		assert.equal( ( await admin.evaluate( 'window.__posts' ) ).filter( ( body ) => /xfacets_facet_order_/.test( body ) && ! /_(list|categories|state)&/.test( body ) ).length, 0, 'The shared drag wrote a category order.' )
		// Keyboard, shared order: move it back up.
		await admin.evaluate( `${ button( first, 'Move up' ) }.focus()` )
		await admin.key( 'Enter', 'Enter', 13 )
		await admin.waitFor( 'window.__sent >= 2', 'the shared order to be moved back' )
		assert.deepEqual( stored().shared, shared.shared, 'The shared order was not moved back.' )
		await shop.go( shopUrl( 'pantaloni' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( keys( await shop.evaluate( seen ) ), TROUSERS )
		await admin.shot( 'shared-form-editor-unified' )
	} )

	await step( 'no script errors', async () => {
		assert.deepEqual( [ ...shop.exceptions, ...admin.exceptions, ...admin.warnings.filter( ( line ) => /vue|xfacets/i.test( line ) ) ], [] )
	} )
} finally {
	await chrome.close()
	wpEval( `update_option( "xfacets_default_filter_form_id", ${ Number( previousDefault ) } ); echo "restored";` )
}

console.log( failures ? failures + ' failure(s)' : 'All shared-form browser scenarios passed.' )
process.exitCode = failures ? 1 : 0

// XFT-144 browser scenarios: a real Chrome checks the per-category facet order on the storefront
// (desktop, keyboard, mobile drawer) and the admin Apply / Pin / Restore controls.
//
//   XFT_INT_DIR=… runtime.sh order             # after popular; leaves the busy category applied
//   XFT_INT_DIR=… runtime.sh serve &
//   XFT_INT_DIR=… node tests/integration/facet-usage/order-browser.mjs [screenshot-dir]
//
// Storefront visits run in a fresh anonymous browser context; the admin runs logged in. Every
// category, product and facet is synthetic. Uses the Chrome DevTools Protocol over Node's
// built-in WebSocket.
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
	const profile = mkdtempSync( join( tmpdir(), 'xft144-chrome-' ) )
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
	chrome.listen( ( event ) => {
		if ( event.sessionId === sessionId && 'Runtime.exceptionThrown' === event.method ) {
			exceptions.push( event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text )
		} else if ( event.sessionId === sessionId && 'Runtime.consoleAPICalled' === event.method && [ 'warning', 'error' ].includes( event.params.type ) ) {
			warnings.push( event.params.args.map( ( arg ) => arg.value ?? arg.description ?? '' ).join( ' ' ) )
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
	return { evaluate, waitFor, go, key, shot, exceptions, warnings }
}

// Choose an option of a report selector the way a merchant does: set it and fire `change`.
const pick = ( selector, match ) => `( () => { const el = document.querySelector( '${ selector }' ); const option = [ ...el.options ].find( ( o ) => ${ match } ); el.value = option.value; el.dispatchEvent( new Event( 'change', { bubbles: true } ) ); return option.value } )()`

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

const fixture = JSON.parse( wpEval( 'echo wp_json_encode( get_option( "xft144_int_fixture" ) );' ) )
const form = fixture.report.form
const shopUrl = ( category ) => ORIGIN + '/?page_id=' + fixture.pages.shop + '&f_xft143-cat=xft143-' + category
const ADMIN = ORIGIN + '/wp-admin/admin.php?page=xfacets-filter-forms&tab=popular-facets'
const panel = '#xfacets-panel-popular-facets'

// Facet IDs in DOM order inside `root`, and the server order from the mount's data-state.
const domOrder = ( root = 'document' ) => `[ ...${ root }.querySelectorAll( '.xfacets-form-app [data-facet-id]' ) ].map( ( el ) => Number( el.dataset.facetId ) )`
const stateOrder = `JSON.parse( document.querySelector( '.xfacets-form-app' ).dataset.state ).facet_order`
const mounted = `document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ).length >= 3`
// Facet IDs of the elements keyboard focus visits, consecutive repeats collapsed.
async function tabSequence( tab, presses ) {
	const seen = []
	for ( let i = 0; i < presses; i++ ) {
		await tab.key( 'Tab', 'Tab', 9 )
		const id = await tab.evaluate( 'Number( document.activeElement?.closest( "[data-facet-id]" )?.dataset.facetId || 0 )' )
		// A focus trap (the mobile drawer) cycles: one pass is the sequence.
		if ( id && seen.includes( id ) && id !== seen[ seen.length - 1 ] ) break
		if ( id && id !== seen[ seen.length - 1 ] ) seen.push( id )
	}
	return seen
}
const inOrder = ( sequence, order ) => sequence.every( ( id, index ) => 0 === index || order.indexOf( sequence[ index - 1 ] ) < order.indexOf( id ) )

const chrome = await launchChrome()
try {
	const shop = await openTab( chrome, { anonymous: true } )
	const applied = [ form.search, form.brand, form.price ]
	const configured = [ form.search, form.price, form.brand ]

	await step( 'two categories sharing a form render their own order', async () => {
		await shop.go( shopUrl( 'busy' ) )
		await shop.waitFor( mounted, 'the facet app' )
		const busy = await shop.evaluate( domOrder() )
		assert.deepEqual( busy.slice( 0, 3 ), applied, 'busy DOM order' )
		assert.deepEqual( busy, ( await shop.evaluate( stateOrder ) ).filter( ( id ) => busy.includes( id ) ), 'The DOM does not follow facet_order.' )
		await shop.shot( 'order-busy-desktop' )
		await shop.go( shopUrl( 'quiet' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( ( await shop.evaluate( domOrder() ) ).slice( 0, 3 ), configured, 'quiet DOM order' )
		assert.equal( await shop.evaluate( 'JSON.parse( document.querySelector( ".xfacets-form-app" ).dataset.state ).facet_order_source' ), 'configured' )
	} )

	await step( 'a refinement neither reorders nor moves the controls, and keeps keyboard focus', async () => {
		await shop.go( shopUrl( 'busy' ) )
		await shop.waitFor( mounted, 'the facet app' )
		const before = await shop.evaluate( domOrder() )
		const tops = await shop.evaluate( `[ ...document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ) ].slice( 0, 2 ).map( ( el ) => Math.round( el.getBoundingClientRect().top + scrollY ) )` )
		const count = await shop.evaluate( 'document.querySelector( ".xfacets-search-results" ).innerText' )
		await shop.evaluate( `[ ...document.querySelectorAll( '[data-facet-id="${ form.brand }"] .facet-checkbox' ) ].find( ( el ) => /Acme/.test( el.innerText ) ).click()` )
		await shop.waitFor( `document.querySelector( '.xfacets-search-results' ).innerText !== ${ JSON.stringify( count ) }`, 'the refined results' )
		assert.deepEqual( await shop.evaluate( domOrder() ), before, 'A click reordered the facets.' )
		assert.deepEqual( await shop.evaluate( `[ ...document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ) ].slice( 0, 2 ).map( ( el ) => Math.round( el.getBoundingClientRect().top + scrollY ) )` ), tops, 'Controls above the clicked facet moved.' )
		// Keyboard: the price slider's lower handle, one step right (noUiSlider fires `set`).
		const handle = `document.querySelector( '[data-facet-id="${ form.price }"] .noUi-handle-lower' )`
		await shop.evaluate( `${ handle }.focus()` )
		const refined = await shop.evaluate( 'document.querySelector( ".xfacets-search-results" ).innerText' )
		for ( let i = 0; i < 12; i++ ) await shop.key( 'ArrowRight', 'ArrowRight', 39 )
		await shop.waitFor( `document.querySelector( '.xfacets-search-results' ).innerText !== ${ JSON.stringify( refined ) }`, 'the keyboard refinement' )
		await sleep( 300 )
		assert.equal( await shop.evaluate( `document.activeElement === ${ handle }` ), true, 'Keyboard focus was lost.' )
		assert.deepEqual( await shop.evaluate( domOrder() ), before, 'A keyboard refinement reordered the facets.' )
	} )

	await step( 'keyboard focus follows the applied order', async () => {
		await shop.go( shopUrl( 'busy' ) )
		await shop.waitFor( mounted, 'the facet app' )
		const order = await shop.evaluate( domOrder() )
		const sequence = await tabSequence( shop, 40 )
		assert.ok( sequence.length >= 3, 'Tab visited too few facets: ' + sequence.join( ',' ) )
		assert.ok( inOrder( sequence, order ), 'Tab order ' + sequence.join( ',' ) + ' does not follow ' + order.join( ',' ) )
		assert.equal( await shop.evaluate( '[ ...document.querySelectorAll( ".xfacets-form-app [tabindex]" ) ].filter( ( el ) => el.tabIndex > 0 ).length' ), 0 )
	} )

	const phone = await openTab( chrome, { width: 390, height: 844, mobile: true, anonymous: true } )
	await step( 'the mobile drawer shows the same order and keyboard focus follows it', async () => {
		await phone.go( shopUrl( 'busy' ) )
		await phone.waitFor( mounted, 'the facet app' )
		await phone.evaluate( 'document.querySelector( "[data-xfacets-filter-toggle]" ).click()' )
		await phone.waitFor( 'document.querySelector( "[data-xfacets-filter-drawer]" ).classList.contains( "is-open" )', 'the open drawer' )
		await sleep( 400 )
		const inDrawer = await phone.evaluate( domOrder( 'document.querySelector( "[data-xfacets-filter-panel]" )' ) )
		assert.deepEqual( inDrawer.slice( 0, 3 ), applied, 'drawer order' )
		assert.equal( await phone.evaluate( 'document.querySelector( "[data-xfacets-filter-panel]" ).getAttribute( "aria-hidden" )' ), 'false' )
		const sequence = await tabSequence( phone, 30 )
		assert.ok( sequence.length >= 3 && inOrder( sequence, inDrawer ), 'Drawer tab order ' + sequence.join( ',' ) )
		await phone.shot( 'order-busy-mobile-drawer' )
	} )

	const admin = await openTab( chrome )
	await step( 'admin: pin, restore and apply through the tab', async () => {
		await admin.go( ORIGIN + '/wp-login.php' )
		await admin.evaluate( `( () => { document.getElementById( 'user_login' ).value = 'xft141-admin'; document.getElementById( 'user_pass' ).value = 'synthetic-admin-password'; document.getElementById( 'loginform' ).submit() } )()` )
		await sleep( 1500 )
		await admin.go( ADMIN )
		// The tab opens on No cat, which has no order; the category is chosen from the selector.
		const category = `${ panel } #xfacets-fu-category`
		const busy = String( fixture.report.terms.busy )
		await admin.waitFor( `/^No cat · /.test( document.querySelector( '#xfacets-fu-report' )?.innerText || '' ) && /No eligible sessions in this period\\./.test( document.querySelector( '${ panel }' ).innerText )`, 'the empty No cat report' )
		assert.equal( await admin.evaluate( `document.querySelectorAll( '${ panel } [data-order="current"], ${ panel } [data-order="suggested"]' ).length + Number( /Apply suggested order|Restore configured order/.test( document.querySelector( '#xfacets-fu-report' ).parentElement.innerText ) )` ), 0, 'No cat offers an order.' )
		await admin.waitFor( `[ ...document.querySelector( '${ category }' ).options ].some( ( o ) => o.value === '${ busy }' )`, 'the busy category in the selector' )
		await admin.evaluate( pick( category, `o.value === '${ busy }'` ) )
		await admin.waitFor( `document.querySelector( '${ panel } [data-order="current"]' )`, 'the order section' )
		const locked = () => admin.evaluate( `[ ...document.querySelectorAll( '${ panel } .xkit-facet-usage__filters select, ${ panel } .xkit-facet-usage__period button' ) ].map( ( el ) => el.disabled )` )
		assert.ok( ( await locked() ).every( ( disabled ) => ! disabled ), 'The selectors are locked while nothing is being written.' )
		const labels = await admin.evaluate( `[ ...document.querySelectorAll( '${ panel } .xkit-facet-usage__preview-label' ) ].map( ( el ) => el.innerText.replace( /\\s+/g, ' ' ).trim() )` )
		assert.match( labels[ 0 ], /Applied/i, 'The current order is not shown as applied.' )
		await admin.shot( 'order-admin-applied' )

		// Pin the last current facet at its own position, then restore.
		// While the write is pending the scope and period cannot change, so its result is never
		// shown under another report.
		const during = await admin.evaluate( `( async () => { [ ...document.querySelectorAll( '${ panel } [data-order="current"] li' ) ].pop().querySelector( 'button' ).click(); await new Promise( ( r ) => setTimeout( r, 0 ) ); return [ ...document.querySelectorAll( '${ panel } .xkit-facet-usage__filters select, ${ panel } .xkit-facet-usage__period button' ) ].map( ( el ) => el.disabled ) } )()` )
		assert.ok( during.length >= 5 && during.every( Boolean ), 'The selectors stay usable during an order write: ' + during.join( ',' ) )
		await admin.waitFor( `/pinned for this category/.test( document.querySelector( '${ panel }' ).innerText )`, 'the pin notice' )
		await admin.waitFor( `document.querySelector( '${ panel } [data-order="current"] .is-pinned' )`, 'the pinned badge' )
		assert.ok( ( await locked() ).every( ( disabled ) => ! disabled ), 'The selectors stayed locked after the write.' )
		assert.equal( await admin.evaluate( `document.querySelector( '${ category }' ).value` ), busy, 'The write changed the selection.' )
		const restore = `[ ...document.querySelectorAll( '${ panel } .xkit-facet-usage__order-actions button' ) ].find( ( b ) => /Restore/.test( b.innerText ) )`
		await admin.evaluate( `${ restore }.click()` )
		await admin.waitFor( `/configured order is restored/.test( document.querySelector( '${ panel }' ).innerText )`, 'the restore notice' )
		await admin.waitFor( `! ${ restore }`, 'the restore button to disappear' )
		assert.equal( wpEval( `$f = get_option( "xft144_int_fixture" ); echo ( new XFacets_Facet_Order_Store() )->get( $f["report"]["terms"]["busy"], $f["report"]["form"]["id"] )["mode"];` ), 'configured' )

		const apply = `[ ...document.querySelectorAll( '${ panel } .xkit-facet-usage__order-actions button' ) ].find( ( b ) => /Apply suggested order/.test( b.innerText ) )`
		await admin.waitFor( `${ apply } && ! ${ apply }.disabled`, 'an enabled Apply button' )
		await admin.evaluate( `${ apply }.click()` )
		await admin.waitFor( `/suggested order is applied/.test( document.querySelector( '${ panel }' ).innerText )`, 'the apply notice' )
		const confirms = await admin.evaluate( 'window.__confirms' )
		assert.equal( confirms.length, 2, 'Restore and Apply must each ask for confirmation.' )
		await admin.waitFor( `[ ...document.querySelectorAll( '${ panel } [data-table="overrides"] tbody tr' ) ].some( ( tr ) => /Synthetic vitamins & supplements[\\s\\S]*Applied/.test( tr.innerText ) )`, 'the refreshed override list' )
		const overrides = await admin.evaluate( `[ ...document.querySelectorAll( '${ panel } [data-table="overrides"] tbody tr' ) ].map( ( tr ) => tr.innerText.replace( /\\s+/g, ' ' ) )` )
		// Other scenarios keep overrides on their own forms; this category has exactly one row.
		const mine = overrides.filter( ( row ) => /Synthetic vitamins & supplements/.test( row ) )
		assert.equal( mine.length, 1 )
		assert.match( mine[ 0 ], /Synthetic vitamins & supplements.*Applied/ )
		assert.deepEqual( [ admin.exceptions, admin.warnings.filter( ( line ) => /vue|xfacets/i.test( line ) ) ], [ [], [] ], 'The tab raised errors or warnings.' )
		await admin.shot( 'order-admin-reapplied' )
	} )

	await step( 'the storefront follows the admin change on the next render', async () => {
		await shop.go( shopUrl( 'busy' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( ( await shop.evaluate( domOrder() ) ).slice( 0, 3 ), applied )
	} )

	// Free with collection off: no managed assignment, no usage data read. The local editor on the
	// Filter forms page orders two categories that share the (default) synthetic form.
	await step( 'Free and collection off: the local editor orders two categories sharing a form', async () => {
		wpEval( '( new XFacets_Facet_Usage_Lifecycle() )->disable(); delete_option( XFacets\\Indexables\\XFacets_Index_Slot_Assignment::OPTION_NAME ); echo "free";' )
		assert.equal( wpEval( 'echo XFacets\\Indexables\\XFacets_Index_Slot_Assignment::current() || XFacets_Facet_Usage_Context::collection_open() ? "managed-or-collecting" : "free";' ), 'free' )
		// The one facet list of the editor: a category chosen in its selector shows that
		// category's own order.
		const app = '.xkit-app'
		const list = '.xkit-facet-list'
		const select = '#xfacets-order-category'
		const settled = `! document.querySelector( '${ select }' ).disabled && ! /Loading…/.test( document.querySelector( '.xkit-filterbar__hint' ).innerText )`
		await admin.go( ORIGIN + '/wp-admin/admin.php?page=xfacets-filter-forms' )
		await admin.waitFor( `document.querySelector( '${ list }' ) && document.querySelector( '${ select }' ) && ${ settled }`, 'the facet list and its category selector' )
		assert.equal( await admin.evaluate( `document.querySelector( '${ list }' ).dataset.order` ), 'shared', 'The editor does not open on the shared order.' )
		const reads = wpEval( 'echo substr_count( (string) file_get_contents( XFT_INT_STATE_DIR . "/http.jsonl" ), "facet-usage" );' )
		const choose = async ( name ) => {
			const option = `[ ...document.querySelector( '${ select }' ).options ].find( ( o ) => o.text.startsWith( ${ JSON.stringify( name ) } ) )`
			await admin.waitFor( `${ settled } && !! ${ option }`, 'the category ' + name )
			await admin.evaluate( `( () => { const el = document.querySelector( '${ select }' ); el.value = ${ option }.value; el.dispatchEvent( new Event( 'change', { bubbles: true } ) ) } )()` )
			await admin.waitFor( `'category' === document.querySelector( '${ list }' ).dataset.order && ${ settled } && document.querySelector( '.xkit-filterbar__hint' ).innerText.startsWith( ${ JSON.stringify( name ) } ) && document.querySelectorAll( '${ list } article[data-shown="1"]' ).length > 0`, 'the order of ' + name )
		}
		const rows = () => admin.evaluate( `[ ...document.querySelectorAll( '${ list } article[data-shown="1"]' ) ].map( ( el ) => Number( el.dataset.facetId ) )` )
		const button = ( id, label ) => `[ ...document.querySelectorAll( '${ list } article[data-facet-id="${ id }"] button' ) ].find( ( b ) => ( b.getAttribute( 'aria-label' ) || '' ).startsWith( ${ JSON.stringify( label ) } ) )`

		await choose( 'Synthetic magnesium' )
		assert.deepEqual( await rows(), [ form.search, form.price, form.brand, form.form ], 'quiet starts configured' )
		// Keyboard: focus Brand's "Move up" and press Enter.
		await admin.evaluate( `${ button( form.brand, 'Move up' ) }.focus()` )
		await admin.key( 'Enter', 'Enter', 13 )
		await admin.waitFor( `/moved for this category/.test( document.querySelector( '${ app }' ).innerText ) && ${ settled }`, 'the move notice' )
		assert.deepEqual( await rows(), [ form.search, form.brand, form.price, form.form ] )
		await admin.evaluate( `${ button( form.price, 'Pin at this position' ) }.click()` )
		await admin.waitFor( `document.querySelector( '${ list } article[data-facet-id="${ form.price }"] .is-pinned' ) && ${ settled }`, 'the pin' )
		assert.equal( await admin.evaluate( `${ button( form.price, 'Move up' ) }.disabled` ), true, 'A pinned facet cannot be moved.' )
		await admin.shot( 'order-local-editor-free' )

		// The second category on the same form is edited independently: restore its applied order.
		await choose( 'Synthetic vitamins & supplements' )
		assert.deepEqual( await rows(), [ form.search, form.brand, form.price, form.form ], 'busy keeps its applied order' )
		await admin.evaluate( `document.querySelector( '[data-action="restore-category-order"]' ).click()` )
		await admin.waitFor( `/configured order is restored/.test( document.querySelector( '${ app }' ).innerText ) && ${ settled }`, 'the restore notice' )
		assert.deepEqual( await rows(), [ form.search, form.price, form.brand, form.form ] )
		// Categories with their own order are grouped first in the selector.
		await admin.waitFor( `[ ...document.querySelectorAll( '${ select } optgroup option' ) ].some( ( o ) => o.text.startsWith( 'Synthetic magnesium' ) )`, 'the categories with their own order' )
		assert.deepEqual( [ admin.exceptions, admin.warnings.filter( ( line ) => /vue|xfacets/i.test( line ) ) ], [ [], [] ], 'The editor raised errors or warnings.' )
		assert.equal( wpEval( 'echo substr_count( (string) file_get_contents( XFT_INT_STATE_DIR . "/http.jsonl" ), "facet-usage" );' ), reads, 'The local editor made a facet-usage request.' )
		assert.equal( reads, '0', 'Something sent facet usage to the gateway during the run.' )

		await shop.go( shopUrl( 'quiet' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( ( await shop.evaluate( domOrder() ) ).slice( 0, 3 ), [ form.search, form.brand, form.price ], 'quiet storefront' )
		assert.equal( await shop.evaluate( 'JSON.parse( document.querySelector( ".xfacets-form-app" ).dataset.state ).facet_order_source' ), 'manual' )
		await shop.go( shopUrl( 'busy' ) )
		await shop.waitFor( mounted, 'the facet app' )
		assert.deepEqual( ( await shop.evaluate( domOrder() ) ).slice( 0, 3 ), [ form.search, form.price, form.brand ], 'busy storefront after restore' )
	} )

	await step( 'no script errors', async () => {
		assert.deepEqual( [ ...shop.exceptions, ...phone.exceptions, ...admin.exceptions ], [] )
	} )
} finally {
	await chrome.close()
}

console.log( failures ? failures + ' failure(s)' : 'All order browser scenarios passed.' )
process.exitCode = failures ? 1 : 0

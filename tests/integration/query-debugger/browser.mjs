// XFT-81 Query Debugger in a real Chrome: enablement and access, the docked panel and its page
// layout, pointer access to the plugin's filters above the panel, the initial and refinement
// captures, the Playground draft across refinements, out-of-order refinements, Run/Reset,
// Check product, failures, keyboard use, widths from 1440 to 390 px and German labels.
//
//   tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/query-debugger/scenario.php
//   tests/integration/facet-usage/runtime.sh serve &
//   node tests/integration/query-debugger/browser.mjs [screenshot-dir]
//
// Uses the Chrome DevTools Protocol over Node's built-in WebSocket. All data is synthetic.
import assert from 'node:assert/strict'
import { execFileSync, spawn } from 'node:child_process'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = dirname( fileURLToPath( import.meta.url ) )
const RUNTIME = join( HERE, '..', 'facet-usage', 'runtime.sh' )
const ORIGIN = process.env.XFT_INT_WEB_ORIGIN || 'http://127.0.0.1:19243'
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const SHOTS = process.argv.slice( 2 ).find( ( arg ) => ! arg.startsWith( '--' ) ) || ''
// `--german` runs only the German checks, on a runtime installed with the de_DE site language.
const GERMAN = process.argv.includes( '--german' )
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )
const wpEval = ( code ) => execFileSync( RUNTIME, [ 'wp', 'eval', code ], { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim()
// Before each step that runs actions (runtime-only shortcuts): the per-minute action budget is
// reset, and the gateway entitlement and capability are negotiated afresh, as a storefront reload
// would, because the debugger itself never renegotiates and they last five minutes.
const resetRate = () => wpEval( 'delete_transient( "xfacets_debug_rate_" . get_current_blog_id() . "_" . get_user_by( "login", "xft141-admin" )->ID ); delete_transient( XFacets_Gateway_Client::ENTITLEMENT_TRANSIENT ); delete_transient( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT ); ( new XFacets_Gateway_Client() )->query_dsl_available();' )

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xft81-chrome-' ) )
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
		await sleep( 500 )
		rmSync( profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 } )
	}
	return { send, listen: ( listener ) => listeners.push( listener ), close }
}

async function openTab( chrome, { width = 1440, height = 900, mobile = false, anonymous = false } = {} ) {
	const params = { url: 'about:blank' }
	if ( anonymous ) params.browserContextId = ( await chrome.send( 'Target.createBrowserContext' ) ).browserContextId
	const { targetId } = await chrome.send( 'Target.createTarget', params )
	const { sessionId } = await chrome.send( 'Target.attachToTarget', { targetId, flatten: true } )
	const send = ( method, p ) => chrome.send( method, p, sessionId )
	const exceptions = []
	const documents = []
	const paused = []
	const actions = []
	chrome.listen( ( event ) => {
		if ( event.sessionId !== sessionId ) return
		if ( 'Runtime.exceptionThrown' === event.method ) {
			exceptions.push( event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text )
		} else if ( 'Network.responseReceived' === event.method && 'Document' === event.params.type ) {
			documents.push( event.params.response )
		} else if ( 'Network.requestWillBeSent' === event.method && /debug(%2F|\/)query/i.test( event.params.request.url ) ) {
			actions.push( event.params.request.url )
		} else if ( 'Fetch.requestPaused' === event.method ) {
			paused.push( event.params )
		}
	} )
	await send( 'Page.enable' )
	await send( 'Runtime.enable' )
	await send( 'Network.enable' )
	const resize = ( w, h, m = false ) => send( 'Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: m } )
	await resize( width, height, mobile )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true, userGesture: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	const waitFor = ( condition, label, timeout = 15000 ) => evaluate( `new Promise( ( resolve, reject ) => { const end = Date.now() + ${ timeout }; const tick = () => { let ok = false; try { ok = ( ${ condition } ) } catch ( e ) {} ok ? resolve( true ) : ( Date.now() > end ? reject( new Error( ${ JSON.stringify( 'Timed out waiting for ' + label + ': ' ) } + ( document.getElementById( 'xfacets-debug-panel' ) || document.body ).innerText.slice( -1500 ) ) ) : setTimeout( tick, 50 ) ) }; tick() } )` )
	const go = async ( url ) => {
		await send( 'Page.navigate', { url } )
		for ( let attempt = 0; ; attempt++ ) {
			await sleep( 300 )
			try {
				await waitFor( '"complete" === document.readyState', 'page load' )
				return
			} catch ( error ) {
				// A redirect replaces the document while it is inspected.
				if ( attempt > 5 || ! /navigated or closed|context was destroyed/i.test( error.message ) ) throw error
			}
		}
	}
	const key = async ( name, code, keyCode, modifiers = 0 ) => {
		await send( 'Input.dispatchKeyEvent', { type: 'keyDown', key: name, code, windowsVirtualKeyCode: keyCode, modifiers, ...( 'Enter' === name ? { text: '\r' } : {} ) } )
		await send( 'Input.dispatchKeyEvent', { type: 'keyUp', key: name, code, windowsVirtualKeyCode: keyCode, modifiers } )
	}
	const mouse = async ( x, y ) => {
		await send( 'Input.dispatchMouseEvent', { type: 'mouseMoved', x, y } )
		await send( 'Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 } )
		await send( 'Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 } )
	}
	const drag = async ( x, from, to ) => {
		await send( 'Input.dispatchMouseEvent', { type: 'mouseMoved', x, y: from } )
		await send( 'Input.dispatchMouseEvent', { type: 'mousePressed', x, y: from, button: 'left', clickCount: 1 } )
		for ( let i = 1; i <= 5; i++ ) {
			await send( 'Input.dispatchMouseEvent', { type: 'mouseMoved', x, y: from + ( to - from ) * i / 5, button: 'left', buttons: 1 } )
		}
		await send( 'Input.dispatchMouseEvent', { type: 'mouseReleased', x, y: to, button: 'left', clickCount: 1 } )
	}
	const shot = async ( name ) => {
		if ( ! SHOTS ) return
		const { data } = await send( 'Page.captureScreenshot', { format: 'png' } )
		writeFileSync( join( SHOTS, name + '.png' ), Buffer.from( data, 'base64' ) )
	}
	return { send, evaluate, waitFor, go, key, mouse, drag, shot, resize, exceptions, documents, paused, actions }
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

const fixture = JSON.parse( wpEval( 'echo wp_json_encode( get_option( "xft81_int_fixture" ) );' ) )
// An interrupted earlier run may have left the simulated gateway link cut.
wpEval( 'xft_int_update_boundary_state( array( "gateway_fault" => null ) );' )
const LISTING = ORIGIN + '/?page_id=' + fixture.page + '&f_xft81-color[]=blue&f_xft81-brand_excluded[]=acme&f_sort=price'
const DEBUG = LISTING + '&xfacets_debug=1'
const SHOP = ORIGIN + '/?post_type=product&xfacets_debug=1'

// Page expressions.
const PANEL = `document.getElementById( 'xfacets-debug-panel' )`
const panelText = `${ PANEL }.innerText`
const isOpen = `( !! ${ PANEL } && 'none' !== getComputedStyle( ${ PANEL } ).display )`
const captureName = `${ PANEL }.querySelector( '.xfacets-debug__capture-id' ).childNodes[0].textContent.trim()`
const mounted = 'window.xfacets_debugger && "function" === typeof window.xfacets_debugger.searchSettled'
const gridIds = `[ ...document.querySelectorAll( '.xfacets-search-results li.product, ul.products li.product' ) ].map( ( li ) => ( li.className.match( /post-(\\d+)/ ) || [] )[1] ).join( ',' )`
const editorValue = `document.getElementById( 'xfacets-debug-editor' ).value`
const compact = `( ( text ) => ( text.match( /"(?:[^"\\\\]|\\\\.)*"|[^\\s"]+/g ) || [] ).join( '' ) )`
const viewerText = `${ PANEL }.querySelector( '#xfacets-debug-panel-request pre.xfacets-debug__code' ).innerText`
const pageStyles = `JSON.stringify( { body: document.body.getAttribute( 'style' ), forms: [ ...document.querySelectorAll( '.xfacets-form-app, .xfacets-search-facets' ) ].map( ( el ) => { const out = []; for ( let n = el; n && n !== document.body; n = n.parentElement ) out.push( n.getAttribute( 'style' ) ); return out } ) } )`
const setField = ( selector, value ) => `( () => { const el = document.querySelector( '${ selector }' ); el.value = ${ JSON.stringify( value ) }; el.dispatchEvent( new Event( 'input', { bubbles: true } ) ); el.dispatchEvent( new Event( 'change', { bubbles: true } ) ); return true } )()`
const click = ( selector ) => `( () => { document.querySelector( '${ selector }' ).click(); return true } )()`
const clickText = ( selector, text ) => `( () => { const el = [ ...document.querySelectorAll( '${ selector }' ) ].find( ( e ) => e.innerText.trim() === ${ JSON.stringify( text ) } ); el.click(); return true } )()`
const filterInput = ( name ) => `[ ...document.querySelectorAll( '.xfacets-form-app input[type=checkbox]' ) ].find( ( i ) => /${ name }/i.test( i.value ) || /${ name }/i.test( i.closest( 'label, li' )?.innerText || '' ) )`

/**
 * Bring a storefront filter into view above the docked panel the way a user would (scroll the
 * page or its own scroll container), then check what the pointer would hit at its centre.
 */
const reachFilter = ( name ) => `( () => {
	const input = ${ filterInput( name ) }
	if ( ! input ) return { error: 'No filter matches ${ name }' }
	const label = input.closest( 'label' )
	const target = input.getBoundingClientRect().width > 2 ? input : ( label || input )
	const panel = ${ PANEL }
	const panelTop = panel && 'none' !== getComputedStyle( panel ).display && ! panel.classList.contains( 'xfacets-debug--modal' ) ? panel.getBoundingClientRect().top : innerHeight
	target.scrollIntoView( { block: 'nearest' } )
	let r = target.getBoundingClientRect()
	let pageScrolled = false
	if ( r.top < 0 || r.top + r.height / 2 > panelTop - 4 ) {
		pageScrolled = true
		window.scrollBy( 0, r.top + r.height / 2 - panelTop / 2 )
		r = target.getBoundingClientRect()
	}
	const x = Math.round( r.left + Math.min( r.width / 2, 10 ) )
	const y = Math.round( r.top + r.height / 2 )
	const hit = document.elementFromPoint( x, y )
	const reachable = !! hit && ! panel?.contains( hit ) && ( hit === input || ( !! label && label.contains( hit ) ) )
	return { x, y, panelTop: Math.round( panelTop ), pageScrolled, reachable, checked: input.checked, hit: hit ? hit.tagName.toLowerCase() + '.' + String( hit.className ) : null }
} )()`

/** Press a filter with a real pointer click above the panel and wait for the newer capture. */
async function pressFilter( tab, name ) {
	const before = await tab.evaluate( `${ isOpen } ? ${ captureName } : ''` )
	const spot = await tab.evaluate( reachFilter( name ) )
	assert.ok( spot.reachable, `The ${ name } filter is not reachable by the pointer: ` + JSON.stringify( spot ) )
	await tab.mouse( spot.x, spot.y )
	await tab.waitFor( `${ filterInput( name ) }.checked !== ${ spot.checked }`, `${ name } toggled by the pointer` )
	if ( before ) {
		await tab.waitFor( `${ captureName } !== ${ JSON.stringify( before ) } && /Refinement #\\d+/.test( ${ captureName } )`, `capture after pressing ${ name }` )
	}
	return spot
}

const chrome = await launchChrome()
try {
	await chrome.send( 'Browser.grantPermissions', { origin: ORIGIN, permissions: [ 'clipboardReadWrite', 'clipboardSanitizedWrite' ] } )
	const visitor = await openTab( chrome, { anonymous: true } )
	await step( 'an anonymous visitor gets no debugger, receipt or nonce even with the flag', async () => {
		await visitor.go( DEBUG )
		await visitor.waitFor( 'document.querySelectorAll( ".xfacets-search-results li.product" ).length > 0', 'listing' )
		assert.equal( await visitor.evaluate( '!! document.getElementById( "xfacets-query-debugger" )' ), false )
		assert.equal( await visitor.evaluate( 'typeof window.xfacets_debugger' ), 'undefined' )
		assert.equal( await visitor.evaluate( 'typeof xfacets_search_data.debugger' ), 'undefined' )
		assert.equal( await visitor.evaluate( 'document.documentElement.outerHTML.includes( "\\"proof\\"" )' ), false )
	} )

	const admin = await openTab( chrome )
	await admin.go( ORIGIN + '/wp-login.php' )
	await admin.evaluate( `( () => { document.getElementById( 'user_login' ).value = 'xft141-admin'; document.getElementById( 'user_pass' ).value = 'synthetic-admin-password'; document.getElementById( 'loginform' ).submit() } )()` )
	await sleep( 1500 )

	if ( GERMAN ) {
		await step( 'German site: German labels, a de capture and probes in the de partition', async () => {
			resetRate()
			await admin.go( DEBUG + '#xfacets-query-debugger' )
			await admin.waitFor( mounted, 'German mount' )
			await admin.waitFor( isOpen, 'German panel' )
			const text = await admin.evaluate( panelText )
			assert.match( text, /Erste Seite/ )
			assert.match( text, /Verwaltete Suche \(Gateway\)/ )
			assert.match( text, /Main · de/ )
			assert.match( text, /Anfrage/ )
			await admin.evaluate( click( '#xfacets-debug-tab-check' ) )
			await admin.evaluate( clickText( '#xfacets-debug-panel-check .xfacets-debug__segment', 'SKU' ) )
			await admin.evaluate( setField( '#xfacets-debug-identity', 'XFT81-RED-ACME' ) )
			await admin.evaluate( click( '#xfacets-debug-panel-check button[type=submit]' ) )
			await admin.waitFor( `${ panelText }.includes( 'Das Produkt ist indexiert, aber diese Abfrage schließt es aus.' )`, 'German conclusion' )
			const check = await admin.evaluate( panelText )
			assert.match( check, /Nicht erfüllte Bedingungen \(2\)/i )
			assert.match( check, /Jetzt gesendete neue Proben/i )
			await admin.shot( 'xft81-de-1440-check' )
		} )
	} else {
		await step( 'with the debugger off nothing is mounted and the page layout is untouched', async () => {
			await admin.go( LISTING )
			const href = await admin.evaluate( `document.querySelector( '#wp-admin-bar-xfacets-query-debugger > a' ).getAttribute( 'href' )` )
			assert.match( href, /xfacets_debug=1.*#xfacets-query-debugger$/ )
			assert.equal( await admin.evaluate( 'typeof window.xfacets_debugger' ), 'undefined' )
			assert.equal( await admin.evaluate( '!! document.getElementById( "xfacets-query-debugger" )' ), false )
			const styles = JSON.parse( await admin.evaluate( pageStyles ) )
			assert.equal( styles.body, null, 'The body has inline styles with the debugger off.' )
			assert.ok( styles.forms.flat().every( ( style ) => ! /max-height|overflow/.test( style || '' ) ), 'The filters were constrained with the debugger off.' )
		} )

		await step( '1440: enabling opens a private page with the docked panel on the initial capture', async () => {
			admin.documents.length = 0
			await admin.go( DEBUG + '#xfacets-query-debugger' )
			await admin.waitFor( mounted, 'debugger mount' )
			assert.equal( await admin.evaluate( 'location.hash' ), '', 'The opening fragment stayed in the URL.' )
			const cache = admin.documents.at( -1 )?.headers?.[ 'Cache-Control' ] ?? admin.documents.at( -1 )?.headers?.[ 'cache-control' ] ?? ''
			assert.match( cache, /no-store/, 'The enabled page was cacheable: ' + cache )
			await admin.waitFor( isOpen, 'panel opened from the toolbar link hash' )
			await admin.waitFor( `document.activeElement?.id === 'xfacets-debug-tab-request'`, 'focus on the Request tab' )
			const panel = await admin.evaluate( `( () => { const p = ${ PANEL }; const r = p.getBoundingClientRect(); return { role: p.getAttribute( 'role' ), modal: p.getAttribute( 'aria-modal' ), top: r.top, bottom: r.bottom, height: r.height, padding: document.body.style.paddingBottom, font: getComputedStyle( p ).fontFamily === getComputedStyle( document.body ).fontFamily, mono: getComputedStyle( p.querySelector( 'pre.xfacets-debug__code' ) ).fontFamily } } )()` )
			assert.equal( panel.role, 'region' )
			assert.equal( panel.modal, null )
			assert.equal( Math.round( panel.bottom ), 900 )
			assert.equal( panel.padding, Math.round( panel.height ) + 'px', 'The page did not get room for the panel.' )
			assert.ok( panel.font, 'The panel does not use the theme font.' )
			assert.match( panel.mono, /monospace/ )
			const text = await admin.evaluate( panelText )
			assert.match( text, /Initial page/ )
			assert.match( text, /Gateway/ )
			assert.match( text, /Main · en/ )
			assert.match( text, /Customized by xfacets_search_query_dsl\s*No/ )
			assert.match( text, /Exact body sent to the gateway\. xfacets_search_query_dsl did not change it\./ )
			assert.match( await admin.evaluate( viewerText ), /"post_filter": \{/ )
			assert.match( await admin.evaluate( `${ PANEL }.querySelector( '.xfacets-debug__meta--req code' ).title` ), /^[A-Za-z0-9][A-Za-z0-9._-]{7,63}$/ )
			await admin.shot( 'xft81-1440-request' )
		} )

		await step( 'Copy gives the exact sent text and Copy request ID the full ID', async () => {
			await admin.evaluate( clickText( '#xfacets-debug-panel-request button', 'Copy' ) )
			await admin.waitFor( `${ panelText }.includes( 'Copied' )`, 'copied state' )
			const copied = await admin.evaluate( 'navigator.clipboard.readText()' )
			assert.equal( copied, await admin.evaluate( 'window.xfacets_debugger.receipt.capture.final' ), 'Copy did not give the exact sent body.' )
			await admin.evaluate( click( '.xfacets-debug__meta--req button' ) )
			await sleep( 200 )
			assert.equal( await admin.evaluate( 'navigator.clipboard.readText()' ), await admin.evaluate( 'window.xfacets_debugger.receipt.capture.execution.request_id' ) )
		} )

		await step( 'keyboard: tabs move with arrows, Home and End; the separator resizes the panel', async () => {
			await admin.evaluate( `document.getElementById( 'xfacets-debug-tab-request' ).focus()` )
			await admin.key( 'ArrowRight', 'ArrowRight', 39 )
			assert.equal( await admin.evaluate( `document.activeElement.id + ':' + document.activeElement.getAttribute( 'aria-selected' )` ), 'xfacets-debug-tab-playground:true' )
			await admin.key( 'End', 'End', 35 )
			assert.equal( await admin.evaluate( `document.activeElement.id` ), 'xfacets-debug-tab-check' )
			assert.equal( await admin.evaluate( `getComputedStyle( document.getElementById( 'xfacets-debug-panel-check' ) ).display !== 'none'` ), true )
			await admin.key( 'Home', 'Home', 36 )
			await admin.key( 'ArrowLeft', 'ArrowLeft', 37 )
			assert.equal( await admin.evaluate( `document.activeElement.id` ), 'xfacets-debug-tab-check', 'ArrowLeft did not wrap.' )
			await admin.key( 'ArrowRight', 'ArrowRight', 39 )

			const before = await admin.evaluate( `${ PANEL }.offsetHeight` )
			await admin.evaluate( `document.querySelector( '.xfacets-debug__resize' ).focus()` )
			await admin.key( 'ArrowUp', 'ArrowUp', 38 )
			await admin.key( 'ArrowUp', 'ArrowUp', 38 )
			await sleep( 100 )
			const after = await admin.evaluate( `( { h: ${ PANEL }.offsetHeight, now: document.querySelector( '.xfacets-debug__resize' ).getAttribute( 'aria-valuenow' ), pad: document.body.style.paddingBottom } )` )
			assert.ok( after.h > before, `The separator did not grow the panel: ${ before } → ${ after.h }` )
			assert.equal( after.pad, after.h + 'px', 'The page padding did not follow the new height.' )
			await admin.key( 'Home', 'Home', 36 )
			await sleep( 100 )
			assert.ok( await admin.evaluate( `${ PANEL }.offsetHeight` ) < after.h, 'Home did not shrink the panel.' )
		} )

		await step( 'pointer resize, expand, minimise and restore keep the page padding equal to the panel', async () => {
			const top = await admin.evaluate( `Math.round( ${ PANEL }.getBoundingClientRect().top )` )
			await admin.drag( 700, top, top - 120 )
			await sleep( 150 )
			const dragged = await admin.evaluate( `( { h: ${ PANEL }.offsetHeight, pad: document.body.style.paddingBottom } )` )
			assert.ok( Math.abs( ( 900 - dragged.h ) - ( top - 120 ) ) <= 6, 'The pointer drag did not set the height: ' + JSON.stringify( dragged ) )
			assert.equal( dragged.pad, dragged.h + 'px' )
			await admin.evaluate( `[ ...document.querySelectorAll( '.xfacets-debug__tool' ) ].find( ( b ) => b.getAttribute( 'aria-label' ) === 'Expand panel' ).click()` )
			await sleep( 150 )
			assert.ok( await admin.evaluate( `${ PANEL }.offsetHeight` ) >= 0.9 * 900, 'Expand did not enlarge the panel.' )
			await admin.evaluate( `[ ...document.querySelectorAll( '.xfacets-debug__tool' ) ].find( ( b ) => b.getAttribute( 'aria-label' ) === 'Minimize panel' ).click()` )
			await sleep( 150 )
			const minimized = await admin.evaluate( `( { h: ${ PANEL }.offsetHeight, pad: document.body.style.paddingBottom, body: getComputedStyle( document.getElementById( 'xfacets-debug-body' ) ).display } )` )
			assert.ok( minimized.h < 140 && 'none' === minimized.body, 'Minimise left the body visible: ' + JSON.stringify( minimized ) )
			assert.equal( minimized.pad, minimized.h + 'px' )
			await admin.evaluate( `[ ...document.querySelectorAll( '.xfacets-debug__tool' ) ].find( ( b ) => b.getAttribute( 'aria-label' ) === 'Restore panel' ).click()` )
			await sleep( 150 )
			assert.ok( await admin.evaluate( `${ PANEL }.offsetHeight` ) > 300 )
		} )

		let experimentGrid = ''
		await step( 'Run executes the edited body once (no double send) and leaves the storefront listing unchanged', async () => {
			resetRate()
			experimentGrid = await admin.evaluate( gridIds )
			await admin.evaluate( clickText( '#xfacets-debug-panel-request button', 'Edit in Playground' ) )
			await admin.waitFor( `document.activeElement?.id === 'xfacets-debug-editor'`, 'editor focus' )
			await admin.evaluate( setField( '#xfacets-debug-editor', '{\n  "query": {"match_all": {}},\n  "post_filter": {"term": {"post_tax.pa_xft81-brand.slug": "acme"}},\n  "_source": ["post_id", "post_title"],\n  "size": 5\n}' ) )
			await admin.waitFor( `${ panelText }.includes( 'Edited, not run yet' )`, 'edited state' )
			admin.actions.length = 0
			await admin.evaluate( `document.getElementById( 'xfacets-debug-editor' ).focus()` )
			await admin.key( 'Enter', 'Enter', 13, 2 )
			await admin.key( 'Enter', 'Enter', 13, 2 )
			await admin.evaluate( `[ ...document.querySelectorAll( '.xfacets-debug__actions button' ) ][0].click()` )
			await admin.waitFor( `${ panelText }.includes( 'Executed once by the managed gateway' )`, 'experiment result' )
			await sleep( 300 )
			assert.equal( admin.actions.length, 1, 'Run was sent more than once: ' + admin.actions.length )
			const text = await admin.evaluate( panelText )
			assert.match( text, /Not the storefront listing/ )
			assert.match( text, /Based on capture\s*Initial page/ )
			assert.match( text, /Same as the last run/ )
			const table = await admin.evaluate( `( () => { const t = ${ PANEL }.querySelector( '.xfacets-debug__table' ); return t ? { head: [ ...t.querySelectorAll( 'th' ) ].map( ( th ) => th.innerText ), rows: t.querySelectorAll( 'tbody tr' ).length } : null } )()` )
			assert.ok( table && table.rows > 0 && table.head.includes( 'post_id' ), 'The hits table is missing: ' + JSON.stringify( table ) )
			assert.equal( await admin.evaluate( 'document.querySelector( "#xfacets-debug-editor" ).value.includes( "\\"size\\": 5" )' ), true, 'The editor text changed.' )
			assert.equal( await admin.evaluate( gridIds ), experimentGrid, 'Run changed the storefront listing.' )
			await admin.shot( 'xft81-1440-playground-run' )
		} )

		await step( 'Run from the keyboard keeps focus on the Run button while busy and after', async () => {
			resetRate()
			await admin.evaluate( `[ ...document.querySelectorAll( '.xfacets-debug__actions button' ) ][0].focus()` )
			await admin.key( 'Enter', 'Enter', 13 )
			await admin.waitFor( `${ panelText }.includes( 'Executed once by the managed gateway' ) && ! ${ panelText }.includes( 'Waiting for the gateway' )`, 'second run' )
			assert.equal( await admin.evaluate( `document.activeElement === [ ...document.querySelectorAll( '.xfacets-debug__actions button' ) ][0]` ), true, 'Focus left the Run button.' )
			assert.equal( await admin.evaluate( gridIds ), experimentGrid )
		} )

		await step( 'Check product: experiment context, then the capture with failing conditions first and passing ones collapsed', async () => {
			resetRate()
			await admin.evaluate( click( '#xfacets-debug-tab-check' ) )
			await admin.evaluate( clickText( '#xfacets-debug-panel-check .xfacets-debug__segment', 'SKU' ) )
			await admin.evaluate( setField( '#xfacets-debug-identity', 'XFT81-RED-ACME' ) )
			await admin.evaluate( `document.querySelector( 'input[name=xfacets-debug-against][value=experiment]' ).click()` )
			await admin.evaluate( `document.getElementById( 'xfacets-debug-identity' ).focus()` )
			await admin.key( 'Enter', 'Enter', 13 )
			await admin.waitFor( `${ panelText }.includes( 'against Last executed experiment' )`, 'experiment verdict' )
			assert.match( await admin.evaluate( panelText ), /matches this query and is on the requested page/ )
			assert.equal( await admin.evaluate( `document.activeElement?.id` ), 'xfacets-debug-identity', 'Focus left the identity field.' )

			await admin.evaluate( click( '#xfacets-debug-tab-playground' ) )
			await admin.evaluate( clickText( '.xfacets-debug__actions button', 'Reset to captured body' ) )
			await admin.waitFor( `${ panelText }.includes( 'No experiment yet' )`, 'reset' )
			assert.equal( await admin.evaluate( `${ compact }( ${ editorValue } ) === ${ compact }( window.xfacets_debugger.receipt.capture.final )` ), true, 'Reset did not restore the captured body.' )
			assert.equal( await admin.evaluate( gridIds ), experimentGrid, 'Reset changed the storefront listing.' )
			await admin.evaluate( click( '#xfacets-debug-tab-check' ) )
			assert.equal( await admin.evaluate( `document.querySelector( 'input[name=xfacets-debug-against][value=experiment]' ).disabled` ), true, 'The reset experiment can still be checked.' )
			await admin.evaluate( click( '#xfacets-debug-panel-check button[type=submit]' ) )
			await admin.waitFor( `${ panelText }.includes( 'against Captured storefront request' ) && ${ panelText }.includes( 'excludes it' )`, 'capture verdict' )
			const text = await admin.evaluate( panelText )
			assert.match( text, /The product is indexed, but this query excludes it\./ )
			assert.match( text, /Failing conditions \(2\)/i )
			assert.match( text, /fails\s*Colour/ )
			assert.match( text, /fails\s*Brand/ )
			assert.match( text, /Original request/i )
			assert.match( text, /Fresh probes sent now/i )
			const order = await admin.evaluate( `( () => { const p = document.getElementById( 'xfacets-debug-panel-check' ); const html = p.innerHTML; const passing = p.querySelector( 'details.xfacets-debug__details' ); return { verdictFirst: html.indexOf( 'xfacets-debug__verdict' ) < html.indexOf( 'Failing conditions' ), failingBeforePassing: html.indexOf( 'Failing conditions' ) < html.indexOf( 'Passing conditions' ), passingClosed: !! passing && ! passing.open } } )()` )
			assert.deepEqual( order, { verdictFirst: true, failingBeforePassing: true, passingClosed: true } )
			await admin.shot( 'xft81-1440-check-excluded' )
		} )

		const ids = fixture.ids
		await step( 'Check product: an ambiguous SKU offers Check #ID for each candidate', async () => {
			resetRate()
			wpEval( `update_post_meta( ${ ids[ 'XFT81-DRAFT' ] }, '_sku', 'XFT81-DUP' ); update_post_meta( ${ ids[ 'XFT81-VAR-OFF' ] }, '_sku', 'XFT81-DUP' );` )
			try {
				await admin.evaluate( clickText( '#xfacets-debug-panel-check .xfacets-debug__segment', 'SKU' ) )
				await admin.evaluate( setField( '#xfacets-debug-identity', 'XFT81-DUP' ) )
				await admin.evaluate( click( '#xfacets-debug-panel-check button[type=submit]' ) )
				await admin.waitFor( `${ panelText }.includes( 'Several products have this SKU' )`, 'ambiguous verdict' )
				const buttons = await admin.evaluate( `[ ...document.querySelectorAll( '#xfacets-debug-panel-check .xfacets-debug__condition--candidate button' ) ].map( ( b ) => b.innerText.trim() )` )
				assert.deepEqual( buttons.sort(), [ `Check #${ ids[ 'XFT81-DRAFT' ] }`, `Check #${ ids[ 'XFT81-VAR-OFF' ] }` ].sort() )
				assert.equal( await admin.evaluate( `!! document.querySelector( '#xfacets-debug-panel-check .xfacets-debug__verdict--pass' )` ), false )
				await admin.shot( 'xft81-1440-check-ambiguous' )
				await admin.evaluate( clickText( '#xfacets-debug-panel-check .xfacets-debug__condition--candidate button', `Check #${ ids[ 'XFT81-DRAFT' ] }` ) )
				await admin.waitFor( `${ panelText }.includes( '#${ ids[ 'XFT81-DRAFT' ] }' ) && ${ panelText }.includes( 'not in the index' )`, 'candidate checked by ID' )
				assert.equal( await admin.evaluate( `document.getElementById( 'xfacets-debug-identity' ).value` ), String( ids[ 'XFT81-DRAFT' ] ) )
			} finally {
				wpEval( `update_post_meta( ${ ids[ 'XFT81-DRAFT' ] }, '_sku', 'XFT81-DRAFT' ); update_post_meta( ${ ids[ 'XFT81-VAR-OFF' ] }, '_sku', 'XFT81-VAR-OFF' );` )
			}
		} )

		await step( 'Check product: a variation is explained through its parent', async () => {
			resetRate()
			await admin.evaluate( clickText( '#xfacets-debug-panel-check .xfacets-debug__segment', 'SKU' ) )
			await admin.evaluate( setField( '#xfacets-debug-identity', 'XFT81-VAR-RED' ) )
			await admin.evaluate( click( '#xfacets-debug-panel-check button[type=submit]' ) )
			await admin.waitFor( `${ panelText }.includes( '#${ ids[ 'XFT81-VAR-RED' ] } → #${ ids[ 'XFT81-VAR' ] }' )`, 'variation verdict' )
			const text = await admin.evaluate( panelText )
			assert.match( text, /Storefront lists the parent product/ )
			assert.match( text, /Variation in the index\s*Yes/ )
			await admin.shot( 'xft81-1440-check-variation' )
		} )

		await step( 'Check product: a returned but unrendered product is a WordPress exclusion', async () => {
			resetRate()
			await admin.evaluate( setField( '#xfacets-debug-identity', 'XFT81-STALE' ) )
			await admin.evaluate( click( '#xfacets-debug-panel-check button[type=submit]' ) )
			await admin.waitFor( `${ panelText }.includes( 'did not render it' )`, 'rendering verdict' )
			assert.match( await admin.evaluate( panelText ), /Skipped by the product template/ )
		} )

		await step( 'Check product: probes that cannot reach the gateway give a partial, never a green verdict', async () => {
			resetRate()
			wpEval( 'xft_int_update_boundary_state( array( "gateway_fault" => "transport" ) );' )
			try {
				await admin.evaluate( setField( '#xfacets-debug-identity', 'XFT81-B01' ) )
				await admin.evaluate( click( '#xfacets-debug-panel-check button[type=submit]' ) )
				await admin.waitFor( `${ panelText }.includes( 'Partial: some evidence is unknown' ) && ${ panelText }.includes( 'XFT-81 blue shirt 1' )`, 'partial verdict' )
				const text = await admin.evaluate( panelText )
				assert.match( text, /Why the result is partial/i )
				assert.match( text, /In the index\s*unknown/ )
				assert.match( text, /The managed gateway could not be reached\. Technical code: xfacets_gateway_transport_failed/, 'The probe error behind the partial result is not shown.' )
				assert.equal( await admin.evaluate( `!! document.querySelector( '#xfacets-debug-panel-check .xfacets-debug__verdict--pass' )` ), false, 'A partial result was shown green.' )
				await admin.shot( 'xft81-1440-check-partial' )
			} finally {
				wpEval( 'xft_int_update_boundary_state( array( "gateway_fault" => null ) );' )
			}
		} )

		await step( 'an aria-disabled Reset is guarded on click and keeps the product check', async () => {
			await admin.evaluate( click( '#xfacets-debug-tab-playground' ) )
			const reset = `[ ...document.querySelectorAll( '.xfacets-debug__actions button' ) ].find( ( b ) => b.innerText.trim() === 'Reset to captured body' )`
			assert.equal( await admin.evaluate( `${ reset }.getAttribute( 'aria-disabled' )` ), 'true' )
			await admin.evaluate( `${ reset }.click()` )
			await admin.evaluate( click( '#xfacets-debug-tab-check' ) )
			assert.match( await admin.evaluate( panelText ), /Partial: some evidence is unknown/, 'A disabled Reset cleared the product check.' )
		} )

		await step( 'Escape closes the panel, focus returns to the launcher and the page layout is restored exactly', async () => {
			await admin.evaluate( `document.getElementById( 'xfacets-debug-tab-check' ).focus()` )
			await admin.key( 'Escape', 'Escape', 27 )
			await admin.waitFor( `! ${ isOpen }`, 'panel closed' )
			assert.equal( await admin.evaluate( `document.activeElement?.classList.contains( 'xfacets-debug-launcher' )` ), true, 'Focus did not return to the launcher.' )
			assert.equal( await admin.evaluate( `document.body.getAttribute( 'style' )` ), null, 'Closing left inline styles on the body.' )
			await admin.key( 'Enter', 'Enter', 13 )
			await admin.waitFor( isOpen, 'panel reopened from the launcher' )
		} )

		await step( 'Generated → Edit in Playground loads the generated body; Copy is exact; replacing a draft asks first', async () => {
			resetRate()
			wpEval( 'update_option( "xft81_dsl_hook", "custom" );' )
			try {
				// A distinct URL: the current one only differs by the fragment, which would not reload.
				await admin.go( DEBUG + '&xft81_reload=custom#xfacets-query-debugger' )
				await admin.waitFor( `${ mounted } && ${ isOpen }`, 'panel with the customized capture' )
				const capture = await admin.evaluate( 'window.xfacets_debugger.receipt.capture' )
				assert.equal( capture.customized, true, 'The runtime hook did not customize the body.' )
				// The hook's clause is a price range; the generated body only sorts by price.
				assert.ok( capture.final.includes( '"range":{"price.current":{"lte":20}}' ) && ! capture.generated.includes( '"range":{"price.current"' ), 'The fixture bodies are not distinct.' )
				await admin.evaluate( clickText( '#xfacets-debug-panel-request .xfacets-debug__segment', 'Generated · before hook' ) )
				assert.equal( await admin.evaluate( `${ viewerText }.includes( '"lte": 20' )` ), false )
				await admin.evaluate( clickText( '#xfacets-debug-panel-request button', 'Copy' ) )
				await admin.waitFor( `${ panelText }.includes( 'Copied' )`, 'copied' )
				assert.equal( await admin.evaluate( 'navigator.clipboard.readText()' ), capture.generated, 'Copy did not give the exact generated body.' )

				await admin.evaluate( clickText( '#xfacets-debug-panel-request button', 'Edit in Playground' ) )
				await admin.waitFor( `document.activeElement?.id === 'xfacets-debug-editor'`, 'editor focus' )
				assert.equal( await admin.evaluate( `${ editorValue }.includes( '"lte": 20' )` ), false, 'The final body was loaded instead of the generated one.' )
				assert.equal( await admin.evaluate( `${ compact }( ${ editorValue } ) === ${ compact }( window.xfacets_debugger.receipt.capture.generated )` ), true )
				assert.match( await admin.evaluate( panelText ), /Started from Generated · before hook/ )

				const draft = '{\n  "query": {"match_all": {}},\n  "size": 2\n}'
				await admin.evaluate( setField( '#xfacets-debug-editor', draft ) )
				await admin.evaluate( click( '#xfacets-debug-tab-request' ) )
				await admin.evaluate( clickText( '#xfacets-debug-panel-request .xfacets-debug__segment', 'Final body · sent' ) )
				await admin.evaluate( clickText( '#xfacets-debug-panel-request button', 'Edit in Playground' ) )
				await admin.waitFor( `${ panelText }.includes( 'Replace your draft with the final body of Initial page?' )`, 'replace question' )
				assert.equal( await admin.evaluate( editorValue ), draft, 'The draft was replaced without asking.' )
				assert.equal( await admin.evaluate( `document.activeElement?.innerText.trim()` ), 'Replace draft' )
				admin.actions.length = 0
				await admin.evaluate( `document.getElementById( 'xfacets-debug-editor' ).focus()` )
				await admin.key( 'Enter', 'Enter', 13, 2 )
				await sleep( 500 )
				assert.equal( admin.actions.length, 0, 'Run sent a body while the replace question was open.' )
				await admin.evaluate( clickText( '.xfacets-debug__context button', 'Keep draft' ) )
				assert.equal( await admin.evaluate( editorValue ), draft, 'Keep draft lost the draft.' )
				await admin.shot( 'xft81-1440-replace-question' )

				await admin.evaluate( click( '#xfacets-debug-tab-request' ) )
				await admin.evaluate( clickText( '#xfacets-debug-panel-request button', 'Edit in Playground' ) )
				await admin.waitFor( `${ panelText }.includes( 'Replace your draft with the final body' )`, 'replace question again' )
				await admin.evaluate( clickText( '.xfacets-debug__context button', 'Replace draft' ) )
				await admin.waitFor( `${ editorValue }.includes( '"lte": 20' )`, 'final body loaded' )
				assert.equal( await admin.evaluate( `${ compact }( ${ editorValue } ) === ${ compact }( window.xfacets_debugger.receipt.capture.final )` ), true )
				assert.match( await admin.evaluate( panelText ), /Started from Final body · sent/ )
				assert.equal( await admin.evaluate( `!! document.querySelector( '.xfacets-debug__context' )` ), false )
			} finally {
				wpEval( 'update_option( "xft81_dsl_hook", "none" );' )
			}
			await admin.go( DEBUG + '&xft81_reload=none#xfacets-query-debugger' )
			await admin.waitFor( `${ mounted } && ${ isOpen }`, 'panel on the ordinary capture' )
			assert.equal( await admin.evaluate( 'window.xfacets_debugger.receipt.capture.customized' ), false )
		} )

		const short = await openTab( chrome, { width: 1266, height: 714 } )
		await step( '1266×714: filters are pressed with the pointer above the dock; the draft keeps its origin across refinements', async () => {
			resetRate()
			await short.go( DEBUG + '#xfacets-query-debugger' )
			await short.waitFor( mounted, 'short mount' )
			await short.waitFor( isOpen, 'short panel' )
			const draft = '{\n  "query": {"match_all": {}},\n  "_source": ["post_id"],\n  "size": 3\n}'
			await short.evaluate( click( '#xfacets-debug-tab-playground' ) )
			await short.evaluate( setField( '#xfacets-debug-editor', draft ) )
			await pressFilter( short, 'red' )
			const name1 = await short.evaluate( captureName )
			let context = await short.evaluate( `document.querySelector( '.xfacets-debug__context' )?.innerText || ''` )
			assert.match( context, new RegExp( `based on Initial page.*Run uses ${ name1.replace( '#', '\\#' ) }`, 's' ) )
			assert.equal( await short.evaluate( editorValue ), draft, 'The draft text was replaced by the new capture.' )
			await pressFilter( short, 'red' )
			const name2 = await short.evaluate( captureName )
			assert.notEqual( name2, name1 )
			context = await short.evaluate( `document.querySelector( '.xfacets-debug__context' )?.innerText || ''` )
			assert.match( context, new RegExp( `based on Initial page.*Run uses ${ name2.replace( '#', '\\#' ) }`, 's' ), 'The draft origin was relabelled: ' + context )
			assert.equal( await short.evaluate( editorValue ), draft )
			await short.shot( 'xft81-1266x714-draft-after-refinements' )

			const grid = await short.evaluate( gridIds )
			await short.evaluate( `document.getElementById( 'xfacets-debug-editor' ).focus()` )
			await short.key( 'Enter', 'Enter', 13, 2 )
			await short.waitFor( `${ panelText }.includes( 'Executed once by the managed gateway' )`, 'run on the newest capture' )
			assert.match( await short.evaluate( panelText ), new RegExp( `Based on capture\\s*${ name2.replace( '#', '\\#' ) }` ) )
			assert.equal( await short.evaluate( gridIds ), grid, 'Run changed the storefront listing.' )

			await short.evaluate( clickText( '.xfacets-debug__context button', 'Load current capture' ) )
			await short.waitFor( `! document.querySelector( '.xfacets-debug__context' ) && ${ panelText }.includes( 'No experiment yet' )`, 'load current capture' )
			await short.evaluate( click( '#xfacets-debug-tab-request' ) )
			assert.equal( await short.evaluate( `${ compact }( ${ editorValue } ) === ${ compact }( ${ viewerText } )` ), true, 'Load current capture did not load the displayed capture.' )
		} )

		await step( '1266×714: the last products scroll clear of the dock', async () => {
			const box = await short.evaluate( `( () => { window.scrollTo( 0, document.documentElement.scrollHeight ); const items = [ ...document.querySelectorAll( '.xfacets-search-results li.product' ) ]; const last = items.at( -1 ).getBoundingClientRect(); return { bottom: Math.round( last.bottom ), top: Math.round( ${ PANEL }.getBoundingClientRect().top ) } } )()` )
			assert.ok( box.bottom <= box.top, 'The last product stays under the dock: ' + JSON.stringify( box ) )
			await short.shot( 'xft81-1266x714-page-end' )
		} )

		await step( '1266×714 with a sticky filter column: limited above the dock, pressed by pointer, restored on close', async () => {
			await short.evaluate( `( () => { const s = document.createElement( 'style' ); s.id = 'xft81-sticky-theme'; s.textContent = '.xfacets-form-app { position: sticky; top: 40px; z-index: 5; background: #fff }'; document.head.append( s ); window.scrollTo( 0, 400 ); window.dispatchEvent( new Event( 'scroll' ) ); return true } )()` )
			await sleep( 300 )
			const limited = await short.evaluate( `( () => { const f = document.querySelector( '.xfacets-form-app' ); const r = f.getBoundingClientRect(); return { maxHeight: f.style.maxHeight, overflow: f.style.overflowY, bottom: Math.round( r.bottom ), top: Math.round( ${ PANEL }.getBoundingClientRect().top ) } } )()` )
			assert.ok( '' !== limited.maxHeight && 'auto' === limited.overflow, 'The sticky filters were not limited: ' + JSON.stringify( limited ) )
			assert.ok( limited.bottom <= limited.top, 'The sticky filters reach under the dock: ' + JSON.stringify( limited ) )
			await pressFilter( short, 'red' )
			await short.shot( 'xft81-1266x714-sticky-filters' )
			await short.evaluate( `[ ...document.querySelectorAll( '.xfacets-debug__tool' ) ].find( ( b ) => b.getAttribute( 'aria-label' ) === 'Close Query Debugger' ).click()` )
			await short.waitFor( `! ${ isOpen }`, 'closed' )
			assert.equal( await short.evaluate( `document.querySelector( '.xfacets-form-app' ).getAttribute( 'style' )` ), null, 'Closing left inline styles on the filters.' )
			assert.equal( await short.evaluate( `document.body.getAttribute( 'style' )` ), null )
			await short.evaluate( `document.getElementById( 'xft81-sticky-theme' ).remove()` )
		} )

		await step( 'an out-of-order refinement cannot replace the capture of the displayed selection', async () => {
			await admin.send( 'Fetch.enable', { patterns: [ { urlPattern: '*search/products*', requestStage: 'Request' } ] } )
			admin.paused.length = 0
			await admin.evaluate( `( () => { ${ filterInput( 'red' ) }.click(); return true } )()` )
			for ( let i = 0; i < 100 && admin.paused.length < 1; i++ ) await sleep( 50 )
			await admin.evaluate( `( () => { ${ filterInput( 'blue' ) }.click(); return true } )()` )
			for ( let i = 0; i < 100 && admin.paused.length < 2; i++ ) await sleep( 50 )
			assert.equal( admin.paused.length, 2, 'Two refinements were not in flight.' )
			assert.match( await admin.evaluate( panelText ), /Searching · #\d+/ )
			await admin.send( 'Fetch.continueRequest', { requestId: admin.paused[1].requestId } )
			await admin.waitFor( `/Refinement #\\d+/.test( ${ captureName } ) && ! ${ panelText }.includes( 'Searching' )`, 'newest capture' )
			const newest = await admin.evaluate( captureName )
			await admin.send( 'Fetch.continueRequest', { requestId: admin.paused[0].requestId } )
			await sleep( 1500 )
			await admin.send( 'Fetch.disable' )
			assert.equal( await admin.evaluate( captureName ), newest, 'The older response replaced the newest capture.' )
			await admin.shot( 'xft81-1440-refinement' )
		} )

		await step( 'a fallback refinement is labelled, and a later check says the probes are fresh managed searches', async () => {
			resetRate()
			wpEval( 'xft_int_update_boundary_state( array( "gateway_fault" => "transport" ) );' )
			try {
				const before = await admin.evaluate( captureName )
				await admin.evaluate( `( () => { ${ filterInput( 'zeta' ) }.click(); return true } )()` )
				await admin.waitFor( `${ captureName } !== ${ JSON.stringify( before ) } && ! ${ panelText }.includes( 'Searching' )`, 'fallback capture' )
				await admin.evaluate( click( '#xfacets-debug-tab-request' ) )
				const text = await admin.evaluate( panelText )
				assert.match( text, /WordPress fallback after the managed search failed/ )
				assert.match( text, /The managed gateway could not be reached\./ )
				assert.match( text, /The connection to the gateway failed; the gateway may not have received this body\./ )
				await admin.shot( 'xft81-1440-fallback' )
			} finally {
				wpEval( 'xft_int_update_boundary_state( array( "gateway_fault" => null ) );' )
			}
			await admin.evaluate( click( '#xfacets-debug-tab-check' ) )
			await admin.evaluate( clickText( '#xfacets-debug-panel-check .xfacets-debug__segment', 'SKU' ) )
			await admin.evaluate( setField( '#xfacets-debug-identity', 'XFT81-B02' ) )
			await admin.evaluate( click( '#xfacets-debug-panel-check button[type=submit]' ) )
			await admin.waitFor( `${ panelText }.includes( 'Fresh managed probe: the listing was served by WordPress' )`, 'fresh-probe badge' )
			assert.match( await admin.evaluate( panelText ), /WordPress served the original listing; the probes ask the managed index, which may differ\./ )
			await admin.shot( 'xft81-1440-check-fallback' )
		} )

		await step( 'the Shop archive captures its listing; its filters are pressed above the dock', async () => {
			await admin.go( SHOP + '#xfacets-query-debugger' )
			await admin.waitFor( 'window.xfacets_debugger && window.xfacets_debugger.receipt', 'shop capture' )
			const capture = await admin.evaluate( 'window.xfacets_debugger.receipt.capture' )
			assert.equal( capture.surface, 'page' )
			assert.equal( capture.execution.path, 'gateway' )
			assert.equal( capture.render.observed, true, 'The Shop loop was not observed.' )
			await admin.waitFor( isOpen, 'shop panel' )
			assert.match( await admin.evaluate( panelText ), /Initial page/ )
			if ( await admin.evaluate( `!! ( ${ filterInput( 'red' ) } )` ) ) {
				await pressFilter( admin, 'red' )
				console.log( '  Shop: filters present and pressed above the dock' )
			} else {
				console.log( '  Shop: this theme shows no XFacets filters on the archive' )
			}
			await admin.shot( 'xft81-1440-shop' )
		} )

		for ( const [ width, height ] of [ [ 1024, 768 ], [ 768, 1024 ] ] ) {
			await step( `${ width }: docked panel without horizontal overflow; filters pressed above it; layout restored`, async () => {
				const tab = await openTab( chrome, { width, height } )
				await tab.go( DEBUG + '#xfacets-query-debugger' )
				await tab.waitFor( mounted, 'mount' )
				await tab.waitFor( isOpen, 'panel' )
				const box = await tab.evaluate( `( () => { const p = ${ PANEL }; return { role: p.getAttribute( 'role' ), panel: p.scrollWidth - p.clientWidth, page: document.documentElement.scrollWidth - innerWidth } } )()` )
				assert.equal( box.role, 'region' )
				assert.ok( box.panel <= 1 && box.page <= 1, 'Horizontal overflow: ' + JSON.stringify( box ) )
				const drawer = await tab.evaluate( `( () => { const t = document.querySelector( '.xfacets-filter-toggle' ); return !! t && null !== t.offsetParent } )()` )
				if ( drawer ) {
					const toggle = await tab.evaluate( `( () => { const t = document.querySelector( '.xfacets-filter-toggle' ); const top = ${ PANEL }.getBoundingClientRect().top; t.scrollIntoView( { block: 'nearest' } ); let r = t.getBoundingClientRect(); if ( r.bottom > top ) { window.scrollBy( 0, r.top - top / 2 ); r = t.getBoundingClientRect() } const x = r.left + r.width / 2, y = r.top + r.height / 2; const hit = document.elementFromPoint( x, y ); return { x, y, ok: !! hit && t.contains( hit ) } } )()` )
					assert.ok( toggle.ok, 'The Filters button is not reachable: ' + JSON.stringify( toggle ) )
					await tab.mouse( toggle.x, toggle.y )
					await tab.waitFor( `document.querySelector( '.xfacets-filter-toggle' ).getAttribute( 'aria-expanded' ) === 'true'`, 'drawer open' )
					await sleep( 400 )
				}
				await pressFilter( tab, 'red' )
				await tab.shot( `xft81-${ width }-docked` )
				if ( drawer ) {
					await tab.evaluate( `document.querySelector( '.xfacets-filter-drawer__close' ).click()` )
				}
				await tab.evaluate( `[ ...document.querySelectorAll( '.xfacets-debug__tool' ) ].find( ( b ) => b.getAttribute( 'aria-label' ) === 'Close Query Debugger' ).click()` )
				await tab.waitFor( `! ${ isOpen }`, 'closed' )
				assert.equal( await tab.evaluate( `document.body.getAttribute( 'style' )` ), null )
				assert.deepEqual( tab.exceptions, [] )
			} )
		}

		await step( '390: full-screen dialog with focus trap, Escape and focus return; breakpoint changes restore the page', async () => {
			const phone = await openTab( chrome, { width: 390, height: 844, mobile: true } )
			await phone.go( DEBUG )
			await phone.waitFor( mounted, 'mobile mount' )
			assert.equal( await phone.evaluate( isOpen ), false, 'The panel opened by itself on a phone.' )
			await phone.evaluate( `document.querySelector( '.xfacets-debug-launcher' ).focus()` )
			await phone.key( 'Enter', 'Enter', 13 )
			await phone.waitFor( isOpen, 'mobile dialog' )
			const box = await phone.evaluate( `( () => { const p = ${ PANEL }; const r = p.getBoundingClientRect(); return { role: p.getAttribute( 'role' ), modal: p.getAttribute( 'aria-modal' ), top: r.top, left: r.left, right: r.right, bottom: Math.round( r.bottom ), overflow: document.body.style.overflowX + ' ' + document.body.style.overflowY, scroll: p.scrollWidth - p.clientWidth, page: document.documentElement.scrollWidth - innerWidth } } )()` )
			assert.deepEqual( [ box.role, box.modal, box.top, box.left, box.right, box.bottom, box.overflow ], [ 'dialog', 'true', 0, 0, 390, 844, 'hidden hidden' ], JSON.stringify( box ) )
			assert.ok( box.scroll <= 1 && box.page <= 1, 'Horizontal overflow: ' + JSON.stringify( box ) )
			for ( let i = 0; i < 40; i++ ) {
				await phone.key( 'Tab', 'Tab', 9, i % 7 === 6 ? 8 : 0 )
				assert.equal( await phone.evaluate( `${ PANEL }.contains( document.activeElement )` ), true, 'Focus left the full-screen dialog.' )
			}
			await phone.shot( 'xft81-390-dialog' )
			// The selected tab is the first stop: Shift+Tab wraps to the last stop, Tab comes back.
			for ( const tab of [ 'request', 'playground', 'check' ] ) {
				await phone.evaluate( click( `#xfacets-debug-tab-${ tab }` ) )
				await phone.evaluate( `document.getElementById( 'xfacets-debug-tab-${ tab }' ).focus()` )
				await phone.key( 'Tab', 'Tab', 9, 8 )
				const back = await phone.evaluate( `( { inside: ${ PANEL }.contains( document.activeElement ), id: document.activeElement?.id, text: document.activeElement?.innerText?.trim().slice( 0, 40 ) } )` )
				assert.equal( back.inside, true, `Shift+Tab from the selected ${ tab } tab left the dialog: ` + JSON.stringify( back ) )
				await phone.key( 'Tab', 'Tab', 9 )
				assert.equal( await phone.evaluate( 'document.activeElement?.id' ), `xfacets-debug-tab-${ tab }`, `Tab from the last stop did not return to the ${ tab } tab.` )
			}
			await phone.evaluate( `document.querySelector( '.xfacets-search-results a, main a' )?.focus()` )
			assert.equal( await phone.evaluate( `${ PANEL }.contains( document.activeElement )` ), true, 'Focus reached the page behind the dialog.' )
			await phone.evaluate( click( '#xfacets-debug-tab-check' ) )
			await phone.shot( 'xft81-390-check' )
			await phone.key( 'Escape', 'Escape', 27 )
			await phone.waitFor( `! ${ isOpen }`, 'mobile closed' )
			assert.equal( await phone.evaluate( `document.activeElement?.classList.contains( 'xfacets-debug-launcher' )` ), true, 'Focus did not return to the launcher.' )
			assert.equal( await phone.evaluate( `document.body.getAttribute( 'style' )` ), null )

			// Open docked, cross into the phone layout and back, then close.
			await phone.resize( 1024, 768 )
			await sleep( 300 )
			await phone.evaluate( `document.querySelector( '.xfacets-debug-launcher' ).click()` )
			await phone.waitFor( `${ isOpen } && '' !== document.body.style.paddingBottom`, 'docked at 1024' )
			await phone.evaluate( click( '#xfacets-debug-tab-playground' ) )
			await phone.evaluate( `${ filterInput( 'zeta' ) }.focus()` )
			assert.equal( await phone.evaluate( `${ PANEL }.contains( document.activeElement )` ), false )
			await phone.resize( 390, 844, true )
			await phone.waitFor( `${ PANEL }.getAttribute( 'role' ) === 'dialog' && '' === document.body.style.paddingBottom && 'hidden' === document.body.style.overflowY`, 'modal after breakpoint change' )
			await phone.waitFor( `document.activeElement?.id === 'xfacets-debug-tab-playground'`, 'focus moved from the storefront into the dialog' )
			await phone.key( 'Tab', 'Tab', 9, 8 )
			assert.equal( await phone.evaluate( `${ PANEL }.contains( document.activeElement )` ), true, 'Shift+Tab on the selected Playground tab left the dialog.' )
			await phone.resize( 1024, 768 )
			await phone.waitFor( `${ PANEL }.getAttribute( 'role' ) === 'region' && '' !== document.body.style.paddingBottom && '' === document.body.style.overflowY && '' === document.body.style.overflowX`, 'docked after breakpoint change' )
			await phone.evaluate( `[ ...document.querySelectorAll( '.xfacets-debug__tool' ) ].find( ( b ) => b.getAttribute( 'aria-label' ) === 'Close Query Debugger' ).click()` )
			await phone.waitFor( `! ${ isOpen }`, 'closed' )
			assert.equal( await phone.evaluate( `document.body.getAttribute( 'style' )` ), null, 'Breakpoint changes left inline styles.' )
			assert.deepEqual( phone.exceptions, [] )
		} )

		await step( 'no script errors on the enabled pages', async () => {
			assert.deepEqual( short.exceptions, [] )
		} )
	}

	await step( 'no script errors on the admin and visitor pages', async () => {
		assert.deepEqual( admin.exceptions, [] )
		assert.deepEqual( visitor.exceptions, [] )
	} )
} finally {
	await chrome.close()
}

console.log( failures ? `${ failures } browser check(s) failed.` : 'All browser checks passed.' )
process.exit( failures ? 1 : 0 )

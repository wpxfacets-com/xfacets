// Local Popular Facets in a real Chrome (XFT-164/165): consent, the first-party session cookie,
// duplicates and retries, cached pages, withdrawal, the disabled state and the admin switch.
//
//   XFT_INT_DIR=… runtime.sh popular && XFT_INT_DIR=… runtime.sh order   # fixture and pages
//   XFT_INT_DIR=… runtime.sh serve &
//   XFT_INT_DIR=… node tests/integration/facet-usage/popular-browser.mjs [screenshot-dir]
//
// Every storefront visitor is a fresh anonymous browser context with its own cookie jar; the
// admin runs logged in. The merchant switch alone starts collection. Consent integrations are
// optional vetoes: a test hook that the scenario uses to refuse and allow again, and, when
// XFT_INT_CONSENT_API names an unpacked copy of the real WP Consent API plugin, that plugin with
// and without a configured consent type. Every category, product and facet is synthetic. Uses
// the Chrome DevTools Protocol over Node's built-in WebSocket.
import assert from 'node:assert/strict'
import { execFileSync, spawn } from 'node:child_process'
import { cpSync, existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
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
	const profile = mkdtempSync( join( tmpdir(), 'xft164-chrome-' ) )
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

// `anonymous` opens a new browser context (its own cookie jar: another visitor); `context` opens
// another tab of an existing visitor. `init` runs before every page script, like a consent tool.
// Headless Chrome announces itself, and identifiable automation is never counted; visitors here
// are ordinary browsers unless a scenario asks for the automation agent.
const BROWSER_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36'
async function openTab( chrome, { width = 1280, height = 1600, mobile = false, anonymous = false, context = null, init = '', userAgent = BROWSER_UA } = {} ) {
	const params = { url: 'about:blank' }
	if ( anonymous ) params.browserContextId = ( await chrome.send( 'Target.createBrowserContext' ) ).browserContextId
	if ( context ) params.browserContextId = context
	const { targetId } = await chrome.send( 'Target.createTarget', params )
	const { sessionId } = await chrome.send( 'Target.attachToTarget', { targetId, flatten: true } )
	const send = ( method, p ) => chrome.send( method, p, sessionId )
	const exceptions = []
	const warnings = []
	const requests = []
	const responses = []
	chrome.listen( ( event ) => {
		if ( event.sessionId !== sessionId ) return
		if ( 'Runtime.exceptionThrown' === event.method ) {
			exceptions.push( event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text )
		} else if ( 'Runtime.consoleAPICalled' === event.method && [ 'warning', 'error' ].includes( event.params.type ) ) {
			warnings.push( event.params.args.map( ( arg ) => arg.value ?? arg.description ?? '' ).join( ' ' ) )
		} else if ( 'Network.requestWillBeSent' === event.method ) {
			requests.push( { url: event.params.request.url, method: event.params.request.method, body: event.params.request.postData || '' } )
		} else if ( 'Network.responseReceived' === event.method ) {
			responses.push( { url: event.params.response.url, status: event.params.response.status, headers: event.params.response.headers } )
		}
	} )
	await send( 'Page.enable' )
	await send( 'Network.enable' )
	if ( userAgent ) await send( 'Network.setUserAgentOverride', { userAgent } )
	await send( 'Runtime.enable' )
	await send( 'Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile } )
	// Confirmation dialogs would block the protocol; accept them and count them instead.
	// A DevTools-driven browser reports `navigator.webdriver`, which is never counted either.
	const human = userAgent ? 'Object.defineProperty( Navigator.prototype, "webdriver", { get: () => false } );' : ''
	await send( 'Page.addScriptToEvaluateOnNewDocument', { source: 'window.__confirms = []; window.confirm = ( message ) => { window.__confirms.push( String( message ) ); return true };' + human + init } )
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
		await send( 'Input.dispatchKeyEvent', { type: 'keyDown', key: name, code, windowsVirtualKeyCode: keyCode, modifiers, ...( 'Enter' === name ? { text: '\r' } : ( ' ' === name ? { text: ' ' } : {} ) ) } )
		await send( 'Input.dispatchKeyEvent', { type: 'keyUp', key: name, code, windowsVirtualKeyCode: keyCode, modifiers } )
	}
	const shot = async ( name ) => {
		if ( ! SHOTS ) return
		const { data } = await send( 'Page.captureScreenshot', { format: 'png', captureBeyondViewport: true } )
		writeFileSync( join( SHOTS, name + '.png' ), Buffer.from( data, 'base64' ) )
	}
	const cookies = async () => ( await send( 'Network.getCookies', { urls: [ ORIGIN + '/' ] } ) ).cookies
	return { evaluate, waitFor, go, key, shot, exceptions, warnings, requests, responses, cookies, send, context: params.browserContextId }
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
const HOST = new URL( ORIGIN ).host
const shopUrl = ( category ) => ORIGIN + '/?page_id=' + fixture.pages.shop + '&f_xft143-cat=xft143-' + category
const mounted = `document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ).length >= 3`
const COOKIE = 'xfacets_pf_session'
const STORAGE = 'xfacets_facet_usage_v2'

// A stand-in for a merchant's consent tool: the visitor's choice lives in the tool's own storage,
// the hook refuses only after an explicit "no", and a change is announced on the document.
const HOOK = `window.xfacets_facet_usage_consent = () => 'no' !== localStorage.getItem( 'xft_consent' );`
const choose = ( tab, value ) => tab.evaluate( `( () => { localStorage.setItem( 'xft_consent', ${ JSON.stringify( value ) } ); document.dispatchEvent( new Event( 'xfacets_facet_usage_consent_change' ) ) } )()` )

/** Stored counters of a fixture category: eligible sessions and uses per facet. */
function counts( category = 'busy' ) {
	const rows = JSON.parse( wpEval( `global $wpdb; $f = get_option( "xft143_int_fixture" ); $t = XFacets_Facet_Usage_Store::daily_table(); echo wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT facet_id, SUM(count) AS c FROM {$t} WHERE category_id = %d GROUP BY facet_id", $f["terms"]["${ category }"] ), ARRAY_A ) );` ) )
	const of = ( id ) => Number( rows.find( ( row ) => Number( row.facet_id ) === id )?.c || 0 )
	return { visits: of( 0 ), brand: of( form.brand ), price: of( form.price ) }
}
const events = ( tab ) => tab.requests.filter( ( request ) => request.url.includes( '/facet-usage/events' ) )
const eventList = ( tab ) => events( tab ).flatMap( ( request ) => JSON.parse( request.body ).events )
const sessionCookie = async ( tab ) => ( await tab.cookies() ).find( ( cookie ) => COOKIE === cookie.name ) || null
async function until( check, label, timeout = 10000 ) {
	const end = Date.now() + timeout
	for ( ;; ) {
		const value = await check()
		if ( value ) return value
		if ( Date.now() > end ) throw new Error( 'Timed out waiting for ' + label )
		await sleep( 100 )
	}
}
async function load( tab, category = 'busy' ) {
	await tab.go( shopUrl( category ) )
	await tab.waitFor( mounted, 'the facet app' )
}
/** Tick a Brand value and wait for the refined results: an accepted manual filter use. */
async function useBrand( tab, name ) {
	const before = await tab.evaluate( 'document.querySelector( ".xfacets-search-results" ).innerText' )
	await tab.evaluate( `[ ...document.querySelectorAll( '[data-facet-id="${ form.brand }"] .facet-checkbox' ) ].find( ( el ) => /${ name }/.test( el.innerText ) ).click()` )
	await tab.waitFor( `document.querySelector( '.xfacets-search-results' ).innerText !== ${ JSON.stringify( before ) }`, 'the refined results' )
	await sleep( 400 )
}
const enable = () => wpEval( '$r = ( new XFacets_Facet_Usage_Lifecycle() )->enable( XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION ); echo is_wp_error( $r ) ? $r->get_error_code() : "on";' )

// Free: no managed assignment or license; collection on for this address; the synthetic form is
// the default one, which REST refinements resolve (XFT-146).
wpEval( 'delete_option( XFacets\\Indexables\\XFacets_Index_Slot_Assignment::OPTION_NAME ); $f = get_option( "xft143_int_fixture" ); update_option( "xfacets_default_filter_form_id", $f["form"]["id"] ); update_option( "xfacets_initial_form_setup", true ); echo "free";' )
assert.equal( enable(), 'on' )
const gatewayCalls = () => wpEval( 'echo substr_count( (string) file_get_contents( XFT_INT_STATE_DIR . "/http.jsonl" ), "facet-usage" );' )
const gatewayBefore = gatewayCalls()
const tabs = []
const visitor = async ( chrome, options = {} ) => {
	const tab = await openTab( chrome, { anonymous: ! options.context, init: HOOK, ...options } )
	tabs.push( tab )
	return tab
}

const chrome = await launchChrome()
try {
	await step( 'switch on, no consent tool or hook at all: the visitor gets the cookie and is counted', async () => {
		const before = counts()
		const tab = await visitor( chrome, { init: '' } )
		await load( tab )
		assert.equal( await tab.evaluate( 'typeof xfacets_search_data.facet_usage?.token' ), 'string', 'The page is not eligible, so the scenario would prove nothing.' )
		assert.equal( await tab.evaluate( 'typeof window.xfacets_facet_usage_consent + typeof window.wp_has_consent' ), 'undefinedundefined' )
		await until( () => counts().visits === before.visits + 1, 'the stored visit' )
		assert.notEqual( await sessionCookie( tab ), null, 'No session cookie without a consent tool.' )
		await useBrand( tab, 'Acme' )
		await until( () => counts().brand === before.brand + 1, 'the stored use' )
	} )

	await step( 'a site integration that refuses: filtering works; no cookie, no storage, no request, no count', async () => {
		const before = counts()
		const denied = await visitor( chrome, { init: HOOK + `localStorage.setItem( 'xft_consent', 'no' );` } )
		await load( denied )
		await useBrand( denied, 'Acme' )
		assert.equal( await sessionCookie( denied ), null, 'A cookie was set for a refused visitor.' )
		assert.equal( await denied.evaluate( `Object.keys( sessionStorage ).concat( Object.keys( localStorage ) ).filter( ( key ) => /xfacets_facet_usage|xfacets_pf/.test( key ) ).length` ), 0, 'Storage was written for a refused visitor.' )
		assert.equal( events( denied ).length, 0, 'An event was sent for a refused visitor.' )
		assert.deepEqual( counts(), before, 'A refused visitor was counted.' )

		// The WP Consent API's own answer is respected, and the site hook stays a veto next to it.
		const api = `window.consent_api = { consent_type: 'optin', cookie_prefix: 'wp_consent' };`
		const refusing = await visitor( chrome, { init: api + `window.wp_has_consent = () => false;` } )
		await load( refusing )
		await useBrand( refusing, 'Acme' )
		assert.equal( await sessionCookie( refusing ), null, 'The API refused and a cookie was set.' )
		assert.equal( events( refusing ).length, 0 )
		const vetoed = await visitor( chrome, { init: api + `window.wp_has_consent = () => true; window.xfacets_facet_usage_consent = false;` } )
		await load( vetoed )
		await useBrand( vetoed, 'Acme' )
		assert.equal( await sessionCookie( vetoed ), null, 'The site hook refused next to an allowing API and a cookie was set.' )
		assert.equal( events( vetoed ).length, 0 )
		assert.deepEqual( counts(), before )
	} )

	await step( 'no fixed category: the store page counts under No cat, each facet once; a pinned category stays separate', async () => {
		const usage = ( category ) => JSON.parse( wpEval( `global $wpdb; $f = get_option( "xft143_int_fixture" ); $t = XFacets_Facet_Usage_Store::daily_table(); echo wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT facet_id, SUM(count) AS c FROM {$t} WHERE lang <> '' AND form_id = %d AND category_id = %d GROUP BY facet_id", $f["form"]["id"], ${ category } ), ARRAY_A ) );` ) )
		const of = ( rows, id ) => Number( rows.find( ( row ) => Number( row.facet_id ) === id )?.c || 0 )
		const before = usage( 0 )
		const pinned = counts()
		const tab = await visitor( chrome, { init: '' } )
		// The store page itself: the form's category facet is search-only and nothing pins it.
		await tab.go( ORIGIN + '/?page_id=' + fixture.pages.shop )
		await tab.waitFor( mounted, 'the facet app' )
		const context = await tab.evaluate( 'xfacets_search_data.facet_usage?.context' )
		assert.match( String( context ), new RegExp( `^[a-z-]+\\|${ form.id }\\|0\\|[a-f0-9]{16}$` ), 'The unpinned page has no No cat context: ' + context )
		await until( () => of( usage( 0 ), 0 ) === of( before, 0 ) + 1, 'the stored No cat visit' )

		// Two Brand values and one Supplement form value, each by hand.
		await useBrand( tab, 'Acme' )
		await useBrand( tab, 'Zeta' )
		const results = await tab.evaluate( 'document.querySelector( ".xfacets-search-results" ).innerText' )
		await tab.evaluate( `[ ...document.querySelectorAll( '[data-facet-id="${ form.form }"] .facet-checkbox' ) ].find( ( el ) => /Capsule/.test( el.innerText ) ).click()` )
		await tab.waitFor( `document.querySelector( '.xfacets-search-results' ).innerText !== ${ JSON.stringify( results ) }`, 'the refined results' )
		await until( () => of( usage( 0 ), form.form ) === of( before, form.form ) + 1, 'the stored Supplement form use' )
		assert.deepEqual( [ of( usage( 0 ), 0 ), of( usage( 0 ), form.brand ), of( usage( 0 ), form.form ) ], [ of( before, 0 ) + 1, of( before, form.brand ) + 1, of( before, form.form ) + 1 ], 'No cat is not one session with Brand and Supplement form used once each.' )
		await until( () => eventList( tab ).length >= 3, 'the three events in the request log' )
		const sent = eventList( tab )
		assert.deepEqual( sent.map( ( event ) => [ event.type, event.facet_id ?? null ] ), [ [ 'visit', null ], [ 'use', form.brand ], [ 'use', form.form ] ], 'The second Brand value was reported again, or a use is missing.' )
		assert.deepEqual( counts(), pinned, 'The No cat page counted for a pinned category.' )

		// The same visitor opens the pinned category: counted there, and No cat does not move.
		const noCat = usage( 0 )
		await load( tab )
		await until( () => counts().visits === pinned.visits + 1, 'the pinned category visit' )
		await useBrand( tab, 'Acme' )
		await until( () => counts().brand === pinned.brand + 1, 'the pinned category use' )
		assert.deepEqual( usage( 0 ), noCat, 'A pinned category visit or use was charged to No cat.' )
		// A reload of the store page and a replayed batch do not inflate No cat.
		await tab.go( ORIGIN + '/?page_id=' + fixture.pages.shop )
		await tab.waitFor( mounted, 'the facet app' )
		await sleep( 800 )
		assert.deepEqual( usage( 0 ), noCat, 'A reload was counted again.' )
	} )

	let first = null
	let firstKey = ''
	await step( 'the session: a first-party cookie, one visit and one use, stored locally', async () => {
		const before = counts()
		first = await visitor( chrome )
		await load( first )
		await until( () => events( first ).length >= 1, 'the visit event' )
		await until( () => counts().visits === before.visits + 1, 'the stored visit' )

		const cookie = await sessionCookie( first )
		assert.match( cookie.value, /^1\.[0-9]{10}\.[a-f0-9]{32}$/, 'The cookie is not version.start.random.' )
		firstKey = cookie.value.split( '.' )[ 2 ]
		assert.equal( cookie.domain, new URL( ORIGIN ).hostname, 'The cookie is not host-only.' )
		assert.deepEqual( [ cookie.path, cookie.httpOnly, cookie.session, cookie.sameSite ], [ '/', false, false, 'Lax' ], 'Wrong cookie attributes.' )
		const lifetime = cookie.expires - Date.now() / 1000
		assert.ok( lifetime > 1700 && lifetime <= 1800, 'The cookie does not last 30 minutes: ' + lifetime )
		assert.equal( cookie.secure, ORIGIN.startsWith( 'https:' ), 'Secure must follow the scheme.' )
		// The server set nothing: only the page script creates the cookie, so pages stay cacheable.
		assert.equal( first.responses.some( ( response ) => /xfacets_pf_session/i.test( JSON.stringify( response.headers ) ) ), false, 'The server sent the session cookie.' )

		await useBrand( first, 'Acme' )
		await until( () => counts().brand === before.brand + 1, 'the stored use' )
		assert.deepEqual( eventList( first ).map( ( event ) => event.type ), [ 'visit', 'use' ] )
		assert.deepEqual( [ ...new Set( eventList( first ).map( ( event ) => event.key ) ) ], [ firstKey ], 'An event carries something other than the session value.' )
		assert.deepEqual( events( first ).map( ( request ) => new URL( request.url ).host ), [ HOST, HOST ], 'An event left the site.' )
		assert.equal( first.responses.filter( ( response ) => response.url.includes( '/facet-usage/events' ) ).every( ( response ) => 202 === response.status ), true )

		// Reloading, paging back and using the same facet again are not new visits or uses.
		await load( first )
		await useBrand( first, 'Acme' )
		await sleep( 800 )
		assert.deepEqual( counts(), { visits: before.visits + 1, brand: before.brand + 1, price: before.price }, 'A reload or repeat was counted.' )
		await first.shot( 'popular-storefront-consented' )
	} )

	let second = null
	await step( 'a second tab shares the session; duplicates and retries change nothing', async () => {
		const before = counts()
		second = await visitor( chrome, { context: first.context } )
		await load( second )
		// The new tab reports the visit under the same session value; the server counts it once.
		await until( () => events( second ).length >= 1, 'the second tab\'s visit event' )
		assert.equal( eventList( second )[ 0 ].key, firstKey, 'The second tab started its own session.' )
		await sleep( 500 )
		assert.deepEqual( counts(), before, 'A second tab was counted as a second session.' )

		// A lost acknowledgement makes the browser resend the identical batch.
		const body = events( first )[ 1 ].body
		const statuses = await second.evaluate( `Promise.all( [ 1, 2, 3 ].map( () => fetch( xfacets_search_data.facet_usage.endpoint, { method: 'POST', body: ${ JSON.stringify( body ) }, headers: { 'Content-Type': 'text/plain;charset=UTF-8' } } ).then( ( r ) => r.status ) ) )` )
		assert.deepEqual( statuses, [ 202, 202, 202 ] )
		assert.deepEqual( counts(), before, 'A retried batch was counted again.' )
	} )

	await step( 'a cached page serves every visitor: same token, no server cookie, each counted once', async () => {
		const before = counts()
		const other = await visitor( chrome )
		await load( other )
		// What a full-page cache would store is identical for both visitors.
		assert.equal( await other.evaluate( 'JSON.stringify( xfacets_search_data.facet_usage )' ), await first.evaluate( 'JSON.stringify( xfacets_search_data.facet_usage )' ), 'The page differs per visitor and could not be cached.' )
		assert.equal( other.responses.some( ( response ) => /xfacets_pf_session/i.test( JSON.stringify( response.headers ) ) ), false )
		await until( () => counts().visits === before.visits + 1, 'the other visitor\'s visit' )
		assert.notEqual( ( await sessionCookie( other ) ).value, ( await sessionCookie( first ) ).value, 'Two visitors share a session.' )
	} )

	await step( 'a refusal removes the cookie and stops every tab; allowing again is a new session', async () => {
		const before = counts()
		await choose( first, 'no' )
		assert.equal( await sessionCookie( first ), null, 'Withdrawal left the cookie.' )
		assert.equal( await first.evaluate( `sessionStorage.getItem( '${ STORAGE }' )` ), null, 'Withdrawal left the tab record.' )

		// The other tab did not hear the event; it notices on its next action and sends nothing.
		const sent = events( second ).length
		await useBrand( second, 'Zeta' )
		assert.equal( events( second ).length, sent, 'A tab kept sending after consent was withdrawn elsewhere.' )
		assert.equal( await sessionCookie( second ), null, 'A tab recreated the cookie without consent.' )
		assert.equal( await second.evaluate( `sessionStorage.getItem( '${ STORAGE }' )` ), null, 'A tab kept its outbox after the withdrawal.' )
		assert.deepEqual( counts(), before )

		const earlier = events( first ).length
		await choose( first, 'yes' )
		await until( () => events( first ).length > earlier, 'the new session\'s visit' )
		const fresh = ( await sessionCookie( first ) ).value.split( '.' )[ 2 ]
		assert.notEqual( fresh, firstKey, 'The withdrawn session came back.' )
		const later = events( first ).slice( earlier ).flatMap( ( request ) => JSON.parse( request.body ).events )
		assert.deepEqual( [ ...new Set( later.map( ( event ) => event.key ) ) ], [ fresh ], 'An event of the withdrawn session was sent again.' )
		await until( () => counts().visits === before.visits + 1, 'the new session\'s stored visit' )
		firstKey = fresh
	} )

	await step( 'an expired or deleted cookie starts a new session and never resends the old one', async () => {
		const before = counts()
		await first.send( 'Network.deleteCookies', { name: COOKIE, url: ORIGIN + '/' } )
		const earlier = events( first ).length
		await useBrand( first, 'Zeta' )
		await until( () => events( first ).length > earlier, 'the new session\'s events' )
		const later = events( first ).slice( earlier ).flatMap( ( request ) => JSON.parse( request.body ).events )
		const fresh = ( await sessionCookie( first ) ).value.split( '.' )[ 2 ]
		assert.notEqual( fresh, firstKey )
		assert.deepEqual( later.map( ( event ) => [ event.type, event.key ] ), [ [ 'visit', fresh ], [ 'use', fresh ] ], 'The new session did not report its own visit and use only.' )
		await until( () => counts().visits === before.visits + 1 && counts().brand === before.brand + 1, 'the new session\'s counters' )
	} )

	await step( 'collection switched off: an already loaded page stops at once and loses its cookie', async () => {
		wpEval( '( new XFacets_Facet_Usage_Lifecycle() )->disable(); echo "off";' )
		const before = counts()
		// `first` was loaded while collection was on, as a cached page would be.
		await load( first )
		const hadBootstrap = await first.evaluate( 'typeof xfacets_search_data.facet_usage' )
		assert.equal( hadBootstrap, 'undefined', 'A page rendered while disabled still carries the collector bootstrap.' )
		assert.equal( events( second ).length > 0, true )
		// `second` still shows the page it loaded earlier, with its collector running.
		await choose( second, 'yes' )
		await until( () => second.responses.some( ( response ) => response.url.includes( '/facet-usage/events' ) && 403 === response.status ), 'the 403 answer' )
		await until( async () => null === await sessionCookie( second ), 'the cookie to be removed' )
		const sent = events( second ).length
		await useBrand( second, 'Acme' )
		assert.equal( events( second ).length, sent, 'The page kept sending after the site refused.' )
		assert.equal( await sessionCookie( second ), null )
		assert.deepEqual( counts(), before, 'A disabled site stored an event.' )
		assert.equal( enable(), 'on' )
	} )

	const admin = await openTab( chrome )
	tabs.push( admin )
	await step( 'identified automation and shop managers are never counted', async () => {
		const robot = await visitor( chrome, { userAgent: '' } )
		await load( robot )
		assert.match( await robot.evaluate( 'navigator.userAgent' ), /Headless/ )
		assert.equal( await robot.evaluate( 'typeof xfacets_search_data.facet_usage' ), 'undefined', 'A headless browser was offered the collector.' )

		// An ordinary user agent driven by automation (`navigator.webdriver`) gets the page like
		// anyone else, and even with consent sets no cookie and sends nothing.
		const before = counts()
		const driven = await visitor( chrome, { init: HOOK + 'Object.defineProperty( Navigator.prototype, "webdriver", { get: () => true } );' } )
		await load( driven )
		assert.equal( await driven.evaluate( 'navigator.webdriver' ), true )
		assert.equal( await driven.evaluate( 'typeof xfacets_search_data.facet_usage?.token' ), 'string' )
		await choose( driven, 'yes' )
		await useBrand( driven, 'Acme' )
		assert.equal( await sessionCookie( driven ), null, 'A webdriver session got the cookie.' )
		assert.equal( events( driven ).length, 0, 'A webdriver session sent an event.' )
		assert.deepEqual( counts(), before )

		await admin.go( ORIGIN + '/wp-login.php' )
		await admin.evaluate( `( () => { document.getElementById( 'user_login' ).value = 'xft141-admin'; document.getElementById( 'user_pass' ).value = 'synthetic-admin-password'; document.getElementById( 'loginform' ).submit() } )()` )
		await sleep( 1500 )
		await load( admin )
		assert.equal( await admin.evaluate( 'typeof xfacets_search_data.facet_usage' ), 'undefined' )
	} )

	const consentApi = process.env.XFT_INT_CONSENT_API || ''
	if ( consentApi && existsSync( join( consentApi, 'wp-consent-api.php' ) ) ) {
		const plugins = join( process.env.XFT_INT_DIR, 'wordpress', 'wp-content' )
		const typePlugin = join( plugins, 'mu-plugins', 'xft164-consent-type.php' )
		await step( 'the real WP Consent API: its own policy decides, in the browser and on the server', async () => {
			cpSync( consentApi, join( plugins, 'plugins', 'wp-consent-api' ), { recursive: true } )
			execFileSync( RUNTIME, [ 'wp', 'plugin', 'activate', 'wp-consent-api', '--quiet' ], { stdio: 'ignore' } )
			try {
				const before = counts()
				// The plugin alone, without any consent tool: its own answer is "allowed", so the
				// visitor is counted like on a site without the plugin.
				const tab = await visitor( chrome, { init: '' } )
				await load( tab )
				assert.equal( await tab.evaluate( 'wp_has_consent( "statistics" )' ), true, 'The plugin is not loaded on the page.' )
				assert.equal( await tab.evaluate( 'xfacets_search_data.facet_usage.consent_api' ), true )
				await until( () => counts().visits === before.visits + 1, 'the visit without a consent tool' )
				assert.notEqual( await sessionCookie( tab ), null )
				assert.equal( tab.responses.filter( ( response ) => response.url.includes( '/facet-usage/events' ) ).every( ( response ) => 202 === response.status ), true, 'The server refused what the API allows.' )

				// A consent tool configures opt-in: without a choice the API refuses, the session
				// ends, and the server refuses whatever a client sends.
				writeFileSync( typePlugin, "<?php\nadd_filter( 'wp_get_consent_type', static fn() => 'optin' );\n" )
				const sent = events( tab ).length
				await load( tab )
				assert.equal( await tab.evaluate( 'consent_api.consent_type' ), 'optin' )
				assert.equal( await tab.evaluate( 'wp_has_consent( "statistics" )' ), false )
				await useBrand( tab, 'Acme' )
				assert.equal( await sessionCookie( tab ), null, 'Opt-in without a choice kept the session cookie.' )
				assert.equal( events( tab ).length, sent, 'Opt-in without a choice sent an event.' )
				const forged = `fetch( xfacets_search_data.facet_usage.endpoint, { method: 'POST', body: JSON.stringify( { events: [ { type: 'visit', key: 'ab'.repeat( 16 ), token: xfacets_search_data.facet_usage.token } ] } ) } ).then( async ( r ) => [ r.status, ( await r.json() ).code ] )`
				assert.deepEqual( await tab.evaluate( forged ), [ 403, 'facet_usage_no_consent' ] )
				assert.equal( counts().visits, before.visits + 1 )

				// The visitor allows statistics through the API: a fresh session is counted.
				await tab.evaluate( 'wp_set_consent( "statistics", "allow" )' )
				await until( () => counts().visits === before.visits + 2, 'the stored visit after allow' )
				assert.notEqual( await sessionCookie( tab ), null )

				// And denies again: the cookie goes, and the server refuses a replay.
				await tab.evaluate( 'wp_set_consent( "statistics", "deny" )' )
				assert.equal( await sessionCookie( tab ), null, 'Deny left the session cookie.' )
				assert.deepEqual( await tab.evaluate( forged ), [ 403, 'facet_usage_no_consent' ] )
				assert.deepEqual( counts().visits, before.visits + 2 )
			} finally {
				rmSync( typePlugin, { force: true } )
				execFileSync( RUNTIME, [ 'wp', 'plugin', 'deactivate', 'wp-consent-api', '--quiet' ], { stdio: 'ignore' } )
				rmSync( join( plugins, 'plugins', 'wp-consent-api' ), { recursive: true, force: true } )
			}
		} )
	} else {
		console.log( 'SKIP the real WP Consent API (set XFT_INT_CONSENT_API to an unpacked wp-consent-api plugin)' )
	}

	const ADMIN = ORIGIN + '/wp-admin/admin.php?page=xfacets-filter-forms&tab=popular-facets'
	const panel = '#xfacets-panel-popular-facets'
	const checkbox = `document.querySelector( '${ panel } #xfacets-fu-enabled' )`
	const state = () => JSON.parse( wpEval( 'require_once XFacets_ABSPATH . "includes/admin/class-xfacets-admin-facet-usage.php"; echo wp_json_encode( XFacets_Admin_Facet_Usage::get_bootstrap_state() );' ) )
	await step( 'admin: the switch, the notice, the report and deletion on Filter forms → Popular Facets', async () => {
		const requestsAtStart = admin.requests.length
		const visible = ( selector ) => `( ( el ) => !! el && null !== el.offsetParent )( document.querySelector( '${ selector }' ) )`
		const saveForm = `[ ...document.querySelectorAll( 'button' ) ].find( ( b ) => 'Save Form' === b.innerText.trim() )`
		// Report actions save themselves: nothing in the report is a Save or submit button.
		const reportSave = `[ ...document.querySelectorAll( '${ panel } button' ) ].some( ( b ) => 'submit' === b.type || /^Save/.test( b.innerText.trim() ) )`
		const visibleSubmit = `[ ...document.querySelectorAll( 'button[type="submit"]' ) ].some( ( b ) => null !== b.offsetParent )`
		// The page opens on the facet editor; its Save Form button saves the form's own settings
		// over AJAX and is not a form submit.
		await admin.go( ORIGIN + '/wp-admin/admin.php?page=xfacets-filter-forms' )
		await admin.waitFor( `document.querySelector( '#xfacets-tab-popular-facets' )`, 'the Popular Facets tab' )
		assert.deepEqual(
			await admin.evaluate( `[ ${ visible( '#xfacets-panel-facets' ) }, ${ visible( panel ) }, 'button' === ${ saveForm }?.type && null !== ${ saveForm }.offsetParent, ${ visibleSubmit } ]` ),
			[ true, false, true, false ],
			'The editor with its Save Form button is not the default view, or a submit button is shown.'
		)
		// The tab switches in place, keeps the editor's Save Form outside the report, and names
		// itself in the URL.
		await admin.evaluate( `document.querySelector( '#xfacets-tab-popular-facets' ).click()` )
		await admin.waitFor( visible( panel ), 'the report panel' )
		assert.deepEqual(
			await admin.evaluate( `[ ${ visible( '#xfacets-panel-facets' ) }, /[?&]tab=popular-facets(&|$)/.test( location.search ), document.querySelector( '${ panel }' ).contains( ${ saveForm } ), ${ reportSave }, ${ visibleSubmit } ]` ),
			[ false, true, false, false, false ],
			'The report is not its own tab, or it shows a Save or submit button.'
		)
		await admin.go( ADMIN )
		await admin.waitFor( checkbox, 'the activation checkbox' )
		assert.equal( await admin.evaluate( reportSave ), false, 'A Save button suggests the switch is not saved yet.' )
		assert.equal( await admin.evaluate( `${ checkbox }.checked` ), true )
		const text = await admin.evaluate( `document.querySelector( '${ panel } .xkit-facet-usage__activation' ).innerText` )
		assert.match( text, /Collect filter usage statistics locally\. You manage cookie consent on your site\./, 'The short help text is missing.' )
		assert.doesNotMatch( text, /statistics consent|not the visitor|Stored: daily|never sent/, 'The long explanation is still on the panel.' )
		assert.equal( await admin.evaluate( `document.querySelectorAll( '${ panel } .xkit-facet-usage__activation li' ).length` ), 0 )
		// The tab opens on No cat in the site's default catalogue language, although the busy
		// category has far more sessions. There is no measured-category list, pagination, View
		// report button or form name: two selectors name the scope. No cat offers no order: no
		// threshold warning, no Current/Suggested columns, no Apply or Pin.
		const category = `${ panel } #xfacets-fu-category`
		const language = `${ panel } #xfacets-fu-language`
		const heading = () => admin.evaluate( `document.querySelector( '#xfacets-fu-report' ).innerText.trim()` )
		const csv = () => admin.evaluate( `document.querySelector( '${ panel } .xkit-facet-usage__actions a' )?.href || ''` )
		const lang = wpEval( 'echo xfacets_get_default_catalog_language();' )
		const busy = wpEval( '$f = get_option( "xft143_int_fixture" ); echo $f["terms"]["busy"];' )
		await admin.waitFor( `!! document.querySelector( '${ panel } [data-note="no-category"]' )`, 'the No cat report' )
		assert.deepEqual( await admin.evaluate( `[ document.querySelector( '${ category }' ).value, document.querySelector( '${ language }' ).value ]` ), [ '0', lang ], 'The tab did not open on No cat in the default catalogue language.' )
		assert.deepEqual( await admin.evaluate( `[ ...document.querySelectorAll( '${ panel } .xkit-facet-usage__filters label > span' ) ].map( ( el ) => el.innerText.trim().toLowerCase() )` ), [ 'category', 'language' ], 'The selectors are not labelled Category and Language.' )
		assert.doesNotMatch( await admin.evaluate( `document.querySelector( '${ panel }' ).innerText` ), /Measured categories|View report|Rows per page|Deleted category|Deleted form/i, 'The measured-category list is still on the tab.' )
		assert.equal( await heading(), 'No cat · ' + lang, 'The report heading names something other than the category and language.' )
		const noCatText = await admin.evaluate( `document.querySelector( '#xfacets-fu-report' ).parentElement.innerText` )
		assert.match( noCatText, /^No cat · /, 'The report heading does not name No cat.' )
		// No cat is read against the shared default order, with the same rules as a category: the
		// few sessions counted so far are below the threshold, so nothing is suggested or offered.
		assert.match( noCatText, /Pages without a fixed category\. Categories without their own order use this order\. Saved category orders are kept\. The default order is shared by all languages\./ )
		assert.match( noCatText, /Not enough eligible sessions[\s\S]*At least 100 eligible sessions[\s\S]*No suggestion for this report\./, 'No cat suggests an order from too few sessions.' )
		assert.doesNotMatch( noCatText, /Apply suggested order|Restore configured order|Apply to default order/, 'No cat offers an order below the threshold, or a category action.' )
		assert.deepEqual( await admin.evaluate( `[ ...document.querySelector( '#xfacets-fu-report' ).parentElement.querySelectorAll( '.xkit-facet-usage__table thead th' ) ].map( ( th ) => th.innerText.trim().toLowerCase() )` ), [ 'facet', 'used', 'eligible', 'usage rate', 'current', 'suggested' ], 'No cat lacks its default-order positions.' )
		assert.deepEqual( await admin.evaluate( `[ document.querySelectorAll( '${ panel } [data-order="current"], ${ panel } [data-order="suggested"], ${ panel } [data-order="default-suggested"]' ).length, document.querySelectorAll( '${ panel } [data-order="default-current"]' ).length, document.querySelectorAll( '${ panel } [data-order="default-current"] button' ).length ]` ), [ 0, 1, 0 ], 'No cat shows a category order or pins.' )
		assert.match( await admin.evaluate( `document.querySelector( '${ panel } .xkit-facet-usage__actions a' ).href` ), /category_id=0/, 'The CSV link is not for No cat.' )
		assert.match( await csv(), /action=xfacets_facet_usage_export.*range=30/, 'No CSV export for the shown report.' )
		await admin.shot( 'popular-admin-no-cat' )

		// Enough sessions without a fixed category: Supplement form used most, then Brand. The
		// suggestion can be applied to the default order, which every language and every
		// category without its own order shares.
		const formId = Number( wpEval( '$f = get_option( "xft143_int_fixture" ); echo $f["form"]["id"];' ) )
		const facetIds = JSON.parse( wpEval( '$f = get_option( "xft143_int_fixture" ); echo wp_json_encode( array( "search" => $f["form"]["search"], "price" => $f["form"]["price"], "brand" => $f["form"]["brand"], "form" => $f["form"]["form"] ) );' ) )
		const sharedOrder = () => JSON.parse( wpEval( `echo wp_json_encode( array_map( static fn( $facet ) => (int) $facet->get_id(), array_values( xfacets_get_filter_form( ${ formId } )->get_facets() ) ) );` ) )
		const termOrders = () => wpEval( 'global $wpdb; echo md5( wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_key = %s ORDER BY term_id", XFacets_Facet_Order_Store::META_KEY ), ARRAY_A ) ) );' )
		const rendered = `[ ...document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ) ].map( ( el ) => Number( el.dataset.facetId ) )`
		const original = sharedOrder()
		const overrides = termOrders()
		assert.equal( wpEval( `$form = xfacets_get_filter_form( ${ formId } ); $rows = XFacets_Facet_Usage_Revision::rows_from_form( $form ); $events = array(); for ( $i = 0; $i < 150; $i++ ) { $shared = array( "key" => substr( hash( "sha256", "xft165-default|" . $i ), 0, 32 ), "available_facet_ids" => XFacets_Facet_Usage_Revision::available_facet_ids( $rows ), "lang" => xfacets_get_default_catalog_language(), "form_id" => ${ formId }, "category_id" => 0, "revision" => XFacets_Facet_Usage_Revision::revision( $rows ) ); $events[] = array( "type" => "visit" ) + $shared; foreach ( array( ${ facetIds.form } => 140, ${ facetIds.brand } => 100, ${ facetIds.price } => 10 ) as $facet => $count ) { if ( $i < $count ) { $events[] = array( "type" => "use", "facet_id" => $facet ) + $shared; } } } $ok = true; foreach ( array_chunk( $events, 20 ) as $batch ) { $ok = $ok && ! is_wp_error( ( new XFacets_Facet_Usage_Store() )->record( $batch, time(), XFacets_Facet_Usage_Context::secret() ) ); } echo $ok ? "seeded" : "failed";` ), 'seeded' )
		await admin.go( ADMIN )
		const applyDefault = `document.querySelector( '${ panel } [data-action="apply-default-order"]' )`
		await admin.waitFor( `!! ${ applyDefault } && ! ${ applyDefault }.disabled`, 'Apply to default order' )
		assert.equal( await admin.evaluate( `${ applyDefault }.innerText.trim()` ), 'Apply to default order' )
		assert.deepEqual( await admin.evaluate( `[ ...document.querySelectorAll( '${ panel } [data-order="default-suggested"] li' ) ].map( ( li ) => Number( li.dataset.facetId ) )` ), [ facetIds.search, facetIds.form, facetIds.brand, facetIds.price ], 'The No cat suggestion is not ranked by usage, with Search fixed.' )
		assert.equal( await admin.evaluate( `document.querySelectorAll( '${ panel } [data-order="default-current"] button, ${ panel } [data-order="current"]' ).length` ), 0, 'The default order offers pins or a category order.' )
		await admin.shot( 'popular-admin-no-cat-default-order' )
		await admin.evaluate( `${ applyDefault }.click()` )
		await admin.waitFor( `/applied to the default order/.test( document.querySelector( '${ panel }' ).innerText )`, 'the default-order notice' )
		const asked = await admin.evaluate( 'window.__confirms' )
		assert.equal( asked.length, 1 )
		assert.match( asked[ 0 ], /default order\?[\s\S]*in every language[\s\S]*Saved category orders are kept/, 'The confirmation does not state the shared scope.' )
		await admin.waitFor( `${ applyDefault } && ${ applyDefault }.disabled && /Suggested order applied/.test( ${ applyDefault }.innerText )`, 'the applied state' )
		const applied = sharedOrder()
		assert.deepEqual( applied.filter( ( id ) => Object.values( facetIds ).includes( id ) ), [ facetIds.search, facetIds.form, facetIds.brand, facetIds.price ], 'The default order of the form is not the applied suggestion.' )
		// The facet editor on the same page now shows the stored order, without a reload.
		assert.deepEqual(
			( await admin.evaluate( `[ ...document.querySelectorAll( '#xfacets-panel-facets [data-facet-id]' ) ].map( ( el ) => Number( el.dataset.facetId ) )` ) ).filter( ( id ) => Object.values( facetIds ).includes( id ) ),
			[ facetIds.search, facetIds.form, facetIds.brand, facetIds.price ],
			'The facet editor kept the order it loaded.'
		)
		assert.deepEqual( [ ...applied ].sort(), [ ...original ].sort(), 'Applying changed which facets the form has.' )
		assert.equal( termOrders(), overrides, 'Applying the default order changed a saved category order.' )
		// The storefront: a page without a category and a category without its own order follow
		// the new default; the category with a manual order keeps it.
		const viewer = await openTab( chrome, { anonymous: true, init: 'window.xfacets_facet_usage_consent = () => false;' } )
		tabs.push( viewer )
		const shown = async ( url ) => {
			await viewer.go( url )
			await viewer.waitFor( `document.querySelectorAll( '.xfacets-form-app [data-facet-id]' ).length >= 3`, 'the facet app' )
			return ( await viewer.evaluate( rendered ) ).filter( ( id ) => Object.values( facetIds ).includes( id ) )
		}
		const manual = JSON.parse( wpEval( `$f = get_option( "xft143_int_fixture" ); $s = new XFacets_Facet_Order_Store(); $out = array(); foreach ( array( "busy", "quiet" ) as $k ) { $e = $s->get( (int) $f["terms"][ $k ], ${ formId } ); $out[ $k ] = null !== $e && "manual" === $e["mode"]; } echo wp_json_encode( $out );` ) )
		assert.deepEqual( await shown( ORIGIN + '/?page_id=' + fixture.pages.shop ), [ facetIds.search, facetIds.form, facetIds.brand, facetIds.price ], 'A page without a category does not use the new default order.' )
		for ( const key of [ 'busy', 'quiet' ] ) {
			const order = await shown( shopUrl( key ) )
			if ( manual[ key ] ) assert.notDeepEqual( order, [ facetIds.search, facetIds.form, facetIds.brand, facetIds.price ], 'A category with its own order lost it: ' + key )
			else assert.deepEqual( order, [ facetIds.search, facetIds.form, facetIds.brand, facetIds.price ], 'A category without its own order does not follow the default: ' + key )
		}
		assert.ok( Object.values( manual ).includes( true ) && Object.values( manual ).includes( false ), 'The fixture does not have one category with its own order and one without: ' + JSON.stringify( manual ) )
		// Put the fixture's default order back through the editor's write path, and reload.
		assert.equal( wpEval( `echo true === xfacets_save_facets_order( ${ JSON.stringify( original ) }, ${ formId } ) ? "restored" : "failed";` ), 'restored' )
		assert.deepEqual( sharedOrder(), original )
		await admin.go( ADMIN )
		await admin.waitFor( `!! document.querySelector( '${ panel } [data-note="no-category"]' )`, 'the No cat report again' )

		// Choosing a category loads its report at once: there is no View report button.
		await admin.waitFor( `[ ...document.querySelector( '${ category }' ).options ].some( ( o ) => o.value === '${ busy }' )`, 'the busy category in the selector' )
		await admin.evaluate( pick( category, `o.value === '${ busy }'` ) )
		await admin.waitFor( `document.querySelector( '${ panel } [data-order="current"]' )`, 'the busy report' )
		assert.match( await heading(), new RegExp( '^Synthetic vitamins & supplements · ' + lang + '$' ) )
		assert.match( await admin.evaluate( `document.querySelector( '${ panel }' ).innerText` ), /These counts are provisional[\s\S]*today, which is still counting/, 'Today is not labelled provisional.' )
		assert.match( await csv(), new RegExp( 'range=30.*category_id=' + busy + '$' ), 'The CSV is not for the selected category.' )
		await admin.shot( 'popular-admin-report' )

		// The period keeps the selection, and the CSV follows both.
		const period = ( days ) => `[ ...document.querySelectorAll( '${ panel } .xkit-facet-usage__period button' ) ].find( ( b ) => /\\b${ days } days/.test( b.innerText ) )`
		await admin.evaluate( `${ period( 7 ) }.click()` )
		await admin.waitFor( `/range=7&/.test( document.querySelector( '${ panel } .xkit-facet-usage__actions a' )?.href || '' )`, 'the 7-day report' )
		assert.match( await csv(), new RegExp( 'range=7.*category_id=' + busy + '$' ), 'The period changed the selected category.' )
		assert.equal( await admin.evaluate( `document.querySelector( '${ category }' ).value` ), busy )

		// The view is in the URL: a refresh, or the copied link, opens the same report. Nothing
		// else in the URL changes, and no history entry is added.
		const viewUrl = await admin.evaluate( 'location.href' )
		assert.match( viewUrl, new RegExp( 'page=xfacets-filter-forms&tab=popular-facets.*xfacets_pf_category=' + busy + '&xfacets_pf_range=7$' ), 'The selection is not in the URL: ' + viewUrl )
		assert.doesNotMatch( viewUrl, /xfacets_pf_lang|[?&]lang=/, 'The default language is written to the URL.' )
		const marksBefore = wpEval( 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . XFacets_Facet_Usage_Store::marks_table() ) . "/" . (int) $wpdb->get_var( "SELECT COALESCE(SUM(count),0) FROM " . XFacets_Facet_Usage_Store::daily_table() ) . "/" . (int) wp_count_terms( array( "taxonomy" => "product_cat", "meta_key" => XFacets_Facet_Order_Store::META_KEY, "hide_empty" => false ) );' )
		await admin.go( viewUrl )
		await admin.waitFor( `document.querySelector( '${ panel } [data-order="current"]' )`, 'the restored report' )
		assert.deepEqual( await admin.evaluate( `[ document.querySelector( '${ category }' ).value, document.querySelector( '${ language }' ).value, document.querySelector( '${ panel } .xkit-facet-usage__period button[aria-pressed="true"]' ).innerText.trim() ]` ), [ busy, lang, 'Last 7 days' ], 'A refresh lost the view.' )
		assert.match( await heading(), /^Synthetic vitamins & supplements · / )
		assert.match( await csv(), new RegExp( 'range=7.*category_id=' + busy + '$' ), 'The restored CSV is for another report.' )
		// A link naming a category or period that does not exist selects nothing else.
		await admin.go( ADMIN + '&xfacets_pf_category=999999999&xfacets_pf_range=8&xfacets_pf_lang=zz' )
		await admin.waitFor( `!! document.querySelector( '${ panel } [data-note="no-category"]' )`, 'the default report for a bad link' )
		assert.deepEqual( await admin.evaluate( `[ document.querySelector( '${ category }' ).value, document.querySelector( '${ language }' ).value, /not available here/.test( document.querySelector( '${ panel }' ).innerText ), /xfacets_pf_/.test( location.search ) ]` ), [ '0', lang, true, false ], 'A bad link selected something or stayed in the URL.' )
		assert.equal( wpEval( 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . XFacets_Facet_Usage_Store::marks_table() ) . "/" . (int) $wpdb->get_var( "SELECT COALESCE(SUM(count),0) FROM " . XFacets_Facet_Usage_Store::daily_table() ) . "/" . (int) wp_count_terms( array( "taxonomy" => "product_cat", "meta_key" => XFacets_Facet_Order_Store::META_KEY, "hide_empty" => false ) );' ), marksBefore, 'Opening a link changed stored data.' )
		await admin.go( viewUrl )
		await admin.waitFor( `document.querySelector( '${ panel } [data-order="current"]' )`, 'the restored report again' )

		// Quick changes: the slower answer for the category left behind must not replace the
		// report of the newer selection. The busy report is delayed, then No cat is chosen.
		await admin.evaluate( `( () => { const real = window.fetch; window.fetch = ( url, init ) => { const slow = /xfacets_facet_usage_report/.test( String( init?.body ) ) && /category_id=${ busy }(&|$)/.test( String( init?.body ) ) && /range=30/.test( String( init?.body ) ); return slow ? new Promise( ( resolve ) => setTimeout( () => { window.__late = ( window.__late || 0 ) + 1; resolve( real( url, init ) ) }, 1200 ) ) : real( url, init ) } } )()` )
		await admin.evaluate( `${ period( 30 ) }.click(); ${ pick( category, `o.value === '0'` ) }` )
		await admin.waitFor( `!! document.querySelector( '${ panel } [data-note="no-category"]' )`, 'the No cat report after quick changes' )
		await admin.waitFor( 'window.__late >= 1', 'the delayed answer' )
		await sleep( 800 )
		assert.equal( await heading(), 'No cat · ' + lang, 'A stale answer replaced the newer selection.' )
		assert.equal( await admin.evaluate( `document.querySelectorAll( '${ panel } [data-order="current"]' ).length` ), 0, 'A stale category report is shown under No cat.' )
		assert.match( await csv(), /range=30.*category_id=0$/, 'The CSV follows a stale answer.' )

		// Back to the busy category for the rest of this step.
		await admin.evaluate( pick( category, `o.value === '${ busy }'` ) )
		await admin.waitFor( `document.querySelector( '${ panel } [data-order="current"]' )`, 'the busy report again' )

		// Keyboard: Space on the focused checkbox turns collection off, without a dialog.
		await admin.evaluate( `${ checkbox }.focus()` )
		await admin.key( ' ', 'Space', 32 )
		await admin.waitFor( `/collection is off/.test( document.querySelector( '${ panel }' ).innerText )`, 'the off notice' )
		assert.deepEqual( [ state().enabled, state().readable ], [ false, true ] )
		assert.equal( await admin.evaluate( `${ checkbox }.checked` ), false )
		assert.equal( ( await admin.evaluate( 'window.__confirms' ) ).length, 0, 'Turning collection off must not need a confirmation.' )
		await admin.waitFor( `!! document.querySelector( '${ panel } [data-order="current"]' )`, 'the stored report with collection off' )
		assert.equal( await admin.evaluate( `document.querySelector( '${ category }' ).value` ), busy, 'Turning collection off changed the selection.' )

		// Turning it on asks once, stating the cookie and where the data stays.
		await admin.evaluate( `${ checkbox }.click()` )
		await admin.waitFor( `/collection is on/.test( document.querySelector( '${ panel }' ).innerText )`, 'the on notice' )
		const confirms = await admin.evaluate( 'window.__confirms' )
		assert.equal( confirms.length, 1 )
		assert.match( confirms[ 0 ], /xfacets_pf_session[\s\S]*You manage cookie consent on your site\./ )
		assert.equal( state().enabled, true )
		assert.equal( await admin.evaluate( `${ checkbox }.checked` ), true )
		// The switch and the order actions stored themselves through their own endpoints: the
		// editor's form save and shared-order write were never sent from this step.
		assert.deepEqual(
			admin.requests.slice( requestsAtStart ).filter( ( request ) => /(^|&)action=(xfacets-edit-filter-form|xfacets_update_facets_order)(&|$)/.test( request.body ) ).length,
			0,
			'A report action went through the editor\'s save.'
		)

		// Delete: one confirmation, then the tables are empty and the report says so.
		await admin.evaluate( `document.querySelector( '${ panel } [data-action="delete-usage"]' ).click()` )
		await admin.waitFor( `/data is deleted/.test( document.querySelector( '${ panel }' ).innerText )`, 'the delete notice' )
		assert.equal( ( await admin.evaluate( 'window.__confirms' ) ).length, 2 )
		assert.equal( wpEval( 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . XFacets_Facet_Usage_Store::marks_table() );' ), '0' )
		await admin.waitFor( `/No measured data/.test( document.querySelector( '${ panel }' ).innerText )`, 'the empty report' )
		assert.equal( await admin.evaluate( `document.querySelector( '${ category }' ).value` ), busy, 'Deleting moved the selection.' )
		// With nothing measured anywhere, No cat still opens, empty, in the default language.
		await admin.evaluate( pick( category, `o.value === '0'` ) )
		await admin.waitFor( `/No eligible sessions in this period\./.test( document.querySelector( '${ panel }' ).innerText )`, 'the empty No cat report' )
		assert.deepEqual( [ await heading(), await csv() ], [ 'No cat · ' + lang, '' ], 'The empty No cat report is not shown plainly, or exports.' )
		await admin.go( ADMIN )
		await admin.waitFor( `/No eligible sessions in this period\./.test( document.querySelector( '${ panel }' ).innerText )`, 'the empty No cat report on a fresh load' )
		assert.deepEqual( await admin.evaluate( `[ document.querySelector( '${ category }' ).value, document.querySelector( '${ language }' ).value ]` ), [ '0', lang ], 'An empty site does not open on No cat.' )
		assert.deepEqual( [ admin.exceptions, admin.warnings.filter( ( line ) => /vue|xfacets/i.test( line ) ) ], [ [], [] ], 'The tab raised errors or warnings.' )
		await admin.shot( 'popular-admin-deleted' )

		// The old place no longer has the tab.
		await admin.go( ORIGIN + '/wp-admin/admin.php?page=xfacets-elastic-server&tab=facet-usage' )
		await sleep( 800 )
		assert.equal( await admin.evaluate( `!! document.querySelector( '#xfacets-es-tab-facet-usage' )` ), false )
	} )

	await step( 'nothing left the site', async () => {
		assert.equal( gatewayCalls(), gatewayBefore, 'A facet-usage request reached the gateway.' )
		assert.equal( gatewayCalls(), '0' )
		// Storefront visitors only: wp-admin itself loads avatars from another host.
		const hosts = new Set( tabs.filter( ( tab ) => tab !== admin ).flatMap( ( tab ) => tab.requests ).filter( ( request ) => /^https?:/.test( request.url ) ).map( ( request ) => new URL( request.url ).host ) )
		assert.deepEqual( [ ...hosts ], [ HOST ], 'A page contacted another host.' )
	} )

	await step( 'no script errors', async () => {
		assert.deepEqual( tabs.flatMap( ( tab ) => tab.exceptions ), [] )
	} )
} finally {
	await chrome.close()
}

console.log( failures ? failures + ' failure(s)' : 'All Popular Facets browser scenarios passed.' )
process.exitCode = failures ? 1 : 0

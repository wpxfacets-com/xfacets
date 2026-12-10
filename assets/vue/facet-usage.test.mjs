// XFT-142 browser instrumentation: replays the XFT-140 client fixtures C01–C13 against the real
// session/classifier/transport modules, then the failure modes and the store integration.
// Since XFT-164 the session is a first-party cookie: one random value per session, hashed with
// the context on the server, so a fixture's per-context visit key is (session value, context).
// Run: node --test assets/vue/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'
import { createHash } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { createPageTracker, SOURCES } from './src/facet-usage/classifier.js'
import { COOKIE_NAME, consentState, cookieJar, createSession, hasConsent, LIMITS, STORAGE_KEY } from './src/facet-usage/session.js'
import { createTransport, MAX_BATCH } from './src/facet-usage/transport.js'

const FIXTURES_SHA256 = '238992a459f09260fd61067ea4f2c847319b1a6366b697b7c63d3713a7842966'
const raw = readFileSync( new URL( '../../tests/fixtures/facet-usage-v1.json', import.meta.url ) )
assert.equal( createHash( 'sha256' ).update( raw ).digest( 'hex' ), FIXTURES_SHA256, 'The fixtures differ from the XFT-140 source of truth.' )
const fixtures = JSON.parse( raw )
const REV = fixtures.revision.golden_84
const expand = ( value ) => JSON.parse( JSON.stringify( value ).replace( /\{rev:84\}/g, REV ) )

const ENDPOINT = 'https://shop.test/wp-json/xfacets/v1/facet-usage/events'

function makeStorage() {
	const map = new Map()
	const log = { get: 0, set: 0, remove: 0 }
	return {
		map,
		log,
		getItem( key ) { log.get++; return map.has( key ) ? map.get( key ) : null },
		setItem( key, value ) { log.set++; map.set( key, String( value ) ) },
		removeItem( key ) { log.remove++; map.delete( key ) },
	}
}

let byteCounter = 0
const fakeRandom = ( bytes ) => {
	byteCounter++
	for ( let i = 0; i < bytes.length; i++ ) bytes[ i ] = ( byteCounter * 7 + i ) & 0xff
	return bytes
}

/** `document.cookie` of one browser profile: honours Max-Age against `Date.now()`. */
function makeCookies( { blocked = false } = {} ) {
	const jar = new Map()
	return {
		jar,
		writes: [],
		get cookie() {
			return [ ...jar ].filter( ( [ , c ] ) => c.expires > Date.now() ).map( ( [ name, c ] ) => name + '=' + c.value ).join( '; ' )
		},
		set cookie( text ) {
			this.writes.push( text )
			if ( blocked ) return
			const [ pair, ...attributes ] = text.split( ';' ).map( ( part ) => part.trim() )
			const name = pair.slice( 0, pair.indexOf( '=' ) )
			const maxAge = Number( ( attributes.find( ( a ) => a.startsWith( 'Max-Age=' ) ) || 'Max-Age=1e9' ).slice( 8 ) )
			if ( maxAge <= 0 ) jar.delete( name )
			else jar.set( name, { value: pair.slice( pair.indexOf( '=' ) + 1 ), expires: Date.now() + maxAge * 1000 } )
		},
	}
}

/** A browser window with only what the modules touch. */
function makeWindow( { consent = true, storage = makeStorage(), cookies = makeCookies(), storageAvailable = true, crypto = true, webdriver = false, fetch, beacon, bootstrap = null, consentApi, consentType } = {} ) {
	const listeners = {}
	const docListeners = {}
	const win = {
		xfacets_search_data: { facet_usage: bootstrap },
		location: { protocol: 'https:' },
		navigator: { webdriver, sendBeacon: beacon },
		crypto: crypto ? { getRandomValues: fakeRandom } : undefined,
		fetch,
		setTimeout: () => 0,
		addEventListener: ( name, cb ) => { ( listeners[ name ] = listeners[ name ] || [] ).push( cb ) },
		document: {
			visibilityState: 'visible',
			get cookie() { return cookies.cookie },
			set cookie( text ) { cookies.cookie = text },
			addEventListener: ( name, cb ) => { ( docListeners[ name ] = docListeners[ name ] || [] ).push( cb ) },
		},
		cookies,
		fire: ( name ) => ( listeners[ name ] || [] ).forEach( ( cb ) => cb() ),
		fireDocument: ( name ) => ( docListeners[ name ] || [] ).forEach( ( cb ) => cb() ),
	}
	Object.defineProperty( win, 'sessionStorage', {
		get() {
			if ( ! storageAvailable ) throw new Error( 'SecurityError: storage is blocked' )
			return storage
		},
	} )
	if ( consentApi ) {
		win.wp_has_consent = consentApi
		win.consent_api = { consent_type: consentType, cookie_prefix: 'wp_consent' }
	} else if ( consent ) {
		win.xfacets_facet_usage_consent = true
	} else {
		// The frozen fixtures' "no consent" is, since collection no longer waits for a signal,
		// a site integration that refuses this visitor.
		win.xfacets_facet_usage_consent = false
	}
	return win
}

const bootstrapFor = ( context, facetIds ) => ( context
	? { context, token: 'token-for|' + context, endpoint: ENDPOINT, facet_ids: facetIds }
	: null )

/** Run one C fixture through `createPageTracker()`; events are read back from the outbox. */
function replay( fixture ) {
	const originalNow = Date.now
	let clock = 0
	Date.now = () => clock
	const storage = makeStorage()
	const cookies = makeCookies()
	const fetches = []
	const pendingFetch = ( url, init ) => {
		fetches.push( { url, init } )
		return new Promise( () => {} ) // never settles: the outbox keeps every event for inspection
	}
	const labels = new Map()
	const keys = [ ...fixture.keys ]
	const events = []
	let seen = 0
	let sid = null
	const collect = () => {
		const record = storage.map.get( STORAGE_KEY )
		if ( ! record ) return
		const parsed = JSON.parse( record )
		const queue = parsed.queue
		if ( parsed.sid !== sid ) {
			// A new cookie session starts a new tab record and outbox.
			sid = parsed.sid
			seen = 0
		}
		for ( const event of queue.slice( seen ) ) {
			const visit = event.key + '|' + event.token
			if ( ! labels.has( visit ) ) labels.set( visit, keys.shift() )
			const shaped = { type: event.type, vk: labels.get( visit ), context: event.token.replace( 'token-for|', '' ) }
			if ( 'use' === event.type ) shaped.facet = event.facet_id
			shaped.at = new Date( clock ).toISOString()
			events.push( shaped )
		}
		seen = queue.length
	}

	try {
		let tracker = null
		let seq = 0
		for ( const step of fixture.steps ) {
			clock = Date.parse( step.at )
			if ( 'load' === step.op ) {
				const win = makeWindow( {
					consent: fixture.consent ?? true,
					storage,
					cookies,
					storageAvailable: fixture.storage_available ?? true,
					crypto: fixture.crypto_available ?? true,
					webdriver: fixture.webdriver ?? false,
					fetch: pendingFetch,
					bootstrap: bootstrapFor( step.context, step.rankable || [] ),
				} )
				tracker = createPageTracker( win )
				tracker.hydrated()
				seq = 0
			} else if ( 'commit' === step.op ) {
				tracker.commit( ++seq, step.source, step.facet )
			} else {
				tracker.response( step.seq, step.ok, step.context ?? null )
			}
			collect()
		}
	} finally {
		Date.now = originalNow
	}
	return { events, storage, fetches }
}

for ( const fixture of fixtures.client ) {
	test( fixture.id, () => {
		const { events, storage, fetches } = replay( expand( fixture ) )
		assert.deepEqual( events, expand( fixture.expect ) )
		if ( ! fixture.expect.length ) {
			assert.equal( fetches.length, 0, 'An ineligible or refused page sent a request.' )
		}
		if ( false === fixture.consent ) {
			assert.deepEqual( storage.log, { get: 0, set: 0, remove: 0 }, 'A refused visitor must mean no storage access at all.' )
		}

	} )
}

test( 'the merchant switch alone starts collection: no consent tool, hook or cookie is needed', () => {
	const posts = []
	const context = 'en|84|21|' + REV
	const win = makeWindow( { fetch: ( url, init ) => { posts.push( JSON.parse( init.body ).events ); return new Promise( () => {} ) }, bootstrap: bootstrapFor( context, [ 111 ] ) } )
	delete win.xfacets_facet_usage_consent
	assert.equal( consentState( win ), 'allow' )
	const tracker = createPageTracker( win )
	tracker.hydrated()
	tracker.commit( 1, SOURCES.MANUAL, 111 )
	tracker.response( 1, true, context )
	assert.deepEqual( posts.flat().map( ( e ) => e.type ), [ 'visit' ], 'The eligible visit was not sent at once.' )
	assert.equal( win.cookies.jar.has( COOKIE_NAME ), true, 'No session cookie was set.' )
	assert.deepEqual( JSON.parse( win.sessionStorage.map.get( STORAGE_KEY ) ).queue.map( ( e ) => e.type ), [ 'visit', 'use' ] )
} )

test( 'a refusal, automation or a missing capability collects nothing', () => {
	const cases = [
		{ webdriver: true },
		{ crypto: false },
		{ cookies: makeCookies( { blocked: true } ) }, // the browser refuses the cookie
		{ hook: false }, // the site's integration refuses
		{ hook: () => false },
		{ hook: () => { throw new Error( 'consent tool broke' ) } }, // present and broken is not bypassed
		{ consentApi: ( category ) => 'statistics' !== category, hook: true }, // the WP Consent API refuses; it wins over the hook
	]
	for ( const { hook, ...options } of cases ) {
		const storage = makeStorage()
		const calls = []
		const win = makeWindow( { storage, fetch: ( ...args ) => { calls.push( args ); return new Promise( () => {} ) }, bootstrap: bootstrapFor( 'en|84|21|' + REV, [ 111 ] ), ...options } )
		if ( undefined !== hook ) win.xfacets_facet_usage_consent = hook
		const tracker = createPageTracker( win )
		tracker.hydrated()
		tracker.commit( 1, SOURCES.MANUAL, 111 )
		tracker.response( 1, true, 'en|84|21|' + REV )
		const label = JSON.stringify( Object.keys( options ) ) + ' ' + String( hook )
		assert.equal( storage.log.set, 0, label + ' wrote storage' )
		assert.equal( calls.length, 0, label + ' sent a request' )
		assert.equal( win.cookies.jar.has( COOKIE_NAME ), false, label + ' set the cookie' )
	}
} )

test( 'consent integrations: the WP Consent API answers by its own policy; a site hook can only refuse', () => {
	// The API's native answer is the answer, whatever region or consent type it stands for:
	// no consent tool configured, an opt-out region without a choice, or an explicit allow.
	assert.equal( consentState( makeWindow( { consentApi: () => true } ) ), 'allow', 'the API allows' )
	assert.equal( consentState( makeWindow( { consentApi: () => true, consentType: 'optout' } ) ), 'allow' )
	assert.equal( consentState( makeWindow( { consentApi: () => false, consentType: 'optin' } ) ), 'deny', 'the API refuses' )
	assert.equal( consentState( makeWindow( { consentApi: () => 'yes' } ) ), 'deny', 'only a boolean true from the API allows' )
	const api = makeWindow( { consentApi: ( category ) => 'statistics' === category } )
	assert.equal( hasConsent( api ), true, 'the API is asked about statistics' )

	// Known to be active (the page says so) but its script has not loaded: wait, do not guess.
	const loading = makeWindow( { bootstrap: { ...bootstrapFor( 'en|84|21|' + REV, [ 111 ] ), consent_api: true } } )
	assert.equal( consentState( loading ), 'wait' )
	assert.equal( hasConsent( loading ), false )

	// Without the API: nothing configured allows; only an explicit false refuses.
	const plain = makeWindow( {} )
	for ( const [ hook, expected ] of [ [ undefined, 'allow' ], [ true, 'allow' ], [ null, 'allow' ], [ 'no', 'allow' ], [ 0, 'allow' ], [ false, 'deny' ], [ () => false, 'deny' ], [ () => true, 'allow' ] ] ) {
		plain.xfacets_facet_usage_consent = hook
		assert.equal( consentState( plain ), expected, 'hook ' + String( hook ) )
	}
	plain.xfacets_facet_usage_consent = undefined
	plain.wp = { hooks: { applyFilters: ( name, value ) => ( 'xfacets_facet_usage_consent' === name ? false : value ) } }
	assert.equal( consentState( plain ), 'deny', 'a wp.hooks filter returning false refuses' )
	plain.wp = { hooks: { applyFilters: ( name, value ) => value } }
	assert.equal( consentState( plain ), 'allow', 'an unused wp.hooks filter changes nothing' )
} )

test( 'a site with the WP Consent API waits for it to load, and keeps an existing session meanwhile', () => {
	const posts = []
	const context = 'en|84|21|' + REV
	const win = makeWindow( { fetch: ( url, init ) => { posts.push( JSON.parse( init.body ) ); return new Promise( () => {} ) }, bootstrap: { ...bootstrapFor( context, [ 111 ] ), consent_api: true } } )
	delete win.xfacets_facet_usage_consent
	// A session from an earlier page of this visit.
	win.document.cookie = COOKIE_NAME + '=1.' + Math.floor( Date.now() / 1000 ) + '.' + 'ab'.repeat( 16 ) + '; Max-Age=1800'
	const tracker = createPageTracker( win )
	tracker.hydrated()
	assert.equal( posts.length, 0, 'The collector did not wait for the API.' )
	assert.equal( win.cookies.jar.has( COOKIE_NAME ), true, 'A loading integration ended the session as if it had refused.' )

	// The API loads and allows: collection starts, in the same session.
	win.wp_has_consent = () => true
	win.fire( 'load' )
	assert.equal( posts.length, 1 )
	assert.deepEqual( [ posts[ 0 ].events[ 0 ].type, posts[ 0 ].events[ 0 ].key ], [ 'visit', 'ab'.repeat( 16 ) ] )
} )

test( 'mixed integrations: each one present is a veto, and none can overrule another', () => {
	const context = 'en|84|21|' + REV
	const cookie = () => COOKIE_NAME + '=1.' + Math.floor( Date.now() / 1000 ) + '.' + 'ab'.repeat( 16 ) + '; Max-Age=1800'
	const run = ( options, hook ) => {
		const posts = []
		const win = makeWindow( { fetch: ( url, init ) => { posts.push( JSON.parse( init.body ) ); return new Promise( () => {} ) }, bootstrap: { ...bootstrapFor( context, [ 111 ] ), consent_api: true }, ...options } )
		win.xfacets_facet_usage_consent = hook
		win.document.cookie = cookie() // a session from an earlier page
		createPageTracker( win ).hydrated()
		return { state: consentState( win ), posts: posts.length, cookie: win.cookies.jar.has( COOKIE_NAME ) }
	}
	// The API allows, the site's own tool refuses: refused, and the earlier session is ended.
	assert.deepEqual( run( { consentApi: () => true }, false ), { state: 'deny', posts: 0, cookie: false } )
	assert.deepEqual( run( { consentApi: () => true }, () => false ), { state: 'deny', posts: 0, cookie: false } )
	// The API refuses, the site's own tool allows: still refused.
	assert.deepEqual( run( { consentApi: () => false, consentType: 'optin' }, true ), { state: 'deny', posts: 0, cookie: false } )
	// The API is still loading and the site's own tool refuses: refused and cleaned up now,
	// without waiting for the API.
	assert.deepEqual( run( {}, false ), { state: 'deny', posts: 0, cookie: false } )
	// The API is still loading and nothing refuses: wait, and keep the session.
	assert.deepEqual( run( {}, undefined ), { state: 'wait', posts: 0, cookie: true } )
	// Both allow: counted.
	assert.deepEqual( run( { consentApi: () => true }, true ), { state: 'allow', posts: 1, cookie: true } )
	// A wp.hooks veto counts the same next to an allowing API.
	const hooked = makeWindow( { consentApi: () => true } )
	hooked.xfacets_facet_usage_consent = undefined
	hooked.wp = { hooks: { applyFilters: ( name, value ) => ( 'xfacets_facet_usage_consent' === name ? false : value ) } }
	assert.equal( consentState( hooked ), 'deny' )
} )

test( 'a site whose loaded WP Consent API refuses ends an earlier session', () => {
	const win = makeWindow( { consentApi: () => false, consentType: 'optin', fetch: () => new Promise( () => {} ), bootstrap: { ...bootstrapFor( 'en|84|21|' + REV, [ 111 ] ), consent_api: true } } )
	win.document.cookie = COOKIE_NAME + '=1.' + Math.floor( Date.now() / 1000 ) + '.' + 'ab'.repeat( 16 ) + '; Max-Age=1800'
	createPageTracker( win ).hydrated()
	assert.equal( win.cookies.jar.has( COOKIE_NAME ), false, 'A refused visitor kept the session cookie.' )
} )

test( 'the session cookie is first-party, host-only, Lax, Secure on HTTPS and renewed for 30 minutes', () => {
	const originalNow = Date.now
	Date.now = () => 1000000
	try {
		const win = makeWindow( { fetch: () => new Promise( () => {} ), bootstrap: bootstrapFor( 'en|84|21|' + REV, [ 111 ] ) } )
		createPageTracker( win ).hydrated()
		assert.match( win.cookies.writes[0], /^xfacets_pf_session=1\.1000\.[a-f0-9]{32}; Path=\/; Max-Age=1800; SameSite=Lax; Secure$/ )
		assert.equal( /Domain=/i.test( win.cookies.writes[0] ), false )
		const plain = makeWindow( {} )
		plain.location.protocol = 'http:'
		cookieJar( plain ).set( 'x', 5 )
		assert.equal( plain.cookies.writes[0], 'xfacets_pf_session=x; Path=/; Max-Age=5; SameSite=Lax' )
	} finally {
		Date.now = originalNow
	}
} )

test( 'two tabs share the cookie session; a withdrawal in one tab ends the other without resending', async () => {
	const cookies = makeCookies()
	const context = 'en|84|21|' + REV
	let allowed = true
	const tab = () => {
		const posts = []
		const win = makeWindow( { cookies, consent: false, fetch: ( url, init ) => { posts.push( JSON.parse( init.body ).events ); return new Promise( () => {} ) }, bootstrap: bootstrapFor( context, [ 111, 222 ] ) } )
		win.xfacets_facet_usage_consent = () => allowed
		const tracker = createPageTracker( win )
		tracker.hydrated()
		return { win, tracker, posts }
	}
	const one = tab()
	const two = tab()
	assert.equal( one.posts[0][0].key, two.posts[0][0].key, 'Both tabs report the same session value; the server counts the visit once.' )
	const before = one.posts[0][0].key

	// Tab two withdraws: its cookie and record go. Tab one still holds an unsent outbox.
	allowed = false
	two.win.fireDocument( 'xfacets_facet_usage_consent_change' )
	assert.equal( cookies.jar.has( COOKIE_NAME ), false )
	one.tracker.commit( 1, SOURCES.MANUAL, 111 )
	one.tracker.response( 1, true, context )
	assert.equal( one.posts.length, 1, 'Tab one sends nothing after the withdrawal.' )
	assert.equal( one.win.sessionStorage.map.has( STORAGE_KEY ), false, 'Tab one dropped its record and outbox.' )
	assert.equal( cookies.jar.has( COOKIE_NAME ), false, 'No cookie is recreated without consent.' )

	// Consent again: a new session, and nothing of the withdrawn one is resent.
	allowed = true
	const three = tab()
	assert.notEqual( three.posts[0][0].key, before )
	assert.deepEqual( three.posts[0].map( ( e ) => e.type ), [ 'visit' ] )
	two.win.fireDocument( 'xfacets_facet_usage_consent_change' )
	assert.equal( two.posts.flat().every( ( e ) => e.key === before || e.key === three.posts[0][0].key ), true )
	assert.equal( two.posts.flat().filter( ( e ) => e.key === before ).length, 1, 'The revoked visit is never sent again.' )
} )

test( 'a cookie deleted or rotated elsewhere discards the tab outbox; 403 ends the session', async () => {
	let now = 0
	const cookies = makeCookies()
	const originalNow = Date.now
	Date.now = () => now
	try {
		const storage = makeStorage()
		const jar = cookieJar( { document: cookies, location: { protocol: 'https:' } } )
		const session = createSession( { storage, cookies: jar, random: fakeRandom, now: () => now } )
		session.visit( 'c', 't' )
		session.use( 'c', 't', [ 111 ] )
		assert.equal( session.queue().length, 2 )
		jar.remove()
		assert.equal( session.queue().length, 0, 'No cookie: nothing may be sent.' )
		assert.equal( storage.map.has( STORAGE_KEY ), false )

		const again = session.use( 'c', 't', [ 111 ] )
		assert.deepEqual( again.map( ( e ) => e.type ), [ 'visit', 'use' ], 'A new session reports its own visit and use.' )
		now = LIMITS.idleMs + 1000 // idle expiry: the browser drops the cookie
		assert.equal( session.queue().length, 0 )

		session.visit( 'c', 't' )
		const settle = () => new Promise( ( resolve ) => setImmediate( resolve ) )
		let refused = 0
		const transport = createTransport( { endpoint: ENDPOINT, session, win: { navigator: {}, fetch: async () => ( { status: 403 } ) }, onRefused: () => { refused++; session.clear() } } )
		transport.flush()
		await settle()
		assert.equal( refused, 1 )
		assert.equal( cookies.jar.has( COOKIE_NAME ), false, 'A site that stopped collecting ends the session cookie.' )
		assert.equal( session.queue().length, 0 )
	} finally {
		Date.now = originalNow
	}
} )

test( 'the WP Consent API: a refusal stops and clears, a later permission starts a fresh session', () => {
	let allowed = false
	const storage = makeStorage()
	const posts = []
	const win = makeWindow( { storage, consentApi: () => allowed, consentType: 'optin', fetch: ( url, init ) => { posts.push( JSON.parse( init.body ) ); return new Promise( () => {} ) }, bootstrap: bootstrapFor( 'en|84|21|' + REV, [ 111 ] ) } )
	const tracker = createPageTracker( win )
	tracker.hydrated()
	assert.equal( storage.log.set + storage.log.get, 0 )
	assert.equal( posts.length, 0 )

	allowed = true
	win.fireDocument( 'wp_listen_for_consent_change' )
	assert.equal( posts.length, 1, 'The hydrated page should count its visit once the API allows.' )
	assert.equal( posts[0].events[0].type, 'visit' )
	assert.equal( win.cookies.jar.has( COOKIE_NAME ), true )
	const first = posts[0].events[0].key

	allowed = false
	win.fireDocument( 'wp_listen_for_consent_change' )
	assert.equal( storage.map.has( STORAGE_KEY ), false, 'A refusal must clear the tab record and its unsent events.' )
	assert.equal( win.cookies.jar.has( COOKIE_NAME ), false, 'A refusal must remove the session cookie.' )
	tracker.commit( 1, SOURCES.MANUAL, 111 )
	tracker.response( 1, true, 'en|84|21|' + REV )
	assert.equal( storage.map.has( STORAGE_KEY ), false )
	assert.equal( posts.length, 1, 'Something was sent after the refusal.' )

	allowed = true
	win.fireDocument( 'wp_listen_for_consent_change' )
	assert.equal( posts.length, 2 )
	assert.notEqual( posts[1].events[0].key, first, 'The refused session came back.' )
	assert.deepEqual( posts[1].events.map( ( e ) => e.type ), [ 'visit' ], 'An event of the refused session was sent again.' )
} )

test( 'a storage write failure turns collection off without throwing into filtering', () => {
	const storage = makeStorage()
	storage.setItem = () => { throw new Error( 'QuotaExceededError' ) }
	const calls = []
	const win = makeWindow( { storage, fetch: ( ...args ) => { calls.push( args ); return new Promise( () => {} ) }, bootstrap: bootstrapFor( 'en|84|21|' + REV, [ 111 ] ) } )
	const tracker = createPageTracker( win )
	assert.doesNotThrow( () => {
		tracker.hydrated()
		tracker.commit( 1, SOURCES.MANUAL, 111 )
		tracker.response( 1, true, 'en|84|21|' + REV )
	} )
	assert.equal( calls.length, 0 )
} )

test( 'session: 4-hour absolute lifetime, 20 contexts, 128-bit keys, and deduplicated uses', () => {
	let now = 0
	const originalNow = Date.now
	Date.now = () => now
	test.after?.( () => { Date.now = originalNow } )
	const storage = makeStorage()
	const cookies = makeCookies()
	const session = createSession( { storage, cookies: cookieJar( { document: cookies, location: { protocol: 'https:' } } ), random: fakeRandom, now: () => now } )
	const first = session.visit( 'c0', 't0' )[0]
	assert.match( first.key, /^[a-f0-9]{32}$/ )
	assert.equal( session.visit( 'c0', 't0' ).length, 0, 'A visit counts once per session and context.' )
	assert.equal( session.use( 'c0', 't0', [ 111 ] ).length, 1 )
	assert.equal( session.use( 'c0', 't0', [ 111 ] ).length, 0, 'A use counts once per facet.' )

	for ( let i = 1; i <= LIMITS.maxContexts; i++ ) session.visit( 'c' + i, 't' + i )
	const record = JSON.parse( storage.map.get( STORAGE_KEY ) )
	assert.equal( record.contexts.length, LIMITS.maxContexts )
	assert.equal( record.contexts.some( ( entry ) => 'c0' === entry.c ), false, 'The oldest context is evicted.' )

	// Active every 20 minutes, the session still ends after 4 hours.
	for ( now = 20 * 60 * 1000; now < LIMITS.maxMs; now += 20 * 60 * 1000 ) assert.equal( session.visit( 'c1', 't1' ).length, 0 )
	now = LIMITS.maxMs + 60 * 1000
	const renewed = session.visit( 'c1', 't1' )
	assert.equal( renewed.length, 1, 'After 4 hours the same context is a new visit.' )
	assert.notEqual( renewed[0].key, record.sid, 'A new session gets a new value.' )
	assert.equal( JSON.parse( storage.map.get( STORAGE_KEY ) ).contexts.length, 1, 'The new session starts a new tab record.' )
	Date.now = originalNow
} )

test( 'transport: batches of at most 20, same-origin text/plain, identical retries, final 4xx', async () => {
	const storage = makeStorage()
	const session = createSession( { storage, cookies: cookieJar( { document: makeCookies(), location: { protocol: 'https:' } } ), random: fakeRandom, now: () => 1 } )
	for ( let i = 0; i < 45; i++ ) session.visit( 'ctx' + ( i % 20 ) + '-' + i, 'tok' + i )
	const outcomes = [ 'network', 503, 202, 202, 400 ]
	const sent = []
	const timers = []
	const win = {
		setTimeout: ( cb, delay ) => { timers.push( { cb, delay } ); return timers.length },
		navigator: {},
		fetch: async ( url, init ) => {
			sent.push( { url, init, events: JSON.parse( init.body ).events } )
			const outcome = outcomes.shift()
			if ( 'network' === outcome ) throw new TypeError( 'Failed to fetch' )
			return { status: outcome }
		},
	}
	const transport = createTransport( { endpoint: ENDPOINT, session, win } )
	const settle = () => new Promise( ( resolve ) => setImmediate( resolve ) )

	transport.flush()
	await settle()
	assert.equal( sent.length, 1 )
	assert.equal( sent[0].events.length, MAX_BATCH )
	assert.equal( sent[0].init.credentials, 'same-origin' )
	assert.equal( sent[0].init.keepalive, true )
	assert.equal( sent[0].init.headers['Content-Type'], 'text/plain;charset=UTF-8' )
	assert.equal( session.queue().length, 45, 'A network failure keeps every event.' )
	assert.equal( timers.length, 1, 'A failure schedules one bounded retry.' )

	timers.shift().cb() // retry → 503, still kept
	await settle()
	assert.deepEqual( sent[1].events, sent[0].events, 'A retry resends the identical keys.' )
	assert.equal( session.queue().length, 45 )

	timers.shift().cb() // retry → 202, then the next batches: 202, 400
	for ( let i = 0; i < 5; i++ ) await settle()
	assert.deepEqual( sent.map( ( s ) => s.events.length ), [ 20, 20, 20, 20, 5 ] )
	assert.equal( session.queue().length, 0, 'Accepted and refused (4xx) batches both leave the outbox.' )
} )

test( 'transport: the unload flush uses sendBeacon and never throws', () => {
	const storage = makeStorage()
	const session = createSession( { storage, cookies: cookieJar( { document: makeCookies(), location: { protocol: 'https:' } } ), random: fakeRandom, now: () => 1 } )
	session.visit( 'c', 'tok' )
	const beacons = []
	const transport = createTransport( { endpoint: ENDPOINT, session, win: { navigator: { sendBeacon: ( url, body ) => { beacons.push( { url, body } ); return true } }, fetch: () => { throw new Error( 'fetch must not be used on unload' ) } } } )
	transport.flush( { unload: true } )
	assert.equal( beacons.length, 1 )
	assert.equal( JSON.parse( beacons[0].body ).events[0].type, 'visit' )
	assert.equal( session.queue().length, 0 )

	session.visit( 'd', 'tok' )
	const broken = createTransport( { endpoint: ENDPOINT, session, win: { navigator: { sendBeacon: () => { throw new Error( 'boom' ) } } } } )
	assert.doesNotThrow( () => broken.flush( { unload: true } ) )
	assert.equal( session.queue().length, 1, 'An undelivered batch stays queued.' )
} )

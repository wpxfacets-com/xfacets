// Popular Facets session (XFT-164): one first-party cookie plus a per-tab record.
//
// The session is the cookie `xfacets_pf_session` = `1.<started unix seconds>.<32 hex>`. It is
// host-only, `Path=/`, `SameSite=Lax`, `Secure` on HTTPS, set by this script only, renewed for
// 30 minutes on every eligible page view or accepted filter use, and never kept past 4 hours.
// One browser profile is one session, shared by its tabs; it is a browser session, never a
// person. The server receives the random value and stores only a keyed hash of it.
//
// The tab record in `sessionStorage` is bookkeeping for that cookie: which contexts and facets
// this tab already reported, and the outbox of unsent events. It belongs to exactly one cookie
// value. When the cookie is gone, expired or different (another tab withdrew consent, or the
// session rotated) the record and its outbox are discarded, so nothing collected under a
// withdrawn or ended session is ever sent later.
//
// Nothing in this module runs before `collectionAllowed()` is true, so a visitor a consent
// integration refuses gets no cookie, no storage access and no request at all.

export const STORAGE_KEY = 'xfacets_facet_usage_v2'
export const LEGACY_STORAGE_KEY = 'xfacets_facet_usage_v1'
export const COOKIE_NAME = 'xfacets_pf_session'

export const LIMITS = Object.freeze( {
	idleMs: 30 * 60 * 1000,
	maxMs: 4 * 60 * 60 * 1000,
	maxContexts: 20,
	maxQueue: 100,
} )

const readCookie = ( win, name ) => {
	const cookies = String( win.document.cookie || '' ).split( ';' )
	for ( const cookie of cookies ) {
		const at = cookie.indexOf( '=' )
		if ( at > -1 && cookie.slice( 0, at ).trim() === name ) {
			return cookie.slice( at + 1 ).trim()
		}
	}
	return ''
}

/**
 * Whether a consent integration on this site lets this visitor be counted.
 *
 * The merchant's activation switch starts collection; no consent tool is required for it, and
 * the merchant owns the site's cookie notice. Integrations are vetoes, and every one that is
 * present is asked: a refusal from any of them refuses.
 *
 * - **A site hook.** `window.xfacets_facet_usage_consent` set to `false`, or a function
 *   returning `false`, or a `wp.hooks` filter `xfacets_facet_usage_consent` returning `false`,
 *   refuses. A hook that throws refuses too: an integration that is there and broken must not
 *   be bypassed. The site dispatches `xfacets_facet_usage_consent_change` on `document` when
 *   the visitor changes the choice, and mirrors a refusal on the server with
 *   `xfacets_facet_usage_server_consent`. A hook cannot overrule a refusal of the API below.
 * - **WP Consent API active on the site.** Its own statistics policy decides, exactly as
 *   `wp_has_consent( 'statistics' )` answers it: allowed when no consent tool configured a
 *   consent type, allowed in an opt-out region until the visitor refuses, and in an opt-in
 *   region only after the visitor allowed. The page bootstrap says whether the API is active, so
 *   a collector that runs before the API's script has loaded waits for it (`wait`) instead of
 *   counting a visitor the API might refuse.
 * - **Nothing configured.** Allowed.
 *
 * @param {Window} win
 * @returns {'allow'|'deny'|'wait'}
 */
export function consentState( win ) {
	try {
		const hooks = win.wp && win.wp.hooks
		/**
		 * Lets a consent integration refuse category facet usage collection for this visitor.
		 *
		 * @xfacets-event xfacets_facet_usage_consent
		 * @xfacets-kind wp-hooks-filter
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-source-since 0.1.9 8f7de271
		 * @xfacets-limit Receives `true`; returning exactly `false`, or throwing, refuses. It cannot overrule a refusal of the WP Consent API.
		 * @xfacets-limit The facets script declares the core `wp-hooks` dependency, so `wp.hooks` is loaded before it wherever WordPress prints the script.
		 */
		if ( hooks && 'function' === typeof hooks.applyFilters && false === hooks.applyFilters( 'xfacets_facet_usage_consent', true ) ) {
			return 'deny'
		}
		const hook = win.xfacets_facet_usage_consent
		if ( false === ( 'function' === typeof hook ? hook() : hook ) ) {
			return 'deny'
		}
		const bootstrap = win.xfacets_search_data && win.xfacets_search_data.facet_usage
		const apiActive = ( bootstrap && true === bootstrap.consent_api ) || 'function' === typeof win.wp_has_consent || !! win.consent_api
		if ( ! apiActive ) {
			return 'allow'
		}
		if ( 'function' !== typeof win.wp_has_consent ) {
			return 'wait'
		}
		return true === win.wp_has_consent( 'statistics' ) ? 'allow' : 'deny'
	} catch ( error ) {
		return 'deny'
	}
}

/**
 * @param {Window} win
 * @returns {boolean} Whether this visitor may be counted now.
 */
export function hasConsent( win ) {
	return 'allow' === consentState( win )
}

/**
 * No refusal from a consent integration, plus the browser capabilities the contract requires. Automation (`navigator.webdriver`)
 * never collects. Reading `sessionStorage` can throw where storage is blocked, which also fails
 * closed.
 *
 * @param {Window} win
 * @returns {boolean}
 */
export function collectionAllowed( win ) {
	if ( ! hasConsent( win ) ) {
		return false
	}
	try {
		return ! ( win.navigator && true === win.navigator.webdriver )
			&& ! ( win.navigator && false === win.navigator.cookieEnabled )
			&& !! win.crypto && 'function' === typeof win.crypto.getRandomValues
			&& !! win.sessionStorage
	} catch ( error ) {
		return false
	}
}

/**
 * The session cookie of a window.
 *
 * @param {Window} win
 */
export function cookieJar( win ) {
	const secure = win.location && 'https:' === win.location.protocol ? '; Secure' : ''
	const write = ( value, maxAge ) => {
		win.document.cookie = `${ COOKIE_NAME }=${ value }; Path=/; Max-Age=${ maxAge }; SameSite=Lax${ secure }`
	}
	return {
		get: () => readCookie( win, COOKIE_NAME ),
		set: write,
		remove: () => write( '', 0 ),
	}
}

/** Forget the session of a window without creating one: cookie and both tab records. */
export function forget( win ) {
	try {
		// Without the cookie there is no session, and no storage is touched at all; a stale tab
		// record without its cookie can never be sent.
		if ( readCookie( win, COOKIE_NAME ) ) {
			cookieJar( win ).remove()
			win.sessionStorage.removeItem( STORAGE_KEY )
			win.sessionStorage.removeItem( LEGACY_STORAGE_KEY )
		}
	} catch ( error ) {
		// Storage is blocked: there is nothing to forget.
	}
}

/**
 * @param {Object} deps
 * @param {Storage} deps.storage
 * @param {{get: function(): string, set: function(string, number): void, remove: function(): void}} deps.cookies
 * @param {function(Uint8Array): Uint8Array} deps.random `crypto.getRandomValues`.
 * @param {function(): number} deps.now
 */
export function createSession( { storage, cookies, random, now } ) {
	/** The live cookie session, or null when it is missing, malformed or past 4 hours. */
	const live = ( at ) => {
		const match = /^1\.([0-9]{1,12})\.([a-f0-9]{32})$/.exec( cookies.get() )
		if ( ! match ) {
			return null
		}
		const started = Number( match[ 1 ] ) * 1000
		return at >= started - 60000 && at - started <= LIMITS.maxMs ? { started, id: match[ 2 ] } : null
	}

	/**
	 * The session to count under, started when there is none, and renewed for the idle window
	 * within its 4 hours. Throws when the browser refuses the cookie; the caller then stops
	 * collecting for this page rather than count every page view as a new session.
	 */
	const open = ( at ) => {
		const session = live( at ) || {
			started: Math.floor( at / 1000 ) * 1000,
			id: Array.from( random( new Uint8Array( 16 ) ), ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) ).join( '' ),
		}
		const value = `1.${ session.started / 1000 }.${ session.id }`
		const left = Math.floor( ( session.started + LIMITS.maxMs - at ) / 1000 )
		cookies.set( value, Math.max( 1, Math.min( LIMITS.idleMs / 1000, left ) ) )
		if ( cookies.get() !== value ) {
			throw new Error( 'cookie refused' )
		}
		return session
	}

	const read = () => {
		let record = null
		try {
			record = JSON.parse( storage.getItem( STORAGE_KEY ) )
		} catch ( error ) {
			return null
		}
		const valid = record && 2 === record.v && 'string' === typeof record.sid
			&& Array.isArray( record.contexts ) && Array.isArray( record.queue )
		return valid ? record : null
	}

	/** This tab's record of one cookie session; a record of any other session is discarded. */
	const recordOf = ( id ) => {
		const record = read()
		return record && record.sid === id ? record : { v: 2, sid: id, contexts: [], queue: [] }
	}

	/** The record of the live session, or null — and then nothing of an older one remains. */
	const liveRecord = () => {
		const session = live( now() )
		const record = read()
		if ( session && record && record.sid === session.id ) {
			return record
		}
		if ( record ) {
			storage.removeItem( STORAGE_KEY )
		}
		return null
	}

	// Throws when storage refuses the write; the caller then stops collecting for this page.
	const write = ( record ) => storage.setItem( STORAGE_KEY, JSON.stringify( record ) )

	/** The context's entry, creating it (and its visit event) on first sight in this tab. */
	const entry = ( record, context, token, events ) => {
		let found = record.contexts.find( ( item ) => item.c === context )
		if ( ! found ) {
			if ( record.contexts.length >= LIMITS.maxContexts ) {
				record.contexts.shift()
			}
			found = { c: context, u: [] }
			record.contexts.push( found )
			events.push( { type: 'visit', key: record.sid, token } )
		}
		return found
	}

	const enqueue = ( record, events ) => {
		record.queue.push( ...events )
		if ( record.queue.length > LIMITS.maxQueue ) {
			record.queue.splice( 0, record.queue.length - LIMITS.maxQueue )
		}
	}

	return {
		/**
		 * Record an eligible visit once per (session, context) in this tab. Another tab of the
		 * same session may report it too; the server counts it once.
		 *
		 * @returns {Object[]} The events it produced (empty when already reported).
		 */
		visit( context, token ) {
			const record = recordOf( open( now() ).id )
			const events = []
			entry( record, context, token, events )
			enqueue( record, events )
			write( record )
			return events
		},

		/**
		 * Record accepted uses, once per facet per (session, context). A session that ended
		 * since the page loaded starts over with a new visit, so the use still joins a visit.
		 *
		 * @returns {Object[]} The events it produced.
		 */
		use( context, token, facetIds ) {
			const record = recordOf( open( now() ).id )
			const events = []
			const found = entry( record, context, token, events )
			for ( const facetId of facetIds ) {
				if ( ! found.u.includes( facetId ) ) {
					found.u.push( facetId )
					events.push( { type: 'use', key: record.sid, token, facet_id: facetId } )
				}
			}
			enqueue( record, events )
			write( record )
			return events
		},

		/** @returns {Object[]} Unsent events of the live session, oldest first. */
		queue() {
			const record = liveRecord()
			return record ? record.queue.slice() : []
		},

		/** Remove delivered or refused events; a retry resends the identical remaining ones. */
		dequeue( sent ) {
			const record = liveRecord()
			if ( ! record ) {
				return
			}
			const same = ( a, b ) => a.type === b.type && a.key === b.key && a.token === b.token && a.facet_id === b.facet_id
			record.queue = record.queue.filter( ( event ) => ! sent.some( ( done ) => same( event, done ) ) )
			write( record )
		},

		/** End the session: consent was withdrawn or the site stopped collecting. */
		clear() {
			storage.removeItem( STORAGE_KEY )
			storage.removeItem( LEGACY_STORAGE_KEY )
			cookies.remove()
		},
	}
}

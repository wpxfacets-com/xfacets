// Which facet changes count as use, and the page tracker that wires session and transport
// together (XFT-142). The reference model is `runClient()` in the documentation repository's
// `workstreams/category-facet-usage/reference.mjs`; fixtures C01–C13 replay against this module.
//
// Every product search carries a monotonically increasing sequence number and a source. Only
// `manual` commits on a rankable facet become pending. They count once the latest request
// succeeds and the server confirms the page's own context, including a zero-result response.
// A superseded response is ignored and its pending facets carry into the latest request; a
// failed latest request, or one without the page's context (a lost pin), discards them.
// Hydration, URL/rewrite/hidden pins, the Search facet and `xfacets_q`, sort, pagination,
// back/forward, Clear all and any programmatic update never count.

import { collectionAllowed, consentState, cookieJar, createSession, forget } from './session.js'
import { createTransport } from './transport.js'

/** Search sources. Only `MANUAL` can produce use; the others exist to say why not. */
export const SOURCES = Object.freeze( {
	MANUAL: 'manual',
	SEARCH: 'search',
	SORT: 'sort',
	PAGE: 'page',
	POPSTATE: 'popstate',
	CLEAR_ALL: 'clear_all',
	HYDRATION: 'hydration',
	PROGRAMMATIC: 'programmatic',
} )

/**
 * Classifier for one page and one server-resolved context.
 *
 * @param {Object} deps
 * @param {string} deps.context  `lang|form|term|revision` from the page bootstrap.
 * @param {string} deps.token    Signed context token from the page bootstrap.
 * @param {number[]} deps.facetIds Facets the context's revision makes rankable.
 * @param {Object} deps.session  `createSession()` result.
 * @param {function(): void} [deps.onEvents] Called after events were queued.
 */
export function createClassifier( { context, token, facetIds, session, onEvents = () => {} } ) {
	const rankable = new Set( facetIds )
	let latest = 0
	let pending = new Set()

	const emit = ( events ) => {
		if ( events.length ) {
			onEvents()
		}
		return events
	}

	return {
		/** The facet app has hydrated: an eligible visit, counted once per session and context. */
		hydrated() {
			return emit( session.visit( context, token ) )
		},

		/**
		 * A product search is about to be sent.
		 *
		 * @param {number} seq      Its sequence number; the highest one is the latest request.
		 * @param {string} source   One of `SOURCES`.
		 * @param {?number} facetId The facet a manual commit changed.
		 */
		commit( seq, source, facetId = null ) {
			latest = Math.max( latest, seq )
			if ( SOURCES.MANUAL === source && rankable.has( facetId ) ) {
				pending.add( facetId )
			}
		},

		/**
		 * A product search finished.
		 *
		 * @param {number} seq
		 * @param {boolean} ok               Whether the request succeeded (any result count).
		 * @param {?string} serverContext    `facet_usage_context` of the response.
		 * @returns {Object[]} Queued events.
		 */
		response( seq, ok, serverContext ) {
			if ( seq !== latest ) {
				return []
			}
			const accepted = [ ...pending ]
			pending = new Set()
			if ( ! ok || serverContext !== context || ! accepted.length ) {
				return []
			}
			return emit( session.use( context, token, accepted ) )
		},
	}
}

/** A tracker that does nothing, for pages that are not eligible or not allowed to collect. */
const inert = Object.freeze( { hydrated() {}, commit() {}, response() {} } )

/**
 * The store's single tracker for this page. Inert unless the server bootstrapped an eligible
 * `facet_usage` context and `collectionAllowed()` holds: no refusal from a consent integration,
 * cookies, `sessionStorage`, `crypto.getRandomValues` and no `navigator.webdriver`. A site
 * without any consent integration collects as soon as the merchant enabled it. A refusal is
 * checked again before every visit and use, so a withdrawal in another tab stops this one too.
 * A refusal, or a 403 from the site, stops it and removes the session cookie, the tab record
 * and its unsent events; a later permission starts a fresh session. Any storage failure turns
 * it inert for the rest of the page.
 *
 * @param {Window} win
 */
export function createPageTracker( win ) {
	const bootstrap = win.xfacets_search_data && win.xfacets_search_data.facet_usage
	if ( ! bootstrap || 'string' !== typeof bootstrap.context || 'string' !== typeof bootstrap.token
		|| 'string' !== typeof bootstrap.endpoint || ! Array.isArray( bootstrap.facet_ids ) ) {
		return inert
	}

	let active = null
	let session = null
	let hydrated = false

	const start = () => {
		if ( active || refused ) {
			return
		}
		if ( ! collectionAllowed( win ) ) {
			// An integration that is still loading has not refused: leave an existing session
			// alone until it answers. A refusal ends it.
			if ( 'wait' !== consentState( win ) ) {
				forget( win )
			}
			return
		}
		session = createSession( {
			storage: win.sessionStorage,
			cookies: cookieJar( win ),
			random: ( bytes ) => win.crypto.getRandomValues( bytes ),
			now: () => Date.now(),
		} )
		const transport = createTransport( { endpoint: bootstrap.endpoint, session, win, onRefused: () => refuse() } )
		active = createClassifier( {
			context: bootstrap.context,
			token: bootstrap.token,
			facetIds: bootstrap.facet_ids,
			session,
			onEvents: () => transport.flush(),
		} )
		active.transport = transport
		if ( hydrated ) {
			guard( () => active.hydrated() )
		}
	}

	const stop = () => {
		if ( session ) {
			try {
				session.clear()
			} catch ( error ) {
				// Nothing further to do: collection is off for this page either way.
			}
		} else {
			// Never started on this page: still drop a session an earlier page left behind.
			forget( win )
		}
		active = null
		session = null
	}

	// The site answered 403: it no longer collects. Nothing restarts on this page.
	let refused = false
	const refuse = () => {
		refused = true
		stop()
	}

	/** The tracker, only while consent still holds; a withdrawal seen here ends the session. */
	const live = () => {
		if ( active && ! collectionAllowed( win ) ) {
			stop()
		}
		return active
	}

	// A storage or transport failure must never reach filtering.
	const guard = ( callback ) => {
		try {
			return callback()
		} catch ( error ) {
			active = null
			return undefined
		}
	}

	// The last batch leaves with the page, through `sendBeacon()`.
	const unload = () => {
		if ( live() ) {
			guard( () => active.transport.flush( { unload: true } ) )
		}
	}
	if ( 'function' === typeof win.addEventListener ) {
		// A consent tool that loads after this script has its say once the page is complete.
		win.addEventListener( 'load', () => start() )
		win.addEventListener( 'pagehide', unload )
		win.addEventListener( 'visibilitychange', () => {
			if ( win.document && 'hidden' === win.document.visibilityState ) {
				unload()
			}
		} )
	}

	// The WP Consent API announces changes on the document; a site with another consent tool
	// dispatches `xfacets_facet_usage_consent_change`.
	if ( win.document && 'function' === typeof win.document.addEventListener ) {
		const changed = () => {
			if ( collectionAllowed( win ) ) {
				start()
			} else {
				stop()
			}
		}
		/**
		 * Dispatched on `document` by a site's consent tool when the visitor changes the choice;
		 * collection then starts or stops according to the current consent state.
		 *
		 * @xfacets-event xfacets_facet_usage_consent_change
		 * @xfacets-kind dom-input-event
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-source-since 0.1.10 b6ab5f1d
		 * @xfacets-limit Only signals a change; the state itself is read from `window.xfacets_facet_usage_consent`, the `xfacets_facet_usage_consent` filter and the WP Consent API.
		 */
		for ( const name of [ 'wp_listen_for_consent_change', 'wp_consent_type_defined', 'xfacets_facet_usage_consent_change' ] ) {
			win.document.addEventListener( name, changed )
		}
	}
	start()

	return {
		hydrated() {
			hydrated = true
			if ( live() ) {
				guard( () => {
					active.hydrated()
					active.transport.flush()
				} )
			}
		},
		commit( seq, source, facetId ) {
			if ( live() ) {
				guard( () => active.commit( seq, source, facetId ) )
			}
		},
		response( seq, ok, serverContext ) {
			if ( live() ) {
				guard( () => active.response( seq, ok, serverContext ) )
			}
		},
	}
}

// Delivery of queued facet-usage events to this site's own
// `POST /xfacets/v1/facet-usage/events` (XFT-142, local since XFT-164).
//
// Batches of at most 20 events leave the tab as `text/plain` JSON, which needs no CORS preflight
// and lets `navigator.sendBeacon()` deliver the last batch while the page unloads. Requests are
// same-origin and carry the site's cookies, so the server can check the visitor's consent
// cookie itself. 202 means the batch is stored. A refusal (4xx other than 429) is final and
// dropped; 403 additionally means the site stopped collecting or sees no consent, and ends the
// session. A network error, 429 or 5xx keeps the identical events queued for a bounded retry;
// a repeat of a stored event is a no-op on the server. Nothing here can throw into, delay or
// otherwise affect filtering.

export const MAX_BATCH = 20
export const MAX_RETRIES = 3
export const RETRY_BASE_MS = 5000

/**
 * @param {Object} deps
 * @param {string} deps.endpoint Absolute REST URL from the page bootstrap.
 * @param {Object} deps.session `createSession()` result.
 * @param {Window} deps.win
 * @param {function(): void} [deps.onRefused] The server answered 403: stop collecting.
 */
export function createTransport( { endpoint, session, win, onRefused = () => {} } ) {
	let sending = false
	let retries = 0
	let timer = null

	const body = ( batch ) => JSON.stringify( {
		events: batch.map( ( event ) => ( 'use' === event.type
			? { type: event.type, key: event.key, token: event.token, facet_id: event.facet_id }
			: { type: event.type, key: event.key, token: event.token } ) ),
	} )

	const scheduleRetry = () => {
		if ( null !== timer || retries >= MAX_RETRIES || 'function' !== typeof win.setTimeout ) {
			return
		}
		const delay = RETRY_BASE_MS * 2 ** retries
		retries++
		timer = win.setTimeout( () => {
			timer = null
			flush()
		}, delay )
	}

	const beacon = ( batch ) => {
		if ( ! win.navigator || 'function' !== typeof win.navigator.sendBeacon ) {
			return false
		}
		const payload = 'function' === typeof win.Blob
			? new win.Blob( [ body( batch ) ], { type: 'text/plain;charset=UTF-8' } )
			: body( batch )
		return true === win.navigator.sendBeacon( endpoint, payload )
	}

	/**
	 * Send the oldest queued batch, and the next one after a success.
	 *
	 * @param {Object} [options]
	 * @param {boolean} [options.unload=false] The page is going away: hand the batch to
	 *        `sendBeacon()`, which outlives the page but reports no outcome.
	 */
	function flush( { unload = false } = {} ) {
		try {
			if ( sending ) {
				return
			}
			const batch = session.queue().slice( 0, MAX_BATCH )
			if ( ! batch.length ) {
				return
			}
			if ( unload || 'function' !== typeof win.fetch ) {
				if ( beacon( batch ) ) {
					session.dequeue( batch )
				}
				return
			}

			sending = true
			win.fetch( endpoint, {
				method: 'POST',
				body: body( batch ),
				keepalive: true,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
			} )
				.then( ( response ) => {
					sending = false
					if ( 429 === response.status || response.status >= 500 ) {
						scheduleRetry()
						return
					}
					if ( 403 === response.status ) {
						onRefused()
						return
					}
					session.dequeue( batch )
					retries = 0
					flush()
				} )
				.catch( () => {
					sending = false
					scheduleRetry()
				} )
		} catch ( error ) {
			sending = false
		}
	}

	return { flush }
}

// REST client for the frontend Vue search/facets app.
//
// This used to POST to `admin-ajax.php` with an `_xfacets_nonce` that the server never
// verified. The endpoint is now `GET /xfacets/v1/search/products`: public by design, because it
// returns exactly what the shop page already renders for any visitor, and defended by a per-IP
// rate limit and an Elasticsearch circuit breaker instead of a token that proved nothing.
export default {
	/**
	 * Run a product search against the REST search route, given the current facet selections,
	 * sort order, page size, and page number.
	 *
	 * @param {Object} args
	 * @param {Object} args.facets Facet store state, keyed by facet key, each with
	 *        `selected_values`/`selected_values_excluded` arrays.
	 * @param {string} args.sort
	 * @param {number} args.limit
	 * @param {number} args.page
	 * @returns {Promise<Object>} Always resolves (never rejects) — network and server errors
	 *          resolve with `{ success: false, data: { err: 'true', error_message: '...' } }` so
	 *          callers keep a single `.then()` branch.
	 *
	 *          The `{ success, data }` envelope is kept deliberately. It came from
	 *          `wp_send_json_success()` and REST has no equivalent, but the store branches on
	 *          `res.success`; rebuilding it here means the transport change stops at this file.
	 */
	search_products( { facets, sort, limit, page } ) {
		const params = new URLSearchParams()
		const get = new URLSearchParams( window.location.search )
		const prefix = xfacets_search_data.facets_prefix
		// Only an enabled administrator page has this: its refinements are captured as well.
		const debug = xfacets_search_data.debugger
		if ( xfacets_search_data.rest_language ) {
			params.set( 'lang', xfacets_search_data.rest_language )
		}

		for ( const [ key, facet ] of Object.entries( facets ) ) {
			// Empty values are sent explicitly: the server reads the whole facet state from the
			// query string, so an omitted key and a cleared key have to look different.
			appendValues( params, prefix + key, facet.selected_values )
			appendValues( params, prefix + key + '_excluded', facet.selected_values_excluded )
		}

		params.set( prefix + 'sort', sort )
		params.set( prefix + 'limit', limit )
		params.set( prefix + 'page', page )

		const globalSearch = get.get( 'xfacets_q' )
		if ( globalSearch !== null && globalSearch.trim() !== '' ) {
			params.set( 'xfacets_q', globalSearch )
		}

		// Debug-only passthrough. The server ignores it unless the current user can
		// `manage_woocommerce`, so a visitor cannot force the expensive SQL path.
		if ( get.get( 'force-wp' ) !== null ) {
			params.set( 'force-wp', '1' )
		}

		const request = ( withDebug ) => {
			const query = new URLSearchParams( params )
			if ( withDebug ) {
				query.set( 'xfacets_debug', '1' )
			}
			const url = xkit_params.search_url
				+ ( xkit_params.search_url.indexOf( '?' ) === -1 ? '?' : '&' )
				+ query.toString()

			return fetch( url, {
				method: 'GET',
				headers: { Accept: 'application/json', ...( withDebug ? { 'X-WP-Nonce': debug.nonce } : {} ) },
				credentials: 'same-origin',
			} )
				.then( ( response ) => {
					if ( ! response.ok ) {
						return response.json()
							.catch( () => ( {} ) )
							.then( ( body ) => {
								// An expired debug nonce must not break the storefront: search once as
								// the public refinement it otherwise is, without a capture.
								if ( withDebug && 403 === response.status && 'rest_cookie_invalid_nonce' === body?.code ) {
									return request( false )
								}
								return failure( body )
							} )
					}

					return response.json().then( ( data ) => ( { success: true, data } ) )
				} )
				.catch( () => failure( {} ) )
		}

		return request( !! debug?.nonce )
	},
}

/**
 * Append a repeated array parameter, matching what PHP reads back as an array.
 *
 * @param {URLSearchParams} params
 * @param {string} key
 * @param {Array} values
 */
function appendValues( params, key, values ) {
	if ( ! values || ! values.length ) {
		params.set( key, '' )
		return
	}

	values.forEach( ( value ) => params.append( key + '[]', value ) )
}

/**
 * Shape a refusal the way the store already expects, surfacing the server's retry hint when the
 * rate limiter or the circuit breaker is the reason.
 *
 * @param {Object} body
 * @returns {Object}
 */
function failure( body ) {
	const retryAfter = body && body.retry_after ? Number( body.retry_after ) : 0

	return {
		success: false,
		data: {
			err: 'true',
			error_code: ( body && body.code ) || 'request_failed',
			retry_after: retryAfter,
			error_message: xkit_params.ajax_failed,
			// Query Debugger capture of a refinement that failed on both engines, when authorized.
			debugger: ( body && body.debugger ) || null,
		},
	}
}

// Shared AJAX clients for the Vue admin apps. `post()` preserves the legacy Filter Forms
// contract, while `postAction()` is the dependency-free client used by newer admin screens.
//
// Unlike the frontend api, the admin actions live behind different nonces, so the nonce is
// passed in per call (from the app's bootstrap config) rather than read from a meta tag.

/**
 * POST an admin AJAX action.
 *
 * @param {Object} data Payload; must include `action` and `_xfacets_nonce`.
 * @returns {Promise<Object>} Resolves with the raw WP AJAX response (`{ success, data }`), or
 *          `{ data: { err: 'true', error_message: '...' } }` on network/server failure.
 */
export function post( data ) {
	return new Promise( ( resolve ) => {
		jQuery.ajax( {
			type: 'POST',
			url: xkit_params.ajax_url,
			data,
		} ).done( function ( res ) {
			if ( ! res || ! res.data ) {
				resolve( { data: { err: 'true', error_message: 'Something went wrong' } } )
				return
			}
			resolve( res )
		} ).fail( function ( jqXHR ) {
			const payload = jqXHR && jqXHR.responseJSON
			if ( payload && payload.data ) {
				resolve( payload )
				return
			}
			resolve( { data: { err: 'true', error_message: 'Something went wrong' } } )
		} )
	} )
}

/**
 * POST a modern WordPress admin AJAX action.
 *
 * Returns the response data directly and rejects failed requests, which makes it suitable
 * for sequential jobs such as Sync. It deliberately uses fetch so pages using only the
 * admin Vue apps do not need jQuery or the legacy `xkit_params` global.
 *
 * @param {Object} config Request config containing `ajax_url` and `nonce`.
 * @param {string} action WordPress AJAX action.
 * @param {Object} data Additional form fields.
 * @param {AbortSignal} signal Optional request cancellation signal.
 * @returns {Promise<Object>} The successful WordPress response data.
 */
export async function postAction( config, action, data = {}, signal ) {
	const body = new URLSearchParams( {
		action,
		_xfacets_nonce: config.nonce,
		...data,
	} )
	const response = await fetch( config.ajax_url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
		body,
		signal,
	} )
	const payload = await response.json()
	if ( ! response.ok || ! payload.success ) {
		const error = new Error( payload?.data?.message || 'The admin request failed.' )
		error.data = payload?.data || {}
		error.status = response.status
		throw error
	}

	return payload.data
}

export default { post, postAction }

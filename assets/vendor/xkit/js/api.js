/**
 * Minimal jQuery AJAX wrapper shared across XKit-based plugins: POSTs to `xkit_params.ajax_url`
 * and always resolves (never rejects) with a `{data: ...}` shape so callers don't need separate
 * success/error branches. Each caller is responsible for including its own nonce in `data`
 * (every real endpoint checks `_xfacets_nonce`, not `_wpnonce`).
 */
let $ = jQuery

export default {
	/**
	 * POST a WP AJAX request.
	 *
	 * @param {Object} data Request payload (WP `action` + params + nonce).
	 * @returns {Promise<Object>} Always resolves; on failure resolves with
	 *                            `{data: {err: 'true', html: 'Something went wrong'}}`.
	 */
	post( data ){
		return new Promise( (resolve, reject) => {
			$.ajax( {
				type: "POST",
				url: xkit_params.ajax_url,
				data,
			} ).done( function ( res, textStatus, jqXHR  ) {
				if ( ! res.data ) {
					resolve( {data: { err: 'true', html: 'Something went wrong' } } )
					return;
				}
				resolve( res )
			} ).fail( function ( res ) {
				resolve( {data: { err: 'true', html: 'Something went wrong' } } )
			} )
		})
	},
}
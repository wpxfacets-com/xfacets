/**
 * `localStorage`-backed cache with expiration and grouping, keyed under an `xkit_` prefix so
 * it can be bulk-invalidated whenever `xkit_params.XKIT_CLIENT_SIDE_CACHE_VERSION` bumps
 * (see `maybe_invalidate_caches()`).
 */
class XKITCache {

	constructor(){
        this.maybe_invalidate_caches()
	}

	/**
	 * Wipe every `xkit_`-prefixed localStorage key when the server-side cache version changes,
	 * then record the new version. Called once on load. Standalone frontend bundles may use the
	 * cache without loading the legacy `xkit_params` bootstrap; in that case TTL still applies and
	 * version invalidation is deliberately skipped.
	 */
	maybe_invalidate_caches(){
		const cache_version = typeof xkit_params !== 'undefined'
			? xkit_params.XKIT_CLIENT_SIDE_CACHE_VERSION
			: null

		if ( ! cache_version ) {
			return
		}

		let current_version = this.get( 'version' );
		if ( cache_version == current_version ) {
			return;
		}

		let should_remove_key = []
		for (var i = 0; i < localStorage.length; i++) {

			// set iteration key name
			var key = localStorage.key(i);

			if ( key.indexOf( 'xkit_' ) == 0 ) {
				should_remove_key.push( key )
			}
		}

		should_remove_key.forEach( function ( key ) {
			localStorage.removeItem( key )
		})

		this.set( { key: 'version', value: cache_version } );
	}

	/**
	 * Read a cached value. Returns `null` if missing, expired, or unparseable (in which case
	 * the stored key is removed).
	 *
	 * @param {string} key
	 * @param {string} [group] When set, `key` is looked up within the group's stored object
	 *                         instead of being its own top-level localStorage key.
	 * @returns {*}
	 */
	get( key, group = null ){
		let cache_key = group ? group : key
		cache_key = 'xkit_' + cache_key

		let res = null;
		const local_storage = localStorage.getItem( cache_key )
		if ( local_storage ) {
			try {
				var cached = JSON.parse( local_storage );
				var cached_value = group ? cached[key] : cached
				if( ! cached_value ) {
					return null
				}
				if ( cached_value.expires && new Date( cached_value.expires ).getTime() < Date.now() ) {
					localStorage.removeItem( cache_key );
				} else {
					res = cached_value.expires ? cached_value.value : cached_value
				}
			} catch(e) {
				localStorage.removeItem( cache_key );
			}
		}

		return res
	}

	/**
	 * If there is no group - wraps the value in { expires: , value: } so that the key is removed when expired
	 * Expiration defaults to 1 month
	 *
	 * @param {*} value
	 * @param {string} key
	 * @param {string} [group]
	 * @param {Date} [expires]
	 */
	set( { value, key, group = null, expires = null } ) {

		if ( ! expires ) {
			expires = new Date()
			// Sets expiration to 1 month
			expires.setMonth(expires.getMonth() + 1)
		}

		let cache_key = group ? group : key
		cache_key = 'xkit_' + cache_key

		let item = { expires, value }
		let data = null
		if( group ) {
			let group_data = this.get( group )
			if( ! group_data ) {
				group_data = {}
			}
			group_data[key] = item
			data = group_data
		} else {
			data = item;
		}

		localStorage.setItem(cache_key, JSON.stringify( data ) );

	}
	/**
	 * Get a cached value, computing and storing it via `cb` on a cache miss.
	 *
	 * @param {string} key
	 * @param {Function} cb Called (with no args) only when there's no cached value.
	 * @returns {*}
	 */
	cache_remember( key, cb ) {
		var res = this.get( key )
		if( ! res ) {
			res = cb()
			this.set( { key, value: res } )
		}
		return res;
	}

	/**
	 * Remove a cached value.
	 *
	 * @param {string} key
	 * @param {string} [group]
	 */
	remove({ key, group = null }) {
		let cache_key = group ? group : key
		cache_key = 'xkit_' + cache_key

		localStorage.removeItem(cache_key );
	}
}

export default new XKITCache()

import { ref } from 'vue'
import XKITCache from '../../../../vendor/xkit/js/xkit-cache.js'

const CACHE_KEY = 'search_bar_recent_v1'
const LIMIT = 5
const MAX_AGE = 30 * 24 * 60 * 60 * 1000

export function useRecentSearches() {
  const recent = ref( [] )

  function loadRecent() {
    try {
      const now = Date.now()
      const cached = XKITCache.get( CACHE_KEY )
      recent.value = Array.isArray( cached )
        ? cached.filter( ( entry ) => entry && typeof entry.query === 'string' && entry.query.length <= 100 && now - Number( entry.at || 0 ) <= MAX_AGE ).slice( 0, LIMIT )
        : []
    } catch ( error ) {
      recent.value = []
    }
  }

  function saveRecent( query ) {
    const value = String( query || '' ).trim().slice( 0, 100 )
    if ( ! value ) return

    const normalized = value.toLocaleLowerCase()
    recent.value = [
      { query: value, at: Date.now() },
      ...recent.value.filter( ( entry ) => entry.query.toLocaleLowerCase() !== normalized ),
    ].slice( 0, LIMIT )

    try {
      XKITCache.set( {
        key: CACHE_KEY,
        value: recent.value,
        expires: new Date( Date.now() + MAX_AGE ),
      } )
    } catch ( error ) {
      // Storage can be disabled; search remains fully functional.
    }
  }

  function clearRecent() {
    recent.value = []
    try { XKITCache.remove( { key: CACHE_KEY } ) } catch ( error ) {}
  }

  return { clearRecent, loadRecent, recent, saveRecent }
}

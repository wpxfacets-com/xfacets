// The selected view of an admin screen, kept in the page URL so a refresh or a copied link opens
// the same view. Keys are plugin-owned (`xfacets_…`); every other parameter is left as it is.

/**
 * Set or remove query parameters of the current URL without a history entry. A null or empty
 * value removes its key, which is how a default selection is written.
 */
export function replaceUrlParams( params, win = window ) {
	const url = new URL( win.location.href )
	for ( const [ key, value ] of Object.entries( params ) ) {
		if ( null === value || undefined === value || '' === value ) url.searchParams.delete( key )
		else url.searchParams.set( key, String( value ) )
	}
	win.history.replaceState( win.history.state, '', url )
}

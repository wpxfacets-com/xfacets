// Keyboard focus for the exclusion chips in Active filters (XFT-183).
//
// Removing a chip re-runs the search. The response replaces the results markup, mount host
// included, and `apps/facets.js` then mounts a fresh applied-filters app into the new host, so
// neither the pressed button nor its host exists any more. Without help the browser drops focus to
// the page and a keyboard user starts over from the top. What survives is position: which host on
// the page, and which exclusion chip inside it.

const EXCLUSION_CHIP = 'button.filter-chip--excluded'
const HOST = '.xfacets-applied-filters-app'

/**
 * Where an exclusion chip sits, read before it is removed.
 *
 * @param {Element} button The pressed exclusion chip.
 * @param {Document} doc
 * @returns {?{host: number, index: number}} Positions of the host among the page's applied-filters
 *          apps and of the chip among its exclusion chips; null outside an applied-filters app.
 */
export function exclusionChipPosition( button, doc = document ) {
	const host = button?.closest?.( HOST )
	if ( ! host ) {
		return null
	}

	return {
		host: [ ...doc.querySelectorAll( HOST ) ].indexOf( host ),
		index: [ ...host.querySelectorAll( EXCLUSION_CHIP ) ].indexOf( button ),
	}
}

/**
 * Put focus back near a removed exclusion chip: on the chip that took its place, else the one
 * before it, else "Clear all". Does nothing when focus is already elsewhere, so it never takes
 * focus from a control the visitor moved to meanwhile, or when nothing focusable is left.
 *
 * @param {?{host: number, index: number}} position From `exclusionChipPosition()`.
 * @param {Document} doc
 * @returns {?Element} The element that received focus.
 */
export function restoreExclusionChipFocus( position, doc = document ) {
	const active = doc.activeElement
	const host = position ? doc.querySelectorAll( HOST )[ position.host ] : null
	if ( ! host || ( active && active !== doc.body ) ) {
		return null
	}

	const chips = [ ...host.querySelectorAll( EXCLUSION_CHIP ) ]
	const target = chips[ Math.min( Math.max( position.index, 0 ), chips.length - 1 ) ] || host.querySelector( '.clear-all-btn' )
	if ( ! target ) {
		return null
	}
	target.focus()

	return target
}

// Temporary storefront adjustments while the Query Debugger is open.
//
// The docked panel covers the bottom of the window. So that the listing and the plugin's filters
// stay reachable with the pointer, the page gets extra bottom padding equal to the panel height,
// and any sticky or fixed container holding a filter form is limited to the space above the
// panel and made scrollable. Positions are measured on the real page, never assumed. On a phone
// the panel is a full-screen dialog and the page behind it does not scroll.
//
// Only inline styles this module changed are touched, always as longhand properties so that each
// keeps its own value and priority. `restore()` puts back exactly what was there before (value and
// priority, and no `style` attribute where there was none), but leaves alone a property that other
// code changed in the meantime. Nothing is changed while the debugger is closed.

/** Containers whose filters must stay reachable. */
export const FILTER_SELECTOR = '.xfacets-form-app, .xfacets-search-facets'

/** Space kept between a constrained filter container and the panel's resize edge. */
const CLEARANCE = 12

/** A constrained container never becomes shorter than this. */
const MIN_HEIGHT = 120

/**
 * @param {Window} win Browser window (injectable for tests).
 * @param {{zIndex?: number}} [options] Stacking order of the panel.
 * @returns {{apply: function(number, string): void, restore: function(): void, active: function(): boolean}}
 */
export function createPageLayout( win, { zIndex = 99991 } = {} ) {
	const doc = win.document
	const saved = new Map()
	// Whether each changed element had a `style` attribute before the first change.
	const hadAttribute = new Map()

	const remember = ( element, property ) => {
		const key = element
		if ( ! saved.has( key ) ) {
			saved.set( key, new Map() )
			hadAttribute.set( key, 'function' === typeof element.hasAttribute ? element.hasAttribute( 'style' ) : true )
		}
		const props = saved.get( key )
		if ( ! props.has( property ) ) {
			props.set( property, {
				value: element.style.getPropertyValue( property ),
				priority: element.style.getPropertyPriority( property ),
				applied: null,
			} )
		}
	}

	/** Set a longhand property, keeping what was there before the first change. */
	const set = ( element, property, value ) => {
		remember( element, property )
		element.style.setProperty( property, value )
		saved.get( element ).get( property ).applied = element.style.getPropertyValue( property )
	}

	const restoreOne = ( element, property ) => {
		const props = saved.get( element )
		const before = props?.get( property )
		if ( ! before ) {
			return
		}
		// Another script or the theme changed the value since: its change wins.
		const untouched = null === before.applied || element.style.getPropertyValue( property ) === before.applied
		if ( untouched && '' === before.value ) {
			element.style.removeProperty( property )
		} else if ( untouched ) {
			element.style.setProperty( property, before.value, before.priority )
		}
		props.delete( property )
		if ( ! props.size ) {
			saved.delete( element )
			if ( false === hadAttribute.get( element ) && '' === ( element.getAttribute( 'style' ) ?? '' ).trim() ) {
				element.removeAttribute( 'style' )
			}
			hadAttribute.delete( element )
		}
	}

	/** Sticky or fixed containers of filter forms that sit below the panel in stacking order. */
	const pinnedContainers = () => {
		const found = new Set()
		doc.querySelectorAll( FILTER_SELECTOR ).forEach( ( form ) => {
			for ( let node = form; node && node !== doc.body && node !== doc.documentElement; node = node.parentElement ) {
				const style = win.getComputedStyle( node )
				if ( 'sticky' === style.position || 'fixed' === style.position ) {
					const z = parseInt( style.zIndex, 10 )
					if ( Number.isNaN( z ) || z < zIndex ) {
						found.add( node )
					}
					break
				}
			}
		} )
		return [ ...found ]
	}

	let constrained = []

	return {
		/**
		 * Apply the adjustments for the current panel height and mode.
		 *
		 * @param {number} dockHeight Panel height in px.
		 * @param {string} mode `docked`, `modal` or `closed`.
		 */
		apply( dockHeight, mode ) {
			if ( 'closed' === mode ) {
				this.restore()
				return
			}
			if ( 'modal' === mode ) {
				constrained.forEach( ( node ) => {
					restoreOne( node, 'max-height' )
					restoreOne( node, 'overflow-y' )
				} )
				constrained = []
				restoreOne( doc.body, 'padding-bottom' )
				set( doc.body, 'overflow-x', 'hidden' )
				set( doc.body, 'overflow-y', 'hidden' )
				return
			}
			restoreOne( doc.body, 'overflow-x' )
			restoreOne( doc.body, 'overflow-y' )
			// The theme's own bottom padding is kept and the panel height added to it.
			restoreOne( doc.body, 'padding-bottom' )
			const base = parseFloat( win.getComputedStyle( doc.body ).paddingBottom ) || 0
			set( doc.body, 'padding-bottom', `${ Math.round( base + dockHeight ) }px` )

			const pinned = pinnedContainers()
			constrained.filter( ( node ) => ! pinned.includes( node ) ).forEach( ( node ) => {
				restoreOne( node, 'max-height' )
				restoreOne( node, 'overflow-y' )
			} )
			constrained = pinned
			pinned.forEach( ( node ) => {
				const top = Math.max( 0, node.getBoundingClientRect().top )
				set( node, 'max-height', `${ Math.max( MIN_HEIGHT, Math.floor( win.innerHeight - dockHeight - top - CLEARANCE ) ) }px` )
				set( node, 'overflow-y', 'auto' )
			} )
		},

		/** Put back every inline style this module changed. */
		restore() {
			for ( const [ element, props ] of [ ...saved.entries() ] ) {
				for ( const property of [ ...props.keys() ] ) {
					restoreOne( element, property )
				}
			}
			constrained = []
		},

		/** Whether any adjustment is currently applied. */
		active() {
			return saved.size > 0
		},
	}
}

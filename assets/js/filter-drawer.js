const mobileQuery = window.matchMedia( '(max-width: 768px)' );

function initFilterDrawer( drawer ) {
	if ( drawer.dataset.xfacetsFilterDrawerReady ) {
		return;
	}

	drawer.dataset.xfacetsFilterDrawerReady = 'true';

	const toggle = drawer.querySelector( '[data-xfacets-filter-toggle]' );
	const panel = drawer.querySelector( '[data-xfacets-filter-panel]' );
	let returnFocus = null;

	if ( ! toggle || ! panel ) {
		return;
	}

	const ownerDocument = drawer.ownerDocument;
	const closeButtons = drawer.querySelectorAll(
		'[data-xfacets-filter-close]'
	);

	const setClosedState = ( shouldReturnFocus = true ) => {
		const wasOpen = drawer.classList.contains( 'is-open' );
		drawer.classList.remove( 'is-open' );
		toggle.setAttribute( 'aria-expanded', 'false' );
		panel.setAttribute(
			'aria-hidden',
			mobileQuery.matches ? 'true' : 'false'
		);
		panel.setAttribute(
			'aria-modal',
			mobileQuery.matches ? 'true' : 'false'
		);

		if ( ! ownerDocument.querySelector( '[data-xfacets-filter-drawer].is-open' ) ) {
			ownerDocument.body.classList.remove( 'xfacets-filter-drawer-open' );
		}

		if ( wasOpen && shouldReturnFocus && returnFocus ) {
			returnFocus.focus();
		}
	};

	const open = () => {
		if ( ! mobileQuery.matches ) {
			return;
		}

		/**
		 * Fired on `document` just before a filter drawer opens, so other drawers close.
		 *
		 * @xfacets-event xfacets-filter-drawer-open
		 * @xfacets-kind dom-event
		 * @since Unknown
		 * @xfacets-stability internal
		 * @xfacets-source-since 0.1.0 e719a28d
		 * @xfacets-limit `detail` is the drawer element; the event does not bubble and is not cancelable.
		 * @xfacets-limit Fires only at mobile width, before the open state is applied; there is no close event.
		 */
		ownerDocument.dispatchEvent(
			new CustomEvent( 'xfacets-filter-drawer-open', { detail: drawer } )
		);
		returnFocus = ownerDocument.activeElement;
		drawer.classList.add( 'is-open' );
		toggle.setAttribute( 'aria-expanded', 'true' );
		panel.setAttribute( 'aria-hidden', 'false' );
		panel.setAttribute( 'aria-modal', 'true' );
		ownerDocument.body.classList.add( 'xfacets-filter-drawer-open' );

		window.requestAnimationFrame( () => {
			const closeButton = panel.querySelector(
				'[data-xfacets-filter-close]'
			);
			( closeButton || panel ).focus();
		} );
	};

	toggle.addEventListener( 'click', open );
	closeButtons.forEach( ( button ) => {
		button.addEventListener( 'click', () => setClosedState() );
	} );

	ownerDocument.addEventListener( 'xfacets-filter-drawer-open', ( event ) => {
		if ( event.detail !== drawer ) {
			setClosedState( false );
		}
	} );

	ownerDocument.addEventListener( 'keydown', ( event ) => {
		if ( ! drawer.classList.contains( 'is-open' ) ) {
			return;
		}

		if ( event.key === 'Escape' ) {
			event.preventDefault();
			setClosedState();
			return;
		}

		if ( event.key !== 'Tab' ) {
			return;
		}

		const focusable = Array.from(
			panel.querySelectorAll(
				'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
			)
		).filter( ( element ) => element.offsetParent !== null );

		if ( ! focusable.length ) {
			event.preventDefault();
			panel.focus();
			return;
		}

		const first = focusable[ 0 ];
		const last = focusable[ focusable.length - 1 ];

		if ( event.shiftKey && ownerDocument.activeElement === first ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && ownerDocument.activeElement === last ) {
			event.preventDefault();
			first.focus();
		}
	} );

	const handleBreakpointChange = () => setClosedState( false );
	if ( mobileQuery.addEventListener ) {
		mobileQuery.addEventListener( 'change', handleBreakpointChange );
	} else {
		mobileQuery.addListener( handleBreakpointChange );
	}

	setClosedState( false );
}

function initFilterDrawers() {
	document
		.querySelectorAll( '[data-xfacets-filter-drawer]' )
		.forEach( initFilterDrawer );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initFilterDrawers );
} else {
	initFilterDrawers();
}

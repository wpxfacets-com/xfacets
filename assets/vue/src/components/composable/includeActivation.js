// One refinement per native activation of a facet row's include input (checkbox or radio).
//
// - checkbox: `change` only — a pointer, label click or Space fires one `change`;
// - radio, selecting: `change`, which also covers arrow keys;
// - radio, turning the selected value off (as clicking it always did): `click`, only when the store
//   already had the value selected *before* this activation. A browser dispatches `click` before
//   `change`; a `change` seen in the same task is remembered, so even a browser that reported them
//   the other way round would not undo the selection it just made;
// - radio, Space on the selected value: browsers do not activate an already checked radio from the
//   keyboard (Chrome dispatches no `click`), so `keydown` turns it off and cancels the native
//   activation. Until that Space is released — anywhere — or the input or the window loses focus,
//   only that one input's own `click`/`change` are held back; every other value and the next press
//   work normally. Auto-repeated keydowns are ignored, and the matching `keyup` on the same input is
//   cancelled even after the press ended, so no browser can activate it a second time.

/**
 * @param {Object}   options
 * @param {Function} options.isRadio    () => boolean.
 * @param {Function} options.isSelected ( slug ) => boolean, from the store.
 * @param {Function} options.activate   ( event, slug ) => void: runs the refinement.
 * @param {Function} options.contains   ( node ) => boolean: whether a node is in this facet.
 * @param {Object}   [options.win]      The window, for the release listeners.
 * @param {Function} [options.defer]    Runs a callback after the current task.
 * @returns {{ click: Function, change: Function, keydown: Function, keyup: Function, blur: Function, dispose: Function, pressed: Function }}
 */
export function createIncludeActivation( { isRadio, isSelected, activate, contains, win = window, defer = ( fn ) => setTimeout( fn, 0 ) } ) {
	// Values whose radio reported `change` in the current task.
	const changed_now = new Set()
	// The value whose selected radio a Space press turned off, while that press lasts.
	let space_press = null
	// The value whose last keydown was such a press, so its own `keyup` is cancelled.
	let space_keyup_value = null

	function end_press() {
		if ( null === space_press ) {
			return
		}
		space_press = null
		win.removeEventListener( 'keyup', window_keyup, true )
		win.removeEventListener( 'blur', end_press )
	}

	function start_press( value ) {
		end_press()
		space_press       = value
		space_keyup_value = value
		win.addEventListener( 'keyup', window_keyup, true )
		win.addEventListener( 'blur', end_press )
	}

	// A Space released anywhere ends the press, also when focus moved away first.
	function window_keyup( event ) {
		if ( ' ' === event.key && ! contains( event.target ) ) {
			end_press()
		}
	}

	return {
		click( event, slug ) {
			if ( space_press === String( slug ) ) {
				return
			}
			if ( isRadio() && isSelected( slug ) && ! changed_now.has( String( slug ) ) ) {
				activate( event, slug )
			}
		},
		change( event, slug ) {
			if ( space_press === String( slug ) ) {
				return
			}
			if ( ! isRadio() ) {
				activate( event, slug )
				return
			}
			if ( event.target.checked && ! isSelected( slug ) ) {
				changed_now.add( String( slug ) )
				defer( () => changed_now.delete( String( slug ) ) )
				activate( event, slug )
			}
		},
		keydown( event, slug ) {
			if ( ! isRadio() || ' ' !== event.key ) {
				space_keyup_value = null
				return
			}
			const value = String( slug )
			if ( event.repeat || space_press === value ) {
				if ( space_press === value ) {
					event.preventDefault()
				}
				return
			}
			space_keyup_value = null
			if ( isSelected( slug ) ) {
				event.preventDefault()
				start_press( value )
				activate( event, slug )
			}
		},
		keyup( event, slug ) {
			if ( ' ' !== event.key ) {
				return
			}
			if ( space_keyup_value === String( slug ) ) {
				event.preventDefault()
				space_keyup_value = null
			}
			end_press()
		},
		blur( slug ) {
			if ( space_press === String( slug ) ) {
				end_press()
			}
		},
		dispose: end_press,
		// For tests: the value of the press in progress, or null.
		pressed: () => space_press,
	}
}

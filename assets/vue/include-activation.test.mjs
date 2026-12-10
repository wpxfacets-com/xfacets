// XFT-188: one refinement per native activation of a facet row's include input, and a Space press
// that turns a selected radio off can never leave the facet unable to refine. Exercises the real
// `includeActivation.js` with recorded events and a window that keeps its listeners, in the order a
// browser dispatches them. The same behaviour runs in real Chrome in
// `tests/integration/swatches/storefront-browser.mjs`.
// Run: node --test assets/vue/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'
import { createIncludeActivation } from './src/components/composable/includeActivation.js'

function harness( { radio = true, selected = null } = {} ) {
	const state = { selected: radio ? selected : new Set( selected ? [ selected ] : [] ), calls: [], prevented: [] }
	const listeners = { keyup: new Set(), blur: new Set() }
	const win = {
		addEventListener: ( type, fn ) => listeners[ type ].add( fn ),
		removeEventListener: ( type, fn ) => listeners[ type ].delete( fn ),
	}
	const deferred = []
	const inside = new Set( [ 'red', 'blue', 'green' ].map( ( value ) => ( { value } ) ) )
	const inputs = Object.fromEntries( [ ...inside ].map( ( node ) => [ node.value, node ] ) )
	const isSelected = ( slug ) => ( radio ? state.selected === slug : state.selected.has( slug ) )
	const activation = createIncludeActivation( {
		isRadio: () => radio,
		isSelected,
		activate: ( event, slug ) => {
			state.calls.push( slug )
			if ( radio ) {
				state.selected = state.selected === slug ? null : slug
			} else {
				state.selected.has( slug ) ? state.selected.delete( slug ) : state.selected.add( slug )
			}
		},
		contains: ( node ) => inside.has( node ),
		win,
		defer: ( fn ) => deferred.push( fn ),
	} )
	const event = ( props ) => ( { ...props, preventDefault() { state.prevented.push( props.type + ':' + ( props.target?.value ?? 'outside' ) ) } } )
	const flush = () => deferred.splice( 0 ).forEach( ( fn ) => fn() )
	return {
		state, listeners, activation, flush,
		keydown: ( slug, extra = {} ) => activation.keydown( event( { type: 'keydown', key: ' ', target: inputs[ slug ], ...extra } ), slug ),
		keyup: ( slug ) => {
			const e = event( { type: 'keyup', key: ' ', target: inputs[ slug ] } )
			listeners.keyup.forEach( ( fn ) => fn( e ) )
			activation.keyup( e, slug )
		},
		keyupOutside: () => listeners.keyup.forEach( ( fn ) => fn( event( { type: 'keyup', key: ' ', target: { value: 'outside' } } ) ) ),
		windowBlur: () => listeners.blur.forEach( ( fn ) => fn() ),
		// A pointer click or Space on an unchecked radio: `click`, then `change` when it became checked.
		select: ( slug ) => {
			activation.click( event( { type: 'click', target: inputs[ slug ] } ), slug )
			activation.change( event( { type: 'change', target: { ...inputs[ slug ], checked: true } } ), slug )
			flush()
		},
		// A click on the radio that is already checked: `click` only, no `change`.
		clickChecked: ( slug ) => {
			activation.click( event( { type: 'click', target: inputs[ slug ] } ), slug )
			flush()
		},
	}
}

test( 'root repro: Space turns red off, focus leaves before keyup, then a click on blue still refines', () => {
	const h = harness( { selected: 'red' } )
	h.keydown( 'red' )
	h.activation.blur( 'red' )
	h.select( 'blue' )
	assert.deepEqual( h.state.calls, [ 'red', 'blue' ] )
	assert.equal( h.state.selected, 'blue' )
	assert.equal( h.activation.pressed(), null )
	assert.equal( h.listeners.keyup.size + h.listeners.blur.size, 0, 'No listener is left behind.' )
} )

test( 'the press is scoped to its own value even before any release', () => {
	const h = harness( { selected: 'red' } )
	h.keydown( 'red' )
	h.select( 'blue' )
	assert.deepEqual( h.state.calls, [ 'red', 'blue' ], 'Another value refines while Space is still held on red.' )
	h.activation.click( { type: 'click', preventDefault() {} }, 'red' )
	h.activation.change( { type: 'change', target: { checked: true }, preventDefault() {} }, 'red' )
	assert.deepEqual( h.state.calls, [ 'red', 'blue' ], 'Only red itself is held back during its press.' )
} )

test( 'a release elsewhere, a window blur or a lost keyup each end the press', () => {
	for ( const end of [ ( h ) => h.keyupOutside(), ( h ) => h.windowBlur(), ( h ) => h.activation.blur( 'red' ) ] ) {
		const h = harness( { selected: 'red' } )
		h.keydown( 'red' )
		end( h )
		assert.equal( h.activation.pressed(), null )
		h.select( 'red' )
		assert.deepEqual( h.state.calls, [ 'red', 'red' ], 'Red can be selected again by pointer.' )
		h.keydown( 'red' )
		h.keyup( 'red' )
		assert.deepEqual( h.state.calls, [ 'red', 'red', 'red' ], 'And turned off again by Space.' )
		assert.equal( h.state.selected, null )
	}
} )

test( 'one request per press: auto-repeat, the matching keyup and a late native activation do nothing', () => {
	const h = harness( { selected: 'red' } )
	h.keydown( 'red' )
	h.keydown( 'red', { repeat: true } )
	h.keydown( 'red', { repeat: true } )
	assert.deepEqual( h.state.calls, [ 'red' ] )
	h.keyup( 'red' )
	assert.ok( h.state.prevented.includes( 'keyup:red' ), 'Its own keyup is cancelled.' )
	assert.equal( h.state.selected, null )
	// A browser that still activated on that keyup would send click + change on the now unchecked radio.
	h.activation.blur( 'red' )
	const late = harness( { selected: 'red' } )
	late.keydown( 'red' )
	late.activation.blur( 'red' )
	late.keyup( 'red' )
	assert.ok( late.state.prevented.includes( 'keyup:red' ), 'The keyup is cancelled even after the press ended on blur.' )
} )

test( 'Space on an unselected radio and arrow moves keep their native one-request path', () => {
	const h = harness( { selected: null } )
	h.keydown( 'blue' )
	assert.deepEqual( h.state.prevented, [], 'Not cancelled: the browser selects it.' )
	h.select( 'blue' )
	h.keyup( 'blue' )
	// Arrow key: the browser checks the next radio and fires click (model not yet selected) then change.
	h.activation.keydown( { key: 'ArrowDown', preventDefault() { throw new Error( 'arrow must not be cancelled' ) } }, 'blue' )
	h.select( 'green' )
	assert.deepEqual( h.state.calls, [ 'blue', 'green' ] )
	assert.equal( h.state.selected, 'green' )
} )

test( 'a click on the selected radio turns it off once; a click+change pair never undoes a selection', () => {
	const h = harness( { selected: 'red' } )
	h.clickChecked( 'red' )
	assert.deepEqual( [ h.state.calls, h.state.selected ], [ [ 'red' ], null ] )
	h.activation.change( { type: 'change', target: { checked: true }, preventDefault() {} }, 'blue' )
	h.activation.click( { type: 'click', preventDefault() {} }, 'blue' )
	assert.deepEqual( h.state.calls, [ 'red', 'blue' ], 'change then click in one task selects once.' )
	h.flush()
} )

test( 'checkboxes toggle on change only and ignore Space handling', () => {
	const h = harness( { radio: false, selected: 'red' } )
	h.keydown( 'red' )
	assert.deepEqual( h.state.prevented, [] )
	h.activation.click( { type: 'click', preventDefault() {} }, 'red' )
	h.activation.change( { type: 'change', target: { checked: false }, preventDefault() {} }, 'red' )
	assert.deepEqual( h.state.calls, [ 'red' ] )
	assert.equal( h.state.selected.has( 'red' ), false )
} )

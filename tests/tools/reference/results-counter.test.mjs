// Runs the published results-counter recipe against native events shaped like the real
// `xfacets:results-updated`: one event per results container, the same frozen detail, and a
// zero-match update. Run by tests/test-hook-contract-reference.php, or directly:
//   node --test tests/tools/reference/results-counter.test.mjs
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import vm from 'node:vm'

const recipe = readFileSync( new URL( './recipes/results-counter.js', import.meta.url ), 'utf8' )

function page() {
	const document = new EventTarget()
	const counter = { textContent: 'server count', writes: 0 }
	const proxy = new Proxy( counter, {
		set( target, key, value ) {
			if ( 'textContent' === key ) target.writes++
			target[ key ] = value
			return true
		},
	} )
	document.querySelector = ( selector ) => ( '.my-product-counter' === selector ? proxy : null )
	vm.runInNewContext( recipe, { document } )
	// Two results containers. Node has no DOM tree, so each container's event is handed to
	// `document` as bubbling would deliver it, with the same frozen detail object.
	const dispatch = ( detail ) => {
		const frozen = Object.freeze( { contract: 1, source: 'manual', page: 1, perPage: 12, sort: 'relevance', ...detail } )
		for ( let container = 0; container < 2; container++ ) {
			document.dispatchEvent( new CustomEvent( 'xfacets:results-updated', { detail: frozen, bubbles: true } ) )
		}
	}
	return { counter, dispatch }
}

test( 'one update per listing, although every container sends the event', () => {
	const { counter, dispatch } = page()
	dispatch( { requestId: 0, count: 42 } )
	assert.equal( counter.textContent, '42 products' )
	assert.equal( counter.writes, 1, 'The page-load update (requestId 0) was applied twice.' )
	dispatch( { requestId: 3, count: 7 } )
	assert.equal( counter.textContent, '7 products' )
	assert.equal( counter.writes, 2 )
} )

test( 'zero matches is a normal update', () => {
	const { counter, dispatch } = page()
	dispatch( { requestId: 5, count: 0 } )
	assert.equal( counter.textContent, 'No products match' )
	assert.equal( counter.writes, 1 )
} )

// XFT-144 storefront order: the widget renders in the server's explicit `facet_order`, never in
// object-key order, and a refinement response cannot move a control.
import test from 'node:test'
import assert from 'node:assert/strict'
import { orderFacets } from './src/facet-order.js'

const facets = {
	search: { id: 168, slug: 'search', form_id: 84 },
	'price-range': { id: 167, slug: 'price-range', form_id: 84 },
	brand: { id: 111, slug: 'brand', form_id: 84 },
	color: { id: 171, slug: 'color', form_id: 84 },
	cat: { id: 181, slug: 'cat', form_id: 84 },
}

test( 'facets follow the explicit order', () => {
	assert.deepEqual( orderFacets( facets, [ 168, 171, 111, 167, 181 ] ).map( ( f ) => f.id ), [ 168, 171, 111, 167, 181 ] )
} )

test( 'without an order the original order is kept', () => {
	assert.deepEqual( orderFacets( facets, [] ).map( ( f ) => f.id ), [ 168, 167, 111, 171, 181 ] )
	assert.deepEqual( orderFacets( facets, undefined ).map( ( f ) => f.id ), [ 168, 167, 111, 171, 181 ] )
} )

test( 'facets missing from the order follow it in their original order', () => {
	assert.deepEqual( orderFacets( facets, [ 171, 168 ] ).map( ( f ) => f.id ), [ 171, 168, 167, 111, 181 ] )
	assert.deepEqual( orderFacets( facets, [ '171', 999, 168 ] ).map( ( f ) => f.id ), [ 171, 168, 167, 111, 181 ] )
} )

test( 'integer-like slugs cannot reorder the widget', () => {
	// JavaScript enumerates integer-like keys first and ascending, whatever the insertion order.
	const numeric = { search: { id: 168 }, 2024: { id: 5 }, 10: { id: 6 } }
	assert.deepEqual( Object.values( numeric ).map( ( f ) => f.id ), [ 6, 5, 168 ] )
	assert.deepEqual( orderFacets( numeric, [ 168, 5, 6 ] ).map( ( f ) => f.id ), [ 168, 5, 6 ] )
} )

test( 'a refinement that replaces values keeps every position', () => {
	const order = [ 168, 171, 111, 167, 181 ]
	const before = orderFacets( facets, order ).map( ( f ) => f.slug )
	const refined = Object.fromEntries( Object.entries( facets ).map( ( [ slug, facet ] ) => [ slug, { ...facet, values: [ 'x' ], selected_values: [] } ] ) )
	assert.deepEqual( orderFacets( refined, order ).map( ( f ) => f.slug ), before )
} )

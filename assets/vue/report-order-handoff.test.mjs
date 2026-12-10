// XFT-181 QA: the Popular Facets report and the facet editor share the Filter forms page. When the
// report stores a new default order while the editor has a category open that inherits it, the
// editor must read that category again — locked while it reads — before anything can be dragged.
// Otherwise it keeps the old list at version 0, and a drag stores that stale list as the category's
// own order (the order manager cannot tell: an inherited order keeps version 0).
//
// Runs the real `useCategoryOrder` composable and `adoptReportOrder` against a stubbed admin-ajax
// that behaves like the order manager for these actions.
import test from 'node:test'
import assert from 'node:assert/strict'
import { register } from 'node:module'

// The composables import through the Vite `@/` alias and without extensions.
const src = new URL( './src/', import.meta.url ).href
register( 'data:text/javascript,' + encodeURIComponent( `
export async function resolve( specifier, context, next ) {
	if ( specifier.startsWith( '@/' ) ) {
		const target = new URL( specifier.slice( 2 ), ${ JSON.stringify( src ) } ).href
		return next( /\\.(m?js|vue)$/.test( target ) ? target : target + '.js', context )
	}
	return next( specifier, context )
}` ) )

const { reactive, nextTick } = await import( 'vue' )
const { useCategoryOrder } = await import( './src/composables/useCategoryOrder.js' )
const { adoptReportOrder } = await import( './src/apps/admin/filter-form-tabs.js' )

/** The stored orders of form 84: the shared default, and category 21 without an order of its own. */
function server() {
	const stored = { default: [ 10, 11, 12 ], manual: null, version: 0 }
	const calls = []
	const pending = []
	const order = () => ( { order: stored.manual || stored.default, pins: [], hidden: [], hidden_known: true, version: stored.version, mode: stored.manual ? 'manual' : 'configured', source: stored.manual ? 'manual' : 'configured' } )
	const handlers = {
		xfacets_facet_order_state: () => ( { order: order() } ),
		xfacets_facet_order_list: () => ( { items: [], total: 0, page: 1, page_size: 20 } ),
		xfacets_facet_order_categories: () => ( { items: [], more: false, page: 1 } ),
		// Like the manager: a matching version is accepted and becomes a manual order.
		xfacets_facet_order_reorder: ( body ) => {
			if ( Number( body.get( 'version' ) ) !== stored.version ) return { error: 409 }
			stored.manual = body.get( 'order' ).split( ',' ).map( Number )
			stored.version++
			return { order: order() }
		},
	}
	globalThis.fetch = async ( url, { body } ) => {
		const action = body.get( 'action' )
		calls.push( action )
		// Reads of the category state can be held open, to observe the editor while it reads.
		if ( 'xfacets_facet_order_state' === action && pending.hold ) await new Promise( ( resolve ) => pending.push( resolve ) )
		const data = handlers[ action ]( body )
		const ok = ! data.error
		return { ok, status: ok ? 200 : data.error, json: async () => ( ok ? { success: true, data } : { success: false, data: { code: 'xfacets_facet_order_conflict' } } ) }
	}
	return { stored, calls, pending }
}

function editor() {
	globalThis.window = { location: { href: 'http://shop.test/wp-admin/admin.php?page=xfacets-filter-forms' }, history: { state: null, replaceState() {} }, confirm: () => true }
	const config = { ajax_url: '/wp-admin/admin-ajax.php', order_nonce: 'n', category_order: { admin_language: 'en', url_key: 'xfacets_category', selection: null, rejected: false } }
	const category = reactive( useCategoryOrder( config, ( key ) => key, () => 84 ) )
	const facets = { 10: { id: 10, order: 0 }, 11: { id: 11, order: 1 }, 12: { id: 12, order: 2 } }
	// FilterFormApp's lock for the open category's list.
	const locked = () => Boolean( category.busy ) || ( !! category.scope && ( category.loading || ! category.state ) )
	return { category, facets, locked }
}

const settle = async () => {
	for ( let i = 0; i < 5; i++ ) await nextTick()
}

test( 'an open inherited category adopts the new default order, locked while it is read', async () => {
	const { stored, calls, pending } = server()
	const { category, facets, locked } = editor()
	category.open( { category_id: 21, category: 'Shoes', lang: 'en' } )
	await settle()
	assert.deepEqual( [ category.state.order, category.state.version, category.state.source ], [ [ 10, 11, 12 ], 0, 'configured' ] )

	// The report stores [12, 10, 11] as the default order and tells the editor.
	stored.default = [ 12, 10, 11 ]
	pending.hold = true
	const adopted = adoptReportOrder( { scope: { lang: 'en', form_id: 84, category_id: 0 }, result: { default: { changed: true, form_order: [ 12, 10, 11 ] } } }, facets, category )
	assert.equal( adopted, true )
	assert.deepEqual( Object.values( facets ).sort( ( a, b ) => a.order - b.order ).map( ( f ) => f.id ), [ 12, 10, 11 ] )
	// Until the read answers, the old list cannot be dragged.
	assert.equal( locked(), true )
	pending.hold = false
	pending.splice( 0 ).forEach( ( resolve ) => resolve() )
	await settle()

	assert.deepEqual( [ category.state.order, category.state.source, locked() ], [ [ 12, 10, 11 ], 'configured', false ] )
	assert.equal( calls.filter( ( action ) => 'xfacets_facet_order_state' === action ).length, 2 )

	// A drag now starts from the order shown, which is the stored one.
	await category.run( 'reorder', { order: '10,12,11' } )
	assert.deepEqual( [ stored.manual, category.state.order ], [ [ 10, 12, 11 ], [ 10, 12, 11 ] ] )
} )

test( 'without the read the stale list would have been stored as the category order', async () => {
	// The failure the read prevents, against the same stub: version 0 does not change when the
	// inherited default does, so the manager accepts a drag of the old list.
	const { stored } = server()
	const { category } = editor()
	category.open( { category_id: 21, category: 'Shoes', lang: 'en' } )
	await settle()
	stored.default = [ 12, 10, 11 ]
	await category.run( 'reorder', { order: '11,10,12' } )
	assert.deepEqual( stored.manual, [ 11, 10, 12 ] )
} )

test( 'a default change with no open category reads nothing; a category change rereads it and the own orders', async () => {
	const { calls } = server()
	const { category, facets } = editor()
	adoptReportOrder( { scope: { category_id: 0 }, result: { default: { form_order: [ 12, 10, 11 ] } } }, facets, category )
	await settle()
	assert.deepEqual( calls, [] )

	category.open( { category_id: 21, category: 'Shoes', lang: 'en' } )
	await settle()
	calls.length = 0
	adoptReportOrder( { scope: { lang: 'en', form_id: 84, category_id: 21 }, result: {} }, facets, category )
	await settle()
	assert.deepEqual( calls.sort(), [ 'xfacets_facet_order_list', 'xfacets_facet_order_state' ] )
} )

test( 'a default order the editor cannot take over still rereads the open category', async () => {
	const { calls } = server()
	const { category, facets } = editor()
	category.open( { category_id: 21, category: 'Shoes', lang: 'en' } )
	await settle()
	calls.length = 0
	assert.equal( adoptReportOrder( { scope: { category_id: 0 }, result: { default: { form_order: [ 12, 10 ] } } }, facets, category ), false )
	await settle()
	assert.deepEqual( calls, [ 'xfacets_facet_order_state' ] )
} )

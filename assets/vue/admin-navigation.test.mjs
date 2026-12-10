// XFT-181 admin placement: the shared navigation order, the Filter forms tabs, and the editor
// taking over an order the Popular Facets report stored instead of keeping the one it loaded.
import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { applyStoredOrder, filterFormTabParams, normalizeFilterFormTab, reportRequestConfig } from './src/apps/admin/filter-form-tabs.js'
import { replaceUrlParams } from './src/apps/admin/url-state.js'

const source = ( path ) => readFileSync( new URL( path, import.meta.url ), 'utf8' )

test( 'every app bar lists Filter forms, Elastic Server, Sync, Settings, with no hidden item', () => {
	const bar = source( './src/components/admin/AppBar.vue' )
	const nav = bar.slice( bar.indexOf( '<nav' ), bar.indexOf( '</nav>' ) )
	assert.deepEqual( [ ...nav.matchAll( /:href="urls\.(\w+)"/g ) ].map( ( match ) => match[ 1 ] ), [ 'filter_forms', 'elastic_server', 'sync', 'settings' ] )
	assert.equal( /v-if|v-show/.test( nav ), false )
	for ( const app of [ 'FilterFormApp', 'ElasticServerAdminApp', 'SyncAdminApp', 'SettingsAdminApp' ] ) {
		const appSource = source( `./src/apps/admin/${ app }.vue` )
		assert.match( appSource, /<AppBar[\s\S]*?active=/, `${ app } has no app bar` )
		assert.equal( appSource.includes( 'elastic-server-visible' ), false, `${ app } can still hide Elastic Server` )
	}
} )

test( 'the moved tabs live on their new pages only', () => {
	const settings = source( './src/apps/admin/SettingsAdminApp.vue' )
	assert.equal( /popular-facets|FacetUsageTab|ConnectionTab|ElasticServerTab/.test( settings ), false )
	assert.match( settings, /name="settings_section" value="settings"/ )
	const elastic = source( './src/apps/admin/ElasticServerAdminApp.vue' )
	assert.match( elastic, /<TabPanel name="connection"[\s\S]*?<form[^>]*method="post"[\s\S]*?name="settings_section" value="connection"[\s\S]*?<ConnectionTab/ )
	// The connection form wraps the Connection tab only; no other tab can submit into it.
	assert.equal( ( elastic.match( /<form/g ) || [] ).length, 1 )
	const forms = source( './src/apps/admin/FilterFormApp.vue' )
	assert.match( forms, /<TabPanel name="popular-facets"[\s\S]*?<FacetUsageTab/ )
} )

test( 'the Filter forms page opens the editor unless Popular Facets is named', () => {
	assert.equal( normalizeFilterFormTab( 'popular-facets' ), 'popular-facets' )
	for ( const tab of [ 'facets', '', undefined, 'server', 'POPULAR-FACETS' ] ) {
		assert.equal( normalizeFilterFormTab( tab ), 'facets' )
	}
} )

test( 'switching tabs keeps the report view and the editor category in the URL', () => {
	const calls = []
	const win = {
		location: { href: 'http://shop.test/wp-admin/admin.php?page=xfacets-filter-forms&tab=popular-facets&xfacets_pf_category=88&xfacets_pf_lang=de&xfacets_pf_range=7&xfacets_category=21' },
		history: { state: null, replaceState: ( ...args ) => calls.push( args ) },
	}
	replaceUrlParams( filterFormTabParams( 'facets' ), win )
	assert.equal( String( calls[ 0 ][ 2 ] ), 'http://shop.test/wp-admin/admin.php?page=xfacets-filter-forms&xfacets_pf_category=88&xfacets_pf_lang=de&xfacets_pf_range=7&xfacets_category=21' )
	win.location.href = String( calls[ 0 ][ 2 ] )
	replaceUrlParams( filterFormTabParams( 'popular-facets' ), win )
	assert.equal( String( calls[ 1 ][ 2 ] ), 'http://shop.test/wp-admin/admin.php?page=xfacets-filter-forms&xfacets_pf_category=88&xfacets_pf_lang=de&xfacets_pf_range=7&xfacets_category=21&tab=popular-facets' )
} )

test( 'the report on Filter forms sends the xfacets nonce, not the editor nonce', () => {
	assert.deepEqual(
		reportRequestConfig( { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'editor-nonce', order_nonce: 'xfacets-nonce' } ),
		{ ajax_url: '/wp-admin/admin-ajax.php', nonce: 'xfacets-nonce' }
	)
} )

test( 'the editor takes over the default order the report stored', () => {
	const facets = { 10: { id: 10, order: 0 }, 11: { id: 11, order: 1 }, 12: { id: 12, order: 2 } }
	assert.equal( applyStoredOrder( facets, [ 12, 10, 11 ] ), true )
	assert.deepEqual( Object.values( facets ).sort( ( a, b ) => a.order - b.order ).map( ( facet ) => facet.id ), [ 12, 10, 11 ] )
} )

test( 'a stored order that does not match the editor changes nothing', () => {
	const fresh = () => ( { 10: { id: 10, order: 0 }, 11: { id: 11, order: 1 } } )
	for ( const order of [ undefined, null, [ 11 ], [ 11, 10, 12 ], [ 11, 12 ], [ 10, 10 ], 'x' ] ) {
		const facets = fresh()
		assert.equal( applyStoredOrder( facets, order ), false, JSON.stringify( order ) )
		assert.deepEqual( facets, fresh() )
	}
} )

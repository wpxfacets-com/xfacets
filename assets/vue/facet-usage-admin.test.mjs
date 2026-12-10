// XFT-143 admin report view helpers: rates are never invented, states map to distinct banners,
// and the CSV link carries exactly the selected context and period.
import test from 'node:test'
import assert from 'node:assert/strict'
import { replaceUrlParams } from './src/apps/admin/url-state.js'
import { canMove, editorRows, inLanguage, shownIds, swapped } from './src/apps/admin/category-order.js'
import { EXPORTABLE_STATES, categoryOptions, contextKey, exportUrl, formatRate, initialSelection, movement, selectionParams, rateCell, reportStatus } from './src/apps/admin/elastic-server/facet-usage-report.js'

test( 'rates use integer basis-point arithmetic', () => {
	assert.equal( formatRate( 2950 ), '29.50%' )
	assert.equal( formatRate( 3050 ), '30.50%' )
	assert.equal( formatRate( 5 ), '0.05%' )
	assert.equal( formatRate( 0 ), '0.00%' )
	assert.equal( formatRate( 10000 ), '100.00%' )
	assert.equal( formatRate( null ), null )
	assert.equal( formatRate( -1 ), null )
	assert.equal( formatRate( 12.5 ), null )
} )

test( 'an inconsistent row never shows a rate, even if one is present', () => {
	assert.deepEqual( rateCell( { status: 'inconsistent', rate_bp: 10666 } ), { label: 'Used exceeds eligible', rate: null, width: 0 } )
	assert.deepEqual( rateCell( { status: 'not_measured', rate_bp: null } ), { label: 'Not measured', rate: null, width: 0 } )
	assert.deepEqual( rateCell( { status: 'measured', rate_bp: 0 } ), { label: '', rate: '0.00%', width: 0 } )
	assert.deepEqual( rateCell( { status: 'measured', rate_bp: 3000 } ), { label: '', rate: '30.00%', width: 30 } )
} )

test( 'each report state has its own banner and only measured states export', () => {
	const tones = Object.fromEntries( [ 'ok', 'insufficient', 'stale', 'inconsistent', 'no_data' ].map( ( state ) => [ state, reportStatus( { state } ) ] ) )
	assert.equal( new Set( Object.values( tones ).map( ( s ) => s.title ) ).size, 5 )
	assert.equal( tones.ok.tone, 'success' )
	assert.equal( tones.inconsistent.tone, 'error' )
	assert.equal( tones.no_data.title, 'No measured data' )
	assert.deepEqual( EXPORTABLE_STATES, [ 'ok', 'insufficient', 'stale', 'inconsistent' ] )
} )

test( 'the tab opens on No cat in the default catalogue language, never a measured context', () => {
	const config = { form_id: 84, default_language: 'en', languages: [ { language: 'en', locale: 'en_US' }, { language: 'de', locale: 'de_DE' } ] }
	assert.deepEqual( initialSelection( config, 'No cat' ), { lang: 'en', form_id: 84, category_id: 0, category: 'No cat' } )
	// No resolvable or active default language: nothing is guessed from the list.
	assert.equal( initialSelection( { ...config, default_language: '' }, 'No cat' ), null )
	assert.equal( initialSelection( { ...config, default_language: 'fr' }, 'No cat' ), null )
	assert.equal( initialSelection( { form_id: 84, default_language: 'en' }, 'No cat' ), null )
	// No cat has its own empty state: it is not a category.
	assert.equal( reportStatus( { state: 'no_data' }, true ).detail, 'No eligible sessions in this period.' )
	assert.equal( reportStatus( { state: 'no_data' } ).detail, 'This category has no eligible sessions in this period.' )
} )

test( 'a report named by the URL is restored, and the URL carries only what differs from the default', () => {
	const keys = { category: 'xfacets_pf_category', lang: 'xfacets_pf_lang', range: 'xfacets_pf_range' }
	const config = { form_id: 84, default_language: 'en', url_keys: keys, languages: [ { language: 'en' }, { language: 'de' } ] }
	const asked = { lang: 'de', category_id: 88, category: 'Smartphones', range: 7, rejected: false }
	assert.deepEqual( initialSelection( { ...config, selection: asked }, 'No cat' ), { lang: 'de', form_id: 84, category_id: 88, category: 'Smartphones' } )
	assert.deepEqual( initialSelection( { ...config, selection: { ...asked, category_id: 0, category: '' } }, 'No cat' ), { lang: 'de', form_id: 84, category_id: 0, category: 'No cat' } )
	// A language the catalogue no longer has is not restored.
	assert.deepEqual( initialSelection( { ...config, selection: { ...asked, lang: 'fr' } }, 'No cat' ), { lang: 'en', form_id: 84, category_id: 0, category: 'No cat' } )
	assert.deepEqual( selectionParams( config, { lang: 'de', category_id: 88 }, 7 ), { xfacets_pf_category: 88, xfacets_pf_lang: 'de', xfacets_pf_range: 7 } )
	assert.deepEqual( selectionParams( config, { lang: 'en', category_id: 0 }, 30 ), { xfacets_pf_category: null, xfacets_pf_lang: null, xfacets_pf_range: null } )

	const calls = []
	const win = { location: { href: 'http://shop.test/wp-admin/admin.php?page=xfacets-settings&tab=popular-facets&lang=de&xfacets_pf_range=7' }, history: { state: { a: 1 }, replaceState: ( ...args ) => calls.push( args ) } }
	replaceUrlParams( { xfacets_pf_category: 88, xfacets_pf_range: null }, win )
	assert.equal( calls.length, 1 )
	assert.deepEqual( calls[ 0 ][ 0 ], { a: 1 } )
	assert.equal( String( calls[ 0 ][ 2 ] ), 'http://shop.test/wp-admin/admin.php?page=xfacets-settings&tab=popular-facets&lang=de&xfacets_pf_category=88' )
} )

test( 'the category selector offers only the selected language and keeps the selection listed', () => {
	const items = [ { category_id: 21, category: 'Phones', lang: 'en' }, { category_id: 88, category: 'Smartphones', lang: 'de' } ]
	assert.deepEqual( categoryOptions( items, { lang: 'de', category_id: 0 } ).map( ( i ) => i.category_id ), [ 88 ] )
	assert.deepEqual( categoryOptions( items, { lang: 'en', category_id: 21, category: 'Phones' } ).map( ( i ) => i.category_id ), [ 21 ] )
	// A search or page without the selected category keeps it selectable, once.
	assert.deepEqual( categoryOptions( [], { lang: 'en', category_id: 24, category: 'Clothes' } ), [ { category_id: 24, category: 'Clothes', lang: 'en' } ] )
	assert.deepEqual( categoryOptions( null, { lang: 'en', category_id: 0 } ), [] )
} )

test( 'movement compares current and suggested positions', () => {
	const current = [ 168, 167, 111, 169 ]
	const suggested = [ 168, 111, 167, 169 ]
	assert.equal( movement( current, suggested, 111 ), 1 )
	assert.equal( movement( current, suggested, 167 ), -1 )
	assert.equal( movement( current, suggested, 169 ), 0 )
	assert.equal( movement( current, suggested, 999 ), 0 )
} )

test( 'the export link names exactly the selected context and period', () => {
	const url = exportUrl( 'https://shop.example/wp-admin/admin-ajax.php?action=xfacets_facet_usage_export', 'abc123', 90, { lang: 'de', form_id: 84, category_id: 88 } )
	const parsed = new URL( url )
	assert.equal( parsed.searchParams.get( 'action' ), 'xfacets_facet_usage_export' )
	assert.deepEqual( [ ...parsed.searchParams.keys() ].sort(), [ '_xfacets_nonce', 'action', 'category_id', 'form_id', 'lang', 'range' ] )
	assert.equal( parsed.searchParams.get( 'range' ), '90' )
	assert.equal( parsed.searchParams.get( 'lang' ), 'de' )
	assert.equal( contextKey( { lang: 'de', form_id: 84, category_id: 88 } ), 'de|84|88' )
	assert.equal( contextKey( null ), '' )
} )

test( 'order helpers: pins, order equality and error titles', async () => {
	const { orderErrorTitle, pinsMap, sameOrder } = await import( './src/apps/admin/elastic-server/facet-usage-report.js' )
	assert.deepEqual( pinsMap( [] ), {} )
	assert.deepEqual( pinsMap( { 194: 2 } ), { 194: 2 } )
	assert.deepEqual( pinsMap( null ), {} )
	assert.equal( sameOrder( [ 1, 2 ], [ 1, 2 ] ), true )
	assert.equal( sameOrder( [ 1, 2 ], [ '1', '2' ] ), true )
	assert.equal( sameOrder( [ 1, 2 ], [ 2, 1 ] ), false )
	assert.equal( sameOrder( [ 1 ], null ), false )
	assert.match( orderErrorTitle( { data: { code: 'xfacets_facet_order_conflict' } } ), /changed elsewhere/ )
	assert.match( orderErrorTitle( { data: { code: 'xfacets_facet_order_no_suggestion' } } ), /no suggested order/ )
	assert.equal( orderErrorTitle( new Error( 'x' ) ), 'The facet order could not be changed.' )
} )

test( 'the one editor list shows the shared order, or a category\'s shown facets first', () => {
	const facets = [ { id: 1, title: 'Category' }, { id: '2', title: 'Price' }, { id: 3, title: 'Size' }, { id: 4, title: 'Fill' }, { id: 5, title: 'Colour' } ]
	// All categories: every facet, in the shared order, all movable.
	assert.deepEqual( editorRows( facets, null ).map( ( row ) => [ row.facet.id, row.shown ] ), [ [ 1, true ], [ '2', true ], [ 3, true ], [ 4, true ], [ 5, true ] ] )
	// A category: its order over the facets shoppers see; the hidden category facet (not rendered)
	// and the facet without values follow, without a position.
	const order = { order: [ 5, 2, 3, 4 ], pins: { 2: 2 }, hidden: [ 4 ] }
	const rows = editorRows( facets, order )
	assert.deepEqual( rows.map( ( row ) => [ Number( row.facet.id ), row.shown, row.pinned, row.empty ] ), [ [ 5, true, false, false ], [ 2, true, true, false ], [ 3, true, false, false ], [ 1, false, false, false ], [ 4, false, false, true ] ] )
	assert.deepEqual( shownIds( rows ), [ 5, 2, 3 ] )
	// A deleted facet still named by a stored order is ignored; an empty state shows nothing as placed.
	assert.deepEqual( shownIds( editorRows( facets, { order: [ 9, 3 ], pins: [], hidden: [] } ) ), [ 3 ] )
	assert.deepEqual( shownIds( editorRows( facets, { order: [], pins: [], hidden: [] } ) ), [] )

	// Keyboard moves skip pinned rows and never leave the shown rows.
	assert.deepEqual( [ canMove( rows, 0, 1 ), canMove( rows, 0, -1 ), canMove( rows, 1, 1 ), canMove( rows, 2, -1 ), canMove( rows, 2, 1 ), canMove( rows, 3, -1 ) ], [ true, false, false, true, false, false ] )
	assert.deepEqual( swapped( [ 1, 2, 3 ], 2, -1 ), [ 1, 3, 2 ] )
	assert.deepEqual( swapped( [ 1, 2, 3 ], 2, 1 ), [ 1, 2, 3 ] )
	// A category is offered only in the language the admin works in; '' offers every language.
	assert.deepEqual( [ inLanguage( { lang: 'de' }, 'de' ), inLanguage( { lang: 'en' }, 'de' ), inLanguage( { lang: 'en' }, '' ), inLanguage( { lang: '' }, '' ), inLanguage( null, '' ) ], [ true, false, true, false, false ] )
} )

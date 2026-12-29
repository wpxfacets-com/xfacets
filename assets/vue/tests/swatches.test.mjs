// Storefront swatches, accessible include control, button value layout, and admin swatch helpers.
// The real single-file components are compiled with Vue's SFC compiler and rendered (SSR) with
// the real Pinia store and vue-i18n via the shared storefront harness.
// Native DOM events (label clicks, Space, arrow keys) are exercised in a real Chrome by
// `tests/integration/swatches/storefront-browser.mjs`; this file covers markup, predicates and the
// request contract of the helpers.
// Run: node --test assets/vue/tests/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'
import {
	browser,
	BUCKETS,
	resetBrowser,
	respond,
	settle,
	facet,
	page,
	render,
	buttons,
	excludeButtons,
	chipsOf,
	state,
	lastRequest,
	url,
	assertDisjoint,
	useSearchStore,
	SOURCES,
	offersValueExclusion,
	offersSwatches,
	isRenderableSwatch,
	useRefinementListFacet,
	useAppliedFacet,
	RefinementListFacet,
	AppliedFilters,
	exclusionChipPosition,
	restoreExclusionChipFocus,
} from './helpers/storefront-harness.mjs'

const { createSSRApp } = await import( 'vue' )
const { renderToString } = await import( 'vue/server-renderer' )
const swatches = await import( '../src/apps/admin/swatches.js' )
const { normalizeFilterFormTab, filterFormTabParams } = await import( '../src/apps/admin/filter-form-tabs.js' )

const BLACK = { type: 'color', color: '#222222' }
const COTTON = { type: 'image', src: 'https://shop.test/wp-content/uploads/cotton-150x150.jpg', width: 150, height: 150 }

/** One rendered row per value: its include label and the exclude button after it. */
function rows( html ) {
	return [ ...html.matchAll( /<div class="facet-row[^"]*">(.*?)<\/div>(?=<div class="facet-row|<!--\]-->|<\/div>)/gs ) ].map( ( match ) => match[ 0 ] )
}

async function renderSwatchFacet( extra, values, hydrated = [ [], [] ] ) {
	BUCKETS.brand = values
	const { store, pinia } = await page( { facets: [ facet( 1, 'brand', { use_swatches: true, source: 'product_attribute', ...extra } ) ], hydrated: { brand: hydrated } } )
	return { html: await render( RefinementListFacet, { facet: store.facets.brand }, pinia ), store, pinia }
}

test( 'mapped values show a decorative swatch; labels, counts and unmapped rows are unchanged', async () => {
	const { html } = await renderSwatchFacet( {}, [
		{ slug: 'black', label: 'Black', count: 4, swatch: BLACK },
		{ slug: 'cotton', label: 'Cotton', count: 3, swatch: COTTON },
		{ slug: 'burgundy', label: 'Burgundy', count: 7 },
	], [ [ 'black' ], [] ] )
	assert.match( html, /<span class="facet-swatch facet-swatch--color" data-value="black" style="background-color:#222222;" aria-hidden="true"><\/span><span class="facet-label">Black<\/span><span class="facet-counter">4<\/span>/ )
	assert.match( html, /<span class="facet-swatch facet-swatch--image" aria-hidden="true"><img src="https:\/\/shop\.test\/wp-content\/uploads\/cotton-150x150\.jpg" alt(="")? width="20" height="20" loading="lazy" decoding="async"><\/span><span class="facet-label">Cotton<\/span>/ )
	assert.match( html, /value="burgundy" data-value="burgundy"><i class="xfacets-refinement-list-icon" data-value="burgundy" aria-hidden="true">(<!--v-if-->)?<\/i>(<!--v-if-->)?<span class="facet-label">Burgundy<\/span>/ )
	assert.equal( ( html.match( /facet-swatch facet-swatch--/g ) || [] ).length, 2, 'Only mapped values get a swatch.' )
	// Selection stays shown by the check icon and the native checked state, not by color.
	assert.match( html, /<input class="facet-input" type="checkbox" value="black" data-value="black" checked><i class="xfacets-refinement-list-icon on" data-value="black" aria-hidden="true">(<!--\[-->)?✓/ )
	assert.match( html, /class="facet-row has-exclude has-swatch"/ )
} )

test( 'no swatch renders when the facet is opted out, unsupported, or the swatch is not renderable', async () => {
	const values = [ { slug: 'black', label: 'Black', count: 4, swatch: BLACK } ]
	for ( const [ label, extra ] of Object.entries( {
		'opted out': { use_swatches: false },
		'string flag': { use_swatches: 'true' },
		'range type': { type: 'range' },
	} ) ) {
		const { html } = await renderSwatchFacet( extra, values )
		assert.doesNotMatch( html, /facet-swatch/, label )
	}
	for ( const swatch of [ { type: 'color', color: 'red' }, { type: 'color', color: '#22222' }, { type: 'image', src: 'javascript:alert(1)' }, { type: 'text', text: 'B' }, 'black', null ] ) {
		const { html } = await renderSwatchFacet( {}, [ { slug: 'black', label: 'Black', count: 4, swatch } ] )
		assert.doesNotMatch( html, /facet-swatch/, JSON.stringify( swatch ) )
		assert.match( html, /<span class="facet-label">Black<\/span>/ )
	}
} )

test( 'the include control is a native input inside a label; exclusion stays a sibling outside it', async () => {
	const { html } = await renderSwatchFacet( { enable_exclude: true }, [ { slug: 'black', label: 'Black', count: 4, swatch: BLACK } ], [ [], [ 'black' ] ] )
	assert.match( html, /<div class="facet-row excluded has-exclude has-swatch"><label class="facet-checkbox"><input class="facet-input" type="checkbox" value="black" data-value="black">.*?<\/label><button type="button" class="facet-exclude is-active" data-value="black" aria-pressed="true" aria-label="Exclude Black"/ )
	assert.doesNotMatch( html, /<label[^>]*>(?:(?!<\/label>).)*<button/s, 'No button inside the label.' )
} )

test( 'radio facets render native radios, one group per mounted component', async () => {
	BUCKETS.brand = [ { slug: 'black', label: 'Black', count: 4, swatch: BLACK }, { slug: 'white', label: 'White', count: 2 } ]
	const { store, pinia } = await page( { facets: [ facet( 1, 'brand', { use_swatches: true, display_type: 'radio', enable_exclude: false } ) ], hydrated: { brand: [ [ 'white' ], [] ] } } )
	const first = await render( RefinementListFacet, { facet: store.facets.brand }, pinia )
	const second = await render( RefinementListFacet, { facet: store.facets.brand }, pinia )
	const names = ( html ) => [ ...new Set( [ ...html.matchAll( /<input class="facet-input" type="radio" name="([^"]+)"/g ) ].map( ( m ) => m[ 1 ] ) ) ]
	assert.equal( names( first ).length, 1, 'One group per component.' )
	assert.notEqual( names( first )[ 0 ], names( second )[ 0 ], 'Two mounted copies never share a group.' )
	assert.match( names( first )[ 0 ], /^xfacets-r-84-brand-\d+$/ )
	assert.match( first, /<label class="facet-radio"><input class="facet-input" type="radio" name="[^"]+" value="white" data-value="white" checked>/ )
	assert.match( first, /facet-swatch--color/ )
	assert.doesNotMatch( first, /facet-exclude/, 'Radios never offer exclusion.' )
} )

test( 'a literal 0 value with a swatch keeps its exact value and state', async () => {
	const { html } = await renderSwatchFacet( { source: 'meta_field' }, [ { slug: 0, label: '0', count: 2, swatch: BLACK }, { slug: 7, label: '7', count: 1 } ], [ [ '0' ], [] ] )
	assert.match( html, /<input class="facet-input" type="checkbox" value="0" data-value="0" checked><i class="xfacets-refinement-list-icon on" data-value="0" aria-hidden="true">(<!--\[-->)?✓(<!--\]-->)?<\/i><span class="facet-swatch facet-swatch--color"/ )
} )

test( 'storefront predicates', () => {
	assert.equal( offersSwatches( { use_swatches: true, type: 'refinement_list', display_type: 'checkbox' } ), true )
	assert.equal( offersSwatches( { use_swatches: true, type: 'refinement_list', display_type: 'radio' } ), true )
	assert.equal( offersSwatches( { use_swatches: true, type: 'refinement_list', display_type: 'rating' } ), false )
	assert.equal( offersSwatches( { use_swatches: 1, type: 'refinement_list', display_type: 'checkbox' } ), false )
	assert.equal( offersSwatches( undefined ), false )
	assert.equal( isRenderableSwatch( BLACK ), true )
	assert.equal( isRenderableSwatch( COTTON ), true )
	assert.equal( isRenderableSwatch( { type: 'color', color: '#ABCDEF' } ), false, 'The server sends lower case; anything else is not trusted.' )
	assert.equal( isRenderableSwatch( { type: 'image', src: 'https://x.test/a b.jpg' } ), false )
	assert.equal( isRenderableSwatch( { type: 'image', src: 'data:image/png;base64,AAAA' } ), false )
} )

test( 'admin payload keeps meta values exact and sends only the server shape', () => {
	const draft = swatches.emptyDraft( 'pa_color' )
	draft.name = 'Black'
	draft.color = '#ABCDEF'
	draft.mappings = [
		{ ...swatches.emptyMapping( 'meta_field', 'product_color' ), value: ' Red ' },
		{ ...swatches.emptyMapping( 'meta_field', 'product_color' ), value: '0' },
		{ ...swatches.emptyMapping( 'product_attribute', 'pa_color' ), term_id: 42, term: { term_id: 42, slug: 'black', name: 'Black' } },
	]
	assert.deepEqual( swatches.swatchPayload( draft ), {
		name: 'Black', type: 'color', color: '#abcdef',
		mappings: [
			{ source: 'meta_field', field: 'product_color', value: ' Red ' },
			{ source: 'meta_field', field: 'product_color', value: '0' },
			{ source: 'product_attribute', field: 'pa_color', term_id: 42 },
		],
	} )
	assert.deepEqual( swatches.draftErrors( draft, ( s ) => s ), [] )
	draft.mappings.push( swatches.emptyMapping( 'meta_field', 'product_color' ) )
	draft.type = 'image'
	assert.deepEqual( swatches.draftErrors( draft, ( s ) => s ), [ 'Choose image', 'Mapped values' ] )
} )

test( 'suggestions merge byte-exact and never claim completeness early', () => {
	assert.deepEqual( swatches.mergeSuggestions( [ 'Red' ], [ 'red', 'Red', '0', 'Red ' ] ), [ 'Red', 'red', '0', 'Red ' ] )
	const t = ( s ) => s
	assert.equal( swatches.suggestionStatus( { complete: false, results: [] }, t ), 'Suggestions found so far — not a complete list.' )
	assert.equal( swatches.suggestionStatus( { complete: true, results: [] }, t ), 'No matching values found.' )
	assert.equal( swatches.suggestionStatus( { complete: true, results: [ 'Red' ] }, t ), 'All stored values were checked.' )
} )

test( 'admin table descriptions flag deleted terms and keep values exact', () => {
	const t = ( s ) => s
	assert.deepEqual( swatches.describeMapping( { source: 'product_attribute', field: 'pa_color', field_label: 'Color', term_id: 9, term: null }, t ), { source: 'Product attribute', field: 'Color', value: 'Term deleted', missing: true } )
	assert.deepEqual( swatches.describeMapping( { source: 'product_attribute', field: 'pa_color', field_label: 'Color', term_id: 9, term: { name: 'Schwarz', slug: 'black', lang: 'de' } }, t ).value, 'Schwarz · black (de)' )
	assert.deepEqual( swatches.describeMapping( { source: 'meta_field', field: 'product_color', value: '0' }, t ).value, '0' )
	const draft = swatches.draftFromSwatch( { id: 3, name: 'Cotton', type: 'image', image: { attachment_id: 0, thumb: '', missing: false, pending_url: 'https://other.test/c.jpg' }, mappings: [] } )
	assert.equal( draft.attachment_id, 0, 'A pending import still needs an image chosen.' )
	assert.deepEqual( swatches.draftErrors( { ...draft, name: 'Cotton' }, t ), [ 'Choose image' ] )
} )

test( 'the Swatches tab is a named tab of the Filter forms page', () => {
	assert.equal( normalizeFilterFormTab( 'swatches' ), 'swatches' )
	assert.equal( normalizeFilterFormTab( 'Swatches' ), 'facets' )
	assert.deepEqual( filterFormTabParams( 'swatches' ), { tab: 'swatches' } )
} )

// --- Admin components ------------------------------------------------------------------------

const { ADMIN_CONFIG_KEY } = await import( '../src/composables/useAdminConfig.js' )
const { default: FacetDisplayFields } = await import( '../src/components/admin/FacetDisplayFields.vue' )
const { default: SwatchesTab } = await import( '../src/components/admin/SwatchesTab.vue' )

const ADMIN = {
	display_types: [], i18n: {},
	enums: { search_fields: 'search_fields', taxonomy: 'taxonomy', meta_field: 'meta_field', woocommerce: 'woocommerce', product_attribute: 'product_attribute', product_specification: 'product_specification' },
}

async function renderAdmin( component, props ) {
	const app = createSSRApp( component, props )
	app.provide( ADMIN_CONFIG_KEY, ADMIN )
	return renderToString( app )
}

test( 'the facet editor offers only the swatch opt-in, and only where a mapping can match', async () => {
	const base = { display_type: 'checkbox', show_when: 'always', source_value: { product_attribute: 'pa_color', meta_field: 'color', taxonomy: 'pa_color', woocommerce: 'on-sale' }, use_swatches: false }
	const cases = [
		[ 'attribute checkbox', { source: 'product_attribute' }, true ],
		[ 'attribute radio', { source: 'product_attribute', display_type: 'radio' }, true ],
		[ 'meta checkbox', { source: 'meta_field' }, true ],
		[ 'taxonomy', { source: 'taxonomy' }, false ],
		[ 'woocommerce', { source: 'woocommerce' }, false ],
		[ 'rating', { source: 'meta_field', display_type: 'rating' }, false ],
	]
	for ( const [ label, extra, offered ] of cases ) {
		const html = await renderAdmin( FacetDisplayFields, { facet: { ...base, ...extra } } )
		assert.equal( /Use swatches for mapped values/.test( html ), offered, label )
		assert.doesNotMatch( html, /Add mapping|Swatch name/, label + ': no mapping controls in the facet editor' )
	}
	const html = await renderAdmin( FacetDisplayFields, { facet: { ...base, source: 'product_attribute' } } )
	assert.match( html, /<input type="checkbox" aria-labelledby="xf-facet-use-swatches-label" aria-describedby="xf-facet-use-swatches-hint">/ )
	assert.match( html, /Display a swatch when a mapping exists\. Other values keep their default appearance\./ )
} )

test( 'the Swatches tab lists previews, exact values, deleted terms and images awaiting selection', async () => {
	const library = {
		revision: 4, bytes: 2048,
		swatches: [
			{ id: 1, name: 'Black', type: 'color', color: '#222222', mappings: [
				{ source: 'product_attribute', field: 'pa_color', field_label: 'Color', term_id: 5, term: { term_id: 5, slug: 'black', name: 'Black', lang: 'en' } },
				{ source: 'product_attribute', field: 'pa_color', field_label: 'Color', term_id: 6, term: null },
				{ source: 'meta_field', field: 'product_color', value: '0' },
			] },
			{ id: 2, name: 'Cotton', type: 'image', image: { attachment_id: 0, thumb: '', missing: false, pending_url: 'https://other.test/c.jpg' }, mappings: [] },
		],
	}
	const config = { attributes: [ { value: 'pa_color', label: 'Color' } ], limits: { swatches: 200, mappings: 1000, mappings_per_swatch: 25, name_chars: 60, library_bytes: 262144 }, image_types: [ 'image/jpeg' ] }
	const html = await renderAdmin( SwatchesTab, { initial: { library, error: '', import: null }, config, t: ( s ) => s } )
	assert.match( html, /<span class="xkit-swatch" style="background-color:#222222;" aria-hidden="true">/ )
	assert.match( html, /<code>Black · black \(en\)<\/code>/ )
	assert.match( html, /<li class="is-missing">.*?<code>Term deleted<\/code>/s )
	assert.match( html, /<code>0<\/code>/ )
	assert.match( html, /Image from another site — choose an image/ )
	assert.doesNotMatch( html, /other\.test/, 'The pending URL is shown in the editor, not the table.' )
	assert.match( html, /aria-label="Delete swatch Black"/ )
	assert.match( html, /Library size: 2 \/ 200 · 3 \/ 1000 · 2 \/ 256 KiB/ )
} )

// --- Suggestion requests that answer late (QA correction) ------------------------------------

/** A request double whose answers the test releases in any order. */
function deferredRequests() {
	const calls = []
	const request = ( data ) => new Promise( ( resolve, reject ) => calls.push( { data, resolve, reject } ) )
	return { calls, request }
}

test( 'a meta answer for the previous field never fills the row', async () => {
	const { calls, request } = deferredRequests()
	const mapping = { ...swatches.emptyMapping( 'meta_field', 'product_color' ), value: 'Typed' }
	const pending = swatches.loadMetaSuggestions( mapping, true, request, ( s ) => s )
	assert.equal( calls[ 0 ].data.field, 'product_color' )
	swatches.setMappingField( mapping, 'product_material' )
	calls[ 0 ].resolve( { values: [ 'Black' ], cursor: 100, complete: true } )
	assert.equal( await pending, '' )
	assert.deepEqual( [ mapping.field, mapping.results, mapping.complete, mapping.cursor, mapping.loading ], [ 'product_material', [], false, 0, false ] )
	assert.equal( mapping.value, '', 'A new field clears the old exact value too.' )
} )

test( 'a term answer for the previous source or attribute never fills the row', async () => {
	for ( const change of [ ( m ) => swatches.setMappingSource( m, 'meta_field' ), ( m ) => swatches.setMappingField( m, 'pa_size' ) ] ) {
		const { calls, request } = deferredRequests()
		const mapping = swatches.emptyMapping( 'product_attribute', 'pa_color' )
		const pending = swatches.loadTermSuggestions( mapping, 1, request )
		change( mapping )
		calls[ 0 ].resolve( { terms: [ { term_id: 5, slug: 'black', name: 'Black' } ], more: true } )
		await pending
		assert.deepEqual( [ mapping.results, mapping.more ], [ [], false ] )
	}
} )

test( 'overlapping searches: only the latest answer applies, whatever order they arrive in', async () => {
	const { calls, request } = deferredRequests()
	const mapping = swatches.emptyMapping( 'meta_field', 'product_color' )
	swatches.setMappingSearch( mapping, 'bl' )
	const first = swatches.loadMetaSuggestions( mapping, true, request, ( s ) => s )
	swatches.setMappingSearch( mapping, 'bla' )
	const second = swatches.loadMetaSuggestions( mapping, true, request, ( s ) => s )
	assert.deepEqual( calls.map( ( c ) => c.data.search ), [ 'bl', 'bla' ] )
	calls[ 1 ].resolve( { values: [ 'Black' ], cursor: 9, complete: false } )
	await second
	calls[ 0 ].resolve( { values: [ 'Blue', 'Black' ], cursor: 50, complete: true } )
	await first
	assert.deepEqual( [ mapping.results, mapping.cursor, mapping.complete, mapping.loading ], [ [ 'Black' ], 9, false, false ] )
	assert.equal( mapping.status, 'Suggestions found so far — not a complete list.' )
} )

test( 'a removed row is not resurrected and a stale error is not shown', async () => {
	const { calls, request } = deferredRequests()
	const draft = { mappings: [ swatches.emptyMapping( 'meta_field', 'a' ), swatches.emptyMapping( 'meta_field', 'b' ) ] }
	const removed = draft.mappings[ 0 ]
	const pending = swatches.loadMetaSuggestions( removed, true, request, ( s ) => s )
	swatches.removeMapping( draft.mappings, 0 )
	calls[ 0 ].resolve( { values: [ 'X' ], cursor: 1, complete: true } )
	await pending
	assert.deepEqual( draft.mappings.map( ( m ) => m.field ), [ 'b' ] )
	assert.deepEqual( removed.results, [] )
	const row = draft.mappings[ 0 ]
	const failing = swatches.loadMetaSuggestions( row, true, request, ( s ) => s )
	swatches.setMappingField( row, 'c' )
	calls[ 1 ].reject( Object.assign( new Error( 'old field failed' ), { data: { message: 'old field failed' } } ) )
	assert.equal( await failing, '', 'An error for the old field is not reported.' )
	const current = swatches.loadMetaSuggestions( row, true, request, ( s ) => s )
	calls[ 2 ].reject( Object.assign( new Error( 'x' ), { data: { message: 'Values could not be read.' } } ) )
	assert.equal( await current, 'Values could not be read.', 'An error for the current request is.' )
	assert.equal( row.loading, false )
} )

test( 'searching keeps the typed exact value; Search further continues the bounded scan exactly', async () => {
	const { calls, request } = deferredRequests()
	const mapping = { ...swatches.emptyMapping( 'meta_field', 'product_color' ), value: ' Red ' }
	swatches.setMappingSearch( mapping, 'r' )
	assert.equal( mapping.value, ' Red ', 'Manual exact entry is never cleared by a search.' )
	const first = swatches.loadMetaSuggestions( mapping, true, request, ( s ) => s )
	calls[ 0 ].resolve( { values: [ 'Red', 'red' ], cursor: 2000, complete: false } )
	await first
	const further = swatches.loadMetaSuggestions( mapping, false, request, ( s ) => s )
	assert.equal( calls[ 1 ].data.cursor, '2000', 'The next request continues from the last processed row.' )
	calls[ 1 ].resolve( { values: [ 'red', 'RED', '0' ], cursor: 2400, complete: true } )
	await further
	assert.deepEqual( [ mapping.results, mapping.cursor, mapping.complete ], [ [ 'Red', 'red', 'RED', '0' ], 2400, true ] )
} )

// --- value layout "buttons" ----------------------------------------------------------

const { matchFacetValueLabels, offersButtonLayout } = await import( '../src/facet-display.js' )

const SIZES = [ { slug: 'm', label: 'M', count: 12 }, { slug: 'l', label: 'L', count: 9 }, { slug: 0, label: '0', count: 2 }, { slug: 'xl', label: 'Extra large (long label)', count: 6 } ]

async function renderButtons( extra, values = SIZES, hydrated = [ [], [] ] ) {
	BUCKETS.brand = values
	const { store, pinia } = await page( { facets: [ facet( 1, 'brand', { title: 'Size', source: 'product_attribute', value_layout: 'buttons', ...extra } ) ], hydrated: { brand: hydrated } } )
	return { html: await render( RefinementListFacet, { facet: store.facets.brand }, pinia ), store }
}

test( 'buttons render the native inputs inside one wrapping group named after the facet', async () => {
	const { html } = await renderButtons( {}, SIZES, [ [ 'l' ], [] ] )
	assert.match( html, /^<div class="xfacets-facet refinement-list facet-brand source-product_attribute layout-buttons">/ )
	assert.match( html, /<div class="facet-buttons" role="group" aria-label="Size">/ )
	assert.equal( ( html.match( /<label class="facet-checkbox"><input class="facet-input" type="checkbox"/g ) || [] ).length, 4, 'Every value keeps its native checkbox inside its label.' )
	assert.match( html, /<div class="facet-row is-selected"><label class="facet-checkbox"><input class="facet-input" type="checkbox" value="l" data-value="l" checked>/ )
	assert.match( html, /<div class="facet-row"><label class="facet-checkbox"><input class="facet-input" type="checkbox" value="m" data-value="m">/ )
	assert.match( html, /<span class="facet-label">M<\/span><span class="facet-counter">12<\/span><\/label>/, 'Label then count form the accessible name.' )
	assert.match( html, /<span class="facet-label">Extra large \(long label\)<\/span>/, 'Long labels are never shortened.' )
	assert.match( html, /value="0" data-value="0">.*?<span class="facet-label">0<\/span><span class="facet-counter">2<\/span>/s, 'A literal 0 value keeps its label.' )
} )

test( 'buttons offer no swatch and no exclusion control; URL exclusions still mark their value', async () => {
	const values = [ { slug: 'black', label: 'Black', count: 4, swatch: BLACK }, { slug: 'white', label: 'White', count: 2 } ]
	const { html } = await renderButtons( { use_swatches: true, enable_exclude: true }, values, [ [], [ 'white' ] ] )
	assert.doesNotMatch( html, /facet-swatch/, 'No swatch in the button layout.' )
	assert.deepEqual( excludeButtons( html ), [], 'No exclusion control in the button layout.' )
	assert.match( html, /<div class="facet-row excluded"><label class="facet-checkbox"><input class="facet-input" type="checkbox" value="white" data-value="white">.*?<span class="facet-label">White<\/span>/s )
} )

test( 'a selected value without matches stays enabled, checked and shows its 0', async () => {
	const { html } = await renderButtons( {}, SIZES, [ [ 's' ], [] ] )
	// The page hydration lists the selected value even though no bucket returned it.
	BUCKETS.brand = [ { slug: 's', label: 'S', count: 0 }, ...SIZES ]
	const { html: zero } = await renderButtons( {}, BUCKETS.brand, [ [ 's' ], [] ] )
	assert.match( zero, /<div class="facet-row is-selected is-unavailable"><label class="facet-checkbox"><input class="facet-input" type="checkbox" value="s" data-value="s" checked>.*?<span class="facet-label">S<\/span><span class="facet-counter">0<\/span>/s )
	assert.doesNotMatch( zero, /disabled/, 'Nothing in the facet is disabled.' )
	assert.doesNotMatch( html, /is-unavailable/, 'Values with matches are not marked.' )
} )

test( 'radio buttons keep single selection on native radios of one group', async () => {
	const { html } = await renderButtons( { display_type: 'radio', enable_exclude: false }, SIZES, [ [ 'm' ], [] ] )
	const names = [ ...new Set( [ ...html.matchAll( /<input class="facet-input" type="radio" name="([^"]+)"/g ) ].map( ( m ) => m[ 1 ] ) ) ]
	assert.equal( names.length, 1, 'One radio group.' )
	assert.match( html, /<div class="facet-row is-selected"><label class="facet-radio"><input class="facet-input" type="radio" name="[^"]+" value="m" data-value="m" checked>/ )
} )

test( 'the list layout keeps its markup exactly', async () => {
	const plain = await renderButtons( { value_layout: undefined }, SIZES, [ [ 'l' ], [ 'm' ] ] )
	const list = await renderButtons( { value_layout: 'list' }, SIZES, [ [ 'l' ], [ 'm' ] ] )
	const stale = await renderButtons( { value_layout: 'buttons', type: 'range' }, SIZES, [ [ 'l' ], [ 'm' ] ] )
	assert.equal( list.html, plain.html, 'An explicit list renders like a facet without the key.' )
	assert.doesNotMatch( plain.html, /layout-buttons|facet-buttons|is-selected|is-unavailable|role="group"/ )
	assert.match( plain.html, /class="facet-row excluded has-exclude"/, 'The list still offers exclusion.' )
	assert.doesNotMatch( stale.html, /layout-buttons/, 'A stale layout never applies to another type.' )
} )

test( 'See more keeps truncating buttons and stays outside the button group', async () => {
	const { html } = await renderButtons( { show_see_more: true, limit_visible_terms: 2 }, SIZES, [ [ 'm' ], [] ] )
	assert.equal( ( html.match( /<div class="facet-row/g ) || [] ).length, 2, 'Only the first two values render before See more.' )
	assert.match( html, /<div class="facet-row is-selected"><label class="facet-checkbox"><input class="facet-input" type="checkbox" value="m" data-value="m" checked>/ )
	assert.match( html, /<div class="facet-buttons" role="group" aria-label="Size">.*<\/div><!--\]--><\/div>(<!--\[-->)?<div><a href="#">See more<\/a><\/div>/s, 'See more follows the closed button group.' )
} )

test( 'value search is offered only for a limited list with additional values', async () => {
	const flags = { enable_value_search: true, show_see_more: true, limit_visible_terms: 7 }
	const values = Array.from( { length: 95 }, ( _, index ) => ( { slug: 'brand-' + index, label: 'Brand ' + index, count: 1 } ) )
	const { html } = await renderButtons( { ...flags, value_layout: 'list' }, values )
	assert.equal( ( html.match( /<div class="facet-row/g ) || [] ).length, 7 )
	const toggle = buttons( html ).find( button => button.class === 'facet-value-search-toggle' )
	assert.equal( toggle[ 'aria-expanded' ], 'false' )
	assert.ok( html.includes( 'id="' + toggle[ 'aria-controls' ] + '"' ) )
	assert.match( html, /Show more \(88\)/ )
	assert.doesNotMatch( html, /class="facet-value-search__field"/ )
	assert.equal( excludeButtons( html ).length, 7 )
	const { html: short } = await renderButtons( { ...flags, value_layout: 'list' }, values.slice( 0, 7 ) )
	const { html: buttonsLayout } = await renderButtons( flags, values )
	assert.doesNotMatch( short, /facet-value-search-toggle/ )
	assert.doesNotMatch( buttonsLayout, /facet-value-search-toggle/ )
} )

test( 'matching searches the complete facet by literal, case-insensitive labels', () => {
	const values = Array.from( { length: 94 }, ( _, i ) => ( { slug: String( i ), label: 'Brand ' + i } ) )
	const last = { slug: 'last-brand', label: 'T&S (Co.)' }
	values.push( last )
	assert.deepEqual( [ ...matchFacetValueLabels( values, ' t&s ' ) ], [ [ last, [ '', 'T&S', ' (Co.)' ] ] ] )
	assert.deepEqual( matchFacetValueLabels( values, '(co.)' ).get( last ), [ 'T&S ', '(Co.)', '' ] )
	assert.equal( matchFacetValueLabels( values, 'last-brand' ).size, 0, 'Only the displayed label is searched.' )
	assert.equal( matchFacetValueLabels( values, ' ' ), null )
} )

test( 'value layout predicates', () => {
	const base = { type: 'refinement_list', display_type: 'checkbox', value_layout: 'buttons' }
	assert.equal( offersButtonLayout( base ), true )
	assert.equal( offersButtonLayout( { ...base, display_type: 'radio' } ), true )
	for ( const extra of [ { display_type: 'rating' }, { type: 'range' }, { value_layout: 'list' }, { value_layout: 'Buttons' }, { value_layout: true } ] ) {
		assert.equal( offersButtonLayout( { ...base, ...extra } ), false, JSON.stringify( extra ) )
	}
	assert.equal( offersButtonLayout( undefined ), false )
	assert.equal( offersSwatches( { ...base, use_swatches: true } ), false, 'Buttons never show swatches.' )
	assert.equal( offersValueExclusion( { ...base, enable_exclude: true } ), false, 'Buttons never offer exclusion.' )
	assert.equal( offersValueExclusion( { ...base, value_layout: 'list', enable_exclude: true } ), true )
} )

test( 'the facet editor offers the button layout on eligible lists and explains what it turns off', async () => {
	const base = { display_type: 'checkbox', show_when: 'always', source_value: { product_attribute: 'pa_size', meta_field: 'size', taxonomy: 'product_brand', product_specification: '12', woocommerce: 'on-sale' }, use_swatches: false, enable_exclude: false, value_layout: 'list' }
	const cases = [
		[ 'attribute checkbox', { source: 'product_attribute' }, true ],
		[ 'attribute radio', { source: 'product_attribute', display_type: 'radio' }, true ],
		[ 'taxonomy', { source: 'taxonomy' }, true ],
		[ 'meta', { source: 'meta_field' }, true ],
		[ 'specification', { source: 'product_specification' }, true ],
		[ 'woocommerce', { source: 'woocommerce' }, false ],
		[ 'rating', { source: 'meta_field', display_type: 'rating' }, false ],
		[ 'slider', { source: 'meta_field', display_type: 'slider' }, false ],
	]
	for ( const [ label, extra, offered ] of cases ) {
		const html = await renderAdmin( FacetDisplayFields, { facet: { ...base, ...extra } } )
		assert.equal( /Show values as buttons/.test( html ), offered, label )
	}

	const list = await renderAdmin( FacetDisplayFields, { facet: { ...base, source: 'product_attribute', use_swatches: true, enable_exclude: true } } )
	assert.match( list, /<input type="checkbox" aria-labelledby="xf-facet-value-layout-label" aria-describedby="xf-facet-value-layout-hint">/, 'The switch is off for a list.' )
	assert.doesNotMatch( list, /Button layout uses text labels only/ )
	assert.match( list, /<input type="checkbox" aria-labelledby="xf-facet-use-swatches-label" aria-describedby="xf-facet-use-swatches-hint" checked>/ )
	assert.match( list, /Display a swatch when a mapping exists\./ )
	assert.match( list, /Let shoppers exclude products matching selected values\./ )
	assert.match( list, /<dialog class="xkit-confirm" aria-labelledby="xf-facet-value-layout-confirm-title"/, 'The confirmation is ready but closed.' )
	assert.match( list, /The shared swatch library will stay unchanged\./ )

	const buttonsHtml = await renderAdmin( FacetDisplayFields, { facet: { ...base, source: 'product_attribute', value_layout: 'buttons' } } )
	assert.match( buttonsHtml, /<input checked type="checkbox" aria-labelledby="xf-facet-value-layout-label"/ )
	assert.match( buttonsHtml, /Button layout uses text labels only\. Swatches and value exclusion are unavailable in this layout\./ )
	assert.match( buttonsHtml, /class="xkit-switch-row is-disabled" data-field="use-swatches">.*?Available with list layout\..*?<input type="checkbox" disabled aria-labelledby="xf-facet-use-swatches-label"/s )
	assert.match( buttonsHtml, /class="xkit-switch-row is-disabled" data-field="enable-exclude">.*?Available with checkbox list layout\..*?<input type="checkbox" disabled aria-labelledby="xf-facet-enable-exclude-label"/s )
} )

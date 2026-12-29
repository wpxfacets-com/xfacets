// Shopper value exclusion on checkbox facets. The real single-file components are compiled with
// Vue's SFC compiler and rendered with the real Pinia store, vue-i18n and composables via the
// shared storefront harness.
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
	useRefinementListFacet,
	useAppliedFacet,
	RefinementListFacet,
	AppliedFilters,
	exclusionChipPosition,
	restoreExclusionChipFocus,
} from './helpers/storefront-harness.mjs'

// --- Markup ----------------------------------------------------------------------------------

test( 'an enabled checkbox facet renders one real exclusion toggle button per row', async () => {
	const { store, pinia } = await page( { facets: [ facet( 1, 'brand' ) ], hydrated: { brand: [ [ 'zeta' ], [ 'acme' ] ] } } )
	const html = await render( RefinementListFacet, { facet: store.facets.brand }, pinia )
	const rows = excludeButtons( html )

	assert.equal( rows.length, 2 )
	assert.deepEqual( rows.map( ( button ) => [ button.type, button[ 'aria-label' ], button[ 'aria-pressed' ], button.title ] ), [
		[ 'button', 'Exclude Acme', 'true', 'Exclude Acme' ],
		[ 'button', 'Exclude Zeta', 'false', 'Exclude Zeta' ],
	] )
	assert.match( rows[ 0 ].class, /\bis-active\b/ )
	assert.doesNotMatch( rows[ 1 ].class, /\bis-active\b/ )
	// The exclusion button is a sibling of the row's include target (a <label> around a native
	// checkbox since ), never inside it.
	assert.match( html, /<div class="facet-row excluded has-exclude"><label class="facet-checkbox"><input class="facet-input" type="checkbox".*?<\/label><button/ )
	assert.match( html, /<i class="xfacets-refinement-list-icon on" data-value="zeta" aria-hidden="true">(<!--\[-->)?✓(<!--\]-->)?<\/i>/ )
	assert.match( html, /<svg class="facet-exclude__icon"[^>]*aria-hidden="true"[^>]*focusable="false"/ )
} )

test( 'disabled, unsupported and malformed configurations render no exclusion action', async () => {
	const cases = {
		'option off': facet( 1, 'brand', { enable_exclude: false } ),
		'option missing': facet( 1, 'brand', { enable_exclude: undefined } ),
		'string "true"': facet( 1, 'brand', { enable_exclude: 'true' } ),
		'radio with a stale flag': facet( 1, 'brand', { display_type: 'radio' } ),
		'rating with a stale flag': facet( 1, 'brand', { display_type: 'rating' } ),
		'range type': facet( 1, 'brand', { type: 'range' } ),
		'search type': facet( 1, 'brand', { type: 'search', display_type: 'search' } ),
	}
	for ( const [ label, config ] of Object.entries( cases ) ) {
		assert.equal( offersValueExclusion( config ), false, label )
		if ( 'refinement_list' !== config.type ) {
			continue
		}
		const { store, pinia } = await page( { facets: [ config ], hydrated: { brand: [ [], [ 'acme' ] ] } } )
		const html = await render( RefinementListFacet, { facet: store.facets.brand }, pinia )
		assert.equal( excludeButtons( html ).length, 0, label )
		assert.doesNotMatch( html, /has-exclude/, label )
		// An exclusion from the URL still marks its row.
		assert.match( html, /<div class="facet-row excluded">/, label )
	}
} )

test( 'a literal 0 value shows its included and excluded state', async () => {
	const code = facet( 2, 'code', { source: 'meta_field', source_value: { meta_field: '_code' } } )
	const { store, pinia } = await page( { facets: [ code ], hydrated: { code: [ [ '7' ], [ '0' ] ] } } )
	const html = await render( RefinementListFacet, { facet: store.facets.code }, pinia )
	assert.deepEqual( excludeButtons( html ).map( ( button ) => [ button[ 'data-value' ], button[ 'aria-pressed' ] ] ), [ [ '0', 'true' ], [ '7', 'false' ] ] )
	assert.match( html, /<i class="xfacets-refinement-list-icon on" data-value="7" aria-hidden="true">/ )
	assert.match( html, /<i class="xfacets-refinement-list-icon" data-value="0" aria-hidden="true">/ )
	// The native inputs carry the same state: `7` checked, the excluded literal `0` not.
	assert.match( html, /<input class="facet-input" type="checkbox" value="7" data-value="7" checked>/ )
	assert.match( html, /<input class="facet-input" type="checkbox" value="0" data-value="0">/ )
} )

test( 'WooCommerce yes/no checkboxes offer the action on their single row', async () => {
	const sale = facet( 3, 'brand', { source: 'woocommerce', source_value: { woocommerce: 'on-sale' }, title: 'On sale' } )
	const { store, pinia } = await page( { facets: [ sale ] } )
	store.facets.brand.values = [ { slug: 'yes', label: 'Yes', count: 5 } ]
	const html = await render( RefinementListFacet, { facet: store.facets.brand }, pinia )
	assert.deepEqual( excludeButtons( html ).map( ( button ) => button[ 'aria-label' ] ), [ 'Exclude Yes' ] )
	// Its exclusion chip names the facet, not the generic "Yes".
	store.facets.brand.selected_values_excluded = [ 'yes' ]
	const chips = await render( AppliedFilters, { form_id: 84 }, pinia )
	assert.deepEqual( chipsOf( chips ).map( ( chip ) => [ chip.tag, chip.type, chip[ 'aria-label' ], chip.text ] ), [
		[ 'button', 'button', 'Ausgeschlossen: On sale; Remove exclusion of On sale', 'Ausgeschlossen: On sale' ],
	] )
} )

// --- Transitions, URL and requests ---------------------------------------------------------

test( 'neutral, include and exclude stay mutually exclusive in both directions, with several exclusions', async () => {
	const { store } = await page( { facets: [ facet( 1, 'brand' ), facet( 2, 'code' ) ] } )
	const brand = useRefinementListFacet( store.facets.brand, { value: true } )
	const steps = [
		[ () => brand.exclude_term_click( 'acme' ), [ [], [ 'acme' ] ] ],
		[ () => brand.term_click( 'zeta' ), [ [ 'zeta' ], [ 'acme' ] ] ],
		[ () => brand.exclude_term_click( 'zeta' ), [ [], [ 'acme', 'zeta' ] ] ],
		[ () => brand.term_click( 'acme' ), [ [ 'acme' ], [ 'zeta' ] ] ],
		[ () => brand.exclude_term_click( 'acme' ), [ [], [ 'zeta', 'acme' ] ] ],
		[ () => brand.exclude_term_click( 'acme' ), [ [], [ 'zeta' ] ] ],
		[ () => brand.exclude_term_click( 'zeta' ), [ [], [] ] ],
	]
	for ( const [ index, [ step, expected ] ] of steps.entries() ) {
		step()
		await settle()
		assert.deepEqual( state( store, 'brand' ), expected, 'step ' + index )
		assertDisjoint( store )
		// The request and the address bar carry exactly the store's state, in the existing contract.
		assert.deepEqual( lastRequest().getAll( 'f_brand[]' ), expected[ 0 ], 'request include ' + index )
		assert.deepEqual( lastRequest().getAll( 'f_brand_excluded[]' ), expected[ 1 ], 'request exclude ' + index )
		assert.equal( url().get( 'f_brand' ), expected[ 0 ].length ? expected[ 0 ].join( ',' ) : null, 'url include ' + index )
		assert.equal( url().get( 'f_brand_excluded' ), expected[ 1 ].length ? expected[ 1 ].join( ',' ) : null, 'url exclude ' + index )
		assert.equal( url().get( 'f_page' ), '1' )
	}

	const code = useRefinementListFacet( store.facets.code, { value: true } )
	code.exclude_term_click( 0 )
	await settle()
	assert.deepEqual( state( store, 'code' ), [ [], [ '0' ] ] )
	assert.equal( url().get( 'f_code_excluded' ), '0' )
	assert.equal( code.is_excluded( 0 ), true )
	code.term_click( 0 )
	await settle()
	assert.deepEqual( state( store, 'code' ), [ [ '0' ], [] ] )
	assert.equal( code.is_selected( 0 ), true )
	assert.equal( code.is_excluded( 0 ), false )
} )

test( 'a shared exclusion URL loads, refines, and survives Back and Forward', async () => {
	const { store } = await page( {
		href: 'https://shop.test/shop/?f_brand_excluded=acme,zeta&f_page=1',
		facets: [ facet( 1, 'brand' ), facet( 2, 'code' ) ],
		hydrated: { brand: [ [], [ 'acme', 'zeta' ] ] },
	} )
	assert.deepEqual( state( store, 'brand' ), [ [], [ 'acme', 'zeta' ] ] )
	const brand = useRefinementListFacet( store.facets.brand, { value: true } )
	const code = useRefinementListFacet( store.facets.code, { value: true } )

	code.term_click( '7' )
	await settle()
	assert.deepEqual( lastRequest().getAll( 'f_brand_excluded[]' ), [ 'acme', 'zeta' ], 'refinement keeps exclusions' )
	brand.exclude_term_click( 'acme' )
	await settle()
	assert.deepEqual( state( store, 'brand' ), [ [], [ 'zeta' ] ] )

	history.back()
	await settle()
	assert.deepEqual( state( store, 'brand' ), [ [], [ 'acme', 'zeta' ] ] )
	assert.deepEqual( state( store, 'code' ), [ [ '7' ], [] ] )
	history.back()
	await settle()
	assert.deepEqual( state( store, 'code' ), [ [], [] ] )
	assert.deepEqual( state( store, 'brand' ), [ [], [ 'acme', 'zeta' ] ] )
	history.forward()
	history.forward()
	await settle()
	assert.deepEqual( state( store, 'brand' ), [ [], [ 'zeta' ] ] )
	assert.deepEqual( lastRequest().getAll( 'f_brand_excluded[]' ), [ 'zeta' ] )
	assertDisjoint( store )
} )

test( 'Clear all and chip removal clear visitor exclusions; a hidden page exclusion stays', async () => {
	const { store, pinia } = await page( {
		facets: [ facet( 1, 'brand' ), facet( 2, 'code', { enable_exclude: false } ), facet( 9, 'pin', { show_when: 'hidden' } ) ],
		hydrated: { brand: [ [], [ 'acme', 'ghost' ] ], code: [ [], [ '0' ] ], pin: [ [], [ 'outlet' ] ] },
	} )
	store.count = 0
	let html = await render( AppliedFilters, { form_id: 84 }, pinia )
	// Zero results, a value absent from the buckets and a facet whose control is off still give
	// removable chips; the hidden page pin gives none.
	assert.deepEqual( chipsOf( html ).map( ( chip ) => [ chip.tag, chip.text, chip[ 'aria-label' ] ] ), [
		[ 'button', 'Ausgeschlossen: Acme', 'Ausgeschlossen: Acme; Remove exclusion of Acme' ],
		[ 'button', 'Ausgeschlossen: ghost', 'Ausgeschlossen: ghost; Remove exclusion of ghost' ],
		[ 'button', 'Ausgeschlossen: 0', 'Ausgeschlossen: 0; Remove exclusion of 0' ],
	] )
	assert.match( html, /class="clear-all-btn"/ )

	useAppliedFacet( store.facets.code ).remove_exclusion( 0 )
	await settle()
	assert.deepEqual( state( store, 'code' ), [ [], [] ] )
	assert.equal( url().get( 'f_code_excluded' ), null )
	assert.deepEqual( lastRequest().getAll( 'f_pin_excluded[]' ), [ 'outlet' ], 'the hidden page exclusion is still sent' )

	await store.clear_all_filters( 84 )
	await settle()
	assert.deepEqual( state( store, 'brand' ), [ [], [] ] )
	assert.deepEqual( state( store, 'pin' ), [ [], [ 'outlet' ] ] )
	assert.deepEqual( lastRequest().getAll( 'f_pin_excluded[]' ), [ 'outlet' ] )
	html = await render( AppliedFilters, { form_id: 84 }, pinia )
	assert.doesNotMatch( html, /filter-chip/, 'no visitor chips remain' )

	// Back restores the cleared visitor exclusions, Forward clears them again; the pin never moves.
	history.back()
	await settle()
	assert.deepEqual( state( store, 'brand' ), [ [], [ 'acme', 'ghost' ] ] )
	assert.deepEqual( state( store, 'pin' ), [ [], [ 'outlet' ] ] )
	history.forward()
	await settle()
	assert.deepEqual( state( store, 'brand' ), [ [], [] ] )
	assert.deepEqual( state( store, 'pin' ), [ [], [ 'outlet' ] ] )
} )

test( 'each exclusion chip is a native button that removes only its own value', async () => {
	const { store, pinia } = await page( {
		facets: [ facet( 1, 'brand' ), facet( 2, 'code', { enable_exclude: false } ), facet( 3, 'color' ), facet( 9, 'pin', { show_when: 'hidden' } ) ],
		hydrated: {
			brand: [ [ 'zeta' ], [ 'acme', 'ghost' ] ],
			code: [ [], [ '0' ] ],
			color: [ [ 'red' ], [] ],
			pin: [ [], [ 'outlet' ] ],
		},
	} )
	store.facets.color.values = [ { slug: 'red', label: 'Red', count: 0 } ]
	// The responses below keep the result empty: every removal happens in a zero-result state.
	browser.responder = ( params ) => ( { ...respond( params ), count: 0 } )
	const html = await render( AppliedFilters, { form_id: 84 }, pinia )
	const chips = chipsOf( html )

	// Selection chips keep their earlier markup; every exclusion chip is a native, named button,
	// including a value absent from the buckets, a literal 0 and a facet whose option is off.
	assert.deepEqual( chips.map( ( chip ) => [ chip.tag, chip.type ?? null, chip[ 'aria-label' ] ?? null, chip[ 'data-value' ] ?? null, chip.text ] ), [
		[ 'div', null, null, null, 'Zeta' ],
		[ 'button', 'button', 'Ausgeschlossen: Acme; Remove exclusion of Acme', 'acme', 'Ausgeschlossen: Acme' ],
		[ 'button', 'button', 'Ausgeschlossen: ghost; Remove exclusion of ghost', 'ghost', 'Ausgeschlossen: ghost' ],
		[ 'button', 'button', 'Ausgeschlossen: 0; Remove exclusion of 0', '0', 'Ausgeschlossen: 0' ],
		[ 'div', null, null, null, 'Red' ],
	] )
	// Speech input must be able to target the translated text a sighted shopper reads.
	for ( const chip of chips.filter( ( item ) => 'button' === item.tag ) ) {
		assert.ok( chip[ 'aria-label' ].startsWith( chip.text ), 'accessible name begins with visible translated label' )
	}
	assert.doesNotMatch( html, /tabindex="-1"|disabled/ )
	assert.match( html, /<span class="chip-x" aria-hidden="true">×<\/span>/ )

	const removals = [
		[ 'brand', 'ghost', { brand: [ [ 'zeta' ], [ 'acme' ] ], code: [ [], [ '0' ] ], color: [ [ 'red' ], [] ], pin: [ [], [ 'outlet' ] ] } ],
		[ 'code', 0, { brand: [ [ 'zeta' ], [ 'acme' ] ], code: [ [], [] ], color: [ [ 'red' ], [] ], pin: [ [], [ 'outlet' ] ] } ],
		[ 'brand', 'acme', { brand: [ [ 'zeta' ], [] ], code: [ [], [] ], color: [ [ 'red' ], [] ], pin: [ [], [ 'outlet' ] ] } ],
	]
	for ( const [ slug, value, expected ] of removals ) {
		await useAppliedFacet( store.facets[ slug ] ).remove_exclusion( value )
		await settle()
		for ( const [ other, selection ] of Object.entries( expected ) ) {
			assert.deepEqual( state( store, other ), selection, `${ other } after removing ${ slug }=${ value }` )
			assert.deepEqual( lastRequest().getAll( 'f_' + other + '[]' ), selection[ 0 ], `${ other } request include` )
			assert.deepEqual( lastRequest().getAll( 'f_' + other + '_excluded[]' ), selection[ 1 ], `${ other } request exclude` )
		}
	}
	assert.equal( url().get( 'f_brand' ), 'zeta' )
	assert.equal( url().get( 'f_color' ), 'red' )
	assert.equal( url().get( 'f_brand_excluded' ), null )
	assert.equal( url().get( 'f_code_excluded' ), null )
	// The hidden pin's exclusion is page context: it stays in the URL and in every request.
	assert.equal( url().get( 'f_pin_excluded' ), 'outlet' )
	assert.deepEqual( chipsOf( await render( AppliedFilters, { form_id: 84 }, pinia ) ).map( ( chip ) => chip.text ), [ 'Zeta', 'Red' ] )
} )

test( 'after a removal, focus moves to the neighbouring exclusion chip without taking it from the visitor', () => {
	/**
	 * A minimal page: the results refresh replaces the applied-filters host, so every "mount" builds
	 * a new host with new chips, as the browser does.
	 */
	function fakeDocument() {
		const doc = { body: { tag: 'body' }, hosts: [] }
		doc.activeElement = doc.body
		doc.querySelectorAll = ( selector ) => ( '.xfacets-applied-filters-app' === selector ? doc.hosts : [] )
		const element = ( host, className ) => ( {
			className,
			focus() { doc.activeElement = this },
			closest( selector ) { return '.xfacets-applied-filters-app' === selector ? host : null },
		} )
		const mount = ( count, withClear = true ) => {
			const other = { querySelectorAll: () => [], querySelector: () => null }
			const host = { chips: [], clear: null }
			host.querySelectorAll = ( selector ) => ( 'button.filter-chip--excluded' === selector ? host.chips : [] )
			host.querySelector = ( selector ) => ( '.clear-all-btn' === selector ? host.clear : null )
			host.chips = Array.from( { length: count }, ( _, i ) => element( host, 'filter-chip filter-chip--excluded chip-' + i ) )
			host.clear = withClear ? element( host, 'clear-all-btn' ) : null
			// A second applied-filters app earlier on the page must not receive the focus.
			doc.hosts = [ other, host ]
			return host
		}
		return { doc, mount }
	}

	// Middle chip removed: the chip that moved into its place, in the new host, takes focus.
	let { doc, mount } = fakeDocument()
	let host = mount( 3 )
	let position = exclusionChipPosition( host.chips[ 1 ], doc )
	assert.deepEqual( position, { host: 1, index: 1 } )
	host = mount( 2 )
	assert.equal( restoreExclusionChipFocus( position, doc ), host.chips[ 1 ] )
	assert.equal( doc.activeElement, host.chips[ 1 ] )

	// Last chip removed: the previous one.
	;( { doc, mount } = fakeDocument() )
	host = mount( 2 )
	position = exclusionChipPosition( host.chips[ 1 ], doc )
	host = mount( 1 )
	assert.equal( restoreExclusionChipFocus( position, doc ), host.chips[ 0 ] )

	// No exclusion chip left: Clear all; nothing focusable left: focus stays where it is.
	;( { doc, mount } = fakeDocument() )
	host = mount( 1 )
	position = exclusionChipPosition( host.chips[ 0 ], doc )
	host = mount( 0 )
	assert.equal( restoreExclusionChipFocus( position, doc ), host.clear )
	;( { doc, mount } = fakeDocument() )
	host = mount( 1 )
	position = exclusionChipPosition( host.chips[ 0 ], doc )
	mount( 0, false )
	assert.equal( restoreExclusionChipFocus( position, doc ), null )
	assert.equal( doc.activeElement, doc.body )

	// The visitor already moved on (Tab, another control): focus is left alone.
	;( { doc, mount } = fakeDocument() )
	host = mount( 2 )
	position = exclusionChipPosition( host.chips[ 0 ], doc )
	mount( 1 )
	const elsewhere = { tag: 'input' }
	doc.activeElement = elsewhere
	assert.equal( restoreExclusionChipFocus( position, doc ), null )
	assert.equal( doc.activeElement, elsewhere )

	// The applied-filters app is gone (no filter left to show): nothing to focus.
	;( { doc, mount } = fakeDocument() )
	host = mount( 1 )
	position = exclusionChipPosition( host.chips[ 0 ], doc )
	doc.hosts = []
	assert.equal( restoreExclusionChipFocus( position, doc ), null )

	// A chip pressed without focus (some browsers do not focus buttons on click) restores nothing.
	assert.equal( restoreExclusionChipFocus( null, doc ), null )
	// A chip outside an applied-filters app has no position.
	assert.equal( exclusionChipPosition( { closest: () => null }, doc ), null )
} )

test( 'URL exclusions on Search and range facets mount no empty chip but still offer Clear all', async () => {
	const { store, pinia } = await page( {
		facets: [
			facet( 5, 'query', { type: 'search', display_type: 'search', enable_exclude: false } ),
			facet( 6, 'price', { type: 'range', display_type: 'slider', enable_exclude: false } ),
		],
		hydrated: { query: [ [], [ 'cotton' ] ], price: [ [], [ '10' ] ] },
	} )
	store.facets.price.values = [ 20, 120 ]
	const html = await render( AppliedFilters, { form_id: 84 }, pinia )
	assert.doesNotMatch( html, /filter-chip/ )
	assert.match( html, /class="clear-all-btn"/ )
} )

test( 'rapid exclusions apply only the latest response', async () => {
	const { store } = await page( { facets: [ facet( 1, 'brand' ) ] } )
	const brand = useRefinementListFacet( store.facets.brand, { value: true } )
	const pending = []
	browser.responder = ( params ) => new Promise( ( resolve ) => pending.push( () => resolve( respond( params ) ) ) )

	brand.exclude_term_click( 'acme' )
	brand.exclude_term_click( 'zeta' )
	await settle()
	assert.equal( pending.length, 2 )
	pending[ 1 ]()
	await settle()
	assert.deepEqual( state( store, 'brand' ), [ [], [ 'acme', 'zeta' ] ] )
	// The older response, carrying only `acme`, arrives last and must not win.
	pending[ 0 ]()
	await settle()
	assert.deepEqual( state( store, 'brand' ), [ [], [ 'acme', 'zeta' ] ] )
	assert.equal( url().get( 'f_brand_excluded' ), 'acme,zeta' )
} )

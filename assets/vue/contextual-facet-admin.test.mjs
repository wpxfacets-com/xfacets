// XFT-213: the facet editor's contextual-children controls and the filter-form editor's
// `query_budget` notice. The real single-file components are compiled with Vue's own SFC compiler
// and rendered on the server with an admin bootstrap config, like `swatches.test.mjs`.
// Run: node --test assets/vue/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'
import { register } from 'node:module'

// --- Compile `.vue` files and resolve the `@/` alias, like Vite --------------------------------

const hooks = `
import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { createHash } from 'node:crypto'
let compiler
let src
export async function initialize( data ) {
	compiler = await import( data.compiler )
	src = data.src
}
function withExtension( href ) {
	for ( const candidate of [ href, href + '.js', href + '/index.js' ] ) {
		if ( existsSync( fileURLToPath( candidate ) ) ) return candidate
	}
	return href
}
export async function resolve( specifier, context, next ) {
	if ( specifier.startsWith( '@/' ) ) {
		return next( withExtension( new URL( specifier.slice( 2 ), src ).href ), context )
	}
	return next( specifier, context )
}
export async function load( url, context, next ) {
	if ( ! url.endsWith( '.vue' ) ) return next( url, context )
	const filename = fileURLToPath( url )
	const { descriptor, errors } = compiler.parse( readFileSync( filename, 'utf8' ), { filename } )
	if ( errors.length ) throw errors[ 0 ]
	const id = createHash( 'sha256' ).update( filename ).digest( 'hex' ).slice( 0, 8 )
	const script = compiler.compileScript( descriptor, { id, inlineTemplate: true } )
	return { format: 'module', source: script.content, shortCircuit: true }
}
`
register( 'data:text/javascript,' + encodeURIComponent( hooks ), {
	data: { compiler: import.meta.resolve( 'vue/compiler-sfc' ), src: new URL( './src/', import.meta.url ).href },
} )

globalThis.jQuery = () => ( {} )

const { createSSRApp } = await import( 'vue' )
const { renderToString } = await import( 'vue/server-renderer' )
const { ADMIN_CONFIG_KEY } = await import( './src/composables/useAdminConfig.js' )
const { default: FacetDisplayFields } = await import( './src/components/admin/FacetDisplayFields.vue' )
const { default: QueryBudgetNotice } = await import( './src/components/admin/QueryBudgetNotice.vue' )

const ADMIN = {
	display_types: [], i18n: {},
	enums: { search_fields: 'search_fields', taxonomy: 'taxonomy', meta_field: 'meta_field', woocommerce: 'woocommerce', product_attribute: 'product_attribute' },
	contextual: {
		eligible_taxonomies: [ 'product_cat', 'product_brand' ],
		large_branches: { product_cat: 'Some terms of this taxonomy have large branches.' },
	},
}

async function renderAdmin( component, props ) {
	const app = createSSRApp( component, props )
	app.provide( ADMIN_CONFIG_KEY, ADMIN )
	return renderToString( app )
}

function facet( extra = {} ) {
	return {
		id: 0, title: 'Subcategories', slug: 'subcategories', source: 'taxonomy', display_type: 'checkbox', show_when: 'always',
		show_see_more: false, limit_visible_terms: 20, include_descendants: false, context_source_facet: 0,
		source_value: { taxonomy: 'product_cat', product_attribute: '', meta_field: '', woocommerce: '' }, ...extra,
	}
}

const FACETS = {
	11: facet( { id: 11, title: 'Pinned category', show_when: 'hidden', include_descendants: true } ),
	12: facet( { id: 12, title: 'Pinned brand', show_when: 'hidden', source_value: { taxonomy: 'product_brand' } } ),
	13: facet( { id: 13, title: 'Shown category' } ),
	14: facet( { id: 14, title: 'Linked hidden', show_when: 'hidden', context_source_facet: 11 } ),
}

/** Whether the "Show subterms of the context term" switch is rendered, and whether it is on. */
function contextSwitch( html ) {
	const row = html.match( /data-field="context-subterms"[\s\S]*?<input([^>]*)>/ )
	return row ? { checked: /\schecked/.test( row[ 1 ] ) } : null
}

/** The read-only "Context from:" line, or null. */
function contextFrom( html ) {
	const line = html.match( /data-note="context-source"[^>]*>\s*Context from:\s*<strong>([^<]*)<\/strong>/ )
	return line ? line[ 1 ] : null
}

test( 'an always-shown checkbox or radio list offers the context switch, and nothing else does', async () => {
	const html = await renderAdmin( FacetDisplayFields, { facet: facet(), facets: FACETS } )
	assert.deepEqual( contextSwitch( html ), { checked: false } )
	assert.match( html, /Show subterms of the context term/ )
	assert.match( html, /Shows only the direct subterms of the term selected in this form&#39;s hidden facet on the same taxonomy, e\.g\. the category of the current page\./ )
	assert.doesNotMatch( html, /<select id="xf-facet-context-source"/, 'The source is no longer chosen by hand.' )
	assert.equal( contextFrom( html ), null, 'No context line while off.' )
	assert.doesNotMatch( html, /data-note="context-branch"/, 'No branch note while off.' )
	assert.deepEqual( contextSwitch( await renderAdmin( FacetDisplayFields, { facet: facet( { display_type: 'radio' } ), facets: FACETS } ) ), { checked: false } )
	for ( const [ label, extra ] of [
		[ 'hidden', { show_when: 'hidden' } ],
		[ 'range', { display_type: 'range' } ],
		[ 'flat taxonomy', { source_value: { taxonomy: 'product_tag' } } ],
	] ) {
		assert.equal( contextSwitch( await renderAdmin( FacetDisplayFields, { facet: facet( extra ), facets: FACETS } ) ), null, label )
	}
} )

test( 'switched on, the only hidden unlinked facet of the taxonomy is shown as the context, with the branch notes', async () => {
	const linked = await renderAdmin( FacetDisplayFields, { facet: facet( { id: 20, context_subterms: true } ), facets: FACETS } )
	assert.deepEqual( contextSwitch( linked ), { checked: true } )
	assert.equal( contextFrom( linked ), 'Pinned category', 'Linked hidden (#14) is chained and does not count.' )
	assert.match( linked, /data-note="context-branch"/ )
	assert.match( linked, /data-note="context-large-branch"[\s\S]*Some terms of this taxonomy have large branches\./ )
	assert.doesNotMatch( linked, /data-note="context-source-problem"/ )

	const legacy = await renderAdmin( FacetDisplayFields, { facet: facet( { id: 20, context_source_facet: 11, context_subterms: undefined } ), facets: FACETS } )
	assert.deepEqual( contextSwitch( legacy ), { checked: true }, 'A stored link reads as switched on.' )

	const brand = await renderAdmin( FacetDisplayFields, { facet: facet( { id: 21, context_subterms: true, source_value: { taxonomy: 'product_brand' } } ), facets: FACETS } )
	assert.equal( contextFrom( brand ), 'Pinned brand' )
	assert.doesNotMatch( brand, /data-note="context-large-branch"/, 'A taxonomy without large branches does not warn.' )
} )

test( 'switched on without a source or with several, the editor warns like the server refusal', async () => {
	const { 11: _pin, ...withoutPin } = FACETS
	const none = await renderAdmin( FacetDisplayFields, { facet: facet( { id: 22, context_subterms: true, context_source_facet: 99 } ), facets: withoutPin } )
	assert.equal( contextFrom( none ), null )
	assert.match( none, /data-note="context-source-problem"[\s\S]*No hidden facet on this taxonomy provides the context term\./ )

	const several = await renderAdmin( FacetDisplayFields, { facet: facet( { id: 23, context_subterms: true } ), facets: { ...FACETS, 15: facet( { id: 15, title: 'Second pin', show_when: 'hidden' } ) } } )
	assert.equal( contextFrom( several ), null )
	assert.match( several, /data-note="context-source-problem"[\s\S]*Keep only one hidden facet on this taxonomy, or turn this option off\./ )
} )

test( 'Include descendants off on a pin with linked facets warns on the pin and on the linked facet, without blocking', async () => {
	const off = await renderAdmin( FacetDisplayFields, { facet: facet( { id: 11, show_when: 'hidden', include_descendants: false } ), facets: { ...FACETS, 20: facet( { id: 20, context_source_facet: 11 } ) } } )
	assert.match( off, /data-field="include-descendants"/, 'The switch stays available.' )
	assert.match( off, /data-note="context-descendants-off"[\s\S]*Include descendants is off: this facet keeps only products assigned directly to the selected term\./ )

	const on = await renderAdmin( FacetDisplayFields, { facet: facet( { id: 11, show_when: 'hidden', include_descendants: true } ), facets: { ...FACETS, 20: facet( { id: 20, context_source_facet: 11 } ) } } )
	assert.doesNotMatch( on, /data-note="context-descendants-off"/, 'No warning while descendants are included.' )
	assert.doesNotMatch( await renderAdmin( FacetDisplayFields, { facet: facet( { id: 12, show_when: 'hidden', source_value: { taxonomy: 'product_brand' } } ), facets: FACETS } ), /data-note="context-descendants-off"/, 'No warning on a pin nothing links to.' )

	const linkedToOff = await renderAdmin( FacetDisplayFields, { facet: facet( { id: 21, context_subterms: true, source_value: { taxonomy: 'product_brand' } } ), facets: FACETS } )
	assert.match( linkedToOff, /data-note="context-descendants-off"[\s\S]*Include descendants is off in the linked facet/ )
	assert.doesNotMatch( await renderAdmin( FacetDisplayFields, { facet: facet( { id: 20, context_subterms: true } ), facets: FACETS } ), /data-note="context-descendants-off"/, 'No warning when the pin includes descendants.' )
} )

test( 'the query_budget notice lists the server messages with its two actions, and nothing without records', async () => {
	const initial = { entries: [ { facet_id: 20, pin_term: 'a', count: 3, message: '“Subcategories” on the term “A” exceeded the managed search limits 3 times.' } ], diagnostic: 'Form: 7' }
	const html = await renderAdmin( QueryBudgetNotice, { initial, formId: 7 } )
	assert.match( html, /data-notice="query-budget"/ )
	assert.match( html, /exceeded the managed search limits 3 times/ )
	assert.match( html, /data-action="copy-query-budget"[^>]*>\s*Copy diagnostic for support/ )
	assert.match( html, /data-action="clear-query-budget"[^>]*>\s*Clear these records/ )
	assert.doesNotMatch( await renderAdmin( QueryBudgetNotice, { initial: { entries: [], diagnostic: '' }, formId: 7 } ), /data-notice/ )
} )

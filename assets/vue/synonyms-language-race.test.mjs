// XFT-184 QA: the Synonyms tab's reads overlap and can answer out of order. Only the most recently
// issued response may replace the list, the tab stays busy while any request is outstanding, and a
// rule saves into the language its editor was opened for — never into one a late response set.
//
// Runs the real `SynonymsTab.vue` setup — its refs, watchers and the real admin client — against
// an admin-ajax whose responses the test releases one by one.
import test from 'node:test'
import assert from 'node:assert/strict'
import { register } from 'node:module'
import { setTimeout as sleep } from 'node:timers/promises'

const src = new URL( './src/', import.meta.url ).href
const compiler = import.meta.resolve( '@vue/compiler-sfc' )
register( 'data:text/javascript,' + encodeURIComponent( `
import { readFileSync } from 'node:fs'
import { parse, compileScript } from ${ JSON.stringify( compiler ) }
const SRC = ${ JSON.stringify( src ) }
export async function resolve( specifier, context, next ) {
	if ( specifier.startsWith( '@/' ) ) {
		const target = new URL( specifier.slice( 2 ), SRC ).href
		return next( /\\.(m?js|vue)$/.test( target ) ? target : target + '.js', context )
	}
	if ( specifier.startsWith( '.' ) && context.parentURL?.startsWith( SRC ) && ! /\\.(m?js|vue|json)$/.test( specifier ) ) {
		return next( specifier + '.js', context )
	}
	return next( specifier, context )
}
export async function load( url, context, next ) {
	if ( ! url.endsWith( '.vue' ) ) return next( url, context )
	const { descriptor } = parse( readFileSync( new URL( url ), 'utf8' ), { filename: url } )
	const source = descriptor.script || descriptor.scriptSetup ? compileScript( descriptor, { id: 'test' } ).content : 'export default {}'
	return { format: 'module', source, shortCircuit: true }
}` ) )

const { effectScope } = await import( 'vue' )
const { default: SynonymsTab } = await import( './src/apps/admin/elastic-server/SynonymsTab.vue' )

const LANGUAGES = [ { language: 'de', locale: 'de_DE' }, { language: 'en', locale: 'en_US' } ]

function payload( language, extra = {} ) {
	return {
		rules: [], total: 0, pages: 1, page: 1, per_page: 25, overlaps: {},
		deploy: { state: 'live', revision: 1, deployed_revision: 1, error: '' },
		language, languages: LANGUAGES, ...extra,
	}
}

/** Mount the tab's setup on an admin-ajax that answers only when the test says so. */
function mount() {
	const calls = []
	globalThis.document = { getElementById: () => null }
	globalThis.window = { confirm: () => true }
	globalThis.fetch = ( url, { body } ) => new Promise( ( resolve ) => {
		calls.push( {
			body: Object.fromEntries( new URLSearchParams( String( body ) ) ),
			respond( data, ok = true, status = 200 ) {
				resolve( { ok, status, json: async () => ( { success: ok, data } ) } )
			},
		} )
	} )

	let exposed
	const props = {
		initial: { ...payload( 'en' ), supported: true },
		config: { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'nonce-1', synonyms: { per_page: 25 } },
		t: ( key ) => key,
	}
	const state = effectScope().run( () => SynonymsTab.setup( props, { expose: ( value ) => { exposed = value }, emit() {}, attrs: {}, slots: {} } ) )

	return { state, exposed, calls, actions: () => calls.map( ( call ) => call.body.action ) }
}

// Watchers run on the scheduler; responses resolve through several promise turns.
const settle = () => sleep( 0 )

test( 'a late response for an earlier language neither reopens the shortcut nor switches the language back', async () => {
	const { state, exposed, calls } = mount()

	state.language.value = 'de'
	await settle()
	state.language.value = 'en'
	await settle()
	assert.deepEqual( calls.map( ( call ) => [ call.body.action, call.body.language ] ), [ [ 'xfacets_list_synonyms', 'de' ], [ 'xfacets_list_synonyms', 'en' ] ] )

	// EN answers first; the DE read is still outstanding.
	calls[ 1 ].respond( payload( 'en' ) )
	await settle()
	assert.equal( state.language.value, 'en' )
	assert.equal( state.busy.value, true, 'one read is still outstanding' )
	assert.equal( exposed.openFromReport( { query: 'couch', language: 'en' } ), 'busy' )
	assert.equal( state.editorOpen.value, false )

	// The stale DE answer arrives last and is ignored.
	calls[ 0 ].respond( payload( 'de', { rules: [ { id: 9, type: 'equivalent', terms: [ 'sofa', 'couch' ], target: [] } ], total: 1 } ) )
	await settle()
	assert.equal( state.language.value, 'en' )
	assert.deepEqual( state.rules.value, [] )
	assert.equal( state.busy.value, false )
	assert.equal( calls.length, 2, 'the stale answer started no further read' )

	assert.equal( exposed.openFromReport( { query: 'couch', language: 'en' } ), 'opened' )
	assert.deepEqual( state.editingRule.value, { id: 0, type: 'equivalent', terms: [ 'couch' ], target: [] } )
	assert.equal( calls.length, 2, 'opening in the listed language sends nothing' )

	const saving = state.saveRule( { id: 0, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } )
	await settle()
	const save = calls[ 2 ].body
	assert.equal( save.action, 'xfacets_save_synonym' )
	assert.equal( save.language, 'en' )
	assert.equal( save._xfacets_nonce, 'nonce-1' )
	assert.deepEqual( JSON.parse( save.rule ), { id: 0, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } )
	calls[ 2 ].respond( payload( 'en', { rules: [ { id: 10, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } ], total: 1, deploy: { state: 'pending', revision: 2, deployed_revision: 1, error: '' } } ) )
	await saving
	assert.equal( state.editorOpen.value, false )
	assert.equal( state.notice.value.title, 'Rule saved. Deploy to make it live.' )
	assert.equal( state.deploy.value.state, 'pending' )
	assert.equal( calls.some( ( call ) => call.body.action === 'xfacets_deploy_synonyms' ), false, 'saving never deploys' )
} )

test( 'the open rule saves into the language it was opened for, whatever the list shows later', async () => {
	const { state, exposed, calls } = mount()

	assert.equal( exposed.openFromReport( { query: 'sofa grande', language: 'de' } ), 'opened' )
	await settle()
	assert.deepEqual( [ calls[ 0 ].body.action, calls[ 0 ].body.language ], [ 'xfacets_list_synonyms', 'de' ] )
	calls[ 0 ].respond( payload( 'de' ) )
	await settle()

	// The list changes language underneath the open draft.
	state.language.value = 'en'
	await settle()
	calls[ 1 ].respond( payload( 'en' ) )
	await settle()
	assert.equal( state.language.value, 'en' )

	const saving = state.saveRule( { id: 0, type: 'equivalent', terms: [ 'sofa grande', 'couch' ], target: [] } )
	await settle()
	assert.equal( calls[ 2 ].body.language, 'de' )
	calls[ 2 ].respond( payload( 'de', { rules: [ { id: 11, type: 'equivalent', terms: [ 'sofa grande', 'couch' ], target: [] } ], total: 1, deploy: { state: 'pending', revision: 2, deployed_revision: 1, error: '' } } ) )
	await saving
	await settle()
	assert.equal( state.language.value, 'de', 'the tab shows the language the rule was saved into' )
	assert.equal( state.editorSource.value.language, 'de' )

	// The EN view the save no longer described is read again, then the DE list the tab switched to.
	assert.deepEqual( calls.slice( 3 ).map( ( call ) => [ call.body.action, call.body.language ] ), [ [ 'xfacets_list_synonyms', 'en' ], [ 'xfacets_list_synonyms', 'de' ] ] )
	calls[ 4 ].respond( payload( 'de', { rules: [ { id: 11, type: 'equivalent', terms: [ 'sofa grande', 'couch' ], target: [] } ], total: 1, deploy: { state: 'pending', revision: 2, deployed_revision: 1, error: '' } } ) )
	await settle()
	calls[ 3 ].respond( payload( 'en' ) )
	await settle()
	assert.equal( state.language.value, 'de' )
	assert.deepEqual( state.rules.value.map( ( rule ) => rule.id ), [ 11 ] )
	assert.equal( state.deploy.value.state, 'pending', 'Deploy is offered for the language that changed' )
} )

test( 'a draft language that is no longer active is refused before anything is posted', async () => {
	const { state, exposed, calls } = mount()

	assert.equal( exposed.openFromReport( { query: 'couch', language: 'en' } ), 'opened' )
	state.languages.value = [ { language: 'de', locale: 'de_DE' } ]
	state.saveRule( { id: 0, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } )
	await settle()
	assert.equal( calls.length, 0 )
	assert.equal( state.editorOpen.value, true )
	assert.equal( state.editorError.value, 'Select an active catalogue language.' )
} )

test( 'overlapping delayed search and page-size reads keep the latest view', async () => {
	const { state, calls } = mount()

	state.filters.search = 'couch'
	await sleep( 300 )
	state.perPage.value = 50
	await settle()
	assert.deepEqual( calls.map( ( call ) => [ call.body.search, call.body.per_page ] ), [ [ 'couch', '25' ], [ 'couch', '50' ] ] )

	calls[ 1 ].respond( payload( 'en', { rules: [ { id: 1, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } ], total: 1, per_page: 50 } ) )
	await settle()
	calls[ 0 ].respond( payload( 'en', { per_page: 25 } ) )
	await settle()
	assert.equal( state.perPage.value, 50 )
	assert.equal( state.rules.value.length, 1 )
	assert.equal( calls.length, 2, 'the stale page size did not trigger another read' )
	assert.equal( state.busy.value, false )
} )

test( 'an open draft is never replaced, and a failed save keeps it', async () => {
	const { state, exposed, calls } = mount()

	assert.equal( exposed.openFromReport( { query: 'couch', language: 'en' } ), 'opened' )
	assert.equal( exposed.openFromReport( { query: 'sofa', language: 'de' } ), 'busy' )
	assert.deepEqual( state.editingRule.value.terms, [ 'couch' ] )
	assert.equal( state.language.value, 'en' )
	assert.match( state.editorNotice.value, /still open/ )
	assert.equal( calls.length, 0 )

	const failing = state.saveRule( { id: 0, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } )
	await settle()
	calls[ 0 ].respond( { message: 'A term cannot contain an equals sign or a greater-than sign.' }, false, 400 )
	await failing
	assert.equal( state.editorOpen.value, true )
	assert.equal( state.editorError.value, 'A term cannot contain an equals sign or a greater-than sign.' )
	assert.equal( state.busy.value, false )

	const retry = state.saveRule( { id: 0, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } )
	await settle()
	assert.equal( calls[ 1 ].body.language, 'en' )
	calls[ 1 ].respond( payload( 'en' ) )
	await retry
	assert.equal( state.editorOpen.value, false )
} )

test( 'deploy remains its own explicit action and still applies its answer', async () => {
	const { state, calls } = mount()

	const deploying = state.deployNow()
	await settle()
	assert.deepEqual( [ calls[ 0 ].body.action, calls[ 0 ].body.language ], [ 'xfacets_deploy_synonyms', 'en' ] )
	calls[ 0 ].respond( payload( 'en', { deploy: { state: 'live', revision: 3, deployed_revision: 3, error: '' } } ) )
	await deploying
	assert.equal( state.deploy.value.revision, 3 )
	assert.equal( state.notice.value.title, 'Search analyzer reloaded — synonyms are live.' )
} )

const SAVED = { rules: [ { id: 10, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } ], total: 1, deploy: { state: 'pending', revision: 2, deployed_revision: 1, error: '' } }
const BEFORE_SAVE = { rules: [], total: 0, deploy: { state: 'live', revision: 1, deployed_revision: 1, error: '' } }

/** Open the EN couch draft, type a search, Save before the debounce fires, then let it fire. */
async function saveDuringSearchDebounce() {
	const mounted = mount()
	const { state, exposed, calls } = mounted
	assert.equal( exposed.openFromReport( { query: 'couch', language: 'en' } ), 'opened' )
	state.filters.search = 'cou'
	const saving = state.saveRule( { id: 0, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } )
	await sleep( 300 )
	assert.deepEqual( calls.map( ( call ) => [ call.body.action, call.body.search ] ), [ [ 'xfacets_save_synonym', 'cou' ], [ 'xfacets_list_synonyms', 'cou' ] ], 'the read starts after the save' )

	return { ...mounted, saving }
}

test( 'a read that starts after Save and answers before it cannot hide the saved rule', async () => {
	const { state, calls, saving } = await saveDuringSearchDebounce()

	calls[ 1 ].respond( payload( 'en', BEFORE_SAVE ) )
	await settle()
	calls[ 0 ].respond( payload( 'en', SAVED ) )
	await saving
	await settle()

	assert.deepEqual( state.rules.value.map( ( rule ) => rule.id ), [ 10 ] )
	assert.deepEqual( state.deploy.value, SAVED.deploy, 'the pending revision keeps Deploy available' )
	assert.equal( state.notice.value.title, 'Rule saved. Deploy to make it live.' )
	assert.equal( state.editorOpen.value, false )
	assert.equal( state.busy.value, false )
	assert.equal( calls.length, 2, 'the save already describes the list on screen; nothing is read again' )
	assert.equal( calls.some( ( call ) => call.body.action === 'xfacets_deploy_synonyms' ), false )
} )

test( 'a read that starts after Save and answers after it is ignored', async () => {
	const { state, calls, saving } = await saveDuringSearchDebounce()

	calls[ 0 ].respond( payload( 'en', SAVED ) )
	await saving
	calls[ 1 ].respond( payload( 'en', BEFORE_SAVE ) )
	await settle()

	assert.deepEqual( state.rules.value.map( ( rule ) => rule.id ), [ 10 ] )
	assert.equal( state.deploy.value.state, 'pending' )
	assert.equal( calls.length, 2 )
} )

test( 'a save that no longer describes the list keeps both the write and the newer view', async () => {
	const { state, exposed, calls } = mount()

	assert.equal( exposed.openFromReport( { query: 'couch', language: 'en' } ), 'opened' )
	const saving = state.saveRule( { id: 0, type: 'equivalent', terms: [ 'couch', 'sofa' ], target: [] } )
	state.perPage.value = 50
	await settle()
	assert.deepEqual( calls.map( ( call ) => [ call.body.action, call.body.per_page ] ), [ [ 'xfacets_save_synonym', '25' ], [ 'xfacets_list_synonyms', '50' ] ] )

	calls[ 1 ].respond( payload( 'en', { ...BEFORE_SAVE, per_page: 50 } ) )
	await settle()
	calls[ 0 ].respond( payload( 'en', SAVED ) )
	await saving
	await settle()
	assert.equal( state.perPage.value, 50, 'the 25-row save answer does not undo the newer page size' )
	assert.equal( state.notice.value.title, 'Rule saved. Deploy to make it live.' )

	// Nothing on screen is known to include the write, so the current view is read once more.
	assert.deepEqual( [ calls[ 2 ].body.action, calls[ 2 ].body.per_page ], [ 'xfacets_list_synonyms', '50' ] )
	calls[ 2 ].respond( payload( 'en', { ...SAVED, per_page: 50 } ) )
	await settle()
	assert.deepEqual( state.rules.value.map( ( rule ) => rule.id ), [ 10 ] )
	assert.equal( state.deploy.value.state, 'pending' )
	assert.equal( state.perPage.value, 50 )
	assert.equal( calls.length, 3 )
} )

test( 'delete and toggle answers outrank reads that were already on their way', async () => {
	const { state, calls } = mount()
	const rule = SAVED.rules[ 0 ]

	state.rules.value = [ rule ]
	state.deleteOne( rule.id )
	state.filters.search = 'c'
	await sleep( 300 )
	assert.deepEqual( calls.map( ( call ) => call.body.action ), [ 'xfacets_delete_synonyms', 'xfacets_list_synonyms' ] )
	assert.equal( calls[ 0 ].body.search, '', 'the delete was sent for the unfiltered list' )
	calls[ 1 ].respond( payload( 'en', { rules: [ rule ], total: 1 } ) )
	await settle()
	calls[ 0 ].respond( payload( 'en', { removed: 1, deploy: { state: 'pending', revision: 3, deployed_revision: 2, error: '' } } ) )
	await settle()
	assert.deepEqual( [ calls[ 2 ].body.action, calls[ 2 ].body.search ], [ 'xfacets_list_synonyms', 'c' ], 'the filtered view is read after the delete' )
	calls[ 2 ].respond( payload( 'en', { deploy: { state: 'pending', revision: 3, deployed_revision: 2, error: '' } } ) )
	await settle()
	assert.deepEqual( state.rules.value, [], 'the deleted rule does not come back' )
	assert.equal( state.deploy.value.revision, 3 )

	state.selection.value = [ 4 ]
	state.toggleSelected( false )
	await settle()
	state.perPage.value = 50
	await settle()
	calls[ 4 ].respond( payload( 'en', { per_page: 50, rules: [ { id: 4, type: 'equivalent', terms: [ 'a', 'b' ], target: [], enabled: true } ], total: 1 } ) )
	await settle()
	calls[ 3 ].respond( payload( 'en', { rules: [ { id: 4, type: 'equivalent', terms: [ 'a', 'b' ], target: [], enabled: false } ], total: 1, deploy: { state: 'pending', revision: 4, deployed_revision: 2, error: '' } } ) )
	await settle()
	assert.deepEqual( [ calls[ 5 ].body.action, calls[ 5 ].body.per_page ], [ 'xfacets_list_synonyms', '50' ] )
	calls[ 5 ].respond( payload( 'en', { per_page: 50, rules: [ { id: 4, type: 'equivalent', terms: [ 'a', 'b' ], target: [], enabled: false } ], total: 1, deploy: { state: 'pending', revision: 4, deployed_revision: 2, error: '' } } ) )
	await settle()
	assert.equal( state.rules.value[ 0 ].enabled, false, 'the toggled state is not reverted by the earlier read' )
	assert.equal( state.perPage.value, 50 )
	assert.equal( state.busy.value, false )
} )

test( 'a deploy answer outranks a read that started while it was running', async () => {
	const { state, calls } = mount()

	state.deploy.value = { state: 'pending', revision: 2, deployed_revision: 1, error: '' }
	const deploying = state.deployNow()
	state.filters.search = 'x'
	await sleep( 300 )
	calls[ 1 ].respond( payload( 'en', { deploy: { state: 'pending', revision: 2, deployed_revision: 1, error: '' } } ) )
	await settle()
	calls[ 0 ].respond( payload( 'en', { deploy: { state: 'live', revision: 2, deployed_revision: 2, error: '' } } ) )
	await deploying
	await settle()
	assert.equal( calls[ 2 ].body.search, 'x' )
	calls[ 2 ].respond( payload( 'en', { deploy: { state: 'live', revision: 2, deployed_revision: 2, error: '' } } ) )
	await settle()
	assert.equal( state.deploy.value.state, 'live' )
	assert.equal( state.notice.value.title, 'Search analyzer reloaded — synonyms are live.' )
} )

// A failed persisted-state reader exposes unknown revisions, never a fabricated live set.
test( 'synonym table refuses a live badge when deployment revisions are unavailable', async () => {
	const { default: SynonymsTable } = await import( './src/apps/admin/elastic-server/SynonymsTable.vue' )
	const props = { rules: [], selected: [], overlaps: {}, revision: null, deployedRevision: null, t: ( key ) => key }
	const state = effectScope().run( () => SynonymsTable.setup( props, { expose() {}, emit() {}, attrs: {}, slots: {} } ) )
	const rule = { id: 1, enabled: true, status: 'active' }
	assert.equal( state.statusOf( rule ), 'unavailable' )
	assert.equal( state.statusLabel( rule ), 'Unavailable' )
	props.revision = 4; props.deployedRevision = 3
	assert.equal( state.statusOf( rule ), 'pending' )
	props.deployedRevision = 4
	assert.equal( state.statusOf( rule ), 'live' )
} )

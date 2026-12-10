// XFT-197 Connection tab: Disconnect environment and the recovery of a pending environment action.
//
// The real `ConnectionTab.vue` is compiled with Vue's own SFC compiler, like Vite does in
// development: its setup bindings plus a server render function. Behaviour runs the real setup —
// refs, computed state and the real admin client — against an admin-ajax whose responses the test
// releases one by one. Markup is the same component rendered with `vue/server-renderer`, including
// its teleported modals. The browser itself is not exercised here.
// Run: node --test assets/vue/connection-disconnect.test.mjs
import test from 'node:test'
import assert from 'node:assert/strict'
import { register } from 'node:module'
import { setTimeout as sleep } from 'node:timers/promises'

const src = new URL( './src/', import.meta.url ).href
const compiler = import.meta.resolve( '@vue/compiler-sfc' )
register( 'data:text/javascript,' + encodeURIComponent( `
import { readFileSync } from 'node:fs'
import { createHash } from 'node:crypto'
import { parse, compileScript, compileTemplate } from ${ JSON.stringify( compiler ) }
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
	const id = createHash( 'sha256' ).update( url ).digest( 'hex' ).slice( 0, 8 )
	const script = compileScript( descriptor, { id, genDefaultAs: '_sfc_main' } )
	let source = script.content
	if ( descriptor.template ) {
		const template = compileTemplate( { source: descriptor.template.content, filename: url, id, ssr: true, compilerOptions: { bindingMetadata: script.bindings } } )
		source += '\\n' + template.code + '\\n_sfc_main.ssrRender = ssrRender\\n'
	}
	return { format: 'module', source: source + '\\nexport default _sfc_main\\n', shortCircuit: true }
}` ) )

const { effectScope, reactive, createSSRApp } = await import( 'vue' )
const { renderToString } = await import( 'vue/server-renderer' )
const { default: ConnectionTab } = await import( './src/apps/admin/elastic-server/ConnectionTab.vue' )
const { applyEnvironmentResponse, environmentView, normalizeEnvironment } = await import( './src/apps/admin/elastic-server/environment-actions.js' )

// --- Fixtures: the exact browser-safe shapes the accepted PHP handlers send ------------------------

const SITE = 'https://staging.example/'

function assignment( slot = 2, extra = {} ) {
	return { slot, role: 1 === slot ? 'main' : 'secondary', label: 1 === slot ? 'Main' : `Environment ${ slot }`, analytics_eligible: 1 === slot, requires_full_sync: false, index_mode: 'language_partitions_v1', committed_manifest_revision: 6, ...extra }
}

function registry( revision, { slot2 = 'connected', slot2Url = SITE, slot3 = 'connected' } = {} ) {
	const row = ( slot, label, url, state ) => ( { slot, role: 1 === slot ? 'main' : 'secondary', label, site_url: 'unassigned' === state ? '' : url, connection_state: state, analytics_eligible: 1 === slot, index_mode: 'language_partitions_v1', committed_manifest_revision: 4 } )
	return { schema_version: 1, max_slots: 3, revision, slots: [ row( 1, 'Main', 'https://shop.example/', 'connected' ), row( 2, 'Environment 2', slot2Url, slot2 ), row( 3, 'Environment 3', 'https://dev.example/', slot3 ) ] }
}

const ASSIGNED = { state: 'assigned', slot: 2 }
function pending( extra = {} ) {
	return { state: 'pending', slot: 2, ambiguous: true, may_keep: false, may_retry: true, may_reconfirm: true, warned: false, copy_context: false, authority_changed: false, last_result: 'uncertain', last_code: 'http_request_failed', last_status: 0, ...extra }
}
function claiming( extra = {} ) {
	return { state: 'claiming', target_slot: 2, phase: 'sending', ambiguous: true, may_retry: true, may_check_ownership: true, may_cancel: false, copy_context: false, authority_changed: false, last_result: 'uncertain', last_code: 'http_request_failed', last_status: 0, probe_outcome: '', ...extra }
}

function listData( revision, environment, current, extra = {} ) {
	return { registry: registry( revision, extra.registry ), assignment: current, copied_site: Boolean( extra.copied ), current_site_url: SITE, environment }
}

// --- Harness ---------------------------------------------------------------------------------

function props( { environment = ASSIGNED, current = assignment(), canManage = true, syncRunning = false, status = 'connected', elasticAvailable = true } = {} ) {
	return {
		es: reactive( { sync_batch_size: 300, status: { state: status }, index_slot: { assignment: current, can_manage: canManage, sync_running: syncRunning, environment } } ),
		config: { ajax_url: '/wp-admin/admin-ajax.php', nonce: 'nonce-1', urls: { start_sync: '#sync', license: '#license' } },
		t: ( key ) => key,
		elasticAvailable,
		checkingConnection: false,
	}
}

/** The tab's real setup on an admin-ajax that answers only when the test says so. */
function mount( options = {} ) {
	const calls = []
	const emitted = []
	globalThis.fetch = ( url, { body } ) => new Promise( ( resolve, reject ) => {
		calls.push( {
			body: Object.fromEntries( new URLSearchParams( String( body ) ) ),
			respond( data, ok = true, status = 200 ) {
				resolve( { ok, status, json: async () => ( { success: ok, data } ) } )
			},
			/** The answer never arrives (connection dropped, timeout): the outcome is not observed. */
			fail() {
				reject( new TypeError( 'Failed to fetch' ) )
			},
			/** An answer that is not JSON, e.g. a PHP fatal page or a proxy error page. */
			respondRaw( text, status = 200 ) {
				resolve( { ok: 200 === status, status, json: async () => JSON.parse( text ) } )
			},
		} )
	} )
	const input = props( options )
	const state = effectScope().run( () => ConnectionTab.setup( input, { expose() {}, emit: ( ...args ) => emitted.push( args ), attrs: {}, slots: {} } ) )

	return { state, calls, emitted, es: input.es, actions: () => calls.map( ( call ) => call.body.action ) }
}

const settle = () => sleep( 0 )

/** Server-render the real component; `before` may set its state first (e.g. open a modal). */
async function render( options = {}, before ) {
	const component = { ...ConnectionTab, setup( p, ctx ) { const state = ConnectionTab.setup( p, ctx ); before?.( state ); return state } }
	const context = {}
	const html = await renderToString( createSSRApp( component, props( options ) ), context )
	return html + Object.values( context.teleports || {} ).join( '' )
}

/** Every button of rendered markup, as `{ attrs, text }`. */
function buttons( html ) {
	return [ ...html.matchAll( /<button([^>]*)>([\s\S]*?)<\/button>/g ) ].map( ( match ) => ( {
		attrs: Object.fromEntries( [ ...match[ 1 ].matchAll( /([\w-]+)(?:="([^"]*)")?/g ) ].map( ( attr ) => [ attr[ 1 ], attr[ 2 ] ?? '' ] ) ),
		text: match[ 2 ].replace( /<[^>]+>/g, '' ).replace( /<!--[\s\S]*?-->/g, '' ).trim(),
	} ) )
}
const labels = ( html ) => buttons( html ).map( ( button ) => button.text )

/** Mount an assigned site and answer its first list at `revision`. */
async function assignedWithList( revision = 7, options = {} ) {
	const mounted = mount( options )
	mounted.state.loadSlots()
	await settle()
	mounted.calls[ 0 ].respond( listData( revision, ASSIGNED, assignment(), options ) )
	await settle()
	return mounted
}

// --- Disconnect --------------------------------------------------------------------------------

test( 'Disconnect is offered only for this site’s own confirmed assignment, never during a sync or for a copy', async () => {
	const { state } = await assignedWithList( 7 )
	assert.equal( state.view.value.canDisconnect, true )
	assert.equal( state.view.value.disconnectDisabled, false )

	const running = await assignedWithList( 7, { syncRunning: true } )
	assert.equal( running.state.view.value.disconnectDisabled, true )
	running.state.openDisconnect()
	assert.equal( running.state.disconnectDialogOpen.value, false, 'A running sync still opened the confirmation.' )

	const copy = mount()
	copy.state.loadSlots()
	await settle()
	copy.calls[ 0 ].respond( listData( 7, ASSIGNED, assignment(), { copied: true, registry: { slot2Url: 'https://source.example/' } } ) )
	await settle()
	assert.equal( copy.state.view.value.canDisconnect, false, 'A database copy was offered to release the source site’s slot.' )

	const html = await render()
	assert.ok( labels( html ).includes( 'Disconnect environment' ), 'The labelled action is missing.' )
	assert.equal( buttons( html ).find( ( b ) => 'Disconnect environment' === b.text ).attrs.type, 'button', 'The action would submit the settings form.' )
	assert.ok( ! labels( await render( { canManage: false } ) ).includes( 'Disconnect environment' ), 'Disconnect was offered without an active license.' )
} )

test( 'the confirmation states the consequences, and Cancel, close or Escape send nothing and change nothing', async () => {
	const html = await render( { current: assignment( 1 ), environment: { state: 'assigned', slot: 1 } }, ( state ) => { state.disconnectDialogOpen.value = true } )
	for ( const text of [
		'This site will use WordPress filtering instead of the managed index.',
		'Managed product indexing and Search Analytics collection stop on this site.',
		'The slot becomes available to another installation.',
		'Indexed products, synonym rules and Search Analytics data already stored stay in place. Nothing is reset or deleted.',
		'The installation that uses this slot next must complete its own full product sync.',
		'This is Main / Production',
	] ) {
		assert.ok( html.includes( text ), `The confirmation does not say: ${ text }` )
	}
	assert.match( html, /role="dialog" aria-modal="true"/ )
	assert.doesNotMatch( html, /revoked|immediately|deleted permanently/i, 'The confirmation promised revocation or deletion.' )
	for ( const button of buttons( html ) ) {
		if ( 'Save Changes' !== button.text ) {
			assert.equal( button.attrs.type, 'button', `${ button.text } would submit the settings form.` )
		}
	}

	const { state, calls, es } = await assignedWithList( 7 )
	const before = JSON.stringify( { assignment: es.index_slot.assignment, environment: es.index_slot.environment } )
	for ( let i = 0; i < 3; i++ ) {
		state.openDisconnect()
		assert.equal( state.disconnectDialogOpen.value, true )
		// Cancel, ×, Escape and the backdrop all only set the modal's v-model to false.
		state.disconnectDialogOpen.value = false
		await settle()
	}
	assert.equal( calls.length, 1, 'Cancelling the confirmation sent a request.' )
	assert.equal( JSON.stringify( { assignment: es.index_slot.assignment, environment: es.index_slot.environment } ), before )
	assert.equal( state.view.value.assigned, true )
} )

test( 'a confirmed disconnect sends exactly the slot, the displayed revision and the confirmation, then shows the fallback', async () => {
	const { state, calls, emitted, actions } = await assignedWithList( 7 )
	state.openDisconnect()
	state.confirmDisconnect()
	await settle()
	assert.deepEqual( calls[ 1 ].body, { action: 'xfacets_disconnect_index_slot', _xfacets_nonce: 'nonce-1', slot: '2', revision: '7', confirmation: 'disconnect-environment' } )
	assert.equal( state.disconnectDialogOpen.value, false )

	calls[ 1 ].respond( { assignment: null, environment: { state: 'disconnected' } } )
	await settle()
	await settle()
	assert.equal( state.assignment.value, null )
	assert.equal( state.view.value.state, 'disconnected' )
	assert.equal( state.view.value.live, false )
	assert.deepEqual( emitted.at( -1 ), [ 'check-connection', true ], 'The cached status was not refreshed.' )
	assert.deepEqual( actions(), [ 'xfacets_list_index_slots', 'xfacets_disconnect_index_slot', 'xfacets_list_index_slots' ] )

	// The follow-up list reloads read-only; nothing reclaims a slot.
	calls[ 2 ].respond( listData( 8, { state: 'disconnected' }, null, { registry: { slot2: 'unassigned' } } ) )
	await settle()
	assert.equal( calls.length, 3 )
	assert.equal( state.selectedSlot.value, null )
} )

test( 'a typed error carries the projection: a lost fence shows the pending state and never a live assignment', async () => {
	const { state, calls } = await assignedWithList( 7 )
	state.openDisconnect()
	state.confirmDisconnect()
	await settle()
	calls[ 1 ].respond( { code: 'xfacets_index_slot_fence_lost', message: 'The environment action lost its database lock and stopped.', environment: pending( { ambiguous: false, may_keep: true, may_reconfirm: false } ) }, false, 503 )
	await settle()
	await settle()
	assert.equal( state.view.value.state, 'pending' )
	assert.equal( state.view.value.assigned, false, 'A stale assignment stayed connected under a pending disconnect.' )
	assert.equal( state.slotError.value, 'The environment action lost its database lock and stopped.' )
	calls[ 2 ].respond( listData( 7, pending( { ambiguous: false, may_keep: true, may_reconfirm: false } ), null ) )
	await settle()
	assert.equal( state.slotError.value, 'The environment action lost its database lock and stopped.', 'The follow-up list hid the action error.' )
	assert.equal( state.assignment.value, null, 'A null assignment did not clear the displayed one.' )
} )

// --- Responses and stale state ------------------------------------------------------------------

test( 'a list that answers a null assignment clears the stale one the page loaded with', async () => {
	// The page loaded while assigned; meanwhile another tab disconnected this site.
	const { state, calls, es } = mount()
	state.loadSlots()
	await settle()
	calls[ 0 ].respond( listData( 8, { state: 'disconnected' }, null, { registry: { slot2: 'unassigned' } } ) )
	await settle()
	assert.equal( state.assignment.value, null, 'The stale assignment survived a list that reports none.' )
	assert.equal( es.index_slot.assignment, null )
	assert.equal( state.view.value.live, false )
} )

test( 'responses replace what they carry: null clears the assignment, absent keys keep it, unknown fails closed', () => {
	const current = { assignment: assignment(), environment: ASSIGNED }
	assert.equal( applyEnvironmentResponse( current, { assignment: null, environment: { state: 'disconnected' } } ).assignment, null )
	assert.deepEqual( applyEnvironmentResponse( current, { code: 'x', message: 'y' } ), { assignment: assignment(), environment: ASSIGNED } )
	assert.deepEqual( applyEnvironmentResponse( current, { environment: { state: 'surprise' } } ).environment, { state: 'unknown' } )
	assert.deepEqual( normalizeEnvironment( undefined ), { state: 'unknown' } )
	for ( const state of [ 'unavailable', 'needs_support', 'unknown' ] ) {
		const view = environmentView( { environment: { state }, assignment: assignment(), canManage: true, hasRegistry: true } )
		assert.deepEqual( [ view.canDisconnect, view.canChange, view.live, Object.values( view.recovery.actions ).some( Boolean ) ], [ false, false, false, false ], state )
	}
} )

test( 'LIVE and “connected” are never shown for a pending, disconnected or unreadable environment', async () => {
	const live = await render()
	assert.match( live, /xkit-live/ )
	for ( const environment of [ pending(), { state: 'disconnected' }, claiming(), { state: 'needs_support' }, null ] ) {
		// Even with a stale assignment object and a cached "connected" status.
		const html = await render( { environment, current: assignment(), status: 'connected', elasticAvailable: true } )
		assert.doesNotMatch( html, /xkit-live/, `LIVE shown for ${ environment?.state }` )
		assert.doesNotMatch( html, /Managed gateway connected|Environment connected/, `Connected shown for ${ environment?.state }` )
		assert.ok( ! labels( html ).includes( 'Disconnect environment' ) && ! labels( html ).includes( 'Change environment' ) )
	}
} )

// --- Pending disconnect -------------------------------------------------------------------------

test( 'a pending disconnect is shown from the bootstrap even without a license or a list', async () => {
	const html = await render( { environment: pending( { ambiguous: false, may_keep: true, may_reconfirm: false } ), current: null, canManage: false } )
	assert.match( html, /Disconnect not sent/ )
	assert.match( html, /Activate the license to send or check this action\./ )
	assert.deepEqual( labels( html ).filter( ( text ) => [ 'Retry', 'Keep environment', 'Confirm disconnect again', 'Check ownership', 'Cancel selection' ].includes( text ) ), [ 'Keep environment' ] )
	assert.doesNotMatch( html, /xkit-env-list/, 'A slot list was offered while a disconnect is pending.' )
} )

test( 'pending actions follow only the backend flags; Keep disappears once a request may have left', () => {
	const view = ( env, canManage = true ) => environmentView( { environment: env, assignment: null, canManage } ).recovery.actions
	assert.deepEqual( view( pending( { ambiguous: false, may_keep: true, may_reconfirm: false } ) ), { retry: true, keep: true, reconfirm: false, check: false, cancel: false } )
	assert.deepEqual( view( pending() ), { retry: true, keep: false, reconfirm: true, check: false, cancel: false } )
	assert.equal( view( pending( { may_keep: true } ) ).keep, false, 'Keep was offered after a request may have been sent.' )
	assert.deepEqual( view( pending( { may_retry: false, may_reconfirm: false } ) ), { retry: false, keep: false, reconfirm: false, check: false, cancel: false } )
	assert.deepEqual( view( pending(), false ), { retry: false, keep: false, reconfirm: false, check: false, cancel: false } )
} )

test( 'Retry resends only on a click; a refresh, a settings save or a 409 never retries or re-confirms', async () => {
	const { state, calls, actions } = mount( { environment: pending(), current: null } )
	state.loadSlots()
	await settle()
	calls[ 0 ].respond( listData( 9, pending(), null ) )
	await settle()
	assert.deepEqual( actions(), [ 'xfacets_list_index_slots' ], 'Loading the tab sent a pending action.' )

	state.runRecovery( 'retry' )
	await settle()
	assert.deepEqual( calls[ 1 ].body, { action: 'xfacets_retry_index_slot_action', _xfacets_nonce: 'nonce-1' }, 'Retry did not resend only the captured context.' )
	calls[ 1 ].respond( { code: 'xfacets_index_slot_control_plane_xfs_index_slot_revision_conflict', message: 'The index-slot assignment changed.', environment: pending( { last_result: 'refused', last_status: 409 } ) }, false, 409 )
	await settle()
	await settle()
	calls[ 2 ].respond( listData( 10, pending( { last_result: 'refused', last_status: 409 } ), null ) )
	await settle()
	state.loadSlots()
	await settle()
	calls[ 3 ].respond( listData( 10, pending( { last_result: 'refused', last_status: 409 } ), null ) )
	await settle()
	assert.deepEqual( actions(), [ 'xfacets_list_index_slots', 'xfacets_retry_index_slot_action', 'xfacets_list_index_slots', 'xfacets_list_index_slots' ], 'A 409 or a refresh triggered another mutation.' )
	assert.equal( state.reconfirmDialogOpen.value, false, 'A 409 opened the re-confirmation by itself.' )

	const html = await render( { environment: pending(), current: null } )
	assert.equal( buttons( html ).find( ( b ) => 'Save Changes' === b.text ).attrs.type, 'submit' )
	assert.ok( buttons( html ).filter( ( b ) => 'Save Changes' !== b.text ).every( ( b ) => 'button' === b.attrs.type ), 'An environment action would submit the settings form.' )
} )

test( 'Confirm disconnect again loads a fresh list, shows the ambiguity warning and sends that revision', async () => {
	const { state, calls, actions } = mount( { environment: pending(), current: null } )
	state.beginReconfirm()
	await settle()
	assert.deepEqual( actions(), [ 'xfacets_list_index_slots' ], 'Re-confirmation did not start with a fresh list.' )
	assert.equal( state.reconfirmDialogOpen.value, false )
	calls[ 0 ].respond( listData( 12, pending(), null ) )
	await settle()
	await settle()
	assert.equal( state.reconfirmDialogOpen.value, true )

	const html = await render( { environment: pending(), current: null }, ( s ) => { s.reconfirmDialogOpen.value = true } )
	assert.match( html, /The earlier attempt may already have released the slot/ )
	assert.match( html, /Another copy of this site with the same installation identity may have claimed it again since then\. This new confirmation would release that assignment too\./ )

	state.confirmReconfirm()
	await settle()
	assert.deepEqual( calls[ 1 ].body, { action: 'xfacets_reconfirm_index_slot_disconnect', _xfacets_nonce: 'nonce-1', revision: '12', confirmation: 'reconfirm-disconnect-with-warning' } )

	// A failed list opens nothing.
	const failed = mount( { environment: pending(), current: null } )
	failed.state.beginReconfirm()
	await settle()
	failed.calls[ 0 ].respond( { code: 'xfacets_index_slot_control_plane_unavailable', message: 'Unavailable.' }, false, 502 )
	await settle()
	await settle()
	assert.equal( failed.state.reconfirmDialogOpen.value, false )
	assert.equal( failed.calls.length, 1 )
} )

test( 'a changed license or control plane, or a copy, keeps the context and offers no resend', async () => {
	const changed = environmentView( { environment: pending( { authority_changed: true } ), assignment: null, canManage: true } ).recovery.actions
	assert.deepEqual( [ changed.retry, changed.reconfirm ], [ false, false ] )
	const html = await render( { environment: pending( { authority_changed: true } ), current: null } )
	assert.match( html, /Restore the original license and address to finish it; nothing is sent until then, and its context is kept\./ )
	assert.ok( ! labels( html ).includes( 'Retry' ) && ! labels( html ).includes( 'Use environment' ), 'A changed authority offered a resend or a fresh claim.' )

	const copy = environmentView( { environment: claiming( { copy_context: true } ), assignment: null, canManage: true } ).recovery.actions
	assert.deepEqual( [ copy.retry, copy.check ], [ false, true ], 'A copy may probe ownership but never resend the claim.' )
	const pendingCopy = environmentView( { environment: pending( { copy_context: true } ), assignment: null, canManage: true } ).recovery.actions
	assert.deepEqual( [ pendingCopy.retry, pendingCopy.reconfirm ], [ false, false ], 'A copy was offered to release the source site.' )
} )

// --- Interrupted claim and reconnect ----------------------------------------------------------

test( 'an interrupted claim offers Retry, Check ownership and Cancel only as the backend allows', async () => {
	assert.deepEqual( environmentView( { environment: claiming(), assignment: null, canManage: true } ).recovery.actions, { retry: true, keep: false, reconfirm: false, check: true, cancel: false } )
	assert.deepEqual( environmentView( { environment: claiming( { ambiguous: false, may_check_ownership: false, may_cancel: true } ), assignment: null, canManage: true } ).recovery.actions, { retry: true, keep: false, reconfirm: false, check: false, cancel: true } )
	assert.deepEqual( environmentView( { environment: { ...claiming(), state: 'reconnecting', may_check_ownership: false }, assignment: null, canManage: true } ).recovery.actions, { retry: true, keep: false, reconfirm: false, check: false, cancel: false } )

	const { state, calls } = mount( { environment: claiming(), current: null } )
	state.runRecovery( 'check' )
	await settle()
	assert.deepEqual( calls[ 0 ].body, { action: 'xfacets_check_index_slot_claim', _xfacets_nonce: 'nonce-1' } )
	state.runRecovery( 'cancel' )
	await settle()
	assert.equal( calls.length, 1, 'Cancel was sent although the backend does not allow it, or while busy.' )

	const html = await render( { environment: claiming(), current: null } )
	assert.match( html, /Environment selection not confirmed/ )
	assert.ok( labels( html ).includes( 'Retry' ) && labels( html ).includes( 'Check ownership' ) && ! labels( html ).includes( 'Cancel selection' ) )
	assert.doesNotMatch( html, /xkit-env-list/, 'A new claim was offered while one is pending.' )
} )

// --- After a disconnect ----------------------------------------------------------------------

test( 'after a disconnect only an explicit selection claims a free slot, without a confirmation token', async () => {
	const { state, calls, actions } = mount( { environment: { state: 'disconnected' }, current: null } )
	state.loadSlots()
	await settle()
	calls[ 0 ].respond( listData( 9, { state: 'disconnected' }, null, { registry: { slot2: 'unassigned' } } ) )
	await settle()
	assert.equal( state.view.value.canChange, true )
	state.requestEnvironmentChange()
	await settle()
	assert.deepEqual( actions(), [ 'xfacets_list_index_slots' ], 'A claim was sent without a selection.' )

	state.selectedSlot.value = 2
	state.requestEnvironmentChange()
	await settle()
	assert.deepEqual( calls[ 1 ].body, { action: 'xfacets_claim_index_slot', _xfacets_nonce: 'nonce-1', slot: '2', revision: '9' } )

	const html = await render( { environment: { state: 'disconnected' }, current: null } )
	assert.match( html, /Environment disconnected/ )
	assert.match( html, /Connecting again gives this site a new installation identity, requires a full product sync, and AI agent \(MCP\) access must be approved again\./ )
} )

// --- Mutations whose outcome was not observed (root review) ------------------------------------

/** No confirmed assignment, no LIVE, and no environment change of any kind is offered. */
function assertUnobserved( state, where ) {
	const view = state.view.value
	assert.equal( view.state, 'unobserved', `${ where }: the outcome was treated as known.` )
	assert.deepEqual( [ view.assigned, view.live, view.canDisconnect, view.canChange ], [ false, false, false, false ], `${ where }: a confirmed assignment or a change was still offered.` )
	assert.deepEqual( view.recovery.actions, { retry: false, keep: false, reconfirm: false, check: false, cancel: false }, `${ where }: recovery permissions were invented.` )
	assert.notEqual( state.serverBanner.value.title, 'Managed gateway connected', `${ where }: the banner still claims a connection.` )
	assert.equal( state.assignment.value, null, `${ where }: the last confirmed assignment is still shown as current.` )
}

test( 'a lost disconnect answer followed by a failed read shows no assignment, offers nothing and sends nothing more', async () => {
	const { state, calls, actions } = await assignedWithList( 7 )
	state.openDisconnect()
	state.confirmDisconnect()
	await settle()
	calls[ 1 ].fail()
	await settle()
	await settle()
	assert.equal( calls[ 2 ].body.action, 'xfacets_list_index_slots', 'The read-only follow-up was not a list.' )
	calls[ 2 ].fail()
	await settle()
	await settle()
	assertUnobserved( state, 'lost answer and failed read' )
	assert.equal( state.slotError.value, 'The answer to this environment action could not be read, so its outcome is unknown.' )
	assert.deepEqual( actions(), [ 'xfacets_list_index_slots', 'xfacets_disconnect_index_slot', 'xfacets_list_index_slots' ], 'A further mutation was sent.' )

	// Nothing explicit is possible except a read: every mutating entry point refuses.
	state.openDisconnect()
	state.confirmDisconnect()
	state.runRecovery( 'retry' )
	state.runRecovery( 'keep' )
	state.beginReconfirm()
	await settle()
	assert.equal( state.disconnectDialogOpen.value, false )
	assert.equal( calls.length, 3, 'An environment request left while the outcome was unknown.' )

	const html = await render( { environment: { state: 'unobserved' }, current: null } )
	assert.doesNotMatch( html, /xkit-live|Managed gateway connected|Environment connected/ )
	assert.match( html, /Outcome of the last environment action unknown/ )
	assert.deepEqual( labels( html ).filter( ( text ) => [ 'Disconnect environment', 'Change environment', 'Retry', 'Keep environment', 'Confirm disconnect again', 'Check ownership', 'Cancel selection', 'Use environment' ].includes( text ) ), [] )
	assert.ok( labels( html ).includes( 'Refresh environments' ), 'No read-only way to read the state again.' )
} )

test( 'a later read restores exactly the authoritative projection and its backend flags', async () => {
	for ( const [ projection, expected ] of [
		[ pending(), { retry: true, keep: false, reconfirm: true, check: false, cancel: false } ],
		[ { state: 'disconnected' }, { retry: false, keep: false, reconfirm: false, check: false, cancel: false } ],
	] ) {
		const { state, calls } = await assignedWithList( 7 )
		state.openDisconnect()
		state.confirmDisconnect()
		await settle()
		calls[ 1 ].fail()
		await settle()
		await settle()
		calls[ 2 ].fail()
		await settle()
		await settle()
		state.loadSlots( true )
		await settle()
		calls[ 3 ].respond( listData( 8, projection, null, { registry: { slot2: 'disconnected' === projection.state ? 'unassigned' : 'connected' } } ) )
		await settle()
		assert.equal( state.view.value.state, projection.state )
		assert.deepEqual( state.view.value.recovery.actions, expected, `Flags for ${ projection.state } were not the backend's.` )
		assert.equal( state.view.value.live, false )
		assert.equal( state.slotError.value, 'The answer to this environment action could not be read, so its outcome is unknown.', 'The action error disappeared.' )
		assert.equal( calls.length, 4 )
	}
} )

test( 'an unreadable answer or a mutation answer without its projection fails closed, on every coordinator action', async () => {
	const cases = [
		[ 'HTML error page', ( call ) => call.respondRaw( '<html><body>Fatal error</body></html>', 500 ) ],
		[ 'invalid JSON', ( call ) => call.respondRaw( '{"success":true,', 200 ) ],
		[ 'success without projection', ( call ) => call.respond( { assignment: null } ) ],
		[ 'success without assignment', ( call ) => call.respond( { environment: { state: 'disconnected' } } ) ],
		[ 'success with malformed projection', ( call ) => call.respond( { assignment: assignment(), environment: { state: 'surprise' } } ) ],
		[ 'empty success', ( call ) => call.respond( null ) ],
		[ 'refusal without projection', ( call ) => call.respond( { code: 'xfacets_index_slot_sync_running', message: 'Wait for the current product sync to finish before changing environments.' }, false, 409 ) ],
	]
	for ( const [ label, answer ] of cases ) {
		const { state, calls, actions } = await assignedWithList( 7 )
		state.openDisconnect()
		state.confirmDisconnect()
		await settle()
		answer( calls[ 1 ] )
		await settle()
		await settle()
		calls[ 2 ].fail()
		await settle()
		await settle()
		assertUnobserved( state, `disconnect: ${ label }` )
		assert.ok( state.slotError.value, `disconnect: ${ label }: no error shown.` )
		assert.equal( actions().filter( ( action ) => 'xfacets_list_index_slots' !== action ).length, 1, `disconnect: ${ label }: a mutation was repeated.` )
	}

	// The shared path: retry of a pending action, a claim after a disconnect, a copy reconnection.
	const retry = mount( { environment: pending(), current: null } )
	retry.state.runRecovery( 'retry' )
	await settle()
	retry.calls[ 0 ].respondRaw( '<html>502 Bad Gateway</html>', 502 )
	await settle()
	await settle()
	retry.calls[ 1 ].fail()
	await settle()
	await settle()
	assertUnobserved( retry.state, 'retry' )

	const claim = mount( { environment: { state: 'disconnected' }, current: null } )
	claim.state.loadSlots()
	await settle()
	claim.calls[ 0 ].respond( listData( 9, { state: 'disconnected' }, null, { registry: { slot2: 'unassigned' } } ) )
	await settle()
	claim.state.selectedSlot.value = 2
	claim.state.requestEnvironmentChange()
	await settle()
	claim.calls[ 1 ].fail()
	await settle()
	await settle()
	claim.calls[ 2 ].fail()
	await settle()
	await settle()
	assertUnobserved( claim.state, 'claim' )
	assert.equal( claim.state.selectedSlot.value, null, 'The claim selection stayed armed.' )

	const copy = mount()
	copy.state.loadSlots()
	await settle()
	copy.calls[ 0 ].respond( listData( 7, ASSIGNED, assignment(), { copied: true, registry: { slot2Url: 'https://source.example/', slot3: 'unassigned' } } ) )
	await settle()
	copy.state.selectedSlot.value = 3
	copy.state.requestEnvironmentChange()
	copy.state.confirmEnvironmentSwitch()
	await settle()
	assert.equal( copy.calls[ 1 ].body.action, 'xfacets_reconnect_index_slot_copy' )
	copy.calls[ 1 ].respond( { assignment: null } )
	await settle()
	await settle()
	copy.calls[ 2 ].fail()
	await settle()
	await settle()
	assertUnobserved( copy.state, 'copy reconnection' )
	assert.equal( copy.state.copiedSite.value, false, 'The copy conflict from the old list kept a stale assignment in view.' )
} )

test( 'a known pending action from the bootstrap stays visible with its flags when the list fails or the license is inactive', async () => {
	const { state, calls } = mount( { environment: pending( { ambiguous: false, may_keep: true, may_reconfirm: false } ), current: null } )
	state.loadSlots()
	await settle()
	calls[ 0 ].fail()
	await settle()
	await settle()
	assert.equal( state.view.value.state, 'pending', 'A failed read discarded a known pending action.' )
	assert.deepEqual( state.view.value.recovery.actions, { retry: true, keep: true, reconfirm: false, check: false, cancel: false } )

	const typed = mount( { environment: { ...claiming(), state: 'reconnecting', may_check_ownership: false }, current: null } )
	typed.state.loadSlots()
	await settle()
	typed.calls[ 0 ].respond( { code: 'xfacets_index_slot_control_plane_unavailable', message: 'Unavailable.' }, false, 502 )
	await settle()
	await settle()
	assert.equal( typed.state.view.value.state, 'reconnecting', 'A list refusal discarded a known reconnection.' )
	assert.equal( typed.state.view.value.recovery.actions.retry, true )

	const unlicensed = await render( { environment: pending( { ambiguous: false, may_keep: true, may_reconfirm: false } ), current: null, canManage: false } )
	assert.match( unlicensed, /Disconnect not sent/ )
	assert.ok( labels( unlicensed ).includes( 'Keep environment' ) )
} )

// --- Assigned shape (QA review) -------------------------------------------------------------------

/** Nothing about this state confirms ownership or offers a change. */
function assertNotConfirmed( state, where ) {
	const view = state.view.value
	assert.deepEqual( [ view.assigned, view.live, view.canDisconnect, view.canChange ], [ false, false, false, false ], `${ where }: ownership was confirmed or a change offered.` )
	assert.notEqual( state.serverBanner.value.title, 'Managed gateway connected', `${ where }: the banner claims a connection.` )
}

const BAD_SLOTS = [ [ 'missing', undefined ], [ 'null', null ], [ 'array', [ 2 ] ], [ 'string', '2' ], [ 'zero', 0 ], [ 'four', 4 ], [ 'fraction', 2.5 ], [ 'negative', -1 ] ]

test( 'an "assigned" success with an empty assignment and no slot is not ownership, even when the follow-up read fails', async () => {
	const { state, calls, actions } = await assignedWithList( 7 )
	state.openDisconnect()
	state.confirmDisconnect()
	await settle()
	calls[ 1 ].respond( { environment: { state: 'assigned' }, assignment: {} } )
	await settle()
	await settle()
	calls[ 2 ].fail()
	await settle()
	await settle()
	assertNotConfirmed( state, 'root case' )
	assert.equal( state.view.value.state, 'unobserved' )
	state.openDisconnect()
	state.confirmDisconnect()
	state.beginSwitch()
	state.selectedSlot.value = 3
	state.requestEnvironmentChange()
	await settle()
	assert.deepEqual( actions(), [ 'xfacets_list_index_slots', 'xfacets_disconnect_index_slot', 'xfacets_list_index_slots' ], 'A new mutation was sent.' )
} )

test( 'a mutation answer naming an invalid or mismatched slot is unobserved', async () => {
	const answers = [
		...BAD_SLOTS.map( ( [ label, slot ] ) => [ `projection slot ${ label }`, { environment: { state: 'assigned', slot }, assignment: assignment( 2 ) } ] ),
		...BAD_SLOTS.map( ( [ label, slot ] ) => [ `assignment slot ${ label }`, { environment: ASSIGNED, assignment: { ...assignment( 2 ), slot } } ] ),
		[ 'mismatched slots', { environment: ASSIGNED, assignment: assignment( 3 ) } ],
		[ 'array assignment', { environment: ASSIGNED, assignment: [ assignment( 2 ) ] } ],
		[ 'assigned without assignment', { environment: ASSIGNED, assignment: null } ],
	]
	for ( const [ label, answer ] of answers ) {
		const { state, calls } = await assignedWithList( 7 )
		state.openDisconnect()
		state.confirmDisconnect()
		await settle()
		calls[ 1 ].respond( answer )
		await settle()
		await settle()
		calls[ 2 ].fail()
		await settle()
		await settle()
		assertNotConfirmed( state, label )
		assert.equal( state.view.value.state, 'unobserved', `${ label }: treated as an observed outcome.` )
		assert.equal( calls.length, 3, `${ label }: a further request was sent.` )
	}
} )

test( 'a read-only list or the bootstrap with an invalid slot fails closed instead of restoring ownership', async () => {
	// The read-only form of the root case: neither side names a slot.
	const empty = mount( { environment: pending(), current: null } )
	empty.state.loadSlots()
	await settle()
	empty.calls[ 0 ].respond( { ...listData( 8, { state: 'assigned' }, null ), assignment: {} } )
	await settle()
	assertNotConfirmed( empty.state, 'list with assigned projection and empty assignment' )
	const bootstrap = await render( { environment: { state: 'assigned' }, current: {} } )
	assert.doesNotMatch( bootstrap, /xkit-live|Managed gateway connected|Environment connected/, 'An empty bootstrap assignment was shown as connected.' )

	for ( const [ label, slot ] of BAD_SLOTS ) {
		const { state, calls } = mount( { environment: pending(), current: null } )
		state.loadSlots()
		await settle()
		calls[ 0 ].respond( listData( 8, { state: 'assigned', slot }, assignment( 2 ) ) )
		await settle()
		assertNotConfirmed( state, `list projection slot ${ label }` )
		assert.equal( state.view.value.recovery?.actions.retry ?? false, false, `list ${ label }: actions were invented.` )

		const bad = mount( { environment: pending(), current: null } )
		bad.state.loadSlots()
		await settle()
		bad.calls[ 0 ].respond( listData( 8, ASSIGNED, { ...assignment( 2 ), slot } ) )
		await settle()
		assertNotConfirmed( bad.state, `list assignment slot ${ label }` )

		const html = await render( { environment: { state: 'assigned', slot }, current: assignment( 2 ) } )
		assert.doesNotMatch( html, /xkit-live|Managed gateway connected|Environment connected/, `bootstrap slot ${ label } shown as connected.` )
		assert.ok( ! labels( html ).includes( 'Disconnect environment' ) && ! labels( html ).includes( 'Change environment' ), `bootstrap slot ${ label } offered a change.` )
	}
} )

test( 'valid slots 1, 2 and 3 still confirm ownership from a mutation answer and from a read', async () => {
	for ( const slot of [ 1, 2, 3 ] ) {
		const { state, calls } = mount( { environment: { state: 'disconnected' }, current: null } )
		state.loadSlots()
		await settle()
		calls[ 0 ].respond( listData( 9, { state: 'disconnected' }, null, { registry: { slot2: 'unassigned', slot3: 'unassigned' } } ) )
		await settle()
		state.selectedSlot.value = 2
		state.requestEnvironmentChange()
		await settle()
		calls[ 1 ].respond( { environment: { state: 'assigned', slot }, assignment: assignment( slot ) } )
		await settle()
		await settle()
		assert.deepEqual( [ state.view.value.state, state.view.value.assigned, state.view.value.live ], [ 'assigned', true, true ], `slot ${ slot } from a mutation answer` )
		calls[ 2 ].respond( listData( 10, { state: 'assigned', slot }, assignment( slot ) ) )
		await settle()
		assert.deepEqual( [ state.view.value.assigned, state.view.value.canDisconnect, state.view.value.canChange ], [ true, true, true ], `slot ${ slot } from a read` )
		const html = await render( { environment: { state: 'assigned', slot }, current: assignment( slot ) } )
		assert.match( html, /xkit-live/, `slot ${ slot } bootstrap` )
	}
} )

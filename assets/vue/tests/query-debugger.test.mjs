// Query Debugger state: the displayed listing's capture, stale and failed searches,
// action results bound to their generation, and exact JSON display.
// Run: node --test assets/vue/tests/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'
import {
	DISPLAY_LIMIT,
	beginAction,
	beginSearch,
	capturedBody,
	createDebuggerState,
	displayText,
	finishAction,
	formatJson,
	hasUnexecutedEdits,
	resetPlayground,
	settleSearch,
} from '../src/query-debugger-state.mjs'

const receipt = ( id, final = '{"query":{"match_all":{}},"size":12}' ) => ( { capture: { id, final, generated: final }, payload: '{}', proof: 'p-' + id } )

test( 'the initial page capture is the starting point; a missing one is explicit', () => {
	const state = createDebuggerState( receipt( 'page' ) )
	assert.equal( state.current.capture.id, 'page' )
	assert.equal( state.notice, null )
	assert.equal( state.body, '{\n  "query": {\n    "match_all": {}\n  },\n  "size": 12\n}' )
	assert.equal( createDebuggerState( null ).notice, 'missing' )
} )

test( 'only the newest search settles, and a success replaces the capture and clears tool results', () => {
	const state = createDebuggerState( receipt( 'page' ) )
	state.experiment = { outcome: 'executed' }
	beginSearch( state, 1 )
	beginSearch( state, 2 )
	assert.equal( settleSearch( state, 1, { ok: true, replaced: true, receipt: receipt( 'old' ) } ), false, 'A superseded search was applied.' )
	assert.equal( state.current.capture.id, 'page' )
	assert.equal( settleSearch( state, 2, { ok: true, replaced: true, receipt: receipt( 'new' ) } ), true )
	assert.deepEqual( [ state.current.capture.id, state.source, state.sequence, state.pending, state.experiment ], [ 'new', 'refinement', 2, null, null ] )
	assert.equal( beginSearch( state, 2 ), false, 'A repeated sequence restarted a search.' )
} )

test( 'a failed newest search keeps the displayed capture and says so', () => {
	const state = createDebuggerState( receipt( 'page' ) )
	beginSearch( state, 1 )
	settleSearch( state, 1, { ok: false, replaced: false, receipt: { capture: { id: 'failed', execution: { path: 'failed' } } }, code: 'search_unavailable' } )
	assert.deepEqual( [ state.current.capture.id, state.notice, state.failure.capture.id ], [ 'page', 'failed', 'failed' ] )
	beginSearch( state, 2 )
	settleSearch( state, 2, { ok: false, replaced: false, receipt: null, code: 'rate_limited' } )
	assert.equal( state.notice, 'refused' )
	beginSearch( state, 3 )
	settleSearch( state, 3, { ok: true, replaced: true, receipt: null } )
	assert.deepEqual( [ state.current, state.notice ], [ null, 'missing' ], 'Results without a capture were presented as captured.' )
	beginSearch( state, 4 )
	settleSearch( state, 4, { ok: true, replaced: true, receipt: { capture: { unavailable: 'too_large' }, payload: null, proof: null } } )
	assert.equal( state.notice, 'too_large' )
} )

test( 'tool results that started before a selection change are discarded', () => {
	const state = createDebuggerState( receipt( 'page' ) )
	const token = beginAction( state, 'run' )
	assert.ok( token )
	assert.equal( beginAction( state, 'check' ), null, 'Two actions ran at once.' )
	beginSearch( state, 1 )
	assert.equal( finishAction( state, token, { ok: true, data: { outcome: 'executed' } } ), false )
	assert.deepEqual( [ state.experiment, state.discarded, state.busy ], [ null, true, null ] )
	assert.equal( beginAction( state, 'run' ), null, 'An action started while a search was pending.' )
	settleSearch( state, 1, { ok: true, replaced: true, receipt: receipt( 'new' ) } )
	const run = beginAction( state, 'run' )
	assert.equal( finishAction( state, run, { ok: true, data: { outcome: 'executed', executed_body: '{"size":1}' } } ), true )
	assert.equal( state.experiment.outcome, 'executed' )
	const check = beginAction( state, 'check' )
	finishAction( state, check, { ok: false, data: { code: 'xfacets_debug_rate_limited', message: 'Try again' } } )
	assert.equal( state.error.code, 'xfacets_debug_rate_limited' )
	assert.equal( state.experiment.outcome, 'executed', 'A failed check removed the experiment.' )
} )

test( 'reset restores the captured body and invalidates in-flight results', () => {
	const state = createDebuggerState( receipt( 'page' ) )
	state.body = '{"size":1}'
	const token = beginAction( state, 'run' )
	resetPlayground( state )
	assert.equal( finishAction( state, token, { ok: true, data: { outcome: 'executed' } } ), false )
	assert.equal( state.body, capturedBody( state.current ) )
	assert.equal( hasUnexecutedEdits( state ), false )
	state.body = '{"size": 2}'
	assert.equal( hasUnexecutedEdits( state ), true )
	state.experiment = { executed_body: '{"size":2}' }
	assert.equal( hasUnexecutedEdits( state ), false, 'Whitespace-only differences counted as unexecuted edits.' )
} )

test( 'JSON is indented without re-encoding any value', () => {
	const text = '{"a":1.0,"b":[],"c":{},"d":"x,y:{z}","e":12345678901234567890,"f":[{"g":null}]}'
	const formatted = formatJson( text )
	assert.match( formatted, /"a": 1\.0,/ )
	assert.match( formatted, /"b": \[\],/ )
	assert.match( formatted, /"c": \{\},/ )
	assert.match( formatted, /"d": "x,y:\{z\}"/ )
	assert.match( formatted, /12345678901234567890/ )
	assert.equal( formatted.replace( /\s+(?=(?:[^"]*"[^"]*")*[^"]*$)/g, '' ), text, 'Formatting changed a token.' )
} )

test( 'display shortening is explicit and never applies to the editor text', () => {
	const long = 'x'.repeat( DISPLAY_LIMIT + 5 )
	assert.deepEqual( displayText( long ).shortened, true )
	assert.equal( displayText( long ).text.length, DISPLAY_LIMIT )
	assert.deepEqual( displayText( '{}' ), { text: '{}', shortened: false } )
	const state = createDebuggerState( receipt( 'big', '{"q":"' + long + '"}' ) )
	assert.ok( state.body.includes( long ), 'The editor received a shortened body.' )
} )

// --- Docked UI integration: ephemeral draft, origin, guards and expiry --------------------------

test( 'an edited draft keeps only its text and its first origin across several refinements', async () => {
	const { blockedReason, currentOrigin, editState } = await import( '../src/query-debugger-state.mjs' )
	const state = createDebuggerState( receipt( 'page', '{"size":12}' ), { now: 0 } )
	state.body = '{\n  "size": 5\n}'
	state.experiment = { outcome: 'executed', executed_body: '{"size":5}', receipt: { proof: 'old' } }
	state.diagnostic = { verdict: 'eligible' }
	for ( const sequence of [ 1, 2, 3 ] ) {
		beginSearch( state, sequence )
		settleSearch( state, sequence, { ok: true, replaced: true, receipt: receipt( 'r' + sequence, `{"size":${ sequence }}` ) }, 1000 * sequence )
	}
	assert.equal( state.body, '{\n  "size": 5\n}', 'The draft text was replaced.' )
	assert.deepEqual( state.draftFrom, { source: 'page', sequence: 0 }, 'The draft origin was relabelled to an intermediate capture.' )
	assert.deepEqual( currentOrigin( state ), { source: 'refinement', sequence: 3 } )
	assert.deepEqual( [ state.experiment, state.diagnostic ], [ null, null ], 'Results of an older capture survived.' )
	assert.equal( state.current.capture.id, 'r3', 'Run would not target the newest capture.' )
	assert.equal( editState( state ), 'edited' )
	assert.equal( blockedReason( state, 3000 ), null )

	resetPlayground( state )
	assert.deepEqual( [ state.body, state.draftFrom ], [ '{\n  "size": 3\n}', null ], 'Load current capture did not load it.' )
	assert.equal( editState( state ), 'captured' )
} )

test( 'an unedited body follows the newest capture without an origin', () => {
	const state = createDebuggerState( receipt( 'page', '{"size":12}' ) )
	beginSearch( state, 1 )
	settleSearch( state, 1, { ok: true, replaced: true, receipt: receipt( 'r1', '{"size":24}' ) } )
	assert.deepEqual( [ state.body, state.draftFrom ], [ '{\n  "size": 24\n}', null ] )
	beginSearch( state, 2 )
	settleSearch( state, 2, { ok: false, replaced: false, receipt: null, code: 'search_unavailable' } )
	assert.equal( state.current.capture.id, 'r1', 'A failed refinement replaced the capture.' )
} )

test( 'the receipt lifetime and context errors block Run and Check until a new capture', async () => {
	const { blockedReason, isExpired } = await import( '../src/query-debugger-state.mjs' )
	const state = createDebuggerState( receipt( 'page' ), { now: 10000, ttl: 300 } )
	assert.equal( isExpired( state, 10000 + 290000 ), false )
	assert.equal( isExpired( state, 10000 + 296000 ), true, 'The safety margin was not applied.' )
	assert.equal( blockedReason( state, 10000 + 296000 ), 'expired' )
	assert.equal( beginAction( state, 'run', 10000 + 296000 ), null, 'An expired capture could start an action.' )

	beginSearch( state, 1 )
	assert.equal( blockedReason( state, 0 ), 'pending' )
	settleSearch( state, 1, { ok: true, replaced: true, receipt: receipt( 'r1' ) }, 400000 )
	assert.equal( blockedReason( state, 400000 ), null, 'A new capture did not restart the lifetime.' )

	const token = beginAction( state, 'check', 400000 )
	assert.equal( blockedReason( state, 400000 ), 'busy' )
	assert.equal( beginAction( state, 'run', 400000 ), null, 'A second action started while one was running.' )
	finishAction( state, token, { ok: false, data: { code: 'xfacets_debug_context_changed', message: 'Reload' } } )
	assert.deepEqual( [ state.invalid, state.error.kind, blockedReason( state, 400000 ) ], [ 'xfacets_debug_context_changed', 'check', 'invalid' ] )
	beginSearch( state, 2 )
	settleSearch( state, 2, { ok: true, replaced: true, receipt: receipt( 'r2' ) }, 401000 )
	assert.equal( blockedReason( state, 401000 ), null, 'A new capture did not clear the invalid context.' )
	state.current = { capture: { id: 'x' }, payload: null, proof: null }
	assert.equal( blockedReason( state, 401000 ), 'missing' )
} )

test( 'a response that arrives after a newer search is discarded even after it settled', () => {
	const state = createDebuggerState( receipt( 'page' ) )
	const token = beginAction( state, 'run' )
	beginSearch( state, 1 )
	settleSearch( state, 1, { ok: true, replaced: true, receipt: receipt( 'r1' ) } )
	assert.equal( finishAction( state, token, { ok: true, data: { outcome: 'executed', receipt: { proof: 'stale' } } } ), false )
	assert.deepEqual( [ state.experiment, state.discarded, state.busy ], [ null, true, null ], 'A stale experiment or receipt was kept.' )
} )

test( 'highlighting keeps every character of the formatted body', async () => {
	const { highlightLines } = await import( '../src/query-debugger-state.mjs' )
	const text = formatJson( '{"a":-1.0e-5,"b":"x\\"y: 2","c":[true,null,{}],"d":9223372036854775807}' )
	const lines = highlightLines( text )
	assert.equal( lines.map( ( line ) => line.map( ( part ) => part.t ).join( '' ) ).join( '\n' ), text )
	assert.ok( lines.flat().some( ( part ) => 'num' === part.c && '-1.0e-5' === part.t ) )
	assert.ok( lines.flat().some( ( part ) => 'num' === part.c && '9223372036854775807' === part.t ), 'A large integer was not shown verbatim.' )
	assert.ok( lines.flat().some( ( part ) => 'key' === part.c && '"b"' === part.t ) )
	assert.ok( lines.flat().some( ( part ) => 'str' === part.c && '"x\\"y: 2"' === part.t ) )
} )

test( 'Edit in Playground loads the chosen body exactly: generated differs from final, and a not-sent body is labelled', async () => {
	const { bodyKind, loadBody, loadPlan } = await import( '../src/query-debugger-state.mjs' )
	const generated = '{"query":{"match_all":{}},"size":12,"from":0}'
	const final = '{"query":{"match_all":{}},"size":12,"from":0,"post_filter":{"range":{"price.current":{"lte":20,"gte":1.10}}}}'
	const customized = { capture: { id: 'page', generated, final, filtered: null }, payload: '{}', proof: 'p' }
	const state = createDebuggerState( customized )
	assert.equal( state.bodySource, 'final' )
	assert.equal( loadPlan( state, 'final' ), 'same' )
	state.experiment = { outcome: 'executed', executed_body: final }
	state.diagnostic = { verdict: 'eligible' }
	assert.equal( loadPlan( state, 'generated' ), 'load' )
	const generation = state.generation
	assert.equal( loadBody( state, 'generated' ), true )
	assert.equal( state.body, formatJson( generated ), 'The generated body was not the one loaded.' )
	assert.equal( state.body.includes( 'price.current' ), false, 'The final hook clause leaked into the generated body.' )
	assert.deepEqual( [ state.bodySource, state.experiment, state.diagnostic, state.generation > generation ], [ 'generated', null, null, true ] )
	assert.equal( hasUnexecutedEdits( state ), false, 'The loaded generated body counted as an edit.' )
	assert.equal( loadBody( state, 'final' ), true )
	assert.ok( state.body.includes( '"gte": 1.10' ), 'A number was re-encoded.' )
	assert.equal( bodyKind( customized, 'final' ), 'final' )

	const notSent = { capture: { id: 'n', generated, final: null, filtered: final }, payload: '{}', proof: 'p' }
	assert.equal( bodyKind( notSent, 'final' ), 'not_sent' )
	assert.equal( capturedBody( notSent, 'final' ), formatJson( final ) )
	assert.equal( capturedBody( notSent, 'generated' ), formatJson( generated ) )
	const wordpress = { capture: { id: 'w', generated, final: null, filtered: null }, payload: '{}', proof: 'p' }
	assert.equal( bodyKind( wordpress, 'final' ), 'generated', 'A generated-only capture was labelled as a final body.' )
} )

test( 'loading another body over an edited draft needs a decision, and nothing loads without a body', async () => {
	const { loadBody, loadPlan } = await import( '../src/query-debugger-state.mjs' )
	const state = createDebuggerState( { capture: { id: 'page', generated: '{"size":1}', final: '{"size":1,"from":0}' }, payload: '{}', proof: 'p' } )
	state.body = '{"size": 3}'
	assert.equal( loadPlan( state, 'generated' ), 'confirm', 'An edited draft would be replaced silently.' )
	assert.equal( loadPlan( state, 'final' ), 'confirm' )
	assert.equal( state.body, '{"size": 3}', 'Asking replaced the draft.' )
	state.draftFrom = { source: 'page', sequence: 0 }
	state.body = '{"size":1,"from":0}'
	assert.equal( loadPlan( state, 'final' ), 'confirm', 'A kept draft from an earlier capture was treated as the current body.' )

	for ( const receipt of [ null, { capture: { id: 'x', unavailable: 'too_large' } }, { capture: { id: 'y', generated: null, final: null } } ] ) {
		const empty = createDebuggerState( receipt )
		assert.equal( loadPlan( empty, 'generated' ), 'unavailable' )
		assert.equal( loadBody( empty, 'generated' ), false )
	}
} )

test( 'a generated starting point follows the newest capture while unedited and survives Reset', async () => {
	const { loadBody } = await import( '../src/query-debugger-state.mjs' )
	const capture = ( id, size ) => ( { capture: { id, generated: `{"size":${ size }}`, final: `{"size":${ size },"post_filter":{"term":{"x":1}}}` }, payload: '{}', proof: 'p-' + id } )
	const state = createDebuggerState( capture( 'page', 1 ) )
	loadBody( state, 'generated' )
	beginSearch( state, 1 )
	settleSearch( state, 1, { ok: true, replaced: true, receipt: capture( 'r1', 2 ) } )
	assert.deepEqual( [ state.body, state.bodySource, state.draftFrom ], [ '{\n  "size": 2\n}', 'generated', null ] )
	state.body = '{"size": 9}'
	resetPlayground( state )
	assert.equal( state.body, '{\n  "size": 2\n}', 'Reset left the chosen source.' )
} )

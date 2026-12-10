<script setup>
import { computed, h, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import {
	beginAction,
	beginSearch,
	blockedReason,
	bodyKind,
	createDebuggerState,
	currentOrigin,
	displayText,
	editState,
	finishAction,
	formatJson,
	highlightLines,
	isExpired,
	loadBody,
	loadPlan,
	resetPlayground,
	settleSearch,
} from '../query-debugger-state.mjs'
import { createPageLayout } from '../query-debugger-layout.mjs'

const props = defineProps( { config: { type: Object, required: true } } )
const ttl = Number( props.config.limits?.ttl ) || 300
const state = reactive( createDebuggerState( props.config.receipt ?? null, { now: Date.now(), ttl } ) )

const ui = reactive( {
	open: false,
	tab: 'request',
	view: 'final',
	expanded: false,
	minimized: false,
	heightPct: 46,
	resized: false,
	phone: false,
	captureMore: false,
	copied: '',
	// A body chosen in Request (`final` or `generated`) waiting for a decision over an edited draft.
	pendingLoad: null,
	now: Date.now(),
	announcement: '',
	dockHeight: 0,
} )
const check = reactive( { kind: 'id', value: '', against: 'capture' } )

const panel = ref( null )
const launcher = ref( null )
const editor = ref( null )
const replaceButton = ref( null )
const gutter = ref( null )
const tabRefs = { request: ref( null ), playground: ref( null ), check: ref( null ) }

const t = ( key ) => props.config.labels?.[ key ] || key
/** Translated text with `%s`/`%d` (or numbered `%1$s`) placeholders filled and `%%` as `%`. */
const tf = ( key, ...args ) => {
	let next = 0
	return t( key ).replace( /%%|%(?:(\d+)\$)?[sd]/g, ( match, position ) => {
		if ( '%%' === match ) {
			return '%'
		}
		return String( args[ position ? Number( position ) - 1 : next++ ] ?? '' )
	} )
}

// Icons: inline SVG drawn with currentColor; meaning always comes with text.
const ICONS = {
	check: [ [ 'path', { d: 'M5 12.5l4.5 4.5L19 7.5' } ] ],
	x: [ [ 'path', { d: 'M6 6l12 12M18 6L6 18' } ] ],
	warn: [ [ 'path', { d: 'M12 3.5L2.5 20h19z' } ], [ 'path', { d: 'M12 10v4.5M12 17.5v.01' } ] ],
	q: [ [ 'circle', { cx: 12, cy: 12, r: 9 } ], [ 'path', { d: 'M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.3-1 .9-1 1.6v.4M12 17v.01' } ] ],
	info: [ [ 'circle', { cx: 12, cy: 12, r: 9 } ], [ 'path', { d: 'M12 11v5.5M12 7.5v.01' } ] ],
	minus: [ [ 'circle', { cx: 12, cy: 12, r: 9 } ], [ 'path', { d: 'M7.5 12h9' } ] ],
	plus: [ [ 'path', { d: 'M12 6v12M6 12h12' } ] ],
	copy: [ [ 'rect', { x: 8, y: 8, width: 12, height: 12, rx: 2 } ], [ 'path', { d: 'M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3' } ] ],
	play: [ [ 'path', { d: 'M7 4.5v15l12.5-7.5z', fill: 'currentColor', stroke: 'none' } ] ],
	flask: [ [ 'path', { d: 'M9 3h6M10 3v6.5L4.5 19a1.3 1.3 0 0 0 1.1 2h12.8a1.3 1.3 0 0 0 1.1-2L14 9.5V3M7.5 15h9' } ] ],
	expand: [ [ 'path', { d: 'M7 10l5-5 5 5M7 19l5-5 5 5' } ] ],
	shrink: [ [ 'path', { d: 'M7 5l5 5 5-5M7 19l5-5 5 5' } ] ],
	minimize: [ [ 'path', { d: 'M6 17h12' } ] ],
	restore: [ [ 'rect', { x: 5, y: 6, width: 14, height: 12, rx: 1.5 } ] ],
	code: [ [ 'path', { d: 'M8 9l-4 3 4 3M16 9l4 3-4 3M13.5 6l-3 12' } ] ],
	spin: [ [ 'path', { d: 'M12 3a9 9 0 1 1-9 9' } ] ],
	dot: [ [ 'circle', { cx: 12, cy: 12, r: 5, fill: 'currentColor', stroke: 'none' } ] ],
}
const Icon = ( p ) => h(
	'svg',
	{ width: p.size || 14, height: p.size || 14, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': 2.2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true', focusable: 'false', class: 'spin' === p.name ? 'xfacets-debug__spin' : null },
	( ICONS[ p.name ] || [] ).map( ( [ tag, attrs ] ) => h( tag, attrs ) )
)
Icon.props = [ 'name', 'size' ]

const PATHS = {
	gateway: { short: 'Gateway', long: 'Managed search (gateway)', tone: 'pass', icon: 'check' },
	gateway_failed_fallback: { short: 'WordPress fallback', long: 'WordPress fallback after the managed search failed', tone: 'warn', icon: 'warn' },
	not_sent_fallback: { short: 'Not sent · WordPress', long: 'WordPress fallback; the managed search was not sent', tone: 'warn', icon: 'minus' },
	wordpress_configured: { short: 'WordPress', long: 'WordPress (managed search is not enabled for the storefront)', tone: 'neutral', icon: 'info' },
	wordpress_forced: { short: 'WordPress (forced)', long: 'WordPress (forced with force-wp)', tone: 'neutral', icon: 'info' },
	wordpress_query_budget: { short: 'WordPress (query limits)', long: 'WordPress: the query exceeds the managed search limits, so it was not sent', tone: 'neutral', icon: 'info' },
	managed_unobserved: { short: 'Unobserved', long: 'Managed result without an observed gateway transmission', tone: 'unknown', icon: 'q' },
	failed: { short: 'Failed', long: 'Failed: no engine could serve this listing', tone: 'fail', icon: 'x' },
	unavailable: { short: 'Unavailable', long: 'Unavailable', tone: 'unknown', icon: 'q' },
}
const RUN_OUTCOMES = {
	executed: { text: 'Executed once by the managed gateway', tone: 'exp', icon: 'check' },
	rejected: { text: 'Rejected by the gateway', tone: 'fail', icon: 'x' },
	failed: { text: 'Failed before a result was returned', tone: 'warn', icon: 'warn' },
	not_sent: { text: 'Not sent', tone: 'unknown', icon: 'minus' },
}
const VERDICTS = {
	not_found: [ 'No WordPress product has this ID or SKU.', 'unknown', 'q' ],
	ambiguous: [ 'Several products have this SKU. Check one of them by ID.', 'warn', 'warn' ],
	identity_unknown: [ 'The SKU could not be resolved exactly within the lookup limit. Check the product by ID.', 'unknown', 'q' ],
	parent_missing: [ 'This variation has no parent product.', 'warn', 'warn' ],
	index_absent: [ 'The product is not in the index for this slot and language. Synchronise it, and check that it is published and in this language.', 'fail', 'x' ],
	query_excluded: [ 'The product is indexed, but this query excludes it.', 'fail', 'x' ],
	eligible_in_page: [ 'The product matches this query and is on the requested page.', 'pass', 'check' ],
	eligible_other_page: [ 'The product matches this query, but it is on another page because of the sort order and page size.', 'info', 'info' ],
	eligible_beyond_window: [ 'The product matches this query, but it is beyond the searched result window.', 'info', 'info' ],
	eligible: [ 'The product matches this query; its position could not be determined.', 'info', 'info' ],
	wordpress_excluded: [ 'The search returned the product, but WordPress or WooCommerce did not render it.', 'warn', 'warn' ],
	unknown: [ 'The evidence is not sufficient for a conclusion.', 'unknown', 'q' ],
}
const REASONS = {
	budget_exhausted: 'Some probes did not run because the probe or time budget was used up.',
	presence_unknown: 'Whether the product is indexed is unknown, so a non-match is not proof of exclusion.',
	eligibility_unknown: 'Eligibility could not be determined.',
	condition_unknown: 'At least one condition could not be evaluated.',
	exclusion_unattributed: 'The exclusion could not be attributed to a single top-level condition (for example an OR or a custom clause).',
	attribution_inconsistent: 'The condition results disagree with the whole-query result; treat the attribution as unreliable.',
	score_threshold: 'The body uses min_score, which depends on scoring; conditions alone cannot explain it.',
	position_unknown: 'The position could not be determined.',
	variation_child_unknown: 'A nested condition over variations matched the parent; which variation matched is unknown.',
	hook_not_applied: 'WordPress served this listing, so xfacets_search_query_dsl was never applied to this generated body.',
	engine_differs: 'WordPress served the original listing; the probes ask the managed index, which may differ.',
	changed_since_capture: 'The fresh result differs from the captured one: the catalogue or index changed since the capture.',
	body_unavailable: 'No body is available for this capture.',
	language_unknown: 'The catalogue language of this capture is unknown.',
}
const RENDERING = {
	rendered: 'Rendered',
	excluded_by_template: 'Skipped by the product template (for example not visible)',
	not_reached_by_loop: 'Not reached by the product loop',
	unobserved: 'Not observed (the theme does not fire the WooCommerce loop hooks)',
	not_applicable: 'Not applicable',
	not_rendered_experiment: 'Experiments are never rendered',
}
const ERRORS = {
	rest_cookie_invalid_nonce: 'Your login session or the page expired. Reload the page.',
	xfacets_debug_forbidden: 'Your login session or the page expired. Reload the page.',
	network: 'The network request failed. Check your connection and try again.',
	xfacets_gateway_debug_evidence_expired: 'The gateway capability or entitlement this page negotiated has expired. Reload the storefront page and try again.',
	xfacets_gateway_debug_budget: 'The diagnostic time budget was used up before the gateway answered.',
	xfacets_debug_budget: 'The answer arrived after the time budget, so it is not used as a result.',
	xfacets_gateway_transport_failed: 'The managed gateway could not be reached.',
	xfacets_gateway_invalid_request: 'The managed gateway refused this body. Check the keys and values against the managed search contract.',
	xfacets_gateway_disabled: 'Managed search is not available for this site.',
	xfacets_gateway_missing_assignment: 'Managed search is not available for this site.',
	xfacets_gateway_query_dsl_unavailable: 'Managed search is not available for this site.',
	xfacets_gateway_invalid_search_request: 'The plugin refused this body before sending it: it is outside the managed search contract.',
	xfacets_query_dsl_budget_exceeded: 'The query exceeds the managed search limits (nodes, bytes, aggregations or depth), so it was not sent.',
	xfacets_gateway_invalid_response: 'The gateway returned a response that does not match the contract.',
}
const PRESENCE = {
	present: 'Yes',
	absent: 'No',
	unknown: 'unknown',
	not_checked: 'Not checked',
}
const ELIGIBILITY = {
	eligible: 'Matches the query',
	excluded: 'Excluded by the query',
	unknown: 'unknown',
	not_checked: 'Not checked',
}
const BASE_RULES = {
	__catalog_status: 'Base rule: published products',
	__catalog_visibility: 'Base rule: catalogue visibility and stock',
}

// --- Derived state ---------------------------------------------------------------------------

const capture = computed( () => state.current?.capture ?? null )
const usableCapture = computed( () => capture.value && ! capture.value.unavailable ? capture.value : null )
const execution = computed( () => capture.value?.execution ?? null )
const path = computed( () => PATHS[ execution.value?.path ] ?? PATHS.unavailable )
const expired = computed( () => isExpired( state, ui.now ) )
const blocked = computed( () => blockedReason( state, ui.now ) )
const stateOfEditor = computed( () => editState( state ) )
const experimentReceipt = computed( () => 'executed' === state.experiment?.outcome && state.experiment?.receipt?.proof ? state.experiment.receipt : null )
const failureCapture = computed( () => state.failure?.capture ?? null )
const selectionRows = computed( () => Object.entries( usableCapture.value?.selection?.facets ?? {} ) )

const originName = ( origin ) => ( 'page' === origin?.source ? t( 'Initial page' ) : tf( 'Refinement #%d', origin?.sequence ?? 0 ) )
const captureName = computed( () => ( capture.value ? originName( currentOrigin( state ) ) : t( 'No capture' ) ) )
const slotLabel = computed( () => {
	const c = usableCapture.value
	if ( ! c ) {
		return '—'
	}
	const label = 'string' === typeof c.slot_label && '' !== c.slot_label ? c.slot_label : ( null == c.slot ? t( 'No managed slot' ) : tf( 'Slot %d', c.slot ) )
	return `${ label } · ${ c.language || '—' }`
} )
const shortId = ( id ) => ( id && id.length > 14 ? `${ id.slice( 0, 8 ) }…${ id.slice( -4 ) }` : id || '' )
const ms = ( value ) => ( null == value ? '—' : `${ value } ms` )

const hasFinal = computed( () => !! ( usableCapture.value?.final ?? usableCapture.value?.filtered ) )
const viewText = computed( () => {
	const c = usableCapture.value
	if ( ! c ) {
		return ''
	}
	return 'final' === ui.view && hasFinal.value ? ( c.final ?? c.filtered ) : ( c.generated ?? '' )
} )
const viewer = computed( () => {
	const shown = displayText( formatJson( viewText.value ) )
	return { lines: highlightLines( shown.text ), shortened: shown.shortened, count: shown.text.split( '\n' ).length, kib: ( new Blob( [ viewText.value ] ).size / 1024 ).toFixed( 1 ) }
} )
const bodyNote = computed( () => {
	const c = usableCapture.value
	if ( ! c ) {
		return null
	}
	if ( 'final' === ui.view && hasFinal.value ) {
		if ( ! c.final ) {
			return { icon: 'warn', text: t( 'Prepared after xfacets_search_query_dsl, but not sent: the managed search stopped before transmission.' ) }
		}
		if ( 0 === execution.value?.http_status ) {
			return { icon: 'warn', text: t( 'The connection to the gateway failed; the gateway may not have received this body.' ) }
		}
		if ( 'gateway' !== execution.value?.path ) {
			return { icon: 'warn', text: t( 'Sent, but the gateway did not return a usable result.' ) }
		}
		return c.customized
			? { icon: 'info', text: t( 'Exact body sent to the gateway after xfacets_search_query_dsl. It differs from the generated body.' ) }
			: { icon: 'check', text: t( 'Exact body sent to the gateway. xfacets_search_query_dsl did not change it.' ) }
	}
	if ( ! hasFinal.value ) {
		return { icon: 'minus', text: t( 'Nothing was sent to the gateway for this listing, so there is no final body. The generated body was never executed.' ) }
	}
	return { icon: 'info', text: c.customized ? t( 'Built by the plugin before xfacets_search_query_dsl ran. The hook changed it before sending.' ) : t( 'Built by the plugin before xfacets_search_query_dsl ran. Identical to the final body.' ) }
} )

const gutterText = computed( () => {
	const lines = ( state.body.match( /\n/g ) || [] ).length + 1
	return Array.from( { length: lines }, ( _, i ) => i + 1 ).join( '\n' ) + '\n '
} )
const editLabel = computed( () => ( {
	none: '',
	captured: t( 'Captured text, values not re-encoded' ),
	ran: 'executed' === state.experiment?.outcome ? t( 'Same as the last run' ) : t( 'Same as the last attempt, which was not executed' ),
	edited: t( 'Edited, not run yet' ),
} )[ stateOfEditor.value ] )

/** Which captured body the Playground text started from. */
const sourceLabel = computed( () => ( {
	final: t( 'Final body · sent' ),
	not_sent: t( 'Final body · not sent' ),
	generated: t( 'Generated · before hook' ),
} )[ bodyKind( state.current, state.bodySource ) ] ?? '' )

/** Run waits while the replace question is open, so only the body on screen can be sent. */
const runBlocked = computed( () => null !== blocked.value || !! ui.pendingLoad )

/** Reset has nothing to discard, or an action is running. Used by the button state and its click guard. */
const resetBlocked = computed( () => ! usableCapture.value || !! state.busy || ( 'captured' === stateOfEditor.value && ! state.experiment && ! state.draftFrom ) )

const blockedText = computed( () => ( {
	busy: t( 'Wait for the current action to finish' ),
	pending: t( 'Wait for the storefront search to finish' ),
	missing: t( 'Run and Check product need a capture of the listing on screen' ),
	invalid: t( 'This capture can no longer be used. Reload the page.' ),
	expired: t( 'This capture is older than five minutes. Reload the page or repeat the refinement.' ),
} )[ blocked.value ] ?? '' )

const experimentRows = computed( () => {
	const result = state.experiment?.result
	const hits = Array.isArray( result?.hits?.hits ) ? result.hits.hits : []
	const columns = [ ...new Set( hits.flatMap( ( hit ) => Object.keys( hit?._source ?? {} ) ) ) ]
	return {
		columns,
		hasScore: hits.some( ( hit ) => null != hit?._score ),
		hasSort: hits.some( ( hit ) => Array.isArray( hit?.sort ) ),
		hits,
		total: result?.hits?.total ?? null,
	}
} )
const experimentAggs = computed( () => Object.entries( state.experiment?.result?.aggregations ?? {} ) )
const experimentJson = computed( () => {
	const result = state.experiment?.result
	return null == result ? null : displayText( JSON.stringify( result, null, 2 ) )
} )
const experimentBody = computed( () => highlightLines( displayText( formatJson( state.experiment?.executed_body ) ).text ) )

const diagnostic = computed( () => state.diagnostic )
const verdict = computed( () => {
	const d = diagnostic.value
	if ( ! d ) {
		return null
	}
	let [ text, tone, icon ] = VERDICTS[ d.verdict ] ?? VERDICTS.unknown
	if ( 'pass' === tone && ! d.complete ) {
		// Green only for complete evidence.
		tone = 'info'
		icon = 'info'
	}
	return { text: t( text ), tone, icon, fresh: ( d.partial_reasons ?? [] ).includes( 'engine_differs' ) }
} )
/** Distinct errors of probes that failed, so a partial result says what stopped it. */
const probeErrors = computed( () => {
	const seen = new Map()
	for ( const probe of diagnostic.value?.probes ?? [] ) {
		if ( 'failed' === probe?.outcome && probe.error?.code && ! seen.has( probe.error.code ) ) {
			seen.set( probe.error.code, probe.error )
		}
	}
	return [ ...seen.values() ]
} )
const conditionGroups = computed( () => {
	const all = diagnostic.value?.fresh?.conditions ?? []
	return {
		failing: all.filter( ( c ) => false === c.passes ),
		unknown: all.filter( ( c ) => null === c.passes || undefined === c.passes ),
		passing: all.filter( ( c ) => true === c.passes ),
	}
} )

// --- Panel: open, close, size, layout --------------------------------------------------------

const layout = createPageLayout( window )
let phoneQuery = null
let resizeObserver = null
let clock = null
let scrollFrame = 0

function setHeight() {
	if ( ! panel.value ) {
		return
	}
	const vh = window.innerHeight
	const pct = ui.expanded ? 92 : ui.heightPct
	// The default height keeps the Playground usable on short screens.
	const floor = ui.resized || ui.expanded ? 220 : Math.min( 420, vh - 120 )
	const px = Math.max( floor, Math.min( vh - 48, Math.round( vh * pct / 100 ) ) )
	panel.value.style.setProperty( '--xfacets-debug-h', `${ px }px` )
}

function applyLayout() {
	if ( ! panel.value ) {
		return
	}
	const mode = ! ui.open ? 'closed' : ( ui.phone ? 'modal' : 'docked' )
	ui.dockHeight = 'docked' === mode ? panel.value.offsetHeight : 0
	layout.apply( ui.dockHeight, mode )
}

function onScroll() {
	if ( scrollFrame || ! ui.open || ui.phone ) {
		return
	}
	scrollFrame = window.requestAnimationFrame( () => {
		scrollFrame = 0
		applyLayout()
	} )
}

function onWindowResize() {
	if ( ui.open ) {
		setHeight()
		applyLayout()
	}
}

async function openPanel( focusTarget = null ) {
	ui.open = true
	ui.now = Date.now()
	await nextTick()
	setHeight()
	applyLayout()
	await nextTick()
	;( focusTarget || tabRefs[ ui.tab ].value )?.focus()
}

async function closePanel() {
	ui.open = false
	layout.restore()
	await nextTick()
	launcher.value?.focus()
}

function toggleExpand() {
	ui.expanded = ! ui.expanded
	ui.minimized = false
	nextTick( () => {
		setHeight()
		applyLayout()
	} )
}

function toggleMinimize() {
	ui.minimized = ! ui.minimized
	nextTick( applyLayout )
}

function onResizeKey( event ) {
	const step = event.shiftKey ? 10 : 5
	const deltas = { ArrowUp: step, ArrowDown: -step, PageUp: 15, PageDown: -15 }
	if ( event.key in deltas ) {
		ui.heightPct = Math.max( 20, Math.min( 90, ( ui.expanded ? 92 : ui.heightPct ) + deltas[ event.key ] ) )
	} else if ( 'Home' === event.key ) {
		ui.heightPct = 20
	} else if ( 'End' === event.key ) {
		ui.heightPct = 90
	} else {
		return
	}
	event.preventDefault()
	ui.expanded = false
	ui.resized = true
	setHeight()
	nextTick( applyLayout )
}

let dragging = false
function onResizeStart( event ) {
	dragging = true
	event.currentTarget.setPointerCapture?.( event.pointerId )
}
function onResizeMove( event ) {
	if ( ! dragging ) {
		return
	}
	ui.expanded = false
	ui.resized = true
	ui.heightPct = Math.max( 20, Math.min( 90, ( window.innerHeight - event.clientY ) / window.innerHeight * 100 ) )
	setHeight()
}
function onResizeEnd() {
	dragging = false
	applyLayout()
}

// --- Tabs and roving focus ---------------------------------------------------------------------

const TABS = [ 'request', 'playground', 'check' ]
function selectTab( tab, focus = true ) {
	ui.tab = tab
	if ( ui.minimized && ! ui.phone ) {
		ui.minimized = false
		nextTick( applyLayout )
	}
	if ( focus ) {
		nextTick( () => tabRefs[ tab ].value?.focus() )
	}
	if ( 'playground' === tab ) {
		nextTick( syncGutter )
	}
}
function roving( event, items, current, pick ) {
	const enabled = items.filter( ( item ) => ! item.disabled )
	const index = enabled.findIndex( ( item ) => item.value === current )
	let next = null
	if ( 'ArrowRight' === event.key || 'ArrowDown' === event.key ) {
		next = ( index + 1 ) % enabled.length
	} else if ( 'ArrowLeft' === event.key || 'ArrowUp' === event.key ) {
		next = ( index - 1 + enabled.length ) % enabled.length
	} else if ( 'Home' === event.key ) {
		next = 0
	} else if ( 'End' === event.key ) {
		next = enabled.length - 1
	}
	if ( null !== next ) {
		event.preventDefault()
		pick( enabled[ next ].value )
	}
}
function onTabKey( event ) {
	roving( event, TABS.map( ( value ) => ( { value } ) ), ui.tab, ( tab ) => selectTab( tab ) )
}
const viewRefs = { final: ref( null ), generated: ref( null ) }
function pickView( view ) {
	if ( 'final' === view && ! hasFinal.value ) {
		return
	}
	ui.view = view
	nextTick( () => viewRefs[ view ].value?.focus() )
}
function onViewKey( event ) {
	roving( event, [ { value: 'final', disabled: ! hasFinal.value }, { value: 'generated' } ], ui.view, pickView )
}
const kindRefs = { id: ref( null ), sku: ref( null ) }
function pickKind( kind ) {
	check.kind = kind
	nextTick( () => kindRefs[ kind ].value?.focus() )
}
function onKindKey( event ) {
	roving( event, [ { value: 'id' }, { value: 'sku' } ], check.kind, pickKind )
}

function onPanelKey( event ) {
	if ( 'Escape' === event.key ) {
		event.preventDefault()
		closePanel()
		return
	}
	if ( 'Tab' === event.key && ui.phone && panel.value ) {
		// Full-screen dialog on a phone: keep focus inside, wrapping at the real first and last stops.
		const stops = tabStops( panel.value )
		if ( ! stops.length ) {
			event.preventDefault()
			return
		}
		const active = document.activeElement
		const index = stops.indexOf( active )
		const first = stops[ 0 ]
		const last = stops[ stops.length - 1 ]
		if ( event.shiftKey && ( active === first || ( -1 === index && ! follows( active, first ) ) ) ) {
			event.preventDefault()
			last.focus()
		} else if ( ! event.shiftKey && ( active === last || ( -1 === index && ! follows( last, active ) ) ) ) {
			event.preventDefault()
			first.focus()
		}
	}
}

/**
 * Elements the Tab key stops at inside a container, in order: focusable, rendered, enabled, not
 * `tabindex="-1"` (inactive tabs and segments), and only the checked radio of a group.
 */
function tabStops( container ) {
	const candidates = container.querySelectorAll( 'a[href], button, input, select, textarea, summary, [tabindex]' )
	return [ ...candidates ].filter( ( el ) => {
		if ( el.tabIndex < 0 || el.disabled || ! el.getClientRects().length || 'hidden' === getComputedStyle( el ).visibility ) {
			return false
		}
		const details = el.parentElement?.closest( 'details' )
		if ( details && ! details.open && el !== details.querySelector( ':scope > summary' ) ) {
			return false
		}
		if ( 'radio' === el.type && el.name ) {
			const group = [ ...container.querySelectorAll( 'input[type="radio"]' ) ].filter( ( radio ) => radio.name === el.name && ! radio.disabled )
			const checked = group.find( ( radio ) => radio.checked )
			return el === ( checked || group[ 0 ] )
		}
		return true
	} )
}

/** Whether `node` comes after `reference` in document order. */
function follows( node, reference ) {
	return !! node && !! reference && !! ( reference.compareDocumentPosition( node ) & Node.DOCUMENT_POSITION_FOLLOWING )
}

/** In the phone dialog, focus that reaches the page behind is brought back into the dialog. */
function onDocumentFocus( event ) {
	if ( ui.open && ui.phone && panel.value && ! panel.value.contains( event.target ) ) {
		tabRefs[ ui.tab ].value?.focus()
	}
}

// --- Copy and announcements ------------------------------------------------------------------

function announce( text ) {
	ui.announcement = ''
	window.setTimeout( () => {
		ui.announcement = text
	}, 30 )
}

async function copy( text, key ) {
	let ok = true
	try {
		await navigator.clipboard.writeText( text ?? '' )
	} catch {
		ok = false
	}
	ui.copied = ok ? key : `${ key }-failed`
	announce( ok ? t( 'Copied to the clipboard.' ) : t( 'Copy failed. Select the text and copy it manually.' ) )
	window.setTimeout( () => {
		if ( ui.copied.startsWith( key ) ) {
			ui.copied = ''
		}
	}, 1600 )
}

// --- Playground and Check product ---------------------------------------------------------------

function syncGutter() {
	if ( gutter.value && editor.value ) {
		gutter.value.scrollTop = editor.value.scrollTop
	}
}

async function send( token, payload ) {
	let response
	try {
		const reply = await fetch( props.config.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': props.config.nonce },
			body: JSON.stringify( payload ),
		} )
		const data = await reply.json().catch( () => ( {} ) )
		response = { ok: reply.ok, data: reply.ok ? data : { code: data.code ?? `http_${ reply.status }`, message: data.message ?? '', status: reply.status } }
	} catch {
		response = { ok: false, data: { code: 'network', message: '' } }
	}
	if ( finishAction( state, token, response ) ) {
		announce( 'run' === token.kind ? t( 'Experiment finished.' ) : t( 'Product check finished.' ) )
	}
}

function sealed( receipt ) {
	return { payload: receipt.payload, proof: receipt.proof }
}

function run() {
	ui.now = Date.now()
	if ( runBlocked.value ) {
		return
	}
	try {
		// Syntax check only: the text itself is what is sent.
		JSON.parse( state.body )
	} catch {
		state.error = { code: 'invalid_json', message: t( 'The body is not valid JSON.' ), kind: 'run' }
		return
	}
	const token = beginAction( state, 'run', ui.now )
	if ( token ) {
		send( token, { action: 'run', receipt: sealed( state.current ), body: state.body } )
	}
}

function onEditorKey( event ) {
	if ( 'Enter' === event.key && ( event.ctrlKey || event.metaKey ) ) {
		event.preventDefault()
		run()
	}
}

function reset() {
	if ( resetBlocked.value ) {
		return
	}
	ui.pendingLoad = null
	resetPlayground( state )
	check.against = 'capture'
	nextTick( () => {
		if ( editor.value ) {
			editor.value.scrollTop = 0
		}
		syncGutter()
	} )
}

function loadCurrent() {
	if ( state.busy ) {
		return
	}
	ui.pendingLoad = null
	resetPlayground( state )
	check.against = 'capture'
	nextTick( () => {
		syncGutter()
		editor.value?.focus()
	} )
}

/** The body chosen in the Request viewer: `final` (sent or prepared) or `generated`. */
const chosenSource = () => ( 'final' === ui.view && hasFinal.value ? 'final' : 'generated' )

/**
 * Open the body chosen in the Request viewer in the Playground. An edited draft is never replaced
 * silently: the Playground asks first.
 */
function editInPlayground() {
	if ( ! usableCapture.value ) {
		return
	}
	const source = chosenSource()
	const plan = loadPlan( state, source )
	if ( 'unavailable' === plan ) {
		return
	}
	ui.pendingLoad = null
	if ( 'same' === plan ) {
		state.bodySource = source
	} else if ( 'confirm' === plan ) {
		ui.pendingLoad = source
	} else if ( ! state.busy ) {
		loadBody( state, source )
		check.against = 'capture'
	} else {
		return
	}
	selectTab( 'playground', false )
	nextTick( () => {
		if ( ui.pendingLoad ) {
			replaceButton.value?.focus()
			return
		}
		syncGutter()
		editor.value?.focus()
	} )
}

/** Answer the replace question: load the chosen body over the draft, or keep the draft. */
function answerPendingLoad( replace ) {
	if ( replace && ( state.busy || ! ui.pendingLoad ) ) {
		return
	}
	if ( replace ) {
		loadBody( state, ui.pendingLoad )
		check.against = 'capture'
	}
	ui.pendingLoad = null
	nextTick( () => {
		syncGutter()
		editor.value?.focus()
	} )
}

function runCheck() {
	ui.now = Date.now()
	const value = check.value.trim()
	if ( null !== blocked.value || '' === value ) {
		return
	}
	const receipt = 'experiment' === check.against ? experimentReceipt.value : state.current
	if ( ! receipt?.proof ) {
		return
	}
	const token = beginAction( state, 'check', ui.now )
	if ( token ) {
		send( token, { action: 'check', receipt: sealed( receipt ), kind: check.kind, value } )
	}
}

function checkCandidate( id ) {
	check.kind = 'id'
	check.value = String( id )
	runCheck()
}

function conditionLabel( condition ) {
	if ( 'base_rule' === condition.role && BASE_RULES[ condition.label ] ) {
		return t( BASE_RULES[ condition.label ] )
	}
	if ( 'search_input' === condition.role && 'keyword' === condition.label ) {
		return t( 'Keyword' )
	}
	return 'custom' === condition.role ? t( 'Custom clause' ) : condition.label
}

function errorText( error ) {
	if ( ! error ) {
		return ''
	}
	return ERRORS[ error.code ] ? t( ERRORS[ error.code ] ) : ( error.message || t( 'The evidence is not sufficient for a conclusion.' ) )
}

const cell = ( value ) => ( 'string' === typeof value ? value : JSON.stringify( value ) )
const bucketsOf = ( agg ) => {
	if ( Array.isArray( agg?.buckets ) ) {
		return agg.buckets
	}
	// Bucket aggregations are often wrapped once, for example in a filter aggregation.
	const nested = Object.values( agg ?? {} ).find( ( child ) => Array.isArray( child?.buckets ) )
	return nested ? nested.buckets : null
}

// --- Bridge to the search store and lifecycle -------------------------------------------------

watch( () => state.current, ( receipt, before ) => {
	if ( receipt !== before ) {
		// The chosen body belonged to the previous capture.
		ui.pendingLoad = null
	}
	if ( receipt !== before && receipt?.capture ) {
		ui.view = receipt.capture.final ?? receipt.capture.filtered ? 'final' : 'generated'
		if ( state.sequence ) {
			announce( tf( 'New capture: %s.', originName( currentOrigin( state ) ) ) )
		}
	}
} )
watch( () => experimentReceipt.value, ( receipt ) => {
	if ( ! receipt && 'experiment' === check.against ) {
		check.against = 'capture'
	}
} )
watch( () => [ ui.minimized, ui.expanded, ui.tab, state.notice, state.pending, state.invalid ], () => {
	if ( ui.open ) {
		nextTick( applyLayout )
	}
} )

onMounted( () => {
	props.config.searchStarted = ( sequence ) => beginSearch( state, sequence )
	props.config.searchSettled = ( sequence, outcome ) => settleSearch( state, sequence, outcome, Date.now() )

	phoneQuery = window.matchMedia( '(max-width: 640px)' )
	ui.phone = phoneQuery.matches
	phoneQuery.addEventListener( 'change', onPhoneChange )
	window.addEventListener( 'resize', onWindowResize )
	window.addEventListener( 'scroll', onScroll, { passive: true } )
	document.addEventListener( 'focusin', onDocumentFocus )
	resizeObserver = new ResizeObserver( () => {
		if ( ui.open ) {
			applyLayout()
		}
	} )
	if ( panel.value ) {
		resizeObserver.observe( panel.value )
	}
	clock = window.setInterval( () => {
		ui.now = Date.now()
	}, 1000 )

	document.querySelector( '#wp-admin-bar-xfacets-query-debugger > a' )?.addEventListener( 'click', onToolbarClick )
	if ( '#xfacets-query-debugger' === window.location.hash ) {
		// Opened from the toolbar link. The fragment is dropped first so the browser neither scrolls
		// to the mount point nor moves focus to it, and a copied URL does not reopen the panel.
		window.history.replaceState( window.history.state, '', window.location.pathname + window.location.search )
		if ( ! ui.phone ) {
			openPanel()
		}
	}
} )

function onToolbarClick( event ) {
	event.preventDefault()
	if ( ui.open ) {
		tabRefs[ ui.tab ].value?.focus()
	} else {
		openPanel()
	}
}

function onPhoneChange( event ) {
	ui.phone = event.matches
	if ( ui.open ) {
		nextTick( () => {
			setHeight()
			applyLayout()
			// Becoming a modal dialog: focus left in the storefront moves into it.
			if ( ui.phone && panel.value && ! panel.value.contains( document.activeElement ) ) {
				tabRefs[ ui.tab ].value?.focus()
			}
		} )
	}
}

onBeforeUnmount( () => {
	layout.restore()
	phoneQuery?.removeEventListener( 'change', onPhoneChange )
	window.removeEventListener( 'resize', onWindowResize )
	window.removeEventListener( 'scroll', onScroll )
	document.removeEventListener( 'focusin', onDocumentFocus )
	resizeObserver?.disconnect()
	window.clearInterval( clock )
	if ( scrollFrame ) {
		window.cancelAnimationFrame( scrollFrame )
	}
	document.querySelector( '#wp-admin-bar-xfacets-query-debugger > a' )?.removeEventListener( 'click', onToolbarClick )
} )
</script>

<template>
	<button v-show="! ui.open" ref="launcher" type="button" class="xfacets-debug-launcher" aria-controls="xfacets-debug-panel" :aria-expanded="String( ui.open )" @click="openPanel()">
		<Icon name="code" :size="18" />
		{{ t( 'Query Debugger' ) }}
		<span v-if="null !== state.pending" class="xfacets-debug-launcher__state"><Icon name="spin" /> {{ t( 'Searching' ) }}</span>
		<span v-else-if="usableCapture" class="xfacets-debug-launcher__state"><Icon :name="path.icon" /> {{ t( path.short ) }}</span>
	</button>

	<section
		v-show="ui.open"
		id="xfacets-debug-panel"
		ref="panel"
		class="xfacets-debug"
		:class="{ 'xfacets-debug--minimized': ui.minimized && ! ui.phone, 'xfacets-debug--modal': ui.phone }"
		:role="ui.phone ? 'dialog' : 'region'"
		:aria-modal="ui.phone ? 'true' : null"
		aria-labelledby="xfacets-debug-title"
		@keydown="onPanelKey"
	>
		<div
			v-if="! ui.phone"
			class="xfacets-debug__resize"
			role="separator"
			tabindex="0"
			aria-orientation="horizontal"
			:aria-label="t( 'Resize Query Debugger' )"
			aria-controls="xfacets-debug-panel"
			aria-valuemin="20"
			aria-valuemax="90"
			:aria-valuenow="Math.round( ui.expanded ? 92 : ui.heightPct )"
			:aria-valuetext="tf( '%d%% of the window height', Math.round( ui.expanded ? 92 : ui.heightPct ) )"
			@keydown="onResizeKey"
			@pointerdown="onResizeStart"
			@pointermove="onResizeMove"
			@pointerup="onResizeEnd"
			@pointercancel="onResizeEnd"
		/>

		<div class="xfacets-debug__bar">
			<h2 id="xfacets-debug-title" class="xfacets-debug__title">{{ t( 'Query Debugger' ) }}</h2>
			<div class="xfacets-debug__tabs" role="tablist" :aria-label="t( 'Query Debugger views' )" @keydown="onTabKey">
				<button
					v-for="tab in TABS"
					:id="`xfacets-debug-tab-${ tab }`"
					:key="tab"
					:ref="( el ) => { tabRefs[ tab ].value = el }"
					type="button"
					role="tab"
					class="xfacets-debug__tab"
					:aria-selected="String( ui.tab === tab )"
					:aria-controls="`xfacets-debug-panel-${ tab }`"
					:tabindex="ui.tab === tab ? 0 : -1"
					@click="selectTab( tab )"
				>
					{{ { request: t( 'Request' ), playground: t( 'Playground' ), check: t( 'Check product' ) }[ tab ] }}
					<span v-if="'playground' === tab && 'edited' === stateOfEditor" class="xfacets-debug__tab-flag"><Icon name="dot" :size="10" /><span class="xfacets-debug-sr">{{ t( 'edited, not run' ) }}</span></span>
				</button>
			</div>
			<div class="xfacets-debug__tools">
				<button v-if="! ui.phone" type="button" class="xfacets-debug__tool" :aria-pressed="String( ui.expanded )" :aria-label="ui.expanded ? t( 'Restore panel height' ) : t( 'Expand panel' )" :title="ui.expanded ? t( 'Restore panel height' ) : t( 'Expand panel' )" @click="toggleExpand"><Icon :name="ui.expanded ? 'shrink' : 'expand'" :size="16" /></button>
				<button v-if="! ui.phone" type="button" class="xfacets-debug__tool" :aria-expanded="String( ! ui.minimized )" aria-controls="xfacets-debug-body" :aria-label="ui.minimized ? t( 'Restore panel' ) : t( 'Minimize panel' )" :title="ui.minimized ? t( 'Restore panel' ) : t( 'Minimize panel' )" @click="toggleMinimize"><Icon :name="ui.minimized ? 'restore' : 'minimize'" :size="16" /></button>
				<button type="button" class="xfacets-debug__tool" :aria-label="t( 'Close Query Debugger' )" :title="t( 'Close (Esc)' )" @click="closePanel"><Icon name="x" :size="16" /></button>
			</div>
		</div>

		<div class="xfacets-debug__capture" :class="{ 'xfacets-debug__capture--more': ui.captureMore }">
			<span class="xfacets-debug__capture-id">
				{{ captureName }}
				<span v-if="null !== state.pending" class="xfacets-debug__status xfacets-debug__status--unknown"><Icon name="spin" />{{ tf( 'Searching · #%d', state.pending ) }}</span>
			</span>
			<template v-if="usableCapture">
				<span class="xfacets-debug__status" :class="`xfacets-debug__status--${ path.tone }`" :title="t( path.long )"><Icon :name="path.icon" />{{ t( path.short ) }}</span>
				<span v-if="usableCapture.customized" class="xfacets-debug__status xfacets-debug__status--neutral" :title="t( 'The final body differs from the generated body: xfacets_search_query_dsl changed it.' )"><Icon name="info" />{{ t( 'Customized by hook' ) }}</span>
				<span v-if="expired" class="xfacets-debug__status xfacets-debug__status--warn"><Icon name="warn" />{{ t( 'Receipt expired' ) }}</span>
				<span class="xfacets-debug__sep" aria-hidden="true" />
				<span class="xfacets-debug__meta is-secondary"><strong>{{ slotLabel }}</strong></span>
				<span v-if="execution?.request_id" class="xfacets-debug__meta xfacets-debug__meta--req is-secondary">
					{{ t( 'Request' ) }} <code :title="execution.request_id">{{ shortId( execution.request_id ) }}</code>
					<button type="button" class="xfacets-debug__iconbtn" :aria-label="tf( 'Copy request ID %s', execution.request_id )" :title="t( 'Copy request ID' )" @click="copy( execution.request_id, 'request' )"><Icon :name="'request' === ui.copied ? 'check' : 'copy'" /></button>
				</span>
				<span v-else class="xfacets-debug__meta is-secondary">{{ t( 'Not sent to the gateway' ) }}</span>
				<span class="xfacets-debug__meta is-secondary"><strong>{{ ms( usableCapture.duration_ms ) }}</strong> {{ t( 'total' ) }}</span>
				<span class="xfacets-debug__meta is-secondary"><strong>{{ 'gte' === usableCapture.result?.relation ? '≥ ' : '' }}{{ usableCapture.result?.count ?? '—' }}</strong> {{ t( 'products' ) }}</span>
			</template>
			<span class="xfacets-debug__safety"><span class="xfacets-debug__safety-text">{{ t( 'Changes and saves nothing' ) }} · </span><a :href="config.disable_url">{{ t( 'Turn off' ) }}</a></span>
			<button v-if="ui.phone" type="button" class="xfacets-debug__button xfacets-debug__button--link xfacets-debug__button--small" :aria-expanded="String( ui.captureMore )" @click="ui.captureMore = ! ui.captureMore">{{ ui.captureMore ? t( 'Fewer details' ) : t( 'Details' ) }}</button>
		</div>

		<div class="xfacets-debug__notices" role="status" aria-live="polite">
			<p v-if="null !== state.pending" class="xfacets-debug__notice xfacets-debug__notice--info"><Icon name="spin" /><span class="xfacets-debug__notice-text">{{ t( 'Searching… the capture will update when the newest results are displayed.' ) }}</span></p>
			<p v-else-if="'failed' === state.notice" class="xfacets-debug__notice xfacets-debug__notice--warn"><Icon name="warn" /><span class="xfacets-debug__notice-text">{{ t( 'The newest refinement failed. The products on screen, and this capture, still belong to the previous selection.' ) }}<template v-if="failureCapture"> {{ t( ( PATHS[ failureCapture.execution?.path ] ?? PATHS.unavailable ).long ) }}<template v-if="failureCapture.execution?.error">: {{ errorText( failureCapture.execution.error ) }} <code>{{ failureCapture.execution.error.code }}</code></template></template></span></p>
			<p v-else-if="'refused' === state.notice" class="xfacets-debug__notice xfacets-debug__notice--warn"><Icon name="warn" /><span class="xfacets-debug__notice-text">{{ t( 'The newest refinement was refused before any search ran (rate limit or temporary protection).' ) }}</span></p>
			<p v-if="'too_large' === state.notice" class="xfacets-debug__notice xfacets-debug__notice--warn"><Icon name="warn" /><span class="xfacets-debug__notice-text">{{ t( 'This capture is too large to carry to the browser without shortening it, so it is not shown.' ) }}</span></p>
			<p v-else-if="'missing' === state.notice || ! capture" class="xfacets-debug__notice xfacets-debug__notice--warn"><Icon name="warn" /><span class="xfacets-debug__notice-text">{{ t( 'No capture is available for the products on screen. Reload the page with the Query Debugger enabled.' ) }}</span></p>
			<p v-if="expired || state.invalid" class="xfacets-debug__notice xfacets-debug__notice--warn"><Icon name="warn" /><span class="xfacets-debug__notice-text">{{ expired ? t( 'This capture is older than five minutes. Run and Check product are disabled until the listing is captured again.' ) : t( 'This capture can no longer be used. Reload the page.' ) }}</span><a class="xfacets-debug__button xfacets-debug__button--secondary xfacets-debug__button--small" href="">{{ t( 'Reload page' ) }}</a></p>
			<p v-if="state.discarded" class="xfacets-debug__notice xfacets-debug__notice--info"><Icon name="info" /><span class="xfacets-debug__notice-text">{{ t( 'This result belongs to an older selection and was discarded.' ) }}</span></p>
		</div>

		<div id="xfacets-debug-body" class="xfacets-debug__body">
			<!-- Request -->
			<div v-show="'request' === ui.tab" id="xfacets-debug-panel-request" class="xfacets-debug__panel xfacets-debug__panel--request" role="tabpanel" aria-labelledby="xfacets-debug-tab-request">
				<div class="xfacets-debug__col xfacets-debug__col--side">
					<h3 class="xfacets-debug__h">{{ t( 'Selection' ) }}</h3>
					<template v-if="usableCapture">
						<ul class="xfacets-debug__selection">
							<li v-for="[ slug, row ] in selectionRows" :key="slug">
								<span class="xfacets-debug__facet-name">{{ row.title || slug }}</span>
								<span class="xfacets-debug__values">
									<span v-for="value in row.include" :key="`i-${ value }`" class="xfacets-debug__value"><Icon name="plus" /><span class="xfacets-debug-sr">{{ t( 'Includes' ) }} </span>{{ value }}</span>
									<span v-for="value in row.exclude" :key="`e-${ value }`" class="xfacets-debug__value xfacets-debug__value--exclude"><Icon name="minus" /><span class="xfacets-debug-sr">{{ t( 'Excludes' ) }} </span><span>{{ value }}</span></span>
								</span>
							</li>
							<li v-if="usableCapture.selection?.keyword"><span class="xfacets-debug__facet-name">{{ t( 'Keyword' ) }}</span><code>{{ usableCapture.selection.keyword }}</code></li>
							<li v-if="! selectionRows.length && ! usableCapture.selection?.keyword" class="xfacets-debug__muted">{{ t( 'No facet is selected.' ) }}</li>
						</ul>
						<p class="xfacets-debug__muted xfacets-debug__p">{{ t( 'Sort' ) }}: {{ usableCapture.selection?.sort || '—' }} · {{ t( 'Page' ) }} {{ usableCapture.selection?.page }} · {{ usableCapture.selection?.limit }} {{ t( 'per page' ) }}</p>
						<h3 class="xfacets-debug__h">{{ t( 'Execution' ) }}</h3>
						<dl class="xfacets-debug__dl">
							<div><dt>{{ t( 'Served by' ) }}</dt><dd><span class="xfacets-debug__status" :class="`xfacets-debug__status--${ path.tone }`"><Icon :name="path.icon" />{{ t( path.long ) }}</span></dd></div>
							<div><dt>{{ t( 'Request ID' ) }}</dt><dd><code v-if="execution?.request_id">{{ execution.request_id }}</code><span v-else>{{ t( 'Not sent to the gateway' ) }}</span></dd></div>
							<div><dt>{{ t( 'Slot and language' ) }}</dt><dd>{{ slotLabel }}</dd></div>
							<div><dt>{{ t( 'Timing' ) }}</dt><dd>{{ ms( usableCapture.duration_ms ) }} {{ t( 'total' ) }} · {{ ms( execution?.gateway_ms ) }} {{ t( 'gateway' ) }} · {{ ms( execution?.took_ms ) }} {{ t( 'Elasticsearch' ) }}</dd></div>
							<div><dt>{{ t( 'Products' ) }}</dt><dd>{{ 'gte' === usableCapture.result?.relation ? t( 'at least' ) + ' ' : '' }}{{ usableCapture.result?.count ?? '—' }}</dd></div>
							<div><dt>{{ t( 'Customized by xfacets_search_query_dsl' ) }}</dt><dd>{{ null === usableCapture.customized ? t( 'Not applicable: nothing was sent' ) : t( usableCapture.customized ? 'Yes' : 'No' ) }}</dd></div>
							<div v-if="execution?.error"><dt>{{ t( 'Warnings and errors' ) }}</dt><dd>{{ errorText( execution.error ) }} <code>{{ t( 'Technical code' ) }}: {{ execution.error.code }}<template v-if="execution.error.status"> ({{ execution.error.status }})</template></code></dd></div>
						</dl>
					</template>
					<p v-else class="xfacets-debug__muted">{{ t( 'No capture is available for the products on screen. Reload the page with the Query Debugger enabled.' ) }}</p>
				</div>
				<div class="xfacets-debug__col xfacets-debug__col--main">
					<div class="xfacets-debug__toolbar">
						<div class="xfacets-debug__segmented" role="radiogroup" :aria-label="t( 'Body to show' )" @keydown="onViewKey">
							<button :ref="( el ) => { viewRefs.final.value = el }" type="button" class="xfacets-debug__segment" role="radio" :aria-checked="String( 'final' === ui.view && hasFinal )" :aria-disabled="String( ! hasFinal )" :tabindex="'final' === ui.view && hasFinal ? 0 : -1" :title="hasFinal ? '' : t( 'Nothing was sent, so there is no final body' )" @click="pickView( 'final' )">{{ ! usableCapture?.final && usableCapture?.filtered ? t( 'Final body · not sent' ) : t( 'Final body · sent' ) }}</button>
							<button :ref="( el ) => { viewRefs.generated.value = el }" type="button" class="xfacets-debug__segment" role="radio" :aria-checked="String( 'generated' === ui.view || ! hasFinal )" :tabindex="'generated' === ui.view || ! hasFinal ? 0 : -1" @click="pickView( 'generated' )">{{ t( 'Generated · before hook' ) }}</button>
						</div>
						<span v-if="usableCapture" class="xfacets-debug__muted">{{ tf( '%1$d lines · %2$s KiB', viewer.count, viewer.kib ) }}</span>
						<span class="xfacets-debug__spacer" />
						<button type="button" class="xfacets-debug__button xfacets-debug__button--secondary xfacets-debug__button--small" :aria-disabled="String( ! usableCapture )" @click="usableCapture && copy( viewText, 'body' )"><Icon :name="'body' === ui.copied ? 'check' : 'copy'" />{{ 'body' === ui.copied ? t( 'Copied' ) : t( 'Copy' ) }}</button>
						<button type="button" class="xfacets-debug__button xfacets-debug__button--secondary xfacets-debug__button--small" :aria-disabled="String( ! usableCapture )" @click="usableCapture && editInPlayground()">{{ t( 'Edit in Playground' ) }}</button>
					</div>
					<p v-if="bodyNote" class="xfacets-debug__body-note"><Icon :name="bodyNote.icon" /><span>{{ bodyNote.text }}</span></p>
					<pre class="xfacets-debug__code" tabindex="0" :aria-label="'final' === ui.view && hasFinal ? t( 'Final body sent to the gateway (after xfacets_search_query_dsl)' ) : t( 'Generated body (before xfacets_search_query_dsl)' )"><span v-for="( line, index ) in viewer.lines" :key="index" class="xfacets-debug__line"><span v-for="( part, p ) in line" :key="p" :class="part.c ? `xfacets-debug__tok-${ part.c }` : null">{{ part.t }}</span></span></pre>
					<p v-if="viewer.shortened" class="xfacets-debug__muted">{{ t( 'Display shortened. The full text is used by Run and Copy.' ) }}</p>
				</div>
			</div>

			<!-- Playground -->
			<div v-show="'playground' === ui.tab" id="xfacets-debug-panel-playground" class="xfacets-debug__panel xfacets-debug__panel--playground" role="tabpanel" aria-labelledby="xfacets-debug-tab-playground">
				<div v-if="state.draftFrom" class="xfacets-debug__context">
					<Icon name="warn" />
					<span class="xfacets-debug__notice-text">{{ tf( 'Only your draft text was kept. It was based on %1$s; the experiment and product check of earlier captures were cleared. Run uses %2$s.', originName( state.draftFrom ), captureName ) }}</span>
					<button type="button" class="xfacets-debug__button xfacets-debug__button--secondary xfacets-debug__button--small" :aria-disabled="String( !! state.busy )" @click="loadCurrent">{{ t( 'Load current capture' ) }}</button>
				</div>
				<div v-if="ui.pendingLoad" class="xfacets-debug__context" role="group" aria-labelledby="xfacets-debug-replace-text">
					<Icon name="warn" />
					<span id="xfacets-debug-replace-text" class="xfacets-debug__notice-text">{{ 'generated' === ui.pendingLoad ? tf( 'Replace your draft with the generated body of %s?', captureName ) : tf( 'Replace your draft with the final body of %s?', captureName ) }} {{ t( 'Your edited text will be discarded, and the experiment and product check will be cleared.' ) }}</span>
					<button ref="replaceButton" type="button" class="xfacets-debug__button xfacets-debug__button--primary xfacets-debug__button--small" :aria-disabled="String( !! state.busy )" @click="answerPendingLoad( true )">{{ t( 'Replace draft' ) }}</button>
					<button type="button" class="xfacets-debug__button xfacets-debug__button--secondary xfacets-debug__button--small" @click="answerPendingLoad( false )">{{ t( 'Keep draft' ) }}</button>
				</div>
				<div class="xfacets-debug__split">
					<div class="xfacets-debug__col xfacets-debug__col--flush">
						<div class="xfacets-debug__editor-head">
							<label class="xfacets-debug__label" for="xfacets-debug-editor"><span class="xfacets-debug__exp-title"><Icon name="flask" :size="15" />{{ t( 'Experiment body (JSON)' ) }}</span></label>
							<span v-if="sourceLabel" class="xfacets-debug__status xfacets-debug__status--neutral xfacets-debug__source">{{ tf( 'Started from %s', sourceLabel ) }}</span>
							<span class="xfacets-debug__muted xfacets-debug__scope" :title="tf( 'Runs once against %s, without xfacets_search_query_dsl; the listing never changes.', captureName )">{{ tf( 'Runs once against %s, without xfacets_search_query_dsl; the listing never changes.', captureName ) }}</span>
						</div>
						<div class="xfacets-debug__editor">
							<pre ref="gutter" class="xfacets-debug__gutter" aria-hidden="true">{{ gutterText }}</pre>
							<textarea
								id="xfacets-debug-editor"
								ref="editor"
								v-model="state.body"
								class="xfacets-debug__textarea"
								spellcheck="false"
								autocomplete="off"
								autocapitalize="off"
								wrap="off"
								:disabled="! usableCapture"
								aria-describedby="xfacets-debug-edit-state xfacets-debug-editor-help"
								@scroll="syncGutter"
								@keydown="onEditorKey"
							/>
						</div>
						<div class="xfacets-debug__actions">
							<button type="button" class="xfacets-debug__button xfacets-debug__button--primary" :aria-disabled="String( runBlocked )" :title="null !== blocked ? blockedText : ( ui.pendingLoad ? t( 'Choose whether to replace your draft first' ) : t( 'Run (Ctrl+Enter)' ) )" @click="run"><Icon :name="'run' === state.busy ? 'spin' : 'play'" />{{ 'run' === state.busy ? t( 'Running…' ) : t( 'Run experiment' ) }}</button>
							<button type="button" class="xfacets-debug__button xfacets-debug__button--secondary" :aria-disabled="String( resetBlocked )" @click="reset">{{ t( 'Reset to captured body' ) }}</button>
							<span id="xfacets-debug-edit-state" class="xfacets-debug__edit-state" :class="{ 'is-edited': 'edited' === stateOfEditor }" aria-live="polite"><Icon v-if="editLabel" :name="'edited' === stateOfEditor ? 'dot' : 'check'" :size="10" />{{ editLabel }}</span>
							<span class="xfacets-debug__spacer" />
							<span id="xfacets-debug-editor-help" class="xfacets-debug__muted xfacets-debug__hint"><span class="xfacets-debug__kbd">Ctrl</span>/<span class="xfacets-debug__kbd">⌘</span> + <span class="xfacets-debug__kbd">Enter</span> {{ t( 'runs' ) }}</span>
						</div>
						<p v-if="null !== blocked && 'busy' !== blocked" class="xfacets-debug__muted xfacets-debug__blocked">{{ blockedText }}</p>
					</div>
					<div class="xfacets-debug__col xfacets-debug__result" role="region" :aria-label="t( 'Experiment result' )">
						<p v-if="state.error && 'run' === state.error.kind" class="xfacets-debug__notice xfacets-debug__notice--fail" role="alert"><Icon name="x" /><span class="xfacets-debug__notice-text">{{ errorText( state.error ) }} <code v-if="state.error.code">{{ t( 'Technical code' ) }}: {{ state.error.code }}</code></span></p>
						<div v-if="'run' === state.busy" class="xfacets-debug__empty" role="status"><span class="xfacets-debug__status xfacets-debug__status--unknown"><Icon name="spin" />{{ t( 'Waiting for the gateway…' ) }}</span></div>
						<div v-else-if="! state.experiment" class="xfacets-debug__empty">
							<strong>{{ t( 'No experiment yet' ) }}</strong>
							<ul>
								<li>{{ t( 'Edit the body, then run it once through the managed gateway.' ) }}</li>
								<li>{{ t( 'The result appears here and stays separate from the storefront listing.' ) }}</li>
							</ul>
						</div>
						<div v-else class="xfacets-debug__exp">
							<div class="xfacets-debug__exp-head">
								<h3 class="xfacets-debug__exp-title"><Icon name="flask" :size="15" />{{ t( 'Experiment result' ) }}</h3>
								<span class="xfacets-debug__status" :class="`xfacets-debug__status--${ ( RUN_OUTCOMES[ state.experiment.outcome ] ?? RUN_OUTCOMES.failed ).tone }`"><Icon :name="( RUN_OUTCOMES[ state.experiment.outcome ] ?? RUN_OUTCOMES.failed ).icon" />{{ t( ( RUN_OUTCOMES[ state.experiment.outcome ] ?? RUN_OUTCOMES.failed ).text ) }}</span>
								<span class="xfacets-debug__muted">{{ t( 'Not the storefront listing' ) }}</span>
							</div>
							<dl class="xfacets-debug__dl xfacets-debug__dl--grid">
								<div><dt>{{ t( 'Request ID' ) }}</dt><dd><code v-if="state.experiment.request_id">{{ state.experiment.request_id }}</code><span v-else>{{ t( 'Not sent to the gateway' ) }}</span></dd></div>
								<div><dt>{{ t( 'Timing' ) }}</dt><dd>{{ ms( state.experiment.duration_ms ) }} {{ t( 'total' ) }} · {{ ms( state.experiment.gateway_ms ) }} {{ t( 'gateway' ) }} · {{ ms( state.experiment.took_ms ) }} {{ t( 'Elasticsearch' ) }}</dd></div>
								<div><dt>{{ t( 'Based on capture' ) }}</dt><dd>{{ captureName }}</dd></div>
								<div v-if="null !== experimentRows.total"><dt>{{ t( 'Hits' ) }}</dt><dd>{{ tf( '%1$s total · %2$s returned', ( 'gte' === experimentRows.total.relation ? '≥ ' : '' ) + experimentRows.total.value, experimentRows.hits.length || ( state.experiment.result?.hits?.ids?.length ?? 0 ) ) }}</dd></div>
							</dl>
							<p v-if="state.experiment.error" class="xfacets-debug__notice" :class="'rejected' === state.experiment.outcome ? 'xfacets-debug__notice--fail' : 'xfacets-debug__notice--warn'"><Icon :name="'rejected' === state.experiment.outcome ? 'x' : 'warn'" /><span class="xfacets-debug__notice-text">{{ errorText( state.experiment.error ) }} <code>{{ t( 'Technical code' ) }}: {{ state.experiment.error.code }}<template v-if="state.experiment.error.status"> ({{ state.experiment.error.status }})</template></code></span></p>
							<p v-if="state.experiment.result_truncated" class="xfacets-debug__muted">{{ t( 'The result was larger than 1 MiB, so only the totals and hit IDs are shown.' ) }} <code>{{ ( state.experiment.result?.hits?.ids ?? [] ).join( ', ' ) }}</code></p>
							<div v-else-if="experimentRows.hits.length" class="xfacets-debug__table-wrap">
								<table class="xfacets-debug__table">
									<caption class="xfacets-debug-sr">{{ t( 'Experiment hits' ) }}</caption>
									<thead><tr><th scope="col">#</th><th v-for="column in experimentRows.columns" :key="column" scope="col">{{ column }}</th><th v-if="experimentRows.hasScore" scope="col">_score</th><th v-if="experimentRows.hasSort" scope="col">sort</th></tr></thead>
									<tbody>
										<tr v-for="( hit, index ) in experimentRows.hits" :key="index">
											<td class="is-num">{{ index + 1 }}</td>
											<td v-for="column in experimentRows.columns" :key="column" class="is-num">{{ cell( hit._source?.[ column ] ) }}</td>
											<td v-if="experimentRows.hasScore" class="is-num">{{ cell( hit._score ) }}</td>
											<td v-if="experimentRows.hasSort" class="is-num">{{ cell( hit.sort ) }}</td>
										</tr>
									</tbody>
								</table>
							</div>
							<p v-else-if="'executed' === state.experiment.outcome" class="xfacets-debug__p">{{ t( 'The experiment returned no hits.' ) }}</p>
							<p v-if="'executed' === state.experiment.outcome" class="xfacets-debug__muted xfacets-debug__p">{{ t( 'Hits show only the sanitized _source fields the body requested; product names are not looked up.' ) }}</p>
							<p v-else class="xfacets-debug__p">{{ 'rejected' === state.experiment.outcome ? t( 'The gateway answered with a refusal, so nothing was executed.' ) : 'failed' === state.experiment.outcome ? t( 'No result was returned. This is not a result and cannot be checked against.' ) : t( 'Nothing reached the gateway.' ) }}</p>
							<details v-if="experimentAggs.length" class="xfacets-debug__details">
								<summary>{{ t( 'Aggregations' ) }} <span class="xfacets-debug__muted">{{ experimentAggs.length }}</span></summary>
								<div class="xfacets-debug__details-body xfacets-debug__buckets">
									<div v-for="[ name, agg ] in experimentAggs" :key="name" class="xfacets-debug__bucket-row">
										<strong>{{ name }}</strong>
										<template v-if="bucketsOf( agg )">
											<span v-for="( bucket, b ) in bucketsOf( agg )" :key="b" class="xfacets-debug__bucket">{{ cell( bucket.key ) }} {{ bucket.doc_count }}</span>
											<span v-if="! bucketsOf( agg ).length" class="xfacets-debug__muted">{{ t( 'no buckets' ) }}</span>
										</template>
										<code v-else>{{ cell( agg ) }}</code>
									</div>
								</div>
							</details>
							<details v-if="experimentJson" class="xfacets-debug__details">
								<summary>{{ t( 'Sanitized response JSON' ) }}</summary>
								<div class="xfacets-debug__details-body"><pre class="xfacets-debug__code" tabindex="0" :aria-label="t( 'Sanitized response JSON' )">{{ experimentJson.text }}</pre></div>
							</details>
							<details v-if="state.experiment.executed_body" class="xfacets-debug__details">
								<summary>{{ 'executed' === state.experiment.outcome || 'rejected' === state.experiment.outcome ? t( 'Body submitted' ) : t( 'Body (not executed)' ) }}</summary>
								<div class="xfacets-debug__details-body"><pre class="xfacets-debug__code" tabindex="0" :aria-label="t( 'Body submitted' )"><span v-for="( line, index ) in experimentBody" :key="index" class="xfacets-debug__line"><span v-for="( part, p ) in line" :key="p" :class="part.c ? `xfacets-debug__tok-${ part.c }` : null">{{ part.t }}</span></span></pre></div>
							</details>
						</div>
					</div>
				</div>
			</div>

			<!-- Check product -->
			<div v-show="'check' === ui.tab" id="xfacets-debug-panel-check" class="xfacets-debug__panel xfacets-debug__panel--check" role="tabpanel" aria-labelledby="xfacets-debug-tab-check">
				<form class="xfacets-debug__col xfacets-debug__col--side xfacets-debug__form" novalidate @submit.prevent="runCheck">
					<fieldset class="xfacets-debug__fieldset">
						<legend>{{ t( 'Identify the product by' ) }}</legend>
						<div class="xfacets-debug__segmented" role="radiogroup" :aria-label="t( 'Identifier type' )" @keydown="onKindKey">
							<button :ref="( el ) => { kindRefs.id.value = el }" type="button" class="xfacets-debug__segment" role="radio" :aria-checked="String( 'id' === check.kind )" :tabindex="'id' === check.kind ? 0 : -1" @click="pickKind( 'id' )">{{ t( 'Product ID' ) }}</button>
							<button :ref="( el ) => { kindRefs.sku.value = el }" type="button" class="xfacets-debug__segment" role="radio" :aria-checked="String( 'sku' === check.kind )" :tabindex="'sku' === check.kind ? 0 : -1" @click="pickKind( 'sku' )">{{ t( 'SKU' ) }}</button>
						</div>
						<label class="xfacets-debug-sr" for="xfacets-debug-identity">{{ 'id' === check.kind ? t( 'Product ID' ) : t( 'SKU' ) }}</label>
						<input id="xfacets-debug-identity" v-model="check.value" class="xfacets-debug__input" type="text" maxlength="100" autocomplete="off" spellcheck="false">
					</fieldset>
					<fieldset class="xfacets-debug__fieldset">
						<legend>{{ t( 'Check against' ) }}</legend>
						<label class="xfacets-debug__radio"><input v-model="check.against" type="radio" name="xfacets-debug-against" value="capture"> <span>{{ t( 'Captured storefront request' ) }}<small>{{ captureName }}<template v-if="execution?.request_id"> · {{ shortId( execution.request_id ) }}</template></small></span></label>
						<label class="xfacets-debug__radio" :class="{ 'xfacets-debug__radio--disabled': ! experimentReceipt }"><input v-model="check.against" type="radio" name="xfacets-debug-against" value="experiment" :disabled="! experimentReceipt"> <span>{{ t( 'Last executed experiment' ) }}<small>{{ experimentReceipt ? shortId( state.experiment.request_id ) : t( 'Available after an experiment is executed' ) }}</small></span></label>
					</fieldset>
					<div class="xfacets-debug__toolbar">
						<button type="submit" class="xfacets-debug__button xfacets-debug__button--primary" :aria-disabled="String( null !== blocked || '' === check.value.trim() )" :title="null !== blocked ? blockedText : ''"><Icon v-if="'check' === state.busy" name="spin" />{{ 'check' === state.busy ? t( 'Checking…' ) : t( 'Check product' ) }}</button>
					</div>
					<p class="xfacets-debug__muted xfacets-debug__p">{{ t( 'Exact ID or SKU. At most 6 bounded probes or 20 seconds, in the same slot and language. Probes are fresh searches sent now, not the original execution.' ) }}</p>
				</form>
				<div class="xfacets-debug__col xfacets-debug__col--main" role="region" :aria-label="t( 'Product check result' )">
					<p v-if="state.error && 'check' === state.error.kind" class="xfacets-debug__notice xfacets-debug__notice--fail" role="alert"><Icon name="x" /><span class="xfacets-debug__notice-text">{{ errorText( state.error ) }} <code v-if="state.error.code">{{ t( 'Technical code' ) }}: {{ state.error.code }}</code></span></p>
					<div v-if="'check' === state.busy" class="xfacets-debug__empty" role="status"><span class="xfacets-debug__status xfacets-debug__status--unknown"><Icon name="spin" />{{ t( 'Running bounded probes…' ) }}</span></div>
					<div v-else-if="! diagnostic" class="xfacets-debug__empty">
						<strong>{{ t( 'Why is a product in, or missing from, this listing?' ) }}</strong>
						<ul>
							<li>{{ t( 'Enter an exact product ID or SKU. Variations are checked through their parent.' ) }}</li>
							<li>{{ t( 'The verdict comes first, then every condition that fails, with the facet or base rule that created it.' ) }}</li>
							<li>{{ t( 'Timeouts and exhausted budgets stay unknown; they are never shown as proof.' ) }}</li>
						</ul>
					</div>
					<template v-else>
						<div class="xfacets-debug__verdict" :class="`xfacets-debug__verdict--${ verdict.tone }`" role="status">
							<span class="xfacets-debug__verdict-icon"><Icon :name="verdict.icon" :size="18" /></span>
							<p class="xfacets-debug__verdict-text">{{ verdict.text }}</p>
							<p class="xfacets-debug__verdict-context">
								<template v-if="diagnostic.identity?.id">#{{ diagnostic.identity.id }}<template v-if="diagnostic.identity.variation"> → #{{ diagnostic.identity.root_id }}</template> {{ diagnostic.identity.name }} · </template>
								{{ t( 'against' ) }} <strong>{{ 'experiment' === diagnostic.context ? t( 'Last executed experiment' ) : t( 'Captured storefront request' ) }}</strong> · {{ slotLabel }}
							</p>
							<div class="xfacets-debug__verdict-badges">
								<span v-if="diagnostic.complete" class="xfacets-debug__status xfacets-debug__status--pass"><Icon name="check" />{{ t( 'Complete' ) }}</span>
								<span v-else class="xfacets-debug__status xfacets-debug__status--warn"><Icon name="warn" />{{ t( 'Partial: some evidence is unknown' ) }}</span>
								<span v-if="verdict.fresh" class="xfacets-debug__status xfacets-debug__status--neutral"><Icon name="info" />{{ t( 'Fresh managed probe: the listing was served by WordPress' ) }}</span>
							</div>
						</div>
						<div v-if="'ambiguous' === diagnostic.verdict && diagnostic.identity?.candidate_ids?.length">
							<h3 class="xfacets-debug__h">{{ t( 'Products with this SKU' ) }}</h3>
							<ul class="xfacets-debug__conditions">
								<li v-for="id in diagnostic.identity.candidate_ids" :key="id" class="xfacets-debug__condition xfacets-debug__condition--candidate">
									<span class="xfacets-debug__status xfacets-debug__status--neutral">#{{ id }}</span>
									<span class="xfacets-debug__condition-label">{{ tf( 'Product ID %d', id ) }}</span>
									<button type="button" class="xfacets-debug__button xfacets-debug__button--secondary xfacets-debug__button--small" :aria-disabled="String( null !== blocked )" @click="checkCandidate( id )">{{ tf( 'Check #%d', id ) }}</button>
								</li>
							</ul>
						</div>
						<p v-if="diagnostic.identity?.variation" class="xfacets-debug__notice xfacets-debug__notice--info"><Icon name="info" /><span class="xfacets-debug__notice-text">{{ t( 'Storefront lists the parent product. Standard filters evaluate the parent document, so a matching parent does not prove that this variation matched.' ) }}</span></p>
						<div v-if="conditionGroups.failing.length">
							<h3 class="xfacets-debug__h">{{ tf( 'Failing conditions (%d)', conditionGroups.failing.length ) }}</h3>
							<ul class="xfacets-debug__conditions">
								<li v-for="( condition, index ) in conditionGroups.failing" :key="index" class="xfacets-debug__condition"><span class="xfacets-debug__status xfacets-debug__status--fail"><Icon name="x" />{{ t( 'fails' ) }}</span><span class="xfacets-debug__condition-label">{{ conditionLabel( condition ) }}</span><span class="xfacets-debug__condition-loc">{{ condition.location }}</span></li>
							</ul>
						</div>
						<div v-if="conditionGroups.unknown.length">
							<h3 class="xfacets-debug__h">{{ tf( 'Not established (%d)', conditionGroups.unknown.length ) }}</h3>
							<ul class="xfacets-debug__conditions">
								<li v-for="( condition, index ) in conditionGroups.unknown" :key="index" class="xfacets-debug__condition"><span class="xfacets-debug__status xfacets-debug__status--unknown"><Icon name="q" />{{ t( 'unknown' ) }}</span><span class="xfacets-debug__condition-label">{{ conditionLabel( condition ) }}</span><span class="xfacets-debug__condition-loc">{{ condition.location }}</span></li>
							</ul>
						</div>
						<div v-if="diagnostic.partial_reasons?.length || probeErrors.length">
							<h3 class="xfacets-debug__h">{{ t( 'Why the result is partial' ) }}</h3>
							<ul class="xfacets-debug__reasons">
								<li v-for="reason in diagnostic.partial_reasons" :key="reason">{{ REASONS[ reason ] ? t( REASONS[ reason ] ) : reason }}</li>
								<li v-for="error in probeErrors" :key="error.code">{{ errorText( error ) }} <code>{{ t( 'Technical code' ) }}: {{ error.code }}</code></li>
							</ul>
						</div>
						<h3 class="xfacets-debug__h">{{ t( 'Original request' ) }}</h3>
						<dl class="xfacets-debug__dl xfacets-debug__dl--grid">
							<div><dt>{{ t( 'Served by' ) }}</dt><dd>{{ t( ( PATHS[ diagnostic.original?.path ] ?? PATHS.unavailable ).long ) }}</dd></div>
							<div><dt>{{ t( 'In the returned products' ) }}</dt><dd>{{ null == diagnostic.original?.in_results ? t( 'unknown' ) : t( diagnostic.original.in_results ? 'Yes' : 'No' ) }}<template v-if="diagnostic.original?.position"> · {{ t( 'position' ) }} {{ diagnostic.original.position }}</template></dd></div>
							<div><dt>{{ t( 'Rendered by WooCommerce' ) }}</dt><dd>{{ t( RENDERING[ diagnostic.original?.rendering ] ?? RENDERING.not_applicable ) }}</dd></div>
						</dl>
						<h3 class="xfacets-debug__h">{{ t( 'Fresh probes sent now' ) }}</h3>
						<dl class="xfacets-debug__dl xfacets-debug__dl--grid">
							<div><dt>{{ t( 'In the index' ) }}</dt><dd>{{ t( PRESENCE[ diagnostic.fresh?.presence ] ?? 'unknown' ) }}</dd></div>
							<div v-if="diagnostic.identity?.variation"><dt>{{ t( 'Variation in the index' ) }}</dt><dd>{{ t( PRESENCE[ diagnostic.fresh?.variation_presence ] ?? 'unknown' ) }}</dd></div>
							<div><dt>{{ t( 'Whole query' ) }}</dt><dd>{{ t( ELIGIBILITY[ diagnostic.fresh?.eligibility ] ?? 'unknown' ) }}</dd></div>
							<div v-if="diagnostic.fresh?.position"><dt>{{ t( 'Fresh position' ) }}</dt><dd><template v-if="diagnostic.fresh.position.rank">{{ diagnostic.fresh.position.rank }} · {{ t( 'Page' ) }} {{ diagnostic.fresh.position.page }}</template><template v-else>&gt; {{ diagnostic.fresh.position.window }}</template></dd></div>
							<div v-if="diagnostic.budget?.max_probes"><dt>{{ t( 'Budget used' ) }}</dt><dd>{{ diagnostic.budget.probes }}/{{ diagnostic.budget.max_probes }} {{ t( 'probes' ) }} · {{ diagnostic.budget.seconds }}/{{ diagnostic.budget.max_seconds }} {{ t( 'seconds' ) }}</dd></div>
						</dl>
						<details v-if="conditionGroups.passing.length" class="xfacets-debug__details">
							<summary>{{ t( 'Passing conditions' ) }} <span class="xfacets-debug__muted">{{ conditionGroups.passing.length }}</span></summary>
							<div class="xfacets-debug__details-body">
								<ul class="xfacets-debug__conditions">
									<li v-for="( condition, index ) in conditionGroups.passing" :key="index" class="xfacets-debug__condition"><span class="xfacets-debug__status xfacets-debug__status--pass"><Icon name="check" />{{ t( 'passes' ) }}</span><span class="xfacets-debug__condition-label">{{ conditionLabel( condition ) }}</span><span class="xfacets-debug__condition-loc">{{ condition.location }}</span></li>
								</ul>
							</div>
						</details>
						<details v-if="diagnostic.identity" class="xfacets-debug__details">
							<summary>{{ t( 'Identity resolution' ) }}</summary>
							<div class="xfacets-debug__details-body"><pre class="xfacets-debug__code" tabindex="0" :aria-label="t( 'Identity resolution' )">{{ JSON.stringify( diagnostic.identity, null, 2 ) }}</pre></div>
						</details>
						<details v-if="diagnostic.probes?.length" class="xfacets-debug__details">
							<summary>{{ t( 'Probe evidence' ) }} <span class="xfacets-debug__muted">{{ diagnostic.probes.length }}</span></summary>
							<div class="xfacets-debug__details-body"><pre class="xfacets-debug__code" tabindex="0" :aria-label="t( 'Probe evidence' )">{{ JSON.stringify( diagnostic.probes, null, 2 ) }}</pre></div>
						</details>
						<p class="xfacets-debug__footnote"><Icon name="info" /><span>{{ t( 'The Elasticsearch facts come from fresh probes sent now, not from the original request.' ) }}</span></p>
					</template>
				</div>
			</div>
		</div>

		<div v-if="ui.phone" class="xfacets-debug__foot">
			<span>{{ t( 'Developer tool. Nothing you do here changes the storefront, its settings or Analytics, and nothing is saved.' ) }}</span>
			<a :href="config.disable_url">{{ t( 'Turn off Query Debugger' ) }}</a>
		</div>
	</section>
	<div class="xfacets-debug-sr" aria-live="polite" aria-atomic="true">{{ ui.announcement }}</div>
</template>

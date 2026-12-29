// View helpers describing what the Connection tab displays and permits for the managed environment. Everything is
// derived from the coordinator's browser-safe projection and its own permission flags; the browser
// never infers that a pending action may be retried, kept or re-confirmed, and never retries one
// by itself. Pure, so the rules are tested without a browser.
//
// A mutating request whose outcome this page did not observe — no answer, an unreadable answer, or
// an answer without the projection — leaves the local state `unobserved`: the request may have
// changed the environment, so nothing confirmed is shown and nothing is offered until a read-only
// list reports the projection again. The server keeps its own recovery context meanwhile.

/** The accepted admin AJAX actions of the environment coordinator. */
export const ENVIRONMENT_ACTIONS = Object.freeze( {
	disconnect: 'xfacets_disconnect_index_slot',
	retry: 'xfacets_retry_index_slot_action',
	reconfirm: 'xfacets_reconfirm_index_slot_disconnect',
	keep: 'xfacets_keep_index_slot_environment',
	check: 'xfacets_check_index_slot_claim',
	cancel: 'xfacets_cancel_index_slot_claim',
} )

export const DISCONNECT_CONFIRMATION = 'disconnect-environment'
export const RECONFIRM_CONFIRMATION = 'reconfirm-disconnect-with-warning'

const has = ( object, key ) => Object.prototype.hasOwnProperty.call( object, key )
const MAX_SLOTS = 3

/** A managed slot number: an integer from 1 to 3, nothing else. */
const isSlot = ( value ) => Number.isInteger( value ) && 1 <= value && MAX_SLOTS >= value

/** A browser-safe assignment object with a valid slot. */
const isAssignment = ( value ) => !! value && 'object' === typeof value && ! Array.isArray( value ) && isSlot( value.slot )

/** Whether an assigned projection and the shown assignment confirm ownership of the same valid slot. */
export function confirmsAssignment( environment, assignment ) {
	return !! environment && 'assigned' === environment.state && isSlot( environment.slot ) && isAssignment( assignment ) && assignment.slot === environment.slot
}
const STATES = [ 'assigned', 'unassigned', 'pending', 'disconnected', 'claiming', 'reconnecting', 'unavailable', 'needs_support' ]
const BLOCKED = [ 'unavailable', 'needs_support', 'unknown', 'unobserved' ]

/** Local state after a mutating request whose outcome was not observed. Never sent by the server. */
export const UNOBSERVED = Object.freeze( { state: 'unobserved' } )

/** The projection, or `{ state: 'unknown' }` for anything this UI does not recognise (fails closed). */
export function normalizeEnvironment( value ) {
	if ( value && 'object' === typeof value && UNOBSERVED.state === value.state ) {
		return { ...UNOBSERVED }
	}
	if ( ! value || 'object' !== typeof value || ! STATES.includes( value.state ) ) {
		return { state: 'unknown' }
	}
	// An assigned projection without a valid slot proves nothing.
	if ( 'assigned' === value.state && ! isSlot( value.slot ) ) {
		return { state: 'unknown' }
	}

	return { ...value }
}

/**
 * Apply a coordinator response — success data or a typed error's `data` — to the displayed state.
 * A present `assignment` replaces the displayed one, so `null` clears a stale assignment; a present
 * `environment` replaces the projection. Absent keys keep what is shown.
 */
export function applyEnvironmentResponse( current, data ) {
	const next = { assignment: current.assignment ?? null, environment: normalizeEnvironment( current.environment ) }
	if ( ! data || 'object' !== typeof data ) {
		return next
	}
	if ( has( data, 'environment' ) ) {
		next.environment = normalizeEnvironment( data.environment )
	}
	if ( has( data, 'assignment' ) ) {
		next.assignment = isAssignment( data.assignment ) ? data.assignment : null
	}

	return next
}

/**
 * Apply the result of a mutating request. Its outcome counts as observed only when the answer
 * carries a recognised projection — and, for a success, the current assignment (`null` included),
 * as every coordinator response does; an assigned success must name the same valid slot (1–3) in
 * the projection and the assignment. Anything else (a lost or unreadable answer, a refusal without
 * a projection, a malformed success) is `unobserved`: no assignment is shown as current.
 *
 * @param {Object} current Displayed `{ assignment, environment }`.
 * @param {*} data Success data, or a failed request's `error.data` (absent when nothing was read).
 * @param {boolean} failed Whether the request failed.
 */
export function applyMutationResponse( current, data, failed ) {
	const environment = !! data && 'object' === typeof data && has( data, 'environment' ) ? normalizeEnvironment( data.environment ) : { state: 'unknown' }
	const observed = 'unknown' !== environment.state
		&& ( failed || ( has( data, 'assignment' ) && ( null === data.assignment || isAssignment( data.assignment ) ) ) )
		// A successful "assigned" answer must name the same valid slot in both places.
		&& ( failed || 'assigned' !== environment.state || confirmsAssignment( environment, data.assignment ) )

	return observed ? applyEnvironmentResponse( current, data ) : { assignment: null, environment: { ...UNOBSERVED } }
}

/**
 * Display and permissions for the Connection tab.
 *
 * @param {Object} input
 * @param {Object} input.environment Projection.
 * @param {?Object} input.assignment Browser-safe assignment.
 * @param {boolean} input.copiedSite The assignment is the source binding of a database copy.
 * @param {boolean} input.canManage An active license.
 * @param {boolean} input.syncRunning A product sync is running.
 * @param {boolean} input.busy An environment request or list load is outstanding.
 * @param {boolean} input.hasRegistry A list with a revision is displayed.
 */
export function environmentView( { environment, assignment, copiedSite = false, canManage = false, syncRunning = false, busy = false, hasRegistry = false } ) {
	const env = normalizeEnvironment( environment )
	const assigned = confirmsAssignment( env, assignment )
	const blocked = BLOCKED.includes( env.state )

	return {
		state: env.state,
		assigned,
		blocked,
		// Only an assignment the barrier confirms is shown as connected; never a stale one.
		live: assigned && ! copiedSite,
		canDisconnect: canManage && assigned && ! copiedSite,
		disconnectDisabled: syncRunning || busy || ! hasRegistry,
		canChange: canManage && ! blocked && ( assigned || 'unassigned' === env.state || 'disconnected' === env.state ),
		recovery: recoveryView( env, canManage ),
	}
}

function recoveryView( env, canManage ) {
	const none = { retry: false, keep: false, reconfirm: false, check: false, cancel: false }
	const copyContext = true === env.copy_context
	const authorityChanged = true === env.authority_changed
	// Sending needs the license and the original control plane; a copy never resends the source's request.
	const remote = canManage && ! authorityChanged

	if ( 'pending' === env.state ) {
		const ambiguous = true === env.ambiguous
		return {
			kind: 'pending', slot: env.slot, ambiguous, copyContext, authorityChanged, warned: true === env.warned,
			actions: {
				...none,
				retry: remote && ! copyContext && true === env.may_retry,
				reconfirm: remote && ! copyContext && true === env.may_reconfirm,
				keep: true === env.may_keep && ! ambiguous,
			},
		}
	}
	if ( 'claiming' === env.state || 'reconnecting' === env.state ) {
		return {
			kind: env.state, slot: env.target_slot, phase: env.phase, ambiguous: true === env.ambiguous, copyContext, authorityChanged,
			probeOutcome: env.probe_outcome || '',
			actions: {
				...none,
				retry: remote && ! copyContext && true === env.may_retry,
				check: remote && true === env.may_check_ownership,
				cancel: true === env.may_cancel,
			},
		}
	}
	if ( 'disconnected' === env.state || BLOCKED.includes( env.state ) ) {
		return { kind: env.state, copyContext: false, authorityChanged: false, actions: none }
	}

	return null
}

/** The exact disconnect request: the assignment's slot at the revision of the displayed list. */
export function disconnectRequest( assignment, registry ) {
	return { slot: String( assignment.slot ), revision: String( registry.revision ), confirmation: DISCONNECT_CONFIRMATION }
}

/** The exact re-confirmation request, at the revision of the list loaded for it. */
export function reconfirmRequest( revision ) {
	return { revision: String( revision ), confirmation: RECONFIRM_CONFIRMATION }
}

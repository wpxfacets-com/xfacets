// State of the storefront Query Debugger.
//
// Ephemeral by design: nothing is written to storage, the URL or the storefront store. The
// debugger follows the listing that is actually on screen. The search store reports each search
// it starts (`beginSearch`) and, only for the newest one, how it settled (`settleSearch`);
// superseded responses never reach this module, so an out-of-order answer cannot replace the
// capture of the displayed selection. Run and Check product results are bound to the generation
// they started in and are discarded when the listing changed meanwhile.
//
// When a new capture is displayed, an edited Playground draft keeps only its text and the capture
// it was first based on; every experiment, product check and receipt of the older capture is
// dropped, and Run and Check always use the newest capture.
//
// The Playground starts from the final body unless the generated body was chosen (`bodySource`);
// loading another body over an edited draft needs an explicit decision (`loadPlan`).

/** Longest body or result text rendered in one block; Copy and Run always use the full text. */
export const DISPLAY_LIMIT = 200000

/** Server errors after which the capture cannot be used again; only a new capture helps. */
export const CONTEXT_ERRORS = [
	'xfacets_debug_receipt_invalid',
	'xfacets_debug_receipt_expired',
	'xfacets_debug_receipt_foreign',
	'xfacets_debug_context_changed',
	'xfacets_debug_language',
	'xfacets_debug_forbidden',
	'rest_cookie_invalid_nonce',
]

/** Seconds kept free before the receipt lifetime ends, so an action is not sent at the last moment. */
const EXPIRY_MARGIN_SECONDS = 5

/**
 * @param {Object|null} receipt Signed capture of the initial page, or null.
 * @param {{now?: number, ttl?: number}} [options] Clock (ms) and receipt lifetime (seconds).
 * @returns {Object}
 */
export function createDebuggerState( receipt = null, { now = 0, ttl = 300 } = {} ) {
	return {
		current: receipt,
		source: 'page',
		sequence: 0,
		receivedAt: now,
		ttl,
		seen: 0,
		pending: null,
		notice: noticeFor( receipt ),
		failure: null,
		generation: 0,
		busy: null,
		experiment: null,
		diagnostic: null,
		error: null,
		invalid: null,
		discarded: false,
		body: capturedBody( receipt ),
		bodySource: 'final',
		draftFrom: null,
	}
}

/**
 * A captured body formatted for the Playground without re-encoding any value. `final` is the exact
 * final body when one was sent, otherwise the filtered body of an attempt that stopped before
 * sending, otherwise the generated one; `generated` is the body before xfacets_search_query_dsl.
 *
 * @param {Object|null} receipt
 * @param {string} [source] `final` or `generated`.
 * @returns {string}
 */
export function capturedBody( receipt, source = 'final' ) {
	const capture = receipt?.capture
	const text = 'generated' === source ? capture?.generated ?? null : capture?.final ?? capture?.filtered ?? capture?.generated ?? null
	return 'string' === typeof text ? formatJson( text ) : ''
}

/**
 * Which body a source resolves to in a capture, for labelling the Playground's provenance.
 *
 * @param {Object|null} receipt
 * @param {string} source `final` or `generated`.
 * @returns {?string} `final`, `not_sent`, `generated` or null when there is no such body.
 */
export function bodyKind( receipt, source ) {
	const capture = receipt?.capture
	if ( ! capture || capture.unavailable ) {
		return null
	}
	if ( 'generated' !== source && 'string' === typeof capture.final ) {
		return 'final'
	}
	if ( 'generated' !== source && 'string' === typeof capture.filtered ) {
		return 'not_sent'
	}
	return 'string' === typeof capture.generated ? 'generated' : null
}

/**
 * What loading a captured body into the Playground would do.
 *
 * @param {Object} state
 * @param {string} source `final` or `generated`.
 * @returns {string} `unavailable` (no such body), `same` (the editor already holds it), `confirm`
 *   (an edited draft would be replaced) or `load`.
 */
export function loadPlan( state, source ) {
	if ( null === bodyKind( state.current, source ) ) {
		return 'unavailable'
	}
	if ( ! state.draftFrom && compact( state.body ) === compact( capturedBody( state.current, source ) ) ) {
		return 'same'
	}
	return 'edited' === editState( state ) ? 'confirm' : 'load'
}

/**
 * Load a body of the capture on screen into the Playground as the new starting point. The draft,
 * the experiment and the product check are discarded and in-flight results invalidated.
 *
 * @param {Object} state
 * @param {string} source `final` or `generated`.
 * @returns {boolean} Whether the body was loaded.
 */
export function loadBody( state, source ) {
	if ( null === bodyKind( state.current, source ) ) {
		return false
	}
	state.bodySource = 'generated' === source ? 'generated' : 'final'
	resetPlayground( state )
	return true
}

/**
 * The capture on screen as `{source, sequence}`: `page` with sequence 0, or `refinement` #n.
 *
 * @param {Object} state
 * @returns {{source: string, sequence: number}}
 */
export function currentOrigin( state ) {
	return { source: state.source, sequence: state.sequence }
}

/**
 * A new storefront search started.
 *
 * @param {Object} state
 * @param {number} sequence Store sequence number.
 * @returns {boolean} Whether the state changed.
 */
export function beginSearch( state, sequence ) {
	if ( ! Number.isInteger( sequence ) || sequence <= state.seen ) {
		return false
	}
	state.seen = sequence
	state.pending = sequence
	state.generation++
	state.discarded = false
	return true
}

/**
 * The newest storefront search settled.
 *
 * @param {Object} state
 * @param {number} sequence
 * @param {{ok: boolean, replaced: boolean, receipt: ?Object, code: ?string}} outcome
 * @param {number} [now] Clock in ms.
 * @returns {boolean} Whether the outcome was applied.
 */
export function settleSearch( state, sequence, outcome, now = 0 ) {
	if ( sequence !== state.pending ) {
		return false
	}
	state.pending = null
	if ( outcome.ok && outcome.replaced ) {
		// Keep an edited draft's text only, with the capture it was first based on.
		const edited = '' !== state.body && compact( state.body ) !== compact( capturedBody( state.current, state.bodySource ) )
		const origin = state.draftFrom ?? currentOrigin( state )
		state.current = outcome.receipt ?? null
		state.source = 'refinement'
		state.sequence = sequence
		state.receivedAt = now
		state.notice = noticeFor( outcome.receipt )
		state.failure = null
		state.experiment = null
		state.diagnostic = null
		state.error = null
		state.invalid = null
		if ( edited ) {
			state.draftFrom = origin
		} else {
			state.body = capturedBody( outcome.receipt, state.bodySource )
			state.draftFrom = null
		}
		state.generation++
		return true
	}
	// The grid kept the previous products, so the current capture still describes them.
	state.notice = [ 'rate_limited', 'search_unavailable' ].includes( outcome.code ) && ! outcome.receipt ? 'refused' : 'failed'
	state.failure = outcome.receipt ?? null
	return true
}

/**
 * Whether the capture's signed receipt is past its lifetime (counted from when this page
 * received it, with a small safety margin; the server remains the authority).
 *
 * @param {Object} state
 * @param {number} now Clock in ms.
 * @returns {boolean}
 */
export function isExpired( state, now ) {
	return !! state.current?.proof && now - state.receivedAt > ( state.ttl - EXPIRY_MARGIN_SECONDS ) * 1000
}

/**
 * Why Run or Check cannot start now, or null when they can.
 *
 * @param {Object} state
 * @param {number} now Clock in ms.
 * @returns {?string} `busy`, `pending`, `missing`, `invalid` or `expired`.
 */
export function blockedReason( state, now ) {
	if ( state.busy ) {
		return 'busy'
	}
	if ( null !== state.pending ) {
		return 'pending'
	}
	if ( ! state.current?.proof ) {
		return 'missing'
	}
	if ( state.invalid ) {
		return 'invalid'
	}
	return isExpired( state, now ) ? 'expired' : null
}

/**
 * Start a Run or Check action, or return null when none may start now. This is the only guard:
 * buttons, keyboard shortcuts and links all go through it, so nothing is sent twice.
 *
 * @param {Object} state
 * @param {string} kind `run` or `check`.
 * @param {number} [now] Clock in ms.
 * @returns {?{generation: number, kind: string}}
 */
export function beginAction( state, kind, now = 0 ) {
	if ( null !== blockedReason( state, now ) ) {
		return null
	}
	state.busy = kind
	state.error = null
	state.discarded = false
	return { generation: state.generation, kind }
}

/**
 * Apply an action's response, unless the listing changed since it started.
 *
 * @param {Object} state
 * @param {{generation: number, kind: string}} token
 * @param {{ok: boolean, data: Object}} response
 * @returns {boolean} Whether the response was applied.
 */
export function finishAction( state, token, response ) {
	if ( state.busy === token.kind ) {
		state.busy = null
	}
	if ( token.generation !== state.generation || null !== state.pending ) {
		state.discarded = true
		return false
	}
	if ( ! response.ok ) {
		state.error = { ...response.data, kind: token.kind }
		if ( CONTEXT_ERRORS.includes( response.data?.code ) ) {
			state.invalid = response.data.code
		}
		return true
	}
	if ( 'run' === token.kind ) {
		state.experiment = response.data
		state.diagnostic = null
	} else {
		state.diagnostic = response.data
	}
	return true
}

/**
 * Discard the draft and the experiment and load the chosen body (final or generated) of the
 * capture on screen. Serves Reset, Load current capture and loading another body; in-flight
 * results are invalidated.
 *
 * @param {Object} state
 * @returns {void}
 */
export function resetPlayground( state ) {
	state.body = capturedBody( state.current, state.bodySource )
	state.draftFrom = null
	state.experiment = null
	state.diagnostic = null
	state.error = null
	state.generation++
}

/**
 * What the editor text is relative to the capture and the last run.
 *
 * @param {Object} state
 * @returns {string} `none`, `captured`, `ran` or `edited`.
 */
export function editState( state ) {
	if ( ! state.current?.capture || state.current.capture.unavailable ) {
		return 'none'
	}
	const text = compact( state.body )
	const executed = state.experiment?.executed_body
	if ( 'string' === typeof executed && text === compact( executed ) ) {
		return 'ran'
	}
	if ( ! state.draftFrom && text === compact( capturedBody( state.current, state.bodySource ) ) ) {
		return 'captured'
	}
	return 'edited'
}

/**
 * Whether the editor text differs from what was last executed (or captured).
 *
 * @param {Object} state
 * @returns {boolean}
 */
export function hasUnexecutedEdits( state ) {
	return 'edited' === editState( state )
}

/**
 * Indent JSON text without parsing values, so every number, string and empty object or array is
 * shown exactly as it was encoded. Invalid text is returned unchanged.
 *
 * @param {string} text
 * @returns {string}
 */
export function formatJson( text ) {
	if ( 'string' !== typeof text ) {
		return ''
	}
	const tokens = text.match( /"(?:[^"\\]|\\.)*"|[{}\[\],:]|[^\s{}\[\],:"]+/g ) || []
	let out = ''
	let depth = 0
	for ( let i = 0; i < tokens.length; i++ ) {
		const token = tokens[ i ]
		const next = tokens[ i + 1 ]
		if ( '{' === token || '[' === token ) {
			const close = '{' === token ? '}' : ']'
			if ( next === close ) {
				out += token + close
				i++
				continue
			}
			depth++
			out += token + '\n' + '  '.repeat( depth )
		} else if ( '}' === token || ']' === token ) {
			depth = Math.max( 0, depth - 1 )
			out += '\n' + '  '.repeat( depth ) + token
		} else if ( ',' === token ) {
			out += ',\n' + '  '.repeat( depth )
		} else if ( ':' === token ) {
			out += ': '
		} else {
			out += token
		}
	}
	return out
}

/**
 * Split formatted JSON into lines of classified segments for highlighting. Segments are slices of
 * the original text: joining them gives the text back exactly.
 *
 * @param {string} text Formatted JSON.
 * @returns {Array<Array<{c: string, t: string}>>} `c` is `key`, `str`, `num`, `lit` or ``.
 */
export function highlightLines( text ) {
	const pattern = /("(?:[^"\\]|\\.)*")(\s*:)?|(-?\d[\d.eE+-]*)|\b(true|false|null)\b/g
	return ( 'string' === typeof text ? text : '' ).split( '\n' ).map( ( line ) => {
		const parts = []
		let last = 0
		let match
		pattern.lastIndex = 0
		while ( ( match = pattern.exec( line ) ) ) {
			if ( match.index > last ) {
				parts.push( { c: '', t: line.slice( last, match.index ) } )
			}
			if ( match[ 1 ] ) {
				parts.push( { c: match[ 2 ] ? 'key' : 'str', t: match[ 1 ] } )
				if ( match[ 2 ] ) {
					parts.push( { c: '', t: match[ 2 ] } )
				}
			} else if ( match[ 3 ] ) {
				parts.push( { c: 'num', t: match[ 3 ] } )
			} else {
				parts.push( { c: 'lit', t: match[ 4 ] } )
			}
			last = pattern.lastIndex
		}
		if ( last < line.length ) {
			parts.push( { c: '', t: line.slice( last ) } )
		}
		return parts
	} )
}

/**
 * Text for a code block, shortened only for display and saying so.
 *
 * @param {string} text
 * @returns {{text: string, shortened: boolean}}
 */
export function displayText( text ) {
	const value = 'string' === typeof text ? text : ''
	return value.length > DISPLAY_LIMIT
		? { text: value.slice( 0, DISPLAY_LIMIT ), shortened: true }
		: { text: value, shortened: false }
}

/**
 * JSON text without insignificant whitespace (outside strings).
 *
 * @param {string} text
 * @returns {string}
 */
export function compact( text ) {
	return ( ( 'string' === typeof text ? text : '' ).match( /"(?:[^"\\]|\\.)*"|[^\s"]+/g ) || [] ).join( '' )
}

/**
 * @param {Object|null} receipt
 * @returns {?string}
 */
function noticeFor( receipt ) {
	if ( receipt?.proof ) {
		return null
	}
	return receipt?.capture?.unavailable ? 'too_large' : 'missing'
}

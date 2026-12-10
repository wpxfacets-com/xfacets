// Pure view helpers for the subscription-level Data Processing Agreement (XFT-154). The status is
// always the server-derived {status, version, accept_url} object; nothing here decides acceptance
// or eligibility, and nothing here enables collection. Titles and details are translation keys.
//
// The copy is version-neutral on purpose: the status says whether the current version is
// accepted, not which features that version covers. Only the agreement text states its coverage.

/** The DPA reason for a cached status: null when current, otherwise a reason code. */
export function dpaReason( status ) {
	if ( 'accepted_current' === status ) return null
	if ( 'dpa_required' === status ) return 'dpa_required'
	if ( 'accepted_outdated' === status ) return 'dpa_outdated'

	// Never read, unreachable control plane, or no published version.
	return 'dpa_unavailable'
}

/**
 * The reported current version, or null when it is unknown. A missing version never proves that
 * nothing is published: the status may never have been read, or the control plane may not have
 * reported it. The DPA tab shows "Unknown" for null.
 */
export function knownVersion( dpa ) {
	const version = dpa?.version
	return 'string' === typeof version && '' !== version ? version : null
}

/** Banner for the DPA tab itself. */
export function dpaSummary( status ) {
	switch ( dpaReason( status ) ) {
		case null:
			return {
				tone: 'success',
				title: 'The current agreement is accepted',
				detail: 'Analytics features covered by this version can be activated separately on the Main environment. Acceptance never turns on collection.',
			}
		case 'dpa_required':
			return {
				tone: 'warning',
				title: 'A Data Processing Agreement is required',
				detail: 'An authorised representative must accept the current Data Processing Agreement in your wpxfacets.com account before a managed analytics feature it covers can be enabled for this store.',
			}
		case 'dpa_outdated':
			return {
				tone: 'warning',
				title: 'The Data Processing Agreement has changed',
				detail: 'A newer version is available. Review and accept it in your wpxfacets.com account to keep managed analytics eligible.',
			}
		default:
			return {
				tone: 'warning',
				title: 'Data Processing Agreement status unavailable',
				detail: 'Your acceptance status could not be checked right now. Product search and indexing are not affected; try again shortly.',
			}
	}
}

// Concise feature notices. Only the DPA reasons link to the DPA tab; a secondary environment is
// never told that its agreement is missing, because the agreement is subscription-wide.
const FEATURE_NOTICES = {
	'zero-results': {
		dpa_required: { title: 'A Data Processing Agreement is required', detail: 'Accept it in the DPA tab before activating Search Analytics.' },
		dpa_outdated: { title: 'The Data Processing Agreement has changed', detail: 'Accept the current version in the DPA tab to keep Search Analytics eligible.' },
		dpa_unavailable: { title: 'Data Processing Agreement status unavailable', detail: 'Product search and indexing are not affected. Check the status again in the DPA tab.' },
	},
}

/**
 * The unavailable notice of one feature for a server-supplied reason, or null when the reason is
 * unknown to this feature. `dpaLink` says whether the notice should link to the DPA tab.
 */
export function featureNotice( feature, reason ) {
	const notice = FEATURE_NOTICES[ feature ]?.[ reason ]
	if ( ! notice ) return null

	return { tone: 'warning', ...notice, dpaLink: reason.startsWith( 'dpa_' ) }
}

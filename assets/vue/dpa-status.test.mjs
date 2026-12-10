// XFT-154 DPA view helpers: every server status maps to one reason and banner, and a secondary
// environment is never told that the subscription-wide agreement is missing.
import test from 'node:test'
import assert from 'node:assert/strict'
import { dpaReason, dpaSummary, featureNotice, knownVersion } from './src/apps/admin/elastic-server/dpa-status.js'

test( 'server statuses map to reasons; anything unknown is unavailable, never accepted', () => {
	assert.equal( dpaReason( 'accepted_current' ), null )
	assert.equal( dpaReason( 'dpa_required' ), 'dpa_required' )
	assert.equal( dpaReason( 'accepted_outdated' ), 'dpa_outdated' )
	assert.equal( dpaReason( 'unavailable' ), 'dpa_unavailable' )
	assert.equal( dpaReason( undefined ), 'dpa_unavailable' )
	assert.equal( dpaReason( null ), 'dpa_unavailable' )
	assert.equal( dpaReason( 'ACCEPTED_CURRENT' ), 'dpa_unavailable' )
} )

test( 'the DPA tab banner distinguishes all four states', () => {
	assert.equal( dpaSummary( 'accepted_current' ).tone, 'success' )
	const titles = [ 'accepted_current', 'dpa_required', 'accepted_outdated', 'unavailable' ].map( ( status ) => dpaSummary( status ).title )
	assert.equal( new Set( titles ).size, 4 )
	assert.deepEqual( dpaSummary( undefined ), dpaSummary( 'unavailable' ) )
	assert.match( dpaSummary( 'accepted_current' ).detail, /activated separately/ )
} )

test( 'Popular Facets is local and has no DPA notice at all', () => {
	for ( const reason of [ 'not_main', 'not_managed', 'dpa_required', 'dpa_outdated', 'dpa_unavailable', 'purpose_not_covered', 'not_analytics_eligible', null ] ) {
		assert.equal( featureNotice( 'facet-usage', reason ), null, String( reason ) )
	}
} )

test( 'zero results notices cover only the DPA reasons and name the feature', () => {
	for ( const reason of [ 'dpa_required', 'dpa_outdated', 'dpa_unavailable' ] ) {
		assert.equal( featureNotice( 'zero-results', reason ).dpaLink, true, reason )
	}
	assert.match( featureNotice( 'zero-results', 'dpa_required' ).detail, /Search Analytics/ )
	assert.equal( featureNotice( 'zero-results', 'not_main' ), null )
	assert.equal( featureNotice( 'zero-results', 'not_managed' ), null )
} )

test( 'a missing version is unknown, never "not published"', () => {
	assert.equal( knownVersion( null ), null )
	assert.equal( knownVersion( undefined ), null )
	assert.equal( knownVersion( { status: 'unavailable', version: null, accept_url: '' } ), null )
	assert.equal( knownVersion( { status: 'accepted_current', version: '' } ), null )
	assert.equal( knownVersion( { status: 'accepted_current', version: 7 } ), null )
	assert.equal( knownVersion( { status: 'accepted_current', version: '2026-08-25-v1' } ), '2026-08-25-v1' )
} )

test( 'status copy is version-neutral and never presents the DPA as Facet Usage eligibility', () => {
	for ( const status of [ 'accepted_current', 'dpa_required', 'accepted_outdated', 'unavailable', undefined ] ) {
		const { title, detail } = dpaSummary( status )
		assert.doesNotMatch( `${ title } ${ detail }`, /Facet Usage|Search Analytics/i, String( status ) )
	}
} )

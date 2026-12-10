<?php
/** Static Phase E.4 disclosure and activation-gate contract. */

declare(strict_types=1);

$root      = dirname( __DIR__ );
$admin     = (string) file_get_contents( $root . '/includes/admin/class-xfacets-admin-search-analytics.php' );
$state     = (string) file_get_contents( $root . '/includes/search-analytics/class-xfacets-search-analytics-state.php' );
$lifecycle = (string) file_get_contents( $root . '/includes/search-analytics/class-xfacets-search-analytics-lifecycle.php' );
$vue       = (string) file_get_contents( $root . '/assets/vue/src/apps/admin/elastic-server/ZeroResultsTab.vue' );
$dpa_copy  = (string) file_get_contents( $root . '/assets/vue/src/apps/admin/elastic-server/dpa-status.js' );
$dpa_tab   = (string) file_get_contents( $root . '/assets/vue/src/apps/admin/elastic-server/DpaTab.vue' );

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['enable_requires_one_exact_server_side_disclosure_confirmation'] = static function () use ( $admin ): void {
	xfacets_true(  str_contains( $admin, "const ENABLE_CONFIRMATION = 'enable_search_analytics_v1';" ), 'The versioned enable confirmation is missing.' );
	xfacets_true(  str_contains( $admin, 'xfacets_search_analytics_disclosure_required' ), 'Unconfirmed enable no longer fails closed.' );
	xfacets_true(  str_contains( $admin, 'self::ENABLE_CONFIRMATION !== $confirmation' ), 'Enable confirmation is not checked by exact equality.' );
};

$tests['enable_records_the_disclosure_version_without_query_data'] = static function () use ( $state, $lifecycle ): void {
	xfacets_true(  str_contains( $state, "const NOTICE_VERSION = 'search-analytics-v1-2026-08-20';" ), 'The disclosure version is not stable.' );
	xfacets_true(  str_contains( $state, "'notice_version'" ), 'The query-free state does not allow the disclosure version.' );
	xfacets_true(  str_contains( $state, "true === \$state['enabled'] && self::NOTICE_VERSION === \$state['notice_version']" ), 'A stale or missing disclosure version no longer makes enablement fail closed.' );
	xfacets_true(  str_contains( $lifecycle, "'notice_version'      => XFacets_Search_Analytics_State::NOTICE_VERSION" ), 'Successful enable does not persist the disclosure version.' );
};

$tests['merchant_copy_discloses_scope_risk_retention_and_separate_legal_duties'] = static function () use ( $vue ): void {
	foreach ( array(
		'first-page storefront search terms',
		'for up to 90 days',
		'Search terms can contain personal data',
		'no visitor identifier is stored',
		'This does not share data with other stores.',
		'required privacy notice and legal review',
		'Terms of Service',
		'Privacy Policy',
	) as $required_copy ) {
		xfacets_true(  str_contains( $vue, $required_copy ), 'Enable disclosure is missing: ' . $required_copy );
	}
	xfacets_true(  ! str_contains( $vue, 'shopper consent' ), 'The merchant action is incorrectly presented as shopper consent.' );
};

$tests['the_agreement_gate_states_who_must_accept_and_where'] = static function () use ( $vue, $dpa_copy, $dpa_tab ): void {
	// XFT-154 moved acceptance to the common DPA tab. Assert what the merchant is told there, and
	// that Zero Results still names the gate and links to it instead of accepting anything itself.
	foreach ( array(
		'A Data Processing Agreement is required',
		'An authorised representative must accept the current Data Processing Agreement in your wpxfacets.com account before a managed analytics feature it covers can be enabled for this store.',
		'The Data Processing Agreement has changed',
		'Accept it in the DPA tab before activating Search Analytics.',
	) as $required_copy ) {
		xfacets_true(  str_contains( $dpa_copy, $required_copy ), 'Agreement gate copy is missing: ' . $required_copy );
	}
	foreach ( array(
		'It does not turn on collection. An administrator activates each feature separately on Main.',
		'Product search, filtering and category order never depend on this agreement.',
	) as $required_copy ) {
		xfacets_true(  str_contains( $dpa_tab, $required_copy ), 'DPA tab copy is missing: ' . $required_copy );
	}
	xfacets_true(  str_contains( $vue, 'Accept the current Data Processing Agreement before activating collection.' ), 'The activation switch no longer explains the DPA gate.' );
	xfacets_true(  str_contains( $vue, "t( 'Open DPA tab' )" ), 'Zero Results no longer links to the DPA tab.' );
	xfacets_true(  ! str_contains( $vue, '.accept_url' ), 'Zero Results opens the acceptance page itself instead of the DPA tab.' );
};

$tests['dpa_copy_never_claims_what_the_accepted_version_covers'] = static function () use ( $dpa_copy, $dpa_tab ): void {
	// The published v1 covers Search Analytics only, and no gate checks which version covers Facet
	// Usage yet. The DPA status therefore must not be presented as Facet Usage eligibility.
	$copy = $dpa_copy . $dpa_tab;
	foreach ( array(
		'/Search Analytics (?:and|or) Facet Usage/i',
		'/Facet Usage (?:is|are) eligible/i',
		'/before facet usage can be enabled/i',
		'/keep facet usage available/i',
		'/One agreement covers/i',
		'/Not published/',
	) as $claim ) {
		xfacets_true(  1 !== preg_match( $claim, $copy ), 'DPA copy makes an unsupported claim: ' . $claim );
	}
	xfacets_true(  str_contains( $dpa_tab, 'The agreement text lists which features that version covers.' ), 'The DPA tab no longer defers coverage to the agreement text.' );
	// Popular Facets is local to the site: the agreement copy must not mention it at all.
	xfacets_true(  1 !== preg_match( '/facet usage|popular facets/i', $dpa_copy ), 'The DPA copy still presents the local Popular Facets feature as agreement-gated.' );
};

xfacets_run( $tests, 'Search Analytics legal-gate tests' );

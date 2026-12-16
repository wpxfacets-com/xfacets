<?php
/** Phase E.4 disclosure and activation-gate contract (behavioral PHP state + static legal copy). */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$GLOBALS['xf_legal_gate_options'] = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public string $code;
		public string $message;
		public function __construct( string $code = '', string $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_code(): string {
			return $this->code;
		}
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action(): void {}
}
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['xf_legal_gate_options'] )
			? $GLOBALS['xf_legal_gate_options'][ $name ]
			: $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $name, $value, $autoload = null ): bool {
		$GLOBALS['xf_legal_gate_options'][ $name ] = $value;
		return true;
	}
}

$root = dirname( __DIR__ );
require_once __DIR__ . '/lib/assertions.php';
require_once __DIR__ . '/lib/wp-sanitize-stubs.php';
require_once $root . '/includes/search-analytics/class-xfacets-search-analytics-state.php';
require_once $root . '/includes/admin/class-xfacets-admin-search-analytics.php';

$vue      = (string) file_get_contents( $root . '/assets/vue/src/apps/admin/elastic-server/ZeroResultsTab.vue' );
$dpa_copy = (string) file_get_contents( $root . '/assets/vue/src/apps/admin/elastic-server/dpa-status.js' );
$dpa_tab  = (string) file_get_contents( $root . '/assets/vue/src/apps/admin/elastic-server/DpaTab.vue' );

$tests = array();

$tests['enable_confirmation_and_notice_version_constants_are_stable'] = static function (): void {
	xfacets_same( 'enable_search_analytics_v1', XFacets_Admin_Search_Analytics::ENABLE_CONFIRMATION, 'The versioned enable confirmation changed.' );
	xfacets_same( 'search-analytics-v1-2026-08-20', XFacets_Search_Analytics_State::NOTICE_VERSION, 'The disclosure version is not stable.' );
};

$tests['state_fails_closed_without_matching_disclosure_version_and_rejects_query_fields'] = static function (): void {
	$state = new XFacets_Search_Analytics_State();

	// Missing disclosure version must keep analytics disabled even if enabled=true.
	$GLOBALS['xf_legal_gate_options'] = array();
	$saved = $state->update( array( 'enabled' => true, 'notice_version' => '' ) );
	xfacets_true( is_array( $saved ), 'Allowlisted state update succeeded.' );
	xfacets_false( $state->is_enabled(), 'Missing disclosure version must fail closed.' );

	// Stale disclosure version must also fail closed.
	$state->update( array( 'enabled' => true, 'notice_version' => 'search-analytics-v0-stale' ) );
	xfacets_false( $state->is_enabled(), 'Stale disclosure version must fail closed.' );

	// Exact current disclosure version enables analytics.
	$state->update( array( 'enabled' => true, 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION ) );
	xfacets_true( $state->is_enabled(), 'Current disclosure version enables analytics.' );

	// Unknown/query-like fields are rejected by the allowlist.
	$rejected = $state->update( array( 'search_term' => 'customer-query' ) );
	xfacets_true( $rejected instanceof WP_Error, 'Unknown state field must return WP_Error.' );
	xfacets_same( 'xfacets_search_analytics_unknown_state_field', $rejected->get_error_code(), 'Exact unknown-field error code required.' );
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
		xfacets_true( str_contains( $vue, $required_copy ), 'Enable disclosure is missing: ' . $required_copy );
	}
	xfacets_true( ! str_contains( $vue, 'shopper consent' ), 'The merchant action is incorrectly presented as shopper consent.' );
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
		xfacets_true( str_contains( $dpa_copy, $required_copy ), 'Agreement gate copy is missing: ' . $required_copy );
	}
	foreach ( array(
		'It does not turn on collection. An administrator activates each feature separately on Main.',
		'Product search, filtering and category order never depend on this agreement.',
	) as $required_copy ) {
		xfacets_true( str_contains( $dpa_tab, $required_copy ), 'DPA tab copy is missing: ' . $required_copy );
	}
	xfacets_true( str_contains( $vue, 'Accept the current Data Processing Agreement before activating collection.' ), 'The activation switch no longer explains the DPA gate.' );
	xfacets_true( str_contains( $vue, "t( 'Open DPA tab' )" ), 'Zero Results no longer links to the DPA tab.' );
	xfacets_true( ! str_contains( $vue, '.accept_url' ), 'Zero Results opens the acceptance page itself instead of the DPA tab.' );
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
		xfacets_true( 1 !== preg_match( $claim, $copy ), 'DPA copy makes an unsupported claim: ' . $claim );
	}
	xfacets_true( str_contains( $dpa_tab, 'The agreement text lists which features that version covers.' ), 'The DPA tab no longer defers coverage to the agreement text.' );
	// Popular Facets is local to the site: the agreement copy must not mention it at all.
	xfacets_true( 1 !== preg_match( '/facet usage|popular facets/i', $dpa_copy ), 'The DPA copy still presents the local Popular Facets feature as agreement-gated.' );
};

xfacets_run( $tests, 'Search Analytics legal-gate tests' );

<?php
/**
 * Focused Phase A tests for the search analytics event, privacy and local-state contract.
 *
 * Run under the project's php-wasm harness; see
 * work-documents-git/wpxfacets.com/ops/tools/README-php-wasm.md.
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

$GLOBALS['xfacets_test_options']     = array();
$GLOBALS['xfacets_test_filters']     = array();
$GLOBALS['xfacets_test_capabilities'] = array();

class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}

	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $text, $domain = null ) { return $text; }
function wp_unslash( $value ) { return stripslashes( (string) $value ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function get_locale() { return 'en_US'; }

function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['xfacets_test_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}

	return $value;
}

function current_user_can( $capability ) {
	return ! empty( $GLOBALS['xfacets_test_capabilities'][ $capability ] );
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['xfacets_test_options'] )
		? $GLOBALS['xfacets_test_options'][ $name ]
		: $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['xfacets_test_options'][ $name ] = $value;

	return true;
}

require_once dirname( __DIR__ ) . '/includes/search/xfacets-search-bar-language.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
// The assignment is read through the authoritative SQL barrier; bridge it to this file's option stubs.
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-candidate.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-delta.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-normalizer.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-scrubber.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-state.php';
require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-policy.php';

function xfacets_test_marker( int $suffix = 1 ): string {
	return sprintf( '123e4567-e89b-42d3-a456-%012d', $suffix );
}

function xfacets_test_candidate( array $overrides = array() ): XFacets_Search_Analytics_Candidate {
	$args = array_merge(
		array(
			'query'                  => 'winter jacket',
			'language'               => 'en_US',
			'event_id'               => xfacets_test_marker(),
			'page'                   => 1,
			'offset'                 => 0,
			'has_non_search_filters' => false,
			'has_search_facet'       => false,
			'rest_request'           => false,
		),
		$overrides
	);

	return new XFacets_Search_Analytics_Candidate(
		$args['query'],
		$args['language'],
		$args['event_id'],
		$args['page'],
		$args['offset'],
		$args['has_non_search_filters'],
		$args['has_search_facet'],
		$args['rest_request']
	);
}

function xfacets_test_main_assignment( bool $requires_sync = false ): array {
	return array(
		'schema_version'       => 1,
		'assignment_revision'  => 1,
		'cache_server_id'      => 516,
		'slot'                 => 1,
		'role'                 => 'main',
		'label'                => 'Main',
		'product_index'        => 'xfs-516-slot-1-products',
		'analytics_index'      => 'xfs-516-slot-1-products-search-analytics-v1',
		'analytics_eligible'   => true,
		'requires_full_sync'   => $requires_sync,
		'index_mode'           => 'language_partitions_v1',
		'committed_manifest_revision' => null,
	);
}

function xfacets_test_enable_managed_main(): void {
	$GLOBALS['xfacets_test_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_test_main_assignment();
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['state_is_disabled_without_creating_an_option'] = static function (): void {
	$GLOBALS['xfacets_test_options'] = array();
	$state = new XFacets_Search_Analytics_State();

	xfacets_same(  false, $state->is_enabled(), 'Analytics must be disabled by default.' );
	xfacets_same(  array(), $GLOBALS['xfacets_test_options'], 'A read must not create an option.' );
	xfacets_same(  90, $state->get()['retention_days'], 'The Phase A retention contract is fixed at 90 days.' );
};

$tests['state_fails_closed_without_the_current_disclosure_version'] = static function (): void {
	$GLOBALS['xfacets_test_options'] = array();
	$state = new XFacets_Search_Analytics_State();

	$state->update( array( 'enabled' => true ) );
	xfacets_same(  false, $state->is_enabled(), 'A legacy or manually enabled state without the current disclosure must stay disabled.' );

	$state->update( array( 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION ) );
	xfacets_same(  true, $state->is_enabled(), 'The current disclosure version must make an explicitly enabled state effective.' );
};

$tests['state_accepts_only_query_free_operational_fields'] = static function (): void {
	$GLOBALS['xfacets_test_options'] = array();
	$state = new XFacets_Search_Analytics_State();
	$saved = $state->update(
		array(
			'enabled'         => true,
			'enabled_at_gmt'  => '2026-08-18T10:11:12Z',
			'notice_version'  => XFacets_Search_Analytics_State::NOTICE_VERSION,
			'last_error_code' => 'TIMEOUT-1',
		)
	);

	xfacets_same(  true, $saved['enabled'], 'Explicit enablement must round-trip.' );
	xfacets_same(  'timeout-1', $saved['last_error_code'], 'Failure status must be a sanitized code.' );
	xfacets_same(  XFacets_Search_Analytics_State::FIELDS, array_keys( $saved ), 'State fields must match the allowlist exactly.' );

	$before = $GLOBALS['xfacets_test_options'];
	$error  = $state->update( array( 'query' => 'private@example.test' ) );
	xfacets_error(  $error, 'xfacets_search_analytics_unknown_state_field', 'A query-shaped state field must be rejected.' );
	xfacets_same(  $before, $GLOBALS['xfacets_test_options'], 'Rejected state must not mutate the option.' );
	xfacets_true(  false === strpos( var_export( $before, true ), 'private@example.test' ), 'A rejected query leaked into state.' );
};

$tests['policy_fails_closed_and_consumes_markers_request_locally'] = static function (): void {
	$GLOBALS['xfacets_test_options'] = array();
	$GLOBALS['xfacets_test_filters'] = array();
	$state  = new XFacets_Search_Analytics_State();
	$policy = new XFacets_Search_Analytics_Policy( $state );
	$valid  = xfacets_test_candidate();

	xfacets_error(  $policy->check( $valid ), 'xfacets_search_analytics_disabled', 'Disabled analytics must reject every candidate.' );
	$state->update( array( 'enabled' => true, 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION ) );
	xfacets_test_enable_managed_main();
	xfacets_error(  $policy->check( $valid ), 'xfacets_search_analytics_no_consent', 'Without WP Consent API or explicit opt-in consent, analytics must fail closed.' );

	$GLOBALS['xfacets_test_filters']['xfacets_search_analytics_visitor_consent'] = array(
		static fn() => true,
	);
	xfacets_same(  true, $policy->check( $valid ), 'A valid first-page storefront commit with visitor consent must be eligible.' );
	xfacets_same(  true, $policy->consume( $valid ), 'The first request-local marker consumption must pass.' );
	xfacets_error(  $policy->consume( $valid ), 'xfacets_search_analytics_duplicate_marker', 'The same request-local marker must not be consumed twice.' );
	$GLOBALS['xfacets_test_filters'] = array();
};

$tests['policy_rejects_non_commit_request_shapes'] = static function (): void {
	$GLOBALS['xfacets_test_options'] = array();
	$state = new XFacets_Search_Analytics_State();
	$state->update( array( 'enabled' => true, 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION ) );
	xfacets_test_enable_managed_main();

	$cases = array(
		'invalid_marker'      => xfacets_test_candidate( array( 'event_id' => 'not-a-uuid' ) ),
		'not_first_page'      => xfacets_test_candidate( array( 'page' => 2, 'offset' => 24 ) ),
		'active_search_facet' => xfacets_test_candidate( array( 'has_search_facet' => true ) ),
		'rest_request'        => xfacets_test_candidate( array( 'rest_request' => true ) ),
	);

	foreach ( $cases as $suffix => $candidate ) {
		$policy = new XFacets_Search_Analytics_Policy( $state );
		xfacets_error(  $policy->check( $candidate ), 'xfacets_search_analytics_' . $suffix, "{$suffix} must be rejected." );
	}

	$GLOBALS['xfacets_test_capabilities']['manage_woocommerce'] = true;
	$policy = new XFacets_Search_Analytics_Policy( $state );
	xfacets_error(  $policy->check( xfacets_test_candidate() ), 'xfacets_search_analytics_merchant_user', 'Merchant searches must be excluded.' );
	$GLOBALS['xfacets_test_capabilities'] = array();

	$GLOBALS['xfacets_test_filters']['xfacets_search_analytics_visitor_consent'] = array(
		static fn() => true,
	);
	$GLOBALS['xfacets_test_filters']['xfacets_search_analytics_should_record'] = array(
		static fn() => false,
	);
	$policy = new XFacets_Search_Analytics_Policy( $state );
	xfacets_error(  $policy->check( xfacets_test_candidate() ), 'xfacets_search_analytics_suppressed', 'The suppression filter must fail closed.' );
	$GLOBALS['xfacets_test_filters'] = array();
};

$tests['policy_requires_a_synced_managed_main_assignment'] = static function (): void {
	$GLOBALS['xfacets_test_options'] = array();
	$state = new XFacets_Search_Analytics_State();
	$state->update( array( 'enabled' => true, 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION ) );
	$policy = new XFacets_Search_Analytics_Policy( $state );
	xfacets_error(  $policy->check( xfacets_test_candidate() ), 'xfacets_search_analytics_managed_main_required', 'Analytics ran without a managed assignment.' );

	$GLOBALS['xfacets_test_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_test_main_assignment( true );
	xfacets_error(  $policy->check( xfacets_test_candidate() ), 'xfacets_search_analytics_managed_main_required', 'Analytics ran before the managed Main full sync completed.' );

	$secondary = xfacets_test_main_assignment();
	$secondary['slot'] = 2;
	$secondary['role'] = 'secondary';
	$secondary['label'] = 'Environment 2';
	$secondary['product_index'] = 'xfs-516-slot-2-products';
	$secondary['analytics_index'] = null;
	$secondary['analytics_eligible'] = false;
	$GLOBALS['xfacets_test_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = $secondary;
	xfacets_error(  $policy->check( xfacets_test_candidate() ), 'xfacets_search_analytics_managed_main_required', 'Analytics ran on a secondary managed slot.' );
};

$tests['normalizer_is_deterministic_and_preserves_display_text'] = static function (): void {
	$GLOBALS['xfacets_test_filters']['xfacets_search_bar_languages'] = array(
		static fn() => array( 'en_US', 'de_DE' ),
	);
	$normalizer = new XFacets_Search_Analytics_Normalizer();
	$first      = $normalizer->normalize( "  WiNTER\tJACKET  ", 'en-US', '2026-08-18' );
	$equivalent = $normalizer->normalize( 'winter jacket', 'en_US', '2026-08-18' );

	xfacets_true(  ! is_wp_error( $first ), 'A normal query must normalize.' );
	xfacets_same(  'WiNTER JACKET', $first['query_text'], 'Display text must preserve casing and normalized whitespace.' );
	xfacets_same(  'winter jacket', $first['query_norm'], 'Grouping text must use deterministic lowercase.' );
	xfacets_same(  $first['query_hash'], $equivalent['query_hash'], 'Equivalent casing must share a term hash.' );
	xfacets_same(  $first['document_id'], $equivalent['document_id'], 'Equivalent casing must share a daily document ID.' );
	xfacets_same(  hash( 'sha256', "2026-08-18\nen_US\nwinter jacket" ), $first['document_id'], 'The document ID contract must remain stable.' );
	xfacets_true( 
		$first['document_id'] !== $normalizer->normalize( 'winter jacket', 'en_US', '2026-08-19' )['document_id'],
		'A different UTC day must produce a different document ID.'
	);
	xfacets_true( 
		$first['document_id'] !== $normalizer->normalize( 'winter jacket', 'de_DE', '2026-08-18' )['document_id'],
		'A different resolved language must produce a different document ID.'
	);

	$cleaned = $normalizer->normalize( "shoe\u{200B}\n sale", 'en_US', '2026-08-18' );
	xfacets_same(  'shoe sale', $cleaned['query_norm'], 'Control and zero-width characters must be removed.' );

	$GLOBALS['xfacets_test_filters'] = array();
};

$tests['normalizer_enforces_boundaries_and_server_language'] = static function (): void {
	$normalizer = new XFacets_Search_Analytics_Normalizer();

	xfacets_error(  $normalizer->normalize( array( 'query' ), 'en_US', '2026-08-18' ), 'xfacets_search_analytics_invalid_query_type', 'Arrays must be rejected.' );
	xfacets_error(  $normalizer->normalize( true, 'en_US', '2026-08-18' ), 'xfacets_search_analytics_invalid_query_type', 'Booleans must be rejected.' );
	xfacets_error(  $normalizer->normalize( 'a', 'en_US', '2026-08-18' ), 'xfacets_search_analytics_invalid_query_length', 'One code point must be rejected.' );
	xfacets_error(  $normalizer->normalize( str_repeat( 'x', 101 ), 'en_US', '2026-08-18' ), 'xfacets_search_analytics_invalid_query_length', 'More than 100 code points must be rejected.' );
	xfacets_error(  $normalizer->normalize( 'valid term', 'en_US', '2026-02-31' ), 'xfacets_search_analytics_invalid_day', 'Invalid calendar days must be rejected.' );

	$resolved = $normalizer->normalize( 'valid term', 'attacker_language', '2026-08-18' );
	xfacets_same(  'en_US', $resolved['lang'], 'A request language outside the allowlist must resolve server-side.' );
};

$tests['normalizer_preserves_unicode_and_normalizes_nfc_when_available'] = static function (): void {
	$normalizer = new XFacets_Search_Analytics_Normalizer();
	$accented   = $normalizer->normalize( 'café', 'en_US', '2026-08-18' );
	xfacets_same(  'café', $accented['query_norm'], 'Meaningful accents must be preserved.' );

	$uppercase = $normalizer->normalize( 'ȚEST', 'en_US', '2026-08-18' );
	if ( function_exists( 'mb_strtolower' ) ) {
		xfacets_same(  'țest', $uppercase['query_norm'], 'Unicode uppercase must be lowered with mbstring.' );
	} else {
		xfacets_error(  $uppercase, 'xfacets_search_analytics_unicode_lowercase_unavailable', 'Reduced runtimes must fail closed for Unicode uppercase.' );
	}

	if ( class_exists( '\\Normalizer' ) ) {
		$composed   = $normalizer->normalize( "café", 'en_US', '2026-08-18' );
		$decomposed = $normalizer->normalize( "cafe\u{0301}", 'en_US', '2026-08-18' );
		xfacets_same(  $composed['document_id'], $decomposed['document_id'], 'NFC-equivalent terms must share a document ID.' );
	}
};

$tests['scrubber_rejects_obvious_pii_without_echoing_the_term'] = static function (): void {
	$scrubber = new XFacets_Search_Analytics_Scrubber();
	$fixtures = array(
		'email'               => 'contact private@example.test',
		'phone'               => 'call +40 721 123 456',
		'iban'                => 'RO49 AAAA 1B31 0075 9384 0000',
		'order_or_account'    => 'order #ABCD-1234',
		'long_digit_sequence' => '4111 1111 1111 1111',
		'address'             => 'Strada Lalelelor 12',
	);

	foreach ( $fixtures as $code => $query ) {
		$result = $scrubber->accept( $query );
		xfacets_error(  $result, 'xfacets_search_analytics_rejected_' . $code, "{$code} must be rejected." );
		xfacets_true(  false === strpos( $result->get_error_message(), $query ), "{$code} leaked through the error message." );
	}

	foreach ( array( 'iphone 15', 'gore tex jacket', 'streetwear shoes', 'model 1234', 'strada' ) as $query ) {
		xfacets_same(  true, $scrubber->accept( $query ), "A normal product query was rejected: {$query}" );
	}
};

$tests['delta_has_a_strict_allowlist_and_separates_zero_types'] = static function (): void {
	$normalizer = new XFacets_Search_Analytics_Normalizer();
	$term       = $normalizer->normalize( 'winter jacket', 'en_US', '2026-08-18' );
	$true_zero  = XFacets_Search_Analytics_Delta::from_normalized( $term, 0, 0 );
	$filtered   = XFacets_Search_Analytics_Delta::from_normalized( $term, 0, 7 );
	$success    = XFacets_Search_Analytics_Delta::from_normalized( $term, 4, 4 );

	$expected_fields = array(
		'day',
		'lang',
		'query_hash',
		'query_text',
		'query_norm',
		'search_count',
		'zero_result_count',
		'filtered_zero_result_count',
		'result_count_sum',
		'result_count_min',
		'result_count_max',
		'schema_version',
	);

	xfacets_same(  $expected_fields, array_keys( $true_zero->document() ), 'The ES delta allowlist must not drift.' );
	xfacets_same(  1, $true_zero->document()['zero_result_count'], 'Keyword zero must increment true zero.' );
	xfacets_same(  0, $true_zero->document()['filtered_zero_result_count'], 'Keyword zero must not increment filtered zero.' );
	xfacets_same(  0, $filtered->document()['zero_result_count'], 'Filtered zero must not increment true zero.' );
	xfacets_same(  1, $filtered->document()['filtered_zero_result_count'], 'Filtered zero must increment its own counter.' );
	xfacets_same(  4, $success->document()['result_count_sum'], 'Successful totals must populate the numeric delta.' );
	xfacets_same(  $term['document_id'], $success->document_id(), 'Delta ID must use the normalized daily aggregation key.' );
	xfacets_error( 
		XFacets_Search_Analytics_Delta::from_normalized( $term, 8, 7 ),
		'xfacets_search_analytics_invalid_result_counts',
		'Final hits cannot exceed the broader keyword scope.'
	);
};

$tests['models_and_server_rendered_form_exclude_prohibited_fields'] = static function (): void {
	$candidate_properties = array_map(
		static fn( ReflectionProperty $property ) => $property->getName(),
		( new ReflectionClass( XFacets_Search_Analytics_Candidate::class ) )->getProperties()
	);
	$serialized = implode( ' ', $candidate_properties );
	foreach ( array( 'user', 'session', 'ip', 'referrer', 'url', 'agent', 'payload', 'dsl' ) as $prohibited ) {
		xfacets_true(  false === strpos( $serialized, $prohibited ), "Candidate contains prohibited field: {$prohibited}" );
	}

	$shortcode_source = file_get_contents( dirname( __DIR__ ) . '/includes/xfacets-shortcode-functions.php' );
	xfacets_true( 
		false === strpos( $shortcode_source, XFacets_Search_Analytics_Candidate::MARKER_PARAM ),
		'The server-rendered/page-cached form must not contain an analytics marker.'
	);
};

xfacets_run( $tests, 'search analytics contract tests' );

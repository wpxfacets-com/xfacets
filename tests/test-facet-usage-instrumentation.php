<?php
/**
 * XFT-142 server side: category scope and collection eligibility against the shared X01–X16
 * fixtures, the signed context token, strict event parsing and preparation, the affirmative
 * server consent rule, and the events endpoint: stored before it answers 202, retryable on a
 * storage failure, bounded by the daily budget, and closed while collection is off.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
const DAY_IN_SECONDS    = 86400;
const HOUR_IN_SECONDS   = 3600;
const MINUTE_IN_SECONDS = 60;

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}

class WP_REST_Response {
	public array $headers = array();
	public function __construct( public $data = null, public int $status = 200 ) {}
	public function header( $name, $value ) { $this->headers[ $name ] = $value; }
}

/** Double of the local store: records what the endpoint asks of it. */
class XFacets_Facet_Usage_Store {
	public static bool $ready = true;
	public array $batches = array();
	public int $partial = 0;
	/** @var array<int, bool> Outcomes of the next writes; true once exhausted. */
	public array $outcomes = array();
	public static function ready(): bool { return self::$ready; }
	public function record( array $events, int $now, string $secret ) {
		if ( false === ( array_shift( $this->outcomes ) ?? true ) ) {
			return new WP_Error( 'xfacets_facet_usage_write_failed' );
		}
		$this->batches[] = $events;
		return array( 'visits' => 0, 'uses' => 0, 'duplicates' => 0 );
	}
	public function flag_partial( int $now ): void { ++$this->partial; }
}

final class XF_Request {
	public function __construct( private string $body ) {}
	public function get_body() { return $this->body; }
}

$GLOBALS['xf_transients'] = array();
$GLOBALS['xf_filters']    = array();
$GLOBALS['xf_options']    = array();
$GLOBALS['xf_home']       = 'https://shop.test';

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $text ) { return $text; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function add_action() {}
function apply_filters( $hook, $value ) { return array_key_exists( $hook, $GLOBALS['xf_filters'] ) ? $GLOBALS['xf_filters'][ $hook ] : $value; }
function get_option( $name, $default = false ) { return 'home' === $name ? $GLOBALS['xf_home'] : ( $GLOBALS['xf_options'][ $name ] ?? $default ); }
// A multilingual plugin rewrites home_url() per language; the activation must not follow it.
function home_url( $path = '' ) { return $GLOBALS['xf_home'] . '/de/'; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_salt( $scheme = 'auth' ) { return 'synthetic-salt'; }
function wp_using_ext_object_cache() { return false; }
function get_transient( $key ) { return $GLOBALS['xf_transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['xf_transients'][ $key ] = $value; return true; }

require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-revision.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-scope.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-context.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-state.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-rest-facet-usage-controller.php';
require_once __DIR__ . '/lib/assertions.php';

const XFACETS_USAGE_FIXTURES_SHA256 = '238992a459f09260fd61067ea4f2c847319b1a6366b697b7c63d3713a7842966';
const XF_SECRET = 'synthetic-secret-for-tests';
const XF_NOW    = 1790596800; // 2026-09-28T12:00:00Z

function xf_fixtures(): array {
	$raw = (string) file_get_contents( __DIR__ . '/fixtures/facet-usage-v1.json' );
	if ( XFACETS_USAGE_FIXTURES_SHA256 !== hash( 'sha256', $raw ) ) {
		throw new RuntimeException( 'The facet-usage fixtures differ from the XFT-140 source of truth.' );
	}

	return json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
}

/** Replace `{rev:<form>}` with the PHP revision of that fixture form. */
function xf_expand( $value, array $site ) {
	$json = (string) json_encode( $value );
	$json = (string) preg_replace_callback(
		'/\{rev:(\d+)\}/',
		static fn( $m ) => XFacets_Facet_Usage_Revision::revision( $site['forms'][ $m[1] ]['facets'] ),
		$json
	);

	return json_decode( $json, true );
}

/** Scope and collection of one fixture request, through the production resolvers. */
function xf_resolve( array $case, array $fixtures ): array {
	$site    = array_replace( $fixtures['site'], array( 'managed_main' => true, 'collection_enabled' => true ), $case['site'] ?? array() );
	$request = array_replace( array( 'selected' => array(), 'form_ids' => array( 84 ) ), $case['request'] );
	$rows    = static fn( int $form_id ): array => $site['forms'][ (string) $form_id ]['facets'];
	$term    = static fn( string $slug, string $language ): int => (int) ( $site['terms'][ $slug . '@' . $language ] ?? 0 );
	$scope   = static fn(): array => XFacets_Facet_Scope::resolve(
		array(
			'language'    => $request['language'],
			'search_mode' => ! empty( $request['search_mode'] ),
			'form_ids'    => $request['form_ids'],
			'selected'    => $request['selected'],
		),
		$rows,
		$term
	);
	$gates = array(
		'managed_main' => (bool) $site['managed_main'],
		'enabled'      => (bool) $site['collection_enabled'],
		'manager'      => ! empty( $request['user_can_manage_woocommerce'] ),
		'synthetic'    => XFacets_Facet_Usage_Context::is_synthetic( (string) ( $request['user_agent'] ?? '' ), ! empty( $request['synthetic'] ) ),
	);

	return array(
		'scope'      => $scope(),
		'collection' => XFacets_Facet_Usage_Context::resolve(
			$gates,
			$scope,
			(int) $site['default_form_id'],
			static fn( int $form_id ): string => XFacets_Facet_Usage_Revision::revision( $rows( $form_id ) )
		),
	);
}

function xf_context(): array {
	return array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21, 'revision' => '8fb9d8f3f7ec4dc8' );
}

$tests = array();

$tests['x01_x16_scope_and_collection_match_the_fixtures'] = static function (): void {
	$fixtures = xf_fixtures();
	xfacets_count( 16, $fixtures['resolver'], 'The X fixture set changed size.' );
	foreach ( $fixtures['resolver'] as $case ) {
		xfacets_same( xf_expand( $case['expect'], $fixtures['site'] ), xf_resolve( $case, $fixtures ), $case['id'] );
	}
};

$tests['scope_is_computed_only_after_every_visitor_gate'] = static function (): void {
	$calls = 0;
	$scope = static function () use ( &$calls ): array {
		$calls++;
		return array( 'scope' => array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 ) );
	};
	$revision = static fn(): string => 'abcdefabcdefabcd';
	foreach ( array(
		'not_managed_main'   => array( 'managed_main' => false ),
		'disabled'           => array( 'managed_main' => true, 'enabled' => false ),
		'excluded_manager'   => array( 'managed_main' => true, 'enabled' => true, 'manager' => true, 'synthetic' => false ),
		'excluded_synthetic' => array( 'managed_main' => true, 'enabled' => true, 'manager' => false, 'synthetic' => true ),
	) as $reason => $gates ) {
		xfacets_same( array( 'ineligible' => $reason ), XFacets_Facet_Usage_Context::resolve( $gates, $scope, 84, $revision ), $reason );
	}
	xfacets_same( 0, $calls, 'A failed gate must not resolve the category.' );
	xfacets_same( array( 'ineligible' => 'excluded_manager' ), XFacets_Facet_Usage_Context::resolve( array( 'managed_main' => true, 'enabled' => true ), $scope, 84, $revision ), 'A missing visitor gate must fail closed.' );
};

$tests['synthetic_agents_and_marker'] = static function (): void {
	foreach ( array( 'Googlebot/2.1', 'Mozilla/5.0 HeadlessChrome/140', 'Chrome-Lighthouse', 'Pingdom.com_bot', 'UptimeRobot/2.0', 'AhrefsBot spider' ) as $agent ) {
		xfacets_true( XFacets_Facet_Usage_Context::is_synthetic( $agent, false ), $agent );
	}
	xfacets_false( XFacets_Facet_Usage_Context::is_synthetic( 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140 Safari/537.36', false ), 'A normal browser is synthetic.' );
	xfacets_true( XFacets_Facet_Usage_Context::is_synthetic( 'Mozilla/5.0', true ), 'The xfacets_synthetic marker is ignored.' );
};

$tests['a_valid_page_without_a_fixed_category_is_the_no_cat_context'] = static function (): void {
	$fixtures = xf_fixtures();
	$site     = $fixtures['site'];
	$rows     = static fn( int $form_id ): array => $site['forms'][ (string) $form_id ]['facets'];
	$term     = static fn( string $slug, string $language ): int => (int) ( $site['terms'][ $slug . '@' . $language ] ?? 0 );
	$base     = array( 'language' => 'en', 'search_mode' => false, 'form_ids' => array( 84 ), 'selected' => array() );
	$visible  = static function ( int $form_id ) use ( $rows ): array {
		return array_map( static fn( array $row ): array => 'product_cat' === $row['source_value'] ? array( 'show_when' => 'always' ) + $row : $row, $rows( $form_id ) );
	};
	$none     = static function ( int $form_id ) use ( $rows ): array {
		return array_values( array_filter( $rows( $form_id ), static fn( array $row ): bool => 'product_cat' !== $row['source_value'] ) );
	};
	$no_cat   = static fn( string $lang ): array => array( 'scope' => array( 'lang' => $lang, 'form_id' => 84, 'category_id' => 0 ) );
	$usage    = static fn( array $request, callable $form_rows = null ) => XFacets_Facet_Scope::resolve_for_usage( $request, $form_rows ?? $rows, $term );

	// The global store page: nothing selected in the hidden category facet.
	xfacets_same( $no_cat( 'en' ), $usage( $base ), 'The unpinned English page has no context.' );
	xfacets_same( $no_cat( 'de' ), $usage( array( 'language' => 'de' ) + $base ), 'The unpinned German page shares a context with English.' );
	xfacets_same( $no_cat( 'en' ), $usage( array( 'selected' => array( 'brand' => array( 'apple', 'samsung' ), 'storage' => array( '256-gb' ) ) ) + $base ), 'Other filters changed the context.' );
	// A form without a category facet, or with one the shopper controls.
	xfacets_same( $no_cat( 'en' ), $usage( $base, $none ), 'A form without a category facet has no context.' );
	xfacets_same( $no_cat( 'en' ), $usage( array( 'selected' => array( 'cat' => array( 'phones' ) ) ) + $base, $visible ), 'A visitor-controlled category became a fixed category.' );
	// An exact pinned category stays its own context.
	$pinned = $usage( array( 'selected' => array( 'cat' => array( 'phones' ) ) ) + $base );
	xfacets_true( isset( $pinned['scope'] ) && 0 < $pinned['scope']['category_id'], 'A pinned category became No cat.' );
	xfacets_same( XFacets_Facet_Scope::resolve( array( 'selected' => array( 'cat' => array( 'phones' ) ) ) + $base, $rows, $term ), $pinned, 'The usage scope of a pinned page differs from its category scope.' );

	// Never a way around an invalid request: these stay without any context.
	foreach ( array(
		'search_mode'              => array( 'search_mode' => true ) + $base,
		'no_language'              => array( 'language' => '' ) + $base,
		'ambiguous_form'           => array( 'form_ids' => array( 84, 85 ) ) + $base,
		'unknown_category'         => array( 'selected' => array( 'cat' => array( 'no-such-category' ) ) ) + $base,
		'multiple_categories'      => array( 'selected' => array( 'cat' => array( 'phones', 'clothes' ) ) ) + $base,
		'category_excluded_values' => array( 'selected' => array( 'cat_excluded' => array( 'phones' ) ) ) + $base,
	) as $reason => $request ) {
		xfacets_same( array( 'unscoped' => $reason ), $usage( $request ), $reason . ' was counted as No cat.' );
	}
	// And the category-order scope is untouched: an unpinned page still has none.
	xfacets_same( array( 'unscoped' => 'no_category' ), XFacets_Facet_Scope::resolve( $base, $rows, $term ), 'The category-order resolver now scopes an unpinned page.' );

	// The collection gates still apply to it: default form only, switch on, no manager, no bot.
	$gates   = array( 'managed_main' => true, 'enabled' => true, 'manager' => false, 'synthetic' => false );
	$resolve = static fn( array $g, int $default ) => XFacets_Facet_Usage_Context::resolve( $g, static fn() => $usage( $base ), $default, static fn( int $form_id ): string => XFacets_Facet_Usage_Revision::revision( $rows( $form_id ) ) );
	xfacets_same( array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 0 ), array_diff_key( $resolve( $gates, 84 )['context'], array( 'revision' => 1 ) ), 'The No cat context is not collected.' );
	xfacets_same( array( 'ineligible' => 'refinement_form_unresolved' ), $resolve( $gates, 99 ), 'No cat bypassed the default-form limit.' );
	xfacets_same( array( 'ineligible' => 'disabled' ), $resolve( array( 'enabled' => false ) + $gates, 84 ), 'No cat collects while the switch is off.' );
	xfacets_same( array( 'ineligible' => 'excluded_manager' ), $resolve( array( 'manager' => true ) + $gates, 84 ), 'No cat counts managers.' );
	xfacets_same( array( 'ineligible' => 'excluded_synthetic' ), $resolve( array( 'synthetic' => true ) + $gates, 84 ), 'No cat counts bots.' );

	// Its token is signed like any other, and only the signature vouches for category 0.
	$context = array_replace( xf_context(), array( 'category_id' => 0 ) );
	$token   = XFacets_Facet_Usage_Context::issue( $context, XF_NOW, XF_SECRET );
	xfacets_same( $context, XFacets_Facet_Usage_Context::verify( $token, XF_NOW, XF_SECRET ), 'A No cat token does not verify.' );
	$forged = str_replace( '|84|21|', '|84|0|', XFacets_Facet_Usage_Context::issue( xf_context(), XF_NOW, XF_SECRET ) );
	xfacets_true( XFacets_Facet_Usage_Context::verify( $forged, XF_NOW, XF_SECRET ) instanceof WP_Error, 'A category token was rewritten into a No cat token.' );
	xfacets_true( XFacets_Facet_Usage_Context::verify( str_replace( '|84|0|', '|84|00|', $token ), XF_NOW, XF_SECRET ) instanceof WP_Error, 'A padded category 0 was accepted.' );
};

$tests['token_round_trip_is_visitor_independent'] = static function (): void {
	$token = XFacets_Facet_Usage_Context::issue( xf_context(), XF_NOW, XF_SECRET );
	xfacets_same( 1, preg_match( '/^v1\|en\|84\|21\|8fb9d8f3f7ec4dc8\|2026-09-28\|[a-f0-9]{64}$/D', $token ), 'Unexpected token shape: ' . $token );
	xfacets_same( $token, XFacets_Facet_Usage_Context::issue( xf_context(), XF_NOW + 3600, XF_SECRET ), 'The same context and UTC day must give every visitor the same token.' );
	xfacets_same( xf_context(), XFacets_Facet_Usage_Context::verify( $token, XF_NOW, XF_SECRET ), 'A fresh token does not verify.' );
	xfacets_same( 'en|84|21|8fb9d8f3f7ec4dc8', XFacets_Facet_Usage_Context::key( xf_context() ), 'Wrong context key.' );
};

$tests['token_rejects_tampering_age_and_malformed_input'] = static function (): void {
	$token = XFacets_Facet_Usage_Context::issue( xf_context(), XF_NOW, XF_SECRET );
	$parts = explode( '|', $token );
	$tamper = static function ( int $index, string $value ) use ( $parts ): string {
		$copy           = $parts;
		$copy[ $index ] = $value;
		return implode( '|', $copy );
	};
	$invalid = array(
		'another category' => $tamper( 3, '24' ),
		'another form'     => $tamper( 2, '85' ),
		'another language' => $tamper( 1, 'de' ),
		'another revision' => $tamper( 4, 'ffffffffffffffff' ),
		'another day'      => $tamper( 5, '2026-09-29' ),
		'forged signature' => $tamper( 6, str_repeat( 'a', 64 ) ),
		'version'          => $tamper( 0, 'v2' ),
		'leading zero'     => $tamper( 2, '084' ),
		'extra field'      => $token . '|x',
		'not a string'     => array( $token ),
		'too long'         => str_repeat( 'a', 201 ),
		'impossible date'  => $tamper( 5, '2026-02-30' ),
	);
	foreach ( $invalid as $label => $candidate ) {
		xfacets_true( XFacets_Facet_Usage_Context::verify( $candidate, XF_NOW, XF_SECRET ) instanceof WP_Error, $label . ' verified.' );
	}
	xfacets_true( XFacets_Facet_Usage_Context::verify( $token, XF_NOW, 'another-site' ) instanceof WP_Error, 'Another site secret verified.' );

	$issued = XF_NOW;
	xfacets_same( xf_context(), XFacets_Facet_Usage_Context::verify( $token, $issued + 6 * DAY_IN_SECONDS, XF_SECRET ), 'Day 6 must still verify.' );
	xfacets_same( 'xfacets_facet_usage_expired_token', XFacets_Facet_Usage_Context::verify( $token, $issued + 7 * DAY_IN_SECONDS, XF_SECRET )->get_error_code(), 'Day 7 must be expired.' );
	xfacets_same( 'xfacets_facet_usage_expired_token', XFacets_Facet_Usage_Context::verify( $token, $issued - DAY_IN_SECONDS, XF_SECRET )->get_error_code(), 'A future token verified.' );
};

$tests['event_parsing_is_strict'] = static function (): void {
	$key   = str_repeat( 'ab', 16 );
	$visit = array( 'type' => 'visit', 'key' => $key, 'token' => 't' );
	$use   = array( 'type' => 'use', 'key' => $key, 'token' => 't', 'facet_id' => 111 );
	xfacets_same( array( $visit, $use ), XFacets_REST_Facet_Usage_Controller::parse_events( json_encode( array( 'events' => array( $visit, $use ) ) ) ), 'A valid batch was rejected.' );

	$bodies = array(
		'empty body'        => '',
		'not json'          => '{events',
		'list root'         => json_encode( array( $visit ) ),
		'extra root field'  => json_encode( array( 'events' => array( $visit ), 'url' => 'https://shop.test/?q=x' ) ),
		'no events'         => json_encode( array( 'events' => array() ) ),
		'21 events'         => json_encode( array( 'events' => array_fill( 0, 21, $visit ) ) ),
		'object events'     => json_encode( array( 'events' => array( 'a' => $visit ) ) ),
		'unknown type'      => json_encode( array( 'events' => array( array( 'type' => 'view' ) + $visit ) ) ),
		'visit facet'       => json_encode( array( 'events' => array( $visit + array( 'facet_id' => 1 ) ) ) ),
		'use without facet' => json_encode( array( 'events' => array( array( 'type' => 'use' ) + $visit ) ) ),
		'value field'       => json_encode( array( 'events' => array( $use + array( 'value' => 'apple' ) ) ) ),
		'short key'         => json_encode( array( 'events' => array( array( 'key' => 'abc' ) + $visit ) ) ),
		'upper-case key'    => json_encode( array( 'events' => array( array( 'key' => strtoupper( $key ) ) + $visit ) ) ),
		'string facet'      => json_encode( array( 'events' => array( array( 'facet_id' => '111' ) + $use ) ) ),
		'zero facet'        => json_encode( array( 'events' => array( array( 'facet_id' => 0 ) + $use ) ) ),
		'float facet'       => '{"events":[{"type":"use","key":"' . $key . '","token":"t","facet_id":1.5}]}',
		'array token'       => json_encode( array( 'events' => array( array( 'token' => array( 't' ) ) + $visit ) ) ),
		'long token'        => json_encode( array( 'events' => array( array( 'token' => str_repeat( 't', 201 ) ) + $visit ) ) ),
		'oversized body'    => json_encode( array( 'events' => array( $visit ) ) ) . str_repeat( ' ', 8192 ),
		'deep nesting'      => json_encode( array( 'events' => array( array( 'token' => array( array( 't' ) ) ) + $visit ) ) ),
	);
	foreach ( $bodies as $label => $body ) {
		xfacets_true( XFacets_REST_Facet_Usage_Controller::parse_events( $body ) instanceof WP_Error, $label . ' was accepted.' );
	}
};

$tests['prepared_events_carry_only_the_signed_context'] = static function (): void {
	$token   = XFacets_Facet_Usage_Context::issue( xf_context(), XF_NOW, XF_SECRET );
	$stale   = XFacets_Facet_Usage_Context::issue( array( 'revision' => 'ffffffffffffffff' ) + xf_context(), XF_NOW, XF_SECRET );
	$key     = str_repeat( 'cd', 16 );
	$checks  = 0;
	$current = static function ( array $context ) use ( &$checks ) {
		$checks++;
		return '8fb9d8f3f7ec4dc8' === $context['revision'] ? array( 111, 167, 169, 170, 171, 172, 193, 194 ) : new WP_Error( 'xfacets_facet_usage_stale_revision' );
	};
	$events = array(
		array( 'type' => 'visit', 'key' => $key, 'token' => $token ),
		array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => 111 ),
		array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => 181 ), // the category facet
		array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => 168 ), // the Search facet
		array( 'type' => 'visit', 'key' => $key, 'token' => $stale ),
		array( 'type' => 'visit', 'key' => $key, 'token' => 'forged' ),
	);
	$base = array( 'key' => $key, 'lang' => 'en', 'form_id' => 84, 'category_id' => 21, 'revision' => '8fb9d8f3f7ec4dc8' );
	xfacets_same(
		array(
			array( 'type' => 'visit' ) + $base + array( 'available_facet_ids' => array( 111, 167, 169, 170, 171, 172, 193, 194 ) ),
			array( 'type' => 'use' ) + $base + array( 'available_facet_ids' => array( 111, 167, 169, 170, 171, 172, 193, 194 ), 'facet_id' => 111 ),
		),
		XFacets_REST_Facet_Usage_Controller::prepare_events( $events, XF_NOW, XF_SECRET, $current ),
		'Wrong store events.'
	);
	xfacets_same( 2, $checks, 'Each distinct valid token must be checked against the configuration once.' );
};

/** Collection enabled for https://shop.test, a storefront visitor, an empty budget. */
function xf_endpoint_reset(): void {
	$GLOBALS['xf_transients'] = array();
	$GLOBALS['xf_filters']    = array();
	$GLOBALS['xf_home']       = 'https://shop.test';
	$GLOBALS['xf_options']    = array(
		XFacets_Facet_Usage_State::OPTION_NAME => array(
			'enabled'        => true,
			'schema_version' => XFacets_Facet_Usage_State::SCHEMA_VERSION,
			'notice_version' => XFacets_Facet_Usage_State::NOTICE_VERSION,
			'origin'         => 'shop.test',
			'enabled_at_gmt' => '2026-09-27T00:00:00Z',
		),
	);
	XFacets_Facet_Usage_Store::$ready = true;
	$_SERVER['HTTP_USER_AGENT']       = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/130.0';
	$_SERVER['REMOTE_ADDR']           = '203.0.113.9';
	unset( $_REQUEST['xfacets_synthetic'], $_COOKIE['xfacets_synthetic'] );
}

function xf_endpoint_body(): string {
	$token = XFacets_Facet_Usage_Context::issue( xf_context(), XF_NOW, XFacets_Facet_Usage_Context::secret() );
	$key   = str_repeat( 'cd', 16 );

	return (string) json_encode(
		array(
			'events' => array(
				array( 'type' => 'visit', 'key' => $key, 'token' => $token ),
				array( 'type' => 'use', 'key' => $key, 'token' => $token, 'facet_id' => 111 ),
			),
		)
	);
}

/** The controller with its "current revision" lookup answered by the signed fixture context. */
function xf_endpoint( XFacets_Facet_Usage_Store $store, int $now = XF_NOW ): XFacets_REST_Facet_Usage_Controller {
	return new XFacets_REST_Facet_Usage_Controller( $store, static fn(): int => $now, static fn( array $context ) => array( 111, 167 ) );
}

$tests['an_accepted_batch_is_stored_before_the_202'] = static function (): void {
	xf_endpoint_reset();
	$store    = new XFacets_Facet_Usage_Store();
	$response = xf_endpoint( $store )->handle_request( new XF_Request( xf_endpoint_body() ) );

	xfacets_same( 202, $response->status, 'A valid batch was not accepted.' );
	xfacets_same( array( 'accepted' => 2 ), $response->data, 'The acknowledgement does not count the stored events.' );
	xfacets_same( 1, count( $store->batches ), 'The batch was not written during the request.' );
	xfacets_same( array( 'visit', 'use' ), array_column( $store->batches[0], 'type' ), 'The stored events differ from the accepted ones.' );
	xfacets_same( 0, $store->partial, 'A complete write flagged the day partial.' );
};

$tests['a_storage_failure_is_retryable_and_never_acknowledged'] = static function (): void {
	xf_endpoint_reset();
	$store           = new XFacets_Facet_Usage_Store();
	$store->outcomes = array( false );
	$endpoint        = xf_endpoint( $store );
	$failed          = $endpoint->handle_request( new XF_Request( xf_endpoint_body() ) );

	xfacets_same( 503, $failed->status, 'A failed write was acknowledged.' );
	xfacets_same( array( 'code' => 'facet_usage_storage_unavailable' ), $failed->data, 'The failure code is not stable.' );
	xfacets_same( '30', $failed->headers['Retry-After'] ?? null, 'The failure does not ask for a retry.' );
	xfacets_same( array(), $store->batches, 'A failed write left a stored batch.' );
	xfacets_same( 1, $store->partial, 'A failed write did not flag the day partial.' );

	// The browser keeps the identical batch and sends it again.
	$retried = $endpoint->handle_request( new XF_Request( xf_endpoint_body() ) );
	xfacets_same( 202, $retried->status, 'The retry was not accepted.' );
	xfacets_same( 1, count( $store->batches ), 'The retry was not stored exactly once.' );
};

$tests['the_daily_budget_is_site_wide_counts_events_and_flags_the_day'] = static function (): void {
	xf_endpoint_reset();
	$GLOBALS['xf_transients']['xfacets_fu_daily_20260928'] = XFacets_REST_Facet_Usage_Controller::DAILY_EVENT_LIMIT - 3;
	$store   = new XFacets_Facet_Usage_Store();
	$dropped = xf_endpoint( $store )->handle_request( new XF_Request( xf_endpoint_body() . ' ' ) );
	xfacets_same( 202, $dropped->status, 'A batch within the body limit must not look like a browser error.' );

	$GLOBALS['xf_transients']['xfacets_fu_daily_20260928'] = XFacets_REST_Facet_Usage_Controller::DAILY_EVENT_LIMIT - 1;
	$over = xf_endpoint( $store )->handle_request( new XF_Request( xf_endpoint_body() ) );
	xfacets_same( array( 'accepted' => 0 ), $over->data, 'A batch over the daily budget was acknowledged as stored.' );
	xfacets_same( 1, count( $store->batches ), 'A batch over the daily budget was stored.' );
	xfacets_same( 1, $store->partial, 'A dropped batch did not flag the day partial.' );

	$tomorrow = xf_endpoint( $store, XF_NOW + DAY_IN_SECONDS )->handle_request( new XF_Request( (string) json_encode( array( 'events' => array( array( 'type' => 'visit', 'key' => str_repeat( 'ab', 16 ), 'token' => XFacets_Facet_Usage_Context::issue( xf_context(), XF_NOW, XFacets_Facet_Usage_Context::secret() ) ) ) ) ) ) );
	xfacets_same( array( 'accepted' => 1 ), $tomorrow->data, 'The next UTC day did not get a fresh budget.' );
	xfacets_not_contains( str_repeat( 'cd', 16 ), (string) json_encode( $GLOBALS['xf_transients'] ), 'The budget or rate limit stored a session value.' );
};

$tests['a_closed_site_refuses_before_any_counter_or_write'] = static function (): void {
	$body  = '';
	$cases = array(
		'collection off'       => static function (): void { $GLOBALS['xf_options'] = array(); },
		'tables missing'       => static function (): void { XFacets_Facet_Usage_Store::$ready = false; },
		'copied database'      => static function (): void { $GLOBALS['xf_home'] = 'https://staging.shop.test'; },
		'subdirectory copy'    => static function (): void { $GLOBALS['xf_home'] = 'https://shop.test/copy'; },
		'old notice'           => static function (): void { $GLOBALS['xf_options'][ XFacets_Facet_Usage_State::OPTION_NAME ]['notice_version'] = 'older'; },
		'managed-era state'    => static function (): void { $GLOBALS['xf_options'][ XFacets_Facet_Usage_State::OPTION_NAME ]['schema_version'] = 1; },
		'identified bot'       => static function (): void { $_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1'; },
		'a site server-side veto' => static function (): void { $GLOBALS['xf_filters']['xfacets_facet_usage_server_consent'] = false; },
	);
	foreach ( $cases as $label => $close ) {
		xf_endpoint_reset();
		$body = xf_endpoint_body();
		$close();
		$store    = new XFacets_Facet_Usage_Store();
		$response = xf_endpoint( $store )->handle_request( new XF_Request( $body ) );
		xfacets_same( 403, $response->status, $label . ' was not refused.' );
		xfacets_same( array(), $store->batches, $label . ' stored events.' );
		xfacets_same( array(), $GLOBALS['xf_transients'], $label . ' spent a rate limit or budget counter.' );
	}
	xf_endpoint_reset();
	xfacets_same( 413, xf_endpoint( new XFacets_Facet_Usage_Store() )->handle_request( new XF_Request( str_repeat( 'x', 8193 ) ) )->status, 'An oversized body was read.' );
	xfacets_same( 400, xf_endpoint( new XFacets_Facet_Usage_Store() )->handle_request( new XF_Request( '{"events":[]}' ) )->status, 'An empty batch was accepted.' );
};

$tests['the_server_refuses_only_what_a_consent_integration_refuses'] = static function (): void {
	// No consent tool at all: the merchant's switch is enough; the server refuses nobody.
	xfacets_same( true, XFacets_Facet_Usage_Context::integration_allows( false, null ), 'A site without any consent tool was closed.' );
	// With the WP Consent API, its own statistics answer is the answer, by its own policy:
	// true without a configured consent type and in an opt-out region without a choice.
	xfacets_same( true, XFacets_Facet_Usage_Context::integration_allows( true, true ), 'The API allowed and the server refused.' );
	foreach ( array( 'the API refuses' => false, 'no answer' => null, 'a truthy non-boolean' => 1, 'a string' => 'allow' ) as $label => $native ) {
		xfacets_same( false, XFacets_Facet_Usage_Context::integration_allows( true, $native ), $label . ' was treated as permission.' );
	}

	// A site with another consent tool vetoes on the server with the filter; nothing else does.
	xf_endpoint_reset();
	xfacets_same( true, XFacets_Facet_Usage_Context::server_consent(), 'No API and no filter must not refuse.' );
	$GLOBALS['xf_filters']['xfacets_facet_usage_server_consent'] = false;
	xfacets_same( false, XFacets_Facet_Usage_Context::server_consent(), 'The site filter could not refuse.' );
	$GLOBALS['xf_filters']['xfacets_facet_usage_server_consent'] = true;
	xfacets_same( true, XFacets_Facet_Usage_Context::server_consent(), 'The site filter refused although it allowed.' );

	// Mixed: both are vetoes. The combination the endpoint applies is "native and not vetoed".
	$combine = static function ( bool $api, $native, $filter ): bool {
		$consent = XFacets_Facet_Usage_Context::integration_allows( $api, $native );
		return $consent && false !== ( null === $filter ? $consent : $filter );
	};
	xfacets_same( false, $combine( true, true, false ), 'The API allowed, the site refused, and the visitor was counted.' );
	xfacets_same( false, $combine( true, false, true ), 'A site filter turned a refusal of the API into permission.' );
	xfacets_same( false, $combine( true, false, null ), 'A refusal of the API was ignored.' );
	xfacets_same( true, $combine( true, true, true ), 'Both allowed and the visitor was refused.' );
	xfacets_same( true, $combine( false, null, null ), 'No integration at all refused.' );
	$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-context.php' );
	xfacets_contains( "return \$consent && false !== apply_filters( 'xfacets_facet_usage_server_consent', \$consent );", $source, 'server_consent() no longer combines the native policy with the site veto.' );
};

$tests['activation_belongs_to_one_site_address'] = static function (): void {
	xf_endpoint_reset();
	$state = new XFacets_Facet_Usage_State();
	xfacets_same( true, $state->is_enabled(), 'The enabling address is off.' );
	xfacets_same( false, $state->is_foreign_origin(), 'The enabling address looks foreign.' );
	foreach ( array( 'http://shop.test' => true, 'https://SHOP.test/' => true, 'https://shop.test:8443' => false, 'https://www.shop.test' => false, 'https://shop.test/de' => false ) as $home => $same ) {
		$GLOBALS['xf_home'] = $home;
		xfacets_same( $same, $state->is_enabled(), $home . ': wrong activation scope.' );
		xfacets_same( ! $same, $state->is_foreign_origin(), $home . ': wrong copy detection.' );
	}
};

xfacets_run( $tests, 'Facet usage instrumentation' );

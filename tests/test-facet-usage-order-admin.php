<?php
/**
 * XFT-144 admin endpoints: authorization, strict input, scope validation, Apply computed from
 * the server-side report (never from the browser), local pin/restore without any collected data,
 * conflicts and the bounded override list. Synthetic data only.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

final class WP_Term {
	public function __construct( public int $term_id, public string $name ) {}
}

final class XF_Admin_Response extends RuntimeException {
	public function __construct( public bool $success, public array $data, public int $status ) { parent::__construct( 'response' ); }
}

$GLOBALS['xf_can']     = true;
$GLOBALS['xf_nonce']   = true;
$GLOBALS['xf_options'] = array();
$GLOBALS['xf_meta']    = array();
$GLOBALS['xf_reads']   = array();
$GLOBALS['xf_forms']   = array();
$GLOBALS['xf_terms']   = array( 21 => array( 'Phones', 'en' ), 24 => array( 'Clothes', 'en' ), 88 => array( 'Smartphones', 'de' ) );

function __( $text, $domain = null ) { return $text; }
function add_action( $hook, $callback ) {}
function do_action( ...$args ) {}
function apply_filters( $hook, $value ) { return $value; }
function add_query_arg( $key, $value, $url ) { return $url; }
function admin_url( $path = '' ) { return 'https://shop.example/wp-admin/' . $path; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( $capability ): bool { return 'manage_options' === $capability && $GLOBALS['xf_can']; }
function wp_verify_nonce( $nonce, $action ) { return 'xfacets' === $action && $GLOBALS['xf_nonce'] ? 1 : false; }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function wp_specialchars_decode( $value, $quotes = 0 ): string { return html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_send_json_error( $data, $status = 200 ): void { throw new XF_Admin_Response( false, (array) $data, (int) $status ); }
function wp_send_json_success( $data, $status = 200 ): void { throw new XF_Admin_Response( true, (array) $data, (int) $status ); }
function get_option( $name, $default = false ) { return 'home' === $name ? 'https://shop.example' : ( $GLOBALS['xf_options'][ $name ] ?? $default ); }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['xf_options'][ $name ] = $value; return true; }
function get_transient( $key ) { return false; }
function set_transient( $key, $value, $ttl ) { return true; }
function wp_cache_delete() { return true; }
function get_term( $id, $taxonomy ) { return isset( $GLOBALS['xf_terms'][ $id ] ) ? new WP_Term( (int) $id, $GLOBALS['xf_terms'][ $id ][0] ) : null; }
function get_term_meta( $term, $key, $single = false ) { return $GLOBALS['xf_meta'][ $term ][ $key ] ?? ''; }
function add_term_meta( $term, $key, $value, $unique = false ) { $GLOBALS['xf_meta'][ $term ][ $key ] = $value; return 1; }
function update_term_meta( $term, $key, $value, $prev = '' ) {
	if ( '' !== $prev && ( $GLOBALS['xf_meta'][ $term ][ $key ] ?? null ) !== $prev ) {
		return false;
	}
	$GLOBALS['xf_meta'][ $term ][ $key ] = $value;
	return true;
}
function wp_count_terms( $args ) { return count( $GLOBALS['xf_meta'] ); }
function get_terms( $args ) {
	if ( array_key_exists( 'search', $args ) ) {
		$ids = array_keys( array_filter( $GLOBALS['xf_terms'], static fn( $term ) => '' === $args['search'] || false !== stripos( $term[0], $args['search'] ) ) );
		return array_map( static fn( $id ) => new WP_Term( $id, $GLOBALS['xf_terms'][ $id ][0] ), array_slice( $ids, $args['offset'], $args['number'] ) );
	}
	$ids = array_keys( $GLOBALS['xf_meta'] );
	sort( $ids );
	return array_map( static fn( $id ) => new WP_Term( $id, $GLOBALS['xf_terms'][ $id ][0] ), array_slice( $ids, $args['offset'], $args['number'] ) );
}
function pll_languages_list() { return array( 'en', 'de' ); }
function pll_get_post_language() { return 'en'; }
function pll_current_language( $field = 'slug' ) { return $GLOBALS['xf_admin_language'] ?? false; }
function pll_get_term_language( $term_id, $field ) { return $GLOBALS['xf_terms'][ $term_id ][1] ?? false; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function xfacets_get_filter_form( $id ) { return $GLOBALS['xf_forms'][ $id ] ?? new XF_Fake_Form( 0, '', array() ); }
function xfacets_get_default_filter_form_id() { return $GLOBALS['xf_default_form'] ?? 84; }
/**
 * Double of the shared configured-order write path, following its contract: conditional on the
 * order the caller read, and all or nothing. The real transaction is exercised against MariaDB
 * in tests/integration/facet-usage/shared-form.php.
 */
function xfacets_save_facets_order( $ids, $form_id, $unchanged = null ) {
	if ( $GLOBALS['xf_order_write_fails'] ?? false ) {
		return new WP_Error( 'xfacets_facet_order_failed', 'not saved' );
	}
	// What a concurrent editor committed between the handler's check and the lock.
	if ( isset( $GLOBALS['xf_before_lock'] ) ) {
		$change = $GLOBALS['xf_before_lock'];
		unset( $GLOBALS['xf_before_lock'] );
		$change();
	}
	if ( null !== $unchanged && true !== $unchanged() ) {
		return new WP_Error( 'xfacets_facet_order_conflict', 'changed' );
	}
	$GLOBALS['xf_order_writes'][] = array_values( $ids );
	foreach ( array_values( $ids ) as $position => $id ) {
		foreach ( $GLOBALS['xf_forms'] as $form ) {
			if ( isset( $form->get_facets()[ $id ] ) ) {
				$form->get_facets()[ $id ]->set_order( $position );
			}
		}
	}

	return true;
}

final class XF_Fake_Facet {
	public function __construct( private array $row ) {}
	public function get_id() { return $this->row['id']; }
	public function get_title() { return $this->row['slug']; }
	public function get_type() { return $this->row['type']; }
	public function get_display_type() { return $this->row['display_type']; }
	public function get_source() { return $this->row['source']; }
	public function get_source_value() { return $this->row['source_value']; }
	public function get_show_when() { return $this->row['show_when']; }
	public function get_context_source_facet() { return (int) ( $this->row['context_source_facet'] ?? 0 ); }
	public function get_order() { return (string) $this->row['order']; }
	public function set_order( int $order ): void { $this->row['order'] = $order; }
}

final class XF_Fake_Form {
	public function __construct( private int $id, private string $name, private array $facets ) {}
	public function get_id() { return $this->id; }
	public function get_name() { return $this->name; }
	public function get_facets() { return $this->facets; }
}

/** Double of the local store: a context with 200 sessions and a clear ranking. */
final class XFacets_Facet_Usage_Store {
	const MAX_CONTEXTS         = 1000;
	const MARK_RETENTION_DAYS  = 2;
	const DAILY_RETENTION_DAYS = 92;
	public static function ready(): bool { return true; }
	public function facets( int $range, string $lang, int $form_id, int $category_id, array $facet_ids, int $now ) {
		$GLOBALS['xf_reads'][] = compact( 'range', 'lang', 'form_id', 'category_id', 'facet_ids' );
		$rows = array();
		foreach ( $facet_ids as $id ) {
			$used   = array( 111 => 120, 171 => 100, 167 => 80 )[ $id ] ?? 10;
			$rows[] = array( 'facet_id' => $id, 'used_sessions' => $used, 'eligible_sessions' => 200, 'rate_bp' => intdiv( $used * 10000, 200 ), 'sufficient' => true, 'consistent' => true );
		}
		$response = array( 'view' => 'facets', 'range' => $range, 'window' => array( 'start' => '2026-08-29', 'end' => '2026-09-27' ), 'through' => '2026-09-27', 'missing_days' => 0, 'complete_days' => 29, 'partial_days' => 0, 'provisional_today' => true, 'stale' => false, 'status' => 'ok', 'eligible_sessions' => 200, 'revisions' => 1, 'suggest' => true, 'rows' => $rows );

		return isset( $GLOBALS['xf_usage'] ) ? $GLOBALS['xf_usage']( $response ) : $response;
	}
}

/** Double of the visibility probe: the facets a test says are hidden in the scope. */
final class XFacets_Facet_Order_Visibility {
	/** @var int[]|WP_Error */
	public static $hidden = array();
	public static function hidden( array $context, array $rows ) { return self::$hidden; }
	public static function hidden_ids( array $context, array $rows ): array { return is_wp_error( self::$hidden ) ? array() : self::$hidden; }
}

require_once dirname( __DIR__ ) . '/includes/search/xfacets-catalog-language.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-state.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-revision.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-scope.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-suggester.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-store.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-resolver.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-manager.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-report.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-report-reader.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-facet-usage.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-facet-order.php';
require_once __DIR__ . '/lib/assertions.php';

function xf_form( int $id, array $overrides = array() ): XF_Fake_Form {
	$fixtures = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/facet-usage-v1.json' ), true );
	$facets   = array();
	foreach ( $fixtures['site']['forms']['84']['facets'] as $facet ) {
		$facets[ $facet['id'] ] = new XF_Fake_Facet( ( $overrides[ $facet['id'] ] ?? array() ) + $facet );
	}

	return new XF_Fake_Form( $id, 'Form ' . $id, $facets );
}

function xf_reset(): void {
	$GLOBALS['xf_can']     = true;
	$GLOBALS['xf_nonce']   = true;
	$GLOBALS['xf_meta']    = array();
	XFacets_Facet_Order_Visibility::$hidden = array();
	$GLOBALS['xf_reads']   = array();
	$GLOBALS['xf_order_writes'] = array();
	$GLOBALS['xf_order_write_fails'] = false;
	unset( $GLOBALS['xf_before_lock'] );
	unset( $GLOBALS['xf_usage'], $GLOBALS['xf_default_form'] );
	$GLOBALS['xf_options'] = array(
		XFacets_Facet_Usage_State::OPTION_NAME => array_merge( XFacets_Facet_Usage_State::defaults(), array( 'enabled' => true, 'schema_version' => XFacets_Facet_Usage_State::SCHEMA_VERSION, 'notice_version' => XFacets_Facet_Usage_State::NOTICE_VERSION, 'origin' => 'shop.example', 'enabled_at_gmt' => '2026-09-01T00:00:00Z' ) ),
	);
	$GLOBALS['xf_forms'] = array(
		84 => xf_form( 84 ),
		85 => xf_form( 85, array( 181 => array( 'show_when' => 'always' ) ) ),
	);
}

function xf_call( string $handler, array $post ): XF_Admin_Response {
	$_POST = $post;
	try {
		XFacets_Admin_Facet_Order::$handler();
	} catch ( XF_Admin_Response $response ) {
		return $response;
	}
	throw new RuntimeException( $handler . ' returned without a response.' );
}

function xf_input( array $overrides = array() ): array {
	return array_merge( array( '_xfacets_nonce' => 'n', 'lang' => 'en', 'form_id' => '84', 'category_id' => '21', 'version' => '0', 'range' => '30' ), $overrides );
}

$tests = array();

$tests['every_action_requires_the_capability_and_nonce'] = static function (): void {
	foreach ( array( 'xf_can', 'xf_nonce' ) as $gate ) {
		foreach ( array( 'ajax_apply', 'ajax_pin', 'ajax_unpin', 'ajax_restore', 'ajax_list', 'ajax_state', 'ajax_move', 'ajax_categories', 'ajax_reorder', 'ajax_apply_default' ) as $handler ) {
			xf_reset();
			$GLOBALS[ $gate ] = false;
			$response = xf_call( $handler, xf_input( array( 'facet_id' => '111', 'position' => '1', 'page' => '1', 'direction' => 'up', 'search' => '', 'order' => '168,167,111' ) ) );
			xfacets_same( array( false, 403 ), array( $response->success, $response->status ), "$handler without $gate" );
			xfacets_same( array( array(), array() ), array( $GLOBALS['xf_meta'], $GLOBALS['xf_reads'] ), "$handler without $gate wrote or read nothing" );
		}
	}
};

$tests['invalid_input_and_scopes_are_rejected'] = static function (): void {
	$cases = array(
		array( 'ajax_restore', array( 'lang' => 'EN' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_restore', array( 'version' => '-1' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_restore', array( 'version' => '01' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_restore', array( 'form_id' => '0' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_pin', array(), 'xfacets_facet_order_invalid' ),
		array( 'ajax_pin', array( 'facet_id' => '111', 'position' => '0' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_restore', array( 'form_id' => '99' ), 'xfacets_facet_order_unknown_form' ),
		array( 'ajax_restore', array( 'form_id' => '85' ), 'xfacets_facet_order_unscopable_form' ),
		array( 'ajax_restore', array( 'category_id' => '88' ), 'xfacets_facet_order_unknown_category' ),
		array( 'ajax_restore', array( 'category_id' => '5' ), 'xfacets_facet_order_unknown_category' ),
		array( 'ajax_pin', array( 'facet_id' => '181', 'position' => '1' ), 'xfacets_facet_order_invalid_pin' ),
		array( 'ajax_list', array( 'page' => '51' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_move', array( 'facet_id' => '111', 'direction' => 'left' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_move', array( 'facet_id' => '168', 'direction' => 'up' ), 'xfacets_facet_order_invalid_move' ),
		array( 'ajax_state', array( 'form_id' => '85' ), 'xfacets_facet_order_unscopable_form' ),
		array( 'ajax_categories', array( 'page' => '0', 'search' => '' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_categories', array( 'page' => '1', 'search' => str_repeat( 'x', 101 ) ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_categories', array( 'page' => '1', 'search' => '', 'lang' => 'DE' ), 'xfacets_facet_order_invalid' ),
		array( 'ajax_categories', array( 'page' => '1', 'search' => '', 'lang' => 'fr' ), 'xfacets_facet_order_invalid' ),
	);
	foreach ( $cases as list( $handler, $override, $code ) ) {
		xf_reset();
		$response = xf_call( $handler, xf_input( $override ) );
		xfacets_same( array( false, 422, $code ), array( $response->success, $response->status, $response->data['code'] ?? null ), $handler . ' ' . json_encode( $override ) );
		xfacets_same( array(), $GLOBALS['xf_meta'], 'Nothing is written for ' . json_encode( $override ) );
	}
};

$tests['a_report_url_restores_only_a_valid_view_and_never_a_category_of_another_language'] = static function (): void {
	xf_reset();
	$pick = static fn( array $get ) => XFacets_Admin_Facet_Usage::requested_selection( $get, array( 'en', 'de' ), 'en' );
	xfacets_same( array( 'lang' => 'en', 'category_id' => 0, 'category' => '', 'range' => 30, 'rejected' => false ), $pick( array( 'page' => 'xfacets-filter-forms', 'lang' => 'de' ) ), 'A bare URL does not open the default report.' );
	xfacets_same( array( 'lang' => 'de', 'category_id' => 88, 'category' => 'Smartphones', 'range' => 7, 'rejected' => false ), $pick( array( 'xfacets_pf_lang' => 'de', 'xfacets_pf_category' => '88', 'xfacets_pf_range' => '7' ) ), 'A valid URL is not restored.' );
	xfacets_same( array( 'en', 21, false ), array_values( array_intersect_key( $pick( array( 'xfacets_pf_category' => '21' ) ), array( 'lang' => 1, 'category_id' => 1, 'rejected' => 1 ) ) ), 'A category of the default language needs a language parameter.' );
	// Wrong language, deleted term, malformed values: the default of that part, with a notice.
	foreach ( array(
		array( array( 'xfacets_pf_lang' => 'de', 'xfacets_pf_category' => '21' ), array( 'de', 0, 30 ) ),
		array( array( 'xfacets_pf_category' => '88' ), array( 'en', 0, 30 ) ),
		array( array( 'xfacets_pf_category' => '999' ), array( 'en', 0, 30 ) ),
		array( array( 'xfacets_pf_category' => '21 OR 1=1' ), array( 'en', 0, 30 ) ),
		array( array( 'xfacets_pf_category' => array( '21' ) ), array( 'en', 0, 30 ) ),
		array( array( 'xfacets_pf_lang' => 'fr', 'xfacets_pf_category' => '21' ), array( 'en', 21, 30 ) ),
		array( array( 'xfacets_pf_lang' => 'DE' ), array( 'en', 0, 30 ) ),
		array( array( 'xfacets_pf_range' => '8' ), array( 'en', 0, 30 ) ),
		array( array( 'xfacets_pf_range' => '07' ), array( 'en', 0, 30 ) ),
	) as list( $get, $expected ) ) {
		$selection = $pick( $get );
		xfacets_same( array_merge( $expected, array( true ) ), array( $selection['lang'], $selection['category_id'], $selection['range'], $selection['rejected'] ), 'Restored ' . json_encode( $get ) );
	}
	xfacets_same( array( array(), array() ), array( $GLOBALS['xf_meta'], $GLOBALS['xf_reads'] ), 'Reading the URL wrote an order or read usage data.' );
};

$tests['apply_stores_the_server_suggestion_never_a_browser_order'] = static function (): void {
	xf_reset();
	$response = xf_call( 'ajax_apply', xf_input( array( 'order' => '194,193,172' ) ) );
	xfacets_true( $response->success, 'Apply failed.' );
	xfacets_same( array( 168, 111, 171, 167, 169, 170, 172, 193, 194 ), $response->data['order']['order'], 'The stored order is the suggestion (Search slot kept, 60% > 50% > 40%).' );
	xfacets_same( 1, count( $GLOBALS['xf_reads'] ), 'Apply read the report once.' );
	$repeat = xf_call( 'ajax_apply', xf_input() );
	xfacets_same( array( true, 1 ), array( $repeat->success, $repeat->data['order']['version'] ), 'A retried Apply with the old version is idempotent.' );
};

$tests['apply_needs_a_report_suggestion'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_options'] = array();
	$response = xf_call( 'ajax_apply', xf_input() );
	xfacets_same( array( false, 409, 'xfacets_facet_order_no_suggestion' ), array( $response->success, $response->status, $response->data['code'] ?? null ), 'Collection off: nothing to apply.' );
	xfacets_same( array(), $GLOBALS['xf_meta'], 'Nothing was written.' );
};

$tests['pin_and_restore_work_without_any_collected_data'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_options'] = array();
	$pinned = xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '194', 'position' => '1' ) ) );
	xfacets_same( array( true, 194, array( 194 => 1 ) ), array( $pinned->success, $pinned->data['order']['order'][0], $pinned->data['order']['pins'] ), 'A pin works on Free.' );
	$stale = xf_call( 'ajax_restore', xf_input( array( 'version' => '0' ) ) );
	xfacets_same( array( false, 409, 'xfacets_facet_order_conflict' ), array( $stale->success, $stale->status, $stale->data['code'] ?? null ), 'A stale version is a conflict.' );
	$restored = xf_call( 'ajax_restore', xf_input( array( 'version' => '1' ) ) );
	xfacets_same( array( true, 'configured', 2 ), array( $restored->success, $restored->data['order']['source'], $restored->data['order']['version'] ), 'Restore works on Free.' );
	xfacets_same( array(), $GLOBALS['xf_reads'], 'Pin and restore never read usage data.' );
};

$tests['a_drag_stores_the_shown_order_for_one_category_only'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_options'] = array();
	$state = xf_call( 'ajax_state', xf_input() )->data;
	$ids   = $state['order']['order'];
	xfacets_true( count( $ids ) >= 5, 'The fixture form is too small for this test.' );

	// One request carries the whole dropped order, not a chain of moves.
	$dropped = array_merge( array( $ids[2] ), array_diff( $ids, array( $ids[2] ) ) );
	$saved   = xf_call( 'ajax_reorder', xf_input( array( 'order' => implode( ',', $dropped ) ) ) );
	xfacets_same( array( true, 'manual', 'manual', 1, $dropped ), array( $saved->success, $saved->data['order']['mode'], $saved->data['order']['source'], $saved->data['order']['version'], $saved->data['order']['order'] ), 'The dropped order is not stored.' );
	xfacets_same( array( 21 ), array_keys( $GLOBALS['xf_meta'] ), 'A drag wrote outside its category.' );
	xfacets_same( 'configured', xf_call( 'ajax_state', xf_input( array( 'category_id' => '24' ) ) )->data['order']['source'], 'Another category follows the drag.' );
	xfacets_same( array(), array( $GLOBALS['xf_options'], $GLOBALS['xf_reads'] )[0], 'A drag changed an option, such as the shared form order.' );
	xfacets_same( array(), $GLOBALS['xf_reads'], 'A drag read usage data.' );

	// The same order again writes nothing; a stale version is a conflict.
	$again = xf_call( 'ajax_reorder', xf_input( array( 'order' => implode( ',', $dropped ), 'version' => '1' ) ) );
	xfacets_same( array( true, 1 ), array( $again->success, $again->data['order']['version'] ), 'An unchanged order was written.' );
	$stale = xf_call( 'ajax_reorder', xf_input( array( 'order' => implode( ',', $ids ), 'version' => '0' ) ) );
	xfacets_same( array( false, 409, 'xfacets_facet_order_conflict' ), array( $stale->success, $stale->status, $stale->data['code'] ?? null ), 'A stale drag overwrote a newer order.' );

	// Anything but exactly the shown facets, each once, is refused and writes nothing.
	$before = $GLOBALS['xf_meta'];
	foreach ( array(
		'',
		'abc',
		'168,,167',
		' 168,167',
		'168;167',
		'0,' . implode( ',', array_slice( $ids, 1 ) ),
		implode( ',', array_slice( $ids, 1 ) ),
		implode( ',', $ids ) . ',' . $ids[0],
		implode( ',', $ids ) . ',999999',
		implode( ',', array_merge( array( 999999 ), array_slice( $ids, 1 ) ) ),
	) as $order ) {
		$refused = xf_call( 'ajax_reorder', xf_input( array( 'order' => $order, 'version' => '1' ) ) );
		xfacets_same( array( false, 422, 'xfacets_facet_order_invalid' ), array( $refused->success, $refused->status, $refused->data['code'] ?? null ), 'Order ' . json_encode( $order ) );
	}
	foreach ( array( array( 'lang' => 'de' ), array( 'category_id' => '88' ), array( 'category_id' => '999' ), array( 'form_id' => '999' ), array( 'form_id' => '85' ), array( 'category_id' => '0' ) ) as $scope ) {
		$refused = xf_call( 'ajax_reorder', xf_input( $scope + array( 'order' => implode( ',', $ids ), 'version' => '1' ) ) );
		xfacets_same( array( false, 422 ), array( $refused->success, $refused->status ), 'Scope ' . json_encode( $scope ) );
	}
	xfacets_same( $before, $GLOBALS['xf_meta'], 'A refused drag wrote something.' );
};

$tests['a_drag_keeps_pins_and_counts_only_the_facets_the_category_shows'] = static function (): void {
	xf_reset();
	$ids = xf_call( 'ajax_state', xf_input() )->data['order']['order'];
	// Two facets have no values here: they take no position and cannot be named in a drag.
	XFacets_Facet_Order_Visibility::$hidden = array( $ids[1], $ids[3] );
	$shown = array_values( array_diff( $ids, XFacets_Facet_Order_Visibility::$hidden ) );
	$with  = xf_call( 'ajax_reorder', xf_input( array( 'order' => implode( ',', $ids ) ) ) );
	xfacets_same( array( false, 422 ), array( $with->success, $with->status ), 'A drag may place a facet the category does not show.' );

	$pinned = xf_call( 'ajax_pin', xf_input( array( 'facet_id' => (string) $shown[1], 'position' => '2' ) ) );
	xfacets_same( array( $shown[1] => 2 ), $pinned->data['order']['pins'], 'The pin was not stored.' );
	// Drag the last shown facet to the top: the pinned facet stays second.
	$last    = $shown[ count( $shown ) - 1 ];
	$dropped = array_merge( array( $last ), array_diff( $shown, array( $last ) ) );
	$saved   = xf_call( 'ajax_reorder', xf_input( array( 'order' => implode( ',', $dropped ), 'version' => (string) $pinned->data['order']['version'] ) ) );
	$order   = $saved->data['order']['order'];
	xfacets_same( array( true, $last, $shown[1], array( $shown[1] => 2 ) ), array( $saved->success, $order[0], $order[1], $saved->data['order']['pins'] ), 'The drag moved a pinned facet or lost its pin.' );
	xfacets_same( array( $ids[1], $ids[3] ), array_slice( $order, -2 ), 'The facets the category does not show are not kept after the shown ones.' );
	xfacets_same( array( $ids[1], $ids[3] ), $saved->data['order']['hidden'], 'The editor is not told which facets are hidden.' );
};

$tests['the_editor_offers_categories_of_the_admin_language_and_restores_only_such_a_category'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_admin_language'] = 'de';
	$config = XFacets_Admin_Facet_Order::get_editor_config( array( 'xfacets_category' => '88' ) );
	xfacets_same( array( 'de', array( 'category_id' => 88, 'category' => 'Smartphones', 'lang' => 'de' ), false ), array( $config['admin_language'], $config['selection'], $config['rejected'] ), 'A German category is not restored for a German admin.' );
	// Not the catalogue default: an English category is not selected while the admin works in German.
	foreach ( array( '21', '999', '21,88', '-88', '0' ) as $value ) {
		$config = XFacets_Admin_Facet_Order::get_editor_config( array( 'xfacets_category' => $value ) );
		xfacets_same( array( null, true ), array( $config['selection'], $config['rejected'] ), 'Restored ' . $value . ' for a German admin.' );
	}
	$GLOBALS['xf_admin_language'] = 'en';
	xfacets_same( 21, XFacets_Admin_Facet_Order::get_editor_config( array( 'xfacets_category' => '21' ) )['selection']['category_id'], 'An English category is not restored for an English admin.' );
	xfacets_same( array( null, false ), array_values( array_intersect_key( XFacets_Admin_Facet_Order::get_editor_config( array( 'page' => 'xfacets-filter-forms', 'lang' => 'de' ) ), array( 'selection' => 1, 'rejected' => 1 ) ) ), 'A bare URL selects a category.' );
	// "Show all languages": every category may be chosen, each under its own language.
	$GLOBALS['xf_admin_language'] = false;
	$config = XFacets_Admin_Facet_Order::get_editor_config( array( 'xfacets_category' => '88' ) );
	xfacets_same( array( '', 'de' ), array( $config['admin_language'], $config['selection']['lang'] ), 'All languages does not offer every category.' );
	unset( $GLOBALS['xf_admin_language'] );
	xfacets_same( array(), $GLOBALS['xf_meta'], 'Reading the URL wrote an order.' );
};

$tests['the_local_editor_works_without_usage_collection'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_options'] = array();
	$categories = xf_call( 'ajax_categories', array( '_xfacets_nonce' => 'n', 'page' => '1', 'search' => 'phon' ) );
	xfacets_same( array( array( 21, 'Phones', 'en' ), array( 88, 'Smartphones', 'de' ) ), array_map( static fn( $i ) => array( $i['category_id'], $i['category'], $i['lang'] ), $categories->data['items'] ), 'Categories are searched locally, with their language.' );
	// The report's selector asks for one catalogue language: a term of another is never offered.
	$german = xf_call( 'ajax_categories', array( '_xfacets_nonce' => 'n', 'page' => '1', 'search' => '', 'lang' => 'de' ) );
	xfacets_same( array( array( 88, 'de' ) ), array_map( static fn( $i ) => array( $i['category_id'], $i['lang'] ), $german->data['items'] ), 'Another language\'s category was offered.' );
	$english = xf_call( 'ajax_categories', array( '_xfacets_nonce' => 'n', 'page' => '1', 'search' => '', 'lang' => 'en' ) );
	xfacets_same( array( 21, 24 ), array_column( $english->data['items'], 'category_id' ), 'The English categories are incomplete.' );
	$state = xf_call( 'ajax_state', xf_input() );
	xfacets_same( array( true, 'configured', 0 ), array( $state->success, $state->data['order']['source'], $state->data['order']['version'] ), 'The state of an untouched scope.' );
	xfacets_same( array( 168, 167, 111 ), array_slice( array_column( $state->data['facets'], 'facet_id' ), 0, 3 ), 'The editor lists the rendered facets.' );
	$moved = xf_call( 'ajax_move', xf_input( array( 'facet_id' => '111', 'direction' => 'up' ) ) );
	xfacets_same( array( true, 'manual', array( 168, 111, 167 ) ), array( $moved->success, $moved->data['order']['source'], array_slice( $moved->data['order']['order'], 0, 3 ) ), 'Move works on Free.' );
	$other = xf_call( 'ajax_state', xf_input( array( 'category_id' => '24' ) ) );
	xfacets_same( 'configured', $other->data['order']['source'], 'Another category on the same form is unaffected.' );
	xfacets_same( array(), $GLOBALS['xf_reads'], 'The local editor never reads usage data.' );

	// Even where a report could be read (collection on), the editor does not.
	xf_reset();
	xf_call( 'ajax_state', xf_input() );
	xf_call( 'ajax_move', xf_input( array( 'facet_id' => '111', 'direction' => 'up' ) ) );
	xfacets_same( array(), $GLOBALS['xf_reads'], 'The local editor read usage data.' );
};

$tests['the_list_is_bounded_and_labelled'] = static function (): void {
	xf_reset();
	xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '194', 'position' => '1' ) ) );
	xf_call( 'ajax_pin', xf_input( array( 'category_id' => '24', 'facet_id' => '111', 'position' => '1' ) ) );
	$list = xf_call( 'ajax_list', array( '_xfacets_nonce' => 'n', 'page' => '1' ) );
	xfacets_same( array( 2, 20 ), array( $list->data['total'], $list->data['page_size'] ), 'Two overrides, twenty per page.' );
	xfacets_same(
		array( array( 21, 'Phones', 'en', 'manual', 1 ), array( 24, 'Clothes', 'en', 'manual', 1 ) ),
		array_map( static fn( $i ) => array( $i['category_id'], $i['category'], $i['lang'], $i['mode'], $i['pins'] ), $list->data['items'] ),
		'Each override is listed with its term language.'
	);
	xfacets_same( array(), xf_call( 'ajax_list', array( '_xfacets_nonce' => 'n', 'page' => '2' ) )->data['items'], 'Page 2 is empty.' );
};

$tests['the_list_holds_only_the_filters_overrides_with_true_pages_and_totals'] = static function (): void {
	$key   = XFacets_Facet_Order_Store::META_KEY;
	$terms = $GLOBALS['xf_terms'];
	$list  = static function ( int $page ): array {
		$data = xf_call( 'ajax_list', array( '_xfacets_nonce' => 'n', 'page' => (string) $page ) )->data;

		return array( 'total' => $data['total'], 'ids' => array_column( $data['items'], 'category_id' ), 'forms' => array_values( array_unique( array_column( $data['items'], 'form_id' ) ) ) );
	};
	try {
		// A term with an entry of the Filters (84) and of a historical form (86), and a term
		// with only a historical entry (the independent review's reproduction).
		xf_reset();
		$GLOBALS['xf_forms'][86] = xf_form( 86 );
		xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '194', 'position' => '1' ) ) );
		$entry = $GLOBALS['xf_meta'][21][ $key ][84];
		$GLOBALS['xf_meta'][21][ $key ][86] = $entry;
		$GLOBALS['xf_meta'][24][ $key ][86] = $entry;
		$before = $GLOBALS['xf_meta'];
		$first  = xf_call( 'ajax_list', array( '_xfacets_nonce' => 'n', 'page' => '1' ) )->data;
		xfacets_same( array( 1, array( 84 ), array( 21 ) ), array( $first['total'], array_column( $first['items'], 'form_id' ), array_column( $first['items'], 'category_id' ) ), 'A historical form\'s order was listed or counted.' );
		xfacets_same( 'Form 84', $first['items'][0]['form'], 'The entry is not labelled with the Filters.' );
		xfacets_same( $before, $GLOBALS['xf_meta'], 'Listing changed stored orders.' );

		// The current default decides: switched to 86, only 86's entries are listed.
		$GLOBALS['xf_default_form'] = 86;
		xfacets_same( array( 'total' => 2, 'ids' => array( 21, 24 ), 'forms' => array( 86 ) ), $list( 1 ), 'The list does not follow the configured default.' );
		// No Filters (unset or deleted default): nothing, and nothing changes.
		foreach ( array( 0, 999 ) as $missing ) {
			$GLOBALS['xf_default_form'] = $missing;
			xfacets_same( array( 'total' => 0, 'ids' => array(), 'forms' => array() ), $list( 1 ), 'Overrides were listed without Filters (' . $missing . ').' );
		}
		xfacets_same( $before, $GLOBALS['xf_meta'], 'Listing without Filters changed stored orders.' );

		// 230 historical-only terms precede 25 terms of the Filters, across the 200-term scan
		// chunk and the 20-item page: full pages, a short last page, an empty next page and the
		// true total. An invalid entry of the Filters is neither listed nor counted.
		xf_reset();
		$GLOBALS['xf_forms'][86] = xf_form( 86 );
		for ( $id = 1000; $id < 1230; $id++ ) {
			$GLOBALS['xf_terms'][ $id ]       = array( 'Old ' . $id, 'en' );
			$GLOBALS['xf_meta'][ $id ][ $key ] = array( '86' => $entry );
		}
		for ( $id = 2000; $id < 2025; $id++ ) {
			$GLOBALS['xf_terms'][ $id ]       = array( 'New ' . $id, 0 === $id % 2 ? 'en' : 'de' );
			$GLOBALS['xf_meta'][ $id ][ $key ] = array( '84' => $entry, '86' => $entry );
		}
		$GLOBALS['xf_terms'][2100]       = array( 'Broken', 'en' );
		$GLOBALS['xf_meta'][2100][ $key ] = array( '84' => array( 'mode' => 'manual', 'order' => 'broken' ) );
		$before = $GLOBALS['xf_meta'];
		xfacets_same( array( 'total' => 25, 'ids' => range( 2000, 2019 ), 'forms' => array( 84 ) ), $list( 1 ), 'Page 1 is not the first twenty Filters overrides.' );
		xfacets_same( array( 'total' => 25, 'ids' => range( 2020, 2024 ), 'forms' => array( 84 ) ), $list( 2 ), 'Page 2 is not the last five.' );
		xfacets_same( array( 'total' => 25, 'ids' => array(), 'forms' => array() ), $list( 3 ), 'Page 3 is not empty.' );
		$langs = array_column( xf_call( 'ajax_list', array( '_xfacets_nonce' => 'n', 'page' => '1' ) )->data['items'], 'lang' );
		xfacets_same( array( 'en', 'de' ), array_slice( $langs, 0, 2 ), 'Each listed override lost its term language.' );
		xfacets_same( $before, $GLOBALS['xf_meta'], 'Listing changed stored orders.' );

		// The count stays bounded by the listable maximum.
		xf_reset();
		for ( $id = 3000; $id < 4005; $id++ ) {
			$GLOBALS['xf_terms'][ $id ]       = array( 'Many ' . $id, 'en' );
			$GLOBALS['xf_meta'][ $id ][ $key ] = array( '84' => $entry );
		}
		xfacets_same( array( 'total' => 1000, 'ids' => range( 3980, 3999 ), 'forms' => array( 84 ) ), $list( 50 ), 'The last listable page or the capped total is wrong.' );
	} finally {
		$GLOBALS['xf_terms'] = $terms;
	}
};

$tests['the_report_carries_the_editable_order_state'] = static function (): void {
	xf_reset();
	xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '194', 'position' => '2' ) ) );
	$result = XFacets_Admin_Facet_Usage::build_report( xf_input() );
	xfacets_same( array( true, 'manual', array( 194 => 2 ) ), array( $result['order']['editable'], $result['order']['source'], $result['order']['pins'] ), 'The report carries the scope state.' );
	xfacets_same( 194, $result['report']['current_order'][1], 'The report current order is the stored one.' );
	xfacets_same( 194, $result['report']['suggested_order'][1], 'The suggestion keeps the pin.' );
};

$tests['positions_pins_moves_and_apply_count_only_the_facets_shoppers_see'] = static function (): void {
	// Rendered form order: 168 Search, 167, 111, 169, 170, 171, 172, 193, 194. In this category
	// 167 and 169 have no values, so shoppers see 168, 111, 170, 171, 172, 193, 194.
	xf_reset();
	XFacets_Facet_Order_Visibility::$hidden = array( 167, 169 );
	$state = xf_call( 'ajax_state', xf_input() )->data['order'];
	xfacets_same( array( array( 167, 169 ), true, 'configured' ), array( $state['hidden'], $state['hidden_known'], $state['source'] ), 'The editor is not told which facets are hidden.' );
	xfacets_same( array(), $GLOBALS['xf_meta'], 'Reading the state stored something.' );

	// Pin the third facet shoppers see (170) at position 3: it must be third among the shown.
	$pinned = xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '170', 'position' => '3' ) ) )->data['order'];
	$shown  = array_values( array_diff( $pinned['order'], $pinned['hidden'] ) );
	xfacets_same( array( 168, 111, 170, 171, 172, 193, 194 ), $shown, 'A pin at its own shown position changed the shown order.' );
	xfacets_same( array( 167, 169 ), array_slice( $pinned['order'], -2 ), 'Hidden facets are not stored after the shown ones.' );
	xfacets_same( array( 170 => 3 ), $pinned['pins'], 'The pin is not the position shoppers see.' );

	// A hidden facet cannot be pinned or moved, and a position beyond the shown facets is refused.
	foreach ( array( array( 'ajax_pin', array( 'facet_id' => '167', 'position' => '1' ) ), array( 'ajax_pin', array( 'facet_id' => '111', 'position' => '8' ) ), array( 'ajax_move', array( 'facet_id' => '169', 'direction' => 'up' ) ) ) as list( $handler, $extra ) ) {
		$refused = xf_call( $handler, xf_input( array( 'version' => (string) $pinned['version'] ) + $extra ) );
		xfacets_same( array( false, 422 ), array( $refused->success, $refused->status ), $handler . ' accepted ' . json_encode( $extra ) );
	}

	// Move the last shown facet up twice: it passes its shown neighbour each time, never a hidden one.
	$moved = xf_call( 'ajax_move', xf_input( array( 'version' => (string) $pinned['version'], 'facet_id' => '194', 'direction' => 'up' ) ) )->data['order'];
	$moved = xf_call( 'ajax_move', xf_input( array( 'version' => (string) $moved['version'], 'facet_id' => '194', 'direction' => 'up' ) ) )->data['order'];
	xfacets_same( array( 168, 111, 170, 171, 194, 172, 193 ), array_values( array_diff( $moved['order'], $moved['hidden'] ) ), 'A move did not swap shown neighbours.' );
	// Moving up past the pinned third position skips the pin, which keeps its place.
	$moved = xf_call( 'ajax_move', xf_input( array( 'version' => (string) $moved['version'], 'facet_id' => '171', 'direction' => 'up' ) ) )->data['order'];
	xfacets_same( array( 168, 171, 170, 111, 194, 172, 193 ), array_values( array_diff( $moved['order'], $moved['hidden'] ) ), 'A move shifted the pin or crossed a hidden facet.' );
	$down = xf_call( 'ajax_move', xf_input( array( 'version' => (string) $moved['version'], 'facet_id' => '193', 'direction' => 'down' ) ) );
	xfacets_same( array( false, 422 ), array( $down->success, $down->status ), 'The last shown facet moved below a hidden one.' );

	// Apply: the suggestion keeps the pin at shown position 3 and puts hidden facets last.
	$applied = xf_call( 'ajax_apply', xf_input( array( 'version' => (string) $moved['version'] ) ) )->data['order'];
	$shown   = array_values( array_diff( $applied['order'], $applied['hidden'] ) );
	xfacets_same( array( 168, 111, 170, 171 ), array_slice( $shown, 0, 4 ), 'Apply did not rank the shown facets around the pin (Search fixed, 60%, pin, 50%).' );
	xfacets_same( array( 167, 169 ), array_slice( $applied['order'], -2 ), 'Apply ranked a facet shoppers do not see among the shown ones.' );
	$report = XFacets_Admin_Facet_Usage::build_report( xf_input() );
	xfacets_same( $applied['order'], $report['report']['suggested_order'], 'The preview is not what Apply stores.' );
	$rows = array_column( $report['report']['rows'], null, 'facet_id' );
	xfacets_same( array( true, null, null ), array( $rows[167]['hidden'], $rows[167]['current_position'], $rows[167]['suggested_position'] ), 'A hidden facet is given a position.' );
	xfacets_same( array( false, 3, 3 ), array( $rows[170]['hidden'], $rows[170]['current_position'], $rows[170]['suggested_position'] ), 'The pinned facet is not at shown position 3.' );
	xfacets_same( array( 167, 169 ), $report['order']['hidden'], 'The report does not name the hidden facets.' );

	// Another category on the same form has every facet: nothing of this leaks into it.
	XFacets_Facet_Order_Visibility::$hidden = array();
	$other = xf_call( 'ajax_state', xf_input( array( 'category_id' => '24' ) ) )->data['order'];
	xfacets_same( array( 'configured', array(), array( 168, 167, 111 ) ), array( $other['source'], $other['hidden'], array_slice( $other['order'], 0, 3 ) ), 'The other category changed.' );
};

$tests['a_pinned_facet_that_becomes_empty_never_makes_editor_preview_and_page_disagree'] = static function (): void {
	// What the storefront renders from the stored entry, minus the facets it does not show.
	$page = static function ( array $hidden ): array {
		$rows   = XFacets_Facet_Usage_Revision::rows_from_form( $GLOBALS['xf_forms'][84] );
		$entry  = ( new XFacets_Facet_Order_Store() )->get( 21, 84 );
		$render = XFacets_Facet_Order_Resolver::effective( $rows, true, $entry, null, false, false, gmdate( 'Y-m-d' ) )['order'];

		return array_values( array_diff( $render, $hidden ) );
	};
	$editor = static fn( array $order ): array => array_values( array_diff( $order['order'], $order['hidden'] ) );

	// Every facet has values. Pin 167 first and 171 second.
	xf_reset();
	$state = xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '167', 'position' => '1' ) ) )->data['order'];
	$state = xf_call( 'ajax_pin', xf_input( array( 'version' => (string) $state['version'], 'facet_id' => '171', 'position' => '2' ) ) )->data['order'];
	xfacets_same( array( 167, 171, 168 ), array_slice( $page( array() ), 0, 3 ), 'The two pins are not first and second.' );

	// The catalogue changes: 167 and 169 lose their values in this category. Nobody edits yet.
	XFacets_Facet_Order_Visibility::$hidden = array( 167, 169 );
	$seen  = $page( array( 167, 169 ) );
	$state = xf_call( 'ajax_state', xf_input() )->data['order'];
	xfacets_same( 171, $seen[0], 'The page does not show the remaining pinned facet first.' );
	xfacets_same( $seen, $editor( $state ), 'The editor lists another order than the page shows.' );
	$report = XFacets_Admin_Facet_Usage::build_report( xf_input() );
	xfacets_same( $seen, array_values( array_diff( $report['report']['current_order'], $report['report']['hidden'] ) ), 'The report shows another current order than the page.' );
	$rows = array_column( $report['report']['rows'], null, 'facet_id' );
	xfacets_same( array( 1, 1 ), array( $rows[171]['current_position'], $rows[171]['suggested_position'] ), 'The preview moves the pinned facet from where the page shows it.' );

	// Move another shown facet: only that move happens; the pinned facet stays where it is seen.
	$last  = $seen[ count( $seen ) - 1 ];
	$moved = xf_call( 'ajax_move', xf_input( array( 'version' => (string) $state['version'], 'facet_id' => (string) $last, 'direction' => 'up' ) ) )->data['order'];
	$want  = $seen;
	$want[ count( $seen ) - 1 ] = $seen[ count( $seen ) - 2 ];
	$want[ count( $seen ) - 2 ] = $last;
	xfacets_same( $want, $editor( $moved ), 'A move of one facet moved another, or the pin shifted.' );
	xfacets_same( $want, $page( array( 167, 169 ) ), 'The page renders another order than the editor stored.' );
	xfacets_same( array( 171 => 1 ), $moved['pins'], 'The pin is not recorded where the page shows it, or a hidden facet kept its pin.' );

	// Pin another shown facet second: the first pin stays first, on the page too.
	$pinned = xf_call( 'ajax_pin', xf_input( array( 'version' => (string) $moved['version'], 'facet_id' => '194', 'position' => '2' ) ) )->data['order'];
	xfacets_same( array( 171, 194 ), array_slice( $editor( $pinned ), 0, 2 ), 'The second pin displaced the first.' );
	xfacets_same( $editor( $pinned ), $page( array( 167, 169 ) ), 'Editor and page disagree after pinning.' );
	// And Apply stores what its preview showed, which the page then renders.
	$report  = XFacets_Admin_Facet_Usage::build_report( xf_input() );
	$applied = xf_call( 'ajax_apply', xf_input( array( 'version' => (string) $pinned['version'] ) ) )->data['order'];
	xfacets_same( $report['report']['suggested_order'], $applied['order'], 'Apply stored another order than the preview.' );
	xfacets_same( $editor( $applied ), $page( array( 167, 169 ) ), 'Editor and page disagree after Apply.' );
	xfacets_same( array( 171, 194 ), array_slice( $page( array( 167, 169 ) ), 0, 2 ), 'Apply moved a pinned facet.' );

	// The values come back: the facets reappear after the shown ones, nothing else moves.
	XFacets_Facet_Order_Visibility::$hidden = array();
	$back = $page( array() );
	xfacets_same( $editor( $applied ), array_slice( $back, 0, count( $editor( $applied ) ) ), 'Facets that got values again disturbed the order.' );
	xfacets_same( array( 167, 169 ), array_slice( $back, -2 ), 'Facets that got values again are not last.' );
};

$tests['no_cat_cannot_be_ordered_and_touches_no_real_order'] = static function (): void {
	xf_reset();
	// A real category has an order of its own; No cat must not be able to reach or change it.
	xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '194', 'position' => '1' ) ) );
	$meta = $GLOBALS['xf_meta'];
	foreach ( array(
		array( 'ajax_state', array() ),
		array( 'ajax_apply', array() ),
		array( 'ajax_pin', array( 'facet_id' => '111', 'position' => '1' ) ),
		array( 'ajax_unpin', array( 'facet_id' => '194' ) ),
		array( 'ajax_move', array( 'facet_id' => '111', 'direction' => 'up' ) ),
		array( 'ajax_restore', array() ),
	) as list( $handler, $extra ) ) {
		$response = xf_call( $handler, xf_input( array( 'category_id' => '0' ) + $extra ) );
		xfacets_same( array( false, 422 ), array( $response->success, $response->status ), $handler . ' accepted the No cat context.' );
	}
	xfacets_same( $meta, $GLOBALS['xf_meta'], 'A No cat action wrote or changed an order.' );
	// The report of No cat reads no category order or pin, whatever real categories hold: it is
	// read against the shared default order.
	$report = XFacets_Admin_Facet_Usage::build_report( xf_input( array( 'category_id' => '0' ) ) );
	xfacets_same( array( true, false, array(), array( 168, 167, 111 ) ), array( $report['order']['no_category'], $report['order']['editable'], $report['order']['pins'], array_slice( $report['report']['current_order'], 0, 3 ) ), 'The No cat report shows a category order.' );
	xfacets_same( array( $meta, array() ), array( $GLOBALS['xf_meta'], $GLOBALS['xf_order_writes'] ), 'Reading the No cat report wrote an order.' );
};

$tests['no_cat_applies_its_suggestion_to_the_shared_default_order_only'] = static function (): void {
	xf_reset();
	$all = static fn(): array => array_map( static fn( $row ) => (int) $row['id'], XFacets_Facet_Order_Suggester::configured( XFacets_Facet_Order_Manager::form_rows( $GLOBALS['xf_forms'][84] ) ) );
	$input = static function ( array $extra = array() ): array {
		$report = XFacets_Admin_Facet_Usage::build_report( xf_input( array( 'category_id' => '0' ) ) );
		return $extra + array( '_xfacets_nonce' => 'n', 'lang' => 'en', 'form_id' => '84', 'range' => '30', 'version' => $report['order']['default_version'] );
	};
	// Category 21 has its own manual order and a pin; category 24 has none.
	xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '194', 'position' => '1' ) ) );
	$meta      = $GLOBALS['xf_meta'];
	$pinned    = xf_call( 'ajax_state', xf_input( array( 'version' => '1' ) ) )->data['order'];
	$revision  = XFacets_Facet_Usage_Revision::revision( XFacets_Facet_Order_Manager::form_rows( $GLOBALS['xf_forms'][84] ) );
	xfacets_same( array( 181, 168, 167, 111, 169, 170, 171, 172, 193, 194 ), $all(), 'The fixture default order changed.' );

	// The server computes the order; a list from the browser is ignored. The hidden category
	// facet keeps its slot, Search stays fixed, and usage ranks the rest: Brand, Colour, Price.
	$GLOBALS['xf_reads'] = array();
	$applied = xf_call( 'ajax_apply_default', $input( array( 'order' => '194,193,172', 'category_id' => '21' ) ) );
	xfacets_same( array( true, true, array( 168, 111, 171, 167 ) ), array( $applied->success, $applied->data['default']['changed'], array_slice( $applied->data['default']['order'], 0, 4 ) ), 'The suggestion was not applied to the default order.' );
	xfacets_same( array( 181, 168, 111, 171, 167, 169, 170, 172, 193, 194 ), $all(), 'The default order is not the server suggestion with the hidden facet in place.' );
	xfacets_same( array( array( 181, 168, 111, 171, 167, 169, 170, 172, 193, 194 ) ), $GLOBALS['xf_order_writes'], 'The default order was not written once, as one complete list.' );
	// The facet editor on the same page takes over every facet's stored position from the reply.
	xfacets_same( $all(), $applied->data['default']['form_order'], 'The reply does not name the stored order of every facet.' );
	xfacets_same( array( 0 ), array_values( array_unique( array_column( $GLOBALS['xf_reads'], 'category_id' ) ) ), 'The suggestion was not computed from No cat.' );
	// No category entry, pin or version changed, and the measurement revision is the same.
	xfacets_same( $meta, $GLOBALS['xf_meta'], 'Applying the default order wrote a category order.' );
	xfacets_same( $revision, XFacets_Facet_Usage_Revision::revision( XFacets_Facet_Order_Manager::form_rows( $GLOBALS['xf_forms'][84] ) ), 'Reordering changed the measurement revision.' );
	// The category with a manual order keeps it; the one without follows the new default;
	// restoring the first returns it to the new default too.
	$kept = xf_call( 'ajax_state', xf_input( array( 'version' => '1' ) ) )->data['order'];
	xfacets_same( array( $pinned['order'], $pinned['pins'], 'manual', $pinned['version'] ), array( $kept['order'], $kept['pins'], $kept['source'], $kept['version'] ), 'A manual category order changed.' );
	$fallback = xf_call( 'ajax_state', xf_input( array( 'category_id' => '24' ) ) )->data['order'];
	xfacets_same( array( 'configured', array( 168, 111, 171, 167 ) ), array( $fallback['source'], array_slice( $fallback['order'], 0, 4 ) ), 'A category without its own order does not follow the default.' );
	$restored = xf_call( 'ajax_restore', xf_input( array( 'version' => '1' ) ) )->data['order'];
	xfacets_same( array( 'configured', array( 168, 111, 171, 167 ) ), array( $restored['source'], array_slice( $restored['order'], 0, 4 ) ), 'Restore does not return to the current default.' );

	// Applied again: nothing to write. With the form state read before the change: refused.
	$GLOBALS['xf_order_writes'] = array();
	$again = xf_call( 'ajax_apply_default', $input() );
	xfacets_same( array( true, false, array() ), array( $again->success, $again->data['default']['changed'], $GLOBALS['xf_order_writes'] ), 'A repeated apply wrote again.' );
	xfacets_same( $all(), $again->data['default']['form_order'], 'An unchanged apply does not name the stored order.' );
	$stale = xf_call( 'ajax_apply_default', $input( array( 'version' => $applied->data['default']['version'] === $again->data['default']['version'] ? str_repeat( '0', 16 ) : 'x' ) ) );
	xfacets_same( array( false, 409, 'xfacets_facet_order_conflict' ), array( $stale->success, $stale->status, $stale->data['code'] ?? null ), 'A stale form state was accepted.' );

	// The German No cat report is another source for the same shared order.
	xf_reset();
	$from_german = $input( array( 'lang' => 'de' ) );
	$GLOBALS['xf_reads'] = array();
	$german = xf_call( 'ajax_apply_default', $from_german );
	xfacets_same( array( true, array( 'de' ), array( 181, 168, 111, 171, 167 ) ), array( $german->success, array_values( array_unique( array_column( $GLOBALS['xf_reads'], 'lang' ) ) ), array_slice( $all(), 0, 5 ) ), 'The German report cannot apply the shared order.' );
};

$tests['the_default_order_is_refused_without_a_valid_suggestion_or_form_state'] = static function (): void {
	$all = static fn(): array => array_map( static fn( $row ) => (int) $row['id'], XFacets_Facet_Order_Suggester::configured( XFacets_Facet_Order_Manager::form_rows( $GLOBALS['xf_forms'][84] ) ) );
	$version = static fn( int $form = 84 ): string => XFacets_Facet_Order_Manager::default_version( XFacets_Facet_Order_Manager::form_rows( $GLOBALS['xf_forms'][ $form ] ) );
	$input = static fn( array $extra = array() ): array => $extra + array( '_xfacets_nonce' => 'n', 'lang' => 'en', 'form_id' => '84', 'range' => '30', 'version' => $version() );

	// Too few sessions, stale or inconsistent data: no suggestion, as for a category.
	foreach ( array(
		'insufficient' => static fn( array $r ): array => array( 'eligible_sessions' => 99, 'suggest' => false ) + $r,
		'stale'        => static fn( array $r ): array => array( 'stale' => true, 'suggest' => false ) + $r,
		'inconsistent' => static fn( array $r ): array => array( 'status' => 'inconsistent', 'suggest' => false ) + $r,
		'no data'      => static fn( array $r ): array => array( 'eligible_sessions' => 0, 'suggest' => false ) + $r,
	) as $label => $usage ) {
		xf_reset();
		$GLOBALS['xf_usage'] = $usage;
		$refused = xf_call( 'ajax_apply_default', $input() );
		xfacets_same( array( false, 409, 'xfacets_facet_order_no_suggestion', array() ), array( $refused->success, $refused->status, $refused->data['code'] ?? null, $GLOBALS['xf_order_writes'] ), 'Applied from ' . $label . ' data.' );
	}

	// Malformed or foreign scopes and form states.
	foreach ( array(
		array( array( 'version' => '' ), 422 ),
		array( array( 'version' => 'ZZZZZZZZZZZZZZZZ' ), 422 ),
		array( array( 'version' => array( 'a' ) ), 422 ),
		array( array( 'lang' => 'DE' ), 422 ),
		array( array( 'lang' => 'fr' ), 422 ),
		array( array( 'form_id' => '0' ), 422 ),
		array( array( 'form_id' => '999' ), 422 ),
		array( array( 'form_id' => '85' ), 422 ),
		array( array( 'range' => '8' ), 422 ),
	) as list( $extra, $status ) ) {
		xf_reset();
		$refused = xf_call( 'ajax_apply_default', $input( $extra ) );
		xfacets_same( array( false, $status, array() ), array( $refused->success, $refused->status, $GLOBALS['xf_order_writes'] ), 'Accepted ' . json_encode( $extra ) );
	}

	// The form changed after the report was read: a dragged order, a new facet, a deleted one.
	foreach ( array(
		'reordered' => static function (): void { xfacets_save_facets_order( array( 181, 167, 168, 111, 169, 170, 171, 172, 193, 194 ), 84 ); },
		'facet added' => static function (): void { $facets = $GLOBALS['xf_forms'][84]->get_facets(); $facets[500] = new XF_Fake_Facet( array( 'id' => 500, 'slug' => 'new', 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'taxonomy', 'source_value' => 'pa_new', 'show_when' => 'always', 'order' => 10 ) ); $GLOBALS['xf_forms'][84] = new XF_Fake_Form( 84, 'Form 84', $facets ); },
		'facet deleted' => static function (): void { $facets = $GLOBALS['xf_forms'][84]->get_facets(); unset( $facets[171] ); $GLOBALS['xf_forms'][84] = new XF_Fake_Form( 84, 'Form 84', $facets ); },
	) as $label => $change ) {
		xf_reset();
		$read = $input();
		$change();
		$GLOBALS['xf_order_writes'] = array();
		$before  = $all();
		$refused = xf_call( 'ajax_apply_default', $read );
		xfacets_same( array( false, 409, 'xfacets_facet_order_conflict', array(), $before ), array( $refused->success, $refused->status, $refused->data['code'] ?? null, $GLOBALS['xf_order_writes'], $all() ), 'Applied over a form that was ' . $label . '.' );
		// Read again, the suggestion covers the form as it is now: a new facet is placed, a
		// deleted one is gone, and no ID outside the form is written.
		$fresh = xf_call( 'ajax_apply_default', $input() );
		$ids   = $before;
		sort( $ids );
		$now = $all();
		sort( $now );
		xfacets_same( array( true, $ids ), array( $fresh->success, $now ), 'A fresh apply after ' . $label . ' lost or invented a facet.' );
	}

	// The form changes after the handler's own check and before the write takes its lock: a
	// facet's visibility here, which leaves every ID and position as they were. The check under
	// the lock reads the form again and refuses on the measurement revision alone.
	foreach ( array(
		'visibility' => array( 'show_when' => 'hidden' ),
		'source'     => array( 'source_value' => 'pa_other' ),
		'type'       => array( 'type' => 'range' ),
	) as $label => $edit ) {
		xf_reset();
		$before = $all();
		$GLOBALS['xf_before_lock'] = static function () use ( $edit ): void {
			$GLOBALS['xf_forms'][84] = xf_form( 84, array( 171 => $edit ) );
		};
		$refused = xf_call( 'ajax_apply_default', $input() );
		xfacets_same( array( false, 409, 'xfacets_facet_order_conflict', array(), $before ), array( $refused->success, $refused->status, $refused->data['code'] ?? null, $GLOBALS['xf_order_writes'], $all() ), 'Applied a suggestion made for another ' . $label . ' of a facet.' );
	}

	// A write that does not commit is reported as a failure; the handler adds no write of its own.
	xf_reset();
	$before = $all();
	$GLOBALS['xf_order_write_fails'] = true;
	$failed = xf_call( 'ajax_apply_default', $input() );
	xfacets_same( array( false, 500, 'xfacets_facet_order_failed', $before, array() ), array( $failed->success, $failed->status, $failed->data['code'] ?? null, $all(), $GLOBALS['xf_order_writes'] ), 'A failed write was reported as applied, or retried blindly.' );

	// Another default form: usage without a category belongs to the default form only.
	xf_reset();
	$GLOBALS['xf_default_form'] = 85;
	$refused = xf_call( 'ajax_apply_default', $input() );
	xfacets_same( array( false, 422, 'xfacets_facet_order_unknown_form', array() ), array( $refused->success, $refused->status, $refused->data['code'] ?? null, $GLOBALS['xf_order_writes'] ), 'Applied to a form that is not the default.' );
	xfacets_same( array(), $GLOBALS['xf_meta'], 'A refused apply wrote a category order.' );
};

$tests['only_the_site_filters_have_a_category_order_or_a_report'] = static function (): void {
	// Form 86 is scopable like the default form 84 but is not the site's Filters (XFT-146).
	$cases = array(
		array( 'ajax_state', array() ),
		array( 'ajax_restore', array() ),
		array( 'ajax_reorder', array( 'order' => '168,167,111' ) ),
		array( 'ajax_move', array( 'facet_id' => '111', 'direction' => 'down' ) ),
		array( 'ajax_pin', array( 'facet_id' => '111', 'position' => '1' ) ),
		array( 'ajax_unpin', array( 'facet_id' => '111' ) ),
		array( 'ajax_apply', array() ),
	);
	foreach ( $cases as list( $handler, $extra ) ) {
		xf_reset();
		$GLOBALS['xf_forms'][86] = xf_form( 86 );
		$refused = xf_call( $handler, xf_input( array( 'form_id' => '86' ) + $extra ) );
		xfacets_same( array( false, 422, 'xfacets_facet_order_unknown_form', array() ), array( $refused->success, $refused->status, $refused->data['code'] ?? null, $GLOBALS['xf_meta'] ), $handler . ' accepted a form that is not the Filters.' );
	}

	xf_reset();
	$GLOBALS['xf_forms'][86] = xf_form( 86 );
	xfacets_same( 'form_missing', XFacets_Admin_Facet_Usage::build_report( xf_input( array( 'form_id' => '86' ) ) )['state'], 'A report was read for a form that is not the Filters.' );
	xfacets_same( array(), $GLOBALS['xf_reads'], 'Usage of another form was read.' );

	// The same form becomes orderable once it is the configured default: the guard is ownership.
	xf_reset();
	$GLOBALS['xf_forms'][86]     = xf_form( 86 );
	$GLOBALS['xf_default_form'] = 86;
	$state = xf_call( 'ajax_state', xf_input( array( 'form_id' => '86' ) ) );
	xfacets_true( $state->success, 'The configured default form could not be ordered.' );
};

$tests['when_shown_facets_cannot_be_told_nothing_is_claimed_hidden'] = static function (): void {
	xf_reset();
	XFacets_Facet_Order_Visibility::$hidden = new WP_Error( 'xfacets_facet_order_visibility_unknown' );
	$state = xf_call( 'ajax_state', xf_input() )->data['order'];
	xfacets_same( array( array(), false ), array( $state['hidden'], $state['hidden_known'] ), 'An unknown visibility was presented as known.' );
	$pinned = xf_call( 'ajax_pin', xf_input( array( 'facet_id' => '194', 'position' => '1' ) ) );
	xfacets_same( array( true, 194 ), array( $pinned->success, $pinned->data['order']['order'][0] ), 'Ordering stopped working without visibility.' );
};

$tests['xft213_scope_rows_tell_the_pin_from_a_linked_contextual_facet'] = static function (): void {
	xf_reset();
	$context = array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 );
	$child   = array( 'id' => 231, 'slug' => 'subcat', 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'taxonomy', 'source_value' => 'product_cat', 'show_when' => 'always', 'order' => 3 );
	$with    = static function ( array $row ): void {
		$facets         = xf_form( 84 )->get_facets();
		$facets[ 231 ] = new XF_Fake_Facet( $row );
		$GLOBALS['xf_forms'][84] = new XF_Fake_Form( 84, 'Form 84', $facets );
	};

	$with( $child + array( 'context_source_facet' => 181 ) );
	$rows = XFacets_Facet_Order_Manager::scope_rows( $context );
	xfacets_false( is_wp_error( $rows ), 'A pin with a linked contextual facet is unscopable.' );
	xfacets_same( 181, array_column( $rows, 'context_source_facet', 'id' )[231] ?? null, 'The manager rows lost the link.' );
	xfacets_true( in_array( 231, XFacets_Facet_Order_Suggester::configured_ids( $rows ), true ), 'The contextual facet is not orderable.' );

	$with( $child + array( 'context_source_facet' => 0 ) );
	xfacets_error( XFacets_Facet_Order_Manager::scope_rows( $context ), 'xfacets_facet_order_unscopable_form', 'Two unlinked category facets are scopable.' );
	xf_reset();
};

xfacets_run( $tests, 'facet order admin' );

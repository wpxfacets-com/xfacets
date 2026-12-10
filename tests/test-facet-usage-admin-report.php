<?php
/**
 * Popular Facets admin endpoints: authorization, the local activation switch, strict input,
 * bounded pagination, reading the site's own store without any managed dependency, read-failure
 * mapping and CSV export. Synthetic data only.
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
	public string $name;
	public int $term_id;
	public function __construct( string $name, int $term_id = 0 ) { $this->name = $name; $this->term_id = $term_id; }
}

final class XF_Admin_Response extends RuntimeException {
	public function __construct( public bool $success, public array $data, public int $status ) {
		parent::__construct( (string) ( $data['message'] ?? '' ) );
	}
}

final class XF_Admin_Die extends RuntimeException {
	public function __construct( string $message, public int $status ) { parent::__construct( $message ); }
}

$GLOBALS['xf_can']        = true;
$GLOBALS['xf_nonce']      = true;
$GLOBALS['xf_options']    = array();
$GLOBALS['xf_transients'] = array();
$GLOBALS['xf_reads']      = array();
$GLOBALS['xf_gateway']    = null;
$GLOBALS['xf_forms']      = array();
$GLOBALS['xf_terms']      = array( 21 => 'Phones &amp; tablets' );

function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function add_action( $hook, $callback ) {}
function add_query_arg( $key, $value, $url ) { return $url . '?' . $key . '=' . $value; }
function admin_url( $path = '' ) { return 'https://shop.example/wp-admin/' . $path; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( $capability ): bool { return 'manage_options' === $capability && $GLOBALS['xf_can']; }
function wp_verify_nonce( $nonce, $action ) { return 'xfacets' === $action && $GLOBALS['xf_nonce'] ? 1 : false; }
function wp_unslash( $value ) { return $value; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_specialchars_decode( $value, $quotes = 0 ): string { return html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_send_json_error( $data, $status = 200 ): void { throw new XF_Admin_Response( false, $data, (int) $status ); }
function wp_send_json_success( $data, $status = 200 ): void { throw new XF_Admin_Response( true, $data, (int) $status ); }
function wp_die( $message = '', $title = '', $args = array() ): void { throw new XF_Admin_Die( (string) $message, (int) ( $args['response'] ?? 500 ) ); }
function get_option( $name, $default = false ) { return 'home' === $name ? 'https://shop.example' : ( $GLOBALS['xf_options'][ $name ] ?? $default ); }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['xf_options'][ $name ] = $value; return true; }
function get_transient( $key ) { return $GLOBALS['xf_transients'][ $key ]['value'] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['xf_transients'][ $key ] = array( 'value' => $value, 'ttl' => $ttl ); return true; }
function get_term( $id, $taxonomy ) { return 'product_cat' === $taxonomy && isset( $GLOBALS['xf_terms'][ $id ] ) ? new WP_Term( $GLOBALS['xf_terms'][ $id ], (int) $id ) : null; }
function get_term_meta( $term, $key, $single = false ) { return ''; }
function apply_filters( $hook, $value ) { return $value; }
// A Polylang catalogue where every synthetic term is English.
function pll_languages_list() { return array( 'en' ); }
function pll_get_post_language() { return 'en'; }
function pll_get_term_language( $term_id, $field ) { return 'en'; }
function pll_default_language( $field ) { return $GLOBALS['xf_default_language'] ?? 'en'; }
function xfacets_get_default_filter_form_id() { return 84; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function xfacets_get_filter_form( $id ) { return $GLOBALS['xf_forms'][ $id ] ?? new XF_Fake_Form( 0, '', array() ); }

final class XF_Fake_Facet {
	public function __construct( private array $row ) {}
	public function get_id() { return $this->row['id']; }
	public function get_title() { return $this->row['title']; }
	public function get_type() { return $this->row['type']; }
	public function get_display_type() { return $this->row['display_type']; }
	public function get_source() { return $this->row['source']; }
	public function get_source_value() { return $this->row['source_value']; }
	public function get_show_when() { return $this->row['show_when']; }
	public function get_context_source_facet() { return (int) ( $this->row['context_source_facet'] ?? 0 ); }
	public function get_order() { return (string) $this->row['order']; }
}

final class XF_Fake_Form {
	public function __construct( private int $id, private string $name, private array $facets ) {}
	public function get_id() { return $this->id; }
	public function get_name() { return $this->name; }
	public function get_facets() { return $this->facets; }
}

/** Double of the lifecycle: the admin endpoints only forward to it. */
final class XFacets_Facet_Usage_Lifecycle {
	public static array $calls = array();
	/** @var array|WP_Error|null Result of the next action; the stored state when null. */
	public static $result = null;
	private static function done( string $call ) {
		self::$calls[] = $call;
		return self::$result ?? ( new XFacets_Facet_Usage_State() )->get();
	}
	public function enable( string $confirmation ) { return self::done( 'enable:' . $confirmation ); }
	public function disable() { return self::done( 'disable' ); }
	public function delete_now() { return self::done( 'delete' ); }
	public function cleanup_if_late(): void { self::$calls[] = 'cleanup_if_late'; }
}

/** Double of the local store: answers from `$GLOBALS['xf_gateway']` and logs each read. */
final class XFacets_Facet_Usage_Store {
	const MAX_CONTEXTS         = 1000;
	const MARK_RETENTION_DAYS  = 2;
	const DAILY_RETENTION_DAYS = 92;
	public static bool $ready  = true;
	public static function ready(): bool { return self::$ready; }
	public function contexts( int $range, int $page, int $page_size, int $now ) {
		$request               = array( 'view' => 'contexts', 'range' => $range, 'page' => $page, 'page_size' => $page_size );
		$GLOBALS['xf_reads'][] = $request;
		return ( $GLOBALS['xf_gateway'] )( $request );
	}
	public function facets( int $range, string $lang, int $form_id, int $category_id, array $facet_ids, int $now ) {
		$request               = array( 'view' => 'facets', 'range' => $range, 'lang' => $lang, 'form_id' => $form_id, 'category_id' => $category_id, 'facet_ids' => $facet_ids );
		$GLOBALS['xf_reads'][] = $request;
		return ( $GLOBALS['xf_gateway'] )( $request );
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

function xf_enable(): void {
	$GLOBALS['xf_options'][ XFacets_Facet_Usage_State::OPTION_NAME ] = array_merge(
		XFacets_Facet_Usage_State::defaults(),
		array( 'enabled' => true, 'schema_version' => XFacets_Facet_Usage_State::SCHEMA_VERSION, 'notice_version' => XFacets_Facet_Usage_State::NOTICE_VERSION, 'origin' => 'shop.example', 'enabled_at_gmt' => '2026-09-01T00:00:00Z' )
	);
}

function xf_reset(): void {
	$GLOBALS['xf_can']        = true;
	$GLOBALS['xf_nonce']      = true;
	XFacets_Facet_Usage_Store::$ready      = true;
	XFacets_Facet_Usage_Lifecycle::$calls  = array();
	XFacets_Facet_Usage_Lifecycle::$result = null;
	$GLOBALS['xf_options']    = array();
	$GLOBALS['xf_transients'] = array();
	$GLOBALS['xf_reads']      = array();
	$GLOBALS['xf_forms']      = array();
	$fixtures = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/facet-usage-v1.json' ), true );
	$facets   = array();
	foreach ( $fixtures['site']['forms']['84']['facets'] as $facet ) {
		$facets[ $facet['id'] ] = new XF_Fake_Facet( $facet + array( 'title' => 1 === $facet['id'] % 2 ? '<b>' . $facet['slug'] . '</b>' : $facet['slug'] ) );
	}
	$GLOBALS['xf_forms'][84] = new XF_Fake_Form( 84, 'Default &amp; filters', $facets );
	$coverage                = array( 'complete_days' => 28, 'partial_days' => 1, 'provisional_today' => true );
	$GLOBALS['xf_gateway']   = static function ( array $request ) use ( $coverage ): array {
		if ( 'contexts' === $request['view'] ) {
			return $coverage + array(
				'view' => 'contexts', 'range' => $request['range'], 'window' => array( 'start' => '2026-08-27', 'end' => '2026-09-25' ),
				'through' => '2026-09-25', 'missing_days' => 0, 'stale' => false, 'page' => $request['page'], 'page_size' => $request['page_size'], 'total' => 2,
				'contexts' => array(
					array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21, 'eligible_sessions' => 200 ),
					array( 'lang' => 'de', 'form_id' => 99, 'category_id' => 88, 'eligible_sessions' => 50 ),
				),
			);
		}
		$rows = array();
		foreach ( $request['facet_ids'] as $id ) {
			$used   = 111 === $id ? 160 : 10;
			$rows[] = array( 'facet_id' => $id, 'used_sessions' => $used, 'eligible_sessions' => 150, 'rate_bp' => intdiv( $used * 10000, 150 ), 'sufficient' => true, 'consistent' => $used <= 150 );
		}

		return $coverage + array(
			'view' => 'facets', 'range' => $request['range'], 'window' => array( 'start' => '2026-08-27', 'end' => '2026-09-25' ),
			'through' => '2026-09-25', 'missing_days' => 0, 'stale' => false, 'status' => 'inconsistent',
			'eligible_sessions' => 150, 'revisions' => 1, 'suggest' => false, 'rows' => $rows,
		);
	};
	xf_enable();
}

function xf_call( callable $callback, array $post = array(), array $get = array() ): XF_Admin_Response|XF_Admin_Die {
	$_POST = $post;
	$_GET  = $get;
	try {
		$callback();
	} catch ( XF_Admin_Response | XF_Admin_Die $response ) {
		return $response;
	}
	throw new RuntimeException( 'The handler returned without a response.' );
}

function xf_report_input( array $overrides = array() ): array {
	return array_merge( array( '_xfacets_nonce' => 'n', 'range' => '30', 'lang' => 'en', 'form_id' => '84', 'category_id' => '21' ), $overrides );
}

$tests = array();

$tests['capability_and_nonce_are_required_before_any_read'] = static function (): void {
	foreach ( array( 'xf_can', 'xf_nonce' ) as $gate ) {
		xf_reset();
		$GLOBALS[ $gate ] = false;
		foreach ( array( 'ajax_contexts', 'ajax_report' ) as $handler ) {
			$response = xf_call( array( 'XFacets_Admin_Facet_Usage', $handler ), xf_report_input( array( 'page' => '1', 'page_size' => '10' ) ) );
			xfacets_same( array( false, 403 ), array( $response->success, $response->status ), "$handler without $gate" );
		}
		$export = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_export' ), array(), xf_report_input() );
		xfacets_same( 403, $export->status, "export without $gate" );
		xfacets_same( array(), $GLOBALS['xf_reads'], "No read may happen without $gate." );
	}
	xf_reset();
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), array_diff_key( xf_report_input(), array( '_xfacets_nonce' => 1 ) ) );
	xfacets_same( 403, $response->status, 'A missing nonce field is rejected.' );
};

$tests['the_report_is_local_and_needs_no_plan_slot_or_agreement'] = static function (): void {
	xf_reset();
	$state = XFacets_Admin_Facet_Usage::get_bootstrap_state();
	xfacets_same( array( 'ready', true, true, false ), array( $state['state'], $state['enabled'], $state['readable'], $state['foreign_origin'] ), 'An enabled site is not ready.' );
	xfacets_false( array_key_exists( 'reason', $state ), 'The state still carries a managed gate reason.' );
	xfacets_same( 'ready', xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() )->data['state'], 'A site without any managed connection has no report.' );

	// Never enabled: nothing to read, and nothing is read.
	xf_reset();
	$GLOBALS['xf_options'] = array();
	$state                 = XFacets_Admin_Facet_Usage::get_bootstrap_state();
	xfacets_same( array( 'disabled', false, false ), array( $state['state'], $state['enabled'], $state['readable'] ), 'A fresh site is not off.' );
	xfacets_same( array( 'state' => 'disabled' ), xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() )->data, 'A fresh site returned a report.' );
	xfacets_same( array( 'state' => 'disabled' ), xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_contexts' ), array( '_xfacets_nonce' => 'n', 'range' => '30', 'page' => '1', 'page_size' => '10' ) )->data, 'A fresh site listed contexts.' );
	xfacets_same( array(), $GLOBALS['xf_reads'], 'A site that never collected read the store.' );
	xfacets_same( array(), $GLOBALS['xf_options'], 'Reading the state wrote an option.' );

	// Turned off after collecting: no collection, but the stored data stays readable.
	xf_reset();
	$GLOBALS['xf_options'][ XFacets_Facet_Usage_State::OPTION_NAME ]['enabled'] = false;
	$state = XFacets_Admin_Facet_Usage::get_bootstrap_state();
	xfacets_same( array( 'disabled', false, true ), array( $state['state'], $state['enabled'], $state['readable'] ), 'Stored data is not readable after disabling.' );
	xfacets_same( 'ready', xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() )->data['state'], 'A disabled site lost its report.' );

	// Tables missing or not transactional: neither collecting nor readable.
	xf_reset();
	XFacets_Facet_Usage_Store::$ready = false;
	$state                            = XFacets_Admin_Facet_Usage::get_bootstrap_state();
	xfacets_same( array( 'disabled', false, false ), array( $state['state'], $state['enabled'], $state['readable'] ), 'A site without usable tables looks enabled.' );
};

$tests['the_activation_switch_is_authorized_explicit_and_returns_the_new_state'] = static function (): void {
	foreach ( array( 'ajax_enable', 'ajax_disable', 'ajax_delete' ) as $handler ) {
		foreach ( array( 'xf_can', 'xf_nonce' ) as $gate ) {
			xf_reset();
			$GLOBALS[ $gate ] = false;
			xfacets_same( 403, xf_call( array( 'XFacets_Admin_Facet_Usage', $handler ), array( '_xfacets_nonce' => 'n', 'confirmation' => XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION ) )->status, "$handler without $gate" );
			xfacets_same( array(), XFacets_Facet_Usage_Lifecycle::$calls, "$handler ran without $gate." );
		}
	}

	xf_reset();
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_enable' ), array( '_xfacets_nonce' => 'n', 'confirmation' => XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION ) );
	xfacets_same( array( 'enable:' . XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION ), XFacets_Facet_Usage_Lifecycle::$calls, 'The confirmation was not forwarded as submitted.' );
	xfacets_same( array( true, true ), array( $response->success, $response->data['state']['enabled'] ), 'Enable did not return the new state.' );

	xf_reset();
	XFacets_Facet_Usage_Lifecycle::$result = new WP_Error( 'xfacets_facet_usage_disclosure_required', 'confirm' );
	$response                              = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_enable' ), array( '_xfacets_nonce' => 'n' ) );
	xfacets_same( array( false, 422, 'xfacets_facet_usage_disclosure_required' ), array( $response->success, $response->status, $response->data['code'] ), 'A missing confirmation is not a validation error.' );
	xfacets_same( array( 'enable:' ), XFacets_Facet_Usage_Lifecycle::$calls, 'A checkbox without the confirmation was upgraded to one.' );

	xf_reset();
	XFacets_Facet_Usage_Lifecycle::$result = new WP_Error( 'xfacets_facet_usage_delete_failed', 'db' );
	$response                              = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_delete' ), array( '_xfacets_nonce' => 'n' ) );
	xfacets_same( array( false, 500 ), array( $response->success, $response->status ), 'A failed deletion looked successful.' );
	xfacets_true( isset( $response->data['state']['enabled'] ), 'A failure does not return the unchanged state.' );

	xf_reset();
	xfacets_same( true, xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_disable' ), array( '_xfacets_nonce' => 'n' ) )->success, 'Disable failed.' );
	xfacets_same( array( 'disable' ), XFacets_Facet_Usage_Lifecycle::$calls, 'Disable did something else.' );
	xfacets_same( array(), $GLOBALS['xf_reads'], 'A lifecycle action read a report.' );
};

$tests['invalid_selections_are_rejected_not_coerced'] = static function (): void {
	$invalid = array(
		array( 'range' => '14' ), array( 'range' => '30.0' ), array( 'range' => ' 30' ), array( 'lang' => 'EN' ), array( 'lang' => 'en_US' ),
		array( 'lang' => '' ), array( 'lang' => array( 'en' ) ), array( 'form_id' => '0' ), array( 'form_id' => '1e3' ), array( 'form_id' => '-84' ),
		array( 'form_id' => '084' ), array( 'category_id' => '' ), array( 'category_id' => '21abc' ), array( 'category_id' => '9999999999999999' ),
	);
	foreach ( $invalid as $override ) {
		xf_reset();
		$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input( $override ) );
		xfacets_same( array( false, 422, 'xfacets_facet_usage_invalid_report' ), array( $response->success, $response->status, $response->data['code'] ?? null ), json_encode( $override ) );
		xfacets_same( array(), $GLOBALS['xf_reads'], 'An invalid selection never reaches the store: ' . json_encode( $override ) );
	}
};

$tests['context_pagination_is_bounded_to_the_first_thousand'] = static function (): void {
	$cases = array(
		array( '1', '10', true ), array( '100', '10', true ), array( '101', '10', false ), array( '20', '50', true ), array( '21', '50', false ),
		array( '0', '10', false ), array( '1', '20', false ), array( '1', '100', false ),
	);
	foreach ( $cases as list( $page, $size, $valid ) ) {
		xf_reset();
		$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_contexts' ), array( '_xfacets_nonce' => 'n', 'range' => '7', 'page' => $page, 'page_size' => $size ) );
		xfacets_same( $valid, $response->success, "page $page size $size" );
		if ( $valid ) {
			xfacets_same( array( array( 'view' => 'contexts', 'range' => 7, 'page' => (int) $page, 'page_size' => (int) $size ) ), $GLOBALS['xf_reads'], 'The exact bounded request is read.' );
		}
	}
};

$tests['contexts_are_labelled_and_deleted_objects_have_empty_labels'] = static function (): void {
	xf_reset();
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_contexts' ), array( '_xfacets_nonce' => 'n', 'range' => '30', 'page' => '1', 'page_size' => '10' ) );
	$items    = $response->data['contexts']['items'];
	xfacets_same( array( 'Phones & tablets', 'Default & filters' ), array( $items[0]['category'], $items[0]['form'] ), 'Stored entities are decoded for text rendering.' );
	xfacets_same( array( '', '' ), array( $items[1]['category'], $items[1]['form'] ), 'A deleted term or form is labelled empty, never guessed.' );
	xfacets_same( 2, $response->data['contexts']['total'], 'The total is passed through.' );
	xfacets_same( array( 'complete_days' => 28, 'partial_days' => 1, 'provisional_today' => true, 'missing_days' => 0 ), $response->data['contexts']['coverage'], 'The list does not say how complete its days are.' );
	xfacets_same( array( 'cleanup_if_late' ), XFacets_Facet_Usage_Lifecycle::$calls, 'Opening the report did not check for a late cleanup.' );
};

$tests['report_reads_the_current_available_facets_and_discloses_its_coverage'] = static function (): void {
	xf_reset();
	$first = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() );
	xfacets_same( 'ready', $first->data['state'], 'A ready report is returned.' );
	xfacets_same( array( 111, 167, 169, 170, 171, 172, 193, 194 ), $GLOBALS['xf_reads'][0]['facet_ids'], 'Only the current revision\'s available facets are requested, ascending.' );
	xfacets_same( 'inconsistent', $first->data['report']['state'], 'The inconsistent state is preserved.' );
	xfacets_same( null, $first->data['report']['rows'][0]['rate_bp'], 'The inconsistent row has no rate.' );
	xfacets_same( '<b>brand</b>', $first->data['report']['rows'][0]['title'], 'Titles are data for text rendering; they are never marked up by the server.' );
	xfacets_same( array( 'complete_days' => 28, 'partial_days' => 1, 'provisional_today' => true, 'missing_days' => 0 ), $first->data['report']['coverage'], 'The report does not say that it includes partial days and today.' );
	// Local reads are cheap and always current: nothing is cached, so today's counts move.
	xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() );
	xfacets_same( 2, count( $GLOBALS['xf_reads'] ), 'A report was served from a cache.' );
	xfacets_same( array(), $GLOBALS['xf_transients'], 'A report was cached.' );
};

$tests['a_failed_read_is_an_error_without_database_details_never_an_empty_report'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_gateway'] = static fn() => new WP_Error( 'xfacets_facet_usage_read_failed', "Table 'wp_xfacets_facet_usage_revisions' doesn't exist" );
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() );
	xfacets_same( array( false, 500, 'xfacets_facet_usage_read_failed' ), array( $response->success, $response->status, $response->data['code'] ), 'A failed read is not an error.' );
	xfacets_false( str_contains( json_encode( $response->data ), 'wp_xfacets' ), 'A database detail reached the browser.' );
	xfacets_false( isset( $response->data['report'] ), 'A failed read carried a report.' );
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_contexts' ), array( '_xfacets_nonce' => 'n', 'range' => '30', 'page' => '1', 'page_size' => '10' ) );
	xfacets_same( array( false, 500, 'xfacets_facet_usage_read_failed' ), array( $response->success, $response->status, $response->data['code'] ), 'A failed context read looked like an empty list.' );
	xfacets_error( XFacets_Admin_Facet_Usage::build_report( xf_report_input() ), 'xfacets_facet_usage_read_failed', 'Apply could build a suggestion from a failed read.' );
};

$tests['the_tab_opens_on_no_cat_in_the_default_catalogue_language_even_without_data'] = static function (): void {
	xf_reset();
	$config = XFacets_Admin_Facet_Usage::get_config();
	xfacets_same( array( 84, 'en', array( array( 'language' => 'en', 'locale' => 'en' ) ) ), array( $config['form_id'], $config['default_language'], $config['languages'] ), 'The selectors do not start from the default form and catalogue language.' );
	xfacets_false( array_key_exists( 'page_sizes', $config ), 'The tab still pages a measured-context list.' );

	// A default language the provider does not list is never guessed.
	$GLOBALS['xf_default_language'] = 'fr';
	xfacets_same( '', XFacets_Admin_Facet_Usage::get_config()['default_language'], 'An inactive default language was offered.' );
	unset( $GLOBALS['xf_default_language'] );

	// Nothing measured: the No cat report still opens, as no data, without reading contexts.
	$GLOBALS['xf_gateway'] = static function ( array $request ): array {
		$rows = array();
		foreach ( $request['facet_ids'] as $id ) {
			$rows[] = array( 'facet_id' => $id, 'used_sessions' => 0, 'eligible_sessions' => 0, 'rate_bp' => null, 'sufficient' => false, 'consistent' => true );
		}

		return array( 'view' => 'facets', 'range' => $request['range'], 'window' => array( 'start' => '2026-08-27', 'end' => '2026-09-25' ), 'through' => null, 'missing_days' => 30, 'stale' => true, 'status' => 'no_data', 'eligible_sessions' => 0, 'revisions' => 0, 'suggest' => false, 'rows' => $rows, 'complete_days' => 0, 'partial_days' => 0, 'provisional_today' => true );
	};
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input( array( 'category_id' => '0', 'lang' => $config['default_language'], 'form_id' => (string) $config['form_id'] ) ) );
	xfacets_same( array( true, 'ready', 'No cat', 'no_data', true ), array( $response->success, $response->data['state'], $response->data['context']['category'], $response->data['report']['state'], $response->data['order']['no_category'] ), 'An empty No cat report does not open.' );
	xfacets_same( array( 'facets' ), array_values( array_unique( array_column( $GLOBALS['xf_reads'], 'view' ) ) ), 'Opening the tab listed measured contexts.' );
	$export = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_export' ), array(), xf_report_input( array( 'category_id' => '0' ) ) );
	xfacets_same( 409, $export->status, 'An empty No cat report was exported.' );
};

$tests['no_cat_is_reported_with_a_suggestion_for_the_shared_default_order'] = static function (): void {
	xf_reset();
	$coverage = array( 'complete_days' => 28, 'partial_days' => 0, 'provisional_today' => true );
	$GLOBALS['xf_gateway'] = static function ( array $request ) use ( $coverage ): array {
		if ( 'contexts' === $request['view'] ) {
			return $coverage + array(
				'view' => 'contexts', 'range' => $request['range'], 'window' => array( 'start' => '2026-08-27', 'end' => '2026-09-25' ), 'through' => '2026-09-25', 'missing_days' => 0, 'stale' => false, 'page' => 1, 'page_size' => 10, 'total' => 3,
				'contexts' => array(
					array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 0, 'eligible_sessions' => 400 ),
					array( 'lang' => 'de', 'form_id' => 84, 'category_id' => 0, 'eligible_sessions' => 300 ),
					array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21, 'eligible_sessions' => 200 ),
				),
			);
		}
		$rows = array();
		foreach ( $request['facet_ids'] as $id ) {
			$used   = 111 === $id ? 240 : 40;
			$rows[] = array( 'facet_id' => $id, 'used_sessions' => $used, 'eligible_sessions' => 400, 'rate_bp' => intdiv( $used * 10000, 400 ), 'sufficient' => true, 'consistent' => true );
		}

		return $coverage + array( 'view' => 'facets', 'range' => $request['range'], 'window' => array( 'start' => '2026-08-27', 'end' => '2026-09-25' ), 'through' => '2026-09-25', 'missing_days' => 0, 'stale' => false, 'status' => 'ok', 'eligible_sessions' => 400, 'revisions' => 1, 'suggest' => true, 'rows' => $rows );
	};

	$items = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_contexts' ), array( '_xfacets_nonce' => 'n', 'range' => '30', 'page' => '1', 'page_size' => '10' ) )->data['contexts']['items'];
	xfacets_same( array( array( 'No cat', 'en', true ), array( 'No cat', 'de', true ), array( 'Phones & tablets', 'en', false ) ), array_map( static fn( $i ) => array( $i['category'], $i['lang'], $i['no_category'] ), $items ), 'No cat is not listed plainly per language, apart from real categories.' );

	$GLOBALS['xf_reads'] = array();
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input( array( 'category_id' => '0' ) ) );
	xfacets_same( array( true, 'ready', 'No cat', 0 ), array( $response->success, $response->data['state'], $response->data['context']['category'], $response->data['context']['category_id'] ), 'The No cat report cannot be opened.' );
	xfacets_same( 0, $GLOBALS['xf_reads'][0]['category_id'], 'The report read another context.' );
	$report = $response->data['report'];
	xfacets_same( array( 'ok', 400, 6000 ), array( $report['state'], $report['eligible_sessions'], $report['rows'][0]['rate_bp'] ), 'No cat usage is not reported.' );
	// The same suggestion rules as a category: Brand, used most, is suggested before Price.
	// It is read against the shared default order; there is no category entry, pin or override.
	xfacets_same( array( true, array( 168, 111, 167 ) ), array( $report['suggest'], array_slice( $report['suggested_order'], 0, 3 ) ), 'No cat suggests no default order.' );
	$brand = array_values( array_filter( $report['rows'], static fn( $row ) => 111 === $row['facet_id'] ) )[0];
	xfacets_same( array( 3, 2 ), array( $brand['current_position'], $brand['suggested_position'] ), 'A No cat row lacks its positions in the default order.' );
	xfacets_same( array( true, false, 'configured', array(), array(), true, true ), array( $response->data['order']['no_category'], $response->data['order']['editable'], $response->data['order']['source'], $response->data['order']['pins'], $response->data['order']['hidden'], $response->data['order']['hidden_known'], $response->data['order']['default_applicable'] ), 'No cat is not read against the shared default order.' );
	xfacets_same( 1, preg_match( '/^[a-f0-9]{16}$/', $response->data['order']['default_version'] ), 'The report does not name the form state it was made from.' );
	$category = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() )->data['order'];
	xfacets_same( array( false, false ), array( $category['no_category'], array_key_exists( 'default_version', $category ) ), 'A real category is offered the default order.' );

	// Few sessions: no suggestion, as for a category. Nothing is made up below the threshold.
	$few = $GLOBALS['xf_gateway'];
	$GLOBALS['xf_gateway'] = static function ( array $request ) use ( $few ): array {
		$data = $few( $request );
		if ( 'facets' === $request['view'] ) {
			$data['eligible_sessions'] = 7;
			$data['suggest']           = false;
			foreach ( $data['rows'] as $i => $row ) {
				$data['rows'][ $i ] = array( 'used_sessions' => 111 === $row['facet_id'] ? 3 : 0, 'eligible_sessions' => 7, 'rate_bp' => 111 === $row['facet_id'] ? 4285 : 0, 'sufficient' => false ) + $row;
			}
		}
		return $data;
	};
	$small = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input( array( 'category_id' => '0' ) ) )->data['report'];
	xfacets_same( array( 'insufficient', null, array( 'insufficient' ) ), array( $small['state'], $small['suggested_order'], array_values( array_unique( array_column( $small['rows'], 'status' ) ) ) ), 'No cat suggests an order from too few sessions.' );
	xfacets_same( 'insufficient', xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() )->data['report']['state'], 'A real category lost its threshold state.' );
	// Real states stay: stale and inconsistent data are still reported as such.
	$GLOBALS['xf_gateway'] = static function ( array $request ) use ( $few ): array {
		return array( 'stale' => true, 'suggest' => false ) + $few( $request );
	};
	xfacets_same( 'stale', xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input( array( 'category_id' => '0' ) ) )->data['report']['state'], 'Stale No cat data looks current.' );
	$GLOBALS['xf_gateway'] = static function ( array $request ) use ( $few ): array {
		return array( 'status' => 'inconsistent', 'suggest' => false ) + $few( $request );
	};
	xfacets_same( 'inconsistent', xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input( array( 'category_id' => '0' ) ) )->data['report']['state'], 'Inconsistent No cat data looks fine.' );
	$GLOBALS['xf_gateway'] = $few;

	$csv = XFacets_Facet_Usage_Report::csv( $report, $response->data['context'] );
	xfacets_same( 1, preg_match( '/,111,[^\n]*,240,400,60\.00,measured,3,2\n/', $csv ), 'A No cat CSV line lacks its positions in the default order.' );
	xfacets_contains( 'en,84,"Default & filters",0,"No cat",30,', $csv, 'The CSV does not name the No cat context.' );
	xfacets_false( str_contains( $csv, 'Deleted' ), 'The CSV calls No cat a deleted category.' );
	foreach ( array( '00', '-0', '0.0', ' 0' ) as $bad ) {
		xfacets_same( 422, xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input( array( 'category_id' => $bad ) ) )->status, 'Category ' . json_encode( $bad ) . ' was read as No cat.' );
	}
};

$tests['missing_form_and_form_without_measurable_facets'] = static function (): void {
	xf_reset();
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input( array( 'form_id' => '99' ) ) );
	xfacets_same( array( true, 'form_missing' ), array( $response->success, $response->data['state'] ), 'A deleted form is reported as such.' );
	$GLOBALS['xf_forms'][84] = new XF_Fake_Form( 84, 'Only search', array( new XF_Fake_Facet( array( 'id' => 168, 'title' => 'Search', 'type' => 'search', 'display_type' => 'search', 'source' => 'search_fields', 'source_value' => '', 'show_when' => 'always', 'order' => 0 ) ) ) );
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_report' ), xf_report_input() );
	xfacets_same( 'no_facets', $response->data['state'], 'A form without measurable facets is not read.' );
	xfacets_same( array(), $GLOBALS['xf_reads'], 'Neither case reads the store.' );
};

$tests['export_streams_only_exportable_reports'] = static function (): void {
	xf_reset();
	$GLOBALS['xf_gateway'] = static fn() => new WP_Error( 'xfacets_facet_usage_read_failed', 'down' );
	$response = xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_export' ), array(), xf_report_input() );
	xfacets_same( 409, $response->status, 'A failed read exports nothing.' );
	xf_reset();
	$GLOBALS['xf_options'] = array();
	xfacets_same( 409, xf_call( array( 'XFacets_Admin_Facet_Usage', 'ajax_export' ), array(), xf_report_input() )->status, 'Disabled exports nothing.' );
	xf_reset();
	$report = XFacets_Admin_Facet_Usage::build_report( xf_report_input() );
	$csv    = XFacets_Facet_Usage_Report::csv( $report['report'], $report['context'] );
	xfacets_contains( "en,84,\"Default & filters\",21,\"Phones & tablets\",30,2026-08-27,2026-09-25,2026-09-25,0,no,inconsistent,1,150,111,<b>brand</b>,160,150,,inconsistent,3,", $csv, 'The export carries the visible context and the raw inconsistent counts.' );
};

xfacets_run( $tests, 'facet usage admin report' );

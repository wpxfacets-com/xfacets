<?php
/**
 * XFT-144 manual per-category order: the O01–O09 precedence and K01–K09 composite fixtures, the
 * term-meta store (conditional writes, idempotency, validation), the apply/pin/unpin/restore
 * service, two categories sharing one form, and language isolation. Synthetic data only.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

final class WP_Term {
	public function __construct( public int $term_id, public string $name = '' ) {}
}

$GLOBALS['xf_meta']      = array();
$GLOBALS['xf_actions']   = array();
$GLOBALS['xf_post_meta'] = array();
$GLOBALS['xf_term_lang'] = array( 21 => 'en', 24 => 'en', 88 => 'de', 198 => 'de' );

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function apply_filters( $hook, $value ) { return $value; }
function do_action( $hook, ...$args ) { $GLOBALS['xf_actions'][] = array_merge( array( $hook ), $args ); }
function wp_cache_delete() { return true; }
function update_post_meta() { $GLOBALS['xf_post_meta'][] = func_get_args(); return true; }
function get_term_meta( $term, $key, $single = false ) { return $GLOBALS['xf_meta'][ $term ][ $key ] ?? ''; }
function add_term_meta( $term, $key, $value, $unique = false ) {
	if ( $unique && isset( $GLOBALS['xf_meta'][ $term ][ $key ] ) ) {
		return false;
	}
	$GLOBALS['xf_meta'][ $term ][ $key ] = $value;
	return 1;
}
/** WordPress semantics: with a previous value, only a row holding exactly that value changes. */
function update_term_meta( $term, $key, $value, $prev = '' ) {
	if ( isset( $GLOBALS['xf_race'] ) ) {
		( $GLOBALS['xf_race'] )();
		unset( $GLOBALS['xf_race'] );
	}
	$current = $GLOBALS['xf_meta'][ $term ][ $key ] ?? null;
	if ( '' !== $prev && $current !== $prev ) {
		return false;
	}
	$GLOBALS['xf_meta'][ $term ][ $key ] = $value;
	return true;
}
// A Polylang catalogue: the adapter and the term language come from these two functions.
function pll_languages_list() { return array( 'en', 'de' ); }
function pll_get_post_language() { return 'en'; }
function pll_get_term_language( $term_id, $field ) { return $GLOBALS['xf_term_lang'][ $term_id ] ?? false; }

require_once dirname( __DIR__ ) . '/includes/search/xfacets-catalog-language.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-revision.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-scope.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-suggester.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-store.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-resolver.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-manager.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-visibility.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-report.php';
require_once __DIR__ . '/lib/assertions.php';

const XFACETS_USAGE_FIXTURES_SHA256 = '238992a459f09260fd61067ea4f2c847319b1a6366b697b7c63d3713a7842966';
const XF_NOW = 1790640000; // 2026-09-29T00:00:00Z

function xf_fixtures(): array {
	$raw = (string) file_get_contents( __DIR__ . '/fixtures/facet-usage-v1.json' );
	if ( XFACETS_USAGE_FIXTURES_SHA256 !== hash( 'sha256', $raw ) ) {
		throw new RuntimeException( 'The facet-usage fixtures differ from the XFT-140 source of truth.' );
	}

	return json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
}

/** Replace `{rev:<form>}` with the PHP revision of that fixture form. */
function xf_expand( $value, array $site ) {
	$json = (string) preg_replace_callback(
		'/\{rev:(\d+)\}/',
		static fn( $m ) => XFacets_Facet_Usage_Revision::revision( $site['forms'][ $m[1] ]['facets'] ),
		(string) json_encode( $value )
	);

	return json_decode( $json, true );
}

/** A stored entry as the store would canonicalize it. */
function xf_entry( ?array $manual ): ?array {
	if ( null === $manual ) {
		return null;
	}
	$pins = array();
	foreach ( $manual['pins'] ?? array() as $id => $position ) {
		$pins[ (int) $id ] = (int) $position;
	}

	return array( 'schema' => 1, 'mode' => $manual['mode'], 'order' => $manual['order'] ?? array(), 'pins' => $pins, 'version' => 1, 'updated_at' => '2026-09-27T00:00:00Z' );
}

function xf_rows( string $form ): array {
	return xf_fixtures()['site']['forms'][ $form ]['facets'];
}

function xf_reset(): void {
	$GLOBALS['xf_meta']      = array();
	$GLOBALS['xf_actions']   = array();
	$GLOBALS['xf_post_meta'] = array();
}

function xf_manager(): XFacets_Facet_Order_Manager {
	return new XFacets_Facet_Order_Manager( null, static fn() => XF_NOW );
}

$tests = array();

$tests['O01_to_O09_precedence_matches_the_reference'] = static function (): void {
	$fixtures = xf_fixtures();
	foreach ( $fixtures['ordering'] as $case ) {
		$stores = xf_expand( $case['stores'], $fixtures['site'] );
		$actual = XFacets_Facet_Order_Resolver::effective(
			xf_rows( $case['form'] ),
			(bool) $case['scoped'],
			xf_entry( $stores['manual'] ?? null ),
			$stores['auto'] ?? null,
			! empty( $stores['auto_enabled'] ),
			$stores['collection_enabled'] ?? true,
			$case['today']
		);
		xfacets_same( $case['expect'], $actual, $case['id'] );
	}
	xfacets_count( 9, $fixtures['ordering'], 'Every O fixture must be replayed.' );
};

$tests['K01_to_K09_order_depends_only_on_scope_and_store'] = static function (): void {
	$fixtures = xf_fixtures();
	$site     = $fixtures['site'];
	foreach ( $fixtures['composite'] as $case ) {
		$request = array_merge( array( 'selected' => array(), 'form_ids' => array( 84 ) ), $case['request'] );
		$scope   = XFacets_Facet_Scope::resolve(
			array( 'language' => $request['language'], 'search_mode' => false, 'form_ids' => $request['form_ids'], 'selected' => $request['selected'] ),
			static fn( int $form ) => $site['forms'][ (string) $form ]['facets'],
			static fn( string $slug, string $lang ) => (int) ( $site['terms'][ $slug . '@' . $lang ] ?? 0 )
		);
		$store   = xf_expand( $case['order_store'] ?? array(), $site );
		$entry   = isset( $scope['scope'] ) ? ( $store[ $scope['scope']['category_id'] . ':' . $scope['scope']['form_id'] ] ?? array() ) : array();
		$sitecfg = array_merge( array( 'managed_main' => true, 'collection_enabled' => true ), $case['site'] ?? array() );
		$actual  = XFacets_Facet_Order_Resolver::effective(
			xf_rows( (string) $request['form_ids'][0] ),
			isset( $scope['scope'] ),
			xf_entry( $entry['manual'] ?? null ),
			$entry['auto'] ?? null,
			! empty( $case['automation_enabled'] ),
			$sitecfg['managed_main'] && $sitecfg['collection_enabled'],
			$case['today']
		);
		xfacets_same( xf_expand( $case['expect']['scope'], $site ), $scope, $case['id'] . ' scope' );
		xfacets_same( $case['expect']['order'], $actual, $case['id'] . ' order' );
	}
};

$tests['full_order_puts_unrendered_facets_last_in_configured_order'] = static function (): void {
	$rows = xf_rows( '84' );
	xfacets_same( array( 171, 168, 167, 111, 169, 170, 172, 193, 194, 181 ), XFacets_Facet_Order_Resolver::full_order( $rows, array( 171, 168, 167, 111, 169, 170, 172, 193, 194 ) ), 'The category facet follows the rendered order.' );
	$swapped = array_map( static fn( $r ) => 193 === $r['id'] ? array( 'order' => 7 ) + $r : ( 172 === $r['id'] ? array( 'order' => 7 ) + $r : $r ), $rows );
	xfacets_same( array( 168, 167, 111, 169, 170, 171, 172, 193, 194 ), XFacets_Facet_Order_Suggester::configured_ids( $swapped ), 'Equal _order values tie-break by facet ID.' );
};

$tests['an_unscoped_request_ignores_a_stored_order_and_pins_accumulate'] = static function (): void {
	$rows   = xf_rows( '84' );
	$manual = xf_entry( array( 'mode' => 'manual', 'order' => array( 194, 193, 172 ), 'pins' => array() ) );
	xfacets_same( 'configured', XFacets_Facet_Order_Resolver::effective( $rows, false, $manual, null, false, false, '2026-09-29' )['source'], 'Without scope a stored order must not apply.' );

	xf_reset();
	$context = array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 );
	$manager = xf_manager();
	$state   = $manager->pin( $rows, $context, 194, 1, 0 );
	$state   = $manager->pin( $rows, $context, 193, 2, $state['version'] );
	xfacets_same( array( 193 => 2, 194 => 1 ), $state['pins'], 'A second pin keeps the first.' );
	xfacets_same( array( 194, 193 ), array_slice( $state['order'], 0, 2 ), 'Both pins hold their positions.' );
};

$tests['move_swaps_unpinned_neighbours_and_never_shifts_a_pin'] = static function (): void {
	xf_reset();
	$rows    = xf_rows( '84' );
	$context = array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 );
	$manager = xf_manager();
	$state   = $manager->move( $rows, $context, 111, 'up', 0 );
	xfacets_same( array( 168, 111, 167, 169 ), array_slice( $state['order'], 0, 4 ), 'Brand moved above Price.' );
	$state = $manager->pin( $rows, $context, 167, 3, $state['version'] );
	$state = $manager->move( $rows, $context, 169, 'up', $state['version'] );
	xfacets_same( array( 168, 169, 167, 111 ), array_slice( $state['order'], 0, 4 ), 'The move skipped the pinned facet at 3.' );
	xfacets_same( array( 167 => 3 ), $state['pins'], 'The pin kept its slot.' );
	xfacets_same( 'xfacets_facet_order_invalid_move', $manager->move( $rows, $context, 167, 'down', $state['version'] )->get_error_code(), 'A pinned facet cannot move.' );
	xfacets_same( 'xfacets_facet_order_invalid_move', $manager->move( $rows, $context, 168, 'up', $state['version'] )->get_error_code(), 'The first facet cannot move up.' );
	xfacets_same( 'xfacets_facet_order_invalid_move', $manager->move( $rows, $context, 181, 'up', $state['version'] )->get_error_code(), 'The hidden category facet cannot move.' );
	xfacets_same( 'xfacets_facet_order_invalid_move', $manager->move( $rows, $context, 111, 'left', $state['version'] )->get_error_code(), 'Only up and down.' );
	xfacets_same( array(), $GLOBALS['xf_post_meta'], 'The shared form was never written.' );
};

$tests['store_writes_conditionally_and_repeats_idempotently'] = static function (): void {
	xf_reset();
	$store  = new XFacets_Facet_Order_Store();
	$target = array( 'mode' => 'manual', 'order' => array( 168, 111 ), 'pins' => array( 111 => 2 ) );
	$first  = $store->put( 21, 84, $target, 0, XF_NOW );
	xfacets_same( array( 1, 'manual', '2026-09-29T00:00:00Z' ), array( $first['version'], $first['mode'], $first['updated_at'] ), 'The first write is version 1.' );
	xfacets_same( $first, $store->put( 21, 84, $target, 0, XF_NOW + 60 ), 'Repeating the same write succeeds without a change.' );
	xfacets_same( 'xfacets_facet_order_conflict', $store->put( 21, 84, array( 'mode' => 'configured', 'order' => array(), 'pins' => array() ), 0, XF_NOW )->get_error_code(), 'A stale version is a conflict.' );
	xfacets_same( 2, $store->put( 21, 84, array( 'mode' => 'configured', 'order' => array(), 'pins' => array() ), 1, XF_NOW )['version'], 'The current version writes.' );
	$store->put( 21, 85, $target, 0, XF_NOW );
	xfacets_same( array( 84, 85 ), array_keys( $store->entries( 21 ) ), 'Another form on the same term keeps its own entry.' );
	xfacets_same( array(), $GLOBALS['xf_post_meta'], 'The shared form is never written.' );

	// Another admin's write lands between this read and this write: a conflict, not an overwrite.
	$GLOBALS['xf_race'] = static function (): void {
		$GLOBALS['xf_meta'][21][ XFacets_Facet_Order_Store::META_KEY ]['84']['pins'] = array( 168 => 1 );
	};
	xfacets_same( 'xfacets_facet_order_conflict', $store->put( 21, 84, array( 'mode' => 'manual', 'order' => array( 111, 168 ), 'pins' => array() ), 2, XF_NOW )->get_error_code(), 'A lost race is a conflict.' );
	xfacets_same( array( 168 => 1 ), $GLOBALS['xf_meta'][21][ XFacets_Facet_Order_Store::META_KEY ]['84']['pins'], 'The concurrent write survives.' );
};

$tests['store_rejects_invalid_entries_and_the_render_falls_back'] = static function (): void {
	$valid = array( 'schema' => 1, 'mode' => 'manual', 'order' => array( 1, 2 ), 'pins' => array(), 'version' => 1, 'updated_at' => '2026-09-29T00:00:00Z' );
	$bad   = array(
		array( 'schema' => 2 ) + $valid,
		array( 'mode' => 'automatic' ) + $valid,
		array( 'order' => array( 1, 1 ) ) + $valid,
		array( 'order' => array( '1' ) ) + $valid,
		array( 'pins' => array( 1 => 0 ) ) + $valid,
		array( 'pins' => array( 'x' => 1 ) ) + $valid,
		array( 'version' => 0 ) + $valid,
		array( 'updated_at' => 'yesterday' ) + $valid,
		array( 'mode' => 'configured' ) + $valid,
		'a string',
	);
	foreach ( $bad as $index => $entry ) {
		xfacets_same( null, XFacets_Facet_Order_Store::valid_entry( $entry ), 'Invalid entry ' . $index . ' must be rejected.' );
	}
	xf_reset();
	$GLOBALS['xf_meta'][21][ XFacets_Facet_Order_Store::META_KEY ] = array( '84' => array( 'mode' => 'manual' ) );
	$entry = ( new XFacets_Facet_Order_Store() )->get( 21, 84 );
	xfacets_same( array( 'source' => 'configured', 'order' => array( 168, 167, 111, 169, 170, 171, 172, 193, 194 ) ), XFacets_Facet_Order_Resolver::effective( xf_rows( '84' ), true, $entry, null, false, false, '2026-09-29' ), 'A corrupt entry renders the configured order.' );
};

$tests['apply_pin_unpin_restore_and_the_change_action'] = static function (): void {
	xf_reset();
	$rows    = xf_rows( '84' );
	$context = array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 );
	$manager = xf_manager();
	$suggest = array( 168, 111, 171, 167, 172, 193, 169, 194, 170 );

	$state = $manager->apply( $rows, $context, $suggest, 0 );
	xfacets_same( array( 'manual', 'manual', 1, $suggest ), array( $state['mode'], $state['source'], $state['version'], $state['order'] ), 'Apply stores the suggestion.' );
	xfacets_same( array( array( 'xfacets_facet_order_changed', 21, 84, 'en' ) ), $GLOBALS['xf_actions'], 'Apply fires the change action once.' );

	$state = $manager->pin( $rows, $context, 194, 2, $state['version'] );
	xfacets_same( array( array( 194 => 2 ), array( 168, 194, 111, 171, 167, 172, 193, 169, 170 ) ), array( $state['pins'], $state['order'] ), 'The pin holds position 2.' );

	$version = $state['version'];
	$state   = $manager->apply( $rows, $context, array( 168, 111, 171, 167, 172, 193, 169, 194, 170 ), $version );
	xfacets_same( array( array( 194 => 2 ), 194, $version ), array( $state['pins'], $state['order'][1], $state['version'] ), 'Apply keeps the pins; an identical Apply writes nothing.' );

	$state = $manager->unpin( $rows, $context, 194, $state['version'] );
	xfacets_same( array( array(), 194 ), array( $state['pins'], $state['order'][1] ), 'Unpin keeps the facet in place.' );
	$actions = count( $GLOBALS['xf_actions'] );
	$again   = $manager->unpin( $rows, $context, 194, $state['version'] );
	xfacets_same( array( $state, $actions ), array( $again, count( $GLOBALS['xf_actions'] ) ), 'Unpinning an unpinned facet changes nothing.' );

	$state = $manager->restore( $rows, $context, $state['version'] );
	xfacets_same( array( 'configured', 'configured', array( 168, 167, 111, 169, 170, 171, 172, 193, 194 ), array() ), array( $state['mode'], $state['source'], $state['order'], $state['pins'] ), 'Restore returns to the configured order.' );
	xfacets_same( 4, count( $GLOBALS['xf_actions'] ), 'Every real change fired the action; the no-ops did not.' );

	xfacets_same( 'xfacets_facet_order_invalid_pin', $manager->pin( $rows, $context, 181, 1, $state['version'] )->get_error_code(), 'The hidden category facet cannot be pinned.' );
	xfacets_same( 'xfacets_facet_order_invalid_pin', $manager->pin( $rows, $context, 111, 10, $state['version'] )->get_error_code(), 'A position beyond the list is rejected.' );
	xfacets_same( 'xfacets_facet_order_invalid', $manager->apply( $rows, $context, array( 168, 111 ), $state['version'] )->get_error_code(), 'Apply only takes a full permutation.' );
	xfacets_same( 'xfacets_facet_order_conflict', $manager->pin( $rows, $context, 111, 1, 1 )->get_error_code(), 'A stale version is a conflict.' );
	xfacets_same( array(), $GLOBALS['xf_post_meta'], 'The shared form was never written.' );
};

$tests['two_categories_sharing_a_form_and_two_languages_are_isolated'] = static function (): void {
	xf_reset();
	$rows    = xf_rows( '84' );
	$manager = xf_manager();
	$manager->apply( $rows, array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 ), array( 168, 111, 171, 167, 172, 193, 169, 194, 170 ), 0 );
	$store = new XFacets_Facet_Order_Store();
	$phones  = XFacets_Facet_Order_Resolver::effective( $rows, true, $store->get( 21, 84 ), null, false, false, '2026-09-29' );
	$clothes = XFacets_Facet_Order_Resolver::effective( $rows, true, $store->get( 24, 84 ), null, false, false, '2026-09-29' );
	$de      = XFacets_Facet_Order_Resolver::effective( $rows, true, $store->get( 88, 84 ), null, false, false, '2026-09-29' );
	xfacets_same( array( 'manual', 'configured', 'configured' ), array( $phones['source'], $clothes['source'], $de['source'] ), 'Only phones@en changed.' );
	xfacets_same( array( 'en', 'de', '' ), array( XFacets_Facet_Scope::term_language_key( 21 ), XFacets_Facet_Scope::term_language_key( 88 ), XFacets_Facet_Scope::term_language_key( 999 ) ), 'Term languages come from the provider.' );
};

$tests['report_positions_follow_the_effective_order'] = static function (): void {
	$rows = array_map( static fn( $r ) => $r + array( 'title' => $r['slug'] ), xf_rows( '84' ) );
	$ids  = XFacets_Facet_Usage_Revision::available_facet_ids( $rows );
	$response = array(
		'view' => 'facets', 'range' => 30, 'window' => array( 'start' => '2026-08-29', 'end' => '2026-09-27' ), 'through' => '2026-09-27',
		'missing_days' => 0, 'stale' => false, 'status' => 'ok', 'eligible_sessions' => 200, 'revisions' => 1, 'suggest' => true,
		'rows' => array_map( static fn( $id ) => array( 'facet_id' => $id, 'used_sessions' => 111 === $id ? 90 : 10, 'eligible_sessions' => 200, 'rate_bp' => 111 === $id ? 4500 : 500, 'sufficient' => true, 'consistent' => true ), $ids ),
	);
	$current = array( 168, 194, 111, 171, 167, 172, 193, 169, 170 );
	$report  = XFacets_Facet_Usage_Report::prepare( $rows, $response, array( 194 => 2 ), $current );
	xfacets_same( $current, $report['current_order'], 'The report shows the stored order as current.' );
	xfacets_same( 194, $report['suggested_order'][1], 'The suggestion honours the pin.' );
	xfacets_same( 3, array_values( array_filter( $report['rows'], static fn( $r ) => 111 === $r['facet_id'] ) )[0]['current_position'], 'Positions come from the effective order.' );
};

$tests['a_facet_is_shown_by_the_storefront_rule'] = static function (): void {
	// The same rule as `facet_has_options` in the storefront store.
	xfacets_same( true, XFacets_Facet_Order_Visibility::has_options( 'search', array() ), 'A Search facet needs no values.' );
	xfacets_same( false, XFacets_Facet_Order_Visibility::has_options( 'refinement_list', array() ), 'A list without values is shown.' );
	xfacets_same( false, XFacets_Facet_Order_Visibility::has_options( 'refinement_list', null ), 'A list without values is shown.' );
	xfacets_same( true, XFacets_Facet_Order_Visibility::has_options( 'refinement_list', array( 'red' => array( 'slug' => 'red', 'count' => 2 ) ) ), 'A list with a value is hidden.' );
	xfacets_same( false, XFacets_Facet_Order_Visibility::has_options( 'range', array() ), 'A range without bounds is shown.' );
	xfacets_same( false, XFacets_Facet_Order_Visibility::has_options( 'range', array( 0, 0 ) ), 'A 0..0 range is shown.' );
	xfacets_same( false, XFacets_Facet_Order_Visibility::has_options( 'range', array( '0', '0' ) ), 'A "0".."0" range is shown.' );
	xfacets_same( true, XFacets_Facet_Order_Visibility::has_options( 'range', array( 10, 50 ) ), 'A real range is hidden.' );
	xfacets_same( true, XFacets_Facet_Order_Visibility::has_options( 'range', array( 0, 50 ) ), 'A range from zero is hidden.' );
};

$tests['arranging_puts_shown_facets_first_and_keeps_pins_among_them'] = static function (): void {
	$row  = static fn( int $id, int $order ): array => array( 'id' => $id, 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'taxonomy', 'source_value' => 'pa_' . $id, 'show_when' => 'always', 'order' => $order );
	$rows = array( $row( 1, 0 ), $row( 2, 1 ), $row( 3, 2 ), $row( 4, 3 ), $row( 5, 4 ), $row( 6, 5 ) );

	xfacets_same( array( 1, 2, 3, 4, 5, 6 ), XFacets_Facet_Order_Manager::arrange( $rows, array( 1, 2, 3, 4, 5, 6 ), array(), array() ), 'Without hidden facets the order changed.' );
	// Jackets filters 2 and 4 have no values on trousers.
	xfacets_same( array( 1, 3, 5, 6, 2, 4 ), XFacets_Facet_Order_Manager::arrange( $rows, array( 1, 2, 3, 4, 5, 6 ), array(), array( 2, 4 ) ), 'Hidden facets are not last.' );
	xfacets_same( array( 1, 5, 3, 6, 2, 4 ), XFacets_Facet_Order_Manager::arrange( $rows, array( 1, 2, 3, 4, 5, 6 ), array( 5 => 2 ), array( 2, 4 ) ), 'A pin is not at its shown position.' );
	// A pin left on a facet that is now hidden holds no slot among the shown ones.
	xfacets_same( array( 1, 3, 5, 6, 2, 4 ), XFacets_Facet_Order_Manager::arrange( $rows, array( 1, 2, 3, 4, 5, 6 ), array( 2 => 1 ), array( 2, 4 ) ), 'A hidden pinned facet left a gap.' );
	// The render path re-applies every stored pin, so a change must first settle the scope on
	// what the page shows. Facet 2 was pinned first and facet 5 second; then 2 and 4 lost their
	// values. The page (reconcile, minus the hidden) shows 5, 1, 3, 6: facet 5 is first.
	$pins    = array( 2 => 1, 5 => 2 );
	$render  = XFacets_Facet_Order_Resolver::reconcile( $rows, array( 1, 2, 3, 4, 5, 6 ), $pins );
	$page    = array_values( array_diff( $render, array( 2, 4 ) ) );
	xfacets_same( array( 5, 1, 3, 6 ), $page, 'The fixture does not reproduce the shifted pin.' );
	$settled = XFacets_Facet_Order_Manager::settle( $render, $pins, array( 2, 4 ) );
	xfacets_same( array( 'order' => array( 5, 1, 3, 6, 2, 4 ), 'pins' => array( 5 => 1 ) ), $settled, 'Settling does not record what the page shows, or keeps a pin on a hidden facet.' );
	// What is stored now renders exactly as the editor showed it, pins included.
	xfacets_same( $settled['order'], XFacets_Facet_Order_Resolver::reconcile( $rows, $settled['order'], $settled['pins'] ), 'A settled scope renders differently from what was settled.' );
	xfacets_same( $page, array_values( array_diff( XFacets_Facet_Order_Resolver::reconcile( $rows, $settled['order'], $settled['pins'] ), array( 2, 4 ) ) ), 'Settling moved a facet on the page.' );
	// Without hidden facets nothing is re-anchored.
	xfacets_same( array( 'order' => $render, 'pins' => $pins ), XFacets_Facet_Order_Manager::settle( $render, $pins, array() ), 'A scope without hidden facets was changed.' );

	// Arranging is stable: doing it again changes nothing, and the storefront resolver agrees.
	$stored = XFacets_Facet_Order_Manager::arrange( $rows, array( 6, 5, 4, 3, 2, 1 ), array( 5 => 2 ), array( 2, 4 ) );
	xfacets_same( $stored, XFacets_Facet_Order_Manager::arrange( $rows, $stored, array( 5 => 2 ), array( 2, 4 ) ), 'Arranging twice differs.' );
	xfacets_same( $stored, XFacets_Facet_Order_Resolver::reconcile( $rows, $stored, array( 5 => 2 ) ), 'The storefront renders another order than the editor stored.' );
	// A facet added to the form later appears after everything stored, in configured order.
	xfacets_same( array_merge( $stored, array( 7 ) ), XFacets_Facet_Order_Resolver::reconcile( array_merge( $rows, array( $row( 7, 6 ) ) ), $stored, array( 5 => 2 ) ), 'A new facet was not appended.' );
	// A deleted facet is ignored.
	xfacets_same( array_values( array_diff( $stored, array( 3 ) ) ), XFacets_Facet_Order_Resolver::reconcile( array_values( array_filter( $rows, static fn( array $r ): bool => 3 !== $r['id'] ) ), $stored, array( 5 => 2 ) ), 'A deleted facet was not dropped.' );
};

/** XFT-213 AC11: a contextual-children facet is neither the scope nor ranked. */
function xf_contextual_child( array $changes = array() ): array {
	return array_replace( array( 'id' => 231, 'slug' => 'subcat', 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'taxonomy', 'source_value' => 'product_cat', 'show_when' => 'always', 'order' => 3, 'context_source_facet' => 181 ), $changes );
}

function xf_resolve_scope( array $rows, array $selected ): array {
	$site = xf_fixtures()['site'];

	return XFacets_Facet_Scope::resolve(
		array( 'language' => 'en', 'search_mode' => false, 'form_ids' => array( 84 ), 'selected' => $selected ),
		static fn( int $form ) => $rows,
		static fn( string $slug, string $lang ) => (int) ( $site['terms'][ $slug . '@' . $lang ] ?? 0 )
	);
}

$tests['xft213_pin_plus_linked_facet_is_scoped_and_two_unlinked_are_ambiguous'] = static function (): void {
	$scoped = array( 'scope' => array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 ) );
	$linked = array_merge( xf_rows( '84' ), array( xf_contextual_child() ) );

	xfacets_same( $scoped, xf_resolve_scope( $linked, array( 'cat' => array( 'phones' ) ) ), 'The pin with a linked contextual facet is not scoped.' );
	xfacets_same( $scoped, xf_resolve_scope( $linked, array( 'cat' => array( 'phones' ), 'subcat' => array( 'a', 'b' ), 'subcat_excluded' => array( 'c' ) ) ), 'Selections in the contextual facet changed the scope.' );
	xfacets_same( array( 'scope' => array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 ) ), xf_resolve_scope( xf_rows( '84' ), array( 'cat' => array( 'phones' ) ) ), 'The legacy form is no longer scoped.' );

	$unlinked = array_merge( xf_rows( '84' ), array( xf_contextual_child( array( 'show_when' => 'hidden', 'context_source_facet' => 0 ) ) ) );
	xfacets_same( array( 'unscoped' => 'ambiguous_category_facet' ), xf_resolve_scope( $unlinked, array( 'cat' => array( 'phones' ) ) ), 'Two unlinked category facets are not ambiguous.' );
	xfacets_same( array( 'unscoped' => 'ambiguous_category_facet' ), xf_resolve_scope( array_merge( xf_rows( '84' ), array( xf_contextual_child( array( 'context_source_facet' => 0 ) ) ) ), array( 'cat' => array( 'phones' ) ) ), 'An unlinked always category facet was taken for a contextual one.' );

	xfacets_true( XFacets_Facet_Scope::is_scope_category_row( xf_rows( '84' )[0] ), 'The legacy pin row (no context key) is not the scope.' );
	xfacets_false( XFacets_Facet_Scope::is_scope_category_row( xf_contextual_child() ), 'A contextual product_cat facet is the scope.' );
};

$tests['xft213_contextual_facet_is_rendered_and_keeps_its_configured_slot_like_search'] = static function (): void {
	$rows = array_merge( xf_rows( '84' ), array( xf_contextual_child() ) );

	xfacets_same( array( 168, 167, 111, 231, 169, 170, 171, 172, 193, 194 ), XFacets_Facet_Order_Suggester::configured_ids( $rows ), 'The contextual category facet is not rendered in its configured slot.' );
	xfacets_false( in_array( 231, XFacets_Facet_Order_Suggester::configured_ids( array_merge( xf_rows( '84' ), array( xf_contextual_child( array( 'context_source_facet' => 0 ) ) ) ) ), true ), 'An unlinked always category facet is rendered as a ranked facet.' );

	// Usage ranks by facet ID descending; 231 has the strongest usage but must not move.
	$usage = array();
	foreach ( array( 194 => 190, 193 => 180, 172 => 170, 171 => 160, 170 => 150, 169 => 140, 167 => 130, 111 => 120, 231 => 199 ) as $id => $used ) {
		$usage[ $id ] = array( 'used_sessions' => $used, 'eligible_sessions' => 200, 'sufficient' => true );
	}
	$suggested = XFacets_Facet_Order_Suggester::suggest( $rows, $usage );
	xfacets_same( array( 168, 194, 193, 231, 172, 171, 170, 169, 167, 111 ), $suggested, 'The contextual facet did not keep its configured position.' );
	// An explicit merchant pin still wins over the configured slot.
	xfacets_same( 231, XFacets_Facet_Order_Suggester::suggest( $rows, $usage, array( 231 => 2 ) )[1], 'A merchant pin on the contextual facet was ignored.' );
	// The manual order (reconcile) keeps an explicit position for the contextual facet.
	xfacets_same( array( 231, 168, 167, 111, 169, 170, 171, 172, 193, 194 ), XFacets_Facet_Order_Resolver::reconcile( $rows, array( 231, 168, 167, 111, 169, 170, 171, 172, 193, 194 ), array() ), 'The manual order dropped or moved the contextual facet.' );
};

xfacets_run( $tests, 'facet order' );

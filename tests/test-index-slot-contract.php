<?php
/**
 * Focused contract tests for managed physical index slots and fail-closed identity.
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
	private string $code;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code = (string) $code;
	}

	public function get_error_code(): string {
		return $this->code;
	}
}

$GLOBALS['xfacets_slot_options'] = array();
$GLOBALS['xfacets_slot_filter_calls'] = 0;

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['xfacets_slot_options'] )
		? $GLOBALS['xfacets_slot_options'][ $name ]
		: $default;
}
function get_home_url() { return 'https://www.shop.example/'; }
function apply_filters( $hook, $value ) {
	if ( 'xfacets_index_name' === $hook ) {
		++$GLOBALS['xfacets_slot_filter_calls'];
		return 'legacy-filtered-product';
	}

	return $value;
}
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
// The assignment is read through the authoritative SQL barrier; bridge it to this file's option stubs.
$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';

final class XFacets_Test_Slot_Indexable {
	use \XFacets\Indexables\XFacets_Has_Index_Name;

	public $slug = 'product';
}

function xfacets_slot_assignment_payload( int $slot ): array {
	$is_main = 1 === $slot;
	$product = sprintf( 'xfs-516-slot-%d-products', $slot );

	return array(
		'schema_version'       => 1,
		'assignment_revision'  => 1,
		'cache_server_id'      => 516,
		'slot'                 => $slot,
		'role'                 => $is_main ? 'main' : 'secondary',
		'label'                => $is_main ? 'Main' : 'Staging',
		'product_index'        => $product,
		'analytics_index'      => $is_main ? $product . '-search-analytics-v1' : null,
		'analytics_eligible'   => $is_main,
		'requires_full_sync'   => true,
		'index_mode'           => 'language_partitions_v1',
		'committed_manifest_revision' => null,
	);
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['missing_assignment_fails_closed_without_legacy_filter'] = static function (): void {
	$GLOBALS['xfacets_slot_options']     = array();
	$GLOBALS['xfacets_slot_filter_calls'] = 0;
	$indexable = new XFacets_Test_Slot_Indexable();

	xfacets_same(  '', $indexable->get_index_name(), 'A missing assignment derived a physical index identity.' );
	xfacets_same(  0, $GLOBALS['xfacets_slot_filter_calls'], 'The legacy naming filter was called without a managed assignment.' );
};

$tests['invalid_stored_assignment_fails_closed_without_legacy_filter'] = static function (): void {
	$tampered = xfacets_slot_assignment_payload( 1 );
	$tampered['product_index'] = 'legacy-filtered-product';
	$GLOBALS['xfacets_slot_options'] = array(
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME => $tampered,
	);
	$GLOBALS['xfacets_slot_filter_calls'] = 0;
	$indexable = new XFacets_Test_Slot_Indexable();

	xfacets_same(  '', $indexable->get_index_name(), 'A tampered assignment reached an Elasticsearch identity.' );
	xfacets_same(  0, $GLOBALS['xfacets_slot_filter_calls'], 'A tampered assignment fell back to the legacy naming filter.' );
};

$tests['valid_managed_assignment_is_exact_and_not_filterable'] = static function (): void {
	$GLOBALS['xfacets_slot_options'] = array(
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME => xfacets_slot_assignment_payload( 1 ),
	);
	$GLOBALS['xfacets_slot_filter_calls'] = 0;
	$indexable = new XFacets_Test_Slot_Indexable();

	xfacets_same(  'xfs-516-slot-1-products', $indexable->get_index_name(), 'Managed Main resolved the wrong product index.' );
	xfacets_same(  0, $GLOBALS['xfacets_slot_filter_calls'], 'Managed physical identity passed through the legacy filter.' );

	$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
	xfacets_true(  $assignment instanceof \XFacets\Indexables\XFacets_Index_Slot_Assignment, 'The valid assignment did not load.' );
	xfacets_same(  1, $assignment->slot(), 'The assignment changed slot.' );
	xfacets_same(  'main', $assignment->role(), 'Slot 1 is not Main.' );
	xfacets_true(  $assignment->analytics_eligible(), 'Main must be analytics eligible.' );
	xfacets_true(  $assignment->requires_full_sync(), 'Initial assignment must retain the full-sync requirement.' );
	xfacets_same( 'language_partitions_v1', $assignment->index_mode(), 'The current assignment changed its partition mode.' );
	xfacets_same(  null, $assignment->committed_manifest_revision(), 'A legacy assignment bound a manifest.' );
};

$tests['twelve_key_legacy_assignment_is_rejected_without_rewriting_stored_bytes'] = static function (): void {
	$old = xfacets_slot_assignment_payload( 1 );
	$old['index_mode'] = 'legacy_v1';
	$raw = serialize( $old );
	xfacets_error( \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $old ), 'xfacets_index_slot_invalid_index_mode', 'A retired mode was accepted.' );
	xfacets_error( \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_raw( $raw ), 'xfacets_index_slot_invalid_index_mode', 'A stored retired mode was accepted.' );
	$GLOBALS['xfacets_slot_options'] = array( \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME => $old );
	xfacets_same( null, \XFacets\Indexables\XFacets_Index_Slot_Assignment::current(), 'Retired mode reopened managed access.' );
	xfacets_same( $raw, serialize( get_option( \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ) ), 'Refusal rewrote stored bytes.' );
};

$tests['ten_key_assignment_is_rejected_without_rewriting_stored_bytes'] = static function (): void {
	$old = xfacets_slot_assignment_payload( 1 );
	unset( $old['index_mode'], $old['committed_manifest_revision'] );
	$raw = serialize( $old );
	xfacets_error( \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $old ), 'xfacets_index_slot_invalid_schema', 'The retired ten-key assignment was accepted.' );
	xfacets_error( \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_raw( $raw ), 'xfacets_index_slot_invalid_schema', 'The retired stored shape was accepted.' );
	$GLOBALS['xfacets_slot_options'] = array( \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME => $old );
	xfacets_same( null, \XFacets\Indexables\XFacets_Index_Slot_Assignment::current(), 'Retired shape reopened managed access.' );
	xfacets_same( $raw, serialize( $GLOBALS['xfacets_slot_options'][\XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME] ), 'Reading a retired assignment silently migrated or erased it.' );
};

$tests['missing_either_binding_key_is_invalid_for_current_shape'] = static function (): void {
	foreach ( array( 'index_mode', 'committed_manifest_revision' ) as $key ) {
		$payload = xfacets_slot_assignment_payload( 1 );
		unset( $payload[$key] );
		xfacets_error( \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $payload ), 'xfacets_index_slot_invalid_schema', 'A partial binding shape was accepted.' );
	}
};

$tests['language_partition_assignment_binds_mode_and_manifest_revision'] = static function (): void {
	$payload = xfacets_slot_assignment_payload( 1 );
	$payload['index_mode'] = 'language_partitions_v1';
	$payload['committed_manifest_revision'] = 12;
	$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $payload );

	xfacets_true( ! is_wp_error( $assignment ), 'A valid language-partition assignment was rejected.' );
	xfacets_true( $assignment->uses_language_partitions(), 'The partition mode was not retained.' );
	xfacets_same( 12, $assignment->committed_manifest_revision(), 'The committed manifest revision drifted.' );

	$payload['committed_manifest_revision'] = 0;
	xfacets_error(
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $payload ),
		'xfacets_index_slot_invalid_manifest_revision',
		'A non-positive manifest revision was accepted.'
	);

	$payload['index_mode'] = 'legacy_v1';
	$payload['committed_manifest_revision'] = 12;
	xfacets_error(
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $payload ),
		'xfacets_index_slot_invalid_index_mode',
		'A retired mode assignment was accepted.'
	);
};

$tests['secondary_slots_are_valid_products_but_never_analytics'] = static function (): void {
	foreach ( array( 2, 3 ) as $slot ) {
		$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_slot_assignment_payload( $slot ) );
		xfacets_true(  ! is_wp_error( $assignment ), 'A valid secondary product slot was rejected.' );
		xfacets_same(  'secondary', $assignment->role(), 'A secondary slot became Main.' );
		xfacets_same(  null, $assignment->analytics_index(), 'A secondary assignment received an analytics name.' );
		xfacets_true(  ! $assignment->analytics_eligible(), 'A secondary assignment became analytics eligible.' );
	}
};

$tests['slot_limit_unique_main_and_exact_names_are_revalidated'] = static function (): void {
	$slot_four = xfacets_slot_assignment_payload( 3 );
	$slot_four['slot'] = 4;
	xfacets_error( 
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $slot_four ),
		'xfacets_index_slot_invalid_identity',
		'A fourth slot was accepted.'
	);

	$second_main = xfacets_slot_assignment_payload( 2 );
	$second_main['role'] = 'main';
	$second_main['analytics_eligible'] = true;
	$second_main['analytics_index'] = $second_main['product_index'] . '-search-analytics-v1';
	xfacets_error( 
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $second_main ),
		'xfacets_index_slot_assignment_mismatch',
		'A secondary slot was accepted as a second Main.'
	);

	$tampered = xfacets_slot_assignment_payload( 1 );
	$tampered['product_index'] = 'xfs-516-slot-1-products*';
	xfacets_error( 
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( $tampered ),
		'xfacets_index_slot_assignment_mismatch',
		'A wildcard product name from the protected payload was trusted.'
	);
};

$tests['main_analytics_name_is_exact'] = static function (): void {
	$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_array( xfacets_slot_assignment_payload( 1 ) );

	xfacets_same( 
		'xfs-516-slot-1-products-search-analytics-v1',
		$assignment->analytics_index(),
		'Main analytics name drifted.'
	);
	xfacets_same( 
		array( 'cache_server_id' => 516, 'slot' => 1 ),
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::parse_managed_product_index( 'xfs-516-slot-1-products' ),
		'Managed product parsing drifted.'
	);
	xfacets_same( 
		null,
		\XFacets\Indexables\XFacets_Index_Slot_Assignment::parse_managed_product_index( 'xfs-516-slot-1-products*' ),
		'A wildcard managed name was parsed.'
	);
};

xfacets_run( $tests, 'index-slot client tests' );

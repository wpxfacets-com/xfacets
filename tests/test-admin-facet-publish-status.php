<?php
/** Regression: both configuration datastores persist the standard WordPress publish status. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

class WC_Data_Store_WP {
	protected function get_props_to_update( $item, $props ) { return array(); }
}
interface WC_Object_Data_Store_Interface {}
function get_current_user_id() { return 1; }
function is_wp_error( $value ) { return false; }
function wp_insert_post( $data, $return_error = false ) {
	$GLOBALS['inserted_configuration'] = $data;
	return $data['ID'] ?: 1;
}

require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-facet-datastore.php';
require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-filter-form-datastore.php';

final class Configuration_Fixture {
	public function __construct( private int $id, private string $changed_property ) {}
	public function get_changes() { return array( $this->changed_property => 'Fixture' ); }
	public function get_id() { return $this->id; }
	public function set_id( $id ) { $this->id = $id; }
	public function get_title() { return 'Fixture'; }
	public function get_slug() { return 'fixture'; }
	public function get_name() { return 'Fixture'; }
	public function save_meta_data() {}
	public function apply_changes() {}
}

$cases = array(
	array( new \XFacets\Datastores\XFacets_Facet_Datastore(), 'title', 'xfacets_facet' ),
	array( new \XFacets\Datastores\XFacets_Filter_Form_Datastore(), 'name', 'xfacets_filter_form' ),
);
foreach ( $cases as list( $store, $property, $post_type ) ) {
	foreach ( array( 'create' => 0, 'update' => 7 ) as $operation => $id ) {
		$item = new Configuration_Fixture( $id, $property );
		$store->$operation( $item );
		$written = $GLOBALS['inserted_configuration'];
		if ( 'publish' !== $written['post_status'] || $post_type !== $written['post_type'] || $id !== $written['ID'] ) {
			throw new RuntimeException( 'Configuration create/update must persist publish on the expected post.' );
		}
	}
}
echo "PASS: both datastores create/update using publish (4 cases).\n";

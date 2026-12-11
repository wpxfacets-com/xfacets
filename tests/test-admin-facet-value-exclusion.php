<?php
/**
 * XFT-183: the per-facet "Enable value exclusion" option.
 *
 * Runs the production facet model, facet subclasses, factory, facet datastore, the admin
 * editor's save path (shared by the AJAX save and the JSON import) and the storefront state
 * mapping against an in-memory WordPress post/meta store. Only WordPress and the two WooCommerce
 * base classes are stubbed; the stubs follow WooCommerce's change tracking and meta rules.
 *
 * Run with: php tests/test-admin-facet-value-exclusion.php
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

// --- WordPress post/meta store ---------------------------------------------------------------

$GLOBALS['xf183_posts'] = array();
$GLOBALS['xf183_meta']  = array();

function xf183_reset() {
	$GLOBALS['xf183_posts'] = array();
	$GLOBALS['xf183_meta']  = array();
}

function get_post( $id ) {
	return $GLOBALS['xf183_posts'][ (int) $id ] ?? null;
}

function wp_insert_post( $data, $wp_error = false ) {
	$id = (int) ( $data['ID'] ?? 0 );
	if ( ! $id ) {
		$id = count( $GLOBALS['xf183_posts'] ) + 100;
	}
	$GLOBALS['xf183_posts'][ $id ] = (object) array(
		'ID'         => $id,
		'post_type'  => $data['post_type'],
		'post_title' => $data['post_title'],
		'post_name'  => $data['post_name'],
	);

	return $id;
}

function get_post_meta( $id, $key, $single = false ) {
	// WordPress returns '' for a missing single value, and unserializes stored arrays.
	return $GLOBALS['xf183_meta'][ (int) $id ][ $key ] ?? '';
}

function update_post_meta( $id, $key, $value ) {
	// WordPress stores scalars as strings: true becomes '1' and false ''.
	if ( is_bool( $value ) ) {
		$value = $value ? '1' : '';
	} elseif ( is_int( $value ) || is_float( $value ) ) {
		$value = (string) $value;
	}
	$GLOBALS['xf183_meta'][ (int) $id ][ $key ] = $value;

	return true;
}

function delete_post_meta( $id, $key ) {
	unset( $GLOBALS['xf183_meta'][ (int) $id ][ $key ] );

	return true;
}

function metadata_exists( $type, $id, $key ) {
	return isset( $GLOBALS['xf183_meta'][ (int) $id ] ) && array_key_exists( $key, $GLOBALS['xf183_meta'][ (int) $id ] );
}

function wp_slash( $value ) {
	return $value;
}

function get_current_user_id() {
	return 1;
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function absint( $value ) {
	return abs( (int) $value );
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function sanitize_title( $title ) {
	return strtolower( trim( preg_replace( '/[^A-Za-z0-9]+/', '-', (string) $title ), '-' ) );
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function wp_unique_post_slug( $slug, $id, $status, $type, $parent ) {
	return $slug;
}

function add_action( ...$args ) {}

function xfacets_get_facet_prefix() {
	return 'f_';
}

function xfacets_sanitize_show_when( $value ) {
	return in_array( $value, array( 'always', 'hidden', 'search_only' ), true ) ? $value : 'always';
}

class WP_Error {}

function get_query_var( $name ) {
	return null;
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}

/** Search field validation has its own suite; any list is canonical here. */
class XFacets_Search_Config_Repository {
	public function canonicalize_fields( $fields ) {
		return array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 1, 'match' => 'words' ) );
	}
}

// --- WooCommerce base classes (WC_Data / WC_Data_Store_WP change tracking) -------------------

class WC_Data {
	protected $id          = 0;
	protected $data        = array();
	protected $changes     = array();
	protected $object_read = false;
	protected $default_data = array();
	protected $data_store;

	public function __construct( $read = 0 ) {
		$this->default_data = $this->data;
	}

	public function get_id() {
		return $this->id;
	}

	public function set_id( $id ) {
		$this->id = absint( $id );
	}

	public function set_defaults() {
		$this->data    = $this->default_data;
		$this->changes = array();
		$this->set_object_read( false );
	}

	public function set_object_read( $read = true ) {
		$this->object_read = (bool) $read;
	}

	public function set_props( $props, $context = 'set' ) {
		foreach ( $props as $prop => $value ) {
			$setter = "set_$prop";
			if ( is_callable( array( $this, $setter ) ) ) {
				$this->{$setter}( $value );
			}
		}
	}

	protected function set_prop( $prop, $value ) {
		if ( array_key_exists( $prop, $this->data ) ) {
			if ( true === $this->object_read ) {
				if ( $value !== $this->data[ $prop ] || array_key_exists( $prop, $this->changes ) ) {
					$this->changes[ $prop ] = $value;
				}
			} else {
				$this->data[ $prop ] = $value;
			}
		}
	}

	protected function get_prop( $prop, $context = 'view' ) {
		if ( array_key_exists( $prop, $this->data ) ) {
			return array_key_exists( $prop, $this->changes ) ? $this->changes[ $prop ] : $this->data[ $prop ];
		}

		return null;
	}

	public function get_changes() {
		return $this->changes;
	}

	public function apply_changes() {
		$this->data    = array_replace_recursive( $this->data, $this->changes );
		$this->changes = array();
	}

	public function read_meta_data() {}

	public function save_meta_data() {}

	public function save() {
		if ( $this->get_id() ) {
			$this->data_store->update( $this );
		} else {
			$this->data_store->create( $this );
		}

		return $this->get_id();
	}
}

class WC_Data_Store_WP {
	protected $must_exist_meta_keys = array();

	protected function get_props_to_update( $object, $meta_key_to_props, $meta_type = 'post' ) {
		$props_to_update = array();
		$changed_props   = $object->get_changes();
		foreach ( $meta_key_to_props as $meta_key => $prop ) {
			if ( array_key_exists( $prop, $changed_props ) || ! metadata_exists( $meta_type, $object->get_id(), $meta_key ) ) {
				$props_to_update[ $meta_key ] = $prop;
			}
		}

		return $props_to_update;
	}

	protected function update_or_delete_post_meta( $object, $meta_key, $meta_value ) {
		if ( in_array( $meta_value, array( array(), '' ), true ) && ! in_array( $meta_key, $this->must_exist_meta_keys, true ) ) {
			return delete_post_meta( $object->get_id(), $meta_key );
		}

		return update_post_meta( $object->get_id(), $meta_key, $meta_value );
	}
}

interface WC_Object_Data_Store_Interface {}

// --- Production code -------------------------------------------------------------------------

$root = dirname( __DIR__ );
require_once __DIR__ . '/lib/assertions.php';
require_once $root . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once $root . '/includes/enums/class-xfacets-enum-facet-type.php';
require_once $root . '/includes/enums/class-xfacets-enum-facet-display-type.php';
require_once $root . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once $root . '/includes/enums/class-xfacets-enum-facet-source-value.php';
require_once $root . '/includes/datastores/class-xfacets-facet-datastore.php';
require_once $root . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once $root . '/includes/models/facets/class-xfacets-facet.php';
require_once $root . '/includes/models/facets/class-xfacets-refinement-list-facet.php';
require_once $root . '/includes/models/facets/class-xfacets-range-facet.php';
require_once $root . '/includes/models/facets/class-xfacets-rating-facet.php';
require_once $root . '/includes/models/facets/class-xfacets-search-facet.php';
require_once $root . '/includes/factories/xfacets-factory-functions.php';
require_once $root . '/includes/mappings/xfacets-map-functions.php';
require_once $root . '/includes/admin/class-xfacets-admin-filter-forms.php';

use XFacets\Models\Facets\XFacets_Facet;

// --- Helpers ---------------------------------------------------------------------------------

/**
 * A facet as the editor posts it: jQuery serializes booleans as the strings "true"/"false".
 */
function xf183_post( array $overrides = array() ) {
	return array_merge(
		array(
			'id'                  => 0,
			'title'               => 'Brand',
			'slug'                => 'brand',
			'source'              => 'taxonomy',
			'display_type'        => 'checkbox',
			'show_when'           => 'always',
			'show_see_more'       => 'false',
			'limit_visible_terms' => '20',
			'order'               => '0',
			'source_value'        => array( 'taxonomy' => 'product_brand', 'woocommerce' => '', 'meta_field' => '' ),
		),
		$overrides
	);
}

function xf183_save( array $post ) {
	$facet = XFacets_Admin_Filter_Forms::save_posted_facet( $post, 7 );
	if ( ! $facet instanceof XFacets_Facet ) {
		xfacets_fail( 'The editor save returned no facet.' );
	}

	return $facet->get_id();
}

/** A fresh read through the factory, as the editor and storefront load it. */
function xf183_reload( $id ) {
	return xfacets_factory_create_facet( $id );
}

/** The storefront `data-state` facet entry, decoded like the browser does. */
function xf183_storefront( $facet ) {
	$state = json_decode( (string) json_encode( xfacets_map_facets_to_app_state( array( $facet ) ) ), true );

	return $state[ $facet->get_slug() ];
}

// --- Tests -----------------------------------------------------------------------------------

$tests = array(
	'a new facet defaults off in the model, the editor and the storefront' => function () {
		xf183_reset();
		$blank = new XFacets_Facet();
		xfacets_false( $blank->get_enable_exclude(), 'A blank facet must default off.' );

		$id    = xf183_save( xf183_post() );
		$facet = xf183_reload( $id );
		xfacets_false( $facet->get_enable_exclude(), 'A facet saved without the option must be off.' );
		xfacets_same( false, $facet->to_admin_array()['enable_exclude'], 'Editor payload must carry the off value.' );
		xfacets_same( false, xf183_storefront( $facet )['enable_exclude'], 'Storefront state must carry the off value.' );
	},
	'a facet saved before the option existed reads off' => function () {
		xf183_reset();
		$id = xf183_save( xf183_post() );
		unset( $GLOBALS['xf183_meta'][ $id ]['_enable_exclude'] );
		xfacets_false( metadata_exists( 'post', $id, '_enable_exclude' ), 'Fixture must start without the meta key.' );
		$facet = xf183_reload( $id );
		xfacets_false( $facet->get_enable_exclude(), 'Missing meta must read as off.' );
		xfacets_same( false, xf183_storefront( $facet )['enable_exclude'], 'Missing meta must not offer the control.' );
	},
	'enabling saves, reloads and reaches the storefront configuration' => function () {
		xf183_reset();
		$id = xf183_save( xf183_post( array( 'enable_exclude' => 'true' ) ) );
		xfacets_same( '1', $GLOBALS['xf183_meta'][ $id ]['_enable_exclude'], 'The option must persist as post meta.' );
		$facet = xf183_reload( $id );
		xfacets_same( 'XFacets\Models\Facets\XFacets_Refinement_List_Facet', get_class( $facet ), 'Checkbox facets load as refinement lists.' );
		xfacets_true( $facet->get_enable_exclude(), 'The saved option must reload.' );
		xfacets_true( $facet->is_value_exclusion_enabled(), 'A checkbox facet must offer the control.' );
		xfacets_same( true, $facet->to_admin_array()['enable_exclude'], 'Editor payload must reload the value.' );
		$state = xf183_storefront( $facet );
		xfacets_same( true, $state['enable_exclude'], 'Storefront state must carry the option.' );
		xfacets_same( 'refinement_list', $state['type'], 'Storefront state type changed.' );
		xfacets_same( 'checkbox', $state['display_type'], 'Storefront state display type changed.' );
	},
	'turning it off again persists off without touching the selections contract' => function () {
		xf183_reset();
		$id = xf183_save( xf183_post( array( 'enable_exclude' => 'true' ) ) );
		xf183_save( xf183_post( array( 'id' => $id, 'enable_exclude' => 'false' ) ) );
		$facet = xf183_reload( $id );
		xfacets_false( $facet->get_enable_exclude(), 'Turning the option off must persist.' );
		$state = xf183_storefront( $facet );
		xfacets_same( false, $state['enable_exclude'], 'Storefront must stop offering the control.' );
		xfacets_true( array_key_exists( 'selected_values_excluded', $state ), 'The exclusion selection must stay in the state contract.' );
	},
	'only explicit true values enable it; malformed input stays off' => function () {
		$on  = array( true, 1, '1', 'true', 'TRUE', 'yes', 'on', ' On ' );
		$off = array( false, 0, '0', '', 'false', 'no', 'off', 'enabled', '2', null, array( 'true' ), array(), 1.0, new stdClass() );
		foreach ( $on as $value ) {
			xf183_reset();
			$facet = xf183_reload( xf183_save( xf183_post( array( 'enable_exclude' => $value ) ) ) );
			xfacets_true( $facet->get_enable_exclude(), 'Should enable: ' . var_export( $value, true ) );
		}
		foreach ( $off as $value ) {
			xf183_reset();
			$facet = xf183_reload( xf183_save( xf183_post( array( 'enable_exclude' => $value ) ) ) );
			xfacets_false( $facet->get_enable_exclude(), 'Should stay off: ' . json_encode( $value ) );
			xfacets_same( '', $GLOBALS['xf183_meta'][ $facet->get_id() ]['_enable_exclude'] ?? '', 'Off must not store a truthy meta value.' );
		}
	},
	'malformed stored meta reads off' => function () {
		foreach ( array( 'false', '0', 'no', array( 'true' ), 'garbage' ) as $stored ) {
			xf183_reset();
			$id = xf183_save( xf183_post() );
			$GLOBALS['xf183_meta'][ $id ]['_enable_exclude'] = $stored;
			xfacets_false( xf183_reload( $id )->get_enable_exclude(), 'Stored ' . json_encode( $stored ) . ' must read as off.' );
		}
	},
	'unsupported display types never store or expose the option' => function () {
		$cases = array(
			'radio'        => array( 'display_type' => 'radio' ),
			'rating'       => array( 'source' => 'woocommerce', 'display_type' => 'rating', 'source_value' => array( 'woocommerce' => 'rating' ) ),
			'slider'       => array( 'source' => 'woocommerce', 'display_type' => 'slider', 'source_value' => array( 'woocommerce' => '_price' ) ),
			'single_range' => array( 'source' => 'woocommerce', 'display_type' => 'single_range', 'source_value' => array( 'woocommerce' => '_price' ) ),
		);
		foreach ( $cases as $label => $overrides ) {
			xf183_reset();
			$id    = xf183_save( xf183_post( array_merge( $overrides, array( 'enable_exclude' => 'true' ) ) ) );
			$facet = xf183_reload( $id );
			xfacets_false( $facet->get_enable_exclude(), "$label must not store the option." );
			xfacets_same( false, xf183_storefront( $facet )['enable_exclude'], "$label must not expose the control." );
		}
	},
	'a stale stored flag on an unsupported type never reaches the storefront' => function () {
		foreach ( array( 'radio', 'rating', 'slider', 'search' ) as $display_type ) {
			xf183_reset();
			$id = xf183_save( xf183_post( array( 'enable_exclude' => 'true' ) ) );
			// A direct meta edit or a type change made outside the editor leaves the old flag.
			$GLOBALS['xf183_meta'][ $id ]['_display_type'] = $display_type;
			$GLOBALS['xf183_meta'][ $id ]['_type']         = xfacets_map_display_type_to_ui_facet_type( $display_type );
			$facet = xf183_reload( $id );
			xfacets_true( $facet->get_enable_exclude(), 'Fixture keeps the stale stored flag.' );
			xfacets_false( $facet->is_value_exclusion_enabled(), "$display_type must not offer the control." );
			xfacets_same( false, xf183_storefront( $facet )['enable_exclude'], "$display_type storefront state must be off." );
			xfacets_same( false, $facet->to_admin_array()['enable_exclude'], "$display_type editor state must be off." );
			// Saving it in the editor clears the stale flag for good.
			$posted = json_decode( (string) json_encode( $facet->to_admin_array() ), true );
			$posted['enable_exclude'] = 'true';
			xf183_save( $posted );
			xfacets_false( xf183_reload( $id )->get_enable_exclude(), "$display_type save must clear the stale flag." );
		}
	},
	'a Search facet posted with the option stays off' => function () {
		xf183_reset();
		$id    = xf183_save( xf183_post( array( 'source' => 'search_fields', 'display_type' => 'checkbox', 'search_fields' => array(), 'enable_exclude' => 'true' ) ) );
		$facet = xf183_reload( $id );
		xfacets_same( 'search', $facet->get_display_type(), 'A search_fields facet is forced to the search display type.' );
		xfacets_false( $facet->get_enable_exclude(), 'A Search facet must not store the option.' );
		xfacets_same( false, xf183_storefront( $facet )['enable_exclude'], 'A Search facet must not expose the control.' );
	},
	'every checkbox source is eligible, including WooCommerce yes/no' => function () {
		$sources = array(
			array( 'source' => 'taxonomy', 'source_value' => array( 'taxonomy' => 'product_cat' ) ),
			array( 'source' => 'product_attribute', 'source_value' => array( 'product_attribute' => 'pa_color' ) ),
			array( 'source' => 'meta_field', 'source_value' => array( 'meta_field' => '_xft_code' ) ),
			array( 'source' => 'product_specification', 'source_value' => array( 'product_specification' => '12' ) ),
			array( 'source' => 'woocommerce', 'source_value' => array( 'woocommerce' => 'on-sale' ) ),
			array( 'source' => 'woocommerce', 'source_value' => array( 'woocommerce' => 'stock' ) ),
			array( 'source' => 'woocommerce', 'source_value' => array( 'woocommerce' => 'favorites' ) ),
		);
		foreach ( $sources as $overrides ) {
			xf183_reset();
			$facet = xf183_reload( xf183_save( xf183_post( array_merge( $overrides, array( 'enable_exclude' => 'true' ) ) ) ) );
			$label = $overrides['source'] . ':' . current( $overrides['source_value'] );
			xfacets_true( $facet->is_value_exclusion_enabled(), "$label checkbox must offer the control." );
			xfacets_same( true, xf183_storefront( $facet )['enable_exclude'], "$label storefront must carry it." );
		}
	},
	'export then import keeps the option; an older export imports it off' => function () {
		xf183_reset();
		$on  = xf183_save( xf183_post( array( 'slug' => 'brand', 'enable_exclude' => 'true' ) ) );
		$off = xf183_save( xf183_post( array( 'slug' => 'color', 'title' => 'Color', 'source_value' => array( 'taxonomy' => 'pa_color' ) ) ) );
		// The export file is `to_admin_array()` JSON; the import posts each decoded facet through
		// the same save as the editor, after deleting the old facets.
		$file = json_decode( (string) json_encode( array( xf183_reload( $on )->to_admin_array(), xf183_reload( $off )->to_admin_array() ) ), true );
		xfacets_same( true, $file[0]['enable_exclude'], 'Export must carry the enabled option.' );
		xfacets_same( false, $file[1]['enable_exclude'], 'Export must carry the disabled option.' );
		xf183_reset();
		foreach ( $file as $index => $exported ) {
			$exported['id'] = 0;
			$file[ $index ]['new_id'] = xf183_save( $exported );
		}
		xfacets_true( xf183_reload( $file[0]['new_id'] )->get_enable_exclude(), 'Import must restore the enabled option.' );
		xfacets_false( xf183_reload( $file[1]['new_id'] )->get_enable_exclude(), 'Import must keep the disabled option off.' );

		$legacy = $file[0];
		unset( $legacy['enable_exclude'], $legacy['new_id'] );
		$legacy['id'] = 0;
		xfacets_false( xf183_reload( xf183_save( $legacy ) )->get_enable_exclude(), 'A pre-option export must import off.' );
	},
	'numeric value rows survive a selected or excluded neighbour' => function () {
		xf183_reset();
		$id = xf183_save( xf183_post( array( 'slug' => 'size', 'source' => 'meta_field', 'source_value' => array( 'meta_field' => '_size' ), 'enable_exclude' => 'true' ) ) );
		foreach ( array( 'selected_values', 'selected_values_excluded' ) as $property ) {
			$facet = xf183_reload( $id );
			$facet->$property = array( '1' );
			$response = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
			$response->aggregations = array( 'not_filtered' => array( 'size' => array( 'buckets' => array(
				array( 'key' => '0', 'doc_count' => 3 ),
				array( 'key' => '1', 'doc_count' => 2 ),
				array( 'key' => '2', 'doc_count' => 1 ),
			) ) ) );
			$facet->set_facet_items( $response );
			// The selected or excluded value comes first; every bucket keeps its row and count.
			xfacets_same( array( array( '1', 2 ), array( 0, 3 ), array( 2, 1 ) ), array_map( fn( $row ) => array( $row['slug'], $row['count'] ), $facet->values ), "$property rows" );
			xfacets_same( array( 0, 1, 2 ), array_keys( $facet->values ), "$property must be a list" );
		}
	},
	'the option leaves request exclusions and their query contract alone' => function () {
		xf183_reset();
		$id = xf183_save( xf183_post() );
		$_REQUEST = array( 'f_brand_excluded' => 'acme,0' );
		$facet = xf183_reload( $id );
		$facet->set_selected_values_from_request();
		xfacets_false( $facet->is_value_exclusion_enabled(), 'Fixture facet has the control off.' );
		xfacets_same( array( 'acme', '0' ), $facet->selected_values_excluded, 'URL exclusions must still be read with the control off.' );
		xfacets_same( array( 'acme', '0' ), xfacets_map_facet_to_ui( $facet )['selected_values_excluded'], 'URL exclusions must still reach the UI payload.' );
		$_REQUEST = array();
	},
);

xfacets_run( $tests, 'admin facet value exclusion' );

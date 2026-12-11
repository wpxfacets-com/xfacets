<?php
/**
 * XFT-234: the per-facet value layout, "Show values as buttons".
 *
 * Same harness as the XFT-183 exclusion and XFT-188 swatch options (production facet model,
 * subclasses, factory, datastore, the editor's save path shared by AJAX and import, and the
 * storefront state mapping over an in-memory post/meta store). Only checkbox and radio lists over a
 * taxonomy, a product attribute, a meta field or a product specification can store or expose
 * `buttons`; everything else, missing meta and older files read `list`. A facet stored with buttons
 * never stores or exposes swatches or the value-exclusion control.
 *
 * Run with: php tests/test-admin-facet-value-layout.php
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

// --- WordPress post/meta store ---------------------------------------------------------------

$GLOBALS['xf234_posts'] = array();
$GLOBALS['xf234_meta']  = array();

function xf234_reset() {
	$GLOBALS['xf234_posts'] = array();
	$GLOBALS['xf234_meta']  = array();
}

function get_post( $id ) {
	return $GLOBALS['xf234_posts'][ (int) $id ] ?? null;
}

function get_term_by( $field, $value, $taxonomy ) {
	if ( 'slug' === $field && 't-and-s' === $value && 'product_brand' === $taxonomy ) {
		return (object) array( 'term_id' => 12, 'slug' => $value, 'name' => 'T&amp;S' );
	}
	return false;
}

function wp_insert_post( $data, $wp_error = false ) {
	$id = (int) ( $data['ID'] ?? 0 );
	if ( ! $id ) {
		$id = count( $GLOBALS['xf234_posts'] ) + 100;
	}
	$GLOBALS['xf234_posts'][ $id ] = (object) array(
		'ID'         => $id,
		'post_type'  => $data['post_type'],
		'post_title' => $data['post_title'],
		'post_name'  => $data['post_name'],
	);

	return $id;
}

function get_post_meta( $id, $key, $single = false ) {
	// WordPress returns '' for a missing single value, and unserializes stored arrays.
	return $GLOBALS['xf234_meta'][ (int) $id ][ $key ] ?? '';
}

function update_post_meta( $id, $key, $value ) {
	// WordPress stores scalars as strings: true becomes '1' and false ''.
	if ( is_bool( $value ) ) {
		$value = $value ? '1' : '';
	} elseif ( is_int( $value ) || is_float( $value ) ) {
		$value = (string) $value;
	}
	$GLOBALS['xf234_meta'][ (int) $id ][ $key ] = $value;

	return true;
}

function delete_post_meta( $id, $key ) {
	unset( $GLOBALS['xf234_meta'][ (int) $id ][ $key ] );

	return true;
}

function metadata_exists( $type, $id, $key ) {
	return isset( $GLOBALS['xf234_meta'][ (int) $id ] ) && array_key_exists( $key, $GLOBALS['xf234_meta'][ (int) $id ] );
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
function xf234_post( array $overrides = array() ) {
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

function xf234_save( array $post ) {
	$facet = XFacets_Admin_Filter_Forms::save_posted_facet( $post, 7 );
	if ( ! $facet instanceof XFacets_Facet ) {
		xfacets_fail( 'The editor save returned no facet.' );
	}

	return $facet->get_id();
}

/** A fresh read through the factory, as the editor and storefront load it. */
function xf234_reload( $id ) {
	return xfacets_factory_create_facet( $id );
}

/** The storefront `data-state` facet entry, decoded like the browser does. */
function xf234_storefront( $facet ) {
	$state = json_decode( (string) json_encode( xfacets_map_facets_to_app_state( array( $facet ) ) ), true );

	return $state[ $facet->get_slug() ];
}

// --- Tests ---------------------------------------------------------------------------------

/** A size facet over a product attribute, as the editor posts it. */
function xf234_size( array $overrides = array() ) {
	return xf234_post( array_merge( array( 'title' => 'Size', 'slug' => 'size', 'source' => 'product_attribute', 'source_value' => array( 'product_attribute' => 'pa_size' ) ), $overrides ) );
}

$tests = array(
	'new and pre-existing facets default to a list everywhere' => function () {
		xf234_reset();
		$blank = new XFacets_Facet();
		xfacets_same( array( 'list', 'list', false ), array( $blank->get_value_layout(), $blank->get_effective_value_layout(), $blank->is_button_layout() ), 'A blank facet is a list.' );
		$id = xf234_save( xf234_size() );
		xfacets_same( 'list', $GLOBALS['xf234_meta'][ $id ]['_value_layout'], 'A save without the key stores a list.' );
		unset( $GLOBALS['xf234_meta'][ $id ]['_value_layout'] );
		$facet = xf234_reload( $id );
		xfacets_same( 'list', $facet->get_value_layout(), 'Missing meta reads a list.' );
		xfacets_same( 'list', $facet->to_admin_array()['value_layout'], 'Editor payload is a list.' );
		xfacets_same( 'list', xf234_storefront( $facet )['value_layout'], 'Storefront state is a list.' );
	},
	'checkbox and radio lists over every eligible source store and expose buttons' => function () {
		foreach ( array(
			'attribute checkbox'     => array(),
			'attribute radio'        => array( 'display_type' => 'radio' ),
			'taxonomy checkbox'      => array( 'source' => 'taxonomy', 'source_value' => array( 'taxonomy' => 'product_brand' ) ),
			'meta checkbox'          => array( 'source' => 'meta_field', 'source_value' => array( 'meta_field' => 'shoe_size' ) ),
			'meta radio'             => array( 'source' => 'meta_field', 'display_type' => 'radio', 'source_value' => array( 'meta_field' => 'shoe_size' ) ),
			'specification checkbox' => array( 'source' => 'product_specification', 'source_value' => array( 'product_specification' => '12' ) ),
		) as $label => $overrides ) {
			xf234_reset();
			$id = xf234_save( xf234_size( array_merge( $overrides, array( 'value_layout' => 'buttons' ) ) ) );
			xfacets_same( 'buttons', $GLOBALS['xf234_meta'][ $id ]['_value_layout'], "$label persists buttons." );
			$facet = xf234_reload( $id );
			xfacets_true( $facet->is_button_layout(), "$label renders buttons." );
			xfacets_same( 'buttons', $facet->to_admin_array()['value_layout'], "$label editor payload." );
			xfacets_same( 'buttons', xf234_storefront( $facet )['value_layout'], "$label storefront state." );
			xfacets_same( $overrides['display_type'] ?? 'checkbox', xf234_storefront( $facet )['display_type'], "$label keeps its selection type." );
		}
	},
	'other display types and sources never store or expose buttons' => function () {
		foreach ( array(
			'on sale'  => array( 'source' => 'woocommerce', 'source_value' => array( 'woocommerce' => 'on-sale' ) ),
			'stock'    => array( 'source' => 'woocommerce', 'source_value' => array( 'woocommerce' => 'stock' ) ),
			'favorites' => array( 'source' => 'woocommerce', 'source_value' => array( 'woocommerce' => 'favorites' ) ),
			'rating'   => array( 'source' => 'woocommerce', 'display_type' => 'rating', 'source_value' => array( 'woocommerce' => 'rating' ) ),
			'slider'   => array( 'source' => 'meta_field', 'display_type' => 'slider', 'source_value' => array( 'meta_field' => 'width' ) ),
			'search'   => array( 'source' => 'search_fields', 'display_type' => 'search', 'source_value' => array() ),
		) as $label => $overrides ) {
			xf234_reset();
			$facet = xf234_reload( xf234_save( xf234_size( array_merge( $overrides, array( 'value_layout' => 'buttons' ) ) ) ) );
			xfacets_same( 'list', $facet->get_value_layout(), "$label must store a list." );
			xfacets_same( 'list', xf234_storefront( $facet )['value_layout'], "$label must expose a list." );
		}
	},
	'a stale stored layout after a type or source change never reaches the storefront' => function () {
		xf234_reset();
		$id = xf234_save( xf234_size( array( 'value_layout' => 'buttons' ) ) );
		$GLOBALS['xf234_meta'][ $id ]['_display_type'] = 'rating';
		$GLOBALS['xf234_meta'][ $id ]['_type']         = 'refinement_list';
		$facet = xf234_reload( $id );
		xfacets_same( 'buttons', $facet->get_value_layout(), 'Fixture keeps the stored layout.' );
		xfacets_same( 'list', xf234_storefront( $facet )['value_layout'], 'The effective layout is a list.' );
	},
	'only the exact string buttons selects buttons; switching back persists a list' => function () {
		foreach ( array( 'Buttons', ' buttons', 'button', 'grid', 'true', '1', '', array( 'buttons' ), null, true ) as $value ) {
			xf234_reset();
			xfacets_same( 'list', xf234_reload( xf234_save( xf234_size( array( 'value_layout' => $value ) ) ) )->get_value_layout(), 'Stays a list: ' . json_encode( $value ) );
		}
		xf234_reset();
		$GLOBALS['xf234_meta'][100]['_value_layout'] = 'grid';
		xfacets_same( 'list', ( new XFacets_Facet() )->get_value_layout(), 'A blank facet ignores stray meta.' );
		$id = xf234_save( xf234_size( array( 'value_layout' => 'buttons' ) ) );
		xf234_save( xf234_size( array( 'id' => $id, 'value_layout' => 'list' ) ) );
		xfacets_same( 'list', xf234_reload( $id )->get_value_layout(), 'Switched back to a list.' );
	},
	'buttons store and expose neither swatches nor value exclusion; a list keeps both' => function () {
		xf234_reset();
		$both  = array( 'use_swatches' => 'true', 'enable_exclude' => 'true' );
		$facet = xf234_reload( xf234_save( xf234_size( $both + array( 'value_layout' => 'buttons' ) ) ) );
		xfacets_same( array( false, false ), array( $facet->get_use_swatches(), $facet->get_enable_exclude() ), 'Buttons store both options off.' );
		$state = xf234_storefront( $facet );
		xfacets_same( array( 'buttons', false, false ), array( $state['value_layout'], $state['use_swatches'], $state['enable_exclude'] ), 'Buttons expose both options off.' );

		xf234_reset();
		$facet = xf234_reload( xf234_save( xf234_size( $both + array( 'value_layout' => 'list' ) ) ) );
		$state = xf234_storefront( $facet );
		xfacets_same( array( 'list', true, true ), array( $state['value_layout'], $state['use_swatches'], $state['enable_exclude'] ), 'A list keeps both options.' );
	},
	'stored flags left on beside buttons never reach the storefront' => function () {
		xf234_reset();
		$id = xf234_save( xf234_size( array( 'value_layout' => 'buttons' ) ) );
		$GLOBALS['xf234_meta'][ $id ]['_use_swatches']   = '1';
		$GLOBALS['xf234_meta'][ $id ]['_enable_exclude'] = '1';
		$facet = xf234_reload( $id );
		xfacets_same( array( true, true ), array( $facet->get_use_swatches(), $facet->get_enable_exclude() ), 'Fixture keeps the stored flags.' );
		xfacets_same( array( false, false ), array( $facet->is_swatches_enabled(), $facet->is_value_exclusion_enabled() ), 'Neither applies to buttons.' );
	},
	'an import file round-trips buttons; older files without the key import as a list' => function () {
		xf234_reset();
		$exported = xf234_reload( xf234_save( xf234_size( array( 'value_layout' => 'buttons', 'display_type' => 'radio' ) ) ) )->to_admin_array();
		xfacets_same( 'buttons', $exported['value_layout'], 'The export carries the layout.' );
		$file = json_decode( (string) json_encode( $exported ), true );
		xf234_reset();
		$file['id'] = 0;
		$imported   = xf234_reload( xf234_save( $file ) );
		xfacets_same( array( 'buttons', 'radio' ), array( $imported->get_value_layout(), $imported->get_display_type() ), 'The exported layout imports with its selection type.' );
		xf234_reset();
		unset( $file['value_layout'] );
		xfacets_same( 'list', xf234_reload( xf234_save( $file ) )->get_value_layout(), 'A file from before the layout imports as a list.' );
	},
	'limited lists automatically offer value search after save, reload and import' => function () {
		xf234_reset();
		$limit = array( 'show_see_more' => 'true', 'limit_visible_terms' => '7' );
		$id    = xf234_save( xf234_post( $limit + array( 'enable_exclude' => 'true' ) ) );
		xfacets_true( ! isset( $GLOBALS['xf234_meta'][ $id ]['_enable_value_search'] ), 'New lists need no stored search flag.' );
		xfacets_same( true, xf234_storefront( xf234_reload( $id ) )['enable_value_search'], 'A limited list offers search without legacy metadata.' );

		$GLOBALS['xf234_meta'][ $id ]['_enable_value_search'] = '0';
		$facet = xf234_reload( $id );
		$state = xf234_storefront( $facet );
		xfacets_same( array( true, true ), array( $state['enable_value_search'], $state['enable_exclude'] ), 'An old disabled flag does not prevent search or exclusion.' );

		$export = $facet->to_admin_array();
		$export['id'] = 0;
		$export['enable_value_search'] = false;
		$imported = xf234_reload( xf234_save( $export ) );
		xfacets_same( true, xf234_storefront( $imported )['enable_value_search'], 'An older export with search disabled offers search when its limit is enabled.' );

		$radio = xf234_reload( xf234_save( xf234_size( $limit + array( 'display_type' => 'radio' ) ) ) );
		xfacets_same( true, xf234_storefront( $radio )['enable_value_search'], 'A limited radio list also offers search.' );
	},
	'value search requires an eligible list and a valid enabled limit' => function () {
		$enabled = array( 'show_see_more' => 'true', 'limit_visible_terms' => '7' );
		foreach ( array(
			array( 'value_layout' => 'buttons' ),
			array( 'show_see_more' => 'false' ),
			array( 'limit_visible_terms' => '0' ),
			array( 'limit_visible_terms' => '7.5' ),
			array( 'limit_visible_terms' => '7bad' ),
			array( 'display_type' => 'rating' ),
			array( 'source' => 'woocommerce', 'source_value' => array( 'woocommerce' => 'stock' ) ),
		) as $overrides ) {
			xf234_reset();
			$id = xf234_save( xf234_post( $overrides + $enabled ) );
			$GLOBALS['xf234_meta'][ $id ]['_enable_value_search'] = '1';
			xfacets_same( false, xf234_storefront( xf234_reload( $id ) )['enable_value_search'], 'An old enabled flag cannot override an ineligible configuration.' );
		}
	},
	'searchable taxonomy labels make HTML entities readable while keeping slugs' => function () {
		xf234_reset();
		$facet = xf234_reload( xf234_save( xf234_post() ) );
		$facet->selected_values = array( 't-and-s' );
		$response = (object) array( 'aggregations' => array(
			'not_filtered' => array( 'brand' => array( 'buckets' => array( array( 'key' => 't-and-s', 'doc_count' => 5 ) ) ) ),
		) );
		$facet->set_facet_items( $response );
		xfacets_same( array( 'slug' => 't-and-s', 'label' => 'T&amp;S', 'count' => 5 ), $facet->values[0], 'An unlimited list retains its label.' );
		$facet->set_show_see_more( true );
		$facet->set_limit_visible_terms( 7 );
		$facet->set_facet_items( $response );
		xfacets_same( array( 'slug' => 't-and-s', 'label' => 'T&S', 'count' => 5 ), $facet->values[0], 'The searchable label can be found as T&S.' );
	},
);

xfacets_run( $tests, 'facet value layout' );

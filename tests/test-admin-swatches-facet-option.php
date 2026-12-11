<?php
/**
 * XFT-188: the per-facet "Use swatches for mapped values" option.
 *
 * Same harness as the XFT-183 exclusion option (production facet model, subclasses, factory,
 * datastore, the editor's save path shared by AJAX and import, and the storefront state mapping
 * over an in-memory post/meta store). Only checkbox and radio lists over a product attribute or a
 * meta field can store or expose it; it defaults off and older files import it off.
 *
 * Run with: php tests/test-admin-swatches-facet-option.php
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

// --- Tests ---------------------------------------------------------------------------------

function xfs_post( array $overrides = array() ) {
	return xf183_post( array_merge( array( 'source' => 'product_attribute', 'source_value' => array( 'product_attribute' => 'pa_color' ) ), $overrides ) );
}

$tests = array(
	'new and pre-existing facets default off everywhere' => function () {
		xf183_reset();
		xfacets_false( ( new XFacets_Facet() )->get_use_swatches(), 'A blank facet is off.' );
		$id = xf183_save( xfs_post() );
		unset( $GLOBALS['xf183_meta'][ $id ]['_use_swatches'] );
		$facet = xf183_reload( $id );
		xfacets_false( $facet->get_use_swatches(), 'Missing meta reads off.' );
		xfacets_same( false, $facet->to_admin_array()['use_swatches'], 'Editor payload is off.' );
		xfacets_same( false, xf183_storefront( $facet )['use_swatches'], 'Storefront state is off.' );
	},
	'checkbox and radio lists over an attribute or a meta field store and expose it' => function () {
		foreach ( array(
			'attribute checkbox' => array(),
			'attribute radio'    => array( 'display_type' => 'radio' ),
			'meta checkbox'      => array( 'source' => 'meta_field', 'source_value' => array( 'meta_field' => 'product_color' ) ),
			'meta radio'         => array( 'source' => 'meta_field', 'display_type' => 'radio', 'source_value' => array( 'meta_field' => 'product_color' ) ),
		) as $label => $overrides ) {
			xf183_reset();
			$id = xf183_save( xfs_post( array_merge( $overrides, array( 'use_swatches' => 'true' ) ) ) );
			xfacets_same( '1', $GLOBALS['xf183_meta'][ $id ]['_use_swatches'], "$label persists the option." );
			$facet = xf183_reload( $id );
			xfacets_true( $facet->is_swatches_enabled(), "$label offers swatches." );
			xfacets_same( true, $facet->to_admin_array()['use_swatches'], "$label editor payload." );
			xfacets_same( true, xf183_storefront( $facet )['use_swatches'], "$label storefront state." );
		}
	},
	'other display types and sources never store or expose it' => function () {
		foreach ( array(
			'taxonomy'       => array( 'source' => 'taxonomy', 'source_value' => array( 'taxonomy' => 'pa_color' ) ),
			'specification'  => array( 'source' => 'product_specification', 'source_value' => array( 'product_specification' => '12' ) ),
			'woocommerce'    => array( 'source' => 'woocommerce', 'source_value' => array( 'woocommerce' => 'on-sale' ) ),
			'rating'         => array( 'source' => 'woocommerce', 'display_type' => 'rating', 'source_value' => array( 'woocommerce' => 'rating' ) ),
			'slider'         => array( 'source' => 'meta_field', 'display_type' => 'slider', 'source_value' => array( 'meta_field' => 'width' ) ),
		) as $label => $overrides ) {
			xf183_reset();
			$facet = xf183_reload( xf183_save( xfs_post( array_merge( $overrides, array( 'use_swatches' => 'true' ) ) ) ) );
			xfacets_false( $facet->get_use_swatches(), "$label must store the option off." );
			xfacets_same( false, xf183_storefront( $facet )['use_swatches'], "$label must not expose it." );
		}
	},
	'a stale stored flag after a type or source change never reaches the storefront' => function () {
		xf183_reset();
		$id = xf183_save( xfs_post( array( 'use_swatches' => 'true' ) ) );
		$GLOBALS['xf183_meta'][ $id ]['_source'] = 'taxonomy';
		$facet = xf183_reload( $id );
		xfacets_true( $facet->get_use_swatches(), 'Fixture keeps the stored flag.' );
		xfacets_same( false, xf183_storefront( $facet )['use_swatches'], 'The effective value is off.' );
	},
	'only explicit true values enable it; turning it off persists off' => function () {
		foreach ( array( 'false', '0', '', 'no', array( 'true' ), null ) as $value ) {
			xf183_reset();
			xfacets_false( xf183_reload( xf183_save( xfs_post( array( 'use_swatches' => $value ) ) ) )->get_use_swatches(), 'Stays off: ' . json_encode( $value ) );
		}
		xf183_reset();
		$id = xf183_save( xfs_post( array( 'use_swatches' => 'true' ) ) );
		xf183_save( xfs_post( array( 'id' => $id, 'use_swatches' => 'false' ) ) );
		xfacets_false( xf183_reload( $id )->get_use_swatches(), 'Turned off.' );
	},
	'an import file round-trips the option; older files without it import off' => function () {
		xf183_reset();
		$exported = xf183_reload( xf183_save( xfs_post( array( 'use_swatches' => 'true' ) ) ) )->to_admin_array();
		xf183_reset();
		$exported['id'] = 0;
		xfacets_true( xf183_reload( xf183_save( $exported ) )->get_use_swatches(), 'The exported value imports on.' );
		xf183_reset();
		unset( $exported['use_swatches'] );
		xfacets_false( xf183_reload( xf183_save( $exported ) )->get_use_swatches(), 'A file from before swatches imports off.' );
	},
	'the swatch flag is independent of value exclusion' => function () {
		xf183_reset();
		$facet = xf183_reload( xf183_save( xfs_post( array( 'display_type' => 'radio', 'use_swatches' => 'true', 'enable_exclude' => 'true' ) ) ) );
		xfacets_same( array( true, false ), array( xf183_storefront( $facet )['use_swatches'], xf183_storefront( $facet )['enable_exclude'] ), 'Radio: swatches yes, exclusion still checkbox-only.' );
	},
);

xfacets_run( $tests, 'swatch facet option' );

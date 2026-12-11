<?php
/**
 * XFT-213 admin fixture: the production facet model, subclasses, factory, facet datastore,
 * contextual resolver and filter-form admin class against an in-memory WordPress post/meta and
 * term store. Only WordPress, the filter form and the two WooCommerce base classes are stubbed;
 * the WooCommerce stubs follow its change tracking and meta rules (as in
 * `test-admin-facet-value-exclusion.php`).
 *
 * Terms: `product_cat` (hierarchical) P → A → A1, P → B, and Q; `xft213_collection`
 * (hierarchical, same shape); `product_tag` (flat); `pa_color` (flat attribute).
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
define( 'XFACETS_ALLOW_CLI_IMPORT_FILES', true );
define( 'XFacets_VERSION', '9.9.9-test' );
define( 'WC_VERSION', '9.0.0' );

// --- WordPress post/meta store ---------------------------------------------------------------

function xft213a_reset() {
	$GLOBALS['xft213a_posts']   = array();
	$GLOBALS['xft213a_meta']    = array();
	$GLOBALS['xft213a_next_id'] = 100;
	$GLOBALS['xft213a_form']    = array( 'name' => 'Filters' );
	$GLOBALS['xft213a_json']    = null;
	$GLOBALS['xft213a_budget']  = null;
	$GLOBALS['xft213a_cleared'] = array();
	$GLOBALS['xft213a_cap']     = true;
	$GLOBALS['xft213a_hierarchical']['xft213_collection'] = true;
}

function get_post( $id ) {
	return $GLOBALS['xft213a_posts'][ (int) $id ] ?? null;
}

function wp_insert_post( $data, $wp_error = false ) {
	$id = (int) ( $data['ID'] ?? 0 );
	if ( ! $id ) {
		$id = $GLOBALS['xft213a_next_id']++;
	}
	$GLOBALS['xft213a_posts'][ $id ] = (object) array(
		'ID'         => $id,
		'post_type'  => $data['post_type'],
		'post_title' => $data['post_title'],
		'post_name'  => $data['post_name'],
	);

	return $id;
}

function wp_delete_post( $id ) {
	unset( $GLOBALS['xft213a_posts'][ (int) $id ], $GLOBALS['xft213a_meta'][ (int) $id ] );

	return true;
}

function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args );
}

function get_post_meta( $id, $key, $single = false ) {
	return $GLOBALS['xft213a_meta'][ (int) $id ][ $key ] ?? '';
}

function update_post_meta( $id, $key, $value ) {
	if ( is_bool( $value ) ) {
		$value = $value ? '1' : '';
	} elseif ( is_int( $value ) || is_float( $value ) ) {
		$value = (string) $value;
	}
	$GLOBALS['xft213a_meta'][ (int) $id ][ $key ] = $value;

	return true;
}

function delete_post_meta( $id, $key ) {
	unset( $GLOBALS['xft213a_meta'][ (int) $id ][ $key ] );

	return true;
}

function metadata_exists( $type, $id, $key ) {
	return isset( $GLOBALS['xft213a_meta'][ (int) $id ] ) && array_key_exists( $key, $GLOBALS['xft213a_meta'][ (int) $id ] );
}

/** Core's behaviour: a slug already used by another facet gets a numeric suffix. */
function wp_unique_post_slug( $slug, $id = 0, $status = 'publish', $type = 'xfacets_facet', $parent = 0 ) {
	$taken = static function ( $candidate ) use ( $id ) {
		foreach ( $GLOBALS['xft213a_posts'] as $post ) {
			if ( (int) $post->ID !== (int) $id && $post->post_name === $candidate ) {
				return true;
			}
		}
		return false;
	};
	$candidate = $slug;
	for ( $n = 2; $taken( $candidate ); $n++ ) {
		$candidate = $slug . '-' . $n;
	}

	return $candidate;
}

function wp_slash( $value ) {
	return $value;
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}

function get_current_user_id() {
	return 1;
}

function absint( $value ) {
	return abs( (int) $value );
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}

function esc_html( $text ) {
	return (string) $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return (string) $text;
}

function sanitize_title( $title ) {
	return strtolower( trim( preg_replace( '/[^A-Za-z0-9]+/', '-', (string) $title ), '-' ) );
}

function sanitize_text_field( $value ) {
	return trim( (string) $value );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function add_action( ...$args ) {}

function apply_filters( $hook, $value, ...$args ) {
	return $value;
}

function xfacets_get_facet_prefix() {
	return 'f_';
}

function xfacets_sanitize_show_when( $value ) {
	return in_array( $value, array( 'always', 'hidden', 'search_only' ), true ) ? $value : 'always';
}

function get_query_var( $name ) {
	return null;
}

/** An administrator unless a test sets `$GLOBALS['xft213a_cap']` to false. */
function current_user_can( $capability ) {
	return 'manage_options' === $capability && ( $GLOBALS['xft213a_cap'] ?? true );
}

function wp_verify_nonce( $nonce, $action ) {
	return 'ok' === $nonce;
}

function wp_delete_file( $file ) {
	@unlink( $file );
}

class XFT213A_Exit extends Exception {}

function wp_die( $message = '', $title = '', $args = array() ) {
	throw new XFT213A_Exit( (string) $message );
}

function wp_send_json_success( $data ) {
	$GLOBALS['xft213a_json'] = $data;
	throw new XFT213A_Exit( 'json' );
}

function wp_send_json_error( $data = null, $status_code = null ) {
	$GLOBALS['xft213a_json'] = $data;
	throw new XFT213A_Exit( 'json' );
}

function get_option( $name ) {
	return array( 'date_format' => 'Y-m-d', 'time_format' => 'H:i' )[ $name ] ?? '';
}

function get_bloginfo( $what ) {
	return '6.8';
}

function wp_date( $format, $timestamp ) {
	return gmdate( $format, $timestamp );
}

class WP_Error {
	private $code;
	private $message;

	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

// --- Terms -------------------------------------------------------------------------------------

class WP_Term {
	public $term_id;
	public $name;
	public $slug;
	public $parent;
	public $term_taxonomy_id;
}

/** taxonomy => [ term_id => [ slug, name, parent ] ]. */
$GLOBALS['xft213a_terms'] = array(
	'product_cat'       => array( 10 => array( 'p', 'P', 0 ), 11 => array( 'a', 'A', 10 ), 12 => array( 'a1', 'A1', 11 ), 14 => array( 'b', 'B', 10 ), 16 => array( 'q', 'Q', 0 ) ),
	'xft213_collection' => array( 70 => array( 'p', 'P', 0 ), 71 => array( 'a', 'A', 70 ), 72 => array( 'a1', 'A1', 71 ), 74 => array( 'b', 'B', 70 ) ),
	'product_tag'       => array( 90 => array( 'sale', 'Sale', 0 ) ),
);

function is_taxonomy_hierarchical( $taxonomy ) {
	return ! empty( $GLOBALS['xft213a_hierarchical'][ $taxonomy ] );
}

$GLOBALS['xft213a_hierarchical'] = array( 'product_cat' => true, 'xft213_collection' => true, 'product_specifications' => true );

function xft213a_term( $taxonomy, $id ) {
	$row = $GLOBALS['xft213a_terms'][ $taxonomy ][ $id ] ?? null;
	if ( null === $row ) {
		return null;
	}
	$term                   = new WP_Term();
	$term->term_id          = $id;
	$term->slug             = $row[0];
	$term->name             = $row[1];
	$term->parent           = $row[2];
	$term->term_taxonomy_id = $id;

	return $term;
}

function get_terms( $args ) {
	$rows = $GLOBALS['xft213a_terms'][ $args['taxonomy'] ] ?? null;
	if ( null === $rows ) {
		return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' );
	}
	if ( 'id=>parent' === ( $args['fields'] ?? '' ) ) {
		return array_map( static fn( $row ) => $row[2], $rows );
	}

	return array_values( array_filter( array_map( static fn( $id ) => xft213a_term( $args['taxonomy'], $id ), array_keys( $rows ) ) ) );
}

function get_term( $id, $taxonomy ) {
	return xft213a_term( $taxonomy, (int) $id );
}

function get_term_by( $field, $value, $taxonomy ) {
	foreach ( $GLOBALS['xft213a_terms'][ $taxonomy ] ?? array() as $id => $row ) {
		if ( 'slug' === $field && $row[0] === $value ) {
			return xft213a_term( $taxonomy, $id );
		}
	}

	return false;
}

// --- The site's Filters (form 7) ----------------------------------------------------------------

function xfacets_get_site_filter_form_id() {
	return 7;
}

function xfacets_get_default_filter_form_id() {
	return 7;
}

// Stub of `XFacets\Models\XFacets_Filter_Form`, which the production `xfacets_get_filter_form()`
// instantiates.
require_once __DIR__ . '/admin-contextual-filter-form-stub.php';

/** Search field validation has its own suite; any list is canonical here. */
class XFacets_Search_Config_Repository {
	public function canonicalize_fields( $fields ) {
		return array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 1, 'match' => 'words' ) );
	}
}

/**
 * Stand-in for phase B's `XFacets_Query_Budget_Log` with the agreed interface: entries come from
 * `$GLOBALS['xft213a_budget']`; a test that wants no log leaves it null and the class still exists.
 */
class XFacets_Query_Budget_Log {
	public static function entries_for_form( int $form_id ): array {
		return $GLOBALS['xft213a_budget'][ $form_id ] ?? array();
	}

	public static function clear_for_form( int $form_id ): void {
		$GLOBALS['xft213a_cleared'][] = $form_id;
		unset( $GLOBALS['xft213a_budget'][ $form_id ] );
	}
}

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

	public function delete( $force_delete = false ) {
		return $this->data_store->delete( $this, array( 'force_delete' => $force_delete ) );
	}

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

$xft213a_root = dirname( __DIR__, 2 );
require_once __DIR__ . '/assertions.php';
require_once $xft213a_root . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once $xft213a_root . '/includes/enums/class-xfacets-enum-facet-type.php';
require_once $xft213a_root . '/includes/enums/class-xfacets-enum-facet-display-type.php';
require_once $xft213a_root . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once $xft213a_root . '/includes/enums/class-xfacets-enum-facet-source-value.php';
require_once $xft213a_root . '/includes/datastores/class-xfacets-facet-datastore.php';
require_once $xft213a_root . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once $xft213a_root . '/includes/models/facets/class-xfacets-facet.php';
require_once $xft213a_root . '/includes/models/facets/class-xfacets-refinement-list-facet.php';
require_once $xft213a_root . '/includes/models/facets/class-xfacets-range-facet.php';
require_once $xft213a_root . '/includes/models/facets/class-xfacets-rating-facet.php';
require_once $xft213a_root . '/includes/models/facets/class-xfacets-search-facet.php';
require_once $xft213a_root . '/includes/factories/xfacets-factory-functions.php';
require_once $xft213a_root . '/includes/mappings/xfacets-map-functions.php';
require_once $xft213a_root . '/includes/search/class-xfacets-facet-context.php';
require_once $xft213a_root . '/includes/admin/class-xfacets-admin-filter-forms.php';

// --- Helpers ---------------------------------------------------------------------------------

/** A facet as the editor posts it: booleans arrive as the strings "true"/"false". */
function xft213a_post( array $overrides = array() ) {
	$post = array_merge(
		array(
			'id'                  => 0,
			'title'               => 'Subcategories',
			'slug'                => 'subcategories',
			'source'              => 'taxonomy',
			'display_type'        => 'checkbox',
			'show_when'           => 'always',
			'show_see_more'       => 'false',
			'limit_visible_terms' => '20',
			'order'               => '0',
			'taxonomy'            => 'product_cat',
		),
		$overrides
	);
	$post['source_value'] = array( 'taxonomy' => $post['taxonomy'], 'woocommerce' => '', 'meta_field' => '', 'product_attribute' => $post['taxonomy'] );
	unset( $post['taxonomy'] );

	return $post;
}

/** A hidden pin as the editor posts it. */
function xft213a_pin( array $overrides = array() ) {
	return xft213a_post( array_merge( array( 'title' => 'Pinned category', 'slug' => 'pinned-category', 'show_when' => 'hidden', 'include_descendants' => 'true' ), $overrides ) );
}

/** Save through the editor path; returns the facet ID or the WP_Error. */
function xft213a_save( array $post, $form_id = 7 ) {
	$facet = XFacets_Admin_Filter_Forms::save_posted_facet( $post, $form_id );

	return is_wp_error( $facet ) ? $facet : $facet->get_id();
}

function xft213a_reload( $id ) {
	return xfacets_factory_create_facet( $id );
}

/** Run an admin handler; returns the JSON payload, the wp_die message, or null. */
function xft213a_call( $handler, array $post = array() ) {
	$GLOBALS['xft213a_json'] = null;
	$_POST                   = $post;
	try {
		XFacets_Admin_Filter_Forms::$handler();
	} catch ( XFT213A_Exit $exit ) {
		return 'json' === $exit->getMessage() ? $GLOBALS['xft213a_json'] : $exit->getMessage();
	}

	return null;
}

/** Run the real import handler with a decoded file; returns the wp_die message or null. */
function xft213a_import( array $file ) {
	$path = tempnam( sys_get_temp_dir(), 'xft213-import-' );
	file_put_contents( $path, json_encode( $file ) );
	$_FILES = array( 'file' => array( 'tmp_name' => $path, 'size' => filesize( $path ) ) );
	$died   = xft213a_call( 'import_filter_forms', array( 'action' => 'xfacets-import-forms', '_xfacets_nonce' => 'ok' ) );
	@unlink( $path );

	return $died;
}

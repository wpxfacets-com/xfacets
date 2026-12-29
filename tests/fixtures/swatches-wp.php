<?php
/**
 * In-memory WordPress/WooCommerce stand-ins for the swatch tests only.
 *
 * Terms, posts, attachments, post meta, options, transients and the object cache live in
 * `$GLOBALS['xfs']`; `xfs_reset()` empties them. `XFS_Options_DB` is a `$wpdb` that runs the swatch
 * repository's three option statements with MySQL's semantics (a duplicate INSERT fails, the
 * guarded UPDATE compares bytes) and lets a test change the row between a read and a write.
 *
 * Loaded by the swatch test files that declare no WordPress stubs of their own.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

function xfs_reset() {
	$GLOBALS['xfs'] = array(
		'terms'        => array(),
		'posts'        => array(),
		'meta'         => array(),
		'options'      => array(),
		'transients'   => array(),
		'cache'        => array(),
		'attributes'   => array( 'color' => 'Color', 'material' => 'Material' ),
		'uploads'      => 'https://shop.test/wp-content/uploads',
		'primes'       => array(),
		'term_queries' => 0,
		'can'          => true,
		'nonce'        => true,
		'user'         => 1,
		'lang'         => array(),
		'remote'       => 0,
	);
	if ( class_exists( 'XFacets_Swatch_Repository', false ) ) {
		XFacets_Swatch_Repository::reset();
	}
	if ( class_exists( 'XFacets_Swatch_Resolver', false ) ) {
		XFacets_Swatch_Resolver::reset();
	}
	$GLOBALS['wpdb'] = new XFS_Options_DB();
}

class WP_Error {
	private $code;
	private $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

class WP_Term {
	public $term_id;
	public $taxonomy;
	public $slug;
	public $name;

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->$key = $value;
		}
	}
}

class WP_Post {
	public $ID;
	public $post_type;
	public $post_mime_type = '';

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->$key = $value;
		}
	}
}

/** Add a term; returns its ID. `$lang` feeds `pll_get_term_language()`. */
function xfs_term( $taxonomy, $slug, $name, $lang = '' ) {
	$id                              = 100 + count( $GLOBALS['xfs']['terms'] );
	$GLOBALS['xfs']['terms'][ $id ] = new WP_Term( array( 'term_id' => $id, 'taxonomy' => $taxonomy, 'slug' => $slug, 'name' => $name ) );
	if ( '' !== $lang ) {
		$GLOBALS['xfs']['lang'][ $id ] = $lang;
	}

	return $id;
}

/** Add an attachment with its stored file path; returns its ID. */
function xfs_attachment( $id, $file, $mime = 'image/jpeg', $filesize = 1000 ) {
	$GLOBALS['xfs']['posts'][ $id ]                        = new WP_Post( array( 'ID' => $id, 'post_type' => 'attachment', 'post_mime_type' => $mime ) );
	$GLOBALS['xfs']['meta'][ $id ]['_wp_attached_file']    = $file;
	$GLOBALS['xfs']['meta'][ $id ]['_wp_attachment_metadata'] = array( 'filesize' => $filesize );

	return $id;
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function sanitize_text_field( $value ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
}

function is_serialized( $data ) {
	if ( ! is_string( $data ) ) {
		return false;
	}
	$data = trim( $data );
	if ( 'N;' === $data ) {
		return true;
	}

	return 1 === preg_match( '/^([adObis]):/', $data ) && false !== @unserialize( $data );
}

function maybe_serialize( $data ) {
	return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data;
}

function maybe_unserialize( $data ) {
	return is_serialized( $data ) ? @unserialize( trim( $data ) ) : $data;
}

function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function apply_filters( $hook, $value, ...$args ) {
	return $value;
}

function add_action( ...$args ) {}

function wp_cache_get( $key, $group = '' ) {
	return $GLOBALS['xfs']['cache'][ $group ][ $key ] ?? false;
}

function wp_cache_set( $key, $value, $group = '' ) {
	$GLOBALS['xfs']['cache'][ $group ][ $key ] = $value;

	return true;
}

function wp_cache_delete( $key, $group = '' ) {
	unset( $GLOBALS['xfs']['cache'][ $group ][ $key ] );

	return true;
}

/** Cached like core: a value read once is served from the cache until it is deleted. */
function get_option( $name, $default = false ) {
	$GLOBALS['xfs']['option_reads'] = ( $GLOBALS['xfs']['option_reads'] ?? 0 ) + 1;
	$cached = wp_cache_get( $name, 'options' );
	if ( false !== $cached ) {
		return maybe_unserialize( $cached );
	}
	if ( ! array_key_exists( $name, $GLOBALS['xfs']['options'] ) ) {
		return $default;
	}
	wp_cache_set( $name, $GLOBALS['xfs']['options'][ $name ]['value'], 'options' );

	return maybe_unserialize( $GLOBALS['xfs']['options'][ $name ]['value'] );
}

function get_transient( $key ) {
	return $GLOBALS['xfs']['transients'][ $key ] ?? false;
}

function set_transient( $key, $value, $ttl = 0 ) {
	$GLOBALS['xfs']['transients'][ $key ] = $value;

	return true;
}

function delete_transient( $key ) {
	unset( $GLOBALS['xfs']['transients'][ $key ] );

	return true;
}

function get_current_user_id() {
	return $GLOBALS['xfs']['user'];
}

function current_user_can( $capability ) {
	return 'manage_options' === $capability && $GLOBALS['xfs']['can'];
}

function check_ajax_referer( $action, $field = false, $die = true ) {
	return $GLOBALS['xfs']['nonce'] && 'xfacets-swatches' === $action && '_xfacets_nonce' === $field ? 1 : false;
}

function wp_create_nonce( $action ) {
	return 'nonce-' . $action;
}

function admin_url( $path = '' ) {
	return 'https://shop.test/wp-admin/' . $path;
}

/** Thrown by the JSON responders so a test can read what an endpoint answered. */
class XFS_Json_Response extends Exception {
	public $success;
	public $data;
	public $status;

	public function __construct( $success, $data, $status ) {
		parent::__construct( 'json' );
		$this->success = $success;
		$this->data    = $data;
		$this->status  = $status;
	}
}

function wp_send_json_success( $data = null, $status = null ) {
	throw new XFS_Json_Response( true, $data, $status ?? 200 );
}

function wp_send_json_error( $data = null, $status = null ) {
	throw new XFS_Json_Response( false, $data, $status ?? 200 );
}

function taxonomy_exists( $taxonomy ) {
	return in_array( $taxonomy, array_map( 'wc_attribute_taxonomy_name', array_keys( $GLOBALS['xfs']['attributes'] ) ), true ) || 'product_cat' === $taxonomy;
}

function wc_get_attribute_taxonomies() {
	$out = array();
	foreach ( $GLOBALS['xfs']['attributes'] as $name => $label ) {
		$out[] = (object) array( 'attribute_name' => $name, 'attribute_label' => $label );
	}

	return $out;
}

function wc_attribute_taxonomy_name( $name ) {
	return 'pa_' . $name;
}

function get_term( $id, $taxonomy = '' ) {
	++$GLOBALS['xfs']['term_queries'];
	$term = $GLOBALS['xfs']['terms'][ (int) $id ] ?? null;
	if ( ! $term || ( '' !== $taxonomy && $term->taxonomy !== $taxonomy ) ) {
		return null;
	}

	return $term;
}

/** Like core under Polylang: no `lang` argument means the current language only. */
function get_terms( $args ) {
	++$GLOBALS['xfs']['term_queries'];
	$terms = array_values( $GLOBALS['xfs']['terms'] );
	if ( isset( $args['include'] ) ) {
		$terms = array_values( array_filter( $terms, static fn( $t ) => in_array( $t->term_id, $args['include'], true ) ) );
	}
	if ( isset( $args['taxonomy'] ) ) {
		$terms = array_values( array_filter( $terms, static fn( $t ) => $t->taxonomy === $args['taxonomy'] ) );
	}
	if ( isset( $args['slug'] ) ) {
		$wanted = array_map( 'strtolower', array_map( 'strval', (array) $args['slug'] ) );
		$terms  = array_values( array_filter( $terms, static fn( $t ) => in_array( strtolower( $t->slug ), $wanted, true ) ) );
	}
	if ( isset( $args['search'] ) ) {
		$terms = array_values( array_filter( $terms, static fn( $t ) => false !== stripos( $t->name, $args['search'] ) || false !== stripos( $t->slug, $args['search'] ) ) );
	}
	if ( ! array_key_exists( 'lang', $args ) && isset( $GLOBALS['xfs']['current_lang'] ) ) {
		$terms = array_values( array_filter( $terms, static fn( $t ) => ( $GLOBALS['xfs']['lang'][ $t->term_id ] ?? '' ) === $GLOBALS['xfs']['current_lang'] ) );
	}
	usort( $terms, static fn( $a, $b ) => strcmp( $a->name, $b->name ) );
	if ( isset( $args['number'] ) ) {
		$terms = array_slice( $terms, (int) ( $args['offset'] ?? 0 ), (int) $args['number'] );
	}

	return $terms;
}

/** Like core under Polylang: the current language's term for a slug. */
function get_term_by( $field, $value, $taxonomy ) {
	foreach ( get_terms( array( 'taxonomy' => $taxonomy, 'slug' => (string) $value ) ) as $term ) {
		if ( $term->slug === (string) $value ) {
			return $term;
		}
	}

	return false;
}

function pll_get_term_language( $term_id ) {
	return $GLOBALS['xfs']['lang'][ (int) $term_id ] ?? false;
}

function get_post( $id ) {
	return $GLOBALS['xfs']['posts'][ (int) $id ] ?? null;
}

function get_post_mime_type( $id ) {
	$post = get_post( $id );

	return $post ? $post->post_mime_type : false;
}

function wp_attachment_is_image( $id ) {
	$post = get_post( $id );

	return $post && 'attachment' === $post->post_type && str_starts_with( (string) $post->post_mime_type, 'image/' );
}

function get_post_meta( $id, $key = '', $single = false ) {
	return $GLOBALS['xfs']['meta'][ (int) $id ][ $key ] ?? '';
}

function wp_get_upload_dir() {
	return array( 'baseurl' => $GLOBALS['xfs']['uploads'] );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_get_attachment_url( $id ) {
	$file = get_post_meta( $id, '_wp_attached_file' );

	return '' === $file ? false : $GLOBALS['xfs']['uploads'] . '/' . $file;
}

function wp_get_attachment_metadata( $id ) {
	return get_post_meta( $id, '_wp_attachment_metadata' ) ?: false;
}

function wp_get_attachment_image_src( $id, $size = 'thumbnail' ) {
	$url = wp_get_attachment_url( $id );

	return $url ? array( preg_replace( '/(\.\w+)$/', '-150x150$1', $url ), 150, 150, true ) : false;
}

function esc_url_raw( $url, $protocols = null ) {
	return preg_match( '#^https?://#i', (string) $url ) ? (string) $url : '';
}

function _prime_post_caches( $ids, $terms = true, $meta = true ) {
	$GLOBALS['xfs']['primes'][] = $ids;
}

function is_protected_meta( $key, $type = '' ) {
	return '_' === substr( (string) $key, 0, 1 );
}

function wp_remote_get( ...$args ) {
	++$GLOBALS['xfs']['remote'];

	return new WP_Error( 'blocked', 'no network in tests' );
}

/**
 * `$wpdb` for the options table and the `_wp_attached_file` lookup. `before_write` runs between the
 * repository's read and its write, which is where a concurrent request would land.
 */
class XFS_Options_DB {
	public $options     = 'wp_options';
	public $postmeta    = 'wp_postmeta';
	public $posts       = 'wp_posts';
	public $last_error  = '';
	public $queries     = array();
	public $before_write = null;
	public $fail_writes = false;
	public $fail_reads  = false;
	private $suppress   = false;

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		return array( 'sql' => $sql, 'args' => $args );
	}

	public function suppress_errors( $suppress = true ) {
		$old            = $this->suppress;
		$this->suppress = $suppress;

		return $old;
	}

	public function get_row( $query, $output = null ) {
		$this->last_error = '';
		$this->queries[]  = $query['sql'];
		if ( $this->fail_reads ) {
			$this->last_error = 'read failed';

			return null;
		}
		if ( str_starts_with( $query['sql'], 'SELECT option_value FROM wp_options' ) ) {
			$name = $query['args'][0];

			return isset( $GLOBALS['xfs']['options'][ $name ] ) ? array( 'option_value' => $GLOBALS['xfs']['options'][ $name ]['value'] ) : null;
		}
		throw new RuntimeException( 'Unexpected get_row: ' . $query['sql'] );
	}

	public function get_results( $query, $output = null ) {
		$this->last_error = '';
		$this->queries[]  = $query['sql'];
		if ( str_contains( $query['sql'], "meta_key = '_wp_attached_file'" ) ) {
			$rows = array();
			foreach ( $GLOBALS['xfs']['meta'] as $post_id => $meta ) {
				// MySQL's default collation compares case-insensitively; the caller re-checks bytes.
				if ( isset( $meta['_wp_attached_file'] ) && 0 === strcasecmp( $meta['_wp_attached_file'], $query['args'][0] ) ) {
					$rows[] = array( 'post_id' => (string) $post_id, 'meta_value' => $meta['_wp_attached_file'] );
				}
			}

			return $rows;
		}
		throw new RuntimeException( 'Unexpected get_results: ' . $query['sql'] );
	}

	public function query( $query ) {
		$this->last_error = '';
		$this->queries[]  = $query['sql'];
		if ( $this->before_write ) {
			$hook               = $this->before_write;
			$this->before_write = null;
			$hook();
		}
		if ( $this->fail_writes ) {
			$this->last_error = 'write failed';

			return false;
		}
		if ( str_starts_with( $query['sql'], 'INSERT INTO wp_options' ) ) {
			list( $name, $value ) = $query['args'];
			if ( isset( $GLOBALS['xfs']['options'][ $name ] ) ) {
				$this->last_error = "Duplicate entry '$name' for key 'option_name'";

				return false;
			}
			if ( ! str_contains( $query['sql'], "'off'" ) ) {
				throw new RuntimeException( 'The first write must not be autoloaded.' );
			}
			$GLOBALS['xfs']['options'][ $name ] = array( 'value' => $value, 'autoload' => 'off' );

			return 1;
		}
		if ( str_starts_with( $query['sql'], 'UPDATE wp_options SET option_value = %s WHERE option_name = %s AND option_value = BINARY %s' ) ) {
			list( $value, $name, $expected ) = $query['args'];
			if ( ! isset( $GLOBALS['xfs']['options'][ $name ] ) || $GLOBALS['xfs']['options'][ $name ]['value'] !== $expected ) {
				return 0;
			}
			$GLOBALS['xfs']['options'][ $name ]['value'] = $value;

			return 1;
		}
		throw new RuntimeException( 'Unexpected query: ' . $query['sql'] );
	}
}

/** Write the stored option directly, as another request would. */
function xfs_store_library( array $library ) {
	$GLOBALS['xfs']['options']['xfacets_swatches'] = array( 'value' => serialize( $library ), 'autoload' => 'off' );
}

function xfs_stored_library() {
	return isset( $GLOBALS['xfs']['options']['xfacets_swatches'] ) ? unserialize( $GLOBALS['xfs']['options']['xfacets_swatches']['value'] ) : null;
}

/** The indexer's meta-key rule, loaded from the production class without its index plumbing. */
require_once dirname( __DIR__, 2 ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__, 2 ) . '/includes/indexables/class-xfacets-abstract-indexable.php';
require_once dirname( __DIR__, 2 ) . '/includes/indexables/class-xfacets-product-indexable.php';
require_once dirname( __DIR__, 2 ) . '/includes/swatches/class-xfacets-swatch-library.php';
require_once dirname( __DIR__, 2 ) . '/includes/swatches/class-xfacets-swatch-repository.php';
require_once dirname( __DIR__, 2 ) . '/includes/swatches/class-xfacets-swatch-resolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/swatches/class-xfacets-swatch-import.php';
require_once dirname( __DIR__, 2 ) . '/includes/swatches/class-xfacets-swatch-value-provider.php';
require_once dirname( __DIR__ ) . '/lib/assertions.php';

xfs_reset();

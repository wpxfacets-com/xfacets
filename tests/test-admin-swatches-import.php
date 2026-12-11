<?php
/**
 * XFT-188: swatch library export and additive import.
 *
 * Image identity is bound to this site's uploads URL before any attachment is trusted; the
 * resolved local ID is stored and the exported ID never is. Terms resolve by taxonomy and exact
 * slug, refusing ambiguity. The merge preserves unrelated swatches, is idempotent, and refuses a
 * conflicting file as a whole — through the real `import_filter_forms()` handler, before the form's
 * facets are deleted.
 *
 * Run with: php tests/test-admin-swatches-import.php
 */

declare(strict_types=1);

define( 'XFACETS_ALLOW_CLI_IMPORT_FILES', true );

require_once __DIR__ . '/fixtures/swatches-wp.php';

// --- What the filter form import handler needs around it ---------------------------------------

class XFS_Die extends Exception {}

function wp_delete_file( $file ) {
	@unlink( $file );
}

function wp_die( $message = '', $title = '', $args = array() ) {
	throw new XFS_Die( (string) $message );
}

function esc_html( $text ) {
	return (string) $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return (string) $text;
}

function wp_verify_nonce( $nonce, $action ) {
	return 'xfacets-import-forms' === $action && 'ok' === $nonce;
}

function sanitize_title( $title ) {
	return strtolower( trim( preg_replace( '/[^A-Za-z0-9]+/', '-', (string) $title ), '-' ) );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function absint( $value ) {
	return abs( (int) $value );
}

function wp_unique_post_slug( $slug, ...$args ) {
	return $slug;
}

function xfacets_get_default_filter_form_id() {
	return 7;
}

/** The site's Filters; a test without them sets `$GLOBALS['xfs_site_form']` to 0. */
function xfacets_get_site_filter_form_id() {
	return $GLOBALS['xfs_site_form'] ?? 7;
}

/** The default form: facets are recorded in `$GLOBALS['xfs_form']` so a test sees deletions. */
class XFS_Form {
	public function get_id() {
		return 7;
	}

	public function set_name( $name ) {
		$GLOBALS['xfs_form']['name'] = $name;
	}

	public function save() {}

	public function get_facets() {
		return array_map( static fn( $slug ) => new XFS_Facet( $slug ), $GLOBALS['xfs_form']['facets'] );
	}
}

/** A facet as the handler touches it: deletion and the setters of `save_posted_facet()`. */
class XFS_Facet {
	private $slug;

	public function __construct( $slug = '' ) {
		$this->slug = $slug;
	}

	public function delete( $force ) {
		$GLOBALS['xfs_form']['facets'] = array_values( array_diff( $GLOBALS['xfs_form']['facets'], array( $this->slug ) ) );
	}

	public function get_id() {
		return 0;
	}

	public function set_slug( $slug ) {
		$this->slug = $slug;
	}

	public function supports_value_exclusion() {
		return false;
	}

	public function supports_swatches() {
		return false;
	}

	public function save() {
		if ( ! empty( $GLOBALS['xfs_form']['fail_save'] ) ) {
			throw new RuntimeException( 'facet save failed' );
		}
		$GLOBALS['xfs_form']['facets'][] = $this->slug;
	}

	public function __call( $name, $args ) {
		return null;
	}
}

function xfacets_get_filter_form( $id ) {
	return new XFS_Form();
}

function xfacets_factory_create_facet( $id ) {
	$GLOBALS['xfs_factory_ids'][] = $id;

	return new XFS_Facet();
}

function xfacets_map_display_type_to_ui_facet_type( $display_type ) {
	return 'refinement_list';
}

require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-display-type.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-swatches.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-filter-forms.php';

// --- Helpers ---------------------------------------------------------------------------------

const XFS_LOCAL = 'https://shop.test/wp-content/uploads/';

function xfs_library( array $swatches ) {
	$library             = XFacets_Swatch_Library::empty_library();
	$library['swatches'] = $swatches;
	$library['next_id']  = $swatches ? max( array_column( $swatches, 'id' ) ) + 1 : 1;
	$library['revision'] = 3;

	return $library;
}

function xfs_file_swatch( array $overrides = array() ) {
	return array_merge( array( 'name' => 'Black', 'type' => 'color', 'color' => '#222222', 'mappings' => array() ), $overrides );
}

/** Parse, resolve and merge a file library into `$library` as the handler does, without writing. */
function xfs_merge( array $library, array $file_swatches, &$report = null ) {
	$parsed = XFacets_Swatch_Import::parse( array( 'schema' => 1, 'swatches' => $file_swatches ) );
	if ( is_wp_error( $parsed ) ) {
		return $parsed;
	}
	$report   = XFacets_Swatch_Import::empty_report();
	$resolved = XFacets_Swatch_Import::resolve( $parsed, $report );

	return XFacets_Swatch_Import::merge( $library, $resolved, $report );
}

/** Run the real import handler with a file; returns the wp_die message or null. */
function xfs_import_file( array $file ) {
	$path = tempnam( sys_get_temp_dir(), 'xfs-import-' );
	file_put_contents( $path, json_encode( $file ) );
	$_POST  = array( 'action' => 'xfacets-import-forms', '_xfacets_nonce' => 'ok' );
	$_FILES = array( 'file' => array( 'tmp_name' => $path, 'size' => filesize( $path ) ) );
	try {
		XFacets_Admin_Filter_Forms::import_filter_forms();
		$died = null;
	} catch ( XFS_Die $die ) {
		$died = $die->getMessage();
	}
	@unlink( $path );

	return $died;
}

function xfs_form_file( $swatch_library = null ) {
	$form = array(
		'id'     => 7,
		'name'   => 'Imported form',
		'facets' => array( array( 'id' => 0, 'title' => 'New', 'slug' => 'new-facet', 'source' => 'taxonomy', 'display_type' => 'checkbox', 'source_value' => array( 'taxonomy' => 'pa_color' ), 'show_see_more' => 'false', 'limit_visible_terms' => 20 ) ),
	);
	if ( null !== $swatch_library ) {
		$form['swatch_library'] = $swatch_library;
	}

	return array( 7 => $form );
}

function xfs_reset_form() {
	$GLOBALS['xfs_form'] = array( 'name' => 'Existing', 'facets' => array( 'old-a', 'old-b' ) );
}

$tests = array(

	// --- Image identity --------------------------------------------------------------------------

	'cross-site collision: same ID, file, MIME and size on another host is never accepted' => function () {
		xfs_reset();
		xfs_attachment( 123, '2026/10/black.jpg', 'image/jpeg', 1000 );
		$id = XFacets_Swatch_Import::resolve_image( 'https://other.test/wp-content/uploads/2026/10/black.jpg', 'image/jpeg', 1000 );
		xfacets_same( 0, $id, 'A foreign URL does not resolve, whatever local attachment 123 looks like.' );
		xfacets_same( 0, $GLOBALS['xfs']['remote'], 'Nothing was fetched.' );
	},
	'a destination URL resolves to the local attachment, whatever the exported ID was' => function () {
		xfs_reset();
		xfs_attachment( 123, '2026/10/other.jpg' );
		xfs_attachment( 456, '2026/10/black.jpg' );
		xfacets_same( 456, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/black.jpg', 'image/jpeg', 1000 ), 'The resolved local ID is used.' );
		$image  = array( 'url' => XFS_LOCAL . '2026/10/black.jpg', 'attachment_id' => 123, 'mime' => 'image/jpeg', 'filesize' => 1000 );
		$merged = xfs_merge( xfs_library( array() ), array( xfs_file_swatch( array( 'type' => 'image', 'image' => $image, 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ) ) ) );
		xfacets_same( 456, $merged['swatches'][0]['attachment_id'], 'Exported ID 123 never shortcuts resolution.' );
		xfacets_false( isset( $merged['swatches'][0]['pending_url'] ), 'A resolved image has no pending URL.' );
	},
	'the uploads origin and path are checked before any lookup' => function () {
		xfs_reset();
		xfs_attachment( 7, '2026/10/black.jpg' );
		xfs_attachment( 8, '2026/10/black-150x150.jpg', 'image/jpeg' );
		$cases = array(
			'other host'         => 'https://evil.test/wp-content/uploads/2026/10/black.jpg',
			'other port'         => 'https://shop.test:8443/wp-content/uploads/2026/10/black.jpg',
			'outside uploads'    => 'https://shop.test/wp-content/themes/2026/10/black.jpg',
			'traversal'          => 'https://shop.test/wp-content/uploads/../uploads/2026/10/black.jpg',
			'encoded traversal'  => 'https://shop.test/wp-content/uploads/2026/%2e%2e/2026/10/black.jpg',
			'query'              => 'https://shop.test/wp-content/uploads/2026/10/black.jpg?x=1',
			'fragment'           => 'https://shop.test/wp-content/uploads/2026/10/black.jpg#a',
			'credentials'        => 'https://user:pass@shop.test/wp-content/uploads/2026/10/black.jpg',
			'not http'           => 'ftp://shop.test/wp-content/uploads/2026/10/black.jpg',
			'base only'          => 'https://shop.test/wp-content/uploads/',
			'too long'           => XFS_LOCAL . str_repeat( 'a', 2100 ) . '.jpg',
		);
		foreach ( $cases as $label => $url ) {
			$normalized = XFacets_Swatch_Import::normalize_url( $url );
			$id         = null === $normalized ? 0 : XFacets_Swatch_Import::resolve_image( $normalized );
			xfacets_same( 0, $id, $label );
		}
		xfacets_same( 7, XFacets_Swatch_Import::resolve_image( 'http://SHOP.test/wp-content/uploads/2026/10/black.jpg' ), 'http/https and host case are interchangeable on the same host and path.' );
		xfacets_same( 8, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/black-150x150.jpg' ), 'A derivative file resolves only if it is itself an attachment.' );
	},
	'a local file that is not an allowed image, or is ambiguous, or mismatches the export stays unresolved' => function () {
		xfs_reset();
		xfs_attachment( 7, '2026/10/sheet.pdf', 'application/pdf' );
		xfs_attachment( 8, '2026/10/logo.svg', 'image/svg+xml' );
		xfs_attachment( 9, '2026/10/dup.jpg' );
		xfs_attachment( 10, '2026/10/dup.jpg' );
		xfs_attachment( 11, '2026/10/Case.jpg' );
		xfs_attachment( 12, '2026/10/sized.jpg', 'image/jpeg', 500 );
		xfacets_same( 0, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/sheet.pdf' ), 'A PDF is not an image.' );
		xfacets_same( 0, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/logo.svg' ), 'SVG is not an allowed type.' );
		xfacets_same( 0, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/dup.jpg' ), 'Two attachments with one file are ambiguous.' );
		xfacets_same( 0, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/case.jpg' ), 'File paths compare byte-exact, not by collation.' );
		xfacets_same( 0, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/sized.jpg', 'image/png' ), 'An exported MIME mismatch is unresolved.' );
		xfacets_same( 0, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/sized.jpg', 'image/jpeg', 501 ), 'An exported size mismatch is unresolved.' );
		xfacets_same( 12, XFacets_Swatch_Import::resolve_image( XFS_LOCAL . '2026/10/sized.jpg', 'image/jpeg', 500 ), 'Matching extra checks resolve.' );
	},
	'unresolved images keep a private pending identity and merge only by exact URL' => function () {
		xfs_reset();
		$foreign = array( 'url' => 'https://other.test/wp-content/uploads/2026/10/cotton.jpg', 'attachment_id' => 5 );
		$mapping = array( array( 'source' => 'meta_field', 'field' => 'material', 'value' => 'Cotton' ) );
		$first   = xfs_merge( xfs_library( array() ), array( xfs_file_swatch( array( 'name' => 'Cotton', 'type' => 'image', 'image' => $foreign, 'mappings' => $mapping ) ) ), $report );
		xfacets_same( array( 0, 'https://other.test/wp-content/uploads/2026/10/cotton.jpg' ), array( $first['swatches'][0]['attachment_id'], $first['swatches'][0]['pending_url'] ), 'Imported awaiting an image.' );
		xfacets_same( 1, $report['images_pending'], 'Reported as an image to choose.' );
		$again = xfs_merge( $first, array( xfs_file_swatch( array( 'name' => 'Cotton', 'type' => 'image', 'image' => $foreign, 'mappings' => $mapping ) ) ), $report );
		xfacets_same( $first['swatches'], $again['swatches'], 'Re-importing the same foreign image changes nothing.' );
		$other = xfs_merge( $first, array( xfs_file_swatch( array( 'name' => 'Cotton 2', 'type' => 'image', 'image' => array( 'url' => 'https://other.test/wp-content/uploads/2026/10/linen.jpg' ), 'mappings' => $mapping ) ) ) );
		xfacets_same( 'xfacets_swatches_import_conflict', $other->get_error_code(), 'A different unknown image is not "the same" just because both have ID 0.' );
		xfs_attachment( 7, '2026/10/cotton.jpg' );
		$local = xfs_merge( $first, array( xfs_file_swatch( array( 'name' => 'Cotton', 'type' => 'image', 'image' => array( 'url' => XFS_LOCAL . '2026/10/cotton.jpg' ), 'mappings' => $mapping ) ) ) );
		xfacets_same( 'xfacets_swatches_import_conflict', $local->get_error_code(), 'An unresolved image never equals a resolved one.' );
	},

	// --- Terms -----------------------------------------------------------------------------------

	'terms resolve by taxonomy and exact slug; exported IDs are ignored and ambiguity is refused' => function () {
		xfs_reset();
		$black = xfs_term( 'pa_color', 'black', 'Black', 'en' );
		$other = xfs_term( 'pa_color', 'white', 'White', 'en' );
		xfacets_same( $black, XFacets_Swatch_Import::resolve_term( 'pa_color', 'black', '' ), 'A unique slug resolves.' );
		$merged = xfs_merge( xfs_library( array() ), array( xfs_file_swatch( array( 'mappings' => array( array( 'source' => 'product_attribute', 'field' => 'pa_color', 'slug' => 'black', 'term_id' => $other ) ) ) ) ) );
		xfacets_same( $black, $merged['swatches'][0]['mappings'][0]['term_id'], 'An exported term ID pointing at another local term is ignored.' );
		$schwarz_shared = xfs_term( 'pa_color', 'black', 'Schwarz', 'de' );
		xfacets_same( 'xfacets_swatches_ambiguous_term', XFacets_Swatch_Import::resolve_term( 'pa_color', 'black', '' )->get_error_code(), 'A slug shared by two languages is ambiguous without a language.' );
		xfacets_same( $schwarz_shared, XFacets_Swatch_Import::resolve_term( 'pa_color', 'black', 'de' ), 'The file language picks exactly one.' );
		xfacets_same( 'xfacets_swatches_ambiguous_term', XFacets_Swatch_Import::resolve_term( 'pa_color', 'black', 'fr' )->get_error_code(), 'A language that matches none stays ambiguous.' );
		xfacets_same( 'xfacets_swatches_unresolved_term', XFacets_Swatch_Import::resolve_term( 'pa_color', 'blue', '' )->get_error_code(), 'A missing slug is unresolved.' );
		xfacets_same( 'xfacets_swatches_unresolved_term', XFacets_Swatch_Import::resolve_term( 'pa_size', 'black', '' )->get_error_code(), 'An attribute this site lacks is unresolved.' );
		$report = null;
		xfs_merge( xfs_library( array() ), array( xfs_file_swatch( array( 'mappings' => array(
			array( 'source' => 'product_attribute', 'field' => 'pa_color', 'slug' => 'black' ),
			array( 'source' => 'product_attribute', 'field' => 'pa_color', 'slug' => 'blue' ),
			array( 'source' => 'meta_field', 'field' => '_hidden', 'value' => 'x' ),
		) ) ) ), $report );
		xfacets_same( array( 1, 1, 1 ), array( $report['ambiguous_terms'], $report['unresolved_terms'], $report['meta_keys_not_indexed'] ), 'Skipped mappings are counted, never guessed.' );
	},

	// --- Merge -----------------------------------------------------------------------------------

	'the merge is additive, keeps unrelated swatches and allocates local IDs' => function () {
		xfs_reset();
		$existing = xfs_library( array(
			array( 'id' => 4, 'name' => 'Mine', 'type' => 'color', 'color' => '#ff0000', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Red' ) ) ),
		) );
		$merged = xfs_merge( $existing, array( xfs_file_swatch( array( 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ) ) ), $report );
		xfacets_same( array( 4, 5 ), array_column( $merged['swatches'], 'id' ), 'The existing swatch stays; the new one gets the next local ID.' );
		xfacets_same( 6, $merged['next_id'], 'IDs from the file are never used.' );
		xfacets_same( 3, $merged['revision'], 'The merge does not take a revision from the file; the writer bumps it.' );
		xfacets_same( array( 1, 1 ), array( $report['swatches_added'], $report['mappings_added'] ), 'Counts.' );
	},
	'identical mappings are no change; a different visual refuses the whole file' => function () {
		xfs_reset();
		$existing = xfs_library( array(
			array( 'id' => 1, 'name' => 'Black', 'type' => 'color', 'color' => '#222222', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ),
		) );
		$same = xfs_merge( $existing, array( xfs_file_swatch( array( 'name' => 'Renamed', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ) ) ), $report );
		xfacets_same( $existing['swatches'], $same['swatches'], 'Same value, same color: nothing changes.' );
		xfacets_same( 1, $report['already_present'], 'Counted as already present.' );
		$clash = xfs_merge( $existing, array(
			xfs_file_swatch( array( 'name' => 'Fine', 'color' => '#00ff00', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Green' ) ) ) ),
			xfs_file_swatch( array( 'name' => 'Jet', 'color' => '#000000', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ) ),
		) );
		xfacets_same( 'xfacets_swatches_import_conflict', $clash->get_error_code(), 'One clash refuses everything, including the harmless swatch.' );
		xfacets_contains( '“Black” here but “Jet” in the file', $clash->get_error_message(), 'The message names both swatches.' );
		$in_file = xfs_merge( xfs_library( array() ), array(
			xfs_file_swatch( array( 'name' => 'A', 'color' => '#000000', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'X' ) ) ) ),
			xfs_file_swatch( array( 'name' => 'B', 'color' => '#ffffff', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'X' ) ) ) ),
		) );
		xfacets_same( 'xfacets_swatches_import_conflict', $in_file->get_error_code(), 'A file that maps one value twice differently is refused.' );
	},
	'malformed files are refused as a whole' => function () {
		xfs_reset();
		foreach ( array(
			'schema'       => array( 'schema' => 2, 'swatches' => array() ),
			'not a list'   => array( 'schema' => 1, 'swatches' => array( 'a' => xfs_file_swatch() ) ),
			'text type'    => array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'type' => 'text' ) ) ) ),
			'bad color'    => array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'color' => 'red' ) ) ) ),
			'no image url' => array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'type' => 'image', 'image' => array( 'attachment_id' => 5 ) ) ) ) ),
			'bad value'    => array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'c', 'value' => '' ) ) ) ) ) ),
			'26 mappings'  => array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'mappings' => array_fill( 0, 26, array( 'source' => 'meta_field', 'field' => 'c', 'value' => 'v' ) ) ) ) ) ),
		) as $label => $data ) {
			xfacets_same( 'xfacets_swatches_import_invalid', XFacets_Swatch_Import::parse( $data )->get_error_code(), $label );
		}
	},
	'export then import on the same site changes nothing' => function () {
		xfs_reset();
		$black = xfs_term( 'pa_color', 'black', 'Black' );
		xfs_attachment( 7, '2026/10/cotton.jpg' );
		$library = xfs_library( array(
			array( 'id' => 1, 'name' => 'Black', 'type' => 'color', 'color' => '#222222', 'mappings' => array(
				array( 'source' => 'product_attribute', 'field' => 'pa_color', 'term_id' => $black ),
				array( 'source' => 'meta_field', 'field' => 'product_color', 'value' => '0' ),
			) ),
			array( 'id' => 2, 'name' => 'Cotton', 'type' => 'image', 'attachment_id' => 7, 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'material', 'value' => 'Cotton' ) ) ),
		) );
		$export = json_decode( json_encode( XFacets_Swatch_Import::export_library( $library ) ), true );
		xfacets_same( array( 'source' => 'product_attribute', 'field' => 'pa_color', 'slug' => 'black', 'lang' => '', 'term_id' => $black ), $export['swatches'][0]['mappings'][0], 'Terms export by slug; the ID is informational.' );
		xfacets_same( XFS_LOCAL . '2026/10/cotton.jpg', $export['swatches'][1]['image']['url'], 'Images export by URL.' );
		$merged = xfs_merge( $library, $export['swatches'], $report );
		xfacets_same( $library, $merged, 'Nothing changes.' );
		xfacets_same( array( 0, 3 ), array( $report['swatches_added'], $report['already_present'] ), 'Everything is already present.' );
	},

	// --- The real import handler -----------------------------------------------------------------

	'a conflicting library refuses the import before the form facets are deleted' => function () {
		xfs_reset();
		xfs_reset_form();
		xfs_store_library( xfs_library( array(
			array( 'id' => 1, 'name' => 'Black', 'type' => 'color', 'color' => '#222222', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ),
		) ) );
		$before = xfs_stored_library();
		$died   = xfs_import_file( xfs_form_file( array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'color' => '#000000', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ) ) ) ) ) );
		xfacets_contains( 'Nothing was changed', (string) $died, 'The import stops with an explanation.' );
		xfacets_same( array( 'old-a', 'old-b' ), $GLOBALS['xfs_form']['facets'], 'The form facets were not touched.' );
		xfacets_same( $before, xfs_stored_library(), 'The library was not touched.' );
	},
	'a malformed library refuses the import before anything changes' => function () {
		xfs_reset();
		xfs_reset_form();
		$died = xfs_import_file( xfs_form_file( array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'type' => 'text' ) ) ) ) ) );
		xfacets_contains( 'not valid', (string) $died, 'Refused.' );
		xfacets_same( array( 'old-a', 'old-b' ), $GLOBALS['xfs_form']['facets'], 'Facets intact.' );
		xfacets_same( null, xfs_stored_library(), 'No library written.' );
	},
	'a file without a library leaves the shared library untouched' => function () {
		xfs_reset();
		xfs_reset_form();
		xfs_store_library( xfs_library( array( array( 'id' => 1, 'name' => 'Keep', 'type' => 'color', 'color' => '#123456', 'mappings' => array() ) ) ) );
		$before = xfs_stored_library();
		xfacets_same( null, xfs_import_file( xfs_form_file() ), 'Imported.' );
		xfacets_same( array( 'new-facet' ), $GLOBALS['xfs_form']['facets'], 'The form was replaced as before.' );
		xfacets_same( $before, xfs_stored_library(), 'The library is exactly as it was.' );
		xfacets_same( false, get_transient( 'xfacets_swatch_import_1' ), 'No swatch report for a file without swatches.' );
	},
	'a valid library merges, the form is replaced and the counts are kept for the editor' => function () {
		xfs_reset();
		xfs_reset_form();
		xfs_store_library( xfs_library( array( array( 'id' => 1, 'name' => 'Keep', 'type' => 'color', 'color' => '#123456', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Keep' ) ) ) ) ) );
		$file = xfs_form_file( array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ) ) ) ) );
		xfacets_same( null, xfs_import_file( $file ), 'Imported.' );
		$stored = xfs_stored_library();
		xfacets_same( array( 'Keep', 'Black' ), array_column( $stored['swatches'], 'name' ), 'Unrelated swatches are preserved.' );
		xfacets_same( 4, $stored['revision'], 'Written once through the guarded writer.' );
		xfacets_same( array( 'new-facet' ), $GLOBALS['xfs_form']['facets'], 'The form was replaced.' );
		xfacets_same( 1, get_transient( 'xfacets_swatch_import_1' )['swatches_added'], 'The editor will show the counts.' );
		$state = XFacets_Admin_Swatches::get_bootstrap_state();
		xfacets_same( 1, $state['import']['swatches_added'], 'The next editor screen shows them once.' );
		xfacets_same( false, get_transient( 'xfacets_swatch_import_1' ), 'And only once.' );
	},
	'a facet failure after the library write converges on retry' => function () {
		xfs_reset();
		xfs_reset_form();
		$file = xfs_form_file( array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ) ) ) ) );
		$GLOBALS['xfs_form']['fail_save'] = true;
		try {
			xfs_import_file( $file );
			xfacets_fail( 'The fixture should have failed the facet save.' );
		} catch ( RuntimeException $failure ) {
			xfacets_same( 'facet save failed', $failure->getMessage(), 'The facet step failed after the library step.' );
		}
		$after_failure = xfs_stored_library();
		xfacets_same( 1, count( $after_failure['swatches'] ), 'The additive library step had landed.' );
		$GLOBALS['xfs_form']['fail_save'] = false;
		xfacets_same( null, xfs_import_file( $file ), 'The retry succeeds.' );
		xfacets_same( $after_failure['swatches'], xfs_stored_library()['swatches'], 'The retry added nothing twice.' );
		xfacets_same( array( 'new-facet' ), $GLOBALS['xfs_form']['facets'], 'The form is complete.' );
	},
	'an oversized file is refused before decoding' => function () {
		xfs_reset();
		xfs_reset_form();
		$path = tempnam( sys_get_temp_dir(), 'xfs-big-' );
		file_put_contents( $path, '{}' );
		$_POST  = array( 'action' => 'xfacets-import-forms', '_xfacets_nonce' => 'ok' );
		$_FILES = array( 'file' => array( 'tmp_name' => $path, 'size' => 3 * 1024 * 1024 ) );
		try {
			XFacets_Admin_Filter_Forms::import_filter_forms();
			xfacets_fail( 'An oversized file must be refused.' );
		} catch ( XFS_Die $die ) {
			xfacets_contains( '2 MB', $die->getMessage(), 'Refused with the limit.' );
		}
		@unlink( $path );
		xfacets_same( array( 'old-a', 'old-b' ), $GLOBALS['xfs_form']['facets'], 'Nothing changed.' );
	},

	// --- QA corrections: missing images and entries without values ------------------------------

	'a deleted image exports as missing and the export imports again' => function () {
		xfs_reset();
		$library = xfs_library( array(
			array( 'id' => 1, 'name' => 'Missing image', 'type' => 'image', 'attachment_id' => 77, 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ),
		) );
		$export = json_decode( json_encode( XFacets_Swatch_Import::export_library( $library ) ), true );
		xfacets_same( array( 'missing' => true ), $export['swatches'][0]['image'], 'Attachment 77 is gone: no URL is invented and no ID is exported.' );
		xfacets_false( is_wp_error( XFacets_Swatch_Import::parse( $export ) ), 'The plugin accepts its own export.' );
		$same = xfs_merge( $library, $export['swatches'], $report );
		xfacets_same( $library, $same, 'Replaying it on the same site changes nothing: missing equals missing.' );
		xfacets_same( 1, $report['already_present'], 'Its value is recognised.' );
		$other = xfs_merge( xfs_library( array() ), $export['swatches'], $report );
		xfacets_same( array( 'id' => 1, 'name' => 'Missing image', 'type' => 'image', 'attachment_id' => 0, 'pending_url' => '', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ), $other['swatches'][0], 'On another site the swatch and its value arrive, awaiting an image.' );
		xfacets_same( 1, $report['images_missing'], 'Reported as an image missing.' );
		xfacets_same( $other, xfs_merge( $other, $export['swatches'] ), 'Importing it again there changes nothing.' );
		xfacets_same( array( 'missing' => true ), XFacets_Swatch_Import::export_library( $other )['swatches'][0]['image'], 'And it exports as missing again.' );
		xfs_attachment( 7, '2026/10/cotton.jpg' );
		$taken = xfs_library( array( array( 'id' => 1, 'name' => 'Cotton', 'type' => 'image', 'attachment_id' => 7, 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ) ) );
		xfacets_same( 'xfacets_swatches_import_conflict', xfs_merge( $taken, $export['swatches'] )->get_error_code(), 'A value that has a real image here is not silently matched by a missing one.' );
		xfacets_same( 0, $GLOBALS['xfs']['remote'], 'Nothing was fetched.' );
	},
	'the missing state is validated' => function () {
		xfs_reset();
		foreach ( array(
			'missing with a url'  => array( 'missing' => true, 'url' => XFS_LOCAL . 'a.jpg' ),
			'missing as a string' => array( 'missing' => 'true' ),
			'empty url'           => array( 'url' => '' ),
			'nothing'             => array(),
		) as $label => $image ) {
			xfacets_same( 'xfacets_swatches_import_invalid', XFacets_Swatch_Import::parse( array( 'schema' => 1, 'swatches' => array( xfs_file_swatch( array( 'type' => 'image', 'image' => $image ) ) ) ) )->get_error_code(), $label );
		}
	},
	'entries without values are kept, once, beside unrelated entries' => function () {
		xfs_reset();
		xfs_attachment( 7, '2026/10/cotton.jpg' );
		$source = xfs_library( array(
			array( 'id' => 1, 'name' => 'Palette black', 'type' => 'color', 'color' => '#111111', 'mappings' => array() ),
			array( 'id' => 2, 'name' => 'Palette cotton', 'type' => 'image', 'attachment_id' => 7, 'mappings' => array() ),
			array( 'id' => 3, 'name' => 'Palette missing', 'type' => 'image', 'attachment_id' => 404, 'mappings' => array() ),
		) );
		$export      = json_decode( json_encode( XFacets_Swatch_Import::export_library( $source ) ), true );
		$destination = xfs_library( array( array( 'id' => 9, 'name' => 'Theirs', 'type' => 'color', 'color' => '#abcdef', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Teal' ) ) ) ) );
		$first       = xfs_merge( $destination, $export['swatches'], $report );
		xfacets_same( array( 'Theirs', 'Palette black', 'Palette cotton', 'Palette missing' ), array_column( $first['swatches'], 'name' ), 'Every unmapped entry arrives; the unrelated one stays.' );
		xfacets_same( array( 9, 10, 11, 12 ), array_column( $first['swatches'], 'id' ), 'Local IDs.' );
		xfacets_same( array( 3, 3, 0 ), array( $report['swatches_added'], $report['unmapped_entries'], $report['entries_without_resolved_values'] ), 'Reported as entries the file maps to nothing.' );
		xfacets_same( array( 7, 0 ), array( $first['swatches'][2]['attachment_id'], $first['swatches'][3]['attachment_id'] ), 'The local image resolves; the missing one waits.' );
		xfacets_same( $first, xfs_merge( $first, $export['swatches'] ), 'A repeated import adds nothing.' );
	},
	'values that cannot be resolved here keep their entry, are reported, and join it later' => function () {
		xfs_reset();
		$file   = array( xfs_file_swatch( array( 'name' => 'Navy', 'color' => '#1f2a44', 'mappings' => array( array( 'source' => 'product_attribute', 'field' => 'pa_color', 'slug' => 'navy', 'lang' => '' ) ) ) ) );
		$first  = xfs_merge( xfs_library( array() ), $file, $report );
		xfacets_same( array( array( 'Navy' ), array() ), array( array_column( $first['swatches'], 'name' ), $first['swatches'][0]['mappings'] ), 'The entry is kept without the value.' );
		xfacets_same( array( 1, 0, 1 ), array( $report['unresolved_terms'], $report['unmapped_entries'], $report['entries_without_resolved_values'] ), 'Counted as unresolved, not as an intentionally empty entry.' );
		xfacets_same( $first, xfs_merge( $first, $file ), 'Repeating it while the term is still missing adds no duplicate.' );
		$navy  = xfs_term( 'pa_color', 'navy', 'Navy' );
		$later = xfs_merge( $first, $file, $report );
		xfacets_same( 1, count( $later['swatches'] ), 'Once the term exists, no second Navy appears.' );
		xfacets_same( array( array( 'source' => 'product_attribute', 'field' => 'pa_color', 'term_id' => $navy ) ), $later['swatches'][0]['mappings'], 'The value joins the existing entry.' );
		xfacets_same( array( 0, 1, 1 ), array( $report['swatches_added'], $report['swatches_extended'], $report['mappings_added'] ), 'Reported as a swatch given a new value.' );
	},
	'a deleted term leaves an entry without values that round-trips' => function () {
		xfs_reset();
		$gone    = xfs_term( 'pa_color', 'gone', 'Gone' );
		$library = xfs_library( array( array( 'id' => 1, 'name' => 'Gone', 'type' => 'color', 'color' => '#333333', 'mappings' => array( array( 'source' => 'product_attribute', 'field' => 'pa_color', 'term_id' => $gone ) ) ) ) );
		unset( $GLOBALS['xfs']['terms'][ $gone ] );
		$export = json_decode( json_encode( XFacets_Swatch_Import::export_library( $library ) ), true );
		xfacets_same( array(), $export['swatches'][0]['mappings'], 'The deleted term has no portable identity left.' );
		$elsewhere = xfs_merge( xfs_library( array() ), $export['swatches'], $report );
		xfacets_same( array( 'Gone' ), array_column( $elsewhere['swatches'], 'name' ), 'The entry still arrives.' );
		xfacets_same( $library, xfs_merge( $library, $export['swatches'] ), 'On its own site it is recognised by name and color: no duplicate.' );
	},
	'repeated values are coalesced; differing visuals in one file still refuse' => function () {
		xfs_reset();
		$value  = array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' );
		$merged = xfs_merge( xfs_library( array() ), array( xfs_file_swatch( array( 'mappings' => array( $value, $value ) ) ), xfs_file_swatch( array( 'mappings' => array( $value ) ) ) ), $report );
		xfacets_same( 1, count( $merged['swatches'] ), 'One entry.' );
		xfacets_same( array( $value ), $merged['swatches'][0]['mappings'], 'One value.' );
		$refused = xfs_merge( xfs_library( array() ), array( xfs_file_swatch( array( 'mappings' => array( $value ) ) ), xfs_file_swatch( array( 'name' => 'Jet', 'color' => '#000000', 'mappings' => array( $value ) ) ) ) );
		xfacets_same( 'xfacets_swatches_import_conflict', $refused->get_error_code(), 'Two visuals for one value refuse the file.' );
	},
	'through the form handler: a library with a deleted image and empty entries replays and restores' => function () {
		xfs_reset();
		xfs_reset_form();
		$library = xfs_library( array(
			array( 'id' => 1, 'name' => 'Missing image', 'type' => 'image', 'attachment_id' => 77, 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Black' ) ) ),
			array( 'id' => 2, 'name' => 'Palette', 'type' => 'color', 'color' => '#444444', 'mappings' => array() ),
			array( 'id' => 3, 'name' => 'Red', 'type' => 'color', 'color' => '#ff0000', 'mappings' => array( array( 'source' => 'meta_field', 'field' => 'color', 'value' => 'Red' ) ) ),
		) );
		xfs_store_library( $library );
		$file = json_decode( json_encode( xfs_form_file( XFacets_Swatch_Import::export_library( $library ) ) ), true );
		xfacets_same( null, xfs_import_file( $file ), 'The same site imports its own export.' );
		xfacets_same( $library['swatches'], xfs_stored_library()['swatches'], 'Nothing changed in the library.' );
		xfacets_same( array( 'new-facet' ), $GLOBALS['xfs_form']['facets'], 'The form was restored.' );
		xfs_reset();
		xfs_reset_form();
		xfacets_same( null, xfs_import_file( $file ), 'An empty site imports it.' );
		xfacets_same( array( 'Missing image', 'Palette', 'Red' ), array_column( xfs_stored_library()['swatches'], 'name' ), 'All three entries arrive.' );
		xfacets_same( 1, get_transient( 'xfacets_swatch_import_1' )['images_missing'], 'The missing image is reported.' );
	},

	// --- One set of Filters (XFT-146) ------------------------------------------------------------

	'an import creates its facets anew and never adopts a facet ID named by the file' => function () {
		xfs_reset();
		xfs_reset_form();
		$GLOBALS['xfs_factory_ids'] = array();
		$file                       = xfs_form_file();
		$file[7]['id']              = 99;
		$file[7]['facets'][0]['id'] = 501;
		$file[7]['facets'][]        = array( 'id' => '502' ) + $file[7]['facets'][0];
		xfacets_same( null, xfs_import_file( $file ), 'A valid file from a form with another ID imports.' );
		xfacets_same( array( 0, 0 ), $GLOBALS['xfs_factory_ids'], 'A facet ID from the file was used as an identity on this site.' );
		xfacets_same( array( 'Imported form', array( 'new-facet', 'new-facet' ) ), array( $GLOBALS['xfs_form']['name'], $GLOBALS['xfs_form']['facets'] ), 'The Filters were not replaced by the file.' );
	},
	'without Filters an import is refused and no form is created or changed' => function () {
		xfs_reset();
		xfs_reset_form();
		$GLOBALS['xfs_factory_ids'] = array();
		$GLOBALS['xfs_site_form']   = 0;
		$died                       = xfs_import_file( xfs_form_file() );
		unset( $GLOBALS['xfs_site_form'] );
		xfacets_contains( 'no Filters to import into', (string) $died, 'The import was not refused.' );
		xfacets_same( array( 'Existing', array( 'old-a', 'old-b' ), array() ), array( $GLOBALS['xfs_form']['name'], $GLOBALS['xfs_form']['facets'], $GLOBALS['xfs_factory_ids'] ), 'A refused import changed something.' );
	},
	'a file whose facet list holds a non-object is refused before anything is deleted' => function () {
		xfs_reset();
		xfs_reset_form();
		$file                 = xfs_form_file();
		$file[7]['facets'][] = 'not a facet';
		xfacets_contains( 'contains no facets', (string) xfs_import_file( $file ), 'A malformed facet list was imported.' );
		xfacets_same( array( 'old-a', 'old-b' ), $GLOBALS['xfs_form']['facets'], 'The existing facets were deleted.' );
	},
);

xfacets_run( $tests, 'swatch import' );

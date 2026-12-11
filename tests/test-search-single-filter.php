<?php
/**
 * One set of Filters per site (XFT-146): the page render, the shortcode, the PHP helper and
 * every REST refinement resolve the same configured default filter form.
 *
 * Covers the legacy `form-id` policy (omitted, default, other, missing, deleted, malformed),
 * the editor-only refusal notice, page/REST agreement of `XFacets_Page_Facets` with a page that
 * names another form, several placements on one page, a site without Filters, and that the
 * category scope and the Popular Facets collection context stay keyed by the default form and
 * keep refusing every other form.
 *
 * Run with: php tests/test-search-single-filter.php
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

// --- WordPress stubs --------------------------------------------------------------------------

class WP_Error {
	private $code;
	private $message;

	public function __construct( $code = '', $message = '' ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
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

function __( $text, $domain = null ) {
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_html__( $text, $domain = null ) {
	return esc_html( $text );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function absint( $value ) {
	return abs( (int) $value );
}

function apply_filters( $hook, $value ) {
	return $value;
}

function add_action() {}

function add_shortcode() {}

function sanitize_key( $key ) {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}

function wp_json_encode( $value ) {
	return json_encode( $value );
}

function wp_enqueue_script( $handle ) {
	$GLOBALS['xf_enqueued'][] = $handle;
}

function wp_enqueue_style() {}

function wp_unique_id( $prefix ) {
	return $prefix . 1;
}

function esc_attr_e( $text ) {
	echo esc_attr( $text );
}

function esc_html_e( $text ) {
	echo esc_html( $text );
}

function get_option( $name, $default = false ) {
	return 'xfacets_default_filter_form_id' === $name ? ( $GLOBALS['xf_default'] ?? $default ) : $default;
}

function current_user_can( $capability ) {
	return ! empty( $GLOBALS['xf_editor'] ) && 'edit_posts' === $capability;
}

function shortcode_atts( $pairs, $atts ) {
	$atts = (array) $atts;
	$out  = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}

	return $out;
}

/** Runs `[xfacets_filter_form …]` like WordPress: double-quoted attributes only. */
function do_shortcode( $text ) {
	$GLOBALS['xf_shortcodes'][] = $text;
	if ( 1 !== preg_match( '/^\[xfacets_filter_form((?: [a-z-]+="[^"]*")*)\]$/', $text, $match ) ) {
		return 'UNPARSED:' . $text;
	}
	preg_match_all( '/ ([a-z-]+)="([^"]*)"/', $match[1], $pairs, PREG_SET_ORDER );
	$atts = array();
	foreach ( $pairs as $pair ) {
		$atts[ $pair[1] ] = $pair[2];
	}

	return xfacets_filter_form_shortcode( '' === $match[1] ? '' : $atts );
}

/** A saved facet as the storefront reads it. */
final class XF_Facet {
	private $row;

	public function __construct( array $row ) {
		$this->row = $row;
	}

	public function get_id() {
		return $this->row['id'];
	}

	public function get_slug() {
		return $this->row['slug'];
	}

	public function get_display_type() {
		return $this->row['display_type'] ?? 'checkbox';
	}

	public function get_source() {
		return $this->row['source'] ?? 'taxonomy';
	}

	public function get_source_value() {
		return $this->row['source_value'] ?? 'pa_color';
	}

	public function get_show_when() {
		return $this->row['show_when'] ?? 'always';
	}

	public function get_type() {
		return 'refinement_list';
	}
}

/** A saved filter form; an unknown ID is a new, unsaved form with ID 0, as in the plugin. */
final class XF_Form {
	private $id;

	public function __construct( $id ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_facets() {
		$GLOBALS['xf_form_reads'][] = $this->id;

		return array_map( static fn( $row ) => new XF_Facet( $row ), $GLOBALS['xf_forms'][ $this->id ] ?? array() );
	}
}

function xfacets_get_filter_form( $id ) {
	$id = (int) $id;

	return new XF_Form( isset( $GLOBALS['xf_forms'][ $id ] ) ? $id : 0 );
}

function xfacets_map_facets_to_app_state( $facets ) {
	$state = array();
	foreach ( $facets as $facet ) {
		$state[ $facet->get_slug() ] = array( 'id' => $facet->get_id() );
	}

	return $state;
}

final class XFacets_Facet_Order_Resolver {
	public static function for_render( $form ): array {
		return array( 'source' => 'configured', 'order' => array_map( static fn( $facet ) => $facet->get_id(), $form->get_facets() ) );
	}
}

require_once __DIR__ . '/lib/assertions.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-display-type.php';
require_once dirname( __DIR__ ) . '/includes/xfacets-functions.php';
require_once dirname( __DIR__ ) . '/includes/xfacets-shortcode-functions.php';
require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-page-facets.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-scope.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-context.php';

use XFacets\Models\XFacets_Page_Facets;

// --- Fixtures -----------------------------------------------------------------------------------

/**
 * Form 84 is the site's Filters (with a hidden category pin facet); form 85 is a historical
 * second form with facets of its own; 86 was deleted.
 */
function xf_reset( array $overrides = array() ): void {
	$GLOBALS['xf_default'] = $overrides['default'] ?? '84';
	$GLOBALS['xf_forms']   = $overrides['forms'] ?? array(
		84 => array(
			array( 'id' => 111, 'slug' => 'color' ),
			array( 'id' => 112, 'slug' => 'cat', 'source' => 'taxonomy', 'source_value' => 'product_cat', 'show_when' => 'hidden' ),
			array( 'id' => 113, 'slug' => 'broken', 'display_type' => 'not-a-type' ),
		),
		85 => array(
			array( 'id' => 211, 'slug' => 'material' ),
			array( 'id' => 212, 'slug' => 'color', 'display_type' => 'radio' ),
		),
	);
	$GLOBALS['xf_editor']     = false;
	$GLOBALS['xf_enqueued']   = array();
	$GLOBALS['xf_shortcodes'] = array();
	$GLOBALS['xf_form_reads'] = array();
	unset( $GLOBALS['xfacets_used_search_facets'] );
	$GLOBALS['post'] = null;
}

/** The form ID a rendered mount point carries, or null when nothing was mounted. */
function xf_mounted_form( string $html ): ?int {
	return 1 === preg_match( '/class="xfacets-form-app form-id-(\d+)"/', $html, $match ) ? (int) $match[1] : null;
}

function xf_page_facets_for( ?string $content ): array {
	$GLOBALS['post'] = null === $content ? null : (object) array( 'post_content' => $content );
	$page            = new XFacets_Page_Facets();

	return array( array_keys( $page->get_facets() ), $page->get_form_ids() );
}

// --- Tests --------------------------------------------------------------------------------------

$tests = array(

	'legacy references: omitted and the default ID resolve the Filters, everything else is refused' => static function (): void {
		xf_reset();
		foreach ( array( null, '', '0', 0, '84', 84, ' 84 ' ) as $requested ) {
			xfacets_same( 84, xfacets_resolve_filter_form_reference( $requested ), 'Reference ' . var_export( $requested, true ) . ' did not resolve the Filters.' );
		}
		foreach ( array( '85', 85, '86', '999', '-84', '084', '84abc', 'abc', '8 4', array( 84 ), 84.0, true, '84"]' ) as $requested ) {
			$resolved = xfacets_resolve_filter_form_reference( $requested );
			xfacets_true( is_wp_error( $resolved ) && 'xfacets_filter_form_unsupported' === $resolved->get_error_code(), 'Reference ' . var_export( $requested, true ) . ' was not refused.' );
		}
	},

	'a deleted or unset default leaves no Filters, and an explicit other ID is still refused' => static function (): void {
		xf_reset( array( 'default' => '86' ) );
		xfacets_same( 0, xfacets_get_site_filter_form_id(), 'A deleted default form counted as the Filters.' );
		xfacets_same( 'xfacets_filter_form_missing', xfacets_resolve_filter_form_reference( '' )->get_error_code(), 'An omitted reference did not report missing Filters.' );
		xfacets_same( 'xfacets_filter_form_missing', xfacets_resolve_filter_form_reference( '86' )->get_error_code(), 'The deleted default ID did not report missing Filters.' );
		xfacets_same( 'xfacets_filter_form_unsupported', xfacets_resolve_filter_form_reference( '85' )->get_error_code(), 'Another existing form stood in for missing Filters.' );
		xf_reset( array( 'default' => false ) );
		xfacets_same( 0, xfacets_get_site_filter_form_id(), 'An unset default counted as Filters.' );
	},

	'the shortcode renders the Filters for an omitted or default ID on every placement' => static function (): void {
		xf_reset();
		foreach ( array( '', array( 'form-id' => '84' ), array( 'mobile-display' => 'inline' ), array( 'form-id' => '0', 'mobile-display' => 'inline' ) ) as $atts ) {
			$html = xfacets_filter_form_shortcode( $atts );
			xfacets_same( 84, xf_mounted_form( $html ), 'Attributes ' . json_encode( $atts ) . ' did not render the Filters.' );
			xfacets_contains( '&quot;form_id&quot;:84', $html, 'The bootstrap state names another form.' );
		}
		xfacets_true( ! empty( $GLOBALS['xfacets_used_search_facets'] ), 'A rendered placement did not mark the page.' );
		xfacets_contains( 'xfacets-search-app-facets', implode( ',', $GLOBALS['xf_enqueued'] ), 'The facet app was not enqueued.' );
	},

	'another, deleted or malformed form-id renders nothing for visitors and never another form' => static function (): void {
		foreach ( array( '85', '86', '999', 'abc', '-1' ) as $requested ) {
			xf_reset();
			$html = xfacets_filter_form_shortcode( array( 'form-id' => $requested ) );
			xfacets_same( '', $html, 'Visitors saw output for form-id ' . $requested . '.' );
			xfacets_same( array( array(), false, array() ), array( $GLOBALS['xf_enqueued'], isset( $GLOBALS['xfacets_used_search_facets'] ), $GLOBALS['xf_form_reads'] ), 'A refused form-id ' . $requested . ' enqueued, marked the page or read a form.' );
		}
	},

	'editors get a short notice for a refused form-id that names no form and no ID' => static function (): void {
		xf_reset();
		$GLOBALS['xf_editor'] = true;
		$html                 = xfacets_filter_form_shortcode( array( 'form-id' => '85' ) );
		xfacets_contains( 'xfacets-filter-form__configuration-message', $html, 'Editors got no notice.' );
		xfacets_contains( 'Remove its form-id attribute', $html, 'The notice does not say how to fix it.' );
		xfacets_not_contains( '85', $html, 'The notice names the refused form.' );
		xfacets_same( null, xf_mounted_form( $html ), 'The notice came with a mounted form.' );
	},

	'without Filters the shortcode keeps its existing not-found message' => static function (): void {
		xf_reset( array( 'default' => '0' ) );
		xfacets_same( 'shortcode filter form not found', xfacets_filter_form_shortcode( '' ), 'An omitted ID changed its missing-form output.' );
	},

	'the PHP helper works without an argument and keeps the old signature' => static function (): void {
		$cases = array(
			'none'    => array( array(), '[xfacets_filter_form]', 84 ),
			'zero'    => array( array( 0 ), '[xfacets_filter_form]', 84 ),
			'default' => array( array( 84 ), '[xfacets_filter_form form-id="84"]', 84 ),
			'string'  => array( array( '84' ), '[xfacets_filter_form form-id="84"]', 84 ),
			'other'   => array( array( 85 ), '[xfacets_filter_form form-id="85"]', null ),
			'hostile' => array( array( '84" mobile-display="inline' ), '[xfacets_filter_form form-id="invalid"]', null ),
			'array'   => array( array( array( 84 ) ), '[xfacets_filter_form form-id="invalid"]', null ),
		);
		foreach ( $cases as $label => list( $args, $text, $form ) ) {
			xf_reset();
			ob_start();
			xfacets_filter_form( ...$args );
			$html = (string) ob_get_clean();
			xfacets_same( array( array( $text ), $form ), array( $GLOBALS['xf_shortcodes'], xf_mounted_form( $html ) ), 'Helper call ' . $label . '.' );
		}
	},

	'page render and REST refinement resolve the same facets and form, whatever the page content names' => static function (): void {
		xf_reset();
		$rest = xf_page_facets_for( null );
		xfacets_same( array( array( 'color', 'cat' ), array( 84 ) ), $rest, 'REST did not resolve the Filters (invalid display types are left out).' );
		foreach ( array(
			'no shortcode'          => 'Plain page',
			'default shortcode'     => '[xfacets_filter_form][xfacets_search_results]',
			'default ID'            => '[xfacets_filter_form form-id="84"]',
			'another form'          => '[xfacets_filter_form form-id="85"][xfacets_search_results]',
			'two placements'        => '[xfacets_filter_form][xfacets_filter_form form-id="84" mobile-display="inline"]',
			'default and another'   => '[xfacets_filter_form form-id="84"][xfacets_filter_form form-id="85"]',
			'deleted form'          => '[xfacets_filter_form form-id="86"]',
			'block'                 => '<!-- wp:xfacets/filter-form /-->',
		) as $label => $content ) {
			xfacets_same( $rest, xf_page_facets_for( $content ), 'The page (' . $label . ') resolved differently from its REST refinement.' );
		}
		xfacets_false( in_array( 85, $GLOBALS['xf_form_reads'], true ), 'Another form was read for the listing.' );
	},

	'a site without Filters resolves no facets and no form on page and REST alike' => static function (): void {
		xf_reset( array( 'default' => '86' ) );
		xfacets_same( array( array(), array() ), xf_page_facets_for( null ), 'REST resolved a form without Filters.' );
		xfacets_same( array( array(), array() ), xf_page_facets_for( '[xfacets_filter_form form-id="85"]' ), 'A page fell back to another form.' );
	},

	'category scope is keyed by the Filters on page and REST, and the usage guard still refuses other forms' => static function (): void {
		xf_reset();
		$rows  = static fn( int $form_id ): array => array_map(
			static fn( $row ) => array(
				'id'           => $row['id'],
				'slug'         => $row['slug'],
				'source'       => $row['source'] ?? 'taxonomy',
				'source_value' => $row['source_value'] ?? 'pa_color',
				'show_when'    => $row['show_when'] ?? 'always',
			),
			$GLOBALS['xf_forms'][ $form_id ] ?? array()
		);
		$term  = static fn( string $slug, string $language ): int => 'phones' === $slug && 'en' === $language ? 21 : ( 'smartphones' === $slug && 'de' === $language ? 88 : 0 );
		$scope = static function ( ?string $content, string $language, string $slug ) use ( $rows, $term ): array {
			list( , $form_ids ) = xf_page_facets_for( $content );

			return XFacets_Facet_Scope::resolve( array( 'language' => $language, 'search_mode' => false, 'form_ids' => $form_ids, 'selected' => array( 'cat' => array( $slug ) ) ), $rows, $term );
		};
		$page = $scope( '[xfacets_filter_form form-id="85"][xfacets_filter_form][xfacets_search_results]', 'en', 'phones' );
		xfacets_same( array( 'scope' => array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21 ) ), $page, 'The page scope is not the Filters scope.' );
		xfacets_same( $page, $scope( null, 'en', 'phones' ), 'A REST refinement resolved another scope.' );
		xfacets_same( array( 'scope' => array( 'lang' => 'de', 'form_id' => 84, 'category_id' => 88 ) ), $scope( null, 'de', 'smartphones' ), 'The DE scope is wrong.' );
		xfacets_same( array( 'unscoped' => 'unknown_category' ), $scope( null, 'de', 'phones' ), 'An EN slug scoped a DE request.' );
		// The pure contract keeps its reasons for any other form count.
		xfacets_same( array( 'unscoped' => 'ambiguous_form' ), XFacets_Facet_Scope::resolve( array( 'language' => 'en', 'form_ids' => array(), 'selected' => array() ), $rows, $term ), 'No form was scoped.' );

		$gates   = array( 'managed_main' => true, 'enabled' => true, 'manager' => false, 'synthetic' => false );
		$context = XFacets_Facet_Usage_Context::resolve( $gates, static fn() => $page, 84, static fn( int $form_id ): string => 'rev' . $form_id );
		xfacets_same( array( 'context' => array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21, 'revision' => 'rev84' ) ), $context, 'The Filters context changed shape.' );
		$foreign = array( 'scope' => array( 'lang' => 'en', 'form_id' => 85, 'category_id' => 21 ) );
		xfacets_same( array( 'ineligible' => 'refinement_form_unresolved' ), XFacets_Facet_Usage_Context::resolve( $gates, static fn() => $foreign, 84, static fn( int $form_id ): string => 'rev' ), 'Another form became collectable.' );
	},
);

xfacets_run( $tests, 'single filter configuration' );

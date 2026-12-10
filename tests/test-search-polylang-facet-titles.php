<?php
/**
 * Polylang facet-title integration contract.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['xfacets_polylang_actions']       = array();
$GLOBALS['xfacets_polylang_filters']       = array();
$GLOBALS['xfacets_polylang_registered']    = array();
$GLOBALS['xfacets_polylang_admin_request'] = false;
$GLOBALS['xfacets_polylang_posts']         = array();
$GLOBALS['xfacets_polylang_search_config'] = array(
	'search_bar' => array( 'placeholder' => 'Search the store…' ),
);

class XFacets_Search_Config_Repository {
	public function get() {
		return $GLOBALS['xfacets_polylang_search_config'];
	}
}

function add_action( $hook, $callback ) {
	$GLOBALS['xfacets_polylang_actions'][ $hook ] = $callback;
}

function add_filter( $hook, $callback ) {
	$GLOBALS['xfacets_polylang_filters'][ $hook ] = $callback;
}

function get_posts( $args ) {
	$GLOBALS['xfacets_polylang_query'] = $args;
	return $GLOBALS['xfacets_polylang_posts'];
}

function pll_register_string( $name, $string, $group ) {
	$GLOBALS['xfacets_polylang_registered'][] = compact( 'name', 'string', 'group' );
}

function pll__( $string ) {
	return 'translated:' . $string;
}

function is_admin() {
	return $GLOBALS['xfacets_polylang_admin_request'];
}

require_once dirname( __DIR__ ) . '/includes/extensions/class-xfacets-polylang.php';
require_once __DIR__ . '/lib/assertions.php';

$tests = array(
	'registers hooks only through the integration entry point' => static function (): void {
		XFacets_Polylang::init();

		xfacets_true( isset( $GLOBALS['xfacets_polylang_actions']['admin_init'] ), 'Facet titles register on the admin side' );
		xfacets_true( isset( $GLOBALS['xfacets_polylang_filters']['woocommerce_xfacets_facet_get_title'] ), 'The WC_Data title getter is translated on public requests' );
		xfacets_true( isset( $GLOBALS['xfacets_polylang_filters']['xfacets_search_bar_runtime_config'] ), 'The configured Search Bar placeholder is translated on public requests' );
	},
	'registers saved non-empty storefront strings with stable identities' => static function (): void {
		$GLOBALS['xfacets_polylang_posts'] = array(
			(object) array( 'ID' => 17, 'post_title' => 'Storage' ),
			(object) array( 'ID' => 18, 'post_title' => '  Price Range  ' ),
			(object) array( 'ID' => 19, 'post_title' => '' ),
		);
		$GLOBALS['xfacets_polylang_registered'] = array();

		XFacets_Polylang::register_strings();

		xfacets_same(
			array(
				array( 'name' => 'facet-title-17', 'string' => 'Storage', 'group' => 'XFacets' ),
				array( 'name' => 'facet-title-18', 'string' => 'Price Range', 'group' => 'XFacets' ),
				array( 'name' => 'search-bar-placeholder', 'string' => 'Search the store…', 'group' => 'XFacets' ),
			),
			$GLOBALS['xfacets_polylang_registered'],
			'Only usable saved titles are registered'
		);
		xfacets_same( true, $GLOBALS['xfacets_polylang_query']['suppress_filters'], 'Registration reads every facet independently of the ambient language' );
	},
	'translates public output but preserves the editor source value' => static function (): void {
		$GLOBALS['xfacets_polylang_admin_request'] = false;
		xfacets_same( 'translated:Storage', XFacets_Polylang::translate_facet_title( 'Storage' ), 'Public title is translated' );

		$GLOBALS['xfacets_polylang_admin_request'] = true;
		xfacets_same( 'Storage', XFacets_Polylang::translate_facet_title( 'Storage' ), 'Admin title remains the stored source' );
	},
	'translates the Search Bar placeholder only on public requests' => static function (): void {
		$GLOBALS['xfacets_polylang_admin_request'] = false;
		xfacets_same(
			array( 'placeholder' => 'translated:Search the store…' ),
			XFacets_Polylang::translate_search_bar_config( array( 'placeholder' => 'Search the store…' ) ),
			'Public placeholder is translated'
		);

		$GLOBALS['xfacets_polylang_admin_request'] = true;
		xfacets_same(
			array( 'placeholder' => 'Search the store…' ),
			XFacets_Polylang::translate_search_bar_config( array( 'placeholder' => 'Search the store…' ) ),
			'Admin placeholder remains the stored source'
		);
	},
);

xfacets_run( $tests, 'Polylang facet titles' );

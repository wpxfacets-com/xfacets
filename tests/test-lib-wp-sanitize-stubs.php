<?php
/**
 * Self-tests for tests/lib/wp-sanitize-stubs.php.
 *
 * Ensures the shared offline WordPress sanitization and escaping stubs actually
 * reject tags, control characters, unsafe URL schemes, and unescaped quotes.
 *
 * @package XFacets\Tests
 */

require_once __DIR__ . '/lib/assertions.php';
require_once __DIR__ . '/lib/wp-sanitize-stubs.php';

$tests = array(
	'sanitize_text_field strips tags, script blocks, control chars and collapses whitespace' => static function (): void {
		xfacets_same( 'hello world', sanitize_text_field( "  <b>hello</b>\r\n\t<script>alert(1)</script>  world\x00  " ), 'tags, scripts, control bytes, whitespace' );
		xfacets_same( '', sanitize_text_field( array( 'nested' ) ), 'arrays collapse to empty string' );
	},

	'sanitize_key strips uppercase and disallowed characters' => static function (): void {
		xfacets_same( 'facet_slug-1', sanitize_key( 'Facet_Slug-1!@#' ), 'keeps lowercase alnum, underscore, hyphen' );
		xfacets_same( '', sanitize_key( array( 'bad' ) ), 'non-scalar collapses to empty string' );
	},

	'sanitize_html_class removes invalid characters and uses fallback' => static function (): void {
		xfacets_same( 'xkit-chip_1onclickx', sanitize_html_class( 'xkit-chip_1" onclick=x' ), 'strips quotes, spaces, and equals like WP core' );
		xfacets_same( 'fallback-cls', sanitize_html_class( '!!!', 'fallback-cls' ), 'uses fallback when empty' );
	},

	'esc_html and esc_attr encode angle brackets and quotes' => static function (): void {
		xfacets_same( '&lt;img src=&quot;x&quot; onerror=&#039;1&#039;&gt;', esc_html( '<img src="x" onerror=\'1\'>' ), 'esc_html escapes HTML and quotes' );
		xfacets_same( '&quot; onclick=&quot;alert(1)', esc_attr( '" onclick="alert(1)' ), 'esc_attr escapes attribute quotes' );
		xfacets_same( 'A &amp; B', esc_html__( 'A & B', 'xfacets' ), 'esc_html__ escapes translated output' );
	},

	'esc_url_raw and esc_url reject javascript/data schemes and keep safe URLs' => static function (): void {
		xfacets_same( '', esc_url_raw( 'javascript:alert(1)' ), 'rejects javascript scheme' );
		xfacets_same( '', esc_url_raw( '  JaVaScRiPt:alert(1)' ), 'rejects mixed-case javascript scheme' );
		xfacets_same( '', esc_url_raw( 'data:text/html,<script>alert(1)</script>' ), 'rejects data scheme' );
		xfacets_same( 'https://demo.wpxfacets.com/shop/?f_cat=shoes', esc_url_raw( 'https://demo.wpxfacets.com/shop/?f_cat=shoes' ), 'allows https' );
		xfacets_same( 'https://demo.wpxfacets.com/?a=1&amp;b=2', esc_url( 'https://demo.wpxfacets.com/?a=1&b=2' ), 'esc_url encodes ampersands' );
	},
);

xfacets_run( $tests, 'wp-sanitize-stubs' );

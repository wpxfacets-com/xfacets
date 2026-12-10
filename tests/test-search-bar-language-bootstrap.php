<?php
/**
 * The Search Bar bootstrap must carry the provider key that establishes REST language (XFT-236).
 *
 * The bar used to send the site locale (`de_DE`) as `lang`. Polylang establishes REST language from
 * `sanitize_key( $lang )` matched against its languages and falls back to the default language when
 * nothing matches, so a German page received English suggestions and no German-only products while
 * Enter and the listing stayed German. The facets bootstrap already sends the original provider slug;
 * the bar now sends the same value, and the endpoint keeps deriving the canonical language itself.
 *
 * Run with: php tests/test-search-bar-language-bootstrap.php
 */

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'XFacets_VERSION', 'test' );

$GLOBALS['xfacets_test_filters']           = array();
$GLOBALS['xfacets_test_polylang']          = array();
$GLOBALS['xfacets_test_current_language']  = '';
$GLOBALS['xfacets_test_determine_locale']  = 'en_US';

class WP_Error {
	private $code;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}

function apply_filters( $name, $value, ...$args ) {
	return isset( $GLOBALS['xfacets_test_filters'][ $name ] )
		? call_user_func( $GLOBALS['xfacets_test_filters'][ $name ], $value, ...$args )
		: $value;
}

function add_shortcode() {}
function __( $value ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_locale() { return $GLOBALS['xfacets_test_determine_locale']; }
function determine_locale() { return $GLOBALS['xfacets_test_determine_locale']; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url( $value ) { return (string) $value; }
function esc_url_raw( $value ) { return (string) $value; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_parse_url( $url ) { return parse_url( $url ); }
function wp_unique_id( $prefix ) { return $prefix . '1'; }
function rest_url( $path ) { return 'https://example.test/wp-json/' . $path; }
function wp_enqueue_script() {}
function wp_enqueue_style() {}
function sanitize_html_class( $value ) { return $value; }
function current_user_can() { return false; }
function get_woocommerce_currency() { return 'EUR'; }
function wc_get_price_decimals() { return 2; }
function xfacets() { return new class() { public function plugin_url() { return 'https://example.test/xfacets'; } }; }
function xfacets_search_bar_is_available() { return true; }
function xfacets_get_search_bar_results_page_status() { return array( 'url' => 'https://example.test/de/store/' ); }
function xfacets_get_search_bar_runtime_config() {
	return array( 'placeholder' => 'Suchen', 'minimum_characters' => 3, 'show_recent' => true );
}

/** Polylang's public API, backed by one configurable language list. */
function pll_languages_list( $args ) {
	return array_column( $GLOBALS['xfacets_test_polylang'], 'slug' === $args['fields'] ? 'slug' : 'locale' );
}
function pll_get_post_language() { return ''; }
function pll_current_language() { return $GLOBALS['xfacets_test_current_language']; }

/**
 * The REST half of the round trip: how Polylang 3.8 `PLL_REST_Request::set_language()` turns `lang`
 * into the current language. An unmatched value falls back to the default language rather than
 * failing; an empty value establishes no language.
 */
function xfacets_test_polylang_rest_language( $lang, $default ) {
	if ( '' === $lang ) {
		return false;
	}
	foreach ( $GLOBALS['xfacets_test_polylang'] as $language ) {
		if ( in_array( sanitize_key( $lang ), array( $language['slug'], $language['locale'] ), true ) ) {
			return $language['slug'];
		}
	}

	return $default;
}

require_once dirname( __DIR__ ) . '/includes/search/xfacets-catalog-language.php';
require_once dirname( __DIR__ ) . '/includes/search/xfacets-search-bar-language.php';
require_once dirname( __DIR__ ) . '/includes/xfacets-shortcode-functions.php';
require_once __DIR__ . '/lib/assertions.php';

/** Render the bar on a page in `$current` and return its decoded `data-state`. */
function xfacets_test_bar_state( $current, $locale ) {
	$GLOBALS['xfacets_test_current_language'] = $current;
	$GLOBALS['xfacets_test_determine_locale'] = $locale;
	preg_match( '/data-state="([^"]*)"/', xfacets_render_search_bar(), $match );

	return json_decode( html_entity_decode( $match[1] ?? '', ENT_QUOTES ), true );
}

/** Follow the bootstrap value through REST language establishment to the endpoint's language. */
function xfacets_test_endpoint_language( $lang, $default ) {
	$GLOBALS['xfacets_test_current_language'] = xfacets_test_polylang_rest_language( $lang, $default );

	return xfacets_get_current_catalog_language();
}

function xfacets_test_use_languages( array $languages ) {
	$GLOBALS['xfacets_test_polylang'] = $languages;
	$GLOBALS['xfacets_test_filters']  = array();
}

$en_de = array(
	array( 'slug' => 'en', 'locale' => 'en_US' ),
	array( 'slug' => 'de', 'locale' => 'de_DE' ),
);

$tests = array();

$tests['german_page_sends_the_provider_slug_and_reaches_the_german_partition'] = static function () use ( $en_de ) {
	xfacets_test_use_languages( $en_de );
	$state = xfacets_test_bar_state( 'de', 'de_DE' );

	xfacets_same( 'de', $state['lang'], 'The German bar must send the Polylang slug, not the locale.' );
	xfacets_same( 'de-DE', $state['locale'], 'Price formatting keeps the page locale.' );
	xfacets_same( 'de', xfacets_test_endpoint_language( $state['lang'], 'en' ), 'German suggestions must come from the German catalogue language.' );
	xfacets_same( 'en', xfacets_test_endpoint_language( 'de_DE', 'en' ), 'The former locale value is what fell back to English.' );
};

$tests['english_page_stays_english'] = static function () use ( $en_de ) {
	xfacets_test_use_languages( $en_de );
	$state = xfacets_test_bar_state( 'en', 'en_US' );

	xfacets_same( 'en', $state['lang'], 'The English bar must send the English slug.' );
	xfacets_same( 'en', xfacets_test_endpoint_language( $state['lang'], 'en' ), 'English suggestions must stay English.' );
};

$tests['underscore_slug_is_sent_whole_and_canonicalized_only_server_side'] = static function () {
	xfacets_test_use_languages(
		array(
			array( 'slug' => 'en', 'locale' => 'en_US' ),
			array( 'slug' => 'pt_br', 'locale' => 'pt_BR' ),
		)
	);
	$state = xfacets_test_bar_state( 'pt_br', 'pt_BR' );

	xfacets_same( 'pt_br', $state['lang'], 'An underscore slug must not be split, re-cased or canonicalized in the browser.' );
	xfacets_same( 'pt-br', xfacets_test_endpoint_language( $state['lang'], 'en' ), 'The endpoint canonicalizes the established slug.' );
};

$tests['provider_slug_is_not_derived_from_the_locale'] = static function () {
	xfacets_test_use_languages(
		array(
			array( 'slug' => 'en', 'locale' => 'en_US' ),
			array( 'slug' => 'deutsch', 'locale' => 'de_DE' ),
		)
	);
	$state = xfacets_test_bar_state( 'deutsch', 'de_DE' );

	xfacets_same( 'deutsch', $state['lang'], 'A custom slug must be sent as Polylang knows it.' );
	xfacets_same( 'deutsch', xfacets_test_endpoint_language( $state['lang'], 'en' ), 'The custom slug must reach its own catalogue language.' );
};

$tests['unresolvable_page_language_sends_nothing_and_the_endpoint_fails_closed'] = static function () use ( $en_de ) {
	xfacets_test_use_languages( $en_de );

	foreach ( array( 'missing' => false, 'inactive' => 'ro', 'malformed' => '../de' ) as $label => $current ) {
		$state = xfacets_test_bar_state( $current, 'de_DE' );
		xfacets_same( '', $state['lang'], "{$label}: an unresolved language must not fall back to a locale or the default slug." );
		xfacets_true( is_wp_error( xfacets_test_endpoint_language( $state['lang'], 'en' ) ), "{$label}: the endpoint must resolve no catalogue language." );
	}
};

$tests['adapters_without_a_rest_parameter_send_none'] = static function () use ( $en_de ) {
	xfacets_test_use_languages( $en_de );
	$GLOBALS['xfacets_test_filters']['xfacets_catalog_language_adapter'] = static fn() => 'site';

	xfacets_same( '', xfacets_test_bar_state( '', 'de_DE' )['lang'], 'The site adapter establishes its language without a browser parameter.' );

	$GLOBALS['xfacets_test_filters'] = array();
};

xfacets_run( $tests, 'search bar language bootstrap tests' );

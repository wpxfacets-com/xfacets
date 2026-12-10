<?php
/**
 * Pins catalogue-language discovery, attribution and analyzer selection.
 *
 * Run with: php tests/test-analyzer-language-manifest.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	define( 'ICL_SITEPRESS_VERSION', 'test' );

	$GLOBALS['xfacets_test_locale']             = 'en_US';
	$GLOBALS['xfacets_test_filters']            = array();
	$GLOBALS['xfacets_test_polylang_languages'] = array(
		'slug'   => array( 'de', 'en' ),
		'locale' => array( 'de_DE', 'en_US' ),
	);
	$GLOBALS['xfacets_test_product_languages']  = array();
	$GLOBALS['xfacets_test_current_language']   = 'en';
	$GLOBALS['xfacets_test_default_language']   = 'en';
	$GLOBALS['xfacets_test_actions']            = array();

	function get_locale() { return $GLOBALS['xfacets_test_locale']; }
	function __( $text, $domain = null ) { return $text; }

	function apply_filters( $hook, $value, ...$args ) {
		if ( ! isset( $GLOBALS['xfacets_test_filters'][ $hook ] ) ) {
			return $value;
		}

		return call_user_func_array( $GLOBALS['xfacets_test_filters'][ $hook ], array_merge( array( $value ), $args ) );
	}

	function pll_languages_list( $args = array() ) {
		$field = $args['fields'] ?? 'slug';

		return $GLOBALS['xfacets_test_polylang_languages'][ $field ] ?? array();
	}

	function pll_get_post_language( $post_id, $field = 'slug' ) {
		return $GLOBALS['xfacets_test_product_languages'][ $post_id ] ?? '';
	}
	function pll_get_post( $post_id, $language = '' ) { return $GLOBALS['xfacets_test_page_translations'][ $language ][ $post_id ] ?? 0; }
	function pll_current_language( $field = 'slug' ) { return $GLOBALS['xfacets_test_current_language']; }
	function pll_default_language( $field = 'slug' ) { return $GLOBALS['xfacets_test_default_language']; }
	function do_action( $hook, ...$args ) { $GLOBALS['xfacets_test_actions'][] = array( $hook, $args ); }

	class WP_Error {
		private $code;
		private $message;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}

	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

	class WP_Query {
		public static $next_posts = array();
		public static $last_args  = array();
		public $posts;

		public function __construct( $args ) {
			self::$last_args = $args;
			$this->posts      = self::$next_posts;
		}
	}

	require_once dirname( __DIR__ ) . '/includes/search/xfacets-search-bar-language.php';
	require_once dirname( __DIR__ ) . '/includes/search/xfacets-analyzer-language.php';
	require_once dirname( __DIR__ ) . '/includes/search/xfacets-catalog-language.php';

	$failures = 0;

	$check = static function ( $condition, $message ) use ( &$failures ) {
		if ( $condition ) {
			echo "PASS {$message}\n";
			return;
		}

		++$failures;
		echo "FAIL {$message}\n";
	};

	$error_code = static function ( $value ) {
		return is_wp_error( $value ) ? $value->get_error_code() : '';
	};

	$reset_filters = static function () {
		$GLOBALS['xfacets_test_filters'] = array();
	};

	/* ----------------------------------------------------- 1. canonical bounded identifiers */

	$check( 'pt-br' === xfacets_normalize_catalog_language( 'PT_br' ), 'language keys normalize to lowercase hyphen form' );
	$check( '' === xfacets_normalize_catalog_language( '../de' ), 'unsafe language keys are rejected, not sanitized' );
	$check( 'de_DE_formal' === xfacets_normalize_catalog_locale( 'de-DE-formal' ), 'WordPress locale suffixes remain available to analyzer selection' );
	$check( '' === xfacets_normalize_catalog_locale( str_repeat( 'a', 21 ) ), 'overlong locales are rejected, not truncated' );

	/* -------------------------------------------------------- 2. Polylang canonical manifest */

	$GLOBALS['xfacets_test_product_languages'] = array( 10 => 'en', 20 => 'de', 21 => 'de' );
	$GLOBALS['xfacets_test_filters']['xfacets_catalog_language_adapter'] = static function () { return 'polylang'; };

	$manifest = xfacets_get_catalog_language_manifest( array( 10, 20, 21 ) );
	$check( ! is_wp_error( $manifest ) && 2 === count( $manifest ), 'Polylang returns one bounded canonical entry per active language' );
	$check(
		array( 'de', 'en' ) === array_column( $manifest, 'language' )
			&& array( 2, 1 ) === array_column( $manifest, 'eligible_products' ),
		'Polylang eligible-product counts are explicit and deterministic'
	);
	$check(
		array( 'de', 'en' ) === array_column( $manifest, 'analyzer_profile' )
			&& array( 'locale', 'locale' ) === array_column( $manifest, 'analyzer_resolution' ),
		'Polylang locales select the shipped per-language analyzers'
	);
	$check(
		array( 'language', 'locale', 'eligible_products', 'analyzer_profile', 'analyzer_resolution' ) === array_keys( $manifest[0] ),
		'provider metadata cannot leak into the semantic manifest'
	);
	$check( 'en' === xfacets_get_default_catalog_language(), 'Polylang default language resolves independently of the current request' );
	$check( xfacets_is_active_catalog_language( 'de' ), 'an active Polylang language is accepted for scoped configuration' );
	$check( ! xfacets_is_active_catalog_language( 'ro' ), 'an inactive Polylang language is rejected for scoped configuration' );
	$GLOBALS['xfacets_test_default_language'] = 'ro';
	$check(
		'xfacets_invalid_default_catalog_language' === $error_code( xfacets_get_default_catalog_language() ),
		'an inactive Polylang default language fails closed'
	);
	$GLOBALS['xfacets_test_default_language'] = 'en';

	/* ------------------------------------------------------------ 3. WPML public adapters */

	$GLOBALS['xfacets_test_filters']['xfacets_catalog_language_adapter'] = static function () { return 'wpml'; };
	$GLOBALS['xfacets_test_filters']['wpml_active_languages'] = static function () {
		return array(
			'en' => array( 'language_code' => 'en', 'default_locale' => 'en_US', 'url' => 'https://example.test/en' ),
			'nl' => array( 'language_code' => 'nl', 'default_locale' => 'nl_NL', 'url' => 'https://example.test/nl' ),
		);
	};
	$GLOBALS['xfacets_test_filters']['wpml_post_language_details'] = static function ( $value, $post_id ) {
		return array( 'language_code' => 30 === $post_id ? 'en' : 'nl', 'locale' => 30 === $post_id ? 'en_US' : 'nl_NL' );
	};

	$manifest = xfacets_get_catalog_language_manifest( array( 30, 31 ) );
	$check( ! is_wp_error( $manifest ) && array( 'en', 'nl' ) === array_column( $manifest, 'language' ), 'WPML active languages and post attribution use their public filters' );
	$GLOBALS['xfacets_test_filters']['wpml_default_language'] = static function () { return 'nl'; };
	$check( 'nl' === xfacets_get_default_catalog_language(), 'WPML default language uses its public filter and remains active-manifest bounded' );
	$GLOBALS['xfacets_test_filters']['wpml_current_language'] = static function () { return 'nl'; };
	$check( 'nl_NL' === xfacets_get_current_catalog_locale(), 'the current WPML language resolves through the same locale boundary' );
	$check( '' === xfacets_get_current_catalog_rest_language(), 'WPML does not emit a Polylang REST language parameter' );
	$check(
		'neutral' === $manifest[1]['analyzer_profile']
			&& 'unsupported_language_neutral' === $manifest[1]['analyzer_resolution'],
		'an unsupported but valid language receives a separate neutral profile'
	);

	/* ------------------------------------------- 4. every eligible product exactly once */

	$definitions = array(
		array( 'language' => 'en', 'locale' => 'en_US' ),
		array( 'language' => 'de', 'locale' => 'de_DE' ),
	);

	$result = xfacets_build_catalog_language_manifest( $definitions, array( 40 ), static function () { return ''; } );
	$check( 'xfacets_missing_product_language' === $error_code( $result ), 'missing product attribution fails preflight' );

	$result = xfacets_build_catalog_language_manifest( $definitions, array( 41 ), static function () { return array( 'en', 'de' ); } );
	$check( 'xfacets_ambiguous_product_language' === $error_code( $result ), 'ambiguous product attribution fails preflight' );

	$result = xfacets_build_catalog_language_manifest( $definitions, array( 42 ), static function () { return 'ro'; } );
	$check( 'xfacets_product_language_outside_manifest' === $error_code( $result ), 'out-of-manifest product attribution fails preflight' );

	$result = xfacets_build_catalog_language_manifest( $definitions, array( 43, 43 ), static function () { return 'en'; } );
	$check( 'xfacets_invalid_eligible_product' === $error_code( $result ), 'a duplicated eligible product cannot inflate a language count' );

	$result = xfacets_build_catalog_language_manifest( $definitions, array( 44 ), static function () { return 'de'; } );
	$check(
		! is_wp_error( $result ) && array( 1, 0 ) === array_column( $result, 'eligible_products' ),
		'an untranslated product is valid once in its assigned language and empty active languages remain visible'
	);

	/* ----------------------------------------- 5. explicit analyzer profiles fail loudly */

	$result = xfacets_build_catalog_language_manifest(
		array( array( 'language' => 'nl', 'locale' => 'nl_NL', 'analyzer_profile' => 'klingon' ) ),
		array(),
		static function () { return 'nl'; }
	);
	$check( 'xfacets_unknown_analyzer_profile' === $error_code( $result ), 'an explicitly invalid analyzer profile fails loud' );

	$result = xfacets_build_catalog_language_manifest(
		array( array( 'language' => 'nl', 'locale' => 'nl_NL', 'analyzer_profile' => 'neutral' ) ),
		array(),
		static function () { return 'nl'; }
	);
	$check( ! is_wp_error( $result ) && 'explicit' === $result[0]['analyzer_resolution'], 'an explicitly valid profile records its resolution' );

	$too_many = array();
	for ( $i = 0; $i <= XFACETS_MAX_CATALOG_LANGUAGES; ++$i ) {
		$too_many[] = array( 'language' => 'x-' . $i, 'locale' => 'en_US' );
	}
	$result = xfacets_build_catalog_language_manifest( $too_many, array(), static function () { return 'x-0'; } );
	$check( 'xfacets_invalid_catalog_language_manifest_size' === $error_code( $result ), 'custom providers cannot create an unbounded manifest' );

	/* ------------------------------------------- 6. complete-catalogue query is ambient-free */

	$reset_filters();
	WP_Query::$next_posts = array( 50, 51 );
	$ids = xfacets_get_catalog_language_eligible_product_ids();
	$check( array( 50, 51 ) === $ids, 'eligible-product discovery returns the complete root-product population' );
	$check(
		'' === WP_Query::$last_args['lang'] && true === WP_Query::$last_args['suppress_filters'],
		'ambient Polylang/WPML request language cannot constrain manifest preflight'
	);
	$check(
		array( 'product' ) === WP_Query::$last_args['post_type']
			&& 'publish' === WP_Query::$last_args['post_status']
			&& 'ids' === WP_Query::$last_args['fields'],
		'manifest counts use the current full-sync eligibility boundary'
	);

	/* ------------------------------- 7. current language and explicit query isolation */

	$GLOBALS['xfacets_test_filters']['xfacets_catalog_language_adapter'] = static function () { return 'polylang'; };
	$GLOBALS['xfacets_test_current_language'] = 'de';
	$check( 'de' === xfacets_get_current_catalog_language(), 'Polylang current language resolves to one active canonical key' );
	$check( 'de_DE' === xfacets_get_current_catalog_locale(), 'the current Polylang language resolves to its WordPress locale' );
	$check( 'de' === xfacets_get_current_catalog_rest_language(), 'Polylang exposes its validated provider slug for REST requests' );
	$GLOBALS['xfacets_test_polylang_languages'] = array( 'slug' => array( 'pt_br' ), 'locale' => array( 'pt_BR' ) );
	$GLOBALS['xfacets_test_current_language']   = 'pt_br';
	$check( 'pt-br' === xfacets_get_current_catalog_language(), 'the current provider slug is canonicalized for catalogue identity' );
	$check( 'pt_br' === xfacets_get_current_catalog_rest_language(), 'the REST parameter preserves the validated provider slug' );
	$GLOBALS['xfacets_test_polylang_languages']['locale'] = array( '../pt' );
	$check(
		'xfacets_invalid_current_catalog_locale' === $error_code( xfacets_get_current_catalog_locale() ),
		'an invalid locale fails closed independently of the valid catalogue language'
	);
	$GLOBALS['xfacets_test_current_language'] = '../de';
	$check(
		'xfacets_invalid_current_catalog_language' === $error_code( xfacets_get_current_catalog_language() ),
		'an invalid current provider language fails closed'
	);

	WP_Query::$next_posts = array( 60, 61 );
	$ids = xfacets_get_catalog_language_product_ids( 'de', 'polylang' );
	$check( array( 60, 61 ) === $ids, 'the explicit Polylang corpus returns product IDs' );
	$check(
		'de' === WP_Query::$last_args['lang'] && false === WP_Query::$last_args['suppress_filters'],
		'the Polylang full-sync corpus is explicitly constrained'
	);

	$GLOBALS['xfacets_test_actions'] = array();
	WP_Query::$next_posts = array( 70 );
	$ids = xfacets_get_catalog_language_product_ids( 'nl', 'wpml' );
	$check( array( 70 ) === $ids, 'the explicit WPML corpus returns product IDs' );
	$check(
		array(
			array( 'wpml_switch_language', array( 'nl' ) ),
			array( 'wpml_switch_language', array( null ) ),
		) === $GLOBALS['xfacets_test_actions'],
		'WPML language switching is bounded and restored after the query'
	);

	/* Results destinations use provider slugs and never silently cross languages. */
	$reset_filters();
	$GLOBALS['xfacets_test_filters']['xfacets_catalog_language_adapter'] = static function () { return 'polylang'; };
	$GLOBALS['xfacets_test_polylang_languages'] = array( 'slug' => array( 'en', 'de' ), 'locale' => array( 'en_US', 'de_DE' ) );
	$GLOBALS['xfacets_test_current_language'] = 'de';
	$GLOBALS['xfacets_test_page_translations'] = array( 'de' => array( 123 => 290 ) );
	$check( 290 === xfacets_get_current_catalog_page_id( 123 ), 'Polylang results destination follows the current language' );
	$check( 'xfacets_results_page_translation_unavailable' === $error_code( xfacets_get_current_catalog_page_id( 456 ) ), 'a missing results translation fails closed' );
	$GLOBALS['xfacets_test_current_language'] = '';
	$check( is_wp_error( xfacets_get_current_catalog_page_id( 123 ) ), 'unresolved request language cannot select a results translation' );
	$GLOBALS['xfacets_test_filters']['xfacets_catalog_language_adapter'] = static function () { return 'wpml'; };
	$GLOBALS['xfacets_test_filters']['wpml_active_languages'] = static function () { return array( 'de' => array( 'language_code' => 'de', 'default_locale' => 'de_DE' ) ); };
	$GLOBALS['xfacets_test_filters']['wpml_current_language'] = static function () { return 'de'; };
	$GLOBALS['xfacets_test_filters']['wpml_object_id'] = static function ( $id, $type, $fallback, $language ) {
		return 123 === $id && 'page' === $type && false === $fallback && 'de' === $language ? 290 : null;
	};
	$check( 290 === xfacets_get_current_catalog_page_id( 123 ), 'WPML results translation requests the validated language without an original-language fallback' );
	$check( is_wp_error( xfacets_get_current_catalog_page_id( 456 ) ), 'a missing WPML page translation fails closed' );
	$GLOBALS['xfacets_test_filters']['xfacets_catalog_language_adapter'] = static function () { return 'site'; };
	$check( 123 === xfacets_get_current_catalog_page_id( 123 ), 'single-language results destination is unchanged' );

	echo "\n";
	if ( $failures > 0 ) {
		echo "{$failures} check(s) failed\n";
		exit( 1 );
	}

	echo "All checks passed\n";
}

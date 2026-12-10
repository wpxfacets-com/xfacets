<?php
/**
 * The WordPress fallback's catalogue-language restriction stays small: no per-request corpus
 * query and no inlined ID list for the single-language site or for Polylang, and the explicit
 * list only where the provider's own query defines the corpus.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

class WP_Error {
	public function __construct( public string $code = '', public string $message = '' ) {}
	public function get_error_code() { return $this->code; }
}
class WP_Term {
	public int $term_taxonomy_id = 0;
}

$GLOBALS['xf_adapter']   = 'site';
$GLOBALS['xf_language']  = 'en';
$GLOBALS['xf_pll_slug']  = 'en';
$GLOBALS['xf_terms']     = array();
$GLOBALS['xf_filters']   = array();
$GLOBALS['xf_corpus']    = array( 'en' => array( 3, 1, 2, 2 ) );
$GLOBALS['xf_corpus_calls'] = 0;

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $text ) { return $text; }
function has_filter( $hook ) { return isset( $GLOBALS['xf_filters'][ $hook ] ); }
function apply_filters( $hook, $value, ...$args ) {
	return isset( $GLOBALS['xf_filters'][ $hook ] ) ? $GLOBALS['xf_filters'][ $hook ]( $value, ...$args ) : $value;
}
function absint( $value ) { return abs( (int) $value ); }
function xfacets_get_current_catalog_language_context() {
	if ( is_wp_error( $GLOBALS['xf_adapter'] ) ) {
		return $GLOBALS['xf_adapter'];
	}
	if ( is_wp_error( $GLOBALS['xf_language'] ) ) {
		return $GLOBALS['xf_language'];
	}
	if (
		'polylang' === $GLOBALS['xf_adapter']
		&& xfacets_normalize_catalog_language( $GLOBALS['xf_pll_slug'] ) !== $GLOBALS['xf_language']
	) {
		return new WP_Error( 'xfacets_invalid_current_catalog_language' );
	}

	return array(
		'adapter'           => $GLOBALS['xf_adapter'],
		'language'          => $GLOBALS['xf_language'],
		'provider_language' => $GLOBALS['xf_pll_slug'],
	);
}
function xfacets_normalize_catalog_language( $value ) { return is_string( $value ) ? strtolower( str_replace( '_', '-', $value ) ) : ''; }
function xfacets_get_catalog_language_product_ids( $language, $adapter ) {
	$GLOBALS['xf_corpus_calls']++;
	return $GLOBALS['xf_corpus'][ $language ] ?? array();
}
function get_term_by( $field, $value, $taxonomy ) {
	if ( 'slug' !== $field || 'language' !== $taxonomy || ! isset( $GLOBALS['xf_terms'][ $value ] ) ) {
		return false;
	}
	$term                   = new WP_Term();
	$term->term_taxonomy_id = $GLOBALS['xf_terms'][ $value ];

	return $term;
}

$GLOBALS['wpdb'] = new class() {
	public string $term_relationships = 'wp_term_relationships';
	public function prepare( $query, ...$args ) { return vsprintf( $query, $args ); }
};

require_once dirname( __DIR__ ) . '/includes/cacheserver/class-xfacets-wp-query.php';
require_once __DIR__ . '/lib/assertions.php';

function xf_clause( array $state ) {
	foreach ( $state as $key => $value ) {
		$GLOBALS[ $key ] = $value;
	}
	$GLOBALS['xf_corpus_calls'] = 0;
	$query  = ( new ReflectionClass( XFacets_WP_Query::class ) )->newInstanceWithoutConstructor();
	$method = new ReflectionMethod( $query, 'catalog_language_clause' );

	return $method->invoke( $query );
}

$base = array(
	'xf_adapter'  => 'site',
	'xf_language' => 'en',
	'xf_pll_slug' => 'en',
	'xf_terms'    => array( 'en' => 47, 'de' => 50, 'pt_br' => 61 ),
	'xf_filters'  => array(),
);

$tests = array();

$tests['site_language_needs_no_corpus_query_or_id_list'] = static function () use ( $base ): void {
	xfacets_same( "AND p.post_password = ''", xf_clause( $base ), 'The single-language clause changed.' );
	xfacets_same( 0, $GLOBALS['xf_corpus_calls'], 'The site adapter still loads the whole corpus.' );
};

$tests['polylang_filters_by_the_language_term'] = static function () use ( $base ): void {
	foreach ( array( 'en' => 47, 'de' => 50 ) as $slug => $tt ) {
		$clause = xf_clause( array( 'xf_adapter' => 'polylang', 'xf_language' => $slug, 'xf_pll_slug' => $slug ) + $base );
		xfacets_same(
			"AND p.post_password = '' AND EXISTS ( SELECT 1 FROM wp_term_relationships xfacets_language WHERE xfacets_language.object_id = p.ID AND xfacets_language.term_taxonomy_id = $tt )",
			$clause,
			"Wrong Polylang clause for $slug."
		);
		xfacets_not_contains( 'IN (', $clause, 'Polylang still inlines an ID list.' );
		xfacets_same( 0, $GLOBALS['xf_corpus_calls'], 'Polylang still loads the whole corpus.' );
	}
	$clause = xf_clause( array( 'xf_adapter' => 'polylang', 'xf_language' => 'pt-br', 'xf_pll_slug' => 'pt_br' ) + $base );
	xfacets_contains( 'term_taxonomy_id = 61', $clause, 'A provider slug with an underscore lost its language term.' );
};

$tests['polylang_without_a_language_term_fails_closed'] = static function () use ( $base ): void {
	$missing = xf_clause( array( 'xf_adapter' => 'polylang', 'xf_language' => 'fr', 'xf_pll_slug' => 'fr' ) + $base );
	xfacets_true( $missing instanceof WP_Error, 'An unknown language term must not drop the language restriction.' );
	$other = xf_clause( array( 'xf_adapter' => 'polylang', 'xf_language' => 'en', 'xf_pll_slug' => 'de' ) + $base );
	xfacets_true( $other instanceof WP_Error, 'A provider slug for another language was accepted.' );
};

$tests['wpml_and_custom_keep_the_provider_corpus'] = static function () use ( $base ): void {
	foreach ( array( 'wpml', 'custom' ) as $adapter ) {
		xfacets_same( 'AND p.ID IN (3,1,2)', xf_clause( array( 'xf_adapter' => $adapter ) + $base ), "The $adapter corpus list changed." );
		xfacets_same( 1, $GLOBALS['xf_corpus_calls'], "The $adapter corpus was not read from its provider." );
	}
	xfacets_same( 'AND 1 = 0', xf_clause( array( 'xf_adapter' => 'custom', 'xf_language' => 'de' ) + $base ), 'An empty corpus must match nothing.' );
};

$tests['a_narrowed_corpus_keeps_the_provider_list'] = static function () use ( $base ): void {
	$filters = array( 'xfacets_catalog_language_product_query_args' => static fn( $args ) => $args );
	foreach ( array( 'site', 'polylang' ) as $adapter ) {
		$clause = xf_clause( array( 'xf_adapter' => $adapter, 'xf_filters' => $filters ) + $base );
		xfacets_contains( 'AND p.ID IN (', $clause, "A narrowed $adapter corpus was ignored." );
	}
};

$tests['product_types_without_product_match_nothing'] = static function () use ( $base ): void {
	$bundles = array( 'xfacets_indexable_product_types' => static fn( $types ) => array_merge( $types, array( 'bundle' ) ) );
	xfacets_same( "AND p.post_password = ''", xf_clause( array( 'xf_filters' => $bundles ) + $base ), 'Adding a product type changed the clause.' );
	$none = array( 'xfacets_indexable_product_types' => static fn( $types ) => array( 'bundle' ) );
	xfacets_same( 'AND 1 = 0', xf_clause( array( 'xf_filters' => $none ) + $base ), 'A corpus without products must match nothing.' );
};

$tests['language_errors_propagate'] = static function () use ( $base ): void {
	xfacets_true( xf_clause( array( 'xf_adapter' => new WP_Error( 'ambiguous' ) ) + $base ) instanceof WP_Error, 'An adapter error was swallowed.' );
	xfacets_true( xf_clause( array( 'xf_language' => new WP_Error( 'no_language' ) ) + $base ) instanceof WP_Error, 'A language error was swallowed.' );
};

xfacets_run( $tests, 'WordPress fallback catalogue-language clause' );

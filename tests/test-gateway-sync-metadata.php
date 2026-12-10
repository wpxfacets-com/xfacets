<?php
/** Focused tests for bounded versioned configuration published during managed sync. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'XFacets_VERSION', '0.1.1' );

final class WP_Error {
	private string $code;
	public function __construct( $code = '' ) { $this->code = (string) $code; }
	public function get_error_code(): string { return $this->code; }
}

$GLOBALS['xfacets_metadata_options'] = array();
$GLOBALS['xfacets_metadata_default_language'] = 'en';

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_metadata_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['xfacets_metadata_options'][ $name ] = $value;
	return true;
}
function xfacets_is_active_catalog_language( $language ) { return in_array( $language, array( 'en', 'de' ), true ); }
function xfacets_get_default_catalog_language() { return $GLOBALS['xfacets_metadata_default_language']; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once dirname( __DIR__ ) . '/includes/enums/class-xfacets-enum-facet-type.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-sync-metadata.php';

final class XFacets_Test_Metadata_Synonyms {
	public function __construct( private int $revision, private string $language = 'en' ) {}
	public function get_state(): array { return array( 'revision' => $this->revision ); }
	public function language(): string { return $this->language; }
}

function xfacets_metadata_assert( $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function xfacets_metadata_definition( string $source_key = 'pa_material' ): array {
	return array(
		'source_type' => 'product_attribute',
		'source_key'  => $source_key,
		'facet_type'  => 'refinement_list',
		'label'       => 'Material',
	);
}

$tests = array();

$tests['metadata is bounded canonical and idempotent for an unchanged revision'] = static function (): void {
	$GLOBALS['xfacets_metadata_options'] = array();
	$now = '2026-09-07T12:00:00Z';
	$loader = static fn() => array(
		array( 'source_type' => 'woocommerce', 'source_key' => '_price', 'facet_type' => 'range', 'label' => 'Price' ),
		xfacets_metadata_definition(),
	);
	$builder = new XFacets_Gateway_Sync_Metadata( $loader, static function () use ( &$now ) { return $now; } );
$first = $builder->build( new XFacets_Test_Metadata_Synonyms( 7 ), 2 );

	xfacets_metadata_assert( ! is_wp_error( $first ), 'A valid metadata envelope was rejected.' );
	xfacets_metadata_assert( 1 === $first['metadata_schema_version'], 'The schema version was not published.' );
	xfacets_metadata_assert( '0.1.1' === $first['plugin_version'], 'The plugin version was not published.' );
	xfacets_metadata_assert( 2 === $first['synonym_rule_count'], 'The semantic synonym count was not published.' );
	xfacets_metadata_assert( 2 === count( $first['facet_definitions'] ), 'The facet definitions were lost.' );
	xfacets_metadata_assert( 'product_attribute' === $first['facet_definitions'][0]['source_type'], 'Facet definitions were not canonicalized.' );
	xfacets_metadata_assert(
		hash( 'sha256', json_encode( $first['facet_definitions'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) === $first['facet_revision'],
		'The facet revision does not prove the exact published definitions.'
	);

	$now = '2026-09-07T13:00:00Z';
$second = $builder->build( new XFacets_Test_Metadata_Synonyms( 7 ), 2 );
	xfacets_metadata_assert( $first === $second, 'An unchanged repeated sync changed the publication envelope.' );
};

$tests['facet and synonym changes receive independent publication timestamps'] = static function (): void {
	$GLOBALS['xfacets_metadata_options'] = array();
	$definitions = array( xfacets_metadata_definition() );
	$now = '2026-09-07T12:00:00Z';
	$builder = new XFacets_Gateway_Sync_Metadata(
		static function () use ( &$definitions ) { return $definitions; },
		static function () use ( &$now ) { return $now; }
	);
$first = $builder->build( new XFacets_Test_Metadata_Synonyms( 7 ), 1 );
	$definitions[0]['label'] = 'Fabric';
	$now = '2026-09-07T13:00:00Z';
$facet_change = $builder->build( new XFacets_Test_Metadata_Synonyms( 7 ), 1 );

	xfacets_metadata_assert( $first['facet_revision'] !== $facet_change['facet_revision'], 'A facet change retained the old revision.' );
	xfacets_metadata_assert( '2026-09-07T13:00:00Z' === $facet_change['facet_published_at'], 'A facet change retained the old timestamp.' );
	xfacets_metadata_assert( $first['synonym_published_at'] === $facet_change['synonym_published_at'], 'A facet-only change rewrote synonym publication time.' );

	$now = '2026-09-07T14:00:00Z';
$synonym_change = $builder->build( new XFacets_Test_Metadata_Synonyms( 8 ), 1 );
	xfacets_metadata_assert( '8' === $synonym_change['synonym_revision'], 'The current synonym revision was not published.' );
	xfacets_metadata_assert( '2026-09-07T14:00:00Z' === $synonym_change['synonym_published_at'], 'A synonym change retained the old timestamp.' );
	xfacets_metadata_assert( $facet_change['facet_published_at'] === $synonym_change['facet_published_at'], 'A synonym-only change rewrote facet publication time.' );
};

$tests['synonym publication timestamps are isolated by language'] = static function (): void {
	$GLOBALS['xfacets_metadata_options'] = array();
	$now = '2026-09-07T12:00:00Z';
	$builder = new XFacets_Gateway_Sync_Metadata(
		static fn() => array( xfacets_metadata_definition() ),
		static function () use ( &$now ) { return $now; }
	);
	$en = $builder->build( new XFacets_Test_Metadata_Synonyms( 4, 'en' ), 1 );
	$now = '2026-09-07T13:00:00Z';
	$de = $builder->build( new XFacets_Test_Metadata_Synonyms( 4, 'de' ), 1 );
	$now = '2026-09-07T14:00:00Z';
	$en_again = $builder->build( new XFacets_Test_Metadata_Synonyms( 4, 'en' ), 1 );

	xfacets_metadata_assert( '2026-09-07T12:00:00Z' === $en['synonym_published_at'], 'The initial English timestamp is wrong.' );
	xfacets_metadata_assert( '2026-09-07T13:00:00Z' === $de['synonym_published_at'], 'German inherited another language publication timestamp.' );
	xfacets_metadata_assert( $en['synonym_published_at'] === $en_again['synonym_published_at'], 'Publishing German rewrote the unchanged English timestamp.' );
};

$tests['retired flat publication state is refused without conversion or data loss'] = static function (): void {
	$definitions = array( xfacets_metadata_definition() );
	$revision = hash( 'sha256', json_encode( $definitions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$GLOBALS['xfacets_metadata_options'] = array(
		XFacets_Gateway_Sync_Metadata::STATE_OPTION => array(
			'facet_revision'       => $revision,
			'facet_published_at'   => '2026-09-07T10:00:00Z',
			'synonym_revision'     => '4',
			'synonym_published_at' => '2026-09-07T10:00:00Z',
		),
	);
	$builder = new XFacets_Gateway_Sync_Metadata(
		static fn() => $definitions,
		static fn() => '2026-09-07T12:00:00Z'
	);
	$before = serialize( $GLOBALS['xfacets_metadata_options'] );
	$de = $builder->build( new XFacets_Test_Metadata_Synonyms( 4, 'de' ), 1 );
	$en = $builder->build( new XFacets_Test_Metadata_Synonyms( 4, 'en' ), 1 );

	xfacets_metadata_assert( is_wp_error( $de ) && is_wp_error( $en ), 'A retired flat publication state was converted instead of refused.' );
	xfacets_metadata_assert( 'xfacets_gateway_invalid_publication_state' === $de->get_error_code(), 'The retired state did not return a typed refusal.' );
	xfacets_metadata_assert( $before === serialize( $GLOBALS['xfacets_metadata_options'] ), 'Refusing the retired state changed its raw data.' );
};

$tests['malformed modern publication state is preserved and refused'] = static function (): void {
	$builder = new XFacets_Gateway_Sync_Metadata( static fn() => array(), static fn() => '2026-09-07T12:00:00Z' );
	foreach ( array( 'not an array', array( 'schema_version' => 2, 'languages' => null ), array( 'schema_version' => 1, 'languages' => array() ) ) as $stored ) {
		$GLOBALS['xfacets_metadata_options'] = array( XFacets_Gateway_Sync_Metadata::STATE_OPTION => $stored );
		$before = serialize( $GLOBALS['xfacets_metadata_options'] );
		$result = $builder->build( new XFacets_Test_Metadata_Synonyms( 1, 'en' ), 0 );
		xfacets_metadata_assert( is_wp_error( $result ), 'Malformed publication state was silently replaced.' );
		xfacets_metadata_assert( $before === serialize( $GLOBALS['xfacets_metadata_options'] ), 'Invalid-state refusal overwrote stored data.' );
	}
};

$tests['missing_noncanonical_or_inactive_language_never_guesses_a_publication_key'] = static function (): void {
	$builder = new XFacets_Gateway_Sync_Metadata( static fn() => array(), static fn() => '2026-09-07T12:00:00Z' );
	foreach ( array(
		new class { public function get_state() { return array( 'revision' => 1 ); } },
		new XFacets_Test_Metadata_Synonyms( 1, '' ),
		new XFacets_Test_Metadata_Synonyms( 1, 'EN' ),
		new XFacets_Test_Metadata_Synonyms( 1, 'fr' ),
	) as $store ) {
		$GLOBALS['xfacets_metadata_options'] = array();
		xfacets_metadata_assert( is_wp_error( $builder->build( $store, 0 ) ), 'Invalid language was published under an inferred key.' );
		xfacets_metadata_assert( array() === $GLOBALS['xfacets_metadata_options'], 'Invalid language created publication state.' );
	}
};

$tests['typed_synonym_state_refusal_reaches_sync_without_publication'] = static function (): void {
	$builder = new XFacets_Gateway_Sync_Metadata( static fn() => array(), static fn() => '2026-09-07T12:00:00Z' );
	$error = new WP_Error( 'xfacets_synonyms_invalid_state' );
	$store = new class( $error ) {
		public function __construct( private WP_Error $error ) {}
		public function language() { return 'en'; }
		public function get_state() { return $this->error; }
	};
	$GLOBALS['xfacets_metadata_options'] = array();
	xfacets_metadata_assert( $error === $builder->build( $store, 0 ), 'Sync hid the typed synonym refusal.' );
	xfacets_metadata_assert( array() === $GLOBALS['xfacets_metadata_options'], 'Refused state was published.' );
};

$tests['unknown unbounded and inconsistent metadata fails closed'] = static function (): void {
	$cases = array(
		array( array( 'source_type' => 'private_meta', 'source_key' => 'secret', 'facet_type' => 'refinement_list', 'label' => 'Secret' ), 'unknown source' ),
		array( xfacets_metadata_definition( str_repeat( 'a', 129 ) ), 'unbounded source key' ),
		array( array( 'source_type' => 'taxonomy', 'source_key' => 'product_cat', 'facet_type' => 'search', 'label' => 'Search' ), 'unsupported facet type' ),
		array( array( 'source_type' => 'taxonomy', 'source_key' => 'product_cat', 'facet_type' => 'refinement_list', 'label' => str_repeat( 'x', 101 ) ), 'unbounded label' ),
	);

	foreach ( $cases as $case ) {
		$builder = new XFacets_Gateway_Sync_Metadata( static fn() => array( $case[0] ), static fn() => '2026-09-07T12:00:00Z' );
		$result = $builder->build( new XFacets_Test_Metadata_Synonyms( 1 ), 1 );
		xfacets_metadata_assert( is_wp_error( $result ), 'Invalid metadata was accepted.' );
	}

	$too_many = array_fill( 0, 129, xfacets_metadata_definition() );
	$builder = new XFacets_Gateway_Sync_Metadata( static fn() => $too_many, static fn() => '2026-09-07T12:00:00Z' );
	xfacets_metadata_assert( is_wp_error( $builder->build( new XFacets_Test_Metadata_Synonyms( 1 ), 1 ) ), 'More than 128 facets were published.' );
	xfacets_metadata_assert( is_wp_error( $builder->build( new XFacets_Test_Metadata_Synonyms( 1 ), 10001 ) ), 'An unbounded synonym count was published.' );
};

$passed = 0;
foreach ( $tests as $name => $test ) {
	try {
		$test();
		++$passed;
		echo "PASS {$name}\n";
	} catch ( Throwable $error ) {
		fwrite( STDERR, "FAIL {$name}: {$error->getMessage()}\n" );
		exit( 1 );
	}
}

echo "{$passed} gateway sync metadata tests passed.\n";

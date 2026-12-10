<?php
/** Regression coverage for language-provider readiness during plugin bootstrap. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;

	public function __construct( $code = '', $message = '' ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

$GLOBALS['xfacets_bootstrap_default_language'] = new WP_Error(
	'xfacets_invalid_default_catalog_language',
	'The site does not resolve to one active default catalogue language.'
);
$GLOBALS['xfacets_bootstrap_active_languages'] = array();

function __( $text, $domain = null ) {
	return $text;
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function xfacets_get_default_catalog_language() {
	return $GLOBALS['xfacets_bootstrap_default_language'];
}

function xfacets_normalize_catalog_language( $value ): string {
	return is_string( $value ) && 1 === preg_match( '/^[a-z]{2,3}$/', $value ) ? $value : '';
}

function xfacets_is_active_catalog_language( $language ): bool {
	return in_array( $language, $GLOBALS['xfacets_bootstrap_active_languages'], true );
}

/** No stored sync context before language setup. */
function get_option( $name, $default = false ) {
	return $default;
}

/** A full sync builds its language manifest first; before setup the provider default is the error. */
function xfacets_get_catalog_language_manifest() {
	$default = $GLOBALS['xfacets_bootstrap_default_language'];

	return is_wp_error( $default ) ? $default : array();
}

// Empty on purpose: any gateway or control-plane call from a sync before language setup is fatal here.
final class XFacets_Gateway_Client {}

final class XFacets_Gateway_Sync_Metadata {}

final class XFacets_Test_Injected_Synonyms {}

require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-synonym-datastore.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-product-adapter.php';

$assertions = 0;

function xfacets_bootstrap_same( $expected, $actual, string $message ): void {
	global $assertions;
	++$assertions;
	if ( $expected !== $actual ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function xfacets_bootstrap_true( bool $condition, string $message ): void {
	xfacets_bootstrap_same( true, $condition, $message );
}

$adapter = new XFacets_Gateway_Product_Adapter( new XFacets_Gateway_Client() );
$property = new ReflectionProperty( XFacets_Gateway_Product_Adapter::class, 'synonyms' );
xfacets_bootstrap_same( null, $property->getValue( $adapter ), 'Bootstrap eagerly resolved the default synonym language.' );

// A full sync always takes the language-partition path: before language setup its manifest is the
// provider's own error, returned before any gateway or control-plane call.
$start = $adapter->start_sync();
xfacets_bootstrap_true( is_wp_error( $start ), 'A sync attempted before language setup did not return a WordPress error.' );
xfacets_bootstrap_same(
	'xfacets_invalid_default_catalog_language',
	$start->get_error_code(),
	'A sync attempted before language setup returned the wrong error code.'
);

// Synonym stores are resolved only for an explicitly named language, never for an implicit default.
xfacets_bootstrap_same( false, method_exists( $adapter, 'default_synonym_store' ), 'A default-language synonym store is still resolvable.' );
$language_store = new ReflectionMethod( XFacets_Gateway_Product_Adapter::class, 'synonym_store' );
$configuration  = new ReflectionMethod( XFacets_Gateway_Product_Adapter::class, 'search_configuration' );

// Before language setup an explicit language is a typed provider error, and nothing is cached.
$unavailable = $language_store->invoke( $adapter, 'en' );
xfacets_bootstrap_true( is_wp_error( $unavailable ), 'An explicit language before setup escaped as an exception.' );
xfacets_bootstrap_same( 'xfacets_gateway_synonym_language_unavailable', $unavailable->get_error_code(), 'An explicit language before setup returned the wrong error code.' );
$unconfigured = $configuration->invoke( $adapter, array( 'language' => 'en', 'locale' => 'en_US', 'analyzer_profile' => 'en' ) );
xfacets_bootstrap_same( 'xfacets_gateway_synonym_language_unavailable', $unconfigured->get_error_code(), 'A manifest language before setup did not return the provider error.' );
xfacets_bootstrap_same( null, $property->getValue( $adapter ), 'A failed lazy resolution cached an invalid store.' );

// Malformed existing manifest input is a typed error, not a PHP type error.
$malformed = $configuration->invoke( $adapter, null );
xfacets_bootstrap_same( 'xfacets_gateway_invalid_language_manifest', $malformed->get_error_code(), 'A malformed manifest entry did not return a typed error.' );

// Once the language is configured it resolves to its own store, still without being cached.
$GLOBALS['xfacets_bootstrap_default_language'] = 'en';
$GLOBALS['xfacets_bootstrap_active_languages'] = array( 'en' );
$english = $language_store->invoke( $adapter, 'en' );
xfacets_bootstrap_true( $english instanceof \XFacets\Datastores\XFacets_Synonym_Datastore, 'A configured explicit language did not create a datastore.' );
xfacets_bootstrap_same( 'en', $english->language(), 'The lazy datastore did not bind the explicit language.' );
xfacets_bootstrap_same( null, $property->getValue( $adapter ), 'An explicit-language store replaced the lazy provider seam.' );

$inactive       = $language_store->invoke( $adapter, 'de' );
xfacets_bootstrap_true( is_wp_error( $inactive ), 'An inactive explicit language escaped as an exception.' );
xfacets_bootstrap_same(
	'xfacets_gateway_synonym_language_unavailable',
	$inactive->get_error_code(),
	'An inactive explicit language returned the wrong error code.'
);

$GLOBALS['xfacets_bootstrap_active_languages'][] = 'de';
$german = $language_store->invoke( $adapter, 'de' );
xfacets_bootstrap_true( $german instanceof \XFacets\Datastores\XFacets_Synonym_Datastore, 'An active explicit language did not create a datastore.' );
xfacets_bootstrap_same( 'de', $german->language(), 'The explicit datastore bound the wrong language.' );

$injected = new XFacets_Test_Injected_Synonyms();
$test_adapter = new XFacets_Gateway_Product_Adapter( new XFacets_Gateway_Client(), $injected );
xfacets_bootstrap_same( $injected, $language_store->invoke( $test_adapter, 'de' ), 'An injected synonym test double was replaced.' );

echo "PASS: {$assertions} gateway language-bootstrap assertions\n";

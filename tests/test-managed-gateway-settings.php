<?php
/** Managed-gateway settings migration contracts. */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'XFacets_ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
	public function __construct( private string $code, private string $message ) {}
	public function get_error_code(): string { return $this->code; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = null ) { return $text; }
// The v6 agent-role step runs after the credential cleanup; its behaviour is covered by test-mcp-access.
function get_role( $name ) { return null; }
function add_role( $name, $label, $caps ) { return null; }

final class XFacets_Indexer_Controller {
	public const DEFAULT_BATCH_SIZE = 300;
}

$GLOBALS['xfacets_managed_options'] = array();
$GLOBALS['xfacets_managed_updates'] = array();
$GLOBALS['xfacets_managed_flushes'] = 0;
$GLOBALS['xfacets_managed_fail_write'] = false;
$GLOBALS['xfacets_managed_hooks'] = array();

function add_action( ...$args ): void { $GLOBALS['xfacets_managed_hooks'][] = $args; }
function shortcode_atts( $pairs, $atts, $shortcode = '' ) { return array_merge( $pairs, is_array( $atts ) ? $atts : array() ); }
function absint( $value ): int { return abs( (int) $value ); }
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_managed_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ): bool {
	if ( $GLOBALS['xfacets_managed_fail_write'] && 'xfacets_settings' === $name ) {
		return false;
	}
	$GLOBALS['xfacets_managed_options'][ $name ] = $value;
	$GLOBALS['xfacets_managed_updates'][] = array( $name, $value, $autoload );
	return true;
}
function delete_transient( $name ): bool { return true; }
function xfacets() {
	static $app;
	if ( ! $app ) {
		$app = (object) array(
			'product_transport' => new class() {
				public function flush_connection_cache(): void { ++$GLOBALS['xfacets_managed_flushes']; }
			},
		);
	}
	return $app;
}

require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-settings.php';
require_once dirname( __DIR__ ) . '/includes/class-xfacets-install.php';

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['defaults_contain_no_direct_elasticsearch_connection_fields'] = static function (): void {
	xfacets_same( 
		array( 'sync_batch_size' => 300 ),
		XFacets_Admin_Settings::$default_xfacets_settings['es'],
		'The settings defaults still expose direct Elasticsearch connection data.'
	);
};

$tests['legacy_credentials_are_removed_without_losing_other_settings'] = static function (): void {
	$GLOBALS['xfacets_managed_options']['xfacets_settings'] = array(
		'general' => array( 'product' => array( 'is_enabled' => false, 'filter_mode' => 'elastic-search' ) ),
		'es'      => array(
			'url'             => 'https://legacy.example.test',
			'user'            => 'legacy-user',
			'pass'            => 'legacy-password',
			'sync_batch_size' => 125,
			'extension_setting' => array( 'keep' => true ),
		),
		'auth'    => array( 'licence_key' => 'key', 'licence_secret' => 'secret' ),
		'extension' => array( 'opaque' => 'preserve' ),
	);
	$expected = $GLOBALS['xfacets_managed_options']['xfacets_settings'];
	unset( $expected['es']['url'], $expected['es']['user'], $expected['es']['pass'] );
	$GLOBALS['xfacets_managed_options']['xfacets_db_version'] = 4;

	XFacets_Install::maybe_upgrade();
	$stored = $GLOBALS['xfacets_managed_options']['xfacets_settings'];

	xfacets_same( $expected, $stored, 'Cleanup changed settings other than the three retired keys.' );
	xfacets_same( XFacets_Install::DB_VERSION, get_option( 'xfacets_db_version' ), 'The one-time migration did not advance its version.' );
	xfacets_same( null, $GLOBALS['xfacets_managed_updates'][0][2], 'Cleanup forced an autoload change.' );
	xfacets_same(  false, $stored['general']['product']['is_enabled'], 'Unrelated product settings changed during migration.' );
	xfacets_same(  'key', $stored['auth']['licence_key'], 'License settings changed during migration.' );
	xfacets_same(  1, $GLOBALS['xfacets_managed_flushes'], 'Credential cleanup did not invalidate the connection verdict.' );
};

$tests['cleanup_is_idempotent'] = static function (): void {
	$updates_before = count( $GLOBALS['xfacets_managed_updates'] );
	XFacets_Install::maybe_upgrade();
	xfacets_same(  $updates_before, count( $GLOBALS['xfacets_managed_updates'] ), 'A clean option was rewritten on every request.' );
	xfacets_same(  1, $GLOBALS['xfacets_managed_flushes'], 'An idempotent cleanup flushed the connection verdict again.' );
};

$tests['cleanup_failure_keeps_version_and_retries_without_losing_settings'] = static function (): void {
	$stored = array( 'es' => array( 'pass' => 'synthetic-password', 'sync_batch_size' => '125' ), 'extension' => false );
	$GLOBALS['xfacets_managed_options']['xfacets_settings'] = $stored;
	$GLOBALS['xfacets_managed_options']['xfacets_db_version'] = 4;
	$GLOBALS['xfacets_managed_fail_write'] = true;
	$flushes = $GLOBALS['xfacets_managed_flushes'];
	XFacets_Install::maybe_upgrade();
	xfacets_same( 4, get_option( 'xfacets_db_version' ), 'A failed cleanup was marked complete.' );
	xfacets_same( $stored, get_option( 'xfacets_settings' ), 'Failure lost the stored settings.' );
	xfacets_same( $flushes, $GLOBALS['xfacets_managed_flushes'], 'Failure flushed the verdict before verified storage.' );
	$GLOBALS['xfacets_managed_fail_write'] = false;
	XFacets_Install::maybe_upgrade();
	unset( $stored['es']['pass'] );
	xfacets_same( $stored, get_option( 'xfacets_settings' ), 'Retry changed unrelated values or types.' );
	xfacets_same( XFacets_Install::DB_VERSION, get_option( 'xfacets_db_version' ), 'A successful retry did not finish.' );
};

$tests['cleanup_preserves_absent_malformed_and_already_clean_options'] = static function (): void {
	foreach ( array( false, 'malformed', array( 'es' => 'malformed' ), array( 'es' => array( 'sync_batch_size' => 0 ) ) ) as $stored ) {
		$GLOBALS['xfacets_managed_options']['xfacets_settings'] = $stored;
		$GLOBALS['xfacets_managed_options']['xfacets_db_version'] = 4;
		$updates = count( $GLOBALS['xfacets_managed_updates'] );
		XFacets_Install::maybe_upgrade();
		xfacets_same( $stored, get_option( 'xfacets_settings' ), 'A credential-free option was normalized by cleanup.' );
		$settings_writes = array_filter( array_slice( $GLOBALS['xfacets_managed_updates'], $updates ), static fn( $write ) => 'xfacets_settings' === $write[0] );
		xfacets_same( array(), $settings_writes, 'Cleanup wrote a credential-free option.' );
	}
};

$tests['normal_init_does_not_register_credential_cleanup'] = static function (): void {
	XFacets_Admin_Settings::init();
	foreach ( $GLOBALS['xfacets_managed_hooks'] as $hook ) {
		xfacets_same( false, is_array( $hook[1] ) && 'remove_legacy_elasticsearch_credentials' === $hook[1][1], 'Cleanup still runs on every init.' );
	}
};

xfacets_run( $tests, 'managed-gateway settings tests' );

<?php
/** Verifies the v2 -> v3 synonym language migration without a WordPress/MySQL runtime. */

declare(strict_types=1);

$wp_stub = sys_get_temp_dir() . '/xfacets-install-test-' . getmypid();
mkdir( $wp_stub . '/wp-admin/includes', 0777, true );
file_put_contents( $wp_stub . '/wp-admin/includes/upgrade.php', "<?php\n" );
register_shutdown_function(
	static function () use ( $wp_stub ): void {
		@unlink( $wp_stub . '/wp-admin/includes/upgrade.php' );
		@rmdir( $wp_stub . '/wp-admin/includes' );
		@rmdir( $wp_stub . '/wp-admin' );
		@rmdir( $wp_stub );
	}
);

define( 'ABSPATH', $wp_stub . '/' );
define( 'XFacets_ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

/** Roles for the v6 site MCP capability step; its own behaviour is covered by test-mcp-access. */
final class XFacets_Migration_Role {
	public array $capabilities = array();
	public function has_cap( string $cap ): bool { return ! empty( $this->capabilities[ $cap ] ); }
	public function add_cap( string $cap ): void { $this->capabilities[ $cap ] = true; }
}
$GLOBALS['xfacets_migration_roles'] = array( 'administrator' => new XFacets_Migration_Role() );
function get_role( $name ) { return $GLOBALS['xfacets_migration_roles'][ $name ] ?? null; }
function add_role( $name, $label, $caps ) { $role = new XFacets_Migration_Role(); $role->capabilities = $caps; $GLOBALS['xfacets_migration_roles'][ $name ] = $role; return $role; }

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

/** The v3 -> v4 step creates the local Popular Facets tables; only its outcome matters here. */
final class XFacets_Facet_Usage_Store {
	public static int $installs = 0;
	/** @var true|WP_Error */
	public static $result = true;
	public static function install() {
		++self::$installs;
		return self::$result;
	}
}

final class XFacets_Migration_WPDB {
	public string $prefix = 'wp_';
	public bool $language_column = false;
	/** @var list<string> */
	public array $indexes = array( 'PRIMARY', 'merge_key', 'deployable' );
	/** @var list<array{language:string,merge_key:string}> */
	public array $rows = array(
		array( 'language' => '', 'merge_key' => 'a' ),
		array( 'language' => '', 'merge_key' => 'b' ),
	);
	/** @var list<string> */
	public array $queries = array();
	public string $fail_once = '';

	public function get_charset_collate(): string { return ''; }

	public function prepare( string $sql, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$position = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			static function ( array $match ) use ( &$position, $args ): string {
				$value = $args[ $position++ ] ?? null;
				return '%d' === $match[0]
					? (string) (int) $value
					: "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$sql
		);
	}

	public function get_var( string $sql ) {
		if ( str_contains( $sql, "'wp_xfacets_synonym_terms'" ) ) {
			return 'wp_xfacets_synonym_terms';
		}
		if ( str_contains( $sql, "'wp_xfacets_synonyms'" ) ) {
			return 'wp_xfacets_synonyms';
		}
		return null;
	}

	public function get_results( string $sql, $output = null ): array {
		if ( str_starts_with( $sql, 'SHOW COLUMNS' ) ) {
			return $this->language_column ? array( array( 'Field' => 'language' ) ) : array();
		}
		if ( str_starts_with( $sql, 'SHOW INDEX' ) ) {
			return array_map( static fn( string $name ): array => array( 'Key_name' => $name ), $this->indexes );
		}
		return array();
	}

	public function query( string $sql ) {
		$this->queries[] = $sql;
		if ( '' !== $this->fail_once && str_contains( $sql, $this->fail_once ) ) {
			$this->fail_once = '';
			return false;
		}
		if ( str_contains( $sql, 'ADD language varchar(20)' ) ) {
			$this->language_column = true;
			return 1;
		}
		if ( str_contains( $sql, "SET language = 'en'" ) ) {
			foreach ( $this->rows as &$row ) {
				if ( '' === $row['language'] ) {
					$row['language'] = 'en';
				}
			}
			unset( $row );
			return count( $this->rows );
		}
		if ( str_contains( $sql, 'DROP INDEX merge_key' ) ) {
			$this->indexes = array_values( array_diff( $this->indexes, array( 'merge_key' ) ) );
			return 1;
		}
		if ( str_contains( $sql, 'ADD UNIQUE KEY language_merge_key' ) ) {
			$this->indexes[] = 'language_merge_key';
			return 1;
		}
		return 0;
	}
}

$GLOBALS['xfacets_migration_options'] = array();
$GLOBALS['xfacets_migration_default_language'] = 'en';
$GLOBALS['xfacets_migration_fail_state_write'] = false;

function __( $text, $domain = null ) { return $text; }
function add_action( ...$args ): void {}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['xfacets_migration_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ): bool {
	if ( 'xfacets_es_synonyms_state' === $name && $GLOBALS['xfacets_migration_fail_state_write'] ) {
		return false;
	}
	$GLOBALS['xfacets_migration_options'][ $name ] = $value;
	return true;
}
function xfacets_get_default_catalog_language() { return $GLOBALS['xfacets_migration_default_language']; }
function dbDelta( $sql ): array { return array(); }

require_once dirname( __DIR__ ) . '/includes/class-xfacets-install.php';

function xfacets_migration_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$tests = array();

$tests['legacy rules indexes and deploy state migrate idempotently to English'] = static function (): void {
	$GLOBALS['wpdb'] = new XFacets_Migration_WPDB();
	$GLOBALS['xfacets_migration_default_language'] = 'en';
	$legacy_state = array(
		'revision'          => 7,
		'deployed_revision' => 6,
		'payload_hash'      => 'legacy',
		'deployed_at'       => '2026-09-01T00:00:00+00:00',
		'deploy_error'      => '',
	);
	$GLOBALS['xfacets_migration_options'] = array( 'xfacets_es_synonyms_state' => $legacy_state );

	$result = XFacets_Install::upgrade_to_3();
	xfacets_migration_assert( true === $result, 'The valid migration did not complete.' );
	xfacets_migration_assert( $GLOBALS['wpdb']->language_column, 'The language column was not added.' );
	xfacets_migration_assert( ! in_array( 'merge_key', $GLOBALS['wpdb']->indexes, true ), 'The global unique key remains.' );
	xfacets_migration_assert( in_array( 'language_merge_key', $GLOBALS['wpdb']->indexes, true ), 'The compound unique key is missing.' );
	xfacets_migration_assert(
		array( 'en', 'en' ) === array_column( $GLOBALS['wpdb']->rows, 'language' ),
		'Legacy rules were not assigned only to the default language.'
	);
	xfacets_migration_assert(
		array( 'schema_version' => 2, 'languages' => array( 'en' => $legacy_state ) )
			=== $GLOBALS['xfacets_migration_options']['xfacets_es_synonyms_state'],
		'Legacy deploy state was not assigned only to English.'
	);
	$indexes = $GLOBALS['wpdb']->indexes;
	$result = XFacets_Install::upgrade_to_3();
	xfacets_migration_assert( true === $result && $indexes === $GLOBALS['wpdb']->indexes, 'A migration retry was not idempotent.' );
};

$tests['schema version does not advance until the default language is valid'] = static function (): void {
	$GLOBALS['wpdb'] = new XFacets_Migration_WPDB();
	$GLOBALS['xfacets_migration_options'] = array( 'xfacets_db_version' => 2 );
	$GLOBALS['xfacets_migration_default_language'] = new WP_Error( 'invalid_default', 'No active default language.' );
	XFacets_Install::maybe_upgrade();
	xfacets_migration_assert( 2 === $GLOBALS['xfacets_migration_options']['xfacets_db_version'], 'A failed migration advanced the schema version.' );

	$GLOBALS['xfacets_migration_default_language'] = 'en';
	XFacets_Facet_Usage_Store::$result = new WP_Error( 'xfacets_facet_usage_schema_failed', 'No tables.' );
	XFacets_Install::maybe_upgrade();
	xfacets_migration_assert( 3 === $GLOBALS['xfacets_migration_options']['xfacets_db_version'], 'A successful retry did not advance to the step that succeeded, or skipped past the one that failed.' );

	// v4 is additive: it creates the Popular Facets tables and is retried until they exist.
	XFacets_Facet_Usage_Store::$result = true;
	XFacets_Install::maybe_upgrade();
	xfacets_migration_assert( 6 === $GLOBALS['xfacets_migration_options']['xfacets_db_version'], 'The successful Popular Facets, credential cleanup and agent role steps did not advance the schema version.' );
	xfacets_migration_assert( 2 === XFacets_Facet_Usage_Store::$installs, 'The Popular Facets migration was not retried exactly once.' );
	XFacets_Install::maybe_upgrade();
	xfacets_migration_assert( 2 === XFacets_Facet_Usage_Store::$installs, 'A current schema ran the migration again.' );
};

$tests['partial synonym migration failures resume without losing rules or revisions'] = static function (): void {
	foreach ( array( 'ADD language', 'SET language', 'DROP INDEX merge_key', 'ADD UNIQUE KEY language_merge_key', 'state write' ) as $step ) {
		$GLOBALS['wpdb'] = new XFacets_Migration_WPDB();
		$state = array( 'revision' => 9, 'deployed_revision' => 7, 'payload_hash' => 'synthetic', 'deploy_error' => 'retry' );
		$GLOBALS['xfacets_migration_options'] = array( 'xfacets_db_version' => 2, 'xfacets_es_synonyms_state' => $state );
		$GLOBALS['xfacets_migration_default_language'] = 'en';
		$GLOBALS['wpdb']->fail_once = 'state write' === $step ? '' : $step;
		$GLOBALS['xfacets_migration_fail_state_write'] = 'state write' === $step;
		XFacets_Install::maybe_upgrade();
		xfacets_migration_assert( 2 === get_option( 'xfacets_db_version' ), $step . ': a partial migration was marked complete.' );
		xfacets_migration_assert( array( 'a', 'b' ) === array_column( $GLOBALS['wpdb']->rows, 'merge_key' ), $step . ': a failure lost or duplicated rules.' );
		xfacets_migration_assert( $state === get_option( 'xfacets_es_synonyms_state' ), $step . ': failure changed deploy metadata.' );
		$GLOBALS['xfacets_migration_fail_state_write'] = false;
		XFacets_Install::maybe_upgrade();
		xfacets_migration_assert( XFacets_Install::DB_VERSION === get_option( 'xfacets_db_version' ), $step . ': retry did not finish.' );
		xfacets_migration_assert( array( array( 'language' => 'en', 'merge_key' => 'a' ), array( 'language' => 'en', 'merge_key' => 'b' ) ) === $GLOBALS['wpdb']->rows, $step . ': retry changed or duplicated the rules.' );
		xfacets_migration_assert( array( 'schema_version' => 2, 'languages' => array( 'en' => $state ) ) === get_option( 'xfacets_es_synonyms_state' ), $step . ': retry lost revisions or inherited across languages.' );
		xfacets_migration_assert( ! in_array( 'merge_key', $GLOBALS['wpdb']->indexes, true ) && 1 === count( array_keys( $GLOBALS['wpdb']->indexes, 'language_merge_key', true ) ), $step . ': retry did not produce one compound unique index.' );
	}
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

echo "{$passed} synonym language migration tests passed.\n";

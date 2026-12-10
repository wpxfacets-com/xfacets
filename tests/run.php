<?php
/**
 * XFacets pre-commit test runner.
 *
 * Every selected check runs even when an earlier one fails, so one run shows the full picture.
 * The process exits non-zero when anything failed or was skipped for missing prerequisites, or
 * when a test file matches no suite — that is reported, never run, and never stops the others.
 *
 * This file deliberately has NO Composer dependencies — it uses proc_open directly — so a fresh
 * clone can run the suite before anything is installed. Do not "improve" it with a library.
 *
 * Each test file runs in its own PHP process. That is not a performance compromise: the test
 * files take a few seconds together, and process isolation means no test can leak state into
 * another, which matters because the files stub WordPress functions differently from one another.
 */

declare(strict_types=1);

const XF_PASS = 'PASS';
const XF_FAIL = 'FAIL';
const XF_SKIP = 'SKIP';

$plugin_root = realpath( dirname( __DIR__ ) );

if ( false === $plugin_root ) {
	fwrite( STDERR, "FAIL: Could not resolve the plugin root.\n" );
	exit( 1 );
}

/**
 * Which suite a test file belongs to, matched on the part after "test-".
 *
 * Order matters: the first matching prefix wins, so more specific prefixes come first.
 */
const XF_SUITE_PREFIXES = array(
	'search-analytics-'  => 'analytics',
	'facet-usage-'       => 'usage',
	'facet-bootstrap'    => 'search',
	'hook-contract-'     => 'contract',
	'admin-'             => 'admin',
	'lib-'               => 'lib',
	'analyzer-'          => 'analyzer',
	'cli-'               => 'cli',
	'gateway-'           => 'gateway',
	'managed-gateway-'   => 'gateway',
	'product-gateway-'   => 'gateway',
	'product-transport-' => 'gateway',
	'indexer-'           => 'index',
	'index-'             => 'index',
	'query-monitor-'     => 'diagnostics',
	'query-debugger-'    => 'diagnostics',
	'mcp-'               => 'mcp',
	'meta-field-'        => 'search',
	'rest-search-'       => 'search',
	'stock-facet-'       => 'search',
	'wp-search-'         => 'search',
	'search-'            => 'search',
	'synonyms-'          => 'synonyms',
	'sync-'              => 'sync',
	'updater-'           => 'updater',
);

/**
 * Suites that run when no suite is named. `canary` is absent: it needs WP-CLI, a live managed
 * gateway and a real slot assignment, so it is an explicit pre-release check, not a unit suite.
 */
const XF_OPT_IN_SUITES = array( 'canary' );

/** @var list<array{suite:string,label:string,status:string,details:string,duration:float}> */
$results = array();

/**
 * Record and print one check result.
 */
function xf_record( string $suite, string $label, string $status, string $details = '', float $duration = 0.0 ): bool {
	global $results;

	$results[] = compact( 'suite', 'label', 'status', 'details', 'duration' );

	echo sprintf(
		"[%s] %-11s %s%s\n",
		$status,
		$suite,
		$label,
		$duration > 0.0 ? sprintf( ' (%.2fs)', $duration ) : ''
	);

	if ( XF_PASS !== $status && '' !== trim( $details ) ) {
		echo '       ' . str_replace( "\n", "\n       ", trim( $details ) ) . "\n";
	}

	return XF_PASS === $status;
}

/**
 * Run one command and capture its output, without pulling in a process library.
 *
 * @return array{0:int,1:string} Exit code and combined output.
 */
function xf_run( array $command, string $cwd, int $timeout = 120 ): array {
	$descriptors = array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
	$line        = implode( ' ', array_map( 'escapeshellarg', $command ) );
	$process     = proc_open( $line, $descriptors, $pipes, $cwd );

	if ( ! is_resource( $process ) ) {
		return array( 1, 'Could not start: ' . $line );
	}

	stream_set_blocking( $pipes[1], false );
	stream_set_blocking( $pipes[2], false );

	$output   = '';
	$deadline = microtime( true ) + $timeout;

	while ( true ) {
		$output .= (string) stream_get_contents( $pipes[1] );
		$output .= (string) stream_get_contents( $pipes[2] );

		$status = proc_get_status( $process );
		if ( ! $status['running'] ) {
			break;
		}

		if ( microtime( true ) > $deadline ) {
			proc_terminate( $process );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			proc_close( $process );

			return array( 1, trim( $output ) . "\nTimed out after {$timeout}s." );
		}

		usleep( 10000 );
	}

	$output .= (string) stream_get_contents( $pipes[1] );
	$output .= (string) stream_get_contents( $pipes[2] );

	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $process );

	return array( (int) $status['exitcode'], trim( $output ) );
}

/**
 * Map every tests/test-*.php file to its suite.
 *
 * A file whose name matches no known prefix is returned separately so the run can report it as a
 * failure rather than silently omit it — otherwise a new test could sit in the repository for
 * months without ever running. It must not stop the registered suites, though: one unregistered
 * file would otherwise silence every test for everyone.
 *
 * @return array{0:array<string,list<string>>,1:list<string>} Suite name => absolute test file
 *                                                             paths, and unmatched file names.
 */
function xf_discover( string $plugin_root ): array {
	$files = glob( $plugin_root . '/tests/test-*.php' );
	sort( $files, SORT_STRING );

	$grouped   = array();
	$unmatched = array();

	foreach ( $files as $file ) {
		$name  = substr( basename( $file, '.php' ), strlen( 'test-' ) );
		$suite = null;

		foreach ( XF_SUITE_PREFIXES as $prefix => $candidate ) {
			if ( str_starts_with( $name, $prefix ) ) {
				$suite = $candidate;
				break;
			}
		}

		if ( null === $suite ) {
			$unmatched[] = basename( $file );
			continue;
		}

		$grouped[ $suite ][] = $file;
	}

	ksort( $grouped );

	return array( $grouped, $unmatched );
}

/**
 * Lint every project-owned PHP file, reporting every syntax error in one pass.
 */
function xf_lint( string $plugin_root ): void {
	$started  = microtime( true );
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $plugin_root, FilesystemIterator::SKIP_DOTS )
	);

	$files = array();
	foreach ( $iterator as $file ) {
		if ( ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
			continue;
		}

		$relative = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $plugin_root ) + 1 ) );
		if ( str_starts_with( $relative, 'vendor/' ) || str_contains( $relative, 'node_modules/' ) ) {
			continue;
		}

		$files[] = $file->getPathname();
	}

	sort( $files, SORT_STRING );

	$failures = array();
	foreach ( $files as $file ) {
		list( $code, $output ) = xf_run( array( PHP_BINARY, '-l', $file ), $plugin_root, 30 );
		if ( 0 !== $code ) {
			$failures[] = $output;
		}
	}

	$duration = microtime( true ) - $started;

	if ( empty( $failures ) ) {
		xf_record( 'php', sprintf( 'PHP syntax (%d project files)', count( $files ) ), XF_PASS, '', $duration );

		return;
	}

	xf_record(
		'php',
		sprintf( 'PHP syntax (%d of %d project files failed)', count( $failures ), count( $files ) ),
		XF_FAIL,
		implode( "\n", $failures ),
		$duration
	);
}

list( $suites_by_name, $unmatched_files ) = xf_discover( $plugin_root );
$default_suites   = array_merge( array( 'php' ), array_keys( $suites_by_name ) );
$available_suites = array_merge( $default_suites, XF_OPT_IN_SUITES );

$selected = array_values( array_slice( $argv, 1 ) );
if ( empty( $selected ) ) {
	$selected = $default_suites;
}

$unknown = array_diff( $selected, $available_suites );
if ( ! empty( $unknown ) ) {
	fwrite( STDERR, 'FAIL: Unknown test suite: ' . implode( ', ', $unknown ) . "\n" );
	fwrite( STDERR, 'Available: ' . implode( ', ', $available_suites ) . "\n" );
	exit( 1 );
}

echo "XFacets test suite\n";
echo 'Suites: ' . implode( ', ', $selected ) . "\n\n";

// Reported whatever was selected, and never executed: which suite a file belongs to is its
// author's decision, not the runner's.
foreach ( $unmatched_files as $unmatched_file ) {
	xf_record(
		'discovery',
		$unmatched_file,
		XF_FAIL,
		'Matches no prefix in XF_SUITE_PREFIXES in tests/run.php, so it was not run.'
	);
}

if ( in_array( 'php', $selected, true ) ) {
	xf_lint( $plugin_root );
}

foreach ( $suites_by_name as $suite => $files ) {
	if ( ! in_array( $suite, $selected, true ) ) {
		continue;
	}

	foreach ( $files as $file ) {
		$started               = microtime( true );
		list( $code, $output ) = xf_run( array( PHP_BINARY, $file ), $plugin_root );
		$duration              = microtime( true ) - $started;
		$label                 = basename( $file, '.php' );

		if ( 0 === $code ) {
			xf_record( $suite, $label, XF_PASS, '', $duration );
			continue;
		}

		// Keep the failing assertions and drop the passing noise above them.
		$lines   = array_filter(
			explode( "\n", $output ),
			static fn( $line ) => ! str_starts_with( $line, 'PASS ' )
		);
		xf_record( $suite, $label, XF_FAIL, implode( "\n", $lines ), $duration );
	}
}

if ( in_array( 'canary', $selected, true ) ) {
	xf_record(
		'canary',
		'Search Analytics gateway canary',
		XF_SKIP,
		"This check runs through WP-CLI against a live managed gateway:\n"
		. '  wp --path=/path/to/site eval-file ' . $plugin_root . '/tests/manual/test-search-analytics-gateway-canary.php'
	);
}

$statuses = array_column( $results, 'status' );
$passed   = count( array_keys( $statuses, XF_PASS, true ) );
$failed   = count( array_keys( $statuses, XF_FAIL, true ) );
$skipped  = count( array_keys( $statuses, XF_SKIP, true ) );
$elapsed  = array_sum( array_column( $results, 'duration' ) );

echo "\n" . str_repeat( '-', 78 ) . "\n";
echo sprintf( "%d passed, %d failed, %d skipped in %.1fs\n", $passed, $failed, $skipped, $elapsed );

if ( 0 === $failed && 0 === $skipped ) {
	echo "\nAll selected tests passed.\n";
	exit( 0 );
}

echo "\n";
foreach ( $results as $result ) {
	if ( XF_PASS === $result['status'] ) {
		continue;
	}

	echo sprintf( "  %s  %s / %s\n", $result['status'], $result['suite'], $result['label'] );
}

fwrite( STDERR, $failed > 0 ? "\nTest suite failed.\n" : "\nTest suite incomplete.\n" );

exit( 1 );

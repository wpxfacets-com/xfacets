<?php
/**
 * The runner must still run registered tests while an unregistered test file exists.
 *
 * run.php refuses to let a test file sit unnoticed: a name that matches no suite prefix is an
 * error. It used to be an error that exited before a single suite ran, so one unregistered file
 * — an in-progress overlay test, say — silenced every test for everyone. The rule now is that the
 * unregistered file is reported as a discovery failure and keeps the run red, while every
 * registered, selected test still executes and reports.
 *
 * This drives the real runner, copied into a disposable plugin tree whose only tests are synthetic.
 * Nothing in that tree is this file, so the copied runner can never execute its own regression
 * test, and each synthetic test leaves a marker so "it ran" is observed rather than inferred from
 * output.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/assertions.php';

/**
 * Build a disposable plugin tree around a copy of the real runner.
 *
 * @param bool $first_fails     Make the first registered test fail, to prove later ones still run.
 * @param bool $with_unmatched  Add a test file that matches no suite prefix.
 */
function xfacets_runner_fixture( bool $first_fails, bool $with_unmatched ): string {
	$root = sys_get_temp_dir() . '/xfacets-runner-' . bin2hex( random_bytes( 6 ) );

	foreach ( array( $root, $root . '/tests', $root . '/markers' ) as $directory ) {
		if ( ! mkdir( $directory, 0700, true ) ) {
			throw new RuntimeException( "Could not create {$directory}." );
		}
	}

	if ( ! copy( __DIR__ . '/run.php', $root . '/tests/run.php' ) ) {
		throw new RuntimeException( 'Could not copy the runner under test.' );
	}

	$marker = "<?php\ntouch( __DIR__ . '/../markers/' . basename( __FILE__, '.php' ) );\n";
	$tests  = array(
		// Sorted before beta, so a failure here must not stop beta.
		'test-sync-alpha.php'     => $marker . ( $first_fails ? "fwrite( STDERR, \"alpha failed on purpose\\n\" );\nexit( 1 );\n" : "exit( 0 );\n" ),
		'test-sync-beta.php'      => $marker . "exit( 0 );\n",
		'test-synonyms-gamma.php' => $marker . "exit( 0 );\n",
	);

	if ( $with_unmatched ) {
		// Would pass if it ran; the marker proves it never does.
		$tests['test-unregistered-overlay.php'] = $marker . "exit( 0 );\n";
	}

	foreach ( $tests as $name => $source ) {
		file_put_contents( $root . '/tests/' . $name, $source );
	}

	return $root;
}

function xfacets_runner_remove( string $root ): void {
	foreach ( array( 'tests', 'markers' ) as $directory ) {
		foreach ( (array) glob( $root . '/' . $directory . '/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( $root . '/' . $directory );
	}
	rmdir( $root );
}

/**
 * Run the copied runner and report what it said and which synthetic tests actually executed.
 *
 * @return array{code:int,output:string,ran:list<string>}
 */
function xfacets_runner_invoke( string $root, array $suites ): array {
	$command = implode( ' ', array_map( 'escapeshellarg', array_merge( array( PHP_BINARY, $root . '/tests/run.php' ), $suites ) ) );
	$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $root );

	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Could not start the runner under test.' );
	}

	$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $process );

	$ran = array_map( 'basename', (array) glob( $root . '/markers/*' ) );
	sort( $ran );

	return array( 'code' => $code, 'output' => (string) $output, 'ran' => $ran );
}

/**
 * Run one scenario in its own tree and always remove it.
 */
function xfacets_runner_scenario( bool $first_fails, bool $with_unmatched, array $suites ): array {
	$root = xfacets_runner_fixture( $first_fails, $with_unmatched );

	try {
		// The guard that keeps this from recursing: the tree holds synthetic tests only.
		xfacets_same( array(), glob( $root . '/tests/test-lib-runner-*.php' ), 'The fixture tree contains the runner regression test itself.' );

		return xfacets_runner_invoke( $root, $suites );
	} finally {
		xfacets_runner_remove( $root );
	}
}

$tests = array();

$tests['default_run_executes_registered_suites_despite_an_unregistered_file'] = static function (): void {
	$result = xfacets_runner_scenario( false, true, array() );

	xfacets_same(
		array( 'test-sync-alpha', 'test-sync-beta', 'test-synonyms-gamma' ),
		$result['ran'],
		'The default run did not execute every registered test.'
	);
	xfacets_contains( '[FAIL] discovery', $result['output'], 'The unregistered file is not reported as a discovery failure.' );
	xfacets_contains( 'test-unregistered-overlay.php', $result['output'], 'The discovery failure does not name the file.' );
	xfacets_not_contains( 'All selected tests passed', $result['output'], 'A run with an unregistered file claimed to be green.' );
	xfacets_not_same( 0, $result['code'], 'A run with an unregistered file exited zero.' );
};

$tests['explicit_selection_runs_only_that_suite_and_still_reports_the_file'] = static function (): void {
	$result = xfacets_runner_scenario( false, true, array( 'sync' ) );

	xfacets_same( array( 'test-sync-alpha', 'test-sync-beta' ), $result['ran'], 'The selection did not run exactly the sync tests.' );
	xfacets_contains( 'test-unregistered-overlay.php', $result['output'], 'Selecting a suite hid the unregistered file.' );
	xfacets_not_same( 0, $result['code'], 'A selected run with an unregistered file exited zero.' );
};

$tests['unregistered_file_is_never_executed'] = static function (): void {
	foreach ( array( array(), array( 'sync' ), array( 'synonyms' ) ) as $suites ) {
		$result = xfacets_runner_scenario( false, true, $suites );

		xfacets_false( in_array( 'test-unregistered-overlay', $result['ran'], true ), 'The unregistered file was executed.' );
	}
};

$tests['a_failing_test_does_not_stop_the_next_one'] = static function (): void {
	$result = xfacets_runner_scenario( true, false, array( 'sync' ) );

	xfacets_same( array( 'test-sync-alpha', 'test-sync-beta' ), $result['ran'], 'A failure stopped the tests after it.' );
	xfacets_contains( 'alpha failed on purpose', $result['output'], 'The failing test output is not shown.' );
	xfacets_not_same( 0, $result['code'], 'A failing test exited zero.' );
};

$tests['clean_tree_with_passing_tests_exits_zero'] = static function (): void {
	$result = xfacets_runner_scenario( false, false, array() );

	xfacets_same( 0, $result['code'], "A clean passing run did not exit zero:\n" . $result['output'] );
	xfacets_contains( 'All selected tests passed', $result['output'], 'A clean passing run did not say so.' );
	xfacets_not_contains( 'discovery', $result['output'], 'A clean tree reported a discovery problem.' );
};

$tests['unknown_suite_is_still_a_usage_error_that_runs_nothing'] = static function (): void {
	$result = xfacets_runner_scenario( false, true, array( 'nope' ) );

	xfacets_not_same( 0, $result['code'], 'An unknown suite exited zero.' );
	xfacets_contains( 'Unknown test suite: nope', $result['output'], 'An unknown suite is not named.' );
	xfacets_same( array(), $result['ran'], 'An unknown suite still ran tests.' );
};

$tests['canary_stays_opt_in'] = static function (): void {
	$result = xfacets_runner_scenario( false, false, array() );

	xfacets_not_contains( 'canary', $result['output'], 'The default run included the canary.' );
};

xfacets_run( $tests, 'runner discovery tests' );

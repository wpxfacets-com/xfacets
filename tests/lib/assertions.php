<?php
/**
 * Shared assertions and per-file test runner.
 *
 * These replace 36 near-identical helpers that had been copy-pasted across the suite under 36
 * different names (`xfacets_gateway_same`, `xfacets_phase_c_same`, `xfacets_lifecycle_same`, …).
 * They had drifted: some reported the expected and actual values, some did not; one used single
 * quotes so its "\nActual:" printed literally.
 *
 * This file touches no WordPress function and declares no WordPress class, so it is safe to
 * include from any test regardless of how that test stubs WordPress. Include it early:
 *
 *     require_once __DIR__ . '/lib/assertions.php';
 *
 * Fixture builders stay in the test file that needs them. Only assertions belong here.
 */

declare(strict_types=1);

if ( ! function_exists( 'xfacets_fail' ) ) {

	/**
	 * Fail the current test.
	 */
	function xfacets_fail( string $message ): void {
		throw new RuntimeException( $message );
	}

	/**
	 * Render a value for a failure message without flooding the output.
	 */
	function xfacets_export( $value ): string {
		$exported = var_export( $value, true );
		$exported = (string) preg_replace( '/\s+/', ' ', $exported );

		return strlen( $exported ) > 500 ? substr( $exported, 0, 500 ) . ' …' : $exported;
	}

	/**
	 * Assert that a value is truthy.
	 */
	function xfacets_true( $condition, string $message ): void {
		if ( $condition ) {
			return;
		}

		xfacets_fail( $message . "\nActual:   " . xfacets_export( $condition ) );
	}

	/**
	 * Assert that a value is falsy.
	 */
	function xfacets_false( $condition, string $message ): void {
		if ( ! $condition ) {
			return;
		}

		xfacets_fail( $message . "\nActual:   " . xfacets_export( $condition ) );
	}

	/**
	 * Assert strict equality.
	 */
	function xfacets_same( $expected, $actual, string $message ): void {
		if ( $expected === $actual ) {
			return;
		}

		xfacets_fail(
			$message
			. "\nExpected: " . xfacets_export( $expected )
			. "\nActual:   " . xfacets_export( $actual )
		);
	}

	/**
	 * Assert strict inequality.
	 */
	function xfacets_not_same( $expected, $actual, string $message ): void {
		if ( $expected !== $actual ) {
			return;
		}

		xfacets_fail( $message . "\nBoth:     " . xfacets_export( $actual ) );
	}

	/**
	 * Assert that a string contains a substring.
	 */
	function xfacets_contains( string $needle, string $haystack, string $message ): void {
		if ( str_contains( $haystack, $needle ) ) {
			return;
		}

		xfacets_fail( $message . "\nMissing:  " . $needle );
	}

	/**
	 * Assert that a string does not contain a substring.
	 */
	function xfacets_not_contains( string $needle, string $haystack, string $message ): void {
		if ( ! str_contains( $haystack, $needle ) ) {
			return;
		}

		xfacets_fail( $message . "\nPresent:  " . $needle );
	}

	/**
	 * Assert that a collection has an exact size.
	 */
	function xfacets_count( int $expected, $haystack, string $message ): void {
		$actual = is_countable( $haystack ) ? count( $haystack ) : -1;

		if ( $expected === $actual ) {
			return;
		}

		xfacets_fail(
			$message
			. "\nExpected: " . $expected
			. "\nActual:   " . ( -1 === $actual ? 'not countable' : (string) $actual )
		);
	}

	/**
	 * Assert that a value is a WP_Error carrying an exact error code.
	 *
	 * The test file declares its own WP_Error stub; this only touches it at call time.
	 */
	function xfacets_error( $value, string $code, string $message ): void {
		if ( ! $value instanceof WP_Error ) {
			xfacets_fail(
				$message
				. "\nExpected: WP_Error(" . $code . ')'
				. "\nActual:   " . xfacets_export( $value )
			);
		}

		if ( $code !== $value->get_error_code() ) {
			xfacets_fail(
				$message
				. "\nExpected: " . $code
				. "\nActual:   " . $value->get_error_code()
			);
		}
	}

	/**
	 * Run every test in a file and report all of them.
	 *
	 * The per-file loops this replaces mostly stopped at the first failure, so a file with three
	 * broken tests only ever showed one. This runs them all and exits non-zero if any failed.
	 *
	 * @param array<string,callable> $tests
	 */
	function xfacets_run( array $tests, string $label ): void {
		$passed   = 0;
		$failures = array();

		foreach ( $tests as $name => $test ) {
			try {
				$test();
				++$passed;
				echo 'PASS ' . $name . "\n";
			} catch ( Throwable $error ) {
				$failures[ $name ] = $error instanceof RuntimeException
					? $error->getMessage()
					: get_class( $error ) . ': ' . $error->getMessage()
						. "\n  at " . $error->getFile() . ':' . $error->getLine();
				echo 'FAIL ' . $name . "\n";
			}
		}

		$total = $passed + count( $failures );

		if ( empty( $failures ) ) {
			echo "\n{$passed}/{$total} {$label} passed.\n";
			exit( 0 );
		}

		fwrite( STDERR, "\n" );
		foreach ( $failures as $name => $detail ) {
			fwrite( STDERR, 'FAIL ' . $name . "\n  " . str_replace( "\n", "\n  ", $detail ) . "\n\n" );
		}
		fwrite( STDERR, sprintf( "%d/%d %s passed, %d failed.\n", $passed, $total, $label, count( $failures ) ) );

		exit( 1 );
	}
}

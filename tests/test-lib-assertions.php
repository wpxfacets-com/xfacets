<?php
/**
 * The shared assertions must actually fail when they should.
 *
 * Every test in this suite depends on lib/assertions.php telling the truth. An assertion that
 * silently accepts everything would turn the entire suite green while proving nothing — the worst
 * possible failure mode, and the one a migration to shared helpers can easily introduce.
 *
 * So each assertion is exercised twice: once with input it must accept, once with input it must
 * reject.
 */

declare(strict_types=1);

// The WP_Error stub xfacets_error() checks against. Each test file declares its own; this is ours.
final class WP_Error {

	public function __construct( private string $code = '', private string $message = '' ) {
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

require_once __DIR__ . '/lib/assertions.php';

/**
 * Assert that a callable throws — the only assertion this file may not borrow from the library.
 */
function xfacets_lib_expect_failure( callable $assertion, string $what ): void {
	try {
		$assertion();
	} catch ( RuntimeException $expected ) {
		return;
	}

	throw new RuntimeException( $what . ' accepted input it should have rejected.' );
}

/**
 * Assert that a callable does not throw.
 */
function xfacets_lib_expect_pass( callable $assertion, string $what ): void {
	try {
		$assertion();
	} catch ( Throwable $unexpected ) {
		throw new RuntimeException( $what . ' rejected input it should have accepted: ' . $unexpected->getMessage() );
	}
}

$tests = array();

$tests['every_assertion_rejects_what_it_must'] = static function (): void {
	$cases = array(
		'xfacets_true'         => static fn() => xfacets_true( false, 'm' ),
		'xfacets_false'        => static fn() => xfacets_false( true, 'm' ),
		'xfacets_same'         => static fn() => xfacets_same( 1, '1', 'm' ),
		'xfacets_not_same'     => static fn() => xfacets_not_same( 1, 1, 'm' ),
		'xfacets_contains'     => static fn() => xfacets_contains( 'needle', 'haystack', 'm' ),
		'xfacets_not_contains' => static fn() => xfacets_not_contains( 'hay', 'haystack', 'm' ),
		'xfacets_count'        => static fn() => xfacets_count( 2, array( 1 ), 'm' ),
		'xfacets_error/type'   => static fn() => xfacets_error( 'not an error', 'some_code', 'm' ),
		'xfacets_error/code'   => static fn() => xfacets_error( new WP_Error( 'other_code' ), 'some_code', 'm' ),
		'xfacets_fail'         => static fn() => xfacets_fail( 'm' ),
	);

	foreach ( $cases as $what => $assertion ) {
		xfacets_lib_expect_failure( $assertion, $what );
	}
};

$tests['every_assertion_accepts_what_it_must'] = static function (): void {
	$cases = array(
		'xfacets_true'         => static fn() => xfacets_true( true, 'm' ),
		'xfacets_false'        => static fn() => xfacets_false( false, 'm' ),
		'xfacets_same'         => static fn() => xfacets_same( array( 'a' => 1 ), array( 'a' => 1 ), 'm' ),
		'xfacets_not_same'     => static fn() => xfacets_not_same( 1, '1', 'm' ),
		'xfacets_contains'     => static fn() => xfacets_contains( 'hay', 'haystack', 'm' ),
		'xfacets_not_contains' => static fn() => xfacets_not_contains( 'needle', 'haystack', 'm' ),
		'xfacets_count'        => static fn() => xfacets_count( 1, array( 1 ), 'm' ),
		'xfacets_error'        => static fn() => xfacets_error( new WP_Error( 'some_code' ), 'some_code', 'm' ),
	);

	foreach ( $cases as $what => $assertion ) {
		xfacets_lib_expect_pass( $assertion, $what );
	}
};

$tests['same_is_strict_about_type_and_order'] = static function (): void {
	xfacets_lib_expect_failure( static fn() => xfacets_same( 0, false, 'm' ), 'xfacets_same( 0, false )' );
	xfacets_lib_expect_failure( static fn() => xfacets_same( array( 1, 2 ), array( 2, 1 ), 'm' ), 'xfacets_same on reordered arrays' );
	xfacets_lib_expect_failure( static fn() => xfacets_same( null, '', 'm' ), 'xfacets_same( null, "" )' );
};

$tests['failure_messages_carry_the_values'] = static function (): void {
	// A message without the actual value forces a re-run with var_dump to learn anything.
	try {
		xfacets_same( 'expected-value', 'actual-value', 'The thing drifted.' );
	} catch ( RuntimeException $error ) {
		$message = $error->getMessage();
		xfacets_lib_expect_pass(
			static function () use ( $message ): void {
				if ( ! str_contains( $message, 'The thing drifted.' )
					|| ! str_contains( $message, 'expected-value' )
					|| ! str_contains( $message, 'actual-value' ) ) {
					throw new RuntimeException( 'message was: ' . $message );
				}
			},
			'xfacets_same failure message'
		);

		return;
	}

	throw new RuntimeException( 'xfacets_same did not throw at all.' );
};

$tests['export_truncates_instead_of_flooding_the_output'] = static function (): void {
	$rendered = xfacets_export( array_fill( 0, 400, 'a-fairly-long-value' ) );

	xfacets_true( strlen( $rendered ) < 600, 'A huge value was not truncated for the failure message.' );
	xfacets_true( str_ends_with( $rendered, ' …' ), 'Truncation is not marked.' );
};

xfacets_run( $tests, 'shared assertion tests' );

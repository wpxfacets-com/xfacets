<?php
/**
 * The committed hooks.json matches the plugin's emission-site contracts.
 *
 * Fails when a hook is added, removed or changed without its contract docblock, or when the
 * docblocks changed and hooks.json was not regenerated. Fix with:
 *
 *   php tests/tools/hook-manifest.php generate
 *
 * Parser and failure cases live in test-hook-contract-parser.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/assertions.php';
require_once __DIR__ . '/lib/hook-contract.php';

$xfacets_hc_root   = dirname( __DIR__ );
$xfacets_hc_result = xfacets_hook_contract_analyse( xfacets_hook_contract_read_sources( $xfacets_hc_root ) );

/**
 * Run the manifest command line tool and return its exit code and combined output.
 *
 * @return array{0:int,1:string}
 */
function xfacets_hc_cli( array $args ): array {
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/tools/hook-manifest.php' ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $args ) ) . ' 2>&1';
	$output  = array();
	$code    = 0;
	exec( $command, $output, $code );

	return array( $code, implode( "\n", $output ) );
}

$tests = array();

$tests['every_owned_hook_site_has_a_valid_contract'] = static function () use ( $xfacets_hc_result ): void {
	$lines = array_map( static fn( array $e ): string => "[{$e['code']}] {$e['where']}: {$e['message']}", $xfacets_hc_result['errors'] );

	xfacets_same( array(), $lines, 'Hook contract errors in plugin source.' );
};

$tests['committed_manifest_is_current'] = static function () use ( $xfacets_hc_root, $xfacets_hc_result ): void {
	$committed = (string) file_get_contents( $xfacets_hc_root . '/hooks.json' );
	$generated = xfacets_hook_contract_encode( $xfacets_hc_result['manifest'] );

	if ( $committed !== $generated ) {
		$decoded = json_decode( $committed, true );
		xfacets_fail(
			"hooks.json is out of date. Run: php tests/tools/hook-manifest.php generate\n"
			. implode( "\n", is_array( $decoded ) ? xfacets_hook_contract_diff( $decoded, $xfacets_hc_result['manifest'] ) : array( 'hooks.json is not valid JSON.' ) )
		);
	}

	xfacets_true( true, '' );
};

$tests['repeat_generation_is_byte_identical'] = static function () use ( $xfacets_hc_root, $xfacets_hc_result ): void {
	$again = xfacets_hook_contract_analyse( xfacets_hook_contract_read_sources( $xfacets_hc_root ) );

	xfacets_same( xfacets_hook_contract_encode( $xfacets_hc_result['manifest'] ), xfacets_hook_contract_encode( $again['manifest'] ), 'Two generations differ.' );
};

$tests['manifest_records_version_and_no_machine_or_time_specific_values'] = static function () use ( $xfacets_hc_root, $xfacets_hc_result ): void {
	$manifest = $xfacets_hc_result['manifest'];
	$encoded  = xfacets_hook_contract_encode( $manifest );

	xfacets_same( XFACETS_HOOK_CONTRACT_SCHEMA, $manifest['schema'], 'The schema version is missing.' );
	xfacets_same(
		xfacets_hook_contract_plugin_version( array( 'xfacets.php' => (string) file_get_contents( $xfacets_hc_root . '/xfacets.php' ) ) ),
		$manifest['plugin']['version'],
		'The manifest does not record the plugin header version.'
	);
	xfacets_not_contains( $xfacets_hc_root, $encoded, 'The manifest contains this checkout\'s absolute path.' );
	xfacets_same( 0, preg_match( '/"(\/|[A-Za-z]:\\\\)/', $encoded ), 'The manifest contains an absolute path.' );
	xfacets_same( 0, preg_match( '/generated_at|timestamp|"commit": "[0-9a-f]{40}"/', $encoded ), 'The manifest contains a timestamp or a full commit reference.' );
};

$tests['classifications_are_explicit_and_consistent'] = static function () use ( $xfacets_hc_result ): void {
	foreach ( $xfacets_hc_result['manifest']['hooks'] as $hook ) {
		xfacets_true( xfacets_hook_contract_is_owned( $hook['name'] ), $hook['name'] . ' is not an owned name.' );
		xfacets_true( in_array( $hook['stability'], XFACETS_HOOK_CONTRACT_STABILITY, true ), $hook['name'] . ' has no stability.' );

		$active = array_filter( $hook['sites'], static fn( array $s ): bool => $s['active'] );
		xfacets_same( 'legacy' === $hook['stability'], empty( $active ), $hook['name'] . ': legacy and inactive must coincide.' );
		xfacets_true( null !== $hook['since'], $hook['name'] . ' has no explicit @since (a version or Unknown).' );
	}

	foreach ( $xfacets_hc_result['manifest']['third_party_invocations'] as $call ) {
		xfacets_false( xfacets_hook_contract_is_owned( $call['name'] ), $call['name'] . ' is owned but listed as third-party.' );
	}
};

$tests['dynamic_traffic_guard_names_are_declared_at_their_shared_sites'] = static function () use ( $xfacets_hc_result ): void {
	$dynamic = array();
	foreach ( $xfacets_hc_result['manifest']['hooks'] as $hook ) {
		if ( isset( $hook['dynamic'] ) ) {
			$dynamic[ $hook['name'] ] = $hook['sites'][0]['file'] . ' ' . $hook['sites'][0]['symbol'];
		}
	}
	ksort( $dynamic );

	$guard = 'includes/controllers/class-xfacets-rest-traffic-guard.php XFacets_REST_Traffic_Guard::';
	xfacets_same(
		array(
			'xfacets_facet_usage_events_circuit_breaker' => $guard . 'get_circuit_policy',
			'xfacets_facet_usage_events_rate_limit'      => $guard . 'consume_request_budget',
			'xfacets_mcp_circuit_breaker'                => $guard . 'get_circuit_policy',
			'xfacets_mcp_rate_limit'                     => $guard . 'consume_request_budget',
			'xfacets_search_products_circuit_breaker'    => $guard . 'get_circuit_policy',
			'xfacets_search_products_rate_limit'         => $guard . 'consume_request_budget',
			'xfacets_search_suggest_circuit_breaker'     => $guard . 'get_circuit_policy',
			'xfacets_search_suggest_rate_limit'          => $guard . 'consume_request_budget',
		),
		$dynamic,
		'The traffic-guard names do not resolve to their shared emission sites.'
	);
};

$tests['inherited_wc_data_families_are_compatibility_notes'] = static function () use ( $xfacets_hc_result ): void {
	$types = array_values( array_unique( array_column( $xfacets_hc_result['manifest']['inherited'], 'object_type' ) ) );
	sort( $types );

	xfacets_same( array( 'xfacets_facet', 'xfacets_filter_form' ), $types, 'An XFacets WC_Data model has no compatibility notes.' );

	$names = array_column( $xfacets_hc_result['manifest']['hooks'], 'name' );
	xfacets_same( array(), preg_grep( '/^woocommerce_/', $names ), 'An inherited WooCommerce name was listed as an XFacets hook.' );
};

$tests['compat_flags_review_reproductions_against_the_committed_manifest'] = static function () use ( $xfacets_hc_result ): void {
	$baseline = $xfacets_hc_result['manifest'];
	xfacets_same( array(), xfacets_hook_contract_compat( $baseline, $baseline ), 'The committed manifest is not compatible with itself.' );

	// Review reproduction: dropping the second argument behind a @deprecated tag.
	$shrunk = $baseline;
	foreach ( $shrunk['hooks'] as &$hook ) {
		if ( 'xfacets_allowed_meta_keys' === $hook['name'] ) {
			array_pop( $hook['params'] );
			$hook['deprecated'] = '0.1.18 Fixture.';
		}
	}
	unset( $hook );
	xfacets_same(
		array( 'xfacets_allowed_meta_keys lost parameters (2 → 1).' ),
		xfacets_hook_contract_compat( $baseline, $shrunk ),
		'@deprecated still bypasses the argument contract.'
	);

	// Review reproduction: deleting every browser contract.
	$no_browser            = $baseline;
	$no_browser['browser'] = array();
	$expected              = array();
	foreach ( $baseline['browser'] as $event ) {
		if ( in_array( $event['stability'], array( 'public', 'advanced' ), true ) ) {
			$expected[] = 'Browser ' . $event['name'] . ' was removed.';
		}
	}
	sort( $expected, SORT_STRING );
	xfacets_true( ! empty( $expected ), 'The committed manifest has no public browser contract to protect.' );
	xfacets_same( $expected, xfacets_hook_contract_compat( $baseline, $no_browser ), 'Removing the browser contracts was not reported.' );
};

$tests['cli_check_passes_on_this_checkout'] = static function (): void {
	list( $code, $output ) = xfacets_hc_cli( array( 'check' ) );

	xfacets_same( 0, $code, "check failed:\n" . $output );
};

$tests['cli_check_fails_on_drift_and_generate_refuses_invalid_contracts'] = static function (): void {
	$root = sys_get_temp_dir() . '/xfacets-hook-manifest-' . bin2hex( random_bytes( 6 ) );
	mkdir( $root . '/includes', 0777, true );
	file_put_contents( $root . '/xfacets.php', "<?php\n/**\n * Plugin Name: Fixture\n * Version: 1.2.3\n */\n" );
	$doc = "/**\n * Filters a fixture.\n *\n * @since Unknown\n * @xfacets-stability public\n * @xfacets-backend none\n * @xfacets-surface page\n *\n * @param int \$a Value.\n * @return int Value.\n */\n";
	file_put_contents( $root . '/includes/a.php', "<?php\n{$doc}\$x = apply_filters( 'xfacets_fixture', 1 );\n" );

	try {
		list( $code ) = xfacets_hc_cli( array( 'generate', '--root=' . $root ) );
		xfacets_same( 0, $code, 'generate failed on a valid fixture.' );
		list( $code ) = xfacets_hc_cli( array( 'check', '--root=' . $root ) );
		xfacets_same( 0, $code, 'check failed right after generate.' );

		// A changed signature with an updated contract, but a stale hooks.json.
		file_put_contents( $root . '/includes/a.php', "<?php\n" . str_replace( ' * @return', " * @param int \$b Second.\n * @return", $doc ) . "\$x = apply_filters( 'xfacets_fixture', 1, 2 );\n" );
		list( $code, $output ) = xfacets_hc_cli( array( 'check', '--root=' . $root ) );
		xfacets_same( 1, $code, 'check passed with a stale hooks.json.' );
		xfacets_contains( 'DRIFT hooks: xfacets_fixture params changed.', $output, 'The drift was not named.' );

		// An undocumented hook: generate must not write.
		$before = (string) file_get_contents( $root . '/hooks.json' );
		file_put_contents( $root . '/includes/b.php', "<?php\ndo_action( 'xfacets_undocumented' );\n" );
		list( $code, $output ) = xfacets_hc_cli( array( 'generate', '--root=' . $root ) );
		xfacets_same( 1, $code, 'generate succeeded with an undocumented hook.' );
		xfacets_contains( '[missing-contract] includes/b.php:2', $output, 'The missing contract was not named.' );
		xfacets_same( $before, (string) file_get_contents( $root . '/hooks.json' ), 'generate wrote hooks.json despite contract errors.' );

		// Review reproduction: compat against a valid, empty previous release manifest must not
		// call a tree with an undocumented hook compatible.
		file_put_contents( $root . '/previous.json', json_encode( array( 'schema' => XFACETS_HOOK_CONTRACT_SCHEMA, 'plugin' => array( 'slug' => 'xfacets', 'version' => '1.2.2' ), 'hooks' => array(), 'browser' => array() ) ) );
		list( $code, $output ) = xfacets_hc_cli( array( 'compat', $root . '/previous.json', '--root=' . $root ) );
		xfacets_same( 1, $code, "compat accepted a tree with contract errors:\n" . $output );
		xfacets_not_contains( 'Compatible', $output, 'compat called a tree with contract errors compatible.' );
		xfacets_contains( 'INCOMPATIBLE The current source has', $output, 'compat did not name the contract errors as the reason.' );

		list( $code, $output ) = xfacets_hc_cli( array( 'provenance', '--root=' . $root ) );
		xfacets_same( 1, $code, 'provenance ran on a tree with contract errors.' );

		// A valid tree whose only hook is new since that release still needs a release @since.
		unlink( $root . '/includes/b.php' );
		list( $code, $output ) = xfacets_hc_cli( array( 'compat', $root . '/previous.json', '--root=' . $root ) );
		xfacets_same( 1, $code, 'A new hook with @since Unknown passed release compatibility.' );
		xfacets_contains( 'xfacets_fixture is new since 1.2.2 and needs @since with its release version (found: Unknown).', $output, 'The Unknown @since was not named.' );

		file_put_contents( $root . '/previous.json', '{"schema": 1, "hooks": []}' );
		list( $code, $output ) = xfacets_hc_cli( array( 'compat', $root . '/previous.json', '--root=' . $root ) );
		xfacets_same( 1, $code, 'A malformed previous manifest was accepted.' );
		xfacets_contains( 'The previous manifest is invalid:', $output, 'The malformed previous manifest was not named.' );
	} finally {
		foreach ( array( 'includes/a.php', 'includes/b.php', 'hooks.json', 'xfacets.php', 'previous.json' ) as $file ) {
			if ( is_file( $root . '/' . $file ) ) {
				unlink( $root . '/' . $file );
			}
		}
		rmdir( $root . '/includes' );
		rmdir( $root );
	}
};

xfacets_run( $tests, 'hook contract manifest tests' );

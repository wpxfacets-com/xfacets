<?php
/**
 * Focused tests for the public REST product-search surface: who may force the WordPress engine,
 * and whether the two public routes actually defend themselves independently.
 *
 * Run with: php tests/test-rest-search-contract.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );

	$GLOBALS['xfacets_test_caps']       = array();
	$GLOBALS['xfacets_test_transients'] = array();
	$GLOBALS['xfacets_test_filters']    = array();

	class WP_Error {
		public $code;
		public $data;

		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code = $code;
			$this->data = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_data() {
			return $this->data;
		}
	}

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}

	function current_user_can( $capability ) {
		return ! empty( $GLOBALS['xfacets_test_caps'][ $capability ] );
	}

	function apply_filters( $hook, $value, ...$args ) {
		if ( isset( $GLOBALS['xfacets_test_filters'][ $hook ] ) ) {
			return call_user_func( $GLOBALS['xfacets_test_filters'][ $hook ], $value, ...$args );
		}

		return $value;
	}

	function wp_using_ext_object_cache() {
		return false;
	}

	function wp_salt( $scheme = 'auth' ) {
		return 'xfacets-test-salt';
	}

	function get_transient( $key ) {
		if ( ! isset( $GLOBALS['xfacets_test_transients'][ $key ] ) ) {
			return false;
		}

		return $GLOBALS['xfacets_test_transients'][ $key ]['value'];
	}

	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['xfacets_test_transients'][ $key ] = array( 'value' => $value, 'ttl' => $ttl );

		return true;
	}

	function delete_transient( $key ) {
		unset( $GLOBALS['xfacets_test_transients'][ $key ] );

		return true;
	}

	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
}

namespace XFacets\Tests\Rest {

	use RuntimeException;
	use Throwable;
	use XFacets_REST_Traffic_Guard;

	require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-rest-traffic-guard.php';

	function assert_same( $expected, $actual, string $message ): void {
		if ( $expected !== $actual ) {
			throw new RuntimeException(
				$message . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')'
			);
		}
	}

	function assert_true( $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	function reset_state(): void {
		$GLOBALS['xfacets_test_caps']       = array();
		$GLOBALS['xfacets_test_transients'] = array();
		$GLOBALS['xfacets_test_filters']    = array();
		$_REQUEST                           = array();
		$_SERVER['REMOTE_ADDR']             = '203.0.113.10';
	}

	function guard( string $group, array $rate = array(), array $circuit = array() ): XFacets_REST_Traffic_Guard {
		return new XFacets_REST_Traffic_Guard(
			$group,
			$group . '_circuit',
			$group . '_rate_limit',
			$group . '_circuit_breaker',
			$rate,
			$circuit
		);
	}

	$tests = array();

	// <editor-fold desc="force-wp authorization">

	$tests['force_wp_is_ignored_for_a_visitor'] = static function (): void {
		reset_state();

		require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-page-facets.php';

		$_REQUEST['force-wp'] = '1';

		// Before this gate, any anonymous visitor could append `force-wp=1` on a `nopriv`
		// endpoint and swap one Elasticsearch call for the product query, a COUNT(DISTINCT),
		// and one aggregation query per facet.
		assert_same(
			false,
			\XFacets\Models\XFacets_Page_Facets::request_forces_wordpress_engine(),
			'an anonymous visitor was allowed to force the SQL engine'
		);
	};

	$tests['force_wp_is_ignored_without_the_capability'] = static function (): void {
		reset_state();

		$_REQUEST['force-wp']                            = '1';
		$GLOBALS['xfacets_test_caps']['read']            = true;
		$GLOBALS['xfacets_test_caps']['edit_posts']      = true;

		assert_same(
			false,
			\XFacets\Models\XFacets_Page_Facets::request_forces_wordpress_engine(),
			'a logged-in user without manage_woocommerce forced the SQL engine'
		);
	};

	$tests['force_wp_is_honoured_for_a_shop_manager'] = static function (): void {
		reset_state();

		$_REQUEST['force-wp']                              = '1';
		$GLOBALS['xfacets_test_caps']['manage_woocommerce'] = true;

		assert_same(
			true,
			\XFacets\Models\XFacets_Page_Facets::request_forces_wordpress_engine(),
			'a shop manager could not force the SQL engine'
		);
	};

	$tests['force_wp_absent_means_absent'] = static function (): void {
		reset_state();

		$GLOBALS['xfacets_test_caps']['manage_woocommerce'] = true;

		assert_same(
			false,
			\XFacets\Models\XFacets_Page_Facets::request_forces_wordpress_engine(),
			'the engine was forced without the parameter'
		);
	};

	// </editor-fold>

	// <editor-fold desc="traffic guard">

	$tests['rate_limit_refuses_past_the_budget_and_reports_retry_after'] = static function (): void {
		reset_state();

		$guard = guard( 'xfacets_search_products', array( 'limit' => 3, 'window' => 60 ) );

		for ( $i = 0; $i < 3; $i++ ) {
			assert_same( true, $guard->consume_request_budget( null ), 'request ' . $i . ' should be allowed' );
		}

		$refused = $guard->consume_request_budget( null );

		assert_true( \is_wp_error( $refused ), 'the budget was never exhausted' );
		assert_same( 'xfacets_rate_limited', $refused->get_error_code(), 'wrong error code' );
		assert_true( ( $refused->get_error_data()['retry_after'] ?? 0 ) > 0, 'no retry_after hint' );
	};

	$tests['the_two_public_routes_do_not_share_a_budget'] = static function (): void {
		// Autosuggest fires on every keystroke, facet navigation on every click. One shared
		// counter would have to be tuned for the noisier route and would be useless for the other.
		reset_state();

		$suggest = guard( 'xfacets_search_suggest', array( 'limit' => 1, 'window' => 60 ) );
		$search  = guard( 'xfacets_search_products', array( 'limit' => 1, 'window' => 60 ) );

		assert_same( true, $suggest->consume_request_budget( null ), 'first suggest call refused' );
		assert_true( \is_wp_error( $suggest->consume_request_budget( null ) ), 'suggest budget not enforced' );

		assert_same(
			true,
			$search->consume_request_budget( null ),
			'exhausting the autosuggest budget also blocked product search'
		);
	};

	$tests['rate_bucket_ignores_forwarded_headers'] = static function (): void {
		// A spoofable header must not be able to mint a fresh budget.
		reset_state();

		$guard = guard( 'xfacets_search_products', array( 'limit' => 1, 'window' => 60 ) );

		assert_same( true, $guard->consume_request_budget( null ), 'first call refused' );

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
		$_SERVER['HTTP_CLIENT_IP']       = '198.51.100.8';

		assert_true(
			\is_wp_error( $guard->consume_request_budget( null ) ),
			'a forwarded header was allowed to reset the budget'
		);

		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP'] );
	};

	$tests['circuit_opens_after_repeated_failures_and_closes_on_success'] = static function (): void {
		reset_state();

		$guard = guard( 'xfacets_search_products', array(), array( 'failures' => 2, 'cooldown' => 30, 'slow_seconds' => 2.5 ) );

		assert_same( 0, $guard->get_circuit_retry_after(), 'the circuit started open' );

		$guard->record_circuit_failure();
		assert_same( 0, $guard->get_circuit_retry_after(), 'the circuit opened after a single failure' );

		$guard->record_circuit_failure();
		assert_true( $guard->get_circuit_retry_after() > 0, 'the circuit never opened' );

		$guard->reset_circuit();
		assert_same( 0, $guard->get_circuit_retry_after(), 'the circuit did not recover' );
	};

	$tests['a_slow_success_counts_against_the_circuit'] = static function (): void {
		// An Elasticsearch node answering in three seconds is failing the storefront just as
		// surely as one refusing the connection.
		reset_state();

		$guard = guard( 'xfacets_search_products', array(), array( 'failures' => 1, 'cooldown' => 30, 'slow_seconds' => 2.5 ) );

		$guard->record_timing( 0.4 );
		assert_same( 0, $guard->get_circuit_retry_after(), 'a fast response opened the circuit' );

		$guard->record_timing( 3.0 );
		assert_true( $guard->get_circuit_retry_after() > 0, 'a slow response did not count as a failure' );
	};

	$tests['policies_stay_within_sane_bounds'] = static function (): void {
		// A filter is a place for tuning, not for disabling the protection entirely.
		reset_state();

		$GLOBALS['xfacets_test_filters']['xfacets_search_products_circuit_breaker'] = static function () {
			return array( 'failures' => 9999, 'cooldown' => 99999, 'slow_seconds' => 9999 );
		};

		$policy = guard( 'xfacets_search_products' )->get_circuit_policy();

		assert_same( 10, $policy['failures'], 'failure ceiling not clamped' );
		assert_same( 300, $policy['cooldown'], 'cooldown ceiling not clamped' );
		assert_same( 10.0, $policy['slow_seconds'], 'slow threshold not clamped' );
	};

	// </editor-fold>

	$failures = 0;

	foreach ( $tests as $name => $test ) {
		try {
			$test();
			echo 'PASS ' . $name . PHP_EOL;
		} catch ( Throwable $e ) {
			$failures++;
			echo 'FAIL ' . $name . ': ' . $e->getMessage() . PHP_EOL;
		}
	}

	if ( $failures > 0 ) {
		echo $failures . ' test(s) failed.' . PHP_EOL;
		exit( 1 );
	}

	echo 'REST search contract tests passed.' . PHP_EOL;
}

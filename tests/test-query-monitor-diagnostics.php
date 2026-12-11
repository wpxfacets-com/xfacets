<?php
/**
 * Focused tests for the Query Monitor search diagnostics: authorization, redaction, event
 * shape and size limits.
 *
 * The sentinel credentials below are fabricated. Nothing in this file may be replaced with a
 * real host, user or password — a fixture is exactly the kind of file that gets pasted into a
 * ticket without thinking.
 *
 * Run with: php tests/test-query-monitor-diagnostics.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	const XFACETS_SENTINEL_USER = 'xfacets_sentinel_user';
	const XFACETS_SENTINEL_PASS = 'xfacets_sentinel_pass';
	const XFACETS_SENTINEL_COOKIE = 'xfacets_sentinel_cookie';
	const XFACETS_SENTINEL_NONCE = 'xfacets_sentinel_nonce';
	const XFACETS_SENTINEL_SOURCE = 'xfacets_sentinel_source_row';
	const XFACETS_SENTINEL_DSL = 'xfacets_sentinel_dsl_clause';

	$GLOBALS['xfacets_test_can_view']    = true;
	$GLOBALS['xfacets_test_doing_ajax']  = false;

	function current_user_can( $capability ) {
		return 'view_query_monitor' === $capability && ! empty( $GLOBALS['xfacets_test_can_view'] );
	}

	function wp_doing_ajax() {
		return ! empty( $GLOBALS['xfacets_test_doing_ajax'] );
	}

	// <editor-fold desc="WordPress escaping and i18n stand-ins">
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function esc_attr( $text ) {
		return esc_html( $text );
	}

	function esc_url( $url ) {
		return (string) $url;
	}

	function __( $text, $domain = null ) {
		return $text;
	}

	function esc_html__( $text, $domain = null ) {
		return esc_html( $text );
	}

	function _n( $single, $plural, $number, $domain = null ) {
		return 1 === $number ? $single : $plural;
	}

	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals );
	}

	function wp_print_inline_script_tag( $data, $attributes = array() ) {
		$attrs = '';
		foreach ( $attributes as $name => $value ) {
			$attrs .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		echo '<script' . $attrs . '>' . $data . '</script>';
	}

	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}

	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}

	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		return true;
	}
	// </editor-fold>
}

namespace XFacets\Tests {

	use XFacets\Debug\XFacets_Search_Diagnostic_Event;
	use XFacets\Debug\XFacets_Search_Diagnostics;
	use RuntimeException;
	use Throwable;

	require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostic-event.php';
	require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostics.php';
	require_once __DIR__ . '/lib/class-query-monitor-stubs.php';

	final class Assert {
		public static function true( $condition, string $message ): void {
			if ( ! $condition ) {
				throw new RuntimeException( $message );
			}
		}

		public static function same( $expected, $actual, string $message ): void {
			if ( $expected !== $actual ) {
				throw new RuntimeException(
					$message . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')'
				);
			}
		}

		public static function absent( string $needle, string $haystack, string $message ): void {
			if ( false !== strpos( $haystack, $needle ) ) {
				throw new RuntimeException( $message . ' — found "' . $needle . '"' );
			}
		}
	}

	/**
	 * Everything an authorized administrator can reach, flattened into one string. If a secret
	 * survives anywhere in the service it shows up here.
	 */
	function all_outputs( XFacets_Search_Diagnostics $diagnostics ): string {
		return var_export( $diagnostics->events(), true )
			. var_export( $diagnostics->summary(), true )
			. var_export( $diagnostics->headers_summary(), true )
			. var_export( $diagnostics->report( array( 'php' => PHP_VERSION ) ), true )
			. (string) json_encode( $diagnostics->report() );
	}

	function authorized(): XFacets_Search_Diagnostics {
		$diagnostics = new XFacets_Search_Diagnostics();
		$diagnostics->set_enabled( true );

		return $diagnostics;
	}

	/**
	 * A realistic Elasticsearch search, recorded through the public API with every sensitive
	 * value the old code used to keep pushed in alongside the legitimate ones.
	 */
	function record_hostile_search( XFacets_Search_Diagnostics $diagnostics ): string {
		$id = $diagnostics->new_id();

		$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search', 'force_wp' => false ) );

		$diagnostics->set_request_summary(
			$id,
			array(
				'page'         => 2,
				'limit'        => 24,
				'search_term'  => 'winter jacket',
				'facet_slugs'  => 'colour, size',
				// A caller that forgets itself and passes credentials must not be believed.
				'authorization' => 'Basic ' . base64_encode( XFACETS_SENTINEL_USER . ':' . XFACETS_SENTINEL_PASS ),
				'cookie'        => XFACETS_SENTINEL_COOKIE,
				'_wpnonce'      => XFACETS_SENTINEL_NONCE,
			),
			array( 'query' => array( 'match' => array( 'title' => 'winter jacket' ) ) )
		);

		$diagnostics->record_elasticsearch(
			$id,
			array(
				'url'               => 'https://' . XFACETS_SENTINEL_USER . ':' . XFACETS_SENTINEL_PASS
					. '@search.example.test:9200/products/_search?pretty=1',
				'method'            => 'POST',
				'duration_ms'       => 12.3456,
				'http_status'       => 200,
				'took_ms'           => 8.0,
				'timed_out'         => false,
				'hits_total'        => 123,
				'hits_relation'     => 'eq',
				'aggregation_count' => 4,
				'suggestion_count'  => 0,
				'body_bytes'        => 4096,
				// The historical raw HTTP transport shape, retained as a redaction fixture.
				'headers'           => array( 'Authorization' => 'Basic ' . base64_encode( XFACETS_SENTINEL_USER . ':' . XFACETS_SENTINEL_PASS ) ),
				'response'          => array( 'hits' => array( 'hits' => array( array( '_source' => XFACETS_SENTINEL_SOURCE ) ) ) ),
			)
		);

		return $id;
	}

	$tests = array();

	// <editor-fold desc="authorization">

	$tests['query_monitor_absent_disables_collection'] = static function (): void {
		Assert::true(
			! class_exists( '\QM_Collectors' ),
			'this test must run before the Query Monitor stub is declared'
		);

		$diagnostics = new XFacets_Search_Diagnostics();

		Assert::same( false, $diagnostics->is_enabled(), 'no Query Monitor means no collection' );

		$id = $diagnostics->new_id();
		$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search' ) );
		record_hostile_search( $diagnostics );

		Assert::same( array(), $diagnostics->events(), 'nothing may be collected without Query Monitor' );
		Assert::same( array(), $diagnostics->headers_summary(), 'no headers without Query Monitor' );
	};

	$tests['unauthorized_user_collects_nothing'] = static function (): void {
		// Query Monitor being active does not by itself authorize anyone.
		xfacets_declare_query_monitor_stubs();

		$GLOBALS['xfacets_test_can_view'] = false;

		$diagnostics = new XFacets_Search_Diagnostics();
		Assert::same( false, $diagnostics->is_enabled(), 'a user without view_query_monitor collects nothing' );

		record_hostile_search( $diagnostics );
		Assert::same( array(), $diagnostics->events(), 'unauthorized user produced events' );

		$GLOBALS['xfacets_test_can_view'] = true;

		$authorized = new XFacets_Search_Diagnostics();
		Assert::same( true, $authorized->is_enabled(), 'an authorized user with QM active collects' );
	};

	// </editor-fold>

	// <editor-fold desc="redaction">

	$tests['credentials_never_reach_any_output'] = static function (): void {
		$diagnostics = authorized();
		record_hostile_search( $diagnostics );

		Assert::same( 1, count( $diagnostics->events() ), 'the legitimate event should still be recorded' );

		$output = all_outputs( $diagnostics );

		Assert::absent( XFACETS_SENTINEL_USER, $output, 'Elasticsearch username leaked' );
		Assert::absent( XFACETS_SENTINEL_PASS, $output, 'Elasticsearch password leaked' );
		Assert::absent( XFACETS_SENTINEL_COOKIE, $output, 'cookie leaked' );
		Assert::absent( XFACETS_SENTINEL_NONCE, $output, 'nonce leaked' );
		Assert::absent( XFACETS_SENTINEL_SOURCE, $output, 'raw Elasticsearch response leaked' );
		Assert::absent( 'Authorization', $output, 'an Authorization key survived collection' );
		Assert::absent(
			base64_encode( XFACETS_SENTINEL_USER . ':' . XFACETS_SENTINEL_PASS ),
			$output,
			'base64 credentials leaked'
		);
	};

	$tests['url_userinfo_is_stripped_before_storage'] = static function (): void {
		$diagnostics = authorized();
		record_hostile_search( $diagnostics );

		$event = $diagnostics->events()[0];

		Assert::same( 'https://search.example.test:9200', $event['host'], 'host kept userinfo or query string' );
		Assert::same( '/products/_search', $event['endpoint'], 'endpoint kept the query string' );
	};

	$tests['wp_error_data_is_not_copied'] = static function (): void {
		// A raw HTTP client may pass the whole response as WP_Error data; the event
		// must take the message and nothing else.
		$event = XFacets_Search_Diagnostic_Event::create(
			array(
				'id'    => 'x1',
				'error' => array(
					'code'       => 401,
					'message'    => 'Unauthorized',
					'error_data' => array( 'headers' => array( 'Authorization' => XFACETS_SENTINEL_PASS ) ),
					'response'   => XFACETS_SENTINEL_SOURCE,
				),
			)
		);

		$dumped = var_export( $event->to_array(), true );

		Assert::absent( XFACETS_SENTINEL_PASS, $dumped, 'WP_Error data leaked into the event' );
		Assert::absent( XFACETS_SENTINEL_SOURCE, $dumped, 'raw response leaked through WP_Error data' );
		Assert::same( 'Unauthorized', $event->error['message'], 'the public message should survive' );
	};

	$tests['report_redacts_search_term_and_private_host'] = static function (): void {
		$diagnostics = authorized();
		record_hostile_search( $diagnostics );

		$report = $diagnostics->report( array( 'xfacets' => '1.0.0' ) );
		$dumped = var_export( $report, true );

		Assert::absent( 'winter jacket', $dumped, 'the search term must not leave in the report' );
		Assert::same( '[redacted]', $report['events'][0]['request_summary']['search_term'], 'search term not redacted' );
		Assert::true( ! isset( $report['events'][0]['request_body'] ), 'the query body must not be in the report' );

		// The panel keeps the real host; only the exported report masks it.
		Assert::same( 'winter jacket', $diagnostics->events()[0]['request_summary']['search_term'], 'panel lost the term' );
		Assert::same( 'https://private-host', $report['events'][0]['host'], 'an internal host was exported verbatim' );
	};

	$tests['private_host_detection'] = static function (): void {
		$cases = array(
			'https://search.example.test:9200' => 'https://private-host',
			'http://192.168.1.10:9200'         => 'http://private-host',
			'http://10.0.0.5'                  => 'http://private-host',
			'http://127.0.0.1:9200'            => 'http://private-host',
			'http://elasticsearch:9200'        => 'http://private-host',
			'https://es.internal'              => 'https://private-host',
			'https://search.acme.com'          => 'https://search.acme.com',
		);

		foreach ( $cases as $input => $expected ) {
			Assert::same( $expected, XFacets_Search_Diagnostics::mask_private_host( $input ), 'host masking for ' . $input );
		}
	};

	// </editor-fold>

	// <editor-fold desc="event semantics">

	$tests['deliberate_wordpress_mode_is_not_an_incident'] = static function (): void {
		foreach ( array( 'filter_mode_wordpress', 'force_wp' ) as $reason ) {
			$diagnostics = authorized();
			$id          = $diagnostics->new_id();

			$diagnostics->open( $id, array( 'filter_mode' => 'wp-query', 'force_wp' => 'force_wp' === $reason ) );
			$diagnostics->record_wordpress_fallback(
				$id,
				array( 'duration_ms' => 40.0, 'hits_total' => 12, 'sql' => 'SELECT DISTINCT p.id FROM wp_posts p', 'reason' => $reason )
			);

			$event = $diagnostics->events()[0];

			Assert::same( 'success', $event['status'], $reason . ' must not be shown as an incident' );
			Assert::same( $reason, $event['fallback_reason'], 'fallback reason not preserved' );
			Assert::same( false, $diagnostics->summary()['has_incident'], $reason . ' set the warning state' );
		}
	};

	$tests['elasticsearch_failures_are_incidents'] = static function (): void {
		$reasons = array( 'es_transport_error', 'es_http_error', 'es_payload_error' );

		foreach ( $reasons as $reason ) {
			$diagnostics = authorized();
			$id          = $diagnostics->new_id();

			$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search' ) );
			$diagnostics->record_elasticsearch(
				$id,
				array(
					'url'         => 'https://search.example.test/products/_search',
					'duration_ms' => 5.0,
					'http_status' => 'es_http_error' === $reason ? 503 : 0,
					'failure'     => $reason,
					'error'       => array( 'code' => $reason, 'message' => 'boom' ),
				)
			);
			$diagnostics->record_wordpress_fallback( $id, array( 'duration_ms' => 30.0, 'hits_total' => 3 ) );

			$events = $diagnostics->events();

			Assert::same( 'error', $events[0]['status'], $reason . ' should be an error' );
			// The fallback inherits the precise reason recorded by the transport layer, so the
			// panel reads as one story instead of two unrelated rows.
			Assert::same( $reason, $events[1]['fallback_reason'], 'fallback did not inherit the transport reason' );
			Assert::same( $events[0]['id'], $events[1]['id'], 'correlation id not shared' );
			Assert::same( true, $diagnostics->summary()['has_incident'], $reason . ' did not set the warning state' );
		}
	};

	$tests['zero_hits_is_a_success_not_a_payload_error'] = static function (): void {
		// The regression this refactor is most likely to introduce: an empty result set is a
		// perfectly valid answer and must not look like a broken response.
		$diagnostics = authorized();
		$id          = $diagnostics->new_id();

		$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search' ) );
		$diagnostics->record_elasticsearch(
			$id,
			array(
				'url'         => 'https://search.example.test/products/_search',
				'duration_ms' => 3.0,
				'http_status' => 200,
				'took_ms'     => 2.0,
				'hits_total'  => 0,
			)
		);

		$event = $diagnostics->events()[0];

		Assert::same( 'success', $event['status'], 'zero results was reported as a failure' );
		Assert::same( 'none', $event['fallback_reason'], 'zero results triggered a fallback reason' );
		Assert::same( false, $diagnostics->summary()['has_incident'], 'zero results set the warning state' );
	};

	$tests['timed_out_is_a_warning_not_an_error'] = static function (): void {
		$diagnostics = authorized();
		$id          = $diagnostics->new_id();

		$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search' ) );
		$diagnostics->record_elasticsearch(
			$id,
			array(
				'url'         => 'https://search.example.test/products/_search',
				'duration_ms' => 900.0,
				'http_status' => 200,
				'took_ms'     => 890.0,
				'timed_out'   => true,
				'hits_total'  => 40,
			)
		);

		Assert::same( 'warning', $diagnostics->events()[0]['status'], 'a partial result is a warning' );
	};

	// </editor-fold>

	// <editor-fold desc="timing">

	$tests['transport_overhead_never_goes_negative'] = static function (): void {
		$event = XFacets_Search_Diagnostic_Event::create(
			array( 'id' => 'x', 'duration_ms' => 5.0, 'elasticsearch_took_ms' => 9.0 )
		);

		Assert::same( 0.0, $event->transport_overhead_ms, 'overhead went negative when took exceeded duration' );
	};

	$tests['timing_precision_survives_both_ends_of_the_range'] = static function (): void {
		$fast = XFacets_Search_Diagnostic_Event::create( array( 'id' => 'x', 'duration_ms' => 0.4271 ) );
		$slow = XFacets_Search_Diagnostic_Event::create( array( 'id' => 'x', 'duration_ms' => 1523.47 ) );

		Assert::same( 0.43, $fast->duration_ms, 'sub-millisecond timing was truncated' );
		Assert::same( 1523.5, $slow->duration_ms, 'multi-second timing lost its magnitude' );
	};

	// </editor-fold>

	// <editor-fold desc="limits">

	$tests['elasticsearch_query_body_is_not_retained'] = static function (): void {
		// The standalone Query Debugger owns the exact body. Query Monitor keeps only its size,
		// so an oversized query is not retained and cannot reach any output.
		$diagnostics = authorized();
		$id          = $diagnostics->new_id();
		$body        = array(
			'size'  => 24,
			'query' => array( 'terms' => array( 'sku' => array_fill( 0, 20000, XFACETS_SENTINEL_DSL ) ) ),
		);

		$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search' ) );
		$diagnostics->set_request_summary( $id, array( 'page' => 1, 'limit' => 24 ), $body );
		$diagnostics->record_elasticsearch(
			$id,
			array( 'url' => 'https://search.example.test/products/_search', 'http_status' => 200, 'duration_ms' => 4.0, 'took_ms' => 3.0 )
		);

		$event = $diagnostics->events()[0];

		Assert::same( array(), $event['request_body'], 'the Elasticsearch body was kept on the event' );
		Assert::same( false, $event['truncated'], 'an event without a body cannot be truncated' );
		Assert::same(
			strlen( (string) json_encode( $body ) ),
			$event['request_summary']['request_body_bytes'] ?? null,
			'the body size is no longer reported'
		);
		Assert::same( 24, $event['request_summary']['limit'], 'the request summary was lost with the body' );
		Assert::absent( XFACETS_SENTINEL_DSL, all_outputs( $diagnostics ), 'the query body reached an output' );
		Assert::true(
			strlen( var_export( $diagnostics->events(), true ) ) < 8192,
			'the event is no longer bounded by its summary'
		);
	};

	$tests['event_cap_drops_the_oldest_events'] = static function (): void {
		$diagnostics = authorized();
		$overflow    = XFacets_Search_Diagnostics::MAX_EVENTS + 5;

		for ( $i = 0; $i < $overflow; $i++ ) {
			$id = $diagnostics->new_id();
			$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search' ) );
			$diagnostics->record_elasticsearch(
				$id,
				array( 'url' => 'https://search.example.test/products/_search', 'http_status' => 200, 'duration_ms' => 1.0 )
			);
		}

		$events  = $diagnostics->events();
		$summary = $diagnostics->summary();

		Assert::same( XFacets_Search_Diagnostics::MAX_EVENTS, count( $events ), 'the event cap was not enforced' );
		Assert::same( 5, $summary['dropped'], 'dropped events were not counted' );
		Assert::same( $overflow, $events[ count( $events ) - 1 ]['sequence'], 'the newest event was discarded' );
	};

	$tests['fallback_sql_is_kept_as_bounded_text_without_rows'] = static function (): void {
		$diagnostics = authorized();
		$id          = $diagnostics->new_id();

		$diagnostics->open( $id, array( 'filter_mode' => 'wp-query' ) );
		$diagnostics->record_wordpress_fallback(
			$id,
			array(
				'duration_ms'   => 51.2,
				'hits_total'    => 3,
				'rows_returned' => 3,
				'sql'           => 'SELECT DISTINCT p.id FROM wp_posts p WHERE ' . str_repeat( 'x', 20000 ),
				'reason'        => 'filter_mode_wordpress',
			)
		);

		$event = $diagnostics->events()[0];

		Assert::same( true, $event['truncated'], 'oversized SQL was not flagged' );
		Assert::true(
			strlen( $event['request_body']['sql'] ) <= XFacets_Search_Diagnostics::MAX_SQL_BYTES,
			'SQL text exceeded its budget'
		);
		Assert::same( 3, $event['response_summary']['rows_returned'], 'row count missing' );
		Assert::true( ! isset( $event['response_summary']['rows'] ), 'result rows were stored' );
	};

	// </editor-fold>

	// <editor-fold desc="rendered panel and headers">

	/**
	 * Load the Query Monitor integration against the stubs, with `$diagnostics` as the shared
	 * service the collector will read.
	 */
	function boot_panel( XFacets_Search_Diagnostics $diagnostics ): \XFacets\Controllers\QueryMonitorCollector {
		xfacets_declare_query_monitor_stubs();
		XFacets_Search_Diagnostics::set_instance( $diagnostics );

		require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-debug-controller.php';

		$collector = new \XFacets\Controllers\QueryMonitorCollector();
		$collector->process();

		return $collector;
	}

	$tests['rendered_panel_contains_no_secrets'] = static function (): void {
		$diagnostics = authorized();
		record_hostile_search( $diagnostics );

		$collector = boot_panel( $diagnostics );
		$html      = ( new \XFacets\Controllers\QueryMonitorOutput( $collector ) )->get_output();

		Assert::true( '' !== $html, 'the panel produced no markup at all' );

		Assert::absent( XFACETS_SENTINEL_USER, $html, 'username rendered into the panel' );
		Assert::absent( XFACETS_SENTINEL_PASS, $html, 'password rendered into the panel' );
		Assert::absent( XFACETS_SENTINEL_COOKIE, $html, 'cookie rendered into the panel' );
		Assert::absent( XFACETS_SENTINEL_NONCE, $html, 'nonce rendered into the panel' );
		Assert::absent( XFACETS_SENTINEL_SOURCE, $html, 'raw response rendered into the panel' );
		Assert::absent( 'Authorization', $html, 'an Authorization label survived into the panel' );

		// The old panel had dedicated "Headers" and "Query Result" sections.
		Assert::absent( 'Query Result', $html, 'the raw result section came back' );

		// Native disclosure widgets, not a class we would have to style from outside the
		// shadow DOM Query Monitor 4 puts this panel in.
		Assert::true( false !== strpos( $html, '<details>' ), 'panel does not use native details/summary' );
		Assert::absent( 'd-none', $html, 'panel still depends on the removed debug stylesheet' );
		Assert::absent( 'dashicons', $html, 'panel still depends on Dashicons' );
	};

	$tests['empty_panel_still_emits_a_container'] = static function (): void {
		// An empty string means Query Monitor never creates #qm-xfacets-container and the
		// React panel renders "Panel not found: xfacets" instead of our empty state.
		$diagnostics = authorized();
		$collector   = boot_panel( $diagnostics );
		$html        = ( new \XFacets\Controllers\QueryMonitorOutput( $collector ) )->get_output();

		Assert::true( '' !== trim( $html ), 'an empty request produced no markup' );
		Assert::true(
			false !== strpos( $html, 'No XFacets search requests' ),
			'the empty state message is missing'
		);
	};

	$tests['ajax_headers_are_compact_and_safe'] = static function (): void {
		$diagnostics = authorized();
		record_hostile_search( $diagnostics );

		$collector = boot_panel( $diagnostics );

		$GLOBALS['xfacets_test_headers'] = array();
		( new \XFacets\Controllers\QueryMonitorHeadersOutput( $collector ) )->output();

		$headers = $GLOBALS['xfacets_test_headers'];
		$dumped  = var_export( $headers, true );

		Assert::same( 'elasticsearch', $headers['X-QM-xfacets-Engine'] ?? null, 'engine header missing' );
		Assert::same( 'success', $headers['X-QM-xfacets-Status'] ?? null, 'status header missing' );
		Assert::same( 'none', $headers['X-QM-xfacets-Fallback'] ?? null, 'fallback header missing' );
		Assert::true( isset( $headers['X-QM-xfacets-Duration-Ms'] ), 'duration header missing' );
		Assert::true( isset( $headers['X-QM-xfacets-ES-Took-Ms'] ), 'ES took header missing' );
		Assert::true( isset( $headers['X-QM-xfacets-Correlation-Id'] ), 'correlation id header missing' );

		Assert::absent( XFACETS_SENTINEL_USER, $dumped, 'credentials in response headers' );
		Assert::absent( XFACETS_SENTINEL_PASS, $dumped, 'credentials in response headers' );
		Assert::absent( 'winter jacket', $dumped, 'search term in response headers' );
		Assert::absent( 'example.test', $dumped, 'hostname in response headers' );
		Assert::absent( 'match', $dumped, 'query body in response headers' );

		foreach ( $headers as $name => $value ) {
			Assert::true( is_scalar( $value ), $name . ' is not a scalar header value' );
			Assert::true( strlen( (string) $value ) <= 64, $name . ' is too long for a response header' );
		}
	};

	// </editor-fold>

	// Reduced panel, support report and request channels.

	/**
	 * One Elasticsearch search through the public API, optionally carrying a query body.
	 */
	function record_search( XFacets_Search_Diagnostics $diagnostics, array $fields, array $body = array() ): string {
		$id = $diagnostics->new_id();

		$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search' ) );
		$diagnostics->set_request_summary( $id, array( 'page' => 1, 'limit' => 24, 'search_term' => 'winter jacket' ), $body );
		$diagnostics->record_elasticsearch( $id, $fields + array( 'url' => 'https://search.example.test/products/_search' ) );

		return $id;
	}

	/**
	 * A request with two successful searches and one that failed over to SQL: the shape every
	 * request-wide figure has to add up across.
	 *
	 * @return string Correlation id of the failed search.
	 */
	function record_mixed_request( XFacets_Search_Diagnostics $diagnostics ): string {
		record_search(
			$diagnostics,
			array( 'http_status' => 200, 'duration_ms' => 12.0, 'took_ms' => 8.0, 'hits_total' => 40 ),
			array( 'query' => array( 'match' => array( 'title' => XFACETS_SENTINEL_DSL ) ) )
		);
		record_search( $diagnostics, array( 'http_status' => 200, 'duration_ms' => 20.0, 'took_ms' => 15.0, 'hits_total' => 7 ) );

		$failed = record_search(
			$diagnostics,
			array(
				'http_status' => 503,
				'duration_ms' => 5.0,
				'failure'     => 'es_http_error',
				'error'       => array( 'code' => 503, 'message' => 'Service Unavailable' ),
			)
		);
		$diagnostics->record_wordpress_fallback(
			$failed,
			array(
				'duration_ms'   => 30.0,
				'hits_total'    => 3,
				'rows_returned' => 3,
				'sql'           => 'SELECT DISTINCT p.id FROM wp_posts p WHERE p.post_type = \'product\' LIMIT 24',
			)
		);

		return $failed;
	}

	/**
	 * @return array{html: string, menu: array}
	 */
	function render_panel( XFacets_Search_Diagnostics $diagnostics ): array {
		$output = new \XFacets\Controllers\QueryMonitorOutput( boot_panel( $diagnostics ) );
		$menu   = $output->admin_menu( array() );

		return array(
			'html' => $output->get_output(),
			'menu' => $menu['qm-xfacets'] ?? array(),
		);
	}

	/**
	 * @return array<string, scalar>
	 */
	function emitted_headers( XFacets_Search_Diagnostics $diagnostics ): array {
		$collector = boot_panel( $diagnostics );

		$GLOBALS['xfacets_test_headers'] = array();
		( new \XFacets\Controllers\QueryMonitorHeadersOutput( $collector ) )->output();

		return $GLOBALS['xfacets_test_headers'];
	}

	$tests['panel_keeps_request_wide_counts_timings_and_incidents'] = static function (): void {
		$diagnostics = authorized();
		record_mixed_request( $diagnostics );

		$summary = $diagnostics->summary();

		Assert::same( 4, $summary['total'], 'every search operation of the request counts' );
		Assert::same( 3, $summary['elasticsearch'], 'Elasticsearch searches miscounted' );
		Assert::same( 1, $summary['wordpress_fallback'], 'WordPress fallbacks miscounted' );
		Assert::same( 2, $summary['errors'], 'the failed search and its fallback are both incidents' );
		Assert::same( 67.0, $summary['total_duration_ms'], 'blocking time is not the sum of the request' );
		Assert::same( 23.0, $summary['elasticsearch_took_ms'], 'Elasticsearch processing is not the sum of "took"' );
		Assert::same( 9.0, $summary['transport_overhead_ms'], 'a failure without "took" changed the overhead' );

		$panel = render_panel( $diagnostics );
		$html  = $panel['html'];

		Assert::true( false !== strpos( $html, '<td>67.00 ms</td>' ), 'total blocking time is not shown' );
		Assert::true( false !== strpos( $html, '<td>23.00 ms</td>' ), 'Elasticsearch processing time is not shown' );
		Assert::true( false !== strpos( $html, '<td>9.00 ms</td>' ), 'approximate transport overhead is not shown' );
		Assert::true(
			false !== strpos( $html, esc_html( \XFacets\Controllers\QueryMonitorOutput::fallback_label( 'es_http_error' ) ) ),
			'the fallback reason is not shown'
		);
		Assert::true( false !== strpos( $html, 'Service Unavailable' ), 'the Elasticsearch error is not shown' );
		Assert::true( false !== strpos( $html, 'wp_posts' ), 'the fallback SQL is not shown to the administrator' );
		Assert::absent( XFACETS_SENTINEL_DSL, $html, 'the panel still shows the Elasticsearch query body' );

		Assert::true( false !== strpos( (string) ( $panel['menu']['title'] ?? '' ), '(4)' ), 'menu count is not request-wide' );
		Assert::same( 'qm-error', $panel['menu']['meta']['classname'] ?? null, 'an incident did not flag the menu' );
	};

	$tests['deliberate_wordpress_request_shows_sql_evidence_without_alarm'] = static function (): void {
		$diagnostics = authorized();
		$id          = $diagnostics->new_id();

		$diagnostics->open( $id, array( 'filter_mode' => 'wp-query' ) );
		$diagnostics->record_wordpress_fallback(
			$id,
			array(
				'duration_ms'   => 51.2,
				'hits_total'    => 3,
				'rows_returned' => 3,
				'sql'           => 'SELECT DISTINCT p.id FROM wp_posts p WHERE ' . str_repeat( 'Q9', 10000 ),
				'reason'        => 'filter_mode_wordpress',
			)
		);

		$panel = render_panel( $diagnostics );
		$html  = $panel['html'];

		Assert::true( false !== strpos( $html, 'SELECT DISTINCT p.id FROM wp_posts p WHERE Q9' ), 'the fallback SQL is not shown' );
		Assert::true(
			2 * substr_count( $html, 'Q9' ) <= XFacets_Search_Diagnostics::MAX_SQL_BYTES,
			'the panel shows more SQL than the diagnostics keep'
		);
		Assert::true(
			false !== strpos( $html, esc_html( \XFacets\Controllers\QueryMonitorOutput::fallback_label( 'filter_mode_wordpress' ) ) ),
			'the deliberate fallback reason is not shown'
		);
		Assert::true( false !== strpos( $html, '<td>51.20 ms</td>' ), 'the fallback blocking time is not shown' );
		Assert::true( ! isset( $panel['menu']['meta']['classname'] ), 'a deliberate WordPress request flagged the menu' );
	};

	$tests['support_report_keeps_performance_and_incident_context_only'] = static function (): void {
		$diagnostics = authorized();
		$failed      = record_mixed_request( $diagnostics );

		$report = $diagnostics->report( array( 'xfacets' => '1.0.0', 'nested' => array( 'x' => 1 ) ) );
		$json   = (string) json_encode( $report );

		Assert::same( $diagnostics->summary(), $report['summary'], 'the report lost the request-wide figures' );
		Assert::same( 4, count( $report['events'] ), 'the report dropped search operations' );
		Assert::same( array( 'xfacets' => '1.0.0' ), $report['versions'], 'non-scalar version data reached the report' );

		foreach ( $report['events'] as $row ) {
			Assert::true( ! array_key_exists( 'request_body', $row ), 'a query body or SQL text reached the report' );
			Assert::same( '[redacted]', $row['request_summary']['search_term'] ?? null, 'search term not redacted' );
		}

		foreach ( array( 0, 1, 2 ) as $index ) {
			Assert::same( 'https://private-host', $report['events'][ $index ]['host'], 'an internal host was exported' );
		}

		$first = $report['events'][0];
		Assert::same( 12.0, $first['duration_ms'], 'per-search blocking time missing from the report' );
		Assert::same( 8.0, $first['elasticsearch_took_ms'], 'per-search Elasticsearch time missing from the report' );
		Assert::same( 4.0, $first['transport_overhead_ms'], 'per-search overhead missing from the report' );

		$fallback = $report['events'][3];
		Assert::same( $failed, $fallback['id'], 'the fallback lost its correlation id' );
		Assert::same( 'es_http_error', $fallback['fallback_reason'], 'the fallback reason is missing' );
		Assert::same( 'error', $fallback['status'], 'the fallback is not reported as an incident' );
		Assert::same( 3, $fallback['response_summary']['rows_returned'] ?? null, 'fallback row count missing' );
		Assert::same( 'Service Unavailable', $report['events'][2]['error']['message'] ?? null, 'error message missing' );

		Assert::absent( XFACETS_SENTINEL_DSL, $json, 'the query body reached the report' );
		Assert::absent( 'wp_posts', $json, 'fallback SQL reached the report' );
		Assert::absent( 'winter jacket', $json, 'the search term reached the report' );
	};

	$tests['copied_report_is_the_sanitized_report_and_stays_inert'] = static function (): void {
		$diagnostics = authorized();
		$id          = $diagnostics->new_id();
		$hostile     = '</script><img src=x onerror=alert(1)>';

		$diagnostics->open( $id, array( 'filter_mode' => 'elastic-search' ) );
		$diagnostics->set_request_summary( $id, array( 'facet_slugs' => $hostile, 'search_term' => $hostile ) );
		$diagnostics->record_elasticsearch(
			$id,
			array( 'url' => 'https://search.example.test/products/_search', 'http_status' => 200, 'duration_ms' => 2.0 )
		);

		$collector = boot_panel( $diagnostics );
		$html      = ( new \XFacets\Controllers\QueryMonitorOutput( $collector ) )->get_output();

		Assert::absent( '<img', $html, 'request data was rendered as markup' );
		Assert::true(
			1 === preg_match( '#<script type="application/json" id="xfacets-qm-report">(.*?)</script>#s', $html, $match ),
			'the copied report payload is missing'
		);
		Assert::same(
			json_decode( (string) json_encode( $collector->get_report() ), true ),
			json_decode( $match[1], true ),
			'the copied payload is not the sanitized report'
		);
	};

	$tests['unauthorized_or_anonymous_user_gets_no_panel_data_or_headers'] = static function (): void {
		xfacets_declare_query_monitor_stubs();

		$GLOBALS['xfacets_test_can_view'] = false;

		try {
			$diagnostics = new XFacets_Search_Diagnostics();
			$failed      = record_mixed_request( $diagnostics );
			$diagnostics->record_wordpress_fallback( $failed, array( 'sql' => 'SELECT 1 FROM wp_posts' ) );

			$panel   = render_panel( $diagnostics );
			$headers = emitted_headers( $diagnostics );
		} finally {
			$GLOBALS['xfacets_test_can_view'] = true;
		}

		Assert::true( false !== strpos( $panel['html'], 'No XFacets search requests' ), 'an unauthorized request was rendered' );
		Assert::absent( 'winter jacket', $panel['html'], 'request data rendered for an unauthorized user' );
		Assert::absent( 'wp_posts', $panel['html'], 'SQL rendered for an unauthorized user' );
		Assert::true( ! isset( $panel['menu']['meta']['classname'] ), 'an unauthorized request flagged the menu' );
		Assert::same( array(), $headers, 'diagnostic headers were sent to an unauthorized user' );
	};

	$tests['query_monitor_never_enables_or_authorizes_the_query_debugger'] = static function (): void {
		require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-query-debugger.php';

		// An authorized Query Monitor user with the panel loaded is not a debugger request.
		\XFacets_Query_Debugger::set_gate( null );
		$diagnostics = authorized();
		record_mixed_request( $diagnostics );
		render_panel( $diagnostics );
		emitted_headers( $diagnostics );

		Assert::same( false, \XFacets_Query_Debugger::enabled(), 'Query Monitor enabled the Query Debugger' );

		// And an enabled debugger request does not authorize Query Monitor diagnostics.
		\XFacets_Query_Debugger::set_gate( static fn() => true );
		$GLOBALS['xfacets_test_can_view'] = false;

		try {
			Assert::same( false, ( new XFacets_Search_Diagnostics() )->is_enabled(), 'the debugger gate authorized Query Monitor' );
		} finally {
			$GLOBALS['xfacets_test_can_view'] = true;
			\XFacets_Query_Debugger::set_gate( null );
		}
	};

	$tests['ajax_headers_tell_the_failed_over_story_without_sql'] = static function (): void {
		$GLOBALS['xfacets_test_doing_ajax'] = true;

		try {
			$diagnostics = authorized();
			$failed      = record_search(
				$diagnostics,
				array( 'http_status' => 0, 'duration_ms' => 5.0, 'failure' => 'es_transport_error', 'error' => array( 'code' => 'http_request_failed', 'message' => 'timeout' ) )
			);
			$diagnostics->record_wordpress_fallback(
				$failed,
				array( 'duration_ms' => 30.0, 'hits_total' => 3, 'sql' => 'SELECT DISTINCT p.id FROM wp_posts p' )
			);

			$headers = emitted_headers( $diagnostics );
			$events  = $diagnostics->events();
		} finally {
			$GLOBALS['xfacets_test_doing_ajax'] = false;
		}

		Assert::same( 'ajax', $events[0]['channel'], 'an AJAX search was not attributed to the AJAX channel' );
		Assert::same( 'wordpress', $headers['X-QM-xfacets-Engine'] ?? null, 'the header does not name the engine that served' );
		Assert::same( 'error', $headers['X-QM-xfacets-Status'] ?? null, 'a failed-over search does not read as an incident' );
		Assert::same( 'es_transport_error', $headers['X-QM-xfacets-Fallback'] ?? null, 'the fallback reason header is wrong' );
		Assert::same( 35.0, $headers['X-QM-xfacets-Duration-Ms'] ?? null, 'blocking time header is not request-wide' );
		Assert::same( $failed, $headers['X-QM-xfacets-Correlation-Id'] ?? null, 'correlation id header is wrong' );

		$dumped = var_export( $headers, true );
		Assert::absent( 'wp_posts', $dumped, 'SQL in response headers' );
		Assert::absent( 'timeout', $dumped, 'raw error text in response headers' );
	};

	// Must stay last: REST_REQUEST cannot be undefined for the tests after it.
	$tests['rest_headers_are_compact_and_safe'] = static function (): void {
		define( 'REST_REQUEST', true );

		$diagnostics = authorized();
		record_search(
			$diagnostics,
			array( 'http_status' => 200, 'duration_ms' => 9.0, 'took_ms' => 6.0, 'hits_total' => 2 ),
			array( 'query' => array( 'match' => array( 'title' => XFACETS_SENTINEL_DSL ) ) )
		);

		$headers = emitted_headers( $diagnostics );

		Assert::same( 'rest', $diagnostics->events()[0]['channel'], 'a REST search was not attributed to the REST channel' );
		Assert::same( 'elasticsearch', $headers['X-QM-xfacets-Engine'] ?? null, 'engine header missing' );
		Assert::same( 6.0, $headers['X-QM-xfacets-ES-Took-Ms'] ?? null, 'Elasticsearch took header missing' );

		$dumped = var_export( $headers, true );
		Assert::absent( XFACETS_SENTINEL_DSL, $dumped, 'query body in REST response headers' );
		Assert::absent( 'winter jacket', $dumped, 'search term in REST response headers' );
		Assert::absent( 'example.test', $dumped, 'hostname in REST response headers' );
	};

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

	echo 'Query Monitor diagnostics tests passed.' . PHP_EOL;
}

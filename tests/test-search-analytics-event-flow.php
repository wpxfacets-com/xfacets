<?php
/**
 * Focused Phase C tests for marker, semantic query, origin and deferred recording contracts.
 *
 * Run with: php tests/test-search-analytics-event-flow.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['xfacets_test_options']      = array();
	$GLOBALS['xfacets_test_transients']   = array();
	$GLOBALS['xfacets_test_filters']      = array();
	$GLOBALS['xfacets_test_capabilities'] = array();

	class WP_Error {
		private string $code;
		private string $message;

		public function __construct( $code = '', $message = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}

	function __( $text, $domain = null ) { return $text; }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function wp_unslash( $value ) { return stripslashes( (string) $value ); }
	function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function determine_locale() { return 'en_US'; }
	function get_locale() { return 'en_US'; }
	function current_user_can( $capability ) { return ! empty( $GLOBALS['xfacets_test_capabilities'][ $capability ] ); }
	function absint( $value ) { return abs( (int) $value ); }
	function wp_salt( $scheme = 'auth' ) { return 'event-flow-test-salt'; }
	function wp_using_ext_object_cache() { return false; }
	function get_transient( $key ) { return $GLOBALS['xfacets_test_transients'][ $key ] ?? false; }
	function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['xfacets_test_transients'][ $key ] = $value; return true; }

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['xfacets_test_options'] )
			? $GLOBALS['xfacets_test_options'][ $name ]
			: $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['xfacets_test_options'][ $name ] = $value;
		return true;
	}

	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['xfacets_test_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}

	class XFacets_Search_Config_Repository {
		public function get_search_bar_fields() {
			return array( array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5.0, 'match' => 'text' ) );
		}
		public function canonicalize_fields( $fields ) { return $fields; }
	}

	class XFacets_Search_Field_Registry {
		const MATCH_TEXT = 'text';
		const MATCH_EXACT = 'exact';
		public static function normalize_strict_value( $value ) { return strtolower( trim( (string) $value ) ); }
		public function to_es_fields( $fields ) { return array( 'post_title^5' ); }
	}
}

namespace XFacets\Enums {
	class XFacets_Enum_Facet_Type {
		const SEARCH = 'search';
	}
}

namespace XFacets\Indexables {
	interface XFacets_Abstract_Query_Builder {}

	trait XFacets_Has_Index_Name {
		public function get_index_name() { return 'xfs-516-slot-1-products'; }
	}
}

namespace XFacets\Indexables\Builders {
	class XFacets_Facet_Builder_Registry {
		public static function resolve( $facet ) {
			return 'search' === $facet->get_type() ? null : new \XFacets_Test_Facet_Builder();
		}
	}
}

namespace {

	use XFacets\Indexables\XFacets_Product_Query_Builder;
	use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
	use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

	require_once dirname( __DIR__ ) . '/includes/search/xfacets-search-bar-language.php';
	require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
	require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-index-slot-datastore.php';
	require_once __DIR__ . '/lib/class-xfacets-test-index-slot-wpdb.php';
	// The assignment is read through the authoritative SQL barrier; bridge it to this file's option stubs.
	$GLOBALS['wpdb'] = new XFacets_Test_Index_Slot_Wpdb( null, true );
	require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
	require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-candidate.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-delta.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-normalizer.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-scrubber.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-state.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-policy.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-budget.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-dispatcher.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-recorder.php';
	require_once dirname( __DIR__ ) . '/includes/search-analytics/class-xfacets-search-analytics-runtime.php';
	require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-query-builder.php';

	final class XFacets_Test_Facet {
		public array $selected_values;
		public array $selected_values_excluded;
		private string $slug;
		private string $type;

		public function __construct( string $slug, string $type, array $selected = array(), array $excluded = array() ) {
			$this->slug                     = $slug;
			$this->type                     = $type;
			$this->selected_values          = $selected;
			$this->selected_values_excluded = $excluded;
		}

		public function get_slug() { return $this->slug; }
		public function get_type() { return $this->type; }
	}

	final class XFacets_Test_Facet_Builder {
		public function build_es_filter( $facet ) { return array( 'terms' => array( $facet->get_slug() => $facet->selected_values ) ); }
		public function build_es_filter_excluded( $facet ) { return array( 'terms' => array( $facet->get_slug() => $facet->selected_values_excluded ) ); }
		public function get_es_agg_field( $facet ) { return $facet->get_slug(); }
	}

	final class XFacets_Test_Gateway_Analytics_Adapter {
		public array $deltas = array();

		public function commit( XFacets_Search_Analytics_Delta $delta ) {
			$this->deltas[] = $delta;
			return array( 'result' => 'created' );
		}
	}

	final class XFacets_Test_Failing_Gateway_Analytics_Adapter {
		public int $calls = 0;

		public function commit( XFacets_Search_Analytics_Delta $delta ) {
			++$this->calls;

			return new WP_Error( 'xfacets_gateway_timeout', 'Synthetic timeout without query data.' );
		}
	}

	function xfacets_event_fail( string $message ): void { throw new RuntimeException( $message ); }
	function xfacets_event_true( $condition, string $message ): void { if ( ! $condition ) xfacets_event_fail( $message ); }
	function xfacets_event_same( $expected, $actual, string $message ): void {
		if ( $expected !== $actual ) {
			xfacets_event_fail( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) );
		}
	}

	function xfacets_event_enable(): void {
		$GLOBALS['xfacets_test_options'] = array(
			XFacets_Search_Analytics_State::OPTION_NAME => array_merge(
				XFacets_Search_Analytics_State::defaults(),
				array( 'enabled' => true, 'notice_version' => XFacets_Search_Analytics_State::NOTICE_VERSION )
			),
			\XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME => array(
				'schema_version'      => 1,
				'assignment_revision' => 2,
				'cache_server_id'     => 516,
				'slot'                => 1,
				'role'                => 'main',
				'label'               => 'Main',
				'product_index'       => 'xfs-516-slot-1-products',
				'analytics_index'     => 'xfs-516-slot-1-products-search-analytics-v1',
				'analytics_eligible'  => true,
				'requires_full_sync'  => false,
				'index_mode'           => 'language_partitions_v1',
				'committed_manifest_revision' => null,
			),
		);
		$GLOBALS['xfacets_test_transients']   = array();
		$GLOBALS['xfacets_test_filters']      = array(
			'xfacets_search_analytics_visitor_consent' => array(
				static fn() => true,
			),
		);
		$GLOBALS['xfacets_test_capabilities'] = array();
		$_SERVER['REMOTE_ADDR']               = '192.0.2.10';
	}

	function xfacets_event_runtime( ?object $gateway_adapter = null ): array {
		$gateway_adapter = $gateway_adapter ?: new XFacets_Test_Gateway_Analytics_Adapter();
		$dispatcher = new XFacets_Search_Analytics_Dispatcher( static fn() => true, static fn() => 200, null, $gateway_adapter );
		$policy     = new XFacets_Search_Analytics_Policy();
		$recorder   = new XFacets_Search_Analytics_Recorder( $dispatcher, $policy );

		return array( new XFacets_Search_Analytics_Runtime( $recorder, $policy ), $dispatcher, $gateway_adapter );
	}

	function xfacets_event_response( XFacets_Search_Analytics_Candidate $candidate, int $final, ?int $scope ): XFacets_Cache_Server_Res {
		$response                                = new XFacets_Cache_Server_Res();
		$response->count                         = $final;
		$response->count_rel                     = 'eq';
		$response->managed_transport              = true;
		$response->product_transport              = 'gateway';
		$response->analytics_exact_total          = true;
		$response->analytics_keyword_scope_count  = $scope;
		$response->analytics_candidate            = $candidate;
		$response->analytics_product_index        = '';

		return $response;
	}

	$tests = array();

	$tests['only_a_valid_first_page_browser_marker_creates_a_candidate'] = static function (): void {
		xfacets_event_enable();
		list( $runtime ) = xfacets_event_runtime();

		$_REQUEST = array();
		xfacets_event_same( null, $runtime->candidate_from_request( 'boots', 1, 0 ), 'A missing marker became an event.' );

		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174000';
		xfacets_event_true( $runtime->candidate_from_request( 'boots', 1, 0 ) instanceof XFacets_Search_Analytics_Candidate, 'A valid commit was rejected.' );
		xfacets_event_same( null, $runtime->candidate_from_request( 'boots', 2, 20 ), 'Pagination became an event.' );
		xfacets_event_same( null, $runtime->candidate_from_request( 'boots', 1, 0, true ), 'REST refinement became an event.' );
	};

	$tests['query_builder_adds_one_scope_aggregation_only_for_real_non_search_filters'] = static function (): void {
		xfacets_event_enable();
		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174001';
		list( $runtime ) = xfacets_event_runtime();
		$builder = new XFacets_Product_Query_Builder();

		$req                      = new XFacets_Cache_Server_Req();
		$req->search              = 'boots';
		$req->analytics_candidate = $runtime->candidate_from_request( 'boots', 1, 0 );
		$req->facets              = array( new XFacets_Test_Facet( 'brand', 'refinement_list', array( 'Acme' ) ) );
		$builder->map_facets_to_server_req( $req );
		$builder->map_aggs_for_server( $req );

		xfacets_event_same( true, $req->analytics_candidate->has_non_search_filters(), 'A real filter clause was not marked semantically.' );
		xfacets_event_same( true, $req->track_total_hits, 'Analytics did not request an exact total.' );
		xfacets_event_true( isset( $req->aggs[ XFacets_Cache_Server_Res::ANALYTICS_KEYWORD_SCOPE_AGG ] ), 'The keyword-scope aggregation is missing.' );
		$scope_filter = $req->aggs[ XFacets_Cache_Server_Res::ANALYTICS_KEYWORD_SCOPE_AGG ]['filter']['bool'];
		xfacets_event_same( 1, count( $scope_filter['must'] ), 'The scope lost the catalog status predicate.' );
		xfacets_event_same( 1, count( $scope_filter['must_not'] ), 'The scope lost the catalog visibility predicate.' );

		$plain                      = new XFacets_Cache_Server_Req();
		$plain->search              = 'boots';
		$plain->analytics_candidate = $runtime->candidate_from_request( 'boots', 1, 0 );
		$builder->map_facets_to_server_req( $plain );
		$builder->map_aggs_for_server( $plain );
		xfacets_event_same( true, $plain->track_total_hits, 'An unfiltered marked commit still needs an exact total.' );
		xfacets_event_true( ! isset( $plain->aggs[ XFacets_Cache_Server_Res::ANALYTICS_KEYWORD_SCOPE_AGG ] ), 'An unfiltered query added a redundant scope aggregation.' );
	};

	$tests['managed_true_zero_and_filtered_zero_defer_distinct_deltas'] = static function (): void {
		xfacets_event_enable();
		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174002';
		list( $runtime, $dispatcher, $gateway ) = xfacets_event_runtime();
		$candidate = $runtime->candidate_from_request( 'winter boots', 1, 0 );
		$runtime->record_response( xfacets_event_response( $candidate, 0, null ) );
		$dispatcher->flush();
		xfacets_event_same( 1, count( $gateway->deltas ), 'A managed true zero did not produce exactly one commit.' );
		xfacets_event_same( 1, $gateway->deltas[0]->document()['zero_result_count'], 'True zero classification drifted.' );
		xfacets_event_same( 0, $gateway->deltas[0]->document()['filtered_zero_result_count'], 'True zero became a filtered zero.' );

		xfacets_event_enable();
		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174003';
		list( $runtime, $dispatcher, $gateway ) = xfacets_event_runtime();
		$candidate = $runtime->candidate_from_request( 'winter boots', 1, 0 )->with_facet_context( true, false );
		$runtime->record_response( xfacets_event_response( $candidate, 0, 7 ) );
		$dispatcher->flush();
		xfacets_event_same( 0, $gateway->deltas[0]->document()['zero_result_count'], 'Filtered zero became a true zero.' );
		xfacets_event_same( 1, $gateway->deltas[0]->document()['filtered_zero_result_count'], 'Filtered zero classification drifted.' );
	};

	$tests['fallback_inexact_and_missing_scope_results_produce_no_write'] = static function (): void {
		xfacets_event_enable();
		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174004';
		list( $runtime, $dispatcher, $gateway ) = xfacets_event_runtime();
		$candidate = $runtime->candidate_from_request( 'boots', 1, 0 );

		$fallback = xfacets_event_response( $candidate, 0, null );
		$fallback->managed_transport = false;
		$runtime->record_response( $fallback );

		$inexact = xfacets_event_response( $candidate, 0, null );
		$inexact->analytics_exact_total = false;
		$runtime->record_response( $inexact );

		$filtered = xfacets_event_response( $candidate->with_facet_context( true, false ), 0, null );
		xfacets_event_true( is_wp_error( $runtime->record_response( $filtered ) ), 'A missing scope aggregation was guessed.' );
		$dispatcher->flush();
		xfacets_event_same( 0, count( $gateway->deltas ), 'An ineligible result contacted analytics storage.' );
	};

	$tests['gateway_results_commit_semantically_without_a_physical_index_or_direct_writer'] = static function (): void {
		xfacets_event_enable();
		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174005';
		$gateway = new XFacets_Test_Gateway_Analytics_Adapter();
		list( $runtime, $dispatcher ) = xfacets_event_runtime( $gateway );
		$candidate = $runtime->candidate_from_request( 'winter boots', 1, 0 );
		$response  = xfacets_event_response( $candidate, 0, null );
		$response->product_transport       = 'gateway';
		$response->analytics_product_index = '';

		$runtime->record_response( $response );
		$dispatcher->flush();

		xfacets_event_same( 1, count( $gateway->deltas ), 'A valid gateway result did not produce one semantic commit.' );
		xfacets_event_same( 1, $gateway->deltas[0]->document()['zero_result_count'], 'The gateway path changed result classification.' );
	};

	$tests['rejected_pii_never_reaches_gateway_or_query_free_storage'] = static function (): void {
		xfacets_event_enable();
		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174006';
		list( $runtime, $dispatcher, $gateway ) = xfacets_event_runtime();
		$candidate = $runtime->candidate_from_request( 'private@example.test', 1, 0 );

		xfacets_event_true( $candidate instanceof XFacets_Search_Analytics_Candidate, 'The query-free request gate rejected the fixture before the scrubber could be tested.' );
		$result = $runtime->record_response( xfacets_event_response( $candidate, 0, null ) );
		xfacets_event_true( is_wp_error( $result ), 'The integrated recorder accepted an email-shaped query.' );
		xfacets_event_same( 'xfacets_search_analytics_rejected_email', $result->get_error_code(), 'The integrated recorder returned the wrong rejection.' );
		xfacets_event_same( true, $dispatcher->flush(), 'A rejected query left a pending analytics write.' );
		xfacets_event_same( 0, count( $gateway->deltas ), 'A rejected query reached the gateway adapter.' );

		$stored = var_export( array( $GLOBALS['xfacets_test_options'], $GLOBALS['xfacets_test_transients'] ), true );
		xfacets_event_true( false === strpos( $stored, 'private@example.test' ), 'A rejected query leaked into local query-free state.' );
	};

	$tests['query_free_budget_drops_only_the_excess_analytics_write'] = static function (): void {
		xfacets_event_enable();
		$GLOBALS['xfacets_test_filters']['xfacets_search_analytics_budget_policy'] = array(
			static fn() => array(
				'caller_limit'      => 1,
				'caller_window'     => 60,
				'daily_write_limit' => 100,
			),
		);

		$gateway    = new XFacets_Test_Gateway_Analytics_Adapter();
		$dispatcher = new XFacets_Search_Analytics_Dispatcher(
			static fn() => true,
			static fn() => 200,
			new XFacets_Search_Analytics_Budget(),
			$gateway
		);
		$policy   = new XFacets_Search_Analytics_Policy();
		$recorder = new XFacets_Search_Analytics_Recorder( $dispatcher, $policy );
		$runtime  = new XFacets_Search_Analytics_Runtime( $recorder, $policy );

		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174007';
		$first = $runtime->candidate_from_request( 'winter boots', 1, 0 );
		xfacets_event_same( true, $runtime->record_response( xfacets_event_response( $first, 0, null ) ), 'The first analytics write was not deferred.' );
		xfacets_event_true( is_array( $dispatcher->flush() ), 'The first analytics write did not reach the gateway.' );

		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174008';
		$second = $runtime->candidate_from_request( 'running shoes', 1, 0 );
		$result = $runtime->record_response( xfacets_event_response( $second, 0, null ) );
		xfacets_event_true( is_wp_error( $result ), 'The exhausted caller budget accepted an excess analytics write.' );
		xfacets_event_same( 'xfacets_search_analytics_caller_budget_exhausted', $result->get_error_code(), 'The excess write returned the wrong budget error.' );
		xfacets_event_same( 1, count( $gateway->deltas ), 'Budget exhaustion changed or duplicated the accepted gateway write.' );
		xfacets_event_same( true, $dispatcher->flush(), 'Budget exhaustion left a pending analytics write.' );
	};

	$tests['analytics_delivery_failures_do_not_mutate_the_functional_search_result'] = static function (): void {
		xfacets_event_enable();
		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174009';
		$gateway    = new XFacets_Test_Failing_Gateway_Analytics_Adapter();
		$dispatcher = new XFacets_Search_Analytics_Dispatcher(
			static fn() => true,
			static fn() => 200,
			null,
			$gateway
		);
		$policy   = new XFacets_Search_Analytics_Policy();
		$recorder = new XFacets_Search_Analytics_Recorder( $dispatcher, $policy );
		$runtime  = new XFacets_Search_Analytics_Runtime( $recorder, $policy );
		$candidate = $runtime->candidate_from_request( 'winter boots', 1, 0 );
		$response  = xfacets_event_response( $candidate, 7, null );
		$before    = array( $response->count, $response->count_rel, $response->managed_transport, $response->product_transport );

		xfacets_event_same( true, $runtime->record_response( $response ), 'A valid product response could not defer Analytics.' );
		$failure = $dispatcher->flush();
		xfacets_event_true( is_wp_error( $failure ), 'The synthetic gateway timeout was not surfaced to the isolated dispatcher.' );
		xfacets_event_same( 'xfacets_gateway_timeout', $failure->get_error_code(), 'The isolated gateway failure changed identity.' );
		xfacets_event_same( 1, $gateway->calls, 'The deferred Analytics write was not attempted exactly once.' );
		xfacets_event_same( $before, array( $response->count, $response->count_rel, $response->managed_transport, $response->product_transport ), 'An Analytics timeout mutated the functional product result.' );

		xfacets_event_enable();
		$_REQUEST[ XFacets_Search_Analytics_Candidate::MARKER_PARAM ] = '123e4567-e89b-42d3-a456-426614174010';
		$dropped_gateway = new XFacets_Test_Gateway_Analytics_Adapter();
		$dropped_dispatcher = new XFacets_Search_Analytics_Dispatcher(
			static fn() => true,
			static fn() => 503,
			null,
			$dropped_gateway
		);
		$dropped_policy   = new XFacets_Search_Analytics_Policy();
		$dropped_recorder = new XFacets_Search_Analytics_Recorder( $dropped_dispatcher, $dropped_policy );
		$dropped_runtime  = new XFacets_Search_Analytics_Runtime( $dropped_recorder, $dropped_policy );
		$dropped_candidate = $dropped_runtime->candidate_from_request( 'running shoes', 1, 0 );

		xfacets_event_same( true, $dropped_runtime->record_response( xfacets_event_response( $dropped_candidate, 4, null ) ), 'A valid response could not defer the 5xx-drop fixture.' );
		$dropped = $dropped_dispatcher->flush();
		xfacets_event_true( is_wp_error( $dropped ), 'A functional 5xx did not drop its pending Analytics write.' );
		xfacets_event_same( 'xfacets_search_analytics_response_failed', $dropped->get_error_code(), 'The functional 5xx returned the wrong Analytics drop reason.' );
		xfacets_event_same( 0, count( $dropped_gateway->deltas ), 'A functional 5xx reached the Analytics gateway.' );
	};

	$tests['browser_and_server_sources_keep_marker_out_of_refinement_and_public_aggregations'] = static function (): void {
		$root      = dirname( __DIR__ );
		$searchbar = file_get_contents( $root . '/assets/vue/src/apps/SearchBar.vue' );
		$api       = file_get_contents( $root . '/assets/vue/src/api.js' );
		$page      = file_get_contents( $root . '/includes/controllers/class-xfacets-search-page-controller.php' );
		$rest      = file_get_contents( $root . '/includes/controllers/class-xfacets-rest-search-controller.php' );
		$adapter   = file_get_contents( $root . '/includes/gateway/class-xfacets-gateway-product-adapter.php' );
		$builder   = file_get_contents( $root . '/includes/indexables/class-xfacets-product-query-builder.php' );

		xfacets_event_true( str_contains( $searchbar, "v4 as uuidv4" ) && str_contains( $searchbar, '@submit.prevent="onSubmit"' ), 'Vue does not create the marker at an explicit commit.' );
		xfacets_event_true( str_contains( $searchbar, "url.searchParams.set( 'xfacets_search_event', eventId )" ), 'Committed navigation omits the marker.' );
		xfacets_event_true( ! str_contains( $api, 'xfacets_search_event' ), 'REST refinement propagates the marker.' );
		xfacets_event_true( str_contains( $page, 'history.replaceState' ) && str_contains( $page, 'searchParams.delete' ), 'The initial URL does not consume the marker.' );
		xfacets_event_true( str_contains( $rest, "array( 'analytics_rest_request' => true )" ), 'REST does not fail closed explicitly.' );
		xfacets_event_true(
			str_contains( $adapter, 'analytics_keyword_scope_count = $scope[' )
			&& str_contains( $adapter, 'unset( $response->aggregations[' ),
			'The reserved keyword-scope aggregation is not isolated from public facet data.'
		);
		xfacets_event_same( 1, substr_count( $builder, 'product_transport->search(' ), 'Classification added a second managed search.' );
		xfacets_event_same( 0, substr_count( $builder, 'cache_server->query(' ), 'The query builder still contains a direct Elasticsearch search.' );
	};

	$tests['search_analytics_policy_honors_wp_consent_api_and_visitor_consent_filter'] = static function (): void {
		xfacets_event_true( ! XFacets_Search_Analytics_Policy::integration_allows( false, null ), 'Without WP Consent API installed, integration_allows must fail closed.' );
		xfacets_event_true( XFacets_Search_Analytics_Policy::integration_allows( true, true ), 'Granted WP Consent API statistics consent must be allowed.' );
		xfacets_event_true( ! XFacets_Search_Analytics_Policy::integration_allows( true, false ), 'Denied WP Consent API statistics consent must be refused.' );
		xfacets_event_true( ! XFacets_Search_Analytics_Policy::integration_allows( true, null ), 'Null WP Consent API statistics answer must be refused.' );

		xfacets_event_enable();
		$policy    = new XFacets_Search_Analytics_Policy();
		$candidate = new XFacets_Search_Analytics_Candidate( 'boots', 'en_US', '550e8400-e29b-41d4-a716-446655440099', 1, 0 );

		// Without WP Consent API and without an explicit opt-in filter, recording must fail closed.
		$GLOBALS['xfacets_test_filters'] = array();
		$default_refused = $policy->check( $candidate );
		xfacets_event_true( is_wp_error( $default_refused ), 'Policy must fail closed when WP Consent API is absent and no consent filter grants consent.' );
		xfacets_event_same( 'xfacets_search_analytics_no_consent', $default_refused->get_error_code(), 'Fail-closed consent returned the wrong error code.' );

		// Non-boolean truthy filter values must still fail closed.
		$GLOBALS['xfacets_test_filters']['xfacets_search_analytics_visitor_consent'] = array(
			static fn() => '1',
		);
		$truthy_refused = $policy->check( $candidate );
		xfacets_event_true( is_wp_error( $truthy_refused ), 'Non-boolean truthy visitor consent filter must fail closed.' );
		xfacets_event_same( 'xfacets_search_analytics_no_consent', $truthy_refused->get_error_code(), 'Non-boolean consent returned the wrong error code.' );

		// Explicit false must refuse.
		$GLOBALS['xfacets_test_filters']['xfacets_search_analytics_visitor_consent'] = array(
			static fn() => false,
		);
		$refused = $policy->check( $candidate );
		xfacets_event_true( is_wp_error( $refused ), 'Visitor consent veto did not block recording.' );
		xfacets_event_same( 'xfacets_search_analytics_no_consent', $refused->get_error_code(), 'Visitor consent veto returned the wrong error code.' );

		// Explicit strict true grants consent.
		$GLOBALS['xfacets_test_filters']['xfacets_search_analytics_visitor_consent'] = array(
			static fn() => true,
		);
		xfacets_event_same( true, $policy->check( $candidate ), 'Policy did not allow recording when visitor consent filter returned strict true.' );
	};

	$failures = 0;
	foreach ( $tests as $name => $test ) {
		try {
			$test();
			echo "PASS {$name}\n";
		} catch ( Throwable $error ) {
			++$failures;
			echo "FAIL {$name}: {$error->getMessage()}\n";
		}
	}

	echo sprintf( "%d tests, %d failures\n", count( $tests ), $failures );
	exit( $failures > 0 ? 1 : 0 );
}

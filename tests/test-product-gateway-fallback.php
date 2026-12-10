<?php
/** Focused product-datastore fallback checks for gateway search failures. */

declare(strict_types=1);

namespace {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	final class WP_Error {
		private string $code;
		private string $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
		public function add_data( $data ) { $this->data = $data; }
	}

	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

	final class XFacets_Admin_Settings {
		public static function get_settings(): array {
			return array( 'general' => array( 'product' => array( 'filter_mode' => 'elastic-search' ) ) );
		}
	}

	final class XFacets_Test_Fallback_Query_Builder {
		public $result;
		public int $queries = 0;
		public function map_facets_to_server_req( $request ) { return $request; }
		public function map_aggs_for_server( $request ) { return $request; }
		public function query( $request, $diagnostic_id = null ) { ++$this->queries; $request->submitted_search_attempted = ! empty( $GLOBALS['xfacets_submitted_attempted'] ); return $this->result; }
		public function get_index_name(): string { return 'physical-index-must-not-reach-gateway-analytics'; }
	}

	$GLOBALS['xfacets_fallback_builder'] = new XFacets_Test_Fallback_Query_Builder();
	function xfacets_factory_create_query_builder( $type ) { return $GLOBALS['xfacets_fallback_builder']; }

	require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
	require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';

	final class XFacets_WP_Query {
		public static int $queries = 0;
		public static string $reason = '';
		public function query( $request, $diagnostic_id = null, $fallback_reason = 'none' ) {
			++self::$queries;
			self::$reason = (string) $fallback_reason;
			$response = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
			$response->count = 23;
			return $response;
		}
	}
}

namespace XFacets\Debug {
	final class XFacets_Search_Diagnostic_Event {
		const FALLBACK_NONE = 'none';
		const FALLBACK_FILTER_MODE = 'filter_mode_wordpress';
		const FALLBACK_FORCE_WP = 'force_wp';
		const FALLBACK_TRANSPORT_ERROR = 'es_transport_error';
		const FALLBACK_HTTP_ERROR = 'es_http_error';
		const FALLBACK_PAYLOAD_ERROR = 'es_payload_error';
	}

	final class XFacets_Search_Diagnostics {
		private static $instance;
		public static function instance() { return self::$instance ??= new self(); }
		public function new_id(): string { return 'test-search'; }
		public function open( $id, $context = array() ): void {}
		public function close( $id ): void {}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-facet-context.php';
	require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-products-datastore.php';

	function xfacets_fallback_assert( $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	$tests = array();

	$tests['explicit submitted errors never fall back to WordPress'] = static function (): void {
		foreach ( array( 'xfacets_submitted_listing_unsupported', 'xfacets_gateway_invalid_response', 'xfacets_gateway_fixture_refused' ) as $code ) {
			$GLOBALS['xfacets_submitted_attempted'] = true;
			$GLOBALS['xfacets_fallback_builder']->queries = 0;
			$error = new WP_Error( $code, 'Controlled refusal.' );
			$GLOBALS['xfacets_fallback_builder']->result = $error;
			XFacets_WP_Query::$queries = 0;
			$result = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req() );
			xfacets_fallback_assert( $result === $error, 'Submitted failure was replaced.' );
			xfacets_fallback_assert( 1 === $GLOBALS['xfacets_fallback_builder']->queries && 0 === XFacets_WP_Query::$queries, 'Submitted failure caused another query.' );
		}
		$GLOBALS['xfacets_submitted_attempted'] = false;
	};


	$tests['a reused request cannot carry a stale submitted attempt into ordinary fallback'] = static function (): void {
		$GLOBALS['xfacets_submitted_attempted'] = false;
		$GLOBALS['xfacets_fallback_builder']->result = new WP_Error( 'xfacets_gateway_transport_failed', 'offline' );
		XFacets_WP_Query::$queries = 0;
		$request = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$request->submitted_search_attempted = true;
		$result = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $request );
		xfacets_fallback_assert( ! is_wp_error( $result ) && 1 === XFacets_WP_Query::$queries, 'Stale marker disabled ordinary fallback.' );
	};

	$tests['non relevance intent cannot reenter submitted search after legacy normalization'] = static function (): void {
		$GLOBALS['xfacets_submitted_attempted'] = false;
		$GLOBALS['xfacets_fallback_builder']->result = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
		foreach ( array( 'price', 'popularity', 'rating', 'relevance-asc' ) as $sort ) {
			$request = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
			$request->sort = $sort; $request->submitted_search = 'global text';
			( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $request );
			xfacets_fallback_assert( null === $request->submitted_search, 'Non-relevance intent reentered semantic eligibility: ' . $sort );
		}
		foreach ( array( '', 'relevance', 'relevance-desc' ) as $sort ) {
			$request = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
			$request->sort = $sort; $request->submitted_search = 'global text';
			( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $request );
			xfacets_fallback_assert( 'global text' === $request->submitted_search, 'Default relevance lost the explicit marker.' );
		}
	};

	$tests['gateway transport failure falls back to WordPress'] = static function (): void {
		$GLOBALS['xfacets_fallback_builder']->queries = 0;
		$GLOBALS['xfacets_fallback_builder']->result  = new WP_Error( 'xfacets_gateway_transport_failed', 'offline' );
		XFacets_WP_Query::$queries = 0;
		$request = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();
		$result  = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $request );

		xfacets_fallback_assert( 1 === $GLOBALS['xfacets_fallback_builder']->queries, 'Gateway search was not attempted exactly once.' );
		xfacets_fallback_assert( 1 === XFacets_WP_Query::$queries && 23 === $result->count, 'WordPress fallback did not replace the gateway failure.' );
		xfacets_fallback_assert( 'es_transport_error' === XFacets_WP_Query::$reason, 'Gateway transport failure was misclassified.' );
	};

	$tests['gateway HTTP rejection falls back with the HTTP diagnostic reason'] = static function (): void {
		$GLOBALS['xfacets_fallback_builder']->result = new WP_Error( 'xfacets_gateway_request_failed', 'rejected', array( 'status' => 503 ) );
		XFacets_WP_Query::$queries = 0;
		$result = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req() );

		xfacets_fallback_assert( 1 === XFacets_WP_Query::$queries && 23 === $result->count, 'HTTP rejection did not fall back.' );
		xfacets_fallback_assert( 'es_http_error' === XFacets_WP_Query::$reason, 'Gateway HTTP rejection was misclassified.' );
	};

	$tests['invalid current catalogue language falls back to WordPress'] = static function (): void {
		$GLOBALS['xfacets_fallback_builder']->result = new WP_Error(
			'xfacets_invalid_current_catalog_language',
			'The current request does not resolve to one active catalogue language.'
		);
		XFacets_WP_Query::$queries = 0;
		$result = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req() );

		xfacets_fallback_assert( 1 === XFacets_WP_Query::$queries && 23 === $result->count, 'An invalid current catalogue language did not select the WordPress datastore.' );
		xfacets_fallback_assert( 'es_transport_error' === XFacets_WP_Query::$reason, 'The fail-closed language result did not retain an operational fallback reason.' );
	};

	$tests['gateway success never hands a physical index to analytics'] = static function (): void {
		$response                            = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
		$response->managed_transport          = true;
		$response->product_transport          = 'gateway';
		$response->analytics_product_index    = '';
		$GLOBALS['xfacets_fallback_builder']->result = $response;
		XFacets_WP_Query::$queries = 0;
		$result = ( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req() );

		xfacets_fallback_assert( 0 === XFacets_WP_Query::$queries, 'A valid gateway result fell back unexpectedly.' );
		xfacets_fallback_assert( '' === $result->analytics_product_index, 'Gateway search exposed a physical target to analytics.' );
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

	echo "Passed {$passed} gateway fallback tests.\n";
}

<?php
/**
 * Site MCP facet counts (XFT-229): `XFacets_Cache_Server_Req::$record_budget_log`. A storefront
 * request whose Query DSL exceeds the gateway budget is still recorded in the admin budget log by
 * default; a request that opts out (the MCP facet counts) falls back the same way without a row.
 */

declare(strict_types=1);

namespace {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
	}

	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

	final class XFacets_Admin_Settings {
		public static function get_settings(): array {
			return array( 'general' => array( 'product' => array( 'filter_mode' => 'elastic-search' ) ) );
		}
	}

	final class XFacets_Query_DSL_Budget {
		const ERROR_CODE = 'xfacets_query_dsl_budget_exceeded';
	}

	final class XFacets_Query_Budget_Log {
		public static array $records = array();
		public static function record( array $facets, array $data ): void { self::$records[] = $data; }
	}

	/** Refuses every body as over budget, the way the gateway client does before transport. */
	final class XF_Budget_Query_Builder {
		public function map_facets_to_server_req( $request ) { return $request; }
		public function map_aggs_for_server( $request ) { return $request; }
		public function query( $request, $diagnostic_id = null ) {
			return new WP_Error( XFacets_Query_DSL_Budget::ERROR_CODE, 'over budget', array( 'violation' => 'aggregations', 'metrics' => array(), 'limits' => array() ) );
		}
	}

	function xfacets_factory_create_query_builder( $type ) { return new XF_Budget_Query_Builder(); }

	require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
	require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';

	final class XFacets_WP_Query {
		public static array $reasons = array();
		public function query( $request, $diagnostic_id = null, $fallback_reason = 'none' ) {
			self::$reasons[] = (string) $fallback_reason;
			$response        = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
			$response->count = 4;
			return $response;
		}
	}
}

namespace XFacets\Debug {
	final class XFacets_Search_Diagnostics {
		private static $instance;
		public static function instance() { return self::$instance ??= new self(); }
		public function new_id(): string { return 'test-search'; }
		public function open( $id, $context = array() ): void {}
		public function close( $id ): void {}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-search-diagnostic-event.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-facet-context.php';
	require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-products-datastore.php';
	require_once __DIR__ . '/lib/assertions.php';

	use XFacets\Datastores\XFacets_Products_Datastore;
	use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;

	$tests = array();

	$tests['a storefront request refused by the budget is still recorded by default'] = static function (): void {
		XFacets_Query_Budget_Log::$records = array();
		XFacets_WP_Query::$reasons         = array();
		$request                           = new XFacets_Cache_Server_Req();
		xfacets_true( $request->record_budget_log, 'The default no longer records the budget log.' );
		$result = ( new XFacets_Products_Datastore() )->get_products( $request );
		xfacets_same( array( 1, array( 'query_budget' ), 'wordpress', 'query_budget', 4 ), array( count( XFacets_Query_Budget_Log::$records ), XFacets_WP_Query::$reasons, $result->search_engine, $result->search_fallback_reason, $result->count ), 'The storefront budget fallback changed.' );
	};

	$tests['a request that opts out falls back the same way without a log row'] = static function (): void {
		XFacets_Query_Budget_Log::$records = array();
		XFacets_WP_Query::$reasons         = array();
		$request                           = new XFacets_Cache_Server_Req();
		$request->record_budget_log        = false;
		$result = ( new XFacets_Products_Datastore() )->get_products( $request );
		xfacets_same( array( 0, array( 'query_budget' ), 'wordpress', 'query_budget' ), array( count( XFacets_Query_Budget_Log::$records ), XFacets_WP_Query::$reasons, $result->search_engine, $result->search_fallback_reason ), 'Opting out changed the fallback or still wrote a row.' );
	};

	xfacets_run( $tests, 'site MCP budget log opt-out' );
}

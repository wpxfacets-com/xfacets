<?php
/** Focused tests for the gateway-only product transport boundary. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	public function __construct( $code = '', $message = '' ) { $this->code = (string) $code; $this->message = (string) $message; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-product-transport-selector.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-indexable.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-indexable.php';

final class XFacets_Test_Selector_Client {
	public bool $enabled;
	public int $status_calls = 0;
	public int $flush_calls = 0;
	public int $suggestion_capability_calls = 0;
	public bool $suggestions = true;
	public $status;
	public function __construct( bool $enabled, $status = null ) {
		$this->enabled = $enabled;
		$this->status  = $status ?? array( 'products' => array( 'document_count' => 17 ) );
	}
	public function is_enabled(): bool { return $this->enabled; }
	public function suggestions_available(): bool { ++$this->suggestion_capability_calls; return $this->suggestions; }
	public function status() { ++$this->status_calls; return $this->status; }
	public function flush_entitlement(): void { ++$this->flush_calls; }
}

final class XFacets_Test_Selector_Adapter {
	public array $calls = array();
	public function start_sync() { $this->calls[] = 'start'; return 'gateway-start'; }
	public function deploy_synonyms( $language, $revision, $rules ) { $this->calls[] = array( 'synonyms', $language, $revision, $rules ); return 'gateway-synonyms'; }
	public function index_items( $indexable, array $ids ) {
		$this->calls[] = array( 'index', $ids );
		return array(
			'errors' => false,
			'items'  => array_map( static fn( $id ) => array( 'id' => $id, 'result' => 'updated', 'status' => 200 ), $ids ),
		);
	}
	public function delete_items( array $ids ) { $this->calls[] = array( 'delete', $ids ); return 'gateway-delete'; }
	public function search( $request ) { $this->calls[] = 'search'; return 'gateway-search'; }
	public function suggest( $query, array $runtime ) { $this->calls[] = array( 'suggest', $query, $runtime ); return 'gateway-suggest'; }
}

/** The real product indexable, counting how often it resolves its physical index name. */
final class XFacets_Test_Counting_Indexable extends \XFacets\Indexables\XFacets_Product_Indexable {
	public int $index_name_calls = 0;
	public function get_index_name() { ++$this->index_name_calls; return 'synthetic-physical-marker'; }
}

$GLOBALS['xfacets_test_app'] = new stdClass();
function xfacets() { return $GLOBALS['xfacets_test_app']; }

/** The status count takes no arguments; the former physical-name signature is a reported failure. */
function xfacets_test_indexed_count( XFacets_Product_Transport_Selector $selector ) {
	try {
		return $selector->indexed_count();
	} catch ( ArgumentCountError $error ) {
		throw new RuntimeException( 'indexed_count() still requires the ignored physical-name argument.' );
	}
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['production boundary is gateway-only regardless of stale client flags'] = static function (): void {
	$client   = new XFacets_Test_Selector_Client( false );
	$adapter  = new XFacets_Test_Selector_Adapter();
	$selector = new XFacets_Product_Transport_Selector( $client, $adapter );

	xfacets_same(  'gateway', $selector->mode(), 'The runtime exposed a non-gateway transport.' );
	xfacets_same(  true, $selector->uses_gateway(), 'The managed boundary stopped using the gateway.' );
	xfacets_same(  'gateway-start', $selector->prepare_full_sync( new stdClass() ), 'Full sync did not use the gateway.' );
	xfacets_same(  array( 'errors' => false, 'items' => array( array( 'id' => 1, 'result' => 'updated', 'status' => 200 ) ) ), $selector->index_items( new stdClass(), array( 1 ) ), 'Indexing did not retain the semantic result.' );
	xfacets_same(  'gateway-delete', $selector->delete_items( array( 1 ) ), 'Deletion did not use the gateway.' );
	xfacets_same(  'gateway-search', $selector->search( (object) array( 'fields' => 'ids' ) ), 'Search did not use the gateway.' );
	$rules = array( array( 'id' => 'xf-4', 'expression' => 'schuhe, schuh' ) );
	xfacets_same(  'gateway-synonyms', $selector->deploy_language_synonyms( 'de', 4, $rules ), 'Synonym deployment did not use its non-destructive gateway operation.' );
	xfacets_same(  array( 'start', array( 'index', array( 1 ) ), array( 'delete', array( 1 ) ), 'search', array( 'synonyms', 'de', 4, $rules ) ), $adapter->calls, 'Synonym deployment reused, reordered or changed a typed language operation.' );
};

$tests['suggestions_are_selected_only_for_an_explicit_gateway_capability'] = static function (): void {
	$client   = new XFacets_Test_Selector_Client( true );
	$adapter  = new XFacets_Test_Selector_Adapter();
	$selector = new XFacets_Product_Transport_Selector( $client, $adapter );
	$runtime  = array( 'minimum_characters' => 3 );

	xfacets_same(  true, $selector->supports_suggestions(), 'An explicit gateway suggestion capability was ignored.' );
	xfacets_same(  'gateway-suggest', $selector->suggest( 'pixel', $runtime ), 'The semantic suggestion adapter was not selected.' );
	xfacets_same(  array( array( 'suggest', 'pixel', $runtime ) ), $adapter->calls, 'The selector changed the suggestion request.' );

	$client->suggestions = false;
	xfacets_same(  false, $selector->supports_suggestions(), 'An unavailable gateway suggestion capability was ignored.' );
	xfacets_error(  $selector->suggest( 'pixel', $runtime ), 'xfacets_gateway_suggestions_unavailable', 'Unavailable gateway suggestions did not fail closed.' );
	xfacets_same(  4, $client->suggestion_capability_calls, 'The suggestion capability was not checked at each selector boundary.' );
};

$tests['semantic operations expose no direct fallback callback parameters'] = static function (): void {
	$client   = new XFacets_Test_Selector_Client( true );
	$adapter  = new XFacets_Test_Selector_Adapter();
	$selector = new XFacets_Product_Transport_Selector( $client, $adapter );

	$expected = array( 'prepare_full_sync' => 1, 'index_items' => 2, 'delete_items' => 1, 'search' => 1, 'deploy_language_synonyms' => 3 );
	foreach ( $expected as $method => $parameters ) {
		xfacets_same(  $parameters, ( new ReflectionMethod( $selector, $method ) )->getNumberOfParameters(), "{$method} still accepts a direct fallback seam." );
	}
	// Synonyms deploy only as one typed language payload; there is no untyped, unpartitioned entry point.
	xfacets_same(  false, method_exists( $selector, 'deploy_synonyms' ), 'The selector still exposes an untyped synonym deployment.' );
};

$tests['gateway mode refuses unsupported direct-only operations'] = static function (): void {
	$selector = new XFacets_Product_Transport_Selector( new XFacets_Test_Selector_Client( true ), new XFacets_Test_Selector_Adapter() );

	xfacets_error(  $selector->search( (object) array( 'fields' => 'autosuggest' ) ), 'xfacets_gateway_search_operation_unsupported', 'Autosuggest did not fail closed.' );
	xfacets_same(  false, method_exists( $selector, 'get_document' ), 'The selector still exposes an unsupported document read.' );
	xfacets_same(  false, method_exists( $selector, 'delete_index' ), 'The selector still exposes a direct index reset.' );
	xfacets_same(  false, method_exists( $selector, 'put_mapping' ), 'The selector still exposes a direct mapping write.' );
	xfacets_same(  false, method_exists( $selector, 'is_item_indexed' ), 'The selector still exposes a single-document lookup.' );
};

$tests['gateway status supplies count once and mutations invalidate it'] = static function (): void {
	$client   = new XFacets_Test_Selector_Client( true );
	$selector = new XFacets_Product_Transport_Selector( $client, new XFacets_Test_Selector_Adapter() );

	xfacets_same(  17, xfacets_test_indexed_count( $selector ), 'Gateway count did not come from semantic status.' );
	xfacets_same(  array( 'ok' => true, 'code' => '', 'message' => '' ), $selector->check_connection(), 'Gateway connection status was not normalized.' );
	xfacets_same(  1, $client->status_calls, 'Gateway status was not memoized per request.' );
	$selector->index_items( new stdClass(), array( 8 ) );
	xfacets_same(  17, xfacets_test_indexed_count( $selector ), 'Gateway count failed after invalidation.' );
	xfacets_same(  2, $client->status_calls, 'A gateway mutation did not invalidate the status count.' );
	$selector->flush_connection_cache();
	xfacets_same(  1, $client->flush_calls, 'Gateway entitlement cache was not cleared.' );
};

$tests['gateway batches respect the frozen fifty-document request limit'] = static function (): void {
	$client              = new XFacets_Test_Selector_Client( true );
	$adapter             = new XFacets_Test_Selector_Adapter();
	$selector            = new XFacets_Product_Transport_Selector( $client, $adapter );
	$ids                 = range( 1, 120 );
	$result              = $selector->index_items( new stdClass(), $ids );

	$index_calls = array_values( array_filter( $adapter->calls, static fn( $call ) => is_array( $call ) && 'index' === $call[0] ) );
	xfacets_same(  array( 50, 50, 20 ), array_map( static fn( $call ) => count( $call[1] ), $index_calls ), 'Index batch sizes exceed the gateway contract.' );
	xfacets_same(  120, count( $result['items'] ), 'Chunked gateway bulk results were not recombined.' );

	$adapter->calls = array();
	$selector->delete_items( $ids );
	$delete_calls = array_values( array_filter( $adapter->calls, static fn( $call ) => is_array( $call ) && 'delete' === $call[0] ) );
	xfacets_same(  array( 50, 50, 20 ), array_map( static fn( $call ) => count( $call[1] ), $delete_calls ), 'Delete batch sizes exceed the gateway contract.' );
};

$tests['the product indexable offers no single-document lookup'] = static function (): void {
	xfacets_same(  false, method_exists( \XFacets\Indexables\XFacets_Product_Indexable::class, 'is_item_indexed' ), 'The product indexable still exposes a single-document lookup.' );
};

$tests['the gateway status count takes no physical-name argument'] = static function (): void {
	$count = new ReflectionMethod( XFacets_Product_Transport_Selector::class, 'indexed_count' );
	xfacets_same(  0, $count->getNumberOfParameters(), 'The status count still accepts a physical index name.' );
};

$tests['the product indexable reports the gateway document count without resolving a physical name'] = static function (): void {
	foreach (
		array(
			'an empty slot'           => array( array( 'products' => array( 'document_count' => 0 ) ), 0 ),
			'a populated slot'        => array( array( 'products' => array( 'document_count' => 42 ) ), 42 ),
			'an unavailable status'   => array( new WP_Error( 'xfacets_gateway_missing_assignment', 'A managed Environment / Index slot is required.' ), false ),
		) as $case => list( $status, $expected )
	) {
		$client    = new XFacets_Test_Selector_Client( true, $status );
		$indexable = new XFacets_Test_Counting_Indexable();
		$GLOBALS['xfacets_test_app']->product_transport = new XFacets_Product_Transport_Selector( $client, new XFacets_Test_Selector_Adapter() );

		xfacets_same(  $expected, $indexable->get_items_count_indexed(), "The count for {$case} did not come from the gateway status." );
		xfacets_same(  1, $client->status_calls, "The count for {$case} did not read the gateway status exactly once." );
		xfacets_same(  0, $indexable->index_name_calls, "The count for {$case} resolved a physical index name it never uses." );
	}
};

$tests['the indexable count keeps the per-request status memo and its invalidation'] = static function (): void {
	$client    = new XFacets_Test_Selector_Client( true );
	$selector  = new XFacets_Product_Transport_Selector( $client, new XFacets_Test_Selector_Adapter() );
	$indexable = new XFacets_Test_Counting_Indexable();
	$GLOBALS['xfacets_test_app']->product_transport = $selector;

	xfacets_same(  17, $indexable->get_items_count_indexed(), 'The first count was wrong.' );
	xfacets_same(  17, $indexable->get_items_count_indexed(), 'The memoized count was wrong.' );
	xfacets_same(  1, $client->status_calls, 'Repeated counts in one request read the gateway status again.' );
	$selector->index_items( new stdClass(), array( 8 ) );
	xfacets_same(  17, $indexable->get_items_count_indexed(), 'The count after a write was wrong.' );
	xfacets_same(  2, $client->status_calls, 'A gateway write did not invalidate the memoized count.' );
	$selector->flush_connection_cache();
	xfacets_same(  17, $indexable->get_items_count_indexed(), 'The count after a cache flush was wrong.' );
	xfacets_same(  3, $client->status_calls, 'A cache flush did not invalidate the memoized count.' );
	xfacets_same(  1, $client->flush_calls, 'The cache flush did not clear the gateway entitlement.' );
};

xfacets_run( $tests, 'product transport selector tests' );

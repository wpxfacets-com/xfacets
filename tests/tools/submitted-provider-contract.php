<?php
/**
 * In-process submitted-search interoperability against an explicit local gateway source root.
 *
 * Runs the real client fixtures, then the provider's actual Slim routing/controllers over fixed
 * synthetic ports. No WordPress bootstrap, socket, Elasticsearch, model or live credential runs.
 * Usage: php tests/tools/submitted-provider-contract.php /absolute/path/to/services/es-gateway
 * Optional second argument writes the observed public extended final-slice fixture.
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

$gateway_root = isset( $argv[1] ) ? realpath( $argv[1] ) : false;
if ( false === $gateway_root || ! is_file( $gateway_root . '/vendor/autoload.php' ) ) {
	fwrite( STDERR, "An existing local gateway source root with its dependencies is required.\n" );
	exit( 2 );
}
require dirname( __DIR__ ) . '/test-gateway-client.php';
require $gateway_root . '/vendor/autoload.php';
// Shared vendor autoload maps can name another checkout; resolve the exact requested sources first.
spl_autoload_register(
	static function ( string $class ) use ( $gateway_root ): void {
		foreach ( array( 'XFacets\\Gateway\\Tests\\' => '/tests/', 'XFacets\\Gateway\\' => '/src/' ) as $prefix => $directory ) {
			if ( str_starts_with( $class, $prefix ) ) {
				$path = $gateway_root . $directory . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( is_file( $path ) ) {
					require $path;
				}
				return;
			}
		}
	},
	true,
	true
);

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use XFacets\Gateway\ApplicationFactory;
use XFacets\Gateway\Application\AiSearch\HybridResultPolicy;
use XFacets\Gateway\Application\DocumentIndexing\Result\IndexInspection;
use XFacets\Gateway\Application\LanguagePartition\CommittedLanguageManifest;
use XFacets\Gateway\Application\LanguagePartition\ProductTargetSelection;
use XFacets\Gateway\Application\ProductSearch\Command\QueryDslSearchRequest;
use XFacets\Gateway\Application\ProductSearch\Port\SubmittedSearcher;
use XFacets\Gateway\Application\ProductSearch\Port\ProductSearcher;
use XFacets\Gateway\Application\DocumentIndexing\Target\ManagedIndexTargets;
use XFacets\Gateway\Application\ProductSearch\Result\QueryDslSearchResult;
use XFacets\Gateway\Application\ProductSearch\Result\SubmittedSearchOutcome;
use XFacets\Gateway\Infrastructure\Config\Config;
use XFacets\Gateway\Security\Entitlement;
use XFacets\Gateway\Tests\Support\FixedLanguagePartitionRegistry;
use XFacets\Gateway\Tests\Support\FixedLanguageSyncSessionStore;
use XFacets\Gateway\Tests\Support\FixedProductIndexInspector;
use XFacets\Gateway\Tests\Support\FixedProductSearcher;
use XFacets\Gateway\Tests\Support\FixedReadinessProbe;
use XFacets\Gateway\Tests\Support\InMemoryProductWriteJournal;
use XFacets\Gateway\Tests\Support\TokenFactory;

$tokens = new TokenFactory();
$settings = array(
	'XFS_GATEWAY_CACHE_SERVER_ID' => '516',
	'XFS_GATEWAY_PUBLIC_KEYS_JSON' => json_encode( array( 'control-2026-01' => TokenFactory::base64url( $tokens->publicA ) ) ),
	'XFS_GATEWAY_ELASTICSEARCH_USERNAME' => 'synthetic',
	'XFS_GATEWAY_ELASTICSEARCH_PASSWORD' => 'synthetic-only-fixture',
);
$previous = array();
foreach ( $settings as $name => $value ) {
	$previous[ $name ] = getenv( $name );
	putenv( $name . '=' . $value );
}
try {
	$config = Config::fromEnvironment();
} finally {
	foreach ( $previous as $name => $value ) {
		putenv( false === $value ? $name : $name . '=' . $value );
	}
}
$lexical_result = xfacets_gateway_search_response()['result'];
$lexical = new FixedProductSearcher( QueryDslSearchResult::complete( json_decode( json_encode( $lexical_result ) ) ) );
$submitted = new class() implements SubmittedSearcher {
	public int $calls = 0;
	public function attempt( Entitlement $entitlement, ProductTargetSelection $selection, QueryDslSearchRequest $request ): SubmittedSearchOutcome {
		++$this->calls;
		$reason = $request->submitted->lexicalReason( $request->body );
		if ( 'mapping_unavailable' !== $reason ) {
			return SubmittedSearchOutcome::lexical( $reason );
		}
		$rows = array_map( static fn( $id ) => array( 'id' => $id, 'score' => 1.0, 'hit' => (object) array( '_source' => (object) array( 'post_id' => $id ) ) ), 2 === $request->submitted->contractVersion ? range( 1, 100 ) : array( 41, 42 ) );
		$fused = ( new HybridResultPolicy() )->fuse( $rows, array_reverse( $rows ), array(), $request->body->from ?? 0, $request->body->size ?? 10, $request->submitted->contractVersion );
		return SubmittedSearchOutcome::hybrid( $fused->result, $fused->window );
	}
};
$build = static fn( bool $candidate, ?ProductSearcher $searcher = null ) => ApplicationFactory::create(
	config: $config,
	clock: static fn(): int => TokenFactory::NOW,
	requestIdGenerator: static fn(): string => 'synthetic-client-contract',
	readinessProbe: new FixedReadinessProbe( true ),
	productIndexInspector: new FixedProductIndexInspector( IndexInspection::missing() ),
	productSearcher: $searcher ?? $lexical,
	productWriteJournal: new InMemoryProductWriteJournal(),
	languagePartitionRegistry: new FixedLanguagePartitionRegistry( array( 1 => new CommittedLanguageManifest( 1, 'language_partitions_v1', 11, array( 'de' => 2 ) ) ) ),
	languageSyncSessionStore: new FixedLanguageSyncSessionStore(),
	submittedQueryCandidate: $candidate,
	monotonicClock: static fn(): float => 0.0,
	submittedSearcher: $submitted
);
$checks = array();
$checks['actual_provider_false_status_keeps_client_v1_and_exact_controller_response'] = static function () use ( $build, $tokens, $submitted ): void {
	$app = $build( true );
	$posts = array();
	$entitlement = xfacets_gateway_entitlement( TokenFactory::NOW + 300 );
	$entitlement['token'] = $tokens->token();
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$transport = static function ( $url, $args ) use ( $app, &$posts ) {
		$request = ( new ServerRequestFactory() )->createServerRequest( $args['method'], parse_url( $url, PHP_URL_PATH ) );
		foreach ( $args['headers'] as $name => $value ) {
			$request = $request->withHeader( $name, $value );
		}
		if ( isset( $args['body'] ) ) {
			$posts[] = json_decode( $args['body'], true );
			$request = $request->withBody( ( new StreamFactory() )->createStream( $args['body'] ) );
		}
		$response = $app->handle( $request );
		return array( 'response' => array( 'code' => $response->getStatusCode() ), 'body' => (string) $response->getBody() );
	};
	$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( $entitlement ), static fn() => TokenFactory::NOW, true, new XFacets_Submitted_Search_Adapter() );
	$status = $client->status();
	xfacets_false( is_wp_error( $status ), 'Real provider status was refused.' );
	xfacets_same( false, $status['capabilities']['submitted_hybrid_v1'], 'Default provider unexpectedly claims readiness.' );
	$result = $client->search_submitted_products( xfacets_submitted_body(), 'de', 'red trail shoes' );
	xfacets_false( is_wp_error( $result ), 'Exact provider v1 controller response was refused.' );
	xfacets_same( 1, end( $posts )['query_contract_version'], 'False provider capability enabled v2.' );
	xfacets_same( 0, $submitted->calls, 'Default negotiation executed semantic work.' );
};
$checks['controlled_true_readiness_uses_actual_candidate_controller_not_a_handmade_envelope'] = static function () use ( $build, $tokens, $lexical ): void {
	foreach ( array( false, true ) as $candidate ) {
		$app = $build( $candidate );
		$posts = array();
		$transport = static function ( $url, $args ) use ( $app, &$posts, $tokens ) {
			$request = ( new ServerRequestFactory() )->createServerRequest( $args['method'], parse_url( $url, PHP_URL_PATH ) );
			foreach ( $args['headers'] as $name => $value ) {
				$request = $request->withHeader( $name, $value );
			}
			$request = $request->withHeader( 'Authorization', 'Bearer ' . $tokens->token() );
			if ( isset( $args['body'] ) ) {
				$posts[] = json_decode( $args['body'], true );
				$request = $request->withBody( ( new StreamFactory() )->createStream( $args['body'] ) );
			}
			$response = $app->handle( $request );
			$raw = (string) $response->getBody();
			if ( 'GET' === $args['method'] ) {
				// Explicit controlled readiness fixture only. Actual provider status remains false.
				$status = json_decode( $raw, true );
				$status['capabilities']['submitted_hybrid_v1'] = true;
				$raw = json_encode( $status );
			}
			return array( 'response' => array( 'code' => $response->getStatusCode() ), 'body' => $raw );
		};
		xfacets_gateway_reset();
		$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
		$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true, new XFacets_Submitted_Search_Adapter() );
		$result = $client->search_submitted_products( xfacets_submitted_body(), 'de', 'red trail shoes' );
		if ( ! $candidate ) {
			xfacets_error( $result, 'xfacets_gateway_invalid_request', 'Old/default provider did not preserve its real 400.' );
			xfacets_count( 1, $posts, 'Real provider 400 caused a downgrade retry.' );
			continue;
		}
		xfacets_false( is_wp_error( $result ), 'Real v2 SearchController result was refused.' );
		xfacets_same( 'hybrid', $result['search']['mode'], 'Real controller lost hybrid outcome.' );
		$body = xfacets_submitted_body();
		$body['post_filter'] = array( 'term' => array( 'post_status' => 'publish' ) );
		$before = count( $lexical->calls );
		$result = $client->search_submitted_products( $body, 'de', 'red trail shoes' );
		xfacets_same( 'unsupported_profile', $result['search']['reason'], 'Real provider did not preserve unsupported profile reason.' );
		xfacets_same( $before + 1, count( $lexical->calls ), 'Real provider did not execute lexical exactly once.' );
		xfacets_same( $body, json_decode( json_encode( end( $lexical->calls )[1]->body ), true ), 'Real provider rewrote the original body.' );
	}
};
// Extended-window checks retain actual routing/parsing/controller/consumer behavior. Retrieval
// uses the bounded deterministic SubmittedSearcher above; separate CP contract checks exercise
// QueryVectorProvider, exact coverage and ElasticsearchHybridRetriever with a mock ES transport.
$make_extended_client = static function ( array $flags, bool $candidate = true, ?callable $alter = null ) use ( $build, $tokens, $lexical_result ): array {
	$facet_searcher = new class( $lexical_result ) implements ProductSearcher {
		public array $calls = array();
		public function __construct( private array $result ) {}
		public function search( ManagedIndexTargets $targets, QueryDslSearchRequest $request ): QueryDslSearchResult {
			$this->calls[] = array( $targets, $request );
			$result = json_decode( json_encode( $this->result ) );
			if ( 0 === ( $request->body->size ?? 10 ) ) {
				$result->hits->hits = array();
				$result->hits->total = (object) array( 'value' => 2, 'relation' => 'eq' );
			}
			return QueryDslSearchResult::complete( $result );
		}
	};
	$app = $build( $candidate, $facet_searcher );
	$trace = (object) array( 'posts' => array(), 'responses' => array() );
	$transport = static function ( $url, $args ) use ( $app, $tokens, $trace, $flags, $alter ) {
		$request = ( new ServerRequestFactory() )->createServerRequest( $args['method'], parse_url( $url, PHP_URL_PATH ) );
		foreach ( $args['headers'] as $name => $value ) { $request = $request->withHeader( $name, $value ); }
		$request = $request->withHeader( 'Authorization', 'Bearer ' . $tokens->token() );
		if ( isset( $args['body'] ) ) {
			$trace->posts[] = json_decode( $args['body'], true );
			$request = $request->withBody( ( new StreamFactory() )->createStream( $args['body'] ) );
		}
		$response = $app->handle( $request );
		$raw = (string) $response->getBody();
		if ( 'GET' === $args['method'] ) {
			$status = json_decode( $raw, true );
			foreach ( $flags as $key => $value ) {
				if ( null === $value ) { unset( $status['capabilities'][ $key ] ); }
				else { $status['capabilities'][ $key ] = $value; }
			}
			$raw = json_encode( $status ); // Controlled readiness only; provider stays false.
		} else {
			if ( null !== $alter ) { $raw = $alter( $raw ); }
			$trace->responses[] = json_decode( $raw, true );
		}
		return array( 'response' => array( 'code' => $response->getStatusCode() ), 'body' => $raw );
	};
	xfacets_gateway_reset();
	$GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
	$client = new XFacets_Gateway_Client( $transport, new XFacets_Test_Gateway_Control_Plane( xfacets_gateway_entitlement( 1700000300 ) ), static fn() => 1700000000, true, new XFacets_Submitted_Search_Adapter(), static fn() => 0.0 );
	return array( $client, $trace, $facet_searcher );
};
$storefront = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/submitted-storefront-body-v1.json' ), true );
$observed_final = null;
$checks['actual_provider_projects_both_readiness_flags_false'] = static function () use ( $make_extended_client ): void {
	list( $client ) = $make_extended_client( array() );
	$status = $client->status();
	xfacets_same( false, $status['capabilities']['submitted_hybrid_v1'], 'Base unexpectedly active.' );
	xfacets_same( false, $status['capabilities']['submitted_hybrid_window_v2'], 'Window extension unexpectedly active.' );
};
$checks['actual_provider_and_client_complete_size48_and_nondivisor_windows'] = static function () use ( $make_extended_client, $storefront, &$observed_final ): void {
	foreach ( array( 48, 12, 17 ) as $size ) {
		list( $client, $trace, $lexical ) = $make_extended_client( array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => true ) );
		$ids = array();
		for ( $from = 0; $from < 100; $from += $size ) {
			$body = $storefront; $body['size'] = $size; $body['from'] = $from;
			$before = count( $trace->posts );
			$pair = $client->search_submitted_listing( $body, 'de', 'red trail shoes' );
			xfacets_false( is_wp_error( $pair ), 'Actual provider/consumer refused extended slice.' );
			xfacets_same( 2, $trace->posts[ $before ]['semantic']['contract_version'], 'Actual request did not select semantic v2.' );
			xfacets_same( $body, $trace->posts[ $before ]['body'], 'Actual ranking DSL changed.' );
			$exact = $body; $exact['from'] = 0; $exact['size'] = 0; $exact['track_total_hits'] = true;
			xfacets_same( $exact, $trace->posts[ $before + 1 ]['body'], 'Actual lexical facet body changed.' );
			xfacets_same( 1, $trace->posts[ $before + 1 ]['query_contract_version'], 'Facet operation activated semantic work.' );
			xfacets_same( min( $size, 100 - $from ), $pair['ranking']['search']['window']['returned'], 'Final slice was lost or oversized.' );
			xfacets_same( null, $pair['ranking']['search']['window']['catalogue_total'], 'Bounded window became catalogue total.' );
			foreach ( $pair['ranking']['result']['hits']['hits'] as $hit ) { $ids[] = $hit['_source']['post_id']; }
			if ( 48 === $size && 96 === $from ) { $observed_final = $pair['ranking']; }
		}
		xfacets_count( 100, array_unique( $ids ), 'Window pages repeated or omitted an ID.' );
		sort( $ids ); xfacets_same( range( 1, 100 ), $ids, 'Window pages escaped the fixed candidate universe.' );
	}
};
$checks['actual_provider_old_and_mixed_readiness_keep_wide_request_lexical'] = static function () use ( $make_extended_client, $storefront ): void {
	foreach ( array(
		array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => null ),
		array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => false ),
		array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => 1 ),
		array( 'submitted_hybrid_v1' => false, 'submitted_hybrid_window_v2' => true ),
	) as $flags ) {
		list( $client, $trace ) = $make_extended_client( $flags );
		$body = $storefront; $body['size'] = 48; $body['from'] = 96;
		$pair = $client->search_submitted_listing( $body, 'de', 'red trail shoes' );
		xfacets_false( is_wp_error( $pair ), 'Mixed provider lost lexical behavior.' );
		xfacets_count( 1, $trace->posts, 'Mixed readiness caused retry or extra facets.' );
		xfacets_true( ! isset( $trace->posts[0]['semantic'] ) || 1 === $trace->posts[0]['semantic']['contract_version'], 'Unready provider received semantic v2.' );
		xfacets_same( $body, $trace->posts[0]['body'], 'Lexical wide body was clamped.' );
	}
};
$checks['actual_provider_fallback_and_unaligned_window_preserve_body_and_single_read'] = static function () use ( $make_extended_client, $storefront ): void {
	list( $client, $trace, $lexical ) = $make_extended_client( array( 'submitted_hybrid_v1' => true, 'submitted_hybrid_window_v2' => true ) );
	$body = $storefront; $body['size'] = 48; $body['from'] = 1;
	$pair = $client->search_submitted_listing( $body, 'de', 'red trail shoes' );
	xfacets_same( 'unsupported_window', $pair['ranking']['search']['reason'], 'Unaligned window did not remain lexical.' );
	xfacets_count( 1, $trace->posts, 'Unaligned window caused another read.' );
	xfacets_same( $body, json_decode( json_encode( $lexical->calls[0][1]->body ), true ), 'Lexical path rewrote the original body.' );
};
$checks['actual_provider_unknown_semantic_version_refuses_before_searcher'] = static function () use ( $build, $tokens, $storefront, $submitted ): void {
	$app = $build( true ); $before = $submitted->calls;
	$payload = array( 'query_contract_version' => 2, 'mapping_version' => 'products-v1', 'language' => 'de', 'body' => $storefront, 'semantic' => array( 'contract_version' => 3, 'surface' => 'submitted_global_v1', 'expression' => 'red trail shoes' ) );
	$request = ( new ServerRequestFactory() )->createServerRequest( 'POST', '/api/v1/search' )->withHeader( 'Authorization', 'Bearer ' . $tokens->token() )->withHeader( 'Content-Type', 'application/json' )->withBody( ( new StreamFactory() )->createStream( json_encode( $payload ) ) );
	xfacets_same( 400, $app->handle( $request )->getStatusCode(), 'Unknown semantic version was accepted.' );
	xfacets_same( $before, $submitted->calls, 'Unknown version reached semantic searcher.' );
};
$checks['retained_extended_fixture_matches_actual_provider_final_slice'] = static function () use ( &$observed_final ): void {
	$fixture = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/submitted-search-extended-window-v2.json' ), true );
	xfacets_same( $fixture, $observed_final, 'Retained extended fixture differs from actual provider routing/fusion output.' );
};
if ( isset( $argv[2] ) ) {
	$checks['explicit_fixture_capture_uses_observed_provider_response'] = static function () use ( &$observed_final, $argv ): void {
		if ( null === $observed_final ) { throw new RuntimeException( 'No validated extended final-slice response was observed.' ); }
		$fixture = $observed_final;
		$fixture['result']['aggregations'] = (object) $fixture['result']['aggregations'];
		file_put_contents( $argv[2], json_encode( $fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n" );
	};
}
xfacets_run( $tests + $checks, 'gateway client and in-process provider interoperability' );

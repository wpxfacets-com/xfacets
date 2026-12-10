<?php
/**
 * XFT-213: the client-side replica of the gateway's Query DSL bounds. A boundary corpus at, under
 * and over each limit, the forbidden keys and values, the budget/policy split, and the client
 * refusing to send what does not fit.
 *
 * Run with: php tests/test-gateway-query-dsl-budget.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

require_once __DIR__ . '/lib/assertions.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-client.php';

/** The envelope the client sends around a body. */
function xft213_envelope( array $body, string $language = 'en' ): string {
	return json_encode(
		array(
			'query_contract_version' => 1,
			'mapping_version'        => 'products-v1',
			'body'                   => $body,
			'language'               => $language,
		),
		XFacets_Gateway_Client::JSON_FLAGS
	);
}

function xft213_check( array $body ): array {
	return XFacets_Query_DSL_Budget::check( xft213_envelope( $body ) );
}

/**
 * A body with exactly $nodes nodes (at least 5): the root object, `query`, `terms`, then lists of
 * at most 1000 items under `f0`, `f1`, … (each list is one node plus its items).
 */
function xft213_nodes( int $nodes ): array {
	$left  = $nodes - 3;
	$terms = array();
	for ( $i = 0; $left > 0; $i++ ) {
		$items           = min( 1000, $left - 1 );
		$terms[ 'f' . $i ] = range( 1, max( 1, $items ) );
		$left           -= 1 + max( 1, $items );
	}
	return array( 'query' => array( 'terms' => $terms ) );
}

/** A body nested to exactly $depth (root body = 0). */
function xft213_depth( int $depth ): array {
	$value = 1;
	for ( $i = 0; $i < $depth; $i++ ) {
		$value = array( 'a' => $value );
	}
	return array( 'query' => $value['a'] ?? $value );
}

function xft213_aggs( int $count ): array {
	$aggs = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$aggs[ 'a' . $i ] = array( 'terms' => array( 'field' => 'f' ) );
	}
	return array( 'aggs' => $aggs );
}

function xft213_agg_depth( int $levels ): array {
	$agg = array( 'terms' => array( 'field' => 'f' ) );
	for ( $i = 1; $i < $levels; $i++ ) {
		$agg = array( 'terms' => array( 'field' => 'f' ), 'aggs' => array( 'n' => $agg ) );
	}
	return array( 'aggs' => array( 'top' => $agg ) );
}

function xft213_verdict( array $result ): string {
	return $result['fits'] ? 'fits' : $result['kind'] . ':' . $result['violation'];
}

$tests = array(
	'nodes: 2000 fit, 2001 are over, and the metric keeps counting past the limit' => function () {
		$at = xft213_check( xft213_nodes( 2000 ) );
		xfacets_same( 'fits', xft213_verdict( $at ), '2000 nodes must fit.' );
		xfacets_same( 2000, $at['metrics']['nodes'], 'The node count is off.' );
		$over = xft213_check( xft213_nodes( 2001 ) );
		xfacets_same( 'budget:nodes', xft213_verdict( $over ), '2001 nodes must be over budget.' );
		xfacets_same( 2830, xft213_check( xft213_nodes( 2830 ) )['metrics']['nodes'], 'Metrics must be complete past the limit.' );
	},

	'list length: a list of 2001 items is refused even before the node count' => function () {
		xfacets_same( 'budget:list_length', xft213_verdict( xft213_check( array( 'query' => array( 'terms' => array( 'f' => range( 1, 2001 ) ) ) ) ) ), 'A 2001-item list must be refused.' );
	},

	'depth: 32 fits, 33 is over' => function () {
		$at = xft213_check( xft213_depth( 32 ) );
		xfacets_same( 'fits', xft213_verdict( $at ), 'Depth 32 must fit.' );
		xfacets_same( 32, $at['metrics']['depth'], 'The depth metric is off.' );
		xfacets_same( 'budget:depth', xft213_verdict( xft213_check( xft213_depth( 33 ) ) ), 'Depth 33 must be over.' );
		xfacets_same( 'budget:json_depth', xft213_verdict( xft213_check( xft213_depth( 70 ) ) ), 'A body too deep for the gateway decoder must be over.' );
	},

	'bytes: the whole envelope counts, 262144 fit and 262145 are over' => function () {
		// Spread the payload over several strings (one string is capped at 65536 bytes), then pad
		// the last one so the envelope has exactly the target size.
		$body = static fn( int $total ): array => array( 'query' => array( 'match' => array( 'f' => '' ) ), '_source' => array_fill( 0, 5, str_repeat( 'x', intdiv( $total, 5 ) - 200 ) ) );
		foreach ( array( 262144 => 'fits', 262145 => 'budget:bytes' ) as $target => $expected ) {
			$candidate = $body( $target );
			$encoded   = xft213_envelope( $candidate );
			// Adjust the last string so the envelope is exactly the target size.
			$candidate['_source'][ count( $candidate['_source'] ) - 1 ] .= str_repeat( 'x', $target - strlen( $encoded ) );
			$encoded = xft213_envelope( $candidate );
			xfacets_same( $target, strlen( $encoded ), 'The byte fixture is not exact.' );
			$result = XFacets_Query_DSL_Budget::check( $encoded );
			xfacets_same( $expected, xft213_verdict( $result ), "Envelope of $target bytes." );
			xfacets_same( $target, $result['metrics']['bytes'], 'The byte metric must be the envelope size.' );
		}
	},

	'aggregations: 100 fit, 101 are over; aggregation depth 8 fits, 9 is over' => function () {
		$at = xft213_check( xft213_aggs( 100 ) );
		xfacets_same( 'fits', xft213_verdict( $at ), '100 aggregations must fit.' );
		xfacets_same( 100, $at['metrics']['aggregations'], 'The aggregation count is off.' );
		xfacets_same( 'budget:aggregations', xft213_verdict( xft213_check( xft213_aggs( 101 ) ) ), '101 aggregations must be over.' );
		xfacets_same( 'fits', xft213_verdict( xft213_check( xft213_agg_depth( 8 ) ) ), 'Aggregation depth 8 must fit.' );
		xfacets_same( 'budget:aggregation_depth', xft213_verdict( xft213_check( xft213_agg_depth( 9 ) ) ), 'Aggregation depth 9 must be over.' );
		xfacets_same( 'policy:aggregations_shape', xft213_verdict( xft213_check( array( 'aggs' => array( 1, 2 ) ) ) ), 'A list as aggregations root must be refused.' );
	},

	'strings: 65536 bytes fit, 65537 are over' => function () {
		xfacets_same( 'fits', xft213_verdict( xft213_check( array( 'query' => array( 'match' => array( 'f' => str_repeat( 'x', 65536 ) ) ) ) ) ), 'A 65536-byte string must fit.' );
		xfacets_same( 'budget:string_length', xft213_verdict( xft213_check( array( 'query' => array( 'match' => array( 'f' => str_repeat( 'x', 65537 ) ) ) ) ) ), 'A 65537-byte string must be over.' );
	},

	'terms size: 1 and 1000 fit; 0, 1001 and a non-integer are policy violations' => function () {
		foreach ( array( 1 => 'fits', 1000 => 'fits', 0 => 'policy:terms_size', 1001 => 'policy:terms_size' ) as $size => $expected ) {
			xfacets_same( $expected, xft213_verdict( xft213_check( array( 'aggs' => array( 'a' => array( 'terms' => array( 'field' => 'f', 'size' => $size ) ) ) ) ) ), "terms size $size." );
		}
		xfacets_same( 'policy:terms_size', xft213_verdict( xft213_check( array( 'aggs' => array( 'a' => array( 'terms' => array( 'field' => 'f', 'size' => '10' ) ) ) ) ) ), 'A string terms size must be refused.' );
		// As in the gateway, any `terms` object with a `size` key is checked, even a terms query on a
		// field literally named `size`. Plugin fields are always `post_tax.*`, `meta.*`, ….
		xfacets_same( 'policy:terms_size', xft213_verdict( xft213_check( array( 'query' => array( 'terms' => array( 'size' => array( 'a', 'b' ) ) ) ) ) ), 'A terms object with a list size is refused, as by the gateway.' );
	},

	'forbidden keys are refused case-insensitively; internal b<N> keys are not' => function () {
		foreach ( XFacets_Query_DSL_Budget::FORBIDDEN_KEYS as $key ) {
			xfacets_same( 'policy:forbidden_key', xft213_verdict( xft213_check( array( 'query' => array( 'bool' => array( strtoupper( $key ) => 1 ) ) ) ) ), "Key $key." );
		}
		$filters = array();
		foreach ( array( 'script', 'index', 'aggs', 'terms', 'size', 'filters', 'xfs-x', '_id' ) as $i => $slug ) {
			$filters[ 'b' . $i ] = array( 'terms' => array( 'post_tax.product_cat.term_taxonomy_id' => array( $i + 1 ) ) );
		}
		xfacets_same( 'fits', xft213_verdict( xft213_check( array( 'aggs' => array( 'sub' => array( 'filters' => array( 'filters' => $filters ) ) ) ) ) ), 'Internal bucket keys must fit.' );
	},

	'forbidden values are refused exactly; similar strings are allowed' => function () {
		foreach ( XFacets_Query_DSL_Budget::FORBIDDEN_VALUES as $value ) {
			xfacets_same( 'policy:forbidden_value', xft213_verdict( xft213_check( array( 'query' => array( 'terms' => array( 'f' => array( $value ) ) ) ) ) ), "Value $value." );
		}
		xfacets_same( 'fits', xft213_verdict( xft213_check( array( 'query' => array( 'terms' => array( 'f' => array( '_ID', 'x_id', 'script' ) ) ) ) ) ), 'Similar values must fit.' );
	},

	'body options, roots, result window, sort and total-hit bound are policy violations' => function () {
		xfacets_same( 'policy:body_option', xft213_verdict( xft213_check( array( 'highlight' => array() ) ) ), 'An unsupported body option.' );
		xfacets_same( 'policy:aggregation_roots', xft213_verdict( xft213_check( array( 'aggs' => new stdClass(), 'aggregations' => new stdClass() ) ) ), 'Duplicate aggregation roots.' );
		xfacets_same( 'fits', xft213_verdict( xft213_check( array( 'from' => 9990, 'size' => 10 ) ) ), 'A full window must fit.' );
		xfacets_same( 'policy:result_window', xft213_verdict( xft213_check( array( 'from' => 9991, 'size' => 10 ) ) ), 'A window past 10000.' );
		xfacets_same( 'fits', xft213_verdict( xft213_check( array( 'sort' => array_fill( 0, 10, '_score' ) ) ) ), 'Ten sort keys must fit.' );
		xfacets_same( 'policy:sort', xft213_verdict( xft213_check( array( 'sort' => array_fill( 0, 11, '_score' ) ) ) ), 'Eleven sort keys.' );
		xfacets_same( 'fits', xft213_verdict( xft213_check( array( 'track_total_hits' => 10000 ) ) ), 'A total-hit bound of 10000 must fit.' );
		xfacets_same( 'policy:track_total_hits', xft213_verdict( xft213_check( array( 'track_total_hits' => 10001 ) ) ), 'A total-hit bound past 10000.' );
	},

	'the client refuses an over-budget body before transport, with metrics and no status' => function () {
		$sent   = 0;
		$client = new XFacets_Gateway_Client(
			static function () use ( &$sent ) {
				$sent++;
				return array();
			},
			new stdClass(),
			null,
			true
		);
		$error = $client->search_products( xft213_nodes( 2500 ), 'en' );
		xfacets_error( $error, 'xfacets_query_dsl_budget_exceeded', 'An over-budget body must be refused with the budget code.' );
		$data = $error->get_error_data();
		xfacets_false( isset( $data['status'] ), 'The budget error must not carry an HTTP status.' );
		xfacets_same( 'nodes', $data['violation'], 'The violation is not reported.' );
		xfacets_same( 2500, $data['metrics']['nodes'], 'The node metric is not reported.' );
		xfacets_same( XFacets_Query_DSL_Budget::limits(), $data['limits'], 'The limits are not reported.' );

		$policy = $client->search_products( array( 'query' => array( 'terms' => array( 'f' => array( 'ok' ) ) ), 'sort' => array_fill( 0, 11, '_score' ) ), 'en' );
		xfacets_error( $policy, 'xfacets_gateway_invalid_search_request', 'A policy violation keeps the invalid-request classification.' );
		xfacets_same( 0, $sent, 'Nothing may be sent for a refused body.' );
	},

	'the measured envelope is the transmitted envelope' => function () {
		$client = new XFacets_Gateway_Client( null, new stdClass(), null, true );
		$body   = array( 'query' => array( 'match' => array( 'title' => 'Ünïcode/slash' ) ), 'size' => 10 );
		xfacets_same( xft213_envelope( $body, 'de' ), $client->encode_search_envelope( $body, 'de' ), 'The encoded envelope differs from the transmitted shape.' );
		$source = (string) preg_replace( '/[ \t]+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/includes/gateway/class-xfacets-gateway-client.php' ) );
		xfacets_contains( '$body = wp_json_encode( $payload, self::JSON_FLAGS );', $source, 'The transport must encode with the measured flags.' );
		xfacets_contains( '$payload = $this->build_search_envelope( $request, $language );', $source, 'search_products must send the measured envelope.' );
	},
);

xfacets_run( $tests, 'XFT-213 Query DSL budget' );

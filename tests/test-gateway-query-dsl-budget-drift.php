<?php
/**
 * XFT-213 drift guard: the client-side Query DSL budget must use exactly the bounds of the
 * gateway validator. Parses the es-gateway source (read-only) and compares every limit, the
 * allowed body keys, the forbidden keys, the forbidden values and the target keys.
 *
 * The gateway source is found at `$XFT_INT_SERVER_ROOT/services/es-gateway` (the harness
 * convention), else in the sibling wpxfacets.com checkout. When neither exists the check prints a
 * clear message and does not run.
 *
 * Run with: php tests/test-gateway-query-dsl-budget-drift.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

require_once __DIR__ . '/lib/assertions.php';
require_once dirname( __DIR__ ) . '/includes/gateway/class-xfacets-query-dsl-budget.php';

$xft213_roots = array_filter(
	array(
		getenv( 'XFT_INT_SERVER_ROOT' ) ?: null,
		dirname( __DIR__, 5 ) . '/wpxfacets.com/wp-content/plugins/xfacets-server',
	)
);
$xft213_gateway = null;
foreach ( $xft213_roots as $root ) {
	if ( is_file( $root . '/services/es-gateway/src/Application/ProductSearch/Command/QueryDslSearchRequest.php' ) ) {
		$xft213_gateway = $root . '/services/es-gateway/src';
		break;
	}
}
if ( null === $xft213_gateway ) {
	echo "SKIPPED: the es-gateway source is absent (looked in: " . implode( ', ', $xft213_roots ) . "); set XFT_INT_SERVER_ROOT to run the Query DSL budget drift guard.\n";
	exit( 0 );
}

$xft213_validator  = (string) file_get_contents( $xft213_gateway . '/Application/ProductSearch/Command/QueryDslSearchRequest.php' );
$xft213_middleware = (string) file_get_contents( $xft213_gateway . '/Http/Middleware/SearchRequestMiddleware.php' );

function xft213_gateway_const( string $source, string $name ) {
	if ( 1 !== preg_match( '/const\s+' . $name . '\s*=\s*(\d+)\s*;/', $source, $match ) ) {
		xfacets_fail( "Gateway constant $name not found." );
	}
	return (int) $match[1];
}

/** @return string[] */
function xft213_gateway_list( string $source, string $name ): array {
	if ( 1 !== preg_match( '/const\s+' . $name . '\s*=\s*\[(.*?)\];/s', $source, $match ) ) {
		xfacets_fail( "Gateway list $name not found." );
	}
	preg_match_all( "/'([^']*)'/", $match[1], $items );
	return $items[1];
}

$tests = array(
	'numeric limits match the gateway constants' => function () use ( $xft213_validator ) {
		foreach ( array( 'MAX_REQUEST_BYTES', 'MAX_RESULTS', 'MAX_TERMS_SIZE', 'MAX_NODES', 'MAX_AGGREGATIONS', 'MAX_AGGREGATION_DEPTH' ) as $name ) {
			xfacets_same( xft213_gateway_const( $xft213_validator, $name ), constant( 'XFacets_Query_DSL_Budget::' . $name ), "$name drifted." );
		}
	},

	'inline limits of validateNode() and fromPayload() match' => function () use ( $xft213_validator ) {
		xfacets_same( 1, preg_match( '/if \(\s*(\d+)\s*<\s*\$depth\s*\|\|/', $xft213_validator, $depth ), 'The depth check changed shape.' );
		xfacets_same( (int) $depth[1], XFacets_Query_DSL_Budget::MAX_DEPTH, 'The node depth limit drifted.' );
		xfacets_same( 1, preg_match( '/if \((\d+)\s*<\s*strlen\(\$value\)/', $xft213_validator, $string ), 'The string check changed shape.' );
		xfacets_same( (int) $string[1], XFacets_Query_DSL_Budget::MAX_STRING_BYTES, 'The string length limit drifted.' );
		xfacets_same( 1, preg_match( '/(\d+)\s*<\s*count\(\$bodyValues\[\'sort\'\]\)/', $xft213_validator, $sort ), 'The sort check changed shape.' );
		xfacets_same( (int) $sort[1], XFacets_Query_DSL_Budget::MAX_SORT, 'The sort limit drifted.' );
		xfacets_same( 1, preg_match( '/strlen\(\$value\)\s*\|\|\s*in_array\(\$value,\s*\[([^\]]*)\]/', $xft213_validator, $values ), 'The forbidden-value check changed shape.' );
		preg_match_all( "/'([^']*)'/", $values[1], $items );
		xfacets_same( $items[1], XFacets_Query_DSL_Budget::FORBIDDEN_VALUES, 'The forbidden values drifted.' );
		xfacets_contains( "if ('aggs' === \$key || 'aggregations' === \$key) {", $xft213_validator, 'The aggregation-root rule changed.' );
		xfacets_contains( "if ('terms' === \$key && \$item instanceof stdClass) {", $xft213_validator, 'The terms-size rule changed.' );
		xfacets_contains( 'in_array(strtolower($key), self::FORBIDDEN_KEYS, true)', $xft213_validator, 'Forbidden keys are no longer compared lowercase.' );
	},

	'key lists match the gateway lists' => function () use ( $xft213_validator ) {
		xfacets_same( xft213_gateway_list( $xft213_validator, 'ALLOWED_BODY_KEYS' ), XFacets_Query_DSL_Budget::ALLOWED_BODY_KEYS, 'ALLOWED_BODY_KEYS drifted.' );
		xfacets_same( xft213_gateway_list( $xft213_validator, 'FORBIDDEN_KEYS' ), XFacets_Query_DSL_Budget::FORBIDDEN_KEYS, 'FORBIDDEN_KEYS drifted.' );
		xfacets_same( xft213_gateway_list( $xft213_validator, 'FORBIDDEN_TARGET_KEYS' ), XFacets_Query_DSL_Budget::FORBIDDEN_TARGET_KEYS, 'FORBIDDEN_TARGET_KEYS drifted.' );
	},

	'the middleware decodes with the same depth and measures the raw body' => function () use ( $xft213_middleware ) {
		xfacets_same( 1, preg_match( '/json_decode\(\$raw,\s*false,\s*(\d+),/', $xft213_middleware, $decode ), 'The search middleware decode changed shape.' );
		xfacets_same( (int) $decode[1], XFacets_Query_DSL_Budget::JSON_DEPTH, 'The decode depth drifted.' );
		xfacets_same(
			1,
			preg_match( '/QueryDslSearchRequest::fromPayload\(\s*\$payload,\s*strlen\(\$raw\)\s*[,)]/', $xft213_middleware ),
			'The gateway no longer measures the raw request bytes.'
		);
	},
);

xfacets_run( $tests, 'XFT-213 Query DSL budget drift guard (' . $xft213_gateway . ')' );

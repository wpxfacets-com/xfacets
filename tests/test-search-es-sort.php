<?php
/**
 * Verifies Elasticsearch sort mapping in XFacets_Product_Query_Builder::parse_order().
 *
 * Every public date/latest/published sort accepted by XFacets_Products_Datastore must map to the
 * indexed `post_date` field rather than falling through to an unmapped sort key.
 *
 * Run with: php tests/test-search-es-sort.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-abstract-query-builder.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-has-index-name.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-product-query-builder.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Product_Query_Builder;

/**
 * Invoke private parse_order() directly without requiring WordPress bootstraps.
 *
 * @param string      $orderby  Sort field key.
 * @param string      $order    Sort direction (`asc` or `desc`).
 * @param string|null $meta_key Optional meta key.
 * @return array<int, array<string, array<string, string>>>
 */
function xfacets_test_es_parse_order( string $orderby, string $order, ?string $meta_key = null ): array {
	$builder = ( new ReflectionClass( XFacets_Product_Query_Builder::class ) )->newInstanceWithoutConstructor();
	$method  = new ReflectionMethod( XFacets_Product_Query_Builder::class, 'parse_order' );
	$method->setAccessible( true );
	return $method->invoke( $builder, $orderby, $order, $meta_key );
}

$tests = array();

$tests['date_published_and_latest_map_to_post_date'] = static function (): void {
	foreach ( array( 'date', 'published', 'latest' ) as $orderby ) {
		foreach ( array( 'desc', 'asc' ) as $direction ) {
			xfacets_same(
				array(
					array(
						'post_date' => array(
							'order' => $direction,
						),
					),
				),
				xfacets_test_es_parse_order( $orderby, $direction ),
				"Expected '{$orderby}-{$direction}' to map to post_date."
			);
		}
	}
};

$tests['price_and_relevance_map_to_indexed_es_fields'] = static function (): void {
	xfacets_same(
		array( array( 'price.current' => array( 'order' => 'asc' ) ) ),
		xfacets_test_es_parse_order( 'price', 'asc' ),
		'Expected price-asc to map to price.current.'
	);
	xfacets_same(
		array( array( '_score' => array( 'order' => 'desc' ) ) ),
		xfacets_test_es_parse_order( 'relevance', 'desc' ),
		'Expected relevance-desc to map to _score.'
	);
};

xfacets_run( $tests, 'Managed ES sort field mapping' );

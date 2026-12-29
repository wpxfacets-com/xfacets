<?php
/**
 * Storefront query batching & WordPress fallback SQL regression checks:
 * 1. Taxonomy/attribute facet hydration resolves all bucket & selected slugs in one `get_terms()`
 *    batch instead of N+1 `get_term_by()` calls, preserving `'0'` slugs, order, and `term_id`.
 * 2. `XFacets_WP_Query` drops a facet's own JOIN clauses when computing its aggregation counts,
 *    reuses a single base ID query for all unselected facets (and total count), and evaluates
 *    multi-valued range meta (`_price`) via correlated `EXISTS` so disjoint min/max values on
 *    one variable product never false-match a range between them.
 *
 * Run with: php tests/test-search-performance-query-batching.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/contextual-facet-fixture.php';
require_once dirname( __DIR__ ) . '/includes/indexables/builders/class-xfacets-range-facet-builder.php';

xft213_install_catalogue();

// Register the real range builder ahead of the fixture's taxonomy builders.
\XFacets\Indexables\Builders\XFacets_Facet_Builder_Registry::register( new \XFacets\Indexables\Builders\XFacets_Range_Facet_Builder(), true );

// Seed literal '0' brand term on product 2 plus multi-valued `_price` postmeta rows.
$GLOBALS['wpdb']->insert( 'wp_terms', array( 'term_id' => 90, 'slug' => '0', 'name' => 'Zero Brand' ) );
$GLOBALS['wpdb']->insert( 'wp_term_taxonomy', array( 'term_taxonomy_id' => 90, 'term_id' => 90, 'taxonomy' => 'product_brand', 'parent' => 0, 'count' => 1 ) );
$GLOBALS['wpdb']->insert( 'wp_term_relationships', array( 'object_id' => 2, 'term_taxonomy_id' => 90 ) );

// Product 2: variable product with prices 40 and 200 -> MUST NOT match [60, 150] (no value inside bounds).
// Product 3: variable product with prices 40 and 120 -> MUST match [60, 150] once.
// Product 4: simple product with price 100 -> MUST match [60, 150].
// Product 5: simple product with price 300 -> MUST NOT match [60, 150].
// Product 6: simple product with price 90 -> MUST match [60, 150].
foreach ( array(
	array( 2, '_price', '40' ),
	array( 2, '_price', '200' ),
	array( 3, '_price', '40' ),
	array( 3, '_price', '120' ),
	array( 4, '_price', '100' ),
	array( 5, '_price', '300' ),
	array( 6, '_price', '90' ),
) as list( $pid, $meta_key, $meta_val ) ) {
	$GLOBALS['wpdb']->insert(
		'wp_postmeta',
		array(
			'post_id'    => $pid,
			'meta_key'   => $meta_key,
			'meta_value' => $meta_val,
		)
	);
}

$tests = array(
	'refinement facet hydration batches term lookups into one get_terms call and zero get_term_by calls' => static function (): void {
		$facet = new XFT213_Facet(
			array(
				'id'           => 201,
				'slug'         => 'brand',
				'source'       => 'taxonomy',
				'source_value' => 'product_brand',
			),
			array( '0', 'missing-slug' ),
			array( 'a' )
		);

		$res               = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
		$res->aggregations = array(
			'not_filtered' => array(
				'brand' => array(
					'buckets' => array(
						array( 'key' => 'p', 'doc_count' => 10 ),
						array( 'key' => 'a', 'doc_count' => 8 ),
						array( 'key' => '0', 'doc_count' => 5 ),
						array( 'key' => 'b', 'doc_count' => 3 ),
						array( 'key' => 'deleted-term', 'doc_count' => 1 ),
					),
				),
			),
		);

		$GLOBALS['xft213_get_terms_calls']   = 0;
		$GLOBALS['xft213_get_term_by_calls'] = 0;

		$facet->set_facet_items( $res );

		xfacets_same( 1, $GLOBALS['xft213_get_terms_calls'], 'All bucket and selected slugs must resolve in one batch get_terms() query.' );
		xfacets_same( 0, $GLOBALS['xft213_get_term_by_calls'], 'N+1 get_term_by() calls must not run when batch get_terms() is available.' );

		$rows = array();
		foreach ( $facet->values as $row ) {
			$rows[ (string) $row['slug'] ] = array( $row['label'], $row['count'] );
		}
		// Selected/excluded rows come first ('0', 'a'), then remaining buckets ('p', 'b'); unknown slugs are dropped.
		xfacets_same(
			array(
				'0' => array( 'Zero Brand', 5 ),
				'a' => array( 'A', 8 ),
				'p' => array( 'P', 10 ),
				'b' => array( 'B', 3 ),
			),
			$rows,
			'Batch term hydration changed row ordering, labels, counts, or literal 0 slug handling.'
		);
		xfacets_same( 90, $facet->value_term_ids['0'] ?? null, 'Batch hydration must retain term_id identity for swatches.' );
		xfacets_false( isset( $rows['missing-slug'] ) || isset( $rows['deleted-term'] ), 'Non-existent slugs must remain dropped on non-contextual facets.' );
	},

	'WP fallback range filter uses single-row EXISTS without false-matching split variable prices' => static function (): void {
		$facets = array(
			'price' => new XFT213_Facet(
				array(
					'id'           => 301,
					'slug'         => 'price',
					'type'         => 'range',
					'display_type' => 'slider',
					'source'       => 'woocommerce',
					'source_value' => '_price',
				),
				array( '60', '150' )
			),
			'color' => new XFT213_Facet(
				array(
					'id'           => 302,
					'slug'         => 'color',
					'source'       => 'product_attribute',
					'source_value' => 'pa_color',
				)
			),
		);

		$result = xft213_fallback( $facets );
		// Product 2 (prices 40 & 200) must NOT match [60, 150]; products 3 (120), 4 (100), 6 (90) must match.
		xfacets_same( array( 3, 4, 6 ), $result['ids'], 'Multi-valued _price range filter false-matched split bounds or missed valid products.' );
		xfacets_same( 3, $result['count'], 'Total count disagreed with matched IDs.' );
		xfacets_same( array( 'red' => 2, 'blue' => 1 ), $result['buckets']['color'] ?? array(), 'Unselected attribute counts under price range were wrong.' );
	},

	'WP fallback drops facet JOINs during per-facet aggregations and reuses one base ID scan for unselected facets' => static function (): void {
		$facets = array(
			'cat'   => new XFT213_Facet(
				array(
					'id'           => 401,
					'slug'         => 'cat',
					'source'       => 'taxonomy',
					'source_value' => 'product_cat',
				),
				array( 'a1' )
			),
			'brand' => new XFT213_Facet(
				array(
					'id'           => 402,
					'slug'         => 'brand',
					'source'       => 'taxonomy',
					'source_value' => 'product_brand',
				),
				array( 'a1', 'b' )
			),
			'color' => new XFT213_Facet(
				array(
					'id'           => 403,
					'slug'         => 'color',
					'source'       => 'product_attribute',
					'source_value' => 'pa_color',
				)
			),
			'price' => new XFT213_Facet(
				array(
					'id'           => 404,
					'slug'         => 'price',
					'type'         => 'range',
					'display_type' => 'slider',
					'source'       => 'woocommerce',
					'source_value' => '_price',
				)
			),
		);

		$GLOBALS['wpdb']->log = array();
		$result               = xft213_fallback( $facets );

		// Products carrying cat=a1 AND brand IN (a1, b) are 3, 5, 6 (product 9 is draft).
		xfacets_same( array( 3, 5, 6 ), $result['ids'], 'Multi-facet taxonomy intersection returned wrong products.' );
		xfacets_same( 3, $result['count'], 'Reused base ID count did not match expected total.' );
		xfacets_same( array( 'red' => 2, 'blue' => 1 ), $result['buckets']['color'] ?? array(), 'Color buckets wrong.' );

		$select_distinct_queries = array_values(
			array_filter(
				$GLOBALS['wpdb']->log,
				static fn( $sql ) => str_starts_with( trim( (string) $sql ), 'SELECT DISTINCT p.id' )
			)
		);
		$count_distinct_queries = array_values(
			array_filter(
				$GLOBALS['wpdb']->log,
				static fn( $sql ) => str_starts_with( trim( (string) $sql ), 'SELECT COUNT(DISTINCT(ID))' )
			)
		);

		// Expected SELECT DISTINCT p.id queries:
		// 1) cat agg (brand joined, cat dropped)
		// 2) brand agg (cat joined, brand dropped)
		// 3) 1 shared base ID query reused by BOTH unselected facets (color + price)
		// 4) 1 paginated listing query (LIMIT/OFFSET)
		xfacets_same( 4, count( $select_distinct_queries ), 'Unselected facets did not share one base ID query.' );
		xfacets_same( 0, count( $count_distinct_queries ), 'Redundant COUNT(DISTINCT(ID)) ran despite base IDs already computed.' );

		// Query 0 (cat agg) must NOT carry orphaned tr_cat JOIN; Query 1 (brand agg) must NOT carry orphaned tr_brand JOIN.
		xfacets_not_contains( 'tr_cat', $select_distinct_queries[0], 'Category aggregation leaked its own unconstrained tr_cat JOIN.' );
		xfacets_contains( 'tr_brand', $select_distinct_queries[0], 'Category aggregation dropped the active brand JOIN.' );
		xfacets_not_contains( 'tr_brand', $select_distinct_queries[1], 'Brand aggregation leaked its own unconstrained tr_brand JOIN.' );
		xfacets_contains( 'tr_cat', $select_distinct_queries[1], 'Brand aggregation dropped the active category JOIN.' );
	},
);

xfacets_run( $tests, 'search performance query batching' );

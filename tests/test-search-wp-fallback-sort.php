<?php
/**
 * Verifies WordPress fallback SQL sorting in Free / fallback mode.
 *
 * Every sort value accepted by `xfacets_get_requested_sort()`, plus empty and unexpected values,
 * must resolve to a valid allowlisted ORDER BY clause without referencing non-existent columns
 * or interpolating raw user input.
 *
 * Run with: php tests/test-search-wp-fallback-sort.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

require_once dirname( __DIR__ ) . '/includes/cacheserver/class-xfacets-wp-query.php';
require_once __DIR__ . '/lib/assertions.php';

/**
 * Instantiate XFacets_WP_Query without requiring WordPress option/registry bootstraps.
 *
 * @return XFacets_WP_Query
 */
function xfacets_test_wp_query_sort_instance(): XFacets_WP_Query {
	return ( new ReflectionClass( XFacets_WP_Query::class ) )->newInstanceWithoutConstructor();
}

$tests = array();

$tests['default_and_relevance_sorts_produce_valid_clause'] = static function (): void {
	$query = xfacets_test_wp_query_sort_instance();

	foreach ( array( '', 'relevance', 'relevance-asc', 'relevance-desc', '   ' ) as $sort ) {
		xfacets_same(
			' ORDER BY p.post_parent ASC, p.post_title ASC',
			$query->build_order_clause( $sort ),
			"Unexpected relevance clause for '{$sort}'."
		);
	}
};

$tests['latest_published_date_and_modified_use_real_wp_posts_columns'] = static function (): void {
	$query = xfacets_test_wp_query_sort_instance();

	$cases = array(
		'latest'         => ' ORDER BY p.post_date DESC, p.ID DESC',
		'latest-desc'    => ' ORDER BY p.post_date DESC, p.ID DESC',
		'latest-asc'     => ' ORDER BY p.post_date ASC, p.ID ASC',
		'published'      => ' ORDER BY p.post_date DESC, p.ID DESC',
		'published-asc'  => ' ORDER BY p.post_date ASC, p.ID ASC',
		'published-desc' => ' ORDER BY p.post_date DESC, p.ID DESC',
		'date'           => ' ORDER BY p.post_date DESC, p.ID DESC',
		'modified'       => ' ORDER BY p.post_modified DESC',
		'modified-asc'   => ' ORDER BY p.post_modified ASC',
	);

	foreach ( $cases as $sort => $expected ) {
		$actual = $query->build_order_clause( $sort );
		xfacets_same( $expected, $actual, "Wrong SQL order for '{$sort}'." );
		xfacets_not_contains( 'modified_date', $actual, "Non-existent column leaked for '{$sort}'." );
	}
};

$tests['price_menu_order_popularity_rating_and_title_are_supported'] = static function (): void {
	$query = xfacets_test_wp_query_sort_instance();

	$cases = array(
		'price'           => ' ORDER BY p_meta_lookup.min_price ASC, p.ID ASC',
		'price-asc'       => ' ORDER BY p_meta_lookup.min_price ASC, p.ID ASC',
		'price-desc'      => ' ORDER BY p_meta_lookup.min_price DESC, p.ID DESC',
		'menu_order'      => ' ORDER BY p.menu_order ASC, p.post_title ASC',
		'menu_order-desc' => ' ORDER BY p.menu_order DESC, p.post_title ASC',
		'popularity'      => ' ORDER BY p_meta_lookup.total_sales DESC, p.ID DESC',
		'rating'          => ' ORDER BY p_meta_lookup.average_rating DESC, p_meta_lookup.rating_count DESC',
		'title'           => ' ORDER BY p.post_title ASC',
		'title-desc'      => ' ORDER BY p.post_title DESC',
	);

	foreach ( $cases as $sort => $expected ) {
		xfacets_same( $expected, $query->build_order_clause( $sort ), "Wrong SQL order for '{$sort}'." );
	}
};

$tests['unknown_sort_or_injection_payload_falls_back_safely'] = static function (): void {
	$query = xfacets_test_wp_query_sort_instance();

	xfacets_same(
		' ORDER BY p.post_parent ASC, p.post_title ASC',
		$query->build_order_clause( 'unknown-desc' ),
		'Unknown sort key did not fall back to relevance.'
	);
	xfacets_same(
		' ORDER BY p_meta_lookup.min_price ASC, p.ID ASC',
		$query->build_order_clause( 'price-desc; DROP TABLE wp_posts' ),
		'Unallowlisted sort direction was interpolated into SQL.'
	);
};

xfacets_run( $tests, 'WP fallback SQL sorting' );

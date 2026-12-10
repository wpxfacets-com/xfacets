<?php
/**
 * XFT-213 contextual children on the managed path: the request shape the real query builder
 * produces (pin and branches by term taxonomy ID, a `filters` aggregation keyed `b<N>` in both the
 * `not_filtered` and the per-facet aggregation, no aggregation carried into another facet's
 * wrapper), reserved slugs, and the remap of both `filters` response shapes back to child slugs.
 *
 * Run with: php tests/test-search-contextual-facet-managed.php
 *
 * @package XFacets/Tests
 */

require_once __DIR__ . '/lib/contextual-facet-fixture.php';

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}
}

$xft213_plugin = dirname( __DIR__ );
require_once $xft213_plugin . '/includes/debug/class-xfacets-search-diagnostic-event.php';
require_once $xft213_plugin . '/includes/indexables/class-xfacets-abstract-query-builder.php';
require_once $xft213_plugin . '/includes/indexables/class-xfacets-has-index-name.php';
require_once $xft213_plugin . '/includes/indexables/class-xfacets-product-query-builder.php';
require_once $xft213_plugin . '/includes/gateway/class-xfacets-query-dsl-budget.php';

use XFacets\Indexables\Builders\XFacets_Contextual_Taxonomy_Facet_Builder;
use XFacets\Indexables\XFacets_Product_Query_Builder;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

xft213_install_catalogue();

/** Resolve the facets and build the managed request the way `get_products()` does. */
function xft213_managed( array $facets ): XFacets_Cache_Server_Req {
	XFacets_Facet_Context::resolve( array_values( $facets ) );
	$req         = new XFacets_Cache_Server_Req();
	$req->facets = array_values( $facets );
	$builder     = new XFacets_Product_Query_Builder( new stdClass(), new stdClass() );
	$builder->map_facets_to_server_req( $req );
	$builder->map_aggs_for_server( $req );
	return $req;
}

/** The term taxonomy IDs of a slug list on a taxonomy, sorted. */
function xft213_tt( string $taxonomy, array $slugs ): array {
	$ids = array();
	foreach ( $slugs as $slug ) {
		$ids[] = (int) get_term_by( 'slug', $slug, $taxonomy )->term_taxonomy_id;
	}
	sort( $ids );
	return $ids;
}

function xft213_sorted( array $ids ): array {
	sort( $ids );
	return $ids;
}

/** The envelope the client would send around a body built from the request's parts. */
function xft213_body( XFacets_Cache_Server_Req $req ): string {
	$body = array(
		'post_filter' => $req->filter,
		'aggs'        => $req->aggs,
	);
	return json_encode( array( 'query_contract_version' => 1, 'mapping_version' => 'products-v1', 'body' => $body, 'language' => 'en' ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}

$tests = array(
	'the contextual facet aggregates one b<N> branch filter per child, by term taxonomy ID' => function () {
		foreach ( array_keys( XFT213_TAXONOMIES ) as $taxonomy ) {
			$facets = xft213_recipe( $taxonomy, array( 'p' ), array( 'in' => array( 'a' ) ) );
			$req    = xft213_managed( $facets );
			$field  = 'post_tax.' . $taxonomy . '.term_taxonomy_id';

			$expected = array(
				'b0' => xft213_tt( $taxonomy, array( 'a', 'a1', 'a1a' ) ),
				'b1' => xft213_tt( $taxonomy, array( 'b' ) ),
				'b2' => xft213_tt( $taxonomy, array( 'c' ) ),
			);
			xfacets_same( array( 'a', 'b', 'c' ), array_keys( $facets['sub']->context_children ), "$taxonomy: children order." );
			foreach ( array( 'not_filtered' => $req->aggs['not_filtered']['aggs']['sub'], 'per-facet' => $req->aggs['sub']['aggs']['sub'] ) as $where => $agg ) {
				xfacets_same( array( 'filters' ), array_keys( $agg ), "$taxonomy $where: not a filters aggregation." );
				$actual = array();
				foreach ( $agg['filters']['filters'] as $key => $filter ) {
					$actual[ $key ] = xft213_sorted( $filter['terms'][ $field ] );
				}
				xfacets_same( $expected, $actual, "$taxonomy $where: branch filters." );
			}
			xfacets_same( array( 'sub' ), array_keys( $req->aggs['sub']['aggs'] ), "$taxonomy: the per-facet wrapper carries another facet's aggregation." );
			xfacets_same( array( 'pin' ), array_keys( $req->aggs['pin']['aggs'] ), "$taxonomy: the pin wrapper carries another facet's aggregation." );
		}
	},

	'the pin and the selected child filter by term taxonomy ID, never by slug' => function () {
		$req     = xft213_managed( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ), 'out' => array( 'b' ) ) ) );
		$field   = 'post_tax.product_cat.term_taxonomy_id';
		$must    = $req->filter['bool']['must'];
		$exclude = $req->filter['bool']['must_not'];
		xfacets_same( xft213_tt( 'product_cat', array( 'p', 'a', 'a1', 'a1a', 'b', 'c' ) ), xft213_sorted( $must['pin']['terms'][ $field ] ), 'The pin is not its expanded branch.' );
		xfacets_same( xft213_tt( 'product_cat', array( 'a', 'a1', 'a1a' ) ), xft213_sorted( $must['sub']['terms'][ $field ] ), 'The child is not its branch.' );
		xfacets_same( xft213_tt( 'product_cat', array( 'b' ) ), xft213_sorted( $exclude['sub']['terms'][ $field ] ), 'The excluded child is not its branch.' );
		xfacets_not_contains( 'post_tax.product_cat.slug', json_encode( $req->filter ), 'A slug field reached the managed filters.' );
	},

	'an invalid selection matches nothing and an invalid exclusion removes nothing' => function () {
		$req = xft213_managed( xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a1' ), 'out' => array( 'q' ) ) ) );
		xfacets_same( '{"match_none":{}}', json_encode( $req->filter['bool']['must']['sub'] ), 'A grandchild selection must match nothing.' );
		xfacets_false( isset( $req->filter['bool']['must_not']['sub'] ), 'An out-of-branch exclusion must remove nothing.' );
	},

	'an inert link or a pin without children aggregates nothing' => function () {
		$inert = xft213_managed( xft213_recipe( 'product_cat', array( 'p', 'q' ) ) );
		xfacets_same( '{"filter":{"match_none":{}}}', json_encode( $inert->aggs['not_filtered']['aggs']['sub'] ), 'An inert facet must aggregate nothing.' );
		$leaf = xft213_managed( xft213_recipe( 'product_cat', array( 'b' ) ) );
		xfacets_same( '{"filter":{"match_none":{}}}', json_encode( $leaf->aggs['not_filtered']['aggs']['sub'] ), 'A pin without children must aggregate nothing.' );
		$builder = new XFacets_Contextual_Taxonomy_Facet_Builder();
		xfacets_same( array( 'buckets' => array() ), $builder->remap_es_buckets( $leaf->facets[1], array( 'doc_count' => 0 ) ), 'A filter result must remap to no rows.' );
	},

	'reserved slugs never become keys or values of the body, and the body fits' => function () {
		$reserved = array( 'script', 'index', 'aggs', 'terms', 'size', 'filters', 'xfs-x', '_id', 'b0' );
		$facet    = new XFT213_Facet( array( 'id' => 12, 'slug' => 'sub', 'context_source_facet' => 11 ) );
		$children = array();
		foreach ( $reserved as $i => $slug ) {
			$children[ $slug ] = array( 'slugs' => array( $slug ), 'tt_ids' => array( 100 + $i ) );
		}
		$facet->context_children = $children;
		$builder = new XFacets_Contextual_Taxonomy_Facet_Builder();
		$agg     = $builder->get_es_aggregation( $facet );
		xfacets_same( array( 'b0', 'b1', 'b2', 'b3', 'b4', 'b5', 'b6', 'b7', 'b8' ), array_keys( $agg['filters']['filters'] ), 'Bucket keys must be internal.' );
		$encoded = json_encode( array( 'query_contract_version' => 1, 'mapping_version' => 'products-v1', 'body' => array( 'aggs' => array( 'sub' => $agg ) ), 'language' => 'en' ) );
		$strings = array();
		array_walk_recursive(
			$agg,
			static function ( $value ) use ( &$strings ) {
				if ( is_string( $value ) ) {
					$strings[] = $value;
				}
			}
		);
		xfacets_same( array(), array_values( array_intersect( $strings, $reserved ) ), 'A reserved slug reached the body as a value.' );
		xfacets_true( XFacets_Query_DSL_Budget::check( $encoded )['fits'], 'The reserved-slug body must fit the gateway bounds.' );

		$keyed = array( 'buckets' => array() );
		foreach ( array_keys( $agg['filters']['filters'] ) as $i => $key ) {
			$keyed['buckets'][ $key ] = array( 'doc_count' => $i + 1 );
		}
		$rows = array_column( $builder->remap_es_buckets( $facet, $keyed )['buckets'], 'doc_count', 'key' );
		ksort( $rows );
		$expected = array_combine( $reserved, range( 1, count( $reserved ) ) );
		ksort( $expected );
		xfacets_same( $expected, $rows, 'Reserved slugs must come back as rows.' );
	},

	'remap accepts the keyed object and the keyed:false list, drops zeros, ignores unknown keys' => function () {
		$facets = xft213_recipe( 'product_cat', array( 'p' ) );
		xft213_managed( $facets );
		$builder  = new XFacets_Contextual_Taxonomy_Facet_Builder();
		$expected = array(
			'buckets' => array(
				array( 'key' => 'a', 'doc_count' => 5 ),
				array( 'key' => 'b', 'doc_count' => 1 ),
			),
		);
		$keyed = array( 'buckets' => array( 'b0' => array( 'doc_count' => 5 ), 'b1' => array( 'doc_count' => 1 ), 'b2' => array( 'doc_count' => 0 ), 'b9' => array( 'doc_count' => 3 ), 'x' => array( 'doc_count' => 2 ) ) );
		xfacets_same( $expected, $builder->remap_es_buckets( $facets['sub'], $keyed ), 'Keyed shape.' );
		$list = array( 'buckets' => array( array( 'key' => 'b1', 'doc_count' => 1 ), array( 'key' => 'b2', 'doc_count' => 0 ), array( 'key' => 'b0', 'doc_count' => 5 ), array( 'key' => 'b01', 'doc_count' => 4 ) ) );
		xfacets_same( $expected, $builder->remap_es_buckets( $facets['sub'], $list ), 'List shape.' );
		xfacets_same( array( 'buckets' => array() ), $builder->remap_es_buckets( $facets['sub'], null ), 'A missing result.' );
	},

	'the query builder remaps both result locations once, and leaves other facets alone' => function () {
		$facets = xft213_recipe( 'product_cat', array( 'p' ), array( 'in' => array( 'a' ) ), array(), array(), array( 'red' ) );
		$req    = xft213_managed( $facets );
		$res    = new XFacets_Cache_Server_Res();
		$color  = array( 'buckets' => array( array( 'key' => 'red', 'doc_count' => 3 ) ) );
		$res->aggregations = array(
			'not_filtered' => array(
				'doc_count' => 6,
				'sub'       => array( 'buckets' => array( 'b0' => array( 'doc_count' => 5 ), 'b1' => array( 'doc_count' => 1 ), 'b2' => array( 'doc_count' => 0 ) ) ),
				'color'     => $color,
			),
			'sub'          => array( 'doc_count' => 6, 'sub' => array( 'buckets' => array( 'b0' => array( 'doc_count' => 4 ), 'b1' => array( 'doc_count' => 1 ), 'b2' => array( 'doc_count' => 0 ) ) ) ),
		);
		( new XFacets_Product_Query_Builder( new stdClass(), new stdClass() ) )->remap_es_buckets( $req, $res );
		xfacets_same( array( 'a' => 5, 'b' => 1 ), array_column( $res->aggregations['not_filtered']['sub']['buckets'], 'doc_count', 'key' ), 'not_filtered was not remapped.' );
		xfacets_same( array( 'a' => 4, 'b' => 1 ), array_column( $res->aggregations['sub']['sub']['buckets'], 'doc_count', 'key' ), 'The per-facet result was not remapped.' );
		xfacets_same( $color, $res->aggregations['not_filtered']['color'], 'Another facet changed.' );
		xfacets_same( array( 'a' => 5, 'b' => 1 ), xfacets_map_cache_server_aggs_to_facet_counts( 'sub', array( 'not_filtered' => $res->aggregations['not_filtered'] ) ), 'Hydration does not read the remapped rows.' );
	},
);

xfacets_run( $tests, 'XFT-213 contextual facets (managed request and remap)' );

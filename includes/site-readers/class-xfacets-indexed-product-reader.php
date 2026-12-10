<?php
/**
 * One product's facet values in the managed index against the document WordPress would index.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\Builders\XFacets_Abstract_Facet_Builder;
use XFacets\Indexables\Builders\XFacets_Facet_Builder_Registry;
use XFacets\Indexables\Builders\XFacets_Rating_Facet_Builder;

/**
 * Whether one product is in the managed index of its language and, for every facet of the site's
 * Filters that aggregates a field, which values the index holds against the values of the
 * canonical document WordPress builds for it now.
 *
 * The index side is one aggregation-only query on the product's `post_id` (no `_source`, no
 * hits); the WordPress side is the indexable's own canonical document, read through the same
 * dotted field path the builder aggregates. Only facet values are returned — never titles, SKU,
 * prices as a field of their own, or any other document field.
 */
final class XFacets_Indexed_Product_Reader {

	const MAX_FACETS = 64;

	const MAX_VALUES = 50;

	const MAX_VALUE = 100;

	/**
	 * @param int        $product_id Validated root product ID.
	 * @param string     $language   Validated canonical language of that product.
	 * @param array|null $facets     slug => facet of the default form; read from the form when null.
	 * @return array `{source, unavailable_reason?, indexed, facets, truncated}`.
	 */
	public static function read( int $product_id, string $language, ?array $facets = null ): array {
		$fields = array();
		foreach ( $facets ?? XFacets_Facet_Count_Reader::form_facets() as $slug => $facet ) {
			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			$field   = null === $builder ? null : $builder->get_es_agg_field( $facet );
			if ( null !== $field ) {
				$include  = $builder instanceof XFacets_Abstract_Facet_Builder ? ( $builder->get_es_agg_options( $facet )['include'] ?? null ) : null;
				$fields[] = array(
					'slug'    => (string) $slug,
					'field'   => $field,
					'include' => is_array( $include ) ? array_map( 'strval', $include ) : null,
					// The rating facet aggregates `product_visibility`, which also holds `featured`,
					// `outofstock`, …; only its `rated-N` terms are rating values.
					'rating'  => $builder instanceof XFacets_Rating_Facet_Builder,
				);
			}
		}
		$truncated = self::MAX_FACETS < count( $fields );
		$fields    = array_slice( $fields, 0, self::MAX_FACETS );

		$aggs = array();
		foreach ( $fields as $index => $field ) {
			$terms = array(
				'field' => $field['field'],
				'size'  => self::MAX_VALUES,
			);
			if ( null !== $field['include'] ) {
				$terms['include'] = $field['include'];
			}
			$aggs[ 'f' . $index ] = array( 'terms' => $terms );
		}
		$body = array(
			'size'             => 0,
			'track_total_hits' => true,
			'query'            => array( 'term' => array( 'post_id' => $product_id ) ),
			'aggs'             => array() === $aggs ? new stdClass() : $aggs,
		);

		$result = XFacets_Facet_Candidate_Reader::search( $body, $language );
		if ( is_string( $result ) ) {
			return self::unavailable( $result );
		}

		$document = self::document( $product_id );
		$indexed  = 0 < $result['hits']['total']['value'];
		$rows     = array();
		foreach ( $fields as $index => $field ) {
			$buckets = $result['aggregations'][ 'f' . $index ]['buckets'] ?? null;
			if ( ! is_array( $buckets ) ) {
				return self::unavailable( 'gateway_invalid_response' );
			}
			$in_index = array();
			foreach ( $buckets as $bucket ) {
				$key = is_array( $bucket ) ? ( $bucket['key_as_string'] ?? $bucket['key'] ?? null ) : null;
				if ( is_scalar( $key ) ) {
					$in_index[] = self::value( $key );
				}
			}
			$in_wordpress = self::values_at( $document, explode( '.', $field['field'] ) );
			if ( null !== $field['include'] ) {
				$in_wordpress = array_values( array_intersect( $in_wordpress, $field['include'] ) );
			}
			if ( $field['rating'] ) {
				// The rating builder's own bucket rule (`get_wp_agg_buckets()`), on both sides.
				$rated        = static fn( string $value ): bool => str_starts_with( $value, 'rated-' );
				$in_index     = array_values( array_filter( $in_index, $rated ) );
				$in_wordpress = array_values( array_filter( $in_wordpress, $rated ) );
			}
			if ( in_array( substr( strrchr( $field['field'], '.' ) ?: '', 1 ), array( 'double', 'long' ), true ) ) {
				// Numeric fields: "20.00" in the document is the 20.0 the index returns.
				$numeric      = static fn( string $value ): string => is_numeric( $value ) ? self::value( (float) $value ) : $value;
				$in_index     = array_map( $numeric, $in_index );
				$in_wordpress = array_map( $numeric, $in_wordpress );
			}
			$in_index     = array_values( array_unique( $in_index ) );
			$in_wordpress = array_values( array_unique( $in_wordpress ) );
			sort( $in_index, SORT_STRING );
			sort( $in_wordpress, SORT_STRING );
			$truncated = $truncated || self::MAX_VALUES < count( $in_wordpress ) || self::MAX_VALUES <= count( $in_index );

			$rows[] = array(
				'slug'             => $field['slug'],
				'wordpress_values' => self::cap( $in_wordpress ),
				'indexed_values'   => self::cap( $in_index ),
				'match'            => $in_index === $in_wordpress,
			);
		}

		return array(
			'source'    => 'gateway',
			'indexed'   => $indexed,
			'facets'    => $rows,
			'truncated' => $truncated,
		);
	}

	/** The payload of a call that compared nothing. */
	public static function unavailable( string $reason ): array {
		return array(
			'source'             => 'unavailable',
			'unavailable_reason' => $reason,
			'indexed'            => null,
			'facets'             => array(),
			'truncated'          => false,
		);
	}

	/** The canonical document the indexer would send for this product now, or an empty one. */
	private static function document( int $product_id ): array {
		$indexable = xfacets_factory_create_indexable( 'product' );
		$documents = null === $indexable ? array() : $indexable->prepare_gateway_documents( array( $product_id ) );
		$document  = is_array( $documents ) ? ( $documents[0]['document'] ?? null ) : null;

		return is_array( $document ) ? $document : array();
	}

	/**
	 * Scalar values at a dotted path, stepping through lists the way Elasticsearch flattens them.
	 *
	 * @param mixed    $node
	 * @param string[] $path
	 * @return string[]
	 */
	private static function values_at( $node, array $path ): array {
		if ( is_array( $node ) && array_is_list( $node ) ) {
			$values = array();
			foreach ( $node as $item ) {
				$values = array_merge( $values, self::values_at( $item, $path ) );
			}

			return $values;
		}
		if ( array() === $path ) {
			return is_scalar( $node ) ? array( self::value( $node ) ) : array();
		}
		$key = array_shift( $path );

		return is_array( $node ) && array_key_exists( $key, $node ) ? self::values_at( $node[ $key ], $path ) : array();
	}

	/** One comparable value: booleans as Elasticsearch prints them, numbers without padding. */
	private static function value( $scalar ): string {
		if ( is_bool( $scalar ) ) {
			return $scalar ? 'true' : 'false';
		}
		if ( is_float( $scalar ) && floor( $scalar ) === $scalar && abs( $scalar ) < 1e15 ) {
			return (string) (int) $scalar;
		}

		return (string) $scalar;
	}

	/** @param string[] $values */
	private static function cap( array $values ): array {
		return array_map( static fn( string $value ): string => XFacets_MCP_Envelope::text( $value, self::MAX_VALUE ), array_slice( $values, 0, self::MAX_VALUES ) );
	}
}

<?php
/**
 * Submitted-search envelope and result policy.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

/** Site opt-in policy; capability and server authorization remain separate requirements. */
final class XFacets_Submitted_Search_Adapter {

	const CAPABILITY        = 'submitted_hybrid_v1';
	const WINDOW_CAPABILITY = 'submitted_hybrid_window_v2';

	/** Local v2 transport allows the gateway's cooperative 35s deadline plus reply margin. */
	const TRANSPORT_TIMEOUT = 40;

	/**
	 * Build v2 only after a fresh, validated status advertises exact support.
	 *
	 * @param array  $envelope   Unchanged lexical envelope.
	 * @param array  $status     Validated gateway status.
	 * @param string $expression Server-selected submitted Global Search Bar expression.
	 * @return array
	 */
	public function envelope( array $envelope, array $status, string $expression ): array {
		if ( true !== ( $status['capabilities'][ self::CAPABILITY ] ?? null ) ) {
			return $envelope;
		}
		$body    = $envelope['body'] ?? array();
		$version = 1;
		if ( true === ( $status['capabilities'][ self::WINDOW_CAPABILITY ] ?? null )
			&& $this->recognizes_storefront( $body, $expression, 2 )
			&& ! $this->recognizes_storefront( $body, $expression ) ) {
			$version = 2;
		}
		$envelope['query_contract_version'] = 2;
		$envelope['semantic']               = array(
			'contract_version' => $version,
			'surface'          => 'submitted_global_v1',
			'expression'       => $expression,
		);
		return $envelope;
	}

	/**
	 * Validate mode/window metadata against the exact requested page and public hits.
	 *
	 * @param array  $response         Gateway envelope, before legacy public-result validation.
	 * @param array  $request          Complete original lexical body.
	 * @param string $expression       Exact submitted expression.
	 * @param int    $semantic_version Semantic contract selected in the actual outbound envelope.
	 * @return bool
	 */
	public function valid_response( array $response, array $request, string $expression, int $semantic_version = 1 ): bool {
		if ( ! in_array( $semantic_version, array( 1, 2 ), true )
			|| ( 2 === $semantic_version && ! $this->recognizes_storefront( $request, $expression, 2 ) ) ) {
			return false;
		}
		$search = $response['search'] ?? null;
		if ( ! $this->private_fields_absent( $response ) || ! is_array( $search ) || ! $this->exact_keys( $search, array( 'mode', 'reason', 'window' ) ) ) {
			return false;
		}
		if ( 'lexical' === $search['mode'] ) {
			return null === $search['window'] && in_array(
				$search['reason'],
				array( 'unsupported_profile', 'unsupported_window', 'mapping_unavailable', 'coverage_incomplete', 'semantic_unavailable', 'identity_changed' ),
				true
			);
		}
		$window = $search['window'];
		$from   = $request['from'] ?? 0;
		$size   = $request['size'] ?? 10;
		$hits   = $response['result']['hits'] ?? null;
		if ( 'hybrid' !== $search['mode'] || null !== $search['reason']
			|| ! $this->recognizes( $request, $expression, $semantic_version )
			|| ! is_array( $window ) || ! $this->exact_keys( $window, array( 'limit', 'available', 'returned', 'has_more', 'catalogue_total' ) )
			|| 100 !== $window['limit'] || null !== $window['catalogue_total']
			|| ! is_int( $window['available'] ) || 0 > $window['available'] || 100 < $window['available']
			|| ! is_int( $window['returned'] ) || ! is_bool( $window['has_more'] )
			|| ! $this->valid_window( $request, $semantic_version )
			|| ! is_array( $hits ) || ! is_array( $hits['hits'] ?? null )
			|| array() !== ( $response['result']['aggregations'] ?? null )
		) {
			return false;
		}
		$returned = min( $size, max( 0, $window['available'] - $from ) );
		return $returned === $window['returned']
			&& $returned === count( $hits['hits'] )
			&& array(
				'value'    => $window['available'],
				'relation' => 'gte',
			) == ( $hits['total'] ?? null )
			&& ( $from + $returned < $window['available'] ) === $window['has_more'];
	}

	/**
	 * Refuse reserved vector/identity keys even when nested or dotted by a remote response.
	 *
	 * @param mixed $value Untrusted decoded response value.
	 * @param int   $depth Current object/list depth.
	 * @return bool
	 */
	private function private_fields_absent( $value, int $depth = 0 ): bool {
		if ( 32 < $depth ) {
			return false;
		}
		if ( ! is_array( $value ) ) {
			return true;
		}
		$reserved = array( 'xfs_ai_embedding_v1', 'xfs_ai_search_vector_v1', 'xfs_ai_search_identity_v1' );
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && array_intersect( explode( '.', strtolower( $key ) ), $reserved ) ) {
				return false;
			}
			if ( ! $this->private_fields_absent( $item, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Recognize only the selected standard storefront or legacy synthetic profile.
	 *
	 * @param array  $request    Complete lexical body.
	 * @param string $expression Exact submitted expression.
	 * @param int    $semantic_version Selected semantic contract.
	 * @return bool
	 */
	private function recognizes( array $request, string $expression, int $semantic_version ): bool {
		if ( 2 === $semantic_version ) {
			return $this->recognizes_storefront( $request, $expression, 2 );
		}
		if ( $this->recognizes_storefront( $request, $expression ) ) {
			return true;
		}
		$prepared = preg_replace( '/[\p{Z}\s\p{Cc}]+/u', ' ', wp_strip_all_tags( $expression ) );
		$prepared = trim( $prepared ?? '' );
		if ( '' === $prepared || preg_match_all( '/./us', $prepared ) > 100 ) {
			return false;
		}
		unset( $request['from'], $request['size'] );
		$fields   = array( 'post_title^5', 'post_excerpt^2', 'post_content^2' );
		$expected = array(
			'query'            => array(
				'multi_match' => array(
					'query'  => $expression,
					'fields' => $fields,
				),
			),
			'track_total_hits' => true,
		);
		return $request == $expected
			&& true === ( $request['track_total_hits'] ?? null )
			&& $expression === ( $request['query']['multi_match']['query'] ?? null )
			&& $fields === ( $request['query']['multi_match']['fields'] ?? null );
	}

	/**
	 * Complete standard Global Search Bar factory; opaque aggregations stay lexical-only.
	 *
	 * @param array  $request Complete original lexical body.
	 * @param string $expression Exact submitted expression.
	 * @param int    $semantic_version Selected semantic contract; v2 widens storefront windows.
	 * @return bool
	 */
	public function recognizes_storefront( array $request, string $expression, int $semantic_version = 1 ): bool {
		$prepared = trim( preg_replace( '/[\p{Z}\s\p{Cc}]+/u', ' ', wp_strip_all_tags( $expression ) ) ?? '' );
		if ( '' === $prepared || preg_match_all( '/./us', $prepared ) > 100
			|| ! $this->valid_window( $request, $semantic_version, true )
			|| ( array_key_exists( 'track_total_hits', $request ) && true !== $request['track_total_hits'] ) ) {
			return false;
		}
		unset( $request['from'], $request['size'], $request['aggs'], $request['track_total_hits'] );
		$fields  = array( 'post_title^5', 'post_excerpt^2', 'post_content^2' );
		$clauses = array(
			array(
				'multi_match' => array(
					'query'  => $expression,
					'type'   => 'phrase',
					'fields' => $fields,
					'boost'  => 4,
				),
			),
			array(
				'multi_match' => array(
					'query'     => $expression,
					'fields'    => $fields,
					'boost'     => 2,
					'fuzziness' => 0,
					'operator'  => 'and',
				),
			),
			array(
				'multi_match' => array(
					'query'          => $expression,
					'type'           => 'phrase_prefix',
					'fields'         => $fields,
					'boost'          => 1.5,
					'max_expansions' => 50,
				),
			),
			array(
				'multi_match' => array(
					'fields'    => $fields,
					'query'     => $expression,
					'fuzziness' => 'AUTO',
				),
			),
		);
		foreach ( array( false, true ) as $hide_out_of_stock ) {
			$excluded = array( 'exclude-from-catalog', 'exclude-from-search' );
			if ( $hide_out_of_stock ) {
				$excluded[] = 'outofstock';
			}
			$expected = array(
				'sort'        => array( array( '_score' => array( 'order' => 'desc' ) ) ),
				'_source'     => array( 'includes' => array( 'post_id' ) ),
				'post_filter' => array(
					'bool' => array(
						'must'     => array( array( 'term' => array( 'post_status' => 'publish' ) ) ),
						'must_not' => array( array( 'terms' => array( 'post_tax.product_visibility.slug' => $excluded ) ) ),
					),
				),
				'query'       => array(
					'bool' => array(
						'should'               => $clauses,
						'minimum_should_match' => 1,
					),
				),
			);
			if ( $this->ordered( $request ) === $this->ordered( $expected ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Keep legacy windows unchanged; v2 permits an aligned final partial storefront slice.
	 *
	 * @param array $request Complete original lexical body.
	 * @param int   $semantic_version Selected semantic contract.
	 * @param bool  $storefront Whether the stricter storefront page alignment applies.
	 * @return bool
	 */
	private function valid_window( array $request, int $semantic_version, bool $storefront = false ): bool {
		$from = array_key_exists( 'from', $request ) ? $request['from'] : 0;
		$size = array_key_exists( 'size', $request ) ? $request['size'] : 10;
		if ( 1 === $semantic_version ) {
			$from = $from ?? 0;
			$size = $size ?? 10;
		}
		if ( ! is_int( $from ) || 0 > $from || ! is_int( $size ) || 1 > $size ) {
			return false;
		}
		if ( 2 === $semantic_version ) {
			return 48 >= $size && 100 > $from && 0 === $from % $size;
		}
		return 1 === $semantic_version && 20 >= $size && $from <= 100 - $size
			&& ( ! $storefront || ( in_array( $size, array( 1, 2, 4, 5, 10, 20 ), true ) && 0 === $from % $size ) );
	}

	/** Preserve scalar/list types while normalizing JSON object key order for comparison only. */
	private function ordered( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = $this->ordered( $item );
		}
		return $value;
	}

	/**
	 * Compare object keys without depending on JSON property order.
	 *
	 * @param array $value    Decoded object.
	 * @param array $expected Allowed keys.
	 * @return bool
	 */
	private function exact_keys( array $value, array $expected ): bool {
		$keys = array_keys( $value );
		sort( $keys );
		sort( $expected );
		return $keys === $expected;
	}
}

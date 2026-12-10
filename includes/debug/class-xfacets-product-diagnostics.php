<?php
/**
 * Bounded "why is this product missing?" diagnostics for the Query Debugger.
 *
 * @package XFacets/Debug
 */

defined( 'ABSPATH' ) || exit;

/**
 * Explains one product against one captured listing or executed experiment.
 *
 * Every Elasticsearch fact comes from a fresh, product-specific `_search` probe sent through the
 * existing gateway client in the receipt's slot and catalogue language: no explain/profile, no
 * other route, no hook re-application. Original evidence (the products the listing returned and
 * the ones WooCommerce rendered) comes only from the receipt and is never inferred from a probe.
 *
 * Bodies are evaluated with their own boolean and nested semantics. A clause is only taken apart
 * where its meaning is a plain AND (`bool` with `must`, `filter` and `must_not` only); each part is
 * then evaluated whole, so every independently failing condition is reported. A clause identical
 * to one the standard builder produced keeps that facet or base-rule label; anything else is a
 * custom clause. A failed, rejected, timed-out or unbudgeted probe is reported as unknown — never
 * as absence or exclusion.
 */
final class XFacets_Product_Diagnostics {

	/** Gateway probes per Check. */
	const MAX_PROBES = 6;

	/** Seconds per Check, including every probe's transport time. */
	const MAX_SECONDS = 20.0;

	/** Largest result window searched for the product's position. */
	const POSITION_WINDOW = 10000;

	/** Smallest result window searched for the product's position. */
	const MIN_POSITION_WINDOW = 1000;

	/** Condition aggregations per probe, under the gateway's 100-aggregation limit. */
	const CONDITIONS_PER_PROBE = 90;

	/** SKU candidates examined for an exact match. */
	const MAX_SKU_CANDIDATES = 100;

	/** Errors after which no further probe can succeed. */
	const STOP_CODES = array( 'xfacets_debug_budget', 'xfacets_gateway_debug_budget', 'xfacets_gateway_debug_evidence_expired', 'xfacets_gateway_disabled', 'xfacets_gateway_missing_assignment', 'xfacets_gateway_partition_sync_required', 'xfacets_gateway_query_dsl_unavailable', 'xfacets_gateway_transport_failed', 'xfacets_gateway_invalid_language' );

	/** @var XFacets_Gateway_Client */
	private $client;

	/** @var callable */
	private $clock;

	/** @var float */
	private float $deadline = 0.0;

	/** @var float */
	private float $started = 0.0;

	/** @var array[] */
	private array $probes = array();

	/** @var bool */
	private bool $stopped = false;

	/**
	 * @param XFacets_Gateway_Client $client Scoped gateway client.
	 * @param callable|null          $clock  Seconds as float, for tests.
	 */
	public function __construct( $client, ?callable $clock = null ) {
		$this->client = $client;
		$this->clock  = $clock ?? static fn() => microtime( true );
	}

	/**
	 * Resolve an exact product ID or SKU through WooCommerce CRUD.
	 *
	 * @param string $kind  `id` or `sku`.
	 * @param string $value Exact value.
	 * @return array|WP_Error Identity with `state` resolved, not_found, ambiguous, identity_unknown or parent_missing.
	 */
	public static function resolve( string $kind, string $value ) {
		$identity = array(
			'kind'  => $kind,
			'value' => $value,
		);
		if ( 'id' === $kind ) {
			if ( 1 !== preg_match( '/^[1-9][0-9]{0,9}$/', $value ) ) {
				return new WP_Error( 'xfacets_debug_identity', __( 'Enter a product ID as a whole number, for example 123.', 'xfacets' ), array( 'status' => 400 ) );
			}
			$product = wc_get_product( (int) $value );
		} elseif ( 'sku' === $kind ) {
			if ( '' === $value || 100 < strlen( $value ) || 1 === preg_match( '/[\x00-\x1f\x7f]/', $value ) ) {
				return new WP_Error( 'xfacets_debug_identity', __( 'Enter the exact SKU, at most 100 characters.', 'xfacets' ), array( 'status' => 400 ) );
			}
			$candidates = wc_get_products(
				array(
					'sku'    => $value,
					'type'   => array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) ),
					'status' => array_keys( get_post_stati() ),
					'limit'  => self::MAX_SKU_CANDIDATES,
					'return' => 'objects',
				)
			);
			$exact      = array_values(
				array_filter(
					(array) $candidates,
					static fn( $candidate ) => is_object( $candidate ) && $value === $candidate->get_sku( 'edit' )
				)
			);
			if ( 1 < count( $exact ) ) {
				return $identity + array(
					'state'         => 'ambiguous',
					'candidate_ids' => array_map( static fn( $candidate ) => (int) $candidate->get_id(), $exact ),
				);
			}
			if ( self::MAX_SKU_CANDIDATES <= count( (array) $candidates ) ) {
				// Another exact match may sit beyond the examined candidates.
				return $identity + array( 'state' => 'identity_unknown' );
			}
			$product = $exact[0] ?? false;
		} else {
			return new WP_Error( 'xfacets_debug_identity', __( 'Choose ID or SKU.', 'xfacets' ), array( 'status' => 400 ) );
		}

		if ( ! is_object( $product ) ) {
			return $identity + array( 'state' => 'not_found' );
		}

		$variation = $product->is_type( 'variation' );
		$root_id   = $variation ? (int) $product->get_parent_id() : (int) $product->get_id();
		$root      = $variation ? wc_get_product( $root_id ) : $product;
		if ( ! is_object( $root ) || $root->is_type( 'variation' ) ) {
			return $identity + array(
				'state'   => 'parent_missing',
				'id'      => (int) $product->get_id(),
				'root_id' => $root_id,
			);
		}

		return $identity + array(
			'state'              => 'resolved',
			'id'                 => (int) $product->get_id(),
			'name'               => wp_strip_all_tags( (string) $product->get_name( 'edit' ) ),
			'type'               => (string) $product->get_type(),
			'variation'          => $variation,
			'root_id'            => $root_id,
			'root_type'          => (string) $root->get_type(),
			'status'             => (string) $product->get_status( 'edit' ),
			'root_status'        => (string) $root->get_status( 'edit' ),
			'catalog_visibility' => (string) $root->get_catalog_visibility( 'edit' ),
			'stock_status'       => (string) $root->get_stock_status( 'edit' ),
			'visible_now'        => (bool) $root->is_visible(),
			'variation_visible'  => $variation && method_exists( $product, 'variation_is_visible' ) ? (bool) $product->variation_is_visible() : null,
		);
	}

	/**
	 * Diagnose one resolved product against a verified receipt record.
	 *
	 * @param array $record   Verified capture or executed-experiment record.
	 * @param array $identity Result of `resolve()`.
	 * @return array
	 */
	public function check( array $record, array $identity ): array {
		$this->started  = ( $this->clock )();
		$this->deadline = $this->started + self::MAX_SECONDS;
		$this->probes   = array();
		$this->stopped  = false;

		$execution = (array) ( $record['execution'] ?? array() );
		$out       = array(
			'context'         => 'experiment' === ( $record['kind'] ?? '' ) ? 'experiment' : 'capture',
			'receipt_id'      => (string) ( $record['id'] ?? '' ),
			'language'        => (string) ( $record['language'] ?? '' ),
			'slot'            => $record['slot'] ?? null,
			'identity'        => $identity,
			'body_source'     => 'none',
			'original'        => array(
				'path'       => (string) ( $execution['path'] ?? 'unavailable' ),
				'in_results' => null,
				'position'   => null,
				'rendering'  => 'not_applicable',
			),
			'fresh'           => array(
				'presence'           => 'not_checked',
				'variation_presence' => 'not_checked',
				'eligibility'        => 'not_checked',
				'conditions'         => array(),
				'position'           => null,
			),
			'verdict'         => 'unknown',
			'failures'        => array(),
			'complete'        => false,
			'partial_reasons' => array(),
			'probes'          => array(),
			'budget'          => array(),
		);

		if ( 'resolved' !== ( $identity['state'] ?? '' ) ) {
			$out['verdict']  = (string) ( $identity['state'] ?? 'unknown' );
			$out['complete'] = in_array( $out['verdict'], array( 'not_found', 'ambiguous' ), true );
			return $this->finish( $out );
		}

		$root  = (int) $identity['root_id'];
		$child = $identity['variation'] ? (int) $identity['id'] : 0;
		$this->original( $out, $record, $root );

		$sent     = ! empty( $execution['sent'] ) || 'experiment' === $out['context'];
		$filtered = ! $sent && is_string( $record['filtered'] ?? null ) ? $record['filtered'] : null;
		$text     = $sent ? ( $record['final'] ?? null ) : ( $filtered ?? ( $record['generated'] ?? null ) );
		$body     = is_string( $text ) ? json_decode( $text ) : null;
		if ( ! $body instanceof stdClass ) {
			$out['partial_reasons'][] = 'body_unavailable';
			$this->verdict( $out );
			return $this->finish( $out );
		}
		if ( 'experiment' === $out['context'] ) {
			$out['body_source'] = 'executed_experiment';
		} elseif ( 'gateway' === $out['original']['path'] ) {
			$out['body_source'] = 'executed';
		} elseif ( $sent ) {
			$out['body_source'] = 'attempted';
		} else {
			$out['body_source'] = null !== $filtered ? 'filtered_unsent' : 'generated_only';
		}
		if ( 'generated_only' === $out['body_source'] && has_filter( 'xfacets_search_query_dsl' ) ) {
			// WordPress served the listing, so the final filter never ran on this body.
			$out['partial_reasons'][] = 'hook_not_applied';
		}
		if ( 'capture' === $out['context'] && 'wordpress' === ( $execution['served_by'] ?? '' ) ) {
			// Original evidence comes from WordPress; the probes ask managed search.
			$out['partial_reasons'][] = 'engine_differs';
		}
		$body     = get_object_vars( $body );
		$language = $out['language'];
		if ( '' === $language ) {
			$out['partial_reasons'][] = 'language_unknown';
			$this->verdict( $out );
			return $this->finish( $out );
		}

		// 1. Indexed presence of the root document (and of the variation inside it).
		$presence = $this->presence_body( $root, $child );
		$response = $this->probe( 'indexed_presence', $presence, $language );
		if ( is_array( $response ) ) {
			$out['fresh']['presence'] = $this->contains( $response, $root ) ? 'present' : 'absent';
			if ( $child ) {
				$count                              = $response['result']['aggregations']['xfacets_variation']['xfacets_match']['doc_count'] ?? null;
				$out['fresh']['variation_presence'] = 'absent' === $out['fresh']['presence'] ? 'absent' : ( is_int( $count ) ? ( 0 < $count ? 'present' : 'absent' ) : 'unknown' );
			}
		} else {
			$out['fresh']['presence']           = 'unknown';
			$out['fresh']['variation_presence'] = $child ? 'unknown' : 'not_checked';
		}
		if ( 'absent' === $out['fresh']['presence'] ) {
			$this->verdict( $out );
			return $this->finish( $out );
		}

		// 2. Eligibility under the whole effective query, post_filter and min_score.
		$response = $this->probe( 'eligibility', $this->eligibility_body( $body, $root ), $language );
		if ( is_array( $response ) ) {
			$out['fresh']['eligibility'] = $this->contains( $response, $root ) ? 'eligible' : 'excluded';
			if ( 'eligible' === $out['fresh']['eligibility'] && 'unknown' === $out['fresh']['presence'] ) {
				$out['fresh']['presence'] = 'present';
			}
		} else {
			$out['fresh']['eligibility'] = 'unknown';
		}

		// 3. Every top-level condition, each kept whole, when the document exists.
		if ( 'present' === $out['fresh']['presence'] ) {
			$this->conditions( $out, $body, (array) ( $record['provenance'] ?? array() ), $root, $language );
		}

		// 4. Position in the same order, for an eligible product.
		if ( 'eligible' === $out['fresh']['eligibility'] ) {
			$this->position( $out, $body, $root, $language );
		}

		if ( false !== strpos( (string) $text, '"path":"children"' ) ) {
			// A nested predicate over variations matched the parent through some child; which one is unknown.
			$out['partial_reasons'][] = 'variation_child_unknown';
		}

		$this->verdict( $out );
		return $this->finish( $out );
	}

	/**
	 * Original evidence from the receipt itself.
	 *
	 * @param array $out    Diagnosis.
	 * @param array $record Receipt record.
	 * @param int   $root   Root product ID.
	 * @return void
	 */
	private function original( array &$out, array $record, int $root ): void {
		$result = (array) ( $record['result'] ?? array() );
		$ids    = array_map( 'intval', (array) ( $result['ids'] ?? array() ) );
		$index  = array_search( $root, $ids, true );
		if ( false !== $index ) {
			$out['original']['in_results'] = true;
			$out['original']['position']   = (int) ( $record['selection']['offset'] ?? 0 ) + (int) $index + 1;
		} elseif ( null !== ( $result['count'] ?? null ) ) {
			$out['original']['in_results'] = ! empty( $result['ids_complete'] ) ? false : null;
		}

		if ( 'experiment' === $out['context'] ) {
			$out['original']['rendering'] = 'not_rendered_experiment';
			return;
		}
		if ( true !== $out['original']['in_results'] ) {
			return;
		}
		$render = (array) ( $record['render'] ?? array() );
		$loop   = array_map( 'intval', (array) ( $render['loop_ids'] ?? array() ) );
		$shown  = array_map( 'intval', (array) ( $render['rendered_ids'] ?? array() ) );
		if ( in_array( $root, $shown, true ) ) {
			$out['original']['rendering'] = 'rendered';
		} elseif ( ! empty( $render['observed'] ) && in_array( $root, $loop, true ) ) {
			// The template rendered other products of this loop, but not this one.
			$out['original']['rendering'] = 'excluded_by_template';
		} elseif ( ! empty( $render['observed'] ) && array() !== $loop ) {
			$out['original']['rendering'] = 'not_reached_by_loop';
		} else {
			$out['original']['rendering'] = 'unobserved';
		}
	}

	/**
	 * Evaluate each top-level AND condition with one filter aggregation on the product's document.
	 *
	 * @param array  $out        Diagnosis.
	 * @param array  $body       Parsed body.
	 * @param array  $provenance Standard clauses of the capture.
	 * @param int    $root       Root product ID.
	 * @param string $language   Catalogue language.
	 * @return void
	 */
	private function conditions( array &$out, array $body, array $provenance, int $root, string $language ): void {
		$conditions = array();
		foreach ( array( 'query', 'post_filter' ) as $location ) {
			if ( ! isset( $body[ $location ] ) ) {
				continue;
			}
			$conditions = array_merge( $conditions, $this->split( $body[ $location ], $location ) );
		}
		if ( isset( $body['min_score'] ) ) {
			$out['partial_reasons'][] = 'score_threshold';
		}
		if ( array() === $conditions ) {
			return;
		}

		$labels = array();
		foreach ( $provenance as $row ) {
			if ( is_array( $row ) && is_string( $row['clause'] ?? null ) ) {
				$labels[ $row['location'] . '|' . $row['clause'] ] = $row;
			}
		}
		foreach ( $conditions as &$condition ) {
			$json      = XFacets_Query_Debugger::encode( $condition['clause'] );
			$key       = ( 'query' === $condition['location'] ? 'query' : 'post_filter.' . $condition['polarity'] ) . '|' . $json;
			$standard  = $labels[ $key ] ?? null;
			$condition = array(
				'label'    => $standard ? $standard['label'] : $condition['path'] ?? $condition['location'],
				'role'     => $standard ? $standard['role'] : 'custom',
				'facet'    => $standard ? $standard['facet'] : '',
				'location' => $condition['path'] ?? $condition['location'],
				'polarity' => $condition['polarity'],
				'clause'   => $condition['clause'],
				'matches'  => null,
				'passes'   => null,
			);
		}
		unset( $condition );

		foreach ( array_chunk( array_keys( $conditions ), self::CONDITIONS_PER_PROBE ) as $chunk ) {
			$aggs = array();
			foreach ( $chunk as $index ) {
				$aggs[ 'xfacets_c' . $index ] = array( 'filter' => $conditions[ $index ]['clause'] );
			}
			$response = $this->probe(
				'conditions',
				array(
					'query' => array( 'term' => array( 'post_id' => $root ) ),
					'size'  => 0,
					'aggs'  => $aggs,
				),
				$language
			);
			foreach ( $chunk as $index ) {
				$count = is_array( $response ) ? ( $response['result']['aggregations'][ 'xfacets_c' . $index ]['doc_count'] ?? null ) : null;
				if ( is_int( $count ) ) {
					$conditions[ $index ]['matches'] = 0 < $count;
					$conditions[ $index ]['passes']  = 'must_not' === $conditions[ $index ]['polarity'] ? 0 === $count : 0 < $count;
				}
			}
		}

		foreach ( $conditions as $condition ) {
			unset( $condition['clause'] );
			$out['fresh']['conditions'][] = $condition;
			if ( false === $condition['passes'] ) {
				$out['failures'][] = $condition['label'];
			} elseif ( null === $condition['passes'] ) {
				$out['partial_reasons'][] = 'condition_unknown';
			}
		}
	}

	/**
	 * Top-level AND parts of a clause. A clause whose meaning is not a plain AND — `should`,
	 * `minimum_should_match`, any other query type — is one condition, evaluated whole.
	 *
	 * @param mixed  $clause   Clause.
	 * @param string $location `query` or `post_filter`.
	 * @return array[]
	 */
	private function split( $clause, string $location ): array {
		$whole = array(
			array(
				'location' => $location,
				'polarity' => 'must',
				'clause'   => $clause,
				'path'     => $location,
			),
		);
		if ( ! $clause instanceof stdClass ) {
			return $whole;
		}
		$top = get_object_vars( $clause );
		if ( array( 'bool' ) !== array_keys( $top ) || ! $top['bool'] instanceof stdClass ) {
			return $whole;
		}
		$bool = get_object_vars( $top['bool'] );
		if ( array() === $bool || array() !== array_diff( array_keys( $bool ), array( 'must', 'filter', 'must_not', 'boost' ) ) ) {
			return $whole;
		}

		$parts = array();
		foreach ( array( 'must', 'filter', 'must_not' ) as $occur ) {
			if ( ! isset( $bool[ $occur ] ) ) {
				continue;
			}
			$items = is_array( $bool[ $occur ] ) ? $bool[ $occur ] : array( $bool[ $occur ] );
			foreach ( array_values( $items ) as $index => $item ) {
				$parts[] = array(
					'location' => $location,
					'polarity' => 'must_not' === $occur ? 'must_not' : 'must',
					'clause'   => $item,
					'path'     => sprintf( '%s.bool.%s[%d]', $location, $occur, $index ),
				);
			}
		}

		return $parts;
	}

	/**
	 * Rank of an eligible product in the same order, within a bounded window.
	 *
	 * @param array  $out      Diagnosis.
	 * @param array  $body     Parsed body.
	 * @param int    $root     Root product ID.
	 * @param string $language Catalogue language.
	 * @return void
	 */
	private function position( array &$out, array $body, int $root, string $language ): void {
		$from   = is_int( $body['from'] ?? null ) ? $body['from'] : 0;
		$size   = is_int( $body['size'] ?? null ) ? $body['size'] : 10;
		$window = min( self::POSITION_WINDOW, max( self::MIN_POSITION_WINDOW, $from + $size ) );
		$probe  = $body;
		unset( $probe['aggs'], $probe['aggregations'] );
		$probe['from']    = 0;
		$probe['size']    = $window;
		$probe['_source'] = array( 'includes' => array( 'post_id' ) );

		$response = $this->probe( 'position', $probe, $language );
		if ( ! is_array( $response ) ) {
			$out['partial_reasons'][] = 'position_unknown';
			return;
		}
		$rank = null;
		foreach ( $response['result']['hits']['hits'] as $index => $hit ) {
			if ( $root === ( $hit['_source']['post_id'] ?? null ) ) {
				$rank = (int) $index;
				break;
			}
		}
		$out['fresh']['position'] = array(
			'rank'           => null === $rank ? null : $rank + 1,
			'page'           => null !== $rank && 0 < $size ? intdiv( $rank, $size ) + 1 : null,
			'page_size'      => $size,
			'window'         => $window,
			'in_page'        => null !== $rank && $rank >= $from && $rank < $from + $size,
			'requested_page' => 0 < $size ? intdiv( $from, $size ) + 1 : 1,
			'total'          => $response['result']['hits']['total']['value'],
		);
	}

	/**
	 * Final conclusion from the collected evidence.
	 *
	 * @param array $out Diagnosis.
	 * @return void
	 */
	private function verdict( array &$out ): void {
		$fresh     = $out['fresh'];
		$rendering = $out['original']['rendering'];
		if ( in_array( $rendering, array( 'excluded_by_template', 'not_reached_by_loop' ), true ) ) {
			// The original listing returned it and WordPress did not render it: no probe is needed.
			$out['verdict'] = 'wordpress_excluded';
			if ( 'absent' === $fresh['presence'] || 'excluded' === $fresh['eligibility'] ) {
				$out['partial_reasons'][] = 'changed_since_capture';
			}
		} elseif ( 'absent' === $fresh['presence'] ) {
			$out['verdict'] = 'index_absent';
			if ( true === $out['original']['in_results'] ) {
				$out['partial_reasons'][] = 'changed_since_capture';
			}
		} elseif ( 'excluded' === $fresh['eligibility'] && 'present' !== $fresh['presence'] ) {
			// Not matching could still mean not indexed: presence itself is unknown.
			$out['verdict']           = 'unknown';
			$out['partial_reasons'][] = 'presence_unknown';
		} elseif ( 'excluded' === $fresh['eligibility'] ) {
			$out['verdict'] = 'query_excluded';
			if ( array() === $out['failures'] && ! in_array( 'condition_unknown', $out['partial_reasons'], true ) ) {
				$out['partial_reasons'][] = 'exclusion_unattributed';
			}
		} elseif ( 'eligible' === $fresh['eligibility'] ) {
			if ( array() !== $out['failures'] ) {
				$out['partial_reasons'][] = 'attribution_inconsistent';
			}
			$position = $fresh['position'];
			if ( null === $position ) {
				$out['verdict'] = 'eligible';
			} elseif ( $position['in_page'] ) {
				$out['verdict'] = 'eligible_in_page';
			} elseif ( null !== $position['rank'] ) {
				$out['verdict'] = 'eligible_other_page';
			} else {
				$out['verdict'] = 'eligible_beyond_window';
			}
		} else {
			$out['verdict']           = 'unknown';
			$out['partial_reasons'][] = 'eligibility_unknown';
		}

		if ( 'capture' === $out['context'] && null !== $out['original']['in_results'] && null !== $fresh['position'] && $out['original']['in_results'] !== $fresh['position']['in_page'] ) {
			$out['partial_reasons'][] = 'changed_since_capture';
		}
		$out['partial_reasons'] = array_values( array_unique( $out['partial_reasons'] ) );
		$out['complete']        = array() === array_diff( $out['partial_reasons'], array( 'changed_since_capture' ) );
	}

	/**
	 * Attach probe receipts and budget use.
	 *
	 * @param array $out Diagnosis.
	 * @return array
	 */
	private function finish( array $out ): array {
		$out['probes'] = $this->probes;
		$out['budget'] = array(
			'probes'      => count( array_filter( $this->probes, static fn( $probe ) => 'skipped' !== $probe['outcome'] ) ),
			'max_probes'  => self::MAX_PROBES,
			'seconds'     => round( max( 0.0, ( $this->clock )() - $this->started ), 2 ),
			'max_seconds' => self::MAX_SECONDS,
		);
		if ( in_array( 'budget', array_column( $this->probes, 'reason' ), true ) ) {
			$out['partial_reasons'][] = 'budget_exhausted';
			$out['partial_reasons']   = array_values( array_unique( $out['partial_reasons'] ) );
			$out['complete']          = false;
		}

		return $out;
	}

	/**
	 * Send one probe within the remaining probe and time budget.
	 *
	 * @param string $purpose  Probe purpose.
	 * @param array  $body     Query DSL body.
	 * @param string $language Catalogue language.
	 * @return array|null Gateway response, or null when unknown.
	 */
	private function probe( string $purpose, array $body, string $language ): ?array {
		$remaining = $this->deadline - ( $this->clock )();
		if ( $this->stopped || self::MAX_PROBES <= count( $this->probes ) || 0 >= $remaining ) {
			$this->probes[] = array(
				'purpose'    => $purpose,
				'outcome'    => 'skipped',
				'reason'     => $this->stopped ? 'stopped' : 'budget',
				'request_id' => null,
				'gateway_ms' => null,
				'took_ms'    => null,
				'error'      => null,
			);
			return null;
		}

		$events   = array();
		$observer = static function ( string $event, array $data ) use ( &$events ): void {
			$events[ $event ] = $data + array( 'at' => microtime( true ) );
		};
		$previous = $this->client->observe_search( $observer );
		try {
			$response = $this->client->debug_search( $body, $language, min( 30.0, $remaining ) );
		} finally {
			$this->client->observe_search( $previous );
		}

		$sent = isset( $events['sent'] );
		if ( ! is_wp_error( $response ) && ( $this->clock )() > $this->deadline ) {
			// A reply after the total deadline is not evidence: the budget, not the index, decided it.
			$response = new WP_Error( 'xfacets_debug_budget', __( 'The diagnostic time budget is exhausted.', 'xfacets' ) );
			$late     = true;
		}
		$receipt = array(
			'purpose'    => $purpose,
			'outcome'    => is_wp_error( $response ) ? 'failed' : 'answered',
			'reason'     => null,
			'request_id' => $events['received']['request_id'] ?? ( $events['sent']['request_id'] ?? null ),
			'gateway_ms' => $sent && isset( $events['received'] ) ? round( ( $events['received']['at'] - $events['sent']['at'] ) * 1000, 1 ) : null,
			'took_ms'    => is_array( $response ) ? ( $response['result']['took'] ?? null ) : null,
			'error'      => is_wp_error( $response ) ? XFacets_Query_Debugger::error_summary( $response, $sent ) : null,
		);
		if ( ! empty( $late ) ) {
			$receipt['outcome'] = 'late';
			$receipt['reason']  = 'budget';
		}
		$this->probes[] = $receipt;
		if ( is_wp_error( $response ) ) {
			$status = $receipt['error']['status'];
			// Authentication refusals and server failures will not improve within this check.
			if ( in_array( $response->get_error_code(), self::STOP_CODES, true ) || ( is_int( $status ) && ( 500 <= $status || 401 === $status || 403 === $status ) ) ) {
				$this->stopped = true;
			}
			return null;
		}

		return $response;
	}

	/**
	 * @param int $root  Root product ID.
	 * @param int $child Variation ID or 0.
	 * @return array
	 */
	private function presence_body( int $root, int $child ): array {
		$body = array(
			'query'   => array( 'term' => array( 'post_id' => $root ) ),
			'size'    => 1,
			'_source' => array( 'includes' => array( 'post_id' ) ),
		);
		if ( $child ) {
			$body['aggs'] = array(
				'xfacets_variation' => array(
					'nested' => array( 'path' => 'children' ),
					'aggs'   => array(
						'xfacets_match' => array( 'filter' => array( 'term' => array( 'children.id' => $child ) ) ),
					),
				),
			);
		}

		return $body;
	}

	/**
	 * The body restricted to one document, keeping query, post_filter and min_score whole.
	 *
	 * @param array $body Parsed body.
	 * @param int   $root Root product ID.
	 * @return array
	 */
	private function eligibility_body( array $body, int $root ): array {
		unset( $body['aggs'], $body['aggregations'], $body['sort'], $body['track_total_hits'] );
		// A filter clause adds no score, so the original query keeps its score for min_score.
		$body['query']   = array(
			'bool' => array(
				'must'   => array( $body['query'] ?? array( 'match_all' => new stdClass() ) ),
				'filter' => array( array( 'term' => array( 'post_id' => $root ) ) ),
			),
		);
		$body['from']    = 0;
		$body['size']    = 1;
		$body['_source'] = array( 'includes' => array( 'post_id' ) );

		return $body;
	}

	/**
	 * @param array $response Gateway response.
	 * @param int   $id       Root product ID.
	 * @return bool
	 */
	private function contains( array $response, int $id ): bool {
		foreach ( $response['result']['hits']['hits'] as $hit ) {
			if ( $id === ( $hit['_source']['post_id'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}
}

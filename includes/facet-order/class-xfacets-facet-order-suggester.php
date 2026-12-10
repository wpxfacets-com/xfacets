<?php
/**
 * Suggested facet order for one category context.
 *
 * @package XFacets/FacetOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Port of the XFT-140 `suggestOrder` reference model. Pure: it reads only form rows, measured
 * usage and pins, and never stores or applies an order.
 *
 * Fixed positions come first: explicit merchant pins in configured order, then each Search facet
 * and each contextual-children facet (XFT-213) in its configured slot. The remaining facets with enough eligible sessions are ranked by
 * whole-percent usage bucket, ties in configured order; the rest follow in configured order.
 */
final class XFacets_Facet_Order_Suggester {

	/** Minimum eligible sessions in the context before any order is suggested. */
	const MIN_CONTEXT_SESSIONS = 100;

	/** Minimum eligible sessions before a facet is ranked rather than appended. */
	const MIN_FACET_SESSIONS = 100;

	/**
	 * Configured order: `(int) _order` ascending, then facet ID as the explicit tie-break.
	 *
	 * @param array<int, array<string, mixed>> $rows Facet rows with at least id and order.
	 * @return array<int, array<string, mixed>>
	 */
	public static function configured( array $rows ): array {
		usort(
			$rows,
			static function ( array $left, array $right ): int {
				return ( (int) $left['order'] <=> (int) $right['order'] ) ?: ( (int) $left['id'] <=> (int) $right['id'] );
			}
		);

		return $rows;
	}

	/**
	 * Facets rendered on a category page outside search mode, in configured order. Includes Search
	 * facets and contextual-children facets (on `product_cat` too), which are rendered but never
	 * ranked. Excludes a non-contextual `always` category facet, which is never page scope.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<int, array<string, mixed>>
	 */
	public static function rendered( array $rows ): array {
		return array_values(
			array_filter(
				self::configured( $rows ),
				static function ( array $row ): bool {
					$category = 'taxonomy' === $row['source'] && 'product_cat' === $row['source_value'];

					return 'always' === $row['show_when'] && ( ! $category || self::is_contextual( $row ) );
				}
			)
		);
	}

	/** A contextual-children facet (XFT-213): it keeps its configured slot, like Search. */
	public static function is_contextual( array $row ): bool {
		return 0 < (int) ( $row['context_source_facet'] ?? 0 );
	}

	/**
	 * Rendered facet IDs in configured order: the current order until XFT-144 stores overrides.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return int[]
	 */
	public static function configured_ids( array $rows ): array {
		return array_map(
			static function ( array $row ): int {
				return (int) $row['id'];
			},
			self::rendered( $rows )
		);
	}

	/**
	 * Suggested order of the rendered facets. The caller decides whether a suggestion is allowed.
	 *
	 * @param array<int, array<string, mixed>> $rows  Form facet rows.
	 * @param array<int, array<string, mixed>> $usage Measured rows keyed by facet ID, each with
	 *                                                used_sessions, eligible_sessions, sufficient.
	 * @param array<int|string, int|string>    $pins  Explicit pins: facet ID => 1-based position.
	 * @return int[]
	 */
	public static function suggest( array $rows, array $usage, array $pins = array() ): array {
		$rendered = self::rendered( $rows );
		$ids      = array_map(
			static function ( array $row ): int {
				return (int) $row['id'];
			},
			$rendered
		);
		$index    = array_flip( $ids );

		$fixed = self::explicit_pins( $ids, $pins );
		foreach ( $rendered as $row ) {
			$id = (int) $row['id'];
			if ( ( 'search' === $row['type'] || self::is_contextual( $row ) ) && ! array_key_exists( $id, $pins ) ) {
				$fixed[] = array( $id, $index[ $id ] + 1 );
			}
		}
		$fixed_ids = array_column( $fixed, 0 );

		$free   = array_values( array_diff( $ids, $fixed_ids ) );
		$ranked = array_values(
			array_filter(
				$free,
				static function ( int $id ) use ( $usage ): bool {
					return isset( $usage[ $id ] ) && self::is_rankable( $usage[ $id ] );
				}
			)
		);
		usort(
			$ranked,
			static function ( int $left, int $right ) use ( $usage, $index ): int {
				return ( self::bucket( $usage[ $right ] ) <=> self::bucket( $usage[ $left ] ) ) ?: ( $index[ $left ] <=> $index[ $right ] );
			}
		);
		$unranked = array_values( array_diff( $free, $ranked ) );

		return self::place( count( $ids ), $fixed, array_merge( $ranked, $unranked ) );
	}

	/** Whole-percent usage bucket, so near-identical rates keep their configured order. */
	private static function bucket( array $usage ): int {
		return intdiv( 100 * (int) $usage['used_sessions'], (int) $usage['eligible_sessions'] );
	}

	private static function is_rankable( array $usage ): bool {
		return true === ( $usage['sufficient'] ?? false )
			&& (int) $usage['eligible_sessions'] >= self::MIN_FACET_SESSIONS
			&& (int) $usage['used_sessions'] <= (int) $usage['eligible_sessions'];
	}

	/**
	 * Explicit pins of facets that are still rendered, in configured order: a pin of a deleted
	 * or hidden facet is ignored rather than holding a slot.
	 *
	 * @param int[]                         $ids  Rendered facet IDs in configured order.
	 * @param array<int|string, int|string> $pins Facet ID => 1-based position.
	 * @return array<int, array{0:int,1:int}>
	 */
	public static function explicit_pins( array $ids, array $pins ): array {
		$fixed = array();
		foreach ( $ids as $id ) {
			if ( array_key_exists( $id, $pins ) ) {
				$fixed[] = array( (int) $id, (int) $pins[ $id ] );
			}
		}

		return $fixed;
	}

	/**
	 * Place fixed facets first; a taken position moves to the next free slot, wrapping. The
	 * remaining slots take the flow in order.
	 *
	 * @param array<int, array{0:int,1:int}> $fixed
	 * @param int[]                          $flow
	 * @return int[]
	 */
	public static function place( int $count, array $fixed, array $flow ): array {
		if ( 0 === $count ) {
			return array();
		}
		$slots = array_fill( 0, $count, null );
		foreach ( $fixed as list( $id, $position ) ) {
			$slot = min( max( $position, 1 ), $count ) - 1;
			while ( null !== $slots[ $slot ] ) {
				$slot = ( $slot + 1 ) % $count;
			}
			$slots[ $slot ] = $id;
		}
		foreach ( $slots as $slot => $id ) {
			if ( null === $id ) {
				$slots[ $slot ] = array_shift( $flow );
			}
		}

		return array_map( 'intval', $slots );
	}
}

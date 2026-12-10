<?php
/**
 * Local record of listings refused by the managed Query DSL budget.
 *
 * @package XFacets/Search
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes the `query_budget` fallback observable on the site itself: which filter form, which
 * contextual facet and which pin term produced a query too large for the managed gateway, how
 * often, and by how much. The admin filter-form editor reads it (`entries_for_form()`); nothing
 * leaves the site.
 *
 * - Aggregated per (form ID, contextual facet ID, pin term slug). A listing without an active
 *   contextual facet is recorded as facet 0 with an empty pin term.
 * - Bounded: at most `MAX_ENTRIES` entries; the least recently seen is evicted.
 * - Stored in one option that is never autoloaded.
 * - Write-throttled, so a storefront under load does not write on every over-budget listing: an
 *   entry is written at most once per `KEY_WRITE_INTERVAL` seconds, and the option at most once
 *   per `WRITE_INTERVAL` seconds. Occurrences inside a throttled window are only added when a
 *   persistent object cache can carry them to the next write; otherwise they are not counted.
 *   `count` is therefore a lower bound, and `last_seen` can lag by up to the throttle window.
 * - No visitor data: no search text, IP, user, URL or selection other than the pin term, which is
 *   recorded only once it resolved to an existing term (an inert or unknown pin records '').
 *
 * @since Unknown
 */
final class XFacets_Query_Budget_Log {

	const OPTION = 'xfacets_query_budget_log';

	const MAX_ENTRIES = 50;

	/** Seconds between two writes of the same entry. */
	const KEY_WRITE_INTERVAL = 300;

	/** Seconds between two writes of the option, whatever the entry. */
	const WRITE_INTERVAL = 10;

	/** Object-cache group for occurrences waiting for the next write (persistent caches only). */
	const CACHE_GROUP = 'xfacets_query_budget_log';

	const METRIC_KEYS = array( 'nodes', 'bytes', 'aggregations', 'depth' );

	/** @var callable|null Clock override for tests. */
	private static $clock = null;

	/**
	 * Record one over-budget listing.
	 *
	 * @param array $facets The request's facets, after `XFacets_Facet_Context::resolve()`.
	 * @param array $data   The budget error data: `metrics` and `limits`.
	 *
	 * @return void
	 */
	public static function record( array $facets, array $data ): void {
		$now     = self::now();
		$metrics = self::metrics( $data['metrics'] ?? array() );
		$limits  = self::metrics( $data['limits'] ?? array() );
		$keys    = self::keys( $facets );

		$log     = self::load();
		$written = (int) ( $log['written'] ?? 0 );
		$changed = false;
		foreach ( $keys as $key => $identity ) {
			$entry   = $log['entries'][ $key ] ?? null;
			$pending = self::take_pending( $key );
			if ( is_array( $entry ) && $now - (int) $entry['written'] < self::KEY_WRITE_INTERVAL ) {
				self::add_pending( $key, $pending + 1 );
				continue;
			}
			if ( $now - $written < self::WRITE_INTERVAL ) {
				self::add_pending( $key, $pending + 1 );
				continue;
			}
			$log['entries'][ $key ] = array(
				'form_id'    => $identity['form_id'],
				'facet_id'   => $identity['facet_id'],
				'pin_term'   => $identity['pin_term'],
				'count'      => ( is_array( $entry ) ? (int) $entry['count'] : 0 ) + $pending + 1,
				'first_seen' => is_array( $entry ) ? (int) $entry['first_seen'] : $now,
				'last_seen'  => $now,
				'written'    => $now,
				'metrics'    => $metrics,
				'limits'     => $limits,
			);
			$changed                = true;
		}
		if ( ! $changed ) {
			return;
		}

		uasort( $log['entries'], static fn( $a, $b ) => $b['last_seen'] <=> $a['last_seen'] );
		$log['entries'] = array_slice( $log['entries'], 0, self::MAX_ENTRIES, true );
		$log['written'] = $now;
		self::save( $log );
	}

	/**
	 * A form's entries, most recently seen first.
	 *
	 * @param int $form_id Filter form ID.
	 *
	 * @return array<int, array{facet_id: int, pin_term: string, count: int, first_seen: int, last_seen: int, metrics: array{nodes: int, bytes: int, aggregations: int, depth: int}, limits: array{nodes: int, bytes: int, aggregations: int, depth: int}}>
	 */
	public static function entries_for_form( int $form_id ): array {
		$entries = array();
		foreach ( self::load()['entries'] as $entry ) {
			if ( (int) $entry['form_id'] !== $form_id ) {
				continue;
			}
			$entries[] = array(
				'facet_id'   => (int) $entry['facet_id'],
				'pin_term'   => (string) $entry['pin_term'],
				'count'      => (int) $entry['count'],
				'first_seen' => (int) $entry['first_seen'],
				'last_seen'  => (int) $entry['last_seen'],
				'metrics'    => self::metrics( $entry['metrics'] ),
				'limits'     => self::metrics( $entry['limits'] ),
			);
		}
		usort( $entries, static fn( $a, $b ) => $b['last_seen'] <=> $a['last_seen'] );

		return $entries;
	}

	/**
	 * Forget a form's entries.
	 *
	 * @param int $form_id Filter form ID.
	 *
	 * @return void
	 */
	public static function clear_for_form( int $form_id ): void {
		$log    = self::load();
		$before = count( $log['entries'] );
		foreach ( $log['entries'] as $key => $entry ) {
			if ( (int) $entry['form_id'] === $form_id ) {
				unset( $log['entries'][ $key ] );
				wp_cache_delete( $key, self::CACHE_GROUP );
			}
		}
		if ( count( $log['entries'] ) !== $before ) {
			self::save( $log );
		}
	}

	/**
	 * Test seam: a fixed clock, or null for `time()`.
	 *
	 * @param callable|null $clock Returns a Unix timestamp.
	 *
	 * @return void
	 */
	public static function set_clock( ?callable $clock ): void {
		self::$clock = $clock;
	}

	/**
	 * One identity per active contextual facet, or the form alone.
	 *
	 * @param array $facets
	 *
	 * @return array<string, array{form_id: int, facet_id: int, pin_term: string}>
	 */
	private static function keys( array $facets ): array {
		$form_id = 0;
		$by_id   = array();
		foreach ( $facets as $facet ) {
			if ( ! is_object( $facet ) || ! method_exists( $facet, 'get_id' ) ) {
				continue;
			}
			$by_id[ (int) $facet->get_id() ] = $facet;
			if ( 0 === $form_id && method_exists( $facet, 'get_form_id' ) ) {
				$form_id = absint( $facet->get_form_id() );
			}
		}

		$keys = array();
		foreach ( $by_id as $id => $facet ) {
			$source_id = method_exists( $facet, 'get_context_source_facet' ) ? (int) $facet->get_context_source_facet() : 0;
			if ( $source_id <= 0 || 'active' !== ( $facet->context_state ?? '' ) || ! isset( $by_id[ $source_id ] ) ) {
				continue;
			}
			$pin = array_values( array_filter( array_map( 'strval', (array) $by_id[ $source_id ]->selected_values ), static fn( string $value ): bool => '' !== $value ) );
			$pin = 1 === count( $pin ) ? substr( $pin[0], 0, 200 ) : '';

			$keys[ self::key( $form_id, $id, $pin ) ] = array(
				'form_id'  => $form_id,
				'facet_id' => $id,
				'pin_term' => $pin,
			);
		}
		if ( empty( $keys ) ) {
			$keys[ self::key( $form_id, 0, '' ) ] = array(
				'form_id'  => $form_id,
				'facet_id' => 0,
				'pin_term' => '',
			);
		}

		return $keys;
	}

	private static function key( int $form_id, int $facet_id, string $pin ): string {
		return $form_id . ':' . $facet_id . ':' . md5( $pin );
	}

	private static function metrics( $values ): array {
		$metrics = array();
		foreach ( self::METRIC_KEYS as $key ) {
			$metrics[ $key ] = is_array( $values ) ? max( 0, (int) ( $values[ $key ] ?? 0 ) ) : 0;
		}

		return $metrics;
	}

	/** @return array{written: int, entries: array} */
	private static function load(): array {
		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) || ! is_array( $log['entries'] ?? null ) ) {
			return array(
				'written' => 0,
				'entries' => array(),
			);
		}
		foreach ( $log['entries'] as $key => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['form_id'], $entry['facet_id'], $entry['pin_term'], $entry['count'], $entry['first_seen'], $entry['last_seen'], $entry['written'] ) ) {
				unset( $log['entries'][ $key ] );
			}
		}

		return array(
			'written' => (int) ( $log['written'] ?? 0 ),
			'entries' => $log['entries'],
		);
	}

	private static function save( array $log ): void {
		update_option( self::OPTION, $log, false );
	}

	/** Occurrences carried by a persistent object cache; 0 without one. */
	private static function take_pending( string $key ): int {
		if ( ! wp_using_ext_object_cache() ) {
			return 0;
		}
		$pending = (int) wp_cache_get( $key, self::CACHE_GROUP );
		if ( $pending > 0 ) {
			wp_cache_delete( $key, self::CACHE_GROUP );
		}

		return $pending;
	}

	private static function add_pending( string $key, int $count ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $key, $count, self::CACHE_GROUP, DAY_IN_SECONDS );
		}
	}

	private static function now(): int {
		return null !== self::$clock ? (int) call_user_func( self::$clock ) : time();
	}
}

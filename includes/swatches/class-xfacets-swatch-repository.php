<?php
/**
 * Swatch library storage.
 *
 * @package XFacets/Swatches
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the shared swatch library: one non-autoloaded option.
 *
 * Every write goes through `compare_and_write()`. It reads the stored row from the database (not
 * the object cache), checks the revision the editor loaded, applies the change to that fresh copy
 * and writes it only if the row still holds exactly the bytes it read. Two writers that read the
 * same revision can therefore never both succeed, and IDs are always allocated from the committed
 * row. The first write is a plain INSERT: `add_option()` upserts and would overwrite a concurrent
 * first write.
 */
final class XFacets_Swatch_Repository {

	const OPTION = 'xfacets_swatches';

	/** @var array|null Library read for this request, see `get()`. */
	private static $memo = null;

	/**
	 * The library for this request. A missing option is an empty library; an unreadable one is
	 * treated as empty too, so the storefront falls back to plain values instead of failing.
	 *
	 * @return array
	 */
	public static function get() {
		if ( null === self::$memo ) {
			$library    = XFacets_Swatch_Library::from_stored( get_option( self::OPTION, null ) ?? XFacets_Swatch_Library::empty_library() );
			self::$memo = is_wp_error( $library ) ? XFacets_Swatch_Library::empty_library() : $library;
		}

		return self::$memo;
	}

	/**
	 * The stored library read straight from the database, for the admin and for writes.
	 *
	 * @return array|WP_Error
	 */
	public static function read_fresh() {
		$row = self::read_row();
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		return null === $row ? XFacets_Swatch_Library::empty_library() : XFacets_Swatch_Library::from_stored( maybe_unserialize( $row ) );
	}

	/**
	 * Apply a change to the stored library if it is still at `$expected_revision`.
	 *
	 * @param int      $expected_revision Revision the caller read.
	 * @param callable $mutate            Receives the current library; returns the next one or a
	 *                                    WP_Error. It must not have side effects.
	 * @return array|WP_Error The committed library, or `xfacets_swatches_stale_revision` (with the
	 *                        fresh library as error data), a validation error, or
	 *                        `xfacets_swatches_persistence_failed`.
	 */
	public static function compare_and_write( $expected_revision, callable $mutate ) {
		global $wpdb;

		$raw = self::read_row();
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		$current = null === $raw ? XFacets_Swatch_Library::empty_library() : XFacets_Swatch_Library::from_stored( maybe_unserialize( $raw ) );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( (int) $expected_revision !== $current['revision'] ) {
			return self::stale( $current );
		}

		$next = $mutate( $current );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		$next['revision'] = $current['revision'] + 1;
		$bounds           = XFacets_Swatch_Library::check_bounds( $next );
		if ( is_wp_error( $bounds ) ) {
			return $bounds;
		}
		$value = maybe_serialize( $next );

		if ( null === $raw ) {
			$suppress = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic INSERT for swatch library CAS; cache cleared via forget_cache().
			$result = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
					self::OPTION,
					$value
				)
			);
			$wpdb->suppress_errors( $suppress );
			self::forget_cache();
			if ( 1 === $result ) {
				return self::committed( $next );
			}
			// A failed INSERT is a lost race when the row exists now, else a storage failure.
			$row = self::read_row();
			if ( ! is_string( $row ) ) {
				return self::persistence_failed();
			}
			$now = XFacets_Swatch_Library::from_stored( maybe_unserialize( $row ) );

			return is_wp_error( $now ) ? $now : self::stale( $now );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-swap UPDATE for swatch library; cache cleared via forget_cache().
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = BINARY %s",
				$value,
				self::OPTION,
				$raw
			)
		);
		self::forget_cache();
		if ( false === $result ) {
			return self::persistence_failed();
		}
		if ( 1 !== $result ) {
			$now = self::read_fresh();

			return is_wp_error( $now ) ? $now : self::stale( $now );
		}

		return self::committed( $next );
	}

	/**
	 * Forget the request memo, for tests and after writes.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$memo = null;
	}

	/**
	 * The raw stored option value, null when the row does not exist.
	 *
	 * @return string|null|WP_Error
	 */
	private static function read_row() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative fresh read bypassing options cache for CAS revision check.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return self::persistence_failed();
		}

		return is_array( $row ) ? (string) $row['option_value'] : null;
	}

	/**
	 * Drop cached copies so the next `get_option()` reads the database.
	 *
	 * @return void
	 */
	private static function forget_cache() {
		wp_cache_delete( self::OPTION, 'options' );
		$not_options = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not_options ) && isset( $not_options[ self::OPTION ] ) ) {
			unset( $not_options[ self::OPTION ] );
			wp_cache_set( 'notoptions', $not_options, 'options' );
		}
		self::$memo = null;
	}

	/**
	 * @param array $library Committed library.
	 * @return array
	 */
	private static function committed( array $library ) {
		self::$memo = $library;

		return $library;
	}

	/**
	 * @param array $fresh The library as it is stored now.
	 * @return WP_Error
	 */
	private static function stale( array $fresh ) {
		return new WP_Error(
			'xfacets_swatches_stale_revision',
			__( 'Swatches changed in another window. Review the latest list and save again.', 'xfacets' ),
			array( 'library' => $fresh )
		);
	}

	/**
	 * @return WP_Error
	 */
	private static function persistence_failed() {
		return new WP_Error( 'xfacets_swatches_persistence_failed', __( 'The swatch library could not be saved. Nothing was changed.', 'xfacets' ) );
	}
}

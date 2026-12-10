<?php
/**
 * Raw storage for the managed index-slot assignment, its disconnect intent and the identity.
 *
 * @package XFacets/Datastores
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns every SQL statement behind the index-slot barrier and its fenced writes. It knows nothing
 * about transitions: the coordinator decides what to write, the domain objects validate it.
 *
 * - Reads that govern a decision bypass get_option() and the object cache entirely.
 * - Writes compare the exact stored bytes (binary, never a collation) and report affected rows.
 * - A fenced write carries `IS_USED_LOCK(name) = CONNECTION_ID()` inside the statement itself, so a
 *   statement replayed by wpdb on a reconnected connection cannot act without the lock.
 * - The lock is MySQL's named lock: it lives exactly as long as the connection that took it. There
 *   is no TTL, heartbeat or takeover.
 */
final class XFacets_Index_Slot_Datastore {

	const INTENT_OPTION     = 'xfacets_index_slot_intent';
	const ASSIGNMENT_OPTION = 'xfacets_index_slot_assignment';
	const IDENTITY_OPTION   = 'xfacets_installation_id';

	const RESULT_COMMITTED  = 'committed';
	const RESULT_ALREADY    = 'already';
	const RESULT_CONFLICT   = 'conflict';
	const RESULT_LOST_FENCE = 'lost_fence';
	const RESULT_FAILED     = 'failed';

	const SQL_READ_ONE       = 'SELECT option_value FROM {options} WHERE option_name = %s';
	const SQL_READ_BARRIER   = 'SELECT option_name, option_value FROM {options} WHERE option_name IN (%s, %s)';
	const SQL_LOCK           = 'SELECT GET_LOCK(%s, 0)';
	const SQL_UNLOCK         = 'SELECT RELEASE_LOCK(%s)';
	const SQL_OWNS_LOCK      = 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()';
	const SQL_CREATE         = "INSERT IGNORE INTO {options} (option_name, option_value, autoload) SELECT %s, %s, 'off' FROM DUAL WHERE IS_USED_LOCK(%s) = CONNECTION_ID()";
	const SQL_REPLACE_FENCED = 'UPDATE {options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY) AND IS_USED_LOCK(%s) = CONNECTION_ID()';
	const SQL_REPLACE        = 'UPDATE {options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)';
	const SQL_DELETE_FENCED  = 'DELETE FROM {options} WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY) AND IS_USED_LOCK(%s) = CONNECTION_ID()';
	const SQL_DELETE_BY_NAME = 'DELETE FROM {options} WHERE option_name = %s AND IS_USED_LOCK(%s) = CONNECTION_ID()';

	/** @var array{ok:bool,intent:?string,assignment:?string}|null Barrier read of this web request. */
	private static $barrier_memo = null;

	/** @var object|null wpdb or a compatible double. */
	private $wpdb;

	/** @var callable Answers whether a barrier read may be reused for the rest of this request. */
	private $memo_allowed;

	public function __construct( $wpdb = null, $memo_allowed = null ) {
		$this->wpdb         = is_object( $wpdb ) ? $wpdb : null;
		$this->memo_allowed = is_callable( $memo_allowed ) ? $memo_allowed : array( __CLASS__, 'is_web_request' );
	}

	/** The datastore over the global wpdb; constructed per use so a swapped connection is honoured. */
	public static function instance(): self {
		return new self( $GLOBALS['wpdb'] ?? null );
	}

	/**
	 * Only an ordinary web request may reuse its first barrier read. CLI, cron and Action Scheduler
	 * runs can be long-lived and re-read on every call.
	 */
	public static function is_web_request(): bool {
		if ( 'cli' === PHP_SAPI || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}
		if ( function_exists( 'did_action' ) && did_action( 'action_scheduler_before_process_queue' ) ) {
			return false;
		}

		return true;
	}

	/** Forget the memoized barrier, after a committed write or for an explicit fresh read. */
	public static function reset_memo(): void {
		self::$barrier_memo = null;
	}

	/**
	 * Read the intent and assignment rows together, bypassing every options cache.
	 *
	 * @param bool $fresh Ignore this request's memo.
	 * @return array{ok:bool,intent:?string,assignment:?string} `ok` false means the read failed.
	 */
	public function read_barrier( bool $fresh = false ): array {
		if ( ! $fresh && null !== self::$barrier_memo && ( $this->memo_allowed )() ) {
			return self::$barrier_memo;
		}

		$result = array(
			'ok'         => false,
			'intent'     => null,
			'assignment' => null,
		);
		$rows   = $this->select( self::SQL_READ_BARRIER, array( self::INTENT_OPTION, self::ASSIGNMENT_OPTION ) );
		if ( is_array( $rows ) ) {
			$result['ok'] = true;
			foreach ( $rows as $row ) {
				$name  = is_array( $row ) ? ( $row['option_name'] ?? null ) : null;
				$value = is_array( $row ) ? ( $row['option_value'] ?? null ) : null;
				if ( ! is_string( $value ) ) {
					$result['ok'] = false;
					break;
				}
				if ( self::INTENT_OPTION === $name ) {
					$result['intent'] = $value;
				} elseif ( self::ASSIGNMENT_OPTION === $name ) {
					$result['assignment'] = $value;
				} else {
					$result['ok'] = false;
					break;
				}
			}
		}

		if ( $result['ok'] && ( $this->memo_allowed )() ) {
			self::$barrier_memo = $result;
		}

		return $result;
	}

	/**
	 * Authoritative read of one row's raw stored bytes.
	 *
	 * @return array{ok:bool,value:?string}
	 */
	public function read( string $name ): array {
		$rows = $this->select( self::SQL_READ_ONE, array( $name ) );
		if ( ! is_array( $rows ) || 1 < count( $rows ) ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}
		if ( array() === $rows ) {
			return array(
				'ok'    => true,
				'value' => null,
			);
		}
		$value = is_array( $rows[0] ) ? ( $rows[0]['option_value'] ?? null ) : null;

		return is_string( $value ) ? array(
			'ok'    => true,
			'value' => $value,
		) : array(
			'ok'    => false,
			'value' => null,
		);
	}

	/** Take the slot lock without waiting. False when another action holds it or locks are unavailable. */
	public function acquire_lock(): bool {
		return '1' === (string) $this->scalar( self::SQL_LOCK, array( $this->lock_name() ) );
	}

	public function release_lock(): void {
		$this->scalar( self::SQL_UNLOCK, array( $this->lock_name() ) );
	}

	/** Whether the connection running this statement holds the slot lock. */
	public function owns_lock(): bool {
		return '1' === (string) $this->scalar( self::SQL_OWNS_LOCK, array( $this->lock_name() ) );
	}

	/** Create a row that must not exist, under the fence. */
	public function create( string $name, string $value ): string {
		$affected = $this->execute( self::SQL_CREATE, array( $name, $value, $this->lock_name() ) );

		return $this->classify( $affected, $name, $value, true );
	}

	/** Replace exactly `$expected` with `$value`, under the fence. */
	public function replace_fenced( string $name, string $expected, string $value ): string {
		$affected = $this->execute( self::SQL_REPLACE_FENCED, array( $value, $name, $expected, $this->lock_name() ) );

		return $this->classify( $affected, $name, $value, true );
	}

	/**
	 * Replace exactly `$expected` with `$value` without the fence. Only for refresh writers: it can
	 * update the very bytes the writer read and can never create or delete a row.
	 */
	public function replace( string $name, string $expected, string $value ): string {
		$affected = $this->execute( self::SQL_REPLACE, array( $value, $name, $expected ) );

		return $this->classify( $affected, $name, $value, false );
	}

	/** Delete exactly `$expected`, under the fence. */
	public function delete_fenced( string $name, string $expected ): string {
		$affected = $this->execute( self::SQL_DELETE_FENCED, array( $name, $expected, $this->lock_name() ) );

		return $this->classify( $affected, $name, null, true );
	}

	/**
	 * Delete a row whatever its bytes, under the fence. Used only for the assignment after a
	 * confirmed release (refresh writers may have changed its bytes but can never create one) and
	 * for an earlier version's pending copy-reconnection row when that reconnection commits.
	 */
	public function delete_by_name_fenced( string $name ): string {
		$affected = $this->execute( self::SQL_DELETE_BY_NAME, array( $name, $this->lock_name() ) );

		return $this->classify( $affected, $name, null, true );
	}

	/** MySQL lock names are limited to 64 characters. */
	private function lock_name(): string {
		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		$prefix   = is_object( $this->wpdb ) && isset( $this->wpdb->prefix ) ? (string) $this->wpdb->prefix : '';

		return 'xfacets_slot_' . sha1( $database . '|' . $prefix );
	}

	/**
	 * Turn an affected-row count into a definite outcome. Zero rows is never "maybe": the row is
	 * re-read, and an already-present target is an idempotent success.
	 *
	 * For a fenced write, ownership of the lock is verified after the authoritative re-read and
	 * before any success is accepted. A statement replayed on a reconnected connection, or a
	 * connection lost between the statement and these checks, is a lost fence even when another
	 * actor has already stored exactly the same bytes: the stale actor must stop, not continue as
	 * if it had written.
	 */
	private function classify( $affected, string $name, ?string $target, bool $fenced ): string {
		if ( false === $affected || ! is_numeric( $affected ) || $this->failed() ) {
			return self::RESULT_FAILED;
		}
		$now = $this->read( $name );
		if ( $fenced && ! $this->owns_lock() ) {
			return self::RESULT_LOST_FENCE;
		}
		if ( ! $now['ok'] ) {
			return self::RESULT_FAILED;
		}
		if ( 1 === (int) $affected ) {
			if ( $now['value'] !== $target ) {
				return self::RESULT_FAILED;
			}
			$this->invalidate( $name );

			return self::RESULT_COMMITTED;
		}
		if ( 0 !== (int) $affected ) {
			return self::RESULT_FAILED;
		}
		if ( $now['value'] === $target ) {
			return self::RESULT_ALREADY;
		}

		return self::RESULT_CONFLICT;
	}

	/** Drop every cached copy only after the row changed. */
	private function invalidate( string $name ): void {
		self::reset_memo();
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}
		if ( ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_set' ) ) {
			return;
		}
		foreach ( array( 'notoptions', 'alloptions' ) as $key ) {
			$cached = wp_cache_get( $key, 'options' );
			if ( is_array( $cached ) && array_key_exists( $name, $cached ) ) {
				unset( $cached[ $name ] );
				wp_cache_set( $key, $cached, 'options' );
			}
		}
	}

	/** @return array|null Rows, or null when the query failed. */
	private function select( string $template, array $args ) {
		if ( ! $this->ready() ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared via $this->sql() using class SQL_* constant templates.
		$rows = $this->wpdb->get_results( $this->sql( $template, $args ), ARRAY_A );

		return is_array( $rows ) && ! $this->failed() ? $rows : null;
	}

	/** @return mixed The single value, or null when the query failed. */
	private function scalar( string $template, array $args ) {
		if ( ! $this->ready() ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared via $this->sql() using class SQL_* constant templates.
		$value = $this->wpdb->get_var( $this->sql( $template, $args ) );

		return $this->failed() ? null : $value;
	}

	/** @return int|false Affected rows. */
	private function execute( string $template, array $args ) {
		if ( ! $this->ready() ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared via $this->sql() using class SQL_* constant templates.
		return $this->wpdb->query( $this->sql( $template, $args ) );
	}

	private function sql( string $template, array $args ): string {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only private class SQL_* constants are passed here and {options} is $wpdb->options.
		return (string) $this->wpdb->prepare( str_replace( '{options}', (string) $this->wpdb->options, $template ), ...$args );
	}

	private function ready(): bool {
		return is_object( $this->wpdb ) && isset( $this->wpdb->options ) && method_exists( $this->wpdb, 'prepare' );
	}

	private function failed(): bool {
		return isset( $this->wpdb->last_error ) && '' !== (string) $this->wpdb->last_error;
	}
}

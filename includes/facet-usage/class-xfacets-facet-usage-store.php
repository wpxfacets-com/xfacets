<?php
/**
 * Local storage for Popular Facets (category facet usage).
 *
 * @package XFacets/FacetUsage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Session marks and daily aggregates in the merchant's own WordPress database. Nothing here is
 * sent to WPXFacets or any other service: this feature makes no remote call at all.
 *
 * Three plugin-owned tables (schema v4, additive):
 * - `marks`: the deduplication ledger. A mark is 16 bytes of
 *   `HMAC-SHA256( site key, session | context [| facet] )`; the session value itself is never
 *   stored. A repeated or retried event hits the primary key and changes nothing.
 * - `daily`: one counter per (UTC day, language, form, category, revision, facet). `facet_id = 0`
 *   is the eligible-session row. Two rows with an empty language and zero IDs describe the day
 *   itself: revision `''` says collection was active on it, which is how a report tells "no
 *   sessions" from "not collecting", and revision `partial` says it was not covered in full
 *   (collection switched on or off, data deleted, the daily budget ran out, or a write failed).
 * - `revisions`: which facets a form revision made available, for each facet's denominator.
 *
 * A mark and its counter are written in one transaction, so the tables must be transactional:
 * they are created as InnoDB, an existing table of another engine is converted, and collection
 * and reports stay off (`ready()`) until all three exist as InnoDB. A use is attributed to its
 * visit's day and records the visit first when it is missing, so used ≤ eligible holds per day.
 *
 * A failed write rolls the whole batch back and a failed read is an error; neither is ever
 * presented as "no data".
 */
final class XFacets_Facet_Usage_Store {

	const MARK_RETENTION_DAYS  = 2;
	const DAILY_RETENTION_DAYS = 92;
	const CLEANUP_BATCH        = 5000;
	const CLEANUP_MAX_BATCHES  = 40;
	const MAX_CONTEXTS         = 1000;
	const RANGES               = array( 7, 30, 90 );

	/** @var bool|null Request-local result of the schema check. */
	private static $ready = null;

	public static function marks_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'xfacets_facet_usage_marks';
	}

	public static function daily_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'xfacets_facet_usage_daily';
	}

	public static function revisions_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'xfacets_facet_usage_revisions';
	}

	/**
	 * Create the three tables. Idempotent (`dbDelta`), additive, and ignored by older plugin code.
	 *
	 * @return true|WP_Error
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate   = $wpdb->get_charset_collate();
		$marks     = self::marks_table();
		$daily     = self::daily_table();
		$revisions = self::revisions_table();

		dbDelta(
			"CREATE TABLE {$marks} (
			mark binary(16) NOT NULL,
			day date NOT NULL,
			PRIMARY KEY  (mark),
			KEY day (day)
		) ENGINE=InnoDB {$collate};"
		);
		dbDelta(
			"CREATE TABLE {$daily} (
			day date NOT NULL,
			lang varchar(20) NOT NULL,
			form_id bigint(20) unsigned NOT NULL,
			category_id bigint(20) unsigned NOT NULL,
			revision char(16) NOT NULL,
			facet_id bigint(20) unsigned NOT NULL,
			count int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (day,lang,form_id,category_id,revision,facet_id),
			KEY context (lang,form_id,category_id,day)
		) ENGINE=InnoDB {$collate};"
		);
		dbDelta(
			"CREATE TABLE {$revisions} (
			form_id bigint(20) unsigned NOT NULL,
			revision char(16) NOT NULL,
			facet_ids text NOT NULL,
			first_day date NOT NULL,
			PRIMARY KEY  (form_id,revision)
		) ENGINE=InnoDB {$collate};"
		);

		// A table that predates this code, or a server that ignored the engine, must still end
		// up transactional: without it a batch could be half written and still acknowledged.
		foreach ( self::engines() as $table => $engine ) {
			if ( 'innodb' !== $engine ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- internal table name.
				$wpdb->query( "ALTER TABLE {$table} ENGINE=InnoDB" );
			}
		}
		self::$ready = null;
		if ( ! self::ready() ) {
			return new WP_Error( 'xfacets_facet_usage_schema_failed', __( 'The Popular Facets tables could not be created as transactional (InnoDB) tables.', 'xfacets' ) );
		}

		return true;
	}

	/**
	 * Whether all three tables exist as InnoDB; collection and reports stay off otherwise.
	 * Checked once per request.
	 */
	public static function ready(): bool {
		if ( null === self::$ready ) {
			$engines     = self::engines();
			self::$ready = 3 === count( $engines ) && array( 'innodb' ) === array_values( array_unique( $engines ) );
		}

		return self::$ready;
	}

	/** @return array<string, string> Existing owned tables => lower-case storage engine. */
	private static function engines(): array {
		global $wpdb;

		$tables = array( self::marks_table(), self::daily_table(), self::revisions_table() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema verification of plugin-owned tables.
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s)', $tables[0], $tables[1], $tables[2] ), ARRAY_A );
		$engines = array();
		foreach ( (array) $rows as $row ) {
			if ( in_array( $row['name'], $tables, true ) ) {
				$engines[ (string) $row['name'] ] = strtolower( (string) $row['engine'] );
			}
		}

		return $engines;
	}

	/** Drop the tables (uninstall only). */
	public static function drop(): void {
		global $wpdb;
		foreach ( array( self::marks_table(), self::daily_table(), self::revisions_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- internal table name; uninstall.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
		self::$ready = null;
	}

	/**
	 * The mark ID of a visit or use: 16 bytes of a keyed hash, hex encoded.
	 *
	 * @param string   $key      The browser's random session value (32 hex).
	 * @param array    $context  lang, form_id, category_id, revision.
	 * @param int|null $facet_id Null for the visit mark.
	 */
	public static function mark_id( string $key, array $context, ?int $facet_id, string $secret ): string {
		$scope = implode( '|', array( $context['lang'], (int) $context['form_id'], (int) $context['category_id'], $context['revision'] ) );
		$data  = null === $facet_id ? 'v|' . $key . '|' . $scope : 'u|' . $key . '|' . $scope . '|' . $facet_id;

		return substr( hash_hmac( 'sha256', $data, $secret ), 0, 32 );
	}

	/**
	 * Record validated events. Idempotent: an event whose mark exists changes nothing.
	 *
	 * @param array  $events Each: type (`visit`|`use`), key, lang, form_id, category_id, revision,
	 *                       available_facet_ids, and facet_id for a use.
	 * @param string $secret Site key for the mark hash; never stored.
	 * @return array|WP_Error `{ visits, uses, duplicates }` newly recorded.
	 */
	public function record( array $events, int $now, string $secret ) {
		global $wpdb;

		$today  = gmdate( 'Y-m-d', $now );
		$result = array(
			'visits'     => 0,
			'uses'       => 0,
			'duplicates' => 0,
		);
		$marks  = self::marks_table();
		$days   = array();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned tables; names are internal and every value is prepared.
		try {
			$this->run( 'START TRANSACTION' );
			$daily = self::daily_table();
			$this->run( $wpdb->prepare( "INSERT IGNORE INTO {$daily} (day, lang, form_id, category_id, revision, facet_id, count) VALUES (%s, '', 0, 0, '', 0, 1)", $today ) );
			foreach ( $events as $event ) {
				$visit = self::mark_id( $event['key'], $event, null, $secret );
				if ( isset( $days[ $visit ] ) ) {
					// Settled earlier in this batch, by this transaction.
					$visit_day = $days[ $visit ];
					if ( 'visit' === $event['type'] ) {
						++$result['duplicates'];
					}
				} elseif ( 1 === $this->run( $wpdb->prepare( "INSERT IGNORE INTO {$marks} (mark, day) VALUES (UNHEX(%s), %s)", $visit, $today ) ) ) {
					$this->increment( $today, $event, 0 );
					$this->remember_revision( $event, $today );
					++$result['visits'];
					$visit_day = $today;
				} else {
					// Recorded before, possibly by an overlapping request that committed while
					// this insert waited and under another UTC day. A locking read returns the
					// committed row; a plain read could still see this transaction's snapshot.
					// Shared, like the lock the refused insert already holds: two requests
					// repeating the same batch must not deadlock upgrading it.
					$visit_day = $wpdb->get_var( $wpdb->prepare( "SELECT day FROM {$marks} WHERE mark = UNHEX(%s) LOCK IN SHARE MODE", $visit ) );
					if ( ! is_string( $visit_day ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $visit_day ) ) {
						throw new RuntimeException( 'visit mark unreadable' );
					}
					if ( 'visit' === $event['type'] ) {
						++$result['duplicates'];
					}
				}
				$days[ $visit ] = $visit_day;
				if ( 'use' !== $event['type'] ) {
					continue;
				}
				$use = self::mark_id( $event['key'], $event, (int) $event['facet_id'], $secret );
				if ( 1 === $this->run( $wpdb->prepare( "INSERT IGNORE INTO {$marks} (mark, day) VALUES (UNHEX(%s), %s)", $use, $today ) ) ) {
					$this->increment( $visit_day, $event, (int) $event['facet_id'] );
					++$result['uses'];
				} else {
					++$result['duplicates'];
				}
			}
			$this->run( 'COMMIT' );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );

			return new WP_Error( 'xfacets_facet_usage_write_failed', __( 'The Popular Facets events could not be stored.', 'xfacets' ) );
		}
		// phpcs:enable

		return $result;
	}

	/** Mark the UTC day of `$now` as one on which collection was active. Idempotent. */
	public function mark_active_day( int $now ): void {
		global $wpdb;
		$daily = self::daily_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$daily} (day, lang, form_id, category_id, revision, facet_id, count) VALUES (%s, '', 0, 0, '', 0, 1)", gmdate( 'Y-m-d', $now ) ) );
	}

	/**
	 * Flag the UTC day of `$now` as only partly covered. Idempotent and best effort: it must
	 * never turn a failed write into a second failure.
	 */
	public function flag_partial( int $now ): void {
		global $wpdb;
		$daily = self::daily_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$daily} (day, lang, form_id, category_id, revision, facet_id, count) VALUES (%s, '', 0, 0, 'partial', 0, 1)", gmdate( 'Y-m-d', $now ) ) );
	}

	/**
	 * Delete marks older than two UTC days and aggregates older than the report retention, in
	 * bounded batches, then revisions no retained row refers to. Idempotent.
	 *
	 * @return array `{ marks, daily, revisions, complete }`.
	 */
	public function cleanup( int $now ): array {
		global $wpdb;

		$result = array(
			'marks'     => 0,
			'daily'     => 0,
			'revisions' => 0,
			'complete'  => true,
		);
		$limits = array(
			'marks' => array( self::marks_table(), gmdate( 'Y-m-d', $now - ( self::MARK_RETENTION_DAYS - 1 ) * DAY_IN_SECONDS ) ),
			'daily' => array( self::daily_table(), gmdate( 'Y-m-d', $now - ( self::DAILY_RETENTION_DAYS - 1 ) * DAY_IN_SECONDS ) ),
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned tables.
		foreach ( $limits as $name => list( $table, $cutoff ) ) {
			for ( $batch = 0; $batch < self::CLEANUP_MAX_BATCHES; $batch++ ) {
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s LIMIT %d", $cutoff, self::CLEANUP_BATCH ) );
				if ( false === $deleted ) {
					// Not finished: the next run tries again.
					$result['complete'] = false;
					break;
				}
				$result[ $name ] += $deleted;
				if ( $deleted < self::CLEANUP_BATCH ) {
					break;
				}
			}
			if ( self::CLEANUP_MAX_BATCHES === $batch ) {
				$result['complete'] = false;
			}
		}
		$daily               = self::daily_table();
		$revisions           = self::revisions_table();
		$result['revisions'] = (int) $wpdb->query( "DELETE r FROM {$revisions} r LEFT JOIN {$daily} d ON d.form_id = r.form_id AND d.revision = r.revision WHERE d.day IS NULL" );
		// phpcs:enable

		return $result;
	}

	/** Remove every mark, aggregate and revision. @return true|WP_Error */
	public function delete_all() {
		global $wpdb;
		foreach ( array( self::marks_table(), self::daily_table(), self::revisions_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table.
			if ( false === $wpdb->query( "DELETE FROM {$table}" ) ) {
				return new WP_Error( 'xfacets_facet_usage_delete_failed', __( 'The Popular Facets data could not be deleted.', 'xfacets' ) );
			}
		}

		return true;
	}

	/** Row counts, for the admin summary and the storage-impact evidence. */
	public function counts(): array {
		global $wpdb;
		$counts = array();
		foreach ( array(
			'marks'     => self::marks_table(),
			'daily'     => self::daily_table(),
			'revisions' => self::revisions_table(),
		) as $name => $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table.
			$counts[ $name ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}

		return $counts;
	}

	/**
	 * Window, coverage and freshness shared by both report views. The window is `$range` UTC days
	 * ending today.
	 *
	 * @return array|WP_Error
	 */
	public function window( int $range, int $now ) {
		global $wpdb;

		$end   = gmdate( 'Y-m-d', $now );
		$start = gmdate( 'Y-m-d', $now - ( $range - 1 ) * DAY_IN_SECONDS );
		$daily = self::daily_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name.
		$rows = $this->rows( $wpdb->prepare( "SELECT day, revision FROM {$daily} WHERE form_id = 0 AND facet_id = 0 AND lang = '' AND day BETWEEN %s AND %s", $start, $end ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		return self::coverage( $rows, $range, $start, $end, gmdate( 'Y-m-d', $now - DAY_IN_SECONDS ) );
	}

	/**
	 * Pure coverage of a window from its day rows.
	 *
	 * A day counts as complete only when collection was active on it, nothing flagged it partial
	 * and it is over. Today is always provisional: it is still counting. Days without an active
	 * row are missing, never zero.
	 *
	 * @param array<int, array> $rows `day` and `revision` (`''` active, `partial`).
	 */
	public static function coverage( array $rows, int $range, string $start, string $end, string $yesterday ): array {
		$active  = array();
		$partial = array();
		foreach ( $rows as $row ) {
			if ( 'partial' === $row['revision'] ) {
				$partial[ (string) $row['day'] ] = true;
			} else {
				$active[ (string) $row['day'] ] = true;
			}
		}
		ksort( $active );
		$through       = array() === $active ? null : (string) array_key_last( $active );
		$complete      = 0;
		$partial_count = 0;
		foreach ( array_keys( $active ) as $day ) {
			if ( $day === $end ) {
				continue;
			}
			if ( isset( $partial[ $day ] ) ) {
				++$partial_count;
			} else {
				++$complete;
			}
		}

		return array(
			'range'             => $range,
			'window'            => array(
				'start' => $start,
				'end'   => $end,
			),
			'through'           => $through,
			'missing_days'      => $range - count( $active ),
			'complete_days'     => $complete,
			'partial_days'      => $partial_count,
			'provisional_today' => isset( $active[ $end ] ),
			// Fresh while collection was active today or yesterday.
			'stale'             => null === $through || $through < $yesterday,
		);
	}

	/**
	 * One page of measured contexts, most eligible sessions first; at most the first 1,000.
	 *
	 * @return array|WP_Error
	 */
	public function contexts( int $range, int $page, int $page_size, int $now ) {
		global $wpdb;

		$window = $this->window( $range, $now );
		if ( is_wp_error( $window ) ) {
			return $window;
		}
		$daily = self::daily_table();
		$total = $this->rows(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name.
				"SELECT COUNT(*) AS total FROM (SELECT 1 FROM {$daily} WHERE facet_id = 0 AND form_id > 0 AND day BETWEEN %s AND %s GROUP BY lang, form_id, category_id LIMIT %d) contexts",
				$window['window']['start'],
				$window['window']['end'],
				self::MAX_CONTEXTS
			)
		);
		$rows = $this->rows(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name.
				"SELECT lang, form_id, category_id, SUM(count) AS eligible_sessions FROM {$daily} WHERE facet_id = 0 AND form_id > 0 AND day BETWEEN %s AND %s GROUP BY lang, form_id, category_id ORDER BY eligible_sessions DESC, lang ASC, form_id ASC, category_id ASC LIMIT %d OFFSET %d",
				$window['window']['start'],
				$window['window']['end'],
				$page_size,
				( $page - 1 ) * $page_size
			)
		);
		if ( is_wp_error( $total ) || is_wp_error( $rows ) || ! isset( $total[0]['total'] ) ) {
			return self::read_error();
		}

		$contexts = array();
		foreach ( $rows as $row ) {
			$contexts[] = array(
				'lang'              => (string) $row['lang'],
				'form_id'           => (int) $row['form_id'],
				'category_id'       => (int) $row['category_id'],
				'eligible_sessions' => (int) $row['eligible_sessions'],
			);
		}

		return array( 'view' => 'contexts' ) + $window + array(
			'page'      => $page,
			'page_size' => $page_size,
			'total'     => (int) $total[0]['total'],
			'contexts'  => $contexts,
		);
	}

	/**
	 * One context's measures for the requested facets, in the shape
	 * `XFacets_Facet_Usage_Report::prepare()` reads.
	 *
	 * @param int[] $facet_ids Currently available facets, ascending.
	 * @return array|WP_Error
	 */
	public function facets( int $range, string $lang, int $form_id, int $category_id, array $facet_ids, int $now ) {
		global $wpdb;

		$window = $this->window( $range, $now );
		if ( is_wp_error( $window ) ) {
			return $window;
		}
		$daily = self::daily_table();
		$rows  = $this->rows(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name.
				"SELECT revision, facet_id, SUM(count) AS total FROM {$daily} WHERE lang = %s AND form_id = %d AND category_id = %d AND day BETWEEN %s AND %s GROUP BY revision, facet_id",
				$lang,
				$form_id,
				$category_id,
				$window['window']['start'],
				$window['window']['end']
			)
		);
		$revisions = self::revisions_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name.
		$known = $this->rows( $wpdb->prepare( "SELECT revision, facet_ids FROM {$revisions} WHERE form_id = %d", $form_id ) );
		if ( is_wp_error( $rows ) || is_wp_error( $known ) ) {
			return self::read_error();
		}

		$available = array();
		foreach ( $known as $row ) {
			$available[ (string) $row['revision'] ] = array_map( 'intval', array_filter( explode( ',', (string) $row['facet_ids'] ), static fn( string $id ): bool => '' !== $id ) );
		}

		return array( 'view' => 'facets' ) + $window + self::measure( $rows, $available, $facet_ids, $window['stale'] );
	}

	/**
	 * Pure aggregation of one context's daily rows.
	 *
	 * @param array<int, array>    $rows      revision, facet_id (0 = visits), total.
	 * @param array<string, int[]> $available Revision => facets it made available.
	 * @param int[]                $facet_ids Facets to report.
	 */
	public static function measure( array $rows, array $available, array $facet_ids, bool $stale ): array {
		$visits = array();
		$uses   = array();
		foreach ( $rows as $row ) {
			$revision = (string) $row['revision'];
			$facet    = (int) $row['facet_id'];
			if ( 0 === $facet ) {
				$visits[ $revision ] = ( $visits[ $revision ] ?? 0 ) + (int) $row['total'];
			} else {
				$uses[ $facet ] = ( $uses[ $facet ] ?? 0 ) + (int) $row['total'];
			}
		}

		$eligible   = array_sum( $visits );
		$consistent = true;
		$measured   = array();
		foreach ( $facet_ids as $facet_id ) {
			$facet_id = (int) $facet_id;
			$sessions = 0;
			foreach ( $visits as $revision => $count ) {
				if ( in_array( $facet_id, $available[ $revision ] ?? array(), true ) ) {
					$sessions += $count;
				}
			}
			$used       = $uses[ $facet_id ] ?? 0;
			$row_ok     = $used <= $sessions;
			$consistent = $consistent && $row_ok;
			$measured[] = array(
				'facet_id'          => $facet_id,
				'used_sessions'     => $used,
				'eligible_sessions' => $sessions,
				'rate_bp'           => 0 < $sessions ? intdiv( $used * 10000, $sessions ) : null,
				'sufficient'        => XFacets_Facet_Order_Suggester::MIN_FACET_SESSIONS <= $sessions,
				'consistent'        => $row_ok,
			);
		}

		return array(
			'status'            => $consistent ? 'ok' : 'inconsistent',
			'eligible_sessions' => $eligible,
			'revisions'         => count( $visits ),
			'suggest'           => $consistent && ! $stale && XFacets_Facet_Order_Suggester::MIN_CONTEXT_SESSIONS <= $eligible,
			'rows'              => $measured,
		);
	}

	/**
	 * Read rows. A failed query is an error, never an empty result: a broken database must not
	 * look like a category without sessions.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function rows( string $sql ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared by the caller.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) && '' === (string) $wpdb->last_error ? $rows : self::read_error();
	}

	private static function read_error(): WP_Error {
		return new WP_Error( 'xfacets_facet_usage_read_failed', __( 'The Popular Facets data could not be read.', 'xfacets' ) );
	}

	/** Run one write of the record transaction; any failure aborts it. */
	private function run( string $sql ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared by the caller.
		$result = $wpdb->query( $sql );
		if ( false === $result ) {
			throw new RuntimeException( 'write failed' );
		}

		return (int) $result;
	}

	private function increment( string $day, array $event, int $facet_id ): void {
		global $wpdb;
		$daily = self::daily_table();
		$this->run(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table name.
				"INSERT INTO {$daily} (day, lang, form_id, category_id, revision, facet_id, count) VALUES (%s, %s, %d, %d, %s, %d, 1) ON DUPLICATE KEY UPDATE count = count + 1",
				$day,
				$event['lang'],
				$event['form_id'],
				$event['category_id'],
				$event['revision'],
				$facet_id
			)
		);
	}

	private function remember_revision( array $event, string $day ): void {
		global $wpdb;
		$revisions = self::revisions_table();
		$facet_ids = implode( ',', array_map( 'intval', (array) $event['available_facet_ids'] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table.
		$this->run( $wpdb->prepare( "INSERT IGNORE INTO {$revisions} (form_id, revision, facet_ids, first_day) VALUES (%d, %s, %s, %s)", $event['form_id'], $event['revision'], $facet_ids, $day ) );
	}
}

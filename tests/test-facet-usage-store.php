<?php
/**
 * Popular Facets local store without a database: mark hashing, coverage and measures (pure),
 * the transactional write path against a scripted `$wpdb`, the schema prerequisites, and read
 * failures that must never look like "no data". Real SQL, concurrency and retention run against
 * MySQL in `tests/integration/facet-usage/popular.php`.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
}

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

/** Scripted `$wpdb`: logs every statement and fails those matching `$fail`. */
final class XF_Store_WPDB {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public array $log         = array();
	public ?string $fail      = null;
	/** @var array<string, string> Table => engine, as information_schema reports them. */
	public array $engines = array(
		'wp_xfacets_facet_usage_marks'     => 'InnoDB',
		'wp_xfacets_facet_usage_daily'     => 'InnoDB',
		'wp_xfacets_facet_usage_revisions' => 'InnoDB',
	);
	/** @var array<string, string> Mark (hex) => day. */
	public array $marks = array();

	public function prepare( string $sql, ...$args ): string {
		foreach ( $args as $arg ) {
			$sql = (string) preg_replace( '/%[sd]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $sql, 1 );
		}
		return $sql;
	}
	private function failing( string $sql ): bool {
		$this->log[] = $sql;
		if ( null !== $this->fail && 1 === preg_match( $this->fail, $sql ) ) {
			$this->last_error = 'scripted failure';
			return true;
		}
		$this->last_error = '';
		return false;
	}
	public function query( string $sql ) {
		if ( $this->failing( $sql ) ) {
			return false;
		}
		if ( 1 === preg_match( "/^INSERT IGNORE INTO wp_xfacets_facet_usage_marks .*UNHEX\\('([a-f0-9]{32})'\\), '([0-9-]+)'/", $sql, $m ) ) {
			if ( isset( $this->marks[ $m[1] ] ) ) {
				return 0;
			}
			$this->marks[ $m[1] ] = $m[2];
		}
		return 1;
	}
	public function get_var( string $sql ) {
		if ( $this->failing( $sql ) ) {
			return null;
		}
		return 1 === preg_match( "/UNHEX\\('([a-f0-9]{32})'\\) LOCK IN SHARE MODE$/", $sql, $m ) ? ( $this->marks[ $m[1] ] ?? null ) : null;
	}
	public function get_results( string $sql, $output = null ) {
		if ( $this->failing( $sql ) ) {
			return null;
		}
		if ( str_contains( $sql, 'information_schema.TABLES' ) ) {
			$rows = array();
			foreach ( $this->engines as $name => $engine ) {
				$rows[] = array( 'name' => $name, 'engine' => $engine );
			}
			return $rows;
		}
		return str_contains( $sql, 'COUNT(*) AS total' ) ? array( array( 'total' => '0' ) ) : array();
	}
}

require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-order-suggester.php';
require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-store.php';
require_once __DIR__ . '/lib/assertions.php';

const XF_NOW    = 1790596800; // 2026-09-28T12:00:00Z
const XF_SECRET = 'synthetic-site-key';

function xf_db(): XF_Store_WPDB {
	$GLOBALS['wpdb'] = new XF_Store_WPDB();
	// The schema check is cached per request; each test is its own "request".
	$ready = new ReflectionProperty( 'XFacets_Facet_Usage_Store', 'ready' );
	$ready->setAccessible( true );
	$ready->setValue( null, null );

	return $GLOBALS['wpdb'];
}

function xf_event( string $type, string $key, ?int $facet_id = null ): array {
	$event = array( 'type' => $type, 'key' => $key, 'lang' => 'en', 'form_id' => 84, 'category_id' => 21, 'revision' => '8fb9d8f3f7ec4dc8', 'available_facet_ids' => array( 111, 167 ) );

	return null === $facet_id ? $event : $event + array( 'facet_id' => $facet_id );
}

$tests = array();

$tests['a_mark_is_a_keyed_hash_scoped_to_session_context_and_facet'] = static function (): void {
	$key     = str_repeat( 'ab', 16 );
	$context = array( 'lang' => 'en', 'form_id' => 84, 'category_id' => 21, 'revision' => '8fb9d8f3f7ec4dc8' );
	$visit   = XFacets_Facet_Usage_Store::mark_id( $key, $context, null, XF_SECRET );

	xfacets_same( 1, preg_match( '/^[a-f0-9]{32}$/D', $visit ), 'A mark is not 16 bytes of hex.' );
	xfacets_same( $visit, XFacets_Facet_Usage_Store::mark_id( $key, $context, null, XF_SECRET ), 'A mark is not stable, so a retry would count twice.' );
	xfacets_false( str_contains( $visit, substr( $key, 0, 8 ) ), 'A mark exposes the session value.' );
	$others = array(
		'another session'  => XFacets_Facet_Usage_Store::mark_id( str_repeat( 'cd', 16 ), $context, null, XF_SECRET ),
		'another site key' => XFacets_Facet_Usage_Store::mark_id( $key, $context, null, 'other-site' ),
		'another category' => XFacets_Facet_Usage_Store::mark_id( $key, array( 'category_id' => 22 ) + $context, null, XF_SECRET ),
		'another form'     => XFacets_Facet_Usage_Store::mark_id( $key, array( 'form_id' => 85 ) + $context, null, XF_SECRET ),
		'another language' => XFacets_Facet_Usage_Store::mark_id( $key, array( 'lang' => 'de' ) + $context, null, XF_SECRET ),
		'another revision' => XFacets_Facet_Usage_Store::mark_id( $key, array( 'revision' => 'ffffffffffffffff' ) + $context, null, XF_SECRET ),
		'a use'            => XFacets_Facet_Usage_Store::mark_id( $key, $context, 111, XF_SECRET ),
		'another facet'    => XFacets_Facet_Usage_Store::mark_id( $key, $context, 167, XF_SECRET ),
	);
	xfacets_same( count( $others ) + 1, count( array_unique( array_merge( array( $visit ), array_values( $others ) ) ) ), 'Two different scopes share a mark.' );
};

$tests['a_batch_is_one_transaction_and_a_repeat_changes_nothing'] = static function (): void {
	$db    = xf_db();
	$store = new XFacets_Facet_Usage_Store();
	$key   = str_repeat( 'ab', 16 );
	$batch = array( xf_event( 'visit', $key ), xf_event( 'use', $key, 111 ), xf_event( 'use', $key, 111 ) );

	xfacets_same( array( 'visits' => 1, 'uses' => 1, 'duplicates' => 1 ), $store->record( $batch, XF_NOW, XF_SECRET ), 'Wrong outcome of the first batch.' );
	xfacets_same( 'START TRANSACTION', $db->log[0], 'The batch did not start a transaction first.' );
	xfacets_same( 'COMMIT', end( $db->log ), 'The batch was not committed last.' );
	xfacets_same( 2, count( preg_grep( '/ON DUPLICATE KEY UPDATE count = count \+ 1/', $db->log ) ), 'A visit and one use must increment exactly two counters.' );
	xfacets_false( str_contains( implode( "\n", $db->log ), $key ), 'The session value reached the database.' );

	$db->log = array();
	xfacets_same( array( 'visits' => 0, 'uses' => 0, 'duplicates' => 3 ), $store->record( $batch, XF_NOW, XF_SECRET ), 'A retried batch was counted again.' );
	xfacets_same( 0, count( preg_grep( '/count = count \+ 1/', $db->log ) ), 'A retried batch incremented a counter.' );
};

$tests['a_use_without_a_visit_records_the_visit_and_joins_its_day'] = static function (): void {
	$db    = xf_db();
	$store = new XFacets_Facet_Usage_Store();
	$key   = str_repeat( 'ab', 16 );
	xfacets_same( array( 'visits' => 1, 'uses' => 1, 'duplicates' => 0 ), $store->record( array( xf_event( 'use', $key, 111 ) ), XF_NOW, XF_SECRET ), 'A lone use did not bring its visit.' );

	// The visit was recorded yesterday (also by an overlapping request that committed first):
	// a use arriving after midnight is counted on the visit's day, so used <= eligible per day.
	$db->log = array();
	$store->record( array( xf_event( 'use', $key, 167 ) ), XF_NOW + DAY_IN_SECONDS, XF_SECRET );
	$increments = array_values( preg_grep( '/count = count \+ 1/', $db->log ) );
	xfacets_same( 1, count( $increments ), 'The later use was not counted exactly once.' );
	xfacets_true( str_contains( $increments[0], "'2026-09-28'" ) && ! str_contains( $increments[0], "'2026-09-29'" ), 'A use after midnight left its visit\'s day.' );
	xfacets_same( 1, count( preg_grep( '/LOCK IN SHARE MODE$/', $db->log ) ), 'The existing visit was not read with a locking (current) read.' );
};

$tests['any_failed_statement_rolls_the_batch_back_and_is_an_error'] = static function (): void {
	$key = str_repeat( 'ab', 16 );
	foreach ( array(
		'the transaction cannot start' => '/^START TRANSACTION$/',
		'the mark insert fails'        => '/INTO wp_xfacets_facet_usage_marks/',
		'the counter fails'            => '/count = count \+ 1/',
		'the revision insert fails'    => '/INTO wp_xfacets_facet_usage_revisions/',
		'the commit fails'             => '/^COMMIT$/',
	) as $label => $pattern ) {
		$db       = xf_db();
		$db->fail = $pattern;
		$result   = ( new XFacets_Facet_Usage_Store() )->record( array( xf_event( 'visit', $key ), xf_event( 'use', $key, 111 ) ), XF_NOW, XF_SECRET );
		xfacets_error( $result, 'xfacets_facet_usage_write_failed', $label . ': the batch was acknowledged.' );
		xfacets_same( 'ROLLBACK', end( $db->log ), $label . ': the batch was not rolled back.' );
	}

	// An existing visit mark whose day cannot be read aborts the batch instead of guessing a day.
	$db = xf_db();
	( new XFacets_Facet_Usage_Store() )->record( array( xf_event( 'visit', $key ) ), XF_NOW, XF_SECRET );
	$db->fail = '/LOCK IN SHARE MODE$/';
	xfacets_error( ( new XFacets_Facet_Usage_Store() )->record( array( xf_event( 'use', $key, 111 ) ), XF_NOW, XF_SECRET ), 'xfacets_facet_usage_write_failed', 'A use was counted without knowing its visit day.' );
};

$tests['the_tables_must_all_exist_as_innodb'] = static function (): void {
	xf_db();
	xfacets_same( true, XFacets_Facet_Usage_Store::ready(), 'Three InnoDB tables are not ready.' );

	foreach ( array(
		'a MyISAM ledger'         => array( 'wp_xfacets_facet_usage_marks' => 'MyISAM' ),
		'a MyISAM counter table'  => array( 'wp_xfacets_facet_usage_daily' => 'MyISAM' ),
		'a missing revisions table' => array( 'wp_xfacets_facet_usage_revisions' => null ),
	) as $label => $change ) {
		$db          = xf_db();
		$db->engines = array_filter( array_replace( $db->engines, $change ) );
		xfacets_same( false, XFacets_Facet_Usage_Store::ready(), $label . ' was accepted: a batch could be half written.' );
	}

	$db       = xf_db();
	$db->fail = '/information_schema/';
	xfacets_same( false, XFacets_Facet_Usage_Store::ready(), 'An unreadable schema was treated as ready.' );
};

$tests['a_failed_read_is_an_error_never_an_empty_report'] = static function (): void {
	$store = new XFacets_Facet_Usage_Store();
	xf_db();
	$empty = $store->facets( 30, 'en', 84, 21, array( 111 ), XF_NOW );
	xfacets_true( is_array( $empty ) && 0 === $empty['eligible_sessions'], 'A healthy empty database is not an empty report.' );
	xfacets_true( is_array( $store->contexts( 30, 1, 10, XF_NOW ) ), 'A healthy empty database has no context list.' );

	foreach ( array(
		'the day rows'      => '/form_id = 0 AND facet_id = 0/',
		'the counters'      => '/GROUP BY revision, facet_id/',
		'the revisions'     => '/FROM wp_xfacets_facet_usage_revisions/',
	) as $label => $pattern ) {
		$db       = xf_db();
		$db->fail = $pattern;
		xfacets_error( $store->facets( 30, 'en', 84, 21, array( 111 ), XF_NOW ), 'xfacets_facet_usage_read_failed', $label . ' failed and the report looked empty.' );
	}
	foreach ( array(
		'the day rows'    => '/form_id = 0 AND facet_id = 0/',
		'the total'       => '/COUNT\(\*\) AS total/',
		'the context page' => '/ORDER BY eligible_sessions DESC/',
	) as $label => $pattern ) {
		$db       = xf_db();
		$db->fail = $pattern;
		xfacets_error( $store->contexts( 30, 1, 10, XF_NOW ), 'xfacets_facet_usage_read_failed', $label . ' failed and the list looked empty.' );
	}
};

$tests['coverage_separates_complete_partial_provisional_and_missing_days'] = static function (): void {
	$rows = array(
		array( 'day' => '2026-09-22', 'revision' => '' ),                                             // complete
		array( 'day' => '2026-09-23', 'revision' => '' ), array( 'day' => '2026-09-23', 'revision' => 'partial' ), // enabled or disabled mid-day, or events dropped
		array( 'day' => '2026-09-27', 'revision' => '' ),                                             // complete (yesterday)
		array( 'day' => '2026-09-28', 'revision' => '' ),                                             // today: still counting
	);
	$coverage = XFacets_Facet_Usage_Store::coverage( $rows, 7, '2026-09-22', '2026-09-28', '2026-09-27' );
	xfacets_same(
		array(
			'range'             => 7,
			'window'            => array( 'start' => '2026-09-22', 'end' => '2026-09-28' ),
			'through'           => '2026-09-28',
			'missing_days'      => 3,
			'complete_days'     => 2,
			'partial_days'      => 1,
			'provisional_today' => true,
			'stale'             => false,
		),
		$coverage,
		'Wrong coverage.'
	);

	// Today is never a complete day, even when nothing flagged it.
	$today = XFacets_Facet_Usage_Store::coverage( array( array( 'day' => '2026-09-28', 'revision' => '' ) ), 7, '2026-09-22', '2026-09-28', '2026-09-27' );
	xfacets_same( array( 0, 0, true ), array( $today['complete_days'], $today['partial_days'], $today['provisional_today'] ), 'The activation day counted as complete.' );

	// Collection stopped: fresh through yesterday, stale after that; no rows is stale, not zero.
	$yesterday = array( array( 'day' => '2026-09-27', 'revision' => '' ) );
	xfacets_same( false, XFacets_Facet_Usage_Store::coverage( $yesterday, 7, '2026-09-22', '2026-09-28', '2026-09-27' )['stale'], 'Yesterday is stale.' );
	xfacets_same( true, XFacets_Facet_Usage_Store::coverage( $yesterday, 7, '2026-09-23', '2026-09-29', '2026-09-28' )['stale'], 'Two days without collection is still fresh.' );
	$none = XFacets_Facet_Usage_Store::coverage( array(), 7, '2026-09-22', '2026-09-28', '2026-09-27' );
	xfacets_same( array( null, 7, true ), array( $none['through'], $none['missing_days'], $none['stale'] ), 'A window without collection is not missing and stale.' );
};

$tests['measures_use_each_revisions_own_denominator_and_never_invent_a_rate'] = static function (): void {
	$rows = array(
		array( 'revision' => 'aaaaaaaaaaaaaaaa', 'facet_id' => 0, 'total' => '150' ),
		array( 'revision' => 'bbbbbbbbbbbbbbbb', 'facet_id' => 0, 'total' => '50' ),
		array( 'revision' => 'aaaaaaaaaaaaaaaa', 'facet_id' => 111, 'total' => '45' ),
		array( 'revision' => 'bbbbbbbbbbbbbbbb', 'facet_id' => 111, 'total' => '15' ),
		array( 'revision' => 'bbbbbbbbbbbbbbbb', 'facet_id' => 167, 'total' => '5' ),
	);
	$available = array( 'aaaaaaaaaaaaaaaa' => array( 111 ), 'bbbbbbbbbbbbbbbb' => array( 111, 167 ) );
	$report    = XFacets_Facet_Usage_Store::measure( $rows, $available, array( 111, 167, 169 ), false );

	xfacets_same( array( 'ok', 200, 2, true ), array( $report['status'], $report['eligible_sessions'], $report['revisions'], $report['suggest'] ), 'Wrong context totals.' );
	xfacets_same(
		array(
			array( 'facet_id' => 111, 'used_sessions' => 60, 'eligible_sessions' => 200, 'rate_bp' => 3000, 'sufficient' => true, 'consistent' => true ),
			// Available only in the second revision: its own 50 sessions, below the ranking minimum.
			array( 'facet_id' => 167, 'used_sessions' => 5, 'eligible_sessions' => 50, 'rate_bp' => 1000, 'sufficient' => false, 'consistent' => true ),
			// Never available in a measured revision: not measured, never 0%.
			array( 'facet_id' => 169, 'used_sessions' => 0, 'eligible_sessions' => 0, 'rate_bp' => null, 'sufficient' => false, 'consistent' => true ),
		),
		$report['rows'],
		'Wrong facet measures.'
	);

	xfacets_same( false, XFacets_Facet_Usage_Store::measure( $rows, $available, array( 111 ), true )['suggest'], 'Stale data produced a suggestion.' );
	xfacets_same( false, XFacets_Facet_Usage_Store::measure( array( array( 'revision' => 'aaaaaaaaaaaaaaaa', 'facet_id' => 0, 'total' => '99' ) ), $available, array( 111 ), false )['suggest'], '99 sessions produced a suggestion.' );

	$broken = XFacets_Facet_Usage_Store::measure( array( array( 'revision' => 'aaaaaaaaaaaaaaaa', 'facet_id' => 0, 'total' => '100' ), array( 'revision' => 'aaaaaaaaaaaaaaaa', 'facet_id' => 111, 'total' => '101' ) ), $available, array( 111 ), false );
	xfacets_same( array( 'inconsistent', false, false ), array( $broken['status'], $broken['suggest'], $broken['rows'][0]['consistent'] ), 'Used > eligible was reported as measured.' );
};

xfacets_run( $tests, 'Facet usage local store tests' );

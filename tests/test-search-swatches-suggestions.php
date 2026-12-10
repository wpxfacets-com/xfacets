<?php
/**
 * XFT-188: admin value suggestions for swatch mappings are bounded, exact and honest.
 *
 * Runs `XFacets_Swatch_Value_Provider::meta_values()` against real SQL on the repository's SQLite
 * `$wpdb` (tests/lib/class-wpdb-sqlite-stub.php), recording every statement and every byte it
 * returns. Proves the work and transfer bounds by what ran, not by the presence of a LIMIT:
 *
 * - the candidate window is read by primary key with no key filter and without the value column;
 * - values come back only through the bounded projection, so a 5 MB value never reaches PHP;
 * - `complete` needs a short final window *and* every candidate of it processed — a request that
 *   stops at 25 values in a short window says `complete: false` and the next request returns the
 *   rest (the binding clarification of the accepted plan);
 * - gaps of other keys and sparse matches advance the cursor without skipping a candidate.
 *
 * SQLite's LENGTH() counts characters, MySQL's counts bytes; the provider re-checks bytes in PHP,
 * so a multibyte value over 200 bytes is still rejected here. EXPLAIN of the MySQL plan is not
 * part of this file.
 *
 * Run with: php tests/test-search-swatches-suggestions.php
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/swatches-wp.php';
require_once __DIR__ . '/lib/class-wpdb-sqlite-stub.php';

/** The SQLite `$wpdb` with a postmeta/posts schema and a log of statements and returned bytes. */
class XFS_Suggestions_DB extends WPDB_SQLite_Stub {
	public $postmeta = 'wp_postmeta';
	public $posts    = 'wp_posts';
	public $log      = array();

	public function install() {
		$this->query( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY, post_id INTEGER NOT NULL, meta_key TEXT, meta_value TEXT )' );
		$this->query( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_type TEXT NOT NULL )' );
	}

	public function get_results( $sql, $output = null ) {
		return $this->record( $sql, parent::get_results( $sql, $output ) );
	}

	public function get_col( $sql ) {
		$rows = parent::get_results( $sql );
		$this->record( $sql, $rows );

		return array_map( static fn( $row ) => reset( $row ), $rows );
	}

	private function record( $sql, $rows ) {
		$bytes   = 0;
		$longest = 0;
		foreach ( $rows as $row ) {
			foreach ( $row as $cell ) {
				$bytes  += strlen( (string) $cell );
				$longest = max( $longest, strlen( (string) $cell ) );
			}
		}
		$this->log[] = array( 'sql' => $sql, 'rows' => count( $rows ), 'bytes' => $bytes, 'longest' => $longest );

		return $rows;
	}
}

/** A fresh database; `$rows` are [meta_id, post_id, meta_key, meta_value]; posts 1–999 are products. */
function xfs_db( array $rows, array $non_products = array() ) {
	$db = new XFS_Suggestions_DB();
	$db->install();
	// Bulk-load through the stub's own connection, in one transaction.
	$pdo = Closure::bind( fn() => $this->pdo, $db, WPDB_SQLite_Stub::class )();
	$pdo->beginTransaction();
	$posts = $pdo->prepare( 'INSERT OR IGNORE INTO wp_posts ( ID, post_type ) VALUES ( ?, ? )' );
	$meta  = $pdo->prepare( 'INSERT INTO wp_postmeta ( meta_id, post_id, meta_key, meta_value ) VALUES ( ?, ?, ?, ? )' );
	foreach ( $rows as $row ) {
		$posts->execute( array( $row[1], in_array( $row[1], $non_products, true ) ? 'page' : 'product' ) );
		$meta->execute( $row );
	}
	$pdo->commit();
	$db->log         = array();
	$GLOBALS['wpdb'] = $db;

	return $db;
}

/** `$n` rows of key `color`, one product each, with distinct values. */
function xfs_color_rows( $from_id, $n, $prefix = 'Value ' ) {
	$rows = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$rows[] = array( $from_id + $i, 1 + $i, 'color', $prefix . ( $i + 1 ) );
	}

	return $rows;
}

function xfs_other_rows( $from_id, $n ) {
	$rows = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$rows[] = array( $from_id + $i, 500 + ( $i % 400 ), 'unrelated_key', 'x' );
	}

	return $rows;
}

function xfs_values( $search = '', $cursor = 0, $key = 'color' ) {
	$result = XFacets_Swatch_Value_Provider::meta_values( $key, $search, $cursor );
	if ( is_wp_error( $result ) ) {
		xfacets_fail( 'Suggestions failed: ' . $result->get_error_message() );
	}

	return $result;
}

$tests = array(
	'a short window stopped at 25 of 40 values is incomplete; the next request returns the other 15' => function () {
		xfs_db( xfs_color_rows( 1, 40 ) );
		$first = xfs_values();
		xfacets_same( 25, count( $first['values'] ), 'The first page stops at 25 values.' );
		xfacets_false( $first['complete'], 'Candidates of the short window remain unprocessed, so it is not complete.' );
		xfacets_same( 25, $first['cursor'], 'The cursor is the last processed candidate.' );
		$second = xfs_values( '', $first['cursor'] );
		xfacets_same( array_map( static fn( $i ) => 'Value ' . $i, range( 26, 40 ) ), $second['values'], 'The next request returns exactly the remaining 15.' );
		xfacets_true( $second['complete'], 'Only now is the scan complete.' );
		xfacets_same( 40, $second['cursor'], 'The cursor reached the last row.' );
	},
	'exactly 25 values ending a short window is complete' => function () {
		xfs_db( xfs_color_rows( 1, 25 ) );
		$result = xfs_values();
		xfacets_same( array( 25, true ), array( count( $result['values'] ), $result['complete'] ), 'Every candidate was processed.' );
	},
	'a full window of other keys advances the cursor and queries no values' => function () {
		$db = xfs_db( array_merge( xfs_other_rows( 1, 2000 ), xfs_color_rows( 2001, 3 ) ) );
		$first = xfs_values();
		xfacets_same( array( array(), 2000, 2000, false ), array( $first['values'], $first['cursor'], $first['rows_examined'], $first['complete'] ), 'Four full windows of gaps: nothing yet, not complete.' );
		xfacets_same( 4, count( $db->log ), 'Only the four candidate windows ran; no product or value query for a gap.' );
		foreach ( $db->log as $entry ) {
			xfacets_true( $entry['rows'] <= XFacets_Swatch_Value_Provider::WINDOW, 'Each window returns at most WINDOW rows.' );
		}
		$second = xfs_values( '', $first['cursor'] );
		xfacets_same( array( array( 'Value 1', 'Value 2', 'Value 3' ), true ), array( $second['values'], $second['complete'] ), 'The values after the gap are found next.' );
	},
	'sparse matches over many windows are collected across requests without skipping' => function () {
		$rows = array();
		for ( $w = 0; $w < 6; $w++ ) {
			$rows   = array_merge( $rows, xfs_other_rows( $w * 500 + 1, 499 ) );
			$rows[] = array( $w * 500 + 500, 1 + $w, 'color', 'Sparse ' . $w );
		}
		$db    = xfs_db( $rows );
		$first = xfs_values();
		xfacets_same( array( 'Sparse 0', 'Sparse 1', 'Sparse 2', 'Sparse 3' ), $first['values'], 'Four windows per request, one match each.' );
		xfacets_same( array( 2000, false ), array( $first['cursor'], $first['complete'] ), 'The cursor is the end of the fourth window.' );
		xfacets_same( 12, count( $db->log ), 'Per window: candidates, products, values — 3 queries × 4.' );
		$second = xfs_values( '', $first['cursor'] );
		xfacets_same( array( array( 'Sparse 4', 'Sparse 5' ), true ), array( $second['values'], $second['complete'] ), 'The remaining matches complete the scan.' );
	},
	'a 5 MB stored value is never transferred; oversized and malformed values are rejected' => function () {
		$huge = str_repeat( 'R', 5 * 1024 * 1024 );
		$db   = xfs_db( array(
			array( 1, 1, 'color', $huge ),
			array( 2, 2, 'color', str_repeat( 'a', 201 ) ),
			array( 3, 3, 'color', str_repeat( 'é', 150 ) ),
			array( 4, 4, 'color', serialize( array( 'red', 'blue' ) ) ),
			array( 5, 5, 'color', '' ),
			array( 6, 6, 'color', str_repeat( 'b', 200 ) ),
		) );
		$result = xfs_values();
		xfacets_same( array( str_repeat( 'b', 200 ) ), $result['values'], 'Only the 200-byte value is mappable.' );
		$longest = max( array_column( $db->log, 'longest' ) );
		xfacets_true( $longest <= 300, "No returned cell is large (longest $longest bytes; SQLite counts the 150 × é value by characters)." );
		xfacets_true( array_sum( array_column( $db->log, 'bytes' ) ) < 4096, 'The whole request transferred a few kilobytes, not megabytes.' );
		$candidate_sql = $db->log[0]['sql'];
		xfacets_not_contains( 'meta_value', $candidate_sql, 'The candidate window does not read values.' );
		xfacets_not_contains( 'meta_key =', $candidate_sql, 'The candidate window does not filter by key.' );
		xfacets_contains( 'ORDER BY meta_id ASC LIMIT 500', $candidate_sql, 'The window is a primary-key range.' );
	},
	'values are exact: case variants, literal 0, key case and non-products' => function () {
		xfs_db(
			array(
				array( 1, 1, 'color', 'Red' ),
				array( 2, 2, 'color', 'red' ),
				array( 3, 3, 'color', 'Red' ),
				array( 4, 4, 'color', '0' ),
				array( 5, 5, 'Color', 'Blue' ),
				array( 6, 6, 'color', 'Green' ),
				array( 7, 7, 'color', ' Red' ),
			),
			array( 6 )
		);
		$result = xfs_values();
		xfacets_same( array( 'Red', 'red', '0', ' Red' ), $result['values'], 'Byte-exact distinct values; a differently-cased key and a non-product are excluded.' );
		xfacets_same( array( 'Red', 'red', ' Red' ), xfs_values( 'RED' )['values'], 'Search is case-insensitive; returned values stay exact.' );
		xfacets_same( array( 'Blue' ), xfs_values( '', 0, 'Color' )['values'], 'The other key case is its own field.' );
	},
	'no statement uses OFFSET, DISTINCT or LIKE, and a request runs at most four windows' => function () {
		$db = xfs_db( array_merge( xfs_other_rows( 1, 3000 ), xfs_color_rows( 3001, 2 ) ) );
		xfs_values( 'val' );
		foreach ( $db->log as $entry ) {
			xfacets_true( 1 !== preg_match( '/\b(OFFSET|DISTINCT|LIKE)\b/i', $entry['sql'] ), 'Forbidden clause in: ' . $entry['sql'] );
		}
		xfacets_same( 4, count( array_filter( $db->log, static fn( $e ) => str_contains( $e['sql'], 'SELECT meta_id, post_id, meta_key FROM' ) ) ), 'Four candidate windows per request.' );
	},
	'an empty table is complete with no values' => function () {
		xfs_db( array() );
		xfacets_same( array( array(), 0, true ), array( xfs_values()['values'], xfs_values()['cursor'], xfs_values()['complete'] ), 'Nothing to scan.' );
	},
	'attribute suggestions list every language with its code, paged' => function () {
		xfs_reset();
		$black   = xfs_term( 'pa_color', 'black', 'Black', 'en' );
		$schwarz = xfs_term( 'pa_color', 'schwarz', 'Schwarz', 'de' );
		$GLOBALS['xfs']['current_lang'] = 'en';
		$result = XFacets_Swatch_Value_Provider::attribute_terms( 'pa_color', '', 1 );
		xfacets_same( array( array( $black, 'en' ), array( $schwarz, 'de' ) ), array_map( static fn( $t ) => array( $t['term_id'], $t['lang'] ), $result['terms'] ), 'Both languages are offered, never merged.' );
		xfacets_false( $result['more'], 'Two terms fit one page.' );
		for ( $i = 0; $i < 30; $i++ ) {
			xfs_term( 'pa_color', 'c' . $i, 'C' . str_pad( (string) $i, 2, '0', STR_PAD_LEFT ) );
		}
		$page = XFacets_Swatch_Value_Provider::attribute_terms( 'pa_color', 'c', 1 );
		xfacets_same( array( 25, true ), array( count( $page['terms'] ), $page['more'] ), 'Pages of 25 say when more exist.' );
		xfacets_same( 'xfacets_swatches_invalid_attribute', XFacets_Swatch_Value_Provider::attribute_terms( 'product_cat', '', 1 )->get_error_code(), 'Only global attributes.' );
	},
);

xfacets_run( $tests, 'swatch suggestions' );

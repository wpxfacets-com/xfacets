<?php
/**
 * XFT-213: the local `query_budget` record. Aggregation per (form, facet, pin term), the public
 * reader and clearer phase C relies on, bounded size, a never-autoloaded option, the write
 * throttle and the object-cache carry-over of throttled occurrences.
 *
 * Run with: php tests/test-search-query-budget-log.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['xft213_options'] = array();
$GLOBALS['xft213_writes']  = array();
$GLOBALS['xft213_cache']   = array();
$GLOBALS['xft213_ext']     = false;

function get_option( $name, $default = false ) { return $GLOBALS['xft213_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['xft213_options'][ $name ] = $value;
	$GLOBALS['xft213_writes'][]         = array( $name, $autoload );
	return true;
}
function absint( $value ) { return abs( (int) $value ); }
function wp_using_ext_object_cache() { return $GLOBALS['xft213_ext']; }
function wp_cache_get( $key, $group = '' ) { return $GLOBALS['xft213_cache'][ $group ][ $key ] ?? false; }
function wp_cache_set( $key, $value, $group = '', $expire = 0 ) {
	$GLOBALS['xft213_cache'][ $group ][ $key ] = $value;
	return true;
}
function wp_cache_delete( $key, $group = '' ) {
	unset( $GLOBALS['xft213_cache'][ $group ][ $key ] );
	return true;
}

require_once __DIR__ . '/lib/assertions.php';
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-query-budget-log.php';

/** A minimal facet: id, form, link, runtime state and selection. */
final class XFT213_Log_Facet {
	public $selected_values = array();
	public $context_state   = '';

	public function __construct( private int $id, private int $form, private int $source = 0 ) {}
	public function get_id() { return $this->id; }
	public function get_form_id() { return $this->form; }
	public function get_context_source_facet() { return $this->source; }
}

function xft213_log_reset( bool $ext = false ): void {
	$GLOBALS['xft213_options'] = array();
	$GLOBALS['xft213_writes']  = array();
	$GLOBALS['xft213_cache']   = array();
	$GLOBALS['xft213_ext']     = $ext;
}

function xft213_clock( int $now ): void {
	XFacets_Query_Budget_Log::set_clock( static fn() => $now );
}

/** Facets of form $form: pin 11 selecting $pin, linked facet 12 in state $state. */
function xft213_log_facets( int $form, string $pin, string $state = 'active' ): array {
	$p                  = new XFT213_Log_Facet( 11, $form );
	$p->selected_values = array( $pin );
	$s                  = new XFT213_Log_Facet( 12, $form, 11 );
	$s->context_state   = $state;
	return array( $p, $s );
}

function xft213_data( int $nodes ): array {
	return array(
		'metrics' => array( 'nodes' => $nodes, 'bytes' => 9000, 'aggregations' => 7, 'depth' => 12 ),
		'limits'  => array( 'nodes' => 2000, 'bytes' => 262144, 'aggregations' => 100, 'depth' => 32 ),
	);
}

$tests = array(
	'one entry per (form, facet, pin term) in the public shape, newest first' => function () {
		xft213_log_reset();
		xft213_clock( 1000 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'shoes' ), xft213_data( 2400 ) );
		xft213_clock( 2000 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'bags' ), xft213_data( 2600 ) );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 8, 'shoes' ), xft213_data( 2100 ) );

		$entries = XFacets_Query_Budget_Log::entries_for_form( 7 );
		xfacets_same( 2, count( $entries ), 'Form 7 must have two entries.' );
		xfacets_same(
			array(
				'facet_id'   => 12,
				'pin_term'   => 'bags',
				'count'      => 1,
				'first_seen' => 2000,
				'last_seen'  => 2000,
				'metrics'    => array( 'nodes' => 2600, 'bytes' => 9000, 'aggregations' => 7, 'depth' => 12 ),
				'limits'     => array( 'nodes' => 2000, 'bytes' => 262144, 'aggregations' => 100, 'depth' => 32 ),
			),
			$entries[0],
			'The newest entry has the wrong shape.'
		);
		xfacets_same( 'shoes', $entries[1]['pin_term'], 'Entries are not newest first.' );
		xfacets_same( array(), XFacets_Query_Budget_Log::entries_for_form( 9 ), 'An unknown form must have no entries.' );
	},

	'the option is never autoloaded' => function () {
		xfacets_true( count( $GLOBALS['xft213_writes'] ) > 0, 'Nothing was written.' );
		foreach ( $GLOBALS['xft213_writes'] as list( $name, $autoload ) ) {
			xfacets_same( array( XFacets_Query_Budget_Log::OPTION, false ), array( $name, $autoload ), 'The log must be written with autoload off.' );
		}
	},

	'no active contextual facet records facet 0 and an empty pin term' => function () {
		xft213_log_reset();
		xft213_clock( 5000 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'no-such-term', 'inert:unknown_pin_term' ), xft213_data( 2001 ) );
		$entries = XFacets_Query_Budget_Log::entries_for_form( 7 );
		xfacets_same( array( 0, '' ), array( $entries[0]['facet_id'], $entries[0]['pin_term'] ), 'An inert context must not record the raw pin value.' );
	},

	'throttle: one write per entry per 5 minutes and one write per 10 seconds overall' => function () {
		xft213_log_reset();
		xft213_clock( 10000 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'shoes' ), xft213_data( 2400 ) );
		$writes = count( $GLOBALS['xft213_writes'] );
		xft213_clock( 10100 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'shoes' ), xft213_data( 2500 ) );
		xfacets_same( $writes, count( $GLOBALS['xft213_writes'] ), 'A repeat inside the entry window must not write.' );
		xft213_clock( 10005 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'bags' ), xft213_data( 2500 ) );
		xfacets_same( $writes, count( $GLOBALS['xft213_writes'] ), 'A new entry inside the global window must not write.' );
		xft213_clock( 10301 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'shoes' ), xft213_data( 2700 ) );
		xfacets_same( $writes + 1, count( $GLOBALS['xft213_writes'] ), 'After the window the entry must be written again.' );
		$entry = XFacets_Query_Budget_Log::entries_for_form( 7 )[0];
		xfacets_same( array( 2, 10000, 10301, 2700 ), array( $entry['count'], $entry['first_seen'], $entry['last_seen'], $entry['metrics']['nodes'] ), 'Without a persistent cache the throttled occurrence is not counted.' );
	},

	'with a persistent object cache, throttled occurrences are added at the next write' => function () {
		xft213_log_reset( true );
		xft213_clock( 20000 );
		$facets = xft213_log_facets( 7, 'shoes' );
		XFacets_Query_Budget_Log::record( $facets, xft213_data( 2400 ) );
		for ( $i = 1; $i <= 4; $i++ ) {
			xft213_clock( 20000 + $i * 30 );
			XFacets_Query_Budget_Log::record( $facets, xft213_data( 2400 ) );
		}
		xft213_clock( 20400 );
		XFacets_Query_Budget_Log::record( $facets, xft213_data( 2400 ) );
		xfacets_same( 6, XFacets_Query_Budget_Log::entries_for_form( 7 )[0]['count'], 'All six occurrences must be counted.' );
	},

	'bounded: at most 50 entries, the least recently seen evicted' => function () {
		xft213_log_reset();
		for ( $i = 0; $i < 60; $i++ ) {
			xft213_clock( 30000 + $i * 20 );
			XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'term-' . $i ), xft213_data( 2001 ) );
		}
		$entries = XFacets_Query_Budget_Log::entries_for_form( 7 );
		xfacets_same( 50, count( $entries ), 'The log must keep 50 entries.' );
		xfacets_same( 'term-59', $entries[0]['pin_term'], 'The newest entry is missing.' );
		xfacets_same( 'term-10', $entries[49]['pin_term'], 'The oldest entries were not the ones evicted.' );
	},

	'clear_for_form removes only that form' => function () {
		xft213_log_reset();
		xft213_clock( 40000 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 7, 'shoes' ), xft213_data( 2001 ) );
		xft213_clock( 40020 );
		XFacets_Query_Budget_Log::record( xft213_log_facets( 8, 'shoes' ), xft213_data( 2001 ) );
		XFacets_Query_Budget_Log::clear_for_form( 7 );
		xfacets_same( array(), XFacets_Query_Budget_Log::entries_for_form( 7 ), 'Form 7 was not cleared.' );
		xfacets_same( 1, count( XFacets_Query_Budget_Log::entries_for_form( 8 ) ), 'Form 8 was cleared too.' );
	},

	'a corrupt option reads as empty' => function () {
		xft213_log_reset();
		$GLOBALS['xft213_options'][ XFacets_Query_Budget_Log::OPTION ] = array( 'entries' => array( 'x' => 'junk', 'y' => array( 'form_id' => 7 ) ) );
		xfacets_same( array(), XFacets_Query_Budget_Log::entries_for_form( 7 ), 'Malformed entries must be ignored.' );
	},
);

xfacets_run( $tests, 'XFT-213 query budget log' );

<?php
/**
 * Worker process for `popular.php`: a second database client, so overlapping writes are real.
 * Run only by that scenario, through `wp eval-file`, with its job in XFT_POPULAR_JOB (JSON).
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

if ( ! defined( 'XFT_INT_STATE_DIR' ) || ! class_exists( 'XFacets_Facet_Usage_Store' ) ) {
	fwrite( STDERR, "Run only from popular.php in the integration runtime.\n" );
	exit( 1 );
}

$job = json_decode( (string) getenv( 'XFT_POPULAR_JOB' ), true );
if ( 'record' === ( $job['op'] ?? '' ) ) {
	// The same batch as every other worker, through the production write path.
	$result = ( new XFacets_Facet_Usage_Store() )->record( $job['events'], (int) $job['now'], (string) $job['secret'] );
	echo wp_json_encode( is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : $result );
} elseif ( 'hold_visit' === ( $job['op'] ?? '' ) ) {
	// An overlapping request that captured the previous UTC day: it has written the visit mark
	// and its counter but commits only after the other request is already waiting on that mark.
	global $wpdb;
	$marks = XFacets_Facet_Usage_Store::marks_table();
	$daily = XFacets_Facet_Usage_Store::daily_table();
	$event = $job['event'];
	$wpdb->query( 'START TRANSACTION' );
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$marks} (mark, day) VALUES (UNHEX(%s), %s)", $job['mark'], $job['day'] ) ); // phpcs:ignore
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$daily} (day, lang, form_id, category_id, revision, facet_id, count) VALUES (%s, %s, %d, %d, %s, 0, 1)", $job['day'], $event['lang'], $event['form_id'], $event['category_id'], $event['revision'] ) ); // phpcs:ignore
	file_put_contents( $job['flag'], 'held' );
	usleep( (int) $job['hold_ms'] * 1000 );
	$wpdb->query( 'COMMIT' );
	echo 'committed';
}

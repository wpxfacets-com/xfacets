<?php
/**
 * End-to-end synthetic Search Analytics check through the managed gateway.
 *
 * The check enables Analytics on the assigned Main slot, writes one unmistakably synthetic
 * zero-result query, verifies the report projection, then deletes and recreates only the exact
 * analytics target. It deliberately leaves Analytics enabled and the analytics target empty.
 * The product target is observed before and after and is never reset or addressed directly.
 *
 * Run with:
 * wp --path=/path/to/site eval-file \
 *   wp-content/plugins/xfacets/tests/manual/test-search-analytics-gateway-canary.php
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'This canary check must run through WP-CLI.' );
}

/** Return a successful value or stop with a credential-free error. */
$unwrap = static function ( $value, string $stage ) {
	if ( is_wp_error( $value ) ) {
		throw new RuntimeException(
			sprintf( '%s failed (%s): %s', $stage, $value->get_error_code(), $value->get_error_message() )
		);
	}

	return $value;
};

/** Require one canary invariant. */
$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
$assert( $assignment instanceof \XFacets\Indexables\XFacets_Index_Slot_Assignment, 'A managed slot assignment is required.' );
$assert( 1 === $assignment->slot(), 'The canary check is restricted to Main / slot 1.' );
$assert( $assignment->analytics_eligible(), 'The assigned slot is not eligible for Search Analytics.' );

$client       = new XFacets_Gateway_Client();
$adapter      = new XFacets_Gateway_Search_Analytics_Adapter( $client );
$lifecycle    = new XFacets_Search_Analytics_Lifecycle();
$normalizer   = new XFacets_Search_Analytics_Normalizer();
$filters      = array(
	'range_days' => 7,
	'view'       => 'zero',
	'language'   => 'all',
	'sort'       => 'searches_desc',
	'page'       => 1,
	'per_page'   => 25,
);
$synthetic_query = 'canary synthetic zero results 20260820';
$fixture_written = false;
$fixture_cleaned = false;

try {
	$before = $unwrap( $client->status(), 'Product status before Analytics activation' );
	$assert( 'ready' === $before['status'], 'The managed product transport is not ready.' );
	$assert( true === $before['capabilities']['analytics'], 'The gateway did not advertise Main Analytics capability.' );
	$assert( true === $before['capabilities']['analytics_read_main'], 'The gateway did not advertise the separate Main Analytics read capability.' );
	$product_count = $before['products']['document_count'];

	$enabled = $unwrap( $lifecycle->enable(), 'Analytics setup and activation' );
	$assert( true === $enabled['enabled'], 'Search Analytics was not persisted as enabled.' );
	$assert(
		XFacets_Search_Analytics_State::NOTICE_VERSION === $enabled['notice_version'],
		'The persisted disclosure version is not current.'
	);

	$normalized = $unwrap(
		$normalizer->normalize( $synthetic_query, 'en_US', gmdate( 'Y-m-d' ) ),
		'Synthetic query normalization'
	);
	$delta = $unwrap(
		XFacets_Search_Analytics_Delta::from_normalized( $normalized, 0, 0 ),
		'Synthetic zero-result delta creation'
	);
	$unwrap( $adapter->commit( $delta ), 'Synthetic Analytics commit' );
	$fixture_written = true;

	// Analytics commits intentionally use refresh=false. Poll the bounded read model while
	// Elasticsearch completes its normal near-real-time refresh rather than forcing a refresh.
	$matches = array();
	for ( $attempt = 0; $attempt < 10 && array() === $matches; ++$attempt ) {
		if ( 0 < $attempt ) {
			usleep( 500000 );
		}
		$report = $unwrap( $adapter->report( $filters ), 'Analytics report after synthetic commit' );
		$matches = array_values(
			array_filter(
				$report['rows'],
				static fn( array $row ): bool => $synthetic_query === $row['query']
			)
		);
	}
	$assert( 1 === count( $matches ), 'The synthetic zero-result query was not returned exactly once.' );
	$assert( 1 === $matches[0]['searches'], 'The synthetic query count is not exactly one.' );

	$deleted = $unwrap( $lifecycle->delete_now(), 'Synthetic Analytics cleanup' );
	$fixture_cleaned = true;
	$assert( true === $deleted['enabled'], 'Analytics was disabled while cleaning synthetic data.' );

	$empty = $unwrap( $adapter->report( $filters ), 'Analytics report after cleanup' );
	$assert( 0 === $empty['summary']['searches'], 'The recreated analytics target is not empty.' );
	$assert( array() === $empty['rows'], 'The recreated analytics report still contains rows.' );

	$after = $unwrap( $client->status(), 'Product status after Analytics cleanup' );
	$assert( 'ready' === $after['status'], 'The managed product transport is no longer ready.' );
	$assert(
		$product_count === $after['products']['document_count'],
		'The product document count changed during the Analytics-only canary check.'
	);

	$scheduled = function_exists( 'as_has_scheduled_action' )
		? as_has_scheduled_action(
			XFacets_Search_Analytics_Lifecycle::DAILY_HOOK,
			array(),
			XFacets_Search_Analytics_Lifecycle::ACTION_GROUP
		)
		: null;

	WP_CLI::log(
		wp_json_encode(
			array(
				'gateway_status'              => $after['status'],
				'analytics_enabled'           => true,
				'analytics_fixture_removed'   => true,
				'analytics_report_searches'   => $empty['summary']['searches'],
				'product_documents_before'    => $product_count,
				'product_documents_after'     => $after['products']['document_count'],
				'daily_retention_is_scheduled' => (bool) $scheduled,
			),
			JSON_PRETTY_PRINT
		)
	);
} catch ( Throwable $error ) {
	WP_CLI::error( $error->getMessage(), false );
	throw $error;
} finally {
	if ( $fixture_written && ! $fixture_cleaned ) {
		$cleanup = $adapter->delete( true );
		if ( is_wp_error( $cleanup ) ) {
			WP_CLI::warning( 'Synthetic Analytics cleanup failed; use the confirmed Analytics delete action before further testing.' );
		} else {
			WP_CLI::log( 'Synthetic Analytics fixture was removed after the failed check.' );
		}
	}
}

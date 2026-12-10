<?php
/** Static Phase E.3 ordering and uninstall safety contracts. */

declare(strict_types=1);

/** Return one method body using its next documented method as a bounded delimiter. */
function xfacets_disconnect_method( string $source, string $method, string $next_method ): string {
	$start = strpos( $source, 'function ' . $method . '()' );
	$end   = strpos( $source, 'function ' . $next_method . '()', false === $start ? 0 : $start + 1 );
	if ( false === $start || false === $end || $end <= $start ) {
		throw new RuntimeException( 'Could not isolate Settings method ' . $method . '.' );
	}

	return substr( $source, $start, $end - $start );
}

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['settings_fail_closed_before_managed_access_or_license_is_revoked'] = static function (): void {
	$source = file_get_contents( dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-settings.php' );
	xfacets_true(  is_string( $source ), 'Settings source could not be read.' );

	$disconnect = xfacets_disconnect_method( $source, 'disconnect_form', 'deactivate_licence_form' );
	$deactivate = xfacets_disconnect_method( $source, 'deactivate_licence_form', 'flush_gateway_entitlement' );
	foreach ( array( 'disconnect' => $disconnect, 'deactivate' => $deactivate ) as $operation => $body ) {
		$guard = strpos( $body, 'self::prepare_search_analytics_disconnect();' );
		$write = strpos( $body, 'self::update_xfacets_settings(' );
		xfacets_true(  false !== $guard && false !== $write && $guard < $write, ucfirst( $operation ) . ' revokes managed access before analytics is durably fail-closed.' );
	}
	xfacets_true(  str_contains( $source, "new WP_Error( 'xfacets_search_analytics_lifecycle_unavailable' )" ), 'A missing lifecycle class no longer blocks managed-access revocation.' );
};

$tests['deactivation_copy_explains_separate_analytics_delete'] = static function (): void {
	$elastic = file_get_contents( dirname( __DIR__ ) . '/assets/vue/src/apps/admin/settings/ElasticServerTab.vue' );
	$license = file_get_contents( dirname( __DIR__ ) . '/assets/vue/src/apps/admin/settings/LicenseTab.vue' );

	xfacets_true(  str_contains( (string) $license, 'does not delete stored analytics' ), 'License deactivation no longer distinguishes stop from deletion.' );
	xfacets_true(  str_contains( (string) $license, 'Delete analytics first' ), 'License deactivation no longer directs immediate deletion to the explicit lifecycle action.' );
	xfacets_true(  str_contains( (string) $license, 'managed-service access' ), 'License deactivation still describes obsolete Elasticsearch credentials.' );
	xfacets_true(  ! str_contains( (string) $elastic, 'config.urls.disconnect' ), 'The settings UI exposes a local-only disconnect that cannot release its control-plane slot.' );
};

$tests['leaving_main_stops_collection_before_the_control_plane_switch'] = static function (): void {
	$source = file_get_contents( dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-index-slots-ajax.php' );
	xfacets_true(  is_string( $source ), 'Index-slot AJAX source could not be read.' );

	$switch_start = strpos( $source, 'function ajax_switch_index_slot()' );
	$switch_end   = strpos( $source, 'function prepare_search_analytics_slot_switch(', false === $switch_start ? 0 : $switch_start + 1 );
	xfacets_true(  false !== $switch_start && false !== $switch_end && $switch_end > $switch_start, 'Could not isolate the slot-switch orchestrator.' );
	$switch = substr( $source, $switch_start, $switch_end - $switch_start );
	$guard  = strpos( $switch, 'self::prepare_search_analytics_slot_switch( $current, $input[\'slot\'] );' );
	$remote = strpos( $switch, '->switch_slot( $input[\'slot\']' );
	xfacets_true(  false !== $guard && false !== $remote && $guard < $remote, 'The control-plane switch can run before Main-only analytics is stopped locally.' );

	$helper_start = $switch_end;
	$helper_end   = strpos( $source, 'function verify_ajax_request()', $helper_start );
	xfacets_true(  false !== $helper_end && $helper_end > $helper_start, 'Could not isolate the analytics slot-switch guard.' );
	$helper = substr( $source, $helper_start, $helper_end - $helper_start );
	xfacets_true(  str_contains( $helper, 'MAIN_SLOT !== $current->slot()' ), 'The guard no longer distinguishes departure from Main.' );
	xfacets_true(  str_contains( $helper, 'MAIN_SLOT === $target_slot' ), 'The guard can stop collection while remaining on Main.' );
	xfacets_true(  str_contains( $helper, ')->disconnect()' ), 'Leaving Main no longer uses the durable local disconnect lifecycle.' );
	xfacets_true(  str_contains( $helper, 'xfacets_search_analytics_disconnect_failed' ), 'A lifecycle failure no longer blocks the slot change.' );
};

$tests['uninstall_never_attempts_remote_analytics_deletion'] = static function (): void {
	$source = file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
	xfacets_true(  is_string( $source ), 'Uninstall source could not be read.' );
	foreach ( array( 'wp_remote_', 'authenticated_api_request', 'XFacets_Gateway', '/analytics/delete', 'delete_index' ) as $remote_primitive ) {
		xfacets_true(  ! str_contains( $source, $remote_primitive ), 'Uninstall gained a remote destructive primitive: ' . $remote_primitive );
	}
};

xfacets_run( $tests, 'Search Analytics disconnect tests' );

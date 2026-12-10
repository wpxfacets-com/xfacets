<?php
/**
 * Verifies clean Free-mode uninstall (no Semantic Search option stored, no GET_LOCK required)
 * and Free-mode wp-admin Managed Elasticsearch messaging/link hygiene.
 *
 * Run with: php tests/test-admin-free-mode-uninstall.php
 *
 * @package XFacets/Tests
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'WP_UNINSTALL_PLUGIN', true );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );

$GLOBALS['xf_free_deleted_options']    = array();
$GLOBALS['xf_free_deleted_transients'] = array();
$GLOBALS['xf_free_queries']            = array();
$GLOBALS['xf_free_lock_calls']         = 0;
$GLOBALS['xf_free_wp_die_called']      = false;

function is_multisite() {
	return false;
}

function delete_option( $name ) {
	$GLOBALS['xf_free_deleted_options'][] = $name;
	return true;
}

function delete_transient( $name ) {
	$GLOBALS['xf_free_deleted_transients'][] = $name;
	return true;
}

function esc_html__( $text, $domain = null ) {
	return $text;
}

function wp_die( $message = '' ) {
	$GLOBALS['xf_free_wp_die_called'] = true;
	throw new RuntimeException( 'Unexpected wp_die during Free uninstall: ' . (string) $message );
}

function remove_role( $role ) {}

function wp_roles() {
	return new class() {
		public $roles = array();
		public function get_role( $name ) {
			return null;
		}
	};
}

$GLOBALS['wpdb'] = new class() {
	public string $prefix  = 'wp_';
	public string $options = 'wp_options';

	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
	}

	public function get_var( $query ) {
		if ( false !== stripos( $query, 'GET_LOCK' ) ) {
			++$GLOBALS['xf_free_lock_calls'];
			return '0';
		}

		// Simulate clean Free install: xfacets_ai_search_settings option does not exist.
		return null;
	}

	public function get_results( $query, $output = OBJECT ) {
		return array();
	}

	public function query( $query ) {
		$GLOBALS['xf_free_queries'][] = $query;
		return 1;
	}
};

require_once __DIR__ . '/lib/assertions.php';

$tests = array();

$tests['clean_free_uninstall_succeeds_without_acquiring_mysql_lock'] = static function (): void {
	require dirname( __DIR__ ) . '/uninstall.php';

	xfacets_false( $GLOBALS['xf_free_wp_die_called'], 'Free uninstall must never call wp_die().' );
	xfacets_same( 0, $GLOBALS['xf_free_lock_calls'], 'Free uninstall without AI Search state must not call GET_LOCK.' );
	xfacets_true( in_array( 'xfacets_db_version', $GLOBALS['xf_free_deleted_options'], true ), 'Uninstall did not delete xfacets_db_version.' );
	xfacets_true( in_array( 'xfacets_settings', $GLOBALS['xf_free_deleted_options'], true ), 'Uninstall did not delete stored credentials in xfacets_settings.' );
	xfacets_true( in_array( 'xfacets_mcp_settings', $GLOBALS['xf_free_deleted_options'], true ), 'Uninstall did not delete xfacets_mcp_settings.' );
	xfacets_true( in_array( 'xfacets_mcp_status_v1', $GLOBALS['xf_free_deleted_transients'], true ), 'Uninstall did not delete xfacets_mcp_status_v1.' );
	xfacets_same( 5, count( $GLOBALS['xf_free_queries'] ), 'Uninstall did not drop all 5 plugin tables.' );
};

$tests['admin_free_ui_links_discreetly_to_wpxfacets_without_pro_or_auto_update_copy'] = static function (): void {
	$license    = (string) file_get_contents( dirname( __DIR__ ) . '/assets/vue/src/apps/admin/settings/LicenseTab.vue' );
	$connection = (string) file_get_contents( dirname( __DIR__ ) . '/assets/vue/src/apps/admin/elastic-server/ConnectionTab.vue' );
	$banner     = (string) file_get_contents( dirname( __DIR__ ) . '/assets/vue/src/components/admin/FreePlanBanner.vue' );
	$navigation = (string) file_get_contents( dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-navigation.php' );

	$pricing_url = 'https://www.wpxfacets.com/managed-elasticsearch/';
	xfacets_contains( $pricing_url, $navigation, 'XFacets_Admin_Navigation is missing the canonical wpxfacets.com pricing URL.' );
	xfacets_not_contains( 'utm_source', $navigation, 'Admin upgrade links must not carry referral tracking parameters (Guideline 11).' );
	xfacets_contains( $pricing_url, $banner, 'FreePlanBanner is missing the discreet wpxfacets.com subscription link.' );
	xfacets_not_contains( 'utm_source', $banner, 'FreePlanBanner must not carry referral tracking parameters (Guideline 11).' );
	xfacets_contains( 'rel="noopener noreferrer"', $banner, 'FreePlanBanner external link must include rel="noopener noreferrer".' );

	xfacets_contains( $pricing_url, $license, 'LicenseTab is missing the discreet wpxfacets.com subscription link.' );
	xfacets_contains( 'rel="noopener noreferrer"', $license, 'LicenseTab external link must include rel="noopener noreferrer".' );
	xfacets_not_contains( 'XFacets Pro license', $license, 'LicenseTab still uses outdated Pro license copy.' );
	xfacets_not_contains( 'Automatic updates are enabled', $license, 'LicenseTab still mentions private automatic updates.' );

	xfacets_contains( $pricing_url, $connection, 'ConnectionTab is missing the discreet wpxfacets.com subscription link.' );
	xfacets_contains( 'rel="noopener noreferrer"', $connection, 'ConnectionTab external link must include rel="noopener noreferrer".' );
};

xfacets_run( $tests, 'Free mode uninstall and admin UI' );

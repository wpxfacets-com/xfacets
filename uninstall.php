<?php
/**
 * Removes XFacets-owned data when the plugin is deleted from wp-admin.
 *
 * Only tables and options the plugin created are touched. Facets, filter forms and product
 * specifications live in post types and taxonomies that WordPress does not delete on uninstall
 * either — losing a merchant's filter configuration because they deleted a plugin to test
 * something would be worse than leaving rows behind.
 *
 * @package XFacets
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Drop the synonym and Popular Facets tables and their bookkeeping options for one site.
 *
 * @return void
 */
function xfacets_uninstall_site() {
	global $wpdb;

	$tables = array(
		$wpdb->prefix . 'xfacets_synonym_terms',
		$wpdb->prefix . 'xfacets_synonyms',
		$wpdb->prefix . 'xfacets_facet_usage_marks',
		$wpdb->prefix . 'xfacets_facet_usage_daily',
		$wpdb->prefix . 'xfacets_facet_usage_revisions',
	);

	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table names are internal, and uninstall is the one place DROP belongs.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	// Remove plugin-owned credentials, connection state, and bookkeeping options.
	delete_option( 'xfacets_settings' );
	delete_option( 'xfacets_es_verified_connection' );
	delete_option( 'xfacets_es_config' );
	delete_option( 'xfacets_sync' );
	delete_option( 'xfacets_index_slot_assignment' );
	delete_option( 'xfacets_search_analytics_state' );
	delete_option( 'xfacets_search_analytics_dpa_status' );
	delete_option( 'xfacets_gateway_sync_metadata_state' );
	delete_option( 'xfacets_catalog_language_manifest_v1' );
	delete_option( 'xfacets_catalog_language_manifest_revision' );
	delete_option( '_xfacets_max_indexed_products' );
	delete_option( 'xfacets_es_synonyms_state' );
	delete_option( 'xfacets_facet_usage_state' );
	delete_option( 'xfacets_db_version' );
	delete_option( 'xfacets_taxonomy_revision' );
	delete_option( 'xfacets_mcp_settings' );

	delete_transient( 'xfacets_subscription_cache' );
	delete_transient( '_xfacet_helper_subscription' );
	delete_transient( 'xfacets_mcp_status_v1' );
	delete_transient( 'xfacets_gateway_entitlement_v1' );
	delete_transient( 'xfacets_gateway_capabilities_v1' );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'xfacets-ai-search' );
	}

	// Site MCP server: remove the agent role and capability from all roles.
	require_once __DIR__ . '/includes/mcp/class-xfacets-mcp-access.php';
	XFacets_MCP_Access::uninstall_roles();

	// Retain unresolved Semantic Search withdrawal for a later reinstall/operator; never retain
	// a local enable. On clean Free installs where Semantic Search was never stored, skip the lock.
	// If an existing record is malformed, preserve it for recovery without aborting uninstall.
	require_once __DIR__ . '/includes/datastores/class-xfacets-index-slot-datastore.php';
	require_once __DIR__ . '/includes/gateway/class-xfacets-ai-search-settings.php';
	$ai_store    = XFacets_Index_Slot_Datastore::instance();
	$ai_precheck = $ai_store->read( XFacets_AI_Search_Settings::OPTION );
	if ( ! $ai_precheck['ok'] || null !== $ai_precheck['value'] ) {
		if ( ! $ai_store->acquire_lock() ) {
			wp_die( esc_html__( 'Semantic Search state could not be stopped safely. Retry deletion.', 'xfacets' ) );
		}
		try {
			$ai_row   = $ai_store->read( XFacets_AI_Search_Settings::OPTION );
			$ai_state = $ai_row['ok'] ? XFacets_AI_Search_Settings::decode( $ai_row['value'] ) : null;
			if ( is_array( $ai_state ) ) {
				if ( $ai_state['enabled'] ) {
					$ai_state['enabled']   = false;
					$ai_state['pending']   = true;
					$ai_state['attempt']   = 0;
					$ai_state['operation'] = wp_generate_uuid4();
					$ai_result             = $ai_store->replace_fenced( XFacets_AI_Search_Settings::OPTION, $ai_row['value'], serialize( $ai_state ) );
					if ( ! in_array( $ai_result, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true ) ) {
						wp_die( esc_html__( 'Semantic Search state could not be stopped safely. Retry deletion.', 'xfacets' ) );
					}
				} elseif ( ! $ai_state['pending'] && null !== $ai_row['value'] ) {
					$ai_store->delete_fenced( XFacets_AI_Search_Settings::OPTION, $ai_row['value'] );
				}
			}
		} finally {
			$ai_store->release_lock();
		}
	}
}

if ( is_multisite() ) {
	// `xfacets_uninstall_site()` works per blog because it reads `$wpdb->prefix`, which
	// `switch_to_blog()` updates.
	$xfacets_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $xfacets_sites as $xfacets_site_id ) {
		switch_to_blog( $xfacets_site_id );
		xfacets_uninstall_site();
		restore_current_blog();
	}
} else {
	xfacets_uninstall_site();
}

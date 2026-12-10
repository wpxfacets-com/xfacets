<?php
/**
 * Site-level xFacets state for the site MCP tools.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

/**
 * Plugin version, engine mode, catalogue languages, the managed assignment as browser-safe
 * semantics, and the sync/stale summary. Read from this site's own options only.
 *
 * The assignment exposes slot, role, index mode and the full-sync gate — never the physical
 * index name, cache-server ID or revision, which identify infrastructure rather than state.
 */
final class XFacets_Site_Overview_Reader {

	/** Most languages listed. */
	const MAX_LANGUAGES = 16;

	/** Stale-reason codes. The only producer today is a term edit that fanned out too far. */
	const STALE_REASON_CODES = array( 'term_edited' );

	public static function read(): array {
		$settings = XFacets_Admin_Settings::get_settings();
		$mode     = (string) ( $settings['general']['product']['filter_mode'] ?? 'wp-query' );

		return array(
			'plugin_version' => defined( 'XFacets_VERSION' ) ? (string) XFacets_VERSION : '',
			'engine_mode'    => 'elastic-search' === $mode ? 'managed' : 'wordpress',
			'languages'      => self::languages(),
			'assignment'     => self::assignment(),
			'sync'           => self::sync(),
		);
	}

	private static function languages(): array {
		$adapter     = xfacets_get_catalog_language_adapter();
		$definitions = is_wp_error( $adapter ) ? $adapter : xfacets_get_catalog_language_definitions( $adapter );
		$default     = is_wp_error( $adapter ) ? $adapter : xfacets_get_default_catalog_language( $adapter );
		$active      = array();
		foreach ( is_wp_error( $definitions ) ? array() : $definitions as $definition ) {
			$language = is_array( $definition ) ? xfacets_normalize_catalog_language( $definition['language'] ?? '' ) : '';
			if ( '' !== $language && ! in_array( $language, $active, true ) ) {
				$active[] = $language;
			}
		}

		return array(
			'adapter'   => is_wp_error( $adapter ) ? 'unresolved' : $adapter,
			'active'    => array_slice( $active, 0, self::MAX_LANGUAGES ),
			'default'   => is_wp_error( $default ) ? '' : (string) $default,
			'truncated' => self::MAX_LANGUAGES < count( $active ),
		);
	}

	private static function assignment(): ?array {
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( null === $assignment ) {
			return null;
		}

		return array(
			'slot'               => $assignment->slot(),
			'role'               => $assignment->role(),
			'index_mode'         => $assignment->index_mode(),
			'full_sync_required' => $assignment->requires_full_sync(),
		);
	}

	private static function sync(): array {
		$state = new XFacets_Sync_State();
		$log   = $state->get_sync_log();
		$stale = $state->get_stale_state();
		$end   = (int) ( $log['end_time_gmt'] ?? 0 );
		$since = (int) ( $stale['since'] ?? 0 );

		return array(
			'last_sync_end_gmt'        => 0 < $end ? gmdate( 'Y-m-d\TH:i:s\Z', $end ) : '',
			'last_sync_remaining_only' => ! empty( $log['only_remaining'] ),
			'running'                  => ! empty( $log['running'] ),
			'stale'                    => ! empty( $stale['stale'] ),
			'stale_since_gmt'          => 0 < $since ? gmdate( 'Y-m-d\TH:i:s\Z', $since ) : '',
			'stale_affected'           => max( 0, (int) ( $stale['affected'] ?? 0 ) ),
			// The stored reasons are sentences naming terms; only their code leaves the site.
			'stale_reasons'            => array() === (array) ( $stale['reasons'] ?? array() ) ? array() : self::STALE_REASON_CODES,
		);
	}
}

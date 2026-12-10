<?php
/**
 * Opt-in setting of the site MCP server.
 *
 * @package XFacets/MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * `xfacets_mcp_settings` = `{ enabled: bool }`, off by default.
 *
 * Kept outside `xfacets_settings` on purpose: that option's save handler rebuilds the whole array
 * and flushes the gateway entitlement, which this switch has no reason to touch. Autoloaded
 * because the gate reads it on every REST request.
 */
final class XFacets_MCP_Settings {

	const OPTION = 'xfacets_mcp_settings';

	/** @return array{enabled: bool} */
	public static function get(): array {
		return self::sanitize( get_option( self::OPTION, array() ) );
	}

	public static function enabled(): bool {
		return self::get()['enabled'];
	}

	/**
	 * @param mixed $value Stored or submitted value.
	 * @return array{enabled: bool}
	 */
	public static function sanitize( $value ): array {
		return array( 'enabled' => is_array( $value ) && true === ( $value['enabled'] ?? null ) );
	}

	/** Store the switch. Returns false when nothing changed or the write failed. */
	public static function save( bool $enabled ): bool {
		return update_option( self::OPTION, array( 'enabled' => $enabled ), true );
	}
}

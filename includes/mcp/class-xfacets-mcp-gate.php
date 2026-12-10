<?php
/**
 * Whether the site MCP server may exist on this request.
 *
 * @package XFacets/MCP
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

/**
 * Cheap, network-free checks in a fixed order: the merchant's opt-in, single site, a managed
 * environment assignment, the WordPress Abilities API, and the canonical MCP Adapter plugin in the
 * tested version range. Only `ok` registers the ability category, the abilities and the server.
 *
 * A copy of the adapter bundled inside another plugin (WooCommerce ships 0.1.0) is not accepted:
 * its version and lifecycle belong to that plugin. Provenance follows the adapter's own
 * `Autoloader::is_loaded_elsewhere()` rule — only the canonical plugin bootstrap defines
 * `WP_MCP_DIR`, and the loaded `McpAdapter` must live under it. `WP_MCP_VERSION` alone proves
 * nothing, because bundled 0.7+ copies define it themselves.
 */
final class XFacets_MCP_Gate {

	/** Lowest tested adapter version, inclusive. */
	const MIN_VERSION = '0.7.1';

	/** First untested adapter version, exclusive. */
	const MAX_VERSION = '0.8.0';

	const ADAPTER_CLASS = 'WP\\MCP\\Core\\McpAdapter';

	/**
	 * @return string ok, disabled, multisite, free, abilities_missing, adapter_missing,
	 *                adapter_bundled_only or adapter_version_unsupported.
	 */
	public static function evaluate(): string {
		if ( ! XFacets_MCP_Settings::enabled() ) {
			return 'disabled';
		}
		if ( is_multisite() ) {
			return 'multisite';
		}
		// Any slot 1/2/3. No licence call: an expired subscription that still has a stored
		// assignment shows up as `unavailable` from the gateway, not here.
		if ( null === XFacets_Index_Slot_Assignment::current() ) {
			return 'free';
		}
		if ( ! function_exists( 'wp_register_ability' ) || ! class_exists( 'WP_Ability' ) ) {
			return 'abilities_missing';
		}
		if ( ! class_exists( self::ADAPTER_CLASS ) ) {
			return 'adapter_missing';
		}

		return self::adapter_state(
			defined( self::ADAPTER_CLASS . '::VERSION' ) ? (string) constant( self::ADAPTER_CLASS . '::VERSION' ) : null,
			defined( self::ADAPTER_CLASS . '::DIR' ) ? (string) constant( self::ADAPTER_CLASS . '::DIR' ) : null,
			defined( 'WP_MCP_DIR' ) ? (string) constant( 'WP_MCP_DIR' ) : null
		);
	}

	public static function is_open(): bool {
		return 'ok' === self::evaluate();
	}

	/**
	 * Provenance and version verdict of a loaded adapter.
	 *
	 * @param string|null $version       `McpAdapter::VERSION`.
	 * @param string|null $adapter_dir   `McpAdapter::DIR`, null when the class has none (0.1.x).
	 * @param string|null $canonical_dir `WP_MCP_DIR`, null when the canonical plugin is not loaded.
	 * @return string ok, adapter_bundled_only or adapter_version_unsupported.
	 */
	public static function adapter_state( ?string $version, ?string $adapter_dir, ?string $canonical_dir ): string {
		if ( null === $adapter_dir || null === $canonical_dir || '' === $canonical_dir
			|| ! str_starts_with( wp_normalize_path( $adapter_dir ), wp_normalize_path( $canonical_dir ) ) ) {
			return 'adapter_bundled_only';
		}
		if ( null === $version
			|| ! version_compare( $version, self::MIN_VERSION, '>=' )
			|| ! version_compare( $version, self::MAX_VERSION, '<' ) ) {
			return 'adapter_version_unsupported';
		}

		return 'ok';
	}

	/** One fixed sentence per gate code, for the settings card and the admin notice. */
	public static function message( string $code ): string {
		switch ( $code ) {
			case 'ok':
				return __( 'Agent access is on. AI clients can connect to this site’s xFacets MCP server with a dedicated user.', 'xfacets' );
			case 'disabled':
				return __( 'Agent access is off.', 'xfacets' );
			case 'multisite':
				return __( 'Agent access is not available on a multisite network.', 'xfacets' );
			case 'free':
				return __( 'Agent access needs a managed xFacets environment assigned to this site.', 'xfacets' );
			case 'abilities_missing':
				return __( 'Agent access needs the WordPress Abilities API (WordPress 6.9 or later).', 'xfacets' );
			case 'adapter_missing':
				return __( 'Agent access needs the MCP Adapter plugin. Install and activate it to turn on the xFacets MCP server.', 'xfacets' );
			case 'adapter_bundled_only':
				return __( 'Agent access needs the MCP Adapter plugin itself; a copy bundled inside another plugin is not used.', 'xfacets' );
			case 'adapter_version_unsupported':
				return __( 'Agent access needs MCP Adapter version 0.7.x; the active version has not been tested with xFacets.', 'xfacets' );
		}

		return '';
	}
}

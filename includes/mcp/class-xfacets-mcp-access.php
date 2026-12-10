<?php
/**
 * Who may use the site MCP server.
 *
 * @package XFacets/MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * One capability for every xFacets ability and the server transport, granted to administrators
 * and to a dedicated read-only role meant for an agent's own WordPress user.
 *
 * The grant is stored (`add_cap`), not computed per request: it is visible and removable with any
 * role editor. Installed by the DB migration and on activation; removed on uninstall.
 */
final class XFacets_MCP_Access {

	const CAPABILITY = 'xfacets_read_site_config';

	const ROLE = 'xfacets_agent';

	/** Create the agent role and grant administrators the capability. Idempotent. */
	public static function install_roles(): void {
		$role = get_role( self::ROLE );
		if ( null === $role ) {
			add_role(
				self::ROLE,
				__( 'xFacets agent (read-only)', 'xfacets' ),
				array(
					'read'           => true,
					self::CAPABILITY => true,
				)
			);
		} elseif ( ! $role->has_cap( self::CAPABILITY ) ) {
			$role->add_cap( self::CAPABILITY );
		}

		$administrator = get_role( 'administrator' );
		if ( null !== $administrator && ! $administrator->has_cap( self::CAPABILITY ) ) {
			$administrator->add_cap( self::CAPABILITY );
		}
	}

	/** Remove the agent role and the capability from every role. */
	public static function uninstall_roles(): void {
		remove_role( self::ROLE );
		foreach ( array_keys( wp_roles()->roles ) as $name ) {
			$role = get_role( $name );
			if ( null !== $role && $role->has_cap( self::CAPABILITY ) ) {
				$role->remove_cap( self::CAPABILITY );
			}
		}
	}

	/**
	 * Transport check of the xFacets MCP server, called by the adapter for every request.
	 *
	 * @param WP_REST_Request $request Current request.
	 */
	public static function transport_permission( WP_REST_Request $request ): bool {
		return XFacets_MCP_Gate::is_open() && current_user_can( self::CAPABILITY );
	}

	/** Permission callback of every xFacets ability, independent of the transport. */
	public static function ability_permission(): bool {
		return current_user_can( self::CAPABILITY );
	}
}

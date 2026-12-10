<?php
/**
 * Registration of the xFacets site MCP server.
 *
 * @package XFacets/MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers, only while `XFacets_MCP_Gate` is open, the `xfacets` ability category, the xFacets
 * abilities and one dedicated server at `/wp-json/mcp/xfacets` inside the canonical MCP Adapter.
 *
 * The abilities are neither public MCP tools nor REST-exposed, so the adapter's default server
 * cannot discover or execute them; they are reachable only through this server, whose transport
 * requires `xfacets_read_site_config`. The default server itself is left alone.
 */
final class XFacets_MCP_Server {

	const CATEGORY = 'xfacets';

	const SERVER_ID = 'xfacets';

	public static function init(): void {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		add_action( 'mcp_adapter_init', array( __CLASS__, 'register_server' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * Every xFacets ability definition: the WordPress-local tools, plus the Elasticsearch tools
	 * when that class is loaded.
	 *
	 * @return array<string, array>
	 */
	public static function definitions(): array {
		$definitions = XFacets_MCP_Local_Tools::definitions();
		if ( class_exists( 'XFacets_MCP_Search_Tools' ) ) {
			$definitions += XFacets_MCP_Search_Tools::definitions();
		}

		return $definitions;
	}

	/**
	 * Names of the xFacets abilities that are actually registered.
	 *
	 * @return string[]
	 */
	public static function tool_names(): array {
		return array_values( array_filter( array_keys( self::definitions() ), 'wp_has_ability' ) );
	}

	public static function register_category(): void {
		if ( ! XFacets_MCP_Gate::is_open() ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'xFacets', 'xfacets' ),
				'description' => __( 'Read-only xFacets configuration and indexed-catalogue state of this site.', 'xfacets' ),
			)
		);
	}

	public static function register_abilities(): void {
		if ( ! XFacets_MCP_Gate::is_open() ) {
			return;
		}

		foreach ( self::definitions() as $name => $args ) {
			wp_register_ability( $name, $args );
		}
	}

	/**
	 * Create the server. A `WP_Error` from the adapter leaves the site without the server and is
	 * not surfaced: the settings card already says whether the requirements are met.
	 *
	 * @param object $adapter `WP\MCP\Core\McpAdapter`, passed by `mcp_adapter_init`.
	 */
	public static function register_server( $adapter ): void {
		if ( ! XFacets_MCP_Gate::is_open() || ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			return;
		}

		$adapter->create_server(
			self::SERVER_ID,
			'mcp',
			'xfacets',
			__( 'xFacets site (read-only)', 'xfacets' ),
			__( 'Read-only xFacets configuration and indexed-catalogue state of this site.', 'xfacets' ),
			XFacets_VERSION,
			array( 'WP\\MCP\\Transport\\HttpTransport' ),
			'WP\\MCP\\Infrastructure\\ErrorHandling\\NullMcpErrorHandler',
			'WP\\MCP\\Infrastructure\\Observability\\NullMcpObservabilityHandler',
			self::tool_names(),
			array(),
			array(),
			array( 'XFacets_MCP_Access', 'transport_permission' )
		);
	}

	/**
	 * On xFacets screens only, while agent access is switched on but cannot run: one fixed
	 * sentence naming the missing requirement.
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! XFacets_MCP_Settings::enabled() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 1 !== preg_match( '/^(toplevel_page_xfacets|xfacets_page_xfacets-)/', (string) $screen->id ) ) {
			return;
		}
		$code = XFacets_MCP_Gate::evaluate();
		if ( 'ok' === $code ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'xFacets agent access is not running.', 'xfacets' ),
			esc_html( XFacets_MCP_Gate::message( $code ) )
		);
	}
}

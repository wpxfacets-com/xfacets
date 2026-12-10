<?php
/**
 * XFT-181 admin placement contracts: the menu order and Elastic Server visibility in every
 * connection state, the moved Settings bookmarks, the Connection tab bootstrap, and the two
 * settings forms that each save only their own settings behind the existing capability and nonce.
 *
 * WordPress is stubbed; nothing here touches a database, an option store or a remote service.
 */

declare(strict_types=1);

namespace XFacets\Indexables {
	/** The managed slot assignment, as the tests set it. */
	final class XFacets_Index_Slot_Assignment {
		public static function current() {
			return $GLOBALS['xf_nav_assignment'];
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'XFacets_VERSION', '9.9.9' );

	final class XFacets_Indexer_Controller {
		public const DEFAULT_BATCH_SIZE = 300;

		public static function instance(): self {
			return new self();
		}

		public function get_sync_log(): array {
			return array( 'running' => $GLOBALS['xf_nav_sync_running'] );
		}
	}

	final class XFacets_Control_Plane_Client {
		public static function get_subscription_data() {
			return $GLOBALS['xf_nav_update'];
		}
		public static function get_cached_subscription_data() {
			return is_array( $GLOBALS['xf_nav_update'] ?? null ) ? $GLOBALS['xf_nav_update'] : false;
		}
	}

	/** Search Analytics stops cleanly; the legacy disconnect handler requires that first. */
	final class XFacets_Search_Analytics_Lifecycle {
		public function disconnect(): bool {
			return true;
		}
	}

	/** The environment coordinator's browser-safe projection, as the tests set it. */
	final class XFacets_Index_Slot_Coordinator {
		public function projection(): array {
			return $GLOBALS['xf_nav_environment'];
		}
	}

	/** Raised instead of the `exit` after a redirect, so a test can read the target. */
	final class XF_Nav_Redirect extends Exception {}

	/** A browser-safe assignment as the Connection tab receives it. */
	final class XF_Nav_Assignment {
		public function to_browser_array(): array {
			return array( 'slot' => 1, 'label' => 'Main', 'role' => 'main' );
		}
	}

	function xf_nav_reset(): void {
		$GLOBALS['xf_nav_options']      = array();
		$GLOBALS['xf_nav_writes']       = 0;
		$GLOBALS['xf_nav_submenus']     = array();
		$GLOBALS['xf_nav_actions']      = array();
		$GLOBALS['xf_nav_can']          = true;
		$GLOBALS['xf_nav_status']       = null;
		$GLOBALS['xf_nav_assignment']   = null;
		$GLOBALS['xf_nav_environment']  = array( 'state' => 'unassigned' );
		$GLOBALS['xf_nav_update']       = false;
		$GLOBALS['xf_nav_sync_running'] = false;
		$_GET    = array();
		$_POST   = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}
	xf_nav_reset();

	function add_action( $hook, $callback, $priority = 10, $args = 1 ): void {
		$GLOBALS['xf_nav_actions'][] = array( $hook, $callback );
	}
	function add_menu_page( ...$args ): string { return 'toplevel_page_xfacets'; }
	function add_submenu_page( $parent, $page_title, $menu_title, $capability, $slug, $callback ): string {
		$GLOBALS['xf_nav_submenus'][] = array( $parent, $menu_title, $capability, $slug );
		return 'xfacets_page_' . $slug;
	}
	function __( $text, $domain = 'default' ) { return $text; }
	function admin_url( $path = '' ): string { return 'https://shop.test/wp-admin/' . ltrim( (string) $path, '/' ); }
	function add_query_arg( array $args, string $url ): string {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
	}
	function current_user_can( $capability ): bool { return 'manage_options' === $capability && $GLOBALS['xf_nav_can']; }
	function wp_verify_nonce( $nonce, $action ) { return 'valid-' . $action === $nonce ? 1 : false; }
	function sanitize_text_field( $value ): string { return trim( (string) $value ); }
	function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
	function wp_unslash( $value ) { return $value; }
	function absint( $value ): int { return abs( (int) $value ); }
	function shortcode_atts( $pairs, $atts, $shortcode = '' ) { return array_merge( $pairs, is_array( $atts ) ? $atts : array() ); }
	function get_option( $name, $default = false ) { return $GLOBALS['xf_nav_options'][ $name ] ?? $default; }
	function update_option( $name, $value, $autoload = null ): bool {
		$GLOBALS['xf_nav_options'][ $name ] = $value;
		++$GLOBALS['xf_nav_writes'];
		return true;
	}
	function delete_option( $name ): bool {
		unset( $GLOBALS['xf_nav_options'][ $name ] );
		return true;
	}
	function delete_transient( $name ): bool { return true; }
	function is_wp_error( $value ): bool { return false; }
	function wp_safe_redirect( $location, $status = 302 ): bool { throw new XF_Nav_Redirect( (string) $location ); }
	function wp_create_nonce( $action ): string { return 'valid-' . $action; }
	function wp_nonce_url( $url, $action, $name ): string { return $url . '&' . $name . '=valid-' . $action; }
	function xfacets_factory_create_indexable( $type ) {
		return new class() {
			public function get_items_count_total(): int { return 12; }
		};
	}
	function xfacets() {
		static $app;
		if ( ! $app ) {
			$app = new class() {
				public $product_transport;

				public function __construct() {
					$this->product_transport = new class() {
						public function flush_connection_cache(): void {}
						public function cached_connection_status() { return $GLOBALS['xf_nav_status']; }
					};
				}

				public function get_template( $name, $args ): void {
					$GLOBALS['xf_nav_template'] = array( $name, $args );
				}
			};
		}
		return $app;
	}

	$root = dirname( __DIR__ );
	require_once $root . '/includes/admin/class-xfacets-admin-navigation.php';
	require_once $root . '/includes/mcp/class-xfacets-mcp-settings.php';
	require_once $root . '/includes/mcp/class-xfacets-mcp-gate.php';
	require_once $root . '/includes/admin/class-xfacets-admin-settings.php';
	require_once $root . '/includes/admin/class-xfacets-admin-menus.php';
	require_once $root . '/includes/admin/class-xfacets-admin-elastic-server.php';
	require_once $root . '/includes/admin/class-xfacets-admin-filter-forms.php';
	require_once __DIR__ . '/lib/assertions.php';
	// Hooks registered when the admin classes load, before any test resets the stubs.
	$GLOBALS['xf_nav_loaded_actions'] = $GLOBALS['xf_nav_actions'];

	/** Run a handler that ends in a redirect; return the target, or '' when it returned. */
	function xf_nav_redirect_of( callable $handler ): string {
		try {
			$handler();
		} catch ( XF_Nav_Redirect $redirect ) {
			return $redirect->getMessage();
		}
		return '';
	}

	/** Call a private tab normalizer. */
	function xf_nav_tab( string $class, $tab ): string {
		$method = new ReflectionMethod( $class, 'normalize_tab' );
		return $method->invoke( null, $tab );
	}

	/** The stored settings every save test starts from: nothing at its default. */
	function xf_nav_stored(): array {
		return array(
			'general'   => array( 'product' => array( 'is_enabled' => true, 'filter_mode' => 'elastic-search' ) ),
			'es'        => array( 'sync_batch_size' => 125 ),
			'es-config' => array(),
			'auth'      => array( 'licence_key' => 'KEY-1', 'licence_secret' => 'SECRET-1' ),
		);
	}

	/** A connection-state fixture: missing (no assignment), down, connected. */
	function xf_nav_state( string $state ): void {
		$GLOBALS['xf_nav_assignment']  = 'missing' === $state ? null : new XF_Nav_Assignment();
		$GLOBALS['xf_nav_environment'] = 'missing' === $state ? array( 'state' => 'unassigned' ) : array( 'state' => 'assigned', 'slot' => 1 );
		$GLOBALS['xf_nav_status']      = array(
			'missing'   => null,
			'down'      => array( 'ok' => false, 'code' => '503', 'message' => 'Unavailable' ),
			'connected' => array( 'ok' => true ),
		)[ $state ];
	}

	$tests = array();

	$tests['menu_order_and_elastic_server_visibility_do_not_depend_on_the_connection'] = static function (): void {
		$expected = array(
			array( 'xfacets', 'Filters', 'manage_options', 'xfacets-filter-forms' ),
			array( 'xfacets', 'Elastic Server', 'manage_options', 'xfacets-elastic-server' ),
			array( 'xfacets', 'Sync', 'manage_options', 'xfacets-sync' ),
			array( 'xfacets', 'Settings', 'manage_options', 'xfacets-settings' ),
		);
		foreach ( array( 'missing', 'down', 'connected' ) as $state ) {
			xf_nav_reset();
			xf_nav_state( $state );
			XFacets_Admin_Menus::admin_menu();
			xfacets_same( $expected, $GLOBALS['xf_nav_submenus'], 'The sidebar is wrong while the connection is ' . $state . '.' );
		}
	};

	$tests['navigation_urls_follow_the_menu_order_and_name_the_moved_tabs'] = static function (): void {
		xf_nav_reset();
		$urls = XFacets_Admin_Navigation::get_urls();
		xfacets_same( array( 'filter_forms', 'elastic_server', 'sync', 'settings' ), array_slice( array_keys( $urls ), 0, 4 ), 'The shared URLs are not in navigation order.' );
		xfacets_same(
			array(
				'https://shop.test/wp-admin/admin.php?page=xfacets-elastic-server&tab=connection',
				'https://shop.test/wp-admin/admin.php?page=xfacets-settings&tab=license',
				'https://shop.test/wp-admin/admin.php?page=xfacets-filter-forms&tab=popular-facets',
			),
			array( $urls['connection'], $urls['license'], $urls['popular_facets'] ),
			'A moved tab has no canonical URL.'
		);
		xfacets_false( array_key_exists( 'elastic_server_visible', XFacets_Admin_Navigation::get_state() ), 'The navigation can still hide Elastic Server.' );
	};

	$tests['moved_settings_bookmarks_resolve_to_their_new_tabs'] = static function (): void {
		xf_nav_reset();
		$connection = 'https://shop.test/wp-admin/admin.php?page=xfacets-elastic-server&tab=connection';
		$popular    = 'https://shop.test/wp-admin/admin.php?page=xfacets-filter-forms&tab=popular-facets';
		$cases      = array(
			array( array( 'page' => 'xfacets-settings', 'tab' => 'server' ), $connection ),
			array( array( 'page' => 'xfacets-settings', 'tab' => '1' ), $connection ),
			array( array( 'page' => 'xfacets-settings', 'tab' => 'popular-facets' ), $popular ),
			array(
				array( 'page' => 'xfacets-settings', 'tab' => 'popular-facets', 'xfacets_pf_category' => '88', 'xfacets_pf_lang' => 'de', 'xfacets_pf_range' => '7', 'lang' => 'de', 'other' => 'x' ),
				$popular . '&xfacets_pf_category=88&xfacets_pf_lang=de&xfacets_pf_range=7',
			),
			// Malformed view keys are dropped, never coerced; the report validates the rest.
			array(
				array( 'page' => 'xfacets-settings', 'tab' => 'popular-facets', 'xfacets_pf_category' => '8a', 'xfacets_pf_lang' => '<x>', 'xfacets_pf_range' => array( '7' ) ),
				$popular,
			),
			// Tabs that stayed, other pages and handler links are not redirected.
			array( array( 'page' => 'xfacets-settings' ), '' ),
			array( array( 'page' => 'xfacets-settings', 'tab' => 'general' ), '' ),
			array( array( 'page' => 'xfacets-settings', 'tab' => 'license' ), '' ),
			array( array( 'page' => 'xfacets-settings', 'tab' => array( 'server' ) ), '' ),
			array( array( 'page' => 'xfacets-elastic-server', 'tab' => 'server' ), '' ),
			array( array( 'page' => 'xfacets-settings', 'tab' => 'server', 'action' => 'xfacets-disconnect' ), '' ),
		);
		foreach ( $cases as $index => $case ) {
			xfacets_same( $case[1], XFacets_Admin_Navigation::legacy_redirect_url( $case[0] ), 'Bookmark case ' . $index . ' resolved wrongly.' );
		}
	};

	$tests['the_bookmark_redirect_runs_only_for_an_authorized_read'] = static function (): void {
		xf_nav_reset();
		// `admin_init` runs after the `init` save handlers and before the page prints anything.
		xfacets_true( in_array( array( 'admin_init', array( XFacets_Admin_Navigation::class, 'redirect_legacy_urls' ) ), $GLOBALS['xf_nav_loaded_actions'], true ), 'The bookmark redirect is not registered on admin_init.' );
		xfacets_true( in_array( array( 'init', array( XFacets_Admin_Settings::class, 'save_settings' ) ), $GLOBALS['xf_nav_loaded_actions'], true ), 'The settings save no longer runs on init.' );
		$_GET = array( 'page' => 'xfacets-settings', 'tab' => 'server' );
		xfacets_same( 'https://shop.test/wp-admin/admin.php?page=xfacets-elastic-server&tab=connection', xf_nav_redirect_of( array( XFacets_Admin_Navigation::class, 'redirect_legacy_urls' ) ), 'An old connection bookmark was not redirected.' );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		xfacets_same( '', xf_nav_redirect_of( array( XFacets_Admin_Navigation::class, 'redirect_legacy_urls' ) ), 'A POST was redirected.' );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$GLOBALS['xf_nav_can']     = false;
		xfacets_same( '', xf_nav_redirect_of( array( XFacets_Admin_Navigation::class, 'redirect_legacy_urls' ) ), 'A user without the capability was redirected.' );
	};

	$tests['each_page_opens_only_its_own_tabs'] = static function (): void {
		xf_nav_reset();
		$settings = array( 'general' => 'general', 'license' => 'license', '2' => 'license', 'server' => 'general', '1' => 'general', 'popular-facets' => 'general' );
		foreach ( $settings as $tab => $expected ) {
			xfacets_same( $expected, xf_nav_tab( XFacets_Admin_Settings::class, (string) $tab ), 'Settings opened tab ' . $tab . ' wrongly.' );
		}
		$elastic = array( 'connection' => 'connection', 'search-bar' => 'search-bar', 'dpa' => 'dpa', 'fields' => 'search-bar', '' => 'search-bar', 'server' => 'search-bar' );
		foreach ( $elastic as $tab => $expected ) {
			xfacets_same( $expected, xf_nav_tab( XFacets_Admin_Elastic_Server::class, (string) $tab ), 'Elastic Server opened tab ' . $tab . ' wrongly.' );
		}
		$forms = array( 'popular-facets' => 'popular-facets', 'facets' => 'facets', '' => 'facets', 'server' => 'facets' );
		foreach ( $forms as $tab => $expected ) {
			xfacets_same( $expected, xf_nav_tab( XFacets_Admin_Filter_Forms::class, (string) $tab ), 'Filter forms opened tab ' . $tab . ' wrongly.' );
		}
		xfacets_same( 'facets', xf_nav_tab( XFacets_Admin_Filter_Forms::class, array( 'popular-facets' ) ), 'An array tab was accepted.' );
	};

	$tests['the_connection_tab_bootstrap_opens_in_every_connection_state'] = static function (): void {
		$expected = array( 'missing' => 'missing', 'down' => 'down', 'connected' => 'connected' );
		foreach ( $expected as $state => $status ) {
			xf_nav_reset();
			$GLOBALS['xf_nav_options']['xfacets_settings'] = xf_nav_stored();
			xf_nav_state( $state );
			$connection = XFacets_Admin_Settings::get_connection_state();
			xfacets_same(
				array( 125, $status, 'missing' === $state ? null : array( 'slot' => 1, 'label' => 'Main', 'role' => 'main' ), false, false, $GLOBALS['xf_nav_environment'] ),
				array( $connection['sync_batch_size'], $connection['status']['state'], $connection['index_slot']['assignment'], $connection['index_slot']['can_manage'], $connection['index_slot']['sync_running'], $connection['index_slot']['environment'] ),
				'The Connection tab state is wrong while the connection is ' . $state . '.'
			);
		}
		$GLOBALS['xf_nav_update']       = array( 'active' => true );
		$GLOBALS['xf_nav_sync_running'] = true;
		$connection = XFacets_Admin_Settings::get_connection_state();
		xfacets_same( array( true, true ), array( $connection['index_slot']['can_manage'], $connection['index_slot']['sync_running'] ), 'The license or sync guard did not reach the Connection tab.' );
		xfacets_same( 0, $GLOBALS['xf_nav_writes'], 'Rendering the Connection tab wrote an option.' );
	};

	$tests['the_connection_tab_bootstrap_carries_a_pending_environment_without_license_or_list'] = static function (): void {
		// XFT-197: a pending disconnect survives an inactive license and an unreachable control plane.
		xf_nav_reset();
		$GLOBALS['xf_nav_options']['xfacets_settings'] = xf_nav_stored();
		xf_nav_state( 'missing' );
		$pending = array(
			'state' => 'pending', 'slot' => 2, 'ambiguous' => true, 'may_keep' => false, 'may_retry' => true, 'may_reconfirm' => true,
			'warned' => false, 'copy_context' => false, 'authority_changed' => false, 'last_result' => 'uncertain', 'last_code' => 'http_request_failed', 'last_status' => 0,
		);
		$GLOBALS['xf_nav_environment'] = $pending;
		$connection = XFacets_Admin_Settings::get_connection_state();
		xfacets_same( array( $pending, null, false ), array( $connection['index_slot']['environment'], $connection['index_slot']['assignment'], $connection['index_slot']['can_manage'] ), 'The pending environment did not reach the Connection tab without a license or assignment.' );
		xfacets_same( 0, $GLOBALS['xf_nav_writes'], 'Rendering a pending environment wrote an option.' );
	};

	$tests['the_settings_page_no_longer_renders_connection_or_report_state'] = static function (): void {
		xf_nav_reset();
		$GLOBALS['xf_nav_options']['xfacets_settings'] = xf_nav_stored();
		xf_nav_state( 'down' );
		$_GET = array( 'page' => 'xfacets-settings', 'tab' => 'license' );
		XFacets_Admin_Settings::settings_page();
		list( $template, $args ) = $GLOBALS['xf_nav_template'];
		xfacets_same(
			array( 'admin/settings', 'license', array( 'active_tab', 'general', 'es', 'license' ), array( 'status' ), 'down' ),
			array( $template, $args['state']['active_tab'], array_keys( $args['state'] ), array_keys( $args['state']['es'] ), $args['state']['es']['status']['state'] ),
			'Settings still renders the batch size, the environment or the Popular Facets report.'
		);
		xfacets_false( isset( $args['config']['facet_usage'] ), 'Settings still configures the Popular Facets report.' );
		xfacets_same( 'https://shop.test/wp-admin/admin.php?page=xfacets-elastic-server&tab=connection', $args['config']['urls']['connection'], 'Settings cannot link to the connection.' );
	};

	/** A valid settings POST; `$fields` replaces or adds named fields. */
	function xf_nav_post( array $fields ): array {
		return array_merge( array( 'action' => 'xfacets-save-settings', '_xfacets_nonce' => 'valid-xfacets-save-settings' ), $fields );
	}

	$tests['the_settings_form_saves_general_and_license_and_keeps_the_batch_size'] = static function (): void {
		xf_nav_reset();
		$GLOBALS['xf_nav_options']['xfacets_settings'] = xf_nav_stored();
		// A stale field from a cached old page is ignored: Settings no longer owns the batch size.
		$_POST  = xf_nav_post( array( 'settings_section' => 'settings', 'tab' => 'license', 'product' => array( 'filter-mode' => 'wp-query' ), 'es' => array( 'sync_batch_size' => '9' ), 'auth' => array( 'licence_key' => 'KEY-2', 'licence_secret' => 'SECRET-2' ) ) );
		$target = xf_nav_redirect_of( array( XFacets_Admin_Settings::class, 'save_settings' ) );
		$stored = $GLOBALS['xf_nav_options']['xfacets_settings'];
		xfacets_same( 'https://shop.test/wp-admin/admin.php?page=xfacets-settings&tab=license', $target, 'Settings did not return to its tab.' );
		xfacets_same(
			array( 'wp-query', array( 'sync_batch_size' => 125 ), array( 'licence_key' => 'KEY-2', 'licence_secret' => 'SECRET-2' ) ),
			array( $stored['general']['product']['filter_mode'], $stored['es'], $stored['auth'] ),
			'The Settings form wrote the wrong settings.'
		);

		// An active license renders no credentials: absent auth keeps them. No section is Settings.
		$_POST  = xf_nav_post( array( 'tab' => 'general', 'product' => array( 'filter-mode' => 'elastic-search' ) ) );
		$target = xf_nav_redirect_of( array( XFacets_Admin_Settings::class, 'save_settings' ) );
		$stored = $GLOBALS['xf_nav_options']['xfacets_settings'];
		xfacets_same( 'https://shop.test/wp-admin/admin.php?page=xfacets-settings&tab=general', $target, 'Settings did not return to General.' );
		xfacets_same(
			array( 'elastic-search', array( 'sync_batch_size' => 125 ), 'KEY-2' ),
			array( $stored['general']['product']['filter_mode'], $stored['es'], $stored['auth']['licence_key'] ),
			'A Settings save without credentials changed the license or batch size.'
		);
	};

	$tests['the_connection_form_saves_only_the_batch_size_and_returns_to_connection'] = static function (): void {
		xf_nav_reset();
		$GLOBALS['xf_nav_options']['xfacets_settings'] = xf_nav_stored();
		// Fields the Connection form does not own are ignored even when posted.
		$_POST  = xf_nav_post( array( 'settings_section' => 'connection', 'tab' => 'license', 'es' => array( 'sync_batch_size' => '40' ), 'product' => array( 'filter-mode' => 'wp-query' ), 'auth' => array( 'licence_key' => '', 'licence_secret' => '' ) ) );
		$target = xf_nav_redirect_of( array( XFacets_Admin_Settings::class, 'save_settings' ) );
		$stored = $GLOBALS['xf_nav_options']['xfacets_settings'];
		xfacets_same( 'https://shop.test/wp-admin/admin.php?page=xfacets-elastic-server&tab=connection', $target, 'The Connection save did not return to Connection.' );
		$expected       = xf_nav_stored();
		$expected['es'] = array( 'sync_batch_size' => 40 );
		xfacets_same( $expected, $stored, 'The Connection save changed a setting it does not own.' );

		$_POST = xf_nav_post( array( 'settings_section' => 'connection', 'es' => array( 'sync_batch_size' => '0' ) ) );
		xf_nav_redirect_of( array( XFacets_Admin_Settings::class, 'save_settings' ) );
		xfacets_same( 1, $GLOBALS['xf_nav_options']['xfacets_settings']['es']['sync_batch_size'], 'A batch size below one was stored.' );
	};

	$tests['refused_or_incomplete_saves_write_nothing'] = static function (): void {
		$cases = array(
			'no capability'       => array( xf_nav_post( array( 'settings_section' => 'connection', 'es' => array( 'sync_batch_size' => '40' ) ) ), false ),
			'invalid nonce'       => array( xf_nav_post( array( '_xfacets_nonce' => 'forged', 'settings_section' => 'settings', 'product' => array( 'filter-mode' => 'wp-query' ) ) ), true ),
			'other nonce action'  => array( xf_nav_post( array( '_xfacets_nonce' => 'valid-xfacets', 'settings_section' => 'connection', 'es' => array( 'sync_batch_size' => '40' ) ) ), true ),
			'other action'        => array( xf_nav_post( array( 'action' => 'xfacets-other', 'settings_section' => 'connection', 'es' => array( 'sync_batch_size' => '40' ) ) ), true ),
			'unknown section'     => array( xf_nav_post( array( 'settings_section' => 'license', 'auth' => array( 'licence_key' => '', 'licence_secret' => '' ) ) ), true ),
			'array section'       => array( xf_nav_post( array( 'settings_section' => array( 'connection' ), 'es' => array( 'sync_batch_size' => '40' ) ) ), true ),
			'connection no field' => array( xf_nav_post( array( 'settings_section' => 'connection', 'product' => array( 'filter-mode' => 'wp-query' ) ) ), true ),
			'connection array'    => array( xf_nav_post( array( 'settings_section' => 'connection', 'es' => array( 'sync_batch_size' => array( '40' ) ) ) ), true ),
		);
		foreach ( $cases as $label => $case ) {
			xf_nav_reset();
			$GLOBALS['xf_nav_options']['xfacets_settings'] = xf_nav_stored();
			$GLOBALS['xf_nav_can'] = $case[1];
			$_POST  = $case[0];
			$target = xf_nav_redirect_of( array( XFacets_Admin_Settings::class, 'save_settings' ) );
			xfacets_same( array( '', 0, xf_nav_stored() ), array( $target, $GLOBALS['xf_nav_writes'], $GLOBALS['xf_nav_options']['xfacets_settings'] ), 'A ' . $label . ' save was not refused cleanly.' );
		}
	};

	$tests['the_legacy_disconnect_returns_to_the_connection_tab'] = static function (): void {
		xf_nav_reset();
		$GLOBALS['xf_nav_options']['xfacets_settings'] = xf_nav_stored();
		$GLOBALS['xf_nav_options'][ XFacets_Admin_Navigation::VERIFIED_CONNECTION_OPTION ] = array( 'fingerprint' => 'f', 'verified_at' => 'now' );
		$_GET   = array( 'action' => 'xfacets-disconnect', '_xfacets_nonce' => 'valid-xfacets-disconnect' );
		$target = xf_nav_redirect_of( array( XFacets_Admin_Settings::class, 'disconnect_form' ) );
		xfacets_same( 'https://shop.test/wp-admin/admin.php?page=xfacets-elastic-server&tab=connection', $target, 'Disconnect did not return to Connection.' );
		xfacets_false( isset( $GLOBALS['xf_nav_options'][ XFacets_Admin_Navigation::VERIFIED_CONNECTION_OPTION ] ), 'Disconnect kept the verified connection.' );
	};

	$tests['the_general_tab_saves_agent_access_in_its_own_option'] = static function (): void {
		xf_nav_reset();
		$GLOBALS['xf_nav_options']['xfacets_settings'] = xf_nav_stored();
		$_GET = array( 'page' => 'xfacets-settings' );
		XFacets_Admin_Settings::settings_page();
		$mcp = $GLOBALS['xf_nav_template'][1]['state']['general']['mcp'];
		xfacets_same( array( false, 'Agent access is off.' ), array( $mcp['enabled'], $mcp['status'] ), 'The General tab does not start with agent access off.' );

		$general = array( 'settings_section' => 'settings', 'tab' => 'general', 'product' => array( 'filter-mode' => 'wp-query' ) );
		foreach ( array( array( '1', true ), array( '0', false ), array( 'yes', false ) ) as $case ) {
			$_POST = xf_nav_post( $general + array( 'xfacets_mcp' => array( 'enabled' => $case[0] ) ) );
			xf_nav_redirect_of( array( XFacets_Admin_Settings::class, 'save_settings' ) );
			xfacets_same( array( 'enabled' => $case[1] ), $GLOBALS['xf_nav_options']['xfacets_mcp_settings'] ?? null, 'Posting ' . $case[0] . ' did not store agent access as ' . var_export( $case[1], true ) . '.' );
		}
		xfacets_false( isset( $GLOBALS['xf_nav_options']['xfacets_settings']['mcp'] ), 'Agent access was written into xfacets_settings.' );

		// A form without the field (an old cached page) leaves the stored switch alone.
		$GLOBALS['xf_nav_options']['xfacets_mcp_settings'] = array( 'enabled' => true );
		$_POST = xf_nav_post( $general );
		xf_nav_redirect_of( array( XFacets_Admin_Settings::class, 'save_settings' ) );
		xfacets_same( array( 'enabled' => true ), $GLOBALS['xf_nav_options']['xfacets_mcp_settings'], 'A form without the field changed agent access.' );
	};

	xfacets_run( $tests, 'admin navigation placement tests' );
}

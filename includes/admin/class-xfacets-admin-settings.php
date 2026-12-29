<?php
/**
 * Settings admin page.
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-xfacets-admin-index-slots-ajax.php';

/**
 * Renders and persists the `xfacets-settings` admin page (General and License), persists the
 * Connection tab of Elastic Server, serves the managed-environment AJAX actions, and handles the
 * legacy disconnect/deactivate-license actions. Settings are stored as
 * a single `xfacets_settings` option, always merged with `$default_xfacets_settings` so every
 * key is present.
 */
class XFacets_Admin_Settings {

	/**
	 * Default settings, merged into whatever is stored in the `xfacets_settings` option.
	 *
	 * `sync_batch_size` reads `XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE` because batch size
	 * belongs to the indexing engine, not to this screen. PHP resolves that constant when this
	 * property is first accessed, so the engine must already be loaded — `XFacets::includes()`
	 * includes the indexer controller before this file, and that ordering is load-bearing. Access
	 * this property with the engine missing and you get a fatal, not a fallback.
	 *
	 * @var array
	 */
	public static $default_xfacets_settings = array(
		'general'   => array(
			'product' => array(
				'is_enabled'       => true,
				'filter_mode'      => 'wp-query',
				'match_variations' => false,
			),
		),
		'es'        => array(
			'sync_batch_size' => XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE,
		),
		'es-config' => array(),
		'auth'      => array(
			'licence_key'    => '',
			'licence_secret' => '',
		),
	);

	/**
	 * Register the hooks that handle settings form submissions/actions (save, disconnect,
	 * deactivate license) on plain `init` (they redirect back to the settings page when done,
	 * rather than being AJAX handlers).
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'save_settings' ) );
		add_action( 'init', array( __CLASS__, 'disconnect_form' ) );
		add_action( 'init', array( __CLASS__, 'deactivate_licence_form' ) );

		add_action( 'wp_ajax_xfacets_check_es_status', array( __CLASS__, 'ajax_check_es_status' ) );
		XFacets_Admin_Index_Slots_Ajax::init();
	}

	/**
	 * Run the Elasticsearch connection check away from page render.
	 *
	 * The settings screen used to call `is_the_server_live()` while building its state,
	 * so an unreachable host blocked the response for the full cURL timeout before a
	 * single pixel was painted. The browser now asks for this once the page is usable.
	 *
	 * @return void
	 */
	public static function ajax_check_es_status() {
		if (
			! current_user_can( 'manage_options' )
			|| ! isset( $_POST['_xfacets_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets' )
		) {
			wp_send_json_error(
				array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ),
				403
			);
		}

		$settings = self::get_settings();
		$status   = xfacets()->product_transport->check_connection( ! empty( $_POST['force'] ) );

		$normalized = self::normalize_es_status( $settings['es'], $status );
		if ( 'connected' === $normalized['state'] ) {
			XFacets_Admin_Navigation::mark_elastic_server_verified( $settings['es'] );
		}

		wp_send_json_success(
			array(
				'status' => $normalized,
				'index'  => self::get_index_counts( 'connected' === $normalized['state'] ),
			)
		);
	}

	/**
	 * Document counts for the product index.
	 *
	 * Only queries Elasticsearch when the connection check just succeeded. Asking a
	 * server that has already failed to answer buys nothing and costs another full
	 * timeout — which is exactly what made the settings page slow.
	 *
	 * @param bool $server_available Whether the connection check reported success.
	 *
	 * @return array
	 */
	private static function get_index_counts( $server_available ) {
		$indexable   = xfacets_factory_create_indexable( 'Product' );
		$total_items = (int) $indexable->get_items_count_total();

		if ( ! $server_available ) {
			return array(
				'total_items'     => $total_items,
				'indexed_items'   => null,
				'remaining_items' => null,
			);
		}

		$indexed = $indexable->get_items_count_indexed();

		// get_count() returns false on any failure, which is not the same as zero
		// indexed documents. Keep it unknown rather than reporting an empty index.
		if ( false === $indexed ) {
			return array(
				'total_items'     => $total_items,
				'indexed_items'   => null,
				'remaining_items' => null,
			);
		}

		$indexed = (int) $indexed;

		return array(
			'total_items'     => $total_items,
			'indexed_items'   => $indexed,
			'remaining_items' => max( 0, $total_items - $indexed ),
		);
	}

	/**
	 * Get the plugin settings, merged with `$default_xfacets_settings`.
	 *
	 * @return array
	 */
	public static function get_settings() {
		return self::normalize_settings( get_option( 'xfacets_settings' ) );
	}

	/**
	 * Remove only obsolete direct-ES keys during the one-time database upgrade.
	 *
	 * @return true|WP_Error True after a verified write or when no cleanup is needed.
	 */
	public static function remove_legacy_elasticsearch_credentials() {
		$stored = get_option( 'xfacets_settings' );
		if ( ! is_array( $stored ) || ! is_array( $stored['es'] ?? null ) ) {
			return true;
		}
		$legacy_keys = array_intersect( array( 'url', 'user', 'pass' ), array_keys( $stored['es'] ) );
		if ( empty( $legacy_keys ) ) {
			return true;
		}

		foreach ( $legacy_keys as $key ) {
			unset( $stored['es'][ $key ] );
		}
		// Omitting autoload preserves the existing option policy and unrelated settings.
		update_option( 'xfacets_settings', $stored );
		if ( $stored !== get_option( 'xfacets_settings' ) ) {
			return new WP_Error( 'xfacets_credential_cleanup_failed', __( 'The obsolete Elasticsearch credentials could not be removed.', 'xfacets' ) );
		}
		$app       = function_exists( 'xfacets' ) ? xfacets() : null;
		$services  = is_object( $app ) ? get_object_vars( $app ) : array();
		$transport = $services['product_transport'] ?? null;
		if ( is_object( $transport ) && method_exists( $transport, 'flush_connection_cache' ) ) {
			$transport->flush_connection_cache();
		}

		return true;
	}

	/**
	 * Whether variation-level product attribute and stock matching is enabled.
	 *
	 * @return bool
	 */
	public static function match_variations_enabled(): bool {
		return ! empty( self::get_settings()['general']['product']['match_variations'] );
	}

	/** Keep only the managed-service settings that remain user-configurable. */
	private static function normalize_settings( $settings ) {
		$settings       = is_array( $settings ) ? $settings : array();
		$settings       = shortcode_atts( self::$default_xfacets_settings, $settings );
		$stored_es      = is_array( $settings['es'] ?? null ) ? $settings['es'] : array();
		$settings['es'] = array(
			'sync_batch_size' => max( 1, absint( $stored_es['sync_batch_size'] ?? XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE ) ),
		);

		return $settings;
	}

	/**
	 * Merge and persist new settings on top of the existing (and default) ones, and clear
	 * the cached subscription/update-check transient so it's refetched on the next check.
	 *
	 * @param array $settings Partial settings to merge in.
	 *
	 * @return void
	 */
	public static function update_xfacets_settings( $settings ) {
		if ( class_exists( 'XFacets_AI_Search_Lifecycle' ) ) {
			// The same DB fence covers local-off and the actual settings write. A concurrent
			// consent action cannot enable the old authority between those two effects.
			$store = XFacets_Index_Slot_Datastore::instance();
			if ( ! $store->acquire_lock() ) {
				wp_die( esc_html__( 'Another environment action is in progress. Settings were not changed.', 'xfacets' ) ); }
			try {
				$row = $store->read( 'xfacets_settings' );
				if ( ! $row['ok'] ) {
					wp_die( esc_html__( 'Settings could not be verified.', 'xfacets' ) ); }
				$existing = null === $row['value'] ? array() : @unserialize( $row['value'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Invalid storage is not overwritten.
				if ( ! is_array( $existing ) ) {
					wp_die( esc_html__( 'Settings could not be verified.', 'xfacets' ) ); }
				if ( isset( $settings['auth'] ) && ( $existing['auth'] ?? null ) !== $settings['auth'] ) {
					$ai = ( new XFacets_AI_Search_Lifecycle() )->stop_locally( true );
					if ( is_wp_error( $ai ) ) {
						wp_die( esc_html__( 'Semantic Search could not be stopped safely. The license was not changed.', 'xfacets' ) ); }
				}
				$settings = self::normalize_settings( array_merge( $existing, $settings ) );
				$result   = null === $row['value'] ? $store->create( 'xfacets_settings', serialize( $settings ) ) : $store->replace_fenced( 'xfacets_settings', $row['value'], serialize( $settings ) );
				if ( ! in_array( $result, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true ) ) {
					wp_die( esc_html__( 'The settings write could not be verified. Reload before retrying.', 'xfacets' ) ); }
			} finally {
				$store->release_lock(); }
		} else {
			$db_settings = get_option( 'xfacets_settings' );
			if ( is_array( $db_settings ) ) {
				$settings = array_merge( $db_settings, $settings ); }
			$settings = self::normalize_settings( $settings );
			update_option( 'xfacets_settings', $settings );
		}
		delete_transient( 'xfacets_subscription_cache' );
		delete_transient( '_xfacet_helper_subscription' );
		xfacets()->product_transport->flush_connection_cache();
	}

	/**
	 * Init the settings page.
	 */
	public static function settings_page() {
		$settings     = self::get_settings();
		$current_sync = XFacets_Indexer_Controller::instance()->get_sync_log();
		// Read-only: never probe the server while rendering. An unreachable host used to
		// hold the whole page for the full cURL timeout before anything was painted.
		// When nothing is cached the UI shows "checking" and asks over AJAX instead.
		$es_status = xfacets()->product_transport->cached_connection_status();
		$update    = XFacets_Control_Plane_Client::get_subscription_data();
		$indexable = xfacets_factory_create_indexable( 'Product' );
		// Local WP_Query — safe to run here.
		$total_items = (int) $indexable->get_items_count_total();
		// `get_items_count_indexed()` is a second blocking Elasticsearch request
		// (`_count`, 30s timeout, uncached). Rendering it here meant the page still
		// hung on an unreachable server even after the status check moved to AJAX.
		// Null means "not known yet"; the AJAX check fills it in, and only bothers
		// asking when the server actually answered.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wp-admin tab selector.
		$active_tab = self::normalize_tab( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general' );

		$state = array(
			'active_tab' => $active_tab,
			'general'    => array(
				'product' => array(
					'is_enabled'       => ! empty( $settings['general']['product']['is_enabled'] ),
					'filter_mode'      => $settings['general']['product']['filter_mode'],
					'match_variations' => ! empty( $settings['general']['product']['match_variations'] ),
					'total_items'      => $total_items,
					'indexed_items'    => null,
					'remaining_items'  => null,
					'sync_running'     => ! empty( $current_sync['running'] ) && 'product' === ( $current_sync['indexable'] ?? '' ),
				),
				// Site MCP server opt-in: enabled flag and single-sentence status summary.
				'mcp'     => array(
					'enabled' => XFacets_MCP_Settings::enabled(),
					'status'  => XFacets_MCP_Gate::message( XFacets_MCP_Gate::evaluate() ),
				),
			),
			// The connection itself is edited on Elastic Server; General only reads its status.
			'es'         => array(
				'status' => self::normalize_es_status( $settings['es'], $es_status ),
			),
			'license'    => self::normalize_license_status( $settings['auth'], $update ),
		);

		xfacets()->get_template(
			'admin/settings',
			array(
				'state'  => $state,
				'config' => self::build_admin_config(),
			)
		);
	}

	/**
	 * Bootstrap state of the Connection tab of Elastic Server: the batch size it saves, the
	 * cached gateway status, the browser-safe environment assignment and environment projection.
	 *
	 * Read-only like the rest of page rendering: the status is whatever is cached, and the
	 * browser asks for a check when nothing is.
	 *
	 * @return array
	 */
	public static function get_connection_state() {
		$settings     = self::get_settings();
		$current_sync = XFacets_Indexer_Controller::instance()->get_sync_log();
		$update       = XFacets_Control_Plane_Client::get_subscription_data();
		$assignment   = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();

		return array(
			'sync_batch_size' => (int) $settings['es']['sync_batch_size'],
			'status'          => self::normalize_es_status( $settings['es'], xfacets()->product_transport->cached_connection_status() ),
			'index_slot'      => array(
				'assignment'   => $assignment ? $assignment->to_browser_array() : null,
				'can_manage'   => is_array( $update ) && ! empty( $update['active'] ),
				'sync_running' => ! empty( $current_sync['running'] ),
				// The coordinator's browser-safe projection, so a pending, disconnected or claiming
				// environment is shown even when the license is inactive or the list cannot load.
				'environment'  => ( new XFacets_Index_Slot_Coordinator() )->projection(),
			),
		);
	}

	/**
	 * Convert the connection result into a small, JSON-safe status object for the Vue UI.
	 *
	 * @param array      $settings_es Stored managed-service settings (kept for API compatibility).
	 * @param array|null $es_status   Cached managed gateway status, or null when the gateway has
	 *                                not been checked yet.
	 *
	 * @return array
	 */
	public static function normalize_es_status( $settings_es, $es_status ) {
		$has_assignment = class_exists( '\\XFacets\\Indexables\\XFacets_Index_Slot_Assignment' )
			&& \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();

		if ( ! $has_assignment ) {
			return array(
				'state'   => 'missing',
				'code'    => '',
				'message' => '',
			);
		}

		// Nothing cached: the browser will ask for a check once the page is interactive.
		// Distinct from 'down' on purpose — "we do not know yet" is not "it is broken".
		if ( ! is_array( $es_status ) ) {
			return array(
				'state'   => 'checking',
				'code'    => '',
				'message' => '',
			);
		}

		if ( empty( $es_status['ok'] ) ) {
			$code = (string) ( $es_status['code'] ?? '' );

			return array(
				'state'   => 401 === (int) $code ? 'unauthorized' : 'down',
				'code'    => $code,
				'message' => (string) ( $es_status['message'] ?? '' ),
			);
		}

		return array(
			'state'   => 'connected',
			'code'    => '',
			'message' => '',
		);
	}

	/**
	 * Normalize the subscription response without exposing an active license secret to the DOM.
	 *
	 * @param array       $auth   Stored license credentials.
	 * @param array|false $update Subscription/update response.
	 *
	 * @return array
	 */
	private static function normalize_license_status( $auth, $update ) {
		$has_credentials = ! empty( $auth['licence_key'] ) && ! empty( $auth['licence_secret'] );
		$status          = 'inactive';

		if ( is_array( $update ) && ! empty( $update['active'] ) ) {
			$status = 'active';
		} elseif ( is_array( $update ) && ! empty( $update['subscription_id'] ) ) {
			$status = 'expired';
		} elseif ( $has_credentials ) {
			$status = 'error';
		}

		$result = array(
			'status'     => $status,
			'masked_key' => self::mask_license_key( $auth['licence_key'] ?? '' ),
		);

		if ( 'active' !== $status ) {
			$result['licence_key']    = $auth['licence_key'] ?? '';
			$result['licence_secret'] = $auth['licence_secret'] ?? '';
		}

		return $result;
	}

	/**
	 * Mask a license key for the active-license summary.
	 *
	 * @param string $key Raw license key.
	 *
	 * @return string
	 */
	private static function mask_license_key( $key ) {
		if ( '' === $key ) {
			return '';
		}

		if ( strlen( $key ) <= 8 ) {
			return substr( $key, 0, 2 ) . '••••' . substr( $key, -2 );
		}

		return substr( $key, 0, 6 ) . '-••••-••••-' . substr( $key, -4 );
	}

	/**
	 * Build URLs, version information and translated strings used by the Vue settings app.
	 *
	 * @return array
	 */
	private static function build_admin_config() {
		return array(
			'ajax_url'   => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'xfacets' ),
			'urls'       => array_merge(
				XFacets_Admin_Navigation::get_urls(),
				array(
					'start_sync' => admin_url( 'admin.php?page=xfacets-sync' ),
					'deactivate' => wp_nonce_url( admin_url( 'admin.php?page=xfacets-settings&tab=license&action=xfacets-deactivate-licence' ), 'xfacets-deactivate-licence', '_xfacets_nonce' ),
				)
			),
			'navigation' => XFacets_Admin_Navigation::get_state(),
			'version'    => XFacets_VERSION,
			// General reads the connection status and offers a recheck with the same strings.
			'i18n'       => array_merge( self::get_connection_i18n(), self::get_admin_i18n() ),
		);
	}

	/**
	 * Server-side translations for the settings app: navigation, General and License.
	 *
	 * @return array
	 */
	private static function get_admin_i18n() {
		return array_merge(
			XFacets_Admin_Navigation::get_free_plan_i18n(),
			require dirname( __DIR__ ) . '/i18n/admin-settings.php'
		);
	}

	/**
	 * Translations of the managed connection and environment assignment: the Connection tab of
	 * Elastic Server, and the connection status General shows.
	 *
	 * @return array
	 */
	public static function get_connection_i18n() {
		return require dirname( __DIR__ ) . '/i18n/admin-connection.php';
	}

	/**
	 * Convert current and legacy numeric settings tabs into stable slugs.
	 *
	 * The tabs that moved to other screens (`server`/`1`, `popular-facets`) are redirected before
	 * this page renders — see `XFacets_Admin_Navigation::legacy_redirect_url()` — so they fall
	 * back to General here.
	 *
	 * @param mixed $tab Requested tab.
	 *
	 * @return string
	 */
	private static function normalize_tab( $tab ) {
		$legacy_tabs = array(
			'0' => 'general',
			'2' => 'license',
			'3' => 'license',
		);
		$tab         = sanitize_key( (string) $tab );

		if ( isset( $legacy_tabs[ $tab ] ) ) {
			return $legacy_tabs[ $tab ];
		}

		return in_array( $tab, array( 'general', 'license' ), true ) ? $tab : 'general';
	}

	/**
	 * Handle a settings form submission (`action=xfacets-save-settings`) and redirect back to the
	 * screen that sent it.
	 *
	 * Two forms share this action and nonce, and each writes only the settings it shows:
	 * `settings_section=connection` (the Connection tab of Elastic Server) writes the sync batch
	 * size; the Settings page (`settings_section=settings`, the default) writes the General filter
	 * mode and, while the license is not active, its credentials. A section never resets the
	 * other's values, and an unknown section saves nothing.
	 *
	 * @return void
	 */
	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['action'] ) || $_POST['action'] != 'xfacets-save-settings' || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-save-settings' ) ) {
			return;
		}

		$section = isset( $_POST['settings_section'] ) ? sanitize_key( wp_unslash( $_POST['settings_section'] ) ) : 'settings';
		if ( ! is_string( $section ) ) {
			return;
		}
		if ( 'connection' === $section ) {
			self::save_connection_settings();
			return;
		}
		if ( 'settings' !== $section ) {
			return;
		}

		$filter_mode = isset( $_POST['product']['filter-mode'] ) ? sanitize_key( wp_unslash( $_POST['product']['filter-mode'] ) ) : 'wp-query';
		if ( ! in_array( $filter_mode, array( 'wp-query', 'elastic-search' ), true ) ) {
			$filter_mode = 'wp-query';
		}

		// Preserve stored variation matching when a legacy form submission omits the field.
		$existing_match_variations = self::match_variations_enabled();
		$match_variations          = isset( $_POST['product'] ) && is_array( $_POST['product'] ) && array_key_exists( 'match-variations', $_POST['product'] )
			? ( is_scalar( $_POST['product']['match-variations'] ) && '1' === sanitize_key( wp_unslash( (string) $_POST['product']['match-variations'] ) ) )
			: $existing_match_variations;

		$new_settings = array(
			'general'   => array(
				'product' => array(
					'is_enabled'       => true,
					'filter_mode'      => $filter_mode,
					'match_variations' => $match_variations,
				),
			),
			'es-config' => array(),
		);

		// Active licenses do not render raw credentials. Preserve them when auth is absent.
		if ( isset( $_POST['auth'] ) && is_array( $_POST['auth'] ) ) {
			$new_settings['auth'] = array(
				'licence_key'    => isset( $_POST['auth']['licence_key'] ) ? sanitize_text_field( wp_unslash( $_POST['auth']['licence_key'] ) ) : '',
				'licence_secret' => isset( $_POST['auth']['licence_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['auth']['licence_secret'] ) ) : '',
			);
		}

		// Agent access has its own option and does not touch the managed entitlement. General
		// always posts the field; a submission without it leaves the switch as stored.
		if ( isset( $_POST['xfacets_mcp'] ) && is_array( $_POST['xfacets_mcp'] ) ) {
			XFacets_MCP_Settings::save( '1' === sanitize_key( wp_unslash( (string) ( $_POST['xfacets_mcp']['enabled'] ?? '' ) ) ) );
		}

		self::update_xfacets_settings( $new_settings );
		self::flush_gateway_entitlement();

		$tab = self::normalize_tab( isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'general' );

		wp_safe_redirect( admin_url( 'admin.php?page=xfacets-settings&tab=' . $tab ) );
		exit;
	}

	/**
	 * Save the Connection tab: only the sync batch size. General and license settings are kept as
	 * stored. A submission without the field saves nothing.
	 *
	 * @return void
	 */
	private static function save_connection_settings() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Private helper called exclusively from save_settings() after nonce verification.
		if ( ! isset( $_POST['es']['sync_batch_size'] ) || ! is_scalar( $_POST['es']['sync_batch_size'] ) ) {
			return;
		}

		self::update_xfacets_settings(
			array(
				'es' => array(
					'sync_batch_size' => max( 1, absint( wp_unslash( $_POST['es']['sync_batch_size'] ) ) ),
				),
			)
		);
		// phpcs:enable
		self::flush_gateway_entitlement();

		wp_safe_redirect( XFacets_Admin_Navigation::get_urls()['connection'] );
		exit;
	}

	/**
	 * Handle the legacy "disconnect" URL. The current UI does not expose this action because a
	 * true disconnect must release the control-plane slot; this compatibility handler only fails
	 * analytics closed and restores local defaults.
	 *
	 * @return void
	 */
	public static function disconnect_form() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['action'] ) || $_GET['action'] != 'xfacets-disconnect' || ! isset( $_GET['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_xfacets_nonce'] ) ), 'xfacets-disconnect' ) ) {
			return;
		}
		self::prepare_ai_search_disconnect();
		self::prepare_search_analytics_disconnect();

		self::update_xfacets_settings(
			array(
				'general'   => array(
					'product' => array(
						'is_enabled'       => true,
						'filter_mode'      => 'wp-query',
						'match_variations' => self::match_variations_enabled(),
					),
				),
				'es'        => array(
					'sync_batch_size' => XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE,
				),
				'es-config' => array(),
			)
		);
		self::flush_gateway_entitlement();
		XFacets_Admin_Navigation::forget_elastic_server_verification();

		wp_safe_redirect( XFacets_Admin_Navigation::get_urls()['connection'] );
		exit;
	}
	/**
	 * Handle the "deactivate license" link (`action=xfacets-deactivate-licence`): revoke the local
	 * managed entitlement and reset the license key/secret. Redirect back to the settings page.
	 *
	 * @return void
	 */
	public static function deactivate_licence_form() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['action'] ) || $_GET['action'] != 'xfacets-deactivate-licence' || ! isset( $_GET['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_xfacets_nonce'] ) ), 'xfacets-deactivate-licence' ) ) {
			return;
		}
		self::prepare_ai_search_disconnect();
		self::prepare_search_analytics_disconnect();

		self::update_xfacets_settings(
			array(
				'general' => array(
					'product' => array(
						'is_enabled'       => true,
						'filter_mode'      => 'wp-query',
						'match_variations' => self::match_variations_enabled(),
					),
				),
				'es'      => array(
					'sync_batch_size' => XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE,
				),

				'auth'    => array(
					'licence_key'    => '',
					'licence_secret' => '',
				),
			)
		);
		self::flush_gateway_entitlement();

		wp_safe_redirect( admin_url( 'admin.php?page=xfacets-settings&tab=license' ) );
		exit;
	}

	/** Remove a short-lived gateway bearer whenever connection or license settings change. */
	private static function flush_gateway_entitlement() {
		$app      = function_exists( 'xfacets' ) ? xfacets() : null;
		$services = is_object( $app ) ? get_object_vars( $app ) : array();
		$client   = $services['gateway_client'] ?? null;
		if ( $client instanceof XFacets_Gateway_Client ) {
			$client->flush_entitlement();
		}
	}

	/** Preserve AI withdrawal before legacy disconnect or local license revocation. */
	private static function prepare_ai_search_disconnect(): void {
		if ( ! class_exists( 'XFacets_AI_Search_Lifecycle' ) ) {
			return; }
		$result = ( new XFacets_AI_Search_Lifecycle() )->stop_locally();
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html__( 'Semantic Search could not be stopped safely. The connection was not changed.', 'xfacets' ) ); }
	}

	/** Refuse managed-service revocation unless Search Analytics is durably fail-closed first. */
	private static function prepare_search_analytics_disconnect() {
		$result = class_exists( 'XFacets_Search_Analytics_Lifecycle' )
			? ( new XFacets_Search_Analytics_Lifecycle() )->disconnect()
			: new WP_Error( 'xfacets_search_analytics_lifecycle_unavailable' );
		if ( is_wp_error( $result ) ) {
			wp_die(
				esc_html__( 'Search Analytics could not be stopped safely. Managed-service access and the license remain unchanged. Reload Settings and try again.', 'xfacets' ),
				esc_html__( 'Disconnect stopped', 'xfacets' ),
				array( 'response' => 500 )
			);
		}
	}
}
XFacets_Admin_Settings::init();

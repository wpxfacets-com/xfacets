<?php

use XFacets\Models\XFacets_Filter_Form;

defined( 'ABSPATH' ) || exit;


/**
 * Main XFacets Class.
 *
 * @class XFacets
 */
final class XFacets {
	/**
	 * XFacets version. Read from the plugin header comment (the single source WordPress
	 * itself uses for the Plugins list/updates), so it can't drift out of sync with it; this
	 * default is only a fallback for the unlikely case the header can't be read.
	 *
	 * @var string
	 */
	public $version = '0.1.0';


	/**
	 * The single instance of the class.
	 *
	 * @var XFacets
	 * @since 1.0
	 */
	protected static $_instance = null;

	/** @var XFacets_Gateway_Client Semantic managed-service client. */
	public $gateway_client;
	/** @var XFacets_Gateway_Product_Adapter Product semantic bridge selected only by the atomic boundary. */
	public $gateway_product_adapter;
	/** @var XFacets_Product_Transport_Selector Atomic product transport boundary. */
	public $product_transport;
	/** @var XFacets_Filter_Form */
	public $filter_form;
	/**
	 * Sync-on-save driver. Wired in `includes()`; call `update_post__sync()` on it to queue a
	 * post for reindexing from outside the WP hooks it registers itself.
	 *
	 * @var XFacets_Indexer_Hooks
	 */
	public $indexer_hooks;

	/**
	 * Main XFacets Instance.
	 *
	 * Ensures only one instance of XFacets is loaded or can be loaded.
	 *
	 * @since 1.0
	 * @static
	 * @see XFacets()
	 * @return XFacets - Main instance.
	 */
	public static function instance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Cloning is forbidden.
	 *
	 * @since 2.1
	 */
	public function __clone() {
		_doing_it_wrong( __FUNCTION__, esc_html__( 'Cloning is forbidden.', 'xfacets' ), '1.0' );
	}

	/**
	 * Unserializing instances of this class is forbidden.
	 *
	 * @since 2.1
	 */
	public function __wakeup() {
		_doing_it_wrong( __FUNCTION__, esc_html__( 'Unserializing instances of this class is forbidden.', 'xfacets' ), '21.0' );
	}

	/**
	 * XFacets Constructor.
	 */
	public function __construct() {
		$this->version = get_file_data( XFacets_PLUGIN_FILE, array( 'Version' => 'Version' ) )['Version'] ?: $this->version;
		$this->define_constants();
		register_deactivation_hook( XFacets_PLUGIN_FILE, array( __CLASS__, 'deactivate_ai_search' ) );
		// Declare WP Consent API support (both Popular Facets and optional Search Analytics honor `statistics` consent).
		add_filter( 'wp_consent_api_registered_' . XFacets_PLUGIN_BASENAME, '__return_true' );

		add_action(
			'plugins_loaded',
			function () {
				if ( ! $this->check_dependecies() ) {
					return;
				}
				$this->includes();
				$this->init();
				$this->register_hooks();
				// we call init here so we have all includes
				XFacets_Install::init();
			},
			9
		);
	}

	/**
	 * Define XFacets Constants.
	 */
	private function define_constants() {
		$this->define( 'XFacets_ABSPATH', dirname( XFacets_PLUGIN_FILE ) . '/' );
		$this->define( 'XFacets_PLUGIN_BASENAME', plugin_basename( XFacets_PLUGIN_FILE ) );
		$this->define( 'XFacets_VERSION', $this->version );
		$this->define( 'XFACETS_CLIENT_SIDE_CACHE_VERSION', $this->version );
	}

	/**
	 * Define constant if not already set.
	 *
	 * @param string      $name  Constant name.
	 * @param string|bool $value Constant value.
	 */
	private function define( $name, $value ) {
		if ( ! defined( $name ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Helper called exclusively with XFacets_* / XFACETS_* constant names.
			define( $name, $value );
		}
	}

	/**
	 * What type of request is this?
	 *
	 * @param  string $type admin, ajax, cron or frontend.
	 * @return bool
	 */
	public function is_request( $type ) {
		switch ( $type ) {
			case 'admin':
				return is_admin();
			case 'ajax':
				return defined( 'DOING_AJAX' );
			case 'cron':
				return defined( 'DOING_CRON' );
			case 'cli':
				return defined( 'WP_CLI' ) && WP_CLI;
			case 'frontend':
				return ( ! is_admin() || defined( 'DOING_AJAX' ) ) && ! defined( 'DOING_CRON' );
		}
		return false;
	}

	/**
	 * Get the plugin path.
	 *
	 * @return string $plugin_path Plugin path.
	 */
	public function plugin_path() {
		return untrailingslashit( plugin_dir_path( XFacets_PLUGIN_FILE ) );
	}

	/**
	 * Get the plugin url.
	 *
	 * @return string
	 */
	public function plugin_url() {
		return untrailingslashit( plugins_url( '/', XFacets_PLUGIN_FILE ) );
	}

	/**
	 * Reserved for post-`includes()` setup. Currently a no-op.
	 *
	 * @return void
	 */
	private function init() {
		XFacets_Polylang::init();
		XFacets_Admin_Bar::init();
		XFacets_MCP_Server::init();
		XFacets_AI_Search_Lifecycle::init();
		XFacets_AI_Search_Admin::init();
	}

	/** Keep the local consent stop available even when normal dependencies cannot bootstrap. */
	public static function deactivate_ai_search(): void {
		include_once XFacets_ABSPATH . 'includes/datastores/class-xfacets-index-slot-datastore.php';
		include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-ai-search-settings.php';
		include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-ai-search-lifecycle.php';
		XFacets_AI_Search_Lifecycle::deactivate();
	}

	/**
	 * Include required core files used in admin and on the frontend.
	 */
	public function includes() {

		include_once XFacets_ABSPATH . 'includes/xfacets-data.php';

		if ( ! class_exists( 'WC_Data' ) ) {
			include_once WP_PLUGIN_DIR . '/woocommerce/includes/abstracts/abstract-wc-data.php';
		}

		/** Factories */
		include_once XFacets_ABSPATH . 'includes/factories/xfacets-factory-functions.php';

		/** Functions */
		include_once XFacets_ABSPATH . 'includes/xfacets-functions.php';
		include_once XFacets_ABSPATH . 'includes/xfacets-template-functions.php';
		include_once XFacets_ABSPATH . 'includes/mappings/xfacets-map-functions.php';

		/** Global search configuration. */
		include_once XFacets_ABSPATH . 'includes/search/xfacets-search-bar-language.php';
		include_once XFacets_ABSPATH . 'includes/search/xfacets-analyzer-language.php';
		include_once XFacets_ABSPATH . 'includes/search/xfacets-catalog-language.php';
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-search-field-registry.php';
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-search-config-repository.php';
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-search-taxonomy-cache.php';
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-search-taxonomy-destination.php';
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-search-taxonomy-provider.php';
		XFacets_Search_Taxonomy_Cache::register_hooks();
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-facet-context.php';
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-query-budget-log.php';
		include_once XFacets_ABSPATH . 'includes/models/class-xfacets-synonym-rule.php';
		include_once XFacets_ABSPATH . 'includes/datastores/class-xfacets-synonym-datastore.php';
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-synonym-deployer.php';
		include_once XFacets_ABSPATH . 'includes/search/class-xfacets-synonym-csv.php';
		include_once XFacets_ABSPATH . 'includes/datastores/class-xfacets-index-slot-datastore.php';
		include_once XFacets_ABSPATH . 'includes/indexables/class-xfacets-index-slot-assignment.php';
		include_once XFacets_ABSPATH . 'includes/indexables/class-xfacets-index-slot-intent.php';

		/**
		 * Per-client search analytics contract.
		 *
		 * The minimized event contract remains transport-isolated. The runtime integration
		 * accepts only a deliberate first-page commit and a validated managed result, then defers
		 * one best-effort write until after the functional response.
		 */
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-candidate.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-delta.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-normalizer.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-scrubber.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-state.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-dpa-cache.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-policy.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-budget.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-dispatcher.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-recorder.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-runtime.php';

		/**
		 * Search diagnostics.
		 *
		 * Included before the controllers and the cache servers because all three call into the
		 * service. It is inert unless Query Monitor is active and the current user passes its
		 * `view_query_monitor` check, so loading it costs an anonymous visitor two class
		 * definitions and nothing else.
		 */
		include_once XFacets_ABSPATH . 'includes/debug/class-xfacets-search-diagnostic-event.php';
		include_once XFacets_ABSPATH . 'includes/debug/class-xfacets-search-diagnostics.php';
		include_once XFacets_ABSPATH . 'includes/debug/class-xfacets-query-debugger.php';
		include_once XFacets_ABSPATH . 'includes/debug/class-xfacets-query-debugger-body.php';
		include_once XFacets_ABSPATH . 'includes/debug/class-xfacets-product-diagnostics.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-query-debugger-controller.php';

		/**
		 * Controllers.
		 *
		 * The indexer controller must be included before `class-xfacets-admin-settings.php` below:
		 * that file's `$default_xfacets_settings` initializer references
		 * `XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE`, and these classes are in the global
		 * namespace so the autoloader (namespaced classes only) will not rescue a wrong order.
		 */
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-control-plane-client.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-index-slot-api-client.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-index-slot-coordinator.php';
		include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-ai-search-settings.php';
		include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-ai-search-lifecycle.php';
		include_once XFacets_ABSPATH . 'includes/admin/class-xfacets-ai-search-admin.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-sync-state.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-indexer-hooks.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-sync-ajax-controller.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-indexer-controller.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-search-page-controller.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-rest-traffic-guard.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-rest-search-controller.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-rest-autosuggest-controller.php';
			include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-debug-controller.php';
			include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-query-dsl-budget.php';
			include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-gateway-client.php';
			include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-gateway-sync-metadata.php';
			include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-gateway-search-analytics-adapter.php';
		include_once XFacets_ABSPATH . 'includes/search-analytics/class-xfacets-search-analytics-lifecycle.php';
		include_once XFacets_ABSPATH . 'includes/facet-usage/class-xfacets-facet-usage-revision.php';
		include_once XFacets_ABSPATH . 'includes/facet-usage/class-xfacets-facet-usage-state.php';
		include_once XFacets_ABSPATH . 'includes/facet-usage/class-xfacets-facet-usage-store.php';
		include_once XFacets_ABSPATH . 'includes/facet-usage/class-xfacets-facet-usage-lifecycle.php';
		include_once XFacets_ABSPATH . 'includes/facet-order/class-xfacets-facet-scope.php';
		include_once XFacets_ABSPATH . 'includes/facet-order/class-xfacets-facet-order-suggester.php';
		include_once XFacets_ABSPATH . 'includes/facet-order/class-xfacets-facet-order-store.php';
		include_once XFacets_ABSPATH . 'includes/facet-order/class-xfacets-facet-order-resolver.php';
		include_once XFacets_ABSPATH . 'includes/facet-order/class-xfacets-facet-order-manager.php';
		include_once XFacets_ABSPATH . 'includes/facet-order/class-xfacets-facet-order-visibility.php';
		include_once XFacets_ABSPATH . 'includes/swatches/class-xfacets-swatch-library.php';
		include_once XFacets_ABSPATH . 'includes/swatches/class-xfacets-swatch-repository.php';
		include_once XFacets_ABSPATH . 'includes/swatches/class-xfacets-swatch-resolver.php';
		include_once XFacets_ABSPATH . 'includes/facet-usage/class-xfacets-facet-usage-report.php';
		include_once XFacets_ABSPATH . 'includes/facet-usage/class-xfacets-facet-usage-context.php';
		include_once XFacets_ABSPATH . 'includes/controllers/class-xfacets-rest-facet-usage-controller.php';
		include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-gateway-product-adapter.php';
		include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-product-transport-selector.php';
		include_once XFacets_ABSPATH . 'includes/facet-usage/class-xfacets-facet-usage-report-reader.php';

		/**
		 * Site MCP server (XFT-229): transport-neutral readers and the ability/server binding.
		 * Loaded on every request because MCP calls are REST requests, not admin ones; nothing
		 * is registered unless `XFacets_MCP_Gate` is open.
		 */
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-site-input.php';
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-site-overview-reader.php';
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-gateway-status-projection.php';
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-filter-config-reader.php';
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-category-order-reader.php';
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-synonym-state-reader.php';
		include_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-settings.php';
		include_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-gate.php';
		include_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-access.php';
		include_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-envelope.php';
		include_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-rate-limiter.php';
		include_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-local-tools.php';
		include_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-server.php';
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-facet-count-reader.php';
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-facet-candidate-reader.php';
		include_once XFacets_ABSPATH . 'includes/site-readers/class-xfacets-indexed-product-reader.php';
		include_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-search-tools.php';

		include_once XFacets_ABSPATH . 'includes/cacheserver/class-xfacets-wp-query.php';

		$this->compose_product_transport();

		/**
		 * Sync drivers.
		 *
		 * These used to be constructed inside `XFacets_Indexer_Controller::__construct()`, which
		 * meant the indexing engine built its own drivers: touching the engine from anywhere —
		 * a WP-CLI command, a unit test — registered the whole admin AJAX surface and the entire
		 * save-hook chain as a side effect. The dependency now points the right way: drivers are
		 * wired here and call into the engine, never the reverse.
		 *
		 * `XFacets_Indexer_Hooks` is registered unconditionally and deliberately. It used to be
		 * reached only via `XFacets_Admin`, so on a non-admin request (REST, front-end, CLI)
		 * nothing hooked `wp_insert_post`/`updated_post_meta`/`set_object_terms` and those edits
		 * were never queued for reindexing. WooCommerce product saves survived only because
		 * `XFacets_Woocommerce` calls the queue explicitly.
		 *
		 * The AJAX driver stays behind the admin check: its `wp_ajax_*` actions can only fire on
		 * `admin-ajax.php`, where `is_admin()` is true anyway.
		 */
		$this->indexer_hooks = new XFacets_Indexer_Hooks( xfacets_factory_create_indexable( 'product' ) );
		if ( $this->is_request( 'admin' ) ) {
			new XFacets_Sync_Ajax_Controller();
		}

		// The CLI driver. Registered here rather than in `xfacets.php` because the command class
		// extends nothing but calls into the engine, and none of those classes exist yet at the
		// top of the plugin file — `includes()` runs on `plugins_loaded`.
		if ( $this->is_request( 'cli' ) && class_exists( 'WP_CLI' ) ) {
			include_once XFacets_ABSPATH . 'includes/cli/class-xfacets-cli-index-command.php';
			include_once XFacets_ABSPATH . 'includes/cli/class-xfacets-cli-server-command.php';
			WP_CLI::add_command( 'xfacets index', 'XFacets_CLI_Index_Command' );
			WP_CLI::add_command( 'xfacets server', 'XFacets_CLI_Server_Command' );
		}

		/** Features */
		include_once XFacets_ABSPATH . 'includes/extensions/class-xfacets-polylang.php';
		include_once XFacets_ABSPATH . 'includes/extensions/class-xfacets-woocommerce.php';
		if ( class_exists( 'WC_Bundles' ) ) {
			include_once XFacets_ABSPATH . 'includes/extensions/class-xfacets-woocommerce-bundles.php';
		}

		/** Shortcodes */
		include_once XFacets_ABSPATH . 'includes/xfacets-shortcode-functions.php';
		include_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-settings.php';

		// The toolbar menu is rendered on the front-end too, so it cannot wait for `XFacets_Admin`.
		include_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-navigation.php';
		include_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-bar.php';

		if ( $this->is_request( 'admin' ) ) {
			/** Controllers */
			include_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin.php';
			include_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-filter-forms.php';
		}

		require_once XFacets_ABSPATH . '/assets/wp-blocks/wp-blocks.php';
	}

	/** Compose the managed product transport from the current site preference. */
	private function compose_product_transport(): void {
		include_once XFacets_ABSPATH . 'includes/gateway/class-xfacets-ai-search-settings.php';
		$consent_token                 = XFacets_AI_Search_Settings::token();
		$submitted_search_enabled      = null !== $consent_token;
		$semantic_gate                 = static function () use ( $consent_token ): bool {
			$current = XFacets_AI_Search_Settings::token();
			return null !== $consent_token && null !== $current && hash_equals( $consent_token, $current );
		};
		$this->gateway_client          = new XFacets_Gateway_Client(
			submitted_search: $submitted_search_enabled ? new XFacets_Submitted_Search_Adapter() : null,
			semantic_gate: $semantic_gate
		);
		$this->gateway_product_adapter = new XFacets_Gateway_Product_Adapter(
			$this->gateway_client,
			submitted_listings: $submitted_search_enabled
		);
		$this->product_transport       = new XFacets_Product_Transport_Selector(
			$this->gateway_client,
			$this->gateway_product_adapter
		);
	}

	/**
	 * Take a class name and turn it into a file name.
	 *
	 * @param  string $class Class name.
	 * @return string
	 */
	private function get_file_name_from_class( $class ) {
		return 'class-' . str_replace( '_', '-', $class ) . '.php';
	}
	/**
	 * Auto-load classes on demand to reduce memory consumption.
	 *
	 * @param string $class Class name.
	 */
	public function autoload( $class ) {

		if ( stripos( $class, 'xfacets\\' ) === false ) {
			return;
		}

		$path               = str_replace( 'XFacets\\', '', $class );
		$path_parts         = explode( '\\', $path );
		$class_no_namespace = array_pop( $path_parts );

		$file = $this->get_file_name_from_class( $class_no_namespace );

		$path           = implode( '/', $path_parts );
		$full_file_path = XFacets_ABSPATH . 'includes/' . strtolower( $path . '/' . $file );

		if ( is_readable( $full_file_path ) ) {
			include_once $full_file_path;
			return true;
		}
		return false;
	}

	/**
	 * Register the frontend nonce/asset hooks.
	 *
	 * @return void
	 */
	private function register_hooks() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ), 10 );
	}

	/**
	 * Register the shared `xfacets-utils`/`xfacets-scripts` scripts and localize the global
	 * `xkit_i18n` (toasts/facets UI strings, filterable via `xfacets_i18n`) and `xkit_params`
	 * (ajax URL/nonce/cache version, filterable via `xfacets_params`) JS objects. Called on both
	 * the frontend (`enqueue_scripts()` below) and admin pages (`XFacets_Admin_Assets::admin_scripts()`).
	 *
	 * @param bool $enqueue_style Whether to enqueue the shared front-end stylesheet.
	 *
	 * @return void
	 */
	public function register_scripts( $enqueue_style = true ) {
		if ( $enqueue_style ) {
			wp_enqueue_style( 'xfacets-style', xfacets()->plugin_url() . '/assets/css/style.css', array(), XFacets_VERSION );
		}

		wp_register_script( 'xfacets-utils', xfacets()->plugin_url() . '/assets/js/utils.min.js', array( 'jquery' ), XFacets_VERSION, true );
		wp_register_script( 'xfacets-scripts', xfacets()->plugin_url() . '/assets/js/scripts.min.js', array( 'jquery' ), XFacets_VERSION, true );

		/**
		 * Filters the translated strings printed as `window.xkit_i18n` for the shared scripts.
		 *
		 * Runs whenever the shared `xfacets-utils` script is registered, on the storefront and in
		 * wp-admin. The plugin's admin assets add their own strings through this filter.
		 *
		 * @since Unknown
		 * @xfacets-stability internal
		 * @xfacets-backend none
		 * @xfacets-surface page,admin
		 * @xfacets-source-since 1.0.0 101f0e53
		 * @internal Legacy-named asset coordination, not an integration point.
		 *
		 * @param array $strings Strings grouped by area (`toasts`, `facets`, …).
		 * @return array Strings.
		 */
		wp_add_inline_script(
			'xfacets-utils',
			'window.xkit_i18n = ' . wp_json_encode( apply_filters( 'xfacets_i18n', require __DIR__ . '/i18n/frontend.php' ) ),
			'before'
		);

		/**
		 * Filters the parameters printed as `window.xkit_params` for the shared scripts.
		 *
		 * Runs whenever the shared `xfacets-utils` script is registered, on the storefront and in
		 * wp-admin. The default includes the admin AJAX URL, an `xfacets` nonce and the REST search URL.
		 *
		 * @since Unknown
		 * @xfacets-stability internal
		 * @xfacets-backend none
		 * @xfacets-surface page,admin
		 * @xfacets-source-since 1.0.0 334b2df5
		 * @internal Legacy-named asset coordination, not an integration point.
		 *
		 * @param array $params Script parameters.
		 * @return array Script parameters.
		 */
		wp_add_inline_script(
			'xfacets-utils',
			'window.xkit_params = ' . wp_json_encode(
				apply_filters(
					'xfacets_params',
					array(
						'XKIT_CLIENT_SIDE_CACHE_VERSION' => XFACETS_CLIENT_SIDE_CACHE_VERSION,
						// Still needed by the admin apps (Sync, filter forms), which are genuine
						// privileged actions. The storefront facet search no longer uses it.
						'ajax_url'                       => admin_url( 'admin-ajax.php' ),
						'xkit_nonce'                     => wp_create_nonce( 'xfacets' ),
						// Public read-only route. No nonce by design: it returns what the shop page
						// already shows anyone, and a per-session token would make it uncacheable.
						'search_url'                     => rest_url( XFacets_REST_Search_Controller::REST_NAMESPACE . XFacets_REST_Search_Controller::REST_ROUTE ),
						'ajax_failed'                    => __( 'Your request has failed. Please refresh the page and try again.', 'xfacets' ),
					)
				)
			),
			'before'
		);
	}

	/**
	 * Frontend counterpart of `register_scripts()`: registers/localizes the shared scripts,
	 * plus the plugin's own stylesheet.
	 *
	 * @return void
	 */
	public function enqueue_scripts() {
		xfacets()->register_scripts();
	}

	/**
	 * Get other templates (e.g. product attributes) passing attributes and including the file.
	 * Looks inside /template/ folder
	 *
	 * @access public
	 *
	 * @param mixed  $template_name
	 * @param array  $args (default: array())
	 * @param string $template_path Template path. (default: 'XFacets/').
	 *
	 * @return void
	 */
	public function get_template( $template_name, $args = array(), $template_path = '' ) {
		if ( ! empty( $args ) && is_array( $args ) ) {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Standard WordPress/WooCommerce template variable extraction.
			extract( $args );
		}

		$located = $this->locate_template( $template_name, $template_path );

		if ( ! file_exists( $located ) ) {
			/* translators: %s: template file path. */
			_doing_it_wrong( __FUNCTION__, sprintf( esc_html__( '%s does not exist.', 'xfacets' ), '<code>' . esc_html( $located ) . '</code>' ), '2.1' );

			return;
		}

		include $located;
	}
	/**
	 * Locate a template and return the path for inclusion.
	 *
	 * This is the load order:
	 *
	 * yourtheme/$template_path/$template_name
	 * yourtheme/$template_name
	 * $default_path/$template_name
	 *
	 * @access public
	 *
	 * @param string $template Template name.
	 * @param string $template_path Template path. (default: 'XFacets/').
	 * @param string $default_path Default path. (default: 'XFacets/templates/').
	 *
	 * @return string
	 */
	public function locate_template( $template, $template_path = '', $default_path = '' ) {
		if ( empty( $template_path ) ) {
			$template_path = 'xfacets/';
		}

		if ( ! $default_path ) {
			$default_path = xfacets()->plugin_path() . '/templates/';
		}

		// Make sure it ends in .php.
		$regex     = '/' . preg_quote( '.php', '/' ) . '$/';
		$template  = preg_replace( $regex, '', $template, 1 );
		$template .= '.php';

		$template_name = $template;

		// Look within passed path within the theme - this is priority
		$template = locate_template(
			array(
				$template_path . $template,
				$template,
			)
		);

		// Get the template from this plugin, if it exists.
		if ( ! $template ) {

			$plugin_path = xfacets()->plugin_path();
			$check_dirs  = array(
				trailingslashit( get_stylesheet_directory() ) . WC()->template_path(),
				trailingslashit( get_template_directory() ) . WC()->template_path(),
				trailingslashit( get_stylesheet_directory() ),
				trailingslashit( get_template_directory() ),
				$plugin_path . '/templates/woocommerce/',
				$plugin_path . '/templates/',
				trailingslashit( WC()->plugin_path() ) . 'templates/',
			);

			foreach ( $check_dirs as $dir ) {
				$template_filepath = trailingslashit( $dir ) . $template_name;
				if ( file_exists( $template_filepath ) ) {
					$template = $template_filepath;
				}
			}
		}

		// Use default template.
		if ( ! $template ) {
			$template = $template_name;
		}

		// Return what we found.
		return $template;
	}

	/**
	 * Check required plugins (currently just WooCommerce) are active, showing an admin
	 * notice and skipping the rest of plugin bootstrap (`includes()`/`init()`/hooks) if not.
	 *
	 * @return bool
	 */
	public function check_dependecies() {
		$plugins = array();
		if ( ! class_exists( 'Woocommerce' ) ) {
			$plugins[] = '<a href="https://woocommerce.com">WooCommerce</a>';
		}

		if ( ! empty( $plugins ) ) {
			/* translators: %s: comma-separated list of required plugins. */
			$message = sprintf( __( 'XFacets plugin requires the following plugins to be active: %s', 'xfacets' ), implode( ', ', $plugins ) );

			global $wp_settings_errors;

			$wp_settings_errors[] = array(
				'setting' => 'xfacets',
				'code'    => 102,
				'message' => $message,
				'type'    => 'error',
			);

			add_action(
				'admin_notices',
				function () {
					settings_errors();
				},
				15
			);
			return false;
		}

		return true;
	}
}

/**
 * Get data from cache or uses the callback function to fetch it
 *
 * @param $key
 * @param string $group
 * @param $cb_for_not_found Callback function when cache key is not found
 * @param $expire 0
 *
 * @return mixed
 */
function xfacets_cache_remember( $key, $group, $cb_for_not_found, $expire = 0 ) {
	$data = wp_cache_get( $key, $group );
	if ( ! $data ) {
		$data = $cb_for_not_found();
		if ( ! empty( $data ) ) { // && ! is_wp_error( $data )
			wp_cache_set( $key, $data, $group, $expire );
		}
	}

	return $data;
}

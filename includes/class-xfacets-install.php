<?php
/**
 * Installation related functions and actions.
 *
 * @package XFacets/Includes
 * @version 1.0.0
 */

use XFacets\Datastores\XFacets_Filter_Form_Datastore;
use XFacets\Enums\XFacets_Enum_Facet_Display_Type;
use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Models\XFacets_Filter_Form;

defined( 'ABSPATH' ) || exit;

/**
 * Handles plugin activation/setup: registering the `product_specifications` taxonomy and
 * ensuring a default filter form exists.
 */
class XFacets_Install {

	/**
	 * Current database schema version. Separate from the plugin version (`XFacets_VERSION`):
	 * this only tracks the shape of XFacets-owned data (CPTs, taxonomies, meta keys) so future
	 * schema changes can migrate existing installs deterministically. Bump this and add a matching
	 * entry to the `$migrations` map in `maybe_upgrade()` whenever a change touches stored client
	 * data.
	 */
	const DB_VERSION = 6;

	/**
	 * Records that the starter facets were created, so they are never recreated after the admin
	 * deletes them. Holds the plugin version that seeded, which is more useful than `true` when
	 * a later version wants to know what a site started from.
	 */
	const DEFAULT_FACETS_OPTION = 'xfacets_default_facets_seeded';

	/**
	 * Hooks that run every time.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_taxonomies' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'setup_default_filter_form' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
	}

	/**
	 * Install Xfacets.
	 */
	public static function install() {
		self::setup_environment();
		self::setup_search_config();
		self::create_tables();
		self::maybe_upgrade();
		// Also on every activation, so a role removed by hand comes back with the plugin.
		self::upgrade_to_6();
	}

	/**
	 * Synonym rules table name.
	 *
	 * @return string
	 */
	public static function get_synonyms_table_name() {
		global $wpdb;

		return $wpdb->prefix . 'xfacets_synonyms';
	}

	/**
	 * Synonym term index table name.
	 *
	 * @return string
	 */
	public static function get_synonym_terms_table_name() {
		global $wpdb;

		return $wpdb->prefix . 'xfacets_synonym_terms';
	}

	/**
	 * Create or update the synonym persistence tables.
	 *
	 * Terms live in a child table rather than only as a joined string on the rule. Searching by
	 * term and detecting rules that share a term are the two operations the admin screen runs
	 * constantly, and both would otherwise force loading every rule into PHP — which is exactly
	 * what a table is supposed to avoid.
	 *
	 * @return true|WP_Error
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$synonyms_table  = self::get_synonyms_table_name();
		$terms_table     = self::get_synonym_terms_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		// `merge_key` is a sha256 of the type and sorted terms: 50 terms of 64 characters do not
		// fit in any index, and the uniqueness constraint belongs in the database rather than in
		// a PHP check that a concurrent request can race past.
		$synonyms_sql = "CREATE TABLE {$synonyms_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			language varchar(20) NOT NULL,
			type varchar(20) NOT NULL,
			terms text NOT NULL,
			target text NOT NULL,
			merge_key char(64) NOT NULL,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			status varchar(20) NOT NULL DEFAULT 'active',
			origin varchar(20) NOT NULL DEFAULT 'local',
			cloud_id varchar(64) NOT NULL DEFAULT '',
			suggested_at datetime DEFAULT NULL,
			decided_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY language_merge_key (language,merge_key),
			KEY language_deployable (language,status,enabled),
			KEY cloud_id (cloud_id),
			KEY updated_at (updated_at)
		) {$charset_collate} ENGINE=InnoDB;";

		// `side` distinguishes the two halves of a directional rule: only the left-hand side can
		// collide with another rule, so overlap detection filters on it.
		$terms_sql = "CREATE TABLE {$terms_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			rule_id bigint(20) unsigned NOT NULL,
			side varchar(10) NOT NULL,
			term varchar(64) NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY rule_side_term (rule_id,side,term),
			KEY term (term),
			KEY rule_id (rule_id)
		) {$charset_collate} ENGINE=InnoDB;";

		dbDelta( $synonyms_sql );
		dbDelta( $terms_sql );

		if ( ! self::table_exists( $synonyms_table ) || ! self::table_exists( $terms_table ) ) {
			return new WP_Error(
				'xfacets_synonyms_schema_failed',
				__( 'The synonym tables could not be created.', 'xfacets' )
			);
		}

		return true;
	}

	/**
	 * Whether a table is present.
	 *
	 * @param string $table Fully prefixed table name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking plugin table existence during install/upgrade.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Create the synonym tables on installs that predate them.
	 *
	 * `dbDelta` is idempotent, so this is safe to re-run after a timeout.
	 *
	 * @return true|WP_Error
	 */
	public static function upgrade_to_2() {
		return self::create_tables();
	}

	/**
	 * Scope legacy synonym data and deploy state to the site's validated default language.
	 *
	 * `dbDelta()` cannot reliably remove the old global unique key, so the key transition is
	 * explicit and idempotent. The version is advanced only after every step succeeds.
	 *
	 * @return true|WP_Error
	 */
	public static function upgrade_to_3() {
		global $wpdb;

		if ( ! function_exists( 'xfacets_get_default_catalog_language' ) ) {
			require_once XFacets_ABSPATH . 'includes/search/xfacets-catalog-language.php';
		}
		$language = xfacets_get_default_catalog_language();
		if ( is_wp_error( $language ) ) {
			return $language;
		}

		$table = self::get_synonyms_table_name();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin table schema migration during upgrade_to_3().
		$exists  = self::table_exists( $table );
		$columns = $exists ? $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'language'", ARRAY_A ) : array();
		if ( $exists && empty( $columns ) && false === $wpdb->query( "ALTER TABLE {$table} ADD language varchar(20) NOT NULL DEFAULT '' AFTER id" ) ) {
			return new WP_Error( 'xfacets_synonyms_language_column_failed', __( 'The synonym language column could not be created.', 'xfacets' ) );
		}
		$created = self::create_tables();
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET language = %s WHERE language = ''", $language ) ) ) {
			return new WP_Error( 'xfacets_synonyms_language_migration_failed', __( 'Existing synonym rules could not be assigned to the default language.', 'xfacets' ) );
		}
		$indexes = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
		$names   = array();
		foreach ( $indexes ?: array() as $index ) {
			$names[ (string) ( $index['Key_name'] ?? '' ) ] = true;
		}
		if ( isset( $names['merge_key'] ) && false === $wpdb->query( "ALTER TABLE {$table} DROP INDEX merge_key" ) ) {
			return new WP_Error( 'xfacets_synonyms_unique_index_failed', __( 'The legacy synonym uniqueness constraint could not be removed.', 'xfacets' ) );
		}
		if ( ! isset( $names['language_merge_key'] ) && false === $wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY language_merge_key (language,merge_key)" ) ) {
			return new WP_Error( 'xfacets_synonyms_unique_index_failed', __( 'The language synonym uniqueness constraint could not be created.', 'xfacets' ) );
		}
		// phpcs:enable

		$state = get_option( 'xfacets_es_synonyms_state', array() );
		if ( is_array( $state ) && ! isset( $state['languages'] ) ) {
			$migrated_state = array(
				'schema_version' => 2,
				'languages'      => array( $language => $state ),
			);
			update_option(
				'xfacets_es_synonyms_state',
				$migrated_state,
				false
			);
			if ( $migrated_state !== get_option( 'xfacets_es_synonyms_state', array() ) ) {
				return new WP_Error( 'xfacets_synonyms_state_migration_failed', __( 'The synonym deployment state could not be assigned to the default language.', 'xfacets' ) );
			}
		}

		return true;
	}

	/**
	 * Initialize the versioned Elasticsearch search configuration on fresh installs.
	 *
	 * The repository also self-heals a missing option on read, so a skipped activation hook
	 * never prevents the default Title/Excerpt/Content corpus from being available.
	 *
	 * @return void
	 */
	public static function setup_search_config() {
		if ( ! class_exists( 'XFacets_Search_Config_Repository' ) ) {
			require_once XFacets_ABSPATH . 'includes/search/class-xfacets-search-field-registry.php';
			require_once XFacets_ABSPATH . 'includes/search/class-xfacets-search-config-repository.php';
		}

		$repository = new XFacets_Search_Config_Repository();
		$repository->initialize_defaults();
	}

	/**
	 * Create the local Popular Facets tables and retire the schedules of the former managed
	 * collector. Additive: older plugin code ignores the tables. Collection stays off until the
	 * merchant enables it; a managed-era activation is not carried over.
	 *
	 * @return true|WP_Error
	 */
	public static function upgrade_to_4() {
		if ( ! class_exists( 'XFacets_Facet_Usage_Store' ) ) {
			require_once XFacets_ABSPATH . 'includes/facet-usage/class-xfacets-facet-usage-store.php';
		}
		$created = XFacets_Facet_Usage_Store::install();
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		if ( class_exists( 'XFacets_Facet_Usage_Lifecycle' ) ) {
			XFacets_Facet_Usage_Lifecycle::unschedule_legacy();
		}

		return true;
	}

	/**
	 * Remove obsolete direct-ES credentials once while preserving all other settings.
	 *
	 * @return true|WP_Error
	 */
	public static function upgrade_to_5() {
		if ( ! class_exists( 'XFacets_Admin_Settings' ) ) {
			require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-settings.php';
		}

		return XFacets_Admin_Settings::remove_legacy_elasticsearch_credentials();
	}

	/**
	 * Create the read-only `xfacets_agent` role and grant administrators the site MCP capability
	 * (XFT-229). Runs whether or not an MCP adapter is installed: the role is inert without the
	 * server. Idempotent.
	 *
	 * @return true
	 */
	public static function upgrade_to_6() {
		if ( ! class_exists( 'XFacets_MCP_Access' ) ) {
			require_once XFacets_ABSPATH . 'includes/mcp/class-xfacets-mcp-access.php';
		}
		XFacets_MCP_Access::install_roles();

		return true;
	}

	/**
	 * Incremental database migration runner.
	 *
	 * Reads `xfacets_db_version`, runs every pending migration in order, then records the new
	 * version. A failed migration deliberately leaves the version unchanged so the same idempotent
	 * step is retried on the next admin request.
	 *
	 * Each migration must be idempotent and safe to re-run after a timeout.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		$current = (int) get_option( 'xfacets_db_version', 0 );

		if ( $current >= self::DB_VERSION ) {
			return;
		}

		$migrations = array(
			2 => array( __CLASS__, 'upgrade_to_2' ),
			3 => array( __CLASS__, 'upgrade_to_3' ),
			4 => array( __CLASS__, 'upgrade_to_4' ),
			5 => array( __CLASS__, 'upgrade_to_5' ),
			6 => array( __CLASS__, 'upgrade_to_6' ),
		);

		foreach ( $migrations as $version => $callback ) {
			if ( $current < $version ) {
				$result = call_user_func( $callback );
				if ( is_wp_error( $result ) ) {
					return;
				}
				$current = $version;
				update_option( 'xfacets_db_version', $current, false );
			}
		}

		update_option( 'xfacets_db_version', self::DB_VERSION, false );
	}


	/**
	 * Setup Xfacets environment - post types, taxonomies, endpoints.
	 *
	 * @since 3.2.0
	 */
	private static function setup_environment() {
		self::register_taxonomies();
		// self::setup_default_filter_form();
	}
	/**
	 * Register core taxonomies.
	 */
	public static function register_taxonomies() {

		if ( taxonomy_exists( 'product_specifications' ) ) {
			return;
		}

		register_taxonomy(
			'product_specifications',
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce hook.
			apply_filters( 'woocommerce_taxonomy_objects_product_cat', array( 'product' ) ),
			array(
				'hierarchical'          => true,
				'update_count_callback' => '_wc_term_recount',
				'label'                 => __( 'Specifications', 'xfacets' ),
				'labels'                => array(
					'name'                  => __( 'Product specifications', 'xfacets' ),
					'singular_name'         => __( 'Specification', 'xfacets' ),
					'menu_name'             => _x( 'Specifications', 'Admin menu name', 'xfacets' ),
					'search_items'          => __( 'Search specifications', 'xfacets' ),
					'all_items'             => __( 'All specifications', 'xfacets' ),
					'parent_item'           => __( 'Parent specification', 'xfacets' ),
					'parent_item_colon'     => __( 'Parent specification:', 'xfacets' ),
					'edit_item'             => __( 'Edit specification', 'xfacets' ),
					'update_item'           => __( 'Update specification', 'xfacets' ),
					'add_new_item'          => __( 'Add new specification', 'xfacets' ),
					'new_item_name'         => __( 'New specification name', 'xfacets' ),
					'not_found'             => __( 'No specifications found', 'xfacets' ),
					'item_link'             => __( 'Product specification Link', 'xfacets' ),
					'item_link_description' => __( 'A link to a product specification.', 'xfacets' ),
				),
				'show_in_rest'          => true,
				'show_ui'               => true,
				'query_var'             => false,
				'capabilities'          => array(
					'manage_terms' => 'manage_product_terms',
					'edit_terms'   => 'edit_product_terms',
					'delete_terms' => 'delete_product_terms',
					'assign_terms' => 'assign_product_terms',
				),
			// 'rewrite'               => array(
			// 'slug'         => $permalinks['category_rewrite_slug'],
			// 'with_front'   => false,
			// 'hierarchical' => true,
			// ),
			)
		);
	}

	/**
	 * Ensure `xfacets_default_filter_form_id` points at a real filter form: reuses an
	 * existing form if one was found by an earlier run, adopts the first form already in
	 * the DB, or creates a brand new one. Runs once per site (guarded by
	 * `xfacets_initial_form_setup`), then only re-checks if the previously chosen form was deleted.
	 *
	 * @return void
	 */
	public static function setup_default_filter_form() {
		if ( get_option( 'xfacets_initial_form_setup' ) ) {
			$filter_form = xfacets_get_filter_form( xfacets_get_default_filter_form_id() );
			if ( $filter_form->get_id() ) {
				return;
			}
		}

		update_option( 'xfacets_initial_form_setup', true );
		$store = new XFacets_Filter_Form_Datastore();
		$items = $store->get_forms();
		if ( $items ) {
			update_option( 'xfacets_default_filter_form_id', current( $items )->get_id() );
			return;
		}

		$filter_form = new XFacets_Filter_Form();
		$filter_form->set_name( __( 'Filter form', 'xfacets' ) );
		$filter_form->save();
		update_option( 'xfacets_default_filter_form_id', $filter_form->get_id() );

		self::seed_default_facets( $filter_form->get_id() );
	}

	/**
	 * The starter facets a brand new install begins with.
	 *
	 * Every entry is a WooCommerce primitive that exists on any store regardless of what it
	 * sells: categories, price, rating, stock, sale state, and free-text search. Nothing here
	 * reads a product attribute — a hardcoded `Color` or `Storage` facet is right for the shop
	 * it was written for and wrong everywhere else, which is exactly the failure this list is
	 * shaped to avoid. Detecting a store's own attributes is a separate job for a scan step.
	 *
	 * Order is the order the sidebar renders in: the two controls a visitor reaches for first,
	 * then the refinements.
	 *
	 * @return array[]
	 */
	private static function get_default_facets() {
		return array(
			array(
				'title'        => __( 'Search', 'xfacets' ),
				'slug'         => 'search',
				'source'       => XFacets_Enum_Facet_Source::SEARCH_FIELDS,
				'source_value' => '',
				'display_type' => XFacets_Enum_Facet_Display_Type::SEARCH,
			),
			array(
				'title'               => __( 'Categories', 'xfacets' ),
				'slug'                => 'product_cat',
				'source'              => XFacets_Enum_Facet_Source::TAXONOMY,
				'source_value'        => XFacets_Enum_Facet_Source_Value::PRODUCT_CAT,
				'display_type'        => XFacets_Enum_Facet_Display_Type::CHECKBOX,
				'show_see_more'       => true,
				'limit_visible_terms' => 10,
			),
			array(
				'title'        => __( 'Price', 'xfacets' ),
				'slug'         => 'price',
				'source'       => XFacets_Enum_Facet_Source::WOOCOMMERCE,
				'source_value' => XFacets_Enum_Facet_Source_Value::PRICE,
				'display_type' => XFacets_Enum_Facet_Display_Type::SLIDER,
			),
			array(
				'title'        => __( 'Rating', 'xfacets' ),
				'slug'         => 'rating',
				'source'       => XFacets_Enum_Facet_Source::WOOCOMMERCE,
				'source_value' => XFacets_Enum_Facet_Source_Value::RATING,
				'display_type' => XFacets_Enum_Facet_Display_Type::RATING,
			),
			array(
				'title'        => __( 'In stock only', 'xfacets' ),
				'slug'         => 'in-stock',
				'source'       => XFacets_Enum_Facet_Source::WOOCOMMERCE,
				'source_value' => XFacets_Enum_Facet_Source_Value::STOCK,
				'display_type' => XFacets_Enum_Facet_Display_Type::CHECKBOX,
			),
			array(
				'title'        => __( 'On sale', 'xfacets' ),
				'slug'         => 'on-sale',
				'source'       => XFacets_Enum_Facet_Source::WOOCOMMERCE,
				'source_value' => XFacets_Enum_Facet_Source_Value::ON_SALE,
				'display_type' => XFacets_Enum_Facet_Display_Type::CHECKBOX,
			),
		);
	}

	/**
	 * Populate a newly created filter form with the starter facets.
	 *
	 * Deliberately **not** on `register_activation_hook`: an activation hook that writes content
	 * fires on multisite loops, `wp plugin activate --all`, and every reactivation, so it would
	 * have to answer "did the admin delete these on purpose?" anyway. Running from `admin_init`
	 * behind an option answers it once and stays answered. Only reached when
	 * `setup_default_filter_form()` created the form itself — an install that already had a form
	 * keeps whatever is in it.
	 *
	 * A facet whose data the store does not have renders nothing (`Facets.vue` hides a facet that
	 * never had options), so seeding six on a shop with no reviews and nothing on sale still
	 * shows a clean sidebar rather than dead controls.
	 *
	 * @param int $form_id Filter form to attach the facets to.
	 *
	 * @return void
	 */
	public static function seed_default_facets( $form_id ) {
		if ( ! $form_id || get_option( self::DEFAULT_FACETS_OPTION ) ) {
			return;
		}

		$order = 0;

		foreach ( self::get_default_facets() as $definition ) {
			$type = xfacets_map_display_type_to_ui_facet_type( $definition['display_type'] );

			$facet = xfacets_factory_create_facet( 0, $type, $definition['display_type'] );
			$facet->set_title( $definition['title'] );
			$facet->set_slug( wp_unique_post_slug( $definition['slug'], 0, 'publish', 'xfacets_facet', 0 ) );
			$facet->set_form_id( $form_id );
			$facet->set_source( $definition['source'] );
			$facet->set_source_value( $definition['source_value'] );
			$facet->set_display_type( $definition['display_type'] );
			$facet->set_type( $type );
			$facet->set_show_when( 'always' );
			$facet->set_show_see_more( ! empty( $definition['show_see_more'] ) );
			$facet->set_limit_visible_terms( $definition['limit_visible_terms'] ?? null );
			$facet->set_order( $order );
			$facet->save();

			++$order;
		}

		update_option( self::DEFAULT_FACETS_OPTION, XFacets_VERSION, false );
	}
}

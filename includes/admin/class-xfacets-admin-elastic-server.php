<?php
/**
 * Elastic Server behavior settings page.
 *
 * @package XFacets/Admin
 */

use XFacets\Datastores\XFacets_Synonym_Datastore;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\XFacets_Synonym_Rule;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-xfacets-admin-synonyms-ajax.php';

/**
 * Renders the top-level Elastic Server Vue application.
 */
class XFacets_Admin_Elastic_Server {

	/** Register Search Bar and Synonyms API hooks. */
	public static function init() {
		add_action( 'wp_ajax_xfacets_save_search_bar', array( __CLASS__, 'ajax_save_search_bar' ) );
		XFacets_Admin_Synonyms_Ajax::init();
	}

	/**
	 * Render the page mount point with a non-blocking connection state.
	 *
	 * The page opens without a working connection — its Connection tab is where one is set up —
	 * so nothing here waits for the managed gateway.
	 *
	 * @return void
	 */
	public static function render_page() {
		self::maybe_refresh_dpa_status();

		$connection = XFacets_Admin_Settings::get_connection_state();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wp-admin tab selector.
		$active_tab    = self::normalize_tab( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'search-bar' );
		$repository    = new XFacets_Search_Config_Repository();
		$search_config = $repository->get();
		$sync_state    = XFacets_Admin_Sync_Page::get_sync_state();

		$synonym_store = new XFacets_Synonym_Datastore( XFacets_Admin_Synonyms_Ajax::default_synonym_language() );

		$state = array(
			'active_tab' => $active_tab,
			'connection' => $connection['status'],
			// The Connection tab: batch size and environment assignment. Its status is `connection`.
			'es'         => array(
				'sync_batch_size' => $connection['sync_batch_size'],
				'index_slot'      => $connection['index_slot'],
			),
			'updated_at' => $search_config['updated_at'],
			'updated_by' => $search_config['updated_by'],
			'search_bar' => array(
				// The tab stays editable while this is false — see
				// `XFacets_Admin::render_search_bar_unavailable_notice()` for why — so the flag is
				// here for the Vue app to reflect the state inline once it reads it.
				'available'      => xfacets_search_bar_is_available(),
				'settings'       => $repository->get_search_bar_for_admin(),
				'results_status' => $repository->get_results_page_status(),
			),
			'sync'       => array( 'running' => ! empty( $sync_state['running'] ) ),
			'analytics'  => XFacets_Admin_Search_Analytics::get_bootstrap_state(),
			'dpa'        => XFacets_Admin_Dpa::get_bootstrap_state(),
			// Only the first page is inlined. Shipping every rule in `data-state` would put
			// hundreds of kilobytes of JSON into the admin page source on a large set.
			'synonyms'   => array_merge(
				XFacets_Admin_Synonyms_Ajax::get_synonyms_payload( array( 'page' => 1 ), $synonym_store ),
				array( 'supported' => true )
			),
		);

		xfacets()->get_template(
			'admin/elastic-server',
			array(
				'state'  => $state,
				'config' => self::get_admin_config(),
			)
		);
	}

	/**
	 * Refresh the local DPA status mirror from the control plane before this page renders, so the
	 * DPA and analytics tabs reflect an acceptance the merchant just completed on wpxfacets.com
	 * without any return-URL or token handoff — see work/search-analytics-dpa-onboarding.md's
	 * "Return and refresh": the plugin always refreshes protected state itself rather than trusting
	 * anything the browser carries back.
	 *
	 * `list_slots()` calls the control plane (wpxfacets.com), not the managed gateway, so this does
	 * not violate get_bootstrap_state()'s "never contacts the gateway" invariant. Only refreshes when
	 * the cache has gone stale, so repeated tab clicks on this same page don't each cost a request,
	 * and a transient control-plane failure silently keeps the last known good status rather than
	 * flashing the tab to "unavailable" — product search and indexing are never gated on this call.
	 */
	private static function maybe_refresh_dpa_status(): void {
		if ( ! ( new XFacets_Search_Analytics_Dpa_Cache() )->is_stale() ) {
			return;
		}

		( new XFacets_Index_Slot_API_Client() )->list_slots();
	}

	/** Validate and save the complete Search Bar section, including its own search fields. */
	public static function ajax_save_search_bar() {
		self::verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; decode_submitted_json() unslashes and validates JSON structure.
		$settings = self::decode_submitted_json( $_POST['settings'] ?? null, 'search_bar' );
		if ( is_wp_error( $settings ) ) {
			self::send_fields_error( $settings );
		}

		$repository = new XFacets_Search_Config_Repository();
		$canonical  = $repository->canonicalize_search_bar( $settings, true );
		if ( is_wp_error( $canonical ) ) {
			self::send_fields_error( $canonical );
		}

		$warnings = self::get_trending_result_warnings( $canonical );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$confirmed = ! empty( $_POST['confirm_zero_results'] );
		if ( ! empty( $warnings ) && ! $confirmed ) {
			wp_send_json_error(
				array(
					'code'             => 'trending_result_warning',
					'message'          => __( 'Some Trending entries could not be verified or currently return no products.', 'xfacets' ),
					'details'          => array( 'warnings' => $warnings ),
					'confirm_required' => true,
				),
				409
			);
		}

		$config = $repository->save_search_bar( $canonical );
		if ( is_wp_error( $config ) ) {
			self::send_fields_error( $config );
		}

		wp_send_json_success(
			array(
				'search_bar'     => $repository->get_search_bar_for_admin(),
				'results_status' => $repository->get_results_page_status(),
				'updated_at'     => $config['updated_at'],
				'updated_by'     => $config['updated_by'],
				'warnings'       => $warnings,
			)
		);
	}

	/**
	 * Check each proposed Trending query against the same product query builder used by results,
	 * with the submitted (not yet saved) Search Bar fields.
	 *
	 * A failed ES check is a warning that requires explicit confirmation, not a reason to lose a
	 * locally valid configuration while the server is temporarily unavailable.
	 *
	 * @param array $search_bar Canonical Search Bar settings.
	 * @return array
	 */
	private static function get_trending_result_warnings( $search_bar ) {
		/**
		 * Filters the Trending verification warnings before the live check runs.
		 *
		 * Runs in wp-admin when Search Bar settings are saved. An array return replaces the live check
		 * against the product query builder; any other value lets the check run.
		 *
		 * @since Unknown
		 * @xfacets-stability internal
		 * @xfacets-backend none
		 * @xfacets-surface admin
		 * @xfacets-source-since 0.1.0 42f5d5d3
		 * @internal Short-circuit used as a test seam.
		 *
		 * @param null  $warnings   Always null.
		 * @param array $search_bar Submitted, canonical Search Bar settings.
		 * @return array|null Warnings, or null to run the live check.
		 */
		$filtered = apply_filters( 'xfacets_search_bar_trending_result_warnings', null, $search_bar );
		if ( is_array( $filtered ) ) {
			return $filtered;
		}
		if ( empty( $search_bar['trending'] ) ) {
			return array();
		}

		$app       = function_exists( 'xfacets' ) ? xfacets() : null;
		$services  = is_object( $app ) ? get_object_vars( $app ) : array();
		$transport = $services['product_transport'] ?? null;
		$builder   = xfacets_factory_create_query_builder( 'product' );
		if ( ! $builder || ! is_object( $transport ) ) {
			return array(
				array(
					'row'     => -1,
					'code'    => 'verification_unavailable',
					'message' => __( 'Product results could not be verified because the search server is unavailable.', 'xfacets' ),
				),
			);
		}

		$warnings = array();
		foreach ( $search_bar['trending'] as $index => $entry ) {
			$query = $entry['query'];
			if ( 'term' === $entry['type'] ) {
				$term  = get_term( $entry['term_id'], $entry['taxonomy'] );
				$query = ! $term || is_wp_error( $term ) ? '' : (string) $term->name;
			}

			$req                    = new XFacets_Cache_Server_Req();
			$req->facets            = array();
			$req->fields            = 'autosuggest';
			$req->limit             = 1;
			$req->offset            = 0;
			$req->sort              = 'relevance-desc';
			$req->search            = $query;
			$req->search_bar_fields = $search_bar['fields'];
			$req->track_total_hits  = true;
			$req                    = $builder->map_facets_to_server_req( $req );
			$result                 = $builder->query( $req );

			if ( is_wp_error( $result ) ) {
				return array(
					array(
						'row'     => -1,
						'code'    => 'verification_unavailable',
						'message' => __( 'Product results could not be verified because the search server is unavailable.', 'xfacets' ),
					),
				);
			}

			if ( (int) $result->count < 1 ) {
				$warnings[] = array(
					'row'     => (int) $index,
					'code'    => 'zero_results',
					'query'   => sanitize_text_field( $query ),
					/* translators: %s: search query string. */
					'message' => sprintf( __( '“%s” currently returns no public products.', 'xfacets' ), sanitize_text_field( $query ) ),
				);
			}
		}

		return $warnings;
	}

	/** Verify the capability and shared Elastic Server page nonce. */
	public static function verify_ajax_request() {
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
	}

	/**
	 * Decode a JSON payload posted by `postAction()`, accepting an array for tests/clients.
	 *
	 * @param mixed  $submitted Submitted request value.
	 * @param string $context   Used to keep error codes distinguishable per endpoint.
	 * @return array|WP_Error
	 */
	public static function decode_submitted_json( $submitted, $context ) {
		$submitted = wp_unslash( $submitted );
		if ( is_array( $submitted ) ) {
			return $submitted;
		}

		// An empty list is meaningful for synonyms — deleting the last rule is legal — so an
		// empty *string* is the only missing-payload case worth rejecting here.
		if ( ! is_string( $submitted ) || '' === trim( $submitted ) ) {
			return new WP_Error( "missing_{$context}", __( 'Nothing was submitted.', 'xfacets' ) );
		}

		$decoded = json_decode( $submitted, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return new WP_Error( "invalid_{$context}_json", __( 'The submitted payload is not valid JSON.', 'xfacets' ) );
		}

		return $decoded;
	}

	/** Send a consistent validation error response. */
	public static function send_fields_error( $error ) {
		wp_send_json_error(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'details' => $error->get_error_data(),
			),
			422
		);
	}

	/**
	 * Normalize the requested subtab.
	 *
	 * The former Fields tab is now the Search fields section of Search Bar, so its bookmarked URL
	 * (`tab=fields`) resolves there like any other unknown value. `connection` is the managed
	 * connection that used to be the Elastic Server tab of Settings.
	 *
	 * @param string $tab Requested tab.
	 * @return string
	 */
	private static function normalize_tab( $tab ) {
		$tab = sanitize_key( $tab );

		return in_array( $tab, array( 'search-bar', 'synonyms', 'analyzer', 'zero-results', 'dpa', 'connection' ), true ) ? $tab : 'search-bar';
	}

	/**
	 * Vue bootstrap configuration.
	 *
	 * @return array
	 */
	private static function get_admin_config() {
		$registry = new XFacets_Search_Field_Registry();
		$defaults = XFacets_Search_Config_Repository::get_defaults();

		return array(
			'ajax_url'            => admin_url( 'admin-ajax.php' ),
			'nonce'               => wp_create_nonce( 'xfacets' ),
			'semantic_search'     => current_user_can( 'manage_options' ) ? array(
				'nonce'         => wp_create_nonce( XFacets_AI_Search_Admin::NONCE ),
				'status_action' => XFacets_AI_Search_Admin::STATUS_ACTION,
				'save_action'   => XFacets_AI_Search_Admin::ACTION,
			) : null,
			'urls'                => array_merge(
				XFacets_Admin_Navigation::get_urls(),
				array( 'start_sync' => admin_url( 'admin.php?page=xfacets-sync' ) )
			),
			// The Connection tab posts natively to `XFacets_Admin_Settings::save_settings()`.
			'settings_nonce'      => wp_create_nonce( 'xfacets-save-settings' ),
			'navigation'          => XFacets_Admin_Navigation::get_state(),
			'version'             => XFacets_VERSION,
			'field_sources'       => $registry->get_sources(),
			'field_source_values' => $registry->get_values_catalog(),
			'field_matches'       => $registry->get_matches(),
			'defaults'            => array(
				'fields'     => XFacets_Search_Config_Repository::get_default_fields(),
				'min_weight' => XFacets_Search_Config_Repository::MIN_WEIGHT,
				'max_weight' => XFacets_Search_Config_Repository::MAX_WEIGHT,
				'max_fields' => XFacets_Search_Config_Repository::MAX_FIELDS,
			),
			'synonyms'            => array(
				'export_url'     => wp_nonce_url(
					admin_url( 'admin-ajax.php?action=xfacets_export_synonyms' ),
					'xfacets',
					'_xfacets_nonce'
				),
				'warn_rules'     => XFacets_Synonym_Datastore::WARN_RULES,
				'per_page'       => XFacets_Synonym_Datastore::DEFAULT_PER_PAGE,
				'max_per_page'   => XFacets_Synonym_Datastore::MAX_PER_PAGE,
				'max_terms'      => XFacets_Synonym_Rule::MAX_TERMS_PER_RULE,
				'max_term_chars' => XFacets_Synonym_Rule::MAX_TERM_LENGTH,
				'min_version'    => XFacets_Synonym_Deployer::MIN_GATEWAY_ES_VERSION,
				'csv_columns'    => XFacets_Synonym_CSV::COLUMNS,
			),
			'search_bar'          => array(
				'defaults'        => $defaults['search_bar'],
				'max_text'        => XFacets_Search_Config_Repository::MAX_SEARCH_BAR_TEXT,
				'max_trending'    => XFacets_Search_Config_Repository::MAX_TRENDING_PER_LANGUAGE,
				'default_lang'    => xfacets_get_default_search_bar_language(),
				'languages'       => xfacets_get_search_bar_languages(),
				'pages'           => self::get_search_results_pages(),
				'term_options'    => self::get_trending_term_options(),
				'taxonomies'      => XFacets_Search_Taxonomy_Groups::taxonomies(),
				'storefront_url'  => esc_url_raw( ( new XFacets_Search_Config_Repository() )->get_results_page_status()['url'] ),
				'taxonomy_facets' => self::get_taxonomy_group_facets(),
				'shortcode'       => '[xfacets_search_bar]',
				'block'           => 'xfacets/search-bar',
			),
			'analytics'           => array(
				'ranges'     => array( 7, 30, 90 ),
				'views'      => array( 'zero', 'filtered-zero' ),
				'sorts'      => array( 'searches_desc', 'recent_desc', 'query_asc' ),
				'page_sizes' => array( 10, 25, 50 ),
			),
			'i18n'                => self::get_i18n(),
		);
	}

	/** @return array Published taxonomy refinement filters for destination mapping. */
	private static function get_taxonomy_group_facets() {
		$result = array();
		foreach ( get_posts(
			array(
				'post_type'   => 'xfacets_facet',
				'post_status' => 'publish',
				'numberposts' => -1,
			)
		) as $post ) {
			$taxonomy = (string) get_post_meta( $post->ID, '_source_value', true );
			$facet    = XFacets_Search_Taxonomy_Groups::facet( (int) $post->ID, $taxonomy );
			if ( $facet ) {
				$result[] = array(
					'id'       => (int) $post->ID,
					'title'    => $facet->get_title(),
					'taxonomy' => $taxonomy,
				);
			}
		}
		return $result;
	}

	/** @return array */
	private static function get_search_results_pages() {
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		return array_map(
			static function ( $page ) {
				$content = (string) $page->post_content;

				return array(
					'id'                 => (int) $page->ID,
					'title'              => get_the_title( $page ),
					'url'                => get_permalink( $page ),
					'has_search_results' => has_shortcode( $content, 'xfacets_search_results' ) || has_block( 'xfacets/search-results', $content ),
				);
			},
			$pages
		);
	}

	/** @return array */
	private static function get_trending_term_options() {
		$options    = array();
		$taxonomies = get_object_taxonomies( 'product', 'objects' );

		foreach ( $taxonomies as $taxonomy ) {
			if ( empty( $taxonomy->public ) || 'product_visibility' === $taxonomy->name ) {
				continue;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'hide_empty' => false,
					'number'     => 200,
					'orderby'    => 'name',
					'order'      => 'ASC',
				)
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				$options[] = array(
					'taxonomy'       => $taxonomy->name,
					'taxonomy_label' => $taxonomy->labels->singular_name ?? $taxonomy->label,
					'term_id'        => (int) $term->term_id,
					'name'           => (string) $term->name,
				);
			}
		}

		return $options;
	}

	/**
	 * Strings used by the Elastic Server shell.
	 *
	 * @return array
	 */
	private static function get_i18n() {
		return array_merge(
			XFacets_Admin_Settings::get_connection_i18n(),
			require dirname( __DIR__ ) . '/i18n/admin-synonyms.php',
			require dirname( __DIR__ ) . '/i18n/admin-search-bar.php',
			self::get_search_field_editor_i18n(),
			require dirname( __DIR__ ) . '/i18n/admin-search-analytics.php',
			XFacets_Admin_Dpa::get_i18n(),
			XFacets_Admin_Navigation::get_free_plan_i18n(),
			require dirname( __DIR__ ) . '/i18n/admin-elastic-server.php'
		);
	}

	/**
	 * Strings rendered by the shared SearchFieldsEditor, FieldsTable and FieldEditor components.
	 *
	 * Registered here and merged into both the Elastic Server and the filter-form editor
	 * bootstraps, because the same editor serves the Search Bar and every Search facet.
	 *
	 * @return array
	 */
	public static function get_search_field_editor_i18n() {
		return require dirname( __DIR__ ) . '/i18n/admin-search-field-editor.php';
	}
}

XFacets_Admin_Elastic_Server::init();

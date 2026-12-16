<?php
/**
 * Filter forms admin page.
 *
 * @package XFacets/Admin
 */

use XFacets\Enums\XFacets_Enum_Facet_Display_Type;
use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Models\Facets\XFacets_Facet;
use XFacets\Models\XFacets_Filter_Form;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-xfacets-admin-filter-forms-portability.php';

/**
 * CRUD for the site's Filters and their facets, from the `xfacets-filter-forms` admin page:
 * plain `init`-hooked handlers for delete/export/import, and AJAX handlers (used by the
 * `filter-forms.js` Vue app) for editing facets, the form itself, facet order, and
 * generating a slug/resolving allowed display types as the admin fills in the facet form.
 *
 * The site has one set of Filters: the configured default filter form
 * (`xfacets_get_site_filter_form_id()`). Every mutating handler acts on it alone. A request
 * that names another form, a missing or deleted one, or a facet that does not belong to the
 * Filters is refused and changes nothing; no handler creates a form. Only installation and its
 * recovery (`XFacets_Install::setup_default_filter_form()`) create the Filters when none exist.
 * Other saved forms remain stored as historical data.
 */
class XFacets_Admin_Filter_Forms {

	/** Largest import file accepted, checked before decoding. */
	const MAX_IMPORT_BYTES = 2097152;

	/**
	 * Above this many descendants under one term, the editor warns when a facet is linked to a
	 * pin on that taxonomy. Informational only: a large branch may exceed the managed search
	 * limits, and such a request is then served by WordPress.
	 */
	private const LARGE_BRANCH_DESCENDANTS = 100;

	/**
	 * Why "Show subterms of the context term" cannot be saved: the English source strings of
	 * `context_resolution_message()`, also the editor's i18n keys.
	 */
	private const CONTEXT_NO_SOURCE       = 'No hidden facet on this taxonomy provides the context term. Add a facet on the same taxonomy with Display this filter: Never first (for example the category of the current page), or turn this option off.';
	private const CONTEXT_SEVERAL_SOURCES = 'Several hidden facets on this taxonomy could provide the context term. Keep only one hidden facet on this taxonomy, or turn this option off.';
	/**
	 * Register the plain `init` handlers and AJAX actions this class responds to.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'delete_filter_form' ), 10 );
		add_action( 'init', array( __CLASS__, 'export_filter_forms' ), 10 );
		add_action( 'init', array( __CLASS__, 'import_filter_forms' ), 10 );

		add_action( 'wp_ajax_xfacets-filter-forms-edit-facet', array( __CLASS__, 'ajax_filter_forms_edit_facet' ), 10 );
		add_action( 'wp_ajax_xfacets-generate-slug-from-title', array( __CLASS__, 'ajax_generate_slug_from_title' ), 10 );
		add_action( 'wp_ajax_xfacets-edit-filter-form', array( __CLASS__, 'ajax_edit_filter_form' ), 10 );
		add_action( 'wp_ajax_xfacets-filter-forms-delete-facet', array( __CLASS__, 'ajax_filter_forms_delete_facet' ), 10 );
		add_action( 'wp_ajax_xfacets_update_facets_order', array( __CLASS__, 'ajax_update_facets_order' ), 10 );
		add_action( 'wp_ajax_xfacets-map-facet-source-to-display-type', array( __CLASS__, 'ajax_map_facet_source_to_display_type' ), 10 );
		add_action( 'wp_ajax_xfacets-filter-forms-clear-query-budget', array( __CLASS__, 'ajax_clear_query_budget' ), 10 );
	}

	/**
	 * Output the html for the Filters page: always the editor of the site's Filters (the
	 * `templates/admin/filter-forms.php` list view is unreachable legacy markup).
	 *
	 * @return void
	 */
	public static function filter_forms_page() {
		$filter_form_id = xfacets_get_default_filter_form_id();
		self::edit_filter_form_page( $filter_form_id );
	}

	/**
	 * Handle the legacy "delete filter form" link (`action=xfacets-delete-filter-form`).
	 *
	 * The action is kept so an old link gets an answer, but it deletes nothing: the site's
	 * Filters are its only configuration, and other saved forms are kept as historical data.
	 * An authorized request is refused with an explanation; any other request is ignored.
	 *
	 * @return void
	 */
	public static function delete_filter_form() {
		if ( ! isset( $_GET['action'] ) || $_GET['action'] != 'xfacets-delete-filter-form' ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'xfacets-delete-filter-form' ) ) {
			return;
		}

		wp_die(
			esc_html__( 'Filters cannot be deleted. Edit or remove individual facets instead. Nothing was changed.', 'xfacets' ),
			esc_html__( 'XFacets', 'xfacets' ),
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}

	/**
	 * Handle the "export" link (`action=xfacets-export-forms`): streams the default filter
	 * form (with its facets) as a downloadable JSON file.
	 *
	 * @return void
	 */
	public static function export_filter_forms() {
		XFacets_Admin_Filter_Forms_Portability::export_filter_forms();
	}

	/**
	 * Handle the "import" form submission (`action=xfacets-import-forms`): replaces the
	 * name and facets of the site's Filters with the ones from the uploaded JSON file.
	 *
	 * @return void
	 */
	public static function import_filter_forms() {
		XFacets_Admin_Filter_Forms_Portability::import_filter_forms();
	}

	/**
	 * Render the filter form editor page (the Vue `filter-forms.js` app's mount point),
	 * seeding its initial `data-state` with the form and its facets.
	 *
	 * @param int $id Filter form ID (0 for a new/not-yet-saved form).
	 *
	 * @return void
	 */
	public static function edit_filter_form_page( $id ) {
		$filter_form = xfacets_get_filter_form( $id );

		if ( ! $filter_form->get_id() ) {
			$filter_form->set_name( __( 'New filter form', 'xfacets' ) );
		}

		$state = array(
			'active_tab'       => self::normalize_tab( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'facets' ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view selection.
			'filter_form'      => $filter_form,
			'facets'           => $filter_form->get_facets() ? self::facets_to_admin_arrays( $filter_form->get_facets() ) : new stdClass(), // make sure we send an object to the UI so the JS app recognizes it
			// Popular Facets reports the default form. Local on every plan: it never depends on
			// the managed connection or the license.
			'facet_usage'      => XFacets_Admin_Facet_Usage::get_bootstrap_state(),
			// The shared swatch library: every form uses it, each facet opts in.
			'swatches'         => XFacets_Admin_Swatches::get_bootstrap_state(),
			// Linked facets that cannot resolve their context (XFT-213), keyed by facet ID.
			'context_problems' => (object) self::context_problems( (int) $filter_form->get_id() ),
			// Requests this form's facets sent to WordPress over the managed search limits.
			'query_budget'     => self::query_budget_state( (int) $filter_form->get_id() ),
		);
		xfacets()->get_template(
			'admin/edit-filter-form',
			array(
				'filter_form' => $filter_form,
				'state'       => $state,
				'config'      => self::build_admin_config(),
			)
		);
	}

	/**
	 * The requested tab of the Filter forms page: the facet editor (`facets`, the default), the
	 * Popular Facets report (`popular-facets`) or the shared swatch library (`swatches`).
	 *
	 * @param mixed $tab Requested tab.
	 * @return string
	 */
	private static function normalize_tab( $tab ) {
		$tab = sanitize_key( is_string( $tab ) ? $tab : '' );

		return in_array( $tab, array( 'popular-facets', 'swatches' ), true ) ? $tab : 'facets';
	}

	/**
	 * Build the bootstrap config the Vue filter-form editor needs: the dropdown option lists,
	 * the allowed-source map per display type, the source enum values, translated UI strings,
	 * and the AJAX nonces. Everything the app used to scrape out of the rendered DOM is
	 * provided here as structured data instead.
	 *
	 * @return array
	 */
	public static function build_admin_config() {
		$sources = array();
		foreach ( xfacets_get_facet_sources_list() as $item ) {
			$sources[] = array(
				'id'   => $item->get_id(),
				'name' => $item->get_name(),
			);
		}

		$taxonomy_values = array();
		foreach ( get_taxonomies(
			array(
				'_builtin'  => false,
				'query_var' => true,
			),
			'objects'
		) as $taxonomy ) {
			$taxonomy_values[] = array(
				'value' => $taxonomy->name,
				'label' => $taxonomy->label,
			);
		}

		$woocommerce_values = array();
		foreach ( xfacets_get_facet_source_value_woocommerce_meta() as $item ) {
			$woocommerce_values[] = array(
				'value' => $item->get_id(),
				'label' => $item->get_name(),
			);
		}

		$product_attribute_values = array();
		foreach ( wc_get_attribute_taxonomies() as $item ) {
			$product_attribute_values[] = array(
				'value' => wc_attribute_taxonomy_name( $item->attribute_name ),
				'label' => $item->attribute_label,
			);
		}

		$display_types = array();
		foreach ( xfacets_get_facet_display_type_list() as $item ) {
			$display_types[] = array(
				'id'             => $item->get_id(),
				'name'           => $item->get_name(),
				'allowed_source' => xfacets_map_facet_display_type_to_source( $item->get_id() ),
			);
		}

		$field_registry = new XFacets_Search_Field_Registry();

		return array(
			'search_fields'  => array(
				'field_sources'       => $field_registry->get_sources(),
				'field_source_values' => $field_registry->get_values_catalog(),
				'field_matches'       => $field_registry->get_matches(),
				'defaults'            => array(
					'fields'     => XFacets_Search_Config_Repository::get_default_fields(),
					'min_weight' => XFacets_Search_Config_Repository::MIN_WEIGHT,
					'max_weight' => XFacets_Search_Config_Repository::MAX_WEIGHT,
					'max_fields' => XFacets_Search_Config_Repository::MAX_FIELDS,
				),
			),
			'sources'        => $sources,
			'source_values'  => array(
				'taxonomy'          => $taxonomy_values,
				'woocommerce'       => $woocommerce_values,
				'product_attribute' => $product_attribute_values,
			),
			'display_types'  => $display_types,
			'contextual'     => self::contextual_config( $taxonomy_values ),
			'enums'          => array(
				'search_fields'         => XFacets_Enum_Facet_Source::SEARCH_FIELDS,
				'taxonomy'              => XFacets_Enum_Facet_Source::TAXONOMY,
				'meta_field'            => XFacets_Enum_Facet_Source::META_FIELD,
				'woocommerce'           => XFacets_Enum_Facet_Source::WOOCOMMERCE,
				'product_attribute'     => XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE,
				'product_specification' => XFacets_Enum_Facet_Source::PRODUCT_SPECIFICATION,
			),
			'nonce'          => wp_create_nonce( 'xfacets-filter-forms-edit' ),
			'order_nonce'    => wp_create_nonce( 'xfacets' ),
			'category_order' => XFacets_Admin_Facet_Order::get_editor_config( $_GET ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view selection.
			'ajax_url'       => admin_url( 'admin-ajax.php' ),
			'import_nonce'   => wp_create_nonce( 'xfacets-import-forms' ),
			'urls'           => array_merge(
				XFacets_Admin_Navigation::get_urls(),
				array(
				'export' => wp_nonce_url(
					admin_url( 'admin.php?page=xfacets-filter-forms&action=xfacets-export-forms' ),
					'xfacets-export-forms'
				),
				)
			),
			'navigation'     => XFacets_Admin_Navigation::get_state(),
			'quick_start'    => class_exists( 'XFacets_Admin_Quick_Start' ) ? XFacets_Admin_Quick_Start::get_state() : array( 'visible' => false ),
			'version'        => XFacets_VERSION,
			'facet_usage'    => XFacets_Admin_Facet_Usage::get_config(),
			'swatches'       => XFacets_Admin_Swatches::get_config(),
			'i18n'           => array_merge( XFacets_Admin_Facet_Usage::get_i18n(), XFacets_Admin_Facet_Order::get_i18n(), XFacets_Admin_Elastic_Server::get_search_field_editor_i18n(), XFacets_Admin_Swatches::get_i18n(), self::get_admin_i18n() ),
		);
	}

	/**
	 * What the facet editor needs for contextual children (XFT-213): the taxonomies a pin or a
	 * contextual facet can use, and, for each of them whose largest branch exceeds
	 * `LARGE_BRANCH_DESCENDANTS`, the informational warning shown when a facet is linked.
	 *
	 * @param array $taxonomy_values The editor's taxonomy choices (`value`, `label`).
	 *
	 * @return array{eligible_taxonomies: string[], large_branches: object}
	 */
	private static function contextual_config( array $taxonomy_values ) {
		$eligible = array();
		$warnings = array();
		if ( class_exists( 'XFacets_Facet_Context' ) ) {
			foreach ( $taxonomy_values as $item ) {
				$taxonomy = (string) $item['value'];
				if ( ! XFacets_Facet_Context::is_eligible_taxonomy( $taxonomy ) ) {
					continue;
				}
				$eligible[] = $taxonomy;
				$largest    = self::largest_branch( $taxonomy );
				if ( null !== $largest && $largest['count'] > self::LARGE_BRANCH_DESCENDANTS ) {
					$warnings[ $taxonomy ] = sprintf(
						/* translators: 1: term name, 2: number of terms below it. */
						_n(
							'Some terms of this taxonomy have large branches, such as “%1$s” with %2$d subterm. When a page pins such a term, its search may exceed the managed search limits and is then served by WordPress, which is slower.',
							'Some terms of this taxonomy have large branches, such as “%1$s” with %2$d subterms. When a page pins such a term, its search may exceed the managed search limits and is then served by WordPress, which is slower.',
							$largest['count'],
							'xfacets'
						),
						$largest['name'],
						$largest['count']
					);
				}
			}
		}

		return array(
			'eligible_taxonomies' => $eligible,
			'large_branches'      => (object) $warnings,
		);
	}

	/**
	 * The term of a taxonomy with the most descendants, from one `id=>parent` read of every term.
	 *
	 * @param string $taxonomy Taxonomy name.
	 *
	 * @return array{name: string, count: int}|null Null when the taxonomy has no terms.
	 */
	private static function largest_branch( $taxonomy ) {
		$parents = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'id=>parent',
				'lang'       => '',
			)
		);
		if ( ! is_array( $parents ) || array() === $parents ) {
			return null;
		}

		$counts = self::descendant_counts( $parents );
		arsort( $counts );
		$term_id = (int) array_key_first( $counts );
		$term    = get_term( $term_id, $taxonomy );

		return array(
			'name'  => $term instanceof WP_Term ? $term->name : (string) $term_id,
			'count' => (int) $counts[ $term_id ],
		);
	}

	/**
	 * Number of descendants of every term, from a term ID => parent ID map. A corrupt hierarchy
	 * with a cycle never loops: each term is counted under each ancestor at most once.
	 *
	 * @param array<int, int> $parents Term ID => parent term ID.
	 *
	 * @return array<int, int> Term ID => number of descendants.
	 */
	public static function descendant_counts( array $parents ) {
		$counts = array_fill_keys( array_map( 'intval', array_keys( $parents ) ), 0 );
		foreach ( array_keys( $counts ) as $term_id ) {
			$seen   = array( $term_id => true );
			$parent = (int) ( $parents[ $term_id ] ?? 0 );
			while ( $parent > 0 && isset( $counts[ $parent ] ) && ! isset( $seen[ $parent ] ) ) {
				++$counts[ $parent ];
				$seen[ $parent ] = true;
				$parent          = (int) ( $parents[ $parent ] ?? 0 );
			}
		}

		return $counts;
	}

	/**
	 * Requests of a form whose final managed search request exceeded the managed limits and that
	 * were served by WordPress (`query_budget`), as the editor's notice shows them, with a
	 * plain-text diagnostic for support. Empty when nothing was recorded or the log is
	 * unavailable.
	 *
	 * @param int $form_id Filter form ID.
	 *
	 * @return array{entries: array, diagnostic: string}
	 */
	public static function query_budget_state( $form_id ) {
		$state = array(
			'entries'    => array(),
			'diagnostic' => '',
		);
		if ( (int) $form_id <= 0 || ! class_exists( 'XFacets_Query_Budget_Log' ) ) {
			return $state;
		}
		$entries = XFacets_Query_Budget_Log::entries_for_form( (int) $form_id );
		if ( array() === $entries ) {
			return $state;
		}

		$facets      = self::form_facets( (int) $form_id );
		$form        = xfacets_get_filter_form( (int) $form_id );
		$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$lines       = array(
			'XFacets query_budget diagnostic',
			'Form: ' . (int) $form_id . ' (' . (string) $form->get_name() . ')',
			'XFacets: ' . XFacets_VERSION . ', WordPress: ' . get_bloginfo( 'version' ) . ', WooCommerce: ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : 'n/a' ),
		);

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$facet_id = (int) ( $entry['facet_id'] ?? 0 );
			$facet    = $facets[ $facet_id ] ?? null;
			$label    = $facet instanceof XFacets_Facet ? (string) $facet->get_title( 'edit' ) : sprintf(
				/* translators: %d: facet ID. */
				__( 'Deleted facet #%d', 'xfacets' ),
				$facet_id
			);
			$pin_term = (string) ( $entry['pin_term'] ?? '' );
			$term     = $facet instanceof XFacets_Facet && '' !== $pin_term ? get_term_by( 'slug', $pin_term, (string) $facet->get_source_value() ) : false;
			$count    = (int) ( $entry['count'] ?? 0 );
			$last     = (int) ( $entry['last_seen'] ?? 0 );
			$first    = (int) ( $entry['first_seen'] ?? 0 );

			$state['entries'][] = array(
				'facet_id' => $facet_id,
				'pin_term' => $pin_term,
				'count'    => $count,
				'message'  => sprintf(
					/* translators: 1: facet title, 2: term name, 3: number of requests, 4: date and time of the last one. */
					_n(
						'“%1$s” on the term “%2$s” exceeded the managed search limits %3$d time (last: %4$s) and was served by WordPress.',
						'“%1$s” on the term “%2$s” exceeded the managed search limits %3$d times (last: %4$s) and was served by WordPress.',
						$count,
						'xfacets'
					),
					$label,
					$term instanceof WP_Term ? $term->name : $pin_term,
					$count,
					$last > 0 ? wp_date( $date_format, $last ) : '—'
				),
			);

			$lines[] = '';
			$lines[] = 'Facet: ' . $facet_id . ' (' . $label . ')';
			$lines[] = 'Pin term: ' . $pin_term;
			$lines[] = 'Count: ' . $count;
			$lines[] = 'First seen: ' . ( $first > 0 ? gmdate( 'c', $first ) : 'n/a' );
			$lines[] = 'Last seen: ' . ( $last > 0 ? gmdate( 'c', $last ) : 'n/a' );
			foreach ( array( 'nodes', 'bytes', 'aggregations', 'depth' ) as $key ) {
				$lines[] = ucfirst( $key ) . ': ' . (int) ( $entry['metrics'][ $key ] ?? 0 ) . ' / limit ' . (int) ( $entry['limits'][ $key ] ?? 0 );
			}
		}

		$state['diagnostic'] = implode( "\n", $lines );

		return $state;
	}

	/**
	 * Handle the `xfacets-filter-forms-clear-query-budget` AJAX action: forget the recorded
	 * `query_budget` requests of the site's Filters once the admin has dealt with them.
	 *
	 * @return void
	 */
	public static function ajax_clear_query_budget() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-filter-forms-edit' ) ) {
			wp_send_json_error(
				array(
					'err'           => true,
					'error_message' => __( 'Invalid security. Please reload the page and try again.', 'xfacets' ),
				),
				403
			);
		}

		$raw_form_id = isset( $_POST['form_id'] ) && is_string( $_POST['form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) : null;
		$filter_form = self::posted_site_form( $raw_form_id );
		if ( is_wp_error( $filter_form ) ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => $filter_form->get_error_message(),
				)
			);
		}
		if ( ! class_exists( 'XFacets_Query_Budget_Log' ) ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => __( 'Something went wrong. Please try again.', 'xfacets' ),
				)
			);
		}

		XFacets_Query_Budget_Log::clear_for_form( (int) $filter_form->get_id() );

		wp_send_json_success( array( 'err' => false ) );
	}

	/**
	 * The UI strings used by the Vue filter-form editor, keyed by their English source text and
	 * translated server-side so the app can look them up (falling back to the key).
	 *
	 * Every call below must pass a string literal to `__()`: WordPress' string extractor reads
	 * the source statically, so a `__( $var )` in a loop would leave all of these out of
	 * `languages/xfacets.pot` and make the whole screen untranslatable.
	 *
	 * @return array
	 */
	private static function get_admin_i18n() {
		return array_merge(
			XFacets_Admin_Navigation::get_free_plan_i18n(),
			require dirname( __DIR__ ) . '/i18n/admin-filter-forms.php',
			array(
				self::CONTEXT_NO_SOURCE       => self::context_resolution_message( 0 ),
				self::CONTEXT_SEVERAL_SOURCES => self::context_resolution_message( 2 ),
			)
		);
	}

	/**
	 * AJAX call to generate a slug by title for a facet
	 *
	 * @return void
	 */
	public static function ajax_generate_slug_from_title() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['action'] ) || $_POST['action'] != 'xfacets-generate-slug-from-title' || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-filter-forms-edit' ) ) {
			wp_send_json_error(
				array(
					'err'           => true,
					'error_message' => __( 'Invalid security. Please reload the page and try again.', 'xfacets' ),
				),
				403
			);
		}

		$title     = isset( $_POST['title'] ) ? sanitize_title( wp_unslash( $_POST['title'] ) ) : '';
		$post_name = wp_unique_post_slug( $title, 0, 'publish', 'xfacets_facet', 0 );

		wp_send_json_success( array( 'slug' => $post_name ) );
	}

	/**
	 * Handle the `xfacets-filter-forms-edit-facet` AJAX action: save (create or update) a
	 * single facet of the site's Filters.
	 *
	 * `filter_form_id` must name the site's Filters, and an existing facet (`facet[id]`) must
	 * already belong to them; anything else is refused and nothing is created or moved.
	 *
	 * @return void
	 */
	public static function ajax_filter_forms_edit_facet() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['action'] ) || $_POST['action'] != 'xfacets-filter-forms-edit-facet' || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-filter-forms-edit' ) ) {
			wp_send_json_error(
				array(
					'err'           => true,
					'error_message' => __( 'Invalid security. Please reload the page and try again.', 'xfacets' ),
				),
				403
			);
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Individual facet fields are strictly validated and sanitized in save_posted_facet().
		$post_facet  = isset( $_POST['facet'] ) && is_array( $_POST['facet'] ) ? wp_unslash( $_POST['facet'] ) : null;
		$raw_form_id = isset( $_POST['filter_form_id'] ) && is_string( $_POST['filter_form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['filter_form_id'] ) ) : null;
		$filter_form = self::posted_site_form( $raw_form_id );
		if ( is_wp_error( $filter_form ) ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => $filter_form->get_error_message(),
				)
			);
		}
		if ( null === $post_facet ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => self::not_site_facet()->get_error_message(),
				)
			);
		}
		if ( ! in_array( $post_facet['id'] ?? '0', array( '', '0', 0 ), true ) ) {
			$owned = self::site_facet( $post_facet['id'], $filter_form->get_id() );
			if ( is_wp_error( $owned ) ) {
				wp_send_json_success(
					array(
						'err'           => true,
						'error_message' => $owned->get_error_message(),
					)
				);
			}
		}

		$facet = self::save_posted_facet( $post_facet, $filter_form->get_id() );
		if ( is_wp_error( $facet ) ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => $facet->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'facet'            => $facet->to_admin_array(),
				'filter_form_id'   => $filter_form->get_id(),
				'context_problems' => (object) self::context_problems( (int) $filter_form->get_id() ),
			)
		);
	}

	/**
	 * Map a posted facet array (from the admin filter form editor) onto an `XFacets_Facet`
	 * and save it. Used by both `ajax_filter_forms_edit_facet()` and `import_filter_forms()`.
	 *
	 * @param array $post_facet     Raw posted facet data (id, title, slug, source, source_value, …).
	 * @param int   $filter_form_id
	 *
	 * @return XFacets_Facet|WP_Error The saved facet, or the Search field validation error with
	 *                                nothing saved.
	 */
	public static function save_posted_facet( $post_facet, $filter_form_id ) {
		$search_fields = self::canonicalize_posted_search_fields( $post_facet );
		if ( is_wp_error( $search_fields ) ) {
			return $search_fields;
		}

		$facet_id = self::posted_id( $post_facet['id'] ?? 0 );
		$facet    = xfacets_factory_create_facet( $facet_id );
		// Read before the posted values replace the stored ones: only a facet that can currently
		// serve as a contextual source can have dependents an edit would break.
		$was_source = self::is_link_source_candidate( $facet );

		$raw_slug    = isset( $post_facet['slug'] ) && is_scalar( $post_facet['slug'] ) ? (string) $post_facet['slug'] : '';
		$posted_slug = sanitize_title( $raw_slug );

		// check post slug

		$slug = wp_unique_post_slug( $posted_slug, $facet->get_id(), 'publish', 'xfacets_facet', 0 );

		$facet->set_slug( $slug );
		self::apply_posted_props( $facet, $post_facet, $filter_form_id, $search_fields );

		$context = self::apply_posted_context( $facet, $post_facet );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		if ( $was_source ) {
			$dependents = self::check_dependents( $facet );
			if ( is_wp_error( $dependents ) ) {
				return $dependents;
			}
		}

		$facet->save();

		return $facet;
	}

	/**
	 * Map the posted editor fields (everything but the slug and the contextual-children props)
	 * onto a facet, without saving it.
	 *
	 * @param XFacets_Facet $facet          Facet to fill.
	 * @param array         $post_facet     Posted facet data.
	 * @param int           $filter_form_id Form the facet belongs to.
	 * @param array|null    $search_fields  Canonical Search facet fields, or null for any other type.
	 *
	 * @return void
	 */
	public static function apply_posted_props( $facet, $post_facet, $filter_form_id, $search_fields ) {
		$title        = isset( $post_facet['title'] ) && is_scalar( $post_facet['title'] ) ? sanitize_text_field( (string) $post_facet['title'] ) : '';
		$source       = isset( $post_facet['source'] ) && is_scalar( $post_facet['source'] ) ? sanitize_key( (string) $post_facet['source'] ) : '';
		$display_type = isset( $post_facet['display_type'] ) && is_scalar( $post_facet['display_type'] ) ? sanitize_key( (string) $post_facet['display_type'] ) : '';

		$facet->set_title( $title );
		$facet->set_form_id( (int) $filter_form_id );

		// A Search facet owns its field list (validated above) and never a source value. Enforce
		// that server-side as well as in Vue; every other facet type stores no field list.
		if ( null !== $search_fields ) {
			$source       = XFacets_Enum_Facet_Source::SEARCH_FIELDS;
			$display_type = XFacets_Enum_Facet_Display_Type::SEARCH;
			$source_value = '';
		} else {
			$source_key   = strtolower( $source );
			$raw_val      = ( isset( $post_facet['source_value'] ) && is_array( $post_facet['source_value'] ) && isset( $post_facet['source_value'][ $source_key ] ) && is_scalar( $post_facet['source_value'][ $source_key ] ) )
				? (string) $post_facet['source_value'][ $source_key ]
				: '';
			$source_value = sanitize_text_field( $raw_val );
		}

		$show_when           = isset( $post_facet['show_when'] ) && is_scalar( $post_facet['show_when'] ) ? sanitize_key( (string) $post_facet['show_when'] ) : 'always';
		$show_see_more       = isset( $post_facet['show_see_more'] ) && in_array( $post_facet['show_see_more'], array( true, 1, '1', 'true' ), true );
		$raw_limit           = isset( $post_facet['limit_visible_terms'] ) && is_scalar( $post_facet['limit_visible_terms'] ) ? trim( sanitize_text_field( (string) $post_facet['limit_visible_terms'] ) ) : '';
		$limit_visible_terms = ( '' !== $raw_limit && false !== filter_var( $raw_limit, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) )
			? absint( $raw_limit )
			: null;
		$value_layout        = ( isset( $post_facet['value_layout'] ) && 'buttons' === $post_facet['value_layout'] ) ? 'buttons' : '';
		$enable_exclude      = isset( $post_facet['enable_exclude'] ) && ( true === $post_facet['enable_exclude'] || 1 === $post_facet['enable_exclude'] || ( is_string( $post_facet['enable_exclude'] ) && in_array( strtolower( trim( sanitize_text_field( $post_facet['enable_exclude'] ) ) ), array( '1', 'true', 'yes', 'on' ), true ) ) );
		$use_swatches        = isset( $post_facet['use_swatches'] ) && ( true === $post_facet['use_swatches'] || 1 === $post_facet['use_swatches'] || ( is_string( $post_facet['use_swatches'] ) && in_array( strtolower( trim( sanitize_text_field( $post_facet['use_swatches'] ) ) ), array( '1', 'true', 'yes', 'on' ), true ) ) );

		$facet->set_source( $source );
		$facet->set_source_value( $source_value );
		$facet->set_search_fields( $search_fields ?? array() );
		$facet->set_display_type( $display_type );
		$facet->set_type( xfacets_map_display_type_to_ui_facet_type( $display_type ) );
		$facet->set_show_when( '' !== $show_when ? $show_when : 'always' );
		$facet->set_show_see_more( $show_see_more );
		$facet->set_limit_visible_terms( $limit_visible_terms );
		// The layout first: buttons show text labels only, so a facet stored with buttons never
		// stores the exclusion or swatch opt-in as on, even when a file or request posts both. Only
		// a facet that supports buttons stores them; older files without the key import as a list.
		$facet->set_value_layout( $facet->supports_value_layout() ? $value_layout : '' );
		$buttons = $facet->is_button_layout();
		// After the type is known: a facet that cannot offer exclusion never stores it as on, so a
		// later display-type change cannot resurrect it. Files exported before the option existed
		// carry no key and import with it off.
		$facet->set_enable_exclude( $facet->supports_value_exclusion() && ! $buttons ? $enable_exclude : false );
		// The same rule for swatches: only a checkbox or radio list over a product attribute or a
		// meta field stores the opt-in; older files without the key import with it off. Turning it
		// off never touches the shared swatch library.
		$facet->set_use_swatches( $facet->supports_swatches() && ! $buttons ? $use_swatches : false );

		// Only when the caller states one. `jsonSerialize()` exports `order`, so an import used to
		// drop it here and bring every facet back at 0 — the admin then had to redo the whole
		// drag order by hand. The facet editor's payload carries the facet's current order, so
		// reading it is also correct for a plain edit; a caller that omits it keeps what is stored
		// rather than being silently sent to the top of the list.
		if ( isset( $post_facet['order'] ) && is_scalar( $post_facet['order'] ) ) {
			$facet->set_order( (int) $post_facet['order'] );
		}
	}

	/**
	 * Apply the posted contextual-children props (XFT-213) after every other prop is known.
	 *
	 * - Include descendants is stored on only where it applies (a hidden, unlinked taxonomy facet
	 *   over an eligible hierarchical taxonomy); anywhere else it is stored off, like the other
	 *   opt-ins.
	 * - A link on a facet that cannot carry one (not an always-displayed taxonomy checkbox or
	 *   radio list over an eligible taxonomy) is stored as 0.
	 * - A link the facet could carry but whose target breaks a rule is refused with nothing saved.
	 *
	 * The editor posts the `context_subterms` flag ("Show subterms of the context term") instead of
	 * an ID: the source is then resolved here from the form's stored facets, and any posted ID is
	 * ignored. The JSON import posts no flag and keeps the ID path.
	 *
	 * Files and requests without the keys keep the defaults: off and unlinked.
	 *
	 * @param XFacets_Facet $facet      Facet with every other posted prop applied.
	 * @param array         $post_facet Posted facet data.
	 *
	 * @return true|WP_Error
	 */
	private static function apply_posted_context( $facet, $post_facet ) {
		if ( ! $facet instanceof XFacets_Facet ) {
			return true;
		}

		$link = self::posted_id( $post_facet['context_source_facet'] ?? 0 );
		$facet->set_include_descendants( false );
		$facet->set_context_source_facet( 0 );
		if ( ! class_exists( 'XFacets_Facet_Context' ) ) {
			return true;
		}

		if ( array_key_exists( 'context_subterms', $post_facet ) ) {
			$link = 0;
			if ( in_array( $post_facet['context_subterms'], array( true, 1, '1', 'true' ), true ) ) {
				$link = self::resolve_context_source( $facet );
				if ( is_wp_error( $link ) ) {
					return $link;
				}
			}
		}

		if ( $link > 0 ) {
			$facet->set_context_source_facet( $link );
			$problem = XFacets_Facet_Context::link_problem( $facet, self::find_facet( $link ) );
			if ( in_array( $problem, array( 'unsupported_facet', 'not_hierarchical' ), true ) ) {
				$facet->set_context_source_facet( 0 );
			} elseif ( '' !== $problem ) {
				return new WP_Error(
					'xfacets_facet_context_' . $problem,
					sprintf(
						/* translators: %s: why the link is invalid. */
						__( 'This facet cannot show the children of the chosen facet’s term: %s Nothing was changed.', 'xfacets' ),
						self::context_problem_message( $problem )
					)
				);
			}
		}

		if ( 0 === (int) $facet->get_context_source_facet() && ! empty( $post_facet['include_descendants'] ) ) {
			$facet->set_include_descendants( $post_facet['include_descendants'] );
			if ( ! XFacets_Facet_Context::is_descendant_pin( $facet ) ) {
				$facet->set_include_descendants( false );
			}
		}

		return true;
	}

	/**
	 * The one facet of the form that can give this facet its context term: hidden, on the same
	 * hierarchical taxonomy, not linked itself and not the facet itself — every
	 * `XFacets_Facet_Context::link_problem()` rule. Re-run on every editor save, so a dependent
	 * whose source was deleted picks up a new pin when saved again.
	 *
	 * @param XFacets_Facet $facet Facet with every other posted prop applied; left unlinked.
	 *
	 * @return int|WP_Error The source ID; 0 when the facet cannot carry a link at all (stored
	 *                      unlinked, like a posted ID); an error for no source or several.
	 */
	private static function resolve_context_source( XFacets_Facet $facet ) {
		if ( in_array( XFacets_Facet_Context::link_problem( $facet, null ), array( 'unsupported_facet', 'not_hierarchical' ), true ) ) {
			return 0;
		}

		$sources = array();
		foreach ( self::form_facets( (int) $facet->get_form_id() ) as $candidate ) {
			if ( ! $candidate instanceof XFacets_Facet || (int) $candidate->get_id() <= 0 ) {
				continue;
			}
			$facet->set_context_source_facet( (int) $candidate->get_id() );
			if ( '' === XFacets_Facet_Context::link_problem( $facet, $candidate ) ) {
				$sources[] = (int) $candidate->get_id();
			}
		}
		$facet->set_context_source_facet( 0 );

		if ( 1 === count( $sources ) ) {
			return $sources[0];
		}

		return new WP_Error(
			$sources ? 'xfacets_facet_context_several_sources' : 'xfacets_facet_context_no_source',
			self::context_resolution_message( count( $sources ) ) . ' ' . __( 'Nothing was changed.', 'xfacets' )
		);
	}

	/**
	 * Why "Show subterms of the context term" cannot be saved, for the save error and the editor.
	 *
	 * @param int $count How many facets could be the source: 0 or several.
	 *
	 * @return string
	 */
	private static function context_resolution_message( $count ) {
		return 0 === (int) $count
			? __( 'No hidden facet on this taxonomy provides the context term. Add a facet on the same taxonomy with Display this filter: Never first (for example the category of the current page), or turn this option off.', 'xfacets' )
			: __( 'Several hidden facets on this taxonomy could provide the context term. Keep only one hidden facet on this taxonomy, or turn this option off.', 'xfacets' );
	}

	/**
	 * Whether a stored facet could currently be the source of a contextual facet: an existing,
	 * hidden, unlinked taxonomy facet. Facets linked to anything else are already inert.
	 *
	 * @param mixed $facet Facet as stored.
	 *
	 * @return bool
	 */
	private static function is_link_source_candidate( $facet ) {
		return $facet instanceof XFacets_Facet
			&& class_exists( 'XFacets_Facet_Context' )
			&& (int) $facet->get_id() > 0
			&& XFacets_Enum_Facet_Source::TAXONOMY === $facet->get_source()
			&& 'hidden' === $facet->get_show_when()
			&& 0 === (int) $facet->get_context_source_facet();
	}

	/**
	 * Refuse an edit of a source facet that would break the link of a facet showing its term's
	 * children: a different taxonomy or source, a displayed facet, or a link of its own. Deleting
	 * the source stays allowed; its dependents then become inert and the editor says so.
	 *
	 * @param XFacets_Facet $facet The edited source, not yet saved.
	 *
	 * @return true|WP_Error
	 */
	private static function check_dependents( XFacets_Facet $facet ) {
		foreach ( self::form_facets( (int) $facet->get_form_id() ) as $dependent ) {
			if ( ! $dependent instanceof XFacets_Facet
				|| (int) $dependent->get_id() === (int) $facet->get_id()
				|| (int) $dependent->get_context_source_facet() !== (int) $facet->get_id() ) {
				continue;
			}
			$problem = XFacets_Facet_Context::link_problem( $dependent, $facet );
			if ( in_array( $problem, array( 'other_form', 'chained_source', 'taxonomy_mismatch', 'source_not_hidden' ), true ) ) {
				return new WP_Error(
					'xfacets_facet_context_dependent',
					sprintf(
						/* translators: %s: title of the facet that shows the children of this facet's term. */
						__( '“%1$s” shows the children of the term selected in this facet. Keep this facet hidden, on the same taxonomy and not linked to another facet, or unlink “%1$s” first. Nothing was changed.', 'xfacets' ),
						(string) $dependent->get_title( 'edit' )
					)
				);
			}
		}

		return true;
	}

	/**
	 * Why each linked facet of a form cannot resolve its context, for the editor's notice.
	 *
	 * @param int $form_id Filter form ID.
	 *
	 * @return array<int, array{reason: string, message: string}> Keyed by facet ID; empty when
	 *                                                             every link is valid.
	 */
	public static function context_problems( $form_id ) {
		if ( ! class_exists( 'XFacets_Facet_Context' ) || (int) $form_id <= 0 ) {
			return array();
		}

		$facets   = self::form_facets( (int) $form_id );
		$problems = array();
		foreach ( $facets as $facet ) {
			if ( ! $facet instanceof XFacets_Facet || (int) $facet->get_context_source_facet() <= 0 ) {
				continue;
			}
			$link    = (int) $facet->get_context_source_facet();
			$source  = $facets[ $link ] ?? self::find_facet( $link );
			$problem = XFacets_Facet_Context::link_problem( $facet, $source );
			if ( '' !== $problem ) {
				$problems[ (int) $facet->get_id() ] = array(
					'reason'  => $problem,
					'message' => sprintf(
						/* translators: 1: facet title, 2: why its link is invalid. */
						__( '“%1$s” shows no values: %2$s', 'xfacets' ),
						(string) $facet->get_title( 'edit' ),
						self::context_problem_message( $problem )
					),
				);
			}
		}

		return $problems;
	}

	/**
	 * Explain a `XFacets_Facet_Context::link_problem()` reason.
	 *
	 * @param string $problem Reason code.
	 *
	 * @return string
	 */
	public static function context_problem_message( $problem ) {
		switch ( $problem ) {
			case 'unsupported_facet':
				return __( 'Only a checkbox or radio list over a taxonomy, displayed always, can show the children of another facet’s term.', 'xfacets' );
			case 'not_hierarchical':
				return __( 'Its taxonomy is not hierarchical, is not supported, or does not exist on this site.', 'xfacets' );
			case 'missing_source':
				return __( 'The facet it is linked to no longer exists.', 'xfacets' );
			case 'self_reference':
				return __( 'A facet cannot be linked to itself.', 'xfacets' );
			case 'other_form':
				return __( 'The facet it is linked to belongs to other Filters.', 'xfacets' );
			case 'chained_source':
				return __( 'The facet it is linked to is itself linked to another facet.', 'xfacets' );
			case 'taxonomy_mismatch':
				return __( 'The facet it is linked to uses a different taxonomy.', 'xfacets' );
			case 'source_not_hidden':
				return __( 'The facet it is linked to must not be displayed (Display this filter: Never).', 'xfacets' );
		}

		return __( 'The link is invalid.', 'xfacets' );
	}

	/**
	 * The facets of a form, keyed by ID.
	 *
	 * @param int $form_id Filter form ID.
	 *
	 * @return XFacets_Facet[]
	 */
	private static function form_facets( $form_id ) {
		if ( $form_id <= 0 ) {
			return array();
		}
		$facets = xfacets_get_filter_form( $form_id )->get_facets();

		return is_array( $facets ) ? $facets : array();
	}

	/**
	 * A stored facet by ID, or null when there is none.
	 *
	 * @param int $id Facet ID.
	 *
	 * @return XFacets_Facet|null
	 */
	private static function find_facet( $id ) {
		if ( (int) $id <= 0 ) {
			return null;
		}
		try {
			$facet = xfacets_factory_create_facet( (int) $id );
		} catch ( Exception $error ) {
			return null;
		}

		return $facet instanceof XFacets_Facet && (int) $facet->get_id() === (int) $id ? $facet : null;
	}

	/**
	 * A posted or imported facet ID: a positive integer, or 0 for anything else.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return int
	 */
	public static function posted_id( $value ) {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,18}$/D', trim( $value ) ) ) {
			return (int) trim( $value );
		}

		return 0;
	}

	/**
	 * Validate the field list of a posted Search facet through the shared Search Bar validation.
	 *
	 * @param array $post_facet Posted facet data.
	 * @return array|WP_Error|null Canonical rows for a Search facet, null for any other facet type.
	 */
	public static function canonicalize_posted_search_fields( $post_facet ) {
		$source       = isset( $post_facet['source'] ) && is_scalar( $post_facet['source'] ) ? sanitize_key( (string) $post_facet['source'] ) : '';
		$display_type = isset( $post_facet['display_type'] ) && is_scalar( $post_facet['display_type'] ) ? sanitize_key( (string) $post_facet['display_type'] ) : '';
		if ( XFacets_Enum_Facet_Source::SEARCH_FIELDS !== $source && XFacets_Enum_Facet_Display_Type::SEARCH !== $display_type ) {
			return null;
		}

		$fields = $post_facet['search_fields'] ?? null;

		return ( new XFacets_Search_Config_Repository() )->canonicalize_fields( $fields );
	}

	/**
	 * Admin/export representation of facets, keeping their keys.
	 *
	 * @param XFacets_Facet[] $facets Facets.
	 * @return array
	 */
	public static function facets_to_admin_arrays( $facets ) {
		return array_map(
			static function ( $facet ) {
				return $facet->to_admin_array();
			},
			$facets
		);
	}

	/**
	 * Handle the `xfacets-edit-filter-form` AJAX action: save the name and settings of the
	 * site's Filters (not their facets). `filter_form[id]` must name the Filters; nothing else is
	 * saved and no form is created.
	 *
	 * @return void
	 */
	public static function ajax_edit_filter_form() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-filter-forms-edit' ) ) {
			wp_send_json_error(
				array(
					'err'           => true,
					'error_message' => __( 'Invalid security. Please reload the page and try again.', 'xfacets' ),
				),
				403
			);
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Individual filter_form fields are strictly sanitized below.
		$post_filter_form = isset( $_POST['filter_form'] ) && is_array( $_POST['filter_form'] ) ? wp_unslash( $_POST['filter_form'] ) : array();

		$filter_form = self::posted_site_form( $post_filter_form['id'] ?? null );
		if ( is_wp_error( $filter_form ) ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => $filter_form->get_error_message(),
				)
			);
		}
		$sanitized_name = isset( $post_filter_form['name'] ) && is_scalar( $post_filter_form['name'] )
			? sanitize_text_field( (string) $post_filter_form['name'] )
			: '';
		$filter_form->set_name( $sanitized_name );

		$display_filter_collapse = isset( $post_filter_form['display_filter_collapse'] ) && is_scalar( $post_filter_form['display_filter_collapse'] )
			? sanitize_text_field( (string) $post_filter_form['display_filter_collapse'] )
			: '';
		$form_settings           = array(
			'display_filter_collapse' => $display_filter_collapse,
		);

		$filter_form->set_settings( $form_settings );
		$filter_form->save();

		wp_send_json_success(
			array(
				'filter_form' => array(
					'id'                      => $filter_form->get_id(),
					'name'                    => $sanitized_name,
					'display_filter_collapse' => $display_filter_collapse,
				),
			)
		);
	}

	/**
	 * Handle the `xfacets-filter-forms-delete-facet` AJAX action: permanently delete a facet of
	 * the site's Filters. A facet of another form, or no facet at all, is refused.
	 *
	 * @return void
	 */
	public static function ajax_filter_forms_delete_facet() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-filter-forms-edit' ) ) {
			wp_send_json_error(
				array(
					'err'           => true,
					'error_message' => __( 'Invalid security. Please reload the page and try again.', 'xfacets' ),
				),
				403
			);
		}

		$form_id      = xfacets_get_site_filter_form_id();
		$raw_facet_id = isset( $_POST['facet_id'] ) && is_scalar( $_POST['facet_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['facet_id'] ) ) : null;
		$facet        = 0 === $form_id ? self::not_site_form() : self::site_facet( $raw_facet_id, $form_id );
		if ( is_wp_error( $facet ) ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => $facet->get_error_message(),
				)
			);
		}

		$facet_id = $facet->get_id();

		$facet->delete( true );

		// Deleting a source facet is allowed: the facets linked to it become inert, and the
		// editor lists them from `context_problems`.
		wp_send_json_success(
			array(
				'err'              => false,
				'id'               => $facet_id,
				'context_problems' => (object) self::context_problems( $form_id ),
			)
		);
	}

	/**
	 * Handle the `xfacets_update_facets_order` AJAX action (drag-and-drop reordering in the
	 * filter form editor): persist each facet's new `order` value.
	 *
	 * @return void
	 */
	public static function ajax_update_facets_order() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets' ) ) {
			wp_send_json_error(
				array(
					'err'           => true,
					'error_message' => __( 'Invalid security. Please reload the page and try again.', 'xfacets' ),
				),
				403
			);
		}

		// The named form must be the site's Filters, and the list exactly their facets; nothing
		// is coerced.
		$raw_form_id = isset( $_POST['form_id'] ) && is_string( $_POST['form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) : null;
		$filter_form = self::posted_site_form( $raw_form_id );
		if ( is_wp_error( $filter_form ) ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => $filter_form->get_error_message(),
				)
			);
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- xfacets_save_facets_order() strictly validates every facet ID against the form.
		$raw_order = isset( $_POST['facets_order'] ) ? wp_unslash( $_POST['facets_order'] ) : null;
		$saved     = xfacets_save_facets_order( $raw_order, (int) $filter_form->get_id() );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_success(
				array(
					'err'           => true,
					'error_message' => $saved->get_error_message(),
				)
			);
		}

		wp_send_json_success( array( 'error' => false ) );
	}

	/**
	 * The site's Filters, when a posted form ID names exactly them.
	 *
	 * @param mixed $posted Posted form ID.
	 * @return XFacets_Filter_Form|WP_Error
	 */
	private static function posted_site_form( $posted ) {
		$form_id = xfacets_get_site_filter_form_id();
		$posted  = is_string( $posted ) ? trim( wp_unslash( $posted ) ) : $posted;
		if ( 0 === $form_id || ! is_string( $posted ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $posted ) || (int) $posted !== $form_id ) {
			return self::not_site_form();
		}

		return xfacets_get_filter_form( $form_id );
	}

	/**
	 * An existing facet of the site's Filters, read by a posted facet ID.
	 *
	 * @param mixed $posted  Posted facet ID.
	 * @param int   $form_id The site's Filters.
	 * @return XFacets_Facet|WP_Error
	 */
	private static function site_facet( $posted, $form_id ) {
		$posted = is_int( $posted ) ? (string) $posted : $posted;
		$posted = is_string( $posted ) ? trim( wp_unslash( $posted ) ) : $posted;
		if ( ! is_string( $posted ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $posted ) ) {
			return self::not_site_facet();
		}
		try {
			$facet = new XFacets_Facet( (int) $posted );
		} catch ( Exception $error ) {
			return self::not_site_facet();
		}

		return $facet->get_id() && (int) $facet->get_form_id() === (int) $form_id ? $facet : self::not_site_facet();
	}

	private static function not_site_form() {
		return new WP_Error( 'xfacets_filter_form_not_site', __( 'These are not the Filters of this site. Reload the page and try again. Nothing was changed.', 'xfacets' ) );
	}

	private static function not_site_facet() {
		return new WP_Error( 'xfacets_facet_not_site', __( 'This facet does not belong to the Filters of this site. Reload the page and try again. Nothing was changed.', 'xfacets' ) );
	}

	/**
	 * Handle the `xfacets-map-facet-source-to-display-type` AJAX action: get the display
	 * types allowed for a given source/source_value combination, so the facet editor can
	 * restrict its "Display type" dropdown as the user changes the source.
	 *
	 * @return void
	 */
	public static function ajax_map_facet_source_to_display_type() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-filter-forms-edit' ) ) {
			wp_send_json_error(
				array(
					'err'           => true,
					'error_message' => __( 'Invalid security. Please reload the page and try again.', 'xfacets' ),
				),
				403
			);
		}

		$source       = isset( $_POST['source'] ) ? sanitize_text_field( wp_unslash( $_POST['source'] ) ) : '';
		$source_value = isset( $_POST['source_value'] ) ? sanitize_text_field( wp_unslash( $_POST['source_value'] ) ) : '';
		$types        = xfacets_map_facet_source_to_display_type( $source, $source_value );

		wp_send_json_success( array( 'types' => $types ) );
	}
}

XFacets_Admin_Filter_Forms::init();

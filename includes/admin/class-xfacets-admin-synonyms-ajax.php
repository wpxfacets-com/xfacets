<?php
/**
 * Synonyms AJAX handlers for the Elastic Server admin screen.
 *
 * @package XFacets/Admin
 */

use XFacets\Datastores\XFacets_Synonym_Datastore;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the administrator AJAX endpoints and payload helpers for managing,
 * importing, exporting, and deploying Elasticsearch synonym rules.
 */
class XFacets_Admin_Synonyms_Ajax {

	/**
	 * Register the Synonyms AJAX hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_ajax_xfacets_list_synonyms', array( __CLASS__, 'ajax_list_synonyms' ) );
		add_action( 'wp_ajax_xfacets_save_synonym', array( __CLASS__, 'ajax_save_synonym' ) );
		add_action( 'wp_ajax_xfacets_delete_synonyms', array( __CLASS__, 'ajax_delete_synonyms' ) );
		add_action( 'wp_ajax_xfacets_toggle_synonyms', array( __CLASS__, 'ajax_toggle_synonyms' ) );
		add_action( 'wp_ajax_xfacets_deploy_synonyms', array( __CLASS__, 'ajax_deploy_synonyms' ) );
		add_action( 'wp_ajax_xfacets_import_synonyms', array( __CLASS__, 'ajax_import_synonyms' ) );
		add_action( 'wp_ajax_xfacets_export_synonyms', array( __CLASS__, 'ajax_export_synonyms' ) );
	}

	/**
	 * One page of rules.
	 *
	 * Operations are granular rather than snapshot-based because the browser only ever holds a
	 * page: it has nothing to post a full set back from.
	 *
	 * @return void
	 */
	public static function ajax_list_synonyms() {
		XFacets_Admin_Elastic_Server::verify_ajax_request();

		wp_send_json_success( self::get_synonyms_payload( self::read_list_args(), self::requested_synonym_store() ) );
	}

	/**
	 * Create or update a single rule.
	 *
	 * @return void
	 */
	public static function ajax_save_synonym() {
		XFacets_Admin_Elastic_Server::verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; decode_submitted_json() unslashes and validates JSON structure.
		$rule = XFacets_Admin_Elastic_Server::decode_submitted_json( $_POST['rule'] ?? null, 'synonym' );
		if ( is_wp_error( $rule ) ) {
			XFacets_Admin_Elastic_Server::send_fields_error( $rule );
		}

		$store = self::requested_synonym_store();
		$id    = isset( $rule['id'] ) ? (int) $rule['id'] : 0;
		$saved = $id > 0 ? $store->update( $id, $rule ) : $store->insert( $rule );

		if ( is_wp_error( $saved ) ) {
			XFacets_Admin_Elastic_Server::send_fields_error( $saved );
		}

		wp_send_json_success(
			array_merge( array( 'rule' => $saved ), self::get_synonyms_payload( self::read_list_args(), $store ) )
		);
	}

	/**
	 * Delete rules in bulk.
	 *
	 * @return void
	 */
	public static function ajax_delete_synonyms() {
		XFacets_Admin_Elastic_Server::verify_ajax_request();

		$store   = self::requested_synonym_store();
		$removed = $store->delete( self::read_submitted_ids() );
		if ( is_wp_error( $removed ) ) {
			XFacets_Admin_Elastic_Server::send_fields_error( $removed );
		}

		wp_send_json_success(
			array_merge( array( 'removed' => $removed ), self::get_synonyms_payload( self::read_list_args(), $store ) )
		);
	}

	/**
	 * Enable or disable rules in bulk.
	 *
	 * @return void
	 */
	public static function ajax_toggle_synonyms() {
		XFacets_Admin_Elastic_Server::verify_ajax_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$enabled_raw = isset( $_POST['enabled'] ) && is_scalar( $_POST['enabled'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['enabled'] ) ) : '';
		$enabled     = '' !== $enabled_raw && '0' !== $enabled_raw && 'false' !== $enabled_raw;
		$store       = self::requested_synonym_store();
		$changed     = $store->set_enabled( self::read_submitted_ids(), $enabled );
		if ( is_wp_error( $changed ) ) {
			XFacets_Admin_Elastic_Server::send_fields_error( $changed );
		}

		wp_send_json_success(
			array_merge( array( 'changed' => $changed ), self::get_synonyms_payload( self::read_list_args(), $store ) )
		);
	}

	/**
	 * Push the active rule set to Elasticsearch.
	 *
	 * @return void
	 */
	public static function ajax_deploy_synonyms() {
		XFacets_Admin_Elastic_Server::verify_ajax_request();

		$store    = self::requested_synonym_store();
		$deployer = new XFacets_Synonym_Deployer( $store );
		$result   = $deployer->deploy();

		if ( is_wp_error( $result ) ) {
			// The payload still ships, so the UI can show the error banner without a reload and
			// without losing the list it already has.
			wp_send_json_error(
				array_merge(
					array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
					),
					self::get_synonyms_payload( self::read_list_args(), $store )
				),
				502
			);
		}

		wp_send_json_success( self::get_synonyms_payload( self::read_list_args(), $store ) );
	}

	/**
	 * Validate an uploaded CSV and replace the rule set with the merged result.
	 *
	 * @return void
	 */
	public static function ajax_import_synonyms() {
		XFacets_Admin_Elastic_Server::verify_ajax_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; tmp_name is a server-generated upload path validated by is_uploaded_file().
		if ( empty( $_FILES['file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
			XFacets_Admin_Elastic_Server::send_fields_error( new WP_Error( 'missing_csv', __( 'No file was uploaded.', 'xfacets' ) ) );
		}

		if ( ! empty( $_FILES['file']['error'] ) ) {
			XFacets_Admin_Elastic_Server::send_fields_error( new WP_Error( 'upload_failed', __( 'The file could not be uploaded.', 'xfacets' ) ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local uploaded temp CSV file, not a remote URL.
		$contents = file_get_contents( $_FILES['file']['tmp_name'] );
		if ( false === $contents ) {
			XFacets_Admin_Elastic_Server::send_fields_error( new WP_Error( 'unreadable_csv', __( 'The uploaded file could not be read.', 'xfacets' ) ) );
		}

		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'merge';
		// phpcs:enable
		$store    = self::requested_synonym_store();
		$importer = new XFacets_Synonym_CSV( $store );

		$summary = $importer->import( $contents, $mode );
		if ( is_wp_error( $summary ) ) {
			XFacets_Admin_Elastic_Server::send_fields_error( $summary );
		}

		wp_send_json_success(
			array_merge(
				array( 'summary' => $summary ),
				self::get_synonyms_payload( self::read_list_args(), $store )
			)
		);
	}

	/**
	 * Stream the rule set as a CSV download.
	 *
	 * @return void
	 */
	public static function ajax_export_synonyms() {
		if (
			! current_user_can( 'manage_options' )
			|| ! isset( $_GET['_xfacets_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_xfacets_nonce'] ) ), 'xfacets' )
		) {
			wp_die( esc_html__( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ), 403 );
		}

		$exporter = new XFacets_Synonym_CSV();
		$csv      = $exporter->export();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=xfacets-synonyms-' . gmdate( 'Y-m-d' ) . '.csv' );
		header( 'Content-Length: ' . strlen( $csv ) );

		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body.
		exit;
	}

	/**
	 * Everything the Synonyms tab needs after any mutation.
	 *
	 * Overlap detection is scoped to the rules on the page: a conflict badge only has to be
	 * right for the rows currently on screen, and computing it for the whole set would undo
	 * the point of paginating.
	 *
	 * @param array                          $args  List arguments.
	 * @param XFacets_Synonym_Datastore|null $store Optional datastore instance.
	 * @return array
	 */
	public static function get_synonyms_payload( array $args, $store = null ) {
		$store = $store ?: new XFacets_Synonym_Datastore( self::default_synonym_language() );
		$page  = $store->get_page( $args );

		return array_merge(
			$page,
			array(
				'deploy'    => $store->get_deploy_state(),
				'overlaps'  => $store->find_overlaps( array_column( $page['rules'], 'id' ) ),
				'language'  => $store->language(),
				'languages' => self::synonym_languages(),
			)
		);
	}

	/**
	 * Default active catalogue language for synonym storage.
	 *
	 * @return string
	 */
	public static function default_synonym_language() {
		$language = xfacets_get_default_catalog_language();

		return is_wp_error( $language ) ? '' : $language;
	}

	/**
	 * Active catalogue language definitions sorted by language code.
	 *
	 * @return list<array{language:string,locale:string}>
	 */
	public static function synonym_languages() {
		$adapter     = xfacets_get_catalog_language_adapter();
		$definitions = is_wp_error( $adapter ) ? $adapter : xfacets_get_catalog_language_definitions( $adapter );
		if ( is_wp_error( $definitions ) ) {
			return array();
		}
		$languages = array();
		foreach ( $definitions as $definition ) {
			$language = is_array( $definition ) ? xfacets_normalize_catalog_language( $definition['language'] ?? '' ) : '';
			$locale   = is_array( $definition ) ? xfacets_normalize_catalog_locale( $definition['locale'] ?? '' ) : '';
			if ( '' !== $language && '' !== $locale ) {
				$languages[ $language ] = array(
					'language' => $language,
					'locale'   => $locale,
				);
			}
		}
		ksort( $languages, SORT_STRING );

		return array_values( $languages );
	}

	/**
	 * Rule ids submitted for a bulk action.
	 *
	 * @return array
	 */
	private static function read_submitted_ids() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by caller via verify_ajax_request().
		if ( ! isset( $_POST['ids'] ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by caller via verify_ajax_request().
		if ( is_array( $_POST['ids'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by caller; only scalar entries are cast to positive integers below.
			$raw_list = wp_unslash( $_POST['ids'] );
			return array_values(
				array_filter(
					array_map(
						static fn( $id ) => is_scalar( $id ) ? absint( $id ) : 0,
						$raw_list
					)
				)
			);
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by caller via verify_ajax_request().
		$raw_ids = sanitize_text_field( wp_unslash( (string) $_POST['ids'] ) );
		$decoded = json_decode( $raw_ids, true );
		$ids     = is_array( $decoded ) ? $decoded : explode( ',', $raw_ids );

		return array_values(
			array_filter(
				array_map(
					static fn( $id ) => is_scalar( $id ) ? absint( $id ) : 0,
					$ids
				)
			)
		);
	}

	/**
	 * List arguments echoed back by every mutating endpoint, so the UI stays on its page.
	 *
	 * @return array
	 */
	private static function read_list_args() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by caller via verify_ajax_request().
		return array(
			'search'   => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
			'type'     => isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '',
			'status'   => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '',
			'page'     => isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1,
			'per_page' => isset( $_POST['per_page'] ) ? (int) $_POST['per_page'] : XFacets_Synonym_Datastore::DEFAULT_PER_PAGE,
			'language' => isset( $_POST['language'] ) ? sanitize_key( wp_unslash( $_POST['language'] ) ) : '',
		);
		// phpcs:enable
	}

	/** Return the canonical active language requested by the admin, or fail closed. */
	private static function requested_synonym_store() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by caller via verify_ajax_request().
		$requested = isset( $_POST['language'] ) ? sanitize_text_field( wp_unslash( $_POST['language'] ) ) : self::default_synonym_language();
		$language  = xfacets_normalize_catalog_language( $requested );
		$active    = array_column( self::synonym_languages(), 'language' );
		if ( '' === $language || ! in_array( $language, $active, true ) ) {
			XFacets_Admin_Elastic_Server::send_fields_error( new WP_Error( 'invalid_synonym_language', __( 'Select an active catalogue language.', 'xfacets' ) ) );
		}

		return new XFacets_Synonym_Datastore( $language );
	}
}

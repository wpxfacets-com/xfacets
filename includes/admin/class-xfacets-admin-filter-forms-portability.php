<?php
/**
 * Filter form JSON export and import handlers.
 *
 * @package XFacets/Admin
 */

use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Exports and imports the site's Filters (including contextual facet links and
 * optional shared swatch library) as JSON files.
 */
class XFacets_Admin_Filter_Forms_Portability {

	/**
	 * Handle the "export" link (`action=xfacets-export-forms`): streams the default filter
	 * form (with its facets) as a downloadable JSON file.
	 *
	 * @return void
	 */
	public static function export_filter_forms() {
		if ( ! isset( $_GET['action'] ) || 'xfacets-export-forms' !== $_GET['action'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'xfacets-export-forms' ) ) {
			return;
		}

		$data    = array();
		$form_id = xfacets_get_site_filter_form_id();

		// Refuse rather than hand back an empty file. `xfacets_get_filter_form( 0 )` returns a
		// blank form whose `get_facets()` is empty, so an export run with no default form set
		// downloads successfully and looks like a backup — until it is imported over real data.
		if ( 0 === $form_id ) {
			wp_die(
				esc_html__( 'There is no filter form to export.', 'xfacets' ),
				esc_html__( 'XFacets export', 'xfacets' ),
				array( 'back_link' => true )
			);
		}

		$forms = array( $form_id );

		foreach ( $forms as $export_form_id ) {
			$filter_form = xfacets_get_filter_form( $export_form_id );

			$data[ $export_form_id ] = array(
				'id'     => $export_form_id,
				'name'   => $filter_form->get_name(),
				'facets' => XFacets_Admin_Filter_Forms::facets_to_admin_arrays( $filter_form->get_facets() ),
			);

			// The shared swatch library travels inside the form object, which older importers
			// ignore. An unreadable library is left out rather than exported half-way; importing
			// a file without it leaves the destination library untouched.
			$library = XFacets_Swatch_Repository::read_fresh();
			if ( ! is_wp_error( $library ) ) {
				$data[ $export_form_id ]['swatch_library'] = XFacets_Swatch_Import::export_library( $library );
			}
		}

		$filename = 'XFacets-Filter-Forms-' . gmdate( 'Y-m-d' ) . '.json';

		header( 'Pragma: public' );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
		header( 'Cache-Control: private', false );
		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/json; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download payload.
		echo wp_json_encode( $data );
		die();
	}

	/**
	 * Handle the "import" form submission (`action=xfacets-import-forms`): replaces the
	 * name and facets of the site's Filters with the ones from the uploaded JSON file
	 * (as produced by `export_filter_forms()`). Only the first form of the file is imported,
	 * always into the site's Filters, whatever ID the file names.
	 *
	 * Imported facets are always created anew: the file's facet IDs are not identities on this
	 * site, so a file can never take over a facet of another form. Without Filters (none
	 * configured, or deleted) nothing is imported and no form is created; loading any admin
	 * page restores the Filters first (`XFacets_Install::setup_default_filter_form()`).
	 *
	 * @return void
	 */
	public static function import_filter_forms() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['action'] ) || 'xfacets-import-forms' !== $_POST['action'] || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-import-forms' ) ) {
			return;
		}

		if ( ! isset( $_FILES['file']['tmp_name'] ) || ! is_string( $_FILES['file']['tmp_name'] ) || '' === $_FILES['file']['tmp_name'] ) {
			wp_die(
				esc_html__( 'No import file was uploaded. Nothing was changed.', 'xfacets' ),
				esc_html__( 'XFacets import', 'xfacets' ),
				array( 'back_link' => true )
			);
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-generated temporary upload path validated below via is_uploaded_file(); never displayed or used as a filename.
		$tmp_name     = (string) $_FILES['file']['tmp_name'];
		$file_size    = isset( $_FILES['file']['size'] ) ? absint( $_FILES['file']['size'] ) : 0;
		$upload_error = isset( $_FILES['file']['error'] ) ? (int) $_FILES['file']['error'] : UPLOAD_ERR_OK;
		$valid_upload = is_uploaded_file( $tmp_name ) || ( 'cli' === PHP_SAPI && defined( 'XFACETS_ALLOW_CLI_IMPORT_FILES' ) && true === XFACETS_ALLOW_CLI_IMPORT_FILES );
		if ( UPLOAD_ERR_OK !== $upload_error || ! $valid_upload || ! is_file( $tmp_name ) || ! is_readable( $tmp_name ) ) {
			wp_die(
				esc_html__( 'The uploaded import file could not be read. Nothing was changed.', 'xfacets' ),
				esc_html__( 'XFacets import', 'xfacets' ),
				array( 'back_link' => true )
			);
		}
		// `init` runs before `admin_init`, where missing Filters are restored: refuse rather than
		// let the save below create a form that is not the site's Filters.
		$form_id = xfacets_get_site_filter_form_id();
		if ( 0 === $form_id ) {
			wp_delete_file( $tmp_name );
			wp_die(
				esc_html__( 'There are no Filters to import into. Reload the Filters page and try again. Nothing was changed.', 'xfacets' ),
				esc_html__( 'XFacets import', 'xfacets' ),
				array( 'back_link' => true )
			);
		}
		if ( $file_size > XFacets_Admin_Filter_Forms::MAX_IMPORT_BYTES ) {
			wp_delete_file( $tmp_name );
			wp_die(
				esc_html__( 'That file is larger than the 2 MB import limit. Nothing was changed.', 'xfacets' ),
				esc_html__( 'XFacets import', 'xfacets' ),
				array( 'back_link' => true )
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local PHP uploaded temp file.
		$data = json_decode( (string) file_get_contents( $tmp_name ), true );

		$form = is_array( $data ) ? current( $data ) : false;

		// Validate the whole payload before touching anything. The facet delete below is
		// `force`, so an import that turns out to carry nothing is not a failed import — it is a
		// permanent wipe of the form the admin was trying to restore. An export taken while no
		// default form was set produces exactly such a file: `[{"id":0,"name":"","facets":[]}]`,
		// 32 bytes, valid JSON, right shape, and silently destructive.
		if ( ! is_array( $form ) || empty( $form['facets'] ) || ! is_array( $form['facets'] ) || count( array_filter( $form['facets'], 'is_array' ) ) !== count( $form['facets'] ) ) {
			wp_delete_file( $tmp_name );
			wp_die(
				esc_html__( 'That file contains no facets, so importing it would delete the ones you have. Nothing was changed.', 'xfacets' ),
				esc_html__( 'XFacets import', 'xfacets' ),
				array( 'back_link' => true )
			);
		}

		// Search facets carry their own field lists. Validate every one before the destructive
		// delete below, so a file from an older version without field lists changes nothing.
		foreach ( $form['facets'] as $facet ) {
			$fields = is_array( $facet ) ? XFacets_Admin_Filter_Forms::canonicalize_posted_search_fields( $facet ) : null;
			if ( is_wp_error( $fields ) ) {
				wp_delete_file( $tmp_name );
				wp_die(
					esc_html(
						sprintf(
							/* translators: 1: facet title, 2: validation message. */
							__( 'The Search facet “%1$s” has invalid search fields: %2$s Nothing was changed.', 'xfacets' ),
							(string) ( $facet['title'] ?? '' ),
							$fields->get_error_message()
						)
					),
					esc_html__( 'XFacets import', 'xfacets' ),
					array( 'back_link' => true )
				);
			}
		}

		// Contextual links name facets by their ID in the file. Every link must resolve to a facet
		// of the file and follow the link rules on this site before anything is changed.
		$links = self::validate_import_links( $form['facets'] );
		if ( is_wp_error( $links ) ) {
			wp_delete_file( $tmp_name );
			wp_die(
				esc_html( $links->get_error_message() ),
				esc_html__( 'XFacets import', 'xfacets' ),
				array( 'back_link' => true )
			);
		}

		// The shared swatch library is merged before the form is replaced: additive, validated as a
		// whole, written atomically, and refused on any conflict. A refusal changes nothing — the
		// facets below are deleted only after the library step succeeded or had nothing to do.
		if ( array_key_exists( 'swatch_library', $form ) ) {
			$report = self::import_swatch_library( $form['swatch_library'] );
			if ( is_wp_error( $report ) ) {
				wp_delete_file( $tmp_name );
				wp_die(
					esc_html( $report->get_error_message() ),
					esc_html__( 'XFacets import', 'xfacets' ),
					array( 'back_link' => true )
				);
			}
			XFacets_Admin_Swatches::remember_import_report( $report );
		}

		$filter_form = xfacets_get_filter_form( $form_id );

		$filter_form->set_name( isset( $form['name'] ) && is_scalar( $form['name'] ) ? sanitize_text_field( (string) $form['name'] ) : '' );
		$filter_form->save();

		foreach ( $filter_form->get_facets() as $facet ) {
			$facet->delete( true );
		}

		// Pass 1 creates every facet unlinked and maps each file ID to the facet created for it.
		// Pass 2 links facets through that map only, so a link never names a facet of this site
		// that the file did not create — whatever slug `wp_unique_post_slug()` gave it.
		$created = array();
		$linked  = array();
		foreach ( $form['facets'] as $facet ) {
			$saved = XFacets_Admin_Filter_Forms::save_posted_facet(
				array_merge(
					$facet,
					array(
						'id'                   => 0,
						'context_source_facet' => 0,
					)
				),
				$filter_form->get_id()
			);
			if ( is_wp_error( $saved ) ) {
				continue;
			}
			$file_id = XFacets_Admin_Filter_Forms::posted_id( $facet['id'] ?? 0 );
			if ( $file_id > 0 ) {
				$created[ $file_id ] = $saved;
			}
			$target = XFacets_Admin_Filter_Forms::posted_id( $facet['context_source_facet'] ?? 0 );
			if ( $target > 0 ) {
				$linked[] = array( $saved, $target );
			}
		}
		foreach ( $linked as list( $facet, $target ) ) {
			if ( isset( $created[ $target ] ) ) {
				$facet->set_context_source_facet( $created[ $target ]->get_id() );
				$facet->save();
			}
		}

		wp_delete_file( $tmp_name );
	}

	/**
	 * Check every contextual link of an import file before anything is changed: each must name
	 * exactly one facet of the file by its file ID, and the pair must follow the link rules on
	 * this site (including the taxonomy existing here and being hierarchical). Files without
	 * links, including files from before the feature, pass unchanged.
	 *
	 * @param array $facets Facets of the file.
	 * @return true|WP_Error
	 */
	private static function validate_import_links( array $facets ) {
		$has_links = false;
		foreach ( $facets as $facet ) {
			$has_links = $has_links || XFacets_Admin_Filter_Forms::posted_id( $facet['context_source_facet'] ?? 0 ) > 0;
		}
		if ( ! $has_links ) {
			return true;
		}
		if ( ! class_exists( 'XFacets_Facet_Context' ) ) {
			return new WP_Error( 'xfacets_import_context_unavailable', __( 'Linked facets cannot be imported right now. Nothing was changed.', 'xfacets' ) );
		}

		$form_id = xfacets_get_site_filter_form_id();
		$models  = array();
		$counts  = array();
		foreach ( $facets as $index => $facet ) {
			$model = new XFacets_Facet();
			XFacets_Admin_Filter_Forms::apply_posted_props( $model, $facet, $form_id, null );
			$file_id = XFacets_Admin_Filter_Forms::posted_id( $facet['id'] ?? 0 );
			$model->set_id( $file_id );
			$model->set_context_source_facet( XFacets_Admin_Filter_Forms::posted_id( $facet['context_source_facet'] ?? 0 ) );
			$models[ $index ] = $model;
			if ( $file_id > 0 ) {
				$counts[ $file_id ] = ( $counts[ $file_id ] ?? 0 ) + 1;
			}
		}

		foreach ( $models as $index => $model ) {
			$target = (int) $model->get_context_source_facet();
			if ( $target <= 0 ) {
				continue;
			}
			$title = (string) ( $facets[ $index ]['title'] ?? '' );
			if ( 1 !== ( $counts[ $target ] ?? 0 ) ) {
				return new WP_Error(
					'xfacets_import_context_unresolved',
					sprintf(
						/* translators: %s: facet title. */
						__( 'The facet “%s” is linked to a facet that is not in the file. Nothing was changed.', 'xfacets' ),
						$title
					)
				);
			}
			$source = null;
			foreach ( $models as $candidate ) {
				$source = (int) $candidate->get_id() === $target ? $candidate : $source;
			}
			$problem = XFacets_Facet_Context::link_problem( $model, $source );
			if ( '' !== $problem ) {
				return new WP_Error(
					'xfacets_import_context_' . $problem,
					sprintf(
						/* translators: 1: facet title, 2: why its link is invalid. */
						__( 'The facet “%1$s” cannot be linked as in the file: %2$s Nothing was changed.', 'xfacets' ),
						$title,
						XFacets_Admin_Filter_Forms::context_problem_message( $problem )
					)
				);
			}
		}

		return true;
	}

	/**
	 * Merge an imported swatch library into the shared one (see `XFacets_Swatch_Import`).
	 *
	 * @param mixed $data `swatch_library` from the import file.
	 * @return array|WP_Error The import counts, or why nothing was changed.
	 */
	private static function import_swatch_library( $data ) {
		$parsed = XFacets_Swatch_Import::parse( $data );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$report   = XFacets_Swatch_Import::empty_report();
		$resolved = XFacets_Swatch_Import::resolve( $parsed, $report );

		$current = XFacets_Swatch_Repository::read_fresh();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$result = XFacets_Swatch_Repository::compare_and_write(
			$current['revision'],
			static function ( array $library ) use ( $resolved, &$report ) {
				return XFacets_Swatch_Import::merge( $library, $resolved, $report );
			}
		);

		return is_wp_error( $result ) ? $result : $report;
	}
}

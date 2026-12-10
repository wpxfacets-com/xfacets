<?php
/**
 * Swatches tab of the Filter forms page.
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin endpoints and bootstrap data for the shared swatch library.
 *
 * Every endpoint is cookie-authenticated admin AJAX: it requires `manage_options` and the
 * `xfacets-swatches` nonce, reads only its named fields, validates them strictly and writes only
 * through `XFacets_Swatch_Repository::compare_and_write()`. Errors answer with a code the editor
 * acts on: `stale_revision` and `conflict` (409), validation (400), `forbidden` (403) and
 * `persistence_failed` (500); a stale or not-found answer carries the fresh library.
 */
final class XFacets_Admin_Swatches {

	const NONCE         = 'xfacets-swatches';
	const ACTION_SAVE   = 'xfacets_swatches_save';
	const ACTION_DELETE = 'xfacets_swatches_delete';
	const ACTION_VALUES = 'xfacets_swatches_values';

	/** Raw JSON accepted for one posted swatch, before decoding. */
	const MAX_POSTED_BYTES = 65536;

	/** Per-user transient holding the last import's counts until the editor shows them. */
	const IMPORT_REPORT = 'xfacets_swatch_import_';

	/**
	 * Register the AJAX actions.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_ajax_' . self::ACTION_SAVE, array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_' . self::ACTION_DELETE, array( __CLASS__, 'ajax_delete' ) );
		add_action( 'wp_ajax_' . self::ACTION_VALUES, array( __CLASS__, 'ajax_values' ) );
	}

	/**
	 * Create or update one swatch with its mappings.
	 *
	 * @return void
	 */
	public static function ajax_save() {
		self::authorize();

		$revision = self::posted_revision();
		$id       = XFacets_Swatch_Library::positive_int( self::posted_string( 'id' ) );
		$raw      = self::posted_string( 'swatch' );
		if ( null === $revision || null === $raw || strlen( $raw ) > self::MAX_POSTED_BYTES ) {
			self::fail( new WP_Error( 'xfacets_swatches_invalid', __( 'The swatch could not be read.', 'xfacets' ) ) );
		}
		$input  = json_decode( $raw, true, 8 );
		$swatch = XFacets_Swatch_Library::normalize_swatch( $input );
		if ( is_wp_error( $swatch ) ) {
			self::fail( $swatch );
		}

		$result = XFacets_Swatch_Repository::compare_and_write(
			$revision,
			static function ( array $library ) use ( $swatch, $id ) {
				return XFacets_Swatch_Library::with_swatch( $library, $swatch, $id );
			}
		);
		self::respond( $result );
	}

	/**
	 * Delete one swatch and its mappings. Terms, meta values, attachments and products stay.
	 *
	 * @return void
	 */
	public static function ajax_delete() {
		self::authorize();

		$revision = self::posted_revision();
		$id       = XFacets_Swatch_Library::positive_int( self::posted_string( 'id' ) );
		if ( null === $revision || ! $id ) {
			self::fail( new WP_Error( 'xfacets_swatches_invalid', __( 'The swatch could not be read.', 'xfacets' ) ) );
		}

		$result = XFacets_Swatch_Repository::compare_and_write(
			$revision,
			static function ( array $library ) use ( $id ) {
				return XFacets_Swatch_Library::without_swatch( $library, $id );
			}
		);
		self::respond( $result );
	}

	/**
	 * Value suggestions for one mapping row. Read-only.
	 *
	 * @return void
	 */
	public static function ajax_values() {
		self::authorize();

		$source = self::posted_string( 'source' );
		$field  = self::posted_string( 'field' );
		$search = XFacets_Swatch_Value_Provider::normalize_search( self::posted_string( 'search' ) );
		if ( null === $field || '' === $field ) {
			self::fail( new WP_Error( 'xfacets_swatches_invalid', __( 'Choose a field first.', 'xfacets' ) ) );
		}

		if ( XFacets_Swatch_Library::SOURCE_ATTRIBUTE === $source ) {
			$page   = XFacets_Swatch_Library::positive_int( self::posted_string( 'page' ) ?? '1' );
			$result = XFacets_Swatch_Value_Provider::attribute_terms( $field, $search, $page ? min( $page, 1000 ) : 1 );
		} elseif ( XFacets_Swatch_Library::SOURCE_META === $source ) {
			$check = XFacets_Swatch_Library::normalize_mapping(
				array(
					'source' => $source,
					'field'  => $field,
					'value'  => 'x',
				)
			);
			if ( is_wp_error( $check ) ) {
				self::fail( $check );
			}
			$cursor_raw = self::posted_string( 'cursor' ) ?? '0';
			$cursor     = '0' === $cursor_raw ? 0 : XFacets_Swatch_Library::positive_int( $cursor_raw );
			if ( '0' !== $cursor_raw && ! $cursor ) {
				self::fail( new WP_Error( 'xfacets_swatches_invalid', __( 'The suggestion position could not be read.', 'xfacets' ) ) );
			}
			$result = XFacets_Swatch_Value_Provider::meta_values( $field, $search, $cursor );
		} else {
			self::fail( new WP_Error( 'xfacets_swatches_invalid_source', __( 'Map a product attribute or a meta field.', 'xfacets' ) ) );
		}

		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		wp_send_json_success( $result );
	}

	/**
	 * The library as the Swatches tab shows it.
	 *
	 * @return array
	 */
	public static function get_bootstrap_state() {
		$library = XFacets_Swatch_Repository::read_fresh();
		$state   = array(
			'library' => is_wp_error( $library ) ? self::admin_view( XFacets_Swatch_Library::empty_library() ) : self::admin_view( $library ),
			'error'   => is_wp_error( $library ) ? $library->get_error_message() : '',
			'import'  => null,
		);

		$key    = self::IMPORT_REPORT . get_current_user_id();
		$report = get_transient( $key );
		if ( is_array( $report ) ) {
			delete_transient( $key );
			$state['import'] = $report;
		}

		return $state;
	}

	/**
	 * Remember an import's counts for the editor's next screen.
	 *
	 * @param array $report Import counts.
	 * @return void
	 */
	public static function remember_import_report( array $report ) {
		set_transient( self::IMPORT_REPORT . get_current_user_id(), $report, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Static configuration of the Swatches tab.
	 *
	 * @return array
	 */
	public static function get_config() {
		$attributes = array();
		if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
			foreach ( wc_get_attribute_taxonomies() as $attribute ) {
				$attributes[] = array(
					'value' => wc_attribute_taxonomy_name( $attribute->attribute_name ),
					'label' => $attribute->attribute_label,
				);
			}
		}

		return array(
			'ajax_url'    => admin_url( 'admin-ajax.php' ),
			'nonce'       => wp_create_nonce( self::NONCE ),
			'attributes'  => $attributes,
			'image_types' => XFacets_Swatch_Library::IMAGE_MIME_TYPES,
			'limits'      => array(
				'swatches'            => XFacets_Swatch_Library::MAX_SWATCHES,
				'mappings_per_swatch' => XFacets_Swatch_Library::MAX_MAPPINGS_PER_SWATCH,
				'mappings'            => XFacets_Swatch_Library::MAX_MAPPINGS,
				'name_chars'          => XFacets_Swatch_Library::MAX_NAME_CHARS,
				'value_bytes'         => XFacets_Swatch_Library::MAX_VALUE_BYTES,
				'library_bytes'       => XFacets_Swatch_Library::MAX_LIBRARY_BYTES,
			),
		);
	}

	/**
	 * The library with what the admin needs to show each entry: term names and languages,
	 * deleted terms, image thumbnails and missing images. One term query and one cache prime.
	 *
	 * @param array $library Stored library.
	 * @return array
	 */
	public static function admin_view( array $library ) {
		$term_ids       = array();
		$attachment_ids = array();
		foreach ( $library['swatches'] as $swatch ) {
			if ( XFacets_Swatch_Library::TYPE_IMAGE === $swatch['type'] && $swatch['attachment_id'] > 0 ) {
				$attachment_ids[] = $swatch['attachment_id'];
			}
			foreach ( $swatch['mappings'] as $mapping ) {
				if ( XFacets_Swatch_Library::SOURCE_ATTRIBUTE === $mapping['source'] ) {
					$term_ids[] = $mapping['term_id'];
				}
			}
		}
		$terms = XFacets_Swatch_Import::terms_by_id( $term_ids );
		if ( $attachment_ids ) {
			_prime_post_caches( array_values( array_unique( $attachment_ids ) ), false, true );
		}

		$labels = array();
		foreach ( self::get_config()['attributes'] as $attribute ) {
			$labels[ $attribute['value'] ] = $attribute['label'];
		}

		$swatches = array();
		foreach ( $library['swatches'] as $swatch ) {
			$view = array(
				'id'   => $swatch['id'],
				'name' => $swatch['name'],
				'type' => $swatch['type'],
			);
			if ( XFacets_Swatch_Library::TYPE_COLOR === $swatch['type'] ) {
				$view['color'] = $swatch['color'];
			} else {
				$valid         = $swatch['attachment_id'] > 0 && XFacets_Swatch_Library::is_allowed_image( $swatch['attachment_id'] );
				$thumb         = $valid ? wp_get_attachment_image_src( $swatch['attachment_id'], 'thumbnail' ) : false;
				$view['image'] = array(
					'attachment_id' => $swatch['attachment_id'],
					'thumb'         => is_array( $thumb ) ? esc_url_raw( $thumb[0] ) : '',
					// Deleted since, or imported from a site that had no image for it.
					'missing'       => ! $valid && '' === ( $swatch['pending_url'] ?? '' ),
					'pending_url'   => $swatch['pending_url'] ?? '',
				);
			}
			$view['mappings'] = array();
			foreach ( $swatch['mappings'] as $mapping ) {
				if ( XFacets_Swatch_Library::SOURCE_META === $mapping['source'] ) {
					$view['mappings'][] = $mapping;
					continue;
				}
				$term               = $terms[ $mapping['term_id'] ] ?? null;
				$live               = $term instanceof WP_Term && $term->taxonomy === $mapping['field'];
				$view['mappings'][] = array(
					'source'      => $mapping['source'],
					'field'       => $mapping['field'],
					'field_label' => $labels[ $mapping['field'] ] ?? $mapping['field'],
					'term_id'     => $mapping['term_id'],
					'term'        => $live ? XFacets_Swatch_Value_Provider::term_row( $term ) : null,
				);
			}
			$swatches[] = $view;
		}

		return array(
			'revision' => $library['revision'],
			'bytes'    => XFacets_Swatch_Library::serialized_bytes( $library ),
			'swatches' => $swatches,
		);
	}

	/**
	 * UI strings of the Swatches tab, keyed by their English text.
	 *
	 * @return array
	 */
	public static function get_i18n() {
		return require dirname( __DIR__ ) . '/i18n/admin-swatches.php';
	}

	/**
	 * Stop unless the current user may manage the library and the nonce matches.
	 *
	 * @return void
	 */
	private static function authorize() {
		if ( ! current_user_can( 'manage_options' ) || false === check_ajax_referer( self::NONCE, '_xfacets_nonce', false ) ) {
			wp_send_json_error(
				array(
					'code'    => 'forbidden',
					'message' => __( 'Invalid security. Please reload the page and try again.', 'xfacets' ),
				),
				403
			);
		}
	}

	/**
	 * Answer a write: the committed library, or the error with its code.
	 *
	 * @param array|WP_Error $result Repository result.
	 * @return void
	 */
	private static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		wp_send_json_success( array( 'library' => self::admin_view( $result ) ) );
	}

	/**
	 * Send an error with its short code and, where useful, the fresh library.
	 *
	 * @param WP_Error $error Error.
	 * @return never
	 */
	private static function fail( WP_Error $error ): never {
		$code   = preg_replace( '/^xfacets_swatches_/', '', (string) $error->get_error_code() );
		$status = 400;
		if ( in_array( $code, array( 'stale_revision', 'conflict', 'not_found' ), true ) ) {
			$status = 409;
		} elseif ( in_array( $code, array( 'persistence_failed', 'corrupt', 'suggestions_failed' ), true ) ) {
			$status = 500;
		}
		$data    = array(
			'code'    => $code,
			'message' => $error->get_error_message(),
		);
		$library = $error->get_error_data()['library'] ?? null;
		if ( 'not_found' === $code ) {
			$fresh   = XFacets_Swatch_Repository::read_fresh();
			$library = is_wp_error( $fresh ) ? null : $fresh;
		}
		if ( is_array( $library ) ) {
			$data['library'] = self::admin_view( $library );
		}
		wp_send_json_error( $data, $status );
	}

	/**
	 * The posted revision, or null when it is not a canonical non-negative integer.
	 *
	 * @return int|null
	 */
	private static function posted_revision() {
		$revision = self::posted_string( 'revision' );
		if ( null === $revision || 1 !== preg_match( '/^(0|[1-9][0-9]{0,15})$/D', $revision ) ) {
			return null;
		}

		return (int) $revision;
	}

	/**
	 * One named POST field as an unslashed string, or null when absent or not a string.
	 *
	 * @param string $name Field.
	 * @return string|null
	 */
	private static function posted_string( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- `authorize()` verified the nonce first; callers validate exact JSON/swatch strings.
		return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : null;
	}
}

XFacets_Admin_Swatches::init();

<?php
/**
 * Admin endpoints for manual per-category facet order (XFT-144).
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Apply the suggested order, reorder by hand, pin, unpin and restore for one (language, form,
 * category) scope, and list the stored overrides.
 *
 * Every endpoint requires `manage_options` and the `xfacets` nonce, reads only named fields and
 * rejects rather than coerces invalid input. The browser names a scope and the version it saw;
 * Apply never takes an order from it: the suggestion is recomputed from the server-side report.
 * A manual reorder names the shown facets in the order the merchant arranged, and is accepted
 * only as exactly that set. Reorder, move, pin, unpin and restore are local filtering
 * configuration and work on every plan, with or without facet-usage collection; only Apply
 * needs the report.
 */
final class XFacets_Admin_Facet_Order {

	const ACTION_APPLY   = 'xfacets_facet_order_apply';
	const ACTION_PIN     = 'xfacets_facet_order_pin';
	const ACTION_UNPIN   = 'xfacets_facet_order_unpin';
	const ACTION_RESTORE = 'xfacets_facet_order_restore';
	const ACTION_LIST    = 'xfacets_facet_order_list';
	const ACTION_STATE   = 'xfacets_facet_order_state';
	const ACTION_MOVE    = 'xfacets_facet_order_move';
	const ACTION_TERMS   = 'xfacets_facet_order_categories';
	const ACTION_REORDER = 'xfacets_facet_order_reorder';
	const ACTION_DEFAULT = 'xfacets_facet_order_apply_default';
	// The category whose order the filter form editor shows, in its page URL.
	const URL_CATEGORY   = 'xfacets_category';
	const LIST_PAGE_SIZE = 20;
	const MAX_LIST_PAGES = 50;
	/** Override terms read per query while the stored-override list is assembled. */
	const LIST_SCAN_CHUNK = 200;

	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION_APPLY, array( __CLASS__, 'ajax_apply' ) );
		add_action( 'wp_ajax_' . self::ACTION_PIN, array( __CLASS__, 'ajax_pin' ) );
		add_action( 'wp_ajax_' . self::ACTION_UNPIN, array( __CLASS__, 'ajax_unpin' ) );
		add_action( 'wp_ajax_' . self::ACTION_RESTORE, array( __CLASS__, 'ajax_restore' ) );
		add_action( 'wp_ajax_' . self::ACTION_LIST, array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_' . self::ACTION_STATE, array( __CLASS__, 'ajax_state' ) );
		add_action( 'wp_ajax_' . self::ACTION_MOVE, array( __CLASS__, 'ajax_move' ) );
		add_action( 'wp_ajax_' . self::ACTION_TERMS, array( __CLASS__, 'ajax_categories' ) );
		add_action( 'wp_ajax_' . self::ACTION_REORDER, array( __CLASS__, 'ajax_reorder' ) );
		add_action( 'wp_ajax_' . self::ACTION_DEFAULT, array( __CLASS__, 'ajax_apply_default' ) );
	}

	/**
	 * Apply the suggestion of the "No cat" report to the shared default order of the default
	 * filter form.
	 *
	 * The browser names the report it saw (language, period) and the form state it read; it never
	 * supplies an order. The suggestion is recomputed here from the stored "No cat" usage of that
	 * language with the same rules as a category report, so too few sessions, stale or
	 * inconsistent data yield no suggestion and nothing is written. Only the configured order of
	 * the form's facets is written: no category order, pin or per-language order exists for it.
	 */
	public static function ajax_apply_default(): void {
		self::require_authorized();
		$lang    = self::post_scalar( 'lang' );
		$form_id = self::post_integer( 'form_id' );
		$version = self::post_scalar( 'version' );
		if ( '' === $lang || xfacets_normalize_catalog_language( $lang ) !== $lang || ! xfacets_is_active_catalog_language( $lang )
			|| null === $form_id || 1 !== preg_match( '/^[a-f0-9]{16}$/D', $version )
		) {
			self::send_error( self::invalid() );
		}
		$form = xfacets_get_filter_form( $form_id );
		// Usage without a fixed category is measured for the default form only.
		if ( ! $form->get_id() || (int) xfacets_get_default_filter_form_id() !== $form_id ) {
			self::send_error( new WP_Error( 'xfacets_facet_order_unknown_form', __( 'The filter form does not exist.', 'xfacets' ) ) );
		}
		$rows = XFacets_Facet_Order_Manager::form_rows( $form );
		if ( XFacets_Facet_Order_Manager::default_version( $rows ) !== $version ) {
			self::send_error( new WP_Error( 'xfacets_facet_order_conflict', __( 'The filter form was changed elsewhere. Review the report and try again.', 'xfacets' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by self::require_authorized(); fields validated by build_report().
		$report = XFacets_Admin_Facet_Usage::build_report( array( 'category_id' => '0' ) + $_POST );
		if ( is_wp_error( $report ) || 'ready' !== $report['state'] || null === $report['report']['suggested_order'] ) {
			self::send_error( new WP_Error( 'xfacets_facet_order_no_suggestion', __( 'There is no suggested order for this category and period.', 'xfacets' ) ) );
		}

		$result = XFacets_Facet_Order_Manager::apply_default(
			$form_id,
			$rows,
			$report['report']['suggested_order'],
			$version,
			static function () use ( $form_id ): array {
				return XFacets_Facet_Order_Manager::form_rows( xfacets_get_filter_form( $form_id ) );
			}
		);
		if ( is_wp_error( $result ) ) {
			self::send_error( $result );
		}

		// Every facet of the form in its stored order, so the facet editor on the same page shows
		// the order just written instead of keeping (and later saving) the one it loaded.
		$result['form_order'] = array_map(
			static function ( array $row ): int {
				return (int) $row['id'];
			},
			XFacets_Facet_Order_Suggester::configured( XFacets_Facet_Order_Manager::form_rows( xfacets_get_filter_form( $form_id ) ) )
		);

		wp_send_json_success( array( 'default' => $result ) );
	}

	/**
	 * What the filter form editor needs to order by category: the catalogue language the admin
	 * is working in and the category its page URL names.
	 *
	 * `admin_language` is the language selected in the language plugin's admin switcher, not the
	 * catalogue default; it is '' when the admin shows all languages or the site has none to
	 * choose, and then categories of every language are offered, each with its language. A
	 * category named by the URL is restored only when it exists and belongs to that language;
	 * otherwise nothing is selected and `rejected` is set. Reading it changes nothing.
	 */
	public static function get_editor_config( array $input ): array {
		$language  = xfacets_get_current_catalog_language();
		$language  = is_wp_error( $language ) ? '' : $language;
		$selection = null;
		$rejected  = false;
		if ( isset( $input[ self::URL_CATEGORY ] ) ) {
			$id        = self::integer_input( $input[ self::URL_CATEGORY ] );
			$term      = null === $id ? null : get_term( $id, 'product_cat' );
			$term_lang = $term instanceof WP_Term ? XFacets_Facet_Scope::term_language_key( $id ) : '';
			if ( '' !== $term_lang && ( '' === $language || $term_lang === $language ) ) {
				$selection = array(
					'category_id' => $id,
					'category'    => wp_specialchars_decode( (string) $term->name, ENT_QUOTES ),
					'lang'        => $term_lang,
				);
			} else {
				$rejected = true;
			}
		}

		return array(
			'admin_language' => $language,
			'url_key'        => self::URL_CATEGORY,
			'selection'      => $selection,
			'rejected'       => $rejected,
		);
	}

	/**
	 * Store the order the merchant dragged the shown facets into, for one scope.
	 *
	 * A thin adapter to `XFacets_Facet_Order_Manager::reorder()`: `order` is a comma-separated
	 * list of facet IDs, validated there against the facets this category shows. It never
	 * touches the shared form order.
	 */
	public static function ajax_reorder(): void {
		list( $context, $rows ) = self::request_scope();
		$order                  = self::post_scalar( 'order' );
		if ( 1 !== preg_match( '/^[1-9][0-9]{0,14}(,[1-9][0-9]{0,14}){0,' . ( XFacets_Facet_Order_Store::MAX_FACETS - 1 ) . '}$/D', $order ) ) {
			self::send_error( self::invalid() );
		}

		self::send( ( new XFacets_Facet_Order_Manager() )->reorder( $rows, $context, array_map( 'intval', explode( ',', $order ) ), $context['version'], XFacets_Facet_Order_Visibility::hidden_ids( $context, $rows ) ), $context, $rows );
	}

	/**
	 * The editable order of one scope for the local editor: no report and no gateway read, so it
	 * works on every plan and with collection off.
	 */
	public static function ajax_state(): void {
		list( $context, $rows ) = self::request_scope();
		$facets                 = array();
		foreach ( XFacets_Facet_Order_Suggester::rendered( $rows ) as $row ) {
			$facets[] = array(
				'facet_id' => (int) $row['id'],
				'title'    => (string) $row['title'],
			);
		}

		wp_send_json_success(
			array(
				'order'  => self::with_visibility( ( new XFacets_Facet_Order_Manager() )->state( $rows, $context ), $context, $rows ),
				'facets' => $facets,
			)
		);
	}

	/** Move one unpinned facet a place up or down. */
	public static function ajax_move(): void {
		list( $context, $rows ) = self::request_scope();
		$facet_id               = self::post_integer( 'facet_id' );
		$direction              = self::post_scalar( 'direction' );
		if ( null === $facet_id || ! in_array( $direction, array( 'up', 'down' ), true ) ) {
			self::send_error( self::invalid() );
		}

		self::send( ( new XFacets_Facet_Order_Manager() )->move( $rows, $context, $facet_id, $direction, $context['version'], XFacets_Facet_Order_Visibility::hidden_ids( $context, $rows ) ), $context, $rows );
	}

	/**
	 * Product categories by name, twenty per page: the picker of the local editor and of the
	 * Popular Facets report. Each carries its catalogue language, which the order is keyed by.
	 * Across languages by default; `lang` keeps the categories of one catalogue language.
	 */
	public static function ajax_categories(): void {
		self::require_authorized();
		$search = self::post_scalar( 'search' );
		$page   = self::post_integer( 'page' );
		$lang   = self::post_scalar( 'lang' );
		if ( null === $page || self::MAX_LIST_PAGES < $page || 100 < strlen( $search )
			|| ( '' !== $lang && ( xfacets_normalize_catalog_language( $lang ) !== $lang || ! xfacets_is_active_catalog_language( $lang ) ) )
		) {
			self::send_error( self::invalid() );
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'search'     => sanitize_text_field( $search ),
				'number'     => self::LIST_PAGE_SIZE + 1,
				'offset'     => ( $page - 1 ) * self::LIST_PAGE_SIZE,
				'orderby'    => 'name',
				'order'      => 'ASC',
				// Polylang narrows the query itself; other providers are narrowed below.
				'lang'       => $lang,
			)
		);
		$terms = is_array( $terms ) ? $terms : array();
		$items = array();
		foreach ( array_slice( $terms, 0, self::LIST_PAGE_SIZE ) as $term ) {
			$term_lang = XFacets_Facet_Scope::term_language_key( (int) $term->term_id );
			if ( '' !== $lang && $term_lang !== $lang ) {
				continue;
			}
			$items[] = array(
				'category_id' => (int) $term->term_id,
				'category'    => wp_specialchars_decode( (string) $term->name, ENT_QUOTES ),
				'lang'        => $term_lang,
			);
		}

		wp_send_json_success(
			array(
				'page'  => $page,
				'items' => $items,
				'more'  => count( $terms ) > self::LIST_PAGE_SIZE,
			)
		);
	}

	/** Store the suggestion the current report shows for this scope and period. */
	public static function ajax_apply(): void {
		list( $context, $rows ) = self::request_scope();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by self::request_scope(); fields validated by build_report().
		$report = XFacets_Admin_Facet_Usage::build_report( $_POST );
		if ( is_wp_error( $report ) || 'ready' !== $report['state'] || null === $report['report']['suggested_order'] ) {
			self::send_error( new WP_Error( 'xfacets_facet_order_no_suggestion', __( 'There is no suggested order for this category and period.', 'xfacets' ) ) );
		}

		self::send( ( new XFacets_Facet_Order_Manager() )->apply( $rows, $context, $report['report']['suggested_order'], $context['version'], XFacets_Facet_Order_Visibility::hidden_ids( $context, $rows ) ), $context, $rows );
	}

	/** Pin one facet at a position of the current order. */
	public static function ajax_pin(): void {
		list( $context, $rows ) = self::request_scope();
		$facet_id               = self::post_integer( 'facet_id' );
		$position               = self::post_integer( 'position' );
		if ( null === $facet_id || null === $position ) {
			self::send_error( self::invalid() );
		}

		self::send( ( new XFacets_Facet_Order_Manager() )->pin( $rows, $context, $facet_id, $position, $context['version'], XFacets_Facet_Order_Visibility::hidden_ids( $context, $rows ) ), $context, $rows );
	}

	/** Remove one facet's pin. */
	public static function ajax_unpin(): void {
		list( $context, $rows ) = self::request_scope();
		$facet_id               = self::post_integer( 'facet_id' );
		if ( null === $facet_id ) {
			self::send_error( self::invalid() );
		}

		self::send( ( new XFacets_Facet_Order_Manager() )->unpin( $rows, $context, $facet_id, $context['version'], XFacets_Facet_Order_Visibility::hidden_ids( $context, $rows ) ), $context, $rows );
	}

	/** Restore the configured order for this scope. */
	public static function ajax_restore(): void {
		list( $context, $rows ) = self::request_scope();

		self::send( ( new XFacets_Facet_Order_Manager() )->restore( $rows, $context, $context['version'] ), $context, $rows );
	}

	/**
	 * One page of the stored overrides of the site's Filters, across languages, oldest term first.
	 *
	 * Only valid entries of the configured default form are listed and counted (XFT-146): a term
	 * may also hold entries of other, historical forms, which are kept but neither listed nor
	 * counted, and a term holding only those is skipped. The override terms are scanned in term
	 * order in bounded chunks and the page is cut from the matching entries, so no page is empty
	 * before the last one and `total` is the number of the Filters' overrides, capped at the
	 * listable maximum. Without Filters nothing is listed.
	 */
	public static function ajax_list(): void {
		self::require_authorized();
		$page = self::post_integer( 'page' );
		if ( null === $page || self::MAX_LIST_PAGES < $page ) {
			self::send_error( self::invalid() );
		}

		$form    = xfacets_get_filter_form( (int) xfacets_get_default_filter_form_id() );
		$form_id = (int) $form->get_id();
		$limit   = self::LIST_PAGE_SIZE * self::MAX_LIST_PAGES;
		$store   = new XFacets_Facet_Order_Store();
		$matches = array();
		$args    = array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'meta_key'   => XFacets_Facet_Order_Store::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded admin listing.
			'lang'       => '',
			'orderby'    => 'term_id',
			'order'      => 'ASC',
			'number'     => self::LIST_SCAN_CHUNK,
		);
		for ( $offset = 0; 0 < $form_id && count( $matches ) < $limit; $offset += self::LIST_SCAN_CHUNK ) {
			$terms = get_terms( $args + array( 'offset' => $offset ) );
			$terms = is_array( $terms ) ? $terms : array();
			foreach ( $terms as $term ) {
				$entry = $store->get( (int) $term->term_id, $form_id );
				if ( null !== $entry && count( $matches ) < $limit ) {
					$matches[] = array( $term, $entry );
				}
			}
			if ( count( $terms ) < self::LIST_SCAN_CHUNK ) {
				break;
			}
		}

		$items = array();
		foreach ( array_slice( $matches, ( $page - 1 ) * self::LIST_PAGE_SIZE, self::LIST_PAGE_SIZE ) as list( $term, $entry ) ) {
			$items[] = array(
				'lang'        => XFacets_Facet_Scope::term_language_key( (int) $term->term_id ),
				'form_id'     => $form_id,
				'form'        => wp_specialchars_decode( (string) $form->get_name(), ENT_QUOTES ),
				'category_id' => (int) $term->term_id,
				'category'    => wp_specialchars_decode( (string) $term->name, ENT_QUOTES ),
				'mode'        => $entry['mode'],
				'pins'        => count( $entry['pins'] ),
				'version'     => $entry['version'],
				'updated_at'  => $entry['updated_at'],
			);
		}

		wp_send_json_success(
			array(
				'page'      => $page,
				'page_size' => self::LIST_PAGE_SIZE,
				'total'     => count( $matches ),
				'items'     => $items,
			)
		);
	}

	/**
	 * Authorize and read `lang`, `form_id`, `category_id` and `version`; ends the request on
	 * failure.
	 *
	 * @return array{0: array, 1: array} Normalized context and the form rows.
	 */
	private static function request_scope(): array {
		self::require_authorized();
		$raw_lang    = self::post_scalar( 'lang' );
		$lang        = xfacets_normalize_catalog_language( $raw_lang );
		$form_id     = self::post_integer( 'form_id' );
		$category_id = self::post_integer( 'category_id' );
		$version     = self::post_scalar( 'version' );
		if ( '' === $lang || $raw_lang !== $lang || null === $form_id || null === $category_id || 1 !== preg_match( '/^(0|[1-9][0-9]{0,8})$/D', $version ) ) {
			self::send_error( self::invalid() );
		}
		$context = array(
			'lang'        => $lang,
			'form_id'     => $form_id,
			'category_id' => $category_id,
			'version'     => (int) $version,
		);
		$rows    = XFacets_Facet_Order_Manager::scope_rows( $context );
		if ( is_wp_error( $rows ) ) {
			self::send_error( $rows );
		}

		return array( $context, $rows );
	}

	/** @param array|WP_Error $state */
	private static function send( $state, array $context, array $rows ): void {
		if ( is_wp_error( $state ) ) {
			self::send_error( $state );
		}

		wp_send_json_success( array( 'order' => self::with_visibility( $state, $context, $rows ) ) );
	}

	/**
	 * A scope's state plus the facets shoppers do not see there, so the editor numbers only the
	 * shown ones. `hidden_known` is false when that could not be determined; nothing is then
	 * claimed to be hidden.
	 */
	public static function with_visibility( array $state, array $context, array $rows ): array {
		$hidden = XFacets_Facet_Order_Visibility::hidden( $context, $rows );

		return $state + array(
			'hidden'       => is_wp_error( $hidden ) ? array() : $hidden,
			'hidden_known' => ! is_wp_error( $hidden ),
		);
	}

	/** Only codes owned by this feature reach the browser; anything else is a generic failure. */
	private static function send_error( WP_Error $error ): void {
		$statuses = array(
			'xfacets_facet_order_conflict'         => 409,
			'xfacets_facet_order_no_suggestion'    => 409,
			'xfacets_facet_order_invalid'          => 422,
			'xfacets_facet_order_invalid_pin'      => 422,
			'xfacets_facet_order_invalid_move'     => 422,
			'xfacets_facet_order_unknown_form'     => 422,
			'xfacets_facet_order_unscopable_form'  => 422,
			'xfacets_facet_order_unknown_category' => 422,
			'xfacets_facet_order_failed'           => 500,
		);
		$code     = $error->get_error_code();
		if ( ! isset( $statuses[ $code ] ) ) {
			wp_send_json_error(
				array(
					'code'    => 'xfacets_facet_order_failed',
					'message' => __( 'The facet order could not be changed.', 'xfacets' ),
				),
				500
			);
		}

		wp_send_json_error(
			array(
				'code'    => $code,
				'message' => $error->get_error_message(),
			),
			$statuses[ $code ]
		);
	}

	private static function require_authorized(): void {
		if ( ! current_user_can( 'manage_options' )
			|| ! isset( $_POST['_xfacets_nonce'] ) || ! is_string( $_POST['_xfacets_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets' )
		) {
			wp_send_json_error(
				array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ),
				403
			);
		}
	}

	/** Strings of the per-category order in the facet list of the Filter forms editor. */
	public static function get_i18n(): array {
		return require dirname( __DIR__ ) . '/i18n/admin-facet-order.php';
	}

	private static function invalid(): WP_Error {
		return new WP_Error( 'xfacets_facet_order_invalid', __( 'The facet order request is invalid.', 'xfacets' ) );
	}

	private static function post_scalar( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by caller via require_authorized(); values are strictly validated by regex/allowlists.
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : '';
	}

	private static function post_integer( string $key ): ?int {
		$value = self::post_scalar( $key );

		return 1 === preg_match( '/^[1-9][0-9]{0,14}$/D', $value ) ? (int) $value : null;
	}

	private static function scalar_input( $value ): string {
		return is_scalar( $value ) ? (string) wp_unslash( $value ) : '';
	}

	/** A positive decimal integer without sign, padding or exponent. */
	private static function integer_input( $value ): ?int {
		$value = self::scalar_input( $value );

		return 1 === preg_match( '/^[1-9][0-9]{0,14}$/D', $value ) ? (int) $value : null;
	}
}

XFacets_Admin_Facet_Order::init();

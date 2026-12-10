<?php
/**
 * Popular Facets admin endpoints: activation, deletion, the report and its CSV.
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin AJAX for the Popular Facets tab of Filter forms: turn collection on or off, delete the
 * stored data, the report of one selected language and category (or "No cat") with a
 * suggested-order preview, its CSV export, and a bounded list of measured category contexts.
 *
 * Everything is read from and written to this site's own database tables
 * (`XFacets_Facet_Usage_Store`); nothing here contacts the managed service, and the feature is
 * available on every plan. The report endpoints never store or apply an order.
 */
final class XFacets_Admin_Facet_Usage {

	const ACTION_CONTEXTS = 'xfacets_facet_usage_contexts';
	const ACTION_REPORT   = 'xfacets_facet_usage_report';
	const ACTION_EXPORT   = 'xfacets_facet_usage_export';
	const ACTION_ENABLE   = 'xfacets_facet_usage_enable';
	const ACTION_DISABLE  = 'xfacets_facet_usage_disable';
	const ACTION_DELETE   = 'xfacets_facet_usage_delete';
	const MAX_CONTEXTS    = XFacets_Facet_Usage_Store::MAX_CONTEXTS;
	// The view a page URL names. Plugin-owned keys: `lang` belongs to the language plugin.
	const URL_CATEGORY  = 'xfacets_pf_category';
	const URL_LANGUAGE  = 'xfacets_pf_lang';
	const URL_RANGE     = 'xfacets_pf_range';
	const DEFAULT_RANGE = 30;

	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION_CONTEXTS, array( __CLASS__, 'ajax_contexts' ) );
		add_action( 'wp_ajax_' . self::ACTION_REPORT, array( __CLASS__, 'ajax_report' ) );
		add_action( 'wp_ajax_' . self::ACTION_EXPORT, array( __CLASS__, 'ajax_export' ) );
		add_action( 'wp_ajax_' . self::ACTION_ENABLE, array( __CLASS__, 'ajax_enable' ) );
		add_action( 'wp_ajax_' . self::ACTION_DISABLE, array( __CLASS__, 'ajax_disable' ) );
		add_action( 'wp_ajax_' . self::ACTION_DELETE, array( __CLASS__, 'ajax_delete' ) );
	}

	/**
	 * Bootstrap state of the tab.
	 *
	 * `enabled` is the effective collection switch: the merchant's checkbox, for this site
	 * address, with the tables in place. `readable` says stored data may be reported, which stays
	 * true after collection is turned off. `foreign_origin` flags a database copy whose
	 * activation belongs to another site address: it does not collect until enabled here.
	 */
	public static function get_bootstrap_state(): array {
		$state   = new XFacets_Facet_Usage_State();
		$saved   = $state->get();
		$ready   = XFacets_Facet_Usage_Store::ready();
		$enabled = $ready && $state->is_enabled();

		return array(
			'state'               => $enabled ? 'ready' : 'disabled',
			'enabled'             => $enabled,
			'readable'            => $ready && '' !== $saved['enabled_at_gmt'],
			'foreign_origin'      => $state->is_foreign_origin(),
			'enabled_at_gmt'      => $saved['enabled_at_gmt'],
			'disabled_at_gmt'     => $saved['disabled_at_gmt'],
			'last_cleanup_at_gmt' => $saved['last_cleanup_at_gmt'],
			'last_delete_at_gmt'  => $saved['last_delete_at_gmt'],
		);
	}

	/** Turn collection on after the merchant confirmed the notice. */
	public static function ajax_enable(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by self::require_authorized().
		self::require_authorized( $_POST );
		$confirmation = isset( $_POST['confirmation'] ) && is_scalar( $_POST['confirmation'] )
			? sanitize_text_field( wp_unslash( (string) $_POST['confirmation'] ) )
			: '';
		// phpcs:enable
		self::send_lifecycle( ( new XFacets_Facet_Usage_Lifecycle() )->enable( $confirmation ) );
	}

	/** Turn collection off at once. Stored data stays until retention or deletion. */
	public static function ajax_disable(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by self::require_authorized().
		self::require_authorized( $_POST );
		self::send_lifecycle( ( new XFacets_Facet_Usage_Lifecycle() )->disable() );
	}

	/** Delete every stored aggregate and deduplication mark. */
	public static function ajax_delete(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by self::require_authorized().
		self::require_authorized( $_POST );
		self::send_lifecycle( ( new XFacets_Facet_Usage_Lifecycle() )->delete_now() );
	}

	/**
	 * Bootstrap configuration for the Vue tab.
	 *
	 * The report covers the site's default filter form. Its selectors start at "No cat" in
	 * `default_language`, the catalogue's default language, and offer every catalogue language;
	 * both are empty when the language provider does not resolve. `selection` is the view the
	 * page URL names, already validated, so a refresh or a copied link opens the same report.
	 */
	public static function get_config(): array {
		$adapter     = xfacets_get_catalog_language_adapter();
		$definitions = is_wp_error( $adapter ) ? $adapter : xfacets_get_catalog_language_definitions( $adapter );
		$default     = is_wp_error( $adapter ) ? $adapter : xfacets_get_default_catalog_language( $adapter );
		$languages   = array();
		foreach ( is_wp_error( $definitions ) ? array() : $definitions as $definition ) {
			$language = is_array( $definition ) ? xfacets_normalize_catalog_language( $definition['language'] ?? '' ) : '';
			if ( '' !== $language ) {
				$languages[ $language ] = array(
					'language' => $language,
					'locale'   => (string) ( $definition['locale'] ?? '' ),
				);
			}
		}

		return array(
			'ranges'           => XFacets_Facet_Usage_Report::RANGES,
			'form_id'          => (int) xfacets_get_default_filter_form_id(),
			'languages'        => array_values( $languages ),
			'default_language' => is_wp_error( $default ) ? '' : $default,
			'selection'        => self::requested_selection( $_GET, array_keys( $languages ), is_wp_error( $default ) ? '' : $default ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view selection.
			'url_keys'         => array(
		'category' => self::URL_CATEGORY,
		'lang'     => self::URL_LANGUAGE,
		'range'    => self::URL_RANGE,
		),
			'min_sessions'     => XFacets_Facet_Order_Suggester::MIN_CONTEXT_SESSIONS,
			'confirmation'     => XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION,
			'cookie'           => 'xfacets_pf_session',
			'retention'        => array(
				'marks_days' => XFacets_Facet_Usage_Store::MARK_RETENTION_DAYS,
				'daily_days' => XFacets_Facet_Usage_Store::DAILY_RETENTION_DAYS,
			),
			'export_url'       => add_query_arg( 'action', self::ACTION_EXPORT, admin_url( 'admin-ajax.php' ) ),
		);
	}

	/**
	 * The report a page URL asks for: language, category and period. Reading it changes nothing.
	 *
	 * Without parameters this is "No cat" in the default catalogue language over 30 days. A
	 * language the catalogue does not have, a category that does not exist or belongs to
	 * another language, or an unknown period falls back to its default and sets `rejected`;
	 * a term is never shown under a language it does not belong to.
	 *
	 * @param string[] $languages Active catalogue languages.
	 */
	public static function requested_selection( array $input, array $languages, string $default ): array {
		$rejected = false;
		$lang     = $default;
		if ( isset( $input[ self::URL_LANGUAGE ] ) ) {
			$raw = self::scalar_input( $input[ self::URL_LANGUAGE ] );
			if ( '' !== $raw && xfacets_normalize_catalog_language( $raw ) === $raw && in_array( $raw, $languages, true ) ) {
				$lang = $raw;
			} else {
				$rejected = true;
			}
		}

		$range = self::DEFAULT_RANGE;
		if ( isset( $input[ self::URL_RANGE ] ) ) {
			$raw = self::integer_input( $input[ self::URL_RANGE ] );
			if ( in_array( $raw, XFacets_Facet_Usage_Report::RANGES, true ) ) {
				$range = $raw;
			} else {
				$rejected = true;
			}
		}

		$category_id = XFacets_Facet_Scope::NO_CATEGORY;
		$category    = '';
		if ( isset( $input[ self::URL_CATEGORY ] ) && '0' !== self::scalar_input( $input[ self::URL_CATEGORY ] ) ) {
			$raw  = self::integer_input( $input[ self::URL_CATEGORY ] );
			$term = null === $raw || '' === $lang ? null : get_term( $raw, 'product_cat' );
			if ( $term instanceof WP_Term && XFacets_Facet_Scope::term_language_key( $raw ) === $lang ) {
				$category_id = $raw;
				$category    = wp_specialchars_decode( (string) $term->name, ENT_QUOTES );
			} else {
				$rejected = true;
			}
		}

		return array(
			'lang'        => $lang,
			'category_id' => $category_id,
			'category'    => $category,
			'range'       => $range,
			'rejected'    => $rejected,
		);
	}

	/** One page of measured category contexts, most eligible sessions first. */
	public static function ajax_contexts(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by self::require_authorized(); fields validated in normalize_contexts_args().
		self::require_authorized( $_POST );
		$gate = XFacets_Facet_Usage_Report_Reader::gate();
		if ( null !== $gate ) {
			wp_send_json_success( $gate );
		}

		$request = self::normalize_contexts_args( $_POST );
		// phpcs:enable
		if ( is_wp_error( $request ) ) {
			self::send_invalid( $request );
		}

		( new XFacets_Facet_Usage_Lifecycle() )->cleanup_if_late();
		$response = ( new XFacets_Facet_Usage_Store() )->contexts( $request['range'], $request['page'], $request['page_size'], time() );
		if ( is_wp_error( $response ) ) {
			self::send_read_error();
		}

		$contexts = array();
		foreach ( $response['contexts'] as $context ) {
			$contexts[] = array_merge( $context, XFacets_Facet_Usage_Report_Reader::labels( $context['form_id'], $context['category_id'] ) );
		}

		wp_send_json_success(
			array(
				'state'    => 'ready',
				'contexts' => array(
					'range'     => $response['range'],
					'window'    => $response['window'],
					'through'   => $response['through'],
					'coverage'  => XFacets_Facet_Usage_Report_Reader::coverage( $response ),
					'page'      => $response['page'],
					'page_size' => $response['page_size'],
					'total'     => $response['total'],
					'items'     => $contexts,
				),
			)
		);
	}

	/** One context's report and its suggested-order preview. */
	public static function ajax_report(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by self::require_authorized(); fields validated in build_report().
		self::require_authorized( $_POST );
		$result = self::build_report( $_POST );
		// phpcs:enable
		if ( is_wp_error( $result ) ) {
			self::send_read_error();
		}

		wp_send_json_success( $result );
	}

	/** CSV of exactly the aggregates the report shows for the selected context and period. */
	public static function ajax_export(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce verified by self::authorized(); fields validated in build_report().
		if ( ! self::authorized( $_GET ) ) {
			wp_die( esc_html__( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ), '', array( 'response' => 403 ) );
		}
		$result = self::build_report( $_GET );
		// phpcs:enable
		if ( is_wp_error( $result ) || 'ready' !== $result['state'] || ! in_array( $result['report']['state'], XFacets_Facet_Usage_Report::EXPORTABLE_STATES, true ) ) {
			wp_die( esc_html__( 'There are no measured facet-usage aggregates to export for this selection.', 'xfacets' ), '', array( 'response' => 409 ) );
		}

		$context  = $result['context'];
		$filename = sprintf( 'xfacets-facet-usage-%s-%d-%d-%dd.csv', $context['lang'], $context['form_id'], $context['category_id'], $result['report']['range'] );
		$csv      = XFacets_Facet_Usage_Report::csv( $result['report'], $context );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $csv ) );

		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body with neutralized text cells.
		exit;
	}

	/**
	 * Validate the selection, read the local aggregates and prepare the merchant view.
	 *
	 * @return array|WP_Error `{state: disabled}` when nothing may be read, `{state, context}` for
	 *                        form_missing/no_facets, otherwise `{state: ready, context, report,
	 *                        order}`. A failed database read is an error, never an empty report.
	 */
	public static function build_report( array $input ) {
		$gate = XFacets_Facet_Usage_Report_Reader::gate();
		if ( null !== $gate ) {
			return $gate;
		}

		$selection = self::normalize_report_args( $input );
		if ( is_wp_error( $selection ) ) {
			self::send_invalid( $selection );
		}

		// The read itself is shared with the site MCP tools (XFT-229).
		return XFacets_Facet_Usage_Report_Reader::build( $selection );
	}

	/**
	 * @return array|WP_Error
	 */
	public static function normalize_contexts_args( array $input ) {
		$range     = self::integer_input( $input['range'] ?? null );
		$page      = self::integer_input( $input['page'] ?? null );
		$page_size = self::integer_input( $input['page_size'] ?? null );

		if ( ! in_array( $range, XFacets_Facet_Usage_Report::RANGES, true )
			|| ! in_array( $page_size, XFacets_Facet_Usage_Report::PAGE_SIZES, true )
			|| null === $page
			|| ( $page - 1 ) * $page_size >= self::MAX_CONTEXTS
		) {
			return self::invalid();
		}

		return array(
			'view'      => 'contexts',
			'range'     => $range,
			'page'      => $page,
			'page_size' => $page_size,
		);
	}

	/**
	 * @return array|WP_Error
	 */
	public static function normalize_report_args( array $input ) {
		$range   = self::integer_input( $input['range'] ?? null );
		$form_id = self::integer_input( $input['form_id'] ?? null );
		// "0" is the reserved "No cat" context: pages without a fixed category.
		$category_id = '0' === self::scalar_input( $input['category_id'] ?? null ) ? XFacets_Facet_Scope::NO_CATEGORY : self::integer_input( $input['category_id'] ?? null );
		$raw_lang    = self::scalar_input( $input['lang'] ?? null );
		$lang        = xfacets_normalize_catalog_language( $raw_lang );

		if ( ! in_array( $range, XFacets_Facet_Usage_Report::RANGES, true )
			|| '' === $lang || $raw_lang !== $lang
			|| null === $form_id
			|| null === $category_id
		) {
			return self::invalid();
		}

		return array(
			'range'       => $range,
			'lang'        => $lang,
			'form_id'     => $form_id,
			'category_id' => $category_id,
		);
	}

	/** Strings rendered by the Popular Facets tab. */
	public static function get_i18n(): array {
		return require dirname( __DIR__ ) . '/i18n/admin-facet-usage.php';
	}

	/**
	 * Answer a lifecycle action with the new tab state.
	 *
	 * @param array|WP_Error $result
	 */
	private static function send_lifecycle( $result ): void {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'state'   => self::get_bootstrap_state(),
				),
				'xfacets_facet_usage_disclosure_required' === $result->get_error_code() ? 422 : 500
			);
		}

		wp_send_json_success( array( 'state' => self::get_bootstrap_state() ) );
	}

	private static function authorized( array $input ): bool {
		return current_user_can( 'manage_options' )
			&& isset( $input['_xfacets_nonce'] ) && is_string( $input['_xfacets_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $input['_xfacets_nonce'] ) ), 'xfacets' );
	}

	private static function require_authorized( array $input ): void {
		if ( ! self::authorized( $input ) ) {
			wp_send_json_error(
				array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ),
				403
			);
		}
	}

	private static function send_invalid( WP_Error $error ): void {
		wp_send_json_error(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			),
			422
		);
	}

	/** A stable code only; no database detail reaches the browser. */
	private static function send_read_error(): void {
		wp_send_json_error(
			array(
				'code'    => 'xfacets_facet_usage_read_failed',
				'message' => __( 'The Popular Facets report is temporarily unavailable.', 'xfacets' ),
			),
			500
		);
	}

	private static function invalid(): WP_Error {
		return new WP_Error( 'xfacets_facet_usage_invalid_report', __( 'The facet usage report selection is invalid.', 'xfacets' ) );
	}

	private static function scalar_input( $value ): string {
		return is_scalar( $value ) ? (string) wp_unslash( $value ) : '';
	}

	/** A positive decimal integer without sign, padding or exponent; anything else is rejected. */
	private static function integer_input( $value ): ?int {
		$value = self::scalar_input( $value );

		return 1 === preg_match( '/^[1-9][0-9]{0,14}$/D', $value ) ? (int) $value : null;
	}
}

XFacets_Admin_Facet_Usage::init();

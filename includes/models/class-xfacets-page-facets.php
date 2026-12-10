<?php
/**
 * Facets + product query for the currently loaded page.
 *
 * @package XFacets/Models
 */

namespace XFacets\Models;

use XFacets\Datastores\XFacets_Products_Datastore;
use XFacets\Debug\XFacets_Search_Diagnostic_Event;
use XFacets\Enums\XFacets_Enum_Facet_Display_Type;
use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the facets that apply to the current page (always the site's Filters, see
 * `xfacets_get_site_filter_form_id()`), reads their selected values from the URL, queries Elasticsearch (or WP_Query, via `XFacets_Products_Datastore`) for
 * matching products, and populates each facet's term values/counts from the response.
 *
 * Used by both `XFacets_REST_Search_Controller` (`GET /xfacets/v1/search/products`, every facet
 * interaction) and `XFacets_Woocommerce::set_woocommerce_loop_from_page_facets()` (initial page
 * load). Both read the request the same way, which is what keeps the first paint and the first
 * interaction from disagreeing.
 *
 * @since 1.0.0
 */
class XFacets_Page_Facets {

	/**
	 * Facets that apply to the current page, keyed by slug. Lazy-loaded by `get_facets()`.
	 *
	 * @var XFacets_Facet[]
	 */
	public $facets = array();

	/**
	 * The site's Filters as a one-element list, see `get_form_ids()`. Lazy-loaded.
	 *
	 * @var int[]|null
	 */
	private $form_ids = null;

	/**
	 * Hooks whose wrong-return warning was already raised in this request.
	 *
	 * @var array<string, bool>
	 */
	private static $warned = array();

	/**
	 * Query products based on the URL facets.
	 *
	 * @param array $args Overrides merged into the request, see `query_cache_server_from_request()`.
	 *
	 * @return XFacets_Cache_Server_Res|XFacets_Submitted_Listing|\WP_Error
	 */
	public function query( $args = array() ) {
		// The site's Filters and the URL.
		$this->set_facets_selected_values_from_request();

		list( $result, $request ) = $this->query_cache_server_from_request( $args );
		if ( $result instanceof XFacets_Submitted_Listing ) {
			// Exact lexical facet work is separate from this unknown-total ranking. Legacy listing
			// hooks and Search Analytics cannot describe it without inventing catalogue facts.
			$execution = self::get_execution_snapshot( $result->lexical_facets );
			$this->set_facets_data_from_server_query( $result->lexical_facets );
			$context = self::get_listing_context( $execution, $request, isset( $args['analytics_rest_request'] ) && true === $args['analytics_rest_request'] );
			if ( null !== $context ) {
				foreach ( $this->get_facets() as $facet ) {
					XFacets_Facet_Values_Filter::apply( $facet, $context );
				}
			}
			return $result;
		}

		// How the listing was executed, copied before any listener can touch the result object.
		$execution = self::get_execution_snapshot( $result );

		/**
		 * Fires after the product query of a storefront listing, before facet values are hydrated.
		 *
		 * Lexical listings only; the separate opt-in hybrid ranking does not emit this count contract.
		 * Runs for the Shop page, the results shortcode or block and every REST refinement, on either
		 * backend, and before Search Analytics records the response. The result object is mutable and
		 * facets and analytics read it afterwards. The plugin's own WooCommerce loop setup is attached to
		 * this action, so removing all its callbacks leaves the product grid without totals.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed,wordpress
		 * @xfacets-surface page,rest
		 * @xfacets-source-since 1.0.0 342f135a
		 *
		 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Res $result Query result.
		 */
		do_action( 'xfacets_after_page_facets_query', $result );
		$this->set_facets_data_from_server_query( $result );

		// Local to this call: a nested or later query builds its own.
		$context = self::get_listing_context( $execution, $request, isset( $args['analytics_rest_request'] ) && true === $args['analytics_rest_request'] );
		if ( null !== $context ) {
			foreach ( $this->get_facets() as $facet ) {
				XFacets_Facet_Values_Filter::apply( $facet, $context );
			}
		}

		// The functional result and facet hydration are complete. Analytics is deliberately
		// best-effort: its return value cannot replace or modify the storefront response.
		\XFacets_Search_Analytics_Runtime::instance()->record_response( $result );

		if ( null !== $context ) {
			$search = self::get_search_summary( $result, $request, $context, $execution );

			/**
			 * Fires after a storefront product listing was resolved and its facets hydrated.
			 *
			 * Lexical listings only; hybrid rankings with unknown totals do not emit this contract.
			 * Observational. Fires once per successful listing query of the Shop page, the results
			 * shortcode or block (`page`) and every REST refinement (`rest`), on managed search and
			 * on the WordPress fallback, after facet values and the best-effort Search Analytics
			 * step; zero matches still fire. It does not fire when both engines failed, nor for the
			 * facet-order visibility probe, Trending verification or autosuggest. Engine, fallback
			 * reason and language are recorded when the query ran, before
			 * `xfacets_after_page_facets_query` listeners. The argument is a copy: changing it
			 * changes nothing. It carries no search text, selections, product IDs,
			 * URL or internal identifiers. PHP does not run on page or edge cache hits, so this is
			 * not a page-view count. Callbacks run inside the storefront request: defer slow
			 * external calls.
			 *
			 * @since 0.1.18
			 * @xfacets-stability public
			 * @xfacets-backend managed,wordpress
			 * @xfacets-surface page,rest
			 *
			 * @param array $search {
			 *     Listing summary.
			 *
			 *     @type int    $contract        1.
			 *     @type string $surface         `page` or `rest`.
			 *     @type string $engine          `managed` or `wordpress`.
			 *     @type string $fallback_reason `none`, `filter_mode`, `force_wp`, `http_error`,
			 *                                   `transport_error`, `payload_error` or
			 *                                   `query_budget` (the managed query exceeded the
			 *                                   gateway's bounds and was not sent; not an
			 *                                   incident; since XFT-213).
			 *     @type int    $count           Matching products, at least 0.
			 *     @type string $count_relation  `eq` (exact), `gte` (lower bound) or `unknown`.
			 *     @type int    $page            1-based page.
			 *     @type int    $per_page        Page size; -1 when the caller asked for every product.
			 *     @type string $sort            Effective `<order_by>-<order>`, for example `price-asc`.
			 *     @type string $language        Canonical catalogue language the engine searched with,
			 *                                   '' when it had none.
			 *     @type bool   $search_active   Whether a keyword (Search Bar or Search facet) applied.
			 * }
			 */
			do_action( 'xfacets_after_product_search', $search );
		}

		return $result;
	}

	/**
	 * The engine, fallback reason, language and locale the datastore and the engine recorded on
	 * the result, as plain values; null when the query produced no datastore listing (a final
	 * `WP_Error`, say) and neither public hook runs.
	 *
	 * Taken right after the query, so `xfacets_after_page_facets_query` listeners changing the
	 * result object, or the ambient language, cannot change what the hooks report.
	 *
	 * @param XFacets_Cache_Server_Res|\WP_Error $result Query result.
	 * @return array{engine:string,fallback_reason:string,language:string,locale:string}|null
	 */
	private static function get_execution_snapshot( $result ) {
		if (
			! $result instanceof XFacets_Cache_Server_Res
			|| ! in_array( $result->search_engine, array( 'managed', 'wordpress' ), true )
			|| null === self::public_fallback_reason( $result->search_fallback_reason )
		) {
			return null;
		}

		return array(
			'engine'          => $result->search_engine,
			'fallback_reason' => 'managed' === $result->search_engine ? 'none' : (string) self::public_fallback_reason( $result->search_fallback_reason ),
			'language'        => $result->search_language,
			'locale'          => $result->search_locale,
		);
	}

	/**
	 * Context shared by `xfacets_facet_values` and `xfacets_after_product_search`, or null when
	 * neither runs.
	 *
	 * Built from the execution snapshot and the request that was executed, never from the URL
	 * again, from diagnostics or from another language resolution.
	 *
	 * @param array|null                    $execution Execution snapshot.
	 * @param XFacets_Cache_Server_Req|null $request   Executed request.
	 * @param bool                          $rest      Whether this is a REST refinement.
	 * @return array{contract:int,surface:string,engine:string,language:string,locale:string,search_active:bool}|null
	 */
	private static function get_listing_context( $execution, $request, $rest ) {
		if ( null === $execution || ! $request instanceof XFacets_Cache_Server_Req ) {
			return null;
		}

		return array(
			'contract'      => 1,
			'surface'       => $rest ? 'rest' : 'page',
			'engine'        => $execution['engine'],
			'language'      => $execution['language'],
			'locale'        => $execution['locale'],
			'search_active' => self::is_search_active( $request ),
		);
	}

	/**
	 * The `xfacets_after_product_search` payload: scalars from the executed request and result.
	 *
	 * @param XFacets_Cache_Server_Res $result    Query result.
	 * @param XFacets_Cache_Server_Req $request   Executed request.
	 * @param array                    $context   Listing context.
	 * @param array                    $execution Execution snapshot.
	 * @return array
	 */
	private static function get_search_summary( XFacets_Cache_Server_Res $result, XFacets_Cache_Server_Req $request, array $context, array $execution ) {
		$limit  = (int) $request->limit;
		$offset = max( 0, (int) $request->offset );

		return array(
			'contract'        => 1,
			'surface'         => $context['surface'],
			'engine'          => $context['engine'],
			'fallback_reason' => $execution['fallback_reason'],
			'count'           => max( 0, (int) $result->count ),
			'count_relation'  => in_array( $result->count_rel, array( 'eq', 'gte' ), true ) ? $result->count_rel : 'unknown',
			'page'            => $limit > 0 ? intdiv( $offset, $limit ) + 1 : 1,
			'per_page'        => $limit,
			'sort'            => (string) $request->sort,
			'language'        => $context['language'],
			'search_active'   => $context['search_active'],
		);
	}

	/**
	 * Public `fallback_reason` of `xfacets_after_product_search` for an internal reason, or null.
	 *
	 * @param string $reason An `XFacets_Search_Diagnostic_Event::FALLBACK_*` value.
	 * @return string|null
	 */
	private static function public_fallback_reason( $reason ) {
		$reasons = array(
			XFacets_Search_Diagnostic_Event::FALLBACK_NONE => 'none',
			XFacets_Search_Diagnostic_Event::FALLBACK_FILTER_MODE => 'filter_mode',
			XFacets_Search_Diagnostic_Event::FALLBACK_FORCE_WP => 'force_wp',
			XFacets_Search_Diagnostic_Event::FALLBACK_HTTP_ERROR => 'http_error',
			XFacets_Search_Diagnostic_Event::FALLBACK_TRANSPORT_ERROR => 'transport_error',
			XFacets_Search_Diagnostic_Event::FALLBACK_PAYLOAD_ERROR => 'payload_error',
			XFacets_Search_Diagnostic_Event::FALLBACK_QUERY_BUDGET => 'query_budget',
		);

		return $reasons[ $reason ] ?? null;
	}

	/**
	 * Whether the executed request applied a keyword: the Search Bar query or a Search facet value.
	 *
	 * @param XFacets_Cache_Server_Req $request Executed request.
	 * @return bool
	 */
	private static function is_search_active( XFacets_Cache_Server_Req $request ) {
		if ( is_scalar( $request->search ) && '' !== trim( (string) $request->search ) ) {
			return true;
		}

		foreach ( (array) $request->facets as $facet ) {
			if ( ! $facet instanceof XFacets_Facet || XFacets_Enum_Facet_Type::SEARCH !== $facet->get_type() ) {
				continue;
			}
			foreach ( (array) $facet->selected_values as $value ) {
				if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The facets of the site's Filters, keyed by slug, with an invalid display type left out.
	 *
	 * The same for the Shop page, a results or filter shortcode/block, the PHP helper and every
	 * REST refinement: no page content is scanned and no other form is merged, so first paint
	 * and refinement always query the same facets. Page context (a hidden category pin, the
	 * catalogue language, a keyword) comes from the request, not from the configuration.
	 * Facets can be overridden if sent.
	 *
	 * @return XFacets_Facet[]
	 */
	public function get_facets() {
		if ( empty( $this->facets ) ) {
			foreach ( $this->get_form_ids() as $form_id ) {
				foreach ( xfacets_get_filter_form( $form_id )->get_facets() as $facet ) {
					if ( ! XFacets_Enum_Facet_Display_Type::isValidValue( $facet->get_display_type() ) ) {
						continue;
					}
					$this->facets[ $facet->get_slug() ] = $facet;
				}
			}
		}
		return $this->facets;
	}

	/**
	 * The filter form this request resolves, which is what a category scope is keyed by.
	 *
	 * Always the site's Filters, on every surface: several shortcode or block placements on one
	 * page share them and the listing, and a REST refinement resolves the same form as the page
	 * that issued it. Empty when the site has no Filters (none configured, or deleted).
	 *
	 * @return int[] The site's Filters ID, or nothing.
	 */
	public function get_form_ids() {
		if ( null === $this->form_ids ) {
			$form_id        = xfacets_get_site_filter_form_id();
			$this->form_ids = $form_id > 0 ? array( $form_id ) : array();
		}

		return $this->form_ids;
	}

	/**
	 * Load the selected values present in the URL get params in the $facets var.
	 *
	 * @return void
	 */
	private function set_facets_selected_values_from_request() {
		foreach ( $this->get_facets() as &$facet ) {
			$facet->set_selected_values_from_request();
		}
	}

	/**
	 * Build a `XFacets_Cache_Server_Req` from the current page's facets/URL and run it
	 * through `XFacets_Products_Datastore::get_products()`.
	 *
	 * @param array $args Optional overrides for `page`/`limit`/`offset` (e.g. `['limit' => -1]`
	 *                     to fetch all matching product IDs, used by `XFacets_Woocommerce`).
	 *
	 * @return array{0: XFacets_Cache_Server_Res|\WP_Error, 1: XFacets_Cache_Server_Req} Result and executed request.
	 */
	private function query_cache_server_from_request( $args = array() ) {
		$page     = xfacets_get_requested_page();
		$per_page = xfacets_get_products_per_page();

		$args = wp_parse_args(
			$args,
			array(
				'page'                   => $page,
				'limit'                  => $per_page,
				'offset'                 => ( $page - 1 ) * $per_page,
				'analytics_rest_request' => false,
			)
		);

		// $limit = get_option( 'posts_per_page' );

		$store = new XFacets_Products_Datastore();

		$search = $this->get_global_search_from_request();
		$sort   = $this->map_url_sort_to_server( null !== $search );

		$req           = new XFacets_Cache_Server_Req();
		$req->force_wp = self::request_forces_wordpress_engine();
		$req->offset   = $args['offset'];
		$req->sort     = $sort;
		$req->limit    = $args['limit'];
		$req->search   = $search;
		// The shared page/REST reader selects global text; facet values never enter this seam.
		$req->submitted_search    = $search;
		$req->analytics_candidate = \XFacets_Search_Analytics_Runtime::instance()->candidate_from_request(
			$search,
			(int) $args['page'],
			(int) $args['offset'],
			true === $args['analytics_rest_request']
		);

		// We need all UI facets so we can do aggs on them.
		$req->facets = $this->get_facets();

		/**
		 * Filters the internal request object of a storefront listing before the backend is chosen.
		 *
		 * Runs for the Shop page, the results shortcode or block and every REST refinement. Callbacks
		 * receive the mutable internal request, including the raw keyword, `force_wp`, facets and the
		 * analytics candidate; the WordPress fallback ignores the managed-only `filter`, `query` and
		 * `aggs` members. Return the same object or another `XFacets_Cache_Server_Req` (a subclass
		 * included). Any other return keeps the original object, with the changes callbacks already
		 * made to it, and warns once per request.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed,wordpress
		 * @xfacets-surface page,rest
		 * @xfacets-source-since 1.0.0 a8611188
		 *
		 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Req $req Internal, mutable request object.
		 * @return \XFacets\Models\CacheServers\XFacets_Cache_Server_Req Request object.
		 */
		$filtered = apply_filters( 'xfacets_page_request', $req );
		if ( $filtered instanceof XFacets_Cache_Server_Req ) {
			$req = $filtered;
		} else {
			self::warn_once( 'xfacets_page_request', 'Callbacks must return an XFacets_Cache_Server_Req; the original request was kept.' );
		}

		return array( $store->get_products( $req ), $req );
	}

	/**
	 * Raise a `_doing_it_wrong()` notice for a hook once per request.
	 *
	 * @param string $hook    Hook name.
	 * @param string $message Message.
	 * @return void
	 */
	private static function warn_once( $hook, $message ) {
		if ( isset( self::$warned[ $hook ] ) ) {
			return;
		}

		self::$warned[ $hook ] = true;
		_doing_it_wrong( esc_html( $hook ), esc_html( $message ), '' );
	}

	/**
	 * Whether the current request may force the WordPress SQL engine with `force-wp`.
	 *
	 * This used to be `! empty( $_REQUEST['force-wp'] )` on an endpoint registered for
	 * `wp_ajax_nopriv`, which let any visitor append `force-wp=1` and trade one cheap
	 * Elasticsearch call for the full SQL path — the product query, a `COUNT(DISTINCT)`, and one
	 * aggregation query per facet. On a large catalogue that is a free load amplifier.
	 *
	 * `manage_woocommerce` rather than `view_query_monitor`: the latter is registered by the
	 * Query Monitor plugin and removed on its deactivation, so gating on it would leave the
	 * switch dead on exactly the client sites where an engine problem needs diagnosing.
	 *
	 * @return bool
	 */
	public static function request_forces_wordpress_engine() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only diagnostic query toggle gated by manage_woocommerce below.
		if ( empty( $_REQUEST['force-wp'] ) ) {
			return false;
		}

		return function_exists( 'current_user_can' ) && current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Read and normalize the reserved global catalog query parameter.
	 *
	 * The value is deliberately independent from the configurable facet prefix. Search facets
	 * continue to read their own `f_<slug>` values through `set_selected_values_from_request()`.
	 *
	 * @return string|null
	 */
	private function get_global_search_from_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront search query URL parameter.
		if ( ! isset( $_REQUEST['xfacets_q'] ) || ! is_scalar( $_REQUEST['xfacets_q'] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront search query URL parameter.
		return self::normalize_search_text( sanitize_text_field( wp_unslash( (string) $_REQUEST['xfacets_q'] ) ) );
	}

	/**
	 * Normalize one unslashed keyword the way the storefront reads `xfacets_q`: sanitized, inner
	 * whitespace collapsed, trimmed and cut to 100 characters. Shared with the site MCP tools so
	 * an agent's keyword reaches the query builders exactly as a shopper's would.
	 *
	 * @param string $raw Unslashed keyword.
	 * @return string|null Null when nothing is left.
	 */
	public static function normalize_search_text( string $raw ): ?string {
		$search = sanitize_text_field( $raw );
		$search = preg_replace( '/\s+/u', ' ', trim( $search ) );

		if ( '' === $search ) {
			return null;
		}

		return function_exists( 'mb_substr' ) ? mb_substr( $search, 0, 100 ) : substr( $search, 0, 100 );
	}

	/**
	 * Map the URL's `sort` query var to the value the query builder expects
	 * (e.g. `price` → `price-asc`).
	 *
	 * In search mode an absent `sort` means relevance, because ordering a keyword search by
	 * catalog position throws away the ranking the search was run for. A sort the visitor picked
	 * explicitly always wins — entering a query must not silently undo their choice.
	 *
	 * Outside search mode the empty return is preserved deliberately: it means "no explicit ES
	 * sort", which is the existing archive behaviour and not something this feature should change.
	 *
	 * @param bool $is_search_mode Whether a non-empty `xfacets_q` is present.
	 * @return string
	 */
	private function map_url_sort_to_server( $is_search_mode = false ) {
		$sort = xfacets_get_requested_sort();
		switch ( $sort ) {
			case 'price':
				$sort = 'price-asc';
				break;
		}

		if ( '' === (string) $sort && $is_search_mode ) {
			return 'relevance-desc';
		}

		return $sort;
	}

	/**
	 * After we get the server response, we set the facets values
	 * (which includes the count of terms based on the server aggs)
	 *
	 * @param XFacets_Cache_Server_Res $server_result
	 *
	 * @return void
	 * @throws \Exception
	 */
	private function set_facets_data_from_server_query( $server_result ) {

		// $this->xfacets_data['count'] = $server_result->count;
		if ( is_wp_error( $server_result ) ) {
			return;
		}
		foreach ( $this->get_facets() as $facet_slug => $facet ) {
			$facet->set_facet_items( $server_result );
		}

		// After every facet built its rows: one batch for both engines, the first paint and REST.
		\XFacets_Swatch_Resolver::decorate( $this->get_facets() );
	}
}

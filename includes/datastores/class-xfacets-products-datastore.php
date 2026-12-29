<?php
/**
 * Product search/filter datastore.
 *
 * @package XFacets/Datastores
 */

namespace XFacets\Datastores;

use XFacets\Debug\XFacets_Search_Diagnostic_Event;
use XFacets\Debug\XFacets_Search_Diagnostics;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;
use XFacets_Admin_Settings;
use XFacets_WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Entry point for product search/filter queries. Normalizes the request's sort order,
 * delegates to `XFacets_Product_Query_Builder` for the Elasticsearch query, and falls
 * back to `XFacets_WP_Query` when ES querying is disabled, not applicable to the
 * request, or fails.
 *
 * @since 1.0.0
 */
class XFacets_Products_Datastore {

	/**
	 * Query for products, via Elasticsearch or fallback to `WP_Query`.
	 *
	 * Normalizes `$req->sort` to a valid `<order_by>-<order>` pair (defaulting to
	 * `relevance-desc` when unset or unrecognized), then queries Elasticsearch unless
	 * `$req->force_wp` is set or the site's `filter_mode` setting isn't `elastic-search`.
	 * Falls back to `XFacets_WP_Query` when Elasticsearch isn't used or returns an error.
	 *
	 * @param XFacets_Cache_Server_Req $req
	 *
	 * @return XFacets_Cache_Server_Res|\XFacets\Models\XFacets_Submitted_Listing|\WP_Error
	 */
	public function get_products( $req ) {

		// get our query builder, currently only products
		$query_builder = xfacets_factory_create_query_builder( 'product' );
		$req->fields   = 'ids';

		// Preserve non-relevance intent before legacy normalization can map it back to score.
		if ( ! in_array( $req->sort, array( '', 'relevance', 'relevance-desc' ), true ) ) {
			$req->submitted_search = null;
		}

		if ( empty( $req->sort ) ) {
			$req->sort = 'relevance';
		}

		if ( stripos( $req->sort, '-' ) === false ) {
			$req->sort .= '-desc';
		}
		list( $order_by, $order ) = explode( '-', $req->sort );

		$available_order_by = array( 'relevance', 'price', 'published', 'latest' );
		if ( ! in_array( $order_by, $available_order_by ) ) {
			$order_by = current( $available_order_by );
		}

		$available_order = array( 'desc', 'asc' );
		if ( ! in_array( $order, $available_order ) ) {
			$order = 'asc';
		}

		$req->sort = $order_by . '-' . $order;

		// $req->filter -> hidden products don't get indexed

		// Request-scoped and inert unless an administrator explicitly enabled the Query Debugger.
		if ( class_exists( 'XFacets_Query_Debugger' ) ) {
			\XFacets_Query_Debugger::begin( $req );
		}
		$settings = XFacets_Admin_Settings::get_settings()['general'];
		if ( null === $req->match_variations ) {
			$req->match_variations = ! empty( $settings['product']['match_variations'] );
		}
		// Expand descendant pins and resolve contextual facets on runtime props only, for both
		// engines and every caller (page, REST, the order-visibility probe). Selections stay as
		// received.
		if ( is_array( $req->facets ) ) {
			\XFacets_Facet_Context::resolve( $req->facets );
		}
		$req = $query_builder->map_facets_to_server_req( $req );
		$req = $query_builder->map_aggs_for_server( $req );

		$res           = false;
		$managed_error = null;
		$filter_mode   = $settings['product']['filter_mode'];

		// One correlation id per logical search, created here because this is the only layer
		// that sees both branches. Passed down explicitly rather than parked in a global, so
		// two searches in the same request — or a nested one — cannot merge their diagnostics.
		$diagnostics   = XFacets_Search_Diagnostics::instance();
		$diagnostic_id = $diagnostics->new_id();

		$diagnostics->open(
			$diagnostic_id,
			array(
				'filter_mode' => $filter_mode,
				'force_wp'    => ! empty( $req->force_wp ),
			)
		);

		// Choosing WordPress is a configuration decision, not an incident. Separating the two
		// here is what keeps a deliberately WP-mode site from painting the panel red.
		$fallback_reason = XFacets_Search_Diagnostic_Event::FALLBACK_NONE;

		if ( $filter_mode != 'elastic-search' ) {
			$fallback_reason = XFacets_Search_Diagnostic_Event::FALLBACK_FILTER_MODE;
		} elseif ( $req->force_wp ) {
			$fallback_reason = XFacets_Search_Diagnostic_Event::FALLBACK_FORCE_WP;
		} else {
			$res = $query_builder->query( $req, $diagnostic_id );

			// An explicit submitted operation is attempted once. A refusal must not trigger a
			// second lexical/native query or turn an unsupported ranking into catalogue totals.
			if ( $req->submitted_search_attempted && is_wp_error( $res ) ) {
				$data = $res->get_error_data();
				$res->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'submitted_listing' => true ) ) );
				$diagnostics->close( $diagnostic_id );
				return $res;
			}
			if ( $res instanceof \XFacets\Models\XFacets_Submitted_Listing ) {
				$res->lexical_facets->search_engine          = 'managed';
				$res->lexical_facets->search_fallback_reason = XFacets_Search_Diagnostic_Event::FALLBACK_NONE;
				$diagnostics->close( $diagnostic_id );
				return $res;
			}

			if ( is_wp_error( $res ) && self::is_query_budget_error( $res ) ) {
				// The final Query DSL exceeds the gateway's bounds and was never sent: WordPress
				// serves this listing by choice, not because something failed.
				$managed_error   = $res;
				$fallback_reason = XFacets_Search_Diagnostic_Event::FALLBACK_QUERY_BUDGET;
				if ( $req->record_budget_log && class_exists( 'XFacets_Query_Budget_Log' ) ) {
					\XFacets_Query_Budget_Log::record( is_array( $req->facets ) ? $req->facets : array(), (array) $res->get_error_data() );
				}
			} elseif ( is_wp_error( $res ) ) {
				$managed_error = $res;
				// Gateway errors retain a stable semantic code and may carry only the allowlisted
				// upstream HTTP status needed to classify the storefront fallback.
				$error_data      = $res->get_error_data();
				$has_http_status = is_array( $error_data ) && 0 < (int) ( $error_data['status'] ?? 0 );
				$fallback_reason = $has_http_status
					? XFacets_Search_Diagnostic_Event::FALLBACK_HTTP_ERROR
					: XFacets_Search_Diagnostic_Event::FALLBACK_TRANSPORT_ERROR;
			} elseif ( $res && '' !== $res->payload_error ) {
				// Elasticsearch answered 2xx with something that is not a search result. Before
				// this, that rendered as an empty product grid and looked like "no matches" —
				// indistinguishable from a working search over an empty catalogue.
				//
				// Only this call site reacts. The autosuggest REST endpoint and the admin
				// verifier read `payload_error` and choose not to, because neither has a
				// fallback to offer and neither should start erroring in the storefront.
				$fallback_reason = XFacets_Search_Diagnostic_Event::FALLBACK_PAYLOAD_ERROR;
				$res             = false;
			} elseif ( $res instanceof XFacets_Cache_Server_Res && $res->managed_transport && 'gateway' === $res->product_transport ) {
				// Internal-only handoff to the post-result recorder. A fallback response never
				// receives these fields, so origin cannot be inferred from a zero count. The
				// The semantic Analytics endpoint never receives physical product-index identity.
				$res->analytics_candidate = $req->analytics_candidate;
			}
		}

		$engine          = 'managed';
		$recorded_reason = XFacets_Search_Diagnostic_Event::FALLBACK_NONE;

		// fallback to WP
		if ( ! $res || is_wp_error( $res ) ) {
			$wp_query = new XFacets_WP_Query();
			$res      = $wp_query->query( $req, $diagnostic_id, $fallback_reason );

			// A managed attempt that returned neither a result nor an error still failed in
			// transport. Only the result metadata says so; the diagnostics keep their reason.
			$engine          = 'wordpress';
			$recorded_reason = XFacets_Search_Diagnostic_Event::FALLBACK_NONE === $fallback_reason
				? XFacets_Search_Diagnostic_Event::FALLBACK_TRANSPORT_ERROR
				: $fallback_reason;
		}

		// Recorded on the result itself, so it belongs to this query alone and does not depend on
		// diagnostics being enabled.
		if ( $res instanceof XFacets_Cache_Server_Res ) {
			$res->search_engine          = $engine;
			$res->search_fallback_reason = $recorded_reason;
		}

		if ( class_exists( 'XFacets_Query_Debugger' ) && '' !== $req->debugger_id ) {
			// A WordPress-served listing never ran the managed-only filter; show the generated body
			// it would have started from, without changing the request.
			if ( ! \XFacets_Query_Debugger::has_generated( $req ) ) {
				\XFacets_Query_Debugger::generated( $req, $query_builder->generate_query_dsl_body( $req ) );
			}
			\XFacets_Query_Debugger::finish( $req, $res, $fallback_reason, $managed_error );
		}
		$diagnostics->close( $diagnostic_id );

		return $res;
	}

	/**
	 * Whether the managed attempt was refused before transport by the Query DSL budget: the
	 * client's budget error, without an HTTP status.
	 *
	 * @param \WP_Error $error
	 *
	 * @return bool
	 */
	private static function is_query_budget_error( $error ) {
		$data = $error->get_error_data();

		return class_exists( 'XFacets_Query_DSL_Budget' )
			&& \XFacets_Query_DSL_Budget::ERROR_CODE === $error->get_error_code()
			&& ! ( is_array( $data ) && 0 < (int) ( $data['status'] ?? 0 ) );
	}
}

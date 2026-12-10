<?php
/**
 * Facet value counts of one category and selection, as the storefront would compute them.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Datastores\XFacets_Products_Datastore;
use XFacets\Debug\XFacets_Search_Diagnostic_Event;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;

/**
 * Runs the storefront's own product query — the default form's facets, the category pinned in its
 * scope category facet, an optional selection and keyword — through the products datastore, in
 * the requested language and independently of the current request, the way the facet-order
 * visibility probe does. Same builders, same public `xfacets_search_query_dsl` filter, same
 * budget check, gateway and WordPress fallback.
 *
 * It does not go through `XFacets_Page_Facets::query()`: no `xfacets_page_request`, no
 * `xfacets_after_*` actions, no Search Analytics, and no budget-log row. Product IDs of the result
 * are never returned. When the managed engine was configured but did not answer, the WordPress
 * fallback's buckets are discarded and the result is `unavailable`, never zero counts.
 */
final class XFacets_Facet_Count_Reader {

	const MAX_FACETS = 128;

	const MAX_BUCKETS = 100;

	const MAX_LABEL = 80;

	const MAX_VALUE = 100;

	/**
	 * @param string      $language  Validated canonical language.
	 * @param array       $category  `{term_id, slug, name}` from `XFacets_Site_Input::category()`.
	 * @param array       $selection slug => values from `XFacets_Site_Input::selection()`.
	 * @param string|null $search    Normalized keyword or null.
	 * @param array|null  $facets    slug => facet of the default form; read from the form when null.
	 * @return array|WP_Error `{engine, fallback_reason, source, unavailable_reason?, total,
	 *                        total_relation, facets, truncated, labels_truncated}` or
	 *                        `xfacets_site_no_category_facet`.
	 */
	public static function read( string $language, array $category, array $selection, ?string $search, ?array $facets = null ) {
		$facets = self::clone_facets( $facets ?? self::form_facets() );
		$scope  = self::scope_facet( $facets );
		if ( null === $scope ) {
			return XFacets_Site_Input::error( 'no_category_facet' );
		}
		$scope->selected_values = array( (string) $category['slug'] );
		foreach ( $selection as $slug => $values ) {
			$facets[ $slug ]->set_selected_values_from_input( $values );
		}

		$managed = self::managed_configured();
		if ( $managed ) {
			$refusal = self::managed_refusal();
			if ( null !== $refusal ) {
				return self::unavailable( $refusal, 'wordpress', XFacets_Search_Diagnostic_Event::FALLBACK_TRANSPORT_ERROR );
			}
		}

		$request                      = new XFacets_Cache_Server_Req();
		$request->force_wp            = false;
		$request->offset              = 0;
		$request->limit               = 1; // Never 0: the body builder turns 0 into 10000.
		$request->sort                = null === $search ? '' : 'relevance-desc';
		$request->search              = $search;
		$request->analytics_candidate = null;
		$request->record_budget_log   = false;
		$request->facets              = $facets;

		$forced   = static fn(): string => $language;
		$observed = array(
			'sent'   => false,
			'status' => null,
		);
		$client   = self::client();
		$previous = null;
		// Which side of the transport a managed failure happened on; the datastore keeps only its
		// fallback reason. Chains to whatever observer was installed before.
		$previous = $client->observe_search(
			static function ( string $event, array $data ) use ( &$observed, &$previous ): void {
				if ( 'sent' === $event ) {
					$observed['sent'] = true;
				} elseif ( 'received' === $event ) {
					$observed['status'] = (int) ( $data['status'] ?? 0 );
				}
				if ( is_callable( $previous ) ) {
					$previous( $event, $data );
				}
			}
		);
		add_filter( 'xfacets_current_catalog_language', $forced, PHP_INT_MAX );
		try {
			$result = ( new XFacets_Products_Datastore() )->get_products( $request );
		} finally {
			remove_filter( 'xfacets_current_catalog_language', $forced, PHP_INT_MAX );
			$client->observe_search( $previous );
		}

		if ( ! is_object( $result ) || is_wp_error( $result ) ) {
			return self::unavailable( 'gateway_error', 'wordpress', XFacets_Search_Diagnostic_Event::FALLBACK_TRANSPORT_ERROR );
		}

		$engine   = 'managed' === $result->search_engine ? 'managed' : 'wordpress';
		$fallback = '' === $result->search_fallback_reason ? XFacets_Search_Diagnostic_Event::FALLBACK_NONE : $result->search_fallback_reason;
		$warnings = array();
		$source   = 'managed' === $engine ? 'gateway' : 'wordpress';
		if ( 'wordpress' === $engine ) {
			if ( XFacets_Search_Diagnostic_Event::FALLBACK_FILTER_MODE === $fallback ) {
				$warnings[] = 'filter_mode_wordpress';
			} elseif ( XFacets_Search_Diagnostic_Event::FALLBACK_QUERY_BUDGET === $fallback ) {
				$warnings[] = 'query_budget';
			} else {
				return self::unavailable( self::failure_reason( $fallback, $observed ), $engine, $fallback );
			}
		}

		$rows = array();
		$cut  = false;
		foreach ( array_slice( array_values( $facets ), 0, self::MAX_FACETS ) as $facet ) {
			$facet->set_facet_items( $result );
			$rows[] = self::project( $facet, $cut );
		}

		$relation = $result->count_rel;

		return array(
			'engine'           => $engine,
			'fallback_reason'  => $fallback,
			'source'           => $source,
			'warnings'         => $warnings,
			'total'            => max( 0, (int) $result->count ),
			'total_relation'   => in_array( $relation, array( 'eq', 'gte' ), true ) ? $relation : ( 'wordpress' === $engine ? 'eq' : null ),
			'facets'           => $rows,
			'truncated'        => self::MAX_FACETS < count( $facets ) || in_array( true, array_column( $rows, 'truncated' ), true ),
			'labels_truncated' => $cut,
		);
	}

	/**
	 * The payload of a call that produced no counts.
	 *
	 * @param string $reason   Fixed `XFacets_MCP_Envelope::CODES` reason.
	 * @param string $engine   managed|wordpress — what would serve the storefront now.
	 * @param string $fallback The datastore's fallback reason code.
	 */
	public static function unavailable( string $reason, string $engine = 'managed', string $fallback = 'none' ): array {
		return array(
			'engine'             => $engine,
			'fallback_reason'    => $fallback,
			'source'             => 'unavailable',
			'unavailable_reason' => $reason,
			'warnings'           => array(),
			'total'              => null,
			'total_relation'     => null,
			'facets'             => array(),
			'truncated'          => false,
			'labels_truncated'   => false,
		);
	}

	/**
	 * Why the managed engine cannot be asked at all, without asking it: no assignment, or a
	 * gateway without the Query DSL contract (read from the
	 * client's capability cache, refreshed through one status request when it has expired — the
	 * same request the storefront search would make).
	 *
	 * @return string|null A fixed reason, or null when a managed search can be attempted.
	 */
	public static function managed_refusal(): ?string {
		$refusal = XFacets_Facet_Candidate_Reader::assignment_refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( self::client()->query_dsl_available() ) {
			return null;
		}
		$cached = get_transient( XFacets_Gateway_Client::CAPABILITIES_TRANSIENT );

		// A cached verdict says the gateway answered without the contract; otherwise the status
		// request itself failed.
		return is_array( $cached ) && false === ( $cached['query_dsl_v1'] ?? null ) ? 'query_dsl_unavailable' : 'gateway_unreachable';
	}

	/** Whether the storefront is configured for the managed engine. */
	private static function managed_configured(): bool {
		$settings = XFacets_Admin_Settings::get_settings();

		return 'elastic-search' === ( $settings['general']['product']['filter_mode'] ?? '' );
	}

	/**
	 * @param string $fallback The datastore's fallback reason.
	 * @param array  $observed `{sent, status}` seen on the transmission.
	 */
	private static function failure_reason( string $fallback, array $observed ): string {
		if ( XFacets_Search_Diagnostic_Event::FALLBACK_PAYLOAD_ERROR === $fallback || 200 === $observed['status'] ) {
			return 'gateway_invalid_response';
		}
		if ( XFacets_Search_Diagnostic_Event::FALLBACK_HTTP_ERROR === $fallback || 0 < (int) $observed['status'] ) {
			return 'gateway_rejected';
		}
		if ( $observed['sent'] ) {
			return 'gateway_unreachable';
		}

		return 'gateway_error';
	}

	/**
	 * One facet's values as `{slug, type, buckets, range, truncated}`.
	 *
	 * @param object $facet A hydrated facet.
	 * @param bool   $cut   Set when a label was shortened.
	 */
	private static function project( $facet, bool &$cut ): array {
		$values  = is_array( $facet->values ) ? $facet->values : array();
		$type    = (string) $facet->get_type();
		$range   = null;
		$buckets = array();
		if ( 'range' === $type ) {
			$bounds = array_values( $values );
			if ( 2 <= count( $bounds ) && is_numeric( $bounds[0] ) && is_numeric( $bounds[1] ) ) {
				$range = array(
					'min' => 0 + $bounds[0],
					'max' => 0 + $bounds[1],
				);
			}
			$values = array();
		}
		foreach ( $values as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['slug'] ) || ! is_scalar( $row['slug'] ) ) {
				continue;
			}
			$label     = (string) ( $row['label'] ?? $row['slug'] );
			$cut       = $cut || XFacets_MCP_Envelope::exceeds( $label, self::MAX_LABEL );
			$buckets[] = array(
				'value' => XFacets_MCP_Envelope::text( (string) $row['slug'], self::MAX_VALUE ),
				'label' => XFacets_MCP_Envelope::text( $label, self::MAX_LABEL ),
				'count' => max( 0, (int) ( $row['count'] ?? 0 ) ),
			);
		}

		return array(
			'slug'      => (string) $facet->get_slug(),
			'type'      => $type,
			'buckets'   => array_slice( $buckets, 0, self::MAX_BUCKETS ),
			'range'     => $range,
			'truncated' => self::MAX_BUCKETS < count( $buckets ),
		);
	}

	/** @return array<string, object> slug => facet of the default form, in configured order. */
	public static function form_facets(): array {
		$form   = xfacets_get_filter_form( (int) xfacets_get_default_filter_form_id() );
		$facets = $form->get_id() ? array_values( $form->get_facets() ) : array();
		usort( $facets, static fn( $left, $right ) => (int) $left->get_order() <=> (int) $right->get_order() );
		$by_slug = array();
		foreach ( $facets as $facet ) {
			$by_slug[ (string) $facet->get_slug() ] = $facet;
		}

		return $by_slug;
	}

	/**
	 * Copies: the query fills in selections and values; the form's own facets stay as read.
	 *
	 * @param array<string, object> $facets
	 * @return array<string, object>
	 */
	private static function clone_facets( array $facets ): array {
		$copies = array();
		foreach ( $facets as $slug => $facet ) {
			$copies[ $slug ] = clone $facet;
		}

		return $copies;
	}

	/**
	 * The form's scope category facet (the first top-level `product_cat` facet).
	 *
	 * @param array<string, object> $facets
	 */
	public static function scope_facet( array $facets ): ?object {
		foreach ( $facets as $facet ) {
			$row = array(
				'source'               => (string) $facet->get_source(),
				'source_value'         => (string) $facet->get_source_value(),
				'context_source_facet' => (int) $facet->get_context_source_facet(),
			);
			if ( XFacets_Facet_Scope::is_scope_category_row( $row ) ) {
				return $facet;
			}
		}

		return null;
	}

	private static function client(): XFacets_Gateway_Client {
		return xfacets()->gateway_client;
	}
}

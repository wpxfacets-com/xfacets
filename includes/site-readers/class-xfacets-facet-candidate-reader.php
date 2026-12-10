<?php
/**
 * Product taxonomies that could become facets of one category, measured in the managed index.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Indexables\Builders\XFacets_Facet_Builder_Registry;
use XFacets\Indexables\XFacets_Index_Slot_Assignment;
use XFacets\Models\Facets\XFacets_Refinement_List_Facet;

/**
 * For each candidate product taxonomy: how many products of the category carry a value, how many
 * distinct values there are and the most frequent ones, from one aggregation-only query in the
 * category's language.
 *
 * The query is plugin-owned and fixed: the fields come from the facet builders
 * (`get_es_agg_field()`), the category clause from the form's scope category facet builder
 * (same include-descendants semantics as the storefront), the visibility clause from the query
 * builder. Nothing the caller sends becomes a field, index or clause. It is sent through the
 * gateway client with its Query DSL budget check; there is no WordPress fallback and the public
 * `xfacets_search_query_dsl` filter does not apply to it.
 */
final class XFacets_Facet_Candidate_Reader {

	const MAX_TAXONOMIES = 30;

	const TOP_VALUES = 10;

	const MAX_LABEL = 80;

	const MAX_VALUE = 100;

	/** Cardinality is exact up to this many distinct values, approximate above. */
	const PRECISION_THRESHOLD = 1000;

	/** Product taxonomies that are never facet candidates: scope, internals and language plumbing. */
	const EXCLUDED = array( 'product_cat', 'product_visibility', 'product_type', 'product_shipping_class', 'language', 'term_language', 'post_translations', 'term_translations' );

	/**
	 * @param string     $language Validated canonical language.
	 * @param array      $category `{term_id, slug, name}` from `XFacets_Site_Input::category()`.
	 * @param array|null $facets   slug => facet of the default form; read from the form when null.
	 * @return array|WP_Error `{source, unavailable_reason?, products_in_category, candidates,
	 *                        truncated, labels_truncated}` or `xfacets_site_no_category_facet`.
	 */
	public static function read( string $language, array $category, ?array $facets = null ) {
		$facets = $facets ?? XFacets_Facet_Count_Reader::form_facets();
		$body   = self::body( $category, $facets );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$result = self::search( $body['body'], $language );
		if ( is_string( $result ) ) {
			return self::unavailable( $result );
		}

		$total = $result['hits']['total']['value'];
		$rows  = array();
		$cut   = false;
		foreach ( $body['candidates'] as $index => $candidate ) {
			$aggs     = $result['aggregations'];
			$values   = $aggs[ 'c' . $index . '_v' ]['buckets'] ?? null;
			$distinct = $aggs[ 'c' . $index . '_d' ]['value'] ?? null;
			$missing  = $aggs[ 'c' . $index . '_m' ]['doc_count'] ?? null;
			if ( ! is_array( $values ) || ! is_int( $distinct ) || ! is_int( $missing ) ) {
				return self::unavailable( 'gateway_invalid_response' );
			}
			$with  = max( 0, $total - $missing );
			$label = (string) $candidate['label'];
			$cut   = $cut || XFacets_MCP_Envelope::exceeds( $label, self::MAX_LABEL );
			$top   = self::top_values( $candidate['taxonomy'], $values, $language, $cut );

			$rows[] = array(
				'taxonomy'                    => $candidate['taxonomy'],
				'label'                       => XFacets_MCP_Envelope::text( $label, self::MAX_LABEL ),
				'configured'                  => null !== $candidate['facet_slug'],
				'facet_slug'                  => $candidate['facet_slug'],
				'products_with_value'         => $with,
				'coverage'                    => 0 < $total ? round( min( 1, $with / $total ), 3 ) : 0.0,
				'distinct_values'             => max( 0, $distinct ),
				'distinct_values_approximate' => self::PRECISION_THRESHOLD < $distinct,
				'top_values'                  => $top,
			);
		}

		return array(
			'source'               => 'gateway',
			'products_in_category' => $total,
			'candidates'           => $rows,
			'truncated'            => $body['truncated'],
			'labels_truncated'     => $cut,
		);
	}

	/**
	 * The aggregation-only body and the candidates it measures, in order.
	 *
	 * @param array<string, object> $facets slug => facet of the default form.
	 * @return array|WP_Error `{body, candidates: [{taxonomy, label, field, facet_slug}], truncated}`.
	 */
	public static function body( array $category, array $facets ) {
		$form_scope = XFacets_Facet_Count_Reader::scope_facet( $facets );
		$scope      = null === $form_scope ? null : clone $form_scope;
		$pin        = null === $scope ? null : XFacets_Facet_Builder_Registry::resolve( $scope );
		if ( null === $scope || null === $pin ) {
			return XFacets_Site_Input::error( 'no_category_facet' );
		}
		$scope->selected_values = array( (string) $category['slug'] );
		XFacets_Facet_Context::resolve( array( $scope ) );

		// Fields the form already filters on, so a candidate can say it is configured.
		$configured = array();
		foreach ( $facets as $slug => $facet ) {
			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			$field   = null === $builder ? null : $builder->get_es_agg_field( $facet );
			if ( null !== $field && ! isset( $configured[ $field ] ) ) {
				$configured[ $field ] = (string) $slug;
			}
		}

		$taxonomies = array();
		foreach ( get_object_taxonomies( 'product', 'objects' ) as $taxonomy ) {
			$name = (string) $taxonomy->name;
			// Attribute taxonomies are candidates whether or not their archives are public.
			if ( in_array( $name, self::EXCLUDED, true ) || ! ( $taxonomy->public || str_starts_with( $name, 'pa_' ) ) ) {
				continue;
			}
			$taxonomies[ $name ] = (string) $taxonomy->label;
		}
		ksort( $taxonomies, SORT_STRING );

		$candidates = array();
		$aggs       = array();
		foreach ( array_slice( $taxonomies, 0, self::MAX_TAXONOMIES, true ) as $name => $label ) {
			$facet = new XFacets_Refinement_List_Facet();
			$facet->set_source( str_starts_with( $name, 'pa_' ) ? XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE : XFacets_Enum_Facet_Source::TAXONOMY );
			$facet->set_source_value( $name );
			$builder = XFacets_Facet_Builder_Registry::resolve( $facet );
			$field   = null === $builder ? null : $builder->get_es_agg_field( $facet );
			if ( null === $field ) {
				continue;
			}
			$index                       = count( $candidates );
			$aggs[ 'c' . $index . '_v' ] = array(
				'terms' => array(
					'field' => $field,
					'size'  => self::TOP_VALUES,
				),
			);
			$aggs[ 'c' . $index . '_d' ] = array(
				'cardinality' => array(
					'field'               => $field,
					'precision_threshold' => self::PRECISION_THRESHOLD,
				),
			);
			$aggs[ 'c' . $index . '_m' ] = array( 'missing' => array( 'field' => $field ) );
			$candidates[]                = array(
				'taxonomy'   => $name,
				'label'      => $label,
				'field'      => $field,
				'facet_slug' => $configured[ $field ] ?? null,
			);
		}

		$filter = array( $pin->build_es_filter( $scope ), xfacets_factory_create_query_builder( 'product' )->get_catalog_visibility_filter_for_server() );

		return array(
			'body'       => array(
				'size'             => 0,
				'track_total_hits' => true,
				'query'            => array( 'bool' => array( 'filter' => $filter ) ),
				'aggs'             => array() === $aggs ? new stdClass() : $aggs,
			),
			'candidates' => $candidates,
			'truncated'  => self::MAX_TAXONOMIES < count( $taxonomies ),
		);
	}

	/** The payload of a call that measured nothing. */
	public static function unavailable( string $reason ): array {
		return array(
			'source'               => 'unavailable',
			'unavailable_reason'   => $reason,
			'products_in_category' => null,
			'candidates'           => array(),
			'truncated'            => false,
			'labels_truncated'     => false,
		);
	}

	/**
	 * Why no managed request can be made, without asking anyone: this site has no (valid)
	 * Environment / Index slot assignment.
	 *
	 * @return string|null `missing_assignment` or null.
	 */
	public static function assignment_refusal(): ?string {
		return null === XFacets_Index_Slot_Assignment::current() ? 'missing_assignment' : null;
	}

	/**
	 * Send one plugin-owned aggregation-only body through the gateway client and keep the parts
	 * this reader trusts: the exact total and the aggregations. Shared with the indexed-product
	 * reader.
	 *
	 * @param array  $body     Final `_search` body (`size` 0, `track_total_hits` true).
	 * @param string $language Canonical catalogue language (the partition searched).
	 * @return array|string The `result` (`hits.total.value` an int, `aggregations` an array), or a
	 *                      fixed `XFacets_MCP_Envelope::CODES` reason.
	 */
	public static function search( array $body, string $language ) {
		$refusal = self::assignment_refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$response = xfacets()->gateway_client->search_products( $body, $language );
		if ( is_wp_error( $response ) ) {
			return self::error_reason( $response );
		}
		$result = $response['result'] ?? null;
		if ( ! is_array( $result ) || ! is_int( $result['hits']['total']['value'] ?? null ) || ! is_array( $result['aggregations'] ?? null ) ) {
			return 'gateway_invalid_response';
		}

		return $result;
	}

	/** Fixed reason of a gateway client error; never its message. */
	public static function error_reason( WP_Error $error ): string {
		if ( XFacets_Query_DSL_Budget::ERROR_CODE === $error->get_error_code() ) {
			return 'query_budget';
		}
		$reason = XFacets_Gateway_Status_Projection::reason( $error );
		$data   = $error->get_error_data();
		if ( 'gateway_error' === $reason && is_array( $data ) && 0 < (int) ( $data['status'] ?? 0 ) ) {
			// The gateway answered with an error status and its own error code (`unauthorized`, …).
			return 'gateway_rejected';
		}

		return $reason;
	}

	/**
	 * The most frequent values with their term names in the requested language.
	 *
	 * @param array $buckets Terms aggregation buckets.
	 * @param bool  $cut     Set when a label was shortened.
	 */
	private static function top_values( string $taxonomy, array $buckets, string $language, bool &$cut ): array {
		$counts = array();
		foreach ( array_slice( $buckets, 0, self::TOP_VALUES ) as $bucket ) {
			if ( is_array( $bucket ) && is_scalar( $bucket['key'] ?? null ) && is_int( $bucket['doc_count'] ?? null ) ) {
				$counts[ (string) $bucket['key'] ] = $bucket['doc_count'];
			}
		}
		if ( array() === $counts ) {
			return array();
		}

		$args     = array(
			'taxonomy'   => $taxonomy,
			'slug'       => array_map( 'strval', array_keys( $counts ) ),
			'hide_empty' => false,
		);
		$provider = XFacets_Site_Input::provider_language( $language );
		if ( '' !== $provider && 'polylang' === xfacets_get_catalog_language_adapter() ) {
			$args['lang'] = $provider;
		}
		$names = array();
		$terms = get_terms( $args );
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$names[ (string) $term->slug ] = wp_specialchars_decode( (string) $term->name, ENT_QUOTES );
			}
		}

		$top = array();
		foreach ( $counts as $slug => $count ) {
			$label = $names[ (string) $slug ] ?? (string) $slug;
			$cut   = $cut || XFacets_MCP_Envelope::exceeds( $label, self::MAX_LABEL );
			$top[] = array(
				'value' => XFacets_MCP_Envelope::text( (string) $slug, self::MAX_VALUE ),
				'label' => XFacets_MCP_Envelope::text( $label, self::MAX_LABEL ),
				'count' => max( 0, $count ),
			);
		}

		return $top;
	}
}

<?php
/**
 * The site's Filters configuration for the site MCP tools.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

/**
 * Facets of the site's Filters (the default filter form) in configured order, with labels in the
 * requested language. Configuration only: no facet values, counts or products.
 */
final class XFacets_Filter_Config_Reader {

	const MAX_FACETS = 128;

	const MAX_LABEL = 120;

	/**
	 * @param string $language Validated canonical language.
	 * @return array `{form_id, form_exists, facets, truncated, labels_truncated}`.
	 */
	public static function read( string $language ): array {
		$form_id = (int) xfacets_get_default_filter_form_id();
		$form    = xfacets_get_filter_form( $form_id );
		if ( ! $form->get_id() ) {
			return array(
				'form_id'          => $form_id,
				'form_exists'      => false,
				'facets'           => array(),
				'truncated'        => false,
				'labels_truncated' => false,
			);
		}

		$facets = array_values( $form->get_facets() );
		usort( $facets, static fn( $left, $right ) => (int) $left->get_order() <=> (int) $right->get_order() );

		$provider = self::polylang_language( $language );
		$rows     = array();
		$cut      = false;
		foreach ( array_slice( $facets, 0, self::MAX_FACETS ) as $facet ) {
			// The stored title, not the `view` context: that one is translated into the ambient
			// language of the request, which is not the language asked for.
			$title  = (string) $facet->get_title( 'edit' );
			$title  = '' !== $provider ? (string) pll_translate_string( $title, $provider ) : $title;
			$cut    = $cut || XFacets_MCP_Envelope::exceeds( $title, self::MAX_LABEL );
			$limit  = $facet->get_limit_visible_terms();
			$rows[] = array(
				'slug'               => (string) $facet->get_slug(),
				'label'              => XFacets_MCP_Envelope::text( $title, self::MAX_LABEL ),
				'type'               => (string) $facet->get_type(),
				'display_type'       => (string) $facet->get_display_type(),
				'source'             => (string) $facet->get_source(),
				'source_key'         => (string) xfacets_map_facet_source_value_to_key( $facet ),
				'show_when'          => (string) $facet->get_show_when(),
				'order'              => (int) $facet->get_order(),
				'visible_term_limit' => null === $limit || '' === $limit ? null : (int) $limit,
				// The storefront layout of the values: `list` or `buttons` (effective, like the flags).
				'value_layout'       => (string) $facet->get_effective_value_layout(),
				'flags'              => array(
					'see_more'            => (bool) $facet->get_show_see_more(),
					'exclude'             => (bool) $facet->is_value_exclusion_enabled(),
					'swatches'            => (bool) $facet->is_swatches_enabled(),
					'include_descendants' => (bool) $facet->get_include_descendants(),
					'contextual'          => 0 < (int) $facet->get_context_source_facet(),
				),
			);
		}

		return array(
			'form_id'          => (int) $form->get_id(),
			'form_exists'      => true,
			'facets'           => $rows,
			'truncated'        => self::MAX_FACETS < count( $facets ),
			'labels_truncated' => $cut,
		);
	}

	/** Polylang language slug to translate registered strings into, '' when Polylang does not apply. */
	private static function polylang_language( string $language ): string {
		$adapter = xfacets_get_catalog_language_adapter();
		if ( 'polylang' !== $adapter || ! function_exists( 'pll_translate_string' ) ) {
			return '';
		}

		return XFacets_Site_Input::provider_language( $language );
	}
}

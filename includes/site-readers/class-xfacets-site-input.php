<?php
/**
 * Validation of the semantic inputs shared by the site readers.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns caller-supplied identifiers into values this site actually has: an active catalogue
 * language, a product category of that language, a published catalogue product of that language,
 * a supported report period, a bounded facet selection and a normalized keyword.
 *
 * Transport-neutral: no superglobals, no responses, no hooks. Every failure is a `WP_Error` with
 * one of the fixed `xfacets_site_*` codes and a fixed message, so nothing the caller sent is
 * echoed back.
 */
final class XFacets_Site_Input {

	/** Longest search text or filter value, in characters. */
	const MAX_TEXT = 100;

	/** Most facets in one selection. */
	const MAX_FILTERS = 10;

	/** Most values per facet in one selection. */
	const MAX_VALUES = 20;

	/** Supported report periods in days. */
	const PERIODS = XFacets_Facet_Usage_Report::RANGES;

	/** JSON-schema pattern of a language input; `language()` still checks it is active. */
	const LANGUAGE_PATTERN = '^[a-z]{2,3}(-[a-z0-9]{2,8})?$';

	/** JSON-schema pattern of a facet slug in a selection. */
	const SLUG_PATTERN = '^[a-z0-9_-]{1,64}$';

	/**
	 * Canonical active catalogue language.
	 *
	 * @return string|WP_Error `xfacets_site_unknown_language`.
	 */
	public static function language( string $raw ) {
		$language = xfacets_normalize_catalog_language( $raw );
		if ( '' === $language || $language !== $raw || ! xfacets_is_active_catalog_language( $language ) ) {
			return self::error( 'unknown_language' );
		}

		return $language;
	}

	/**
	 * Provider key of an active canonical language (Polylang slug, WPML code), '' when unknown.
	 */
	public static function provider_language( string $language ): string {
		$adapter     = xfacets_get_catalog_language_adapter();
		$definitions = is_wp_error( $adapter ) ? $adapter : xfacets_get_catalog_language_definitions( $adapter );
		foreach ( is_wp_error( $definitions ) ? array() : $definitions as $definition ) {
			if ( is_array( $definition ) && xfacets_normalize_catalog_language( $definition['language'] ?? '' ) === $language ) {
				return (string) $definition['language'];
			}
		}

		return '';
	}

	/**
	 * A `product_cat` term of exactly this catalogue language.
	 *
	 * @return array|WP_Error `{term_id, slug, name}` or `xfacets_site_unknown_category`.
	 */
	public static function category( int $term_id, string $language ) {
		$term = 0 < $term_id ? get_term( $term_id, 'product_cat' ) : null;
		if ( ! $term instanceof WP_Term || XFacets_Facet_Scope::term_language_key( (int) $term->term_id ) !== $language ) {
			return self::error( 'unknown_category' );
		}

		return array(
			'term_id' => (int) $term->term_id,
			'slug'    => (string) $term->slug,
			'name'    => wp_specialchars_decode( (string) $term->name, ENT_QUOTES ),
		);
	}

	/**
	 * A root (not a variation), published product that the catalogue shows, attributed to this
	 * catalogue language.
	 *
	 * @return int|WP_Error The product ID or `xfacets_site_unknown_product`.
	 */
	public static function product( int $product_id, string $language ) {
		$post = 0 < $product_id ? get_post( $product_id ) : null;
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || 'publish' !== $post->post_status || 0 !== (int) $post->post_parent ) {
			return self::error( 'unknown_product' );
		}

		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product || 'hidden' === $product->get_catalog_visibility() ) {
			return self::error( 'unknown_product' );
		}

		$adapter   = xfacets_get_catalog_language_adapter();
		$candidate = is_wp_error( $adapter ) ? '' : xfacets_get_catalog_product_languages( $product_id, $adapter );
		if ( ! is_scalar( $candidate ) || xfacets_normalize_catalog_language( $candidate ) !== $language ) {
			return self::error( 'unknown_product' );
		}

		return $product_id;
	}

	/**
	 * @return int|WP_Error 7, 30 or 90, else `xfacets_site_invalid_period`.
	 */
	public static function period( int $days ) {
		return in_array( $days, self::PERIODS, true ) ? $days : self::error( 'invalid_period' );
	}

	/** The keyword as the storefront would read it; null when nothing is left. */
	public static function search_text( ?string $raw ): ?string {
		return null === $raw ? null : \XFacets\Models\XFacets_Page_Facets::normalize_search_text( $raw );
	}

	/**
	 * A bounded selection over the default form's facets.
	 *
	 * @param array $raw            slug => string[] as the caller sent it.
	 * @param array $facets_by_slug slug => facet object of the default form.
	 * @return array|WP_Error slug => list of values, or `xfacets_site_invalid_selection`. The scope
	 *                        category facet cannot be selected: the category is its own input.
	 */
	public static function selection( array $raw, array $facets_by_slug ) {
		if ( self::MAX_FILTERS < count( $raw ) ) {
			return self::error( 'invalid_selection' );
		}

		$selection = array();
		foreach ( $raw as $slug => $values ) {
			$slug = (string) $slug;
			if ( 1 !== preg_match( '/' . self::SLUG_PATTERN . '/D', $slug ) || ! isset( $facets_by_slug[ $slug ] ) || self::is_scope_category_facet( $facets_by_slug[ $slug ] ) ) {
				return self::error( 'invalid_selection' );
			}
			if ( ! is_array( $values ) || ! array_is_list( $values ) || array() === $values || self::MAX_VALUES < count( $values ) ) {
				return self::error( 'invalid_selection' );
			}
			foreach ( $values as $value ) {
				if ( ! is_string( $value ) || '' === $value || self::MAX_TEXT < mb_strlen( $value ) ) {
					return self::error( 'invalid_selection' );
				}
			}
			$selection[ $slug ] = $values;
		}

		return $selection;
	}

	/**
	 * The fixed error of one `xfacets_site_*` code.
	 *
	 * @param string $code unknown_language, unknown_category, unknown_product, invalid_period,
	 *                     invalid_selection, no_category_facet or read_failed.
	 */
	public static function error( string $code ): WP_Error {
		$messages = array(
			'unknown_language'  => __( 'The language is not an active catalogue language of this site.', 'xfacets' ),
			'unknown_category'  => __( 'The category does not exist in this language.', 'xfacets' ),
			'unknown_product'   => __( 'The product is not a published catalogue product in this language.', 'xfacets' ),
			'invalid_period'    => __( 'The period must be 7, 30 or 90 days.', 'xfacets' ),
			'invalid_selection' => __( 'The filter selection is not valid for this site’s Filters.', 'xfacets' ),
			'no_category_facet' => __( 'This site’s Filters have no single category facet.', 'xfacets' ),
			'read_failed'       => __( 'The data could not be read from this site’s database.', 'xfacets' ),
		);

		return new WP_Error( 'xfacets_site_' . $code, $messages[ $code ] ?? $messages['read_failed'] );
	}

	/** @param object $facet A facet of the default form. */
	private static function is_scope_category_facet( $facet ): bool {
		return XFacets_Facet_Scope::is_scope_category_row(
			array(
				'source'               => (string) $facet->get_source(),
				'source_value'         => (string) $facet->get_source_value(),
				'context_source_facet' => (int) $facet->get_context_source_facet(),
			)
		);
	}
}

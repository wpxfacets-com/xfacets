<?php
/**
 * Category scope of a page: the key a per-category facet order is stored and applied under.
 *
 * @package XFacets/FacetOrder
 */

use XFacets\Models\XFacets_Page_Facets;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves (catalogue language, form ID, `product_cat` term ID) for one request, or the reason
 * there is none. The check order and reason codes are part of the XFT-140 contract (fixtures
 * X01–X16).
 *
 * Scope never depends on plan, collection state, consent or visitor role: manual ordering must
 * work on Free, with collection disabled and for managers. Collection eligibility is a separate
 * decision in `XFacets_Facet_Usage_Context`. Nothing here trusts a browser-supplied category,
 * form or facet identity: the category comes from the page's own non-rendered category facet and
 * is resolved to a term in the server-resolved catalogue language.
 */
final class XFacets_Facet_Scope {

	/**
	 * Pure resolution over normalized input.
	 *
	 * @param array    $request   {
	 *     @type string   $language    Canonical catalogue language, '' when unresolved.
	 *     @type bool     $search_mode Whether a global keyword query is present.
	 *     @type int[]    $form_ids    Forms the request resolves: the site's Filters, or
	 *                                 nothing without them. `ambiguous_form` stays for any other
	 *                                 count (contract fixtures).
	 *     @type array    $selected    Facet slug (and `<slug>_excluded`) => selected values.
	 * }
	 * @param callable $form_rows fn( int $form_id ): array Rows with id, slug, source,
	 *                            source_value, show_when and optionally context_source_facet.
	 * @param callable $term_id   fn( string $slug, string $language ): int The one `product_cat`
	 *                            term with that slug in that language, 0 otherwise.
	 * @return array `{ scope: { lang, form_id, category_id } }` or `{ unscoped: reason }`.
	 */
	public static function resolve( array $request, callable $form_rows, callable $term_id ): array {
		$language = is_string( $request['language'] ?? null ) ? $request['language'] : '';
		if ( '' === $language ) {
			return array( 'unscoped' => 'no_language' );
		}
		if ( ! empty( $request['search_mode'] ) ) {
			return array( 'unscoped' => 'search_mode' );
		}
		$form_ids = array_values( (array) ( $request['form_ids'] ?? array() ) );
		if ( 1 !== count( $form_ids ) ) {
			return array( 'unscoped' => 'ambiguous_form' );
		}

		$form_id  = (int) $form_ids[0];
		$category = array_values( array_filter( (array) $form_rows( $form_id ), array( __CLASS__, 'is_category_facet' ) ) );
		if ( 0 === count( $category ) ) {
			return array( 'unscoped' => 'no_category_facet' );
		}
		if ( 1 < count( $category ) ) {
			return array( 'unscoped' => 'ambiguous_category_facet' );
		}
		$category = $category[0];
		// `always` renders outside search mode, so the shopper controls it: not page scope.
		if ( 'always' === $category['show_when'] ) {
			return array( 'unscoped' => 'category_facet_visible' );
		}

		$selected = (array) ( $request['selected'] ?? array() );
		if ( array() !== self::values( $selected[ $category['slug'] . '_excluded' ] ?? array() ) ) {
			return array( 'unscoped' => 'category_excluded_values' );
		}
		$values = self::values( $selected[ $category['slug'] ] ?? array() );
		if ( 0 === count( $values ) ) {
			return array( 'unscoped' => 'no_category' );
		}
		if ( 1 < count( $values ) ) {
			return array( 'unscoped' => 'multiple_categories' );
		}

		$term = (int) $term_id( $values[0], $language );
		if ( $term <= 0 ) {
			return array( 'unscoped' => 'unknown_category' );
		}

		return array(
			'scope' => array(
				'lang'        => $language,
				'form_id'     => $form_id,
				'category_id' => $term,
			),
		);
	}

	/** Category ID of the reserved "No cat" reporting context: a page without a fixed category. */
	const NO_CATEGORY = 0;

	/**
	 * Unscoped reasons that describe a valid page which simply has no fixed category: the form
	 * has no category facet, its category facet is one the shopper controls, or nothing is
	 * selected in its hidden category facet. Every other reason is an ambiguous or invalid
	 * request and never becomes "No cat".
	 */
	const UNPINNED_REASONS = array( 'no_category_facet', 'category_facet_visible', 'no_category' );

	/**
	 * `resolve()`, plus the reserved "No cat" scope for a valid page without a fixed category.
	 *
	 * For Popular Facets reporting only. Category order never uses it: `resolve()` stays the one
	 * answer to "which category is this page pinned to", and it is unchanged. A search-mode
	 * page, several forms, several or excluded or unknown categories and a missing language
	 * stay unscoped here too, so "No cat" cannot stand in for an invalid category request.
	 *
	 * @return array `{ scope: { lang, form_id, category_id } }` or `{ unscoped: reason }`.
	 */
	public static function resolve_for_usage( array $request, callable $form_rows, callable $term_id ): array {
		$resolved = self::resolve( $request, $form_rows, $term_id );
		if ( isset( $resolved['scope'] ) || ! in_array( $resolved['unscoped'] ?? '', self::UNPINNED_REASONS, true ) ) {
			return $resolved;
		}
		// `resolve()` returns these reasons only after it accepted the language and one form.
		$form_ids = array_values( (array) ( $request['form_ids'] ?? array() ) );

		return array(
			'scope' => array(
				'lang'        => (string) $request['language'],
				'form_id'     => (int) $form_ids[0],
				'category_id' => self::NO_CATEGORY,
			),
		);
	}

	/**
	 * Scope of the current request from its resolved form (the site's Filters, the same on page
	 * render and REST refinement) and selected facet values.
	 *
	 * The selected values are the ones the product query used, including a rewrite-rule query
	 * var, so the scope always describes the listing actually shown.
	 */
	public static function for_page_facets( XFacets_Page_Facets $page_facets, bool $for_usage = false ): array {
		$adapter  = xfacets_get_catalog_language_adapter();
		$language = is_wp_error( $adapter ) ? $adapter : xfacets_get_current_catalog_language( $adapter );
		$selected = array();
		foreach ( $page_facets->get_facets() as $facet ) {
			$selected[ $facet->get_slug() ]               = $facet->selected_values;
			$selected[ $facet->get_slug() . '_excluded' ] = $facet->selected_values_excluded;
		}

		return call_user_func(
			array( __CLASS__, $for_usage ? 'resolve_for_usage' : 'resolve' ),
			array(
				'language'    => is_wp_error( $language ) ? '' : $language,
				'search_mode' => xfacets_is_search_mode(),
				'form_ids'    => $page_facets->get_form_ids(),
				'selected'    => $selected,
			),
			array( __CLASS__, 'form_rows' ),
			static function ( string $slug, string $language ) use ( $adapter ): int {
				return is_wp_error( $adapter ) ? 0 : self::term_id_in_language( $slug, $language, $adapter );
			}
		);
	}

	/**
	 * Scope of the page being rendered, from the request's own selected values (the URL and any
	 * rewrite query var), independent of whether the product query has run yet.
	 */
	public static function for_current_request(): array {
		$page_facets = new XFacets_Page_Facets();
		foreach ( $page_facets->get_facets() as $facet ) {
			$facet->set_selected_values_from_request();
		}

		return self::for_page_facets( $page_facets );
	}

	/**
	 * Catalogue language of a `product_cat` term under the active language provider, '' when it
	 * has none. Without a provider every term belongs to the site's single catalogue language.
	 */
	public static function term_language_key( int $term_id ): string {
		$adapter = xfacets_get_catalog_language_adapter();
		if ( is_wp_error( $adapter ) || ! in_array( $adapter, array( 'site', 'polylang', 'wpml' ), true ) ) {
			return '';
		}
		$site = 'site' === $adapter ? xfacets_get_default_catalog_language( $adapter ) : '';

		return self::term_language( $term_id, $adapter, is_wp_error( $site ) ? '' : (string) $site );
	}

	/**
	 * Facet rows of a saved form, as `resolve()` reads them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function form_rows( int $form_id ): array {
		$rows = array();
		foreach ( xfacets_get_filter_form( $form_id )->get_facets() as $facet ) {
			$rows[] = array(
				'id'                   => (int) $facet->get_id(),
				'slug'                 => (string) $facet->get_slug(),
				'type'                 => (string) $facet->get_type(),
				'display_type'         => (string) $facet->get_display_type(),
				'source'               => (string) $facet->get_source(),
				'source_value'         => (string) $facet->get_source_value(),
				'show_when'            => (string) $facet->get_show_when(),
				'context_source_facet' => (int) $facet->get_context_source_facet(),
			);
		}

		return $rows;
	}

	/**
	 * The one term of `$taxonomy` (`product_cat` by default) with this exact slug in this
	 * catalogue language, or 0.
	 *
	 * Listings match the assigned term slug exactly, so the scope is the exact term too: no
	 * parent/child roll-up and no pooling across translations, which have their own term IDs.
	 * The contextual-children resolver uses the same lookup for a pin on any translated
	 * hierarchical taxonomy.
	 */
	public static function term_id_in_language( string $slug, string $language, string $adapter, string $taxonomy = 'product_cat' ): int {
		if ( '' === $slug || ! in_array( $adapter, array( 'site', 'polylang', 'wpml' ), true ) ) {
			return 0;
		}

		// `lang => ''` lifts Polylang's current-language filter so a slug shared across
		// languages is seen in every language and then filtered here.
		$ids = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'slug'       => $slug,
				'hide_empty' => false,
				'fields'     => 'ids',
				'lang'       => '',
			)
		);
		if ( ! is_array( $ids ) ) {
			return 0;
		}

		$matches = array();
		foreach ( $ids as $id ) {
			if ( $language === self::term_language( (int) $id, $adapter, $language, $taxonomy ) ) {
				$matches[] = (int) $id;
			}
		}

		return 1 === count( $matches ) ? $matches[0] : 0;
	}

	private static function term_language( int $term_id, string $adapter, string $site_language, string $taxonomy = 'product_cat' ): string {
		if ( 'site' === $adapter ) {
			return $site_language;
		}
		if ( 'polylang' === $adapter ) {
			return function_exists( 'pll_get_term_language' )
				? xfacets_normalize_catalog_language( pll_get_term_language( $term_id, 'slug' ) )
				: '';
		}

		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}

		return xfacets_normalize_catalog_language(
			apply_filters(
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
				'wpml_element_language_code',
				null,
				array(
					'element_id'   => (int) $term->term_taxonomy_id,
					'element_type' => $taxonomy,
				)
			)
		);
	}

	/**
	 * Whether a facet row is the page's category facet: a `product_cat` facet that is not a
	 * contextual-children facet. A contextual facet (`context_source_facet` > 0) on `product_cat`
	 * shows the children of the page's pin; it is a shopper filter, never the scope. The one
	 * predicate shared by scope resolution, the order manager and the visibility probe (XFT-213).
	 *
	 * @param mixed $row Facet row with source, source_value and optionally context_source_facet.
	 */
	public static function is_scope_category_row( $row ): bool {
		return is_array( $row )
			&& 'taxonomy' === ( $row['source'] ?? null )
			&& 'product_cat' === ( $row['source_value'] ?? null )
			&& 0 === (int) ( $row['context_source_facet'] ?? 0 );
	}

	private static function is_category_facet( $row ): bool {
		return self::is_scope_category_row( $row );
	}

	/** Non-empty string values only: an explicitly cleared facet arrives as one empty string. */
	private static function values( $values ): array {
		$result = array();
		foreach ( (array) $values as $value ) {
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				$result[] = (string) $value;
			}
		}

		return $result;
	}
}

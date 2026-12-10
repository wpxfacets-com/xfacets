<?php
/**
 * Public presentation filter for refinement-list value rows.
 *
 * @package XFacets/Models
 */

namespace XFacets\Models;

use XFacets\Enums\XFacets_Enum_Facet_Type;
use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Applies `xfacets_facet_values` to one refinement-list facet and keeps the engine's data intact.
 *
 * A callback may relabel, reorder and remove rows. It cannot add rows, change counts, slugs or
 * swatches, or hide a row the shopper selected or excluded: a returned row is matched to the
 * original by its slug, and only its `label` is taken from the callback.
 *
 * @since Unknown
 */
final class XFacets_Facet_Values_Filter {

	/** Longest label, in characters, a callback may set. */
	const MAX_LABEL_LENGTH = 200;

	/** @var bool Whether the invalid-return warning was already raised in this request. */
	private static $warned = false;

	/**
	 * Run the filter on one facet's rows, in place.
	 *
	 * @param XFacets_Facet $facet   Facet after `set_facet_items()` and swatch decoration.
	 * @param array         $context Listing context, see `XFacets_Page_Facets::query()`.
	 * @return void
	 */
	public static function apply( XFacets_Facet $facet, array $context ) {
		if ( XFacets_Enum_Facet_Type::REFINEMENT_LIST !== $facet->get_type() || ! is_array( $facet->values ) ) {
			return;
		}

		$original = $facet->values;

		/**
		 * Filters the value rows of one refinement-list facet before they reach the storefront.
		 *
		 * Runs once per refinement-list facet (checkbox, radio and rating displays) of every
		 * storefront listing query: the Shop page, the results shortcode or block and every REST
		 * refinement, on managed search and on the WordPress fallback, after rows were built and
		 * swatches were added. Range and Search facets, the facet-order visibility probe, Trending
		 * verification and autosuggest never run it. Rows are matched back to the originals by
		 * `slug`: only a valid `label` (a string, plain text after tags are stripped, at most 200
		 * characters) is taken from a callback, and unknown, duplicate or malformed rows are
		 * dropped. Selected or excluded rows the callback removed are appended again in their
		 * original order. A non-array return keeps the original rows and warns once per request.
		 * Exceptions are not caught. Keep callbacks deterministic for their arguments and do not
		 * personalize them. Refinements are public GET requests, but that does not make their
		 * responses safe to cache by URL: the product HTML they carry depends on the shopper's
		 * tax and currency context. `$context['language']` and `$context['locale']` are the ones
		 * the engine executed the listing with; in a REST refinement rows are built before the
		 * product HTML switches to that locale, so translate with them, not the current locale.
		 *
		 * @since 0.1.18
		 * @xfacets-stability public
		 * @xfacets-backend managed,wordpress
		 * @xfacets-surface page,rest
		 *
		 * @param array $original {
		 *     Ordered list of value rows.
		 *
		 *     @type array ...$0 {
		 *         @type int|string $slug   Value identity; numeric values may be integers.
		 *         @type mixed      $label  Display label.
		 *         @type int|string $count  Matching products, as the engine returned it.
		 *         @type array      $swatch Optional swatch (`type` color or image).
		 *     }
		 * }
		 * @param array $facet {
		 *     Read-only description of the facet.
		 *
		 *     @type int    $id           Facet ID.
		 *     @type int    $form_id      Filter form ID.
		 *     @type string $slug         Facet slug (the URL parameter after the prefix).
		 *     @type string $type         Behavioral type, always `refinement_list` here.
		 *     @type string $display_type `checkbox`, `radio` or `rating`.
		 *     @type string $source       Value source, for example `product_attribute` or `meta_field`.
		 *     @type string $source_value Source field, for example `pa_color` or a meta key.
		 * }
		 * @param array $context {
		 *     Listing context.
		 *
		 *     @type int    $contract      1.
		 *     @type string $surface       `page` or `rest`.
		 *     @type string $engine        `managed` or `wordpress`.
		 *     @type string $language      Canonical catalogue language the engine searched with,
		 *                                 '' when it had none.
		 *     @type string $locale        Catalogue locale of that language, '' when unavailable.
		 *     @type bool   $search_active Whether a keyword (Search Bar or Search facet) applied.
		 * }
		 * @return array Ordered list of value rows.
		 */
		$returned = apply_filters( 'xfacets_facet_values', $original, self::describe( $facet ), $context );

		if ( $returned === $original ) {
			return;
		}

		if ( ! is_array( $returned ) ) {
			self::warn_once( 'xfacets_facet_values', 'Callbacks must return the array of value rows; the original rows were kept.' );

			return;
		}

		$facet->values = self::reconcile( $original, $returned, $facet );
	}

	/**
	 * The read-only facet descriptor passed to callbacks.
	 *
	 * @param XFacets_Facet $facet Facet.
	 * @return array{id:int,form_id:int,slug:string,type:string,display_type:string,source:string,source_value:string}
	 */
	public static function describe( XFacets_Facet $facet ) {
		return array(
			'id'           => (int) $facet->get_id(),
			'form_id'      => (int) $facet->get_form_id(),
			'slug'         => (string) $facet->get_slug(),
			'type'         => (string) $facet->get_type(),
			'display_type' => (string) $facet->get_display_type(),
			'source'       => (string) $facet->get_source(),
			'source_value' => (string) $facet->get_source_value(),
		);
	}

	/**
	 * Rebuild the rows from a callback's list, keeping every engine-owned field of the originals.
	 *
	 * @param array         $original Rows before the filter.
	 * @param array         $returned Rows the callback returned.
	 * @param XFacets_Facet $facet    Facet, for its selected and excluded values.
	 * @return array Ordered list of rows.
	 */
	private static function reconcile( array $original, array $returned, XFacets_Facet $facet ) {
		$by_identity = array();
		foreach ( $original as $row ) {
			$identity = self::identity( $row );
			if ( null !== $identity && ! isset( $by_identity[ $identity ] ) ) {
				$by_identity[ $identity ] = $row;
			}
		}

		$rows = array();
		$seen = array();
		foreach ( $returned as $row ) {
			$identity = self::identity( $row );
			if ( null === $identity || ! isset( $by_identity[ $identity ] ) || isset( $seen[ $identity ] ) ) {
				continue;
			}

			$seen[ $identity ] = true;
			$kept              = $by_identity[ $identity ];
			$label             = self::label( $row['label'] ?? null );
			if ( null !== $label ) {
				$kept['label'] = $label;
			}
			$rows[] = $kept;
		}

		// A shopper must always be able to clear what they selected or excluded.
		$active = array();
		foreach ( array_merge( (array) $facet->selected_values, (array) $facet->selected_values_excluded ) as $value ) {
			if ( is_string( $value ) || is_int( $value ) ) {
				$active[ (string) $value ] = true;
			}
		}
		foreach ( $original as $row ) {
			$identity = self::identity( $row );
			if ( null !== $identity && isset( $active[ $identity ] ) && ! isset( $seen[ $identity ] ) ) {
				$seen[ $identity ] = true;
				$rows[]            = $row;
			}
		}

		return $rows;
	}

	/**
	 * A row's identity: its slug as a string, or null for a malformed row.
	 *
	 * Compared as strings so an integer slug `1` and a returned `'1'` are the same value, while
	 * `'01'` stays distinct from `1`.
	 *
	 * @param mixed $row Row.
	 * @return string|null
	 */
	private static function identity( $row ) {
		if ( ! is_array( $row ) || ! array_key_exists( 'slug', $row ) || ! ( is_string( $row['slug'] ) || is_int( $row['slug'] ) ) ) {
			return null;
		}

		return (string) $row['slug'];
	}

	/**
	 * A callback's label as plain text, or null when it cannot be used.
	 *
	 * @param mixed $label Label from a callback.
	 * @return string|null
	 */
	private static function label( $label ) {
		if ( ! is_string( $label ) || ! preg_match( '//u', $label ) ) {
			return null;
		}

		$label = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $label ) ) );
		if ( '' === $label ) {
			return null;
		}

		return mb_substr( $label, 0, self::MAX_LABEL_LENGTH, 'UTF-8' );
	}

	/**
	 * Raise a `_doing_it_wrong()` notice once per request.
	 *
	 * @param string $hook    Hook name.
	 * @param string $message Message.
	 * @return void
	 */
	private static function warn_once( $hook, $message ) {
		if ( self::$warned ) {
			return;
		}

		self::$warned = true;
		_doing_it_wrong( esc_html( $hook ), esc_html( $message ), '' );
	}
}

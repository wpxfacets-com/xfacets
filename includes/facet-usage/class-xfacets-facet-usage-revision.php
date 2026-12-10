<?php
/**
 * Form revision and available facets for category facet usage.
 *
 * @package XFacets/FacetUsage
 */

defined( 'ABSPATH' ) || exit;

/**
 * The measurement-compatibility identity of a filter form.
 *
 * The revision hashes each facet's availability-relevant configuration sorted by facet ID, so
 * reordering facets or applying a per-category order never changes it, while any change to the
 * six fields, linking or unlinking a contextual-children facet, or adding/removing a facet, does.
 */
final class XFacets_Facet_Usage_Revision {

	/**
	 * @param array<int, array<string, mixed>> $facets Rows with id, type, display_type, source,
	 *                                                 source_value, show_when and optionally
	 *                                                 context_source_facet.
	 * @return string First 16 hex characters of SHA-256.
	 */
	public static function revision( array $facets ): string {
		$rows = array();
		foreach ( $facets as $facet ) {
			$row = array(
				(int) $facet['id'],
				(string) $facet['type'],
				(string) $facet['display_type'],
				(string) $facet['source'],
				(string) $facet['source_value'],
				(string) $facet['show_when'],
			);
			// Contextual-children facets (XFT-213) are not measured, so linking or unlinking one
			// changes the revision. Only contextual rows get the 7th element: every legacy form
			// keeps a byte-identical hash and its collected usage.
			if ( 0 < (int) ( $facet['context_source_facet'] ?? 0 ) ) {
				$row[] = 'context';
			}
			$rows[] = $row;
		}
		usort(
			$rows,
			static function ( array $left, array $right ): int {
				return $left[0] <=> $right[0];
			}
		);

		return substr( hash( 'sha256', (string) wp_json_encode( $rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), 0, 16 );
	}

	/**
	 * Facets that can be measured and ranked: rendered outside search mode, not the category
	 * facet, not a free-text Search facet, and not a contextual-children facet on any taxonomy
	 * (its options depend on the page's pin, XFT-213). Ascending, as the gateway contract
	 * requires.
	 *
	 * @param array<int, array<string, mixed>> $facets
	 * @return int[]
	 */
	public static function available_facet_ids( array $facets ): array {
		$ids = array();
		foreach ( $facets as $facet ) {
			$category   = 'taxonomy' === $facet['source'] && 'product_cat' === $facet['source_value'];
			$contextual = 0 < (int) ( $facet['context_source_facet'] ?? 0 );
			if ( 'always' === $facet['show_when'] && ! $category && ! $contextual && 'search' !== $facet['type'] ) {
				$ids[] = (int) $facet['id'];
			}
		}
		sort( $ids );

		return $ids;
	}

	/**
	 * Normalize a saved filter form's facets. `_order` is stored as a string, hence the cast.
	 *
	 * @param object $form An `XFacets_Filter_Form`.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows_from_form( $form ): array {
		$rows = array();
		foreach ( $form->get_facets() as $facet ) {
			$rows[] = array(
				'id'                   => (int) $facet->get_id(),
				'type'                 => (string) $facet->get_type(),
				'display_type'         => (string) $facet->get_display_type(),
				'source'               => (string) $facet->get_source(),
				'source_value'         => (string) $facet->get_source_value(),
				'show_when'            => (string) $facet->get_show_when(),
				'order'                => (int) $facet->get_order(),
				'context_source_facet' => (int) $facet->get_context_source_facet(),
			);
		}

		return $rows;
	}
}

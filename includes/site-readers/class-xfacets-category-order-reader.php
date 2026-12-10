<?php
/**
 * Effective facet order of one category for the site MCP tools.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

/**
 * The order shoppers get in one category of one language: whether the category can have its own
 * order, the effective order and where it comes from, pins, and the facets hidden there because
 * no product in the category has a value for them. Composes the same services as the Filters
 * editor (`XFacets_Admin_Facet_Order::ajax_state()`); nothing is stored.
 *
 * The hidden-facet probe runs one WordPress-engine product query, never a gateway request.
 */
final class XFacets_Category_Order_Reader {

	/**
	 * @param string $language Validated canonical language.
	 * @param array  $category `{term_id, name}` from `XFacets_Site_Input::category()`.
	 */
	public static function read( string $language, array $category ): array {
		$form_id = (int) xfacets_get_default_filter_form_id();
		$context = array(
			'lang'        => $language,
			'form_id'     => $form_id,
			'category_id' => (int) $category['term_id'],
			'version'     => 0,
		);
		$result  = array(
			'category'     => array(
				'id'   => (int) $category['term_id'],
				'name' => XFacets_MCP_Envelope::text( (string) $category['name'], 120 ),
			),
			'scoped'       => false,
			'reason'       => 'scoped',
			'order'        => array(),
			'source'       => 'configured',
			'mode'         => 'none',
			'version'      => 0,
			'pins'         => array(),
			'hidden'       => array(),
			'hidden_known' => false,
		);

		$rows = XFacets_Facet_Order_Manager::scope_rows( $context );
		if ( is_wp_error( $rows ) ) {
			$code             = $rows->get_error_code();
			$result['reason'] = 'xfacets_facet_order_unscopable_form' === $code ? 'unscopable_form' : ( 'xfacets_facet_order_unknown_category' === $code ? 'unknown_category' : 'unknown_form' );

			return $result;
		}

		$slugs = array();
		foreach ( xfacets_get_filter_form( $form_id )->get_facets() as $facet ) {
			$slugs[ (int) $facet->get_id() ] = (string) $facet->get_slug();
		}
		$to_slugs = static fn( array $ids ): array => array_values( array_filter( array_map( static fn( $id ) => $slugs[ (int) $id ] ?? '', $ids ) ) );

		$state  = ( new XFacets_Facet_Order_Manager() )->state( $rows, $context );
		$hidden = XFacets_Facet_Order_Visibility::hidden( $context, $rows );
		$pins   = array();
		foreach ( $state['pins'] as $id => $position ) {
			if ( isset( $slugs[ (int) $id ] ) ) {
				$pins[] = array(
					'facet'    => $slugs[ (int) $id ],
					'position' => (int) $position,
				);
			}
		}

		return array(
			'scoped'       => true,
			'order'        => $to_slugs( $state['order'] ),
			'source'       => (string) $state['source'],
			'mode'         => (string) $state['mode'],
			'version'      => (int) $state['version'],
			'pins'         => $pins,
			'hidden'       => is_wp_error( $hidden ) ? array() : $to_slugs( $hidden ),
			'hidden_known' => ! is_wp_error( $hidden ),
		) + $result;
	}
}

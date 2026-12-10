<?php
/**
 * Search Bar taxonomy group configuration.
 *
 * @package XFacets/Search
 */
defined( 'ABSPATH' ) || exit;

/** Validates optional groups independently of product matching fields. */
class XFacets_Search_Taxonomy_Groups {
	/**
	 *
	 * @return array Public product taxonomy choices, including empty taxonomies.
	 */
	public static function taxonomies() {
		return array_values(
			array_map(
				static function ( $taxonomy ) {
					return array(
						'name'  => $taxonomy->name,
						'label' => $taxonomy->label,
					);
				},
				array_filter(
					get_object_taxonomies( 'product', 'objects' ),
					static function ( $taxonomy ) {
						return $taxonomy->public && 'product_visibility' !== $taxonomy->name;
					}
				)
			)
		);
	}

	/**
	 *
	 * @param int    $id Facet ID.
	 *
	 * @param string $taxonomy Taxonomy.
	 *
	 * @return object|null
	 */
	public static function facet( $id, $taxonomy ) {
		if ( $id < 1 || 'publish' !== get_post_status( $id ) ) {
			return null;
		}
		try {
			$facet = new \XFacets\Models\Facets\XFacets_Facet( $id );

			$valid = xfacets_get_site_filter_form_id() > 0
				&& (int) $facet->get_form_id() === (int) xfacets_get_site_filter_form_id()
				&& 'refinement_list' === $facet->get_type()
				&& in_array( $facet->get_source(), array( 'taxonomy', 'product_attribute' ), true )
				&& $taxonomy === $facet->get_source_value();

			return $valid ? $facet : null;
		} catch ( \Exception $exception ) {
			return null;
		}
	}

	/**
	 *
	 * @param mixed $groups Groups.
	 *
	 * @param bool  $strict Reject stale references on save.
	 *
	 * @return array|WP_Error
	 */
	public static function normalize( $groups, $strict = true ) {
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) || count( $groups ) > 6 ) {
			return new WP_Error( 'invalid_taxonomy_groups', __( 'Use at most six taxonomy groups.', 'xfacets' ) );
		}
		$result = array();
		foreach ( $groups as $index => $group ) {
			if ( ! is_array( $group )
				|| ! is_string( $group['title'] ?? null )
				|| ! is_string( $group['taxonomy'] ?? null )
				|| ! is_bool( $group['enabled'] ?? null )
				|| ! is_bool( $group['show_on_focus'] ?? null )
				|| ! is_int( $group['limit'] ?? null )
				|| $group['limit'] < 1
				|| $group['limit'] > 6
				|| ! in_array( $group['destination'] ?? '', array( 'archive', 'filtered' ), true )
				|| ! is_int( $group['facet_id'] ?? null ) ) {
				return new WP_Error( 'invalid_taxonomy_group', __( 'Review the taxonomy group settings.', 'xfacets' ), array( 'row' => $index ) );
			}
			$title = sanitize_text_field( $group['title'] );
			if ( '' === trim( $title ) || preg_match_all( '/./us', $title ) > 80 ) {
				return new WP_Error( 'invalid_taxonomy_group_title', __( 'Give each group a heading of at most 80 characters.', 'xfacets' ) );
			}
			$taxonomy = get_taxonomy( $group['taxonomy'] );
			$valid    = $taxonomy && $taxonomy->public && in_array( 'product', $taxonomy->object_type, true ) && 'product_visibility' !== $taxonomy->name;
			$valid    = $valid && ( 'archive' === $group['destination'] || null !== self::facet( $group['facet_id'], $group['taxonomy'] ) );
			if ( ! $valid ) {
				if ( $strict ) {
					return new WP_Error( 'invalid_taxonomy_group_source', __( 'Choose a public product taxonomy and a matching published filter.', 'xfacets' ), array( 'row' => $index ) );
				}
				continue;
			}
			$result[] = array(
				'title'         => $title,
				'taxonomy'      => $group['taxonomy'],
				'enabled'       => $group['enabled'],
				'limit'         => $group['limit'],
				'destination'   => $group['destination'],
				'facet_id'      => 'filtered' === $group['destination'] ? $group['facet_id'] : 0,
				'show_on_focus' => $group['show_on_focus'],
			);
		}
		return $result;
	}
}

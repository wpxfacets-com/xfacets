<?php
/**
 * Facet CRUD datastore.
 *
 * @package XFacets/Datastores
 */

namespace XFacets\Datastores;

use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Reads/writes `XFacets_Facet` objects to/from the `xfacet` custom post type, following
 * the standard WooCommerce `WC_Data_Store_WP` CRUD conventions (core facet fields are
 * stored as post meta, arbitrary extra meta via `WC_Data::save_meta_data()`).
 *
 * @since 1.0.0
 */
class XFacets_Facet_Datastore extends \WC_Data_Store_WP implements \WC_Object_Data_Store_Interface {

	/**
	 * Stores updated props.
	 *
	 * @var array
	 */
	protected $updated_props = array();

	/**
	 * Populate a facet object's props from its `xfacet` post and post meta.
	 *
	 * @param XFacets_Facet $item Facet object to hydrate.
	 *
	 * @throws \Exception When the facet's post no longer exists or isn't an `xfacet`.
	 */
	public function read( &$item ) {
		global $wpdb;

		$item->set_defaults();
		$item_id = $item->get_id();

		$post_object = get_post( $item_id );

		if ( ! $item->get_id() || ! $post_object || 'xfacets_facet' !== $post_object->post_type ) {
			throw new \Exception( esc_html__( 'Invalid facet.', 'xfacets' ) );
		}

		$item->set_props(
			array(
				'title'                => $post_object->post_title,
				'slug'                 => $post_object->post_name,
				'type'                 => get_post_meta( $item_id, '_type', true ),
				'display_type'         => get_post_meta( $item_id, '_display_type', true ),
				'source'               => get_post_meta( $item_id, '_source', true ),
				'source_value'         => get_post_meta( $item_id, '_source_value', true ),
				'form_id'              => get_post_meta( $item_id, '_form_id', true ),
				'show_when'            => xfacets_sanitize_show_when( get_post_meta( $item_id, '_show_when', true ) ),
				'show_see_more'        => get_post_meta( $item_id, '_show_see_more', true ) ? true : false,
				'limit_visible_terms'  => get_post_meta( $item_id, '_limit_visible_terms', true ),
				'order'                => get_post_meta( $item_id, '_order', true ),
				'search_fields'        => get_post_meta( $item_id, '_search_fields', true ),
				// Absent on facets saved before the option existed: an empty string, so off.
				'enable_exclude'       => get_post_meta( $item_id, '_enable_exclude', true ),
				// Absent on facets saved before swatches existed: off.
				'use_swatches'         => get_post_meta( $item_id, '_use_swatches', true ),
				// Absent on facets saved before the button layout existed: an empty string, so a list.
				'value_layout'         => get_post_meta( $item_id, '_value_layout', true ),
				// Absent on facets saved before contextual children existed: off and unlinked.
				'include_descendants'  => get_post_meta( $item_id, '_include_descendants', true ),
				'context_source_facet' => get_post_meta( $item_id, '_context_source_facet', true ),
			)
		);

		$item->read_meta_data();

		$item->set_object_read( true );
	}

	/**
	 * Create a new facet. Delegates to `update()`, which inserts the post when it has no ID yet.
	 *
	 * @param XFacets_Facet $item
	 *
	 * @return void
	 */
	public function create( &$item ) {
		$this->update( $item );
	}

	/**
	 * Persist a facet's changed props to its `xfacet` post and post meta.
	 *
	 * @param XFacets_Facet $item
	 *
	 * @return void
	 */
	public function update( &$item ) {
		$changes = $item->get_changes();

		// Only update the post when the post data changes.
		if ( array_intersect( array( 'title', 'slug' ), array_keys( $changes ) ) ) {
			$id = wp_insert_post(
				array(
					'ID'          => $item->get_id(),
					'post_type'   => 'xfacets_facet',
					'post_status' => 'publish',
					'ping_status' => 'closed',
					'post_author' => get_current_user_id(),
					'post_title'  => $item->get_title(),
					'post_name'   => $item->get_slug(),
				),
				true
			);

			if ( $id && ! is_wp_error( $id ) ) {
				$item->set_id( $id );
			}
		}

		$this->update_post_meta( $item );

		$item->save_meta_data();
		$item->apply_changes();
	}

	/**
	 * Delete a facet's `xfacet` post (trash, or permanently with `force_delete`). No-op if the
	 * item has no ID yet.
	 *
	 * @param XFacets_Facet $item
	 * @param array         $args {
	 *     @type bool $force_delete Delete permanently instead of trashing. Default false.
	 * }
	 *
	 * @return bool Whether the facet post was deleted or moved to the trash.
	 */
	public function delete( &$item, $args = array() ) {
		$id = $item->get_id();

		$args = wp_parse_args(
			$args,
			array(
				'force_delete' => false,
			)
		);

		if ( ! $id ) {
			return false;
		}

		if ( $args['force_delete'] ) {
			$deleted = wp_delete_post( $id );
			if ( ! $deleted ) {
				return false;
			}
			$item->set_id( 0 );
		} else {
			$trashed = wp_trash_post( $id );
			if ( ! $trashed ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Helper method that updates all the post meta for a facet based on it's settings in the XFacets_Facet class.
	 *
	 * @param XFacets_Facet $item object.
	 * @param bool          $force Force update. Used during create.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	protected function update_post_meta( &$item, $force = false ) {

		$meta_key_to_props = array(
			'_type'                 => 'type',
			'_display_type'         => 'display_type',
			'_source'               => 'source',
			'_source_value'         => 'source_value',
			'_form_id'              => 'form_id',
			'_show_when'            => 'show_when',
			'_show_see_more'        => 'show_see_more',
			'_limit_visible_terms'  => 'limit_visible_terms',
			'_order'                => 'order',
			'_search_fields'        => 'search_fields',
			'_enable_exclude'       => 'enable_exclude',
			'_use_swatches'         => 'use_swatches',
			'_value_layout'         => 'value_layout',
			'_include_descendants'  => 'include_descendants',
			'_context_source_facet' => 'context_source_facet',
		);
		$props_to_update   = $force ? $meta_key_to_props : $this->get_props_to_update( $item, $meta_key_to_props );

		foreach ( $props_to_update as $meta_key => $prop ) {
			$value = $item->{"get_$prop"}( 'edit' );
			$value = is_string( $value ) ? wp_slash( $value ) : $value;

			$updated = $this->update_or_delete_post_meta( $item, $meta_key, $value );

			if ( $updated ) {
				$this->updated_props[] = $prop;
			}
		}
	}

	/**
	 * @param $slug
	 *
	 * @return XFacets_Facet|bool
	 */
	public function get_facet_by_slug( $slug ) {
		$posts = get_posts(
			array(
				'post_type'     => 'xfacets_facet',
				'post_status'   => 'any',
				'fields'        => 'ids',
				'numberofposts' => 1,
				'post_name'     => $slug,
			// 'meta_query'    => array(
			// 'slug' => array(
			// 'key'   => '_slug',
			// 'value' => $slug,
			// )
			// )
			)
		);

		if ( ! empty( $posts ) ) {
			$post_id = current( $posts );
			return xfacets_factory_create_facet( $post_id );
		}
		return false;
	}
}

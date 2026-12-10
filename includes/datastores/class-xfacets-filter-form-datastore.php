<?php
/**
 * Filter form CRUD datastore.
 *
 * @package XFacets/Datastores
 */

namespace XFacets\Datastores;

use XFacets\Models\Facets\XFacets_Facet;
use XFacets\Models\XFacets_Filter_Form;

defined( 'ABSPATH' ) || exit;

/**
 * Reads/writes `XFacets_Filter_Form` objects to/from the `filter-form` custom post type,
 * following the standard WooCommerce `WC_Data_Store_WP` CRUD conventions.
 *
 * @since 1.0.0
 */
class XFacets_Filter_Form_Datastore extends \WC_Data_Store_WP implements \WC_Object_Data_Store_Interface {
	/**
	 * Populate a filter form object's props from its `filter-form` post.
	 *
	 * @param XFacets_Filter_Form $item Filter form object to hydrate.
	 *
	 * @throws \Exception When the form's post no longer exists or isn't a `filter-form`.
	 */
	public function read( &$item ) {
		$item->set_defaults();

		$post_object = get_post( $item->get_id() );

		if ( ! $item->get_id() || ! $post_object || 'xfacets_filter_form' !== $post_object->post_type ) {
			throw new \Exception( esc_html__( 'Invalid filter form.', 'xfacets' ) );
		}

		$item->set_props(
			array(
				'name' => $post_object->post_title,
			)
		);

		$item->read_meta_data();
		$item->set_object_read( true );
	}

	/**
	 * Create a new filter form. Delegates to `update()`, which inserts the post when it has no ID yet.
	 *
	 * @param XFacets_Filter_Form $item
	 *
	 * @return void
	 */
	public function create( &$item ) {
		$this->update( $item );
	}

	/**
	 * Persist a filter form's changed props to its `filter-form` post.
	 *
	 * @param XFacets_Filter_Form $item
	 *
	 * @return void
	 */
	public function update( &$item ) {
		$changes = $item->get_changes();

		// Only update the post when the post data changes.
		if ( array_intersect( array( 'name' ), array_keys( $changes ) ) ) {
			$id = wp_insert_post(
				array(
					'ID'          => $item->get_id(),
					'post_type'   => 'xfacets_filter_form',
					'post_status' => 'publish',
					'ping_status' => 'closed',
					'post_author' => get_current_user_id(),
					'post_title'  => $item->get_name(),
				),
				true
			);

			if ( $id && ! is_wp_error( $id ) ) {
				$item->set_id( $id );
			}
		}

		$item->save_meta_data();
		$item->apply_changes();
	}

	/**
	 * Delete a filter form's `filter-form` post (trash, or permanently with `force_delete`).
	 * No-op if the item has no ID yet.
	 *
	 * @param XFacets_Filter_Form $item
	 * @param array               $args {
	 *     @type bool $force_delete Delete permanently instead of trashing. Default false.
	 * }
	 *
	 * @return bool Whether the filter form post was deleted or moved to the trash.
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
	 * Get all filter forms (any post status).
	 *
	 * @return XFacets_Filter_Form[]
	 */
	public function get_forms() {
		$posts = get_posts(
			array(
				'post_status'    => 'any',
				'post_type'      => 'xfacets_filter_form',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		$items = array();

		foreach ( $posts as $id ) {
			$items[] = xfacets_get_filter_form( $id );
		}

		return $items;
	}

	/**
	 * Get the facets belonging to a filter form, ordered by their `order` meta value.
	 *
	 * @param XFacets_Filter_Form $filter_form
	 *
	 * @return XFacets_Facet[] Facets keyed by facet ID.
	 */
	public function get_facets( $filter_form ) {
		$posts = get_posts(
			array(
				'post_status'    => 'any',
				'post_type'      => 'xfacets_facet',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_order',
				'orderby'        => 'meta_value_num',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'   => '_form_id',
						'value' => $filter_form->get_id(),
					),
				),
			)
		);

		$items = array();

		foreach ( $posts as $id ) {
			$facet                     = xfacets_factory_create_facet( $id );
			$items[ $facet->get_id() ] = $facet;
		}

		return $items;
	}
}

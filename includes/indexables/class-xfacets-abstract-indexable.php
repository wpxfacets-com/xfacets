<?php
/**
 * Indexable (write-side) contract.
 *
 * @package XFacets/Indexables
 */

namespace XFacets\Indexables;

defined( 'ABSPATH' ) || exit;

/**
 * Contract for indexing a WP object type (products, …) into Elasticsearch. Covers only the
 * write side — building/pushing documents and deleting them. The
 * read side (building search queries) is a separate contract, `XFacets_Abstract_Query_Builder`.
 * Implemented by `XFacets_Product_Indexable`; instantiate via `xfacets_factory_create_indexable()`.
 *
 * @since 1.0.0
 */
interface XFacets_Abstract_Indexable {
	/**
	 * Get the next batch of item IDs that still need to be synced to Elasticsearch.
	 *
	 * @param array $args { @type int $offset @type int $limit @type bool $only_remaining }
	 *
	 * @return array
	 */
	public function get_items_to_sync( $args );

	/**
	 * Bulk-index a batch of items by ID.
	 *
	 * @param array $items_ids
	 *
	 * @return array|\WP_Error Decoded ES `_bulk` response, or `WP_Error` on failure.
	 */
	public function index_items( $items_ids );

	/**
	 * Whether a given post/item should be indexed at all (e.g. published, indexable post type).
	 *
	 * @param mixed $post Post object or ID.
	 *
	 * @return bool
	 */
	public function is_indexable( $post );

	/**
	 * Get the taxonomies whose terms should be indexed (and trigger resync) for this post.
	 *
	 * @param mixed $post Post object or ID.
	 *
	 * @return \WP_Taxonomy[]
	 */
	public function get_indexable_post_taxonomies( $post );

	/**
	 * Delete a single item from the index by ID.
	 *
	 * @param int $item_id
	 *
	 * @return bool
	 */
	public function delete( $item_id );

	/**
	 * Delete multiple items from the index by ID.
	 *
	 * @param array $items
	 *
	 * @return bool
	 */
	public function delete_items( $items );
}

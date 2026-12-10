<?php
/**
 * WooCommerce Product Bundles integration.
 *
 * @package XFacets/Extensions
 */

defined( 'ABSPATH' ) || exit;

/**
 * Makes bundled products' terms filterable/facetable on the bundle itself: when indexing a
 * "bundle" product, merges each bundled item's terms into the bundle's own `post_tax`, so
 * facets built from taxonomies/attributes also match on what's inside the bundle.
 */
class XFacets_Woocommerce_Bundles {

	/**
	 * Register the WooCommerce Bundles integration hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'xfacets_es_prepare_document', array( __CLASS__, 'es_prepare_document' ), 10, 3 );
		add_filter( 'xfacets_indexable_product_types', array( __CLASS__, 'xfacets_indexable_product_types' ), 10 );
	}

	/**
	 * Add `bundle` to the list of indexable product types.
	 *
	 * @param array $types
	 *
	 * @return array
	 */
	public static function xfacets_indexable_product_types( $types ) {
		$types[] = 'bundle';

		return $types;
	}

	/**
	 * Merge each bundled item's terms into the bundle product's own `post_tax`, so filtering
	 * by a bundled item's taxonomy/attribute also surfaces the bundle.
	 *
	 * @param array                                        $post_args
	 * @param \WP_Post                                     $post
	 * @param XFacets\Indexables\XFacets_Product_Indexable $indexable
	 *
	 * @return array
	 */
	public static function es_prepare_document( $post_args, $post, $indexable ) {
		if ( $post->post_type == 'product' ) {
			// Index bundled items attributes
			/** @var WC_Product_Bundle $bundle */
			$bundle = wc_get_product( $post->ID );
			if ( $bundle->is_type( 'bundle' ) ) {

				/** @var WC_Bundled_Item $bundled_item */
				foreach ( $bundle->get_bundled_items() as $bundled_item ) {
					$post_args['post_tax'] = $post_args['post_tax'] + $indexable->prepare_terms( get_post( $bundled_item->get_product_id() ) );
				}
			}
		}
		return $post_args;
	}
}

XFacets_Woocommerce_Bundles::init();

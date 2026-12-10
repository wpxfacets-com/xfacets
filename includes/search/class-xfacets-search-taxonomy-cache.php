<?php
/**
 * Taxonomy suggestion cache invalidation.
 *
 * @package XFacets/Search
 */
defined( 'ABSPATH' ) || exit;

/** One replaceable revision, never an accumulating list of query cache keys. */
class XFacets_Search_Taxonomy_Cache {
	/**
	 *
	 * @return string
	 */
	public static function revision() {
		// Retire count-based snapshots and enclosing responses after the name-only revision.
		return '3:' . (string) get_option( 'xfacets_taxonomy_revision', '0' );
	}
	/** Invalidate snapshots and enclosing autosuggest responses. */
	public static function invalidate() {
		update_option( 'xfacets_taxonomy_revision', wp_generate_uuid4(), false );
	}
	/** Register local lifecycle hooks; TTL also bounds changes made outside supported APIs. */
	public static function register_hooks() {
		foreach ( array( 'created_term', 'edited_term', 'delete_term', 'set_object_terms', 'deleted_term_relationships', 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_delete_product', 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status', 'save_post_product', 'save_post_product_variation', 'save_post_xfacets_facet', 'trashed_post', 'untrashed_post', 'deleted_post', 'pll_save_post', 'pll_save_term', 'wpml_set_element_language_details' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'invalidate' ), 20, 0 );
		}
		add_action( 'added_option', array( __CLASS__, 'option_updated' ), 20, 1 );
		add_action( 'deleted_option', array( __CLASS__, 'option_updated' ), 20, 1 );
		add_action( 'updated_option', array( __CLASS__, 'option_updated' ), 20, 1 );
	}
	/**
	 *
	 * @param string $option Changed option.
	 */
	public static function option_updated( $option ) {
		if ( in_array( $option, array( 'xfacets_es_config', 'woocommerce_hide_out_of_stock_items', 'WPLANG', 'polylang', 'icl_sitepress_settings' ), true ) ) {
			self::invalidate();
		}
	}
}

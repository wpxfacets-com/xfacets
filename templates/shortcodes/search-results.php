<?php
/**
 * @var $product_ids
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Standard WooCommerce shop loop template hooks.

/**
 * Hook: woocommerce_before_main_content.
 *
 * @hooked woocommerce_output_content_wrapper - 10 (outputs opening divs for the content)
 * @hooked woocommerce_breadcrumb - 20
 * @hooked WC_Structured_Data::generate_website_data() - 30
 */
do_action( 'woocommerce_before_main_content' );

/**
 * Hook: woocommerce_shop_loop_header.
 *
 * @since 8.6.0
 *
 * @hooked woocommerce_product_taxonomy_archive_header - 10
 */
do_action( 'woocommerce_shop_loop_header' );
?>
<div class="woocommerce xfacets-search-results-sc">
	<?php
	if ( $product_ids ) {
		$xfacets_original_post = $GLOBALS['post'] ?? null;

		do_action( 'woocommerce_before_shop_loop' );

		woocommerce_product_loop_start();

		if ( XFacets_Woocommerce::has_submitted_listing() || wc_get_loop_prop( 'total' ) ) {
			foreach ( $product_ids as $xfacets_product_id ) {
				$GLOBALS['post'] = get_post( $xfacets_product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				setup_postdata( $GLOBALS['post'] );

				/**
				 * Hook: woocommerce_shop_loop.
				 */
				do_action( 'woocommerce_shop_loop' );

				// Render product template.
				wc_get_template_part( 'content', 'product' );
			}
		}

		$GLOBALS['post'] = $xfacets_original_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		woocommerce_product_loop_end();

		// Fire standard shop loop hooks when paginating results so we can show result counts and so on.
		do_action( 'woocommerce_after_shop_loop' );

		do_action( 'woocommerce_shortcode_after_products_loop', null );

		wp_reset_postdata();
		wc_reset_loop();
	} else {
		do_action( 'woocommerce_no_products_found' );
	}


	/**
	 * Hook: woocommerce_after_main_content.
	 *
	 * @hooked woocommerce_output_content_wrapper_end - 10 (outputs closing divs for the content)
	 */
	do_action( 'woocommerce_after_main_content' );

	/**
	 * Hook: woocommerce_sidebar.
	 *
	 * @hooked woocommerce_get_sidebar - 10
	 */
	do_action( 'woocommerce_sidebar' );
	?>
</div>

<?php

// do_action( 'woocommerce_after_main_content' );
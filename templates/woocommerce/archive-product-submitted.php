<?php
/**
 * Hybrid-only archive wrapper: reuse the theme shell and the existing prepared product grid.
 *
 * @package XFacets/Templates
 */
defined( 'ABSPATH' ) || exit;

try {
	get_header( 'shop' );
	xfacets()->get_template( 'shortcodes/search-results', array( 'product_ids' => XFacets_Woocommerce::submitted_archive_product_ids() ) );
} finally {
	XFacets_Woocommerce::restore_submitted_archive();
}
get_footer( 'shop' );

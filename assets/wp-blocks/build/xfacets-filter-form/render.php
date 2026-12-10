<?php
/**
 * PHP file to use when rendering the block type on the server to show on the front end.
 *
 * The following variables are exposed to the file:
 *     $attributes (array): The block attributes.
 *     $content (string): The block default content.
 *     $block (WP_Block): The block instance.
 *
 * @see https://github.com/WordPress/gutenberg/blob/trunk/docs/reference-guides/block-api/block-metadata.md#render
 *
 * Renders the `[xfacets_filter_form]` shortcode for the site's default filter form.
 *
 * @package XFacets/Blocks
 */

defined( 'ABSPATH' ) || exit;

$xfacets_filter_form_id = xfacets_get_default_filter_form_id();
?>
<div data-filter-form-id="<?php echo esc_attr( $xfacets_filter_form_id ); ?>" <?php echo wp_kses_data( get_block_wrapper_attributes() ); ?>>
	<?php echo do_shortcode( '[xfacets_filter_form form-id="' . esc_attr( $xfacets_filter_form_id ) . '"]' ); ?>
</div>

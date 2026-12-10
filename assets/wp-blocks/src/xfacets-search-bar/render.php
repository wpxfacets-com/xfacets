<?php
/**
 * Server-render the Search Bar through the same renderer used by the shortcode.
 *
 * @package XFacets/Blocks
 */

defined( 'ABSPATH' ) || exit;

$xfacets_search_bar = xfacets_render_search_bar();

// An empty renderer means the bar is gated off — no managed Elasticsearch, or no results page,
// and the visitor is not someone who can fix either. Emitting the wrapper regardless would leave
// an empty block-styled div holding layout space for a control that is not there.
if ( '' === trim( $xfacets_search_bar ) ) {
	return;
}
?>
<div <?php echo wp_kses_data( get_block_wrapper_attributes() ); ?>>
	<?php echo $xfacets_search_bar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside xfacets_render_search_bar(). ?>
</div>

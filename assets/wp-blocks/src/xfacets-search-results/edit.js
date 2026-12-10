import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';

/**
 * Editor placeholder for the search-results block (the actual frontend markup is server-
 * rendered by `render.php` via the `[xfacets_search_results]` shortcode — this component
 * only affects what's shown inside the block editor).
 */
export default function Edit( props) {
	return (
		<div {...useBlockProps()}>
			<div className="components-placeholder">
				<div className="components-placeholder__label">
					<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" width="24" height="24" aria-hidden="true" focusable="false">
						<path d="M16 4.2v1.5h2.5v12.5H16v1.5h4V4.2h-4zM4.2 19.8h4v-1.5H5.8V5.8h2.5V4.2h-4l-.1 15.6zm5.1-3.1l1.4.6 4-10-1.4-.6-4 10z"></path>
					</svg>
					{__( 'XFacets Search Results', 'xfacets' )}
				</div>
				<div>
					{ __( 'Items filtered with the XFacets Filter Form Block will be displayed here, using the default woocommerce archive template.', 'xfacets' ) }
				</div>


			</div>
		</div>
	);
}

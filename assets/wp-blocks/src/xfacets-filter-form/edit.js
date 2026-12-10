/**
 * Retrieves the translation of text.
 *
 * @see https://developer.wordpress.org/block-editor/reference-guides/packages/packages-i18n/
 */
import { __ } from '@wordpress/i18n';

/**
 * React hook that is used to mark the block wrapper element.
 * It provides all the necessary props like the class name.
 *
 * @see https://developer.wordpress.org/block-editor/reference-guides/packages/packages-block-editor/#useblockprops
 */
import { useBlockProps } from '@wordpress/block-editor';

/**
 * The edit function describes the structure of your block in the context of the
 * editor. This represents what the editor will render when the block is used.
 *
 * @see https://developer.wordpress.org/block-editor/reference-guides/block-api/block-edit-save/#edit
 *
 * @return {Element} Element to render.
 */
export default function Edit() {
	return (
		<div { ...useBlockProps() }>
			<div className="components-placeholder">
				<div className="components-placeholder__label">
					<svg
						viewBox="0 0 24 24"
						xmlns="http://www.w3.org/2000/svg"
						width="24"
						height="24"
						aria-hidden="true"
						focusable="false"
					>
						<path d="M16 4.2v1.5h2.5v12.5H16v1.5h4V4.2h-4zM4.2 19.8h4v-1.5H5.8V5.8h2.5V4.2h-4l-.1 15.6zm5.1-3.1l1.4.6 4-10-1.4-.6-4 10z"></path>
					</svg>
					{ __( 'XFacets Filter Form', 'xfacets' ) }
				</div>
				<div>
					<a
						href="admin.php?page=xfacets-filter-forms"
						target="_blank"
						rel="noreferrer noopener"
					>
						{ __( 'Defined facets', 'xfacets' ) }
					</a>{ ' ' }
					{ __( 'will show up here.', 'xfacets' ) }
				</div>
			</div>
		</div>
	);
}

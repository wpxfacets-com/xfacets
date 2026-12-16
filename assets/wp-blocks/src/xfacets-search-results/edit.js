import { __, sprintf } from '@wordpress/i18n';
import {
	BlockControls,
	InspectorControls,
	store as blockEditorStore,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Button,
	PanelBody,
	ToolbarButton,
	ToolbarGroup,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';

import { searchResultsIcon } from '../shared/icons';

function hasBlockByName( blocks, blockName ) {
	if ( ! Array.isArray( blocks ) ) {
		return false;
	}
	for ( const block of blocks ) {
		if ( block.name === blockName ) {
			return true;
		}
		if (
			Array.isArray( block.innerBlocks ) &&
			hasBlockByName( block.innerBlocks, blockName )
		) {
			return true;
		}
	}
	return false;
}

const inspectorRowStyle = {
	display: 'flex',
	justifyContent: 'space-between',
	alignItems: 'center',
	fontSize: '12px',
	gap: '8px',
	marginBottom: '8px',
};

const inspectorKeyStyle = {
	color: '#757575',
};

const inspectorValStyle = {
	fontWeight: 500,
	color: '#1e1e1e',
	textAlign: 'right',
};

export default function Edit() {
	const state = window.xfacetsSearchResultsEditor || {};
	const columns = Math.max( 1, Number( state.columns ) || 4 );
	const perPage = Math.max( 1, Number( state.per_page ) || columns * 4 );
	const filtersUrl = state.filters_url || 'admin.php?page=xfacets-filter-forms';
	const catalogSettingsUrl =
		state.catalog_settings_url ||
		'customize.php?autofocus[section]=woocommerce_product_catalog';

	const previewCols = Math.min( Math.max( columns, 2 ), 5 );
	const cardCount = previewCols * 2;

	const { hasBlocks, hasFilterForm } = useSelect( ( select ) => {
		const editor = select( blockEditorStore );
		const blocks = editor && editor.getBlocks ? editor.getBlocks() : [];
		return {
			hasBlocks: blocks.length > 0,
			hasFilterForm: hasBlockByName( blocks, 'xfacets/filter-form' ),
		};
	}, [] );

	const showMissingFilterNotice = hasBlocks && ! hasFilterForm;

	return (
		<>
			<BlockControls>
				<ToolbarGroup>
					<ToolbarButton
						href={ filtersUrl }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Manage Filters', 'xfacets' ) } ↗
					</ToolbarButton>
				</ToolbarGroup>
			</BlockControls>

			<InspectorControls>
				<PanelBody
					title={ __( 'Storefront Layout', 'xfacets' ) }
					initialOpen
				>
					<div style={ inspectorRowStyle }>
						<span style={ inspectorKeyStyle }>
							{ __( 'Template', 'xfacets' ) }
						</span>
						<span style={ inspectorValStyle }>
							{ __( 'WooCommerce archive', 'xfacets' ) }
						</span>
					</div>
					<div style={ inspectorRowStyle }>
						<span style={ inspectorKeyStyle }>
							{ __( 'Columns', 'xfacets' ) }
						</span>
						<span style={ inspectorValStyle }>
							{ sprintf(
								/* translators: %d: number of WooCommerce product columns per row. */
								__( '%d per row', 'xfacets' ),
								columns
							) }
						</span>
					</div>
					<div style={ inspectorRowStyle }>
						<span style={ inspectorKeyStyle }>
							{ __( 'Products / page', 'xfacets' ) }
						</span>
						<span style={ inspectorValStyle }>{ perPage }</span>
					</div>
					<div style={ inspectorRowStyle }>
						<span style={ inspectorKeyStyle }>
							{ __( 'Filter source', 'xfacets' ) }
						</span>
						<span style={ inspectorValStyle }>
							{ __( 'Site Filters', 'xfacets' ) }
						</span>
					</div>
					<p
						style={ {
							fontSize: '12px',
							color: '#757575',
							margin: '10px 0 12px',
							lineHeight: 1.45,
						} }
					>
						{ __(
							'Grid columns and product card layout come from WooCommerce and your active theme.',
							'xfacets'
						) }
					</p>
					<Button
						variant="secondary"
						href={ catalogSettingsUrl }
						target="_blank"
						rel="noopener noreferrer"
						style={ { width: '100%', justifyContent: 'center' } }
					>
						{ __( 'WooCommerce Catalog Settings', 'xfacets' ) } ↗
					</Button>
				</PanelBody>
			</InspectorControls>

			<div { ...useBlockProps() }>
				<div className="xfacets-be-results">
					<div className="xfacets-be-results__header">
						<div className="xfacets-be-results__identity">
							<span
								className="xfacets-be-results__mark"
								aria-hidden="true"
							>
								{ searchResultsIcon }
							</span>
							<span className="xfacets-be-results__title">
								{ __( 'XFacets Search Results', 'xfacets' ) }
							</span>
						</div>
						<span className="xfacets-be-results__pill">
							{ sprintf(
								/* translators: 1: number of columns, 2: products per page. */
								__( '%1$d cols · %2$d/page', 'xfacets' ),
								columns,
								perPage
							) }
						</span>
					</div>

					<div className="xfacets-be-results__body">
						{ showMissingFilterNotice && (
							<div
								className="xfacets-be-results__notice"
								role="status"
							>
								<span aria-hidden="true">⚠</span>
								<div>
									<strong>
										{ __(
											'No Filter Form block on this page.',
											'xfacets'
										) }
									</strong>{ ' ' }
									{ __(
										'Products will still display here, and any Filter Form placed in a theme sidebar or widget will filter them.',
										'xfacets'
									) }
								</div>
							</div>
						) }

						<div
							className="xfacets-be-results__preview"
							aria-hidden="true"
						>
							<div className="xfacets-be-results__toolbar">
								<span className="xfacets-be-results__count">
									{ sprintf(
										/* translators: %d: number of products per page. */
										__( 'Showing 1–%d results', 'xfacets' ),
										perPage
									) }
								</span>
								<span className="xfacets-be-results__sort">
									{ __( 'Default sorting', 'xfacets' ) } ▾
								</span>
							</div>

							<div className="xfacets-be-results__chips">
								<span className="xfacets-be-results__chip">
									{ __( 'Filter: Option 1', 'xfacets' ) } ×
								</span>
								<span className="xfacets-be-results__chip">
									{ __( 'Filter: Option 2', 'xfacets' ) } ×
								</span>
								<span className="xfacets-be-results__clear">
									{ __( 'Clear all', 'xfacets' ) }
								</span>
							</div>

							<div
								className="xfacets-be-results__grid"
								style={ { '--xfacets-cols': previewCols } }
							>
								{ Array.from( { length: cardCount } ).map(
									( _, idx ) => (
										<div
											key={ idx }
											className="xfacets-be-results__card"
										>
											<div className="xfacets-be-results__img">
												<svg
													width="24"
													height="24"
													viewBox="0 0 24 24"
													fill="none"
													stroke="currentColor"
													strokeWidth="1.5"
												>
													<rect
														x="3"
														y="4"
														width="18"
														height="16"
														rx="2"
													/>
													<circle
														cx="8.5"
														cy="9.5"
														r="1.5"
													/>
													<path d="m21 16-5-5-6 6-2.5-2.5L3 19" />
												</svg>
											</div>
											<div className="xfacets-be-results__lines">
												<div className="xfacets-be-results__bar" />
												<div className="xfacets-be-results__bar xfacets-be-results__bar--short" />
												<div className="xfacets-be-results__bar xfacets-be-results__bar--price" />
											</div>
											<div className="xfacets-be-results__btn" />
										</div>
									)
								) }
							</div>

							<div className="xfacets-be-results__pagination">
								<span className="xfacets-be-results__page xfacets-be-results__page--active">
									1
								</span>
								<span className="xfacets-be-results__page">
									2
								</span>
								<span className="xfacets-be-results__page">
									3
								</span>
								<span className="xfacets-be-results__page">
									→
								</span>
							</div>
						</div>
					</div>

					<div className="xfacets-be-results__footer">
						<span>
							{ __(
								'Preview placeholder · Renders your WooCommerce product template',
								'xfacets'
							) }
						</span>
						<span>{ __( 'Live AJAX updates', 'xfacets' ) }</span>
					</div>
				</div>
			</div>
		</>
	);
}

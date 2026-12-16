import { __, _n, sprintf } from '@wordpress/i18n';
import {
	BlockControls,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Button,
	PanelBody,
	ToolbarButton,
	ToolbarGroup,
} from '@wordpress/components';
import { useState } from '@wordpress/element';

import { filterFormIcon } from '../shared/icons';

const MAX_COLLAPSED_FACETS = 5;

const GENERIC_SWATCHES = [
	{ color: '#1e1e1e', label: __( 'Option 1', 'xfacets' ) },
	{ color: '#3b82f6', label: __( 'Option 2', 'xfacets' ) },
	{ color: '#f8fafc', label: __( 'Option 3', 'xfacets' ) },
	{ color: '#10b981', label: __( 'Option 4', 'xfacets' ) },
];

function FacetSchematic( { facet } ) {
	const display = facet.display_type || 'checkbox';
	let typeBadge = __( 'List', 'xfacets' );
	let preview = null;

	if ( 'search' === display ) {
		typeBadge = __( 'Search', 'xfacets' );
		preview = (
			<div className="xfacets-be__mock-input">
				<svg
					width="12"
					height="12"
					viewBox="0 0 16 16"
					fill="none"
					aria-hidden="true"
					focusable="false"
				>
					<circle
						cx="6.5"
						cy="6.5"
						r="4.5"
						stroke="currentColor"
						strokeWidth="1.5"
					/>
					<path
						d="m10 10 4 4"
						stroke="currentColor"
						strokeWidth="1.5"
						strokeLinecap="round"
					/>
				</svg>
				<span>{ __( 'Search…', 'xfacets' ) }</span>
			</div>
		);
	} else if ( 'slider' === display || 'single_range' === display ) {
		typeBadge = __( 'Range', 'xfacets' );
		preview = (
			<div className="xfacets-be__mock-slider">
				<div className="xfacets-be__mock-slider-track">
					<div className="xfacets-be__mock-slider-fill" />
					<div
						className="xfacets-be__mock-slider-thumb"
						style={ { left: '16%' } }
					/>
					<div
						className="xfacets-be__mock-slider-thumb"
						style={ { left: '78%' } }
					/>
				</div>
				<div className="xfacets-be__mock-slider-vals">
					<span>{ __( 'Min', 'xfacets' ) }</span>
					<span>{ __( 'Max', 'xfacets' ) }</span>
				</div>
			</div>
		);
	} else if ( facet.use_swatches ) {
		typeBadge = __( 'Swatches', 'xfacets' );
		preview = (
			<div className="xfacets-be__mock-swatches">
				{ GENERIC_SWATCHES.map( ( swatch ) => (
					<span key={ swatch.label } className="xfacets-be__swatch">
						<span
							className="xfacets-be__swatch-dot"
							style={ { background: swatch.color } }
						/>
						{ swatch.label }
					</span>
				) ) }
			</div>
		);
	} else if ( 'buttons' === facet.value_layout ) {
		typeBadge = __( 'Buttons', 'xfacets' );
		preview = (
			<div className="xfacets-be__mock-buttons">
				<span className="xfacets-be__btn-chip">
					{ __( 'Option 1', 'xfacets' ) }
				</span>
				<span className="xfacets-be__btn-chip xfacets-be__btn-chip--active">
					{ __( 'Option 2', 'xfacets' ) }
				</span>
				<span className="xfacets-be__btn-chip">
					{ __( 'Option 3', 'xfacets' ) }
				</span>
			</div>
		);
	} else if ( 'rating' === display ) {
		typeBadge = __( 'Rating', 'xfacets' );
		preview = (
			<div className="xfacets-be__mock-stars">
				<div>
					★★★★★
					<span className="xfacets-be__mock-stars-label">
						{ __( '& up', 'xfacets' ) }
					</span>
				</div>
				<div>
					★★★★☆
					<span className="xfacets-be__mock-stars-label">
						{ __( '& up', 'xfacets' ) }
					</span>
				</div>
			</div>
		);
	} else if ( facet.is_toggle ) {
		typeBadge = __( 'Toggle', 'xfacets' );
		preview = (
			<div className="xfacets-be__mock-list">
				<div className="xfacets-be__mock-row">
					<span className="xfacets-be__mock-box" />
					<span>{ facet.title }</span>
					<span className="xfacets-be__mock-count">12</span>
				</div>
			</div>
		);
	} else if ( 'radio' === display ) {
		typeBadge = __( 'Radio', 'xfacets' );
		preview = (
			<div className="xfacets-be__mock-list">
				<div className="xfacets-be__mock-row">
					<span className="xfacets-be__mock-radio xfacets-be__mock-radio--checked" />
					<span>{ __( 'Option 1', 'xfacets' ) }</span>
					<span className="xfacets-be__mock-count">12</span>
				</div>
				<div className="xfacets-be__mock-row">
					<span className="xfacets-be__mock-radio" />
					<span>{ __( 'Option 2', 'xfacets' ) }</span>
					<span className="xfacets-be__mock-count">8</span>
				</div>
				<div className="xfacets-be__mock-row">
					<span className="xfacets-be__mock-radio" />
					<span>{ __( 'Option 3', 'xfacets' ) }</span>
					<span className="xfacets-be__mock-count">5</span>
				</div>
			</div>
		);
	} else {
		preview = (
			<div className="xfacets-be__mock-list">
				<div className="xfacets-be__mock-row">
					<span className="xfacets-be__mock-box xfacets-be__mock-box--checked" />
					<span>{ __( 'Option 1', 'xfacets' ) }</span>
					<span className="xfacets-be__mock-count">12</span>
				</div>
				<div className="xfacets-be__mock-row">
					<span className="xfacets-be__mock-box" />
					<span>{ __( 'Option 2', 'xfacets' ) }</span>
					<span className="xfacets-be__mock-count">8</span>
				</div>
				<div className="xfacets-be__mock-row">
					<span className="xfacets-be__mock-box" />
					<span>{ __( 'Option 3', 'xfacets' ) }</span>
					<span className="xfacets-be__mock-count">5</span>
				</div>
			</div>
		);
	}

	return (
		<div className="xfacets-be__facet">
			<div className="xfacets-be__facet-head">
				<span className="xfacets-be__facet-name">{ facet.title }</span>
				<span className="xfacets-be__facet-type">{ typeBadge }</span>
			</div>
			<div className="xfacets-be__schematic" aria-hidden="true">
				{ preview }
			</div>
		</div>
	);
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

const statusDotStyle = {
	display: 'inline-block',
	width: '7px',
	height: '7px',
	borderRadius: '50%',
	background: '#16a34a',
	marginRight: '5px',
};

export default function Edit() {
	const [ expanded, setExpanded ] = useState( false );
	const state = window.xfacetsFilterFormEditor || {};
	const facets = Array.isArray( state.facets ) ? state.facets : [];
	const filtersUrl = state.filters_url || 'admin.php?page=xfacets-filter-forms';
	const engineLabel =
		'elasticsearch' === state.engine
			? __( 'Managed Elasticsearch', 'xfacets' )
			: __( 'WordPress local', 'xfacets' );

	const alwaysFacets = facets.filter(
		( facet ) => 'always' === ( facet.show_when || 'always' )
	);
	const searchOnlyCount = facets.filter(
		( facet ) => 'search_only' === facet.show_when
	).length;
	const hiddenCount = facets.filter(
		( facet ) => 'hidden' === facet.show_when
	).length;

	const visibleSlice = expanded
		? alwaysFacets
		: alwaysFacets.slice( 0, MAX_COLLAPSED_FACETS );
	const remaining = alwaysFacets.length - visibleSlice.length;

	const conditionalParts = [];
	if ( searchOnlyCount > 0 ) {
		conditionalParts.push(
			sprintf(
				/* translators: %d: number of search-only facets. */
				__( '%d search-only', 'xfacets' ),
				searchOnlyCount
			)
		);
	}
	if ( hiddenCount > 0 ) {
		conditionalParts.push(
			sprintf(
				/* translators: %d: number of hidden preset facets. */
				__( '%d hidden', 'xfacets' ),
				hiddenCount
			)
		);
	}

	return (
		<>
			<BlockControls>
				<ToolbarGroup>
					<ToolbarButton
						href={ filtersUrl }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Edit Filters', 'xfacets' ) } ↗
					</ToolbarButton>
				</ToolbarGroup>
			</BlockControls>

			<InspectorControls>
				<PanelBody title={ __( 'Site Filters', 'xfacets' ) } initialOpen>
					<div style={ inspectorRowStyle }>
						<span style={ inspectorKeyStyle }>
							{ __( 'Engine', 'xfacets' ) }
						</span>
						<span style={ inspectorValStyle }>
							<span style={ statusDotStyle } aria-hidden="true" />
							{ engineLabel }
						</span>
					</div>
					<div style={ inspectorRowStyle }>
						<span style={ inspectorKeyStyle }>
							{ __( 'Visible facets', 'xfacets' ) }
						</span>
						<span style={ inspectorValStyle }>
							{ alwaysFacets.length }
						</span>
					</div>
					{ searchOnlyCount > 0 && (
						<div style={ inspectorRowStyle }>
							<span style={ inspectorKeyStyle }>
								{ __( 'Search only', 'xfacets' ) }
							</span>
							<span style={ inspectorValStyle }>
								{ searchOnlyCount }
							</span>
						</div>
					) }
					{ hiddenCount > 0 && (
						<div style={ inspectorRowStyle }>
							<span style={ inspectorKeyStyle }>
								{ __( 'Hidden presets', 'xfacets' ) }
							</span>
							<span style={ inspectorValStyle }>
								{ hiddenCount }
							</span>
						</div>
					) }
					<p
						style={ {
							fontSize: '12px',
							color: '#757575',
							margin: '10px 0 12px',
							lineHeight: 1.45,
						} }
					>
						{ __(
							'Facets, ordering, swatches, and display types are configured once in XFacets → Filters and shared across the site.',
							'xfacets'
						) }
					</p>
					<Button
						variant="secondary"
						href={ filtersUrl }
						target="_blank"
						rel="noopener noreferrer"
						style={ { width: '100%', justifyContent: 'center' } }
					>
						{ __( 'Manage Filters', 'xfacets' ) } ↗
					</Button>
				</PanelBody>
			</InspectorControls>

			<div { ...useBlockProps() }>
				<div className="xfacets-be">
					<div className="xfacets-be__header">
						<div className="xfacets-be__identity">
							<span className="xfacets-be__mark" aria-hidden="true">
								{ filterFormIcon }
							</span>
							<span className="xfacets-be__title">
								{ __( 'XFacets Filters', 'xfacets' ) }
							</span>
						</div>
						{ alwaysFacets.length > 0 && (
							<span className="xfacets-be__pill">
								{ sprintf(
									/* translators: %d: number of active visible filters. */
									__( '%d active', 'xfacets' ),
									alwaysFacets.length
								) }
							</span>
						) }
					</div>

					{ facets.length === 0 ? (
						<div className="xfacets-be__empty">
							<span
								className="xfacets-be__empty-icon"
								aria-hidden="true"
							>
								{ filterFormIcon }
							</span>
							<div className="xfacets-be__empty-title">
								{ __( 'No filters configured yet', 'xfacets' ) }
							</div>
							<p className="xfacets-be__empty-text">
								{ __(
									'Add facets like Price, Brand, or Category to display them here on the storefront.',
									'xfacets'
								) }
							</p>
							<a
								className="xfacets-be__cta"
								href={ filtersUrl }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ __( 'Configure Filters', 'xfacets' ) } ↗
							</a>
						</div>
					) : (
						<>
							{ visibleSlice.length > 0 ? (
								<div className="xfacets-be__filters-body">
									{ visibleSlice.map( ( facet ) => (
										<FacetSchematic
											key={ facet.id || facet.title }
											facet={ facet }
										/>
									) ) }
								</div>
							) : (
								<div className="xfacets-be__empty">
									<div className="xfacets-be__empty-title">
										{ __(
											'Only conditional or hidden filters configured',
											'xfacets'
										) }
									</div>
									<p className="xfacets-be__empty-text">
										{ __(
											'Add an always-visible facet or adjust display conditions in XFacets → Filters.',
											'xfacets'
										) }
									</p>
								</div>
							) }

							<div className="xfacets-be__footer">
								<div className="xfacets-be__footer-row">
									{ remaining > 0 ? (
										<button
											type="button"
											className="xfacets-be__expand-btn"
											onClick={ () => setExpanded( true ) }
										>
											{ sprintf(
												/* translators: %d: number of additional filters hidden in the editor preview. */
												_n(
													'+ %d more filter',
													'+ %d more filters',
													remaining,
													'xfacets'
												),
												remaining
											) }
										</button>
									) : alwaysFacets.length >
									  MAX_COLLAPSED_FACETS ? (
										<button
											type="button"
											className="xfacets-be__expand-btn"
											onClick={ () => setExpanded( false ) }
										>
											{ __( 'Show fewer', 'xfacets' ) }
										</button>
									) : (
										<span>
											{ sprintf(
												/* translators: %d: total number of visible filters shown in the editor preview. */
												_n(
													'%d filter shown',
													'All %d filters shown',
													alwaysFacets.length,
													'xfacets'
												),
												alwaysFacets.length
											) }
										</span>
									) }

									<a
										className="xfacets-be__link"
										href={ filtersUrl }
										target="_blank"
										rel="noopener noreferrer"
									>
										{ __( 'Edit filters', 'xfacets' ) } ↗
									</a>
								</div>

								{ conditionalParts.length > 0 && (
									<div className="xfacets-be__conditional">
										{ sprintf(
											/* translators: %s: summary of conditional and hidden facets, e.g. "1 search-only · 1 hidden". */
											__( 'Also configured: %s', 'xfacets' ),
											conditionalParts.join( ' · ' )
										) }
									</div>
								) }
							</div>
						</>
					) }
				</div>
			</div>
		</>
	);
}

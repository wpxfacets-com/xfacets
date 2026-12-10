import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';

export default function Edit() {
	const state = window.xfacetsSearchBarEditor || {};
	const warning = ! state.configured || ! state.valid;

	return (
		<div { ...useBlockProps() }>
			<div style={ { maxWidth: '400px' } }>
				<label style={ { display: 'block', marginBottom: '6px', fontSize: '12px', fontWeight: 600 } }>
					{ __( 'XFacets Search Bar', 'xfacets' ) }
				</label>
				<div style={ { position: 'relative' } }>
					<span aria-hidden="true" style={ { position: 'absolute', left: '11px', top: '8px', color: '#999' } }>⌕</span>
					<input
						type="search"
						readOnly
						placeholder={ state.placeholder || __( 'Search the store…', 'xfacets' ) }
						style={ { width: '100%', height: '36px', padding: '0 32px', border: '1px solid #e4e4e4', borderRadius: '4px', background: '#f7f7f7' } }
					/>
				</div>
				{ warning && (
					<p style={ { margin: '8px 0 0', padding: '8px 10px', color: '#7a4b00', borderLeft: '3px solid #dba617', background: '#fff8e5', fontSize: '12px' } }>
						{ state.warning || __( 'The WooCommerce Shop page is the results-page fallback until Search Bar settings are saved.', 'xfacets' ) }{ ' ' }
						{ state.settings_url && <a href={ state.settings_url }>{ __( 'Open Search Bar settings', 'xfacets' ) }</a> }
					</p>
				) }
			</div>
		</div>
	);
}

// Display conditions shared by the facets sidebar, the applied-filter chips and the store's page
// context, so "rendered on this page" has one definition.

/**
 * Whether the page is showing results for a global catalog query.
 *
 * Stated by the server in `xfacets_search_data`, never inferred from markup, so PHP and Vue agree
 * on one definition.
 *
 * @returns {boolean}
 */
export function isSearchMode() {
	return !! ( typeof xfacets_search_data !== 'undefined' && xfacets_search_data.is_search_mode )
}

/**
 * Whether a facet's `show_when` condition lets it render on this page.
 *
 * A facet this rejects is not a visitor filter: the visitor can neither see nor change it, so its
 * server-rendered selection is the page's own context (for example a hidden category pin).
 *
 * @param {Object} facet
 * @param {boolean} [searchMode]
 * @returns {boolean}
 */
export function displayConditionAllows( facet, searchMode = isSearchMode() ) {
	if ( 'hidden' === facet.show_when ) {
		return false
	}
	if ( 'search_only' === facet.show_when ) {
		return searchMode
	}
	return true
}

/**
 * Whether a facet offers shoppers the per-value exclusion control.
 *
 * The server already sends the effective `enable_exclude` (see `XFacets_Facet::jsonSerialize()`);
 * the type check repeats it so a stale or malformed configuration can never put the control on a
 * Search, radio, rating or range facet, or on a facet shown as buttons. This decides the control
 * only: exclusions the URL or the page context carries apply and stay removable from the active
 * filters either way.
 *
 * @param {Object} facet
 * @returns {boolean}
 */
export function offersValueExclusion( facet ) {
	return true === facet?.enable_exclude && 'refinement_list' === facet.type && 'checkbox' === facet.display_type && ! offersButtonLayout( facet )
}

/**
 * Whether a facet shows swatches for its mapped values.
 *
 * The server sends the effective `use_swatches` (see `XFacets_Facet::jsonSerialize()`); the type
 * check repeats it so a stale configuration can never decorate a facet that cannot use swatches.
 * Swatches are presentation only: labels, counts and filtering are the same either way.
 *
 * @param {Object} facet
 * @returns {boolean}
 */
export function offersSwatches( facet ) {
	return true === facet?.use_swatches && 'refinement_list' === facet.type && [ 'checkbox', 'radio' ].includes( facet.display_type ) && ! offersButtonLayout( facet )
}

/**
 * Whether a facet shows its values as compact text buttons instead of a list.
 *
 * The server sends the effective `value_layout` (see `XFacets_Facet::jsonSerialize()`); the type
 * check repeats it so a stale configuration can never turn a range, rating or Search facet into
 * buttons. Each button is still the facet's native checkbox or radio, so selection, counts and
 * filtering are the same as in the list. Buttons show text labels only: no swatches and no
 * exclusion control.
 *
 * @param {Object} facet
 * @returns {boolean}
 */
export function offersButtonLayout( facet ) {
	return 'buttons' === facet?.value_layout && 'refinement_list' === facet.type && [ 'checkbox', 'radio' ].includes( facet.display_type )
}

/**
 * Match a shopper's literal query against the displayed labels in their existing order.
 * The matched ranges also provide safe text for the highlighted portion of each label.
 *
 * @param {Array} values Values from the current facet response.
 * @param {string} query
 * @returns {Map<Object, Array<string>>|null} Null for an empty query, otherwise matching rows and their label parts.
 */
export function matchFacetValueLabels( values, query ) {
	const term = query.trim()
	if ( ! term ) {
		return null
	}

	const pattern = new RegExp( term.replace( /[.*+?^$(){}|[\]\\]/g, '\\$&' ), 'iu' )
	const matches = new Map()
	for ( const value of values ) {
		const label = String( value.label ?? '' )
		const match = pattern.exec( label )
		if ( match ) {
			const end = match.index + match[0].length
			matches.set( value, [ label.slice( 0, match.index ), match[0], label.slice( end ) ] )
		}
	}
	return matches
}

/**
 * Whether a value row's `swatch` is something the row may render: a `#rrggbb` color or an
 * http(s) image URL. Anything else renders the plain row.
 *
 * @param {*} swatch
 * @returns {boolean}
 */
export function isRenderableSwatch( swatch ) {
	if ( ! swatch || 'object' !== typeof swatch ) {
		return false
	}
	if ( 'color' === swatch.type ) {
		return 'string' === typeof swatch.color && /^#[0-9a-f]{6}$/.test( swatch.color )
	}
	if ( 'image' === swatch.type ) {
		return 'string' === typeof swatch.src && /^https?:\/\/[^\s"'<>]+$/i.test( swatch.src )
	}
	return false
}

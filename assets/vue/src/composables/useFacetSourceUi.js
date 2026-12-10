// Resolves human-readable "Source" and "Source value" labels for a facet, from the bootstrap
// config passed by PHP — replacing the old DOM-scraping helpers (`map_facet_source_to_ui` /
// `map_facet_source_value_to_ui`) that read `<option>` text and field types straight out of
// the rendered form.

/**
 * @param {Object} config Bootstrap config, with `sources` and `source_values` (see PHP
 *        `XFacets_Admin_Filter_Forms::build_admin_config()`).
 * @returns {{ sourceLabel: Function, sourceValueLabel: Function }}
 */
export function useFacetSourceUi( config ) {
	const sources = config.sources || []
	const sourceValues = config.source_values || {}

	/**
	 * @param {Object} facet
	 * @returns {string} Label of the facet's `source` (e.g. "Taxonomy").
	 */
	function sourceLabel( facet ) {
		const match = sources.find( ( s ) => s.id === facet.source )
		return match ? match.name : ''
	}

	/**
	 * @param {Object} facet
	 * @returns {string} Human-readable label for the facet's selected source value.
	 */
	function sourceValueLabel( facet ) {
		const source = facet.source
		if ( ! source ) {
			return ''
		}
		const value = facet.source_value[ source ]

		// Sources backed by a select: look the label up in the option list.
		if ( sourceValues[ source ] ) {
			const option = sourceValues[ source ].find( ( o ) => o.value === value )
			return option ? option.label : ( value || '' )
		}

		// Free-text sources (meta_field): the raw value is the label.
		return value || ''
	}

	return { sourceLabel, sourceValueLabel }
}

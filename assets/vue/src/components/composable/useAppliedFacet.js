import { useSearchStore } from '@/stores/search-store'
import { SOURCES } from '@/facet-usage/classifier.js'

/**
 * Composable backing the "applied filters" chips for a single facet: provides a
 * `remove_filter` action that clears either one selected value or the whole facet, and a
 * `remove_exclusion` action that clears one excluded value.
 *
 * @param {Object} facet
 */
export default function useAppliedFacet( facet ) {
	const store = useSearchStore()

	/**
	 * @param {*} [value] A single value to remove; when omitted, clears every selected
	 *        value for this facet.
	 */
	let remove_filter = function (value = null) {
		if (value !== null) {
			store.remove_facet_value( facet.slug, value )
		} else {
			store.set_facet_selected_value( facet.slug, [] )
		}

		// Removing a chip is the shopper's own change to that facet.
		store.search_products( { source: SOURCES.MANUAL, facet: facet.slug } );
	}

	/**
	 * Clear one exclusion of this facet.
	 *
	 * @param {string|number} value
	 * @returns {Promise<void>} Settles once the refinement's response has been handled.
	 */
	let remove_exclusion = function ( value ) {
		store.remove_excluded_facet_value( facet.slug, String( value ) )

		return store.search_products( { source: SOURCES.MANUAL, facet: facet.slug } );
	}

	return { remove_filter, remove_exclusion }
}
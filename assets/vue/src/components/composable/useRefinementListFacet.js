import { useSearchStore } from '@/stores/search-store'
import { SOURCES } from '@/facet-usage/classifier.js'
import {computed} from "vue";

/**
 * Composable for a refinement-list-style facet (checkbox list, radio, or rating): term
 * selection/exclusion and the (optionally truncated) list of visible terms.
 *
 * @param {Object} facet
 * @param {import('vue').Ref<boolean>} see_more_tags Whether "see more" has been expanded.
 */
export default function useRefinementListFacet( facet, see_more_tags ) {
	const store = useSearchStore()

	/**
	 * Select/deselect a term. For `radio`/`rating` facets, replaces the selection
	 * (single-value); for others, adds to the existing multi-value selection.
	 *
	 * @param {string|number} slug
	 * @returns {Promise<void>} Settles once the refinement's response has been handled.
	 */
	let term_click = function ( slug ) {
		slug = slug.toString() // all urls values are strings, but facets can be numeric
		let selected_values = store.facets[facet.slug].selected_values

		if ( !selected_values.includes( slug ) ) {
			if ( facet.display_type == 'radio' || facet.display_type == 'rating' ) {
				store.set_facet_selected_value( facet.slug, [ slug ] )
			} else {
				store.add_facet_value( facet.slug, slug )
			}
			store.remove_excluded_facet_value( facet.slug, slug )
		} else {
			store.remove_facet_value( facet.slug, slug )
		}

		return store.search_products( { source: SOURCES.MANUAL, facet: facet.slug } );
	}

	/**
	 * Exclude a term, or clear its exclusion when it is already excluded. Excluding also removes
	 * it from the selection, so a value is never included and excluded at once; `term_click()`
	 * does the reverse.
	 *
	 * @param {string|number} slug
	 * @returns {Promise<void>} Settles once the refinement's response has been handled.
	 */
	let exclude_term_click = function( slug ) {
		slug = slug.toString()
		let selected_values = store.facets[facet.slug].selected_values_excluded

		if ( !selected_values.includes( slug ) ) {
			store.add_excluded_facet_value( facet.slug, slug )
			store.remove_facet_value( facet.slug, slug )
		} else {
			store.remove_excluded_facet_value( facet.slug, slug )
		}

		return store.search_products( { source: SOURCES.MANUAL, facet: facet.slug } );
	}

	/**
	 * @returns {Array} The facet's aggregation values, truncated to `limit_visible_terms`
	 *          when `show_see_more` is enabled and "see more" hasn't been clicked yet.
	 */
	let terms = computed( function () {
		let values = store.facets[facet.slug].values
		if ( ! facet.show_see_more ) {
			return values
		}
		if ( ! see_more_tags.value ) {
			return values.slice( 0, facet.limit_visible_terms )
		}
		return values
	})

	/**
	 * Values arrive as strings from the URL but as numbers from numeric meta buckets, so compare
	 * as strings; otherwise a literal `0` row would never show as selected or excluded.
	 *
	 * @param {string|number} slug
	 * @returns {boolean}
	 */
	let is_selected = function ( slug ) {
		return store.facets[facet.slug].selected_values.includes( String( slug ) )
	}

	/**
	 * @param {string|number} slug
	 * @returns {boolean}
	 */
	let is_excluded = function ( slug ) {
		return ( store.facets[facet.slug].selected_values_excluded || [] ).includes( String( slug ) )
	}

	return { term_click, exclude_term_click, is_selected, is_excluded, terms }
}
import RefinementListFacet from '@/components/facets/RefinementListFacet.vue'
import SearchFacet from '@/components/facets/SearchFacet.vue'
import RangeFacet from '@/components/facets/RangeFacet.vue'
import RatingFacet from '@/components/facets/RatingFacet.vue'

import RefinementListAppliedFacet from '@/components/facets/applied-facets/RefinementListAppliedFacet.vue'
import SearchAppliedFacet from '@/components/facets/applied-facets/SearchAppliedFacet.vue'
import RangeAppliedFacet from '@/components/facets/applied-facets/RangeAppliedFacet.vue'
import RatingAppliedFacet from '@/components/facets/applied-facets/RatingAppliedFacet.vue'

const components = {
	RefinementListFacet, SearchFacet, RangeFacet, RatingFacet,
	RefinementListAppliedFacet, SearchAppliedFacet, RangeAppliedFacet, RatingAppliedFacet,
}

/**
 * Composable resolving which Vue component renders a given facet, by its `display_type`
 * (preferred) or `type` (fallback), converted PascalCase + `Facet`/`AppliedFacet` suffix
 * (e.g. `display_type: 'refinement_list'` → `RefinementListFacet`).
 */
export function useFacetComponent() {

	/**
	 * @param {Object} facet
	 * @returns {string} Component name, e.g. `'RefinementListFacet'`.
	 */
	let map_facet_type_to_vue_comp_classname = function( facet ) {
		let display_type = facet.display_type.split('_')
		display_type = display_type.map( i => i.capitalize() ).join('') + 'Facet'

		let type = facet.type.split('_')
		type = type.map( i => i.capitalize() ).join('') + 'Facet'

		// use display_type's component if one exists, otherwise fall back to facet.type's
		if ( Object.keys(components).includes(display_type) ) {
			return display_type;
		}

		return type
	}

	/**
	 * @param {Object} facet
	 * @returns {Object} The Vue component rendering this facet's input widget.
	 */
	let map_facet_type_to_vue_comp = function( facet ) {
		return components[map_facet_type_to_vue_comp_classname(facet)]
	}

	/**
	 * @param {Object} facet
	 * @returns {Object} The Vue component rendering this facet's applied-filter chip.
	 */
	let map_facet_type_to_applied_facets_vue_comp = function( facet ) {
		let type = map_facet_type_to_vue_comp_classname( facet )
		type = type.replace( 'Facet', 'AppliedFacet' )

		return components[type]
	}

	return {
		map_facet_type_to_vue_comp_classname,
		map_facet_type_to_vue_comp,
		map_facet_type_to_applied_facets_vue_comp
	}
}

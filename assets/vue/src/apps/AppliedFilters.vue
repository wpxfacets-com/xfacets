<template>
	<template v-if="filtered">
		<div class="xfacets-applied-filters">
			<span class="xfacets-applied-filters-label">{{ $t( 'Active' ) }}:</span>

			<template v-for="facet in facets">
				<template
				     v-if="has_chips( facet ) && is_visible( facet )"
				>
					<component
						:is="map_facet_type_to_applied_facets_vue_comp( facet )"
						:facet="facet"
						:key="'applied-' + facet.slug"
					/>
				</template>
			</template>
			<button class="clear-all-btn" @click="clear_all_filters">{{ $t( 'Clear all' ) }}</button>
		</div>
	</template>
</template>
<script setup>
// Renders the "Active filters" chip row + "Clear all" button for the given filter form.
// The chip component per facet is resolved by `useFacetComponent()`, which returns the
// component object itself — so `<component :is>` needs no local import or registration here.
import {computed} from "vue";
import {useSearchStore} from "@/stores/search-store.js";
import { displayConditionAllows } from '@/facet-display.js'
import {useFacetComponent} from "@/components/composable/useFacetComponent.js";

const props = defineProps(['form_id'] )

const { map_facet_type_to_applied_facets_vue_comp } = useFacetComponent()

const store = useSearchStore()

/**
 * @returns {Object} This form's facets (see `search-store.js`'s `get_facets` getter).
 */
let facets = computed(function () {
	return store.get_facets( props.form_id )
})

/**
 * Whether a facet is currently rendered, and therefore whether it may have a chip.
 *
 * A chip for a facet the visitor cannot see in the sidebar would be unclearable, so this shares
 * `show_facet()`'s display condition in `Facets.vue`. The global search query is deliberately not
 * represented here: it is not a filter, it is the query itself, and it is cleared from the search
 * bar.
 *
 * @param {Object} facet
 * @returns {boolean}
 */
let is_visible = function ( facet ) {
	return displayConditionAllows( facet )
}

/**
 * Whether a facet has anything for its chip component to show: a selection, or an exclusion on a
 * refinement list, the only chips that render exclusions. Search and range chips render from the
 * selection alone, so an exclusion carried by the URL must not mount them empty (XFT-132 keeps
 * Search exclusions without a UI). Those exclusions still count for "Clear all".
 *
 * @param {Object} facet
 * @returns {boolean}
 */
let has_chips = function ( facet ) {
	if ( facet.selected_values.length ) {
		return true
	}

	return 'refinement_list' === facet.type && !! facet.selected_values_excluded?.length
}

/**
 * @returns {number} Count of this form's rendered facets with a visitor filter — a narrowing
 *          selection or an exclusion (see the store's `visitor_filter_count`). An exclusion alone
 *          offers "Clear all"; a refinement-list exclusion also has its own chip.
 */
let filtered = computed(function () {
	return store.visitor_filter_count( props.form_id )
})

/**
 * Clear every filter the visitor can see; the page's own context stays (see the store's
 * `clear_all_filters()`).
 */
function clear_all_filters(){
	store.clear_all_filters( props.form_id )
}


</script>
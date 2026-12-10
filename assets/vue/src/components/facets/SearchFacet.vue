<template>
	<div class="xfacets-facet search">
		<FacetTitle :facet="props.facet"  />
		<FacetBody :facet="props.facet" >

			<div class="facet-search-wrap">
				<span class="search-icon" @click="input_search">
					<svg width="13" height="13" viewBox="0 0 13 13" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="5.5" cy="5.5" r="4.5" stroke="currentColor" stroke-width="1.5"></circle><line x1="9.0" y1="9.0" x2="12" y2="12" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"></line></svg>
				</span>
				<input class="search-input" :placeholder="$t( 'Search…' )" type="text" v-model="search_text" v-on:keyup.enter="input_search" />
			</div>
		</FacetBody>
	</div>
</template>
<script setup>
// Free-text search facet: a single input, submitted on Enter or clicking the search icon.
import { useSearchStore } from '@/stores/search-store'
import { SOURCES } from '@/facet-usage/classifier.js'
import { computed, ref, watch } from "vue";
import FacetBody from "./parts/FacetBody.vue";
import FacetTitle from "./parts/FacetTitle.vue";


const props = defineProps({
	facet: Object
})

const store = useSearchStore()

// The store's value for this facet. The shortcode renders `data-state` from the filter form
// alone, without applying the request, so at mount time this is still empty even when the URL
// carries `f_<slug>=…`. The selection only arrives with `initial_load_data_from_server()`.
const store_value = computed( () => {
	const selected = store.facets[props.facet.slug]?.selected_values

	return selected && selected.length ? selected[0] : ''
} )

// Kept as a local ref rather than bound straight to the store: the input must not run a search
// on every keystroke. Other facets read the store directly in their template and prefill for
// free — this one has to mirror it explicitly, or it stays empty for the whole page life.
let search_text = ref( store_value.value )

watch( store_value, ( value ) => {
	search_text.value = value
} )

/**
 * Apply the typed search text as this facet's selected value and re-search, but only if it
 * actually changed since the last search.
 */
let input_search = function (){
	let current_store_val = store.facets[props.facet.slug].selected_values[0] || ''
	if ( current_store_val != search_text.value ) {
		store.set_facet_selected_value( props.facet.slug, [ search_text.value ] )
		store.search_products( { source: SOURCES.SEARCH, facet: props.facet.slug } );
	}
}
</script>
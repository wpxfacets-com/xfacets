<template>
	<div :class="{ 'xfacets-facet-items' : true, 'd-none': is_collapsed[facet.slug] }">
		<p v-if="! has_options" class="xfacets-facet-empty">{{ $t( 'No options for the current selection' ) }}</p>
		<slot v-else></slot>
	</div>
</template>
<script setup>
// Wraps a facet's input widget (passed as the default slot), hiding it when collapsed. Reads
// the same shared `is_collapsed` state as `FacetTitle.vue` (via `useMinimizeFacet`'s
// module-level ref) so both stay in sync without prop drilling.
//
// A visible facet with nothing to offer under the current selection renders a notice instead of
// its widget. `Facets.vue` keeps such a facet mounted on purpose (see `show_facet`), so without
// this the visitor would get a titled empty box and read it as a broken filter.
import { computed } from "vue";
import useMinimizeFacet from "../../composable/useMinimizeFacet.js";
import { useSearchStore } from "@/stores/search-store.js";

const props = defineProps({
	facet: Object,
})

const store = useSearchStore()
const { toggle, is_collapsed } = useMinimizeFacet( props.facet )

const has_options = computed( () => store.facet_has_options( props.facet.slug ) )
</script>
<template>
	<div :class="'filter-chip facet-' + facet.slug + ' source-' + facet.source"
	     @click.prevent="remove_filter()"
	>
        "{{ facet.selected_values?.[0] }}" <span class="chip-x">×</span>
	</div>
</template>
<script setup>
// Applied-filter chip for a search facet's typed value; clicking clears the whole facet
// (single value, so no per-term removal needed).
import useAppliedFacet from "@/components/composable/useAppliedFacet.js";

const props = defineProps({
	facet: Object
})

const { remove_filter } = useAppliedFacet( props.facet )
</script>
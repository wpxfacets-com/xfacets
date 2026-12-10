<template>
	<div :class="'filter-chip facet-' + facet.slug + ' source-' + facet.source"
	     v-if="facet.selected_values?.[0] != facet.values[0] || facet.selected_values?.[1] != facet.values[1]"
	     @click.prevent="remove_filter()"
	>
     {{ facet.selected_values?.[0] }} - {{ facet.selected_values?.[1] }} <span class="chip-x">×</span>
	</div>
</template>
<script setup>
// Applied-filter chip for a range facet's selected min/max, shown only when it differs from
// the facet's full available range; clicking clears the whole range.
import useAppliedFacet from "@/components/composable/useAppliedFacet.js";

const props = defineProps({
	facet: Object
})

const { remove_filter } = useAppliedFacet( props.facet )
</script>
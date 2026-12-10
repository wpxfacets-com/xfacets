<template>
	<template v-for="term in facet.values" >
		<div :class="'filter-chip facet-' + facet.slug + ' source-' + facet.source"
		     v-if="facet.selected_values.includes( term.slug.toString() )"
		     @click.prevent="remove_filter(term.slug)"
		>
			{{ term.label }} <span class="chip-x">×</span>
		</div>
	</template>
</template>
<script setup>
// Applied-filter chip for a rating facet's selected value, removable.
import useAppliedFacet from "@/components/composable/useAppliedFacet.js";

const props = defineProps({
	facet: Object
})


const { remove_filter } = useAppliedFacet( props.facet )
</script>
<template>
	<div :class="'xfacets-facet refinement-list rating facet-' + facet.slug + ' source-' + props.facet.source">
		<FacetTitle :facet="props.facet" />
		<FacetBody :facet="props.facet" >

		<div :class="'facet-row'"
		     v-for="term in ( store.facets[props.facet.slug].values )"
		>
				<div :class="'rating-option' + ( store.facets[props.facet.slug].selected_values.includes( term.slug.toString() ) ? ' on' : '' )"
				     @click="term_click( term.slug )">
					<span class="stars">
						<span :class="term.slug < 1 ? 'star-empty' : ''">★</span>
						<span :class="term.slug < 2 ? 'star-empty' : ''">★</span>
						<span :class="term.slug < 3 ? 'star-empty' : ''">★</span>
						<span :class="term.slug < 4 ? 'star-empty' : ''">★</span>
						<span :class="term.slug < 5 ? 'star-empty' : ''">★</span>
					</span>
					<span class="rating-label" v-if="term.slug<5">{{ $t( '& up' ) }}</span>
					<span class="facet-counter">{{ term.count }}</span>
				</div>
		</div>
		</FacetBody>
	</div>
</template>
<script setup>
// Star-rating facet ("N & up" options). Reuses `useRefinementListFacet`'s `term_click` for
// selection, but renders directly off `store.facets[...].values` rather than the
// composable's `terms` (so the "see more" truncation doesn't apply here).
import useRefinementListFacet from "@/components/composable/useRefinementListFacet";
import {useSearchStore} from "@/stores/search-store";
import FacetTitle from "./parts/FacetTitle.vue";
import FacetBody from "./parts/FacetBody.vue";

const props = defineProps({
	facet: Object
})

const store = useSearchStore()
const { term_click } = useRefinementListFacet( props.facet )
</script>

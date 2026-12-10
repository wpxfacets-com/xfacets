<template>
	<div class="xfacets-facet--header">
		<span>
			{{ props.facet.title }}
			<span v-if="store.facets[props.facet.slug].selected_values.length"
			      style="margin-left:
			6px; font-size: 11px; background: rgb(17, 17, 17); color: rgb(255, 255,
			      255);
			padding: 1px 5px; border-radius: 2px;">{{ ['range', 'search'].includes(props.facet.type) ? '1' :
				store.facets[props.facet.slug].selected_values.length }}</span>
		</span>
		<button
			type="button"
			:class="{ 'facet-toggle': true, 'collapsed': is_collapsed[facet.slug]}"
			:aria-expanded="! is_collapsed[facet.slug]"
			:aria-label="toggle_label"
			:title="toggle_label"
			@click="toggle"
		>
			<svg class="facet-toggle__icon" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false">
				<path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" />
			</svg>
		</button>
	</div>
</template>
<script setup>
// Facet header: title, a badge showing the selected-values count (or "1" for range/search
// facets, which only ever have a single applied value), and the collapse/expand toggle.
import {computed} from "vue";
import useMinimizeFacet from "../../composable/useMinimizeFacet.js";
import {useSearchStore} from "@/stores/search-store.js";
import i18n from "@/i18n.js";

const store = useSearchStore()

const props = defineProps({
	facet: Object,
})

const { toggle, is_collapsed } = useMinimizeFacet( props.facet )

// The English key doubles as the fallback: when the PHP side does not register the string
// (an older release), legacy-mode vue-i18n would print the key with `{facet}` uninterpolated.
const toggle_label = computed( () => {
	const key = is_collapsed.value[ props.facet.slug ] ? 'Expand {facet}' : 'Collapse {facet}'

	return i18n.global.te( key )
		? i18n.global.t( key, { facet: props.facet.title } )
		: key.replace( '{facet}', props.facet.title )
} )
</script>
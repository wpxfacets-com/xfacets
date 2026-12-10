<template>
	<div class="facet-value-search">
		<div class="facet-value-search__field">
			<svg class="facet-value-search__icon" viewBox="0 0 16 16" width="16" height="16" fill="none" aria-hidden="true">
				<circle cx="7" cy="7" r="4.5" stroke="currentColor" stroke-width="1.5" />
				<path d="m10.5 10.5 3 3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
			</svg>
			<input ref="input" v-model="query" type="text" inputmode="search" autocomplete="off" :spellcheck="false"
			       :aria-label="label" :placeholder="$t( 'Search values…' )" @keydown.esc="clear_on_escape" />
			<button v-if="modelValue" class="facet-value-search__clear" type="button"
			        :aria-label="$t( 'Clear value search' )" @click="clear">
				<svg viewBox="0 0 16 16" width="16" height="16" fill="none" aria-hidden="true">
					<path d="m4 4 8 8m0-8-8 8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
				</svg>
			</button>
		</div>
		<p class="facet-value-search__status" role="status">{{ status }}</p>
	</div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { interpolatedLabel } from '@/labels.js'

const props = defineProps( {
	modelValue: { type: String, required: true },
	label: { type: String, required: true },
	matchCount: { type: Number, required: true },
} )
const emit = defineEmits( [ 'update:modelValue' ] )
const input = ref( null )
const query = computed( {
	get: () => props.modelValue,
	set: ( value ) => emit( 'update:modelValue', value ),
} )
const status = computed( () => {
	if ( ! query.value.trim() ) {
		return ''
	}
	return props.matchCount
		? interpolatedLabel( 'Matching values: {count}', { count: props.matchCount } )
		: interpolatedLabel( 'No matching values', {} )
} )

function focus() {
	input.value?.focus()
}

function clear() {
	query.value = ''
	focus()
}

function clear_on_escape( event ) {
	if ( query.value && ! event.isComposing ) {
		event.stopPropagation()
		clear()
	}
}

defineExpose( { focus } )
</script>

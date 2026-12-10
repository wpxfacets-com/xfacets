<template>
	<draggable
		v-if="list.length"
		v-model="list"
		tag="div"
		class="xkit-trending-list"
		item-key="_key"
		handle=".xkit-trending__drag"
		@end="emit( 'reorder', list )"
	>
		<template #item="{ element: entry }">
			<article class="xkit-trending" :class="{ 'has-warning': entry.valid === false }">
				<button type="button" class="xkit-trending__drag" :aria-label="t( 'Drag to reorder' )">⠿</button>
				<span class="xkit-trending__type" aria-hidden="true">{{ entry.type === 'term' ? '◇' : '⌕' }}</span>
				<div class="xkit-trending__main">
					<strong>{{ displayLabel( entry ) }}</strong>
					<span>{{ targetLabel( entry ) }}</span>
					<small v-if="entry.valid === false">{{ entry.warning || t( 'Invalid term' ) }}</small>
				</div>
				<span class="xkit-trending__lang">{{ entry.lang }}</span>
				<div class="xkit-trending__actions">
					<button type="button" @click="emit( 'edit', entry )">{{ t( 'Edit' ) }}</button>
					<button type="button" class="is-danger" @click="emit( 'delete', entry )">{{ t( 'Delete' ) }}</button>
				</div>
			</article>
		</template>
	</draggable>

	<div v-else class="xkit-empty xkit-empty--visible">
		<strong>{{ t( 'No Trending entries yet' ) }}</strong>
		{{ t( 'Add text queries or public product taxonomy terms. They are never generated from visitor query logs.' ) }}
	</div>
</template>

<script setup>
import { ref, watch } from 'vue'
import draggable from 'vuedraggable'

const props = defineProps( {
	entries: { type: Array, required: true },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'delete', 'edit', 'reorder' ] )
const list = ref( [ ...props.entries ] )

watch( () => props.entries, ( entries ) => {
	list.value = [ ...entries ]
} )

function displayLabel( entry ) {
	return entry.label || entry.resolved_label || entry.query || `${ entry.taxonomy } #${ entry.term_id }`
}

function targetLabel( entry ) {
	return entry.type === 'term'
		? `${ entry.taxonomy } #${ entry.term_id }${ entry.resolved_query ? ` · ${ entry.resolved_query }` : '' }`
		: entry.query
}
</script>

<template>
	<draggable
		v-if="list.length"
		v-model="list"
		tag="div"
		class="xkit-facet-list"
		:data-order="order ? 'category' : 'shared'"
		:item-key="( row ) => row.facet.id"
		handle=".xkit-facet__drag"
		:disabled="locked"
		:move="canDrop"
		@end="onReorder"
	>
		<template #item="{ element: { facet, shown, pinned, empty }, index }">
			<article class="xkit-facet" :class="{ 'is-muted': ! shown }" :data-facet-id="facet.id" :data-shown="shown ? '1' : '0'">
				<span v-if="shown && ! pinned" class="xkit-facet__drag" aria-hidden="true">⠿</span>
				<span v-else class="xkit-facet__nodrag" aria-hidden="true"></span>
				<span class="xkit-facet__icon" :class="iconClass( facet.display_type )" aria-hidden="true">
					{{ typeIcon( facet.display_type ) }}
				</span>
				<div class="xkit-facet__main">
					<div class="xkit-facet__title">
						{{ facet.title }}
						<span v-if="visibilityBadge( facet )" class="xkit-facet__hidden">{{ visibilityBadge( facet ) }}</span>
						<span v-else-if="empty" class="xkit-facet__hidden">{{ t( 'Not shown in this category' ) }}</span>
						<small v-if="pinned" class="xkit-facet__pinned is-pinned">{{ t( 'Pinned' ) }} {{ index + 1 }}</small>
					</div>
					<div class="xkit-facet__source">
						{{ sourceLabel( facet ) }}<template v-if="sourceValueLabel( facet )"> — {{ sourceValueLabel( facet ) }}</template>
					</div>
				</div>
				<span class="xkit-facet__type">{{ typeLabel( facet.display_type ) }}<template v-if="'buttons' === facet.value_layout"> · {{ t( 'Buttons' ) }}</template></span>
				<div class="xkit-facet__actions">
					<template v-if="shown">
						<button type="button" :aria-label="`${ t( 'Move up' ) }: ${ facet.title }`" :disabled="locked || ! canMove( list, index, -1 )" @click="move( index, -1 )">↑</button>
						<button type="button" :aria-label="`${ t( 'Move down' ) }: ${ facet.title }`" :disabled="locked || ! canMove( list, index, 1 )" @click="move( index, 1 )">↓</button>
						<button
							v-if="order"
							type="button"
							:aria-label="`${ t( pinned ? 'Unpin' : 'Pin at this position' ) }: ${ facet.title }`"
							:disabled="locked"
							@click="pinned ? $emit( 'unpin', Number( facet.id ) ) : $emit( 'pin', { facet_id: Number( facet.id ), position: index + 1 } )"
						>{{ t( pinned ? 'Unpin' : 'Pin' ) }}</button>
					</template>
					<button type="button" @click="$emit( 'edit', facet )">{{ t( 'Edit' ) }}</button>
					<button type="button" class="is-danger" @click="$emit( 'delete', facet )">{{ t( 'Delete' ) }}</button>
				</div>
			</article>
		</template>
	</draggable>

	<div v-else class="xkit-empty xkit-empty--visible">
		<strong>{{ t( 'No filters. Start by adding some.' ) }}</strong>
	</div>
</template>

<script setup>
// The one facets list of the editor, with drag-to-reorder rows (vuedraggable) and the same
// reordering from the keyboard (Move up / Move down). Row labels are resolved from config via
// useFacetSourceUi.
//
// Without `order` it shows the shared form order: `reorder` carries every facet ID on a drop.
// With a category's `order` it shows the facets shoppers see there, in that category's order,
// then the others without a position; a drop emits `reorder-category` with the shown IDs only,
// and `move`, `pin` and `unpin` name one facet. Edit and delete always act on the shared facet.
import { ref, watch } from 'vue'
import { canMove, editorRows, shownIds, swapped } from '@/apps/admin/category-order'
import draggable from 'vuedraggable'
import { useAdminConfig } from '@/composables/useAdminConfig'
import { useFacetSourceUi } from '@/composables/useFacetSourceUi'

const props = defineProps( {
	facets: { type: Array, default: () => [] },
	// The selected category's stored state, or null for the shared form order.
	order: { type: Object, default: null },
	// A write or a read is pending: nothing can be reordered until the list shows stored data.
	locked: { type: Boolean, default: false },
} )

const emit = defineEmits( [ 'edit', 'delete', 'reorder', 'reorder-category', 'move', 'pin', 'unpin' ] )

const { config, t } = useAdminConfig()
const { sourceLabel, sourceValueLabel } = useFacetSourceUi( config )

// Local copy driven by vuedraggable; resynced whenever the parent's sorted list or the
// category's stored order changes (facet added / edited / deleted, or an order saved or reread).
const list = ref( editorRows( props.facets, props.order ) )
watch( () => [ props.facets, props.order ], () => {
	list.value = editorRows( props.facets, props.order )
} )

// A row is dropped only among the rows shoppers see; the others take no position.
function canDrop( event ) {
	return !! event.relatedContext?.element?.shown
}

function onReorder() {
	const before = shownIds( editorRows( props.facets, props.order ) )
	const after = shownIds( list.value )
	if ( after.join() === before.join() ) return
	if ( props.order ) emit( 'reorder-category', after )
	else emit( 'reorder', list.value.map( ( row ) => row.facet.id ) )
}

function move( index, step ) {
	if ( props.order ) emit( 'move', { facet_id: Number( list.value[ index ].facet.id ), direction: step < 0 ? 'up' : 'down' } )
	else emit( 'reorder', swapped( list.value.map( ( row ) => row.facet.id ), index, step ) )
}

function normalizedType( type ) {
	if ( [ 'checkbox', 'radio', 'refinement-list' ].includes( type ) ) {
		return 'checkbox'
	}
	if ( [ 'range', 'slider' ].includes( type ) ) {
		return 'slider'
	}
	return [ 'search', 'rating' ].includes( type ) ? type : 'default'
}

function typeIcon( type ) {
	return { checkbox: '☑', slider: '⇹', search: '⌕', rating: '★', default: '◇' }[ normalizedType( type ) ]
}

function iconClass( type ) {
	return `xkit-facet__icon--${ normalizedType( type ) }`
}

function typeLabel( type ) {
	return config.display_types.find( ( item ) => item.id === type )?.name || type
}

/**
 * The visibility badge for a row, or an empty string for a facet that renders everywhere.
 *
 * Mirrors `xfacets_get_show_when_options()`. Reading `show_when` here is the whole point: this
 * used to read the boolean `hide` prop, which `show_when` replaced outright, so the badge had
 * silently stopped rendering and a never-rendered facet looked identical to a normal one.
 *
 * @param {Object} facet
 * @returns {string} Badge label, or '' when none applies.
 */
function visibilityBadge( facet ) {
	if ( 'hidden' === facet.show_when ) {
		return t( 'Hidden' )
	}
	if ( 'search_only' === facet.show_when ) {
		return t( 'Search only' )
	}

	return ''
}
</script>

<template>
	<div class="xkit-search-fields">
		<div class="xkit-search-fields__bar">
			<p class="xkit-search-fields__hint">
				{{ t( 'A product matches when any of these fields matches. Separate search inputs must all match.' ) }}
				{{ t( 'Weights affect ranking, not which products match.' ) }}
			</p>
			<div class="xkit-search-fields__actions">
				<button type="button" class="xkit-btn xkit-btn--ghost xkit-btn--small" :disabled="editorOpen" @click="restoreDefaults">
					{{ t( 'Restore default fields' ) }}
				</button>
				<button
					ref="addButton"
					type="button"
					class="xkit-btn xkit-btn--small"
					:disabled="editorOpen || fields.length >= config.defaults.max_fields"
					@click="openAdd( $event.currentTarget )"
				>
					<span aria-hidden="true">＋</span>{{ t( 'Add field' ) }}
				</button>
			</div>
		</div>

		<XkitMessage v-if="warning" tone="warning" :title="warning" />
		<XkitMessage v-if="validationError" tone="error" :title="t( 'Review the search fields' )" :detail="validationError" />

		<p v-if="! fields.length" class="xkit-search-fields__empty">{{ t( 'No search fields. Add at least one.' ) }}</p>
		<FieldsTable
			v-else
			:fields="fields"
			:config="config"
			:disabled="editorOpen"
			:t="t"
			@update-weight="updateWeight"
			@edit="openEdit"
			@delete="deleteField"
		/>

		<Modal
			v-if="modal"
			:model-value="editorOpen"
			:title="editingIndex >= 0 ? t( 'Edit search field' ) : t( 'Add search field' )"
			:eyebrow="t( 'Search fields' )"
			:close-label="t( 'Close' )"
			contain-focus
			@update:model-value="closeEditor"
		>
			<FieldEditor
				ref="panelEditor"
				:open="editorOpen"
				:field="editingField"
				:editing-index="editingIndex"
				:existing-fields="fields"
				:config="config"
				:id-prefix="`${ idPrefix }-editor`"
				:t="t"
				panel
				@save="applyEditorField"
				@cancel="closeEditor"
			/>
			<template #footer>
				<span class="xkit-panel__spacer"></span>
				<button type="button" class="xkit-btn xkit-btn--small" @click="closeEditor">{{ t( 'Cancel' ) }}</button>
				<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" @click="panelEditor?.submit()">
					{{ editingIndex >= 0 ? t( 'Save field' ) : t( 'Add field' ) }}
				</button>
			</template>
		</Modal>
		<FieldEditor
			v-else
			:open="editorOpen"
			:field="editingField"
			:editing-index="editingIndex"
			:existing-fields="fields"
			:config="config"
			:id-prefix="`${ idPrefix }-editor`"
			:t="t"
			@save="applyEditorField"
			@cancel="closeEditor"
		/>
	</div>
</template>

<script setup>
// One reusable field-list editor for the Search Bar and every Search facet. It edits the list it
// is given (v-model) and reports validation; it never saves. The parent screen owns persistence,
// so each screen keeps exactly one Save flow.
//
// An open field editor is an unapplied draft. `v-model:editing` tells the parent, which must not
// save while it is true: saving would store the list without the visible draft. Unmounting the
// editor (parent Discard, closing the facet modal) drops the draft and reports `false`.
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import XkitMessage from '@/components/admin/Message.vue'
import Modal from '@/components/admin/Modal.vue'
import FieldEditor from '@/apps/admin/elastic-server/FieldEditor.vue'
import FieldsTable from '@/apps/admin/elastic-server/FieldsTable.vue'
import { validateSearchFields } from '@/apps/admin/search-fields'

const props = defineProps( {
	modelValue: { type: Array, required: true },
	config: { type: Object, required: true },
	idPrefix: { type: String, required: true },
	modal: { type: Boolean, default: false },
	warning: { type: String, default: '' },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'update:modelValue', 'update:editing' ] )
const clone = ( value ) => JSON.parse( JSON.stringify( value ) )
const fields = computed( () => props.modelValue )
const editorOpen = ref( false )
watch( editorOpen, ( open ) => emit( 'update:editing', open ) )
onBeforeUnmount( () => {
	if ( editorOpen.value ) emit( 'update:editing', false )
} )
const editingIndex = ref( -1 )
const editingField = ref( null )
const addButton = ref( null )
const panelEditor = ref( null )
let returnFocus = null

const validationError = computed( () => validateSearchFields( fields.value, props.config, props.t ) )

function update( next ) {
	emit( 'update:modelValue', next )
}

function openAdd( trigger ) {
	returnFocus = trigger
	editingIndex.value = -1
	editingField.value = null
	editorOpen.value = true
}

function openEdit( index, trigger ) {
	returnFocus = trigger
	editingIndex.value = index
	editingField.value = clone( fields.value[ index ] )
	editorOpen.value = true
}

/** Close the draft editor and give focus back to the control that opened it. */
function closeEditor() {
	editorOpen.value = false
	nextTick( () => ( returnFocus?.isConnected ? returnFocus : addButton.value )?.focus() )
}

function applyEditorField( field ) {
	const next = clone( fields.value )
	if ( editingIndex.value >= 0 ) {
		next.splice( editingIndex.value, 1, field )
	} else {
		next.push( field )
	}
	update( next )
	closeEditor()
}

function updateWeight( index, rawValue ) {
	const next = clone( fields.value )
	next[ index ].weight = '' === rawValue ? '' : Number( rawValue )
	update( next )
}

function deleteField( index ) {
	if ( ! window.confirm( props.t( 'Delete this search field?' ) ) ) {
		return
	}
	update( fields.value.filter( ( _, itemIndex ) => itemIndex !== index ) )
}

function restoreDefaults() {
	if ( ! window.confirm( props.t( 'Restore the default Title, Excerpt, and Content fields?' ) ) ) {
		return
	}
	update( clone( props.config.defaults.fields ) )
}
</script>

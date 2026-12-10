<template>
	<Modal
		:model-value="modelValue"
		:title="editing ? t( 'Edit Trending entry' ) : t( 'Add Trending entry' )"
		:eyebrow="t( 'Trending searches' )"
		:close-label="t( 'Close' )"
		@update:model-value="emit( 'update:modelValue', $event )"
	>
		<div class="xkit-field">
			<span class="xkit-field__label">{{ t( 'Entry type' ) }}</span>
			<div class="xkit-seg">
				<label class="xkit-seg__opt">
					<input v-model="candidate.type" type="radio" value="text" />
					<span><strong>{{ t( 'Text query' ) }}</strong><em>{{ t( 'Query' ) }}</em></span>
				</label>
				<label class="xkit-seg__opt">
					<input v-model="candidate.type" type="radio" value="term" />
					<span><strong>{{ t( 'Taxonomy term' ) }}</strong><em>{{ t( 'Product term' ) }}</em></span>
				</label>
			</div>
		</div>

		<label v-if="candidate.type === 'text'" class="xkit-field" for="xfacets-trending-query">
			<span>{{ t( 'Query' ) }}</span>
			<input id="xfacets-trending-query" v-model="candidate.query" type="text" :maxlength="config.max_text" />
		</label>

		<label v-else class="xkit-field" for="xfacets-trending-term">
			<span>{{ t( 'Product term' ) }}</span>
			<select id="xfacets-trending-term" v-model="selectedTerm">
				<option value="">{{ t( 'Choose a term' ) }}</option>
				<option v-for="term in config.term_options" :key="termKey( term )" :value="termKey( term )">
					{{ term.taxonomy_label }} — {{ term.name }}
				</option>
			</select>
		</label>

		<label class="xkit-field" for="xfacets-trending-label">
			<span>{{ t( 'Display label' ) }}</span>
			<input id="xfacets-trending-label" v-model="candidate.label" type="text" :maxlength="config.max_text" />
			<span class="xkit-field__hint">{{ t( 'Optional; the query or current term name is used when empty.' ) }}</span>
		</label>

		<XkitMessage v-if="validationError" tone="error" :title="validationError" />

		<template #footer>
			<span class="xkit-panel__spacer"></span>
			<button type="button" class="xkit-btn xkit-btn--small" @click="emit( 'update:modelValue', false )">{{ t( 'Cancel' ) }}</button>
			<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" :disabled="!! validationError" @click="save">
				{{ editing ? t( 'Update entry' ) : t( 'Add entry' ) }}
			</button>
		</template>
	</Modal>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import Modal from '@/components/admin/Modal.vue'
import XkitMessage from '@/components/admin/Message.vue'

const props = defineProps( {
	modelValue: { type: Boolean, default: false },
	entry: { type: Object, default: null },
	existing: { type: Array, required: true },
	config: { type: Object, required: true },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'save', 'update:modelValue' ] )
const blank = () => ( {
	_key: '',
	type: 'text',
	taxonomy: '',
	term_id: 0,
	query: '',
	label: '',
	lang: props.config.default_lang,
} )
const candidate = ref( blank() )
const selectedTerm = ref( '' )
const editing = computed( () => !! candidate.value._key )

watch( () => props.modelValue, ( open ) => {
	if ( ! open ) return
	candidate.value = props.entry ? { ...props.entry } : blank()
	selectedTerm.value = candidate.value.type === 'term' ? `${ candidate.value.taxonomy }:${ candidate.value.term_id }` : ''
} )

watch( selectedTerm, ( key ) => {
	if ( candidate.value.type !== 'term' || ! key ) return
	const term = props.config.term_options.find( ( option ) => termKey( option ) === key )
	if ( term ) {
		candidate.value.taxonomy = term.taxonomy
		candidate.value.term_id = term.term_id
		candidate.value.resolved_label = term.name
		candidate.value.resolved_query = term.name
		candidate.value.valid = true
		candidate.value.warning = ''
	}
} )

watch( () => candidate.value.type, ( type ) => {
	if ( 'text' === type ) {
		candidate.value.taxonomy = ''
		candidate.value.term_id = 0
		selectedTerm.value = ''
	} else {
		candidate.value.query = ''
	}
} )

const normalizedQuery = computed( () => String( candidate.value.query || '' ).trim().toLocaleLowerCase() )
const duplicate = computed( () => props.existing.some( ( entry ) => {
	if ( entry._key === candidate.value._key || entry.lang !== candidate.value.lang || entry.type !== candidate.value.type ) return false
	return entry.type === 'term'
		? entry.taxonomy === candidate.value.taxonomy && Number( entry.term_id ) === Number( candidate.value.term_id )
		: String( entry.query || '' ).trim().toLocaleLowerCase() === normalizedQuery.value
} ) )

const validationError = computed( () => {
	if ( candidate.value.type === 'text' && ! normalizedQuery.value ) return props.t( 'Enter a query.' )
	if ( candidate.value.type === 'term' && ( ! candidate.value.taxonomy || Number( candidate.value.term_id ) < 1 ) ) return props.t( 'Choose a public product taxonomy term.' )
	if ( duplicate.value ) return props.t( 'This Trending entry already exists for the current language.' )
	return ''
} )

function termKey( term ) {
	return `${ term.taxonomy }:${ term.term_id }`
}

function save() {
	if ( validationError.value ) return
	emit( 'save', {
		...candidate.value,
		query: candidate.value.type === 'text' ? String( candidate.value.query ).trim() : '',
		label: String( candidate.value.label || '' ).trim(),
	} )
}
</script>

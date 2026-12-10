<template>
	<div
		v-if="open"
		class="xkit-field-editor"
		:class="{ 'xkit-field-editor--panel': panel }"
		role="group"
		:aria-labelledby="panel ? undefined : `${ idPrefix }-title`"
		@keydown.esc.stop.prevent="emit( 'cancel' )"
	>
		<h4 v-if="! panel" :id="`${ idPrefix }-title`" class="xkit-field-editor__title">{{ editing ? t( 'Edit search field' ) : t( 'Add search field' ) }}</h4>

		<div class="xkit-field-row">
			<label class="xkit-field" :for="`${ idPrefix }-source`">
				<span>{{ t( 'Source' ) }}</span>
				<select :id="`${ idPrefix }-source`" ref="firstControl" v-model="candidate.source" @change="onSourceChange">
					<option v-for="source in config.field_sources" :key="source.value" :value="source.value">{{ source.label }}</option>
				</select>
			</label>

			<label class="xkit-field" :for="`${ idPrefix }-value`">
				<span>{{ t( 'Source value' ) }}</span>
				<template v-if="candidate.source === 'meta_field'">
					<input
						:id="`${ idPrefix }-value`"
						v-model.trim="candidate.source_value"
						type="text"
						class="is-mono"
						:placeholder="t( 'Enter a product meta key' )"
						autocomplete="off"
						@input="keepSupportedMatch"
					/>
				</template>
				<select v-else :id="`${ idPrefix }-value`" v-model="candidate.source_value" @change="keepSupportedMatch">
					<option v-for="item in sourceValues" :key="item.value" :value="item.value">{{ item.label }}</option>
				</select>
				<span class="xkit-field__hint">
					{{ candidate.source === 'meta_field'
						? t( 'Enter the exact meta key used by the product index.' )
						: t( 'Select a field already supported by the product index.' ) }}
				</span>
			</label>
		</div>

		<div class="xkit-field-row">
			<label class="xkit-field" :for="`${ idPrefix }-match`">
				<span>{{ t( 'Matching mode' ) }}</span>
				<select :id="`${ idPrefix }-match`" v-model="candidate.match" :aria-describedby="`${ idPrefix }-match-hint`">
					<option v-for="mode in config.field_matches" :key="mode.value" :value="mode.value" :disabled="! available.includes( mode.value )">{{ mode.label }}</option>
				</select>
				<span :id="`${ idPrefix }-match-hint`" class="xkit-field__hint">{{ matchHint }}</span>
			</label>

			<label class="xkit-field xkit-field--short" :for="`${ idPrefix }-weight`">
				<span>{{ t( 'Weight' ) }}</span>
				<input
					:id="`${ idPrefix }-weight`"
					v-model="candidate.weight"
					type="number"
					:min="config.defaults.min_weight"
					:max="config.defaults.max_weight"
					step="0.1"
					:aria-describedby="`${ idPrefix }-weight-hint`"
				/>
				<span :id="`${ idPrefix }-weight-hint`" class="xkit-field__hint">{{ t( 'Higher values rank matches in this field higher. Weight never decides whether a product matches.' ) }}</span>
			</label>
		</div>

		<p class="xkit-field__hint">{{ t( 'Exact and Prefix compare the whole stored value, ignoring letter case and keeping hyphens and dots. They never use typo tolerance, stemming or synonyms.' ) }}</p>

		<div class="xkit-field-preview">
			<span>{{ t( 'Query preview' ) }}</span>
			<code>{{ preview }}</code>
		</div>

		<div v-if="error" class="xkit-field-editor__error" role="alert">{{ error }}</div>

		<div v-if="! panel" class="xkit-field-editor__actions">
			<button type="button" class="xkit-btn" @click="emit( 'cancel' )">{{ t( 'Cancel' ) }}</button>
			<button type="button" class="xkit-btn xkit-btn--primary" @click="submit">{{ editing ? t( 'Save field' ) : t( 'Add field' ) }}</button>
		</div>
	</div>
</template>

<script setup>
// Shared draft form for one search field. Search Bar supplies a Modal shell and footer; Search
// facets keep the inline heading and actions inside FacetModal. Escape cancels only this draft,
// and `idPrefix` keeps every label/control pair unique on a page.
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { MATCH_TEXT, fieldKey, previewPath, supportedMatches } from '@/apps/admin/search-fields'

const props = defineProps( {
	open: { type: Boolean, default: false },
	panel: { type: Boolean, default: false },
	field: { type: Object, default: null },
	editingIndex: { type: Number, default: -1 },
	existingFields: { type: Array, required: true },
	config: { type: Object, required: true },
	idPrefix: { type: String, required: true },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'save', 'cancel' ] )
const candidate = reactive( { source: '', source_value: '', weight: 1, match: MATCH_TEXT } )
const error = ref( '' )
const firstControl = ref( null )

const editing = computed( () => props.editingIndex >= 0 )
const sourceValues = computed( () => props.config.field_source_values[ candidate.source ] || [] )
const available = computed( () => supportedMatches( candidate, props.config ) )
const matchHint = computed( () => {
	if ( 1 === available.value.length ) {
		return props.t( 'This field supports Text matching only.' )
	}
	return props.config.field_matches.find( ( mode ) => mode.value === candidate.match )?.description || ''
} )
const preview = computed( () => {
	const path = previewPath( candidate, props.config )
	return MATCH_TEXT === candidate.match ? `${ path }^${ candidate.weight || 1 }` : `${ path } (${ candidate.match }) ^${ candidate.weight || 1 }`
} )

watch( () => props.open, ( open ) => {
	if ( ! open ) {
		return
	}

	const firstSource = props.config.field_sources[0]?.value || ''
	Object.assign( candidate, props.field ? JSON.parse( JSON.stringify( props.field ) ) : {
		source: firstSource,
		source_value: props.config.field_source_values[ firstSource ]?.[0]?.value || '',
		weight: 1,
		match: MATCH_TEXT,
	} )
	error.value = ''
	nextTick( () => firstControl.value?.focus() )
}, { immediate: true } )

/** A mode the new field cannot support falls back to the first one it can, never silently later. */
function keepSupportedMatch() {
	if ( ! available.value.includes( candidate.match ) ) {
		candidate.match = available.value[0] || MATCH_TEXT
	}
}

function onSourceChange() {
	error.value = ''
	candidate.source_value = 'meta_field' === candidate.source ? '' : sourceValues.value[0]?.value || ''
	keepSupportedMatch()
}

function submit() {
	error.value = ''
	const sourceValue = String( candidate.source_value || '' ).trim()
	const weight = Number( candidate.weight )
	if ( ! candidate.source || ! sourceValue ) {
		error.value = props.t( 'Choose a source and source value.' )
		return
	}
	if ( '' === candidate.weight || ! Number.isFinite( weight ) || weight < props.config.defaults.min_weight || weight > props.config.defaults.max_weight ) {
		error.value = `${ props.t( 'Weight must be between' ) } ${ props.config.defaults.min_weight } ${ props.t( 'and' ) } ${ props.config.defaults.max_weight }.`
		return
	}
	const field = { source: candidate.source, source_value: sourceValue, weight, match: candidate.match }
	if ( ! supportedMatches( field, props.config ).includes( field.match ) ) {
		error.value = props.t( 'Choose a matching mode this field supports.' )
		return
	}
	const duplicate = props.existingFields.some( ( existing, index ) => index !== props.editingIndex && fieldKey( existing ) === fieldKey( field ) )
	if ( duplicate ) {
		error.value = props.t( 'This search field has already been added.' )
		return
	}

	emit( 'save', field )
}

defineExpose( { submit } )
</script>

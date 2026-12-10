<template>
	<Modal
		:model-value="modelValue"
		:title="editing ? t( 'Edit synonym' ) : t( 'Add synonym' )"
		:eyebrow="t( 'Synonyms' )"
		:close-label="t( 'Close' )"
		@update:model-value="emit( 'update:modelValue', $event )"
	>
		<XkitMessage v-if="notice" tone="warning" :title="notice" />

		<XkitMessage
			v-if="source && ! editing"
			tone="info"
			:title="t( 'Started from Zero Results' )"
			:detail="`${ t( 'Catalogue language' ) }: ${ source.language.toUpperCase() } — ${ source.locale }. ${ t( 'Add the words shoppers should also find, then save. Saving does not deploy the rule.' ) }`"
		/>

		<div class="xkit-field">
			<span class="xkit-field__label">{{ t( 'Rule type' ) }}</span>
			<div class="xkit-seg">
				<label class="xkit-seg__opt">
					<input v-model="candidate.type" type="radio" value="equivalent" />
					<span>
						<strong>{{ t( 'Equivalent' ) }}</strong>
						<em>{{ t( 'All terms match each other, both ways.' ) }}</em>
					</span>
				</label>
				<label class="xkit-seg__opt">
					<input v-model="candidate.type" type="radio" value="directional" />
					<span>
						<strong>{{ t( 'Directional' ) }}</strong>
						<em>{{ t( 'Left side expands into the right side only.' ) }}</em>
					</span>
				</label>
			</div>
		</div>

		<label class="xkit-field" for="xfacets-synonym-terms">
			<span>{{ isDirectional ? t( 'Terms to expand' ) : t( 'Terms' ) }}</span>
			<textarea
				id="xfacets-synonym-terms"
				v-model="candidate.terms"
				class="is-mono"
				rows="3"
				:placeholder="isDirectional ? 'iphone' : 'sofa, couch, settee'"
			></textarea>
			<span class="xkit-field__hint">
				{{ isDirectional
					? t( 'Comma-separated. Searching any of these also matches the terms below.' )
					: t( 'Comma-separated. Terms are lowercased and trimmed on save.' ) }}
			</span>
		</label>

		<label v-if="isDirectional" class="xkit-field" for="xfacets-synonym-target">
			<span>{{ t( 'Expands into' ) }}</span>
			<textarea
				id="xfacets-synonym-target"
				v-model="candidate.target"
				class="is-mono"
				rows="3"
				placeholder="apple, smartphone"
			></textarea>
			<span class="xkit-field__hint">
				{{ t( 'Searching these will not match the left side.' ) }}
			</span>
		</label>

		<div class="xkit-field">
			<span class="xkit-field__label">{{ t( 'Rule preview' ) }}</span>
			<div class="xkit-syn-preview">
				<span>{{ t( 'Sent to Elasticsearch' ) }}</span>
				<code :class="{ 'is-placeholder': ! hasTerms }">{{ preview }}</code>
				<p class="xkit-syn-preview__note">{{ previewNote }}</p>
			</div>
		</div>

		<XkitMessage
			v-if="conflictDetail"
			tone="warning"
			:title="t( 'These terms already appear in another rule' )"
			:detail="conflictDetail"
		/>

		<XkitMessage v-if="error" tone="error" :title="error" />

		<template #footer>
			<button v-if="editing" type="button" class="xkit-delete-link" @click="emit( 'delete', candidate.id )">
				{{ t( 'Delete rule' ) }}
			</button>
			<span class="xkit-panel__spacer"></span>
			<button type="button" class="xkit-btn xkit-btn--small" @click="emit( 'update:modelValue', false )">
				{{ t( 'Cancel' ) }}
			</button>
			<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" :disabled="! canSave || saving" @click="save">
				{{ saving ? t( 'Saving…' ) : t( 'Save rule' ) }}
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
	rule: { type: Object, default: null },
	overlapCount: { type: Number, default: 0 },
	saving: { type: Boolean, default: false },
	error: { type: String, default: '' },
	// Set when a Zero Results row opened the editor: the catalogue language the rule saves into.
	source: { type: Object, default: null },
	// Why another Zero Results row did not replace this open rule.
	notice: { type: String, default: '' },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'update:modelValue', 'save', 'delete' ] )

const blank = () => ( { id: 0, type: 'equivalent', terms: '', target: '' } )
const candidate = ref( blank() )

const editing = computed( () => candidate.value.id > 0 )
const isDirectional = computed( () => candidate.value.type === 'directional' )

// Refill only when the panel opens: rewriting the model on every prop change would fight the
// admin's typing if a refresh lands mid-edit.
watch(
	() => props.modelValue,
	( open ) => {
		if ( ! open ) {
			return
		}

		candidate.value = props.rule
			? {
				id: props.rule.id,
				type: props.rule.type,
				terms: props.rule.terms.join( ', ' ),
				target: props.rule.target.join( ', ' ),
			}
			: blank()
	}
)

function split( value ) {
	return String( value || '' )
		.split( /[,\n\r]+/ )
		.map( ( term ) => term.trim().toLowerCase() )
		.filter( Boolean )
}

const leftTerms = computed( () => split( candidate.value.terms ) )
const rightTerms = computed( () => split( candidate.value.target ) )
const hasTerms = computed( () => leftTerms.value.length > 0 )

const canSave = computed( () => {
	if ( isDirectional.value ) {
		return leftTerms.value.length > 0 && rightTerms.value.length > 0
	}

	return leftTerms.value.length >= 2
} )

const preview = computed( () => {
	if ( ! hasTerms.value ) {
		return isDirectional.value ? 'iphone => apple, smartphone' : 'sofa, couch, settee'
	}

	return isDirectional.value
		? `${ leftTerms.value.join( ', ' ) } => ${ rightTerms.value.join( ', ' ) || '…' }`
		: leftTerms.value.join( ', ' )
} )

const previewNote = computed( () => {
	if ( isDirectional.value ) {
		return props.t( 'One-way expansion. Searching the right-hand terms will not match the left.' )
	}

	return leftTerms.value.length > 1
		? props.t( 'All terms match each other, in both directions.' )
		: props.t( 'Add at least two terms for an equivalent rule.' )
} )

const conflictDetail = computed( () => {
	if ( ! editing.value || props.overlapCount < 1 ) {
		return ''
	}

	return props.t( 'Elasticsearch merges overlapping rules, which can produce unexpected expansions.' )
} )

function save() {
	if ( ! canSave.value ) {
		return
	}

	emit( 'save', {
		id: candidate.value.id,
		type: candidate.value.type,
		terms: leftTerms.value,
		target: isDirectional.value ? rightTerms.value : [],
	} )
}
</script>

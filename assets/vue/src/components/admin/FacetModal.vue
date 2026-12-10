<template>
	<Modal :model-value="modelValue" :title="title" :eyebrow="t( 'Facet' )" :close-label="t( 'close' )" @update:model-value="$emit( 'update:modelValue', $event )">
		<Alert v-if="serverError" type="error">{{ serverError }}</Alert>
		<Alert v-if="errors.length" type="error">
			<!-- One span per message: `.text-wrapper span` is display:block, so they stack. -->
			<span v-for="msg in errors" :key="msg">{{ msg }}</span>
		</Alert>

		<section class="xkit-fieldset">
			<h3>{{ t( 'Facet details' ) }}</h3>
			<div class="xkit-field-row">
				<label class="xkit-field" for="xf-facet-title">
					<span>{{ t( 'Facet Title' ) }}</span>
					<input v-model="facet.title" @change="onTitleChange" type="text" id="xf-facet-title" />
				</label>
				<label class="xkit-field xkit-field--slug" :class="{ 'xkit-field--blocked': slugLoading }" for="xf-facet-slug">
					<span>{{ t( 'Facet Slug' ) }}</span>
					<input v-model="facet.slug" type="text" id="xf-facet-slug" />
				</label>
			</div>
		</section>

		<FacetSourceFields :facet="facet" @field-draft="fieldDraftOpen = $event" />
		<FacetDisplayFields :facet="facet" :facets="facets" />

		<template #footer>
			<button v-if="facet.id" type="button" class="xkit-delete-link" @click="$emit( 'delete', facet )">
				{{ t( 'Delete facet' ) }}
			</button>
			<span class="xkit-panel__spacer"></span>
			<span v-if="fieldDraftOpen" id="xf-facet-field-draft-note" class="xkit-field-draft-note" role="status">
				{{ t( 'Save or cancel the open search field first.' ) }}
			</span>
			<button type="button" class="xkit-btn" @click="$emit( 'update:modelValue', false )">
				{{ t( 'Cancel' ) }}
			</button>
			<button type="button" class="xkit-btn xkit-btn--primary" :disabled="saving || fieldDraftOpen"
				:aria-describedby="fieldDraftOpen ? 'xf-facet-field-draft-note' : undefined" @click="submit">
				{{ t( 'Save' ) }}
			</button>
		</template>
	</Modal>
</template>

<script setup>
// The add/edit-facet form, hosted in the native Modal. Owns client-side validation, the
// slug-from-title AJAX, and the save AJAX; emits `saved` with the server payload so the parent
// can merge it into its facet list.
import { ref, watch } from 'vue'
import Alert from './Alert.vue'
import Modal from './Modal.vue'
import FacetSourceFields from './FacetSourceFields.vue'
import FacetDisplayFields from './FacetDisplayFields.vue'
import { useAdminConfig } from '@/composables/useAdminConfig'
import { fieldPayload, validateSearchFields } from '@/apps/admin/search-fields'
import api from '@/api/admin-api'

const props = defineProps( {
	modelValue: { type: Boolean, default: false },
	title: { type: String, default: '' },
	facet: { type: Object, required: true },
	filterFormId: { type: [ Number, String ], default: 0 },
	// Every facet of the form, keyed by ID, for the contextual link choices.
	facets: { type: Object, default: () => ( {} ) },
} )

const emit = defineEmits( [ 'update:modelValue', 'saved', 'delete' ] )

const { config, t } = useAdminConfig()
const facet = props.facet

const saving = ref( false )
const slugLoading = ref( false )
const serverError = ref( '' )
const errors = ref( [] )
// An open search-field editor holds an unapplied draft; saving now would silently drop it.
const fieldDraftOpen = ref( false )

// Start every visit to the modal with a clean slate — otherwise errors from the last facet you
// tried to save are still on screen when you open the next one. (The old jQuery dialog did this
// from its `dialogclose` handler.)
watch( () => props.modelValue, ( open ) => {
	if ( open ) {
		errors.value = []
		serverError.value = ''
	}
	// Closing the modal unmounts the field editor and discards its draft with the facet edit.
	fieldDraftOpen.value = false
} )

/**
 * Auto-generate the slug from the title via AJAX, unless the facet already has both an id and
 * a slug (i.e. an existing, already-slugged facet).
 */
function onTitleChange() {
	if ( facet.id && facet.slug ) {
		return
	}
	slugLoading.value = true
	api.post( {
		action: 'xfacets-generate-slug-from-title',
		_xfacets_nonce: config.nonce,
		title: facet.title,
	} ).then( ( res ) => {
		slugLoading.value = false
		if ( ! res.data.err ) {
			facet.slug = res.data.slug
		}
	} )
}

/**
 * @returns {boolean} True when the working facet has every required field for its source.
 */
function validate() {
	errors.value = []
	const required = ( value, label ) => {
		if ( ! value ) {
			errors.value.push( t( 'Please fill in the field: ' ) + label )
		}
	}

	required( facet.title, t( 'Facet Title' ) )
	required( facet.slug, t( 'Facet Slug' ) )
	required( facet.source, t( 'Facet source' ) )

	// A Search facet has no source value; it owns a field list validated like the Search Bar's.
	const enums = config.enums
	if ( facet.source && facet.source !== enums.search_fields ) {
		required( facet.source_value[ facet.source ], t( 'Facet value' ) )
	}
	if ( facet.source === enums.search_fields ) {
		const fieldsError = validateSearchFields( facet.search_fields, config.search_fields, t )
		if ( fieldsError ) {
			errors.value.push( `${ t( 'Search fields' ) }: ${ fieldsError }` )
		}
	}

	required( facet.display_type, t( 'Facet type' ) )

	return errors.value.length === 0
}

/**
 * Validate then persist the facet via AJAX; on success emit `saved` with the server response.
 */
function submit() {
	serverError.value = ''
	if ( fieldDraftOpen.value ) {
		errors.value = [ t( 'Save or cancel the open search field first.' ) ]
		return
	}
	if ( ! validate() ) {
		return
	}

	saving.value = true
	api.post( {
		action: 'xfacets-filter-forms-edit-facet',
		_xfacets_nonce: config.nonce,
		facet: {
			...facet,
			search_fields: facet.source === config.enums.search_fields ? fieldPayload( facet.search_fields ) : [],
		},
		filter_form_id: props.filterFormId,
	} ).then( ( res ) => {
		saving.value = false
		if ( res.data.err ) {
			serverError.value = res.data.error_message
			return
		}
		emit( 'saved', { facet: res.data.facet, filter_form_id: res.data.filter_form_id, context_problems: res.data.context_problems } )
		emit( 'update:modelValue', false )
	} )
}
</script>

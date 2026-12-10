<template>
	<Modal :model-value="modelValue" :title="draft.id ? t( 'Edit swatch' ) : t( 'Add swatch' )" :eyebrow="t( 'Swatch' )" :close-label="t( 'close' )" contain-focus @update:model-value="$emit( 'update:modelValue', $event )">
		<Alert v-if="serverError" type="error">{{ serverError }}</Alert>
		<Alert v-if="errors.length" type="error">
			<span v-for="msg in errors" :key="msg">{{ t( 'Please fill in the field: ' ) }}{{ msg }}</span>
		</Alert>

		<section class="xkit-fieldset xkit-swatch-editor">
			<div class="xkit-swatch-editor__details">
				<span class="xkit-swatch xkit-swatch--large" :class="'image' === draft.type ? 'xkit-swatch--image' : ''" :style="previewStyle" aria-hidden="true">
					<img v-if="'image' === draft.type && draft.image?.thumb" :src="draft.image.thumb" alt="" />
				</span>
				<label class="xkit-field" for="xf-swatch-name">
					<span>{{ t( 'Swatch name' ) }}</span>
					<input id="xf-swatch-name" v-model="draft.name" type="text" :maxlength="config.limits.name_chars" required aria-describedby="xf-swatch-name-hint" />
					<span id="xf-swatch-name-hint" class="xkit-field__hint">{{ t( "For your library. Shoppers see the product value's label." ) }}</span>
				</label>
			</div>

			<fieldset class="xkit-field xkit-swatch-editor__types">
				<legend class="xkit-field__label">{{ t( 'Swatch type' ) }}</legend>
				<div class="xkit-typegrid">
					<label :class="{ 'is-selected': 'color' === draft.type }">
						<input v-model="draft.type" type="radio" name="xf-swatch-type" value="color" />
						<span class="xkit-typegrid__icon" aria-hidden="true">◉</span>
						<span>{{ t( 'Color' ) }}</span>
					</label>
					<label :class="{ 'is-selected': 'image' === draft.type }">
						<input v-model="draft.type" type="radio" name="xf-swatch-type" value="image" />
						<span class="xkit-typegrid__icon" aria-hidden="true">▧</span>
						<span>{{ t( 'Image' ) }}</span>
					</label>
				</div>
			</fieldset>

			<div v-if="'color' === draft.type" class="xkit-field">
				<label for="xf-swatch-hex">{{ t( 'Color' ) }}</label>
				<div class="xkit-swatch-editor__color">
					<input type="color" :value="isHexColor( draft.color ) ? draft.color.toLowerCase() : '#222222'" :aria-label="t( 'Choose swatch color' )" @input="draft.color = $event.target.value" />
					<input id="xf-swatch-hex" v-model="draft.color" type="text" maxlength="7" pattern="#[0-9a-fA-F]{6}" :aria-label="t( 'Hex color' )" />
				</div>
			</div>

			<div v-else class="xkit-field">
				<span class="xkit-field__label">{{ t( 'Image' ) }}</span>
				<div class="xkit-swatch-editor__image">
					<span v-if="draft.image?.pending_url && ! ( draft.attachment_id > 0 )" class="xkit-swatch-editor__pending">
						{{ t( 'Image from another site — choose an image' ) }} <code>{{ draft.image.pending_url }}</code>
					</span>
					<span v-else-if="draft.image?.missing" class="xkit-swatch-editor__pending">{{ t( 'Image missing' ) }}</span>
					<button type="button" class="xkit-btn xkit-btn--small" @click="chooseImage">
						{{ draft.attachment_id > 0 ? t( 'Change image' ) : t( 'Choose image' ) }}
					</button>
				</div>
			</div>

			<div class="xkit-swatch-editor__mapping-head">
				<div>
					<h3>{{ t( 'Mapped values' ) }}</h3>
					<p>{{ t( 'Use this swatch for these product values.' ) }}</p>
				</div>
				<button type="button" class="xkit-btn xkit-btn--small" :disabled="draft.mappings.length >= config.limits.mappings_per_swatch" @click="addMapping">
					{{ t( 'Add mapping' ) }}
				</button>
			</div>

			<div v-for="( mapping, index ) in draft.mappings" :key="index" class="xkit-swatch-editor__mapping" role="group" :aria-label="t( 'Mapped values' ) + ' ' + ( index + 1 )">
				<label class="xkit-field">
					<span>{{ t( 'Source' ) }}</span>
					<select :value="mapping.source" @change="setMappingSource( mapping, $event.target.value, config.attributes[ 0 ]?.value || '' )">
						<option :value="SOURCE_ATTRIBUTE">{{ t( 'Product attribute' ) }}</option>
						<option :value="SOURCE_META">{{ t( 'Meta field' ) }}</option>
					</select>
				</label>

				<label v-if="SOURCE_ATTRIBUTE === mapping.source" class="xkit-field">
					<span>{{ t( 'Attribute' ) }}</span>
					<select :value="mapping.field" @change="setMappingField( mapping, $event.target.value )">
						<option value="">{{ t( 'Choose an attribute' ) }}</option>
						<option v-for="attribute in config.attributes" :key="attribute.value" :value="attribute.value">{{ attribute.label }}</option>
					</select>
				</label>
				<label v-else class="xkit-field">
					<span>{{ t( 'Meta key' ) }}</span>
					<input type="text" :value="mapping.field" list="xf-swatch-meta-keys" maxlength="255" spellcheck="false" @change="setMappingField( mapping, $event.target.value )" />
				</label>

				<div class="xkit-field xkit-swatch-editor__value">
					<template v-if="SOURCE_ATTRIBUTE === mapping.source">
						<span class="xkit-field__label">{{ t( 'Term value' ) }}</span>
						<strong v-if="mapping.term" class="xkit-swatch-editor__chosen">{{ mapping.term.name }} · {{ mapping.term.slug }}<template v-if="mapping.term.lang"> ({{ mapping.term.lang }})</template></strong>
						<span v-else-if="mapping.term_id" class="xkit-swatch-editor__pending">{{ t( 'Term deleted' ) }}</span>
						<div class="xkit-swatch-editor__search">
							<input :value="mapping.search" type="search" :aria-label="t( 'Search values' )" :placeholder="t( 'Search values' )" :disabled="! mapping.field" @input="setMappingSearch( mapping, $event.target.value )" @keydown.enter.prevent="loadTerms( mapping, 1 )" />
							<button type="button" class="xkit-btn xkit-btn--small" :disabled="! mapping.field || mapping.loading" @click="loadTerms( mapping, 1 )">{{ t( 'Suggest values' ) }}</button>
						</div>
						<ul v-if="mapping.results.length" class="xkit-swatch-editor__results">
							<li v-for="term in mapping.results" :key="term.term_id">
								<button type="button" :aria-pressed="term.term_id === mapping.term_id ? 'true' : 'false'" @click="chooseTerm( mapping, term )">
									{{ term.name }} · {{ term.slug }}<template v-if="term.lang"> ({{ term.lang }})</template>
								</button>
							</li>
						</ul>
						<button v-if="mapping.more" type="button" class="xkit-btn xkit-btn--small xkit-btn--ghost" :disabled="mapping.loading" @click="loadTerms( mapping, mapping.page + 1 )">{{ t( 'More values' ) }}</button>
					</template>
					<template v-else>
						<label :for="'xf-swatch-value-' + index" class="xkit-field__label">{{ t( 'Exact value' ) }}</label>
						<input :id="'xf-swatch-value-' + index" v-model="mapping.value" type="text" spellcheck="false" autocomplete="off" />
						<div class="xkit-swatch-editor__search">
							<input :value="mapping.search" type="search" :aria-label="t( 'Search values' )" :placeholder="t( 'Search values' )" :disabled="! mapping.field" @input="setMappingSearch( mapping, $event.target.value )" @keydown.enter.prevent="loadMetaValues( mapping, true )" />
							<button type="button" class="xkit-btn xkit-btn--small" :disabled="! mapping.field || mapping.loading" @click="loadMetaValues( mapping, true )">{{ t( 'Suggest values' ) }}</button>
						</div>
						<ul v-if="mapping.results.length" class="xkit-swatch-editor__results">
							<li v-for="value in mapping.results" :key="value">
								<button type="button" :aria-pressed="value === mapping.value ? 'true' : 'false'" @click="mapping.value = value"><code>{{ value }}</code></button>
							</li>
						</ul>
						<p v-if="mapping.status" class="xkit-field__hint" role="status">{{ mapping.status }}</p>
						<button v-if="mapping.cursor && ! mapping.complete" type="button" class="xkit-btn xkit-btn--small xkit-btn--ghost" :disabled="mapping.loading" @click="loadMetaValues( mapping, false )">{{ t( 'Search further' ) }}</button>
					</template>
				</div>

				<button type="button" class="xkit-icon-btn" :aria-label="t( 'Remove mapping' ) + ' ' + ( index + 1 )" @click="removeMapping( draft.mappings, index )">&times;</button>
			</div>
			<p v-if="! draft.mappings.length" class="xkit-field__hint">{{ t( 'No mapped values' ) }}</p>

			<datalist id="xf-swatch-meta-keys">
				<option v-for="key in metaKeys" :key="key" :value="key" />
			</datalist>
		</section>

		<template #footer>
			<div class="xkit-swatch-editor__footer">
				<span class="xkit-panel__scope">{{ t( 'Shared across all filter forms' ) }}</span>
				<button v-if="draft.id" type="button" class="xkit-delete-link" @click="$emit( 'delete', draft.id )">{{ t( 'Delete swatch' ) }}</button>
				<button type="button" class="xkit-btn" @click="$emit( 'update:modelValue', false )">{{ t( 'Cancel' ) }}</button>
				<button type="button" class="xkit-btn xkit-btn--primary" :disabled="saving" @click="save">{{ t( 'Save swatch' ) }}</button>
			</div>
		</template>
	</Modal>
</template>

<script setup>
// Add/edit one shared swatch: name, color or image, and its exact source/field/value mappings.
// Saving sends the whole swatch with the library revision it was opened from; a newer library
// (another window saved first) comes back as `stale_revision` and is shown, keeping this draft so
// the merchant can save again. Values are chosen from suggestions or, for meta fields, typed
// exactly; suggestions never claim to be the complete list.
import { computed, ref, watch } from 'vue'
import Alert from './Alert.vue'
import Modal from './Modal.vue'
import { postAction } from '@/api/admin-api'
import {
	SOURCE_ATTRIBUTE, SOURCE_META, draftErrors, emptyMapping, isHexColor, loadMetaSuggestions, loadTermSuggestions,
	removeMapping, setMappingField, setMappingSearch, setMappingSource, swatchPayload,
} from '@/apps/admin/swatches'

const props = defineProps( {
	modelValue: { type: Boolean, default: false },
	draft: { type: Object, required: true },
	revision: { type: Number, required: true },
	config: { type: Object, required: true },
	metaKeys: { type: Array, default: () => [] },
	t: { type: Function, required: true },
} )
const emit = defineEmits( [ 'update:modelValue', 'saved', 'stale', 'delete' ] )

const draft = props.draft
const saving = ref( false )
const serverError = ref( '' )
const errors = ref( [] )

watch( () => props.modelValue, ( open ) => {
	if ( open ) {
		serverError.value = ''
		errors.value = []
	}
} )

const previewStyle = computed( () => ( 'color' === draft.type && isHexColor( draft.color ) ? { backgroundColor: draft.color } : undefined ) )

function addMapping() {
	draft.mappings.push( emptyMapping( SOURCE_ATTRIBUTE, props.config.attributes[ 0 ]?.value || '' ) )
}

function chooseTerm( mapping, term ) {
	mapping.term_id = term.term_id
	mapping.term = term
}

function request( data ) {
	return postAction( props.config, 'xfacets_swatches_values', data )
}

// Suggestion loaders: an answer that no longer belongs to the row (its source, field or search
// changed, a newer request started, or it was removed) is ignored (see `swatches.js`).
async function loadTerms( mapping, page ) {
	serverError.value = ''
	const message = await loadTermSuggestions( mapping, page, request )
	if ( message ) {
		serverError.value = message
	}
}

/**
 * @param {Object} mapping
 * @param {boolean} fresh Start a new search, or continue from the last processed row.
 */
async function loadMetaValues( mapping, fresh ) {
	serverError.value = ''
	const message = await loadMetaSuggestions( mapping, fresh, request, props.t )
	if ( message ) {
		serverError.value = message
	}
}

function chooseImage() {
	const media = window.wp?.media
	if ( ! media ) {
		serverError.value = props.t( 'The Media Library is not available on this page.' )
		return
	}
	// The library lists images; the allowed types are checked on selection here and on save by the
	// server (a list of MIME types as `type` leaves the media library empty).
	const frame = media( {
		title: props.t( 'Choose image' ),
		button: { text: props.t( 'Choose image' ) },
		library: { type: 'image' },
		multiple: false,
	} )
	frame.on( 'select', () => {
		const attachment = frame.state().get( 'selection' ).first()?.toJSON()
		if ( ! attachment || ! props.config.image_types.includes( attachment.mime ) ) {
			serverError.value = props.t( 'Choose a JPEG, PNG, WebP or GIF image.' )
			return
		}
		draft.attachment_id = attachment.id
		draft.image = { attachment_id: attachment.id, thumb: attachment.sizes?.thumbnail?.url || attachment.url, missing: false, pending_url: '' }
	} )
	frame.open()
}

async function save() {
	serverError.value = ''
	errors.value = draftErrors( draft, props.t )
	if ( errors.value.length ) {
		return
	}
	saving.value = true
	try {
		const result = await postAction( props.config, 'xfacets_swatches_save', {
			revision: String( props.revision ),
			id: String( draft.id || 0 ),
			swatch: JSON.stringify( swatchPayload( draft ) ),
		} )
		emit( 'saved', result.library )
		emit( 'update:modelValue', false )
	} catch ( error ) {
		serverError.value = error.data?.message || error.message
		if ( error.data?.library ) {
			emit( 'stale', error.data.library )
		}
	} finally {
		saving.value = false
	}
}
</script>

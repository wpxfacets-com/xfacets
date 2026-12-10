<template>

	<div class="xkit-searchbar-admin">
		<XkitMessage v-if="notice" :tone="notice.tone" :title="notice.title" :detail="notice.detail" />
		<XkitMessage v-if="validationError" tone="error" :title="t( 'Review Search Bar settings' )" :detail="validationError" />

		<div class="xkit-searchbar-usage-grid">
			<div class="xkit-card xkit-card--padded xkit-card--interactive">
				<div class="xkit-card__top">
					<h3>{{ t( 'Shortcode' ) }}</h3>
					<button type="button" aria-live="polite" @click="copy( config.shortcode, 'shortcode' )">
						{{ copied === 'shortcode' ? t( 'Copied' ) : t( 'Copy' ) }}
					</button>
				</div>
				<code class="xkit-card__code">{{ config.shortcode }}</code>
				<p class="xkit-card__description">{{ t( 'Paste into any page, post, or widget area using your preferred editor.' ) }}</p>
			</div>
			<div class="xkit-card xkit-card--padded xkit-card--interactive">
				<div class="xkit-card__top">
					<h3>{{ t( 'Block' ) }}</h3>
					<button type="button" aria-live="polite" @click="copy( config.block, 'block' )">
						{{ copied === 'block' ? t( 'Copied' ) : t( 'Copy' ) }}
					</button>
				</div>
				<code class="xkit-card__code">{{ config.block }}</code>
				<p class="xkit-card__description">{{ t( 'Add the Search Bar block wherever the block editor is available.' ) }}</p>
			</div>
		</div>

		<TaxonomyGroups v-model:groups="settings.taxonomy_groups" :config="config" :storefront-url="savedResultsUrl" :t="t" @change="markChanged" />

		<Card
			class="xkit-searchbar-card"
			:title="t( 'Destination' )"
			:description="t( 'Committing a query loads the selected catalog page without carrying the current facet state.' )"
		>
			<div class="xkit-searchbar-destination">
				<label class="xkit-field" for="xfacets-searchbar-page">
					<span>{{ t( 'Search results page' ) }}</span>
					<select id="xfacets-searchbar-page" v-model.number="settings.results_page_id" @change="markChanged">
						<option :value="0">{{ t( 'Use WooCommerce Shop fallback' ) }}</option>
						<option v-for="page in config.pages" :key="page.id" :value="page.id">
							{{ page.title }}{{ page.has_search_results ? '' : ` — ${ t( 'Missing XFacets Search Results' ) }` }}
						</option>
					</select>
					<span class="xkit-field__hint">{{ t( 'Choose the page containing the XFacets Search Results block or shortcode.' ) }}</span>
				</label>

				<XkitMessage
					:tone="destinationMessage.tone"
					:title="destinationMessage.title"
					:detail="destinationMessage.detail"
				/>
			</div>
		</Card>

		<Card
			class="xkit-searchbar-card xkit-fields"
			:title="t( 'Search fields' )"
			:description="t( 'Choose which product fields the Search Bar searches, how each field matches, and how strongly it influences ranking.' )"
		>
			<XkitMessage tone="info" :title="t( 'These fields apply to the Search Bar suggestions and its results page only. Each Search facet has its own fields.' )" />
			<XkitMessage v-if="fieldDraftOpen" tone="warning" :title="t( 'Save or cancel the open search field first.' )" />
			<SearchFieldsEditor
				:key="fieldsEditorKey"
				v-model:editing="fieldDraftOpen"
				v-model="settings.fields"
				:config="fieldConfig"
				:warning="fieldsWarning"
				id-prefix="xfacets-searchbar-fields"
				modal
				:t="t"
				@update:model-value="markChanged"
			/>
		</Card>

		<Card
			class="xkit-searchbar-card"
			:title="t( 'Behavior' )"
			:description="t( 'Control when suggestions open and how many catalog items they show.' )"
		>
			<template #actions>
				<button type="button" class="xkit-btn xkit-btn--ghost xkit-btn--small" :disabled="saving" @click="restoreDefaults">
					{{ t( 'Restore defaults' ) }}
				</button>
			</template>

			<label class="xkit-field" for="xfacets-searchbar-placeholder">
				<span>{{ t( 'Placeholder' ) }}</span>
				<input id="xfacets-searchbar-placeholder" v-model="settings.placeholder" type="text" :maxlength="config.max_text" @input="markChanged" />
				<span class="xkit-field__hint">{{ t( 'Shown before the visitor types.' ) }} {{ placeholderLength }}/{{ config.max_text }} {{ t( 'characters' ) }}.</span>
			</label>

			<div class="xkit-searchbar-numbers">
				<div class="xkit-searchbar-number">
					<span id="xfacets-searchbar-minimum-label" class="xkit-searchbar-number__label">{{ t( 'Minimum characters' ) }}</span>
					<div class="xkit-searchbar-stepper">
						<button type="button" :aria-label="t( 'Decrease' )" @click="stepNumber( 'minimum_characters', -1, 1, 10 )">−</button>
						<input id="xfacets-searchbar-minimum" v-model.number="settings.minimum_characters" type="number" min="1" max="10" aria-labelledby="xfacets-searchbar-minimum-label" @input="markChanged" />
						<button type="button" :aria-label="t( 'Increase' )" @click="stepNumber( 'minimum_characters', 1, 1, 10 )">+</button>
					</div>
					<span class="xkit-searchbar-number__hint">{{ t( 'Below this, the dropdown stays in its zero state and no query request is sent.' ) }}</span>
				</div>

				<div class="xkit-searchbar-number">
					<span id="xfacets-searchbar-completions-label" class="xkit-searchbar-number__label">{{ t( 'Completions' ) }}</span>
					<div class="xkit-searchbar-stepper">
						<button type="button" :aria-label="t( 'Decrease' )" @click="stepNumber( 'completion_limit', -1, 1, 12 )">−</button>
						<input id="xfacets-searchbar-completions" v-model.number="settings.completion_limit" type="number" min="1" max="12" aria-labelledby="xfacets-searchbar-completions-label" @input="markChanged" />
						<button type="button" :aria-label="t( 'Increase' )" @click="stepNumber( 'completion_limit', 1, 1, 12 )">+</button>
					</div>
					<span class="xkit-searchbar-number__hint">{{ t( 'Term suggestions derived from the product catalog.' ) }}</span>
				</div>

				<div class="xkit-searchbar-number">
					<span id="xfacets-searchbar-products-label" class="xkit-searchbar-number__label">{{ t( 'Product rows' ) }}</span>
					<div class="xkit-searchbar-stepper">
						<button type="button" :aria-label="t( 'Decrease' )" @click="stepNumber( 'product_limit', -1, 1, 10 )">−</button>
						<input id="xfacets-searchbar-products" v-model.number="settings.product_limit" type="number" min="1" max="10" aria-labelledby="xfacets-searchbar-products-label" @input="markChanged" />
						<button type="button" :aria-label="t( 'Increase' )" @click="stepNumber( 'product_limit', 1, 1, 10 )">+</button>
					</div>
					<span class="xkit-searchbar-number__hint">{{ t( 'Product matches shown beside the completion suggestions.' ) }}</span>
				</div>
			</div>
		</Card>

		<Card
			class="xkit-searchbar-card"
			:title="t( 'Trending searches' )"
			:description="t( 'Curated by you, so the zero state is useful from the first day.' )"
		>
			<template #actions>
				<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" :disabled="languageEntries >= config.max_trending" @click="openAdd">
					<span aria-hidden="true">＋</span>{{ t( 'Add entry' ) }}
				</button>
			</template>

			<TrendingTable :entries="settings.trending" :t="t" @reorder="reorder" @edit="openEdit" @delete="deleteEntry" />
			<div class="xkit-searchbar-tablefoot">
				<span><strong>{{ languageEntries }} {{ t( 'of' ) }} {{ config.max_trending }} {{ t( 'entries' ) }}</strong> · {{ config.default_lang }} · {{ t( 'drag to reorder the zero state' ) }}</span>
				<span>{{ t( 'Labels and queries are limited to 100 characters.' ) }}</span>
			</div>
		</Card>

		<UnsavedChangesBar
			:dirty="dirty"
			:saving="saving"
			:can-save="canSave"
			:status-label="fieldDraftOpen ? t( 'Save or cancel the open search field first.' ) : updatedLabel"
			:dirty-label="fieldDraftOpen ? t( 'Save or cancel the open search field first.' ) : t( 'Unsaved changes' )"
			:discard-label="t( 'Discard' )"
			:save-label="t( 'Save all changes' )"
			:saving-label="t( 'Saving…' )"
			@discard="discardChanges"
			@save="saveSettings"
		/>

		<TrendingEditor
			v-model="editorOpen"
			:entry="editingEntry"
			:existing="settings.trending"
			:config="config"
			:t="t"
			@save="applyEntry"
		/>
	</div>
</template>

<script setup>
import TaxonomyGroups from './TaxonomyGroups.vue'
import { taxonomyGroupErrors } from './taxonomy-groups.js'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import Card from '@/components/admin/Card.vue'
import UnsavedChangesBar from '@/components/admin/UnsavedChangesBar.vue'
import XkitMessage from '@/components/admin/Message.vue'
import SearchFieldsEditor from '@/apps/admin/elastic-server/SearchFieldsEditor.vue'
import TrendingEditor from '@/apps/admin/elastic-server/TrendingEditor.vue'
import TrendingTable from '@/apps/admin/elastic-server/TrendingTable.vue'
import { fieldPayload, validateSearchFields } from '@/apps/admin/search-fields'
import { postAction } from '@/api/admin-api'

const props = defineProps( {
	initial: { type: Object, required: true },
	adminConfig: { type: Object, required: true },
	config: { type: Object, required: true },
	initialUpdatedAt: { type: String, default: '' },
	t: { type: Function, required: true },
} )

let keySequence = 0
const clone = ( value ) => JSON.parse( JSON.stringify( value ) )
const keyFor = () => `trending-${ Date.now() }-${ ++keySequence }`

function hydrate( source ) {
	const value = clone( source )
	value.trending = ( value.trending || [] ).map( ( entry ) => ( { ...entry, _key: entry._key || keyFor() } ) )
	value.taxonomy_groups = value.taxonomy_groups || []
	value.fields = value.fields || []
	return value
}

function payloadFor( source ) {
	return {
		taxonomy_groups: source.taxonomy_groups.map( group => ( { ...group, limit: Number(group.limit), facet_id: Number(group.facet_id) } ) ),
		results_page_id: Number( source.results_page_id || 0 ),
		placeholder: String( source.placeholder || '' ),
		minimum_characters: Number( source.minimum_characters ),
		completion_limit: Number( source.completion_limit ),
		product_limit: Number( source.product_limit ),
		trending: source.trending.map( ( entry, position ) => ( {
			type: entry.type,
			taxonomy: entry.type === 'term' ? entry.taxonomy : '',
			term_id: entry.type === 'term' ? Number( entry.term_id ) : 0,
			query: entry.type === 'text' ? String( entry.query || '' ).trim() : '',
			label: String( entry.label || '' ).trim(),
			position,
			lang: entry.lang || props.config.default_lang,
		} ) ),
		fields: fieldPayload( source.fields ),
	}
}

// The Search Bar owns its field list; the editor reads the field catalog from the shell config.
const fieldConfig = computed( () => ( {
	field_sources: props.adminConfig.field_sources,
	field_source_values: props.adminConfig.field_source_values,
	field_matches: props.adminConfig.field_matches,
	defaults: props.adminConfig.defaults,
} ) )

const savedResultsUrl = ref( props.initial.results_status?.url || props.config.storefront_url || '' )
const initialSettings = hydrate( props.initial.settings )
const settings = ref( hydrate( initialSettings ) )
const savedSettings = ref( hydrate( initialSettings ) )
const savedPayload = ref( payloadFor( savedSettings.value ) )
const updatedAt = ref( props.initialUpdatedAt )
const saving = ref( false )
const notice = ref( null )
const copied = ref( '' )
const fieldsWarning = ref( props.initial.settings.fields_warning || '' )
// An open search-field editor is an unapplied draft: the one Save waits until it is applied or
// cancelled. Remounting the editor (Discard, Restore defaults) drops a stale draft.
const fieldDraftOpen = ref( false )
const fieldsEditorKey = ref( 0 )
const editorOpen = ref( false )
const editingEntry = ref( null )

const selectedPage = computed( () => props.config.pages.find( ( page ) => page.id === Number( settings.value.results_page_id ) ) || null )
const dirty = computed( () => JSON.stringify( payloadFor( settings.value ) ) !== JSON.stringify( savedPayload.value ) )
const languageEntries = computed( () => settings.value.trending.filter( ( entry ) => entry.lang === props.config.default_lang ).length )
const placeholderLength = computed( () => Array.from( String( settings.value.placeholder || '' ) ).length )
const updatedLabel = computed( () => {
	if ( ! updatedAt.value ) return props.t( 'Not saved yet' )
	const date = new Date( updatedAt.value )
	return Number.isNaN( date.getTime() ) ? updatedAt.value : `${ props.t( 'Last saved:' ) } ${ date.toLocaleString() }`
} )

const destinationMessage = computed( () => {
	if ( ! settings.value.results_page_id ) {
		return { tone: 'warning', title: props.t( 'WooCommerce Shop fallback' ), detail: props.t( 'No Search results page is configured. The WooCommerce Shop page will be used.' ) }
	}
	if ( selectedPage.value?.has_search_results ) {
		return { tone: 'success', title: selectedPage.value.title, detail: props.t( 'The selected page contains XFacets Search Results.' ) }
	}
	return { tone: 'error', title: selectedPage.value?.title || props.t( 'Missing XFacets Search Results' ), detail: props.t( 'The selected page does not contain the XFacets Search Results block or shortcode.' ) }
} )

const validationError = computed( () => {
	if ( settings.value.taxonomy_groups.length > 6 ) return props.t( 'Use at most six taxonomy groups.' )
	const groupErrors = taxonomyGroupErrors( settings.value.taxonomy_groups, props.config, props.t )
	if ( groupErrors.some( row => Object.keys( row ).length ) ) return props.t( 'Review the highlighted group settings before saving.' )
	if ( settings.value.results_page_id && ! selectedPage.value?.has_search_results ) return props.t( 'The selected page does not contain the XFacets Search Results block or shortcode.' )
	if ( placeholderLength.value > props.config.max_text ) return props.t( 'Each label and query is limited to 100 characters.' )
	if ( ! within( settings.value.minimum_characters, 1, 10 ) || ! within( settings.value.completion_limit, 1, 12 ) || ! within( settings.value.product_limit, 1, 10 ) ) return props.t( 'Review Search Bar settings' )
	if ( languageEntries.value > props.config.max_trending ) return props.t( 'A maximum of 12 Trending entries is allowed per language.' )
	if ( settings.value.trending.some( ( entry ) => entry.valid === false ) ) return props.t( 'Choose a public product taxonomy term.' )
	return validateSearchFields( settings.value.fields, fieldConfig.value, props.t )
} )
const canSave = computed( () => dirty.value && ! saving.value && ! validationError.value && ! fieldDraftOpen.value )

function within( value, minimum, maximum ) {
	return Number.isInteger( Number( value ) ) && Number( value ) >= minimum && Number( value ) <= maximum
}

function markChanged() {
	notice.value = null
}

function stepNumber( field, delta, minimum, maximum ) {
	const current = Number( settings.value[ field ] )
	settings.value[ field ] = Math.max( minimum, Math.min( maximum, ( Number.isFinite( current ) ? current : minimum ) + delta ) )
	markChanged()
}

function openAdd() {
	editingEntry.value = null
	editorOpen.value = true
}

function openEdit( entry ) {
	editingEntry.value = clone( entry )
	editorOpen.value = true
}

function applyEntry( entry ) {
	const value = { ...entry, _key: entry._key || keyFor() }
	const index = settings.value.trending.findIndex( ( item ) => item._key === value._key )
	settings.value.trending = index >= 0
		? settings.value.trending.map( ( item, itemIndex ) => itemIndex === index ? value : item )
		: [ ...settings.value.trending, value ]
	editorOpen.value = false
	markChanged()
}

function deleteEntry( entry ) {
	if ( ! window.confirm( props.t( 'Delete this Trending entry?' ) ) ) return
	settings.value.trending = settings.value.trending.filter( ( item ) => item._key !== entry._key )
	markChanged()
}

function reorder( entries ) {
	settings.value.trending = [ ...entries ]
	markChanged()
}

function restoreDefaults() {
	if ( ! window.confirm( props.t( 'Restore Search Bar defaults?' ) ) ) return
	settings.value = hydrate( props.config.defaults )
	fieldsEditorKey.value++
	markChanged()
}

function discardChanges() {
	settings.value = hydrate( savedSettings.value )
	notice.value = null
	editorOpen.value = false
	fieldsEditorKey.value++
}

async function copy( value, target ) {
	try {
		if ( ! navigator.clipboard?.writeText ) throw new Error( 'Clipboard API unavailable' )
		await navigator.clipboard.writeText( value )
	} catch ( error ) {
		const helper = document.createElement( 'textarea' )
		helper.value = value
		helper.setAttribute( 'readonly', '' )
		helper.style.position = 'fixed'
		helper.style.opacity = '0'
		document.body.appendChild( helper )
		helper.select()
		document.execCommand( 'copy' )
		helper.remove()
	}

	copied.value = target
	window.setTimeout( () => { if ( copied.value === target ) copied.value = '' }, 1600 )
}

async function requestSave( confirmZeroResults = false ) {
	return postAction( props.adminConfig, 'xfacets_save_search_bar', {
		settings: JSON.stringify( payloadFor( settings.value ) ),
		confirm_zero_results: confirmZeroResults ? '1' : '0',
	} )
}

function applySaved( data ) {
	savedResultsUrl.value = data.results_status?.url || props.config.storefront_url || ''
	settings.value = hydrate( data.search_bar )
	savedSettings.value = hydrate( data.search_bar )
	savedPayload.value = payloadFor( savedSettings.value )
	updatedAt.value = data.updated_at || ''
	fieldsWarning.value = data.search_bar.fields_warning || ''
	notice.value = {
		tone: data.warnings?.length ? 'warning' : 'success',
		title: props.t( 'Search Bar settings saved.' ),
		detail: props.t( 'The zero state, future suggestions and the results page now use the saved configuration.' ),
	}
}

async function saveSettings() {
	if ( ! canSave.value ) return
	saving.value = true
	notice.value = null
	try {
		applySaved( await requestSave() )
	} catch ( error ) {
		if ( error?.data?.confirm_required ) {
			const warnings = error.data.details?.warnings || []
			const detail = warnings.map( ( warning ) => warning.message ).join( '\n' )
			const confirmed = window.confirm( `${ props.t( 'Some Trending entries return no products' ) }\n\n${ detail }\n\n${ props.t( 'Save these entries anyway?' ) }` )
			if ( ! confirmed ) return
			try {
				applySaved( await requestSave( true ) )
				return
			} catch ( confirmedError ) {
				error = confirmedError
			}
		}
		notice.value = { tone: 'error', title: props.t( 'Could not save Search Bar settings.' ), detail: error?.message || '' }
	} finally {
		saving.value = false
	}
}

function beforeUnload( event ) {
	if ( ! dirty.value ) return
	event.preventDefault()
	event.returnValue = ''
}

onMounted( () => window.addEventListener( 'beforeunload', beforeUnload ) )
onBeforeUnmount( () => window.removeEventListener( 'beforeunload', beforeUnload ) )
</script>

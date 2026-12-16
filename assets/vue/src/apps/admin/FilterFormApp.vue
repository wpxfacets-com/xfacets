<template>
	<AppBar active="filter-forms" :urls="config.urls" :version="config.version" :plan="config.navigation?.plan || 'free'" :t="t" />

	<main class="xkit-app">
		<PageHeader :eyebrow="t( 'Filters' )">
			<template #title>
				<input
					v-model="serverState.filter_form.name"
					type="text"
					class="xkit-formname"
					:aria-label="t( 'Filters name' )"
				/>
			</template>
			<template #meta>
				<div class="xkit-pagehead__meta" aria-live="polite">
					{{ sortedFacets.length }} {{ t( 'facets' ) }}
					<template v-if="saved"> · <span class="xkit-saved">{{ t( 'Saved' ) }}</span></template>
				</div>
			</template>
			<template #actions>
				<button
				type="button"
				class="xkit-btn xkit-btn--ghost"
				aria-controls="xfacets-import-forms"
				:aria-expanded="importOpen"
				@click="importOpen = ! importOpen"
				>
					{{ t( 'Import' ) }}
				</button>
				<a class="xkit-btn xkit-btn--ghost" :href="config.urls.export">{{ t( 'Export' ) }}</a>
				<button type="button" class="xkit-btn xkit-btn--primary" :disabled="busy" @click="saveFilterForm">
					{{ t( 'Save Form' ) }}
				</button>
			</template>
		</PageHeader>

		<FreePlanBanner v-if="isFreeMode" :urls="config.urls" :t="t" />

		<form
			v-if="importOpen"
			id="xfacets-import-forms"
			class="xkit-card xkit-card--inline xkit-import"
			method="post"
			enctype="multipart/form-data"
		>
			<div>
				<strong>{{ t( 'Import' ) }}</strong>
				<span>{{ t( 'Choose a JSON export to replace the current filters.' ) }}</span>
				<span>{{ t( 'Swatches in the file are added to the shared library; existing swatches are kept.' ) }}</span>
			</div>
			<input type="file" name="file" accept="application/json,.json" required />
			<input type="hidden" name="_xfacets_nonce" :value="config.import_nonce" />
			<input type="hidden" name="action" value="xfacets-import-forms" />
			<button class="xkit-btn xkit-btn--small" type="submit">{{ t( 'Submit' ) }}</button>
		</form>

		<Alert v-if="swatchImport" type="info" data-notice="swatch-import">
			<strong>{{ t( 'Swatch import' ) }}:</strong>
			{{ swatchImport.swatches_added }} {{ t( 'swatches added' ) }} ·
			<template v-if="swatchImport.swatches_extended">{{ swatchImport.swatches_extended }} {{ t( 'swatches given new values' ) }} · </template>
			{{ swatchImport.mappings_added }} {{ t( 'values added' ) }} ·
			{{ swatchImport.already_present }} {{ t( 'already present' ) }}
			<template v-if="swatchImport.unresolved_terms"> · {{ swatchImport.unresolved_terms }} {{ t( 'terms not found' ) }}</template>
			<template v-if="swatchImport.ambiguous_terms"> · {{ swatchImport.ambiguous_terms }} {{ t( 'ambiguous terms skipped' ) }}</template>
			<template v-if="swatchImport.meta_keys_not_indexed"> · {{ swatchImport.meta_keys_not_indexed }} {{ t( 'meta keys not indexed here' ) }}</template>
			<template v-if="swatchImport.unmapped_entries"> · {{ swatchImport.unmapped_entries }} {{ t( 'entries without values' ) }}</template>
			<template v-if="swatchImport.entries_without_resolved_values"> · {{ swatchImport.entries_without_resolved_values }} {{ t( 'entries whose values were not found' ) }}</template>
			<template v-if="swatchImport.images_pending"> · {{ swatchImport.images_pending }} {{ t( 'images to choose' ) }}</template>
			<template v-if="swatchImport.images_missing"> · {{ swatchImport.images_missing }} {{ t( 'images missing' ) }}</template>
		</Alert>

		<Tabs
			:model-value="activeTab"
			:tabs="translatedTabs"
			:aria-label="t( 'Filters' )"
			id-prefix="xfacets"
			@update:model-value="setTab"
		/>

		<!-- Both tabs stay mounted: switching never discards an unsaved name or an open category. -->
		<TabPanel name="facets" :active="activeTab" id-prefix="xfacets">
			<Alert v-if="error" type="error">{{ error }}</Alert>
			<Alert v-if="orderNotice" :type="orderNotice.type">{{ t( orderNotice.text ) }}</Alert>
			<Alert v-if="contextProblemList.length" type="warning" data-notice="context-problems">
				<strong>{{ t( 'Linked facets that show no values' ) }}</strong>
				<span v-for="item in contextProblemList" :key="item.id">{{ item.message }}</span>
			</Alert>
			<QueryBudgetNotice v-if="serverState.filter_form.id" :initial="state.query_budget" :form-id="serverState.filter_form.id" />

			<QuickStartCard
				v-if="quickStartVisible"
				:quick-start="config.quick_start"
				:ajax-url="config.ajax_url"
				:t="t"
				@dismissed="quickStartVisible = false"
			/>

			<HowToUse v-if="serverState.filter_form.id" />

			<div class="xkit-facets-head">
				<div>
					<h2>{{ t( 'Facets' ) }}</h2>
					<p>{{ t( 'Drag to reorder — the order is reflected on the front-end.' ) }}</p>
					<p v-if="category.scope" class="xkit-facets-head__scope" data-note="category-order">{{ t( 'Sorting changes only this category. Facet settings remain shared.' ) }}</p>
				</div>
				<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" @click="showEditFacet( null )">
					<span aria-hidden="true">＋</span> {{ t( 'Add new facet' ) }}
				</button>
			</div>

			<div class="xkit-filterbar">
				<label class="xkit-search xkit-search--disabled">
					<span class="xkit-search__icon" aria-hidden="true">⌕</span>
					<input type="search" :placeholder="t( 'Search facets…' )" disabled />
				</label>
				<label class="xkit-catdrop" :class="{ 'xkit-catdrop--disabled': ! categoryReady }" :title="categoryReady ? '' : t( categoryBlocked )">
					<span class="xkit-catdrop__label">{{ t( 'Category' ) }}</span>
					<select id="xfacets-order-category" class="xkit-catdrop__select" :value="category.scope?.category_id || ''" :disabled="! categoryReady || Boolean( category.busy )" @change="pickCategory">
						<option value="">{{ t( 'All categories' ) }}</option>
						<optgroup v-if="ownOrders.length" :label="t( 'With their own order' )">
							<option v-for="item in ownOrders" :key="item.category_id" :value="item.category_id">{{ categoryName( item ) }}</option>
						</optgroup>
						<option v-for="item in otherCategories" :key="item.category_id" :value="item.category_id">{{ categoryName( item ) }}</option>
						<option v-if="category.picker.categories?.more" value="more">{{ t( 'More categories…' ) }}</option>
					</select>
				</label>
				<label v-if="categoryReady && category.picker.many" class="xkit-search">
					<span class="xkit-search__icon" aria-hidden="true">⌕</span>
					<input id="xfacets-order-category-search" v-model="category.picker.search" type="search" maxlength="100" :placeholder="t( 'Search categories' )" :aria-label="t( 'Search categories' )" :disabled="Boolean( category.busy )" @change="category.picker.load( 1 )" />
				</label>
				<button
					v-if="'manual' === category.state?.mode"
					type="button"
					class="xkit-btn xkit-btn--small"
					data-action="restore-category-order"
					:disabled="categoryLocked"
					@click="category.run( 'restore', {}, 'Restore the configured order for this category? Its pins are removed.' )"
				>{{ t( 'Restore configured order' ) }}</button>
				<div class="xkit-filterbar__hint" aria-live="polite">
					<template v-if="category.scope">
						<strong>{{ category.scope.category }}</strong> <code>{{ category.scope.lang }}</code> ·
						{{ category.loading && ! category.state ? t( 'Loading…' ) : t( 'manual' === category.state?.source ? 'Applied' : 'Configured' ) }}
					</template>
					<strong v-else>{{ sortedFacets.length }} {{ t( 'facets' ) }}</strong>
				</div>
			</div>

			<Alert v-if="category.notice" :type="category.notice.type">{{ t( category.notice.text ) }}</Alert>
			<Alert v-if="category.picker.failed" type="error">{{ t( 'Categories could not be loaded.' ) }}</Alert>
			<p v-if="category.state && false === category.state.hidden_known" class="xkit-facets-head__scope" data-list="hidden-unknown">
				{{ t( 'Which filters have values in this category could not be checked, so every filter of the form is listed. A filter without values is not shown to shoppers.' ) }}
			</p>

			<FacetsTable
				:facets="sortedFacets"
				:order="category.scope ? category.state || emptyOrder : null"
				:locked="categoryLocked || ( ! category.scope && sharedOrderStale )"
				@edit="showEditFacet"
				@delete="deleteFacet"
				@reorder="reorderFacets"
				@reorder-category="( ids ) => category.run( 'reorder', { order: ids.join( ',' ) } )"
				@move="( move ) => category.run( 'move', move )"
				@pin="( pin ) => category.run( 'pin', pin )"
				@unpin="( id ) => category.run( 'unpin', { facet_id: id } )"
			/>

			<button type="button" class="xkit-add-facet" @click="showEditFacet( null )">
				<span aria-hidden="true">＋</span> {{ t( 'Add new facet' ) }}
			</button>
		</TabPanel>

		<TabPanel name="popular-facets" :active="activeTab" id-prefix="xfacets">
			<!-- Its order actions save themselves; Save Form above saves only the form's own settings. -->
			<FacetUsageTab
				ref="usageTab"
				:initial="state.facet_usage"
				:admin-config="reportConfig"
				:config="config.facet_usage"
				:t="t"
				@order-changed="onReportOrderChanged"
			/>
		</TabPanel>

		<TabPanel name="swatches" :active="activeTab" id-prefix="xfacets">
			<!-- Shared by every filter form; each change saves itself, not through Save Form. -->
			<SwatchesTab :initial="state.swatches" :config="config.swatches" :meta-keys="metaKeys" :t="t" />
		</TabPanel>
	</main>

	<FacetModal
		v-model="modalOpen"
		:title="modalTitle"
		:facet="facet"
		:filter-form-id="serverState.filter_form.id"
		:facets="serverState.facets"
		@saved="onFacetSaved"
		@delete="deleteFacetFromModal"
	/>
</template>

<script setup>
// Root of the filter-form admin editor. Owns the server state (the form + its facets), the
// working copy of the facet being edited, and every AJAX orchestration (save form, save/delete
// facet, reorder). Ported from the old Options-API `filter-forms.js`, minus all DOM scraping.
//
// The facet list is one editor for two orders. "All categories" is the shared form order, saved
// through `xfacets_update_facets_order`. A selected category shows that category's own order and
// saves it only for that category, form and language (`useCategoryOrder`); the shared order and
// other categories are never written from it. Editing, adding and deleting a facet always
// changes the shared facet definition.
//
// The Popular Facets tab reports the same default form and can store its default order or a
// category's order. Whatever it stores is taken over here (`onReportOrderChanged`), so a later
// drag never sends the order this editor loaded; and the report is read again when the editor
// changed something before it is shown.
import { reactive, ref, computed, provide, onMounted, watch } from 'vue'
import Alert from '@/components/admin/Alert.vue'
import AppBar from '@/components/admin/AppBar.vue'
import FreePlanBanner from '@/components/admin/FreePlanBanner.vue'
import PageHeader from '@/components/admin/PageHeader.vue'
import FacetsTable from '@/components/admin/FacetsTable.vue'
import FacetModal from '@/components/admin/FacetModal.vue'
import HowToUse from '@/components/admin/HowToUse.vue'
import QuickStartCard from '@/components/admin/QuickStartCard.vue'
import TabPanel from '@/components/admin/TabPanel.vue'
import Tabs from '@/components/admin/Tabs.vue'
import FacetUsageTab from '@/apps/admin/elastic-server/FacetUsageTab.vue'
import SwatchesTab from '@/components/admin/SwatchesTab.vue'
import QueryBudgetNotice from '@/components/admin/QueryBudgetNotice.vue'
import { useCategoryOrder } from '@/composables/useCategoryOrder'
import { inLanguage } from '@/apps/admin/category-order'
import { adoptReportOrder, filterFormTabParams, normalizeFilterFormTab, reportRequestConfig } from '@/apps/admin/filter-form-tabs'
import { replaceUrlParams } from '@/apps/admin/url-state'
import { ADMIN_CONFIG_KEY } from '@/composables/useAdminConfig'
import api from '@/api/admin-api'

const props = defineProps( {
	state: { type: Object, required: true },
	config: { type: Object, required: true },
} )

// Make the bootstrap config available to every descendant (fields, table, modal).
provide( ADMIN_CONFIG_KEY, props.config )
// The root provides the config and so cannot inject it: it reads its own props.
const t = ( key ) => props.config.i18n?.[ key ] ?? key
const isFreeMode = computed( () => props.config.navigation?.plan === 'free' )
const quickStartVisible = ref( Boolean( props.config.quick_start?.visible ) )

// A blank facet with every source_value key that has an editor control pre-populated, so
// v-model targets always exist regardless of which source is later chosen. A Search facet has
// no source value; its own fields live in `search_fields`.
const defaultFacet = () => ( {
	id: 0, title: '', slug: '', source: '', display_type: '', show_when: 'always',
	show_see_more: false, limit_visible_terms: 20, order: 0, search_fields: [], enable_exclude: false, use_swatches: false, value_layout: 'list',
	include_descendants: false, context_source_facet: 0, context_subterms: false,
	source_value: {
		taxonomy: '', meta_field: '', product_specification: '',
		search_fields: '', woocommerce: '', product_attribute: '',
	},
} )

const serverState = reactive( {
	filter_form: props.state.filter_form,
	facets: props.state.facets || {},
} )

const facet = reactive( defaultFacet() )
// Linked facets that cannot resolve their context, keyed by facet ID, as the server reports them
// on load and after every facet save or delete (a deleted source leaves its dependents inert).
const contextProblems = ref( props.state.context_problems || {} )
const contextProblemList = computed( () => Object.entries( contextProblems.value )
	.map( ( [ id, problem ] ) => ( { id, message: problem.message } ) ) )
const modalOpen = ref( false )
const modalTitle = ref( '' )
const busy = ref( false )
const error = ref( '' )
const importOpen = ref( false )
const saved = ref( false )
let savedTimer

/**
 * Surface a failed AJAX response, falling back to a generic message when the server sent an
 * error flag without one. Returns whether the response was in fact a failure, so callers can
 * `if ( failed( res ) ) { return }`.
 *
 * @param {Object} res Response from admin-api.
 * @returns {boolean}
 */
function failed( res ) {
	if ( ! res.data.err ) {
		return false
	}
	error.value = res.data.error_message || t( 'Something went wrong. Please try again.' )
	return true
}

const sortedFacets = computed(
	() => Object.values( serverState.facets ).sort( ( a, b ) => a.order - b.order )
)

// A per-category order needs exactly one product-category facet that is not always rendered
// (the page's pinned category). A contextual-children facet linked to it is not the category.
// Mirrors XFacets_Facet_Order_Manager::scope_rows() / XFacets_Facet_Scope::is_scope_category_row().
const categoryScopable = computed( () => {
	const category = Object.values( serverState.facets ).filter( ( facet ) => 'taxonomy' === facet.source && 'product_cat' === facet.source_value?.taxonomy && ! ( Number( facet.context_source_facet ) > 0 ) )
	return 1 === category.length && 'always' !== category[ 0 ].show_when
} )

const formId = () => Number( serverState.filter_form.id ) || 0
const category = reactive( useCategoryOrder( props.config, t, formId ) )
// Until a category's stored order is read nothing has a position, so nothing can be dragged.
const emptyOrder = { order: [], pins: [], hidden: [] }
const categoryBlocked = computed( () => ( ! formId()
	? 'Save the form before ordering it by category.'
	: 'This form cannot have a per-category order: it needs exactly one category facet that is hidden or shown only in search results.' ) )
const categoryReady = computed( () => formId() > 0 && categoryScopable.value )
// No reordering while a category's order is being read or written: the list shows stored data.
const categoryLocked = computed( () => Boolean( category.busy ) || ( !! category.scope && ( category.loading || ! category.state ) ) )
const ownOrders = computed( () => category.formOverrides )
// The picker's page in the editor's language, with the selected category kept listed.
const otherCategories = computed( () => {
	const own = new Set( ownOrders.value.map( ( item ) => item.category_id ) )
	const items = ( category.picker.categories?.items || [] ).filter( ( item ) => inLanguage( item, category.language ) )
	const scope = category.scope
	const listed = scope && ! items.some( ( item ) => item.category_id === scope.category_id ) ? [ scope ] : []
	return [ ...listed, ...items ].filter( ( item ) => ! own.has( item.category_id ) )
} )

// With one admin language every category is of that language; otherwise each names its own.
function categoryName( item ) {
	return category.language ? item.category : `${ item.category } (${ item.lang })`
}

function pickCategory( event ) {
	const value = event.target.value
	if ( 'more' === value ) {
		event.target.value = String( category.scope?.category_id || '' )
		category.picker.more()
		return
	}
	category.open( [ ...ownOrders.value, ...otherCategories.value ].find( ( item ) => String( item.category_id ) === value ) || null )
}

onMounted( () => {
	if ( categoryReady.value ) category.start()
} )

const activeTab = ref( normalizeFilterFormTab( props.state.active_tab ) )
const tabs = [
	{ id: 'facets', label: 'Facets' },
	{ id: 'popular-facets', label: 'Popular Facets' },
	{ id: 'swatches', label: 'Swatches' },
]
const translatedTabs = computed( () => tabs.map( ( tab ) => ( { ...tab, label: t( tab.label ) } ) ) )
const reportConfig = reportRequestConfig( props.config )
// Counts of the last import's swatch merge, shown once.
const swatchImport = props.state.swatches?.import || null
// Meta keys this form's meta-field facets already use, offered when mapping a meta field.
const metaKeys = computed( () => [ ...new Set( Object.values( serverState.facets )
	.filter( ( item ) => 'meta_field' === item.source && item.source_value?.meta_field )
	.map( ( item ) => item.source_value.meta_field ) ) ] )
const usageTab = ref( null )
const orderNotice = ref( null )
// The report stored a default order this editor could not take over: no shared-order drag
// until a reload, so a stale order is never sent back.
const sharedOrderStale = ref( false )
// Set when the editor changed facets or an order after the report was last read.
let reportStale = false

watch( () => serverState.facets, () => {
	reportStale = true
}, { deep: true } )
watch( () => category.state, () => {
	reportStale = true
} )

function setTab( tab ) {
	activeTab.value = normalizeFilterFormTab( tab )
	replaceUrlParams( filterFormTabParams( activeTab.value ) )
	if ( 'popular-facets' === activeTab.value && reportStale ) {
		reportStale = false
		usageTab.value?.reload()
	}
}

/**
 * Show what the report just stored (`adoptReportOrder`): the shared positions, and the open
 * category read again under its lock. When the stored facets are not the ones this editor holds,
 * nothing is guessed: shared-order dragging stops and the editor says so.
 *
 * @param {{ scope: { category_id: number }, result: Object }} change
 */
function onReportOrderChanged( change ) {
	if ( ! adoptReportOrder( change, serverState.facets, category ) ) {
		sharedOrderStale.value = true
		orderNotice.value = { type: 'warning', text: 'The default order was changed in Popular Facets. Reload the page before reordering facets.' }
	}
}

/**
 * Replace the working facet with a deep copy of `source` (or blank defaults for "add new") and
 * open the modal.
 *
 * @param {Object|null} source
 */
function showEditFacet( source ) {
	const blank = defaultFacet()
	const incoming = source ? JSON.parse( JSON.stringify( source ) ) : {}

	// The server serializes source_value as `{ <source>: value }` (see the facet model's
	// jsonSerialize()), so merge it onto the blank instead of letting it replace every other
	// source's slot — the fields bind to all of them regardless of the source chosen.
	// "Show subterms of the context term" is posted as a flag; the server resolves the source ID.
	Object.assign( facet, blank, incoming, {
		source_value: Object.assign( blank.source_value, incoming.source_value || {} ),
		context_subterms: Number( incoming.context_source_facet ) > 0,
	} )

	modalTitle.value = source ? t( 'Edit facet' ) : t( 'Add new facet' )
	modalOpen.value = true
}

/**
 * Merge a saved facet back into the list, capture the (possibly newly created) form id, and
 * reflect it in the URL so a fresh form becomes editable/bookmarkable.
 *
 * @param {{ facet: Object, filter_form_id: number }} payload
 */
function onFacetSaved( { facet: saved, filter_form_id, context_problems } ) {
	serverState.filter_form.id = filter_form_id
	contextProblems.value = context_problems || {}
	serverState.facets[ saved.id ] = saved
	// The selected category's order follows the shared definitions: a new facet is appended.
	if ( categoryReady.value ) category.start()
	category.refresh()

	const url = new URL( location )
	url.searchParams.set( 'id', filter_form_id )
	history.pushState( {}, '', url )
}

/**
 * Delete a facet after a confirm prompt.
 *
 * @param {Object} target
 */
function deleteFacet( target ) {
	if ( ! confirm( t( 'Are you sure you want to delete this facet?' ) ) ) {
		return
	}
	performDeleteFacet( target )
}

function performDeleteFacet( target ) {
	error.value = ''
	busy.value = true
	api.post( {
		action: 'xfacets-filter-forms-delete-facet',
		_xfacets_nonce: props.config.nonce,
		facet_id: target.id,
	} ).then( ( res ) => {
		busy.value = false
		if ( failed( res ) ) {
			return
		}
		delete serverState.facets[ target.id ]
		contextProblems.value = res.data.context_problems || {}
		category.refresh()
	} )
}

function deleteFacetFromModal( target ) {
	if ( ! confirm( t( 'Are you sure you want to delete this facet?' ) ) ) {
		return
	}
	modalOpen.value = false
	performDeleteFacet( target )
}

/**
 * Save the form's own settings (name). If saving a new form assigns it an id, reload the page
 * with that id in the query string (matching the old behavior).
 */
function saveFilterForm() {
	error.value = ''
	busy.value = true
	api.post( {
		action: 'xfacets-edit-filter-form',
		_xfacets_nonce: props.config.nonce,
		filter_form: serverState.filter_form,
	} ).then( ( res ) => {
		busy.value = false
		if ( failed( res ) ) {
			return
		}
		if ( serverState.filter_form.id != res.data.filter_form.id ) {
			const params = new URLSearchParams( location.search )
			params.set( 'id', res.data.filter_form.id )
			window.location.search = params.toString()
			return
		}
		saved.value = true
		window.clearTimeout( savedTimer )
		savedTimer = window.setTimeout( () => {
			saved.value = false
		}, 1800 )
	} )
}

/**
 * Persist a new facet order (drag-and-drop). Updates local `order` fields then POSTs the id
 * sequence.
 *
 * The local order is applied optimistically, so a failure here leaves the table showing an
 * order the server never stored — say so rather than letting it silently revert on reload.
 *
 * @param {Array<number>} orderedIds
 */
function reorderFacets( orderedIds ) {
	error.value = ''
	orderedIds.forEach( ( id, index ) => {
		if ( serverState.facets[ id ] ) {
			serverState.facets[ id ].order = index
		}
	} )
	api.post( {
		action: 'xfacets_update_facets_order',
		_xfacets_nonce: props.config.order_nonce,
		form_id: String( serverState.filter_form.id ),
		facets_order: orderedIds,
	} ).then( failed )
}
</script>

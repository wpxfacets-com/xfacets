<template>
	<Card class="xkit-searchbar-card" :title="t( 'Semantic Search' )">
		<template #actions>
			<button type="button" class="xkit-btn xkit-btn--small" :disabled="busy" @click="refresh">
				{{ t( 'Refresh Semantic Search status' ) }}
			</button>
		</template>
		<div class="xfacets-semantic-search-toggle">
			<label>
				<input
					type="checkbox"
					:checked="state?.enabled === true"
					:disabled="busy || ( ! state?.enabled && state?.available_to_enable !== true )"
					aria-describedby="xfacets-semantic-search-description xfacets-semantic-search-status"
					@change="update"
				/>
				{{ t( 'Enable Semantic Search on this site' ) }}
			</label>
			<span
				v-if="state?.enabled === true && summaryBadge"
				class="xfacets-semantic-search-badge"
				aria-live="polite"
			>
				— {{ summaryBadge }}
			</span>
		</div>
		<p id="xfacets-semantic-search-description" class="description">
			{{ t( 'Use the managed AI service to prepare your product catalog and match submitted searches by meaning.' ) }}
		</p>
		<div
			v-if="state?.enabled === true && progressSummary && progressSummary.total > 0"
			class="xfacets-semantic-search-progress"
		>
			<div
				class="xkit-sync-progress__bar"
				role="progressbar"
				:aria-label="t( 'Semantic Search embeddings coverage' )"
				:aria-valuenow="progressSummary.percent"
				aria-valuemin="0"
				aria-valuemax="100"
			>
				<div class="xkit-sync-progress__bar-fill" :style="{ width: `${ progressSummary.percent }%` }"></div>
			</div>
			<p class="description">
				{{ progressDetail }}
			</p>
		</div>
		<p id="xfacets-semantic-search-status" role="status">{{ t( message ) }}</p>
		<p v-if="autoRefreshActive" class="description">
			{{ t( 'Status refreshes automatically every minute while this tab is open.' ) }}
		</p>
		<p v-if="failed" role="alert">{{ t( 'Semantic Search could not be updated.' ) }}</p>
		<button
			v-if="state?.withdrawal_pending"
			type="button"
			class="xkit-btn xkit-btn--small"
			:disabled="busy"
			@click="save( false )"
		>{{ t( 'Retry withdrawal' ) }}</button>
		<ul v-if="state?.coverage && Object.keys( state.coverage.languages ).length">
			<li v-for="( coverage, language ) in state.coverage.languages" :key="language">
				{{ languageRow( language, coverage ) }}
			</li>
		</ul>
	</Card>
</template>

<script setup>
import { computed, onUnmounted, ref, watch } from 'vue'
import Card from '@/components/admin/Card.vue'
import { postAction } from '@/api/admin-api'
import { languageProgress, overallProgress } from './semantic-search-progress'

const AUTO_REFRESH_MS = 60000

const props = defineProps( {
	active: { type: Boolean, required: true },
	config: { type: Object, required: true },
	ajaxUrl: { type: String, required: true },
	t: { type: Function, required: true },
} )

const state = ref( null )
const busy = ref( false )
const failed = ref( false )
let polling = false
let pollTimer = null
const transport = { ajax_url: props.ajaxUrl, nonce: props.config.nonce }
const states = {
	preparing: 'Catalog preparation is incomplete. Languages with ready coverage can use Semantic Search.',
	catalogue_ready: 'The catalog is ready for Semantic Search.',
	empty: 'The current catalog has no eligible products.',
	blocked: 'Catalog preparation is paused.',
}
const coverageLabels = {
	complete: 'Ready',
	not_proven: 'Coverage pending',
	empty: 'No eligible products',
	not_checked: 'Coverage unavailable',
}

const progressSummary = computed( () => overallProgress( state.value?.coverage ) )

const summaryBadge = computed( () => {
	const summary = progressSummary.value
	if ( summary && summary.total > 0 ) {
		const counts = `${ summary.covered.toLocaleString() } / ${ summary.total.toLocaleString() } (${ summary.percent }%)`
		if ( summary.updatingInBackground ) {
			return `${ props.t( 'Active' ) } · ${ counts } · ${ props.t( 'Updating in background' ) }`
		}
		if ( state.value?.coverage?.state === 'catalogue_ready' ) {
			return `${ props.t( 'Active' ) } · ${ counts }`
		}
		if ( state.value?.coverage?.state === 'preparing' ) {
			return `${ props.t( 'Preparing' ) } · ${ counts }`
		}
		return counts
	}
	if ( state.value?.coverage?.state === 'catalogue_ready' ) return props.t( 'Active' )
	if ( state.value?.coverage?.state === 'preparing' ) return props.t( 'Preparing' )
	return ''
} )

const progressDetail = computed( () => {
	const summary = progressSummary.value
	if ( ! summary ) return ''
	const template = summary.updatingInBackground
		? props.t( '{covered} / {total} products embedded ({percent}%). Hybrid search stays active while recent edits update in the background.' )
		: props.t( '{covered} / {total} products embedded ({percent}%).' )
	return template
		.replace( '{covered}', summary.covered.toLocaleString() )
		.replace( '{total}', summary.total.toLocaleString() )
		.replace( '{percent}', String( summary.percent ) )
} )

const autoRefreshActive = computed( () => props.active && state.value?.enabled === true )

const message = computed( () => {
	if ( busy.value ) return 'Checking Semantic Search status…'
	if ( state.value?.retry_exhausted ) return 'Semantic Search withdrawal needs attention.'
	if ( state.value?.withdrawal_pending ) return 'Semantic Search is off on this site. Withdrawal is pending.'
	if ( state.value?.enabled ) return states[ state.value.coverage?.state ] || 'Semantic Search status could not be verified.'
	if ( state.value?.available_to_enable === true ) return 'Semantic Search is off.'
	if ( state.value?.available_to_enable === false ) return 'Semantic Search is unavailable for this connection.'
	return 'Semantic Search eligibility could not be verified.'
} )

function languageRow( language, coverage ) {
	const label = props.t( coverageLabels[ coverage ] || coverage )
	const item = languageProgress( state.value?.coverage, language )
	if ( ! item || item.total === 0 ) {
		return `${ language } · ${ label }`
	}
	const base = `${ language } · ${ label } · ${ item.covered.toLocaleString() } / ${ item.total.toLocaleString() } (${ item.percent }%)`
	return item.updatingInBackground ? `${ base } · ${ props.t( 'Updating in background' ) }` : base
}

async function readStatus() {
	try {
		state.value = await postAction( transport, props.config.status_action )
	} catch {
		if ( state.value ) state.value = { ...state.value, available_to_enable: null, coverage: null }
	}
}

async function refresh() {
	if ( busy.value ) return
	busy.value = true
	try {
		await readStatus()
	} finally {
		busy.value = false
	}
}

async function pollStatus() {
	if ( busy.value || polling || ! autoRefreshActive.value ) return
	if ( typeof document !== 'undefined' && document.hidden ) return
	polling = true
	try {
		await readStatus()
	} finally {
		polling = false
	}
}

function stopPolling() {
	if ( pollTimer !== null ) {
		clearInterval( pollTimer )
		pollTimer = null
	}
}

function syncPolling() {
	stopPolling()
	if ( autoRefreshActive.value ) {
		pollTimer = setInterval( pollStatus, AUTO_REFRESH_MS )
	}
}

function update( event ) {
	const enabled = event.target.checked
	event.target.checked = state.value?.enabled === true
	return save( enabled )
}

async function save( enabled ) {
	if ( busy.value || ( enabled && state.value?.available_to_enable !== true ) ) return
	busy.value = true
	failed.value = false
	try {
		state.value = await postAction( transport, props.config.save_action, { enabled: enabled ? '1' : '0' } )
	} catch ( error ) {
		failed.value = true
		if ( error.data?.state ) state.value = error.data.state
	} finally {
		await readStatus()
		busy.value = false
	}
}

watch( () => props.active, ( active ) => { if ( active ) refresh() }, { immediate: true } )
watch( autoRefreshActive, syncPolling, { immediate: true } )
onUnmounted( stopPolling )
</script>

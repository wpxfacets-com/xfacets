<template>
	<Card
		class="xkit-zero-results"
		:title="t( 'Zero-result searches' )"
		:description="t( 'See the search terms that returned no products and prioritize catalog or relevance improvements.' )"
	>
		<template #actions>
			<template v-if="! isFreeMode">
				<div v-if="analytics.eligible" class="xkit-zero-results__actions">
					<span class="xkit-soon-badge">{{ analytics.retention_days }} {{ t( 'days retained' ) }}</span>
					<button
						v-if="analytics.eligible"
						type="button"
						class="xkit-btn xkit-btn--danger xkit-btn--small"
						:disabled="Boolean( lifecycleBusy )"
						@click="deleteNow"
					>{{ lifecycleBusy === 'delete' ? t( 'Deleting…' ) : t( 'Delete analytics data' ) }}</button>
				</div>
			</template>
		</template>
		<XkitMessage
			v-if="isFreeMode"
			tone="info"
			:title="t( 'Managed Elasticsearch required' )"
			:detail="t( 'Search Analytics is available with a Managed Elasticsearch subscription. Local WordPress filtering continues to work without a subscription.' )"
		/>
		<template v-else>
		<div
			v-if="analytics.enabled || ( analytics.report_eligible && ! analytics.data_from_main )"
			class="xkit-switch-row"
		>
			<div>
				<div class="xkit-switch-row__label">{{ t( 'Activate Search Analytics' ) }}</div>
				<div class="xkit-switch-row__description">{{ activationDescription }}</div>
			</div>
			<label class="xkit-switch">
				<input
					type="checkbox"
					:checked="analytics.enabled"
					:disabled="Boolean( lifecycleBusy ) || ( ! analytics.eligible && ! analytics.enabled )"
					:aria-label="t( 'Activate Search Analytics' )"
					@change="toggleCollection"
				/>
				<i aria-hidden="true"></i>
			</label>
		</div>
		<XkitMessage
			v-if="! analytics.report_eligible"
			tone="warning"
			:title="t( 'Search Analytics is unavailable' )"
			:detail="t( 'A valid managed environment assignment is required.' )"
		/>

		<XkitMessage
			v-else-if="analytics.analytics_supported === false"
			tone="info"
			:title="t( 'Search Analytics requires a dedicated server' )"
			:detail="t( 'Search Analytics is unavailable on the shared free-trial server. It becomes available after upgrading to a dedicated Elasticsearch server.' )"
		/>

		<XkitMessage
			v-else-if="analytics.data_from_main"
			tone="info"
			:title="t( 'Data from Main' )"
			:detail="t( 'This is a read-only view of Search Analytics collected by Main on the same managed server. Collection, setup, cleanup, and deletion remain controlled from Main.' )"
		/>

		<!--
			Main slot, but not DPA-eligible: report_eligible && !data_from_main already narrows this
			to Main (data_from_main is how a secondary slot reads Main's report), so the only
			remaining reason `eligible` can be false here is the subscription-level DPA gate — see
			get_bootstrap_state()'s $eligible derivation. Before that gate existed this branch was
			unreachable; it must stay above the plain "eligible && !enabled" message below so a
			required/outdated/unavailable DPA never silently falls through to no message at all.
		-->
		<XkitMessage
			v-else-if="! analytics.eligible && dpaMessage"
			:tone="dpaMessage.tone"
			:title="t( dpaMessage.title )"
			:detail="t( dpaMessage.detail )"
		>
			<template #action>
				<a class="xkit-btn xkit-btn--small" :href="dpaTabUrl" @click.prevent="emit( 'open-dpa' )">{{ t( 'Open DPA tab' ) }}</a>
			</template>
		</XkitMessage>

		<XkitMessage
			v-else-if="analytics.eligible && ! analytics.enabled"
			tone="info"
			:title="t( 'Search Analytics is off' )"
			:detail="t( 'No shopper searches are being collected. Enable collection only after reviewing the privacy and retention terms for your store.' )"
		>
			<p class="xkit-zero-results__legal">
				<a href="https://wpxfacets.com/terms/" target="_blank" rel="noopener noreferrer">{{ t( 'Terms of Service' ) }}</a>
				<span aria-hidden="true"> · </span>
				<a href="https://wpxfacets.com/privacy/" target="_blank" rel="noopener noreferrer">{{ t( 'Privacy Policy' ) }}</a>
			</p>
		</XkitMessage>

		<XkitMessage
			v-if="lifecycleNotice"
			:tone="lifecycleNotice.tone"
			:title="lifecycleNotice.title"
			:detail="lifecycleNotice.detail"
		/>

		<template v-if="canReadReport">
			<div class="xkit-zero-results__filters">
				<label class="xkit-field">
					<span>{{ t( 'Period' ) }}</span>
					<select v-model.number="filters.range_days" :disabled="loading" @change="refreshFromStart">
						<option v-for="days in config.ranges" :key="days" :value="days">{{ t( 'Last' ) }} {{ days }} {{ t( 'days' ) }}</option>
					</select>
				</label>
				<label class="xkit-field">
					<span>{{ t( 'Result type' ) }}</span>
					<select v-model="filters.view" :disabled="loading" @change="refreshFromStart">
						<option value="zero">{{ t( 'No results' ) }}</option>
						<option value="filtered-zero">{{ t( 'No results after filters' ) }}</option>
					</select>
				</label>
				<label class="xkit-field">
					<span>{{ t( 'Language' ) }}</span>
					<select v-model="filters.language" :disabled="loading" @change="refreshFromStart">
						<option value="all">{{ t( 'All languages' ) }}</option>
						<option v-for="language in analytics.languages" :key="language" :value="language">{{ language }}</option>
					</select>
				</label>
				<label class="xkit-field">
					<span>{{ t( 'Sort' ) }}</span>
					<select v-model="filters.sort" :disabled="loading" @change="refreshFromStart">
						<option value="searches_desc">{{ t( 'Most searches' ) }}</option>
						<option value="recent_desc">{{ t( 'Most recent' ) }}</option>
						<option value="query_asc">{{ t( 'Query A–Z' ) }}</option>
					</select>
				</label>
			</div>

			<XkitMessage v-if="error" tone="error" :title="error.title" :detail="error.detail">
				<template #action>
					<button type="button" class="xkit-btn xkit-btn--small" :disabled="loading" @click="loadReport">{{ t( 'Try again' ) }}</button>
				</template>
			</XkitMessage>

			<p v-if="loading && ! report" class="xkit-zero-results__loading">{{ t( 'Loading report…' ) }}</p>

			<template v-if="report">
				<div class="xkit-zero-results__metrics" aria-live="polite">
					<div><span>{{ t( 'Searches' ) }}</span><strong>{{ formatNumber( report.summary.searches ) }}</strong></div>
					<div><span>{{ t( 'Zero-result searches' ) }}</span><strong>{{ formatNumber( report.summary.zero_result_searches ) }}</strong></div>
					<div><span>{{ t( 'Zero-result rate' ) }}</span><strong>{{ formatRate( report.summary.zero_result_rate_bps ) }}</strong></div>
					<div><span>{{ t( 'Filtered zero-result searches' ) }}</span><strong>{{ formatNumber( report.summary.filtered_zero_result_searches ) }}</strong></div>
					<div><span>{{ t( 'Distinct queries' ) }}</span><strong>{{ formatNumber( report.summary.distinct_zero_queries ) }}</strong></div>
				</div>

				<XkitMessage
					tone="info"
					:title="t( 'A merchandising signal, not audited traffic' )"
					:detail="t( 'Search terms may accidentally contain personal data. XFacets rejects common sensitive patterns, retains accepted daily aggregates for 90 days, and never stores a visitor identifier with them.' )"
				/>

				<XkitMessage
					v-if="report.rows.length && synonymBlocker"
					tone="info"
					:title="t( 'Add synonym is not available here' )"
					:detail="synonymBlockerDetail"
				/>

				<XkitMessage v-if="shortcutNotice" tone="warning" :title="shortcutNotice.title" :detail="shortcutNotice.detail" />

				<div v-if="report.rows.length" class="xkit-zero-results__tablewrap">
					<table class="xkit-zero-results__table">
						<thead><tr>
							<th scope="col">{{ t( 'Query' ) }}</th>
							<th scope="col">{{ t( 'Language' ) }}</th>
							<th scope="col">{{ t( 'Searches' ) }}</th>
							<th scope="col">{{ t( 'Days seen' ) }}</th>
							<th scope="col">{{ t( 'Last seen' ) }}</th>
							<th v-if="showSynonymColumn" scope="col">{{ t( 'Synonym' ) }}</th>
						</tr></thead>
						<tbody>
							<tr v-for="( row, index ) in report.rows" :key="`${ row.language }:${ row.query }`">
								<td><strong :id="`xfacets-zero-query-${ index }`">{{ row.query }}</strong></td>
								<td><code>{{ row.language }}</code></td>
								<td>{{ formatNumber( row.searches ) }}</td>
								<td>{{ formatNumber( row.days_seen ) }}</td>
								<td>{{ row.last_seen }}</td>
								<td v-if="showSynonymColumn">
									<button
										v-if="rowShortcuts[ index ].available"
										type="button"
										class="xkit-btn xkit-btn--small"
										:aria-describedby="`xfacets-zero-query-${ index }`"
										@click="addSynonym( rowShortcuts[ index ] )"
									>{{ t( 'Add synonym' ) }}</button>
									<span v-else class="xkit-zero-results__unavailable">{{ rowUnavailableLabel( rowShortcuts[ index ].reason ) }}</span>
								</td>
							</tr>
						</tbody>
					</table>
				</div>

				<div v-else class="xkit-empty">
					<strong>{{ t( 'No zero-result searches in this period' ) }}</strong>
					{{ t( 'Try another period, language, or result type.' ) }}
				</div>

				<div class="xkit-zero-results__footer">
					<p>
						{{ t( 'Showing' ) }} <strong>{{ shownFrom }}–{{ shownTo }}</strong> {{ t( 'of' ) }}
						<strong>{{ formatNumber( report.pagination.available_items ) }}</strong>
						<span v-if="report.pagination.truncated"> {{ t( '(first 1,000 queries)' ) }}</span>
					</p>
					<label>
						<span>{{ t( 'Rows per page' ) }}</span>
						<select v-model.number="filters.per_page" :disabled="loading" @change="refreshFromStart">
							<option v-for="size in config.page_sizes" :key="size" :value="size">{{ size }}</option>
						</select>
					</label>
					<nav :aria-label="t( 'Zero-result report pagination' )">
						<button type="button" class="xkit-btn xkit-btn--small" :disabled="loading || filters.page <= 1" @click="goTo( filters.page - 1 )">{{ t( 'Previous' ) }}</button>
						<span>{{ t( 'Page' ) }} {{ filters.page }} {{ t( 'of' ) }} {{ Math.max( report.pagination.total_pages, 1 ) }}</span>
						<button type="button" class="xkit-btn xkit-btn--small" :disabled="loading || filters.page >= report.pagination.total_pages" @click="goTo( filters.page + 1 )">{{ t( 'Next' ) }}</button>
					</nav>
				</div>
			</template>
		</template>
		</template>
	</Card>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { postAction } from '@/api/admin-api'
import Card from '@/components/admin/Card.vue'
import XkitMessage from '@/components/admin/Message.vue'
import { dpaReason, featureNotice } from './dpa-status'
import { reportSynonymBlocker, rowSynonymShortcut } from './zero-result-synonym'

const props = defineProps( {
	initial: { type: Object, required: true },
	adminConfig: { type: Object, required: true },
	config: { type: Object, required: true },
	t: { type: Function, required: true },
	// `{ supported, languages }` of the Synonyms tab, and its handoff. Without the handoff the
	// report offers no synonym shortcut.
	synonyms: { type: Object, default: null },
	openSynonymEditor: { type: Function, default: null },
} )

const emit = defineEmits( [ 'open-dpa' ] )

const filters = reactive( {
	range_days: 30,
	view: 'zero',
	language: 'all',
	sort: 'searches_desc',
	page: 1,
	per_page: 25,
} )
const analytics = reactive( { ...props.initial } )
const report = ref( null )
const loading = ref( false )
const error = ref( null )
const lifecycleBusy = ref( '' )
const lifecycleNotice = ref( null )
const shortcutNotice = ref( null )

const isFreeMode = computed( () => props.adminConfig?.navigation?.plan === 'free' )
const shownFrom = computed( () => report.value?.rows?.length ? ( filters.page - 1 ) * filters.per_page + 1 : 0 )
const shownTo = computed( () => report.value?.rows?.length ? shownFrom.value + report.value.rows.length - 1 : 0 )
const canReadReport = computed( () => ! isFreeMode.value && analytics.analytics_supported !== false && !! analytics.report_eligible && ( !! analytics.data_from_main || ( !! analytics.eligible && !! analytics.enabled ) ) )
const activationDescription = computed( () => {
	if ( analytics.enabled ) return props.t( 'Eligible storefront searches are being collected for this store.' )
	if ( analytics.analytics_supported === false ) return props.t( 'Search Analytics is available on dedicated Elasticsearch servers after the free trial.' )
	if ( analytics.eligible ) return props.t( 'The agreement is accepted. Collection remains off until you activate it here.' )
	return props.t( 'Accept the current Data Processing Agreement before activating collection.' )
} )

// analytics.dpa is the server-derived {status, version, accept_url} object from
// get_bootstrap_state(). It may be absent before the control plane has ever been read, which
// reads as "unavailable". Acceptance itself lives in the DPA tab; this tab only says why it is
// not eligible and links there.
const dpaMessage = computed( () => {
	const reason = dpaReason( analytics.dpa?.status )
	return reason ? featureNotice( 'zero-results', reason ) : null
} )
const dpaTabUrl = computed( () => `${ props.adminConfig.urls?.elastic_server || '' }&tab=dpa` )

const synonymBlocker = computed( () => ( props.openSynonymEditor ? reportSynonymBlocker( analytics, props.synonyms ) : '' ) )
const showSynonymColumn = computed( () => !! props.openSynonymEditor && ! synonymBlocker.value )
const synonymBlockerDetail = computed( () => {
	if ( synonymBlocker.value === 'secondary' ) {
		return props.t( 'This report is read from Main, but synonym rules saved in this environment apply only to its own index slot. Add synonyms for these searches on Main.' )
	}
	if ( synonymBlocker.value === 'unsupported' ) return props.t( 'This server does not support managed synonyms.' )

	return props.t( 'No active catalogue language is available for synonym rules.' )
} )
const rowShortcuts = computed( () => ( report.value?.rows || [] ).map( ( row ) => rowSynonymShortcut( row, props.synonyms?.languages ) ) )

function rowUnavailableLabel( reason ) {
	return reason === 'language'
		? props.t( 'No matching catalogue language' )
		: props.t( 'Not a valid single synonym term' )
}

/** Hand a validated row to the Synonyms editor. The report itself — filters, page, rows — stays as it is. */
function addSynonym( shortcut ) {
	shortcutNotice.value = null
	const result = props.openSynonymEditor( { query: shortcut.query, language: shortcut.language.language } )
	if ( result === 'busy' ) {
		shortcutNotice.value = {
			title: props.t( 'The synonym editor is busy' ),
			detail: props.t( 'Finish or cancel the open synonym rule, or wait until Synonyms has finished updating, then try again. Nothing was replaced.' ),
		}
	} else if ( result !== 'opened' ) {
		shortcutNotice.value = {
			title: props.t( 'Could not open the synonym editor' ),
			detail: props.t( 'This search cannot be added in its catalogue language. Nothing was changed.' ),
		}
	}
}

function formatNumber( value ) {
	return new Intl.NumberFormat().format( value )
}

function formatRate( basisPoints ) {
	return `${ ( basisPoints / 100 ).toFixed( 2 ).replace( /\.00$/, '' ) }%`
}

async function loadReport() {
	if ( loading.value || ! canReadReport.value ) return
	loading.value = true
	error.value = null
	try {
		const data = await postAction( props.adminConfig, 'xfacets_search_analytics_report', { ...filters } )
		report.value = data.state === 'ready' ? data.report : null
	} catch ( requestError ) {
		const notPrepared = requestError?.data?.code === 'xfacets_gateway_analytics_not_prepared'
		error.value = {
			title: props.t( notPrepared ? 'The analytics index is not ready' : 'Could not load Search Analytics' ),
			detail: props.t( notPrepared ? 'Prepare Search Analytics before requesting a report.' : 'The report was not changed. Try again in a moment.' ),
		}
	} finally {
		loading.value = false
	}
}

async function runLifecycle( operation ) {
	if ( lifecycleBusy.value || ( operation !== 'disable' && ! analytics.eligible ) ) return
	if ( operation === 'enable' ) {
		const disclosure = props.t( 'Enable Search Analytics for this store? Eligible first-page storefront search terms and daily result-count aggregates will be stored in this site’s dedicated managed Elasticsearch service for up to 90 days. Search terms can contain personal data even though common sensitive patterns are rejected and no visitor identifier is stored. This does not share data with other stores. Continue only if you are authorized to enable it and your store has completed the required privacy notice and legal review.' )
		if ( ! window.confirm( disclosure ) ) return
	}
	lifecycleBusy.value = operation
	lifecycleNotice.value = null
	try {
		const payload = operation === 'enable' ? { confirmation: 'enable_search_analytics_v1' } : {}
		const data = await postAction( props.adminConfig, `xfacets_search_analytics_${ operation }`, payload )
		Object.assign( analytics, data.state )
		lifecycleNotice.value = { tone: 'success', title: data.message, detail: '' }
		if ( operation === 'disable' ) {
			report.value = null
			error.value = null
		} else if ( operation === 'enable' ) {
			await loadReport()
		} else if ( operation === 'delete' ) {
			report.value = null
			error.value = null
			if ( analytics.enabled ) await loadReport()
		}
	} catch ( requestError ) {
		lifecycleNotice.value = {
			tone: 'error',
			title: props.t( 'Could not update Search Analytics' ),
			detail: requestError?.message || props.t( 'No lifecycle state was changed. Try again.' ),
		}
	} finally {
		lifecycleBusy.value = ''
	}
}

async function toggleCollection( event ) {
	const shouldEnable = Boolean( event?.target?.checked )
	if ( event?.target ) event.target.checked = Boolean( analytics.enabled )
	await runLifecycle( shouldEnable ? 'enable' : 'disable' )
}

function deleteNow() {
	const detail = analytics.enabled
		? props.t( 'This permanently deletes the stored search aggregates. Collection remains enabled and empty storage is recreated.' )
		: props.t( 'This permanently deletes the stored search aggregates.' )
	if ( ! window.confirm( detail ) ) return

	lifecycleBusy.value = 'delete'
	lifecycleNotice.value = null
	postAction(
		props.adminConfig,
		'xfacets_search_analytics_delete',
		{ confirmation: 'delete_search_analytics' }
	).then( async ( data ) => {
		Object.assign( analytics, data.state )
		report.value = null
		error.value = null
		lifecycleNotice.value = { tone: 'success', title: data.message, detail: '' }
		if ( analytics.enabled ) await loadReport()
	} ).catch( ( requestError ) => {
		lifecycleNotice.value = {
			tone: 'error',
			title: props.t( 'Could not delete Search Analytics data' ),
			detail: requestError?.message || props.t( 'Deletion was not confirmed. Check the service state before retrying.' ),
		}
	} ).finally( () => {
		lifecycleBusy.value = ''
	} )
}

function refreshFromStart() {
	filters.page = 1
	loadReport()
}

function goTo( page ) {
	filters.page = page
	loadReport()
}

onMounted( () => {
	loadReport()
} )
</script>

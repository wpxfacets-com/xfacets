<template>
	<AppBar active="sync" :urls="config.urls" :version="config.version" :plan="config.navigation?.plan || 'free'" :t="t" />
	<main class="xkit-app xkit-app--narrow xkit-sync">
		<PageHeader :eyebrow="t( 'Elasticsearch' )" :title="t( 'Products index' )">
			<template #meta>
				<div class="xkit-pagehead__meta">
					{{ t( 'Keep the search index in sync with your catalog.' ) }}
					<template v-if="! isFreeMode">
						{{ t( 'Last full re-index:' ) }} <strong>{{ pageState.last_indexed }}</strong>
					</template>
				</div>
			</template>
		</PageHeader>

		<div v-if="isFreeMode" class="xkit-card">
			<div class="xkit-card__body xkit-sync__disconnected">
				<XkitMessage
					tone="info"
					:title="t( 'No indexing needed in Free mode' )"
					:detail="t( 'Local WordPress filtering queries your WooCommerce products directly. Connect a Managed Elasticsearch plan if you want a dedicated search index.' )"
				>
					<template #action>
						<a class="xkit-btn xkit-btn--small" :href="config.urls.license">{{ t( 'Go to License' ) }}</a>
						<a class="xkit-btn xkit-btn--ghost xkit-btn--small" :href="config.urls?.pricing || 'https://www.wpxfacets.com/managed-elasticsearch/'" target="_blank" rel="noopener noreferrer">{{ t( 'View Managed Elasticsearch plans' ) }}</a>
					</template>
				</XkitMessage>
			</div>
		</div>

		<!--
			`connected` is null until the async check answers. Treating that as "not
			connected" would hide the re-index button on a healthy server for as long as
			the check takes.
		-->
		<div v-else-if="connectionUnknown" class="xkit-card">
			<div class="xkit-card__body xkit-sync__disconnected">
				<XkitMessage tone="info" :title="t( 'Checking the Elastic Server connection…' )" />
			</div>
		</div>

		<div v-else-if="! pageState.es.connected" class="xkit-card">
			<div class="xkit-card__body xkit-sync__disconnected">
				<XkitMessage tone="warning" :title="t( 'Elastic Server is not connected' )" :detail="t( 'Connect the server before starting a product re-index.' )">
					<template #action>
						<button type="button" class="xkit-btn xkit-btn--small" :disabled="checkingConnection" @click="checkConnection( true )">
							{{ checkingConnection ? t( 'Checking…' ) : t( 'Recheck status' ) }}
						</button>
						<a class="xkit-btn xkit-btn--small" :href="config.urls.connection">{{ t( 'Open Elastic Server settings' ) }}</a>
					</template>
				</XkitMessage>
				<p v-if="pageState.es.message">{{ pageState.es.message }}</p>
			</div>
		</div>

		<template v-else>
			<div class="xkit-card">
				<div class="xkit-card__body xkit-sync__card-body">
					<div class="xkit-sync__connection"><span class="xkit-sync__connection-dot"></span>{{ t( 'Managed gateway connected' ) }}<span class="xkit-live">{{ t( 'LIVE' ) }}</span></div>

					<div v-if="! state.running" class="xkit-sync__idle">
						<XkitMessage
							v-if="completionVisible"
							tone="success"
							:title="t( 'Re-index complete' )"
							:detail="total === 0 ? t( 'No products were found to index.' ) : `${ state.totals.synced } ${ t( 'products' ) }, ${ state.totals.failed } ${ t( 'Failed' ).toLowerCase() }.`"
						>
							<template #action><button type="button" class="xkit-sync__dismiss" :aria-label="t( 'Dismiss' )" @click="completionVisible = false">×</button></template>
						</XkitMessage>
						<div class="xkit-sync-stats">
							<SyncStat :value="state.totals.synced" :label="t( 'Newly indexed products' )" tone="good" />
							<SyncStat :value="state.totals.failed" :label="t( 'Failed products' )" :tone="state.totals.failed ? 'bad' : ''" />
							<SyncStat :value="indexedItemsLabel" :label="t( 'Items on Elastic Server' )" />
							<SyncStat :value="`${ state.totals.synced }/${ pageState.total_items }`" :label="t( 'Total indexed items' )" />
							<SyncStat :value="maxAllowedItemsLabel" :label="t( 'Max allowed sync items' )" />
						</div>
					</div>

					<div v-else class="xkit-sync__running">
						<div class="xkit-sync-progress">
							<span class="xkit-sync-progress__spinner"></span>
							<div class="xkit-sync-progress__text">
								{{ t( 'Indexing products…' ) }}
								<div class="xkit-sync-progress__detail">{{ batchMessage }}</div>
							</div>
							<span class="xkit-sync-progress__percent">{{ progress }}%</span>
						</div>
						<div class="xkit-sync-progress__bar"><div class="xkit-sync-progress__bar-fill" :style="{ width: `${ progress }%` }"></div></div>
						<div class="xkit-sync-progress__meta">
							<span>{{ processed }} / {{ total }} {{ t( 'products' ) }}</span>
							<span>{{ eta ? `${ eta } ${ t( 'remaining' ) }` : t( 'estimating…' ) }}</span>
						</div>
						<div v-if="allLogs.length" class="xkit-sync-log" aria-live="polite">
							<div v-for="( line, index ) in allLogs" :key="index" :class="{ 'is-error': line.error }">{{ line.text }}</div>
						</div>
					</div>
					<XkitMessage
						v-if="pageState.semantic_search_enabled"
						tone="info"
						:title="t( 'Semantic Search is enabled' )"
						:detail="t( 'Full Re-index reuses cached embeddings for unchanged products. New or modified products are generated in the background while search stays lexical until the new index reaches full coverage.' )"
					>
						<template #action>
							<a v-if="config.urls.search_bar" class="xkit-btn xkit-btn--small" :href="config.urls.search_bar">{{ t( 'View Semantic Search progress' ) }}</a>
						</template>
					</XkitMessage>
					<XkitMessage v-if="error" tone="error" :title="error" />
				</div>
			</div>

			<div class="xkit-sync__actions">
				<button v-if="! state.running" type="button" class="xkit-btn xkit-btn--primary" :disabled="busy" @click="confirmStart">{{ t( 'Full Re-index' ) }}</button>
				<button v-else type="button" class="xkit-btn xkit-btn--danger" @click="stop">{{ t( 'Stop Indexing' ) }}</button>
			</div>
		</template>
	</main>
</template>

<script setup>
import { computed, defineComponent, h, onMounted, reactive, ref } from 'vue'
import AppBar from '@/components/admin/AppBar.vue'
import PageHeader from '@/components/admin/PageHeader.vue'
import XkitMessage from '@/components/admin/Message.vue'
import { useSyncRunner } from '@/composables/useSyncRunner'
import { postAction } from '@/api/admin-api'

const props = defineProps( {
	state: { type: Object, required: true },
	config: { type: Object, required: true },
} )
const pageState = reactive( JSON.parse( JSON.stringify( props.state ) ) )
const indexedItems = ref( pageState.indexed_items )

const checkingConnection = ref( false )
const isFreeMode = computed( () => props.config.navigation?.plan === 'free' )
const connectionUnknown = computed( () => pageState.es.connected === null )

/**
 * Ask the server for its connection status and index counts.
 *
 * Shares the settings screen's endpoint, so both pages read one cached verdict
 * instead of each running its own probe. PHP no longer checks while rendering: an
 * unreachable host held the page for the connection timeout plus a second, uncached
 * `_count` request.
 *
 * @param {boolean} force Bypass the cached verdict and re-probe now.
 */
async function checkConnection( force = false ) {
	if ( checkingConnection.value ) {
		return
	}

	checkingConnection.value = true

	try {
		const data = await postAction( props.config, 'xfacets_check_es_status', force ? { force: '1' } : {} )

		pageState.es.connected = data.status.state === 'connected'
		pageState.es.message = data.status.message || ''

		if ( data.index ) {
			pageState.total_items = data.index.total_items
			indexedItems.value = data.index.indexed_items
		}
	} catch ( e ) {
		// The check itself failed — say so rather than silently implying the server is
		// down, which would send you debugging the wrong thing.
		pageState.es.connected = false
		pageState.es.message = e?.message || ''
	} finally {
		checkingConnection.value = false
	}
}

/**
 * Refresh the cached subscription entitlement without delaying the initial page render.
 * The locally stored value remains visible if the remote request fails.
 */
async function refreshIndexEntitlement() {
	try {
		const data = await postAction( props.config, 'xfacets_get_index_entitlement' )

		if ( data.max_indexed_products !== undefined ) {
			pageState.max_indexed_products = data.max_indexed_products
		}
	} catch ( e ) {
		// This is supplemental account data. Keep the last-known-good value and let
		// connection/indexing errors retain their dedicated, actionable banners.
	}
}

onMounted( () => {
	if ( isFreeMode.value ) {
		return
	}

	refreshIndexEntitlement()

	// Always ask, not just when the connection state is unknown.
	//
	// This is the only thing that fills in "Items on Elastic Server" — PHP deliberately renders
	// it as null so an unreachable host cannot block the page. Guarding the call on
	// `connectionUnknown` meant that once a connection verdict had been cached, the count was
	// never fetched at all: finish a re-index from the global status bar on another screen, come
	// back to Sync, and the stat sat at "—" even though the index was full.
	//
	// The cost is one `_count` request. The connection probe itself still comes from the server's
	// cached verdict unless `force` is passed, so this does not reintroduce the timeout this
	// screen was restructured to avoid.
	checkConnection()
} )

// The count comes from Elasticsearch, so it is null until the check answers, and
// stays null if `_count` failed. Rendering a bare null would read as a blank stat.
const indexedItemsLabel = computed( () =>
	indexedItems.value === null || indexedItems.value === undefined ? '—' : indexedItems.value
)
const maxAllowedItemsLabel = computed( () => {
	const limit = pageState.max_indexed_products

	if ( limit === null || limit === undefined ) {
		return '—'
	}

	return Number( limit ) > 0 ? Number( limit ).toLocaleString() : t( 'Unlimited' )
} )
const runner = useSyncRunner( pageState.sync, props.config, {
	onResult( data ) {
		if ( data.indexed_items !== undefined ) {
			indexedItems.value = data.indexed_items
		}
		if ( data.current_sync?.max_indexed_products !== undefined ) {
			pageState.max_indexed_products = data.current_sync.max_indexed_products
		}
	},
} )
const { state, logs, error, busy, completionVisible, total, processed, progress, eta, start, stop } = runner

function t( key ) {
	return props.config.i18n?.[ key ] || key
}

const batchMessage = computed( () => t( 'Do not close wp-admin — indexing runs in batches of %s.' ).replace( '%s', state.limit || props.config.batch_size ) )
const allLogs = computed( () => [
	...logs.value.map( text => ( { text, error: false } ) ),
	...( state.totals?.errors || [] ).map( text => ( { text, error: true } ) ),
] )

function confirmStart() {
	const prompt = pageState.semantic_search_enabled
		? t( 'Are you sure you want to rebuild the products index? Filtering may be incomplete until indexing finishes. With Semantic Search enabled, cached embeddings are reused for unchanged products and new or modified products are generated in the background while search temporarily uses lexical mode.' )
		: t( 'Are you sure you want to rebuild the products index? Filtering may be incomplete until indexing finishes.' )
	if ( window.confirm( prompt ) ) {
		start()
	}
}

const SyncStat = defineComponent( {
	props: { value: { required: true }, label: { type: String, required: true }, tone: { type: String, default: '' } },
	setup( statProps ) {
		return () => h( 'div', { class: 'xkit-sync-stat' }, [
			h( 'div', { class: [ 'xkit-sync-stat__value', statProps.tone ? `xkit-sync-stat__value--${ statProps.tone }` : '' ] }, String( statProps.value ) ),
			h( 'div', { class: 'xkit-sync-stat__label' }, statProps.label ),
		] )
	},
} )
</script>

<template>
	<Card
		class="xkit-dpa"
		:title="t( 'Data Processing Agreement' )"
		:description="t( 'The agreement for the optional managed analytics of this subscription. Each version states which analytics features it covers.' )"
	>
		<template #actions>
			<div class="xkit-dpa__actions">
				<a
					v-if="acceptUrl && 'accepted_current' !== status"
					class="xkit-btn xkit-btn--primary xkit-btn--small"
					:href="acceptUrl"
					target="_blank"
					rel="noopener noreferrer"
					@click="beginReview"
				>{{ t( 'Review and accept' ) }}</a>
				<a
					v-else-if="acceptUrl"
					class="xkit-btn xkit-btn--small"
					:href="acceptUrl"
					target="_blank"
					rel="noopener noreferrer"
				>{{ t( 'View agreement' ) }}</a>
				<button type="button" class="xkit-btn xkit-btn--small" :disabled="refreshing" @click="refresh">
					{{ refreshing ? t( 'Checking…' ) : t( 'Check status' ) }}
				</button>
			</div>
		</template>

		<XkitMessage :tone="summary.tone" :title="t( summary.title )" :detail="t( summary.detail )" />

		<XkitMessage
			v-if="refreshError"
			tone="error"
			:title="t( 'Could not check the agreement status' )"
			:detail="t( 'The last known status is shown. Product search and indexing are not affected.' )"
		/>

		<dl class="xkit-dpa__facts" aria-live="polite">
			<div>
				<dt>{{ t( 'Status' ) }}</dt>
				<dd>{{ t( statusLabel ) }}</dd>
			</div>
			<div>
				<dt>{{ t( 'Current version' ) }}</dt>
				<dd><code v-if="version">{{ version }}</code><template v-else>{{ t( 'Unknown' ) }}</template></dd>
			</div>
			<div>
				<dt>{{ t( 'Last checked' ) }}</dt>
				<dd>{{ dpa.checked_at_gmt ? formatTime( dpa.checked_at_gmt ) : t( 'Never' ) }}</dd>
			</div>
			<div>
				<dt>{{ t( 'This site' ) }}</dt>
				<dd>{{ t( environmentLabel ) }}</dd>
			</div>
		</dl>

		<p v-if="acceptUrl && 'accepted_current' !== status" class="xkit-dpa__hint">
			{{ t( 'The agreement opens on wpxfacets.com in a new tab. This page checks the status again when you return.' ) }}
		</p>

		<XkitMessage
			v-if="'secondary' === dpa.environment"
			tone="info"
			:detail="t( 'Collection runs only on the Main environment. This secondary environment never collects shopper data.' )"
		/>

		<h3>{{ t( 'What acceptance does' ) }}</h3>
		<ul class="xkit-dpa__list">
			<li>{{ t( 'It makes the analytics features covered by the accepted version eligible on the Main environment of this subscription. The agreement text lists which features that version covers.' ) }}</li>
			<li>{{ t( 'It does not turn on collection. An administrator activates each feature separately on Main.' ) }}</li>
			<li>{{ t( 'Product search, filtering and category order never depend on this agreement.' ) }}</li>
		</ul>
	</Card>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { postAction } from '@/api/admin-api'
import Card from '@/components/admin/Card.vue'
import XkitMessage from '@/components/admin/Message.vue'
import { dpaSummary, knownVersion } from './dpa-status'

const props = defineProps( {
	dpa: { type: Object, required: true },
	adminConfig: { type: Object, required: true },
	t: { type: Function, required: true },
} )

// The parent owns the shared server-derived state; this tab only asks the server to re-read it.
const emit = defineEmits( [ 'refreshed' ] )

const refreshing = ref( false )
const refreshError = ref( false )
const awaitingReview = ref( false )

const status = computed( () => props.dpa.dpa?.status || null )
const acceptUrl = computed( () => props.dpa.dpa?.accept_url || '' )
const summary = computed( () => dpaSummary( status.value ) )
const version = computed( () => knownVersion( props.dpa.dpa ) )
const statusLabel = computed( () => ( {
	accepted_current: 'Accepted',
	dpa_required: 'Not accepted',
	accepted_outdated: 'Newer version available',
} )[ status.value ] || 'Unavailable' )
const environmentLabel = computed( () => ( {
	main: 'Main environment',
	secondary: 'Secondary environment',
} )[ props.dpa.environment ] || 'Not connected to a managed environment' )

function formatTime( iso ) {
	const date = new Date( iso )
	return Number.isNaN( date.getTime() ) ? iso : date.toLocaleString()
}

function beginReview() {
	awaitingReview.value = true
}

async function refresh() {
	if ( refreshing.value ) return
	refreshing.value = true
	refreshError.value = false
	try {
		const data = await postAction( props.adminConfig, 'xfacets_dpa_refresh' )
		emit( 'refreshed', data )
		if ( 'accepted_current' === data.state?.dpa?.status ) awaitingReview.value = false
	} catch ( error ) {
		refreshError.value = true
		// A failed read keeps the last validated status; the server still reports when it was read.
		if ( error?.data?.state ) emit( 'refreshed', { state: error.data.state } )
	} finally {
		refreshing.value = false
	}
}

function refreshAfterReview() {
	if ( awaitingReview.value && 'visible' === document.visibilityState ) refresh()
}

onMounted( () => {
	window.addEventListener( 'focus', refreshAfterReview )
	document.addEventListener( 'visibilitychange', refreshAfterReview )
} )

onBeforeUnmount( () => {
	window.removeEventListener( 'focus', refreshAfterReview )
	document.removeEventListener( 'visibilitychange', refreshAfterReview )
} )
</script>

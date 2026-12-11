<template>
	<AppBar
		active="elastic-server"
		:urls="config.urls"
		:version="config.version"
		:plan="config.navigation?.plan || 'free'"
		:t="t"
	/>

	<main class="xkit-app xkit-app--narrow">
		<PageHeader
			:eyebrow="t( 'Elasticsearch' )"
			:title="t( 'Elastic Server' )"
			:meta="t( 'Configure what is searchable and how Elasticsearch analyzes queries.' )"
		/>

		<!-- The Connection tab shows the same status in full, with its own recheck. -->
		<XkitMessage
			v-if="isFreeMode || activeTab !== 'connection'"
			:tone="connectionBanner.tone"
			:title="connectionBanner.title"
			:detail="connectionBanner.detail"
		>
			<template #action>
				<template v-if="isFreeMode">
					<a class="xkit-btn xkit-btn--small" :href="config.urls.license">{{ t( 'Go to License' ) }}</a>
					<a class="xkit-btn xkit-btn--ghost xkit-btn--small" :href="config.urls?.pricing || 'https://www.wpxfacets.com/#pricing'" target="_blank" rel="noopener noreferrer">{{ t( 'Read more about benefits' ) }}</a>
				</template>
				<span v-else-if="connection.state === 'connected'" class="xkit-live">LIVE</span>
				<button
					v-else-if="connection.state !== 'missing'"
					type="button"
					class="xkit-btn xkit-btn--small"
					:disabled="checkingConnection"
					@click="checkConnection( true )"
				>
					{{ checkingConnection ? t( 'Checking…' ) : t( 'Recheck status' ) }}
				</button>
				<button v-else type="button" class="xkit-btn xkit-btn--small" @click="setTab( 'connection' )">{{ t( 'Open connection settings' ) }}</button>
			</template>
		</XkitMessage>

		<Tabs
			:model-value="activeTab"
			:tabs="translatedTabs"
			:aria-label="t( 'Elastic Server' )"
			id-prefix="xfacets-es"
			@update:model-value="setTab"
		/>

		<TabPanel name="synonyms" :active="activeTab" id-prefix="xfacets-es">
			<SynonymsTab ref="synonymsTab" :initial="state.synonyms" :config="config" :t="t" />
		</TabPanel>

		<TabPanel name="analyzer" :active="activeTab" id-prefix="xfacets-es">
			<AnalyzerTab :t="t" />
		</TabPanel>

		<TabPanel name="search-bar" :active="activeTab" id-prefix="xfacets-es">
			<SemanticSearchSettings
				v-if="config.semantic_search && ! isFreeMode"
				:active="activeTab === 'search-bar'"
				:config="config.semantic_search"
				:ajax-url="config.ajax_url"
				:t="t"
			/>
			<SearchBarTab
				:initial="state.search_bar"
				:admin-config="config"
				:config="config.search_bar"
				:initial-updated-at="state.updated_at"
				:t="t"
			/>
		</TabPanel>

		<TabPanel v-if="! isFreeMode" name="zero-results" :active="activeTab" id-prefix="xfacets-es">
			<ZeroResultsTab
				:key="`zero-results-${ dpaRevision }`"
				:initial="shared.analytics"
				:admin-config="config"
				:config="config.analytics"
				:t="t"
				:synonyms="synonymShortcut"
				:open-synonym-editor="addSynonymFromReport"
				@open-dpa="setTab( 'dpa' )"
			/>
		</TabPanel>

		<TabPanel v-if="! isFreeMode" name="dpa" :active="activeTab" id-prefix="xfacets-es">
			<DpaTab :dpa="shared.dpa" :admin-config="config" :t="t" @refreshed="applyDpaRefresh" />
		</TabPanel>

		<TabPanel name="connection" :active="activeTab" id-prefix="xfacets-es">
			<!-- A native POST of the batch size only (`settings_section=connection`): General and the
			     license are saved on Settings and are not part of this form. -->
			<form id="xfacets-connection-form" method="post" :action="config.urls.connection">
				<input type="hidden" name="action" value="xfacets-save-settings" />
				<input type="hidden" name="settings_section" value="connection" />
				<input type="hidden" name="_xfacets_nonce" :value="config.settings_nonce" />
				<ConnectionTab
					:es="es"
					:config="config"
					:t="t"
					:elastic-available="connection.state === 'connected'"
					:checking-connection="checkingConnection"
					@check-connection="checkConnection"
					@test-connection="testConnection"
				/>
			</form>
		</TabPanel>
	</main>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import AppBar from '@/components/admin/AppBar.vue'
import PageHeader from '@/components/admin/PageHeader.vue'
import TabPanel from '@/components/admin/TabPanel.vue'
import Tabs from '@/components/admin/Tabs.vue'
import XkitMessage from '@/components/admin/Message.vue'
import AnalyzerTab from '@/apps/admin/elastic-server/AnalyzerTab.vue'
import ConnectionTab from '@/apps/admin/elastic-server/ConnectionTab.vue'
import DpaTab from '@/apps/admin/elastic-server/DpaTab.vue'
import SearchBarTab from '@/apps/admin/elastic-server/SearchBarTab.vue'
import SemanticSearchSettings from '@/apps/admin/elastic-server/SemanticSearchSettings.vue'
import SynonymsTab from '@/apps/admin/elastic-server/SynonymsTab.vue'
import ZeroResultsTab from '@/apps/admin/elastic-server/ZeroResultsTab.vue'
import { postAction } from '@/api/admin-api'

const props = defineProps( {
	state: { type: Object, required: true },
	config: { type: Object, required: true },
} )

// The former Fields tab is the Search fields section of Search Bar; `tab=fields` resolves there.
// Connection is the managed connection that used to be the Elastic Server tab of Settings; it is
// opened by name only, so the default stays Search Bar.
const isFreeMode = computed( () => props.config.navigation?.plan === 'free' )
const allowedTabs = computed( () => isFreeMode.value
	? [ 'search-bar', 'synonyms', 'analyzer', 'connection' ]
	: [ 'search-bar', 'synonyms', 'analyzer', 'zero-results', 'dpa', 'connection' ] )
const activeTab = ref( allowedTabs.value.includes( props.state.active_tab ) ? props.state.active_tab : 'search-bar' )
const connection = reactive( { ...( props.state.connection || { state: 'checking' } ) } )
// The Connection tab's own state; its status is the page's one connection status.
const es = reactive( { ...( props.state.es || {} ), status: connection } )
const checkingConnection = ref( false )
const tabs = [
	{ id: 'search-bar', label: 'Search Bar' },
	{ id: 'synonyms', label: 'Synonyms' },
	{ id: 'analyzer', label: 'Analyzer' },
	{ id: 'zero-results', label: 'Zero Results' },
	{ id: 'dpa', label: 'DPA' },
	{ id: 'connection', label: 'Connection' },
]
const translatedTabs = computed( () => tabs
	.filter( ( tab ) => allowedTabs.value.includes( tab.id ) )
	.map( ( tab ) => ( { ...tab, label: t( tab.label ) } ) ) )

// Zero Results → Synonyms. Both panels stay mounted, so the report keeps its filters and page and
// the editor opens on the Synonyms tab's own state.
const synonymsTab = ref( null )
const synonymShortcut = {
	supported: !! props.state.synonyms?.supported,
	languages: props.state.synonyms?.languages || [],
}

function addSynonymFromReport( request ) {
	const result = synonymsTab.value?.openFromReport( request ) || 'unavailable'
	if ( result === 'opened' ) {
		setTab( 'synonyms' )
		// The editor returns focus to whatever had it when it opened; the report row is now hidden.
		document.getElementById( 'xfacets-es-tab-synonyms' )?.focus()
	}

	return result
}

// One server-derived DPA status shared by the DPA and Zero Results tabs. A refresh replaces both
// from the same authenticated read; the analytics tab remounts only when its state actually
// changed, so an unchanged check never resets a report the merchant is reading.
const shared = reactive( {
	dpa: { ...( props.state.dpa || {} ) },
	analytics: { ...( props.state.analytics || {} ) },
} )
const dpaRevision = ref( 0 )

function applyDpaRefresh( data ) {
	if ( data?.state ) Object.assign( shared.dpa, data.state )
	if ( ! data?.analytics ) return

	if ( JSON.stringify( shared.analytics ) === JSON.stringify( data.analytics ) ) return
	shared.analytics = { ...data.analytics }
	dpaRevision.value++
}

function t( key ) {
	return props.config.i18n?.[ key ] || key
}

function setTab( tab ) {
	activeTab.value = allowedTabs.value.includes( tab ) ? tab : 'search-bar'
	const url = new URL( window.location.href )
	url.searchParams.set( 'tab', activeTab.value )
	window.history.replaceState( {}, '', url )
}

const connectionBanner = computed( () => {
	if ( isFreeMode.value ) {
		return {
			tone: 'info',
			title: t( 'Managed Elasticsearch is optional' ),
			detail: t( 'Your store is currently using free local WordPress filtering. Add a Managed Elasticsearch subscription to unlock Search Bar suggestions, synonyms, zero-result analytics, and Semantic Search.' ),
		}
	}

	if ( connection.state === 'connected' ) {
		return {
			tone: 'success',
			title: t( 'Elastic Server connected' ),
			detail: t( 'The current credentials were verified successfully.' ),
		}
	}

	if ( connection.state === 'checking' ) {
		return {
			tone: 'info',
			title: t( 'Checking the Elastic Server connection…' ),
			detail: '',
		}
	}

	if ( connection.state === 'missing' ) {
		return {
			tone: 'warning',
			title: t( 'Elastic Server connection required' ),
			detail: t( 'Select a managed environment on the Connection tab.' ),
		}
	}

	return {
		tone: 'error',
		title: t( 'Elastic Server is currently unavailable' ),
		detail: t( 'You can continue editing local settings. Operations that contact Elasticsearch remain unavailable.' ),
	}
} )

async function checkConnection( force = false ) {
	if ( checkingConnection.value ) {
		return
	}

	checkingConnection.value = true
	try {
		const data = await postAction( props.config, 'xfacets_check_es_status', force ? { force: '1' } : {} )
		Object.assign( connection, data.status )
	} catch ( error ) {
		Object.assign( connection, {
			state: 'check_failed',
			code: '',
			message: error?.message || '',
		} )
	} finally {
		checkingConnection.value = false
	}
}

function testConnection() {
	setTab( 'connection' )
	checkConnection( true )
}

onMounted( () => {
	// Rewrite a bookmarked obsolete tab (for example `tab=fields`) to the tab actually shown.
	if ( new URL( window.location.href ).searchParams.get( 'tab' ) !== activeTab.value ) {
		setTab( activeTab.value )
	}
	if ( ! isFreeMode.value && connection.state === 'checking' ) {
		checkConnection()
	}
} )
</script>

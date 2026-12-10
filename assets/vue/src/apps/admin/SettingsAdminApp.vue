<template>
	<AppBar active="settings" :urls="config.urls" :version="config.version" :plan="config.navigation?.plan || 'free'" :t="t" />

	<main class="xkit-app xkit-app--narrow">
		<PageHeader
			:eyebrow="t( 'Configuration' )"
			:title="t( 'Settings' )"
			:meta="t( 'Filtering behavior and license.' )"
		>
			<template #actions><button type="submit" class="xkit-btn xkit-btn--primary">{{ t( 'Save Changes' ) }}</button></template>
		</PageHeader>

		<!-- This form saves General and License only; the connection is saved on Elastic Server. -->
		<input type="hidden" name="settings_section" value="settings" />
		<input type="hidden" name="tab" :value="activeTab" />

		<Tabs
			:model-value="activeTab"
			:tabs="translatedTabs"
			:aria-label="t( 'Settings' )"
			id-prefix="xfacets"
			@update:model-value="setTab"
		/>

		<FreePlanBanner
			v-if="isFreeMode && activeTab === 'general'"
			:urls="config.urls"
			:t="t"
			inline-license-tab
			@activate="setTab( 'license' )"
		/>

		<TabPanel name="general" :active="activeTab" id-prefix="xfacets">
			<GeneralTab
				:general="form.general"
				:config="config"
				:t="t"
				:elastic-available="elasticAvailable"
				:elastic-status="form.es.status"
				:checking-connection="checkingConnection"
				@check-connection="checkConnection"
			/>
		</TabPanel>

		<TabPanel name="license" :active="activeTab" id-prefix="xfacets">
			<LicenseTab
				:license="form.license"
				:config="config"
				:t="t"
				@select-tab="setTab"
			/>
		</TabPanel>
	</main>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import AppBar from '@/components/admin/AppBar.vue'
import FreePlanBanner from '@/components/admin/FreePlanBanner.vue'
import PageHeader from '@/components/admin/PageHeader.vue'
import TabPanel from '@/components/admin/TabPanel.vue'
import Tabs from '@/components/admin/Tabs.vue'
import GeneralTab from '@/apps/admin/settings/GeneralTab.vue'
import LicenseTab from '@/apps/admin/settings/LicenseTab.vue'
import { postAction } from '@/api/admin-api'

const props = defineProps( {
	state: { type: Object, required: true },
	config: { type: Object, required: true },
} )

const form = reactive( JSON.parse( JSON.stringify( props.state ) ) )
// The connection moved to Elastic Server and Popular Facets to Filter forms; their old links are
// redirected server-side (XFacets_Admin_Navigation::legacy_redirect_url()).
const activeTab = ref( [ 'general', 'license' ].includes( form.active_tab ) ? form.active_tab : 'general' )
const checkingConnection = ref( false )
const tabs = [
	{ id: 'general', label: 'General' },
	{ id: 'license', label: 'License' },
]
const translatedTabs = computed( () => tabs.map( ( tab ) => ( { ...tab, label: t( tab.label ) } ) ) )
const isFreeMode = computed( () => props.config.navigation?.plan === 'free' )
const elasticAvailable = computed( () => ! isFreeMode.value && form.es.status.state === 'connected' )

function t( key ) {
	return props.config.i18n?.[ key ] || key
}

function setTab( tab ) {
	activeTab.value = tab
	const url = new URL( window.location.href )
	url.searchParams.set( 'tab', tab )
	window.history.replaceState( {}, '', url )
}

async function checkConnection( force = false ) {
	if ( checkingConnection.value ) {
		return
	}

	checkingConnection.value = true
	try {
		const data = await postAction( props.config, 'xfacets_check_es_status', force ? { force: '1' } : {} )
		form.es.status = data.status
		if ( data.index ) {
			Object.assign( form.general.product, data.index )
		}
	} catch ( error ) {
		form.es.status = {
			state: 'check_failed',
			code: '',
			message: error?.message || '',
		}
	} finally {
		checkingConnection.value = false
	}
}

onMounted( () => {
	if ( ! isFreeMode.value && form.es.status?.state === 'checking' ) {
		checkConnection()
	}
} )
</script>

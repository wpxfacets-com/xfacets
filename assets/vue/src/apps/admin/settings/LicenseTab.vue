<template>
	<div class="xkit-card">
		<div class="xkit-card__head">
			<h2>{{ t( 'Managed Elasticsearch license' ) }}</h2>
			<p>{{ t( 'Local WordPress filtering is free and works without a license. Add an optional Managed Elasticsearch subscription for faster search, typo tolerance, synonyms, and Search Bar autosuggest.' ) }}</p>
		</div>
		<div class="xkit-card__body">
			<XkitMessage :tone="licenseBanner.tone" :title="licenseBanner.title" :detail="licenseBanner.detail">
				<template #action>
					<a v-if="licenseActive" class="xkit-btn xkit-btn--danger xkit-btn--small" :href="config.urls.deactivate" @click="confirmDeactivate">{{ t( 'Deactivate' ) }}</a>
					<a v-else class="xkit-btn xkit-btn--small" :href="config.urls?.pricing || 'https://www.wpxfacets.com/managed-elasticsearch/'" target="_blank" rel="noopener noreferrer">{{ t( 'View Managed Elasticsearch plans' ) }}</a>
				</template>
			</XkitMessage>

			<div v-if="licenseActive" class="xkit-field">
				<label>{{ t( 'License key' ) }}</label>
				<div class="xkit-lickey"><code>{{ license.masked_key }}</code></div>
				<div class="xkit-field__hint">{{ t( 'Manage sites and renewals from your wpxfacets.com account.' ) }}</div>
			</div>

			<template v-else>
				<div class="xkit-field">
					<label for="xfacets-license-key">{{ t( 'License key' ) }}</label>
					<input id="xfacets-license-key" v-model="license.licence_key" type="text" name="auth[licence_key]" class="is-mono" autocomplete="off" placeholder="XFCT-XXXX-XXXX-XXXX-XXXX" />
				</div>
				<div class="xkit-field">
					<label for="xfacets-license-token">{{ t( 'License token' ) }}</label>
					<div class="xkit-inputwrap">
						<input id="xfacets-license-token" v-model="license.licence_secret" :type="showSecret ? 'text' : 'password'" name="auth[licence_secret]" class="is-mono" autocomplete="off" :placeholder="t( 'Plugin access secret' )" />
						<button type="button" class="xkit-inputwrap__reveal" @click="showSecret = ! showSecret">
							{{ t( showSecret ? 'Hide' : 'Show' ) }}
						</button>
					</div>
				</div>
			</template>
		</div>
	</div>
	<div v-if="! licenseActive" class="xkit-savebar">
		<button type="submit" class="xkit-btn xkit-btn--primary" @click="emit( 'select-tab', 'license' )">{{ t( 'Activate License' ) }}</button>
	</div>
</template>

<script setup>
import { computed, ref } from 'vue'
import XkitMessage from '@/components/admin/Message.vue'

const props = defineProps( {
	license: { type: Object, required: true },
	config: { type: Object, required: true },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'select-tab' ] )
const showSecret = ref( false )
const licenseActive = computed( () => props.license.status === 'active' )
const licenseBanner = computed( () => {
	if ( props.license.status === 'active' ) {
		return { tone: 'success', title: props.t( 'Managed Elasticsearch license active' ), detail: props.t( 'This installation is connected to your wpxfacets.com subscription.' ) }
	}
	if ( props.license.status === 'expired' ) {
		return { tone: 'warning', title: props.t( 'Your license has expired.' ), detail: props.t( 'Renew or replace the credentials below to reconnect Managed Elasticsearch. Local WordPress filtering remains active.' ) }
	}
	if ( props.license.status === 'error' ) {
		return { tone: 'error', title: props.t( 'Could not verify this license.' ), detail: props.t( 'Check the credentials or the connection to wpxfacets.com and try again.' ) }
	}
	return { tone: 'info', title: props.t( 'Optional Managed Elasticsearch' ), detail: props.t( 'Enter the license key and token from your wpxfacets.com account dashboard, or add a subscription for a dedicated Elasticsearch server.' ) }
} )

function confirmDeactivate( event ) {
	if ( ! window.confirm( props.t( "Deactivating the license stops Search Analytics collection and revokes this installation's managed-service access, but it does not delete stored analytics. Delete analytics first if immediate removal is required. Continue?" ) ) ) {
		event.preventDefault()
	}
}
</script>

<template>
	<XkitMessage
		tone="info"
		:detail="t( 'Get more out of XFacets by activating a license and connecting to a Managed Elasticsearch server.' )"
	>
		<template #action>
			<a
				class="xkit-btn xkit-btn--ghost xkit-btn--small"
				:href="pricingUrl"
				target="_blank"
				rel="noopener noreferrer"
			>{{ t( 'Read more about benefits' ) }}</a>
			<a
				class="xkit-btn xkit-btn--small"
				:href="licenseUrl"
				@click="onActivate"
			>{{ t( 'Activate license' ) }}</a>
		</template>
	</XkitMessage>
</template>

<script setup>
import { computed } from 'vue'
import XkitMessage from '@/components/admin/Message.vue'

const DEFAULT_PRICING_URL = 'https://www.wpxfacets.com/managed-elasticsearch/'

const props = defineProps( {
	urls: { type: Object, required: true },
	t: { type: Function, required: true },
	inlineLicenseTab: { type: Boolean, default: false },
} )

const emit = defineEmits( [ 'activate' ] )

const pricingUrl = computed( () => props.urls?.pricing || DEFAULT_PRICING_URL )
const licenseUrl = computed( () => props.urls?.license || '#' )

function onActivate( event ) {
	if ( props.inlineLicenseTab ) {
		event.preventDefault()
		emit( 'activate' )
	}
}
</script>

<template>
	<div v-if="visible" class="xkit-syncbar" :class="{ 'is-expanded': expanded, 'is-complete': state.done, 'has-error': error }">
		<div class="xkit-syncbar__main">
			<span v-if="state.running" class="xkit-syncbar__spinner" aria-hidden="true"></span>
			<span v-else class="xkit-syncbar__status" aria-hidden="true">✓</span>
			<div class="xkit-syncbar__title">
				<strong>{{ statusTitle }}</strong>
				<span>{{ processed }} / {{ total }} {{ t( 'products' ) }}</span>
			</div>
			<div class="xkit-syncbar__track" aria-hidden="true"><i :style="{ width: `${ progress }%` }"></i></div>
			<strong class="xkit-syncbar__percent">{{ progress }}%</strong>
			<a class="xkit-syncbar__link" :href="config.urls.sync">{{ t( 'View Sync' ) }}</a>
			<button type="button" class="xkit-syncbar__toggle" :aria-expanded="expanded" :aria-label="t( 'Toggle sync details' )" @click="expanded = ! expanded">⌄</button>
			<button v-if="! state.running" type="button" class="xkit-syncbar__dismiss" :aria-label="t( 'Dismiss' )" @click="visible = false">×</button>
		</div>
		<div v-if="expanded" class="xkit-syncbar__details">
			<div><span>{{ t( 'Indexed' ) }}</span><strong>{{ state.totals?.synced || 0 }}</strong></div>
			<div><span>{{ t( 'Failed' ) }}</span><strong :class="{ 'is-error': state.totals?.failed }">{{ state.totals?.failed || 0 }}</strong></div>
			<div><span>{{ t( 'Batch size' ) }}</span><strong>{{ state.limit || config.batch_size }}</strong></div>
			<div class="xkit-syncbar__message">
				<span>{{ error || latestMessage || t( 'Sync is running in the background while wp-admin remains open.' ) }}</span>
			</div>
			<button v-if="state.running" type="button" class="xkit-syncbar__stop" @click="stop">{{ t( 'Stop indexing' ) }}</button>
		</div>
	</div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { useSyncRunner } from '@/composables/useSyncRunner'

const props = defineProps( {
	initialState: { type: Object, required: true },
	config: { type: Object, required: true },
} )
const expanded = ref( false )
const visible = ref( true )
const { state, logs, error, total, processed, progress, stop } = useSyncRunner( props.initialState, props.config )
const latestMessage = computed( () => logs.value[ logs.value.length - 1 ] || '' )
const statusTitle = computed( () => {
	if ( state.running ) {
		return t( 'Indexing products…' )
	}
	return state.done ? t( 'Re-index complete' ) : t( 'Indexing stopped' )
} )

function t( key ) {
	return props.config.i18n?.[ key ] || key
}
</script>

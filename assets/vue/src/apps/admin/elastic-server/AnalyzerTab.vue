<template>
	<Card :title="t( 'Analyzer' )" :description="t( 'Analyzer settings and mapping diagnostics will be added in a later phase.' )">
		<template #actions><span class="xkit-soon-badge">{{ t( 'Coming soon' ) }}</span></template>
	</Card>
</template>

<script setup>
import Card from '@/components/admin/Card.vue'

defineProps( {
	t: { type: Function, required: true },
} )
</script>

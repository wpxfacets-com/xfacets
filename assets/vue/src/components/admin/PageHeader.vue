<template>
	<div class="xkit-pagehead">
		<div class="xkit-pagehead__text">
			<span class="xkit-eyebrow">{{ eyebrow }}</span>
			<slot name="title"><h1>{{ title }}</h1></slot>
			<slot name="meta"><div v-if="meta" class="xkit-pagehead__meta">{{ meta }}</div></slot>
		</div>
		<slot name="actions"></slot>
	</div>
</template>

<script setup>
defineProps( {
	eyebrow: { type: String, required: true },
	title: { type: String, default: '' },
	meta: { type: String, default: '' },
} )
</script>

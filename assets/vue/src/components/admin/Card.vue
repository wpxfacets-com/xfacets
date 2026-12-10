<template>
	<div class="xkit-card">
		<div v-if="title || description || $slots.actions" class="xkit-card__head">
			<div>
				<slot name="title"><h2 v-if="title">{{ title }}</h2></slot>
				<slot name="description"><p v-if="description">{{ description }}</p></slot>
			</div>
			<slot name="actions" />
		</div>
		<div v-if="$slots.default" class="xkit-card__body">
			<slot />
		</div>
	</div>
</template>

<script setup>
defineProps( {
	title: { type: String, default: '' },
	description: { type: String, default: '' },
} )
</script>

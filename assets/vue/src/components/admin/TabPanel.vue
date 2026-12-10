<template>
	<section
		v-show="active === name"
		:id="`${ idPrefix }-panel-${ name }`"
		class="xkit-tabs__panel"
		role="tabpanel"
		:aria-labelledby="`${ idPrefix }-tab-${ name }`"
	>
		<slot />
	</section>
</template>

<script setup>
defineProps( {
	active: { type: String, required: true },
	name: { type: String, required: true },
	idPrefix: { type: String, required: true },
} )
</script>

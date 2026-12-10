<template>
	<div class="xkit-tabs" role="tablist" :aria-label="ariaLabel">
		<button
			v-for="tab in tabs"
			:id="`${ idPrefix }-tab-${ tab.id }`"
			:key="tab.id"
			type="button"
			class="xkit-tabs__tab"
			:class="{ 'is-active': modelValue === tab.id }"
			role="tab"
			:aria-selected="modelValue === tab.id"
			:aria-controls="`${ idPrefix }-panel-${ tab.id }`"
			:tabindex="modelValue === tab.id ? 0 : -1"
			@click="$emit( 'update:modelValue', tab.id )"
		>
			{{ tab.label }}
		</button>
	</div>
</template>

<script setup>
defineProps( {
	modelValue: { type: String, required: true },
	tabs: { type: Array, required: true },
	ariaLabel: { type: String, required: true },
	idPrefix: { type: String, required: true },
} )

defineEmits( [ 'update:modelValue' ] )
</script>

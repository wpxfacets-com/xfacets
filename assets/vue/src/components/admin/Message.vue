<template>
	<div class="xkit-message" :class="[ `xkit-message--${ tone }`, variant !== 'default' ? `xkit-message--${ variant }` : '' ]" role="status">
		<slot name="icon"><span class="xkit-message__indicator" aria-hidden="true"></span></slot>
		<div class="xkit-message__content">
			<strong v-if="title">{{ title }}</strong>
			<span v-if="detail" class="xkit-message__detail">{{ detail }}</span>
			<slot></slot>
		</div>
		<span class="xkit-message__spacer"></span>
		<slot name="action"></slot>
	</div>
</template>

<script setup>
defineProps( {
	tone: { type: String, default: 'info' },
	variant: { type: String, default: 'default' },
	title: { type: String, default: '' },
	detail: { type: String, default: '' },
} )
</script>

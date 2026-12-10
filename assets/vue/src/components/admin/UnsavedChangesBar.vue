<template>
	<!--
		Shared sticky save bar for every Elastic Server tab with a dirty/save cycle.

		The spacer is not decorative: the bar is `position: fixed`, so without it the last card on
		the page sits underneath and its buttons cannot be reached at the bottom of the scroll.
	-->
	<div class="xkit-unsaved-bar-spacer" aria-hidden="true"></div>
	<div class="xkit-unsaved-bar" :class="{ 'is-dirty': dirty, 'is-saving': saving }">
		<div class="xkit-unsaved-bar__inner">
			<div class="xkit-unsaved-bar__state" role="status" aria-live="polite">
				<span class="xkit-unsaved-bar__dot" aria-hidden="true"></span>
				<span>{{ dirty ? dirtyLabel : statusLabel }}</span>
			</div>

			<!-- Tab-specific controls such as "Restore defaults" sit before the shared pair. -->
			<slot name="actions" />

			<button
				type="button"
				class="xkit-btn xkit-btn--ghost xkit-btn--small"
				:disabled="!dirty || saving"
				@click="$emit( 'discard' )"
			>
				{{ discardLabel }}
			</button>
			<button
				type="button"
				class="xkit-btn xkit-btn--primary"
				:disabled="!canSave || saving"
				@click="$emit( 'save' )"
			>
				{{ saving ? savingLabel : saveLabel }}
			</button>
		</div>
	</div>
</template>

<script setup>
defineProps( {
	dirty: { type: Boolean, default: false },
	saving: { type: Boolean, default: false },
	canSave: { type: Boolean, default: false },
	statusLabel: { type: String, default: '' },
	dirtyLabel: { type: String, default: 'Unsaved changes' },
	discardLabel: { type: String, default: 'Discard' },
	saveLabel: { type: String, default: 'Save all changes' },
	savingLabel: { type: String, default: 'Saving…' },
} )

defineEmits( [ 'discard', 'save' ] )
</script>

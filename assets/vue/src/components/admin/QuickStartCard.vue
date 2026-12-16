<template>
	<section class="xkit-quickstart" :aria-label="t( 'Quick start' )">
		<div class="xkit-quickstart__top">
			<div class="xkit-quickstart__heading">
				<span class="xkit-quickstart__mark" aria-hidden="true">✦</span>
				<span class="xkit-quickstart__label">{{ t( 'Quick start' ) }}</span>
				<span class="xkit-quickstart__sub">· {{ t( 'Your store filters are ready to try' ) }}</span>
			</div>
			<div class="xkit-quickstart__top-actions">
				<a
					v-if="quickStart.docs_url"
					class="xkit-quickstart__docs"
					:href="quickStart.docs_url"
					target="_blank"
					rel="noopener noreferrer"
				>
					{{ t( 'Documentation' ) }} ↗
				</a>
				<button
					type="button"
					class="xkit-quickstart__dismiss"
					:disabled="dismissing"
					@click="dismiss"
				>
					{{ t( 'Dismiss' ) }} ×
				</button>
			</div>
		</div>

		<div class="xkit-quickstart__steps">
			<div class="xkit-qs-step">
				<span class="xkit-qs-step__icon xkit-qs-step__icon--done" aria-hidden="true">✓</span>
				<div>
					<div class="xkit-qs-step__title">{{ t( 'Starter filters created' ) }}</div>
					<p class="xkit-qs-step__desc">
						{{ t( 'XFacets added starter filters using standard WooCommerce data. Rename, reorder, or delete any of them below — and explore Swatches or Popular Facets in the tabs above.' ) }}
					</p>
				</div>
			</div>

			<div class="xkit-qs-step">
				<span class="xkit-qs-step__icon xkit-qs-step__icon--next" aria-hidden="true">2</span>
				<div>
					<div class="xkit-qs-step__title">{{ t( 'Add filters to a page' ) }}</div>
					<p class="xkit-qs-step__desc">
						{{ t( 'Create a private draft page with the Filter Form and Search Results blocks arranged in two columns, or add them to your existing Shop page.' ) }}
					</p>
					<div class="xkit-qs-step__actions">
						<button
							v-if="quickStart.can_create_draft"
							type="button"
							class="xkit-btn xkit-btn--primary xkit-btn--small"
							:disabled="creating"
							@click="createDraft"
						>
							{{ creating ? t( 'Creating…' ) : `${ t( 'Create draft filter page' ) } →` }}
						</button>
						<a
							v-if="quickStart.shop_edit_url"
							:href="quickStart.shop_edit_url"
							class="xkit-btn xkit-btn--small"
							target="_blank"
							rel="noopener noreferrer"
						>
							{{ t( 'Edit Shop page' ) }} ↗
						</a>
					</div>
					<p v-if="errorMessage" class="xkit-qs-step__error" role="alert">{{ errorMessage }}</p>
					<p class="xkit-qs-step__note">{{ t( 'Safe to try — creates a private Draft and never modifies existing pages.' ) }}</p>
				</div>
			</div>
		</div>
	</section>
</template>

<script setup>
import { ref } from 'vue'

const props = defineProps( {
	quickStart: { type: Object, required: true },
	ajaxUrl: { type: String, required: true },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'dismissed' ] )

const creating = ref( false )
const dismissing = ref( false )
const errorMessage = ref( '' )

async function postAction( action ) {
	const body = new URLSearchParams( {
		action,
		nonce: props.quickStart.nonce || '',
	} )
	const response = await fetch( props.ajaxUrl, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
		body: body.toString(),
	} )
	return response.json()
}

async function createDraft() {
	if ( creating.value ) return
	creating.value = true
	errorMessage.value = ''

	try {
		const payload = await postAction( 'xfacets_create_draft_filter_page' )
		if ( payload?.success && payload?.data?.edit_url ) {
			window.location.href = payload.data.edit_url
			return
		}
		errorMessage.value = payload?.data?.message || props.t( 'Could not create the draft page. Please try again.' )
	} catch ( error ) {
		errorMessage.value = props.t( 'Could not create the draft page. Please try again.' )
	} finally {
		creating.value = false
	}
}

async function dismiss() {
	if ( dismissing.value ) return
	dismissing.value = true
	try {
		await postAction( 'xfacets_dismiss_quick_start' )
	} catch ( error ) {
		// Hide locally even if the network request fails; user can retry on next load.
	} finally {
		dismissing.value = false
		emit( 'dismissed' )
	}
}
</script>

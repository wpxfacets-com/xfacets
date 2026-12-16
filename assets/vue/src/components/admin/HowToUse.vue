<template>
	<div class="xkit-usage-grid">
		<div class="xkit-card xkit-card--padded xkit-card--interactive">
			<div class="xkit-card__top">
				<h3>{{ t( 'Block Editor' ) }}</h3>
				<span class="xkit-usage-badge">{{ t( 'Recommended' ) }}</span>
			</div>
			<div class="xkit-usage-blocks">
				<span class="xkit-usage-block">{{ t( 'XFacets Filter Form' ) }}</span>
				<span class="xkit-usage-block__plus" aria-hidden="true">+</span>
				<span class="xkit-usage-block">{{ t( 'XFacets Search Results' ) }}</span>
			</div>
			<p class="xkit-card__description">{{ t( 'Insert both blocks in any page or template with the WordPress Block Editor.' ) }}</p>
		</div>
		<div class="xkit-card xkit-card--padded xkit-card--interactive">
			<div class="xkit-card__top">
				<h3>{{ t( 'Shortcode' ) }}</h3>
				<button type="button" aria-live="polite" @click="copy( shortcode, 'shortcode' )">
					{{ copied === 'shortcode' ? t( 'Copied' ) : t( 'Copy' ) }}
				</button>
			</div>
			<code class="xkit-card__code">{{ shortcode }}</code>
			<p class="xkit-card__description">{{ t( 'Paste into any page or post using your preferred editor.' ) }}</p>
		</div>
		<div class="xkit-card xkit-card--padded xkit-card--interactive">
			<div class="xkit-card__top">
				<h3>{{ t( 'PHP function' ) }}</h3>
				<button type="button" aria-live="polite" @click="copy( phpFunction, 'php' )">
					{{ copied === 'php' ? t( 'Copied' ) : t( 'Copy' ) }}
				</button>
			</div>
			<code class="xkit-card__code">{{ phpFunction }}</code>
			<p class="xkit-card__description">{{ t( 'For theme templates — recommended for developers.' ) }}</p>
		</div>
	</div>
</template>

<script setup>
import { ref } from 'vue'
import { useAdminConfig } from '@/composables/useAdminConfig'

// The site has one set of Filters, so the examples name no form: every placement shows them.
const { t } = useAdminConfig()
const copied = ref( '' )
const shortcode = '[xfacets_filter_form]'
const phpFunction = 'xfacets_filter_form();'

async function copy( value, key ) {
	try {
		if ( ! navigator.clipboard?.writeText ) {
			throw new Error( 'Clipboard API unavailable' )
		}
		await navigator.clipboard.writeText( value )
	} catch ( error ) {
		const helper = document.createElement( 'textarea' )
		helper.value = value
		helper.setAttribute( 'readonly', '' )
		helper.style.position = 'fixed'
		helper.style.opacity = '0'
		document.body.appendChild( helper )
		helper.select()
		document.execCommand( 'copy' )
		helper.remove()
	}

	copied.value = key
	window.setTimeout( () => {
		if ( copied.value === key ) {
			copied.value = ''
		}
	}, 1600 )
}
</script>

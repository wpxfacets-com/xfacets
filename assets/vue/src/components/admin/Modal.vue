<template>
	<Teleport to="body">
		<div v-if="modelValue" class="xkit-scrim xkit-scrim--open" @click.self="close">
			<aside ref="panel" class="xkit-panel xkit-panel--open" role="dialog" aria-modal="true" aria-labelledby="xfacets-panel-title">
				<div class="xkit-panel__head">
					<div>
						<span class="xkit-eyebrow">{{ eyebrow }}</span>
						<h2 id="xfacets-panel-title">{{ title }}</h2>
					</div>
					<button ref="closeButton" type="button" class="xkit-panel__close" :aria-label="closeLabel" @click="close">&times;</button>
				</div>
				<div class="xkit-panel__body">
					<slot />
				</div>
				<div v-if="$slots.footer" class="xkit-panel__foot"><slot name="footer" /></div>
			</aside>
		</div>
	</Teleport>
</template>

<script setup>
// Reusable, framework-native modal. Replaces the previous jQuery UI `.dialog()` wiring: it
// renders through a <Teleport> to <body>, closes on backdrop click / the × button / Escape,
// and drives visibility with a plain `v-model` boolean.
//
// With `contain-focus`, keyboard focus stays in the panel while it is open: Tab and Shift+Tab wrap
// at its edges, and focus that lands on the covered page is brought back. Another dialog opened
// from the panel (the WordPress media modal) keeps its own focus and Escape handling. Callers that
// do not pass it behave as before.
import { ref, watch, nextTick, onBeforeUnmount } from 'vue'

const props = defineProps( {
	modelValue: { type: Boolean, default: false },
	title: { type: String, default: '' },
	eyebrow: { type: String, default: '' },
	closeLabel: { type: String, default: 'Close' },
	containFocus: { type: Boolean, default: false },
} )

const emit = defineEmits( [ 'update:modelValue', 'close' ] )
const closeButton = ref( null )
const panel = ref( null )
let previousFocus
let lastInside = null

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'

/** Whether a node belongs to another open dialog, such as the WordPress media modal. */
function inOtherDialog( node ) {
	const dialog = node instanceof Element ? node.closest( '.media-modal, [aria-modal="true"], [role="dialog"]' ) : null
	return !! dialog && ! panel.value?.contains( dialog )
}

function focusables() {
	return [ ...( panel.value?.querySelectorAll( FOCUSABLE ) || [] ) ].filter( ( el ) => el.getClientRects().length )
}

function onTab( event ) {
	const items = focusables()
	if ( ! items.length || inOtherDialog( event.target ) ) {
		return
	}
	const first = items[ 0 ]
	const last = items[ items.length - 1 ]
	const active = document.activeElement
	if ( ! panel.value.contains( active ) ) {
		event.preventDefault()
		first.focus()
	} else if ( event.shiftKey && active === first ) {
		event.preventDefault()
		last.focus()
	} else if ( ! event.shiftKey && active === last ) {
		event.preventDefault()
		first.focus()
	}
}

function onFocusIn( event ) {
	if ( ! panel.value ) {
		return
	}
	if ( panel.value.contains( event.target ) ) {
		lastInside = event.target
		return
	}
	if ( ! inOtherDialog( event.target ) ) {
		( lastInside?.isConnected ? lastInside : focusables()[ 0 ] )?.focus()
	}
}

function close() {
	emit( 'update:modelValue', false )
	emit( 'close' )
}

function onKeydown( event ) {
	if ( props.containFocus && inOtherDialog( event.target ) ) {
		// That dialog handles its own keys, Escape included.
		return
	}
	if ( event.key === 'Escape' ) {
		close()
	} else if ( props.containFocus && event.key === 'Tab' ) {
		onTab( event )
	}
}

// Only listen for Escape while the modal is actually open.
watch( () => props.modelValue, ( open ) => {
	if ( open ) {
		previousFocus = document.activeElement
		document.body.classList.add( 'xkit-panel-open' )
		document.addEventListener( 'keydown', onKeydown )
		if ( props.containFocus ) {
			document.addEventListener( 'focusin', onFocusIn )
		}
		nextTick( () => closeButton.value?.focus() )
	} else {
		document.body.classList.remove( 'xkit-panel-open' )
		document.removeEventListener( 'keydown', onKeydown )
		document.removeEventListener( 'focusin', onFocusIn )
		lastInside = null
		previousFocus?.focus?.()
	}
} )

onBeforeUnmount( () => {
	document.body.classList.remove( 'xkit-panel-open' )
	document.removeEventListener( 'keydown', onKeydown )
	document.removeEventListener( 'focusin', onFocusIn )
} )
</script>

import XKITCache from "../../../../vendor/xkit/js/xkit-cache.js";
import {ref} from "vue";

// Deliberately module-level (not created inside the composable function): every facet
// instance across every component needs to read/write the SAME reactive map, keyed by facet
// slug, so a facet's collapsed state stays in sync everywhere it's rendered and persists
// across re-mounts within the page session. Do not move this inside `useMinimizeFacet()`.
const is_collapsed = ref( {} )

/**
 * Composable for a facet's collapsed/expanded UI state, persisted client-side via
 * `XKITCache` (localStorage, group `'facet_collapsed'`) so it survives page reloads.
 *
 * @param {Object} facet
 */
export default function useMinimizeFacet( facet ) {
	is_collapsed.value[facet.slug] ??= XKITCache.get( facet.slug, 'facet_collapsed' ) ? true : false

	let collapse = function () {
		is_collapsed.value[facet.slug] = true
		persist_state()
	}
	let expand = function () {
		is_collapsed.value[facet.slug] = false
		persist_state()
	}
	let toggle = function () {
		if ( is_collapsed.value[facet.slug] ) {
			expand()
		} else {
			collapse()
		}
	}

	let persist_state = function () {
		XKITCache.set( { value: is_collapsed.value[facet.slug], 'key': facet.slug, group: 'facet_collapsed' } )
	}

	return { collapse, expand, toggle, is_collapsed }
}
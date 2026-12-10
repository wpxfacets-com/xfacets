import { computed, watch } from 'vue'

// Decides which "Facet type" (display type) options are allowed for the facet's current
// source / source value, from each display type's `allowed_source` map in the bootstrap
// config — replacing the old `check_display_type()` which parsed `data-allowed-source` off the
// DOM `<option>`s and toggled their `disabled` prop by hand.

/**
 * @param {import('vue').Ref<Object>|Object} facet Reactive facet being edited.
 * @param {Object} config Bootstrap config, with `display_types` (each `{ id, name,
 *        allowed_source }`).
 * @returns {{ disabledDisplayTypes: import('vue').ComputedRef<Set<string>> }}
 */
export function useAllowedDisplayTypes( facet, config ) {
	const displayTypes = config.display_types || []

	const disabledDisplayTypes = computed( () => {
		const source = facet.source
		const sourceValue = facet.source_value[ source ]
		const disabled = new Set()

		for ( const type of displayTypes ) {
			if ( ! type.id ) {
				continue
			}

			const allowed = type.allowed_source || []
			// `['*']` (array) coerces to the string '*' — the wildcard sentinel meaning
			// "allowed for every source"; anything else is matched against source/value.
			const isWildcard = allowed.length && String( allowed[ 0 ].source ) === '*'
			const isAllowed = isWildcard || allowed.some(
				( rule ) => rule.source.includes( source )
					&& ( ! rule.source_value.length || rule.source_value.includes( sourceValue ) )
			)

			if ( ! isAllowed ) {
				disabled.add( type.id )
			}
		}

		return disabled
	} )

	// Clear the selected display type once it becomes disallowed (e.g. after changing source).
	watch( disabledDisplayTypes, ( disabled ) => {
		if ( facet.display_type && disabled.has( facet.display_type ) ) {
			facet.display_type = ''
		}
	} )

	return { disabledDisplayTypes }
}

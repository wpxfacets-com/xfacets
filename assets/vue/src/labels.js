import i18n from '@/i18n.js'

/**
 * Translate a UI string with `{name}` placeholders.
 *
 * The English key doubles as the fallback: when the PHP side does not register the string (an
 * older release), legacy-mode vue-i18n would print the key with its placeholders uninterpolated.
 *
 * @param {string} key English source string, registered in `xkit_i18n.facets`.
 * @param {Object<string, string>} params Placeholder values.
 * @returns {string}
 */
export function interpolatedLabel( key, params ) {
	if ( i18n.global.te( key ) ) {
		return i18n.global.t( key, params )
	}

	return key.replace( /\{(\w+)\}/g, ( match, name ) => ( name in params ? String( params[ name ] ) : match ) )
}

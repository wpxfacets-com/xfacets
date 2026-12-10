import { inject } from 'vue'

// Shared access to the bootstrap config (provided once by the root app) plus a tiny
// translation helper. Strings are keyed by their English source text and pre-translated
// server-side by WordPress `__()` (see `build_admin_config()`), so `t()` falls back to the
// key itself when a string wasn't localized.

export const ADMIN_CONFIG_KEY = Symbol( 'xfacets-admin-config' )

export function useAdminConfig() {
	const config = inject( ADMIN_CONFIG_KEY, {} )
	const t = ( key ) => config.i18n?.[ key ] ?? key
	return { config, t }
}

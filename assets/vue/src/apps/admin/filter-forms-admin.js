import { createApp } from 'vue'
import FilterFormApp from './FilterFormApp.vue'
import { mountSyncStatusBar } from './mount-sync-status'

// Vite entry point for the filter-form admin editor (built to `dist/filter-forms-admin.min.js`
// and enqueued on the `xfacets-filter-forms` screen). Mounts the app on
// `#xfacets-admin-filter-form`, seeded with the `state` (form + facets) and `config` (option
// lists, enums, i18n, nonces) JSON that PHP renders into the element's data attributes.
function mount() {
	const el = document.getElementById( 'xfacets-admin-filter-form' )
	if ( ! el ) {
		mountSyncStatusBar()
		return
	}
	const state = JSON.parse( el.dataset.state )
	const config = JSON.parse( el.dataset.config )

	createApp( FilterFormApp, { state, config } ).mount( el )
	el.classList.remove( 'vue-app-not-initialised' )
	mountSyncStatusBar()
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount )
} else {
	mount()
}

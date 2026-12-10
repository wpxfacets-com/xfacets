import { createApp } from 'vue'
import SettingsAdminApp from './SettingsAdminApp.vue'
import { mountSyncStatusBar } from './mount-sync-status'

function mount() {
	const el = document.getElementById( 'xfacets-admin-settings' )
	if ( ! el ) {
		mountSyncStatusBar()
		return
	}

	const state = JSON.parse( el.dataset.state )
	const config = JSON.parse( el.dataset.config )

	createApp( SettingsAdminApp, { state, config } ).mount( el )
	el.classList.remove( 'vue-app-not-initialised' )
	mountSyncStatusBar()
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount )
} else {
	mount()
}

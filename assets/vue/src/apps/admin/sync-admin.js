import { createApp } from 'vue'
import SyncAdminApp from './SyncAdminApp.vue'

function mount() {
	const el = document.getElementById( 'xfacets-admin-sync' )
	if ( ! el ) {
		return
	}
	const state = JSON.parse( el.dataset.state )
	const config = JSON.parse( el.dataset.config )
	createApp( SyncAdminApp, { state, config } ).mount( el )
	el.classList.remove( 'vue-app-not-initialised' )
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount )
} else {
	mount()
}

import { createApp } from 'vue'
import ElasticServerAdminApp from './ElasticServerAdminApp.vue'
import { mountSyncStatusBar } from './mount-sync-status'

function mount() {
	const el = document.getElementById( 'xfacets-admin-elastic-server' )
	if ( ! el ) {
		mountSyncStatusBar()
		return
	}

	const state = JSON.parse( el.dataset.state )
	const config = JSON.parse( el.dataset.config )

	createApp( ElasticServerAdminApp, { state, config } ).mount( el )
	el.classList.remove( 'vue-app-not-initialised' )
	mountSyncStatusBar()
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount )
} else {
	mount()
}

import { createApp } from 'vue'
import SyncStatusBar from '@/components/admin/SyncStatusBar.vue'

export function mountSyncStatusBar() {
	const el = document.getElementById( 'xkit-global-sync-status' )
	if ( ! el || el.hasAttribute( 'data-v-app' ) ) {
		return
	}
	const initialState = JSON.parse( el.dataset.state )
	const config = JSON.parse( el.dataset.config )
	createApp( SyncStatusBar, { initialState, config } ).mount( el )
}

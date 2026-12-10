import { mountSyncStatusBar } from './mount-sync-status'

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mountSyncStatusBar )
} else {
	mountSyncStatusBar()
}

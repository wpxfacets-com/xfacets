// Storefront Query Debugger. Enqueued only for an administrator who explicitly enabled it on a
// product listing; the server prints `window.xfacets_debugger` with the signed capture first.
import { createApp } from 'vue'
import QueryDebugger from './QueryDebugger.vue'

const mount = document.getElementById( 'xfacets-query-debugger' )
if ( mount && window.xfacets_debugger?.nonce ) {
	createApp( QueryDebugger, { config: window.xfacets_debugger } ).mount( mount )
}

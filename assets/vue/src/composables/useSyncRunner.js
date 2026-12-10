import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { postAction } from '@/api/admin-api'

export function useSyncRunner( initialState, config, options = {} ) {
	const state = reactive( JSON.parse( JSON.stringify( initialState ) ) )
	const logs = ref( [] )
	const error = ref( '' )
	const busy = ref( false )
	const completionVisible = ref( Boolean( state.done ) )
	let active = true
	let stopping = false
	let requestController = null

	const total = computed( () => Number( state.totals?.total || 0 ) )
	const processed = computed( () => Math.min( Number( state.offset || 0 ), total.value ) )
	const progress = computed( () => {
		if ( total.value === 0 ) {
			return state.done ? 100 : 0
		}
		return Math.min( 100, Math.round( processed.value / total.value * 100 ) )
	} )
	const eta = computed( () => {
		if ( ! state.running || processed.value <= 0 || total.value <= processed.value ) {
			return ''
		}
		const secondsPerItem = Number( state.total_time || 0 ) / processed.value
		const remainingSeconds = Math.max( 1, Math.round( secondsPerItem * ( total.value - processed.value ) ) )
		return `~${ remainingSeconds }s`
	} )

	function replaceState( nextState ) {
		for ( const key of Object.keys( state ) ) {
			delete state[ key ]
		}
		Object.assign( state, nextState )
	}

	function appendResult( data ) {
		if ( data.current_sync ) {
			replaceState( data.current_sync )
		}
		if ( data.message ) {
			logs.value.push( data.message )
		}
		if ( logs.value.length > 20 ) {
			logs.value.splice( 0, logs.value.length - 20 )
		}
		if ( state.done ) {
			completionVisible.value = true
		}
		options.onResult?.( data )
	}

	async function run() {
		if ( busy.value || ! state.running || ! active ) {
			return
		}
		busy.value = true
		error.value = ''
		try {
			requestController = new AbortController()
			const data = await postAction( config, 'xfacets_sync_items', {}, requestController.signal )
			appendResult( data )
		} catch ( exception ) {
			if ( exception.name !== 'AbortError' ) {
				error.value = exception.message
			}
		} finally {
			busy.value = false
			requestController = null
		}
		if ( active && state.running && ! error.value && ! stopping ) {
			window.setTimeout( run, 150 )
		}
	}

	async function start() {
		if ( busy.value ) {
			return
		}
		busy.value = true
		stopping = false
		error.value = ''
		completionVisible.value = false
		logs.value = []
		try {
			requestController = new AbortController()
			const data = await postAction( config, 'xfacets_start_sync_items', {}, requestController.signal )
			appendResult( data )
		} catch ( exception ) {
			if ( exception.name !== 'AbortError' ) {
				error.value = exception.message
			}
		} finally {
			busy.value = false
			requestController = null
		}
		if ( state.running && ! error.value ) {
			run()
		}
	}

	async function stop() {
		stopping = true
		while ( busy.value && active ) {
			await new Promise( resolve => window.setTimeout( resolve, 100 ) )
		}
		error.value = ''
		try {
			const data = await postAction( config, 'xfacets_cancel_sync_items' )
			appendResult( data )
		} catch ( exception ) {
			error.value = exception.message
		}
		stopping = false
	}

	onMounted( () => {
		if ( options.autoResume !== false && state.running ) {
			run()
		}
	} )

	onBeforeUnmount( () => {
		active = false
		requestController?.abort()
	} )

	return { state, logs, error, busy, completionVisible, total, processed, progress, eta, start, stop, run }
}

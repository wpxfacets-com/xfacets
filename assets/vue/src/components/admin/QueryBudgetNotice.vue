<template>
	<Alert v-if="entries.length" type="warning" data-notice="query-budget">
		<strong>{{ t( 'Searches served by WordPress' ) }}</strong>
		<span v-for="entry in entries" :key="`${ entry.facet_id }:${ entry.pin_term }`">{{ entry.message }}</span>
		<span>
			<button type="button" class="xkit-btn xkit-btn--small" data-action="copy-query-budget" @click="copy">
				{{ copied ? t( 'Copied' ) : t( 'Copy diagnostic for support' ) }}
			</button>
			<button type="button" class="xkit-btn xkit-btn--small xkit-btn--ghost" data-action="clear-query-budget" :disabled="busy" @click="clear">
				{{ t( 'Clear these records' ) }}
			</button>
		</span>
		<span v-if="manualCopy">
			<label for="xf-query-budget-diagnostic">{{ t( 'Select the diagnostic text and copy it.' ) }}</label>
			<textarea id="xf-query-budget-diagnostic" ref="diagnosticField" readonly rows="8" :value="diagnostic"></textarea>
		</span>
		<span v-if="error" role="alert">{{ error }}</span>
	</Alert>
</template>

<script setup>
// The filter-form editor's notice for `query_budget` (XFT-213): requests of this form whose final
// managed search request exceeded the managed limits and were served by WordPress instead. The
// server formats every message and the support diagnostic; this component only copies the
// diagnostic and asks the server to clear the records.
import { nextTick, ref } from 'vue'
import Alert from './Alert.vue'
import { useAdminConfig } from '@/composables/useAdminConfig'
import api from '@/api/admin-api'

const props = defineProps( {
	initial: { type: Object, default: () => ( { entries: [], diagnostic: '' } ) },
	formId: { type: [ Number, String ], default: 0 },
} )

const { config, t } = useAdminConfig()

const entries = ref( Array.isArray( props.initial?.entries ) ? props.initial.entries : [] )
const diagnostic = props.initial?.diagnostic || ''
const copied = ref( false )
const manualCopy = ref( false )
const busy = ref( false )
const error = ref( '' )
const diagnosticField = ref( null )

/**
 * Copy the diagnostic to the clipboard; without clipboard access, show it selected for a manual copy.
 */
async function copy() {
	try {
		await navigator.clipboard.writeText( diagnostic )
		copied.value = true
		window.setTimeout( () => {
			copied.value = false
		}, 1800 )
	} catch ( e ) {
		manualCopy.value = true
		await nextTick()
		diagnosticField.value?.select()
	}
}

/**
 * Clear this form's records on the server, then hide the notice.
 */
function clear() {
	error.value = ''
	busy.value = true
	api.post( {
		action: 'xfacets-filter-forms-clear-query-budget',
		_xfacets_nonce: config.nonce,
		form_id: String( props.formId ),
	} ).then( ( res ) => {
		busy.value = false
		if ( res.data.err ) {
			error.value = res.data.error_message || t( 'Something went wrong. Please try again.' )
			return
		}
		entries.value = []
	} )
}
</script>

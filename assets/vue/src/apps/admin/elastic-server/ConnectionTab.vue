<template>
	<div class="xkit-card">
		<div class="xkit-card__head">
			<h2>{{ t( 'Managed Elasticsearch connection' ) }}</h2>
			<p>{{ t( 'XFacets connects through the managed gateway. Elasticsearch credentials are never stored in this plugin.' ) }}</p>
		</div>
		<div class="xkit-card__body">
			<XkitMessage :tone="serverBanner.tone" :title="serverBanner.title" :detail="serverBanner.detail">
				<template #action>
					<template v-if="isFreeMode && ! view.recovery && ! copiedSite">
						<a class="xkit-btn xkit-btn--small" :href="config.urls.license">{{ t( 'Go to License' ) }}</a>
						<a class="xkit-btn xkit-btn--ghost xkit-btn--small" :href="config.urls?.pricing || 'https://www.wpxfacets.com/managed-elasticsearch/'" target="_blank" rel="noopener noreferrer">{{ t( 'View Managed Elasticsearch plans' ) }}</a>
					</template>
					<template v-else>
						<span v-if="elasticAvailable && view.live" class="xkit-live">{{ t( 'LIVE' ) }}</span>
						<button
							type="button"
							class="xkit-btn xkit-btn--small"
							:disabled="checkingConnection"
							@click="emit( 'check-connection', true )"
						>
							{{ checkingConnection ? t( 'Checking…' ) : t( 'Recheck status' ) }}
						</button>
					</template>
				</template>
			</XkitMessage>

			<div class="xkit-field xkit-field--short">
				<label for="xfacets-sync-batch">{{ t( 'Sync Batch Size' ) }}</label>
				<input id="xfacets-sync-batch" v-model.number="es.sync_batch_size" type="number" min="1" name="es[sync_batch_size]" />
				<div class="xkit-field__hint">{{ t( 'Products sent per request during indexing. Raise it on strong hosting; lower it if requests time out.' ) }}</div>
			</div>
		</div>
	</div>
	<div class="xkit-card">
		<div class="xkit-card__head">
			<h2>{{ t( 'Environment / Index slot' ) }}</h2>
			<p>{{ t( 'Choose which stable product-index environment this installation uses.' ) }}</p>
		</div>
		<div class="xkit-card__body">
			<XkitMessage
				v-if="copiedSite"
				tone="error"
				:title="t( 'Slot conflict: this database copy uses another site’s slot' )"
				:detail="`${ t( 'Slot' ) } ${ assignment?.slot } ${ t( 'is already used by' ) } ${ sourceSiteUrl }. ${ t( 'Reconnect this copy to another slot for' ) } ${ currentSiteUrl }.`"
			/>
			<XkitMessage
				v-if="'unassigned' === view.state && canManage"
				tone="info"
				:title="t( 'No environment assigned yet' )"
				:detail="t( 'Pick an index slot. Products from this installation will be indexed into it.' )"
			/>
			<XkitMessage
				v-if="view.assigned && ! copiedSite && ! ( isFreeMode && ! canManage )"
				:tone="assignment.requires_full_sync ? 'warning' : 'success'"
				:title="assignment.requires_full_sync ? t( 'Full product sync required' ) : t( 'Environment connected' )"
				:detail="assignmentMessage"
			>
				<template #action>
					<a v-if="assignment.requires_full_sync" class="xkit-btn xkit-btn--small" :href="config.urls.start_sync">{{ t( 'Start full sync' ) }}</a>
				</template>
			</XkitMessage>

			<!-- Persistent environment actions: shown whatever the license or the list can do. -->
			<XkitMessage
				v-if="view.recovery"
				class="xfacets-environment-recovery"
				:tone="recoveryMessage.tone"
				:title="recoveryMessage.title"
				:detail="recoveryMessage.detail"
			>
				<span v-if="view.recovery.authorityChanged" class="xkit-message__detail">{{ t( 'This action started under another license or control-plane address. Restore the original license and address to finish it; nothing is sent until then, and its context is kept.' ) }}</span>
				<span v-else-if="view.recovery.copyContext" class="xkit-message__detail">{{ t( 'This action was started by the original site. A database copy cannot send it or release that site’s environment.' ) }}</span>
				<span v-if="recoveryNeedsLicense" class="xkit-message__detail">{{ t( 'Activate the license to send or check this action.' ) }}</span>
				<span v-if="'unobserved' === view.recovery.kind && ! canManage" class="xkit-message__detail">{{ t( 'Reload the page to read the current state.' ) }}</span>
				<template #action>
					<button v-if="'unobserved' === view.recovery.kind && canManage" type="button" class="xkit-btn xkit-btn--small" :disabled="acting || loadingSlots" @click="loadSlots( true )">{{ t( 'Refresh environments' ) }}</button>
					<button v-if="view.recovery.actions.retry" type="button" class="xkit-btn xkit-btn--small xkit-btn--primary" :disabled="acting" @click="runRecovery( 'retry' )">{{ t( 'Retry' ) }}</button>
					<button v-if="view.recovery.actions.check" type="button" class="xkit-btn xkit-btn--small" :disabled="acting" @click="runRecovery( 'check' )">{{ t( 'Check ownership' ) }}</button>
					<button v-if="view.recovery.actions.reconfirm" type="button" class="xkit-btn xkit-btn--small" :disabled="acting || loadingSlots" @click="beginReconfirm">{{ t( 'Confirm disconnect again' ) }}</button>
					<button v-if="view.recovery.actions.keep" type="button" class="xkit-btn xkit-btn--small" :disabled="acting" @click="runRecovery( 'keep' )">{{ t( 'Keep environment' ) }}</button>
					<button v-if="view.recovery.actions.cancel" type="button" class="xkit-btn xkit-btn--small" :disabled="acting" @click="runRecovery( 'cancel' )">{{ t( 'Cancel selection' ) }}</button>
				</template>
			</XkitMessage>

			<XkitMessage v-if="slotError" tone="error" :title="t( 'Could not update the environment' )" :detail="slotError" />
			<XkitMessage
				v-else-if="! canManage"
				tone="info"
				:title="t( 'Active license required' )"
				:detail="t( 'Local WordPress filtering works without a subscription. Activate a Managed Elasticsearch license to select or manage an environment.' )"
			>
				<template #action>
					<a class="xkit-btn xkit-btn--small" :href="config.urls.license">{{ t( 'Go to License' ) }}</a>
					<a class="xkit-btn xkit-btn--ghost xkit-btn--small" :href="config.urls?.pricing || 'https://www.wpxfacets.com/managed-elasticsearch/'" target="_blank" rel="noopener noreferrer">{{ t( 'View Managed Elasticsearch plans' ) }}</a>
				</template>
			</XkitMessage>

			<div v-if="view.assigned && ! changing" class="xkit-env-summary">
				<span class="xkit-env-summary__item">
					<span class="xkit-env-summary__key">{{ t( 'Environment' ) }}</span>
					<span class="xkit-env-summary__value">{{ assignment.label }}</span>
				</span>
				<span class="xkit-env-summary__item">
					<span class="xkit-env-summary__key">{{ t( 'Role' ) }}</span>
					<span class="xkit-env-summary__value">{{ roleLabel( assignment.role ) }}</span>
				</span>
				<span class="xkit-env-summary__item xkit-env-summary__item--slot">
					<span class="xkit-env-summary__key">{{ t( 'Slot' ) }}</span>
					<span class="xkit-env-summary__value">{{ assignment.slot }}</span>
				</span>
				<button
					v-if="view.canChange"
					type="button"
					class="xkit-btn xkit-btn--small"
					:disabled="syncRunning || acting"
					@click="beginSwitch"
				>
					{{ t( 'Change environment' ) }}
				</button>
				<button
					v-if="view.canDisconnect"
					type="button"
					class="xkit-btn xkit-btn--small xkit-btn--danger"
					:disabled="view.disconnectDisabled"
					@click="openDisconnect"
				>
					{{ t( 'Disconnect environment' ) }}
				</button>
			</div>
			<div v-if="view.assigned && ! assignment.analytics_eligible && ! changing" class="xkit-env-actions__hint">
				{{ t( 'Search Analytics is available only on Main / Production.' ) }}
			</div>
			<div v-if="view.canDisconnect && syncRunning && ! changing" class="xkit-env-actions__hint">
				{{ t( 'Wait for the current product sync to finish before disconnecting.' ) }}
			</div>

			<div v-if="view.canChange && ( ! view.assigned || changing )">
				<div v-if="loadingSlots" class="xkit-field__hint">{{ t( 'Loading environments…' ) }}</div>
				<fieldset v-else class="xkit-env-list">
					<legend>{{ copiedSite ? t( 'Reconnect copy to' ) : ( view.assigned ? t( 'Switch to' ) : t( 'Select environment' ) ) }}</legend>
					<label
						v-for="slot in slots"
						:key="slot.slot"
						class="xkit-env-card"
						:class="{
							'is-current': slot.slot === assignment?.slot && ! copiedSite,
							'is-disabled': acting || syncRunning || isSlotUnavailable( slot ),
							'is-selected': selectedSlot === slot.slot,
						}"
					>
						<input
							v-model.number="selectedSlot"
							type="radio"
							:name="view.assigned ? 'xfacets-switch-index-slot' : 'xfacets-claim-index-slot'"
							:value="slot.slot"
							:disabled="acting || syncRunning || isSlotUnavailable( slot )"
						/>
						<span class="xkit-env-card__mark" aria-hidden="true"></span>
						<span class="xkit-env-card__top">
							<span class="xkit-env-card__name">{{ slot.label }}</span>
							<span class="xkit-env-tag" :class="slot.role === 'main' ? 'xkit-env-tag--main' : 'xkit-env-tag--secondary'">
								{{ roleLabel( slot.role ) }}
							</span>
							<span v-if="slot.slot === assignment?.slot" class="xkit-env-tag xkit-env-tag--current">{{ copiedSite ? t( 'Source site' ) : t( 'Current' ) }}</span>
							<span class="xkit-env-state" :class="slotStateClass( slot )">
								<span class="xkit-env-state__dot" aria-hidden="true"></span>{{ connectionStateLabel( slot ) }}
							</span>
						</span>
						<span class="xkit-env-card__meta">{{ slot.site_url || t( 'No site assigned' ) }}</span>
						<span v-if="copiedSite && isSameSiteSlot( slot ) && slot.slot !== assignment?.slot" class="xkit-env-card__hint">{{ t( 'This slot is registered for this site and can be reconnected.' ) }}</span>
						<span v-else-if="isOccupiedTarget( slot )" class="xkit-env-card__hint">{{ t( 'In use by another installation.' ) }}</span>
						<span v-else-if="slot.connection_state === 'error'" class="xkit-env-card__hint">{{ t( 'Unavailable until its status is resolved. Refresh to recheck.' ) }}</span>
						<span v-if="! slot.analytics_eligible" class="xkit-env-card__hint">{{ t( 'Search Analytics is available only on Main / Production.' ) }}</span>
					</label>
				</fieldset>

				<div class="xkit-env-actions">
					<button type="button" class="xkit-btn" :disabled="loadingSlots || acting" @click="loadSlots()">{{ t( 'Refresh environments' ) }}</button>
					<button v-if="view.assigned && ! copiedSite" type="button" class="xkit-btn" :disabled="acting" @click="cancelSwitch">{{ t( 'Cancel' ) }}</button>
					<button
						type="button"
						class="xkit-btn xkit-btn--primary"
						:disabled="! selectedSlot || loadingSlots || acting || syncRunning"
						@click="requestEnvironmentChange"
					>
						{{ acting ? t( 'Saving…' ) : ( copiedSite ? t( 'Reconnect this copy' ) : ( view.assigned ? t( 'Switch environment' ) : t( 'Use environment' ) ) ) }}
					</button>
					<span v-if="view.assigned" class="xkit-env-actions__hint">{{ copiedSite ? t( 'Reconnecting leaves the source site in its slot and requires a full product sync here.' ) : t( 'Switching asks for confirmation and marks the new index as needing a full product sync.' ) }}</span>
					<span v-else-if="'disconnected' === view.state" class="xkit-env-actions__hint">{{ t( 'Connecting again gives this site a new installation identity, requires a full product sync, and AI agent (MCP) access must be approved again.' ) }}</span>
				</div>
				<div v-if="syncRunning" class="xkit-env-actions__hint">{{ t( 'Wait for the current product sync to finish before changing environments.' ) }}</div>
			</div>
		</div>
	</div>

	<Modal
		v-model="switchDialogOpen"
		:title="copiedSite ? t( 'Reconnect database copy?' ) : t( 'Switch environment?' )"
		:eyebrow="t( 'Environment / Index slot' )"
		:close-label="t( 'Close' )"
	>
		<p>{{ copiedSite ? t( 'The original site will keep its slot. This copy will receive a new installation identity and must complete a full product sync in the target slot.' ) : t( 'The target product index will be rebuilt from scratch. Complete a full product sync before relying on it.' ) }}</p>
		<div v-if="assignment && selectedSlotData" class="xkit-env-switch-summary">
			<span>
				<small>{{ t( 'Current' ) }}</small>
				<strong>{{ assignment.label }}</strong>
				<em>{{ roleLabel( assignment.role ) }}</em>
			</span>
			<b aria-hidden="true">&rarr;</b>
			<span>
				<small>{{ t( 'Target' ) }}</small>
				<strong>{{ selectedSlotData.label }}</strong>
				<em>{{ roleLabel( selectedSlotData.role ) }}</em>
			</span>
		</div>
		<XkitMessage
			v-if="! copiedSite && assignment?.analytics_eligible && selectedSlotData && ! selectedSlotData.analytics_eligible"
			tone="warning"
			:title="t( 'Search Analytics will not be available' )"
			:detail="t( 'Search Analytics is available only on Main / Production.' )"
		/>
		<template #footer>
			<span class="xkit-panel__spacer"></span>
			<button type="button" class="xkit-btn xkit-btn--small" :disabled="acting" @click="switchDialogOpen = false">{{ t( 'Cancel' ) }}</button>
			<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" :disabled="acting" @click="confirmEnvironmentSwitch">
				{{ acting ? t( 'Saving…' ) : ( copiedSite ? t( 'Reconnect copy and require full sync' ) : t( 'Switch and require full sync' ) ) }}
			</button>
		</template>
	</Modal>

	<Modal
		v-model="disconnectDialogOpen"
		:title="t( 'Disconnect environment?' )"
		:eyebrow="t( 'Environment / Index slot' )"
		:close-label="t( 'Close' )"
		contain-focus
	>
		<p v-if="assignment">{{ `${ assignment.label } (${ t( 'Slot' ) } ${ assignment.slot })` }}</p>
		<ul class="xfacets-disconnect-effects">
			<li>{{ t( 'This site will use WordPress filtering instead of the managed index.' ) }}</li>
			<li>{{ t( 'Managed product indexing and Search Analytics collection stop on this site.' ) }}</li>
			<li>{{ t( 'The slot becomes available to another installation.' ) }}</li>
			<li>{{ t( 'Indexed products, synonym rules and Search Analytics data already stored stay in place. Nothing is reset or deleted.' ) }}</li>
			<li>{{ t( 'The installation that uses this slot next must complete its own full product sync.' ) }}</li>
		</ul>
		<XkitMessage
			v-if="assignment?.analytics_eligible"
			tone="warning"
			:title="t( 'This is Main / Production' )"
			:detail="t( 'Search Analytics data already collected stays stored, but this site stops collecting it. Another installation can use Main only after its own full product sync.' )"
		/>
		<template #footer>
			<span class="xkit-panel__spacer"></span>
			<button type="button" class="xkit-btn xkit-btn--small" :disabled="acting" @click="disconnectDialogOpen = false">{{ t( 'Cancel' ) }}</button>
			<button type="button" class="xkit-btn xkit-btn--danger xkit-btn--small" :disabled="acting" @click="confirmDisconnect">
				{{ acting ? t( 'Disconnecting…' ) : t( 'Disconnect environment' ) }}
			</button>
		</template>
	</Modal>

	<Modal
		v-model="reconfirmDialogOpen"
		:title="t( 'Confirm disconnect again?' )"
		:eyebrow="t( 'Environment / Index slot' )"
		:close-label="t( 'Close' )"
		contain-focus
	>
		<XkitMessage
			tone="warning"
			:title="t( 'The earlier attempt may already have released the slot' )"
			:detail="t( 'Another copy of this site with the same installation identity may have claimed it again since then. This new confirmation would release that assignment too.' )"
		/>
		<p>{{ t( 'This confirmation uses the environment list loaded just now.' ) }}</p>
		<template #footer>
			<span class="xkit-panel__spacer"></span>
			<button type="button" class="xkit-btn xkit-btn--small" :disabled="acting" @click="reconfirmDialogOpen = false">{{ t( 'Cancel' ) }}</button>
			<button type="button" class="xkit-btn xkit-btn--danger xkit-btn--small" :disabled="acting" @click="confirmReconfirm">
				{{ acting ? t( 'Disconnecting…' ) : t( 'Disconnect again' ) }}
			</button>
		</template>
	</Modal>
	<div class="xkit-savebar">
		<button v-if="! isFreeMode" type="button" class="xkit-btn" :disabled="checkingConnection" @click="emit( 'test-connection' )">
			{{ checkingConnection ? t( 'Checking…' ) : t( 'Test Connection' ) }}
		</button>
		<button type="submit" class="xkit-btn xkit-btn--primary">{{ t( 'Save Changes' ) }}</button>
	</div>
</template>

<script setup>
// The Connection tab of Elastic Server. The parent wraps it in the native settings form, which saves
// only the batch size; the environment actions run over AJAX and never submit that form.
//
// The environment state is the coordinator's browser-safe projection (XFT-197). Every response,
// success or typed error, may carry it and the current assignment; both are applied as given, so a
// null assignment clears a stale one. Pending actions are offered only as the projection permits,
// and only on an explicit click: nothing here retries, re-confirms or reclaims by itself. When the
// outcome of a mutating request is not observed, the tab shows nothing as confirmed and offers no
// change until a read-only list reports the projection again.
import { computed, onMounted, ref } from 'vue'
import Modal from '@/components/admin/Modal.vue'
import XkitMessage from '@/components/admin/Message.vue'
import { postAction } from '@/api/admin-api'
import { ENVIRONMENT_ACTIONS, applyEnvironmentResponse, applyMutationResponse, disconnectRequest, environmentView, normalizeEnvironment, reconfirmRequest } from './environment-actions'

const props = defineProps( {
	es: { type: Object, required: true },
	config: { type: Object, required: true },
	t: { type: Function, required: true },
	elasticAvailable: { type: Boolean, required: true },
	checkingConnection: { type: Boolean, required: true },
} )

const emit = defineEmits( [ 'check-connection', 'test-connection' ] )
const assignment = ref( props.es.index_slot?.assignment || null )
const environment = ref( normalizeEnvironment( props.es.index_slot?.environment ) )
const registry = ref( null )
const selectedSlot = ref( null )
const loadingSlots = ref( false )
const acting = ref( false )
const changing = ref( false )
const switchDialogOpen = ref( false )
const disconnectDialogOpen = ref( false )
const reconfirmDialogOpen = ref( false )
const reconfirmRevision = ref( null )
const slotError = ref( '' )
const copiedSite = ref( false )
const currentSiteUrl = ref( '' )
const isFreeMode = computed( () => props.config.navigation?.plan === 'free' )
const canManage = computed( () => Boolean( props.es.index_slot?.can_manage ) )
const syncRunning = computed( () => Boolean( props.es.index_slot?.sync_running ) )
const slots = computed( () => registry.value?.slots || [] )
const selectedSlotData = computed( () => slots.value.find( ( slot ) => slot.slot === selectedSlot.value ) || null )
const sourceSiteUrl = computed( () => slots.value.find( ( slot ) => slot.slot === assignment.value?.slot )?.site_url || '' )
const view = computed( () => environmentView( {
	environment: environment.value,
	assignment: assignment.value,
	copiedSite: copiedSite.value,
	canManage: canManage.value,
	syncRunning: syncRunning.value,
	busy: acting.value || loadingSlots.value,
	hasRegistry: Boolean( registry.value ),
} ) )
const recoveryNeedsLicense = computed( () => ! canManage.value && [ 'pending', 'claiming', 'reconnecting' ].includes( view.value.recovery?.kind ) && ! view.value.recovery?.authorityChanged )
const assignmentMessage = computed( () => {
	if ( assignment.value?.requires_full_sync ) {
		return props.t( 'The environment changed. Complete a full product sync before relying on this index.' )
	}
	if ( changing.value ) {
		return `${ props.t( 'Currently indexing into' ) } ${ assignment.value?.label || '' }. ${ props.t( 'Switching rebuilds the product index from scratch.' ) }`
	}
	return props.t( 'The assigned environment is read-only. Use Change environment for an explicit switch.' )
} )

const recoveryMessage = computed( () => {
	const recovery = view.value.recovery
	const slot = recovery?.slot ? ` ${ props.t( 'Slot' ) } ${ recovery.slot }.` : ''
	switch ( recovery?.kind ) {
		case 'pending':
			return recovery.ambiguous
				? { tone: 'warning', title: props.t( 'Disconnect not confirmed' ), detail: props.t( 'The disconnect request may have reached the managed service, but no definitive answer arrived. This site uses WordPress filtering until it is resolved. Retry sends exactly the same request.' ) + slot }
				: { tone: 'warning', title: props.t( 'Disconnect not sent' ), detail: props.t( 'No disconnect request has left this site. This site uses WordPress filtering until you send it or keep the environment.' ) + slot }
		case 'claiming':
		case 'reconnecting':
			if ( recovery.phase && 'sending' !== recovery.phase ) {
				return { tone: 'warning', title: props.t( 'Environment change not finished' ), detail: props.t( 'The managed service accepted the change. Retry finishes it on this site.' ) + slot }
			}
			return 'reconnecting' === recovery.kind
				? { tone: 'warning', title: props.t( 'Copy reconnection not confirmed' ), detail: props.t( 'The reconnection request may have reached the managed service. Retry sends exactly the same request. This site uses WordPress filtering until it is resolved.' ) + slot }
				: { tone: 'warning', title: props.t( 'Environment selection not confirmed' ), detail: props.t( 'The request to use this environment may have reached the managed service. Retry sends exactly the same request; Check ownership asks the service without changing anything. This site uses WordPress filtering until it is resolved.' ) + slot }
		case 'unobserved':
			return { tone: 'warning', title: props.t( 'Outcome of the last environment action unknown' ), detail: props.t( 'The request may or may not have changed the environment, so no environment change is offered until the current state is read again. Nothing is retried automatically.' ) }
		case 'disconnected':
			return { tone: 'info', title: props.t( 'Environment disconnected' ), detail: props.t( 'This site uses WordPress filtering. Its former slot can be used by another installation. Select an available environment below to connect again.' ) }
		default:
			return { tone: 'error', title: props.t( 'Environment state unavailable' ), detail: props.t( 'The environment state could not be read safely, so no environment change is offered. Reload the page; contact support if it persists.' ) }
	}
} )

const serverBanner = computed( () => {
	if ( 'unobserved' === view.value.state ) {
		return { tone: 'warning', title: props.t( 'Environment state not confirmed' ), detail: props.t( 'The outcome of the last environment action is unknown.' ) }
	}
	if ( copiedSite.value ) {
		return { tone: 'error', title: props.t( 'Environment conflict' ), detail: props.t( 'This copy cannot use the source site’s assigned slot. Reconnect it below.' ) }
	}
	// A pending, disconnected or unreadable environment is never presented as a live connection,
	// whatever status was cached before it.
	if ( ! view.value.assigned && 'unassigned' !== view.value.state ) {
		return 'disconnected' === view.value.state || view.value.recovery?.kind === 'pending' || view.value.recovery?.kind === 'claiming' || view.value.recovery?.kind === 'reconnecting'
			? { tone: 'info', title: props.t( 'Using WordPress filtering' ), detail: props.t( 'No managed environment is in use on this site.' ) }
			: { tone: 'error', title: props.t( 'Environment state unavailable' ), detail: '' }
	}
	if ( isFreeMode.value && ! view.value.recovery ) {
		return { tone: 'info', title: props.t( 'Using free local WordPress filtering' ), detail: props.t( 'No Managed Elasticsearch license is active on this site. Activate a license to connect a dedicated search environment.' ) }
	}
	const status = props.es.status
	if ( props.checkingConnection || status.state === 'checking' ) {
		return { tone: 'info', title: props.t( 'Checking managed gateway…' ), detail: '' }
	}
	if ( status.state === 'connected' && view.value.assigned ) {
		return { tone: 'success', title: props.t( 'Managed gateway connected' ), detail: props.t( 'The assigned environment is ready to handle indexes.' ) }
	}
	if ( status.state === 'unauthorized' ) {
		return { tone: 'warning', title: props.t( 'Authorization failed' ), detail: props.t( 'The managed service rejected this installation entitlement.' ) }
	}
	if ( status.state === 'down' ) {
		return { tone: 'error', title: props.t( 'Server unavailable' ), detail: status.message || '' }
	}
	if ( status.state === 'check_failed' ) {
		return { tone: 'warning', title: props.t( 'Could not check the connection' ), detail: status.message || '' }
	}
	return { tone: 'info', title: props.t( 'Environment required' ), detail: props.t( 'Select a managed environment before testing the connection.' ) }
} )

function roleLabel( role ) {
	return role === 'main' ? props.t( 'Main / Production' ) : props.t( 'Secondary' )
}

function isOccupiedTarget( slot ) {
	return slot.slot !== assignment.value?.slot && ! ( copiedSite.value && isSameSiteSlot( slot ) ) && [ 'connected', 'switching', 'sync_required' ].includes( slot.connection_state )
}

function isSlotUnavailable( slot ) {
	return slot.slot === assignment.value?.slot || ( slot.connection_state !== 'unassigned' && ! ( copiedSite.value && isSameSiteSlot( slot ) && [ 'connected', 'sync_required' ].includes( slot.connection_state ) ) )
}

function isSameSiteSlot( slot ) {
	return Boolean( currentSiteUrl.value && slot.site_url && slot.site_url.toLowerCase().replace( /\/$/, '' ) === currentSiteUrl.value.toLowerCase().replace( /\/$/, '' ) )
}

function connectionStateLabel( slot ) {
	if ( isOccupiedTarget( slot ) ) {
		return props.t( 'In use' )
	}

	return props.t( {
		unassigned: 'Available',
		connected: 'Connected',
		switching: 'Switching',
		sync_required: 'Full sync required',
		error: 'Error',
	}[ slot.connection_state ] || slot.connection_state )
}

function slotStateClass( slot ) {
	return `xkit-env-state--${ {
		unassigned: 'available',
		connected: 'connected',
		switching: 'sync',
		sync_required: 'sync',
		error: 'error',
	}[ slot.connection_state ] || 'neutral' }`
}

/** Show the environment and assignment a response carries; absent keys keep what is shown. */
function applyResponse( data ) {
	const next = applyEnvironmentResponse( { assignment: assignment.value, environment: environment.value }, data )
	assignment.value = next.assignment
	environment.value = next.environment
	if ( props.es.index_slot ) {
		props.es.index_slot.assignment = next.assignment
		props.es.index_slot.environment = next.environment
	}
}

/**
 * @param {boolean} keepError Keep the error of the action this refresh follows.
 * @returns {Promise<boolean>} Whether a fresh list is now displayed.
 */
async function loadSlots( keepError = false ) {
	if ( ! canManage.value || loadingSlots.value ) {
		return false
	}

	loadingSlots.value = true
	if ( ! keepError ) {
		slotError.value = ''
	}
	try {
		const data = await postAction( props.config, 'xfacets_list_index_slots' )
		registry.value = data.registry
		copiedSite.value = Boolean( data.copied_site )
		currentSiteUrl.value = data.current_site_url || ''
		applyResponse( data )
		if ( copiedSite.value ) {
			changing.value = true
		}
		const selected = data.registry.slots.find( ( slot ) => slot.slot === selectedSlot.value )
		if ( selected && isSlotUnavailable( selected ) ) {
			selectedSlot.value = null
		}
		return true
	} catch ( error ) {
		applyResponse( error?.data )
		slotError.value = ( keepError && slotError.value ) || error?.message || props.t( 'The environments could not be loaded.' )
		return false
	} finally {
		loadingSlots.value = false
	}
}

function beginSwitch() {
	changing.value = true
	selectedSlot.value = null
	if ( ! registry.value ) {
		loadSlots()
	}
}

function cancelSwitch() {
	changing.value = false
	selectedSlot.value = null
	switchDialogOpen.value = false
	slotError.value = ''
}

function requestEnvironmentChange() {
	if ( ! selectedSlotData.value || isSlotUnavailable( selectedSlotData.value ) ) {
		return
	}
	if ( view.value.assigned ) {
		switchDialogOpen.value = true
		return
	}
	applyEnvironment()
}

function confirmEnvironmentSwitch() {
	switchDialogOpen.value = false
	applyEnvironment()
}

/**
 * Show the result of a mutating request. Without an observed projection the environment becomes
 * `unobserved`: the last confirmed assignment no longer proves anything, so none is shown.
 */
function applyMutation( data, failed ) {
	const next = applyMutationResponse( { assignment: assignment.value, environment: environment.value }, data, failed )
	applyResponse( next )
	if ( 'unobserved' === next.environment.state ) {
		copiedSite.value = false
		changing.value = false
		selectedSlot.value = null
	}
}

/**
 * Send one explicit environment request and show whatever state it reports, then reload the list.
 * A failure is shown as is: it is never retried here.
 *
 * @returns {Promise<boolean>} Whether the request succeeded with an observed outcome.
 */
async function sendEnvironmentRequest( action, data = {} ) {
	const unreadable = props.t( 'The answer to this environment action could not be read, so its outcome is unknown.' )
	acting.value = true
	slotError.value = ''
	try {
		applyMutation( await postAction( props.config, action, data ), false )
		if ( 'unobserved' === environment.value.state ) {
			slotError.value = unreadable
			return false
		}
		return true
	} catch ( error ) {
		applyMutation( error?.data, true )
		// A typed refusal keeps its own message; anything unread gets the explicit "unknown" one.
		slotError.value = ( error?.data?.message && error.message ) || unreadable
		return false
	} finally {
		acting.value = false
	}
}

async function applyEnvironment() {
	if ( ! selectedSlot.value || ! selectedSlotData.value || isSlotUnavailable( selectedSlotData.value ) || ! registry.value || acting.value || ! view.value.canChange ) {
		return
	}

	const isSwitch = view.value.assigned
	const sent = await sendEnvironmentRequest(
		copiedSite.value ? 'xfacets_reconnect_index_slot_copy' : ( isSwitch ? 'xfacets_switch_index_slot' : 'xfacets_claim_index_slot' ),
		{
			slot: String( selectedSlot.value ),
			revision: String( registry.value.revision ),
			...( isSwitch ? { confirmation: copiedSite.value ? 'reconnect-copy-and-full-sync' : 'switch-and-full-sync' } : {} ),
		}
	)
	if ( sent ) {
		changing.value = false
		selectedSlot.value = null
	}
	await refreshAfterChange()
}

function openDisconnect() {
	if ( ! view.value.canDisconnect || view.value.disconnectDisabled ) {
		return
	}
	slotError.value = ''
	disconnectDialogOpen.value = true
}

async function confirmDisconnect() {
	if ( acting.value || ! view.value.canDisconnect || ! registry.value ) {
		return
	}
	const request = disconnectRequest( assignment.value, registry.value )
	disconnectDialogOpen.value = false
	await sendEnvironmentRequest( ENVIRONMENT_ACTIONS.disconnect, request )
	changing.value = false
	await refreshAfterChange()
}

/** Retry, ownership check, Keep or Cancel of the pending action, exactly as the backend allows. */
async function runRecovery( kind ) {
	if ( acting.value || ! view.value.recovery?.actions[ kind ] ) {
		return
	}
	await sendEnvironmentRequest( ENVIRONMENT_ACTIONS[ kind ] )
	await refreshAfterChange()
}

/** A new explicit confirmation: first a fresh list and revision, then the ambiguity warning. */
async function beginReconfirm() {
	if ( acting.value || ! view.value.recovery?.actions.reconfirm ) {
		return
	}
	reconfirmRevision.value = null
	if ( await loadSlots() && view.value.recovery?.actions.reconfirm ) {
		reconfirmRevision.value = registry.value.revision
		reconfirmDialogOpen.value = true
	}
}

async function confirmReconfirm() {
	if ( acting.value || null === reconfirmRevision.value || ! view.value.recovery?.actions.reconfirm ) {
		return
	}
	const request = reconfirmRequest( reconfirmRevision.value )
	reconfirmDialogOpen.value = false
	reconfirmRevision.value = null
	await sendEnvironmentRequest( ENVIRONMENT_ACTIONS.reconfirm, request )
	await refreshAfterChange()
}

/** Read-only follow-up of an explicit action: the list and the cached gateway status. */
async function refreshAfterChange() {
	emit( 'check-connection', true )
	await loadSlots( true )
}

onMounted( () => {
	if ( canManage.value ) {
		loadSlots()
	}
} )
</script>

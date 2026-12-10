<template>
	<Card
		class="xkit-syn"
		:title="t( 'Synonyms' )"
		:description="t( 'Teach the search engine that different words mean the same thing. Rules apply at query time, so a shopper searching couch also matches products titled sofa.' )"
	>
		<template #actions>
			<div class="xkit-syn__headactions">
				<button type="button" class="xkit-btn xkit-btn--small" :disabled="! supported" @click="importOpen = true">
					{{ t( 'Import CSV' ) }}
				</button>
				<a class="xkit-btn xkit-btn--small" :href="config.synonyms.export_url">{{ t( 'Export CSV' ) }}</a>
				<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" :disabled="! supported" @click="openAdd">
					<span aria-hidden="true">&#65291;</span>{{ t( 'Add synonym' ) }}
				</button>
			</div>
		</template>

		<XkitMessage
			v-if="! supported"
			tone="warning"
			:title="t( 'This server does not support managed synonyms.' )"
			:detail="`${ t( 'Synonyms require Elasticsearch' ) } ${ config.synonyms.min_version } ${ t( 'or newer.' ) }`"
		/>

		<template v-else>
			<div class="xkit-filterbar">
				<div class="xkit-selectwrap">
					<label for="xfacets-synonym-language">{{ t( 'Catalogue language' ) }}</label>
					<select id="xfacets-synonym-language" v-model="language">
						<option v-for="entry in languages" :key="entry.language" :value="entry.language">
							{{ entry.language.toUpperCase() }} — {{ entry.locale }}
						</option>
					</select>
				</div>
			</div>

			<XkitMessage
				tone="info"
				:title="t( 'Current environment only' )"
				:detail="t( 'New and deployed synonym rules affect only the current index slot. To promote tested rules to Main, export CSV here and import it manually on Main.' )"
			/>

			<div class="xkit-deploy" :class="{ 'is-pending': deploy.state === 'pending', 'is-error': deploy.state === 'error' }">
				<span class="xkit-deploy__dot" aria-hidden="true"></span>
				<div class="xkit-deploy__text">
					<strong>{{ deployTitle }}</strong>
					<span>{{ deployDetail }}</span>
				</div>
				<div class="xkit-deploy__action">
					<button
						type="button"
						class="xkit-btn xkit-btn--small"
						:disabled="deploying || ( deploy.state === 'live' && ! deploy.error )"
						@click="deployNow"
					>
						{{ deploying ? t( 'Deploying…' ) : t( 'Deploy to Elasticsearch' ) }}
					</button>
				</div>
			</div>

			<XkitMessage
				tone="info"
				:title="t( 'Synonyms apply to every Search facet using Elastic Search.' )"
				:detail="t( 'Title, excerpt and content pick them up immediately. Meta and taxonomy fields follow after the next full sync.' )"
			/>

			<XkitMessage v-if="notice" :tone="notice.tone" :title="notice.title" :detail="notice.detail" />

			<div v-show="! selection.length" class="xkit-filterbar">
				<div class="xkit-search">
					<span class="xkit-search__icon" aria-hidden="true">&#9906;</span>
					<label class="screen-reader-text" for="xfacets-synonym-search">{{ t( 'Search terms' ) }}</label>
					<input id="xfacets-synonym-search" v-model="filters.search" type="search" :placeholder="t( 'Search terms…' )" />
				</div>
				<div class="xkit-selectwrap">
					<label class="screen-reader-text" for="xfacets-synonym-type">{{ t( 'Type' ) }}</label>
					<select id="xfacets-synonym-type" v-model="filters.type">
						<option value="">{{ t( 'All types' ) }}</option>
						<option value="equivalent">{{ t( 'Equivalent' ) }}</option>
						<option value="directional">{{ t( 'Directional' ) }}</option>
					</select>
				</div>
				<div class="xkit-selectwrap">
					<label class="screen-reader-text" for="xfacets-synonym-status">{{ t( 'Status' ) }}</label>
					<select id="xfacets-synonym-status" v-model="filters.status">
						<option value="">{{ t( 'All statuses' ) }}</option>
						<option value="active">{{ t( 'Active' ) }}</option>
						<option value="pending">{{ t( 'Pending' ) }}</option>
						<option value="rejected">{{ t( 'Rejected' ) }}</option>
						<option value="disabled">{{ t( 'Disabled' ) }}</option>
					</select>
				</div>
				<p class="xkit-filterbar__hint">
					<strong>{{ total }}</strong> {{ t( total === 1 ? 'rule' : 'rules' ) }}
				</p>
			</div>

			<div v-if="selection.length" class="xkit-bulkbar">
				<span class="xkit-bulkbar__count">
					{{ selection.length }} {{ t( selection.length === 1 ? 'rule selected' : 'rules selected' ) }}
				</span>
				<div class="xkit-bulkbar__actions">
					<button type="button" class="xkit-btn xkit-btn--small" :disabled="busy" @click="toggleSelected( true )">{{ t( 'Enable' ) }}</button>
					<button type="button" class="xkit-btn xkit-btn--small" :disabled="busy" @click="toggleSelected( false )">{{ t( 'Disable' ) }}</button>
					<button type="button" class="xkit-btn xkit-btn--small xkit-btn--danger" :disabled="busy" @click="deleteSelected">{{ t( 'Delete' ) }}</button>
					<button type="button" class="xkit-btn xkit-btn--small" @click="selection = []">{{ t( 'Cancel' ) }}</button>
				</div>
			</div>

			<SynonymsTable
				v-if="rules.length"
				:rules="rules"
				:selected="selection"
				:overlaps="overlaps"
				:revision="deploy.revision"
				:deployed-revision="deploy.deployed_revision"
				:t="t"
				@select="onSelect"
				@select-page="onSelectPage"
				@edit="openEdit"
				@delete="deleteOne"
			/>

			<div v-else class="xkit-empty">
				<strong>{{ hasFilters ? t( 'No synonyms match this filter' ) : t( 'No synonyms yet' ) }}</strong>
				{{ hasFilters ? t( 'Clear the filters, or add a rule.' ) : t( 'Add your first rule, or import a CSV.' ) }}
				<div class="xkit-empty__actions">
					<button v-if="hasFilters" type="button" class="xkit-btn xkit-btn--small" @click="clearFilters">{{ t( 'Clear filters' ) }}</button>
					<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" @click="openAdd">{{ t( 'Add synonym' ) }}</button>
				</div>
			</div>

			<div v-if="rules.length" class="xkit-tablefoot">
				<p class="xkit-tablefoot__count">
					{{ t( 'Showing' ) }} <strong>{{ rangeStart }}&ndash;{{ rangeEnd }}</strong> {{ t( 'of' ) }} <strong>{{ total }}</strong>
				</p>
				<div class="xkit-perpage">
					<label for="xfacets-synonym-perpage">{{ t( 'Rows per page' ) }}</label>
					<select id="xfacets-synonym-perpage" v-model.number="perPage">
						<option v-for="size in [ 25, 50, 100 ]" :key="size" :value="size">{{ size }}</option>
					</select>
				</div>
				<nav class="xkit-pagination" :aria-label="t( 'Synonyms pagination' )">
					<button type="button" class="xkit-pagination__btn" :disabled="page <= 1" :aria-label="t( 'Previous page' )" @click="goTo( page - 1 )">&lsaquo;</button>
					<template v-for="item in pageButtons" :key="item.key">
						<span v-if="item.gap" class="xkit-pagination__gap">&hellip;</span>
						<button
							v-else
							type="button"
							class="xkit-pagination__btn"
							:class="{ 'is-active': item.value === page }"
							:aria-current="item.value === page ? 'page' : undefined"
							@click="goTo( item.value )"
						>{{ item.value }}</button>
					</template>
					<button type="button" class="xkit-pagination__btn" :disabled="page >= pages" :aria-label="t( 'Next page' )" @click="goTo( page + 1 )">&rsaquo;</button>
				</nav>
			</div>
		</template>
	</Card>

	<Card
		v-if="supported"
		:title="t( 'How synonyms work' )"
		:description="t( 'Two rule types, one global list. Both are expanded when the query is analyzed.' )"
	>
		<div class="xkit-syn-help">
			<div class="xkit-syn-help__item">
				<h3>{{ t( 'Equivalent' ) }}</h3>
				<p>{{ t( 'Every term matches every other term, in both directions. Use it for words that genuinely mean the same thing to a shopper.' ) }}</p>
				<code>sofa, couch, settee</code>
			</div>
			<div class="xkit-syn-help__item">
				<h3>{{ t( 'Directional' ) }}</h3>
				<p>{{ t( 'The left side expands into the right side, but not the reverse. Use it for brand names that should also find a category.' ) }}</p>
				<code>iphone =&gt; apple, smartphone</code>
			</div>
			<div class="xkit-syn-help__item">
				<h3>{{ t( 'No re-index' ) }}</h3>
				<p>{{ t( 'Rules live in the search analyzer, not in the index. Deploying reloads the analyzer, so results change on the next query.' ) }}</p>
			</div>
			<div class="xkit-syn-help__item">
				<h3>{{ t( 'Multi-word caveat' ) }}</h3>
				<p>{{ t( 'Multi-word synonyms behave correctly for regular matching, but can interact oddly with phrase matching. Prefer single words where you can.' ) }}</p>
				<code>ultra hd, uhd, 4k</code>
			</div>
		</div>
	</Card>

	<SynonymEditor
		v-model="editorOpen"
		:rule="editingRule"
		:overlap-count="editingOverlapCount"
		:saving="busy"
		:error="editorError"
		:notice="editorNotice"
		:source="editorSource"
		:t="t"
		@save="saveRule"
		@delete="deleteFromEditor"
	/>

	<SynonymImportDialog
		v-model="importOpen"
		:importing="importing"
		:summary="importSummary"
		:error="importError"
		:columns="config.synonyms.csv_columns"
		:t="t"
		@import="runImport"
	/>
</template>

<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue'
import Card from '@/components/admin/Card.vue'
import XkitMessage from '@/components/admin/Message.vue'
import SynonymEditor from '@/apps/admin/elastic-server/SynonymEditor.vue'
import SynonymImportDialog from '@/apps/admin/elastic-server/SynonymImportDialog.vue'
import SynonymsTable from '@/apps/admin/elastic-server/SynonymsTable.vue'
import { postAction } from '@/api/admin-api'
import { synonymTermProblem } from './zero-result-synonym'

const props = defineProps( {
	initial: { type: Object, required: true },
	config: { type: Object, required: true },
	t: { type: Function, required: true },
} )

const supported = ref( !! props.initial.supported )
const rules = ref( props.initial.rules || [] )
const total = ref( props.initial.total || 0 )
const pages = ref( props.initial.pages || 1 )
const page = ref( props.initial.page || 1 )
const perPage = ref( props.initial.per_page || props.config.synonyms.per_page )
const overlaps = ref( props.initial.overlaps || {} )
const deploy = ref( props.initial.deploy || { state: 'live', revision: 0, deployed_revision: 0, error: '' } )
const language = ref( props.initial.language || '' )
const languages = ref( props.initial.languages || [] )

const filters = reactive( { search: '', type: '', status: '' } )
const selection = ref( [] )
// Requests overlap — a debounced search, a page size, a language switch, a save — and may
// answer out of order. The tab is busy while any request is outstanding. Only the newest read may
// replace the list, and a confirmed write outranks every read that was already on its way, since
// the server may have run that read before the write. See track().
const pending = ref( 0 )
const busy = computed( () => pending.value > 0 )
let latestRequest = 0
let latestRead = 0
let latestWrite = 0
let writeBarrier = 0
let refreshAfterWrite = false
const deploying = ref( false )
const notice = ref( null )

const editorOpen = ref( false )
const editingRule = ref( null )
const editorError = ref( '' )
// The catalogue language the open rule saves into, fixed when the editor opens.
const editorLanguage = ref( '' )
// The catalogue language a Zero Results row opened the editor for, and why a later row did not.
const editorSource = ref( null )
const editorNotice = ref( '' )

const importOpen = ref( false )
const importing = ref( false )
const importSummary = ref( null )
const importError = ref( '' )

const hasFilters = computed( () => !! ( filters.search || filters.type || filters.status ) )
const rangeStart = computed( () => ( page.value - 1 ) * perPage.value + 1 )
const rangeEnd = computed( () => Math.min( total.value, rangeStart.value + rules.value.length - 1 ) )
const editingOverlapCount = computed( () => ( editingRule.value ? ( overlaps.value[ editingRule.value.id ] || [] ).length : 0 ) )

const deployTitle = computed( () => {
	if ( deploy.value.state === 'error' ) {
		return props.t( 'The last deploy failed' )
	}

	return deploy.value.state === 'pending'
		? props.t( 'Changes are not live yet' )
		: props.t( 'All rules are live' )
} )

const deployDetail = computed( () => {
	if ( deploy.value.state === 'error' ) {
		return deploy.value.error
	}

	return deploy.value.state === 'pending'
		? props.t( 'Saved locally. Push them to the search analyzer to affect results — no re-index required.' )
		: props.t( 'The search analyzer matches the saved configuration.' )
} )

const pageButtons = computed( () => {
	const items = []
	let lastWasGap = false

	for ( let i = 1; i <= pages.value; i++ ) {
		if ( i === 1 || i === pages.value || Math.abs( i - page.value ) <= 1 ) {
			items.push( { key: `p${ i }`, value: i, gap: false } )
			lastWasGap = false
		} else if ( ! lastWasGap ) {
			items.push( { key: `g${ i }`, gap: true } )
			lastWasGap = true
		}
	}

	return items
} )

/** Arguments every request echoes back, so a mutation returns the page the admin is looking at. */
function listArgs( overrides = {} ) {
	return {
		language: language.value,
		search: filters.search,
		type: filters.type,
		status: filters.status,
		page: page.value,
		per_page: perPage.value,
		...overrides,
	}
}

function applyPayload( data ) {
	rules.value = data.rules || []
	total.value = data.total || 0
	pages.value = data.pages || 1
	page.value = data.page || 1
	perPage.value = data.per_page || perPage.value
	overlaps.value = data.overlaps || {}
	deploy.value = data.deploy || deploy.value
	language.value = data.language || language.value
	languages.value = data.languages || languages.value

	// Anything no longer on the page cannot be acted on, so keeping it selected would let a
	// bulk action hit rows the admin can no longer see.
	const visible = new Set( rules.value.map( ( rule ) => rule.id ) )
	selection.value = selection.value.filter( ( id ) => visible.has( id ) )
}

/** The list a request's arguments describe: language, filters and page. */
const VIEW_KEYS = [ 'language', 'search', 'type', 'status', 'page', 'per_page' ]

function showsCurrentView( args ) {
	const current = listArgs()

	return VIEW_KEYS.every( ( key ) => String( args[ key ] ) === String( current[ key ] ) )
}

/**
 * Run one request that answers with the list payload, and decide whether that payload may
 * replace what the tab shows.
 *
 * - A read applies only if it is the newest read and was issued after the last confirmed write.
 * - A confirmed write applies if it is the newest write and still describes the list on screen.
 *   Otherwise the tab reads its current list again once nothing is outstanding, so neither the
 *   write's result nor the merchant's newer filters are lost.
 *
 * @param {Object}   args  The request's list arguments.
 * @param {Function} send  Performs the request with `args` and resolves with the payload.
 * @param {boolean}  write Whether the request changes stored rules or their deploy state.
 * @returns {Promise<Object>} The payload, applied or not.
 */
async function track( args, send, write = false ) {
	const ticket = ++latestRequest
	if ( write ) {
		latestWrite = ticket
	} else {
		latestRead = ticket
	}
	pending.value++

	try {
		const payload = await send( args )
		if ( write ) {
			writeBarrier = latestRequest
			if ( ticket === latestWrite && showsCurrentView( args ) ) {
				applyPayload( payload )
			} else {
				refreshAfterWrite = true
			}
		} else if ( ticket === latestRead && ticket > writeBarrier ) {
			applyPayload( payload )
		}

		return payload
	} finally {
		pending.value--
		if ( ! pending.value && refreshAfterWrite ) {
			refreshAfterWrite = false
			request( 'xfacets_list_synonyms' )
		}
	}
}

async function request( action, data = {} ) {
	notice.value = null

	try {
		return await track(
			{ ...listArgs(), ...data },
			( args ) => postAction( props.config, action, args ),
			'xfacets_list_synonyms' !== action
		)
	} catch ( error ) {
		notice.value = { tone: 'error', title: error?.message || props.t( 'The request failed.' ), detail: '' }

		return null
	}
}

let searchTimer
watch(
	() => [ filters.search, filters.type, filters.status ],
	() => {
		clearTimeout( searchTimer )
		searchTimer = setTimeout( () => {
			page.value = 1
			selection.value = []
			request( 'xfacets_list_synonyms' )
		}, 250 )
	}
)

watch( perPage, () => {
	page.value = 1
	request( 'xfacets_list_synonyms' )
} )

watch( language, () => {
	page.value = 1
	selection.value = []
	filters.search = ''
	filters.type = ''
	filters.status = ''
	request( 'xfacets_list_synonyms' )
} )

function goTo( target ) {
	if ( target < 1 || target > pages.value || target === page.value ) {
		return
	}

	page.value = target
	request( 'xfacets_list_synonyms' )
}

function clearFilters() {
	filters.search = ''
	filters.type = ''
	filters.status = ''
}

function onSelect( id, checked ) {
	selection.value = checked
		? [ ...new Set( [ ...selection.value, id ] ) ]
		: selection.value.filter( ( item ) => item !== id )
}

function onSelectPage( checked ) {
	const ids = rules.value.map( ( rule ) => rule.id )

	selection.value = checked
		? [ ...new Set( [ ...selection.value, ...ids ] ) ]
		: selection.value.filter( ( id ) => ! ids.includes( id ) )
}

function openAdd() {
	editingRule.value = null
	editorError.value = ''
	editorLanguage.value = language.value
	editorSource.value = null
	editorNotice.value = ''
	editorOpen.value = true
}

function openEdit( id ) {
	editingRule.value = rules.value.find( ( rule ) => rule.id === id ) || null
	editorError.value = ''
	editorLanguage.value = language.value
	editorSource.value = null
	editorNotice.value = ''
	editorOpen.value = true
}

/**
 * Open a new rule for a Zero Results search, in that row's catalogue language.
 *
 * Nothing is saved: the merchant completes the rule and saves it through the normal editor. An
 * open editor keeps its draft, and a request in flight could still switch the language back, so
 * both refuse instead of replacing anything.
 *
 * @param {{ query: string, language: string }} request Validated report row.
 * @returns {string} `opened`, `busy` or `unavailable`.
 */
function openFromReport( { query, language: requested } = {} ) {
	if ( editorOpen.value ) {
		editorNotice.value = props.t( 'This rule is still open, so the Zero Results search was not added. Save or cancel it first.' )
		nextTick( () => document.getElementById( 'xfacets-synonym-terms' )?.focus() )

		return 'busy'
	}
	if ( busy.value || deploying.value || importOpen.value || importing.value ) {
		return 'busy'
	}

	const entry = supported.value ? languages.value.find( ( item ) => item.language === requested ) : null
	if ( ! entry || synonymTermProblem( query ) ) {
		return 'unavailable'
	}

	language.value = entry.language
	editingRule.value = { id: 0, type: 'equivalent', terms: [ query ], target: [] }
	editorError.value = ''
	editorLanguage.value = entry.language
	editorSource.value = { language: entry.language, locale: entry.locale }
	editorNotice.value = ''
	editorOpen.value = true

	return 'opened'
}

defineExpose( { openFromReport } )

async function saveRule( rule ) {
	editorError.value = ''

	// The rule belongs to the language it was opened in, whatever the list shows by now.
	const target = editorLanguage.value
	if ( ! languages.value.some( ( entry ) => entry.language === target ) ) {
		editorError.value = props.t( 'Select an active catalogue language.' )

		return
	}

	try {
		await track(
			{ ...listArgs(), language: target, rule: JSON.stringify( rule ) },
			( args ) => postAction( props.config, 'xfacets_save_synonym', args ),
			true
		)
		editorOpen.value = false
		// Show the language the rule was saved into: its Deploy is the one that makes it live.
		if ( language.value !== target ) {
			language.value = target
		}
		notice.value = { tone: 'success', title: props.t( 'Rule saved. Deploy to make it live.' ), detail: '' }
	} catch ( error ) {
		// Kept inside the panel: a validation message about the rule being edited is useless
		// behind a closed dialog.
		editorError.value = error?.message || props.t( 'The rule could not be saved.' )
	}
}

function deleteFromEditor( id ) {
	editorOpen.value = false
	deleteOne( id )
}

function deleteOne( id ) {
	if ( ! window.confirm( props.t( 'Delete this rule?' ) ) ) {
		return
	}

	request( 'xfacets_delete_synonyms', { ids: JSON.stringify( [ id ] ) } )
}

function deleteSelected() {
	if ( ! window.confirm( props.t( 'Delete the selected rules?' ) ) ) {
		return
	}

	request( 'xfacets_delete_synonyms', { ids: JSON.stringify( selection.value ) } )
}

function toggleSelected( enabled ) {
	request( 'xfacets_toggle_synonyms', {
		ids: JSON.stringify( selection.value ),
		enabled: enabled ? '1' : '0',
	} )
}

async function deployNow() {
	deploying.value = true
	notice.value = null

	try {
		await track( listArgs(), ( args ) => postAction( props.config, 'xfacets_deploy_synonyms', args ), true )
		notice.value = { tone: 'success', title: props.t( 'Search analyzer reloaded — synonyms are live.' ), detail: '' }
	} catch ( error ) {
		notice.value = { tone: 'error', title: props.t( 'The deploy failed' ), detail: error?.message || '' }
		// The server records the failure too, so refresh to pick up the stored error state.
		request( 'xfacets_list_synonyms' )
	} finally {
		deploying.value = false
	}
}

async function runImport( { file, mode } ) {
	importing.value = true
	importError.value = ''
	importSummary.value = null

	const args = listArgs()
	const body = new FormData()
	body.append( 'action', 'xfacets_import_synonyms' )
	body.append( '_xfacets_nonce', props.config.nonce )
	body.append( 'mode', mode )
	body.append( 'file', file )
	Object.entries( args ).forEach( ( [ key, value ] ) => body.append( key, value ) )

	try {
		const data = await track( args, async () => {
			// Not postAction: an upload has to go out as multipart, not urlencoded.
			const response = await fetch( props.config.ajax_url, { method: 'POST', credentials: 'same-origin', body } )
			const payload = await response.json()

			if ( ! response.ok || ! payload.success ) {
				throw new Error( payload?.data?.message || props.t( 'The import failed.' ) )
			}

			return payload.data
		}, true )

		importSummary.value = data.summary
	} catch ( error ) {
		importError.value = error?.message || props.t( 'The import failed.' )
	} finally {
		importing.value = false
	}
}
</script>

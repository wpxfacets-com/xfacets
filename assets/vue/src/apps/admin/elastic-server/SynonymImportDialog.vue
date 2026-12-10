<template>
	<Modal
		:model-value="modelValue"
		:title="t( 'Import synonyms from CSV' )"
		:eyebrow="t( 'Synonyms' )"
		:close-label="t( 'Close' )"
		@update:model-value="emit( 'update:modelValue', $event )"
	>
		<div
			class="xkit-dropzone"
			:class="{ 'is-over': dragging, 'has-file': !! file }"
			role="button"
			tabindex="0"
			@click="picker?.click()"
			@keydown.enter.prevent="picker?.click()"
			@keydown.space.prevent="picker?.click()"
			@dragover.prevent="dragging = true"
			@dragleave.prevent="dragging = false"
			@drop.prevent="onDrop"
		>
			<div class="xkit-dropzone__icon" aria-hidden="true">&uarr;</div>
			<strong>{{ file ? file.name : t( 'Drop a .csv file here, or click to browse' ) }}</strong>
			<span>{{ file ? fileMeta : t( 'UTF-8, comma delimited' ) }}</span>
		</div>
		<input ref="picker" type="file" accept=".csv,text/csv" class="screen-reader-text" @change="onPick" />

		<div class="xkit-field" style="margin-top: 18px;">
			<span class="xkit-field__label">{{ t( 'If a rule already exists' ) }}</span>
			<div class="xkit-seg">
				<label class="xkit-seg__opt">
					<input v-model="mode" type="radio" value="merge" />
					<span>
						<strong>{{ t( 'Merge' ) }}</strong>
						<em>{{ t( 'Add new rules, update matching ones. Existing rules are kept.' ) }}</em>
					</span>
				</label>
				<label class="xkit-seg__opt">
					<input v-model="mode" type="radio" value="replace" />
					<span>
						<strong>{{ t( 'Replace all' ) }}</strong>
						<em>{{ t( 'Delete every current rule first. This cannot be undone.' ) }}</em>
					</span>
				</label>
			</div>
		</div>

		<div class="xkit-csv-spec">
			<h3>{{ t( 'Expected columns' ) }}</h3>
			<pre>{{ sample }}</pre>
		</div>

		<XkitMessage v-if="error" tone="error" :title="error" />

		<XkitMessage
			v-if="summary"
			:tone="summary.rejected.length ? 'warning' : 'success'"
			:title="summaryTitle"
			:detail="summaryDetail"
		/>

		<div v-if="summary && summary.rejected.length" class="xkit-import-errors">
			<p v-for="row in summary.rejected.slice( 0, 8 )" :key="row.line">
				<strong>{{ t( 'Line' ) }} {{ row.line }}</strong> — {{ row.reason }}
			</p>
			<p v-if="summary.rejected.length > 8" class="xkit-import-errors__more">
				{{ summary.rejected.length - 8 }} {{ t( 'more rows were rejected.' ) }}
			</p>
		</div>

		<template #footer>
			<span class="xkit-panel__spacer"></span>
			<button type="button" class="xkit-btn xkit-btn--small" @click="emit( 'update:modelValue', false )">
				{{ summary ? t( 'Close' ) : t( 'Cancel' ) }}
			</button>
			<button
				type="button"
				class="xkit-btn xkit-btn--primary xkit-btn--small"
				:disabled="! file || importing"
				@click="emit( 'import', { file, mode } )"
			>
				{{ importing ? t( 'Importing…' ) : t( 'Validate & import' ) }}
			</button>
		</template>
	</Modal>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import Modal from '@/components/admin/Modal.vue'
import XkitMessage from '@/components/admin/Message.vue'

const props = defineProps( {
	modelValue: { type: Boolean, default: false },
	importing: { type: Boolean, default: false },
	summary: { type: Object, default: null },
	error: { type: String, default: '' },
	columns: { type: Array, default: () => [ 'type', 'terms', 'target', 'enabled' ] },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'update:modelValue', 'import' ] )

const picker = ref( null )
const file = ref( null )
const mode = ref( 'merge' )
const dragging = ref( false )

const sample = computed(
	() => `${ props.columns.join( ',' ) }
equivalent,"sofa, couch, settee",,1
directional,"iphone","apple, smartphone",1
equivalent,"4k, uhd, ultra hd",,0`
)

const fileMeta = computed( () => ( file.value ? `${ Math.max( 1, Math.round( file.value.size / 1024 ) ) } KB` : '' ) )

const summaryTitle = computed( () => {
	if ( ! props.summary ) {
		return ''
	}

	const { added, updated } = props.summary

	return `${ added } ${ props.t( 'added' ) }, ${ updated } ${ props.t( 'updated' ) }`
} )

const summaryDetail = computed( () => {
	if ( ! props.summary ) {
		return ''
	}

	const { skipped, rejected, total } = props.summary
	const parts = [ `${ skipped } ${ props.t( 'unchanged' ) }` ]

	if ( rejected.length ) {
		parts.push( `${ rejected.length } ${ props.t( 'rejected' ) }` )
	}

	parts.push( `${ total } ${ props.t( 'rules in total' ) }` )

	return parts.join( ' · ' )
} )

// Reopening the dialog after an import must not show the previous file as if it were queued.
watch(
	() => props.modelValue,
	( open ) => {
		if ( open ) {
			file.value = null
			dragging.value = false
		}
	}
)

function onPick( event ) {
	file.value = event.target.files?.[0] || null
}

function onDrop( event ) {
	dragging.value = false
	file.value = event.dataTransfer?.files?.[0] || null
}
</script>

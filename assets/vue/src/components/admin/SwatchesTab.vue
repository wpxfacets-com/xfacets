<template>
	<div class="xkit-swatches">
		<div class="xkit-facets-head">
			<div>
				<h2>{{ t( 'Swatches' ) }}</h2>
				<p>{{ t( 'Map product values to colors or images.' ) }}</p>
			</div>
			<button type="button" class="xkit-btn xkit-btn--primary xkit-btn--small" :disabled="library.swatches.length >= config.limits.swatches" @click="openEditor( null )">
				<span aria-hidden="true">＋</span> {{ t( 'Add swatch' ) }}
			</button>
		</div>

		<p class="xkit-swatches__scope">
			<strong>{{ t( 'Shared across all filter forms' ) }}</strong>
			<span>{{ t( 'Enable them in each checkbox or radio facet.' ) }}</span>
		</p>

		<Alert v-if="loadError" type="error">{{ loadError }}</Alert>
		<Alert v-if="notice" :type="notice.type">{{ notice.text }}</Alert>

		<div class="xkit-swatches__table-wrap">
			<table class="xkit-swatches__table">
				<thead>
					<tr>
						<th scope="col">{{ t( 'Swatch' ) }}</th>
						<th scope="col">{{ t( 'Type' ) }}</th>
						<th scope="col">{{ t( 'Mapped values' ) }}</th>
						<th scope="col"><span class="screen-reader-text">{{ t( 'Actions' ) }}</span></th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="swatch in library.swatches" :key="swatch.id" :data-swatch-id="swatch.id">
						<td>
							<div class="xkit-swatches__name">
								<span class="xkit-swatch" :class="'image' === swatch.type ? 'xkit-swatch--image' : ''" :style="'color' === swatch.type ? { backgroundColor: swatch.color } : undefined" aria-hidden="true">
									<img v-if="'image' === swatch.type && swatch.image.thumb" :src="swatch.image.thumb" alt="" />
								</span>
								<div>
									<strong>{{ swatch.name }}</strong>
									<small v-if="'color' === swatch.type">{{ swatch.color }}</small>
									<small v-else-if="swatch.image.pending_url" class="xkit-swatches__warn">{{ t( 'Image from another site — choose an image' ) }}</small>
									<small v-else-if="swatch.image.missing" class="xkit-swatches__warn">{{ t( 'Image missing' ) }}</small>
								</div>
							</div>
						</td>
						<td>{{ 'color' === swatch.type ? t( 'Color' ) : t( 'Image' ) }}</td>
						<td>
							<ul v-if="swatch.mappings.length" class="xkit-swatches__maps">
								<li v-for="( mapping, index ) in swatch.mappings" :key="index" :class="{ 'is-missing': describe( mapping ).missing }">
									<span class="xkit-swatches__source">{{ describe( mapping ).source }}</span>
									<span>· {{ describe( mapping ).field }}</span>
									<span aria-hidden="true">→</span>
									<code>{{ describe( mapping ).value }}</code>
								</li>
							</ul>
							<small v-else>{{ t( 'No mapped values' ) }}</small>
						</td>
						<td>
							<div class="xkit-swatches__actions">
								<template v-if="pendingDelete === swatch.id">
									<span class="screen-reader-text" role="status">{{ t( 'Delete this swatch? Its mapped values return to their default appearance.' ) }}</span>
									<button type="button" class="xkit-btn xkit-btn--small" @click="pendingDelete = 0">{{ t( 'Cancel' ) }}</button>
									<button type="button" class="xkit-btn xkit-btn--small xkit-delete-link" :disabled="busy" @click="remove( swatch.id )">{{ t( 'Delete swatch' ) }}</button>
								</template>
								<template v-else>
									<button type="button" class="xkit-btn xkit-btn--small" @click="openEditor( swatch )">{{ t( 'Edit' ) }}</button>
									<button type="button" class="xkit-btn xkit-btn--small xkit-delete-link" :aria-label="t( 'Delete swatch' ) + ' ' + swatch.name" @click="pendingDelete = swatch.id">{{ t( 'Delete' ) }}</button>
								</template>
							</div>
						</td>
					</tr>
					<tr v-if="! library.swatches.length">
						<td colspan="4">{{ t( 'No swatches yet. Add your first swatch.' ) }}</td>
					</tr>
				</tbody>
			</table>
		</div>
		<p class="xkit-swatches__footnote">
			{{ t( 'Library size' ) }}: {{ library.swatches.length }} / {{ config.limits.swatches }} · {{ mappingCount }} / {{ config.limits.mappings }} · {{ Math.ceil( library.bytes / 1024 ) }} / {{ Math.floor( config.limits.library_bytes / 1024 ) }} KiB
		</p>

		<!-- Keyed per opening: the editor works on the draft it was mounted with. -->
		<SwatchEditor
			v-if="draft"
			:key="editorKey"
			v-model="editorOpen"
			:draft="draft"
			:revision="library.revision"
			:config="config"
			:meta-keys="metaKeys"
			:t="t"
			@saved="onSaved"
			@stale="adopt"
			@delete="( id ) => { editorOpen = false; pendingDelete = id }"
		/>
	</div>
</template>

<script setup>
// The Swatches tab: the site's shared color and image swatches and their mapped values. Every
// change is saved on its own (not by Save Form) with the library revision this screen shows; when
// another window saved first, the server answers with the newer library, which replaces this list.
import { computed, nextTick, reactive, ref } from 'vue'
import Alert from './Alert.vue'
import SwatchEditor from './SwatchEditor.vue'
import { postAction } from '@/api/admin-api'
import { describeMapping, draftFromSwatch, emptyDraft } from '@/apps/admin/swatches'

const props = defineProps( {
	initial: { type: Object, required: true },
	config: { type: Object, required: true },
	metaKeys: { type: Array, default: () => [] },
	t: { type: Function, required: true },
} )

const library = reactive( { ...props.initial.library } )
const loadError = ref( props.initial.error || '' )
const notice = ref( null )
const draft = ref( null )
const editorOpen = ref( false )
const pendingDelete = ref( 0 )
const editorKey = ref( 0 )
const busy = ref( false )

const mappingCount = computed( () => library.swatches.reduce( ( total, swatch ) => total + swatch.mappings.length, 0 ) )
const describe = ( mapping ) => describeMapping( mapping, props.t )

function adopt( fresh ) {
	Object.assign( library, fresh )
}

/**
 * Mount a fresh editor for this draft, then open it: `Modal` takes focus and listens for Escape
 * when it changes from closed to open.
 *
 * @param {Object|null} swatch Admin view of the swatch to edit, or null to add one.
 */
async function openEditor( swatch ) {
	notice.value = null
	editorOpen.value = false
	draft.value = reactive( swatch ? draftFromSwatch( swatch ) : emptyDraft( props.config.attributes[ 0 ]?.value || '' ) )
	editorKey.value++
	await nextTick()
	editorOpen.value = true
}

function onSaved( fresh ) {
	adopt( fresh )
	notice.value = { type: 'info', text: props.t( 'Swatch saved.' ) }
}

async function remove( id ) {
	busy.value = true
	try {
		const result = await postAction( props.config, 'xfacets_swatches_delete', { revision: String( library.revision ), id: String( id ) } )
		adopt( result.library )
		notice.value = { type: 'info', text: props.t( 'Swatch deleted. Its values use their default appearance.' ) }
	} catch ( error ) {
		if ( error.data?.library ) {
			adopt( error.data.library )
		}
		notice.value = { type: 'error', text: error.data?.message || error.message }
	} finally {
		busy.value = false
		pendingDelete.value = 0
	}
}
</script>

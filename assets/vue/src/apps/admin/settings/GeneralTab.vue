<template>
	<div class="xkit-card">
		<div class="xkit-card__head">
			<h2>{{ t( 'Filtering' ) }}</h2>
			<p>{{ t( 'Choose which post types are filterable and how their queries run.' ) }}</p>
		</div>
		<div class="xkit-card__body">
			<div class="xkit-post-type" :class="{ 'is-open': productOpen }">
				<div class="xkit-post-type__main">
					<span class="xkit-post-type__icon" aria-hidden="true">▦</span>
					<div class="xkit-post-type__name">
						{{ t( 'WooCommerce Products' ) }}
						<div class="xkit-post-type__meta">
							{{ t( 'post type:' ) }} <code>product</code> ·
							<template v-if="isLocalMode">
								{{ general.product.total_items }} {{ t( 'products' ) }} · {{ t( 'Local WordPress engine' ) }}
							</template>
							<template v-else>
								{{ indexedItemsLabel }}/{{ general.product.total_items }} {{ t( 'items indexed' ) }}
							</template>
						</div>
					</div>
					<span class="xkit-post-type__status"><span class="xkit-post-type__status-dot"></span>{{ t( 'Active' ) }}</span>
					<span class="xkit-post-type__mode">
						<select v-model="general.product.filter_mode" name="product[filter-mode]" :aria-label="t( 'Filtering' )">
							<option value="wp-query">{{ t( 'WP Query' ) }}</option>
							<option
								value="elastic-search"
								:disabled="! elasticAvailable && general.product.filter_mode !== 'elastic-search'"
							>
								{{ t( 'Elastic search' ) }}
							</option>
						</select>
					</span>
					<button
						type="button"
						class="xkit-post-type__expand"
						:aria-expanded="productOpen"
						:aria-label="t( 'WooCommerce Products' )"
						@click="productOpen = ! productOpen"
					>
						▾
					</button>
				</div>

				<div class="xkit-post-type__detail">
					<div v-if="elasticNotice" class="xkit-inline-note">
						{{ t( elasticNotice ) }}
					</div>
					<ComingSoonSwitch
						:label="t( 'Enable filtering' )"
						:description="t( 'Turn off to exclude this post type from all filter forms.' )"
						:checked="general.product.is_enabled"
						:badge="t( 'Coming soon' )"
					/>
					<div class="xkit-switch-row">
						<div>
							<div class="xkit-switch-row__label">{{ t( 'Match variation attributes and stock' ) }}</div>
							<div class="xkit-switch-row__description">{{ t( 'Require one visible, purchasable variation to match selected product attributes and stock status together.' ) }}</div>
						</div>
						<label class="xkit-switch">
							<!-- Always posted, so saving General with the box unticked turns variation matching off. -->
							<input type="hidden" name="product[match-variations]" value="0" />
							<input
								v-model="general.product.match_variations"
								type="checkbox"
								name="product[match-variations]"
								value="1"
								:aria-label="t( 'Match variation attributes and stock' )"
							/>
							<i aria-hidden="true"></i>
						</label>
					</div>
					<ComingSoonSwitch
						:label="t( 'Hide out-of-stock products' )"
						:description="t( 'Exclude them from results and facet counts.' )"
						:checked="false"
						:badge="t( 'Coming soon' )"
					/>
				</div>
			</div>

			<div v-if="! isLocalMode || general.product.sync_running" class="xkit-index-summary">
				<div>
					<strong>{{ t( 'Index status' ) }}</strong>
					<span v-if="general.product.sync_running">{{ t( 'Indexing is currently running.' ) }}</span>
					<span v-else-if="indexCountsUnknown">{{ t( 'Index size unknown until the server responds.' ) }}</span>
					<span v-else-if="general.product.remaining_items > 0">
						{{ general.product.remaining_items }} {{ t( 'items are not indexed.' ) }}
					</span>
					<span v-else>{{ t( 'All products are indexed.' ) }}</span>
				</div>
				<button
					v-if="indexCountsUnknown && ! general.product.sync_running"
					type="button"
					class="xkit-btn xkit-btn--small"
					:disabled="checkingConnection"
					@click="emit( 'check-connection', true )"
				>
					{{ checkingConnection ? t( 'Checking…' ) : t( 'Recheck status' ) }}
				</button>
				<a v-if="general.product.sync_running" class="xkit-btn xkit-btn--small" :href="config.urls.sync">{{ t( 'View sync' ) }}</a>
				<a v-else class="xkit-btn xkit-btn--small" :href="config.urls.start_sync">{{ t( 'Full re-index' ) }}</a>
			</div>

			<div class="xkit-post-type xkit-post-type--disabled" :class="{ 'is-open': postsOpen }">
				<div class="xkit-post-type__main">
					<span class="xkit-post-type__icon" aria-hidden="true">▤</span>
					<div class="xkit-post-type__name">
						{{ t( 'Posts' ) }} <span class="xkit-soon-badge">{{ t( 'Coming soon' ) }}</span>
						<div class="xkit-post-type__meta">{{ t( 'post type:' ) }} <code>post</code> · {{ t( 'not indexed' ) }}</div>
					</div>
					<span class="xkit-post-type__status xkit-post-type__status--inactive"><span class="xkit-post-type__status-dot"></span>{{ t( 'Inactive' ) }}</span>
					<span class="xkit-post-type__mode"><select disabled><option>{{ t( 'WP Query' ) }}</option></select></span>
					<button type="button" class="xkit-post-type__expand" :aria-expanded="postsOpen" @click="postsOpen = ! postsOpen">▾</button>
				</div>
				<div class="xkit-post-type__detail">
					<ComingSoonSwitch
						:label="t( 'Enable filtering' )"
						:description="t( 'Turn on to make this post type available in filter forms.' )"
						:checked="false"
						:badge="t( 'Coming soon' )"
					/>
				</div>
			</div>
		</div>
	</div>

	<div v-if="general.mcp" class="xkit-card">
		<div class="xkit-card__head">
			<h2>{{ t( 'Agent access (MCP)' ) }}</h2>
			<p>{{ t( 'Let a desktop or command-line AI client read this site’s xFacets configuration and index state through a read-only MCP server.' ) }}</p>
		</div>
		<div class="xkit-card__body">
			<div class="xkit-switch-row">
				<div>
					<div class="xkit-switch-row__label">{{ t( 'Enable agent access' ) }}</div>
					<div class="xkit-switch-row__description">{{ t( 'Needs the MCP Adapter plugin. Connect the client as a dedicated WordPress user with the xFacets agent (read-only) role.' ) }}</div>
				</div>
				<label class="xkit-switch">
					<!-- Always posted, so saving General with the box unticked turns access off. -->
					<input type="hidden" name="xfacets_mcp[enabled]" value="0" />
					<input
						v-model="general.mcp.enabled"
						type="checkbox"
						name="xfacets_mcp[enabled]"
						value="1"
						:aria-label="t( 'Enable agent access' )"
					/>
					<i aria-hidden="true"></i>
				</label>
			</div>
			<div class="xkit-inline-note">{{ general.mcp.status }}</div>
		</div>
	</div>
</template>

<script setup>
import { computed, defineComponent, h, ref } from 'vue'

const props = defineProps( {
	general: { type: Object, required: true },
	config: { type: Object, required: true },
	t: { type: Function, required: true },
	elasticAvailable: { type: Boolean, required: true },
	elasticStatus: { type: Object, required: true },
	checkingConnection: { type: Boolean, required: true },
} )

const emit = defineEmits( [ 'check-connection' ] )
const productOpen = ref( true )
const postsOpen = ref( false )
const isFreeMode = computed( () => props.config.navigation?.plan === 'free' )
const isLocalMode = computed( () => props.general.product.filter_mode !== 'elastic-search' && ( isFreeMode.value || ! props.elasticAvailable ) )
const indexCountsUnknown = computed( () => props.general.product.indexed_items === null )
const indexedItemsLabel = computed( () => indexCountsUnknown.value ? '—' : props.general.product.indexed_items )
const elasticNotice = computed( () => {
	if ( props.elasticAvailable || isFreeMode.value ) {
		return ''
	}

	if ( props.elasticStatus.state === 'missing' ) {
		return 'Assign a managed environment before selecting this mode.'
	}

	if ( props.elasticStatus.state === 'down' && props.general.product.filter_mode === 'elastic-search' ) {
		return 'The managed gateway is unavailable. Product queries are temporarily using WP Query and will return to Elasticsearch automatically when the service recovers.'
	}

	return ''
} )

const ComingSoonSwitch = defineComponent( {
	props: {
		label: { type: String, required: true },
		description: { type: String, required: true },
		badge: { type: String, required: true },
		checked: { type: Boolean, default: false },
	},
	setup( componentProps ) {
		return () => h( 'div', { class: 'xkit-switch-row xkit-switch-row--disabled' }, [
			h( 'div', {}, [
				h( 'div', { class: 'xkit-switch-row__label' }, [ componentProps.label, h( 'span', { class: 'xkit-soon-badge' }, componentProps.badge ) ] ),
				h( 'div', { class: 'xkit-switch-row__description' }, componentProps.description ),
			] ),
			h( 'span', { class: 'xkit-switch' }, [
				h( 'input', { type: 'checkbox', checked: componentProps.checked, disabled: true, 'aria-label': componentProps.label } ),
				h( 'i', { 'aria-hidden': 'true' } ),
			] ),
		] )
	},
} )
</script>

<template>
	<section class="xkit-fieldset">
		<h3>{{ t( 'Facet display settings' ) }}</h3>

		<div v-show="hasSourceValue">
			<div class="xkit-field">
				<span class="xkit-field__label">{{ t( 'Facet type' ) }}</span>
				<div class="xkit-typegrid">
					<label
						v-for="type in config.display_types"
						:key="type.id"
						:class="{
							'is-selected': facet.display_type === type.id,
							'is-disabled': disabledDisplayTypes.has( type.id ),
						}"
					>
						<input
							v-model="facet.display_type"
							type="radio"
							name="xf-facet-type"
							:value="type.id"
							:disabled="disabledDisplayTypes.has( type.id )"
						/>
						<span class="xkit-typegrid__icon" aria-hidden="true">{{ typeIcon( type.id ) }}</span>
						<span>{{ type.name }}</span>
					</label>
				</div>
			</div>

			<label class="xkit-field">
				<span>{{ t( 'Display this filter' ) }}</span>
				<select v-model="facet.show_when">
					<option value="always">{{ t( 'Always' ) }}</option>
					<option value="hidden">{{ t( 'Never' ) }}</option>
					<option value="search_only">{{ t( 'Search results only' ) }}</option>
				</select>
				<span class="xkit-field__hint">
					{{ t( 'This controls display only. A filter that is not displayed still applies to the results — use it to pin a category on an archive while keeping the filter visible on the search results page.' ) }}
				</span>
			</label>

			<div v-if="canIncludeDescendants" class="xkit-switch-row" data-field="include-descendants">
				<div>
					<div id="xf-facet-include-descendants-label" class="xkit-switch-row__label">{{ t( 'Include descendants' ) }}</div>
					<div id="xf-facet-include-descendants-hint" class="xkit-switch-row__description">{{ t( 'Products assigned to any subterm of the selected term also match. Off: only products assigned to the selected term itself.' ) }}</div>
				</div>
				<label class="xkit-switch">
					<input
						v-model="facet.include_descendants"
						type="checkbox"
						aria-labelledby="xf-facet-include-descendants-label"
						aria-describedby="xf-facet-include-descendants-hint"
					/>
					<i aria-hidden="true"></i>
				</label>
			</div>
			<Alert v-if="pinDescendantsOffWarning" type="warning" data-note="context-descendants-off">
				{{ t( 'Include descendants is off: this facet keeps only products assigned directly to the selected term. Products assigned only to its subterms are not listed, so linked facets may show few or no results.' ) }}
			</Alert>

			<div v-if="canLink" class="xkit-switch-row" data-field="context-subterms">
				<div>
					<div id="xf-facet-context-subterms-label" class="xkit-switch-row__label">{{ t( 'Show subterms of the context term' ) }}</div>
					<div id="xf-facet-context-subterms-hint" class="xkit-switch-row__description">{{ t( "Shows only the direct subterms of the term selected in this form's hidden facet on the same taxonomy, e.g. the category of the current page." ) }}</div>
				</div>
				<label class="xkit-switch">
					<input
						v-model="facet.context_subterms"
						type="checkbox"
						aria-labelledby="xf-facet-context-subterms-label"
						aria-describedby="xf-facet-context-subterms-hint"
					/>
					<i aria-hidden="true"></i>
				</label>
			</div>
			<p v-if="isLinked && contextSource" class="xkit-field__hint" data-note="context-source">
				{{ t( 'Context from:' ) }} <strong>{{ contextSource.title }}</strong>
			</p>
			<Alert v-if="isLinked && ! contextSource" type="warning" data-note="context-source-problem">
				{{ linkCandidates.length ? t( SEVERAL_SOURCES ) : t( NO_SOURCE ) }}
			</Alert>

			<Alert v-if="isLinked" type="info" data-note="context-branch">
				{{ t( 'This facet lists the direct children of the term selected in the linked facet. Choosing a child also matches every term below it. This behavior is fixed.' ) }}
			</Alert>
			<Alert v-if="isLinked && largeBranchWarning" type="warning" data-note="context-large-branch">
				{{ largeBranchWarning }}
			</Alert>
			<Alert v-if="linkedDescendantsOffWarning" type="warning" data-note="context-descendants-off">
				{{ t( 'Include descendants is off in the linked facet: it keeps only products assigned directly to the selected term. Products assigned only to its subterms are not listed, so this facet may show few or no results.' ) }}
			</Alert>

			<div v-show="canLimitTerms" class="xkit-switch-row">
				<div>
					<div class="xkit-switch-row__label">{{ t( 'Show a limited number of filter terms' ) }}</div>
				</div>
				<label class="xkit-switch">
					<input v-model="facet.show_see_more" type="checkbox" />
					<i></i>
				</label>
			</div>

			<label v-show="canLimitTerms && facet.show_see_more" class="xkit-field xkit-field--nested">
				<span>{{ t( 'How many items' ) }}</span>
				<input v-model="facet.limit_visible_terms" type="number" min="1" />
			</label>

			<div v-if="canUseButtons" class="xkit-switch-row" data-field="value-layout">
				<div>
					<div id="xf-facet-value-layout-label" class="xkit-switch-row__label">{{ t( 'Show values as buttons' ) }}</div>
					<div id="xf-facet-value-layout-hint" class="xkit-switch-row__description">{{ t( 'Compact text buttons that wrap. Labels come from the facet values.' ) }}</div>
				</div>
				<label class="xkit-switch">
					<input
						ref="layoutSwitch"
						:checked="isButtons"
						type="checkbox"
						aria-labelledby="xf-facet-value-layout-label"
						aria-describedby="xf-facet-value-layout-hint"
						@change="onLayoutChange"
					/>
					<i aria-hidden="true"></i>
				</label>
			</div>
			<Alert v-if="isButtons" type="info" data-note="value-layout">
				{{ t( 'Button layout uses text labels only. Swatches and value exclusion are unavailable in this layout.' ) }}
			</Alert>

			<div v-if="canUseSwatches" class="xkit-switch-row" :class="{ 'is-disabled': isButtons }" data-field="use-swatches">
				<div>
					<div id="xf-facet-use-swatches-label" class="xkit-switch-row__label">{{ t( 'Use swatches for mapped values' ) }}</div>
					<div id="xf-facet-use-swatches-hint" class="xkit-switch-row__description">{{ isButtons ? t( 'Available with list layout.' ) : t( 'Display a swatch when a mapping exists. Other values keep their default appearance.' ) }}</div>
				</div>
				<label class="xkit-switch">
					<input
						v-model="facet.use_swatches"
						type="checkbox"
						:disabled="isButtons"
						aria-labelledby="xf-facet-use-swatches-label"
						aria-describedby="xf-facet-use-swatches-hint"
					/>
					<i aria-hidden="true"></i>
				</label>
			</div>

			<div v-if="canExcludeValues" class="xkit-switch-row" :class="{ 'is-disabled': isButtons }" data-field="enable-exclude">
				<div>
					<div id="xf-facet-enable-exclude-label" class="xkit-switch-row__label">{{ t( 'Enable value exclusion' ) }}</div>
					<div id="xf-facet-enable-exclude-hint" class="xkit-switch-row__description">{{ isButtons ? t( 'Available with checkbox list layout.' ) : t( 'Let shoppers exclude products matching selected values.' ) }}</div>
				</div>
				<label class="xkit-switch">
					<input
						v-model="facet.enable_exclude"
						type="checkbox"
						:disabled="isButtons"
						aria-labelledby="xf-facet-enable-exclude-label"
						aria-describedby="xf-facet-enable-exclude-hint"
					/>
					<i aria-hidden="true"></i>
				</label>
			</div>

			<dialog ref="confirmLayout" class="xkit-confirm" aria-labelledby="xf-facet-value-layout-confirm-title"
				aria-describedby="xf-facet-value-layout-confirm-text" @cancel.prevent="keepList" @keydown.esc.stop>
				<h2 id="xf-facet-value-layout-confirm-title">{{ t( 'Switch to text buttons?' ) }}</h2>
				<p id="xf-facet-value-layout-confirm-text">{{ t( 'This will turn off swatches and value exclusion for this facet when you save. The shared swatch library will stay unchanged.' ) }}</p>
				<div class="xkit-confirm__actions">
					<button type="button" class="xkit-btn" @click="keepList">{{ t( 'Keep list' ) }}</button>
					<button type="button" class="xkit-btn xkit-btn--primary" @click="useButtons">{{ t( 'Use buttons' ) }}</button>
				</div>
			</dialog>
		</div>

		<Alert v-show="! hasSourceValue" type="info">
			{{ t( "Facet's display settings depend on the data settings. They will show up once you set the data settings fields." ) }}
		</Alert>
	</section>
</template>

<script setup>
// The facet's "display settings": the Facet type dropdown (with disallowed types disabled per
// source/value, via useAllowedDisplayTypes), the `show_when` display condition, the "limit
// visible terms" controls, the value layout, the swatches opt-in and the value-exclusion opt-in.
// Hidden until a source value has been chosen. Swatches themselves are managed in the Swatches tab
// only.
import { computed, nextTick, ref, watch } from 'vue'
import { useAdminConfig } from '@/composables/useAdminConfig'
import { useAllowedDisplayTypes } from '@/composables/useAllowedDisplayTypes'
import Alert from './Alert.vue'

const props = defineProps( {
	facet: { type: Object, required: true },
	// Every facet of the form, keyed by ID: the candidates of a contextual link.
	facets: { type: Object, default: () => ( {} ) },
} )

const { config, t } = useAdminConfig()
const facet = props.facet

const { disabledDisplayTypes } = useAllowedDisplayTypes( facet, config )

// A source value has been picked for the current source (keyed lower-cased, matching the old
// `facet.source_value[facet.source.toLowerCase()]` check).
const hasSourceValue = computed( () => {
	if ( ! facet.source ) {
		return false
	}
	if ( facet.source === config.enums.search_fields ) {
		return true
	}
	return !! facet.source_value[ facet.source.toLowerCase() ]
} )

// "Limit visible terms" only applies to checkbox/radio lists, and not to the WooCommerce
// boolean-ish sources that render as a single toggle.
const canLimitTerms = computed( () => {
	const excludedWoo = [ 'on-sale', 'favorites', 'stock' ]
	return [ 'checkbox', 'radio' ].includes( facet.display_type )
		&& ! ( facet.source === 'woocommerce' && excludedWoo.includes( facet.source_value.woocommerce ) )
} )

// Value exclusion is offered on checkbox lists only, every source included — the same rule as the
// facet model's `supports_value_exclusion()` (a checkbox is always a refinement list). Not
// `canLimitTerms`: the WooCommerce yes/no checkboxes can exclude too. Any other type removes the
// control, and the server stores the option off for it whatever is posted.
const canExcludeValues = computed( () => 'checkbox' === facet.display_type )

// Swatches are offered where a mapping can match: checkbox or radio lists over a product attribute
// or a meta field — the same rule as the facet model's `supports_swatches()`. Any other facet stores
// the option off whatever is posted.
const canUseSwatches = computed( () => [ 'checkbox', 'radio' ].includes( facet.display_type )
	&& [ config.enums.product_attribute, config.enums.meta_field ].includes( facet.source ) )

// The value layout (XFT-234) is offered on checkbox or radio lists over a taxonomy, a product
// attribute, a meta field or a product specification — the same rule as the facet model's
// `supports_value_layout()`; anywhere else the server stores a list. Checkbox or radio still decides
// single or multiple selection. Buttons show text labels only, so they turn swatches and value
// exclusion off: switching a list that uses either asks first, and the shared swatch library is
// never touched. While buttons are on, both controls stay visible but disabled, with the reason.
const canUseButtons = computed( () => [ 'checkbox', 'radio' ].includes( facet.display_type )
	&& [ config.enums.taxonomy, config.enums.product_attribute, config.enums.meta_field, config.enums.product_specification ].includes( facet.source ) )
const isButtons = computed( () => canUseButtons.value && 'buttons' === facet.value_layout )
const layoutSwitch = ref( null )
const confirmLayout = ref( null )

function onLayoutChange( event ) {
	if ( ! event.target.checked ) {
		facet.value_layout = 'list'
		return
	}
	if ( ( canUseSwatches.value && facet.use_swatches ) || ( canExcludeValues.value && facet.enable_exclude ) ) {
		// Stay a list until the merchant confirms.
		event.target.checked = false
		confirmLayout.value?.showModal()
		return
	}
	facet.value_layout = 'buttons'
}

function closeConfirm() {
	confirmLayout.value?.close()
	nextTick( () => layoutSwitch.value?.focus() )
}

function keepList() {
	closeConfirm()
}

function useButtons() {
	facet.use_swatches   = false
	facet.enable_exclude = false
	facet.value_layout   = 'buttons'
	closeConfirm()
}

// Contextual children (XFT-213), the same rules as the server (`XFacets_Facet_Context`). A hidden
// taxonomy facet over an eligible hierarchical taxonomy can include descendants; an always-shown
// checkbox or radio list over one can show the subterms of the context term. Its source is never
// chosen here: the server links the only hidden, unlinked facet of the same taxonomy in the form
// (`context_subterms` posted, not an ID) and refuses the save when there is none or several. The
// lines below only preview that resolution. The server stores the defaults anywhere else.
const NO_SOURCE = 'No hidden facet on this taxonomy provides the context term. Add a facet on the same taxonomy with Display this filter: Never first (for example the category of the current page), or turn this option off.'
const SEVERAL_SOURCES = 'Several hidden facets on this taxonomy could provide the context term. Keep only one hidden facet on this taxonomy, or turn this option off.'
const contextual = computed( () => config.contextual || { eligible_taxonomies: [], large_branches: {} } )
const eligibleTaxonomy = computed( () => facet.source === config.enums.taxonomy
	&& contextual.value.eligible_taxonomies.includes( facet.source_value.taxonomy ) )
const storedLink = computed( () => Number( facet.context_source_facet ) > 0 )
const canIncludeDescendants = computed( () => eligibleTaxonomy.value && 'hidden' === facet.show_when && ! storedLink.value )
const canLink = computed( () => eligibleTaxonomy.value && 'always' === facet.show_when
	&& [ 'checkbox', 'radio' ].includes( facet.display_type ) )
// The editor sets `context_subterms` when it opens a facet; a facet without it is on when linked.
if ( undefined === facet.context_subterms ) {
	facet.context_subterms = storedLink.value
}
const isLinked = computed( () => canLink.value && !! facet.context_subterms )
const linkCandidates = computed( () => Object.values( props.facets ).filter( ( item ) => Number( item.id ) !== Number( facet.id )
	&& item.source === config.enums.taxonomy
	&& item.source_value?.taxonomy === facet.source_value.taxonomy
	&& 'hidden' === item.show_when
	&& ! ( Number( item.context_source_facet ) > 0 ) ) )
const contextSource = computed( () => 1 === linkCandidates.value.length ? linkCandidates.value[ 0 ] : null )
const largeBranchWarning = computed( () => contextual.value.large_branches?.[ facet.source_value.taxonomy ] || '' )

// Include descendants off on a pin that contextual facets link to is allowed, but the pin then keeps
// only products assigned directly to its term, so the linked facets may list little or nothing.
// Informational only: computed from the form's facets, it never blocks saving.
const hasLinkedFacets = computed( () => Number( facet.id ) > 0 && Object.values( props.facets )
	.some( ( item ) => Number( item.id ) !== Number( facet.id ) && Number( item.context_source_facet ) === Number( facet.id ) ) )
const pinDescendantsOffWarning = computed( () => canIncludeDescendants.value && ! facet.include_descendants && hasLinkedFacets.value )
const linkedDescendantsOffWarning = computed( () => isLinked.value && !! contextSource.value && ! contextSource.value.include_descendants )

// Leaving the case where an option applies turns it off, so the editor never posts a stale value.
watch( canIncludeDescendants, ( can ) => {
	if ( ! can ) {
		facet.include_descendants = false
	}
} )
watch( canUseButtons, ( can ) => {
	if ( ! can ) {
		facet.value_layout = 'list'
	}
} )
watch( canLink, ( can ) => {
	if ( ! can ) {
		facet.context_source_facet = 0
		facet.context_subterms = false
	}
} )

function typeIcon( type ) {
	if ( [ 'checkbox', 'radio', 'refinement-list' ].includes( type ) ) {
		return '☑'
	}
	if ( [ 'range', 'slider' ].includes( type ) ) {
		return '⇹'
	}
	return { search: '⌕', rating: '★' }[ type ] || '◇'
}
</script>

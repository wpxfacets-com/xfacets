<template>
	<div ref="root" :class="'xfacets-facet refinement-list facet-' + props.facet.slug + ' source-' + props.facet.source + ( is_buttons ? ' layout-buttons' : '' )">
		<FacetTitle :facet="props.facet"  />
		<FacetBody :facet="props.facet" >
			<FacetValueSearch v-if="value_search_open" ref="value_search" v-model="value_query"
			                  :label="interpolatedLabel( 'Search within {facet}', { facet: props.facet.title } )"
			                  :match-count="visible_terms.length" />
			<component :is="is_buttons || value_search_enabled ? 'div' : PassThrough" v-bind="values_attributes" ref="values_list">
				<div :class="{ 'facet-row': true, 'excluded': is_excluded( term.slug ), 'has-exclude': can_exclude, 'has-swatch': !! swatch_of( term ), 'is-selected': is_buttons && is_selected( term.slug ), 'is-unavailable': is_buttons && is_zero( term ) }"
				     v-for="term in visible_terms"
				     :key="String( term.slug )"
				>
					<label :class="is_radio ? 'facet-radio' : 'facet-checkbox'">
						<input class="facet-input"
						       :type="is_radio ? 'radio' : 'checkbox'"
						       :name="is_radio ? group_name : undefined"
						       :value="String( term.slug )"
						       :data-value="term.slug"
						       :checked="is_selected( term.slug )"
						       @click="activation.click( $event, term.slug )"
						       @change="activation.change( $event, term.slug )"
						       @keydown="activation.keydown( $event, term.slug )"
						       @keyup="activation.keyup( $event, term.slug )"
						       @blur="activation.blur( term.slug )"
						/>
						<i :class="'xfacets-refinement-list-icon' + ( is_selected( term.slug ) ? ' on' : '' )"
						   :data-value="term.slug" aria-hidden="true"><template v-if="is_selected( term.slug )">✓</template></i>
						<span v-if="'color' === swatch_of( term )?.type"
						      class="facet-swatch facet-swatch--color"
						      :data-value="term.slug"
						      :style="{ backgroundColor: swatch_of( term ).color }"
						      aria-hidden="true"
						></span>
						<span v-else-if="'image' === swatch_of( term )?.type" class="facet-swatch facet-swatch--image" aria-hidden="true"
						><img :src="swatch_of( term ).src" alt="" width="20" height="20" loading="lazy" decoding="async"
						      @error="broken_images.add( String( term.slug ) )"
						/></span>
						<span v-if="label_matches" class="facet-label">{{ label_matches.get( term )[0] }}<mark class="facet-value-match">{{ label_matches.get( term )[1] }}</mark>{{ label_matches.get( term )[2] }}</span>
						<span v-else class="facet-label">{{ term.label }}</span>
						<span class="facet-counter" v-if="term.count || ( is_buttons && is_zero( term ) )">{{ term.count }}</span>
					</label>
					<button v-if="can_exclude"
					        type="button"
					        :class="{ 'facet-exclude': true, 'is-active': is_excluded( term.slug ) }"
					        :data-value="term.slug"
					        :aria-pressed="is_excluded( term.slug ) ? 'true' : 'false'"
					        :aria-label="exclude_label( term )"
					        :title="exclude_label( term )"
					        @click.stop="toggle_exclusion( $event, term.slug )"
					>
						<svg class="facet-exclude__icon" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false">
							<rect x="1.75" y="1.75" width="12.5" height="12.5" rx="2" fill="none" stroke="currentColor" stroke-width="1.5" />
							<path d="M5.25 5.25l5.5 5.5M10.75 5.25l-5.5 5.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" />
						</svg>
					</button>
				</div>
			</component>
			<button v-if="can_search_values" ref="values_toggle" type="button" class="facet-value-search-toggle"
			        :aria-controls="values_id" :aria-expanded="value_search_open" @click="toggle_value_search">
				<span>{{ value_search_open ? $t( 'Show less' ) : interpolatedLabel( 'Show more ({count})', { count: hidden_count } ) }}</span>
				<svg viewBox="0 0 16 16" width="16" height="16" fill="none" aria-hidden="true">
					<path d="m4 6 4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" />
				</svg>
			</button>
			<template v-else-if="! value_search_enabled && props.facet.show_see_more && hidden_count > 0">
				<div v-if="! see_more_tags">
					<a href="#" @click.prevent="see_more_tags = true">{{ $t( 'See more' ) }}</a>
				</div>
				<div v-else>
					<a href="#" @click.prevent="see_more_tags = false">{{ $t( 'See less' ) }}</a>
				</div>
			</template>
		</FacetBody>
	</div>
</template>
<script>
// One radio group per mounted component: two forms rendering the same facet never share a group.
let radio_groups = 0
</script>
<script setup>
// Checkbox/radio facet: a list of terms, each toggleable, with an optional "see more"/"see less"
// truncation (see `useRefinementListFacet`).
//
// Each row's include target is a native checkbox or radio inside a `<label>` (classes
// `facet-checkbox` / `facet-radio` kept), so pointer, label, Space and arrow keys work and the state
// is announced. The input is visually hidden; the existing icon shows the state, not color. Its
// `checked` follows the store one way. Exactly one refinement runs per native activation, including
// Space on the selected radio, which turns it off as a click does (see `includeActivation.js`).
//
// A checkbox facet the merchant opted in to value exclusion (`enable_exclude`) adds a crossed
// checkbox button to the right of each row. It is a sibling of the row's `<label>`, never inside
// it, and stops its click, so excluding never also includes. The button is a real toggle button:
// its name is "Exclude {value}" and `aria-pressed` announces whether it is excluded. Without the
// opt-in no button renders, but an exclusion from the URL still marks its row and stays removable
// from the active filters.
//
// With `use_swatches`, a value the server matched to a swatch shows it between the state icon and
// the unchanged label and count. The swatch is decorative (`aria-hidden`); a broken image simply
// disappears and the row stays a normal value.
//
// With `value_layout: 'buttons'` (XFT-234) the same rows render as compact text buttons inside one
// wrapping group named after the facet; the list layout keeps its markup exactly. Each button is
// still the row's label around its native checkbox or radio, so selection, keyboard, focus and the
// accessible name (label, then count) do not change. Buttons offer no swatch and no exclusion
// control; an exclusion from the URL or the page context still marks its row and stays removable
// from the active filters. A value without matches in the current selection (count 0, only ever a
// selected or excluded one) shows its 0 and stays enabled, so it can always be removed.
import useRefinementListFacet from "@/components/composable/useRefinementListFacet";
import { createIncludeActivation } from "@/components/composable/includeActivation.js";
import { useSearchStore } from '@/stores/search-store'
import { isRenderableSwatch, matchFacetValueLabels, offersButtonLayout, offersSwatches, offersValueExclusion } from '@/facet-display.js'
import { interpolatedLabel } from '@/labels.js'
import {computed, nextTick, onBeforeUnmount, reactive, ref, watch} from "vue";
import FacetTitle from "./parts/FacetTitle.vue";
import FacetBody from "./parts/FacetBody.vue";
import FacetValueSearch from './parts/FacetValueSearch.vue'

const props = defineProps({
	facet: Object
})
let see_more_tags = ref(false)
const root = ref( null )

const store = useSearchStore()
const { term_click, exclude_term_click, is_selected, is_excluded, terms } = useRefinementListFacet( props.facet, see_more_tags )

const can_exclude = computed( () => offersValueExclusion( props.facet ) )
const is_buttons = computed( () => offersButtonLayout( props.facet ) )
const is_radio = computed( () => 'radio' === props.facet.display_type )
const group_name = 'xfacets-r-' + ( props.facet.form_id || 0 ) + '-' + props.facet.slug + '-' + ( ++radio_groups )
const broken_images = reactive( new Set() )
const values_id = group_name + '-values'
const value_query = ref( '' )
const value_search = ref( null )
const values_list = ref( null )
const values_toggle = ref( null )

// The server sends the effective opt-in. Keep this view local to the facet instance; the complete
// response remains in the store for counts, selections and the product refinement flow.
const value_search_enabled = computed( () => props.facet.enable_value_search === true && ! is_buttons.value )
const hidden_count = computed( () => store.facets[props.facet.slug].values.length - props.facet.limit_visible_terms )
const can_search_values = computed( () => value_search_enabled.value && hidden_count.value > 0 )
const value_search_open = computed( () => can_search_values.value && see_more_tags.value )
const label_matches = computed( () => value_search_open.value ? matchFacetValueLabels( terms.value, value_query.value ) : null )
const visible_terms = computed( () => label_matches.value ? Array.from( label_matches.value.keys() ) : terms.value )
const values_attributes = computed( () => {
	if ( is_buttons.value ) {
		return { class: 'facet-buttons', role: 'group', 'aria-label': props.facet.title }
	}
	if ( value_search_enabled.value ) {
		return { id: values_id, class: { 'facet-value-search-results': value_search_open.value } }
	}
	return {}
} )

watch( can_search_values, ( can_search ) => {
	if ( ! can_search ) {
		see_more_tags.value = false
		value_query.value = ''
	}
} )

watch( value_query, () => {
	if ( value_search_open.value && values_list.value ) {
		values_list.value.scrollTop = 0
	}
} )

async function toggle_value_search() {
	see_more_tags.value = ! see_more_tags.value
	if ( ! see_more_tags.value ) {
		value_query.value = ''
		values_toggle.value?.focus()
		return
	}
	await nextTick()
	value_search.value?.focus()
}

const activation = createIncludeActivation( {
	isRadio: () => is_radio.value,
	isSelected: is_selected,
	activate,
	contains: ( node ) => !! root.value?.contains( node ),
} )
onBeforeUnmount( activation.dispose )

/**
 * @param {Object} term
 * @returns {Object|null} The swatch this row renders, or null for a plain row.
 */
function swatch_of( term ) {
	if ( ! offersSwatches( props.facet ) || ! isRenderableSwatch( term.swatch ) ) {
		return null
	}
	return 'image' === term.swatch.type && broken_images.has( String( term.slug ) ) ? null : term.swatch
}

/**
 * Renders its slot only: the list layout keeps its rows directly in the facet body.
 */
function PassThrough( _props, { slots } ) {
	return slots.default?.()
}

/**
 * @param {Object} term
 * @returns {boolean} Whether the value has no matches in the current selection.
 */
function is_zero( term ) {
	return 0 === Number( term.count )
}

/**
 * Run the refinement and keep keyboard focus on the same value.
 *
 * @param {Event} event
 * @param {string|number} slug
 */
function activate( event, slug ) {
	const had_focus = event.currentTarget === document.activeElement
	term_click( slug ).then( () => nextTick() ).then( () => restore_focus( had_focus, 'input.facet-input', slug ) )
}

/**
 * Toggle a value's exclusion, keeping keyboard focus on its button.
 *
 * @param {Event} event
 * @param {string|number} slug
 */
function toggle_exclusion( event, slug ) {
	const had_focus = event.currentTarget === document.activeElement
	exclude_term_click( slug ).then( () => nextTick() ).then( () => restore_focus( had_focus, 'button.facet-exclude', slug ) )
}

/**
 * The refined response lists selected and excluded values first, so rows move and the browser
 * drops focus to the page. When the control had focus and nothing else took it meanwhile, focus
 * returns to the same value's control — or, when that value is no longer listed (for example
 * hidden again by "see more"), to the facet's first include control.
 *
 * @param {boolean} had_focus
 * @param {string} selector
 * @param {string|number} slug
 */
function restore_focus( had_focus, selector, slug ) {
	const lost = ! document.activeElement || document.activeElement === document.body
	if ( ! had_focus || ! lost || ! root.value ) {
		return
	}
	const same = [ ...root.value.querySelectorAll( selector ) ].find( ( item ) => item.dataset.value === String( slug ) )
	const target = same || root.value.querySelector( 'input.facet-input' )
	target?.focus()
}

/**
 * @param {Object} term
 * @returns {string} The button's accessible name; the pressed state is announced separately.
 */
function exclude_label( term ) {
	return interpolatedLabel( 'Exclude {value}', { value: term.label } )
}
</script>

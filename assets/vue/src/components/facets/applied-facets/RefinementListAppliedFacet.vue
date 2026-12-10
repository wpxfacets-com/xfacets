<template>
	<div v-for="term in included_terms"
	     :key="'included-' + term.slug"
	     :class="'filter-chip facet-' + facet.slug + ' source-' + facet.source"
	     @click.prevent="remove_filter( term.slug )"
	>
		{{ applied_label( term ) }} <span class="chip-x">×</span>
	</div>
	<button v-for="term in excluded_terms"
	        type="button"
	        :key="'excluded-' + term.slug"
	        :class="'filter-chip filter-chip--excluded facet-' + facet.slug + ' source-' + facet.source"
	        :data-value="term.slug"
	        :aria-label="excluded_label( term ) + '; ' + remove_exclusion_label( term )"
	        :title="remove_exclusion_label( term )"
	        @click="remove_exclusion_chip( $event, term.slug )"
	>
		{{ excluded_label( term ) }} <span class="chip-x" aria-hidden="true">×</span>
	</button>
</template>
<script setup>
// Applied-filter chips for a refinement-list/radio/rating facet: one chip per selected term and
// one per excluded term, each removable individually.
//
// A value missing from the facet's options — absent from the returned buckets, or no longer a
// term — still gets a chip, labelled with its raw value, so a filter that empties the results can
// always be removed on its own. Exclusion chips do not depend on the facet offering the exclusion
// control: an exclusion carried by a shared URL is removable even when the merchant turned the
// control off.
//
// Exclusion chips are native buttons whose names include their visible label and removal action,
// so they take Tab focus
// and Enter/Space remove one exclusion; often there is no row control left for that value (absent
// from the buckets, or the option is off), and "Clear all" would also drop unrelated filters.
// Selection chips keep their earlier markup.
import { computed, nextTick } from "vue";
import useAppliedFacet from "@/components/composable/useAppliedFacet.js";
import { interpolatedLabel } from '@/labels.js'
import { exclusionChipPosition, restoreExclusionChipFocus } from '@/applied-filter-focus.js'

const props = defineProps({
	facet: Object
})

/**
 * The applied terms of one selection list, in the facet's option order, then any value the
 * options do not contain.
 *
 * @param {Array} selected
 * @returns {Array<Object>}
 */
function applied_terms( selected ) {
	const wanted = ( selected || [] ).map( String )
	const terms = ( props.facet.values || [] ).filter( ( term ) => wanted.includes( String( term.slug ) ) )
	const known = terms.map( ( term ) => String( term.slug ) )
	const missing = wanted.filter( ( slug, index ) => ! known.includes( slug ) && wanted.indexOf( slug ) === index )

	return [ ...terms, ...missing.map( ( slug ) => ( { slug, label: slug } ) ) ]
}

const included_terms = computed( () => applied_terms( props.facet.selected_values ) )
const excluded_terms = computed( () => applied_terms( props.facet.selected_values_excluded ) )

/**
 * `On sale` is represented by a single generic "Yes" option in the checkbox list.
 * In Active Filters, the facet title is more useful than that implementation detail.
 */
function applied_label( term ) {
	if ( props.facet.source_value?.woocommerce === 'on-sale' ) {
		return props.facet.title || term.label
	}

	return term.label
}

/**
 * The WooCommerce yes/no sources (on sale, stock, featured) have one generic "Yes" option, so an
 * exclusion chip names the facet instead: "Excluded: In stock", never "Excluded: Yes".
 */
function excluded_value_label( term ) {
	if ( [ 'on-sale', 'stock', 'favorites' ].includes( props.facet.source_value?.woocommerce ) ) {
		return props.facet.title || term.label
	}

	return term.label
}

function excluded_label( term ) {
	return interpolatedLabel( 'Excluded: {value}', { value: excluded_value_label( term ) } )
}

function remove_exclusion_label( term ) {
	return interpolatedLabel( 'Remove exclusion of {value}', { value: excluded_value_label( term ) } )
}

const { remove_filter, remove_exclusion } = useAppliedFacet( props.facet )

/**
 * Remove one exclusion and, when the chip had keyboard focus, hand focus to its neighbour once the
 * refreshed chips are mounted (see `applied-filter-focus.js`).
 *
 * @param {Event} event
 * @param {string|number} slug
 */
function remove_exclusion_chip( event, slug ) {
	const position = event.currentTarget === document.activeElement ? exclusionChipPosition( event.currentTarget ) : null
	remove_exclusion( slug ).then( () => nextTick() ).then( () => restoreExclusionChipFocus( position ) )
}
</script>

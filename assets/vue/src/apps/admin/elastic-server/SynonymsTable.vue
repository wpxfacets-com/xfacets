<template>
	<div class="xkit-syn-table-wrap">
		<table class="xkit-syn-table">
			<thead>
				<tr>
					<th scope="col" class="xkit-syn-table__check">
						<label class="xkit-check">
							<input
								ref="selectAll"
								type="checkbox"
								:checked="allOnPageSelected"
								@change="emit( 'select-page', $event.target.checked )"
							/>
							<i aria-hidden="true"></i>
							<span class="screen-reader-text">{{ t( 'Select all rules on this page' ) }}</span>
						</label>
					</th>
					<th scope="col">{{ t( 'Terms' ) }}</th>
					<th scope="col">{{ t( 'Type' ) }}</th>
					<th scope="col">{{ t( 'Status' ) }}</th>
					<th scope="col">{{ t( 'Actions' ) }}</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="rule in rules"
					:key="rule.id"
					:class="{ 'is-selected': isSelected( rule.id ), 'is-disabled': ! rule.enabled }"
				>
					<td class="xkit-syn-table__check">
						<label class="xkit-check">
							<input
								type="checkbox"
								:checked="isSelected( rule.id )"
								@change="emit( 'select', rule.id, $event.target.checked )"
							/>
							<i aria-hidden="true"></i>
							<span class="screen-reader-text">{{ t( 'Select rule' ) }}</span>
						</label>
					</td>

					<td>
						<div class="xkit-terms">
							<span v-for="term in rule.terms" :key="`t-${ term }`" class="xkit-term">{{ term }}</span>
							<template v-if="rule.type === 'directional'">
								<span class="xkit-terms__arrow" :aria-label="t( 'expands into' )">&rarr;</span>
								<span v-for="term in rule.target" :key="`g-${ term }`" class="xkit-term xkit-term--target">{{ term }}</span>
							</template>
						</div>
					</td>

					<td>
						<span class="xkit-type-chip" :class="`xkit-type-chip--${ rule.type }`">
							{{ rule.type === 'equivalent' ? t( 'Equivalent' ) : t( 'Directional' ) }}
						</span>
					</td>

					<td>
						<span class="xkit-syn-status" :class="`xkit-syn-status--${ statusOf( rule ) }`">
							{{ statusLabel( rule ) }}
						</span>
					</td>

					<td>
						<div class="xkit-row-actions">
							<button
								type="button"
								class="xkit-btn xkit-btn--icon"
								:aria-label="t( 'Edit' )"
								@click="emit( 'edit', rule.id )"
							>&#9998;</button>
							<button
								type="button"
								class="xkit-btn xkit-btn--icon is-danger"
								:aria-label="t( 'Delete' )"
								@click="emit( 'delete', rule.id )"
							>&times;</button>
						</div>
					</td>
				</tr>
			</tbody>
		</table>
	</div>
</template>

<script setup>
// Presentational only: every piece of state (selection, filters, paging) lives in SynonymsTab
// so that a save posts one snapshot rather than reconciling table-local state.
import { computed, ref, watch } from 'vue'

const props = defineProps( {
	rules: { type: Array, required: true },
	selected: { type: Array, required: true },
	overlaps: { type: Object, default: () => ( {} ) },
	deployedRevision: { type: Number, default: 0 },
	revision: { type: Number, default: 0 },
	t: { type: Function, required: true },
} )

const emit = defineEmits( [ 'select', 'select-page', 'edit', 'delete' ] )

const selectAll = ref( null )

const isSelected = ( id ) => props.selected.includes( id )

const allOnPageSelected = computed(
	() => props.rules.length > 0 && props.rules.every( ( rule ) => isSelected( rule.id ) )
)

const someOnPageSelected = computed(
	() => props.rules.some( ( rule ) => isSelected( rule.id ) ) && ! allOnPageSelected.value
)

// `indeterminate` is a DOM property with no HTML attribute, so it has to be assigned directly.
watch(
	someOnPageSelected,
	( value ) => {
		if ( selectAll.value ) {
			selectAll.value.indeterminate = value
		}
	},
	{ immediate: true }
)

function statusOf( rule ) {
	if ( ! rule.enabled ) {
		return 'disabled'
	}
	if ( rule.status === 'pending' || rule.status === 'rejected' ) {
		return rule.status
	}
	if ( props.overlaps[ rule.id ] ) {
		return 'conflict'
	}

	if ( ! Number.isInteger( props.revision ) || ! Number.isInteger( props.deployedRevision ) ) {
		return 'unavailable'
	}

	// A rule is only live once the set it belongs to has actually been pushed. Rules cannot be
	// deployed individually, so this is a property of the whole set.
	return props.revision > props.deployedRevision ? 'pending' : 'live'
}

function statusLabel( rule ) {
	const labels = {
		unavailable: props.t( 'Unavailable' ),
		live: props.t( 'Live' ),
		pending: props.t( 'Pending deploy' ),
		conflict: props.t( 'Conflict' ),
		disabled: props.t( 'Disabled' ),
		rejected: props.t( 'Rejected' ),
	}

	return labels[ statusOf( rule ) ] || statusOf( rule )
}
</script>

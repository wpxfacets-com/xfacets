<script setup>
import { formatLabel } from './formatLabel.js'

const props = defineProps( {
  correction: { type: Object, default: null },
  labels: { type: Object, required: true },
  query: { type: String, required: true },
  total: { type: Number, required: true },
} )

const emit = defineEmits( [ 'select' ] )

function selectCorrection() {
  emit( 'select', { kind: 'correction', query: props.correction.query } )
}
</script>

<template>
  <div v-if="correction" class="xfacets-search-bar__correction">
    <span>{{ formatLabel( labels.no_exact_match, query ) }} </span>
    <button type="button" @mousedown.prevent @click="selectCorrection">{{ correction.label }}</button>
    <span>?</span><span v-if="total > 0">&nbsp;{{ formatLabel( labels.fuzzy_matches, total ) }}</span>
  </div>
</template>

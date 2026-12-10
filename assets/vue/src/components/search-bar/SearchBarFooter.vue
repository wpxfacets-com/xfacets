<script setup>
import { formatLabel } from './formatLabel.js'

defineProps( {
  activeIndex: { type: Number, required: true },
  labels: { type: Object, required: true },
  option: { type: Object, default: null },
  query: { type: String, required: true },
  total: { type: Number, required: true },
  zeroState: { type: Boolean, required: true },
} )

defineEmits( [ 'activate', 'select' ] )
</script>

<template>
  <!--
    `presentation` so the "See all" option reaches the listbox directly. The credit line is inert
    text rather than a link: a focusable anchor inside a listbox is both invalid ARIA and a keyboard
    trap between the last option and the input.
  -->
  <div class="xfacets-search-bar__footer" role="presentation">
    <button
      v-if="option"
      :id="option.id"
      type="button"
      role="option"
      tabindex="-1"
      :aria-selected="activeIndex === option.index"
      class="xfacets-search-bar__see-all"
      :class="{ 'is-active': activeIndex === option.index }"
      @mouseenter="$emit( 'activate', option.index )"
      @mousedown.prevent
      @click="$emit( 'select', option )"
    >{{ zeroState ? formatLabel( labels.browse_all, total ) : formatLabel( labels.see_all, total, query ) }} <span aria-hidden="true">→</span></button>
    <span class="xfacets-search-bar__credit" aria-hidden="true"><kbd>↑↓</kbd><kbd>↵</kbd> {{ labels.powered_by }} WPXFacets</span>
  </div>
</template>

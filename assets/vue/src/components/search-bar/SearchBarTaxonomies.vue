<script setup>
defineProps( {
  labels: { type: Object, required: true },
  groups: { type: Array, required: true },
  panelId: { type: String, required: true },
  activeIndex: { type: Number, required: true },
} )
defineEmits( [ 'activate', 'select' ] )
</script>

<template>
  <section v-for="group in groups" :key="group.id" class="xfacets-search-bar__taxonomy-group" role="group" :aria-labelledby="`${panelId}-${group.id}-heading`">
    <h2 :id="`${panelId}-${group.id}-heading`" class="xfacets-search-bar__heading" role="presentation">{{ group.title }}</h2>
    <button v-for="option in group.items" :id="option.id" :key="`${option.taxonomy}:${option.term_id}`"
      type="button" role="option" tabindex="-1" :aria-selected="activeIndex === option.index"
      :aria-label="`${group.title}: ${option.label}`"
      class="xfacets-search-bar__term xfacets-search-bar__taxonomy-option" :class="{ 'is-active': activeIndex === option.index }"
      @mouseenter="$emit( 'activate', option.index )" @mousedown.prevent @click="$emit( 'select', option )">
      <span class="xfacets-search-bar__taxonomy-icon" aria-hidden="true">
        <svg v-if="option.taxonomy === 'product_cat'" width="14" height="14" viewBox="0 0 16 16" fill="none">
          <rect x="1.5" y="1.5" width="5" height="5" rx="1" stroke="currentColor" />
          <rect x="9.5" y="1.5" width="5" height="5" rx="1" stroke="currentColor" />
          <rect x="1.5" y="9.5" width="5" height="5" rx="1" stroke="currentColor" />
          <rect x="9.5" y="9.5" width="5" height="5" rx="1" stroke="currentColor" />
        </svg>
        <svg v-else width="14" height="14" viewBox="0 0 16 16" fill="none">
          <path d="M2 2h6l6 6-6 6-6-6V2Z" stroke="currentColor" stroke-linejoin="round" />
          <circle cx="5" cy="5" r="1" fill="currentColor" />
        </svg>
      </span>
      <span class="xfacets-search-bar__taxonomy-body">
        <span class="xfacets-search-bar__taxonomy-label">{{ option.label }}</span>
        <span class="xfacets-search-bar__taxonomy-detail" aria-hidden="true">{{ option.taxonomy === 'product_cat' ? labels.browse_category : option.taxonomy === 'product_brand' ? labels.shop_by_brand : labels.browse_products }}</span>
      </span>
      <span class="xfacets-search-bar__arrow" aria-hidden="true">→</span>
    </button>
  </section>
</template>

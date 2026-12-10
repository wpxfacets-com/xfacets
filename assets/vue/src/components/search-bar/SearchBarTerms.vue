<script setup>
defineProps( {
  activeIndex: { type: Number, required: true },
  headingId: { type: String, required: true },
  labels: { type: Object, required: true },
  loading: { type: Boolean, required: true },
  query: { type: String, required: true },
  recentOptions: { type: Array, required: true },
  termOptions: { type: Array, required: true },
  zeroState: { type: Boolean, required: true },
} )

defineEmits( [ 'activate', 'clear-recent', 'select' ] )

function completionParts( label, query ) {
  const text = String( label || '' )
  if ( query && text.toLocaleLowerCase().startsWith( query.toLocaleLowerCase() ) ) {
    return [ text.slice( 0, query.length ), text.slice( query.length ) ]
  }
  return [ '', text ]
}
</script>

<template>
  <!--
    `role="group"` is what a listbox is allowed to own. Headings, the Clear button and the empty
    state are marked `presentation` so only the options themselves reach the accessibility tree.
  -->
  <section class="xfacets-search-bar__text-suggestions" role="group" :aria-labelledby="headingId">
    <template v-if="zeroState && recentOptions.length">
      <h2 class="xfacets-search-bar__heading" role="presentation">
        {{ labels.recent }}
        <button type="button" @mousedown.prevent @click="$emit( 'clear-recent' )">{{ labels.clear_recent }}</button>
      </h2>
      <button
        v-for="option in recentOptions"
        :id="option.id"
        :key="`recent:${option.query}`"
        type="button"
        role="option"
        tabindex="-1"
        :aria-selected="activeIndex === option.index"
        class="xfacets-search-bar__term"
        :class="{ 'is-active': activeIndex === option.index }"
        @mouseenter="$emit( 'activate', option.index )"
        @mousedown.prevent
        @click="$emit( 'select', option )"
      ><span aria-hidden="true">↻</span><span>{{ option.query }}</span></button>
    </template>

    <h2 :id="headingId" class="xfacets-search-bar__heading" role="presentation">{{ zeroState ? labels.trending : labels.suggestions }}</h2>
    <!--
      Announced, not hidden: §3.4.2 requires the empty Suggestions state to be perceivable rather
      than a silently collapsed column, so the em dash carries the real label for assistive tech.
    -->
    <p
      v-if="!loading && termOptions.length === 0"
      class="xfacets-search-bar__empty xfacets-search-bar__empty--compact"
      role="presentation"
    ><span aria-hidden="true">—</span><span class="xfacets-search-bar__screen-reader">{{ labels.no_suggestions }}</span></p>

    <button
      v-for="option in termOptions"
      :id="option.id"
      :key="`${option.kind}:${option.query}`"
      type="button"
      role="option"
      tabindex="-1"
      :aria-label="option.label"
      :aria-selected="activeIndex === option.index"
      class="xfacets-search-bar__term"
      :class="{ 'is-active': activeIndex === option.index }"
      @mouseenter="$emit( 'activate', option.index )"
      @mousedown.prevent
      @click="$emit( 'select', option )"
    >
      <span class="xfacets-search-bar__term-icon" aria-hidden="true">⌕</span>
      <span class="xfacets-search-bar__term-text" :title="option.label">
        <span class="xfacets-search-bar__typed">{{ completionParts( option.label, query )[0] }}</span><strong>{{ completionParts( option.label, query )[1] }}</strong>
      </span>
      <span class="xfacets-search-bar__arrow" aria-hidden="true">↖</span>
    </button>
  </section>
</template>

<script setup>
import { computed } from 'vue'
import SearchBarCorrection from './SearchBarCorrection.vue'
import SearchBarFooter from './SearchBarFooter.vue'
import SearchBarProducts from './SearchBarProducts.vue'
import SearchBarTaxonomies from './SearchBarTaxonomies.vue'
import SearchBarTerms from './SearchBarTerms.vue'

const props = defineProps( {
  activeIndex: { type: Number, required: true },
  correction: { type: Object, default: null },
  currency: { type: String, default: 'USD' },
  id: { type: String, required: true },
  label: { type: String, required: true },
  labels: { type: Object, required: true },
  loading: { type: Boolean, required: true },
  locale: { type: String, default: '' },
  priceDecimals: { type: Number, default: 2 },
  productOptions: { type: Array, required: true },
  query: { type: String, required: true },
  queryState: { type: Boolean, required: true },
  recentOptions: { type: Array, required: true },
  seeAllOption: { type: Object, default: null },
  taxonomyGroups: { type: Array, default: () => [] },
  termOptions: { type: Array, required: true },
  total: { type: Number, required: true },
  visible: { type: Boolean, required: true },
  zeroState: { type: Boolean, required: true },
} )

defineEmits( [ 'activate', 'clear-recent', 'select' ] )

const termsHeadingId = computed( () => `${ props.id }-terms-heading` )
const productsHeadingId = computed( () => `${ props.id }-products-heading` )
</script>

<template>
  <!--
    The visual dropdown is NOT the listbox. A `listbox` may only own `option` and `group`, and the
    correction bar contains a real button — putting it inside broke the ownership chain and made
    `aria-activedescendant` point at nodes screen readers never announced as options.

    The inner `__listbox` carries the role and is `display: contents`, so the accessibility tree is
    correct while the grid layout stays exactly as it was.
  -->
  <div v-show="visible" class="xfacets-search-bar__panel">
    <SearchBarCorrection
      :correction="correction"
      :labels="labels"
      :query="query"
      :total="total"
      @select="$emit( 'select', $event )"
    />

    <div :id="id" class="xfacets-search-bar__listbox" role="listbox" :aria-label="label">
      <div class="xfacets-search-bar__columns" role="presentation">
        <div role="presentation" class="xfacets-search-bar__column xfacets-search-bar__column--left">
        <SearchBarTaxonomies :labels="labels" :groups="taxonomyGroups" :panel-id="id" :active-index="activeIndex" @activate="$emit( 'activate', $event )" @select="$emit( 'select', $event )" />
        <SearchBarTerms
          :active-index="activeIndex"
          :heading-id="termsHeadingId"
          :labels="labels"
          :loading="loading"
          :query="query"
          :recent-options="recentOptions"
          :term-options="termOptions"
          :zero-state="zeroState"
          @activate="$emit( 'activate', $event )"
          @clear-recent="$emit( 'clear-recent' )"
          @select="$emit( 'select', $event )"
        />
        </div>
        <SearchBarProducts
          :active-index="activeIndex"
          :currency="currency"
          :heading-id="productsHeadingId"
          :labels="labels"
          :loading="loading"
          :locale="locale"
          :options="productOptions"
          :price-decimals="priceDecimals"
          :query="query"
          :query-state="queryState"
          :zero-state="zeroState"
          @activate="$emit( 'activate', $event )"
          @select="$emit( 'select', $event )"
        />
      </div>

      <SearchBarFooter
        :active-index="activeIndex"
        :labels="labels"
        :option="seeAllOption"
        :query="query"
        :total="total"
        :zero-state="zeroState"
        @activate="$emit( 'activate', $event )"
        @select="$emit( 'select', $event )"
      />
    </div>
  </div>
</template>

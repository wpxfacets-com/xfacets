<script setup>
import { computed } from 'vue'
import { formatLabel } from './formatLabel.js'

const props = defineProps( {
  activeIndex: { type: Number, required: true },
  currency: { type: String, default: 'USD' },
  headingId: { type: String, required: true },
  labels: { type: Object, required: true },
  loading: { type: Boolean, required: true },
  locale: { type: String, default: '' },
  options: { type: Array, required: true },
  priceDecimals: { type: Number, default: 2 },
  query: { type: String, required: true },
  queryState: { type: Boolean, required: true },
  zeroState: { type: Boolean, required: true },
} )

const emit = defineEmits( [ 'activate', 'select' ] )

const formatter = computed( () => {
  try {
    return new Intl.NumberFormat( props.locale || undefined, {
      style: 'currency',
      currency: props.currency || 'USD',
      minimumFractionDigits: Number( props.priceDecimals ?? 2 ),
      maximumFractionDigits: Number( props.priceDecimals ?? 2 ),
    } )
  } catch ( error ) {
    return new Intl.NumberFormat()
  }
} )

function formatPrice( value ) {
  return value === null || value === undefined ? '' : formatter.value.format( Number( value ) )
}

function productEyebrow( product ) {
  return product.matched_fragments?.[ 0 ] || ''
}

function titleParts( title ) {
  const text = String( title || '' )
  const query = props.query.toLocaleLowerCase()
  const index = query ? text.toLocaleLowerCase().indexOf( query ) : -1
  return index < 0
    ? [ text, '', '' ]
    : [ text.slice( 0, index ), text.slice( index, index + query.length ), text.slice( index + query.length ) ]
}

/**
 * Let the browser handle the navigation.
 *
 * Products are real anchors so Cmd/middle-click, "open in new tab" and copy-link keep working;
 * only a plain left click is intercepted, and then only to record the recent search before the
 * default navigation proceeds.
 */
function onClick( event, option ) {
  if ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0 ) return
  event.preventDefault()
  emit( 'select', option )
}
</script>

<template>
  <section class="xfacets-search-bar__column" role="group" :aria-labelledby="headingId">
    <h2 :id="headingId" class="xfacets-search-bar__heading" role="presentation">{{ zeroState ? labels.featured : labels.products }}</h2>
    <p v-if="loading" class="xfacets-search-bar__empty" role="presentation">{{ labels.loading }}</p>
    <p v-else-if="queryState && options.length === 0" class="xfacets-search-bar__empty" role="presentation">{{ formatLabel( labels.nothing_matched, query ) }}</p>
    <p v-else-if="zeroState && options.length === 0" class="xfacets-search-bar__empty" role="presentation"><span aria-hidden="true">—</span></p>

    <a
      v-for="option in options"
      :id="option.id"
      :key="option.product.id"
      :href="option.product.url"
      role="option"
      tabindex="-1"
      :aria-selected="activeIndex === option.index"
      class="xfacets-search-bar__product"
      :class="{ 'is-active': activeIndex === option.index }"
      @mouseenter="$emit( 'activate', option.index )"
      @mousedown.prevent
      @click="onClick( $event, option )"
    >
      <span class="xfacets-search-bar__thumbnail">
        <img v-if="option.product.image?.src" :src="option.product.image.src" :alt="option.product.image.alt || ''" :width="option.product.image.width || 46" :height="option.product.image.height || 46">
        <span v-else aria-hidden="true">◇</span>
      </span>
      <span class="xfacets-search-bar__product-info">
        <span class="xfacets-search-bar__eyebrow">{{ productEyebrow( option.product ) }}</span>
        <span class="xfacets-search-bar__product-title"><span>{{ titleParts( option.product.title )[0] }}</span><mark v-if="titleParts( option.product.title )[1]">{{ titleParts( option.product.title )[1] }}</mark><span>{{ titleParts( option.product.title )[2] }}</span></span>
      </span>
      <span class="xfacets-search-bar__price">
        <strong>{{ formatPrice( option.product.price?.current ) }}</strong>
        <del v-if="option.product.price?.on_sale && option.product.price?.regular !== null">{{ formatPrice( option.product.price.regular ) }}</del>
        <small v-if="!option.product.stock?.in_stock">{{ labels.out_of_stock }}</small>
      </span>
    </a>
  </section>
</template>

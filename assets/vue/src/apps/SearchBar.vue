<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { v4 as uuidv4 } from 'uuid'
import { formatLabel } from '../components/search-bar/formatLabel.js'
import SearchBarPanel from '../components/search-bar/SearchBarPanel.vue'
import { useRecentSearches } from '../components/search-bar/useRecentSearches.js'

const props = defineProps( {
  state: { type: Object, required: true },
} )
const state = props.state

const root = ref( null )
const input = ref( null )
const draft = ref( String( props.state.query || '' ) )
const open = ref( false )
const loading = ref( false )
const response = ref( null )
const activeIndex = ref( -1 )
const liveMessage = ref( '' )
const suppressedUntil = ref( 0 )
const { clearRecent, loadRecent, recent, saveRecent } = useRecentSearches()

let debounceTimer = null
let requestController = null

const labels = computed( () => props.state.labels || {} )
const normalizedQuery = computed( () => draft.value.trim() )
const minimumCharacters = computed( () => Number( props.state.minimum_characters || 3 ) )
const isZeroState = computed( () => normalizedQuery.value.length === 0 )
const isQueryState = computed( () => normalizedQuery.value.length >= minimumCharacters.value )
const panelVisible = computed( () => open.value && ( isZeroState.value || isQueryState.value || loading.value ) )
const completions = computed( () => isQueryState.value ? ( response.value?.completions || [] ) : [] )
const products = computed( () => isQueryState.value ? ( response.value?.products || [] ) : ( response.value?.featured_products || [] ) )
const trending = computed( () => isZeroState.value ? ( response.value?.trending || [] ) : [] )
const total = computed( () => isQueryState.value ? Number( response.value?.total || 0 ) : Number( response.value?.catalog_total || 0 ) )
const panelId = computed( () => `${ props.state.id }-panel` )

const options = computed( () => {
  const result = []
  const groups = response.value?.taxonomy_groups || []
  groups.forEach( group => {
    group.items.forEach( item => result.push( { ...item, kind: 'taxonomy', groupId: group.id, groupTitle: group.title } ) )
  } )

	if ( isZeroState.value ) {
		if ( props.state.show_recent !== false ) {
			recent.value.forEach( ( entry ) => result.push( { kind: 'recent', query: entry.query } ) )
		}
    trending.value.forEach( ( entry ) => result.push( { kind: 'trending', query: entry.query, label: entry.label || entry.query } ) )
  } else {
    completions.value.forEach( ( entry ) => result.push( { kind: 'completion', ...entry } ) )
  }

  products.value.forEach( ( product ) => result.push( { kind: 'product', product } ) )
  if ( total.value > 0 ) {
    result.push( { kind: 'all', query: normalizedQuery.value } )
  }

  return result.map( ( item, index ) => ( {
    ...item,
    id: optionId( index ),
    index,
  } ) )
} )

const recentOptions = computed( () => options.value.filter( ( item ) => item.kind === 'recent' ) )
const termOptions = computed( () => options.value.filter( ( item ) => item.kind === 'trending' || item.kind === 'completion' ) )
const taxonomyGroups = computed( () => ( response.value?.taxonomy_groups || [] ).map( group => ( { ...group, items: options.value.filter( item => item.kind === 'taxonomy' && item.groupId === group.id ) } ) ) )
const productOptions = computed( () => options.value.filter( ( item ) => item.kind === 'product' ) )
const seeAllOption = computed( () => options.value.find( ( item ) => item.kind === 'all' ) || null )
const activeDescendant = computed( () => options.value[ activeIndex.value ]?.id )

const resultUrl = computed( () => {
  try {
    return new URL( props.state.results_url, window.location.href )
  } catch ( error ) {
    return new URL( window.location.href )
  }
} )
const formAction = computed( () => {
  const url = new URL( resultUrl.value )
  url.search = ''
  url.hash = ''
  return url.toString()
} )
const hiddenParameters = computed( () => {
  const values = []
  resultUrl.value.searchParams.forEach( ( value, name ) => {
    if ( name !== 'xfacets_q' ) values.push( { name, value } )
  } )
  return values
} )

function optionId( index ) {
  return `${ props.state.id }-option-${ index }`
}

function searchUrl( query, eventId = '' ) {
  const url = new URL( resultUrl.value )
  url.searchParams.set( 'xfacets_q', query )
  if ( eventId ) url.searchParams.set( 'xfacets_search_event', eventId )
  return url.toString()
}

function searchEventId() {
  try {
    return uuidv4()
  } catch ( error ) {
    // Search remains functional when the browser cannot create a secure marker; the request is
    // simply ineligible for best-effort analytics.
    return ''
  }
}

function commitSearch( query ) {
  const value = String( query || '' ).trim()
  if ( ! value ) return
  saveRecent( value )
  window.location.assign( searchUrl( value, searchEventId() ) )
}

function browseAll() {
  window.location.assign( resultUrl.value.toString() )
}

function commitProduct( product ) {
  if ( normalizedQuery.value ) saveRecent( normalizedQuery.value )
  window.location.assign( product.url )
}

function activate( item ) {
  if ( ! item ) return
  if ( item.kind === 'taxonomy' ) window.location.assign( item.url )
  else if ( item.kind === 'product' ) commitProduct( item.product )
  else if ( item.kind === 'all' ) isZeroState.value ? browseAll() : commitSearch( normalizedQuery.value )
  else commitSearch( item.query || item.label )
}

function onSubmit() {
  commitSearch( normalizedQuery.value )
}

/**
 * Whether the page currently being viewed was loaded by a committed query.
 *
 * The global query is deliberately not an applied-filter chip, so this input is the only place a
 * visitor can see — and undo — an active search.
 */
function hasCommittedQuery() {
  try {
    return !! new URL( window.location.href ).searchParams.get( 'xfacets_q' )
  } catch ( error ) {
    return false
  }
}

function clearInput() {
  draft.value = ''
  response.value = null
  activeIndex.value = -1

  // Clearing the field while looking at search results has to actually clear the results.
  // Emptying the input alone would leave the page filtered by a query with nothing on screen
  // explaining why. Sidebar filters and paging stay in the URL — this clears the search, not
  // everything.
  if ( hasCommittedQuery() ) {
    const url = new URL( window.location.href )
    url.searchParams.delete( 'xfacets_q' )
    window.location.assign( url.toString() )
    return
  }

  open.value = true
  nextTick( () => input.value?.focus() )
  scheduleFetch()
}

function onFocus() {
  open.value = true
  scheduleFetch()
}

function onDocumentPointerDown( event ) {
  if ( root.value && ! root.value.contains( event.target ) ) {
    open.value = false
    activeIndex.value = -1
  }
}

function moveActive( direction ) {
  if ( options.value.length === 0 ) return
  if ( ! open.value ) open.value = true

  activeIndex.value = direction > 0
    ? ( activeIndex.value + 1 ) % options.value.length
    : ( activeIndex.value <= 0 ? options.value.length - 1 : activeIndex.value - 1 )

  nextTick( () => document.getElementById( optionId( activeIndex.value ) )?.scrollIntoView( { block: 'nearest' } ) )
}

function onKeydown( event ) {
  if ( event.key === 'Escape' ) {
    open.value = false
    activeIndex.value = -1
    return
  }
  if ( event.key === 'Tab' ) {
    open.value = false
    return
  }
  if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
    event.preventDefault()
    moveActive( event.key === 'ArrowDown' ? 1 : -1 )
    return
  }
  if ( event.key === 'Enter' && activeIndex.value >= 0 ) {
    event.preventDefault()
    activate( options.value[ activeIndex.value ] )
  }
}

function scheduleFetch() {
  window.clearTimeout( debounceTimer )
  requestController?.abort()

  if ( Date.now() < suppressedUntil.value ) {
    response.value = null
    open.value = false
    loading.value = false
    liveMessage.value = labels.value.rate_limited || ''
    return
  }
  if ( ! isZeroState.value && ! isQueryState.value ) {
    response.value = null
    loading.value = false
    return
  }

  debounceTimer = window.setTimeout( fetchSuggestions, isQueryState.value ? 150 : 0 )
}

async function fetchSuggestions() {
  requestController?.abort()
  const controller = new AbortController()
  requestController = controller
  loading.value = true
  liveMessage.value = labels.value.loading || ''

  const url = new URL( props.state.endpoint, window.location.href )
  url.searchParams.set( 'q', normalizedQuery.value )
  url.searchParams.set( 'lang', props.state.lang || '' )

  try {
    const result = await fetch( url, { method: 'GET', signal: controller.signal, credentials: 'same-origin' } )
    if ( controller.signal.aborted ) return
    if ( result.status === 429 ) {
      const seconds = Math.max( 1, Number( result.headers.get( 'Retry-After' ) || 10 ) )
      suppressedUntil.value = Date.now() + seconds * 1000
      open.value = false
      liveMessage.value = labels.value.rate_limited || ''
      return
    }
    if ( ! result.ok ) throw new Error( `HTTP ${ result.status }` )

    const payload = await result.json()
    if ( controller.signal.aborted ) return
    response.value = payload
    activeIndex.value = -1
    open.value = true
    liveMessage.value = formatLabel( labels.value.loaded, options.value.length )
  } catch ( error ) {
    if ( controller.signal.aborted || error.name === 'AbortError' ) return
    response.value = null
    open.value = false
    liveMessage.value = labels.value.unavailable || ''
  } finally {
    if ( requestController === controller ) loading.value = false
  }
}

watch( draft, () => {
  response.value = null
  activeIndex.value = -1
  open.value = true
  scheduleFetch()
} )

onMounted( () => {
  loadRecent()
  document.addEventListener( 'pointerdown', onDocumentPointerDown )
} )

onBeforeUnmount( () => {
  window.clearTimeout( debounceTimer )
  requestController?.abort()
  document.removeEventListener( 'pointerdown', onDocumentPointerDown )
} )
</script>

<template>
  <div ref="root" class="xfacets-search-bar">
    <form class="xfacets-search-bar__form" :action="formAction" method="get" role="search" @submit.prevent="onSubmit">
      <input v-for="parameter in hiddenParameters" :key="`${parameter.name}:${parameter.value}`" type="hidden" :name="parameter.name" :value="parameter.value">
      <label class="xfacets-search-bar__screen-reader" :for="state.id">{{ labels.search }}</label>
      <span class="xfacets-search-bar__search-icon" aria-hidden="true">
        <svg width="16" height="16" viewBox="0 0 16 16" fill="none"><circle cx="6.5" cy="6.5" r="4.75" stroke="currentColor" stroke-width="1.5"/><path d="m10 10 4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
      </span>
      <input
        :id="state.id"
        ref="input"
        v-model="draft"
        class="xfacets-search-bar__input"
        name="xfacets_q"
        type="search"
        :placeholder="state.placeholder"
        maxlength="100"
        autocomplete="off"
        role="combobox"
        aria-autocomplete="list"
        :aria-expanded="panelVisible ? 'true' : 'false'"
        :aria-controls="panelId"
        :aria-activedescendant="activeDescendant"
        @focus="onFocus"
        @keydown="onKeydown"
      >
      <button v-if="draft" type="button" class="xfacets-search-bar__clear" :aria-label="labels.clear" @click="clearInput">×</button>
    </form>

    <div class="xfacets-search-bar__live" aria-live="polite" aria-atomic="true">{{ liveMessage }}</div>

    <SearchBarPanel
      :active-index="activeIndex"
      :correction="response?.correction || null"
      :currency="state.currency"
      :id="panelId"
      :label="labels.search"
      :labels="labels"
      :loading="loading"
      :locale="state.locale"
      :price-decimals="Number( state.price_decimals ?? 2 )"
      :product-options="productOptions"
      :query="normalizedQuery"
      :query-state="isQueryState"
      :recent-options="recentOptions"
      :see-all-option="seeAllOption"
      :term-options="termOptions"
      :taxonomy-groups="taxonomyGroups"
      :total="total"
      :visible="panelVisible"
      :zero-state="isZeroState"
      @activate="activeIndex = $event"
      @clear-recent="clearRecent"
      @select="activate"
    />
  </div>
</template>

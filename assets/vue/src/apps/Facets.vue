<template>
	<div class="xfacets-search-facets">
		<div class="filters-title">{{ $t( 'Filters' ) }}  </div>
		<p v-if="'hybrid' === store.search_mode && 'lexical' === store.facet_scope" class="xfacets-facet-scope">{{ $t( 'Filter counts describe keyword matches.' ) }}</p>

		<template v-for="facet in facets" >
			<component :is="map_facet_type_to_vue_comp( facet )"
			           :facet="facet"
			           :data-facet-id="facet.id"
			           v-if="show_facet(facet)"
			           :key="facet.slug"

			/>
		</template>
	</div>
</template>
<script setup>
// Root component of the frontend facets widget: renders every visible facet for this filter
// form (`form_id`), and wires up pagination/sorting for the (server-rendered)
// `.xfacets-search-results` results block next to it. Back/forward navigation belongs to the
// shared store (`restore_history_entry()`), once per page rather than once per form app.
import Events from '@/enums/events'
import { useSearchStore } from '@/stores/search-store'
import { SOURCES } from '@/facet-usage/classifier.js'
import { displayConditionAllows } from '@/facet-display.js'
import {computed, nextTick} from 'vue'
import { useFacetComponent } from '@/components/composable/useFacetComponent.js'

let $ = jQuery
const props = defineProps(['form_id'] )

const { map_facet_type_to_vue_comp } = useFacetComponent()

const store = useSearchStore()

// We use our variable, not the permalink page
let page = parseInt(xfacets_search_data.page)
store.page = page

/**
 * @returns {Array<Object>} This form's facets in the order the server rendered for this page
 *          (see `search-store.js`'s `get_ordered_facets` getter). The DOM follows it, so
 *          keyboard, focus and the mobile drawer use the same order.
 */
let facets = computed(function () {
	return store.get_ordered_facets( props.form_id )
})

/**
 * @param {Object} facet
 * @returns {boolean} Whether this facet should render — `show_when` decides visibility, then
 *          facets that have never had options on this page (except `search` facets, always
 *          shown) are skipped.
 *
 * `show_when` controls rendering only. Every facet is still applied to the query server-side, so
 * a `search_only` facet keeps pinning scope on an archive while invisible.
 *
 * The option check reads the store's `facet_was_ever_available` latch, not the live value count.
 * Reading the live count meant a facet emptied by the visitor's own selection unmounted itself
 * mid-interaction, and every filter below it jumped up the page — so the next click landed on
 * whatever had moved into place. A facet that has options once keeps its place until the next
 * page load; `FacetBody.vue` renders the empty notice while it has nothing to offer.
 */
let show_facet = function ( facet ) {
	if ( ! displayConditionAllows( facet ) ) {
		return false
	}
	if ( facet.type == 'search' ) {
		return true
	}

	return store.facet_was_ever_available( facet.slug )
}

nextTick(function() {
	$('.xfacets-search-results-wrapper').trigger( Events.RESULTS_MOUNTED )
	init_pagination_click()
	init_sorting()
})

/**
 * Intercept the classic WooCommerce ordering `<select>` (`.woocommerce-ordering .orderby`)
 * so changing it triggers an AJAX re-search via the store instead of a full page reload.
 */
function init_sorting(){
	const store = useSearchStore()
	$( '.woocommerce-ordering' ).on( 'submit', function(e) {
		e.preventDefault()
	});

	$('.xfacets-search-results').on('change', '.woocommerce-ordering .orderby',function(e){
		e.preventDefault()

		let order = this.value
		store.change_sorting( order )

		store.search_products( { source: SOURCES.SORT } );
	})
}
/**
 * Intercept clicks on the classic WooCommerce pagination links (`a.page-numbers`) within
 * `.xfacets-search-results`, so paging triggers an AJAX re-search via the store instead of a
 * full page reload. Reads the target page number from the link's `?paged=` or `/page/N/`
 * query/path segment.
 */
function init_pagination_click(){

	const store = useSearchStore()
	$('.xfacets-search-results').on('click', ' a.page-numbers',function(e){ // .woocommerce-pagination
		e.preventDefault()

		let page = 1
		let href = this.getAttribute( 'href' )
		let page_match = href.match(/paged=(\d*)/) ?? href.match(/page\/(\d*)/)
		if ( page_match && page_match[1] ) {
			page = page_match[1]
		}
		page = Number(page)
		if ( store.page == page ) {
			return;
		}
		if ( page > 0 && page <= store.pagination_pages ) {
			store.goto_page(page)

			store.search_products( { source: SOURCES.PAGE } );
		}
	})
}

</script>

import { createApp } from 'vue'
import { createPinia } from 'pinia'
import Facets from './Facets.vue'
import AppliedFilters from './AppliedFilters.vue'
import Events from '@/enums/events'
import i18n from '@/i18n.js'
import { useSearchStore } from '@/stores/search-store'

// Vite entry point (see `assets/vue/vite.config.js`) for the frontend facets/search UI.
// Mounts a `Facets` app on every `.xfacets-form-app` element and an `AppliedFilters` app on
// every `.xfacets-applied-filters-app` element found in the page, all sharing one Pinia
// instance/store (see search-store.js).
window.xfacets_search_data.events = Events

let pinia = createPinia()

let $ = jQuery
$('.xfacets-form-app').each( function () {
	let $wrapper = $(this)
	let dom_elem_state = $wrapper.data( 'state' )

	const facets_app = createApp(Facets, { form_id: dom_elem_state.form_id } )
	facets_app.config.devtools = true;

	facets_app.use(pinia)
	facets_app.use(i18n)

	const store = useSearchStore()
	store.facets = Object.assign({}, store.facets, dom_elem_state.facets )
	store.facet_orders = Object.assign( {}, store.facet_orders, { [ dom_elem_state.form_id ]: dom_elem_state.facet_order || [] } )

	facets_app.mount( $wrapper[0] )

	// Load facets from server
	/**
	 * Hydration handshake: the page bootstrap triggers it on `window` once the first-paint facet
	 * data has been printed, and every filter form app hydrates from that data.
	 *
	 * @xfacets-event xfacets_initial_load_data_from_server
	 * @xfacets-kind jquery-event
	 * @since Unknown
	 * @xfacets-stability internal
	 * @xfacets-source-since 1.0.0 a8611188
	 * @xfacets-limit Triggered from inline PHP output (`XFacets_Search_Page_Controller`) on document ready; triggering it again re-runs hydration.
	 */
	$(window).on( 'xfacets_initial_load_data_from_server', function(){
		store.initial_load_data_from_server()
	})
})

/**
 * (Re-)mount an `AppliedFilters` app on every `.xfacets-applied-filters-app` element.
 * Called once on load, then again after every search so newly-changed facet selections are
 * reflected (see the `$onAction` hook below).
 */
function init_applied_filters_app(){
	$('.xfacets-applied-filters-app').each( function () {
		let $wrapper = $(this)
		let dom_elem_state = $wrapper.data( 'state' )

		const applied_filters_app = createApp(AppliedFilters, { form_id: dom_elem_state.form_id } )
		applied_filters_app.config.devtools = true;

		applied_filters_app.use(pinia)
		applied_filters_app.use(i18n)


		applied_filters_app.mount( $wrapper[0] )
	})
}

init_applied_filters_app()


const store = useSearchStore()
// Re-render the applied-filters app after every search, so it reflects the latest selections.
store.$onAction(
	({
		name, // name of the action
		after, // hook after the action returns or resolves
	}) => {
		if ( ['search_products' ].includes( name ) ) {

			after((result) => {
				init_applied_filters_app()
			})
		}
	}
)



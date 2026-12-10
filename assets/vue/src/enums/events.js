// jQuery event names triggered on `window`/DOM elements by the search store (see
// `stores/search-store.js`), exposed on `window.xfacets_search_data.events` (see
// `apps/facets.js`) so non-Vue code (e.g. theme scripts) can hook into search lifecycle
// events without depending on the Vue/Pinia internals.
const Events = {
	/**
	 * Fired on every `.xfacets-search-facets` element after a filter form app hydrated its facets
	 * from the first-paint data.
	 *
	 * @xfacets-event xfacets-facets.facets-loaded
	 * @xfacets-kind jquery-event
	 * @since Unknown
	 * @xfacets-stability public
	 * @xfacets-source-since 1.0.0 230f2c6f
	 * @xfacets-limit Namespaced jQuery event with no arguments; `addEventListener` cannot receive it.
	 * @xfacets-limit Hydration runs once per filter form app, so a page with several forms fires it once per form on every element.
	 */
	FACETS_LOADED: 'xfacets-facets.facets-loaded',
	/**
	 * Intended to fire after the facets app mounted, for result-area integrations.
	 *
	 * @xfacets-event xfacets-facets.mounted
	 * @xfacets-kind jquery-event
	 * @since Unknown
	 * @xfacets-stability legacy
	 * @xfacets-source-since 1.0.0 230f2c6f
	 * @xfacets-limit Dead: `apps/Facets.vue` triggers it on `.xfacets-search-results-wrapper`, which no rendered element carries, so no listener ever receives it.
	 */
	RESULTS_MOUNTED: 'xfacets-facets.mounted',
	/**
	 * Fired on every `.xfacets-search-results` element when a product refinement request finished.
	 *
	 * @xfacets-event xfacets-facets.search-done
	 * @xfacets-kind jquery-event
	 * @since Unknown
	 * @xfacets-stability public
	 * @xfacets-source-since 1.0.0 230f2c6f
	 * @xfacets-limit Fires on failure as well as on success; there is no payload saying which, and none with count, page or sort.
	 * @xfacets-limit Fires after the grid HTML was replaced and before Vue re-renders the facets; a superseded response fires nothing.
	 * @xfacets-limit Namespaced jQuery event; `addEventListener` cannot receive it.
	 */
	SEARCH_DONE: 'xfacets-facets.search-done'
}
export default Events
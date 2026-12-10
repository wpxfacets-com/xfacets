import { defineStore } from 'pinia'
import { nextTick } from 'vue'
import api from '../api.js'
import Events from '../enums/events.js'
import { createPageTracker, SOURCES } from '../facet-usage/classifier.js'
import { PublicEvents, captureRequest, dispatchToResults, resultsUpdatedDetail, searchFailedDetail } from '../public-events.js'
import { orderFacets } from '../facet-order.js'
import { displayConditionAllows } from '../facet-display.js'
import { captureSearchContext, submittedSearchState } from '../submitted-search.js'
let $ = jQuery

// What the server renders for a URL without `{prefix}sort` / `{prefix}page` (see
// `print_search_data_json()` and `xfacets_get_requested_page()`).
const DEFAULT_SORT = 'relevance'
const DEFAULT_PAGE = 1

// Per-page request IDs and bootstrap cancellation. Acceptance is per store (`search_request`),
// so an independent Pinia instance cannot cancel this store's in-flight response.
let latest_request = 0

// Facet-usage tracker for this page, created at hydration (see `facet-usage/classifier.js`).
// Inert unless the server bootstrapped an eligible context and the visitor consented.
let facet_usage = null

// Whether this page's single `popstate` listener is bound. Every form app hydrates the same store,
// and one history entry must restore it once, not once per app.
let history_listener_bound = false

// Whether the page-load `xfacets:results-updated` was scheduled. Every form app hydrates the same
// store; the page gets at most one such notification.
let bootstrap_notification_scheduled = false

/**
 * Queue the page-load `xfacets:results-updated` (requestId 0, source `hydration`) for after the
 * first Vue render.
 *
 * Only while no search has started on this page: a hydration follow-up search, or any newer one,
 * supplies the first update instead, so a search starting before the queued notification
 * dispatches cancels it.
 *
 * @param {Object} store
 * @returns {void}
 */
function schedule_bootstrap_notification( store ) {
	if ( bootstrap_notification_scheduled || 0 !== latest_request || null === store.count ) {
		return
	}
	bootstrap_notification_scheduled = true

	const detail = resultsUpdatedDetail(
		captureRequest( { requestId: 0, source: SOURCES.HYDRATION, page: store.page, limit: store.limit, sort: store.sort } ),
		xfacets_search_data.count
	)
	nextTick().then( () => {
		if ( 0 === latest_request ) {
			dispatchToResults( PublicEvents.RESULTS_UPDATED, detail )
		}
	} )
}

/**
 * Dispatch the public native event for a finished search: `xfacets:search-failed` at once,
 * or `xfacets:results-updated` after Vue flushed the facet updates. Neither fires for a
 * search a newer one superseded, also while waiting for that flush. The detail is built
 * now, from the request captured when the search started and the accepted response.
 *
 * The inactive submitted-search bridge suppresses the native success notification for hybrid
 * results: contract 1 cannot describe an unknown catalogue count. Its legacy jQuery SEARCH_DONE
 * signal still fires after replacement. No new public event shape is introduced here.
 *
 * @param {Object} request From `captureRequest()`.
 * @param {Object} res API wrapper result.
 * @param {boolean} replaced Whether the grid HTML was replaced.
 * @param {Function} current Whether this store still owns the accepted request/context.
 * @returns {void}
 */
function notify_search_result( request, res, replaced, current ) {
	if ( ! current() ) {
		return
	}

	if ( ! res.success || ! replaced ) {
		dispatchToResults(
			PublicEvents.SEARCH_FAILED,
			res.success ? searchFailedDetail( request, 'request_failed', 0 ) : searchFailedDetail( request, res.data.error_code, res.data.retry_after )
		)
		return
	}

	// Contract 1 requires an exact product count. A hybrid window cannot supply it.
	if ( null === res.data.count ) {
		return
	}

	const detail = resultsUpdatedDetail( request, res.data.count )
	nextTick().then( () => {
		if ( current() ) {
			dispatchToResults( PublicEvents.RESULTS_UPDATED, detail )
		}
	} )
}

/**
 * The current history entry's state with this app's `href` added.
 *
 * Other scripts keep their own keys in `history.state` (the WordPress Interactivity router reloads
 * the page on an entry that lacks its id), so this copies them rather than replacing the object.
 *
 * @param {string} href
 * @returns {Object}
 */
function history_state_with_href( href ) {
	const state = history.state
	const base = state && 'object' === typeof state && ! Array.isArray( state ) ? state : {}

	return { ...base, href }
}

/**
 * Parse one facet URL parameter the way `update_browser_url()` wrote it.
 *
 * @param {?string} value
 * @returns {?Array<string>} `null` when the URL does not set it; an empty value counts as unset,
 *          as it does for the server.
 */
function values_from_url( value ) {
	if ( null === value || '' === value ) {
		return null
	}
	try {
		value = decodeURIComponent( value )
	} catch ( error ) {
		// Already decoded by URLSearchParams; a literal `%` is part of the value.
	}

	return value.split( ',' )
}

/**
 * The requested page, read like `xfacets_get_requested_page()`: `{prefix}page`, then the
 * `{prefix}paged` of server-rendered pagination links.
 *
 * @param {URLSearchParams} params
 * @param {string} prefix
 * @returns {number}
 */
function page_from_url( params, prefix ) {
	for ( const key of [ prefix + 'page', prefix + 'paged' ] ) {
		const page = parseInt( params.get( key ), 10 )
		if ( page > 0 ) {
			return page
		}
	}

	return DEFAULT_PAGE
}

/**
 * @param {Object} selection Facet or page-context entry.
 * @returns {{selected_values: Array, selected_values_excluded: Array}} Copies, so the page context
 *          is never mutated through a facet.
 */
function copy_selection( selection ) {
	return {
		selected_values: [ ...( selection?.selected_values || [] ) ],
		selected_values_excluded: [ ...( selection?.selected_values_excluded || [] ) ],
	}
}

/**
 * Pinia store backing the frontend facets/search UI: holds the current sort/page/limit and
 * every facet's values/selections, and drives product search via the
 * `GET /xfacets/v1/search/products` REST route (see `@/api`).
 *
 * Intentionally a single global store (id `'search'`), not one per `.xfacets-form-app`/
 * `.xfacets-applied-filters-app` widget: several facet widgets can be placed in different
 * positions on a page (e.g. a sidebar panel and a top bar), each mounted as its own Vue app
 * (see `apps/facets.js`) and tagged with a `form_id` only so `get_facets()` can filter which
 * facets each widget renders. They all belong to the same logical filter/search — changing a
 * facet in any widget re-runs `search_products()` with every selected facet across all
 * widgets, against one shared product query/result set. A per-form_id store would break this:
 * it's not a bug, it's the intended one-search-many-widgets model.
 */
export const useSearchStore = defineStore( 'search', {
	id: 'search',
	state: () => (
		{
			sort: xfacets_search_data.sort || DEFAULT_SORT,
			limit: parseInt( xfacets_search_data.limit ),
			page: parseInt( xfacets_search_data.page ),
			count: 0,
			offset: 0,
			// Optional submitted-search state belongs to this shared store, never a widget.
			search_mode: null,
			search_window: null,
			facet_scope: null,
			search_context: null,
			search_metadata: false,
			search_request: 0,
			// form_id: 0,
			facets: {},
			// Form ID => facet IDs in the order the server rendered for this page (XFT-144). Set
			// once at mount and never changed by a refinement, so controls do not move.
			facet_orders: {},
			// Facet slug => true once that facet has had at least one option since this page
			// loaded. Written only by `refresh_facet_availability()`, never cleared.
			facets_ever_available: {},
			// Facet slug => the server-rendered selection of a facet this page does not render
			// (`hidden`, or `search_only` outside search mode). That selection is the page's own
			// context, such as a hidden category pin that the clean URL does not carry, so it is
			// restored whenever a URL leaves the facet unset. Rendered facets are visitor filters
			// and have no entry, even when the entry URL selected them. Captured at hydration.
			page_context: {},
			/*facets: {
			  product_tag: {
				values: [],
				selected_values: [],
				selected_values_excluded: [],
			  },
			},*/
		}
	),
	getters: {
		/** Candidate pages are separate from the exact catalogue count used by v1. */
		pagination_pages: ( state ) => state.search_window
			? Math.ceil( state.search_window.available / state.limit )
			: ( null === state.count ? 0 : Math.ceil( state.count / state.limit ) ),
		/**
		 * @param {Object} state
		 * @returns {function(number): Object} A function taking a `form_id`, returning
		 *          only the facets belonging to that filter form.
		 */
		get_facets: ( state ) => {
			return ( form_id ) => {
				let facets = Object.entries( state.facets ).filter( ( [key, i] ) => {
					return i.form_id == form_id
				} )

				facets = Object.fromEntries( facets )
				return facets
			}
		},

		/**
		 * @param {Object} state
		 * @returns {function(number): Array<Object>} This form's facets in the server-rendered
		 *          order (`facet_orders`), never in object-key order.
		 */
		get_ordered_facets: ( state ) => {
			return ( form_id ) => {
				const facets = Object.fromEntries( Object.entries( state.facets ).filter( ( [ key, facet ] ) => facet.form_id == form_id ) )
				return orderFacets( facets, state.facet_orders[ form_id ] )
			}
		},

		/**
		 * Whether a facet has anything to offer under the currently applied selection.
		 *
		 * One definition for every caller: `Facets.vue` decides whether to render the facet at
		 * all, `FacetBody.vue` decides whether to render its widget or the empty notice. These
		 * two used to answer the question separately, which is how a facet could render as a
		 * titled empty box.
		 *
		 * @param {Object} state
		 * @returns {function(string): boolean}
		 */
		facet_has_options: ( state ) => {
			return ( slug ) => {
				const facet = state.facets[slug]

				if ( ! facet ) {
					return false
				}

				// A search facet takes free text, so it is usable with no aggregations at all.
				if ( 'search' == facet.type ) {
					return true
				}

				// A range facet carries [ min, max ]. An absent pair means the aggregation has not
				// arrived yet; a 0..0 pair means nothing in this context has a value to slide over.
				if ( 'range' == facet.type ) {
					if ( ! facet.values || facet.values.length < 2 ) {
						return false
					}

					return ! ( facet.values[0] == 0 && facet.values[1] == 0 )
				}

				return !! ( facet.values && facet.values.length )
			}
		},

		/**
		 * Whether a facet has had options at any point since this page loaded.
		 *
		 * Rendering latches on this rather than on the live option count. A facet that empties
		 * out under the visitor's own selection keeps its place in the sidebar instead of
		 * removing itself and reflowing every filter below it mid-click, which moves the row the
		 * visitor was about to click next.
		 *
		 * The latch resets only on a real page load — that is also what recovers a deep link
		 * that already carried filters: a facet empty under those filters stays hidden, and
		 * appears as soon as dropping a filter gives it options.
		 *
		 * @param {Object} state
		 * @returns {function(string): boolean}
		 */
		facet_was_ever_available: ( state ) => {
			return ( slug ) => !! state.facets_ever_available[slug]
		},

		/**
		 * How many rendered facets of a form carry a visitor filter: a selection that actually
		 * narrows (a range at its full extent does not), or an exclusion. Facets the page does not
		 * render are page context and never count. Decides whether "Clear all" is offered.
		 *
		 * @param {Object} state
		 * @returns {function(number|string): number}
		 */
		visitor_filter_count: ( state ) => {
			return ( form_id ) => Object.values( state.facets ).filter( ( facet ) => {
				if ( facet.form_id != form_id || ! displayConditionAllows( facet ) ) {
					return false
				}
				if ( facet.selected_values_excluded?.length ) {
					return true
				}
				if ( ! facet.selected_values?.length || ! facet.selected_values[0] ) {
					return false
				}

				return ! ( 'range' == facet.type && facet.selected_values[0] == facet.values?.[0] && facet.selected_values[1] == facet.values?.[1] )
			} ).length
		},
	},
	actions: {
		/**
		 * Discard an incompatible ranking without automatically requesting another one.
		 *
		 * @param {boolean} update_url Whether to reflect the reset page in browser history.
		 * @returns {void}
		 */
		reset_submitted_search( update_url = true ) {
			this.search_mode = null
			this.search_window = null
			this.facet_scope = null
			this.search_context = null
			this.search_metadata = false
			this.count = null
			this.page = 1
			this.offset = 0
			$( '.xfacets-search-results' ).html( '' )
			if ( update_url ) this.update_browser_url()
		},
		/**
		 * @param {string} facet Facet slug/key.
		 * @param {Array} selected_values
		 */
		set_facet_selected_value( facet, selected_values ) {
			if ( !this.facets[facet] ) {
				return;
			}
			this.facets[facet].selected_values = selected_values
			this.page = 1
		},
		/**
		 * @param {string} facet Facet slug/key.
		 * @param {Array} selected_values
		 */
		set_facet_selected_value_excluded( facet, selected_values ) {
			this.facets[facet].selected_values_excluded = selected_values
			this.page = 1
		},
		/**
		 * @param {string} facet Facet slug/key.
		 * @param {*} value
		 */
		add_facet_value( facet, value ) {
			this.facets[facet].selected_values.push( value )
			this.page = 1
		},
		/**
		 * @param {string} facet Facet slug/key.
		 * @param {*} value
		 */
		remove_facet_value( facet, value, exclude = false ) {
			let index = this.facets[facet].selected_values.indexOf( value )
			if ( index > - 1 ) {
				this.facets[facet].selected_values.splice( index, 1 )
				this.page = 1
			}
		},
		/**
		 * @param {string} facet Facet slug/key.
		 * @param {*} value
		 */
		add_excluded_facet_value( facet, value ) {
			this.facets[facet].selected_values_excluded.push( value )
			this.page = 1
		},
		/**
		 * @param {string} facet Facet slug/key.
		 * @param {*} value
		 */
		remove_excluded_facet_value( facet, value, exclude = false ) {
			let index = this.facets[facet].selected_values_excluded.indexOf( value )
			if ( index > - 1 ) {
				this.facets[facet].selected_values_excluded.splice( index, 1 )
				this.page = 1
			}
		},

		/**
		 * @param {string} sort
		 */
		change_sorting( sort ) {
			if ( this.sort == sort ) {
				return
			}
			this.sort = sort
			this.page = 1
		},

		/**
		 * @param {number|string} page
		 */
		goto_page( page ) {
			if ( this.page == page ) {
				return;
			}
			this.page = parseInt( page )
		},

		/**
		 * Latch every facet that currently has options as available.
		 *
		 * Monotonic on purpose: it never marks a facet unavailable again. Call it after every
		 * merge of server-provided aggregations into the store.
		 */
		refresh_facet_availability() {
			for ( let slug of Object.keys( this.facets ) ) {
				if ( this.facets_ever_available[slug] ) {
					continue
				}
				if ( this.facet_has_options( slug ) ) {
					this.facets_ever_available[slug] = true
				}
			}
		},

		/**
		 * Push the current sort/page/facet selections into the browser's URL (query params
		 * prefixed with `xfacets_search_data.facets_prefix`), so the search state is
		 * bookmarkable/shareable and survives a reload.
		 */
		update_browser_url() {
			let prefix = xfacets_search_data.facets_prefix;

			const url = new URL( window.location );
			// Add pagination to the URL hash
			url.searchParams.set( prefix + "page", this.page );

			// Add sorting to the URL hash
			if ( this.sort && 'default' !== this.sort ) {
				url.searchParams.set( prefix + 'sort', this.sort )
			} else {
				url.searchParams.delete( prefix + 'sort' )
			}

			// Facet URL variables
			for ( let [key, facet] of Object.entries( this.facets ) ) {

				if ( !facet.selected_values.length ) {
					url.searchParams.delete( prefix + facet.slug )
				} else {
					url.searchParams.set( prefix + facet.slug, facet.selected_values )

				}

				if ( !facet.selected_values_excluded.length ) {
					url.searchParams.delete( prefix + facet.slug + '_excluded' )
				} else {
					url.searchParams.set( prefix + facet.slug + '_excluded', facet.selected_values_excluded )

				}
			}

			// If the new url is different,
			// we update history, and set the new location href to the url state
			if ( url.href != window.location.href ) {
				history.pushState( history_state_with_href( url.href ), "", url );
			}

		},

		/**
		 * Hydrate the store from `xfacets_search_data.initial_facets`, the aggregations the server
		 * already computed for the page it rendered.
		 *
		 * That payload covers every facet of the form(s) the page rendered — it was called
		 * `url_facets`, which read as "only the facets the URL filters on" and is not what it
		 * contains. A facet still missing from it belongs to a form this page did not render, and
		 * only that case costs the follow-up AJAX search below.
		 */
		initial_load_data_from_server() {
			// A repeated widget handshake must not replace an accepted controlled result with
			// the page's older bootstrap count/selections. Ordinary v1 hydration is unchanged.
			if ( this.search_metadata && this.search_request > 0 ) return
			let submitted = null
			if ( Object.hasOwn( xfacets_search_data, 'search' ) ) {
				// Reuse the REST validator, including explicit lexical facet scope for hybrid bootstrap.
				submitted = submittedSearchState( {
					facets: xfacets_search_data.initial_facets,
					html: '',
					count: xfacets_search_data.count,
					offset: xfacets_search_data.offset,
					search: xfacets_search_data.search,
					facet_scope: xfacets_search_data.facet_scope,
				}, captureSearchContext( this ) )
				if ( ! submitted ) {
					this.reset_submitted_search( false )
					return
				}
			}
			if ( ! this.search_metadata ) this.count = xfacets_search_data.count
			// this.offset = xfacets_search_data.offset

			let has_unhydrated_facets = false
			for ( let [key, facet] of Object.entries( this.facets ) ) {
				if ( !xfacets_search_data.initial_facets[facet.slug] ) {
					if ( 'hybrid' === submitted?.mode ) {
						this.facets[facet.slug].values = []
						delete this.facets_ever_available[facet.slug]
					}
					has_unhydrated_facets = true
					continue;
				}
				this.facets[facet.slug].selected_values = xfacets_search_data.initial_facets[facet.slug].selected_values
				this.facets[facet.slug].selected_values_excluded = xfacets_search_data.initial_facets[facet.slug].selected_values_excluded
				this.facets[facet.slug].values = xfacets_search_data.initial_facets[facet.slug].values

				// First capture wins: every form app runs this hydration on the same store.
				if ( ! displayConditionAllows( facet ) && ! ( facet.slug in this.page_context ) ) {
					this.page_context[facet.slug] = copy_selection( xfacets_search_data.initial_facets[facet.slug] )
				}
			}

			if ( submitted ) {
				this.search_mode = submitted.mode
				this.search_window = submitted.window
				this.facet_scope = submitted.facet_scope
				this.search_metadata = true
				this.search_context = captureSearchContext( this ).key
				this.offset = xfacets_search_data.offset
			}
			this.refresh_facet_availability()

			jQuery( '.xfacets-search-facets' ).trigger( Events.FACETS_LOADED )

			// set the URL in history
			const url = new URL( window.location );
			history.replaceState( history_state_with_href( url.href ), "", url );
			this.listen_to_history()

			// An eligible visit counts once the app has hydrated, whether or not a facet is used.
			// Several form apps on one page each hydrate; the session counts the visit once.
			facet_usage = facet_usage || createPageTracker( window )
			facet_usage.hydrated()

			// Get facets aggs values for all facets
			if ( has_unhydrated_facets && 'hybrid' !== submitted?.mode ) {
				this.search_products( { source: SOURCES.HYDRATION } )
			} else {
				schedule_bootstrap_notification( this )
			}
		},

		/**
		 * Bind the page's one `popstate` listener (see `restore_history_entry()`).
		 *
		 * Bound at hydration, after the page context exists, and only once however many form
		 * apps hydrate.
		 */
		listen_to_history() {
			if ( history_listener_bound ) {
				return
			}
			history_listener_bound = true
			window.addEventListener( 'popstate', () => this.restore_history_entry( window.location.href ) )
		},

		/**
		 * Restore the state a history entry's URL describes and re-run the search, without
		 * adding a history entry.
		 *
		 * A facet the URL sets takes that value. A facet it leaves unset takes the page context
		 * when it has one, so returning to the clean entry URL keeps a hidden category pin, and is
		 * cleared otherwise, so a visitor filter removed in that entry stays removed. An absent
		 * page or sort takes the server's default for a URL without it.
		 *
		 * The location is read rather than the entry's `state.href`: another script may have
		 * rewritten the URL while keeping the state object.
		 *
		 * @param {string} href The history entry's URL.
		 * @returns {Promise<void>}
		 */
		restore_history_entry( href ) {
			const prefix = xfacets_search_data.facets_prefix
			const params = new URL( href ).searchParams

			for ( const facet of Object.values( this.facets ) ) {
				const fallback = copy_selection( this.page_context[facet.slug] )
				facet.selected_values = values_from_url( params.get( prefix + facet.slug ) ) ?? fallback.selected_values
				facet.selected_values_excluded = values_from_url( params.get( prefix + facet.slug + '_excluded' ) ) ?? fallback.selected_values_excluded
			}

			this.sort = params.get( prefix + 'sort' ) || DEFAULT_SORT
			this.page = page_from_url( params, prefix )

			return this.search_products( { update_url: false, source: SOURCES.POPSTATE } )
		},

		/**
		 * Clear every visitor filter of one form — selections and exclusions of each rendered
		 * facet — then re-run the search.
		 *
		 * Facets the page does not render keep both on purpose: a `hidden` or
		 * `search_only` facet is usually what pins the page's scope, and clearing it here would let
		 * the visitor escape the category they are browsing through a button that only claims to
		 * clear filters. A `search_only` facet rendered in search mode is a visitor filter.
		 *
		 * The global `xfacets_q` query and the sort are untouched — the query is not a filter, and
		 * it is cleared from the search bar's own control.
		 *
		 * @param {number|string} form_id
		 * @returns {Promise<void>}
		 */
		clear_all_filters( form_id ) {
			for ( const facet of Object.values( this.get_facets( form_id ) ) ) {
				if ( displayConditionAllows( facet ) ) {
					this.set_facet_selected_value( facet.slug, [] )
					this.set_facet_selected_value_excluded( facet.slug, [] )
				}
			}

			return this.search_products( { source: SOURCES.CLEAR_ALL } )
		},

		/**
		 * Run a product search via the AJAX client, merge the response's facet aggregations
		 * back into the store, and swap in the returned results HTML
		 * (`.xfacets-search-results`) — the server renders the results markup, this only
		 * replaces the DOM fragment.
		 *
		 * Every call gets a monotonically increasing sequence number. Only the latest call's
		 * response is applied; an older response arriving later is superseded and ignored, so it
		 * can no longer overwrite a newer selection.
		 *
		 * @param {Object} [args]
		 * @param {boolean} [args.update_url=true] Whether to also push the new state to the
		 *        browser URL (see `update_browser_url`).
		 * @param {string} [args.source='programmatic'] Why this search runs, one of `SOURCES`.
		 *        Only a component's own user event passes `manual`; anything else never counts as
		 *        facet usage.
		 * @param {?string} [args.facet=null] Slug of the facet a `manual` commit changed.
		 */
		async search_products( {update_url = true, source = SOURCES.PROGRAMMATIC, facet = null} = {} ) {
			const seq = ++latest_request
			this.search_request = seq
			// Query Debugger bridge: present only on an enabled administrator page.
			window.xfacets_debugger?.searchStarted?.( seq )
			const facet_id = facet && this.facets[facet] ? Number( this.facets[facet].id ) : null
			if ( facet_usage ) {
				facet_usage.commit( seq, source, facet_id )
			}

			XKIT_Utils.blockUI( jQuery( '.xfacets-search-results' ) )

			if ( update_url ) {
				this.update_browser_url()
			}

			let submitted = captureSearchContext( this )
			if ( this.search_metadata && this.search_context !== submitted.key ) {
				this.reset_submitted_search( update_url )
				submitted = captureSearchContext( this )
			}
			// Resetting a changed context can change the requested page before dispatch.
			const public_request = captureRequest( { requestId: seq, source, sort: submitted.sort, limit: submitted.limit, page: submitted.page } )
			let res = await api.search_products( submitted )

			if ( seq !== this.search_request ) {
				return
			}
			const current = captureSearchContext( this )
			if ( submitted.key !== current.key || submitted.page !== current.page ) {
				if ( this.search_metadata && this.search_context !== current.key ) this.reset_submitted_search( update_url )
				facet_usage?.response( seq, false, null )
				$( '.xfacets-search-results' ).unblock()
				return
			}

			let state = null
			let results_html
			if ( res.success ) {
				state = submittedSearchState( res.data, submitted, this.search_metadata )
				const later_page = submitted.page > 1
				// Server-rendered pages begin in the ordinary lexical mode.
				const changed_mode = state && state.mode !== ( this.search_mode || 'lexical' )
				const changed_window = state?.mode === 'hybrid' && this.search_window
					&& state.window.available !== this.search_window.available
				if ( state && later_page && ( ( changed_mode && ( this.search_metadata || state.metadata ) ) || changed_window ) ) {
					this.reset_submitted_search( update_url )
					state = null
				}
				if ( state ) {
					results_html = $( '<div>' + res.data.html + '</div>' ).find( '.xfacets-search-results' ).html()
					// A controlled mode can only change with an actual replacement grid.
					if ( ( state.metadata || this.search_metadata ) && 'string' !== typeof results_html ) state = null
				}
				if ( ! state ) {
					res = { success: false, data: { error_code: 'request_failed', error_message: xkit_params.ajax_failed, retry_after: 0 } }
				}
			}
			if ( facet_usage ) {
				facet_usage.response( seq, !! res.success, res.success ? ( res.data.facet_usage_context ?? null ) : null )
			}

			let replaced = false
			if ( !res.success ) {
				XKIT_Utils.toast( { message: res.data.error_message, type: 'error' }  )
			} else {
				// Hybrid facets are accepted only with the validator's explicit lexical scope.
				for ( let [key, facet] of Object.entries( this.facets ) ) {
					if ( res.data.facets[facet.slug] ) {
						this.facets[facet.slug].values = res.data.facets[facet.slug].values
						this.facets[facet.slug].selected_values = res.data.facets[facet.slug].selected_values
						this.facets[facet.slug].selected_values_excluded = res.data.facets[facet.slug].selected_values_excluded
					} else if ( 'hybrid' === state.mode ) {
						// Missing keyword aggregations are unknown, never stale exact counts.
						this.facets[facet.slug].values = []
						delete this.facets_ever_available[facet.slug]
					}
				}

				this.refresh_facet_availability()

				this.count = res.data.count
				this.offset = res.data.offset
				this.search_mode = state.mode
				this.search_window = state.window
				this.facet_scope = state.facet_scope
				this.search_context = submitted.key
				this.search_metadata = state.metadata

				// jQuery's `html( undefined )` reads instead of writing: without a fragment the grid stays.
				replaced = 'string' === typeof results_html
				$( '.xfacets-search-results' ).html( results_html )
			}

			const accepted = captureSearchContext( this )
			window.xfacets_debugger?.searchSettled?.( seq, {
				ok: !! res.success,
				replaced,
				receipt: res.data?.debugger ?? null,
				code: res.success ? null : ( res.data?.error_code ?? null ),
			} )

			$( '.xfacets-search-results' ).unblock();

			$( '.xfacets-search-results' ).trigger( Events.SEARCH_DONE )

			notify_search_result( public_request, res, replaced, () => {
				const current = captureSearchContext( this )
				return seq === this.search_request && accepted.key === current.key && accepted.page === current.page
			} )
		}
	},
} )

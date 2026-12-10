// One category's facet order in the filter form editor (XFT-144, XFT-165). Works on every plan
// and with facet-usage collection off: it reads and writes only the order store, through
// XFacets_Facet_Order_Manager. Positions are those of the facets shoppers see in the category;
// the server says which facets have no values there. The shared form order is never written here.
import { computed, ref } from 'vue'
import { postAction } from '@/api/admin-api'
import { useCategoryPicker } from '@/composables/useCategoryPicker'
import { orderErrorTitle } from '@/apps/admin/elastic-server/facet-usage-report'
import { inLanguage } from '@/apps/admin/category-order'
import { replaceUrlParams } from '@/apps/admin/url-state'

const MESSAGES = {
	reorder: 'The order is saved for this category.',
	pin: 'The facet is pinned for this category.',
	unpin: 'The facet is unpinned for this category.',
	move: 'The facet was moved for this category.',
	restore: 'The configured order is restored for this category.',
}

/**
 * The editor root provides the bootstrap config to its descendants and cannot inject it itself,
 * so it is passed in.
 *
 * @param {Object}   config Bootstrap config of the editor (`category_order`, nonces).
 * @param {Function} t      Translation lookup.
 * @param {Function} formId Returns the saved form's ID, or 0.
 */
export function useCategoryOrder( config, t, formId ) {
	const request = { ajax_url: config.ajax_url, nonce: config.order_nonce }
	const settings = config.category_order
	// The catalogue language the admin works in; '' offers the categories of every language.
	const language = settings.admin_language
	const picker = useCategoryPicker( request, () => language )

	// The selected category, or null for the shared form order ("All categories").
	const scope = ref( null )
	const state = ref( null )
	const overrides = ref( [] )
	const busy = ref( '' )
	const loading = ref( false )
	const notice = ref( null )
	// Only the latest state read may update the list.
	let sequence = 0
	let started = false

	// This form's categories with their own order, in the editor's language.
	const formOverrides = computed( () => overrides.value.filter( ( item ) => item.form_id === formId() && inLanguage( item, language ) ) )

	function fields() {
		return { lang: scope.value.lang, form_id: formId(), category_id: scope.value.category_id }
	}

	function remember() {
		replaceUrlParams( { [ settings.url_key ]: scope.value ? scope.value.category_id : null } )
	}

	/** Read the category's stored order. A category that cannot be read is closed, with a notice. */
	async function loadState() {
		if ( ! scope.value ) return
		const current = ++sequence
		loading.value = true
		try {
			const data = await postAction( request, 'xfacets_facet_order_state', { ...fields(), version: 0 } )
			if ( current !== sequence ) return
			state.value = data.order
		} catch ( failure ) {
			if ( current !== sequence ) return
			scope.value = null
			state.value = null
			remember()
			notice.value = { type: 'error', text: 'xfacets_facet_order_unscopable_form' === failure?.data?.code
				? 'This form cannot have a per-category order: it needs exactly one category facet that is hidden or shown only in search results.'
				: 'The category order could not be loaded.' }
		} finally {
			if ( current === sequence ) loading.value = false
		}
	}

	async function loadOverrides() {
		try {
			overrides.value = ( await postAction( request, 'xfacets_facet_order_list', { page: 1 } ) ).items
		} catch ( failure ) {
			overrides.value = []
		}
	}

	/** Show a category's order, or the shared order for null. Never during a write. */
	function open( item ) {
		if ( busy.value ) return
		sequence++
		loading.value = false
		notice.value = null
		state.value = null
		scope.value = item && inLanguage( item, language ) ? { lang: item.lang, category_id: item.category_id, category: item.category } : null
		remember()
		loadState()
	}

	/**
	 * Change the selected category's order. The list then shows what the server stored; after a
	 * refused or failed write it is read again, so it never shows an order that was not saved.
	 */
	async function run( action, extra = {}, confirmation = '' ) {
		if ( ! scope.value || ! state.value || busy.value ) return
		if ( confirmation && ! window.confirm( t( confirmation ) ) ) return
		busy.value = action
		notice.value = null
		try {
			const data = await postAction( request, `xfacets_facet_order_${ action }`, { ...fields(), version: state.value.version, ...extra } )
			state.value = data.order
			notice.value = { type: 'success', text: MESSAGES[ action ] }
		} catch ( failure ) {
			const text = orderErrorTitle( failure )
			await loadState()
			notice.value = { type: 'error', text }
		} finally {
			busy.value = ''
		}
		loadOverrides()
	}

	/** Start for a saved form: the picker, the overrides, and the category the page URL names. */
	function start() {
		if ( started || ! formId() ) return
		started = true
		picker.load( 1 )
		loadOverrides()
		if ( settings.selection ) open( settings.selection )
		else if ( settings.rejected ) {
			remember()
			notice.value = { type: 'info', text: 'The category in the link is not available in this language. The shared order is shown.' }
		}
	}

	return { language, picker, scope, state, busy, loading, notice, formOverrides, open, run, start, refresh: loadState, refreshOverrides: loadOverrides }
}

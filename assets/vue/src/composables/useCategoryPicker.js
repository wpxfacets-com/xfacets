// The bounded category picker (`xfacets_facet_order_categories`): product categories by name,
// twenty per page, optionally of one catalogue language. Shared by the filter form editor and
// the Popular Facets report, so neither fetches every category for a dropdown.
import { ref } from 'vue'
import { postAction } from '@/api/admin-api'

/**
 * @param {Object}   request  `{ ajax_url, nonce }` of the order endpoints.
 * @param {Function} language Returns the catalogue language to list, or '' for every language.
 */
export function useCategoryPicker( request, language ) {
	const categories = ref( null )
	const failed = ref( false )
	// More categories than one page: the screen then offers a search field.
	const many = ref( false )
	const search = ref( '' )
	// Only the latest request may update the list.
	let sequence = 0

	/** Load one page; later pages extend the list. */
	async function load( page = 1 ) {
		const current = ++sequence
		failed.value = false
		try {
			const data = await postAction( request, 'xfacets_facet_order_categories', { search: search.value, page, lang: language() } )
			if ( current !== sequence ) return
			categories.value = 1 === page ? data : { ...data, items: [ ...( categories.value?.items || [] ), ...data.items ] }
			if ( 1 === page && '' === search.value ) many.value = data.more
		} catch ( error ) {
			if ( current === sequence ) failed.value = true
		}
	}

	/** Forget the list, for another language. */
	function reset() {
		sequence++
		search.value = ''
		categories.value = null
		many.value = false
	}

	return { categories, failed, many, search, load, reset, more: () => load( ( categories.value?.page || 0 ) + 1 ) }
}

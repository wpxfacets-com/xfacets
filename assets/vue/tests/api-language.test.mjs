import assert from 'node:assert/strict'
import test from 'node:test'
import api from '../src/api.js'

test( 'facet requests retain the storefront language for Polylang REST routing', async () => {
	const requestedUrls = []
	globalThis.window = { location: { search: '' } }
	globalThis.xkit_params = { search_url: 'https://example.test/wp-json/xfacets/v1/search/products' }
	globalThis.fetch = async ( url ) => {
		requestedUrls.push( new URL( url ) )
		return { ok: true, json: async () => ( {} ) }
	}

	for ( const language of [ 'en', 'de', 'pt_br' ] ) {
		globalThis.xfacets_search_data = { facets_prefix: 'f_', rest_language: language }
		await api.search_products( {
			facets: { brand: { selected_values: [ 'apple' ], selected_values_excluded: [] } },
			sort: 'relevance',
			limit: 24,
			page: 1,
		} )
	}

	assert.deepEqual( requestedUrls.map( ( url ) => url.searchParams.get( 'lang' ) ), [ 'en', 'de', 'pt_br' ] )
	assert.deepEqual( requestedUrls.map( ( url ) => url.searchParams.getAll( 'f_brand[]' ) ), [ [ 'apple' ], [ 'apple' ], [ 'apple' ] ] )
} )

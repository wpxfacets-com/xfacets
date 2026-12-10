// XFT-169 shared Search field editor rules: per-field matching modes, explicit payload and
// client validation that mirrors the server allowlist.
import test from 'node:test'
import assert from 'node:assert/strict'
import { fieldPayload, previewPath, supportedMatches, validateSearchFields } from './src/apps/admin/search-fields.js'

const ALL = [ 'text', 'exact', 'prefix' ]
const config = {
	field_sources: [
		{ value: 'post_content', matches: [ 'text' ] },
		{ value: 'meta_field', matches: ALL },
		{ value: 'taxonomy', matches: ALL },
	],
	field_source_values: {
		post_content: [
			{ value: 'post_title', es_path: 'post_title', matches: ALL },
			{ value: 'post_excerpt', es_path: 'post_excerpt', matches: [ 'text' ] },
			{ value: 'post_content', es_path: 'post_content', matches: [ 'text' ] },
		],
		taxonomy: [ { value: 'product_tag', es_path: 'post_tax.product_tag.name' } ],
		meta_field: [],
	},
	defaults: { min_weight: 0.1, max_weight: 100, max_fields: 20 },
}
const t = ( key ) => key
const row = ( source, value, match = 'text', weight = 2 ) => ( { source, source_value: value, weight, match } )

test( 'supported modes come from the value first, then the source, else Text only', () => {
	assert.deepEqual( supportedMatches( row( 'post_content', 'post_title' ), config ), ALL )
	assert.deepEqual( supportedMatches( row( 'post_content', 'post_content' ), config ), [ 'text' ] )
	assert.deepEqual( supportedMatches( row( 'meta_field', '_sku' ), config ), ALL )
	assert.deepEqual( supportedMatches( row( 'taxonomy', 'product_tag' ), config ), ALL )
	assert.deepEqual( supportedMatches( row( 'extension', 'x' ), config ), [ 'text' ] )
} )

test( 'validation rejects empty lists, bad weights, unsupported modes and duplicates', () => {
	assert.equal( validateSearchFields( [], config, t ), 'At least one search field is required.' )
	assert.equal( validateSearchFields( [ row( 'meta_field', '_sku', 'exact', 0 ) ], config, t ), 'Every weight must be between 0.1 and 100.' )
	assert.equal( validateSearchFields( [ row( 'meta_field', '_sku', 'exact', '' ) ], config, t ), 'Every weight must be between 0.1 and 100.' )
	assert.equal( validateSearchFields( [ row( 'post_content', 'post_content', 'exact' ) ], config, t ), 'Every field needs a matching mode it supports.' )
	assert.equal( validateSearchFields( [ row( 'meta_field', '_sku', 'wildcard' ) ], config, t ), 'Every field needs a matching mode it supports.' )
	assert.equal(
		validateSearchFields( [ row( 'meta_field', '_sku', 'exact' ), row( 'meta_field', '_sku', 'prefix' ) ], config, t ),
		'Each search field can be added only once.'
	)
	assert.equal( validateSearchFields( Array.from( { length: 21 }, ( _, i ) => row( 'meta_field', `k${ i }` ) ), config, t ), 'A maximum of 20 search fields is allowed.' )
	assert.equal( validateSearchFields( [ row( 'post_content', 'post_title', 'text', 5 ), row( 'meta_field', '_sku', 'exact', 6 ) ], config, t ), '' )
} )

test( 'payload carries exactly the four semantic keys and never a path', () => {
	const payload = fieldPayload( [ { ...row( 'meta_field', ' _sku ', 'exact', '6' ), es_path: 'meta._sku.value.sortable', _key: 'x' } ] )
	assert.deepEqual( payload, [ { source: 'meta_field', source_value: '_sku', weight: 6, match: 'exact' } ] )
} )

test( 'preview shows the keyword subfield for strict modes', () => {
	assert.equal( previewPath( row( 'meta_field', '_sku', 'exact' ), config ), 'meta._sku.value.sortable' )
	assert.equal( previewPath( row( 'meta_field', '_sku', 'text' ), config ), 'meta._sku.value' )
	assert.equal( previewPath( row( 'post_content', 'post_title', 'prefix' ), config ), 'post_title.sortable' )
	assert.equal( previewPath( row( 'taxonomy', 'product_tag', 'exact' ), config ), 'post_tax.product_tag.name.sortable' )
} )

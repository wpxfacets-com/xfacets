import test from 'node:test'
import assert from 'node:assert/strict'
import { taxonomyGroupErrors } from '../src/apps/admin/elastic-server/taxonomy-groups.js'
const config = { taxonomies: [ { name: 'product_cat' }, { name: 'product_brand' } ], taxonomy_facets: [ { id: 111, taxonomy: 'product_brand' } ] }
const group = { title: 'Brands', taxonomy: 'product_brand', limit: 3, destination: 'filtered', facet_id: 111 }
test( 'valid automatic group needs no manual term configuration', () => {
  assert.deepEqual( taxonomyGroupErrors( [ group ], config ), [ {} ] )
} )
test( 'invalid field values are attributed to the matching control', () => {
  const errors = taxonomyGroupErrors( [ { ...group, title: ' ', limit: 7, taxonomy: 'missing', facet_id: 0 } ], config )[0]
  assert.deepEqual( Object.keys( errors ).sort(), [ 'facet_id', 'limit', 'taxonomy', 'title' ] )
  assert.ok( taxonomyGroupErrors( [ { ...group, title: 'é'.repeat(81) } ], config )[0].title )
} )
test( 'taxonomy changes invalidate an incompatible facet mapping', () => {
  assert.ok( taxonomyGroupErrors( [ { ...group, taxonomy: 'product_cat' } ], config )[0].facet_id )
  assert.deepEqual( taxonomyGroupErrors( [ { ...group, taxonomy: 'product_cat', destination: 'archive', facet_id: 0 } ], config ), [ {} ] )
} )
test( 'invalid numeric input and stale mappings block a draft even when disabled', () => {
  for ( const limit of [ '', 0, 1.5, '3', NaN ] ) assert.ok( taxonomyGroupErrors( [ { ...group, limit, enabled: false } ], config )[0].limit )
  assert.ok( taxonomyGroupErrors( [ { ...group, facet_id: 999 } ], config )[0].facet_id )
} )

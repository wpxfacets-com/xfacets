// Shared by the editor and Save validation; no catalogue data is guessed in the browser.
export function taxonomyGroupErrors( groups, config, t = value => value ) {
  return groups.map( group => {
    const errors = {}
    const title = String( group.title || '' ).trim()
    if ( ! title || Array.from( title ).length > 80 ) errors.title = t( 'Give each group a heading of at most 80 characters.' )
    if ( ! ( config.taxonomies || [] ).some( tax => tax.name === group.taxonomy ) ) errors.taxonomy = t( 'Choose a public product taxonomy.' )
    if ( ! Number.isInteger( group.limit ) || group.limit < 1 || group.limit > 6 ) errors.limit = t( 'Choose a limit from 1 to 6.' )
    if ( ! [ 'archive', 'filtered' ].includes( group.destination ) ) errors.destination = t( 'Choose a destination.' )
    if ( group.destination === 'filtered' && ! ( config.taxonomy_facets || [] ).some( facet => facet.id === group.facet_id && facet.taxonomy === group.taxonomy ) ) errors.facet_id = t( 'Choose a matching published filter.' )
    return errors
  } )
}

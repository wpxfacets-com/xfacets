export function formatLabel( template, ...values ) {
  let sequential = 0
  return String( template || '' ).replace( /%(?:(\d+)\$)?[ds]/g, ( match, position ) => {
    const index = position ? Number( position ) - 1 : sequential++
    return values[ index ] ?? ''
  } )
}

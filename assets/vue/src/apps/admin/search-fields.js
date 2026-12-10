// Pure helpers shared by the Search Bar and Search facet field editors. The server repeats every
// rule (XFacets_Search_Config_Repository::canonicalize_fields()); these only give immediate
// feedback and build the exact payload. Messages are translation keys passed through `t`.

export const MATCH_TEXT = 'text'

/** Stable duplicate key: one row per source/value, whatever its matching mode. */
export function fieldKey( field ) {
	return `${ field.source }:${ field.source_value }`
}

/**
 * Matching modes the product index supports for a field, from the server catalog: a value's own
 * list (WordPress fields) wins over its source's list. Unknown sources support Text only.
 */
export function supportedMatches( field, config ) {
	const value = ( config.field_source_values?.[ field.source ] || [] ).find( ( item ) => item.value === field.source_value )
	if ( Array.isArray( value?.matches ) ) return value.matches
	const source = ( config.field_sources || [] ).find( ( item ) => item.value === field.source )
	return Array.isArray( source?.matches ) ? source.matches : [ MATCH_TEXT ]
}

/** Exact server payload: only the four semantic keys, numeric weight, no paths. */
export function fieldPayload( fields ) {
	return ( fields || [] ).map( ( field ) => ( {
		source: String( field.source || '' ),
		source_value: String( field.source_value || '' ).trim(),
		weight: Number( field.weight ),
		match: String( field.match || '' ),
	} ) )
}

/** The first problem with a field list, or '' when it can be saved. */
export function validateSearchFields( fields, config, t ) {
	const limits = config.defaults || {}
	if ( ! fields?.length ) return t( 'At least one search field is required.' )
	if ( fields.length > limits.max_fields ) {
		return `${ t( 'A maximum of' ) } ${ limits.max_fields } ${ t( 'search fields is allowed.' ) }`
	}

	const keys = new Set()
	for ( const field of fields ) {
		const weight = Number( field.weight )
		if ( '' === field.weight || ! Number.isFinite( weight ) || weight < limits.min_weight || weight > limits.max_weight ) {
			return `${ t( 'Every weight must be between' ) } ${ limits.min_weight } ${ t( 'and' ) } ${ limits.max_weight }.`
		}
		if ( ! supportedMatches( field, config ).includes( field.match ) ) {
			return t( 'Every field needs a matching mode it supports.' )
		}
		const key = fieldKey( field )
		if ( keys.has( key ) ) return t( 'Each search field can be added only once.' )
		keys.add( key )
	}

	return ''
}

/** Editor preview of the semantic path; strict modes read the normalized keyword subfield. */
export function previewPath( field, config ) {
	let path
	if ( 'meta_field' === field.source ) {
		path = field.source_value ? `meta.${ field.source_value }.value` : 'meta.<key>.value'
	} else {
		path = ( config.field_source_values?.[ field.source ] || [] ).find( ( item ) => item.value === field.source_value )?.es_path || '<field>'
	}

	return MATCH_TEXT === field.match || ! field.match ? path : `${ path }.sortable`
}

// Pure helpers of the Swatches tab: editor drafts, the payload the server validates, and
// suggestion bookkeeping. The server is the authority on every rule (`XFacets_Swatch_Library`);
// these only shape requests and keep exact values exact.

export const SOURCE_ATTRIBUTE = 'product_attribute'
export const SOURCE_META = 'meta_field'

/** @returns {boolean} Whether a string is `#` plus six hexadecimal digits. */
export function isHexColor( value ) {
	return 'string' === typeof value && /^#[0-9a-fA-F]{6}$/.test( value )
}

/** A blank mapping row of the editor. */
export function emptyMapping( source = SOURCE_ATTRIBUTE, field = '' ) {
	return {
		source,
		field,
		term_id: 0,
		term: null,
		value: '',
		search: '',
		results: [],
		cursor: 0,
		complete: false,
		more: false,
		page: 1,
		loading: false,
		status: '',
		// Bumped whenever the row's source, field or search changes, or the row is removed, so a
		// suggestion request started before that can never fill the row.
		generation: 0,
		removed: false,
	}
}

/** A new swatch draft. */
export function emptyDraft( firstAttribute = '' ) {
	return {
		id: 0,
		name: '',
		type: 'color',
		color: '#222222',
		attachment_id: 0,
		image: null,
		mappings: [ emptyMapping( SOURCE_ATTRIBUTE, firstAttribute ) ],
	}
}

/**
 * An editor draft of a swatch as the admin view lists it.
 *
 * @param {Object} swatch Admin view of a stored swatch.
 * @returns {Object}
 */
export function draftFromSwatch( swatch ) {
	return {
		id: swatch.id,
		name: swatch.name,
		type: swatch.type,
		color: 'color' === swatch.type ? swatch.color : '#222222',
		attachment_id: 'image' === swatch.type ? swatch.image.attachment_id : 0,
		image: 'image' === swatch.type ? { ...swatch.image } : null,
		mappings: swatch.mappings.map( ( mapping ) => ( {
			...emptyMapping( mapping.source, mapping.field ),
			term_id: mapping.term_id || 0,
			term: mapping.term || null,
			value: SOURCE_META === mapping.source ? mapping.value : '',
		} ) ),
	}
}

/**
 * The swatch exactly as the save endpoint reads it. Meta values are sent as typed: never trimmed
 * or case-folded, and `0` is a value.
 *
 * @param {Object} draft
 * @returns {Object}
 */
export function swatchPayload( draft ) {
	const payload = { name: draft.name, type: draft.type }
	if ( 'color' === draft.type ) {
		payload.color = draft.color.toLowerCase()
	} else {
		payload.attachment_id = draft.attachment_id
	}
	payload.mappings = draft.mappings.map( ( mapping ) => ( SOURCE_ATTRIBUTE === mapping.source
		? { source: SOURCE_ATTRIBUTE, field: mapping.field, term_id: mapping.term_id }
		: { source: SOURCE_META, field: mapping.field, value: mapping.value } ) )
	return payload
}

/**
 * Client-side checks before a request, so an obviously incomplete row is named immediately. The
 * server repeats every check.
 *
 * @param {Object} draft
 * @param {Function} t
 * @returns {string[]} Messages; empty when the draft can be sent.
 */
export function draftErrors( draft, t ) {
	const errors = []
	if ( ! draft.name.trim() ) {
		errors.push( t( 'Swatch name' ) )
	}
	if ( 'color' === draft.type && ! isHexColor( draft.color ) ) {
		errors.push( t( 'Hex color' ) )
	}
	if ( 'image' === draft.type && ! ( draft.attachment_id > 0 ) ) {
		errors.push( t( 'Choose image' ) )
	}
	draft.mappings.forEach( ( mapping ) => {
		const incomplete = SOURCE_ATTRIBUTE === mapping.source
			? ! mapping.field || ! ( mapping.term_id > 0 )
			: ! mapping.field || '' === mapping.value
		if ( incomplete ) {
			errors.push( t( 'Mapped values' ) )
		}
	} )
	return [ ...new Set( errors ) ]
}

/**
 * Add newly suggested meta values to a list, keeping the first occurrence of each exact value.
 * Exact means exact: `Red` and `red` are two values.
 *
 * @param {string[]} current
 * @param {string[]} incoming
 * @returns {string[]}
 */
export function mergeSuggestions( current, incoming ) {
	const seen = new Set( current )
	const merged = [ ...current ]
	for ( const value of incoming ) {
		if ( ! seen.has( value ) ) {
			seen.add( value )
			merged.push( value )
		}
	}
	return merged
}

/**
 * Status text of a meta suggestion list: never claims completeness unless the server scanned
 * every stored value.
 *
 * @param {{ complete: boolean, results: string[] }} mapping
 * @param {Function} t
 * @returns {string}
 */
export function suggestionStatus( mapping, t ) {
	if ( mapping.complete ) {
		return mapping.results.length ? t( 'All stored values were checked.' ) : t( 'No matching values found.' )
	}
	return t( 'Suggestions found so far — not a complete list.' )
}

/**
 * The visible text of a mapping in the table.
 *
 * @param {Object} mapping Admin view of a mapping.
 * @param {Function} t
 * @returns {{ source: string, field: string, value: string, missing: boolean }}
 */
export function describeMapping( mapping, t ) {
	if ( SOURCE_META === mapping.source ) {
		return { source: t( 'Meta field' ), field: mapping.field, value: mapping.value, missing: false }
	}
	if ( ! mapping.term ) {
		return { source: t( 'Product attribute' ), field: mapping.field_label || mapping.field, value: t( 'Term deleted' ), missing: true }
	}
	const lang = mapping.term.lang ? ` (${ mapping.term.lang })` : ''
	return { source: t( 'Product attribute' ), field: mapping.field_label || mapping.field, value: mapping.term.name + ' · ' + mapping.term.slug + lang, missing: false }
}

/**
 * Forget suggestions that belonged to the row's previous context and invalidate any request still
 * pending for it. The typed exact value is kept unless `clearValue`.
 *
 * @param {Object} mapping
 * @param {boolean} [clearValue] Also clear the chosen term and the exact value.
 */
export function resetSuggestions( mapping, clearValue = false ) {
	mapping.generation++
	Object.assign( mapping, { results: [], cursor: 0, complete: false, more: false, page: 1, status: '', loading: false } )
	if ( clearValue ) {
		Object.assign( mapping, { term_id: 0, term: null, value: '' } )
	}
}

/** A new source for the row: its field, value and suggestions start over. */
export function setMappingSource( mapping, source, firstAttribute = '' ) {
	mapping.source = source
	mapping.field = SOURCE_ATTRIBUTE === source ? firstAttribute : ''
	resetSuggestions( mapping, true )
}

/** A new attribute or meta key for the row: its value and suggestions start over. */
export function setMappingField( mapping, field ) {
	mapping.field = field
	resetSuggestions( mapping, true )
}

/** A changed search: earlier suggestions and any pending request no longer apply. */
export function setMappingSearch( mapping, search ) {
	mapping.search = search
	resetSuggestions( mapping )
}

/** Remove a row; a request still pending for it is ignored when it answers. */
export function removeMapping( mappings, index ) {
	const [ mapping ] = mappings.splice( index, 1 )
	if ( mapping ) {
		mapping.removed = true
		mapping.generation++
	}
}

/**
 * Start a request for the row and return a check that is true only while the answer still
 * belongs to it: same generation, same source/field/search, row not removed.
 */
function startRequest( mapping ) {
	const generation = ++mapping.generation
	const context = [ mapping.source, mapping.field, mapping.search ]
	mapping.loading = true
	return () => ! mapping.removed && generation === mapping.generation
		&& context[ 0 ] === mapping.source && context[ 1 ] === mapping.field && context[ 2 ] === mapping.search
}

/**
 * Load one page of attribute term suggestions into the row.
 *
 * @param {Object} mapping
 * @param {number} page
 * @param {Function} request ( data ) => Promise of `{ terms, more }`.
 * @returns {Promise<string>} An error message for this row, or ''.
 */
export async function loadTermSuggestions( mapping, page, request ) {
	const current = startRequest( mapping )
	try {
		const result = await request( { source: SOURCE_ATTRIBUTE, field: mapping.field, search: mapping.search, page: String( page ) } )
		if ( ! current() ) {
			return ''
		}
		mapping.results = 1 === page ? result.terms : [ ...mapping.results, ...result.terms ]
		mapping.more = result.more
		mapping.page = page
		return ''
	} catch ( error ) {
		return current() ? error.data?.message || error.message : ''
	} finally {
		if ( current() ) {
			mapping.loading = false
		}
	}
}

/**
 * Load meta value suggestions into the row: a new search, or the next part of the bounded scan from
 * the row's cursor. Values stay exact; completeness is the server's.
 *
 * @param {Object} mapping
 * @param {boolean} fresh Start a new search, or continue from the last processed row.
 * @param {Function} request ( data ) => Promise of `{ values, cursor, complete }`.
 * @param {Function} t
 * @returns {Promise<string>} An error message for this row, or ''.
 */
export async function loadMetaSuggestions( mapping, fresh, request, t ) {
	const cursor = fresh ? 0 : mapping.cursor
	const current = startRequest( mapping )
	try {
		const result = await request( { source: SOURCE_META, field: mapping.field, search: mapping.search, cursor: String( cursor ) } )
		if ( ! current() ) {
			return ''
		}
		mapping.results = fresh ? [ ...result.values ] : mergeSuggestions( mapping.results, result.values )
		mapping.cursor = result.cursor
		mapping.complete = result.complete
		mapping.status = suggestionStatus( mapping, t )
		return ''
	} catch ( error ) {
		return current() ? error.data?.message || error.message : ''
	} finally {
		if ( current() ) {
			mapping.loading = false
		}
	}
}

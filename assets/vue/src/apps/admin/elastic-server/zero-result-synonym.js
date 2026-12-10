// The Zero Results report's "Add synonym" shortcut: whether a report row may open the Synonyms
// editor, and with which catalogue language.
//
// A report row carries the Search Analytics language — the storefront locale (`en_US`) — while
// synonym rules are stored per catalogue language (`en`, locale `en_US`). A row maps only to the
// one active catalogue language whose key or locale it equals exactly. Anything else is refused
// rather than resolved to the default language, because a rule saved under the wrong language
// silently never applies.

// XFacets_Synonym_Rule::MAX_TERM_LENGTH.
export const SYNONYM_TERM_MAX_LENGTH = 64

/**
 * Whether the report on this page may offer the shortcut at all.
 *
 * @param {Object} analytics Zero Results bootstrap state.
 * @param {Object} synonyms  `{ supported, languages }` of the Synonyms tab.
 * @returns {string} Empty when available, otherwise the reason: `secondary`, `unsupported` or
 *          `languages`.
 */
export function reportSynonymBlocker( analytics, synonyms ) {
	// A secondary slot reads Main's report, but its own rules apply to its own slot only.
	if ( analytics?.data_from_main ) return 'secondary'
	if ( ! synonyms?.supported ) return 'unsupported'
	if ( ! Array.isArray( synonyms.languages ) || ! synonyms.languages.length ) return 'languages'

	return ''
}

/**
 * The single active catalogue language a report row belongs to.
 *
 * @param {*}     rowLanguage Report row language.
 * @param {Array} languages   Active synonym languages, `{ language, locale }`.
 * @returns {Object|null} The matching entry, or null when none or more than one matches.
 */
export function resolveSynonymLanguage( rowLanguage, languages ) {
	if ( typeof rowLanguage !== 'string' || rowLanguage === '' || ! Array.isArray( languages ) ) return null

	const matches = languages.filter( ( entry ) => entry && ( entry.locale === rowLanguage || entry.language === rowLanguage ) )
	const keys = new Set( matches.map( ( entry ) => entry.language ) )

	return keys.size === 1 ? matches[ 0 ] : null
}

/**
 * Why a report query cannot become exactly one synonym term, mirroring the editor's split and
 * XFacets_Synonym_Rule::normalize_terms().
 *
 * @param {*} query Report query.
 * @returns {string} Empty when valid, otherwise `empty`, `separator`, `operator` or `length`.
 */
export function synonymTermProblem( query ) {
	if ( typeof query !== 'string' ) return 'empty'

	// The editor and the rule parser split on commas and line breaks: the query would become
	// several terms. Checked before whitespace is collapsed, which would hide a line break.
	if ( /[,\r\n]/.test( query ) ) return 'separator'
	const term = query.trim().replace( /\s+/gu, ' ' )
	if ( term === '' ) return 'empty'
	if ( /[=>]/.test( term ) ) return 'operator'
	if ( [ ...term ].length > SYNONYM_TERM_MAX_LENGTH ) return 'length'

	return ''
}

/**
 * The shortcut for one report row.
 *
 * @param {Object} row       Report row.
 * @param {Array}  languages Active synonym languages.
 * @returns {{ available: boolean, reason: string, query?: string, language?: Object }}
 */
export function rowSynonymShortcut( row, languages ) {
	const language = resolveSynonymLanguage( row?.language, languages )
	if ( ! language ) return { available: false, reason: 'language' }
	if ( synonymTermProblem( row.query ) ) return { available: false, reason: 'query' }

	return { available: true, reason: '', query: row.query.trim().replace( /\s+/gu, ' ' ), language }
}

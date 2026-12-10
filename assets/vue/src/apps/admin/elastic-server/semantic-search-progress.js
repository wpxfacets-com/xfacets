/**
 * Pure progress calculation for the Semantic Search admin card.
 *
 * Uses floor rounding while incomplete so 1,850 / 1,851 displays 99% rather than a
 * misleading 100%, and distinguishes full coverage from background incremental updates.
 */

export function languageProgress( coverage, language ) {
	const entry = coverage?.progress?.[ language ]
	if ( ! entry || ! Number.isInteger( entry.covered ) || ! Number.isInteger( entry.total ) ) {
		return null
	}
	if ( entry.covered < 0 || entry.total < 0 || entry.covered > entry.total ) {
		return null
	}
	const percent = entry.total === 0
		? 100
		: entry.covered === entry.total
			? 100
			: Math.floor( ( entry.covered / entry.total ) * 100 )
	return {
		covered: entry.covered,
		total: entry.total,
		percent,
		updatingInBackground: coverage?.languages?.[ language ] === 'complete' && entry.covered < entry.total,
	}
}

export function overallProgress( coverage ) {
	const languages = Object.keys( coverage?.languages || {} )
	if ( ! languages.length || ! coverage?.progress ) {
		return null
	}
	let covered = 0
	let total = 0
	let found = false
	for ( const language of languages ) {
		const item = languageProgress( coverage, language )
		if ( ! item ) {
			continue
		}
		found = true
		covered += item.covered
		total += item.total
	}
	if ( ! found ) {
		return null
	}
	const percent = total === 0
		? ( coverage.state === 'empty' ? 100 : 0 )
		: covered === total
			? 100
			: Math.floor( ( covered / total ) * 100 )
	return {
		covered,
		total,
		percent,
		updatingInBackground: coverage.state === 'catalogue_ready' && covered < total,
	}
}

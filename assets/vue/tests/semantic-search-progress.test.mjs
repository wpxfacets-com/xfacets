import test from 'node:test'
import assert from 'node:assert/strict'
import { languageProgress, overallProgress } from '../src/apps/admin/elastic-server/semantic-search-progress.js'

test( 'preparing progress uses floor percentage so incomplete catalogues never show 100%', () => {
	const coverage = {
		state: 'preparing',
		languages: { en: 'not_proven' },
		progress: { en: { covered: 127, total: 1851 } },
	}
	assert.deepEqual( languageProgress( coverage, 'en' ), {
		covered: 127,
		total: 1851,
		percent: 6,
		updatingInBackground: false,
	} )
	assert.deepEqual( overallProgress( coverage ), {
		covered: 127,
		total: 1851,
		percent: 6,
		updatingInBackground: false,
	} )
} )

test( 'catalogue_ready with incremental edit stays active at 99% and flags background update', () => {
	const coverage = {
		state: 'catalogue_ready',
		languages: { en: 'complete' },
		progress: { en: { covered: 1850, total: 1851 } },
	}
	assert.deepEqual( languageProgress( coverage, 'en' ), {
		covered: 1850,
		total: 1851,
		percent: 99,
		updatingInBackground: true,
	} )
	assert.deepEqual( overallProgress( coverage ), {
		covered: 1850,
		total: 1851,
		percent: 99,
		updatingInBackground: true,
	} )
} )

test( 'bilingual catalogues aggregate covered and total counts across languages', () => {
	const coverage = {
		state: 'preparing',
		languages: { de: 'complete', en: 'not_proven' },
		progress: {
			de: { covered: 100, total: 100 },
			en: { covered: 50, total: 100 },
		},
	}
	assert.deepEqual( overallProgress( coverage ), {
		covered: 150,
		total: 200,
		percent: 75,
		updatingInBackground: false,
	} )
} )

test( 'older gateway responses without progress return null gracefully', () => {
	const coverage = {
		state: 'catalogue_ready',
		languages: { en: 'complete' },
	}
	assert.equal( languageProgress( coverage, 'en' ), null )
	assert.equal( overallProgress( coverage ), null )
} )

test( 'invalid progress bounds fail closed to null', () => {
	const coverage = {
		state: 'preparing',
		languages: { en: 'not_proven' },
		progress: { en: { covered: 20, total: 10 } },
	}
	assert.equal( languageProgress( coverage, 'en' ), null )
	assert.equal( overallProgress( coverage ), null )
} )

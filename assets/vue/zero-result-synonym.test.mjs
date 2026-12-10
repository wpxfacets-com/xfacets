// XFT-184: the Zero Results report's Add synonym shortcut. A row opens the existing Synonyms
// editor in exactly its own catalogue language, or not at all; nothing is saved or deployed.
import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import {
	SYNONYM_TERM_MAX_LENGTH,
	reportSynonymBlocker,
	resolveSynonymLanguage,
	rowSynonymShortcut,
	synonymTermProblem,
} from './src/apps/admin/elastic-server/zero-result-synonym.js'

const source = ( path ) => readFileSync( new URL( path, import.meta.url ), 'utf8' )
const languages = [ { language: 'de', locale: 'de_DE' }, { language: 'en', locale: 'en_US' } ]

test( 'a row maps to the one catalogue language whose locale or key it equals', () => {
	assert.deepEqual( resolveSynonymLanguage( 'en_US', languages ), { language: 'en', locale: 'en_US' } )
	assert.deepEqual( resolveSynonymLanguage( 'de_DE', languages ), { language: 'de', locale: 'de_DE' } )
	assert.deepEqual( resolveSynonymLanguage( 'de', languages ), { language: 'de', locale: 'de_DE' } )
} )

test( 'an unknown, inexact or ambiguous row language never falls back to another language', () => {
	for ( const language of [ 'en_GB', 'EN_US', 'en-US', 'en_us', 'fr_FR', '', ' en_US', 'all', null, undefined, 7, [ 'en_US' ] ] ) {
		assert.equal( resolveSynonymLanguage( language, languages ), null, JSON.stringify( language ) )
	}
	assert.equal( resolveSynonymLanguage( 'en_US', [] ), null )
	assert.equal( resolveSynonymLanguage( 'en_US', undefined ), null )
	// Two catalogue languages claiming the same locale cannot be told apart.
	assert.equal( resolveSynonymLanguage( 'en_US', [ ...languages, { language: 'en-us', locale: 'en_US' } ] ), null )
} )

test( 'a query must survive the editor and rule parser as exactly one term', () => {
	for ( const query of [ 'sofa', 'ultra hd', '  Sofá   Extra  ', "kids' shoes", 'size 4.5 (EU)', '<img src=x onerror=alert(1)>'.replace( /[=>]/g, '' ), 'x'.repeat( SYNONYM_TERM_MAX_LENGTH ) ] ) {
		assert.equal( synonymTermProblem( query ), '', query )
	}
	assert.equal( synonymTermProblem( 'red, shoes' ), 'separator' )
	assert.equal( synonymTermProblem( 'red\nshoes' ), 'separator' )
	assert.equal( synonymTermProblem( 'iphone => apple' ), 'operator' )
	assert.equal( synonymTermProblem( '<script>alert(1)</script>' ), 'operator' )
	assert.equal( synonymTermProblem( 'a=b' ), 'operator' )
	assert.equal( synonymTermProblem( 'x'.repeat( SYNONYM_TERM_MAX_LENGTH + 1 ) ), 'length' )
	// Characters, not UTF-16 units, like the server's multibyte length.
	assert.equal( synonymTermProblem( '😀'.repeat( SYNONYM_TERM_MAX_LENGTH ) ), '' )
	for ( const query of [ '', '   ', null, undefined, 3, {} ] ) {
		assert.equal( synonymTermProblem( query ), 'empty', JSON.stringify( query ) )
	}
} )

test( 'each row of an all-languages report resolves on its own', () => {
	const rows = [
		{ query: 'couch', language: 'en_US' },
		{ query: 'sofa', language: 'de_DE' },
		{ query: 'canapé', language: 'fr_FR' },
		{ query: 'a, b', language: 'en_US' },
	]
	assert.deepEqual( rows.map( ( row ) => rowSynonymShortcut( row, languages ) ), [
		{ available: true, reason: '', query: 'couch', language: { language: 'en', locale: 'en_US' } },
		{ available: true, reason: '', query: 'sofa', language: { language: 'de', locale: 'de_DE' } },
		{ available: false, reason: 'language' },
		{ available: false, reason: 'query' },
	] )
	assert.equal( rowSynonymShortcut( { query: '  two   words ', language: 'en_US' }, languages ).query, 'two words' )
	assert.deepEqual( rowSynonymShortcut( null, languages ), { available: false, reason: 'language' } )
} )

test( 'Data from Main, unsupported synonyms and no languages hide the shortcut with a reason', () => {
	const synonyms = { supported: true, languages }
	assert.equal( reportSynonymBlocker( { data_from_main: false }, synonyms ), '' )
	assert.equal( reportSynonymBlocker( { data_from_main: true }, synonyms ), 'secondary' )
	assert.equal( reportSynonymBlocker( {}, { supported: false, languages } ), 'unsupported' )
	assert.equal( reportSynonymBlocker( {}, null ), 'unsupported' )
	assert.equal( reportSynonymBlocker( {}, { supported: true, languages: [] } ), 'languages' )
} )

test( 'the report renders the query as text and hands only validated values to the editor', () => {
	const report = source( './src/apps/admin/elastic-server/ZeroResultsTab.vue' )
	assert.equal( /v-html|innerHTML/.test( report ), false )
	assert.match( report, /<strong :id="`xfacets-zero-query-\$\{ index \}`">\{\{ row\.query \}\}<\/strong>/ )
	assert.match( report, /openSynonymEditor\( \{ query: shortcut\.query, language: shortcut\.language\.language \} \)/ )
	// The shortcut posts nothing itself and never touches the report filters.
	const handoff = report.slice( report.indexOf( 'function addSynonym' ), report.indexOf( 'function formatNumber' ) )
	assert.equal( /postAction|filters\.|loadReport/.test( handoff ), false )
} )

test( 'the editor opens through the existing add flow, without a request, save or deploy', () => {
	const tab = source( './src/apps/admin/elastic-server/SynonymsTab.vue' )
	const open = tab.slice( tab.indexOf( 'function openFromReport' ), tab.indexOf( 'defineExpose' ) )
	assert.equal( /postAction|request\(|saveRule|deployNow/.test( open ), false )
	assert.match( open, /if \( editorOpen\.value \) \{[\s\S]*?return 'busy'/ )
	assert.match( open, /busy\.value \|\| deploying\.value \|\| importOpen\.value \|\| importing\.value/ )
	assert.match( open, /editingRule\.value = \{ id: 0, type: 'equivalent', terms: \[ query \], target: \[\] \}/ )
	// The rule is saved through the existing handler into the language the editor was opened for;
	// synonyms-language-race.test.mjs exercises that save end to end.
	assert.match( open, /editorLanguage\.value = entry\.language/ )
	assert.match( tab, /\{ \.\.\.listArgs\(\), language: target, rule: JSON\.stringify\( rule \) \},\s*\( args \) => postAction\( props\.config, 'xfacets_save_synonym', args \)/ )
} )

test( 'both tabs stay mounted and the app switches tabs only after the editor opened', () => {
	const app = source( './src/apps/admin/ElasticServerAdminApp.vue' )
	assert.match( app, /<SynonymsTab ref="synonymsTab"/ )
	assert.match( app, /:open-synonym-editor="addSynonymFromReport"/ )
	assert.match( app, /if \( result === 'opened' \) \{\s*setTab\( 'synonyms' \)/ )
	assert.match( source( './src/components/admin/TabPanel.vue' ), /v-show="active === name"/ )
} )

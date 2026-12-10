// Builds the plugin's Vue apps (see ENTRIES in vite.config.js).
//
// Each app gets its OWN single-entry build. That's forced by two things that meet badly:
//
//   1. WordPress enqueues these as classic scripts, whose top-level declarations land in global
//      scope. The minifier will happily name one of its locals `wp`, which then collides with
//      WordPress' own `wp` global ("Identifier 'wp' has already been declared" — a real crash,
//      not a hypothetical). `format: 'iife'` fixes it by function-scoping each bundle.
//   2. Rollup refuses `iife` for code-splitting builds, and two entries in one build IS a
//      code-splitting build.
//
// Building both together (ES modules + a shared Vue chunk) was tried and measured: it costs
// +13.8 kB gzip in the measured admin/frontend case. Facets and Search Bar may coexist, but each
// remains optional; separate builds let WordPress avoid loading the unused app on other pages.
//
// Usage:
//   node build.mjs                             build every entry once
//   node build.mjs --watch                     rebuild every entry on change
//   node build.mjs --entry=filter-forms-admin  just that entry (add --watch to watch it)
import { fileURLToPath } from 'url'
import { build } from 'vite'
import { ENTRIES } from './vite.config.js'

const NAMES = Object.keys( ENTRIES )

// Matches the `--base` the old `watch` script passed; override with XFACETS_WATCH_BASE for subdirectory installs.
const WATCH_BASE = process.env.XFACETS_WATCH_BASE || '/wp-content/plugins/xfacets/assets/vue/'

const args = process.argv.slice( 2 )
const watch = args.includes( '--watch' )
const only = args.find( ( arg ) => arg.startsWith( '--entry=' ) )?.split( '=' )[ 1 ]

if ( only && ! NAMES.includes( only ) ) {
	console.error( `Unknown entry "${ only }". Known entries: ${ NAMES.join( ', ' ) }` )
	process.exit( 1 )
}

for ( const entry of ( only ? [ only ] : NAMES ) ) {
	// vite.config.js reads this to pick the single entry for this build.
	process.env.VITE_ENTRY = entry
	await build( {
		configFile: fileURLToPath( new URL( './vite.config.js', import.meta.url ) ),
		...( watch ? { mode: 'development', base: WATCH_BASE } : {} ),
		build: { watch: watch ? {} : null },
	} )
}

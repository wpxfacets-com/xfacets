// Builds the plugin's classic (non-Vue) JavaScript entries with Vite and its SCSS
// stylesheets with Dart Sass.
//
// Each classic JS entry is built in its own single-entry IIFE pass (the same constraint
// documented in `vue/build.mjs`: WordPress enqueues these as classic scripts, so IIFE
// scoping prevents minified locals from colliding with globals like `wp` or `jQuery`).
//
// Usage:
//   node build.mjs          build all classic JS and SCSS assets
//   node build.mjs --js     build classic JS entries only
//   node build.mjs --css    build SCSS stylesheets only
//   node build.mjs --watch  watch both JS and SCSS sources
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import * as sass from 'sass';
import { build as viteBuild } from 'vite';

const ROOT = path.dirname( fileURLToPath( import.meta.url ) );

const JS_ENTRIES = [
	{ input: 'js/utils.js', outDir: 'js', fileName: 'utils.min.js' },
	{ input: 'js/filter-drawer.js', outDir: 'js', fileName: 'filter-drawer.min.js' },
	{ input: 'js/scripts.js', outDir: 'js', fileName: 'scripts.min.js' },
	{ input: 'admin/js/admin-scripts.js', outDir: 'admin/js', fileName: 'admin-scripts.min.js' },
];

const SCSS_ENTRIES = [
	{ input: 'css/style.scss', output: 'css/style.css' },
	{ input: 'admin/css/xfacets-admin.scss', output: 'admin/css/xfacets-admin.css' },
	{ input: 'admin/css/admin-style.scss', output: 'admin/css/admin-style.css' },
	{ input: 'admin/css/sync-status-admin.scss', output: 'admin/css/sync-status-admin.css' },
];

const args = process.argv.slice( 2 );
const watch = args.includes( '--watch' );
const onlyJs = args.includes( '--js' );
const onlyCss = args.includes( '--css' );
const runJs = ! onlyCss || onlyJs;
const runCss = ! onlyJs || onlyCss;

async function buildJsEntry( entry ) {
	const inputPath = path.resolve( ROOT, entry.input );
	const outDir = path.resolve( ROOT, entry.outDir );

	await viteBuild( {
		configFile: false,
		root: ROOT,
		logLevel: 'warn',
		build: {
			target: 'es2018',
			outDir,
			emptyOutDir: false,
			sourcemap: false,
			minify: 'esbuild',
			watch: watch ? {} : null,
			rollupOptions: {
				input: inputPath,
				external: [ 'jquery' ],
				output: {
					format: 'iife',
					entryFileNames: entry.fileName,
					globals: {
						jquery: 'jQuery',
					},
				},
			},
		},
	} );
}

function buildScssEntry( entry ) {
	const inputPath = path.resolve( ROOT, entry.input );
	const outputPath = path.resolve( ROOT, entry.output );
	const mapPath = `${ outputPath }.map`;

	const result = sass.compile( inputPath, {
		style: 'expanded',
		sourceMap: true,
		sourceMapIncludeSources: false,
		silenceDeprecations: [ 'import' ],
	} );

	let css = result.css;
	if ( result.sourceMap ) {
		const mapFileName = path.basename( mapPath );
		const outDir = path.dirname( outputPath );
		result.sourceMap.sources = result.sourceMap.sources.map( ( src ) => {
			if ( src.startsWith( 'file://' ) ) {
				return path.relative( outDir, fileURLToPath( src ) ).split( path.sep ).join( '/' );
			}
			return src;
		} );
		css += `\n/*# sourceMappingURL=${ mapFileName } */\n`;
		fs.writeFileSync( mapPath, JSON.stringify( result.sourceMap ) );
	}

	fs.writeFileSync( outputPath, css );
}

function buildAllScss() {
	for ( const entry of SCSS_ENTRIES ) {
		buildScssEntry( entry );
	}
	console.log( `Compiled ${ SCSS_ENTRIES.length } SCSS stylesheets.` );
}

if ( runCss ) {
	buildAllScss();
	if ( watch ) {
		let timer = null;
		const trigger = () => {
			clearTimeout( timer );
			timer = setTimeout( () => {
				try {
					buildAllScss();
				} catch ( err ) {
					console.error( err.message );
				}
			}, 100 );
		};
		for ( const dir of [ 'css', 'admin/css', 'vendor/xkit' ] ) {
			const fullDir = path.resolve( ROOT, dir );
			if ( fs.existsSync( fullDir ) ) {
				fs.watch( fullDir, { recursive: true }, ( _event, file ) => {
					if ( file && file.endsWith( '.scss' ) ) {
						trigger();
					}
				} );
			}
		}
	}
}

if ( runJs ) {
	for ( const entry of JS_ENTRIES ) {
		await buildJsEntry( entry );
	}
	console.log( `Built ${ JS_ENTRIES.length } classic JS bundles.` );
}

// Node module loader hook that compiles `.vue` single-file components with Vue's SFC compiler
// and resolves the `@/` Vite alias to `assets/vue/src/`.
import { register } from 'node:module'

const SRC_URL = new URL( '../../src/', import.meta.url ).href

const HOOKS_SOURCE = `
import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { createHash } from 'node:crypto'

let compiler
let src
let mode

export async function initialize( data ) {
	compiler = await import( data.compiler )
	src = data.src
	mode = data.mode
}

function withExtension( href ) {
	for ( const candidate of [ href, href + '.js', href + '/index.js' ] ) {
		if ( existsSync( fileURLToPath( candidate ) ) ) return candidate
	}
	return href
}

export async function resolve( specifier, context, next ) {
	if ( specifier.startsWith( '@/' ) ) {
		return next( withExtension( new URL( specifier.slice( 2 ), src ).href ), context )
	}
	if ( specifier.startsWith( '.' ) && context.parentURL?.startsWith( src ) && ! /\\.(m?js|vue|json)$/.test( specifier ) ) {
		return next( withExtension( new URL( specifier, context.parentURL ).href ), context )
	}
	return next( specifier, context )
}

export async function load( url, context, next ) {
	if ( ! url.endsWith( '.vue' ) ) return next( url, context )
	const filename = fileURLToPath( url )
	const { descriptor, errors } = compiler.parse( readFileSync( filename, 'utf8' ), { filename } )
	if ( errors.length ) throw errors[ 0 ]
	const id = createHash( 'sha256' ).update( filename ).digest( 'hex' ).slice( 0, 8 )

	if ( 'ssr' === mode ) {
		const hasScript = Boolean( descriptor.script || descriptor.scriptSetup )
		const script = hasScript ? compiler.compileScript( descriptor, { id, genDefaultAs: '_sfc_main' } ) : null
		let source = script ? script.content : 'const _sfc_main = {}'
		if ( descriptor.template ) {
			const template = compiler.compileTemplate( {
				source: descriptor.template.content,
				filename,
				id,
				ssr: true,
				ssrCssVars: descriptor.cssVars,
				compilerOptions: { bindingMetadata: script ? script.bindings : undefined },
			} )
			source += '\\n' + template.code + '\\n_sfc_main.ssrRender = ssrRender\\n'
		}
		return { format: 'module', source: source + '\\nexport default _sfc_main\\n', shortCircuit: true }
	}

	const script = compiler.compileScript( descriptor, { id, inlineTemplate: true } )
	return { format: 'module', source: script.content, shortCircuit: true }
}
`

let registered = false

/**
 * Register the Vue SFC loader hook for the current Node test process.
 *
 * @param {'inline'|'ssr'} [mode='inline'] Compilation mode: `'inline'` inlines the template inside
 *   `compileScript`; `'ssr'` generates a separate `ssrRender` function while keeping `setup()`
 *   callable directly for unit-level state tests.
 */
export function registerSfcLoader( mode = 'inline' ) {
	if ( registered ) return
	registered = true
	register( 'data:text/javascript,' + encodeURIComponent( HOOKS_SOURCE ), {
		data: {
			compiler: import.meta.resolve( 'vue/compiler-sfc' ),
			src: SRC_URL,
			mode,
		},
	} )
}

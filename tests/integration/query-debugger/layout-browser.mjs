// XFT-81 page-layout adjustments against a real CSSStyleDeclaration in headless Chrome.
//
//   node tests/integration/query-debugger/layout-browser.mjs
//
// Loads the actual `assets/vue/src/query-debugger-layout.mjs` into a blank page whose body and
// sticky filter column carry inline overflow longhands, shorthands and priorities, and checks that
// every docked/modal/closed sequence restores each longhand with its priority, keeps an absent
// `style` attribute absent and leaves independent changes alone. Needs no WordPress runtime.
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = dirname( fileURLToPath( import.meta.url ) )
// `XFT81_LAYOUT_MODULE` points at another copy, for example to show that an older version fails.
const MODULE = readFileSync( process.env.XFT81_LAYOUT_MODULE || join( HERE, '..', '..', '..', 'assets', 'vue', 'src', 'query-debugger-layout.mjs' ), 'utf8' )
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )

const profile = mkdtempSync( join( tmpdir(), 'xft81-layout-chrome-' ) )
const proc = spawn( CHROME, [ '--headless=new', '--remote-debugging-port=0', '--user-data-dir=' + profile, '--no-first-run', '--no-default-browser-check', '--disable-extensions', 'about:blank' ], { stdio: [ 'ignore', 'ignore', 'pipe' ] } )
let failures = 0
try {
	const url = await new Promise( ( resolve, reject ) => {
		let buffer = ''
		proc.stderr.on( 'data', ( chunk ) => {
			buffer += chunk
			const match = buffer.match( /DevTools listening on (ws:\/\/\S+)/ )
			if ( match ) resolve( match[1] )
		} )
		proc.on( 'exit', () => reject( new Error( 'Chrome exited: ' + buffer ) ) )
		setTimeout( () => reject( new Error( 'Chrome did not start' ) ), 20000 )
	} )
	const socket = new WebSocket( url )
	await new Promise( ( resolve, reject ) => { socket.onopen = resolve; socket.onerror = reject } )
	let id = 0
	const pending = new Map()
	socket.onmessage = ( message ) => {
		const data = JSON.parse( message.data )
		if ( data.id && pending.has( data.id ) ) {
			const { resolve, reject } = pending.get( data.id )
			pending.delete( data.id )
			data.error ? reject( new Error( JSON.stringify( data.error ) ) ) : resolve( data.result )
		}
	}
	const send = ( method, params = {}, sessionId ) => new Promise( ( resolve, reject ) => {
		pending.set( ++id, { resolve, reject } )
		socket.send( JSON.stringify( { id, method, params, sessionId } ) )
	} )
	const { targetId } = await send( 'Target.createTarget', { url: 'about:blank' } )
	const { sessionId } = await send( 'Target.attachToTarget', { targetId, flatten: true } )
	await send( 'Emulation.setDeviceMetricsOverride', { width: 1266, height: 714, deviceScaleFactor: 1, mobile: false }, sessionId )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }, sessionId )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	await evaluate( `window.layoutModule = import( URL.createObjectURL( new Blob( [ ${ JSON.stringify( MODULE ) } ], { type: 'text/javascript' } ) ) ); true` )

	// A fresh page for each case: body, a sticky filter column holding a filter form, and content.
	const setup = ( bodyStyle, sidebarStyle ) => evaluate( `( () => {
		document.body.innerHTML = '<aside id="side"><div class="xfacets-form-app">filters</div></aside><main style="height:3000px">content</main>'
		document.body.removeAttribute( 'style' )
		if ( ${ JSON.stringify( bodyStyle ) } !== null ) document.body.setAttribute( 'style', ${ JSON.stringify( bodyStyle ) } )
		const side = document.getElementById( 'side' )
		side.setAttribute( 'style', 'position: sticky; top: 80px; ' + ${ JSON.stringify( sidebarStyle ) } )
		return true
	} )()` )
	const PROPS = [ 'overflow-x', 'overflow-y', 'overflow', 'max-height', 'padding-bottom', 'position', 'top' ]
	const read = () => evaluate( `( () => {
		const out = {}
		for ( const [ name, el ] of [ [ 'body', document.body ], [ 'side', document.getElementById( 'side' ) ] ] ) {
			out[ name ] = { attribute: el.hasAttribute( 'style' ) }
			for ( const p of ${ JSON.stringify( PROPS ) } ) out[ name ][ p ] = [ el.style.getPropertyValue( p ), el.style.getPropertyPriority( p ) ]
		}
		return out
	} )()` )
	const run = ( steps ) => evaluate( `window.layoutModule.then( ( { createPageLayout } ) => {
		const layout = window.layout = createPageLayout( window )
		for ( const [ height, mode ] of ${ JSON.stringify( steps ) } ) layout.apply( height, mode )
		return true
	} )` )

	const cases = [
		[ 'overflow-x scroll !important with overflow-y auto on the body', 'overflow-x: scroll !important; overflow-y: auto', 'overflow: hidden' ],
		[ 'overflow shorthand with a priority on the body and longhands on the column', 'overflow: auto !important; padding-bottom: 7px', 'overflow-x: hidden; overflow-y: visible !important; max-height: 90vh !important' ],
		[ 'no style attribute on the body', null, 'max-height: 400px' ],
	]
	for ( const [ name, bodyStyle, sidebarStyle ] of cases ) {
		for ( const steps of [ [ [ 300, 'docked' ], [ 844, 'modal' ] ], [ [ 300, 'docked' ], [ 844, 'modal' ], [ 300, 'docked' ] ], [ [ 844, 'modal' ], [ 300, 'docked' ], [ 420, 'docked' ] ] ] ) {
			const label = `${ name }: ${ steps.map( ( s ) => s[1] ).join( ' → ' ) } → restore`
			try {
				await setup( bodyStyle, sidebarStyle )
				const before = await read()
				await run( steps )
				const during = await read()
				const last = steps.at( -1 )[1]
				if ( 'modal' === last ) {
					assert.deepEqual( [ during.body[ 'overflow-x' ][0], during.body[ 'overflow-y' ][0] ], [ 'hidden', 'hidden' ], 'The page behind the dialog can scroll.' )
				} else {
					assert.equal( during.body[ 'padding-bottom' ][0], `${ Math.round( ( parseFloat( before.body[ 'padding-bottom' ][0] ) || 0 ) + steps.at( -1 )[0] ) }px` )
					assert.equal( during.side[ 'overflow-y' ][0], 'auto', 'The sticky column was not made scrollable.' )
				}
				await evaluate( 'window.layout.restore(), true' )
				assert.deepEqual( await read(), before, 'Inline styles were not restored exactly.' )
				console.log( 'PASS ' + label )
			} catch ( error ) {
				failures++
				console.log( 'FAIL ' + label + '\n  ' + error.message )
			}
		}
	}

	const label = 'an independent change made while the panel was open is kept'
	try {
		await setup( 'overflow-x: scroll !important; overflow-y: auto', 'overflow: hidden' )
		await run( [ [ 300, 'docked' ], [ 844, 'modal' ] ] )
		await evaluate( `document.body.style.setProperty( 'overflow-y', 'clip' ), true` )
		await evaluate( 'window.layout.restore(), true' )
		const after = await read()
		assert.deepEqual( after.body[ 'overflow-y' ], [ 'clip', '' ], 'The independent change was overwritten.' )
		assert.deepEqual( after.body[ 'overflow-x' ], [ 'scroll', 'important' ], 'The untouched longhand was not restored.' )
		console.log( 'PASS ' + label )
	} catch ( error ) {
		failures++
		console.log( 'FAIL ' + label + '\n  ' + error.message )
	}
	socket.close()
} finally {
	const exited = new Promise( ( resolve ) => proc.once( 'exit', resolve ) )
	proc.kill()
	await exited
	await sleep( 300 )
	rmSync( profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 } )
}
console.log( failures ? `${ failures } layout check(s) failed.` : 'All layout checks passed.' )
process.exit( failures ? 1 : 0 )

// XFT-188 admin scenarios in a real Chrome against the disposable runtime's wp-admin.
//
//   XFT_INT_DIR=… tests/integration/facet-usage/runtime.sh up
//   XFT_INT_DIR=… tests/integration/facet-usage/runtime.sh wp eval-file tests/integration/swatches/swatches.php
//   XFT_INT_DIR=… XFT_INT_WP_SOURCE=… tests/integration/facet-usage/runtime.sh serve &
//   XFT_INT_DIR=… node tests/integration/swatches/admin-browser.mjs [receipts.json]
//
// The Swatches tab after Popular Facets; adding a color swatch from attribute suggestions; exact
// meta suggestions and a conflict refused in the editor; a stale second window refused and
// reconciled; choosing an image in the real WordPress media modal and an exact value with a
// trailing space; deleting with confirmation; Escape and focus return; and the facet editor's
// single opt-in on eligible facets. All data is the synthetic `xft188` fixture of swatches.php.
import assert from 'node:assert/strict'
import { execFileSync, spawn } from 'node:child_process'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = dirname( fileURLToPath( import.meta.url ) )
const RUNTIME = join( HERE, '..', 'facet-usage', 'runtime.sh' )
const ORIGIN = process.env.XFT_INT_WEB_ORIGIN || 'http://127.0.0.1:' + ( process.env.XFT_INT_WEB_PORT || '19243' )
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const RECEIPTS = process.argv[ 2 ] || ''
const ADMIN = ORIGIN + '/wp-admin/admin.php?page=xfacets-filter-forms&tab=swatches'
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )
const wpEval = ( code ) => execFileSync( RUNTIME, [ 'wp', 'eval', code ], { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim()
const stored = () => JSON.parse( wpEval( 'echo wp_json_encode( XFacets_Swatch_Repository::read_fresh() );' ) )

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xft188-admin-chrome-' ) )
	const proc = spawn( CHROME, [ '--headless=new', '--remote-debugging-port=0', '--user-data-dir=' + profile, '--no-first-run', '--no-default-browser-check', '--disable-extensions', 'about:blank' ], { stdio: [ 'ignore', 'ignore', 'pipe' ] } )
	const url = await new Promise( ( resolve, reject ) => {
		let buffer = ''
		proc.stderr.on( 'data', ( chunk ) => {
			buffer += chunk
			const match = buffer.match( /DevTools listening on (ws:\/\/\S+)/ )
			if ( match ) resolve( match[ 1 ] )
		} )
		proc.on( 'exit', () => reject( new Error( 'Chrome exited: ' + buffer ) ) )
		setTimeout( () => reject( new Error( 'Chrome did not start' ) ), 20000 )
	} )
	const socket = new WebSocket( url )
	await new Promise( ( resolve, reject ) => { socket.onopen = resolve; socket.onerror = reject } )
	let id = 0
	const pending = new Map()
	const listeners = []
	socket.onmessage = ( message ) => {
		const data = JSON.parse( message.data )
		if ( data.id && pending.has( data.id ) ) {
			const { resolve, reject } = pending.get( data.id )
			pending.delete( data.id )
			data.error ? reject( new Error( JSON.stringify( data.error ) ) ) : resolve( data.result )
		} else if ( data.method ) {
			listeners.forEach( ( listener ) => listener( data ) )
		}
	}
	const send = ( method, params = {}, sessionId ) => new Promise( ( resolve, reject ) => {
		pending.set( ++id, { resolve, reject } )
		socket.send( JSON.stringify( { id, method, params, sessionId } ) )
	} )
	const close = async () => {
		socket.close()
		const exited = new Promise( ( resolve ) => proc.once( 'exit', resolve ) )
		proc.kill()
		await exited
		await sleep( 500 )
		rmSync( profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 } )
	}
	return { send, listen: ( listener ) => listeners.push( listener ), close }
}

async function openTab( chrome ) {
	const { targetId } = await chrome.send( 'Target.createTarget', { url: 'about:blank' } )
	const { sessionId } = await chrome.send( 'Target.attachToTarget', { targetId, flatten: true } )
	const send = ( method, params ) => chrome.send( method, params, sessionId )
	const exceptions = []
	chrome.listen( ( event ) => {
		if ( event.sessionId === sessionId && 'Runtime.exceptionThrown' === event.method ) {
			exceptions.push( event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text )
		}
	} )
	await send( 'Page.enable' )
	await send( 'Runtime.enable' )
	await send( 'Emulation.setDeviceMetricsOverride', { width: 1400, height: 1000, deviceScaleFactor: 1, mobile: false } )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	const waitFor = ( condition, label, timeout = 15000 ) => evaluate( `new Promise( ( resolve, reject ) => { const end = Date.now() + ${ timeout }; const tick = () => { let ok = false; try { ok = ( ${ condition } ) } catch ( e ) {} ok ? resolve( true ) : ( Date.now() > end ? reject( new Error( ${ JSON.stringify( 'Timed out waiting for ' + label + ': ' ) } + ( document.querySelector( '.xkit-panel--open .xkit-alert' )?.innerText || document.querySelector( '.xkit-panel--open' )?.innerText || document.querySelector( '#xfacets-panel-swatches' )?.innerText || '' ).replace( /\\s+/g, ' ' ).slice( 0, 600 ) ) ) : setTimeout( tick, 50 ) ) }; tick() } )` )
	const go = async ( url ) => {
		await send( 'Page.navigate', { url } )
		await sleep( 300 )
		await waitFor( '"complete" === document.readyState', 'page load' )
	}
	const key = async ( name, code, keyCode ) => {
		// Enter activates a focused button only when the key event carries its text.
		await send( 'Input.dispatchKeyEvent', { type: 'keyDown', key: name, code, windowsVirtualKeyCode: keyCode, ...( 'Enter' === name ? { text: '\r' } : {} ) } )
		await send( 'Input.dispatchKeyEvent', { type: 'keyUp', key: name, code, windowsVirtualKeyCode: keyCode } )
	}
	// A real pointer click at the element's centre, once it has stopped moving: the editor is a
	// slide-over panel whose opening transition would otherwise move the target under the pointer.
	const click = async ( expression ) => {
		const where = `( () => { const el = ${ expression }; if ( ! el ) throw new Error( 'No element for: ' + ${ JSON.stringify( expression.slice( 0, 160 ) ) } ); el.scrollIntoView( { block: 'center' } ); const r = el.getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 } } )()`
		let box = await evaluate( where )
		for ( let i = 0; i < 20; i++ ) {
			await sleep( 60 )
			const next = await evaluate( where )
			if ( next.x === box.x && next.y === box.y ) break
			box = next
		}
		for ( const type of [ 'mouseMoved', 'mousePressed', 'mouseReleased' ] ) {
			await send( 'Input.dispatchMouseEvent', { type, x: box.x, y: box.y, button: 'left', clickCount: 1 } )
		}
	}
	return { evaluate, waitFor, go, key, click, exceptions, send, sessionId }
}

// Element helpers evaluated in the page.
const button = ( text, root = 'document' ) => `[ ...${ root }.querySelectorAll( 'button' ) ].find( ( b ) => b.offsetParent && b.innerText.trim() === ${ JSON.stringify( text ) } )`
const buttonContaining = ( text, root = 'document' ) => `[ ...${ root }.querySelectorAll( 'button' ) ].find( ( b ) => b.offsetParent && b.innerText.includes( ${ JSON.stringify( text ) } ) )`
const panel = `document.querySelector( '.xkit-panel--open' )`
const setValue = ( selector, value, root = panel ) => `( () => { const el = ${ root }.querySelector( ${ JSON.stringify( selector ) } ); el.value = ${ JSON.stringify( value ) }; el.dispatchEvent( new Event( 'input', { bubbles: true } ) ); el.dispatchEvent( new Event( 'change', { bubbles: true } ) ); return true } )()`
const rows = `[ ...document.querySelectorAll( '#xfacets-panel-swatches tbody tr[data-swatch-id]' ) ].map( ( tr ) => tr.querySelector( 'strong' ).innerText )`

const receipts = []
let failures = 0
async function step( name, run ) {
	try {
		await run()
		receipts.push( name )
		console.log( 'PASS ' + name )
	} catch ( error ) {
		failures++
		console.log( 'FAIL ' + name + '\n  ' + ( error?.message || error ) )
	}
}

const chrome = await launchChrome()
try {
	const admin = await openTab( chrome )
	await admin.go( ORIGIN + '/wp-login.php' )
	await admin.evaluate( `( () => { document.getElementById( 'user_login' ).value = 'xft141-admin'; document.getElementById( 'user_pass' ).value = 'synthetic-admin-password'; document.getElementById( 'loginform' ).submit() } )()` )
	await sleep( 1500 )
	await admin.go( ADMIN )
	await admin.waitFor( `document.querySelector( '#xfacets-panel-swatches tbody tr' )`, 'the swatches table' )

	await step( 'the Swatches tab follows Popular Facets and lists the shared library', async () => {
		assert.deepEqual( await admin.evaluate( `[ ...document.querySelectorAll( '[role="tab"]' ) ].map( ( t ) => t.innerText.trim() )` ), [ 'Facets', 'Popular Facets', 'Swatches' ] )
		assert.equal( await admin.evaluate( `document.getElementById( 'xfacets-tab-swatches' ).getAttribute( 'aria-selected' )` ), 'true' )
		const names = await admin.evaluate( rows )
		for ( const name of [ 'Black', 'Zero', 'Cotton', 'Foreign' ] ) assert.ok( names.includes( name ), name + ' listed: ' + names )
		assert.match( await admin.evaluate( `document.querySelector( '#xfacets-panel-swatches' ).innerText` ), /Shared across all filter forms[\s\S]*Image from another site — choose an image/ )
		assert.equal( await admin.evaluate( `document.querySelector( '#xfacets-panel-swatches' ).innerText.includes( 'other.invalid' )` ), false, 'The pending URL stays out of the table.' )
	} )

	await step( 'a color swatch is added from attribute suggestions', async () => {
		await admin.click( buttonContaining( 'Add swatch' ) )
		await admin.waitFor( panel, 'the editor' )
		assert.equal( await admin.evaluate( `[ ...${ panel }.querySelectorAll( 'input[name="xf-swatch-type"]' ) ].map( ( i ) => i.value ).join()` ), 'color,image', 'No text type.' )
		await admin.evaluate( setValue( '#xf-swatch-name', 'Navy' ) )
		await admin.evaluate( setValue( '#xf-swatch-hex', '#1F2A44' ) )
		await admin.click( button( 'Suggest values', panel ) )
		await admin.waitFor( `${ panel }.querySelector( '.xkit-swatch-editor__results button' )`, 'term suggestions' )
		await admin.click( buttonContaining( 'Burgundy · burgundy', panel ) )
		await admin.click( button( 'Save swatch', panel ) )
		await admin.waitFor( `! ${ panel } && ${ rows }.includes( 'Navy' )`, 'the saved swatch' )
		const navy = stored().swatches.find( ( s ) => 'Navy' === s.name )
		assert.equal( navy.color, '#1f2a44' )
		assert.equal( navy.mappings[ 0 ].source, 'product_attribute' )
	} )

	await step( 'meta suggestions are exact and a conflicting value is refused in the editor', async () => {
		await admin.click( buttonContaining( 'Add swatch' ) )
		await admin.waitFor( panel, 'the editor' )
		await admin.evaluate( setValue( '#xf-swatch-name', 'Clash' ) )
		await admin.evaluate( `( () => { const s = ${ panel }.querySelector( '.xkit-swatch-editor__mapping select' ); s.value = 'meta_field'; s.dispatchEvent( new Event( 'change', { bubbles: true } ) ) } )()` )
		await admin.waitFor( `${ panel }.querySelector( '.xkit-swatch-editor__mapping input[list="xf-swatch-meta-keys"]' )`, 'the meta key field' )
		await admin.evaluate( setValue( '.xkit-swatch-editor__mapping input[list="xf-swatch-meta-keys"]', 'xft188_color' ) )
		await admin.click( button( 'Suggest values', panel ) )
		await admin.waitFor( `${ panel }.querySelectorAll( '.xkit-swatch-editor__results button' ).length >= 5`, 'meta suggestions' )
		const values = await admin.evaluate( `[ ...${ panel }.querySelectorAll( '.xkit-swatch-editor__results code' ) ].map( ( c ) => c.textContent )` )
		for ( const value of [ 'Black', 'black', '0', 'White', 'Burgundy' ] ) assert.ok( values.includes( value ), value + ' suggested: ' + values )
		assert.match( await admin.evaluate( `${ panel }.innerText` ), /All stored values were checked\./ )
		await admin.click( `[ ...${ panel }.querySelectorAll( '.xkit-swatch-editor__results button' ) ].find( ( b ) => b.innerText.trim() === 'Black' )` )
		await admin.click( button( 'Save swatch', panel ) )
		await admin.waitFor( `${ panel }.querySelector( '.xkit-alert--error' )`, 'the conflict message' )
		assert.match( await admin.evaluate( `${ panel }.querySelector( '.xkit-alert--error' ).innerText` ), /already uses the swatch “Black”/ )
		assert.ok( ! stored().swatches.some( ( s ) => 'Clash' === s.name ), 'Nothing was saved.' )
		await admin.click( button( 'Cancel', panel ) )
		await admin.waitFor( `! ${ panel }`, 'the editor to close' )
	} )

	await step( 'a stale window is refused, shown the latest list, and saves again', async () => {
		const second = await openTab( chrome )
		await second.go( ADMIN )
		await second.waitFor( `document.querySelector( '#xfacets-panel-swatches tbody tr' )`, 'the second window' )
		await admin.click( `[ ...document.querySelectorAll( '#xfacets-panel-swatches tbody tr' ) ].find( ( tr ) => tr.innerText.includes( 'Navy' ) ).querySelector( 'button' )` )
		await admin.waitFor( panel, 'the editor' )
		await admin.evaluate( setValue( '#xf-swatch-name', 'Navy blue' ) )
		await second.click( `[ ...document.querySelectorAll( '#xfacets-panel-swatches tbody tr' ) ].find( ( tr ) => tr.innerText.includes( 'Zero' ) ).querySelector( '.xkit-delete-link' )` )
		await second.click( button( 'Delete swatch' ) )
		await second.waitFor( `! ${ rows }.includes( 'Zero' )`, 'the deletion in the second window' )
		await admin.click( button( 'Save swatch', panel ) )
		await admin.waitFor( `${ panel }.querySelector( '.xkit-alert--error' )`, 'the stale message' )
		assert.match( await admin.evaluate( `${ panel }.querySelector( '.xkit-alert--error' ).innerText` ), /Swatches changed in another window/ )
		assert.equal( await admin.evaluate( `${ rows }.includes( 'Zero' )` ), false, 'The first window now shows the latest list.' )
		assert.equal( await admin.evaluate( `${ panel }.querySelector( '#xf-swatch-name' ).value` ), 'Navy blue', 'The draft is kept.' )
		await admin.click( button( 'Save swatch', panel ) )
		await admin.waitFor( `! ${ panel } && ${ rows }.includes( 'Navy blue' )`, 'the second save' )
		const library = stored()
		assert.ok( library.swatches.some( ( s ) => 'Navy blue' === s.name ) && ! library.swatches.some( ( s ) => 'Zero' === s.name ), 'Both changes are stored; nothing was lost.' )
		assert.deepEqual( second.exceptions, [] )
	} )

	await step( 'an image is chosen in the WordPress media modal; a trailing space stays part of the value', async () => {
		await admin.click( buttonContaining( 'Add swatch' ) )
		await admin.waitFor( panel, 'the editor' )
		await admin.evaluate( setValue( '#xf-swatch-name', 'Cotton 2' ) )
		await admin.click( `[ ...${ panel }.querySelectorAll( '.xkit-typegrid label' ) ].find( ( l ) => l.innerText.includes( 'Image' ) )` )
		await admin.click( button( 'Choose image', panel ) )
		await admin.waitFor( `document.querySelector( '.media-modal .media-router .active' )`, 'the media modal' )
		// WordPress opens the tab stored in the user's `libraryContent` setting; a merchant on
		// "Upload files" switches to the library (retried while the modal is still settling).
		for ( let i = 0; i < 20 && ! await admin.evaluate( `!! document.querySelector( '.media-modal .attachments .attachment' )` ); i++ ) {
			if ( 'Upload files' === await admin.evaluate( `document.querySelector( '.media-modal .media-router .active' )?.innerText.trim()` ) ) {
				await admin.evaluate( `[ ...document.querySelectorAll( '.media-modal .media-router button' ) ].find( ( b ) => b.innerText.trim() === 'Media Library' )?.click()` )
			}
			await sleep( 250 )
		}
		await admin.waitFor( `document.querySelector( '.media-modal .attachments .attachment' )`, 'the media library', 20000 )
		await admin.click( `document.querySelector( '.media-modal .attachments .attachment' )` )
		await admin.click( `document.querySelector( '.media-modal .media-button-select' )` )
		await admin.waitFor( `${ panel }.querySelector( '.xkit-swatch--large img' )`, 'the chosen image preview' )
		await admin.evaluate( `( () => { const s = ${ panel }.querySelector( '.xkit-swatch-editor__mapping select' ); s.value = 'meta_field'; s.dispatchEvent( new Event( 'change', { bubbles: true } ) ) } )()` )
		await admin.waitFor( `${ panel }.querySelector( '.xkit-swatch-editor__mapping input[list="xf-swatch-meta-keys"]' )`, 'the meta key field' )
		await admin.evaluate( setValue( '.xkit-swatch-editor__mapping input[list="xf-swatch-meta-keys"]', 'xft188_color' ) )
		await admin.evaluate( setValue( '#xf-swatch-value-0', 'White ' ) )
		await admin.click( button( 'Save swatch', panel ) )
		await admin.waitFor( `! ${ panel } && ${ rows }.includes( 'Cotton 2' )`, 'the image swatch' )
		const cotton = stored().swatches.find( ( s ) => 'Cotton 2' === s.name )
		assert.ok( cotton.attachment_id > 0, 'A real attachment ID is stored.' )
		assert.deepEqual( cotton.mappings, [ { source: 'meta_field', field: 'xft188_color', value: 'White ' } ] )
	} )

	await step( 'deleting asks first; Escape closes the editor and returns focus', async () => {
		await admin.click( `[ ...document.querySelectorAll( '#xfacets-panel-swatches tbody tr' ) ].find( ( tr ) => tr.innerText.includes( 'Cotton 2' ) ).querySelector( '.xkit-delete-link' )` )
		assert.match( await admin.evaluate( `[ ...document.querySelectorAll( '#xfacets-panel-swatches tbody tr' ) ].find( ( tr ) => tr.innerText.includes( 'Cotton 2' ) ).innerText` ), /Cancel[\s\S]*Delete swatch/ )
		await admin.click( button( 'Delete swatch' ) )
		await admin.waitFor( `! ${ rows }.includes( 'Cotton 2' )`, 'the deletion' )
		await admin.evaluate( `${ buttonContaining( 'Add swatch' ) }.focus()` )
		await admin.key( 'Enter', 'Enter', 13 )
		await admin.waitFor( panel, 'the editor, opened from the keyboard' )
		await admin.key( 'Escape', 'Escape', 27 )
		await admin.waitFor( `! ${ panel }`, 'the editor to close' )
		assert.match( await admin.evaluate( `document.activeElement?.innerText || ''` ), /Add swatch/ )
	} )

	await step( 'the editor keeps keyboard focus inside, also around the WordPress media modal', async () => {
		await admin.evaluate( `${ buttonContaining( 'Add swatch' ) }.focus()` )
		await admin.key( 'Enter', 'Enter', 13 )
		await admin.waitFor( panel, 'the editor' )
		await admin.waitFor( `document.activeElement?.classList.contains( 'xkit-panel__close' )`, 'focus on the close button' )
		const inside = `${ panel }.contains( document.activeElement )`
		const shiftTab = async () => {
			await admin.send( 'Input.dispatchKeyEvent', { type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9, modifiers: 8 } )
			await admin.send( 'Input.dispatchKeyEvent', { type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9, modifiers: 8 } )
		}
		await shiftTab()
		assert.equal( await admin.evaluate( `document.activeElement?.innerText.trim()` ), 'Save swatch', 'Shift+Tab from the first control wraps to the last.' )
		await admin.key( 'Tab', 'Tab', 9 )
		assert.equal( await admin.evaluate( `document.activeElement?.classList.contains( 'xkit-panel__close' )` ), true, 'Tab from the last control wraps to the first.' )
		for ( let i = 0; i < 25; i++ ) {
			await admin.key( 'Tab', 'Tab', 9 )
			assert.equal( await admin.evaluate( inside ), true, 'Tab ' + ( i + 1 ) + ' stays in the editor.' )
		}
		await admin.evaluate( `document.getElementById( 'xfacets-tab-facets' ).focus()` )
		assert.equal( await admin.evaluate( inside ), true, 'Focus moved to the covered page comes back.' )
		await admin.click( `[ ...${ panel }.querySelectorAll( '.xkit-typegrid label' ) ].find( ( l ) => l.innerText.includes( 'Image' ) )` )
		await admin.click( button( 'Choose image', panel ) )
		// Each media frame adds its own modal to the page; an earlier one stays hidden.
		await admin.waitFor( `!! document.activeElement?.closest( '.media-modal' )`, 'focus in the media modal' )
		for ( let i = 0; i < 6; i++ ) {
			await admin.key( 'Tab', 'Tab', 9 )
			assert.equal( await admin.evaluate( `!! document.activeElement?.closest( '.media-modal' )` ), true, 'The media modal keeps its own focus.' )
		}
		await admin.key( 'Escape', 'Escape', 27 )
		await admin.waitFor( `! [ ...document.querySelectorAll( '.media-modal' ) ].some( ( m ) => m.getClientRects().length )`, 'the media modal to close' )
		assert.ok( await admin.evaluate( `!! ${ panel }` ), 'Escape in the media modal closed only the media modal.' )
		await admin.waitFor( inside, 'focus back in the editor' )
		await admin.key( 'Escape', 'Escape', 27 )
		await admin.waitFor( `! ${ panel }`, 'the editor to close' )
		assert.match( await admin.evaluate( `document.activeElement?.innerText || ''` ), /Add swatch/, 'Focus returns to the opener.' )
	} )

	await step( 'a late suggestion answer for the previous meta key is ignored', async () => {
		const held = []
		let hold = true
		chrome.listen( async ( event ) => {
			if ( event.sessionId !== admin.sessionId || 'Fetch.requestPaused' !== event.method ) return
			if ( hold && ( event.params.request.postData || '' ).includes( 'action=xfacets_swatches_values' ) ) {
				held.push( event.params.requestId )
				return
			}
			await admin.send( 'Fetch.continueRequest', { requestId: event.params.requestId } ).catch( () => null )
		} )
		await admin.send( 'Fetch.enable', { patterns: [ { urlPattern: '*admin-ajax.php*' } ] } )
		try {
			await admin.click( buttonContaining( 'Add swatch' ) )
			await admin.waitFor( panel, 'the editor' )
			await admin.evaluate( `( () => { const s = ${ panel }.querySelector( '.xkit-swatch-editor__mapping select' ); s.value = 'meta_field'; s.dispatchEvent( new Event( 'change', { bubbles: true } ) ) } )()` )
			await admin.waitFor( `${ panel }.querySelector( '.xkit-swatch-editor__mapping input[list="xf-swatch-meta-keys"]' )`, 'the meta key field' )
			await admin.evaluate( setValue( '.xkit-swatch-editor__mapping input[list="xf-swatch-meta-keys"]', 'xft188_color' ) )
			await admin.click( button( 'Suggest values', panel ) )
			for ( let i = 0; i < 100 && ! held.length; i++ ) await sleep( 50 )
			assert.equal( held.length, 1, 'The suggestion request is held.' )
			await admin.evaluate( setValue( '.xkit-swatch-editor__mapping input[list="xf-swatch-meta-keys"]', 'xft188_other' ) )
			hold = false
			await admin.send( 'Fetch.continueRequest', { requestId: held[ 0 ] } )
			await sleep( 1500 )
			assert.deepEqual( await admin.evaluate( `[ ...${ panel }.querySelectorAll( '.xkit-swatch-editor__results code' ) ].map( ( c ) => c.textContent )` ), [], 'The values of xft188_color never appear under xft188_other.' )
			assert.doesNotMatch( await admin.evaluate( `${ panel }.innerText` ), /All stored values were checked\./, 'No completeness is claimed for the new key.' )
			await admin.click( button( 'Suggest values', panel ) )
			await admin.waitFor( `/No matching values found\./.test( ${ panel }.innerText )`, 'the new key\'s own answer' )
			await admin.key( 'Escape', 'Escape', 27 )
			await admin.waitFor( `! ${ panel }`, 'the editor to close' )
		} finally {
			await admin.send( 'Fetch.disable' )
		}
	} )

	await step( 'the facet editor offers only the swatch opt-in, on eligible facets', async () => {
		await admin.click( `document.getElementById( 'xfacets-tab-facets' )` )
		const open = async ( title ) => {
			await admin.click( `[ ...document.querySelectorAll( '.xkit-facet' ) ].find( ( row ) => row.querySelector( '.xkit-facet__title' )?.innerText.trim().startsWith( ${ JSON.stringify( title ) } ) ).querySelector( 'button:not(.is-danger):not([aria-label])' )` )
			await admin.waitFor( panel, 'the facet editor' )
			const text = await admin.evaluate( `${ panel }.innerText` )
			const checked = await admin.evaluate( `${ panel }.querySelector( 'input[aria-labelledby="xf-facet-use-swatches-label"]' )?.checked ?? null` )
			await admin.key( 'Escape', 'Escape', 27 )
			await admin.waitFor( `! ${ panel }`, 'the facet editor to close' )
			return { text, checked }
		}
		const color = await open( 'xft188-color' )
		assert.equal( color.checked, true )
		assert.match( color.text, /Use swatches for mapped values[\s\S]*Display a swatch when a mapping exists\. Other values keep their default appearance\./ )
		assert.match( color.text, /Enable value exclusion/ )
		assert.doesNotMatch( color.text, /Add mapping|Swatch name/, 'No mapping controls in the facet editor.' )
		const tone = await open( 'xft188-tone' )
		assert.equal( tone.checked, true )
		assert.doesNotMatch( tone.text, /Enable value exclusion/, 'Radio: swatches yes, exclusion no.' )
		const plain = await open( 'xft188-plain' )
		assert.equal( plain.checked, false, 'Eligible but opted out.' )
	} )

	await step( 'the real storefront shows swatches on first paint and after a REST refinement', async () => {
		const page = Number( wpEval( 'echo (int) wp_insert_post( array( "post_type" => "page", "post_status" => "publish", "post_title" => "xft188-shop", "post_content" => "[xfacets_filter_form][xfacets_search_results]" ) );' ) )
		const shop = await openTab( chrome )
		await shop.go( ORIGIN + '/?page_id=' + page )
		await shop.waitFor( `document.querySelector( '.facet-xft188-color input.facet-input' )`, 'the facets app' )
		const swatch = ( value ) => `( () => { const row = [ ...document.querySelectorAll( '.facet-xft188-color .facet-row' ) ].find( ( r ) => r.querySelector( 'input' ).value === ${ JSON.stringify( value ) } ); const s = row?.querySelector( '.facet-swatch' ); return s ? getComputedStyle( s ).backgroundColor : null } )()`
		assert.equal( await shop.evaluate( swatch( 'black' ) ), 'rgb(34, 34, 34)', 'First paint: the mapped term has its swatch.' )
		assert.equal( await shop.evaluate( swatch( 'white' ) ), null, 'An unmapped term stays plain.' )
		await shop.click( `[ ...document.querySelectorAll( '.facet-xft188-color .facet-row' ) ].find( ( r ) => r.querySelector( 'input' ).value === 'white' ).querySelector( '.facet-label' )` )
		await shop.waitFor( `new URL( location.href ).searchParams.get( 'f_xft188-color' ) === 'white' && document.querySelector( '.facet-xft188-color input[value="white"]' ).checked`, 'the refinement' )
		await sleep( 500 )
		assert.equal( await shop.evaluate( swatch( 'black' ) ), 'rgb(34, 34, 34)', 'After the REST refinement the swatch is still there.' )
		assert.deepEqual( shop.exceptions, [] )
	} )

	await step( 'no page exception', async () => {
		assert.deepEqual( admin.exceptions, [] )
	} )
} finally {
	const version = await chrome.send( 'Browser.getVersion' ).catch( () => ( {} ) )
	await chrome.close()
	if ( RECEIPTS ) writeFileSync( RECEIPTS, JSON.stringify( { browser: version.product, passed: receipts, failures }, null, 2 ) )
	console.log( ( failures ? 'FAILED ' + failures : 'OK' ) + ' — ' + receipts.length + ' admin checks in ' + ( version.product || 'Chrome' ) )
	process.exitCode = failures ? 1 : 0
}

// XFT-169 admin browser scenario: the shared Search fields editor in the Search Bar tab and in the
// Search facet modal. A real Chrome checks the obsolete Fields URL, the inline editor's focus and
// Escape handling (inside the facet modal too), one save flow per screen, reload persistence and
// that a facet save never changes the Search Bar or another facet.
//
//   XFT_INT_DIR=… runtime.sh search-fields      # leaves the XFT-169 form and Search Bar
//   XFT_INT_DIR=… runtime.sh serve &
//   XFT_INT_DIR=… node tests/integration/facet-usage/search-fields-browser.mjs [screenshot-dir]
//
// All data is synthetic. Uses the Chrome DevTools Protocol over Node's built-in WebSocket.
import assert from 'node:assert/strict'
import { execFileSync, spawn } from 'node:child_process'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = dirname( fileURLToPath( import.meta.url ) )
const RUNTIME = join( HERE, 'runtime.sh' )
const ORIGIN = process.env.XFT_INT_WEB_ORIGIN || 'http://127.0.0.1:19243'
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const SHOTS = process.argv[ 2 ] || ''
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )
const wpEval = ( code ) => execFileSync( RUNTIME, [ 'wp', 'eval', code ], { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim()
const option = () => JSON.parse( wpEval( 'echo wp_json_encode( get_option( "xfacets_es_config" ) );' ) )
const facetFields = ( id ) => JSON.parse( wpEval( `echo wp_json_encode( get_post_meta( ${ Number( id ) }, "_search_fields", true ) );` ) )

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xft169-chrome-' ) )
	const proc = spawn( CHROME, [ '--headless=new', '--remote-debugging-port=0', '--user-data-dir=' + profile, '--no-first-run', '--no-default-browser-check', '--disable-extensions', 'about:blank' ], { stdio: [ 'ignore', 'ignore', 'pipe' ] } )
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
	const send = ( method, p ) => chrome.send( method, p, sessionId )
	const exceptions = []
	chrome.listen( ( event ) => {
		if ( event.sessionId === sessionId && 'Runtime.exceptionThrown' === event.method ) {
			exceptions.push( event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text )
		}
	} )
	await send( 'Page.enable' )
	await send( 'Runtime.enable' )
	await send( 'Emulation.setDeviceMetricsOverride', { width: 1280, height: 1600, deviceScaleFactor: 1, mobile: false } )
	await send( 'Page.addScriptToEvaluateOnNewDocument', { source: 'window.__confirms = []; window.confirm = ( message ) => { window.__confirms.push( String( message ) ); return true };' } )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	const waitFor = ( condition, label, timeout = 15000 ) => evaluate( `new Promise( ( resolve, reject ) => { const end = Date.now() + ${ timeout }; const tick = () => { let ok = false; try { ok = ( ${ condition } ) } catch ( e ) {} ok ? resolve( true ) : ( Date.now() > end ? reject( new Error( ${ JSON.stringify( 'Timed out waiting for ' + label + ': ' ) } + document.body.innerText.slice( 0, 300 ) ) ) : setTimeout( tick, 50 ) ) }; tick() } )` )
	const go = async ( url ) => {
		await send( 'Page.navigate', { url } )
		await sleep( 300 )
		await waitFor( '"complete" === document.readyState', 'page load' )
	}
	const key = async ( name, code, keyCode ) => {
		await send( 'Input.dispatchKeyEvent', { type: 'keyDown', key: name, code, windowsVirtualKeyCode: keyCode } )
		await send( 'Input.dispatchKeyEvent', { type: 'keyUp', key: name, code, windowsVirtualKeyCode: keyCode } )
	}
	const shot = async ( name ) => {
		if ( ! SHOTS ) return
		const { data } = await send( 'Page.captureScreenshot', { format: 'png', captureBeyondViewport: true } )
		writeFileSync( join( SHOTS, name + '.png' ), Buffer.from( data, 'base64' ) )
	}
	return { evaluate, waitFor, go, key, shot, exceptions }
}

// Set a select/input the way a person does, firing the events Vue listens to.
const setValue = ( selector, value ) => `( () => { const el = document.querySelector( ${ JSON.stringify( selector ) } ); el.value = ${ JSON.stringify( value ) }; el.dispatchEvent( new Event( 'input', { bubbles: true } ) ); el.dispatchEvent( new Event( 'change', { bubbles: true } ) ) } )()`
const clickText = ( scope, text ) => `[ ...document.querySelectorAll( ${ JSON.stringify( scope ) } ) ].find( ( el ) => el.innerText.trim().endsWith( ${ JSON.stringify( text ) } ) && ! el.disabled ).click()`
// Each row as "<source value> | <matching mode>".
const rows = ( scope ) => `[ ...document.querySelectorAll( '${ scope } .xkit-fields-table tbody tr' ) ].map( ( tr ) => tr.querySelector( '.xkit-field-name div > span' ).innerText.trim() + ' | ' + tr.querySelectorAll( 'td' )[ 2 ].innerText.trim() )`

let failures = 0
async function step( name, run ) {
	try {
		await run()
		console.log( 'PASS ' + name )
	} catch ( error ) {
		failures++
		console.log( 'FAIL ' + name + '\n  ' + ( error?.message || error ) )
	}
}

const fixture = JSON.parse( wpEval( 'echo wp_json_encode( get_option( "xft169_int_fixture" ) );' ) )
// Start from the state `runtime.sh search-fields` leaves, so the scenario can be repeated.
wpEval( `
	$repository = new XFacets_Search_Config_Repository();
	$settings   = $repository->get()['search_bar'];
	$settings['fields'] = array(
		array( 'source' => 'post_content', 'source_value' => 'post_title', 'weight' => 5, 'match' => 'text' ),
		array( 'source' => 'meta_field', 'source_value' => '_sku', 'weight' => 6, 'match' => 'exact' ),
	);
	$repository->save_search_bar( $settings, 1 );
	update_post_meta( ${ Number( fixture.code ) }, '_search_fields', array( array( 'source' => 'meta_field', 'source_value' => '_sku', 'weight' => 6.0, 'match' => 'exact' ) ) );
	delete_post_meta( ${ Number( fixture.legacy ) }, '_search_fields' );
` )
const ES_ADMIN = ORIGIN + '/wp-admin/admin.php?page=xfacets-elastic-server'
const FORMS_ADMIN = ORIGIN + '/wp-admin/admin.php?page=xfacets-filter-forms'
const BAR = '.xkit-searchbar-admin'
const MODAL = '.xkit-panel[role="dialog"]'

const chrome = await launchChrome()
try {
	const admin = await openTab( chrome )
	await admin.go( ORIGIN + '/wp-login.php' )
	await admin.evaluate( `( () => { document.getElementById( 'user_login' ).value = 'xft141-admin'; document.getElementById( 'user_pass' ).value = 'synthetic-admin-password'; document.getElementById( 'loginform' ).submit() } )()` )
	await sleep( 1500 )

	await step( 'the obsolete Fields URL opens Search Bar with its own Search fields', async () => {
		await admin.go( ES_ADMIN + '&tab=fields' )
		await admin.waitFor( `document.querySelector( '${ BAR } .xkit-search-fields .xkit-fields-table' )`, 'the Search Bar field table' )
		assert.equal( await admin.evaluate( 'new URL( location.href ).searchParams.get( "tab" )' ), 'search-bar', 'The URL was not rewritten to Search Bar.' )
		assert.equal( await admin.evaluate( '[ ...document.querySelectorAll( "[role=tab]" ) ].some( ( tab ) => /^Fields$/.test( tab.innerText.trim() ) )' ), false, 'The standalone Fields tab still exists.' )
		assert.deepEqual( await admin.evaluate( rows( BAR ) ), [ 'post_title | Text', '_sku | Exact' ], 'The Search Bar shows its own fields and modes.' )
		await admin.shot( 'search-bar-fields' )
	} )

	await step( 'the inline editor takes focus, Escape cancels it and focus returns to Add field', async () => {
		await admin.evaluate( clickText( `${ BAR } .xkit-search-fields__actions button`, 'Add field' ) )
		await admin.waitFor( `document.activeElement?.id === 'xfacets-searchbar-fields-editor-source'`, 'focus in the inline editor' )
		assert.equal( await admin.evaluate( 'document.querySelectorAll( "[role=dialog]" ).length' ), 0, 'The field editor must not open a dialog.' )
		await admin.key( 'Escape', 'Escape', 27 )
		await admin.waitFor( `! document.querySelector( '${ BAR } .xkit-field-editor' )`, 'the editor to close' )
		assert.match( await admin.evaluate( 'document.activeElement?.innerText || ""' ), /Add field/, 'Focus did not return to Add field.' )
	} )

	await step( 'unsupported modes are disabled and a Prefix tag field saves with the Search Bar', async () => {
		await admin.evaluate( clickText( `${ BAR } .xkit-search-fields__actions button`, 'Add field' ) )
		await admin.waitFor( `document.querySelector( '#xfacets-searchbar-fields-editor-source' )`, 'the editor' )
		await admin.evaluate( setValue( '#xfacets-searchbar-fields-editor-source', 'post_content' ) )
		await admin.evaluate( setValue( '#xfacets-searchbar-fields-editor-value', 'post_content' ) )
		assert.deepEqual(
			await admin.evaluate( `[ ...document.querySelectorAll( '#xfacets-searchbar-fields-editor-match option' ) ].map( ( o ) => o.value + ':' + o.disabled )` ),
			[ 'text:false', 'exact:true', 'prefix:true' ],
			'Content must offer Text only.'
		)
		await admin.evaluate( setValue( '#xfacets-searchbar-fields-editor-source', 'taxonomy' ) )
		await admin.evaluate( setValue( '#xfacets-searchbar-fields-editor-value', 'product_tag' ) )
		await admin.evaluate( setValue( '#xfacets-searchbar-fields-editor-match', 'prefix' ) )
		await admin.evaluate( setValue( '#xfacets-searchbar-fields-editor-weight', '2' ) )
		await admin.evaluate( `document.querySelector( '${ BAR } .xkit-field-editor__actions .xkit-btn--primary' ).click()` )
		await admin.waitFor( `${ rows( BAR ) }.length === 3`, 'the new row' )
		assert.equal( await admin.evaluate( 'document.querySelector( ".xkit-unsaved-bar" ).classList.contains( "is-dirty" )' ), true, 'The change must wait for the one Search Bar save.' )
		assert.equal( option().search_bar.fields.length, 2, 'Nothing may be saved before Save all changes.' )
		await admin.evaluate( `document.querySelector( '.xkit-unsaved-bar .xkit-btn--primary' ).click()` )
		await admin.waitFor( `! document.querySelector( '.xkit-unsaved-bar' ).classList.contains( 'is-dirty' )`, 'the save' )
		const saved = option().search_bar.fields
		assert.deepEqual( saved[ 2 ], { source: 'taxonomy', source_value: 'product_tag', weight: 2, match: 'prefix' }, 'The Search Bar field was not stored with its mode.' )
		await admin.go( ES_ADMIN + '&tab=search-bar' )
		await admin.waitFor( `${ rows( BAR ) }.length === 3`, 'the reloaded rows' )
		assert.match( ( await admin.evaluate( rows( BAR ) ) )[ 2 ], /Prefix$/, 'The mode did not survive reload.' )
	} )

	const barBefore = JSON.stringify( option() )
	const descBefore = JSON.stringify( facetFields( fixture.desc ) )
	await step( 'inside the facet modal Escape closes only the field editor, and one Save stores the facet', async () => {
		await admin.go( FORMS_ADMIN )
		await admin.waitFor( `[ ...document.querySelectorAll( 'article' ) ].some( ( a ) => /xft169-code/.test( a.innerText ) )`, 'the facet list' )
		await admin.evaluate( `[ ...[ ...document.querySelectorAll( 'article' ) ].find( ( a ) => /xft169-code/.test( a.innerText ) ).querySelectorAll( 'button' ) ].find( ( b ) => 'Edit' === b.innerText.trim() ).click()` )
		await admin.waitFor( `document.querySelector( '${ MODAL } .xkit-search-fields .xkit-fields-table' )`, 'the facet field editor' )
		assert.deepEqual( await admin.evaluate( rows( MODAL ) ), [ '_sku | Exact' ], 'The facet shows only its own field.' )

		await admin.evaluate( clickText( `${ MODAL } .xkit-search-fields__actions button`, 'Add field' ) )
		await admin.waitFor( `document.activeElement?.id === 'xf-facet-search-fields-editor-source'`, 'focus in the facet field editor' )
		assert.equal( await admin.evaluate( 'document.querySelectorAll( "[role=dialog]" ).length' ), 1, 'A second dialog was stacked over the facet modal.' )
		await admin.key( 'Escape', 'Escape', 27 )
		await admin.waitFor( `! document.querySelector( '${ MODAL } .xkit-field-editor' )`, 'the field editor to close' )
		assert.ok( await admin.evaluate( `!! document.querySelector( '${ MODAL }' )` ), 'Escape in the field editor closed the facet modal.' )
		assert.match( await admin.evaluate( 'document.activeElement?.innerText || ""' ), /Add field/, 'Focus did not return inside the modal.' )

		await admin.evaluate( `document.querySelector( '${ MODAL } .xkit-fields-table [aria-label^="Edit"]' ).click()` )
		await admin.waitFor( `document.querySelector( '#xf-facet-search-fields-editor-match' )`, 'the row editor' )
		await admin.evaluate( setValue( '#xf-facet-search-fields-editor-match', 'prefix' ) )
		await admin.shot( 'facet-modal-inline-editor' )
		await sleep( 400 )
		assert.deepEqual(
			await admin.evaluate( `( () => { const panel = document.querySelector( '${ MODAL }' ); const body = panel.querySelector( '.xkit-panel__body' ); return { overflow: body.scrollWidth - body.clientWidth, right: Math.round( panel.getBoundingClientRect().right - document.documentElement.clientWidth ) } } )()` ),
			{ overflow: 0, right: 0 },
			'The inline editor overflows the facet modal.'
		)
		await admin.evaluate( `document.querySelector( '${ MODAL } .xkit-field-editor__actions .xkit-btn--primary' ).click()` )
		await admin.waitFor( `/Prefix/.test( ${ rows( MODAL ) }[ 0 ] )`, 'the edited row' )
		assert.equal( facetFields( fixture.code )[ 0 ].match, 'exact', 'Editing a row must not save the facet.' )
		await admin.shot( 'facet-modal-fields' )
		await admin.evaluate( `[ ...document.querySelectorAll( '${ MODAL } .xkit-panel__foot button' ) ].find( ( b ) => 'Save' === b.innerText.trim() ).click()` )
		await admin.waitFor( `! document.querySelector( '${ MODAL }' )`, 'the modal to close after save' )
		assert.equal( facetFields( fixture.code )[ 0 ].match, 'prefix', 'The facet save did not store the mode.' )
		assert.equal( JSON.stringify( option() ), barBefore, 'Saving a facet changed the Search Bar.' )
		assert.equal( JSON.stringify( facetFields( fixture.desc ) ), descBefore, 'Saving a facet changed another facet.' )
	} )

	await step( 'the facet reloads its own mode, a facet without fields cannot be saved, Escape still closes the modal', async () => {
		await admin.go( FORMS_ADMIN )
		await admin.waitFor( `[ ...document.querySelectorAll( 'article' ) ].some( ( a ) => /xft169-legacy/.test( a.innerText ) )`, 'the facet list' )
		await admin.evaluate( `[ ...[ ...document.querySelectorAll( 'article' ) ].find( ( a ) => /xft169-code/.test( a.innerText ) ).querySelectorAll( 'button' ) ].find( ( b ) => 'Edit' === b.innerText.trim() ).click()` )
		await admin.waitFor( `document.querySelector( '${ MODAL } .xkit-fields-table' )`, 'the facet field table' )
		assert.match( ( await admin.evaluate( rows( MODAL ) ) )[ 0 ], /Prefix$/, 'The facet mode did not survive reload.' )
		await admin.key( 'Escape', 'Escape', 27 )
		await admin.waitFor( `! document.querySelector( '${ MODAL }' )`, 'Escape to close the modal' )

		await admin.evaluate( `[ ...[ ...document.querySelectorAll( 'article' ) ].find( ( a ) => /xft169-legacy/.test( a.innerText ) ).querySelectorAll( 'button' ) ].find( ( b ) => 'Edit' === b.innerText.trim() ).click()` )
		await admin.waitFor( `document.querySelector( '${ MODAL } .xkit-search-fields__empty' )`, 'the empty field list of the legacy facet' )
		await admin.evaluate( `[ ...document.querySelectorAll( '${ MODAL } .xkit-panel__foot button' ) ].find( ( b ) => 'Save' === b.innerText.trim() ).click()` )
		await admin.waitFor( `/At least one search field is required/.test( document.querySelector( '${ MODAL }' ).innerText )`, 'the validation message' )
		assert.equal( facetFields( fixture.legacy ), '', 'An invalid facet was saved.' )
		await admin.shot( 'facet-modal-legacy-empty' )
		await admin.key( 'Escape', 'Escape', 27 )
	} )

	const facetSave = `[ ...document.querySelectorAll( '${ MODAL } .xkit-panel__foot button' ) ].find( ( b ) => 'Save' === b.innerText.trim() )`
	const openCodeFacet = async () => {
		await admin.go( FORMS_ADMIN )
		await admin.waitFor( `[ ...document.querySelectorAll( 'article' ) ].some( ( a ) => /xft169-code/.test( a.innerText ) )`, 'the facet list' )
		await admin.evaluate( `[ ...[ ...document.querySelectorAll( 'article' ) ].find( ( a ) => /xft169-code/.test( a.innerText ) ).querySelectorAll( 'button' ) ].find( ( b ) => 'Edit' === b.innerText.trim() ).click()` )
		await admin.waitFor( `document.querySelector( '${ MODAL } .xkit-fields-table' )`, 'the facet field table' )
	}
	const draftExact = async () => {
		await admin.evaluate( `document.querySelector( '${ MODAL } .xkit-fields-table [aria-label^="Edit"]' ).click()` )
		await admin.waitFor( `document.querySelector( '#xf-facet-search-fields-editor-match' )`, 'the field draft' )
		await admin.evaluate( setValue( '#xf-facet-search-fields-editor-match', 'exact' ) )
	}

	await step( 'facet modal: an open field draft blocks Save; cancel, Escape and close drop it; applying it saves it', async () => {
		assert.equal( facetFields( fixture.code )[ 0 ].match, 'prefix', 'Precondition: the facet is stored as Prefix.' )
		await openCodeFacet()
		await draftExact()
		assert.equal( await admin.evaluate( `${ facetSave }.disabled` ), true, 'The facet Save must be disabled while a field draft is open.' )
		assert.match( await admin.evaluate( `document.querySelector( '${ MODAL } .xkit-panel__foot' ).innerText` ), /Save or cancel the open search field first/, 'The reason must be visible.' )
		await admin.evaluate( `${ facetSave }.click()` )
		await sleep( 400 )
		assert.ok( await admin.evaluate( `!! document.querySelector( '${ MODAL }' )` ), 'A blocked Save must not close the modal.' )
		assert.equal( facetFields( fixture.code )[ 0 ].match, 'prefix', 'A blocked Save must not store anything.' )

		await admin.key( 'Escape', 'Escape', 27 )
		await admin.waitFor( `! document.querySelector( '${ MODAL } .xkit-field-editor' )`, 'Escape to drop the draft' )
		assert.equal( await admin.evaluate( `${ facetSave }.disabled` ), false, 'Save must be available again after Escape.' )
		assert.match( ( await admin.evaluate( rows( MODAL ) ) )[ 0 ], /Prefix$/, 'Escape must not apply the draft.' )

		await draftExact()
		await admin.evaluate( `[ ...document.querySelectorAll( '${ MODAL } .xkit-field-editor__actions button' ) ].find( ( b ) => 'Cancel' === b.innerText.trim() ).click()` )
		await admin.waitFor( `! document.querySelector( '${ MODAL } .xkit-field-editor' ) && ! ${ facetSave }.disabled`, 'Cancel to drop the draft' )
		assert.match( ( await admin.evaluate( rows( MODAL ) ) )[ 0 ], /Prefix$/, 'Cancel must not apply the draft.' )

		await draftExact()
		await admin.evaluate( `document.querySelector( '${ MODAL } .xkit-panel__close' ).click()` )
		await admin.waitFor( `! document.querySelector( '${ MODAL }' )`, 'the modal to close with a draft open' )
		await openCodeFacet()
		assert.equal( await admin.evaluate( `!! document.querySelector( '${ MODAL } .xkit-field-editor' )` ), false, 'A reopened modal must not show a stale draft.' )
		assert.equal( await admin.evaluate( `${ facetSave }.disabled` ), false, 'A reopened modal must not stay blocked.' )
		assert.match( ( await admin.evaluate( rows( MODAL ) ) )[ 0 ], /Prefix$/, 'Closing must not apply the draft.' )

		await draftExact()
		await admin.evaluate( `document.querySelector( '${ MODAL } .xkit-field-editor__actions .xkit-btn--primary' ).click()` )
		await admin.waitFor( `/Exact$/.test( ${ rows( MODAL ) }[ 0 ] ) && ! ${ facetSave }.disabled`, 'the applied draft' )
		await admin.evaluate( `${ facetSave }.click()` )
		await admin.waitFor( `! document.querySelector( '${ MODAL }' )`, 'the modal to close after save' )
		assert.equal( facetFields( fixture.code )[ 0 ].match, 'exact', 'The applied field edit must be stored by the one facet Save.' )
	} )

	const barSave = `document.querySelector( '.xkit-unsaved-bar .xkit-btn--primary' )`
	const barDraft = async ( match ) => {
		await admin.evaluate( `document.querySelector( '${ BAR } .xkit-fields-table [aria-label="Edit Sku"]' ).click()` )
		await admin.waitFor( `document.querySelector( '#xfacets-searchbar-fields-editor-match' )`, 'the Search Bar field draft' )
		await admin.evaluate( setValue( '#xfacets-searchbar-fields-editor-match', match ) )
	}
	await step( 'Search Bar: an open field draft blocks Save all changes; Discard and Cancel drop it; applying it saves it', async () => {
		await admin.go( ES_ADMIN + '&tab=search-bar' )
		await admin.waitFor( `document.querySelector( '${ BAR } .xkit-fields-table' )`, 'the Search Bar fields' )
		const stored = JSON.stringify( option().search_bar.fields )
		await admin.evaluate( setValue( '#xfacets-searchbar-placeholder', 'Find a part' ) )
		await barDraft( 'prefix' )
		assert.equal( await admin.evaluate( `${ barSave }.disabled` ), true, 'Save all changes must be disabled while a field draft is open.' )
		assert.match( await admin.evaluate( `document.querySelector( '.xkit-unsaved-bar' ).innerText` ), /Save or cancel the open search field first/, 'The save bar must say why.' )

		await admin.evaluate( `[ ...document.querySelectorAll( '.xkit-unsaved-bar button' ) ].find( ( b ) => 'Discard' === b.innerText.trim() ).click()` )
		await admin.waitFor( `! document.querySelector( '${ BAR } .xkit-field-editor' ) && ! document.querySelector( '.xkit-unsaved-bar' ).classList.contains( 'is-dirty' )`, 'Discard to drop the draft and the change' )
		assert.equal( await admin.evaluate( `document.querySelector( '#xfacets-searchbar-placeholder' ).value` ), option().search_bar.placeholder, 'Discard must restore the saved settings.' )
		assert.doesNotMatch( await admin.evaluate( `document.querySelector( '.xkit-unsaved-bar' ).innerText` ), /Save or cancel/, 'No stale draft notice may remain after Discard.' )

		await barDraft( 'prefix' )
		await admin.key( 'Escape', 'Escape', 27 )
		await admin.waitFor( `! document.querySelector( '${ BAR } .xkit-field-editor' )`, 'Escape to drop the draft' )
		assert.match( ( await admin.evaluate( rows( BAR ) ) )[ 1 ], /Exact$/, 'Escape must not apply the draft.' )
		assert.equal( JSON.stringify( option().search_bar.fields ), stored, 'Nothing may be saved while drafting.' )

		await barDraft( 'prefix' )
		await admin.evaluate( `document.querySelector( '${ BAR } .xkit-field-editor__actions .xkit-btn--primary' ).click()` )
		await admin.waitFor( `/Prefix$/.test( ${ rows( BAR ) }[ 1 ] ) && ! ${ barSave }.disabled`, 'the applied draft' )
		await admin.evaluate( `${ barSave }.click()` )
		await admin.waitFor( `! document.querySelector( '.xkit-unsaved-bar' ).classList.contains( 'is-dirty' )`, 'the save' )
		assert.equal( option().search_bar.fields[ 1 ].match, 'prefix', 'The applied field edit must be stored by the one Search Bar save.' )
	} )

	await step( 'no uncaught script errors', async () => {
		assert.deepEqual( admin.exceptions, [], 'Uncaught exceptions: ' + admin.exceptions.join( '\n' ) )
	} )
} finally {
	await chrome.close()
}

console.log( failures ? `${ failures } failed` : 'All XFT-169 admin browser checks passed.' )
process.exit( failures ? 1 : 0 )

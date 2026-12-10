// Layout check of the offline Hooks and filters preview in a real headless Chrome (CDP), with
// screenshots. The HTML file is served from this process through request interception; nothing
// is fetched from the network.
//
//   node tests/tools/reference/preview-check.mjs <preview.html> <output-dir>
//
// Checks at 1440px and 390px: no page-level horizontal overflow, every in-page link resolves,
// the availability notice is in the first screen, the advanced section starts collapsed and
// expands, tables and code blocks scroll inside their own box, and the narrow table of contents
// is in the page flow. It proves the offline candidate layout only, not Gutenberg or the theme.
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

const [ , , PREVIEW, OUT ] = process.argv
if ( ! PREVIEW || ! OUT ) {
	console.error( 'Usage: node tests/tools/reference/preview-check.mjs <preview.html> <output-dir>' )
	process.exit( 2 )
}
const HTML = readFileSync( PREVIEW )
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const ORIGIN = 'https://docs.test'
const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) )

async function launchChrome() {
	const profile = mkdtempSync( join( tmpdir(), 'xft194-docs-' ) )
	const proc = spawn( CHROME, [ '--headless=new', '--remote-debugging-port=0', '--user-data-dir=' + profile, '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--hide-scrollbars', 'about:blank' ], { stdio: [ 'ignore', 'ignore', 'pipe' ] } )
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
		await sleep( 300 )
		rmSync( profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 } )
	}
	return { send, listen: ( listener ) => listeners.push( listener ), close }
}

async function openPage( chrome, width, height ) {
	const { targetId } = await chrome.send( 'Target.createTarget', { url: 'about:blank' } )
	const { sessionId } = await chrome.send( 'Target.attachToTarget', { targetId, flatten: true } )
	const send = ( method, params ) => chrome.send( method, params, sessionId )
	const external = []
	chrome.listen( async ( event ) => {
		if ( event.sessionId !== sessionId || 'Fetch.requestPaused' !== event.method ) return
		const url = new URL( event.params.request.url )
		const reply = ( status, type, body ) => send( 'Fetch.fulfillRequest', {
			requestId: event.params.requestId, responseCode: status,
			responseHeaders: [ { name: 'Content-Type', value: type } ], body: Buffer.from( body ).toString( 'base64' ),
		} )
		if ( ORIGIN + '/docs/hooks-and-filters/' === url.origin + url.pathname ) return reply( 200, 'text/html; charset=utf-8', HTML )
		external.push( url.href )
		return reply( 404, 'text/plain', 'offline' )
	} )
	await send( 'Fetch.enable', { patterns: [ { urlPattern: '*' } ] } )
	await send( 'Runtime.enable' )
	await send( 'Page.enable' )
	await send( 'Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 600 } )
	await send( 'Page.navigate', { url: ORIGIN + '/docs/hooks-and-filters/' } )
	const evaluate = async ( expression ) => {
		const { result, exceptionDetails } = await send( 'Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true } )
		if ( exceptionDetails ) throw new Error( exceptionDetails.exception?.description || exceptionDetails.text )
		return result.value
	}
	for ( let i = 0; i < 60 && 'complete' !== await evaluate( 'document.readyState' ).catch( () => '' ); i++ ) await sleep( 50 )
	await sleep( 200 )
	const shot = async ( name ) => {
		const { data } = await send( 'Page.captureScreenshot', { format: 'png' } )
		writeFileSync( join( OUT, name ), Buffer.from( data, 'base64' ) )
		return name
	}
	return { evaluate, shot, external }
}

const LAYOUT = `( () => {
	const ids = new Set( [ ...document.querySelectorAll( '[id]' ) ].map( ( el ) => el.id ) )
	const links = [ ...document.querySelectorAll( 'a[href^="#"]' ) ].map( ( a ) => a.getAttribute( 'href' ).slice( 1 ) )
	const viewport = document.documentElement.clientWidth
	const boxes = [ ...document.querySelectorAll( 'figure.xkit-docs__table, pre.wp-block-code' ) ]
	const visible = boxes.filter( ( el ) => el.checkVisibility() )
	const notice = document.getElementById( 'availability' ).getBoundingClientRect()
	return {
		pageOverflow: document.documentElement.scrollWidth - viewport,
		// What overflows, outside a scroll box: element boxes, then unbroken text lines.
		overflowing: ( () => {
			const found = [ ...document.querySelectorAll( 'body *' ) ]
				.filter( ( el ) => el.getBoundingClientRect().right > viewport + 0.5 && ! el.parentElement.closest( 'figure.xkit-docs__table, pre.wp-block-code' ) )
			const walker = document.createTreeWalker( document.body, NodeFilter.SHOW_TEXT )
			for ( let node = walker.nextNode(); node; node = walker.nextNode() ) {
				const range = document.createRange()
				range.selectNodeContents( node )
				if ( ! node.parentElement.closest( 'figure.xkit-docs__table, pre.wp-block-code' ) && range.getBoundingClientRect().right > viewport + 0.5 ) {
					found.push( node.parentElement )
				}
			}
			return found.slice( 0, 4 ).map( ( el ) => el.tagName + ' ' + ( el.id || el.textContent.slice( 0, 40 ) ) )
		} )(),
		bodyOverflow: document.body.scrollWidth - viewport,
		missingTargets: [ ...new Set( links.filter( ( id ) => ! ids.has( id ) ) ) ],
		links: links.length,
		duplicateIds: document.querySelectorAll( '[id]' ).length - ids.size,
		noticeTop: Math.round( notice.top ), noticeBottom: Math.round( notice.bottom ), viewportHeight: innerHeight,
		boxesOutside: visible.filter( ( el ) => el.getBoundingClientRect().right > viewport + 0.5 ).length,
		boxesNotScrollable: visible.filter( ( el ) => 'auto' !== getComputedStyle( el ).overflowX ).length,
		notScrollableSample: visible.filter( ( el ) => 'auto' !== getComputedStyle( el ).overflowX ).slice( 0, 2 ).map( ( el ) => el.tagName + '.' + el.className + ':' + getComputedStyle( el ).overflowX ),
		scrollingBoxes: visible.filter( ( el ) => el.scrollWidth > el.clientWidth ).length,
		visibleBoxes: visible.length,
		tocPosition: getComputedStyle( document.querySelector( '.xkit-docs__toc' ) ).position,
		detailsOpen: document.querySelector( 'details' ).open,
		advancedVisible: document.getElementById( 'php-xfacets_page_request' ).checkVisibility(),
	}
} )()`

const receipts = { checks: [], screenshots: [] }
const chrome = await launchChrome()
let failed = false
try {
	for ( const [ label, width, height ] of [ [ 'desktop', 1440, 1000 ], [ 'mobile', 390, 844 ] ] ) {
		const page = await openPage( chrome, width, height )
		const before = await page.evaluate( LAYOUT )
		receipts.screenshots.push( await page.shot( label + '-top.png' ) )
		assert.ok( before.pageOverflow <= 0, label + ': the page scrolls horizontally by ' + before.pageOverflow + 'px: ' + before.overflowing.join( ' | ' ) )
		assert.ok( before.bodyOverflow <= 0, label + ': the body is wider than the viewport.' )
		assert.deepEqual( before.missingTargets, [], label + ': links without a target.' )
		assert.equal( before.duplicateIds, 0, label + ': duplicate ids.' )
		assert.ok( before.noticeTop >= 0 && before.noticeBottom <= before.viewportHeight, label + ': the availability notice is not in the first screen.' )
		assert.equal( before.detailsOpen, false, label + ': the advanced section is not collapsed.' )
		assert.equal( before.advancedVisible, false, label + ': advanced entries are visible while collapsed.' )
		assert.equal( before.boxesOutside, 0, label + ': a table or code block overflows the page.' )
		assert.equal( before.boxesNotScrollable, 0, label + ': a table or code block cannot scroll: ' + before.notScrollableSample.join( ', ' ) )
		assert.equal( before.tocPosition, 'desktop' === label ? 'sticky' : 'static', label + ': unexpected table of contents position.' )

		// Follow a table of contents link to the recipes, then open the advanced section.
		await page.evaluate( `location.hash = '#recipes'; true` )
		await sleep( 150 )
		assert.ok( await page.evaluate( `Math.abs( document.getElementById( 'recipes' ).getBoundingClientRect().top ) < 200` ), label + ': the recipes anchor did not scroll into view.' )
		receipts.screenshots.push( await page.shot( label + '-recipes.png' ) )
		await page.evaluate( `document.querySelector( 'details' ).open = true; document.getElementById( 'php-xfacets_page_request' ).scrollIntoView(); true` )
		await sleep( 150 )
		const after = await page.evaluate( LAYOUT )
		receipts.screenshots.push( await page.shot( label + '-advanced-expanded.png' ) )
		assert.equal( after.advancedVisible, true, label + ': the advanced section did not expand.' )
		assert.ok( after.pageOverflow <= 0, label + ': the expanded page scrolls horizontally: ' + after.overflowing.join( ' | ' ) )
		assert.equal( after.boxesOutside, 0, label + ': an expanded table or code block overflows the page.' )
		assert.deepEqual( page.external, [], label + ': the preview requested an external resource.' )
		receipts.checks.push( { viewport: label, width, before, after } )
		console.log( 'PASS', label, JSON.stringify( { links: before.links, visibleBoxes: after.visibleBoxes, scrollingBoxes: after.scrollingBoxes } ) )
	}
} catch ( error ) {
	failed = true
	console.error( 'FAIL', error.message )
} finally {
	await chrome.close()
}
receipts.passed = ! failed
writeFileSync( join( OUT, 'preview-check.json' ), JSON.stringify( receipts, null, 2 ) + '\n' )
process.exit( failed ? 1 : 0 )

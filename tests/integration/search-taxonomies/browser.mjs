// Real built Search Bar, WordPress-generated payload and bootstrap, trusted CDP input.
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { readFileSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
const SCRATCH = process.env.XFT277_SCRATCH
if (!SCRATCH) throw new Error('Set XFT277_SCRATCH to the owned fixture directory.')
const CHROME = process.env.XFT_INT_CHROME || 'google-chrome'
const sleep = ms => new Promise(r => setTimeout(r, ms))
const root = resolve(import.meta.dirname, '../../..')
const bundle = readFileSync(join(root, 'assets/vue/dist/search-bar.min.js'))
const css = readFileSync(join(root, 'assets/css/style.css'))
const payload = JSON.parse(readFileSync(join(SCRATCH, 'payload.json')))
const bars = readFileSync(join(SCRATCH, 'bars.html'), 'utf8')
const page = `<html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/style.css"></head><style>.xfacets-search-bar-app{max-width:640px;margin:0 auto 24px}</style><body style="margin:24px">${bars}<script src="/search-bar.js"></script></body></html>`
async function launchChrome() {
	const profile = mkdtempSync( join( SCRATCH, 'chrome-' ) )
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
	return { send, listen: ( listener ) => listeners.push( listener ), close, profile }
}


const chrome = await launchChrome()
let count = 0
try {
 const {targetId} = await chrome.send('Target.createTarget', {url:'about:blank'})
 const {sessionId} = await chrome.send('Target.attachToTarget', {targetId, flatten:true})
 const send = (method, params={}) => chrome.send(method, params, sessionId)
 const errors = []
 chrome.listen(async event => {
  if(event.sessionId !== sessionId) return
  if(event.method === 'Runtime.exceptionThrown') errors.push(event.params.exceptionDetails.text)
  if(event.method !== 'Fetch.requestPaused') return
  const url = new URL(event.params.request.url)
  let body=page, type='text/html; charset=utf-8'
  if(url.pathname === '/search-bar.js') {body=bundle;type='text/javascript; charset=utf-8'}
  else if(url.pathname === '/style.css') {body=css;type='text/css'}
  else if(url.pathname.includes('search/suggest') || url.searchParams.has('rest_route')) {
    const q=url.searchParams.get('q')||''
    body=JSON.stringify({...payload, query:q, taxonomy_groups: q === '' || q.toLowerCase().includes('alpha') ? payload.taxonomy_groups : [], completions:q ? payload.completions : [], trending:[], featured_products:[]});type='application/json'
  }
  await send('Fetch.fulfillRequest',{requestId:event.params.requestId,responseCode:200,responseHeaders:[{name:'Content-Type',value:type}],body:Buffer.from(body).toString('base64')})
 })
 await send('Fetch.enable',{patterns:[{urlPattern:'*'}]})
 await send('Runtime.enable');await send('Page.enable')
 const evaluate=async expression => {const r=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.text);return r.result.value}
 const key=async (key,code,n) => {for(const type of ['keyDown','keyUp'])await send('Input.dispatchKeyEvent',{type,key,code,windowsVirtualKeyCode:n,...(key==='Enter'?{text:'\r',unmodifiedText:'\r'}:{})})}
 const check=(value,message)=>{assert.ok(value,message);console.log('PASS '+message);count++}
 for(const width of [1280,390]) {
  await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<600})
  await send('Page.navigate',{url:'http://127.0.0.1:18277/?xfacets_q=old&f_other=stale&f_page=5'})
  await sleep(500)
  await evaluate("document.querySelector('input[type=search]').focus()")
  await send('Input.insertText',{text:'Alpha'})
  await sleep(500)
  check(await evaluate("document.querySelectorAll('[role=combobox]').length === 2"),'two independent bars '+width)
  check(await evaluate("document.querySelectorAll('[role=listbox] [role=group]').length >= 3"),'grouped options '+width)
  await key('ArrowDown','ArrowDown',40)
  check(await evaluate("(()=>{const i=document.querySelector('input[type=search]');const o=document.getElementById(i.getAttribute('aria-activedescendant'));return o?.getAttribute('role')==='option' && o.textContent.includes('Alpha') && o.getAttribute('aria-selected')==='true'})()"),'active descendant taxonomy option '+width)
  check(await evaluate("document.documentElement.scrollWidth <= innerWidth"),'no horizontal overflow '+width)
  check(await evaluate("document.querySelectorAll('[role=combobox]')[1].getAttribute('aria-expanded')==='false'"),'second bar stays closed '+width)
  writeFileSync(join(SCRATCH,`storefront-${width}.png`),Buffer.from((await send('Page.captureScreenshot',{format:'png'})).data,'base64'))
  await key('Enter','Enter',13);await sleep(500)
  const url=await evaluate('location.href')
  check(url.includes('f_category=alpha') && !url.includes('xfacets_q=') && !url.includes('f_other=') && !url.includes('f_page='),'Enter fresh mapped destination '+width)
  await send('Page.navigateToHistoryEntry',{entryId:(await send('Page.getNavigationHistory')).entries.at(-2).id});await sleep(500)
  check((await evaluate('location.href')).includes('f_other=stale'),'browser Back '+width)
  await send('Page.reload');await sleep(500)
  await evaluate("document.querySelector('input[type=search]').focus()")
  await send('Input.insertText',{text:'Alpha'});await sleep(500)
  const point=await evaluate("(()=>{const r=document.querySelector('[role=option]').getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2}})()")
  for(const type of ['mouseMoved','mousePressed','mouseReleased']) await send('Input.dispatchMouseEvent',{type,...point,button:'left',clickCount:1})
  await sleep(500)
  check((await evaluate('location.href')).includes('f_category=alpha'),'pointer destination '+width)
 }

 // Ordinary Enter still commits a text search when no option is active.
 await send('Page.navigate',{url:'http://127.0.0.1:18277/'})
 await sleep(500);await evaluate("document.querySelector('input[type=search]').focus()")
 await send('Input.insertText',{text:'Zebra'});await sleep(500)
 await key('Enter','Enter',13);await sleep(500)
 check((await evaluate('location.href')).includes('xfacets_q=Zebra'),'ordinary Enter text search')
 await send('Page.navigate',{url:'http://127.0.0.1:18277/'})
 await sleep(500);await evaluate("document.querySelector('input[type=search]').focus()")
 await send('Input.insertText',{text:'Alpha'});await sleep(500)
 for(let i=0;i<payload.taxonomy_groups.reduce((n,g)=>n+g.items.length,0)+1;i++) await key('ArrowDown','ArrowDown',40)
 await key('Enter','Enter',13);await sleep(500)
 check((await evaluate('location.href')).includes('xfacets_q=Alpha+search'),'completion remains a text search')
 check(errors.length===0,'no browser exceptions')
 writeFileSync(join(SCRATCH,'browser-results.json'),JSON.stringify({passed:count,errors},null,2))
} finally {await chrome.close()}

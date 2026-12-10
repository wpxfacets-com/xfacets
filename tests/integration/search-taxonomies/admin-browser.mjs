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
const bundle = readFileSync(join(root, 'assets/vue/dist/elastic-server-admin.min.js'))
const css = readFileSync(join(root, 'assets/admin/css/xfacets-admin.css'))
const fixture = JSON.parse(readFileSync(join(SCRATCH, 'admin.json')))
let saved=structuredClone(fixture.state.search_bar.settings), saves=0
const esc=s=>s.replaceAll('&','&amp;').replaceAll('"','&quot;')
const page=()=>`<html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{font:13px system-ui;background:#f0f0f1;margin:20px}</style><link rel="stylesheet" href="/admin.css"></head><body><div id="xfacets-admin-elastic-server" data-state="${esc(JSON.stringify({...fixture.state,search_bar:{...fixture.state.search_bar,settings:saved}}))}" data-config="${esc(JSON.stringify(fixture.config))}"></div><script src="/admin.js"></script></body></html>`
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



const chrome=await launchChrome()
let passed=0
try {
 const {targetId}=await chrome.send('Target.createTarget',{url:'about:blank'})
 const {sessionId}=await chrome.send('Target.attachToTarget',{targetId,flatten:true})
 const send=(method,params={})=>chrome.send(method,params,sessionId)
 const errors=[]
 chrome.listen(async event=>{
  if(event.sessionId!==sessionId)return
  if(event.method==='Runtime.exceptionThrown') errors.push(event.params.exceptionDetails.exception?.description||event.params.exceptionDetails.text)
  if(event.method!=='Fetch.requestPaused')return
  const url=new URL(event.params.request.url)
  let body=page(),type='text/html; charset=utf-8'
  if(url.pathname==='/admin.js'){body=bundle;type='text/javascript; charset=utf-8'}
  else if(url.pathname==='/admin.css'){body=css;type='text/css'}
  else if(event.params.request.method==='POST'){
   const params=new URLSearchParams(event.params.request.postData)
   if(params.get('action')==='xfacets_save_search_bar') {saved=JSON.parse(params.get('settings'));saves++;body=JSON.stringify({success:true,data:{search_bar:saved,updated_at:'test'}})}
   else body=JSON.stringify({success:false,data:{message:'offline fixture'}})
   type='application/json'
  }
  await send('Fetch.fulfillRequest',{requestId:event.params.requestId,responseCode:200,responseHeaders:[{name:'Content-Type',value:type}],body:Buffer.from(body).toString('base64')})
 })
 await send('Emulation.setDeviceMetricsOverride',{width:1280,height:1000,deviceScaleFactor:1,mobile:false})
 await send('Fetch.enable',{patterns:[{urlPattern:'*'}]});await send('Runtime.enable');await send('Page.enable')
 const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value}
 const clickText=async text=>{await evaluate(`(()=>{const b=[...document.querySelectorAll('button')].find(b=>b.textContent.trim()===${JSON.stringify(text)});if(!b)throw Error('Missing button '+${JSON.stringify(text)});b.click()})()`);await sleep(150)}
 const check=(value,message)=>{assert.ok(value,message);console.log('PASS '+message);passed++}
 await send('Page.navigate',{url:'http://127.0.0.1:18277/admin'})
 await sleep(800)
 check(await evaluate("document.querySelectorAll('.xkit-sg-group').length > 0"),'group editor mounted')
 await evaluate("document.querySelector('fieldset').parentElement.scrollIntoView({block:'start'})")
 await sleep(100)
 writeFileSync(join(SCRATCH,'admin.png'),Buffer.from((await send('Page.captureScreenshot',{format:'png'})).data,'base64'))
 await clickText('+ Add group')
 check(await evaluate("document.querySelectorAll('.xkit-sg-group').length===2"),'add group')
 await evaluate("(()=>{const e=document.querySelectorAll('fieldset input[type=text]')[1];e.value='Brands';e.dispatchEvent(new Event('input',{bubbles:true}))})()")
 await evaluate(`document.querySelectorAll('button[aria-label^="Move group up:"]')[1].click()`)
 await sleep(150)
 check(await evaluate("document.querySelector('.xkit-sg-group__toggle strong').textContent.trim().startsWith('Brands')"),'reorder group')
 await evaluate("document.querySelector('.xkit-sg-group__head input[type=checkbox]').click()")
 await clickText('Save all changes')
 check(saves===1 && saved.taxonomy_groups[0].title==='Brands' && saved.taxonomy_groups[0].enabled===false,'save payload carries reordered automatic groups')
 await send('Page.reload');await sleep(500)
 check(await evaluate("document.querySelector('.xkit-sg-group__toggle strong').textContent.trim().startsWith('Brands')"),'saved groups reload')
 await clickText('+ Add group');await clickText('Discard')
 check(await evaluate("document.querySelectorAll('.xkit-sg-group').length===2"),'discard restores groups')
 check(!await evaluate("document.body.textContent.includes('Selected terms only')"),'no manual term mode')
 check(errors.length===0,'no admin exceptions: '+errors.join(';'))
 writeFileSync(join(SCRATCH,'admin-browser-results.json'),JSON.stringify({passed,saves},null,2))
} finally {await chrome.close()}

// XFT-81 Query Debugger page layout: temporary adjustments are measured, scoped and restored exactly.
// Run: node --test assets/vue/*.test.mjs
import assert from 'node:assert/strict'
import test from 'node:test'
import { createPageLayout } from './src/query-debugger-layout.mjs'

/** Minimal inline style with values and priorities. */
function style( initial = {} ) {
	const values = new Map( Object.entries( initial ).map( ( [ k, v ] ) => [ k, Array.isArray( v ) ? v : [ v, '' ] ] ) )
	return {
		getPropertyValue: ( p ) => values.get( p )?.[ 0 ] ?? '',
		getPropertyPriority: ( p ) => values.get( p )?.[ 1 ] ?? '',
		setProperty: ( p, v, priority = '' ) => values.set( p, [ v, priority ] ),
		removeProperty: ( p ) => values.delete( p ),
		snapshot: () => Object.fromEntries( values ),
		text: () => [ ...values ].map( ( [ k, [ v, p ] ] ) => `${ k }: ${ v }${ p ? ' !' + p : '' };` ).join( ' ' ),
	}
}

/** An element whose `style` attribute exists once set, like in a browser, until it is removed. */
function element( props, inline = {} ) {
	const el = { style: style( inline ), attribute: Object.keys( inline ).length > 0, ...props }
	const set = el.style.setProperty
	el.style.setProperty = ( ...args ) => {
		el.attribute = true
		set( ...args )
	}
	el.hasAttribute = ( name ) => 'style' === name && el.attribute
	el.getAttribute = ( name ) => ( 'style' === name && el.attribute ? el.style.text() : null )
	el.removeAttribute = ( name ) => {
		if ( 'style' === name ) {
			el.attribute = false
		}
	}
	return el
}

function page( { sidebarPosition = 'sticky', sidebarTop = 80, sidebarZ = 'auto', bodyPadding = '20px', bodyInline = {} } = {} ) {
	const body = element( { parentElement: null, computed: { paddingBottom: bodyPadding, position: 'static' } }, bodyInline )
	const html = element( { parentElement: null, computed: {} } )
	body.parentElement = html
	const sidebar = element( { parentElement: body, computed: { position: sidebarPosition, zIndex: sidebarZ }, getBoundingClientRect: () => ( { top: sidebarTop } ) }, { 'max-height': [ '90vh', 'important' ] } )
	const wrapper = element( { parentElement: sidebar, computed: { position: 'static', zIndex: 'auto' } } )
	const form = element( { parentElement: wrapper, computed: { position: 'static', zIndex: 'auto' } } )
	const win = {
		innerHeight: 714,
		document: { body, documentElement: html, querySelectorAll: () => [ form ] },
		getComputedStyle: ( el ) => {
			// The theme padding is what remains after the module's own inline value is removed.
			if ( el === body ) {
				return { ...body.computed, paddingBottom: body.style.getPropertyValue( 'padding-bottom' ) || bodyPadding }
			}
			return el.computed
		},
	}
	return { win, body, sidebar, form }
}

test( 'docked: body padding adds the panel height and a sticky filter column fits above it', () => {
	const { win, body, sidebar } = page()
	const before = { body: body.style.snapshot(), sidebar: sidebar.style.snapshot() }
	const layout = createPageLayout( win )
	layout.apply( 300, 'docked' )
	assert.equal( body.style.getPropertyValue( 'padding-bottom' ), '320px', 'The theme padding was not kept.' )
	assert.equal( sidebar.style.getPropertyValue( 'max-height' ), `${ 714 - 300 - 80 - 12 }px`, 'The real top offset was not measured.' )
	assert.equal( sidebar.style.getPropertyValue( 'overflow-y' ), 'auto' )
	layout.apply( 400, 'docked' )
	assert.equal( body.style.getPropertyValue( 'padding-bottom' ), '420px', 'Repeated adjustments compounded.' )
	layout.restore()
	assert.deepEqual( { body: body.style.snapshot(), sidebar: sidebar.style.snapshot() }, before, 'Inline styles were not restored exactly.' )
	assert.equal( body.getAttribute( 'style' ), null, 'An empty style attribute was left on the body.' )
	assert.equal( sidebar.getAttribute( 'style' ), 'max-height: 90vh !important;', 'The theme inline style was not kept.' )
	assert.equal( layout.active(), false )
} )

test( 'modal on a phone: no padding, no constraint, the page behind does not scroll; closing restores it', () => {
	const { win, body, sidebar } = page( { bodyInline: { 'overflow-x': [ 'scroll', 'important' ], 'overflow-y': 'auto' } } )
	const before = body.style.snapshot()
	const layout = createPageLayout( win )
	layout.apply( 300, 'docked' )
	layout.apply( 844, 'modal' )
	assert.equal( body.style.getPropertyValue( 'overflow-x' ), 'hidden' )
	assert.equal( body.style.getPropertyValue( 'overflow-y' ), 'hidden' )
	assert.equal( body.style.getPropertyValue( 'padding-bottom' ), '' )
	assert.deepEqual( sidebar.style.snapshot(), { 'max-height': [ '90vh', 'important' ] }, 'A breakpoint change left a constraint behind.' )
	layout.apply( 300, 'docked' )
	assert.deepEqual( { x: body.style.getPropertyValue( 'overflow-x' ), p: body.style.getPropertyPriority( 'overflow-x' ), y: body.style.getPropertyValue( 'overflow-y' ) }, { x: 'scroll', p: 'important', y: 'auto' }, 'Leaving the phone layout did not restore the longhands.' )
	layout.apply( 844, 'modal' )
	layout.apply( 0, 'closed' )
	assert.deepEqual( body.style.snapshot(), before, 'The overflow longhands or their priority were not restored.' )
} )

test( 'a property another script changed while the panel was open is left as that script set it', () => {
	const { win, body, sidebar } = page()
	const layout = createPageLayout( win )
	layout.apply( 300, 'docked' )
	sidebar.style.setProperty( 'overflow-y', 'scroll' )
	body.style.setProperty( 'padding-bottom', '99px' )
	layout.restore()
	assert.equal( sidebar.style.getPropertyValue( 'overflow-y' ), 'scroll', 'An independent change was overwritten.' )
	assert.equal( body.style.getPropertyValue( 'padding-bottom' ), '99px', 'An independent change was overwritten.' )
	assert.deepEqual( sidebar.style.snapshot()[ 'max-height' ], [ '90vh', 'important' ], 'The untouched property was not restored.' )
	assert.equal( layout.active(), false )
} )

test( 'containers in normal flow or stacked above the panel are never touched', () => {
	for ( const options of [ { sidebarPosition: 'static' }, { sidebarPosition: 'fixed', sidebarZ: '999998' } ] ) {
		const { win, sidebar } = page( options )
		const layout = createPageLayout( win )
		layout.apply( 300, 'docked' )
		assert.deepEqual( sidebar.style.snapshot(), { 'max-height': [ '90vh', 'important' ] }, JSON.stringify( options ) )
		layout.restore()
	}
} )

test( 'a container that is not yet stuck keeps a usable minimum height', () => {
	const { win, sidebar } = page( { sidebarTop: 650 } )
	createPageLayout( win ).apply( 300, 'docked' )
	assert.equal( sidebar.style.getPropertyValue( 'max-height' ), '120px' )
} )

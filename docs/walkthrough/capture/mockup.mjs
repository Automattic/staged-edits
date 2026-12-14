#!/usr/bin/env node
// Renders the reader's view of the published post from capture/mockup.html,
// the VIP brand team's "Northgate Daily" live-site mockup, in every text state
// the film shows. The article text is the same text the real captures carry
// (capture/state.json and captures/a1.json), so the editor screens and the
// reader's page agree word for word.
//
//   captures/site-before.png     the published post as it starts
//   captures/site-note.png       after the stock-WordPress save: the unconfirmed
//                                date and the bracketed note, published
//   captures/site-confirmed.png  after the staged update is published, filed
//                                under Transportation by the colleague
//   captures/site.json           element boxes per state, in CSS px
//
// No wp-env needed: this is a static page. Fonts: assets/fonts (Lora, Inter).
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { HERE, OUT, STATE, VIEWPORT } from './lib.mjs';

const require = createRequire( import.meta.url );
const { chromium } = require( '@playwright/test' );

const a1 = JSON.parse( fs.readFileSync( path.join( OUT, 'a1.json' ), 'utf8' ) );
const CONFIRMED = 'Update: The reopening moves to Wednesday. Public works confirmed the date on Friday.';
const { title, p1, p2 } = STATE.post;
const esc = ( s ) => s.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' );
const states = {
	before: { kicker: 'Local news', title, p1: esc( p1 ), p2: esc( p2 ) },
	note: { kicker: 'Local news', title, p1: `${ esc( p1 ) } <span id="update">${ esc( a1.update ) }</span>`, p2: esc( p2 ) },
	confirmed: { kicker: 'Local news · Transportation', title, p1: `${ esc( p1 ) } <span id="update">${ esc( CONFIRMED ) }</span>`, p2: esc( p2 ) },
};

const template = fs.readFileSync( path.join( HERE, 'mockup.html' ), 'utf8' );
const browser = await chromium.launch();
const context = await browser.newContext( { viewport: VIEWPORT, deviceScaleFactor: 2, reducedMotion: 'reduce' } );
const page = await context.newPage();
const boxes = {};
for ( const [ name, s ] of Object.entries( states ) ) {
	const html = template
		.replace( '{{KICKER}}', s.kicker )
		.replace( '{{TITLE}}', esc( s.title ) )
		.replace( '{{P1}}', s.p1 )
		.replace( '{{P2}}', s.p2 );
	const file = path.join( HERE, `.mockup-${ name }.html` );
	fs.writeFileSync( file, html );
	await page.goto( 'file://' + file );
	await page.evaluate( () => document.fonts.ready );
	await page.waitForTimeout( 150 );
	await page.screenshot( { path: path.join( OUT, `site-${ name }.png` ) } );
	const box = async ( sel ) => {
		const b = await page.locator( sel ).first().boundingBox().catch( () => null );
		return b && { x: Math.round( b.x ), y: Math.round( b.y ), w: Math.round( b.width ), h: Math.round( b.height ) };
	};
	// The update sentence is inline and may wrap: its box is the union of its
	// line boxes, which is what a callout around it should cover.
	const update = await page
		.locator( '#update' )
		.first()
		.evaluate( ( el ) => {
			const rs = [ ...el.getClientRects() ];
			if ( ! rs.length ) return null;
			const x = Math.min( ...rs.map( ( r ) => r.left ) ), y = Math.min( ...rs.map( ( r ) => r.top ) );
			const r = Math.max( ...rs.map( ( r ) => r.right ) ), b = Math.max( ...rs.map( ( r ) => r.bottom ) );
			return { x: Math.round( x ), y: Math.round( y ), w: Math.round( r - x ), h: Math.round( b - y ) };
		} )
		.catch( () => null );
	boxes[ name ] = { kicker: await box( '#kicker' ), title: await box( '#title' ), p1: await box( '#p1' ), p2: await box( '#p2' ), update };
	fs.rmSync( file );
	console.log( `captures/site-${ name }.png` );
}
await browser.close();
fs.writeFileSync( path.join( OUT, 'site.json' ), JSON.stringify( { viewport: { ...VIEWPORT, scale: 2 }, boxes }, null, '\t' ) );
console.log( 'captures/site.json' );

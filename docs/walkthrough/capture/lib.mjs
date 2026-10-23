// Shared Playwright plumbing for the walkthrough captures.
//
// Captures are PNG frames at 2x device scale, so the composition can punch in
// to ~2x and stay sharp at 1080p. Nothing here retouches what the browser drew.
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire( import.meta.url );
const { chromium } = require( '@playwright/test' );

export const HERE = path.dirname( fileURLToPath( import.meta.url ) );
export const ROOT = path.resolve( HERE, '..' );
export const OUT = path.join( ROOT, 'captures' );
export const STATE = JSON.parse(
	fs.readFileSync( path.join( HERE, 'state.json' ), 'utf8' )
);

export const VIEWPORT = { width: 1440, height: 900 };

// WP-CLI against one of the two sites: 'dev' (8890) or 'stock' (8891).
export function wpcli( site, args ) {
	const container = site === 'stock' ? 'tests-cli' : 'cli';
	const out = execFileSync( 'npx', [ 'wp-env', 'run', container, 'wp', ...args ], {
		cwd: path.resolve( ROOT, '..', '..' ),
		encoding: 'utf8',
		env: { ...process.env, WP_ENV_PORT: '8890', WP_ENV_TESTS_PORT: '8891' },
		stdio: [ 'ignore', 'pipe', 'pipe' ],
	} );
	return out
		.split( '\n' )
		.filter( ( l ) => ! l.startsWith( 'ℹ' ) && ! l.startsWith( '✔' ) )
		.join( '\n' )
		.trim();
}

// Puts the walkthrough post back to its published starting text.
export function resetPost( site ) {
	const { title, p1, p2 } = STATE.post;
	// The block editor's own serialization (newlines included), so an untouched
	// block compares equal to itself in core's revisions diff.
	const content = `<!-- wp:paragraph -->\n<p>${ p1 }</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>${ p2 }</p>\n<!-- /wp:paragraph -->`;
	wpcli( site, [ 'post', 'update', String( STATE[ site ].postId ), `--post_title=${ title }`, `--post_content=${ content }` ] );
}

// Clicks at the very end of a paragraph's last line, so the caret lands after
// its final character however the text wraps.
export async function caretToEnd( page, locator ) {
	const b = await locator.boundingBox();
	await locator.click( { position: { x: b.width - 2, y: b.height - 6 } } );
	await page.keyboard.press( 'End' );
}

// A box for an element inside the editor canvas iframe, in page CSS px:
// measured inside the frame, plus the iframe's own offset.
export async function canvasBox( page, locator ) {
	const frame = await box( page, 'iframe[name="editor-canvas"]' );
	const r = await locator.evaluate( ( el ) => {
		const b = el.getBoundingClientRect();
		return { x: b.x, y: b.y, w: b.width, h: b.height };
	} );
	return {
		x: Math.round( frame.x + r.x ),
		y: Math.round( frame.y + r.y ),
		w: Math.round( r.w ),
		h: Math.round( r.h ),
	};
}

// Types text into the focused field, one screenshot every `per` characters.
export async function typeFrames( page, seq, text, per = 4 ) {
	for ( let i = 0; i < text.length; i += per ) {
		await page.keyboard.type( text.slice( i, i + per ) );
		await seq.shot( page, `typing ${ Math.min( i + per, text.length ) }/${ text.length }` );
	}
}

export async function readerContext( browser ) {
	return browser.newContext( {
		viewport: VIEWPORT,
		deviceScaleFactor: 2,
		reducedMotion: 'reduce',
	} );
}

export async function openEditor( page, base, id ) {
	await page.goto( `${ base }/wp-admin/post.php?post=${ id }&action=edit` );
	await page.waitForSelector( 'iframe[name="editor-canvas"]' );
	const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
	await canvas.locator( 'p' ).first().waitFor();
	await page.waitForTimeout( 1200 );
	return canvas;
}

export async function openSidebar( page ) {
	const settings = page.getByRole( 'button', { name: 'Settings', exact: true } );
	if ( ( await settings.getAttribute( 'aria-pressed' ) ) !== 'true' ) {
		await settings.click();
	}
	await page.getByRole( 'tab', { name: 'Post' } ).click().catch( () => {} );
	await page.waitForTimeout( 600 );
}

export async function closeSidebar( page ) {
	const close = page.locator( '.interface-complementary-area-header button[aria-label^="Close"]' );
	if ( await close.count() ) {
		await close.first().click();
	}
}

export async function launch() {
	const browser = await chromium.launch();
	const context = await browser.newContext( {
		viewport: VIEWPORT,
		deviceScaleFactor: 2,
		reducedMotion: 'reduce',
	} );
	return { browser, context };
}

export async function login( page, base, user = 'admin', pass = 'password' ) {
	await page.goto( `${ base }/wp-login.php` );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', pass );
	await Promise.all( [
		page.waitForURL( /wp-admin/ ),
		page.click( '#wp-submit' ),
	] );
}

// A numbered frame sequence: shot( 'name' ) writes captures/<seq>/0001.png, …
export function sequence( name ) {
	const dir = path.join( OUT, name );
	fs.rmSync( dir, { recursive: true, force: true } );
	fs.mkdirSync( dir, { recursive: true } );
	let n = 0;
	const log = [];
	return {
		dir,
		async shot( page, note = '' ) {
			n += 1;
			const file = path.join( dir, String( n ).padStart( 4, '0' ) + '.png' );
			await page.screenshot( { path: file } );
			log.push( { frame: n, note } );
			return n;
		},
		done() {
			fs.writeFileSync(
				path.join( dir, 'frames.json' ),
				JSON.stringify( log, null, '\t' )
			);
			return n;
		},
	};
}

export async function still( page, name ) {
	fs.mkdirSync( OUT, { recursive: true } );
	await page.screenshot( { path: path.join( OUT, `${ name }.png` ) } );
}

// Where an element sits, in CSS px of the 1440×900 viewport, so overlays in the
// composition can point at it without guessing.
export async function box( page, selector ) {
	const loc = page.locator( selector ).first();
	if ( ! ( await loc.count() ) ) {
		return null;
	}
	const b = await loc.boundingBox();
	return b && {
		x: Math.round( b.x ),
		y: Math.round( b.y ),
		w: Math.round( b.width ),
		h: Math.round( b.height ),
	};
}

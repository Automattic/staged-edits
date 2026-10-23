// Act 1, "save and surprise": stock WordPress on the 8891 site, where Staged
// Edits is not active.
//
// A reader (logged out) sees the published post. An editor adds an unfinished
// update to it and clicks Save. The reader reloads and the unfinished update is
// what they get. Every frame is a real screenshot; nothing is composited here.
//
// Writes captures/a1-*.png, captures/a1-edit/####.png and captures/a1.json
// (element boxes for the composition's overlays).
import fs from 'node:fs';
import path from 'node:path';
import { launch, login, sequence, still, box, canvasBox, STATE, OUT, resetPost, caretToEnd, closeSidebar } from './lib.mjs';

const { base, postId } = STATE.stock;
const UPDATE =
	'Update: The reopening may slip to Wednesday. [Confirm the new date with public works before this goes out.]';
const CHARS_PER_FRAME = 2;

resetPost( 'stock' );
const { browser, context } = await launch();
const editor = await context.newPage();
const boxes = {};

// The reader's view, before.
const readerCtx = await browser.newContext( {
	viewport: { width: 1440, height: 900 },
	deviceScaleFactor: 2,
	reducedMotion: 'reduce',
} );
const readerPage = await readerCtx.newPage();
const postUrl = `${ base }/?p=${ postId }`;
await readerPage.goto( postUrl );
await readerPage.waitForLoadState( 'networkidle' );
await still( readerPage, 'a1-front-before' );
boxes.frontBefore = {
	title: await box( readerPage, 'h1' ),
	p1: await box( readerPage, '.entry-content p >> nth=0' ),
	p2: await box( readerPage, '.entry-content p >> nth=1' ),
};

// The editor adds an unfinished update.
await login( editor, base );
await editor.goto( `${ base }/wp-admin/post.php?post=${ postId }&action=edit` );
await editor.waitForSelector( 'iframe[name="editor-canvas"]' );
const canvas = editor.frameLocator( 'iframe[name="editor-canvas"]' );
await canvas.locator( 'p', { hasText: 'said Thursday' } ).waitFor();
await closeSidebar( editor );
await editor.waitForTimeout( 1200 );

const seq = sequence( 'a1-edit' );
await seq.shot( editor, 'editor open, published post' );
boxes.editor = {
	save: await box( editor, '.editor-post-publish-button' ),
	p1: null,
	newPara: null,
	snackbar: null,
};

// Caret to the end of the first paragraph; the update is one more sentence
// there. (A separate new paragraph makes core's block diff re-mark every block
// in Act 3's review, which misrepresents a one-sentence change.)
await caretToEnd( editor, canvas.locator( 'p', { hasText: 'said Thursday' } ) );
await seq.shot( editor, 'caret at the end of the first paragraph' );

const TYPED = ' ' + UPDATE;
for ( let i = 0; i < TYPED.length; i += CHARS_PER_FRAME ) {
	await editor.keyboard.type( TYPED.slice( i, i + CHARS_PER_FRAME ) );
	await seq.shot( editor, `typing ${ Math.min( i + CHARS_PER_FRAME, TYPED.length ) }/${ TYPED.length }` );
}
// The edited paragraph (named newPara for the scenes that point at it).
boxes.editor.newPara = await canvasBox( editor, canvas.locator( 'p', { hasText: 'Update: The reopening' } ) );
const typingEnd = await seq.shot( editor, 'typing done' );

// Save. Hold frames for the hover, the click and the "Saving" state.
await editor.hover( '.editor-post-publish-button' );
const hoverFrame = await seq.shot( editor, 'hover Save' );
await editor.click( '.editor-post-publish-button' );
const clickFrame = await seq.shot( editor, 'clicked Save' );
await editor.locator( '.components-snackbar' ).first().waitFor( { timeout: 15000 } );
await editor.waitForTimeout( 300 );
const savedFrame = await seq.shot( editor, 'saved, snackbar' );
boxes.editor.snackbar = await box( editor, '.components-snackbar' );
boxes.editor.snackbarText = await editor.locator( '.components-snackbar' ).first().innerText();
const total = seq.done();

// The reader reloads.
await readerPage.reload();
await readerPage.waitForLoadState( 'networkidle' );
await still( readerPage, 'a1-front-after' );
boxes.frontAfter = {
	title: await box( readerPage, 'h1' ),
	p1: await box( readerPage, '.entry-content p >> nth=0' ),
	update: await box( readerPage, '.entry-content p >> nth=0' ),
	p2: await box( readerPage, '.entry-content p >> nth=1' ),
};

fs.writeFileSync(
	path.join( OUT, 'a1.json' ),
	JSON.stringify(
		{
			viewport: { width: 1440, height: 900, scale: 2 },
			update: UPDATE,
			frames: { total, typingEnd, hoverFrame, clickFrame, savedFrame },
			boxes,
		},
		null,
		'\t'
	)
);
console.log( JSON.stringify( { total, typingEnd, hoverFrame, clickFrame, savedFrame, snackbar: boxes.editor.snackbarText } ) );
await browser.close();

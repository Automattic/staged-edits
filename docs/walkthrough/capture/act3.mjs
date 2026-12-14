// Act 2's payoff and Act 3, one continuous session on the 8890 site with
// Staged Edits active. Every state here is reached through the real UI, in
// order, the way an editor (admin) and a colleague (jordan) would reach it:
//
//   a2s  the same unfinished update, staged; the reader's view unchanged
//   a3   finish it on the staged copy, review it, a colleague changes the
//        category, publish is refused, overwrite and publish, stage and
//        schedule a follow-up, the posts list, WP-CLI, discard
//
// Writes captures/a2s-*, captures/a3-*, their frame sequences, and
// captures/a3.json (boxes in CSS px of the 1440×900 viewport, ids, strings).
import fs from 'node:fs';
import path from 'node:path';
import {
	launch, login, sequence, still, box, canvasBox, typeFrames, readerContext,
	openEditor, openSidebar, closeSidebar, caretToEnd, resetPost, wpcli, STATE, OUT,
} from './lib.mjs';

// The editor's notices, on either markup: WordPress 7.2 replaced the notice
// component, so the container and its text have different classes there.
const NOTICE = '.components-notice, .notices-inline-notices__notice';
const NOTICE_TEXT = '.components-notice__content, .notices-inline-notices__notice';

// "Monday at six", as the narration says: the next Monday after the capture
// was last updated. A date in the past cannot be scheduled.
const SCHEDULE = { year: '2026', month: '12', day: '21' };

const { base, postId: liveId } = STATE.dev;
const A1 = JSON.parse( fs.readFileSync( path.join( OUT, 'a1.json' ), 'utf8' ) );
const CONFIRMED = 'Update: The reopening moves to Wednesday. Public works confirmed the date on Friday.';
const DETOUR = ' Route 12 buses detour via Oak Avenue until Friday.';
const out = { liveId, strings: {}, boxes: {}, frames: {} };
const log = ( k, v ) => { out.strings[ k ] = v; console.log( k, JSON.stringify( v ) ); };

// ---- Clean slate -----------------------------------------------------------
const existing = ( () => {
	try {
		return wpcli( 'dev', [ 'post', 'meta', 'get', String( liveId ), '_staged_edits_staged_copy_id' ] );
	} catch {
		return '';
	}
} )();
if ( existing ) {
	// Trash is the plugin's own discard path from code: it unlinks the pair and
	// deletes the copy at shutdown. A forced delete is refused.
	try {
		wpcli( 'dev', [ 'post', 'delete', existing ] );
	} catch {
		// The copy is already gone; only its pointer is left.
	}
	// The plugin's own repair clears a pointer to a copy that no longer exists.
	wpcli( 'dev', [ 'staged-edits', 'repair', String( liveId ) ] );
}
resetPost( 'dev' );
try {
	// A lock left by an earlier, interrupted run.
	wpcli( 'dev', [ 'post', 'meta', 'delete', String( liveId ), '_edit_lock' ] );
} catch {
	// No lock.
}
wpcli( 'dev', [ 'post', 'term', 'set', String( liveId ), 'category', 'uncategorized', '--by=slug' ] );

const { browser, context } = await launch();
const page = await context.newPage();
const reader = await ( await readerContext( browser ) ).newPage();
const postUrl = `${ base }/?p=${ liveId }`;

async function readerShot( name ) {
	await reader.goto( postUrl );
	await reader.waitForLoadState( 'networkidle' );
	await still( reader, name );
	const ps = await reader.locator( '.entry-content > p' ).count();
	const boxes = [];
	for ( let i = 0; i < ps; i++ ) {
		boxes.push( await box( reader, `.entry-content > p >> nth=${ i }` ) );
	}
	out.boxes[ name ] = { paragraphs: boxes, category: await box( reader, '.taxonomy-category a, .wp-block-post-terms a' ) };
}

// On a staged copy the primary button is the plugin's "Publish changes".
const publishChanges = () => page.locator( '.editor-header' ).getByRole( 'button', { name: 'Publish changes' } ).first();
const bbox = async ( loc ) => {
	const b = await loc.boundingBox();
	return b && { x: Math.round( b.x ), y: Math.round( b.y ), w: Math.round( b.width ), h: Math.round( b.height ) };
};

const waitForCopy = async ( from ) => {
	await page.waitForURL( ( u ) => {
		const m = /post=(\d+)/.exec( u.toString() );
		return m && Number( m[ 1 ] ) !== from;
	}, { timeout: 20000 } );
	await page.waitForSelector( 'iframe[name="editor-canvas"]' );
	await page.locator( NOTICE ).first().waitFor( { timeout: 15000 } );
	await page.waitForTimeout( 1500 );
	return Number( /post=(\d+)/.exec( page.url() )[ 1 ] );
};

// ---- a2s: the same change, staged ------------------------------------------
await readerShot( 'a2s-reader-before' );
await login( page, base );
let canvas = await openEditor( page, base, liveId );
await closeSidebar( page );
let seq = sequence( 'a2s-edit' );
await seq.shot( page, 'live post, Staged Edits active' );
await caretToEnd( page, canvas.locator( 'p', { hasText: 'said Thursday' } ) );
await seq.shot( page, 'caret at the end of the first paragraph' );
await typeFrames( page, seq, ' ' + A1.update, 4 );
out.frames.a2sTypingEnd = await seq.shot( page, 'typed' );
out.boxes.a2sEdit = {
	newPara: await canvasBox( page, canvas.locator( 'p', { hasText: 'Update: The reopening' } ) ),
	button: await box( page, '.editor-post-publish-button' ),
};
log( 'a2sButton', await page.locator( '.editor-post-publish-button' ).innerText() );
await page.hover( '.editor-post-publish-button' );
out.frames.a2sHover = await seq.shot( page, 'hover Stage changes' );
await page.click( '.editor-post-publish-button' );
out.frames.a2sClick = await seq.shot( page, 'clicked' );
const copyId = await waitForCopy( liveId );
out.copyId = copyId;
out.frames.a2sLanded = await seq.shot( page, 'landed on the staged copy' );
out.frames.a2s = seq.done();
log( 'stagedNotice', await page.locator( NOTICE_TEXT ).first().innerText() );
out.boxes.a2sLanded = {
	notice: await box( page, NOTICE ),
	newPara: await canvasBox( page, page.frameLocator( 'iframe[name="editor-canvas"]' ).locator( 'p', { hasText: 'Update: The reopening' } ) ),
	button: await bbox( publishChanges() ),
};
log( 'copyButton', await publishChanges().innerText() );
await readerShot( 'a2s-reader-after' );

// ---- a3-edit: finish the update on the copy ---------------------------------
canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
seq = sequence( 'a3-edit' );
await seq.shot( page, 'on the staged copy' );
const para = canvas.locator( 'p', { hasText: 'Update: The reopening' } );
// Select exactly the unfinished sentence, from the end of the paragraph back.
await caretToEnd( page, para );
for ( let i = 0; i < A1.update.length; i++ ) {
	await page.keyboard.press( 'Shift+ArrowLeft' );
}
out.frames.a3EditSelected = await seq.shot( page, 'paragraph selected' );
await typeFrames( page, seq, CONFIRMED, 4 );
out.frames.a3EditTyped = await seq.shot( page, 'confirmed text typed' );
const saveBtn = page.locator( '.editor-header' ).getByRole( 'button', { name: /^Save/ } ).first();
log( 'copySaveButton', await saveBtn.innerText() );
out.boxes.a3Edit = {
	para: await canvasBox( page, canvas.locator( 'p', { hasText: 'Public works confirmed' } ) ),
	save: await saveBtn.boundingBox().then( ( b ) => b && { x: Math.round( b.x ), y: Math.round( b.y ), w: Math.round( b.width ), h: Math.round( b.height ) } ),
};
await saveBtn.hover();
out.frames.a3EditHover = await seq.shot( page, 'hover Save' );
await saveBtn.click();
out.frames.a3EditClick = await seq.shot( page, 'clicked Save' );
await page.waitForTimeout( 2000 );
out.frames.a3EditSaved = await seq.shot( page, 'saved' );
out.boxes.a3Edit.snackbar = await box( page, '.components-snackbar' );
log( 'copySnackbar', await page.locator( '.components-snackbar' ).first().innerText().catch( () => '' ) );
out.frames.a3Edit = seq.done();
log( 'copyAfterSave', await page.locator( '.editor-header' ).innerText() );
await readerShot( 'a3-reader-still-live' );

// ---- a3-review ----------------------------------------------------------------
await page.keyboard.press( 'Escape' );
await page.keyboard.press( 'Escape' );
await openSidebar( page );
await still( page, 'a3-sidebar' );
out.boxes.a3Sidebar = {
	statusRow: await box( page, '.staged-edits-status-row' ),
	stagedLink: await box( page, '.staged-edits-status-row a' ),
	scheduleRow: await box( page, '.staged-edits-schedule-row' ),
	discard: await page.getByText( 'Discard staged changes', { exact: true } ).first().boundingBox(),
};
const reviewHref = await page.locator( '.staged-edits-status-row a' ).first().getAttribute( 'href' );
await page.goto( reviewHref );
await page.locator( '.editor-revisions-header' ).waitFor( { timeout: 20000 } );
await page.waitForTimeout( 2500 );
await still( page, 'a3-review' );
const rcanvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
out.boxes.a3Review = {
	modified: await canvasBox( page, rcanvas.locator( '.is-revision-modified' ).first() ).catch( () => null ),
	primary: await box( page, '.editor-revisions-header .components-button.is-primary' ),
	header: await box( page, '.editor-revisions-header' ),
};
log( 'reviewPrimary', await page.locator( '.editor-revisions-header .components-button.is-primary' ).first().innerText() );

// ---- a3-colleague: Jordan files the published post under Transportation -----
const cctx = await readerContext( browser );
const colleague = await cctx.newPage();
await login( colleague, base, STATE.colleague.user, STATE.colleague.pass );
await openEditor( colleague, base, liveId );
await openSidebar( colleague );
await still( colleague, 'a3-colleague-open' );
log( 'liveNotice', await colleague.locator( NOTICE_TEXT ).first().innerText() );
const cats = colleague.getByRole( 'button', { name: 'Categories' } );
if ( ( await cats.getAttribute( 'aria-expanded' ) ) === 'false' ) {
	await cats.click();
}
await colleague.getByLabel( 'Transportation' ).scrollIntoViewIfNeeded();
await colleague.getByLabel( 'Transportation' ).check();
await colleague.waitForTimeout( 400 );
await still( colleague, 'a3-colleague-checked' );
out.boxes.a3Colleague = {
	notice: await box( colleague, NOTICE ),
	checkbox: await colleague.getByLabel( 'Transportation' ).boundingBox(),
	save: await box( colleague, '.editor-post-publish-button' ),
};
log( 'colleagueButton', await colleague.locator( '.editor-post-publish-button' ).innerText() );
await colleague.click( '.editor-post-publish-button' );
await colleague.locator( '.components-snackbar' ).first().waitFor( { timeout: 15000 } );
await colleague.waitForTimeout( 400 );
await still( colleague, 'a3-colleague-saved' );
out.boxes.a3Colleague.snackbar = await box( colleague, '.components-snackbar' );
log( 'colleagueSnackbar', await colleague.locator( '.components-snackbar' ).first().innerText() );
await readerShot( 'a3-reader-categorised' );
// Jordan is done and closes the tab. Core's edit lock would otherwise hold the
// published post for its 150 s timeout and block the editor's next visit.
await colleague.close();
try {
	wpcli( 'dev', [ 'post', 'meta', 'delete', String( liveId ), '_edit_lock' ] );
} catch {
	// No lock left to clear.
}

// ---- a3-refused: the editor goes to publish ---------------------------------
await openEditor( page, base, copyId );
await closeSidebar( page );
await publishChanges().hover();
await still( page, 'a3-publish-hover' );
out.boxes.a3Publish = { button: await bbox( publishChanges() ) };
await publishChanges().click();
const dialog = page.getByRole( 'dialog' );
await dialog.waitFor( { timeout: 15000 } );
await page.waitForTimeout( 500 );
await still( page, 'a3-refused' );
log( 'refusedTitle', await dialog.locator( 'h1' ).first().innerText().catch( () => '' ) );
log( 'refusedNotice', await dialog.locator( NOTICE_TEXT ).innerText() );
out.boxes.a3Refused = {
	dialog: await dialog.boundingBox(),
	notice: await dialog.locator( NOTICE ).boundingBox(),
	overwrite: await dialog.getByRole( 'button', { name: 'Overwrite and publish' } ).boundingBox(),
};

// ---- a3-published -------------------------------------------------------------
await dialog.getByRole( 'button', { name: 'Overwrite and publish' } ).click();
await page.waitForURL( new RegExp( `post=${ liveId }` ), { timeout: 20000 } );
await page.waitForSelector( 'iframe[name="editor-canvas"]' );
await page.waitForTimeout( 2500 );
await still( page, 'a3-published' );
log( 'publishedNotices', await page.locator( `${ NOTICE_TEXT }, .components-snackbar` ).allInnerTexts() );
out.boxes.a3Published = { notice: await box( page, NOTICE ), snackbar: await box( page, '.components-snackbar' ) };
await readerShot( 'a3-reader-published' );

// ---- a3-schedule: stage a follow-up and schedule it ---------------------------
canvas = await openEditor( page, base, liveId );
await closeSidebar( page );
seq = sequence( 'a3-sched' );
await seq.shot( page, 'published post, no copy' );
await caretToEnd( page, canvas.locator( 'p', { hasText: 'same day' } ) );
await typeFrames( page, seq, DETOUR, 4 );
out.boxes.a3Sched = {
	para: await canvasBox( page, canvas.locator( 'p', { hasText: 'Oak Avenue' } ) ),
	button: await box( page, '.editor-post-publish-button' ),
};
await page.hover( '.editor-post-publish-button' );
out.frames.a3SchedHover = await seq.shot( page, 'hover Stage changes' );
await page.click( '.editor-post-publish-button' );
const copy2 = await waitForCopy( liveId );
out.copy2Id = copy2;
out.frames.a3SchedLanded = await seq.shot( page, 'second staged copy' );
out.frames.a3Sched = seq.done();
await openSidebar( page );
await page.locator( '.staged-edits-schedule-row__button' ).click();
const pop = page.locator( '.staged-edits-schedule-row__popover' );
await pop.waitFor();
await pop.getByLabel( 'Year', { exact: true } ).fill( SCHEDULE.year );
await pop.getByLabel( 'Year', { exact: true } ).press( 'Tab' );
await pop.getByLabel( 'Month', { exact: true } ).selectOption( SCHEDULE.month );
await pop.getByLabel( 'Day', { exact: true } ).fill( SCHEDULE.day );
await pop.getByLabel( 'Day', { exact: true } ).press( 'Tab' );
await pop.getByLabel( 'Hours', { exact: true } ).fill( '6' );
await pop.getByLabel( 'Hours', { exact: true } ).press( 'Tab' );
await pop.getByLabel( 'Minutes', { exact: true } ).fill( '00' );
await pop.getByLabel( 'Minutes', { exact: true } ).press( 'Tab' );
await pop.getByRole( 'radio', { name: 'AM' } ).click();
await page.waitForTimeout( 300 );
await still( page, 'a3-sched-picker' );
out.boxes.a3Picker = {
	popover: await pop.boundingBox(),
	schedule: await pop.getByRole( 'button', { name: 'Schedule', exact: true } ).boundingBox(),
	row: await box( page, '.staged-edits-schedule-row' ),
};
await pop.getByRole( 'button', { name: 'Schedule', exact: true } ).click();
await page.waitForTimeout( 1500 );
await still( page, 'a3-sched-done' );
log( 'scheduleRow', await page.locator( '.staged-edits-schedule-row' ).innerText() );
log( 'scheduleNotices', await page.locator( NOTICE_TEXT ).allInnerTexts() );
out.boxes.a3SchedDone = { row: await box( page, '.staged-edits-schedule-row' ), notice: await box( page, NOTICE ) };

await page.goto( `${ base }/wp-admin/edit.php?post_type=post` );
await page.locator( `#post-${ liveId }` ).waitFor();
await page.waitForTimeout( 500 );
await still( page, 'a3-postlist' );
log( 'postlistRow', await page.locator( `#post-${ liveId } .row-title, #post-${ liveId } .post-state` ).allInnerTexts() );
out.boxes.a3Postlist = { row: await box( page, `#post-${ liveId }` ), title: await box( page, `#post-${ liveId } .column-title` ) };

// ---- a3-cli ---------------------------------------------------------------------
const table = wpcli( 'dev', [ 'staged-edits', 'list' ] );
fs.writeFileSync( path.join( OUT, 'a3-cli.txt' ), table + '\n' );
out.cli = {
	command: 'wp staged-edits list',
	header: table.split( '\n' )[ 0 ],
	row: table.split( '\n' ).find( ( l ) => l.split( '\t' )[ 0 ] === String( copy2 ) ),
	totalRows: table.split( '\n' ).length - 1,
};
log( 'cli', out.cli );
// The same list as YAML (one field per line, readable on screen), and the
// command's own help. Both verbatim; the scene trims to this post's entry and
// says so on screen.
const yaml = wpcli( 'dev', [ 'staged-edits', 'list', '--format=yaml' ] );
fs.writeFileSync( path.join( OUT, 'a3-cli.yaml' ), yaml + '\n' );
const entries = yaml.split( /\n(?=-\s*$)/m );
out.cli.yamlCommand = 'wp staged-edits list --format=yaml';
out.cli.yamlEntry = entries.find( ( e ) => e.includes( `staged_copy_id: ${ copy2 }` ) );
out.cli.yamlEntries = entries.length;
const help = wpcli( 'dev', [ 'help', 'staged-edits' ] );
fs.writeFileSync( path.join( OUT, 'a3-cli-help.txt' ), help + '\n' );
out.cli.helpCommand = 'wp help staged-edits';
out.cli.help = help.slice( help.indexOf( 'SUBCOMMANDS' ), help.indexOf( 'GLOBAL PARAMETERS' ) ).trimEnd();

// ---- a3-discard -------------------------------------------------------------------
await openEditor( page, base, copy2 );
await openSidebar( page );
await page.getByText( 'Discard staged changes', { exact: true } ).first().hover();
await still( page, 'a3-discard-hover' );
out.boxes.a3Discard = { button: await page.getByText( 'Discard staged changes', { exact: true } ).first().boundingBox() };
await page.getByText( 'Discard staged changes', { exact: true } ).first().click();
await page.waitForTimeout( 2500 );
await still( page, 'a3-discard-confirm' );
log( 'discardConfirmUrl', page.url() );
log( 'discardConfirmText', ( await page.locator( 'body' ).innerText() ).slice( 0, 600 ) );
const permanently = page.getByRole( 'link', { name: 'Discard permanently' } )
	.or( page.getByRole( 'button', { name: 'Discard permanently' } ) );
out.boxes.a3Discard.confirm = await permanently.first().boundingBox().catch( () => null );
const heading = page.getByText( 'Discard staged changes?', { exact: true } ).first();
out.boxes.a3Discard.heading = await heading.boundingBox().catch( () => null );
out.boxes.a3Discard.card = await heading.locator( 'xpath=..' ).boundingBox().catch( () => null );
await permanently.first().click();
await page.waitForLoadState( 'domcontentloaded' );
await page.waitForTimeout( 2500 );
await still( page, 'a3-discarded' );
out.boxes.a3Discarded = { notice: await box( page, '#message, .notice-success, .updated' ) };
log( 'discardedUrl', page.url() );
log( 'discardedText', ( await page.locator( `#wpbody-content, .components-snackbar, ${ NOTICE }` ).first().innerText() ).slice( 0, 400 ) );
await readerShot( 'a3-reader-final' );

fs.writeFileSync( path.join( OUT, 'a3.json' ), JSON.stringify( out, null, '\t' ) );
await browser.close();

// Act 2, the turn: the same post, the same unfinished update, on the 8890 site
// where Staged Edits is active. Captures the editor with the update typed and
// the primary button as the plugin labels it. Nothing is saved here; Act 3
// starts from this state.
import fs from 'node:fs';
import path from 'node:path';
import { launch, login, still, box, STATE, OUT, resetPost, caretToEnd, closeSidebar } from './lib.mjs';

const { base, postId } = STATE.dev;
const UPDATE = JSON.parse( fs.readFileSync( path.join( OUT, 'a1.json' ), 'utf8' ) ).update;

resetPost( 'dev' );
const { browser, context } = await launch();
const editor = await context.newPage();
await login( editor, base );
await editor.goto( `${ base }/wp-admin/post.php?post=${ postId }&action=edit` );
await editor.waitForSelector( 'iframe[name="editor-canvas"]' );
const canvas = editor.frameLocator( 'iframe[name="editor-canvas"]' );
await canvas.locator( 'p', { hasText: 'said Thursday' } ).waitFor();
await closeSidebar( editor );
await editor.waitForTimeout( 1200 );
const button = '.editor-post-publish-button';
await still( editor, 'a2-editor-clean' );
const clean = { label: await editor.locator( button ).innerText(), box: await box( editor, button ) };

await caretToEnd( editor, canvas.locator( 'p', { hasText: 'said Thursday' } ) );
await editor.keyboard.type( ' ' + UPDATE );
await editor.mouse.move( 10, 500 );
await editor.waitForTimeout( 400 );
await still( editor, 'a2-editor-dirty' );
const dirty = { label: await editor.locator( button ).innerText(), box: await box( editor, button ) };

fs.writeFileSync( path.join( OUT, 'a2.json' ), JSON.stringify( { clean, dirty }, null, '\t' ) );
console.log( JSON.stringify( { clean, dirty } ) );
await browser.close();

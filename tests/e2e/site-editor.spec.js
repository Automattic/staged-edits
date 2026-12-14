/**
 * The Site Editor, with the plugin active.
 *
 * Nothing here stages anything. The Site Editor fires the same
 * `enqueue_block_editor_assets` hook the post editor does, and the plugin's
 * stylesheet depends on the post editor's own. That sheet hides every direct
 * child of `#wpbody-content` it does not recognise, the Site Editor's root
 * among them, so loading it there rendered the whole app under
 * `display: none`: an admin bar over a white page, with no error anywhere.
 * Only a browser can see that.
 */

const { test, expect } = require( '@playwright/test' );

test.describe( 'The Site Editor', () => {
	test( 'renders with the plugin active', async ( { page } ) => {
		await page.goto( '/wp-admin/site-editor.php' );

		const root = page.locator( '#site-editor' );

		await expect( root ).toBeVisible();

		const box = await root.boundingBox();

		expect( box.height ).toBeGreaterThan( 200 );
	} );

	test( "does not load the post editor's stylesheet or the plugin's bundle", async ( {
		page,
	} ) => {
		await page.goto( '/wp-admin/site-editor.php' );
		await expect( page.locator( '#site-editor' ) ).toBeVisible();

		await expect( page.locator( '#wp-edit-post-css' ) ).toHaveCount( 0 );
		await expect( page.locator( '#staged-edits-editor-css' ) ).toHaveCount(
			0
		);
		await expect( page.locator( '#staged-edits-editor-js' ) ).toHaveCount(
			0
		);
	} );
} );

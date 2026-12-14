/**
 * The staged copy's own control for publishing at a set time.
 *
 * Everything the control calls already exists and is proven server-side:
 * the route, the merge, every refusal. What this file proves
 * is the one thing a unit suite cannot: that the picker an editor actually
 * touches sends the time they actually chose, and that what the row and the
 * notices say afterwards is what the server actually holds -- not just what
 * the row happens to render.
 */

const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const {
	cleanUp,
	createPublishedPost,
	createStagedCopyFor,
	notice,
	openEditor,
	runDueSchedules,
	scheduleFor,
	scheduledFor,
	showDocumentPanel,
	wp,
	publishButton,
} = require( './helpers' );

const PUBLISHED_TEXT = 'The Summer collection launches in June.';

/**
 * The row's toggle button, wherever it renders.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Object} A locator for the button.
 */
function scheduleToggle( page ) {
	return page.locator( '.staged-edits-schedule-row__button' );
}

/**
 * The open dropdown's own content, scoped so a field label inside it -- Year,
 * Month, Day -- cannot be confused with anything else on the page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Object} A locator for the popover.
 */
function schedulePopover( page ) {
	return page.locator( '.staged-edits-schedule-row__popover' );
}

/**
 * Opens the row's dropdown.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<void>}
 */
async function openSchedule( page ) {
	await showDocumentPanel( page );
	await scheduleToggle( page ).click();
	await schedulePopover( page ).waitFor();
}

/**
 * Sets every field of the open picker to an explicit date and time.
 *
 * Every field, not just the ones that differ from today, because the picker
 * opens showing today: a test that only sets the day risks landing in the
 * past the moment it runs late in the month, or in a different year than it
 * meant to on 31 December.
 *
 * @param {import('@playwright/test').Page} page          The page.
 * @param {Object}                          when          The date and time.
 * @param {number}                          when.year
 * @param {string}                          when.month    Two-digit month, e.g. '03'.
 * @param {number}                          when.day
 * @param {number}                          when.hour12   1-12.
 * @param {number}                          when.minute
 * @param {'AM'|'PM'}                       when.meridiem
 * @return {Promise<void>}
 */
async function fillPicker(
	page,
	{ year, month, day, hour12, minute, meridiem }
) {
	const popover = schedulePopover( page );

	await popover.getByLabel( 'Year' ).fill( String( year ) );
	await popover.getByLabel( 'Year' ).press( 'Tab' );
	await popover.getByLabel( 'Month', { exact: true } ).selectOption( month );
	await popover.getByLabel( 'Day' ).fill( String( day ) );
	await popover.getByLabel( 'Day' ).press( 'Tab' );
	await popover.getByLabel( 'Hours' ).fill( String( hour12 ) );
	await popover.getByLabel( 'Hours' ).press( 'Tab' );
	await popover.getByLabel( 'Minutes' ).fill( String( minute ) );
	await popover.getByLabel( 'Minutes' ).press( 'Tab' );
	await popover.getByRole( 'radio', { name: meridiem } ).click();
}

// The whole run as the revisor: scheduling needs no capability the staged
// copy does not already require, so there is nothing the administrator's
// direct-publish bypass would change about it.
test.use( {
	storageState: path.join(
		process.cwd(),
		'artifacts/storage-states/revisor.json'
	),
} );

test.describe( 'Publishing a staged copy at a set time', () => {
	let liveId;
	let stagedCopyId;

	test.beforeEach( () => {
		liveId = createPublishedPost(
			'Meridian Active, Summer collection',
			PUBLISHED_TEXT
		);
		stagedCopyId = createStagedCopyFor( liveId );
	} );

	test.afterEach( () => {
		cleanUp( liveId );
	} );

	test( 'the row is absent on an ordinary published post', async ( {
		page,
	} ) => {
		const other = createPublishedPost(
			'An ordinary post',
			'Nothing staged.'
		);

		await openEditor( page, other );
		await showDocumentPanel( page );

		await expect( scheduleToggle( page ) ).toHaveCount( 0 );

		cleanUp( other );
	} );

	test( 'the row is absent on the published post that has a copy', async ( {
		page,
	} ) => {
		await openEditor( page, liveId );
		await showDocumentPanel( page );

		await expect( scheduleToggle( page ) ).toHaveCount( 0 );
	} );

	test( 'unscheduled, the row reads Immediately', async ( { page } ) => {
		await openEditor( page, stagedCopyId );
		await showDocumentPanel( page );

		await expect( scheduleToggle( page ) ).toHaveText( 'Immediately' );
	} );

	test( 'scheduling through the picker updates the row and the stored schedule', async ( {
		page,
	} ) => {
		await openEditor( page, stagedCopyId );
		await openSchedule( page );

		const popover = schedulePopover( page );
		const scheduleButton = popover.getByRole( 'button', {
			name: 'Schedule',
			exact: true,
		} );

		await expect( scheduleButton ).toBeEnabled();

		await fillPicker( page, {
			year: 2027,
			month: '03',
			day: 15,
			hour12: 10,
			minute: 30,
			meridiem: 'AM',
		} );

		await scheduleButton.click();
		await expect( schedulePopover( page ) ).toHaveCount( 0 );

		// The rendered label, not just that scheduling succeeded.
		await expect( scheduleToggle( page ) ).toHaveText(
			'March 15, 2027 10:30 am'
		);

		// The stored value, not just what the row renders -- a row that shows
		// a time it never actually sent is exactly the bug this surface can
		// have, and the site's timezone here is UTC, so the picker's 10:30 AM
		// and the stored GMT time are the same clock.
		expect( scheduledFor( stagedCopyId ) ).toBe( '2027-03-15 10:30:00' );
	} );

	test( 'with a time set, the primary button says it publishes now', async ( {
		page,
	} ) => {
		await openEditor( page, stagedCopyId );

		// Unscheduled: the label as it has always been.
		await expect( publishButton( page ) ).toHaveText( 'Publish changes' );

		await openSchedule( page );
		await fillPicker( page, {
			year: 2027,
			month: '03',
			day: 15,
			hour12: 10,
			minute: 30,
			meridiem: 'AM',
		} );
		await schedulePopover( page )
			.getByRole( 'button', { name: 'Schedule', exact: true } )
			.click();
		await expect( schedulePopover( page ) ).toHaveCount( 0 );

		// The schedule is saved by the row's own button. The primary button
		// still publishes immediately, so it has to say so: core trains
		// editors that the primary button is how a schedule is confirmed.
		await expect( publishButton( page ) ).toHaveText(
			'Publish changes now'
		);

		// Clearing the time takes the word away again, in the same session.
		await scheduleToggle( page ).click();
		await schedulePopover( page )
			.getByRole( 'button', { name: 'Clear', exact: true } )
			.click();
		await expect( schedulePopover( page ) ).toHaveCount( 0 );

		await expect( publishButton( page ) ).toHaveText( 'Publish changes' );
	} );

	test( 'a copy that arrives scheduled reads "now" from the first render', async ( {
		page,
	} ) => {
		scheduleFor( stagedCopyId, '2027-03-15T10:30:00Z' );

		await openEditor( page, stagedCopyId );

		await expect( publishButton( page ) ).toHaveText(
			'Publish changes now'
		);
	} );

	test( 'the button that says "now" publishes now', async ( { page } ) => {
		scheduleFor( stagedCopyId, '2027-03-15T10:30:00Z' );

		wp( [
			'post',
			'update',
			String( stagedCopyId ),
			'--post_content=<!-- wp:paragraph --><p>Published ahead of its schedule.</p><!-- /wp:paragraph -->',
		] );

		await openEditor( page, stagedCopyId );
		await expect( publishButton( page ) ).toHaveText(
			'Publish changes now'
		);

		await publishButton( page ).first().click();
		await page.waitForURL( new RegExp( `post=${ liveId }` ) );

		expect(
			wp( [ 'post', 'get', String( liveId ), '--field=post_content' ] )
		).toContain( 'Published ahead of its schedule.' );
	} );

	test( 'the staged-state notice names the scheduled time', async ( {
		page,
	} ) => {
		scheduleFor( stagedCopyId, '2027-03-15T10:30:00Z' );

		await openEditor( page, stagedCopyId );

		await expect(
			notice(
				page,
				'These changes are scheduled to publish on March 15, 2027 10:30 am.'
			)
		).toBeVisible();
	} );

	test( 'the staged-state notice follows a schedule changed in the same session', async ( {
		page,
	} ) => {
		scheduleFor( stagedCopyId, '2027-03-15T10:30:00Z' );

		await openEditor( page, stagedCopyId );

		await expect(
			notice(
				page,
				'These changes are scheduled to publish on March 15, 2027 10:30 am.'
			)
		).toBeVisible();

		// Cleared without a reload -- the row and the notice both read the
		// same in-session state, or the notice keeps naming a time the row
		// no longer shows.
		await openSchedule( page );
		await schedulePopover( page )
			.getByRole( 'button', { name: 'Clear', exact: true } )
			.click();

		await expect( scheduleToggle( page ) ).toHaveText( 'Immediately' );
		await expect(
			notice(
				page,
				'These changes are scheduled to publish on March 15, 2027 10:30 am.'
			)
		).toHaveCount( 0 );

		// Rescheduled to a different time, still without a reload -- the
		// notice must move with it, not keep the value it had at page load.
		await openSchedule( page );

		await fillPicker( page, {
			year: 2028,
			month: '06',
			day: 1,
			hour12: 2,
			minute: 15,
			meridiem: 'PM',
		} );

		await schedulePopover( page )
			.getByRole( 'button', { name: 'Schedule', exact: true } )
			.click();

		await expect( scheduleToggle( page ) ).toHaveText(
			'June 1, 2028 2:15 pm'
		);
		await expect(
			notice(
				page,
				'These changes are scheduled to publish on June 1, 2028 2:15 pm.'
			)
		).toBeVisible();
	} );

	test( 'clearing removes the schedule from the row and the server', async ( {
		page,
	} ) => {
		scheduleFor( stagedCopyId, '2027-03-15T10:30:00Z' );

		await openEditor( page, stagedCopyId );
		await openSchedule( page );

		await schedulePopover( page )
			.getByRole( 'button', { name: 'Clear', exact: true } )
			.click();

		await expect( scheduleToggle( page ) ).toHaveText( 'Immediately' );
		expect( scheduledFor( stagedCopyId ) ).toBe( '' );
	} );

	test( 'a past time is refused, and the row keeps its previous value', async ( {
		page,
	} ) => {
		await openEditor( page, stagedCopyId );
		await openSchedule( page );

		await fillPicker( page, {
			year: 2020,
			month: '01',
			day: 1,
			hour12: 9,
			minute: 0,
			meridiem: 'AM',
		} );

		await schedulePopover( page )
			.getByRole( 'button', { name: 'Schedule', exact: true } )
			.click();

		// The server's own refusal, not a client-side guess at the same rule.
		await expect(
			page.locator( '.components-snackbar' ).filter( {
				hasText: 'already passed',
			} )
		).toBeVisible();

		await expect( scheduleToggle( page ) ).toHaveText( 'Immediately' );
		expect( scheduledFor( stagedCopyId ) ).toBe( '' );
	} );

	test( "the published post's notice names the time, and the locked-fields sentence is unchanged", async ( {
		page,
	} ) => {
		scheduleFor( stagedCopyId, '2027-03-15T10:30:00Z' );

		await openEditor( page, liveId );

		await expect(
			notice(
				page,
				'Those changes are scheduled to publish on March 15, 2027 10:30 am.'
			)
		).toBeVisible();

		// The sentence two other suites locate this notice by,
		// still present and still exact.
		await expect(
			notice( page, 'locked here until those changes' )
		).toBeVisible();
	} );

	test( 'the posts list shows the scheduled state', async ( { page } ) => {
		scheduleFor( stagedCopyId, '2027-03-15T10:30:00Z' );

		await page.goto( '/wp-admin/edit.php' );

		const row = page.locator( `#post-${ liveId }` );

		await expect( row ).toContainText( 'Staged changes' );
		await expect( row ).toContainText( 'Scheduled' );
	} );

	test( 'a refused run shows on the copy, on the published post, and in the posts list', async ( {
		page,
	} ) => {
		// Scheduled to fire almost immediately, then the published post
		// changes before it does -- the same shape the server's own tests
		// use, arranged here through the CLI so this test is about what the
		// editor shows afterwards, not about reproducing drift by hand.
		const soon = new Date( Date.now() + 5_000 ).toISOString();
		scheduleFor( stagedCopyId, soon );

		wp( [
			'post',
			'update',
			String( liveId ),
			'--post_category=1',
			'--tags_input=drift',
		] );

		await new Promise( ( resolve ) => setTimeout( resolve, 7_000 ) );
		runDueSchedules();

		expect( scheduledFor( stagedCopyId ) ).toBe( '' );

		await openEditor( page, stagedCopyId );

		await expect(
			notice( page, 'The published post changed first' )
		).toBeVisible();

		// The ordinary drift notice would say a near-duplicate of the same
		// fact; it must not also be showing.
		await expect(
			notice(
				page,
				'Someone changed the published post after these edits were staged'
			)
		).toHaveCount( 0 );

		await page.goto( '/wp-admin/edit.php' );

		const row = page.locator( `#post-${ liveId }` );

		await expect( row ).toContainText( 'Staged changes' );
		await expect( row ).toContainText( 'Schedule stopped' );
	} );

	test( 'rescheduling after a refused run clears the refusal warning in the same session', async ( {
		page,
	} ) => {
		const soon = new Date( Date.now() + 5_000 ).toISOString();
		scheduleFor( stagedCopyId, soon );

		wp( [
			'post',
			'update',
			String( liveId ),
			'--post_category=1',
			'--tags_input=drift',
		] );

		await new Promise( ( resolve ) => setTimeout( resolve, 7_000 ) );
		runDueSchedules();

		await openEditor( page, stagedCopyId );

		await expect(
			notice( page, 'The published post changed first' )
		).toBeVisible();

		await openSchedule( page );
		await fillPicker( page, {
			year: 2028,
			month: '06',
			day: 1,
			hour12: 2,
			minute: 15,
			meridiem: 'PM',
		} );
		await schedulePopover( page )
			.getByRole( 'button', { name: 'Schedule', exact: true } )
			.click();

		await expect( scheduleToggle( page ) ).toHaveText(
			'June 1, 2028 2:15 pm'
		);

		// The server cleared the refusal with that schedule; a warning that
		// the changes "were not published" beside a promise that they will
		// be is the contradiction this guards against.
		await expect(
			notice( page, 'The published post changed first' )
		).toHaveCount( 0 );

		// The published post is still ahead of these edits, so the ordinary
		// drift warning -- suppressed only while the refusal said it -- is
		// back, in its category-and-tags wording.
		await expect(
			notice(
				page,
				'The published post was updated after these edits were staged'
			)
		).toBeVisible();
	} );
} );

test.describe( 'Scheduling from a different timezone than the site', () => {
	// An editor on the far side of the world from the site they are editing.
	// The picker has to show, and return, the site's clock: the server reads
	// a time with no offset as site time. Before WordPress 7.0 the picker
	// worked in the browser's clock unless it was handed a timezoneless
	// string, so a time changed in it landed hours away from what was on
	// screen. The plugin now always hands it the site's wall-clock reading.
	test.use( { timezoneId: 'Pacific/Auckland' } );

	let liveId;
	let stagedCopyId;

	test.beforeEach( () => {
		wp( [ 'option', 'update', 'timezone_string', 'America/New_York' ] );

		liveId = createPublishedPost(
			'Meridian Active, Summer collection',
			PUBLISHED_TEXT
		);
		stagedCopyId = createStagedCopyFor( liveId );
	} );

	test.afterEach( () => {
		cleanUp( liveId );

		// Back to what every other spec assumes.
		wp( [ 'option', 'update', 'timezone_string', '' ] );
		wp( [ 'option', 'update', 'gmt_offset', '0' ] );
	} );

	test( 'the picker opens on the site clock, and a changed time is stored on it', async ( {
		page,
	} ) => {
		// 15:00 UTC on a day New York is on daylight time: 11:00 am there,
		// and 4:00 am the next day in Auckland.
		scheduleFor( stagedCopyId, '2027-03-15T15:00:00Z' );

		await openEditor( page, stagedCopyId );
		await openSchedule( page );

		const popover = schedulePopover( page );

		await expect( popover.getByLabel( 'Hours' ) ).toHaveValue( '11' );
		await expect( popover.getByLabel( 'Day' ) ).toHaveValue( '15' );

		// Touch one field, which is what used to move the whole time onto
		// the browser's clock.
		await popover.getByLabel( 'Minutes' ).fill( '30' );
		await popover.getByLabel( 'Minutes' ).press( 'Tab' );

		await popover
			.getByRole( 'button', { name: 'Change', exact: true } )
			.click();
		await expect( schedulePopover( page ) ).toHaveCount( 0 );

		// 11:30 am New York, which is what the picker showed.
		expect( scheduledFor( stagedCopyId ) ).toBe( '2027-03-15 15:30:00' );
	} );

	test( 'the untouched default is the next full hour on the site clock', async ( {
		page,
	} ) => {
		await openEditor( page, stagedCopyId );
		await openSchedule( page );

		const popover = schedulePopover( page );

		await expect( popover.getByLabel( 'Minutes' ) ).toHaveValue( '00' );

		await popover
			.getByRole( 'button', { name: 'Schedule', exact: true } )
			.click();
		await expect( schedulePopover( page ) ).toHaveCount( 0 );

		const stored = new Date(
			scheduledFor( stagedCopyId ).replace( ' ', 'T' ) + 'Z'
		);
		const ahead = stored.getTime() - Date.now();

		// Within the next hour, on the hour: not shifted by the gap between
		// the editor's zone and the site's.
		expect( ahead ).toBeGreaterThan( 0 );
		expect( ahead ).toBeLessThanOrEqual( 60 * 60 * 1000 + 5000 );
		expect( stored.getUTCMinutes() ).toBe( 0 );
	} );
} );

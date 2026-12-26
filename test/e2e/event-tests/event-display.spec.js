const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { openAs } = require( '../helpers/people' );
const { createEvent } = require( '../helpers/rsvp-event' );
const { save } = require( '../helpers/schedule-editor' );

/**
 * What a visitor sees of an event.
 */
test.describe( 'Event display', () => {
	let requestUtils;
	let eventId;

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
	} );

	test.beforeEach( () => {
		eventId = null;
	} );

	test.afterEach( async () => {
		if ( eventId ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );

	test.afterAll( () => requestUtils.request.dispose() );

	test( 'shows a visitor when the event is, and offers it for their calendar', async ( { browser } ) => {
		eventId = await createEvent( requestUtils, {
			title: `Event display ${ Date.now() }`,
			content: '<!-- wp:gatherpress/event-date /-->',
		} );

		const context = await browser.newContext( {
			baseURL: test.info().project.use.baseURL,
			storageState: { cookies: [], origins: [] },
		} );
		const page = await context.newPage();
		const day = new Date( Date.now() + ( 7 * 24 * 60 * 60 * 1000 ) ).toLocaleDateString( 'en-US', {
			dateStyle: 'long',
			timeZone: 'UTC',
		} );

		await page.goto( `/?p=${ eventId }` );
		await expect( page.locator( '.wp-block-gatherpress-event-date' ) ).toHaveText(
			new RegExp( `^\\s*${ day } 6:00 pm to 8:00 pm E[SD]T\\s*$` ),
		);

		const response = await context.request.get( new URL( 'ical/', page.url() ).href );
		const calendar = await response.text();

		expect( response.headers()[ 'content-type' ] ).toContain( 'text/calendar' );
		expect( calendar ).toMatch( /DTSTART[^\r\n]*T180000|DTSTART:\d{8}T2[23]0000Z/ );

		await context.close();
	} );

	// The time zone in the end format is left out, since the start has it (#3035).
	test( 'leaves no empty brackets where the end time drops its time zone', async ( { page, browser } ) => {
		eventId = await createEvent( requestUtils, {
			title: `Event format ${ Date.now() }`,
			content: '<!-- wp:gatherpress/event-date {"showTimezone":"no"} /-->',
		} );

		await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );

		const block = page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByRole( 'document', { name: 'Block: Event Date' } );

		await block.click();

		for ( const name of [ 'Start date format', 'End date format' ] ) {
			await page.getByRole( 'combobox', { name } ).selectOption( { label: 'Custom…' } );
			await page.getByRole( 'textbox', { name: 'Custom format' } ).last().fill( 'F j, Y g:i a (T)' );
		}

		await expect( block ).toHaveText( / to 8:00 pm\s*$/ );
		await save( page );

		const visitor = await openAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }` );

		await expect( visitor.locator( '.wp-block-gatherpress-event-date' ) ).toHaveText(
			/ 6:00 pm \(E[SD]T\) to 8:00 pm\s*$/,
		);
		await visitor.context().close();
	} );
} );

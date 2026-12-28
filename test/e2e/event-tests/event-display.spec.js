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

	test( "gives a password-protected venue's calendar feed only with its password", async ( { browser } ) => {
		const title = `Members night ${ Date.now() }`;
		const venue = await requestUtils.rest( {
			path: '/wp/v2/gatherpress_venues',
			method: 'POST',
			data: { title: `Clubhouse ${ Date.now() }`, status: 'publish', password: 'open-sesame' },
		} );

		let page;

		try {
			const [ { id: termId } ] = await requestUtils.rest( {
				path: '/wp/v2/_gatherpress_venue',
				params: { slug: `_${ venue.slug }` },
			} );

			eventId = await createEvent( requestUtils, { title, content: '' } );
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'POST',
				data: { _gatherpress_venue: [ termId ] },
			} );

			page = await openAs( browser, test.info().project.use.baseURL, venue.link );
			const feed = new URL( 'feed/ical/', venue.link ).href;
			const locked = await page.context().request.get( feed );

			expect( locked.status(), 'The feed without the password' ).toBe( 404 );
			expect( await locked.text() ).not.toContain( title );

			await page.getByLabel( 'Password' ).fill( 'open-sesame' );
			await page.getByRole( 'button', { name: 'Enter' } ).click();
			await expect( page.getByLabel( 'Password' ) ).toHaveCount( 0 );

			const opened = await page.context().request.get( feed );

			expect( opened.status(), 'The feed with the password' ).toBe( 200 );
			expect( await opened.text() ).toContain( `SUMMARY:${ title }` );
		} finally {
			await page?.context().close();
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_venues/${ venue.id }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );
} );

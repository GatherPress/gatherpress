const { readFile } = require( 'node:fs/promises' );
const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { createPerson, deletePerson, openAs } = require( '../helpers/people' );
const { createEvent } = require( '../helpers/rsvp-event' );
const { createVenue } = require( '../helpers/venue' );

/**
 * A saved dropdown item that links to a calendar.
 *
 * @since TBD
 *
 * @param {string} href The link's placeholder.
 * @param {string} name The calendar's name.
 *
 * @return {string} The block's markup.
 */
const calendarItem = ( href, name ) =>
	'<!-- wp:gatherpress/dropdown-item -->' +
	`<div class="wp-block-gatherpress-dropdown-item"><a href="${ href }">${ name }</a></div>` +
	'<!-- /wp:gatherpress/dropdown-item -->';

/**
 * A saved Add to Calendar block.
 *
 * @since TBD
 *
 * @param {string} label The button's label.
 * @param {string} id    The dropdown's ID.
 *
 * @return {string} The block's markup.
 */
const addToCalendar = ( label, id ) =>
	'<!-- wp:gatherpress/add-to-calendar --><div class="wp-block-gatherpress-add-to-calendar">' +
	`<!-- wp:gatherpress/dropdown ${ JSON.stringify( { label, dropdownId: id } ) } -->` +
	'<div class="wp-block-gatherpress-dropdown">' +
	`<a href="#" class="wp-block-gatherpress-dropdown__trigger">${ label }</a>` +
	'<div class="wp-block-gatherpress-dropdown__menu">' +
	calendarItem( '#gatherpress-google-calendar', 'Google Calendar' ) +
	calendarItem( '#gatherpress-ical-calendar', 'iCal' ) +
	calendarItem( '#gatherpress-outlook-calendar', 'Outlook' ) +
	'</div></div><!-- /wp:gatherpress/dropdown -->' +
	'</div><!-- /wp:gatherpress/add-to-calendar -->';

/**
 * The Add to calendar menu, for a visitor with and without JavaScript (#3006).
 *
 * The event has two menus, since the page loads again to open one without
 * JavaScript and has to open the right one.
 */
test.describe( 'Add to calendar menu', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	let requestUtils;
	let eventId;

	const trigger = ( page, name ) => page.getByRole( 'button', { name, exact: true } );
	const links = ( page ) => page.getByRole( 'link', { name: 'Google Calendar' } );

	test.beforeAll( async ( {}, testInfo ) => {
		const { baseURL } = testInfo.project.use;

		requestUtils = await RequestUtils.setup( { baseURL } );

		const day = new Date( Date.now() + ( 7 * 24 * 60 * 60 * 1000 ) ).toISOString().slice( 0, 10 );
		const { id } = await requestUtils.rest( {
			path: '/wp/v2/gatherpress_events',
			method: 'POST',
			data: {
				title: 'Calendar menu event',
				status: 'publish',
				content:
					addToCalendar( 'Add to calendar', 'first-menu' ) +
					addToCalendar( 'Save the date', 'second-menu' ),
				meta: {
					gatherpress_datetime: JSON.stringify( {
						dateTimeStart: `${ day } 19:00:00`,
						dateTimeEnd: `${ day } 20:00:00`,
						timezone: 'America/New_York',
					} ),
				},
			},
		} );

		eventId = id;
	} );

	test.afterAll( async () => {
		if ( eventId ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );

	test.describe( 'without JavaScript', () => {
		test.use( { javaScriptEnabled: false } );

		test( 'opens and closes with a click', async ( { page } ) => {
			await page.goto( `/?p=${ eventId }` );
			await expect( trigger( page, 'Add to calendar' ) ).toHaveAttribute( 'aria-expanded', 'false' );
			await expect( links( page ) ).toHaveCount( 0 );

			await trigger( page, 'Add to calendar' ).click();

			await expect( trigger( page, 'Add to calendar' ) ).toHaveAttribute( 'aria-expanded', 'true' );
			await expect( links( page ) ).toBeVisible();
			await expect( links( page ) ).toHaveAttribute( 'href', /google/ );

			await trigger( page, 'Add to calendar' ).click();

			await expect( trigger( page, 'Add to calendar' ) ).toHaveAttribute( 'aria-expanded', 'false' );
			await expect( links( page ) ).toHaveCount( 0 );
		} );

		test( 'opens from the keyboard and leaves focus at the button', async ( { page } ) => {
			await page.goto( `/?p=${ eventId }` );
			await trigger( page, 'Add to calendar' ).press( 'Enter' );
			await expect( links( page ) ).toBeVisible();

			// The next Tab goes on from the button, into its menu.
			await page.keyboard.press( 'Tab' );
			await expect( links( page ) ).toBeFocused();
		} );

		test( 'opens only the menu that was asked for', async ( { page } ) => {
			await page.goto( `/?p=${ eventId }` );
			await trigger( page, 'Save the date' ).click();

			await expect( trigger( page, 'Save the date' ) ).toHaveAttribute( 'aria-expanded', 'true' );
			await expect( trigger( page, 'Add to calendar' ) ).toHaveAttribute( 'aria-expanded', 'false' );
			await expect( links( page ) ).toHaveCount( 1 );
		} );
	} );

	test( 'with JavaScript, a menu the page loaded open closes and opens without another load', async ( {
		page,
	} ) => {
		await page.goto( `/?p=${ eventId }` );

		const url = await trigger( page, 'Add to calendar' ).getAttribute( 'href' );

		await page.goto( url );

		// The script has taken the menu over once the query arg is gone.
		await expect( page ).not.toHaveURL( /gatherpress_dropdown=/ );
		await expect( links( page ) ).toBeVisible();

		await page.evaluate( () => {
			window.gatherpressSamePage = true;
		} );
		await page.keyboard.press( 'Escape' );
		await expect( links( page ) ).toHaveCount( 0 );

		await trigger( page, 'Add to calendar' ).click();
		await expect( links( page ) ).toBeVisible();

		await trigger( page, 'Add to calendar' ).click();
		await expect( links( page ) ).toHaveCount( 0 );
		expect( await page.evaluate( () => window.gatherpressSamePage ) ).toBe( true );
	} );

	// Printed text used to go out in front of the file, and cut off its end (#3004).
	test.describe( 'while another plugin prints text', () => {
		const setPrintOutput = ( status ) =>
			requestUtils.rest( {
				path: '/wp/v2/plugins/gatherpress-e2e-print-output/print-output',
				method: 'PUT',
				data: { status },
			} );

		test.beforeAll( () => setPrintOutput( 'active' ) );
		test.afterAll( () => setPrintOutput( 'inactive' ) );

		for ( const name of [ 'iCal', 'Outlook' ] ) {
			test( `the ${ name } download has only the calendar`, async ( { page } ) => {
				const response = await page.goto( `/?p=${ eventId }` );

				expect( await response.text(), 'The page keeps the text' ).toContain( 'printed by another plugin' );

				await trigger( page, 'Add to calendar' ).click();

				const [ download ] = await Promise.all( [
					page.waitForEvent( 'download' ),
					page.getByRole( 'link', { name, exact: true } ).click(),
				] );
				const calendar = await readFile( await download.path(), 'utf8' );

				expect( download.suggestedFilename() ).toMatch( /\.ics$/ );
				expect( calendar ).toMatch( /^BEGIN:VCALENDAR\r\n/ );
				expect( calendar ).toContain( 'SUMMARY:Calendar menu event' );
				expect( calendar ).toMatch( /END:VCALENDAR\s*$/ );
				expect( calendar ).not.toContain( 'by another plugin' );
			} );
		}
	} );
} );

/**
 * What a visitor's calendar gets, from an event an author wrote (#3005).
 *
 * WordPress stores an author's `&` and `>` as HTML entities, and an
 * administrator's as typed, so only an author's names test the difference.
 */
test.describe( 'Calendar output', () => {
	let requestUtils;
	let author;
	let authorUtils;

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
	} );

	test.beforeEach( async () => {
		author = await createPerson( requestUtils, 'Author' );
		await requestUtils.rest( {
			path: `/wp/v2/users/${ author.id }`,
			method: 'POST',
			data: { roles: [ 'author' ] },
		} );
		authorUtils = await RequestUtils.setup( { baseURL: test.info().project.use.baseURL, user: author } );
	} );

	test.afterEach( async () => {
		await authorUtils.request.dispose();
		// Deletes the author's event and venue too.
		await deletePerson( requestUtils, author.id );
	} );

	test.afterAll( () => requestUtils.request.dispose() );

	test( 'has the names as the site shows them', async ( { browser } ) => {
		const suffix = Date.now();
		const title = `Q&A: 5 > 3 ${ suffix }`;
		const location = `Tom & Jerry ${ suffix }, 12 Main Street`;
		const eventId = await createEvent( authorUtils, {
			title,
			content: addToCalendar( 'Add to calendar', 'calendar-output' ),
		} );
		const { termId } = await createVenue( authorUtils, {
			title: `Tom & Jerry ${ suffix }`,
			address: '12 Main Street',
		} );

		await authorUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ eventId }`,
			method: 'POST',
			data: { _gatherpress_venue: [ termId ] },
		} );

		const visitor = await openAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }` );

		await visitor.getByRole( 'button', { name: 'Add to calendar' } ).click();

		// Read from the link, so the test doesn't depend on Google.
		const google = visitor.getByRole( 'link', { name: 'Google Calendar' } );
		const response = await visitor.context().request.get( await google.getAttribute( 'href' ), { maxRedirects: 0 } );
		const { searchParams } = new URL( response.headers().location );

		expect( searchParams.get( 'text' ) ).toBe( title );
		expect( searchParams.get( 'location' ) ).toBe( location );

		const ical = visitor.getByRole( 'link', { name: 'iCal' } );
		const file = await visitor.context().request.get( await ical.getAttribute( 'href' ) );
		const calendar = await file.text();
		const lines = calendar.replace( /\r\n[ \t]/g, '' ).split( '\r\n' );

		expect( lines ).toContain( `SUMMARY:${ title }` );
		expect( lines ).toContain( `LOCATION:${ location.replace( ',', '\\,' ) }` );
		expect( calendar.endsWith( 'END:VCALENDAR\r\n' ) ).toBe( true );
		await visitor.context().close();
	} );

	test( 'shows each change in the feed right away', async ( { browser } ) => {
		const suffix = Date.now();
		const eventId = await createEvent( authorUtils, { title: `Feed ${ suffix }`, content: '' } );
		const visitor = await openAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }` );
		const feed = new URL( '../feed/ical/', visitor.url() ).href;

		// Several changes, so that some come in the same second as the one before.
		for ( const change of [ 'one', 'two', 'three', 'four', 'five' ] ) {
			await authorUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'POST',
				data: { title: `Feed ${ suffix } ${ change }` },
			} );

			const response = await visitor.context().request.get( feed );

			expect( await response.text() ).toContain( `SUMMARY:Feed ${ suffix } ${ change }\r\n` );
		}

		await visitor.context().close();
	} );
} );

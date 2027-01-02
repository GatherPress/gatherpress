const { readFile } = require( 'node:fs/promises' );
const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectSentConfig } = require( '../helpers/config' );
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
	calendarItem( '#gatherpress-yahoo-calendar', 'Yahoo Calendar' ) +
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

		// The page has the values the menu's script reads, such as the name of that query arg (#3246).
		await expectSentConfig( page, { dropdownQueryArg: 'gatherpress_dropdown' } );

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

/**
 * Calendar links of event types that rename or turn off their query var (#2926), or nest events (#3074).
 *
 * A type's query var is a developer's choice, which a visitor never sees, so
 * the links and feeds have to work whatever it is.
 */
test.describe( 'Calendars of event types with their own query var', () => {
	const PLUGIN = 'gatherpress-e2e-query-vars/query-vars';
	const types = [
		{ name: 'a renamed', restBase: 'e2e_renamed' },
		{ name: 'a disabled', restBase: 'e2e_disabled' },
	];

	let requestUtils;
	let created;

	const setPlugin = ( status ) =>
		requestUtils.rest( { path: `/wp/v2/plugins/${ PLUGIN }`, method: 'PUT', data: { status } } );

	const create = async ( restBase, data ) => {
		const { id } = await requestUtils.rest( { path: `/wp/v2/${ restBase }`, method: 'POST', data } );

		created.push( `/wp/v2/${ restBase }/${ id }` );

		return id;
	};

	const seedEvent = async ( restBase, title ) => {
		const id = await createEvent( requestUtils, {
			title,
			restBase,
			content: addToCalendar( 'Add to calendar', 'query-var' ),
		} );

		created.push( `/wp/v2/${ restBase }/${ id }` );

		return id;
	};

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
		await setPlugin( 'active' );
	} );

	test.beforeEach( () => {
		created = [];
	} );

	test.afterEach( async () => {
		for ( const path of created ) {
			await requestUtils.rest( { path, method: 'DELETE', params: { force: true } } );
		}
	} );

	test.afterAll( async () => {
		await setPlugin( 'inactive' );
		await requestUtils.request.dispose();
	} );

	for ( const { name, restBase } of types ) {
		test( `adds an event to each calendar with ${ name } query var`, async ( { browser } ) => {
			const title = `Query var ${ Date.now() }`;
			const eventId = await seedEvent( restBase, title );
			const visitor = await openAs(
				browser,
				test.info().project.use.baseURL,
				`/?post_type=${ restBase }&p=${ eventId }`,
			);
			const get = async ( link ) => {
				const href = await visitor.getByRole( 'link', { name: link, exact: true } ).getAttribute( 'href' );

				return visitor.context().request.get( href, { maxRedirects: 0 } );
			};

			await visitor.getByRole( 'button', { name: 'Add to calendar' } ).click();

			for ( const link of [ 'iCal', 'Outlook' ] ) {
				const file = await get( link );

				expect( file.headers()[ 'content-type' ], link ).toContain( 'text/calendar' );
				expect( await file.text(), link ).toContain( `SUMMARY:${ title }\r\n` );
			}

			for ( const [ link, host ] of [
				[ 'Google Calendar', 'google.com' ],
				[ 'Yahoo Calendar', 'yahoo.com' ],
			] ) {
				const { location } = ( await get( link ) ).headers();

				expect( location, link ).toContain( host );
				expect( [ ...new URL( location ).searchParams.values() ], link ).toContain( title );
			}

			await visitor.context().close();
		} );
	}

	// A child event's address has its parent's slug too.
	test( 'adds a child event to a calendar, not another event with the same slug', async ( { browser } ) => {
		const suffix = Date.now();
		const slug = `workshop-${ suffix }`;
		const parent = await seedEvent( 'e2e_nested', `Conference ${ suffix }` );
		const child = await seedEvent( 'e2e_nested', `Child ${ suffix }` );
		const namesake = await seedEvent( 'e2e_nested', `Namesake ${ suffix }` );

		// First, so the two events with the same slug never have the same parent.
		await requestUtils.rest( { path: `/wp/v2/e2e_nested/${ child }`, method: 'POST', data: { parent, slug } } );
		await requestUtils.rest( { path: `/wp/v2/e2e_nested/${ namesake }`, method: 'POST', data: { slug } } );

		for ( const [ id, title ] of [
			[ child, `Child ${ suffix }` ],
			[ namesake, `Namesake ${ suffix }` ],
		] ) {
			const visitor = await openAs(
				browser,
				test.info().project.use.baseURL,
				`/?post_type=e2e_nested&p=${ id }`,
			);
			const get = async ( link ) => {
				const href = await visitor.getByRole( 'link', { name: link, exact: true } ).getAttribute( 'href' );

				return visitor.context().request.get( href, { maxRedirects: 0 } );
			};

			await visitor.getByRole( 'button', { name: 'Add to calendar' } ).click();

			expect( await ( await get( 'iCal' ) ).text(), title ).toContain( `SUMMARY:${ title }\r\n` );

			const { location } = ( await get( 'Google Calendar' ) ).headers();

			expect( [ ...new URL( location ).searchParams.values() ], title ).toContain( title );
			await visitor.context().close();
		}
	} );

	test( 'keeps the feeds of a host, a track, a series without rewrites, a nested category and a tag to their own events', async ( { browser } ) => {
		const suffix = Date.now();
		const own = `Own ${ suffix }`;
		const other = `Other ${ suffix }`;
		const eventId = await seedEvent( 'e2e_disabled', own );

		await seedEvent( 'e2e_disabled', other );
		await create( 'e2e_host', { title: `Host ${ suffix }`, status: 'publish' } );

		const track = await create( 'e2e_track', { name: `Track ${ suffix }` } );
		const series = await create( 'e2e_series', { name: `Series ${ suffix }` } );
		// Nested, so its feed's address has its parent's slug too.
		const parent = await create( 'categories', { name: `Parent ${ suffix }` } );
		const category = await create( 'categories', { name: `Category ${ suffix }`, parent } );
		const tag = await create( 'tags', { name: `Tag ${ suffix }` } );
		const [ host ] = await requestUtils.rest( {
			path: '/wp/v2/_e2e_host',
			params: { search: `Host ${ suffix }` },
		} );

		await requestUtils.rest( {
			path: `/wp/v2/e2e_disabled/${ eventId }`,
			method: 'POST',
			data: { _e2e_host: [ host.id ], e2e_track: [ track ], e2e_series: [ series ], categories: [ category ], tags: [ tag ] },
		} );

		const visitor = await openAs(
			browser,
			test.info().project.use.baseURL,
			`/?post_type=e2e_disabled&p=${ eventId }`,
		);

		// The feeds the event's page offers to calendar apps.
		for ( const source of [ 'Host', 'Track', 'Series', 'Category', 'Tag' ] ) {
			const link = visitor.locator( `link[type="text/calendar"][title*="${ source } ${ suffix }"]` );
			const feed = await visitor.context().request.get( await link.getAttribute( 'href' ) );
			const calendar = await feed.text();

			expect( calendar, source ).toContain( `SUMMARY:${ own }\r\n` );
			expect( calendar, source ).not.toContain( other );
		}

		await visitor.context().close();
	} );
} );

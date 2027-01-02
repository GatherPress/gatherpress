const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectSentConfig } = require( '../helpers/config' );
const { createPerson, openAs } = require( '../helpers/people' );
const { attend: rsvpFor, deleteEvent, scheduleDay, seedEvent } = require( '../helpers/repeating-event' );
const { createEvent, getRsvpEventContent } = require( '../helpers/rsvp-event' );
const { setIndexFailure } = require( '../helpers/rsvp-failure' );
const { attend, attendees, closeModal, rsvpBlock, status } = require( '../helpers/rsvp-page' );
const { createVenue, getCalendarLocation, VENUE_BLOCK } = require( '../helpers/venue' );
const {
	moveOccurrence,
	openOccurrence,
	openPanel,
	openSchedule,
	publish,
	repeatEveryFourWeeks,
	repeatEveryWeeks,
	save,
	toggleWeekdays,
} = require( '../helpers/schedule-editor' );

/**
 * What organizers do with a repeating event, and what its viewers then see on the page of each occurrence.
 *
 * Unless a test makes its own, the event repeats every Monday at 7:00 pm, and
 * days are counted from its first Monday. Its page has GatherPress's "Event
 * with RSVP" pattern and an Occurrence Selector.
 */
test.describe( 'Recurring events', () => {
	let requestUtils;
	let content;
	let event;
	let other;
	let contexts;
	let pageId;
	let venueIds;

	const label = ( offset ) => `${ scheduleDay( offset ).label } 7:00 pm`;
	const seed = async ( rsvps = [], options = {} ) => {
		event = await seedEvent( requestUtils, 'Book club', rsvps, { content, ...options } );
	};
	const occurrenceKey = ( offset ) => `${ scheduleDay( offset ).iso.replaceAll( '-', '' ) }T190000`;
	const occurrenceUrl = ( offset ) =>
		`/event/${ event.title.toLowerCase().replaceAll( ' ', '-' ) }/${ occurrenceKey( offset ) }/`;
	const eventDate = ( page ) => page.locator( '.entry-content > .wp-block-gatherpress-event-date' );
	const selector = ( page ) => page.locator( '.wp-block-gatherpress-occurrence-selector' );

	/**
	 * Open a page of the event in a session of its own.
	 *
	 * @param {Object}      browser The browser.
	 * @param {string}      path    The page's path.
	 * @param {string|null} name    A member of the event's people, made if there is none, or null for a visitor.
	 *
	 * @return {Promise<Object>} The page.
	 */
	const view = async ( browser, path, name = null ) => {
		if ( name ) {
			event.people[ name ] ??= await createPerson( requestUtils, name );
		}

		const page = await openAs(
			browser,
			test.info().project.use.baseURL,
			path,
			name ? event.people[ name ] : null,
		);

		contexts.push( page.context() );

		return page;
	};

	const paragraph = ( text ) => `<!-- wp:paragraph -->\n<p>${ text }</p>\n<!-- /wp:paragraph -->\n\n`;

	/**
	 * Start the event's content with a paragraph, as another organizer would meanwhile.
	 *
	 * @param {string} text The paragraph's text.
	 *
	 * @return {Promise<Object>} The event.
	 */
	const setEventText = ( text ) =>
		requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ event.eventId }`,
			method: 'POST',
			data: { content: `${ paragraph( text ) }${ content }` },
		} );

	const createPage = async ( blocks ) => {
		const { id } = await requestUtils.rest( {
			path: '/wp/v2/pages',
			method: 'POST',
			data: { title: `Events ${ Date.now() }`, status: 'publish', content: blocks },
		} );

		return id;
	};

	test.beforeAll( async ( { browser } ) => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );

		const context = await browser.newContext( { baseURL, storageState } );
		const page = await context.newPage();

		await getRsvpEventContent( page );
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core/block-editor' )
				.insertBlock( window.wp.blocks.createBlock( 'gatherpress/occurrence-selector' ), 0 ),
		);

		const block = page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByRole( 'document', { name: 'Occurrences', exact: true } );

		await block.getByRole( 'button', { name: 'Choose' } ).click();
		await page.getByRole( 'button', { name: 'Scrolling cards' } ).click();
		await expect( block.getByRole( 'button', { name: 'Choose' } ) ).toHaveCount( 0 );
		content = await page.evaluate( () => window.wp.data.select( 'core/editor' ).getEditedPostContent() );
		await context.close();
	} );

	test.beforeEach( () => {
		event = null;
		other = null;
		contexts = [];
		pageId = null;
		venueIds = [];
	} );

	test.afterEach( async () => {
		await Promise.all( contexts.map( ( context ) => context.close() ) );
		await deleteEvent( requestUtils, event );
		await deleteEvent( requestUtils, other );

		if ( pageId ) {
			await requestUtils.rest( { path: `/wp/v2/pages/${ pageId }`, method: 'DELETE', params: { force: true } } );
		}

		for ( const id of venueIds ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_venues/${ id }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );

	test.afterAll( () => requestUtils.request.dispose() );

	test( 'an organizer makes an event repeat until a date', async ( { page, browser } ) => {
		const title = `Book club ${ Date.now() }`;

		// A week from now, and then every week for four more.
		event = { eventId: await createEvent( requestUtils, { title, content } ), title, people: {} };

		const last = new Date( Date.now() + ( 35 * 24 * 60 * 60 * 1000 ) );
		const format = ( options ) => last.toLocaleDateString( 'en-US', { timeZone: 'UTC', ...options } );

		await openSchedule( page, event.eventId );
		await page.getByRole( 'combobox', { name: 'Repeats', exact: true } ).selectOption( 'Weekly' );
		await page.getByRole( 'radio', { name: 'On a date' } ).click();
		await page.getByRole( 'button', { name: /^End date:/ } ).click();

		const date = page.getByRole( 'group', { name: 'Date', exact: true } );

		await date.getByRole( 'spinbutton', { name: 'Year' } ).fill( format( { year: 'numeric' } ) );
		await date.getByRole( 'combobox', { name: 'Month' } ).selectOption( format( { month: 'long' } ) );
		await date.getByRole( 'spinbutton', { name: 'Day' } ).fill( format( { day: 'numeric' } ) );

		const summary = `Every week on ${ format( { weekday: 'long' } ) }, until ${ format( { dateStyle: 'long' } ) }.`;

		// Straight from the last field, which applies its day as it's left.
		await save( page );
		await expect( page.getByRole( 'tabpanel', { name: 'Event' } ).getByText( summary ) ).toBeVisible();

		const visitor = await view( browser, `/?p=${ event.eventId }` );

		await expect( eventDate( visitor ) ).toContainText( summary );
		await expect( selector( visitor ).getByRole( 'link' ) ).toHaveCount( 5 );
	} );

	test( 'an organizer is told why an event in year 9999 can\'t repeat (#3220)', async ( { page } ) => {
		const title = `Far future ${ Date.now() }`;
		const message = "A repeating event's dates can't be after the year 9000. Choose an earlier date.";

		event = {
			eventId: await createEvent( requestUtils, {
				title,
				content,
				meta: {
					gatherpress_datetime: JSON.stringify( {
						dateTimeStart: '9999-06-15 19:00:00',
						dateTimeEnd: '9999-06-15 21:00:00',
						timezone: 'America/New_York',
					} ),
				},
			} ),
			title,
			people: {},
		};

		await openSchedule( page, event.eventId );

		// The editor has the values the schedule shares with the server (#3246).
		await expectSentConfig( page, {
			repeatField: 'gatherpress_repeat',
			repeatMaxDuration: 527040,
			repeatMaxInterval: 1000,
			repeatMaxYear: 9000,
			repeatPublishedStatuses: [ 'publish', 'private' ],
			repeatWeekdays: [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ],
		} );

		await page.getByRole( 'combobox', { name: 'Repeats', exact: true } ).selectOption( 'Yearly' );

		// The preview says what to change, where it used to fail with a server error.
		await expect( page.getByRole( 'tabpanel', { name: 'Event' } ).getByText( message ) ).toBeVisible();

		// A save is refused with the same message, which the editor's notice keeps under its details.
		const saveStatus = async () => {
			const response = page.waitForResponse(
				( reply ) =>
					'POST' === reply.request().method() &&
					decodeURIComponent( reply.url() ).includes( `/wp/v2/gatherpress_events/${ event.eventId }` ),
			);

			await page.getByRole( 'button', { name: 'Save', exact: true } ).click();

			return ( await response ).status();
		};

		expect( await saveStatus() ).toBe( 400 );

		const notices = page.getByRole( 'region', { name: 'Editor content' } );

		await notices.getByRole( 'button', { name: 'Show details' } ).click();
		await expect( notices.getByText( message ) ).toBeVisible();

		const saved = await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ event.eventId }`,
			params: { context: 'edit' },
		} );

		expect( saved.gatherpress_repeat?.pattern ?? null ).toBeNull();

		// Choosing not to repeat again lets the event save, still dated 9999.
		await page.getByRole( 'combobox', { name: 'Repeats', exact: true } ).selectOption( 'Does not repeat' );

		expect( await saveStatus(), 'An event dated 9999 that doesn\'t repeat saves' ).toBe( 200 );
	} );

	test( 'a visitor moves between occurrences with the Occurrence Selector', async ( { browser } ) => {
		await seed();

		const page = await view( browser, `/?p=${ event.eventId }` );

		await expect( page, 'The address of the event leads to its next occurrence' ).toHaveURL( occurrenceUrl( 0 ) );
		await expect( selector( page ).locator( '[aria-current]' ) ).toHaveCount( 1 );

		const links = selector( page ).getByRole( 'link' );
		const next = selector( page ).getByRole( 'button', { name: 'Next occurrences' } );

		await expect( links.last() ).not.toBeInViewport();
		await expect( async () => {
			await next.click( { timeout: 1000 } );
			await expect( links.last() ).toBeInViewport( { ratio: 1, timeout: 1000 } );
		} ).toPass();
		await links.last().click();

		await expect( page ).toHaveURL( occurrenceUrl( 63 ) );
		await expect( eventDate( page ) ).toContainText( label( 63 ) );
	} );

	test( 'an organizer changes one occurrence, and the others stay as they were', async ( { page, browser } ) => {
		await seed();

		const guest = `Guest author ${ Date.now() }`;
		const visitor = await view( browser, occurrenceUrl( 7 ) );
		const heading = visitor.getByRole( 'heading', { level: 1 } );

		await test.step( 'save a draft, which visitors do not see', async () => {
			await openOccurrence( page, event.eventId, label( 7 ) );
			await page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.getByRole( 'textbox', { name: 'Add title' } )
				.fill( guest );
			await page.getByRole( 'button', { name: 'Save draft' } ).click();
			await expect( page.getByTestId( 'snackbar' ).filter( { hasText: /draft saved/i } ) ).toBeVisible();
			await visitor.reload();
			await expect( heading ).toHaveText( event.title );
		} );

		await test.step( 'publish it, which changes only that occurrence', async () => {
			await publish( page );
			await visitor.reload();
			await expect( heading ).toHaveText( guest );
			await visitor.goto( occurrenceUrl( 14 ) );
			await expect( heading ).toHaveText( event.title );
		} );

		await test.step( 'change the event, which still reaches the occurrence', async () => {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ event.eventId }`,
				method: 'POST',
				data: { content: `<!-- wp:paragraph --><p>Bring a pen.</p><!-- /wp:paragraph -->${ content }` },
			} );
			await visitor.goto( occurrenceUrl( 7 ) );
			await expect( heading ).toHaveText( guest );
			await expect( visitor.getByText( 'Bring a pen.' ) ).toBeVisible();
		} );

		await test.step( 'go back to the details of the event', async () => {
			await page.getByRole( 'button', { name: 'Use the details of the event' } ).click();
			await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Reset' } ).click();
			await expect( page, 'The page after the reset' ).toHaveURL( occurrenceUrl( 7 ) );
			await visitor.reload();
			await expect( heading ).toHaveText( event.title );
		} );
	} );

	test( 'the upcoming events ability gives the next occurrence with its own title', async ( { page, browser } ) => {
		await seed();

		const own = `Q&A <3 ${ Date.now() }`;
		const visitor = await view( browser, occurrenceUrl( 0 ) );
		// What an app or an AI assistant without an account reads.
		const listed = async () => {
			const response = await visitor.request.get( '/', {
				params: {
					rest_route: '/wp-abilities/v1/abilities/gatherpress/get-upcoming-events/run',
					'input[count]': 20,
				},
			} );

			expect( response.status() ).toBe( 200 );

			return ( await response.json() )
				.filter( ( { id } ) => event.eventId === id )
				.map( ( { title } ) => title );
		};

		expect( await listed(), 'The title of the event' ).toEqual( [ event.title ] );

		await openOccurrence( page, event.eventId, label( 0 ) );
		await page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByRole( 'textbox', { name: 'Add title' } )
			.fill( own );
		await publish( page );

		expect( await listed(), 'The title of its next occurrence, as plain text' ).toEqual( [ own ] );
	} );

	test( 'an occurrence autosaved while its event changes keeps following the event', async ( { page, browser } ) => {
		await seed();

		const guest = `Guest author ${ Date.now() }`;
		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );

		const title = canvas.getByRole( 'textbox', { name: 'Add title' } );
		// What the editor does by itself a minute after a change.
		const autosave = () => page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).autosave() );

		await openOccurrence( page, event.eventId, label( 7 ) );

		await test.step( 'autosave a title, which leaves the content in the editor', async () => {
			await title.fill( 'Guest author' );
			await autosave();
			await expect( canvas.getByRole( 'document', { name: 'Block: RSVP', exact: true } ) ).toBeVisible();
		} );

		await test.step( 'autosave another once the event changed, which brings in the change', async () => {
			await setEventText( 'Bring a pen.' );
			await title.fill( guest );
			await autosave();
			await expect( canvas.getByText( 'Bring a pen.' ) ).toBeVisible();
		} );

		await test.step( 'publish, and see the title of the occurrence with the content of the event', async () => {
			await publish( page );

			const visitor = await view( browser, occurrenceUrl( 7 ) );

			await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( guest );
			await expect( visitor.getByText( 'Bring a pen.' ) ).toBeVisible();
			await setEventText( 'Bring a book.' );
			await visitor.reload();
			await expect( visitor.getByText( 'Bring a book.' ) ).toBeVisible();
		} );
	} );

	test( 'an occurrence whose content change is undone keeps following the event', async ( { page, browser } ) => {
		await seed( [], { content: `${ paragraph( 'Bring a pen.' ) }${ content }` } );

		const guest = `Guest author ${ Date.now() }`;
		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );

		await openOccurrence( page, event.eventId, label( 7 ) );
		await canvas.getByText( 'Bring a pen.' ).click();
		await page.keyboard.press( 'End' );
		await page.keyboard.type( ' Or two.' );
		await expect( canvas.getByText( 'Bring a pen. Or two.' ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Undo', exact: true } ).click();
		await expect( canvas.getByText( 'Bring a pen.', { exact: true } ) ).toBeVisible();

		await setEventText( 'Bring a book.' );
		await canvas.getByRole( 'textbox', { name: 'Add title' } ).fill( guest );
		await publish( page );

		const visitor = await view( browser, occurrenceUrl( 7 ) );

		await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( guest );
		await expect( visitor.getByText( 'Bring a book.' ) ).toBeVisible();
		await expect( visitor.getByText( 'Bring a pen.' ) ).toHaveCount( 0 );
	} );

	test( 'a click below the content of an occurrence keeps it following the event', async ( { page, browser } ) => {
		await seed( [], { content: `${ content }\n\n${ paragraph( 'Bring a pen.' ).trimEnd() }` } );

		const guest = `Guest author ${ Date.now() }`;
		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
		const blocks = () => page.evaluate( () => window.wp.data.select( 'core/block-editor' ).getBlockCount() );

		await openOccurrence( page, event.eventId, label( 7 ) );
		await expect( canvas.getByText( 'Bring a pen.' ) ).toBeVisible();

		const before = await blocks();

		await test.step( 'click below the last block, which adds an empty paragraph', async () => {
			const last = canvas.getByText( 'Bring a pen.' );

			// Blocks that are still loading can push the text down after it is scrolled to, and the click would miss.
			await expect( async () => {
				await last.evaluate( ( text ) => text.scrollIntoView( { block: 'center' } ) );

				const { x, y, height } = await last.boundingBox();

				await page.mouse.click( x + 20, y + height + 60 );
				await expect.poll( blocks, { timeout: 1000 } ).toBe( before + 1 );
			} ).toPass( { timeout: 10000 } );
		} );

		await canvas.getByRole( 'textbox', { name: 'Add title' } ).fill( guest );
		await publish( page );
		await setEventText( 'Bring a book.' );

		const visitor = await view( browser, occurrenceUrl( 7 ) );

		await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( guest );
		await expect( visitor.getByText( 'Bring a book.' ) ).toBeVisible();
		await expect( visitor.getByText( 'Bring a pen.' ) ).toHaveCount( 0 );
	} );

	test( 'an organizer gives one occurrence its own value of a plugin field', async ( { page, browser } ) => {
		const setPlugin = ( state ) =>
			requestUtils.rest( {
				path: '/wp/v2/plugins/gatherpress-e2e-event-field/event-field',
				method: 'PUT',
				data: { status: state },
			} );
		const setSpeaker = ( name ) =>
			requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ event.eventId }`,
				method: 'POST',
				data: { meta: { e2e_speaker: name } },
			} );
		const binding = JSON.stringify( {
			metadata: { bindings: { content: { source: 'core/post-meta', args: { key: 'e2e_speaker' } } } },
		} );

		await setPlugin( 'active' );

		try {
			await seed( [], { content: `<!-- wp:paragraph ${ binding } --><p></p><!-- /wp:paragraph -->` } );
			await setSpeaker( 'Ada Lovelace' );

			await test.step( 'change the speaker, which starts as the one of the event', async () => {
				await openOccurrence( page, event.eventId, label( 7 ) );

				const speaker = page.frameLocator( 'iframe[name="editor-canvas"]' ).getByText( 'Ada Lovelace' );

				await expect( speaker ).toBeVisible();
				await speaker.fill( 'Grace Hopper' );
				await publish( page );
			} );

			await test.step( 'only that occurrence shows it, and the others still follow the event', async () => {
				await setSpeaker( 'Annie Easley' );

				const visitor = await view( browser, occurrenceUrl( 7 ) );

				await expect( visitor.getByText( 'Grace Hopper' ) ).toBeVisible();
				await visitor.goto( occurrenceUrl( 14 ) );
				await expect( visitor.getByText( 'Annie Easley' ) ).toBeVisible();
			} );
		} finally {
			await setPlugin( 'inactive' );
		}
	} );

	test( 'an organizer cancels one occurrence, and the others still take RSVPs', async ( { page, browser } ) => {
		await seed();
		await openOccurrence( page, event.eventId, label( 0 ) );
		await page.getByRole( 'combobox', { name: 'Occurrence status' } ).selectOption( 'Canceled' );
		await publish( page );

		const member = await view( browser, occurrenceUrl( 0 ), 'Ann' );

		await expect( rsvpBlock( member ).getByRole( 'button', { name: 'Canceled' } ) ).toBeVisible();
		await expect( rsvpBlock( member ).getByRole( 'button', { name: 'RSVP', exact: true } ) ).toHaveCount( 0 );

		await member.goto( `/?p=${ event.eventId }` );
		await expect( member, 'The address of the event passes the canceled one' ).toHaveURL( occurrenceUrl( 7 ) );
		await attend( member );
	} );

	test( 'an organizer moves one occurrence, and its old link and RSVPs follow it', async ( { page, browser } ) => {
		await seed( [ [ 'Ann', 7 ] ] );
		const query = {
			queryId: 1,
			namespace: 'gatherpress-event-query',
			query: {
				perPage: 3,
				postType: 'gatherpress_event',
				gatherpress_event_query: 'upcoming',
				include_unfinished: 1,
				order: 'asc',
				orderBy: 'datetime',
				inherit: false,
				search: event.title,
			},
		};

		pageId = await createPage(
			`<!-- wp:query ${ JSON.stringify( query ) } --><div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:gatherpress/event-date /-->
<!-- /wp:post-template --></div><!-- /wp:query -->`,
		);

		const visitor = await view( browser, occurrenceUrl( 7 ) );
		const expectListed = async ( ...offsets ) => {
			await visitor.goto( `/?page_id=${ pageId }` );

			for ( const [ index, offset ] of offsets.entries() ) {
				await expect( visitor.locator( '.wp-block-post-template > li' ).nth( index ) ).toContainText( label( offset ) );
			}
		};

		await expect( eventDate( visitor ) ).toContainText( label( 7 ) );

		await test.step( 'move it a day', async () => {
			await openOccurrence( page, event.eventId, label( 7 ) );
			await moveOccurrence( page, scheduleDay( 8 ).label );
			await expect( page.getByText( `Scheduled for ${ label( 7 ) }.` ) ).toBeVisible();
			await publish( page );
		} );

		await test.step( 'follow its old link to the new day, with its RSVP', async () => {
			const member = await view( browser, occurrenceUrl( 7 ), 'Ann' );

			await expect( member ).toHaveURL( occurrenceUrl( 8 ) );
			await expect( eventDate( member ) ).toContainText( label( 8 ) );
			await expect( status( member, 'Attending' ) ).toBeVisible();
			await expectListed( 0, 8, 14 );
		} );

		await test.step( 'be refused the time of another occurrence', async () => {
			await moveOccurrence( page, scheduleDay( 14 ).label );
			await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
			await expect( page.getByText( /This event already has an occurrence on/ ).first() ).toBeVisible();
			await visitor.goto( occurrenceUrl( 8 ) );
			await expect( eventDate( visitor ) ).toContainText( label( 8 ) );
		} );

		await test.step( 'put it back', async () => {
			await page.getByRole( 'button', { name: 'Use the scheduled date' } ).click();
			await save( page );
			await visitor.goto( occurrenceUrl( 8 ) );
			await expect( visitor ).toHaveURL( occurrenceUrl( 7 ) );
			await expect( eventDate( visitor ) ).toContainText( label( 7 ) );
			await expectListed( 0, 7, 14 );
		} );
	} );

	test( 'each occurrence has its own RSVPs and attendee limit', async ( { browser } ) => {
		await seed( [], { capacity: 1 } );

		const ann = await view( browser, occurrenceUrl( 0 ), 'Ann' );
		const bob = await view( browser, occurrenceUrl( 0 ), 'Bob' );

		await attend( ann );
		await attend( bob, 'You’re Wait Listed' );
		await closeModal( bob );

		await bob.goto( occurrenceUrl( 7 ) );
		await expect( attendees( bob ) ).toContainText( 'Attending (0)' );
		await attend( bob );
		await closeModal( bob );
		await expect( attendees( bob ).getByRole( 'link', { name: 'Bob', exact: true } ) ).toBeVisible();

		await bob.goto( occurrenceUrl( 0 ) );
		await expect( status( bob, 'Waiting List' ) ).toBeVisible();
		await expect( attendees( bob ) ).toContainText( 'Attending (1)' );
		await expect( attendees( bob ).getByRole( 'link', { name: 'Ann', exact: true } ) ).toBeVisible();
	} );

	test( 'an organizer sees the RSVPs of each event and occurrence apart in the admin lists', async ( { page } ) => {
		await seed( [
			[ 'Ann', 0 ],
			[ 'Ann', 7 ],
			[ 'Bob', 7 ],
		] );

		// Listed on the same page, so the lists read both events' RSVPs together.
		other = await seedEvent( requestUtils, 'I <3 films', [
			[ 'Cat', 0 ],
			[ 'Dan', 0 ],
			[ 'Eve', 0 ],
		] );

		const row = ( { eventId } ) => page.locator( `#post-${ eventId }` );
		const count = ( { eventId } ) => row( { eventId } ).getByRole( 'link', { name: / approved RSVPs?$/ } );

		await test.step( 'the Events list counts the RSVPs of the occurrence each row shows', async () => {
			await page.goto( '/wp-admin/edit.php?post_type=gatherpress_event' );
			await expect( count( event ) ).toHaveText( '1 approved RSVP' );
			await expect( count( other ) ).toHaveText( '3 approved RSVPs' );
		} );

		await test.step( 'the button that changes the occurrence names the event', async () => {
			await expect(
				row( other ).getByRole( 'button', { name: `(change the occurrence shown for ${ other.title })` } ),
			).toBeVisible();
		} );

		await test.step( 'picking another occurrence counts its RSVPs instead', async () => {
			await row( event ).locator( '.gatherpress-row-occurrence' ).getByRole( 'button' ).click();
			await row( event ).getByRole( 'combobox' ).fill( scheduleDay( 7 ).label );
			await page.getByRole( 'option', { name: scheduleDay( 7 ).label } ).click();
			await expect( count( event ) ).toHaveText( '2 approved RSVPs' );
			await expect( count( other ) ).toHaveText( '3 approved RSVPs' );
		} );

		await test.step( 'the RSVPs screen names the event and occurrence of each RSVP', async () => {
			await page.goto( '/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp' );

			for ( const [ { title, people }, name, offset ] of [
				[ event, 'Ann', 0 ],
				[ event, 'Ann', 7 ],
				[ event, 'Bob', 7 ],
				[ other, 'Cat', 0 ],
				[ other, 'Dan', 0 ],
				[ other, 'Eve', 0 ],
			] ) {
				await expect(
					page
						.locator( 'tr.gatherpress-rsvp' )
						.filter( { hasText: people[ name ].email } )
						.filter( { has: page.getByRole( 'link', { name: title, exact: true } ) } )
						.filter( { hasText: label( offset ) } ),
					`${ name }, ${ title }, ${ label( offset ) }`,
				).toHaveCount( 1 );
			}
		} );
	} );

	test( 'an organizer sorts events by the RSVPs their rows show, also after more people RSVP', async ( { page } ) => {
		// More RSVPs than the other event in all, but only one for the occurrence its row shows.
		await seed( [
			[ 'Ann', 0 ],
			[ 'Ann', 7 ],
			[ 'Bob', 7 ],
			[ 'Cat', 7 ],
		] );

		other = await seedEvent( requestUtils, 'Film night', [
			[ 'Dan', 0 ],
			[ 'Eve', 0 ],
		] );

		// The rows of both events, whichever others the site has.
		const rows = page.locator( `#post-${ event.eventId }, #post-${ other.eventId }` );
		const sortByRsvps = async ( direction ) => {
			await page.goto( '/wp-admin/edit.php?post_type=gatherpress_event' );
			await page.locator( 'thead' ).getByRole( 'link', { name: /^RSVPs/ } ).click();

			if ( 'desc' === direction ) {
				await page.locator( 'thead' ).getByRole( 'link', { name: /^RSVPs/ } ).click();
			}

			await expect( page ).toHaveURL( new RegExp( `orderby=rsvps&order=${ direction }` ) );
		};

		await test.step( 'the event with more RSVPs for the occurrence shown is first', async () => {
			await sortByRsvps( 'desc' );
			await expect( rows ).toContainText( [ other.title, event.title ] );
		} );

		await test.step( 'two more RSVPs for that occurrence put the other event first', async () => {
			await rsvpFor( requestUtils, event.eventId, event.people.Bob.id, 0 );
			await rsvpFor( requestUtils, event.eventId, event.people.Cat.id, 0 );
			await sortByRsvps( 'desc' );
			await expect( rows ).toContainText( [ event.title, other.title ] );
			await expect( rows.first().getByRole( 'link', { name: '3 approved RSVPs' } ) ).toBeVisible();
		} );
	} );

	test( 'a comment shows only on the occurrence it was made on', async ( { page, browser } ) => {
		await seed();

		const comment = `See you there ${ Date.now() }`;

		await page.goto( occurrenceUrl( 7 ) );
		await page.getByRole( 'textbox', { name: 'Comment' } ).fill( comment );
		await page.getByRole( 'button', { name: 'Post Comment' } ).click();
		await expect( page, 'The page after commenting' ).toHaveURL( new RegExp( `${ occurrenceUrl( 7 ) }.*#comment-` ) );

		const visitor = await view( browser, occurrenceUrl( 7 ) );

		await expect( visitor.getByText( comment ) ).toBeVisible();
		await visitor.goto( occurrenceUrl( 0 ) );
		await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( event.title );
		await expect( visitor.getByText( comment ) ).toHaveCount( 0 );
	} );

	test( 'a link to an occurrence still works after the schedule changes', async ( { page, browser } ) => {
		await seed( [ [ 'Ann', 7 ] ] );

		const visitor = await view( browser, occurrenceUrl( 7 ) );

		await test.step( 'move Mondays to Tuesdays', async () => {
			await openSchedule( page, event.eventId );
			await toggleWeekdays( page, [ 'Tuesday', 'Monday' ] );
			await save( page );
			await visitor.reload();
			await expect( visitor ).toHaveURL( occurrenceUrl( 8 ) );
			await expect( eventDate( visitor ) ).toContainText( label( 8 ) );
			await expect( attendees( visitor ).getByRole( 'link', { name: 'Ann', exact: true } ) ).toBeVisible();
		} );

		await test.step( 'remove the occurrence', async () => {
			await repeatEveryFourWeeks( page );
			await save( page );
			await visitor.reload();
			await expect( visitor ).toHaveURL( occurrenceUrl( 29 ) );
			await expect( eventDate( visitor ) ).toContainText( label( 29 ) );
		} );
	} );

	test( 'an organizer changes a series under way, and its past occurrences stay as they were', async ( { page, browser } ) => {
		// Its first Monday is always past, and the first of next month always to come.
		await seed( [], { first: -42 } );
		await openSchedule( page, event.eventId );

		const panel = page.getByRole( 'tabpanel', { name: 'Event' } );
		const newSchedule = panel.getByRole( 'group', { name: 'New schedule', exact: true } );
		const change = panel.getByRole( 'button', { name: 'Change the schedule' } );
		const start = newSchedule.getByRole( 'button', { name: /^Date & time start/ } );
		const earlier = panel.getByRole( 'button', { name: /^Earlier schedules/ } );
		const pickHour = async ( hour ) => {
			await start.click();
			await page.getByRole( 'spinbutton', { name: 'Hours' } ).fill( hour );
			await page.getByRole( 'spinbutton', { name: 'Hours' } ).press( 'Enter' );
			await expect( start ).toContainText( `${ hour }:00 pm` );
			// Closes the picker, which covers the fields below.
			await page.keyboard.press( 'Escape' );
		};

		await test.step( 'the event opens with its current schedule, and no change', async () => {
			await expect( panel.getByText( '7:00 pm, 1 hour' ) ).toBeVisible();
			await expect( panel.getByText( 'This is the first date of the series.' ) ).toBeVisible();
			await expect( panel.getByRole( 'combobox', { name: 'Duration' } ) ).toBeDisabled();
			await expect( panel.getByRole( 'combobox', { name: 'Time Zone', exact: true } ) ).toBeDisabled();
			await expect( newSchedule ).toHaveCount( 0 );
			await expect( earlier ).toHaveCount( 0 );
		} );

		await test.step( 'keep the current schedule after all', async () => {
			await change.click();
			await pickHour( '9' );
			await expect( panel.getByText( 'Saving this change will:' ) ).toBeVisible();
			await newSchedule.getByRole( 'button', { name: 'Keep the current schedule' } ).click();
			await expect( newSchedule ).toHaveCount( 0 );
			await expect( panel.getByText( 'Saving this change will:' ) ).toHaveCount( 0 );
		} );

		await test.step( 'start an hour later from tomorrow, for longer', async () => {
			await change.click();
			await expect( start ).toContainText( '7:00 pm' );
			await pickHour( '8' );
			await newSchedule.getByRole( 'combobox', { name: 'Duration' } ).selectOption( '2 hours' );
			await save( page );
			await expect( newSchedule ).toHaveCount( 0 );
			await expect( panel.getByText( '8:00 pm, 2 hours' ) ).toBeVisible();
		} );

		await test.step( 'read the schedule it had before, also after a reload', async () => {
			// Ends on its last Monday so far, which depends on the day the test runs.
			const before = panel.getByRole( 'listitem' ).filter( {
				hasText: new RegExp( `${ scheduleDay( -42 ).label } to .+: Every week on Monday\\.` ),
			} );

			await expect( earlier ).toHaveText( 'Earlier schedules (1)' );
			await openSchedule( page, event.eventId );
			await expect( earlier ).toHaveText( 'Earlier schedules (1)' );
			await expect( before ).toHaveCount( 0 );
			await earlier.click();
			await expect( before ).toBeVisible();
			await expect( before ).toContainText( '7:00 pm, 1 hour' );
		} );

		const visitor = await view( browser, occurrenceUrl( -42 ) );

		await expect( eventDate( visitor ) ).toContainText( label( -42 ) );
		await visitor.goto( occurrenceUrl( 0 ) );
		await expect( eventDate( visitor ) ).toContainText( `${ scheduleDay( 0 ).label } 8:00 pm` );
	} );

	test( 'an organizer moves a series to another venue, and its past occurrences keep theirs', async ( { page, browser } ) => {
		const suffix = Date.now();
		const hall = await createVenue( requestUtils, { title: `Town Hall ${ suffix }`, address: '1 Main Street' } );

		venueIds.push( hall.id );

		const theater = await createVenue( requestUtils, { title: `Theater ${ suffix }`, address: '2 Stage Lane' } );

		venueIds.push( theater.id );
		await seed( [], { first: -42, content: VENUE_BLOCK } );
		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ event.eventId }`,
			method: 'POST',
			data: { _gatherpress_venue: [ hall.termId ] },
		} );
		await openSchedule( page, event.eventId );

		const panel = page.getByRole( 'tabpanel', { name: 'Event' } );
		const newSchedule = panel.getByRole( 'group', { name: 'New schedule', exact: true } );
		const picker = newSchedule.getByRole( 'combobox', { name: 'Venue' } );

		await panel.getByRole( 'button', { name: 'Change the schedule' } ).click();
		await picker.click();
		await picker.fill( `Theater ${ suffix }` );
		await page.getByRole( 'option', { name: `Theater ${ suffix }` } ).click();
		await save( page );
		await expect( newSchedule ).toHaveCount( 0 );
		await expect( panel.getByText( `At Theater ${ suffix }` ) ).toBeVisible();

		await test.step( "the event's own venue is still the first one", async () => {
			await openSchedule( page, event.eventId );
			await expect( panel.getByText( `At Theater ${ suffix }` ) ).toBeVisible();
			await openPanel( page, 'Venue settings' );
			await expect( page.getByRole( 'combobox', { name: 'Choose a Venue' } ) ).toHaveValue( `Town Hall ${ suffix }` );
		} );

		const visitor = await view( browser, occurrenceUrl( -42 ) );
		const venue = visitor.locator( '.wp-block-gatherpress-venue' );

		await expect( venue ).toContainText( `Town Hall ${ suffix }` );
		expect( await getCalendarLocation( visitor ) ).toBe( `Town Hall ${ suffix }, 1 Main Street` );
		await visitor.goto( occurrenceUrl( 0 ) );
		await expect( venue ).toContainText( `Theater ${ suffix }` );
		await expect( venue ).toContainText( '2 Stage Lane' );
		await expect( venue ).not.toContainText( 'Town Hall' );
		expect( await getCalendarLocation( visitor ) ).toBe( `Theater ${ suffix }, 2 Stage Lane` );

		await test.step( 'the schedule keeps the venue once it is trashed and restored', async () => {
			const path = `/wp/v2/gatherpress_venues/${ theater.id }`;

			await requestUtils.rest( { path, method: 'DELETE' } );
			await visitor.reload();
			await expect( venue ).toHaveCount( 0 );
			await requestUtils.rest( { path, method: 'POST', data: { status: 'publish' } } );
			await visitor.reload();
			await expect( venue ).toContainText( '2 Stage Lane' );
		} );
	} );

	test( 'a visitor finds each occurrence on the map of an event list at its own venue (#3191)', async ( { page, browser } ) => {
		const suffix = Date.now();
		const hall = await createVenue( requestUtils, { title: `Town Hall ${ suffix }`, address: '1 Main Street' } );

		venueIds.push( hall.id );

		const theater = await createVenue( requestUtils, {
			title: `Theater ${ suffix }`,
			address: '2 Stage Lane',
			latitude: '41.2',
		} );

		venueIds.push( theater.id );
		await seed( [], { content: VENUE_BLOCK } );
		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ event.eventId }`,
			method: 'POST',
			data: { _gatherpress_venue: [ hall.termId ] },
		} );

		await test.step( 'the organizer holds the second occurrence somewhere else', async () => {
			await openOccurrence( page, event.eventId, label( 7 ) );
			await openPanel( page, 'Venue settings' );

			const picker = page.getByRole( 'combobox', { name: 'Choose a Venue' } );

			await picker.click();
			await picker.fill( `Theater ${ suffix }` );
			await page.getByRole( 'option', { name: `Theater ${ suffix }` } ).click();
			await publish( page );
		} );

		const attributes = {
			queryId: 1,
			namespace: 'gatherpress-event-query',
			query: {
				perPage: 3,
				postType: 'gatherpress_event',
				gatherpress_event_query: 'upcoming',
				include_unfinished: 1,
				order: 'asc',
				orderBy: 'datetime',
				inherit: false,
				search: event.title,
			},
		};

		pageId = await createPage(
			`<!-- wp:query ${ JSON.stringify( attributes ) } --><div class="wp-block-query">
<!-- wp:gatherpress/map {"showQueryLoop":true} /--></div><!-- /wp:query -->`,
		);

		const visitor = await view( browser, '/' );

		// The map's images come from an outside service, which the test doesn't need.
		await visitor.route( /tile\.openstreetmap\.org/, ( route ) => route.abort() );
		await visitor.goto( `/?page_id=${ pageId }` );

		const links = visitor.locator( '.leaflet-popup' ).getByRole( 'link', { name: event.title } );
		const expectOccurrences = async ( offsets ) => {
			await expect( links ).toHaveText( offsets.map( ( offset ) => new RegExp( label( offset ) ) ) );

			for ( const [ index, offset ] of offsets.entries() ) {
				await expect( links.nth( index ) ).toHaveAttribute( 'href', new RegExp( `${ occurrenceUrl( offset ) }$` ) );
			}
		};

		await visitor.getByRole( 'button', { name: event.title, exact: true } ).click();
		await expectOccurrences( [ 7 ] );
		await visitor.getByRole( 'button', { name: `${ event.title } and 1 more event`, exact: true } ).click();
		await expectOccurrences( [ 0, 14 ] );
	} );

	test( "a member can't read the venue an organizer drafts for one occurrence", async ( { page, browser } ) => {
		const title = `Back Room ${ Date.now() }`;
		const room = await createVenue( requestUtils, { title, address: '3 Side Alley' } );

		venueIds.push( room.id );
		await seed( [], { content: VENUE_BLOCK } );
		await openOccurrence( page, event.eventId, label( 7 ) );
		await openPanel( page, 'Venue settings' );

		const picker = page.getByRole( 'combobox', { name: 'Choose a Venue' } );

		await picker.click();
		await picker.fill( title );
		await page.getByRole( 'option', { name: title } ).click();
		await page.getByRole( 'button', { name: 'Save draft' } ).click();
		await expect( page.getByTestId( 'snackbar' ).filter( { hasText: /draft saved/i } ) ).toBeVisible();

		// The draft's venue, as WordPress lists the terms of one post.
		const path = '/wp/v2/_gatherpress_venue';
		const post = await page.evaluate( () => window.wp.data.select( 'core/editor' ).getCurrentPostId() );
		const organizers = await requestUtils.rest( { path, params: { post } } );

		expect( organizers.map( ( { id } ) => id ) ).toEqual( [ room.termId ] );

		const member = await view( browser, occurrenceUrl( 7 ), 'Member' );

		await expect( member.getByText( title ) ).toHaveCount( 0 );

		// Without its nonce, WordPress would answer the member as someone logged out.
		const nonce = await ( await member.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();

		expect( nonce, 'The member gets a REST nonce' ).toMatch( /^[0-9a-f]{10}$/ );

		const response = await member.request.get( '/', {
			params: { rest_route: path, post },
			headers: { 'X-WP-Nonce': nonce },
		} );
		const body = await response.text();

		expect( response.status() ).toBe( 403 );
		// Refused for the post, not for the nonce, which WordPress answers with a 403 too.
		expect( JSON.parse( body ).code ).toBe( 'rest_forbidden_context' );
		expect( body ).not.toContain( title );
	} );

	test( 'an organizer renames a series under way, and chooses whether its past occurrences are renamed too', async ( { page, browser } ) => {
		await seed( [], { first: -42 } );

		const old = event.title;
		const renamed = `Mystery readers ${ Date.now() }`;
		// The address keeps the event's first title.
		const [ past, upcoming ] = [ occurrenceUrl( -42 ), occurrenceUrl( 0 ) ];
		const visitor = await view( browser, past );
		const heading = visitor.getByRole( 'heading', { level: 1 } );
		const rename = page.getByRole( 'button', { name: 'Rename them too' } );

		await expect( heading ).toHaveText( old );

		await test.step( 'rename the event, which its past occurrences do not follow', async () => {
			await openSchedule( page, event.eventId );
			await page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.getByRole( 'textbox', { name: 'Add title' } )
				.fill( renamed );
			await save( page );
			await expect(
				page
					.getByRole( 'region', { name: 'Editor content' } )
					.getByText( `Past occurrences keep the title "${ old }".` ),
			).toBeVisible();
			await visitor.goto( upcoming );
			await expect( heading ).toHaveText( renamed );
			await visitor.goto( past );
			await expect( heading ).toHaveText( old );
		} );

		await test.step( 'rename them too', async () => {
			await rename.click();
			await expect(
				page.getByTestId( 'snackbar' ).filter( { hasText: `Past occurrences renamed to "${ renamed }".` } ),
			).toBeVisible();
			await expect( rename ).toHaveCount( 0 );
			await visitor.reload();
			await expect( heading ).toHaveText( renamed );
		} );
	} );

	test( 'a date that comes back keeps its own title and comments', async ( { page, browser } ) => {
		await seed( [ [ 'Ann', 7 ] ], { weekdays: [ 'MO', 'TH' ] } );

		const guest = `Guest author ${ Date.now() }`;
		const comment = `See you there ${ Date.now() }`;

		await test.step( 'give a Monday and the Thursday after it titles, and the Thursday a comment', async () => {
			for ( const [ offset, title ] of [ [ 7, `Quiz night ${ Date.now() }` ], [ 10, guest ] ] ) {
				await openOccurrence( page, event.eventId, label( offset ) );
				await page
					.frameLocator( 'iframe[name="editor-canvas"]' )
					.getByRole( 'textbox', { name: 'Add title' } )
					.fill( title );
				await publish( page );
			}

			await page.goto( occurrenceUrl( 10 ) );
			await page.getByRole( 'textbox', { name: 'Comment' } ).fill( comment );
			await page.getByRole( 'button', { name: 'Post Comment' } ).click();
			await expect( page.getByText( comment ) ).toBeVisible();
		} );

		await test.step( 'remove Thursdays, then change Mondays to Thursdays', async () => {
			await openSchedule( page, event.eventId );
			await toggleWeekdays( page, [ 'Thursday' ] );
			await save( page );
			await openSchedule( page, event.eventId );
			await toggleWeekdays( page, [ 'Thursday', 'Monday' ] );
			await save( page );
		} );

		const visitor = await view( browser, occurrenceUrl( 10 ) );

		await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( guest );
		await expect( visitor.getByText( comment ) ).toBeVisible();
		await expect(
			attendees( visitor ).getByRole( 'link', { name: 'Ann', exact: true } ),
			'Ann RSVPed to the Monday',
		).toHaveCount( 0 );
	} );

	test( 'RSVPs open a set time before each occurrence', async ( { page, browser } ) => {
		await seed();

		// Enough days for the first occurrence to be open, and three short of the second.
		const today = new Date().toISOString().slice( 0, 10 );
		const days = ( ( new Date( scheduleDay( 0 ).iso ) - new Date( today ) ) / ( 24 * 60 * 60 * 1000 ) ) + 4;

		await openSchedule( page, event.eventId );
		await expectSentConfig( page, {
			rsvpClosesBeforeMeta: 'gatherpress_rsvp_closes_before',
			rsvpOpensBeforeMeta: 'gatherpress_rsvp_opens_before',
			rsvpWindowMaxAmount: 999,
		} );
		await openPanel( page, 'RSVP settings' );
		await page.getByRole( 'combobox', { name: 'Opens: unit' } ).selectOption( { label: 'Days' } );
		await page.getByRole( 'spinbutton', { name: 'Opens' } ).fill( String( days ) );
		await save( page );

		const member = await view( browser, occurrenceUrl( 7 ), 'Ann' );
		const opensOn = scheduleDay( 7 - days ).label;

		await expect( rsvpBlock( member ).getByText( `RSVPs open on ${ opensOn }` ) ).toBeVisible();
		await expect( rsvpBlock( member ).getByRole( 'button', { name: 'RSVP', exact: true } ) ).toHaveCount( 0 );

		await member.goto( occurrenceUrl( 0 ) );
		await attend( member );
	} );

	test( 'a visitor finds each occurrence in the Event Calendar', async ( { page, browser } ) => {
		await seed();
		// Its address stays the same.
		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ event.eventId }`,
			method: 'POST',
			data: { title: `<3 ${ event.title }` },
		} );
		await page.goto( '/wp-admin/post-new.php?post_type=page' );
		await page.waitForFunction( () => window.wp?.blocks?.getBlockType( 'gatherpress/calendar' ) );

		// The editor has the values its blocks share with the server (#3246).
		await expectSentConfig( page, {
			calendarMaxEventDays: 366,
			calendarMaxUnits: { month: 12, week: 5, day: 7 },
			calendarWeekdays: [ 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' ],
			customFormat: '__gatherpress_custom__',
			occurrenceMaxCount: 50,
		} );

		const calendar = await page.evaluate( () => {
			const { createBlock, createBlocksFromInnerBlocksTemplate, serialize } = window.wp.blocks;
			const { attributes, innerBlocks } = window.wp.data
				.select( 'core/blocks' )
				.getBlockVariations( 'core/query' )
				.find( ( { name } ) => 'gatherpress-calendar' === name );

			return serialize(
				createBlock( 'core/query', attributes, createBlocksFromInnerBlocksTemplate( innerBlocks ) ),
			);
		} );

		pageId = await createPage( calendar );

		const visitor = await view( browser, `/?page_id=${ pageId }` );
		const entries = visitor.getByRole( 'button', { name: `<3 ${ event.title }` } );
		const month = scheduleDay( 0 ).label.replace( / \d+,/, '' );
		const mondays = [ 0, 7, 14, 21, 28 ].filter(
			( offset ) => scheduleDay( offset ).iso.slice( 0, 7 ) === scheduleDay( 0 ).iso.slice( 0, 7 ),
		);

		await visitor.getByRole( 'link', { name: 'Next Month' } ).click();
		await expect( visitor.getByRole( 'heading', { name: month } ) ).toBeVisible();
		await expect( entries ).toHaveCount( mondays.length );

		await entries.nth( 1 ).click();

		const dialog = visitor.getByRole( 'dialog' );

		await expect( dialog ).toContainText( label( 7 ) );
		await dialog.getByRole( 'link', { name: `<3 ${ event.title }` } ).click();
		await expect( visitor ).toHaveURL( occurrenceUrl( 7 ) );
	} );

	test( 'every occurrence ends at the same time when the clocks change during the first', async ( { browser } ) => {
		// The night clocks in New York go forward: into the second Sunday of March.
		const year = new Date().getUTCFullYear() + 1;
		const sunday = 14 - ( ( new Date( Date.UTC( year, 2, 1 ) ).getUTCDay() + 6 ) % 7 );
		const day = ( date ) => new Date( Date.UTC( year, 2, date ) ).toISOString().slice( 0, 10 );
		const key = ( date ) => `${ day( date ).replaceAll( '-', '' ) }T220000`;

		await seed( [], {
			weekdays: [ 'SA' ],
			dates: { start: `${ day( sunday - 1 ) } 22:00:00`, end: `${ day( sunday ) } 04:00:00` },
		} );

		const slug = event.title.toLowerCase().replaceAll( ' ', '-' );
		const visitor = await view( browser, `/event/${ slug }/${ key( sunday - 1 ) }/` );

		await expect( eventDate( visitor ) ).toContainText( '4:00 am' );
		await visitor.goto( `/event/${ slug }/${ key( sunday + 6 ) }/` );
		await expect( eventDate( visitor ) ).toContainText( '4:00 am' );

		// Calendars get the usual six hours for the series, and five for that night.
		const response = await visitor.request.get( new URL( '../ical/', visitor.url() ).href );
		const [ , series, night ] = ( await response.text() ).split( 'BEGIN:VEVENT' );

		expect( series ).toContain( 'DURATION:PT21600S' );
		expect( night ).toContain( 'DURATION:PT18000S' );
		expect( night ).toContain( `RECURRENCE-ID;TZID=America/New_York:${ key( sunday - 1 ) }` );
	} );

	test( 'later occurrences keep their time when the first starts in the hour the clocks skip', async ( { page, browser } ) => {
		// 2:30 am on the second Sunday of March, when clocks in New York go from 2:00 to 3:00 am.
		const year = new Date().getUTCFullYear() + 1;
		const sunday = 14 - ( ( new Date( Date.UTC( year, 2, 1 ) ).getUTCDay() + 6 ) % 7 );
		const day = ( date ) => new Date( Date.UTC( year, 2, date ) ).toISOString().slice( 0, 10 );
		const key = ( date, time ) => `${ day( date ).replaceAll( '-', '' ) }T${ time }`;

		await seed( [], {
			weekdays: [ 'SU' ],
			dates: { start: `${ day( sunday ) } 02:30:00`, end: `${ day( sunday ) } 04:30:00` },
		} );

		// The organizer changes the schedule, with the first date shown as 3:30 am.
		await openSchedule( page, event.eventId );
		await repeatEveryWeeks( page, 2 );
		await save( page );

		const slug = event.title.toLowerCase().replaceAll( ' ', '-' );
		const visitor = await view( browser, `/event/${ slug }/${ key( sunday, '033000' ) }/` );

		await expect( eventDate( visitor ) ).toContainText( '3:30 am' );
		await visitor.goto( `/event/${ slug }/${ key( sunday + 14, '023000' ) }/` );
		await expect( eventDate( visitor ) ).toContainText( '2:30 am' );
		await expect( eventDate( visitor ) ).toContainText( '4:30 am' );
	} );

	test( "a visitor's calendar gets the whole series, or the one occurrence they download", async ( { page, browser } ) => {
		await seed();

		await test.step( 'an organizer cancels one occurrence and moves another', async () => {
			await openOccurrence( page, event.eventId, label( 7 ) );
			await page.getByRole( 'combobox', { name: 'Occurrence status' } ).selectOption( 'Canceled' );
			await publish( page );
			await openOccurrence( page, event.eventId, label( 14 ) );
			await moveOccurrence( page, scheduleDay( 15 ).label );
			await publish( page );
		} );

		const visitor = await view( browser, occurrenceUrl( 21 ) );
		const local = ( name, offset ) => `${ name };TZID=America/New_York:${ occurrenceKey( offset ) }`;
		// The entries for this event, each as its lines, since a feed has the site's other events too.
		const entries = async ( url ) => {
			const response = await visitor.request.get( url );
			const calendar = ( await response.text() ).replace( /\r\n[ \t]/g, '' );

			expect( calendar ).toContain( 'BEGIN:VTIMEZONE\r\nTZID:America/New_York\r\n' );

			return calendar
				.split( 'BEGIN:VEVENT\r\n' )
				.slice( 1 )
				.map( ( entry ) => entry.split( '\r\n' ) )
				.filter( ( lines ) => lines.includes( `SUMMARY:${ event.title }` ) );
		};
		const uid = `UID:gatherpress_${ event.eventId }`;

		await test.step( "the event's own download and the feed have the series, with those changes", async () => {
			const plain = new URL( '../ical/', visitor.url() ).href;

			for ( const url of [ plain, '/feed/ical/' ] ) {
				const [ series, moved, ...others ] = await entries( url );

				expect( others, url ).toHaveLength( 0 );
				expect( series ).toEqual(
					expect.arrayContaining( [
						local( 'DTSTART', 0 ),
						'RRULE:FREQ=WEEKLY;BYDAY=MO',
						local( 'EXDATE', 7 ),
						uid,
					] ),
				);
				expect( moved ).toEqual(
					expect.arrayContaining( [ local( 'DTSTART', 15 ), local( 'RECURRENCE-ID', 14 ), uid ] ),
				);
			}
		} );

		await test.step( "an occurrence's download has that one alone, as part of its series", async () => {
			const downloaded = await entries( new URL( 'ical/', visitor.url() ).href );

			expect( downloaded ).toHaveLength( 1 );
			expect( downloaded[ 0 ] ).toEqual(
				expect.arrayContaining( [ local( 'DTSTART', 21 ), local( 'RECURRENCE-ID', 21 ), uid ] ),
			);
			expect( downloaded[ 0 ].join( '\n' ) ).not.toContain( 'RRULE' );
		} );
	} );

	test( 'the frame of each embedded occurrence names its date', async ( { browser } ) => {
		await seed();

		const { baseURL } = test.info().project.use;
		const plainUrl = occurrenceUrl( 0 ).replace( `${ occurrenceKey( 0 ) }/`, '' );
		const urls = [ occurrenceUrl( 0 ), occurrenceUrl( 7 ), plainUrl ].map( ( path ) => new URL( path, baseURL ).href );
		const names = [
			`“${ event.title }, ${ scheduleDay( 0 ).label }”`,
			`“${ event.title }, ${ scheduleDay( 7 ).label }”`,
			`“${ event.title }”`,
		];

		pageId = await createPage(
			urls
				.map(
					( url ) =>
						`<!-- wp:embed ${ JSON.stringify( { url, type: 'wp-embed' } ) } -->\n` +
						`<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">\n${ url }\n</div></figure>\n` +
						'<!-- /wp:embed -->',
				)
				.join( '\n\n' ),
		);

		const visitor = await view( browser, `/?page_id=${ pageId }` );
		const frames = visitor.locator( 'iframe.wp-embedded-content' );

		await test.step( 'on the same site', async () => {
			await expect( frames ).toHaveCount( names.length );

			for ( const [ index, name ] of names.entries() ) {
				await expect( frames.nth( index ) ).toHaveAttribute( 'title', new RegExp( `^${ name } — ` ) );
			}
		} );

		await test.step( 'on another site, which finds the embed in the page', async () => {
			// The plain URL's page goes to the next occurrence, so another site embeds that one.
			for ( const [ url, name ] of [ [ urls[ 0 ], names[ 0 ] ], [ urls[ 1 ], names[ 1 ] ], [ urls[ 2 ], names[ 0 ] ] ] ) {
				await visitor.goto( url );

				const endpoint = await visitor
					.locator( 'link[type="application/json+oembed"]' )
					.first()
					.getAttribute( 'href' );
				const response = await visitor.request.get( endpoint );
				const { html } = await response.json();
				const title = await visitor.evaluate(
					( markup ) =>
						new window.DOMParser().parseFromString( markup, 'text/html' ).querySelector( 'iframe' ).title,
					html,
				);

				expect( title ).toMatch( new RegExp( `^${ name } — ` ) );
			}
		} );
	} );

	test( 'an event list shows every occurrence, or each event once', async ( { page, browser } ) => {
		await seed();

		const query = {
			queryId: 1,
			namespace: 'gatherpress-event-query',
			query: {
				perPage: 3,
				postType: 'gatherpress_event',
				gatherpress_event_query: 'upcoming',
				include_unfinished: 1,
				order: 'asc',
				orderBy: 'datetime',
				inherit: false,
				search: event.title,
			},
		};

		pageId = await createPage(
			`<!-- wp:query ${ JSON.stringify( query ) } --><div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-title {"isLink":true} /-->
<!-- wp:gatherpress/event-date /-->
<!-- /wp:post-template --></div><!-- /wp:query -->`,
		);

		const visitor = await view( browser, `/?page_id=${ pageId }` );
		const entries = visitor.locator( '.wp-block-post-template > li' );

		await expect( entries ).toHaveCount( 3 );

		for ( const [ index, offset ] of [ 0, 7, 14 ].entries() ) {
			await expect( entries.nth( index ) ).toContainText( label( offset ) );
			await expect( entries.nth( index ).getByRole( 'link', { name: event.title } ) ).toHaveAttribute(
				'href',
				new RegExp( `${ occurrenceUrl( offset ) }$` ),
			);
		}

		await page.goto( `/wp-admin/post.php?post=${ pageId }&action=edit` );
		await page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByText( event.title )
			.first()
			.waitFor( { timeout: 30000 } );
		await page.evaluate( () => {
			const { select, dispatch } = window.wp.data;
			const [ block ] = select( 'core/block-editor' ).getBlocks();

			dispatch( 'core/block-editor' ).selectBlock( block.clientId );
		} );
		await page.getByRole( 'checkbox', { name: 'Show Repeating Events Once' } ).check();
		await save( page );

		await visitor.reload();
		await expect( entries ).toHaveCount( 1 );
		await expect( entries ).toContainText( label( 0 ) );
	} );

	test( 'an event that stops repeating shows its own title in a list, not one its first occurrence had (#3203)', async ( { page, browser } ) => {
		await seed();

		const kickoff = `Kickoff night ${ Date.now() }`;
		const query = {
			queryId: 1,
			namespace: 'gatherpress-event-query',
			query: {
				perPage: 1,
				postType: 'gatherpress_event',
				gatherpress_event_query: 'upcoming',
				include_unfinished: 1,
				order: 'asc',
				orderBy: 'datetime',
				inherit: false,
				search: event.title,
			},
		};

		pageId = await createPage(
			`<!-- wp:query ${ JSON.stringify( query ) } --><div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-title {"isLink":true} /-->
<!-- /wp:post-template --></div><!-- /wp:query -->`,
		);

		await openOccurrence( page, event.eventId, label( 0 ) );
		await page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByRole( 'textbox', { name: 'Add title' } )
			.fill( kickoff );
		await publish( page );

		const visitor = await view( browser, `/?page_id=${ pageId }` );
		const entry = visitor.locator( '.wp-block-post-template > li' );

		await expect( entry ).toHaveText( kickoff );

		const editOccurrence = page.locator( '#wpadminbar' ).getByRole( 'menuitem', { name: 'Edit Occurrence' } );

		await page.goto( occurrenceUrl( 0 ) );
		await expect( editOccurrence ).toBeVisible();

		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ event.eventId }`,
			method: 'POST',
			data: { gatherpress_repeat: { pattern: null } },
		} );

		// The organizer edits the event itself, since a change to its one occurrence would show nowhere.
		await page.goto( occurrenceUrl( 0 ) );
		await expect( page.locator( '#wp-admin-bar-edit' ) ).toBeVisible();
		await expect( editOccurrence ).toHaveCount( 0 );

		await visitor.reload();
		await expect( entry ).toHaveText( event.title );

		await entry.getByRole( 'link' ).click();
		await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( event.title );
	} );

	test( "a series under way stays in an upcoming list when another event's dates can't be stored (#3189)", async ( { browser } ) => {
		await seed( [], { first: -42 } );
		other = await seedEvent( requestUtils, 'Chess club', [], { content, first: -42 } );

		const listOf = ( { title } ) =>
			`<!-- wp:query ${ JSON.stringify( {
				queryId: 1,
				namespace: 'gatherpress-event-query',
				query: {
					perPage: 1,
					postType: 'gatherpress_event',
					gatherpress_event_query: 'upcoming',
					include_unfinished: 1,
					order: 'asc',
					orderBy: 'datetime',
					inherit: false,
					search: title,
				},
			} ) } --><div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-title /-->
<!-- /wp:post-template --></div><!-- /wp:query -->`;
		const repeatOn = ( weekdays ) =>
			requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ event.eventId }`,
				method: 'POST',
				data: { gatherpress_repeat: { pattern: { frequency: 'WEEKLY', interval: 1, weekdays } } },
			} );

		pageId = await createPage( `${ listOf( event ) }${ listOf( other ) }` );

		const visitor = await view( browser, `/?page_id=${ pageId }` );
		const entries = visitor.locator( '.wp-block-post-template > li' );

		await expect( entries ).toHaveText( [ event.title, other.title ] );

		await setIndexFailure( requestUtils, true );

		try {
			await repeatOn( [ 'MO', 'WE' ] );
			await visitor.reload();
			await expect( entries.filter( { hasText: other.title } ) ).toHaveCount( 1 );
		} finally {
			await setIndexFailure( requestUtils, false );
		}

		// Saved again once it works, the event is back too.
		await repeatOn( [ 'MO', 'TH' ] );
		await visitor.reload();
		await expect( entries ).toHaveText( [ event.title, other.title ] );
	} );

	test( 'the previous and next links of an occurrence lead to other events (#3192)', async ( { browser } ) => {
		const links = [ 'previous', 'next' ]
			.map( ( type ) => `<!-- wp:post-navigation-link ${ JSON.stringify( { type, showTitle: true } ) } /-->` )
			.join( '' );

		await seed( [], { content: links } );
		// Starts after the event does, and before the occurrence the visitor opens.
		other = await seedEvent( requestUtils, 'Chess club', [], { content: links, first: 2, weekdays: [ 'WE' ] } );

		const visitor = await view( browser, occurrenceUrl( 7 ) );
		const previous = visitor.locator( '.entry-content .post-navigation-link-previous' );
		const next = visitor.locator( '.entry-content .post-navigation-link-next' );

		await expect( next ).toContainText( other.title );
		await expect( previous.filter( { hasText: event.title } ) ).toHaveCount( 0 );

		await next.getByRole( 'link' ).click();
		await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( other.title );
		await expect( previous ).toContainText( event.title );
	} );

	test( 'a visitor pages through an event list, and each occurrence keeps its own RSVP count (#3239)', async ( { browser } ) => {
		await seed( [
			[ 'Ann', 0 ],
			[ 'Ann', 7 ],
			[ 'Ben', 7 ],
			[ 'Ann', 14 ],
			[ 'Ben', 14 ],
			[ 'Cal', 14 ],
		] );

		const query = {
			queryId: 1,
			namespace: 'gatherpress-event-query',
			enhancedPagination: true,
			query: {
				perPage: 2,
				postType: 'gatherpress_event',
				gatherpress_event_query: 'upcoming',
				include_unfinished: 1,
				order: 'asc',
				orderBy: 'datetime',
				inherit: false,
				search: event.title,
			},
		};

		pageId = await createPage(
			`<!-- wp:query ${ JSON.stringify( query ) } --><div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:gatherpress/event-date /-->
<!-- wp:gatherpress/rsvp-count /-->
<!-- /wp:post-template -->
<!-- wp:query-pagination --><!-- wp:query-pagination-previous /--><!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->
</div><!-- /wp:query -->`,
		);

		const visitor = await view( browser, `/?page_id=${ pageId }` );
		const entries = visitor.locator( '.wp-block-post-template > li' );
		const expectCounts = async ( rows ) => {
			await expect( entries ).toHaveCount( rows.length );

			for ( const [ index, [ offset, count ] ] of rows.entries() ) {
				await expect( entries.nth( index ) ).toContainText( label( offset ) );
				await expect( entries.nth( index ).locator( '.wp-block-gatherpress-rsvp-count' ) ).toHaveText( count );
			}
		};
		const firstPage = [ [ 0, /^\s*1 attendee\s*$/i ], [ 7, /^\s*2 attendees\s*$/i ] ];
		const secondPage = [ [ 14, /^\s*3 attendees\s*$/i ], [ 21, /^\s*0 attendees\s*$/i ] ];

		await expectCounts( firstPage );
		// Gone after a full page load, which would show the right counts anyway.
		await visitor.evaluate( () => {
			window.gatherpressSamePage = true;
		} );

		await visitor.getByRole( 'link', { name: 'Next Page' } ).click();
		await expectCounts( secondPage );
		await visitor.getByRole( 'link', { name: 'Previous Page' } ).click();
		await expectCounts( firstPage );
		expect( await visitor.evaluate( () => window.gatherpressSamePage ) ).toBe( true );
	} );
} );

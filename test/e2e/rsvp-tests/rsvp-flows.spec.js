const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectEmails, setMailLog } = require( '../helpers/mail-log' );
const { expectNoJoinLink, joinLink, makeOnline, newJoinLink } = require( '../helpers/online-event' );
const { createPerson, deletePerson, openAs: openPageAs } = require( '../helpers/people' );
const { createEvent, getRsvpEventContent, startEventFromPattern } = require( '../helpers/rsvp-event' );
const { draftDuring, hideNameDuring, moderateDuringPromotion } = require( '../helpers/rsvp-lock' );
const { scheduleDay, seedEvent: seedRepeatingEvent } = require( '../helpers/repeating-event' );
const { attend, attendees, closeModal, rsvpBlock, status } = require( '../helpers/rsvp-page' );
const { openOccurrence, openSchedule, publish, repeatEveryFourWeeks, save } = require( '../helpers/schedule-editor' );

/**
 * RSVPs to an event, as members, visitors and organizers make and see them.
 *
 * Each test has its own event, made from GatherPress's "Event with RSVP"
 * pattern and an RSVP Form, and its own people.
 */
test.describe( 'RSVP flows', () => {
	let requestUtils;
	let content;
	let title;
	let eventIds;
	let userIds;
	let contexts;

	/**
	 * Create the test's event.
	 *
	 * @param {Object} meta Event settings.
	 *
	 * @return {Promise<number>} The event's post ID.
	 */
	const seedEvent = async ( meta = {} ) => {
		title = `RSVP flows ${ Date.now() }`;

		const id = await createEvent( requestUtils, { title, content, meta } );

		eventIds.push( id );

		return id;
	};

	/**
	 * Open an event as someone else than the administrator.
	 *
	 * @param {Object}      browser The browser.
	 * @param {number}      eventId The event's post ID.
	 * @param {string|null} name    A new member's name, or null for a visitor without an account.
	 *
	 * @return {Promise<Object>} Their page.
	 */
	const openAs = async ( browser, eventId, name = null ) => {
		const person = name ? await createPerson( requestUtils, name ) : null;

		if ( person ) {
			userIds.push( person.id );
		}

		const page = await openPageAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }`, person );

		contexts.push( page.context() );

		return page;
	};

	/**
	 * RSVP new members to an event, in order.
	 *
	 * @param {number}   eventId The event's post ID.
	 * @param {string[]} names   Their names.
	 * @param {number}   guests  How many guests each brings.
	 *
	 * @return {Promise<Object>} Each one's email address, by name.
	 */
	const seedRsvps = async ( eventId, names, guests = 0 ) => {
		const emails = {};

		for ( const name of names ) {
			const { id, email } = await createPerson( requestUtils, name );

			userIds.push( id );
			emails[ name ] = email;

			const { success } = await requestUtils.rest( {
				path: '/gatherpress/v1/event/rsvp',
				method: 'POST',
				data: { post_id: eventId, user_id: id, status: 'attending', guests },
			} );

			expect( success, `The RSVP of ${ name }` ).toBe( true );
		}

		return emails;
	};

	const rsvpForm = ( page ) => page.getByRole( 'form', { name: 'RSVP' } );

	/**
	 * RSVP with the RSVP Form, and wait for its answer.
	 *
	 * @param {Object} page  The page.
	 * @param {string} name  The visitor's name.
	 * @param {string} email The visitor's email address.
	 */
	const sendForm = async ( page, name, email ) => {
		await rsvpForm( page ).getByRole( 'textbox', { name: 'Name' } ).fill( name );
		await rsvpForm( page ).getByRole( 'textbox', { name: 'Email' } ).fill( email );

		// The form takes one RSVP every 15 seconds from an IP address, and every test has the same one.
		await expect( async () => {
			const [ response ] = await Promise.all( [
				page.waitForResponse( /event\/rsvp-form/ ),
				rsvpForm( page ).getByRole( 'button', { name: 'Submit' } ).click(),
			] );

			expect( response.status() ).toBe( 200 );
		} ).toPass( { intervals: [ 2000 ], timeout: 20000 } );

		// Hidden in the form until the RSVP is saved.
		await expect( rsvpForm( page ).getByText( /check your email/ ) ).toBeVisible();
	};

	/**
	 * Read the link in the only email about the event, which asks a visitor to confirm their RSVP.
	 *
	 * @since TBD
	 *
	 * @param {string} email The visitor's email address.
	 *
	 * @return {Promise<string>} The link.
	 */
	const readConfirmUrl = async ( email ) => {
		const mails = await requestUtils.rest( { path: '/gatherpress-e2e/v1/mail', params: { search: title } } );

		expect( mails.map( ( { to } ) => to ) ).toEqual( [ email ] );

		const [ , href ] = /href="([^"]*gatherpress_rsvp_token=[^"]*)"/.exec( mails[ 0 ].message );

		return href.replace( /&(?:amp|#038);/g, '&' );
	};

	/**
	 * Hold what the blocks do as a page starts, until `finishStarting()` is called in it, as on a busy device.
	 *
	 * They read the data the page came with after a frame, or 35 or 100 ms without one. Click from the page
	 * meanwhile, since Playwright waits for frames before it clicks.
	 *
	 * @since TBD
	 *
	 * @param {Object} page The page, before it loads.
	 */
	const holdStart = ( page ) =>
		page.addInitScript( () => {
			const { requestAnimationFrame: nextFrame, setTimeout: wait } = window;
			let held = [];

			window.requestAnimationFrame = ( callback ) => {
				if ( ! held ) {
					return nextFrame( callback );
				}

				held.push( callback );

				// Not the ID of a real frame, which the page could cancel with it.
				return 0;
			};
			window.setTimeout = ( callback, delay, ...args ) =>
				held && [ 35, 100 ].includes( delay ) ? 0 : wait( callback, delay, ...args );
			// A click before the buttons work would submit the form for browsers without JavaScript.
			window.addEventListener( 'submit', ( event ) => event.preventDefault() );
			window.finishStarting = () => {
				const callbacks = held;

				held = null;
				callbacks.forEach( ( callback ) => nextFrame( callback ) );
			};
		} );

	const openRsvpsScreen = ( page, eventId ) =>
		page.goto( `/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp&post_id=${ eventId }` );

	const rsvpRow = ( page, name ) =>
		page.locator( 'tr.gatherpress-rsvp' ).filter( { has: page.getByRole( 'checkbox', { name: `Select ${ name }` } ) } );
	const rsvpResponse = ( page, name ) => rsvpRow( page, name ).locator( '.column-response' );

	const promotion = ( email ) => [
		email,
		`Your RSVP for ${ title } is confirmed`,
		[ 'A spot has opened up' ],
	];

	test.beforeAll( async ( { browser } ) => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
		await setMailLog( requestUtils, true );

		const context = await browser.newContext( { baseURL, storageState } );

		content = await getRsvpEventContent( await context.newPage() );
		await context.close();
	} );

	test.beforeEach( () => {
		eventIds = [];
		userIds = [];
		contexts = [];
	} );

	test.afterEach( async () => {
		await Promise.all( contexts.map( ( context ) => context.close() ) );

		for ( const id of eventIds ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ id }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}

		for ( const id of userIds ) {
			await deletePerson( requestUtils, id );
		}
	} );

	test.afterAll( async () => {
		await setMailLog( requestUtils, false );
		await requestUtils.request.dispose();
	} );

	test( 'an organizer publishes an event from the pattern, and it takes RSVPs', async ( { page } ) => {
		title = `RSVP flows ${ Date.now() }`;

		await test.step( 'publish the event', async () => {
			await startEventFromPattern( page );
			await page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.getByRole( 'textbox', { name: 'Add title' } )
				.fill( title );
			await page.getByRole( 'button', { name: 'Publish', exact: true } ).click();
			await page
				.getByRole( 'region', { name: 'Editor publish' } )
				.getByRole( 'button', { name: 'Publish', exact: true } )
				.click();
			await expect( page.getByTestId( 'snackbar' ).getByText( 'Event published.' ) ).toBeVisible();
			eventIds.push( Number( new URL( page.url() ).searchParams.get( 'post' ) ) );
		} );

		await test.step( 'RSVP to it', async () => {
			await page.goto( `/?p=${ eventIds[ 0 ] }` );
			await expect( attendees( page ) ).toContainText( 'No one is attending this event yet.' );
			await attend( page );
		} );
	} );

	test( 'an organizer renames a dropdown item in the RSVP Form, and it still hides once the event has passed', async ( { browser, page } ) => {
		const attributes = JSON.stringify( {
			text: '<a href="#">Menu</a>',
			metadata: { name: 'Menu', gatherpressRsvpFormVisibility: { whenPast: 'hide' } },
		} );
		// Characters that HTML uses stay as they are typed.
		const newName = 'Tea <hot> & cake';

		title = `RSVP flows ${ Date.now() }`;

		const eventId = await createEvent( requestUtils, {
			title,
			content: `<!-- wp:gatherpress/rsvp-form --><div class="wp-block-gatherpress-rsvp-form"><!-- wp:gatherpress/dropdown {"label":"More"} --><div class="wp-block-gatherpress-dropdown"><a href="#" class="wp-block-gatherpress-dropdown__trigger">More</a><div class="wp-block-gatherpress-dropdown__menu"><!-- wp:gatherpress/dropdown-item ${ attributes } --><div class="wp-block-gatherpress-dropdown-item"><a href="#">Menu</a></div><!-- /wp:gatherpress/dropdown-item --></div></div><!-- /wp:gatherpress/dropdown --></div><!-- /wp:gatherpress/rsvp-form -->`,
		} );

		eventIds.push( eventId );

		await test.step( 'type the new name', async () => {
			await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );

			const editor = page.frameLocator( 'iframe[name="editor-canvas"]' );
			const item = editor.getByRole( 'document', { name: 'Block: Dropdown Item' } );

			await editor.locator( '.wp-block-gatherpress-dropdown__trigger' ).click();
			await page.getByRole( 'button', { name: 'Open Dropdown' } ).click();
			await item.click();
			await page.keyboard.press( 'ControlOrMeta+A' );
			await page.keyboard.type( newName );
			await expect( item ).toHaveText( newName );
			await save( page );
		} );

		const visitor = await openAs( browser, eventId );
		const dropdown = visitor.locator( '.wp-block-gatherpress-dropdown' );

		await dropdown.getByText( 'More' ).click();
		await expect( dropdown.getByText( newName, { exact: true } ) ).toBeVisible();

		await test.step( 'the event passes', async () => {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'POST',
				data: {
					meta: {
						gatherpress_datetime: JSON.stringify( {
							dateTimeStart: '2020-01-01 18:00:00',
							dateTimeEnd: '2020-01-01 20:00:00',
							timezone: 'America/New_York',
						} ),
					},
				},
			} );
			await visitor.reload();
			await dropdown.getByText( 'More' ).click();
			await expect( dropdown.getByText( newName, { exact: true } ) ).toBeHidden();
		} );
	} );

	test( 'a member RSVPs, then changes to not attending', async ( { browser } ) => {
		const page = await openAs( browser, await seedEvent(), 'Mia' );

		await test.step( 'close the modal without answering', async () => {
			await rsvpBlock( page ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();
			await closeModal( page );
			await expect( attendees( page ) ).toContainText( 'Attending (0)' );
		} );

		await test.step( 'attend', async () => {
			await attend( page );
			await closeModal( page );
			await expect( status( page, 'Attending' ) ).toBeVisible();
			await expect( attendees( page ) ).toContainText( 'Attending (1)' );
			await expect( attendees( page ).getByRole( 'link', { name: 'Mia', exact: true } ) ).toBeVisible();
		} );

		await test.step( 'change to not attending', async () => {
			await page.reload();
			await rsvpBlock( page ).getByRole( 'button', { name: 'Edit RSVP' } ).click();
			await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Not Attending' } ).click();
			await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
			await expect( status( page, 'Not Attending' ) ).toBeVisible();
		} );

		await test.step( 'find the answer saved', async () => {
			await page.reload();
			await expect( status( page, 'Not Attending' ) ).toBeVisible();
			await expect( attendees( page ) ).toContainText( 'Attending (0)' );
		} );
	} );

	test( 'a member RSVPs with a plain button, on a page without a modal', async ( { browser } ) => {
		const answer = ( text, button ) => `
			<!-- wp:paragraph --><p>${ text }</p><!-- /wp:paragraph -->
			<!-- wp:buttons --><div class="wp-block-buttons">
			<!-- wp:button {"tagName":"button","className":"gatherpress-rsvp--trigger-update"} -->
			<div class="wp-block-button gatherpress-rsvp--trigger-update"><button type="button" class="wp-block-button__link wp-element-button">${ button }</button></div>
			<!-- /wp:button --></div><!-- /wp:buttons -->
		`;
		const attributes = JSON.stringify( {
			serializedInnerBlocks: JSON.stringify( {
				attending: answer( 'You are going.', 'Give up my place' ),
				not_attending: answer( 'You are not going.', 'Attend' ),
			} ),
		} ).replaceAll( '--', '\\u002d\\u002d' ).replaceAll( '<', '\\u003c' ).replaceAll( '>', '\\u003e' );

		title = `RSVP flows ${ Date.now() }`;

		const eventId = await createEvent( requestUtils, {
			title,
			content: `<!-- wp:gatherpress/rsvp ${ attributes } --><div class="wp-block-gatherpress-rsvp">${ answer( 'Are you going?', 'Attend' ) }</div><!-- /wp:gatherpress/rsvp -->`,
		} );

		eventIds.push( eventId );

		const page = await openAs( browser, eventId, 'Lou' );
		const errors = [];

		page.on( 'pageerror', ( { message } ) => errors.push( message ) );

		await rsvpBlock( page ).getByRole( 'button', { name: 'Attend' } ).click();
		await expect( rsvpBlock( page ).getByText( 'You are going.' ) ).toBeVisible();
		await rsvpBlock( page ).getByRole( 'button', { name: 'Give up my place' } ).click();
		await expect( rsvpBlock( page ).getByText( 'You are not going.' ) ).toBeVisible();

		// The modal is closed a moment after the new answer shows.
		await page.waitForTimeout( 500 );
		expect( errors ).toEqual( [] );
	} );

	test( 'a member joins the waiting list of a full event, and gets a spot once one is free', async ( { browser } ) => {
		const eventId = await seedEvent( { gatherpress_capacity: 1 } );
		const first = await openAs( browser, eventId, 'Noa' );

		await attend( first );

		const second = await openAs( browser, eventId, 'Oli' );

		await attend( second, 'You’re Wait Listed' );
		await closeModal( second );
		await expect( status( second, 'Waiting List' ) ).toBeVisible();

		await first.getByRole( 'dialog' ).getByRole( 'button', { name: 'Not Attending' } ).click();
		await expect( first.getByRole( 'dialog' ) ).toHaveCount( 0 );

		await second.reload();
		await expect( status( second, 'Attending' ) ).toBeVisible();
		await expect( attendees( second ).getByRole( 'link', { name: 'Oli', exact: true } ) ).toBeVisible();
	} );

	test( 'a member brings guests, up to the limit', async ( { browser } ) => {
		const page = await openAs( browser, await seedEvent( { gatherpress_guest_limit: 2 } ), 'Pia' );

		await attend( page );

		const guests = page.getByRole( 'dialog' ).getByRole( 'spinbutton', { name: 'Number of guests?' } );

		await expect( guests ).toHaveAttribute( 'max', '2' );
		await guests.fill( '2' );
		await guests.blur();
		await expect( status( page, '+2 guests' ) ).toBeVisible();
		await expect( attendees( page ) ).toContainText( 'Attending (3)' );

		await page.reload();
		await expect( status( page, '+2 guests' ) ).toBeVisible();
		await expect( attendees( page ) ).toContainText( 'Attending (3)' );
		await expect( attendees( page ).getByText( '+2 guests' ) ).toBeVisible();
	} );

	test( 'a member on the waiting list becomes anonymous, and keeps their place in line', async ( { browser } ) => {
		const eventId = await seedEvent( {
			gatherpress_capacity: 1,
			gatherpress_enable_anonymous_rsvp: true,
		} );

		await seedRsvps( eventId, [ 'Ren' ] );

		const member = await openAs( browser, eventId, 'Sam' );

		await attend( member, 'You’re Wait Listed' );
		await seedRsvps( eventId, [ 'Toni' ] );

		const anonymous = member.getByRole( 'dialog' ).getByRole( 'checkbox', { name: 'List me as anonymous' } );
		const saved = member.waitForResponse( /event\/rsvp$/, { timeout: 5000 } );

		await anonymous.check();
		expect( await ( await saved ).json() ).toMatchObject( {
			success: true,
			status: 'waiting_list',
			anonymous: 1,
		} );

		const visitor = await openAs( browser, eventId );

		await expect( attendees( visitor ) ).toContainText( 'Waiting List (2)' );
		expect( await ( await visitor.request.get( visitor.url() ) ).text() ).not.toMatch( /\bsam\b/i );

		await member.reload();
		await expect( status( member, 'Waiting List' ) ).toBeVisible();
		await rsvpBlock( member ).getByRole( 'button', { name: 'Edit RSVP' } ).filter( { visible: true } ).click();
		await expect( anonymous ).toBeChecked();

		// Ren leaves, and the spot goes to Sam rather than to Toni, who came later.
		await requestUtils.rest( {
			path: '/gatherpress/v1/event/rsvp',
			method: 'POST',
			data: { post_id: eventId, user_id: userIds[ 0 ], status: 'not_attending' },
		} );
		await member.reload();
		await expect( status( member, 'Attending' ) ).toBeVisible();
	} );

	test( 'an anonymous attendee sees their own name, and only organizers see it too', async ( { browser, page } ) => {
		const eventId = await seedEvent( { gatherpress_enable_anonymous_rsvp: true } );
		const member = await openAs( browser, eventId, 'Quinn' );

		await rsvpBlock( member ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();
		await member.getByRole( 'dialog' ).getByRole( 'checkbox', { name: 'List me as anonymous' } ).check();
		await member.getByRole( 'dialog' ).getByRole( 'button', { name: 'Attend', exact: true } ).click();
		await expect( member.getByRole( 'dialog', { name: 'You’re Attending' } ) ).toBeVisible();

		// The list loads again as they RSVP. After a reload, it comes with the page.
		for ( const reload of [ false, true ] ) {
			if ( reload ) {
				await member.reload();
			}

			const name = attendees( member ).locator( '.gatherpress-tooltip' );

			await expect( name ).toContainText( 'Quinn' );
			await expect( name ).toHaveAttribute( 'data-gatherpress-tooltip', 'Others see “Anonymous”' );
			// What a screen reader reads, which the tooltip script adds.
			await expect( name ).toContainText( '(Others see “Anonymous”)' );
		}

		// An organizer who changes their RSVP in the attendee manager, which sends this, doesn't show their name.
		for ( const changed of [ 'not_attending', 'attending' ] ) {
			await requestUtils.rest( {
				path: '/gatherpress/v1/event/rsvp',
				method: 'POST',
				data: { post_id: eventId, user_id: userIds[ 0 ], status: changed },
			} );
		}

		// Another member, and a visitor.
		for ( const login of [ 'Rory', undefined ] ) {
			const other = await openAs( browser, eventId, login );

			await expect( attendees( other ) ).toContainText( 'Attending (1)' );
			await expect( attendees( other ) ).toContainText( 'Anonymous' );

			// The page also loads the attendees over REST, so check what that sends, not only what shows.
			const received = [];

			await other.route( /event\/rsvp-status-html/, async ( route ) => {
				const response = await route.fetch();

				received.push( await response.text() );
				await route.fulfill( { response } );
			} );
			await other.reload();
			await expect.poll( () => received.join( '' ) ).toContain( 'Anonymous' );
			received.push( await ( await other.request.get( other.url() ) ).text() );
			expect( received.join( '' ), 'What their browser gets' ).not.toMatch( /quinn|others see/i );
		}

		await openRsvpsScreen( page, eventId );
		await expect( page.locator( 'tr.gatherpress-rsvp' ) ).toContainText( 'Quinn' );
	} );

	test( 'a member who becomes anonymous just as an organizer changes their RSVP is not listed by name', async ( {
		browser,
	} ) => {
		const eventId = await seedEvent( { gatherpress_enable_anonymous_rsvp: true } );

		await seedRsvps( eventId, [ 'Quinn' ] );

		const visitor = await openAs( browser, eventId );

		await expect( attendees( visitor ) ).toContainText( 'Quinn' );

		// What the attendee manager sends, which says nothing about anonymity.
		await hideNameDuring( requestUtils, eventId, userIds[ 0 ], () =>
			requestUtils.rest( {
				path: '/gatherpress/v1/event/rsvp',
				method: 'POST',
				data: { post_id: eventId, user_id: userIds[ 0 ], status: 'attending' },
			} ),
		);

		await visitor.reload();
		await expect( attendees( visitor ) ).toContainText( 'Attending (1)' );
		await expect( attendees( visitor ) ).toContainText( 'Anonymous' );
		await expect( attendees( visitor ) ).not.toContainText( 'Quinn' );
	} );

	test( 'a member who asks to be anonymous is not listed by name once the event stops allowing it', async ( { browser } ) => {
		const eventId = await seedEvent( { gatherpress_enable_anonymous_rsvp: true } );
		const hidden = await openAs( browser, eventId, 'Quinn' );

		await rsvpBlock( hidden ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();
		await hidden.getByRole( 'dialog' ).getByRole( 'checkbox', { name: 'List me as anonymous' } ).check();
		await hidden.getByRole( 'dialog' ).getByRole( 'button', { name: 'Attend', exact: true } ).click();
		await expect( hidden.getByRole( 'dialog', { name: 'You’re Attending' } ) ).toBeVisible();

		// Someone else has the page open, and the box checked, as the organizer turns the option off.
		const member = await openAs( browser, eventId, 'Robin' );
		const dialog = member.getByRole( 'dialog', { name: 'RSVP to this event' } );
		const anonymous = dialog.getByRole( 'checkbox', { name: 'List me as anonymous' } );
		const attendButton = dialog.getByRole( 'button', { name: 'Attend', exact: true } );
		const messages = [];

		member.on( 'dialog', async ( alert ) => {
			messages.push( alert.message() );
			await alert.accept();
		} );
		await rsvpBlock( member ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();
		await anonymous.check();
		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ eventId }`,
			method: 'POST',
			data: { meta: { gatherpress_enable_anonymous_rsvp: false } },
		} );
		await attendButton.click();
		await expect.poll( () => messages.join( '' ) ).toContain( 'allow anonymous RSVPs' );

		const visitor = await openAs( browser, eventId );

		await expect( attendees( visitor ) ).toContainText( 'Attending (1)' );
		await expect( attendees( visitor ) ).toContainText( 'Anonymous' );
		await expect( attendees( visitor ) ).not.toContainText( 'Robin' );

		// The box is still checked, so showing the name is their own choice.
		await anonymous.uncheck();
		await attendButton.click();
		await expect( member.getByRole( 'dialog', { name: 'You’re Attending' } ) ).toBeVisible();

		// The first one changes their RSVP, and stays anonymous.
		await hidden.reload();
		await rsvpBlock( hidden ).getByRole( 'button', { name: 'Edit RSVP' } ).click();
		await hidden.getByRole( 'dialog' ).getByRole( 'button', { name: 'Not Attending' } ).click();
		await expect( hidden.getByRole( 'dialog' ) ).toHaveCount( 0 );
		await expect( status( hidden, 'Not Attending' ) ).toBeVisible();
		await visitor.reload();
		await expect( attendees( visitor ) ).toContainText( 'Robin' );
		await expect( attendees( visitor ) ).not.toContainText( 'Quinn' );
		await attendees( visitor ).getByRole( 'button', { name: /Attending/ } ).click();
		await attendees( visitor ).getByText( 'Not Attending (1)' ).click();
		await expect( attendees( visitor ) ).toContainText( 'Anonymous' );
		await expect( attendees( visitor ) ).not.toContainText( 'Quinn' );
	} );

	for ( const [ list, change ] of [
		[ 'the list', ( blocks ) => blocks ],
		[
			'a list without its filter',
			( blocks ) => blocks.replace( /<!-- wp:gatherpress\/dropdown .*?<!-- \/wp:gatherpress\/dropdown -->/gs, '' ),
		],
	] ) {
		test( `a visitor can show every attendee when ${ list } shows only some`, async ( { browser } ) => {
			const limited = change( content ).replace(
				'<!-- wp:gatherpress/rsvp-response {',
				'<!-- wp:gatherpress/rsvp-response {"rsvpLimitEnabled":true,"rsvpLimit":2,',
			);

			title = `RSVP flows ${ Date.now() }`;

			const eventId = await createEvent( requestUtils, {
				title,
				content: limited,
				meta: { gatherpress_guest_limit: 5 },
			} );

			eventIds.push( eventId );
			await seedRsvps( eventId, [ 'Rae' ], 3 );

			const visitor = await openAs( browser, eventId );
			const shown = attendees( visitor ).locator( '[data-id]' ).filter( { visible: true } );
			const showAll = attendees( visitor ).getByRole( 'button', { name: 'Show all' } );

			// Guests aren't listed, so there's nothing more to show.
			await expect( shown ).toHaveCount( 1 );
			await expect( showAll ).toBeHidden();

			await seedRsvps( eventId, [ 'Sol', 'Tam' ] );

			// The page asks for the attendees once its buttons work.
			const ready = visitor.waitForResponse( /event\/rsvp-status-html/ );

			await visitor.reload();
			await ready;
			await expect( shown ).toHaveCount( 2 );
			await showAll.click();
			await expect( shown ).toHaveCount( 3 );

			await attendees( visitor ).getByRole( 'button', { name: 'Show fewer' } ).click();
			await expect( shown ).toHaveCount( 2 );
		} );
	}

	test( 'a list a visitor expanded stays expanded when it refreshes', async ( { browser } ) => {
		title = `RSVP flows ${ Date.now() }`;

		const eventId = await createEvent( requestUtils, {
			title,
			content: content.replace(
				'<!-- wp:gatherpress/rsvp-response {',
				'<!-- wp:gatherpress/rsvp-response {"rsvpLimitEnabled":true,"rsvpLimit":2,',
			),
		} );

		eventIds.push( eventId );
		await seedRsvps( eventId, [ 'Rae', 'Sol', 'Tam' ] );

		const visitor = await openAs( browser, eventId );
		const shown = attendees( visitor ).locator( '[data-id]' ).filter( { visible: true } );
		let refresh;
		const clicked = new Promise( ( resolve ) => {
			refresh = resolve;
		} );

		// The page loads the attendees again as it opens. Hold that until the visitor has clicked.
		await visitor.route( /event\/rsvp-status-html/, async ( route ) => {
			await clicked;
			await route.continue();
		} );

		// The page asks for them once its buttons work.
		const ready = visitor.waitForRequest( /event\/rsvp-status-html/ );

		await visitor.reload();
		await ready;
		await attendees( visitor ).getByRole( 'button', { name: 'Show all' } ).click();
		await expect( shown ).toHaveCount( 3 );

		const first = await shown.first().elementHandle();

		refresh();
		// The refresh puts new rows in place of the old ones.
		await expect.poll( () => first.evaluate( ( row ) => row.isConnected ) ).toBe( false );
		await expect( shown ).toHaveCount( 3 );

		await attendees( visitor ).getByRole( 'button', { name: 'Show fewer' } ).click();
		await expect( shown ).toHaveCount( 2 );
	} );

	test( 'an RSVP made before the page has fully started still shows', async ( { browser } ) => {
		const eventId = await seedEvent();
		const member = await openAs( browser, eventId, 'Uma' );

		await holdStart( member );
		await member.reload();

		const dialog = member.getByRole( 'dialog', { name: 'RSVP to this event' } );

		// Clicked from the page, since Playwright waits for frames before it clicks.
		await expect( async () => {
			await rsvpBlock( member )
				.getByRole( 'button', { name: 'RSVP', exact: true } )
				.evaluate( ( button ) => button.click() );
			await expect( dialog ).toBeVisible( { timeout: 500 } );
		} ).toPass( { timeout: 10000 } );
		await dialog
			.getByRole( 'button', { name: 'Attend', exact: true } )
			.evaluate( ( button ) => button.click() );
		await expect( member.getByText( 'Your RSVP was updated.' ) ).toBeAttached();
		await member.evaluate( () => window.finishStarting() );

		await expect( member.getByRole( 'dialog', { name: 'You’re Attending' } ) ).toBeVisible();
		await expect( status( member, 'Attending' ) ).toBeVisible();
		await expect( attendees( member ) ).toContainText( 'Attending (1)' );
	} );

	test( 'an RSVP made before the page has fully started keeps the anonymous choice', async ( { browser } ) => {
		const eventId = await seedEvent( { gatherpress_enable_anonymous_rsvp: true } );
		const member = await openAs( browser, eventId, 'Vic' );

		await requestUtils.rest( {
			path: '/gatherpress/v1/event/rsvp',
			method: 'POST',
			data: { post_id: eventId, user_id: userIds.at( -1 ), status: 'not_attending', anonymous: 1 },
		} );
		await holdStart( member );
		await member.reload();

		const dialog = member.getByRole( 'dialog' );

		await expect( async () => {
			await rsvpBlock( member )
				.getByRole( 'button', { name: 'Edit RSVP' } )
				.evaluate( ( button ) => button.click() );
			await expect( dialog ).toBeVisible( { timeout: 500 } );
		} ).toPass( { timeout: 10000 } );
		await dialog.getByRole( 'button', { name: 'Attending', exact: true } ).evaluate( ( button ) => button.click() );
		await expect( member.getByText( 'Your RSVP was updated.' ) ).toBeAttached();

		const visitor = await openAs( browser, eventId );

		await expect( attendees( visitor ) ).toContainText( 'Attending (1)' );
		await expect( attendees( visitor ) ).toContainText( 'Anonymous' );
		await expect( attendees( visitor ) ).not.toContainText( 'Vic' );
	} );

	test( 'a visitor is asked to log in, and comes back to the event', async ( { browser } ) => {
		const page = await openAs( browser, await seedEvent() );
		const eventUrl = page.url();

		await rsvpBlock( page ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();

		const link = page.getByRole( 'dialog', { name: 'Login Required' } ).getByRole( 'link', { name: 'Login' } );
		const { searchParams } = new URL( await link.getAttribute( 'href' ) );

		expect( searchParams.get( 'redirect_to' ) ).toBe( eventUrl );
	} );

	test( 'without JavaScript, the RSVP Form shows only the message that applies', async ( { browser } ) => {
		const eventId = await seedEvent();
		const context = await browser.newContext( {
			baseURL: test.info().project.use.baseURL,
			javaScriptEnabled: false,
			storageState: { cookies: [], origins: [] },
		} );

		contexts.push( context );

		const page = await context.newPage();
		const messages = page.getByText( /^(Thank you for your RSVP|This event has|RSVPs (open|closed) on)/ );
		const shown = messages.filter( { visible: true } );

		await page.goto( `/?p=${ eventId }` );
		await expect( rsvpForm( page ).getByRole( 'textbox', { name: 'Email' } ) ).toBeVisible();
		await expect( messages ).not.toHaveCount( 0 );
		await expect( shown ).toHaveCount( 0 );

		await page.goto( `/?p=${ eventId }&gatherpress_rsvp_success=true` );
		await expect( shown ).toHaveText( [ 'Thank you for your RSVP!' ] );
		await expect( rsvpForm( page ).getByRole( 'textbox', { name: 'Email' } ) ).toBeHidden();
	} );

	test( 'an RSVP shows when the script that announces it is slow to load', async ( { browser } ) => {
		const eventId = await seedEvent();
		const member = await openAs( browser, eventId, 'Wes' );

		// WordPress starts the blocks once the page is ready. Hold the script past that, or for a second when the
		// page waits for it, as it should.
		await member.addInitScript( () => {
			document.addEventListener( 'DOMContentLoaded', () => {
				window.isReady = true;
			} );
		} );
		await member.route( /script-modules\/a11y\//, async ( route ) => {
			await member.waitForFunction( () => window.isReady, null, { timeout: 1000, polling: 25 } ).catch( () => {} );
			await route.continue();
		} );
		await member.reload();
		await attend( member );
		await expect( status( member, 'Attending' ) ).toBeVisible();
	} );

	test( 'a visitor RSVPs by email, and is attending only after confirming', async ( { browser } ) => {
		const eventId = await seedEvent();
		const page = await openAs( browser, eventId );
		const email = `ray-${ Date.now() }@example.test`;
		const link = newJoinLink();
		let confirmUrl;

		await makeOnline( requestUtils, eventId, link );

		await test.step( 'send the RSVP Form', async () => {
			await sendForm( page, 'Ray', email );
			await page.reload();
			await expectNoJoinLink( page, eventId, link );
			await expect( attendees( page ) ).toContainText( 'Attending (0)' );
		} );

		await test.step( 'read the email', async () => {
			confirmUrl = await readConfirmUrl( email );
		} );

		await test.step( 'open the link, which confirms nothing by itself', async () => {
			const newTitle = `I <3 ${ title }`;

			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'POST',
				data: { title: newTitle },
			} );
			await page.goto( confirmUrl );
			await expect( page.getByRole( 'heading', { name: 'Confirm your RSVP' } ) ).toBeVisible();
			await expect( page.getByText( `confirm your RSVP for ${ newTitle }.` ) ).toBeVisible();
			await expect( page.getByRole( 'link', { name: newTitle, exact: true } ) ).toBeVisible();
			expect( await page.content() ).not.toContain( link );

			const other = await openAs( browser, eventId );

			await expect( attendees( other ) ).toContainText( 'Attending (0)' );
		} );

		await test.step( 'confirm', async () => {
			await page.getByRole( 'button', { name: 'Confirm RSVP' } ).click();
			await expect( status( page, 'Attending' ) ).toBeVisible();
			await expect( attendees( page ) ).toContainText( 'Attending (1)' );
			await expect( attendees( page ) ).toContainText( 'Ray' );
			await expect( joinLink( page ) ).toHaveAttribute( 'href', link );
		} );
	} );

	test( 'a visitor can not confirm an RSVP for a date the organizer removed', async ( { browser, page } ) => {
		const { eventId, title: seededTitle } = await seedRepeatingEvent( requestUtils, 'RSVP flows', [], { content } );

		title = seededTitle;
		eventIds.push( eventId );

		const { link } = await requestUtils.rest( { path: `/wp/v2/gatherpress_events/${ eventId }` } );
		const visitor = await openAs( browser, eventId );
		const email = `sky-${ Date.now() }@example.test`;
		const removed = `${ scheduleDay( 7 ).label } 7:00 pm is no longer on the schedule, so your RSVP wasn't confirmed.`;
		let confirmUrl;

		await test.step( 'RSVP to the second occurrence, and open the link in the email', async () => {
			await visitor.goto( `${ link }${ scheduleDay( 7 ).iso.replaceAll( '-', '' ) }T190000/` );
			await sendForm( visitor, 'Sky', email );
			confirmUrl = await readConfirmUrl( email );
			await visitor.goto( confirmUrl );
			await expect( visitor.getByRole( 'button', { name: 'Confirm RSVP' } ) ).toBeVisible();
		} );

		await test.step( 'remove that occurrence', async () => {
			await openSchedule( page, eventId );
			await repeatEveryFourWeeks( page );
			await save( page );
		} );

		await test.step( 'press the button, and open the link again', async () => {
			await visitor.getByRole( 'button', { name: 'Confirm RSVP' } ).click();
			await expect( visitor.getByText( removed ) ).toBeVisible();

			await visitor.goto( confirmUrl );
			await expect( visitor.getByText( removed ) ).toBeVisible();
			await expect( visitor.getByRole( 'button', { name: 'Confirm RSVP' } ) ).toHaveCount( 0 );

			await visitor.getByRole( 'link', { name: 'View event' } ).click();
			await expect( attendees( visitor ) ).toContainText( 'Attending (0)' );
		} );

		await test.step( 'see the RSVP still waiting, as the organizer', async () => {
			await openRsvpsScreen( page, eventId );

			const row = page.locator( 'tr.gatherpress-rsvp' );

			await expect( row ).toHaveCount( 1 );
			await expect( row ).toContainText( scheduleDay( 7 ).label );
			await expect( row ).toContainText( 'Pending' );
		} );
	} );

	test( 'a visitor can not confirm an RSVP for a date the organizer canceled', async ( { browser, page } ) => {
		const { eventId, title: seededTitle } = await seedRepeatingEvent( requestUtils, 'RSVP flows', [], { content } );

		title = seededTitle;
		eventIds.push( eventId );

		const { link } = await requestUtils.rest( { path: `/wp/v2/gatherpress_events/${ eventId }` } );
		const visitor = await openAs( browser, eventId );
		const email = `kit-${ Date.now() }@example.test`;
		const label = `${ scheduleDay( 7 ).label } 7:00 pm`;
		const canceled = `${ label } has been canceled, so your RSVP wasn't confirmed.`;
		let confirmUrl;

		await test.step( 'RSVP to the second occurrence, and open the link in the email', async () => {
			await visitor.goto( `${ link }${ scheduleDay( 7 ).iso.replaceAll( '-', '' ) }T190000/` );
			await sendForm( visitor, 'Kit', email );
			confirmUrl = await readConfirmUrl( email );
			await visitor.goto( confirmUrl );
			await expect( visitor.getByRole( 'button', { name: 'Confirm RSVP' } ) ).toBeVisible();
		} );

		await test.step( 'cancel that occurrence', async () => {
			await openOccurrence( page, eventId, label );
			await page.getByRole( 'combobox', { name: 'Occurrence status' } ).selectOption( 'Canceled' );
			await publish( page );
		} );

		await test.step( 'press the button, and open the link again', async () => {
			await visitor.getByRole( 'button', { name: 'Confirm RSVP' } ).click();
			await expect( visitor.getByText( canceled ) ).toBeVisible();

			await visitor.goto( confirmUrl );
			await expect( visitor.getByText( canceled ) ).toBeVisible();
			await expect( visitor.getByRole( 'button', { name: 'Confirm RSVP' } ) ).toHaveCount( 0 );
		} );

		await test.step( 'see the canceled occurrence, without the RSVP', async () => {
			await visitor.getByRole( 'link', { name: 'View event' } ).click();
			await expect( rsvpBlock( visitor ).getByRole( 'button', { name: 'Canceled' } ) ).toBeVisible();
			await expect( attendees( visitor ) ).toContainText( 'Attending (0)' );
		} );
	} );

	test( 'an organizer approves a visitor who has not confirmed', async ( { browser, page } ) => {
		const eventId = await seedEvent();
		const visitor = await openAs( browser, eventId );

		await sendForm( visitor, 'Sam', `sam-${ Date.now() }@example.test` );
		await openRsvpsScreen( page, eventId );

		const row = page.locator( 'tr.gatherpress-rsvp' );

		await expect( row ).toContainText( 'Pending' );
		await row.hover();
		await row.getByRole( 'link', { name: 'Approve', exact: true } ).click();
		await expect( row ).toContainText( 'Approved' );

		await visitor.reload();
		await expect( attendees( visitor ) ).toContainText( 'Attending (1)' );
		await expect( attendees( visitor ) ).toContainText( 'Sam' );
	} );

	test( 'an organizer removes one member, and removes and blocks another, in the attendee manager', async ( {
		browser,
		page,
	} ) => {
		const eventId = await seedEvent();
		const people = {};

		for ( const name of [ 'Ada', 'Ben' ] ) {
			people[ name ] = await createPerson( requestUtils, name );
			userIds.push( people[ name ].id );

			await requestUtils.rest( {
				path: '/gatherpress/v1/event/rsvp',
				method: 'POST',
				data: { post_id: eventId, user_id: people[ name ].id, status: 'attending' },
			} );
		}

		await test.step( 'remove Ada, and remove and block Ben', async () => {
			await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );

			const editor = page.frameLocator( 'iframe[name="editor-canvas"]' );
			const members = editor.locator( '.components-form-token-field' );
			const token = ( name ) => members.locator( '.components-form-token-field__token' ).filter( { hasText: name } );

			await expect( editor.locator( '[data-type="gatherpress/rsvp-response"]' ).first() ).toContainText( 'Ada' );
			await expect( editor.locator( '[data-type="gatherpress/rsvp-response"]' ).first() ).toContainText( 'Attending (2)' );
			await editor.locator( '[data-type="gatherpress/rsvp-response"]' ).first().click( { position: { x: 5, y: 5 } } );
			await page.locator( '.block-editor-block-toolbar' ).getByRole( 'button', { name: 'Edit', exact: true } ).click();

			await token( 'Ada' ).getByRole( 'button' ).click();
			await page.getByRole( 'dialog', { name: 'Remove Ada?' } ).getByRole( 'button', { name: 'Remove', exact: true } ).click();
			await expect( token( 'Ada' ) ).toHaveCount( 0 );

			await token( 'Ben' ).getByRole( 'button' ).click();
			await page.getByRole( 'dialog', { name: 'Remove Ben?' } ).getByRole( 'button', { name: 'Remove and block' } ).click();
			await expect( token( 'Ben' ) ).toHaveCount( 0 );

			// The preview shows the change without reloading the editor. The toggle keeps its "Edit" label.
			await page.locator( '.block-editor-block-toolbar' ).getByRole( 'button', { name: 'Edit', exact: true } ).click();
			await expect( editor.locator( '[data-type="gatherpress/rsvp-response"]' ).first() ).not.toContainText( 'Ada' );
			await expect( editor.locator( '[data-type="gatherpress/rsvp-response"]' ).first() ).not.toContainText( 'Ben' );
			await expect( editor.locator( '[data-type="gatherpress/rsvp-response"]' ).first() ).toContainText( 'Attending (0)' );
		} );

		await test.step( 'Ada can RSVP again', async () => {
			const ada = await openPageAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }`, people.Ada );

			contexts.push( ada.context() );
			await attend( ada );
		} );

		await test.step( 'Ben cannot', async () => {
			const ben = await openPageAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }`, people.Ben );
			const refusal = ben.waitForEvent( 'dialog' );

			contexts.push( ben.context() );
			ben.on( 'dialog', ( dialog ) => dialog.dismiss() );
			await rsvpBlock( ben ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();
			await ben.getByRole( 'dialog', { name: 'RSVP to this event' } ).getByRole( 'button', { name: 'Attend', exact: true } ).click();

			expect( ( await refusal ).message() ).toContain( 'there was an issue processing your RSVP' );
			await ben.reload();
			await expect( attendees( ben ) ).not.toContainText( 'Ben' );
		} );
	} );

	for ( const action of [ 'Unapprove', 'Spam', 'Delete' ] ) {
		test( `the next in line moves up when an organizer uses ${ action } on an attendee`, async ( {
			browser,
			page,
		} ) => {
			const eventId = await seedEvent( { gatherpress_capacity: 2 } );
			const emails = await seedRsvps( eventId, [ 'Tess', 'Uma', 'Vic', 'Wes' ] );
			const visitor = await openAs( browser, eventId );

			await expect( attendees( visitor ) ).toContainText( 'Tess' );
			await openRsvpsScreen( page, eventId );
			await expect( rsvpResponse( page, 'Vic' ) ).toHaveText( 'Waiting List' );

			await rsvpRow( page, 'Tess' ).hover();
			await rsvpRow( page, 'Tess' ).getByRole( 'link', { name: action, exact: true } ).click();

			await expect( rsvpResponse( page, 'Vic' ) ).toHaveText( 'Attending' );
			await expect( rsvpResponse( page, 'Uma' ) ).toHaveText( 'Attending' );
			await expect( rsvpResponse( page, 'Wes' ) ).toHaveText( 'Waiting List' );

			await visitor.reload();
			await expect( attendees( visitor ) ).toContainText( 'Attending (2)' );
			await expect( attendees( visitor ) ).toContainText( 'Vic' );
			await expect( attendees( visitor ) ).not.toContainText( 'Tess' );

			await expectEmails( requestUtils, title, [ promotion( emails.Vic ) ] );
		} );
	}

	for ( const action of [ 'Unapprove', 'Spam', 'Delete' ] ) {
		test( `an organizer uses ${ action } on someone just as the waiting list moves up, and the next in line gets the spot`, async ( {
			browser,
			page,
		} ) => {
			const eventId = await seedEvent( { gatherpress_capacity: 1 } );
			const emails = await seedRsvps( eventId, [ 'Tess', 'Uma', 'Vic', 'Wes' ] );

			await openRsvpsScreen( page, eventId );
			await rsvpRow( page, 'Vic' ).hover();

			// Two more spots. Uma gets the first, and then Vic, who is next, is taken off the list.
			await moderateDuringPromotion(
				requestUtils,
				eventId,
				() =>
					requestUtils.rest( {
						path: `/wp/v2/gatherpress_events/${ eventId }`,
						method: 'POST',
						data: { meta: { gatherpress_capacity: 3 } },
					} ),
				() => rsvpRow( page, 'Vic' ).getByRole( 'link', { name: action, exact: true } ).click(),
			);

			const visitor = await openAs( browser, eventId );

			await expect( attendees( visitor ) ).toContainText( 'Attending (3)' );
			await expect( attendees( visitor ) ).toContainText( 'Uma' );
			await expect( attendees( visitor ) ).toContainText( 'Wes' );
			await expect( attendees( visitor ) ).not.toContainText( 'Vic' );
			await expectEmails( requestUtils, title, [ promotion( emails.Uma ), promotion( emails.Wes ) ] );
		} );
	}

	test( 'no one moves up when the event becomes a draft while an attendee is taken off, until it is published again', async ( {
		page,
	} ) => {
		const eventId = await seedEvent( { gatherpress_capacity: 1 } );
		const emails = await seedRsvps( eventId, [ 'Tess', 'Uma' ] );

		await test.step( 'delete the attendee, and draft the event meanwhile', async () => {
			await openRsvpsScreen( page, eventId );
			await rsvpRow( page, 'Tess' ).hover();
			await draftDuring( requestUtils, eventId, async () => {
				await rsvpRow( page, 'Tess' ).getByRole( 'link', { name: 'Delete', exact: true } ).click();
				await expect( rsvpRow( page, 'Tess' ) ).toHaveCount( 0 );
			} );
			await expect( rsvpResponse( page, 'Uma' ) ).toHaveText( 'Waiting List' );
			await expectEmails( requestUtils, title, [] );
		} );

		await test.step( 'publish the event again', async () => {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'POST',
				data: { status: 'publish' },
			} );
			await page.reload();
			await expect( rsvpResponse( page, 'Uma' ) ).toHaveText( 'Attending' );
			await expectEmails( requestUtils, title, [ promotion( emails.Uma ) ] );
		} );
	} );

	test( 'a bulk delete of an attendee and the first in line moves up, and emails, the one after', async ( { page } ) => {
		const eventId = await seedEvent( { gatherpress_capacity: 2 } );
		const emails = await seedRsvps( eventId, [ 'Tess', 'Uma', 'Vic', 'Wes' ] );

		await openRsvpsScreen( page, eventId );

		// An attendee, and the first in line for the spot that frees.
		for ( const name of [ 'Tess', 'Vic' ] ) {
			await rsvpRow( page, name ).getByRole( 'checkbox' ).check();
		}

		await page.locator( '#bulk-action-selector-top' ).selectOption( { label: 'Delete' } );
		await page.locator( '#doaction' ).click();

		await expect( rsvpRow( page, 'Tess' ) ).toHaveCount( 0 );
		await expect( rsvpRow( page, 'Vic' ) ).toHaveCount( 0 );
		await expect( rsvpResponse( page, 'Uma' ) ).toHaveText( 'Attending' );
		await expect( rsvpResponse( page, 'Wes' ) ).toHaveText( 'Attending' );

		await expectEmails( requestUtils, title, [ promotion( emails.Wes ) ] );
	} );
} );

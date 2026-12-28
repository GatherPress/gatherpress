const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectEmails, setMailLog } = require( '../helpers/mail-log' );
const { expectNoJoinLink, joinLink, makeOnline, newJoinLink } = require( '../helpers/online-event' );
const { createPerson, deletePerson, openAs: openPageAs } = require( '../helpers/people' );
const { createEvent, getRsvpEventContent, startEventFromPattern } = require( '../helpers/rsvp-event' );
const { draftDuring } = require( '../helpers/rsvp-lock' );
const { attend, attendees, closeModal, rsvpBlock, status } = require( '../helpers/rsvp-page' );
const { save } = require( '../helpers/schedule-editor' );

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

	test( 'an anonymous attendee is hidden from visitors, but not from organizers', async ( { browser, page } ) => {
		const eventId = await seedEvent( { gatherpress_enable_anonymous_rsvp: true } );
		const member = await openAs( browser, eventId, 'Quinn' );

		await rsvpBlock( member ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();
		await member.getByRole( 'dialog' ).getByRole( 'checkbox', { name: 'List me as anonymous' } ).check();
		await member.getByRole( 'dialog' ).getByRole( 'button', { name: 'Attend', exact: true } ).click();
		await expect( member.getByRole( 'dialog', { name: 'You’re Attending' } ) ).toBeVisible();

		const visitor = await openAs( browser, eventId );

		await expect( attendees( visitor ) ).toContainText( 'Attending (1)' );
		await expect( attendees( visitor ) ).toContainText( 'Anonymous' );

		// The page also loads the attendees over REST, so check what that sends, not only what shows.
		const received = [];

		await visitor.route( /event\/rsvp-status-html/, async ( route ) => {
			const response = await route.fetch();

			received.push( await response.text() );
			await route.fulfill( { response } );
		} );
		await visitor.reload();
		await expect.poll( () => received.join( '' ) ).toContain( 'Anonymous' );
		received.push( await ( await visitor.request.get( visitor.url() ) ).text() );
		expect( received.join( '' ), 'What a visitor’s browser gets' ).not.toMatch( /quinn/i );

		await openRsvpsScreen( page, eventId );
		await expect( page.locator( 'tr.gatherpress-rsvp' ) ).toContainText( 'Quinn' );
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
			await visitor.reload();
			await expect( shown ).toHaveCount( 2 );
			await showAll.click();
			await expect( shown ).toHaveCount( 3 );

			await attendees( visitor ).getByRole( 'button', { name: 'Show fewer' } ).click();
			await expect( shown ).toHaveCount( 2 );
		} );
	}

	test( 'a visitor is asked to log in, and comes back to the event', async ( { browser } ) => {
		const page = await openAs( browser, await seedEvent() );
		const eventUrl = page.url();

		await rsvpBlock( page ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();

		const link = page.getByRole( 'dialog', { name: 'Login Required' } ).getByRole( 'link', { name: 'Login' } );
		const { searchParams } = new URL( await link.getAttribute( 'href' ) );

		expect( searchParams.get( 'redirect_to' ) ).toBe( eventUrl );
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
			const mails = await requestUtils.rest( { path: '/gatherpress-e2e/v1/mail', params: { search: title } } );

			expect( mails.map( ( { to } ) => to ) ).toEqual( [ email ] );

			const [ , href ] = /href="([^"]*gatherpress_rsvp_token=[^"]*)"/.exec( mails[ 0 ].message );

			confirmUrl = href.replace( /&(?:amp|#038);/g, '&' );
		} );

		await test.step( 'open the link, which confirms nothing by itself', async () => {
			await page.goto( confirmUrl );
			await expect( page.getByRole( 'heading', { name: 'Confirm your RSVP' } ) ).toBeVisible();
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

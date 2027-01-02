const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectNoJoinLink, joinLink, newJoinLink } = require( '../helpers/online-event' );
const { createPerson, deletePerson, openAs } = require( '../helpers/people' );
const { scheduleDay } = require( '../helpers/repeating-event' );
const { createEvent, getRsvpEventContent } = require( '../helpers/rsvp-event' );
const { attend, closeModal } = require( '../helpers/rsvp-page' );
const { openOccurrence, openPanel, publish, save } = require( '../helpers/schedule-editor' );

/**
 * Events of a post type another plugin registers with GatherPress's event supports (#3007).
 */
test.describe( 'Custom event post type', () => {
	const REST_BASE = 'e2e_talk';

	let requestUtils;
	let content;
	let eventId;
	let meetupId;
	let userIds;
	let contexts;

	const setPlugin = ( status ) =>
		requestUtils.rest( {
			path: '/wp/v2/plugins/gatherpress-e2e-event-type/event-type',
			method: 'PUT',
			data: { status },
		} );

	const open = async ( browser, name ) => {
		const person = await createPerson( requestUtils, name );

		userIds.push( person.id );

		const page = await openAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }`, person );

		contexts.push( page.context() );

		return page;
	};

	test.beforeAll( async ( { browser } ) => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
		await setPlugin( 'active' );

		const context = await browser.newContext( { baseURL, storageState } );

		content = await getRsvpEventContent( await context.newPage() );
		await context.close();
	} );

	test.beforeEach( () => {
		eventId = null;
		meetupId = null;
		userIds = [];
		contexts = [];
	} );

	test.afterEach( async () => {
		await Promise.all( contexts.map( ( context ) => context.close() ) );

		if ( eventId ) {
			await requestUtils.rest( {
				path: `/wp/v2/${ REST_BASE }/${ eventId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}

		if ( meetupId ) {
			await requestUtils.rest( {
				path: `/wp/v2/e2e_meetup/${ meetupId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}

		for ( const id of userIds ) {
			await deletePerson( requestUtils, id );
		}
	} );

	test.afterAll( async () => {
		await setPlugin( 'inactive' );
		await requestUtils.request.dispose();
	} );

	test( 'keeps the capacity and online link an organizer sets, for its attendees only', async ( { page, browser } ) => {
		const link = newJoinLink();

		eventId = await createEvent( requestUtils, {
			title: `Custom event type test ${ Date.now() }`,
			content,
			restBase: REST_BASE,
		} );

		await test.step( 'set them in the editor', async () => {
			await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );
			await openPanel( page, 'RSVP settings' );
			await page.getByRole( 'spinbutton', { name: 'Capacity' } ).fill( '1' );
			await openPanel( page, 'Venue settings' );
			await page.getByRole( 'checkbox', { name: /This is an online/ } ).check();
			await page.getByRole( 'textbox', { name: /^Online .* link$/ } ).fill( link );
			await save( page );
		} );

		await test.step( 'they are there after a reload', async () => {
			await page.reload();
			await openPanel( page, 'RSVP settings' );
			await expect( page.getByRole( 'spinbutton', { name: 'Capacity' } ) ).toHaveValue( '1' );
			await openPanel( page, 'Venue settings' );
			await expect( page.getByRole( 'textbox', { name: /^Online .* link$/ } ) ).toHaveValue( link );
		} );

		await test.step( 'the first member gets the spot and the link', async () => {
			const first = await open( browser, 'Ida' );

			await expectNoJoinLink( first, eventId, link, REST_BASE );
			await attend( first );
			await closeModal( first );
			await expect( joinLink( first ) ).toHaveAttribute( 'href', link );
		} );

		await test.step( 'the next one goes on the waiting list, without the link', async () => {
			const second = await open( browser, 'Jon' );

			await attend( second, 'You’re Wait Listed' );
			await closeModal( second );
			await expectNoJoinLink( second, eventId, link, REST_BASE );
		} );
	} );

	test( 'an organizer who can publish the event type, but not posts, publishes one occurrence (#3197)', async ( {
		browser,
	} ) => {
		const { baseURL } = test.info().project.use;
		const { label } = scheduleDay( 7 );
		const title = `Meetup ${ Date.now() }`;
		const own = `Guest speaker ${ Date.now() }`;
		const meetup = await requestUtils.rest( {
			path: '/wp/v2/e2e_meetup',
			method: 'POST',
			data: {
				title,
				status: 'publish',
				// Without content, the editor covers its sidebar with a pattern chooser.
				content: '<!-- wp:paragraph --><p>A meetup.</p><!-- /wp:paragraph -->',
				meta: {
					gatherpress_datetime: JSON.stringify( {
						dateTimeStart: `${ scheduleDay( 0 ).iso } 19:00:00`,
						dateTimeEnd: `${ scheduleDay( 0 ).iso } 20:00:00`,
						timezone: 'America/New_York',
					} ),
				},
				gatherpress_repeat: { pattern: { frequency: 'WEEKLY', interval: 1, weekdays: [ 'MO' ] } },
			},
		} );

		meetupId = meetup.id;

		const manager = await createPerson( requestUtils, 'Mona' );

		userIds.push( manager.id );
		await requestUtils.rest( {
			path: `/wp/v2/users/${ manager.id }`,
			method: 'POST',
			data: { roles: [ 'e2e_meetup_manager' ] },
		} );

		const page = await openAs( browser, baseURL, '/wp-admin/', manager );
		// Meetups have no rewrite rules, so an occurrence is a query arg on the meetup's link.
		const occurrenceUrl = ( offset ) =>
			`${ meetup.link }&gatherpress_occurrence=${ scheduleDay( offset ).iso.replaceAll( '-', '' ) }T190000`;

		contexts.push( page.context() );

		await test.step( 'the editor offers to publish the occurrence, not to submit it for review', async () => {
			// A new account gets the Welcome guide, which hides the sidebar.
			await page.goto( `/wp-admin/post.php?post=${ meetupId }&action=edit` );
			await page.waitForFunction( () => window.wp?.data?.select( 'core/preferences' ) );

			const saved = page.waitForResponse(
				( response ) => response.url().includes( 'users%2Fme' ) || response.url().includes( 'users/me' ),
			);

			await page.evaluate( () =>
				window.wp.data.dispatch( 'core/preferences' ).set( 'core/edit-post', 'welcomeGuide', false ),
			);
			await saved;
			await openOccurrence( page, meetupId, `${ label } 7:00 pm` );
			await page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.getByRole( 'textbox', { name: 'Add title' } )
				.fill( own );
			await expect( page.getByRole( 'button', { name: 'Submit for Review' } ) ).toHaveCount( 0 );
			await publish( page );
		} );

		await test.step( 'a visitor sees the change on that occurrence only', async () => {
			const visitor = await openAs( browser, baseURL, occurrenceUrl( 7 ) );

			contexts.push( visitor.context() );
			await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( own );
			await visitor.goto( occurrenceUrl( 14 ) );
			await expect( visitor.getByRole( 'heading', { level: 1 } ) ).toHaveText( title );
		} );
	} );
} );

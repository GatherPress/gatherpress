const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectNoJoinLink, joinLink, newJoinLink } = require( '../helpers/online-event' );
const { createPerson, deletePerson, openAs } = require( '../helpers/people' );
const { createEvent, getRsvpEventContent } = require( '../helpers/rsvp-event' );
const { attend, closeModal } = require( '../helpers/rsvp-page' );
const { openPanel, save } = require( '../helpers/schedule-editor' );

/**
 * Events of a post type another plugin registers with GatherPress's event supports (#3007, #3051).
 */
test.describe( 'Custom event post type', () => {
	const REST_BASE = 'e2e_talk';

	let requestUtils;
	let content;
	let eventId;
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

	test( 'lists its events only in its own calendar feed (#3051)', async () => {
		const stamp = Date.now();
		const talk = `Talk ${ stamp }`;
		const event = `Event ${ stamp }`;
		const otherId = await createEvent( requestUtils, { title: event, content: '' } );

		eventId = await createEvent( requestUtils, { title: talk, content: '', restBase: REST_BASE } );

		/**
		 * The iCal feed of a post type's archive. A query string reaches it
		 * without the rewrite rules of a post type that was just activated.
		 *
		 * @param {string} postType The post type.
		 *
		 * @return {Promise<string>} The feed.
		 */
		const feed = async ( postType ) => {
			const response = await requestUtils.request.get( `/?post_type=${ postType }&feed=ical` );

			expect( response.headers()[ 'content-type' ] ).toContain( 'text/calendar' );

			return response.text();
		};

		try {
			const talks = await feed( 'e2e_talk' );
			const events = await feed( 'gatherpress_event' );

			expect( talks ).toContain( `SUMMARY:${ talk }` );
			expect( talks ).not.toContain( event );
			expect( events ).toContain( `SUMMARY:${ event }` );
			expect( events ).not.toContain( talk );
		} finally {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ otherId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );
} );

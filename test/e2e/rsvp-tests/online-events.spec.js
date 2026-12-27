const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectNoJoinLink, joinLink, makeOnline, newJoinLink } = require( '../helpers/online-event' );
const { createPerson, deletePerson, openAs } = require( '../helpers/people' );
const { deleteEvent, scheduleDay, seedEvent } = require( '../helpers/repeating-event' );
const { createEvent, getRsvpEventContent } = require( '../helpers/rsvp-event' );
const { attend, closeModal, rsvpBlock, status } = require( '../helpers/rsvp-page' );
const { openPanel, save } = require( '../helpers/schedule-editor' );

/**
 * Who gets the link to join an online event: its attendees, until it ends. Organizers see it in the editor.
 */
test.describe( 'Online events', () => {
	let requestUtils;
	let content;
	let link;
	let eventId;
	let userIds;
	let contexts;

	const open = async ( browser, path, name = null ) => {
		const person = name ? await createPerson( requestUtils, name ) : null;

		if ( person ) {
			userIds.push( person.id );
		}

		const page = await openAs( browser, test.info().project.use.baseURL, path, person );

		contexts.push( page.context() );

		return page;
	};

	const seedOnlineEvent = async ( meta = {} ) => {
		eventId = await createEvent( requestUtils, { title: `Online event test ${ Date.now() }`, content, meta } );
		await makeOnline( requestUtils, eventId, link );
	};

	test.beforeAll( async ( { browser } ) => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );

		const context = await browser.newContext( { baseURL, storageState } );

		content = await getRsvpEventContent( await context.newPage() );
		await context.close();
	} );

	test.beforeEach( () => {
		link = newJoinLink();
		eventId = null;
		userIds = [];
		contexts = [];
	} );

	test.afterEach( async () => {
		await Promise.all( contexts.map( ( context ) => context.close() ) );

		if ( eventId ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}

		for ( const id of userIds ) {
			await deletePerson( requestUtils, id );
		}
	} );

	test.afterAll( () => requestUtils.request.dispose() );

	test( 'an organizer makes an event online, and only an attendee gets the link', async ( { page, browser } ) => {
		eventId = await createEvent( requestUtils, { title: `Online event test ${ Date.now() }`, content } );

		await test.step( 'add the link in the editor', async () => {
			await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );
			await openPanel( page, 'Venue settings' );
			await page.getByRole( 'checkbox', { name: 'This is an online Event' } ).check();
			await page.getByRole( 'textbox', { name: 'Online Event link' } ).fill( link );
			await save( page );
		} );

		await test.step( 'a visitor does not get it', async () => {
			await expectNoJoinLink( await open( browser, `/?p=${ eventId }` ), eventId, link );
		} );

		const member = await open( browser, `/?p=${ eventId }`, 'Mia' );

		await test.step( 'a member gets it by attending', async () => {
			await expectNoJoinLink( member, eventId, link );
			await attend( member );
			await closeModal( member );
			await expect( joinLink( member ), 'Without a reload' ).toHaveAttribute( 'href', link );
			await member.reload();
			await expect( joinLink( member ), 'After a reload' ).toHaveAttribute( 'href', link );
		} );

		await test.step( 'and loses it by not attending', async () => {
			await rsvpBlock( member ).getByRole( 'button', { name: 'Edit RSVP' } ).click();
			await member.getByRole( 'dialog' ).getByRole( 'button', { name: 'Not Attending' } ).click();
			await expect( member.getByRole( 'dialog' ) ).toHaveCount( 0 );
			await expect( status( member, 'Not Attending' ) ).toBeVisible();
			await expectNoJoinLink( member, eventId, link );
		} );
	} );

	test( 'a member on the waiting list gets the link once they have a spot', async ( { browser } ) => {
		await seedOnlineEvent( { gatherpress_capacity: 1 } );

		const first = await open( browser, `/?p=${ eventId }`, 'Noa' );

		await attend( first );

		const second = await open( browser, `/?p=${ eventId }`, 'Oli' );

		await attend( second, 'You’re Wait Listed' );
		await closeModal( second );
		await expectNoJoinLink( second, eventId, link );

		await first.getByRole( 'dialog' ).getByRole( 'button', { name: 'Not Attending' } ).click();
		await expect( first.getByRole( 'dialog' ) ).toHaveCount( 0 );
		await second.reload();
		await expect( joinLink( second ) ).toHaveAttribute( 'href', link );
	} );

	test( 'the link is gone once the event is over', async ( { browser } ) => {
		await seedOnlineEvent();

		const member = await open( browser, `/?p=${ eventId }`, 'Pia' );

		await attend( member );
		await closeModal( member );
		await expect( joinLink( member ) ).toHaveAttribute( 'href', link );

		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ eventId }`,
			method: 'POST',
			data: {
				meta: {
					gatherpress_datetime: JSON.stringify( {
						dateTimeStart: '2024-05-06 18:00:00',
						dateTimeEnd: '2024-05-06 20:00:00',
						timezone: 'America/New_York',
					} ),
				},
			},
		} );
		await member.reload();
		await expectNoJoinLink( member, eventId, link );
	} );

	test( 'attending one occurrence of a repeating event gives the link of that one only', async ( { browser } ) => {
		const event = await seedEvent( requestUtils, 'Online series', [], { content } );
		const occurrence = ( offset ) =>
			`/event/${ event.title.toLowerCase().replaceAll( ' ', '-' ) }/${ scheduleDay( offset ).iso.replaceAll( '-', '' ) }T190000/`;

		try {
			await makeOnline( requestUtils, event.eventId, link );

			const member = await open( browser, occurrence( 7 ), 'Ann' );

			await attend( member );
			await closeModal( member );
			await expect( joinLink( member ) ).toHaveAttribute( 'href', link );
			await member.goto( occurrence( 14 ) );
			await expectNoJoinLink( member, event.eventId, link );
			await member.goto( occurrence( 7 ) );
			await expect( joinLink( member ) ).toHaveAttribute( 'href', link );
		} finally {
			await deleteEvent( requestUtils, event );
		}
	} );

	test( 'an organizer sees the link of each event in a list on a page', async ( { page } ) => {
		const title = `Online event list ${ Date.now() }`;
		const links = [ `${ link }-one`, `${ link }-two` ];
		const ids = [];
		const block = ( attributes = '' ) =>
			`<!-- wp:gatherpress/online-event ${ attributes }--><div class="wp-block-gatherpress-online-event"><!-- wp:gatherpress/online-event-link /--></div><!-- /wp:gatherpress/online-event -->`;
		let list;

		try {
			for ( const eventLink of links ) {
				ids.push( await createEvent( requestUtils, { title, content: '' } ) );
				await makeOnline( requestUtils, ids.at( -1 ), eventLink );
			}

			const query = JSON.stringify( {
				queryId: 1,
				query: { postType: 'gatherpress_event', perPage: 2, inherit: false, search: title },
			} );

			list = await requestUtils.createPage( {
				title,
				status: 'publish',
				content: `<!-- wp:query ${ query } --><div class="wp-block-query"><!-- wp:post-template -->${ block() }<!-- /wp:post-template --></div><!-- /wp:query -->${ block( `{"postId":${ ids[ 0 ] }} ` ) }`,
			} );

			await page.goto( `/wp-admin/post.php?post=${ list.id }&action=edit` );

			const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
			const shown = ( eventLink ) => canvas.locator( `a[href="${ eventLink }"]` ).filter( { visible: true } );

			// The first event's link shows in its row, and in the block after the list, which is set to that event.
			await expect( shown( links[ 0 ] ) ).toHaveCount( 2 );
			await expect( shown( links[ 1 ] ) ).toHaveCount( 1 );
		} finally {
			for ( const path of [
				...ids.map( ( id ) => `/wp/v2/gatherpress_events/${ id }` ),
				...( list ? [ `/wp/v2/pages/${ list.id }` ] : [] ),
			] ) {
				await requestUtils.rest( { path, method: 'DELETE', params: { force: true } } );
			}
		}
	} );
} );

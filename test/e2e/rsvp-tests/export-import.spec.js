const { readFileSync } = require( 'fs' );
const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { deletePerson } = require( '../helpers/people' );
const { createEvent } = require( '../helpers/rsvp-event' );
const { deleteEvent, scheduleDay, seedEvent } = require( '../helpers/repeating-event' );

const IMPORTER = '/wp/v2/plugins/wordpress-importer/wordpress-importer';

/**
 * Moving a repeating event to another site with WordPress's Export and Import tools (#2940).
 *
 * There is only one test site, so the event is deleted between the two, and so
 * is the account of someone the other site doesn't know.
 */
test.describe( 'Exporting and importing RSVPs', () => {
	let requestUtils;
	let event;
	let emails;

	const setImporter = ( status ) => requestUtils.rest( { path: IMPORTER, method: 'PUT', data: { status } } );

	/**
	 * Check that the RSVPs screen lists each RSVP as attending its own occurrence, and no others.
	 *
	 * @param {Object}  page The page.
	 * @param {Array[]} rows Each RSVP's attendee and day.
	 */
	const expectRsvps = async ( page, rows ) => {
		await page.goto( `/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp&post_id=${ event.eventId }` );

		const listed = page.locator( 'tr.gatherpress-rsvp' );

		await expect( listed ).toHaveCount( rows.length );

		for ( const [ name, offset ] of rows ) {
			const { label } = scheduleDay( offset );

			await expect(
				listed
					.filter( { hasText: emails[ name ] } )
					.filter( { hasText: label } )
					.filter( { hasText: 'Attending' } ),
				`${ name }: ${ label }`,
			).toHaveCount( 1 );
		}
	};

	/**
	 * Export the events on the Tools > Export screen.
	 *
	 * @param {Object} page The page.
	 *
	 * @return {Promise<string>} The file's path.
	 */
	const exportEvents = async ( page ) => {
		await page.goto( '/wp-admin/export.php' );
		await page.getByRole( 'radio', { name: 'Events', exact: true } ).check();

		const download = page.waitForEvent( 'download' );

		await page.getByRole( 'button', { name: 'Download Export File' } ).click();

		return ( await download ).path();
	};

	/**
	 * Import an export file on the Tools > Import screen.
	 *
	 * @param {Object} page The page.
	 * @param {string} file The file's path.
	 */
	const importFile = async ( page, file ) => {
		await page.goto( '/wp-admin/admin.php?import=wordpress' );
		await page.locator( '#upload' ).setInputFiles( {
			name: 'events.xml',
			mimeType: 'text/xml',
			buffer: readFileSync( file ),
		} );
		await page.getByRole( 'button', { name: 'Upload file and import' } ).click();
		await page.getByRole( 'button', { name: 'Submit' } ).click();
		await expect( page.getByText( 'All done.' ) ).toBeVisible();
	};

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
		await setImporter( 'active' );
	} );

	test.beforeEach( () => {
		event = null;
	} );

	test.afterEach( async () => {
		if ( event?.eventId ) {
			await deleteEvent( requestUtils, event );
		} else if ( event ) {
			// The test stopped between deleting the event and importing it.
			for ( const { id } of Object.values( event.people ) ) {
				await deletePerson( requestUtils, id );
			}
		}
	} );

	test.afterAll( async () => {
		await setImporter( 'inactive' );
		await requestUtils.request.dispose();
	} );

	test( 'should keep each RSVP, its response and its attendee on its own occurrence', async ( { page } ) => {
		const rsvps = [
			[ 'Eva', 0 ],
			[ 'Eva', 14 ],
			[ 'Finn', 7 ],
		];
		let file;

		await test.step( 'seed the event', async () => {
			event = await seedEvent( requestUtils, 'Chess club', rsvps );
			emails = { Eva: event.people.Eva.email, Finn: event.people.Finn.email };
			await expectRsvps( page, rsvps );
		} );

		await test.step( 'export the events', async () => {
			file = await exportEvents( page );
		} );

		await test.step( 'delete the event and its RSVPs', async () => {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ event.eventId }`,
				method: 'DELETE',
				params: { force: true },
			} );
			event.eventId = 0;
		} );

		await test.step( 'delete the account of one attendee', async () => {
			await deletePerson( requestUtils, event.people.Finn.id );
			delete event.people.Finn;
		} );

		await test.step( 'import the file', () => importFile( page, file ) );

		await test.step( 'check each RSVP', async () => {
			const [ imported ] = await requestUtils.rest( {
				path: '/wp/v2/gatherpress_events',
				params: { search: event.title },
			} );

			event.eventId = imported.id;
			await expectRsvps( page, rsvps );
		} );

		await test.step( 'import the file again, which changes nothing', async () => {
			const repeat = () => requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ event.eventId }`,
				params: { context: 'edit', _fields: 'gatherpress_repeat' },
			} );
			const before = await repeat();

			await importFile( page, file );
			await expectRsvps( page, rsvps );
			expect( await repeat() ).toEqual( before );
		} );
	} );

	test( 'should keep the new date of an event that is imported again after it moved', async ( { page } ) => {
		const title = `Moved picnic ${ Date.now() }`;
		const id = await createEvent( requestUtils, { title, content: '<!-- wp:gatherpress/event-date /-->' } );
		const path = `/wp/v2/gatherpress_events/${ id }`;

		try {
			const file = await exportEvents( page );

			await requestUtils.rest( {
				path,
				method: 'POST',
				data: {
					meta: {
						gatherpress_datetime: JSON.stringify( {
							dateTimeStart: '2031-05-20 18:00:00',
							dateTimeEnd: '2031-05-20 20:00:00',
							timezone: 'America/New_York',
						} ),
					},
				},
			} );
			await importFile( page, file );

			await page.goto( `/?p=${ id }` );
			await expect( page.locator( '.wp-block-gatherpress-event-date' ).first() ).toContainText( 'May 20, 2031' );
		} finally {
			await requestUtils.rest( { path, method: 'DELETE', params: { force: true } } );
		}
	} );
} );

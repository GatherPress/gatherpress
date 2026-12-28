const { readFileSync } = require( 'fs' );
const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { deletePerson } = require( '../helpers/people' );
const { deleteEvent, scheduleDay, seedEvent } = require( '../helpers/repeating-event' );

const IMPORTER = '/wp/v2/plugins/wordpress-importer/wordpress-importer';

/**
 * Moving a repeating event to another site with WordPress's Export and Import tools (#2940).
 *
 * There is only one test site, so the event is deleted between the two. The
 * importer keeps an attendee's name but not their account, so names tell the
 * RSVPs apart.
 */
test.describe( 'Exporting and importing RSVPs', () => {
	let requestUtils;
	let event;

	const setImporter = ( status ) => requestUtils.rest( { path: IMPORTER, method: 'PUT', data: { status } } );

	/**
	 * Check the occurrence of every RSVP the RSVPs screen lists for the event.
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
				listed.filter( { hasText: name } ).filter( { hasText: label } ),
				`${ name }: ${ label }`,
			).toHaveCount( 1 );
		}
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

	test( 'should keep each RSVP on its own occurrence', async ( { page } ) => {
		const rsvps = [
			[ 'Eva', 0 ],
			[ 'Eva', 14 ],
			[ 'Finn', 7 ],
		];
		let file;

		await test.step( 'seed the event', async () => {
			event = await seedEvent( requestUtils, 'Chess club', rsvps );
			await expectRsvps( page, rsvps );
		} );

		await test.step( 'export the events', async () => {
			await page.goto( '/wp-admin/export.php' );
			await page.getByRole( 'radio', { name: 'Events', exact: true } ).check();

			const download = page.waitForEvent( 'download' );

			await page.getByRole( 'button', { name: 'Download Export File' } ).click();
			file = await ( await download ).path();
		} );

		await test.step( 'delete the event and its RSVPs', async () => {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ event.eventId }`,
				method: 'DELETE',
				params: { force: true },
			} );
			event.eventId = 0;
		} );

		await test.step( 'import the file', async () => {
			await page.goto( '/wp-admin/admin.php?import=wordpress' );
			await page.locator( '#upload' ).setInputFiles( {
				name: 'events.xml',
				mimeType: 'text/xml',
				buffer: readFileSync( file ),
			} );
			await page.getByRole( 'button', { name: 'Upload file and import' } ).click();
			await page.getByRole( 'button', { name: 'Submit' } ).click();
			await expect( page.getByText( 'All done.' ) ).toBeVisible();
		} );

		await test.step( 'check each RSVP', async () => {
			const [ imported ] = await requestUtils.rest( {
				path: '/wp/v2/gatherpress_events',
				params: { search: event.title },
			} );

			event.eventId = imported.id;
			await expectRsvps( page, rsvps );
		} );
	} );
} );

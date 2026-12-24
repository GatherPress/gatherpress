const { test, expect } = require( '@playwright/test' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { attend, createRepeatingEvent, scheduleDay } = require( '../helpers/repeating-event' );

const MAIL_PLUGIN = 'gatherpress-e2e-mail-log/mail-log';
const MOVED = 'Moved to another occurrence';
const CANCELED = 'Canceled with its occurrence';

/**
 * RSVPs to occurrences a schedule change removes (#2724).
 *
 * Every event repeats weekly, and days are counted from its first Monday.
 * Repeating every four weeks instead removes days 7, 14 and 21, and leaves day
 * 28 next.
 *
 * The RSVPs are seeded over REST. The choice is made in the editor, and checked
 * on the RSVPs screen and in the emails, as an organizer and attendees see it.
 */
test.describe( 'RSVPs to removed occurrences', () => {
	let requestUtils;
	let eventId;
	let title;
	let people;

	const label = ( offset ) => scheduleDay( offset ).label;

	/**
	 * Create an event with RSVPs.
	 *
	 * @param {Array[]} rsvps   Each RSVP's attendee and day, such as `[ 'Ann', 7 ]`.
	 * @param {Object}  options Options for the event.
	 */
	const seed = async ( rsvps, options = {} ) => {
		const run = Date.now();

		title = `Book club ${ run }`;
		eventId = await createRepeatingEvent( requestUtils, { title, ...options } );

		for ( const [ name, offset ] of rsvps ) {
			if ( ! people[ name ] ) {
				const username = `${ name.toLowerCase() }-${ run }`;
				const { id } = await requestUtils.rest( {
					path: '/wp/v2/users',
					method: 'POST',
					data: {
						username,
						name,
						email: `${ username }@example.test`,
						password: `e2e-${ run }`,
					},
				} );

				people[ name ] = { id, email: `${ username }@example.test` };
			}

			await attend( requestUtils, eventId, people[ name ].id, offset );
		}
	};

	/**
	 * Open the event in the editor, with its Repeat schedule panel open.
	 *
	 * @param {Object} page The page.
	 */
	const openSchedule = async ( page ) => {
		await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );

		const panel = page.getByRole( 'button', { name: 'Repeat schedule' } );

		await expect( panel ).toBeVisible( { timeout: 30000 } );

		if ( 'true' !== ( await panel.getAttribute( 'aria-expanded' ) ) ) {
			await panel.click();
		}
	};

	/**
	 * Repeat every four weeks instead of every week.
	 *
	 * @param {Object} page The page.
	 */
	const repeatEveryFourWeeks = async ( page ) => {
		const interval = page.getByRole( 'spinbutton', { name: 'Every how many weeks' } );

		await interval.fill( '4' );
		await interval.blur();
	};

	/**
	 * The select for all RSVPs to removed occurrences.
	 *
	 * @param {Object} page The page.
	 *
	 * @return {Object} The locator.
	 */
	const choice = ( page ) => page.getByRole( 'combobox', { name: 'RSVPs to removed occurrences' } );

	/**
	 * Save the event, and wait until it is saved.
	 *
	 * @param {Object} page The page.
	 */
	const save = async ( page ) => {
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( page.getByTestId( 'snackbar' ).filter( { hasText: /updated/i } ) ).toBeVisible( {
			timeout: 30000,
		} );
	};

	/**
	 * Check every RSVP the RSVPs screen lists for the event.
	 *
	 * @param {Object}  page The page.
	 * @param {Array[]} rows Each RSVP's attendee, day and response, in any order.
	 */
	const expectRsvps = async ( page, rows ) => {
		await page.goto( `/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp&post_id=${ eventId }` );

		const listed = page.locator( 'tr.gatherpress-rsvp' );

		await expect( listed ).toHaveCount( rows.length );

		for ( const [ name, offset, response ] of rows ) {
			await expect(
				listed
					.filter( { hasText: people[ name ].email } )
					.filter( { hasText: label( offset ) } )
					.filter( { hasText: response } ),
				`${ name }, ${ label( offset ) }: ${ response }`,
			).toHaveCount( 1 );
		}
	};

	/**
	 * Check who was emailed about the event, and what each email says.
	 *
	 * @param {Object} expected Each emailed attendee's name to the texts their one email has.
	 */
	const expectEmails = async ( expected ) => {
		const mails = await requestUtils.rest( {
			path: '/gatherpress-e2e/v1/mail',
			params: { search: title },
		} );

		expect( mails.map( ( { to } ) => to ) ).toEqual(
			Object.keys( expected ).map( ( name ) => people[ name ].email ).sort(),
		);

		for ( const [ name, texts ] of Object.entries( expected ) ) {
			const { subject, message } = mails.find( ( { to } ) => to === people[ name ].email );

			expect( subject ).toBe( `Your RSVP for ${ title } changed` );

			for ( const text of texts ) {
				expect( message, `The email to ${ name }` ).toContain( text );
			}
		}
	};

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
		await requestUtils.rest( {
			path: `/wp/v2/plugins/${ MAIL_PLUGIN }`,
			method: 'PUT',
			data: { status: 'active' },
		} );
	} );

	test.beforeEach( () => {
		eventId = null;
		people = {};
	} );

	test.afterEach( async () => {
		if ( eventId ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}

		for ( const { id } of Object.values( people ) ) {
			await requestUtils.rest( {
				path: `/wp/v2/users/${ id }`,
				method: 'DELETE',
				params: { force: true, reassign: false },
			} );
		}
	} );

	test.afterAll( async () => {
		await requestUtils.rest( {
			path: `/wp/v2/plugins/${ MAIL_PLUGIN }`,
			method: 'PUT',
			data: { status: 'inactive' },
		} );
		await requestUtils.request.dispose();
	} );

	test( 'should move RSVPs to the next occurrence, and cancel those of one date', async ( { page } ) => {
		await test.step( 'seed the event', () =>
			seed( [
				[ 'Ann', 7 ],
				[ 'Bob', 7 ],
				[ 'Cat', 14 ],
				[ 'Ann', 21 ],
			] ),
		);

		await test.step( 'choose in the Repeat schedule panel', async () => {
			await openSchedule( page );
			await repeatEveryFourWeeks( page );
			await choice( page ).selectOption( 'Move to the next occurrence' );

			// Under each of the three removed occurrences.
			await expect( page.getByText( `RSVPs move to ${ label( 28 ) } 7:00 pm.` ) ).toHaveCount( 3 );

			await page.getByRole( 'combobox', { name: `${ label( 14 ) } 7:00 pm (1 RSVP)` } ).selectOption( 'Cancel' );
			await expect( page.getByText( 'RSVPs are canceled.' ) ).toBeVisible();
			await save( page );
		} );

		await test.step( 'check the RSVPs', () =>
			expectRsvps( page, [
				[ 'Ann', 28, 'Attending' ],
				[ 'Bob', 28, 'Attending' ],
				[ 'Ann', 7, MOVED ],
				[ 'Bob', 7, MOVED ],
				[ 'Ann', 21, MOVED ],
				[ 'Cat', 14, CANCELED ],
			] ),
		);

		await test.step( 'check an old RSVP can only be deleted', async () => {
			const actions = page.locator( 'tr.gatherpress-rsvp' ).filter( { hasText: CANCELED } ).locator( '.row-actions' );

			await expect( actions.getByRole( 'link', { includeHidden: true } ) ).toHaveText( [ 'Delete' ] );
		} );

		await test.step( 'check the emails', () =>
			expectEmails( {
				Ann: [ label( 7 ), label( 21 ), `Your RSVP is now for ${ label( 28 ) }` ],
				Bob: [ label( 7 ), `Your RSVP is now for ${ label( 28 ) }` ],
				Cat: [ label( 14 ), 'your RSVP for it was canceled' ],
			} ),
		);
	} );

	test( 'should keep RSVPs and email nobody unless the organizer chooses', async ( { page } ) => {
		await test.step( 'seed the event', () => seed( [ [ 'Dan', 7 ] ] ) );

		await test.step( 'save without choosing', async () => {
			await openSchedule( page );
			await repeatEveryFourWeeks( page );

			await expect( choice( page ).locator( 'option:checked' ) ).toHaveText( 'Keep as they are' );
			await expect( page.getByText( 'RSVPs stay with this removed occurrence.' ) ).toBeVisible();
			await save( page );
		} );

		await test.step( 'check the RSVP', () =>
			expectRsvps( page, [ [ 'Dan', 7, 'Attending' ] ] ),
		);

		await test.step( 'check the emails', () => expectEmails( {} ) );
	} );

	test( 'should put moved RSVPs on the waiting list once the new occurrence is full', async ( { page } ) => {
		await test.step( 'seed the event', () =>
			seed(
				[
					[ 'Eve', 7 ],
					[ 'Fay', 7 ],
					[ 'Gus', 14 ],
				],
				{ capacity: 2 },
			),
		);

		await test.step( 'choose in the Repeat schedule panel', async () => {
			await openSchedule( page );
			await repeatEveryFourWeeks( page );
			await choice( page ).selectOption( 'Move to the next occurrence' );
			await save( page );
		} );

		await test.step( 'check the RSVPs', () =>
			expectRsvps( page, [
				[ 'Eve', 28, 'Attending' ],
				[ 'Fay', 28, 'Attending' ],
				[ 'Gus', 28, 'Waiting List' ],
				[ 'Eve', 7, MOVED ],
				[ 'Fay', 7, MOVED ],
				[ 'Gus', 14, MOVED ],
			] ),
		);

		await test.step( 'check the emails', () =>
			expectEmails( {
				Eve: [ `Your RSVP is now for ${ label( 28 ) }` ],
				Fay: [ `Your RSVP is now for ${ label( 28 ) }` ],
				Gus: [ `You are on the waiting list for ${ label( 28 ) }` ],
			} ),
		);
	} );

	test( 'should apply the choice only to occurrences without a new date in their week', async ( { page } ) => {
		await test.step( 'seed the event', () =>
			seed(
				[
					[ 'Hal', 9 ],
					[ 'Ivy', 11 ],
				],
				{ weekdays: [ 'MO', 'WE', 'FR' ] },
			),
		);

		await test.step( 'change Wednesday and Friday to Thursday', async () => {
			await openSchedule( page );

			for ( const day of [ 'Wednesday', 'Friday', 'Thursday' ] ) {
				await page.getByRole( 'button', { name: day, exact: true } ).click();
			}

			await choice( page ).selectOption( 'Move to the next occurrence' );
			await save( page );
		} );

		// Wednesday became that week's Thursday, and its RSVP went along. Friday was removed.
		await test.step( 'check the RSVPs', () =>
			expectRsvps( page, [
				[ 'Hal', 10, 'Attending' ],
				[ 'Ivy', 14, 'Attending' ],
				[ 'Ivy', 11, MOVED ],
			] ),
		);

		await test.step( 'check the emails', () =>
			expectEmails( { Ivy: [ label( 11 ), `Your RSVP is now for ${ label( 14 ) }` ] } ),
		);
	} );
} );

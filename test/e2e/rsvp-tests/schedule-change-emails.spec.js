const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectEmails, setMailLog } = require( '../helpers/mail-log' );
const { deleteEvent, scheduleDay, seedEvent } = require( '../helpers/repeating-event' );
const {
	moveOccurrence,
	openOccurrence,
	openSchedule,
	publish,
	repeatEveryFourWeeks,
	save,
	toggleWeekdays,
} = require( '../helpers/schedule-editor' );

const NOTE = /people attending or on the waiting list get an email if their date is moved, removed or brought back/;

/**
 * Emails about a date a schedule change moves, removes or brings back (#3023, #3087).
 *
 * Every event repeats weekly on Mondays and Wednesdays, and days are counted
 * from its first Monday. So days 9 and 16 are Wednesdays, which move to days 10
 * and 17 when the event repeats on Thursdays instead.
 *
 * The RSVPs are seeded over REST, and the schedule is changed in the editor.
 */
test.describe( 'Schedule change emails', () => {
	let requestUtils;
	let event;

	const label = ( offset ) => `${ scheduleDay( offset ).label } 7:00 pm`;
	// In the panel, since it's announced to screen readers too.
	const note = ( page ) => page.getByRole( 'tabpanel', { name: 'Event' } ).getByText( NOTE );
	const newDate = () => `New date for your RSVP to ${ event.title }`;

	/**
	 * Create an event with RSVPs.
	 *
	 * @param {Array[]} rsvps Each RSVP's attendee and day, such as `[ 'Ann', 9 ]`.
	 */
	const seed = async ( rsvps ) => {
		event = await seedEvent( requestUtils, 'Chess night', rsvps, { weekdays: [ 'MO', 'WE' ] } );
	};

	/**
	 * Turn the emails on or off on the settings page.
	 *
	 * @param {Object}  page    The page.
	 * @param {boolean} enabled Whether to send them.
	 */
	const setEmails = async ( page, enabled ) => {
		await page.goto( '/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp_settings' );
		await page
			.getByRole( 'checkbox', { name: 'Email attendees when a schedule change moves, removes or brings back their date.' } )
			.setChecked( enabled );
		await page.getByRole( 'button', { name: 'Save Settings' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	};

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
		await setMailLog( requestUtils, true );
	} );

	test.beforeEach( () => {
		event = null;
	} );

	test.afterEach( () => deleteEvent( requestUtils, event ) );

	test.afterAll( async () => {
		await setMailLog( requestUtils, false );
		await requestUtils.request.dispose();
	} );

	test( 'should email each person their own new dates once', async ( { page } ) => {
		await test.step( 'seed the event', () =>
			seed( [
				[ 'Ann', 9 ],
				[ 'Ann', 16 ],
				[ 'Bob', 9 ],
				[ 'Cat', 7 ],
			] ),
		);

		await test.step( 'change Wednesday to Thursday', async () => {
			await openSchedule( page, event.eventId );
			await expect( note( page ) ).toHaveCount( 0 );
			await toggleWeekdays( page, [ 'Wednesday', 'Thursday' ] );
			await expect( note( page ) ).toBeVisible();
			await save( page );
		} );

		// Cat's Monday stays, so there is nothing to tell them.
		const mails = await test.step( 'check the emails', () =>
			expectEmails( requestUtils, event.title, [
				[
					event.people.Ann.email,
					newDate(),
					[ `${ label( 9 ) } moved to ${ label( 10 ) }.`, `${ label( 16 ) } moved to ${ label( 17 ) }.` ],
				],
				[ event.people.Bob.email, newDate(), [ `${ label( 9 ) } moved to ${ label( 10 ) }.` ] ],
			] ),
		);

		await test.step( 'follow the link to the new date', async () => {
			const { message } = mails.find( ( { to } ) => to === event.people.Bob.email );
			const id = `${ scheduleDay( 10 ).iso.replaceAll( '-', '' ) }T190000`;
			const [ , url ] = new RegExp( `href="([^"]*${ id }[^"]*)"` ).exec( message );
			const response = await page.goto( url.replace( /&(?:amp|#038);/g, '&' ) );

			expect( response.status() ).toBe( 200 );
			await expect( page.getByRole( 'heading', { name: event.title } ).first() ).toBeVisible();
		} );
	} );

	test( 'should email the attendees of one moved occurrence its new date', async ( { page } ) => {
		await seed( [
			[ 'Flo', 7 ],
			[ 'Gus', 14 ],
		] );
		await openOccurrence( page, event.eventId, label( 7 ) );
		await moveOccurrence( page, scheduleDay( 8 ).label );
		await expect( page.getByText( /after the new date is published, people attending .* get an email/ ) ).toBeVisible();
		await publish( page );

		await expectEmails( requestUtils, event.title, [
			[ event.people.Flo.email, newDate(), [ `${ label( 7 ) } moved to ${ label( 8 ) }.` ] ],
		] );
	} );

	test( 'should tell people a removed date once, whether their RSVP is kept or canceled', async ( { page } ) => {
		await test.step( 'seed the event', () =>
			seed( [
				[ 'Dan', 7 ],
				[ 'Eve', 14 ],
			] ),
		);

		await test.step( 'cancel the RSVPs of one removed date', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryFourWeeks( page );
			await page.getByRole( 'combobox', { name: `${ label( 7 ) } (1 RSVP)` } ).selectOption( 'Cancel' );
			await save( page );
		} );

		await test.step( 'check the emails', () =>
			expectEmails( requestUtils, event.title, [
				[
					event.people.Dan.email,
					`Your RSVP for ${ event.title } changed`,
					[ `${ label( 7 ) } is no longer on the schedule, and your RSVP for it was canceled.` ],
				],
				[
					event.people.Eve.email,
					`Your date for ${ event.title } was removed`,
					[ `${ label( 14 ) } is no longer on the schedule.` ],
				],
			] ),
		);
	} );

	// A private event's attendees hear of a change too (#3236).
	test( 'should email the attendees of a private event', async ( { page } ) => {
		await test.step( 'seed the event', async () => {
			event = await seedEvent( requestUtils, 'Board night', [ [ 'Jan', 9 ] ], {
				weekdays: [ 'MO', 'WE' ],
				status: 'private',
			} );
		} );

		await test.step( 'change Wednesday to Thursday', async () => {
			await openSchedule( page, event.eventId );
			await toggleWeekdays( page, [ 'Wednesday', 'Thursday' ] );
			await expect( note( page ) ).toBeVisible();
			await save( page );
		} );

		// The subject carries core's "Private:" title prefix.
		await test.step( 'check the email', () =>
			expectEmails( requestUtils, event.title, [
				[
					event.people.Jan.email,
					`New date for your RSVP to Private: ${ event.title }`,
					[ `${ label( 9 ) } moved to ${ label( 10 ) }.`, 'ask the organizer.' ],
				],
			] ),
		);
	} );

	test( 'should email nobody when the change is put back', async ( { page } ) => {
		await test.step( 'seed the event', () => seed( [ [ 'Fay', 9 ] ] ) );

		await test.step( 'change Wednesday to Thursday', async () => {
			await openSchedule( page, event.eventId );
			await toggleWeekdays( page, [ 'Wednesday', 'Thursday' ] );
			await save( page );
		} );

		// Opened again, so the wait is for the second save's own message.
		await test.step( 'change Thursday back to Wednesday', async () => {
			await openSchedule( page, event.eventId );
			await toggleWeekdays( page, [ 'Thursday', 'Wednesday' ] );
			await save( page );
		} );

		await test.step( 'check the emails', () => expectEmails( requestUtils, event.title, [] ) );
	} );

	// Wednesdays are removed, and come back once Hal was told (#3087).
	test( 'should tell people when their removed date comes back', async ( { page } ) => {
		const removed = () => [
			event.people.Hal.email,
			`Your date for ${ event.title } was removed`,
			[ `${ label( 9 ) } is no longer on the schedule.` ],
		];

		await test.step( 'seed the event', () =>
			seed( [
				[ 'Hal', 9 ],
				[ 'Ida', 7 ],
			] ),
		);

		await test.step( 'remove Wednesdays', async () => {
			await openSchedule( page, event.eventId );
			await toggleWeekdays( page, [ 'Wednesday' ] );
			await save( page );
		} );

		await test.step( 'check the email about the removed date', () =>
			expectEmails( requestUtils, event.title, [ removed() ] ),
		);

		await test.step( 'bring Wednesdays back', async () => {
			await openSchedule( page, event.eventId );
			await toggleWeekdays( page, [ 'Wednesday' ] );
			await expect( note( page ) ).toBeVisible();
			await save( page );
		} );

		// Ida's Monday stayed all along, so there is nothing to tell them.
		await test.step( 'check the email about the date that is back', () =>
			expectEmails( requestUtils, event.title, [
				removed(),
				[
					event.people.Hal.email,
					`Your date for ${ event.title } is back on`,
					[ `${ label( 9 ) } is back on the schedule.`, 'your RSVP still stands' ],
				],
			] ),
		);
	} );

	test( 'should email nobody when the setting is off', async ( { page } ) => {
		await test.step( 'seed the event', () => seed( [ [ 'Gus', 9 ] ] ) );

		try {
			await test.step( 'turn the emails off', () => setEmails( page, false ) );

			await test.step( 'change Wednesday to Thursday', async () => {
				await openSchedule( page, event.eventId );
				await toggleWeekdays( page, [ 'Wednesday', 'Thursday' ] );
				await expect( page.getByText( 'Move these occurrences, with their RSVPs' ) ).toBeVisible();
				await expect( note( page ) ).toHaveCount( 0 );
				await save( page );
			} );

			await test.step( 'check the emails', () => expectEmails( requestUtils, event.title, [] ) );
		} finally {
			await setEmails( page, true );
		}
	} );
} );

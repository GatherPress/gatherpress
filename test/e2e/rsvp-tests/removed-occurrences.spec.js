const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectEmails: expectMails, setMailLog } = require( '../helpers/mail-log' );
const { setMailFailure, setRsvpFailure, setRsvpInterruption } = require( '../helpers/rsvp-failure' );
const { deleteEvent, scheduleDay, seedEvent } = require( '../helpers/repeating-event' );
const {
	openSchedule,
	repeatEveryFourWeeks,
	repeatEveryWeeks,
	save,
	toggleWeekdays,
} = require( '../helpers/schedule-editor' );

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
	let event;

	const label = ( offset ) => scheduleDay( offset ).label;

	/**
	 * Create an event with RSVPs.
	 *
	 * @param {Array[]} rsvps   Each RSVP's attendee and day, such as `[ 'Ann', 7 ]`.
	 * @param {Object}  options Options for the event.
	 */
	const seed = async ( rsvps, options = {} ) => {
		event = await seedEvent( requestUtils, 'Book club', rsvps, options );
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
	 * Check every RSVP the RSVPs screen lists for the event.
	 *
	 * @param {Object}  page The page.
	 * @param {Array[]} rows Each RSVP's attendee, day and response, in any order.
	 */
	const expectRsvps = async ( page, rows ) => {
		await page.goto( `/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp&post_id=${ event.eventId }` );

		const listed = page.locator( 'tr.gatherpress-rsvp' );

		await expect( listed ).toHaveCount( rows.length );

		for ( const [ name, offset, response ] of rows ) {
			await expect(
				listed
					.filter( { hasText: event.people[ name ].email } )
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
	 * @param {string} subject  The emails' subject, before and after the title.
	 */
	const expectEmails = ( expected, subject = 'Your RSVP for %s changed' ) =>
		expectMails(
			requestUtils,
			event.title,
			Object.entries( expected ).map( ( [ name, texts ] ) => [
				event.people[ name ].email,
				subject.replace( '%s', event.title ),
				texts,
			] ),
		);

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
		await setMailLog( requestUtils, true );
	} );

	test.beforeEach( () => {
		event = null;
	} );

	test.afterEach( async () => {
		// Also when a test fails before it turns these off.
		await setRsvpFailure( requestUtils, false );
		await setRsvpInterruption( requestUtils, false );
		await setMailFailure( requestUtils, false );
		await deleteEvent( requestUtils, event );
	} );

	test.afterAll( async () => {
		await setMailLog( requestUtils, false );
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
			await openSchedule( page, event.eventId );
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

	test( 'should keep RSVPs, and say their date was removed, unless the organizer chooses', async ( { page } ) => {
		await test.step( 'seed the event', () => seed( [ [ 'Dan', 7 ] ] ) );

		await test.step( 'save without choosing', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryFourWeeks( page );

			await expect( choice( page ).locator( 'option:checked' ) ).toHaveText( 'Keep as they are' );
			await expect( page.getByText( 'RSVPs stay with this removed occurrence.' ) ).toBeVisible();
			await save( page );
		} );

		await test.step( 'check the RSVP', () =>
			expectRsvps( page, [ [ 'Dan', 7, 'Attending' ] ] ),
		);

		await test.step( 'check the emails', () =>
			expectEmails( { Dan: [ `${ label( 7 ) } 7:00 pm is no longer on the schedule.` ] }, 'Your date for %s was removed' ),
		);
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
			await openSchedule( page, event.eventId );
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
			await openSchedule( page, event.eventId );

			await toggleWeekdays( page, [ 'Wednesday', 'Friday', 'Thursday' ] );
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
			expectMails( requestUtils, event.title, [
				[
					event.people.Hal.email,
					`New date for your RSVP to ${ event.title }`,
					[ `${ label( 9 ) } 7:00 pm moved to ${ label( 10 ) } 7:00 pm.` ],
				],
				[
					event.people.Ivy.email,
					`Your RSVP for ${ event.title } changed`,
					[ label( 11 ), `Your RSVP is now for ${ label( 14 ) }` ],
				],
			] ),
		);
	} );

	// The database refuses to save the changes until the plugin is off (#3088).
	test( 'should report RSVPs that could not be changed, and change them once on a retry', async ( { page } ) => {
		const tryAgain = page.getByRole( 'button', { name: 'Try again' } );
		const said = ( text ) => page.getByTestId( 'snackbar' ).filter( { hasText: text } );

		await test.step( 'seed the event', () =>
			seed( [
				[ 'Mia', 7 ],
				[ 'Noa', 14 ],
			] ),
		);
		await setRsvpFailure( requestUtils, true );

		await test.step( 'move one and cancel the other', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryFourWeeks( page );
			await choice( page ).selectOption( 'Move to the next occurrence' );
			await page.getByRole( 'combobox', { name: `${ label( 14 ) } 7:00 pm (1 RSVP)` } ).selectOption( 'Cancel' );
			await save( page );
			await expect( tryAgain ).toBeVisible();
			// The first of two, since it's also announced.
			await expect( page.getByText( /The schedule is saved, but 2 RSVPs to removed occurrences/ ).first() ).toBeVisible();
		} );

		await test.step( 'try again while it still fails', async () => {
			await tryAgain.click();
			await expect( said( '2 RSVPs still couldn\'t be moved or canceled.' ) ).toBeVisible();
			await expect( tryAgain ).toBeVisible();
		} );

		await setRsvpFailure( requestUtils, false );

		await test.step( 'open the event again, and try again', async () => {
			await page.reload();
			await tryAgain.click();
			await expect( said( 'The remaining RSVPs were moved or canceled.' ) ).toBeVisible();
			await expect( tryAgain ).toBeHidden();
		} );

		await test.step( 'check the RSVPs', () =>
			expectRsvps( page, [
				[ 'Mia', 28, 'Attending' ],
				[ 'Mia', 7, MOVED ],
				[ 'Noa', 14, CANCELED ],
			] ),
		);

		await test.step( 'check the emails', () =>
			expectEmails( {
				Mia: [ label( 7 ), `Your RSVP is now for ${ label( 28 ) }` ],
				Noa: [ label( 14 ), 'your RSVP for it was canceled' ],
			} ),
		);
	} );

	// The server ends the save after the first RSVP (#3041).
	test( 'should finish an interrupted save in the background, and email everyone once', async ( { page } ) => {
		const notice = page.getByText( /1 RSVP to a removed occurrence is still being moved or canceled/ ).first();

		await test.step( 'seed the event', () =>
			seed( [
				[ 'Mia', 7 ],
				[ 'Mia', 14 ],
			] ),
		);
		await setRsvpInterruption( requestUtils, true );

		await test.step( 'move them, and lose the connection', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryFourWeeks( page );
			await choice( page ).selectOption( 'Move to the next occurrence' );

			const cut = page.waitForResponse( ( response ) => 500 === response.status() );

			await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
			await cut;
		} );

		await setRsvpInterruption( requestUtils, false );

		await test.step( 'open the event again', async () => {
			await page.goto( `/wp-admin/post.php?post=${ event.eventId }&action=edit` );
			await expect( notice ).toBeVisible();
		} );

		// Checking the emails runs the background jobs first, as WP-Cron does later.
		await test.step( 'check the emails', () =>
			expectEmails( { Mia: [ label( 7 ), label( 14 ), `Your RSVP is now for ${ label( 28 ) }` ] } ),
		);

		await test.step( 'check the RSVPs', () =>
			expectRsvps( page, [
				[ 'Mia', 28, 'Attending' ],
				[ 'Mia', 7, MOVED ],
				[ 'Mia', 14, MOVED ],
			] ),
		);

		await test.step( 'open the event once more', async () => {
			await openSchedule( page, event.eventId );
			await expect( notice ).toBeHidden();
		} );
	} );

	// The second save ends after the first RSVP, before the emails about the first save go out (#3159).
	test( 'should not say an RSVP was canceled while a second change still has to move it', async ( { page } ) => {
		await test.step( 'seed the event', () =>
			seed( [
				[ 'Mia', 7 ],
				[ 'Noa', 7 ],
			] ),
		);

		await test.step( 'move them to day 28', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryFourWeeks( page );
			await choice( page ).selectOption( 'Move to the next occurrence' );
			await save( page );
		} );

		await setRsvpInterruption( requestUtils, true );

		await test.step( 'move them on to day 56, and lose the connection', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryWeeks( page, 8 );
			await choice( page ).selectOption( 'Move to the next occurrence' );

			const cut = page.waitForResponse( ( response ) => 500 === response.status() );

			await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
			await cut;
		} );

		await setRsvpInterruption( requestUtils, false );

		// The jobs run in the order they are due, so the first change's emails go out before Noa's RSVP moves.
		await test.step( 'check the emails', async () => {
			const moved = `Your RSVP is now for ${ label( 56 ) }`;
			const mails = await expectMails(
				requestUtils,
				event.title,
				[
					[ 'Mia', label( 7 ), moved ],
					[ 'Mia', label( 28 ), moved ],
					[ 'Noa', label( 7 ), 'Your RSVP is still being updated.' ],
					[ 'Noa', label( 28 ), moved ],
				].map( ( [ name, ...texts ] ) => [
					event.people[ name ].email,
					`Your RSVP for ${ event.title } changed`,
					texts,
				] ),
			);

			for ( const { message } of mails ) {
				expect( message ).not.toContain( 'canceled' );
			}
		} );

		await test.step( 'check the RSVPs', () =>
			expectRsvps( page, [
				[ 'Mia', 56, 'Attending' ],
				[ 'Noa', 56, 'Attending' ],
				[ 'Mia', 7, MOVED ],
				[ 'Noa', 7, MOVED ],
				[ 'Mia', 28, MOVED ],
				[ 'Noa', 28, MOVED ],
			] ),
		);
	} );

	// Both saves are done before the emails about the first one go out (#3159).
	test( 'should not say an RSVP was canceled when a second change removes its new date and keeps it', async ( { page } ) => {
		await test.step( 'seed the event', () => seed( [ [ 'Mia', 7 ] ] ) );

		await test.step( 'move the RSVP to day 28', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryFourWeeks( page );
			await choice( page ).selectOption( 'Move to the next occurrence' );
			await save( page );
		} );

		await test.step( 'remove day 28, and keep the RSVP', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryWeeks( page, 8 );
			await expect( choice( page ).locator( 'option:checked' ) ).toHaveText( 'Keep as they are' );
			await save( page );
		} );

		await test.step( 'check the emails', async () => {
			const { email } = event.people.Mia;
			const mails = await expectMails( requestUtils, event.title, [
				[
					email,
					`Your RSVP for ${ event.title } changed`,
					[ label( 7 ), `Your RSVP moved to ${ label( 28 ) } 7:00 pm, but that date is no longer on the schedule.` ],
				],
				[ email, `Your date for ${ event.title } was removed`, [ label( 28 ) ] ],
			] );

			for ( const { message } of mails ) {
				expect( message ).not.toContain( 'canceled' );
			}
		} );

		await test.step( 'check the RSVPs', () =>
			expectRsvps( page, [
				[ 'Mia', 28, 'Attending' ],
				[ 'Mia', 7, MOVED ],
			] ),
		);
	} );

	// The emails can't be queued until the plugin is off (#3102).
	test( 'should report attendees who could not be emailed, and email them once on a retry', async ( { page } ) => {
		const tryAgain = page.getByRole( 'button', { name: 'Try again' } );
		const said = ( text ) => page.getByTestId( 'snackbar' ).filter( { hasText: text } );

		await test.step( 'seed the event', () => seed( [ [ 'Mia', 7 ] ] ) );
		await setMailFailure( requestUtils, true );

		await test.step( 'move the RSVP', async () => {
			await openSchedule( page, event.eventId );
			await repeatEveryFourWeeks( page );
			await choice( page ).selectOption( 'Move to the next occurrence' );
			await save( page );
			// The first of two, since it's also announced.
			await expect( page.getByText( /1 RSVP was moved or canceled, but the email about it couldn't be sent/ ).first() )
				.toBeVisible();
		} );

		await test.step( 'try again with the keyboard while it still fails', async () => {
			await tryAgain.focus();
			await page.keyboard.press( 'Enter' );
			await expect( said( 'The emails still couldn\'t be sent.' ) ).toBeVisible();
			await expect( tryAgain ).toBeFocused();
		} );

		await setMailFailure( requestUtils, false );

		await test.step( 'try again once it can', async () => {
			await page.keyboard.press( 'Enter' );
			await expect( said( 'The remaining emails are on their way.' ) ).toBeVisible();
			await expect( tryAgain ).toBeHidden();
			// The part of the editor the notice was in, rather than the start of the page.
			await expect( page.locator( '*:focus' ) ).toHaveAttribute( 'tabindex', '-1' );
		} );

		await test.step( 'check the email', () =>
			expectEmails( { Mia: [ label( 7 ), `Your RSVP is now for ${ label( 28 ) }` ] } ),
		);
	} );

	// Thursdays are removed, and come back when Mondays are changed to Thursdays (#3024).
	test.describe( 'when a removed date comes back', () => {
		const NOTE = /still have RSVPs, comments or edits of their own/;

		/**
		 * Remove Thursdays, then change Mondays to Thursdays, without saving that.
		 *
		 * @since TBD
		 *
		 * @param {Object} page The page.
		 */
		const bringThursdaysBack = async ( page ) => {
			await test.step( 'remove Thursdays', async () => {
				await openSchedule( page, event.eventId );
				await toggleWeekdays( page, [ 'Thursday' ] );
				await expect( page.getByText( 'RSVPs stay with this removed occurrence.' ) ).toBeVisible();
				await save( page );
			} );

			// Opened again, so the wait is for the second save's own message.
			await test.step( 'change Mondays to Thursdays', async () => {
				await openSchedule( page, event.eventId );
				await toggleWeekdays( page, [ 'Thursday', 'Monday' ] );
				await expect( page.getByRole( 'tabpanel', { name: 'Event' } ).getByText( NOTE ) ).toBeVisible();
				// The first Monday stays, since it's the event's own date, so that week's Thursday is only added.
				await expect(
					page.getByRole( 'list', { name: 'Remove these occurrences' } ).getByRole( 'listitem' ),
				).toHaveText( [ `${ label( 7 ) } 7:00 pm (1 RSVP)` ] );
				await expect(
					page.getByRole( 'list', { name: 'Add these occurrences' } ).getByRole( 'listitem' ),
				).toHaveText( [ `${ label( 3 ) } 7:00 pm`, `${ label( 10 ) } 7:00 pm (1 RSVP)` ] );
			} );
		};

		test.beforeEach( () =>
			seed(
				[
					[ 'Jan', 7 ],
					[ 'Kim', 10 ],
					[ 'Lee', 14 ],
				],
				{ weekdays: [ 'MO', 'TH' ] },
			),
		);

		test( 'should keep its RSVPs apart from those of the date before it', async ( { page } ) => {
			await bringThursdaysBack( page );
			await save( page );

			// The next week's Thursday had no RSVPs, so its Monday moved there.
			await test.step( 'check the RSVPs', () =>
				expectRsvps( page, [
					[ 'Jan', 7, 'Attending' ],
					[ 'Kim', 10, 'Attending' ],
					[ 'Lee', 17, 'Attending' ],
				] ),
			);

			// Kim's date is back before anyone was told that it was removed.
			await test.step( 'check the emails', () =>
				expectMails( requestUtils, event.title, [
					[
						event.people.Jan.email,
						`Your date for ${ event.title } was removed`,
						[ `${ label( 7 ) } 7:00 pm is no longer on the schedule.` ],
					],
					[
						event.people.Lee.email,
						`New date for your RSVP to ${ event.title }`,
						[ `${ label( 14 ) } 7:00 pm moved to ${ label( 17 ) } 7:00 pm.` ],
					],
				] ),
			);
		} );

		test( 'should take the RSVPs of the date before it when the organizer chooses to', async ( { page } ) => {
			await bringThursdaysBack( page );
			await choice( page ).selectOption( 'Move to the next occurrence' );
			await expect( page.getByText( `RSVPs move to ${ label( 10 ) } 7:00 pm.` ) ).toBeVisible();
			await save( page );

			await test.step( 'check the RSVPs', () =>
				expectRsvps( page, [
					[ 'Jan', 10, 'Attending' ],
					[ 'Jan', 7, MOVED ],
					[ 'Kim', 10, 'Attending' ],
					[ 'Lee', 17, 'Attending' ],
				] ),
			);
		} );
	} );
} );

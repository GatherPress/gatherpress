const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectEmails, setMailLog } = require( '../helpers/mail-log' );
const { createPerson, deletePerson, openAs } = require( '../helpers/people' );
const { openOccurrence, publish, save } = require( '../helpers/schedule-editor' );

const HOUR = 60 * 60 * 1000;

/**
 * The reminder attendees get a day before an event starts.
 *
 * Whether one is due depends on the time now, so every event starts about 20
 * hours from now. One that repeats does so daily, so only its first occurrence
 * is due a reminder. Times are in UTC.
 */
test.describe( 'Event reminders', () => {
	let requestUtils;
	let event;
	let people;
	let contexts;

	/**
	 * A time counted from the start of the event.
	 *
	 * @param {number} hours How many hours after it.
	 *
	 * @return {Object} The time as `iso`, as `key`, the ID an occurrence then has, and its `date` and `label`.
	 */
	const at = ( hours ) => {
		const time = new Date( event.start + ( hours * HOUR ) );
		const iso = time.toISOString().slice( 0, 19 );
		const date = time.toLocaleDateString( 'en-US', { dateStyle: 'long', timeZone: 'UTC' } );
		const clock = time.toLocaleTimeString( 'en-US', { hour: 'numeric', minute: '2-digit', timeZone: 'UTC' } );

		return {
			iso: iso.replace( 'T', ' ' ),
			key: iso.replace( /[-:]/g, '' ),
			date,
			label: `${ date } ${ clock.toLowerCase().replace( /\s/, ' ' ) }`,
		};
	};

	const datetime = ( hours ) => ( {
		gatherpress_datetime: JSON.stringify( {
			dateTimeStart: at( hours ).iso,
			dateTimeEnd: at( hours + 1 ).iso,
			timezone: 'UTC',
		} ),
	} );

	/**
	 * Create an event about 20 hours from now.
	 *
	 * @param {Object} options          Options.
	 * @param {Object} options.meta     Event settings, such as `gatherpress_capacity`.
	 * @param {Object} options.schedule How it repeats, if it does.
	 */
	const seed = async ( { meta = {}, schedule } = {} ) => {
		event = {
			title: `Trivia night ${ Date.now() }`,
			start: ( Math.floor( Date.now() / HOUR ) + 20 ) * HOUR,
		};

		const { id } = await requestUtils.rest( {
			path: '/wp/v2/gatherpress_events',
			method: 'POST',
			data: {
				title: event.title,
				status: 'publish',
				// Without content, the editor covers its sidebar with a pattern chooser.
				content: '<!-- wp:paragraph --><p>An end-to-end test event.</p><!-- /wp:paragraph -->',
				meta: { ...datetime( 0 ), ...meta },
				...( schedule && { gatherpress_repeat: { pattern: schedule } } ),
			},
		} );

		event.id = id;
	};

	/**
	 * RSVP a member to the event, creating them the first time.
	 *
	 * @param {string}      name           Their name.
	 * @param {Object}      options        Options.
	 * @param {string}      options.answer Their response.
	 * @param {string}      options.saved  The response they end up with.
	 * @param {string|null} options.key    The occurrence's ID, for an event that repeats.
	 */
	const rsvp = async ( name, { answer = 'attending', saved = answer, key = null } = {} ) => {
		people[ name ] ??= await createPerson( requestUtils, name );

		const response = await requestUtils.rest( {
			path: '/gatherpress/v1/event/rsvp',
			method: 'POST',
			data: {
				post_id: event.id,
				user_id: people[ name ].id,
				status: answer,
				...( key && { recurrence_id: key } ),
			},
		} );

		expect( response.status, `The RSVP of ${ name }` ).toBe( saved );
	};

	const reminder = ( name, date ) => [
		people[ name ].email,
		`Reminder: ${ event.title }`,
		[ `This is a reminder that you are attending ${ event.title }.`, date ],
	];

	/**
	 * Run the hourly check, and compare every email sent about the event so far.
	 *
	 * @param {Array[]} rows The emails, as `reminder()` gives them.
	 *
	 * @return {Promise<Object[]>} The emails.
	 */
	const expectReminders = ( rows ) => expectEmails( requestUtils, event.title, rows, { reminders: true } );

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
		await setMailLog( requestUtils, true );
	} );

	test.beforeEach( () => {
		event = null;
		people = {};
		contexts = [];
	} );

	test.afterEach( async () => {
		for ( const context of contexts ) {
			await context.close();
		}

		if ( event?.id ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ event.id }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}

		for ( const { id } of Object.values( people ) ) {
			await deletePerson( requestUtils, id );
		}
	} );

	test.afterAll( async () => {
		await setMailLog( requestUtils, false );
		await requestUtils.request.dispose();
	} );

	test( 'only the attendees of the next occurrence are reminded, once', async ( { page } ) => {
		await seed( { meta: { gatherpress_capacity: 1 }, schedule: { frequency: 'DAILY', interval: 1 } } );

		const { key, date } = at( 0 );

		await rsvp( 'Ann', { key } );
		await rsvp( 'Bob', { key, saved: 'waiting_list' } );
		await rsvp( 'Cat', { key, answer: 'not_attending' } );
		await rsvp( 'Dan', { key: at( 24 ).key } );

		const [ { message } ] = await expectReminders( [ reminder( 'Ann', date ) ] );

		// The next hour's check finds nothing new.
		await expectReminders( [ reminder( 'Ann', date ) ] );

		// The email's button leads to the occurrence it's about.
		const [ , url ] = /href="([^"]*)"[^>]*>\s*View or change your RSVP/.exec( message );

		await page.goto( url );
		await expect( page ).toHaveURL( new RegExp( `/${ key }/$` ) );
		await expect( page.getByRole( 'heading', { name: event.title } ).first() ).toBeVisible();
	} );

	test( 'a canceled occurrence sends no reminder, unless it goes ahead after all', async ( { page } ) => {
		await seed( { schedule: { frequency: 'DAILY', interval: 1 } } );

		const { key, date, label } = at( 0 );

		await rsvp( 'Eve', { key } );
		await openOccurrence( page, event.id, label );

		const status = page.getByRole( 'combobox', { name: 'Occurrence status' } );

		await status.selectOption( 'Canceled' );
		await publish( page );
		await expectReminders( [] );

		await status.selectOption( 'Scheduled' );
		await save( page );
		await expectReminders( [ reminder( 'Eve', date ) ] );
	} );

	test( 'attendees are reminded again when the event moves', async () => {
		await seed();
		await rsvp( 'Fay' );

		const first = reminder( 'Fay', at( 0 ).date );

		await expectReminders( [ first ] );

		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ event.id }`,
			method: 'POST',
			data: { meta: datetime( -5 ) },
		} );

		const mails = await expectReminders( [ first, reminder( 'Fay', at( -5 ).date ) ] );

		expect( new Set( mails.map( ( { message } ) => /Date: ([^<]*)/.exec( message )[ 1 ] ) ).size ).toBe( 2 );
	} );

	test( 'a member who turned reminders off in their profile gets none', async ( { browser } ) => {
		await seed();
		await rsvp( 'Gus' );
		await rsvp( 'Hal' );

		const profile = await openAs(
			browser,
			test.info().project.use.baseURL,
			'/wp-admin/profile.php',
			people.Gus,
		);

		contexts.push( profile.context() );
		await profile.getByRole( 'checkbox', { name: /I want an email reminder before/ } ).uncheck();
		await profile.getByRole( 'button', { name: 'Update Profile' } ).click();
		await expect( profile.getByText( 'Profile updated.' ) ).toBeVisible();

		await expectReminders( [ reminder( 'Hal', at( 0 ).date ) ] );
	} );
} );

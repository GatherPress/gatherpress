/**
 * A day of the test events' schedule, counted from its first: the first Monday of next month.
 *
 * Soon enough to take RSVPs, which an occurrence years ahead doesn't.
 *
 * @since TBD
 *
 * @param {number} offset How many days after the first.
 *
 * @return {Object} The day as `iso`, such as `2027-01-04`, and as `label`, such as `January 4, 2027`.
 */
function scheduleDay( offset ) {
	const now = new Date();
	const day = new Date( Date.UTC( now.getUTCFullYear(), now.getUTCMonth() + 1, 1 ) );

	day.setUTCDate( 1 + ( ( 8 - day.getUTCDay() ) % 7 ) + offset );

	return {
		iso: day.toISOString().slice( 0, 10 ),
		label: day.toLocaleDateString( 'en-US', { dateStyle: 'long', timeZone: 'UTC' } ),
	};
}

/**
 * Creates a published event that repeats weekly at 7:00 pm, from the first Monday of next month.
 *
 * @since TBD
 *
 * @param {Object}   requestUtils     The REST utilities, logged in as an administrator.
 * @param {Object}   options          Options.
 * @param {string}   options.title    The event's title.
 * @param {string[]} options.weekdays The days it repeats on, such as `[ 'MO' ]`.
 * @param {number}   options.capacity The attendee limit, or 0 for none.
 *
 * @return {Promise<number>} The event's post ID.
 */
async function createRepeatingEvent( requestUtils, { title, weekdays = [ 'MO' ], capacity = 0 } ) {
	const { iso } = scheduleDay( 0 );
	const { id } = await requestUtils.rest( {
		path: '/wp/v2/gatherpress_events',
		method: 'POST',
		data: {
			title,
			status: 'publish',
			// Without content, the editor covers its sidebar with a pattern chooser.
			content: '<!-- wp:paragraph --><p>An end-to-end test event.</p><!-- /wp:paragraph -->',
			meta: {
				gatherpress_datetime: JSON.stringify( {
					dateTimeStart: `${ iso } 19:00:00`,
					dateTimeEnd: `${ iso } 20:00:00`,
					timezone: 'America/New_York',
				} ),
				gatherpress_capacity: capacity,
			},
			gatherpress_repeat: { pattern: { frequency: 'WEEKLY', interval: 1, weekdays } },
		},
	} );

	return id;
}

/**
 * RSVPs someone to an occurrence of a repeating event, as attending.
 *
 * @since TBD
 *
 * @param {Object} requestUtils The REST utilities, logged in as an administrator.
 * @param {number} eventId      The event's post ID.
 * @param {number} userId       The attendee's user ID.
 * @param {number} offset       The occurrence's day, as days after the schedule's first.
 *
 * @return {Promise<void>}
 */
async function attend( requestUtils, eventId, userId, offset ) {
	const { iso } = scheduleDay( offset );
	const { success, status } = await requestUtils.rest( {
		path: '/gatherpress/v1/event/rsvp',
		method: 'POST',
		data: {
			post_id: eventId,
			user_id: userId,
			status: 'attending',
			recurrence_id: `${ iso.replaceAll( '-', '' ) }T190000`,
		},
	} );

	if ( ! success || 'attending' !== status ) {
		throw new Error( `The RSVP of user ${ userId } to ${ iso } was not saved as attending, but as "${ status }".` );
	}
}

/**
 * Creates a published event that repeats weekly, with RSVPs from people made for it.
 *
 * @since TBD
 *
 * @param {Object}  requestUtils The REST utilities, logged in as an administrator.
 * @param {string}  name         The event's name, which a number is added to, so no other event has its title.
 * @param {Array[]} rsvps        Each RSVP's attendee and day, such as `[ 'Ann', 7 ]`.
 * @param {Object}  options      Options for the event, as `createRepeatingEvent()` takes them.
 *
 * @return {Promise<Object>} The event's `eventId` and `title`, and `people`, each one's `id` and `email` by name.
 */
async function seedEvent( requestUtils, name, rsvps, options = {} ) {
	const run = Date.now();
	const title = `${ name } ${ run }`;
	const eventId = await createRepeatingEvent( requestUtils, { title, ...options } );
	const people = {};

	for ( const [ person, offset ] of rsvps ) {
		if ( ! people[ person ] ) {
			const username = `${ person.toLowerCase() }-${ run }`;
			const email = `${ username }@example.test`;
			const { id } = await requestUtils.rest( {
				path: '/wp/v2/users',
				method: 'POST',
				data: { username, name: person, email, password: `e2e-${ run }` },
			} );

			people[ person ] = { id, email };
		}

		await attend( requestUtils, eventId, people[ person ].id, offset );
	}

	return { eventId, title, people };
}

/**
 * Deletes a seeded event and its people.
 *
 * @since TBD
 *
 * @param {Object}      requestUtils The REST utilities, logged in as an administrator.
 * @param {Object|null} event        What `seedEvent()` gave, or null when it made nothing.
 *
 * @return {Promise<void>}
 */
async function deleteEvent( requestUtils, event ) {
	if ( ! event ) {
		return;
	}

	await requestUtils.rest( {
		path: `/wp/v2/gatherpress_events/${ event.eventId }`,
		method: 'DELETE',
		params: { force: true },
	} );

	for ( const { id } of Object.values( event.people ) ) {
		await requestUtils.rest( {
			path: `/wp/v2/users/${ id }`,
			method: 'DELETE',
			params: { force: true, reassign: false },
		} );
	}
}

module.exports = { deleteEvent, scheduleDay, seedEvent };

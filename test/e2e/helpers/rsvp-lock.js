const { expect } = require( '@playwright/test' );

const PLUGIN = 'gatherpress-e2e-rsvp-lock/rsvp-lock';

/**
 * Has another request do something while a change to an event's RSVPs waits for its turn.
 *
 * That request holds the event's RSVP lock, so the change waits. Once it does,
 * the request does its part and lets go of the lock.
 *
 * @since TBD
 *
 * @param {Object}   requestUtils The REST utilities, logged in as an administrator.
 * @param {number}   eventId      The event's post ID.
 * @param {Function} change       Makes the change, and waits for its result.
 * @param {Object}   data         What the other request does, as `plugins/rsvp-lock/` takes it.
 *
 * @return {Promise<void>}
 */
async function during( requestUtils, eventId, change, data ) {
	const path = `/gatherpress-e2e/v1/rsvp-lock/${ eventId }`;
	const setPlugin = ( status ) =>
		requestUtils.rest( { path: `/wp/v2/plugins/${ PLUGIN }`, method: 'PUT', data: { status } } );

	await setPlugin( 'active' );

	try {
		await Promise.all( [
			requestUtils.rest( { path, method: 'POST', data } ),
			( async () => {
				await expect.poll( () => requestUtils.rest( { path } ), 'The RSVP lock is held' ).toBe( true );
				await change();
			} )(),
		] );
	} finally {
		await setPlugin( 'inactive' );
	}
}

/**
 * Switches an event to a draft while a change to its RSVPs waits for its turn.
 *
 * @since TBD
 *
 * @param {Object}   requestUtils The REST utilities, logged in as an administrator.
 * @param {number}   eventId      The event's post ID.
 * @param {Function} change       Makes the change, and waits for its result.
 *
 * @return {Promise<void>}
 */
const draftDuring = ( requestUtils, eventId, change ) => during( requestUtils, eventId, change, {} );

/**
 * Makes an attending member anonymous while a change to the event's RSVPs waits for its turn.
 *
 * @since TBD
 *
 * @param {Object}   requestUtils The REST utilities, logged in as an administrator.
 * @param {number}   eventId      The event's post ID.
 * @param {number}   userId       The member's user ID.
 * @param {Function} change       Makes the change, and waits for its result.
 *
 * @return {Promise<void>}
 */
const hideNameDuring = ( requestUtils, eventId, userId, change ) =>
	during( requestUtils, eventId, change, { hide: userId } );

module.exports = { draftDuring, hideNameDuring };

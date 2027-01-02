/**
 * Turns one of the test site's plugins on or off.
 *
 * @since TBD
 *
 * @param {Object}  requestUtils The REST utilities, logged in as an administrator.
 * @param {string}  name         The plugin's name, without `gatherpress-e2e-`.
 * @param {boolean} active       Whether it is on.
 *
 * @return {Promise<void>}
 */
async function setPlugin( requestUtils, name, active ) {
	await requestUtils.rest( {
		path: `/wp/v2/plugins/gatherpress-e2e-${ name }/${ name }`,
		method: 'PUT',
		data: { status: active ? 'active' : 'inactive' },
	} );
}

/**
 * Makes the database refuse to move or cancel the RSVPs of removed occurrences, or lets it again.
 *
 * @since TBD
 *
 * @param {Object}  requestUtils The REST utilities, logged in as an administrator.
 * @param {boolean} fails        Whether it refuses.
 *
 * @return {Promise<void>}
 */
const setRsvpFailure = async ( requestUtils, fails ) => setPlugin( requestUtils, 'rsvp-failure', fails );

/**
 * Ends a request once it has moved or canceled one RSVP of a removed occurrence, or no longer does.
 *
 * @since TBD
 *
 * @param {Object}  requestUtils The REST utilities, logged in as an administrator.
 * @param {boolean} ends         Whether it does.
 *
 * @return {Promise<void>}
 */
const setRsvpInterruption = async ( requestUtils, ends ) => setPlugin( requestUtils, 'rsvp-interruption', ends );

/**
 * Keeps GatherPress emails from being queued, or lets them again.
 *
 * @since TBD
 *
 * @param {Object}  requestUtils The REST utilities, logged in as an administrator.
 * @param {boolean} fails        Whether they can't be.
 *
 * @return {Promise<void>}
 */
const setMailFailure = async ( requestUtils, fails ) => setPlugin( requestUtils, 'mail-failure', fails );

/**
 * Makes the database refuse new rows in the occurrence index, or lets it again.
 *
 * @since TBD
 *
 * @param {Object}  requestUtils The REST utilities, logged in as an administrator.
 * @param {boolean} fails        Whether it refuses.
 *
 * @return {Promise<void>}
 */
const setIndexFailure = async ( requestUtils, fails ) => setPlugin( requestUtils, 'index-failure', fails );

module.exports = { setIndexFailure, setMailFailure, setRsvpFailure, setRsvpInterruption };

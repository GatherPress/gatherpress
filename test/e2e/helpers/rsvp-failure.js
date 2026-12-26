const PLUGIN = 'gatherpress-e2e-rsvp-failure/rsvp-failure';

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
async function setRsvpFailure( requestUtils, fails ) {
	await requestUtils.rest( {
		path: `/wp/v2/plugins/${ PLUGIN }`,
		method: 'PUT',
		data: { status: fails ? 'active' : 'inactive' },
	} );
}

module.exports = { setRsvpFailure };

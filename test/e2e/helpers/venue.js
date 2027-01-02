/**
 * An event's Venue block, with the venue's name and details.
 *
 * @since TBD
 */
const VENUE_BLOCK = `<!-- wp:gatherpress/venue {"patternPicked":true} -->
<!-- wp:post-title /-->
<!-- wp:gatherpress/venue-detail {"fieldType":"address"} /-->
<!-- wp:gatherpress/venue-detail {"fieldType":"phone"} /-->
<!-- wp:gatherpress/venue-detail {"fieldType":"url"} /-->
<!-- /wp:gatherpress/venue -->`;

/**
 * Creates a published venue.
 *
 * @since TBD
 *
 * @param {Object} requestUtils     The REST utilities, logged in as an administrator.
 * @param {Object} options          Options.
 * @param {string} options.title    The venue's name.
 * @param {string} options.address  The venue's address.
 * @param {string} options.latitude The venue's latitude, for a place apart from the other venues on a map.
 *
 * @return {Promise<Object>} The venue's post `id`, and the `termId` its events have.
 */
async function createVenue( requestUtils, { title, address, latitude = '40.7' } ) {
	const { id, slug } = await requestUtils.rest( {
		path: '/wp/v2/gatherpress_venues',
		method: 'POST',
		data: {
			title,
			status: 'publish',
			// Set by hand, so nothing looks the address up.
			meta: {
				gatherpress_address: address,
				gatherpress_latitude: latitude,
				gatherpress_longitude: '-74',
				gatherpress_manual_coordinates: true,
			},
		},
	} );
	const [ term ] = await requestUtils.rest( { path: '/wp/v2/_gatherpress_venue', params: { slug: `_${ slug }` } } );

	return { id, termId: term.id };
}

/**
 * Answers the editor's address lookups, so the tests don't depend on the outside service.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 *
 * @return {Promise<void>}
 */
async function answerAddressLookups( page ) {
	await page.route( /gatherpress(\/|%2F)v1(\/|%2F)geocode/, ( route ) =>
		route.fulfill( { json: { latitude: '40.7', longitude: '-74', suggestions: [] } } ),
	);
}

/**
 * Reads the location in an event's calendar file.
 *
 * @since TBD
 *
 * @param {Object} page The event's page, as the person downloading the file.
 *
 * @return {Promise<string>} The location, without the format's line breaks and escaping.
 */
async function getCalendarLocation( page ) {
	const response = await page.context().request.get( new URL( 'ical/', page.url() ).href );
	const calendar = ( await response.text() ).replace( /\r\n[ \t]/g, '' );

	return /^LOCATION:(.*)$/m.exec( calendar )[ 1 ].trim().replace( /\\(.)/g, '$1' );
}

module.exports = { answerAddressLookups, createVenue, getCalendarLocation, VENUE_BLOCK };

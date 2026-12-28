const { expect } = require( '@playwright/test' );

/**
 * A link to join an event online, which no other event has.
 *
 * @since TBD
 *
 * @return {string} The link.
 */
const newJoinLink = () => `https://meet.example.test/room-${ Date.now() }`;

/**
 * Makes an event online, with a link to join it.
 *
 * @since TBD
 *
 * @param {Object} requestUtils The REST utilities, logged in as an administrator.
 * @param {number} eventId      The event's post ID.
 * @param {string} link         The link.
 *
 * @return {Promise<void>}
 */
async function makeOnline( requestUtils, eventId, link ) {
	const [ { id } ] = await requestUtils.rest( {
		path: '/wp/v2/_gatherpress_venue',
		params: { slug: 'online-event' },
	} );

	await requestUtils.rest( {
		path: `/wp/v2/gatherpress_events/${ eventId }`,
		method: 'POST',
		data: { _gatherpress_venue: [ id ], meta: { gatherpress_online_event_link: link } },
	} );
}

/**
 * The working link in an event's Online Event block.
 *
 * @since TBD
 *
 * @param {Object} page The event's page.
 *
 * @return {Object} The link's locator.
 */
const joinLink = ( page ) =>
	page.locator( '.wp-block-gatherpress-online-event' ).getByRole( 'link', { name: 'Online event' } );

/**
 * Checks that someone sees an event is online, but gets its link nowhere.
 *
 * What the browser gets counts too, not only what shows: the page's source, the REST API and the calendar file.
 *
 * @since TBD
 *
 * @param {Object} page       The event's page, as that person.
 * @param {number} eventId    The event's post ID.
 * @param {string} link       The link.
 * @param {string} [restBase] The event post type's REST base.
 *
 * @return {Promise<void>}
 */
async function expectNoJoinLink( page, eventId, link, restBase = 'gatherpress_events' ) {
	await expect( page.locator( '.wp-block-gatherpress-online-event' ) ).toContainText( 'Online event' );
	await expect( joinLink( page ) ).toHaveCount( 0 );

	const room = link.split( '/' ).pop();
	const { origin, pathname } = new URL( page.url() );
	// Without a nonce, the REST API treats a member as logged out. A visitor has none.
	const nonce = await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' );
	const headers = nonce.ok() ? { 'X-WP-Nonce': await nonce.text() } : {};

	for ( const address of [
		page.url(),
		`/wp-json/wp/v2/${ restBase }/${ eventId }`,
		`${ origin }${ pathname }ical/`,
	] ) {
		const response = await page.request.get( address, { headers } );

		expect( response.status(), address ).toBe( 200 );
		expect( await response.text(), address ).not.toContain( room );
	}
}

module.exports = { expectNoJoinLink, joinLink, makeOnline, newJoinLink };

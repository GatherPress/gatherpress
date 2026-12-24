const { expect } = require( '@playwright/test' );

/**
 * The RSVP block of an event's page.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 *
 * @return {Object} The block's locator.
 */
const rsvpBlock = ( page ) => page.locator( '.wp-block-gatherpress-rsvp' );

/**
 * A text the RSVP block shows. It holds the markup of every status, and shows one.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 * @param {string} text The whole text, such as `Attending`.
 *
 * @return {Object} The text's locator.
 */
const status = ( page, text ) => rsvpBlock( page ).getByText( text, { exact: true } ).filter( { visible: true } );

/**
 * The RSVP Response block of an event's page, which lists its attendees.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 *
 * @return {Object} The block's locator.
 */
const attendees = ( page ) => page.locator( '.wp-block-gatherpress-rsvp-response' );

/**
 * RSVPs from the RSVP block, and waits for its answer.
 *
 * @since TBD
 *
 * @param {Object} page   The page.
 * @param {string} answer The heading of the modal that follows.
 *
 * @return {Promise<void>}
 */
async function attend( page, answer = 'You’re Attending' ) {
	await rsvpBlock( page ).getByRole( 'button', { name: 'RSVP', exact: true } ).click();
	await page
		.getByRole( 'dialog', { name: 'RSVP to this event' } )
		.getByRole( 'button', { name: 'Attend', exact: true } )
		.click();
	await expect( page.getByRole( 'dialog', { name: answer } ) ).toBeVisible();
}

/**
 * Closes the RSVP block's open modal.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 *
 * @return {Promise<void>}
 */
async function closeModal( page ) {
	await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Close' } ).click();
	await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
}

module.exports = { attend, attendees, closeModal, rsvpBlock, status };

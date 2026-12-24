const { expect } = require( '@playwright/test' );

/**
 * Opens an event in the editor, with its Repeat schedule panel open.
 *
 * @since TBD
 *
 * @param {Object} page    The page.
 * @param {number} eventId The event's post ID.
 *
 * @return {Promise<void>}
 */
async function openSchedule( page, eventId ) {
	await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );

	const panel = page.getByRole( 'button', { name: 'Repeat schedule' } );

	await expect( panel ).toBeVisible( { timeout: 30000 } );

	if ( 'true' !== ( await panel.getAttribute( 'aria-expanded' ) ) ) {
		await panel.click();
	}
}

/**
 * Repeats every four weeks instead of every week.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 *
 * @return {Promise<void>}
 */
async function repeatEveryFourWeeks( page ) {
	const interval = page.getByRole( 'spinbutton', { name: 'Every how many weeks' } );

	await interval.fill( '4' );
	await interval.blur();
}

/**
 * Turns weekdays of a weekly schedule on or off.
 *
 * @since TBD
 *
 * @param {Object}   page The page.
 * @param {string[]} days The weekdays, such as `[ 'Wednesday' ]`.
 *
 * @return {Promise<void>}
 */
async function toggleWeekdays( page, days ) {
	for ( const day of days ) {
		await page.getByRole( 'button', { name: day, exact: true } ).click();
	}
}

/**
 * Saves the event, and waits until it is saved.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 *
 * @return {Promise<void>}
 */
async function save( page ) {
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( page.getByTestId( 'snackbar' ).filter( { hasText: /updated/i } ) ).toBeVisible( {
		timeout: 30000,
	} );
}

module.exports = { openSchedule, repeatEveryFourWeeks, save, toggleWeekdays };

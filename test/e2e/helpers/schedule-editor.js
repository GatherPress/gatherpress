const { expect } = require( '@playwright/test' );

/**
 * Opens a panel of the editor's sidebar, unless it is. The editor remembers the ones left open.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 * @param {string} name The panel's title.
 *
 * @return {Promise<void>}
 */
async function openPanel( page, name ) {
	const panel = page.getByRole( 'button', { name, exact: true } );

	await expect( panel ).toBeVisible( { timeout: 30000 } );

	if ( 'true' !== ( await panel.getAttribute( 'aria-expanded' ) ) ) {
		await panel.click();
	}
}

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
	await openPanel( page, 'Repeat schedule' );
}

/**
 * Changes how many weeks apart a weekly schedule repeats.
 *
 * @since TBD
 *
 * @param {Object} page  The page.
 * @param {number} weeks How many weeks.
 *
 * @return {Promise<void>}
 */
async function repeatEveryWeeks( page, weeks ) {
	const interval = page.getByRole( 'spinbutton', { name: 'Every how many weeks' } );

	await interval.fill( String( weeks ) );
	await interval.blur();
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
const repeatEveryFourWeeks = async ( page ) => repeatEveryWeeks( page, 4 );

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
 * Opens one occurrence in the editor from its event's Repeat schedule panel, with its Occurrence panel open.
 *
 * @since TBD
 *
 * @param {Object} page    The page.
 * @param {number} eventId The event's post ID.
 * @param {string} label   The occurrence's date and time, such as `January 4, 2027 7:00 pm`.
 *
 * @return {Promise<void>}
 */
async function openOccurrence( page, eventId, label ) {
	await openSchedule( page, eventId );

	const search = page.getByRole( 'combobox', { name: 'Search upcoming occurrences' } );

	await search.click();
	// The time finds nothing, only the date does.
	await search.fill( label.replace( /(\d{4}) .*/, '$1' ) );
	await page.getByRole( 'option', { name: label } ).click();
	await page.getByRole( 'link', { name: 'Edit', exact: true } ).click();
	await openPanel( page, 'Occurrence' );
	await expect( page.getByText( `Editing ${ label } of` ) ).toBeVisible();
}

/**
 * Moves the occurrence open in the editor to another day of the month it is in, at the same time.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 * @param {string} day  The new day, such as `January 5, 2027`.
 *
 * @return {Promise<void>}
 */
async function moveOccurrence( page, day ) {
	const start = page.getByRole( 'button', { name: /^Date & time start/ } );

	await start.click();
	await page.getByRole( 'application', { name: 'Calendar' } ).getByRole( 'button', { name: day } ).click();
	await start.click();
	await expect( start ).toHaveAccessibleName( new RegExp( day ) );
}

/**
 * Publishes what the editor has open, and closes the panel that says so.
 *
 * @since TBD
 *
 * @param {Object} page The page.
 *
 * @return {Promise<void>}
 */
async function publish( page ) {
	const panel = page.getByRole( 'region', { name: 'Editor publish' } );

	await page.getByRole( 'button', { name: 'Publish', exact: true } ).click();
	await panel.getByRole( 'button', { name: 'Publish', exact: true } ).click();
	await expect( panel.getByText( 'is now live.' ) ).toBeVisible( { timeout: 30000 } );
	await panel.getByRole( 'button', { name: 'Close panel' } ).click();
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
	// The notice alone can be the one of an earlier save. Nothing left to save means this one is done.
	await page.waitForFunction( () => {
		const { didPostSaveRequestSucceed, isEditedPostDirty, isSavingPost } = window.wp.data.select( 'core/editor' );

		return ! isSavingPost() && ! isEditedPostDirty() && didPostSaveRequestSucceed();
	} );
	await expect( page.getByTestId( 'snackbar' ).filter( { hasText: /updated/i } ).first() ).toBeVisible();
}

module.exports = { moveOccurrence, openOccurrence, openPanel, openSchedule, publish, repeatEveryFourWeeks, repeatEveryWeeks, save, toggleWeekdays };

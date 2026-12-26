/**
 * Fills a new event with GatherPress's "Event with RSVP" pattern, as an organizer does.
 *
 * @since TBD
 *
 * @param {Object} page The page, logged in as an administrator.
 *
 * @return {Promise<void>}
 */
async function startEventFromPattern( page ) {
	await page.goto( '/wp-admin/post-new.php?post_type=gatherpress_event' );
	await page.getByRole( 'option', { name: 'Event with RSVP' } ).click();
	await page.waitForFunction( () =>
		window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.some( ( { name, innerBlocks } ) => 'gatherpress/rsvp' === name && innerBlocks.length ),
	);
}

/**
 * The content of an event with the "Event with RSVP" pattern and an RSVP Form, for seeding events over REST.
 *
 * The blocks fill themselves in the editor, so their markup comes from there
 * rather than from a copy that would fall behind the plugin.
 *
 * @since TBD
 *
 * @param {Object} page The page, logged in as an administrator.
 *
 * @return {Promise<string>} The block markup.
 */
async function getRsvpEventContent( page ) {
	await startEventFromPattern( page );
	await page.evaluate( () =>
		window.wp.data
			.dispatch( 'core/block-editor' )
			.insertBlock( window.wp.blocks.createBlock( 'gatherpress/rsvp-form' ) ),
	);

	const form = page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.getByRole( 'document', { name: 'Block: RSVP Form' } );

	await form.getByRole( 'button', { name: 'Choose' } ).click();
	await page.getByRole( 'button', { name: 'Standard RSVP Form' } ).click();
	await form.getByText( 'Submit' ).waitFor();

	return page.evaluate( () => window.wp.data.select( 'core/editor' ).getEditedPostContent() );
}

/**
 * Creates a published event a week from now.
 *
 * @since TBD
 *
 * @param {Object} requestUtils     The REST utilities, logged in as an administrator.
 * @param {Object} options          Options.
 * @param {string} options.title    The event's title.
 * @param {string} options.content  The event's block markup.
 * @param {Object} options.meta     Event settings, such as `gatherpress_capacity`.
 * @param {string} options.restBase The event post type's REST base.
 *
 * @return {Promise<number>} The event's post ID.
 */
async function createEvent( requestUtils, { title, content, meta = {}, restBase = 'gatherpress_events' } ) {
	const day = new Date( Date.now() + ( 7 * 24 * 60 * 60 * 1000 ) ).toISOString().slice( 0, 10 );
	const { id } = await requestUtils.rest( {
		path: `/wp/v2/${ restBase }`,
		method: 'POST',
		data: {
			title,
			content,
			status: 'publish',
			meta: {
				gatherpress_datetime: JSON.stringify( {
					dateTimeStart: `${ day } 18:00:00`,
					dateTimeEnd: `${ day } 20:00:00`,
					timezone: 'America/New_York',
				} ),
				...meta,
			},
		},
	} );

	return id;
}

module.exports = { createEvent, getRsvpEventContent, startEventFromPattern };

/**
 * Playwright helper to create a GatherPress event with an RSVP block through the block editor.
 *
 * This creates events through the WordPress admin UI, which ensures they're
 * properly accessible via HTTP (unlike wp-cli created posts which sometimes
 * have permalink/cache issues).
 *
 * `admin.createNewPost()` turns off the editor's welcome guide, so the
 * "Welcome to the editor" modal no longer blocks the editor.
 *
 * Usage, with the fixtures from `@wordpress/e2e-test-utils-playwright`:
 *
 *     const { test } = require( '@wordpress/e2e-test-utils-playwright' );
 *
 *     test( 'RSVP', async ( { admin } ) => {
 *         const eventUrl = await createEventWithRSVP( admin );
 *     } );
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').Admin} admin           Admin utils, with `admin.editor` attached.
 * @param {Object}                                                [options]       Optional settings.
 * @param {string}                                                [options.title] Event title.
 *
 * @return {Promise<string>} The event URL.
 */
async function createEventWithRSVP(
	admin,
	{ title = 'E2E Test Event with RSVP' } = {},
) {
	const { editor } = admin;

	await admin.createNewPost( {
		postType: 'gatherpress_event',
		title,
		showWelcomeGuide: false,
	} );

	await editor.insertBlock( { name: 'gatherpress/rsvp' } );

	const postId = await editor.publishPost();

	if ( ! postId ) {
		throw new Error( 'Could not determine the event ID after publishing.' );
	}

	// Query-string format works regardless of permalink settings.
	return `${ new URL( admin.page.url() ).origin }/?p=${ postId }`;
}

module.exports = { createEventWithRSVP };

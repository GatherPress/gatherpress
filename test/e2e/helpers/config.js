const { expect } = require( './playwright' );

/**
 * Checks that a page carries values PHP sends to JavaScript.
 *
 * The scripts have a fallback for each value, so without this a page that stopped
 * sending them would look fine until a value changed in PHP.
 *
 * @since TBD
 *
 * @param {Object} page     The page.
 * @param {Object} expected Some of the values, by key.
 *
 * @return {Promise<void>}
 */
const expectSentConfig = async ( page, expected ) => {
	const sent = await page
		.locator( '[id="wp-script-module-data-@gatherpress/config"]' )
		.textContent();

	expect( JSON.parse( sent ) ).toMatchObject( expected );
};

module.exports = { expectSentConfig };

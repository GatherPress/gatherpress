/**
 * Values PHP sends to JavaScript, in the editor and on the front end alike.
 *
 * Both the editor's scripts and the view script modules bundle this file, so it
 * must not import anything from `@wordpress/*`.
 *
 * @since TBD
 */

/**
 * The ID of the tag WordPress prints the values in, `Assets::CONFIG_MODULE` in PHP.
 *
 * @since TBD
 *
 * @type {string}
 */
const TAG_ID = 'wp-script-module-data-@gatherpress/config';

/**
 * Get a value PHP sent with the `@gatherpress/config` script module.
 *
 * Call it when the value is needed, not while a script loads: the tag is in the
 * page's footer, so it may not be there yet.
 *
 * @since TBD
 *
 * @param {string} key      The value's key, such as `mapTypes`.
 * @param {*}      fallback What to return without the value, such as in a unit test. The same as PHP's value.
 *
 * @return {*} The value, or the fallback.
 */
export function getConfig( key, fallback ) {
	try {
		return JSON.parse( document.getElementById( TAG_ID ).textContent )[ key ] ?? fallback;
	} catch {
		// No tag on the page, or one that isn't JSON.
		return fallback;
	}
}

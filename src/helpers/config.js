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
 * The tag last read and its values, so rendering many blocks doesn't parse it again each time.
 *
 * @since TBD
 *
 * @type {{tag: HTMLElement|null, values: Object}}
 */
const read = { tag: null, values: {} };

/**
 * Get a value PHP sent with the `@gatherpress/config` script module.
 *
 * Call it when the value is needed, not while a script loads: the tag is in the
 * page's footer, so it may not be there yet.
 *
 * Some pages never have it, such as the Customizer, or have the tag of the page
 * the viewer came from, after a client-side navigation. They get the fallback for
 * a value the tag doesn't have.
 *
 * @since TBD
 *
 * @param {string} key      The value's key, such as `mapTypes`.
 * @param {*}      fallback What to return without the value. The same as PHP's value.
 *
 * @return {*} The value, or the fallback.
 */
export function getConfig( key, fallback ) {
	const tag = document.getElementById( TAG_ID );

	if ( ! tag ) {
		return fallback;
	}

	if ( tag !== read.tag ) {
		read.tag = tag;

		try {
			read.values = JSON.parse( tag.textContent ) ?? {};
		} catch {
			// Not JSON, so every value is its fallback.
			read.values = {};
		}
	}

	return read.values[ key ] ?? fallback;
}

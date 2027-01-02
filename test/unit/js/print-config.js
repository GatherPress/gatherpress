/**
 * External dependencies
 */
import { afterEach } from '@jest/globals';

/**
 * The ID WordPress gives the tag.
 *
 * @since TBD
 *
 * @type {string}
 */
const TAG_ID = 'wp-script-module-data-@gatherpress/config';

// Runs after each test of a file that imports this one, also after a failed test, so no other test reads the values.
afterEach( () => document.getElementById( TAG_ID )?.remove() );

/**
 * Adds the values PHP sends to JavaScript to the page, as WordPress prints them.
 *
 * The tag is removed after the test.
 *
 * @since TBD
 *
 * @param {Object} values The values, by key.
 *
 * @return {HTMLScriptElement} The tag.
 */
export function printConfig( values ) {
	const tag = document.createElement( 'script' );

	tag.type = 'application/json';
	tag.id = TAG_ID;
	tag.textContent = JSON.stringify( values );
	document.body.append( tag );

	return tag;
}

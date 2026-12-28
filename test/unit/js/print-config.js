/**
 * Adds the values PHP sends to JavaScript to the page, as WordPress prints them.
 *
 * @since TBD
 *
 * @param {Object} values The values, by key.
 *
 * @return {HTMLScriptElement} The tag, for the test to remove.
 */
export function printConfig( values ) {
	const tag = document.createElement( 'script' );

	tag.type = 'application/json';
	tag.id = 'wp-script-module-data-@gatherpress/config';
	tag.textContent = JSON.stringify( values );
	document.body.append( tag );

	return tag;
}
